<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\BusinessPartnerInfo;
use App\Application\BusinessRoleService;
use App\Application\CardDav\CardDavBookService;
use App\Application\CardDav\CardDavConnectionService;
use App\Application\CardDav\CardDavContactWriter;
use App\Application\CardDav\CardDavSyncService;
use App\Application\ContactManagementService;
use App\Application\ContactPhotoService;
use App\Application\ContactService;
use App\Application\ModuleService;
use App\Domain\Contact\ContactConflictException;
use App\Domain\Contact\ContactRemoteException;
use App\Http\AccessDeniedException;
use App\Http\Request;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\AttachmentStore;
use App\Infrastructure\Persistence\BusinessRoleRepository;
use App\Infrastructure\Persistence\ContactRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Infrastructure\Security\SecretBox;
use App\Infrastructure\WebDav\WebDavClient;
use App\Infrastructure\WebDav\WebDavException;
use App\Security\AuthorizationPolicy;
use App\Security\ContactBookAccess;
use App\Tests\TestCase;
use PDO;

/**
 * Phase 4.4.3: schreibender CardDAV-Zugriff gegen einen simulierten, zustandsbehafteten Server
 * (PUT mit If-None-Match/If-Match, DELETE, GET/multiget, Normalisierung, Fehler und unklare
 * Ausgänge). Es findet keine echte Netzwerkverbindung statt.
 */
final class CardDavWriteTest extends TestCase
{
    private const ADMIN = ['id' => 'u-admin', 'role' => 'admin'];
    private const OFFICE = ['id' => 'u-office', 'role' => 'office'];
    private const BOOK_URL = 'http://radicale.lan:5232/anna/kontakte/';
    private const HREF = '/anna/kontakte/';
    private const ID_A = '0b8e7a52-3c1d-4e6f-9a2b-1c3d5e7f9a01';
    private const ID_B = '0b8e7a52-3c1d-4e6f-9a2b-1c3d5e7f9a02';
    private const ID_C = '0b8e7a52-3c1d-4e6f-9a2b-1c3d5e7f9a03';

    public function testCreateIsIdempotentKeepsBusinessDataLocalAndSurvivesSync(): void
    {
        $this->withWriter(function (array $env, array &$server): void {
            $bookId = $env['bookId'];
            $id = $env['contacts']->create(['book_id' => $bookId, 'client_id' => self::ID_A, 'customer_role' => true, 'card' => [
                'kind' => 'individual', 'given_name' => 'Nina', 'family_name' => 'Neu',
                'emails' => [['value' => 'nina@example.org', 'type' => 'work', 'pref' => true]],
                'phones' => [['value' => '+49 30 5', 'type' => 'work', 'pref' => true]],
            ]], self::ADMIN);
            $this->assertSame(self::ID_A, $id, 'Die Editor-ID wird zur Kontakt-ID.');
            $href = self::HREF . self::ID_A . '.vcf';
            $this->assertTrue(isset($server['cards'][$href]), 'Ressource auf dem Server angelegt.');
            $put = $this->writes($server, 'PUT')[0];
            $this->assertSame('*', $put['headers']['If-None-Match'] ?? null, 'Anlage nur ohne vorhandene Ressource.');
            $this->assertSame(false, isset($put['headers']['If-Match']));
            $number = (string) $env['pdo']->query("SELECT customer_number FROM customers WHERE contact_id = '{$id}'")->fetchColumn();
            $this->assertTrue($number !== '' && !str_contains($put['body'], $number), 'Kundennummer nie in der vCard.');
            $this->assertTrue(!preg_match('/customer|supplier|kunde|lieferant/i', $put['body']), 'Keine Geschäftsdaten in der vCard.');

            $contact = $this->row($env['pdo'], $id);
            $mapping = $this->mapping($env['pdo'], $id);
            $this->assertSame([$bookId, $server['cards'][$href]['data']], [$contact['book_id'], $contact['vcard']], 'Serverfassung (normalisiert) übernommen.');
            $this->assertTrue(str_contains($contact['vcard'], 'X-SERVER-NORMALIZED'), 'Normalisierung des Servers respektiert.');
            $this->assertSame([$href, $server['cards'][$href]['etag'], ''], [$mapping['href'], $mapping['etag'], $mapping['issue']]);

            // Wiederholte Anfrage (Doppelklick, erneutes Senden): kein zweiter Kontakt, keine zweite Rolle.
            $before = count($server['writes']);
            $this->assertSame($id, $env['contacts']->create(['book_id' => $bookId, 'client_id' => self::ID_A, 'customer_role' => true,
                'card' => ['kind' => 'individual', 'given_name' => 'Nina', 'family_name' => 'Neu']], self::ADMIN));
            $this->assertSame($before, count($server['writes']), 'Keine zweite Anlage auf dem Server.');
            $this->assertSame(1, (int) $env['pdo']->query("SELECT COUNT(*) FROM customers WHERE contact_id = '{$id}'")->fetchColumn());

            // Abgleich danach: keine Dublette, Identität und Rolle bleiben.
            $result = $env['sync']->syncManually($bookId, self::ADMIN);
            $this->assertSame(0, $result['summary']['created'], $result['message']);
            $this->assertSame(count($server['cards']), $this->count($env['pdo'], $bookId), 'Ein Kontakt je Serverressource.');
            $this->assertSame('active', $this->row($env['pdo'], $id)['status']);

            // vCard-3.0-Buch: Anlage in Version 3.0.
            $env['pdo']->exec("UPDATE contact_books SET vcard_version = '3.0' WHERE id = '{$bookId}'");
            $three = $env['contacts']->create(['book_id' => $bookId, 'client_id' => self::ID_B, 'card' => ['kind' => 'org', 'organization' => 'Drei GmbH']], self::ADMIN);
            $this->assertTrue(str_contains($server['cards'][self::HREF . $three . '.vcf']['data'], "VERSION:3.0\r\n"), 'Version des Buchs.');
            $this->assertIntegrity($env['pdo']);
        });
    }

