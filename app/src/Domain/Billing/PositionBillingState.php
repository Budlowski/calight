<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Calculation\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Abrechnungsstand der Vertragspositionen eines Auftrags (Phase 5.5.2, docs/BILLING_MEASUREMENT_CONCEPT.md 2–4).
 *
 * Reine Berechnung ohne Speicherung, Gegenstück zu WorkReportBillingState. Einzige Stelle für
 * Kapazität, Reservierung, Abrechnung, Verfügbarkeit und Überabrechnung je Position und Preisgrundlage
 * sowie je Aufmaßbeitrag.
 *
 * Preisgrundlagen („Töpfe“) je Position:
 *  - Vertragspreis: innerhalb des Vertrags ausgeführte Menge zuzüglich der zum Vertragspreis anerkannten
 *    Mehrmenge (gleicher Preis, gleicher anteiliger Nachlass der Quelle; D10 „je Preisgrundlage“).
 *    Bedarfspositionen und beauftragte Alternativen: ausgeführte Menge zum EP ohne Nachlass. Position
 *    ohne abgeschlossenes Aufmaß: vereinbarte Menge „nach Vertrag“ (D6, ausdrücklich zu bestätigen).
 *  - je Mehrmengenentscheidung zu abweichendem Einheitspreis: deren wirksame Menge zu diesem Preis.
 *  - wirksamer Nachtragsübertrag: als ausgeführte Menge der Nachtragsposition (deren Vertragspreis).
 * Ungeklärte, in Klärung befindliche, nicht berechnete, noch nicht wirksam übertragene Mehrmengen sowie
 * Alternativen ohne bestätigte Beauftragung haben keine abrechenbare Menge.
 *
 * Verbrauch: Positionszeilen vorbereiteter (reserviert) und gebuchter Abrechnungen (abgerechnet bzw. bei
 * Ausbuchungen nicht berechnet) abzüglich Freigaben. Entwürfe reservieren nichts.
 * verfügbar = Kapazität − reserviert − abgerechnet − nicht berechnet, nie negativ; der Überhang ist eine
 * sichtbare Überabrechnung (I4), nie ein stilles 0.
 *
 * Aufmaßbeiträge (Ursprungsaufmaß × Position, Korrekturen eingerechnet) werden in Abschlussreihenfolge
 * den Preisgrundlagen zugeordnet: zuerst bis zur vereinbarten Menge, danach die Mehrmenge in der Folge
 * anerkannt zum Vertragspreis, zu abweichendem Preis, übertragen, sonst nicht abrechenbar. Die Anteile
 * der Positionszeilen (billing_measurement_shares) verbrauchen diese Beiträge.
 *
 * Beträge (D10): kumulativ je Preisgrundlage, Betrag = rund(Σ wirksame Menge nachher × Preis) − Σ bereits
 * wirksame Beträge. Nachlass/Aufschlag je Quelle ebenso auf die Vertragspreiswerte der Normalpositionen.
 */
final class PositionBillingState
{
    public const REASON_LABELS = [
        'unclarified' => 'Mehrmenge ungeklärt',
        'clarification' => 'Mehrmenge in Klärung',
        'not_charged' => 'Nicht berechnet',
        'transfer_pending' => 'Übertrag in Nachtrag offen',
        'alternative' => 'Alternative ohne bestätigte Beauftragung',
    ];
    public const BASIS_LABELS = ['measured' => 'Nach Aufmaß', 'contract' => 'Nach Vertrag'];

    /** @var array<string,array<string,mixed>> */
    private array $pots = [];
    /** @var array<string,array<string,mixed>> */
    private array $segments = [];
    /** @var array<string,array{factor:BigDecimal,effective:BigDecimal,discount:BigDecimal,label:string}> */
    private array $sources = [];

