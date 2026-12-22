<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use PDO;

/**
 * Abrechnung von Vertragspositionen (Phase 5.5.2): Verbrauch durch Positions- und Nachlasszeilen,
 * Positionsfreigaben und Aufmaßanteile eines Auftrags sowie die abgeschlossenen Aufmaße als Beiträge.
 */
final class PositionBillingRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Positionszeilen, Nachlasszeilen je Quelle und Positionsfreigaben aller Belege eines Auftrags.
     * Freigaben erscheinen als Zeilen mit Richtung 'release'/'rebill' (Status „gebucht“). Nachträgliche
     * Positionszuordnungen (Phase 5.5.4) erscheinen wie gebuchte Belegzeilen (Aufheben als 'release'),
     * ihr anteiliger Nachlass als Nachlasszeile der Quelle.
     *
     * @return list<array<string,mixed>>
     */
    public function lines(string $orderId): array
    {
        $statement = $this->pdo->prepare("SELECT l.id, l.billing_id, b.status, b.kind, b.billing_number, b.title AS billing_title, l.line_kind, l.sort_order,
                CASE WHEN l.target_node_id IS NOT NULL THEN l.target_source_type || ':' || l.target_source_id || ':' || l.target_node_id END AS key,
                CASE WHEN l.target_source_type IS NOT NULL AND l.target_node_id IS NULL THEN l.target_source_type || ':' || l.target_source_id END AS source_key,
                l.quantity_decision_id AS decision_id, l.pricing_basis AS basis, l.quantity, l.unit_price, l.line_total AS amount, l.effect, l.description,
                'consume' AS direction, '0.00' AS discount_amount
            FROM billing_lines l JOIN billings b ON b.id = l.billing_id
            WHERE l.order_id = :order AND (l.line_kind = 'position' OR (l.line_kind = 'amount_correction' AND l.target_source_type IS NOT NULL))
            UNION ALL
            SELECT r.id, r.billing_id, 'booked', s.kind, s.billing_number, s.title, 'position', 0,
                r.target_source_type || ':' || r.target_source_id || ':' || r.target_node_id, NULL,
                r.quantity_decision_id, NULL, r.quantity, r.unit_price, r.amount, CASE s.kind WHEN 'write_off' THEN 'not_charged' ELSE 'billed' END, '',
                r.direction, r.discount_amount
            FROM billing_releases r JOIN billings s ON s.id = r.source_billing_id
            WHERE r.order_id = :order2 AND r.target_kind = 'position'
            UNION ALL
            SELECT a.id, a.billing_id, 'booked', b.kind, b.billing_number, b.title, 'position', 0,
                a.target_source_type || ':' || a.target_source_id || ':' || a.target_node_id, NULL,
                a.quantity_decision_id, a.pricing_basis, a.quantity, a.unit_price, a.amount, 'billed', a.description,
                CASE a.direction WHEN 'reverse' THEN 'release' ELSE 'consume' END, '0.00'
            FROM billing_position_allocations a JOIN billings b ON b.id = a.billing_id
            WHERE a.order_id = :order3
            UNION ALL
            SELECT 'd:' || a.id, a.billing_id, 'booked', b.kind, b.billing_number, b.title, 'amount_correction', 0, NULL,
                a.target_source_type || ':' || a.target_source_id, NULL, NULL, NULL, NULL,
                CASE a.direction WHEN 'reverse' THEN printf('%.2f', -CAST(a.discount_amount AS REAL)) ELSE a.discount_amount END, 'billed', '', 'consume', '0.00'
            FROM billing_position_allocations a JOIN billings b ON b.id = a.billing_id
            WHERE a.order_id = :order4 AND CAST(a.discount_amount AS REAL) <> 0");
        $statement->execute(['order' => $orderId, 'order2' => $orderId, 'order3' => $orderId, 'order4' => $orderId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Aufmaßanteile des Auftrags (Zeilen, Freigaben und nachträgliche Positionszuordnungen; eine
     * Zuordnung ist zugleich ihr eigener Anteil, das Aufheben ein freigebender Anteil).
     *
     * @return list<array<string,mixed>>
     */
    public function shares(string $orderId): array
    {
        $statement = $this->pdo->prepare("SELECT s.id, s.billing_line_id AS line_id, s.release_id, r.direction, s.measurement_id AS root_id,
                s.source_type || ':' || s.source_id || ':' || s.node_id AS key, s.quantity, s.rowid AS ord
            FROM billing_measurement_shares s LEFT JOIN billing_releases r ON r.id = s.release_id
            WHERE s.order_id = :order
            UNION ALL
            SELECT a.id, CASE a.direction WHEN 'allocate' THEN a.id END, CASE a.direction WHEN 'reverse' THEN a.id END,
                CASE a.direction WHEN 'reverse' THEN 'release' END, a.measurement_id,
                a.target_source_type || ':' || a.target_source_id || ':' || a.target_node_id, a.quantity, 1000000000 + a.rowid
            FROM billing_position_allocations a WHERE a.order_id = :order2 AND a.measurement_id IS NOT NULL
            ORDER BY ord");
        $statement->execute(['order' => $orderId, 'order2' => $orderId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Anteile der Zeilen einer Abrechnung.
     *
     * @return array<string,list<array<string,mixed>>> Zeilen-ID => Anteile
     */
    public function sharesForBilling(string $billingId): array
    {
        $statement = $this->pdo->prepare("SELECT s.billing_line_id AS line_id, s.measurement_id AS root_id,
                s.source_type || ':' || s.source_id || ':' || s.node_id AS key, s.quantity, m.measurement_number, m.title AS measurement_title, m.measurement_date,
                m.service_from AS measurement_service_from, m.service_to AS measurement_service_to, m.net_total AS measurement_net_total
            FROM billing_measurement_shares s JOIN billing_lines l ON l.id = s.billing_line_id JOIN measurements m ON m.id = s.measurement_id
            WHERE l.billing_id = :billing ORDER BY m.completion_sequence, s.rowid");
        $statement->execute(['billing' => $billingId]);
        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(string) $row['line_id']][] = $row;
        }
        return $result;
    }

    /**
     * Abgeschlossene Aufmaße des Auftrags in Abschlussreihenfolge.
     *
     * @return list<array<string,mixed>>
     */
    public function measurements(string $orderId): array
    {
        $statement = $this->pdo->prepare("SELECT id, measurement_number, title, measurement_date, service_from, service_to, completed_at, completion_sequence,
                correction_of_id, net_total
            FROM measurements WHERE order_id = :order AND status = 'completed' ORDER BY completion_sequence");
        $statement->execute(['order' => $orderId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Anzahl Aufmaßentwürfe je Position (Hinweis bei Abrechnung nach Vertrag). @return array<string,int> */
    public function draftMeasurementKeys(string $orderId): array
    {
        $statement = $this->pdo->prepare("SELECT i.source_type || ':' || i.source_id || ':' || i.node_id AS key, COUNT(*) AS count
            FROM measurement_items i JOIN measurements m ON m.id = i.measurement_id
            WHERE m.order_id = :order AND m.status = 'draft' GROUP BY key");
        $statement->execute(['order' => $orderId]);
        return array_map('intval', $statement->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * Positionsverbrauch eines erfassten Belegs (Phase 5.5.3) je Position und Preisgrundlage: abgerechnete
     * Menge und Betrag der Positionszeilen sowie bisherige Freigaben (netto, mit anteiligem Nachlass).
     *
     * @return list<array<string,mixed>>
     */
    public function positionConsumption(string $billingId): array
    {
        $statement = $this->pdo->prepare("SELECT target_source_type AS source_type, target_source_id AS source_id, target_node_id AS node_id,
                quantity_decision_id AS decision_id, kind, quantity, amount, discount_amount, unit_price, unit, description, sort_order, basis FROM (
                SELECT l.target_source_type, l.target_source_id, l.target_node_id, l.quantity_decision_id, 'consumed' AS kind, l.quantity, l.line_total AS amount,
                    '0.00' AS discount_amount, l.unit_price, l.unit, l.description, l.sort_order, l.pricing_basis AS basis
                FROM billing_lines l WHERE l.billing_id = :a AND l.line_kind = 'position' AND l.effect = 'billed'
                UNION ALL
                SELECT r.target_source_type, r.target_source_id, r.target_node_id, r.quantity_decision_id, 'released',
                    CASE r.direction WHEN 'rebill' THEN '-' || r.quantity ELSE r.quantity END,
                    CASE r.direction WHEN 'rebill' THEN '-' || r.amount ELSE r.amount END,
                    CASE r.direction WHEN 'rebill' THEN '-' || r.discount_amount ELSE r.discount_amount END, r.unit_price, NULL, NULL, 1000000, NULL
                FROM billing_releases r WHERE r.source_billing_id = :b AND r.target_kind = 'position'
                UNION ALL
                SELECT a.target_source_type, a.target_source_id, a.target_node_id, a.quantity_decision_id, 'consumed',
                    CASE a.direction WHEN 'reverse' THEN '-' || a.quantity ELSE a.quantity END,
                    CASE a.direction WHEN 'reverse' THEN '-' || a.amount ELSE a.amount END,
                    '0.00', a.unit_price, a.unit, a.description, 500000, a.pricing_basis
                FROM billing_position_allocations a WHERE a.billing_id = :c
            ) ORDER BY sort_order");
        $statement->execute(['a' => $billingId, 'b' => $billingId, 'c' => $billingId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Aufmaßanteile eines erfassten Belegs je Aufmaßbeitrag: Anteile der Positionszeilen abzüglich
     * bisher freigegebener Anteile (netto), mit Abschlussfolge (Freigabe: jüngste zuerst).
     *
     * @return list<array<string,mixed>> measurement_id, key, quantity (netto gebunden), measurement_number, completion_sequence
     */
    public function boundShares(string $billingId): array
    {
        $statement = $this->pdo->prepare("SELECT x.measurement_id, x.key, x.decision_id, SUM(x.quantity) AS quantity, m.measurement_number, m.completion_sequence FROM (
                SELECT s.measurement_id, s.source_type || ':' || s.source_id || ':' || s.node_id AS key, l.quantity_decision_id AS decision_id, CAST(s.quantity AS REAL) AS quantity
                FROM billing_measurement_shares s JOIN billing_lines l ON l.id = s.billing_line_id WHERE l.billing_id = :a
                UNION ALL
                SELECT s.measurement_id, s.source_type || ':' || s.source_id || ':' || s.node_id, r.quantity_decision_id,
                    CASE r.direction WHEN 'release' THEN -CAST(s.quantity AS REAL) ELSE CAST(s.quantity AS REAL) END
                FROM billing_measurement_shares s JOIN billing_releases r ON r.id = s.release_id WHERE r.source_billing_id = :b
                UNION ALL
                SELECT a.measurement_id, a.target_source_type || ':' || a.target_source_id || ':' || a.target_node_id, a.quantity_decision_id,
                    CASE a.direction WHEN 'reverse' THEN -CAST(a.quantity AS REAL) ELSE CAST(a.quantity AS REAL) END
                FROM billing_position_allocations a WHERE a.billing_id = :c AND a.measurement_id IS NOT NULL
            ) x JOIN measurements m ON m.id = x.measurement_id
            GROUP BY x.measurement_id, x.key, x.decision_id HAVING SUM(x.quantity) > 0.0005
            ORDER BY m.completion_sequence DESC");
        $statement->execute(['a' => $billingId, 'b' => $billingId, 'c' => $billingId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Nachlass bzw. Aufschlag je Quelle, den ein Beleg noch trägt: Nachlasszeilen abzüglich der mit
     * Freigaben bereits zurückgegebenen Anteile; dazu der noch gebundene Positionswert je Quelle.
     *
     * @return array<string,array{discount:string,value:string}> Quelle ('type:id') => Werte
     */
    public function boundDiscounts(string $billingId): array
    {
        $statement = $this->pdo->prepare("SELECT source_key, SUM(discount) AS discount, SUM(value) AS value FROM (
                SELECT l.target_source_type || ':' || l.target_source_id AS source_key, CAST(l.line_total AS REAL) AS discount, 0 AS value
                FROM billing_lines l WHERE l.billing_id = :a AND l.line_kind = 'amount_correction' AND l.target_source_type IS NOT NULL AND l.effect = 'billed'
                UNION ALL
                SELECT l.target_source_type || ':' || l.target_source_id, 0, CAST(l.line_total AS REAL)
                FROM billing_lines l WHERE l.billing_id = :b AND l.line_kind = 'position' AND l.effect = 'billed'
                UNION ALL
                SELECT r.target_source_type || ':' || r.target_source_id,
                    CASE r.direction WHEN 'release' THEN -CAST(r.discount_amount AS REAL) ELSE CAST(r.discount_amount AS REAL) END,
                    CASE r.direction WHEN 'release' THEN -CAST(r.amount AS REAL) ELSE CAST(r.amount AS REAL) END
                FROM billing_releases r WHERE r.source_billing_id = :c AND r.target_kind = 'position'
                UNION ALL
                SELECT a.target_source_type || ':' || a.target_source_id,
                    CASE a.direction WHEN 'reverse' THEN -CAST(a.discount_amount AS REAL) ELSE CAST(a.discount_amount AS REAL) END,
                    CASE a.direction WHEN 'reverse' THEN -CAST(a.amount AS REAL) ELSE CAST(a.amount AS REAL) END
                FROM billing_position_allocations a WHERE a.billing_id = :d
            ) GROUP BY source_key");
        $statement->execute(['a' => $billingId, 'b' => $billingId, 'c' => $billingId, 'd' => $billingId]);
        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(string) $row['source_key']] = ['discount' => sprintf('%.2f', (float) $row['discount']), 'value' => sprintf('%.2f', (float) $row['value'])];
        }
        return $result;
    }

    /** Aufmaßanteile von Freigaben (für Wiederbelastung beim Storno einer Korrektur). @param list<string> $releaseIds @return array<string,list<array<string,mixed>>> */
    public function releaseShares(array $releaseIds): array
    {
        if ($releaseIds === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($releaseIds), '?'));
        $statement = $this->pdo->prepare("SELECT s.release_id, s.measurement_id, s.source_type, s.source_id, s.node_id, s.quantity, m.measurement_number
            FROM billing_measurement_shares s JOIN measurements m ON m.id = s.measurement_id WHERE s.release_id IN ({$marks}) ORDER BY s.rowid");
        $statement->execute($releaseIds);
        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(string) $row['release_id']][] = $row;
        }
        return $result;
    }

    /** @param list<array<string,mixed>> $shares */
    public function insertShares(array $shares): void
    {
        $statement = $this->pdo->prepare('INSERT INTO billing_measurement_shares (id, billing_line_id, release_id, order_id, measurement_id, source_type, source_id, node_id, quantity, created_at)
            VALUES (:id, :billing_line_id, :release_id, :order_id, :measurement_id, :source_type, :source_id, :node_id, :quantity, :created_at)');
        foreach ($shares as $share) {
            $statement->execute($share);
        }
    }

    /** Zeilenbetrag eines Entwurfs anpassen (kumulative Rundung beim Vorbereiten). */
    public function updateDraftLineTotal(string $lineId, string $total): void
    {
        $this->pdo->prepare('UPDATE billing_lines SET line_total = :total WHERE id = :id')->execute(['total' => $total, 'id' => $lineId]);
    }

    /**
     * Erfasste Rechnungen des Auftrags ohne vollständige Leistungszuordnung (D15): Basisbelege, die weder
     * Positions- noch Rapportzeilen noch Zuordnungen tragen.
     *
     * @return list<array<string,mixed>>
     */
    public function unassignedInvoices(string $orderId): array
    {
        $statement = $this->pdo->prepare("SELECT b.id, b.billing_number, b.external_number, b.external_date, b.external_net_total, b.kind
            FROM billings b
            WHERE b.order_id = :order AND b.status = 'booked' AND b.kind IN ('invoice', 'partial', 'final', 'replacement')
                AND NOT EXISTS (SELECT 1 FROM billing_lines l WHERE l.billing_id = b.id AND l.line_kind IN ('position', 'work_report_item') AND l.effect = 'billed')
                AND NOT EXISTS (SELECT 1 FROM billing_allocations a WHERE a.billing_id = b.id)
                AND NOT EXISTS (SELECT 1 FROM billing_position_allocations a WHERE a.billing_id = b.id)
                AND b.assignment_completed_at IS NULL
                AND NOT EXISTS (SELECT 1 FROM billings c WHERE c.related_billing_id = b.id AND c.kind = 'cancellation' AND c.status = 'booked')
            ORDER BY b.external_date, b.external_number");
        $statement->execute(['order' => $orderId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Abrechnungsstand je abgeschlossenem Aufmaß für Listen (Anteile in vorbereiteten und erfassten Belegen).
     *
     * @param list<string> $measurementIds
     * @return array<string,array{reserved:string,billed:string}>
     */
    public function shareQuantities(array $measurementIds): array
    {
        if ($measurementIds === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($measurementIds), '?'));
        // Freigegebene Anteile (Phase 5.5.3) mindern die abgerechnete Menge; Wiederbelastungen erhöhen sie wieder.
        $statement = $this->pdo->prepare("SELECT measurement_id, status, SUM(quantity) AS quantity FROM (
                SELECT s.measurement_id, b.status, CAST(s.quantity AS REAL) AS quantity
                FROM billing_measurement_shares s JOIN billing_lines l ON l.id = s.billing_line_id JOIN billings b ON b.id = l.billing_id
                WHERE s.measurement_id IN ({$marks}) AND b.status IN ('prepared', 'booked')
                UNION ALL
                SELECT s.measurement_id, 'booked', CASE r.direction WHEN 'release' THEN -CAST(s.quantity AS REAL) ELSE CAST(s.quantity AS REAL) END
                FROM billing_measurement_shares s JOIN billing_releases r ON r.id = s.release_id
                WHERE s.measurement_id IN ({$marks})
                UNION ALL
                SELECT a.measurement_id, 'booked', CASE a.direction WHEN 'reverse' THEN -CAST(a.quantity AS REAL) ELSE CAST(a.quantity AS REAL) END
                FROM billing_position_allocations a WHERE a.measurement_id IN ({$marks})
            ) GROUP BY measurement_id, status");
        $statement->execute([...$measurementIds, ...$measurementIds, ...$measurementIds]);
        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(string) $row['measurement_id']][$row['status'] === 'prepared' ? 'reserved' : 'billed'] = (string) $row['quantity'];
        }
        return $result;
    }
    /** @param array<string,mixed> $row */
    public function insertAllocation(array $row): void
    {
        $columns = ['id', 'billing_id', 'order_id', 'target_source_type', 'target_source_id', 'target_node_id', 'quantity_decision_id', 'pricing_basis', 'measurement_id',
            'direction', 'reverses_allocation_id', 'quantity', 'unit_price', 'amount', 'discount_amount', 'description', 'unit', 'reason', 'user_id', 'created_at'];
        $this->pdo->prepare('INSERT INTO billing_position_allocations (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')')
            ->execute(array_intersect_key($row, array_flip($columns)));
    }

    /** Eine Positionszuordnung mit Kennzeichen, ob sie bereits aufgehoben ist. @return array<string,mixed>|null */
    public function allocation(string $id): ?array
    {
        $statement = $this->pdo->prepare("SELECT a.*, EXISTS (SELECT 1 FROM billing_position_allocations r WHERE r.reverses_allocation_id = a.id) AS reversed
            FROM billing_position_allocations a WHERE a.id = :id");
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * Positionszuordnungen eines Belegs (mit Aufmaß, Benutzer und Aufhebung) für den Leistungsnachweis.
     *
     * @return list<array<string,mixed>>
     */
    public function allocationsForBilling(string $billingId): array
    {
        $statement = $this->pdo->prepare("SELECT a.*, u.display_name AS user_name, m.measurement_number, m.title AS measurement_title, m.measurement_date,
                m.service_from AS measurement_service_from, m.service_to AS measurement_service_to, m.net_total AS measurement_net_total,
                (SELECT r.id FROM billing_position_allocations r WHERE r.reverses_allocation_id = a.id) AS reversed_by
            FROM billing_position_allocations a LEFT JOIN users u ON u.id = a.user_id LEFT JOIN measurements m ON m.id = a.measurement_id
            WHERE a.billing_id = :billing ORDER BY m.completion_sequence, a.created_at, a.rowid");
        $statement->execute(['billing' => $billingId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Zugeordnete Positionswerte (Betrag + anteiliger Nachlass, netto nach Aufhebungen) je Beleg eines Auftrags. @return array<string,string> */
    public function allocatedByBilling(string $orderId): array
    {
        $statement = $this->pdo->prepare("SELECT billing_id, printf('%.2f', SUM(CASE direction WHEN 'reverse' THEN -1 ELSE 1 END
                * (CAST(amount AS REAL) + CAST(discount_amount AS REAL)))) AS total
            FROM billing_position_allocations WHERE order_id = :order GROUP BY billing_id");
        $statement->execute(['order' => $orderId]);
        return array_map('strval', $statement->fetchAll(PDO::FETCH_KEY_PAIR));
    }
}
