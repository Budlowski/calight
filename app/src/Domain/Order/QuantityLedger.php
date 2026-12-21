<?php

declare(strict_types=1);

namespace App\Domain\Order;

use App\Domain\Calculation\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Kaufmännische Mengen je Vertragsposition (Phase 5.5.1, docs/BILLING_MEASUREMENT_CONCEPT.md 3–4).
 *
 * Reine Berechnung ohne Speicherung. Grundlage sind die unveränderlichen Positionen
 * (OrderBasisPositions), die Beiträge abgeschlossener Aufmaße in Abschlussreihenfolge und die nur
 * hinzufügbaren Mengenentscheidungen. Aus der Ereignisfolge je Position ergibt sich:
 *
 *  - Mehrmenge = max(ausgeführt − vereinbart, 0); jede Entscheidung gilt nur für ihre Menge (D2).
 *  - Sinkt die Mehrmenge durch eine Korrektur (negative Menge) unter die Summe der wirksamen
 *    Entscheidungen, wird gekürzt: zuerst „In Klärung“, dann die jüngste Entscheidung zuerst.
 *  - Eine ausdrückliche Gegenkorrektur (positive Menge in einem Korrekturaufmaß) hebt Kürzungen
 *    wieder auf (jüngste zuerst). Neue Leistung (positive Menge in einem regulären Aufmaß) ist ungeklärt.
 *  - Ein wirksamer Nachtragsübertrag verschiebt Menge von der Ursprungsposition auf die verknüpfte
 *    Nachtragsposition (dort als ausgeführt), ohne dass die physische Ausführung verloren geht.
 *  - Entfallene Mengen wirken höchstens bis „vereinbart − ausgeführt“ (keine negativen Reste).
 */
final class QuantityLedger
{
    public const OVERRUN_LABELS = [
        'contract_price' => 'Zum Vertragspreis abrechnen',
        'deviating_price' => 'Zu anderem Einheitspreis abrechnen',
        'addendum' => 'Über Nachtrag abrechnen',
        'not_charged' => 'Nicht berechnen',
        'pending' => 'In Klärung',
        'withdrawn' => 'Entscheidung aufgehoben',
    ];
    public const SHORTFALL_LABELS = [
        'execute' => 'Noch auszuführen',
        'reduced_complete' => 'Mit Mindermenge abgeschlossen',
        'omitted' => 'Rest entfällt',
        'position_omitted' => 'Position entfällt vollständig',
        'pending' => 'In Klärung',
    ];
    public const ALTERNATIVE_LABELS = [
        'commissioned' => 'Beauftragung bestätigt',
        'withdrawn' => 'Bestätigung aufgehoben',
    ];
    public const TRANSFER_LABELS = [
        'planned' => 'Übertrag vorgesehen',
        'draft' => 'Nachtrag im Entwurf',
        'submitted' => 'Nachtrag abgegeben',
        'accepted_unlinked' => 'Nachtrag angenommen – Position verknüpfen',
        'linked' => 'Übertrag wirksam',
        'rejected' => 'Nachtrag abgelehnt – neu entscheiden',
    ];
    public const OMISSIONS = ['reduced_complete', 'omitted', 'position_omitted'];
    /** Konflikte, die eine Anpassung der Entscheidung verlangen (Handlungsbedarf, Abschlusssperre). */
    public const CONFLICT_LABELS = [
        'not_charged_cut' => 'Ausbuchung übersteigt die verbliebene Mehrmenge (Aufmaßkorrektur)',
        'transfer_cut' => 'Übertrag übersteigt die verbliebene Mehrmenge (Aufmaßkorrektur)',
        'transfer_rejected' => 'Nachtrag abgelehnt – Mehrmenge neu entscheiden',
        'resumption' => 'Als entfallen entschiedene Leistung wurde ausgeführt',
    ];

