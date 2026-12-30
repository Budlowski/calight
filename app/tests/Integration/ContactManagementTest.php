<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\BusinessPartnerInfo;
use App\Application\BusinessRoleService;
use App\Application\ContactBookService;
use App\Application\ContactManagementService;
use App\Application\ContactPhotoService;
use App\Application\ContactService;
use App\Application\ObjectService;
use App\Domain\Contact\ContactConflictException;
use App\Domain\Contact\ContactConfirmationException;
use App\Domain\Contact\ContactValidationException;
use App\Domain\Contact\VCardDocument;
use App\Http\AccessDeniedException;
use App\Http\Request;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\AttachmentStore;
use App\Infrastructure\Persistence\BusinessRoleRepository;
use App\Infrastructure\Persistence\ContactRepository;
use App\Infrastructure\Persistence\ObjectRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Security\AuthorizationPolicy;
use App\Security\ContactBookAccess;
use App\Tests\TestCase;
use PDO;
use PDOException;

/**
 * Phase 4.2: Kontaktverwaltung mit Buchrechten, Editor, Rollen, Beziehungen, Archiv, Löschen,
 * Verschieben, Kontaktbüchern und Fotos. Ausschließlich temporäre SQLite-Datenbanken.
 */
final class ContactManagementTest extends TestCase
{
    private const ADMIN = ['id' => '', 'role' => 'admin'];
    private const OFFICE = ['id' => '', 'role' => 'office'];
    private const TECHNICIAN = ['id' => '', 'role' => 'technician'];

    public function testCreateEditAndPreserveUnknownVCardProperties(): void
    {
        $this->with(function (PDO $pdo, ContactManagementService $contacts): void {
            $id = $contacts->create(['card' => [
                'kind' => 'org', 'organization' => 'Muster Bau GmbH', 'categories' => ['Stammkunde'],
                'phones' => [['value' => '0711 1', 'type' => 'work', 'pref' => true], ['value' => '0170 2', 'type' => 'cell']],
                'emails' => [['value' => 'info@muster.test', 'type' => 'work', 'pref' => true]],
                'addresses' => [['purpose' => 'invoice', 'street' => 'Werkstraße', 'house_number' => '12', 'postal_code' => '71139', 'city' => 'Ehningen', 'main' => true],
                    ['purpose' => 'site', 'label' => 'Halle 2', 'street' => 'Bauweg', 'postal_code' => '70000', 'city' => 'Stuttgart']],
                'websites' => [['value' => 'https://muster.test']],
            ], 'customer_role' => true], self::OFFICE);
            $detail = $contacts->detail($id, self::OFFICE);
            $this->assertSame(['org', 'Muster Bau GmbH', 'active'], [$detail['kind'], $detail['displayName'], $detail['customer']['state']]);
            $this->assertTrue((string) $detail['customer']['number'] !== '', 'Kundennummer aus dem Nummernkreis.');
            $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM assigned_numbers WHERE entity_type = 'customer'")->fetchColumn(), 'Nummer nur bei Rollenvergabe.');
            $this->assertSame(['0711 1', '0170 2'], array_column($detail['card']['phones'], 'value'));
            $this->assertSame(['work', 'cell'], array_column($detail['card']['phones'], 'type'));
            $this->assertSame([true, false], array_column($detail['card']['addresses'], 'main'));
            $row = $pdo->query('SELECT primary_city, primary_phone, search_text FROM contacts WHERE id = ' . $pdo->quote($id))->fetch(PDO::FETCH_ASSOC);
            $this->assertSame(['Ehningen', '0711 1'], [$row['primary_city'], $row['primary_phone']]);
            $this->assertTrue(str_contains((string) $row['search_text'], 'stammkunde'), 'Kategorien sind durchsuchbar.');

            // Fremde Eigenschaften (z. B. aus CardDAV) bleiben beim Bearbeiten erhalten.
            $vcard = (string) $pdo->query('SELECT vcard FROM contacts WHERE id = ' . $pdo->quote($id))->fetchColumn();
            $vcard = str_replace("END:VCARD", "NICKNAME:Musti\r\nX-FREMD;X-PARAM=1:bleibt\r\nEND:VCARD", $vcard);
            $card = VCardDocument::parse($vcard);
            (new ContactService(new ContactRepository($pdo), new ContactBookAccess($pdo)))->update($id, $card, null, null);
            $detail = $contacts->detail($id, self::OFFICE);
            $this->assertSame(['NICKNAME', 'X-FREMD'], $detail['card']['other_properties']);
            $input = $detail['card'];
            $input['phones'] = [['ref' => $input['phones'][1]['ref'], 'value' => '0170 9', 'type' => 'cell', 'pref' => true]];
            $input['emails'][] = ['value' => 'buchhaltung@muster.test', 'type' => 'work'];
            $input['addresses'][1]['label'] = 'Halle 3';
            $contacts->update($id, ['card' => $input, 'version' => $detail['version']], self::OFFICE);
            $saved = (string) $pdo->query('SELECT vcard FROM contacts WHERE id = ' . $pdo->quote($id))->fetchColumn();
            $this->assertTrue(str_contains($saved, 'NICKNAME:Musti') && str_contains($saved, 'X-FREMD;X-PARAM=1:bleibt'), 'Unbekannte Eigenschaften bleiben.');
            $this->assertTrue(!str_contains($saved, '0711 1') && str_contains($saved, '0170 9'), 'Entfernte und geänderte Werte.');
            $after = $contacts->detail($id, self::OFFICE);
            $this->assertSame(['buchhaltung@muster.test', 'Halle 3'], [$after['card']['emails'][1]['value'], $after['card']['addresses'][1]['label']]);

            // Optimistische Sperre: veraltete Version und ungültige Referenzen werden abgelehnt.
            $this->assertThrows(ContactConflictException::class, fn () => $contacts->update($id, ['card' => $input, 'version' => $detail['version']], self::OFFICE));
            $stale = $after['card'];
            $stale['phones'] = [['ref' => 'TEL:7', 'value' => '1']];
            $this->assertThrows(ContactConflictException::class, fn () => $contacts->update($id, ['card' => $stale, 'version' => $after['version']], self::OFFICE));
            $this->assertThrows(ContactValidationException::class, fn () => $contacts->update($id, ['card' => ['kind' => 'org'] + $after['card'], 'version' => 0], self::OFFICE));
            $invalid = $after['card'];
            $invalid['emails'] = [['value' => 'keine-mail']];
            $this->assertThrows(ContactValidationException::class, fn () => $contacts->update($id, ['card' => $invalid, 'version' => $after['version']], self::OFFICE));
        });
    }

