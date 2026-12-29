<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Billing\PositionBillingState;
use App\Domain\Calculation\Decimal;
use App\Domain\Order\OrderValidationException;
use App\Domain\Order\QuantityLedger;
use App\Infrastructure\Persistence\PositionBillingRepository;
use App\Support\Uuid;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Abrechnung von Vertragspositionen aus Aufmaßen bzw. nach Vertrag (Phase 5.5.2).
 *
 * Baut den Abrechnungsstand eines Auftrags (PositionBillingState) aus Aufmaßen, Mengenentscheidungen,
 * Belegzeilen und Anteilen auf, liefert die Daten des Dialogs „Leistungen abrechnen“ und erzeugt bzw.
 * prüft Positionszeilen samt Aufmaßanteilen, Beträgen (kumulative Rundung, D10) und Nachlasszeilen je
 * Quelle. Rechte, Transaktionen und Belegstatus verantwortet BillingService.
 */
final class PositionBillingService
{
    public function __construct(
        private MeasurementService $measurements,
        private PositionBillingRepository $repository,
    ) {
    }

    /**
     * Abrechnungsstand eines Auftrags.
     *
     * @param array<string,mixed> $actor
     * @param list<array<string,mixed>> $extra zusätzliche (noch nicht abgeschlossene) Aufmaßzeilen
     * @return array<string,mixed>
     */
    public function context(string $orderId, ?array $actor, array $extra = []): array
    {
        $basis = $this->measurements->billingBasis($orderId, $actor, $extra);
        $lines = $this->repository->lines($orderId);
        $adjustments = [];
        $sourceLabels = [];
        foreach ($basis['sources'] as $source) {
            $adjustments[$source['type'] . ':' . $source['id']] = $source['adjustment'];
            $sourceLabels[$source['type'] . ':' . $source['id']] = (string) $source['label'];
        }
        $state = new PositionBillingState($basis['positions'], $basis['ledger'], $basis['contributions'], $lines, $this->repository->shares($orderId), $adjustments);
        return $basis + ['state' => $state, 'lines' => $lines, 'sourceLabels' => $sourceLabels, 'titles' => $this->titles($basis['sources']),
            'measurementRows' => $this->repository->measurements($orderId)];
    }

    /**
     * Kennzahlen des Auftrags (Kacheln, Handlungsbedarf, Abrechnungsreiter).
     *
     * @param array<string,mixed> $actor
     * @param array<string,mixed>|null $context bereits geladener context($orderId, $actor) ohne Zusatzzeilen
     * @return array<string,mixed>
     */
    public function summary(string $orderId, array $actor, ?array $context = null): array
    {
        $context ??= $this->context($orderId, $actor);
        $positions = [];
        foreach ($context['state']->positions() as $key => $entry) {
            $positions[$key] = ['billed' => self::quantity($entry['billed']), 'reserved' => self::quantity($entry['reserved']),
                'available' => $entry['byContract'] ? '0.000' : self::quantity($entry['available']), 'overbilled' => self::quantity($entry['overbilled'])];
        }
        $quantities = null;
        try {
            // Gleiche Kennzahlen wie Auftragsübersicht und Leistungsverzeichnis (kaufmännische Sicht).
            // Aus der bereits geladenen Grundlage (gleiche Berechnung, ohne erneutes Laden).
            $result = $this->measurements->commercialProgress($context, $actor);
            $progress = $result['totals'] ?? [];
            $quantities = $result['quantityFlags'] ?? null;
        } catch (\Throwable) {
            $progress = [];
        }
        return $context['state']->totals() + ['measurements' => $this->measurementStates($context), 'positions' => $positions, 'progress' => $progress,
            'quantities' => $quantities];
    }

    /**
     * Offene Restmengen ohne Mindermengenentscheidung (Phase 5.6, Schlussrechnung): Positionen mit noch nicht
     * ausgeführter Vertragsmenge, ohne Entscheidung oder mit zurückgestellter Entscheidung – gleiche Grundlage wie
     * die Abschlussprüfung (Kennzeichen „open_undecided“ bzw. „shortfall_pending“). Nur Anzeige; entschieden wird
     * ausschließlich über die bestehende Mindermengenentscheidung.
     *
     * @param array<string,mixed> $actor
     * @return array{count:int,value:string,positions:list<array<string,mixed>>}
     */
    public function remainders(string $orderId, array $actor): array
    {
        $state = $this->measurements->quantityState($orderId, $actor);
        $positions = [];
        $value = BigDecimal::zero();
        foreach ($state['progress']['positions'] as $key => $position) {
            $flags = $position['commercial']['flags'] ?? [];
            $pending = in_array('shortfall_pending', $flags, true);
            if (!in_array('open_undecided', $flags, true) && !$pending) {
                continue;
            }
            $open = BigDecimal::of((string) $position['openQuantity']);
            if (!$open->isPositive()) {
                continue;
            }
            $amount = $open->multipliedBy((string) $position['unitPrice'])->toScale(Decimal::MONEY_SCALE, RoundingMode::HalfUp);
            $value = $value->plus($amount);
            $positions[] = [
                'key' => (string) $key, 'number' => $position['number'], 'shortText' => $position['shortText'], 'unit' => $position['unit'],
                'unitPrice' => $position['unitPrice'], 'agreedQuantity' => $position['agreedQuantity'],
                'measuredQuantity' => (string) ($position['commercial']['effectiveQuantity'] ?? $position['measuredQuantity']),
                'openQuantity' => self::quantity($open), 'value' => Decimal::money($amount), 'pending' => $pending,
                'token' => QuantityLedger::token($state['ledger'][$key] ?? null, $state['lastMeasurementId']),
            ];
        }
        return ['count' => count($positions), 'value' => Decimal::money($value), 'positions' => $positions];
    }

