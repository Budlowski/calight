<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\Billing\BillingStage;
use App\Domain\Billing\PositionBillingState;
use App\Tests\TestCase;
use Brick\Math\BigDecimal;

/**
 * Phase 5.5.6: Tabellenfälle der Positionsabrechnung (reine Berechnung, ohne Datenbank). Eine Position
 * 100 m × 9,65 € mit zwei Aufmaßen A und B zu je 50 m; Verbrauch über Positionszeilen und Aufmaßanteile.
 */
final class PositionBillingStateTest extends TestCase
{
    private const KEY = 'k';
    private const POT = 'k#contract';

    public function testAvailabilityPerBucket(): void
    {
        $cases = [
            // Bezeichnung => [Zeilen, Anteile, erwartet: [Topf verfügbar, A verfügbar, B verfügbar]]
            'unverbraucht' => [[], [], ['100', '50', '50']],
            'Entwurf reserviert nichts' => [[self::line('l1', 'draft', '30')], [self::share('l1', 'A', '30')], ['100', '50', '50']],
            'vorbereitet reserviert' => [[self::line('l1', 'prepared', '30')], [self::share('l1', 'A', '30')], ['70', '20', '50']],
            'abgerechnet' => [[self::line('l1', 'booked', '50')], [self::share('l1', 'A', '50')], ['50', '0', '50']],
            'nicht berechnet verbraucht' => [[self::line('w1', 'booked', '50', 'not_charged')], [self::share('w1', 'B', '50')], ['50', '50', '0']],
            'gemischt erledigt' => [[self::line('l1', 'booked', '50'), self::line('w1', 'booked', '50', 'not_charged')],
                [self::share('l1', 'A', '50'), self::share('w1', 'B', '50')], ['0', '0', '0']],
            'aufgehobene Ausbuchung wieder verfügbar' => [[self::line('w1', 'booked', '50', 'not_charged'), self::line('r1', 'booked', '50', 'not_charged', 'release')],
                [self::share('w1', 'B', '50'), self::release('r1', 'B', '50')], ['100', '50', '50']],
            'nach Vertrag ohne Anteil belastet älteste Beiträge' => [[self::line('l1', 'booked', '60')], [], ['40', '0', '40']],
        ];
        foreach ($cases as $label => [$lines, $shares, [$pot, $a, $b]]) {
            $state = self::state($lines, $shares);
            $this->assertSame([$pot, $a, $b], [
                self::q($state->potAvailable(self::POT)), self::q($state->segmentAvailable('A|k|' . self::POT)), self::q($state->segmentAvailable('B|k|' . self::POT)),
            ], $label);
        }
    }

    public function testWaivedSegmentBucketIsSeparateFromBilled(): void
    {
        $state = self::state([self::line('l1', 'booked', '20'), self::line('w1', 'booked', '30', 'not_charged')], [self::share('l1', 'B', '20'), self::share('w1', 'B', '30')]);
        $segment = $state->segments()['B|k|' . self::POT];
        $this->assertSame(['20', '30', '0'], [self::q($segment['billed']), self::q($segment['waived']), self::q($segment['reserved'])]);
        $pot = $state->pot(self::POT);
        $this->assertSame(['20', '30'], [self::q($pot['billed']), self::q($pot['waived'])], 'Nicht berechnet ist kein Umsatz.');
    }

    public function testOverrunWithoutDecisionIsNotBillable(): void
    {
        $state = new PositionBillingState([self::KEY => self::position()], [self::KEY => ['effectiveQuantity' => '120']],
            [['key' => self::KEY, 'root_id' => 'A', 'quantity' => '60'], ['key' => self::KEY, 'root_id' => 'B', 'quantity' => '60']], [], [], []);
        $this->assertSame('100', self::q($state->potAvailable(self::POT)));
        $this->assertSame('20', self::q($state->segments()['B|k|x:unclarified']['quantity']));
        $this->assertSame('0', self::q($state->segmentAvailable('B|k|x:unclarified')));
    }

