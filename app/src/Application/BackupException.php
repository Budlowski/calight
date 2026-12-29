<?php

declare(strict_types=1);

namespace App\Application;

use RuntimeException;

/**
 * Fehler der Gesamtsicherung mit definiertem Exitcode der Konsolenbefehle backup:* (docs/backup.md).
 * Meldungen enthalten keine Zugangsdaten und keine Schlüssel.
 */
final class BackupException extends RuntimeException
{
    /** Sicherung unvollständig, beschädigt oder ungültig. */
    public const INVALID = 2;
    /** Technischer Fehler: Konfiguration, Rechte, Speicherplatz, Schreibfehler. */
    public const FAILED = 3;
    /** Es läuft bereits eine Sicherung bzw. Wiederherstellung. */
    public const BUSY = 4;
    /** Abgelehnt: Ziel nicht leer, Sicherung nicht kompatibel oder Schlüssel fehlt. */
    public const REFUSED = 5;

    public function __construct(string $message, int $code = self::FAILED, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
