<?php

declare(strict_types=1);

namespace App\Infrastructure\WebDav;

use RuntimeException;

/**
 * Fehler einer WebDAV-Anfrage mit fachlich verständlicher Meldung (nie mit Zugangsdaten).
 * Arten: invalid_url, blocked_address, port, dns, tls, timeout, connect, too_large, redirect,
 * interrupted (Abbruch während der Übertragung), auth, forbidden, not_found, not_dav, http, xml.
 */
final class WebDavException extends RuntimeException
{
    public function __construct(public readonly string $kind, string $message, public readonly int $status = 0)
    {
        parent::__construct($message);
    }

    /** Verbindungsgesundheit (carddav_connections.health) für diese Fehlerart. */
    public function health(): string
    {
        return in_array($this->kind, ['dns', 'timeout', 'connect', 'interrupted'], true) ? 'unreachable' : 'error';
    }
}
