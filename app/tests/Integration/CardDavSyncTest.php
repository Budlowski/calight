<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Application;
use App\Application\Bootstrap;
use App\Application\CardDav\CardDavBookService;
use App\Application\CardDav\CardDavConnectionService;
use App\Application\CardDav\CardDavSyncService;
use App\Application\Config;
use App\Application\ContactPhotoService;
use App\Application\ModuleService;
use App\Application\SystemPurgePlanner;
use App\Domain\Contact\ContactConflictException;
use App\Domain\Contact\ContactValidationException;
use App\Http\Request;
use App\Http\Response;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\ContactRepository;
use App\Infrastructure\Security\SecretBox;
use App\Infrastructure\Persistence\AttachmentStore;
use App\Infrastructure\WebDav\WebDavClient;
use App\Infrastructure\WebDav\WebDavException;
use App\Security\AuthorizationPolicy;
use App\Security\ContactBookAccess;
use App\Tests\TestCase;
use PDO;

/**
 * Phase 4.4.2: Einbinden externer CardDAV-Adressbücher und lesender Abgleich. Der Server wird
 * zustandsbehaftet nachgebildet (sync-collection mit Token, addressbook-multiget, PROPFIND mit
 * ETags/ctag, GET); es findet keine echte Netzwerkverbindung statt.
 */
final class CardDavSyncTest extends TestCase
{
    private const ADMIN = ['id' => 'u-admin', 'role' => 'admin'];
    private const BOOK_URL = 'http://radicale.lan:5232/anna/kontakte/';
    private const HREF = '/anna/kontakte/';

    public function testFirstAndIncrementalSyncKeepIdentityAndOriginalCards(): void
    {
        $this->withSync(function (array $env, array &$server): void {
            $photo = 'PHOTO:data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
            $this->put($server, 'anna.vcf', $this->card('uid-anna', 'Anna Becker', "EMAIL;TYPE=work:anna@firma.de\r\nEMAIL;TYPE=home:anna@privat.de\r\nTEL;TYPE=cell:+49 170 1\r\nTEL;TYPE=work:+49 30 2\r\nX-UNBEKANNT;X-PARAM=1:bleibt erhalten\r\n"));
            $this->put($server, 'firma.vcf', $this->card('uid-firma', 'Muster GmbH', "KIND:org\r\nORG:Muster GmbH\r\n"));
            $this->put($server, 'foto.vcf', $this->card('uid-foto', 'Foto Person', "PHOTO;VALUE=uri:https://evil.example/x.jpg\r\n"));
            $this->put($server, 'bild.vcf', str_replace('END:VCARD', $photo . "\r\nEND:VCARD", $this->card('uid-bild', 'Bild Person')));

            $integrated = $env['books']->integrate($env['connection'], ['url' => self::BOOK_URL, 'name' => 'Geschäftlich', 'office_access' => 'read'], self::ADMIN);
            $bookId = $integrated['bookId'];
            $this->assertTrue($integrated['sync']['ok'], $integrated['sync']['message']);
            $this->assertSame(['created' => 4, 'mode' => 'full'], ['created' => $integrated['sync']['summary']['created'], 'mode' => $integrated['sync']['summary']['mode']]);
            $anna = $this->contact($env['pdo'], $bookId, 'uid-anna');
            $this->assertSame($server['cards'][self::HREF . 'anna.vcf']['data'], $anna['vcard'], 'Original-vCard unverändert (unbekannte Eigenschaften, Mehrfachwerte).');
            $this->assertTrue(str_contains($anna['search_text'], 'anna@privat.de') && str_contains($anna['vcard'], 'X-UNBEKANNT'), 'Mehrfachwerte im Index.');
            $this->assertSame('org', $this->contact($env['pdo'], $bookId, 'uid-firma')['kind']);
            $this->assertTrue(!array_filter($server['calls'], static fn (string $call): bool => str_contains($call, 'evil.example')), 'Externe Foto-URLs werden nie abgerufen.');
            if (ContactPhotoService::available()) {
                $this->assertSame(1, (int) $env['pdo']->query('SELECT COUNT(*) FROM contact_photos')->fetchColumn(), 'Eingebettetes Foto als Vorschau.');
            }
            $book = $this->book($env['pdo'], $bookId);
            $this->assertSame(['carddav', 'urn:sync:4', 'ok', 'Geschäftskontakte'], [$book['kind'], $book['sync_token'], $book['sync_health'], $book['remote_name']]);

            // Wiederholung ohne Änderungen: keine Karten geladen.
            $server['calls'] = [];
            $again = $env['sync']->syncManually($bookId, self::ADMIN);
            $this->assertSame([0, 0, 'incremental'], [$again['summary']['created'], $again['summary']['updated'], $again['summary']['mode']]);
            $this->assertTrue(!array_filter($server['calls'], static fn (string $call): bool => str_contains($call, 'multiget')), 'Ohne Änderung kein Abruf.');

            // Geändert, neu, gelöscht (unverknüpft) – nur diese Karten werden geladen.
            $this->put($server, 'anna.vcf', $this->card('uid-anna', 'Anna Becker-Schulz', "EMAIL:anna@firma.de\r\n"));
            $this->put($server, 'neu.vcf', $this->card('uid-neu', 'Neue Person'));
            $this->remove($server, 'foto.vcf');
            $server['calls'] = [];
            $server['multigetHrefs'] = 0;
            $result = $env['sync']->syncManually($bookId, self::ADMIN);
            $this->assertSame([1, 1, 1, 0], [$result['summary']['created'], $result['summary']['updated'], $result['summary']['removed'], $result['summary']['failed']], $result['message']);
            $this->assertSame(2, $server['multigetHrefs'], 'Nur neue oder geänderte vCards werden geladen.');
            $this->assertSame($anna['id'], $this->contact($env['pdo'], $bookId, 'uid-anna')['id'], 'Kontakt-ID bleibt erhalten.');
            $this->assertSame('Anna Becker-Schulz', $this->contact($env['pdo'], $bookId, 'uid-anna')['display_name']);
            $this->assertSame(null, $this->contact($env['pdo'], $bookId, 'uid-foto', false), 'Unverknüpfter gelöschter Kontakt verlässt den Cache.');
            $this->assertSame([], array_values(array_diff(array_unique(array_map(static fn (string $call): string => (string) strtok($call, ' '), $server['allCalls'])), ['REPORT', 'PROPFIND', 'GET'])), 'Nur lesende Methoden.');
            $this->assertIntegrity($env['pdo']);
        });
    }

