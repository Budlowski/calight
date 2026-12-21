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
 *
 * Kaufmännische Sicht (Phase 5.5.1, optional): Mit dem Ergebnis von QuantityLedger werden wirksame
 * Nachtragsüberträge berücksichtigt (Menge zählt bei der Nachtragsposition, nicht als Mehrmenge der
 * Ursprungsposition) und je Position bzw. Summe anerkannte, ungeklärte, zurückgestellte, übertragene,
 * nicht berechnete und entfallene Mengen bewertet. Die Prognose enthält dann nur anerkannte
 * Mehrmengen (D4); ungeklärte erscheinen als möglicher zusätzlicher Auftragswert. Ohne diese Sicht
 * (Monteure, Aufmaß-PDFs) bleiben alle bisherigen Werte unverändert.
 */
final class OrderProgress
{
    /** @var array<string,array<string,mixed>>|null kaufmännische Mengen je Positionsschlüssel (QuantityLedger) */
    private ?array $ledger = null;

    public const STATUS_LABELS = [
        'not_started' => 'Nicht begonnen',
        'partial' => 'Teilweise ausgeführt',
        'complete' => 'Vollständig',
        'overrun' => 'Mehrmenge',
    ];

    /**
     * @param list<array<string,mixed>> $sources Ergebnis von OrderBasisPositions::read()
     * @param array<string,BigDecimal|string> $measured aufgemessene Gesamtmenge je Positionsschlüssel
     * @param array<string,array<string,mixed>>|null $ledger kaufmännische Mengen (QuantityLedger::calculate), null = technische Sicht
     * @return array{sources:list<array<string,mixed>>,positions:array<string,array<string,mixed>>,totals:array<string,mixed>}
     */
    public function calculate(array $sources, array $measured, ?array $ledger = null): array
    {
        $this->ledger = $ledger;
        $zero = BigDecimal::zero();
        $totals = [
            'contract' => $zero, 'measured' => $zero, 'within' => $zero, 'open' => $zero, 'overrun' => $zero,
            'optional' => $zero, 'adjustment' => $zero,
        ];
        $commercialTotals = array_fill_keys(self::COMMERCIAL_SUMS, $zero);
        $counts = ['positions' => 0, 'notStarted' => 0, 'partial' => 0, 'complete' => 0, 'overrun' => 0, 'started' => 0, 'optional' => 0];
        $commercialCounts = array_fill_keys(self::COMMERCIAL_FLAGS, 0);
        $resultSources = [];
        $positions = [];
        foreach ($sources as $source) {
            $sums = ['agreed' => $zero, 'measured' => $zero, 'within' => $zero, 'overrun' => $zero, 'optional' => $zero] + array_fill_keys(self::COMMERCIAL_SUMS, $zero);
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
            if ($ledger !== null) {
                // Werte zum Vertrags-EP erhalten den anteiligen Nachlass der Quelle; abweichende Preise und
                // nicht berechnete Mengen (Wert der Ausbuchung) nicht.
                foreach (self::COMMERCIAL_SUMS as $key) {
                    $value = in_array($key, ['deviating', 'notCharged', 'optionalForecast'], true) ? $sums[$key] : $sums[$key]->plus($adjust($sums[$key]));
                    $commercialTotals[$key] = $commercialTotals[$key]->plus($value);
                }
                $resultSources[array_key_last($resultSources)]['omittedValue'] = Decimal::money($sums['omitted']->plus($adjust($sums['omitted'])));
            }
        }
        foreach ($positions as $position) {
            foreach ($position['commercial']['flags'] ?? [] as $flag) {
                $commercialCounts[$flag]++;
            }
        }
        $determinable = $counts['positions'] > 0 && $totals['contract']->isPositive();
        $result = [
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
        // Kaufmännische Sicht ersetzt u. a. die technische Prognose (array_replace: neue Werte haben Vorrang).
        if ($ledger !== null) {
            $result['totals'] = array_replace($result['totals'], $this->commercialTotals($totals, $commercialTotals, $commercialCounts));
        }
        return $result;
    }

    /** Kaufmännische Summen je Quelle (Mengen × Preis). */
    private const COMMERCIAL_SUMS = ['recognized', 'deviating', 'unclarified', 'deferred', 'transferPending', 'notCharged', 'omitted', 'optionalForecast'];
    /** Kennzeichen je Position für Filter, Zähler und Handlungsbedarf. */
    public const COMMERCIAL_FLAGS = ['overrun_unclarified', 'overrun_deferred', 'overrun_recognized', 'overrun_not_charged', 'transfer_pending',
        'transfer_linked', 'shortfall', 'shortfall_pending', 'open_undecided', 'conflict', 'alternative_unconfirmed'];

    /**
     * @param array<string,BigDecimal> $totals
     * @param array<string,BigDecimal> $sums
     * @param array<string,int> $counts
     * @return array<string,mixed>
     */
    private function commercialTotals(array $totals, array $sums, array $counts): array
    {
        $adjusted = $totals['contract']->minus($sums['omitted']);
        $recognized = $sums['recognized']->plus($sums['deviating']);
        $possible = $sums['unclarified']->plus($sums['deferred'])->plus($sums['transferPending']);
        return [
            'commercial' => true,
            'recognizedOverrunValue' => Decimal::money($recognized),
            'recognizedContractPriceValue' => Decimal::money($sums['recognized']),
            'recognizedDeviatingValue' => Decimal::money($sums['deviating']),
            'unclarifiedOverrunValue' => Decimal::money($sums['unclarified']),
            'deferredOverrunValue' => Decimal::money($sums['deferred']),
            'pendingTransferValue' => Decimal::money($sums['transferPending']),
            'possibleAdditionalValue' => Decimal::money($possible),
            'notChargedOverrunValue' => Decimal::money($sums['notCharged']),
            'omittedValue' => Decimal::money($sums['omitted']),
            'adjustedContractValue' => Decimal::money($adjusted),
            'adjustedValueProgress' => $adjusted->isPositive() ? $this->percent($totals['within'], $adjusted) : null,
            // Prognose (D4): bereinigter Auftragswert, anerkannte Mehrmengen, ausgeführte Bedarfs- und bestätigte Alternativpositionen.
            'forecastValue' => Decimal::money($adjusted->plus($recognized)->plus($sums['optionalForecast'])),
            'technicalForecastValue' => Decimal::money($totals['contract']->plus($totals['overrun'])->plus($totals['optional'])),
            'commercialCounts' => $counts,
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
            $entry = $this->ledger[$node['key']] ?? null;
            $position = $this->position($node, BigDecimal::of((string) ($entry['effectiveQuantity'] ?? $measured[$node['key']] ?? '0')));
            if ($this->ledger !== null) {
                $position = $this->commercial($position, $entry, $sums);
            }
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

    /**
     * Kaufmännische Mengen und Werte einer Position (Phase 5.5.1). Die physisch aufgemessene Menge
     * bleibt sichtbar (measuredQuantity); Fortschritt und Mehrmenge folgen der wirksamen Menge.
     *
     * @param array<string,mixed> $position
     * @param array<string,mixed>|null $entry
     * @param array<string,BigDecimal> $sums
     * @return array<string,mixed>
     */
    private function commercial(array $position, ?array $entry, array &$sums): array
    {
        // Positionen ohne Aufmaß und ohne Entscheidung haben keinen Ledger-Eintrag: vollständige Nullwerte,
        // damit alle Aufrufer (Leistungsverzeichnis, Dialoge, Abschlussprüfung) dieselben Felder vorfinden.
        $entry ??= [
            'normal' => !$position['optional'], 'measuredQuantity' => '0.000', 'effectiveQuantity' => '0.000', 'transferredInQuantity' => '0.000',
            'transferredOutQuantity' => '0.000', 'overrunQuantity' => '0.000', 'recognizedContractQuantity' => '0.000', 'recognizedDeviating' => [],
            'deferredQuantity' => '0.000', 'notChargedQuantity' => '0.000', 'transferPendingQuantity' => '0.000', 'unclarifiedQuantity' => '0.000',
            'decidedQuantity' => '0.000', 'openQuantity' => (string) $position['openQuantity'], 'omittedQuantity' => '0.000',
            'remainingQuantity' => (string) $position['openQuantity'], 'decisions' => [], 'shortfall' => null, 'alternativeCommissioned' => false,
            'alternativeDecisionId' => null, 'conflicts' => [], 'transferIn' => [], 'history' => [],
        ];
        $price = (string) $position['unitPrice'];
        $zero = BigDecimal::zero();
        $q = static fn (string $key): BigDecimal => BigDecimal::of((string) ($entry[$key] ?? '0'));
        $deviating = $zero;
        foreach ($entry['recognizedDeviating'] ?? [] as $part) {
            $deviating = $deviating->plus($this->money(BigDecimal::of($part['quantity']), $part['unitPrice']));
        }
        $values = [
            'recognized' => BigDecimal::of($this->money($q('recognizedContractQuantity'), $price)),
            'deviating' => $deviating,
            'unclarified' => BigDecimal::of($this->money($q('unclarifiedQuantity'), $price)),
            'deferred' => BigDecimal::of($this->money($q('deferredQuantity'), $price)),
            'transferPending' => BigDecimal::of($this->money($q('transferPendingQuantity'), $price)),
            'notCharged' => BigDecimal::of($this->money($q('notChargedQuantity'), $price)),
            'omitted' => BigDecimal::of($this->money($q('omittedQuantity'), $price)),
            'optionalForecast' => $zero,
        ];
        if ($position['optional']) {
            // Bedarf: nach Aufmaß; Alternative: nur nach bestätigter Beauftragung (D7).
            $counted = ($position['effectiveType'] ?? '') === 'bedarf' || ($entry['alternativeCommissioned'] ?? false);
            $values = array_map(static fn (): BigDecimal => $zero, $values);
            $values['optionalForecast'] = $counted ? BigDecimal::of($position['measuredValue']) : $zero;
        }
        foreach ($values as $key => $value) {
            $sums[$key] = $sums[$key]->plus($value);
        }
        $flags = [];
        if (!$position['optional']) {
            if ($q('unclarifiedQuantity')->isPositive()) $flags[] = 'overrun_unclarified';
            if ($q('deferredQuantity')->isPositive()) $flags[] = 'overrun_deferred';
            if ($q('recognizedContractQuantity')->isPositive() || $deviating->isPositive()) $flags[] = 'overrun_recognized';
            if ($q('notChargedQuantity')->isPositive()) $flags[] = 'overrun_not_charged';
            if ($q('transferPendingQuantity')->isPositive()) $flags[] = 'transfer_pending';
            if ($q('transferredOutQuantity')->isPositive() || $q('transferredInQuantity')->isPositive()) $flags[] = 'transfer_linked';
            $shortfall = $entry['shortfall'] ?? null;
            if ($shortfall !== null && $shortfall['decision'] === 'pending') $flags[] = 'shortfall_pending';
            elseif ($shortfall !== null) $flags[] = 'shortfall';
            if ($shortfall === null && BigDecimal::of($position['openQuantity'])->isPositive()) $flags[] = 'open_undecided';
            if (($entry['conflicts'] ?? []) !== []) $flags[] = 'conflict';
        } elseif (($position['effectiveType'] ?? '') === 'alternative' && BigDecimal::of($position['measuredQuantity'])->isPositive() && !($entry['alternativeCommissioned'] ?? false)) {
            $flags[] = 'alternative_unconfirmed';
        }
        $position['measuredQuantity'] = $entry['measuredQuantity'];
        $position['commercial'] = $entry + [
            'recognizedValue' => Decimal::money($values['recognized']->plus($values['deviating'])),
            'unclarifiedValue' => Decimal::money($values['unclarified']),
            'deferredValue' => Decimal::money($values['deferred']),
            'transferPendingValue' => Decimal::money($values['transferPending']),
            'notChargedValue' => Decimal::money($values['notCharged']),
            'omittedValue' => Decimal::money($values['omitted']),
            'flags' => $flags,
        ];
        return $position;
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
