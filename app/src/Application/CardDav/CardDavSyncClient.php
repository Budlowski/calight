<?php

declare(strict_types=1);

namespace App\Application\CardDav;

use App\Infrastructure\WebDav\MultiStatus;
use App\Infrastructure\WebDav\WebDavClient;
use App\Infrastructure\WebDav\WebDavException;
use App\Infrastructure\WebDav\WebDavResponse;

/**
 * Lesende CardDAV-Abfragen für den Abgleich (Phase 4.4.2, CONTACTS_CONCEPT 6.2): sync-collection
 * (RFC 6578), PROPFIND-Auflistung mit ETags, getctag und addressbook-multiget (RFC 6352).
 * Ausschließlich REPORT, PROPFIND und GET – niemals schreibende Methoden.
 *
 * Alle vom Server gelieferten Ressourcenadressen werden gegen das Adressbuch geprüft: gleicher
 * Ursprung (Schema, Host, Port) und Pfad innerhalb der Adressbuchsammlung. Jede Anfrage läuft über
 * WebDavClient (Adress-, Port-, Weiterleitungs- und Größenprüfung).
 */
final class CardDavSyncClient
{
    public const MULTIGET_BLOCK = 50;
    private const MAX_SYNC_ROUNDS = 20;

    public function __construct(private readonly WebDavClient $http)
    {
    }

    /**
     * sync-collection. Leeres Token = Erstabgleich (liefert alle Mitglieder).
     *
     * @param array<string,mixed> $options
     * @return array{token:string,changed:array<string,string>,removed:list<string>}|null changed: href ⇒ ETag; null = vom Server nicht unterstützt
     * @throws CardDavSyncTokenException bei ungültigem Token
     */
    public function syncCollection(string $bookUrl, string $token, array $options): ?array
    {
        $changed = [];
        $removed = [];
        for ($round = 0; $round < self::MAX_SYNC_ROUNDS; $round++) {
            $body = '<?xml version="1.0" encoding="utf-8"?><d:sync-collection xmlns:d="DAV:"><d:sync-token>' . htmlspecialchars($token, ENT_XML1)
                . '</d:sync-token><d:sync-level>1</d:sync-level><d:prop><d:getetag/></d:prop></d:sync-collection>';
            $response = $this->http->request('REPORT', $bookUrl, $options, ['Depth' => '0', 'Content-Type' => 'application/xml; charset=utf-8'], $body);
            if (in_array($response->status, [403, 409], true) && stripos($response->body, 'valid-sync-token') !== false) {
                throw new CardDavSyncTokenException('Der Server hat den Synchronisierungsstand verworfen.');
            }
            if ($token === '' && in_array($response->status, [400, 403, 405, 415, 501], true) || in_array($response->status, [405, 415, 501], true)) {
                return null;
            }
            CardDavClient::assertStatus($response);
            $parsed = MultiStatus::read($response->body);
            $truncated = false;
            foreach ($parsed['responses'] as $entry) {
                $href = $this->member($bookUrl, $entry['href']);
                if ($href === null) {
                    if ($this->isCollection($bookUrl, $entry['href'])) {
                        $truncated = $truncated || $entry['status'] === 507;
                        continue;
                    }
                    throw new WebDavException('xml', 'Der Server nennt eine Ressource außerhalb des Adressbuchs.');
                }
                if ($entry['status'] === 404) {
                    $removed[] = $href;
                    unset($changed[$href]);
                    continue;
                }
                if ($entry['status'] !== 0 && ($entry['status'] < 200 || $entry['status'] > 299)) {
                    throw new WebDavException('http', 'Der Server meldet für einen Kontakt einen Fehler (' . $entry['status'] . ').', $entry['status']);
                }
                $changed[$href] = self::etag($entry['props']['{DAV:}getetag'] ?? null);
                $removed = array_values(array_diff($removed, [$href]));
            }
            if ($parsed['syncToken'] === '') {
                throw new WebDavException('xml', 'Der Server hat keinen Synchronisierungsstand geliefert.');
            }
            $token = $parsed['syncToken'];
            if (!$truncated) {
                return ['token' => $token, 'changed' => $changed, 'removed' => array_values(array_unique($removed))];
            }
        }
        throw new WebDavException('http', 'Der Server liefert die Änderungen nicht vollständig (zu viele Teilantworten).');
    }

