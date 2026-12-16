<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\BusinessPartnerInfo;
use App\Support\ListQuery;
use PDO;

final readonly class CustomerProjectRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** @return list<array<string,mixed>> */
    public function customers(): array
    {
        // Kontaktdaten liefert BusinessPartnerInfo; hier nur Rolle, Reihenfolge und Zähler.
        return $this->pdo->query('SELECT c.id,
            ' . self::CUSTOMER_OBJECT_COUNT . ' AS project_count,
            (SELECT COUNT(*) FROM offers o WHERE o.customer_id=c.id) AS offer_count
            FROM customers c
            ORDER BY c.active DESC, c.customer_number COLLATE NOCASE, ' . BusinessPartnerInfo::customerName('c') . ' COLLATE NOCASE')->fetchAll();
    }

    /** Sortierbare Spalten der Kundenübersicht mit natürlicher Richtung. */
    public const CUSTOMER_SORTS = ['updated' => 'desc', 'number' => 'asc', 'name' => 'asc', 'city' => 'asc', 'type' => 'asc'];
    public const CUSTOMER_FILTERS = ['type', 'archived'];
    // Kontaktdaten kommen aus dem Kontakt der Kundenrolle (Phase 4.1, BusinessPartnerInfo).
    /**
     * Objekte eines Kunden ergeben sich ausschließlich aus seinen Angeboten und Aufträgen
     * (Objekte selbst sind kundenunabhängig).
     */
    private const CUSTOMER_OBJECT_COUNT = '(SELECT COUNT(*) FROM (SELECT o.project_id FROM offers o WHERE o.customer_id=c.id AND o.project_id IS NOT NULL
        UNION SELECT r.project_id FROM orders r WHERE r.customer_id=c.id AND r.project_id IS NOT NULL))';

    /** @return array{items:list<array<string,mixed>>,total:int,page:int,perPage:int,pageCount:int,sort:string,dir:string} */
    public function customerPage(ListQuery $query): array
    {
        $name = BusinessPartnerInfo::customerName('c');
        $type = BusinessPartnerInfo::customerType('c');
        $city = BusinessPartnerInfo::city('c');
        $page = (new Paginator($this->pdo))
            ->search($query, ['c.customer_number', BusinessPartnerInfo::searchText('c'), BusinessPartnerInfo::contactPersonNames('c')]);
        if ($query->filter('archived') !== '1') {
            $page->where('c.active = 1');
        }
        if (in_array($query->filter('type'), ['company', 'private'], true)) {
            $page->where("{$type} = :customer_type", ['customer_type' => (string) $query->filter('type')]);
        }

        return $page->fetch(
            "c.id, c.customer_number, {$type} AS customer_type, " . BusinessPartnerInfo::postalCode('c') . " AS postal_code, {$city} AS city,
             c.active, c.updated_at, {$name} AS display_name,
             " . BusinessPartnerInfo::contactPersonCount('c') . " AS contact_count,
             " . self::CUSTOMER_OBJECT_COUNT . " AS project_count,
             (SELECT COUNT(DISTINCT COALESCE(o.revision_root_id, o.id)) FROM offers o WHERE o.customer_id=c.id) AS offer_count",
            'customers c',
            [
                'updated' => 'c.updated_at',
                'number' => 'c.customer_number COLLATE NOCASE',
                'name' => "{$name} COLLATE NOCASE",
                'city' => "NULLIF({$city}, '') COLLATE NOCASE",
                'type' => $type,
            ],
            'c.id',
            $query,
        );
    }

    /** Sortierbare Spalten der Objektübersicht mit natürlicher Richtung. */
    public const PROJECT_SORTS = ['updated' => 'desc', 'number' => 'asc', 'name' => 'asc', 'type' => 'asc', 'status' => 'asc', 'city' => 'asc'];
    public const PROJECT_FILTERS = ['status', 'type'];
    /** Objekttypen (projects.object_type); dienen nur der Organisation und Filterung. */
    public const OBJECT_TYPES = ['building', 'site', 'facility', 'project', 'other'];

    /** @return array{items:list<array<string,mixed>>,total:int,page:int,perPage:int,pageCount:int,sort:string,dir:string} */
    public function projectPage(ListQuery $query): array
    {
        $page = (new Paginator($this->pdo))
            ->search($query, ['p.project_number', 'p.name', 'p.site_street', 'p.site_postal_code', 'p.site_city', 'p.site_address']);
        if (in_array($query->filter('status'), ['active', 'archived'], true)) {
            $page->where('p.status = :project_status', ['project_status' => (string) $query->filter('status')]);
        }
        if (in_array($query->filter('type'), self::OBJECT_TYPES, true)) {
            $page->where('p.object_type = :object_type', ['object_type' => (string) $query->filter('type')]);
        }

        return $page->fetch(
            "p.id, p.project_number, p.name, p.object_type, p.status, p.site_street, p.site_house_number, p.site_postal_code, p.site_city, p.updated_at,
             (SELECT COUNT(DISTINCT COALESCE(o.revision_root_id, o.id)) FROM offers o WHERE o.project_id=p.id) AS offer_count,
             (SELECT COUNT(*) FROM orders r WHERE r.project_id=p.id) AS order_count",
            'projects p',
            [
                'updated' => 'p.updated_at',
                'number' => 'p.project_number COLLATE NOCASE',
                'name' => 'p.name COLLATE NOCASE',
                'type' => "CASE p.object_type WHEN 'building' THEN 0 WHEN 'site' THEN 1 WHEN 'facility' THEN 2 WHEN 'project' THEN 3 WHEN 'other' THEN 4 END",
                'status' => "CASE p.status WHEN 'active' THEN 0 ELSE 1 END",
                'city' => "NULLIF(p.site_city, '') COLLATE NOCASE",
            ],
            'p.id',
            $query,
        );
    }

    public function setCustomerActive(string $id, bool $active, string $updatedAt): void
    {
        $this->execute('UPDATE customers SET active=:active, updated_at=:updated_at WHERE id=:id', ['active' => $active ? 1 : 0, 'updated_at' => $updatedAt, 'id' => $id]);
    }

    public function setCustomerNumber(string $id, string $number): void
    {
        $this->execute('UPDATE customers SET customer_number=:number WHERE id=:id', ['number' => $number, 'id' => $id]);
    }

    /** @return list<array<string,mixed>> */
    public function projects(): array
    {
        return $this->pdo->query("SELECT p.*,
            (SELECT COUNT(DISTINCT COALESCE(o.revision_root_id, o.id)) FROM offers o WHERE o.project_id=p.id) AS offer_count,
            (SELECT COUNT(*) FROM orders r WHERE r.project_id=p.id) AS order_count
            FROM projects p
            ORDER BY CASE p.status WHEN 'active' THEN 0 ELSE 1 END, p.updated_at DESC")->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public function project(string $id): ?array
    {
        return $this->one('SELECT p.*,
            (SELECT COUNT(DISTINCT COALESCE(o.revision_root_id, o.id)) FROM offers o WHERE o.project_id=p.id) AS offer_count,
            (SELECT COUNT(*) FROM orders r WHERE r.project_id=p.id) AS order_count
            FROM projects p WHERE p.id=:id', ['id' => $id]);
    }

    /**
     * Nachweis des Kundenbezugs vor der Umstellung auf Objekte (Migration 0055), nur lesend.
     *
     * @return array<string,mixed>|null
     */
    public function legacyCustomer(string $projectId): ?array
    {
        return $this->one('SELECT * FROM project_legacy_customers WHERE project_id=:id', ['id' => $projectId]);
    }

    /** @param array<string,mixed> $data */
    public function insertProject(array $data): void
    {
        $this->execute('INSERT INTO projects
            (id, project_number, name, object_type, description, site_street, site_house_number,
             site_postal_code, site_city, site_country, site_address, status, created_at, updated_at)
            VALUES (:id,:project_number,:name,:object_type,:description,:site_street,:site_house_number,
             :site_postal_code,:site_city,:site_country,:site_address,:status,:created_at,:updated_at)', $data);
    }

    /** @param array<string,mixed> $data */
    public function updateProject(array $data): void
    {
        $this->execute('UPDATE projects SET name=:name, object_type=:object_type, description=:description,
            site_street=:site_street, site_house_number=:site_house_number, site_postal_code=:site_postal_code,
            site_city=:site_city, site_country=:site_country, site_address=:site_address,
            status=:status, updated_at=:updated_at WHERE id=:id', $data);
    }

    public function setProjectNumber(string $id, string $number): void
    {
        $this->execute('UPDATE projects SET project_number=:number WHERE id=:id', ['number' => $number, 'id' => $id]);
    }

    public function begin(): void { $this->pdo->exec('BEGIN IMMEDIATE'); }
    public function commit(): void { $this->pdo->commit(); }
    public function rollBack(): void { if ($this->pdo->inTransaction()) $this->pdo->rollBack(); }

    /** @return array<string,mixed>|null */
    private function one(string $sql, array $parameters): ?array
    {
        $statement = $this->pdo->prepare($sql); $statement->execute($parameters); $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }
    /** @return list<array<string,mixed>> */
    private function all(string $sql, array $parameters): array
    {
        $statement = $this->pdo->prepare($sql); $statement->execute($parameters); return $statement->fetchAll();
    }
    private function execute(string $sql, array $parameters): void
    {
        $statement = $this->pdo->prepare($sql); $statement->execute($parameters);
    }
}