    /**
     * @param array<string,array<string,mixed>> $positions Positionsschlüssel => [agreedQuantity, effectiveType, ...] (OrderBasisPositions)
     * @param list<array<string,mixed>> $contributions abgeschlossene Aufmaßzeilen in Abschlussreihenfolge
     *        (key, measurement_id, quantity, correction_of_id)
     * @param list<array<string,mixed>> $decisions Entscheidungen in Anlagereihenfolge (Zeilen aus order_quantity_decisions)
     * @param array<string,array<string,mixed>> $changeOrders Nachtragsstatus je Angebots-ID (QuantityDecisionRepository::changeOrderStates)
     * @return array<string,array<string,mixed>> Ergebnis je Positionsschlüssel (nur Positionen mit Aufmaß oder Entscheidung)
     */
    public function calculate(array $positions, array $contributions, array $decisions, array $changeOrders): array
    {
        // Folge der abgeschlossenen Aufmaße (Abschlussreihenfolge) als gemeinsame Zeitachse.
        $slots = [];
        foreach ($contributions as $row) {
            $slots[(string) $row['measurement_id']] ??= count($slots);
        }
        $events = [];
        foreach ($contributions as $index => $row) {
            $events[(string) $row['key']][] = ['at' => 2 * $slots[(string) $row['measurement_id']], 'seq' => $index, 'type' => 'measurement',
                'quantity' => BigDecimal::of((string) $row['quantity']), 'correction' => ($row['correction_of_id'] ?? null) !== null,
                'measurementId' => (string) $row['measurement_id']];
        }
        foreach ($decisions as $index => $row) {
            $after = $row['after_measurement_id'] ?? null;
            $key = $row['target_source_type'] . ':' . $row['target_source_id'] . ':' . $row['target_node_id'];
            $events[$key][] = ['at' => $after !== null && isset($slots[(string) $after]) ? 2 * $slots[(string) $after] + 1 : -1,
                'seq' => count($contributions) + $index, 'type' => 'decision', 'row' => $row];
        }
        $superseded = [];
        foreach ($decisions as $row) {
            if (($row['supersedes_id'] ?? null) !== null) {
                $superseded[(string) $row['supersedes_id']] = (string) $row['id'];
            }
        }

        // Erster Durchlauf ohne Zuflüsse aus Überträgen; danach Nachtragspositionen mit wirksamen Überträgen.
        $results = [];
        foreach ($events as $key => $list) {
            if (isset($positions[$key])) {
                $results[$key] = $this->position($positions[$key], $list, $superseded, $changeOrders, $positions);
            }
        }
        $incoming = [];
        foreach ($results as $key => $result) {
            foreach ($result['transfers'] as $transfer) {
                $incoming[$transfer['targetKey']][] = $transfer;
            }
        }
        foreach ($incoming as $target => $transfers) {
            if (!isset($positions[$target])) {
                continue;
            }
            $list = $events[$target] ?? [];
            foreach ($transfers as $transfer) {
                $list[] = ['at' => $transfer['at'], 'seq' => -1, 'type' => 'transfer', 'quantity' => $transfer['quantity'], 'correction' => false,
                    'origin' => $transfer['origin']];
            }
            $results[$target] = $this->position($positions[$target], $list, $superseded, $changeOrders, $positions);
            $results[$target]['transferIn'] = $transfers;
        }
        foreach ($results as $key => $result) {
            $results[$key] = $this->summarize($positions[$key], $result);
        }
        return $results;
    }