    public function testEditPreservesForeignDataAndDetectsConflicts(): void
    {
        $this->withWriter(function (array $env, array &$server): void {
            $bookId = $env['bookId'];
            $photo = 'PHOTO;ENCODING=b;TYPE=PNG:iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
            $apple = "BEGIN:VCARD\r\nVERSION:3.0\r\nPRODID:-//Apple Inc.//iOS 17//EN\r\nN:Apfel;Anna;;;\r\nFN:Anna Apfel\r\nitem1.TEL;type=pref:+49 30 1\r\n"
                . "item1.X-ABLabel:_\$!<Assistant>!\$_\r\nTEL;type=CELL:+49 170 2\r\nEMAIL;type=INTERNET:anna@apfel.de\r\nX-APPLE-UNKNOWN;X-P=1:bleibt\r\n"
                . $photo . "\r\nUID:apple-anna\r\nEND:VCARD\r\n";
            $this->serverPut($server, 'apple.vcf', $apple);
            $env['sync']->syncManually($bookId, self::ADMIN);
            $contact = $this->byUid($env['pdo'], $bookId, 'apple-anna');
            $detail = $env['contacts']->detail($contact['id'], self::ADMIN);
            $this->assertSame([true, true, true], [$detail['permissions']['write'], $detail['permissions']['serverDelete'], $detail['permissions']['remoteRefresh']]);

            // Nur die Notiz ändern: alle übrigen Zeilen bleiben byteweise (entfaltet) erhalten.
            $card = $detail['card'];
            $card['note'] = 'Rückruf erbeten';
            $etag = $this->mapping($env['pdo'], $contact['id'])['etag'];
            $env['contacts']->update($contact['id'], ['card' => $card, 'version' => $detail['version']], self::ADMIN);
            $put = $this->writes($server, 'PUT')[0];
            $this->assertSame($etag, $put['headers']['If-Match'] ?? null, 'Änderung nur mit If-Match.');
            $sent = $this->lines($put['body']);
            foreach (['item1.TEL', 'item1.X-ABLabel', 'X-APPLE-UNKNOWN;X-P=1:bleibt', 'iVBORw0KGgo', 'UID:apple-anna', 'VERSION:3.0', 'TEL;type=CELL'] as $needle) {
                $this->assertTrue((bool) array_filter($sent, static fn (string $line): bool => stripos($line, $needle) !== false), 'Erhalten: ' . $needle);
            }
            $this->assertTrue((bool) array_filter($sent, static fn (string $line): bool => str_starts_with($line, 'NOTE:Rückruf erbeten')), 'Änderung übertragen.');
            $stored = $this->row($env['pdo'], $contact['id']);
            $this->assertSame($server['cards'][self::HREF . 'apple.vcf']['data'], $stored['vcard'], 'Cache = Serverfassung.');
            $this->assertSame($server['cards'][self::HREF . 'apple.vcf']['etag'], $this->mapping($env['pdo'], $contact['id'])['etag'], 'Neuer ETag.');

            // Speichern ohne Änderung: keine Anfrage.
            $server['writes'] = [];
            $detail = $env['contacts']->detail($contact['id'], self::ADMIN);
            $env['contacts']->update($contact['id'], ['card' => $detail['card'], 'version' => $detail['version']], self::ADMIN);
            $this->assertSame(0, count($this->writes($server, 'PUT')), 'Unveränderte Fassung wird nicht gesendet.');

            // Gleichzeitige Änderung auf dem Server (z. B. Thunderbird): 412, Serverstand geladen, nichts überschrieben.
            $foreign = str_replace('FN:Anna Apfel', 'FN:Anna Apfel-Fremd', $server['cards'][self::HREF . 'apple.vcf']['data']);
            $this->serverPut($server, 'apple.vcf', $foreign);
            $stale = $env['contacts']->detail($contact['id'], self::ADMIN);
            $stale['card']['title'] = 'Einkauf';
            $error = $this->remoteError(fn () => $env['contacts']->update($contact['id'], ['card' => $stale['card'], 'version' => $stale['version']], self::ADMIN));
            $this->assertSame('changed', $error->reason);
            $this->assertSame($foreign, $server['cards'][self::HREF . 'apple.vcf']['data'], 'Fremde Änderung nicht überschrieben.');
            $this->assertSame($foreign, $this->row($env['pdo'], $contact['id'])['vcard'], 'Serverstand nach Konflikt geladen.');
            $this->assertSame($contact['id'], $this->byUid($env['pdo'], $bookId, 'apple-anna')['id'], 'Identität bleibt.');

            // Lokaler Versionskonflikt (veraltete Editorversion): ohne Serverzugriff abgelehnt.
            $server['writes'] = [];
            $this->assertThrows(ContactConflictException::class, fn () => $env['contacts']->update($contact['id'], ['card' => $stale['card'], 'version' => $stale['version']], self::ADMIN));
            $this->assertSame([], $server['writes']);

            // Foto ändern und entfernen geht über denselben Weg (If-Match), andere Daten bleiben.
            if (ContactPhotoService::available()) {
                $fresh = $env['contacts']->detail($contact['id'], self::ADMIN);
                $env['contacts']->removePhoto($contact['id'], $fresh['version'], self::ADMIN);
                $data = $server['cards'][self::HREF . 'apple.vcf']['data'];
                $this->assertTrue(!str_contains($data, 'PHOTO') && str_contains($data, 'X-APPLE-UNKNOWN'), 'Foto entfernt, Rest erhalten.');
            }
            $this->assertIntegrity($env['pdo']);
        });
    }

