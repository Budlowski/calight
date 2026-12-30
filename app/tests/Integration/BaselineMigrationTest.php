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
 * Grundmigration 0001_initial, Folgemigration 0002_cleanup und einmalige Übernahme von Entwicklungsdatenbanken
 * (docs/migrations.md). Ausschließlich temporäre Datenbanken.
 */
final class BaselineMigrationTest extends TestCase
{
    private const MIGRATIONS = __DIR__ . '/../../migrations';
    private const CLEANUP = '0002_cleanup';
    private const DST = '0003_time_entries_dst';
    private const HANDOVER = '0004_offer_handover_date';
    /** Durch 0002_cleanup entfernte Strukturen. */
    private const REMOVED_TABLES = ['customer_addresses', 'customer_contacts'];
    private const REMOVED_INDEXES = ['idx_contact_remote_book', 'idx_customer_addresses_customer', 'idx_customer_contacts_customer',
        'idx_purchase_order_documents_order', 'idx_service_components_template'];
    private const REMOVED_COLUMNS = ['objects' => ['contact_id'], 'daily_reports' => ['labor_assigned_at', 'labor_assigned_by_user_id'], 'offers' => ['latest_revision']];

    public function testFreshInstallationUsesBaselineAndCleanupWithAllStartData(): void
    {
        $pdo = ConnectionFactory::create(':memory:');
        $this->assertSame([LegacyMigrations::BASELINE, self::CLEANUP, self::DST, self::HANDOVER], (new Migrator($pdo, self::MIGRATIONS))->migrate());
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

        // 0002_cleanup: Altstrukturen entfernt, historische Nachweise erhalten, Standardpräfix für Objekte.
        $this->assertCleanedUp($pdo);
        $this->assertSame('OB', (string) $pdo->query("SELECT prefix FROM number_ranges WHERE code = 'object'")->fetchColumn());
        $this->assertSame(['switch'], $pdo->query("SELECT stage FROM contact_migration_runs")->fetchAll(PDO::FETCH_COLUMN), 'Umschaltvermerk der Grundmigration bleibt.');
    }

    public function testCompleteDevelopmentDatabaseIsAdoptedWithoutChangingData(): void
    {
        $pdo = $this->legacyDatabase(withData: true);
        $this->assertThrows(\RuntimeException::class, fn () => (new Migrator($pdo, self::MIGRATIONS))->migrate());
        $this->assertTrue(MaintenanceGate::response($pdo, '/') !== null, 'Entwicklungsstand vor der Übernahme: Startsperre.');

        $adoption = new BaselineAdoption($pdo, self::MIGRATIONS);
        $report = $adoption->check();
        $this->assertSame('legacy', $report['state']);
        $this->assertSame([], $report['errors']);
        $content = BackupFiles::contentHash($pdo, ['schema_migrations']);
        $schema = SchemaSnapshot::of($pdo);
        $counts = BackupFiles::rowCounts($pdo);

        $result = $adoption->adopt();
        $this->assertSame(null, MaintenanceGate::response($pdo, '/'), 'Nach der Übernahme: keine Startsperre.');
        $this->assertSame(count(LegacyMigrations::VERSIONS), $result['removed']);
        $this->assertSame($content, $result['contentSha256']);
        $this->assertSame($content, BackupFiles::contentHash($pdo, ['schema_migrations']), 'Geschäftsdaten unverändert.');
        $this->assertSame($schema, SchemaSnapshot::of($pdo), 'Schema unverändert.');
        $this->assertSame(array_merge($counts, ['schema_migrations' => 1]), BackupFiles::rowCounts($pdo));
        $this->assertSame([LegacyMigrations::BASELINE], $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN));

        // Danach regulär weiter: 0002_cleanup ohne Verlust von Geschäfts- oder Kontaktdaten.
        $rows = self::tableRows($pdo);
        $this->assertSame([self::CLEANUP, self::DST, self::HANDOVER], (new Migrator($pdo, self::MIGRATIONS))->migrate());
        $after = self::tableRows($pdo);
        $this->assertSame(self::projectedRows($rows, $after, $pdo), self::projectedRows($after, $after, $pdo), 'Daten nach 0002 unverändert.');
        $this->assertSame([], (new Migrator($pdo, self::MIGRATIONS))->migrate());