    /**
     * Ereignisfolge einer Position durchlaufen.
     *
     * @param array<string,mixed> $position
     * @param list<array<string,mixed>> $events
     * @param array<string,string> $superseded
     * @param array<string,array<string,mixed>> $changeOrders
     * @param array<string,array<string,mixed>> $positions
     * @return array<string,mixed>
     */
    private function position(array $position, array $events, array $superseded, array $changeOrders, array $positions): array
    {
        usort($events, static fn (array $a, array $b): int => [$a['at'], $a['seq']] <=> [$b['at'], $b['seq']]);
        $zero = BigDecimal::zero();
        $agreed = BigDecimal::of((string) $position['agreedQuantity']);
        $agreed = $agreed->isPositive() ? $agreed : $zero;
        $normal = ($position['effectiveType'] ?? 'normal') === 'normal';
        $measured = $zero;
        $incoming = $zero;
        $active = [];
        $cuts = [];
        $shortfall = null;
        $alternative = null;
        $history = [];
        foreach ($events as $event) {
            if ($event['type'] === 'decision') {
                $row = $event['row'];
                $history[] = $row;
                $replaced = $row['supersedes_id'] ?? null;
                if ($replaced !== null) {
                    unset($active[(string) $replaced]);
                    $cuts = array_values(array_filter($cuts, static fn (array $cut): bool => $cut['id'] !== (string) $replaced));
                    if ($shortfall !== null && $shortfall['id'] === (string) $replaced) {
                        $shortfall = null;
                    }
                    if ($alternative !== null && $alternative['id'] === (string) $replaced) {
                        $alternative = null;
                    }
                }
                if ($row['kind'] === 'overrun' && $row['decision'] !== 'withdrawn') {
                    $active[(string) $row['id']] = ['row' => $row, 'decided' => BigDecimal::of((string) $row['quantity']), 'cut' => $zero, 'at' => $event['at']];
                } elseif ($row['kind'] === 'shortfall' && $row['decision'] !== 'execute') {
                    $shortfall = $row;
                } elseif ($row['kind'] === 'alternative' && $row['decision'] === 'commissioned') {
                    $alternative = $row;
                }
                continue;
            }
            $quantity = $event['quantity'];
            if ($event['type'] === 'transfer') {
                $incoming = $incoming->plus($quantity);
            } else {
                $measured = $measured->plus($quantity);
            }
            if (!$normal) {
                continue;
            }
            $overrun = $this->max($measured->plus($incoming)->minus($agreed), $zero);
            $effective = $this->effectiveSum($active);
            if ($quantity->isNegative() && $effective->isGreaterThan($overrun)) {
                $cuts = [...$cuts, ...$this->cut($active, $effective->minus($overrun))];
            } elseif ($quantity->isPositive() && $event['correction'] && $cuts !== []) {
                // Ausdrückliche Gegenkorrektur: gekürzte Mengen wieder herstellen, jüngste Kürzung zuerst.
                $room = $overrun->minus($effective);
                while ($room->isPositive() && $cuts !== []) {
                    $last = array_pop($cuts);
                    if (!isset($active[$last['id']])) {
                        continue;
                    }
                    $restore = $this->min($room, $last['quantity']);
                    $active[$last['id']]['cut'] = $active[$last['id']]['cut']->minus($restore);
                    $room = $room->minus($restore);
                    if ($last['quantity']->isGreaterThan($restore)) {
                        $cuts[] = ['id' => $last['id'], 'quantity' => $last['quantity']->minus($restore)];
                        break;
                    }
                }
            }
        }
        $overrun = $normal ? $this->max($measured->plus($incoming)->minus($agreed), $zero) : $zero;
        $decisions = [];
        $transfers = [];
        foreach ($active as $id => $entry) {
            $row = $entry['row'];
            $effective = $entry['decided']->minus($entry['cut']);
            $status = null;
            $targetKey = null;
            if ($row['decision'] === 'addendum') {
                [$status, $targetKey] = $this->transferStatus($row, $changeOrders, $positions);
                if ($status === 'linked' && $effective->isPositive()) {
                    $transfers[] = ['targetKey' => $targetKey, 'quantity' => $effective, 'at' => $entry['at'], 'origin' => $id];
                }
            }
            $decisions[] = ['row' => $row, 'decided' => $entry['decided'], 'cut' => $entry['cut'], 'effective' => $effective, 'transferStatus' => $status, 'targetKey' => $targetKey];
        }
        return ['measured' => $measured, 'incoming' => $incoming, 'agreed' => $agreed, 'overrun' => $overrun, 'decisions' => $decisions, 'transfers' => $transfers,
            'shortfall' => $shortfall, 'alternative' => $alternative, 'history' => $history, 'normal' => $normal, 'transferIn' => []];
    }

