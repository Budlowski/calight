<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Tests\TestCase;
use PDO;
use PDOException;

/**
 * Migration 0065 (Phase 5.1): Der frühere Status „Abgerechnet“ wird zu „Abgeschlossen“ +
 * kaufmännischer Abschluss „Altbestand“. Statusverlauf, Beschreibungen und Nachweise bleiben
 * unverändert; Benutzer/Zeitpunkt aus dem Verlauf, sonst ausdrücklich markierter Ersatzzeitpunkt.
 * Datenbank-Trigger sichern Konsistenz und Sperren. Nur temporäre Datenbanken.
 */
final class OrderBillingMigrationTest extends TestCase
{
    public function testLegacyInvoicedOrdersAreMigratedWithoutInventingData(): void
    {
        $this->withLegacyDatabase(function (PDO $pdo, callable $finish): void {
            $pdo->exec("INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES('u1','buero','h','Büro','office',1,'2026-01-01T00:00:00Z','2026-01-01T00:00:00Z')");
            self::insertCustomer($pdo, ['id' => 'k', 'customer_number' => 'K1', 'customer_type' => 'company', 'company_name' => 'Kunde']);
            foreach (['A' => 'invoiced', 'B' => 'invoiced', 'C' => 'completed', 'D' => 'open', 'E' => 'in_progress'] as $id => $status) {
                $pdo->prepare("INSERT INTO orders(id,order_number,customer_id,order_type,title,order_date,status,created_at,updated_at,description)
                    VALUES(:id,:number,'k','regie','Montage','2026-01-01',:status,'2026-01-01T00:00:00Z',:updated,'RE-4711 bezahlt')")
                    ->execute(['id' => $id, 'number' => 'AU-' . $id, 'status' => $status, 'updated' => '2026-02-0' . (ord($id) - 64) . 'T00:00:00Z']);
            }
            $pdo->exec("INSERT INTO order_status_history(id,order_id,previous_status,new_status,changed_at,change_kind) VALUES('h0','A',NULL,'open','2026-01-01T00:00:00Z','create')");
            $pdo->exec("INSERT INTO order_status_history(id,order_id,previous_status,new_status,changed_at,changed_by_user_id,change_kind) VALUES('h1','A','completed','invoiced','2026-01-20T10:00:00Z','u1','advance')");
            $historyBefore = $pdo->query('SELECT * FROM order_status_history ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
            $ordersBefore = $pdo->query('SELECT id, updated_at, description, title FROM orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);

            $finish();

            $orders = $pdo->query('SELECT id, status, billing_closure_kind, billing_closed_at, billing_closed_by_user_id FROM orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
            $this->assertSame([
                ['id' => 'A', 'status' => 'completed', 'billing_closure_kind' => 'legacy', 'billing_closed_at' => '2026-01-20T10:00:00Z', 'billing_closed_by_user_id' => 'u1'],
                ['id' => 'B', 'status' => 'completed', 'billing_closure_kind' => 'legacy', 'billing_closed_at' => '2026-02-02T00:00:00Z', 'billing_closed_by_user_id' => null],
                ['id' => 'C', 'status' => 'completed', 'billing_closure_kind' => null, 'billing_closed_at' => null, 'billing_closed_by_user_id' => null],
                ['id' => 'D', 'status' => 'open', 'billing_closure_kind' => null, 'billing_closed_at' => null, 'billing_closed_by_user_id' => null],
                ['id' => 'E', 'status' => 'in_progress', 'billing_closure_kind' => null, 'billing_closed_at' => null, 'billing_closed_by_user_id' => null],
            ], $orders, 'Alle Status korrekt übernommen; kein Status „Abgerechnet“ mehr.');
            $history = $pdo->query('SELECT order_id, action, closure_kind, changed_by_user_id, changed_at, changed_at_estimated, source_status_history_id FROM order_billing_history ORDER BY order_id')->fetchAll(PDO::FETCH_ASSOC);
            $this->assertSame([
                ['order_id' => 'A', 'action' => 'migrate', 'closure_kind' => 'legacy', 'changed_by_user_id' => 'u1', 'changed_at' => '2026-01-20T10:00:00Z', 'changed_at_estimated' => 0, 'source_status_history_id' => 'h1'],
                ['order_id' => 'B', 'action' => 'migrate', 'closure_kind' => 'legacy', 'changed_by_user_id' => null, 'changed_at' => '2026-02-02T00:00:00Z', 'changed_at_estimated' => 1, 'source_status_history_id' => null],
            ], array_map(static fn (array $row): array => array_replace($row, ['changed_at_estimated' => (int) $row['changed_at_estimated']]), $history), 'Historischer Benutzer/Zeitpunkt übernommen, Ersatzzeitpunkt markiert.');
            $this->assertSame($historyBefore, $pdo->query('SELECT * FROM order_status_history ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'Statusverlauf unverändert.');
            $this->assertSame($ordersBefore, $pdo->query('SELECT id, updated_at, description, title FROM orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'Beschreibungen und Änderungszeit unverändert.');
            $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM work_reports')->fetchColumn(), 'Keine Rapporte erfunden.');
            $this->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll(), 'Fremdschlüssel konsistent.');

            // Integrität: kein neues „Abgerechnet“, keine inkonsistenten oder erfundenen Altbestands-Abschlüsse.
            $blocked = [
                "UPDATE orders SET status = 'invoiced' WHERE id = 'C'",
                "INSERT INTO orders(id,order_number,customer_id,order_type,title,order_date,status,created_at,updated_at) VALUES('X','AU-X','k','regie','T','2026-01-01','invoiced','x','x')",
                "INSERT INTO orders(id,order_number,customer_id,order_type,title,order_date,status,created_at,updated_at,billing_closed_at,billing_closure_kind) VALUES('Y','AU-Y','k','regie','T','2026-01-01','completed','x','x','x','complete')",
                "UPDATE orders SET status = 'in_progress' WHERE id = 'A'",
                "UPDATE orders SET billing_closure_kind = 'legacy', billing_closed_at = 'x' WHERE id = 'C'",
                "UPDATE orders SET billing_closure_kind = 'complete' WHERE id = 'C'",
                "UPDATE orders SET billing_closure_kind = 'complete', billing_closed_at = 'x', billing_closed_by_user_id = 'u1' WHERE id = 'D'",
                "UPDATE order_billing_history SET reason = 'x'",
                "DELETE FROM order_billing_history",
                "INSERT INTO order_billing_history(id,order_id,action,closure_kind,reason,changed_at) VALUES('r1','A','reopen','legacy','','x')",
                "INSERT INTO measurements(id,order_id,title,measurement_date,created_by_user_id,created_at,updated_at) VALUES('m','A','t','2026-01-01','u1','x','x')",
                "INSERT INTO material_requests(id,customer_id,order_id,description,created_by_user_id,created_at,updated_at) VALUES('r','k','A','x','u1','x','x')",
                "INSERT INTO work_reports(id,customer_id,order_id,work_date,created_by_user_id,created_at,updated_at) VALUES('w','k','A','2026-01-01','u1','x','x')",
            ];
            foreach ($blocked as $sql) {
                $this->assertThrows(PDOException::class, fn () => $pdo->exec($sql), $sql);
            }
            // Erlaubter Weg: Abschluss, Wiedereröffnung, operative Rücknahme.
            $pdo->exec("UPDATE orders SET billing_closure_kind = 'complete', billing_closed_at = 't', billing_closed_by_user_id = 'u1' WHERE id = 'C'");
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE orders SET status = 'in_progress' WHERE id = 'C'"), 'Rücknahme erst nach Wiederöffnen.');
            $pdo->exec("UPDATE orders SET billing_closure_kind = NULL, billing_closed_at = NULL, billing_closed_by_user_id = NULL WHERE id = 'C'");
            $pdo->exec("UPDATE orders SET status = 'in_progress' WHERE id = 'C'");
            $this->assertSame('in_progress', $pdo->query("SELECT status FROM orders WHERE id = 'C'")->fetchColumn());
        });
    }

    /** Migrationen bis 0064 anwenden, Altdaten anlegen lassen, dann 0065 ausführen. */
    private function withLegacyDatabase(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-billing-migration-' . bin2hex(random_bytes(6));
        mkdir($tmp . '/legacy', 0770, true);
        $source = dirname(__DIR__, 2) . '/migrations';
        $pdo = null;
        try {
            foreach (glob($source . '/*.sql') ?: [] as $file) {
                if (basename($file) < '0065') {
                    copy($file, $tmp . '/legacy/' . basename($file));
                }
            }
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, $tmp . '/legacy'))->migrate();
            $applied = null;
            $test($pdo, function () use ($pdo, $source, &$applied): void {
                $applied = (new Migrator($pdo, $source))->migrate();
            });
            $this->assertTrue(in_array('0065_order_billing_closure', (array) $applied, true), 'Migration 0065 angewendet.');
        } finally {
            $pdo = null;
            foreach (glob($tmp . '/legacy/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($tmp . '/legacy');
            foreach (glob($tmp . '/*') ?: [] as $file) {
                is_file($file) && unlink($file);
            }
            rmdir($tmp);
        }
    }
}
