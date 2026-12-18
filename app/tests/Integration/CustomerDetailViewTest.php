<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Application;
use App\Application\Bootstrap;
use App\Application\Config;
use App\Application\CustomerProjectService;
use App\Application\OfferPdfService;
use App\Application\OfferService;
use App\Application\OrderService;
use App\Domain\Calculation\PriceCalculator;
use App\Domain\Offer\OfferCalculator;
use App\Domain\Offer\OfferValidator;
use App\Http\Request;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\CustomerProjectRepository;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Infrastructure\Persistence\OfferJsonStore;
use App\Infrastructure\Persistence\OfferRepository;
use App\Infrastructure\Persistence\OrderRepository;
use App\Infrastructure\Persistence\ProjectRepository;
use App\Security\AuthorizationPolicy;
use App\Tests\TestCase;
use PDO;

/**
 * Frühere Kundenlinks (/customers/{id}, /customers/{id}/edit) leiten auf die Kontaktseite; dort
 * Angebote und Aufträge ausschließlich über ihren Kunden, auch wenn mehrere Kunden dasselbe Objekt
 * verwenden. Seit Phase 4.5 keine eigene Kundenseite und keine Kunden-Schreib-API mehr.
 */
final class CustomerDetailViewTest extends TestCase
{
    public function testDetailViewShowsMasterDataContactsAddressesAndOnlyOwnTransactions(): void
    {
        $this->withApplication(function (Application $application, PDO $pdo, string $tmp): void {
            ['customer' => $customer, 'foreign' => $foreign, 'offers' => $offers, 'orders' => $orders] = $this->scenario($pdo, $tmp);
            $this->login('office');

            // Seit Phase 4.2 leitet der bisherige Kundenlink auf die Kontaktseite weiter.
            $redirect = $application->handle($this->get('/customers/' . $customer['id']));
            $contactId = (string) $pdo->query("SELECT contact_id FROM customers WHERE id = " . $pdo->quote($customer['id']))->fetchColumn();
            $this->assertSame([303, '/contacts/' . $contactId], [$redirect->status, $redirect->headers['Location'] ?? null], 'Weiterleitung auf den Kontakt.');
            $response = $application->handle($this->get('/contacts/' . $contactId));
            $this->assertSame(200, $response->status, 'Kontaktdetailansicht erreichbar.');
            $html = $response->body;
            // Kopf, Stammdaten und Aktion „Bearbeiten“.
            foreach (['Kunde 10001', 'Muster Elektro GmbH', 'Organisation', 'Aktive Rolle', 'Werkstraße 12', 'href="tel:0711123"', 'href="mailto:info@muster.test"',
                'https://muster.test', 'DE123456789', 'Nur intern', '/contacts/' . $contactId . '/edit'] as $needle) {
                $this->assertTrue(str_contains($html, $needle), 'Detailansicht enthält: ' . $needle);
            }
            // Anzeige statt Bearbeitung: kein Kundenformular, kein Editor-Skript.
            $this->assertTrue(!str_contains($html, 'customer-detail-form') && !str_contains($html, 'customer-project-detail.js') && !str_contains($html, 'name="companyName"'), 'Detailansicht ist schreibgeschützt.');
            // Ansprechpartner und weitere Adressen.
            $this->assertSame(2, substr_count($html, 'class="contact-relation-row"'));
            foreach (['Erika Muster', 'Bauleitung', 'mailto:erika@muster.test'] as $needle) {
                $this->assertTrue(str_contains($html, $needle), 'Ansprechpartner enthält: ' . $needle);
            }
            $this->assertSame(2, substr_count($html, 'data-address>'), 'Hauptanschrift und Rechnungsadresse.');
            foreach (['Rechnungsadresse · Buchhaltung', 'Rechnungsweg 3'] as $needle) {
                $this->assertTrue(str_contains($html, $needle), 'Adresse enthält: ' . $needle);
            }
            // Eigene Vorgänge mit Objektbezeichnung, keine Vorgänge des Fremdkunden am selben Objekt.
            $this->assertTrue(str_contains($html, '/offers/' . $offers['own']) && str_contains($html, 'Angebot Muster'), 'Eigenes Angebot.');
            $this->assertTrue(str_contains($html, '/orders/' . $orders['own']) && str_contains($html, 'A-100'), 'Eigener Auftrag.');
            $this->assertTrue(str_contains($html, 'Objekt PR-1 · Werk Ehningen'), 'Objektbezeichnung ergänzend.');
            foreach ([$offers['foreign'], $orders['foreign'], 'Angebot Fremd', 'A-200', 'Fremdkunde AG'] as $needle) {
                $this->assertTrue(!str_contains($html, $needle), 'Keine Vorgänge anderer Kunden: ' . $needle);
            }
            $this->assertTrue(!str_contains($html, '1.234') && !str_contains($html, 'netTotal'), 'Keine verkaufsseitigen Werte.');

            // Leerzustände beim Kunden ohne Ansprechpartner, Adressen und Vorgänge.
            $empty = $this->follow($application, '/customers/' . $foreign['id'])->body;
            foreach (['Keine Ansprechpartner zugeordnet.', 'Keine Anschrift hinterlegt.'] as $needle) {
                $this->assertTrue(str_contains($empty, $needle), 'Leerzustand enthält: ' . $needle);
            }
            $this->assertTrue(!str_contains($empty, '/offers/' . $offers['own']) && !str_contains($empty, '/orders/' . $orders['own']), 'Keine fremden Vorgänge im Leerzustand.');
            $this->assertSame(404, $application->handle($this->get('/customers/00000000-0000-4000-8000-000000000000'))->status);

            // Bearbeitung: mit Kontaktzugriff im Kontakteditor (verlustfrei, Versionsprüfung; Review vor 4.4).
            $edit = $application->handle($this->get('/customers/' . $customer['id'] . '/edit'));
            $this->assertSame([303, '/contacts/' . $contactId . '/edit'], [$edit->status, $edit->headers['Location'] ?? null]);
            $this->assertSame(404, $application->handle($this->get('/customers/00000000-0000-4000-8000-000000000000/edit'))->status);

            // Lieferantenname in Bestellungen verlinkt ebenso über die Rollen-ID auf den Kontakt.
            $supplier = self::insertSupplier($pdo, ['supplier_number' => '70001', 'name' => 'Großhandel Link AG']);
            $supplierContact = (string) $pdo->query('SELECT contact_id FROM suppliers WHERE id = ' . $pdo->quote($supplier))->fetchColumn();
            $toSupplier = $application->handle($this->get('/suppliers/' . $supplier));
            $this->assertSame([303, '/contacts/' . $supplierContact], [$toSupplier->status, $toSupplier->headers['Location'] ?? null]);
            $this->assertSame(404, $application->handle($this->get('/suppliers/00000000-0000-4000-8000-000000000000'))->status);
        });
    }

