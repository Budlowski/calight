<?php
declare(strict_types=1);
namespace App\Infrastructure\Persistence;

use App\Application\BusinessPartnerInfo;
use App\Support\ListQuery;
use PDO;
final readonly class OrderRepository
{
 public function __construct(private PDO $pdo){}
 /** @return list<array<string,mixed>> */ public function all():array{return$this->pdo->query("SELECT o.*,p.name project_name,p.project_number,c.customer_number,(SELECT bp_name.display_name FROM contacts bp_name WHERE bp_name.id = c.contact_id) customer_name,COALESCE(ofr.offer_number,root.offer_number) source_offer_number,ofr.revision_number source_revision FROM orders o JOIN customers c ON c.id=o.customer_id LEFT JOIN projects p ON p.id=o.project_id LEFT JOIN offers ofr ON ofr.id=o.source_offer_id LEFT JOIN offers root ON root.id=ofr.revision_root_id ORDER BY o.updated_at DESC")->fetchAll();}
 /** @return array<string,mixed>|null */ public function find(string $id):?array{$s=$this->pdo->prepare("SELECT o.*,p.name project_name,p.project_number,c.customer_number,(SELECT bp_name.display_name FROM contacts bp_name WHERE bp_name.id = c.contact_id) customer_name,COALESCE(ofr.offer_number,root.offer_number) source_offer_number,ofr.revision_number source_revision FROM orders o JOIN customers c ON c.id=o.customer_id LEFT JOIN projects p ON p.id=o.project_id LEFT JOIN offers ofr ON ofr.id=o.source_offer_id LEFT JOIN offers root ON root.id=ofr.revision_root_id WHERE o.id=:id");$s->execute(['id'=>$id]);$r=$s->fetch();return is_array($r)?$r:null;}
    /** Sortierbare Spalten der Auftragsübersicht mit natürlicher Richtung. */
    public const LIST_SORTS = ['updated' => 'desc', 'number' => 'asc', 'title' => 'asc', 'customer' => 'asc', 'status' => 'asc', 'date' => 'desc', 'total' => 'desc'];
    public const LIST_FILTERS = ['status', 'type', 'billing'];

    /**
     * @param string|null $technicianId Monteur: nur für ihn sichtbare Aufträge (OrderVisibility).
     * @param string|null $projectId Nur Aufträge dieses Objekts (Objektübersicht).
     * @return array{items:list<array<string,mixed>>,total:int,page:int,perPage:int,pageCount:int,sort:string,dir:string}
     */
    public function page(ListQuery $query, ?string $technicianId, ?string $projectId = null, ?string $customerId = null, bool $commercial = true): array
    {
        // Ohne Preisrecht ordnet „Status“ nur nach dem operativen Status (kein Rückschluss auf den Abschluss).
        $statusSort = $commercial
            ? "CASE WHEN o.billing_closed_at IS NOT NULL THEN 3 WHEN o.status = 'open' THEN 0 WHEN o.status = 'in_progress' THEN 1 WHEN o.status = 'completed' THEN 2 ELSE 3 END"
            : "CASE o.status WHEN 'open' THEN 0 WHEN 'in_progress' THEN 1 ELSE 2 END";
        $customer = "(SELECT bp_name.display_name FROM contacts bp_name WHERE bp_name.id = c.contact_id)";
        $sourceNumber = 'COALESCE(ofr.offer_number, root.offer_number)';
        $page = (new Paginator($this->pdo))
            ->search($query, ['o.order_number', 'o.title', 'o.description', $customer, 'c.customer_number', 'p.name', 'p.project_number', $sourceNumber]);
        if ($technicianId !== null) {
            $page->where(OrderVisibility::condition('o', 'order_visibility'), ['order_visibility' => $technicianId]);
        }
        if ($projectId !== null) {
            $page->where('o.project_id = :order_project', ['order_project' => $projectId]);
        }
        if ($customerId !== null) {
            $page->where('o.customer_id = :order_customer', ['order_customer' => $customerId]);
        }
        if (in_array($query->filter('status'), ['open', 'in_progress', 'completed'], true)) {
            $page->where('o.status = :order_status', ['order_status' => (string) $query->filter('status')]);
        } elseif ($query->filter('status') === 'invoiced') {
            // Frühere Links auf „Abgerechnet“ (bis Phase 5.1): entspricht kaufmännisch abgeschlossen.
            $page->where('o.billing_closed_at IS NOT NULL');
        } elseif ($query->filter('status') === 'active') {
            // Sammelfilter „aktiv“ (mobile Auftragsliste): offen oder in Bearbeitung.
            $page->where("o.status IN ('open', 'in_progress')");
        }
        // Kaufmännischer Abschluss (Phase 5.1): „offen“ = operativ abgeschlossen und kaufmännisch offen.
        if ($query->filter('billing') === 'open') {
            $page->where("o.status = 'completed' AND o.billing_closed_at IS NULL");
        } elseif ($query->filter('billing') === 'closed') {
            $page->where('o.billing_closed_at IS NOT NULL');
        }
        if (in_array($query->filter('type'), ['offer', 'regie'], true)) {
            $page->where('o.order_type = :order_type', ['order_type' => (string) $query->filter('type')]);
        }

        return $page->fetch(
            "o.id, o.order_number, o.customer_id, o.project_id, o.source_offer_id, o.order_type, o.title, o.description, o.order_date,
             o.status, o.updated_at, o.original_net_total, o.billing_closed_at, o.billing_closure_kind, o.billing_closure_reason, p.name AS project_name, p.project_number, c.customer_number,
             p.site_street, p.site_house_number, p.site_postal_code, p.site_city, p.site_address,
             {$customer} AS customer_name, {$sourceNumber} AS source_offer_number, ofr.revision_number AS source_revision,
             (SELECT group_concat(a.net_total, '|') FROM order_addenda a WHERE a.order_id = o.id) AS addenda_net_totals",
            'orders o JOIN customers c ON c.id = o.customer_id
             LEFT JOIN projects p ON p.id = o.project_id
             LEFT JOIN offers ofr ON ofr.id = o.source_offer_id
             LEFT JOIN offers root ON root.id = ofr.revision_root_id',
            [
                'updated' => 'o.updated_at',
                'number' => 'o.order_number COLLATE NOCASE',
                'title' => 'o.title COLLATE NOCASE',
                'customer' => "{$customer} COLLATE NOCASE",
                'status' => $statusSort,
                'date' => 'o.order_date',
                // Nur zum Ordnen; Regieaufträge ohne vereinbarte Summe stehen am Ende.
                'total' => 'CASE WHEN o.original_net_total IS NULL AND NOT EXISTS (SELECT 1 FROM order_addenda a WHERE a.order_id = o.id) THEN NULL
                    ELSE COALESCE(CAST(o.original_net_total AS REAL), 0) + COALESCE((SELECT SUM(CAST(a.net_total AS REAL)) FROM order_addenda a WHERE a.order_id = o.id), 0) END',
            ],
            'o.id',
            $query,
        );
    }

 /** Ansprechpartner eines Auftrags (Phase 4.3), Hauptansprechpartner zuerst. @return list<array<string,mixed>> */
 public function contacts(string $orderId):array{$s=$this->pdo->prepare('SELECT contact_id,is_primary,sort_order FROM order_contacts WHERE order_id=:id ORDER BY is_primary DESC,sort_order,created_at');$s->execute(['id'=>$orderId]);return$s->fetchAll(PDO::FETCH_ASSOC);}
 /** @param list<array{id:string,primary:bool}> $rows */
 public function replaceContacts(string $orderId,array $rows,string $now):void{$this->pdo->prepare('DELETE FROM order_contacts WHERE order_id=:id')->execute(['id'=>$orderId]);$s=$this->pdo->prepare('INSERT INTO order_contacts(order_id,contact_id,is_primary,sort_order,created_at) VALUES(:order,:contact,:primary,:sort,:now)');foreach(array_values($rows) as $index=>$row)$s->execute(['order'=>$orderId,'contact'=>$row['id'],'primary'=>$row['primary']?1:0,'sort'=>$index,'now'=>$now]);}
 /** @param array<string,mixed> $d */ public function insert(array $d):void{$s=$this->pdo->prepare('INSERT INTO orders(id,order_number,customer_id,project_id,source_offer_id,order_type,title,description,order_date,status,basis_json,basis_sha256,original_net_total,created_at,updated_at) VALUES(:id,:order_number,:customer_id,:project_id,:source_offer_id,:order_type,:title,:description,:order_date,:status,:basis_json,:basis_sha256,:original_net_total,:created_at,:updated_at)');$s->execute($d);}
 public function updateDetails(string $id,string $expectedUpdatedAt,string $title,string $description,?string $projectId,string $updatedAt):bool{$s=$this->pdo->prepare('UPDATE orders SET title=:title,description=:description,project_id=:project_id,updated_at=:updated_at WHERE id=:id AND updated_at=:expected_updated_at');$s->execute(['title'=>$title,'description'=>$description,'project_id'=>$projectId,'updated_at'=>$updatedAt,'id'=>$id,'expected_updated_at'=>$expectedUpdatedAt]);return$s->rowCount()===1;}
 public function addProjectHistory(string $orderId,?string $previousProjectId,?string $newProjectId,string $userId,string $at):void{$s=$this->pdo->prepare('INSERT INTO order_project_history(id,order_id,previous_project_id,new_project_id,changed_by_user_id,changed_at) VALUES(:id,:order,:previous,:new,:user,:at)');$s->execute(['id'=>\App\Support\Uuid::v4(),'order'=>$orderId,'previous'=>$previousProjectId,'new'=>$newProjectId,'user'=>$userId,'at'=>$at]);}
 /** @return list<array<string,mixed>> */ public function projectHistory(string $id):array{$s=$this->pdo->prepare('SELECT h.*, old.name AS previous_project_name, old.project_number AS previous_project_number, new.name AS new_project_name, new.project_number AS new_project_number, u.display_name AS changed_by_name FROM order_project_history h LEFT JOIN projects old ON old.id=h.previous_project_id LEFT JOIN projects new ON new.id=h.new_project_id JOIN users u ON u.id=h.changed_by_user_id WHERE h.order_id=:id ORDER BY h.changed_at DESC,h.rowid DESC');$s->execute(['id'=>$id]);return$s->fetchAll();}
    /** Statuswechsel mit Verlaufseintrag (Art, Benutzer, Begründung, bestätigte offene Vorgänge; Migration 0051). Optimistisch über den erwarteten Status. */
    public function changeStatus(string $id, string $from, string $to, string $historyId, string $at, ?string $userId = null, string $kind = 'advance', string $reason = '', string $openItemsJson = '[]'): bool
    {
        $s = $this->pdo->prepare('UPDATE orders SET status=:to,updated_at=:at WHERE id=:id AND status=:from');
        $s->execute(['to' => $to, 'at' => $at, 'id' => $id, 'from' => $from]);
        if ($s->rowCount() !== 1) {
            return false;
        }
        $this->addHistory($id, $from, $to, $historyId, $at, $userId, $kind, $reason, $openItemsJson);
        return true;
    }

    public function addHistory(string $id, ?string $from, string $to, string $historyId, string $at, ?string $userId = null, ?string $kind = null, string $reason = '', string $openItemsJson = '[]'): void
    {
        $h = $this->pdo->prepare('INSERT INTO order_status_history(id,order_id,previous_status,new_status,changed_at,changed_by_user_id,change_kind,reason,open_items_json)
            VALUES(:hid,:id,:from,:to,:at,:user,:kind,:reason,:items)');
        $h->execute(['hid' => $historyId, 'id' => $id, 'from' => $from, 'to' => $to, 'at' => $at, 'user' => $userId,
            'kind' => $kind ?? ($from === null ? 'create' : 'advance'), 'reason' => $reason, 'items' => $openItemsJson]);
    }

    /**
     * Ausführungsbezogener Kontext eines Auftrags: Adresse seines Objekts sowie Anschrift, Kontaktdaten
     * und Ansprechpartner des Auftragskunden. Enthält keine kaufmännischen Werte und keine weiteren
     * Vorgänge oder Kunden des Objekts (Objekte sind kundenunabhängig).
     *
     * Mit $businessOnly (Benutzer ohne allgemeinen Kontaktzugriff, z. B. Monteure) nur geschäftliche
     * bzw. nicht ausdrücklich private Telefonnummern und E-Mail-Adressen, nie Fax.
     *
     * @return array{project:array<string,mixed>|null,customer:array<string,mixed>|null,contacts:list<array<string,mixed>>,objectContacts:list<array<string,mixed>>}
     */
    public function executionContext(string $orderId, bool $businessOnly = false): array
    {
        $statement = $this->pdo->prepare(
            "SELECT o.customer_id, o.project_id,
                p.site_street, p.site_house_number, p.site_postal_code, p.site_city, p.site_country, p.site_address
             FROM orders o
             LEFT JOIN projects p ON p.id = o.project_id
             WHERE o.id = :id"
        );
        $statement->execute(['id' => $orderId]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            return ['project' => null, 'customer' => null, 'contacts' => [], 'objectContacts' => []];
        }
        // Kundendaten und Ansprechpartner aus den verknüpften Kontakten (Reihenfolge der Beziehung).
        $partners = new BusinessPartnerInfo($this->pdo);
        $customer = $partners->customer((string) $row['customer_id']) ?? [];
        foreach (['street', 'house_number', 'postal_code', 'city', 'country', 'phone', 'email'] as $field) {
            $row[$field] = $customer[$field] ?? '';
        }
        if ($businessOnly) {
            $vcard = $this->pdo->prepare('SELECT vcard FROM contacts WHERE id = :id');
            $vcard->execute(['id' => (string) ($customer['contact_id'] ?? '')]);
            $communication = BusinessPartnerInfo::communication(BusinessPartnerInfo::document((string) $vcard->fetchColumn()), true);
            $row['phone'] = $communication['phone'] !== '' ? $communication['phone'] : $communication['mobile'];
            $row['email'] = $communication['email'];
        }
        return [
            'project' => $row['project_id'] !== null ? [
                'street' => $row['site_street'], 'houseNumber' => $row['site_house_number'], 'postalCode' => $row['site_postal_code'],
                'city' => $row['site_city'], 'country' => $row['site_country'], 'freeText' => $row['site_address'],
            ] : null,
            'customer' => [
                'street' => $row['street'], 'houseNumber' => $row['house_number'], 'postalCode' => $row['postal_code'],
                'city' => $row['city'], 'country' => $row['country'], 'phone' => $row['phone'], 'email' => $row['email'],
            ],
            'contacts' => $this->mobileContacts($orderId, $partners, $businessOnly) ?: $partners->contactPersons((string) $row['customer_id'], 5, $businessOnly),
            // Objektbezogene Ansprechpartner (Migration 0063) als eigene Gruppe; archivierte entfallen.
            'objectContacts' => $row['project_id'] !== null ? array_values(array_filter(
                (new \App\Application\ProjectContacts($this->pdo))->forProject((string) $row['project_id'], null, null, $businessOnly),
                static fn (array $contact): bool => $contact['contactStatus'] !== 'archived',
            )) : [],
        ];
    }

    /**
     * Ausdrücklich zugeordnete Ansprechpartner (Phase 4.3) in der Form von contactPersons();
     * ohne Zuordnung zeigt die mobile Ansicht wie bisher die Ansprechpartner des Kunden.
     *
     * @return list<array<string,mixed>>
     */
    private function mobileContacts(string $orderId, BusinessPartnerInfo $partners, bool $businessOnly = false): array
    {
        $statement = $this->pdo->prepare('SELECT oc.contact_id, cu.contact_id AS customer_contact_id FROM order_contacts oc
            JOIN orders o ON o.id = oc.order_id JOIN customers cu ON cu.id = o.customer_id
            WHERE oc.order_id = :id ORDER BY oc.is_primary DESC, oc.sort_order');
        $statement->execute(['id' => $orderId]);
        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $person = $partners->person((string) $row['contact_id'], (string) $row['customer_contact_id'], $businessOnly);
            if ($person !== null) {
                $result[] = ['first_name' => $person['name'], 'last_name' => '', 'function' => $person['function'],
                    'phone' => $person['phone'], 'mobile' => $person['mobile'], 'email' => $person['email']];
            }
        }
        return $result;
    }

    /** Auftrag für den Benutzer sichtbar (OrderVisibility)? @param array<string,mixed> $actor */
    public function visibleTo(string $orderId, array $actor): bool
    {
        return OrderVisibility::visible($this->pdo, $orderId, $actor);
    }

    /** Zugeordnete Mitarbeiter eines Auftrags. @return list<array<string,mixed>> */
    public function assignedEmployees(string $orderId): array
    {
        $statement = $this->pdo->prepare('SELECT e.id, e.display_name, e.personnel_number, e.active, e.user_id, oe.assigned_at, u.display_name AS assigned_by_name
            FROM order_employees oe JOIN employees e ON e.id = oe.employee_id LEFT JOIN users u ON u.id = oe.assigned_by_user_id
            WHERE oe.order_id = :order ORDER BY e.display_name COLLATE NOCASE, e.id');
        $statement->execute(['order' => $orderId]);
        return $statement->fetchAll();
    }

    /** Zuordnung anlegen (idempotent). */
    public function assignEmployee(string $orderId, string $employeeId, ?string $userId, string $now): bool
    {
        $statement = $this->pdo->prepare('INSERT OR IGNORE INTO order_employees (order_id, employee_id, assigned_by_user_id, assigned_at) VALUES (:order, :employee, :user, :now)');
        $statement->execute(['order' => $orderId, 'employee' => $employeeId, 'user' => $userId, 'now' => $now]);
        return $statement->rowCount() === 1;
    }

    /** Zuordnung entfernen; Zeiten, Berichte und andere Vorgänge bleiben unberührt. */
    public function removeEmployee(string $orderId, string $employeeId): bool
    {
        $statement = $this->pdo->prepare('DELETE FROM order_employees WHERE order_id = :order AND employee_id = :employee');
        $statement->execute(['order' => $orderId, 'employee' => $employeeId]);
        return $statement->rowCount() === 1;
    }

    /** Mitarbeiter-ID zu einem Benutzerkonto (nur über employees.user_id). */
    public function employeeIdForUser(string $userId): ?string
    {
        $statement = $this->pdo->prepare('SELECT id FROM employees WHERE user_id = :user');
        $statement->execute(['user' => $userId]);
        $id = $statement->fetchColumn();
        return $id === false ? null : (string) $id;
    }

    /** Kaufmännischer Abschluss: nur operativ abgeschlossene, kaufmännisch offene Aufträge. */
    public function closeBilling(string $id, string $kind, string $reason, string $userId, string $at): bool
    {
        $s = $this->pdo->prepare("UPDATE orders SET billing_closed_at = :at, billing_closed_by_user_id = :user, billing_closure_kind = :kind,
            billing_closure_reason = :reason, updated_at = :at WHERE id = :id AND status = 'completed' AND billing_closed_at IS NULL");
        $s->execute(['at' => $at, 'user' => $userId, 'kind' => $kind, 'reason' => $reason, 'id' => $id]);
        return $s->rowCount() === 1;
    }

    /** Wiedereröffnung: nur wenn die erwartete Abschlussart noch besteht (Konkurrenzschutz). */
    public function reopenBilling(string $id, string $expectedKind, string $at): bool
    {
        $s = $this->pdo->prepare("UPDATE orders SET billing_closed_at = NULL, billing_closed_by_user_id = NULL, billing_closure_kind = NULL,
            billing_closure_reason = '', updated_at = :at WHERE id = :id AND billing_closure_kind = :kind AND billing_closed_at IS NOT NULL");
        $s->execute(['at' => $at, 'id' => $id, 'kind' => $expectedKind]);
        return $s->rowCount() === 1;
    }

    public function addBillingHistory(string $orderId, string $action, string $kind, string $reason, string $openItemsJson, string $userId, string $at): void
    {
        $this->pdo->prepare('INSERT INTO order_billing_history (id, order_id, action, closure_kind, reason, open_items_json, changed_by_user_id, changed_at)
            VALUES (:id, :order, :action, :kind, :reason, :items, :user, :at)')
            ->execute(['id' => \App\Support\Uuid::v4(), 'order' => $orderId, 'action' => $action, 'kind' => $kind, 'reason' => $reason,
                'items' => $openItemsJson, 'user' => $userId, 'at' => $at]);
    }

    /** Verlauf des kaufmännischen Abschlusses, neueste zuerst. @return list<array<string,mixed>> */
    public function billingHistory(string $orderId): array
    {
        $s = $this->pdo->prepare('SELECT h.*, u.display_name AS changed_by_name FROM order_billing_history h
            LEFT JOIN users u ON u.id = h.changed_by_user_id WHERE h.order_id = :id ORDER BY h.changed_at DESC, h.rowid DESC');
        $s->execute(['id' => $orderId]);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }

 /** @return list<array<string,mixed>> */ public function history(string $id):array{$s=$this->pdo->prepare('SELECT h.*, u.display_name AS changed_by_name FROM order_status_history h LEFT JOIN users u ON u.id = h.changed_by_user_id WHERE h.order_id=:id ORDER BY h.changed_at DESC, h.rowid DESC');$s->execute(['id'=>$id]);return$s->fetchAll();}
 /** @return list<array<string,mixed>> */ public function changeOrders(string $orderId):array{$s=$this->pdo->prepare("SELECT o.*,COALESCE(o.offer_number,root.offer_number) effective_offer_number,accepted.offer_revision_id accepted_revision_id,accepted.net_total accepted_net_total,accepted.accepted_at,accepted_revision.revision_number accepted_revision_number FROM offers o LEFT JOIN offers root ON root.id=COALESCE(o.revision_root_id,o.id) LEFT JOIN order_addenda accepted ON accepted.revision_root_id=COALESCE(o.revision_root_id,o.id) LEFT JOIN offers accepted_revision ON accepted_revision.id=accepted.offer_revision_id WHERE o.order_id=:order_id AND o.document_type='change_order' AND NOT EXISTS(SELECT 1 FROM offers newer WHERE COALESCE(newer.revision_root_id,newer.id)=COALESCE(o.revision_root_id,o.id) AND newer.revision_number>o.revision_number) ORDER BY o.created_at DESC");$s->execute(['order_id'=>$orderId]);return$s->fetchAll();}
 /** @return list<array<string,mixed>> */ public function acceptedAddenda(string $orderId):array{$s=$this->pdo->prepare('SELECT * FROM order_addenda WHERE order_id=:id ORDER BY accepted_at');$s->execute(['id'=>$orderId]);return$s->fetchAll();}
 /** @param array<string,mixed> $data */ public function addAcceptedAddendum(array $data):void{$s=$this->pdo->prepare('INSERT INTO order_addenda(id,order_id,offer_revision_id,revision_root_id,basis_json,basis_sha256,net_total,accepted_at) VALUES(:id,:order_id,:offer_revision_id,:revision_root_id,:basis_json,:basis_sha256,:net_total,:accepted_at)');$s->execute($data);}
}
