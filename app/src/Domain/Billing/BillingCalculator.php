<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Calculation\Decimal;
use Brick\Math\BigDecimal;

/**
 * Einzige Berechnungsstelle der Abrechnung (docs/BILLING_CONCEPT.md, Abschnitt 8). Auftrag,
 * Abrechnungsliste, Übersicht und später Nachkalkulation konsumieren ausschließlich dieses
 * Ergebnis; keine zweite Summenlogik in Diensten oder Oberflächen.
 *
 * Geld exakt mit BigDecimal, Ergebnis auf Cent (HalfUp). Externe Beträge werden positiv erfasst;
 * die Wirkung ergibt sich aus dem wirtschaftlichen Vorzeichen σ (8.4).
 *
 * Unbekannte Werte werden nie als 0 € geliefert (8.3): Ist der Abrechnungsstand eines Auftrags
 * ungeprüft (E11), gelten erfasste Beträge nur als „bekannte Teilsumme“ und davon abhängige
 * Restwerte als „nicht bestimmbar“ (null mit Kennzeichen). Der offene Leistungswert ist bis zur
 * Rapport- und Aufmaßintegration (Phasen 5.4/5.5) nicht ermittelbar und wird nicht berechnet.
 */
final class BillingCalculator
{
    /** Basisbelege mit positiver Wirkung (eigene Rechnungen, Auftraggebergutschrift). */
    public const BASE_KINDS = ['invoice', 'partial', 'progress', 'final', 'replacement', 'client_credit'];
    /** Korrekturbelege: Wirkung = −σ(Ursprung). */
    public const CORRECTION_KINDS = ['credit', 'cancellation'];
    /** Leistungszeilen (abgerechnete Leistung, 8.2). */
    public const PERFORMANCE_LINES = ['position', 'work_report_item', 'manual', 'flat'];
    /**
     * Gründe einer kaufmännischen Erlösminderung (Phase 5.3): Der nicht freigegebene Teil einer solchen
     * Korrektur ist ein gewährter Nachlass. Er mindert den Erlös, nicht die abgerechnete Leistung, und
     * gilt nie als offen oder erneut abrechenbar.
     */
    public const REDUCTION_REASONS = ['goodwill', 'discount', 'defect_deduction', 'price_error'];
    /** Gründe, bei denen ein nicht freigegebener Korrekturbetrag kein Nachlass ist (Leistung über anderen Beleg abgerechnet). */
    public const REBILL_REASONS = ['duplicate', 'wrong_recipient', 'reissue'];
    /**
     * Einordnung einer Unterschreitung des vorbereiteten Rechnungsbetrags (Phase 5.3.1). Nur Preisnachlass
     * und Kulanz sind Nachlass; Rundung und Sonstiges gelten als erledigte Differenz; bei einer
     * Teilabrechnung bleibt der Unterschied offen. Nicht eingeordnete Bestandsdifferenzen bleiben offen
     * und werden als ungeklärt gekennzeichnet – nie pauschal als Nachlass gedeutet.
     */
    public const DIFFERENCE_KINDS = [
        'rounding' => 'Rundungsdifferenz', 'discount' => 'Preisnachlass', 'goodwill' => 'Kulanz',
        'partial' => 'Teilabrechnung – Restbetrag bleibt offen', 'other' => 'Sonstiges',
    ];
    private const DIFFERENCE_REDUCTION = ['discount', 'goodwill'];
    private const DIFFERENCE_SETTLED = ['rounding', 'other'];

    /**
     * Wirtschaftliches Vorzeichen eines Belegs (rekursiv über die Korrekturkette).
     *
     * @param array<string,mixed> $billing
     * @param array<string,array<string,mixed>> $byId alle bekannten Belege nach ID
     */
    public static function sign(array $billing, array $byId, int $depth = 0): int
    {
        $kind = (string) $billing['kind'];
        if (in_array($kind, self::BASE_KINDS, true)) {
            return 1;
        }
        if ($kind === 'write_off' || $depth > 20) {
            return 0;
        }
        $origin = $byId[(string) ($billing['related_billing_id'] ?? '')] ?? null;
        return $origin === null ? 0 : -self::sign($origin, $byId, $depth + 1);
    }

