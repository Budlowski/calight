<?php

declare(strict_types=1);

namespace App\Application\CardDav;

use App\Infrastructure\WebDav\MultiStatus;
use App\Infrastructure\WebDav\WebDavClient;
use App\Infrastructure\WebDav\WebDavException;
use App\Infrastructure\WebDav\WebDavResponse;
use DOMElement;

/**
 * CardDAV-spezifische Abfragen (RFC 6352, RFC 6764, RFC 5397) über den gemeinsamen WebDavClient.
 * Phase 4.4.1: ausschließlich lesende PROPFIND-Abfragen zur Adressbuchermittlung – keine
 * Kontakte, keine Änderungen auf dem Server.
 *
 * Ablauf: angegebene URL (direktes Adressbuch?) → current-user-principal (ggf. über
 * /.well-known/carddav) → addressbook-home-set → PROPFIND Depth 1 → Adressbücher.
 */
final class CardDavClient
{
    public const CARDDAV = 'urn:ietf:params:xml:ns:carddav';
    private const PROPS = '<d:resourcetype/><d:displayname/><d:current-user-principal/><d:current-user-privilege-set/>'
        . '<c:addressbook-home-set/><c:addressbook-description/><c:supported-address-data/>';

    public function __construct(private readonly WebDavClient $http)
    {
    }

