<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\DocumentArchive;
use App\Application\MeasurementPdfService;
use App\Application\MeasurementService;
use App\Application\OfferPdfService;
use App\Application\OfferService;
use App\Application\OrderService;
use App\Application\OrderWorkRules;
use App\Domain\Calculation\PriceCalculator;
use App\Domain\Offer\OfferCalculator;
use App\Domain\Offer\OfferValidator;
use App\Domain\Order\OrderValidationException;
use App\Http\AccessDeniedException;
use App\Http\Request;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\AttachmentStore;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use App\Infrastructure\Persistence\GeneratedDocumentRepository;
use App\Infrastructure\Persistence\MeasurementRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Infrastructure\Persistence\OfferJsonStore;
use App\Infrastructure\Persistence\OfferRepository;
use App\Infrastructure\Persistence\OrderRepository;
use App\Infrastructure\Persistence\ObjectLookupRepository;
use App\Security\AuthorizationPolicy;
use App\Security\ConfidentialDataFilter;
use App\Support\Uuid;
use App\Tests\TestCase;
use PDO;

/**
 * Phase 5.4.1: Praxisfall „Elektro-Rohinstallation Einfamilienhaus“ als Regressionstest über den
 * regulären Ablauf (Angebot → Auftrag → zwei Teilaufmaße). Ausschließlich Testdaten; Nummern werden
 * nicht fest erwartet.
 *
 * Auftragssumme 4.936,08 €, AM1 2.984,20 €, AM2 1.964,94 €; erwartet: aufgemessen 4.949,14 €,
 * Mehrmengen 467,26 € (Dosen +18 Stk. = 302,76 €, NYM 3×1,5 +50 m = 164,50 €), offen 454,20 €,
 * innerhalb des Vertrags 4.481,88 €, Fortschritt 90,80 %, aufgemessen/Vertrag 100,26 %, Prognose 5.403,34 €.
 */
final class OrderProgressPracticeTest extends TestCase
{
    private const POSITIONS = [
        // Nummer => [Kurztext, Menge, Einheit, EP, AM1, AM2]
        '1.01' => ['Baustelleneinrichtung und Einmessen', '1.000', 'psch', '375.00', '1', ''],
        '1.02' => ['Installationsschlitze im Mauerwerk', '100.000', 'm', '9.65', '50', '50'],
        '1.03' => ['Unterputzdosen bohren und setzen', '54.000', 'Stk', '16.82', '30', '42'],
        '1.04' => ['Schutzrohr für Bodenstrecken', '80.000', 'm', '5.93', '20', ''],
        '2.01' => ['NYM-J 3×1,5 mm²', '300.000', 'm', '3.29', '350', ''],
        '2.02' => ['NYM-J 5×1,5 mm²', '60.000', 'm', '3.88', '', '60'],
        '2.03' => ['NYM-J 3×2,5 mm²', '140.000', 'm', '3.88', '', '140'],
        '2.04' => ['NYM-J 5×2,5 mm²', '20.000', 'm', '4.92', '', ''],
        '2.05' => ['Leitungen kennzeichnen und Rohinstallation dokumentieren', '1.000', 'psch', '352.00', '1', ''],
    ];