    /**
     * Erlöswirkung eines gebuchten Belegs (null, wenn der Betrag unbekannt ist).
     *
     * @param array<string,mixed> $billing
     * @param array<string,array<string,mixed>> $byId
     * @param list<array<string,mixed>> $lines Zeilen dieses Belegs
     */
    public static function effect(array $billing, array $byId, array $lines): ?BigDecimal
    {
        if (($billing['status'] ?? null) !== 'booked' || $billing['kind'] === 'write_off') {
            return BigDecimal::zero();
        }
        if ($billing['external_net_total'] === null || $billing['external_net_total'] === '') {
            return null;
        }
        $amount = BigDecimal::of((string) $billing['external_net_total']);
        // Schlussrechnung als Gesamtrechnung: verrechnete Abschläge zählen nur einmal (8.4a).
        if ($billing['kind'] === 'final' && ($billing['final_mode'] ?? null) === 'total') {
            foreach ($lines as $line) {
                if ($line['line_kind'] === 'progress_deduction') {
                    $amount = $amount->minus(BigDecimal::of((string) $line['line_total'])->abs());
                }
            }
        }
        return $amount->multipliedBy(self::sign($billing, $byId));
    }

    /**
     * Kennzahlen eines Auftrags (8.2, Umfang Phase 5.2).
     *
     * @param array{original:?string,addenda:list<string>} $contract ursprüngliche Summe und angenommene Nachträge
     * @param list<array<string,mixed>> $billings Belege des Auftrags (billings-Zeilen)
     * @param list<array<string,mixed>> $lines Zeilen dieser Belege
     * @param array{reviewRequired:bool,reviewed:bool,closureKind:?string} $state
     * @param array<string,string> $allocated nachträglich zugeordnete Leistungen je Beleg (Phase 5.4, netto)
     * @param list<array<string,mixed>> $releases Leistungsfreigaben des Auftrags (Phase 5.3)
     * @return array<string,mixed>
     */
    public static function orderSummary(array $contract, array $billings, array $lines, array $state, array $allocated = [], array $releases = [], string $billedOverrun = '0.00'): array
    {
        $chain = new BillingChain($billings);
        $byId = $chain->byId();
        // Freigegebener Leistungswert je Korrekturbeleg (Freigaben − Wiederbelastungen). Freigaben aus
        // Ausbuchungen betreffen nie berechnete Leistung und mindern nur den Verzicht.
        $releasedBy = [];
        foreach ($releases as $release) {
            $source = $byId[(string) $release['source_billing_id']] ?? null;
            if ($source === null || $source['kind'] === 'write_off') {
                continue;
            }
            // Positionsfreigaben (Phase 5.5.3) geben den anteiligen Nachlass der Quelle mit zurück.
            $amount = BigDecimal::of((string) $release['amount'])->plus((string) ($release['discount_amount'] ?? '0'));
            $key = (string) $release['billing_id'];
            $releasedBy[$key] = ($releasedBy[$key] ?? BigDecimal::zero())->plus($release['direction'] === 'release' ? $amount : $amount->negated());
        }
        $linesByBilling = [];
        foreach ($lines as $line) {
            $linesByBilling[(string) $line['billing_id']][] = $line;
        }

        $addenda = BigDecimal::zero();
        foreach ($contract['addenda'] as $value) {
            $addenda = $addenda->plus($value);
        }
        $original = $contract['original'] !== null && $contract['original'] !== '' ? BigDecimal::of($contract['original']) : null;
        $current = $original !== null ? $original->plus($addenda) : ($contract['addenda'] !== [] ? $addenda : null);

        $zero = BigDecimal::zero();
        $prepared = $zero;
        $invoiced = $zero;
        $progress = $zero;
        $deducted = $zero;
        $unassigned = $zero;
        $performance = $zero;
        $deviation = $zero;
        $allocatedTotal = $zero;
        $corrections = $zero;
        $reduction = $zero;
        $waived = $zero;
        $overrunWaived = $zero;
        $released = $zero;
        $settled = $zero;
        $openDifference = $zero;
        $unclassified = $zero;
        $additional = $zero;
        $counts = ['draft' => 0, 'prepared' => 0, 'booked' => 0, 'discarded' => 0, 'progress' => 0, 'unassigned' => 0, 'difference' => 0, 'unknown' => 0,
            'unclassified' => 0, 'corrections' => 0, 'cancelled' => 0, 'corrected' => 0, 'writeOffs' => 0, 'invoices' => 0];
        foreach ($billings as $billing) {
            $status = (string) $billing['status'];
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            $own = $linesByBilling[(string) $billing['id']] ?? [];
            if ($status === 'prepared') {
                $prepared = $prepared->plus((string) $billing['prepared_net_total']);
                continue;
            }
            if ($status !== 'booked') {
                continue;
            }
            $kind = (string) $billing['kind'];
            if ($kind === 'write_off') {
                // Ausbuchung: kein Erlös; bewusst nicht berechnete Leistungen und Beträge (Verzicht).
                foreach ($own as $line) {
                    if (($line['effect'] ?? 'billed') === 'not_charged') {
                        $waived = $waived->plus((string) $line['line_total']);
                        // Nicht berechnete Mehrmengen (Phase 5.5.1) lagen außerhalb des Vertragswerts und mindern ihn nicht.
                        if (($line['quantity_decision_id'] ?? null) !== null) {
                            $overrunWaived = $overrunWaived->plus((string) $line['line_total']);
                        }
                    }
                }
                if ($billing['related_billing_id'] === null) {
                    $counts['writeOffs']++;
                }
                continue;
            }
            if (in_array($kind, self::BASE_KINDS, true)) {
                // Erfasste Rechnungen und Gutschriften des Auftraggebers (ohne Korrekturbelege und Ausbuchungen).
                $counts['invoices']++;
            }
            $effect = self::effect($billing, $byId, $own);
            if ($effect === null) {
                $counts['unknown']++;
                continue;
            }
            $invoiced = $invoiced->plus($effect);
            // Abschläge: wirksamer Abschlagsbetrag einschließlich Korrekturen und Stornos (8.4a, Phase 5.3).
            $root = $chain->root($billing);
            if ($root !== null && $root['kind'] === 'progress') {
                $progress = $progress->plus($effect);
            }
            if ($kind === 'progress') {
                $counts['progress']++;
            }
            $cancelled = false;
            if (in_array($kind, self::CORRECTION_KINDS, true)) {
                $counts['corrections']++;
                $corrections = $corrections->plus($effect);
                $value = $releasedBy[(string) $billing['id']] ?? $zero;
                $released = $released->plus($value);
                // Freigegebene Leistung gilt nicht mehr als abgerechnet (ausdrückliche Freigabe, nie automatisch).
                $performance = $performance->minus($value);
                if ($root === null || $root['kind'] !== 'progress') {
                    $reduction = $reduction->plus(self::reduction($billing, $chain, $releasedBy));
                }
            } else {
                $correctionState = $chain->state((string) $billing['id']);
                if ($correctionState['key'] === 'cancelled') {
                    $counts['cancelled']++;
                    $cancelled = true;
                } elseif (in_array($correctionState['key'], ['corrected', 'fully_corrected'], true)) {
                    $counts['corrected']++;
                }
            }
            if (self::differs($billing)) {
                $counts['difference']++;
                // Abweichung erfasst − vorbereitet (z. B. Nachlass, Rundung, Teilabrechnung, Nachberechnung).
                $difference = BigDecimal::of((string) $billing['external_net_total'])->minus((string) $billing['prepared_net_total']);
                $deviation = $deviation->plus($difference);
                // Unterschreitung (Phase 5.3.1): Wirkung nach der ausdrücklichen Einordnung, nie pauschal.
                if ($difference->isNegative() && $kind !== 'progress') {
                    $gap = $difference->negated();
                    $differenceKind = (string) ($billing['difference_kind'] ?? '');
                    if (in_array($differenceKind, self::DIFFERENCE_REDUCTION, true)) {
                        $reduction = $reduction->plus($gap);
                    } elseif (in_array($differenceKind, self::DIFFERENCE_SETTLED, true)) {
                        $settled = $settled->plus($gap);
                    } elseif ($differenceKind === 'partial') {
                        $openDifference = $openDifference->plus($gap);
                    } else {
                        $unclassified = $unclassified->plus($gap);
                        $counts['unclassified']++;
                    }
                }
            }
            foreach ($own as $line) {
                if (($line['effect'] ?? 'billed') !== 'billed') {
                    continue;
                }
                if (in_array($line['line_kind'], self::PERFORMANCE_LINES, true)
                    || ($line['line_kind'] === 'amount_correction' && ($line['target_source_type'] ?? null) !== null)) {
                    $performance = $performance->plus((string) $line['line_total']);
                } elseif ($line['line_kind'] === 'progress_deduction' && !$cancelled) {
                    // Phase 5.6: Abzüge einer stornierten Schlussrechnung geben den Abschlag wieder zur Verrechnung frei.
                    $deducted = $deducted->plus(BigDecimal::of((string) $line['line_total'])->abs());
                }
            }
            // Nachträgliche Leistungszuordnung (Phase 5.4): mindert nur den Anteil ohne Leistungszuordnung,
            // nie den Rechnungsbetrag; sie erhöht die abgerechnete Leistung, nicht den Erlös.
            $assigned = isset($allocated[(string) $billing['id']]) ? BigDecimal::of($allocated[(string) $billing['id']]) : $zero;
            $allocatedTotal = $allocatedTotal->plus($assigned);
            $performance = $performance->plus($assigned);
            $assignment = self::assignment($billing, self::unassignedLineTotal($own), Decimal::money($assigned), $cancelled);
            if (in_array($assignment['key'], ['none', 'partial'], true)) {
                $unassigned = $unassigned->plus($assignment['unassignedNetTotal']);
                $counts['unassigned']++;
            }
            // Phase 5.5.4: Abweichung einer vollständigen Leistungszuordnung vom Rechnungsbetrag – gleiche Einordnung
            // wie die Abweichung vom vorbereiteten Betrag (D14); ein bestätigter Mehrerlös erhöht die Prognose.
            if ($assignment['key'] === 'full' && $kind !== 'progress') {
                $difference = BigDecimal::of($assignment['differenceNetTotal']);
                if ($difference->isNegative()) {
                    $counts['difference']++;
                    $deviation = $deviation->plus($difference);
                    $gap = $difference->negated();
                    $differenceKind = (string) ($billing['difference_kind'] ?? '');
                    if (in_array($differenceKind, self::DIFFERENCE_REDUCTION, true)) {
                        $reduction = $reduction->plus($gap);
                    } elseif (in_array($differenceKind, self::DIFFERENCE_SETTLED, true)) {
                        $settled = $settled->plus($gap);
                    } elseif ($differenceKind === 'partial') {
                        $openDifference = $openDifference->plus($gap);
                    } else {
                        $unclassified = $unclassified->plus($gap);
                        $counts['unclassified']++;
                    }
                } elseif ($difference->isPositive() && $assignment['completed']) {
                    $additional = $additional->plus($difference);
                }
            }
        }

        // Datenstand: vollständig, wenn der Auftrag nach Einführung angelegt oder ausdrücklich geprüft wurde.
        $complete = !$state['reviewRequired'] || $state['reviewed'];
        $known = $complete && $counts['unknown'] === 0;
        // Verbleibender Vertragswert: weder berechnet noch als Nachlass gewährt noch bewusst ausgebucht.
        $remaining = $current !== null && $known ? $current->minus($invoiced)->minus($reduction)->minus($settled)->minus($waived->minus($overrunWaived))->plus($billedOverrun) : null;
        $openProgress = $progress->minus($deducted);

        return [
            'originalNetTotal' => $original !== null ? Decimal::money($original) : null,
            'acceptedAddendaNetTotal' => Decimal::money($addenda),
            'currentContractNetTotal' => $current !== null ? Decimal::money($current) : null,
            'preparedNetTotal' => Decimal::money($prepared),
            'invoicedNetTotal' => Decimal::money($invoiced),
            // „bekannte Teilsumme“, solange der Datenstand unvollständig ist.
            'invoicedComplete' => $known,
            'progressNetTotal' => Decimal::money($progress),
            'openProgressNetTotal' => Decimal::money($openProgress),
            'unassignedNetTotal' => Decimal::money($unassigned),
            'allocatedNetTotal' => Decimal::money($allocatedTotal),
            'billedPerformanceNetTotal' => Decimal::money($performance),
            // Phase 5.3: Erlöswirkung aller Korrekturen und Stornos (meist negativ), gewährte Nachlässe
            // (Erlösminderung ohne Leistungsfreigabe), bewusst nicht berechnete Werte (Ausbuchungen) und
            // ausdrücklich freigegebene Leistung (wieder abrechenbar).
            'correctionsNetTotal' => Decimal::money($corrections),
            'reductionNetTotal' => Decimal::money($reduction),
            'waivedNetTotal' => Decimal::money($waived),
            'overrunWaivedNetTotal' => Decimal::money($overrunWaived),
            // Phase 5.5.2: abgerechnete anerkannte Mehrmengen liegen außerhalb des Vertragswerts (keine künstliche Überabrechnung).
            'billedOverrunNetTotal' => Decimal::money(BigDecimal::of($billedOverrun)),
            'releasedNetTotal' => Decimal::money($released),
            // Phase 5.3.1: eingeordnete Unterschreitungen ohne Nachlasscharakter (Rundung, Sonstiges; nicht offen),
            // bewusst offen gelassene Teilabrechnungsreste und noch nicht eingeordnete (ungeklärte) Differenzen.
            'settledDifferenceNetTotal' => Decimal::money($settled),
            'openDifferenceNetTotal' => Decimal::money($openDifference),
            'unclassifiedDifferenceNetTotal' => Decimal::money($unclassified),
            // Phase 5.5.4: bestätigter Rechnungsbetrag über dem zugeordneten Leistungswert (separat berechnete Leistungen o. Ä.).
            'additionalRevenueNetTotal' => Decimal::money($additional),
            // Summe der begründeten Abweichungen erfasster Rechnungen von ihrem vorbereiteten Betrag (8.6).
            // Ein gewährter Nachlass mindert den berechneten Betrag und erhöht damit den rechnerischen
            // Restwert; er wird nicht als offene Leistung gedeutet, sondern hier gesondert ausgewiesen.
            'preparedDeviationNetTotal' => Decimal::money($deviation),
            // Vertraglich verbleibend auf Betragsebene; null = keine vereinbarte Summe oder nicht bestimmbar.
            'remainingContractNetTotal' => $remaining !== null ? Decimal::money($remaining->isNegative() ? $zero : $remaining) : null,
            'contractOverrunNetTotal' => $remaining !== null && $remaining->isNegative() ? Decimal::money($remaining->negated()) : null,
            'remainingReason' => $current === null ? 'no_contract' : ($remaining === null ? 'incomplete' : null),
            'dataComplete' => $complete,
            'counts' => $counts,
            'state' => self::state($state, $counts),
        ];
    }