    public function testUnclearOutcomesErrorsAndRetriesWithoutDuplicates(): void
    {
        $this->withWriter(function (array $env, array &$server): void {
            $bookId = $env['bookId'];
            // Anlage: Zeitüberschreitung NACH dem Speichern → unklar; erneutes Senden übernimmt die Ressource (412 + gleiche UID).
            $server['faults'] = ['timeout-after'];
            $error = $this->remoteError(fn () => $env['contacts']->create(['book_id' => $bookId, 'client_id' => self::ID_A, 'card' => ['kind' => 'individual', 'given_name' => 'Ute', 'family_name' => 'Unklar']], self::ADMIN));
            $this->assertSame('unknown', $error->reason);
            $this->assertSame(null, $env['pdo']->query("SELECT id FROM contacts WHERE id = '" . self::ID_A . "'")->fetchColumn() ?: null, 'Ohne Bestätigung kein lokaler Kontakt.');
            $env['contacts']->create(['book_id' => $bookId, 'client_id' => self::ID_A, 'card' => ['kind' => 'individual', 'given_name' => 'Ute', 'family_name' => 'Unklar']], self::ADMIN);
            $this->assertSame(1, count(array_filter(array_keys($server['cards']), static fn (string $href): bool => str_contains($href, self::ID_A))), 'Keine Dublette auf dem Server.');
            $this->assertSame(self::ID_A, $this->row($env['pdo'], self::ID_A)['id']);

            // Anlage: 502 VOR dem Speichern → unklar; erneutes Senden legt genau einmal an.
            $server['faults'] = [502];
            $this->assertSame('unknown', $this->remoteError(fn () => $env['contacts']->create(['book_id' => $bookId, 'client_id' => self::ID_B, 'card' => ['kind' => 'org', 'organization' => 'Bad Gateway AG']], self::ADMIN))->reason);
            $env['contacts']->create(['book_id' => $bookId, 'client_id' => self::ID_B, 'card' => ['kind' => 'org', 'organization' => 'Bad Gateway AG']], self::ADMIN);
            $this->assertTrue(isset($server['cards'][self::HREF . self::ID_B . '.vcf']), 'Angelegt.');

            // Verbindung abgelehnt / 403: nichts geändert, Eingaben bleiben beim Benutzer.
            $server['faults'] = ['refused'];
            $this->assertSame('unreachable', $this->remoteError(fn () => $env['contacts']->create(['book_id' => $bookId, 'client_id' => self::ID_C, 'card' => ['kind' => 'org', 'organization' => 'Nie']], self::ADMIN))->reason);
            $server['faults'] = [403];
            $this->assertSame('denied', $this->remoteError(fn () => $env['contacts']->create(['book_id' => $bookId, 'client_id' => self::ID_C, 'card' => ['kind' => 'org', 'organization' => 'Nie']], self::ADMIN))->reason);
            $this->assertSame(false, $env['pdo']->query("SELECT id FROM contacts WHERE id = '" . self::ID_C . "'")->fetchColumn());

            // Änderung: Zeitüberschreitung nach dem Speichern → Zuordnung als unklar markiert, kein erneutes Schreiben ohne Serverstand.
            $detail = $env['contacts']->detail(self::ID_A, self::ADMIN);
            $detail['card']['title'] = 'Leitung';
            $server['faults'] = ['timeout-after'];
            $this->assertSame('unknown', $this->remoteError(fn () => $env['contacts']->update(self::ID_A, ['card' => $detail['card'], 'version' => $detail['version']], self::ADMIN))->reason);
            $mapping = $this->mapping($env['pdo'], self::ID_A);
            $this->assertSame(['', CardDavContactWriter::UNCLEAR_ISSUE], [$mapping['etag'], $mapping['issue']]);
            $server['writes'] = [];
            $again = $env['contacts']->detail(self::ID_A, self::ADMIN);
            $again['card']['title'] = 'Leitung 2';
            $this->assertSame('reload', $this->remoteError(fn () => $env['contacts']->update(self::ID_A, ['card' => $again['card'], 'version' => $again['version']], self::ADMIN))->reason);
            $this->assertSame([], $server['writes'], 'Ohne bekannten Serverstand wird nicht geschrieben.');
            $this->assertSame('updated', $env['contacts']->refresh(self::ID_A, self::ADMIN), 'Serverstand geladen.');
            $mapping = $this->mapping($env['pdo'], self::ID_A);
            $this->assertSame([$server['cards'][$mapping['href']]['etag'], ''], [$mapping['etag'], $mapping['issue']]);
            $this->assertTrue(str_contains($this->row($env['pdo'], self::ID_A)['vcard'], 'Leitung'), 'Tatsächlich gespeicherte Fassung übernommen.');

            // Serverfehler 500: eindeutig nicht gespeichert, Stand unverändert.
            $fresh = $env['contacts']->detail(self::ID_A, self::ADMIN);
            $fresh['card']['title'] = 'Fehler';
            $server['faults'] = [500];
            $this->assertSame('failed', $this->remoteError(fn () => $env['contacts']->update(self::ID_A, ['card' => $fresh['card'], 'version' => $fresh['version']], self::ADMIN))->reason);
            $this->assertTrue(!str_contains($server['cards'][$mapping['href']]['data'], 'Fehler') && $this->mapping($env['pdo'], self::ID_A)['etag'] !== '', 'Nichts verändert.');

            // Abgleich danach: keine Dubletten.
            $env['sync']->syncManually($bookId, self::ADMIN);
            $this->assertSame(count($server['cards']), $this->count($env['pdo'], $bookId));
            $this->assertIntegrity($env['pdo']);
        });
    }

