<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\BillingService;
use App\Application\DocumentService;
use App\Application\ModuleService;
use App\Application\OfferPdfService;
use App\Application\OfferService;
use App\Application\OrderService;
use App\Application\OrderWorkRules;
use App\Application\SystemPurgePlanner;
use App\Domain\Billing\BillingConfirmationException;
use App\Domain\Billing\BillingConflictException;
use App\Domain\Calculation\PriceCalculator;
use App\Domain\Offer\OfferCalculator;
use App\Domain\Offer\OfferValidator;
use App\Domain\Order\OrderValidationException;
use App\Http\AccessDeniedException;
use App\Http\Request;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\AttachmentRepository;
use App\Infrastructure\Persistence\AttachmentStore;
use App\Infrastructure\Persistence\BillingRepository;
use App\Infrastructure\Persistence\DocumentRepository;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Infrastructure\Persistence\OfferJsonStore;
use App\Infrastructure\Persistence\OfferRepository;
use App\Infrastructure\Persistence\OrderRepository;
use App\Infrastructure\Persistence\ObjectLookupRepository;
use App\Security\AuthorizationPolicy;
use App\Support\Uuid;
use App\Tests\TestCase;
use PDO;
use PDOException;

/**
 * Abrechnungsverwaltung (Phase 5.2, docs/BILLING_CONCEPT.md): Nummernvergabe, Entwurf/Vorbereiten/
 * Verwerfen, Nacherfassung, Abschläge als Beträge, Differenzen [E5], Doppelschutz, Berichtigung mit
 * Verlauf, abgeschlossene Aufträge und Altbestand [E11], Regie ohne Summe, Empfänger-Snapshot,
 * Rechte und Dokumentzugriff, Modulabschaltung, Konkurrenzschutz, Bereinigung und unveränderte
 * Sperren aus Phase 5.1. Nur temporäre Datenbanken.
 */
