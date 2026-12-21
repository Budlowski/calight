<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Calculation\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Abrechnungsstand bewerteter Rapportpositionen (Phase 5.4, docs/BILLING_CONCEPT.md Abschnitt 21).
 *
 * Einzige Berechnungsstelle für abrechenbare, reservierte, abgerechnete und noch verfügbare Mengen
 * und Beträge. Bearbeitungsstatus (Rapport) und Abrechnungsstatus (hier) sind getrennt.
 *
 * - abrechenbar: Abrechnungsart „Nach Aufwand“ oder „Pauschal“ mit der abrechenbaren Menge
 *   (ohne Angabe die bewertete Menge); alle anderen Arten sind nicht abrechenbar (Menge 0).
 * - reserviert: Zeilen vorbereiteter Abrechnungen. Entwürfe reservieren nichts.
 * - abgerechnet: Zeilen gebuchter Abrechnungen sowie nachträgliche Zuordnungen (netto, abzüglich Gegenbuchungen).
 *   Ausdrückliche Leistungsfreigaben durch Korrekturen (Phase 5.3) mindern die abgerechnete Menge.
 * - ausgebucht: bewusst nicht berechnet (Ausbuchung, Phase 5.3), abzüglich aufgehobener Ausbuchungen.
 * - verfügbar: abrechenbar − reserviert − abgerechnet − ausgebucht, nie negativ.
 */
final class WorkReportBillingState
{
    public const MODES = [
        'effort' => 'Nach Aufwand', 'flat' => 'Pauschal', 'included' => 'Im Auftrag enthalten', 'warranty' => 'Gewährleistung',
        'goodwill' => 'Kulanz', 'internal' => 'Interne Leistung', 'proof_only' => 'Reiner Leistungsnachweis',
    ];
    public const BILLABLE_MODES = ['effort', 'flat'];
    public const STATUS_LABELS = [
        'not_evaluated' => 'Noch nicht bewertet', 'billable' => 'Abrechenbar', 'partial' => 'Teilweise abgerechnet',
        'prepared' => 'Zur Abrechnung vorbereitet', 'billed' => 'Vollständig abgerechnet', 'not_billable' => 'Nicht abrechenbar',
        'included' => 'Vertraglich enthalten', 'waived' => 'Ausgebucht (nicht berechnet)',
    ];

    public static function mode(array $item, string $reportMode): string
    {
        $mode = $item['billing_mode'] ?? null;
        return is_string($mode) && $mode !== '' ? $mode : $reportMode;
    }

    /** Abrechenbare Menge einer Position. @param array<string,mixed> $item */
    public static function billableQuantity(array $item, string $reportMode): BigDecimal
    {
        if (!in_array(self::mode($item, $reportMode), self::BILLABLE_MODES, true)) {
            return BigDecimal::zero();
        }
        $quantity = $item['billable_quantity'] ?? null;
        return BigDecimal::of($quantity !== null && $quantity !== '' ? (string) $quantity : (string) $item['quantity']);
    }

    public static function amount(BigDecimal $quantity, string $unitPrice): BigDecimal
    {
        return $quantity->multipliedBy($unitPrice)->toScale(Decimal::MONEY_SCALE, RoundingMode::HalfUp);
    }

    /**
     * Stand einer Position.
     *
     * @param array<string,mixed> $item work_report_billing_items-Zeile
     * @param array{reservedQuantity?:string,reservedAmount?:string,billedQuantity?:string,billedAmount?:string} $usage
     * @return array<string,mixed>
     */
    public static function item(array $item, string $reportMode, array $usage): array
    {
        $mode = self::mode($item, $reportMode);
        $billable = self::billableQuantity($item, $reportMode);
        $reserved = BigDecimal::of($usage['reservedQuantity'] ?? '0');
        $billed = BigDecimal::of($usage['billedQuantity'] ?? '0');
        $waived = BigDecimal::of($usage['waivedQuantity'] ?? '0');
        $available = $billable->minus($reserved)->minus($billed)->minus($waived);
        if ($available->isNegative()) {
            $available = BigDecimal::zero();
        }
        $price = (string) $item['unit_price'];
        return [
            'id' => (string) $item['id'],
            'mode' => $mode,
            'modeLabel' => self::MODES[$mode] ?? $mode,
            'description' => (string) $item['description'],
            'unit' => (string) $item['unit'],
            'unitPrice' => $price,
            'quantity' => (string) $item['quantity'],
            'evaluatedAmount' => Decimal::money(BigDecimal::of((string) $item['line_total'])),
            'billableQuantity' => self::quantity($billable),
            'billableAmount' => Decimal::money(self::amount($billable, $price)),
            'reservedQuantity' => self::quantity($reserved),
            'reservedAmount' => Decimal::money(BigDecimal::of($usage['reservedAmount'] ?? '0')),
            'billedQuantity' => self::quantity($billed),
            'billedAmount' => Decimal::money(BigDecimal::of($usage['billedAmount'] ?? '0')),
            'waivedQuantity' => self::quantity($waived),
            'waivedAmount' => Decimal::money(BigDecimal::of($usage['waivedAmount'] ?? '0')),
            'availableQuantity' => self::quantity($available),
            'availableAmount' => Decimal::money(self::amount($available, $price)),
        ];
    }

    /**
     * Stand eines Rapports aus seinen Positionen.
     *
     * @param list<array<string,mixed>> $items Ergebnisse von item()
     * @return array{status:string,statusLabel:string,evaluatedAmount:string,billableAmount:string,reservedAmount:string,billedAmount:string,waivedAmount:string,availableAmount:string,fullyAvailable:bool}
     */
    public static function report(string $reportStatus, array $items): array
    {
        $sum = static function (string $key) use ($items): BigDecimal {
            $total = BigDecimal::zero();
            foreach ($items as $item) {
                $total = $total->plus((string) $item[$key]);
            }
            return $total;
        };
        $billableQuantity = $sum('billableQuantity');
        $available = $sum('availableQuantity');
        $reserved = $sum('reservedQuantity');
        $billed = $sum('billedQuantity');
        $waived = $sum('waivedQuantity');
        if ($reportStatus !== 'processed') {
            $status = 'not_evaluated';
        } elseif ($billableQuantity->isZero()) {
            $included = $items !== [] && array_filter($items, static fn (array $item): bool => $item['mode'] !== 'included') === [];
            $status = $included ? 'included' : 'not_billable';
        } elseif ($available->isZero()) {
            $status = $reserved->isPositive() ? 'prepared' : ($billed->isZero() && $waived->isPositive() ? 'waived' : 'billed');
        } elseif ($reserved->isPositive() || $billed->isPositive() || $waived->isPositive()) {
            $status = 'partial';
        } else {
            $status = 'billable';
        }
        return [
            'status' => $status,
            'statusLabel' => self::STATUS_LABELS[$status],
            'evaluatedAmount' => Decimal::money($sum('evaluatedAmount')),
            'billableAmount' => Decimal::money($sum('billableAmount')),
            'reservedAmount' => Decimal::money($sum('reservedAmount')),
            'billedAmount' => Decimal::money($sum('billedAmount')),
            'waivedAmount' => Decimal::money($sum('waivedAmount')),
            'availableAmount' => Decimal::money($sum('availableAmount')),
            // Vollständig verfügbar: bewertet, abrechenbar und noch nichts reserviert oder abgerechnet.
            'fullyAvailable' => $status === 'billable',
        ];
    }

    private static function quantity(BigDecimal $value): string
    {
        return (string) $value->toScale(Decimal::QUANTITY_SCALE, RoundingMode::HalfUp);
    }
}
