<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\BusinessPartnerInfo;
use App\Application\ContactMigrationService;
use App\Application\ModuleService;
use App\Domain\Contact\VCardDocument;
use App\Http\MaintenanceGate;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Security\ContactBookAccess;
use App\Security\RolePermissions;
use App\Tests\TestCase;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Phase 4.1: Kontaktgrundlage und Migration (docs/CONTACTS_CONCEPT.md, Abschnitt 10).
 *
 * Ausschließlich temporäre SQLite-Datenbanken. Für den Altbestand werden die Migrationen bis 0056
 * in ein temporäres Verzeichnis kopiert, künstliche Altdaten angelegt und danach 0057 ff. ergänzt.
 */
final class ContactMigrationTest extends TestCase
{
    private const NOW = '2026-11-01T08:00:00Z';
    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testFreshInstallationSwitchesWithoutManualSteps(): void
    {
        $tmp = $this->tmp();
        try {
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            $this->assertTrue(ContactMigrationService::isSwitched($pdo), 'Neuinstallation ist sofort umgestellt.');
            $this->assertSame(null, MaintenanceGate::response($pdo, '/'), 'Keine Wartungsseite.');
            $book = $pdo->query('SELECT * FROM contact_books WHERE is_default = 1')->fetch(PDO::FETCH_ASSOC);
            $this->assertSame(['local', 'Calight'], [$book['kind'], $book['name']]);
            $this->assertSame([['office', 'write']], $pdo->query('SELECT role, access FROM contact_book_permissions')->fetchAll(PDO::FETCH_NUM));
            $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM carddav_connections')->fetchColumn());
            $modules = new ModuleService($pdo);
            $this->assertTrue(!$modules->isEnabled('carddav') && !$modules->isEnabled('contacts'), 'CardDAV ist nicht implementiert und aus.');

            // Kunde im neuen Modell: Kontakt + Rolle, Ansprechpartner als Personen, Altspalten leer.
            $customerId = self::insertCustomer($pdo, ['company_name' => 'Neu GmbH', 'street' => 'Weg', 'house_number' => '1', 'postal_code' => '70173',
                'city' => 'Stuttgart', 'email' => 'info@neu.example',
                'addresses' => [['address_type' => 'site', 'label' => 'Baustelle', 'street' => 'Platz', 'house_number' => '2', 'postal_code' => '70174', 'city' => 'Stuttgart']]],
                [['first_name' => 'Ina', 'last_name' => 'Neu', 'function' => 'Einkauf']]);
            $partners = new BusinessPartnerInfo($pdo);
            $customer = $partners->customer($customerId);
            $persons = $partners->contactPersons($customerId);
            $this->assertSame(['Neu GmbH', 'Stuttgart', 'info@neu.example', 'Ina', 'Einkauf', 'Baustelle', 'company'], [$customer['display_name'], $customer['city'],
                $customer['email'], $persons[0]['first_name'], $persons[0]['function'], $customer['addresses'][0]['label'], $customer['customer_type']]);
            $row = $pdo->query("SELECT company_name, street, contact_id FROM customers")->fetch(PDO::FETCH_ASSOC);
            $this->assertSame(['', ''], [$row['company_name'], $row['street']], 'Altspalten bleiben leer.');
            $card = VCardDocument::parse((string) $pdo->query("SELECT vcard FROM contacts WHERE id = " . $pdo->quote($row['contact_id']))->fetchColumn());
            $this->assertSame(['org', 'Neu GmbH', '4.0'], [$card->kind(), $card->organization(), $card->version()]);
            $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM contact_relations WHERE target_contact_id = " . $pdo->quote($row['contact_id']) . ' AND is_primary = 1')->fetchColumn());
            // Kundenart folgt der Kontaktart (customers.customer_type wird nicht mehr gelesen).
            $pdo->prepare("UPDATE contacts SET kind = 'individual' WHERE id = :id")->execute(['id' => $row['contact_id']]);
            $this->assertSame('private', $partners->customer($customerId)['customer_type']);
            $pdo->prepare("UPDATE contacts SET kind = 'org' WHERE id = :id")->execute(['id' => $row['contact_id']]);

            // Schutz des neuen Modells.
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("INSERT INTO customers(id,customer_type,created_at,updated_at) VALUES('x','company','" . self::NOW . "','" . self::NOW . "')"));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE customers SET company_name = 'Alt'"));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("INSERT INTO customer_contacts(id,customer_id,created_at,updated_at) VALUES('x','" . $customerId . "','" . self::NOW . "','" . self::NOW . "')"));
            $this->assertThrows(RuntimeException::class, fn () => (new ContactMigrationService($pdo))->copy('/tmp/x', self::SHA), 'Nach der Umschaltung keine Übernahme mehr.');
            $this->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
        } finally {
            $this->remove($tmp);
        }
    }

    public function testLegacyDataIsMigratedVerifiedAndSwitched(): void
    {
        $this->withLegacy(function (PDO $pdo, string $tmp): void {
            $this->seedLegacy($pdo);

            // Reguläres migrate stoppt geführt vor 0057; keine Teilumschaltung.
            $this->assertMigrateBlocked($pdo, $tmp);
            $this->assertSame(503, MaintenanceGate::response($pdo, '/api/customers')?->status);
            $this->assertSame(503, MaintenanceGate::response($pdo, '/')?->status);

            $service = new ContactMigrationService($pdo, 2);
            $this->assertThrows(RuntimeException::class, fn () => $service->migrate('/backup.sqlite', ''), 'Ohne Sicherungsnachweis keine Übernahme.');
            $result = $service->migrate('/backup.sqlite', self::SHA);
            $this->assertTrue($result['verify']['passed'], 'Prüfung bestanden: ' . json_encode($result['verify']['failures']));
            $this->assertSame(7, $result['copy']['created'], '3 Kunden, 1 Lieferant, 3 Ansprechpartner.');
            $this->assertSame(1, $result['copy']['needsReview'], 'Unvollständiger Kunde braucht Nacharbeit.');
            $this->assertTrue(isset($result['verify']['warnings']['P8']), 'Verwaiste Dokumentverknüpfung nur als Warnung.');

            // Wiederaufnahme: unveränderte Quellen werden übersprungen.
            $again = $service->copy('/backup.sqlite', self::SHA);
            $this->assertSame([0, 0, 7], [$again['created'], $again['updated'], $again['unchanged']]);
            $this->assertTrue(!$service->verifiedAndCurrent(), 'Nach einer Übernahme ist eine neue Prüfung nötig.');
            $this->assertTrue($service->verify()['passed']);

            // Änderung am Altbestand nach der Prüfung: 0057 verweigert, erneute Übernahme aktualisiert.
            $contactOfC1 = (string) $pdo->query("SELECT contact_id FROM contact_migration_map WHERE source_table = 'customers' AND source_id = 'c1'")->fetchColumn();
            $pdo->exec("UPDATE customers SET city = 'Ehningen', updated_at = '2026-11-02T08:00:00Z' WHERE id = 'c1'");
            $this->assertTrue(!$service->verifiedAndCurrent());
            $this->assertMigrateBlocked($pdo, $tmp);
            $changed = $service->migrate('/backup.sqlite', self::SHA);
            $this->assertSame([1, 6, true], [$changed['copy']['updated'], $changed['copy']['unchanged'], $changed['verify']['passed']]);
            $this->assertSame($contactOfC1, (string) $pdo->query("SELECT contact_id FROM contact_migration_map WHERE source_table = 'customers' AND source_id = 'c1'")->fetchColumn(), 'Kontakt-ID bleibt stabil.');

            $before = $this->businessSnapshot($pdo);
            (new Migrator($pdo, $tmp . '/migrations'))->migrate();
            $this->assertTrue(ContactMigrationService::isSwitched($pdo));
            $this->assertSame(null, MaintenanceGate::response($pdo, '/'));
            // Spätere Migrationen dürfen neue Nummernkreise anlegen (z. B. 0067 „billing“); bestehende bleiben unverändert.
            $after = $this->businessSnapshot($pdo);
            // Migration 0085 benennt den Nummernkreis „project“ fachlich in „object“ um (Zähler unverändert).
            $after['numbers'] = array_map(static fn (array $row): array => $row[0] === 'object' ? ['project', $row[1]] : $row, $after['numbers']);
            sort($after['numbers']);
            $codes = array_column($before['numbers'], 0);
            $after['numbers'] = array_values(array_filter($after['numbers'], static fn (array $row): bool => in_array($row[0], $codes, true)));
            $this->assertSame($before, $after, 'IDs, Nummern und Geschäftsreferenzen bleiben unverändert.');

            $partners = new BusinessPartnerInfo($pdo);
            $c1 = $partners->customer('c1');
            $this->assertSame(['10001', 'company', 'Muster GmbH', 'Hauptstraße', '5', '71101', 'Ehningen', 'info@muster.example', '07031 1234', 'DE123', 'Stammkunde'],
                [$c1['customer_number'], $c1['customer_type'], $c1['display_name'], $c1['street'], $c1['house_number'], $c1['postal_code'], $c1['city'], $c1['email'], $c1['phone'], $c1['vat_id'], $c1['notes']]);
            $this->assertSame([['site', 'Lager Nord', 'Industriestr.', '9']], array_map(static fn (array $a): array => [$a['address_type'], $a['label'], $a['street'], $a['house_number']], $c1['addresses']));
            $persons = $partners->contactPersons('c1');
            $this->assertSame([['Anna', 'Einkauf', 'Einkauf', 1], ['Max', 'Bauleiter', 'Bauleitung', 0]],
                array_map(static fn (array $p): array => [$p['first_name'], $p['last_name'], $p['function'], (int) $p['is_primary']], $persons), 'Reihenfolge und Hauptansprechpartner.');
            $this->assertSame('Herr', $persons[1]['salutation']);

            $c2 = $partners->customer('c2');
            $this->assertSame(['private', 'Erika Beispiel', 'Erika', 'Beispiel'], [$c2['customer_type'], $c2['display_name'], $c2['first_name'], $c2['last_name']]);
            $this->assertSame(['Paul'], array_column($partners->contactPersons('c2'), 'first_name'), 'Privatkunde mit Ansprechpartner.');

            $c3 = $partners->customer('c3');
            $this->assertSame(['10003', 'archived', 0], [$c3['display_name'], $c3['contact_status'], $c3['active']], 'Unvollständig und inaktiv: Kundennummer als Name, archiviert.');
            $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM contact_events WHERE event_type = 'needs_review'")->fetchColumn());

            $s1 = $partners->supplier('s1');
            $this->assertSame(['Großhandel Süd', "Frau Berger\nTel. 0711 99", "Frau Berger\nTel. 0711 99", 'L-1', 'KD-77', 'Stuttgart'],
                [$s1['name'], $s1['contact'], $s1['order_recipient'], $s1['supplier_number'], $s1['customer_number'], $s1['city']]);

            // Dokumentverknüpfung zeigt jetzt auf den Personenkontakt; verwaiste bleibt unverändert.
            $max = (string) $pdo->query("SELECT contact_id FROM contact_migration_map WHERE source_table = 'customer_contacts' AND source_id = 'k1'")->fetchColumn();
            $this->assertSame([[$max], ['k-weg']], $pdo->query("SELECT target_id FROM attachment_links WHERE target_type = 'contact' ORDER BY target_id = 'k-weg', target_id")->fetchAll(PDO::FETCH_NUM));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec('DELETE FROM contacts WHERE id = ' . $pdo->quote($max)), 'Verknüpfter Kontakt ist geschützt.');

            // Altdaten bleiben unverändert erhalten (Rücksicherungsgrundlage), sind aber eingefroren.
            $this->assertSame(['Muster GmbH', 2, 1], [(string) $pdo->query("SELECT company_name FROM customers WHERE id = 'c1'")->fetchColumn(),
                (int) $pdo->query("SELECT COUNT(*) FROM customer_contacts WHERE customer_id = 'c1'")->fetchColumn(), (int) $pdo->query('SELECT COUNT(*) FROM customer_addresses')->fetchColumn()]);
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE customers SET company_name = 'X' WHERE id = 'c1'"));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("DELETE FROM customer_contacts WHERE id = 'k1'"));

            // Bestehende Geschäftsprozesse auf neuer Grundlage: Kontaktänderungen über die Kontaktverwaltung
            // (verlustfrei, Versionsprüfung) behalten Ansprechpartner und ihre Kontakt-IDs.
            $partners = new BusinessPartnerInfo($pdo);
            $view = $partners->customer('c1');
            $this->assertSame(['Muster GmbH', 2, 'Lager Nord'], [$view['display_name'], count($partners->contactPersons('c1')), $view['addresses'][0]['label']]);
            $contacts = new \App\Application\ContactService(new \App\Infrastructure\Persistence\ContactRepository($pdo), new ContactBookAccess($pdo));
            $contact = $contacts->require((string) $view['contact_id']);
            $edit = VCardDocument::parse((string) $contact['vcard']);
            $data = $edit->editable();
            $mainIndex = array_search(true, array_column($data['addresses'], 'main'), true);
            $data['addresses'][$mainIndex]['city'] = 'Böblingen';
            $edit->applyEditable($data);
            $contacts->update((string) $view['contact_id'], $edit, (int) $contact['version'], null);
            $edited = $partners->customer('c1');
            $this->assertSame(['Böblingen', 'Lager Nord', 2], [$edited['city'], $edited['addresses'][0]['label'], count($partners->contactPersons('c1'))]);
            $this->assertSame([$max], array_values(array_filter(array_column($partners->contactPersons('c1'), 'id'), static fn (string $id): bool => $id === $max)), 'Ansprechpartner behalten ihre Kontakt-ID.');
            $this->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
        });
    }

    public function testAbortedCopyResumesAndDiscardRestoresStartingPoint(): void
    {
        $this->withLegacy(function (PDO $pdo, string $tmp): void {
            $this->seedLegacy($pdo);
            $service = new ContactMigrationService($pdo, 1);
            // Simulierter Abbruch mitten in der Übernahme (z. B. Container-Neustart).
            $pdo->exec("CREATE TEMP TRIGGER boom BEFORE INSERT ON contacts WHEN NEW.display_name = 'Großhandel Süd' BEGIN SELECT RAISE(ABORT, 'simulierter Abbruch'); END");
            $this->assertThrows(PDOException::class, fn () => $service->copy('/backup.sqlite', self::SHA));
            $this->assertSame(['copy', 'failed'], $pdo->query('SELECT stage, status FROM contact_migration_runs ORDER BY run_no DESC LIMIT 1')->fetch(PDO::FETCH_NUM));
            $this->assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM contacts')->fetchColumn(), 'Bereits übernommene Blöcke bleiben.');
            $this->assertMigrateBlocked($pdo, $tmp);
            $pdo->exec('DROP TRIGGER temp.boom');

            $resumed = $service->migrate('/backup.sqlite', self::SHA);
            $this->assertSame([3, 4, true], [$resumed['copy']['unchanged'], $resumed['copy']['created'], $resumed['verify']['passed']]);

            // Verfälschte Zieldaten werden erkannt; 0057 bleibt gesperrt.
            $pdo->exec("UPDATE contacts SET vcard = replace(vcard, 'Muster GmbH', 'Falsch GmbH') WHERE id = (SELECT contact_id FROM contact_migration_map WHERE source_id = 'c1')");
            $verify = $service->verify();
            $this->assertTrue(!$verify['passed'] && $verify['failures'] !== [], 'Verfälschte vCard muss auffallen: ' . json_encode($verify));
            $this->assertMigrateBlocked($pdo, $tmp);

            // Verwerfen: Ausgangszustand, Altdaten unberührt; danach vollständige Neuübernahme.
            $legacy = $service->legacyFingerprint();
            $discarded = $service->discard();
            $this->assertSame([7, 0, 0], [$discarded['contacts'], (int) $pdo->query('SELECT COUNT(*) FROM contacts')->fetchColumn(), (int) $pdo->query('SELECT COUNT(*) FROM contact_migration_map')->fetchColumn()]);
            $this->assertSame($legacy, $service->legacyFingerprint());
            $fresh = $service->migrate('/backup.sqlite', self::SHA);
            $this->assertSame([7, true], [$fresh['copy']['created'], $fresh['verify']['passed']]);
            (new Migrator($pdo, $tmp . '/migrations'))->migrate();
            $this->assertTrue(ContactMigrationService::isSwitched($pdo));
            $this->assertSame('Muster GmbH', (new BusinessPartnerInfo($pdo))->customer('c1')['display_name']);
            $this->assertThrows(RuntimeException::class, fn () => $service->discard(), 'Nach der Umschaltung kein Verwerfen.');
        });
    }

    public function testFaultyLegacyDataAndVCardEdgeCases(): void
    {
        $this->withLegacy(function (PDO $pdo, string $tmp): void {
            $now = self::NOW;
            // Sonderzeichen, Zeilenumbrüche, Semikolons/Kommas (vCard-Escaping), Emojis, leere Werte.
            $pdo->exec("INSERT INTO customers(id,customer_number,customer_type,company_name,street,house_number,city,notes,created_at,updated_at)
                VALUES('c9','20001','company','Müller; Söhne, \"Bau\" 🏗','Straße\\mit;Semikolon','3a','Köln','Zeile 1
Zeile 2','$now','$now')");
            $pdo->exec("INSERT INTO customer_contacts(id,customer_id,first_name,last_name,function,sort_order,created_at,updated_at) VALUES('k9','c9','','','Hausmeister',0,'$now','$now')");
            $pdo->exec("INSERT INTO suppliers(id,name,contact,created_at,updated_at) VALUES('s9','','','$now','$now')");
            $service = new ContactMigrationService($pdo);
            $result = $service->migrate('/backup.sqlite', self::SHA);
            $this->assertTrue($result['verify']['passed'], json_encode($result['verify']['failures']));
            $this->assertSame(2, $result['copy']['needsReview'], 'Ansprechpartner ohne Namen und Lieferant ohne Namen.');
            (new Migrator($pdo, $tmp . '/migrations'))->migrate();
            $partners = new BusinessPartnerInfo($pdo);
            $c9 = $partners->customer('c9');
            $this->assertSame(['Müller; Söhne, "Bau" 🏗', 'Straße\\mit;Semikolon', '3a', 'Köln', "Zeile 1\nZeile 2"], [$c9['display_name'], $c9['street'], $c9['house_number'], $c9['city'], $c9['notes']]);
            $this->assertSame(['Hausmeister'], array_column($partners->contactPersons('c9'), 'function'));
            $this->assertTrue(trim((string) $partners->supplier('s9')['name']) !== '', 'Ersatzname statt leerem FN.');
        });
    }

    public function testRestoreFromBackupReturnsToLegacyState(): void
    {
        $this->withLegacy(function (PDO $pdo, string $tmp): void {
            $this->seedLegacy($pdo);
            // Sicherung wie contacts:backup (VACUUM INTO) und Rücksicherung durch Ersetzen der Datei.
            $backup = $tmp . '/backup.sqlite';
            $pdo->exec('VACUUM INTO ' . $pdo->quote($backup));
            (new ContactMigrationService($pdo))->migrate($backup, hash_file('sha256', $backup));
            (new Migrator($pdo, $tmp . '/migrations'))->migrate();
            $this->assertTrue(ContactMigrationService::isSwitched($pdo));
            $restored = ConnectionFactory::create($backup);
            $this->assertTrue(!ContactMigrationService::isSwitched($restored), 'Gesicherter Stand ist der Altbestand vor der Umstellung.');
            $this->assertSame([3, 0], [(int) $restored->query('SELECT COUNT(*) FROM customers')->fetchColumn(), (int) $restored->query('SELECT COUNT(*) FROM contacts')->fetchColumn()]);
            $restored = null;
        });
    }

    public function testRolesAndBookPermissions(): void
    {
        $tmp = $this->tmp();
        try {
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            $book = (string) $pdo->query('SELECT id FROM contact_books WHERE is_default = 1')->fetchColumn();
            $access = new ContactBookAccess($pdo);
            $this->assertSame([true, true], [$access->canRead('admin', $book), $access->canWrite('admin', $book)]);
            $this->assertSame([true, true], [$access->canRead('office', $book), $access->canWrite('office', $book)]);
            $this->assertSame([false, false], [$access->canRead('technician', $book), $access->canWrite('technician', $book)]);
            // Buchrecht allein genügt nicht: Monteure haben (noch) kein Rollenrecht contacts.read.
            $pdo->exec("INSERT INTO contact_book_permissions(book_id, role, access) VALUES(" . $pdo->quote($book) . ", 'technician', 'read')");
            $this->assertSame([false, false], [$access->canRead('technician', $book), $access->canWrite('technician', $book)]);
            $pdo->exec('UPDATE contact_book_permissions SET access = \'read\' WHERE role = \'office\'');
            $this->assertSame([true, false], [$access->canRead('office', $book), $access->canWrite('office', $book)]);
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("INSERT INTO contact_book_permissions(book_id, role, access) VALUES(" . $pdo->quote($book) . ", 'admin', 'write')"), 'Admins brauchen keine Buchrechte.');
            $this->assertTrue(RolePermissions::allows('office', 'contacts.read') && RolePermissions::allows('office', 'contacts.write'));
            $this->assertTrue(!RolePermissions::allows('technician', 'contacts.write') && !RolePermissions::allows('office', 'contact_books.manage'));
            $this->assertTrue(RolePermissions::allows('admin', 'contact_books.manage'));
            // Standardbuch ist lokal, nicht archivierbar solange Standard und eindeutig.
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("INSERT INTO contact_books(id,kind,name,is_default,created_at,updated_at) VALUES('b2','local','Zweit',1,'" . self::NOW . "','" . self::NOW . "')"));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("INSERT INTO contact_books(id,kind,name,created_at,updated_at) VALUES('b3','local','calight','" . self::NOW . "','" . self::NOW . "')"), 'Name eindeutig ohne Groß-/Kleinschreibung.');
        } finally {
            $this->remove($tmp);
        }
    }

    // ---------------------------------------------------------------------

    private function seedLegacy(PDO $pdo): void
    {
        $now = self::NOW;
        $pdo->exec("INSERT INTO users(id,username,password_hash,display_name,role,created_at,updated_at) VALUES('u1','buero','x','Büro','office','$now','$now')");
        $pdo->exec("INSERT INTO customers(id,customer_number,customer_type,company_name,street,house_number,postal_code,city,email,phone,website,vat_id,notes,created_at,updated_at)
            VALUES('c1','10001','company','Muster GmbH','Hauptstraße','5','71101','Schönaich','info@muster.example','07031 1234','https://muster.example','DE123','Stammkunde','$now','$now')");
        $pdo->exec("INSERT INTO customers(id,customer_number,customer_type,first_name,last_name,street,city,created_at,updated_at) VALUES('c2','10002','private','Erika','Beispiel','Gasse 1','Böblingen','$now','$now')");
        $pdo->exec("INSERT INTO customers(id,customer_number,customer_type,active,created_at,updated_at) VALUES('c3','10003','company',0,'$now','$now')");
        $pdo->exec("INSERT INTO customer_contacts(id,customer_id,salutation,first_name,last_name,function,email,sort_order,created_at,updated_at) VALUES('k1','c1','Herr','Max','Bauleiter','Bauleitung','max@muster.example',1,'$now','$now')");
        $pdo->exec("INSERT INTO customer_contacts(id,customer_id,first_name,last_name,function,phone,sort_order,created_at,updated_at) VALUES('k2','c1','Anna','Einkauf','Einkauf','0711 1',0,'$now','$now')");
        $pdo->exec("INSERT INTO customer_contacts(id,customer_id,first_name,last_name,mobile,sort_order,created_at,updated_at) VALUES('k3','c2','Paul','Beispiel','0170 1',0,'$now','$now')");
        $pdo->exec("INSERT INTO customer_addresses(id,customer_id,address_type,label,street,house_number,postal_code,city,created_at,updated_at) VALUES('a1','c1','site','Lager Nord','Industriestr.','9','71101','Schönaich','$now','$now')");
        $pdo->exec("INSERT INTO suppliers(id,supplier_number,name,contact,street,house_number,postal_code,city,customer_number,created_at,updated_at)
            VALUES('s1','L-1','Großhandel Süd','Frau Berger
Tel. 0711 99','Lagerweg','2','70173','Stuttgart','KD-77','$now','$now')");
        $pdo->exec("INSERT INTO orders(id,order_number,customer_id,order_type,title,order_date,created_at,updated_at) VALUES('o1','A1','c1','regie','Regie','2026-03-01','$now','$now')");
        $pdo->exec("INSERT INTO attachments(id,original_name,mime_type,size_bytes,sha256,storage_path,uploaded_by_user_id,created_at) VALUES('at1','plan.pdf','application/pdf',10,'x','attachments/at1.pdf','u1','$now')");
        $pdo->exec("INSERT INTO attachment_links(attachment_id,target_type,target_id,created_by_user_id,created_at) VALUES('at1','contact','k1','u1','$now')");
        $pdo->exec("INSERT INTO attachment_links(attachment_id,target_type,target_id,created_by_user_id,created_at) VALUES('at1','contact','k-weg','u1','$now')");
        $pdo->exec("INSERT INTO attachment_links(attachment_id,target_type,target_id,created_by_user_id,created_at) VALUES('at1','customer','c1','u1','$now')");
    }

    private function assertMigrateBlocked(PDO $pdo, string $tmp): void
    {
        try {
            (new Migrator($pdo, $tmp . '/migrations'))->migrate();
        } catch (PDOException $exception) {
            $this->assertTrue(str_contains($exception->getMessage(), 'calight_contacts_not_verified'), $exception->getMessage());
            $this->assertTrue(!ContactMigrationService::isSwitched($pdo), 'Keine Teilumschaltung.');
            $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name LIKE 'customers_contact_required%'")->fetchColumn());
            $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM customers WHERE contact_id IS NOT NULL')->fetchColumn());
            return;
        }
        throw new RuntimeException('Migration 0057 hätte die Umschaltung verweigern müssen.');
    }

    /** @return array<string,mixed> */
    private function businessSnapshot(PDO $pdo): array
    {
        return [
            'customers' => $pdo->query('SELECT id, customer_number, active FROM customers ORDER BY id')->fetchAll(PDO::FETCH_NUM),
            'suppliers' => $pdo->query('SELECT id, supplier_number FROM suppliers ORDER BY id')->fetchAll(PDO::FETCH_NUM),
            'orders' => $pdo->query('SELECT id, order_number, customer_id FROM orders ORDER BY id')->fetchAll(PDO::FETCH_NUM),
            'links' => $pdo->query("SELECT target_id FROM attachment_links WHERE target_type = 'customer'")->fetchAll(PDO::FETCH_NUM),
            'numbers' => $pdo->query('SELECT code, next_counter FROM number_ranges ORDER BY code')->fetchAll(PDO::FETCH_NUM),
        ];
    }

    /** Datenbank mit Migrationen bis 0056 (Altbestand), 0057 ff. liegen danach im selben Verzeichnis. */
    private function withLegacy(callable $test): void
    {
        $tmp = $this->tmp();
        mkdir($tmp . '/migrations', 0770, true);
        $later = [];
        try {
            foreach (glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: [] as $file) {
                if (strcmp(basename($file), '0057') < 0) {
                    copy($file, $tmp . '/migrations/' . basename($file));
                } else {
                    $later[] = $file;
                }
            }
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, $tmp . '/migrations'))->migrate();
            foreach ($later as $file) {
                copy($file, $tmp . '/migrations/' . basename($file));
            }
            $test($pdo, $tmp);
            $pdo = null;
        } finally {
            $this->remove($tmp);
        }
    }

    private function tmp(): string
    {
        $tmp = sys_get_temp_dir() . '/calight-contacts-' . bin2hex(random_bytes(6));
        mkdir($tmp, 0770, true);
        return $tmp;
    }

    private function remove(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }
        if (is_file($path) || is_link($path)) {
            unlink($path);
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->remove($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
}
