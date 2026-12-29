<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\BackupFiles;
use App\Application\BaselineAdoption;
use App\Http\MaintenanceGate;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\LegacyMigrations;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Database\SchemaSnapshot;
use App\Tests\TestCase;
use PDO;

/**
 * Grundmigration 0001_initial und einmalige Übernahme von Entwicklungsdatenbanken (docs/migrations.md).
 * Ausschließlich temporäre Datenbanken.
 */
final class BaselineMigrationTest extends TestCase
{
    private const MIGRATIONS = __DIR__ . '/../../migrations';

    public function testFreshInstallationUsesOnlyTheBaselineWithAllStartData(): void
    {
        $pdo = ConnectionFactory::create(':memory:');
        $this->assertSame([LegacyMigrations::BASELINE], (new Migrator($pdo, self::MIGRATIONS))->migrate());
        $this->assertSame([], (new Migrator($pdo, self::MIGRATIONS))->migrate());
        $this->assertSame('ok', (string) $pdo->query('PRAGMA integrity_check')->fetchColumn());
        $this->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());

        // Startdaten: Nummernkreise, Nachtexte, Einstellungen, Standardkontaktbuch, Umschaltvermerk.
        $this->assertSame(16, (int) $pdo->query('SELECT COUNT(*) FROM number_ranges')->fetchColumn());
        $this->assertSame(['10003', '70001'], array_map('strval', $pdo->query("SELECT next_counter FROM number_ranges WHERE code IN ('customer', 'supplier') ORDER BY code")->fetchAll(PDO::FETCH_COLUMN)));
        $this->assertSame(5, (int) $pdo->query('SELECT COUNT(*) FROM trailing_texts')->fetchColumn());
        $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM document_settings WHERE id = 1')->fetchColumn());
        $this->assertSame('1', (string) $pdo->query("SELECT setting_value FROM operational_settings WHERE setting_key = 'time_tracking.times_optional'")->fetchColumn());
        $this->assertSame([['office', 'write']], $pdo->query('SELECT p.role, p.access FROM contact_book_permissions p JOIN contact_books b ON b.id = p.book_id WHERE b.is_default = 1')->fetchAll(PDO::FETCH_NUM));
        $this->assertSame(null, MaintenanceGate::response($pdo, '/'), 'Eingerichtete Datenbank: keine Startsperre.');
        $this->assertTrue(MaintenanceGate::response(ConnectionFactory::create(':memory:'), '/') !== null, 'Leere Datenbank: Startsperre.');
        // Keine Geschäfts- oder Beispieldaten.
        foreach (['users', 'contacts', 'customers', 'suppliers', 'objects', 'offers', 'orders', 'employees'] as $table) {
            $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn(), $table);
        }

        // Strukturelle Zusagen früherer Migrationstests bleiben Teil des Schemas.
        $this->assertSame(19, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name LIKE '%lock%'")->fetchColumn(), 'Zeitsperren (0045).');
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertTrue(!in_array('time_source_choices', $tables, true) && !in_array('time_source_choice_events', $tables, true));
        $columns = static fn (string $table): array => array_column($pdo->query("PRAGMA table_info({$table})")->fetchAll(), 'name');
        $this->assertSame([], array_values(array_filter($columns('time_entries'), static fn (string $column): bool => str_starts_with($column, 'legacy_'))));
        $this->assertSame([], array_intersect(['private_km', 'absence_start', 'travel_day', 'assignment_kind'], $columns('time_day_details')));
        $this->assertTrue(in_array('cost_center_id', $columns('daily_reports'), true) && in_array('cost_center_id', $columns('material_requests'), true));
        $this->assertSame(['idx_time_entries_cost_center', 'idx_time_entries_employee_date', 'idx_time_entries_order'], $pdo->query("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'time_entries' AND name LIKE 'idx_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame([], $pdo->query("SELECT name FROM sqlite_master WHERE sql LIKE '%before_0041%'")->fetchAll(), 'Keine Verweise auf Alttabellen.');
    }

    public function testCompleteDevelopmentDatabaseIsAdoptedWithoutChangingData(): void
    {
        $pdo = $this->legacyDatabase(withData: true);
        $this->assertThrows(\RuntimeException::class, fn () => (new Migrator($pdo, self::MIGRATIONS))->migrate());

        $adoption = new BaselineAdoption($pdo, self::MIGRATIONS);
        $report = $adoption->check();
        $this->assertSame('legacy', $report['state']);
        $this->assertSame([], $report['errors']);
        $content = BackupFiles::contentHash($pdo, ['schema_migrations']);
        $schema = SchemaSnapshot::of($pdo);
        $counts = BackupFiles::rowCounts($pdo);

        $result = $adoption->adopt();
        $this->assertSame(count(LegacyMigrations::VERSIONS), $result['removed']);
        $this->assertSame($content, $result['contentSha256']);
        $this->assertSame($content, BackupFiles::contentHash($pdo, ['schema_migrations']), 'Geschäftsdaten unverändert.');
        $this->assertSame($schema, SchemaSnapshot::of($pdo), 'Schema unverändert.');
        $this->assertSame(array_merge($counts, ['schema_migrations' => 1]), BackupFiles::rowCounts($pdo));
        $this->assertSame([LegacyMigrations::BASELINE], $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame([], (new Migrator($pdo, self::MIGRATIONS))->migrate());

        // Einmalig: ein zweiter Lauf erkennt den übernommenen Stand und ändert nichts.
        $this->assertSame('baseline', $adoption->check()['state']);
        $this->assertThrows(\RuntimeException::class, fn () => $adoption->adopt());
        $this->assertSame([LegacyMigrations::BASELINE], $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testIncompleteOrIncompatibleDevelopmentDatabasesAreRefusedUnchanged(): void
    {
        $cases = [
            'unvollständig' => [fn (PDO $pdo) => $pdo->exec("DELETE FROM schema_migrations WHERE version = '0085_objects_naming'"), 'fehlen'],
            'unbekannte Migration' => [fn (PDO $pdo) => $pdo->exec("INSERT INTO schema_migrations VALUES ('0086_fremd', 'x')"), 'Unbekannte'],
            'zusätzlicher Index' => [fn (PDO $pdo) => $pdo->exec('CREATE INDEX idx_test_drift ON users(display_name)'), 'zusätzlich: index idx_test_drift'],
            'fehlender Trigger' => [function (PDO $pdo): void {
                $name = (string) $pdo->query("SELECT name FROM sqlite_master WHERE type = 'trigger' ORDER BY name LIMIT 1")->fetchColumn();
                $pdo->exec('DROP TRIGGER "' . $name . '"');
            }, 'fehlt: trigger'],
            'zusätzliche Spalte' => [fn (PDO $pdo) => $pdo->exec('ALTER TABLE users ADD COLUMN drift TEXT'), 'abweichend: table users'],
            'fehlende Startdaten' => [fn (PDO $pdo) => $pdo->exec("DELETE FROM number_ranges WHERE code = 'invoice'"), 'Nummernkreise fehlen'],
        ];
        foreach ($cases as $label => [$change, $expected]) {
            $pdo = $this->legacyDatabase(withData: false);
            $change($pdo);
            $before = $pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
            $adoption = new BaselineAdoption($pdo, self::MIGRATIONS);
            $report = $adoption->check();
            $this->assertTrue($report['errors'] !== [], $label . ': abgelehnt');
            $this->assertTrue(str_contains(implode(' ', $report['errors']), $expected), $label . ': ' . implode(' ', $report['errors']));
            $this->assertThrows(\RuntimeException::class, fn () => $adoption->adopt());
            $this->assertSame($before, $pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN), $label . ': unverändert');
        }
        $this->assertSame('empty', (new BaselineAdoption(ConnectionFactory::create(':memory:'), self::MIGRATIONS))->check()['state']);
    }

    public function testFutureMigrationsFollowTheBaselineAfterAdoption(): void
    {
        $directory = sys_get_temp_dir() . '/calight-baseline-future-' . bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        try {
            copy(self::MIGRATIONS . '/' . LegacyMigrations::BASELINE . '.sql', $directory . '/' . LegacyMigrations::BASELINE . '.sql');
            file_put_contents($directory . '/0002_future_test.sql', "ALTER TABLE users ADD COLUMN future_test TEXT;\n");

            $fresh = ConnectionFactory::create(':memory:');
            $this->assertSame([LegacyMigrations::BASELINE, '0002_future_test'], (new Migrator($fresh, $directory))->migrate());

            $adopted = $this->legacyDatabase(withData: true);
            (new BaselineAdoption($adopted, $directory))->adopt();
            $this->assertSame(['0002_future_test'], (new Migrator($adopted, $directory))->migrate());
            $this->assertSame(SchemaSnapshot::of($fresh), SchemaSnapshot::of($adopted), 'Übernommene und neue Installation sind gleich aufgebaut.');
        } finally {
            foreach (glob($directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    /** Entwicklungsdatenbank nachstellen: Schema der Grundmigration (= Stand 0085) mit Migrationsstand 0001–0085. */
    private function legacyDatabase(bool $withData): PDO
    {
        $pdo = ConnectionFactory::create(':memory:');
        (new Migrator($pdo, self::MIGRATIONS))->migrate();
        if ($withData) {
            self::useReleasedOrderVisibility($pdo);
            $pdo->exec((string) file_get_contents(__DIR__ . '/fixtures/system-purge.sql'));
        }
        $pdo->exec('DELETE FROM schema_migrations');
        $insert = $pdo->prepare("INSERT INTO schema_migrations (version, applied_at) VALUES (:version, '2026-12-01T00:00:00+00:00')");
        foreach (LegacyMigrations::VERSIONS as $version) {
            $insert->execute(['version' => $version]);
        }
        return $pdo;
    }
}
