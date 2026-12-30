<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Application;
use App\Application\Bootstrap;
use App\Application\Config;
use App\Http\Request;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Tests\TestCase;
use PDO;

/**
 * RC-009: Kopfaktionen der Auftragsseite – direkter Abschluss offener Regieaufträge und „Auftrag löschen“ nur,
 * solange keine Folgedaten bestehen. Ausschließlich temporäre Testdaten.
 */
final class OrderDetailPageTest extends TestCase
{
    public function testOpenRegieOrderOffersDirectCompletionAndHidesDeletionWithFollowUpData(): void
    {
        $this->withApplication(function (Application $application, PDO $pdo): void {
            $customer = self::insertCustomer($pdo, ['customer_number' => '10001', 'company_name' => 'Muster GmbH']);
            $insert = $pdo->prepare("INSERT INTO orders (id, order_number, customer_id, order_type, title, order_date, status, created_at, updated_at)
                VALUES (:id, :number, :customer, :type, 'Regiearbeiten', '2026-11-01', 'open', '2026-11-01T08:00:00Z', '2026-11-01T08:00:00Z')");
            $insert->execute(['id' => 'o-regie', 'number' => 'A-1', 'customer' => $customer, 'type' => 'regie']);
            $pdo->exec("INSERT INTO order_status_history (id, order_id, previous_status, new_status, changed_at, change_kind) VALUES ('h-1', 'o-regie', NULL, 'open', '2026-11-01T08:00:00Z', 'create')");

            $this->login('office');
            $html = $application->handle(new Request('GET', '/orders/o-regie', [], [], [], ''))->body;
            $this->assertTrue(str_contains($html, 'data-next-status="completed"') && str_contains($html, 'data-complete-order'), 'Direkter Abschluss angeboten.');
            $this->assertTrue(str_contains($html, 'data-next-status="in_progress"'), '„In Bearbeitung setzen“ bleibt wählbar.');
            $this->assertTrue(str_contains($html, 'data-delete-order'), 'Ohne Folgedaten löschbar.');

            // Folgedaten (hier ein weiterer Statusverlauf) sperren das Löschen – die Aktion erscheint nicht mehr.
            $pdo->exec("INSERT INTO order_status_history (id, order_id, previous_status, new_status, changed_at, change_kind) VALUES ('h-2', 'o-regie', 'in_progress', 'open', '2026-11-02T08:00:00Z', 'advance')");
            $html = $application->handle(new Request('GET', '/orders/o-regie', [], [], [], ''))->body;
            $this->assertTrue(!str_contains($html, 'data-delete-order'), 'Unzulässige Löschaktion ausgeblendet.');

            // Monteure sehen keine Statusaktionen.
            $this->login('technician');
            $response = $application->handle(new Request('GET', '/orders/o-regie', [], [], [], ''));
            $this->assertTrue(!str_contains($response->body, 'data-next-status'), 'Keine Statusaktionen ohne orders.write.');
        });
    }

    private function login(string $role): void
    {
        $_SESSION = ['user' => ['id' => 'u-' . $role, 'username' => $role . '-test', 'displayName' => $role, 'role' => $role, 'sessionVersion' => 1], 'csrf_token' => 'token'];
    }

    private function withApplication(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-order-page-' . bin2hex(random_bytes(6));
        foreach (['database', 'offers', 'documents', 'backups'] as $directory) {
            mkdir($tmp . '/' . $directory, 0770, true);
        }
        try {
            $config = new Config($tmp . '/database/app.sqlite', $tmp . '/offers', $tmp . '/documents', 'calight_test', false, 'Europe/Berlin', '', $tmp . '/backups');
            $pdo = ConnectionFactory::create($config->databasePath);
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            foreach (['technician', 'office'] as $role) {
                $pdo->prepare("INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES(:id,:name,'hash',:name,:role,1,'2026-11-01T00:00:00Z','2026-11-01T00:00:00Z')")
                    ->execute(['id' => 'u-' . $role, 'name' => $role . '-test', 'role' => $role]);
            }
            $test((new Bootstrap($config, $pdo))->application(dirname(__DIR__, 2)), $pdo);
        } finally {
            $_SESSION = [];
            $pdo = null;
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($tmp);
        }
    }
}