    /**
     * Vollständige Auflistung (Rückfallweg): PROPFIND Depth 1 mit ETags.
     *
     * @param array<string,mixed> $options
     * @return array{items:array<string,string>,ctag:string,syncToken:string} items: href ⇒ ETag
     */
    public function listing(string $bookUrl, array $options): array
    {
        $body = '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:" xmlns:cs="http://calendarserver.org/ns/"><d:prop>'
            . '<d:resourcetype/><d:getetag/><d:getcontenttype/><cs:getctag/><d:sync-token/></d:prop></d:propfind>';
        $response = $this->http->request('PROPFIND', $bookUrl, $options, ['Depth' => '1', 'Content-Type' => 'application/xml; charset=utf-8'], $body);
        CardDavClient::assertStatus($response);
        $items = [];
        $ctag = '';
        $syncToken = '';
        foreach (MultiStatus::parse($response->body) as $entry) {
            if ($this->isCollection($bookUrl, $entry['href'])) {
                $ctag = trim((string) ($entry['props']['{http://calendarserver.org/ns/}getctag'] ?? null)?->textContent);
                $syncToken = trim((string) ($entry['props']['{DAV:}sync-token'] ?? null)?->textContent);
                continue;
            }
            $href = $this->member($bookUrl, $entry['href']);
            if ($href === null) {
                throw new WebDavException('xml', 'Der Server nennt eine Ressource außerhalb des Adressbuchs.');
            }
            if (in_array('{DAV:}collection', MultiStatus::childNames($entry['props']['{DAV:}resourcetype'] ?? null), true)) {
                continue;
            }
            if ($entry['status'] !== 0 && ($entry['status'] < 200 || $entry['status'] > 299)) {
                throw new WebDavException('http', 'Der Server meldet für einen Kontakt einen Fehler (' . $entry['status'] . ').', $entry['status']);
            }
            $type = strtolower(trim((string) ($entry['props']['{DAV:}getcontenttype'] ?? null)?->textContent));
            if ($type !== '' && !str_starts_with($type, 'text/vcard') && !str_starts_with($type, 'text/x-vcard')) {
                continue;
            }
            $items[$href] = self::etag($entry['props']['{DAV:}getetag'] ?? null);
        }
        return ['items' => $items, 'ctag' => $ctag, 'syncToken' => $syncToken];
    }

    /**
     * getctag (Depth 0) – unveränderter Wert bedeutet unveränderte Sammlung.
     *
     * @param array<string,mixed> $options
     */
    public function ctag(string $bookUrl, array $options): string
    {
        $body = '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:" xmlns:cs="http://calendarserver.org/ns/"><d:prop><cs:getctag/></d:prop></d:propfind>';
        $response = $this->http->request('PROPFIND', $bookUrl, $options, ['Depth' => '0', 'Content-Type' => 'application/xml; charset=utf-8'], $body);
        CardDavClient::assertStatus($response);
        foreach (MultiStatus::parse($response->body) as $entry) {
            return trim((string) ($entry['props']['{http://calendarserver.org/ns/}getctag'] ?? null)?->textContent);
        }
        return '';
    }