    public function testLegacyCustomerRoutesRedirectOrRejectWithoutWriting(): void
    {
        $this->withApplication(function (Application $application, PDO $pdo, string $tmp): void {
            ['customer' => $customer, 'orderService' => $orderService, 'orders' => $orders] = $this->scenario($pdo, $tmp);

            // Default-Deny-Matrix (Phase 4.5): frühere Kundenrouten unterliegen den Kontaktrechten.
            $this->assertSame(['contacts.read'], AuthorizationPolicy::required($this->get('/customers/x')));
            $this->assertSame(['contacts.read', 'contacts.write'], AuthorizationPolicy::required($this->get('/customers/x/edit')));
            $this->assertSame(['contacts.read', 'contacts.write'], AuthorizationPolicy::required(new Request('PUT', '/api/customers/x', [], [], [], '{}')));
            $this->login('technician');
            foreach (['/customers', '/customers/' . $customer['id'], '/customers/' . $customer['id'] . '/edit'] as $path) {
                $this->assertSame(403, $application->handle($this->get($path))->status, 'Monteur: ' . $path);
            }
            $this->assertSame(403, $application->handle(new Request('PUT', '/api/customers/' . $customer['id'], [], [], ['x-csrf-token' => 'token'], '{}'))->status, 'Monteur: alte Schreib-API.');
            // Aufträge des Kunden weiterhin nur nach OrderVisibility.
            $this->assertSame(1, count($orderService->forCustomer($customer['id'], ['id' => 'u-office', 'role' => 'office'])));
            $this->assertSame([], $orderService->forCustomer($customer['id'], ['id' => 'u-technician', 'role' => 'technician']));

            // Büro: Übersicht leitet auf die Kontaktliste, alte Schreibwege sind entfernt (410) und ändern nichts.
            $this->login('office');
            $list = $application->handle($this->get('/customers'));
            $this->assertSame([303, '/contacts?role=customer'], [$list->status, $list->headers['Location'] ?? null]);
            $vcard = (string) $pdo->query('SELECT k.vcard FROM customers c JOIN contacts k ON k.id = c.contact_id WHERE c.id = ' . $pdo->quote($customer['id']))->fetchColumn();
            $counts = (string) $pdo->query('SELECT (SELECT COUNT(*) FROM customers) || \'/\' || (SELECT COUNT(*) FROM contacts)')->fetchColumn();
            foreach ([['POST', '/api/customers', '{"customerType":"company","companyName":"Neu GmbH"}'], ['PUT', '/api/customers/' . $customer['id'], '{"phone":"0711999"}'],
                ['POST', '/api/customers/' . $customer['id'] . '/copy', '{}'], ['POST', '/api/customers/' . $customer['id'] . '/archive', '{"archived":true}']] as [$method, $path, $body]) {
                $response = $application->handle(new Request($method, $path, [], [], ['x-csrf-token' => 'token'], $body));
                $this->assertSame(410, $response->status, $method . ' ' . $path);
                $this->assertTrue(str_contains($response->body, 'Kontaktverwaltung'), 'Verständlicher Hinweis: ' . $path);
            }
            $this->assertSame($vcard, (string) $pdo->query('SELECT k.vcard FROM customers c JOIN contacts k ON k.id = c.contact_id WHERE c.id = ' . $pdo->quote($customer['id']))->fetchColumn(), 'vCard unverändert.');
            $this->assertSame($counts, (string) $pdo->query('SELECT (SELECT COUNT(*) FROM customers) || \'/\' || (SELECT COUNT(*) FROM contacts)')->fetchColumn(), 'Keine neuen Kunden oder Kontakte.');
            $this->assertSame(1, (int) $pdo->query('SELECT active FROM customers WHERE id = ' . $pdo->quote($customer['id']))->fetchColumn(), 'Rolle nicht beendet.');
            $this->assertTrue(!is_file(dirname(__DIR__, 2) . '/templates/customers/show.php') && !is_file(dirname(__DIR__, 2) . '/templates/customers/edit.php'), 'Alte Kundenseiten entfernt.');
            $this->assertSame(404, $application->handle($this->get('/api/customers'))->status, 'Alte Kundenliste entfernt.');
        });
    }

