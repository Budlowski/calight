<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Infrastructure\Security\SecretBox;
use App\Infrastructure\Security\SecretKeyException;
use App\Infrastructure\WebDav\AddressPolicy;
use App\Infrastructure\WebDav\MultiStatus;
use App\Infrastructure\WebDav\WebDavClient;
use App\Infrastructure\WebDav\WebDavException;
use App\Tests\TestCase;
use PDO;

/**
 * Gemeinsame Infrastruktur externer Anbindungen (Phase 4.4.1): Netzwerkregeln (SSRF,
 * DNS-Rebinding, Weiterleitungen), sichere XML-Auswertung und Schlüsselverwaltung.
 * Ohne echte Netzwerkverbindung (ersetzte Namensauflösung und Transport).
 */
final class WebDavSecurityTest extends TestCase
{
    public function testAddressPolicyBlocksInternalTargetsAndNeedsApprovalForPrivateNetworks(): void
    {
        foreach (['127.0.0.1', '0.0.0.0', '169.254.169.254', '224.0.0.1', '255.255.255.255', '::1', 'fe80::1', '::ffff:127.0.0.1', '::ffff:169.254.169.254', 'kein-ip'] as $ip) {
            $this->assertSame('blocked', AddressPolicy::classify($ip), $ip);
            $this->assertTrue(!AddressPolicy::allowed($ip, true), $ip . ' bleibt auch mit Freigabe gesperrt.');
        }
        foreach (['10.1.2.3', '172.16.0.5', '172.31.255.1', '192.168.178.20', '100.64.0.1', 'fd12::1', '::ffff:192.168.1.10'] as $ip) {
            $this->assertSame('private', AddressPolicy::classify($ip), $ip);
            $this->assertTrue(!AddressPolicy::allowed($ip, false) && AddressPolicy::allowed($ip, true), $ip . ' nur mit Freigabe.');
        }
        foreach (['8.8.8.8', '172.32.0.1', '2a00:1450:4001::1'] as $ip) {
            $this->assertSame('public', AddressPolicy::classify($ip), $ip);
        }
    }

    public function testTargetValidationSchemePortsUserinfoAndDnsRebinding(): void
    {
        $dns = ['radicale.lan' => ['192.168.1.10'], 'dav.example.de' => ['93.184.216.34'], 'rebind.example' => ['93.184.216.34', '127.0.0.1'], 'mixed.example' => ['93.184.216.34', '10.0.0.8']];
        $client = new WebDavClient([80, 443, 5232], static fn (array $r): array => ['status' => 200, 'headers' => [], 'body' => ''], static fn (string $host): array => $dns[$host] ?? []);
        $this->assertSame('192.168.1.10', $client->target('http://radicale.lan:5232/', true)['ip']);
        $this->assertSame('93.184.216.34', $client->target('https://dav.example.de/', false)['ip']);
        $kind = function (string $url, bool $private) use ($client): string {
            try {
                $client->target($url, $private);
            } catch (WebDavException $exception) {
                return $exception->kind;
            }
            return 'ok';
        };
        $this->assertSame('blocked_address', $kind('https://radicale.lan:5232/', false), 'Lokales Netz ohne Freigabe.');
        $this->assertSame('invalid_url', $kind('http://dav.example.de/', true), 'Klartext ins Internet.');
        $this->assertSame('invalid_url', $kind('http://radicale.lan:5232/', false), 'http nur mit Freigabe.');
        $this->assertSame('port', $kind('https://dav.example.de:22/', false));
        $this->assertSame('invalid_url', $kind('https://user:geheim@dav.example.de/', false), 'Keine Zugangsdaten in der URL.');
        $this->assertSame('invalid_url', $kind('ftp://dav.example.de/', false));
        $this->assertSame('blocked_address', $kind('https://rebind.example/', true), 'Alle aufgelösten Adressen werden geprüft.');
        $this->assertSame('blocked_address', $kind('https://mixed.example/', false));
        $this->assertSame('dns', $kind('https://unbekannt.example/', false));
        $this->assertSame('blocked_address', $kind('https://127.0.0.1/', true));
        $this->assertSame('blocked_address', $kind('https://[::1]/', true));
    }

    public function testRedirectsOnlyWithinTheSameServerAndAreLimited(): void
    {
        $calls = [];
        $routes = [
            'https://dav.example.de/.well-known/carddav' => ['status' => 301, 'headers' => ['Location' => '/remote.php/dav/'], 'body' => ''],
            'https://dav.example.de/remote.php/dav/' => ['status' => 207, 'headers' => [], 'body' => '<d:multistatus xmlns:d="DAV:"/>'],
            'https://dav.example.de/away' => ['status' => 302, 'headers' => ['Location' => 'https://evil.example/steal'], 'body' => ''],
            'https://dav.example.de/loop' => ['status' => 302, 'headers' => ['Location' => '/loop'], 'body' => ''],
        ];
        $client = new WebDavClient([443], function (array $request) use (&$calls, $routes): array {
            $calls[] = $request['url'];
            return $routes[$request['url']] ?? ['status' => 404, 'headers' => [], 'body' => ''];
        }, static fn (string $host): array => ['93.184.216.34']);
        $response = $client->request('PROPFIND', 'https://dav.example.de/.well-known/carddav', []);
        $this->assertSame([207, 'https://dav.example.de/remote.php/dav/'], [$response->status, $response->url]);
        $this->assertThrows(WebDavException::class, fn () => $client->request('PROPFIND', 'https://dav.example.de/away', []));
        $this->assertTrue(!in_array('https://evil.example/steal', $calls, true), 'Fremde Weiterleitung wird nicht aufgerufen.');
        $before = count($calls);
        $this->assertThrows(WebDavException::class, fn () => $client->request('PROPFIND', 'https://dav.example.de/loop', []));
        $this->assertSame(4, count($calls) - $before, 'Höchstens drei Weiterleitungen.');
    }

