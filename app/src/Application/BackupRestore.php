<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Document\DocumentIntegrity;
use App\Infrastructure\Security\SecretBox;
use PDO;
use Pdo\Sqlite;

/**
 * Wiederherstellung einer Gesamtsicherung in eine leere Installation (backup:restore, docs/backup.md).
 *
 * Sicherheitsregeln:
 * - Nur in eine leere Installation: Datenbank ohne Tabellen bzw. frisch migriert ohne Benutzer und ohne
 *   Geschäftsdaten, Datenverzeichnisse ohne Dateien. Eine bestehende Installation wird nie überschrieben.
 * - Vorher vollständige Prüfung der Sicherung (BackupVerifier); Sicherungen neuerer Programmversionen
 *   werden abgelehnt, ältere bleiben auf ihrem Stand („php bin/console migrate“ danach).
 * - Enthält die Sicherung verschlüsselte Zugangsdaten, muss der ursprüngliche Schlüssel konfiguriert sein
 *   (Fingerabdruck passend); sonst Abbruch oder – ausdrücklich mit --allow-missing-key – Wiederherstellung
 *   ohne nutzbare Zugangsdaten. Ersatzschlüssel werden nie erzeugt.
 * - Alles wird zunächst in Arbeitsverzeichnisse „.calight-restore-…“ neben den Zielen kopiert und geprüft.
 *   Die Freigabe erfolgt zuletzt durch Umbenennen der Datenbank an ihren Zielpfad; bis dahin bleibt die
 *   Installation leer. Bei einem Fehler werden alle bereits übernommenen Dateien wieder entfernt.
 * - Danach Integritätsprüfung der wiederhergestellten Installation (SQLite, Fremdschlüssel, Inhaltsfingerabdruck,
 *   Archivoriginale). Die fachliche Gesamtprüfung (db:verify) führt der Konsolenbefehl anschließend aus.
 */