    public function testRoleLifecycleKeepsNumberAndPreventsContradictoryStates(): void
    {
        $this->with(function (PDO $pdo, ContactManagementService $contacts, ObjectService $customers): void {
            $id = $contacts->create(['card' => ['kind' => 'individual', 'given_name' => 'Erika', 'family_name' => 'Muster']], self::OFFICE);
            $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM assigned_numbers')->fetchColumn(), 'Ohne Rolle keine Nummer.');
            $contacts->role($id, 'customer', 'assign', ['customer_number' => 'K-500', 'vat_id' => 'DE1', 'notes' => 'Notiz'], self::OFFICE);
            $contacts->role($id, 'supplier', 'assign', [], self::OFFICE);
            $detail = $contacts->detail($id, self::OFFICE);
            $this->assertSame(['K-500', 'active', 'active'], [$detail['customer']['number'], $detail['customer']['state'], $detail['supplier']['state']]);
            $this->assertTrue((string) $detail['supplier']['number'] !== '', 'Lieferantennummer aus dem Nummernkreis.');
            $this->assertThrows(ContactConflictException::class, fn () => $contacts->role($id, 'customer', 'assign', [], self::OFFICE));

            $roleId = $detail['customer']['id'];
            $contacts->role($id, 'customer', 'end', [], self::OFFICE);
            $ended = $pdo->query('SELECT active, role_ended_at FROM customers WHERE id = ' . $pdo->quote($roleId))->fetch(PDO::FETCH_ASSOC);
            $this->assertTrue((int) $ended['active'] === 0 && $ended['role_ended_at'] !== null, 'Rollenende setzt active = 0 und Enddatum.');
            $this->assertThrows(PDOException::class, fn () => $pdo->exec('UPDATE customers SET active = 1 WHERE id = ' . $pdo->quote($roleId)));
            // „Als Kunde führen“ auf eine beendete Rolle reaktiviert dieselbe Rolle.
            $contacts->role($id, 'customer', 'assign', [], self::OFFICE);
            $again = $contacts->detail($id, self::OFFICE)['customer'];
            $this->assertSame([$roleId, 'K-500', 'active'], [$again['id'], $again['number'], $again['state']]);

            // Archivieren beendet aktive Rollen; neue Rollen erst nach Reaktivierung.
            $contacts->setArchived($id, true, self::OFFICE);
            $archived = $contacts->detail($id, self::OFFICE);
            $this->assertSame(['archived', 'ended', 'ended'], [$archived['status'], $archived['customer']['state'], $archived['supplier']['state']]);
            $types = array_column($contacts->events($id, self::OFFICE), 'type');
            $this->assertTrue(in_array('role_ended', $types, true) && in_array('archived', $types, true) && in_array('role_assigned', $types, true), 'Kontaktprotokoll.');
            $this->assertThrows(ContactConflictException::class, fn () => $contacts->update($id, ['card' => $archived['card'], 'version' => $archived['version']], self::OFFICE));
            // Reaktivieren der Rolle reaktiviert den Kontakt (keine aktive Rolle an archiviertem Kontakt).
            $contacts->role($id, 'supplier', 'reactivate', [], self::OFFICE);
            $restored = $contacts->detail($id, self::OFFICE);
            $this->assertSame(['active', 'ended', 'active'], [$restored['status'], $restored['customer']['state'], $restored['supplier']['state']]);

            // Kundenrolle beenden und reaktivieren: gleiche Rollen-ID und Nummer (frühere Kunden-Archivierung, Phase 4.5 entfernt).
            $customerId = self::insertCustomer($pdo, ['customer_number' => 'K-1', 'company_name' => 'Alt GmbH']);
            $customerContact = (string) $pdo->query('SELECT contact_id FROM customers WHERE id = ' . $pdo->quote($customerId))->fetchColumn();
            $contacts->role($customerContact, 'customer', 'end', [], self::OFFICE);
            $this->assertTrue($pdo->query('SELECT role_ended_at FROM customers WHERE id = ' . $pdo->quote($customerId))->fetchColumn() !== null, 'Rolle beendet.');
            $contacts->role($customerContact, 'customer', 'reactivate', [], self::OFFICE);
            $this->assertSame([null, 'K-1', 1], [$pdo->query('SELECT role_ended_at FROM customers WHERE id = ' . $pdo->quote($customerId))->fetchColumn() ?: null,
                (string) $pdo->query('SELECT customer_number FROM customers WHERE id = ' . $pdo->quote($customerId))->fetchColumn(), (int) $pdo->query('SELECT active FROM customers WHERE id = ' . $pdo->quote($customerId))->fetchColumn()]);
        });
    }