    /**
     * Ergebnis einer Position in Mengen zusammenfassen.
     *
     * @param array<string,mixed> $position
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private function summarize(array $position, array $result): array
    {
        $zero = BigDecimal::zero();
        $sums = ['contract' => $zero, 'deviating' => $zero, 'pending' => $zero, 'notCharged' => $zero, 'transferPending' => $zero, 'transferLinked' => $zero, 'rejected' => $zero];
        $deviating = [];
        $conflicts = [];
        $decisions = [];
        foreach ($result['decisions'] as $entry) {
            $row = $entry['row'];
            $effective = $entry['effective'];
            $bucket = match ($row['decision']) {
                'contract_price' => 'contract',
                'deviating_price' => 'deviating',
                'pending' => 'pending',
                'not_charged' => 'notCharged',
                default => match ($entry['transferStatus']) {
                    'linked' => 'transferLinked',
                    'rejected' => 'rejected',
                    default => 'transferPending',
                },
            };
            $sums[$bucket] = $sums[$bucket]->plus($effective);
            if ($bucket === 'deviating') {
                $deviating[] = ['quantity' => $this->quantity($effective), 'unitPrice' => (string) $row['unit_price']];
            }
            if ($entry['cut']->isPositive() && $row['decision'] === 'not_charged') {
                $conflicts[] = 'not_charged_cut';
            }
            if ($entry['cut']->isPositive() && $entry['transferStatus'] === 'linked') {
                $conflicts[] = 'transfer_cut';
            }
            if ($entry['transferStatus'] === 'rejected') {
                $conflicts[] = 'transfer_rejected';
            }
            $decisions[] = [
                'id' => (string) $row['id'], 'decision' => (string) $row['decision'], 'label' => self::OVERRUN_LABELS[$row['decision']] ?? (string) $row['decision'],
                'quantity' => $this->quantity($entry['decided']), 'effectiveQuantity' => $this->quantity($effective), 'cutQuantity' => $this->quantity($entry['cut']),
                'unitPrice' => $row['unit_price'] !== null ? (string) $row['unit_price'] : null,
                'transferStatus' => $entry['transferStatus'], 'transferLabel' => $entry['transferStatus'] !== null ? self::TRANSFER_LABELS[$entry['transferStatus']] : null,
                'targetKey' => $entry['targetKey'], 'changeOrderId' => $row['change_order_id'] ?? null, 'changeOrderNumber' => $row['change_order_number'] ?? null,
                'writeOffBillingId' => $row['write_off_billing_id'] ?? null, 'writeOffNumber' => $row['write_off_number'] ?? null,
                'reason' => (string) $row['reason'], 'agreementReference' => (string) $row['agreement_reference'],
                'userName' => (string) ($row['user_name'] ?? ''), 'createdAt' => (string) $row['created_at'],
            ];
        }
        $measured = $result['measured'];
        $agreed = $result['agreed'];
        // Wirksamer Übertrag verlässt die Ursprungsposition; Zuflüsse zählen bei der Nachtragsposition.
        $effectiveMeasured = $measured->minus($sums['transferLinked'])->plus($result['incoming']);
        $decided = $zero;
        foreach (['contract', 'deviating', 'pending', 'notCharged', 'transferPending', 'transferLinked'] as $bucket) {
            $decided = $decided->plus($sums[$bucket]);
        }
        $overrun = $result['overrun']->minus($sums['transferLinked']);
        $unclarified = $this->max($result['overrun']->minus($decided), $zero);
        $within = $result['normal'] ? $this->min($this->max($effectiveMeasured, $zero), $agreed) : $zero;
        $open = $result['normal'] ? $agreed->minus($within) : $zero;
        $omitted = $zero;
        $shortfall = null;
        if ($result['shortfall'] !== null) {
            $row = $result['shortfall'];
            $decidedOmission = BigDecimal::of((string) $row['quantity']);
            if (in_array($row['decision'], self::OMISSIONS, true)) {
                $omitted = $this->min($decidedOmission, $open);
                if ($decidedOmission->isGreaterThan($open)) {
                    $conflicts[] = 'resumption';
                }
            }
            $shortfall = ['id' => (string) $row['id'], 'decision' => (string) $row['decision'], 'label' => self::SHORTFALL_LABELS[$row['decision']],
                'quantity' => $this->quantity($decidedOmission), 'effectiveQuantity' => $this->quantity($omitted), 'reason' => (string) $row['reason'],
                'agreementReference' => (string) $row['agreement_reference'], 'userName' => (string) ($row['user_name'] ?? ''), 'createdAt' => (string) $row['created_at']];
        }
        $history = array_map(fn (array $row): array => [
            'id' => (string) $row['id'], 'kind' => (string) $row['kind'], 'decision' => (string) $row['decision'],
            'label' => self::label((string) $row['kind'], (string) $row['decision']),
            'quantity' => $row['quantity'] !== null ? $this->quantity(BigDecimal::of((string) $row['quantity'])) : null,
            'unitPrice' => $row['unit_price'] !== null ? (string) $row['unit_price'] : null, 'contractUnitPrice' => (string) $row['contract_unit_price'],
            'basisQuantity' => $this->quantity(BigDecimal::of((string) $row['basis_quantity'])),
            'supersedesId' => $row['supersedes_id'] ?? null, 'superseded' => false,
            'changeOrderNumber' => $row['change_order_number'] ?? null, 'addendumNodeId' => $row['addendum_node_id'] ?? null,
            'writeOffNumber' => $row['write_off_number'] ?? null, 'measurementId' => $row['measurement_id'] ?? null,
            'reason' => (string) $row['reason'], 'agreementReference' => (string) $row['agreement_reference'],
            'userName' => (string) ($row['user_name'] ?? ''), 'createdAt' => (string) $row['created_at'],
        ], $result['history']);
        $replaced = array_filter(array_column($history, 'supersedesId'));
        foreach ($history as $index => $entry) {
            $history[$index]['superseded'] = in_array($entry['id'], $replaced, true);
        }
        $incoming = array_map(fn (array $transfer): array => ['originDecisionId' => $transfer['origin'], 'quantity' => $this->quantity($transfer['quantity'])], $result['transferIn']);
        return [
            'normal' => $result['normal'],
            'measuredQuantity' => $this->quantity($measured),
            'effectiveQuantity' => $this->quantity($effectiveMeasured),
            'transferredInQuantity' => $this->quantity($result['incoming']),
            'transferredOutQuantity' => $this->quantity($sums['transferLinked']),
            'overrunQuantity' => $this->quantity($overrun),
            'recognizedContractQuantity' => $this->quantity($sums['contract']),
            'recognizedDeviating' => $deviating,
            'deferredQuantity' => $this->quantity($sums['pending']),
            'notChargedQuantity' => $this->quantity($sums['notCharged']),
            'transferPendingQuantity' => $this->quantity($sums['transferPending']),
            'unclarifiedQuantity' => $this->quantity($unclarified),
            'decidedQuantity' => $this->quantity($decided),
            'openQuantity' => $this->quantity($open),
            'omittedQuantity' => $this->quantity($omitted),
            'remainingQuantity' => $this->quantity($open->minus($omitted)),
            'decisions' => $decisions,
            'shortfall' => $shortfall,
            'alternativeCommissioned' => $result['alternative'] !== null,
            'alternativeDecisionId' => $result['alternative'] !== null ? (string) $result['alternative']['id'] : null,
            'conflicts' => array_values(array_unique($conflicts)),
            'transferIn' => $incoming,
            'history' => $history,
        ];
    }

    /** Bezeichnung einer Entscheidung je Art. */
    public static function label(string $kind, string $decision): string
    {
        $labels = match ($kind) {
            'overrun' => self::OVERRUN_LABELS,
            'shortfall' => self::SHORTFALL_LABELS,
            default => self::ALTERNATIVE_LABELS,
        };
        return $labels[$decision] ?? $decision;
    }

