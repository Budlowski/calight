<?php

declare(strict_types=1);

namespace App\Application;

use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\LegacyMigrations;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Database\SchemaSnapshot;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Einmalige Übernahme einer Entwicklungsdatenbank (Migrationen 0001_foundation … 0085) auf die
 * Grundmigration `0001_initial` (docs/migrations.md).
 *
 * Geändert wird ausschließlich die Tabelle schema_migrations, und nur wenn
 * - der Migrationsstand genau die 85 Entwicklungsmigrationen umfasst,
 * - das tatsächliche Schema exakt dem der Grundmigration entspricht (Tabellen, Spalten, Fremdschlüssel,
 *   Indizes, Sichten, Trigger samt Reihenfolge),
 * - Integritäts- und Fremdschlüsselprüfung fehlerfrei sind und die nötigen Startdaten vorhanden sind.
 * Geschäftsdaten bleiben unberührt; das wird über den Inhaltsfingerabdruck vor und nach der Übernahme
 * innerhalb derselben Transaktion nachgewiesen.
 */
final readonly class BaselineAdoption
{
    /** Werte, die sich je Installation unterscheiden (Zeitpunkt, zufällige ID); beim Vergleich ausgeblendet. */
    public const VOLATILE_COLUMNS = [
        'number_ranges' => ['created_at', 'updated_at'],
        'document_settings' => ['updated_at'],
        'operational_settings' => ['updated_at'],
        'contact_books' => ['id', 'created_at', 'updated_at'],
        'contact_book_permissions' => ['book_id'],
        'contact_migration_runs' => ['id', 'started_at', 'finished_at'],
    ];

    public function __construct(private PDO $pdo, private string $migrationsPath)
    {
    }

    /**
     * Prüft, ohne etwas zu ändern.
     *
     * @return array{state:string,errors:list<string>,infos:list<string>}
     */
    public function check(): array
    {
        $errors = [];
        $infos = [];
        $hasTable = (bool) $this->pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'schema_migrations'")->fetchColumn();
        if (!$hasTable) {
            return ['state' => 'empty', 'errors' => ['Die Datenbank enthält keinen Migrationsstand (keine Calight-Datenbank oder leer). Neue Installationen verwenden „migrate“.'], 'infos' => []];
        }
        $applied = array_map('strval', $this->pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN));
        if (in_array(LegacyMigrations::BASELINE, $applied, true)) {
            return ['state' => 'baseline', 'errors' => [], 'infos' => ['Die Datenbank verwendet bereits die Grundmigration ' . LegacyMigrations::BASELINE . '; nichts zu tun.']];
        }
        if (!LegacyMigrations::isComplete($applied)) {
            $missing = array_values(array_diff(LegacyMigrations::VERSIONS, $applied));
            $unknown = array_values(array_diff($applied, LegacyMigrations::VERSIONS));
            if ($missing !== []) {
                $errors[] = sprintf('Unvollständiger Entwicklungsstand: %d Migrationen fehlen (zuerst %s). Die Datenbank zuerst mit Git-Stand %s vollständig migrieren.',
                    count($missing), $missing[0], LegacyMigrations::SOURCE_COMMIT);
            }
            if ($unknown !== []) {
                $errors[] = 'Unbekannte Migrationen im Migrationsstand: ' . implode(', ', array_slice($unknown, 0, 5)) . '. Eine Übernahme ist nicht möglich.';
            }
            return ['state' => 'incompatible', 'errors' => $errors, 'infos' => []];
        }
        $infos[] = 'Migrationsstand: vollständiger Entwicklungsstand (' . count(LegacyMigrations::VERSIONS) . ' Migrationen, zuletzt ' . LegacyMigrations::VERSIONS[count(LegacyMigrations::VERSIONS) - 1] . ').';

        $integrity = (string) $this->pdo->query('PRAGMA integrity_check')->fetchColumn();
        if ($integrity !== 'ok') {
            $errors[] = 'Integritätsprüfung fehlgeschlagen: ' . $integrity;
        }
        $violations = $this->pdo->query('PRAGMA foreign_key_check')->fetchAll();
        if ($violations !== []) {
            $errors[] = count($violations) . ' Fremdschlüsselverletzungen.';
        }

        $reference = self::reference($this->baselineFile());
        $differences = SchemaSnapshot::differences(SchemaSnapshot::of($this->pdo), SchemaSnapshot::of($reference));
        if ($differences !== []) {
            $errors[] = sprintf('Das Schema weicht in %d Punkten von der Grundmigration ab: %s', count($differences), implode('; ', array_slice($differences, 0, 10)));
        } else {
            $infos[] = 'Schema identisch mit der Grundmigration (Tabellen, Spalten, Fremdschlüssel, Indizes, Sichten, Trigger).';
        }

        // Startdaten, auf die sich die Anwendung verlässt (Inhalte darf der Betrieb geändert haben).
        $codes = static fn (PDO $pdo): array => $pdo->query('SELECT code FROM number_ranges')->fetchAll(PDO::FETCH_COLUMN);
        $missingRanges = array_values(array_diff($codes($reference), $codes($this->pdo)));
        if ($missingRanges !== []) {
            $errors[] = 'Nummernkreise fehlen: ' . implode(', ', $missingRanges);
        }
        if ((int) $this->pdo->query("SELECT COUNT(*) FROM contact_books WHERE is_default = 1")->fetchColumn() !== 1) {
            $errors[] = 'Das Standardkontaktbuch fehlt oder ist mehrfach vorhanden.';
        }
        if ((int) $this->pdo->query('SELECT COUNT(*) FROM document_settings WHERE id = 1')->fetchColumn() !== 1) {
            $errors[] = 'Die Dokumenteinstellungen fehlen.';
        }
        if (!(bool) $this->pdo->query("SELECT EXISTS(SELECT 1 FROM contact_migration_runs WHERE stage = 'switch' AND status = 'succeeded')")->fetchColumn()) {
            $errors[] = 'Die Umstellung auf das Kontaktmodell (Migration 0057) ist nicht vermerkt.';
        }
        return ['state' => $errors === [] ? 'legacy' : 'incompatible', 'errors' => $errors, 'infos' => $infos];
    }

    /**
     * Führt die Übernahme in einer Transaktion aus. Vorher sollte eine Gesamtsicherung bestehen (Konsole).
     *
     * @return array{removed:int,contentSha256:string}
     */
    public function adopt(): array
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $report = $this->check();
            if ($report['state'] !== 'legacy' || $report['errors'] !== []) {
                throw new RuntimeException('Übernahme abgelehnt: ' . implode(' ', $report['errors'] ?: $report['infos']));
            }
            $schemaBefore = SchemaSnapshot::of($this->pdo);
            $contentBefore = BackupFiles::contentHash($this->pdo, ['schema_migrations']);
            $removed = $this->pdo->exec('DELETE FROM schema_migrations');
            $this->pdo->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (:version, :applied_at)')
                ->execute(['version' => LegacyMigrations::BASELINE, 'applied_at' => gmdate(DATE_ATOM)]);
            if (BackupFiles::contentHash($this->pdo, ['schema_migrations']) !== $contentBefore || SchemaSnapshot::of($this->pdo) !== $schemaBefore) {
                throw new RuntimeException('Übernahme abgebrochen: Daten oder Schema hätten sich verändert.');
            }
            $this->pdo->exec('COMMIT');
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK');
            }
            throw $exception;
        }
        return ['removed' => (int) $removed, 'contentSha256' => $contentBefore];
    }

    /**
     * Nachweis der Konsolidierung: leere Datenbank mit den Entwicklungsmigrationen (A) gegen leere Datenbank
     * mit der Grundmigration (B). Vergleicht das Schema und alle Startdaten (ohne installationsabhängige Werte).
     *
     * @return array{schema:list<string>,data:list<string>,objects:int}
     */
    public static function compare(string $legacyDirectory, string $baselineFile): array
    {
        $legacy = ConnectionFactory::create(':memory:');
        (new Migrator($legacy, $legacyDirectory))->migrate();
        $applied = $legacy->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
        if (!LegacyMigrations::isComplete(array_map('strval', $applied))) {
            throw new RuntimeException('Das Verzeichnis enthält nicht genau die Entwicklungsmigrationen 0001–0085.');
        }
        $baseline = self::reference($baselineFile);
        $a = SchemaSnapshot::of($legacy);
        $schema = SchemaSnapshot::differences($a, SchemaSnapshot::of($baseline));
        $data = [];
        $tables = $legacy->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name <> 'schema_migrations' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $rows = static function (PDO $pdo) use ($table): array {
                $volatile = self::VOLATILE_COLUMNS[$table] ?? [];
                $result = [];
                foreach ($pdo->query('SELECT * FROM "' . str_replace('"', '""', (string) $table) . '"')->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    foreach ($volatile as $column) {
                        $row[$column] = $row[$column] === null ? null : '<installationsabhängig>';
                    }
                    $result[] = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                }
                sort($result);
                return $result;
            };
            if ($rows($legacy) !== $rows($baseline)) {
                $data[] = 'Startdaten weichen ab: ' . $table;
            }
        }
        return ['schema' => $schema, 'data' => $data, 'objects' => count(array_filter(array_keys($a), static fn (string $key): bool => !str_starts_with($key, 'pragma ')))];
    }

    private function baselineFile(): string
    {
        $file = rtrim($this->migrationsPath, '/') . '/' . LegacyMigrations::BASELINE . '.sql';
        if (!is_file($file)) {
            throw new RuntimeException('Grundmigration nicht gefunden: ' . $file);
        }
        return $file;
    }

    /** Leere Datenbank im Speicher, nur mit der Grundmigration (spätere Migrationen bleiben außen vor). */
    private static function reference(string $baselineFile): PDO
    {
        $directory = sys_get_temp_dir() . '/calight-baseline-' . bin2hex(random_bytes(6));
        if (!@mkdir($directory, 0700) || !@copy($baselineFile, $directory . '/' . basename($baselineFile))) {
            throw new RuntimeException('Vergleichsdatenbank konnte nicht vorbereitet werden.');
        }
        try {
            $pdo = ConnectionFactory::create(':memory:');
            (new Migrator($pdo, $directory))->migrate();
            return $pdo;
        } finally {
            @unlink($directory . '/' . basename($baselineFile));
            @rmdir($directory);
        }
    }
}
