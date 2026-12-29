<?php

declare(strict_types=1);

namespace App\Application;

use PDO;

/**
 * Abschlussprüfung eines Auftrags (Phase 5.5.5, BILLING_MEASUREMENT_CONCEPT 9.1 und 25): eine Stelle für den
 * operativen und den kaufmännischen Abschluss, den Abschlussdialog und den Handlungsbedarf.
 *
 * Drei Stufen:
 * - blockers: echte Abschlusshemmnisse; nicht bestätigbar, jeweils mit Weg zur Lösung.
 * - confirm:  offene Vorgänge, die ausdrücklich bestätigt (kaufmännisch: und begründet) werden.
 * - hints:    reine Hinweise; sie verlangen keine Bestätigung.
 *
 * Der operative Abschluss kennt nur bestätigbare Vorgänge – kaufmännisch Offenes verhindert ihn nie.
 * Einträge: key, label (kurz, mit Anzahl), count, target (Ziel im Auftrag, wie im Handlungsbedarf), action.
 */
final class OrderClosureCheck
{
    /** Mengenkennzeichen, die eine ausdrückliche Entscheidung verlangen (Sperre seit 5.5.1). */
    private const UNDECIDED = ['overrun_unclarified', 'overrun_deferred', 'transfer_pending', 'shortfall_pending', 'conflict'];

    /** Ziele und Aktionen der operativen Vorgänge (OrderWorkRules::openItems). */
    private const OPEN_ITEM_TARGETS = [
        'work_reports_draft' => ['execution:work-reports', 'Öffnen'],
        'work_reports_submitted' => ['execution:work-reports', 'Bewerten'],
        'daily_reports' => ['execution:daily-reports', 'Öffnen'],
        'measurements' => ['services:measurements', 'Öffnen'],
        'material_requests' => ['execution:material', 'Öffnen'],
        'purchase_orders' => ['execution:purchase-orders', 'Öffnen'],
    ];

    private ?BillingService $billing = null;

    public function __construct(private readonly PDO $pdo, private readonly ?MeasurementService $measurements = null)
    {
    }

    /** Abrechnungsdaten einbinden (Bootstrap); ohne sie prüft der Abschluss nur Auftragsvorgänge. */
    public function useBilling(BillingService $billing): void
    {
        $this->billing = $billing;
    }

    /**
     * Operativer Abschluss: offene Erfassungsvorgänge sowie offene Mengen und Restleistungen – alles bestätigbar.
     *
     * @param array<string,mixed> $actor
     * @return list<array<string,mixed>>
     */
    public function operative(string $orderId, array $actor): array
    {
        $items = array_map(self::withTarget(...), OrderWorkRules::openItems($this->pdo, $orderId));
        $quantities = $this->quantityCounts($orderId, $actor);
        if ($quantities['undecided'] > 0) {
            $items[] = self::entry('quantities_undecided', 'Mengen ohne Entscheidung (Mehrmengen, Klärungen, Konflikte)', $quantities['undecided'], 'services:lv:overrun_unclarified', 'Prüfen');
        }
        if ($quantities['open'] > 0) {
            $items[] = self::entry('open_remaining', 'Positionen mit offener Restmenge (noch auszuführen oder Mindermenge)', $quantities['open'], 'services:lv:open', 'Prüfen');
        }
        return $items;
    }

