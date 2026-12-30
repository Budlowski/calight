<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\BusinessPartnerInfo;

use App\Support\ListQuery;
use PDO;

final readonly class WorkReportRepository
{
    /** Sortierbare Spalten der Übersicht mit natürlicher Richtung; "total" nur mit Preisrecht. */
    public const LIST_SORTS = ['updated' => 'desc', 'date' => 'desc', 'number' => 'asc', 'order' => 'asc', 'customer' => 'asc', 'status' => 'asc', 'total' => 'desc'];
    public const LIST_FILTERS = ['status', 'confirmation', 'order', 'customer', 'assignment', 'billing'];

    private const CUSTOMER_NAME = "(SELECT bp_name.display_name FROM contacts bp_name WHERE bp_name.id = c.contact_id)";
    private const SELECT = 'w.*, o.order_number, o.title AS order_title, o.status AS order_status, o.order_type, c.customer_number, %s AS customer_name,
        u.display_name AS creator_name, su.display_name AS submitted_by_name, pu.display_name AS processed_by_name, au.display_name AS order_assigned_by_name,
        corrected.report_number AS corrected_number, superseding.report_number AS superseded_by_number,
        (SELECT COUNT(*) FROM work_reports later WHERE later.correction_of_id = w.id) AS correction_count,
        (SELECT group_concat(l.hours, \'|\') FROM work_report_labor l WHERE l.report_id = w.id) AS hour_values,
        (SELECT group_concat(DISTINCT l.worker_name) FROM work_report_labor l WHERE l.report_id = w.id AND l.worker_name <> \'\') AS worker_names';
    // Kunde direkt am Rapport; der Auftrag ist optional (eigenständige Rapporte).
    private const FROM = 'work_reports w JOIN customers c ON c.id = w.customer_id LEFT JOIN orders o ON o.id = w.order_id
        JOIN users u ON u.id = w.created_by_user_id LEFT JOIN users su ON su.id = w.submitted_by_user_id LEFT JOIN users au ON au.id = w.order_assigned_by_user_id
        LEFT JOIN users pu ON pu.id = w.processed_by_user_id LEFT JOIN work_reports corrected ON corrected.id = w.correction_of_id
        LEFT JOIN work_reports superseding ON superseding.id = w.superseded_by_id';

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @param string|null $technicianId Gesetzt für Techniker: eigene Rapporte sowie fremde nur an freigegebenen Aufträgen.
     * @param bool $priceSort Sortierung nach Nettobetrag nur mit Preisrecht.
     * @return array{items:list<array<string,mixed>>,total:int,page:int,perPage:int,pageCount:int,sort:string,dir:string}
     */
    public function page(ListQuery $query, ?string $technicianId, bool $priceSort, ?string $billingCondition = null): array
    {
        $page = (new Paginator($this->pdo))
            ->search($query, ['w.report_number', 'w.description', 'w.contact_person', 'w.work_location', 'o.order_number', 'o.title', self::CUSTOMER_NAME, 'c.customer_number', 'u.display_name']);
        if ($technicianId !== null) {
            // Eigene Rapporte immer, fremde nur an für den Monteur sichtbaren Aufträgen (OrderVisibility).
            $page->where('w.created_by_user_id = :work_technician OR (o.id IS NOT NULL AND ' . OrderVisibility::condition('o', 'work_visibility') . ')',
                ['work_technician' => $technicianId, 'work_visibility' => $technicianId]);
        }
        if ($query->filter('customer') !== null) {
            $page->where('w.customer_id = :work_customer', ['work_customer' => (string) $query->filter('customer')]);
        }
        if ($query->filter('assignment') === 'without_order') {
            $page->where('w.order_id IS NULL');
        } elseif ($query->filter('assignment') === 'with_order') {
            $page->where('w.order_id IS NOT NULL');
        }
        if (in_array($query->filter('status'), ['draft', 'submitted', 'processed'], true)) {
            $page->where('w.status = :work_status', ['work_status' => (string) $query->filter('status')]);
        }
        if (in_array($query->filter('confirmation'), ['none', 'confirmed'], true)) {
            $page->where('w.confirmation_status = :work_confirmation', ['work_confirmation' => (string) $query->filter('confirmation')]);
        }
        if ($query->filter('order') !== null) {
            $page->where('w.order_id = :work_order', ['work_order' => (string) $query->filter('order')]);
        }
        // Abrechnungsstand (Phase 5.4): feste SQL-Bedingung aus WorkReportBillingRepository::listCondition().
        if ($billingCondition !== null) {
            $page->where($billingCondition);
        }
        $sorts = [
            'updated' => 'w.updated_at',
            'date' => 'w.work_date',
            'number' => 'w.report_number COLLATE NOCASE',
            'order' => 'o.order_number COLLATE NOCASE',
            'customer' => self::CUSTOMER_NAME . ' COLLATE NOCASE',
            'status' => "CASE w.status WHEN 'draft' THEN 0 WHEN 'submitted' THEN 1 ELSE 2 END",
            // Nur zum Ordnen; ohne Preisrecht wird nicht nach Beträgen sortiert.
            'total' => $priceSort ? 'CAST(w.net_total AS REAL)' : 'w.updated_at',
        ];
        // RC-034: Abrechnungsstand je Zeile nur mit Preisrecht.
        $select = sprintf(self::SELECT, self::CUSTOMER_NAME) . ($priceSort ? ', (' . WorkReportBillingRepository::stateExpression() . ') AS billing_state' : '');
        return $page->fetch($select, self::FROM, $sorts, 'w.id', $query);
    }

    /** @return array<string,mixed>|null */
    public function find(string $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT ' . sprintf(self::SELECT, self::CUSTOMER_NAME) . ' FROM ' . self::FROM . ' WHERE w.id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    /** @return list<array<string,mixed>> */
    public function forOrder(string $orderId): array
    {
        $statement = $this->pdo->prepare('SELECT ' . sprintf(self::SELECT, self::CUSTOMER_NAME) . ' FROM ' . self::FROM
            . ' WHERE w.order_id = :order ORDER BY w.work_date DESC, w.created_at DESC, w.id');
        $statement->execute(['order' => $orderId]);
        return $statement->fetchAll();
    }

    /** @return list<array<string,mixed>> */
    public function labor(string $reportId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM work_report_labor WHERE report_id = :id ORDER BY sort_order, id');
        $statement->execute(['id' => $reportId]);
        return $statement->fetchAll();
    }

    /** @return list<array<string,mixed>> */
    public function materials(string $reportId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM work_report_materials WHERE report_id = :id ORDER BY sort_order, id');
        $statement->execute(['id' => $reportId]);
        return $statement->fetchAll();
    }

    /** @return list<array<string,mixed>> */
    public function billingItems(string $reportId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM work_report_billing_items WHERE report_id = :id ORDER BY sort_order, id');
        $statement->execute(['id' => $reportId]);
        return $statement->fetchAll();
    }

    /** @param array<string,mixed> $data */
    public function insert(array $data): void
    {
        $this->pdo->prepare('INSERT INTO work_reports
            (id, customer_id, order_id, object_id, work_date, work_date_to, contact_person, work_location, description, notes, status, correction_of_id, version,
             created_by_user_id, created_at, updated_at)
            VALUES (:id, :customer_id, :order_id, :object_id, :work_date, :work_date_to, :contact_person, :work_location, :description, :notes, \'draft\', :correction_of_id, 1,
             :created_by_user_id, :created_at, :updated_at)')->execute($data);
    }

    /** Ändert die Kopfdaten eines Entwurfs nur bei passender Version. @param array<string,mixed> $data */
    public function updateDraft(string $id, int $version, array $data): bool
    {
        $statement = $this->pdo->prepare("UPDATE work_reports SET work_date = :work_date, work_date_to = :work_date_to,
            contact_person = :contact_person, work_location = :work_location, description = :description, notes = :notes, version = version + 1, updated_at = :updated_at
            WHERE id = :id AND version = :version AND status = 'draft'");
        $statement->execute([...$data, 'id' => $id, 'version' => $version]);
        return $statement->rowCount() === 1;
    }

    /** @param list<array<string,mixed>> $labor @param list<array<string,mixed>> $materials */
    public function replaceProof(string $reportId, array $labor, array $materials): void
    {
        // Stundenpositionen behalten ihre ID (Upsert): Die zugehörige zentrale Zeitbuchung
        // (time_entries.work_report_labor_id, ON DELETE CASCADE) bleibt so mit ihren ergänzten
        // Uhrzeiten erhalten. Nur entfernte Positionen werden gelöscht.
        $keep = array_column($labor, 'id');
        $existing = $this->pdo->prepare('SELECT id FROM work_report_labor WHERE report_id = :id');
        $existing->execute(['id' => $reportId]);
        $delete = $this->pdo->prepare('DELETE FROM work_report_labor WHERE id = :id AND report_id = :report');
        foreach ($existing->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if (!in_array($id, $keep, true)) {
                $delete->execute(['id' => $id, 'report' => $reportId]);
            }
        }
        $this->pdo->prepare('DELETE FROM work_report_materials WHERE report_id = :id')->execute(['id' => $reportId]);
        $upsertLabor = $this->pdo->prepare('INSERT INTO work_report_labor
            (id, report_id, employee_id, worker_name, work_date, hours, labor_item_id, labor_item_name, activity, sort_order)
            VALUES (:id, :report_id, :employee_id, :worker_name, :work_date, :hours, :labor_item_id, :labor_item_name, :activity, :sort_order)
            ON CONFLICT(id) DO UPDATE SET employee_id = excluded.employee_id, worker_name = excluded.worker_name, work_date = excluded.work_date, hours = excluded.hours,
                labor_item_id = excluded.labor_item_id, labor_item_name = excluded.labor_item_name, activity = excluded.activity, sort_order = excluded.sort_order
            WHERE work_report_labor.report_id = excluded.report_id');
        foreach ($labor as $row) {
            $upsertLabor->execute($row + ['work_date' => null]);
        }
        $insertMaterial = $this->pdo->prepare('INSERT INTO work_report_materials (id, report_id, quantity, unit, description, sort_order)
            VALUES (:id, :report_id, :quantity, :unit, :description, :sort_order)');
        foreach ($materials as $row) {
            $insertMaterial->execute($row);
        }
    }

    /**
     * Gültigkeitswechsel: Die Korrektur ersetzt ihren Vorgänger. Nur eine eingereichte, noch nicht
     * ersetzte Fassung kann ersetzt werden (atomar; schützt vor konkurrierenden Korrekturen).
     */
    public function supersede(string $previousId, string $correctionId, string $at): bool
    {
        $statement = $this->pdo->prepare("UPDATE work_reports SET superseded_by_id = :correction, superseded_at = :at
            WHERE id = :id AND status <> 'draft' AND superseded_by_id IS NULL");
        $statement->execute(['correction' => $correctionId, 'at' => $at, 'id' => $previousId]);
        return $statement->rowCount() === 1;
    }

    /** IDs der Stundenpositionen eines Rapports. @return list<string> */
    public function laborIds(string $reportId): array
    {
        $statement = $this->pdo->prepare('SELECT id FROM work_report_labor WHERE report_id = :id');
        $statement->execute(['id' => $reportId]);
        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    public function submit(string $id, int $version, string $number, string $userId, string $at, string $hash): bool
    {
        $statement = $this->pdo->prepare("UPDATE work_reports SET status = 'submitted', report_number = :number, submitted_by_user_id = :user,
            submitted_at = :at, submitted_sha256 = :hash, version = version + 1, updated_at = :at
            WHERE id = :id AND version = :version AND status = 'draft'");
        $statement->execute(['number' => $number, 'user' => $userId, 'at' => $at, 'hash' => $hash, 'id' => $id, 'version' => $version]);
        return $statement->rowCount() === 1;
    }

    /** Kaufmännische Positionen ersetzen; nur im Status „eingereicht“. @param list<array<string,mixed>> $items */
    public function replaceBilling(string $id, int $version, array $items, string $at, string $billingMode = 'effort'): bool
    {
        $statement = $this->pdo->prepare("UPDATE work_reports SET billing_mode = :mode, version = version + 1, updated_at = :at
            WHERE id = :id AND version = :version AND status = 'submitted'");
        $statement->execute(['mode' => $billingMode, 'at' => $at, 'id' => $id, 'version' => $version]);
        if ($statement->rowCount() !== 1) {
            return false;
        }
        $this->pdo->prepare('DELETE FROM work_report_billing_items WHERE report_id = :id')->execute(['id' => $id]);
        $insert = $this->pdo->prepare('INSERT INTO work_report_billing_items
            (id, report_id, item_type, description, quantity, unit, unit_price, line_total, cost_item_id, sort_order, billing_mode, billable_quantity)
            VALUES (:id, :report_id, :item_type, :description, :quantity, :unit, :unit_price, :line_total, :cost_item_id, :sort_order, :billing_mode, :billable_quantity)');
        foreach ($items as $item) {
            $insert->execute($item + ['billing_mode' => null, 'billable_quantity' => null]);
        }
        return true;
    }

    public function process(string $id, int $version, string $netTotal, string $userId, string $at): bool
    {
        $statement = $this->pdo->prepare("UPDATE work_reports SET status = 'processed', net_total = :net_total, processed_by_user_id = :user,
            processed_at = :at, version = version + 1, updated_at = :at WHERE id = :id AND version = :version AND status = 'submitted'");
        $statement->execute(['net_total' => $netTotal, 'user' => $userId, 'at' => $at, 'id' => $id, 'version' => $version]);
        return $statement->rowCount() === 1;
    }

    /** Bestätigung, dass diese Korrektur einen bereits bewerteten Rapport ersetzt (E13, Migration 0065). */
    public function confirmEvaluatedReplacement(string $id, string $userId, string $at): void
    {
        $this->pdo->prepare('UPDATE work_reports SET evaluated_replacement_confirmed_at = :at, evaluated_replacement_confirmed_by_user_id = :user
            WHERE id = :id AND evaluated_replacement_confirmed_at IS NULL')->execute(['at' => $at, 'user' => $userId, 'id' => $id]);
    }

    /** Kaufmännische Bearbeitung wieder öffnen; der Leistungsnachweis bleibt unberührt. */
    public function reopen(string $id, int $version, string $at): bool
    {
        $statement = $this->pdo->prepare("UPDATE work_reports SET status = 'submitted', net_total = NULL, processed_by_user_id = NULL,
            processed_at = NULL, version = version + 1, updated_at = :at WHERE id = :id AND version = :version AND status = 'processed'");
        $statement->execute(['at' => $at, 'id' => $id, 'version' => $version]);
        return $statement->rowCount() === 1;
    }

    /**
     * Kundenbestätigung einmalig erfassen, gebunden an die Prüfsumme des eingereichten Stands.
     * Mit $expectedHash wird zusätzlich geprüft, dass genau dieser Stand bestätigt wurde.
     *
     * @param array{path:string,name:string,mime:string,size:int,sha256:string}|null $evidence Nachweisdatei (Unterschrift/Rücklauf)
     */
    public function confirm(string $id, int $version, string $kind, string $method, string $name, string $userId, string $at, ?array $evidence = null, ?string $expectedHash = null): bool
    {
        $statement = $this->pdo->prepare("UPDATE work_reports SET confirmation_status = 'confirmed', confirmation_kind = :kind, confirmation_method = :method,
            confirmed_by_name = :name, confirmed_at = :at, confirmation_recorded_by_user_id = :user, confirmation_sha256 = submitted_sha256,
            confirmation_evidence_path = :evidence_path, confirmation_evidence_name = :evidence_name, confirmation_evidence_mime = :evidence_mime,
            confirmation_evidence_size = :evidence_size, confirmation_evidence_sha256 = :evidence_sha256,
            version = version + 1, updated_at = :at
            WHERE id = :id AND version = :version AND status <> 'draft' AND confirmation_status = 'none'
              AND (:expected_hash IS NULL OR submitted_sha256 = :expected_hash_value)");
        $statement->execute([
            'kind' => $kind, 'method' => $method, 'name' => $name, 'at' => $at, 'user' => $userId, 'id' => $id, 'version' => $version,
            'evidence_path' => $evidence['path'] ?? null, 'evidence_name' => $evidence['name'] ?? null, 'evidence_mime' => $evidence['mime'] ?? null,
            'evidence_size' => $evidence['size'] ?? null, 'evidence_sha256' => $evidence['sha256'] ?? null,
            'expected_hash' => $expectedHash, 'expected_hash_value' => $expectedHash ?? '',
        ]);
        return $statement->rowCount() === 1;
    }

    /** „Zur Bestätigung versendet“ vermerken (nur Hinweis, keine Bestätigung). */
    public function markConfirmationRequested(string $id, int $version, string $userId, string $at): bool
    {
        $statement = $this->pdo->prepare("UPDATE work_reports SET confirmation_requested_at = :at, confirmation_requested_by_user_id = :user,
            version = version + 1, updated_at = :at WHERE id = :id AND version = :version AND status <> 'draft' AND confirmation_status = 'none'");
        $statement->execute(['at' => $at, 'user' => $userId, 'id' => $id, 'version' => $version]);
        return $statement->rowCount() === 1;
    }

    /** Anschrift des Kunden sowie Auftrag und Objekt für die Dokumentausgabe. @return array<string,mixed> */
    public function documentContext(string $id): array
    {
        $statement = $this->pdo->prepare('SELECT w.customer_id,
            o.order_number, o.title AS order_title, p.object_number, p.name AS object_name,
            rec.display_name AS confirmation_recorded_by_name, req.display_name AS confirmation_requested_by_name
            FROM work_reports w JOIN customers c ON c.id = w.customer_id LEFT JOIN orders o ON o.id = w.order_id
            LEFT JOIN objects p ON p.id = w.object_id LEFT JOIN users rec ON rec.id = w.confirmation_recorded_by_user_id
            LEFT JOIN users req ON req.id = w.confirmation_requested_by_user_id WHERE w.id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        return is_array($row) ? self::withCustomerAddress($this->pdo, $row) : [];
    }

    /** Hauptanschrift des Kunden aus dem verknüpften Kontakt ergänzen. @param array<string,mixed> $row @return array<string,mixed> */
    public static function withCustomerAddress(\PDO $pdo, array $row): array
    {
        $customer = (new BusinessPartnerInfo($pdo))->customer((string) $row['customer_id']) ?? [];
        foreach (['street', 'house_number', 'postal_code', 'city', 'country'] as $field) {
            $row[$field] = $customer[$field] ?? '';
        }
        return $row;
    }

    /**
     * Ordnet einen eigenständigen Rapport nachträglich einem Auftrag zu. Leistungsnachweis,
     * Prüfsumme und Abrechnungspositionen bleiben unverändert.
     */
    public function assignOrder(string $id, int $version, string $orderId, ?string $objectId, string $userId, string $at): bool
    {
        $statement = $this->pdo->prepare('UPDATE work_reports SET order_id = :order_id, object_id = :object_id, order_assigned_at = :at, order_assigned_by_user_id = :user,
            version = version + 1, updated_at = :at WHERE id = :id AND version = :version AND order_id IS NULL');
        $statement->execute(['order_id' => $orderId, 'object_id' => $objectId, 'at' => $at, 'user' => $userId, 'id' => $id, 'version' => $version]);
        return $statement->rowCount() === 1;
    }

    /** @return list<array{id:string,customer_number:?string,name:string}> aktive Kunden nur mit Nummer und Name */
    public function activeCustomers(): array
    {
        return $this->pdo->query('SELECT cu.id, cu.customer_number, k.display_name AS name FROM customers cu JOIN contacts k ON k.id = cu.contact_id
            WHERE ' . \App\Application\BusinessPartnerInfo::activeRole('cu', 'k') . ' ORDER BY name COLLATE NOCASE, cu.id')->fetchAll();
    }

    public function customerIsActive(string $id): bool
    {
        $statement = $this->pdo->prepare("SELECT EXISTS(SELECT 1 FROM customers cu JOIN contacts k ON k.id = cu.contact_id
            WHERE cu.id = :id AND " . \App\Application\BusinessPartnerInfo::activeRole('cu', 'k') . ')');
        $statement->execute(['id' => $id]);
        return (bool) $statement->fetchColumn();
    }

    /** @return list<array<string,mixed>> Aufträge mit Kundenbezug für Auswahllisten */
    public function ordersForSelection(): array
    {
        return $this->pdo->query('SELECT id, order_number, title, status, customer_id FROM orders ORDER BY order_number COLLATE NOCASE DESC, id')->fetchAll();
    }

    public function deleteDraft(string $id, int $version): bool
    {
        $statement = $this->pdo->prepare("DELETE FROM work_reports WHERE id = :id AND version = :version AND status = 'draft'");
        $statement->execute(['id' => $id, 'version' => $version]);
        return $statement->rowCount() === 1;
    }

    /** Aktive Artikel für die kaufmännische Übernahme (ohne Einkaufspreise im Ergebnis des Service). @return list<array<string,mixed>> */
    public function catalog(string $search, ?string $type, int $limit): array
    {
        $sql = 'SELECT id, article_number, name, unit, calculation_type, cost_price, markup_percent FROM cost_items WHERE active = 1';
        $parameters = [];
        if ($type !== null) {
            $sql .= ' AND calculation_type = :type';
            $parameters['type'] = $type;
        }
        $index = 0;
        foreach (array_slice(preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 5) as $term) {
            $name = 'term_' . $index++;
            $number = 'number_' . $index;
            $sql .= " AND (calight_fold(name) LIKE :{$name} ESCAPE '\\' OR calight_fold(article_number) LIKE :{$number} ESCAPE '\\')";
            $pattern = '%' . addcslashes(mb_strtolower($term, 'UTF-8'), '%_\\') . '%';
            $parameters[$name] = $pattern;
            $parameters[$number] = $pattern;
        }
        $statement = $this->pdo->prepare($sql . ' ORDER BY name COLLATE NOCASE, id LIMIT ' . max(1, min(200, $limit)));
        $statement->execute($parameters);
        return $statement->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public function costItem(string $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT id, name, unit, calculation_type, cost_price, markup_percent FROM cost_items WHERE id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    /** @return list<array{id:string,display_name:string}> aktive Mitarbeiter ohne Kostensätze */
    public function activeEmployees(): array
    {
        return $this->pdo->query('SELECT id, display_name, user_id FROM employees WHERE active = 1 ORDER BY display_name COLLATE NOCASE, id')->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public function employee(string $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT id, display_name, active FROM employees WHERE id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }
}