    public function testPracticeCaseProgressMeasurementsAndStatus(): void
    {
        $this->withPracticeOrder(function (array $env): void {
            ['service' => $service, 'pdf' => $pdf, 'office' => $office, 'order' => $order, 'keys' => $keys, 'pdo' => $pdo, 'orders' => $orders] = $env;
            $this->assertSame('4936.08', $order['originalNetTotal']);
            $this->assertSame('0.00', $order['acceptedAddendaNetTotal']);
            $this->assertSame('open', $order['status']);

            // Ein Entwurf ändert den Auftragsstatus nicht.
            $first = $service->create(['orderId' => $order['id'], 'title' => 'Teilaufmaß 1', 'measurementDate' => '2026-12-10'], $office);
            $first = $this->measure($service, $first, $keys, 4, $office, ['serviceFrom' => '2026-12-07', 'serviceTo' => '2026-12-09']);
            $this->assertSame('open', $this->status($pdo, $order['id']), 'Entwürfe lösen keinen Statuswechsel aus.');
            $this->assertSame('2984.20', $first['totals'][0]['netTotal']);
            $this->assertSame('2026-12-07', $first['serviceFrom'], 'Leistungszeitraum getrennt vom Aufmaßdatum.');

            // AM1: 2.01 mit 350 statt 300 m ist eine neue Mehrmenge und muss bestätigt werden.
            $refused = $service->complete($first['id'], ['version' => $first['version']], $office);
            $this->assertSame(false, $refused['completed']);
            $this->assertSame(['2.01'], array_column($refused['overruns'], 'number'));
            $this->assertSame('50.000', $refused['overruns'][0]['newExcess']);
            $am1 = $service->complete($first['id'], ['version' => $first['version'], 'confirmOverrun' => true], $office)['measurement'];
            $this->assertSame('2984.20', $am1['netTotal']);

            // Erster verbindlicher Leistungsnachweis: Offen → In Bearbeitung mit Verlaufseintrag.
            $this->assertSame('in_progress', $this->status($pdo, $order['id']));
            $history = $orders->detail($order['id'])['history'];
            $this->assertTrue(str_starts_with((string) $history[0]['reason'], 'Automatisch: Aufmaß ' . $am1['measurementNumber']));
            $this->assertSame('advance', $history[0]['change_kind']);

            // AM2: die bestätigte Mehrmenge von 2.01 bleibt sichtbar, ohne erneute Bestätigung; neu ist nur 1.03 (+18 Stk.).
            $second = $service->create(['orderId' => $order['id'], 'title' => 'Teilaufmaß 2', 'measurementDate' => '2026-12-17'], $office);
            $second = $this->measure($service, $second, $keys, 5, $office);
            $this->assertSame('1964.94', $second['totals'][0]['netTotal']);
            $this->assertSame('50.000', $this->position($second, $keys['2.01'])['previousExcess']);
            $this->assertSame(['1.03'], array_column($second['overruns'], 'number'));
            $this->assertSame('18.000', $second['overruns'][0]['excess']);
            $this->assertSame('0.000', $second['overruns'][0]['previousExcess']);
            $this->assertSame(false, $service->complete($second['id'], ['version' => $second['version']], $office)['completed']);
            $am2 = $service->complete($second['id'], ['version' => $second['version'], 'confirmOverrun' => true], $office)['measurement'];
            $this->assertSame('1964.94', $am2['netTotal']);

            // Zentrale Leistungsstandsberechnung.
            $progress = $service->orderProgress($order['id'], $office);
            $totals = $progress['totals'];
            $this->assertSame('4936.08', $totals['contractValue']);
            $this->assertSame('4949.14', $totals['measuredValue']);
            $this->assertSame('4481.88', $totals['withinValue']);
            $this->assertSame('454.20', $totals['openValue']);
            $this->assertSame('467.26', $totals['overrunValue']);
            $this->assertSame('90.80', $totals['valueProgress']);
            $this->assertSame('100.26', $totals['measuredShare']);
            $this->assertSame('5403.34', $totals['forecastValue']);
            $this->assertSame(['positions' => 9, 'notStarted' => 1, 'partial' => 1, 'complete' => 5, 'overrun' => 2, 'started' => 8, 'optional' => 0], $totals['counts']);
            $positions = $this->positions($progress);
            $this->assertSame('18.000', $positions['1.03']['overrunQuantity']);
            $this->assertSame('302.76', $positions['1.03']['overrunValue']);
            $this->assertSame('50.000', $positions['2.01']['overrunQuantity']);
            $this->assertSame('164.50', $positions['2.01']['overrunValue']);
            $this->assertSame('60.000', $positions['1.04']['openQuantity']);
            $this->assertSame('not_started', $positions['2.04']['status']);
            $this->assertSame(['30.000', '42.000'], array_column($positions['1.03']['contributions'], 'quantity'), 'Beiträge je Teilaufmaß nachvollziehbar.');
            // Nur belegte Leistungszeiträume (AM1); AM2 hat keinen, sein Aufmaßdatum wird nicht als Leistungszeitraum gedeutet (Phase 5.3.1).
            $this->assertSame(['from' => '2026-12-07', 'to' => '2026-12-09'], $progress['period']);

            // Phase 5.4.2: wertgewichteter Fortschritt je Titel.
            $titles = [];
            foreach ($progress['sources'][0]['nodes'] as $title) {
                $titles[$title['number']] = [$title['agreedValue'], $title['measuredValue'], $title['valueProgress']];
            }
            $this->assertSame(['2722.68', '2669.64', '86.93'], $titles['1']);
            $this->assertSame(['2213.40', '2279.50', '95.55'], $titles['2']);

            // Kumulierter Stand je Aufmaß: historisch (AM1 bleibt nach AM2 unverändert).
            $am2Detail = $service->detail($am2['id'], $office);
            $this->assertSame(['previousNetTotal' => '2984.20', 'currentNetTotal' => '1964.94', 'cumulativeNetTotal' => '4949.14', 'overrunValue' => '467.26'], $am2Detail['cumulative']);
            $am1Detail = $service->detail($am1['id'], $office);
            $this->assertSame(['previousNetTotal' => '0.00', 'currentNetTotal' => '2984.20', 'cumulativeNetTotal' => '2984.20', 'overrunValue' => '164.50'], $am1Detail['cumulative']);
            $technicianDetail = ConfidentialDataFilter::salesValues($am2Detail);
            $technicianView = json_encode($technicianDetail, JSON_THROW_ON_ERROR);
            $this->assertTrue($technicianDetail['cumulative'] === null && !str_contains($technicianView, '4949.14'), 'Kumulierte Werte nicht für Monteure.');

            // Stand nach AM1 (Gesamtaufmaß bis einschließlich AM1).
            $untilFirst = $service->orderProgress($order['id'], $office, ['until' => $am1['id']]);
            $this->assertSame('2984.20', $untilFirst['totals']['measuredValue']);
            $this->assertSame(1, count($untilFirst['measurements']));
            $this->assertSame('2984.20', $service->orderProgress($order['id'], $office, ['date' => '2026-12-15'])['totals']['measuredValue'], 'Stichtag nach Aufmaßdatum.');
            $this->assertThrows(OrderValidationException::class, fn () => $service->orderProgress($order['id'], $office, ['until' => Uuid::v4()]));

            // Auftragsübersicht nutzt dieselbe Berechnung.
            $overview = $service->forOrder($order['id'], $office);
            $this->assertSame('90.80', $overview['summary']['valueProgress']);
            $this->assertSame('4949.14', $overview['completedNetTotal']);

            // Keine automatische Fertigstellung oder Abschluss.
            $this->assertSame('in_progress', $this->status($pdo, $order['id']));

            // Monteure: Mengen ja, Werte nein.
            $filtered = json_encode(ConfidentialDataFilter::salesValues($progress), JSON_THROW_ON_ERROR);
            $this->assertTrue(!str_contains($filtered, '4936.08') && !str_contains($filtered, '467.26') && !str_contains($filtered, '90.80') && !str_contains($filtered, '16.82'));
            $this->assertTrue(str_contains($filtered, '"overrunQuantity":"18.000"'));

            // PDFs: Nachweis ohne Preise, bewertetes Aufmaß mit Einzelpreisen und Beträgen.
            $proof = $pdf->proof($am2['id'], $office)['pdf'];
            $priced = $pdf->pdf($am2['id'], $office)['pdf'];
            $this->assertTrue(!str_contains($proof, '16,82') && !str_contains($proof, '1.964,94'), 'Aufmaßnachweis ohne Preise.');
            $this->assertTrue(str_contains($priced, '16,82') && str_contains($priced, '706,44') && str_contains($priced, '1.964,94'), 'Bewertetes Aufmaß mit EP, Betrag und Nettosumme.');
            $this->assertTrue(str_contains($priced, 'Summe Titel 1: ') || str_contains($priced, '(Summe Titel 1'), 'Titelsummen im bewerteten Aufmaß.');
            $this->assertTrue(str_contains($priced, '(50) Tj') && !str_contains($priced, '50,000'), 'Mengen ohne überflüssige Nachkommastellen.');

            $summaryProof = $pdf->orderSummary($order['id'], $office, false)['pdf'];
            $summaryPriced = $pdf->orderSummary($order['id'], $office, true, ['signatures' => true]);
            $this->assertTrue(str_contains($summaryProof, (string) $am1['measurementNumber']) && str_contains($summaryProof, (string) $am2['measurementNumber']), 'Teilaufmaße nachvollziehbar.');
            $this->assertTrue(!str_contains($summaryProof, '4.949,14') && !str_contains($summaryProof, '16,82'), 'Gesamtaufmaß-Nachweis ohne Preise.');
            $this->assertTrue(str_contains($summaryPriced['pdf'], '4.949,14') && str_contains($summaryPriced['pdf'], '467,26') && str_contains($summaryPriced['pdf'], '454,20'));
            $this->assertTrue(str_contains($summaryPriced['pdf'], '+18'), 'Mehrmenge als +18 ausgewiesen.');
            $this->assertTrue(str_starts_with($summaryPriced['fileName'], 'Gesamtaufmass_bewertet_'));
            $this->assertThrows(AccessDeniedException::class, fn () => $pdf->orderSummary($order['id'], $env['technician'], true));
            $this->assertSame(['measurements.read', 'commercial.read'], AuthorizationPolicy::required(new Request('GET', '/api/measurements/order/x/summary-pdf', [], [], [], '')));
            $this->assertSame(['measurements.read'], AuthorizationPolicy::required(new Request('GET', '/api/measurements/order/x/summary-proof-pdf', [], [], [], '')));
            $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM generated_documents WHERE document_type = 'measurement_summary'")->fetchColumn(), 'Gesamtaufmaß wird nicht archiviert.');
        });
    }