    public function testPermissionsReadOnlyBooksAndBlockedStates(): void
    {
        $this->withWriter(function (array $env, array &$server): void {
            $bookId = $env['bookId'];
            $this->serverPut($server, 'a.vcf', "BEGIN:VCARD\r\nVERSION:4.0\r\nUID:uid-a\r\nFN:Anna Extern\r\nN:Extern;Anna;;;\r\nEND:VCARD\r\n");
            $env['sync']->syncManually($bookId, self::ADMIN);
            $contact = $this->byUid($env['pdo'], $bookId, 'uid-a');
            $edit = fn (array $actor): mixed => $env['contacts']->update($contact['id'], ['card' => ['kind' => 'individual', 'given_name' => 'X', 'family_name' => 'Y'],
                'version' => (int) $this->row($env['pdo'], $contact['id'])['version']], $actor);
            $server['writes'] = [];

            // Büro mit Buchrecht „Lesen“, Schreibfreigabe erteilt: Administratoren schreiben, das Büro nicht.
            $env['pdo']->exec("UPDATE contact_book_permissions SET access = 'read' WHERE book_id = '{$bookId}'");
            $this->assertSame(false, $env['contacts']->detail($contact['id'], self::OFFICE)['permissions']['write']);
            $this->assertSame(true, $env['contacts']->detail($contact['id'], self::ADMIN)['permissions']['write'], 'Administrator schreibt trotz Büro-Leserecht.');
            $this->assertThrows(AccessDeniedException::class, fn () => $edit(self::OFFICE));
            // Ohne Schreibfreigabe des Buchs auch für Administratoren schreibgeschützt.
            $env['pdo']->exec("UPDATE contact_books SET write_enabled = 0 WHERE id = '{$bookId}'");
            $this->assertThrows(AccessDeniedException::class, fn () => $edit(self::ADMIN));
            $this->assertThrows(AccessDeniedException::class, fn () => $env['contacts']->create(['book_id' => $bookId, 'card' => ['kind' => 'org', 'organization' => 'X']], self::ADMIN));
            $this->assertSame('Schreiben auf dem Server ist für dieses Kontaktbuch nicht freigegeben.', $env['contacts']->detail($contact['id'], self::ADMIN)['permissions']['readOnlyReason']);
            $env['pdo']->exec("UPDATE contact_books SET write_enabled = 1 WHERE id = '{$bookId}'");
            $env['pdo']->exec("UPDATE contact_book_permissions SET access = 'write' WHERE book_id = '{$bookId}'");

            // Server erlaubt nur Lesen, Buch pausiert, Modul aus, Abgleich ausstehend: schreibgeschützt mit Grund.
            $sql = static fn (string $statement): \Closure => static fn () => $env['pdo']->exec($statement);
            foreach ([
                'Server nur lesend' => [$sql("UPDATE contact_books SET remote_access = 'read' WHERE id = '{$bookId}'"), $sql("UPDATE contact_books SET remote_access = 'unknown' WHERE id = '{$bookId}'")],
                'Buch pausiert' => [$sql("UPDATE contact_books SET paused_at = '2026-12-01T00:00:00Z' WHERE id = '{$bookId}'"), $sql("UPDATE contact_books SET paused_at = NULL WHERE id = '{$bookId}'")],
                'Modul aus' => [static fn () => $env['modules']->setEnabled('carddav', false, true, self::ADMIN), static fn () => $env['modules']->setEnabled('carddav', true, true, self::ADMIN)],
                'nie abgeglichen' => [$sql("UPDATE contact_books SET last_sync_success_at = NULL WHERE id = '{$bookId}'"), null],
            ] as $label => [$block, $unblock]) {
                $block();
                $detail = $env['contacts']->detail($contact['id'], self::OFFICE);
                $this->assertSame(false, $detail['permissions']['write'], $label);
                $this->assertTrue(is_string($detail['permissions']['readOnlyReason']) && $detail['permissions']['readOnlyReason'] !== '', 'Grund: ' . $label);
                $this->assertThrows(AccessDeniedException::class, fn () => $edit(self::OFFICE));
                // Archivieren bleibt eine lokale Angabe und braucht den Server nicht.
                $env['contacts']->setArchived($contact['id'], true, self::OFFICE);
                $env['contacts']->setArchived($contact['id'], false, self::OFFICE);
                if ($unblock !== null) {
                    $unblock();
                }
            }
            $this->assertSame([], $server['writes'], 'Gesperrte Zustände senden nichts.');

            // Monteure: kein Zugriff; Routen verlangen contacts.write.
            $this->assertThrows(AccessDeniedException::class, fn () => $edit(['id' => 'u-technician', 'role' => 'technician']));
            $this->assertSame(['contacts.read', 'contacts.write'], AuthorizationPolicy::required(new Request('POST', '/api/contacts/x/refresh', [], [], [], '')));
        });
    }