    public function testExternalDeletionKeepsReferencedContactsAndHandlesMovesAndReappearance(): void
    {
        $this->withSync(function (array $env, array &$server): void {
            $this->put($server, 'kunde.vcf', $this->card('uid-kunde', 'Kunde AG', "KIND:org\r\nORG:Kunde AG\r\n"));
            $this->put($server, 'person.vcf', $this->card('uid-person', 'Paul Person'));
            $bookId = $env['books']->integrate($env['connection'], ['url' => self::BOOK_URL, 'name' => 'Extern', 'office_access' => 'read'], self::ADMIN)['bookId'];
            $kunde = $this->contact($env['pdo'], $bookId, 'uid-kunde');
            $person = $this->contact($env['pdo'], $bookId, 'uid-person');

            // Calight-Daten an externen Kontakten: Kundenrolle und Ansprechpartner (nur Leserecht auf das Buch nötig).
            $this->login('admin');
            $app = $env['app'];
            $assigned = $this->send($app, 'POST', '/api/contacts/' . $kunde['id'] . '/customer-role', []);
            $this->assertSame(201, $assigned->status, $assigned->body);
            $related = $this->send($app, 'POST', '/api/contacts/' . $kunde['id'] . '/relations', ['person_id' => $person['id'], 'function' => 'Einkauf']);
            $this->assertTrue($related->status < 300, $related->body);
            $this->assertSame(0, (int) $env['pdo']->query("SELECT COUNT(*) FROM customers WHERE contact_id = '" . $kunde['id'] . "' AND active = 0")->fetchColumn(), 'Rolle aktiv.');

            // Verschoben (neue Adresse, gleiche UID): gleiche Identität.
            $this->remove($server, 'person.vcf');
            $this->put($server, 'umgezogen.vcf', $this->card('uid-person', 'Paul Person'));
            $moved = $env['sync']->syncManually($bookId, self::ADMIN);
            $this->assertSame([0, 0, 0], [$moved['summary']['created'], $moved['summary']['removed'], $moved['summary']['missing']], $moved['message']);
            $this->assertSame(self::HREF . 'umgezogen.vcf', $env['pdo']->query("SELECT href FROM contact_remote WHERE contact_id = '" . $person['id'] . "'")->fetchColumn());

            // Gelöscht, aber verknüpft: „Quelle fehlt“, Rolle und Beziehung bleiben.
            $this->remove($server, 'kunde.vcf');
            $gone = $env['sync']->syncManually($bookId, self::ADMIN);
            $this->assertSame(1, $gone['summary']['missing'], $gone['message']);
            $stored = $this->contact($env['pdo'], $bookId, 'uid-kunde');
            $this->assertSame(['source_missing', $kunde['vcard']], [$stored['status'], $stored['vcard']], 'Letzter bekannter Stand bleibt.');
            $this->assertSame(1, (int) $env['pdo']->query("SELECT COUNT(*) FROM customers WHERE contact_id = '" . $kunde['id'] . "'")->fetchColumn());
            $this->assertSame(1, (int) $env['pdo']->query("SELECT COUNT(*) FROM contact_relations WHERE target_contact_id = '" . $kunde['id'] . "' AND ended_at IS NULL")->fetchColumn());

            // Wieder aufgetaucht (andere Adresse, gleiche UID): dieselbe Identität, wieder aktiv.
            $this->put($server, 'kunde-neu.vcf', $this->card('uid-kunde', 'Kunde AG', "KIND:org\r\nORG:Kunde AG\r\nNOTE:zurück\r\n"));
            $back = $env['sync']->syncManually($bookId, self::ADMIN);
            $this->assertSame(1, $back['summary']['restored'], $back['message']);
            $this->assertSame([$kunde['id'], 'active'], [$this->contact($env['pdo'], $bookId, 'uid-kunde')['id'], $this->contact($env['pdo'], $bookId, 'uid-kunde')['status']]);
            $this->assertSame(1, (int) $env['pdo']->query("SELECT COUNT(*) FROM contact_events WHERE contact_id = '" . $kunde['id'] . "' AND event_type = 'source_restored'")->fetchColumn());

            // Artwechsel Organisation → Person bei bestehender Rolle: Konflikt, keine Übernahme.
            $this->put($server, 'kunde-neu.vcf', $this->card('uid-kunde', 'Kunde AG'));
            $conflict = $env['sync']->syncManually($bookId, self::ADMIN);
            $this->assertSame(1, $conflict['summary']['failed'], $conflict['message']);
            $this->assertSame('org', $this->contact($env['pdo'], $bookId, 'uid-kunde')['kind']);
            $this->assertTrue(str_contains((string) $env['pdo']->query("SELECT issue FROM contact_remote WHERE contact_id = '" . $kunde['id'] . "'")->fetchColumn(), 'Kontaktart'), 'Prüfhinweis.');

            // UID-Konflikt: zweite Ressource mit vorhandener UID wird nicht zusammengeführt.
            $this->put($server, 'doppelt.vcf', $this->card('uid-person', 'Paul Doppelt'));
            $double = $env['sync']->syncManually($bookId, self::ADMIN);
            $this->assertTrue($double['summary']['failed'] >= 1, $double['message']);
            $this->assertSame(2, (int) $env['pdo']->query("SELECT COUNT(*) FROM contacts WHERE book_id = '{$bookId}'")->fetchColumn(), 'Keine Duplikate, kein Zusammenführen.');
            $this->assertIntegrity($env['pdo']);
        });
    }

