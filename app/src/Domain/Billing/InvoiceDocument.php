<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Calculation\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeImmutable;

/**
 * Eigene Rechnung (Phase 5.7.3): Steuerbehandlung, Rechnungsabschluss und Pflichthinweise – ohne Datenbank.
 *
 * Die Beträge stammen ausschließlich aus der vorbereiteten Abrechnung (Leistungsaufstellung, finalView).
 * Hier wird nur die Umsatzsteuer ergänzt: je Betrag Netto × Satz, kaufmännisch auf Cent gerundet. In der
 * Schlussrechnung wird die Steuer der Gesamtleistung berechnet und die Steuer jeder früheren Rechnung und
 * jedes verrechneten Abschlags abgesetzt (§ 14 Abs. 5 UStG); die verbleibende Steuer ist die Differenz.
 * Dadurch ergeben Gesamtleistung − Abzüge exakt den Zahlbetrag, auch wenn die Einzelrundungen um einen Cent
 * von „Restbetrag × Satz“ abweichen.
 *
 * Steuerschuldnerschaft des Leistungsempfängers und Kleinunternehmerregelung sind eigene Behandlungen mit
 * Pflichthinweis, kein Steuersatz von 0 %.
 */
final class InvoiceDocument
{
    public const TAX_MODES = [
        'standard' => 'Umsatzsteuer ausweisen',
        'reverse_charge' => 'Steuerschuldnerschaft des Leistungsempfängers (§ 13b UStG)',
        'small_business' => 'Kleinunternehmerregelung (§ 19 UStG)',
    ];
    public const RECIPIENT_TYPES = [
        'business' => 'Unternehmer bzw. juristische Person',
        'consumer' => 'Privatperson',
    ];
    public const LABELS = ['invoice' => 'Rechnung', 'partial' => 'Teilrechnung', 'progress' => 'Abschlagsrechnung', 'final' => 'Schlussrechnung'];
    public const CORRECTION_LABELS = ['credit' => 'Rechnungskorrektur', 'cancellation' => 'Stornorechnung'];
    /** Unterstützte Belegarten der eigenen Rechnungserstellung. */
    public const KINDS = ['invoice', 'partial', 'progress', 'final'];
    public const MAX_PAYMENT_DAYS = 365;

    /** Umsatzsteuer eines Nettobetrags (nur bei regulärer Besteuerung), kaufmännisch auf Cent gerundet. */
    public static function tax(BigDecimal|string $net, string $mode, string $rate): BigDecimal
    {
        if ($mode !== 'standard') {
            return BigDecimal::zero()->toScale(2);
        }
        return BigDecimal::of($net)->multipliedBy($rate)->dividedBy('100', Decimal::MONEY_SCALE, RoundingMode::HalfUp);
    }

    /**
     * Rechnungsabschluss mit Netto, Steuer und Brutto je Zeile.
     *
     * Rechnung, Teilrechnung, Abschlag: eine Zeile über den Rechnungsbetrag. Schlussrechnung: Gesamtleistung,
     * jede frühere Rechnung und jeder verrechnete Abschlag (negativ), Zahlbetrag.
     *
     * Ist für einen früheren Beleg der Steuerbetrag festgeschrieben (eigene Rechnung samt Korrekturen bzw.
     * erfasster Bruttobetrag, Phase 5.7.3.1), wird genau dieser Betrag abgesetzt („tax“); sonst Netto × Satz.
     *
     * @param list<array{label:string,net:string,tax?:?string}> $previous frühere Rechnungen (wirksamer Nettobetrag, positiv)
     * @param list<array{label:string,net:string,tax?:?string}> $deductions verrechnete Abschläge (Nettobetrag, positiv)
     * @return array{rows:list<array{label:string,net:string,tax:string,gross:string,style:string}>,net:string,tax:string,gross:string}
     */
    public static function closing(string $kind, string $mode, string $rate, string $totalNet, array $previous = [], array $deductions = []): array
    {
        $total = BigDecimal::of($totalNet);
        $totalTax = self::tax($total, $mode, $rate);
        $row = static fn (string $label, BigDecimal $net, BigDecimal $tax, string $style): array => [
            'label' => $label, 'net' => Decimal::money($net), 'tax' => Decimal::money($tax), 'gross' => Decimal::money($net->plus($tax)), 'style' => $style,
        ];
        if ($kind !== 'final') {
            return ['rows' => [$row(self::LABELS[$kind] ?? 'Rechnung', $total, $totalTax, 'total')],
                'net' => Decimal::money($total), 'tax' => Decimal::money($totalTax), 'gross' => Decimal::money($total->plus($totalTax))];
        }
        $rows = [$row('Gesamtleistung', $total, $totalTax, 'subtotal')];
        $net = $total;
        $tax = $totalTax;
        foreach ([...$previous, ...$deductions] as $entry) {
            $value = BigDecimal::of($entry['net']);
            $entryTax = $mode === 'standard' && isset($entry['tax']) && is_string($entry['tax']) ? BigDecimal::of($entry['tax'])->toScale(2) : self::tax($value, $mode, $rate);
            $rows[] = $row($entry['label'], $value->negated(), $entryTax->negated(), 'normal');
            $net = $net->minus($value);
            $tax = $tax->minus($entryTax);
        }
        $rows[] = $row('Zahlbetrag', $net, $tax, 'total');
        return ['rows' => $rows, 'net' => Decimal::money($net), 'tax' => Decimal::money($tax), 'gross' => Decimal::money($net->plus($tax))];
    }

