<?php

declare(strict_types=1);

namespace App\Application\CardDav;

/** Der Server hat das gespeicherte sync-token verworfen (RFC 6578 valid-sync-token): vollständiger Neuabgleich. */
final class CardDavSyncTokenException extends \RuntimeException
{
}
