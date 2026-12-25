#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Beispiel-PDFs beider Vorlagen („Klassisch“, „Kompakt“) zur visuellen Prüfung (Phase 5.7.1).
 *
 * Arbeitet ausschließlich in einer temporären, isolierten Datenbank mit erfundenen Testdaten (gemeinsamer
 * Praxisfall der Tests). Die Produktionsdatenbank, Dokumenteinstellungen und Archive werden weder gelesen
 * noch verändert. Die PDFs werden mit derselben PDF-Erzeugung wie im Betrieb erstellt.
 *
 * Aufruf auf OMV (Ausgabe unter var/pdf-samples/<Zeitstempel>/):
 *   docker exec -u www-data -w /var/www/app kalkulationssoftware php bin/pdf-samples.php
 * Optional ein anderes Zielverzeichnis:
 *   docker exec -u www-data -w /var/www/app kalkulationssoftware php bin/pdf-samples.php /tmp/calight-pdf
 */

namespace App\Tests\Integration;

use App\Application\DailyReportPdfService;
use App\Application\DocumentArchive;
use App\Application\DocumentSettingsService;
use App\Application\MeasurementPdfService;
use App\Application\OfferPdfService;
use App\Application\PdfSampleDocument;
use App\Application\PdfTemplates;
use App\Application\PurchaseOrderPdfService;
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

            // 1. Musterdokument (Grenzfälle der Seitengestaltung).
            foreach (['logo-breit' => $logoWide, 'logo-hoch' => $logoTall, 'ohne-logo' => null] as $variant => $logo) {
                $settings->save($company + ['logoData' => $logo]);
                foreach (PdfTemplates::LABELS as $template => $label) {
                    $this->sample("01_Muster_{$label}_{$variant}", fn (): string => PdfSampleDocument::render($repository->get(), $template));
                }
            }
            $settings->save($company + ['logoData' => $logoWide]);
            foreach (PdfTemplates::LABELS as $template => $label) {
                $this->sample("02_Muster_{$label}_mehrseitig", fn (): string => PdfSampleDocument::render($repository->get(), $template, ['long' => true]));
                $this->sample("03_Muster_{$label}_lange-Anschrift", fn (): string => PdfSampleDocument::render($repository->get(), $template, ['longAddress' => true]));
            }
            $settings->save(['companyName' => 'Elektro Beispiel', 'legalForm' => '', 'owner' => '', 'logoData' => null] + $company);
            foreach (PdfTemplates::LABELS as $template => $label) {
                $this->sample("04_Muster_{$label}_kurzer-Name-ohne-Logo", fn (): string => PdfSampleDocument::render($repository->get(), $template));
            }
            $settings->save($company + ['logoData' => $logoWide]);

            // 2. Angebote: einseitig und umfangreich (lange Langtexte, Titel, Bedarf, Nachlass).
            $offers = new OfferPdfService($pdo, $repository, new OfferValidator(), new OfferCalculator(new PriceCalculator()));
            [$project, $customer] = self::objectAndCustomer($pdo, 'Neubau Bürogebäude Musterpark, Bauabschnitt 2', 'Musterkunde Gebäudetechnik und Facility-Management GmbH', 'Musterpark 1, 12345 Musterstadt');
            foreach (PdfTemplates::LABELS as $template => $label) {
                $this->sample("10_Angebot_{$label}_einseitig", fn (): string => $offers->render($this->offer($project, $customer, false), $template));
                $this->sample("11_Angebot_{$label}_umfangreich", fn (): string => $offers->render($this->offer($project, $customer, true), $template));
            }

            // 3. Aufmaße, Gesamtaufmaß und Rapport aus dem Praxisfall.
            $archive = new DocumentArchive(new GeneratedDocumentRepository($pdo), new AttachmentStore(sys_get_temp_dir() . '/calight-pdf-samples-' . bin2hex(random_bytes(4))));
            $measurementPdf = new MeasurementPdfService($env['service'], new MeasurementRepository($pdo), $repository, $archive);
            $measurementId = (string) $pdo->query("SELECT id FROM measurements WHERE status = 'completed' ORDER BY measurement_number LIMIT 1")->fetchColumn();
            $measurement = $env['service']->detail($measurementId, $env['office']);
            $report = $this->evaluatedReport($env, '2026-12-21', [['Arbeitszeit Monteur', '5', 'h', '60.00'], ['Zusätzliche Schalterdosen', '10', 'Stk', '5.00']]);
            $workReportPdf = new WorkReportPdfService($env['reports'], $repository, $archive);
            foreach (PdfTemplates::LABELS as $template => $label) {
                $this->sample("20_Aufmassnachweis_{$label}_ohne-Preise", fn (): string => $measurementPdf->render($measurement, null, false, $template));
                $this->sample("21_Aufmass_bewertet_{$label}", fn (): string => $measurementPdf->render($measurement, null, true, $template));
                $this->sample("22_Gesamtaufmass_bewertet_{$label}", fn (): string => $measurementPdf->orderSummary($env['orderId'], $env['office'], true, ['layout' => $template, 'signatures' => true])['pdf']);
                $this->sample("23_Rapport_{$label}", fn (): string => $workReportPdf->render($env['reports']->detail((string) $report['id'], $env['office']), null, null, $template));
            }

            // 4. Tagesbericht und Bestellung (synthetische Datenstände).
            $purchase = new PurchaseOrderPdfService($repository);
            foreach (PdfTemplates::LABELS as $template => $label) {
                $this->sample("30_Tagesbericht_{$label}", fn (): string => DailyReportPdfService::render($this->dailyReport(), $repository->get(), static fn (): ?string => null, null, 1, $template)['pdf']);
                [$order, $items] = $this->purchaseOrder();
                $this->sample("31_Bestellung_{$label}", fn (): string => $purchase->render($order, $items, false, $template));
            }
            // Schwarz-Weiß-Prüfung: graue Akzentfarbe (entspricht etwa einem Schwarz-Weiß-Ausdruck).
            $settings->save(array_replace($company, ['logoData' => $logoWide, 'accentColor' => '#3a3a3a']));
            $this->sample('40_Angebot_Klassisch_graustufen', fn (): string => $offers->render($this->offer($project, $customer, true), PdfTemplates::CLASSIC));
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
    private function offer(string $project, string $customer, bool $long): array
    {
        $position = static fn (string $text, string $quantity, string $unit, string $price, string $long = '', string $type = 'normal'): array => [
            'id' => Uuid::v4(), 'type' => 'position', 'positionType' => $type, 'shortText' => $text, 'longText' => $long,
            'quantity' => $quantity, 'unit' => $unit, 'manualUnitPrice' => $price, 'components' => [],
        ];
        $description = 'Liefern und fachgerecht montieren einschließlich Befestigungsmaterial, Kleinteilen und Anschluss. Ausführung nach DIN VDE und den anerkannten Regeln der Technik.';
        if (!$long) {
            $nodes = [['id' => Uuid::v4(), 'type' => 'title', 'name' => 'Elektroinstallation', 'description' => '', 'children' => [
                $position('Unterverteilung 3-reihig, Aufputz', '1.000', 'Stk', '480.00', $description),
                $position('Leitung NYM-J 3×1,5 mm² verlegen', '120.000', 'm', '3.29'),
                $position('Schalterprogramm reinweiß, Wippe und Rahmen', '14.000', 'Stk', '18.40'),
            ]]];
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
if (!is_dir($target) && !mkdir($target, 0775, true) && !is_dir($target)) {
    fwrite(STDERR, 'Zielverzeichnis kann nicht angelegt werden: ' . $target . PHP_EOL);
    exit(1);
}
exit((new PdfSamples($target))->run());
