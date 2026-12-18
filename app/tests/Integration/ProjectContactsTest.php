<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Application;
use App\Application\Bootstrap;
use App\Application\Config;
use App\Application\SystemPurgePlanner;
use App\Http\Request;
use App\Http\Response;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\ContactRepository;
use App\Infrastructure\Persistence\OrderRepository;
use App\Security\AuthorizationPolicy;
use App\Tests\TestCase;
use PDO;

/**
 * Objektbezogene Ansprechpartner (Migration 0063, Konzept Abschnitt 30): Zuordnung bestehender
 * Kontakte mit objektbezogenen Rollen, gemeinsames Speichern mit dem Objekt, Rechte und Kontaktbücher,
 * Lebenszyklus (Archiv, Löschschutz, Entfernen ohne Kontaktänderung) und Anzeige in Aufträgen;
 * dazu Regressionen aus dem Abschlussreview der Kontaktintegration.
 * Das CardDAV-Modul ist in diesen Tests abgeschaltet (Standard).
 */
final class ProjectContactsTest extends TestCase
{
    public function testAssignmentsAreSavedWithTheObjectValidatedAndShownOnBothSides(): void
    {
        $this->withApplication(function (Application $app, PDO $pdo): void {
            $this->login('office');
            $setup = $this->setup($app);
            $hans = $setup['hans'];
            $verwaltung = $setup['verwaltung'];

            // Anlegen mit Ansprechpartner (gemeinsam mit dem Objekt gespeichert).
            $created = $this->send($app, 'POST', '/api/projects', ['name' => 'Schule Nord', 'siteCity' => 'Ulm',
                'contacts' => [['contactId' => $hans, 'role' => 'caretaker', 'primary' => true]]]);
            $this->assertSame(201, $created->status, $created->body);
            $project = $this->data($created);
            $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM project_contacts')->fetchColumn());

            // Mehrere Rollen desselben Kontakts, Organisation, eigene Rolle mit Bemerkung.
            $rows = [
                ['contactId' => $hans, 'role' => 'caretaker', 'primary' => true, 'note' => 'Schlüssel im Hausmeisterbüro'],
                ['contactId' => $hans, 'role' => 'onsite_contact'],
                ['contactId' => $verwaltung, 'role' => 'property_management'],
                ['contactId' => $verwaltung, 'role' => 'custom', 'roleLabel' => 'Brandschutz'],
            ];
            $saved = $this->data($this->send($app, 'PUT', "/api/projects/{$project['id']}", ['name' => 'Schule Nord', 'version' => $project['version'], 'contacts' => $rows]));
            $this->assertSame(4, count($saved['contacts']));
            $this->assertSame($project['version'] + 1, $saved['version'], 'Jedes Speichern erhöht die Version.');
            $this->assertSame(['Hausmeister', true, 'Schlüssel im Hausmeisterbüro', '0170 1234567'],
                [$saved['contacts'][0]['roleName'], $saved['contacts'][0]['primary'], $saved['contacts'][0]['note'], $saved['contacts'][0]['mobile']], 'Hauptansprechpartner zuerst, Kommunikation aus der vCard.');
            $this->assertSame(['Brandschutz'], array_values(array_map(static fn (array $c): string => $c['roleName'], array_filter($saved['contacts'], static fn (array $c): bool => $c['role'] === 'custom'))));
            $this->assertTrue($saved['contacts'][0]['canOpen'], 'Link zur Kontaktansicht mit Buchrecht.');

            // Validierung: Dubletten, mehrere Hauptansprechpartner, leere eigene Rolle, unbekannte Rolle/ID.
            $put = fn (array $contacts, ?int $version = null, string $name = 'Schule Nord'): Response => $this->send($app, 'PUT', "/api/projects/{$project['id']}",
                ['name' => $name, 'version' => $version ?? $this->version($pdo, $project['id']), 'contacts' => $contacts]);
            $this->assertSame(422, $put([...$rows, ['contactId' => $hans, 'role' => 'caretaker']])->status, 'Identische Zuordnung.');
            $this->assertSame(422, $put([...$rows, ['contactId' => $verwaltung, 'role' => 'custom', 'roleLabel' => 'brandschutz']])->status, 'Eigene Rolle ohne Groß-/Kleinschreibung.');
            $this->assertSame(422, $put([['contactId' => $hans, 'role' => 'caretaker', 'primary' => true], ['contactId' => $verwaltung, 'role' => 'owner', 'primary' => true]])->status);
            $this->assertSame(422, $put([['contactId' => $hans, 'role' => 'custom', 'roleLabel' => ' ']])->status);
            $this->assertSame(422, $put([['contactId' => $hans, 'role' => 'chef']])->status);
            $this->assertSame(422, $put([['contactId' => '00000000-0000-4000-8000-000000000000', 'role' => 'owner']])->status);
            $this->assertSame(422, $put([['contactId' => $setup['hidden'], 'role' => 'owner']])->status, 'Kontakt in einem Buch ohne Büroleserecht.');
            // Atomare Versionsprüfung: veraltete Version (auch innerhalb derselben Sekunde) ändert weder Stammdaten noch Zuordnungen.
            $stale = $put([['contactId' => $hans, 'role' => 'owner']], $this->version($pdo, $project['id']) - 1, 'Überschrieben');
            $this->assertSame(422, $stale->status, 'Zwischenzeitliche Änderung wird erkannt.');
            $this->assertTrue(str_contains($stale->body, 'zwischenzeitlich'), 'Verständlicher Hinweis.');
            $this->assertSame('Schule Nord', (string) $pdo->query('SELECT name FROM projects WHERE id = ' . $pdo->quote($project['id']))->fetchColumn());
            $this->assertSame(4, (int) $pdo->query('SELECT COUNT(*) FROM project_contacts')->fetchColumn(), 'Abgelehnte Anfragen ändern nichts.');
            $this->assertSame(200, $this->send($app, 'PUT', "/api/projects/{$project['id']}", ['name' => 'Schule Nord'])->status, 'Ohne „contacts“ bleiben Zuordnungen unverändert.');
            $this->assertSame(4, (int) $pdo->query('SELECT COUNT(*) FROM project_contacts')->fetchColumn());

            // Objektdetail: Rolle, Bemerkung und direkte Anruf-/Mail-Links; Kontaktdetail: Bereich „Objekte“.
            $page = $app->handle($this->get("/projects/{$project['id']}"));
            $this->assertSame(200, $page->status);
            foreach (['Hans Meister', 'Hausmeister', 'Schlüssel im Hausmeisterbüro', 'tel:01701234567', 'Brandschutz', 'Hausverwaltung Süd GmbH'] as $text) {
                $this->assertTrue(str_contains($page->body, $text), 'Objektdetail zeigt ' . $text);
            }
            $this->assertSame(200, $app->handle($this->get("/projects/{$project['id']}/edit"))->status);
            $detail = $this->data($app->handle($this->get("/api/contacts/{$hans}")));
            $this->assertSame([['Hausmeister', 'Ansprechpartner vor Ort']], array_column($detail['objects'], 'roles'));
            $this->assertSame(2, $detail['references']['objects']);
            $this->assertTrue(!$detail['permissions']['delete'], 'Objektzuordnung schützt vor dem Löschen.');
            $this->assertTrue(str_contains($app->handle($this->get("/contacts/{$hans}"))->body, 'Schule Nord'));

            // Admin darf Kontakte aller Bücher zuordnen.
            $this->login('admin');
            $this->assertSame(200, $this->send($app, 'PUT', "/api/projects/{$project['id']}", ['name' => 'Schule Nord', 'contacts' => [...$rows, ['contactId' => $setup['hidden'], 'role' => 'owner']]])->status);
            $this->login('office');
            // Bestehende Zuordnung eines nicht lesbaren Kontakts bleibt beim Speichern durch das Büro erhalten (ohne Link).
            $officeView = array_values(array_filter((new \App\Application\ProjectContacts($pdo))->forProject($project['id'], ['role' => 'office'], new \App\Security\ContactBookAccess($pdo)), static fn (array $c): bool => $c['contactId'] === $setup['hidden']));
            $this->assertSame([false], array_column($officeView, 'canOpen'));
            $this->assertSame(200, $put([...$rows, ['contactId' => $setup['hidden'], 'role' => 'owner']])->status);
            $this->assertSame(5, (int) $pdo->query('SELECT COUNT(*) FROM project_contacts')->fetchColumn());

            // Monteure: keine Objekt- und keine Kontaktverwaltung.
            $this->assertSame(['projects.write'], AuthorizationPolicy::required(new Request('PUT', "/api/projects/{$project['id']}", [], [], [], '')));
            $this->login('technician');
            $this->assertSame(403, $app->handle($this->get("/projects/{$project['id']}"))->status);
            $this->assertSame(403, $app->handle($this->get('/api/contacts/search', ['q' => 'Hans']))->status);
        });
    }