    /**
     * Phase 4.5: Partnerauswahl und Kontaktanlage verwenden dasselbe wirksame Standardbuch und dieselbe
     * Schreibprüfung. Bei abgeschaltetem Modul keine stille lokale Neuanlage und kein Serverzugriff;
     * das externe Standardbuch bleibt für die Reaktivierung gespeichert.
     */
    public function testExternalDefaultBookIsSharedByPickerAndCreationAndKeptWhileModuleIsOff(): void
    {
        $this->withWriter(function (array $env, array &$server): void {
            $bookId = $env['bookId'];
            $pdo = $env['pdo'];
            $localBook = $this->localBook($pdo);
            $access = new ContactBookAccess($pdo, $env['sync']->writeBlocker(...));
            $picker = new \App\Application\ContactPickerService($pdo, new BusinessPartnerInfo($pdo), $access,
                new ContactService(new ContactRepository($pdo), new ContactBookAccess($pdo)));
            $pdo->exec("INSERT INTO operational_settings (setting_key, setting_value, updated_by_user_id, updated_at) VALUES ('contacts.new_contact_book', '{$bookId}', 'u-admin', '2026-12-01T00:00:00Z')");

            // Beschreibbares externes Standardbuch: Schnellanlage angeboten, Anlage landet extern.
            $this->assertSame(true, $picker->search('offers', '', self::OFFICE)['capabilities']['create']);
            $id = $env['contacts']->create(['client_id' => self::ID_A, 'customer_role' => true, 'card' => ['kind' => 'org', 'organization' => 'Standard AG']], self::OFFICE);
            $this->assertSame($bookId, $this->row($pdo, $id)['book_id']);
            $this->assertSame(1, count($this->writes($server, 'PUT')), 'Eine Ressource angelegt.');
            $vcard = $server['cards'][$this->mapping($pdo, $id)['href']]['data'] ?? '';
            $number = (string) $pdo->query("SELECT customer_number FROM customers WHERE contact_id = '{$id}'")->fetchColumn();
            // Nur ganze Werte prüfen: kurze Nummern können zufällig in UID oder REV vorkommen.
            $this->assertTrue($number !== '' && is_string($vcard) && $vcard !== '' && preg_match('/[:;]' . preg_quote($number, '/') . '\r?$/m', $vcard) !== 1, 'Kundennummer bleibt lokal.');

            // Modul aus: keine Schnellanlage, Anlage ohne Buchwahl wird abgelehnt (nichts lokal, nichts extern).
            $env['modules']->setEnabled('carddav', false, true, self::ADMIN);
            $server['writes'] = [];
            $contacts = (int) $pdo->query('SELECT COUNT(*) FROM contacts')->fetchColumn();
            $this->assertSame(false, $picker->search('offers', '', self::OFFICE)['capabilities']['create'], 'Partnerauswahl bietet keine Anlage an.');
            $this->assertThrows(ContactConflictException::class, fn () => $env['contacts']->create(['client_id' => self::ID_B, 'card' => ['kind' => 'org', 'organization' => 'Still Lokal']], self::OFFICE));
            $this->assertSame([$contacts, []], [(int) $pdo->query('SELECT COUNT(*) FROM contacts')->fetchColumn(), $server['writes']], 'Keine Anlage, kein Serverzugriff.');
            // Bewusste Wahl eines beschreibbaren lokalen Buchs bleibt möglich.
            $local = $env['contacts']->create(['book_id' => $localBook, 'client_id' => self::ID_B, 'card' => ['kind' => 'org', 'organization' => 'Bewusst Lokal']], self::OFFICE);
            $this->assertSame([$localBook, []], [$this->row($pdo, $local)['book_id'], $server['writes']]);
            $books = array_column($env['contacts']->books(self::OFFICE), null, 'id');
            $this->assertSame([true, false, true], [$books[$bookId]['isDefault'], $books[$bookId]['canWrite'], $books[$localBook]['canWrite']], 'Externes Standardbuch sichtbar, aber nicht beschreibbar.');
            $this->assertSame($bookId, (string) $pdo->query("SELECT setting_value FROM operational_settings WHERE setting_key = 'contacts.new_contact_book'")->fetchColumn(), 'Einstellung bleibt für die Reaktivierung.');

            // Modul wieder an: externes Standardbuch wieder wirksam.
            $env['modules']->setEnabled('carddav', true, true, self::ADMIN);
            $this->assertSame(true, $picker->search('offers', '', self::OFFICE)['capabilities']['create']);
        });
    }