    public function testTokenFallbackFaultyCardsAndIncompleteResponses(): void
    {
        $this->withSync(function (array $env, array &$server): void {
            $this->put($server, 'a.vcf', $this->card('uid-a', 'A'));
            $this->put($server, 'b.vcf', $this->card('uid-b', 'B'));
            $this->put($server, 'kaputt.vcf', "BEGIN:VCARD\r\nVERSION:4.0\r\nUID:uid-kaputt\r\nEND:VCARD\r\n");
            $bookId = $env['books']->integrate($env['connection'], ['url' => self::BOOK_URL, 'name' => 'Extern', 'office_access' => 'read'], self::ADMIN)['bookId'];
            $first = $this->book($env['pdo'], $bookId);
            $this->assertSame(1, json_decode((string) $first['last_sync_summary_json'], true)['failed'], 'Fehlerhafte Karte gezählt.');
            $this->assertSame(2, $this->count($env['pdo'], $bookId));

            // Ungültiges Token: kontrollierter Neuabgleich ohne Duplikate.
            $server['invalidToken'] = true;
            $resync = $env['sync']->syncManually($bookId, self::ADMIN);
            $server['invalidToken'] = false;
            $this->assertSame(['resync', 0], [$resync['summary']['mode'], $resync['summary']['created']], $resync['message']);
            $this->assertSame(2, $this->count($env['pdo'], $bookId));

            // Ohne sync-collection: ctag und PROPFIND mit ETag-Vergleich.
            $server['syncSupported'] = false;
            $same = $env['sync']->syncManually($bookId, self::ADMIN);
            $this->assertSame('etag', $same['summary']['mode'], $same['message']);
            $this->put($server, 'b.vcf', $this->card('uid-b', 'B geändert'));
            $server['multigetHrefs'] = 0;
            $changed = $env['sync']->syncManually($bookId, self::ADMIN);
            $this->assertSame([1, 0], [$changed['summary']['updated'], $changed['summary']['created']], $changed['message']);
            $this->assertSame(2, $server['multigetHrefs'], 'Nur geänderte und noch fehlerhafte Karten werden geladen.');
            $unchanged = $env['sync']->syncManually($bookId, self::ADMIN);
            $this->assertSame([0, 0], [$unchanged['summary']['updated'], $unchanged['summary']['created']], 'Unveränderter ctag: kein Abruf.');

            // Eine bestehende Karte wird ungültig: Cache bleibt, Prüfhinweis.
            $this->put($server, 'a.vcf', "BEGIN:VCARD\r\nVERSION:4.0\r\nUID:uid-a\r\nEND:VCARD\r\n");
            $env['sync']->syncManually($bookId, self::ADMIN);
            $a = $this->contact($env['pdo'], $bookId, 'uid-a');
            $this->assertSame('A', $a['display_name']);
            $this->assertTrue((string) $env['pdo']->query("SELECT issue FROM contact_remote WHERE contact_id = '" . $a['id'] . "'")->fetchColumn() !== '', 'Als prüfbedürftig markiert.');

            // Server nicht erreichbar, Fehlerantwort, verweigerter Zugriff: niemals Löschungen.
            $this->remove($server, 'b.vcf');
            foreach (['down' => 'unreachable', 'listingError' => 'error', 'forbidden' => 'error'] as $fault => $health) {
                $server[$fault] = true;
                $result = $env['sync']->syncManually($bookId, self::ADMIN);
                $server[$fault] = false;
                $this->assertSame(['failed', $health], [$result['status'], $this->book($env['pdo'], $bookId)['sync_health']], $fault);
                $this->assertSame(2, $this->count($env['pdo'], $bookId), 'Keine Löschung bei ' . $fault);
                $this->assertSame(null, $this->book($env['pdo'], $bookId)['sync_locked_until'], 'Sperre freigegeben.');
            }
            $this->assertIntegrity($env['pdo']);
        });
    }

