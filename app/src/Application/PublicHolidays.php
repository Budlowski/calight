<?php

declare(strict_types=1);

namespace App\Application;

use DateTimeImmutable;

/**
 * Gesetzliche Feiertage in Deutschland, offline berechnet (keine externen Dienste).
 *
 * Bundesweit: Neujahr, Karfreitag, Ostermontag, Tag der Arbeit, Christi Himmelfahrt, Pfingstmontag,
 * Tag der Deutschen Einheit, 1. und 2. Weihnachtstag (2017 zusätzlich Reformationstag). Mit Bundesland zusätzlich die landesweit
 * geltenden Feiertage. Nur gemeindeweise geltende Feiertage (Fronleichnam in Teilen Sachsens und
 * Thüringens, Mariä Himmelfahrt in Bayern, Augsburger Friedensfest) sowie Ostersonntag und
 * Pfingstsonntag (Brandenburg; ohnehin Sonntage) werden nicht automatisch berücksichtigt und
 * bleiben als manuelle Abwesenheit „Feiertag“ erfassbar.
 */
final class PublicHolidays
{
    public const STATES = [
        'BW' => 'Baden-Württemberg', 'BY' => 'Bayern', 'BE' => 'Berlin', 'BB' => 'Brandenburg', 'HB' => 'Bremen',
        'HH' => 'Hamburg', 'HE' => 'Hessen', 'MV' => 'Mecklenburg-Vorpommern', 'NI' => 'Niedersachsen',
        'NW' => 'Nordrhein-Westfalen', 'RP' => 'Rheinland-Pfalz', 'SL' => 'Saarland', 'SN' => 'Sachsen',
        'ST' => 'Sachsen-Anhalt', 'SH' => 'Schleswig-Holstein', 'TH' => 'Thüringen',
    ];

    /** Normalisiert die Einstellung; unbekannte Werte bedeuten „nur bundesweit“. */
    public static function state(mixed $value): ?string
    {
        return is_string($value) && isset(self::STATES[$value]) ? $value : null;
    }

    public static function name(string $date, ?string $state = null): ?string
    {
        $year = (int) substr($date, 0, 4);
        $md = substr($date, 5);
        $fixed = ['01-01' => 'Neujahr', '05-01' => 'Tag der Arbeit', '10-03' => 'Tag der Deutschen Einheit', '12-25' => '1. Weihnachtstag', '12-26' => '2. Weihnachtstag'];
        if (isset($fixed[$md])) {
            return $fixed[$md];
        }
        if ($md === '10-31' && $year === 2017) {
            return 'Reformationstag'; // 500. Jahrestag, einmalig bundesweit.
        }
        $easter = self::easter($year);
        $offset = (int) round(((new DateTimeImmutable($date))->getTimestamp() - $easter->getTimestamp()) / 86400);
        $movable = [-2 => 'Karfreitag', 1 => 'Ostermontag', 39 => 'Christi Himmelfahrt', 50 => 'Pfingstmontag'];
        if (isset($movable[$offset])) {
            return $movable[$offset];
        }
        $state = self::state($state);
        if ($state === null) {
            return null;
        }
        $in = static fn (array $states): bool => in_array($state, $states, true);
        return match (true) {
            $md === '01-06' && $in(['BW', 'BY', 'ST']) => 'Heilige Drei Könige',
            $md === '03-08' && ($state === 'BE' && $year >= 2019 || $state === 'MV' && $year >= 2023) => 'Internationaler Frauentag',
            $offset === 60 && $in(['BW', 'BY', 'HE', 'NW', 'RP', 'SL']) => 'Fronleichnam',
            $md === '08-15' && $state === 'SL' => 'Mariä Himmelfahrt',
            $md === '09-20' && $state === 'TH' && $year >= 2019 => 'Weltkindertag',
            $md === '10-31' && ($in(['BB', 'MV', 'SN', 'ST', 'TH']) || $in(['HB', 'HH', 'NI', 'SH']) && $year >= 2018) => 'Reformationstag',
            $md === '11-01' && $in(['BW', 'BY', 'NW', 'RP', 'SL']) => 'Allerheiligen',
            $state === 'SN' && $date === self::repentanceDay($year) => 'Buß- und Bettag',
            default => null,
        };
    }

    private static function easter(int $year): DateTimeImmutable
    {
        // Ostersonntag (gregorianisch, anonymer Algorithmus).
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $h = (19 * $a + $b - intdiv($b, 4) - intdiv(8 * $b + 13, 25) + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;
        return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day));
    }

    /** Buß- und Bettag: Mittwoch vor dem 23. November. */
    private static function repentanceDay(int $year): string
    {
        return (new DateTimeImmutable(sprintf('%04d-11-23', $year)))->modify('last wednesday')->format('Y-m-d');
    }
}
