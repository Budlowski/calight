<?php

declare(strict_types=1);

namespace App\Domain\Contact;

use RuntimeException;

/** Kontakt nicht beschreibbar oder zwischenzeitlich geändert (HTTP 409). */
final class ContactConflictException extends RuntimeException
{
}
