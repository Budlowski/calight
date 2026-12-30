<?php

declare(strict_types=1);

namespace App\Application;

use PDO;

/**
 * Zentrale fachliche Regeln „Was darf an einem Auftrag in welchem Zustand geschehen?“
 * (Systemaudit F-01/F-02, Phase 5.1). Alle Module verwenden ausschließlich diese Klasse.
 *
 * Seit Phase 5.1 (Migration 0065) sind operativer Status und kaufmännischer Abschluss getrennt:
 * operativ Offen → In Bearbeitung → Abgeschlossen; kaufmännisch offen oder abgeschlossen
 * (vollständig abgerechnet, keine Abrechnung erforderlich, Altbestand aus „Abgerechnet“).
 * Der frühere Status `invoiced` wird nie mehr gesetzt (Trigger) und entspricht „Abgeschlossen +
 * kaufmännisch abgeschlossen“.
 *
 * 1. Neue Leistungserfassung (neue manuelle Zeitbuchung auf den Auftrag, neuer Rapport bzw.
 *    Zuordnung, neuer Tagesbericht bzw. Zuordnung, neues Aufmaß, neue Materialanforderung):
 *    nur „Offen“ und „In Bearbeitung“ (acceptsNewWork).
 * 2. Bearbeitung bestehender Entwürfe und Korrektur historischer Nachweise (Einreichen eines
 *    bereits zugeordneten Entwurfs, Korrekturrapport, Aufmaßkorrektur, Rapportbewertung,
 *    Nachträge): zusätzlich „Abgeschlossen“, nie nach dem kaufmännischen Abschluss
 *    (acceptsChanges). Bestehende Daten werden nie verändert, weil sich ein Zustand ändert.
 * 3. Kaufmännische Nachbearbeitung der Beschaffung (Lieferantenrechnungen, Gutschriften,
 *    Lieferungen, Zahlungen, Kostenkorrekturen, Bestellungen) und Auftragsstammdaten:
 *    unabhängig vom Zustand zulässig.
 *
 * Statuswechsel: vorwärts Offen → In Bearbeitung → Abgeschlossen (orders.write); vor
 * „Abgeschlossen“ und vor dem kaufmännischen Abschluss werden offene Vorgänge angezeigt und müssen
 * ausdrücklich bestätigt werden. Rücknahme „Abgeschlossen → In Bearbeitung“ nur Administratoren mit
 * Begründung und erst nach Wiedereröffnung der Abrechnung. Kaufmännischer Abschluss mit
 * billing.close, Wiedereröffnung nur Administratoren mit Begründung. Die Datenbank sichert die
 * Sperren zusätzlich per Trigger ab (calight_order_billing_closed).
 */
final class OrderWorkRules
{
    public const NEW_WORK_STATUSES = ['open', 'in_progress'];
    public const CHANGE_STATUSES = ['open', 'in_progress', 'completed'];
    public const FORWARD = ['open' => 'in_progress', 'in_progress' => 'completed'];
    public const REVERT = ['completed' => 'in_progress'];
    /**
     * RC-009: Offene Regieaufträge dürfen direkt operativ abgeschlossen werden (z. B. nachträglich erfasste, bereits
     * erledigte Regiearbeiten); eine Freigabe für Monteure („In Bearbeitung“) wird nicht erzwungen. Die
     * Abschlussprüfung offener Vorgänge gilt unverändert; eine Abrechnung ändert den Status nie.
     */
    public const DIRECT_COMPLETION_TYPES = ['regie'];
    /** Vor diesen Zielstatus werden offene Vorgänge geprüft. */
    public const CHECK_OPEN_ITEMS = ['completed'];

    /** Operative Status (sichtbare Bezeichnungen). `invoiced` nur noch für historische Verlaufseinträge. */
    public const STATUS_LABELS = ['open' => 'Offen', 'in_progress' => 'In Bearbeitung', 'completed' => 'Abgeschlossen'];
    public const HISTORICAL_STATUS_LABELS = ['invoiced' => 'Abgerechnet (bisheriger Status)'];

