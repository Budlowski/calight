<?php

declare(strict_types=1);

namespace App\Domain\Order;

use App\Domain\Calculation\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Kalkulierte Stunden und Kosten eines Auftrags (Phase 5.4.2) aus den unveränderlichen
 * Kalkulationsständen der Auftragsgrundlage und der angenommenen Nachträge.
 *
 * Interne Kalkulationswerte: Aufrufer zeigen sie nur mit `costs.read`. Fehlt einer Quelle die
 * Kalkulationsauswertung (z. B. ältere Stände), wird das Ergebnis als unvollständig gekennzeichnet
 * und nie als 0 gewertet; ohne jede auswertbare Quelle ist das Budget unbekannt (null).
 */
final class PlannedEffort
{
    /**
     * @param list<array{label:string,basis:?array<string,mixed>}> $sources
     * @return array{hours:?string,costs:?string,complete:bool,costBasisComplete:bool,sources:int,missing:list<string>}
     */
    public static function from(array $sources): array
    {
        $hours = BigDecimal::zero();
        $costs = BigDecimal::zero();
        $known = 0;
        $missing = [];
        $costBasisComplete = true;
        foreach ($sources as $source) {
            $analysis = $source['basis']['calculation']['analysis'] ?? null;
            if (!is_array($analysis) || !isset($analysis['laborHours'], $analysis['totalCosts'])) {
                $missing[] = $source['label'];
                continue;
            }
            $known++;
            $hours = $hours->plus((string) $analysis['laborHours']);
            $costs = $costs->plus((string) $analysis['totalCosts']);
            $costBasisComplete = $costBasisComplete && (bool) ($analysis['complete'] ?? true);
        }
        return [
            'hours' => $known > 0 ? (string) $hours->toScale(Decimal::TIME_SCALE, RoundingMode::HalfUp) : null,
            'costs' => $known > 0 ? Decimal::money($costs) : null,
            'complete' => $known > 0 && $missing === [],
            'costBasisComplete' => $costBasisComplete,
            'sources' => count($sources),
            'missing' => $missing,
        ];
    }

    /**
     * Stundenverbrauch: erfasste / kalkulierte Stunden in Prozent; ohne positives Budget nicht bestimmbar.
     */
    public static function consumption(?string $planned, string $actual): ?string
    {
        if ($planned === null || !BigDecimal::of($planned)->isPositive()) {
            return null;
        }
        return (string) BigDecimal::of($actual)->multipliedBy(100)->dividedBy($planned, Decimal::PERCENT_SCALE, RoundingMode::HalfUp);
    }
}
