<?php

declare(strict_types=1);

namespace App\Tests\Integration;

require_once __DIR__ . '/MeasurementPractice.php';

use App\Application\DocumentArchive;
use App\Application\DocumentSettingsService;
use App\Application\PdfTemplates;
use App\Application\ServiceStatementPdfService;
use App\Domain\Billing\ServiceStatement;
use App\Domain\Order\OrderValidationException;
use App\Http\AccessDeniedException;
use App\Http\Request;
use App\Infrastructure\Persistence\AttachmentStore;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use App\Infrastructure\Persistence\GeneratedDocumentRepository;
use App\Infrastructure\Pdf\SimplePdf;
use App\Security\AuthorizationPolicy;
use App\Security\RolePermissions;
use App\Tests\TestCase;
use Brick\Math\BigDecimal;

/**
 * Phase 5.7.2: Leistungsaufstellung als Anlage zur externen Rechnung am Praxisfall AU202612001
 * (ausschließlich Testdaten). Werte: AM1 2.984,20 · AM2 1.964,94 · AM3 454,20 · Rapport 350,00 = 5.753,34 €.
 */
final class ServiceStatementTest extends TestCase
{
    use MeasurementPractice;

    private int $counter = 0;

    /** Teilrechnung AM2 + AM3 (2.419,14), danach Schlussrechnung über die verbleibenden 3.334,20 in beiden Varianten. */
    public function testPartialInvoiceThenFinalInBothVariants(): void
    {
        $this->withPractice(function (array $env): void {
            $this->fullPractice($env);
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $items = [...$this->items($view, $this->rootOf($view, '2026-12-17')), ...$this->items($view, $this->rootOf($view, '2026-12-20'))];
            $partial = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'kind' => 'partial', 'items' => $items], $env['office']);
            $this->assertSame('2419.14', $partial['draftNetTotal']);
            $preview = $this->model($env, $partial['id']);
            $this->assertSame(['2419.14', 'partial', []], [$preview['amount'], $preview['kind'], $preview['warnings']]);
            $this->bookBilling($env, $partial, 'TR');
            $model = $this->model($env, $partial['id']);
            $this->assertSame([['Summe der Leistungen netto', '2419.14', 'total']], $model['summary'], 'Teilrechnung: nur die enthaltenen Leistungen, keine Umsatzsteuer.');
            $this->assertSame(1, count($model['sections']), 'Eine Leistungsgrundlage.');
            $this->assertTrue(str_starts_with($model['sections'][0]['label'], 'Auftragsgrundlage'), 'Grundlage benannt.');
            $evidence = array_combine(array_column($model['evidence'], 0), array_column($model['evidence'], 1));
            $this->assertSame(2, count(explode(', ', $evidence['Aufmaße'] ?? '')), 'Aufmaße AM2 und AM3 als Nachweis, kompakt in einer Zeile.');
            $this->assertSame(1, preg_match('/^AM\S+ vom 17\.12\.2026, AM\S+ vom 20\.12\.2026$/u', $evidence['Aufmaße']), 'Chronologisch mit vollständigem Datum: ' . $evidence['Aufmaße']);
            $this->assertSame(['1 Vorarbeiten und Schlitze', '2 Leitungen'], array_map(static fn (array $row): string => $row['number'] . ' ' . $row['text'],
                array_values(array_filter($model['sections'][0]['rows'], static fn (array $row): bool => $row['type'] === 'title'))), 'LV-Struktur mit Titeln.');

            $final = $env['billing']->createDraft(['orderId' => $env['orderId'], 'kind' => 'final'], $env['office']);
            $this->assertSame('3334.20', $final['draftNetTotal'], 'Verbleibende Leistungen AM1 + Rapport.');
            $prepared = $env['billing']->prepare($final['id'], ['version' => $final['version'], 'confirm' => true], $env['office']);

            $total = $this->model($env, $final['id']);
            $this->assertSame(ServiceStatement::TOTAL, $total['variant'], 'Standard der Schlussrechnung: Gesamtleistung.');
            $partialNumber = (string) $env['billing']->statementSource($partial['id'], $env['office'])['billing']['externalNumber'];
            $this->assertSame(['Gesamtleistung netto' => '5753.34', 'Teilrechnung ' . $partialNumber . ' vom 22.12.2026' => '-2419.14', 'Verbleibende Leistung netto' => '3334.20',
                'Verbleibender Rechnungsbetrag netto' => '3334.20'], $this->summary($total), 'Frühere Rechnung einzeln mit Nummer, Datum und wirksamem Betrag.');
            $this->assertConsistent($total);
            // Gleiche Position aus zwei Aufmaßen zusammengefasst (1.02: 50 + 50 m).
            $this->assertSame(['100.000'], array_column($this->positions($total, '1.02'), 'quantity'));
            // Zum Vertragspreis anerkannte Mehrmenge teilt sich die Preisgrundlage mit der Vertragsmenge (eine Abrechnungszeile,
            // kein eigener Entscheidungsbezug): eine Zeile ohne Folgezeile. Folgezeilen bei abweichendem Preis: ServiceStatementModelTest.
            $quantities = array_column($this->positions($total, '1.03'), 'quantity');
            $this->assertSame(['72.000'], $quantities, 'Gleiche Preisgrundlage: eine Zeile. ' . json_encode($quantities));
            $this->assertSame('72.000', (string) array_reduce($quantities, static fn (BigDecimal $sum, string $q): BigDecimal => $sum->plus($q), BigDecimal::zero())->toScale(3));
            $reports = array_values(array_filter($total['sections'], static fn (array $section): bool => $section['kind'] === 'report'));
            $this->assertSame(['350.00'], array_column($reports, 'total'), 'Rapport als eigener Abschnitt.');
            $this->assertTrue(str_starts_with($reports[0]['label'], 'Rapport RP'), 'Rapportnummer im Abschnitt.');
            $this->assertTrue(in_array(true, array_map(static fn (array $pair): bool => $pair[0] === 'Berücksichtigt' && str_starts_with($pair[1], 'Teilrechnung ' . $partialNumber . ' vom 22.12.2026'), $total['evidence']), true));
            $this->assertSame(['Summe Auftragsgrundlage'], array_values(array_unique(array_column(array_filter($total['sections'], static fn (array $section): bool => $section['kind'] === 'positions'), 'sumLabel'))));

            $remaining = $this->model($env, $final['id'], ServiceStatement::REMAINING);
            $this->assertSame(['Leistungen dieser Rechnung netto' => '3334.20', 'Verbleibender Rechnungsbetrag netto' => '3334.20'], $this->summary($remaining));
            $this->assertSame(['50.000'], array_column($this->positions($remaining, '1.02'), 'quantity'), 'Restleistung: nur die Menge dieser Rechnung (AM1).');
            $this->assertTrue(str_contains(implode(' ', $remaining['notes']), 'Bereits mit früheren Rechnungen abgerechnet: 2.419,14 € netto'), 'Hinweis auf früher Abgerechnetes.');
            $this->assertSame($this->summary($total)['Verbleibender Rechnungsbetrag netto'], $this->summary($remaining)['Verbleibender Rechnungsbetrag netto'], 'Beide Varianten: gleicher Rechnungsbetrag.');
            $this->assertSame([], array_values(array_filter($this->positions($total, '1.02'), static fn (array $row): bool => $row['quantity'] !== '100.000')), 'Keine Leistung doppelt.');

            $text = $total['text'];
            $this->assertSame(['3.334,20 €', '3334,20'], [$text['amount'], $text['amountPlain']]);
            $this->assertTrue(str_contains($text['description'], 'Schlussrechnung zu Auftrag ') && str_contains($text['description'], 'Anlage ' . $prepared['number'])
                && str_contains($text['description'], 'Rapport RP') && str_contains($text['description'], '„Vorarbeiten und Schlitze“'), $text['description']);

            foreach (PdfTemplates::LABELS as $template => $label) {
                $pdf = $this->statements($env)->pdf($final['id'], $env['office'], null, $template)['pdf'];
                $this->assertTrue(str_contains($pdf, $this->tj('Leistungsaufstellung')) && str_contains($pdf, $this->tj('Verbleibender Rechnungsbetrag netto')), $label);
                $this->assertTrue(str_contains($pdf, $this->tj('3.334,20 €')) && str_contains($pdf, $this->tj('5.753,34 €')), $label . ': Summen.');
                foreach (['Umsatzsteuer 19', 'Zahlbar', 'Kostenpreis', 'costPrice', 'Deckungsbeitrag', 'ENTWURF'] as $forbidden) {
                    $this->assertTrue(!str_contains($pdf, $forbidden), $label . ': kein ' . $forbidden);
                }
            }
        });
    }

    /** Abschläge 1.000 (in Calight vorbereitet) und 1.500 (nacherfasst) → Schlussrechnung 3.253,34 ohne frühere Rechnungen. */
    public function testProgressInvoicesAndFinal(): void
    {
        $this->withPractice(function (array $env): void {
            $this->fullPractice($env);
            $progress = $env['billing']->createDraft(['orderId' => $env['orderId'], 'kind' => 'progress', 'amount' => '1000'], $env['office']);
            $this->bookBilling($env, $progress, 'AB');
            $model = $this->model($env, $progress['id']);
            $this->assertSame(['progress', '1000.00', [['Abschlag netto', '1000.00', 'total']]], [$model['kind'], $model['amount'], $model['summary']]);
            $this->assertSame(1, count($model['sections'][0]['rows']), 'Abschlag: schlanke Darstellung ohne künstliche Leistungen.');
            $this->assertTrue(str_starts_with($model['text']['description'], 'Abschlagsrechnung zu Auftrag '), $model['text']['description']);
            $recorded = (string) $env['billing']->record(['orderId' => $env['orderId'], 'kind' => 'progress', 'externalNumber' => 'AB-NACH', 'externalDate' => '2026-12-12',
                'externalNetTotal' => '1500.00', 'confirm' => true], null, $env['office'])['id'];
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->statementSource($recorded, $env['office']), 'Nacherfasst: keine Einzelpositionen.');
            $this->assertSame(false, $env['billing']->detail($recorded, $env['office'])['statement']['available']);

            $final = $env['billing']->createDraft(['orderId' => $env['orderId'], 'kind' => 'final'], $env['office']);
            $this->assertSame('3253.34', $final['draftNetTotal']);
            $env['billing']->prepare($final['id'], ['version' => $final['version'], 'confirm' => true], $env['office']);
            foreach ([ServiceStatement::TOTAL, ServiceStatement::REMAINING] as $variant) {
                $model = $this->model($env, $final['id'], $variant);
                $summary = $this->summary($model);
                $this->assertSame('3253.34', $summary['Verbleibender Rechnungsbetrag netto'], $variant);
                $this->assertSame(false, isset($summary['Verbleibende Leistung netto']), 'Keine frühere Rechnung: keine Nullzeile.');
                $deductions = array_filter($summary, static fn (string $label): bool => str_starts_with($label, 'Abschlag'), ARRAY_FILTER_USE_KEY);
                $values = array_values(array_map('strval', $deductions));
                sort($values, SORT_STRING);
                $this->assertSame(['-1000.00', '-1500.00'], $values, 'Abschläge mit Beleg, je einmal: ' . json_encode($deductions, JSON_UNESCAPED_UNICODE));
                $this->assertSame(1, count(array_filter(array_keys($deductions), static fn (string $label): bool => $label === 'Abschlag AB-NACH vom 12.12.2026')), 'Belegnummer und Datum vollständig.');
                $this->assertSame('-2500.00', $summary['Summe verrechneter Abschläge'] ?? null, 'Zwischensumme bei mehreren Abschlägen.');
                $this->assertConsistent($model);
            }
            $this->assertSame('5753.34', $this->summary($this->model($env, $final['id']))['Gesamtleistung netto']);
            $this->assertTrue(str_contains($this->model($env, $final['id'])['text']['description'], 'Abzüglich verrechneter Abschläge'));
        });
    }

    /** Schlussrechnung über 0,00 €, Archiv: unveränderliches Original, einmalige Ausgaben ohne Archivierung, Rechnungsangaben. */
    public function testZeroFinalAndArchivedOriginal(): void
    {
        $this->withPractice(function (array $env): void {
            $this->fullPractice($env);
            $env['billing']->record(['orderId' => $env['orderId'], 'kind' => 'progress', 'externalNumber' => 'AB-1', 'externalDate' => '2026-12-12',
                'externalNetTotal' => '5753.34', 'confirm' => true], null, $env['office']);
            $final = $env['billing']->createDraft(['orderId' => $env['orderId'], 'kind' => 'final'], $env['office']);
            $this->assertSame('0.00', $final['draftNetTotal']);
            $draftPdf = $this->statements($env)->pdf($final['id'], $env['office'])['pdf'];
            $this->assertTrue(str_contains($draftPdf, '(ENTWURF) Tj') && $this->archived($env) === 0, 'Entwurf: Vorschau, nicht archiviert.');
            $prepared = $env['billing']->prepare($final['id'], ['version' => $final['version'], 'confirm' => true], $env['office']);
            $this->assertSame('0.00', $this->summary($this->model($env, $final['id']))['Verbleibender Rechnungsbetrag netto'], 'Endsumme 0,00 € bleibt sichtbar.');
            // 5.7.2.1: Die Datengrundlage ist mit dem Vorbereiten festgeschrieben, auch wenn die PDF erst später abgerufen wird.
            $frozen = $env['billing']->statementSource($final['id'], $env['office']);
            $this->assertTrue(is_string($env['pdo']->query("SELECT statement_snapshot FROM billings WHERE id = " . $env['pdo']->quote($final['id']))->fetchColumn()), 'Snapshot beim Vorbereiten.');
            $env['pdo']->prepare('UPDATE objects SET name = :name WHERE id = (SELECT object_id FROM orders WHERE id = :order)')
                ->execute(['name' => 'Nachträglich umbenanntes Objekt', 'order' => $env['orderId']]);
            $this->assertSame($frozen['order'], $env['billing']->statementSource($final['id'], $env['office'])['order'], 'Spätere Stammdatenänderung wirkt nicht.');

            $original = $this->statements($env)->pdf($final['id'], $env['office']);
            $this->assertSame(1, $this->archived($env));
            $this->assertTrue(!str_contains($original['pdf'], 'umbenanntes Objekt'), 'Erster Abruf nach Stammdatenänderung zeigt den Stand vom Vorbereiten.');
            $this->assertTrue(str_contains($original['fileName'], 'Leistungsaufstellung_Gesamtleistung') && str_contains($original['fileName'], (string) $prepared['number']), $original['fileName']);
            (new DocumentSettingsService(new DocumentSettingsRepository($env['pdo'])))->save(['companyName' => 'Geänderte Firma', 'accentColor' => '#aa0000', 'pdfTemplates' => ['service_statement' => 'classic']]);
            $this->assertSame($original['pdf'], $this->statements($env)->pdf($final['id'], $env['office'])['pdf'], 'Archiviertes Original bleibt trotz geänderter Einstellungen.');
            $once = $this->statements($env)->pdf($final['id'], $env['office'], null, PdfTemplates::COMPACT);
            $this->assertTrue($once['pdf'] !== $original['pdf'] && str_ends_with($once['fileName'], '_Kompakt.pdf') && $this->archived($env) === 1, 'Einmalige Vorlage: nicht archiviert.');

            $env['billing']->book($final['id'], ['version' => $prepared['version'], 'externalNumber' => 'SR-0', 'externalDate' => '2026-12-23', 'externalNetTotal' => '0.00', 'confirm' => true], null, $env['office']);
            $this->assertSame($original['pdf'], $this->statements($env)->pdf($final['id'], $env['office'])['pdf'], 'Erfassen der Rechnung ändert das Original nicht.');
            $withInvoice = $this->statements($env)->pdf($final['id'], $env['office'], null, null, true);
            $this->assertTrue(str_contains($withInvoice['pdf'], $this->tj('SR-0 vom 23.12.2026')) && !str_contains($original['pdf'], 'SR-0') && $this->archived($env) === 1,
                'Rechnungsangaben als zusätzliche Ausgabe.');
            $this->statements($env)->pdf($final['id'], $env['office'], ServiceStatement::REMAINING);
            $this->assertSame(2, $this->archived($env), 'Restleistungsaufstellung: eigenes Original.');
            $this->assertSame(true, $env['billing']->detail($final['id'], $env['office'])['statement']['withInvoice']);
        });
    }

    /** Abweichender Rechnungsbetrag, Storno und Ausschluss stornierter Rechnungen aus der Gesamtleistung. */
    public function testDifferenceCancellationAndHistory(): void
    {
        $this->withPractice(function (array $env): void {
            $this->fullPractice($env);
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $partial = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'kind' => 'partial', 'items' => $this->items($view, $this->rootOf($view, '2026-12-20'))], $env['office']);
            $prepared = $env['billing']->prepare($partial['id'], ['version' => $partial['version'], 'confirm' => true], $env['office']);
            $original = $this->statements($env)->pdf($partial['id'], $env['office'])['pdf'];
            $env['billing']->book($partial['id'], ['version' => $prepared['version'], 'externalNumber' => 'TR-1', 'externalDate' => '2026-12-22', 'externalNetTotal' => '450.00',
                'differenceKind' => 'discount', 'differenceReason' => 'Nachlass laut Rechnung', 'confirm' => true], null, $env['office']);
            $this->assertSame($original, $this->statements($env)->pdf($partial['id'], $env['office'])['pdf'], 'Abweichung verändert die Anlage nicht rückwirkend.');
            $withInvoice = ServiceStatement::build($env['billing']->statementSource($partial['id'], $env['office']), null, true);
            $this->assertTrue(str_contains(implode(' ', $withInvoice['warnings']), 'weicht von dieser Aufstellung ab: −4,20 €'), implode(' ', $withInvoice['warnings']));
            $this->assertSame('454.20', $withInvoice['amount'], 'Die Aufstellung bleibt beim vorbereiteten Betrag.');

            $env['billing']->correct($partial['id'], ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'full', 'externalNetTotal' => '450.00',
                'externalNumber' => 'ST-1', 'externalDate' => '2026-12-23', 'confirm' => true], null, $env['office']);
            $this->assertSame($original, $this->statements($env)->pdf($partial['id'], $env['office'])['pdf'], 'Storniert: archiviertes Original bleibt abrufbar.');
            $this->assertSame(false, $env['billing']->detail($partial['id'], $env['office'])['statement']['text'], 'Kein Rechnungstext für stornierte Rechnungen.');

            $final = $env['billing']->createDraft(['orderId' => $env['orderId'], 'kind' => 'final'], $env['office']);
            $source = $env['billing']->statementSource($final['id'], $env['office']);
            $this->assertSame([], array_column($source['previous'], 'id'), 'Stornierte Rechnung zählt nicht als bereits abgerechnet.');
            $this->assertConsistent(ServiceStatement::build($source));
        });
    }

    /** Nachträgliche Leistungszuordnung zu einer nacherfassten Rechnung: Betrag sichtbar, Summen stimmig. */
    /**
     * PDF-001 (Phase 5.9.4): Das Vorbereiten archiviert die Leistungsaufstellung sofort mit dem dann gültigen
     * Briefkopf; der erste Abruf liefert dieses Original, spätere Änderungen der Unternehmensdaten wirken nicht.
     */
    public function testPreparingArchivesStatementOriginalBeforeFirstFetch(): void
    {
        $this->withPractice(function (array $env): void {
            $this->fullPractice($env);
            $documents = sys_get_temp_dir() . '/calight-statement-' . bin2hex(random_bytes(6));
            mkdir($documents, 0770, true);
            try {
                $pdo = $env['pdo'];
                $store = new AttachmentStore($documents);
                $archive = new DocumentArchive(new GeneratedDocumentRepository($pdo), $store);
                $finalization = new \App\Application\FinalizationArchive($archive);
                $billing = new \App\Application\BillingService($pdo, new \App\Infrastructure\Persistence\BillingRepository($pdo),
                    new \App\Infrastructure\Persistence\NumberRangeRepository($pdo), $store, $env['modules'], $env['positions'], $finalization);
                $settings = new DocumentSettingsRepository($pdo);
                $settings->save(['companyName' => 'Alte Firma'] + $settings->get());
                $pdfService = new ServiceStatementPdfService($billing, $settings, $archive, true);
                $finalization->register('billing', $pdfService->originals(...));

                $view = $billing->positionSelection($env['orderId'], null, $env['office']);
                $draft = $billing->fromPositions(['orderId' => $env['orderId'], 'kind' => 'partial', 'items' => $this->items($view, $this->rootOf($view, '2026-12-17'))], $env['office']);
                $count = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM generated_documents WHERE document_type = 'billing' AND entity_id = " . $pdo->quote($draft['id']))->fetchColumn();
                $this->assertSame(0, $count(), 'Entwürfe haben kein Original.');
                $billing->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
                $this->assertSame(1, $count(), 'Leistungsaufstellung entsteht beim Vorbereiten, vor dem ersten Abruf.');

                $settings->save(['companyName' => 'Neue Firma'] + $settings->get());
                $pdf = $pdfService->pdf($draft['id'], $env['office'])['pdf'];
                $this->assertTrue(str_contains($pdf, 'Alte Firma') && !str_contains($pdf, 'Neue Firma'), 'Original mit dem Briefkopf beim Vorbereiten.');
                $this->assertTrue(!str_contains($pdf, \App\Application\FinalizationArchive::LATE_MARK), 'Kein nacherzeugtes Dokument.');
                $this->assertSame(1, $count(), 'Der Abruf legt kein weiteres Original an.');
            } finally {
                $remove = static function (string $path) use (&$remove): void {
                    if (is_dir($path)) {
                        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $item) {
                            $remove($path . '/' . $item);
                        }
                        rmdir($path);
                    } elseif (is_file($path)) {
                        unlink($path);
                    }
                };
                $remove($documents);
            }
        });
    }

    public function testStatementSnapshotsFromBeforeTheObjectRenamingKeepTheirObject(): void
    {
        $this->withPractice(function (array $env): void {
            $pdo = $env['pdo'];
            $this->fullPractice($env);
            $object = \App\Support\Uuid::v4();
            $pdo->prepare("INSERT INTO objects(id,object_number,name,status,created_at,updated_at) VALUES(:id,'PR-ALT','Altbau Nord','active','2026-12-01T08:00:00Z','2026-12-01T08:00:00Z')")->execute(['id' => $object]);
            $order = $env['orders']->detail($env['orderId']);
            $env['orders']->updateDetails($env['orderId'], ['title' => $order['title'], 'description' => $order['description'], 'objectId' => $object, 'expectedUpdatedAt' => $order['updatedAt']], $env['office']);
            $billing = $env['billing'];
            $view = $billing->positionSelection($env['orderId'], null, $env['office']);
            $draft = $billing->fromPositions(['orderId' => $env['orderId'], 'kind' => 'partial', 'items' => $this->items($view, $this->rootOf($view, '2026-12-17'))], $env['office']);
            $billing->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
            $this->assertSame(['PR-ALT', 'Altbau Nord'], [$billing->statementSource($draft['id'], $env['office'])['order']['objectNumber'], $billing->statementSource($draft['id'], $env['office'])['order']['objectName']]);

            // Vor Migration 0085 festgeschriebener Stand (Schlüssel projectNumber/projectName). Nur in dieser isolierten
            // Testdatenbank: Schutztrigger kurz entfernen, alten Stand einsetzen, Trigger unverändert wiederherstellen.
            $trigger = (string) $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'trigger' AND name = 'billings_statement_snapshot_once'")->fetchColumn();
            $this->assertTrue($trigger !== '', 'Schutztrigger vorhanden.');
            $pdo->exec('DROP TRIGGER billings_statement_snapshot_once');
            $pdo->prepare("UPDATE billings SET statement_snapshot = replace(replace(statement_snapshot, '\"objectNumber\"', '\"projectNumber\"'), '\"objectName\"', '\"projectName\"') WHERE id = :id")->execute(['id' => $draft['id']]);
            $pdo->exec($trigger);
            $stored = (string) $pdo->query('SELECT statement_snapshot FROM billings WHERE id = ' . $pdo->quote($draft['id']))->fetchColumn();
            $this->assertTrue(str_contains($stored, '"projectNumber"') && !str_contains($stored, '"objectNumber"'));

            $source = $billing->statementSource($draft['id'], $env['office']);
            $this->assertSame(['PR-ALT', 'Altbau Nord'], [$source['order']['objectNumber'], $source['order']['objectName']], 'Objekt aus dem alten Stand.');
            $this->assertTrue(!array_key_exists('projectNumber', $source['order']) && !array_key_exists('projectName', $source['order']));
            $this->assertSame($stored, (string) $pdo->query('SELECT statement_snapshot FROM billings WHERE id = ' . $pdo->quote($draft['id']))->fetchColumn(), 'Gespeicherter Stand unverändert.');
        });
    }

    public function testLaterAllocationIsVisibleInTotalStatement(): void
    {
        $this->withPractice(function (array $env): void {
            $this->fullPractice($env);
            $invoice = (string) $env['billing']->record(['orderId' => $env['orderId'], 'kind' => 'invoice', 'externalNumber' => 'RE-ALT', 'externalDate' => '2026-12-18',
                'externalNetTotal' => '1964.94', 'confirm' => true], null, $env['office'])['id'];
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $env['billing']->allocate($invoice, ['positions' => $this->items($view, $this->rootOf($view, '2026-12-17')), 'confirm' => true], $env['office']);
            $final = $env['billing']->createDraft(['orderId' => $env['orderId'], 'kind' => 'final'], $env['office']);
            $model = $this->model($env, $final['id']);
            $summary = $this->summary($model);
            $this->assertSame(['5753.34', '-1964.94'], [$summary['Gesamtleistung netto'], $summary['Rechnung RE-ALT vom 18.12.2026'] ?? null]);
            $this->assertSame(false, isset($summary['Leistungen früherer Rechnungen ohne Einzelaufstellung']), 'Nachträglich zugeordnete Positionen sind einzeln aufgeführt.');
            $allocated = array_merge(...array_map(static fn (array $document): array => $document['lines'], $env['billing']->statementSource($final['id'], $env['office'])['previous']));
            $this->assertSame('1964.94', (string) array_reduce($allocated, static fn (BigDecimal $sum, array $line): BigDecimal => $sum->plus($line['total']), BigDecimal::zero())->toScale(2),
                'Zuordnung als Einzelpositionen mit Herkunft.');
            $this->assertTrue(array_filter($allocated, static fn (array $line): bool => $line['kind'] === 'position' && ($line['position']['number'] ?? '') !== '') !== [], 'Mit Positionsnummer.');
            $this->assertConsistent($model);
            $this->assertSame([], array_filter($model['sections'], static fn (array $section): bool => $section['kind'] === 'other'), 'Kein „Betrag ohne Leistungszuordnung“ als Leistung.');
        });
    }

    /**
     * 5.7.2.1: Eine Korrektur gibt 20 m von 1.02 aus der Teilrechnung frei; die Schlussrechnung rechnet sie erneut ab.
     * Die Gesamtleistungsaufstellung zeigt jede Menge genau einmal und die Teilrechnung mit ihrem wirksamen Betrag.
     */
    public function testReleasedQuantityIsNotCountedTwice(): void
    {
        $this->withPractice(function (array $env): void {
            $this->fullPractice($env);
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $partial = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'kind' => 'partial', 'items' => $this->items($view, $this->rootOf($view, '2026-12-17'))], $env['office']);
            $this->assertSame('1964.94', $partial['draftNetTotal']);
            $this->bookBilling($env, $partial, 'TR');
            $item = null;
            foreach ($env['billing']->detail($partial['id'], $env['office'])['correction']['items'] as $candidate) {
                if ($candidate['kind'] === 'position' && str_starts_with((string) $candidate['itemId'], 'p:' . $env['keys']['1.02'] . '|')) {
                    $item = $candidate;
                }
            }
            $this->assertTrue($item !== null, '1.02 in der Teilrechnung.');
            $env['billing']->correct($partial['id'], ['mode' => 'correct', 'reasonCode' => 'quantity_error', 'releaseMode' => 'partial', 'externalNetTotal' => '193.00',
                'releases' => [['itemId' => $item['itemId'], 'quantity' => '20']], 'externalNumber' => 'GS-1', 'externalDate' => '2026-12-23', 'confirm' => true], null, $env['office']);

            $final = $env['billing']->createDraft(['orderId' => $env['orderId'], 'kind' => 'final'], $env['office']);
            $env['billing']->prepare($final['id'], ['version' => $final['version'], 'confirm' => true], $env['office']);
            $total = $this->model($env, $final['id']);
            $quantity = array_reduce($this->positions($total, '1.02'), static fn (BigDecimal $sum, array $row): BigDecimal => $sum->plus($row['quantity']), BigDecimal::zero());
            $this->assertSame('100.000', (string) $quantity->toScale(3), 'Freigegebene und erneut abgerechnete Menge nur einmal.');
            $summary = $this->summary($total);
            $this->assertSame('5753.34', $summary['Gesamtleistung netto']);
            $partialLabel = array_values(array_filter(array_keys($summary), static fn (string $label): bool => str_starts_with($label, 'Teilrechnung ')));
            $this->assertSame(['-1771.94'], array_map(static fn (string $label): string => $summary[$label], $partialLabel), 'Teilrechnung mit wirksamem Betrag nach Korrektur.');
            $this->assertConsistent($total);
            $this->assertSame($summary['Verbleibender Rechnungsbetrag netto'], $this->summary($this->model($env, $final['id'], ServiceStatement::REMAINING))['Verbleibender Rechnungsbetrag netto']);
        });
    }

    /** Freie Positionen, lange Texte, mehrseitig, Entwurf mit Wasserzeichen, Rechte, Modul und Dateiname. */
    public function testFreeLinesPermissionsAndLongDocuments(): void
    {
        $this->withPractice(function (array $env): void {
            $draft = $env['billing']->createDraft(['orderId' => $env['orderId'], 'kind' => 'invoice'], $env['office']);
            $lines = [];
            for ($i = 1; $i <= 45; $i++) {
                $lines[] = ['kind' => 'manual', 'description' => 'Zusätzliche Leistung ' . $i . ': ' . str_repeat('ausführlich beschriebene Arbeiten am Bestand, ', 4), 'quantity' => '1.5', 'unit' => 'h', 'unitPrice' => '62.35'];
            }
            $lines[] = ['kind' => 'flat', 'description' => 'Baustellenpauschale', 'unitPrice' => '45'];
            $draft = $env['billing']->updateDraft($draft['id'], ['version' => $draft['version'], 'title' => 'Zusatzleistungen', 'lines' => $lines], $env['office']);
            $model = $this->model($env, $draft['id']);
            $this->assertSame(['other', 46], [$model['sections'][0]['kind'], count($model['sections'][0]['rows'])]);
            $this->assertSame((string) BigDecimal::of('93.53')->multipliedBy(45)->plus('45')->toScale(2), $model['amount'], 'Rundung je Zeile wie gespeichert (1,5 h × 62,35 = 93,53).');
            foreach (PdfTemplates::LABELS as $template => $label) {
                $pdf = $this->statements($env)->pdf($draft['id'], $env['office'], null, $template)['pdf'];
                $this->assertTrue(substr_count($pdf, '/Type /Page ') > 1 && str_contains($pdf, '(ENTWURF) Tj'), $label . ': mehrseitig, Entwurf.');
            }
            $this->assertSame(0, $this->archived($env));

            // Monteure: kein Zugriff (Dienst und Route), kaufmännische Berechtigung erforderlich.
            $this->assertThrows(AccessDeniedException::class, fn () => $env['billing']->statementSource($draft['id'], $env['technician']));
            $this->assertThrows(AccessDeniedException::class, fn () => $this->statements($env)->text($draft['id'], $env['technician']));
            foreach (['statement-pdf', 'statement-text'] as $path) {
                $required = AuthorizationPolicy::required(new Request('GET', '/api/billings/' . $draft['id'] . '/' . $path, [], [], [], ''));
                $this->assertTrue(in_array('commercial.read', $required, true) && !RolePermissions::allows('technician', $required[0]), $path);
            }
            $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
            $admin = $this->user($env['pdo'], 'admin', '2026-12-01T08:00:00Z');
            (new \App\Application\ModuleService($env['pdo']))->setEnabled('billing', false, true, $admin);
            $document = $this->statements($env)->pdf($draft['id'], $env['office']);
            $this->assertTrue(str_starts_with($document['pdf'], '%PDF-') && str_contains($document['fileName'], (string) $prepared['number']), 'Deaktiviertes Modul: Bestehendes bleibt abrufbar.');
        });
    }

    // --- Hilfen ------------------------------------------------------------------------------

    /** @param array<string,mixed> $env */
    private function fullPractice(array $env): void
    {
        $this->recognize($env, ['1.03', '2.01']);
        $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
        $this->evaluatedReport($env, '2026-12-21', [['Arbeitszeit Monteur', '5', 'h', '60.00'], ['Zusätzliche Schalterdosen', '10', 'Stk', '5.00']]);
    }

    /** @param array<string,mixed> $env @param array<string,mixed> $draft */
    private function bookBilling(array $env, array $draft, string $number): void
    {
        $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
        $env['billing']->book($draft['id'], ['version' => $prepared['version'], 'externalNumber' => $number . '-' . (++$this->counter), 'externalDate' => '2026-12-22',
            'externalNetTotal' => $prepared['preparedNetTotal'], 'confirm' => true], null, $env['office']);
    }

    /** @param array<string,mixed> $env @return array<string,mixed> */
    private function model(array $env, string $id, ?string $variant = null): array
    {
        return ServiceStatement::build($env['billing']->statementSource($id, $env['office']), $variant, false);
    }

    /** @param array<string,mixed> $env */
    private function statements(array $env): ServiceStatementPdfService
    {
        static $stores = [];
        $key = spl_object_id($env['pdo']);
        $stores[$key] ??= sys_get_temp_dir() . '/calight-statements-' . bin2hex(random_bytes(4));
        return new ServiceStatementPdfService($env['billing'], new DocumentSettingsRepository($env['pdo']),
            new DocumentArchive(new GeneratedDocumentRepository($env['pdo']), new AttachmentStore($stores[$key])));
    }

    /** @param array<string,mixed> $env */
    private function archived(array $env): int
    {
        return (int) $env['pdo']->query("SELECT COUNT(*) FROM generated_documents WHERE document_type = 'billing'")->fetchColumn();
    }

    /** @param array<string,mixed> $model @return array<string,string> */
    private function summary(array $model): array
    {
        return array_combine(array_column($model['summary'], 0), array_column($model['summary'], 1));
    }

    /** @param array<string,mixed> $model @return list<array<string,mixed>> */
    private function positions(array $model, string $number): array
    {
        $result = [];
        foreach ($model['sections'] as $section) {
            $inside = false;
            foreach ($section['rows'] as $row) {
                if ($row['type'] !== 'position' || $section['kind'] !== 'positions') {
                    $inside = false;
                    continue;
                }
                // Folgezeilen (Mehrmenge, abweichende Preisgrundlage) gehören zur vorangehenden Position.
                $inside = $row['number'] === $number || ($inside && ($row['continuation'] ?? false));
                if ($inside) {
                    $result[] = $row;
                }
            }
        }
        return $result;
    }

    /**
     * Summen schlüssig: Abschnitte + Nachlässe/Zeilen ohne Einzelaufstellung = Gesamtleistung; Gesamtleistung − frühere
     * Rechnungen = Leistung dieser Rechnung; diese − Abschläge = verbleibender Rechnungsbetrag.
     */
    private function assertConsistent(array $model): void
    {
        $summary = $model['summary'];
        $sections = array_reduce($model['sections'], static fn (BigDecimal $sum, array $section): BigDecimal => $sum->plus($section['total']), BigDecimal::zero());
        $values = $this->summary($model);
        $labels = array_column($summary, 0);
        $deductions = array_reduce(array_filter($summary, static fn (array $row): bool => str_starts_with($row[0], 'Abschlag')), static fn (BigDecimal $sum, array $row): BigDecimal => $sum->plus($row[1]), BigDecimal::zero());
        if ($model['variant'] === ServiceStatement::TOTAL) {
            $at = (int) array_search('Gesamtleistung netto', $labels, true);
            $before = array_reduce(array_slice($summary, 0, $at), static fn (BigDecimal $sum, array $row): BigDecimal => $row[2] === 'muted' ? $sum->plus($row[1]) : $sum, BigDecimal::zero());
            $this->assertSame($values['Gesamtleistung netto'], (string) $sections->plus($before)->toScale(2), 'Gesamtleistung = Abschnitte + Nachlässe/Zeilen ohne Einzelaufstellung.');
            $end = array_search('Verbleibende Leistung netto', $labels, true);
            $current = BigDecimal::of($values['Gesamtleistung netto']);
            if ($end !== false) {
                foreach (array_slice($summary, $at + 1, (int) $end - $at - 1) as $row) {
                    $current = $current->plus($row[1]);
                }
                $this->assertSame($values['Verbleibende Leistung netto'], (string) $current->toScale(2), 'Gesamtleistung − frühere Rechnungen = verbleibende Leistung.');
            }
        } else {
            $current = BigDecimal::of($values['Leistungen dieser Rechnung netto']);
        }
        $this->assertSame($values['Verbleibender Rechnungsbetrag netto'], (string) $current->plus($deductions)->toScale(2), 'Rest = Leistungen dieser Rechnung − Abschläge.');
    }

    private function tj(string $text): string
    {
        return '(' . str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], SimplePdf::encode($text)) . ') Tj';
    }

    /** @param array<string,mixed> $view */
    private function rootOf(array $view, string $date): string
    {
        foreach ($view['measurements'] as $measurement) {
            if (($measurement['date'] ?? '') === $date) {
                return (string) $measurement['id'];
            }
        }
        throw new \RuntimeException('Aufmaß nicht gefunden.');
    }
}