    /**
     * Kaufmännischer Abschluss: Sperren, bestätigbare Vorgänge und Hinweise.
     *
     * Die globale Abrechnungsübersicht (Phase 5.8.1) übergibt die bereits berechneten Abrechnungsdaten
     * (BillingService::orderFigures()['facts']), damit je Auftrag nur einmal gerechnet wird.
     *
     * @param array<string,mixed> $actor
     * @param array<string,mixed>|null $facts vorberechnete BillingService::closureFacts()
     * @return array{blockers:list<array<string,mixed>>,confirm:list<array<string,mixed>>,hints:list<array<string,mixed>>}
     */
    public function commercial(string $orderId, array $actor, ?array $facts = null): array
    {
        $blockers = [];
        // Übersicht/Dashboard (PERF-001) übergeben gebündelt geladene Zähler (OrderWorkRules::openItemsFor,
        // billingCountsFor) in $facts['preloaded']; sonst Einzelabfragen – dieselbe Zählregel.
        $preloaded = $facts['preloaded'] ?? null;
        $confirm = array_map(self::withTarget(...), $preloaded['openItems'] ?? OrderWorkRules::openItems($this->pdo, $orderId));
        $hints = [];

        $prepared = $preloaded['prepared'] ?? OrderWorkRules::preparedBillings($this->pdo, $orderId);
        if ($prepared > 0) {
            $blockers[] = self::entry('billing_prepared', self::count($prepared, 'Abrechnung vorbereitet', 'Abrechnungen vorbereitet') . ' – Rechnung erfassen oder Abrechnung verwerfen', $prepared, 'billing', 'Öffnen');
        }
        $drafts = $preloaded['drafts'] ?? $this->draftCount($orderId);
        if ($drafts > 0) {
            $blockers[] = self::entry('billing_drafts', self::count($drafts, 'Abrechnungsentwurf', 'Abrechnungsentwürfe') . ' – fertigstellen oder löschen', $drafts, 'billing', 'Öffnen');
        }
        // Vorberechnet (Übersicht/Dashboard) oder hier ermittelt – dieselbe Zählregel.
        $quantities = $facts['quantities'] ?? null ?: $this->quantityCounts($orderId, $actor);
        if ($quantities['undecided'] > 0) {
            $blockers[] = self::entry('quantities_undecided', self::count($quantities['undecided'], 'Position', 'Positionen') . ' mit Mengen ohne Entscheidung', $quantities['undecided'], 'services:lv:overrun_unclarified', 'Entscheiden');
        }
        if ($quantities['open'] > 0) {
            $confirm[] = self::entry('open_remaining', 'Positionen mit offener Restmenge ohne Mindermengenentscheidung', $quantities['open'], 'services:lv:open', 'Prüfen');
        }

        $facts ??= $this->billing?->closureFacts($orderId, $actor);
        if ($facts !== null) {
            if ($facts['reviewPending']) {
                $blockers[] = self::entry('billing_review', 'Übernommener Abrechnungsstand noch nicht geprüft', 1, 'billing', 'Prüfen');
            }
            if ($facts['overbilledCount'] > 0) {
                $blockers[] = self::entry('overbilled', self::count($facts['overbilledCount'], 'Position', 'Positionen') . ' mehr abgerechnet als ausgeführt – per Rechnungskorrektur bereinigen',
                    $facts['overbilledCount'], 'billing', 'Prüfen');
            }
            // Noch abrechenbare Leistungen: abrechnen oder bewusst „Nicht berechnen“ (Ausbuchung). Nur mit aktivem
            // Abrechnungsmodul – ohne Modul rechnet Calight nichts ab und die Leistungen bleiben ein Hinweis.
            $billable = [];
            if ($facts['measurementCount'] > 0) {
                $billable[] = self::count($facts['measurementCount'], 'Aufmaß', 'Aufmaße') . ' ' . self::money($facts['measurementAvailable']);
            }
            if ($facts['reportCount'] > 0) {
                $billable[] = self::count($facts['reportCount'], 'Rapport', 'Rapporte') . ' ' . self::money($facts['reportAvailable']);
            }
            if ($billable !== []) {
                $entry = self::entry('billable', 'Noch abrechenbar: ' . implode(' · ', $billable) . ' – abrechnen oder „Nicht berechnen“',
                    $facts['measurementCount'] + $facts['reportCount'], 'billing', 'Abrechnen');
                if ($facts['moduleEnabled']) {
                    $blockers[] = $entry;
                } else {
                    $hints[] = ['label' => 'Noch abrechenbar: ' . implode(' · ', $billable) . ' (Abrechnungsmodul deaktiviert)'] + $entry;
                }
            }
            if ($facts['unassignedCount'] > 0) {
                $blockers[] = self::entry('unassigned', self::count($facts['unassignedCount'], 'Rechnung', 'Rechnungen') . ' mit offener Leistungszuordnung – zuordnen oder „Zuordnung vollständig“ bestätigen',
                    $facts['unassignedCount'], 'billing', 'Prüfen');
            }
            if ($facts['unclassifiedCount'] > 0) {
                $blockers[] = self::entry('difference', self::count($facts['unclassifiedCount'], 'Rechnungsdifferenz', 'Rechnungsdifferenzen') . ' noch nicht eingeordnet',
                    $facts['unclassifiedCount'], 'billing', 'Einordnen');
            }
            if ($facts['missingFileCount'] > 0) {
                $hints[] = self::entry('missing_file', 'Bei ' . self::count($facts['missingFileCount'], 'Rechnung', 'Rechnungen') . ' ist kein PDF hinterlegt', $facts['missingFileCount'], 'billing', 'Ansehen');
            }
            if ($facts['openProgress'] !== null) {
                $hints[] = self::entry('open_progress', 'Abschläge ' . self::money($facts['openProgress']) . ' noch nicht mit einer Schlussrechnung verrechnet', 1, 'billing', 'Ansehen');
            }
        }
        return ['blockers' => $blockers, 'confirm' => $confirm, 'hints' => $hints];
    }