    /**
     * @param array<string,array<string,mixed>> $positions Positionsschlüssel => Position (OrderBasisPositions)
     * @param array<string,array<string,mixed>> $ledger Positionsschlüssel => Ergebnis aus QuantityLedger
     * @param list<array<string,mixed>> $contributions abgeschlossene Aufmaßzeilen in Abschlussreihenfolge (key, root_id, quantity)
     * @param list<array<string,mixed>> $lines Positions- und Nachlasszeilen aller Belege des Auftrags
     *        (id, billing_id, status, kind, line_kind, key, source_key, decision_id, basis, quantity, amount, effect)
     * @param list<array<string,mixed>> $shares Aufmaßanteile (line_id, release_id, direction, root_id, key, quantity)
     * @param array<string,array{subtotal:string,signed:string,label?:string}> $adjustments Quelle ('type:id') => Nachlass/Aufschlag
     */
    public function __construct(array $positions, array $ledger, array $contributions, array $lines, array $shares, array $adjustments)
    {
        $zero = BigDecimal::zero();
        foreach ($adjustments as $sourceKey => $adjustment) {
            $subtotal = BigDecimal::of($adjustment['subtotal'] ?: '0');
            $signed = BigDecimal::of($adjustment['signed'] ?: '0');
            $this->sources[$sourceKey] = [
                'factor' => $subtotal->isZero() ? $zero : $signed->dividedBy($subtotal, 10, RoundingMode::HalfUp),
                'effective' => $zero, 'discount' => $zero, 'label' => (string) ($adjustment['label'] ?? ''),
            ];
        }
        $byKey = [];
        $measured = [];
        foreach ($contributions as $row) {
            $byKey[(string) $row['key']][] = $row;
            // D6: nur tatsächlich erfasste Mengen zählen als Aufmaßbeitrag (leere Zeilen nicht).
            if (!BigDecimal::of((string) $row['quantity'])->isZero()) {
                $measured[(string) $row['key']] = true;
            }
        }
        foreach ($positions as $key => $position) {
            $this->buildPots((string) $key, $position, $ledger[$key] ?? null, isset($measured[$key]));
        }
        foreach ($positions as $key => $position) {
            $this->buildSegments((string) $key, $position, $ledger[$key] ?? null, $byKey[$key] ?? []);
        }
        $this->applyLines($lines, $positions);
        $this->applyShares($shares, $lines);
    }

    // -------------------------------------------------------------------------
    // Aufbau
    // -------------------------------------------------------------------------

    /** @param array<string,mixed> $position @param array<string,mixed>|null $entry */
    private function buildPots(string $key, array $position, ?array $entry, bool $measured): void
    {
        $type = (string) ($position['effectiveType'] ?? 'normal');
        $agreed = BigDecimal::of((string) $position['agreedQuantity']);
        $effective = BigDecimal::of((string) ($entry['effectiveQuantity'] ?? '0'));
        $incoming = BigDecimal::of((string) ($entry['transferredInQuantity'] ?? '0'));
        $byContract = false;
        $within = BigDecimal::zero();
        $recognized = BigDecimal::zero();
        if ($type === 'normal') {
            if (!$measured && !$incoming->isPositive()) {
                // Ohne abgeschlossenes Aufmaß: Abrechnung nach Vertrag bis zur vereinbarten Menge (D6).
                // Entfallene Mengen bleiben ausgeschlossen.
                $open = self::max($agreed->minus((string) ($entry['omittedQuantity'] ?? '0')), BigDecimal::zero());
                $byContract = $open->isPositive();
                $within = $open;
            } else {
                $within = self::min(self::max($effective, BigDecimal::zero()), $agreed);
                $recognized = BigDecimal::of((string) ($entry['recognizedContractQuantity'] ?? '0'));
            }
        } elseif ($type === 'bedarf' || ($entry['alternativeCommissioned'] ?? false)) {
            $within = self::max($effective, BigDecimal::zero());
        }
        $sourceKey = $position['sourceType'] . ':' . $position['sourceId'];
        $this->pots[$key . '#contract'] = $this->newPot($key, $position, null, (string) $position['unitPrice'], $within->plus($recognized), $type === 'normal', $sourceKey) + [
            'withinCapacity' => $within, 'overrunCapacity' => $recognized, 'byContract' => $byContract,
        ];
        foreach ($entry['decisions'] ?? [] as $decision) {
            if ($decision['decision'] === 'deviating_price') {
                $this->pots[$key . '#d:' . $decision['id']] = $this->newPot($key, $position, (string) $decision['id'], (string) $decision['unitPrice'],
                    BigDecimal::of((string) $decision['effectiveQuantity']), false, $sourceKey) + ['withinCapacity' => BigDecimal::zero(),
                    'overrunCapacity' => BigDecimal::of((string) $decision['effectiveQuantity']), 'byContract' => false];
            }
        }
    }