    /** Arten des kaufmännischen Abschlusses; `legacy` entsteht nur durch Migration 0065. */
    public const CLOSURE_KINDS = [
        'complete' => 'Vollständig abgerechnet',
        'no_billing' => 'Keine Abrechnung erforderlich',
        'legacy' => 'Abgeschlossen (Altbestand)',
    ];
    public const CLOSABLE_KINDS = ['complete', 'no_billing'];
    public const BILLING_OPEN_LABEL = 'Kaufmännisch offen';

    /**
     * Zulässige Zielstatus vorwärts für eine Auftragszeile (order_type/orderType, status).
     *
     * @param array<string,mixed> $order
     * @return list<string>
     */
    public static function forwardTargets(array $order): array
    {
        $status = (string) ($order['status'] ?? '');
        $targets = isset(self::FORWARD[$status]) ? [self::FORWARD[$status]] : [];
        $type = (string) ($order['order_type'] ?? $order['orderType'] ?? '');
        if ($status === 'open' && in_array($type, self::DIRECT_COMPLETION_TYPES, true)) {
            $targets[] = 'completed';
        }
        return $targets;
    }

    /** @param array<string,mixed>|string $order Auftragszeile/-daten oder (nur für neue Leistungen) der Status */
    public static function acceptsNewWork(array|string $order): bool
    {
        $status = is_array($order) ? (string) ($order['status'] ?? '') : $order;
        return in_array($status, self::NEW_WORK_STATUSES, true);
    }

    /**
     * Bestehende Entwürfe einreichen, Nachweise korrigieren, bewerten, Nachträge: nur bei
     * operativ offenen, laufenden oder abgeschlossenen und kaufmännisch offenen Aufträgen.
     *
     * @param array<string,mixed> $order Auftragszeile (billing_closed_at) oder Auftragsdaten (billingClosedAt)
     */
    public static function acceptsChanges(array $order): bool
    {
        return in_array((string) ($order['status'] ?? ''), self::CHANGE_STATUSES, true) && !self::isBillingClosed($order);
    }

    /**
     * Kaufmännisch abgeschlossen? Fehlt die Angabe, ist das ein Programmierfehler (keine stille
     * Annahme „offen“, damit keine Sperre unbemerkt entfällt).
     *
     * @param array<string,mixed> $order
     */
    public static function isBillingClosed(array $order): bool
    {
        if (($order['status'] ?? null) === 'invoiced') {
            return true;
        }
        foreach (['billing_closed_at', 'billingClosedAt'] as $key) {
            if (array_key_exists($key, $order)) {
                return $order[$key] !== null && $order[$key] !== '';
            }
        }
        throw new \LogicException('Der kaufmännische Abschluss des Auftrags wurde nicht geladen.');
    }

    /** @param array<string,mixed> $order */
    public static function canCloseBilling(array $order): bool
    {
        return ($order['status'] ?? null) === 'completed' && !self::isBillingClosed($order);
    }

    /** @param array<string,mixed> $order */
    public static function newWorkMessage(array $order): string
    {
        return sprintf('Der Auftrag %s ist %s und nimmt keine neuen Leistungen auf.', (string) ($order['order_number'] ?? $order['orderNumber'] ?? ''),
            self::isBillingClosedSafe($order) ? 'kaufmännisch abgeschlossen' : 'abgeschlossen');
    }

    /** @param array<string,mixed> $order */
    public static function changesMessage(array $order): string
    {
        return sprintf('Der Auftrag %s ist kaufmännisch abgeschlossen. Leistungsnachweise, Bewertungen und Nachträge können nicht mehr eingereicht, geändert oder korrigiert werden; ein Administrator kann die Abrechnung wieder öffnen.',
            (string) ($order['order_number'] ?? $order['orderNumber'] ?? ''));
    }

