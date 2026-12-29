<?php

declare(strict_types=1);

namespace App\Tests\Integration;

require_once __DIR__ . '/MeasurementPractice.php';

use App\Application\DatabaseVerifier;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Tests\TestCase;
use PDO;

/**
 * db:verify (DATA-004 / FUNC-007, Phase 5.9.4): rein lesende Konsistenzprüfung mit eigenen Testdaten.
 */
final class DatabaseVerifierTest extends TestCase
{
    use MeasurementPractice;

    public function testEmptyInstallationHasNoFindings(): void
    {
        $tmp = sys_get_temp_dir() . '/calight-verify-' . bin2hex(random_bytes(6));
        mkdir($tmp, 0770, true);
        try {
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            $before = self::snapshot($pdo);
            $result = $this->verify($pdo, null);
            $this->assertSame([], self::findings($result, ['error', 'warning']), 'Leere Neuinstallation ohne Fehler und Warnungen.');
            $this->assertSame(0, DatabaseVerifier::exitCode($result));
            $this->assertSame($before, self::snapshot($pdo), 'Keine Änderung durch die Prüfung.');
        } finally {
            foreach (glob($tmp . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($tmp);
        }
    }

    public function testKnownErrorsAreReportedWithoutChangingData(): void
    {
        $this->withPractice(function (array $env): void {
            $pdo = $env['pdo'];
            $consistent = $this->verify($pdo, $env['positions']);
            $this->assertSame([], self::findings($consistent, ['error']), 'Praxisfall ohne Datenfehler: ' . json_encode(self::findings($consistent, ['error']), JSON_UNESCAPED_UNICODE));

            // Bekannte Fehler in den Testdaten: vorbereitete Abrechnung an kaufmännisch abgeschlossenem Auftrag,
            // fehlender Migrationseintrag, Verweis auf ein nicht vorhandenes Objekt.
            $this->complete($env, [['1.04', '60']], '2026-12-20');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $draft = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $this->items($view, self::rootOf($view, '2026-12-17'))], $env['office']);
            $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
            // Der Trigger verhindert diese Kombination; ein solcher Altbestand entsteht nur an der Schutzregel vorbei.
            // Nur in dieser isolierten Testdatenbank: Trigger kurz entfernen und unverändert wiederherstellen.
            $trigger = (string) $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'trigger' AND name = 'orders_billing_close_prepared'")->fetchColumn();
            $this->assertTrue($trigger !== '', 'Schutztrigger vorhanden.');
            $pdo->exec('DROP TRIGGER orders_billing_close_prepared');
            $pdo->prepare("UPDATE orders SET status = 'completed', billing_closed_at = '2026-12-28T10:00:00Z', billing_closure_kind = 'complete' WHERE id = :id")->execute(['id' => $env['orderId']]);
            $pdo->exec($trigger);
            $pdo->exec("DELETE FROM schema_migrations WHERE version = (SELECT MAX(version) FROM schema_migrations)");
            $pdo->exec('PRAGMA foreign_keys = OFF');
            $pdo->prepare("UPDATE orders SET project_id = 'fehlendes-objekt' WHERE id = :id")->execute(['id' => $env['orderId']]);
            $pdo->exec('PRAGMA foreign_keys = ON');

            $before = self::snapshot($pdo);
            $result = $this->verify($pdo, $env['positions']);
            $this->assertSame($before, self::snapshot($pdo), 'db:verify verändert keine Daten.');
            $messages = array_column(self::findings($result, ['error']), 'message');
            $this->assertTrue(in_array('Kaufmännisch abgeschlossener Auftrag mit vorbereiteter Abrechnung', $messages, true), 'Abschluss trotz vorbereiteter Abrechnung erkannt.');
            $this->assertTrue(in_array('Migrationen nicht ausgeführt (php bin/console migrate)', $messages, true), 'Fehlende Migration erkannt.');
            $this->assertTrue(in_array('Verweis ohne Zieldatensatz: orders → projects', $messages, true), 'Verwaister Verweis erkannt.');
            $closure = array_values(array_filter(self::findings($result, ['error']), static fn (array $finding): bool => $finding['message'] === 'Kaufmännisch abgeschlossener Auftrag mit vorbereiteter Abrechnung'))[0];
            $number = (string) $pdo->query('SELECT order_number FROM orders WHERE id = ' . $pdo->quote($env['orderId']))->fetchColumn();
            $this->assertSame([$number], $closure['references'], 'Betroffene Vorgangsnummer wird genannt.');
            $this->assertSame(2, DatabaseVerifier::exitCode($result));
        });
    }

    /** @return list<array<string,mixed>> */
    private function verify(PDO $pdo, ?\App\Application\PositionBillingService $positions): array
    {
        $pdo->exec('PRAGMA query_only = ON');
        try {
            // Nur-Lese-Modus wie im Konsolenbefehl: Schreiben ist ausgeschlossen.
            $this->assertThrows(\PDOException::class, fn () => $pdo->exec("UPDATE document_settings SET updated_at = updated_at"));
            return (new DatabaseVerifier($pdo, dirname(__DIR__, 2) . '/migrations', null, $positions))->run();
        } finally {
            $pdo->exec('PRAGMA query_only = OFF');
        }
    }

    /** @param list<array<string,mixed>> $result @param list<string> $severities @return list<array<string,mixed>> */
    private static function findings(array $result, array $severities): array
    {
        $found = [];
        foreach ($result as $check) {
            foreach ($check['findings'] as $finding) {
                if (in_array($finding['severity'], $severities, true)) {
                    $found[] = $finding + ['check' => $check['check']];
                }
            }
        }
        return $found;
    }

    /** Prüfsumme über alle Tabelleninhalte. */
    private static function snapshot(PDO $pdo): string
    {
        $hash = hash_init('sha256');
        foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            hash_update($hash, $table . serialize($pdo->query('SELECT * FROM "' . $table . '" ORDER BY rowid')->fetchAll(PDO::FETCH_ASSOC)));
        }
        return hash_final($hash);
    }

    /** @param array<string,mixed> $view */
    private static function rootOf(array $view, string $date): string
    {
        foreach ($view['measurements'] as $measurement) {
            if (($measurement['date'] ?? '') === $date) {
                return (string) $measurement['id'];
            }
        }
        throw new \RuntimeException('Aufmaß nicht gefunden.');
    }
}
