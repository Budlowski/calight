<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Application;
use App\Application\Bootstrap;
use App\Application\CardDav\CardDavConnectionService;
use App\Application\Config;
use App\Application\ModuleService;
use App\Domain\Contact\ContactConflictException;
use App\Domain\Contact\ContactValidationException;
use App\Http\AccessDeniedException;
use App\Http\Request;
use App\Http\Response;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Security\SecretBox;
use App\Infrastructure\WebDav\WebDavClient;
use App\Infrastructure\WebDav\WebDavException;
use App\Security\AuthorizationPolicy;
use App\Tests\TestCase;
use PDO;

/**
 * Phase 4.4.1: Modul „CardDAV-Anbindung“, Verbindungsverwaltung, verschlüsselte Zugangsdaten,
 * Verbindungstest und Adressbuchermittlung. Server werden nachgebildet (Radicale- und
 * Nextcloud-ähnliche Antworten); es findet keine echte Netzwerkverbindung statt.
 */
final class CardDavConnectionTest extends TestCase
{
    private const ADMIN = ['id' => 'u-admin', 'role' => 'admin'];

    public function testModuleIsOffByDefaultAndOnlyAdministratorsManageConnections(): void
    {
        $this->withApplication(function (Application $app, PDO $pdo, string $tmp): void {
            $modules = new ModuleService($pdo);
            $this->assertTrue(!$modules->isEnabled('carddav'), 'Standardmäßig deaktiviert.');
            $this->assertTrue($modules->isEnabled('work_tracking') && $modules->isEnabled('procurement'), 'Bestehende Module bleiben aktiv.');
            $this->assertSame(['contact_books.manage'], AuthorizationPolicy::required(new Request('GET', '/api/carddav/connections', [], [], [], '')));
            $this->assertSame('carddav', ModuleService::moduleForPath('/api/carddav/connections'));

            $this->login('office');
            $this->assertSame(403, $app->handle($this->get('/api/carddav/connections'))->status);
            $this->assertThrows(AccessDeniedException::class, fn () => $modules->setEnabled('carddav', true, false, ['id' => 'u-office', 'role' => 'office']));

            $this->login('admin');
            $overview = $this->data($app->handle($this->get('/api/carddav/connections')));
            $this->assertSame([false, 'ok', []], [$overview['moduleEnabled'], $overview['key']['state'], $overview['connections']]);
            $payload = ['name' => 'Radicale', 'baseUrl' => 'http://192.168.1.10:5232/', 'username' => 'anna', 'password' => 'geheim', 'networkScope' => 'private', 'privateConfirmed' => true];
            $blocked = $this->send($app, 'POST', '/api/carddav/connections', $payload);
            $this->assertSame(409, $blocked->status, 'Deaktiviertes Modul sperrt schreibende Aufrufe.');
            $this->assertSame(409, $this->send($app, 'POST', '/api/carddav/connections/test', $payload)->status, 'Kein Verbindungstest bei deaktiviertem Modul.');

            $this->assertSame(true, $modules->setEnabled('carddav', true, false, ['id' => 'u-admin', 'role' => 'admin'])['saved']);
            $app = $this->application($pdo, $tmp); // neue Anfrage = neuer Modulzustand (wie im Betrieb)
            $created = $this->send($app, 'POST', '/api/carddav/connections', $payload);
            $this->assertSame(201, $created->status, $created->body);
            $connection = $this->data($created);
            $this->assertTrue(!str_contains($created->body, 'geheim') && !str_contains($created->body, 'v1:'), 'Kein Passwort und kein Chiffrat in der Antwort.');
            $this->assertSame([true, 'private', 'unknown'], [$connection['secretSet'], $connection['networkScope'], $connection['state']]);
            $stored = (string) $pdo->query("SELECT secret_ciphertext FROM carddav_connections")->fetchColumn();
            $this->assertTrue(str_starts_with($stored, 'v1:') && !str_contains($stored, 'geheim'), 'Passwort nur verschlüsselt gespeichert.');

            // Bearbeiten ohne Passwort behält das gespeicherte; neues Passwort ersetzt es.
            $this->assertSame(200, $this->send($app, 'PUT', '/api/carddav/connections/' . $connection['id'], ['password' => ''] + $payload + ['name' => 'Radicale Büro'])->status);
            $this->assertSame($stored, (string) $pdo->query("SELECT secret_ciphertext FROM carddav_connections")->fetchColumn());
            $this->send($app, 'PUT', '/api/carddav/connections/' . $connection['id'], ['password' => 'neu'] + $payload);
            $this->assertTrue($stored !== (string) $pdo->query("SELECT secret_ciphertext FROM carddav_connections")->fetchColumn());

            // Entfernen bleibt bei deaktiviertem Modul möglich, Pausieren nicht.
            $modules->setEnabled('carddav', false, true, ['id' => 'u-admin', 'role' => 'admin']);
            $app = $this->application($pdo, $tmp);
            $this->assertSame('disabled', $this->data($app->handle($this->get('/api/carddav/connections')))['connections'][0]['state'], 'Daten bleiben erhalten.');
            $this->assertSame(409, $this->send($app, 'POST', '/api/carddav/connections/' . $connection['id'] . '/pause', [])->status);
            $this->assertSame(200, $this->send($app, 'POST', '/api/carddav/connections/' . $connection['id'] . '/remove', [])->status);
            $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM carddav_connections')->fetchColumn());
        });
    }

