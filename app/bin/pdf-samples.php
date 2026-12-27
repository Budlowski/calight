#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Beispiel-PDFs beider Vorlagen („Klassisch“, „Kompakt“) zur visuellen Prüfung (Phase 5.7.1, 5.7.1.1).
 *
 * Jede Dokumentart entsteht mit denselben Daten in beiden Vorlagen (Dateinamen enden auf _Klassisch bzw.
 * _Kompakt), dazu Varianten für Logo (breit, hoch, transparentes PNG, ohne), Schrift (Noto Sans,
 * Helvetica), Schriftgröße, lange Anschrift und Graustufen. 0x: Einstellungsvorschau (Musterdaten),
 * 1x–3x: echte Dokumentdienste mit dem Testdatenbestand (25–29: Leistungsaufstellungen, Phase 5.7.2), 4x: Varianten.
 *
 * Arbeitet ausschließlich in einer temporären, isolierten Datenbank mit erfundenen Testdaten (gemeinsamer
 * Praxisfall der Tests). Die Produktionsdatenbank, Dokumenteinstellungen und Archive werden weder gelesen
 * noch verändert. Die PDFs werden mit derselben PDF-Erzeugung wie im Betrieb erstellt.
 *
 * Aufruf auf OMV (Ausgabe unter var/pdf-samples/<Zeitstempel>/):
 *   docker exec -u www-data -w /var/www/app kalkulationssoftware php bin/pdf-samples.php
 * Ist var/ nicht beschreibbar, landen die Dateien unter /tmp/calight-pdf-samples/<Zeitstempel>/
 * (Ausgabe nennt den Pfad); herauskopieren mit docker cp.
 * Optional ein anderes Zielverzeichnis:
 *   docker exec -u www-data -w /var/www/app kalkulationssoftware php bin/pdf-samples.php /tmp/calight-pdf
 */

namespace App\Tests\Integration;

use App\Application\DailyReportPdfService;
use App\Application\DocumentArchive;
use App\Application\DocumentSettingsService;
use App\Application\InvoicePdf;
use App\Application\MeasurementPdfService;
use App\Application\OfferPdfService;
use App\Application\PdfSampleDocument;
use App\Application\PdfTemplates;
use App\Application\PurchaseOrderPdfService;
use App\Application\ServiceStatementPdfService;
use App\Application\WorkReportPdfService;
use App\Domain\Calculation\PriceCalculator;
use App\Domain\Offer\OfferCalculator;
use App\Domain\Offer\OfferValidator;
use App\Infrastructure\Persistence\AttachmentStore;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use App\Infrastructure\Persistence\GeneratedDocumentRepository;
use App\Infrastructure\Persistence\MeasurementRepository;
use App\Support\Uuid;
use App\Tests\TestCase;
use PDO;
use Throwable;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require $root . '/tests/TestCase.php';
require $root . '/tests/Integration/MeasurementPractice.php';

final class PdfSamples extends TestCase
{
    use MeasurementPractice;

    /** @var list<string> */
    private array $written = [];
    /** @var list<string> */
    private array $failed = [];

    public function __construct(private readonly string $target)
    {
    }