    public function testPauseModuleDeactivationPendingStateAndParallelLock(): void
    {
        $this->withSync(function (array $env, array &$server): void {
            $this->put($server, 'a.vcf', $this->card('uid-a', 'A'));
            $bookId = $env['books']->integrate($env['connection'], ['url' => self::BOOK_URL, 'name' => 'Extern', 'office_access' => 'read'], self::ADMIN)['bookId'];
            $pdo = $env['pdo'];

            // Parallelabgleich desselben Buchs ist gesperrt.
            $pdo->exec("UPDATE contact_books SET sync_locked_until = '2999-01-01T00:00:00Z'");
            $this->assertSame('locked', $env['sync']->syncManually($bookId, self::ADMIN)['status']);
            $pdo->exec('UPDATE contact_books SET sync_locked_until = NULL');

            // Buch pausiert: kein Serverzugriff, Daten bleiben lesbar.
            $env['books']->setPaused($bookId, true, self::ADMIN);
            $server['allCalls'] = [];
            $this->assertSame('skipped', $env['sync']->syncManually($bookId, self::ADMIN)['status']);
            // Letzter Abgleich zeitlich vor dem Fortsetzen (sonst gleiche Sekunde wie das Fortsetzen).
            $pdo->exec("UPDATE contact_books SET last_sync_attempt_at = '2026-01-01T00:00:00Z', last_sync_success_at = '2026-01-01T00:00:00Z'");
            $this->assertSame([], array_values(array_filter($env['sync']->syncDue(self::ADMIN)['books'], static fn (array $b): bool => $b['status'] !== 'skipped')));
            $this->assertSame([], $server['allCalls'], 'Pausiert: keine Anfrage.');
            $this->assertSame(1, $this->count($pdo, $bookId));

            // Fortsetzen: „Abgleich ausstehend“ – automatische Abgleiche warten auf den manuellen Start.
            $env['books']->setPaused($bookId, false, self::ADMIN);
            $this->assertSame('pending', $env['sync']->state($this->book($pdo, $bookId)));
            $due = $env['sync']->syncDue(self::ADMIN);
            $this->assertSame('skipped', $due['books'][0]['status'] ?? 'skipped');
            $this->assertSame([], $server['allCalls'], 'Ausstehend: kein automatischer Abruf.');
            $this->assertTrue($env['sync']->syncManually($bookId, self::ADMIN)['ok'], 'Manueller Abgleich nimmt wieder auf.');
            $this->assertSame('ok', $env['sync']->state($this->book($pdo, $bookId)));

            // Fällig nach Intervall (Standard 15 Minuten).
            $this->assertSame(15, $env['sync']->intervalMinutes());
            $this->assertSame([], $env['sync']->syncDue(self::ADMIN)['books'], 'Noch nicht fällig.');
            $pdo->exec("UPDATE contact_books SET last_sync_attempt_at = strftime('%Y-%m-%dT%H:%M:%SZ', 'now', '-20 minutes')");
            $this->assertSame('done', $env['sync']->syncDue(self::ADMIN)['books'][0]['status'] ?? '');

            // Verbindung pausiert bzw. Modul deaktiviert: kein Serverzugriff, Pause bleibt bewusst erhalten.
            $env['books']->setPaused($bookId, true, self::ADMIN);
            (new ModuleService($pdo))->setEnabled('carddav', false, true, self::ADMIN);
            $modulesOff = new ModuleService($pdo);
            $sync = $this->syncService($env, $server, $modulesOff);
            $this->assertSame('disabled', $sync->state($this->book($pdo, $bookId)));
            $server['allCalls'] = [];
            $this->assertSame('skipped', $sync->syncManually($bookId, self::ADMIN)['status']);
            $this->assertSame([], $server['allCalls']);
            (new ModuleService($pdo))->setEnabled('carddav', true, false, self::ADMIN);
            $this->assertSame('paused', $this->syncService($env, $server, new ModuleService($pdo))->state($this->book($pdo, $bookId)), 'Bewusste Pause überdauert die Modulaktivierung.');
        });
    }