    public function testDeleteMoveAndTakeOverKeepIdentityRolesAndHistory(): void
    {
        $this->withWriter(function (array $env, array &$server): void {
            $bookId = $env['bookId'];
            $localBook = $this->localBook($env['pdo']);

            // Löschen ohne Bezüge: DELETE mit If-Match, danach lokal entfernt.
            $id = $env['contacts']->create(['book_id' => $bookId, 'client_id' => self::ID_A, 'card' => ['kind' => 'individual', 'given_name' => 'Lea', 'family_name' => 'Lösch']], self::ADMIN);
            $etag = $this->mapping($env['pdo'], $id)['etag'];
            $env['contacts']->delete($id, (int) $this->row($env['pdo'], $id)['version'], self::ADMIN);
            $delete = $this->writes($server, 'DELETE')[0];
            $this->assertSame($etag, $delete['headers']['If-Match'] ?? null);
            $this->assertSame([false, null], [isset($server['cards'][self::HREF . $id . '.vcf']), $this->rowOrNull($env['pdo'], $id)]);

            // Mit Geschäftsrolle: Löschen abgelehnt, kein Serverzugriff; Archivieren ändert den Server nicht.
            $kunde = $env['contacts']->create(['book_id' => $bookId, 'client_id' => self::ID_B, 'customer_role' => true, 'card' => ['kind' => 'org', 'organization' => 'Kunde AG']], self::ADMIN);
            $server['writes'] = [];
            $this->assertThrows(ContactConflictException::class, fn () => $env['contacts']->delete($kunde, (int) $this->row($env['pdo'], $kunde)['version'], self::ADMIN));
            $this->assertSame([], $server['writes']);
            $customerId = (string) $env['pdo']->query("SELECT id FROM customers WHERE contact_id = '{$kunde}'")->fetchColumn();

            // CardDAV → lokal (Übernahme): gleiche ID und Rolle, danach DELETE auf dem Server.
            $notice = $env['contacts']->move($kunde, $localBook, (int) $this->row($env['pdo'], $kunde)['version'], self::ADMIN);
            $this->assertSame(null, $notice);
            $this->assertSame([$localBook, null], [$this->row($env['pdo'], $kunde)['book_id'], $this->mappingOrNull($env['pdo'], $kunde)]);
            $this->assertSame($kunde, (string) $env['pdo']->query("SELECT contact_id FROM customers WHERE id = '{$customerId}'")->fetchColumn(), 'Rolle bleibt.');
            $this->assertSame(false, isset($server['cards'][self::HREF . $kunde . '.vcf']), 'Quelle erst nach Übernahme entfernt.');

            // Lokal → CardDAV (Veröffentlichen): gleiche ID, Rolle und Geschichte; Ressource angelegt.
            $events = (int) $env['pdo']->query("SELECT COUNT(*) FROM contact_events WHERE contact_id = '{$kunde}'")->fetchColumn();
            $env['contacts']->move($kunde, $bookId, (int) $this->row($env['pdo'], $kunde)['version'], self::ADMIN);
            $this->assertSame($bookId, $this->row($env['pdo'], $kunde)['book_id']);
            $this->assertTrue($this->mappingOrNull($env['pdo'], $kunde) !== null && isset($server['cards'][$this->mapping($env['pdo'], $kunde)['href']]), 'Zuordnung und Ressource.');
            $this->assertTrue((int) $env['pdo']->query("SELECT COUNT(*) FROM contact_events WHERE contact_id = '{$kunde}'")->fetchColumn() > $events, 'Geschichte ergänzt, nicht ersetzt.');
            $this->assertTrue(!str_contains($server['cards'][$this->mapping($env['pdo'], $kunde)['href']]['data'], (string) $env['pdo']->query("SELECT customer_number FROM customers WHERE id = '{$customerId}'")->fetchColumn()), 'Keine Kundennummer übertragen.');

            // Übernahme mit veraltetem ETag (Server zwischenzeitlich geändert): abgelehnt, alles zurückgenommen.
            $href = $this->mapping($env['pdo'], $kunde)['href'];
            $this->serverPut($server, basename($href), str_replace('Kunde AG', 'Kunde AG (extern geändert)', $server['cards'][$href]['data']));
            $this->assertSame('changed', $this->remoteError(fn () => $env['contacts']->move($kunde, $localBook, (int) $this->row($env['pdo'], $kunde)['version'], self::ADMIN))->reason);
            $this->assertSame($bookId, $this->row($env['pdo'], $kunde)['book_id'], 'Zurückgenommen.');
            $this->assertTrue(isset($server['cards'][$href]) && $this->mappingOrNull($env['pdo'], $kunde) !== null, 'Quelle und Zuordnung erhalten.');

            // Übernahme mit unklarem Löschausgang: Kontakt bleibt lokal, Hinweis und Prüfeintrag.
            $server['faults'] = ['timeout-before'];
            $notice = $env['contacts']->move($kunde, $localBook, (int) $this->row($env['pdo'], $kunde)['version'], self::ADMIN);
            $this->assertTrue(is_string($notice) && str_contains($notice, 'unklar'), 'Hinweis bei unklarem Ausgang.');
            $this->assertSame($localBook, $this->row($env['pdo'], $kunde)['book_id']);
            $this->assertSame(1, (int) $env['pdo']->query("SELECT COUNT(*) FROM contact_events WHERE contact_id = '{$kunde}' AND event_type = 'needs_review'")->fetchColumn());
            // Ressource noch auf dem Server (lesend geprüft): vorgemerkt, der Abgleich legt keine Dublette an.
            $this->assertSame(1, (int) $env['pdo']->query("SELECT COUNT(*) FROM carddav_tombstones WHERE contact_id = '{$kunde}'")->fetchColumn());
            $before = $this->count($env['pdo'], $bookId);
            $server['changes'][$href] = ++$server['version'];
            $result = $env['sync']->syncManually($bookId, self::ADMIN);
            $this->assertSame([0, 1], [$result['summary']['created'], $result['summary']['failed']], 'Gemeldet statt neu angelegt.');
            $this->assertSame($before, $this->count($env['pdo'], $bookId));
            // Auf dem Server gelöscht: Vormerkung erledigt.
            unset($server['cards'][$href]);
            $server['changes'][$href] = ++$server['version'];
            $env['sync']->syncManually($bookId, self::ADMIN);
            $this->assertSame(0, (int) $env['pdo']->query('SELECT COUNT(*) FROM carddav_tombstones')->fetchColumn());

            // Kopieren: neue ID und UID, Quelle und Server unverändert, keine Rollen.
            $server['writes'] = [];
            $copy = $env['contacts']->copy($kunde, $localBook, self::ADMIN);
            $this->assertTrue($copy !== $kunde && $this->row($env['pdo'], $copy)['uid'] !== $this->row($env['pdo'], $kunde)['uid'], 'Eigenständige Kopie.');
            $this->assertSame([[], 0], [$server['writes'], (int) $env['pdo']->query("SELECT COUNT(*) FROM customers WHERE contact_id = '{$copy}'")->fetchColumn()]);
            $this->assertIntegrity($env['pdo']);
        });
    }

    // ---------------------------------------------------------------------
    // Hilfen
    // ---------------------------------------------------------------------

    /** @param array<string,mixed> $server @return list<array{method:string,path:string,headers:array<string,string>,body:string}> */
    private function writes(array $server, string $method): array
    {
        return array_values(array_filter($server['writes'], static fn (array $write): bool => $write['method'] === $method));
    }

    private function remoteError(callable $operation): ContactRemoteException
    {
        try {
            $operation();
        } catch (ContactRemoteException $exception) {
            return $exception;
        }
        throw new \RuntimeException('Erwartete ContactRemoteException wurde nicht ausgelöst.');
    }

    /** @param array<string,mixed> $server */
    private function serverPut(array &$server, string $name, string $data): void
    {
        $server['version']++;
        $href = self::HREF . $name;
        $server['cards'][$href] = ['etag' => '"e' . $server['version'] . '"', 'data' => $data];
        $server['changes'][$href] = $server['version'];
    }

