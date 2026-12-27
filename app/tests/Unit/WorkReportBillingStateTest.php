<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\Billing\WorkReportBillingState;
use App\Tests\TestCase;

/** Phase 5.4: Berechnung abrechenbarer, reservierter, abgerechneter und verfügbarer Rapportleistungen. */
final class WorkReportBillingStateTest extends TestCase
{
    private const ITEM = ['id' => 'i', 'description' => 'Monteur', 'unit' => 'h', 'unit_price' => '60.00', 'quantity' => '6.000', 'line_total' => '360.00', 'billing_mode' => null, 'billable_quantity' => null];

    public function testBillableQuantityFollowsModeAndOverride(): void
    {
        $this->assertSame('6', (string) WorkReportBillingState::billableQuantity(self::ITEM, 'effort')->strippedOfTrailingZeros());
        $this->assertSame('4', (string) WorkReportBillingState::billableQuantity(['billable_quantity' => '4.000'] + self::ITEM, 'flat')->strippedOfTrailingZeros());
        $this->assertSame('0', (string) WorkReportBillingState::billableQuantity(self::ITEM, 'goodwill'));
        $this->assertSame('0', (string) WorkReportBillingState::billableQuantity(['billing_mode' => 'warranty'] + self::ITEM, 'effort'));
        $this->assertSame('6', (string) WorkReportBillingState::billableQuantity(['billing_mode' => 'effort'] + self::ITEM, 'included')->strippedOfTrailingZeros(), 'Abweichung je Position.');
    }

    public function testStatusesAndAmounts(): void
    {
        $item = static fn (array $usage, array $overrides = [], string $mode = 'effort'): array => WorkReportBillingState::item($overrides + self::ITEM, $mode, $usage);
        $status = static fn (array $items, string $reportStatus = 'processed'): string => WorkReportBillingState::report($reportStatus, $items)['status'];
        $this->assertSame('not_evaluated', $status([$item([])], 'submitted'));
        $this->assertSame('billable', $status([$item([])]));
        $this->assertSame('partial', $status([$item(['billedQuantity' => '2', 'billedAmount' => '120'])]));
        $this->assertSame('partial', $status([$item(['reservedQuantity' => '2', 'reservedAmount' => '120'])]));
        $this->assertSame('prepared', $status([$item(['reservedQuantity' => '2', 'reservedAmount' => '120', 'billedQuantity' => '4', 'billedAmount' => '240'])]));
        $this->assertSame('billed', $status([$item(['billedQuantity' => '6', 'billedAmount' => '360'])]));
        $this->assertSame('included', $status([$item([], [], 'included')]));
        $this->assertSame('not_billable', $status([$item([], [], 'goodwill'), $item([], [], 'included')]));

        $partial = $item(['billedQuantity' => '2.5', 'billedAmount' => '150'], ['billable_quantity' => '4.000']);
        $this->assertSame(['4.000', '240.00', '1.500', '90.00', '360.00'], [$partial['billableQuantity'], $partial['billableAmount'], $partial['availableQuantity'], $partial['availableAmount'], $partial['evaluatedAmount']]);
        $over = $item(['billedQuantity' => '7', 'billedAmount' => '420']);
        $this->assertSame(['0.000', '0.00'], [$over['availableQuantity'], $over['availableAmount']], 'Nie negativ verfügbar.');
        $summary = WorkReportBillingState::report('processed', [$partial, $item([])]);
        $this->assertSame(['720.00', '600.00', '150.00', '450.00', false], [$summary['evaluatedAmount'], $summary['billableAmount'], $summary['billedAmount'], $summary['availableAmount'], $summary['fullyAvailable']]);
        $this->assertSame('3.60', (string) WorkReportBillingState::amount(\Brick\Math\BigDecimal::of('0.06'), '59.99'), 'Kaufmännisch auf Cent gerundet.');
    }
}