    /** RC-008: Kunden- und Lieferantennummern nachträglich ändern (Abgleich mit der Buchhaltungssoftware). */
    public function testCustomerAndSupplierNumbersCanBeChangedWithoutCollision(): void
    {
        $this->with(function (PDO $pdo, ContactManagementService $contacts): void {
            $first = $contacts->create(['card' => ['kind' => 'org', 'organization' => 'Erste GmbH']], self::OFFICE);
            $second = $contacts->create(['card' => ['kind' => 'org', 'organization' => 'Zweite GmbH']], self::OFFICE);
            $contacts->role($first, 'customer', 'assign', [], self::OFFICE);
            $contacts->role($second, 'customer', 'assign', ['customer_number' => '10001'], self::OFFICE);
            $role = $contacts->detail($first, self::OFFICE)['customer'];
            $old = (string) $role['number'];

            // Änderung im Dialog „Kundenrolle bearbeiten“: gleiche Rollen-ID, neue Nummer, Protokoll mit alt/neu.
            $contacts->role($first, 'customer', 'update', ['customer_number' => ' 20001 ', 'vat_id' => '', 'notes' => ''], self::OFFICE);
            $changed = $contacts->detail($first, self::OFFICE)['customer'];
            $this->assertSame([$role['id'], '20001'], [$changed['id'], $changed['number']]);
            $events = array_values(array_filter($contacts->events($first, self::OFFICE), static fn (array $event): bool => isset($event['details']['number_to'])));
            $this->assertSame(1, count($events), 'Nummernänderung wird protokolliert.');
            $this->assertSame([$old, '20001'], [$events[0]['details']['number_from'] ?? null, $events[0]['details']['number_to'] ?? null]);
            $vcard = (string) $pdo->query('SELECT vcard FROM contacts WHERE id = ' . $pdo->quote($first))->fetchColumn();
            $this->assertTrue(!str_contains($vcard, '20001'), 'Die Kundennummer gelangt nicht in die vCard.');

            // Aktuell belegte Nummern (auch abweichend geschrieben) werden verständlich abgelehnt.
            foreach ([[$first, '10001'], [$first, '10001 ']] as [$target, $taken]) {
                try {
                    $contacts->role($target, 'customer', 'update', ['customer_number' => $taken, 'vat_id' => '', 'notes' => ''], self::OFFICE);
                    $this->assertTrue(false, 'Nummer ' . $taken . ' hätte abgelehnt werden müssen.');
                } catch (ContactValidationException $exception) {
                    $this->assertTrue(str_contains($exception->errors[0], 'bereits an einen anderen Kontakt vergeben'), $exception->errors[0]);
                }
            }
            // Früher vergebene Nummern verlangen eine ausdrückliche Bestätigung (Test der Wiederverwendung unten).
            foreach ([$old, strtolower($old)] as $former) {
                $this->assertThrows(ContactConfirmationException::class, fn () => $contacts->role($second, 'customer', 'update', ['customer_number' => $former, 'vat_id' => '', 'notes' => ''], self::OFFICE));
            }
            $this->assertSame('10001', (string) $contacts->detail($second, self::OFFICE)['customer']['number'], 'Abgelehnte Änderung lässt alles unverändert.');
            // Mitgesendete leere Nummer und unveränderte Nummer ändern nichts.
            $contacts->role($first, 'customer', 'update', ['customer_number' => '', 'vat_id' => 'DE1', 'notes' => ''], self::OFFICE);
            $contacts->role($first, 'customer', 'update', ['customer_number' => '20001', 'vat_id' => 'DE1', 'notes' => ''], self::OFFICE);
            $this->assertSame('20001', (string) $contacts->detail($first, self::OFFICE)['customer']['number']);
            $this->assertSame(1, count(array_filter($contacts->events($first, self::OFFICE), static fn (array $event): bool => isset($event['details']['number_to']))));

            // Automatische Vergabe überspringt manuelle und frühere Nummern; der Zähler bleibt unverändert.
            $ranges = new NumberRangeRepository($pdo);
            $counter = (int) $ranges->range('customer')['next_counter'];
            $next = $ranges->preview($ranges->range('customer'), new \DateTimeImmutable())['number'];
            $contacts->role($second, 'customer', 'update', ['customer_number' => $next, 'vat_id' => '', 'notes' => ''], self::OFFICE);
            $this->assertSame($counter, (int) $ranges->range('customer')['next_counter'], 'Manuelle Nummer verändert den Zähler nicht.');
            $third = $contacts->create(['card' => ['kind' => 'org', 'organization' => 'Dritte GmbH']], self::OFFICE);
            $contacts->role($third, 'customer', 'assign', [], self::OFFICE);
            $numbers = array_map(static fn (string $id): string => (string) $contacts->detail($id, self::OFFICE)['customer']['number'], [$first, $second, $third]);
            $this->assertSame(3, count(array_unique(array_map('strtolower', $numbers))), 'Keine Kollision: ' . implode(', ', $numbers));
            $this->assertTrue(!in_array(strtolower($numbers[2]), [strtolower($old), '10001'], true), 'Frühere Nummern werden nicht erneut vergeben.');

            // Lieferantennummer: dieselben Regeln; „Unsere Kundennummer beim Lieferanten“ bleibt getrennt.
            $contacts->role($first, 'supplier', 'assign', [], self::OFFICE);
            $contacts->role($second, 'supplier', 'assign', ['supplier_number' => 'L-77'], self::OFFICE);
            $contacts->role($first, 'supplier', 'update', ['supplier_number' => '70001', 'customer_number' => 'KD-9', 'order_recipient' => ''], self::OFFICE);
            $supplier = $contacts->detail($first, self::OFFICE)['supplier'];
            $this->assertSame(['70001', 'KD-9'], [$supplier['number'], $supplier['customerNumber']]);
            $this->assertThrows(ContactValidationException::class, fn () => $contacts->role($first, 'supplier', 'update', ['supplier_number' => 'l-77', 'customer_number' => '', 'order_recipient' => ''], self::OFFICE));
            // Ohne Feld (ältere Oberfläche) bleibt die Nummer unverändert.
            $contacts->role($first, 'supplier', 'update', ['customer_number' => 'KD-9', 'order_recipient' => ''], self::OFFICE);
            $this->assertSame('70001', (string) $contacts->detail($first, self::OFFICE)['supplier']['number']);

            // Rollenrechte: Monteure ändern keine Nummern.
            $this->assertThrows(AccessDeniedException::class, fn () => $contacts->role($first, 'customer', 'update', ['customer_number' => '99999'], self::TECHNICIAN));
        });
    }

