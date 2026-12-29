<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Document\DocumentIntegrity;
use PDO;
use Pdo\Sqlite;

/**
 * Prüfung einer Gesamtsicherung (backup:verify, vor jeder Wiederherstellung und am Ende von backup:create).
 *
 * Rein lesend: Die Sicherungsdatenbank wird schreibgeschützt geöffnet (SQLITE_OPEN_READONLY, query_only);
 * es werden keine Dateien angelegt, verändert oder entfernt. Die laufende Installation wird nicht berührt.
 *
 * - errors:   Sicherung unvollständig, beschädigt oder mit dieser Programmversion nicht verwendbar
 * - warnings: Sicherung vollständig; Auffälligkeiten, die bereits im gesicherten Datenbestand bestanden
 *             (z. B. fehlendes Archivoriginal) – nach der Wiederherstellung mit db:verify klären
 * - infos:    zulässige Zustände (z. B. älterer Migrationsstand, Migration nach der Wiederherstellung)
 */
final readonly class BackupVerifier
{
    public function __construct(private string $migrationsPath)
    {
    }

    /**
     * @return array{manifest:?array<string,mixed>,errors:list<string>,warnings:list<string>,infos:list<string>,checkedFiles:int}
     */
    public function verify(string $directory): array
    {
        $errors = [];
        $warnings = [];
        $infos = [];
        $directory = rtrim($directory, '/');
        $result = static function (?array $manifest, int $checked = 0) use (&$errors, &$warnings, &$infos): array {
            return ['manifest' => $manifest, 'errors' => $errors, 'warnings' => $warnings, 'infos' => $infos, 'checkedFiles' => $checked];
        };

        if (!is_dir($directory) || !is_readable($directory)) {
            $errors[] = 'Das Sicherungsverzeichnis wurde nicht gefunden oder ist nicht lesbar.';
            return $result(null);
        }
        if (str_starts_with(basename($directory), '.partial-') && !is_file($directory . '/manifest.json')) {
            $errors[] = 'Unvollständige Sicherung (abgebrochener Lauf).';
            return $result(null);
        }
        $raw = @file_get_contents($directory . '/manifest.json');
        $manifest = $raw === false ? null : json_decode($raw, true);
        if (!is_array($manifest)) {
            $errors[] = $raw === false ? 'Das Manifest (manifest.json) fehlt.' : 'Das Manifest (manifest.json) ist beschädigt.';
            return $result(null);
        }
        if (($manifest['format'] ?? null) !== FullBackup::FORMAT) {
            $errors[] = 'Das Verzeichnis enthält keine Calight-Gesamtsicherung.';
            return $result(null);
        }
        $version = $manifest['formatVersion'] ?? null;
        if (!is_int($version) || $version < 1) {
            $errors[] = 'Die Formatversion der Sicherung fehlt oder ist ungültig.';
            return $result(null);
        }
        if ($version > FullBackup::FORMAT_VERSION) {
            $errors[] = sprintf('Die Sicherung hat Formatversion %d; diese Programmversion kennt nur %d. Bitte eine neuere Calight-Version verwenden.', $version, FullBackup::FORMAT_VERSION);
            return $result(null);
        }
        foreach (['name', 'createdAt', 'database', 'files', 'secrets', 'directories'] as $key) {
            if (!array_key_exists($key, $manifest)) {
                $errors[] = 'Das Manifest ist unvollständig (' . $key . ' fehlt).';
            }
        }
        $database = $manifest['database'] ?? null;
        if (!is_array($database) || !is_string($database['sha256'] ?? null) || !is_int($database['size'] ?? null) || !is_array($database['migrations'] ?? null) || !is_array($database['tables'] ?? null)) {
            $errors[] = 'Das Manifest enthält keine vollständigen Angaben zur Datenbank.';
        }
        if (!is_string($manifest['name'] ?? null) || preg_match(FullBackup::NAME_PATTERN, (string) $manifest['name']) !== 1) {
            $errors[] = 'Das Manifest enthält keinen gültigen Sicherungsnamen.';
        }
        if (!is_array($manifest['files'] ?? null)) {
            $errors[] = 'Das Manifest enthält keine Dateiliste.';
        }
        // Sicherungen vor Entfernung von APP_TEMPLATES_PATH führen einen (stets leeren) Bereich „templates“.
        // Leer ist er bedeutungslos; Dateien darin könnte diese Version nicht mehr zurückspielen.
        $legacyTemplates = is_array($manifest['directories'] ?? null) ? ($manifest['directories']['templates'] ?? null) : null;
        if (is_array($legacyTemplates) && (int) ($legacyTemplates['files'] ?? 0) !== 0) {
            $errors[] = 'Die Sicherung enthält Dateien im entfallenen Bereich „templates“ (APP_TEMPLATES_PATH); diese Programmversion kann sie nicht wiederherstellen.';
        }
        if ($errors !== []) {
            return $result($manifest);
        }

        // Dateien: Vollständigkeit, Größe, Prüfsumme; keine Pfade außerhalb der Sicherung.
        $listed = ['manifest.json' => true, 'database.sqlite' => true];
        $checked = 0;
        foreach ($manifest['files'] as $file) {
            $path = is_array($file) ? ($file['path'] ?? null) : null;
            if (!is_string($path) || !self::safePath($path)) {
                $errors[] = 'Ungültiger Dateieintrag im Manifest.';
                continue;
            }
            $listed[$path] = true;
            $absolute = $directory . '/' . $path;
            $checked++;
            if (!is_file($absolute) || is_link($absolute)) {
                $errors[] = 'Datei fehlt in der Sicherung: ' . $path;
            } elseif ((int) filesize($absolute) !== (int) ($file['size'] ?? -1)) {
                $errors[] = 'Dateigröße weicht ab: ' . $path;
            } elseif (!hash_equals((string) ($file['sha256'] ?? ''), (string) hash_file('sha256', $absolute))) {
                $errors[] = 'Prüfsumme weicht ab (Datei beschädigt): ' . $path;
            }
        }
        foreach (self::filesIn($directory) as $present) {
            if (!isset($listed[$present])) {
                $warnings[] = 'Datei ohne Manifesteintrag (wird nicht wiederhergestellt): ' . $present;
            }
        }

        // Datenbank: Prüfsumme, Integrität, Fremdschlüssel, Zeilenzahlen, Migrationsstand.
        $databaseFile = $directory . '/database.sqlite';
        if (!is_file($databaseFile)) {
            $errors[] = 'Die Datenbankdatei fehlt in der Sicherung.';
            return $result($manifest, $checked);
        }
        if ((int) filesize($databaseFile) !== $database['size'] || !hash_equals($database['sha256'], (string) hash_file('sha256', $databaseFile))) {
            $errors[] = 'Die Datenbankdatei der Sicherung ist beschädigt (Prüfsumme weicht ab).';
            return $result($manifest, $checked);
        }
        foreach (['-wal', '-journal'] as $suffix) {
            if (file_exists($databaseFile . $suffix)) {
                $errors[] = 'Neben der Datenbank der Sicherung liegt eine Journaldatei (' . $suffix . '); die Sicherung wurde verändert.';
                return $result($manifest, $checked);
            }
        }
        try {
            $pdo = self::openReadOnly($databaseFile);
            $integrity = array_map('strval', $pdo->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN));
            if ($integrity !== ['ok']) {
                $errors[] = 'SQLite meldet Beschädigungen der gesicherten Datenbank: ' . implode('; ', array_slice($integrity, 0, 3));
            }
            $foreignKeys = $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC);
            if ($foreignKeys !== []) {
                $errors[] = sprintf('Die gesicherte Datenbank enthält %d Verweise ohne Zieldatensatz (Fremdschlüssel).', count($foreignKeys));
            }
            if (BackupFiles::rowCounts($pdo) !== $database['tables']) {
                $errors[] = 'Tabellen bzw. Zeilenzahlen der Datenbank stimmen nicht mit dem Manifest überein.';
            }
            if (isset($database['contentSha256']) && !hash_equals((string) $database['contentSha256'], BackupFiles::contentHash($pdo))) {
                $errors[] = 'Der Inhaltsfingerabdruck der Datenbank stimmt nicht mit dem Manifest überein.';
            }
            $migrations = FullBackup::migrations($pdo);
            if ($migrations !== array_map('strval', $database['migrations'])) {
                $errors[] = 'Der Migrationsstand der Datenbank stimmt nicht mit dem Manifest überein.';
            }
            $known = array_map(static fn (string $path): string => basename($path, '.sql'), glob(rtrim($this->migrationsPath, '/') . '/*.sql') ?: []);
            $unknown = array_values(array_diff($migrations, $known));
            $pending = array_values(array_diff($known, $migrations));
            $legacy = \App\Infrastructure\Database\LegacyMigrations::class;
            if ($migrations === []) {
                $errors[] = 'Die gesicherte Datenbank enthält keinen Migrationsstand.';
            } elseif ($legacy::isComplete($migrations) && in_array($legacy::BASELINE, $known, true)) {
                // Entwicklungsstand vor 1.0.0 (0001–0085): wiederherstellbar, danach geprüfte Übernahme.
                $infos[] = 'Sicherung aus der Entwicklungszeit vor Calight 1.0.0 (Migrationen 0001–0085). Nach der Wiederherstellung „php bin/console db:adopt-baseline --confirm“ ausführen (docs/migrations.md).';
            } elseif ($legacy::isLegacy($migrations) && in_array($legacy::BASELINE, $known, true)) {
                $errors[] = sprintf('Unvollständiger Entwicklungsstand vor Calight 1.0.0 (%d von %d Migrationen); diese Programmversion kann ihn nicht übernehmen (Formatversion des Migrationsstands). Wiederherstellung mit Git-Stand %s, siehe docs/migrations.md.',
                    count(array_intersect($migrations, $legacy::VERSIONS)), count($legacy::VERSIONS), $legacy::SOURCE_COMMIT);
            } elseif ($unknown !== []) {
                $errors[] = 'Die Sicherung stammt aus einer neueren Programmversion (unbekannte Migrationen: ' . implode(', ', array_slice($unknown, 0, 5)) . '). Bitte mindestens diese Version installieren.';
            } elseif ($pending !== []) {
                $infos[] = sprintf('Älterer Migrationsstand (%d Migrationen offen, zuletzt %s). Nach der Wiederherstellung „php bin/console migrate“ ausführen.', count($pending), (string) end($migrations));
            }

            // Konsistenz Datenbank ↔ archivierte Originale (vorhandener Prüfbaustein, auf die Sicherung angewandt).
            try {
                $counts = (new ArchiveIntegrityService($pdo, $directory . '/documents', $directory . '/offers'))->verifyAll();
                $missing = $counts[DocumentIntegrity::MISSING] ?? 0;
                $mismatch = $counts[DocumentIntegrity::MISMATCH] ?? 0;
                $technical = $counts[DocumentIntegrity::ERROR] ?? 0;
                if ($missing + $mismatch + $technical > 0) {
                    $warnings[] = sprintf('Archivoriginale: %d fehlen, %d weichen ab, %d nicht prüfbar (Stand der gesicherten Installation; nach der Wiederherstellung documents:verify).', $missing, $mismatch, $technical);
                } else {
                    $infos[] = sprintf('Archivoriginale geprüft: %d.', (int) $counts['checked']);
                }
            } catch (\Throwable) {
                $warnings[] = 'Die Archivprüfung ist mit diesem Datenstand nicht ausführbar (älterer Migrationsstand?).';
            }
            $pdo = null;
        } catch (\Throwable $exception) {
            $errors[] = 'Die gesicherte Datenbank lässt sich nicht lesen: ' . $exception->getMessage();
        }
        foreach (['-shm'] as $suffix) {
            if (file_exists($databaseFile . $suffix)) {
                $warnings[] = 'Neben der Datenbank der Sicherung liegt eine Datei ' . $suffix . '.';
            }
        }
        return $result($manifest, $checked);
    }

    /** Schreibgeschützte Verbindung, die weder die Datei noch Nebendateien verändert. */
    public static function openReadOnly(string $file): PDO
    {
        $pdo = Sqlite::connect('sqlite:' . $file, options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
        ]);
        $pdo->exec('PRAGMA query_only = ON');
        return $pdo;
    }

    /** Relativer Pfad innerhalb eines gesicherten Bestandteils. */
    public static function safePath(string $path): bool
    {
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\') || str_starts_with($path, '/')) {
            return false;
        }
        $parts = explode('/', $path);
        if (count($parts) < 2 || !in_array($parts[0], FullBackup::SOURCES, true)) {
            return false;
        }
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return false;
            }
        }
        return true;
    }

    /** @return list<string> relative Pfade aller Dateien der Sicherung */
    private static function filesIn(string $directory): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $item) {
            /** @var \SplFileInfo $item */
            if (!$item->isDir()) {
                $files[] = substr($item->getPathname(), strlen($directory) + 1);
            }
        }
        sort($files);
        return $files;
    }
}
