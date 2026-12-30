<?php

declare(strict_types=1);

namespace App\Application;

use App\Infrastructure\Database\LegacyMigrations;
use App\Infrastructure\Database\Migrator;
use PDO;
use RuntimeException;
use Throwable;

/**
 * „php bin/console migrate“ mit automatischer Gesamtsicherung vor Migrationen (BAK-002).
 *
 * - Gesichert wird nur, wenn eine bestehende Installation (Grundmigration angewendet) tatsächlich offene
 *   Migrationen hat. Neuinstallation (leere Datenbank) und „nichts offen“ erzeugen keine Sicherung.
 * - Schlägt die Sicherung fehl, wird nicht migriert (BackupException mit Exitcode wie backup:create).
 * - Nur ein Lauf gleichzeitig (Sperrdatei im Datenbankverzeichnis). Während Migrationen offen sind, sperrt
 *   MaintenanceGate alle Seiten und APIs; zwischen Sicherung und Migration schreibt die Anwendung deshalb nicht.
 *   Die Sicherung selbst nutzt die Schreibsperre von FullBackup.
 * - Jede Migration läuft in einer eigenen Transaktion (Migrator). Bricht eine ab, bleibt der Stand vor dieser
 *   Migration erhalten; Rückweg über die Sicherung „vor-migration“ (docs/production.md, Update).
 */
final class MigrationUpdate
{
    public const BACKUP_REASON = 'vor-migration';

    public function __construct(
        private PDO $pdo,
        private Config $config,
        private string $migrationsPath,
        private AppVersion $version,
    ) {
    }

    /**
     * @return array{applied:list<string>,pending:list<string>,backup:array<string,mixed>|null,newInstallation:bool}
     */
    public function run(): array
    {
        $lockFile = dirname($this->config->databasePath) . '/.calight-migrate.lock';
        $lock = @fopen($lockFile, 'c');
        if ($lock === false) {
            throw new RuntimeException('Sperrdatei für Migrationen konnte nicht angelegt werden (Schreibrechte im Datenbankverzeichnis prüfen).');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new MigrationBusyException('Es läuft bereits eine Migration. Bitte deren Ende abwarten.');
        }
        try {
            $migrator = new Migrator($this->pdo, $this->migrationsPath);
            $pending = $migrator->pending();
            $existing = $this->isExistingInstallation();
            $backup = null;
            if ($pending !== [] && $existing) {
                // Wirft BackupException; dann wird nicht migriert.
                $backup = (new FullBackup($this->pdo, $this->config, $this->migrationsPath, $this->version->forManifest()))
                    ->create(self::BACKUP_REASON);
            }
            $applied = $pending === [] ? [] : $migrator->migrate();
            return ['applied' => $applied, 'pending' => $pending, 'backup' => $backup, 'newInstallation' => !$existing];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Bestehende Installation: Grundmigration angewendet. Leere Datenbank oder Altstand vor 1.0.0: nein. */
    private function isExistingInstallation(): bool
    {
        try {
            $statement = $this->pdo->prepare('SELECT EXISTS(SELECT 1 FROM schema_migrations WHERE version = :version)');
            $statement->execute(['version' => LegacyMigrations::BASELINE]);
            return (bool) $statement->fetchColumn();
        } catch (Throwable) {
            return false;
        }
    }
}