    public function testFormerNumbersCanBeReusedAfterConfirmationAndSwappedOverAFreeNumber(): void
    {
        $this->with(function (PDO $pdo, ContactManagementService $contacts): void {
            $a = $contacts->create(['card' => ['kind' => 'org', 'organization' => 'Alpha GmbH']], self::OFFICE);
            $b = $contacts->create(['card' => ['kind' => 'org', 'organization' => 'Beta GmbH']], self::OFFICE);
            $contacts->role($a, 'customer', 'assign', ['customer_number' => 'K-1'], self::OFFICE);
            $contacts->role($b, 'customer', 'assign', ['customer_number' => 'K-2'], self::OFFICE);
            $roleA = (string) $contacts->detail($a, self::OFFICE)['customer']['id'];
            $roleB = (string) $contacts->detail($b, self::OFFICE)['customer']['id'];
            // Bestehender Vorgang mit Kundenbezug und Nummernstand.
            $now = '2026-12-30T10:00:00+00:00';
            $pdo->prepare("INSERT INTO orders(id,order_number,customer_id,order_type,title,order_date,status,created_at,updated_at) VALUES('o-a','A1',:customer,'regie','Umbau','2026-12-01','in_progress',:now,:now)")
                ->execute(['customer' => $roleA, 'now' => $now]);
            $update = static fn (string $contact, string $number, bool $confirm = false): mixed => $contacts->role($contact, 'customer', 'update',
                ['customer_number' => $number, 'vat_id' => '', 'notes' => ''] + ($confirm ? ['confirm_number_reuse' => true] : []), self::OFFICE);
            $number = static fn (string $contact): string => (string) $contacts->detail($contact, self::OFFICE)['customer']['number'];

            // Tausch über eine freie Zwischennummer: A → T, B → K-1 (früher A, bestätigt), A → K-2 (früher B, bestätigt).
            $update($a, 'T-1');
            $this->assertThrows(ContactValidationException::class, fn () => $update($b, 'T-1', true), 'Aktuell vergebene Nummern bleiben auch mit Bestätigung gesperrt.');
            $this->assertThrows(ContactConfirmationException::class, fn () => $update($b, 'K-1'));
            $this->assertSame('K-2', $number($b), 'Ohne Bestätigung bleibt alles unverändert.');
            $update($b, 'K-1', true);
            $update($a, 'K-2', true);
            $this->assertSame(['K-2', 'K-1'], [$number($a), $number($b)]);
            $this->assertSame([$roleA, $roleB], [(string) $contacts->detail($a, self::OFFICE)['customer']['id'], (string) $contacts->detail($b, self::OFFICE)['customer']['id']], 'Interne IDs bleiben.');
            $this->assertSame($roleA, (string) $pdo->query("SELECT customer_id FROM orders WHERE id = 'o-a'")->fetchColumn(), 'Verknüpfungen bleiben.');
            $this->assertSame('A1', (string) $pdo->query("SELECT order_number FROM orders WHERE id = 'o-a'")->fetchColumn());

            // Eindeutigkeit der aktuellen Nummern und Reservierung der Zwischennummer.
            $rows = $pdo->query("SELECT business_number, entity_type, entity_id FROM assigned_numbers a JOIN number_ranges r ON r.id = a.number_range_id WHERE r.code = 'customer' ORDER BY business_number")->fetchAll(PDO::FETCH_ASSOC);
            $current = array_values(array_filter($rows, static fn (array $row): bool => $row['entity_type'] === 'customer'));
            $this->assertSame([['K-1', $roleB], ['K-2', $roleA]], array_map(static fn (array $row): array => [$row['business_number'], $row['entity_id']], $current));
            $former = array_values(array_filter($rows, static fn (array $row): bool => $row['entity_type'] === 'customer:former'));
            $this->assertSame(['T-1'], array_column($former, 'business_number'), 'Zwischennummer bleibt als frühere Vergabe reserviert.');
            $this->assertTrue(str_starts_with((string) $former[0]['entity_id'], $roleA . ':'));

            // Protokoll: Wiederverwendung mit früherer Zuordnung; die Ereignisse des früheren Inhabers bleiben.
            $eventsB = array_values(array_filter($contacts->events($b, self::OFFICE), static fn (array $event): bool => isset($event['details']['number_to'])));
            $this->assertSame(1, count($eventsB));
            $this->assertSame(['K-2', 'K-1'], [$eventsB[0]['details']['number_from'], $eventsB[0]['details']['number_to']]);
            $this->assertSame($roleA, $eventsB[0]['details']['reused_former_number'][0]['role_id'] ?? null);
            $eventsA = array_map(static fn (array $event): array => [$event['details']['number_from'], $event['details']['number_to']],
                array_values(array_filter($contacts->events($a, self::OFFICE), static fn (array $event): bool => isset($event['details']['number_to']))));
            sort($eventsA);
            $this->assertSame([['K-1', 'T-1'], ['T-1', 'K-2']], $eventsA);

            // Automatische Vergabe überspringt frühere Nummern weiter; neue Rolle mit früherer Nummer nur bestätigt.
            $c = $contacts->create(['card' => ['kind' => 'org', 'organization' => 'Gamma GmbH']], self::OFFICE);
            $this->assertThrows(ContactConfirmationException::class, fn () => $contacts->role($c, 'customer', 'assign', ['customer_number' => 't-1'], self::OFFICE));
            $this->assertSame(null, $contacts->detail($c, self::OFFICE)['customer'], 'Abgebrochene Zuordnung hinterlässt keine Rolle.');
            $contacts->role($c, 'customer', 'assign', ['customer_number' => 'T-1', 'confirm_number_reuse' => true], self::OFFICE);
            $this->assertSame('T-1', $number($c));
            $ranges = new NumberRangeRepository($pdo);
            $this->assertSame('current', $ranges->numberState('customer', 'T-1', 'customer', $roleA));
            $this->assertSame('current', $ranges->numberState('customer', 'K-1', 'customer', 'neu'), 'K-1 ist aktuell vergeben.');
        });
    }