    /**
     * Daten des Dialogs „Leistungen abrechnen“: Aufmaße mit Beiträgen, Positionen mit Preisgrundlagen,
     * nicht abrechenbare Mengen mit Grund, Quellen mit Nachlass sowie Hinweise.
     *
     * @param array<string,mixed> $context
     * @param list<array<string,mixed>> $draftLines Positionszeilen des Zielentwurfs (bereits übernommen)
     * @return array<string,mixed>
     */
    public function overview(array $context, array $draftLines = []): array
    {
        /** @var PositionBillingState $state */
        $state = $context['state'];
        $inDraft = $this->draftUsage($draftLines);
        $pots = [];
        foreach ($state->pots() as $potKey => $pot) {
            if (!$pot['capacity']->isPositive() && PositionBillingState::consumed($pot)->isZero()) {
                continue;
            }
            $pots[$potKey] = [
                'id' => $potKey, 'key' => $pot['key'], 'decisionId' => $pot['decisionId'], 'unitPrice' => $pot['unitPrice'],
                'label' => $this->potLabel($pot), 'byContract' => $pot['byContract'], 'discountable' => $pot['discountable'], 'sourceKey' => $pot['sourceKey'],
                'capacity' => self::quantity($pot['capacity']), 'reserved' => self::quantity($pot['reserved']), 'billed' => self::quantity($pot['billed']),
                'waived' => self::quantity($pot['waived']), 'available' => self::quantity($state->potAvailable($potKey)),
                'consumedQuantity' => self::quantity(PositionBillingState::consumed($pot)), 'consumedAmount' => Decimal::money(PositionBillingState::consumedAmount($pot)),
                'inDraft' => self::quantity($inDraft['pots'][$potKey] ?? BigDecimal::zero()),
                'overbilled' => self::quantity(self::max(PositionBillingState::consumed($pot)->minus($pot['capacity']), BigDecimal::zero())),
            ];
        }
        $segments = [];
        foreach ($state->segments() as $id => $segment) {
            $price = $segment['pot'] !== null ? (string) ($state->pot($segment['pot'])['unitPrice'] ?? '0') : (string) ($context['positions'][$segment['key']]['unitPrice'] ?? '0');
            $segments[] = [
                'id' => $id, 'rootId' => $segment['rootId'], 'key' => $segment['key'], 'pot' => $segment['pot'], 'reason' => $segment['reason'],
                'reasonLabel' => $segment['reason'] !== null ? PositionBillingState::REASON_LABELS[$segment['reason']] : null,
                'unitPrice' => $price, 'quantity' => self::quantity($segment['quantity']), 'reserved' => self::quantity($segment['reserved']),
                'billed' => self::quantity($segment['billed']), 'waived' => self::quantity($segment['waived']), 'available' => self::quantity($state->segmentAvailable($id)),
                'inDraft' => self::quantity($inDraft['segments'][$id] ?? BigDecimal::zero()),
                // Vertragsmenge und anerkannte Mehrmenge getrennt (Verbrauch belastet zuerst die Vertragsmenge).
                'withinQuantity' => self::quantity($segment['withinQuantity']),
                'withinAvailable' => self::quantity(self::max($segment['withinQuantity']->minus($segment['quantity']->minus($state->segmentAvailable($id))), BigDecimal::zero())),
            ];
        }
        $positions = [];
        $drafts = $this->repository->draftMeasurementKeys((string) $context['order']['id']);
        $billingState = $state->positions();
        $measuredKeys = [];
        foreach ($state->segments() as $segment) {
            $measuredKeys[$segment['key']] = true;
        }
        foreach ($context['positions'] as $key => $position) {
            $entry = $context['ledger'][$key] ?? null;
            $own = array_values(array_filter($pots, static fn (array $pot): bool => $pot['key'] === $key));
            $unclarified = BigDecimal::of((string) ($entry['unclarifiedQuantity'] ?? '0'))->plus((string) ($entry['deferredQuantity'] ?? '0'));
            if ($own === [] && !$unclarified->isPositive()) {
                continue;
            }
            $sourceKey = $position['sourceType'] . ':' . $position['sourceId'];
            $positions[] = [
                'key' => $key, 'number' => $position['number'], 'shortText' => $position['shortText'], 'unit' => $position['unit'],
                'unitPrice' => $position['unitPrice'], 'effectiveType' => $position['effectiveType'], 'agreedQuantity' => $position['agreedQuantity'],
                'measuredQuantity' => (string) ($entry['effectiveQuantity'] ?? '0.000'),
                'remainingQuantity' => (string) ($entry['remainingQuantity'] ?? $position['agreedQuantity']),
                'measured' => isset($measuredKeys[$key]),
                'sourceKey' => $sourceKey, 'sourceLabel' => $context['sourceLabels'][$sourceKey] ?? '', 'titles' => $context['titles'][$key] ?? [],
                'pots' => array_column($own, 'id'),
                'unclarifiedQuantity' => self::quantity($unclarified),
                'unclarifiedValue' => Decimal::money($unclarified->multipliedBy($position['unitPrice'])->toScale(Decimal::MONEY_SCALE, RoundingMode::HalfUp)),
                'draftMeasurements' => $drafts[$key] ?? 0,
                'overbilled' => self::quantity($billingState[$key]['overbilled'] ?? BigDecimal::zero()),
            ];
        }
        $sources = [];
        foreach ($context['sources'] as $source) {
            $sourceKey = $source['type'] . ':' . $source['id'];
            $subtotal = BigDecimal::of($source['adjustment']['subtotal'] ?: '0');
            $signed = BigDecimal::of($source['adjustment']['signed'] ?: '0');
            $effective = BigDecimal::zero();
            $discount = BigDecimal::zero();
            foreach ($context['lines'] as $line) {
                if (!in_array($line['status'], ['prepared', 'booked'], true)) {
                    continue;
                }
                if ($line['line_kind'] === 'amount_correction' && $line['source_key'] === $sourceKey) {
                    $discount = $discount->plus((string) $line['amount']);
                }
            }
            foreach ($state->pots() as $pot) {
                if ($pot['discountable'] && $pot['sourceKey'] === $sourceKey) {
                    $effective = $effective->plus(PositionBillingState::consumedAmount($pot));
                }
            }
            $sources[] = ['key' => $sourceKey, 'label' => $source['label'], 'adjustmentLabel' => (string) $source['adjustment']['label'],
                'subtotal' => (string) $subtotal, 'signed' => (string) $signed, 'effective' => Decimal::money($effective), 'discount' => Decimal::money($discount)];
        }
        return [
            'measurements' => $this->measurementStates($context),
            'pots' => array_values($pots), 'segments' => $segments, 'positions' => $positions, 'sources' => $sources,
            'totals' => $state->totals(),
        ];
    }