    /**
     * Gewährter Nachlass einer Korrektur (Phase 5.3): der nicht freigegebene Teil einer Rechnungskorrektur
     * mit kaufmännischem Grund; das Storno einer Korrektur hebt deren Nachlass wieder auf. Stornos von
     * Rechnungen neutralisieren und sind kein Nachlass.
     *
     * @param array<string,mixed> $billing
     * @param array<string,BigDecimal> $releasedBy
     */
    public static function reduction(array $billing, BillingChain $chain, array $releasedBy, int $depth = 0): BigDecimal
    {
        $origin = $chain->find((string) ($billing['related_billing_id'] ?? ''));
        if ($origin === null || $depth > 20 || !in_array($billing['kind'], self::CORRECTION_KINDS, true)) {
            return BigDecimal::zero();
        }
        if (in_array($origin['kind'], self::CORRECTION_KINDS, true)) {
            return self::reduction($origin, $chain, $releasedBy, $depth + 1)->negated();
        }
        $released = $releasedBy[(string) $billing['id']] ?? BigDecimal::zero();
        $reason = (string) ($billing['reason_code'] ?? '');
        // Phase 5.5.3: Gibt eine Korrektur Leistungen frei und schreibt mehr gut als deren Wert (z. B. 20 m
        // freigegeben und zusätzlich 50 € Kulanz), ist der Mehrbetrag ein endgültiger Abzug – unabhängig vom
        // gewählten Grund. Ausgenommen sind Gründe, nach denen die Leistung über einen anderen Beleg
        // abgerechnet bleibt bzw. neu abgerechnet wird.
        $commercial = in_array($reason, self::REDUCTION_REASONS, true) || ($released->isPositive() && !in_array($reason, self::REBILL_REASONS, true));
        if ($billing['kind'] !== 'credit' || !$commercial) {
            return BigDecimal::zero();
        }
        $value = BillingChain::amount($billing)->minus($released);
        return $value->isNegative() ? BigDecimal::zero() : $value;
    }

