<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Config;
use App\Http\HealthCheck;
use App\Http\MaintenanceGate;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\LegacyMigrations;
use App\Infrastructure\Database\Migrator;
use App\Tests\TestCase;

/**
 * Startsperre bei ausstehenden Migrationen (OPS-001) und Healthcheck /health (OPS-003).
 * Ausschließlich temporäre Datenbanken und Verzeichnisse.
 */
final class HealthCheckTest extends TestCase
{
    private const MIGRATIONS = __DIR__ . '/../../migrations';
    private const ROOT = __DIR__ . '/../..';

    public function testPendingMigrationsKeepTheMaintenanceGateClosedUntilMigrate(): void
    {
        $pdo = ConnectionFactory::create(':memory:');
        $this->assertSame([LegacyMigrations::BASELINE, '0002_cleanup', '0003_time_entries_dst', '0004_offer_handover_date'], (new Migrator($pdo, self::MIGRATIONS))->pending(), 'Leere Datenbank: alles ausstehend.');
        $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'schema_migrations'")->fetchColumn(), 'pending() verändert nichts.');

        (new Migrator($pdo, self::baselineOnlyMigrations()))->migrate();
        $this->assertSame(['0002_cleanup', '0003_time_entries_dst', '0004_offer_handover_date'], (new Migrator($pdo, self::MIGRATIONS))->pending());
        $this->assertSame(null, MaintenanceGate::response($pdo, '/'), 'Ohne Migrationsverzeichnis zählt nur die Grundmigration.');
        $page = MaintenanceGate::response($pdo, '/', self::MIGRATIONS);
        $this->assertTrue($page !== null && $page->status === 503, 'Ausstehende Migration: Startsperre.');
        $api = MaintenanceGate::response($pdo, '/api/offers', self::MIGRATIONS);
        $this->assertTrue($api !== null && $api->status === 503);
        $this->assertSame(['0002_cleanup', '0003_time_entries_dst', '0004_offer_handover_date'], (new Migrator($pdo, self::MIGRATIONS))->pending(), 'Startsperre migriert nicht selbst.');

        (new Migrator($pdo, self::MIGRATIONS))->migrate();
        $this->assertSame([], (new Migrator($pdo, self::MIGRATIONS))->pending());
        $this->assertSame(null, MaintenanceGate::response($pdo, '/', self::MIGRATIONS));
    }

    public function testHealthReportsDatabaseMigrationsAndStorageWithoutDetails(): void
    {
        $base = sys_get_temp_dir() . '/calight-health-' . bin2hex(random_bytes(6));
        foreach (['database', 'offers', 'documents', 'backups'] as $directory) {
            mkdir($base . '/' . $directory, 0700, true);
        }
        $config = new Config(
            databasePath: $base . '/database/app.sqlite',
            offersPath: $base . '/offers',
            documentsPath: $base . '/documents',
            sessionName: 'test',
            secureCookies: false,
            timezone: 'Europe/Berlin',
            backupsPath: $base . '/backups',
            secretKey: 'geheim-darf-nicht-erscheinen',
        );
        try {
            $pdo = ConnectionFactory::create($config->databasePath);
            $empty = HealthCheck::response($pdo, $config, self::ROOT);
            $this->assertSame(503, $empty->status, 'Leere Installation ist nicht betriebsbereit.');
            $this->assertSame(['database' => true, 'migrations' => false, 'storage' => true], HealthCheck::checks($pdo, $config, self::ROOT));

            (new Migrator($pdo, self::MIGRATIONS))->migrate();
            $healthy = HealthCheck::response($pdo, $config, self::ROOT);
            $this->assertSame(200, $healthy->status);
            $this->assertSame(['status' => 'ok', 'checks' => ['database' => true, 'migrations' => true, 'storage' => true]], json_decode($healthy->body, true));
            $this->assertTrue(!str_contains($healthy->body, $base) && !str_contains($healthy->body, 'geheim'), 'Keine Pfade oder Schlüssel in der Antwort.');

            rmdir($base . '/offers');
            $broken = HealthCheck::response($pdo, $config, self::ROOT);
            $this->assertSame(503, $broken->status, 'Fehlendes Datenverzeichnis.');
            $this->assertSame(false, HealthCheck::checks($pdo, $config, self::ROOT)['storage']);
        } finally {
            unset($pdo);
            foreach (glob($base . '/database/*') ?: [] as $file) {
                unlink($file);
            }
            foreach (['database', 'offers', 'documents', 'backups'] as $directory) {
                if (is_dir($base . '/' . $directory)) {
                    rmdir($base . '/' . $directory);
                }
            }
            rmdir($base);
        }
    }

    public function testConcurrentFirstConnectionsToANewDatabaseDoNotFail(): void
    {
        $base = sys_get_temp_dir() . '/calight-race-' . bin2hex(random_bytes(6));
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        $code = 'require $argv[1]; try { App\\Infrastructure\\Database\\ConnectionFactory::create($argv[2])->query("SELECT 1"); echo "ok"; } '
            . 'catch (Throwable $e) { echo "fehler: ", $e->getMessage(); }';
        $outputs = [];
        try {
            for ($round = 0; $round < 20; $round++) {
                mkdir($base . '/' . $round, 0700, true);
                $processes = [];
                for ($i = 0; $i < 8; $i++) {
                    $pipes = [];
                    $processes[] = [proc_open([PHP_BINARY, '-r', $code, $autoload, $base . '/' . $round . '/app.sqlite'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes), $pipes];
                }
                foreach ($processes as [$process, $pipes]) {
                    $outputs[] = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
                    fclose($pipes[1]);
                    fclose($pipes[2]);
                    proc_close($process);
                }
            }
            $this->assertSame([], array_values(array_filter($outputs, static fn (string $output): bool => $output !== 'ok')),
                'Gleichzeitige erste Verbindungen (Healthcheck und Anfrage) auf eine neue Datenbank.');
        } finally {
            foreach (glob($base . '/*/*') ?: [] as $file) {
                unlink($file);
            }
            foreach (glob($base . '/*') ?: [] as $directory) {
                rmdir($directory);
            }
            if (is_dir($base)) {
                rmdir($base);
            }
        }
    }
}