    /**
     * Positionszeilen aus einer Auswahl erzeugen bzw. in die Zeilen eines Entwurfs einfügen. Gleiche
     * Preisgrundlage = eine Zeile (Anteile bleiben je Aufmaßbeitrag erhalten).
     *
     * @param array<string,mixed> $context
     * @param list<mixed> $items [{segment, quantity}] (nach Aufmaß) bzw. [{pot, quantity, basis: contract}] (nach Vertrag)
     * @param list<array<string,mixed>> $draftLines vorhandene Positionszeilen des Entwurfs (Arbeitsform)
     * @return list<array<string,mixed>> Positionszeilen (Arbeitsform) nach der Übernahme
     */
    public function take(array $context, array $items, array $draftLines, bool $contractConfirmed): array
    {
        /** @var PositionBillingState $state */
        $state = $context['state'];
        $segments = $state->segments();
        $usage = $this->draftUsage($draftLines);
        $byPot = [];
        foreach ($draftLines as $index => $line) {
            $byPot[$line['pot']] ??= $index;
        }
        $added = false;
        foreach ($items as $index => $item) {
            $label = 'Auswahl ' . ($index + 1);
            if (!is_array($item)) {
                throw new OrderValidationException([$label . ' ist ungültig.']);
            }
            $quantity = self::parseQuantity($item['quantity'] ?? null, $label);
            if ($quantity === null) {
                continue;
            }
            if (($item['basis'] ?? 'measured') === 'contract') {
                $potKey = (string) ($item['pot'] ?? '');
                $pot = $state->pot($potKey);
                if ($pot === null || !$pot['byContract']) {
                    throw new OrderValidationException([$label . ': Diese Position kann nicht nach Vertrag abgerechnet werden. Nach Vertrag sind nur Positionen ohne abgeschlossenes Aufmaß abrechenbar.']);
                }
                if (!$contractConfirmed) {
                    throw new OrderValidationException(['Bitte bestätigen, dass die nach Vertrag gewählten Leistungen erbracht sind.']);
                }
                $this->assertRoom($state, $potKey, $quantity, $usage['pots'][$potKey] ?? BigDecimal::zero());
                $usage['pots'][$potKey] = ($usage['pots'][$potKey] ?? BigDecimal::zero())->plus($quantity);
                $draftLines = $this->addToLine($draftLines, $byPot, $potKey, 'contract', $quantity, null, $context);
                $added = true;
                continue;
            }
            $segmentId = (string) ($item['segment'] ?? '');
            $segment = $segments[$segmentId] ?? null;
            if ($segment === null || $segment['pot'] === null) {
                throw new OrderValidationException([$label . ': Die Leistung ist nicht (mehr) abrechenbar. Bitte die Auswahl neu laden.']);
            }
            $free = $state->segmentAvailable($segmentId)->minus($usage['segments'][$segmentId] ?? BigDecimal::zero());
            if ($quantity->isGreaterThan($free)) {
                throw new OrderValidationException([$this->positionLabel($context, $segment['key']) . ': aus diesem Aufmaß noch abrechenbar ' . self::format($free)
                    . ', angefordert ' . self::format($quantity) . '. Bereits reservierte oder abgerechnete Mengen werden nicht erneut abgerechnet.']);
            }
            $this->assertRoom($state, $segment['pot'], $quantity, $usage['pots'][$segment['pot']] ?? BigDecimal::zero());
            $usage['pots'][$segment['pot']] = ($usage['pots'][$segment['pot']] ?? BigDecimal::zero())->plus($quantity);
            $usage['segments'][$segmentId] = ($usage['segments'][$segmentId] ?? BigDecimal::zero())->plus($quantity);
            $draftLines = $this->addToLine($draftLines, $byPot, $segment['pot'], 'measured', $quantity, $segment, $context);
            $added = true;
        }
        if (!$added) {
            throw new OrderValidationException(['Bitte mindestens eine Leistung mit einer Menge größer als 0 auswählen.']);
        }
        return $draftLines;
    }