    public function testValidationRequiresExplicitApprovalForLocalNetworkAndDisabledTls(): void
    {
        $this->withService(function (CardDavConnectionService $service): void {
            $base = ['name' => 'Radicale', 'baseUrl' => 'http://192.168.1.10:5232/', 'username' => 'anna', 'password' => 'x'];
            $this->assertThrows(ContactValidationException::class, fn () => $service->create($base, self::ADMIN), 'http ohne Freigabe.');
            $this->assertThrows(ContactValidationException::class, fn () => $service->create(['networkScope' => 'private'] + $base, self::ADMIN), 'Freigabe nicht bestätigt.');
            $this->assertThrows(ContactValidationException::class, fn () => $service->create(['baseUrl' => 'https://anna:pw@dav.example.de/'] + $base, self::ADMIN));
            $this->assertThrows(ContactValidationException::class, fn () => $service->create(['baseUrl' => 'https://dav.example.de/', 'tlsVerify' => false] + $base, self::ADMIN));
            $ok = $service->create(['baseUrl' => 'dav.example.de', 'tlsVerify' => false, 'tlsConfirmed' => true] + $base, self::ADMIN);
            $this->assertSame(['https://dav.example.de', false], [$ok['baseUrl'], $ok['tlsVerify']]);
            $this->assertThrows(AccessDeniedException::class, fn () => $service->overview(['id' => 'u-office', 'role' => 'office']));
        });
    }

    public function testDiscoveryWithRadicaleLikeServerInLocalNetwork(): void
    {
        $this->withService(function (CardDavConnectionService $service, PDO $pdo, array &$calls): void {
            $connection = $service->create(['name' => 'Radicale', 'baseUrl' => 'http://radicale.lan:5232/', 'username' => 'anna', 'password' => 'geheim',
                'networkScope' => 'private', 'privateConfirmed' => true], self::ADMIN);
            $result = $service->test($connection['id'], self::ADMIN);
            $this->assertSame(true, $result['ok'], $result['message']);
            $books = $result['connection']['books'];
            $this->assertSame([['Geteilt', 'read'], ['Kontakte', 'write']], array_map(static fn (array $b): array => [$b['name'], $b['access']], $books), 'Nur Adressbücher, keine Kalender; Rechte erkannt.');
            $this->assertSame(['http://radicale.lan:5232/anna/kontakte/', ['4.0', '3.0']], [$books[1]['url'], $books[1]['vcardVersions']]);
            $this->assertSame(['ok', 'ok'], [$result['connection']['health'], $result['connection']['state']]);
            $this->assertTrue($result['connection']['lastCheckedAt'] !== null);
            $this->assertTrue(count(array_filter($calls, static fn (array $c): bool => $c['method'] !== 'PROPFIND')) === 0, 'Nur lesende PROPFIND-Anfragen.');
            $this->assertTrue(count(array_filter($calls, static fn (array $c): bool => ($c['options']['password'] ?? '') === 'geheim' && $c['ip'] === '192.168.1.10')) === count($calls), 'Entschlüsseltes Passwort, gepinnte Adresse.');

            // Pausiert: keine Anfrage.
            $before = count($calls);
            $service->setPaused($connection['id'], true, self::ADMIN);
            $this->assertThrows(ContactConflictException::class, fn () => $service->test($connection['id'], self::ADMIN));
            $this->assertSame($before, count($calls));
            $resumed = $service->setPaused($connection['id'], false, self::ADMIN);
            $this->assertTrue($resumed['pausedAt'] === null && $resumed['resumedAt'] !== null);
        });
    }

