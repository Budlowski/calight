<?php

declare(strict_types=1);

namespace App\Application;

use PDO;
use RuntimeException;

/**
 * Pflichtsicherung der Datenbank vor der Kontaktübernahme (docs/CONTACTS_CONCEPT.md, Stufe 0).
 *
 * „VACUUM INTO“ erzeugt eine konsistente Kopie auch bei laufender Anwendung. Die Datei liegt mit
 * Rechten 0600 unter APP_BACKUPS_PATH/database/ und wird nach dem Schreiben mit
 * `PRAGMA integrity_check` geprüft. Die SHA-256-Prüfsumme dient als Nachweis für
 * `contacts:migrate --backup=…` und für die Wiederherstellung.
 */
final readonly class DatabaseBackup
{
    public function __construct(private PDO $pdo, private string $backupRoot, private string $databasePath)
    {
    }

    /** @return array{path:string,sha256:string,size:int} */
    public function create(string $prefix): array
    {
        if ($this->backupRoot === '') {
            throw new RuntimeException('APP_BACKUPS_PATH ist nicht gesetzt.');
        }
        $directory = rtrim($this->backupRoot, '/') . '/database';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Das Sicherungsverzeichnis konnte nicht angelegt werden.');
        }
        $realDirectory = realpath($directory);
        $realDatabase = realpath(dirname($this->databasePath));
        if ($realDirectory === false || ($realDatabase !== false && $realDirectory === $realDatabase)) {
            throw new RuntimeException('Sicherungen dürfen nicht im Datenbankverzeichnis liegen.');
        }
        $file = $realDirectory . '/' . preg_replace('/[^a-z0-9-]/', '', strtolower($prefix)) . '-' . gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(3)) . '.sqlite';
        $this->pdo->exec('VACUUM INTO ' . $this->pdo->quote($file));
        @chmod($file, 0600);
        $check = new PDO('sqlite:' . $file, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $integrity = (string) $check->query('PRAGMA integrity_check')->fetchColumn();
        $check = null;
        if ($integrity !== 'ok') {
            throw new RuntimeException('Die erzeugte Sicherung ist nicht konsistent (integrity_check).');
        }
        return ['path' => $file, 'sha256' => (string) hash_file('sha256', $file), 'size' => (int) filesize($file)];
    }

    /**
     * Nachweis einer vorhandenen Sicherungsdatei: SQLite-Datei, lesbar, Prüfsumme.
     *
     * @return array{path:string,sha256:string}
     */
    public static function evidence(string $path): array
    {
        $real = realpath($path);
        if ($real === false || !is_file($real) || !is_readable($real)) {
            throw new RuntimeException('Die angegebene Sicherungsdatei wurde nicht gefunden.');
        }
        $handle = fopen($real, 'rb');
        $header = $handle === false ? '' : (string) fread($handle, 16);
        if ($handle !== false) {
            fclose($handle);
        }
        if ($header !== "SQLite format 3\0") {
            throw new RuntimeException('Die angegebene Datei ist keine SQLite-Datenbank.');
        }
        return ['path' => $real, 'sha256' => (string) hash_file('sha256', $real)];
    }
}