    /**
     * Zustandsbehafteter CardDAV-Server mit Schreibzugriff. $server['faults'] steuert die nächste
     * schreibende Anfrage: HTTP-Status (vor dem Speichern), 'refused', 'timeout-before', 'timeout-after'.
     *
     * @param array<string,mixed> $server
     */
    private function fakeServer(array &$server): WebDavClient
    {
        return new WebDavClient([80, 443, 5232], function (array $request) use (&$server): array {
            $ms = static fn (string $inner): string => '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav" xmlns:cs="http://calendarserver.org/ns/">' . $inner . '</d:multistatus>';
            $ok = static fn (string $href, string $props): string => '<d:response><d:href>' . htmlspecialchars($href, ENT_XML1) . '</d:href><d:propstat><d:prop>' . $props . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>';
            $missing = static fn (string $href): string => '<d:response><d:href>' . htmlspecialchars($href, ENT_XML1) . '</d:href><d:status>HTTP/1.1 404 Not Found</d:status></d:response>';
            $data = static fn (string $vcard): string => str_replace("\r", '&#13;', htmlspecialchars($vcard, ENT_XML1));
            $path = (string) parse_url($request['url'], PHP_URL_PATH);
            $method = $request['method'];
            if ($path === '/' && $method === 'PROPFIND') {
                return ['status' => 207, 'headers' => [], 'body' => $ms($ok('/', '<d:resourcetype><d:collection/></d:resourcetype><d:current-user-principal><d:href>/anna/</d:href></d:current-user-principal>'))];
            }
            if ($path === '/anna/' && $method === 'PROPFIND') {
                return ['status' => 207, 'headers' => [], 'body' => $ms($ok('/anna/', '<d:resourcetype><d:collection/><d:principal/></d:resourcetype>')
                    . (($request['headers']['Depth'] ?? '0') === '1' ? $ok(self::HREF, '<d:resourcetype><d:collection/><c:addressbook/></d:resourcetype><d:displayname>Geschäftskontakte</d:displayname>') : ''))];
            }
            if (!str_starts_with($path, self::HREF)) {
                return ['status' => 404, 'headers' => [], 'body' => ''];
            }
            if ($method === 'PUT' || $method === 'DELETE') {
                $server['writes'][] = ['method' => $method, 'path' => $path, 'headers' => $request['headers'], 'body' => $request['body']];
                $fault = array_shift($server['faults']);
                if ($fault === 'refused') {
                    throw new WebDavException('connect', 'Der Server ist nicht erreichbar (Verbindung abgelehnt).');
                }
                if ($fault === 'timeout-before') {
                    throw new WebDavException('timeout', 'Zeitüberschreitung bei der Verbindung zum Server.');
                }
                if (is_int($fault)) {
                    return ['status' => $fault, 'headers' => [], 'body' => ''];
                }
                $existing = $server['cards'][$path] ?? null;
                $ifMatch = $request['headers']['If-Match'] ?? null;
                if (($request['headers']['If-None-Match'] ?? null) === '*' && $existing !== null) {
                    return ['status' => 412, 'headers' => [], 'body' => ''];
                }
                if ($ifMatch !== null && ($existing === null || $existing['etag'] !== $ifMatch)) {
                    return ['status' => $existing === null ? 404 : 412, 'headers' => [], 'body' => ''];
                }
                $server['version']++;
                $server['changes'][$path] = $server['version'];
                if ($method === 'DELETE') {
                    unset($server['cards'][$path]);
                    $status = 204;
                } else {
                    // Normalisierung wie bei realen Servern: Zusatzzeile vor END:VCARD.
                    $body = str_contains($request['body'], 'X-SERVER-NORMALIZED') ? $request['body']
                        : preg_replace('/END:VCARD\r\n$/', "X-SERVER-NORMALIZED:1\r\nEND:VCARD\r\n", $request['body']);
                    $server['cards'][$path] = ['etag' => '"e' . $server['version'] . '"', 'data' => (string) $body];
                    $status = $existing === null ? 201 : 204;
                }
                if ($fault === 'timeout-after') {
                    throw new WebDavException('timeout', 'Zeitüberschreitung bei der Verbindung zum Server.');
                }
                return ['status' => $status, 'headers' => $method === 'PUT' ? ['ETag' => $server['cards'][$path]['etag']] : [], 'body' => ''];
            }
            if ($method === 'REPORT' && str_contains($request['body'], 'sync-collection')) {
                preg_match('#<d:sync-token>(.*?)</d:sync-token>#s', $request['body'], $match);
                $token = html_entity_decode($match[1] ?? '');
                $since = $token === '' ? -1 : (int) substr($token, strlen('urn:sync:'));
                $inner = '';
                foreach ($server['changes'] as $href => $version) {
                    if ($version <= $since) {
                        continue;
                    }
                    if (isset($server['cards'][$href])) {
                        $inner .= $ok($href, '<d:getetag>' . htmlspecialchars($server['cards'][$href]['etag'], ENT_XML1) . '</d:getetag>');
                    } elseif ($token !== '') {
                        $inner .= $missing($href);
                    }
                }
                return ['status' => 207, 'headers' => [], 'body' => $ms($inner . '<d:sync-token>urn:sync:' . $server['version'] . '</d:sync-token>')];
            }
            if ($method === 'REPORT' && str_contains($request['body'], 'addressbook-multiget')) {
                preg_match_all('#<d:href>(.*?)</d:href>#s', $request['body'], $matches);
                $inner = '';
                foreach ($matches[1] as $href) {
                    $href = html_entity_decode($href);
                    $card = $server['cards'][$href] ?? null;
                    $inner .= $card === null ? $missing($href)
                        : $ok($href, '<d:getetag>' . htmlspecialchars($card['etag'], ENT_XML1) . '</d:getetag><c:address-data>' . $data($card['data']) . '</c:address-data>');
                }
                return ['status' => 207, 'headers' => [], 'body' => $ms($inner)];
            }
            if ($method === 'PROPFIND') {
                $inner = $ok(self::HREF, '<d:resourcetype><d:collection/><c:addressbook/></d:resourcetype><cs:getctag>ctag-' . $server['version'] . '</cs:getctag>');
                if (($request['headers']['Depth'] ?? '0') === '1') {
                    foreach ($server['cards'] as $href => $card) {
                        $inner .= $ok($href, '<d:resourcetype/><d:getetag>' . htmlspecialchars($card['etag'], ENT_XML1) . '</d:getetag><d:getcontenttype>text/vcard</d:getcontenttype>');
                    }
                }
                return ['status' => 207, 'headers' => [], 'body' => $ms($inner)];
            }
            if ($method === 'GET' && isset($server['cards'][$path])) {
                return ['status' => 200, 'headers' => ['ETag' => $server['cards'][$path]['etag']], 'body' => $server['cards'][$path]['data']];
            }
            return ['status' => 404, 'headers' => [], 'body' => ''];
        }, static fn (string $host): array => $host === 'radicale.lan' ? ['192.168.1.10'] : []);
    }

