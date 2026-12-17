<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use RuntimeException;

/** Schlüssel fehlt, passt nicht oder Chiffrat ist unlesbar (Meldung ohne geheime Werte). */
final class SecretKeyException extends RuntimeException
{
}
