<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\Order\PlannedEffort;
use App\Tests\TestCase;

/** Phase 5.4.2: kalkulierte Stunden und Kosten aus Auftragsgrundlage und angenommenen Nachträgen. */
final class PlannedEffortTest extends TestCase
{
    public function testSumsBasisAndAddendaAndFlagsMissingAnalysis(): void
    {
        $result = PlannedEffort::from([
            ['label' => 'Auftragsgrundlage', 'basis' => $this->basis('40.20', '2100.00')],
            ['label' => 'Nachtrag 1', 'basis' => $this->basis('12.00', '600.50')],
        ]);
        $this->assertSame('52.200', $result['hours']);
        $this->assertSame('2700.50', $result['costs']);
        $this->assertSame(true, $result['complete']);
        $this->assertSame([], $result['missing']);

        $partial = PlannedEffort::from([
            ['label' => 'Auftragsgrundlage', 'basis' => $this->basis('40.20', '2100.00')],
            ['label' => 'Nachtrag 2', 'basis' => ['nodes' => []]],
        ]);
        $this->assertSame('40.200', $partial['hours'], 'Bekannte Teilsumme bleibt sichtbar …');
        $this->assertSame(false, $partial['complete'], '… ist aber als unvollständig gekennzeichnet.');
        $this->assertSame(['Nachtrag 2'], $partial['missing']);

        $unknown = PlannedEffort::from([['label' => 'Auftragsgrundlage', 'basis' => ['nodes' => []]]]);
        $this->assertSame(null, $unknown['hours'], 'Unbekannte Planstunden sind nie 0.');
        $this->assertSame(null, $unknown['costs']);
    }

    public function testConsumption(): void
    {
        $this->assertSame('80.46', PlannedEffort::consumption('52.20', '42.00'));
        $this->assertSame('125.00', PlannedEffort::consumption('8.00', '10.00'), 'Überschreitung über 100 %.');
        $this->assertSame(null, PlannedEffort::consumption(null, '42.00'), 'Ohne Planwert kein Verbrauch (nicht 0 %).');
        $this->assertSame(null, PlannedEffort::consumption('0.00', '5.00'));
    }

    /** @return array<string,mixed> */
    private function basis(string $hours, string $costs): array
    {
        return ['calculation' => ['analysis' => ['laborHours' => $hours, 'totalCosts' => $costs, 'complete' => true]], 'nodes' => []];
    }
}
