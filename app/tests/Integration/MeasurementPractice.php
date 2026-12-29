<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\BillingService;
use App\Application\MeasurementService;
use App\Application\ModuleService;
use App\Application\OfferPdfService;
use App\Application\OfferService;
use App\Application\OrderService;
use App\Application\PositionBillingService;
use App\Application\QuantityDecisionService;
use App\Application\WorkReportService;
use App\Domain\Billing\BillingConflictException;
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
use App\Infrastructure\Persistence\MeasurementRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Infrastructure\Persistence\OfferJsonStore;
use App\Infrastructure\Persistence\OfferRepository;
use App\Infrastructure\Persistence\OrderRepository;
use App\Infrastructure\Persistence\PositionBillingRepository;
use App\Infrastructure\Persistence\ObjectLookupRepository;
use App\Infrastructure\Persistence\QuantityDecisionRepository;
use App\Infrastructure\Persistence\WorkReportRepository;
use App\Support\Uuid;
use App\Tests\TestCase;
use PDO;
use PDOException;

/**
 * Gemeinsamer Praxisfall „Elektro-Rohinstallation“ (ausschließlich Testdaten) für die Abrechnung aus
 * Aufmaßen (Phase 5.5.2) und die Rechnungskorrekturen mit Mengenfreigaben (Phase 5.5.3). AM1 und AM2
 * sind abgeschlossen; 1.03 und 2.01 haben ungeklärte Mehrmengen (18 Stk., 50 m).
 */