    public function testMultiStatusRejectsEntitiesAndReadsOnlySuccessfulProperties(): void
    {
        $xxe = '<?xml version="1.0"?><!DOCTYPE d [<!ENTITY x SYSTEM "file:///etc/passwd">]><d:multistatus xmlns:d="DAV:"><d:response><d:href>&x;</d:href></d:response></d:multistatus>';
        $this->assertThrows(WebDavException::class, fn () => MultiStatus::parse($xxe));
        $this->assertThrows(WebDavException::class, fn () => MultiStatus::parse('kein xml'));
        $entries = MultiStatus::parse('<d:multistatus xmlns:d="DAV:"><d:response><d:href>/a/</d:href>'
            . '<d:propstat><d:prop><d:displayname>Büro</d:displayname></d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>'
            . '<d:propstat><d:prop><d:getctag/></d:prop><d:status>HTTP/1.1 404 Not Found</d:status></d:propstat></d:response></d:multistatus>');
        $this->assertSame(['/a/', ['{DAV:}displayname'], 'Büro'], [$entries[0]['href'], array_keys($entries[0]['props']), $entries[0]['props']['{DAV:}displayname']->textContent]);
    }

    public function testSecretBoxEncryptsWithExternalKeyAndNeverRegeneratesIt(): void
    {
        $dir = sys_get_temp_dir() . '/calight-secret-' . bin2hex(random_bytes(5));
        mkdir($dir . '/data', 0700, true);
        mkdir($dir . '/secrets', 0700, true);
        try {
            $pdo = new PDO('sqlite::memory:');
            $pdo->exec('CREATE TABLE operational_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL, updated_by_user_id TEXT, updated_at TEXT NOT NULL)');
            $keyFile = $dir . '/secrets/calight.key';
            $this->assertSame('unconfigured', (new SecretBox('', '', [], $pdo))->status()['state']);
            $missing = new SecretBox($keyFile, '', [$dir . '/data'], $pdo);
            $this->assertSame('unavailable', $missing->status()['state']);
            $this->assertThrows(SecretKeyException::class, fn () => $missing->encrypt('geheim'));
            $this->assertTrue(!file_exists($keyFile), 'Ein fehlender Schlüssel wird nicht erzeugt.');

            SecretBox::generateKeyFile($keyFile);
            $this->assertSame('0600', substr(sprintf('%o', fileperms($keyFile)), -4));
            $this->assertThrows(\RuntimeException::class, fn () => SecretBox::generateKeyFile($keyFile));
            $box = new SecretBox($keyFile, '', [$dir . '/data'], $pdo);
            $cipher = $box->encrypt('App-Passwort-123');
            $this->assertTrue(str_starts_with($cipher, 'v1:') && !str_contains($cipher, 'App-Passwort'), 'Nur Chiffrat.');
            $this->assertSame('App-Passwort-123', $box->decrypt($cipher));
            $this->assertTrue($cipher !== $box->encrypt('App-Passwort-123'), 'Zufällige Nonce.');
            $this->assertSame($box->fingerprint(), (string) $pdo->query("SELECT setting_value FROM operational_settings WHERE setting_key = 'secrets.key_fingerprint'")->fetchColumn());

            // Falscher Schlüssel: Fingerabdruck passt nicht, nichts wird entschlüsselt.
            $other = $dir . '/secrets/other.key';
            SecretBox::generateKeyFile($other);
            $wrong = new SecretBox($other, '', [], $pdo);
            $this->assertSame('mismatch', $wrong->status()['state']);
            $this->assertThrows(SecretKeyException::class, fn () => $wrong->decrypt($cipher));
            try {
                $wrong->decrypt($cipher);
            } catch (SecretKeyException $exception) {
                $this->assertTrue(!str_contains($exception->getMessage(), 'App-Passwort'), 'Kein Klartext in Meldungen.');
            }
            $this->assertSame('invalid', (new SecretBox('', 'zu-kurz', [], null))->status()['state']);
            $this->assertSame('ok', (new SecretBox('', base64_encode(random_bytes(32)), [], null))->status()['state'], 'Umgebungsvariable als Alternative.');

            // Schlüssel in einem Datenverzeichnis wird nicht verwendet.
            $inData = $dir . '/data/calight.key';
            SecretBox::generateKeyFile($inData);
            $this->assertSame('forbidden_location', (new SecretBox($inData, '', [$dir . '/data'], null))->status()['state']);
        } finally {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($dir);
        }
    }
}
