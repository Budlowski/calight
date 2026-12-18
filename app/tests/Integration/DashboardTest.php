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
 * Übersicht (Dashboard): Kennzahlen aus den Modullisten (neueste Angebotsrevision, Nachträge getrennt,
 * Regieaufträge ohne Summe gezählt statt summiert), überfällige Lieferungen, Rollen ohne kaufmännische
 * Werte und deaktivierte Module.
 */
final class DashboardTest extends TestCase
{
    public function testOfficeSeesCorrectKpisAndAttention(): void
    {
        $this->withApplication(function (Application $application, PDO $pdo): void {
            $this->scenario($pdo);
            $this->login('office');
            $response = $application->handle($this->get('/dashboard'));
            $this->assertSame(200, $response->status, 'Übersicht erreichbar.');
            $html = $response->body;

            // Angebote: nur die neueste abgegebene Revision (700,00 statt 500,00 + 700,00), Nachtrag nicht im Volumen.
            $this->assertTrue(str_contains($html, 'Angebote in Entscheidung'), 'Kennzahl Angebote.');
            $this->assertTrue(str_contains($html, '700,00 €'), 'Angebotsvolumen aus neuester Revision.');
            $this->assertTrue(!str_contains($html, '1.200,00 €') && !str_contains($html, '1.000,00 €'), 'Keine Doppelzählung von Revisionen oder Nachträgen.');
            $this->assertTrue(str_contains($html, '1 Nachtrag wartet auf Annahme'), 'Nachtrag getrennt ausgewiesen.');

            // Abzurechnen: Summe nur aus vereinbarter Auftragssumme, Regieauftrag ohne Summe gezählt.
            $this->assertTrue(str_contains($html, '2.500,00 €'), 'Summe abgeschlossener Aufträge.');
            $this->assertTrue(str_contains($html, '1 Regieauftrag ohne vereinbarte Summe'), 'Regieauftrag ohne Summe gezählt.');
            $this->assertTrue(str_contains($html, '2 Aufträge sind abgeschlossen, aber nicht abgerechnet'), 'Handlungsbedarf Abrechnung.');

            // Überfällige Lieferung als kritischer Handlungsbedarf, gelieferte Bestellung nicht.
            $this->assertTrue(str_contains($html, '1 Lieferung ist überfällig'), 'Überfällige Lieferung.');
            $this->assertTrue(str_contains($html, 'level-critical'), 'Kritische Stufe.');
            $this->assertTrue(str_contains($html, 'Lieferung überfällig') && str_contains($html, 'BE-LATE'), 'Überfällige Bestellung in der Vorschau.');
            $this->assertTrue(!str_contains($html, 'BE-DONE'), 'Gelieferte Bestellung nicht offen.');

            // Schnellaktionen und zuletzt Geändertes.
            foreach (['/offers?new=1', '/orders?new=1', 'Zuletzt geändert', 'Offene Vorgänge'] as $needle) {
                $this->assertTrue(str_contains($html, $needle), 'Übersicht enthält: ' . $needle);
            }
        });
    }

    public function testTechnicianSeesNoCommercialData(): void
    {
        $this->withApplication(function (Application $application, PDO $pdo): void {
            $this->scenario($pdo);
            $this->login('technician');
            $response = $application->handle($this->get('/dashboard'));
            $this->assertSame(200, $response->status, 'Übersicht für Monteure erreichbar.');
            $html = $response->body;
            foreach (['€', 'Angebote in Entscheidung', 'Abzurechnen', 'Angebot anlegen', 'Regieauftrag anlegen', 'AN-1', 'BE-LATE', '/offers/'] as $needle) {
                $this->assertTrue(!str_contains($html, $needle), 'Monteur sieht nicht: ' . $needle);
            }
        });
    }

    public function testDisabledModulesDisappear(): void
    {
        $this->withApplication(function (Application $application, PDO $pdo): void {
            $this->scenario($pdo);
            $this->login('office');
            $html = $application->handle($this->get('/dashboard'))->body;
            foreach (['Bestellungen unterwegs', 'Lieferung ist überfällig', 'BE-LATE', 'Meine Woche', 'Zeit erfassen'] as $needle) {
                $this->assertTrue(!str_contains($html, $needle), 'Deaktiviertes Modul ausgeblendet: ' . $needle);
            }
            $this->assertTrue(str_contains($html, 'Angebote in Entscheidung'), 'Aktive Module bleiben sichtbar.');
        }, ['procurement' => '0', 'work_tracking' => '0']);
    }

    public function testEmptyInstallationShowsPositiveEmptyState(): void
    {
        $this->withApplication(function (Application $application): void {
            $this->login('office');
            $response = $application->handle($this->get('/dashboard'));
            $this->assertSame(200, $response->status);
            $this->assertTrue(str_contains($response->body, 'Kein Handlungsbedarf'), 'Positiver Leerzustand.');
            $this->assertTrue(!str_contains($response->body, 'Offene Vorgänge'), 'Keine leeren Vorgangslisten.');
        });
    }

