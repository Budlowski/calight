<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\Billing\BillingCalculator;
use App\Domain\Billing\BillingChain;
use App\Domain\Billing\WorkReportBillingState;
use App\Tests\TestCase;

/** Phase 5.3: Korrekturketten, Vorzeichen, Nachlass, Verzicht und Freigaben in der zentralen Berechnung. */
final class BillingChainTest extends TestCase
{
    private const STATE = ['reviewRequired' => false, 'reviewed' => false, 'closureKind' => null];

    /** @return array<string,mixed> */
    private static function billing(string $id, string $kind, string $net, ?string $related = null, ?string $reason = null): array
    {
        return ['id' => $id, 'kind' => $kind, 'status' => 'booked', 'external_net_total' => $net, 'related_billing_id' => $related, 'reason_code' => $reason,
            'prepared_net_total' => null, 'final_mode' => null];
    }

    /** @return array<string,mixed> */
    private static function line(string $billing, string $kind, string $total, string $effect = 'billed'): array
    {
        return ['billing_id' => $billing, 'line_kind' => $kind, 'line_total' => $total, 'effect' => $effect];
    }

    /** Phase 5.3.1: Leistungszuordnung je Beleg – ohne, teilweise, vollständig; Abschläge, Korrekturen und Stornierte nicht betroffen. */
    public function testAssignmentStates(): void
    {
        $invoice = self::billing('r', 'invoice', '360.00');
        $this->assertSame(['none', '360.00'], array_values(array_intersect_key(BillingCalculator::assignment($invoice, '360.00', '0.00', false), array_flip(['key', 'unassignedNetTotal']))));
        $this->assertSame(['partial', '240.00'], array_values(array_intersect_key(BillingCalculator::assignment($invoice, '360.00', '120.00', false), array_flip(['key', 'unassignedNetTotal']))));
        $this->assertSame(['full', '0.00'], array_values(array_intersect_key(BillingCalculator::assignment($invoice, '360.00', '360.00', false), array_flip(['key', 'unassignedNetTotal']))));
        $this->assertSame('full', BillingCalculator::assignment($invoice, '360.00', '400.00', false)['key'], 'Mehr zugeordnet als berechnet (z. B. Nachlass).');
        $this->assertSame('not_applicable', BillingCalculator::assignment($invoice, '360.00', '0.00', true)['key'], 'Storniert.');
        $this->assertSame('not_applicable', BillingCalculator::assignment($invoice, '0.00', '0.00', false)['key'], 'Mit Leistungspositionen vorbereitet.');
        $this->assertSame('not_applicable', BillingCalculator::assignment(self::billing('p', 'progress', '500.00'), '500.00', '0.00', false)['key']);
        $this->assertSame('not_applicable', BillingCalculator::assignment(self::billing('k', 'credit', '60.00', 'r'), '0.00', '0.00', false)['key']);
        // Auftragssumme nutzt dieselbe Regel: vollständig nachträglich zugeordnet → nichts ohne Zuordnung.
        $summary = BillingCalculator::orderSummary(['original' => null, 'addenda' => []], [$invoice], [self::line('r', 'unassigned_amount', '360.00')], self::STATE, ['r' => '360.00']);
        $this->assertSame(['0.00', 0], [$summary['unassignedNetTotal'], $summary['counts']['unassigned']]);
    }

    /** Phase 5.5.4: bewusster Abschluss der Leistungszuordnung, Abweichung nach D14, Mehrerlös und „nicht erforderlich“. */
    public function testCompletedAssignment(): void
    {
        $open = self::billing('r', 'invoice', '2300.00');
        $completed = ['assignment_completed_at' => '2026-12-22T10:00:00Z'] + $open;
        $this->assertSame(['partial', false], array_values(array_intersect_key(BillingCalculator::assignment($open, '2300.00', '454.20', false), array_flip(['key', 'completed']))));
        $this->assertSame(['full', '1845.80', true], array_values(array_intersect_key(BillingCalculator::assignment($completed, '2300.00', '454.20', false), array_flip(['key', 'differenceNetTotal', 'completed']))));
        $this->assertSame('not_required', BillingCalculator::assignment($completed, '2300.00', '0.00', false)['key']);
        $this->assertSame(['full', '-14.94'], array_values(array_intersect_key(BillingCalculator::assignment($open, '2300.00', '2314.94', false), array_flip(['key', 'differenceNetTotal']))));
        $line = [self::line('r', 'unassigned_amount', '2300.00')];
        // Unbestätigte Überdeckung: nicht eingeordnet, keine Minderung.
        $summary = BillingCalculator::orderSummary(['original' => null, 'addenda' => []], [$open], $line, self::STATE, ['r' => '2314.94']);
        $this->assertSame(['0.00', '14.94'], [$summary['reductionNetTotal'], $summary['unclassifiedDifferenceNetTotal']]);
        // Als Nachlass bestätigt: 14,94 € endgültiger Nachlass.
        $summary = BillingCalculator::orderSummary(['original' => null, 'addenda' => []], [['difference_kind' => 'discount'] + $completed], $line, self::STATE, ['r' => '2314.94']);
        $this->assertSame('14.94', $summary['reductionNetTotal']);
        // Bestätigter Mehrbetrag: zusätzlicher Erlös; ohne Bestätigung bleibt er ohne Zuordnung offen.
        $summary = BillingCalculator::orderSummary(['original' => null, 'addenda' => []], [$completed], $line, self::STATE, ['r' => '454.20']);
        $this->assertSame(['1845.80', '0.00'], [$summary['additionalRevenueNetTotal'], $summary['unassignedNetTotal']]);
        $summary = BillingCalculator::orderSummary(['original' => null, 'addenda' => []], [$open], $line, self::STATE, ['r' => '454.20']);
        $this->assertSame(['0.00', '1845.80'], [$summary['additionalRevenueNetTotal'], $summary['unassignedNetTotal']]);
    }

