<?php

declare(strict_types=1);

namespace App\Domain\Contact;

/**
 * Schreibvorgang auf einem externen CardDAV-Server nicht (sicher) ausgeführt (HTTP 409 mit Grund).
 *
 * Gründe: changed (auf dem Server zwischenzeitlich geändert, 412), missing (dort nicht mehr
 * vorhanden), unknown (Ergebnis unklar, z. B. Zeitüberschreitung nach dem Senden), reload (Serverstand
 * vor dem nächsten Schreiben neu laden), unreachable (Server nicht erreichbar, nichts gesendet),
 * denied (vom Server abgelehnt), failed (sonstiger Fehler, nichts gespeichert), partial (Kontakt
 * angelegt, Calight-Angaben wie Rollen noch nicht).
 *
 * Meldungen sind für Benutzer bestimmt und enthalten nie Zugangsdaten, Server-URLs oder vCard-Inhalte.
 */
final class ContactRemoteException extends ContactConflictException
{
    public function __construct(public readonly string $reason, string $message, public readonly ?string $contactId = null)
    {
        parent::__construct($message);
    }
}