    /**
     * Menge einer übernommenen Zeile im Editor ändern: Anteile kürzen (jüngste zuerst) bzw. aus weiteren
     * verfügbaren Beiträgen derselben Preisgrundlage ergänzen (älteste zuerst). Prüft die Verfügbarkeit.
     *
     * @param array<string,mixed> $context
     * @param array<string,mixed> $line Arbeitsform
     * @param list<array<string,mixed>> $others übrige Positionszeilen desselben Entwurfs
     * @return array<string,mixed>
     */
    public function resize(array $context, array $line, BigDecimal $quantity, array $others): array
    {
        /** @var PositionBillingState $state */
        $state = $context['state'];
        $usage = $this->draftUsage($others);
        $this->assertRoom($state, $line['pot'], $quantity, $usage['pots'][$line['pot']] ?? BigDecimal::zero());
        $line['quantity'] = $quantity;
        if ($line['basis'] !== 'measured') {
            return $line;
        }
        $current = BigDecimal::zero();
        foreach ($line['shares'] as $share) {
            $current = $current->plus($share);
        }
        if ($quantity->isLessThan($current)) {
            $excess = $current->minus($quantity);
            foreach (array_reverse(array_keys($line['shares'])) as $segmentId) {
                $cut = self::min($excess, $line['shares'][$segmentId]);
                $line['shares'][$segmentId] = $line['shares'][$segmentId]->minus($cut);
                if ($line['shares'][$segmentId]->isZero()) {
                    unset($line['shares'][$segmentId]);
                }
                $excess = $excess->minus($cut);
                if ($excess->isZero()) {
                    break;
                }
            }
            return $line;
        }
        $missing = $quantity->minus($current);
        foreach ($this->potSegments($state, $line['pot']) as $segmentId) {
            if (!$missing->isPositive()) {
                break;
            }
            $free = $state->segmentAvailable($segmentId)->minus($usage['segments'][$segmentId] ?? BigDecimal::zero())->minus($line['shares'][$segmentId] ?? BigDecimal::zero());
            $part = self::min($missing, $free);
            if ($part->isPositive()) {
                $line['shares'][$segmentId] = ($line['shares'][$segmentId] ?? BigDecimal::zero())->plus($part);
                $missing = $missing->minus($part);
            }
        }
        if ($missing->isPositive()) {
            throw new OrderValidationException([$this->positionLabel($context, $line['key']) . ': Für die Menge ' . self::format($quantity) . ' fehlen aufgemessene, noch nicht abgerechnete Leistungen ('
                . self::format($missing) . '). Bitte die Menge verringern.']);
        }
        return $line;
    }

    /**
     * Beträge (kumulative Rundung je Preisgrundlage, D10) und Nachlasszeilen je Quelle für die
     * Positionszeilen eines Entwurfs; Ergebnis als billing_lines-Zeilen samt Anteilen.
     *
     * @param array<string,mixed> $context
     * @param list<array<string,mixed>> $lines Arbeitsform
     * @return array{lines:list<array<string,mixed>>,shares:list<array<string,mixed>>}
     */
    public function rows(array $context, array $lines, string $billingId, string $orderId, int $sortStart, string $now): array
    {
        /** @var PositionBillingState $state */
        $state = $context['state'];
        $pending = [];
        $bySource = [];
        $rows = [];
        $shares = [];
        $sort = $sortStart;
        foreach ($lines as $line) {
            $pot = $state->pot($line['pot']);
            if ($pot === null) {
                throw new OrderValidationException([$this->positionLabel($context, $line['key']) . ': Die Preisgrundlage ist nicht mehr wirksam (z. B. geänderte Mehrmengenentscheidung). Bitte die Zeile entfernen und neu übernehmen.']);
            }
            $amount = $state->amount($line['pot'], $line['quantity'], $pending[$line['pot']] ?? null);
            $pending[$line['pot']] = ['quantity' => ($pending[$line['pot']]['quantity'] ?? BigDecimal::zero())->plus($line['quantity']),
                'amount' => ($pending[$line['pot']]['amount'] ?? BigDecimal::zero())->plus($amount)];
            if ($pot['discountable']) {
                $bySource[$pot['sourceKey']] = ($bySource[$pot['sourceKey']] ?? BigDecimal::zero())->plus($amount);
            }
            [$type, $sourceId, $nodeId] = explode(':', (string) $pot['key'], 3);
            $id = Uuid::v4();
            $rows[] = ['id' => $id, 'billing_id' => $billingId, 'sort_order' => ++$sort, 'order_id' => $orderId, 'line_kind' => 'position',
                'target_source_type' => $type, 'target_source_id' => $sourceId, 'target_node_id' => $nodeId,
                'quantity_decision_id' => $pot['decisionId'], 'pricing_basis' => $line['basis'],
                'description' => $line['description'], 'quantity' => self::quantity($line['quantity']), 'unit' => $pot['unit'], 'unit_price' => $pot['unitPrice'],
                'line_total' => Decimal::money($amount), 'effect' => 'billed', 'created_at' => $now];
            foreach ($line['shares'] as $segmentId => $quantity) {
                if (!$quantity->isPositive()) {
                    continue;
                }
                [$root, $key] = explode('|', (string) $segmentId, 3);
                [$shareType, $shareSource, $shareNode] = explode(':', $key, 3);
                $shares[] = ['id' => Uuid::v4(), 'billing_line_id' => $id, 'release_id' => null, 'order_id' => $orderId, 'measurement_id' => $root,
                    'source_type' => $shareType, 'source_id' => $shareSource, 'node_id' => $shareNode, 'quantity' => self::quantity($quantity), 'created_at' => $now];
            }
        }
        foreach ($bySource as $sourceKey => $value) {
            $discount = $state->discount($sourceKey, $value);
            if ($discount->isZero()) {
                continue;
            }
            [$type, $sourceId] = explode(':', $sourceKey, 2);
            $label = $state->sourceLabel($sourceKey) !== '' ? $state->sourceLabel($sourceKey) : ($discount->isNegative() ? 'Nachlass' : 'Aufschlag');
            $rows[] = ['id' => Uuid::v4(), 'billing_id' => $billingId, 'sort_order' => ++$sort, 'order_id' => $orderId, 'line_kind' => 'amount_correction',
                'target_source_type' => $type, 'target_source_id' => $sourceId, 'target_node_id' => null, 'quantity_decision_id' => null, 'pricing_basis' => null,
                'description' => $label . ' – ' . ($context['sourceLabels'][$sourceKey] ?? ''), 'quantity' => null, 'unit' => '', 'unit_price' => null,
                'line_total' => Decimal::money($discount), 'effect' => 'billed', 'created_at' => $now];
        }
        return ['lines' => $rows, 'shares' => $shares];
    }