    public function testLifecycleKeepsContactsUntouchedAndOrdersOfferObjectPersonsSeparately(): void
    {
        $this->withApplication(function (Application $app, PDO $pdo): void {
            $this->login('office');
            $setup = $this->setup($app);
            $hans = $setup['hans'];
            $project = $this->data($this->send($app, 'POST', '/api/projects', ['name' => 'Klinik West', 'contacts' => [
                ['contactId' => $hans, 'role' => 'technical_contact', 'primary' => true, 'note' => 'Zugang über Pforte'],
                ['contactId' => $setup['verwaltung'], 'role' => 'operator'],
            ]]));

            // Auftrag zum Objekt: Objektansprechpartner als eigene Gruppe, Person wählbar, Organisation nicht.
            $order = $this->data($this->send($app, 'POST', '/api/orders', ['customerId' => $setup['customer'], 'projectId' => $project['id'], 'title' => 'Wartung', 'orderDate' => '2026-12-01']));
            $detail = $order;
            $this->assertSame([[$hans, 'Technischer Ansprechpartner', true], [$setup['verwaltung'], 'Betreiber', false]],
                array_map(static fn (array $c): array => [$c['id'], $c['function'], $c['assignable']], $detail['objectContacts']));
            $assigned = $this->send($app, 'PUT', "/api/orders/{$order['id']}/contacts", ['contacts' => [['id' => $setup['person'], 'primary' => true], ['id' => $hans]]]);
            $this->assertSame(200, $assigned->status, $assigned->body);
            $contacts = $this->data($assigned)['contacts'];
            $this->assertSame(['Bauleitung', 'Technischer Ansprechpartner (Objekt)'], array_column($contacts, 'function'));
            $this->assertSame([false, false], array_column($contacts, 'inactive'));
            $this->assertSame(422, $this->send($app, 'PUT', "/api/orders/{$order['id']}/contacts", ['contacts' => [['id' => $setup['verwaltung']]]])->status, 'Organisationen sind keine Auftragsansprechpartner.');
            $this->assertSame(422, $this->send($app, 'PUT', "/api/orders/{$order['id']}/contacts", ['contacts' => [['id' => $setup['loose']]]])->status, 'Fremde Personen bleiben ausgeschlossen.');
            $this->assertSame($setup['customer'], (string) $pdo->query('SELECT customer_id FROM orders WHERE id = ' . $pdo->quote($order['id']))->fetchColumn(), 'Kunde bleibt unverändert.');
            $context = (new OrderRepository($pdo))->executionContext($order['id']);
            $this->assertSame(['Hans Meister', 'Hausverwaltung Süd GmbH'], array_column($context['objectContacts'], 'name'), 'Ausführungskontext (mobil) mit Objektansprechpartnern.');
            $this->assertTrue(str_contains($app->handle($this->get("/orders/{$order['id']}"))->body, 'Ansprechpartner am Objekt'));

            // Archivierter Kontakt: bestehende Zuordnung bleibt (gekennzeichnet), keine Neuzuordnung.
            $before = $pdo->query('SELECT vcard_sha256, version FROM contacts WHERE id = ' . $pdo->quote($setup['verwaltung']))->fetch(PDO::FETCH_ASSOC);
            $this->assertSame(200, $this->send($app, 'POST', "/api/contacts/{$setup['verwaltung']}/archive", ['archived' => true])->status);
            $kept = $this->send($app, 'PUT', "/api/projects/{$project['id']}", ['name' => 'Klinik West', 'contacts' => [
                ['contactId' => $hans, 'role' => 'technical_contact', 'primary' => true], ['contactId' => $setup['verwaltung'], 'role' => 'operator'],
            ]]);
            $this->assertSame(200, $kept->status, $kept->body);
            $this->assertSame('archived', $this->data($kept)['contacts'][1]['contactStatus']);
            $this->assertTrue(str_contains($app->handle($this->get("/projects/{$project['id']}"))->body, 'Kontakt archiviert'));
            $other = $this->data($this->send($app, 'POST', '/api/projects', ['name' => 'Anderes Objekt']));
            $this->assertSame(422, $this->send($app, 'PUT', "/api/projects/{$other['id']}", ['name' => 'Anderes Objekt', 'contacts' => [['contactId' => $setup['verwaltung'], 'role' => 'owner']]])->status);
            $names = array_column((new OrderRepository($pdo))->executionContext($order['id'])['objectContacts'], 'name');
            $this->assertSame(['Hans Meister'], $names, 'Archivierte Kontakte nicht im Ausführungskontext.');

            // Entfernen der Zuordnung ändert den Kontakt nicht; danach ist er wieder löschbar (ohne weitere Bezüge).
            $this->assertSame(200, $this->send($app, 'PUT', "/api/projects/{$project['id']}", ['name' => 'Klinik West', 'contacts' => [['contactId' => $hans, 'role' => 'technical_contact', 'primary' => true]]])->status);
            $after = $pdo->query('SELECT vcard_sha256, version FROM contacts WHERE id = ' . $pdo->quote($setup['verwaltung']))->fetch(PDO::FETCH_ASSOC);
            $this->assertSame([$before['vcard_sha256']], [$after['vcard_sha256']], 'vCard unverändert.');
            $this->assertSame(0, (new ContactRepository($pdo))->references($setup['verwaltung'])['objects']);
            $this->assertSame(1, (new ContactRepository($pdo))->references($hans)['objects']);

            // Löschschutz auch auf Datenbankebene; Datenbereinigung kennt die Tabelle.
            $this->assertThrows(\PDOException::class, fn () => $pdo->prepare('DELETE FROM contacts WHERE id = :id')->execute(['id' => $hans]));
            $areas = (new \ReflectionClassConstant(SystemPurgePlanner::class, 'TABLE_AREAS'))->getValue();
            $this->assertSame('projects', $areas['project_contacts'] ?? null);
            // Objekt löschen (Bereinigung) entfernt nur die Zuordnungen, nie den Kontakt.
            $this->assertSame(200, $this->send($app, 'PUT', "/api/projects/{$other['id']}", ['name' => 'Anderes Objekt', 'contacts' => [['contactId' => $hans, 'role' => 'owner']]])->status);
            $pdo->prepare('DELETE FROM projects WHERE id = :id')->execute(['id' => $other['id']]);
            $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM project_contacts WHERE project_id = ' . $pdo->quote($other['id']))->fetchColumn());
            $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM contacts WHERE id = ' . $pdo->quote($hans))->fetchColumn());
        });
    }

