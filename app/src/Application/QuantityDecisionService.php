<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Billing\BillingConflictException;
use App\Domain\Calculation\Decimal;
use App\Domain\Order\OrderValidationException;
use App\Domain\Order\QuantityLedger;
use App\Http\AccessDeniedException;
use App\Infrastructure\Persistence\QuantityDecisionRepository;
use App\Security\RolePermissions;
use App\Support\Clock;
use App\Support\Uuid;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use PDO;
use Throwable;

/**
 * Kaufmännische Mengenentscheidungen (Phase 5.5.1, docs/BILLING_MEASUREMENT_CONCEPT.md 4–5):
 * Mehrmengen anerkennen, zu anderem Preis, über Nachtrag, nicht berechnen oder in Klärung;
 * Mindermengen und Entfall; Beauftragung von Alternativpositionen.
 *
 * Die Mengen kommen ausschließlich aus abgeschlossenen Aufmaßen (MeasurementService) und dem
 * QuantityLedger; dieser Dienst legt nur unveränderliche Entscheidungen an. „Nicht berechnen“
 * bucht über die bestehende Ausbuchung (BillingService), es gibt keine eigene Abrechnungslogik.
 */
final readonly class QuantityDecisionService
{
    private const MAX_BULK = 200;
    private const OVERRUN = ['contract_price', 'deviating_price', 'addendum', 'not_charged', 'pending', 'withdrawn'];
    private const SHORTFALL = ['execute', 'reduced_complete', 'omitted', 'position_omitted', 'pending'];
    private const ALTERNATIVE = ['commissioned', 'withdrawn'];
    /** Entscheidungen ohne Pflichtbegründung (wie Migration 0073). */
    private const WITHOUT_REASON = ['contract_price', 'execute', 'commissioned'];
    public const STALE_MESSAGE = 'Der Mengenstand der Position hat sich zwischenzeitlich geändert (neues Aufmaß oder andere Entscheidung). Es wurde nichts gespeichert. Bitte neu laden und erneut entscheiden.';

    public function __construct(
        private PDO $pdo,
        private QuantityDecisionRepository $decisions,
        private MeasurementService $measurements,
        private BillingService $billing,
        private ModuleService $modules,
        private ?PositionBillingService $positionBilling = null,
    ) {
    }

    /**
     * Schutz bereits reservierter oder abgerechneter Mengen (Phase 5.5.2): Eine Entscheidung darf die
     * abrechenbare Menge einer Position nicht unter ihren Verbrauch senken (z. B. Anerkennung aufheben,
     * Preis ändern, Übertrag lösen). Der Verbrauch ist zuerst über Verwerfen bzw. Korrektur zu klären.
     *
     * @param array<string,mixed> $actor
     * @param array<string,string|int>|null $before
     */
    private function guardConsumption(string $orderId, array $actor, ?array $before): void
    {
        if ($this->positionBilling === null || $before === null) {
            return;
        }
        $after = $this->positionBilling->context($orderId, $actor)['state']->totals();
        if (BigDecimal::of((string) $after['overbilledValue'])->isGreaterThan((string) $before['overbilledValue'])) {
            throw new OrderValidationException(['Die Entscheidung betrifft Mengen, die bereits zur Abrechnung vorbereitet oder abgerechnet sind. '
                . 'Bitte zuerst die vorbereitete Abrechnung verwerfen bzw. die Rechnung korrigieren; danach kann die Entscheidung geändert werden.']);
        }
    }

    /**
     * Mengenstand des Auftrags für die Oberfläche: je Position Ledger, Prüfwert und Bezeichnungen,
     * Summen, Nachträge zur Verknüpfung.
     *
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function overview(string $orderId, array $actor): array
    {
        $this->requireRead($actor);
        $state = $this->measurements->quantityState($orderId, $actor);
        $positions = [];
        foreach ($state['progress']['positions'] as $key => $position) {
            $positions[$key] = [
                'key' => $key, 'number' => $position['number'], 'shortText' => $position['shortText'], 'unit' => $position['unit'],
                'unitPrice' => $position['unitPrice'], 'agreedQuantity' => $position['agreedQuantity'], 'effectiveType' => $position['effectiveType'],
                'sourceType' => $position['sourceType'], 'measuredQuantity' => $position['measuredQuantity'], 'withinQuantity' => $position['withinQuantity'],
                'openQuantity' => $position['openQuantity'], 'overrunQuantity' => $position['overrunQuantity'],
                'commercial' => $position['commercial'] ?? null,
                'token' => QuantityLedger::token($state['ledger'][$key] ?? null, $state['lastMeasurementId']),
            ];
        }
        $addendumPositions = [];
        foreach ($state['positions'] as $key => $position) {
            if ($position['sourceType'] === 'addendum' && ($position['effectiveType'] ?? 'normal') === 'normal') {
                $addendumPositions[] = ['key' => $key, 'sourceId' => $position['sourceId'], 'number' => $position['number'], 'shortText' => $position['shortText'],
                    'unit' => $position['unit'], 'unitPrice' => $position['unitPrice'], 'agreedQuantity' => $position['agreedQuantity']];
            }
        }
        $totals = $state['progress']['totals'];
        return [
            'orderId' => $orderId,
            'canDecide' => $this->canWrite($actor) && $this->modules->isEnabled('billing') && $state['order']['billing_closed_at'] === null,
            'billingClosed' => $state['order']['billing_closed_at'] !== null,
            'moduleEnabled' => $this->modules->isEnabled('billing'),
            'positions' => $positions,
            'totals' => $totals,
            'changeOrders' => $this->decisions->changeOrders($orderId),
            'addendumPositions' => $addendumPositions,
            'labels' => ['overrun' => QuantityLedger::OVERRUN_LABELS, 'shortfall' => QuantityLedger::SHORTFALL_LABELS,
                'alternative' => QuantityLedger::ALTERNATIVE_LABELS, 'transfer' => QuantityLedger::TRANSFER_LABELS, 'conflicts' => QuantityLedger::CONFLICT_LABELS],
        ];
    }

    /**
     * Eine Mengenentscheidung anlegen (oder mit dryRun nur die Auswirkung berechnen).
     *
     * @param array<string,mixed> $input key, kind, decision, quantity, unitPrice, reasonText, agreementReference,
     *        changeOrderId, addendumKey, supersedesId, token, dryRun
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function decide(string $orderId, array $input, array $actor): array
    {
        $this->requireWrite($actor);
        $dryRun = filter_var($input['dryRun'] ?? false, FILTER_VALIDATE_BOOL);
        $result = [];
        $this->transaction(function () use ($orderId, $input, $actor, &$result): void {
            $before = $this->measurements->quantityState($orderId, $actor);
            $billingBefore = $this->positionBilling?->context($orderId, $actor)['state']->totals();
            $id = $this->apply($before, $input, $actor, Clock::now(), true);
            $this->guardConsumption($orderId, $actor, $billingBefore);
            $after = $this->measurements->quantityState($orderId, $actor);
            $result = ['impact' => $this->impact($before, $after, [(string) $input['key']]), 'createdIds' => [$id]];
        }, $dryRun);
        return ['dryRun' => $dryRun] + ($dryRun ? ['impact' => $result['impact']] : $result);
    }

    /**
     * Sammelaktion „Ausgewählte Mehrmengen zum Vertragspreis anerkennen“: je Position die ganze
     * ungeklärte Mehrmenge (Prüfwert je Position).
     *
     * @param array<string,mixed> $input items [{key, token}], dryRun
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function recognizeAll(string $orderId, array $input, array $actor): array
    {
        $this->requireWrite($actor);
        $dryRun = filter_var($input['dryRun'] ?? false, FILTER_VALIDATE_BOOL);
        $items = is_array($input['items'] ?? null) && array_is_list($input['items']) ? $input['items'] : [];
        if ($items === []) {
            throw new OrderValidationException(['Bitte mindestens eine Position mit ungeklärter Mehrmenge auswählen.']);
        }
        if (count($items) > self::MAX_BULK) {
            throw new OrderValidationException(['Es können höchstens ' . self::MAX_BULK . ' Positionen auf einmal entschieden werden.']);
        }
        $result = [];
        $this->transaction(function () use ($orderId, $items, $actor, &$result): void {
            $before = $this->measurements->quantityState($orderId, $actor);
            $state = $before;
            $now = Clock::now();
            $keys = [];
            $rows = [];
            $ids = [];
            foreach ($items as $index => $item) {
                $key = is_array($item) ? trim((string) ($item['key'] ?? '')) : '';
                if ($key === '' || isset($keys[$key])) {
                    throw new OrderValidationException(['Auswahl ' . ($index + 1) . ': Position fehlt oder ist doppelt ausgewählt.']);
                }
                $keys[$key] = true;
                $unclarified = (string) ($state['ledger'][$key]['unclarifiedQuantity'] ?? '0');
                $position = $state['positions'][$key] ?? null;
                if ($position !== null && !BigDecimal::of($unclarified)->isPositive()) {
                    throw new OrderValidationException(['Pos. ' . $position['number'] . ' hat keine ungeklärte Mehrmenge (mehr). Bitte neu laden.']);
                }
                $rows[] = ['key' => $key, 'number' => $position['number'] ?? '', 'shortText' => $position['shortText'] ?? '', 'unit' => $position['unit'] ?? '',
                    'quantity' => $unclarified, 'unitPrice' => $position['unitPrice'] ?? '0',
                    'amount' => Decimal::money(BigDecimal::of($unclarified)->multipliedBy($position['unitPrice'] ?? '0'))];
                $ids[] = $this->apply($state, ['key' => $key, 'kind' => 'overrun', 'decision' => 'contract_price', 'quantity' => $unclarified,
                    'token' => $item['token'] ?? null], $actor, $now, true);
                $state = $this->measurements->quantityState($orderId, $actor);
            }
            $result = ['impact' => $this->impact($before, $state, array_keys($keys)) + ['rows' => $rows], 'createdIds' => $ids];
        }, $dryRun);
        return ['dryRun' => $dryRun] + ($dryRun ? ['impact' => $result['impact']] : $result);
    }

    /**
     * Sammelaktion „Restmengen als entfallen bestätigen“ (Phase 5.6, aus der Schlussrechnung): je Position die
     * ganze offene Restmenge über die bestehende Mindermengenentscheidung – „Rest entfällt“ bei teilweise
     * ausgeführten, „Position entfällt“ bei nicht ausgeführten Positionen. Begründung Pflicht, Prüfwert je
     * Position. Die Entscheidung wird mit der ausdrücklichen Bestätigung sofort wirksam und ist unabhängig von
     * Entwürfen (Vorschau, Entwurf oder dessen Löschung legen nichts fest); sie bleibt über „Wird noch
     * ausgeführt“ jederzeit aufhebbar.
     *
     * @param array<string,mixed> $input items [{key, token}], reasonText, dryRun
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function omitRemaining(string $orderId, array $input, array $actor): array
    {
        $this->requireWrite($actor);
        $dryRun = filter_var($input['dryRun'] ?? false, FILTER_VALIDATE_BOOL);
        $items = is_array($input['items'] ?? null) && array_is_list($input['items']) ? $input['items'] : [];
        if ($items === []) {
            throw new OrderValidationException(['Bitte mindestens eine Position mit offener Restmenge auswählen.']);
        }
        if (count($items) > self::MAX_BULK) {
            throw new OrderValidationException(['Es können höchstens ' . self::MAX_BULK . ' Positionen auf einmal entschieden werden.']);
        }
        $reason = $this->text($input['reasonText'] ?? '', 500);
        if ($reason === '') {
            throw new OrderValidationException(['Bitte begründen, warum die Restmengen entfallen.']);
        }
        $result = [];
        $this->transaction(function () use ($orderId, $items, $reason, $actor, &$result): void {
            $before = $this->measurements->quantityState($orderId, $actor);
            $billingBefore = $this->positionBilling?->context($orderId, $actor)['state']->totals();
            $state = $before;
            $now = Clock::now();
            $keys = [];
            $rows = [];
            $ids = [];
            foreach ($items as $index => $item) {
                $key = is_array($item) ? trim((string) ($item['key'] ?? '')) : '';
                if ($key === '' || isset($keys[$key])) {
                    throw new OrderValidationException(['Auswahl ' . ($index + 1) . ': Position fehlt oder ist doppelt ausgewählt.']);
                }
                $keys[$key] = true;
                $position = $state['positions'][$key] ?? null;
                $entry = $state['ledger'][$key] ?? null;
                // Noch nicht entschiedene Restmenge (offen abzüglich bereits entfallener Menge).
                $open = BigDecimal::of((string) ($entry['remainingQuantity'] ?? $this->positive((string) ($position['agreedQuantity'] ?? '0'))));
                if ($position !== null && !$open->isPositive()) {
                    throw new OrderValidationException(['Pos. ' . $position['number'] . ' hat keine offene Restmenge (mehr). Bitte neu laden.']);
                }
                $measured = BigDecimal::of((string) ($entry['effectiveQuantity'] ?? '0'));
                $decision = $measured->isPositive() ? 'omitted' : 'position_omitted';
                $rows[] = ['key' => $key, 'number' => $position['number'] ?? '', 'shortText' => $position['shortText'] ?? '', 'unit' => $position['unit'] ?? '',
                    'quantity' => $this->quantityText($open), 'decision' => $decision,
                    'amount' => Decimal::money($open->multipliedBy((string) ($position['unitPrice'] ?? '0')))];
                $ids[] = $this->apply($state, ['key' => $key, 'kind' => 'shortfall', 'decision' => $decision, 'quantity' => $this->quantityText($open),
                    'reasonText' => $reason, 'token' => is_array($item) ? ($item['token'] ?? null) : null], $actor, $now, true);
                $state = $this->measurements->quantityState($orderId, $actor);
            }
            $this->guardConsumption($orderId, $actor, $billingBefore);
            $result = ['impact' => $this->impact($before, $state, array_keys($keys)) + ['rows' => $rows], 'createdIds' => $ids];
        }, $dryRun);
        return ['dryRun' => $dryRun] + ($dryRun ? ['impact' => $result['impact']] : $result);
    }

    // -------------------------------------------------------------------------

    /**
     * Prüft und speichert eine Entscheidung im aktuellen Stand; liefert die neue ID.
     *
     * @param array<string,mixed> $state MeasurementService::quantityState
     * @param array<string,mixed> $input
     * @param array<string,mixed> $actor
     */
    private function apply(array $state, array $input, array $actor, string $now, bool $checkToken): string
    {
        if ($state['order']['billing_closed_at'] !== null) {
            throw new OrderValidationException([OrderWorkRules::CLOSED_MESSAGE]);
        }
        $key = trim((string) ($input['key'] ?? ''));
        $position = $state['positions'][$key] ?? throw new OrderValidationException(['Die Position gehört nicht zum verbindlichen Leistungsverzeichnis dieses Auftrags.']);
        $entry = $state['ledger'][$key] ?? null;
        $token = $input['token'] ?? null;
        if ($checkToken && $token !== null && $token !== '' && $token !== QuantityLedger::token($entry, $state['lastMeasurementId'])) {
            throw new BillingConflictException(self::STALE_MESSAGE);
        }
        $kind = (string) ($input['kind'] ?? '');
        $decision = (string) ($input['decision'] ?? '');
        $allowed = match ($kind) {
            'overrun' => self::OVERRUN,
            'shortfall' => self::SHORTFALL,
            'alternative' => self::ALTERNATIVE,
            default => throw new OrderValidationException(['Unbekannte Art der Mengenentscheidung.']),
        };
        if (!in_array($decision, $allowed, true)) {
            throw new OrderValidationException(['Diese Entscheidung ist für die Position nicht möglich.']);
        }
        $reason = $this->text($input['reasonText'] ?? '', 500);
        $reference = $this->text($input['agreementReference'] ?? '', 200);
        if ($reason === '' && !in_array($decision, self::WITHOUT_REASON, true)) {
            throw new OrderValidationException(['Bitte die Entscheidung begründen.']);
        }
        $normal = ($position['effectiveType'] ?? 'normal') === 'normal';
        $supersedes = $this->superseded($input['supersedesId'] ?? null, $key, $kind, $entry);
        $zero = BigDecimal::zero();
        $quantity = null;
        $unitPrice = null;
        $extra = [];
        if ($kind === 'overrun') {
            if (!$normal) {
                throw new OrderValidationException(['Bedarfs- und Alternativpositionen haben keine Mehrmenge. Bitte stattdessen die Beauftragung bestätigen.']);
            }
            if ($supersedes !== null && $supersedes['decision'] === 'not_charged') {
                throw new OrderValidationException(['Diese Mehrmenge wurde über eine Ausbuchung nicht berechnet. Bitte die Ausbuchung aufheben; die Menge ist danach wieder ungeklärt.']);
            }
            $available = BigDecimal::of((string) ($entry['unclarifiedQuantity'] ?? '0'));
            if ($supersedes !== null) {
                foreach ($entry['decisions'] ?? [] as $active) {
                    // Abgelehnte Überträge zählen bereits als ungeklärt (Ledger) und werden nicht doppelt frei.
                    if ($active['id'] === $supersedes['id'] && $active['transferStatus'] !== 'rejected') {
                        $available = $available->plus($active['effectiveQuantity']);
                    }
                }
            }
            if ($decision === 'withdrawn') {
                if ($supersedes === null) {
                    throw new OrderValidationException(['Bitte die Entscheidung wählen, die aufgehoben werden soll.']);
                }
            } else {
                $quantity = $this->quantity($input['quantity'] ?? '');
                if ($quantity->isGreaterThan($available)) {
                    throw new OrderValidationException(['Die Menge übersteigt die noch nicht entschiedene Mehrmenge von ' . $this->format($available) . ' ' . $position['unit']
                        . '. Jede Entscheidung gilt nur für ihre Menge; bitte die Menge verringern.']);
                }
            }
            if ($decision === 'deviating_price') {
                $unitPrice = $this->price($input['unitPrice'] ?? '');
            }
            if ($decision === 'addendum') {
                $extra = $this->transferTarget($input, $state, (string) $state['order']['id']);
            }
        } elseif ($kind === 'shortfall') {
            if (!$normal) {
                throw new OrderValidationException(['Für Bedarfs- und Alternativpositionen gibt es keine Mindermenge.']);
            }
            $supersedes ??= $this->activeShortfall($entry);
            $open = BigDecimal::of((string) ($entry['openQuantity'] ?? $this->positive($position['agreedQuantity'])));
            $measured = BigDecimal::of((string) ($entry['effectiveQuantity'] ?? '0'));
            if ($decision === 'execute') {
                if ($supersedes === null) {
                    throw new OrderValidationException(['Für diese Position ist keine Mindermengenentscheidung hinterlegt.']);
                }
            } elseif ($decision === 'position_omitted') {
                if ($measured->isPositive()) {
                    throw new OrderValidationException(['Die Position wurde bereits teilweise ausgeführt. Bitte „Rest entfällt“ oder „Mit Mindermenge abgeschlossen“ wählen.']);
                }
                $quantity = $open;
                if (!$quantity->isPositive()) {
                    throw new OrderValidationException(['Die Position hat keine vereinbarte Menge, die entfallen kann.']);
                }
            } else {
                $quantity = $this->quantity($input['quantity'] ?? (string) $open);
                if ($quantity->isGreaterThan($open)) {
                    throw new OrderValidationException(['Die Menge übersteigt die offene Restmenge von ' . $this->format($open) . ' ' . $position['unit'] . '.']);
                }
            }
        } else {
            if (($position['effectiveType'] ?? '') !== 'alternative') {
                throw new OrderValidationException(['Eine Beauftragung kann nur für Alternativpositionen bestätigt werden.']);
            }
            $active = $entry['alternativeDecisionId'] ?? null;
            if ($decision === 'commissioned' && $active !== null) {
                throw new OrderValidationException(['Die Beauftragung dieser Alternativposition ist bereits bestätigt.']);
            }
            if ($decision === 'withdrawn') {
                if ($active === null) {
                    throw new OrderValidationException(['Die Beauftragung dieser Alternativposition ist nicht bestätigt.']);
                }
                $supersedes = $this->decisions->find($active);
            }
        }

        $id = Uuid::v4();
        $writeOff = null;
        if ($decision === 'not_charged' && $kind === 'overrun') {
            $amount = Decimal::money($quantity->multipliedBy((string) $position['unitPrice']));
            $writeOff = $this->billing->writeOffOverrun((string) $state['order']['id'], $id, $position, $this->quantityText($quantity), $amount, $reason, $actor, $now);
        }
        $this->decisions->insert([
            'id' => $id, 'order_id' => (string) $state['order']['id'], 'target_source_type' => $position['sourceType'], 'target_source_id' => $position['sourceId'],
            'target_node_id' => $position['nodeId'], 'position_number' => (string) $position['number'], 'short_text' => (string) $position['shortText'],
            'unit' => (string) $position['unit'], 'contract_unit_price' => (string) $position['unitPrice'], 'kind' => $kind, 'decision' => $decision,
            'quantity' => $quantity !== null ? $this->quantityText($quantity) : null, 'unit_price' => $unitPrice,
            'basis_quantity' => (string) ($entry['measuredQuantity'] ?? '0.000'), 'after_measurement_id' => $state['lastMeasurementId'],
            'change_order_id' => $extra['change_order_id'] ?? null, 'addendum_id' => $extra['addendum_id'] ?? null, 'addendum_node_id' => $extra['addendum_node_id'] ?? null,
            'write_off_billing_id' => $writeOff, 'measurement_id' => null, 'agreement_reference' => $reference, 'reason' => $reason,
            'supersedes_id' => $supersedes['id'] ?? null, 'user_id' => (string) $actor['id'], 'created_at' => $now,
        ]);
        return $id;
    }

    /**
     * Abzulösende Entscheidung: muss aktiv sein und zu Position und Art gehören.
     *
     * @param array<string,mixed>|null $entry
     * @return array<string,mixed>|null
     */
    private function superseded(mixed $raw, string $key, string $kind, ?array $entry): ?array
    {
        $id = trim((string) ($raw ?? ''));
        if ($id === '') {
            return null;
        }
        $row = $this->decisions->find($id);
        $rowKey = $row !== null ? $row['target_source_type'] . ':' . $row['target_source_id'] . ':' . $row['target_node_id'] : null;
        if ($row === null || $rowKey !== $key || $row['kind'] !== $kind) {
            throw new OrderValidationException(['Die zu ändernde Entscheidung gehört nicht zu dieser Position.']);
        }
        foreach ($entry['history'] ?? [] as $history) {
            if ($history['id'] === $id && !$history['superseded']) {
                return $row;
            }
        }
        throw new BillingConflictException(self::STALE_MESSAGE);
    }

    /** @param array<string,mixed>|null $entry @return array<string,mixed>|null */
    private function activeShortfall(?array $entry): ?array
    {
        $id = $entry['shortfall']['id'] ?? null;
        return $id !== null ? $this->decisions->find((string) $id) : null;
    }

    /**
     * Übertrag in einen Nachtrag: optional Nachtrag (Angebot vom Typ Nachtrag) und – nach Annahme –
     * die Nachtragsposition. Erst die verknüpfte Position eines angenommenen Nachtrags macht den
     * Übertrag wirksam.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed> $state
     * @return array<string,?string>
     */
    private function transferTarget(array $input, array $state, string $orderId): array
    {
        $changeOrderId = trim((string) ($input['changeOrderId'] ?? ''));
        $addendumKey = trim((string) ($input['addendumKey'] ?? ''));
        $changeOrders = [];
        foreach ($this->decisions->changeOrders($orderId) as $row) {
            $changeOrders[$row['id']] = $row;
            $changeOrders[$row['rootId']] = $row;
        }
        $result = ['change_order_id' => null, 'addendum_id' => null, 'addendum_node_id' => null];
        if ($changeOrderId !== '') {
            if (!isset($changeOrders[$changeOrderId])) {
                throw new OrderValidationException(['Der gewählte Nachtrag gehört nicht zu diesem Auftrag.']);
            }
            $result['change_order_id'] = $changeOrders[$changeOrderId]['id'];
        }
        if ($addendumKey !== '') {
            $target = $state['positions'][$addendumKey] ?? null;
            if ($target === null || $target['sourceType'] !== 'addendum' || ($target['effectiveType'] ?? 'normal') !== 'normal') {
                throw new OrderValidationException(['Bitte eine Position eines angenommenen Nachtrags wählen.']);
            }
            if ($result['change_order_id'] !== null && $changeOrders[$changeOrderId]['addendumId'] !== $target['sourceId']) {
                throw new OrderValidationException(['Die gewählte Position gehört nicht zum gewählten Nachtrag.']);
            }
            foreach ($changeOrders as $row) {
                if ($row['addendumId'] === $target['sourceId']) {
                    $result['change_order_id'] ??= $row['id'];
                }
            }
            $result['addendum_id'] = (string) $target['sourceId'];
            $result['addendum_node_id'] = (string) $target['nodeId'];
        }
        return $result;
    }

    /**
     * Auswirkung vorher/nachher (Vorschau im Dialog und Rückmeldung nach dem Speichern).
     *
     * @param array<string,mixed> $before
     * @param array<string,mixed> $after
     * @param list<string> $keys
     * @return array<string,mixed>
     */
    private function impact(array $before, array $after, array $keys): array
    {
        $fields = ['contractValue', 'adjustedContractValue', 'recognizedOverrunValue', 'unclarifiedOverrunValue', 'deferredOverrunValue', 'pendingTransferValue',
            'possibleAdditionalValue', 'notChargedOverrunValue', 'omittedValue', 'forecastValue', 'valueProgress', 'adjustedValueProgress'];
        $pick = static fn (array $totals): array => array_intersect_key($totals, array_flip($fields));
        $positions = [];
        foreach ($keys as $key) {
            $positions[] = ['key' => $key, 'before' => $before['progress']['positions'][$key]['commercial'] ?? null, 'after' => $after['progress']['positions'][$key]['commercial'] ?? null];
        }
        return ['before' => $pick($before['progress']['totals']), 'after' => $pick($after['progress']['totals']), 'positions' => $positions];
    }

    private function quantity(mixed $raw): BigDecimal
    {
        $text = str_replace(',', '.', trim((string) $raw));
        try {
            $value = BigDecimal::of($text);
        } catch (MathException) {
            throw new OrderValidationException(['Bitte eine gültige Menge angeben.']);
        }
        if ($value->getScale() > Decimal::QUANTITY_SCALE) {
            throw new OrderValidationException(['Die Menge darf höchstens drei Nachkommastellen haben.']);
        }
        if (!$value->isPositive()) {
            throw new OrderValidationException(['Die Menge muss größer als 0 sein.']);
        }
        return $value;
    }

    private function price(mixed $raw): string
    {
        $text = str_replace(',', '.', trim((string) $raw));
        try {
            $value = BigDecimal::of($text);
        } catch (MathException) {
            throw new OrderValidationException(['Bitte einen gültigen Einheitspreis angeben.']);
        }
        if ($value->isNegative() || $value->getScale() > Decimal::COST_SCALE) {
            throw new OrderValidationException(['Der Einheitspreis darf nicht negativ sein und höchstens vier Nachkommastellen haben.']);
        }
        return (string) $value->toScale(max(Decimal::MONEY_SCALE, $value->getScale()));
    }

    private function positive(string $value): string
    {
        $decimal = BigDecimal::of($value);
        return $decimal->isPositive() ? (string) $decimal : '0';
    }

    private function quantityText(BigDecimal $value): string
    {
        return (string) $value->toScale(Decimal::QUANTITY_SCALE);
    }

    private function format(BigDecimal $value): string
    {
        return str_replace('.', ',', rtrim(rtrim((string) $value->toScale(Decimal::QUANTITY_SCALE), '0'), '.'));
    }

    private function text(mixed $value, int $max): string
    {
        $text = trim((string) $value);
        if (mb_strlen($text) > $max) {
            throw new OrderValidationException(['Der Text darf höchstens ' . $max . ' Zeichen lang sein.']);
        }
        return $text;
    }

    /** @param callable():void $operation */
    private function transaction(callable $operation, bool $rollback): void
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $operation();
            $rollback ? $this->pdo->rollBack() : $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @param array<string,mixed> $actor */
    private function canRead(array $actor): bool
    {
        $role = (string) ($actor['role'] ?? '');
        return RolePermissions::allows($role, 'billing.read') && RolePermissions::allows($role, 'commercial.read');
    }

    /** @param array<string,mixed> $actor */
    private function canWrite(array $actor): bool
    {
        $role = (string) ($actor['role'] ?? '');
        return RolePermissions::allows($role, 'billing.write') && RolePermissions::allows($role, 'commercial.read');
    }

    /** @param array<string,mixed> $actor */
    private function requireRead(array $actor): void
    {
        if (!$this->canRead($actor)) {
            throw new AccessDeniedException('billing.read');
        }
    }

    /** @param array<string,mixed> $actor */
    private function requireWrite(array $actor): void
    {
        if (!$this->canWrite($actor)) {
            throw new AccessDeniedException('billing.write');
        }
        if (!$this->modules->isEnabled('billing')) {
            throw new OrderValidationException([ModuleService::disabledMessage('billing')]);
        }
    }
}
