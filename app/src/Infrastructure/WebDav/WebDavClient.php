<?php

declare(strict_types=1);

namespace App\Infrastructure\WebDav;

use Closure;

/**
 * Gemeinsamer HTTP-/WebDAV-Client externer Anbindungen (CardDAV, später CalDAV), ohne Fachbezug.
 *
 * Sicherheitsregeln (CONTACTS_CONCEPT 15):
 * - nur http(s), ohne Zugangsdaten in der URL; http nur für ausdrücklich freigegebene lokale Ziele;
 * - Zielports nur aus der Erlaubnisliste (APP_DAV_PORTS);
 * - DNS-Auflösung durch Calight, Prüfung aller Adressen (AddressPolicy) und IP-Pinning
 *   (CURLOPT_RESOLVE) gegen DNS-Rebinding; kein Proxy;
 * - Weiterleitungen werden nicht automatisch verfolgt: höchstens 3, nur gleicher Host und Port
 *   (http → https auf demselben Host erlaubt), jeweils erneut geprüft;
 * - TLS-Prüfung standardmäßig an, optional eigenes CA-Zertifikat;
 * - Zeitlimits und begrenzte Antwortgröße.
 *
 * Für Tests lassen sich Namensauflösung und Transport ersetzen (keine echte Netzwerkverbindung).
 */
final class WebDavClient
{
    private const MAX_REDIRECTS = 3;

    /**
     * @param list<int> $ports erlaubte Zielports
     * @param (Closure(array<string,mixed>):array{status:int,headers:array<string,string>,body:string})|null $transport
     * @param (Closure(string):list<string>)|null $resolver Hostname → IP-Adressen
     */
    public function __construct(
        private readonly array $ports = [80, 443, 5232, 8443],
        private readonly ?Closure $transport = null,
        private readonly ?Closure $resolver = null,
        private readonly int $maxBytes = 4_194_304,
        private readonly int $timeoutSeconds = 20,
    ) {
    }

    /**
     * Schreibende CardDAV-Aufrufe setzen followRedirects=false: Eine Weiterleitung wird dann als
     * Antwort zurückgegeben statt die Änderung an eine andere Adresse erneut zu senden.
     *
     * @param array{username?:string,password?:string,auth?:string,tlsVerify?:bool,caBundle?:?string,allowPrivate?:bool,followRedirects?:bool} $options
     * @param array<string,string> $headers
     */
    public function request(string $method, string $url, array $options, array $headers = [], string $body = ''): WebDavResponse
    {
        $current = $url;
        for ($redirects = 0; ; $redirects++) {
            $target = $this->target($current, (bool) ($options['allowPrivate'] ?? false));
            $raw = ($this->transport ?? Closure::fromCallable([$this, 'curl']))([
                'method' => $method, 'url' => $current, 'host' => $target['host'], 'port' => $target['port'], 'ip' => $target['ip'],
                'headers' => $headers, 'body' => $body, 'options' => $options, 'maxBytes' => $this->maxBytes, 'timeout' => $this->timeoutSeconds,
            ]);
            $response = new WebDavResponse($raw['status'], array_change_key_case($raw['headers'], CASE_LOWER), $raw['body'], $current);
            if (!in_array($response->status, [301, 302, 303, 307, 308], true) || ($options['followRedirects'] ?? true) === false) {
                return $response;
            }
            $location = $response->header('location');
            if ($location === '' || $redirects >= self::MAX_REDIRECTS) {
                throw new WebDavException('redirect', 'Der Server leitet zu oft oder ohne Ziel weiter.');
            }
            $next = self::resolveUrl($current, $location);
            if (!$this->sameOrigin($current, $next)) {
                throw new WebDavException('redirect', 'Der Server leitet auf eine andere Adresse weiter (' . self::display($next) . '). Bitte diese Adresse direkt eintragen.');
            }
            if ($response->status === 303) {
                $method = 'GET';
                $body = '';
            }
            $current = $next;
        }
    }

