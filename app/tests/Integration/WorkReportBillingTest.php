<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\BillingService;
use App\Application\ModuleService;
use App\Application\OfferPdfService;
use App\Application\OfferService;
use App\Application\OrderService;
use App\Application\WorkReportService;
use App\Domain\Billing\BillingConfirmationException;
use App\Domain\Billing\WorkReportBillingState;
use App\Domain\Calculation\PriceCalculator;
use App\Domain\Offer\OfferCalculator;
use App\Domain\Offer\OfferValidator;
use App\Domain\Order\OrderValidationException;
use App\Http\AccessDeniedException;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\AttachmentStore;
use App\Infrastructure\Persistence\BillingRepository;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Infrastructure\Persistence\OfferJsonStore;
use App\Infrastructure\Persistence\OfferRepository;
use App\Infrastructure\Persistence\OrderRepository;
use App\Infrastructure\Persistence\ObjectLookupRepository;
use App\Infrastructure\Persistence\WorkReportRepository;
use App\Support\Uuid;
use App\Tests\TestCase;
use PDO;
use PDOException;

/**
 * Phase 5.4 (vorgezogen): Rapportabrechnung – Entwurf aus Rapporten, Reservierung beim Vorbereiten,
 * Teilabrechnung, nachträgliche Zuordnung zu erfassten Rechnungen, Abrechnungsarten, Korrekturrapporte.
 * Alle Daten sind Testdaten; das Abnahmebeispiel wird nachgestellt, nicht fest codiert.
 */
