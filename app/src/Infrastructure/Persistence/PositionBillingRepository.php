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
     * Freigaben erscheinen als Zeilen mit Richtung 'release'/'rebill' (Status „gebucht“).
     *
     * @return list<array<string,mixed>>
     */
    public function lines(string $orderId): array
    {
        $statement = $this->pdo->prepare("SELECT l.id, l.billing_id, b.status, b.kind, b.billing_number, b.title AS billing_title, l.line_kind, l.sort_order,
                CASE WHEN l.target_node_id IS NOT NULL THEN l.target_source_type || ':' || l.target_source_id || ':' || l.target_node_id END AS key,
                CASE WHEN l.target_source_type IS NOT NULL AND l.target_node_id IS NULL THEN l.target_source_type || ':' || l.target_source_id END AS source_key,
                l.quantity_decision_id AS decision_id, l.pricing_basis AS basis, l.quantity, l.unit_price, l.line_total AS amount, l.effect, l.description,
                'consume' AS direction
            FROM billing_lines l JOIN billings b ON b.id = l.billing_id
            WHERE l.order_id = :order AND (l.line_kind = 'position' OR (l.line_kind = 'amount_correction' AND l.target_source_type IS NOT NULL))
            UNION ALL
            SELECT r.id, r.billing_id, 'booked', s.kind, s.billing_number, s.title, 'position', 0,
                r.target_source_type || ':' || r.target_source_id || ':' || r.target_node_id, NULL,
                r.quantity_decision_id, NULL, r.quantity, r.unit_price, r.amount, CASE s.kind WHEN 'write_off' THEN 'not_charged' ELSE 'billed' END, '',
                r.direction
            FROM billing_releases r JOIN billings s ON s.id = r.source_billing_id
            WHERE r.order_id = :order2 AND r.target_kind = 'position'");
        $statement->execute(['order' => $orderId, 'order2' => $orderId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Aufmaßanteile des Auftrags (Zeilen und Freigaben).
     *
     * @return list<array<string,mixed>>
     */
    public function shares(string $orderId): array
    {
        $statement = $this->pdo->prepare("SELECT s.id, s.billing_line_id AS line_id, s.release_id, r.direction, s.measurement_id AS root_id,
                s.source_type || ':' || s.source_id || ':' || s.node_id AS key, s.quantity
            FROM billing_measurement_shares s LEFT JOIN billing_releases r ON r.id = s.release_id
            WHERE s.order_id = :order ORDER BY s.rowid");
        $statement->execute(['order' => $orderId]);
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
        $statement = $this->pdo->prepare("SELECT s.measurement_id, b.status, SUM(CAST(s.quantity AS REAL)) AS quantity
            FROM billing_measurement_shares s JOIN billing_lines l ON l.id = s.billing_line_id JOIN billings b ON b.id = l.billing_id
            WHERE s.measurement_id IN ({$marks}) AND b.status IN ('prepared', 'booked') GROUP BY s.measurement_id, b.status");
        $statement->execute($measurementIds);
        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(string) $row['measurement_id']][$row['status'] === 'prepared' ? 'reserved' : 'billed'] = (string) $row['quantity'];
        }
        return $result;
    }
}
