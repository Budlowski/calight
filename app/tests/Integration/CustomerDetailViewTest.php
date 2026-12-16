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
use App\View\View;
use PDO;

/**
 * Kundendetailansicht (/customers/{id}) getrennt von der Bearbeitung (/customers/{id}/edit),
 * Aufbau wie die Objektübersicht. Angebote und Aufträge ausschließlich über ihren Kunden,
 * auch wenn mehrere Kunden dasselbe Objekt verwenden.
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

            // Bearbeitung: bestehendes Formular mit Rückweg zur Detailansicht.
            $edit = $application->handle($this->get('/customers/' . $customer['id'] . '/edit'));
            $this->assertSame(200, $edit->status);
            foreach (['customer-detail-form', 'customer-project-detail.js', 'data-return-url="/customers/' . $customer['id'] . '"', 'data-cancel', 'data-copy', 'data-archive', 'data-add-contact', 'data-add-address'] as $needle) {
                $this->assertTrue(str_contains($edit->body, $needle), 'Bearbeitungsseite enthält: ' . $needle);
            }
            $this->assertSame(404, $application->handle($this->get('/customers/00000000-0000-4000-8000-000000000000/edit'))->status);
        });
    }

    public function testPermissionsSavingAndExistingCustomerFunctionsRemain(): void
    {
        $this->withApplication(function (Application $application, PDO $pdo, string $tmp): void {
            ['customer' => $customer, 'service' => $service, 'orderService' => $orderService, 'orders' => $orders] = $this->scenario($pdo, $tmp);

            // Default-Deny-Matrix: Detail nur lesen, Bearbeitungsseite und Änderungen nur mit Schreibrecht.
            $this->assertSame(['customers.read'], AuthorizationPolicy::required($this->get('/customers/x')));
            $this->assertSame(['customers.read', 'customers.write'], AuthorizationPolicy::required($this->get('/customers/x/edit')));
            $this->assertSame(['customers.write'], AuthorizationPolicy::required(new Request('PUT', '/api/customers/x', [], [], [], '{}')));
            $this->login('technician');
            foreach (['/customers/' . $customer['id'], '/customers/' . $customer['id'] . '/edit'] as $path) {
                $this->assertSame(403, $application->handle($this->get($path))->status, 'Monteur: ' . $path);
            }

            // Ohne Schreib-, Angebots- und Kundenrechte (Rolle technician) zeigt die Ansicht weder „Bearbeiten“
            // noch Angebote; Aufträge nur nach OrderVisibility (hier keiner sichtbar).
            $html = (new View(dirname(__DIR__, 2) . '/templates'))->render('customers/show', [
                'customer' => $service->customer($customer['id']), 'offers' => [],
                'orders' => $orderService->forCustomer($customer['id'], ['id' => 'u-technician', 'role' => 'technician']),
            ])->body;
            $this->assertTrue(!str_contains($html, '/edit"') && !str_contains($html, '<h2>Angebote</h2>'), 'Keine Bearbeitung und keine Angebote ohne Rechte.');
            $this->assertTrue(str_contains($html, 'Noch keine Aufträge für diesen Kunden.') && !str_contains($html, '/orders/' . $orders['own']), 'Aufträge nur nach OrderVisibility.');
            $this->assertSame(1, count($orderService->forCustomer($customer['id'], ['id' => 'u-office', 'role' => 'office'])));
            $this->assertSame([], $orderService->forCustomer($customer['id'], ['id' => 'u-technician', 'role' => 'technician']));

            // Speichern über die bestehende API (Validierung und Speicherlogik unverändert).
            $this->login('office');
            $data = $service->customer($customer['id']);
            $data['phone'] = '0711999';
            $data['contacts'][] = ['firstName' => 'Neu', 'lastName' => 'Kontakt', 'email' => 'neu@muster.test'];
            $data['addresses'][] = ['addressType' => 'site', 'label' => 'Halle 2', 'street' => 'Baustellenweg', 'houseNumber' => '8', 'postalCode' => '54321', 'city' => 'Bauort'];
            $saved = $application->handle(new Request('PUT', '/api/customers/' . $customer['id'], [], [], ['x-csrf-token' => 'token'], json_encode($data, JSON_THROW_ON_ERROR)));
            $this->assertSame(200, $saved->status, 'Speichern: ' . $saved->body);
            $html = $this->follow($application, '/customers/' . $customer['id'])->body;
            $this->assertTrue(str_contains($html, '0711999') && str_contains($html, 'Neu Kontakt') && str_contains($html, 'Baustelle · Halle 2'), 'Gespeicherte Daten in der Detailansicht.');
            $this->assertSame(3, substr_count($html, 'class="contact-relation-row"'));
            $invalid = $data;
            $invalid['companyName'] = '';
            $this->assertSame(422, $application->handle(new Request('PUT', '/api/customers/' . $customer['id'], [], [], ['x-csrf-token' => 'token'], json_encode($invalid, JSON_THROW_ON_ERROR)))->status, 'Validierung unverändert.');
            // Abbrechen speichert nichts: ohne PUT bleibt der gespeicherte Stand.
            $this->assertSame('0711999', $service->customer($customer['id'])['phone']);

            // Kopieren und Archivieren bleiben erhalten.
            $copy = $application->handle(new Request('POST', '/api/customers/' . $customer['id'] . '/copy', [], [], ['x-csrf-token' => 'token'], '{}'));
            $this->assertSame(201, $copy->status);
            $copyId = json_decode($copy->body, true, flags: JSON_THROW_ON_ERROR)['data']['id'];
            $this->assertSame(200, $application->handle($this->get('/customers/' . $copyId . '/edit'))->status, 'Kopie öffnet im Formular.');
            $archived = $application->handle(new Request('POST', '/api/customers/' . $customer['id'] . '/archive', [], [], ['x-csrf-token' => 'token'], '{"archived":true}'));
            $this->assertSame(200, $archived->status);
            $this->assertTrue(str_contains($this->follow($application, '/customers/' . $customer['id'])->body, 'Kunde 10001 · beendet'), 'Archivieren beendet die Kundenrolle.');
        });
    }

    /** @return array<string,mixed> */
    private function scenario(PDO $pdo, string $tmp): array
    {
        $service = new CustomerProjectService(new CustomerProjectRepository($pdo), new NumberRangeRepository($pdo));
        $customer = $service->createCustomer([
            'customerNumber' => '10001', 'customerType' => 'company', 'companyName' => 'Muster Elektro GmbH', 'street' => 'Werkstraße', 'houseNumber' => '12',
            'postalCode' => '71139', 'city' => 'Ehningen', 'email' => 'info@muster.test', 'phone' => '0711123', 'website' => 'https://muster.test',
            'vatId' => 'DE123456789', 'notes' => 'Nur intern',
            'contacts' => [['firstName' => 'Erika', 'lastName' => 'Muster', 'function' => 'Bauleitung', 'email' => 'erika@muster.test', 'phone' => '0711124'], ['firstName' => 'Max', 'lastName' => 'Muster']],
            'addresses' => [['addressType' => 'invoice', 'label' => 'Buchhaltung', 'street' => 'Rechnungsweg', 'houseNumber' => '3', 'postalCode' => '71139', 'city' => 'Ehningen']],
        ]);
        $foreign = $service->createCustomer(['customerNumber' => '10002', 'customerType' => 'company', 'companyName' => 'Fremdkunde AG']);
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