    /**
     * Gespeicherte Positionszeilen eines Entwurfs in die Arbeitsform überführen.
     *
     * @param list<array<string,mixed>> $lines billing_lines-Zeilen
     * @param array<string,list<array<string,mixed>>> $shares Anteile je Zeile
     * @return list<array<string,mixed>>
     */
    public function workingLines(array $lines, array $shares): array
    {
        $result = [];
        foreach ($lines as $line) {
            if ($line['line_kind'] !== 'position' || ($line['effect'] ?? 'billed') !== 'billed') {
                continue;
            }
            $key = $line['target_source_type'] . ':' . $line['target_source_id'] . ':' . $line['target_node_id'];
            $pot = $key . ($line['quantity_decision_id'] !== null ? '#d:' . $line['quantity_decision_id'] : '#contract');
            $own = [];
            foreach ($shares[(string) $line['id']] ?? [] as $share) {
                $segmentId = $share['root_id'] . '|' . $share['key'] . '|' . $pot;
                $own[$segmentId] = ($own[$segmentId] ?? BigDecimal::zero())->plus((string) $share['quantity']);
            }
            $result[] = ['lineId' => (string) $line['id'], 'key' => $key, 'pot' => $pot, 'basis' => (string) ($line['pricing_basis'] ?? 'measured'),
                'quantity' => BigDecimal::of((string) $line['quantity']), 'shares' => $own, 'description' => (string) $line['description'],
                'lineTotal' => (string) $line['line_total']];
        }
        return $result;
    }

    /**
     * Prüfung beim Vorbereiten bzw. Anzeige im Editor: Mengen je Preisgrundlage und je Aufmaßbeitrag
     * gegen die aktuelle Verfügbarkeit (ohne den Entwurf selbst).
     *
     * @param array<string,mixed> $context
     * @param list<array<string,mixed>> $lines Arbeitsform
     * @return list<array{key:string,pot:string,message:string,available:string}>
     */
    public function conflicts(array $context, array $lines): array
    {
        /** @var PositionBillingState $state */
        $state = $context['state'];
        $usage = $this->draftUsage($lines);
        $result = [];
        foreach ($usage['pots'] as $potKey => $quantity) {
            $pot = $state->pot($potKey);
            $available = $state->potAvailable($potKey);
            if ($pot === null || $quantity->isGreaterThan($available)) {
                $key = $pot['key'] ?? explode('#', $potKey)[0];
                // Art (Phase 5.5.4, 13.1): kürzen, solange noch Menge verfügbar ist; sonst nicht mehr verfügbar.
                $result[] = ['key' => $key, 'pot' => $potKey, 'available' => self::quantity($available),
                    'type' => $pot !== null && $available->isPositive() ? 'shorten' : 'unavailable',
                    'message' => $this->positionLabel($context, $key) . ': verfügbar inzwischen ' . self::format($available) . ' ' . ($pot['unit'] ?? '')
                        . ' statt ' . self::format($quantity) . ' ' . ($pot['unit'] ?? '') . '.'];
            }
        }
        foreach ($usage['segments'] as $segmentId => $quantity) {
            $available = $state->segmentAvailable($segmentId);
            if ($quantity->isGreaterThan($available)) {
                $key = explode('|', $segmentId)[1] ?? '';
                // Aufmaßanteil anderweitig gebunden: Zuordnung neu übernehmen (Anteile werden dabei neu ermittelt).
                $result[] = ['key' => $key, 'pot' => (string) (explode('|', $segmentId)[2] ?? ''), 'available' => self::quantity($available), 'type' => 'missing',
                    'message' => $this->positionLabel($context, $key) . ': Ein Aufmaßanteil ist inzwischen anderweitig reserviert oder abgerechnet.'];
            }
        }
        return $result;
    }

