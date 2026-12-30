<?php

declare(strict_types=1);

namespace App\Application;

use App\Infrastructure\Security\SecretBox;
use PDO;
use Pdo\Sqlite;

/**
 * Gesamtsicherung einer Calight-Installation (BAK-001, docs/backup.md).
 *
 * Inhalt: SQLite-Datenbank (Geschäftsdaten, Einstellungen inkl. Firmenlogo, Nummernkreise, Benutzer,
 * verschlüsselte Zugangsdaten), APP_DOCUMENTS_PATH (Archiv-PDFs, Anhänge, Fotos, Belege),
 * APP_OFFERS_PATH (Angebotsentwürfe, Snapshots, Angebots-PDFs) sowie ein
 * Manifest mit Prüfsummen. Nicht enthalten: der Schlüssel APP_SECRET_KEY_FILE (wird bewusst getrennt
 * aufbewahrt) und die Container-Konfiguration (compose.yml/.env).
 *
 * Ablauf (konsistent bei laufender Anwendung):
 * 1. Dateien vorab kopieren (ohne Sperre, mit SHA-256-Bestätigung).
 * 2. Schreibsperre auf die Datenbank (BEGIN IMMEDIATE über eine eigene Verbindung): Anwendungsschreibzugriffe
 *    warten. Unter der Sperre Datenbankkopie per „VACUUM INTO“ und Abgleich der Dateien (nur Änderungen
 *    seit Schritt 1). Danach Freigabe. Datenbank und Dateien entsprechen damit demselben Zeitpunkt.
 * 3. Manifest schreiben, Rechte auf 0700/0600 beschränken, vollständige Prüfung (BackupVerifier).
 * 4. Erst dann wird das Arbeitsverzeichnis „.partial-…“ in den endgültigen Namen umbenannt. Ein
 *    abgebrochener Lauf hinterlässt nie eine Sicherung mit gültigem Namen.
 *
 * Parallele Läufe verhindert eine Dateisperre. Bestehende Sicherungen werden nie gesichert und nur bei
 * ausdrücklich konfigurierter Aufbewahrung (APP_BACKUP_KEEP bzw. --keep) gelöscht.
 */