    public function testDiscoveryViaWellKnownPrincipalAndHomeSetAndDirectAddressbook(): void
    {
        $this->withService(function (CardDavConnectionService $service): void {
            $nextcloud = $service->create(['name' => 'Nextcloud', 'baseUrl' => 'https://cloud.example.de/', 'username' => 'max', 'password' => 'app-token'], self::ADMIN);
            $result = $service->test($nextcloud['id'], self::ADMIN);
            $this->assertSame(true, $result['ok'], $result['message']);
            $this->assertSame([['Kontakte', 'write', 'https://cloud.example.de/remote.php/dav/addressbooks/users/max/contacts/']],
                array_map(static fn (array $b): array => [$b['name'], $b['access'], $b['url']], $result['connection']['books']));

            $direct = $service->testInput(['name' => 'Direkt', 'baseUrl' => 'https://cloud.example.de/remote.php/dav/addressbooks/users/max/contacts/', 'username' => 'max', 'password' => 'app-token'], self::ADMIN);
            $this->assertSame([true, 'Kontakte'], [$direct['ok'], $direct['books'][0]['name'] ?? null], $direct['message']);

            // Ungespeicherter Test einer bestehenden Verbindung nutzt das gespeicherte Passwort.
            $kept = $service->testInput(['id' => $nextcloud['id'], 'name' => 'Nextcloud', 'baseUrl' => 'https://cloud.example.de/', 'username' => 'max', 'password' => ''], self::ADMIN);
            $this->assertSame(true, $kept['ok'], $kept['message']);
        });
    }

    public function testErrorsAreUnderstandableAndStoredWithoutCredentials(): void
    {
        $this->withService(function (CardDavConnectionService $service, PDO $pdo): void {
            $wrong = $service->create(['name' => 'Falsch', 'baseUrl' => 'https://cloud.example.de/', 'username' => 'max', 'password' => 'falsch-geheim'], self::ADMIN);
            $result = $service->test($wrong['id'], self::ADMIN);
            $this->assertSame([false, 'error'], [$result['ok'], $result['connection']['health']]);
            $this->assertTrue(str_contains($result['message'], '401') && !str_contains($result['message'], 'falsch-geheim'));
            $down = $service->create(['name' => 'Aus', 'baseUrl' => 'https://down.example.de/', 'username' => 'x', 'password' => 'y'], self::ADMIN);
            $this->assertSame('unreachable', $service->test($down['id'], self::ADMIN)['connection']['health']);
            $local = $service->testInput(['name' => 'Lokal', 'baseUrl' => 'https://radicale.lan:5232/', 'username' => 'a', 'password' => 'b'], self::ADMIN);
            $this->assertTrue(!$local['ok'] && str_contains($local['message'], 'lokalen Netz'), 'Lokales Ziel ohne Freigabe.');
            $none = $service->testInput(['name' => 'Kein DAV', 'baseUrl' => 'https://www.example.de/', 'username' => 'a', 'password' => 'b'], self::ADMIN);
            $this->assertTrue(!$none['ok'] && str_contains($none['message'], 'CardDAV'), $none['message']);
            $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM carddav_connections WHERE last_error LIKE '%geheim%'")->fetchColumn());
        });
    }