final class BillingTest extends TestCase
{
    public function testDraftPrepareBookAndNumbering(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['billing' => $billing, 'order' => $order, 'office' => $office, 'pdo' => $pdo] = $env;
            $draft = $billing->createDraft(['orderId' => $order, 'kind' => 'invoice'], $office);
            $this->assertSame([null, 'draft', 'Montage', 1], [$draft['number'], $draft['status'], $draft['title'], $draft['version']], 'Entwürfe haben keine Nummer.');
            $this->assertThrows(OrderValidationException::class, fn () => $billing->prepare($draft['id'], ['version' => 1], $office), 'Ohne Positionen nicht vorbereitbar.');
            $draft = $billing->updateDraft($draft['id'], ['version' => 1, 'title' => 'Montage November', 'periodFrom' => '2026-11-01', 'periodTo' => '2026-11-30', 'lines' => [
                ['kind' => 'manual', 'description' => 'Montagestunden', 'quantity' => '10', 'unit' => 'h', 'unitPrice' => '65.50'],
                ['kind' => 'flat', 'description' => 'Anfahrt', 'unitPrice' => '45'],
            ]], $office);
            $this->assertSame(['655.00', '45.00', '700.00', 2], [$draft['lines'][0]['lineTotal'], $draft['lines'][1]['lineTotal'], $draft['draftNetTotal'], $draft['version']]);
            $this->assertThrows(BillingConflictException::class, fn () => $billing->updateDraft($draft['id'], ['version' => 1, 'title' => 'Alt', 'lines' => []], $office), 'Konkurrenzschutz über die Version (HTTP 409).');
            $this->assertThrows(OrderValidationException::class, fn () => $billing->updateDraft($draft['id'], ['version' => 2, 'title' => 'X', 'lines' => [['kind' => 'progress_amount', 'lineTotal' => '5']]], $office), 'Zeilenart passt nicht zur Belegart.');

            $prepared = $billing->prepare($draft['id'], ['version' => 2], $office);
            $this->assertSame(['prepared', '700.00'], [$prepared['status'], $prepared['preparedNetTotal']]);
            $this->assertTrue(preg_match('/^ABR\d+/', (string) $prepared['number']) === 1, 'Interne Nummer aus dem Nummernkreis ABR: ' . $prepared['number']);
            $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM assigned_numbers WHERE entity_type = 'billing'")->fetchColumn());
            $this->assertTrue($prepared['recipient']['historical'] && $prepared['recipient']['name'] === 'Kunde', 'Empfänger-Snapshot beim Vorbereiten.');
            $this->assertThrows(OrderValidationException::class, fn () => $billing->updateDraft($draft['id'], ['version' => 3, 'title' => 'Neu', 'lines' => []], $office), 'Vorbereitet ist unveränderlich.');
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE billings SET title = 'Manipuliert' WHERE id = " . $pdo->quote($draft['id'])), 'Datenbank sperrt Inhalt.');
            $this->assertThrows(PDOException::class, fn () => $pdo->exec('DELETE FROM billing_lines WHERE billing_id = ' . $pdo->quote($draft['id'])), 'Zeilen eingefroren.');
            $this->assertThrows(PDOException::class, fn () => $pdo->exec('DELETE FROM billings WHERE id = ' . $pdo->quote($draft['id'])), 'Kein Löschen nach Vorbereitung.');

            // Rechnung erfassen: gleicher Betrag ohne Begründung.
            $booked = $billing->book($draft['id'], ['version' => 3, 'externalNumber' => 'RE-2026-001', 'externalDate' => '2026-12-01', 'externalNetTotal' => '700,00', 'externalGrossTotal' => '833.00'], null, $office);
            $this->assertSame(['booked', 'RE-2026-001', '700.00', '833.00', false], [$booked['status'], $booked['externalNumber'], $booked['externalNetTotal'], $booked['externalGrossTotal'], $booked['hasDifference']]);
            $this->assertSame(['booked', 'prepared', 'updated', 'created'], array_column($booked['events'], 'action'), 'Verlauf vollständig.');

            // Löschen von Entwürfen bleibt möglich und vergibt keine Nummer.
            $second = $billing->createDraft(['orderId' => $order, 'kind' => 'partial'], $office);
            $billing->deleteDraft($second['id'], ['version' => 1], $office);
            $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM billings')->fetchColumn());
        });
    }

    public function testDifferencesNeedReasonAndDiscardKeepsNumber(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['billing' => $billing, 'order' => $order, 'office' => $office] = $env;
            $first = $this->prepared($billing, $order, $office, '1000.00');
            $book = fn (array $extra) => $billing->book($first['id'], ['version' => $first['version'], 'externalNumber' => 'R-1', 'externalDate' => '2026-12-01', 'externalNetTotal' => '1000.04'] + $extra, null, $office);
            $this->assertThrows(OrderValidationException::class, fn () => $book([]), 'Abweichung ohne Begründung [E5].');
            $booked = $book(['differenceReason' => 'Rundungsdifferenz']);
            $this->assertSame([true, '0.04', 'Rundungsdifferenz'], [$booked['hasDifference'], $booked['difference'], $booked['differenceReason']]);

            $second = $this->prepared($billing, $order, $office, '200.00');
            $this->assertThrows(OrderValidationException::class, fn () => $billing->discard($second['id'], ['version' => $second['version'], 'reason' => ''], $office), 'Begründung Pflicht.');
            $discarded = $billing->discard($second['id'], ['version' => $second['version'], 'reason' => 'Doppelt angelegt'], $office);
            $this->assertSame(['discarded', $second['number'], 'Doppelt angelegt'], [$discarded['status'], $discarded['number'], $discarded['discardReason']], 'Nummer bleibt vergeben.');
            $this->assertThrows(OrderValidationException::class, fn () => $billing->book($second['id'], ['version' => $discarded['version'], 'externalNumber' => 'R-2', 'externalDate' => '2026-12-01', 'externalNetTotal' => '200'], null, $office));
            $overview = $billing->orderOverview($order, $office);
            $this->assertSame(['1000.04', '0.00'], [$overview['summary']['invoicedNetTotal'], $overview['summary']['preparedNetTotal']], 'Verworfene Abrechnungen zählen nicht.');
        });
    }

    public function testDirectRecordingDuplicatesAndReferenceCorrectionWithHistory(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['billing' => $billing, 'order' => $order, 'office' => $office, 'tmp' => $tmp] = $env;
            $this->assertThrows(OrderValidationException::class, fn () => $billing->record(['orderId' => $order, 'kind' => 'invoice', 'externalNumber' => 'RE 100', 'externalDate' => '2026-11-20'], null, $office), 'Ohne Betrag keine Erfassung.');
            $recorded = $billing->record(['orderId' => $order, 'kind' => 'invoice', 'externalNumber' => 'RE 100', 'externalDate' => '2026-11-20', 'externalNetTotal' => '1500'], $this->pdf($tmp), $office);
            $this->assertSame(['booked', 'recorded', true, true, '1500.00'], [$recorded['status'], $recorded['origin'], $recorded['unassigned'], $recorded['hasFile'], $recorded['externalNetTotal']]);
            $this->assertSame(['unassigned_amount'], array_column($recorded['lines'], 'kind'), 'Betrag ohne Leistungszuordnung.');
            $this->assertTrue($recorded['number'] !== null, 'Auch nacherfasste Belege erhalten eine interne Nummer.');

            // Doppelschutz: gleiche Nummer (ohne Groß-/Kleinschreibung) nie zweimal; abweichende
            // Trennzeichen sind nur ein Hinweis (keine falsch positive Sperre, Phase 5.2.1).
            $this->assertThrows(OrderValidationException::class, fn () => $billing->record(['orderId' => $order, 'kind' => 'invoice', 'externalNumber' => 're 100', 'externalDate' => '2026-11-21', 'externalNetTotal' => '10'], null, $office));
            $this->assertThrows(BillingConfirmationException::class, fn () => $billing->record(['orderId' => $order, 'kind' => 'invoice', 'externalNumber' => 'RE-100', 'externalDate' => '2026-11-21', 'externalNetTotal' => '10'], null, $office));
            $this->assertSame('RE-100', $billing->record(['orderId' => $order, 'kind' => 'invoice', 'externalNumber' => 'RE-100', 'externalDate' => '2026-11-21', 'externalNetTotal' => '10', 'confirm' => true], null, $office)['externalNumber']);
            $this->assertSame(['RE100', 'RE 2026-1'], [BillingService::compactNumberKey('re-1.0/0'), BillingService::numberKey(' re 2026-1 ')]);
            $this->assertThrows(BillingConfirmationException::class, fn () => $billing->record(['orderId' => $order, 'kind' => 'invoice', 'externalNumber' => 'RE 101', 'externalDate' => '2026-11-20', 'externalNetTotal' => '1500'], null, $office));
            $billing->record(['orderId' => $order, 'kind' => 'invoice', 'externalNumber' => 'RE 101', 'externalDate' => '2026-11-20', 'externalNetTotal' => '1500', 'confirm' => true], null, $office);

            // Berichtigung: Begründung Pflicht, Vorher/Nachher im Verlauf, ersetztes PDF bleibt.
            $base = ['version' => $recorded['version'], 'externalNumber' => 'RE 100', 'externalDate' => '2026-11-20', 'externalNetTotal' => '1500.00'];
            $this->assertThrows(OrderValidationException::class, fn () => $billing->correctReference($recorded['id'], ['externalNetTotal' => '1550'] + $base, null, $office), 'Begründung Pflicht.');
            $this->assertThrows(OrderValidationException::class, fn () => $billing->correctReference($recorded['id'], ['externalNumber' => 'RE 101', 'reason' => 'x'] + $base, null, $office), 'Kein Wechsel auf eine vorhandene Nummer.');
            $corrected = $billing->correctReference($recorded['id'], ['externalNetTotal' => '1550', 'reason' => 'Tippfehler bei der Übernahme'] + $base, $this->pdf($tmp), $office);
            $event = $corrected['events'][0];
            $this->assertSame(['file_replaced', 'reference_corrected'], [$event['action'], $corrected['events'][1]['action']]);
            $this->assertSame([['Nettobetrag' => '1500.00'], ['Nettobetrag' => '1550.00'], 'Tippfehler bei der Übernahme'],
                [$corrected['events'][1]['before'], $corrected['events'][1]['after'], $corrected['events'][1]['note']]);
            $this->assertSame([2, 1], [count($corrected['files']), count(array_filter($corrected['files'], static fn (array $file): bool => $file['current']))], 'Ersetztes PDF bleibt erhalten.');
            $this->assertThrows(PDOException::class, fn () => $env['pdo']->exec('DELETE FROM billing_files'), 'Dateien werden nie gelöscht.');
            $this->assertThrows(PDOException::class, fn () => $env['pdo']->exec("UPDATE billing_events SET note = 'x'"), 'Verlauf unveränderlich.');
            $this->assertThrows(PDOException::class, fn () => $env['pdo']->exec('UPDATE billings SET booked_at = NULL WHERE id = ' . $env['pdo']->quote($recorded['id'])));
            $file = $billing->file($recorded['id'], $corrected['files'][1]['id'], $office);
            $this->assertTrue(str_starts_with($file['contents'], '%PDF'), 'Ersetzte Datei bleibt abrufbar.');
        });
    }

    public function testProgressInvoicesAreAmountsAndContractValuesStayHonest(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['billing' => $billing, 'order' => $order, 'office' => $office, 'pdo' => $pdo] = $env;
            // Regieauftrag ohne Summe: keine Restwerte, kein Pseudo-0 €.
            $billing->record(['orderId' => $order, 'kind' => 'invoice', 'externalNumber' => 'R-1', 'externalDate' => '2026-11-10', 'externalNetTotal' => '800'], null, $office);
            $summary = $billing->orderOverview($order, $office)['summary'];
            $this->assertSame([null, null, 'no_contract', '800.00'], [$summary['currentContractNetTotal'], $summary['remainingContractNetTotal'], $summary['remainingReason'], $summary['invoicedNetTotal']]);

            // Vertragssumme 25.000 € (Angebotsauftrag simuliert): Abschläge 5.000 und 7.500 als reine Beträge.
            $contract = $this->orderWithContract($env, '25000.00');
            foreach ([['A-1', '5000'], ['A-2', '7500']] as [$number, $amount]) {
                $draft = $billing->createDraft(['orderId' => $contract, 'kind' => 'progress', 'amount' => $amount], $office);
                $prepared = $billing->prepare($draft['id'], ['version' => $draft['version']], $office);
                $billing->book($draft['id'], ['version' => $prepared['version'], 'externalNumber' => $number, 'externalDate' => '2026-11-1' . strlen($amount), 'externalNetTotal' => $amount], null, $office);
            }
            $summary = $billing->orderOverview($contract, $office)['summary'];
            $this->assertSame(['25000.00', '12500.00', '12500.00', '12500.00', '12500.00'],
                [$summary['currentContractNetTotal'], $summary['invoicedNetTotal'], $summary['progressNetTotal'], $summary['openProgressNetTotal'], $summary['remainingContractNetTotal']]);
            $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM billing_lines WHERE quantity IS NOT NULL AND billing_id IN (SELECT id FROM billings WHERE kind = 'progress')")->fetchColumn(), 'Keine Mengen verbraucht.');
            $this->assertTrue(!array_key_exists('openPerformanceNetTotal', $summary), 'Keine offene Leistung berechnet (Restwert ≠ abrechenbare Leistung).');

            // Abschläge über dem Auftragswert: Warnung mit Bestätigung, keine Sperre.
            $draft = $billing->createDraft(['orderId' => $contract, 'kind' => 'progress', 'amount' => '15000'], $office);
            $this->assertThrows(BillingConfirmationException::class, fn () => $billing->prepare($draft['id'], ['version' => $draft['version']], $office));
            $this->assertSame('prepared', $billing->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $office)['status']);
        });
    }

    public function testClosedOrdersLegacyAndUnchangedLocks(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['billing' => $billing, 'order' => $order, 'office' => $office, 'admin' => $admin, 'orders' => $orders, 'pdo' => $pdo] = $env;
            $orders->changeStatus($order, 'in_progress', 'completed', true, $office);
            // [E6] Vorbereitete Abrechnung sperrt den Abschluss (Dienst und Datenbank).
            $prepared = $this->prepared($billing, $order, $office, '300.00');
            $this->assertThrows(OrderValidationException::class, fn () => $orders->closeBilling($order, 'complete', '', true, $office));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE orders SET billing_closed_at = '2026-12-01T00:00:00Z', billing_closure_kind = 'complete', billing_closed_by_user_id = " . $pdo->quote($office['id']) . ' WHERE id = ' . $pdo->quote($order)));
            $billing->book($prepared['id'], ['version' => $prepared['version'], 'externalNumber' => 'R-9', 'externalDate' => '2026-11-25', 'externalNetTotal' => '300'], null, $office);
            // Phase 5.5.5: offene Abrechnungsentwürfe sperren den Abschluss (fertigstellen oder löschen), keine Bestätigung.
            $draft = $billing->createDraft(['orderId' => $order], $office);
            $this->assertTrue(in_array('billing_drafts', array_column(OrderWorkRules::closureItems($pdo, $order), 'key'), true));
            $this->assertThrows(OrderValidationException::class, fn () => $orders->closeBilling($order, 'complete', 'Entwurf nicht mehr benötigt', true, $office));
            $billing->deleteDraft($draft['id'], ['version' => $draft['version']], $office);
            $orders->closeBilling($order, 'complete', 'Entwurf nicht mehr benötigt', true, $office);
            $closedAt = substr((string) $pdo->query('SELECT billing_closed_at FROM orders WHERE id = ' . $pdo->quote($order))->fetchColumn(), 0, 10);

            // Abgeschlossen: keine neuen Abrechnungen, Nacherfassung bis zum Abschlussdatum ohne Wiedereröffnung.
            $this->assertThrows(OrderValidationException::class, fn () => $billing->createDraft(['orderId' => $order], $office));
            $this->assertThrows(OrderValidationException::class, fn () => $billing->record(['orderId' => $order, 'externalNumber' => 'R-LATE', 'externalDate' => '2099-01-01', 'externalNetTotal' => '5'], null, $office), 'Spätere Rechnung nur nach Wiedereröffnung.');
            $late = $billing->record(['orderId' => $order, 'externalNumber' => 'R-OLD', 'externalDate' => $closedAt, 'externalNetTotal' => '50'], null, $office);
            $this->assertSame([true, 'booked'], [$late['recordedAfterClosure'], $late['status']]);
            $this->assertSame('complete', $pdo->query('SELECT billing_closure_kind FROM orders WHERE id = ' . $pdo->quote($order))->fetchColumn(), 'Abschluss bleibt bestehen.');
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("INSERT INTO billings (id, kind, status, origin, title, customer_id, order_id, created_by_user_id, created_at, updated_at) SELECT "
                . $pdo->quote(Uuid::v4()) . ", 'invoice', 'draft', 'prepared', 'x', customer_id, id, " . $pdo->quote($office['id']) . ", '2026-12-01', '2026-12-01' FROM orders WHERE id = " . $pdo->quote($order)), 'Trigger: keine neue Abrechnung.');
            // 5.1-Sperren unverändert: Statuswechsel bleibt gesperrt, Wiedereröffnung nur Administratoren.
            $this->assertThrows(AccessDeniedException::class, fn () => $orders->reopenBilling($order, 'complete', 'Test', $office));
            $orders->reopenBilling($order, 'complete', 'Nachberechnung', $admin);
            $this->assertSame('draft', $billing->createDraft(['orderId' => $order], $office)['status'], 'Nach Wiedereröffnung wieder möglich.');

            // Altbestand [E11]: ungeprüft → keine Restwerte; nach Prüfung vollständig.
            $legacy = $this->orderWithContract($env, '1000.00');
            $pdo->exec('UPDATE orders SET billing_review_required = 1 WHERE id = ' . $pdo->quote($legacy));
            $overview = $billing->orderOverview($legacy, $office);
            $this->assertSame([true, null, 'incomplete', 'Abrechnungsstand ungeprüft'], [$overview['review']['pending'], $overview['summary']['remainingContractNetTotal'], $overview['summary']['remainingReason'], $overview['summary']['state']['label']]);
            $billing->record(['orderId' => $legacy, 'externalNumber' => 'ALT-1', 'externalDate' => '2025-06-01', 'externalNetTotal' => '400'], null, $office);
            $this->assertSame('Teilweise nacherfasst', $billing->orderOverview($legacy, $office)['summary']['state']['label']);
            $reviewed = $billing->markReviewed($legacy, $office);
            $this->assertSame([false, '600.00'], [$reviewed['review']['pending'], $reviewed['summary']['remainingContractNetTotal']]);
            $this->assertThrows(OrderValidationException::class, fn () => $billing->markReviewed($legacy, $office), 'Nur einmal.');
            $checked = $this->orderWithContract($env, '500.00');
            $pdo->exec('UPDATE orders SET billing_review_required = 1 WHERE id = ' . $pdo->quote($checked));
            $this->assertSame('Geprüft – bisher nicht abgerechnet', $billing->markReviewed($checked, $office)['summary']['state']['label']);
        });
    }

    public function testRecipientDefaultsDeviationAndSnapshot(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['billing' => $billing, 'order' => $order, 'office' => $office, 'pdo' => $pdo] = $env;
            $other = self::insertCustomer($pdo, ['customer_number' => 'K2', 'company_name' => 'Hausverwaltung', 'street' => 'Rechnungsweg', 'house_number' => '1', 'postal_code' => '12345', 'city' => 'Musterstadt']);
            $overview = $billing->setOrderRecipient($order, ['recipientCustomerId' => $other], $office);
            $this->assertSame('Hausverwaltung', $overview['recipient']['name']);
            $draft = $billing->createDraft(['orderId' => $order], $office);
            $this->assertSame($other, $draft['recipientCustomerId'], 'Abweichender Empfänger des Auftrags als Vorgabe.');
            $draft = $billing->updateDraft($draft['id'], ['version' => 1, 'title' => 'R', 'lines' => [['kind' => 'flat', 'description' => 'Pauschale', 'unitPrice' => '10']]], $office);
            $prepared = $billing->prepare($draft['id'], ['version' => $draft['version']], $office);
            $this->assertTrue(in_array('12345 Musterstadt', $prepared['recipient']['addressLines'], true), 'Anschrift im Snapshot: ' . json_encode($prepared['recipient']['addressLines']));
            // Spätere Kontaktänderungen verändern den Beleg nicht.
            $pdo->exec("UPDATE contacts SET display_name = 'Umbenannt' WHERE id = (SELECT contact_id FROM customers WHERE id = " . $pdo->quote($other) . ')');
            $this->assertSame('Hausverwaltung', $billing->detail($draft['id'], $office)['recipient']['name']);
            $this->assertSame(null, $billing->setOrderRecipient($order, ['recipientCustomerId' => ''], $office)['recipient'], 'Zurück auf den Auftragskunden.');
            $this->assertThrows(OrderValidationException::class, fn () => $billing->setOrderRecipient($order, ['recipientCustomerId' => Uuid::v4()], $office), 'Unbekannter Empfänger.');
            $this->assertSame(['customer', 'billing.write'], \App\Application\ContactPickerService::PURPOSES['billings'], 'Zentrale Kontaktauswahl mit Abrechnungsrecht.');
        });
    }

    public function testRightsDocumentsModuleAndPurge(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['billing' => $billing, 'order' => $order, 'office' => $office, 'admin' => $admin, 'max' => $max, 'pdo' => $pdo, 'tmp' => $tmp, 'modules' => $modules] = $env;
            $recorded = $billing->record(['orderId' => $order, 'externalNumber' => 'R-DOC', 'externalDate' => '2026-11-20', 'externalNetTotal' => '99'], $this->pdf($tmp), $office);
            $fileId = $recorded['files'][0]['id'];
            // Monteure: kein Zugriff (Dienst, Routen, Dokumentenübersicht, Direktlink).
            foreach ([fn () => $billing->page([], $max), fn () => $billing->detail($recorded['id'], $max), fn () => $billing->orderOverview($order, $max),
                fn () => $billing->file($recorded['id'], $fileId, $max), fn () => $billing->record(['orderId' => $order], null, $max)] as $call) {
                $this->assertThrows(AccessDeniedException::class, $call);
            }
            foreach ([['GET', '/billings'], ['GET', '/api/billings/' . $recorded['id'] . '/files/' . $fileId], ['POST', '/api/billings/record'], ['GET', '/api/billings/order/' . $order]] as [$method, $path]) {
                $required = AuthorizationPolicy::required(new Request($method, $path, [], [], [], ''));
                $this->assertTrue(in_array('commercial.read', $required, true), 'Kaufmännisch: ' . $path);
                $this->assertTrue(!\App\Security\RolePermissions::allows('technician', $required[0]), 'Monteur gesperrt: ' . $path);
            }
            $documents = new DocumentService($pdo, new AttachmentRepository($pdo), new DocumentRepository($pdo), $env['store']);
            $types = static fn (array $actor): array => array_column($documents->page(['type' => 'billing_invoice'], $actor)['items'], 'type');
            $this->assertSame(['billing_invoice'], $types($office), 'Rechnungs-PDF in der Dokumentenübersicht.');
            $this->assertSame(['billing_invoice'], array_column($documents->page(['order' => $order], $office)['items'], 'type'), 'Auch im Auftragskontext.');
            $this->assertSame(1, $billing->page(['q' => 'R-DOC'], $office)['total'], 'Suche nach Rechnungsnummer.');

            // Modul deaktiviert: keine neuen Vorgänge, Bestehendes lesbar, Abschluss bleibt.
            $modules->setEnabled('billing', false, true, $admin);
            $this->assertThrows(OrderValidationException::class, fn () => $billing->createDraft(['orderId' => $order], $office));
            $this->assertThrows(OrderValidationException::class, fn () => $billing->record(['orderId' => $order, 'externalNumber' => 'X', 'externalDate' => '2026-11-20', 'externalNetTotal' => '1'], null, $office));
            $this->assertSame('booked', $billing->detail($recorded['id'], $office)['status']);
            $this->assertSame([false, false], [$billing->orderOverview($order, $office)['permissions']['record'], $billing->detail($recorded['id'], $office)['permissions']['correct']]);
            $this->assertTrue($modules->blockedMessage('POST', '/api/billings/' . $recorded['id'] . '/book') === null && $modules->blockedMessage('POST', '/api/billings/' . $recorded['id'] . '/discard') === null,
                'Vorbereitete Abrechnungen bleiben abschließbar, damit der kaufmännische Abschluss nicht blockiert.');
            $this->assertTrue($modules->blockedMessage('POST', '/api/billings/record') !== null && $modules->blockedMessage('GET', '/api/billings') === null);
            $this->assertSame(null, $modules->blockedMessage('POST', '/api/orders/' . $order . '/billing/close'), 'Kaufmännischer Abschluss bleibt im Basissystem.');
            $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM billings')->fetchColumn(), 'Keine Datenverluste.');
            $modules->setEnabled('billing', true, false, $admin);

            // Bereinigung: Aufträge nur zusammen mit Abrechnungen; Rechnungs-PDFs werden mit erfasst.
            $planner = new SystemPurgePlanner($pdo, $tmp . '/documents', $tmp . '/offers');
            $selection = static fn (array $areas): array => ['areas' => $areas, 'mode' => 'all', 'from' => null, 'to' => null, 'resetNumbers' => false];
            $withoutBillings = $planner->analyze($selection(['customers', 'objects', 'orders', 'offers']));
            $this->assertTrue(str_contains(implode(' ', $withoutBillings['blockers']), 'Abrechnungen'), implode(' ', $withoutBillings['blockers']));
            $complete = $planner->analyze($selection(['customers', 'objects', 'orders', 'offers', 'billings']));
            $this->assertSame([1, 1, 1], [$complete['counts']['billings'] ?? 0, $complete['counts']['billing_files'] ?? 0, $complete['files']['count']]);
            // Löschung ausschließlich unter dem Bereinigungsschutz.
            $pdo->exec('BEGIN');
            $pdo->exec("INSERT INTO system_purge_guard (run_id) VALUES ('test')");
            foreach (['billing_files', 'billing_events', 'billing_lines', 'billings'] as $table) {
                $pdo->exec('DELETE FROM ' . $table);
            }
            $pdo->exec('ROLLBACK');
            $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM billings')->fetchColumn());
        });
    }

    /** Phase 5.2.1: bei deaktiviertem Modul vorbereitete Abrechnungen erfassen bzw. verwerfen, dann abschließen. */
    public function testDisabledModuleStillCompletesPreparedBillings(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['billing' => $billing, 'order' => $order, 'office' => $office, 'admin' => $admin, 'orders' => $orders, 'modules' => $modules] = $env;
            $first = $this->prepared($billing, $order, $office, '100.00');
            $second = $this->prepared($billing, $order, $office, '50.00');
            $modules->setEnabled('billing', false, true, $admin);
            $this->assertSame([true, true, false], [$billing->detail($first['id'], $office)['permissions']['book'], $billing->detail($first['id'], $office)['permissions']['discard'],
                $billing->detail($first['id'], $office)['permissions']['upload']]);
            $billing->book($first['id'], ['version' => $first['version'], 'externalNumber' => 'M-1', 'externalDate' => '2026-11-30', 'externalNetTotal' => '100'], null, $office);
            $billing->discard($second['id'], ['version' => $second['version'], 'reason' => 'Nicht mehr benötigt'], $office);
            $orders->changeStatus($order, 'in_progress', 'completed', true, $office);
            $orders->closeBilling($order, 'complete', '', true, $office);
            $this->assertThrows(OrderValidationException::class, fn () => $billing->createDraft(['orderId' => $order], $office), 'Neue Vorgänge bleiben gesperrt.');
        });
    }

    /** Phase 5.2.1: Bedienung – leere Zeilen, leere Entwürfe, Hinweise bei der Nacherfassung, Listensortierung, Kontext. */
    public function testEditorAndRecordingConvenience(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['billing' => $billing, 'order' => $order, 'office' => $office, 'admin' => $admin, 'orders' => $orders, 'pdo' => $pdo] = $env;
            $draft = $billing->createDraft(['orderId' => $order], $office);
            $this->assertSame([null, 0, 'Montage'], [$draft['draftNetTotal'], $draft['lineCount'], $draft['title']], 'Leerer Entwurf ohne Pseudo-0 €; Bezeichnung aus dem Auftrag.');
            $draft = $billing->updateDraft($draft['id'], ['version' => 1, 'title' => 'Montage', 'lines' => [
                ['kind' => 'manual', 'description' => '', 'quantity' => '', 'unitPrice' => ''],
                ['kind' => 'manual', 'description' => 'Arbeitszeit', 'quantity' => '6', 'unit' => 'h', 'unitPrice' => '60'],
                ['kind' => 'flat', 'description' => ' ', 'unitPrice' => ' '],
            ]], $office);
            $this->assertSame([1, '360.00', 1], [count($draft['lines']), $draft['draftNetTotal'], $draft['lineCount']], 'Leere Zeilen werden ignoriert.');
            $zero = $billing->updateDraft($draft['id'], ['version' => $draft['version'], 'title' => 'Montage', 'lines' => [['kind' => 'manual', 'description' => 'Kulanz', 'quantity' => '1', 'unitPrice' => '0']]], $office);
            $this->assertSame('0.00', $zero['draftNetTotal'], 'Tatsächliche Nullbeträge bleiben sichtbar.');

            // Sortierung nach Nummer und Rechnungsdatum (Entwürfe ohne Nummer am Ende).
            foreach (['number', 'date', 'updated', 'amount', 'customer', 'order'] as $sort) {
                $this->assertSame(1, $billing->page(['sort' => $sort, 'dir' => 'asc'], $office)['total'], 'Sortierung ' . $sort);
            }

            // Vorbereitete Abrechnung vorhanden: unabhängige Nacherfassung nur nach Bestätigung.
            $prepared = $this->prepared($billing, $order, $office, '360.00');
            $context = $billing->orderOverview($order, $office);
            $this->assertSame(['Montage', 'Regieauftrag', 'Kunde', 'customer'], [$context['order']['title'], $context['order']['typeLabel'], $context['order']['customerName'], $context['effectiveRecipient']['source']]);
            $this->assertTrue(in_array('54321 Beispielort', $context['effectiveRecipient']['addressLines'], true), 'Empfänger mit Anschrift ohne Änderungsdialog.');
            try {
                $billing->record(['orderId' => $order, 'externalNumber' => 'X-1', 'externalDate' => '2026-11-30', 'externalNetTotal' => '360'], null, $office);
                $this->assertTrue(false, 'Hinweis auf vorbereitete Abrechnung erwartet.');
            } catch (BillingConfirmationException $exception) {
                $this->assertSame(['prepared'], array_column($exception->warnings, 'key'));
            }
            $booked = $billing->book($prepared['id'], ['version' => $prepared['version'], 'externalNumber' => 'X-1', 'externalDate' => '2026-11-30', 'externalNetTotal' => '340', 'differenceKind' => 'discount', 'differenceReason' => 'Nachlass'], null, $office);
            $this->assertSame(['booked', '-20.00'], [$booked['status'], $billing->orderOverview($order, $office)['summary']['preparedDeviationNetTotal']], 'Nachlass gesondert ausgewiesen.');

            // Bewertete Rapporte nur mit Bewertungsrecht; Monteure sehen den Reiter ohnehin nicht.
            $this->assertSame([0, null], [$context['workReports']['evaluatedCount'], $context['workReports']['evaluatedNetTotal']]);

            // „Keine Abrechnung erforderlich“: Nacherfassung nur nach Bestätigung.
            $billing->deleteDraft($draft['id'], ['version' => $zero['version']], $office);
            $orders->changeStatus($order, 'in_progress', 'completed', true, $office);
            $orders->closeBilling($order, 'no_billing', 'Gewährleistung', true, $office);
            $closedAt = substr((string) $pdo->query('SELECT billing_closed_at FROM orders WHERE id = ' . $pdo->quote($order))->fetchColumn(), 0, 10);
            $this->assertThrows(BillingConfirmationException::class, fn () => $billing->record(['orderId' => $order, 'externalNumber' => 'NB-1', 'externalDate' => $closedAt, 'externalNetTotal' => '5'], null, $office));
            $this->assertSame('closed_no_billing', $billing->orderOverview($order, $admin)['summary']['state']['key']);
        });
    }

    /**
     * Phase 5.2.1: vollständiger Ablauf mit echtem Angebotsauftrag und angenommenem Nachtrag – die
     * Auftragssumme entsteht über Angebot, Abgabe, Beauftragung und Nachtragsannahme.
     */
    public function testOfferOrderWithAcceptedAddendumFullFlow(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['billing' => $billing, 'office' => $office, 'orders' => $orders, 'offers' => $offers, 'customer' => $customer, 'pdo' => $pdo] = $env;
            $offerId = $offers->createDraft(null, 'Elektroinstallation', $customer);
            $loaded = $offers->loadDraft($offerId);
            $loaded['offer']['nodes'] = [$this->position('1000.00')];
            $etag = $offers->saveDraft($offerId, $loaded['offer'], $loaded['etag']);
            $offers->submitOffer($offerId, $etag, null, '2026-11-10', true);
            $offers->changeStatus($offerId, 'submitted', 'commissioned');
            $order = (string) $orders->createFromOffer($offerId)['id'];
            $change = $orders->createChangeOrder($order, 'Zusätzliche Steckdosen');
            $changeLoaded = $offers->loadDraft($change['id']);
            $changeLoaded['offer']['nodes'] = [$this->position('250.00')];
            $changeEtag = $offers->saveDraft($change['id'], $changeLoaded['offer'], $changeLoaded['etag']);
            $offers->submitOffer($change['id'], $changeEtag, null, '2026-11-12', true);
            $orders->acceptChangeOrder($change['id'], 'submitted');

            $overview = $billing->orderOverview($order, $office);
            $this->assertSame(['offer', 'Angebotsauftrag', '1000.00', '250.00', '1250.00', '1250.00'], [$overview['orderType'], $overview['order']['typeLabel'],
                $overview['summary']['originalNetTotal'], $overview['summary']['acceptedAddendaNetTotal'], $overview['summary']['currentContractNetTotal'], $overview['summary']['remainingContractNetTotal']]);

            // Abschlag, Schlussbetrag mit Nachlass, Überschreitung nur nach Bestätigung.
            $progress = $billing->createDraft(['orderId' => $order, 'kind' => 'progress', 'amount' => '500'], $office);
            $progress = $billing->prepare($progress['id'], ['version' => $progress['version']], $office);
            $billing->book($progress['id'], ['version' => $progress['version'], 'externalNumber' => 'AR-1', 'externalDate' => '2026-11-20', 'externalNetTotal' => '500'], null, $office);
            $rest = $this->prepared($billing, $order, $office, '750.00');
            $billing->book($rest['id'], ['version' => $rest['version'], 'externalNumber' => 'R-2', 'externalDate' => '2026-12-05', 'externalNetTotal' => '730', 'differenceKind' => 'discount', 'differenceReason' => 'Nachlass 20 €'], null, $office);
            $summary = $billing->orderOverview($order, $office)['summary'];
            // Phase 5.3.1: Die ausdrücklich als Preisnachlass eingeordnete Unterschreitung ist gewährt und nie offen.
            $this->assertSame(['1230.00', '500.00', '0.00', '-20.00', '0.00', '20.00'], [$summary['invoicedNetTotal'], $summary['progressNetTotal'], $summary['remainingContractNetTotal'],
                $summary['preparedDeviationNetTotal'], $summary['preparedNetTotal'], $summary['reductionNetTotal']], 'Restwert = Auftragswert − berechnet − Nachlass; Nachlass gesondert.');
            $over = $billing->createDraft(['orderId' => $order], $office);
            $over = $billing->updateDraft($over['id'], ['version' => $over['version'], 'title' => 'Mehrleistung', 'lines' => [['kind' => 'flat', 'description' => 'Mehrleistung', 'unitPrice' => '100']]], $office);
            $this->assertThrows(BillingConfirmationException::class, fn () => $billing->prepare($over['id'], ['version' => $over['version']], $office));
            $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM billings WHERE status = 'draft'")->fetchColumn(), 'Ohne Bestätigung nichts vorbereitet.');
        });
    }

    /** @return array<string,mixed> */
    private function position(string $price): array
    {
        return [
            'id' => Uuid::v4(), 'type' => 'position', 'positionType' => 'normal', 'workStatus' => 'done',
            'shortText' => 'Leistung', 'longText' => '', 'quantity' => '1.000', 'unit' => 'Stk.',
            'manualUnitPrice' => $price, 'components' => [],
        ];
    }

    /** Vorbereitete Rechnung über einen Pauschalbetrag. @param array<string,mixed> $office @return array<string,mixed> */
    private function prepared(BillingService $billing, string $order, array $office, string $amount): array
    {
        $draft = $billing->createDraft(['orderId' => $order, 'kind' => 'invoice'], $office);
        $draft = $billing->updateDraft($draft['id'], ['version' => $draft['version'], 'title' => 'Rechnung', 'lines' => [['kind' => 'flat', 'description' => 'Leistung', 'unitPrice' => $amount]]], $office);
        return $billing->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $office);
    }

    /** Auftrag mit vereinbarter Summe (Angebotsauftrag simuliert über den Listenwert). @param array<string,mixed> $env */
    private function orderWithContract(array $env, string $total): string
    {
        $order = (string) $env['orders']->createRegie(['customerId' => $env['customer'], 'title' => 'Vertrag', 'orderDate' => '2026-11-01'])['id'];
        $env['pdo']->prepare('UPDATE orders SET original_net_total = :total WHERE id = :id')->execute(['total' => $total, 'id' => $order]);
        return $order;
    }

    /** @return array{path:string,name:string} */
    private function pdf(string $tmp): array
    {
        $path = $tmp . '/upload-' . bin2hex(random_bytes(4));
        file_put_contents($path, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        return ['path' => $path, 'name' => 'Rechnung.pdf'];
    }

    private function withEnvironment(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-billing-' . bin2hex(random_bytes(6));
        mkdir($tmp . '/documents', 0770, true);
        mkdir($tmp . '/offers', 0770, true);
        try {
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            self::useReleasedOrderVisibility($pdo);
            $customer = self::insertCustomer($pdo, ['customer_number' => 'K1', 'company_name' => 'Kunde', 'street' => 'Hauptstraße', 'house_number' => '5', 'postal_code' => '54321', 'city' => 'Beispielort']);
            $offers = new OfferRepository($pdo);
            $validator = new OfferValidator();
            $calculator = new OfferCalculator(new PriceCalculator());
            $numbers = new NumberRangeRepository($pdo);
            $offerService = new OfferService($pdo, new ObjectLookupRepository($pdo), $offers, new OfferJsonStore($tmp . '/offers', $validator), $calculator, $numbers,
                new OfferPdfService($pdo, new DocumentSettingsRepository($pdo), $validator, $calculator));
            $orders = new OrderService($pdo, new OrderRepository($pdo), $offers, $offerService, $numbers);
            $order = (string) $orders->createRegie(['customerId' => $customer, 'title' => 'Montage', 'orderDate' => '2026-11-01'])['id'];
            $orders->changeStatus($order, 'open', 'in_progress');
            $store = new AttachmentStore($tmp . '/documents');
            $modules = new ModuleService($pdo);
            $test([
                'pdo' => $pdo, 'tmp' => $tmp, 'store' => $store, 'modules' => $modules, 'orders' => $orders, 'order' => $order, 'customer' => $customer, 'offers' => $offerService,
                'office' => $this->user($pdo, 'office'), 'admin' => $this->user($pdo, 'admin'), 'max' => $this->user($pdo, 'technician'),
                'billing' => new BillingService($pdo, new BillingRepository($pdo), $numbers, $store, $modules),
            ]);
        } finally {
            $pdo = null;
            $this->remove($tmp);
        }
    }

    /** @return array{id:string,role:string} */
    private function user(PDO $pdo, string $role): array
    {
        $id = Uuid::v4();
        $pdo->prepare("INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES(:id,:username,'hash',:name,:role,1,'2026-11-01T08:00:00Z','2026-11-01T08:00:00Z')")
            ->execute(['id' => $id, 'username' => $role . '-' . substr($id, 0, 8), 'name' => ucfirst($role), 'role' => $role]);
        return ['id' => $id, 'role' => $role];
    }

    private function remove(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
