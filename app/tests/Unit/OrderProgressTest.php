<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\Order\OrderProgress;
use App\Tests\TestCase;

/** Phase 5.4.1: zentrale Leistungsstandsberechnung (Sonderfälle). */
final class OrderProgressTest extends TestCase
{
    public function testOverrunsDoNotOffsetShortfalls(): void
    {
        $result = (new OrderProgress())->calculate([$this->source([
            $this->position('a', '10.000', '10.00'),
            $this->position('b', '10.000', '10.00'),
        ])], ['k:a' => '15', 'k:b' => '5']);
        $totals = $result['totals'];
        $this->assertSame('200.00', $totals['contractValue']);
        $this->assertSame('200.00', $totals['measuredValue'], 'Aufgemessener Wert entspricht zufällig dem Vertragswert …');
        $this->assertSame('150.00', $totals['withinValue']);
        $this->assertSame('75.00', $totals['valueProgress'], '… der Fortschritt bleibt trotzdem bei 75 %, weil Mehrmengen keine Mindermengen ausgleichen.');
        $this->assertSame('50.00', $totals['openValue']);
        $this->assertSame('50.00', $totals['overrunValue']);
        $this->assertSame('250.00', $totals['forecastValue']);
        $this->assertSame('overrun', $result['positions']['k:a']['status']);
        $this->assertSame('partial', $result['positions']['k:b']['status']);
        $this->assertSame('150.00', $result['positions']['k:a']['quantityProgress']);
    }

    public function testDiscountOptionalPositionsAndZeroQuantities(): void
    {
        $result = (new OrderProgress())->calculate([$this->source([
            ['kind' => 'title', 'number' => '1', 'name' => 'Titel', 'effectiveType' => 'normal', 'children' => [
                $this->position('a', '100.000', '2.50'),
                $this->position('bedarf', '10.000', '15.00', 'bedarf'),
                $this->position('null', '0.000', '5.00'),
            ]],
        ], ['subtotal' => '250.00', 'signed' => '-25.00', 'label' => 'Nachlass'])], ['k:a' => '50', 'k:bedarf' => '2', 'k:null' => '1']);
        $totals = $result['totals'];
        $this->assertSame('225.00', $totals['contractValue'], 'Nachlass anteilig auf Normalpositionen; Bedarf nicht im Vertragswert.');
        $this->assertSame('-25.00', $totals['adjustmentValue']);
        $this->assertSame('112.50', $totals['withinValue']);
        $this->assertSame('50.00', $totals['valueProgress']);
        $this->assertSame('4.50', $totals['overrunValue'], 'Menge ohne vereinbarte Menge ist vollständig Mehrmenge (nach anteiligem Nachlass).');
        $this->assertSame('30.00', $totals['optionalValue'], 'Bedarfsposition getrennt, ohne Nachlass, nicht als Mehrmenge.');
        $this->assertSame(null, $result['positions']['k:null']['quantityProgress'], 'Ohne vereinbarte Menge kein Mengenfortschritt.');
        $this->assertSame(1, $totals['counts']['optional']);
        $this->assertSame(2, $totals['counts']['positions']);
        $title = $result['sources'][0]['nodes'][0];
        $this->assertSame('250.00', $title['agreedValue'], 'Titelsumme der Normalpositionen ohne anteiligen Nachlass und ohne Bedarfspositionen.');
        $this->assertSame('50.00', $title['valueProgress'], 'Phase 5.4.2: wertgewichteter Titelfortschritt (innerhalb / vereinbart).');
    }

    public function testProgressNotDeterminableWithoutPositiveContract(): void
    {
        $empty = (new OrderProgress())->calculate([], []);
        $this->assertSame(false, $empty['totals']['determinable']);
        $this->assertSame(null, $empty['totals']['valueProgress']);
        $free = (new OrderProgress())->calculate([$this->source([$this->position('a', '5.000', '0.00')])], ['k:a' => '5']);
        $this->assertSame(false, $free['totals']['determinable'], 'Nullpreise: kein wertgewichteter Fortschritt.');
        $this->assertSame('complete', $free['positions']['k:a']['status'], 'Mengenstatus bleibt bestimmbar.');
        $zeroTitle = (new OrderProgress())->calculate([$this->source([
            ['kind' => 'title', 'number' => '1', 'name' => 'Ohne Preis', 'effectiveType' => 'normal', 'children' => [$this->position('a', '5.000', '0.00')]],
        ])], []);
        $this->assertSame(null, $zeroTitle['sources'][0]['nodes'][0]['valueProgress'], 'Titel ohne Wert: kein Fortschritt (nicht 0 %).');
    }

    /** @param list<array<string,mixed>> $nodes @param array<string,string> $adjustment @return array<string,mixed> */
    private function source(array $nodes, array $adjustment = ['subtotal' => '0.00', 'signed' => '0.00', 'label' => '']): array
    {
        return ['type' => 'order', 'id' => 'o', 'label' => 'Auftragsgrundlage', 'adjustment' => $adjustment, 'nodes' => $nodes, 'positions' => []];
    }

    /** @return array<string,mixed> */
    private function position(string $id, string $quantity, string $price, string $type = 'normal'): array
    {
        return ['kind' => 'position', 'key' => 'k:' . $id, 'sourceType' => 'order', 'sourceId' => 'o', 'nodeId' => $id, 'number' => $id,
            'shortText' => $id, 'unit' => 'Stk.', 'agreedQuantity' => $quantity, 'unitPrice' => $price, 'effectiveType' => $type];
    }
}
