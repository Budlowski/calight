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
     * @return array<string,mixed>
     */
    public static function orderSummary(array $contract, array $billings, array $lines, array $state, array $allocated = []): array
    {
        $byId = [];
        foreach ($billings as $billing) {
            $byId[(string) $billing['id']] = $billing;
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
        $counts = ['draft' => 0, 'prepared' => 0, 'booked' => 0, 'discarded' => 0, 'progress' => 0, 'unassigned' => 0, 'difference' => 0, 'unknown' => 0];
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
            $effect = self::effect($billing, $byId, $own);
            if ($effect === null) {
                $counts['unknown']++;
                continue;
            }
            $invoiced = $invoiced->plus($effect);
            if ($billing['kind'] === 'progress') {
                $progress = $progress->plus($effect);
                $counts['progress']++;
            }
            if (self::differs($billing)) {
                $counts['difference']++;
                // Abweichung erfasst − vorbereitet (z. B. Nachlass, Rundung, Nachberechnung); nur Information.
                $deviation = $deviation->plus(BigDecimal::of((string) $billing['external_net_total'])->minus((string) $billing['prepared_net_total']));
            }
            $ownUnassigned = $zero;
            foreach ($own as $line) {
                if (($line['effect'] ?? 'billed') !== 'billed') {
                    continue;
                }
                if (in_array($line['line_kind'], self::PERFORMANCE_LINES, true)) {
                    $performance = $performance->plus((string) $line['line_total']);
                } elseif ($line['line_kind'] === 'progress_deduction') {
                    $deducted = $deducted->plus(BigDecimal::of((string) $line['line_total'])->abs());
                } elseif ($line['line_kind'] === 'unassigned_amount') {
                    $ownUnassigned = $ownUnassigned->plus((string) $line['line_total']);
                }
            }
            // Nachträgliche Leistungszuordnung (Phase 5.4): mindert nur den Anteil ohne Leistungszuordnung,
            // nie den Rechnungsbetrag; sie erhöht die abgerechnete Leistung, nicht den Erlös.
            $assigned = isset($allocated[(string) $billing['id']]) ? BigDecimal::of($allocated[(string) $billing['id']]) : $zero;
            $allocatedTotal = $allocatedTotal->plus($assigned);
            $performance = $performance->plus($assigned);
            $ownUnassigned = $ownUnassigned->minus($assigned);
            if ($ownUnassigned->isPositive()) {
                $unassigned = $unassigned->plus($ownUnassigned);
                $counts['unassigned']++;
            }
        }

        // Datenstand: vollständig, wenn der Auftrag nach Einführung angelegt oder ausdrücklich geprüft wurde.
        $complete = !$state['reviewRequired'] || $state['reviewed'];
        $known = $complete && $counts['unknown'] === 0;
        $remaining = $current !== null && $known ? $current->minus($invoiced) : null;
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
            $flags[] = ['key' => 'unassigned', 'label' => 'Belege ohne Leistungszuordnung'];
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