    public function testAutomaticStartOnlyFromOpenAndWithoutDowngrade(): void
    {
        $this->withPracticeOrder(function (array $env): void {
            ['pdo' => $pdo, 'order' => $order, 'orders' => $orders, 'office' => $office] = $env;
            $this->assertTrue(OrderWorkRules::startExecution($pdo, $order['id'], $office['id'], 'Automatisch: Test'));
            $this->assertSame(false, OrderWorkRules::startExecution($pdo, $order['id'], $office['id'], 'Automatisch: Test'), 'Nur einmal, nur aus „Offen“.');
            $orders->changeStatus($order['id'], 'in_progress', 'completed', true);
            $this->assertSame(false, OrderWorkRules::startExecution($pdo, $order['id'], $office['id'], 'Automatisch: Test'), 'Keine Rückstufung abgeschlossener Aufträge.');
            $this->assertSame('completed', $this->status($pdo, $order['id']));
            $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM order_status_history WHERE reason LIKE 'Automatisch:%'")->fetchColumn());
        });
    }

    public function testServicePeriodValidation(): void
    {
        $this->withPracticeOrder(function (array $env): void {
            ['service' => $service, 'office' => $office, 'order' => $order] = $env;
            $draft = $service->create(['orderId' => $order['id']], $office);
            $base = ['version' => $draft['version'], 'title' => 'x', 'measurementDate' => '2026-12-10', 'notes' => '', 'items' => []];
            $this->assertThrows(OrderValidationException::class, fn () => $service->update($draft['id'], $base + ['serviceFrom' => '2026-12-10', 'serviceTo' => '2026-12-01'], $office));
            $this->assertThrows(OrderValidationException::class, fn () => $service->update($draft['id'], $base + ['serviceFrom' => '2026-02-30'], $office));
            $saved = $service->update($draft['id'], $base + ['serviceTo' => '2026-12-09'], $office);
            $this->assertSame(null, $saved['serviceFrom']);
            $this->assertSame('2026-12-09', $saved['serviceTo']);
        });
    }