    /** Meldung für Datenbanksperren (Trigger calight_order_billing_closed). */
    public const CLOSED_MESSAGE = 'Der Auftrag ist kaufmännisch abgeschlossen. Leistungsnachweise, Bewertungen und Nachträge können nicht mehr eingereicht, geändert oder korrigiert werden; ein Administrator kann die Abrechnung wieder öffnen.';

    /** @param array<string,mixed> $order */
    private static function isBillingClosedSafe(array $order): bool
    {
        try {
            return self::isBillingClosed($order);
        } catch (\LogicException) {
            return false;
        }
    }

    /**
     * Offene Vorgänge eines Auftrags (nur Anzeige und Bestätigung; es wird nichts abgeschlossen
     * oder storniert).
     *
     * @return list<array{key:string,label:string,count:int}>
     */
    public static function openItems(PDO $pdo, string $orderId): array
    {
        return self::openItemsFor($pdo, [$orderId])[$orderId] ?? [];
    }

    /** Zählabfragen der offenen Vorgänge (eine Stelle für Einzel- und Sammelabruf). */
    private const OPEN_ITEM_QUERIES = [
        'work_reports_draft' => ["SELECT order_id, COUNT(*) FROM work_reports WHERE order_id IN (%s) AND status = 'draft' GROUP BY order_id", 'Rapportentwürfe'],
        'work_reports_submitted' => ["SELECT order_id, COUNT(*) FROM work_reports WHERE order_id IN (%s) AND status = 'submitted' AND superseded_by_id IS NULL GROUP BY order_id", 'Eingereichte, noch nicht bewertete Rapporte'],
        'daily_reports' => ["SELECT order_id, COUNT(*) FROM daily_reports WHERE order_id IN (%s) AND status IN ('draft', 'submitted', 'reopened') GROUP BY order_id", 'Tagesberichte (Entwurf, eingereicht oder in Korrektur)'],
        'measurements' => ["SELECT order_id, COUNT(*) FROM measurements WHERE order_id IN (%s) AND status = 'draft' GROUP BY order_id", 'Aufmaßentwürfe'],
        'material_requests' => ["SELECT order_id, COUNT(*) FROM material_requests WHERE order_id IN (%s) AND status = 'open' GROUP BY order_id", 'Offene Materialanforderungen'],
        'purchase_orders' => ["SELECT order_id, COUNT(*) FROM purchase_orders WHERE order_id IN (%s) AND status = 'draft' GROUP BY order_id", 'Bestellentwürfe'],
    ];