    public function testPermissionsRoutesAndReadOnlyVcard(): void
    {
        $this->withSync(function (array $env, array &$server): void {
            $this->put($server, 'a.vcf', $this->card('uid-a', 'Anna Extern'));
            $result = $env['books']->integrate($env['connection'], ['url' => self::BOOK_URL, 'name' => 'Extern', 'office_access' => 'read'], self::ADMIN);
            $bookId = $result['bookId'];
            $contact = $this->contact($env['pdo'], $bookId, 'uid-a');
            $this->assertThrows(ContactConflictException::class, fn () => $env['books']->integrate($env['connection'], ['url' => self::BOOK_URL, 'name' => 'Nochmal'], self::ADMIN));
            $this->assertThrows(ContactValidationException::class, fn () => $env['books']->integrate($env['connection'], ['url' => 'http://radicale.lan:5232/anna/fremd/', 'name' => 'Fremd'], self::ADMIN));
            $this->assertThrows(ContactValidationException::class, fn () => $env['books']->integrate($env['connection'], ['url' => self::BOOK_URL, 'name' => 'X', 'office_access' => 'write'], self::ADMIN));
            $this->assertSame(['contacts.read'], AuthorizationPolicy::required(new Request('POST', '/api/contacts/sync-due', [], [], [], '')));
            $this->assertSame(['contact_books.manage'], AuthorizationPolicy::required(new Request('POST', '/api/contact-books/x/sync', [], [], [], '')));
            $this->assertSame(['contact_books.manage'], AuthorizationPolicy::required(new Request('GET', '/settings/carddav', [], [], [], '')));

            $app = $env['app'];
            $this->login('office');
            $detail = $this->data($app->handle($this->get('/api/contacts/' . $contact['id'])));
            $this->assertSame([false, true, 'carddav'], [$detail['permissions']['write'], $detail['permissions']['roles'], $detail['book']['kind']]);
            $this->assertTrue(is_array($detail['remote']) && !str_contains(json_encode($detail['remote']), 'radicale.lan'), 'Herkunft ohne Server-URL.');
            $this->assertSame(403, $this->send($app, 'PUT', '/api/contacts/' . $contact['id'], ['card' => ['formatted_name' => 'X']])->status, 'vCard schreibgeschützt.');
            $this->assertSame(403, $this->send($app, 'POST', '/api/contacts/' . $contact['id'] . '/archive', ['archived' => true])->status);
            $this->assertSame(201, $this->send($app, 'POST', '/api/contacts/' . $contact['id'] . '/customer-role', [])->status, 'Rollen mit Leserecht.');
            $this->assertSame(403, $this->send($app, 'POST', '/api/contact-books/' . $bookId . '/sync', [])->status, 'Manueller Abgleich nur für Administratoren.');
            $this->assertSame(200, $this->send($app, 'POST', '/api/contacts/sync-due', [])->status);

            // Ohne Buchrecht: Kontakt unsichtbar, Abgleich bei Bedarf übergeht das Buch.
            $env['pdo']->exec("DELETE FROM contact_book_permissions WHERE book_id = '{$bookId}'");
            $this->assertSame(422, $app->handle($this->get('/api/contacts/' . $contact['id']))->status);
            $this->assertSame([], $env['sync']->syncDue(['id' => 'u-office', 'role' => 'office'])['books']);

            $this->login('technician');
            $this->assertSame(403, $this->send($app, 'POST', '/api/contacts/sync-due', [])->status, 'Monteure ohne zusätzliche Rechte.');
            $this->login('admin');
            $books = $this->data($app->handle($this->get('/api/contact-books')));
            $external = array_values(array_filter($books, static fn (array $b): bool => $b['id'] === $bookId))[0];
            $this->assertSame(['Radicale', 'Geschäftskontakte', 'ok'], [$external['external']['connectionName'], $external['external']['remoteName'], $external['external']['state']]);
            $this->assertTrue(!str_contains(json_encode($books), 'geheim'), 'Keine Zugangsdaten.');
            // Phase 4.4.3: Schreibfreigabe nur, wenn der Server das Schreiben nicht ausdrücklich verweigert.
            $env['pdo']->exec("UPDATE contact_books SET remote_access = 'read' WHERE id = '{$bookId}'");
            $this->assertSame(422, $this->send($app, 'PUT', '/api/contact-books/' . $bookId, ['name' => 'Extern', 'office_access' => 'write'])->status, 'Server nur lesend.');
            $env['pdo']->exec("UPDATE contact_books SET remote_access = 'unknown' WHERE id = '{$bookId}'");
            $vcard = $this->contact($env['pdo'], $bookId, 'uid-a')['vcard'];
            $this->assertSame(422, $this->send($app, 'PUT', '/api/contact-books/' . $bookId, ['name' => 'Extern', 'office_access' => 'write'])->status, 'Büro-Schreibrecht nur mit Schreibfreigabe.');
            $this->assertSame(200, $this->send($app, 'PUT', '/api/contact-books/' . $bookId, ['name' => 'Extern', 'office_access' => 'read', 'write_enabled' => true])->status, 'Schreibfreigabe ohne Büro-Schreibrecht.');
            $this->assertSame(['read', 1], [$env['pdo']->query("SELECT access FROM contact_book_permissions WHERE book_id = '{$bookId}' AND role = 'office'")->fetchColumn(),
                (int) $env['pdo']->query("SELECT write_enabled FROM contact_books WHERE id = '{$bookId}'")->fetchColumn()], 'Getrennt gespeichert.');
            $this->assertSame(200, $this->send($app, 'POST', '/api/contact-books/' . $bookId . '/default', [])->status, 'Beschreibbares externes Buch als Standard.');
            $this->assertSame($bookId, (new ContactRepository($env['pdo']))->newContactBookId());
            $this->assertSame($vcard, $this->contact($env['pdo'], $bookId, 'uid-a')['vcard'], 'Rechteänderung ändert keine Kontaktdaten.');
        });
    }