    /** @param callable(array<string,mixed>):void $test */
    private function withPracticeOrder(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-practice-' . bin2hex(random_bytes(6));
        mkdir($tmp, 0770, true);
        try {
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            self::useReleasedOrderVisibility($pdo);
            $now = '2026-12-01T08:00:00Z';
            $customer = Uuid::v4();
            self::insertCustomer($pdo, ['id' => $customer, 'customer_number' => 'K-TEST', 'customer_type' => 'company', 'company_name' => 'Testkunde Praxisfall']);
            $office = $this->user($pdo, 'office', $now);
            $technician = $this->user($pdo, 'technician', $now);

            $offers = new OfferRepository($pdo);
            $validator = new OfferValidator();
            $calculator = new OfferCalculator(new PriceCalculator());
            $numbers = new NumberRangeRepository($pdo);
            $offerService = new OfferService($pdo, new ObjectLookupRepository($pdo), $offers, new OfferJsonStore($tmp . '/offers', $validator), $calculator, $numbers,
                new OfferPdfService($pdo, new DocumentSettingsRepository($pdo), $validator, $calculator));
            $orders = new OrderService($pdo, new OrderRepository($pdo), $offers, $offerService, $numbers);

            $ids = [];
            $titles = ['1' => 'Vorarbeiten und Schlitze', '2' => 'Leitungen'];
            $nodes = [];
            foreach ($titles as $titleNumber => $titleName) {
                $children = [];
                foreach (self::POSITIONS as $number => [$text, $quantity, $unit, $price]) {
                    if (!str_starts_with($number, $titleNumber . '.')) {
                        continue;
                    }
                    $ids[$number] = Uuid::v4();
                    $children[] = ['id' => $ids[$number], 'type' => 'position', 'positionType' => 'normal', 'shortText' => $text, 'longText' => '',
                        'quantity' => $quantity, 'unit' => $unit, 'manualUnitPrice' => $price, 'components' => []];
                }
                $nodes[] = ['id' => Uuid::v4(), 'type' => 'title', 'name' => $titleName, 'description' => '', 'children' => $children];
            }
            $offerId = $offerService->createDraft(null, 'Elektro-Rohinstallation für ein Einfamilienhaus mit fünf Zimmern', $customer);
            $loaded = $offerService->loadDraft($offerId);
            $document = $loaded['offer'];
            $document['nodes'] = $nodes;
            $etag = $offerService->saveDraft($offerId, $document, $loaded['etag']);
            $offerService->submitOffer($offerId, $etag, null, '2026-11-30', true);
            $offerService->changeStatus($offerId, 'submitted', 'commissioned');
            $order = $orders->createFromOffer($offerId);

            $measurementService = new MeasurementService($pdo, new MeasurementRepository($pdo), new OrderRepository($pdo), $numbers);
            $keys = array_map(static fn (string $id): string => 'order:' . $order['id'] . ':' . $id, $ids);
            $test([
                'pdo' => $pdo,
                'service' => $measurementService,
                'pdf' => new MeasurementPdfService($measurementService, new MeasurementRepository($pdo), new DocumentSettingsRepository($pdo),
                    new DocumentArchive(new GeneratedDocumentRepository($pdo), new AttachmentStore($tmp . '/documents'))),
                'orders' => $orders,
                'order' => $orders->detail($order['id']),
                'office' => $office,
                'technician' => $technician,
                'keys' => $keys,
            ]);
        } finally {
            $this->remove($tmp);
        }
    }