    /**
     * Leistungszuordnung eines erfassten Belegs (Phase 5.3.1) – einzige Auswertung für Liste, Karten,
     * Filter, Auftrag und Belegdetail.
     *
     * Maßstab ist der bei der Erfassung ohne Leistungszuordnung übernommene Betrag (Zeilen „Betrag ohne
     * Leistungszuordnung“); er wird durch wirksame nachträgliche Zuordnungen (Zuordnungen −
     * Aufhebungen) gemindert. Korrekturen, Freigaben, Nachlässe und Ausbuchungen sind eigene Belege
     * bzw. Vorgänge und verändern diesen Stand nicht: Eine Geldkorrektur erzeugt nie eine künstlich
     * fehlende Zuordnung. Abschläge (Betragsabrechnung), Korrekturbelege, Ausbuchungen und stornierte
     * Belege benötigen keine Leistungszuordnung.
     *
     * Phase 5.5.4: Ob eine Zuordnung vollständig ist, entscheidet nicht allein die Gleichheit zweier Beträge.
     * Liegt der zugeordnete Wert unter dem Rechnungsbetrag, bleibt die Zuordnung offen, bis der Anwender sie
     * ausdrücklich als vollständig bestätigt (assignment_completed_at); erst dann gilt der Unterschied als
     * Mehrerlös (z. B. separat berechnete Leistungen). Liegt er darüber, ist die Zuordnung vollständig und der
     * Unterschied eine Abweichung, die über die Differenzarten eingeordnet wird – nie automatisch als Nachlass.
     * Eine bestätigte Rechnung ohne jede Zuordnung benötigt keine Leistungszuordnung.
     *
     * @param array<string,mixed> $billing
     * @return array{key:string,label:string,unassignedNetTotal:string,assignedNetTotal:string,differenceNetTotal:string,completed:bool}
     */
    public static function assignment(array $billing, string $unassignedLines, string $allocated, bool $cancelled): array
    {
        $applicable = ($billing['status'] ?? null) === 'booked' && in_array((string) $billing['kind'], self::BASE_KINDS, true)
            && $billing['kind'] !== 'progress' && !$cancelled;
        $basis = BigDecimal::of($unassignedLines === '' ? '0' : $unassignedLines);
        $assigned = BigDecimal::of($allocated === '' ? '0' : $allocated);
        $completed = ($billing['assignment_completed_at'] ?? null) !== null;
        if (!$applicable || !$basis->isPositive()) {
            return ['key' => 'not_applicable', 'label' => '', 'unassignedNetTotal' => '0.00', 'assignedNetTotal' => Decimal::money($assigned), 'differenceNetTotal' => '0.00', 'completed' => false];
        }
        $assigned = $assigned->isNegative() ? BigDecimal::zero() : $assigned;
        $open = $basis->minus($assigned);
        // Differenz Rechnungsbetrag − zugeordneter Leistungswert (positiv: Mehrerlös, negativ: Abweichung nach unten).
        $difference = Decimal::money($open);
        if ($completed && !$assigned->isPositive()) {
            return ['key' => 'not_required', 'label' => 'Keine Leistungszuordnung erforderlich', 'unassignedNetTotal' => '0.00', 'assignedNetTotal' => '0.00',
                'differenceNetTotal' => $difference, 'completed' => true];
        }
        if ($completed || !$open->isPositive()) {
            return ['key' => 'full', 'label' => $open->isZero() ? 'Vollständig zugeordnet' : 'Vollständig zugeordnet · Abweichung', 'unassignedNetTotal' => '0.00',
                'assignedNetTotal' => Decimal::money($assigned), 'differenceNetTotal' => $difference, 'completed' => $completed];
        }
        return $assigned->isPositive()
            ? ['key' => 'partial', 'label' => 'Teilweise zugeordnet', 'unassignedNetTotal' => Decimal::money($open), 'assignedNetTotal' => Decimal::money($assigned),
                'differenceNetTotal' => $difference, 'completed' => false]
            : ['key' => 'none', 'label' => 'Ohne Leistungszuordnung', 'unassignedNetTotal' => Decimal::money($open), 'assignedNetTotal' => '0.00',
                'differenceNetTotal' => $difference, 'completed' => false];
    }

