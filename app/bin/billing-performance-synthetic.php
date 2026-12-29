<?php

declare(strict_types=1);

/*
 * Teil von bin/billing-performance-check.php (Option --synthetic, Phase 5.8.1, erweitert in 5.9.3): Laufzeit der
 * globalen Abrechnungsübersicht und der Dashboard-Abrechnungsdaten auf einer eigenen, temporären Testdatenbank.
 *
 * Grundlage ist der Praxisfall der Integrationstests (MeasurementPractice, ausschließlich Testdaten). Jeder
 * weitere Auftrag entsteht über die echten Dienste (Angebot → Auftrag → Aufmaß → Abrechnung), gemischt:
 * jeder zweite mit erfasster Teilrechnung, jeder dritte mit vorbereiteter Abrechnung, jeder fünfte ohne Aufmaß.
 * Die Betriebsdatenbank wird nicht geöffnet; die temporäre Datenbank wird am Ende gelöscht.
 *
 * Optionen:
 *   --levels=50,200,1000   Bestandsstufen (Standard; z. B. --levels=50,200,1000,2500 für die frühere 2.000er-Grenze)
 *   --origins              zusätzlich: SQL-Anweisungen der Übersicht nach Herkunft (Repository ← Dienst)
 *   --closed               realistischer Bestand: je Stufe werden rund 80 % der Aufträge ohne vorbereitete
 *                          Abrechnung operativ und kaufmännisch abgeschlossen (nur in der Testdatenbank)
 *
 * Ausgabe je Messung: Laufzeit, SQL-Anweisungen (vorbereitet bzw. direkt ausgeführt), Spitzenspeicher, Treffer und
 * eine Prüfsumme der fachlichen Ergebnisse. Prüfsummen sind zwischen zwei Codeständen vergleichbar (gleiche Stufen
 * und Optionen): gleiche Prüfsumme = gleiche Kennzahlen. Zusätzlich: Dashboard und verlinkte Ansichten gleich?
 */

use App\Application\BillingOverviewService;
use App\Infrastructure\Persistence\BillingRepository;

require dirname(__DIR__) . '/tests/TestCase.php';
require dirname(__DIR__) . '/tests/Integration/MeasurementPractice.php';

/** Zählt jede vorbereitete bzw. direkt ausgeführte Anweisung (PDO erzeugt je prepare()/query() ein Objekt). */
final class SyntheticCountingStatement extends PDOStatement
{
    public static int $statements = 0;
    /** @var array<string,int>|null Herkunft je Anweisung (nur mit --origins) */
    public static ?array $origins = null;

    protected function __construct()
    {
        self::$statements++;
        if (self::$origins !== null) {
            // Herkunft: erste Methode einer Calight-Klasse und deren Aufrufer (z. B. Repository ← Dienst).
            $frames = array_values(array_filter(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12),
                static fn (array $frame): bool => str_starts_with((string) ($frame['class'] ?? ''), 'App\\') && !str_starts_with((string) $frame['class'], 'App\\Tests')));
            $name = static fn (?array $frame): string => $frame === null ? '?' : substr(strrchr('\\' . $frame['class'], '\\'), 1) . '::' . $frame['function'];
            $key = $name($frames[0] ?? null) . ' ← ' . $name($frames[1] ?? null);
            self::$origins[$key] = (self::$origins[$key] ?? 0) + 1;
        }
    }
}

$options = getopt('', ['synthetic', 'levels::', 'closed', 'origins']);
$levels = array_values(array_filter(array_map('intval', explode(',', (string) ($options['levels'] ?? '50,200,1000'))), static fn (int $level): bool => $level > 0));
sort($levels);