    public function run(): int
    {
        $this->withPractice(function (array $env): void {
            $pdo = $env['pdo'];
            $repository = new DocumentSettingsRepository($pdo);
            $settings = new DocumentSettingsService($repository);
            $fixtures = dirname(__DIR__) . '/tests/Integration/fixtures';
            $logoWide = 'data:image/jpeg;base64,' . base64_encode((string) file_get_contents($fixtures . '/pdf-logo-wide.jpg'));
            $logoTall = 'data:image/jpeg;base64,' . base64_encode((string) file_get_contents($fixtures . '/pdf-logo-tall.jpg'));
            $company = [
                'companyName' => 'Muster Elektro- und Gebäudeautomation', 'legalForm' => 'GmbH & Co. KG', 'owner' => 'Max Mustermann',
                'street' => 'Beispielweg', 'houseNumber' => '12', 'postalCode' => '12345', 'city' => 'Musterstadt',
                'phone' => '01234 567890', 'email' => 'info@example.com', 'website' => 'www.example.com',
                'taxNumber' => '12/345/67890', 'vatId' => 'DE123456789', 'commercialRegister' => 'Amtsgericht Musterstadt HRA 1234',
                'bankName' => 'Musterbank', 'iban' => 'DE00 1234 5678 9012 3456 78', 'bic' => 'MUSTDEXXX', 'accentColor' => '#155a8a',
            ];

            $logoPng = 'data:image/png;base64,' . base64_encode((string) file_get_contents($fixtures . '/pdf-logo-transparent.png'));
            $base = $company + ['logoData' => $logoWide, 'pdfFont' => 'noto-sans', 'baseFontSize' => '9'];
            $settings->save($base);

            $offers = new OfferPdfService($pdo, $repository, new OfferValidator(), new OfferCalculator(new PriceCalculator()));
            // Angebotsbedingungen wie in einer typischen Installation (Musterangebote nutzen die Einstellungen).
            $settings->save(['introText' => "Sehr geehrte Damen und Herren,\n\nvielen Dank für Ihre Anfrage. Gerne bieten wir Ihnen an:", 'closingText' => "Wir freuen uns auf Ihren Auftrag.\n\nMit freundlichen Grüßen",
                'paymentTerms' => 'Zahlbar innerhalb von 14 Tagen ohne Abzug.', 'additionalTerms' => 'Abrechnung nach tatsächlichem Aufmaß.']);
            $base = $repository->get();

            // 0. Einstellungsvorschau: alle Musterdokumente in beiden Vorlagen.
            foreach (PdfSampleDocument::KINDS as $kind => $kindLabel) {
                foreach (PdfTemplates::LABELS as $template => $label) {
                    $this->sample('0' . (array_search($kind, array_keys(PdfSampleDocument::KINDS), true) + 1) . "_Vorschau_{$kind}_{$label}", fn (): string => PdfSampleDocument::render($repository->get(), $template, ['kind' => $kind], $offers));
                }
            }

            // 1. Angebote mit dem echten Angebotsrenderer: einseitig, mittel (ohne Titelübersicht) und umfangreich.
            [$project, $customer] = self::objectAndCustomer($pdo, 'Neubau Bürogebäude Musterpark, Bauabschnitt 2', 'Musterkunde Gebäudetechnik und Facility-Management GmbH', 'Musterpark 1, 12345 Musterstadt');
            foreach (PdfTemplates::LABELS as $template => $label) {
                $this->sample("10_Angebot_einseitig_{$label}", fn (): string => $offers->render($this->offer($project, $customer, 'short'), $template));
                $this->sample("11_Angebot_drei-Titel_{$label}", fn (): string => $offers->render($this->offer($project, $customer, 'medium'), $template));
                $this->sample("12_Angebot_mehrseitig_{$label}", fn (): string => $offers->render($this->offer($project, $customer, 'long'), $template));
            }

            // 2. Aufmaße, Gesamtaufmaß und Rapport aus dem Praxisfall der Tests.
            $archive = new DocumentArchive(new GeneratedDocumentRepository($pdo), new AttachmentStore(sys_get_temp_dir() . '/calight-pdf-samples-' . bin2hex(random_bytes(4))));
            $measurementPdf = new MeasurementPdfService($env['service'], new MeasurementRepository($pdo), $repository, $archive);
            $measurementId = (string) $pdo->query("SELECT id FROM measurements WHERE status = 'completed' ORDER BY measurement_number LIMIT 1")->fetchColumn();
            $measurement = $env['service']->detail($measurementId, $env['office']);
            $report = $this->evaluatedReport($env, '2026-12-21', [['Arbeitszeit Monteur', '5', 'h', '60.00'], ['Zusätzliche Schalterdosen', '10', 'Stk', '5.00']]);
            $workReportPdf = new WorkReportPdfService($env['reports'], $repository, $archive);
            foreach (PdfTemplates::LABELS as $template => $label) {
                $this->sample("20_Aufmassnachweis_ohne-Preise_{$label}", fn (): string => $measurementPdf->render($measurement, null, false, $template));
                $this->sample("21_Aufmass_bewertet_{$label}", fn (): string => $measurementPdf->render($measurement, null, true, $template));
                $this->sample("22_Gesamtaufmass_bewertet_{$label}", fn (): string => $measurementPdf->orderSummary($env['orderId'], $env['office'], true, ['layout' => $template, 'signatures' => true])['pdf']);
                $this->sample("23_Gesamtaufmass_ohne-Preise_{$label}", fn (): string => $measurementPdf->orderSummary($env['orderId'], $env['office'], false, ['layout' => $template])['pdf']);
                $this->sample("24_Rapport_{$label}", fn (): string => $workReportPdf->render($env['reports']->detail((string) $report['id'], $env['office']), null, null, $template));
            }

            // 2b. Leistungsaufstellungen (Phase 5.7.2) aus dem Praxisfall über BillingService und denselben Renderer wie
            // im Betrieb: Teilrechnung AM2 + AM3 (2.419,14 €), Abschlag 1.000 €, Schlussrechnung (Gesamt- und Restleistung).
            try {
                $this->recognize($env, ['1.03', '2.01']);
                $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
                $statements = new ServiceStatementPdfService($env['billing'], $repository, $archive);
                $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
                $root = static function (string $date) use ($view): string {
                    foreach ($view['measurements'] as $entry) {
                        if (($entry['date'] ?? '') === $date) {
                            return (string) $entry['id'];
                        }
                    }
                    throw new \RuntimeException('Aufmaß nicht gefunden: ' . $date);
                };
                $book = function (array $draft, string $number) use ($env): void {
                    $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
                    $env['billing']->book($draft['id'], ['version' => $prepared['version'], 'externalNumber' => $number, 'externalDate' => '2026-12-22',
                        'externalNetTotal' => $prepared['preparedNetTotal'], 'confirm' => true], null, $env['office']);
                };
                $partial = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'kind' => 'partial',
                    'items' => [...$this->items($view, $root('2026-12-17')), ...$this->items($view, $root('2026-12-20'))]], $env['office']);
                $book($partial, 'RE-2026-0398');
                $progress = $env['billing']->createDraft(['orderId' => $env['orderId'], 'kind' => 'progress', 'amount' => '1000'], $env['office']);
                $book($progress, 'RE-2026-0412');
                $final = $env['billing']->createDraft(['orderId' => $env['orderId'], 'kind' => 'final'], $env['office']);
                $finalPrepared = $env['billing']->prepare($final['id'], ['version' => $final['version'], 'confirm' => true], $env['office']);
                foreach (PdfTemplates::LABELS as $template => $label) {
                    $this->sample("25_Leistungsaufstellung_Teilrechnung_{$label}", fn (): string => $statements->pdf($partial['id'], $env['office'], null, $template)['pdf']);
                    $this->sample("26_Leistungsaufstellung_Abschlag_{$label}", fn (): string => $statements->pdf($progress['id'], $env['office'], null, $template)['pdf']);
                    $this->sample("27_Leistungsaufstellung_Schluss_Gesamtleistung_{$label}", fn (): string => $statements->pdf($final['id'], $env['office'], 'total', $template)['pdf']);
                    $this->sample("28_Leistungsaufstellung_Schluss_Restleistung_{$label}", fn (): string => $statements->pdf($final['id'], $env['office'], 'remaining', $template)['pdf']);
                }
                $this->sample('29_Leistungsaufstellung_mit-Rechnungsangaben_Kompakt', fn (): string => $statements->pdf($partial['id'], $env['office'], null, PdfTemplates::COMPACT, true)['pdf']);
                $text = $statements->text($final['id'], $env['office']);
                echo "Rechnungstext-Vorschlag (Schlussrechnung " . $finalPrepared['number'] . "):\n" . $text['title'] . "\n\n" . $text['description'] . "\n\nBetrag netto: " . $text['amount'] . ' (' . $text['amountPlain'] . ")\n\n";
            } catch (Throwable $exception) {
                $this->failed[] = 'Leistungsaufstellungen: ' . $exception->getMessage() . ' (' . basename($exception->getFile()) . ':' . $exception->getLine() . ')';
            }

            // 3. Tagesbericht und Bestellung (synthetische Datenstände).
            $purchase = new PurchaseOrderPdfService($repository);
            foreach (PdfTemplates::LABELS as $template => $label) {
                $this->sample("30_Tagesbericht_{$label}", fn (): string => DailyReportPdfService::render($this->dailyReport(), $repository->get(), static fn (): ?string => null, null, 1, $template)['pdf']);
                [$order, $items] = $this->purchaseOrder();
                $this->sample("31_Bestellung_{$label}", fn (): string => $purchase->render($order, $items, false, $template));
            }

            // 4. Varianten: Logo, Schrift, Schriftgröße, Firmenname, Anschrift, Graustufen.
            $variants = [
                '40_Logo-transparentes-PNG' => ['logoData' => $logoPng],
                '41_Logo-hoch' => ['logoData' => $logoTall],
                '42_ohne-Logo_langer-Name' => ['logoData' => null],
                '43_ohne-Logo_kurzer-Name' => ['logoData' => null, 'companyName' => 'Elektro Beispiel', 'legalForm' => '', 'owner' => ''],
                '44_Schrift-Helvetica' => ['pdfFont' => 'helvetica'],
                '45_Schriftgroesse-10pt' => ['baseFontSize' => '10'],
                '46_Graustufen' => ['accentColor' => '#3a3a3a'],
            ];
            foreach ($variants as $name => $changes) {
                $settings->save(array_replace($base, $changes));
                foreach (PdfTemplates::LABELS as $template => $label) {
                    $this->sample("{$name}_Angebot_{$label}", fn (): string => $offers->render($this->offer($project, $customer, 'medium'), $template));
                }
                if (in_array($name, ['44_Schrift-Helvetica', '45_Schriftgroesse-10pt'], true)) {
                    $this->sample("{$name}_Aufmass_bewertet_Kompakt", fn (): string => $measurementPdf->render($measurement, null, true, PdfTemplates::COMPACT));
                }
            }
            $settings->save($base);
            foreach (PdfTemplates::LABELS as $template => $label) {
                $this->sample("47_lange-Anschrift_{$label}", fn (): string => PdfSampleDocument::render($repository->get(), $template, ['kind' => 'offer', 'longAddress' => true], $offers));
            }

            // 5. Eigene Rechnungen (Phase 5.7.3): Steuerbehandlungen, Schlussrechnung mit Abschlag, Korrektur und Storno.
            $recipient = ['Musterbau Projektgesellschaft mbH', 'z. Hd. Frau Erika Mustermann', 'Beispielstraße 12', '12345 Musterstadt'];
            foreach (PdfTemplates::LABELS as $template => $label) {
                $current = $repository->get();
                $this->sample("50_Rechnung-19-Prozent_{$label}", fn (): string => InvoicePdf::document(PdfSampleDocument::invoiceData($current, $template, $recipient, false), $current));
                $this->sample("51_Rechnung-13b_{$label}", fn (): string => InvoicePdf::document(PdfSampleDocument::invoiceData($current, $template, $recipient, false, 'reverse_charge', '0'), $current));
                $this->sample("52_Rechnung-19-UStG_{$label}", fn (): string => InvoicePdf::document(PdfSampleDocument::invoiceData($current, $template, $recipient, false, 'small_business', '0'), $current));
                $this->sample("53_Schlussrechnung_{$label}", fn (): string => InvoicePdf::document(PdfSampleDocument::invoiceData($current, $template, $recipient, true), $current));
                $this->sample("54_Rechnungskorrektur_{$label}", fn (): string => InvoicePdf::document(PdfSampleDocument::correctionData($current, $template, $recipient), $current));
                $this->sample("55_Stornorechnung_{$label}", fn (): string => InvoicePdf::document(PdfSampleDocument::correctionData($current, $template, $recipient, 'cancellation'), $current));
                $this->sample("56_Rechnung-Entwurf_{$label}", fn (): string => InvoicePdf::document(PdfSampleDocument::invoiceData($current, $template, $recipient, false), $current, 'ENTWURF'));
            }
        });
        echo 'Beispiel-PDFs: ' . count($this->written) . ' erzeugt in ' . $this->target . PHP_EOL;
        foreach ($this->failed as $line) {
            echo 'Fehler: ' . $line . PHP_EOL;
        }
        return $this->failed === [] ? 0 : 1;
    }

    /** @param callable():string $render */
    private function sample(string $name, callable $render): void
    {
        try {
            $pdf = $render();
            $file = $this->target . '/' . preg_replace('/[^A-Za-z0-9_.-]+/', '-', $name) . '.pdf';
            file_put_contents($file, $pdf);
            $this->written[] = $file;
        } catch (Throwable $exception) {
            $this->failed[] = $name . ': ' . $exception->getMessage() . ' (' . basename($exception->getFile()) . ':' . $exception->getLine() . ')';
        }
    }

    /** @return array<string,mixed> */
    private function offer(string $project, string $customer, string $variant): array
    {
        $position = static fn (string $text, string $quantity, string $unit, string $price, string $long = '', string $type = 'normal'): array => [
            'id' => Uuid::v4(), 'type' => 'position', 'positionType' => $type, 'shortText' => $text, 'longText' => $long,
            'quantity' => $quantity, 'unit' => $unit, 'manualUnitPrice' => $price, 'components' => [],
        ];
        $description = 'Liefern und fachgerecht montieren einschließlich Befestigungsmaterial, Kleinteilen und Anschluss. Ausführung nach DIN VDE und den anerkannten Regeln der Technik.';
        $long = $variant === 'long';
        if ($variant === 'short') {
            $nodes = [['id' => Uuid::v4(), 'type' => 'title', 'name' => 'Elektroinstallation', 'description' => '', 'children' => [
                $position('Unterverteilung 3-reihig, Aufputz', '1.000', 'Stk', '480.00', $description),
                $position('Leitung NYM-J 3×1,5 mm² verlegen', '120.000', 'm', '3.29'),
                $position('Schalterprogramm reinweiß, Wippe und Rahmen', '14.000', 'Stk', '18.40'),
            ]]];
        } elseif ($variant === 'medium') {
            // Drei Titel mit je zwei Positionen, zwei davon mit Langtext (vergleichbar dem Musterangebot).
            $nodes = [];
            foreach ([
                'Baustelleneinrichtung' => [['Baustromverteiler aufstellen, vorhalten und abbauen', '1.000', 'psch', '450.00', ''], ['Bauzeitbeleuchtung Treppenhaus und Flure', '1.000', 'psch', '285.00', '']],
                'Leitungsverlegung' => [['Mantelleitung NYM-J 3×1,5 mm²', '420.000', 'm', '2.85', $description], ['Kabelrinne 200 × 60 mm mit Deckel', '36.000', 'm', '38.50', '']],
                'Unterverteilung' => [['Unterverteilung UV-EG, 4-reihig, bestücken und anschließen', '1.000', 'Stk', '1840.00', $description], ['FI/LS-Schalter B16, 30 mA', '18.000', 'Stk', '64.20', '']],
            ] as $name => $children) {
                $nodes[] = ['id' => Uuid::v4(), 'type' => 'title', 'name' => $name, 'description' => '', 'children' => array_map(static fn (array $row): array => $position(...$row), $children)];
            }
        } else {
            $nodes = [];
            $names = ['Baustelleneinrichtung', 'Leitungsverlegung', 'Unterverteilung', 'Gebäudeautomation KNX', 'Beleuchtung', 'Prüfung und Dokumentation'];
            foreach ($names as $index => $name) {
                $children = [];
                for ($number = 1; $number <= 8; $number++) {
                    $text = $name . ' – Leistung ' . ($index + 1) . '.' . $number;
                    $longText = $number % 3 === 0 ? str_repeat($description . ' ', $index === 3 && $number === 6 ? 18 : 2) : '';
                    $children[] = $position($text, (string) (3 * $number + $index) . '.000', $number % 2 === 0 ? 'm' : 'Stk', number_format(9.5 * $number + $index * 4.25, 2, '.', ''), $longText, $index === 4 && $number === 8 ? 'bedarf' : 'normal');
                }
                $nodes[] = ['id' => Uuid::v4(), 'type' => 'title', 'name' => $name, 'description' => $index === 1 ? 'Leitungswege gemäß Installationsplan, Stand Ausführungsplanung.' : '', 'children' => $children];
            }
        }
        return [
            'schemaVersion' => 1, 'id' => Uuid::v4(), 'projectId' => $project, 'customerId' => $customer, 'offerNumber' => null, 'revision' => 0,
            'status' => 'draft', 'title' => $long ? 'Elektro- und KNX-Installation Neubau Bürogebäude, Bauabschnitt 2' : 'Elektroinstallation Werkstatt',
            'createdAt' => '2026-12-01T08:00:00Z', 'updatedAt' => '2026-12-01T08:00:00Z', 'documentDate' => '2026-12-20',
            'offerAdjustment' => $long ? ['type' => 'discount', 'mode' => 'percentage', 'value' => '3.00', 'label' => 'Projektnachlass'] : ['type' => 'none'],
            'nodes' => $nodes,
        ];
    }

    /** @return array<string,mixed> */
    private function dailyReport(): array
    {
        return [
            'id' => Uuid::v4(), 'report_date' => '2026-12-21', 'title' => 'Montage Unterverteilung und Leitungszüge', 'customer_id' => 'x', 'customer_name' => 'Musterkunde GmbH',
            'customer_number' => 'K-0001', 'order_id' => 'x', 'order_number' => 'AU-MUSTER-1', 'order_title' => 'Elektroinstallation Werkstatt', 'cost_center_id' => null,
            'project_id' => 'x', 'project_number' => 'OB-1', 'project_name' => 'Werkstatt Musterstraße', 'creator_name' => 'Max Mustermann',
            'activities' => "Unterverteilung gesetzt und angeschlossen.\nLeitungszüge im Erdgeschoss verlegt, Dosen gesetzt.",
            'entries' => [
                ['employee_name' => 'Monteur A', 'work_date' => '2026-12-21', 'description' => 'Montage Unterverteilung', 'duration_hours' => '7.5'],
                ['employee_name' => 'Monteur B', 'work_date' => '2026-12-21', 'description' => 'Leitungsverlegung Erdgeschoss', 'duration_hours' => '8'],
            ],
            'notes' => 'Zugang über Hof, Schlüssel beim Hausmeister.', 'attachments' => [['id' => 'a', 'mimeType' => 'application/pdf', 'name' => 'Skizze.pdf']],
        ];
    }

    /** @return array{0:array<string,mixed>,1:list<array<string,mixed>>} */
    private function purchaseOrder(): array
    {
        $supplier = ['name' => 'Elektrogroßhandel Beispiel GmbH', 'number' => 'L-100', 'customerNumber' => 'KD-4711', 'contact' => '', 'contactPerson' => 'Frau Beispiel',
            'street' => 'Lagerstraße', 'houseNumber' => '5', 'postalCode' => '54321', 'city' => 'Beispielstadt', 'country' => 'Deutschland', 'extension' => ''];
        $items = [];
        for ($index = 1; $index <= 6; $index++) {
            $items[] = ['position' => $index, 'article_number' => 'ART-' . (1000 + $index), 'description' => 'Installationsmaterial Artikel ' . $index, 'notes' => $index === 2 ? 'bitte auf Palette' : '',
                'quantity' => (string) (10 * $index), 'unit' => 'Stk', 'unit_price' => number_format(2.35 * $index, 2, '.', ''), 'line_total' => number_format(23.5 * $index * $index, 2, '.', '')];
        }
        return [[
            'supplier_snapshot' => json_encode($supplier, JSON_UNESCAPED_UNICODE), 'revision' => 1, 'order_number' => 'BE-MUSTER-1', 'order_date' => '2026-12-21',
            'expected_delivery_date' => '2026-12-28', 'order_reference' => 'AU-MUSTER-1 · Elektroinstallation Werkstatt', 'title' => 'Material Unterverteilung',
            'delivery_address' => "Baustelle Werkstatt\nMusterstraße 1\n12345 Musterstadt", 'notes' => 'Anlieferung werktags 7–15 Uhr.', 'items_total' => '2051.75',
        ], $items];
    }
}

$target = $argv[1] ?? $root . '/var/pdf-samples/' . date('Ymd-His');
// Ohne Schreibrecht auf var/ (z. B. Host-Verzeichnis) ins temporäre Verzeichnis ausweichen.
if (!isset($argv[1]) && !is_dir($target) && !@mkdir($target, 0775, true)) {
    $target = sys_get_temp_dir() . '/calight-pdf-samples/' . date('Ymd-His');
}
if (!is_dir($target) && !@mkdir($target, 0775, true) && !is_dir($target)) {
    fwrite(STDERR, 'Zielverzeichnis kann nicht angelegt werden: ' . $target . PHP_EOL);
    exit(1);
}
exit((new PdfSamples($target))->run());
