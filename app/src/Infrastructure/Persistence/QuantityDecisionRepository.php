<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Support\Uuid;
use PDO;

/**
 * Kaufmännische Mengenentscheidungen je Vertragsposition (Phase 5.5.1, Migration 0073).
 * Nur hinzufügbar; die Reihenfolge der Anlage (rowid) ist Teil der fachlichen Ereignisfolge.
 */
final class QuantityDecisionRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    /** @return list<array<string,mixed>> alle Entscheidungen des Auftrags in Anlagereihenfolge, mit Benutzername */
    public function forOrder(string $orderId): array
    {
        $statement = $this->pdo->prepare('SELECT d.*, d.rowid AS sequence, u.display_name AS user_name,
                b.billing_number AS write_off_number, o.offer_number AS change_order_number, o.status AS change_order_status
            FROM order_quantity_decisions d
            LEFT JOIN users u ON u.id = d.user_id
            LEFT JOIN billings b ON b.id = d.write_off_billing_id
            LEFT JOIN offers o ON o.id = d.change_order_id
            WHERE d.order_id = :order ORDER BY d.rowid');
        $statement->execute(['order' => $orderId]);
        return $statement->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public function find(string $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM order_quantity_decisions WHERE id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> aktive (nicht abgelöste) Entscheidungen, die eine Ausbuchung tragen */
    public function activeForWriteOff(string $billingId): array
    {
        $statement = $this->pdo->prepare('SELECT d.* FROM order_quantity_decisions d WHERE d.write_off_billing_id = :billing
            AND NOT EXISTS (SELECT 1 FROM order_quantity_decisions n WHERE n.supersedes_id = d.id)');
        $statement->execute(['billing' => $billingId]);
        return $statement->fetchAll();
    }

    /**
     * Nachfolgende Entscheidung, die eine bestehende ablöst (gleiche Position und Art), eingeordnet
     * nach dem zuletzt abgeschlossenen Aufmaß des Auftrags.
     *
     * @param array<string,mixed> $previous
     * @param array<string,mixed> $changes
     * @return array<string,mixed>
     */
    public function successor(array $previous, array $changes): array
    {
        $keep = ['order_id', 'target_source_type', 'target_source_id', 'target_node_id', 'position_number', 'short_text', 'unit', 'contract_unit_price', 'kind', 'basis_quantity'];
        return $changes + array_intersect_key($previous, array_flip($keep)) + [
            'id' => Uuid::v4(), 'supersedes_id' => $previous['id'], 'unit_price' => null, 'agreement_reference' => '',
            'after_measurement_id' => $this->lastMeasurementId((string) $previous['order_id']),
        ];
    }

    /** Zuletzt abgeschlossenes Aufmaß des Auftrags (gleiche Reihenfolge wie MeasurementRepository::completedItems). */
    public function lastMeasurementId(string $orderId): ?string
    {
        $statement = $this->pdo->prepare("SELECT id FROM measurements WHERE order_id = :order AND status = 'completed'
            ORDER BY completed_at DESC, length(measurement_number) DESC, measurement_number DESC LIMIT 1");
        $statement->execute(['order' => $orderId]);
        $id = $statement->fetchColumn();
        return $id === false ? null : (string) $id;
    }

    /** @param array<string,mixed> $data */
    public function insert(array $data): void
    {
        $columns = array_keys($data);
        $this->pdo->prepare('INSERT INTO order_quantity_decisions (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')')->execute($data);
    }

    /**
     * Status der Nachträge (Revisionsketten) eines Auftrags, je Kettenwurzel: aktuelle Revision,
     * Status und – falls angenommen – der übernommene Stand (order_addenda).
     *
     * @return array<string,array{status:string,number:string,addendumId:?string}>
     */
    public function changeOrderStates(string $orderId): array
    {
        $states = [];
        foreach ($this->changeOrders($orderId) as $row) {
            $state = ['status' => $row['addendumId'] !== null ? 'commissioned' : $row['status'], 'number' => $row['number'], 'addendumId' => $row['addendumId']];
            // Nachtragskette unter jeder ihrer Revisionen auffindbar (Verknüpfung speichert die gewählte Revision).
            $states[$row['rootId']] = $state;
            $states[$row['id']] = $state;
        }
        $revisions = $this->pdo->prepare("SELECT id, COALESCE(revision_root_id, id) AS root_id FROM offers WHERE order_id = :order AND document_type = 'change_order'");
        $revisions->execute(['order' => $orderId]);
        foreach ($revisions->fetchAll() as $row) {
            if (isset($states[(string) $row['root_id']])) {
                $states[(string) $row['id']] = $states[(string) $row['root_id']];
            }
        }
        return $states;
    }

    /**
     * Nachträge (aktuelle Revision je Kette) des Auftrags zur Auswahl beim Übertrag.
     *
     * @return list<array{id:string,rootId:string,number:string,title:string,status:string,addendumId:?string}>
     */
    public function changeOrders(string $orderId): array
    {
        $statement = $this->pdo->prepare("SELECT COALESCE(o.revision_root_id, o.id) AS root_id, o.id, o.status, o.list_title AS title,
                COALESCE(o.offer_number, root.offer_number) AS number, a.id AS addendum_id
            FROM offers o
            LEFT JOIN offers root ON root.id = COALESCE(o.revision_root_id, o.id)
            LEFT JOIN order_addenda a ON a.revision_root_id = COALESCE(o.revision_root_id, o.id)
            WHERE o.order_id = :order AND o.document_type = 'change_order'
                AND NOT EXISTS (SELECT 1 FROM offers newer WHERE COALESCE(newer.revision_root_id, newer.id) = COALESCE(o.revision_root_id, o.id)
                    AND newer.revision_number > o.revision_number)");
        $statement->execute(['order' => $orderId]);
        return array_map(static fn (array $row): array => ['id' => (string) $row['id'], 'rootId' => (string) $row['root_id'], 'number' => (string) ($row['number'] ?? ''),
            'title' => (string) ($row['title'] ?? ''), 'status' => (string) $row['status'], 'addendumId' => $row['addendum_id'] !== null ? (string) $row['addendum_id'] : null],
            $statement->fetchAll());
    }
}