    /**
     * Offene Vorgänge mehrerer Aufträge gebündelt (PERF-001): je Vorgangsart eine gruppierte Abfrage statt einer je
     * Auftrag. Gleiche Zählregel und Reihenfolge wie openItems().
     *
     * @param list<string> $orderIds
     * @return array<string,list<array{key:string,label:string,count:int}>>
     */
    public static function openItemsFor(PDO $pdo, array $orderIds): array
    {
        $counts = [];
        foreach (array_chunk(array_values(array_unique($orderIds)), 500) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
            foreach (self::OPEN_ITEM_QUERIES as $key => [$sql, $label]) {
                $statement = $pdo->prepare(sprintf($sql, $placeholders));
                $statement->execute($chunk);
                foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$orderId, $count]) {
                    $counts[(string) $orderId][$key] = (int) $count;
                }
            }
        }
        $items = [];
        foreach ($orderIds as $orderId) {
            $items[$orderId] = [];
            foreach (self::OPEN_ITEM_QUERIES as $key => [, $label]) {
                $count = $counts[$orderId][$key] ?? 0;
                if ($count > 0) {
                    $items[$orderId][] = ['key' => $key, 'label' => $label, 'count' => $count];
                }
            }
        }
        return $items;
    }

    /**
     * Abrechnungen je Auftrag und Status gebündelt (PERF-001): vorbereitete und Entwürfe für die kaufmännische
     * Abschlussprüfung vieler Aufträge.
     *
     * @param list<string> $orderIds
     * @return array<string,array{prepared:int,draft:int}>
     */
    public static function billingCountsFor(PDO $pdo, array $orderIds): array
    {
        $result = array_fill_keys($orderIds, ['prepared' => 0, 'draft' => 0]);
        foreach (array_chunk(array_values(array_unique($orderIds)), 500) as $chunk) {
            $statement = $pdo->prepare("SELECT order_id, status, COUNT(*) FROM billings WHERE order_id IN (" . implode(', ', array_fill(0, count($chunk), '?')) . ") AND status IN ('prepared', 'draft') GROUP BY order_id, status");
            $statement->execute($chunk);
            foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$orderId, $status, $count]) {
                $result[(string) $orderId][(string) $status] = (int) $count;
            }
        }
        return $result;
    }

    /**
     * Prüfliste vor dem kaufmännischen Abschluss: dieselben offenen Vorgänge wie vor dem operativen
     * Abschluss (nur Anzeige und Bestätigung; es wird nichts abgeschlossen, bewertet oder ausgebucht).
     * Ab Phase 5.2 zusätzlich Abrechnungsentwürfe (bleiben erhalten, sind danach nicht mehr
     * vorbereitbar). Vorbereitete Abrechnungen ohne erfasste Rechnung sperren den Abschluss [E6]
     * (OrderService::closeBilling, Trigger orders_billing_close_prepared).
     *
     * @return list<array{key:string,label:string,count:int}>
     */
    public static function closureItems(PDO $pdo, string $orderId): array
    {
        $items = self::openItems($pdo, $orderId);
        $statement = $pdo->prepare("SELECT COUNT(*) FROM billings WHERE order_id = :id AND status = 'draft'");
        $statement->execute(['id' => $orderId]);
        $count = (int) $statement->fetchColumn();
        if ($count > 0) {
            $items[] = ['key' => 'billing_drafts', 'label' => 'Abrechnungsentwürfe', 'count' => $count];
        }
        return $items;
    }

    public const PREPARED_BILLINGS_MESSAGE = 'Es gibt vorbereitete Abrechnungen ohne erfasste Rechnung. Bitte zuerst die Rechnung erfassen oder die Abrechnung verwerfen.';

    /** [E6] Vorbereitete Abrechnungen ohne erfassten Beleg verhindern den kaufmännischen Abschluss. */
    /**
     * Automatischer Statuswechsel „Offen“ → „In Bearbeitung“ beim ersten verbindlichen operativen
     * Ereignis (abgeschlossenes Aufmaß, eingereichter Rapport, eingereichter Tagesbericht; Phase 5.4.1).
     * Läuft in der Transaktion des Aufrufers, wirkt nur auf offene Aufträge (atomar über den erwarteten
     * Status) und schreibt einen Verlaufseintrag. Es gibt keine automatische Rückstufung und keinen
     * automatischen Abschluss.
     */
    public static function startExecution(PDO $pdo, string $orderId, ?string $userId, string $reason): bool
    {
        $now = \App\Support\Clock::now();
        $statement = $pdo->prepare("UPDATE orders SET status = 'in_progress', updated_at = :at WHERE id = :id AND status = 'open'");
        $statement->execute(['at' => $now, 'id' => $orderId]);
        if ($statement->rowCount() !== 1) {
            return false;
        }
        $pdo->prepare("INSERT INTO order_status_history(id, order_id, previous_status, new_status, changed_at, changed_by_user_id, change_kind, reason, open_items_json)
            VALUES(:hid, :id, 'open', 'in_progress', :at, :user, 'advance', :reason, '[]')")
            ->execute(['hid' => \App\Support\Uuid::v4(), 'id' => $orderId, 'at' => $now, 'user' => $userId, 'reason' => mb_substr($reason, 0, 500)]);
        return true;
    }

    public static function preparedBillings(PDO $pdo, string $orderId): int
    {
        $statement = $pdo->prepare("SELECT COUNT(*) FROM billings WHERE order_id = :id AND status = 'prepared'");
        $statement->execute(['id' => $orderId]);
        return (int) $statement->fetchColumn();
    }
}