    /**
     * Prüft eine URL ohne Anfrage (Formularprüfung).
     *
     * @return array{scheme:string,host:string,port:int,ip:string}
     */
    public function target(string $url, bool $allowPrivate): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($parts === false || !in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new WebDavException('invalid_url', 'Bitte eine vollständige Adresse mit http:// oder https:// angeben.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new WebDavException('invalid_url', 'Zugangsdaten gehören nicht in die Adresse, sondern in die Felder Benutzername und Passwort.');
        }
        if (isset($parts['fragment'])) {
            throw new WebDavException('invalid_url', 'Die Adresse darf keinen Anker (#) enthalten.');
        }
        if ($scheme === 'http' && !$allowPrivate) {
            throw new WebDavException('invalid_url', 'Unverschlüsseltes http ist nur für ausdrücklich freigegebene Server im lokalen Netz erlaubt. Bitte https verwenden.');
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (!in_array($port, $this->ports, true)) {
            throw new WebDavException('port', sprintf('Port %d ist nicht freigegeben (erlaubt: %s; anpassbar über APP_DAV_PORTS).', $port, implode(', ', $this->ports)));
        }
        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->resolve($host);
        if ($addresses === []) {
            throw new WebDavException('dns', 'Der Servername „' . $host . '“ konnte nicht aufgelöst werden.');
        }
        foreach ($addresses as $address) {
            if (!AddressPolicy::allowed($address, $allowPrivate)) {
                $class = AddressPolicy::classify($address);
                throw new WebDavException('blocked_address', $class === 'private'
                    ? 'Der Server liegt im lokalen Netz (' . $address . '). Dafür muss die Verbindung ausdrücklich für das lokale Netz freigegeben werden.'
                    : 'Die Zieladresse ' . $address . ' ist aus Sicherheitsgründen gesperrt (z. B. localhost oder Link-Local).');
            }
            if ($scheme === 'http' && AddressPolicy::classify($address) !== 'private') {
                throw new WebDavException('invalid_url', 'Unverschlüsseltes http ist nur im lokalen Netz erlaubt. Bitte https verwenden.');
            }
        }
        $ipv4 = array_values(array_filter($addresses, static fn (string $a): bool => filter_var($a, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false));
        return ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'ip' => $ipv4[0] ?? $addresses[0]];
    }

    public static function resolveUrl(string $base, string $reference): string
    {
        if (preg_match('#^https?://#i', $reference) === 1) {
            return $reference;
        }
        $parts = parse_url($base);
        $origin = strtolower((string) $parts['scheme']) . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($reference, '//')) {
            return strtolower((string) $parts['scheme']) . ':' . $reference;
        }
        if (str_starts_with($reference, '/')) {
            return $origin . $reference;
        }
        $path = (string) ($parts['path'] ?? '/');
        $directory = str_ends_with($path, '/') ? $path : (dirname($path) === '/' ? '/' : dirname($path) . '/');
        return $origin . $directory . $reference;
    }

