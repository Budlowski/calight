<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use PDO;
use RuntimeException;
use Throwable;

final readonly class Migrator
{
    public function __construct(private PDO $pdo, private string $migrationDirectory)
    {
    }

    /**
     * Noch nicht angewendete Migrationsdateien, ohne die Datenbank zu verändern.
     *
     * @return list<string>
     */
    public function pending(): array
    {
        $files = glob($this->migrationDirectory . '/*.sql') ?: [];
        sort($files, SORT_STRING);
        $exists = (bool) $this->pdo->query("SELECT EXISTS(SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'schema_migrations')")->fetchColumn();
        $applied = $exists ? $this->pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN) : [];
        return array_values(array_filter(array_map(static fn (string $file): string => basename($file, '.sql'), $files),
            static fn (string $version): bool => !in_array($version, $applied, true)));
    }

    /** @return list<string> */
    public function migrate(): array
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
            version TEXT PRIMARY KEY,
            applied_at TEXT NOT NULL
        )');

        // Entwicklungsdatenbanken vor 1.0.0 (Migrationen 0001_foundation … 0085) werden nie stillschweigend
        // weitermigriert: Sie müssen zuerst geprüft auf die Grundmigration übernommen werden.
        $applied = $this->pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
        if (LegacyMigrations::isLegacy($applied) && !in_array(LegacyMigrations::BASELINE, $applied, true)) {
            throw new RuntimeException('calight_legacy_baseline: Die Datenbank hat den Migrationsstand vor Calight 1.0.0. '
                . 'Bitte zuerst „php bin/console db:adopt-baseline“ ausführen (docs/migrations.md).');
        }

        $files = glob($this->migrationDirectory . '/*.sql') ?: [];
        sort($files, SORT_STRING);
        $applied = [];

        foreach ($files as $file) {
            $version = basename($file, '.sql');
            $statement = $this->pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = :version');
            $statement->execute(['version' => $version]);
            if ($statement->fetchColumn()) {
                continue;
            }

            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new RuntimeException('Migration konnte nicht gelesen werden: ' . $version);
            }

            // Tabellenumbau nach dem offiziellen SQLite-Verfahren: Eine Migration mit der Kennzeichnung
            // „-- calight:foreign-keys-off“ läuft ohne Fremdschlüsselprüfung (das Pragma wirkt nur
            // außerhalb einer Transaktion). Vor dem Abschluss wird foreign_key_check verbindlich geprüft;
            // jede Verletzung verwirft die gesamte Migration. Danach gilt die Prüfung wieder.
            $foreignKeysOff = preg_match('/^--\s*calight:foreign-keys-off\s*$/m', $sql) === 1;
            if ($foreignKeysOff) {
                $this->pdo->exec('PRAGMA foreign_keys = OFF');
            }
            $this->pdo->beginTransaction();
            try {
                $this->pdo->exec($sql);
                if ($foreignKeysOff) {
                    $violations = $this->pdo->query('PRAGMA foreign_key_check')->fetchAll();
                    if ($violations !== []) {
                        throw new RuntimeException('Migration ' . $version . ' verletzt ' . count($violations) . ' Fremdschlüssel und wurde nicht angewendet.');
                    }
                }
                $statement = $this->pdo->prepare(
                    "INSERT INTO schema_migrations (version, applied_at) VALUES (:version, :applied_at)"
                );
                $statement->execute(['version' => $version, 'applied_at' => gmdate(DATE_ATOM)]);
                $this->pdo->commit();
                $applied[] = $version;
            } catch (Throwable $exception) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $exception;
            } finally {
                if ($foreignKeysOff) {
                    $this->pdo->exec('PRAGMA foreign_keys = ON');
                }
            }
        }

        return $applied;
    }
}
