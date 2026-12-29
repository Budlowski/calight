<?php

declare(strict_types=1);

/*
 * Teil von bin/billing-performance-check.php (Option --synthetic, Phase 5.8.1): Laufzeit der globalen
 * Abrechnungsübersicht mit 50, 200 und 1000 Aufträgen auf einer eigenen, temporären Testdatenbank.
 *
 * Grundlage ist der Praxisfall der Integrationstests (MeasurementPractice, ausschließlich Testdaten). Jeder
 * weitere Auftrag entsteht über die echten Dienste (Angebot → Auftrag → Aufmaß → Abrechnung), gemischt:
 * jeder zweite mit erfasster Teilrechnung, jeder dritte mit vorbereiteter Abrechnung, jeder fünfte ohne Aufmaß.
 * Die Betriebsdatenbank wird nicht geöffnet; die temporäre Datenbank wird am Ende gelöscht.
 */

use App\Application\BillingOverviewService;
use App\Infrastructure\Persistence\BillingRepository;

require dirname(__DIR__) . '/tests/TestCase.php';
require dirname(__DIR__) . '/tests/Integration/MeasurementPractice.php';

$runner = new class extends App\Tests\TestCase {
    use App\Tests\Integration\MeasurementPractice;

    private int $counter = 0;

    public function run(array $levels): void
    {
        $this->withPractice(function (array $env) use ($levels): void {
            $overview = new BillingOverviewService($env['pdo'], $env['billing'], new BillingRepository($env['pdo']), $env['closure'], $env['modules']);
            $count = 1;
            foreach ($levels as $level) {
                $start = hrtime(true);
                while ($count < $level) {
                    $this->addOrder($env, $count++);
                }
                printf("\n%d Aufträge (Aufbau %.1f s)\n", $level, (hrtime(true) - $start) / 1e9);
                foreach (['open' => 'kaufmännisch offen, Standardsortierung', 'billable' => 'Jetzt abrechenbar', 'all' => 'alle, nach Abgerechnet'] as $state => $label) {
                    $start = hrtime(true);
                    $result = $overview->orders(['state' => $state, 'sort' => $state === 'all' ? 'invoiced' : 'action'], $env['office']);
                    printf("  %-40s %7.0f ms  (%d Treffer, %d auf Seite 1)\n", $label, (hrtime(true) - $start) / 1e6, $result['total'], count($result['items']));
                }
                // Phase 5.8.2: Dashboard (ein Durchlauf über die abrechnungsrelevanten, kaufmännisch offenen Aufträge).
                $start = hrtime(true);
                $dashboard = $overview->dashboard($env['office']);
                printf("  %-40s %7.0f ms  (%d abrechenbar, %d vorbereitet)\n", 'Dashboard (Abrechnung)', (hrtime(true) - $start) / 1e6, $dashboard['billable']['orders'], $dashboard['prepared']['orders']);
                $start = hrtime(true);
                $env['billing']->page(['period' => 'year'], $env['office']);
                printf("  %-40s %7.0f ms\n", 'Belege mit Periodensummen', (hrtime(true) - $start) / 1e6);
            }
        });
    }

    /** @param array<string,mixed> $env */
    private function addOrder(array $env, int $index): void
    {
        $orderId = $env['newOrder']();
        if ($index % 5 === 0) {
            return;
        }
        $basis = json_decode((string) $env['pdo']->query("SELECT basis_json FROM orders WHERE id = '" . $orderId . "'")->fetchColumn(), true);
        $ids = [];
        foreach ($basis['nodes'] ?? [] as $title) {
            foreach ($title['children'] ?? [] as $position) {
                $ids[] = (string) $position['id'];
            }
        }
        $keys = array_combine(array_keys(self::POSITIONS), array_map(static fn (string $id): string => 'order:' . $orderId . ':' . $id, $ids));
        $order = ['orderId' => $orderId, 'keys' => $keys] + $env;
        $measurement = $this->complete($order, [['1.01', '1'], ['1.02', '50'], ['2.01', '200']], '2026-12-10');
        if ($index % 2 === 0 || $index % 3 === 0) {
            $view = $env['billing']->positionSelection($orderId, null, $env['office']);
            $draft = $env['billing']->fromPositions(['orderId' => $orderId, 'items' => $this->items($view, $measurement)], $env['office']);
            $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
            if ($index % 2 === 0) {
                $env['billing']->book($draft['id'], ['version' => $prepared['version'], 'externalNumber' => 'PERF-' . (++$this->counter), 'externalDate' => '2026-12-21',
                    'externalNetTotal' => $prepared['preparedNetTotal'] ?? $draft['draftNetTotal'], 'confirm' => true], null, $env['office']);
            }
        }
    }
};

echo "Synthetische Testdatenbank (ausschließlich Testdaten, wird danach gelöscht)\n";
$runner->run([50, 200, 1000]);
