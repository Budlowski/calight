<?php

declare(strict_types=1);

namespace App\Domain\Order;

use App\Domain\Calculation\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Zentrale Leistungsstandsberechnung eines Auftrags (Phase 5.4.1).
 *
 * Grundlage sind die verbindlichen Positionen (OrderBasisPositions: Auftragsgrundlage und
 * angenommene Nachträge) und die aufgemessenen Gesamtmengen (Summe abgeschlossener Aufmaße
 * einschließlich Korrekturaufmaßen). Es werden keine Werte gespeichert; jede Ansicht
 * (Übersicht, Leistungsverzeichnis, Gesamtaufmaß, PDF) verwendet diese Berechnung.
 *
 * Je Normalposition:
 *   innerhalb des Vertrags = min(aufgemessen, vereinbart)
 *   offener Rest           = max(vereinbart − aufgemessen, 0)
 *   Mehrmenge              = max(aufgemessen − vereinbart, 0)
 * Beträge: Menge × verbindlicher Einzelpreis, kaufmännisch auf Cent (wie in der Angebotskalkulation);
 * der offene Rest als Differenz „vereinbart − innerhalb“, damit vereinbart = innerhalb + offen exakt gilt.
 *
 * Gewichteter Fortschritt = Wert innerhalb des Vertrags / Vertragswert. Mehrmengen gleichen
 * Mindermengen anderer Positionen nicht aus. Bedarfs- und Alternativpositionen gehören nicht zur
 * Vertragssumme: ausgeführte Mengen erscheinen getrennt als „Bedarfs-/Alternativleistungen“ und
 * fließen weder in den Fortschritt noch in die Mehrmengen ein. Nachlass bzw. Aufschlag eines
 * Angebots oder Nachtrags wird wie beim Aufmaß anteilig auf die Normalpositionen der Quelle
 * angewendet. Ist der Vertragswert nicht positiv, ist der gewichtete Fortschritt nicht bestimmbar.
 */
final class OrderProgress
{
    public const STATUS_LABELS = [
        'not_started' => 'Nicht begonnen',
        'partial' => 'Teilweise ausgeführt',
        'complete' => 'Vollständig',
        'overrun' => 'Mehrmenge',
    ];