final readonly class BackupRestore
{
    private const STAGING_PREFIX = '.calight-restore-';
    /** Tabellen, deren Inhalt eine Installation als „in Benutzung“ kennzeichnet. */
    private const IN_USE_TABLES = ['users', 'contacts', 'customers', 'objects', 'offers', 'orders', 'employees', 'attachments', 'generated_documents', 'time_entries'];

    public function __construct(private Config $config, private string $applicationRoot, private string $migrationsPath)
    {
    }

    /**
     * @param callable(string):void|null $output Fortschrittsmeldungen
     * @return array{warnings:list<string>,infos:list<string>,files:int,pendingMigrations:bool,legacyBaseline:bool,chown:?string}
     */
    public function restore(string $backupDirectory, bool $allowMissingKey = false, ?callable $output = null): array
    {
        $say = $output ?? static function (string $line): void {
        };
        $previousUmask = umask(0007);
        $lock = null;
        try {
            $databaseDirectory = dirname($this->config->databasePath);
            if (!is_dir($databaseDirectory) && !@mkdir($databaseDirectory, 0770, true) && !is_dir($databaseDirectory)) {
                throw new BackupException('Das Datenbankverzeichnis konnte nicht angelegt werden. Bitte Rechte prüfen (APP_DATABASE_PATH).');
            }
            $lock = @fopen($databaseDirectory . '/.calight-restore.lock', 'c');
            if ($lock === false) {
                throw new BackupException('Sperrdatei im Datenbankverzeichnis konnte nicht angelegt werden. Bitte Schreibrechte prüfen (Befehl als www-data ausführen).');
            }
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new BackupException('Es läuft bereits eine Wiederherstellung.', BackupException::BUSY);
            }

            $say('Sicherung pruefen ...');
            $backupDirectory = rtrim($backupDirectory, '/');
            $report = (new BackupVerifier($this->migrationsPath))->verify($backupDirectory);
            if ($report['errors'] !== []) {
                $incompatible = array_filter($report['errors'], static fn (string $error): bool => str_contains($error, 'neueren Programmversion') || str_contains($error, 'Formatversion'));
                throw new BackupException('Die Sicherung ist nicht verwendbar: ' . implode(' ', array_slice($report['errors'], 0, 5)),
                    $incompatible !== [] ? BackupException::REFUSED : BackupException::INVALID);
            }
            /** @var array<string,mixed> $manifest */
            $manifest = $report['manifest'];
            $this->assertOutsideTargets($backupDirectory);

            $say('Ziel pruefen ...');
            $this->assertEmptyInstallation();
            // Reste eines abgebrochenen Laufs (nie freigegeben) entfernen.
            foreach (array_merge(glob($databaseDirectory . '/' . self::STAGING_PREFIX . '*.sqlite') ?: [],
                ...array_map(fn (string $key): array => glob($this->target($key) . '/' . self::STAGING_PREFIX . '*', GLOB_ONLYDIR) ?: [], FullBackup::SOURCES)) as $abandoned) {
                BackupFiles::removeTree($abandoned);
            }

            $warnings = $report['warnings'];
            $this->checkKey($backupDirectory, $manifest, $allowMissingKey, $warnings);

            $say('Dateien uebernehmen ...');
            $token = bin2hex(random_bytes(4));
            $moved = [];
            $stagings = [];
            $stagedDatabase = $databaseDirectory . '/' . self::STAGING_PREFIX . $token . '.sqlite';
            $released = false;
            try {
                BackupFiles::copyVerified($backupDirectory . '/database.sqlite', $stagedDatabase, 'database.sqlite');
                foreach (FullBackup::SOURCES as $key) {
                    $target = $this->target($key);
                    if (!is_dir($target) && !@mkdir($target, 0770, true) && !is_dir($target)) {
                        throw new BackupException('Zielverzeichnis ' . $target . ' konnte nicht angelegt werden.');
                    }
                    $stagings[$key] = $target . '/' . self::STAGING_PREFIX . $token;
                }
                foreach ($manifest['files'] as $file) {
                    [$key, $relative] = explode('/', (string) $file['path'], 2);
                    $destination = $stagings[$key] . '/' . $relative;
                    if (!is_dir(dirname($destination)) && !@mkdir(dirname($destination), 0770, true) && !is_dir(dirname($destination))) {
                        throw new BackupException('Verzeichnis konnte nicht angelegt werden: ' . $file['path']);
                    }
                    if (!hash_equals((string) $file['sha256'], BackupFiles::copyVerified($backupDirectory . '/' . $file['path'], $destination, (string) $file['path']))) {
                        throw new BackupException('Datei hat sich während der Wiederherstellung verändert: ' . $file['path'], BackupException::INVALID);
                    }
                }
                // Freigabe: Dateien an ihren Platz, zuletzt die Datenbank.
                foreach ($stagings as $key => $staging) {
                    if (!is_dir($staging)) {
                        continue;
                    }
                    $target = $this->target($key);
                    foreach (scandir($staging) ?: [] as $entry) {
                        if ($entry === '.' || $entry === '..') {
                            continue;
                        }
                        // Leere Verzeichnisse einer frischen Installation weichen der gesicherten Struktur.
                        if (is_dir($target . '/' . $entry) && !is_link($target . '/' . $entry) && !BackupFiles::containsFiles($target . '/' . $entry)) {
                            BackupFiles::removeTree($target . '/' . $entry);
                        }
                        if (file_exists($target . '/' . $entry) || !@rename($staging . '/' . $entry, $target . '/' . $entry)) {
                            throw new BackupException('Datei konnte nicht übernommen werden: ' . $key . '/' . $entry);
                        }
                        $moved[] = $target . '/' . $entry;
                    }
                }
                foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
                    if (file_exists($this->config->databasePath . $suffix) && !@unlink($this->config->databasePath . $suffix)) {
                        throw new BackupException('Die leere Datenbank der neuen Installation konnte nicht ersetzt werden (Rechte?).');
                    }
                }
                if (!@rename($stagedDatabase, $this->config->databasePath)) {
                    throw new BackupException('Die Datenbank konnte nicht an ihren Zielpfad übernommen werden.');
                }
                $released = true;
            } finally {
                foreach ($stagings as $staging) {
                    BackupFiles::removeTree($staging);
                }
                if (!$released) {
                    @unlink($stagedDatabase);
                    foreach ($moved as $path) {
                        BackupFiles::removeTree($path);
                    }
                }
            }

            $say('Wiederhergestellte Installation pruefen ...');
            $infos = $report['infos'];
            $chown = $this->adjustOwnership();
            $this->verifyRestored($manifest, $warnings, $infos);
            $known = array_map(static fn (string $path): string => basename($path, '.sql'), glob(rtrim($this->migrationsPath, '/') . '/*.sql') ?: []);
            $pending = array_diff($known, array_map('strval', $manifest['database']['migrations'])) !== [];
            $legacy = \App\Infrastructure\Database\LegacyMigrations::isComplete(array_map('strval', $manifest['database']['migrations']));
            return ['warnings' => $warnings, 'infos' => $infos, 'files' => count($manifest['files']), 'pendingMigrations' => $pending, 'legacyBaseline' => $legacy, 'chown' => $chown];
        } catch (BackupException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new BackupException('Wiederherstellung fehlgeschlagen: ' . $exception->getMessage(), BackupException::FAILED, $exception);
        } finally {
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
            umask($previousUmask);
        }
    }

    private function target(string $key): string
    {
        return rtrim(match ($key) {
            'documents' => $this->config->documentsPath,
            'offers' => $this->config->offersPath,
        }, '/');
    }

    /** Die Sicherung darf nicht innerhalb der Zielverzeichnisse liegen (sonst würde sie Teil der Installation). */
    private function assertOutsideTargets(string $backupDirectory): void
    {
        $backup = BackupFiles::resolve($backupDirectory);
        foreach (FullBackup::SOURCES as $key) {
            $target = BackupFiles::resolve($this->target($key));
            if (BackupFiles::within($backup, $target) || BackupFiles::within($target, $backup)) {
                throw new BackupException('Die Sicherung liegt in einem Datenverzeichnis der Installation. Bitte unterhalb von APP_BACKUPS_PATH oder in einem eigenen Verzeichnis ablegen.', BackupException::REFUSED);
            }
        }
    }

    /** Schutz bestehender Installationen: nur leere bzw. frisch migrierte Installationen ohne Daten. */
    private function assertEmptyInstallation(): void
    {
        $refuse = static fn (string $reason): BackupException => new BackupException(
            'Die Zielinstallation ist nicht leer (' . $reason . '). Eine Wiederherstellung erfolgt nur in eine neue, leere Installation; bestehende Daten werden nie überschrieben.',
            BackupException::REFUSED);
        foreach (FullBackup::SOURCES as $key) {
            if (BackupFiles::containsFiles($this->target($key), self::STAGING_PREFIX)) {
                throw $refuse('Dateien in ' . $this->target($key));
            }
        }
        $path = $this->config->databasePath;
        if (!is_file($path) || (int) filesize($path) === 0) {
            if (is_file($path . '-wal') && (int) filesize($path . '-wal') > 0) {
                throw $refuse('nicht übernommenes Datenbankjournal');
            }
            return;
        }
        try {
            $pdo = Sqlite::connect('sqlite:' . $path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('PRAGMA busy_timeout = 5000');
            $tables = array_map('strval', $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN));
            foreach (array_intersect(self::IN_USE_TABLES, $tables) as $table) {
                if ((int) $pdo->query('SELECT COUNT(*) FROM ' . BackupFiles::quote($table))->fetchColumn() > 0) {
                    throw $refuse('Datenbank enthält Daten in ' . $table);
                }
            }
            if ($tables !== [] && !in_array('schema_migrations', $tables, true)) {
                throw $refuse('Datenbank enthält unbekannte Tabellen');
            }
            $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
            $pdo = null;
        } catch (BackupException $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw $refuse('Datenbank nicht lesbar');
        }
    }

    /**
     * Schlüssel für verschlüsselte Zugangsdaten: Der konfigurierte Schlüssel muss zum gesicherten
     * Fingerabdruck passen. Es wird nie ein Schlüssel erzeugt.
     *
     * @param array<string,mixed> $manifest
     * @param list<string> $warnings
     */
    private function checkKey(string $backupDirectory, array $manifest, bool $allowMissingKey, array &$warnings): void
    {
        $count = (int) ($manifest['secrets']['encryptedCredentials'] ?? 0);
        if ($count === 0) {
            return;
        }
        $pdo = BackupVerifier::openReadOnly($backupDirectory . '/database.sqlite');
        $status = SecretBox::fromConfig($this->config, $this->applicationRoot, $pdo)->status();
        $pdo = null;
        if ($status['state'] === 'ok') {
            return;
        }
        $message = sprintf('Die Sicherung enthält %d verschlüsselte Zugangsdaten (CardDAV); der passende Schlüssel ist nicht verfügbar (%s: %s)', $count, $status['state'], $status['message']);
        if (!$allowMissingKey) {
            throw new BackupException($message . ' Bitte die ursprüngliche Schlüsseldatei bereitstellen (APP_SECRET_KEY_FILE) oder bewusst mit --allow-missing-key wiederherstellen; die Zugangsdaten müssen dann neu eingegeben werden.', BackupException::REFUSED);
        }
        $warnings[] = $message . '. Wiederherstellung ohne nutzbare Zugangsdaten: danach „php bin/console secrets:reset --confirm“ und Passwörter neu eingeben.';
    }

    /**
     * Beim Aufruf als root gehören die Dateien danach dem Eigentümer des Datenverzeichnisses (www-data),
     * damit die Anwendung schreiben kann.
     */
    private function adjustOwnership(): ?string
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return null;
        }
        $reference = dirname($this->config->databasePath);
        $uid = @fileowner($reference);
        $gid = @filegroup($reference);
        if ($uid === false || $gid === false || $uid === 0) {
            return 'Als root ausgeführt: Eigentümer der wiederhergestellten Dateien prüfen (chown -R www-data:www-data <Datenverzeichnis>).';
        }
        $paths = [$this->config->databasePath];
        foreach (FullBackup::SOURCES as $key) {
            $paths[] = $this->target($key);
        }
        foreach ($paths as $path) {
            if (!file_exists($path)) {
                continue;
            }
            @chown($path, $uid);
            @chgrp($path, $gid);
            if (is_dir($path)) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $item) {
                    /** @var \SplFileInfo $item */
                    @chown($item->getPathname(), $uid);
                    @chgrp($item->getPathname(), $gid);
                }
            }
        }
        return sprintf('Eigentümer der wiederhergestellten Dateien auf %d:%d gesetzt.', $uid, $gid);
    }

    /**
     * @param array<string,mixed> $manifest
     * @param list<string> $warnings
     * @param list<string> $infos
     */
    private function verifyRestored(array $manifest, array &$warnings, array &$infos): void
    {
        if (!hash_equals((string) $manifest['database']['sha256'], (string) hash_file('sha256', $this->config->databasePath))) {
            throw new BackupException('Die wiederhergestellte Datenbank weicht von der Sicherung ab.', BackupException::FAILED);
        }
        foreach ($manifest['files'] as $file) {
            [$key, $relative] = explode('/', (string) $file['path'], 2);
            $path = $this->target($key) . '/' . $relative;
            if (!is_file($path) || !hash_equals((string) $file['sha256'], (string) hash_file('sha256', $path))) {
                throw new BackupException('Wiederhergestellte Datei fehlt oder weicht ab: ' . $file['path'], BackupException::FAILED);
            }
        }
        $pdo = BackupVerifier::openReadOnly($this->config->databasePath);
        if (array_map('strval', $pdo->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN)) !== ['ok'] || $pdo->query('PRAGMA foreign_key_check')->fetchAll() !== []) {
            throw new BackupException('Die wiederhergestellte Datenbank besteht die Integritätsprüfung nicht.', BackupException::FAILED);
        }
        if (isset($manifest['database']['contentSha256']) && !hash_equals((string) $manifest['database']['contentSha256'], BackupFiles::contentHash($pdo))) {
            throw new BackupException('Der Datenbestand der wiederhergestellten Datenbank weicht von der Sicherung ab.', BackupException::FAILED);
        }
        try {
            $counts = (new ArchiveIntegrityService($pdo, $this->config->documentsPath, $this->config->offersPath))->verifyAll();
            $problems = ($counts[DocumentIntegrity::MISSING] ?? 0) + ($counts[DocumentIntegrity::MISMATCH] ?? 0) + ($counts[DocumentIntegrity::ERROR] ?? 0);
            if ($problems > 0) {
                $warnings[] = sprintf('%d archivierte Originale sind nicht bestätigt (siehe documents:verify).', $problems);
            } else {
                $infos[] = sprintf('Archivoriginale der wiederhergestellten Installation bestätigt: %d.', (int) $counts['checked']);
            }
        } catch (\Throwable) {
            $infos[] = 'Archivprüfung erst nach „php bin/console migrate“ möglich.';
        }
        $pdo = null;
    }
}
