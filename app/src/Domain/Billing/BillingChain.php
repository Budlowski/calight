<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Calculation\Decimal;
use Brick\Math\BigDecimal;

/**
 * Korrekturketten (Phase 5.3, docs/BILLING_CONCEPT.md Abschnitte 8.4 und 24).
 *
 * Einzige Stelle für Restbetrag, wirksamen Korrekturbetrag und Korrekturstand eines Belegs. Beträge
 * werden positiv erfasst; die Erlöswirkung ergibt sich weiterhin ausschließlich aus
 * BillingCalculator::effect() (σ über die Kette).
 *
 * - wirksamer Betrag einer Korrektur = ihr Betrag − wirksame Korrekturen dieser Korrektur
 *   (eine stornierte Gutschrift wirkt nicht mehr);
 * - Restbetrag eines Belegs = Betrag − Σ wirksame direkte Korrekturen (Rechnungskorrekturen, Stornos);
 * - storniert: Restbetrag 0 durch ein wirksames Storno.
 *
 * Nur gebuchte Belege zählen. Ersatzrechnungen und Ausbuchungsaufhebungen sind Folgebelege, keine
 * Korrekturen; sie verändern den Restbetrag des Ursprungs nicht.
 */
final class BillingChain
{
    private const MAX_DEPTH = 20;

    /** @var array<string,array<string,mixed>> */
    private array $byId = [];
    /** @var array<string,list<array<string,mixed>>> gebuchte Folgebelege je Ursprung */
    private array $children = [];

    /** @param list<array<string,mixed>> $billings Belege eines Auftrags */
    public function __construct(array $billings)
    {
        foreach ($billings as $billing) {
            $this->byId[(string) $billing['id']] = $billing;
        }
        foreach ($billings as $billing) {
            if (($billing['status'] ?? null) === 'booked' && ($billing['related_billing_id'] ?? null) !== null) {
                $this->children[(string) $billing['related_billing_id']][] = $billing;
            }
        }
    }

    /** @return array<string,array<string,mixed>> */
    public function byId(): array
    {
        return $this->byId;
    }

    /** @return array<string,mixed>|null */
    public function find(string $id): ?array
    {
        return $this->byId[$id] ?? null;
    }

    /** Gebuchte Folgebelege. @return list<array<string,mixed>> */
    public function children(string $id): array
    {
        return $this->children[$id] ?? [];
    }

    /** Gebuchte direkte Korrekturen (Rechnungskorrekturen, Stornos). @return list<array<string,mixed>> */
    public function corrections(string $id): array
    {
        return array_values(array_filter($this->children($id), static fn (array $child): bool => in_array($child['kind'], BillingCalculator::CORRECTION_KINDS, true)));
    }

    /** Erfasster Betrag (positiv). */
    public static function amount(array $billing): BigDecimal
    {
        $value = $billing['external_net_total'] ?? null;
        return $value === null || $value === '' ? BigDecimal::zero() : BigDecimal::of((string) $value);
    }

    /** Wirksamer Betrag eines (Korrektur-)Belegs: Betrag abzüglich seiner wirksamen Korrekturen. */
    public function effective(string $id, int $depth = 0): BigDecimal
    {
        $billing = $this->byId[$id] ?? null;
        if ($billing === null || ($billing['status'] ?? null) !== 'booked') {
            return BigDecimal::zero();
        }
        return self::amount($billing)->minus($this->corrected($id, $depth));
    }

    /** Summe der wirksamen direkten Korrekturen eines Belegs. */
    public function corrected(string $id, int $depth = 0): BigDecimal
    {
        $total = BigDecimal::zero();
        if ($depth > self::MAX_DEPTH) {
            return $total;
        }
        foreach ($this->corrections($id) as $correction) {
            $total = $total->plus($this->effective((string) $correction['id'], $depth + 1));
        }
        return $total;
    }

    /** Noch korrigierbarer Restbetrag (nie negativ). */
    public function remaining(string $id): BigDecimal
    {
        $billing = $this->byId[$id] ?? null;
        if ($billing === null) {
            return BigDecimal::zero();
        }
        $remaining = self::amount($billing)->minus($this->corrected($id));
        return $remaining->isNegative() ? BigDecimal::zero() : $remaining;
    }

    /** Wirksames Storno (selbst nicht storniert) vorhanden? */
    public function cancelledBy(string $id): ?array
    {
        foreach ($this->corrections($id) as $correction) {
            // Phase 5.6.1: Ein Beleg über 0,00 € (Schlussrechnung nach vollständiger Abschlagsverrechnung) wird durch ein
            // Storno über 0,00 € storniert, solange dieses Storno nicht selbst storniert ist.
            $zero = self::amount($correction)->isZero() && self::amount($this->byId[$id] ?? [])->isZero()
                && array_filter($this->corrections((string) $correction['id']), static fn (array $child): bool => $child['kind'] === 'cancellation') === [];
            if ($correction['kind'] === 'cancellation' && ($this->effective((string) $correction['id'])->isPositive() || $zero)) {
                return $correction;
            }
        }
        return null;
    }

    /** Ursprung der Kette (erster Beleg ohne Bezug bzw. Basisbeleg). @return array<string,mixed>|null */
    public function root(array $billing): ?array
    {
        $current = $billing;
        for ($depth = 0; $depth <= self::MAX_DEPTH; $depth++) {
            if (in_array($current['kind'], BillingCalculator::BASE_KINDS, true) || ($current['related_billing_id'] ?? null) === null) {
                return $current;
            }
            $next = $this->byId[(string) $current['related_billing_id']] ?? null;
            if ($next === null) {
                return null;
            }
            $current = $next;
        }
        return null;
    }

    /**
     * Korrekturstand eines Belegs für Anzeige und Filter.
     *
     * @return array{key:string,label:string,amount:string,correctedNetTotal:string,remainingNetTotal:string}
     */
    public function state(string $id): array
    {
        $billing = $this->byId[$id] ?? null;
        $amount = $billing !== null ? self::amount($billing) : BigDecimal::zero();
        $corrected = $this->corrected($id);
        $remaining = $this->remaining($id);
        if ($billing === null || ($billing['status'] ?? null) !== 'booked' || $billing['kind'] === 'write_off') {
            $key = 'none';
        } elseif ($this->cancelledBy($id) !== null && $remaining->isZero()) {
            $key = 'cancelled';
        } elseif ($corrected->isPositive()) {
            $key = $remaining->isZero() ? 'fully_corrected' : 'corrected';
        } else {
            $key = 'open';
        }
        $labels = ['none' => '', 'open' => '', 'corrected' => 'Teilweise korrigiert', 'fully_corrected' => 'Vollständig korrigiert', 'cancelled' => 'Storniert'];
        return [
            'key' => $key, 'label' => $labels[$key],
            'amount' => Decimal::money($amount), 'correctedNetTotal' => Decimal::money($corrected), 'remainingNetTotal' => Decimal::money($remaining),
        ];
    }
}