    private function withWriter(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-carddav-write-' . bin2hex(random_bytes(6));
        foreach (['database', 'documents', 'secrets'] as $directory) {
            mkdir($tmp . '/' . $directory, 0770, true);
        }
        $pdo = null;
        try {
            SecretBox::generateKeyFile($tmp . '/secrets/calight.key');
            $pdo = ConnectionFactory::create($tmp . '/database/app.sqlite');
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            foreach (['technician', 'office', 'admin'] as $role) {
                $pdo->prepare("INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES(:id,:name,'hash',:name,:role,1,'2026-11-01T00:00:00Z','2026-11-01T00:00:00Z')")
                    ->execute(['id' => 'u-' . $role, 'name' => $role . '-test', 'role' => $role]);
            }
            $modules = new ModuleService($pdo);
            $modules->setEnabled('carddav', true, false, self::ADMIN);
            $server = ['cards' => [], 'changes' => [], 'version' => 0, 'writes' => [], 'faults' => []];
            $secrets = new SecretBox($tmp . '/secrets/calight.key', '', [$tmp . '/database'], $pdo);
            $contacts = new ContactRepository($pdo);
            $photos = new ContactPhotoService($contacts, new AttachmentStore($tmp . '/documents'));
            $sync = new CardDavSyncService($pdo, $contacts, new ContactBookAccess($pdo), $photos, $modules, $secrets, $this->fakeServer($server));
            $connections = new CardDavConnectionService($pdo, $modules, $secrets, $this->fakeServer($server));
            $books = new CardDavBookService($pdo, $contacts, $photos, $sync, $modules);
            $service = new ContactService($contacts, new ContactBookAccess($pdo));
            $roles = new BusinessRoleService(new BusinessRoleRepository($pdo), $service, new BusinessPartnerInfo($pdo), new NumberRangeRepository($pdo));
            $writer = new CardDavContactWriter($pdo, $contacts, $photos, $sync, $this->fakeServer($server));
            $management = new ContactManagementService($contacts, $service, $roles, new ContactBookAccess($pdo, $sync->writeBlocker(...)), $photos, $writer);

            $connection = $connections->create(['name' => 'Radicale', 'baseUrl' => 'http://radicale.lan:5232/', 'username' => 'anna', 'password' => 'geheim',
                'networkScope' => 'private', 'privateConfirmed' => true], self::ADMIN);
            $tested = $connections->test($connection['id'], self::ADMIN);
            $this->assertTrue($tested['ok'], $tested['message']);
            $integrated = $books->integrate($connection['id'], ['url' => self::BOOK_URL, 'name' => 'Extern', 'office_access' => 'read'], self::ADMIN);
            $this->assertTrue($integrated['sync']['ok'], $integrated['sync']['message']);
            // Ausdrückliche Schreibfreigabe (wie Kontaktbuchverwaltung „Lesen und schreiben“).
            $pdo->prepare("UPDATE contact_book_permissions SET access = 'write' WHERE book_id = :id")->execute(['id' => $integrated['bookId']]);
            $pdo->prepare('UPDATE contact_books SET write_enabled = 1 WHERE id = :id')->execute(['id' => $integrated['bookId']]);
            $server['writes'] = [];
            $test(['pdo' => $pdo, 'modules' => $modules, 'sync' => $sync, 'contacts' => $management, 'bookId' => $integrated['bookId']], $server);
            $this->assertTrue(!str_contains(json_encode($server['writes'], JSON_INVALID_UTF8_SUBSTITUTE) ?: '', 'geheim'), 'Kein Passwort im Inhalt.');
        } finally {
            $pdo = null;
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($tmp);
        }
    }

    private function localBook(PDO $pdo): string
    {
        return (string) $pdo->query("SELECT id FROM contact_books WHERE kind = 'local' AND archived_at IS NULL ORDER BY is_default DESC LIMIT 1")->fetchColumn();
    }

    /** @return array<string,mixed> */
    private function row(PDO $pdo, string $id): array
    {
        return $this->rowOrNull($pdo, $id) ?? throw new \RuntimeException('Kontakt fehlt: ' . $id);
    }

    /** @return array<string,mixed>|null */
    private function rowOrNull(PDO $pdo, string $id): ?array
    {
        $statement = $pdo->prepare('SELECT * FROM contacts WHERE id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed> */
    private function byUid(PDO $pdo, string $bookId, string $uid): array
    {
        $statement = $pdo->prepare('SELECT * FROM contacts WHERE book_id = :book AND uid = :uid');
        $statement->execute(['book' => $bookId, 'uid' => $uid]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : throw new \RuntimeException('Kontakt fehlt: ' . $uid);
    }

    /** @return array<string,mixed> */
    private function mapping(PDO $pdo, string $contactId): array
    {
        return $this->mappingOrNull($pdo, $contactId) ?? throw new \RuntimeException('Zuordnung fehlt: ' . $contactId);
    }

    /** @return array<string,mixed>|null */
    private function mappingOrNull(PDO $pdo, string $contactId): ?array
    {
        $statement = $pdo->prepare('SELECT * FROM contact_remote WHERE contact_id = :id');
        $statement->execute(['id' => $contactId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private function count(PDO $pdo, string $bookId): int
    {
        $statement = $pdo->prepare('SELECT COUNT(*) FROM contacts WHERE book_id = :book');
        $statement->execute(['book' => $bookId]);
        return (int) $statement->fetchColumn();
    }

    /** Entfaltete Zeilen. @return list<string> */
    private function lines(string $vcard): array
    {
        return array_values(array_filter(explode("\r\n", str_replace("\r\n ", '', $vcard)), static fn (string $line): bool => $line !== ''));
    }

    private function assertIntegrity(PDO $pdo): void
    {
        $this->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC), 'Fremdschlüssel konsistent.');
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM contact_remote r JOIN contacts c ON c.id = r.contact_id WHERE c.book_id <> r.book_id')->fetchColumn());
    }
}
