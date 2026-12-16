<?php

declare(strict_types=1);

namespace App\Domain\Contact;

use RuntimeException;

/** Fachlich ungültige Kontaktdaten oder vCards (HTTP 422). */
final class ContactValidationException extends RuntimeException
{
    /** @param list<string> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', $errors));
    }
}
