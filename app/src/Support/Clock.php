<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;

final class Clock
{
    public static function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * Kalenderdatum (Y-m-d) eines gespeicherten Zeitstempels in der Zeitzone der Installation (APP_TIMEZONE,
     * Standard Europe/Berlin). Gespeicherte Zeitstempel sind UTC; ein bloßes substr(…, 0, 10) lieferte zwischen
     * Mitternacht Ortszeit und 01:00/02:00 Uhr noch den Vortag (an Silvester sogar das Vorjahr).
     */
    public static function localDate(string $timestamp): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $timestamp) === 1) return $timestamp;
        return (new DateTimeImmutable($timestamp))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d');
    }
}
