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
        $this->assertSame([LegacyMigrations::BASELINE, '0002_cleanup'], (new Migrator($pdo, self::MIGRATIONS))->pending(), 'Leere Datenbank: alles ausstehend.');
        $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'schema_migrations'")->fetchColumn(), 'pending() verändert nichts.');

        (new Migrator($pdo, self::baselineOnlyMigrations()))->migrate();
        $this->assertSame(['0002_cleanup'], (new Migrator($pdo, self::MIGRATIONS))->pending());
        $this->assertSame(null, MaintenanceGate::response($pdo, '/'), 'Ohne Migrationsverzeichnis zählt nur die Grundmigration.');
        $page = MaintenanceGate::response($pdo, '/', self::MIGRATIONS);
        $this->assertTrue($page !== null && $page->status === 503, 'Ausstehende Migration: Startsperre.');
        $api = MaintenanceGate::response($pdo, '/api/offers', self::MIGRATIONS);
        $this->assertTrue($api !== null && $api->status === 503);
        $this->assertSame(['0002_cleanup'], (new Migrator($pdo, self::MIGRATIONS))->pending(), 'Startsperre migriert nicht selbst.');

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
}