    public function testMissingOrWrongKeyOnlyAffectsCardDavAndLocalContactsKeepWorking(): void
    {
        $this->withApplication(function (Application $app, PDO $pdo, string $tmp): void {
            $this->login('admin');
            (new ModuleService($pdo))->setEnabled('carddav', true, false, ['id' => 'u-admin', 'role' => 'admin']);
            $this->assertSame(201, $this->send($app, 'POST', '/api/carddav/connections', ['name' => 'Cloud', 'baseUrl' => 'https://cloud.example.de/', 'username' => 'max', 'password' => 'pw'])->status);
            // Schlüsseldatei fehlt: Verbindung braucht neue Zugangsdaten, lokale Kontakte arbeiten weiter.
            rename($tmp . '/secrets/calight.key', $tmp . '/secrets/weg.key');
            $app = $this->application($pdo, $tmp);
            $overview = $this->data($app->handle($this->get('/api/carddav/connections')));
            $this->assertSame(['unavailable', 'credentials_missing'], [$overview['key']['state'], $overview['connections'][0]['state']]);
            $this->assertTrue(!file_exists($tmp . '/secrets/calight.key'), 'Kein automatisch neuer Schlüssel.');
            $this->assertSame(409, $this->send($app, 'POST', '/api/carddav/connections', ['name' => 'Neu', 'baseUrl' => 'https://cloud.example.de/', 'username' => 'max', 'password' => 'pw'])->status);
            $this->assertSame(201, $this->send($app, 'POST', '/api/contacts', ['card' => ['kind' => 'org', 'organization' => 'Lokal GmbH'], 'customer_role' => true])->status, 'Lokale Kontakte unverändert nutzbar.');
            $this->assertSame(200, $app->handle($this->get('/api/contact-books'))->status);

            // Anderer Schlüssel: erkannt über den Fingerabdruck.
            SecretBox::generateKeyFile($tmp . '/secrets/calight.key');
            $app = $this->application($pdo, $tmp);
            $this->assertSame('mismatch', $this->data($app->handle($this->get('/api/carddav/connections')))['key']['state']);
        });
    }

    // ---------------------------------------------------------------------