    /** @param array<string,mixed> $position @return array<string,mixed> */
    private function newPot(string $key, array $position, ?string $decisionId, string $price, BigDecimal $capacity, bool $discountable, string $sourceKey): array
    {
        $zero = BigDecimal::zero();
        return [
            'key' => $key, 'decisionId' => $decisionId, 'unitPrice' => $price, 'unit' => (string) $position['unit'],
            'number' => (string) $position['number'], 'shortText' => (string) $position['shortText'], 'effectiveType' => (string) ($position['effectiveType'] ?? 'normal'),
            'sourceKey' => $sourceKey, 'discountable' => $discountable && isset($this->sources[$sourceKey]),
            'capacity' => $capacity, 'reserved' => $zero, 'billed' => $zero, 'waived' => $zero,
            'reservedAmount' => $zero, 'billedAmount' => $zero, 'waivedAmount' => $zero,
            'contractBasis' => $zero,
        ];
    }

    /**
     * Aufmaßbeiträge den Preisgrundlagen zuordnen (Abschlussreihenfolge, älteste zuerst).
     *
     * @param array<string,mixed> $position
     * @param array<string,mixed>|null $entry
     * @param list<array<string,mixed>> $rows
     */
    private function buildSegments(string $key, array $position, ?array $entry, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $zero = BigDecimal::zero();
        $net = [];
        foreach ($rows as $row) {
            $root = (string) $row['root_id'];
            $net[$root] = ($net[$root] ?? $zero)->plus((string) $row['quantity']);
        }
        $type = (string) ($position['effectiveType'] ?? 'normal');
        if ($type !== 'normal') {
            $billable = $type === 'bedarf' || ($entry['alternativeCommissioned'] ?? false);
            foreach ($net as $root => $quantity) {
                $this->addSegment($root, $key, $billable ? $key . '#contract' : null, $billable ? null : 'alternative', self::max($quantity, $zero));
            }
            return;
        }
        $agreed = BigDecimal::of((string) $position['agreedQuantity']);
        $incoming = BigDecimal::of((string) ($entry['transferredInQuantity'] ?? '0'));
        $withinLeft = self::max($agreed->minus($incoming), $zero);
        // Mehrmengen-Folge: anerkannt zum Vertragspreis, zu abweichendem Preis, wirksam übertragen, sonst nicht abrechenbar.
        $pools = [['pot' => $key . '#contract', 'reason' => null, 'left' => BigDecimal::of((string) ($entry['recognizedContractQuantity'] ?? '0'))]];
        $other = ['not_charged' => $zero, 'transfer_pending' => $zero, 'clarification' => $zero];
        foreach ($entry['decisions'] ?? [] as $decision) {
            $quantity = BigDecimal::of((string) $decision['effectiveQuantity']);
            if ($decision['decision'] === 'deviating_price') {
                $pools[] = ['pot' => $key . '#d:' . $decision['id'], 'reason' => null, 'left' => $quantity];
            } elseif ($decision['decision'] === 'addendum' && $decision['transferStatus'] === 'linked' && $decision['targetKey'] !== null) {
                $pools[] = ['pot' => $decision['targetKey'] . '#contract', 'reason' => null, 'left' => $quantity];
            } elseif ($decision['decision'] === 'not_charged') {
                $other['not_charged'] = $other['not_charged']->plus($quantity);
            } elseif ($decision['decision'] === 'addendum') {
                $other['transfer_pending'] = $other['transfer_pending']->plus($quantity);
            } elseif ($decision['decision'] === 'pending') {
                $other['clarification'] = $other['clarification']->plus($quantity);
            }
        }
        foreach ($other as $reason => $quantity) {
            $pools[] = ['pot' => null, 'reason' => $reason, 'left' => $quantity];
        }
        foreach ($net as $root => $quantity) {
            $left = self::max($quantity, $zero);
            $within = self::min($left, $withinLeft);
            $withinLeft = $withinLeft->minus($within);
            $this->addSegment($root, $key, $key . '#contract', null, $within, true);
            $left = $left->minus($within);
            foreach ($pools as $index => $pool) {
                if (!$left->isPositive()) {
                    break;
                }
                $part = self::min($left, $pool['left']);
                if ($part->isPositive()) {
                    $pools[$index]['left'] = $pool['left']->minus($part);
                    $this->addSegment($root, $key, $pool['pot'], $pool['reason'], $part);
                    $left = $left->minus($part);
                }
            }
            if ($left->isPositive()) {
                $this->addSegment($root, $key, null, 'unclarified', $left);
            }
        }
    }

