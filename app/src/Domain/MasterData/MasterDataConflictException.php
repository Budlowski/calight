<?php

declare(strict_types=1);

namespace App\Domain\MasterData;

use DomainException;

/** Stammdatensatz wurde seit dem Öffnen von jemand anderem geändert (FUNC-004, optimistisches Sperren). */
final class MasterDataConflictException extends DomainException
{
}