    /** Summe der gebuchten Zeilen „Betrag ohne Leistungszuordnung“ eines Belegs. @param list<array<string,mixed>> $lines */
    public static function unassignedLineTotal(array $lines): string
    {
        $total = BigDecimal::zero();
        foreach ($lines as $line) {
            if ($line['line_kind'] === 'unassigned_amount' && ($line['effect'] ?? 'billed') === 'billed') {
                $total = $total->plus((string) $line['line_total']);
            }
        }
        return Decimal::money($total);
    }

    /** Weicht der externe Betrag vom vorbereiteten ab? @param array<string,mixed> $billing */
    public static function differs(array $billing): bool
    {
        if ($billing['prepared_net_total'] === null || $billing['external_net_total'] === null) {
            return false;
        }
        return !BigDecimal::of((string) $billing['prepared_net_total'])->isEqualTo((string) $billing['external_net_total']);
    }

    /** Differenz extern − vorbereitet (null ohne Vorbereitung). @param array<string,mixed> $billing */
    public static function difference(?string $prepared, ?string $external): ?string
    {
        if ($prepared === null || $external === null) {
            return null;
        }
        return Decimal::money(BigDecimal::of($external)->minus($prepared));
    }

    /**
     * Berechneter Abrechnungsstand (6.2) – nie gespeichert.
     *
     * @param array{reviewRequired:bool,reviewed:bool,closureKind:?string} $state
     * @param array<string,int> $counts
     * @return array{key:string,label:string,flags:list<array{key:string,label:string}>}
     */
    private static function state(array $state, array $counts): array
    {
        $pending = $state['reviewRequired'] && !$state['reviewed'];
        $flags = [];
        if ($counts['prepared'] > 0) {
            $flags[] = ['key' => 'prepared', 'label' => 'Abrechnung vorbereitet'];
        }
        if ($counts['unassigned'] > 0) {
            $flags[] = ['key' => 'unassigned', 'label' => 'Belege ohne vollständige Leistungszuordnung'];
        }
        if (($counts['unclassified'] ?? 0) > 0) {
            $flags[] = ['key' => 'unclassified', 'label' => 'Ungeklärte Rechnungsdifferenz'];
        }
        if ($pending) {
            $flags[] = ['key' => 'unverified', 'label' => 'Abrechnungsstand ungeprüft'];
        }
        $closure = $state['closureKind'];
        if ($closure !== null) {
            $labels = ['complete' => 'Vollständig abgerechnet', 'no_billing' => 'Keine Abrechnung erforderlich', 'legacy' => 'Abgeschlossen (Altbestand)'];
            return ['key' => 'closed_' . $closure, 'label' => $labels[$closure] ?? 'Kaufmännisch abgeschlossen', 'flags' => $flags];
        }
        if ($counts['booked'] > 0) {
            return ['key' => $pending ? 'partially_recorded' : 'partial', 'label' => $pending ? 'Teilweise nacherfasst' : 'Teilweise abgerechnet', 'flags' => $flags];
        }
        if ($pending) {
            return ['key' => 'unverified', 'label' => 'Abrechnungsstand ungeprüft', 'flags' => array_values(array_filter($flags, static fn (array $flag): bool => $flag['key'] !== 'unverified'))];
        }
        return ['key' => 'none', 'label' => $state['reviewRequired'] ? 'Geprüft – bisher nicht abgerechnet' : 'Nicht abgerechnet', 'flags' => $flags];
    }
}