    /**
     * Ein Segment fasst je Aufmaß, Position und Preisgrundlage zusammen. Vertragsmenge und zum Vertragspreis
     * anerkannte Mehrmenge teilen sich den Topf, bleiben aber über withinQuantity getrennt nachvollziehbar;
     * Verbrauch belastet zuerst die Vertragsmenge, danach die Mehrmenge (eindeutige Zuordnung bei Freigaben).
     */
    private function addSegment(string $root, string $key, ?string $pot, ?string $reason, BigDecimal $quantity, bool $within = false): void
    {
        if (!$quantity->isPositive()) {
            return;
        }
        $id = $root . '|' . $key . '|' . ($pot ?? 'x:' . $reason);
        $segment = $this->segments[$id] ?? ['id' => $id, 'rootId' => $root, 'key' => $key, 'pot' => $pot, 'reason' => $reason,
            'quantity' => BigDecimal::zero(), 'withinQuantity' => BigDecimal::zero(), 'reserved' => BigDecimal::zero(), 'billed' => BigDecimal::zero(), 'waived' => BigDecimal::zero()];
        $segment['quantity'] = $segment['quantity']->plus($quantity);
        if ($within) {
            $segment['withinQuantity'] = $segment['withinQuantity']->plus($quantity);
        }
        $this->segments[$id] = $segment;
    }

    /** @param list<array<string,mixed>> $lines @param array<string,array<string,mixed>> $positions */
    private function applyLines(array $lines, array $positions): void
    {
        foreach ($lines as $line) {
            $status = (string) $line['status'];
            if (!in_array($status, ['prepared', 'booked'], true)) {
                continue;
            }
            $amount = BigDecimal::of((string) $line['amount']);
            if ($line['line_kind'] === 'amount_correction') {
                if (($line['source_key'] ?? null) !== null && isset($this->sources[$line['source_key']]) && ($line['effect'] ?? 'billed') === 'billed') {
                    $this->sources[$line['source_key']]['discount'] = $this->sources[$line['source_key']]['discount']->plus($amount);
                }
                continue;
            }
            $pot = $this->potForLine($line, $positions);
            if ($pot === null) {
                continue;
            }
            $quantity = BigDecimal::of((string) ($line['quantity'] ?? '0'));
            $bucket = ($line['effect'] ?? 'billed') === 'not_charged' ? 'waived' : ($status === 'prepared' ? 'reserved' : 'billed');
            $sign = ($line['direction'] ?? 'consume') === 'release' ? -1 : 1;
            $this->pots[$pot][$bucket] = $this->pots[$pot][$bucket]->plus($quantity->multipliedBy($sign));
            $this->pots[$pot][$bucket . 'Amount'] = $this->pots[$pot][$bucket . 'Amount']->plus($amount->multipliedBy($sign));
            if (($line['basis'] ?? null) === 'contract') {
                $this->pots[$pot]['contractBasis'] = $this->pots[$pot]['contractBasis']->plus($quantity->multipliedBy($sign));
            }
            // Nicht berechnete Mengen (Ausbuchung, Phase 5.5.5) tragen ihren Nachlass selbst (Nachlasszeile „nicht berechnet“)
            // und zählen nicht zur Basis des kumulierten Nachlasses abgerechneter Leistungen (D10).
            if ($this->pots[$pot]['discountable'] && $bucket !== 'waived') {
                $source = $this->pots[$pot]['sourceKey'];
                $this->sources[$source]['effective'] = $this->sources[$source]['effective']->plus($amount->multipliedBy($sign));
                // Freigabe bzw. Wiederbelastung (Phase 5.5.3): der mitgegebene anteilige Nachlass gilt nicht mehr bzw. wieder
                // als gewährt, damit eine erneute Abrechnung denselben Nachlass erhält (kumulativ je Quelle, D10).
                if (($line['direction'] ?? 'consume') !== 'consume') {
                    $this->sources[$source]['discount'] = $this->sources[$source]['discount']
                        ->plus(BigDecimal::of((string) ($line['discount_amount'] ?? '0'))->multipliedBy($sign));
                }
            }
        }
    }