    /**
     * @param list<array<string,mixed>> $sources Ergebnis von OrderBasisPositions::read()
     * @param array<string,BigDecimal|string> $measured aufgemessene Gesamtmenge je Positionsschlüssel
     * @return array{sources:list<array<string,mixed>>,positions:array<string,array<string,mixed>>,totals:array<string,mixed>}
     */
    public function calculate(array $sources, array $measured): array
    {
        $zero = BigDecimal::zero();
        $totals = [
            'contract' => $zero, 'measured' => $zero, 'within' => $zero, 'open' => $zero, 'overrun' => $zero,
            'optional' => $zero, 'adjustment' => $zero,
        ];
        $counts = ['positions' => 0, 'notStarted' => 0, 'partial' => 0, 'complete' => 0, 'overrun' => 0, 'started' => 0, 'optional' => 0];
        $resultSources = [];
        $positions = [];
        foreach ($sources as $source) {
            $sums = ['agreed' => $zero, 'measured' => $zero, 'within' => $zero, 'overrun' => $zero, 'optional' => $zero];
            $nodes = $this->walk($source['nodes'], $measured, $sums, $counts, $positions);
            // Nachlass/Aufschlag anteilig auf die Normalpositionen (gleiche Rundung wie das Aufmaß).
            $factor = $this->adjustment($source['adjustment'] ?? []);
            $adjust = static fn (BigDecimal $value): BigDecimal => $factor === null ? $zero
                : $value->multipliedBy($factor[1])->dividedBy($factor[0], Decimal::MONEY_SCALE, RoundingMode::HalfUp);
            $agreed = $sums['agreed']->plus($adjust($sums['agreed']));
            $within = $sums['within']->plus($adjust($sums['within']));
            $overrun = $sums['overrun']->plus($adjust($sums['overrun']));
            $measuredNormal = $sums['measured']->plus($adjust($sums['measured']));
            $resultSources[] = [
                'type' => $source['type'], 'id' => $source['id'], 'label' => $source['label'],
                'addendum' => $source['type'] !== 'order',
                'adjustmentLabel' => (string) ($source['adjustment']['label'] ?? ''),
                'contractValue' => Decimal::money($agreed),
                'adjustmentValue' => Decimal::money($agreed->minus($sums['agreed'])),
                'withinValue' => Decimal::money($within),
                'openValue' => Decimal::money($agreed->minus($within)),
                'overrunValue' => Decimal::money($overrun),
                'optionalValue' => Decimal::money($sums['optional']),
                'measuredValue' => Decimal::money($measuredNormal->plus($sums['optional'])),
                'nodes' => $nodes,
            ];
            $totals['contract'] = $totals['contract']->plus($agreed);
            $totals['adjustment'] = $totals['adjustment']->plus($agreed->minus($sums['agreed']));
            $totals['within'] = $totals['within']->plus($within);
            $totals['open'] = $totals['open']->plus($agreed->minus($within));
            $totals['overrun'] = $totals['overrun']->plus($overrun);
            $totals['optional'] = $totals['optional']->plus($sums['optional']);
            $totals['measured'] = $totals['measured']->plus($measuredNormal)->plus($sums['optional']);
        }
        $determinable = $counts['positions'] > 0 && $totals['contract']->isPositive();
        return [
            'sources' => $resultSources,
            'positions' => $positions,
            'totals' => [
                'contractValue' => Decimal::money($totals['contract']),
                'adjustmentValue' => Decimal::money($totals['adjustment']),
                'measuredValue' => Decimal::money($totals['measured']),
                'withinValue' => Decimal::money($totals['within']),
                'openValue' => Decimal::money($totals['open']),
                'overrunValue' => Decimal::money($totals['overrun']),
                'optionalValue' => Decimal::money($totals['optional']),
                // Prognose: Vertragswert zuzüglich bekannter Mehrmengen und ausgeführter Bedarfs-/Alternativleistungen.
                'forecastValue' => Decimal::money($totals['contract']->plus($totals['overrun'])->plus($totals['optional'])),
                'determinable' => $determinable,
                'undeterminableReason' => $determinable ? null : ($counts['positions'] === 0
                    ? 'Keine verbindlichen Leistungspositionen (Regieauftrag ohne angenommenen Nachtrag).'
                    : 'Kein positiver Vertragswert der Normalpositionen; ein wertgewichteter Fortschritt ist nicht bestimmbar.'),
                'valueProgress' => $determinable ? $this->percent($totals['within'], $totals['contract']) : null,
                'measuredShare' => $determinable ? $this->percent($totals['measured'], $totals['contract']) : null,
                'counts' => $counts,
            ],
        ];
    }

    /**
     * @param list<array<string,mixed>> $nodes
     * @param array<string,BigDecimal|string> $measured
     * @param array<string,BigDecimal> $sums
     * @param array<string,int> $counts
     * @param array<string,array<string,mixed>> $positions
     * @return list<array<string,mixed>>
     */
    private function walk(array $nodes, array $measured, array &$sums, array &$counts, array &$positions): array
    {
        $result = [];
        foreach ($nodes as $node) {
            if ($node['kind'] === 'title') {
                $before = $sums;
                $children = $this->walk($node['children'], $measured, $sums, $counts, $positions);
                $titleAgreed = $sums['agreed']->minus($before['agreed']);
                $titleWithin = $sums['within']->minus($before['within']);
                $result[] = [
                    ...$node,
                    'children' => $children,
                    // Titelsummen ohne anteiligen Nachlass (dieser wird je Quelle ausgewiesen).
                    'agreedValue' => Decimal::money($sums['agreed']->minus($before['agreed'])),
                    'withinValue' => Decimal::money($sums['within']->minus($before['within'])),
                    'openValue' => Decimal::money($sums['agreed']->minus($before['agreed'])->minus($sums['within']->minus($before['within']))),
                    'overrunValue' => Decimal::money($sums['overrun']->minus($before['overrun'])),
                    'measuredValue' => Decimal::money($sums['measured']->minus($before['measured'])->plus($sums['optional']->minus($before['optional']))),
                    // Wertgewichteter Vertragsfortschritt des Titels (Mehrmengen gleichen auch hier nichts aus);
                    // der anteilige Nachlass der Quelle kürzt sich im Verhältnis heraus.
                    'valueProgress' => $titleAgreed->isPositive() ? $this->percent($titleWithin, $titleAgreed) : null,
                ];
                continue;
            }
            $position = $this->position($node, BigDecimal::of((string) ($measured[$node['key']] ?? '0')));
            $positions[$node['key']] = $position;
            $result[] = $position;
            $counts[$position['optional'] ? 'optional' : 'positions']++;
            if ($position['optional']) {
                $sums['optional'] = $sums['optional']->plus($position['measuredValue']);
                continue;
            }
            $counts[match ($position['status']) { 'not_started' => 'notStarted', default => $position['status'] }]++;
            if ($position['status'] !== 'not_started') {
                $counts['started']++;
            }
            $sums['agreed'] = $sums['agreed']->plus($position['agreedValue']);
            $sums['measured'] = $sums['measured']->plus($position['measuredValue']);
            $sums['within'] = $sums['within']->plus($position['withinValue']);
            $sums['overrun'] = $sums['overrun']->plus($position['overrunValue']);
        }
        return $result;
    }