    public function testRoleExtrasStayLocalAndPersonProcesses(): void
    {
        $this->with(function (PDO $pdo, ContactManagementService $contacts): void {
            // Phase 4.4.4: lokale Rollenfelder (Migration 0062) – nie in der vCard.
            $org = $contacts->create(['card' => ['kind' => 'org', 'organization' => 'Muster Bau GmbH']], self::OFFICE);
            $vcardBefore = (string) $pdo->query('SELECT vcard FROM contacts WHERE id = ' . $pdo->quote($org))->fetchColumn();
            $contacts->role($org, 'customer', 'assign', ['invoice_email' => 'rechnung@muster.test', 'our_supplier_number' => 'L-77'], self::OFFICE);
            $contacts->role($org, 'supplier', 'assign', ['order_email' => 'bestellung@muster.test', 'supplier_notes' => 'Nur vormittags liefern'], self::OFFICE);
            $detail = $contacts->detail($org, self::OFFICE);
            $this->assertSame(['rechnung@muster.test', 'L-77'], [$detail['customer']['invoiceEmail'], $detail['customer']['ourSupplierNumber']]);
            $this->assertSame(['bestellung@muster.test', 'Nur vormittags liefern'], [$detail['supplier']['orderEmail'], $detail['supplier']['notes']]);
            $contacts->role($org, 'customer', 'update', ['vat_id' => 'DE1', 'notes' => '', 'invoice_email' => ''], self::OFFICE);
            $updated = $contacts->detail($org, self::OFFICE)['customer'];
            $this->assertSame(['', 'L-77', 'DE1'], [$updated['invoiceEmail'], $updated['ourSupplierNumber'], $updated['vatId']], 'Nur mitgesendete Felder ändern sich.');
            $this->assertSame($vcardBefore, (string) $pdo->query('SELECT vcard FROM contacts WHERE id = ' . $pdo->quote($org))->fetchColumn(), 'Kaufmännische Angaben bleiben lokal.');
            $this->assertThrows(ContactValidationException::class, fn () => $contacts->role($org, 'supplier', 'update', ['order_email' => 'keine-mail'], self::OFFICE));

            // Vorgänge, in denen eine Person Ansprechpartner ist (Auftrag über order_contacts).
            $person = $contacts->create(['card' => ['kind' => 'individual', 'given_name' => 'Erika', 'family_name' => 'Muster', 'organization' => 'Muster Bau GmbH', 'department' => 'Einkauf']], self::OFFICE);
            $this->assertSame('Einkauf', $contacts->detail($person, self::OFFICE)['card']['department'], 'Abteilung als zweite ORG-Komponente.');
            $now = '2026-12-17T10:00:00+00:00';
            $pdo->prepare("INSERT INTO orders(id,order_number,customer_id,order_type,title,order_date,status,created_at,updated_at) VALUES('o-1','A1',:customer,'regie','Umbau','2026-12-01','in_progress',:now,:now)")
                ->execute(['customer' => $detail['customer']['id'], 'now' => $now]);
            $pdo->prepare("INSERT INTO order_contacts(order_id,contact_id,is_primary,sort_order,created_at) VALUES('o-1',:person,1,0,:now)")->execute(['person' => $person, 'now' => $now]);
            $all = ['offers' => true, 'orders' => true, 'purchases' => true];
            $processes = $contacts->personProcesses($person, self::ADMIN, $all);
            $this->assertSame([['A1', 'Muster Bau GmbH']], array_map(static fn (array $o): array => [$o['order_number'], $o['partner_name']], $processes['orders']));
            $this->assertSame([], $contacts->personProcesses($person, self::ADMIN, ['orders' => false] + $all)['orders'], 'Ohne Leserecht keine Aufträge.');
            $this->assertSame([], $contacts->personProcesses($org, self::ADMIN, $all)['orders'], 'Organisationen sind keine Ansprechpartner.');
        });
    }