    /**
     * Betrag eines Korrekturbelegs. Ein vollständiges Storno eines unveränderten Belegs übernimmt dessen
     * Steuerbetrag exakt (kein Rundungsunterschied); sonst Netto × Satz.
     *
     * @param array{net:string,tax:string}|null $mirror Beträge des Ursprungsbelegs, falls vollständig storniert
     * @return array{net:string,tax:string,gross:string}
     */
    public static function correctionAmounts(string $net, string $mode, string $rate, int $sign, ?array $mirror = null): array
    {
        $value = BigDecimal::of($net);
        $tax = $mirror !== null && BigDecimal::of($mirror['net'])->isEqualTo($value) ? BigDecimal::of($mirror['tax']) : self::tax($value, $mode, $rate);
        $value = $value->multipliedBy($sign);
        $tax = $tax->multipliedBy($sign);
        return ['net' => Decimal::money($value), 'tax' => Decimal::money($tax), 'gross' => Decimal::money($value->plus($tax))];
    }

    /** Pflichthinweis der Steuerbehandlung (leer bei regulärer Besteuerung). */
    public static function taxNote(string $mode): string
    {
        return match ($mode) {
            'reverse_charge' => 'Steuerschuldnerschaft des Leistungsempfängers: Die Umsatzsteuer für diese Leistung schuldet der Leistungsempfänger (§ 13b UStG).',
            'small_business' => 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet (Steuerbefreiung für Kleinunternehmer).',
            default => '',
        };
    }

    /** Hinweis auf die Aufbewahrungspflicht des Leistungsempfängers (§ 14 Abs. 4 Satz 1 Nr. 9 UStG). */
    public static function retentionNote(): string
    {
        return 'Bitte bewahren Sie diese Rechnung zwei Jahre lang auf. Als Privatperson sind Sie bei Leistungen im Zusammenhang mit einem Grundstück dazu gesetzlich verpflichtet (§ 14b Abs. 1 Satz 5 UStG).';
    }

    /** Beschriftung der Steuerspalte bzw. -zeile. */
    public static function taxLabel(string $mode, string $rate): string
    {
        return $mode === 'standard' ? 'Umsatzsteuer ' . self::rateText($rate) . ' %' : 'Umsatzsteuer';
    }

    /** „19“ bzw. „7“ statt „19.00“; Nachkommastellen nur, wenn vorhanden („10,7“). */
    public static function rateText(string $rate): string
    {
        $text = rtrim(rtrim((string) BigDecimal::of($rate)->toScale(2, RoundingMode::HalfUp), '0'), '.');
        return str_replace('.', ',', $text);
    }

    /** Werden frühere Belege oder Abschläge verrechnet? Sonst genügt ein kompakter Summenblock. */
    public static function hasSettlement(array $totals): bool
    {
        return count($totals['rows'] ?? []) > 2;
    }

    /** IBAN lesefreundlich in Vierergruppen („DE12 3456 7890 …“); andere Angaben unverändert. */
    public static function formatIban(string $iban): string
    {
        $compact = strtoupper((string) preg_replace('/\s+/', '', $iban));
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{8,30}$/', $compact) !== 1) {
            return trim($iban);
        }
        return trim(chunk_split($compact, 4, ' '));
    }

    /** Fälligkeit: Rechnungsdatum + Zahlungsziel in Tagen. */
    public static function dueDate(string $invoiceDate, int $days): string
    {
        return (new DateTimeImmutable($invoiceDate))->modify('+' . max(0, $days) . ' days')->format('Y-m-d');
    }
}
