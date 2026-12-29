#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Ausschließlich lesende Laufzeitprüfung der Abrechnungsberechnungen (Phase 5.5.6, BILLING_MEASUREMENT_CONCEPT 25.7).
 *
 * Öffnet die Datenbank schreibgeschützt (SQLite OPEN_READONLY) und verweigert zusätzlich jede schreibende
 * Anweisung über einen Autorisierer. Misst je Auftrag mit abgeschlossenen Aufmaßen:
 *  - Abrechnungsstand (PositionBillingService::summary), wie ihn die globale Aufmaßliste und ihr Filter je Auftrag einmal berechnen,
 *  - kaufmännische Abschlussprüfung (OrderClosureCheck::commercial), wie sie die Auftragsseite berechnet.
 *  - globale Abrechnungsübersicht (Phase 5.8.1, BillingOverviewService::orders) über alle Aufträge.
 * Gezählt werden vorbereitete SQL-Anweisungen (SELECT) und die Laufzeit. Keine Ausgabe von Namen oder Beträgen.
 *
 * Mit --synthetic wird statt der Betriebsdatenbank eine eigene, temporäre Testdatenbank (Praxisfall der Tests,
 * ausschließlich Testdaten) mit 50, 200 und 1000 Aufträgen aufgebaut und die Übersicht je Stufe gemessen;
 * die Datenbank wird danach gelöscht. Die Betriebsdatenbank wird dabei nicht geöffnet.
 *
 * Aufruf auf OMV:
 *   docker exec -u www-data -w /var/www/app kalkulationssoftware php bin/billing-performance-check.php
 *   docker exec -u www-data -w /var/www/app kalkulationssoftware php bin/billing-performance-check.php --synthetic
 *   … --synthetic --levels=50,200,1000,2500   (zusätzlich ein Bestand über der früheren 2.000er-Grenze)
 *   … --synthetic --closed                    (realistischer Bestand mit überwiegend abgeschlossenen Aufträgen)
 */

use App\Application\BillingService;
use App\Application\MeasurementService;
use App\Application\ModuleService;
use App\Application\OrderClosureCheck;
use App\Application\PositionBillingService;
use App\Infrastructure\Persistence\AttachmentStore;
use App\Infrastructure\Persistence\BillingRepository;
use App\Infrastructure\Persistence\MeasurementRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Infrastructure\Persistence\OrderRepository;
use App\Infrastructure\Persistence\PositionBillingRepository;
use App\Infrastructure\Persistence\QuantityDecisionRepository;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
if (in_array('--synthetic', $argv, true)) {
    require __DIR__ . '/billing-performance-synthetic.php';
    exit(0);
}
/** @var \App\Application\Config $config */
$config = require $root . '/config/app.php';
$path = $argv[1] ?? $config->databasePath;
if (!is_file($path)) {
    fwrite(STDERR, "Datenbank nicht gefunden.\n");
    exit(1);
}

/** Zählt vorbereitete bzw. direkt ausgeführte SQL-Anweisungen (Phase 5.8.1.1; auch vor PHP 8.5). */
final class CountingSqlite extends Pdo\Sqlite
{
    public static int $statements = 0;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        self::$statements++;
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        self::$statements++;
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}

$pdo = new CountingSqlite('sqlite:' . $path, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
]);
$pdo->exec('PRAGMA busy_timeout = 5000');
$pdo->createFunction('calight_fold', static fn (mixed $value): ?string => $value === null ? null : mb_strtolower((string) $value, 'UTF-8'), 1, Pdo\Sqlite::DETERMINISTIC);

// Schreibschutz zusätzlich zu OPEN_READONLY (ab PHP 8.5): nur SELECT, READ, FUNCTION und lesende PRAGMA erlaubt.
method_exists($pdo, 'setAuthorizer') && $pdo->setAuthorizer(static function (int $action, ?string $first, ?string $second, ?string $database, ?string $trigger): int {
    return in_array($action, [20, 21, 31], true) || ($action === 19 && $second === null) ? Pdo\Sqlite::OK : Pdo\Sqlite::DENY;
});
$selects = &CountingSqlite::$statements;
$counted = true;

$numbers = new NumberRangeRepository($pdo);
$measurements = new MeasurementService($pdo, new MeasurementRepository($pdo), new OrderRepository($pdo), $numbers, new App\Domain\Order\OrderBasisPositions(), new QuantityDecisionRepository($pdo));
$positions = new PositionBillingService($measurements, new PositionBillingRepository($pdo));
$billing = new BillingService($pdo, new BillingRepository($pdo), $numbers, new AttachmentStore($config->documentsPath), new ModuleService($pdo), $positions);
$closure = new OrderClosureCheck($pdo, $measurements);
$closure->useBilling($billing);
$actor = ['id' => 'performance-check', 'role' => 'admin'];