    /** @return array{undecided:int,open:int} Positionen mit offenen Mengenentscheidungen bzw. offener Restmenge ohne Entscheidung */
    private function quantityCounts(string $orderId, array $actor): array
    {
        $result = ['undecided' => 0, 'open' => 0];
        if ($this->measurements === null || $actor === []) {
            return $result;
        }
        $type = $this->pdo->prepare('SELECT order_type FROM orders WHERE id = :id');
        $type->execute(['id' => $orderId]);
        if ($type->fetchColumn() !== 'offer') {
            return $result;
        }
        return self::quantityFlags($this->measurements->quantityState($orderId, $actor)['progress']['positions']);
    }

    /**
     * Zählregel der Mengenkennzeichen (ohne Entscheidung bzw. offene Restmenge) aus dem kaufmännischen Mengenstand.
     * Öffentlich, damit PositionBillingService::summary() sie auf denselben, bereits berechneten Stand anwendet
     * (Phase 5.8.2: keine zweite Mengenberechnung je Auftrag in Übersicht und Dashboard).
     *
     * @param array<array-key,array<string,mixed>> $positions OrderProgress-Positionen mit commercial.flags
     * @return array{undecided:int,open:int}
     */
    public static function quantityFlags(array $positions): array
    {
        $result = ['undecided' => 0, 'open' => 0];
        foreach ($positions as $position) {
            $flags = $position['commercial']['flags'] ?? [];
            if (array_intersect(self::UNDECIDED, $flags) !== []) {
                $result['undecided']++;
            } elseif (in_array('open_undecided', $flags, true)) {
                $result['open']++;
            }
        }
        return $result;
    }

    private function draftCount(string $orderId): int
    {
        $statement = $this->pdo->prepare("SELECT COUNT(*) FROM billings WHERE order_id = :id AND status = 'draft'");
        $statement->execute(['id' => $orderId]);
        return (int) $statement->fetchColumn();
    }

    /** @param array{key:string,label:string,count:int} $item @return array<string,mixed> */
    private static function withTarget(array $item): array
    {
        [$target, $action] = self::OPEN_ITEM_TARGETS[$item['key']] ?? ['overview', 'Ansehen'];
        return $item + ['target' => $target, 'action' => $action];
    }

    /** @return array<string,mixed> */
    private static function entry(string $key, string $label, int $count, string $target, string $action): array
    {
        return ['key' => $key, 'label' => $label, 'count' => $count, 'target' => $target, 'action' => $action];
    }

    private static function count(int $count, string $one, string $many): string
    {
        return $count . ' ' . ($count === 1 ? $one : $many);
    }

    private static function money(string $value): string
    {
        // Exakt (BigDecimal, kaufmännisch gerundet) statt über float (CODE-006).
        return (new \App\Infrastructure\Pdf\PdfNumberFormatter())->money($value);
    }
}