    public function testRelationsInBothDirectionsAndDeletionProtection(): void
    {
        $this->with(function (PDO $pdo, ContactManagementService $contacts): void {
            $org = $contacts->create(['card' => ['kind' => 'org', 'organization' => 'Planungsbüro']], self::OFFICE);
            $person = $contacts->create(['card' => ['kind' => 'individual', 'given_name' => 'Max', 'family_name' => 'Plan'],
                'relate_to' => $org, 'relation_function' => 'Bauleitung', 'relation_primary' => true], self::OFFICE);
            $other = $contacts->create(['card' => ['kind' => 'individual', 'family_name' => 'Zweit']], self::OFFICE);
            $contacts->relate($org, ['person_id' => $other, 'function' => 'Buchhaltung'], self::OFFICE);
            $orgDetail = $contacts->detail($org, self::OFFICE);
            $this->assertSame([['Bauleitung', true, 'contact_person'], ['Buchhaltung', false, 'contact_person']],
                array_map(static fn (array $r): array => [$r['function'], $r['primary'], $r['direction']], $orgDetail['relations']));
            $personDetail = $contacts->detail($person, self::OFFICE);
            $this->assertSame([[$org, 'contact_person_for']], array_map(static fn (array $r): array => [$r['other']['id'], $r['direction']], $personDetail['relations']));
            // Organisationen sind keine Ansprechpartner; Personen mit Beziehung bleiben Personen.
            $this->assertThrows(ContactValidationException::class, fn () => $contacts->relate($person, ['person_id' => $org], self::OFFICE));
            $this->assertThrows(ContactValidationException::class, fn () => $contacts->update($person, ['card' => ['kind' => 'org', 'organization' => 'X'], 'version' => $personDetail['version']], self::OFFICE));
            // Hauptansprechpartner wechseln, Beziehung beenden ohne Kontaktverlust.
            $second = $orgDetail['relations'][1]['id'];
            $contacts->updateRelation($org, $second, ['function' => 'Buchhaltung', 'primary' => true], self::OFFICE);
            $this->assertSame([false, true], array_column($contacts->detail($org, self::OFFICE)['relations'], 'primary'));
            $contacts->updateRelation($org, $second, ['ended' => true], self::OFFICE);
            $this->assertTrue($contacts->detail($org, self::OFFICE)['relations'][1]['endedAt'] !== null, 'Beendete Beziehung bleibt sichtbar.');
            $this->assertSame('active', $contacts->detail($other, self::OFFICE)['status']);

            // Löschen nur ohne Rollen, Beziehungen, Dokumente und Übernahmenachweis.
            $this->assertSame(false, $contacts->detail($other, self::OFFICE)['permissions']['delete']);
            $this->assertThrows(ContactConflictException::class, fn () => $contacts->delete($other, $contacts->detail($other, self::OFFICE)['version'], self::OFFICE));
            $loose = $contacts->create(['card' => ['kind' => 'individual', 'family_name' => 'Einzeln']], self::OFFICE);
            $this->assertSame(true, $contacts->detail($loose, self::OFFICE)['permissions']['delete']);
            $contacts->delete($loose, $contacts->detail($loose, self::OFFICE)['version'], self::OFFICE);
            $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM contacts WHERE id = ' . $pdo->quote($loose))->fetchColumn());
            $customer = self::insertCustomer($pdo, ['company_name' => 'Mit Rolle']);
            $withRole = (string) $pdo->query('SELECT contact_id FROM customers WHERE id = ' . $pdo->quote($customer))->fetchColumn();
            $this->assertThrows(ContactConflictException::class, fn () => $contacts->delete($withRole, $contacts->detail($withRole, self::OFFICE)['version'], self::OFFICE));
        });
    }