    /**
     * Abschluss Kapitel 4: Monteure erhalten in ihren Aufträgen nur geschäftliche bzw. nicht
     * ausdrücklich private Kommunikationsdaten (serverseitig), nie Fax; Büro sieht alles.
     */
    public function testTechniciansReceiveOnlyBusinessCommunication(): void
    {
        $this->withApplication(function (Application $app, PDO $pdo): void {
            $this->login('office');
            $setup = $this->setup($app);
            $created = $this->send($app, 'POST', '/api/contacts', ['card' => ['kind' => 'individual', 'given_name' => 'Petra', 'family_name' => 'Privat',
                'phones' => [['value' => '0711 999', 'type' => 'home', 'pref' => true], ['value' => '0711 777', 'type' => 'work_fax'], ['value' => '0711 100', 'type' => 'work']],
                'emails' => [['value' => 'petra@privat.test', 'type' => 'home', 'pref' => true], ['value' => 'petra@firma.test', 'type' => 'work']]]]);
            $this->assertSame(201, $created->status, $created->body);
            $petra = (string) $this->data($created)['id'];
            $project = $this->data($this->send($app, 'POST', '/api/projects', ['name' => 'Halle Ost', 'contacts' => [['contactId' => $petra, 'role' => 'onsite_contact', 'primary' => true]]]));
            $order = $this->data($this->send($app, 'POST', '/api/orders', ['customerId' => $setup['customer'], 'projectId' => $project['id'], 'title' => 'Service', 'orderDate' => '2026-12-01']));

            $office = (new OrderRepository($pdo))->executionContext($order['id']);
            $this->assertSame(['0711 999', 'petra@privat.test'], [$office['objectContacts'][0]['phone'], $office['objectContacts'][0]['email']], 'Büro: bevorzugte Werte wie bisher.');
            $business = (new OrderRepository($pdo))->executionContext($order['id'], true);
            $this->assertSame(['0711 100', '', 'petra@firma.test'], [$business['objectContacts'][0]['phone'], $business['objectContacts'][0]['mobile'], $business['objectContacts'][0]['email']]);

            // Monteur mit Zuordnung zum Auftrag: Auftragsseite ohne private Werte und ohne Fax.
            $employee = '00000000-0000-4000-8000-0000000000e1';
            $pdo->prepare("INSERT INTO employees (id, user_id, display_name, hourly_cost_rate, active, created_at, updated_at) VALUES (:id, 'u-technician', 'Monteur', '42.0000', 1, '2026-11-01T08:00:00Z', '2026-11-01T08:00:00Z')")->execute(['id' => $employee]);
            // Monteure sehen nur freigegebene Aufträge (OrderVisibility).
            $pdo->prepare("UPDATE orders SET status = 'in_progress' WHERE id = :id")->execute(['id' => $order['id']]);
            $pdo->prepare("INSERT INTO order_employees (order_id, employee_id, assigned_at) VALUES (:order, :employee, '2026-12-01T08:00:00Z')")->execute(['order' => $order['id'], 'employee' => $employee]);
            $this->login('technician');
            $page = $app->handle($this->get("/orders/{$order['id']}"));
            $this->assertSame(200, $page->status, $page->body);
            $this->assertTrue(str_contains($page->body, 'petra@firma.test') && str_contains($page->body, 'tel:0711100'), 'Geschäftliche Daten sichtbar.');
            foreach (['0711 999', 'petra@privat.test', '0711 777'] as $hidden) {
                $this->assertTrue(!str_contains($page->body, $hidden), 'Nicht an Monteure: ' . $hidden);
            }
        });
    }

