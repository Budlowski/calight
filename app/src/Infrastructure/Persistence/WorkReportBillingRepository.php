<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use Brick\Math\BigDecimal;
use PDO;

/**
 * Lesezugriffe und Zuordnungen der Rapportabrechnung (Phase 5.4). Die Berechnung erfolgt
 * ausschließlich in App\Domain\Billing\WorkReportBillingState.
 */
final readonly class WorkReportBillingRepository
{
    private const REPORT = "w.id, w.report_number, w.status, w.billing_mode, w.order_id, w.customer_id, w.work_date, COALESCE(w.work_date_to, w.work_date) AS work_date_to,
        w.description, w.net_total, w.superseded_by_id, w.correction_of_id, w.submitted_at, w.processed_at,
        (SELECT MIN(l.work_date) FROM work_report_labor l WHERE l.report_id = w.id AND l.work_date IS NOT NULL) AS labor_from,
        (SELECT MAX(l.work_date) FROM work_report_labor l WHERE l.report_id = w.id AND l.work_date IS NOT NULL) AS labor_to";

    public function __construct(private PDO $pdo)
    {
    }

    /** Eingereichte und bewertete Rapporte eines Auftrags (auch ersetzte Fassungen). @return list<array<string,mixed>> */
    public function reportsForOrder(string $orderId): array
    {
        $statement = $this->pdo->prepare('SELECT ' . self::REPORT . " FROM work_reports w WHERE w.order_id = :order AND w.status IN ('submitted', 'processed')
            ORDER BY w.work_date, w.report_number");
        $statement->execute(['order' => $orderId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<string> $ids @return array<string,array<string,mixed>> */
    public function reports(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $statement = $this->pdo->prepare('SELECT ' . self::REPORT . ' FROM work_reports w WHERE w.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $statement->execute(array_values($ids));
        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(string) $row['id']] = $row;
        }
        return $result;
    }

    /** Bewertungspositionen je Rapport. @param list<string> $reportIds @return array<string,list<array<string,mixed>>> */
    public function items(array $reportIds): array
    {
        if ($reportIds === []) {
            return [];
        }
        $statement = $this->pdo->prepare('SELECT * FROM work_report_billing_items WHERE report_id IN (' . implode(',', array_fill(0, count($reportIds), '?')) . ') ORDER BY report_id, sort_order, id');
        $statement->execute(array_values($reportIds));
        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(string) $row['report_id']][] = $row;
        }
        return $result;
    }

    /** Eine Bewertungsposition samt Rapport. @return array<string,mixed>|null */
    public function item(string $itemId): ?array
    {
        $statement = $this->pdo->prepare('SELECT i.*, w.report_number, w.status AS report_status, w.billing_mode AS report_billing_mode, w.order_id AS report_order_id,
            w.superseded_by_id, w.correction_of_id FROM work_report_billing_items i JOIN work_reports w ON w.id = i.report_id WHERE i.id = :id');
        $statement->execute(['id' => $itemId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Verbrauch je Position: reserviert (vorbereitet), abgerechnet (gebucht + Zuordnungen netto,
     * abzüglich ausdrücklicher Leistungsfreigaben durch Korrekturen, Phase 5.3) und ausgebucht
     * (Ausbuchung „nicht berechnet“, abzüglich aufgehobener Ausbuchungen). Entwürfe und verworfene
     * Abrechnungen zählen nicht.
     *
     * @param list<string> $itemIds
     * @return array<string,array{reservedQuantity:string,reservedAmount:string,billedQuantity:string,billedAmount:string,waivedQuantity:string,waivedAmount:string}>
     */
    public function usage(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($itemIds), '?'));
        $result = [];
        $lines = $this->pdo->prepare("SELECT l.work_report_billing_item_id AS item_id, b.status, b.kind, l.quantity, l.line_total FROM billing_lines l JOIN billings b ON b.id = l.billing_id
            WHERE l.line_kind = 'work_report_item' AND b.status IN ('prepared', 'booked') AND l.work_report_billing_item_id IN ({$marks})");
        $lines->execute(array_values($itemIds));
        foreach ($lines->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = $row['status'] === 'prepared' ? 'reserved' : ($row['kind'] === 'write_off' ? 'waived' : 'billed');
            self::add($result, (string) $row['item_id'], $key, (string) ($row['quantity'] ?? '0'), (string) $row['line_total'], false);
        }
        $allocations = $this->pdo->prepare("SELECT work_report_billing_item_id AS item_id, direction, quantity, amount FROM billing_allocations WHERE work_report_billing_item_id IN ({$marks})");
        $allocations->execute(array_values($itemIds));
        foreach ($allocations->fetchAll(PDO::FETCH_ASSOC) as $row) {
            self::add($result, (string) $row['item_id'], 'billed', (string) $row['quantity'], (string) $row['amount'], $row['direction'] === 'reverse');
        }
        $releases = $this->pdo->prepare("SELECT r.work_report_billing_item_id AS item_id, r.direction, r.quantity, r.amount, s.kind AS source_kind FROM billing_releases r
            JOIN billings s ON s.id = r.source_billing_id WHERE r.target_kind = 'work_report_item' AND r.work_report_billing_item_id IN ({$marks})");
        $releases->execute(array_values($itemIds));
        foreach ($releases->fetchAll(PDO::FETCH_ASSOC) as $row) {
            self::add($result, (string) $row['item_id'], $row['source_kind'] === 'write_off' ? 'waived' : 'billed', (string) $row['quantity'], (string) $row['amount'], $row['direction'] === 'release');
        }
        return $result;
    }

    /** @param array<string,array<string,string>> $result */
    private static function add(array &$result, string $itemId, string $key, string $quantity, string $amount, bool $negative): void
    {
        $entry = $result[$itemId] ?? ['reservedQuantity' => '0', 'reservedAmount' => '0', 'billedQuantity' => '0', 'billedAmount' => '0', 'waivedQuantity' => '0', 'waivedAmount' => '0'];
        $sign = $negative ? -1 : 1;
        $entry[$key . 'Quantity'] = (string) BigDecimal::of($entry[$key . 'Quantity'])->plus(BigDecimal::of($quantity)->multipliedBy($sign));
        $entry[$key . 'Amount'] = (string) BigDecimal::of($entry[$key . 'Amount'])->plus(BigDecimal::of($amount)->multipliedBy($sign));
        $result[$itemId] = $entry;
    }

    /**
     * Abrechnungen mit Bezug zu Rapporten (Zeilen oder Zuordnungen), für die Anzeige am Rapport.
     *
     * @param list<string> $reportIds
     * @return list<array<string,mixed>>
     */
    public function billingsForReports(array $reportIds): array
    {
        if ($reportIds === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($reportIds), '?'));
        $statement = $this->pdo->prepare("SELECT b.id, b.billing_number, b.status, b.kind, b.title, b.external_number, b.external_date, b.origin,
                src.work_report_id, src.source, group_concat(src.amount, '|') AS amounts
            FROM (
                SELECT l.billing_id, l.work_report_id, 'line' AS source, l.line_total AS amount FROM billing_lines l
                    WHERE l.line_kind = 'work_report_item' AND l.work_report_id IN ({$marks})
                UNION ALL
                SELECT a.billing_id, a.work_report_id, 'allocation' AS source,
                    CASE a.direction WHEN 'reverse' THEN '-' || a.amount ELSE a.amount END AS amount FROM billing_allocations a WHERE a.work_report_id IN ({$marks})
                UNION ALL
                SELECT r.billing_id, r.work_report_id, 'release' AS source,
                    CASE r.direction WHEN 'release' THEN '-' || r.amount ELSE r.amount END AS amount FROM billing_releases r WHERE r.work_report_id IN ({$marks})
            ) src JOIN billings b ON b.id = src.billing_id
            GROUP BY b.id, src.work_report_id, src.source ORDER BY b.created_at");
        $statement->execute([...array_values($reportIds), ...array_values($reportIds), ...array_values($reportIds)]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Offene Entwürfe eines Auftrags, in die Rapporte übernommen werden können. @return list<array<string,mixed>> */
    public function openDrafts(string $orderId): array
    {
        $statement = $this->pdo->prepare("SELECT b.id, b.title, b.kind, b.created_at, b.updated_at, (SELECT COUNT(*) FROM billing_lines l WHERE l.billing_id = b.id) AS line_count
            FROM billings b WHERE b.order_id = :order AND b.status = 'draft' AND b.origin = 'prepared' AND b.kind IN ('invoice', 'partial', 'final') ORDER BY b.updated_at DESC");
        $statement->execute(['order' => $orderId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Ist ein Vorgänger der Korrekturkette bereits reserviert oder abgerechnet (E13)? Liefert
     * Rapportnummern und Betrag, sonst null.
     *
     * @return array{numbers:list<string>,amount:string}|null
     */
    public function predecessorUsage(?string $correctionOfId): ?array
    {
        $amount = BigDecimal::zero();
        $numbers = [];
        $seen = [];
        $find = $this->pdo->prepare('SELECT report_number, correction_of_id FROM work_reports WHERE id = :id');
        while ($correctionOfId !== null && !isset($seen[$correctionOfId])) {
            $seen[$correctionOfId] = true;
            $find->execute(['id' => $correctionOfId]);
            $row = $find->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                break;
            }
            $used = false;
            foreach ($this->billingsForReports([$correctionOfId]) as $billing) {
                if ($billing['source'] === 'line' && !in_array($billing['status'], ['prepared', 'booked'], true)) {
                    continue;
                }
                $used = true;
                foreach (explode('|', (string) $billing['amounts']) as $value) {
                    $amount = $amount->plus($value);
                }
            }
            if ($used) {
                $numbers[] = (string) $row['report_number'];
            }
            $correctionOfId = $row['correction_of_id'] !== null ? (string) $row['correction_of_id'] : null;
        }
        return $numbers === [] ? null : ['numbers' => $numbers, 'amount' => (string) $amount->toScale(2)];
    }

    /** @param array<string,mixed> $row */
    public function insertAllocation(array $row): void
    {
        $columns = array_keys($row);
        $this->pdo->prepare('INSERT INTO billing_allocations (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')')->execute($row);
    }

    /** @return array<string,mixed>|null */
    public function allocation(string $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT a.*, EXISTS (SELECT 1 FROM billing_allocations r WHERE r.reverses_allocation_id = a.id) AS reversed
            FROM billing_allocations a WHERE a.id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** Zuordnungen eines Belegs mit Rapport und Benutzer. @return list<array<string,mixed>> */
    public function allocationsForBilling(string $billingId): array
    {
        $statement = $this->pdo->prepare('SELECT a.*, w.report_number, i.description AS item_description, i.unit, u.display_name AS user_name,
                EXISTS (SELECT 1 FROM billing_allocations r WHERE r.reverses_allocation_id = a.id) AS reversed
            FROM billing_allocations a JOIN work_reports w ON w.id = a.work_report_id JOIN users u ON u.id = a.user_id
            LEFT JOIN work_report_billing_items i ON i.id = a.work_report_billing_item_id WHERE a.billing_id = :id ORDER BY a.created_at, a.id');
        $statement->execute(['id' => $billingId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Zugeordnete Nettobeträge je Beleg eines Auftrags (für BillingCalculator). @return array<string,string> */
    public function allocatedByBilling(string $orderId): array
    {
        $statement = $this->pdo->prepare("SELECT billing_id, group_concat(CASE direction WHEN 'reverse' THEN '-' || amount ELSE amount END, '|') AS amounts
            FROM billing_allocations WHERE order_id = :order GROUP BY billing_id");
        $statement->execute(['order' => $orderId]);
        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $total = BigDecimal::zero();
            foreach (explode('|', (string) $row['amounts']) as $value) {
                $total = $total->plus($value);
            }
            $result[(string) $row['billing_id']] = (string) $total;
        }
        return $result;
    }

    /**
     * Leistungsverbrauch eines gebuchten Belegs je Rapportposition (Belegzeilen und Zuordnungen netto)
     * und bisher freigegebene Menge (Freigaben abzüglich Wiederbelastungen) – Grundlage der
     * Leistungsfreigabe durch Korrekturen (Phase 5.3).
     *
     * @return list<array{itemId:string,reportId:string,reportNumber:string,description:string,unit:string,unitPrice:string,consumedQuantity:string,consumedAmount:string,releasedQuantity:string,releasedAmount:string}>
     */
    public function consumption(string $billingId): array
    {
        $statement = $this->pdo->prepare("SELECT src.item_id, i.report_id, w.report_number, i.description, i.unit, i.unit_price, src.kind, src.quantity, src.amount
            FROM (
                SELECT l.work_report_billing_item_id AS item_id, 'consumed' AS kind, l.quantity, l.line_total AS amount, l.sort_order AS sort FROM billing_lines l
                    WHERE l.billing_id = :a AND l.line_kind = 'work_report_item'
                UNION ALL
                SELECT a.work_report_billing_item_id, 'consumed', CASE a.direction WHEN 'reverse' THEN '-' || a.quantity ELSE a.quantity END,
                    CASE a.direction WHEN 'reverse' THEN '-' || a.amount ELSE a.amount END, 100000 FROM billing_allocations a WHERE a.billing_id = :b
                UNION ALL
                SELECT r.work_report_billing_item_id, 'released', CASE r.direction WHEN 'rebill' THEN '-' || r.quantity ELSE r.quantity END,
                    CASE r.direction WHEN 'rebill' THEN '-' || r.amount ELSE r.amount END, 200000 FROM billing_releases r
                    WHERE r.source_billing_id = :c AND r.target_kind = 'work_report_item'
            ) src JOIN work_report_billing_items i ON i.id = src.item_id JOIN work_reports w ON w.id = i.report_id
            ORDER BY w.work_date, w.report_number, i.sort_order, i.id");
        $statement->execute(['a' => $billingId, 'b' => $billingId, 'c' => $billingId]);
        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (string) $row['item_id'];
            $entry = $result[$id] ?? [
                'itemId' => $id, 'reportId' => (string) $row['report_id'], 'reportNumber' => (string) $row['report_number'], 'description' => (string) $row['description'],
                'unit' => (string) $row['unit'], 'unitPrice' => (string) $row['unit_price'],
                'consumedQuantity' => '0', 'consumedAmount' => '0', 'releasedQuantity' => '0', 'releasedAmount' => '0',
            ];
            $key = (string) $row['kind'];
            $entry[$key . 'Quantity'] = (string) BigDecimal::of($entry[$key . 'Quantity'])->plus((string) $row['quantity']);
            $entry[$key . 'Amount'] = (string) BigDecimal::of($entry[$key . 'Amount'])->plus((string) $row['amount']);
            $result[$id] = $entry;
        }
        return array_values($result);
    }

    /** Freigaben und Wiederbelastungen eines Korrekturbelegs bzw. einer Aufhebung. @return list<array<string,mixed>> */
    public function releasesForBilling(string $billingId): array
    {
        $statement = $this->pdo->prepare("SELECT r.*, w.report_number, i.description AS item_description, i.unit, s.billing_number AS source_number, u.display_name AS user_name
            FROM billing_releases r JOIN billings s ON s.id = r.source_billing_id LEFT JOIN work_reports w ON w.id = r.work_report_id
            LEFT JOIN work_report_billing_items i ON i.id = r.work_report_billing_item_id JOIN users u ON u.id = r.user_id
            WHERE r.billing_id = :id ORDER BY r.created_at, w.report_number, i.sort_order, r.id");
        $statement->execute(['id' => $billingId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Alle Freigaben eines Auftrags (für BillingCalculator). @return list<array<string,mixed>> */
    public function releasesForOrder(string $orderId): array
    {
        $statement = $this->pdo->prepare('SELECT billing_id, source_billing_id, direction, quantity, amount, discount_amount FROM billing_releases WHERE order_id = :order');
        $statement->execute(['order' => $orderId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string,mixed> $row */
    public function insertRelease(array $row): void
    {
        $columns = array_keys($row);
        $this->pdo->prepare('INSERT INTO billing_releases (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')')->execute($row);
    }

    /** Datum aller Arbeitszeilen der Rapporte (Leistungszeitraum). @param list<string> $reportIds @return array{0:?string,1:?string} */
    public function period(array $reportIds): array
    {
        if ($reportIds === []) {
            return [null, null];
        }
        $marks = implode(',', array_fill(0, count($reportIds), '?'));
        $statement = $this->pdo->prepare("SELECT MIN(d), MAX(d) FROM (
            SELECT l.work_date AS d FROM work_report_labor l WHERE l.report_id IN ({$marks}) AND l.work_date IS NOT NULL
            UNION ALL SELECT w.work_date FROM work_reports w WHERE w.id IN ({$marks}) AND NOT EXISTS (SELECT 1 FROM work_report_labor l WHERE l.report_id = w.id AND l.work_date IS NOT NULL)
            UNION ALL SELECT COALESCE(w.work_date_to, w.work_date) FROM work_reports w WHERE w.id IN ({$marks}) AND NOT EXISTS (SELECT 1 FROM work_report_labor l WHERE l.report_id = w.id AND l.work_date IS NOT NULL))");
        $statement->execute([...array_values($reportIds), ...array_values($reportIds), ...array_values($reportIds)]);
        $row = $statement->fetch(PDO::FETCH_NUM);
        return [$row[0] ?? null, $row[1] ?? null];
    }

    /**
     * Filterbedingung der Rapportliste nach Abrechnungsstand (vereinfachte SQL-Fassung derselben Regeln
     * wie WorkReportBillingState: abrechenbar, verbraucht, verfügbar).
     */
    /**
     * RC-034: Abrechnungsstand je Rapport für die Übersicht (nur mit Preisrecht), mit denselben Bedingungen wie
     * der Filter listCondition(): abrechenbar, teilweise abgerechnet, abgerechnet, nicht abrechenbar; sonst NULL
     * (nicht bewertet, ohne Auftrag oder ersetzt).
     */
    public static function stateExpression(): string
    {
        [$open, $usedAny, $billableAny] = self::stateParts();
        return "CASE WHEN w.status <> 'processed' THEN NULL WHEN NOT {$billableAny} THEN 'not_billable' WHEN NOT {$open} THEN 'billed'
            WHEN {$usedAny} THEN 'partial' WHEN w.superseded_by_id IS NULL AND w.order_id IS NOT NULL THEN 'billable' ELSE NULL END";
    }

    /** @return array{0:string,1:string,2:string} offen, teilweise verbraucht, abrechenbar */
    private static function stateParts(): array
    {
        $billable = "(CASE WHEN COALESCE(i.billing_mode, w.billing_mode) IN ('effort', 'flat') THEN CAST(COALESCE(i.billable_quantity, i.quantity) AS REAL) ELSE 0 END)";
        $used = "((SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l JOIN billings b ON b.id = l.billing_id
                WHERE l.work_report_billing_item_id = i.id AND l.line_kind = 'work_report_item' AND b.status IN ('prepared', 'booked'))
            + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
                FROM billing_allocations a WHERE a.work_report_billing_item_id = i.id)
            - (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
                FROM billing_releases r WHERE r.work_report_billing_item_id = i.id))";
        $open = "EXISTS (SELECT 1 FROM work_report_billing_items i WHERE i.report_id = w.id AND {$billable} - {$used} > 0.0005)";
        $usedAny = "EXISTS (SELECT 1 FROM work_report_billing_items i WHERE i.report_id = w.id AND {$used} > 0.0005)";
        $billableAny = "EXISTS (SELECT 1 FROM work_report_billing_items i WHERE i.report_id = w.id AND {$billable} > 0)";
        return [$open, $usedAny, $billableAny];
    }

    public static function listCondition(string $filter): ?string
    {
        [$open, $usedAny, $billableAny] = self::stateParts();
        return match ($filter) {
            'not_evaluated' => "w.status = 'submitted' AND w.superseded_by_id IS NULL",
            'open' => "w.status = 'processed' AND w.superseded_by_id IS NULL AND w.order_id IS NOT NULL AND {$open}",
            'billable' => "w.status = 'processed' AND w.superseded_by_id IS NULL AND w.order_id IS NOT NULL AND {$open} AND NOT {$usedAny}",
            'partial' => "w.status = 'processed' AND {$open} AND {$usedAny}",
            'billed' => "w.status = 'processed' AND {$billableAny} AND NOT {$open}",
            'not_billable' => "w.status = 'processed' AND NOT {$billableAny}",
            default => null,
        };
    }
}