    /** @param array<string,mixed> $node @return array<string,mixed> */
    private function position(array $node, BigDecimal $measured): array
    {
        $agreed = BigDecimal::of((string) $node['agreedQuantity']);
        $price = (string) $node['unitPrice'];
        $positiveAgreed = $agreed->isPositive() ? $agreed : BigDecimal::zero();
        $within = $measured->isLessThan($positiveAgreed) ? ($measured->isPositive() ? $measured : BigDecimal::zero()) : $positiveAgreed;
        $open = $positiveAgreed->minus($within);
        $overrun = $measured->isGreaterThan($positiveAgreed) ? $measured->minus($positiveAgreed) : BigDecimal::zero();
        $agreedValue = $this->money($agreed, $price);
        $withinValue = $this->money($within, $price);
        $status = match (true) {
            !$measured->isPositive() => 'not_started',
            $overrun->isPositive() => 'overrun',
            $open->isPositive() => 'partial',
            default => 'complete',
        };
        $optional = ($node['effectiveType'] ?? 'normal') !== 'normal';
        return [
            ...$node,
            'optional' => $optional,
            'measuredQuantity' => $this->quantity($measured),
            'withinQuantity' => $this->quantity($within),
            'openQuantity' => $this->quantity($open),
            'overrunQuantity' => $this->quantity($overrun),
            'agreedValue' => $agreedValue,
            'measuredValue' => $this->money($measured, $price),
            'withinValue' => $withinValue,
            'openValue' => Decimal::money(BigDecimal::of($agreedValue)->minus($withinValue)),
            'overrunValue' => $this->money($overrun, $price),
            'status' => $status,
            'statusLabel' => self::STATUS_LABELS[$status],
            // Mengenfortschritt der Position; ohne positive vereinbarte Menge nicht bestimmbar.
            'quantityProgress' => $positiveAgreed->isPositive() ? $this->percent($measured, $positiveAgreed) : null,
        ];
    }

    /** @param array<string,mixed> $adjustment @return array{0:BigDecimal,1:BigDecimal}|null [Basis, Betrag] */
    private function adjustment(array $adjustment): ?array
    {
        $subtotal = BigDecimal::of((string) ($adjustment['subtotal'] ?? '0'));
        $signed = BigDecimal::of((string) ($adjustment['signed'] ?? '0'));
        return $subtotal->isZero() || $signed->isZero() ? null : [$subtotal, $signed];
    }

    private function money(BigDecimal $quantity, string $price): string
    {
        return Decimal::money($quantity->multipliedBy($price));
    }

    private function quantity(BigDecimal $value): string
    {
        return (string) $value->toScale(Decimal::QUANTITY_SCALE, RoundingMode::HalfUp);
    }

    private function percent(BigDecimal $part, BigDecimal $whole): string
    {
        return (string) $part->multipliedBy(100)->dividedBy($whole, Decimal::PERCENT_SCALE, RoundingMode::HalfUp);
    }
}
