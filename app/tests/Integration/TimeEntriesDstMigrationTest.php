<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Tests\TestCase;
use PDO;

/**
 * Migration 0003_time_entries_dst (OPS-014): Neuaufbau von time_entries ohne Datenänderung; die Tabellenprüfung
 * lässt bei Zeitblöcken mit Uhrzeiten zusätzlich genau ±60 Minuten (Zeitumstellung) zu, sonst nichts.
 */
final class TimeEntriesDstMigrationTest extends TestCase
{
    private const MIGRATIONS = __DIR__ . '/../../migrations';

    public function testMigrationKeepsAllRowsAndOnlyAdmitsOneHourOfDaylightSavingDifference(): void
    {
        $tmp = sys_get_temp_dir() . '/calight-dst-migration-' . bin2hex(random_bytes(6));
        mkdir($tmp, 0700);
        try {
            $before = $tmp . '/before';
            mkdir($before, 0700);
            foreach (['0001_initial', '0002_cleanup'] as $version) {
                copy(self::MIGRATIONS . '/' . $version . '.sql', $before . '/' . $version . '.sql');
            }
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, $before))->migrate();
            $now = '2026-10-01T08:00:00Z';
            $pdo->exec("INSERT INTO users (id, username, display_name, password_hash, role, active, created_at, updated_at) VALUES ('u1', 'monteur', 'Monteur', 'x', 'technician', 1, '$now', '$now')");
            $pdo->exec("INSERT INTO employees (id, user_id, display_name, hourly_cost_rate, active, created_at, updated_at) VALUES ('e1', 'u1', 'Max', '42.0000', 1, '$now', '$now')");
            // Bestehende Buchungen: über Mitternacht in der Umstellungsnacht nach bisheriger Wanduhr-Regel, Pause, ohne Uhrzeit.
            $insert = $pdo->prepare("INSERT INTO time_entries (id, employee_id, work_date, start_time, end_time, ends_next_day, break_minutes, net_minutes, activity, created_by_user_id, created_at, updated_by_user_id, updated_at)
                VALUES (:id, 'e1', :date, :start, :end, :next, :break, :net, 'work', 'u1', '$now', 'u1', '$now')");
            $insert->execute(['id' => 't1', 'date' => '2026-10-24', 'start' => '22:00', 'end' => '06:00', 'next' => 1, 'break' => 30, 'net' => 450]);
            $insert->execute(['id' => 't2', 'date' => '2026-10-26', 'start' => '07:00', 'end' => '15:30', 'next' => 0, 'break' => 30, 'net' => 480]);
            $insert->execute(['id' => 't3', 'date' => '2026-10-27', 'start' => null, 'end' => null, 'next' => 0, 'break' => 0, 'net' => 120]);
            $rows = self::tableRows($pdo);
            $indexes = $pdo->query("SELECT type, name, sql FROM sqlite_master WHERE type IN ('index', 'trigger') ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);

            // Nur diese Migration prüfen (spätere Migrationen ändern andere Tabellen): Stand bis 0003.
            $upTo = $tmp . '/upto';
            mkdir($upTo, 0700);
            foreach (['0001_initial', '0002_cleanup', '0003_time_entries_dst'] as $version) {
                copy(self::MIGRATIONS . '/' . $version . '.sql', $upTo . '/' . $version . '.sql');
            }
            $this->assertSame(['0003_time_entries_dst'], (new Migrator($pdo, $upTo))->migrate());
            $this->assertSame($rows, self::tableRows($pdo), 'Keine Datenänderung, keine Neuberechnung bestehender Buchungen.');
            $this->assertSame($indexes, $pdo->query("SELECT type, name, sql FROM sqlite_master WHERE type IN ('index', 'trigger') ORDER BY name")->fetchAll(PDO::FETCH_ASSOC), 'Indizes und Trigger unverändert.');
            $this->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
            $this->assertSame('ok', (string) $pdo->query('PRAGMA integrity_check')->fetchColumn());

            // Zeitumstellung: Winterzeit +60, Sommerzeit −60 zulässig; sonst weiter exakt Ende − Beginn − Pause.
            $insert->execute(['id' => 't4', 'date' => '2025-10-25', 'start' => '22:00', 'end' => '06:00', 'next' => 1, 'break' => 0, 'net' => 540]);
            $insert->execute(['id' => 't5', 'date' => '2026-03-28', 'start' => '22:00', 'end' => '06:00', 'next' => 1, 'break' => 30, 'net' => 390]);
            foreach ([['t6', 510], ['t7', 479], ['t8', 600]] as [$id, $net]) {
                $this->assertThrows(\PDOException::class, fn () => $insert->execute(['id' => $id, 'date' => '2026-11-02', 'start' => '22:00', 'end' => '06:00', 'next' => 1, 'break' => 0, 'net' => $net]));
            }
        } finally {
            foreach (['before', 'upto'] as $directory) {
                foreach (glob($tmp . '/' . $directory . '/*') ?: [] as $file) unlink($file);
                if (is_dir($tmp . '/' . $directory)) rmdir($tmp . '/' . $directory);
            }
            foreach (glob($tmp . '/*') ?: [] as $file) unlink($file);
            rmdir($tmp);
        }
    }
}