    /** Nachgebildete Server: Radicale (lokal, http:5232), Nextcloud (https), Fehlerfälle. */
    private function fakeServer(array &$calls): WebDavClient
    {
        $dns = ['radicale.lan' => ['192.168.1.10'], 'cloud.example.de' => ['93.184.216.34'], 'www.example.de' => ['93.184.216.35'], 'down.example.de' => ['93.184.216.36']];
        $ms = static fn (string $inner): string => '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav">' . $inner . '</d:multistatus>';
        $res = static fn (string $href, string $props): string => '<d:response><d:href>' . $href . '</d:href><d:propstat><d:prop>' . $props . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>';
        $book = '<d:resourcetype><d:collection/><c:addressbook/></d:resourcetype>';
        $write = '<d:current-user-privilege-set><d:privilege><d:read/></d:privilege><d:privilege><d:write/></d:privilege></d:current-user-privilege-set>';
        $read = '<d:current-user-privilege-set><d:privilege><d:read/></d:privilege></d:current-user-privilege-set>';
        $versions = '<c:supported-address-data><c:address-data-type content-type="text/vcard" version="4.0"/><c:address-data-type content-type="text/vcard" version="3.0"/></c:supported-address-data>';
        $routes = [
            // Radicale: Wurzel nennt den Principal, Adressbücher direkt darunter (ohne home-set).
            'http://radicale.lan:5232/|0' => $ms($res('/', '<d:resourcetype><d:collection/></d:resourcetype><d:current-user-principal><d:href>/anna/</d:href></d:current-user-principal>')),
            'http://radicale.lan:5232/anna/|0' => $ms($res('/anna/', '<d:resourcetype><d:collection/><d:principal/></d:resourcetype>')),
            'http://radicale.lan:5232/anna/|1' => $ms($res('/anna/', '<d:resourcetype><d:collection/></d:resourcetype>')
                . $res('/anna/kontakte/', $book . '<d:displayname>Kontakte</d:displayname>' . $write . $versions)
                . $res('/anna/kalender/', '<d:resourcetype><d:collection/><cal:calendar xmlns:cal="urn:ietf:params:xml:ns:caldav"/></d:resourcetype><d:displayname>Kalender</d:displayname>')
                . $res('/anna/geteilt/', $book . '<d:displayname>Geteilt</d:displayname>' . $read)),
            // Nextcloud: Wurzel ist kein DAV, Ermittlung über /.well-known/carddav mit Weiterleitung.
            'https://cloud.example.de/.well-known/carddav|0' => 301,
            'https://cloud.example.de/remote.php/dav/|0' => $ms($res('/remote.php/dav/', '<d:current-user-principal><d:href>/remote.php/dav/principals/users/max/</d:href></d:current-user-principal>')),
            'https://cloud.example.de/remote.php/dav/principals/users/max/|0' => $ms($res('/remote.php/dav/principals/users/max/', '<c:addressbook-home-set><d:href>/remote.php/dav/addressbooks/users/max/</d:href></c:addressbook-home-set>')),
            'https://cloud.example.de/remote.php/dav/addressbooks/users/max/|1' => $ms($res('/remote.php/dav/addressbooks/users/max/', '<d:resourcetype><d:collection/></d:resourcetype>')
                . $res('/remote.php/dav/addressbooks/users/max/contacts/', $book . '<d:displayname>Kontakte</d:displayname>' . $write)),
            'https://cloud.example.de/remote.php/dav/addressbooks/users/max/contacts/|0' => $ms($res('/remote.php/dav/addressbooks/users/max/contacts/', $book . '<d:displayname>Kontakte</d:displayname>' . $write)),
        ];
        return new WebDavClient([80, 443, 5232], function (array $request) use (&$calls, $routes): array {
            $calls[] = $request;
            if ($request['host'] === 'down.example.de') {
                throw new WebDavException('connect', 'Der Server ist nicht erreichbar (Verbindung abgelehnt oder unterbrochen).');
            }
            if ($request['host'] === 'cloud.example.de' && ($request['options']['password'] ?? '') !== 'app-token') {
                return ['status' => 401, 'headers' => [], 'body' => ''];
            }
            $route = $routes[$request['url'] . '|' . ($request['headers']['Depth'] ?? '0')] ?? null;
            if ($route === 301) {
                return ['status' => 301, 'headers' => ['Location' => '/remote.php/dav/'], 'body' => ''];
            }
            return $route === null ? ['status' => 404, 'headers' => [], 'body' => 'Not found'] : ['status' => 207, 'headers' => [], 'body' => $route];
        }, static fn (string $host): array => $dns[$host] ?? []);
    }

    private function withService(callable $test): void
    {
        $this->withApplication(function (Application $app, PDO $pdo, string $tmp) use ($test): void {
            $modules = new ModuleService($pdo);
            $modules->setEnabled('carddav', true, false, self::ADMIN);
            $calls = [];
            $service = new CardDavConnectionService($pdo, $modules, new SecretBox($tmp . '/secrets/calight.key', '', [$tmp . '/database'], $pdo), $this->fakeServer($calls));
            $test($service, $pdo, $calls);
        });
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

    private function application(PDO $pdo, string $tmp): Application
    {
        $config = new Config($tmp . '/database/app.sqlite', $tmp . '/offers', $tmp . '/documents', $tmp . '/templates', 'calight_test', false, 'Europe/Berlin', '', $tmp . '/backups',
            secretKeyFile: $tmp . '/secrets/calight.key');
        return (new Bootstrap($config, $pdo))->application(dirname(__DIR__, 2));
    }

    private function withApplication(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-carddav-' . bin2hex(random_bytes(6));
        foreach (['database', 'offers', 'documents', 'templates', 'backups', 'secrets'] as $directory) {
            mkdir($tmp . '/' . $directory, 0770, true);
        }
        try {
            SecretBox::generateKeyFile($tmp . '/secrets/calight.key');
            $pdo = ConnectionFactory::create($tmp . '/database/app.sqlite');
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            foreach (['technician', 'office', 'admin'] as $role) {
                $pdo->prepare("INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES(:id,:name,'hash',:name,:role,1,'2026-11-01T00:00:00Z','2026-11-01T00:00:00Z')")
                    ->execute(['id' => 'u-' . $role, 'name' => $role . '-test', 'role' => $role]);
            }
            $test($this->application($pdo, $tmp), $pdo, $tmp);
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