    /**
     * Preisgrundlage einer Positionszeile; ausgebuchte Mehrmengen (5.5.1) gehören zu keiner.
     *
     * @param array<string,mixed> $line
     * @param array<string,array<string,mixed>> $positions
     */
    private function potForLine(array $line, array $positions): ?string
    {
        $key = (string) ($line['key'] ?? '');
        if ($key === '' || !isset($positions[$key])) {
            return null;
        }
        $decision = $line['decision_id'] ?? null;
        if ($decision === null) {
            return $key . '#contract';
        }
        if (($line['effect'] ?? 'billed') === 'not_charged') {
            return null;
        }
        $pot = $key . '#d:' . $decision;
        if (!isset($this->pots[$pot])) {
            // Verbrauch einer nicht mehr wirksamen Entscheidung: Kapazität 0, Überabrechnung sichtbar.
            $this->pots[$pot] = $this->newPot($key, $positions[$key], (string) $decision, (string) ($line['unit_price'] ?? '0'), BigDecimal::zero(), false,
                $positions[$key]['sourceType'] . ':' . $positions[$key]['sourceId']) + ['withinCapacity' => BigDecimal::zero(), 'overrunCapacity' => BigDecimal::zero(), 'byContract' => false];
        }
        return $pot;
    }

    /** @param list<array<string,mixed>> $shares @param list<array<string,mixed>> $lines */
    private function applyShares(array $shares, array $lines): void
    {
        $lineInfo = [];
        foreach ($lines as $line) {
            $lineInfo[(string) $line['id']] = $line;
        }
        foreach ($shares as $share) {
            // Freigaben erscheinen in den Zeilen unter ihrer eigenen ID (PositionBillingRepository::lines).
            $line = $lineInfo[(string) ($share['line_id'] ?? $share['release_id'] ?? '')] ?? null;
            if ($line === null || !in_array($line['status'], ['prepared', 'booked'], true)) {
                continue;
            }
            $pot = ($line['decision_id'] ?? null) === null ? $line['key'] . '#contract' : $line['key'] . '#d:' . $line['decision_id'];
            $id = $share['root_id'] . '|' . $share['key'] . '|' . $pot;
            if (!isset($this->segments[$id])) {
                // Anteil ohne (noch) passenden Beitrag, z. B. nach einer Korrektur: Beitrag mit Menge 0.
                $this->segments[$id] = ['id' => $id, 'rootId' => (string) $share['root_id'], 'key' => (string) $share['key'], 'pot' => $pot, 'reason' => null,
                    'quantity' => BigDecimal::zero(), 'withinQuantity' => BigDecimal::zero(), 'reserved' => BigDecimal::zero(), 'billed' => BigDecimal::zero(), 'waived' => BigDecimal::zero()];
            }
            // Nicht berechnete Anteile (Ausbuchung, Phase 5.5.5) verbrauchen den Beitrag, sind aber kein Umsatz.
            $bucket = ($line['effect'] ?? 'billed') === 'not_charged' ? 'waived' : ($line['status'] === 'prepared' ? 'reserved' : 'billed');
            $quantity = BigDecimal::of((string) $share['quantity']);
            $released = ($share['release_id'] ?? null) !== null && ($share['direction'] ?? 'release') === 'release';
            $this->segments[$id][$bucket] = $this->segments[$id][$bucket]->plus($released ? $quantity->negated() : $quantity);
        }
    }