    /** @return array<string,mixed> */
    private function scenario(PDO $pdo, string $tmp): array
    {
        $service = new CustomerProjectService(new CustomerProjectRepository($pdo), new NumberRangeRepository($pdo));
        $customer = ['id' => self::insertCustomer($pdo, [
            'customer_number' => '10001', 'company_name' => 'Muster Elektro GmbH', 'street' => 'Werkstraße', 'house_number' => '12',
            'postal_code' => '71139', 'city' => 'Ehningen', 'email' => 'info@muster.test', 'phone' => '0711123', 'website' => 'https://muster.test',
            'vat_id' => 'DE123456789', 'notes' => 'Nur intern',
            'addresses' => [['address_type' => 'invoice', 'label' => 'Buchhaltung', 'street' => 'Rechnungsweg', 'house_number' => '3', 'postal_code' => '71139', 'city' => 'Ehningen']],
        ], [['first_name' => 'Erika', 'last_name' => 'Muster', 'function' => 'Bauleitung', 'email' => 'erika@muster.test', 'phone' => '0711124'], ['first_name' => 'Max', 'last_name' => 'Muster']])];
        $foreign = ['id' => self::insertCustomer($pdo, ['customer_number' => '10002', 'company_name' => 'Fremdkunde AG'])];
        $object = $service->createProject(['projectNumber' => 'PR-1', 'name' => 'Werk Ehningen']);

        $validator = new OfferValidator();
        $calculator = new OfferCalculator(new PriceCalculator());
        $offerService = new OfferService($pdo, new ProjectRepository($pdo), new OfferRepository($pdo), new OfferJsonStore($tmp . '/offers', $validator), $calculator,
            new NumberRangeRepository($pdo), new OfferPdfService($pdo, new DocumentSettingsRepository($pdo), $validator, $calculator));
        // Beide Kunden verwenden dasselbe Objekt.
        $offers = ['own' => $offerService->createDraft($object['id'], 'Angebot Muster', $customer['id']), 'foreign' => $offerService->createDraft($object['id'], 'Angebot Fremd', $foreign['id'])];

        $now = '2026-11-01T08:00:00Z';
        $orders = ['own' => 'order-own', 'foreign' => 'order-foreign'];
        $insert = $pdo->prepare("INSERT INTO orders(id,order_number,customer_id,project_id,order_type,title,order_date,status,original_net_total,created_at,updated_at)
            VALUES(:id,:number,:customer,:project,'regie',:title,'2026-11-01','open','1234.00',:now,:now)");
        $insert->execute(['id' => $orders['own'], 'number' => 'A-100', 'customer' => $customer['id'], 'project' => $object['id'], 'title' => 'Regie Muster', 'now' => $now]);
        $insert->execute(['id' => $orders['foreign'], 'number' => 'A-200', 'customer' => $foreign['id'], 'project' => $object['id'], 'title' => 'Regie Fremd', 'now' => $now]);

        $orderService = new OrderService($pdo, new OrderRepository($pdo), new OfferRepository($pdo), $offerService, new NumberRangeRepository($pdo));
        return ['customer' => $customer, 'foreign' => $foreign, 'offers' => $offers, 'orders' => $orders, 'service' => $service, 'orderService' => $orderService];
    }

    private function login(string $role): void
    {
        $_SESSION = ['user' => ['id' => 'u-' . $role, 'username' => $role . '-test', 'displayName' => $role, 'role' => $role, 'sessionVersion' => 1], 'csrf_token' => 'token'];
    }

    /** Folgt einer Weiterleitung (bisherige Kundenlinks → Kontaktseite). */
    private function follow(Application $application, string $path): \App\Http\Response
    {
        $response = $application->handle($this->get($path));
        return isset($response->headers['Location']) ? $application->handle($this->get((string) $response->headers['Location'])) : $response;
    }

    private function get(string $path): Request
    {
        return new Request('GET', $path, [], [], [], '');
    }

    private function withApplication(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-customer-detail-' . bin2hex(random_bytes(6));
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