    /** Phase 5.3.1: Unterschreitung des vorbereiteten Betrags wirkt nur nach ausdrücklicher Einordnung; nie doppelt. */
    public function testDifferenceKinds(): void
    {
        $run = static function (?string $kind): array {
            $billing = ['prepared_net_total' => '1000.00', 'difference_kind' => $kind] + self::billing('r', 'invoice', '900.00');
            return BillingCalculator::orderSummary(['original' => '1000.00', 'addenda' => []], [$billing], [self::line('r', 'manual', '1000.00')], self::STATE);
        };
        $pick = static fn (array $s): array => [$s['invoicedNetTotal'], $s['reductionNetTotal'], $s['settledDifferenceNetTotal'], $s['openDifferenceNetTotal'], $s['unclassifiedDifferenceNetTotal'], $s['remainingContractNetTotal']];
        $this->assertSame(['900.00', '100.00', '0.00', '0.00', '0.00', '0.00'], $pick($run('discount')));
        $this->assertSame(['900.00', '100.00', '0.00', '0.00', '0.00', '0.00'], $pick($run('goodwill')));
        $this->assertSame(['900.00', '0.00', '0.00', '100.00', '0.00', '100.00'], $pick($run('partial')));
        $this->assertSame(['900.00', '0.00', '100.00', '0.00', '0.00', '0.00'], $pick($run('other')));
        $legacy = $run(null);
        $this->assertSame(['900.00', '0.00', '0.00', '0.00', '100.00', '100.00'], $pick($legacy), 'Bestand: ungeklärt, nicht pauschal Nachlass.');
        $this->assertSame(1, $legacy['counts']['unclassified']);
    }

    public function testRemainingAndStateAcrossChain(): void
    {
        $chain = new BillingChain([
            self::billing('r', 'invoice', '360.00'),
            self::billing('k1', 'credit', '100.00', 'r', 'goodwill'),
            self::billing('k2', 'credit', '60.00', 'r', 'goodwill'),
            self::billing('s1', 'cancellation', '100.00', 'k1'),
        ]);
        $this->assertSame('300', (string) $chain->remaining('r')->strippedOfTrailingZeros());
        $this->assertSame('0', (string) $chain->effective('k1')->strippedOfTrailingZeros());
        $this->assertSame('corrected', $chain->state('r')['key']);
        $this->assertSame('cancelled', $chain->state('k1')['key']);
        $this->assertSame('r', $chain->root(self::billing('s1', 'cancellation', '100.00', 'k1'))['id'] ?? null);
    }

    /** Beispiele A und C/D über die Kennzahlen (Freigaben je Korrekturbeleg). */
    public function testSummaryWithReductionReleaseAndReplacement(): void
    {
        $contract = ['original' => null, 'addenda' => []];
        $invoice = self::billing('r', 'invoice', '360.00');
        $lines = [self::line('r', 'work_report_item', '360.00'), self::line('a', 'amount_correction', '60.00')];
        $a = BillingCalculator::orderSummary($contract, [$invoice, self::billing('a', 'credit', '60.00', 'r', 'discount')], $lines, self::STATE);
        $this->assertSame(['300.00', '360.00', '60.00'], [$a['invoicedNetTotal'], $a['billedPerformanceNetTotal'], $a['reductionNetTotal']]);

        $billings = [$invoice, self::billing('s', 'cancellation', '360.00', 'r', 'reissue'), self::billing('e', 'replacement', '390.00', 'r')];
        $releases = [['billing_id' => 's', 'source_billing_id' => 'r', 'direction' => 'release', 'quantity' => '6.000', 'amount' => '360.00']];
        $d = BillingCalculator::orderSummary($contract, $billings, [self::line('r', 'work_report_item', '360.00'), self::line('e', 'unassigned_amount', '390.00')],
            self::STATE, ['e' => '360.00'], $releases);
        $this->assertSame(['390.00', '360.00', '0.00', '360.00', 1], [$d['invoicedNetTotal'], $d['billedPerformanceNetTotal'], $d['reductionNetTotal'], $d['releasedNetTotal'], $d['counts']['cancelled']]);
    }