    /**
     * Herkunft einer Positionszeile für Editor und Leistungsnachweis.
     *
     * @param array<string,mixed> $context
     * @param array<string,mixed> $line billing_lines-Zeile
     * @param list<array<string,mixed>> $shares Anteile der Zeile
     * @return array<string,mixed>
     */
    public function origin(array $context, array $line, array $shares): array
    {
        $key = $line['target_source_type'] . ':' . $line['target_source_id'] . ':' . $line['target_node_id'];
        $position = $context['positions'][$key] ?? null;
        $sourceKey = $line['target_source_type'] . ':' . $line['target_source_id'];
        $pot = $context['state']->pot($key . ($line['quantity_decision_id'] !== null ? '#d:' . $line['quantity_decision_id'] : '#contract'));
        $decision = null;
        foreach ($context['ledger'][$key]['decisions'] ?? [] as $entry) {
            if ($entry['id'] === $line['quantity_decision_id']) {
                $decision = ['label' => $entry['label'], 'reason' => $entry['reason'], 'unitPrice' => $entry['unitPrice']];
            }
        }
        $measurements = [];
        $potKey = $key . ($line['quantity_decision_id'] !== null ? '#d:' . $line['quantity_decision_id'] : '#contract');
        $segments = $context['state']->segments();
        foreach ($shares as $share) {
            // Herkunft getrennt nach Vertragsmenge und Mehrmenge (Verbrauch belastet zuerst die Vertragsmenge).
            $quantity = BigDecimal::of((string) $share['quantity']);
            $segment = $segments[$share['root_id'] . '|' . $share['key'] . '|' . $potKey] ?? null;
            $within = $line['quantity_decision_id'] !== null || $segment === null ? BigDecimal::zero() : self::min($quantity, $segment['withinQuantity']);
            $measurements[] = ['id' => $share['root_id'], 'number' => $share['measurement_number'], 'title' => $share['measurement_title'],
                'date' => $share['measurement_date'], 'quantity' => (string) $share['quantity'], 'transferred' => $share['key'] !== $key,
                'withinQuantity' => self::quantity($within), 'overrunQuantity' => self::quantity($quantity->minus($within))];
        }
        return [
            'key' => $key, 'number' => $position['number'] ?? '', 'shortText' => $position['shortText'] ?? '', 'longText' => $position['longText'] ?? '',
            'unitPrice' => $position['unitPrice'] ?? null, 'sourceKey' => $sourceKey, 'sourceLabel' => $context['sourceLabels'][$sourceKey] ?? '', 'titles' => $context['titles'][$key] ?? [],
            // Reihenfolge im Leistungsverzeichnis (Grundlagen und Titel nacheinander), damit jeder Titel im Editor genau
            // einmal erscheint, auch wenn Leistungen später ergänzt wurden (Phase 5.5.4, Abschnitt 22).
            'lvOrder' => self::lvOrder($context)[$key] ?? PHP_INT_MAX,
            'basis' => $line['pricing_basis'], 'basisLabel' => PositionBillingState::BASIS_LABELS[$line['pricing_basis'] ?? 'measured'] ?? '',
            'potLabel' => $pot !== null ? $this->potLabel($pot) : 'Preisgrundlage nicht mehr wirksam',
            'decision' => $decision, 'measurements' => $measurements, 'missing' => $position === null,
            'unit' => $position['unit'] ?? '', 'agreedQuantity' => $position['agreedQuantity'] ?? null,
            'billed' => $pot !== null ? self::quantity($pot['billed']) : '0.000', 'reserved' => $pot !== null ? self::quantity($pot['reserved']) : '0.000',
            'available' => $pot !== null ? self::quantity($context['state']->potAvailable($key . ($line['quantity_decision_id'] !== null ? '#d:' . $line['quantity_decision_id'] : '#contract'))) : '0.000',
        ];
    }

    /** Abrechnungsstand je Aufmaß (globale Liste und Filter). */
    public const STATE_LABELS = ['not_billed' => 'Nicht abgerechnet', 'partial' => 'Teilweise abgerechnet', 'billed' => 'Abgerechnet',
        'waived' => 'Nicht berechnet', 'settled' => 'Erledigt'];

