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
            $this->assertSame(2, count(array_filter($model['evidence'], static fn (string $line): bool => str_starts_with($line, 'Aufmaß '))), 'Aufmaße AM2 und AM3 als Nachweis.');
            $this->assertSame(['1 Vorarbeiten und Schlitze', '2 Leitungen'], array_map(static fn (array $row): string => $row['number'] . ' ' . $row['text'],
                array_values(array_filter($model['sections'][0]['rows'], static fn (array $row): bool => $row['type'] === 'title'))), 'LV-Struktur mit Titeln.');

            $final = $env['billing']->createDraft(['orderId' => $env['orderId'], 'kind' => 'final'], $env['office']);
            $this->assertSame('3334.20', $final['draftNetTotal'], 'Verbleibende Leistungen AM1 + Rapport.');
            $prepared = $env['billing']->prepare($final['id'], ['version' => $final['version'], 'confirm' => true], $env['office']);

            $total = $this->model($env, $final['id']);
            $this->assertSame(ServiceStatement::TOTAL, $total['variant'], 'Standard der Schlussrechnung: Gesamtleistung.');
            $this->assertSame(['Gesamtleistung netto' => '5753.34', 'Bereits abgerechnet' => '-2419.14', 'Leistungen dieser Rechnung netto' => '3334.20',
                'Verbleibender Rechnungsbetrag netto' => '3334.20'], $this->summary($total));
            $this->assertConsistent($total);
            // Gleiche Position aus zwei Aufmaßen zusammengefasst (1.02: 50 + 50 m); Mehrmenge mit eigener Preisgrundlage getrennt (1.03).
            $this->assertSame(['100.000'], array_column($this->positions($total, '1.02'), 'quantity'));
            $quantities = array_column($this->positions($total, '1.03'), 'quantity');
            $this->assertSame(2, count($quantities), 'Vertragsmenge und anerkannte Mehrmenge getrennt.');
            $this->assertSame('72.000', (string) array_reduce($quantities, static fn (BigDecimal $sum, string $q): BigDecimal => $sum->plus($q), BigDecimal::zero())->toScale(3));
            $reports = array_values(array_filter($total['sections'], static fn (array $section): bool => $section['kind'] === 'report'));
            $this->assertSame(['350.00'], array_column($reports, 'total'), 'Rapport als eigener Abschnitt.');
            $this->assertTrue(str_starts_with($reports[0]['label'], 'Rapport RP'), 'Rapportnummer im Abschnitt.');
            $this->assertTrue(in_array(true, array_map(static fn (string $line): bool => str_starts_with($line, 'Berücksichtigt: Teilrechnung'), $total['evidence']), true));

            $remaining = $this->model($env, $final['id'], ServiceStatement::REMAINING);
            $this->assertSame(['Leistungen dieser Rechnung netto' => '3334.20', 'Verbleibender Rechnungsbetrag netto' => '3334.20'], $this->summary($remaining));
            $this->assertSame(['50.000'], array_column($this->positions($remaining, '1.02'), 'quantity'), 'Restleistung: nur die Menge dieser Rechnung (AM1).');
            $this->assertTrue(str_contains(implode(' ', $remaining['notes']), 'bereits abgerechnete Leistungen (2.419,14 € netto)'), 'Hinweis auf früher Abgerechnetes.');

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
            $recorded = (string) $env['billing']->record(['orderId' => $env['orderId'], 'kind' => 'progress', 'externalNumber' => 'AB-2', 'externalDate' => '2026-12-12',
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
                $this->assertSame(false, isset($summary['Bereits abgerechnet']), 'Keine frühere Rechnung: keine Nullzeile.');
                $deductions = array_filter($summary, static fn (string $label): bool => str_starts_with($label, 'Verrechnet: '), ARRAY_FILTER_USE_KEY);
                $this->assertSame(['-1000.00', '-1500.00'], array_values(array_map('strval', $deductions)), 'Abschläge mit Beleg, je einmal.');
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

            $original = $this->statements($env)->pdf($final['id'], $env['office']);
            $this->assertSame(1, $this->archived($env));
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
            $this->assertSame(['5753.34', '-1964.94'], [$summary['Gesamtleistung netto'], $summary['Bereits abgerechnet']]);
            $this->assertSame('1964.94', $summary['Korrekturen und Beträge ohne Einzelaufstellung'] ?? null, 'Nacherfasster Betrag ohne Einzelaufstellung sichtbar, nicht verschwiegen.');
            $this->assertConsistent($model);
            $this->assertSame([], array_filter($model['sections'], static fn (array $section): bool => $section['kind'] === 'other'), 'Kein „Betrag ohne Leistungszuordnung“ als Leistung.');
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
            foreach ($section['rows'] as $row) {
                if ($row['type'] === 'position' && $row['number'] === $number && $section['kind'] === 'positions') {
                    $result[] = $row;
                }
            }
        }
        return $result;
    }

    /** Summen der Schlussrechnung schlüssig: Abschnitte + Nachlässe + Restzeile = Gesamtleistung; Gesamtleistung − abgerechnet − Abschläge = Rest. */
    private function assertConsistent(array $model): void
    {
        $summary = $model['summary'];
        $sections = array_reduce($model['sections'], static fn (BigDecimal $sum, array $section): BigDecimal => $sum->plus($section['total']), BigDecimal::zero());
        $muted = array_reduce(array_filter($summary, static fn (array $row): bool => $row[2] === 'muted'), static fn (BigDecimal $sum, array $row): BigDecimal => $sum->plus($row[1]), BigDecimal::zero());
        $values = $this->summary($model);
        $deductions = array_reduce(array_filter($summary, static fn (array $row): bool => str_starts_with($row[0], 'Verrechnet: ')), static fn (BigDecimal $sum, array $row): BigDecimal => $sum->plus($row[1]), BigDecimal::zero());
        if ($model['variant'] === ServiceStatement::TOTAL) {
            $this->assertSame($values['Gesamtleistung netto'], (string) $sections->plus($muted)->toScale(2), 'Gesamtleistung = Abschnitte + Nachlässe/Korrekturen.');
            $current = BigDecimal::of($values['Gesamtleistung netto'])->plus($values['Bereits abgerechnet'] ?? '0');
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
