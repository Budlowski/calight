<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use RuntimeException;

/**
 * Hinweis, der ausdrücklich bestätigt werden muss (z. B. Abschläge über dem Auftragswert, möglicher
 * Doppelbeleg). Es wurde nichts gespeichert; die API antwortet mit 409 und requiresConfirmation.
 */
final class BillingConfirmationException extends RuntimeException
{
    /** @param list<array{key:string,message:string}> $warnings */
    public function __construct(public readonly array $warnings)
    {
        parent::__construct(implode(' ', array_column($warnings, 'message')));
    }
}