final readonly class FullBackup
{
    public const FORMAT = 'calight-backup';
    public const FORMAT_VERSION = 1;
    public const SUBDIRECTORY = 'full';
    public const NAME_PATTERN = '/^calight-backup-\d{8}-\d{6}-[0-9a-f]{6}$/';
    public const SOURCES = ['documents', 'offers'];
    private const PARTIAL_PREFIX = '.partial-';
    /**
     * Schutz von Updatesicherungen (BAK-002): Sicherungen mit Anlass „vor-…“ (vor-migration, vor-baseline,
     * vor-update-…) zählen nicht zur Aufbewahrung (--keep / APP_BACKUP_KEEP) und werden nie automatisch gelöscht,
     * bis sie mit „backup:release <Name>“ bewusst freigegeben sind. Die Freigabe ist eine Markierungsdatei
     * <Name>.released neben der Sicherung; die Sicherung selbst bleibt unverändert.
     */
    public const PROTECTED_REASON_PREFIX = 'vor-';
    public const RELEASE_SUFFIX = '.released';
    /** Wartezeit auf laufende Schreibvorgänge der Anwendung, bevor die Sicherung abbricht. */
    private const LOCK_TIMEOUT_MS = 30000;

    public function __construct(
        private PDO $pdo,
        private Config $config,
        private string $migrationsPath,
        private ?string $applicationVersion = null,
    ) {
    }

    /** Verzeichnis der Gesamtsicherungen: <APP_BACKUPS_PATH>/full. */
    public static function directory(Config $config): string
    {
        return rtrim($config->backupsPath, '/') . '/' . self::SUBDIRECTORY;
    }

    /**
     * Erstellt, prüft und veröffentlicht eine Gesamtsicherung.
     *
     * @param string $reason Anlass (z. B. manual, scheduled, vor-migration), nur Metadatum
     * @param int|null $keep Aufbewahrung; null = Konfiguration (APP_BACKUP_KEEP), 0 = nie löschen
     * @return array{path:string,name:string,fileCount:int,totalBytes:int,databaseSha256:string,warnings:list<string>,pruned:list<string>}
     */
    public function create(string $reason = 'manual', ?int $keep = null): array
    {
        $previousUmask = umask(0077);
        try {
            $root = $this->checkedRoot();
            $lock = @fopen($root . '/.backup.lock', 'c');
            if ($lock === false) {
                throw new BackupException('Sperrdatei im Sicherungsverzeichnis konnte nicht angelegt werden. Bitte Schreibrechte prüfen (APP_BACKUPS_PATH).');
            }
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                fclose($lock);
                throw new BackupException('Es läuft bereits eine Sicherung. Bitte deren Ende abwarten.', BackupException::BUSY);
            }
            try {
                $this->removeAbandoned($root);
                $result = $this->createLocked($root, $reason);
                $result['pruned'] = $this->prune($root, $keep ?? $this->config->backupKeep, $result['name']);
                return $result;
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        } finally {
            umask($previousUmask);
        }
    }

    /** @return array{path:string,name:string,fileCount:int,totalBytes:int,databaseSha256:string,warnings:list<string>,pruned:list<string>} */
    private function createLocked(string $root, string $reason): array
    {
        if (!is_file($this->config->databasePath)) {
            throw new BackupException('Die Datenbank wurde nicht gefunden (APP_DATABASE_PATH).');
        }
        $sources = $this->sources();
        $needed = (int) filesize($this->config->databasePath) + array_sum(array_map([BackupFiles::class, 'directorySize'], $sources));
        $free = @disk_free_space($root);
        if ($free !== false && $free < $needed * 1.2 + 10 * 1024 * 1024) {
            throw new BackupException(sprintf('Nicht genügend freier Speicherplatz im Sicherungsverzeichnis (benötigt etwa %d MB).', (int) ceil($needed * 1.2 / 1048576) + 10));
        }
        $name = 'calight-backup-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $staging = $root . '/' . self::PARTIAL_PREFIX . $name;
        if (file_exists($staging) || !@mkdir($staging, 0700)) {
            throw new BackupException('Arbeitsverzeichnis der Sicherung konnte nicht angelegt werden.');
        }
        try {
            // 1. Dateien vorab kopieren (ohne Sperre).
            $copied = [];
            foreach ($sources as $key => $source) {
                BackupFiles::syncTree($source, $staging . '/' . $key, $key, $copied);
            }
            // 2. Unter Schreibsperre: Datenbankkopie und Abgleich der Dateien.
            $database = $staging . '/database.sqlite';
            $this->underWriteLock(function () use ($database, $sources, $staging, &$copied): void {
                $this->pdo->exec('VACUUM INTO ' . $this->pdo->quote($database));
                foreach ($sources as $key => $source) {
                    BackupFiles::syncTree($source, $staging . '/' . $key, $key, $copied);
                }
            });
            // Kopie im Rollback-Journal-Modus: lässt sich später rein lesend öffnen, ohne -wal/-shm anzulegen.
            $copy = Sqlite::connect('sqlite:' . $database, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
            $copy->query('PRAGMA journal_mode = DELETE')->fetchAll();
            $migrations = self::migrations($copy);
            $databaseInfo = [
                'file' => 'database.sqlite',
                'contentSha256' => BackupFiles::contentHash($copy),
                'migrations' => $migrations,
                'latestMigration' => $migrations === [] ? null : $migrations[array_key_last($migrations)],
                'tables' => BackupFiles::rowCounts($copy),
            ];
            $secrets = self::secretsInfo($copy);
            $copy = null;
            clearstatcache();
            $databaseInfo = ['size' => (int) filesize($database), 'sha256' => (string) hash_file('sha256', $database)] + $databaseInfo;

            ksort($copied, SORT_STRING);
            $files = [];
            foreach ($copied as $path => $entry) {
                $files[] = ['path' => $path, 'size' => $entry['size'], 'sha256' => $entry['sha256']];
            }
            $directories = [];
            foreach ($sources as $key => $source) {
                $directories[$key] = ['source' => $source, 'files' => count(array_filter($files, static fn (array $file): bool => str_starts_with($file['path'], $key . '/')))];
            }
            $total = $databaseInfo['size'] + array_sum(array_column($files, 'size'));
            $manifest = [
                'format' => self::FORMAT,
                'formatVersion' => self::FORMAT_VERSION,
                'name' => $name,
                'createdAt' => gmdate('Y-m-d\TH:i:s\Z'),
                'reason' => preg_replace('/[^a-z0-9:_-]/', '', strtolower($reason)) ?: 'manual',
                'application' => ['version' => $this->applicationVersion, 'php' => PHP_VERSION, 'sqlite' => self::sqliteVersion($this->pdo)],
                'database' => $databaseInfo,
                'directories' => $directories,
                'files' => $files,
                'secrets' => $secrets,
                'totals' => ['files' => count($files) + 1, 'bytes' => $total],
            ];
            $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (@file_put_contents($staging . '/manifest.json', $json, LOCK_EX) !== strlen($json)) {
                throw new BackupException('Das Manifest der Sicherung konnte nicht geschrieben werden.');
            }
            BackupFiles::assertPrivate($staging);

            // 3. Vollständige Prüfung vor der Veröffentlichung.
            $report = (new BackupVerifier($this->migrationsPath))->verify($staging);
            if ($report['errors'] !== []) {
                throw new BackupException('Die erstellte Sicherung hat die Prüfung nicht bestanden: ' . implode(' ', array_slice($report['errors'], 0, 3)), BackupException::INVALID);
            }
            // 4. Veröffentlichen.
            $final = $root . '/' . $name;
            if (file_exists($final) || !@rename($staging, $final)) {
                throw new BackupException('Die Sicherung konnte nicht abgeschlossen werden (Umbenennen fehlgeschlagen).');
            }
            return ['path' => $final, 'name' => $name, 'fileCount' => count($files), 'totalBytes' => $total, 'databaseSha256' => $databaseInfo['sha256'], 'warnings' => $report['warnings'], 'pruned' => []];
        } catch (\Throwable $exception) {
            BackupFiles::removeTree($staging);
            if ($exception instanceof BackupException) {
                throw $exception;
            }
            throw new BackupException('Sicherung fehlgeschlagen: ' . $exception->getMessage(), BackupException::FAILED, $exception);
        }
    }

    /** Führt $work aus, während eine eigene Verbindung die Schreibsperre der Datenbank hält. */
    private function underWriteLock(callable $work): void
    {
        $lock = Sqlite::connect('sqlite:' . $this->config->databasePath, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $lock->exec('PRAGMA busy_timeout = ' . self::LOCK_TIMEOUT_MS);
        try {
            $lock->exec('BEGIN IMMEDIATE');
        } catch (\PDOException $exception) {
            throw new BackupException('Die Datenbank ist dauerhaft durch Schreibvorgänge belegt; die Sicherung wurde abgebrochen. Bitte später erneut versuchen.', BackupException::FAILED, $exception);
        }
        try {
            $work();
        } finally {
            $lock->exec('ROLLBACK');
            $lock = null;
        }
    }

    /** @return array<string,string> Bestandteil => Quellverzeichnis */
    private function sources(): array
    {
        return ['documents' => rtrim($this->config->documentsPath, '/'), 'offers' => rtrim($this->config->offersPath, '/')];
    }

    /** Sicherungsverzeichnis: absolut, außerhalb (und nicht oberhalb) der gesicherten Verzeichnisse, nur für den Webserver-Benutzer. */
    private function checkedRoot(): string
    {
        $base = rtrim($this->config->backupsPath, '/');
        if ($base === '' || !str_starts_with($base, '/')) {
            throw new BackupException('Das Sicherungsverzeichnis (APP_BACKUPS_PATH) muss ein absoluter Pfad sein.');
        }
        $root = self::directory($this->config);
        $resolved = BackupFiles::resolve($root);
        foreach ($this->sources() + ['database' => dirname($this->config->databasePath)] as $key => $source) {
            $source = BackupFiles::resolve($source);
            if (BackupFiles::within($resolved, $source) || ($key !== 'database' && BackupFiles::within($source, $resolved))) {
                throw new BackupException('Das Sicherungsverzeichnis darf nicht in den gesicherten Datenverzeichnissen liegen und diese nicht enthalten (APP_BACKUPS_PATH).');
            }
        }
        if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
            throw new BackupException('Das Sicherungsverzeichnis ' . $root . ' konnte nicht angelegt werden. Bitte anlegen und dem Webserver-Benutzer (www-data) Schreibrechte geben.');
        }
        if (!is_writable($root)) {
            throw new BackupException('Das Sicherungsverzeichnis ' . $root . ' ist nicht beschreibbar. Bitte dem Webserver-Benutzer (www-data) Schreibrechte geben.');
        }
        $real = realpath($root) ?: $root;
        $mode = (int) (@fileperms($real) ?: 0) & 0777;
        if (($mode & 0077) !== 0 && !@chmod($real, 0700)) {
            throw new BackupException(sprintf('Das Sicherungsverzeichnis %s ist für andere Benutzer zugänglich (Rechte %04o) und kann nicht auf 0700 gesetzt werden.', $real, $mode));
        }
        return $real;
    }

    /** Reste abgebrochener Läufe („.partial-…“) sind nie gültige Sicherungen; nur unter der Sperre entfernen. */
    private function removeAbandoned(string $root): void
    {
        foreach (glob($root . '/' . self::PARTIAL_PREFIX . 'calight-backup-*', GLOB_ONLYDIR) ?: [] as $partial) {
            BackupFiles::removeTree($partial);
        }
    }

    /**
     * Aufbewahrung: nur bei ausdrücklicher Konfiguration ($keep > 0). Gelöscht werden ausschließlich
     * ältere, vollständige Gesamtsicherungen (Name und Manifest passend), nie die soeben erstellte.
     *
     * @return list<string> gelöschte Sicherungen
     */
    private function prune(string $root, int $keep, string $current): array
    {
        if ($keep <= 0) {
            return [];
        }
        // Geschützte Updatesicherungen bleiben außen vor (zählen nicht mit, werden nie gelöscht).
        $entries = array_filter(self::list($root), static fn (array $entry): bool => $entry['complete'] && !$entry['protected']);
        // Die soeben erstellte Sicherung zählt immer mit (sofern nicht selbst geschützt); von den übrigen bleiben die neuesten.
        $names = array_column($entries, 'name');
        $slots = in_array($current, $names, true) ? $keep - 1 : $keep;
        $others = array_values(array_filter($names, static fn (string $name): bool => $name !== $current));
        rsort($others, SORT_STRING);
        $removed = [];
        foreach (array_slice($others, max(0, $slots)) as $name) {
            BackupFiles::removeTree($root . '/' . $name);
            @unlink($root . '/' . $name . self::RELEASE_SUFFIX);
            $removed[] = $name;
        }
        return $removed;
    }

    /**
     * Gibt eine geschützte Updatesicherung für die reguläre Aufbewahrung frei (backup:release). Löscht nichts.
     *
     * @return array{name:string,alreadyReleased:bool}
     */
    public static function release(Config $config, string $name): array
    {
        $root = self::directory($config);
        if (preg_match(self::NAME_PATTERN, $name) !== 1 || !is_dir($root . '/' . $name)) {
            throw new BackupException('Sicherung nicht gefunden: ' . $name, BackupException::INVALID);
        }
        $entry = array_values(array_filter(self::list($root), static fn (array $item): bool => $item['name'] === $name))[0] ?? null;
        if ($entry === null || !$entry['complete']) {
            throw new BackupException('Die Sicherung ist unvollständig und wird nicht freigegeben.', BackupException::INVALID);
        }
        if (!str_starts_with((string) $entry['reason'], self::PROTECTED_REASON_PREFIX)) {
            throw new BackupException('Die Sicherung ist keine geschützte Updatesicherung (Anlass ' . ($entry['reason'] ?? '-') . ').', BackupException::REFUSED);
        }
        if (!$entry['protected']) {
            return ['name' => $name, 'alreadyReleased' => true];
        }
        if (@file_put_contents($root . '/' . $name . self::RELEASE_SUFFIX, gmdate('Y-m-d\TH:i:s\Z') . "\n") === false) {
            throw new BackupException('Freigabe konnte nicht gespeichert werden (Schreibrechte im Sicherungsverzeichnis prüfen).');
        }
        return ['name' => $name, 'alreadyReleased' => false];
    }

    /**
     * Vorhandene Gesamtsicherungen (ohne Prüfung der Prüfsummen), älteste zuerst.
     *
     * @return list<array{name:string,path:string,createdAt:?string,bytes:?int,latestMigration:?string,version:?string,reason:?string,protected:bool,complete:bool}>
     */
    public static function list(string $root): array
    {
        $entries = [];
        foreach (scandir($root) ?: [] as $name) {
            if (preg_match(self::NAME_PATTERN, $name) !== 1 || !is_dir($root . '/' . $name)) {
                continue;
            }
            $manifest = json_decode((string) @file_get_contents($root . '/' . $name . '/manifest.json'), true);
            $complete = is_array($manifest) && ($manifest['format'] ?? null) === self::FORMAT && ($manifest['name'] ?? null) === $name;
            $entries[] = [
                'name' => $name, 'path' => $root . '/' . $name,
                'createdAt' => $complete ? (string) ($manifest['createdAt'] ?? '') : null,
                'bytes' => $complete ? (int) ($manifest['totals']['bytes'] ?? 0) : null,
                'latestMigration' => $complete ? ($manifest['database']['latestMigration'] ?? null) : null,
                'version' => $complete && is_string($manifest['application']['version'] ?? null) ? $manifest['application']['version'] : null,
                'reason' => $complete && is_string($manifest['reason'] ?? null) ? $manifest['reason'] : null,
                'protected' => $complete && str_starts_with((string) ($manifest['reason'] ?? ''), self::PROTECTED_REASON_PREFIX)
                    && !is_file($root . '/' . $name . self::RELEASE_SUFFIX),
                'complete' => $complete,
            ];
        }
        usort($entries, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        return $entries;
    }

    /** @return list<string> */
    public static function migrations(PDO $pdo): array
    {
        $exists = (bool) $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'schema_migrations'")->fetchColumn();
        if (!$exists) {
            return [];
        }
        return array_map('strval', $pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Angaben zu verschlüsselten Zugangsdaten (ohne geheime Werte): Fingerabdruck des verwendeten
     * Schlüssels und Anzahl gespeicherter Chiffrate. Der Schlüssel selbst ist nie Teil der Sicherung.
     *
     * @return array{included:bool,keyFingerprint:?string,encryptedCredentials:int}
     */
    public static function secretsInfo(PDO $pdo): array
    {
        $tables = array_map('strval', $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN));
        $fingerprint = null;
        if (in_array('operational_settings', $tables, true)) {
            $statement = $pdo->prepare('SELECT setting_value FROM operational_settings WHERE setting_key = :key');
            $statement->execute(['key' => SecretBox::FINGERPRINT_SETTING]);
            $value = $statement->fetchColumn();
            $fingerprint = $value === false || $value === null ? null : (string) $value;
        }
        $count = in_array('carddav_connections', $tables, true)
            ? (int) $pdo->query('SELECT COUNT(*) FROM carddav_connections WHERE secret_ciphertext IS NOT NULL')->fetchColumn() : 0;
        return ['included' => false, 'keyFingerprint' => $fingerprint, 'encryptedCredentials' => $count];
    }

    private static function sqliteVersion(PDO $pdo): ?string
    {
        try {
            return (string) $pdo->query('SELECT sqlite_version()')->fetchColumn();
        } catch (\Throwable) {
            return null;
        }
    }
}
