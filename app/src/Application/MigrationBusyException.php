<?php

declare(strict_types=1);

namespace App\Application;

use RuntimeException;

/** Ein anderer Migrationslauf hält die Sperre (Exitcode 4 von „migrate“). */
final class MigrationBusyException extends RuntimeException
{
}