$runner = new class extends App\Tests\TestCase {
    use App\Tests\Integration\MeasurementPractice;

    private int $counter = 0;

    /** @param list<int> $levels */
    public function run(array $levels, bool $closedShare, bool $origins = false): void
    {
        $this->withPractice(function (array $env) use ($levels, $closedShare, $origins): void {
            $env['pdo']->setAttribute(PDO::ATTR_STATEMENT_CLASS, [SyntheticCountingStatement::class, []]);
            $overview = new BillingOverviewService($env['pdo'], $env['billing'], new BillingRepository($env['pdo']), $env['closure'], $env['modules']);
            $count = 1;
            foreach ($levels as $level) {
                $start = hrtime(true);
                while ($count < $level) {
                    $this->addOrder($env, $count++);
                }
                $closed = $closedShare ? $this->closeMost($env['pdo']) : 0;
                $orders = (int) $env['pdo']->query('SELECT COUNT(*) FROM orders')->fetchColumn();
                printf("\n%d Aufträge (Aufbau %.1f s%s)\n", $orders, (hrtime(true) - $start) / 1e9, $closedShare ? sprintf(', davon %d kaufmännisch abgeschlossen', $closed) : '');
                $views = [];
                foreach (['open' => 'Übersicht: kaufmännisch offen', 'billable' => 'Übersicht: Jetzt abrechenbar', 'prepared' => 'Übersicht: Vorbereitet',
                    'completed_open' => 'Übersicht: Abschluss ausstehend', 'all' => 'Übersicht: alle, nach Abgerechnet'] as $state => $label) {
                    [$result, $line] = $this->measure(fn (): array => $overview->orders(['state' => $state, 'sort' => $state === 'all' ? 'invoiced' : 'action', 'page' => '2'], $env['office']));
                    $views[$state] = $result;
                    printf("  %-36s %s %5d Treffer  Prüfsumme %s\n", $label, $line, $result['total'], self::checksum($result['totals'] + ['total' => $result['total']]));
                }
                if ($origins) {
                    // Aufschlüsselung der Übersicht „kaufmännisch offen“ nach Herkunft (je Auftrag gemittelt).
                    SyntheticCountingStatement::$origins = [];
                    $overview->orders(['state' => 'open'], $env['office']);
                    $counted = SyntheticCountingStatement::$origins;
                    SyntheticCountingStatement::$origins = null;
                    arsort($counted);
                    printf("  SQL nach Herkunft (Übersicht kaufmännisch offen, %d Aufträge):\n", $orders);
                    foreach (array_slice($counted, 0, 25, true) as $origin => $number) {
                        printf("    %7d  %5.1f/Auftrag  %s\n", $number, $number / max(1, $orders), $origin);
                    }
                }
                [$dashboard, $line] = $this->measure(fn (): array => $overview->dashboard($env['office']));
                $figures = array_map(static fn (mixed $group): mixed => is_array($group) ? array_diff_key($group, ['first' => true]) : $group, $dashboard);
                printf("  %-36s %s %5d abrechenbar  Prüfsumme %s\n", 'Dashboard (Abrechnungsdaten)', $line, $dashboard['billable']['orders'], self::checksum($figures));
                // Dashboard und verlinkte Ansichten müssen dieselben Zahlen liefern (eine Datenquelle).
                $same = $dashboard['billable']['orders'] === $views['billable']['total'] && $dashboard['billable']['net'] === $views['billable']['totals']['billable']
                    && $dashboard['prepared']['orders'] === $views['prepared']['total'] && $dashboard['prepared']['net'] === $views['prepared']['totals']['prepared']
                    && $dashboard['completedOpen']['orders'] === $views['completed_open']['total'];
                printf("  %-36s %s\n", 'Dashboard = Übersicht', $same ? 'ja' : 'ABWEICHUNG');
                [, $line] = $this->measure(fn (): array => $env['billing']->page(['period' => 'year'], $env['office']));
                printf("  %-36s %s\n", 'Belege mit Periodensummen', $line);
            }
        });
    }

    /** @return array{0:mixed,1:string} Ergebnis und Messzeile (Laufzeit, SQL-Anweisungen, Spitzenspeicher) */
    private function measure(callable $run): array
    {
        gc_collect_cycles();
        memory_reset_peak_usage();
        $base = memory_get_usage();
        $statements = SyntheticCountingStatement::$statements;
        $start = hrtime(true);
        $result = $run();
        $line = sprintf('%7.0f ms %7d SQL %6.1f MB', (hrtime(true) - $start) / 1e6, SyntheticCountingStatement::$statements - $statements, (memory_get_peak_usage() - $base) / 1048576);
        return [$result, $line];
    }

    /** @param array<array-key,mixed> $values */
    private static function checksum(array $values): string
    {
        return substr(hash('sha256', json_encode($values, JSON_THROW_ON_ERROR)), 0, 12);
    }

    /**
     * Realistischer Bestand: rund 80 % der offenen Aufträge ohne vorbereitete Abrechnung operativ und kaufmännisch
     * abschließen (nur in der temporären Testdatenbank; die Integritäts-Trigger bleiben aktiv).
     */
    private function closeMost(PDO $pdo): int
    {
        $ids = $pdo->query("SELECT o.id FROM orders o WHERE o.billing_closed_at IS NULL
            AND NOT EXISTS (SELECT 1 FROM billings b WHERE b.order_id = o.id AND b.status = 'prepared') ORDER BY o.order_number")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $index => $id) {
            if ($index % 5 === 4) {
                continue;
            }
            try {
                $pdo->prepare("UPDATE orders SET status = 'completed' WHERE id = :id")->execute(['id' => $id]);
                $pdo->prepare("UPDATE orders SET billing_closed_at = '2026-12-28T10:00:00Z', billing_closure_kind = 'complete' WHERE id = :id")->execute(['id' => $id]);
            } catch (PDOException) {
                // Von einem Integritäts-Trigger abgelehnt: Auftrag bleibt offen.
            }
        }
        return (int) $pdo->query('SELECT COUNT(*) FROM orders WHERE billing_closed_at IS NOT NULL')->fetchColumn();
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
echo "Spalten: Laufzeit · SQL-Anweisungen · Spitzenspeicher · Treffer · Prüfsumme der Kennzahlen\n";
$runner->run($levels, array_key_exists('closed', $options), array_key_exists('origins', $options));