    public function testCumulativeDiscountIgnoresWaivedQuantities(): void
    {
        $adjustments = ['offer:o1' => ['subtotal' => '1000.00', 'signed' => '-100.00', 'label' => 'Nachlass 10 %']];
        $billed = new PositionBillingState([self::KEY => self::position()], [self::KEY => ['effectiveQuantity' => '100']], self::contributions(),
            [self::line('l1', 'booked', '50', 'billed', 'consume', '482.50')], [self::share('l1', 'A', '50')], $adjustments);
        $both = new PositionBillingState([self::KEY => self::position()], [self::KEY => ['effectiveQuantity' => '100']], self::contributions(),
            [self::line('l1', 'booked', '50', 'billed', 'consume', '482.50'), self::line('w1', 'booked', '25', 'not_charged', 'consume', '241.25')],
            [self::share('l1', 'A', '50'), self::share('w1', 'B', '25')], $adjustments);
        // Rest 50 m = 482,50 € → kumulativ −96,50 € abzüglich 0 € gewährt; die nicht berechneten 25 m ändern die Basis nicht.
        $this->assertSame('-96.50', (string) $billed->discount('offer:o1', BigDecimal::of('482.50')));
        $this->assertSame('-96.50', (string) $both->discount('offer:o1', BigDecimal::of('482.50')));
        // Kumulative Rundung (D10): 33,333 m nach 50 m.
        $this->assertSame('321.66', (string) $billed->amount(self::POT, BigDecimal::of('33.333')));
    }

    public function testStageLabels(): void
    {
        $cases = [
            ['100.00', '0', '0', '100.00', '0', 'billable'],
            ['100.00', '100.00', '0', '0', '0', 'billed'],
            ['100.00', '0', '0', '0', '100.00', 'waived'],
            ['100.00', '60.00', '0', '0', '40.00', 'settled'],
            ['100.00', '30.00', '0', '30.00', '40.00', 'partly-billed'],
            ['100.00', '0', '60.00', '0', '40.00', 'prepared'],
            ['100.00', '0', '0', '60.00', '40.00', 'billable'],
        ];
        foreach ($cases as [$total, $billed, $reserved, $available, $waived, $key]) {
            $this->assertSame($key, BillingStage::of(true, $total, $billed, $reserved, $available, $waived)['key'], $key . ' ' . $billed . '/' . $waived);
        }
        $this->assertSame('abgerechnet 60,00 € · nicht berechnet 40,00 €', str_replace("\u{00A0}", ' ', BillingStage::of(true, '100.00', '60.00', '0', '0', '40.00')['detail']));
    }

    /** @param list<array<string,mixed>> $lines @param list<array<string,mixed>> $shares */
    private static function state(array $lines, array $shares): PositionBillingState
    {
        return new PositionBillingState([self::KEY => self::position()], [self::KEY => ['effectiveQuantity' => '100']], self::contributions(), $lines, $shares, []);
    }

    /** @return array<string,mixed> */
    private static function position(): array
    {
        return ['number' => '1.02', 'shortText' => 'Installationsschlitze', 'unit' => 'm', 'unitPrice' => '9.65', 'agreedQuantity' => '100.000',
            'effectiveType' => 'normal', 'sourceType' => 'offer', 'sourceId' => 'o1'];
    }

    /** @return list<array<string,mixed>> */
    private static function contributions(): array
    {
        return [['key' => self::KEY, 'root_id' => 'A', 'quantity' => '50'], ['key' => self::KEY, 'root_id' => 'B', 'quantity' => '50']];
    }

    /** @return array<string,mixed> */
    private static function line(string $id, string $status, string $quantity, string $effect = 'billed', string $direction = 'consume', ?string $amount = null): array
    {
        return ['id' => $id, 'billing_id' => 'b-' . $id, 'status' => $status, 'kind' => $effect === 'not_charged' ? 'write_off' : 'invoice', 'line_kind' => 'position',
            'key' => self::KEY, 'source_key' => null, 'decision_id' => null, 'basis' => 'measured', 'quantity' => $quantity,
            'amount' => $amount ?? (string) BigDecimal::of($quantity)->multipliedBy('9.65')->toScale(2), 'effect' => $effect, 'direction' => $direction, 'discount_amount' => '0.00'];
    }

    /** @return array<string,mixed> */
    private static function share(string $line, string $root, string $quantity): array
    {
        return ['line_id' => $line, 'release_id' => null, 'direction' => null, 'root_id' => $root, 'key' => self::KEY, 'quantity' => $quantity];
    }

    /** @return array<string,mixed> */
    private static function release(string $release, string $root, string $quantity): array
    {
        return ['line_id' => null, 'release_id' => $release, 'direction' => 'release', 'root_id' => $root, 'key' => self::KEY, 'quantity' => $quantity];
    }

    private static function q(BigDecimal $value): string
    {
        return (string) $value->strippedOfTrailingZeros();
    }
}