    public function testConvertToLocalBookAndRemoveWithoutOrphans(): void
    {
        $this->withSync(function (array $env, array &$server): void {
            $this->put($server, 'kunde.vcf', $this->card('uid-kunde', 'Kunde AG', "KIND:org\r\nORG:Kunde AG\r\n"));
            $this->put($server, 'weg.vcf', $this->card('uid-weg', 'Weg Person'));
            $bookId = $env['books']->integrate($env['connection'], ['url' => self::BOOK_URL, 'name' => 'Extern', 'office_access' => 'read'], self::ADMIN)['bookId'];
            $kunde = $this->contact($env['pdo'], $bookId, 'uid-kunde');
            $this->login('admin');
            $this->assertSame(201, $this->send($env['app'], 'POST', '/api/contacts/' . $kunde['id'] . '/customer-role', [])->status);
            $this->remove($server, 'kunde.vcf');
            $env['sync']->syncManually($bookId, self::ADMIN);
            $this->assertSame('source_missing', $this->contact($env['pdo'], $bookId, 'uid-kunde')['status']);

            // Entfernen mit verwendeten Kontakten: abgelehnt (Umwandeln empfohlen); Verbindung bleibt gesperrt.
            $this->assertThrows(ContactConflictException::class, fn () => $env['books']->remove($bookId, self::ADMIN));
            $this->assertThrows(ContactConflictException::class, fn () => $env['connections']->remove($env['connection'], self::ADMIN));

            $preview = $env['books']->preview($bookId, self::ADMIN);
            $this->assertSame([2, 1, 1], [$preview['contacts'], $preview['sourceMissing'], $preview['referenced']]);
            $this->assertThrows(ContactValidationException::class, fn () => $env['books']->convert($bookId, 'Falsch', self::ADMIN));
            $server['allCalls'] = [];
            $env['books']->convert($bookId, 'extern', self::ADMIN);
            $this->assertSame([], $server['allCalls'], 'Umwandeln ohne Netzwerk.');
            $book = $this->book($env['pdo'], $bookId);
            $this->assertSame(['local', null, null, null], [$book['kind'], $book['connection_id'], $book['remote_url'], $book['sync_token']]);
            $this->assertTrue($book['converted_at'] !== null, 'Umwandlungszeitpunkt.');
            $after = $this->contact($env['pdo'], $bookId, 'uid-kunde');
            $this->assertSame([$kunde['id'], 'active', $kunde['vcard']], [$after['id'], $after['status'], $after['vcard']], 'IDs, vCards und Status erhalten.');
            $this->assertSame(1, (int) $env['pdo']->query("SELECT COUNT(*) FROM customers WHERE contact_id = '" . $kunde['id'] . "'")->fetchColumn());
            $this->assertSame(0, (int) $env['pdo']->query('SELECT COUNT(*) FROM contact_remote')->fetchColumn());
            $this->assertSame('read', $env['pdo']->query("SELECT access FROM contact_book_permissions WHERE book_id = '{$bookId}' AND role = 'office'")->fetchColumn(), 'Rechte erhalten.');
            $this->assertSame(1, (int) $env['pdo']->query("SELECT COUNT(*) FROM contact_events WHERE book_id = '{$bookId}' AND event_type = 'book_converted'")->fetchColumn());
            $env['connections']->remove($env['connection'], self::ADMIN);

            // Zweites Buch ohne Verweise: Entfernen löscht nur den Cache, Server unverändert.
            $connection = $this->connection($env);
            $other = $env['books']->integrate($connection, ['url' => self::BOOK_URL, 'name' => 'Zweites', 'office_access' => 'none'], self::ADMIN)['bookId'];
            $this->assertTrue($this->count($env['pdo'], $other) > 0, 'Abgeglichen.');
            $before = count($server['cards']);
            $env['books']->remove($other, self::ADMIN);
            $removed = $this->book($env['pdo'], $other);
            $this->assertSame(['local', null, 0], [$removed['kind'], $removed['connection_id'], $this->count($env['pdo'], $other)]);
            $this->assertTrue($removed['archived_at'] !== null, 'Archiviert.');
            $this->assertSame($before, count($server['cards']), 'Server unverändert.');
            $env['connections']->remove($connection, self::ADMIN);

            $this->assertSame('contacts', (new \ReflectionClassConstant(SystemPurgePlanner::class, 'TABLE_AREAS'))->getValue()['contact_remote'] ?? null, 'contact_remote gehört zur Bereinigung „Kontakte“.');
            $this->assertIntegrity($env['pdo']);
        });
    }

    public function testConnectionTestResultIsCarriedOverWhenDataIsUnchanged(): void
    {
        $this->withSync(function (array $env, array &$server): void {
            $_SESSION = ['user' => ['id' => 'u-admin', 'role' => 'admin'], 'csrf_token' => 'token'];
            $input = ['name' => 'Neu', 'baseUrl' => 'http://radicale.lan:5232/', 'username' => 'anna', 'password' => 'geheim', 'networkScope' => 'private', 'privateConfirmed' => true];
            $tested = $env['connections']->testInput($input, self::ADMIN);
            $this->assertTrue($tested['ok'], $tested['message']);
            $created = $env['connections']->create($input, self::ADMIN);
            $this->assertSame(['ok', 1], [$created['health'], count($created['books'])], 'Testergebnis übernommen.');
            $this->assertTrue($created['lastCheckedAt'] !== null, 'Prüfzeitpunkt.');

            $env['connections']->testInput($input, self::ADMIN);
            $other = $env['connections']->create(['password' => 'anders'] + $input, self::ADMIN);
            $this->assertSame(['unknown', 0], [$other['health'], count($other['books'])], 'Geänderte Daten: kein Übertrag.');
            $this->assertTrue(!str_contains(json_encode($_SESSION), 'geheim'), 'Kein Passwort in der Sitzung.');
        });
    }

    // ---------------------------------------------------------------------
    // Hilfen
    // ---------------------------------------------------------------------

