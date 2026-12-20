<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use RuntimeException;

/**
 * Konkurrierende Änderung einer Abrechnung (Versionsprüfung). Es wurde nichts gespeichert; die API
 * antwortet mit 409, damit die Oberfläche ungespeicherte Eingaben erhält und zum Neuladen auffordert.
 */
final class BillingConflictException extends RuntimeException
{
    public const MESSAGE = 'Die Abrechnung wurde zwischenzeitlich von anderer Stelle geändert. Ihre Eingaben wurden nicht gespeichert. Bitte die Seite neu laden und die Änderungen erneut vornehmen.';

    public function __construct(string $message = self::MESSAGE)
    {
        parent::__construct($message);
    }
}