    /**
     * addressbook-multiget für einen Block; Ressourcen ohne Daten werden einzeln per GET geholt.
     *
     * @param list<string> $hrefs geprüfte Pfade aus member()
     * @param array<string,mixed> $options
     * @return array{cards:array<string,array{etag:string,data:string}>,missing:list<string>}
     */
    public function fetch(string $bookUrl, array $hrefs, array $options): array
    {
        $cards = [];
        $missing = [];
        if ($hrefs === []) {
            return ['cards' => $cards, 'missing' => $missing];
        }
        $body = '<?xml version="1.0" encoding="utf-8"?><c:addressbook-multiget xmlns:d="DAV:" xmlns:c="' . CardDavClient::CARDDAV . '">'
            . '<d:prop><d:getetag/><c:address-data/></d:prop>';
        foreach ($hrefs as $href) {
            $body .= '<d:href>' . htmlspecialchars($href, ENT_XML1) . '</d:href>';
        }
        $body .= '</c:addressbook-multiget>';
        $response = $this->http->request('REPORT', $bookUrl, $options, ['Depth' => '1', 'Content-Type' => 'application/xml; charset=utf-8'], $body);
        $entries = [];
        if (!in_array($response->status, [400, 403, 405, 415, 501], true)) {
            CardDavClient::assertStatus($response);
            foreach (MultiStatus::parse($response->body) as $entry) {
                $href = $this->member($bookUrl, $entry['href']);
                if ($href === null || !in_array($href, $hrefs, true)) {
                    continue;
                }
                if ($entry['status'] === 404) {
                    $missing[] = $href;
                    continue;
                }
                $data = $entry['props']['{' . CardDavClient::CARDDAV . '}address-data'] ?? null;
                if ($data !== null && trim($data->textContent) !== '') {
                    $cards[$href] = ['etag' => self::etag($entry['props']['{DAV:}getetag'] ?? null), 'data' => $data->textContent];
                }
            }
        }
        foreach ($hrefs as $href) {
            if (isset($cards[$href]) || in_array($href, $missing, true)) {
                continue;
            }
            $single = $this->http->request('GET', $this->url($bookUrl, $href), $options, ['Accept' => 'text/vcard']);
            if ($single->status === 404 || $single->status === 410) {
                $missing[] = $href;
                continue;
            }
            self::assertGet($single);
            $cards[$href] = ['etag' => trim($single->header('etag')), 'data' => $single->body];
        }
        return ['cards' => $cards, 'missing' => $missing];
    }

    /**
     * Kanonischer Pfad einer Mitgliedsressource oder null, wenn die Adresse nicht direkt im
     * Adressbuch liegt (anderer Ursprung, anderer Pfad, die Sammlung selbst).
     */
    public function member(string $bookUrl, string $href): ?string
    {
        if ($href === '') {
            return null;
        }
        $resolved = WebDavClient::resolveUrl($bookUrl, $href);
        if (!self::sameOrigin($bookUrl, $resolved)) {
            return null;
        }
        $base = self::canonical((string) (parse_url($bookUrl, PHP_URL_PATH) ?? '/'));
        $base = rtrim($base, '/') . '/';
        $path = self::canonical((string) (parse_url($resolved, PHP_URL_PATH) ?? ''));
        if (!str_starts_with($path, $base) || strlen($path) <= strlen($base)) {
            return null;
        }
        $rest = substr($path, strlen($base));
        if ($rest === '' || str_contains(rtrim($rest, '/'), '/') || str_contains($rest, '..')) {
            return null;
        }
        return $path;
    }

    /** Volle Adresse einer geprüften Ressource (für GET). */
    public function url(string $bookUrl, string $path): string
    {
        return WebDavClient::resolveUrl($bookUrl, $path);
    }

    private function isCollection(string $bookUrl, string $href): bool
    {
        $resolved = WebDavClient::resolveUrl($bookUrl, $href);
        return self::sameOrigin($bookUrl, $resolved)
            && rtrim(self::canonical((string) (parse_url($resolved, PHP_URL_PATH) ?? '/')), '/') === rtrim(self::canonical((string) (parse_url($bookUrl, PHP_URL_PATH) ?? '/')), '/');
    }

    /** Einheitliche Kodierung: jedes Pfadsegment dekodiert und neu kodiert. */
    public static function canonical(string $path): string
    {
        return implode('/', array_map(static fn (string $segment): string => rawurlencode(rawurldecode($segment)), explode('/', $path)));
    }

    private static function sameOrigin(string $a, string $b): bool
    {
        $pa = parse_url($a);
        $pb = parse_url($b);
        if (!is_array($pa) || !is_array($pb)) {
            return false;
        }
        $port = static fn (array $p): int => (int) ($p['port'] ?? (strtolower((string) ($p['scheme'] ?? '')) === 'https' ? 443 : 80));
        return strtolower((string) ($pa['scheme'] ?? '')) === strtolower((string) ($pb['scheme'] ?? ''))
            && strtolower((string) ($pa['host'] ?? '')) === strtolower((string) ($pb['host'] ?? '')) && $port($pa) === $port($pb);
    }

    private static function etag(?\DOMElement $property): string
    {
        return trim((string) $property?->textContent);
    }

    private static function assertGet(WebDavResponse $response): void
    {
        if ($response->status >= 200 && $response->status < 300) {
            return;
        }
        CardDavClient::assertStatus(new WebDavResponse($response->status === 207 ? 500 : $response->status, $response->headers, '', $response->url));
    }
}