    /** URL ohne Abfrageteil für Meldungen. */
    public static function display(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host'])) {
            return '';
        }
        return ($parts['scheme'] ?? 'https') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '/');
    }

    private function sameOrigin(string $from, string $to): bool
    {
        $a = parse_url($from);
        $b = parse_url($to);
        if (!is_array($a) || !is_array($b) || strtolower((string) ($a['host'] ?? '')) !== strtolower((string) ($b['host'] ?? ''))) {
            return false;
        }
        $port = static fn (array $p): int => (int) ($p['port'] ?? (strtolower((string) ($p['scheme'] ?? '')) === 'https' ? 443 : 80));
        $schemeA = strtolower((string) ($a['scheme'] ?? ''));
        $schemeB = strtolower((string) ($b['scheme'] ?? ''));
        if ($schemeA === $schemeB) {
            return $port($a) === $port($b);
        }
        // Umstieg auf https beim selben Host ist erlaubt (Port wird erneut gegen die Erlaubnisliste geprüft).
        return $schemeA === 'http' && $schemeB === 'https';
    }

    /** @return list<string> */
    private function resolve(string $host): array
    {
        if ($this->resolver !== null) {
            return ($this->resolver)($host);
        }
        $addresses = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
            $addresses[] = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
        }
        if ($addresses === []) {
            // Fallback (z. B. /etc/hosts oder Docker-interne Namen).
            $addresses = @gethostbynamel($host) ?: [];
        }
        return array_values(array_unique(array_filter($addresses)));
    }

    /**
     * @param array<string,mixed> $request
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    private function curl(array $request): array
    {
        if (!function_exists('curl_init')) {
            throw new WebDavException('connect', 'Die PHP-Erweiterung curl fehlt.');
        }
        $options = $request['options'];
        $handle = curl_init($request['url']);
        $headers = [];
        $body = '';
        $tooLarge = false;
        $outgoing = [];
        foreach ($request['headers'] as $name => $value) {
            $outgoing[] = $name . ': ' . $value;
        }
        $auth = (string) ($options['auth'] ?? 'basic');
        if ($auth === 'bearer' && ($options['password'] ?? '') !== '') {
            $outgoing[] = 'Authorization: Bearer ' . $options['password'];
        }
        $ip = str_contains((string) $request['ip'], ':') ? '[' . $request['ip'] . ']' : $request['ip'];
        $settings = [
            CURLOPT_CUSTOMREQUEST => $request['method'],
            CURLOPT_RESOLVE => [$request['host'] . ':' . $request['port'] . ':' . $ip],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => $request['timeout'],
            CURLOPT_SSL_VERIFYPEER => (bool) ($options['tlsVerify'] ?? true),
            CURLOPT_SSL_VERIFYHOST => ($options['tlsVerify'] ?? true) ? 2 : 0,
            CURLOPT_HTTPHEADER => $outgoing,
            CURLOPT_USERAGENT => 'Calight-WebDAV/1.0',
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body, &$tooLarge, $request): int {
                if (strlen($body) + strlen($chunk) > $request['maxBytes']) {
                    $tooLarge = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if (($options['caBundle'] ?? null) !== null && $options['caBundle'] !== '') {
            $settings[CURLOPT_CAINFO] = $options['caBundle'];
        }
        if ($auth !== 'bearer' && ($options['username'] ?? '') !== '') {
            $settings[CURLOPT_HTTPAUTH] = $auth === 'digest' ? CURLAUTH_DIGEST : CURLAUTH_BASIC;
            $settings[CURLOPT_USERPWD] = $options['username'] . ':' . ($options['password'] ?? '');
        }
        if ($request['body'] !== '') {
            $settings[CURLOPT_POSTFIELDS] = $request['body'];
        }
        curl_setopt_array($handle, $settings);
        $ok = curl_exec($handle);
        $errno = curl_errno($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if ($tooLarge) {
            throw new WebDavException('too_large', 'Die Antwort des Servers ist zu groß.');
        }
        if ($ok === false || $errno !== 0) {
            throw match (true) {
                $errno === CURLE_COULDNT_RESOLVE_HOST => new WebDavException('dns', 'Der Servername konnte nicht aufgelöst werden.'),
                $errno === CURLE_OPERATION_TIMEDOUT => new WebDavException('timeout', 'Der Server antwortet nicht (Zeitüberschreitung).'),
                // Verbindung gar nicht aufgebaut: Die Anfrage hat den Server sicher nicht erreicht.
                $errno === CURLE_COULDNT_CONNECT => new WebDavException('connect', 'Der Server ist nicht erreichbar (Verbindung abgelehnt).'),
                in_array($errno, [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91], true)
                    => new WebDavException('tls', 'Die verschlüsselte Verbindung ist fehlgeschlagen (Zertifikat ungültig oder nicht vertrauenswürdig).'),
                // Abbruch während der Übertragung: Ob eine Änderung angekommen ist, ist offen.
                default => new WebDavException('interrupted', 'Die Verbindung zum Server wurde unterbrochen.'),
            };
        }
        return ['status' => $status, 'headers' => $headers, 'body' => $body];
    }
}