trait MeasurementPractice
{
    protected const POSITIONS = [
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

    /** @param array<string,mixed> $env @param list<array{0:string,1:string,2:string,3:string}> $items @return array<string,mixed> */
    protected function evaluatedReport(array $env, string $date, array $items): array
    {
        $employee = Uuid::v4();
        $env['pdo']->prepare("INSERT INTO employees(id,display_name,hourly_cost_rate,active,created_at,updated_at) VALUES(:id,'Monteur Test','40.0000',1,'2026-12-01T00:00:00Z','2026-12-01T00:00:00Z')")
            ->execute(['id' => $employee]);
        $order = $env['orders']->detail($env['orderId']);
        if (($order['status'] ?? '') === 'open') {
            $env['orders']->changeStatus($env['orderId'], 'open', 'in_progress');
        }
        $service = $env['reports'];
        $draft = $service->create(['orderId' => $env['orderId'], 'workDate' => $date], $env['office']);
        $saved = $service->update($draft['id'], ['version' => $draft['version'], 'workDate' => $date, 'workDateTo' => '', 'contactPerson' => '', 'notes' => '',
            'description' => 'Zusätzliche Schalterdosen', 'materials' => [], 'labor' => [['employeeId' => $employee, 'hours' => '5', 'workDate' => $date, 'activity' => 'Montage']]], $env['office']);
        $submitted = $service->submit($saved['id'], ['version' => $saved['version']], $env['office']);
        $billed = $service->saveBilling($submitted['id'], ['version' => $submitted['version'], 'items' => array_map(static fn (array $item): array => [
            'type' => $item[2] === 'h' ? 'labor' : 'material', 'description' => $item[0], 'quantity' => $item[1], 'unit' => $item[2], 'unitPrice' => $item[3],
        ] + (isset($item[4]) ? ['billingMode' => $item[4]] : []), $items)], $env['office']);
        return $service->process($submitted['id'], ['version' => $billed['version']], $env['office']);
    }

    /** @param array<string,mixed> $env @param list<string> $numbers */
    protected function recognize(array $env, array $numbers): void
    {
        $overview = $env['quantities']->overview($env['orderId'], $env['office']);
        $items = array_map(static fn (string $number): array => ['key' => $env['keys'][$number], 'token' => $overview['positions'][$env['keys'][$number]]['token']], $numbers);
        $env['quantities']->recognizeAll($env['orderId'], ['items' => $items], $env['office']);
    }

    /** @param array<string,mixed> $view @return list<array{segment:string,quantity:string}> */
    protected function allAvailable(array $view): array
    {
        return array_values(array_map(static fn (array $segment): array => ['segment' => $segment['id'], 'quantity' => $segment['available']],
            array_filter($view['segments'], static fn (array $segment): bool => $segment['pot'] !== null && (float) $segment['available'] > 0 && $segment['reason'] === null)));
    }

    /** @param array<string,mixed> $view @return array<string,mixed> */
    protected function measurementState(array $view, string $id): array
    {
        foreach ($view['measurements'] as $measurement) {
            if ($measurement['id'] === $id) {
                return $measurement;
            }
        }
        throw new \RuntimeException('Aufmaß fehlt in der Auswahl.');
    }

    /** @param array<string,mixed> $view @return list<array{segment:string,quantity:string}> */
    protected function items(array $view, string $root): array
    {
        return array_values(array_map(static fn (array $segment): array => ['segment' => $segment['id'], 'quantity' => $segment['available']],
            array_filter($view['segments'], static fn (array $segment): bool => $segment['rootId'] === $root && $segment['pot'] !== null && (float) $segment['available'] > 0)));
    }

    /** @param array<string,mixed> $env @param list<array{0:string,1:string}> $items */
    protected function complete(array $env, array $items, string $date, ?string $correctionOf = null): string
    {
        $draft = $env['service']->create($correctionOf !== null ? ['correctionOf' => $correctionOf, 'measurementDate' => $date]
            : ['orderId' => $env['orderId'], 'title' => 'Teilaufmaß', 'measurementDate' => $date], $env['office']);
        $draft = $env['service']->update($draft['id'], ['version' => $draft['version'], 'title' => $draft['title'], 'measurementDate' => $date, 'serviceFrom' => $date, 'serviceTo' => $date, 'notes' => '',
            'items' => array_map(fn (array $item): array => ['key' => $env['keys'][$item[0]], 'quantity' => $item[1]], $items)], $env['office']);
        $result = $env['service']->complete($draft['id'], ['version' => $draft['version'], 'confirmOverrun' => true], $env['office']);
        $this->assertSame(true, $result['completed']);
        return (string) $result['measurement']['id'];
    }

    /** @param callable(array<string,mixed>):void $test */
    protected function withPractice(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-measurement-billing-' . bin2hex(random_bytes(6));
        mkdir($tmp, 0770, true);
        try {
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            self::useReleasedOrderVisibility($pdo);
            $now = '2026-12-01T08:00:00Z';
            $customer = Uuid::v4();
            self::insertCustomer($pdo, ['id' => $customer, 'customer_number' => 'K-TEST', 'customer_type' => 'company', 'company_name' => 'Testkunde Abrechnung']);
            $office = $this->user($pdo, 'office', $now);
            $technician = $this->user($pdo, 'technician', $now);

            $offers = new OfferRepository($pdo);
            $validator = new OfferValidator();
            $calculator = new OfferCalculator(new PriceCalculator());
            $numbers = new NumberRangeRepository($pdo);
            $offerService = new OfferService($pdo, new ObjectLookupRepository($pdo), $offers, new OfferJsonStore($tmp . '/offers', $validator), $calculator, $numbers,
                new OfferPdfService($pdo, new DocumentSettingsRepository($pdo), $validator, $calculator));
            $decisions = new QuantityDecisionRepository($pdo);
            $measurements = new MeasurementService($pdo, new MeasurementRepository($pdo), new OrderRepository($pdo), $numbers, new \App\Domain\Order\OrderBasisPositions(), $decisions);
            $closure = new \App\Application\OrderClosureCheck($pdo, $measurements);
            $orders = new OrderService($pdo, new OrderRepository($pdo), $offers, $offerService, $numbers, $measurements, $closure);
            $modules = new ModuleService($pdo);
            $positions = new PositionBillingService($measurements, new PositionBillingRepository($pdo));
            $billing = new BillingService($pdo, new BillingRepository($pdo), $numbers, new AttachmentStore($tmp . '/documents'), $modules, $positions);
            $closure->useBilling($billing);

            $ids = [];
            $nodes = [];
            foreach (['1' => 'Vorarbeiten und Schlitze', '2' => 'Leitungen'] as $titleNumber => $titleName) {
                $children = [];
                foreach (self::POSITIONS as $number => [$text, $quantity, $unit, $price]) {
                    if (str_starts_with($number, $titleNumber . '.')) {
                        $ids[$number] = Uuid::v4();
                        $children[] = ['id' => $ids[$number], 'type' => 'position', 'positionType' => 'normal', 'shortText' => $text, 'longText' => '',
                            'quantity' => $quantity, 'unit' => $unit, 'manualUnitPrice' => $price, 'components' => []];
                    }
                }
                $nodes[] = ['id' => Uuid::v4(), 'type' => 'title', 'name' => $titleName, 'description' => '', 'children' => $children];
            }
            $offerId = $offerService->createDraft(null, 'Elektro-Rohinstallation für ein Einfamilienhaus', $customer);
            $loaded = $offerService->loadDraft($offerId);
            $document = $loaded['offer'];
            $document['nodes'] = $nodes;
            $etag = $offerService->saveDraft($offerId, $document, $loaded['etag']);
            $offerService->submitOffer($offerId, $etag, null, '2026-11-30', true);
            $offerService->changeStatus($offerId, 'submitted', 'commissioned');
            $order = $orders->createFromOffer($offerId);
            $keys = array_map(static fn (string $id): string => 'order:' . $order['id'] . ':' . $id, $ids);

            $env = ['pdo' => $pdo, 'service' => $measurements, 'billing' => $billing, 'positions' => $positions, 'orders' => $orders,
                'reports' => new WorkReportService($pdo, new WorkReportRepository($pdo), new OrderRepository($pdo), $numbers, new PriceCalculator(), null, $orders),
                'quantities' => new QuantityDecisionService($pdo, $decisions, $measurements, $billing, $modules, $positions),
                'orderId' => (string) $order['id'], 'office' => $office, 'technician' => $technician, 'keys' => $keys,
                'closure' => $closure, 'modules' => $modules,
                // Zweiter Auftrag desselben Kunden mit gleichem Leistungsverzeichnis (eigene Positionen).
                'newOrder' => function () use ($offerService, $orders, $customer, $nodes): string {
                    $copy = json_decode(json_encode($nodes, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
                    array_walk_recursive($copy, static function (&$value, $field): void {
                        if ($field === 'id') {
                            $value = Uuid::v4();
                        }
                    });
                    $id = $offerService->createDraft(null, 'Elektro-Rohinstallation Nebengebäude', $customer);
                    $loaded = $offerService->loadDraft($id);
                    $document = $loaded['offer'];
                    $document['nodes'] = $copy;
                    $etag = $offerService->saveDraft($id, $document, $loaded['etag']);
                    $offerService->submitOffer($id, $etag, null, '2026-11-30', true);
                    $offerService->changeStatus($id, 'submitted', 'commissioned');
                    return (string) $orders->createFromOffer($id)['id'];
                }];
            foreach ([4 => '2026-12-10', 5 => '2026-12-17'] as $column => $date) {
                $items = [];
                foreach (self::POSITIONS as $number => $row) {
                    if ($row[$column] !== '') {
                        $items[] = [$number, $row[$column]];
                    }
                }
                $this->complete($env, $items, $date);
            }
            $test($env);
        } finally {
            $this->remove($tmp);
        }
    }

    /** @return array{id:string,role:string} */
    protected function user(PDO $pdo, string $role, string $now): array
    {
        $id = Uuid::v4();
        $pdo->prepare('INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES(:id,:username,\'hash\',:name,:role,1,:now,:now)')
            ->execute(['id' => $id, 'username' => $role . '-' . substr($id, 0, 8), 'name' => ucfirst($role), 'role' => $role, 'now' => $now]);
        return ['id' => $id, 'role' => $role];
    }

    protected function remove(string $path): void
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