    /**
     * Abrechnungsstand je abgeschlossenem Aufmaß (Ursprungsaufmaße; Korrekturen erscheinen beim Ursprung).
     *
     * @param array<string,mixed> $context
     * @return list<array<string,mixed>>
     */
    public function measurementStates(array $context): array
    {
        /** @var PositionBillingState $state */
        $state = $context['state'];
        $zero = BigDecimal::zero();
        $roots = [];
        $netTotals = [];
        $parents = [];
        foreach ($context['measurementRows'] as $row) {
            $parents[(string) $row['id']] = $row['correction_of_id'];
        }
        foreach ($context['measurementRows'] as $row) {
            $root = (string) $row['id'];
            $guard = 0;
            while (($parents[$root] ?? null) !== null && $guard++ < 50) {
                $root = (string) $parents[$root];
            }
            $netTotals[$root] = ($netTotals[$root] ?? $zero)->plus((string) ($row['net_total'] ?? '0'));
            if ($root === (string) $row['id']) {
                $roots[$root] = $row;
            }
        }
        $values = [];
        foreach ($state->segments() as $id => $segment) {
            $root = $segment['rootId'];
            $entry = $values[$root] ?? ['billable' => $zero, 'billed' => $zero, 'reserved' => $zero, 'waived' => $zero, 'available' => $zero, 'unclarified' => $zero, 'overbilled' => false,
                'billableValue' => $zero, 'billedValue' => $zero, 'reservedValue' => $zero, 'waivedValue' => $zero, 'availableValue' => $zero, 'unclarifiedValue' => $zero, 'other' => $zero];
            $price = $segment['pot'] !== null ? (string) $state->pot($segment['pot'])['unitPrice'] : (string) ($context['positions'][$segment['key']]['unitPrice'] ?? '0');
            $value = static fn (BigDecimal $quantity): BigDecimal => $quantity->multipliedBy($price)->toScale(Decimal::MONEY_SCALE, RoundingMode::HalfUp);
            if ($segment['pot'] === null) {
                if (in_array($segment['reason'], ['unclarified', 'clarification'], true)) {
                    $entry['unclarified'] = $entry['unclarified']->plus($segment['quantity']);
                    $entry['unclarifiedValue'] = $entry['unclarifiedValue']->plus($value($segment['quantity']));
                } else {
                    $entry['other'] = $entry['other']->plus($value($segment['quantity']));
                }
            } else {
                $available = $state->segmentAvailable($id);
                $entry['billable'] = $entry['billable']->plus($segment['quantity']);
                $entry['billed'] = $entry['billed']->plus($segment['billed']);
                $entry['reserved'] = $entry['reserved']->plus($segment['reserved']);
                $entry['waived'] = $entry['waived']->plus($segment['waived']);
                $entry['waivedValue'] = $entry['waivedValue']->plus($value($segment['waived']));
                $entry['available'] = $entry['available']->plus($available);
                $entry['billableValue'] = $entry['billableValue']->plus($value($segment['quantity']));
                $entry['billedValue'] = $entry['billedValue']->plus($value($segment['billed']));
                $entry['reservedValue'] = $entry['reservedValue']->plus($value($segment['reserved']));
                $entry['availableValue'] = $entry['availableValue']->plus($value($available));
                $entry['overbilled'] = $entry['overbilled'] || $segment['billed']->plus($segment['reserved'])->plus($segment['waived'])->isGreaterThan($segment['quantity']);
            }
            $values[$root] = $entry;
        }
        $result = [];
        foreach ($roots as $root => $row) {
            $entry = $values[$root] ?? null;
            $billed = $entry['billed'] ?? $zero;
            $billable = $entry['billable'] ?? $zero;
            // Phase 5.5.5: bewusst nicht berechnete Mengen sind erledigt, aber kein Umsatz (BillingStage).
            $waived = $entry['waived'] ?? $zero;
            $done = $billed->plus($waived);
            $stateKey = match (true) {
                !$done->isPositive() => 'not_billed',
                $done->isLessThan($billable) => 'partial',
                $waived->isZero() => 'billed',
                $billed->isZero() => 'waived',
                default => 'settled',
            };
            $hints = [];
            if ($entry !== null && $entry['reserved']->isPositive()) {
                $hints[] = ['key' => 'prepared', 'label' => 'vorbereitet: ' . self::euro($entry['reservedValue'])];
            }
            if ($entry !== null && $entry['unclarified']->isPositive()) {
                $hints[] = ['key' => 'clarification', 'label' => 'Klärung erforderlich: ' . self::euro($entry['unclarifiedValue'])];
            }
            if ($entry !== null && $entry['overbilled']) {
                $hints[] = ['key' => 'overbilled', 'label' => 'Überabrechnung'];
            }
            $result[] = [
                'id' => $root, 'number' => $row['measurement_number'], 'title' => $row['title'], 'date' => $row['measurement_date'],
                'serviceFrom' => $row['service_from'], 'serviceTo' => $row['service_to'], 'sequence' => (int) $row['completion_sequence'],
                'completedAt' => $row['completed_at'],
                'netTotal' => Decimal::money($netTotals[$root] ?? $zero),
                'billableValue' => Decimal::money($entry['billableValue'] ?? $zero),
                'billedValue' => Decimal::money($entry['billedValue'] ?? $zero),
                'reservedValue' => Decimal::money($entry['reservedValue'] ?? $zero),
                'availableValue' => Decimal::money($entry['availableValue'] ?? $zero),
                'unclarifiedValue' => Decimal::money($entry['unclarifiedValue'] ?? $zero),
                'waivedValue' => Decimal::money($entry['waivedValue'] ?? $zero),
                'billingState' => $stateKey,
                'billingStateLabel' => self::STATE_LABELS[$stateKey],
                'hints' => $hints,
                'hasAvailable' => ($entry['available'] ?? $zero)->isPositive(),
            ];
        }
        return $result;
    }

    // -------------------------------------------------------------------------
    // Hilfen
    // -------------------------------------------------------------------------

    /**
     * Arbeitsform: Mengen eines Entwurfs je Preisgrundlage und je Aufmaßbeitrag.
     *
     * @param list<array<string,mixed>> $lines
     * @return array{pots:array<string,BigDecimal>,segments:array<string,BigDecimal>}
     */
    private function draftUsage(array $lines): array
    {
        $pots = [];
        $segments = [];
        foreach ($lines as $line) {
            $pots[$line['pot']] = ($pots[$line['pot']] ?? BigDecimal::zero())->plus($line['quantity']);
            foreach ($line['shares'] as $segmentId => $quantity) {
                $segments[$segmentId] = ($segments[$segmentId] ?? BigDecimal::zero())->plus($quantity);
            }
        }
        return ['pots' => $pots, 'segments' => $segments];
    }

