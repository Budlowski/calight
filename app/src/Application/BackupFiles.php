<?php

declare(strict_types=1);

namespace App\Application;

use PDO;
use RuntimeException;

/**
 * Gemeinsame Dateibausteine der Sicherungen (Gesamtsicherung BAK-001 und Sicherung vor einer
 * Datenbereinigung): Lageprüfung, geprüftes Kopieren mit SHA-256, Abgleich, Rechte, Entfernen und
 * Inhaltsfingerabdruck einer SQLite-Datenbank. Kein Fachbezug.
 */
final class BackupFiles
{
    /** Liegt $path in $base oder ist gleich $base? (rein textuell, Pfade vorher auflösen) */
    public static function within(string $path, string $base): bool
    {
        return $path === $base || str_starts_with($path . '/', rtrim($base, '/') . '/');
    }

    /** Auflösung eines ggf. noch nicht vorhandenen Pfads über den nächsten vorhandenen Elternpfad. */
    public static function resolve(string $path): string
    {
        $path = rtrim($path, '/') ?: '/';
        $existing = $path;
        while (!file_exists($existing) && dirname($existing) !== $existing) {
            $existing = dirname($existing);
        }
        return (realpath($existing) ?: $existing) . substr($path, strlen($existing));
    }

    /**
     * Kopiert alle regulären Dateien von $source nach $target und gleicht einen bereits kopierten
     * Stand ab: neue oder geänderte Dateien (Größe/Änderungszeit) werden kopiert, nicht mehr
     * vorhandene entfernt. Symbolische Links werden nicht verfolgt.
     *
     * @param array<string,array{size:int,mtime:int,sha256:string}> $copied Pfad (mit Präfix) => Stand
     */
    public static function syncTree(string $source, string $target, string $prefix, array &$copied): void
    {
        $source = rtrim($source, '/');
        $seen = [];
        if (is_dir($source)) {
            if (!is_dir($target) && !@mkdir($target, 0700, true) && !is_dir($target)) {
                throw new RuntimeException('Sicherungsverzeichnis für Dateien konnte nicht angelegt werden.');
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
            foreach ($iterator as $item) {
                /** @var \SplFileInfo $item */
                if ($item->isLink()) {
                    continue;
                }
                $relative = substr($item->getPathname(), strlen($source) + 1);
                $destination = $target . '/' . $relative;
                if ($item->isDir()) {
                    if (!is_dir($destination) && !@mkdir($destination, 0700, true) && !is_dir($destination)) {
                        throw new RuntimeException('Sicherungsverzeichnis für Dateien konnte nicht angelegt werden.');
                    }
                    continue;
                }
                $key = $prefix . '/' . $relative;
                $seen[$key] = true;
                clearstatcache(true, $item->getPathname());
                $size = (int) @filesize($item->getPathname());
                $mtime = (int) @filemtime($item->getPathname());
                if (isset($copied[$key]) && $copied[$key]['size'] === $size && $copied[$key]['mtime'] === $mtime && is_file($destination)) {
                    continue;
                }
                $copied[$key] = ['size' => $size, 'mtime' => $mtime, 'sha256' => self::copyVerified($item->getPathname(), $destination, $key)];
            }
        }
        foreach (array_keys($copied) as $key) {
            if (str_starts_with($key, $prefix . '/') && !isset($seen[$key])) {
                @unlink($target . '/' . substr($key, strlen($prefix) + 1));
                unset($copied[$key]);
            }
        }
    }

    /** Kopiert eine Datei und bestätigt die Kopie per SHA-256; gibt die Prüfsumme zurück. */
    public static function copyVerified(string $source, string $destination, string $label): string
    {
        $hash = @hash_file('sha256', $source);
        if ($hash === false || !@copy($source, $destination) || @hash_file('sha256', $destination) !== $hash) {
            throw new RuntimeException('Datei konnte nicht vollständig kopiert werden: ' . $label);
        }
        return $hash;
    }

    /** Summe der Dateigrößen eines Verzeichnisbaums (ohne Links). */
    public static function directorySize(string $path): int
    {
        if (!is_dir($path)) {
            return 0;
        }
        $size = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $item) {
            /** @var \SplFileInfo $item */
            if ($item->isFile() && !$item->isLink()) {
                $size += $item->getSize();
            }
        }
        return $size;
    }

    /** Gibt es in dem Verzeichnisbaum mindestens eine Datei (Links zählen mit)? */
    public static function containsFiles(string $path, string $ignorePrefix = ''): bool
    {
        if (!is_dir($path)) {
            return false;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $item) {
            /** @var \SplFileInfo $item */
            $relative = substr($item->getPathname(), strlen(rtrim($path, '/')) + 1);
            if ($ignorePrefix !== '' && str_starts_with($relative, $ignorePrefix)) {
                continue;
            }
            if (!$item->isDir() || $item->isLink()) {
                return true;
            }
        }
        return false;
    }

    /** Stellt sicher, dass nichts unterhalb von $directory für Gruppe oder andere zugänglich ist. */
    public static function assertPrivate(string $directory): void
    {
        $paths = [$directory];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $item) {
            /** @var \SplFileInfo $item */
            $paths[] = $item->getPathname();
        }
        foreach ($paths as $path) {
            $mode = (int) (@fileperms($path) ?: 0) & 0777;
            if (($mode & 0077) !== 0 && !@chmod($path, is_dir($path) ? 0700 : 0600)) {
                throw new RuntimeException(sprintf('Rechte der Sicherung konnten nicht eingeschränkt werden (%s, %04o).', basename($path), $mode));
            }
        }
    }

    public static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($path);
    }

    /**
     * Inhaltsfingerabdruck aller Tabellen einer SQLite-Datenbank (Zeilen in rowid-Reihenfolge),
     * optional ohne die genannten Tabellen.
     *
     * @param list<string> $excludedTables
     */
    public static function contentHash(PDO $pdo, array $excludedTables = []): string
    {
        $hash = hash_init('sha256');
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            if (in_array($table, $excludedTables, true)) {
                continue;
            }
            hash_update($hash, "\x1d" . $table);
            $rows = $pdo->query('SELECT * FROM ' . self::quote((string) $table) . ' ORDER BY rowid');
            while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
                hash_update($hash, json_encode($row, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\x1e");
            }
        }
        return hash_final($hash);
    }

    /** @return array<string,int> Tabelle => Zeilenzahl */
    public static function rowCounts(PDO $pdo): array
    {
        $counts = [];
        foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $counts[(string) $table] = (int) $pdo->query('SELECT COUNT(*) FROM ' . self::quote((string) $table))->fetchColumn();
        }
        return $counts;
    }

    public static function quote(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }
}
