<?php

declare(strict_types=1);

namespace App\Tests\Integration;

require_once __DIR__ . '/MeasurementPractice.php';

use App\Application\Application;
use App\Application\Bootstrap;
use App\Application\Config;
use App\Http\Request;
use App\Security\AuthorizationPolicy;
use App\Security\RolePermissions;
use App\Tests\TestCase;
use PDO;

/**
 * TEST-003 / FUNC-015 / SEC-001 (Phase 5.9.4): Datensatzrechte über alle Routen und Rollen mit echten IDs.
 *
 * Jede GET-Route, die die Rollenregel einem Monteur erlaubt, wird mit den IDs eines fremden (nicht zugewiesenen)
 * Auftrags und seiner Vorgänge aufgerufen: Kein Ergebnis darf Nummern oder Bezeichnungen dieser Vorgänge enthalten.
 * Nach der Zuweisung sieht der Monteur den Auftrag, aber auf keiner Route Verkaufswerte. Deaktivierte Benutzer
 * werden sofort abgewiesen. Ergänzt RouteAuthorizationTest (Regel je Route) um die Datensatzebene.
 */
final class PermissionMatrixTest extends TestCase
{
    use MeasurementPractice;

    public function testTechniciansSeeNoForeignRecordsAndNoCommercialValuesOnAnyRoute(): void
    {
        $this->withPractice(function (array $env): void {
            $pdo = $env['pdo'];
            // Standardregel: Monteure sehen nur zugewiesene, freigegebene Aufträge.
            $pdo->exec("DELETE FROM operational_settings WHERE setting_key = 'orders.technician_visibility'");
            $report = $this->submittedReport($env);
            $order = $pdo->query('SELECT order_number, title, original_net_total FROM orders WHERE id = ' . $pdo->quote($env['orderId']))->fetch(PDO::FETCH_ASSOC);
            $measurement = $pdo->query("SELECT id, measurement_number, net_total FROM measurements WHERE status = 'completed' AND order_id = " . $pdo->quote($env['orderId']) . ' LIMIT 1')->fetch(PDO::FETCH_ASSOC);
            $billing = (string) ($pdo->query('SELECT id FROM billings WHERE order_id = ' . $pdo->quote($env['orderId']) . ' LIMIT 1')->fetchColumn() ?: 'test-id');
            $ids = ['orders' => $env['orderId'], 'measurements' => (string) $measurement['id'], 'work-reports' => (string) $report['id'], 'billings' => $billing];
            // Erstes Wort der Bezeichnung (ASCII, unabhängig von JSON- bzw. HTML-Kodierung der Umlaute).
            $foreign = [(string) $order['order_number'], explode(' ', (string) $order['title'])[0], (string) $measurement['measurement_number'], (string) $report['reportNumber']];

            $this->withApplication($pdo, function (Application $application) use ($env, $ids, $foreign, $order, $measurement, $pdo): void {
                $technician = $env['technician'];
                $this->login($technician);
                $checked = 0;
                foreach ($this->technicianRoutes($application) as $pattern) {
                    $response = $application->handle(new Request('GET', self::path($pattern, $ids), [], [], [], ''));
                    $checked++;
                    if ($response->status !== 200) {
                        continue;
                    }
                    foreach ($foreign as $marker) {
                        $this->assertTrue(!str_contains($response->body, $marker), 'Fremder Vorgang sichtbar über GET ' . $pattern . ' (' . $marker . ')');
                    }
                }
                $this->assertTrue($checked > 20, 'Routen des Monteurs geprüft: ' . $checked);

                // Zugewiesen: Auftrag sichtbar, aber auf keiner Route Verkaufswerte.
                $employee = \App\Support\Uuid::v4();
                $pdo->prepare("INSERT INTO employees (id, user_id, display_name, hourly_cost_rate, active, created_at, updated_at) VALUES (:id, :user, 'Monteur Test', '40.0000', 1, '2026-12-01T08:00:00Z', '2026-12-01T08:00:00Z')")
                    ->execute(['id' => $employee, 'user' => $technician['id']]);
                $pdo->prepare("INSERT INTO order_employees (order_id, employee_id, assigned_at) VALUES (:order, :employee, '2026-12-01T08:00:00Z')")->execute(['order' => $env['orderId'], 'employee' => $employee]);
                // Sichtbar sind nur freigegebene (nicht offene) Aufträge; Detailseite ist /orders/{id}.
                if ((string) ($env['orders']->detail($env['orderId'])['status'] ?? '') === 'open') {
                    $env['orders']->changeStatus($env['orderId'], 'open', 'in_progress');
                }
                $visible = $application->handle(new Request('GET', '/orders/' . $env['orderId'], [], [], [], ''));
                $this->assertSame(200, $visible->status, 'Zugewiesener Auftrag ist sichtbar.');
                $commercial = array_values(array_filter([(string) $order['original_net_total'], (string) $measurement['net_total']],
                    static fn (string $value): bool => strlen($value) >= 6 && $value !== '0.00'));
                $german = array_map(static fn (string $value): string => number_format((float) $value, 2, ',', '.'), $commercial);
                foreach ($this->technicianRoutes($application) as $pattern) {
                    $response = $application->handle(new Request('GET', self::path($pattern, $ids), [], [], [], ''));
                    if ($response->status !== 200) {
                        continue;
                    }
                    foreach ([...$commercial, ...$german] as $value) {
                        $this->assertTrue(!str_contains($response->body, $value), 'Verkaufswert für Monteur sichtbar über GET ' . $pattern . ' (' . $value . ')');
                    }
                }

                // Deaktivierter Benutzer: sofort abgewiesen, auch mit bestehender Sitzung.
                $pdo->prepare('UPDATE users SET active = 0 WHERE id = :id')->execute(['id' => $technician['id']]);
                $this->assertSame(401, $application->handle(new Request('GET', '/api/orders', [], [], [], ''))->status, 'Deaktivierter Benutzer.');
                $_SESSION = [];
            });
        });
    }