    /**
     * @param list<array<string,mixed>> $lines
     * @param array<string,int> $byPot
     * @param array<string,mixed>|null $segment
     * @param array<string,mixed> $context
     * @return list<array<string,mixed>>
     */
    private function addToLine(array $lines, array &$byPot, string $potKey, string $basis, BigDecimal $quantity, ?array $segment, array $context): array
    {
        $index = $byPot[$potKey] ?? null;
        if ($index !== null && $lines[$index]['basis'] !== $basis) {
            throw new OrderValidationException([$this->positionLabel($context, $lines[$index]['key']) . ': Die Position ist im Entwurf bereits mit einer anderen Abrechnungsgrundlage enthalten.']);
        }
        if ($index === null) {
            $pot = $context['state']->pot($potKey);
            $description = (string) $pot['shortText'];
            if ($pot['decisionId'] !== null) {
                $description .= ' – Mehrmenge zu abweichendem Einheitspreis';
            }
            $lines[] = ['lineId' => null, 'key' => $pot['key'], 'pot' => $potKey, 'basis' => $basis, 'quantity' => BigDecimal::zero(), 'shares' => [], 'description' => $description];
            $index = array_key_last($lines);
            $byPot[$potKey] = $index;
        }
        $lines[$index]['quantity'] = $lines[$index]['quantity']->plus($quantity);
        if ($segment !== null) {
            $lines[$index]['shares'][$segment['id']] = ($lines[$index]['shares'][$segment['id']] ?? BigDecimal::zero())->plus($quantity);
        }
        return $lines;
    }

    private function assertRoom(PositionBillingState $state, string $potKey, BigDecimal $quantity, BigDecimal $alreadyInDraft): void
    {
        $free = $state->potAvailable($potKey)->minus($alreadyInDraft);
        if ($quantity->isGreaterThan($free)) {
            $pot = $state->pot($potKey);
            throw new OrderValidationException(['Pos. ' . ($pot['number'] ?? '') . ' ' . ($pot['shortText'] ?? '') . ': noch abrechenbar ' . self::format(self::max($free, BigDecimal::zero()))
                . ' ' . ($pot['unit'] ?? '') . ', angefordert ' . self::format($quantity) . ' ' . ($pot['unit'] ?? '') . '. Bereits reservierte oder abgerechnete Mengen werden nicht erneut abgerechnet.']);
        }
    }

    /** Beiträge einer Preisgrundlage in Abschlussreihenfolge. @return list<string> */
    private function potSegments(PositionBillingState $state, string $potKey): array
    {
        $result = [];
        foreach ($state->segments() as $id => $segment) {
            if ($segment['pot'] === $potKey) {
                $result[] = $id;
            }
        }
        return $result;
    }

    /** @param array<string,mixed> $pot */
    private function potLabel(array $pot): string
    {
        if ($pot['byContract']) {
            return 'Nach Vertrag (ohne Aufmaß)';
        }
        if ($pot['decisionId'] !== null) {
            return 'Mehrmenge zu ' . number_format((float) $pot['unitPrice'], 2, ',', '.') . ' €';
        }
        return match ($pot['effectiveType']) {
            'bedarf' => 'Bedarfsposition',
            'alternative' => 'Alternative (beauftragt)',
            default => $pot['overrunCapacity']->isPositive() ? 'Vertragspreis (inkl. anerkannter Mehrmenge)' : 'Vertragspreis',
        };
    }

    /** @param array<string,mixed> $context */
    private function positionLabel(array $context, string $key): string
    {
        $position = $context['positions'][$key] ?? null;
        return $position === null ? 'Position' : 'Pos. ' . $position['number'] . ' ' . $position['shortText'];
    }

    /**
     * Titelpfad je Positionsschlüssel (für die Gruppierung in Dialog und Editor).
     *
     * @param list<array<string,mixed>> $sources
     * @return array<string,list<string>>
     */
    /** @param array<string,mixed> $context @return array<string,int> */
    private static function lvOrder(array $context): array
    {
        return array_flip(array_map('strval', array_keys($context['titles'] ?? [])));
    }

    private function titles(array $sources): array
    {
        $result = [];
        $walk = static function (array $nodes, array $path) use (&$walk, &$result): void {
            foreach ($nodes as $node) {
                if (($node['kind'] ?? '') === 'title') {
                    $walk($node['children'], [...$path, trim(($node['number'] !== '' ? $node['number'] . ' ' : '') . $node['name'])]);
                } elseif (($node['kind'] ?? '') === 'position') {
                    $result[(string) $node['key']] = $path;
                }
            }
        };
        foreach ($sources as $source) {
            $walk($source['nodes'], []);
        }
        return $result;
    }

    private static function parseQuantity(mixed $value, string $label): ?BigDecimal
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_scalar($value) || !preg_match('/^\d{1,12}(\.\d{1,3})?$/', trim((string) $value))) {
            throw new OrderValidationException([$label . ': Bitte eine gültige Menge angeben.']);
        }
        $quantity = BigDecimal::of(trim((string) $value));
        return $quantity->isPositive() ? $quantity : null;
    }

    public static function quantity(BigDecimal $value): string
    {
        return (string) $value->toScale(Decimal::QUANTITY_SCALE, RoundingMode::HalfUp);
    }

    private static function format(BigDecimal $value): string
    {
        $text = rtrim(rtrim(number_format((float) (string) $value, 3, ',', '.'), '0'), ',');
        return $text === '' ? '0' : $text;
    }

    private static function euro(BigDecimal $value): string
    {
        return number_format((float) (string) $value, 2, ',', '.') . ' €';
    }

    private static function min(BigDecimal $a, BigDecimal $b): BigDecimal
    {
        return $a->isLessThan($b) ? $a : $b;
    }

    private static function max(BigDecimal $a, BigDecimal $b): BigDecimal
    {
        return $a->isGreaterThan($b) ? $a : $b;
    }
}
