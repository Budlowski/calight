<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Support\ListQuery;
use App\Support\Uuid;
use PDO;

/** Abrechnungen (Phase 5.2): reine Datenzugriffe; Regeln und Berechnung in BillingService/BillingCalculator. */
final readonly class BillingRepository
{
    public const LIST_SORTS = ['updated' => 'desc', 'number' => 'desc', 'date' => 'desc', 'customer' => 'asc', 'order' => 'desc', 'amount' => 'desc'];
    public const LIST_FILTERS = ['status', 'kind', 'order', 'customer', 'issue', 'correction', 'from', 'to', 'source', 'period'];

    /**
     * Belegdatum (Phase 5.8.1) für Zeitraumfilter und Periodensummen: erfasste Rechnungen und Korrekturen mit ihrem
     * Rechnungsdatum (Ausbuchungen: Buchungstag), vorbereitete Abrechnungen mit dem Vorbereitungstag, verworfene mit
     * dem Verwerfungstag, Entwürfe mit dem Anlagetag. Eine Korrektur zählt in ihrem eigenen Zeitraum, nie rückwirkend.
     */
    public const DOCUMENT_DATE = "(CASE b.status WHEN 'booked' THEN COALESCE(b.external_date, substr(b.booked_at, 1, 10))
        WHEN 'prepared' THEN substr(b.prepared_at, 1, 10) WHEN 'discarded' THEN substr(b.discarded_at, 1, 10) ELSE substr(b.created_at, 1, 10) END)";

    /** Eigene Rechnung bzw. eigener Korrekturbeleg aus Calight (Phase 5.7.3). */
    private const OWN_INVOICE = 'EXISTS (SELECT 1 FROM billing_invoices bi WHERE bi.billing_id = b.id)';
    public const KINDS = ['invoice', 'partial', 'progress', 'final', 'replacement', 'client_credit', 'credit', 'cancellation', 'write_off'];

    /** Wirksam storniert: gebuchtes Storno, das nicht selbst storniert ist (Phase 5.3). */
    private const CANCELLED = "EXISTS (SELECT 1 FROM billings cx WHERE cx.related_billing_id = b.id AND cx.status = 'booked' AND cx.kind = 'cancellation'
        AND NOT EXISTS (SELECT 1 FROM billings cy WHERE cy.related_billing_id = cx.id AND cy.status = 'booked' AND cy.kind = 'cancellation'))";

    /**
     * Noch nicht zugeordneter Betrag in Cent (Phase 5.3.1): Zeilen „Betrag ohne Leistungszuordnung“ −
     * wirksame nachträgliche Zuordnungen. Nur für den Listenfilter; die Anzeige rechnet exakt über
     * BillingCalculator::assignment() mit denselben Bausteinen.
     */
    private const UNASSIGNED_CENTS = "((SELECT COALESCE(SUM(CAST(ROUND(CAST(l.line_total AS REAL) * 100) AS INTEGER)), 0) FROM billing_lines l
            WHERE l.billing_id = b.id AND l.line_kind = 'unassigned_amount' AND l.effect = 'billed')
        - (SELECT COALESCE(SUM(CASE a.direction WHEN 'reverse' THEN -1 ELSE 1 END * CAST(ROUND(CAST(a.amount AS REAL) * 100) AS INTEGER)), 0)
            FROM billing_allocations a WHERE a.billing_id = b.id)
        - (SELECT COALESCE(SUM(CASE a.direction WHEN 'reverse' THEN -1 ELSE 1 END * CAST(ROUND((CAST(a.amount AS REAL) + CAST(a.discount_amount AS REAL)) * 100) AS INTEGER)), 0)
            FROM billing_position_allocations a WHERE a.billing_id = b.id))";

    private const CUSTOMER_NAME = '(SELECT k.display_name FROM contacts k WHERE k.id = c.contact_id)';
    private const SELECT = "b.*, c.customer_number, (SELECT k.display_name FROM contacts k WHERE k.id = c.contact_id) AS customer_name,
        o.order_number, o.title AS order_title, o.status AS order_status, o.billing_closed_at AS order_billing_closed_at, o.project_id,
        p.name AS project_name, p.project_number,
        (SELECT k.display_name FROM contacts k JOIN customers rc ON rc.contact_id = k.id WHERE rc.id = b.recipient_customer_id) AS recipient_name,
        (SELECT COUNT(*) FROM billing_files f WHERE f.billing_id = b.id AND f.kind = 'external_invoice' AND f.status = 'current') AS file_count,
        (SELECT COALESCE(group_concat(l.line_kind, ','), '') FROM billing_lines l WHERE l.billing_id = b.id) AS line_kinds,
        rb.billing_number AS related_number, rb.kind AS related_kind, rb.external_number AS related_external_number,
        (SELECT COUNT(*) FROM billings cc WHERE cc.related_billing_id = b.id AND cc.status = 'booked' AND cc.kind = 'credit') AS correction_count,
        (SELECT COUNT(*) FROM billings cc WHERE cc.related_billing_id = b.id AND cc.status = 'booked' AND cc.kind = 'cancellation') AS cancellation_count,
        (SELECT COUNT(*) FROM billings cc WHERE cc.related_billing_id = b.id AND cc.status = 'booked' AND cc.kind IN ('replacement', 'write_off')) AS follow_count,
        (SELECT group_concat(l.line_total, '|') FROM billing_lines l WHERE l.billing_id = b.id AND l.line_kind = 'unassigned_amount' AND l.effect = 'billed') AS unassigned_line_totals,
        COALESCE((SELECT group_concat(CASE a.direction WHEN 'reverse' THEN '-' || a.amount ELSE a.amount END, '|') FROM billing_allocations a WHERE a.billing_id = b.id), '')
            || '|' || COALESCE((SELECT group_concat(printf('%.2f', CASE a.direction WHEN 'reverse' THEN -1 ELSE 1 END * (CAST(a.amount AS REAL) + CAST(a.discount_amount AS REAL))), '|')
                FROM billing_position_allocations a WHERE a.billing_id = b.id), '') AS allocation_amounts,
        CASE WHEN " . self::CANCELLED . " THEN 1 ELSE 0 END AS is_cancelled,
        CASE WHEN " . self::OWN_INVOICE . " THEN 1 ELSE 0 END AS own_invoice";
    private const FROM = 'billings b JOIN customers c ON c.id = b.customer_id LEFT JOIN orders o ON o.id = b.order_id LEFT JOIN projects p ON p.id = o.project_id
        LEFT JOIN billings rb ON rb.id = b.related_billing_id';

    private const ORDER_STATE = "SELECT o.id, o.order_number, o.title, o.description, o.order_type, o.status, o.customer_id, o.project_id, o.created_at, o.updated_at,
            p.name AS project_name, p.project_number, c.customer_number, (SELECT k.display_name FROM contacts k WHERE k.id = c.contact_id) AS customer_name,
            o.original_net_total, o.billing_closed_at, o.billing_closure_kind, o.billing_recipient_customer_id, o.billing_recipient_address_key,
            o.billing_review_required, o.billing_reviewed_at, o.billing_reviewed_by_user_id, u.display_name AS billing_reviewed_by_name,
            (SELECT COALESCE(group_concat(a.net_total, '|'), '') FROM order_addenda a WHERE a.order_id = o.id) AS addenda_net_totals
            FROM orders o LEFT JOIN users u ON u.id = o.billing_reviewed_by_user_id LEFT JOIN projects p ON p.id = o.project_id
            LEFT JOIN customers c ON c.id = o.customer_id WHERE o.id = :id";

    public function __construct(private PDO $pdo)
    {
    }

    /** @return array{items:list<array<string,mixed>>,total:int,page:int,perPage:int,pageCount:int,sort:string,dir:string} */
    public function page(ListQuery $query): array
    {
        return $this->filtered($query)->fetch(self::SELECT, self::FROM, [
            'updated' => 'b.updated_at',
            // Leere Werte (Entwürfe ohne Nummer, Belege ohne Rechnung) ordnet der Paginator ans Ende.
            'number' => 'b.billing_number COLLATE NOCASE',
            'date' => 'b.external_date',
            'customer' => self::CUSTOMER_NAME . ' COLLATE NOCASE',
            'order' => 'o.order_number COLLATE NOCASE',
            'amount' => "CAST(COALESCE(b.external_net_total, b.prepared_net_total, (SELECT SUM(CAST(l.line_total AS REAL)) FROM billing_lines l WHERE l.billing_id = b.id)) AS REAL)",
        ], 'b.id', $query);
    }

    /**
     * Summenbasis der gefilterten Belegliste (Phase 5.8.1): alle Treffer, nicht nur die Seite – mit den Feldern,
     * die BillingCalculator::effect() benötigt.
     *
     * @return list<array<string,mixed>>
     */
    public function totalsBasis(ListQuery $query): array
    {
        return $this->filtered($query)->all("b.id, b.kind, b.status, b.final_mode, b.related_billing_id, b.external_net_total, b.prepared_net_total,
            (SELECT group_concat(l.line_total, '|') FROM billing_lines l WHERE l.billing_id = b.id AND l.line_kind = 'progress_deduction') AS deduction_totals",
            self::FROM);
    }

    /**
     * Belegketten für das Vorzeichen von Korrekturen (BillingCalculator::sign): die genannten Belege und ihre Ursprünge.
     *
     * @param list<string> $ids
     * @return array<string,array<string,mixed>>
     */
    public function chainRows(array $ids): array
    {
        $result = [];
        $pending = array_values(array_unique(array_filter($ids)));
        for ($depth = 0; $pending !== [] && $depth < 21; $depth++) {
            $placeholders = implode(',', array_fill(0, count($pending), '?'));
            $statement = $this->pdo->prepare("SELECT id, kind, related_billing_id FROM billings WHERE id IN ({$placeholders})");
            $statement->execute($pending);
            $next = [];
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $result[(string) $row['id']] = $row;
                if ($row['related_billing_id'] !== null && !isset($result[(string) $row['related_billing_id']])) {
                    $next[] = (string) $row['related_billing_id'];
                }
            }
            $pending = array_values(array_unique($next));
        }
        return $result;
    }

    private function filtered(ListQuery $query): Paginator
    {
        $page = (new Paginator($this->pdo))->search($query, ['b.billing_number', 'b.external_number', 'b.title', self::CUSTOMER_NAME, 'c.customer_number',
            'o.order_number', 'o.title', 'p.name', 'p.project_number']);
        $status = $query->filter('status');
        if (in_array($status, ['draft', 'prepared', 'booked', 'discarded'], true)) {
            $page->where('b.status = :b_status', ['b_status' => $status]);
        } elseif ($status === 'open') {
            $page->where("b.status IN ('draft', 'prepared')");
        } elseif ($status !== 'all') {
            // Standard: verworfene Abrechnungen nur auf ausdrücklichen Wunsch.
            $page->where("b.status <> 'discarded'");
        }
        if (in_array($query->filter('kind'), self::KINDS, true)) {
            $page->where('b.kind = :b_kind', ['b_kind' => (string) $query->filter('kind')]);
        }
        if ($query->filter('order') !== null) {
            $page->where('b.order_id = :b_order', ['b_order' => (string) $query->filter('order')]);
        }
        if ($query->filter('customer') !== null) {
            $page->where('b.customer_id = :b_customer', ['b_customer' => (string) $query->filter('customer')]);
        }
        $issue = $query->filter('issue');
        if ($issue === 'difference') {
            $page->where("b.status = 'booked' AND b.prepared_net_total IS NOT NULL AND CAST(b.prepared_net_total AS TEXT) <> CAST(b.external_net_total AS TEXT)");
        } elseif ($issue === 'nofile') {
            // Eigene Rechnungen haben ihr archiviertes Original; Ausbuchungen sind keine Rechnungen.
            $page->where("b.status = 'booked' AND b.kind <> 'write_off' AND NOT " . self::OWN_INVOICE . " AND NOT EXISTS (SELECT 1 FROM billing_files f WHERE f.billing_id = b.id AND f.kind = 'external_invoice' AND f.status = 'current')");
        } elseif ($issue === 'unassigned') {
            // Ohne oder mit nur teilweiser Leistungszuordnung (gleiche Regel wie BillingCalculator::assignment()).
            $page->where("b.status = 'booked' AND b.kind IN ('invoice', 'partial', 'final', 'replacement', 'client_credit') AND NOT " . self::CANCELLED
                . ' AND b.assignment_completed_at IS NULL AND ' . self::UNASSIGNED_CENTS . ' > 0');
        } elseif ($issue === 'unclassified') {
            // Unterschreitung des vorbereiteten Betrags ohne fachliche Einordnung (Phase 5.3.1).
            $page->where("b.status = 'booked' AND b.kind <> 'progress' AND b.prepared_net_total IS NOT NULL AND b.difference_kind IS NULL
                AND CAST(ROUND(CAST(b.external_net_total AS REAL) * 100) AS INTEGER) < CAST(ROUND(CAST(b.prepared_net_total AS REAL) * 100) AS INTEGER)");
        }
        // Korrekturstand (Phase 5.3): korrigierte, stornierte Belege bzw. Korrekturbelege und Ausbuchungen.
        $correction = $query->filter('correction');
        if ($correction === 'corrected') {
            $page->where("b.status = 'booked' AND EXISTS (SELECT 1 FROM billings cx WHERE cx.related_billing_id = b.id AND cx.status = 'booked' AND cx.kind IN ('credit', 'cancellation'))");
        } elseif ($correction === 'cancelled') {
            $page->where("b.status = 'booked' AND " . self::CANCELLED);
        } elseif ($correction === 'corrections') {
            $page->where("b.kind IN ('credit', 'cancellation')");
        } elseif ($correction === 'replacement') {
            $page->where("b.kind IN ('replacement', 'client_credit')");
        } elseif ($correction === 'write_off') {
            $page->where("b.kind = 'write_off'");
        }
        // Zeitraum (Phase 5.8.1) nach Belegdatum; ungültige Datumswerte werden ignoriert.
        foreach (['from' => '>=', 'to' => '<='] as $name => $operator) {
            $date = (string) $query->filter($name);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
                $page->where(self::DOCUMENT_DATE . " {$operator} :b_{$name}", ["b_{$name}" => $date]);
            }
        }
        // Eigene Rechnungen (aus Calight erstellt) bzw. extern erstellte und nacherfasste Belege.
        if ($query->filter('source') === 'own') {
            $page->where(self::OWN_INVOICE);
        } elseif ($query->filter('source') === 'external') {
            $page->where("b.status = 'booked' AND b.kind <> 'write_off' AND NOT " . self::OWN_INVOICE);
        }
        return $page;
    }

    /** @return array<string,mixed>|null */
    public function find(string $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT ' . self::SELECT . ' FROM ' . self::FROM . ' WHERE b.id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return list<array<string,mixed>> */
    public function forOrder(string $orderId): array
    {
        $statement = $this->pdo->prepare('SELECT ' . self::SELECT . ' FROM ' . self::FROM . ' WHERE b.order_id = :id
            ORDER BY COALESCE(b.external_date, substr(b.prepared_at, 1, 10), substr(b.created_at, 1, 10)) DESC, b.created_at DESC');
        $statement->execute(['id' => $orderId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> Zeilen aller Belege eines Auftrags */
    public function linesForOrder(string $orderId): array
    {
        $statement = $this->pdo->prepare('SELECT l.* FROM billing_lines l JOIN billings b ON b.id = l.billing_id WHERE b.order_id = :id ORDER BY l.billing_id, l.sort_order');
        $statement->execute(['id' => $orderId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> */
    public function lines(string $billingId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM billing_lines WHERE billing_id = :id ORDER BY sort_order, id');
        $statement->execute(['id' => $billingId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> */
    public function events(string $billingId): array
    {
        $statement = $this->pdo->prepare('SELECT e.*, u.display_name AS user_name FROM billing_events e LEFT JOIN users u ON u.id = e.user_id
            WHERE e.billing_id = :id ORDER BY e.created_at DESC, e.rowid DESC');
        $statement->execute(['id' => $billingId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> */
    public function files(string $billingId): array
    {
        $statement = $this->pdo->prepare('SELECT f.*, u.display_name AS uploaded_by_name FROM billing_files f LEFT JOIN users u ON u.id = f.uploaded_by_user_id
            WHERE f.billing_id = :id ORDER BY f.status = \'current\' DESC, f.created_at DESC');
        $statement->execute(['id' => $billingId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed>|null */
    public function file(string $billingId, string $fileId): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM billing_files WHERE id = :file AND billing_id = :billing');
        $statement->execute(['file' => $fileId, 'billing' => $billingId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    public function currentFile(string $billingId, string $kind): ?array
    {
        $statement = $this->pdo->prepare("SELECT * FROM billing_files WHERE billing_id = :billing AND kind = :kind AND status = 'current'");
        $statement->execute(['billing' => $billingId, 'kind' => $kind]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Bereits gebuchter Beleg mit derselben externen Nummer desselben Ausstellers – unabhängig von der
     * Buchhaltungssoftware (Phase 5.3). Aussteller: leer = eigener Betrieb, „customer:<id>“ = Auftraggeber.
     *
     * @return array<string,mixed>|null
     */
    public function bookedWithExternalNumber(string $issuer, string $key, ?string $excludeId): ?array
    {
        $statement = $this->pdo->prepare("SELECT b.id, b.billing_number, b.external_number, o.order_number FROM billings b LEFT JOIN orders o ON o.id = b.order_id
            WHERE b.status = 'booked' AND b.external_issuer = :issuer AND b.external_number_key = :key AND b.id <> :exclude LIMIT 1");
        $statement->execute(['issuer' => $issuer, 'key' => $key, 'exclude' => $excludeId ?? '']);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Gebuchte Belege mit ähnlicher Rechnungsnummer (ohne Leer- und Trennzeichen gleich, unabhängig
     * von Buchhaltungssoftware und Aussteller): nur Hinweis mit Bestätigung, nie Sperre.
     *
     * @return list<array<string,mixed>>
     */
    public function bookedWithSimilarNumber(string $compactKey, ?string $excludeId): array
    {
        $compact = "replace(replace(replace(replace(replace(upper(b.external_number), ' ', ''), '-', ''), '_', ''), '.', ''), '/', '')";
        $statement = $this->pdo->prepare("SELECT b.id, b.billing_number, b.external_number, o.order_number FROM billings b LEFT JOIN orders o ON o.id = b.order_id
            WHERE b.status = 'booked' AND b.external_number IS NOT NULL AND {$compact} = :key AND b.id <> :exclude ORDER BY b.booked_at LIMIT 3");
        $statement->execute(['key' => $compactKey, 'exclude' => $excludeId ?? '']);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Gültige bewertete Rapporte eines Auftrags (nur bewertete, nicht ersetzte Fassungen) und noch
     * nicht bewertete eingereichte Fassungen. Reine Information, kein offener oder abrechenbarer Betrag.
     *
     * @return array{evaluated:int,evaluatedNetTotals:list<string>,pending:int,firstWorkDate:?string,lastWorkDate:?string}
     */
    public function workReportEvaluation(string $orderId): array
    {
        $statement = $this->pdo->prepare("SELECT status, net_total, work_date, COALESCE(work_date_to, work_date) AS work_date_to FROM work_reports
            WHERE order_id = :id AND status IN ('submitted', 'processed') AND superseded_by_id IS NULL");
        $statement->execute(['id' => $orderId]);
        $result = ['evaluated' => 0, 'evaluatedNetTotals' => [], 'pending' => 0, 'firstWorkDate' => null, 'lastWorkDate' => null];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['status'] !== 'processed') {
                $result['pending']++;
                continue;
            }
            $result['evaluated']++;
            $result['evaluatedNetTotals'][] = (string) $row['net_total'];
            $result['firstWorkDate'] = $result['firstWorkDate'] === null || $row['work_date'] < $result['firstWorkDate'] ? $row['work_date'] : $result['firstWorkDate'];
            $result['lastWorkDate'] = $result['lastWorkDate'] === null || $row['work_date_to'] > $result['lastWorkDate'] ? $row['work_date_to'] : $result['lastWorkDate'];
        }
        return $result;
    }

    /** Gleicher Betrag und gleiches Belegdatum am selben Auftrag (mögliche Doppelerfassung). @return list<array<string,mixed>> */
    public function similarBooked(string $orderId, string $date, string $net, ?string $excludeId): array
    {
        $statement = $this->pdo->prepare("SELECT id, billing_number, external_number FROM billings WHERE status = 'booked' AND order_id = :order
            AND external_date = :date AND external_net_total = :net AND id <> :exclude");
        $statement->execute(['order' => $orderId, 'date' => $date, 'net' => $net, 'exclude' => $excludeId ?? '']);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Vertragswerte und Prüfstand eines Auftrags. @return array<string,mixed>|null */
    public function orderState(string $orderId): ?array
    {
        $statement = $this->pdo->prepare(self::ORDER_STATE);
        $statement->execute(['id' => $orderId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Auftragsstände mehrerer Aufträge in einer Abfrage (Phase 5.8.1.1, Abrechnungsübersicht): dieselben Spalten wie
     * orderState(), in der Reihenfolge der übergebenen IDs.
     *
     * @param list<string> $orderIds
     * @return list<array<string,mixed>>
     */
    public function orderStates(array $orderIds): array
    {
        $rows = [];
        foreach (array_chunk(array_values(array_unique($orderIds)), 500) as $chunk) {
            $statement = $this->pdo->prepare(str_replace('WHERE o.id = :id', 'WHERE o.id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', self::ORDER_STATE));
            $statement->execute($chunk);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $rows[(string) $row['id']] = $row;
            }
        }
        return array_values(array_filter(array_map(static fn (string $id): ?array => $rows[$id] ?? null, $orderIds)));
    }

    public function preparedCountForOrder(string $orderId): int
    {
        $statement = $this->pdo->prepare("SELECT COUNT(*) FROM billings WHERE status = 'prepared' AND order_id = :id");
        $statement->execute(['id' => $orderId]);
        return (int) $statement->fetchColumn();
    }

    /** @param array<string,mixed> $row */
    public function insert(array $row): void
    {
        $columns = array_keys($row);
        $this->pdo->prepare('INSERT INTO billings (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')')->execute($row);
    }

    /**
     * Änderung mit Versionsprüfung (Konkurrenzschutz); erhöht die Version.
     *
     * @param array<string,mixed> $fields Spalte => Wert (Spaltennamen nur aus dem Dienst)
     */
    public function update(string $id, int $version, array $fields): bool
    {
        $assignments = [];
        foreach (array_keys($fields) as $column) {
            $assignments[] = $column . ' = :f_' . $column;
        }
        $parameters = ['id' => $id, 'version' => $version];
        foreach ($fields as $column => $value) {
            $parameters['f_' . $column] = $value;
        }
        $statement = $this->pdo->prepare('UPDATE billings SET ' . implode(', ', $assignments) . ', version = version + 1 WHERE id = :id AND version = :version');
        $statement->execute($parameters);
        return $statement->rowCount() === 1;
    }

    /**
     * Datengrundlage der Leistungsaufstellung einmalig festschreiben (Phase 5.7.2.1); ändert die Version
     * nicht und überschreibt nie einen vorhandenen Stand.
     */
    public function setStatementSnapshot(string $id, string $json): void
    {
        $this->pdo->prepare("UPDATE billings SET statement_snapshot = :snapshot WHERE id = :id AND status = 'prepared' AND statement_snapshot IS NULL")
            ->execute(['id' => $id, 'snapshot' => $json]);
    }

    /** Festgeschriebene eigene Rechnung bzw. eigener Korrekturbeleg einer Abrechnung (Phase 5.7.3). @return array<string,mixed>|null */
    public function ownInvoice(string $billingId): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM billing_invoices WHERE billing_id = :id');
        $statement->execute(['id' => $billingId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @param array<string,mixed> $row */
    public function insertOwnInvoice(array $row): void
    {
        $columns = array_keys($row);
        $this->pdo->prepare('INSERT INTO billing_invoices (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')')->execute($row);
    }

    /** @param list<array<string,mixed>> $lines */
    public function replaceLines(string $billingId, array $lines): void
    {
        $this->pdo->prepare('DELETE FROM billing_lines WHERE billing_id = :id')->execute(['id' => $billingId]);
        foreach ($lines as $line) {
            $columns = array_keys($line);
            $this->pdo->prepare('INSERT INTO billing_lines (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')')->execute($line);
        }
    }

    /**
     * Zeilen ergänzen, ohne vorhandene neu zu schreiben (Phase 5.5.2.3): bestehende Zeilen behalten ihre
     * Aufmaßanteile (billing_measurement_shares hängen per ON DELETE CASCADE an der Zeile).
     *
     * @param list<array<string,mixed>> $lines
     */
    public function appendLines(array $lines): void
    {
        foreach ($lines as $line) {
            $columns = array_keys($line);
            $this->pdo->prepare('INSERT INTO billing_lines (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')')->execute($line);
        }
    }

    public function deleteDraft(string $id, int $version): bool
    {
        $this->pdo->prepare('DELETE FROM billing_lines WHERE billing_id = :id')->execute(['id' => $id]);
        $this->pdo->prepare('DELETE FROM billing_events WHERE billing_id = :id')->execute(['id' => $id]);
        $statement = $this->pdo->prepare("DELETE FROM billings WHERE id = :id AND version = :version AND status = 'draft'");
        $statement->execute(['id' => $id, 'version' => $version]);
        return $statement->rowCount() === 1;
    }

    public function addEvent(string $billingId, string $action, string $userId, string $at, string $note = '', ?array $before = null, ?array $after = null): void
    {
        $this->pdo->prepare('INSERT INTO billing_events (id, billing_id, action, before_json, after_json, note, user_id, created_at)
            VALUES (:id, :billing, :action, :before, :after, :note, :user, :at)')->execute([
            'id' => Uuid::v4(), 'billing' => $billingId, 'action' => $action,
            'before' => $before !== null ? json_encode($before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
            'after' => $after !== null ? json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
            'note' => $note, 'user' => $userId, 'at' => $at,
        ]);
    }

    /** @param array<string,mixed> $row */
    public function addFile(array $row): void
    {
        $columns = array_keys($row);
        $this->pdo->prepare('INSERT INTO billing_files (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')')->execute($row);
    }

    public function replaceFile(string $fileId, string $userId, string $at): void
    {
        $this->pdo->prepare("UPDATE billing_files SET status = 'replaced', replaced_at = :at, replaced_by_user_id = :user WHERE id = :id AND status = 'current'")
            ->execute(['at' => $at, 'user' => $userId, 'id' => $fileId]);
    }

    public function setOrderRecipient(string $orderId, ?string $customerId, string $addressKey): void
    {
        $this->pdo->prepare('UPDATE orders SET billing_recipient_customer_id = :customer, billing_recipient_address_key = :address WHERE id = :id')
            ->execute(['customer' => $customerId, 'address' => $addressKey, 'id' => $orderId]);
    }

    public function markOrderReviewed(string $orderId, string $userId, string $at): bool
    {
        $statement = $this->pdo->prepare('UPDATE orders SET billing_reviewed_at = :at, billing_reviewed_by_user_id = :user WHERE id = :id AND billing_reviewed_at IS NULL');
        $statement->execute(['at' => $at, 'user' => $userId, 'id' => $orderId]);
        return $statement->rowCount() === 1;
    }

    /** Anzahl vorbereiteter Abrechnungen ohne erfassten Beleg (Übersicht). */
    public function preparedCount(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM billings WHERE status = 'prepared'")->fetchColumn();
    }

    /** Gebuchte Folgebelege (Korrekturen, Stornos, Ersatz, Aufhebungen) eines Belegs. @return list<array<string,mixed>> */
    public function children(string $billingId): array
    {
        $statement = $this->pdo->prepare('SELECT ' . self::SELECT . ' FROM ' . self::FROM . " WHERE b.related_billing_id = :id AND b.status = 'booked' ORDER BY b.booked_at, b.created_at");
        $statement->execute(['id' => $billingId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Für die Dokumentenübersicht: aktuelle und ersetzte Rechnungs-PDFs mit Kontext. @return list<array<string,mixed>> */
    public function documentFiles(): array
    {
        return $this->pdo->query("SELECT f.id, f.billing_id, f.kind, f.status, f.original_name, f.mime_type, f.created_at,
                b.billing_number, b.external_number, b.customer_id, b.order_id, o.order_number, o.project_id
            FROM billing_files f JOIN billings b ON b.id = f.billing_id LEFT JOIN orders o ON o.id = b.order_id ORDER BY f.created_at DESC")->fetchAll(PDO::FETCH_ASSOC);
    }
}