    // -------------------------------------------------------------------------
    // Abfragen
    // -------------------------------------------------------------------------

    /** Verfügbare Menge einer Preisgrundlage (nie negativ). */
    public function potAvailable(string $pot): BigDecimal
    {
        $entry = $this->pots[$pot] ?? null;
        if ($entry === null) {
            return BigDecimal::zero();
        }
        return self::max($entry['capacity']->minus(self::consumed($entry)), BigDecimal::zero());
    }

    /** Verfügbare Menge eines Aufmaßbeitrags in einer Preisgrundlage. */
    public function segmentAvailable(string $segmentId): BigDecimal
    {
        $segment = $this->segments[$segmentId] ?? null;
        if ($segment === null || $segment['pot'] === null) {
            return BigDecimal::zero();
        }
        $own = self::max($segment['quantity']->minus($segment['reserved'])->minus($segment['billed'])->minus($segment['waived']), BigDecimal::zero());
        // Ohne Aufmaßanteil verbrauchte Mengen (nach Vertrag abgerechnet, D6) belasten die ältesten Beiträge zuerst.
        return self::min($own, $this->unsharedRoom($segmentId));
    }

    /** @var array<string,BigDecimal>|null */
    private ?array $unsharedRooms = null;

    /** Verfügbarkeit je Segment nach Abzug des Verbrauchs ohne Aufmaßanteile (in Abschlussreihenfolge). */
    private function unsharedRoom(string $segmentId): BigDecimal
    {
        if ($this->unsharedRooms === null) {
            $this->unsharedRooms = [];
            $zero = BigDecimal::zero();
            $byPot = [];
            foreach ($this->segments as $id => $segment) {
                if ($segment['pot'] !== null) {
                    $byPot[$segment['pot']][$id] = $segment;
                }
            }
            foreach ($byPot as $potKey => $segments) {
                $pot = $this->pots[$potKey] ?? null;
                $shared = $zero;
                foreach ($segments as $segment) {
                    $shared = $shared->plus($segment['reserved'])->plus($segment['billed'])->plus($segment['waived']);
                }
                $unshared = $pot === null ? $zero : self::max(self::consumed($pot)->minus($shared), $zero);
                foreach ($segments as $id => $segment) {
                    $own = self::max($segment['quantity']->minus($segment['reserved'])->minus($segment['billed'])->minus($segment['waived']), $zero);
                    $take = self::min($own, $unshared);
                    $unshared = $unshared->minus($take);
                    $this->unsharedRooms[$id] = $own->minus($take);
                }
            }
        }
        return $this->unsharedRooms[$segmentId] ?? BigDecimal::zero();
    }

    /** @return array<string,array<string,mixed>> */
    public function pots(): array
    {
        return $this->pots;
    }

    /** @return array<string,array<string,mixed>> */
    public function segments(): array
    {
        return $this->segments;
    }

    /** @return array<string,mixed>|null */
    public function pot(string $pot): ?array
    {
        return $this->pots[$pot] ?? null;
    }

