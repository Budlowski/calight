<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use PDO;

/**
 * Vergleichbarer Schemastand einer SQLite-Datenbank: alle Tabellen, Indizes, Sichten und Trigger mit
 * ihrem gespeicherten Definitionstext (sqlite_master), dazu Spalten, Fremdschlüssel und Indexlisten.
 *
 * Grundlage für `db:adopt-baseline` (exakter Vergleich mit der Grundmigration) und
 * `db:baseline-compare` (Nachweis der Konsolidierung, docs/migrations.md).
 */
final class SchemaSnapshot
{
    /** @return array<string,string> Schlüssel „Art Name“ => Beschreibung */
    public static function of(PDO $pdo): array
    {
        $snapshot = [];
        $objects = $pdo->query("SELECT type, name, tbl_name, sql FROM sqlite_master
            WHERE name NOT LIKE 'sqlite_autoindex_%' ORDER BY type, name")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($objects as $object) {
            $snapshot[$object['type'] . ' ' . $object['name']] = 'on ' . $object['tbl_name'] . ': ' . (string) $object['sql'];
            if ($object['type'] !== 'table') {
                continue;
            }
            $quoted = '"' . str_replace('"', '""', (string) $object['name']) . '"';
            foreach (['table_xinfo', 'foreign_key_list', 'index_list'] as $pragma) {
                $rows = $pdo->query("PRAGMA {$pragma}({$quoted})")->fetchAll(PDO::FETCH_NUM);
                if ($pragma === 'index_list') {
                    // Spalte 0 ist eine laufende Nummer in Erstellungsreihenfolge; verglichen wird der Inhalt.
                    $rows = array_map(static fn (array $row): array => array_slice($row, 1), $rows);
                    sort($rows);
                }
                $snapshot['pragma ' . $object['name'] . ' ' . $pragma] = json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }
        }
        // Ausführungsreihenfolge der Trigger (SQLite führt sie nach Erstellungsreihenfolge aus).
        $order = [];
        foreach ($pdo->query("SELECT tbl_name, name FROM sqlite_master WHERE type = 'trigger' ORDER BY rowid")->fetchAll(PDO::FETCH_NUM) as [$table, $name]) {
            $order[$table][] = $name;
        }
        ksort($order);
        $snapshot['trigger order'] = json_encode($order, JSON_THROW_ON_ERROR);
        ksort($snapshot);
        return $snapshot;
    }

    /**
     * @param array<string,string> $actual
     * @param array<string,string> $expected
     * @return list<string> verständliche Unterschiede, leer bei Gleichheit
     */
    public static function differences(array $actual, array $expected): array
    {
        $differences = [];
        foreach (array_diff_key($expected, $actual) as $key => $_) {
            $differences[] = 'fehlt: ' . $key;
        }
        foreach (array_diff_key($actual, $expected) as $key => $_) {
            $differences[] = 'zusätzlich: ' . $key;
        }
        foreach (array_intersect_key($actual, $expected) as $key => $value) {
            if ($value !== $expected[$key]) {
                $differences[] = 'abweichend: ' . $key;
            }
        }
        return $differences;
    }
}