    public function testBookPermissionsMoveAndBookManagement(): void
    {
        $this->with(function (PDO $pdo, ContactManagementService $contacts, ObjectService $customers, ContactBookService $books): void {
            $default = (string) $pdo->query('SELECT id FROM contact_books WHERE is_default = 1')->fetchColumn();
            $readOnly = $books->create(['name' => 'Partner', 'office_access' => 'read'], self::ADMIN);
            $hidden = $books->create(['name' => 'Geschäftsführung', 'office_access' => 'none'], self::ADMIN);
            $this->assertThrows(AccessDeniedException::class, fn () => $books->create(['name' => 'X', 'office_access' => 'write'], self::OFFICE));
            $this->assertThrows(ContactValidationException::class, fn () => $books->create(['name' => 'partner', 'office_access' => 'read'], self::ADMIN));

            $id = $contacts->create(['card' => ['kind' => 'org', 'organization' => 'Vertraulich GmbH']], self::OFFICE);
            $this->assertThrows(AccessDeniedException::class, fn () => $contacts->create(['card' => ['kind' => 'org', 'organization' => 'Y'], 'book_id' => $readOnly], self::OFFICE));
            // Verschieben nur mit Schreibrecht im Zielbuch; Admin darf alles. Identität bleibt.
            $version = $contacts->detail($id, self::OFFICE)['version'];
            $this->assertThrows(AccessDeniedException::class, fn () => $contacts->move($id, $readOnly, $version, self::OFFICE));
            $contacts->move($id, $readOnly, $version, self::ADMIN);
            $moved = $contacts->detail($id, self::OFFICE);
            $this->assertSame([$id, $readOnly, false], [$moved['id'], $moved['book']['id'], $moved['permissions']['write']]);
            $this->assertThrows(AccessDeniedException::class, fn () => $contacts->update($id, ['card' => $moved['card'], 'version' => $moved['version']], self::OFFICE));
            $contacts->move($id, $hidden, $moved['version'], self::ADMIN);
            $this->assertThrows(ContactValidationException::class, fn () => $contacts->detail($id, self::OFFICE));
            $this->assertSame(0, $contacts->page(['q' => 'Vertraulich'], self::OFFICE)['total'], 'Ohne Buchrecht nicht in der Übersicht.');
            $this->assertSame(1, $contacts->page(['q' => 'Vertraulich'], self::ADMIN)['total']);
            $this->assertSame(['moved_book', 'moved_book'], array_values(array_filter(array_column($contacts->events($id, self::ADMIN), 'type'), static fn (string $t): bool => $t === 'moved_book')));

            // Monteure: keine Kontaktverwaltung, Pfadregeln verlangen contacts.*.
            $this->assertThrows(AccessDeniedException::class, fn () => $contacts->page([], self::TECHNICIAN));
            $this->assertSame(['contacts.read'], AuthorizationPolicy::required(new Request('GET', '/contacts', [], [], [], '')));
            $this->assertSame(['contacts.read', 'contacts.roles'], AuthorizationPolicy::required(new Request('POST', '/api/contacts/x/customer-role/end', [], [], [], '')));
            $this->assertSame(['contact_books.manage'], AuthorizationPolicy::required(new Request('GET', '/settings/contact-books', [], [], [], '')));

            // Bücher: belegte und Standardbücher bleiben; leere werden archiviert (nicht gelöscht).
            $this->assertThrows(ContactConflictException::class, fn () => $books->remove($hidden, self::ADMIN));
            $this->assertThrows(ContactConflictException::class, fn () => $books->remove($default, self::ADMIN));
            $empty = $books->create(['name' => 'Leer', 'office_access' => 'write'], self::ADMIN);
            $books->remove($empty, self::ADMIN);
            $this->assertTrue($pdo->query('SELECT archived_at FROM contact_books WHERE id = ' . $pdo->quote($empty))->fetchColumn() !== null, 'Entfernt = archiviert.');
            $books->makeDefault($readOnly, self::ADMIN);
            $this->assertSame($readOnly, (string) $pdo->query('SELECT id FROM contact_books WHERE is_default = 1')->fetchColumn());
            // Filter und Reiter der Übersicht.
            self::insertSupplier($pdo, ['name' => 'Großhandel AG']);
            $this->assertSame(1, $contacts->page(['role' => 'supplier'], self::OFFICE)['total']);
            $this->assertSame(0, $contacts->page(['role' => 'customer'], self::OFFICE)['total']);
        });
    }

    public function testPhotosWhenGdIsAvailable(): void
    {
        if (!ContactPhotoService::available()) {
            return; // GD fehlt (lokale Umgebung ohne Docker-Image): Platzhalter, kein Fehler.
        }
        $this->with(function (PDO $pdo, ContactManagementService $contacts): void {
            $id = $contacts->create(['card' => ['kind' => 'individual', 'family_name' => 'Foto']], self::OFFICE);
            $image = imagecreatetruecolor(1600, 900);
            imagefill($image, 0, 0, (int) imagecolorallocate($image, 20, 120, 200));
            ob_start();
            imagepng($image);
            $png = (string) ob_get_clean();
            $contacts->setPhoto($id, $png, $contacts->detail($id, self::OFFICE)['version'], self::OFFICE);
            $thumbnail = $contacts->thumbnail($id, self::OFFICE);
            $this->assertTrue($thumbnail !== null && getimagesizefromstring($thumbnail)[0] === 256, 'Vorschau 256 px.');
            $card = VCardDocument::parse((string) $pdo->query('SELECT vcard FROM contacts WHERE id = ' . $pdo->quote($id))->fetchColumn());
            $this->assertTrue(getimagesizefromstring((string) $card->photoData())[0] === 1024, 'Foto in der vCard auf 1024 px verkleinert.');
            $this->assertThrows(ContactValidationException::class, fn () => $contacts->setPhoto($id, 'kein Bild', $contacts->detail($id, self::OFFICE)['version'], self::OFFICE));
            $contacts->removePhoto($id, $contacts->detail($id, self::OFFICE)['version'], self::OFFICE);
            $this->assertSame([null, 0], [$contacts->thumbnail($id, self::OFFICE), (int) $pdo->query('SELECT COUNT(*) FROM contact_photos')->fetchColumn()]);
        });
    }