    /**
     * Betrag einer zusätzlichen Menge in einer Preisgrundlage (D10, kumulativ). $pending: Menge und Betrag,
     * die in derselben Abrechnung bereits vorher auf diese Preisgrundlage entfallen.
     *
     * @param array{quantity:BigDecimal,amount:BigDecimal}|null $pending
     */
    public function amount(string $pot, BigDecimal $quantity, ?array $pending = null): BigDecimal
    {
        $entry = $this->pots[$pot] ?? throw new \InvalidArgumentException('Unbekannte Preisgrundlage');
        $before = self::consumed($entry)->plus($pending['quantity'] ?? BigDecimal::zero());
        $beforeAmount = self::consumedAmount($entry)->plus($pending['amount'] ?? BigDecimal::zero());
        return $before->plus($quantity)->multipliedBy($entry['unitPrice'])->toScale(Decimal::MONEY_SCALE, RoundingMode::HalfUp)->minus($beforeAmount);
    }

    /**
     * Nachlass bzw. Aufschlag einer Quelle für zusätzliche Vertragspreiswerte (D10 je Quelle).
     */
    public function discount(string $sourceKey, BigDecimal $additionalValue, ?BigDecimal $pendingDiscount = null): BigDecimal
    {
        $source = $this->sources[$sourceKey] ?? null;
        if ($source === null || $source['factor']->isZero()) {
            return BigDecimal::zero();
        }
        return $source['effective']->plus($additionalValue)->multipliedBy($source['factor'])->toScale(Decimal::MONEY_SCALE, RoundingMode::HalfUp)
            ->minus($source['discount'])->minus($pendingDiscount ?? BigDecimal::zero());
    }

    public function sourceLabel(string $sourceKey): string
    {
        return $this->sources[$sourceKey]['label'] ?? '';
    }

    public function hasAdjustment(string $sourceKey): bool
    {
        return isset($this->sources[$sourceKey]) && !$this->sources[$sourceKey]['factor']->isZero();
    }

    /**
     * Kennzahlen je Position (Anzeige im Leistungsverzeichnis, Prüfung bei Korrekturen).
     *
     * @return array<string,array<string,mixed>>
     */
    public function positions(): array
    {
        $result = [];
        foreach ($this->pots as $pot) {
            $key = $pot['key'];
            $zero = BigDecimal::zero();
            $entry = $result[$key] ?? ['capacity' => $zero, 'reserved' => $zero, 'billed' => $zero, 'waived' => $zero, 'available' => $zero, 'overbilled' => $zero,
                'availableValue' => $zero, 'reservedValue' => $zero, 'billedValue' => $zero, 'overbilledValue' => $zero, 'byContract' => false, 'contractBasis' => $zero];
            $consumed = self::consumed($pot);
            $available = self::max($pot['capacity']->minus($consumed), $zero);
            $over = self::max($consumed->minus($pot['capacity']), $zero);
            $potKey = $key . ($pot['decisionId'] === null ? '#contract' : '#d:' . $pot['decisionId']);
            foreach (['capacity' => $pot['capacity'], 'reserved' => $pot['reserved'], 'billed' => $pot['billed'], 'waived' => $pot['waived'],
                'available' => $available, 'overbilled' => $over, 'contractBasis' => $pot['contractBasis']] as $field => $value) {
                $entry[$field] = $entry[$field]->plus($value);
            }
            $entry['availableValue'] = $entry['availableValue']->plus($available->isPositive() ? $this->amount($potKey, $available) : $zero);
            $entry['reservedValue'] = $entry['reservedValue']->plus($pot['reservedAmount']);
            $entry['billedValue'] = $entry['billedValue']->plus($pot['billedAmount']);
            $entry['overbilledValue'] = $entry['overbilledValue']->plus($over->multipliedBy($pot['unitPrice'])->toScale(Decimal::MONEY_SCALE, RoundingMode::HalfUp));
            $entry['byContract'] = $entry['byContract'] || $pot['byContract'];
            $result[$key] = $entry;
        }
        return $result;
    }