        // Einmalig: ein zweiter Lauf erkennt den übernommenen Stand und ändert nichts.
        $this->assertSame('baseline', $adoption->check()['state']);
        $this->assertThrows(\RuntimeException::class, fn () => $adoption->adopt());
        $this->assertSame([LegacyMigrations::BASELINE, self::CLEANUP, self::DST, self::HANDOVER], $pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN));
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
            foreach (glob(self::MIGRATIONS . '/*.sql') ?: [] as $file) {
                copy($file, $directory . '/' . basename($file));
            }
            file_put_contents($directory . '/0099_future_test.sql', "ALTER TABLE users ADD COLUMN future_test TEXT;\n");

            $fresh = ConnectionFactory::create(':memory:');
            $this->assertSame([LegacyMigrations::BASELINE, self::CLEANUP, self::DST, self::HANDOVER, '0099_future_test'], (new Migrator($fresh, $directory))->migrate());

            $adopted = $this->legacyDatabase(withData: true);
            (new BaselineAdoption($adopted, $directory))->adopt();
            $this->assertSame([self::CLEANUP, self::DST, self::HANDOVER, '0099_future_test'], (new Migrator($adopted, $directory))->migrate());
            $this->assertSame(SchemaSnapshot::of($fresh), SchemaSnapshot::of($adopted), 'Übernommene und neue Installation sind gleich aufgebaut.');
        } finally {
            foreach (glob($directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    public function testCleanupMigrationKeepsDataRelationsAndProtections(): void
    {
        $pdo = $this->baselineDatabase(withData: true);
        $rows = self::tableRows($pdo);
        $before = $this->schemaParts($pdo);
        $runs = $pdo->query('SELECT * FROM contact_migration_runs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);

        // Nur die Bereinigung und ihre Vorgänger prüfen; spätere Migrationen (z. B. 0004) ergänzen eigene Objekte.
        $upTo = sys_get_temp_dir() . '/calight-cleanup-upto-' . bin2hex(random_bytes(6));
        mkdir($upTo, 0700);
        foreach (['0001_initial', self::CLEANUP, self::DST] as $version) copy(self::MIGRATIONS . '/' . $version . '.sql', $upTo . '/' . $version . '.sql');
        try {
            $this->assertSame([self::CLEANUP, self::DST], (new Migrator($pdo, $upTo))->migrate());
        } finally {
            foreach (glob($upTo . '/*') ?: [] as $file) unlink($file);
            rmdir($upTo);
        }
        $this->assertSame('ok', (string) $pdo->query('PRAGMA integrity_check')->fetchColumn());
        $this->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
        $this->assertSame('1', (string) $pdo->query('PRAGMA foreign_keys')->fetchColumn(), 'Fremdschlüsselprüfung wieder aktiv.');
        $this->assertCleanedUp($pdo);

        // Alle übrigen Tabellen, Zeilen und Spalten unverändert (Geschäfts-, Kontakt- und Nachweisdaten).
        $after = self::tableRows($pdo);
        $this->assertSame(self::REMOVED_TABLES, array_values(array_diff(array_keys($rows), array_keys($after))));
        $this->assertSame(self::projectedRows($rows, $after, $pdo), self::projectedRows($after, $after, $pdo));
        $this->assertSame($runs, $pdo->query('SELECT * FROM contact_migration_runs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'Nachweis der Kontaktübernahme erhalten.');
        $this->assertSame('PR', (string) $pdo->query("SELECT prefix FROM number_ranges WHERE code = 'object'")->fetchColumn(), 'Verwendeter Nummernkreis bleibt.');

        // Trigger, Indizes und Fremdschlüssel: nur die beabsichtigten Änderungen.
        $now = $this->schemaParts($pdo);
        $expectedTriggers = array_filter($before['triggers'], static fn (string $sql, string $name): bool => !str_starts_with($name, 'customer_'), ARRAY_FILTER_USE_BOTH);
        unset($expectedTriggers['objects_model_insert'], $expectedTriggers['objects_model_update']);
        $actualTriggers = $now['triggers'];
        unset($actualTriggers['objects_model_insert'], $actualTriggers['objects_model_update']);
        $this->assertSame($expectedTriggers, $actualTriggers, 'Alle übrigen Trigger unverändert, auch die neu angelegten Sperren der Tagesberichte.');
        $this->assertSame(['objects_model_insert', 'objects_model_update'], array_values(array_intersect(array_keys($now['triggers']), ['objects_model_insert', 'objects_model_update'])));
        $this->assertSame(array_values(array_diff(array_keys($before['indexes']), self::REMOVED_INDEXES)), array_keys($now['indexes']));
        foreach ($now['indexes'] as $name => $sql) {
            $this->assertSame($before['indexes'][$name], $sql, 'Index ' . $name);
        }
        $expectedKeys = array_values(array_filter($before['foreignKeys'], static fn (string $key): bool => !str_starts_with($key, 'customer_')
            && $key !== 'objects.contact_id>customer_contacts.id SET NULL' && $key !== 'daily_reports.labor_assigned_by_user_id>users.id RESTRICT'));
        $this->assertSame($expectedKeys, $now['foreignKeys']);

        // Schutzmechanismen greifen weiter.
        $this->assertThrows(\PDOException::class, fn () => $pdo->exec("INSERT INTO objects (id, name, customer_name, status, created_at, updated_at) VALUES ('o-test', 'Direkt', 'Kunde', 'active', 'x', 'x')"));
        $this->assertThrows(\PDOException::class, fn () => $pdo->exec("UPDATE objects SET status = 'completed'"));
        $this->assertThrows(\PDOException::class, fn () => $pdo->exec("INSERT INTO daily_reports (id, report_date, activities, created_by_user_id, created_at, updated_at) VALUES ('dr-test', '2026-01-01', 'x', 'fehlt', 'x', 'x')"));
        $locked = (string) $pdo->query("SELECT id FROM daily_reports WHERE submitted_once = 1 OR status <> 'draft' LIMIT 1")->fetchColumn();
        if ($locked !== '') {
            $this->assertThrows(\PDOException::class, fn () => $pdo->exec('DELETE FROM daily_reports WHERE id = ' . $pdo->quote($locked)));
        }
        $this->assertThrows(\PDOException::class, fn () => $pdo->exec("INSERT INTO offers (id, storage_key, status, draft_relative_path, draft_etag, created_at, updated_at, object_id) VALUES ('of-test', 'of-test', 'draft', 'd.json', 'e', 'x', 'x', 'fehlt')"));
    }

    public function testCleanupMigrationAbortsCompletelyOnUnexpectedData(): void
    {
        $cases = [
            'Ansprechpartner der Alttabelle' => ['calight_0002_customer_contacts_not_empty', static function (PDO $pdo): void {
                $pdo->exec("INSERT INTO system_purge_guard (run_id) VALUES ('test')");
                $pdo->exec("INSERT INTO customer_contacts (id, customer_id, last_name, created_at, updated_at) SELECT 'cc-1', id, 'Alt', 'x', 'x' FROM customers LIMIT 1");
                $pdo->exec('DELETE FROM system_purge_guard');
            }],
            'Anschrift der Alttabelle' => ['calight_0002_customer_addresses_not_empty', static function (PDO $pdo): void {
                $pdo->exec("INSERT INTO system_purge_guard (run_id) VALUES ('test')");
                $pdo->exec("INSERT INTO customer_addresses (id, customer_id, address_type, city, created_at, updated_at) SELECT 'ca-1', id, 'site', 'Altort', 'x', 'x' FROM customers LIMIT 1");
                $pdo->exec('DELETE FROM system_purge_guard');
            }],
            'Arbeitszuordnung im Tagesbericht' => ['calight_0002_daily_reports_labor_assigned_in_use', static function (PDO $pdo): void {
                $pdo->exec("UPDATE daily_reports SET labor_assigned_at = '2026-01-01T00:00:00Z', labor_assigned_by_user_id = created_by_user_id WHERE rowid = (SELECT MIN(rowid) FROM daily_reports)");
            }],
            'Revisionszähler im Angebot' => ['calight_0002_offers_latest_revision_in_use', static function (PDO $pdo): void {
                $pdo->exec("INSERT INTO offers (id, storage_key, status, draft_relative_path, draft_etag, latest_revision, created_at, updated_at) VALUES ('of-1', 'of-1', 'draft', 'd.json', 'e', 2, 'x', 'x')");
            }],
        ];
        foreach ($cases as $label => [$constraint, $prepare]) {
            $pdo = $this->baselineDatabase(withData: true);
            $prepare($pdo);
            $rows = self::tableRows($pdo);
            $schema = SchemaSnapshot::of($pdo);
            $message = '';
            try {
                (new Migrator($pdo, self::MIGRATIONS))->migrate();
            } catch (\PDOException $exception) {
                $message = $exception->getMessage();
            }
            $this->assertTrue(str_contains($message, $constraint), $label . ': kontrollierter Abbruch (' . $message . ')');
            $this->assertSame([LegacyMigrations::BASELINE], $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN), $label . ': nicht eingetragen');
            $this->assertSame($schema, SchemaSnapshot::of($pdo), $label . ': keine Teiländerung am Schema');
            $this->assertSame($rows, self::tableRows($pdo), $label . ': keine Teiländerung an den Daten');
            $this->assertSame('1', (string) $pdo->query('PRAGMA foreign_keys')->fetchColumn(), $label . ': Fremdschlüsselprüfung wieder aktiv');
            $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_temp_master")->fetchColumn(), $label . ': keine Hilfstabelle zurückgeblieben');
        }
    }

    public function testObjectNumberRangeDefaultChangesOnlyForUntouchedInstallations(): void
    {
        $cases = [
            'unberührt' => [static function (PDO $pdo): void {}, 'OB'],
            'mit Objekt' => [static function (PDO $pdo): void {
                $pdo->exec("INSERT INTO objects (id, name, status, created_at, updated_at) VALUES ('o-1', 'Bestand', 'active', 'x', 'x')");
            }, 'PR'],
            'Zähler verwendet' => [static fn (PDO $pdo) => $pdo->exec("UPDATE number_ranges SET next_counter = 5 WHERE code = 'object'"), 'PR'],
            'konfiguriert' => [static fn (PDO $pdo) => $pdo->exec("UPDATE number_ranges SET minimum_length = 4, updated_at = '2030-01-01T00:00:00Z' WHERE code = 'object'"), 'PR'],
            'eigenes Präfix' => [static fn (PDO $pdo) => $pdo->exec("UPDATE number_ranges SET prefix = 'XY' WHERE code = 'object'"), 'XY'],
        ];
        foreach ($cases as $label => [$prepare, $expected]) {
            $pdo = $this->baselineDatabase(withData: false);
            $prepare($pdo);
            $other = $pdo->query("SELECT * FROM number_ranges WHERE code <> 'object' ORDER BY code")->fetchAll(PDO::FETCH_ASSOC);
            $object = $pdo->query("SELECT * FROM number_ranges WHERE code = 'object'")->fetch(PDO::FETCH_ASSOC);
            (new Migrator($pdo, self::MIGRATIONS))->migrate();
            $this->assertSame(array_merge($object, ['prefix' => $expected]), $pdo->query("SELECT * FROM number_ranges WHERE code = 'object'")->fetch(PDO::FETCH_ASSOC), $label);
            $this->assertSame($other, $pdo->query("SELECT * FROM number_ranges WHERE code <> 'object' ORDER BY code")->fetchAll(PDO::FETCH_ASSOC), $label . ': übrige Nummernkreise unverändert');
        }
    }

    private function assertCleanedUp(PDO $pdo): void
    {
        $names = static fn (string $type): array => $pdo->query("SELECT name FROM sqlite_master WHERE type = '{$type}'")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([], array_values(array_intersect(self::REMOVED_TABLES, $names('table'))), 'Alttabellen entfernt.');
        $this->assertSame([], array_values(array_intersect(self::REMOVED_INDEXES, $names('index'))), 'Redundante Indizes entfernt.');
        $this->assertSame([], array_values(array_filter($names('trigger'), static fn (string $name): bool => str_starts_with($name, 'customer_contacts') || str_starts_with($name, 'customer_addresses'))));
        $this->assertSame([], $pdo->query("SELECT name FROM sqlite_master WHERE sql LIKE '%customer_contacts%' AND name <> 'contact_migration_map'")->fetchAll(PDO::FETCH_COLUMN), 'Keine Verweise auf customer_contacts.');
        foreach (self::REMOVED_COLUMNS as $table => $columns) {
            $present = array_column($pdo->query("PRAGMA table_info({$table})")->fetchAll(), 'name');
            $this->assertSame([], array_values(array_intersect($columns, $present)), $table);
        }
        // Bewusst erhalten.
        foreach (['contact_migration_runs', 'contact_migration_map', 'object_legacy_customers'] as $table) {
            $this->assertTrue(in_array($table, $names('table'), true), $table . ' erhalten.');
        }
        $this->assertTrue(in_array('source_status_history_id', array_column($pdo->query('PRAGMA table_info(order_billing_history)')->fetchAll(), 'name'), true));
        foreach (['customer_type', 'company_name', 'copied_from_id'] as $column) {
            $this->assertTrue(in_array($column, array_column($pdo->query('PRAGMA table_info(customers)')->fetchAll(), 'name'), true), 'customers.' . $column . ' erhalten.');
        }
    }

    /** @return array{triggers:array<string,string>,indexes:array<string,string>,foreignKeys:list<string>} */
    private function schemaParts(PDO $pdo): array
    {
        $map = static fn (string $type): array => array_column($pdo->query("SELECT name, sql FROM sqlite_master WHERE type = '{$type}' AND sql IS NOT NULL ORDER BY name")->fetchAll(PDO::FETCH_ASSOC), 'sql', 'name');
        $keys = [];
        foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            foreach ($pdo->query('PRAGMA foreign_key_list("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC) as $key) {
                $keys[] = $table . '.' . $key['from'] . '>' . $key['table'] . '.' . $key['to'] . ' ' . $key['on_delete'];
            }
        }
        sort($keys);
        return ['triggers' => $map('trigger'), 'indexes' => $map('index'), 'foreignKeys' => $keys];
    }

    /** Entwicklungsdatenbank nachstellen: Schema der Grundmigration (= Stand 0085) mit Migrationsstand 0001–0085. */
    private function legacyDatabase(bool $withData): PDO
    {
        $pdo = $this->baselineDatabase($withData);
        $pdo->exec('DELETE FROM schema_migrations');
        $insert = $pdo->prepare("INSERT INTO schema_migrations (version, applied_at) VALUES (:version, '2026-12-01T00:00:00+00:00')");
        foreach (LegacyMigrations::VERSIONS as $version) {
            $insert->execute(['version' => $version]);
        }
        return $pdo;
    }

    /** Datenbank auf dem Stand der Grundmigration (vor 0002_cleanup), optional mit den Testdaten der Datenbereinigung. */
    private function baselineDatabase(bool $withData): PDO
    {
        $pdo = ConnectionFactory::create(':memory:');
        (new Migrator($pdo, self::baselineOnlyMigrations()))->migrate();
        if ($withData) {
            self::useReleasedOrderVisibility($pdo);
            $pdo->exec((string) file_get_contents(__DIR__ . '/fixtures/system-purge.sql'));
        }
        return $pdo;
    }
}
