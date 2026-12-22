<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use Brick\Math\BigDecimal;

/**
 * Gemeinsamer Abrechnungsstand für Aufmaße und Rapporte (Phase 5.5.2.3) – reine Darstellung aus den
 * maßgeblichen Beträgen; gleiche Regeln wie CalightServicesModel.billingStage (services-model.js).
 * Entwürfe reservieren nichts und verändern den Stand nicht. Die interne Zustandslogik bleibt unverändert.
 *
 * Bewusst nicht berechnete Leistungen (Ausbuchung, Phase 5.5.5) sind erledigt, aber kein Umsatz: vollständig
 * nicht berechnet = „Nicht berechnet“, vollständig erledigt aus Abrechnung und Verzicht = „Erledigt“
 * (Aufschlüsselung im Detail). Aufgehobene Ausbuchungen sind wieder verfügbar und zählen nicht.
 */
final class BillingStage
{
    /** @return array{key:string,label:string,detail:string} */
    public static function of(bool $ready, string $billable, string $billed, string $reserved, string $available, string $waived = '0'): array
    {
        [$b, $r, $a, $total, $w] = array_map(static fn (string $value): BigDecimal => BigDecimal::of($value !== '' ? $value : '0'), [$billed, $reserved, $available, $billable, $waived]);
        $euro = static fn (BigDecimal $value): string => number_format((float) (string) $value->toScale(2), 2, ',', '.') . "\u{00A0}€";
        $detail = implode(' · ', array_filter([
            $b->isPositive() ? 'abgerechnet ' . $euro($b) : '', $w->isPositive() ? 'nicht berechnet ' . $euro($w) : '', $r->isPositive() ? 'vorbereitet ' . $euro($r) : '', $a->isPositive() ? 'verfügbar ' . $euro($a) : '',
        ]));
        $stage = static fn (string $key, string $label): array => ['key' => $key, 'label' => $label, 'detail' => $detail];
        if (!$ready) {
            return $stage('pending', 'Noch nicht abrechenbar');
        }
        $done = $b->plus($w);
        if ($done->isPositive() && $done->isGreaterThanOrEqualTo($total) && $r->isZero() && $a->isZero()) {
            return match (true) {
                $w->isZero() => $stage('billed', 'Abgerechnet'),
                $b->isZero() => $stage('waived', 'Nicht berechnet'),
                default => $stage('settled', 'Erledigt'),
            };
        }
        if ($b->isPositive()) {
            return $stage('partly-billed', 'Teilweise abgerechnet');
        }
        if ($r->isPositive()) {
            return $a->isZero() ? $stage('prepared', 'Vorbereitet') : $stage('partly-prepared', 'Teilweise vorbereitet');
        }
        if ($a->isPositive()) {
            return $stage('billable', 'Abrechenbar');
        }
        return $total->isPositive() ? $stage('pending', 'Noch nicht abrechenbar') : $stage('none', 'Nicht abrechenbar');
    }
}