    public function testWaiverAndProgress(): void
    {
        $contract = ['original' => '25000.00', 'addenda' => []];
        $billings = [self::billing('p1', 'progress', '5000.00'), self::billing('p2', 'progress', '7500.00'), self::billing('s', 'cancellation', '5000.00', 'p1'),
            ['id' => 'w', 'kind' => 'write_off', 'status' => 'booked', 'external_net_total' => null, 'related_billing_id' => null, 'reason_code' => 'waiver', 'prepared_net_total' => null, 'final_mode' => null]];
        $summary = BillingCalculator::orderSummary($contract, $billings, [self::line('w', 'amount_correction', '500.00', 'not_charged')], self::STATE);
        $this->assertSame(['7500.00', '7500.00', '500.00', '17000.00'], [$summary['progressNetTotal'], $summary['invoicedNetTotal'], $summary['waivedNetTotal'], $summary['remainingContractNetTotal']]);
    }

    public function testWaivedQuantityIsNotAvailable(): void
    {
        $item = ['id' => 'i', 'description' => 'Monteur', 'unit' => 'h', 'unit_price' => '60.00', 'quantity' => '6.000', 'line_total' => '360.00', 'billing_mode' => null, 'billable_quantity' => null];
        $state = WorkReportBillingState::item($item, 'effort', ['waivedQuantity' => '6', 'waivedAmount' => '360']);
        $this->assertSame(['0.000', '6.000'], [$state['availableQuantity'], $state['waivedQuantity']]);
        $this->assertSame('waived', WorkReportBillingState::report('processed', [$state])['status']);
    }

    /**
     * Phase 5.6: Schlussrechnung im Modus „remaining“ – 10.000 € Leistung, 4.000 € Abschlag, 6.000 € Schlussrechnung:
     * abgerechnet 10.000 €, Leistung 10.000 €, kein offener Abschlag; die Verrechnung ist weder Nachlass noch Verzicht.
     * Storno der Schlussrechnung gibt den Abschlag wieder zur Verrechnung frei.
     */
    public function testFinalInvoiceDeductsProgressOnce(): void
    {
        $contract = ['original' => '10000.00', 'addenda' => []];
        $progress = self::billing('p', 'progress', '4000.00');
        $final = ['final_mode' => 'remaining'] + self::billing('f', 'final', '6000.00');
        $lines = [self::line('p', 'progress_amount', '4000.00'), self::line('f', 'position', '10000.00'), self::line('f', 'progress_deduction', '-4000.00')];
        $before = BillingCalculator::orderSummary($contract, [$progress], [$lines[0]], self::STATE);
        $this->assertSame(['4000.00', '4000.00', '0.00', '6000.00'], [$before['invoicedNetTotal'], $before['openProgressNetTotal'], $before['billedPerformanceNetTotal'], $before['remainingContractNetTotal']],
            'Abschlag: Erlös ohne Leistung; der Restwert sinkt, die abgerechnete Leistung nicht.');
        $summary = BillingCalculator::orderSummary($contract, [$progress, $final], $lines, self::STATE);
        $this->assertSame(['10000.00', '10000.00', '4000.00', '0.00', '0.00', '0.00', '0.00'], [$summary['invoicedNetTotal'], $summary['billedPerformanceNetTotal'], $summary['progressNetTotal'],
            $summary['openProgressNetTotal'], $summary['reductionNetTotal'], $summary['waivedNetTotal'], $summary['remainingContractNetTotal']]);
        $this->assertSame(0, $summary['counts']['unassigned'] + $summary['counts']['difference'], 'Verrechnung ist keine Differenz und keine fehlende Zuordnung.');
        // Storno der Schlussrechnung: Abschlag wieder offen, Erlös nur noch der Abschlag.
        $cancel = self::billing('s', 'cancellation', '6000.00', 'f');
        $cancelled = BillingCalculator::orderSummary($contract, [$progress, $final, $cancel], [...$lines, self::line('s', 'amount_correction', '6000.00')], self::STATE);
        $this->assertSame(['4000.00', '4000.00'], [$cancelled['invoicedNetTotal'], $cancelled['openProgressNetTotal']]);
        // Altbestand im Modus „total“: Rechnungsbetrag enthält den Abschlag, er zählt nur einmal.
        $total = ['final_mode' => 'total', 'external_net_total' => '10000.00'] + $final;
        $legacy = BillingCalculator::orderSummary($contract, [$progress, $total], $lines, self::STATE);
        $this->assertSame(['10000.00', '0.00'], [$legacy['invoicedNetTotal'], $legacy['openProgressNetTotal']]);
    }
}