final class WorkReportBillingTest extends TestCase
{
    /** Abnahmefall: bewerteter Rapport mit zwei Leistungstagen direkt als Entwurf (6 h × 60,00 € = 360,00 €). */
    public function testAcceptanceCaseDraftDirectlyFromEvaluatedReport(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['billing' => $billing, 'reports' => $reports, 'office' => $office, 'order' => $order, 'pdo' => $pdo] = $env;
            $report = $this->evaluatedReport($env, [['2026-10-30', '4', 'Messung'], ['2026-10-31', '2', 'Protokolle']], [['Arbeitszeit Monteur', '6', 'h', '60.00']]);

            $state = $billing->workReportBilling($report['id'], $office);
            $this->assertSame(['billable', '360.00', '360.00', true], [$state['billingStatus'], $state['evaluatedAmount'], $state['availableAmount'], $state['permissions']['create']]);
            $overview = $billing->orderWorkReports($order, $office);
            $this->assertSame([$report['id']], array_column(array_filter($overview['reports'], static fn (array $row): bool => $row['selectable']), 'id'));
            $this->assertTrue($overview['reports'][0]['fullyAvailable'], 'Genau ein vollständig verfügbarer Rapport (Vorauswahl im Dialog).');

            $draft = $billing->fromWorkReports(['orderId' => $order, 'reportIds' => [$report['id']]], $office);
            $this->assertSame('draft', $draft['status']);
            $this->assertSame(1, count($draft['lines']));
            $line = $draft['lines'][0];
            $this->assertSame(['work_report_item', 'Arbeitszeit Monteur', '6.000', 'h', '60.00', '360.00'], [$line['kind'], $line['description'], $line['quantity'], $line['unit'], $line['unitPrice'], $line['lineTotal']]);
            $this->assertSame([$report['id'], $report['reportNumber']], [$line['workReportId'], $line['workReportNumber']], 'Herkunft bleibt je Zeile erhalten.');
            $this->assertSame(['2026-10-30', '2026-10-31'], [$draft['periodFrom'], $draft['periodTo']], 'Leistungszeitraum aus den tatsächlichen Leistungstagen.');
            $this->assertTrue(str_contains((string) $draft['title'], (string) $report['reportNumber']), 'Rapportnummer in der Bezeichnung.');
            $this->assertSame('360.00', $draft['draftNetTotal']);
            $this->assertSame([$report['id']], array_column($draft['workReports'], 'id'), 'Leistungsnachweis als verknüpftes Dokument.');
            $this->assertSame('Michael Probst Technik', $draft['recipient']['name'] ?? null, 'Rechnungsempfänger aus dem Auftrag vorbelegt.');

            // Entwürfe reservieren nichts; ein zweiter Entwurf wird angeboten statt doppelt angelegt.
            $this->assertSame('billable', $billing->workReportBilling($report['id'], $office)['billingStatus']);
            $this->assertSame([$draft['id']], array_column($billing->workReportBilling($report['id'], $office)['openDrafts'], 'id'));
            $this->assertThrows(OrderValidationException::class, fn () => $billing->fromWorkReports(['billingId' => $draft['id'], 'reportIds' => [$report['id']]], $office), 'Doppelte Übernahme in denselben Entwurf.');

            $prepared = $billing->prepare($draft['id'], ['version' => $draft['version']], $office);
            $this->assertSame('prepared', $billing->workReportBilling($report['id'], $office)['billingStatus'], 'Vorbereiten reserviert.');
            $this->assertThrows(OrderValidationException::class, fn () => $billing->fromWorkReports(['orderId' => $order, 'reportIds' => [$report['id']]], $office), 'Reservierte Leistungen nicht erneut.');
            $current = $reports->detail($report['id'], $office);
            $this->assertTrue($current['billingLocked']);
            $this->assertThrows(OrderValidationException::class, fn () => $reports->reopen($report['id'], ['version' => $current['version']], $office), 'Bewertung reservierter Leistungen gesperrt.');
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE work_reports SET status = 'submitted' WHERE id = " . $pdo->quote($report['id'])));

            $billing->book($prepared['id'], ['version' => $prepared['version'], 'externalNumber' => 'RE202611002', 'externalDate' => '2026-11-05', 'externalNetTotal' => '360'], null, $office);
            $state = $billing->workReportBilling($report['id'], $office);
            $this->assertSame(['billed', '360.00', '0.00', false], [$state['billingStatus'], $state['billedAmount'], $state['availableAmount'], $state['permissions']['create']]);
            $this->assertSame('RE202611002', $state['billings'][0]['externalNumber']);
            $totals = $billing->orderWorkReports($order, $office)['totals'];
            $this->assertSame(['360.00', '360.00', '0.00', '0.00'], [$totals['evaluatedAmount'], $totals['billedAmount'], $totals['reservedAmount'], $totals['availableAmount']]);

            // Tatsächliche Stunden bleiben für Zeiterfassung, Nachweis und Nachkalkulation unverändert.
            $this->assertSame('6.000', $reports->detail($report['id'], $office)['totalHours']);
            $this->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM work_report_labor WHERE report_id = ' . $pdo->quote($report['id']))->fetchColumn());
        });
    }

    /**
     * RC-009/RC-011: Nachträglich erfasste, bereits abgerechnete Regiearbeiten – der Auftrag bleibt durch die Abrechnung
     * „Offen“, kann aber direkt abgeschlossen werden; Löschen ist ausgeschlossen; der Rapport zeigt seinen Abrechnungsstand.
     */
    public function testOpenRegieOrderWithBilledReportCanBeCompletedDirectlyButNotDeleted(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['billing' => $billing, 'orders' => $orders, 'office' => $office, 'customer' => $customer, 'pdo' => $pdo] = $env;
            // Rapport ohne Auftrag; beim Einreichen wird der Regieauftrag automatisch angelegt und bleibt „Offen“.
            $service = $env['reports'];
            $draft = $service->create(['customerId' => $customer, 'workDate' => '2026-10-29'], $office);
            $saved = $service->update($draft['id'], ['version' => $draft['version'], 'workDate' => '2026-10-29', 'workDateTo' => '', 'contactPerson' => '', 'notes' => '',
                'description' => 'Montage', 'materials' => [], 'labor' => [['employeeId' => $env['employee'], 'hours' => '6', 'workDate' => '2026-10-29', 'activity' => 'Montage']]], $office);
            $submitted = $service->submit($saved['id'], ['version' => $saved['version'], 'createOrder' => true], $office);
            $order = (string) $submitted['orderId'];
            $this->assertSame('open', (string) $pdo->query('SELECT status FROM orders WHERE id = ' . $pdo->quote($order))->fetchColumn());
            $priced = $service->saveBilling($submitted['id'], ['version' => $submitted['version'], 'items' => [['type' => 'labor', 'description' => 'Arbeitszeit Monteur', 'quantity' => '6', 'unit' => 'h', 'unitPrice' => '60.00']]], $office);
            $report = $service->process($submitted['id'], ['version' => $priced['version']], $office);
            $draft = $billing->fromWorkReports(['orderId' => $order, 'reportIds' => [$report['id']]], $office);
            $prepared = $billing->prepare($draft['id'], ['version' => $draft['version']], $office);
            $billing->book($prepared['id'], ['version' => $prepared['version'], 'externalNumber' => 'RE-REGIE-1', 'externalDate' => '2026-11-05', 'externalNetTotal' => '360'], null, $office);

            $this->assertSame('open', (string) $pdo->query('SELECT status FROM orders WHERE id = ' . $pdo->quote($order))->fetchColumn(), 'Keine Statusänderung allein durch die Abrechnung.');
            $overview = $billing->orderOverview($order, $office);
            $this->assertSame(['billed', 'Vollständig abgerechnet'], [$overview['workReportBilling']['reports'][0]['billingStatus'], $overview['workReportBilling']['reports'][0]['billingStatusLabel']]);
            $totals = $overview['workReportBilling']['totals'];
            $this->assertSame(['360.00', '360.00', '0.00'], [$totals['evaluatedAmount'], $totals['billedAmount'], $totals['availableAmount']], 'Kennzahlen „Bewertete Rapporte“ und „Noch abrechenbar“.');

            $check = $orders->deletionCheck($order);
            $this->assertTrue(!$check['deletable'] && in_array('Abrechnungen vorhanden (1).', $check['blockers'], true), 'Auftrag mit erfasster Rechnung ist nicht löschbar.');
            $this->assertSame(['in_progress', 'completed'], \App\Application\OrderWorkRules::forwardTargets(['status' => 'open', 'order_type' => 'regie']));
            $this->assertSame(['in_progress'], \App\Application\OrderWorkRules::forwardTargets(['status' => 'open', 'orderType' => 'offer']), 'Angebotsaufträge weiterhin über „In Bearbeitung“.');
            $this->assertSame(['completed'], \App\Application\OrderWorkRules::forwardTargets(['status' => 'in_progress', 'order_type' => 'regie']));

            $completed = $orders->changeStatus($order, 'open', 'completed', true, $office);
            $this->assertSame('completed', $completed['status'], 'Direkter operativer Abschluss ohne Zwischenstatus.');
            $history = $pdo->query("SELECT previous_status, new_status, change_kind FROM order_status_history WHERE order_id = " . $pdo->quote($order) . " ORDER BY changed_at, rowid")->fetchAll(PDO::FETCH_NUM);
            $this->assertSame(['open', 'completed', 'advance'], end($history), 'Im Statusverlauf protokolliert.');
            $this->assertSame(null, $pdo->query('SELECT billing_closed_at FROM orders WHERE id = ' . $pdo->quote($order))->fetchColumn() ?: null, 'Kaufmännischer Abschluss bleibt getrennt.');
            $this->assertThrows(OrderValidationException::class, fn () => $orders->changeStatus($order, 'open', 'completed', true, $office), 'Veralteter Ausgangsstatus.');
        });
    }

    /** Abnahmefall (Alternative): Rapport nachträglich der bereits erfassten Rechnung RE202611001 zuordnen. */
    public function testAllocationToRecordedInvoiceKeepsInvoiceAndWorksAfterClosure(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['billing' => $billing, 'orders' => $orders, 'office' => $office, 'order' => $order, 'pdo' => $pdo] = $env;
            $report = $this->evaluatedReport($env, [['2026-10-30', '4', 'Messung'], ['2026-10-31', '2', 'Protokolle']], [['Arbeitszeit Monteur', '6', 'h', '60.00']]);
            $recorded = $billing->record(['orderId' => $order, 'kind' => 'invoice', 'externalNumber' => 'RE202611001', 'externalDate' => '2026-11-03', 'externalNetTotal' => '360'], null, $office);
            $this->assertSame('360.00', $billing->orderOverview($order, $office)['summary']['unassignedNetTotal']);
            $itemId = $billing->orderWorkReports($order, $office)['reports'][0]['items'][0]['id'];

            // Teilweise zuordnen, dann der Rest; mehrere Zuordnungen je Rapport.
            $partial = $billing->allocate($recorded['id'], ['items' => [['itemId' => $itemId, 'quantity' => '4']], 'reason' => 'Rechnung vor Einführung'], $office);
            $this->assertSame(['240.00', '360.00'], [$partial['allocatedNetTotal'], $partial['externalNetTotal']], 'Rechnungsbetrag unverändert.');
            $this->assertSame('partial', $billing->workReportBilling($report['id'], $office)['billingStatus']);
            $this->assertThrows(OrderValidationException::class, fn () => $billing->allocate($recorded['id'], ['items' => [['itemId' => $itemId, 'quantity' => '3']]], $office), 'Nicht mehr als verfügbar.');
            $billing->allocate($recorded['id'], ['items' => [['itemId' => $itemId, 'quantity' => '2']]], $office);

            $overview = $billing->orderOverview($order, $office);
            $this->assertSame(['360.00', '0.00', '360.00', 1], [$overview['summary']['invoicedNetTotal'], $overview['summary']['unassignedNetTotal'], $overview['summary']['allocatedNetTotal'], $overview['summary']['counts']['booked']], 'Kein zusätzlicher Erlös, keine neue Rechnung.');
            $this->assertSame('billed', $billing->workReportBilling($report['id'], $office)['billingStatus']);
            $this->assertSame([], array_filter($overview['workReportBilling']['reports'], static fn (array $row): bool => $row['selectable']), 'Nach vollständiger Zuordnung nicht mehr vorgeschlagen.');
            $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM billing_lines WHERE billing_id = " . $pdo->quote($recorded['id']))->fetchColumn(), 'Belegzeilen unverändert.');

            // Aufheben nur begründet als Gegenbuchung; die ursprüngliche Zuordnung bleibt sichtbar.
            $last = array_values(array_filter($billing->detail($recorded['id'], $office)['allocations'], static fn (array $entry): bool => $entry['quantity'] === '2.000'))[0];
            $this->assertThrows(OrderValidationException::class, fn () => $billing->reverseAllocation($recorded['id'], $last['id'], ['reason' => ''], $office));
            $reversed = $billing->reverseAllocation($recorded['id'], $last['id'], ['reason' => 'Falsch zugeordnet'], $office);
            $this->assertSame([3, '240.00'], [count($reversed['allocations']), $reversed['allocatedNetTotal']]);
            $this->assertThrows(\RuntimeException::class, fn () => $billing->reverseAllocation($recorded['id'], $last['id'], ['reason' => 'Nochmals'], $office));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec('DELETE FROM billing_allocations'), 'Zuordnungen sind unveränderlich.');

            // Historische Zuordnung nach dem kaufmännischen Abschluss ohne Aufhebung der Sperren.
            $orders->changeStatus($order, 'in_progress', 'completed', true, $office);
            $orders->closeBilling($order, 'complete', 'Abgerechnet', true, $office);
            $billing->allocate($recorded['id'], ['items' => [['itemId' => $itemId, 'quantity' => '2']], 'reason' => 'Nachtrag Zuordnung'], $office);
            $this->assertSame('billed', $billing->workReportBilling($report['id'], $office)['billingStatus']);
            $this->assertTrue($pdo->query('SELECT billing_closed_at FROM orders WHERE id = ' . $pdo->quote($order))->fetchColumn() !== null, 'Abschluss bleibt bestehen.');
            $this->assertThrows(OrderValidationException::class, fn () => $billing->fromWorkReports(['orderId' => $order, 'reportIds' => [$report['id']]], $office));

            // Zuordnung über den Rechnungsbetrag hinaus nur mit Bestätigung.
            $second = $this->evaluatedReportOn($env, $env['second'], [['2026-11-02', '5', 'Montage']], [['Monteur', '5', 'h', '60.00']]);
            $small = $billing->record(['orderId' => $env['second'], 'kind' => 'invoice', 'externalNumber' => 'RE-KLEIN', 'externalDate' => '2026-11-04', 'externalNetTotal' => '100'], null, $office);
            $secondItem = $billing->orderWorkReports($env['second'], $office)['reports'][0]['items'][0]['id'];
            $this->assertThrows(BillingConfirmationException::class, fn () => $billing->allocate($small['id'], ['items' => [['itemId' => $secondItem, 'quantity' => '5']]], $office));
            $this->assertSame('300.00', $billing->allocate($small['id'], ['items' => [['itemId' => $secondItem, 'quantity' => '5']], 'confirm' => true], $office)['allocatedNetTotal']);
            $this->assertSame('billed', $billing->workReportBilling($second['id'], $office)['billingStatus']);
        });
    }

    /** Teilabrechnung, Reservierung, Freigabe beim Verwerfen, Dubletten im Entwurf und konkurrierende Abrechnungen. */
    public function testPartialBillingReservationsAndConcurrency(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['billing' => $billing, 'office' => $office, 'order' => $order, 'pdo' => $pdo] = $env;
            $report = $this->evaluatedReport($env, [['2026-11-02', '6', 'Montage']], [['Monteur', '6', 'h', '60.00'], ['Kabel', '10', 'm', '2.50']]);
            $first = $billing->fromWorkReports(['orderId' => $order, 'reportIds' => [$report['id']]], $office);
            $this->assertSame(2, count($first['lines']));
            [$labor, $cable] = $first['lines'];
            $lines = static fn (array $draft, array $quantities): array => array_map(static fn (array $line, string $quantity): array => [
                'kind' => 'work_report_item', 'workReportItemId' => $line['workReportItemId'], 'description' => $line['description'], 'quantity' => $quantity,
                // Der Preis kommt immer aus der Leistungsbewertung, nie aus der Eingabe.
                'unitPrice' => '999.99',
            ], array_slice($draft['lines'], 0, count($quantities)), $quantities);
            $first = $billing->updateDraft($first['id'], ['version' => $first['version'], 'kind' => 'partial', 'title' => 'Teil 1', 'lines' => $lines($first, ['4', '10'])], $office);
            $this->assertSame(['4.000', '60.00', '240.00'], [$first['lines'][0]['quantity'], $first['lines'][0]['unitPrice'], $first['lines'][0]['lineTotal']]);

            // Zweiter Entwurf parallel: Entwürfe reservieren nichts.
            $second = $billing->createDraft(['orderId' => $order, 'kind' => 'partial', 'title' => 'Teil 2'], $office);
            $this->assertThrows(OrderValidationException::class, fn () => $billing->updateDraft($second['id'], ['version' => $second['version'], 'kind' => 'partial', 'title' => 'Teil 2',
                'lines' => [['kind' => 'work_report_item', 'workReportItemId' => $labor['workReportItemId'], 'description' => 'Monteur', 'quantity' => '4'],
                    ['kind' => 'work_report_item', 'workReportItemId' => $labor['workReportItemId'], 'description' => 'Monteur', 'quantity' => '3']]], $office), 'Dubletten im Entwurf werden zusammengerechnet.');
            $second = $billing->updateDraft($second['id'], ['version' => $second['version'], 'kind' => 'partial', 'title' => 'Teil 2',
                'lines' => [['kind' => 'work_report_item', 'workReportItemId' => $labor['workReportItemId'], 'description' => 'Monteur', 'quantity' => '4']]], $office);

            $first = $billing->prepare($first['id'], ['version' => $first['version']], $office);
            $state = $billing->workReportBilling($report['id'], $office);
            $this->assertSame(['partial', '265.00', '120.00'], [$state['billingStatus'], $state['reservedAmount'], $state['availableAmount']]);
            $this->assertThrows(OrderValidationException::class, fn () => $billing->prepare($second['id'], ['version' => $second['version']], $office), 'Konkurrierende Abrechnung: nur noch 2 h verfügbar.');
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE billings SET status = 'prepared', billing_number = 'X-1', prepared_net_total = '240.00' WHERE id = " . $pdo->quote($second['id'])), 'Datenbank sichert die Reservierung ab.');

            // Rest abrechnen: nur die verfügbare Menge wird übernommen.
            $rest = $billing->fromWorkReports(['orderId' => $order, 'reportIds' => [$report['id']], 'kind' => 'partial'], $office);
            $this->assertSame([['2.000', '120.00']], array_map(static fn (array $line): array => [$line['quantity'], $line['lineTotal']], $rest['lines']));

            // Verwerfen gibt die Reservierung frei.
            $billing->discard($first['id'], ['version' => $first['version'], 'reason' => 'Falscher Empfänger'], $office);
            $this->assertSame('billable', $billing->workReportBilling($report['id'], $office)['billingStatus']);
            $second = $billing->detail($second['id'], $office);
            $prepared = $billing->prepare($second['id'], ['version' => $second['version']], $office);
            $this->assertSame('prepared', $prepared['status']);
            $this->assertSame('partial', $billing->workReportBilling($report['id'], $office)['billingStatus']);
        });
    }

    /** Abrechnungsart je Rapport und Position, abrechenbare Menge getrennt von der bewerteten Menge. */
    public function testBillingModesAndBillableQuantity(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['billing' => $billing, 'reports' => $reports, 'office' => $office, 'order' => $order] = $env;
            $report = $this->submittedReport($env, $order, [['2026-11-03', '6', 'Fehlersuche']]);
            $this->assertThrows(OrderValidationException::class, fn () => $reports->saveBilling($report['id'], ['version' => $report['version'], 'items' => [
                ['type' => 'labor', 'description' => 'Monteur', 'quantity' => '6', 'unit' => 'h', 'unitPrice' => '60', 'billableQuantity' => '7'],
            ]], $office), 'Abrechenbar höchstens die bewertete Menge.');
            $saved = $reports->saveBilling($report['id'], ['version' => $report['version'], 'billingMode' => 'effort', 'items' => [
                ['type' => 'labor', 'description' => 'Monteur', 'quantity' => '6', 'unit' => 'h', 'unitPrice' => '60', 'billableQuantity' => '4'],
                ['type' => 'labor', 'description' => 'Nacharbeit', 'quantity' => '2', 'unit' => 'h', 'unitPrice' => '60', 'billingMode' => 'goodwill'],
            ]], $office);
            $this->assertSame(['480.00', '240.00', '4.000', 'goodwill'], [$saved['billingTotal'], $saved['billableTotal'], $saved['billing'][0]['billableQuantity'], $saved['billing'][1]['billingMode']]);
            $processed = $reports->process($report['id'], ['version' => $saved['version']], $office);
            $this->assertSame('480.00', $processed['netTotal'] ?? '480.00');
            $state = $billing->workReportBilling($report['id'], $office);
            $this->assertSame(['480.00', '240.00', '240.00'], [$state['evaluatedAmount'], $state['billableAmount'], $state['availableAmount']]);
            $draft = $billing->fromWorkReports(['orderId' => $order, 'reportIds' => [$report['id']]], $office);
            $this->assertSame([['Monteur', '4.000', '240.00']], array_map(static fn (array $line): array => [$line['description'], $line['quantity'], $line['lineTotal']], $draft['lines']), 'Kulanz wird nicht abgerechnet.');
            $this->assertSame('6.000', $reports->detail($report['id'], $office)['totalHours'], 'Geleistete Stunden bleiben vollständig erhalten.');

            // Vertraglich enthaltene Leistungen: nicht abrechenbar, nicht vorgeschlagen.
            $included = $this->submittedReport($env, $order, [['2026-11-04', '1', 'Kontrolle']]);
            $saved = $reports->saveBilling($included['id'], ['version' => $included['version'], 'billingMode' => 'included', 'items' => [
                ['type' => 'labor', 'description' => 'Kontrolle', 'quantity' => '1', 'unit' => 'h', 'unitPrice' => '60'],
            ]], $office);
            $reports->process($included['id'], ['version' => $saved['version']], $office);
            $state = $billing->workReportBilling($included['id'], $office);
            $this->assertSame(['included', '0.00', false], [$state['billingStatus'], $state['availableAmount'], $state['permissions']['create']]);
            $this->assertThrows(OrderValidationException::class, fn () => $billing->fromWorkReports(['orderId' => $order, 'reportIds' => [$included['id']]], $office));
            $this->assertSame('Vertraglich enthalten', WorkReportBillingState::STATUS_LABELS['included']);
        });
    }

    /** Korrekturrapport zu einem bereits abgerechneten Rapport (E13): nichts automatisch, nur bewusst. */
    public function testCorrectionOfBilledReportNeedsConfirmation(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['billing' => $billing, 'reports' => $reports, 'office' => $office, 'order' => $order] = $env;
            $original = $this->evaluatedReport($env, [['2026-11-05', '3', 'Montage']], [['Monteur', '3', 'h', '60.00']]);
            $draft = $billing->fromWorkReports(['orderId' => $order, 'reportIds' => [$original['id']]], $office);
            $prepared = $billing->prepare($draft['id'], ['version' => $draft['version']], $office);
            $billing->book($prepared['id'], ['version' => $prepared['version'], 'externalNumber' => 'RE-K1', 'externalDate' => '2026-11-06', 'externalNetTotal' => '180'], null, $office);

            $correction = $reports->create(['correctionOf' => $original['id'], 'confirmEvaluated' => true], $office);
            $correction = $reports->submit($correction['id'], ['version' => $correction['version'], 'confirmEvaluated' => true], $office);
            $saved = $reports->saveBilling($correction['id'], ['version' => $correction['version'], 'items' => [
                ['type' => 'labor', 'description' => 'Monteur', 'quantity' => '4', 'unit' => 'h', 'unitPrice' => '60'],
            ]], $office);
            $reports->process($correction['id'], ['version' => $saved['version']], $office);

            $overview = $billing->orderWorkReports($order, $office);
            $byId = array_column($overview['reports'], null, 'id');
            $this->assertTrue($byId[$original['id']]['superseded'], 'Ersetzte, abgerechnete Fassung bleibt sichtbar.');
            $this->assertSame('180.00', $overview['totals']['billedAmount']);
            $this->assertSame('240.00', $overview['totals']['evaluatedAmount'], 'Nur gültige Fassungen zählen als bewertet.');
            $this->assertTrue($byId[$correction['id']]['correctionOfBilled'] !== null);
            $this->assertThrows(BillingConfirmationException::class, fn () => $billing->fromWorkReports(['orderId' => $order, 'reportIds' => [$correction['id']]], $office));
            $this->assertThrows(OrderValidationException::class, fn () => $billing->fromWorkReports(['orderId' => $order, 'reportIds' => [$original['id']]], $office), 'Ersetzte Fassungen nicht abrechnen.');
            $draft = $billing->fromWorkReports(['orderId' => $order, 'reportIds' => [$correction['id']], 'confirm' => true], $office);
            // Nur die Differenz (1 h) bewusst abrechnen; Vorbereiten fragt erneut nach.
            $draft = $billing->updateDraft($draft['id'], ['version' => $draft['version'], 'kind' => 'invoice', 'title' => 'Differenz',
                'lines' => [['kind' => 'work_report_item', 'workReportItemId' => $draft['lines'][0]['workReportItemId'], 'description' => 'Monteur (Differenz)', 'quantity' => '1']]], $office);
            $this->assertThrows(BillingConfirmationException::class, fn () => $billing->prepare($draft['id'], ['version' => $draft['version']], $office));
            $this->assertSame('prepared', $billing->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $office)['status']);
        });
    }

    /** Ungeprüfte Altaufträge, Rechte, Bewertungsänderung nach Übernahme und Listenfilter. */
    public function testLegacyOrdersRightsStaleLinesAndListFilter(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['billing' => $billing, 'reports' => $reports, 'office' => $office, 'max' => $max, 'order' => $order, 'pdo' => $pdo] = $env;
            $report = $this->evaluatedReport($env, [['2026-11-06', '2', 'Prüfung']], [['Monteur', '2', 'h', '60.00']]);
            $this->assertThrows(AccessDeniedException::class, fn () => $billing->workReportBilling($report['id'], $max));
            $this->assertThrows(AccessDeniedException::class, fn () => $billing->fromWorkReports(['orderId' => $order, 'reportIds' => [$report['id']]], $max));

            // Entwurf übernimmt die Bewertung; wird sie danach geändert, ist die Zeile veraltet und blockiert das Vorbereiten.
            $draft = $billing->fromWorkReports(['orderId' => $order, 'reportIds' => [$report['id']]], $office);
            $current = $reports->detail($report['id'], $office);
            $reopened = $reports->reopen($report['id'], ['version' => $current['version']], $office);
            $this->assertThrows(OrderValidationException::class, fn () => $billing->prepare($draft['id'], ['version' => $draft['version']], $office), 'Nicht bewertet: kein Vorbereiten.');
            $saved = $reports->saveBilling($report['id'], ['version' => $reopened['version'], 'items' => [['type' => 'labor', 'description' => 'Monteur', 'quantity' => '2', 'unit' => 'h', 'unitPrice' => '65']]], $office);
            $reports->process($report['id'], ['version' => $saved['version']], $office);
            $this->assertTrue($billing->detail($draft['id'], $office)['lines'][0]['stale']);
            $this->assertThrows(OrderValidationException::class, fn () => $billing->prepare($draft['id'], ['version' => $draft['version']], $office));

            // Listenfilter nach Abrechnungsstand (nur mit Preisrecht).
            $open = $reports->page(['billing' => 'open'], $office);
            $this->assertSame([$report['id']], array_column($open['items'], 'id'));
            $this->assertSame(0, $reports->page(['billing' => 'billed'], $office)['total']);

            // Ungeprüfter Altauftrag: zuerst bestehende Rechnungen klären; Zuordnung bleibt möglich.
            $pdo->prepare('UPDATE orders SET billing_review_required = 1 WHERE id = :id')->execute(['id' => $order]);
            $this->assertThrows(OrderValidationException::class, fn () => $billing->fromWorkReports(['orderId' => $order, 'reportIds' => [$report['id']]], $office));
            $this->assertTrue($billing->orderWorkReports($order, $office)['reviewPending']);
            $recorded = $billing->record(['orderId' => $order, 'kind' => 'invoice', 'externalNumber' => 'ALT-1', 'externalDate' => '2026-11-07', 'externalNetTotal' => '130'], null, $office);
            $itemId = $billing->orderWorkReports($order, $office)['reports'][0]['items'][0]['id'];
            $this->assertSame('130.00', $billing->allocate($recorded['id'], ['items' => [['itemId' => $itemId, 'quantity' => '2']]], $office)['allocatedNetTotal']);
            $this->assertSame(1, $reports->page(['billing' => 'billed'], $office)['total']);
        });
    }

    // -------------------------------------------------------------------------

    /**
     * @param array<string,mixed> $env
     * @param list<array{0:string,1:string,2:string}> $labor [Datum, Stunden, Tätigkeit]
     * @param list<array{0:string,1:string,2:string,3:string}> $items [Bezeichnung, Menge, Einheit, Preis]
     * @return array<string,mixed>
     */
    private function evaluatedReport(array $env, array $labor, array $items): array
    {
        return $this->evaluatedReportOn($env, (string) $env['order'], $labor, $items);
    }

    /** @param array<string,mixed> $env @return array<string,mixed> */
    private function evaluatedReportOn(array $env, string $order, array $labor, array $items): array
    {
        $report = $this->submittedReport($env, $order, $labor);
        $saved = $env['reports']->saveBilling($report['id'], ['version' => $report['version'], 'items' => array_map(static fn (array $item): array => [
            'type' => $item[2] === 'h' ? 'labor' : 'material', 'description' => $item[0], 'quantity' => $item[1], 'unit' => $item[2], 'unitPrice' => $item[3],
        ], $items)], $env['office']);
        return $env['reports']->process($report['id'], ['version' => $saved['version']], $env['office']);
    }

    /** @param array<string,mixed> $env @param list<array{0:string,1:string,2:string}> $labor @return array<string,mixed> */
    private function submittedReport(array $env, string $order, array $labor): array
    {
        $service = $env['reports'];
        $draft = $service->create(['orderId' => $order, 'workDate' => $labor[0][0]], $env['office']);
        $saved = $service->update($draft['id'], [
            'version' => $draft['version'], 'workDate' => $labor[0][0], 'workDateTo' => '', 'contactPerson' => '', 'notes' => '',
            'description' => 'Messung und Dokumentation', 'materials' => [],
            'labor' => array_map(static fn (array $row): array => ['employeeId' => $env['employee'], 'hours' => $row[1], 'workDate' => $row[0], 'activity' => $row[2]], $labor),
        ], $env['office']);
        return $service->submit($saved['id'], ['version' => $saved['version']], $env['office']);
    }

    /** @param callable(array<string,mixed>):void $test */
    private function withEnvironment(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-work-report-billing-' . bin2hex(random_bytes(6));
        mkdir($tmp . '/documents', 0770, true);
        mkdir($tmp . '/offers', 0770, true);
        try {
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            self::useReleasedOrderVisibility($pdo);
            [$object, $customer] = self::objectAndCustomer($pdo, 'BG Verkehr Tübingen', 'Michael Probst Technik');
            $employee = Uuid::v4();
            $pdo->prepare("INSERT INTO employees(id,display_name,hourly_cost_rate,active,created_at,updated_at) VALUES(:id,'Monteur Test','40.0000',1,'2026-10-01T00:00:00Z','2026-10-01T00:00:00Z')")
                ->execute(['id' => $employee]);
            $offers = new OfferRepository($pdo);
            $validator = new OfferValidator();
            $calculator = new OfferCalculator(new PriceCalculator());
            $numbers = new NumberRangeRepository($pdo);
            $offerService = new OfferService($pdo, new ObjectLookupRepository($pdo), $offers, new OfferJsonStore($tmp . '/offers', $validator), $calculator, $numbers,
                new OfferPdfService($pdo, new DocumentSettingsRepository($pdo), $validator, $calculator));
            $orders = new OrderService($pdo, new OrderRepository($pdo), $offers, $offerService, $numbers);
            $order = (string) $orders->createRegie(['customerId' => $customer, 'objectId' => $object, 'title' => 'Messung & Dokumentation neuer UV8.1 Praxis', 'orderDate' => '2026-10-28'])['id'];
            $orders->changeStatus($order, 'open', 'in_progress');
            $second = (string) $orders->createRegie(['customerId' => $customer, 'title' => 'Zweiter Regieauftrag', 'orderDate' => '2026-10-28'])['id'];
            $orders->changeStatus($second, 'open', 'in_progress');
            $test([
                'pdo' => $pdo, 'orders' => $orders, 'order' => $order, 'second' => $second, 'customer' => $customer, 'employee' => $employee,
                'office' => $this->user($pdo, 'office'), 'max' => $this->user($pdo, 'technician'),
                'reports' => new WorkReportService($pdo, new WorkReportRepository($pdo), new OrderRepository($pdo), $numbers, new PriceCalculator(), null, $orders),
                'billing' => new BillingService($pdo, new BillingRepository($pdo), $numbers, new AttachmentStore($tmp . '/documents'), new ModuleService($pdo)),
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
        $pdo->prepare("INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES(:id,:username,'hash',:name,:role,1,'2026-10-01T08:00:00Z','2026-10-01T08:00:00Z')")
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