    /**
     * @param array<string,mixed> $options WebDavClient-Optionen (Zugangsdaten, TLS, Netzbereich)
     * @return array{principal:string,homeSet:string,direct:bool,books:list<array{url:string,name:string,description:string,access:string,vcardVersions:list<string>}>}
     */
    public function discover(string $url, array $options): array
    {
        $start = $this->propfind($url, $options, 0, true);
        if ($start !== null) {
            $own = $this->find($start, $url)['props'] ?? [];
            if ($this->isAddressbook($own)) {
                return ['principal' => '', 'homeSet' => '', 'direct' => true, 'books' => [$this->book($url, $own)]];
            }
            $principal = MultiStatus::href($own['{' . MultiStatus::DAV . '}current-user-principal'] ?? null);
            $home = MultiStatus::href($own['{' . self::CARDDAV . '}addressbook-home-set'] ?? null);
        } else {
            $principal = '';
            $home = '';
        }
        if ($principal === '' && $home === '') {
            // RFC 6764: Dienstermittlung über /.well-known/carddav desselben Servers.
            $wellKnown = WebDavClient::resolveUrl($url, '/.well-known/carddav');
            $known = $this->propfind($wellKnown, $options, 0, true);
            $props = $known[0]['props'] ?? [];
            $principal = MultiStatus::href($props['{' . MultiStatus::DAV . '}current-user-principal'] ?? null);
            $home = MultiStatus::href($props['{' . self::CARDDAV . '}addressbook-home-set'] ?? null);
            if ($principal === '' && $home === '') {
                throw new WebDavException('not_dav', 'Unter dieser Adresse wurde kein CardDAV-Dienst gefunden. Bitte die Adresse des Adressbuchs oder des CardDAV-Servers prüfen.');
            }
        }
        $principal = $principal !== '' ? WebDavClient::resolveUrl($url, $principal) : '';
        if ($home === '' && $principal !== '') {
            $principalProps = $this->propfind($principal, $options, 0, false) ?? [];
            $home = MultiStatus::href(($this->find($principalProps, $principal)['props'] ?? [])['{' . self::CARDDAV . '}addressbook-home-set'] ?? null);
            // Manche Server (z. B. Radicale) führen die Adressbücher direkt unter dem Principal.
            $home = $home !== '' ? $home : $principal;
        }
        $home = WebDavClient::resolveUrl($url, $home);
        $books = [];
        foreach ($this->propfind($home, $options, 1, false) ?? [] as $entry) {
            if ($this->isAddressbook($entry['props'])) {
                $books[] = $this->book(WebDavClient::resolveUrl($home, $entry['href']), $entry['props']);
            }
        }
        usort($books, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        return ['principal' => $principal, 'homeSet' => $home, 'direct' => false, 'books' => $books];
    }

    /**
     * @param array<string,mixed> $options
     * @return list<array{href:string,props:array<string,DOMElement>}>|null null: nicht gefunden (nur bei $tolerant)
     */
    private function propfind(string $url, array $options, int $depth, bool $tolerant): ?array
    {
        $body = '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:" xmlns:c="' . self::CARDDAV . '"><d:prop>' . self::PROPS . '</d:prop></d:propfind>';
        $response = $this->http->request('PROPFIND', $url, $options, ['Depth' => (string) $depth, 'Content-Type' => 'application/xml; charset=utf-8'], $body);
        if ($tolerant && in_array($response->status, [404, 405, 501], true)) {
            return null;
        }
        self::assertStatus($response);
        return MultiStatus::parse($response->body);
    }

    /** Verständliche Fehlermeldung je HTTP-Status (ohne Zugangsdaten). */
    public static function assertStatus(WebDavResponse $response): void
    {
        if ($response->status === 207) {
            return;
        }
        throw match (true) {
            $response->status === 401 => new WebDavException('auth', 'Anmeldung abgelehnt (401): Benutzername oder Passwort prüfen.', 401),
            $response->status === 403 => new WebDavException('forbidden', 'Zugriff verweigert (403): Das Konto darf diese Adresse nicht lesen.', 403),
            $response->status === 404 => new WebDavException('not_found', 'Adresse nicht gefunden (404): ' . WebDavClient::display($response->url), 404),
            in_array($response->status, [405, 501], true) => new WebDavException('not_dav', 'Der Server unterstützt unter dieser Adresse kein WebDAV/CardDAV.', $response->status),
            $response->status >= 500 => new WebDavException('http', 'Der Server meldet einen Fehler (' . $response->status . ').', $response->status),
            default => new WebDavException('http', 'Unerwartete Antwort des Servers (' . $response->status . ').', $response->status),
        };
    }

    /**
     * @param list<array{href:string,props:array<string,DOMElement>}> $entries
     * @return array{href:string,props:array<string,DOMElement>}|null
     */
    private function find(array $entries, string $url): ?array
    {
        $path = rtrim((string) (parse_url($url, PHP_URL_PATH) ?: '/'), '/');
        foreach ($entries as $entry) {
            $href = rtrim((string) (parse_url($entry['href'], PHP_URL_PATH) ?? $entry['href']), '/');
            if (rawurldecode($href) === rawurldecode($path)) {
                return $entry;
            }
        }
        return $entries[0] ?? null;
    }

    /** @param array<string,DOMElement> $props */
    private function isAddressbook(array $props): bool
    {
        return in_array('{' . self::CARDDAV . '}addressbook', MultiStatus::childNames($props['{' . MultiStatus::DAV . '}resourcetype'] ?? null), true);
    }

    /**
     * @param array<string,DOMElement> $props
     * @return array{url:string,name:string,description:string,access:string,vcardVersions:list<string>}
     */
    private function book(string $url, array $props): array
    {
        $name = trim((string) ($props['{' . MultiStatus::DAV . '}displayname'] ?? null)?->textContent);
        if ($name === '') {
            $name = rawurldecode(basename(rtrim((string) parse_url($url, PHP_URL_PATH), '/')));
        }
        $privileges = $props['{' . MultiStatus::DAV . '}current-user-privilege-set'] ?? null;
        $names = MultiStatus::childNames($privileges);
        $access = $privileges === null ? 'unknown'
            : (array_intersect(['{DAV:}write', '{DAV:}write-content', '{DAV:}bind', '{DAV:}all'], $names) !== [] ? 'write'
            : (in_array('{DAV:}read', $names, true) ? 'read' : 'none'));
        $versions = [];
        foreach (($props['{' . self::CARDDAV . '}supported-address-data'] ?? null)?->getElementsByTagNameNS(self::CARDDAV, 'address-data-type') ?? [] as $type) {
            $version = $type instanceof DOMElement ? $type->getAttribute('version') : '';
            if ($version !== '') {
                $versions[] = $version;
            }
        }
        return [
            'url' => $url,
            'name' => mb_substr($name, 0, 200),
            'description' => mb_substr(trim((string) ($props['{' . self::CARDDAV . '}addressbook-description'] ?? null)?->textContent), 0, 500),
            'access' => $access,
            'vcardVersions' => array_values(array_unique($versions)),
        ];
    }
}