    /**
     * Summen des Auftrags: jetzt abrechenbar (mit anteiligem Nachlass je Quelle), reserviert, abgerechnet,
     * Überabrechnung, abgerechnete anerkannte Mehrmengen (für den finanziellen Restwert).
     *
     * @return array<string,string|int>
     */
    public function totals(): array
    {
        $zero = BigDecimal::zero();
        $available = $zero;
        $byContractAvailable = $zero;
        $overbilled = $zero;
        $overbilledCount = 0;
        $billedOverrun = $zero;
        $reservedOverrun = $zero;
        $discountBase = [];
        $reservedValue = $zero;
        $billedValue = $zero;
        foreach ($this->pots as $potKey => $pot) {
            $reservedValue = $reservedValue->plus($pot['reservedAmount']);
            $billedValue = $billedValue->plus($pot['billedAmount']);
            $free = self::max($pot['capacity']->minus(self::consumed($pot)), $zero);
            if ($free->isPositive()) {
                $value = $this->amount($potKey, $free);
                if ($pot['byContract']) {
                    // „Nach Vertrag“ ist nur ausdrücklich bestätigt abrechenbar und zählt nicht als ausgeführte Leistung.
                    $byContractAvailable = $byContractAvailable->plus($value);
                } else {
                    $available = $available->plus($value);
                    if ($pot['discountable']) {
                        $discountBase[$pot['sourceKey']] = ($discountBase[$pot['sourceKey']] ?? $zero)->plus($value);
                    }
                }
            }
            $over = self::consumed($pot)->minus($pot['capacity']);
            if ($over->isPositive()) {
                $overbilled = $overbilled->plus($over->multipliedBy($pot['unitPrice'])->toScale(Decimal::MONEY_SCALE, RoundingMode::HalfUp));
                $overbilledCount++;
            }
            // Mehrmengenanteil des Verbrauchs: zuerst die Leistung innerhalb des Vertrags, danach die Mehrmenge.
            $billedOverrun = $billedOverrun->plus($this->overrunValue($pot, $pot['billed'], $pot['billedAmount']));
            $reservedOverrun = $reservedOverrun->plus($this->overrunValue($pot, $pot['reserved']->plus($pot['billed']), $pot['reservedAmount']->plus($pot['billedAmount'])))
                ->minus($this->overrunValue($pot, $pot['billed'], $pot['billedAmount']));
        }
        foreach ($discountBase as $sourceKey => $value) {
            $available = $available->plus($this->discount($sourceKey, $value));
        }
        return [
            'availableValue' => Decimal::money($available),
            'byContractAvailableValue' => Decimal::money($byContractAvailable),
            'overbilledValue' => Decimal::money($overbilled),
            'overbilledCount' => $overbilledCount,
            'billedOverrunValue' => Decimal::money($billedOverrun),
            'reservedOverrunValue' => Decimal::money($reservedOverrun),
            // Positionswerte ohne Nachlasszeilen (Leistungsstand der Aufmaßabrechnung).
            'reservedValue' => Decimal::money($reservedValue),
            'billedValue' => Decimal::money($billedValue),
        ];
    }

    /** Wert des Mehrmengenanteils eines Verbrauchs (Menge über der Vertragsmenge der Preisgrundlage). @param array<string,mixed> $pot */
    private function overrunValue(array $pot, BigDecimal $consumed, BigDecimal $amount): BigDecimal
    {
        if ($pot['decisionId'] !== null) {
            return $amount;
        }
        $over = self::min(self::max($consumed->minus($pot['withinCapacity']), BigDecimal::zero()), $pot['overrunCapacity']);
        if (!$over->isPositive() || $consumed->isZero()) {
            return BigDecimal::zero();
        }
        return $amount->multipliedBy($over)->dividedBy($consumed, Decimal::MONEY_SCALE, RoundingMode::HalfUp);
    }

    /** @param array<string,mixed> $pot */
    public static function consumed(array $pot): BigDecimal
    {
        return $pot['reserved']->plus($pot['billed'])->plus($pot['waived']);
    }

    /** @param array<string,mixed> $pot */
    public static function consumedAmount(array $pot): BigDecimal
    {
        return $pot['reservedAmount']->plus($pot['billedAmount'])->plus($pot['waivedAmount']);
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