    private function scenario(PDO $pdo): void
    {
        $now = '2026-11-01T08:00:00Z';
        $customer = self::insertCustomer($pdo, ['customer_number' => '10001', 'company_name' => 'Muster Elektro GmbH']);
        $offer = $pdo->prepare("INSERT INTO offers(id,customer_id,storage_key,offer_number,status,draft_relative_path,draft_etag,revision_root_id,revision_number,document_type,list_title,list_net_total,list_etag,submitted_at,created_at,updated_at)
            VALUES(:id,:customer,:id,:number,'submitted',:path,'etag',:root,:revision,:type,:title,:net,'etag',:now,:now,:now)");
        // Angebot mit zwei abgegebenen Revisionen: nur die neueste zählt.
        $offer->execute(['id' => 'offer-r0', 'customer' => $customer, 'number' => 'AN-1', 'path' => 'r0.json', 'root' => 'offer-r0', 'revision' => 0, 'type' => 'offer', 'title' => 'Angebot alt', 'net' => '500.00', 'now' => $now]);
        $offer->execute(['id' => 'offer-r1', 'customer' => $customer, 'number' => 'AN-1-1', 'path' => 'r1.json', 'root' => 'offer-r0', 'revision' => 1, 'type' => 'offer', 'title' => 'Angebot neu', 'net' => '700.00', 'now' => $now]);
        // Abgegebener Nachtrag: eigene Zeile im Handlungsbedarf, nicht im Angebotsvolumen.
        $offer->execute(['id' => 'offer-co', 'customer' => $customer, 'number' => 'NT-1', 'path' => 'co.json', 'root' => 'offer-co', 'revision' => 0, 'type' => 'change_order', 'title' => 'Nachtrag', 'net' => '300.00', 'now' => $now]);

        $order = $pdo->prepare("INSERT INTO orders(id,order_number,customer_id,order_type,title,order_date,status,original_net_total,created_at,updated_at)
            VALUES(:id,:number,:customer,:type,:title,'2026-11-01',:status,:net,:now,:now)");
        $order->execute(['id' => 'order-sum', 'number' => 'A-1', 'customer' => $customer, 'type' => 'regie', 'title' => 'Mit Summe', 'status' => 'completed', 'net' => '2500.00', 'now' => $now]);
        $order->execute(['id' => 'order-regie', 'number' => 'A-2', 'customer' => $customer, 'type' => 'regie', 'title' => 'Regie ohne Summe', 'status' => 'completed', 'net' => null, 'now' => $now]);
        $order->execute(['id' => 'order-run', 'number' => 'A-3', 'customer' => $customer, 'type' => 'regie', 'title' => 'Laufend', 'status' => 'in_progress', 'net' => null, 'now' => $now]);

        $supplier = self::insertSupplier($pdo, ['supplier_number' => '7', 'name' => 'Großhandel', 'active' => 1]);
        $purchase = $pdo->prepare("INSERT INTO purchase_orders(id,order_number,origin,status,delivery_status,expected_delivery_date,supplier_id,created_by_user_id,created_at,updated_at)
            VALUES(:id,:number,'external','ordered',:delivery,:expected,:supplier,'u-office',:now,:now)");
        $purchase->execute(['id' => 'po-late', 'number' => 'BE-LATE', 'delivery' => 'pending', 'expected' => '2020-01-01', 'supplier' => $supplier, 'now' => $now]);
        $purchase->execute(['id' => 'po-done', 'number' => 'BE-DONE', 'delivery' => 'delivered', 'expected' => '2020-01-01', 'supplier' => $supplier, 'now' => $now]);
    }

    private function login(string $role): void
    {
        $_SESSION = ['user' => ['id' => 'u-' . $role, 'username' => $role . '-test', 'displayName' => $role, 'role' => $role, 'sessionVersion' => 1], 'csrf_token' => 'token'];
    }

    private function get(string $path): Request
    {
        return new Request('GET', $path, [], [], [], '');
    }

    /** @param array<string,string> $modules Modulschalter vor dem Start (`modules.<schlüssel>`). */
    private function withApplication(callable $test, array $modules = []): void
    {
        $tmp = sys_get_temp_dir() . '/calight-dashboard-' . bin2hex(random_bytes(6));
        foreach (['database', 'offers', 'documents', 'templates', 'backups'] as $directory) {
            mkdir($tmp . '/' . $directory, 0770, true);
        }
        try {
            $config = new Config($tmp . '/database/app.sqlite', $tmp . '/offers', $tmp . '/documents', $tmp . '/templates', 'calight_test', false, 'Europe/Berlin', '', $tmp . '/backups');
            $pdo = ConnectionFactory::create($config->databasePath);
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            foreach (['technician', 'office'] as $role) {
                $pdo->prepare("INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES(:id,:name,'hash',:name,:role,1,'2026-11-01T00:00:00Z','2026-11-01T00:00:00Z')")
                    ->execute(['id' => 'u-' . $role, 'name' => $role . '-test', 'role' => $role]);
            }
            foreach ($modules as $module => $value) {
                $pdo->prepare("INSERT OR REPLACE INTO operational_settings(setting_key,setting_value,updated_at) VALUES(:key,:value,'2026-11-01T00:00:00Z')")
                    ->execute(['key' => 'modules.' . $module, 'value' => $value]);
            }
            $test((new Bootstrap($config, $pdo))->application(dirname(__DIR__, 2)), $pdo, $tmp);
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