    public function testOfficeAndTechnicianNeverReachAdministrationAndTechniciansNoCostsOrCommercialRoutes(): void
    {
        $this->withPractice(function (array $env): void {
            $this->withApplication($env['pdo'], function (Application $application): void {
                foreach ($application->routes() as $route) {
                    $required = AuthorizationPolicy::required(new Request($route['method'], self::path($route['pattern'], []), [], [], [], ''));
                    $technician = self::allowed('technician', $required);
                    foreach (['commercial.read', 'billing.read', 'billing.write', 'costs.read', 'purchases.read', 'master_data.read', 'settings.manage', 'employees.manage', 'timesheet.manage'] as $permission) {
                        if (in_array($permission, $required, true)) {
                            $this->assertTrue(!$technician, 'Monteur erreicht ' . $permission . ': ' . $route['method'] . ' ' . $route['pattern']);
                        }
                    }
                    foreach (['users.manage', 'system.purge', 'operations.manage', 'contact_books.manage'] as $permission) {
                        if (in_array($permission, $required, true)) {
                            $this->assertTrue(!self::allowed('office', $required) && !$technician, 'Nur Administratoren: ' . $route['method'] . ' ' . $route['pattern']);
                        }
                    }
                }
            });
        });
    }

    /** @return list<string> GET-Routen, die die Rollenregel einem Monteur erlaubt */
    private function technicianRoutes(Application $application): array
    {
        $routes = [];
        foreach ($application->routes() as $route) {
            if ($route['method'] !== 'GET') {
                continue;
            }
            $required = AuthorizationPolicy::required(new Request('GET', self::path($route['pattern'], []), [], [], [], ''));
            if ($required !== [] && $required !== [AuthorizationPolicy::UNREGISTERED] && self::allowed('technician', $required)) {
                $routes[] = $route['pattern'];
            }
        }
        return array_values(array_unique($routes));
    }

    /** Platzhalter durch die ID des Vorgangs ersetzen, dessen Bereich vor dem Platzhalter steht. @param array<string,string> $ids */
    private static function path(string $pattern, array $ids): string
    {
        return (string) preg_replace_callback('#([a-z-]+)/\{[^}]+\}#', static fn (array $match): string => $match[1] . '/' . ($ids[$match[1]] ?? 'test-id'), $pattern);
    }

    /** @param list<string> $required */
    private static function allowed(string $role, array $required): bool
    {
        foreach ($required as $permission) {
            if (!RolePermissions::allows($role, $permission)) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string,mixed> $user */
    private function login(array $user): void
    {
        $_SESSION = ['user' => ['id' => $user['id'], 'username' => 'technician', 'displayName' => 'Monteur', 'role' => $user['role'], 'sessionVersion' => 1], 'csrf_token' => 'token'];
    }

    /** Vom Büro eingereichter Rapport am Praxisauftrag. @param array<string,mixed> $env @return array<string,mixed> */
    private function submittedReport(array $env): array
    {
        $service = $env['reports'];
        $draft = $service->create(['orderId' => $env['orderId'], 'workDate' => '2026-12-18'], $env['office']);
        $draft = $service->update($draft['id'], ['version' => $draft['version'], 'workDate' => '2026-12-18', 'workDateTo' => '', 'contactPerson' => '',
            'description' => 'Fremde Arbeiten', 'notes' => '', 'labor' => [['workerName' => 'Aushilfe', 'hours' => '1']], 'materials' => []], $env['office']);
        return $service->submit($draft['id'], ['version' => $draft['version']], $env['office']);
    }

    /** Anwendung (alle Controller) auf der Datenbank des Praxisfalls. @param callable(Application):void $test */
    private function withApplication(PDO $pdo, callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-permissions-' . bin2hex(random_bytes(6));
        foreach (['offers', 'documents', 'templates', 'backups'] as $directory) {
            mkdir($tmp . '/' . $directory, 0770, true);
        }
        try {
            $config = new Config($tmp . '/unused.sqlite', $tmp . '/offers', $tmp . '/documents', $tmp . '/templates', 'calight_test', false, 'Europe/Berlin', '', $tmp . '/backups');
            $test((new Bootstrap($config, $pdo))->application(dirname(__DIR__, 2)));
        } finally {
            $_SESSION = [];
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($tmp);
        }
    }
}