    /**
     * Review-Korrekturen Kapitel 4: Dokumente an Kontakten folgen dem Buchleserecht; Personen in
     * Vorgängen bleiben Personen (lokaler Editor), auch wenn sie nur über ein Objekt zugeordnet sind.
     */
    public function testDocumentsFollowBookRightsAndProcessPersonsKeepTheirKind(): void
    {
        $this->withApplication(function (Application $app, PDO $pdo): void {
            $this->login('office');
            $setup = $this->setup($app);
            $now = '2026-12-01T00:00:00Z';
            foreach (['Sichtbar' => $setup['hans'], 'Vertraulich-Dokument' => $setup['hidden']] as $title => $contactId) {
                $id = 'att-' . bin2hex(random_bytes(4));
                $pdo->prepare("INSERT INTO attachments(id,original_name,title,mime_type,size_bytes,sha256,storage_path,uploaded_by_user_id,created_at)
                    VALUES(:id,'datei.pdf',:title,'application/pdf',10,:sha,:path,'u-admin',:now)")->execute(['id' => $id, 'title' => $title, 'sha' => str_repeat('a', 64), 'path' => 'attachments/' . $id . '.pdf', 'now' => $now]);
                $pdo->prepare("INSERT INTO attachment_links(attachment_id,target_type,target_id,created_by_user_id,created_at) VALUES(:id,'contact',:target,'u-admin',:now)")
                    ->execute(['id' => $id, 'target' => $contactId, 'now' => $now]);
            }
            $titles = fn (): array => array_column($this->data($app->handle($this->get('/api/documents', ['per_page' => '100'])))['items'], 'title');
            $this->assertTrue(in_array('Sichtbar', $titles(), true));
            $this->assertTrue(!in_array('Vertraulich-Dokument', $titles(), true), 'Kein Dokument (und kein Kontaktname) aus Büchern ohne Leserecht.');
            $this->login('admin');
            $this->assertTrue(in_array('Vertraulich-Dokument', $titles(), true));

            // Person nur über das Objekt als Auftragsansprechpartner zugeordnet: kein Wechsel zur Organisation.
            $this->login('office');
            $project = $this->data($this->send($app, 'POST', '/api/projects', ['name' => 'Halle', 'contacts' => [['contactId' => $setup['hans'], 'role' => 'caretaker']]]));
            $order = $this->data($this->send($app, 'POST', '/api/orders', ['customerId' => $setup['customer'], 'projectId' => $project['id'], 'title' => 'Prüfung', 'orderDate' => '2026-12-01']));
            $this->assertSame(200, $this->send($app, 'PUT', "/api/orders/{$order['id']}/contacts", ['contacts' => [['id' => $setup['hans'], 'primary' => true]]])->status);
            $detail = $this->data($app->handle($this->get('/api/contacts/' . $setup['hans'])));
            $card = ['kind' => 'org', 'organization' => 'Meister GmbH'];
            $this->assertSame(422, $this->send($app, 'PUT', '/api/contacts/' . $setup['hans'], ['card' => $card, 'version' => $detail['version']])->status);
            $this->assertSame('individual', (string) $pdo->query('SELECT kind FROM contacts WHERE id = ' . $pdo->quote($setup['hans']))->fetchColumn());
        });
    }

    private function version(PDO $pdo, string $projectId): int
    {
        return (int) $pdo->query('SELECT version FROM projects WHERE id = ' . $pdo->quote($projectId))->fetchColumn();
    }

    /** @return array<string,string> */
    private function setup(Application $app): array
    {
        $create = function (array $body) use ($app): string {
            $response = $this->send($app, 'POST', '/api/contacts', $body);
            $this->assertSame(201, $response->status, $response->body);
            return (string) $this->data($response)['id'];
        };
        $customerContact = $create(['card' => ['kind' => 'org', 'organization' => 'Muster Bau GmbH'], 'customer_role' => true]);
        $person = $create(['card' => ['kind' => 'individual', 'given_name' => 'Erika', 'family_name' => 'Muster'], 'relate_to' => $customerContact, 'relation_function' => 'Bauleitung']);
        // Kontakte ohne Geschäftsrolle: objektbezogene Ansprechpartner sind nicht auf Kunden/Lieferanten beschränkt.
        $hans = $create(['card' => ['kind' => 'individual', 'given_name' => 'Hans', 'family_name' => 'Meister',
            'phones' => [['value' => '0170 1234567', 'type' => 'cell', 'pref' => true]], 'emails' => [['value' => 'hans@schule.test', 'type' => 'work', 'pref' => true]]]]);
        $verwaltung = $create(['card' => ['kind' => 'org', 'organization' => 'Hausverwaltung Süd GmbH']]);
        $loose = $create(['card' => ['kind' => 'individual', 'family_name' => 'Fremd']]);
        $hidden = $create(['card' => ['kind' => 'individual', 'family_name' => 'Vertraulich']]);
        $book = (new \App\Application\ContactBookService(new ContactRepository($this->pdo)))->create(['name' => 'Geschäftsführung', 'office_access' => 'none'], ['id' => '', 'role' => 'admin']);
        $this->pdo->prepare('UPDATE contacts SET book_id = :book WHERE id = :id')->execute(['book' => $book, 'id' => $hidden]);
        $customer = (string) $this->data($app->handle($this->get('/api/contacts/' . $customerContact)))['customer']['id'];
        return ['customer' => $customer, 'person' => $person, 'hans' => $hans, 'verwaltung' => $verwaltung, 'loose' => $loose, 'hidden' => $hidden];
    }

    private ?PDO $pdo = null;

    /** @return array<string,mixed> */
    private function data(Response $response): array
    {
        $decoded = json_decode($response->body, true);
        $this->assertTrue(is_array($decoded) && array_key_exists('data', $decoded), 'Antwort ohne data: ' . $response->status . ' ' . $response->body);
        return $decoded['data'];
    }

    /** @param array<string,mixed> $body */
    private function send(Application $app, string $method, string $path, array $body): Response
    {
        return $app->handle(new Request($method, $path, [], [], ['x-csrf-token' => 'token', 'content-type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR)));
    }

    /** @param array<string,string> $query */
    private function get(string $path, array $query = []): Request
    {
        return new Request('GET', $path, $query, [], [], '');
    }

    private function login(string $role): void
    {
        $_SESSION = ['user' => ['id' => 'u-' . $role, 'username' => $role . '-test', 'displayName' => $role, 'role' => $role, 'sessionVersion' => 1], 'csrf_token' => 'token'];
    }

    private function withApplication(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-project-contacts-' . bin2hex(random_bytes(6));
        foreach (['database', 'offers', 'documents', 'templates', 'backups'] as $directory) {
            mkdir($tmp . '/' . $directory, 0770, true);
        }
        try {
            $config = new Config($tmp . '/database/app.sqlite', $tmp . '/offers', $tmp . '/documents', $tmp . '/templates', 'calight_test', false, 'Europe/Berlin', '', $tmp . '/backups');
            $pdo = ConnectionFactory::create($config->databasePath);
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            foreach (['technician', 'office', 'admin'] as $role) {
                $pdo->prepare("INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES(:id,:name,'hash',:name,:role,1,'2026-11-01T00:00:00Z','2026-11-01T00:00:00Z')")
                    ->execute(['id' => 'u-' . $role, 'name' => $role . '-test', 'role' => $role]);
            }
            $this->pdo = $pdo;
            $test((new Bootstrap($config, $pdo))->application(dirname(__DIR__, 2)), $pdo, $tmp);
        } finally {
            $_SESSION = [];
            $this->pdo = null;
            $pdo = null;
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($tmp);
        }
    }
}