    public function testIndexRefresherUpdatesSyncedContactsWithoutTouchingVCard(): void
    {
        $this->with(function (PDO $pdo, ContactManagementService $contacts): void {
            $id = $contacts->create(['card' => ['kind' => 'individual', 'given_name' => 'Eva', 'family_name' => 'Klein',
                'phones' => [['value' => '0711 1', 'type' => 'work'], ['value' => '0170 2', 'type' => 'cell', 'pref' => true]]]], self::OFFICE);
            $before = $pdo->query('SELECT vcard, version, updated_at FROM contacts WHERE id = ' . $pdo->quote($id))->fetch(PDO::FETCH_ASSOC);
            $pdo->exec("UPDATE contacts SET primary_phone = 'veraltet', sort_name = 'x' WHERE id = " . $pdo->quote($id));
            $pdo->exec("DELETE FROM operational_settings WHERE setting_key = 'contacts.index_version'");
            $refresher = new \App\Application\ContactIndexRefresher($pdo);
            $this->assertSame(1, $refresher->refreshIfOutdated());
            $after = $pdo->query('SELECT vcard, version, updated_at, primary_phone, sort_name FROM contacts WHERE id = ' . $pdo->quote($id))->fetch(PDO::FETCH_ASSOC);
            $this->assertSame([$before['vcard'], $before['version'], $before['updated_at']], [$after['vcard'], $after['version'], $after['updated_at']]);
            $this->assertSame(['0170 2', 'Klein, Eva'], [$after['primary_phone'], $after['sort_name']]);
            $detail = $contacts->detail($id, self::OFFICE);
            $this->assertSame('0170 2', $detail['communication']['phones'][0]['value'], 'Detail und Liste nennen dieselbe bevorzugte Nummer.');
            $this->assertSame(-1, $refresher->refreshIfOutdated(), 'Nur einmal je Regelstand.');
        });
    }

    /**
     * Kundenliste (bis Phase 4.5 eigene Seite /customers, jetzt „Kontakte“ mit Rolle Kunde): Blättern,
     * stabile Sortierung, Suche mit Umlauten, Platzhalter maskiert, Kontaktart- und Rollenfilter.
     */
    public function testCustomerListViaContactsPagesSearchesAndSortsStably(): void
    {
        $this->with(function (PDO $pdo, ContactManagementService $contacts): void {
            for ($index = 1; $index <= 30; $index++) {
                $id = self::insertCustomer($pdo, ['customer_number' => sprintf('K%03d', $index), 'company_name' => $index === 7 ? 'Elektro Müller GmbH' : 'Firma ' . $index,
                    'active' => $index !== 30 ? 1 : 0]);
                if ($index === 30) {
                    $pdo->prepare("UPDATE customers SET role_ended_at = '2026-11-01T10:00:00Z' WHERE id = :id")->execute(['id' => $id]);
                }
            }
            self::insertCustomer($pdo, ['customer_number' => 'P001', 'customer_type' => 'private', 'first_name' => 'Paula', 'last_name' => 'Privat']);

            $first = $contacts->page(['role' => 'customer'], self::OFFICE);
            $this->assertSame(30, $first['total'], 'Beendete Kundenrollen sind im Rollenfilter ausgeblendet.');
            $this->assertSame([2, 25], [$first['pageCount'], count($first['items'])]);
            $last = $contacts->page(['role' => 'customer', 'page' => '2'], self::OFFICE);
            $ids = array_merge(array_column($first['items'], 'id'), array_column($last['items'], 'id'));
            $this->assertSame(30, count(array_unique($ids)), 'Seiten überschneiden sich nicht und lassen nichts aus.');
            $this->assertSame($first['items'], $contacts->page(['role' => 'customer'], self::OFFICE)['items'], 'Deterministische Reihenfolge.');
            $beyond = $contacts->page(['role' => 'customer', 'page' => '99', 'per_page' => '10'], self::OFFICE);
            $this->assertSame([3, 10], [$beyond['page'], $beyond['perPage']], 'Seiten hinter dem Ende werden auf die letzte Seite begrenzt.');

            $byNumber = $contacts->page(['role' => 'customer', 'sort' => 'customer_number', 'dir' => 'desc', 'per_page' => '10'], self::OFFICE);
            $this->assertSame(['P001', 'K029'], [$byNumber['items'][0]['customer']['number'], $byNumber['items'][1]['customer']['number']]);
            $this->assertSame('K001', $contacts->page(['role' => 'customer', 'sort' => 'customer_number', 'dir' => 'asc'], self::OFFICE)['items'][0]['customer']['number']);

            $search = $contacts->page(['role' => 'customer', 'q' => 'MÜLLER elektro'], self::OFFICE);
            $this->assertSame([1, 'Elektro Müller GmbH'], [$search['total'], $search['items'][0]['displayName']], 'Suche ignoriert Groß-/Kleinschreibung auch bei Umlauten.');
            $this->assertSame(1, $contacts->page(['role' => 'customer', 'q' => 'K007'], self::OFFICE)['total'], 'Suche über die Kundennummer.');
            $this->assertSame(0, $contacts->page(['role' => 'customer', 'q' => '100%_'], self::OFFICE)['total'], 'LIKE-Platzhalter werden maskiert.');
            $this->assertSame(1, $contacts->page(['role' => 'customer', 'kind' => 'individual'], self::OFFICE)['total'], 'Privatkunden über die Kontaktart.');
            $this->assertSame(31, $contacts->page([], self::OFFICE)['total'], 'Ohne Rollenfilter auch Kontakte mit beendeter Rolle.');
        });
    }

    private function with(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-contact-management-' . bin2hex(random_bytes(6));
        mkdir($tmp . '/documents', 0770, true);
        try {
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            $repository = new ContactRepository($pdo);
            $access = new ContactBookAccess($pdo);
            $service = new ContactService($repository, $access);
            $roles = new BusinessRoleService(new BusinessRoleRepository($pdo), $service, new BusinessPartnerInfo($pdo), new NumberRangeRepository($pdo));
            $contacts = new ContactManagementService($repository, $service, $roles, $access, new ContactPhotoService($repository, new AttachmentStore($tmp . '/documents')));
            $test($pdo, $contacts, new ObjectService(new ObjectRepository($pdo), new NumberRangeRepository($pdo)), new ContactBookService($repository));
        } finally {
            $pdo = null;
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($tmp);
        }
    }
}
