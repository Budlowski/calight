<?php

declare(strict_types=1);

namespace App\Infrastructure\WebDav;

/**
 * Netzwerkregeln für ausgehende WebDAV-Anfragen (SSRF-Schutz, CONTACTS_CONCEPT 15).
 *
 * - Immer gesperrt: Loopback, „dieses Netz“ (0.0.0.0/8), Link-Local (inkl. Cloud-Metadaten
 *   169.254.169.254), Multicast, Broadcast, reservierte und Dokumentationsnetze, IPv4-gemappte
 *   IPv6-Adressen auf gesperrte Ziele.
 * - Private Netze (RFC 1918, CGNAT 100.64/10, IPv6-ULA fc00::/7) nur, wenn die Verbindung
 *   ausdrücklich für das lokale Netz freigegeben ist (network_scope = private).
 */
final class AddressPolicy
{
    private const BLOCKED_V4 = [
        '0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '192.0.0.0/24', '192.0.2.0/24', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4', '255.255.255.255/32',
    ];
    private const PRIVATE_V4 = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10'];
    private const BLOCKED_V6 = ['::/128', '::1/128', 'fe80::/10', 'ff00::/8', '2001:db8::/32', '64:ff9b::/96', '100::/64'];
    private const PRIVATE_V6 = ['fc00::/7'];

    /** 'public', 'private' oder 'blocked'. */
    public static function classify(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return 'blocked';
        }
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            $mapped = inet_ntop(substr($packed, 12));
            return $mapped === false ? 'blocked' : self::classify($mapped);
        }
        [$blocked, $private] = strlen($packed) === 4 ? [self::BLOCKED_V4, self::PRIVATE_V4] : [self::BLOCKED_V6, self::PRIVATE_V6];
        foreach ($blocked as $range) {
            if (self::inRange($packed, $range)) {
                return 'blocked';
            }
        }
        foreach ($private as $range) {
            if (self::inRange($packed, $range)) {
                return 'private';
            }
        }
        return 'public';
    }

    public static function allowed(string $ip, bool $allowPrivate): bool
    {
        $class = self::classify($ip);
        return $class === 'public' || ($class === 'private' && $allowPrivate);
    }

    private static function inRange(string $packed, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr);
        $base = inet_pton($network);
        if ($base === false || strlen($base) !== strlen($packed)) {
            return false;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($packed, 0, $bytes) !== substr($base, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xff << (8 - $rest)) & 0xff;
        return (ord($packed[$bytes]) & $mask) === (ord($base[$bytes]) & $mask);
    }
}
