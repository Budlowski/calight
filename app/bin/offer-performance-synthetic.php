#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Laufzeitmessung großer Angebote (Phase 5.9.3, PERF-004 und PERF-005) mit isolierten, synthetischen Testdaten.
 *
 * Gemessen wird je Positionsanzahl (Standard 300 und 1000, je zwei Kalkulationsbausteine, jede dritte Position mit
 * Langtext):
 *  - Neuberechnung im Angebotseditor: dieselbe Arbeit wie POST /api/offer-calculation/calculate je Änderung
 *    (JSON lesen, OfferValidator, OfferCalculator, Antwort kodieren) und die Größe von Anfrage und Antwort;
 *  - PDF-Erzeugung mit dem echten Angebotsrenderer (OfferPdfService) in beiden Vorlagen: Laufzeit, Seitengröße der Datei.
 * Jeweils mit Spitzenspeicher. Arbeitet in einer temporären Datenbank (Praxisfall der Tests, ausschließlich
 * Testdaten), die danach gelöscht wird; Betriebsdatenbank, Einstellungen und Archive werden nicht berührt.
 *
 * Aufruf auf OMV:
 *   docker exec -u www-data -w /var/www/app kalkulationssoftware php bin/offer-performance-synthetic.php
 *   docker exec -u www-data -w /var/www/app kalkulationssoftware php bin/offer-performance-synthetic.php --positions=300,1000,2000
 */

namespace App\Tests\Integration;

use App\Application\OfferPdfService;
use App\Application\PdfTemplates;
use App\Domain\Calculation\PriceCalculator;
use App\Domain\Offer\OfferCalculator;
use App\Domain\Offer\OfferValidator;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use App\Support\Uuid;
use App\Tests\TestCase;
use Throwable;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require $root . '/tests/TestCase.php';
require $root . '/tests/Integration/MeasurementPractice.php';

$options = getopt('', ['positions::']);
$sizes = array_values(array_filter(array_map('intval', explode(',', (string) ($options['positions'] ?? '300,1000'))), static fn (int $size): bool => $size > 0));

$runner = new class extends TestCase {
    use MeasurementPractice;

    /** @param list<int> $sizes */
    public function run(array $sizes): void
    {
        $this->withPractice(function (array $env) use ($sizes): void {
            $pdo = $env['pdo'];
            $validator = new OfferValidator();
            $calculator = new OfferCalculator(new PriceCalculator());
            $pdf = new OfferPdfService($pdo, new DocumentSettingsRepository($pdo), $validator, $calculator);
            [$project, $customer] = self::objectAndCustomer($pdo, 'Synthetisches Großprojekt', 'Synthetischer Testkunde GmbH', 'Teststraße 1, 12345 Teststadt');
            foreach ($sizes as $size) {
                $offer = self::offer($project, $customer, $size);
                $request = json_encode($offer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                printf("\n%d Positionen (Anfrage %.0f KB)\n", $size, strlen($request) / 1024);
                $this->measure('Neuberechnung je Änderung (calculate)', static function () use ($request, $validator, $calculator): string {
                    $decoded = json_decode($request, true, flags: JSON_THROW_ON_ERROR);
                    $validator->validate($decoded);
                    $response = json_encode($calculator->calculate($decoded), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    return sprintf('Antwort %.0f KB', strlen($response) / 1024);
                });
                foreach (PdfTemplates::LABELS as $template => $label) {
                    $this->measure('PDF ' . $label, static function () use ($pdf, $offer, $template): string {
                        $document = $pdf->render($offer, $template);
                        return sprintf('%.0f KB, %d Seiten', strlen($document) / 1024, preg_match_all('/\/Type\s*\/Page[^s]/', $document));
                    });
                }
            }
        });
    }

    private function measure(string $label, callable $run): void
    {
        gc_collect_cycles();
        memory_reset_peak_usage();
        $base = memory_get_usage();
        $start = hrtime(true);
        try {
            $detail = $run();
        } catch (Throwable $exception) {
            $detail = 'Fehler: ' . $exception::class . ' – ' . $exception->getMessage();
        }
        printf("  %-40s %7.0f ms %6.1f MB  %s\n", $label, (hrtime(true) - $start) / 1e6, (memory_get_peak_usage() - $base) / 1048576, $detail);
    }

    /** Angebot mit $size Positionen in zehn Titeln, je Position zwei manuelle Kalkulationsbausteine. @return array<string,mixed> */
    private static function offer(string $project, string $customer, int $size): array
    {
        $long = 'Liefern und fachgerecht montieren einschließlich Befestigungsmaterial, Kleinteilen und Anschluss. Ausführung nach DIN VDE und den anerkannten Regeln der Technik.';
        $titles = [];
        for ($title = 0; $title < 10; $title++) {
            $titles[$title] = ['id' => Uuid::v4(), 'type' => 'title', 'name' => 'Titel ' . ($title + 1), 'description' => '', 'children' => []];
        }
        for ($number = 0; $number < $size; $number++) {
            $component = static fn (string $name, string $type, string $unit, string $quantity, string $price, string $markup): array => [
                'id' => Uuid::v4(), 'masterDataId' => null, 'sourceArticleNumber' => null, 'name' => $name, 'calculationType' => $type, 'unit' => $unit,
                'quantity' => $quantity, 'costPrice' => $price, 'markupPercent' => $markup, 'priceMode' => 'manual',
            ];
            $titles[$number % 10]['children'][] = [
                'id' => Uuid::v4(), 'type' => 'position', 'positionType' => $number % 25 === 24 ? 'bedarf' : 'normal',
                'shortText' => 'Synthetische Leistung ' . ($number + 1), 'longText' => $number % 3 === 0 ? $long : '',
                'quantity' => sprintf('%d.%03d', 1 + $number % 40, ($number * 7) % 1000), 'unit' => $number % 2 === 0 ? 'm' : 'Stk', 'manualUnitPrice' => null,
                'components' => [
                    $component('Material ' . ($number + 1), 'material', 'Stk', '1.000', sprintf('%d.%04d', 2 + $number % 90, ($number * 37) % 10000), '18.50'),
                    $component('Montage', 'labor', 'h', sprintf('0.%03d', 100 + $number % 800), '42.0000', '25.00'),
                ],
            ];
        }
        return [
            'schemaVersion' => 1, 'id' => Uuid::v4(), 'projectId' => $project, 'customerId' => $customer, 'offerNumber' => null, 'revision' => 0,
            'status' => 'draft', 'title' => 'Synthetisches Großangebot (' . $size . ' Positionen)',
            'createdAt' => '2026-12-01T08:00:00Z', 'updatedAt' => '2026-12-01T08:00:00Z', 'documentDate' => '2026-12-20',
            'offerAdjustment' => ['type' => 'discount', 'mode' => 'percentage', 'value' => '3.00', 'label' => 'Projektnachlass'],
            'nodes' => array_values($titles),
        ];
    }
};

echo "Synthetische Großangebote (ausschließlich Testdaten, temporäre Datenbank)\n";
$runner->run($sizes);
