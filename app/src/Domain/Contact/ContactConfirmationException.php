<?php

declare(strict_types=1);

namespace App\Domain\Contact;

use RuntimeException;

/**
 * Vorgang ist zulässig, verlangt aber eine ausdrückliche Bestätigung (HTTP 409 mit requiresConfirmation),
 * z. B. die Wiederverwendung einer früher vergebenen Kunden- oder Lieferantennummer (RC-008).
 */
final class ContactConfirmationException extends RuntimeException
{
}