$count = static fn (string $sql): int => (int) $pdo->query($sql)->fetchColumn();
$volumes = [
    'Aufträge' => $count('SELECT COUNT(*) FROM orders'),
    'Angebotsaufträge' => $count("SELECT COUNT(*) FROM orders WHERE order_type = 'offer'"),
    'Aufmaße (abgeschlossen)' => $count("SELECT COUNT(*) FROM measurements WHERE status = 'completed'"),
    'Aufmaßzeilen' => $count('SELECT COUNT(*) FROM measurement_items'),
    'Abrechnungen' => $count('SELECT COUNT(*) FROM billings'),
    'Abrechnungszeilen' => $count('SELECT COUNT(*) FROM billing_lines'),
    'Aufmaßanteile' => $count('SELECT COUNT(*) FROM billing_measurement_shares'),
    'Rapporte' => $count('SELECT COUNT(*) FROM work_reports'),
];
echo "Datenumfang\n";
foreach ($volumes as $label => $value) {
    printf("  %-26s %8d\n", $label, $value);
}

$orders = array_map('strval', $pdo->query("SELECT DISTINCT m.order_id FROM measurements m JOIN orders o ON o.id = m.order_id WHERE m.status = 'completed' AND o.order_type = 'offer'")->fetchAll(PDO::FETCH_COLUMN));
$measure = static function (callable $run) use (&$selects): array {
    $before = $selects;
    $start = hrtime(true);
    try {
        $run();
        $error = null;
    } catch (Throwable $exception) {
        $error = $exception::class;
    }
    return [(hrtime(true) - $start) / 1e6, $selects - $before, $error];
};
$report = static function (string $label, array $rows): void {
    if ($rows === []) {
        printf("%s: keine Aufträge\n", $label);
        return;
    }
    $times = array_column($rows, 0);
    $queries = array_column($rows, 1);
    $errors = count(array_filter(array_column($rows, 2)));
    printf("%s (%d Aufträge)\n  Laufzeit gesamt %.0f ms, je Auftrag Ø %.1f ms, max %.1f ms\n  SQL-Anweisungen gesamt %d, je Auftrag Ø %.1f, max %d%s\n",
        $label, count($rows), array_sum($times), array_sum($times) / count($rows), max($times), array_sum($queries), array_sum($queries) / count($rows), max($queries),
        $errors > 0 ? "\n  Fehler: " . $errors : '');
};

$summaries = array_map(static fn (string $id): array => $measure(static fn () => $positions->summary($id, $actor)), $orders);
$closures = array_map(static fn (string $id): array => $measure(static fn () => $closure->commercial($id, $actor)), $orders);
echo $counted ? "\n" : "\n(SQL-Anweisungen werden erst ab PHP 8.5 gezählt; angezeigt wird 0.)\n";
$report('Abrechnungsstand (globale Aufmaßliste / Filter: einmal je Auftrag)', $summaries);
$report('Kaufmännische Abschlussprüfung (Auftragsseite: ein Auftrag)', $closures);
printf("\nFilter „Abrechnungsstand“ der Aufmaßliste ≈ Summe der Abrechnungsstände: %.0f ms\n", array_sum(array_column($summaries, 0)));

// Phase 5.8.1: globale Abrechnungsübersicht – alle Aufträge, Standardansicht und „Alle“ (Summen über die gefilterte Menge).
$overview = new App\Application\BillingOverviewService($pdo, $billing, new BillingRepository($pdo), $closure, new ModuleService($pdo));
foreach (['open' => 'kaufmännisch offen', 'all' => 'alle Aufträge'] as $state => $label) {
    [$time, $queries, $error] = $measure(static fn () => $overview->orders(['state' => $state], $actor));
    printf("Abrechnungsübersicht (%s): %.0f ms, %d SQL-Anweisungen%s\n", $label, $time, $queries, $error !== null ? ', Fehler: ' . $error : '');
}
// Phase 5.8.2: Dashboard – nur abrechnungsrelevante bzw. operativ abgeschlossene, kaufmännisch offene Aufträge.
[$time, $queries, $error] = $measure(static fn () => $overview->dashboard($actor));
printf("Dashboard (Abrechnung): %.0f ms, %d SQL-Anweisungen%s\n", $time, $queries, $error !== null ? ', Fehler: ' . $error : '');
