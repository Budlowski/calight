<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Application\BillingService;
use App\Application\TimeApprovalService;
use App\Support\Clock;
use App\Tests\TestCase;
use DateTimeImmutable;

/** OPS-014: Europe/Berlin, Sommer-/Winterzeit, Monats- und Jahreswechsel. */
final class TimeZoneBoundaryTest extends TestCase
{
    public function testStoredUtcTimestampsYieldTheLocalCalendarDate(): void
    {
        $this->inBerlin(function (): void {
            // Silvester 00:30 Uhr MEZ = 23:30Z des Vorjahres: Belegdatum muss bereits im neuen Jahr liegen.
            $this->assertSame('2027-01-01', Clock::localDate('2026-12-31T23:30:00Z'));
            $this->assertSame('2026-12-31', Clock::localDate('2026-12-31T22:59:59Z'));
            // Sommerzeit (MESZ, UTC+2): 22:30Z ist schon der nächste Tag.
            $this->assertSame('2026-07-01', Clock::localDate('2026-06-30T22:30:00Z'));
            $this->assertSame('2026-06-30', Clock::localDate('2026-06-30T21:59:00Z'));
            // Tage der Zeitumstellung (29.03. und 25.10.2026).
            $this->assertSame('2026-03-29', Clock::localDate('2026-03-28T23:00:00Z'));
            $this->assertSame('2026-10-25', Clock::localDate('2026-10-24T22:00:00Z'));
            $this->assertSame('2026-10-26', Clock::localDate('2026-10-25T23:00:00Z'));
            // Bloße Datumsangaben bleiben unverändert.
            $this->assertSame('2026-12-31', Clock::localDate('2026-12-31'));
            $this->assertSame('2027-01-01', Clock::localDate('2027-01-01T00:30:00+01:00'));
        });
    }

    public function testIsoCalendarWeeksAcrossTheYearChange(): void
    {
        $this->inBerlin(function (): void {
            // 2026 hat 53 Kalenderwochen: KW 53 läuft vom 28.12.2026 bis 03.01.2027.
            foreach (['2026-12-28', '2026-12-31', '2027-01-01', '2027-01-03'] as $day) {
                $week = TimeApprovalService::periodFor('week', $day);
                $this->assertSame(['2026-W53', '2026-12-28', '2027-01-03', 'KW 53/2026'], [$week['key'], $week['from'], $week['to'], $week['label']], $day);
            }
            $week = TimeApprovalService::periodFor('week', '2027-01-04');
            $this->assertSame(['2027-W01', '2027-01-04', '2027-01-10', 'KW 1/2027'], [$week['key'], $week['from'], $week['to'], $week['label']]);
            // 29.12.2025 gehört zu KW 1/2026.
            $week = TimeApprovalService::periodFor('week', '2025-12-29');
            $this->assertSame(['2026-W01', '2025-12-29', '2026-01-04'], [$week['key'], $week['from'], $week['to']]);
            // Woche mit Zeitumstellung bleibt sieben Kalendertage lang.
            $week = TimeApprovalService::periodFor('week', '2026-10-25');
            $this->assertSame(['2026-10-19', '2026-10-25'], [$week['from'], $week['to']]);
        });
    }

    public function testMonthPeriodsAndReportRangesAtMonthAndYearBoundaries(): void
    {
        $this->inBerlin(function (): void {
            $month = TimeApprovalService::periodFor('month', '2028-02-29');
            $this->assertSame(['2028-02', '2028-02-01', '2028-02-29', 'Februar 2028'], [$month['key'], $month['from'], $month['to'], $month['label']]);
            $month = TimeApprovalService::periodFor('month', '2026-12-31');
            $this->assertSame(['2026-12-01', '2026-12-31'], [$month['from'], $month['to']]);

            $january = new DateTimeImmutable('2027-01-01 00:15');
            $this->assertSame(['2026-12-01', '2026-12-31'], BillingService::periodRange('last_month', $january));
            $this->assertSame(['2026-01-01', '2026-12-31'], BillingService::periodRange('last_year', $january));
            $this->assertSame(['2027-01-01', '2027-03-31'], BillingService::periodRange('quarter', $january));
            $this->assertSame(['2027-01-01', '2027-01-31'], BillingService::periodRange('month', $january));
            $this->assertSame(['2026-10-01', '2026-10-31'], BillingService::periodRange('month', new DateTimeImmutable('2026-10-25 02:30')));
            $this->assertSame(['2026-02-01', '2026-02-28'], BillingService::periodRange('last_month', new DateTimeImmutable('2026-03-31 23:59')));
        });
    }

    private function inBerlin(callable $test): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');
        try {
            $this->assertSame('Europe/Berlin', (new DateTimeImmutable('2026-01-01'))->getTimezone()->getName());
            $test();
        } finally {
            date_default_timezone_set($previous);
        }
    }
}