    private function card(string $uid, string $name, string $extra = ''): string
    {
        $parts = explode(' ', $name, 2);
        return "BEGIN:VCARD\r\nVERSION:4.0\r\nUID:{$uid}\r\nFN:{$name}\r\nN:" . ($parts[1] ?? '') . ';' . $parts[0] . ";;;\r\n" . $extra . "END:VCARD\r\n";
    }

    /** @param array<string,mixed> $server */
    private function put(array &$server, string $name, string $data): void
    {
        $server['version']++;
        $href = self::HREF . $name;
        $server['cards'][$href] = ['etag' => '"e' . $server['version'] . '"', 'data' => $data];
        $server['changes'][$href] = $server['version'];
    }

    /** @param array<string,mixed> $server */
    private function remove(array &$server, string $name): void
    {
        $server['version']++;
        unset($server['cards'][self::HREF . $name]);
        $server['changes'][self::HREF . $name] = $server['version'];
    }

    /**
     * Zustandsbehafteter CardDAV-Server (Radicale-ähnlich) für das Adressbuch BOOK_URL.
     *
     * @param array<string,mixed> $server
     */
    private function fakeServer(array &$server): WebDavClient
    {
        return new WebDavClient([80, 443, 5232], function (array $request) use (&$server): array {
            $line = $request['method'] . ' ' . $request['url'] . (str_contains($request['body'], 'addressbook-multiget') ? ' multiget' : '');
            $server['calls'][] = $line;
            $server['allCalls'][] = $line;
            if ($server['down']) {
                throw new WebDavException('connect', 'Der Server ist nicht erreichbar (Verbindung abgelehnt oder unterbrochen).');
            }
            if ($server['forbidden']) {
                return ['status' => 403, 'headers' => [], 'body' => ''];
            }
            $ms = static fn (string $inner): string => '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav" xmlns:cs="http://calendarserver.org/ns/">' . $inner . '</d:multistatus>';
            $ok = static fn (string $href, string $props): string => '<d:response><d:href>' . htmlspecialchars($href, ENT_XML1) . '</d:href><d:propstat><d:prop>' . $props . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>';
            $missing = static fn (string $href): string => '<d:response><d:href>' . htmlspecialchars($href, ENT_XML1) . '</d:href><d:status>HTTP/1.1 404 Not Found</d:status></d:response>';
            $data = static fn (string $vcard): string => str_replace("\r", '&#13;', htmlspecialchars($vcard, ENT_XML1));
            $path = (string) parse_url($request['url'], PHP_URL_PATH);
            if ($path === '/' && $request['method'] === 'PROPFIND') {
                // Ermittlung (Verbindungstest): Adressbuch direkt unter dem Principal.
                return ['status' => 207, 'headers' => [], 'body' => $ms($ok('/', '<d:resourcetype><d:collection/></d:resourcetype><d:current-user-principal><d:href>/anna/</d:href></d:current-user-principal>'))];
            }
            if ($path === '/anna/' && $request['method'] === 'PROPFIND') {
                return ['status' => 207, 'headers' => [], 'body' => $ms($ok('/anna/', '<d:resourcetype><d:collection/><d:principal/></d:resourcetype>')
                    . (($request['headers']['Depth'] ?? '0') === '1' ? $ok(self::HREF, '<d:resourcetype><d:collection/><c:addressbook/></d:resourcetype><d:displayname>Geschäftskontakte</d:displayname>') : ''))];
            }
            if ($path !== self::HREF && !str_starts_with($path, self::HREF)) {
                return ['status' => 404, 'headers' => [], 'body' => ''];
            }
            if ($request['method'] === 'REPORT' && str_contains($request['body'], 'sync-collection')) {
                if (!$server['syncSupported']) {
                    return ['status' => 501, 'headers' => [], 'body' => ''];
                }
                preg_match('#<d:sync-token>(.*?)</d:sync-token>#s', $request['body'], $match);
                $token = html_entity_decode($match[1] ?? '');
                $since = $token === '' ? -1 : (int) substr($token, strlen('urn:sync:'));
                if ($token !== '' && ($server['invalidToken'] || $since > $server['version'])) {
                    return ['status' => 403, 'headers' => [], 'body' => '<?xml version="1.0"?><d:error xmlns:d="DAV:"><d:valid-sync-token/></d:error>'];
                }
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
            if ($request['method'] === 'REPORT' && str_contains($request['body'], 'addressbook-multiget')) {
                preg_match_all('#<d:href>(.*?)</d:href>#s', $request['body'], $matches);
                $inner = '';
                foreach ($matches[1] as $href) {
                    $href = html_entity_decode($href);
                    $server['multigetHrefs']++;
                    $card = $server['cards'][$href] ?? null;
                    $inner .= $card === null ? $missing($href)
                        : $ok($href, '<d:getetag>' . htmlspecialchars($card['etag'], ENT_XML1) . '</d:getetag><c:address-data>' . $data($card['data']) . '</c:address-data>');
                }
                return ['status' => 207, 'headers' => [], 'body' => $ms($inner)];
            }
            if ($request['method'] === 'PROPFIND') {
                if ($server['listingError']) {
                    return ['status' => 500, 'headers' => [], 'body' => ''];
                }
                $inner = $ok(self::HREF, '<d:resourcetype><d:collection/><c:addressbook/></d:resourcetype><cs:getctag>ctag-' . $server['version'] . '</cs:getctag>');
                if (($request['headers']['Depth'] ?? '0') === '1') {
                    foreach ($server['cards'] as $href => $card) {
                        $inner .= $ok($href, '<d:resourcetype/><d:getetag>' . htmlspecialchars($card['etag'], ENT_XML1) . '</d:getetag><d:getcontenttype>text/vcard</d:getcontenttype>');
                    }
                }
                return ['status' => 207, 'headers' => [], 'body' => $ms($inner)];
            }
            if ($request['method'] === 'GET' && isset($server['cards'][$path])) {
                return ['status' => 200, 'headers' => ['ETag' => $server['cards'][$path]['etag']], 'body' => $server['cards'][$path]['data']];
            }
            return ['status' => 405, 'headers' => [], 'body' => ''];
        }, static fn (string $host): array => $host === 'radicale.lan' ? ['192.168.1.10'] : []);
    }

    /** @param array<string,mixed> $env @param array<string,mixed> $server */
    private function syncService(array $env, array &$server, ModuleService $modules): CardDavSyncService
    {
        $contacts = new ContactRepository($env['pdo']);
        return new CardDavSyncService($env['pdo'], $contacts, new ContactBookAccess($env['pdo']),
            new ContactPhotoService($contacts, new AttachmentStore($env['tmp'] . '/documents')), $modules, $env['secrets'], $this->fakeServer($server));
    }

    /** Verbindung zu Radicale (lokales Netz, http) mit ermitteltem Adressbuch. @param array<string,mixed> $env */
    private function connection(array $env): string
    {
        $connection = $env['connections']->create(['name' => 'Radicale', 'baseUrl' => 'http://radicale.lan:5232/', 'username' => 'anna', 'password' => 'geheim',
            'networkScope' => 'private', 'privateConfirmed' => true], self::ADMIN);
        $tested = $env['connections']->test($connection['id'], self::ADMIN);
        $this->assertTrue($tested['ok'], $tested['message']);
        return $connection['id'];
    }

    private function withSync(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-carddav-sync-' . bin2hex(random_bytes(6));
        foreach (['database', 'offers', 'documents', 'templates', 'backups', 'secrets'] as $directory) {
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
            $server = ['cards' => [], 'changes' => [], 'version' => 0, 'calls' => [], 'allCalls' => [], 'multigetHrefs' => 0, 'syncSupported' => true,
                'invalidToken' => false, 'down' => false, 'forbidden' => false, 'listingError' => false];
            $secrets = new SecretBox($tmp . '/secrets/calight.key', '', [$tmp . '/database'], $pdo);
            $env = ['pdo' => $pdo, 'tmp' => $tmp, 'secrets' => $secrets];
            $env['connections'] = new CardDavConnectionService($pdo, $modules, $secrets, $this->fakeServer($server));
            $env['sync'] = $this->syncService($env, $server, $modules);
            $contacts = new ContactRepository($pdo);
            $env['books'] = new CardDavBookService($pdo, $contacts, new ContactPhotoService($contacts, new AttachmentStore($tmp . '/documents')), $env['sync'], $modules);
            $config = new Config($tmp . '/database/app.sqlite', $tmp . '/offers', $tmp . '/documents', $tmp . '/templates', 'calight_test', false, 'Europe/Berlin', '', $tmp . '/backups',
                secretKeyFile: $tmp . '/secrets/calight.key');
            $env['app'] = (new Bootstrap($config, $pdo))->application(dirname(__DIR__, 2));
            $env['connection'] = $this->connection($env);
            $server['calls'] = [];
            $test($env, $server);
        } finally {
            $_SESSION = [];
            $pdo = null;
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($tmp);
        }
    }

    /** @return array<string,mixed>|null */
    private function contact(PDO $pdo, string $bookId, string $uid, bool $required = true): ?array
    {
        $statement = $pdo->prepare('SELECT * FROM contacts WHERE book_id = :book AND uid = :uid');
        $statement->execute(['book' => $bookId, 'uid' => $uid]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($required) {
            $this->assertTrue(is_array($row), 'Kontakt ' . $uid . ' fehlt.');
        }
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed> */
    private function book(PDO $pdo, string $id): array
    {
        $statement = $pdo->prepare('SELECT * FROM contact_books WHERE id = :id');
        $statement->execute(['id' => $id]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private function count(PDO $pdo, string $bookId): int
    {
        $statement = $pdo->prepare('SELECT COUNT(*) FROM contacts WHERE book_id = :book');
        $statement->execute(['book' => $bookId]);
        return (int) $statement->fetchColumn();
    }

    private function assertIntegrity(PDO $pdo): void
    {
        $this->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC), 'Fremdschlüssel konsistent.');
        $this->assertSame('ok', $pdo->query('PRAGMA integrity_check')->fetchColumn());
        $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM contact_remote r JOIN contacts c ON c.id = r.contact_id WHERE c.book_id <> r.book_id")->fetchColumn());
    }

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

    private function get(string $path): Request
    {
        return new Request('GET', $path, [], [], [], '');
    }

    private function login(string $role): void
    {
        $_SESSION = ['user' => ['id' => 'u-' . $role, 'username' => $role . '-test', 'displayName' => $role, 'role' => $role, 'sessionVersion' => 1], 'csrf_token' => 'token'];
    }
}