    /**
     * @param array<string,mixed> $measurement
     * @param array<string,string> $keys
     * @param int $column 4 = AM1, 5 = AM2 (Index in POSITIONS)
     * @param array<string,mixed> $actor
     * @param array<string,string> $extra
     * @return array<string,mixed>
     */
    private function measure(MeasurementService $service, array $measurement, array $keys, int $column, array $actor, array $extra = []): array
    {
        $items = [];
        foreach (self::POSITIONS as $number => $row) {
            if ($row[$column] !== '') {
                $items[] = ['key' => $keys[$number], 'quantity' => $row[$column]];
            }
        }
        return $service->update($measurement['id'], [
            'version' => $measurement['version'], 'title' => $measurement['title'], 'measurementDate' => $measurement['measurementDate'],
            'notes' => '', 'items' => $items,
        ] + $extra, $actor);
    }

    /** @param array<string,mixed> $progress @return array<string,array<string,mixed>> Positionen nach Nummer */
    private function positions(array $progress): array
    {
        $result = [];
        $walk = static function (array $nodes) use (&$walk, &$result): void {
            foreach ($nodes as $node) {
                $node['kind'] === 'title' ? $walk($node['children']) : $result[$node['number']] = $node;
            }
        };
        foreach ($progress['sources'] as $source) {
            $walk($source['nodes']);
        }
        return $result;
    }

    /** @param array<string,mixed> $measurement @return array<string,mixed> */
    private function position(array $measurement, string $key): array
    {
        foreach ($measurement['sources'] as $source) {
            foreach ($source['nodes'] as $title) {
                foreach ($title['children'] ?? [] as $node) {
                    if (($node['key'] ?? null) === $key) {
                        return $node;
                    }
                }
            }
        }
        throw new \RuntimeException('Position nicht gefunden: ' . $key);
    }

    private function status(PDO $pdo, string $orderId): string
    {
        return (string) $pdo->query('SELECT status FROM orders WHERE id = ' . $pdo->quote($orderId))->fetchColumn();
    }

    /** @return array{id:string,role:string} */
    private function user(PDO $pdo, string $role, string $now): array
    {
        $id = Uuid::v4();
        $pdo->prepare('INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES(:id,:username,\'hash\',:name,:role,1,:now,:now)')
            ->execute(['id' => $id, 'username' => $role . '-' . substr($id, 0, 8), 'name' => ucfirst($role), 'role' => $role, 'now' => $now]);
        return ['id' => $id, 'role' => $role];
    }

    private function remove(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $child = $path . '/' . $item;
            is_dir($child) ? $this->remove($child) : unlink($child);
        }
        rmdir($path);
    }
}