    /**
     * Prüfwert des Positionsstands für Dialoge (veraltete Stände erkennen): ausgeführte Menge,
     * aktive Entscheidungen und letztes Aufmaß.
     *
     * @param array<string,mixed>|null $entry Ergebnis von calculate() für die Position
     */
    public static function token(?array $entry, ?string $lastMeasurementId): string
    {
        $ids = [];
        foreach ($entry['history'] ?? [] as $row) {
            if (!$row['superseded']) {
                $ids[] = $row['id'];
            }
        }
        return substr(hash('sha256', json_encode([$entry['measuredQuantity'] ?? '0.000', $entry['transferredInQuantity'] ?? '0.000', $ids, $lastMeasurementId], JSON_THROW_ON_ERROR)), 0, 24);
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,array<string,mixed>> $changeOrders
     * @param array<string,array<string,mixed>> $positions
     * @return array{0:string,1:?string}
     */
    private function transferStatus(array $row, array $changeOrders, array $positions): array
    {
        if (($row['addendum_id'] ?? null) !== null) {
            $key = 'addendum:' . $row['addendum_id'] . ':' . $row['addendum_node_id'];
            return [isset($positions[$key]) ? 'linked' : 'accepted_unlinked', isset($positions[$key]) ? $key : null];
        }
        if (($row['change_order_id'] ?? null) === null) {
            return ['planned', null];
        }
        $state = $changeOrders[(string) $row['change_order_id']] ?? null;
        return [match ($state['status'] ?? 'draft') {
            'rejected' => 'rejected',
            'commissioned' => 'accepted_unlinked',
            'submitted' => 'submitted',
            default => 'draft',
        }, null];
    }

    /**
     * Kürzung bei sinkender Mehrmenge: zuerst „In Klärung“, dann die jüngste Entscheidung zuerst.
     *
     * @param array<string,array<string,mixed>> $active
     * @return list<array{id:string,quantity:BigDecimal}>
     */
    private function cut(array &$active, BigDecimal $amount): array
    {
        $ids = array_keys($active);
        $order = [...array_reverse(array_values(array_filter($ids, static fn (string $id): bool => $active[$id]['row']['decision'] === 'pending'))),
            ...array_reverse(array_values(array_filter($ids, static fn (string $id): bool => $active[$id]['row']['decision'] !== 'pending')))];
        $cuts = [];
        foreach ($order as $id) {
            if (!$amount->isPositive()) {
                break;
            }
            $available = $active[$id]['decided']->minus($active[$id]['cut']);
            $take = $this->min($available, $amount);
            if (!$take->isPositive()) {
                continue;
            }
            $active[$id]['cut'] = $active[$id]['cut']->plus($take);
            $amount = $amount->minus($take);
            $cuts[] = ['id' => (string) $id, 'quantity' => $take];
        }
        return $cuts;
    }

    /** @param array<string,array<string,mixed>> $active */
    private function effectiveSum(array $active): BigDecimal
    {
        $sum = BigDecimal::zero();
        foreach ($active as $entry) {
            $sum = $sum->plus($entry['decided']->minus($entry['cut']));
        }
        return $sum;
    }

    private function max(BigDecimal $a, BigDecimal $b): BigDecimal
    {
        return $a->isGreaterThan($b) ? $a : $b;
    }

    private function min(BigDecimal $a, BigDecimal $b): BigDecimal
    {
        return $a->isLessThan($b) ? $a : $b;
    }

    private function quantity(BigDecimal $value): string
    {
        return (string) $value->toScale(Decimal::QUANTITY_SCALE, RoundingMode::HalfUp);
    }
}
