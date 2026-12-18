<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Support\ListQuery;
use PDO;

/**
 * SQL-Zugriffe auf Kontakte, Kontaktbücher, Beziehungen und das Kontaktprotokoll.
 * Fachregeln (Schreibbarkeit, Rollen, Validierung) liegen in den Diensten.
 */
final readonly class ContactRepository
{
    private const CONTACT_COLUMNS = ['id', 'book_id', 'kind', 'vcard', 'vcard_sha256', 'vcard_version', 'uid', 'display_name', 'sort_name',
        'organization', 'search_text', 'primary_email', 'primary_phone', 'primary_postal_code', 'primary_city', 'status',
        'source_missing_since', 'version', 'created_at', 'updated_at'];

    /** Sortierfelder der Kontaktübersicht mit natürlicher Richtung. */
    public const SORTS = ['name' => 'asc', 'city' => 'asc', 'customer_number' => 'asc', 'supplier_number' => 'asc', 'updated' => 'desc'];
    /** Filter der Kontaktübersicht (role: customer|supplier|none, kind, book, status). */
    public const FILTERS = ['role', 'kind', 'book', 'status'];

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Seite der Kontaktübersicht. Lädt nie die vCard; nur Index- und Rollenspalten.
     *
     * @param array{0:string,1:array<string,string>} $bookCondition aus ContactBookAccess::condition()
     * @param string $linkedBookCondition dieselbe Bedingung für Spalte o.book_id (verknüpfte Organisation, nur lesbare Bücher)
     * @return array{items:list<array<string,mixed>>,total:int,page:int,perPage:int,pageCount:int,sort:string,dir:string}
     */
    public function page(ListQuery $query, array $bookCondition, string $linkedBookCondition = '1 = 0'): array
    {
        $from = 'contacts c JOIN contact_books b ON b.id = c.book_id
            LEFT JOIN customers cu ON cu.contact_id = c.id
            LEFT JOIN suppliers su ON su.contact_id = c.id';
        $paginator = (new Paginator($this->pdo))
            ->where($bookCondition[0], $bookCondition[1])
            ->search($query, ['c.search_text', "COALESCE(cu.customer_number, '')", "COALESCE(su.supplier_number, '')"]);
        $customerActive = 'cu.id IS NOT NULL AND cu.active = 1 AND cu.role_ended_at IS NULL';
        $supplierActive = 'su.id IS NOT NULL AND su.active = 1 AND su.role_ended_at IS NULL';
        match ($query->filter('role')) {
            'customer' => $paginator->where($customerActive),
            'supplier' => $paginator->where($supplierActive),
            'none' => $paginator->where("NOT ({$customerActive}) AND NOT ({$supplierActive})"),
            default => null,
        };
        $kind = $query->filter('kind');
        if ($kind === 'individual' || $kind === 'org') {
            $paginator->where('c.kind = :filter_kind', ['filter_kind' => $kind]);
        }
        if ($query->filter('book') !== null) {
            $paginator->where('c.book_id = :filter_book', ['filter_book' => (string) $query->filter('book')]);
        }
        match ($query->filter('status')) {
            'archived' => $paginator->where("c.status = 'archived'"),
            'all' => null,
            default => $paginator->where("c.status <> 'archived'"),
        };
        return $paginator->fetch(
            "c.id, c.kind, c.display_name, c.organization, c.primary_email, c.primary_phone, c.primary_postal_code, c.primary_city,
             c.status, c.updated_at, c.book_id, b.name AS book_name,
             EXISTS (SELECT 1 FROM contact_photos ph WHERE ph.contact_id = c.id) AS has_photo,
             (SELECT o.display_name FROM contact_relations r JOIN contacts o ON o.id = r.target_contact_id
                WHERE r.person_contact_id = c.id AND r.ended_at IS NULL AND o.kind = 'org' AND o.status <> 'archived' AND ({$linkedBookCondition})
                ORDER BY r.is_primary DESC, r.sort_order, o.sort_name LIMIT 1) AS linked_organization,
             cu.id AS customer_id, cu.customer_number, cu.active AS customer_active, cu.role_ended_at AS customer_ended_at,
             su.id AS supplier_id, su.supplier_number, su.active AS supplier_active, su.role_ended_at AS supplier_ended_at",
            $from,
            [
                'name' => 'c.sort_name COLLATE NOCASE', 'city' => "NULLIF(c.primary_city, '') COLLATE NOCASE",
                'customer_number' => 'cu.customer_number COLLATE NOCASE', 'supplier_number' => "NULLIF(su.supplier_number, '') COLLATE NOCASE",
                'updated' => 'c.updated_at',
            ],
            'c.id',
            $query,
        );
    }

    /**
     * Kurzsuche für die Verknüpfung bestehender Kontakte (nur Index, mit Buchbedingung).
     *
     * @param array{0:string,1:array<string,string>} $bookCondition
     * @return list<array<string,mixed>>
     */
    public function search(string $term, ?string $kind, array $bookCondition, int $limit = 20): array
    {
        $conditions = [$bookCondition[0], "c.status = 'active'"];
        $parameters = $bookCondition[1];
        foreach (array_slice(preg_split('/\s+/u', trim($term), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 6) as $index => $word) {
            $conditions[] = "calight_fold(c.search_text) LIKE :term_{$index} ESCAPE '\\'";
            $parameters['term_' . $index] = '%' . addcslashes(mb_strtolower($word, 'UTF-8'), '%_\\') . '%';
        }
        if ($kind !== null) {
            $conditions[] = 'c.kind = :kind';
            $parameters['kind'] = $kind;
        }
        $statement = $this->pdo->prepare('SELECT c.id, c.kind, c.display_name, c.organization, c.primary_city, c.primary_email, c.primary_phone, c.book_id
            FROM contacts c WHERE ' . implode(' AND ', array_map(static fn (string $c): string => '(' . $c . ')', $conditions)) . '
            ORDER BY c.sort_name COLLATE NOCASE, c.id LIMIT ' . max(1, min(50, $limit)));
        $statement->execute($parameters);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> Kontaktbücher mit Anzahl der Kontakte (inkl. archivierter) */
    public function books(): array
    {
        return $this->all("SELECT b.*, (SELECT COUNT(*) FROM contacts c WHERE c.book_id = b.id) AS contact_count,
            (SELECT access FROM contact_book_permissions p WHERE p.book_id = b.id AND p.role = 'office') AS office_access,
            (SELECT access FROM contact_book_permissions p WHERE p.book_id = b.id AND p.role = 'technician') AS technician_access
            FROM contact_books b ORDER BY b.archived_at IS NOT NULL, b.is_default DESC, b.name COLLATE NOCASE", []);
    }

    /** @param array<string,mixed> $row */
    public function insertBook(array $row): void
    {
        $this->execute("INSERT INTO contact_books (id, name, kind, is_default, created_at, updated_at)
            VALUES (:id, :name, 'local', 0, :created_at, :updated_at)", $row);
    }

    public function renameBook(string $id, string $name, string $updatedAt): void
    {
        $this->execute('UPDATE contact_books SET name = :name, updated_at = :updated_at WHERE id = :id', ['name' => $name, 'updated_at' => $updatedAt, 'id' => $id]);
    }

    public function setBookPermission(string $bookId, string $role, ?string $access): void
    {
        $this->execute('DELETE FROM contact_book_permissions WHERE book_id = :book AND role = :role', ['book' => $bookId, 'role' => $role]);
        if ($access !== null) {
            $this->execute('INSERT INTO contact_book_permissions (book_id, role, access) VALUES (:book, :role, :access)',
                ['book' => $bookId, 'role' => $role, 'access' => $access]);
        }
    }

    public function setDefaultBook(string $id, string $updatedAt): void
    {
        $this->execute('UPDATE contact_books SET is_default = 0, updated_at = :updated_at WHERE is_default = 1 AND id <> :id', ['id' => $id, 'updated_at' => $updatedAt]);
        $this->execute('UPDATE contact_books SET is_default = 1, updated_at = :updated_at WHERE id = :id', ['id' => $id, 'updated_at' => $updatedAt]);
    }

    public function archiveBook(string $id, string $archivedAt): void
    {
        $this->execute('UPDATE contact_books SET archived_at = :archived_at, updated_at = :archived_at WHERE id = :id AND is_default = 0',
            ['archived_at' => $archivedAt, 'id' => $id]);
    }

    public function bookContactCount(string $id): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM contacts WHERE book_id = :id');
        $statement->execute(['id' => $id]);
        return (int) $statement->fetchColumn();
    }

    public function moveContact(string $id, string $bookId, string $updatedAt): void
    {
        $this->execute('UPDATE contacts SET book_id = :book, updated_at = :updated_at, version = version + 1 WHERE id = :id',
            ['book' => $bookId, 'updated_at' => $updatedAt, 'id' => $id]);
    }

    /**
     * Alle Beziehungen eines Kontakts in beiden Richtungen (aktive und beendete).
     *
     * @return list<array<string,mixed>>
     */
    public function relationsOf(string $contactId): array
    {
        return $this->all("SELECT r.id, r.person_contact_id, r.target_contact_id, r.function, r.department, r.is_primary, r.sort_order, r.ended_at,
                CASE WHEN r.target_contact_id = :id THEN 'contact_person' ELSE 'contact_person_for' END AS direction,
                o.id AS other_id, o.kind AS other_kind, o.display_name AS other_name, o.book_id AS other_book_id, o.status AS other_status,
                o.primary_email AS other_email, o.primary_phone AS other_phone
            FROM contact_relations r
            JOIN contacts o ON o.id = CASE WHEN r.target_contact_id = :id2 THEN r.person_contact_id ELSE r.target_contact_id END
            WHERE r.target_contact_id = :id3 OR r.person_contact_id = :id4
            ORDER BY r.ended_at IS NOT NULL, direction, r.sort_order, o.sort_name COLLATE NOCASE, r.id",
            ['id' => $contactId, 'id2' => $contactId, 'id3' => $contactId, 'id4' => $contactId]);
    }

    /** @return array<string,mixed>|null */
    public function relation(string $id): ?array
    {
        return $this->one('SELECT * FROM contact_relations WHERE id = :id', ['id' => $id]);
    }

    /**
     * Verweise, die ein physisches Löschen verhindern (Rollen, Beziehungen, Dokumentverknüpfungen).
     *
     * Übernommene Kontakte (contact_migration_map) bleiben als Herkunftsnachweis erhalten.
     *
     * @return array{roles:int,relations:int,documents:int,migrated:int,processes:int,objects:int}
     */
    public function references(string $contactId): array
    {
        $statement = $this->pdo->prepare('SELECT
            (SELECT COUNT(*) FROM customers WHERE contact_id = :a) + (SELECT COUNT(*) FROM suppliers WHERE contact_id = :b) AS roles,
            (SELECT COUNT(*) FROM contact_relations WHERE person_contact_id = :c OR target_contact_id = :d) AS relations,
            (SELECT COUNT(*) FROM attachment_links WHERE target_type = \'contact\' AND target_id = :e) AS documents,
            (SELECT COUNT(*) FROM contact_migration_map WHERE contact_id = :f) AS migrated,
            (SELECT COUNT(*) FROM offers WHERE contact_person_id = :g) + (SELECT COUNT(*) FROM work_reports WHERE contact_person_id = :h)
              + (SELECT COUNT(*) FROM purchase_orders WHERE contact_person_id = :i) + (SELECT COUNT(*) FROM order_contacts WHERE contact_id = :j) AS processes,
            (SELECT COUNT(*) FROM project_contacts WHERE contact_id = :k) AS objects');
        $statement->execute(['a' => $contactId, 'b' => $contactId, 'c' => $contactId, 'd' => $contactId, 'e' => $contactId, 'f' => $contactId,
            'g' => $contactId, 'h' => $contactId, 'i' => $contactId, 'j' => $contactId, 'k' => $contactId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC) ?: [];
        return ['roles' => (int) ($row['roles'] ?? 0), 'relations' => (int) ($row['relations'] ?? 0),
            'documents' => (int) ($row['documents'] ?? 0), 'migrated' => (int) ($row['migrated'] ?? 0), 'processes' => (int) ($row['processes'] ?? 0),
            'objects' => (int) ($row['objects'] ?? 0)];
    }

    /** Physisches Löschen eines unverknüpften Kontakts samt Protokoll und Vorschaubild. */
    public function delete(string $id): void
    {
        $this->execute('DELETE FROM contact_events WHERE contact_id = :id', ['id' => $id]);
        $this->execute('DELETE FROM contact_photos WHERE contact_id = :id', ['id' => $id]);
        $this->execute('DELETE FROM contacts WHERE id = :id', ['id' => $id]);
    }

    /** @return array<string,mixed>|null */
    public function photo(string $contactId): ?array
    {
        return $this->one('SELECT * FROM contact_photos WHERE contact_id = :id', ['id' => $contactId]);
    }

    /** @param array<string,mixed> $row */
    public function savePhoto(array $row): void
    {
        $this->execute('INSERT INTO contact_photos (contact_id, source_sha256, mime_type, storage_path, created_at)
            VALUES (:contact_id, :source_sha256, \'image/jpeg\', :storage_path, :created_at)
            ON CONFLICT(contact_id) DO UPDATE SET source_sha256 = excluded.source_sha256, storage_path = excluded.storage_path,
            created_at = excluded.created_at', $row);
    }

    public function deletePhoto(string $contactId): void
    {
        $this->execute('DELETE FROM contact_photos WHERE contact_id = :id', ['id' => $contactId]);
    }

    /** @return list<array<string,mixed>> letzte Protokolleinträge eines Kontakts */
    public function events(string $contactId, int $limit = 20): array
    {
        return $this->all('SELECT e.event_type, e.details_json, e.created_at, u.display_name AS user_name FROM contact_events e
            LEFT JOIN users u ON u.id = e.user_id WHERE e.contact_id = :id ORDER BY e.created_at DESC, e.id DESC LIMIT ' . max(1, min(100, $limit)),
            ['id' => $contactId]);
    }

    /**
     * Vorgänge, in denen die Person als Ansprechpartner hinterlegt ist (Angebote, Aufträge über
     * order_contacts, Bestellungen); je höchstens 25, neueste zuerst. Nur Kopfdaten ohne Beträge.
     *
     * @return array{offers:list<array<string,mixed>>,orders:list<array<string,mixed>>,purchaseOrders:list<array<string,mixed>>}
     */
    public function personProcesses(string $contactId): array
    {
        return [
            'offers' => $this->all("SELECT o.id, o.offer_number, COALESCE(o.list_title, '') AS title, o.status, o.updated_at,
                (SELECT c.display_name FROM customers cu JOIN contacts c ON c.id = cu.contact_id WHERE cu.id = o.customer_id) AS partner_name
                FROM offers o WHERE o.contact_person_id = :id ORDER BY o.updated_at DESC, o.id LIMIT 25", ['id' => $contactId]),
            'orders' => $this->all("SELECT o.id, o.order_number, o.title, o.status, o.order_date,
                (SELECT c.display_name FROM customers cu JOIN contacts c ON c.id = cu.contact_id WHERE cu.id = o.customer_id) AS partner_name
                FROM order_contacts oc JOIN orders o ON o.id = oc.order_id WHERE oc.contact_id = :id ORDER BY o.order_date DESC, o.id LIMIT 25", ['id' => $contactId]),
            'purchaseOrders' => $this->all("SELECT p.id, p.order_number, p.title, p.status, p.order_date,
                (SELECT c.display_name FROM suppliers su JOIN contacts c ON c.id = su.contact_id WHERE su.id = p.supplier_id) AS partner_name
                FROM purchase_orders p WHERE p.contact_person_id = :id ORDER BY COALESCE(p.order_date, p.created_at) DESC, p.id LIMIT 25", ['id' => $contactId]),
        ];
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function defaultBookId(): string
    {
        $id = $this->pdo->query('SELECT id FROM contact_books WHERE is_default = 1')->fetchColumn();
        if (!is_string($id) || $id === '') {
            throw new \RuntimeException('Das lokale Standardkontaktbuch fehlt.');
        }
        return $id;
    }

    /**
     * Standardbuch für Neuanlagen in der Kontaktverwaltung: ausdrücklich gewähltes externes Buch
     * (operational_settings contacts.new_contact_book), sonst das lokale Standardbuch. Ein nicht mehr
     * vorhandenes oder entferntes Buch zählt nicht; dann gilt wieder das lokale Standardbuch.
     */
    public function newContactBookId(): string
    {
        $statement = $this->pdo->prepare("SELECT b.id FROM operational_settings s JOIN contact_books b ON b.id = s.setting_value
            WHERE s.setting_key = 'contacts.new_contact_book' AND b.archived_at IS NULL");
        $statement->execute();
        $id = $statement->fetchColumn();
        return is_string($id) && $id !== '' ? $id : $this->defaultBookId();
    }

    /** Externes Standardbuch für Neuanlagen setzen bzw. (null) aufheben. */
    public function setNewContactBook(?string $bookId, string $userId, string $now): void
    {
        if ($bookId === null) {
            $this->execute("DELETE FROM operational_settings WHERE setting_key = 'contacts.new_contact_book'", []);
            return;
        }
        $this->execute("INSERT INTO operational_settings (setting_key, setting_value, updated_by_user_id, updated_at) VALUES ('contacts.new_contact_book', :value, :user, :now)
            ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value, updated_by_user_id = excluded.updated_by_user_id, updated_at = excluded.updated_at",
            ['value' => $bookId, 'user' => $userId, 'now' => $now]);
    }

    /** @return array<string,mixed>|null */
    public function book(string $id): ?array
    {
        return $this->one('SELECT * FROM contact_books WHERE id = :id', ['id' => $id]);
    }

    /** @return array<string,mixed>|null */
    public function find(string $id): ?array
    {
        return $this->one('SELECT * FROM contacts WHERE id = :id', ['id' => $id]);
    }

    /** @param array<string,mixed> $row Spalten von contacts */
    public function insert(array $row): void
    {
        $values = array_intersect_key($row, array_flip(self::CONTACT_COLUMNS));
        $columns = array_keys($values);
        $this->execute(
            'INSERT INTO contacts (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')',
            $values,
        );
    }

    /**
     * Schreibt vCard und Index mit Versionsprüfung (optimistische Sperre).
     *
     * @param array<string,mixed> $row Spalten von contacts ohne id/version/created_at
     */
    public function update(string $id, int $expectedVersion, array $row): bool
    {
        $values = array_intersect_key($row, array_flip(self::CONTACT_COLUMNS));
        unset($values['id'], $values['version'], $values['created_at'], $values['book_id']);
        $assignments = array_map(static fn (string $column): string => $column . ' = :' . $column, array_keys($values));
        $statement = $this->pdo->prepare('UPDATE contacts SET ' . implode(', ', $assignments) . ', version = version + 1
            WHERE id = :contact_id AND version = :expected_version');
        $statement->execute($values + ['contact_id' => $id, 'expected_version' => $expectedVersion]);
        return $statement->rowCount() === 1;
    }

    public function setStatus(string $id, string $status, string $updatedAt): void
    {
        $this->execute('UPDATE contacts SET status = :status, source_missing_since = NULL, updated_at = :updated_at, version = version + 1
            WHERE id = :id', ['status' => $status, 'updated_at' => $updatedAt, 'id' => $id]);
    }

    /** @return list<array<string,mixed>> aktive Beziehungen „Ansprechpartner für“ einen Bezugskontakt */
    public function activeRelationsFor(string $targetContactId): array
    {
        return $this->all('SELECT r.*, p.vcard AS person_vcard, p.version AS person_version, p.book_id AS person_book_id
            FROM contact_relations r JOIN contacts p ON p.id = r.person_contact_id
            WHERE r.target_contact_id = :target AND r.ended_at IS NULL
            ORDER BY r.sort_order, p.sort_name COLLATE NOCASE, r.id', ['target' => $targetContactId]);
    }

    /** @return array<string,mixed>|null */
    public function relationBetween(string $personContactId, string $targetContactId): ?array
    {
        return $this->one('SELECT * FROM contact_relations WHERE person_contact_id = :person AND target_contact_id = :target',
            ['person' => $personContactId, 'target' => $targetContactId]);
    }

    /** @param array<string,mixed> $row */
    public function insertRelation(array $row): void
    {
        $this->execute('INSERT INTO contact_relations (id, person_contact_id, target_contact_id, function, department, is_primary, sort_order,
            ended_at, created_by_user_id, created_at, updated_at)
            VALUES (:id, :person_contact_id, :target_contact_id, :function, :department, :is_primary, :sort_order, NULL,
            :created_by_user_id, :created_at, :updated_at)', $row);
    }

    /** Hebt die Hauptansprechpartner-Kennzeichnung auf (vor einer Neuordnung, wegen des eindeutigen Index). */
    public function clearPrimary(string $targetContactId, string $updatedAt): void
    {
        $this->execute('UPDATE contact_relations SET is_primary = 0, updated_at = :updated_at
            WHERE target_contact_id = :target AND is_primary = 1', ['target' => $targetContactId, 'updated_at' => $updatedAt]);
    }

    public function updateRelation(string $id, string $function, int $sortOrder, bool $primary, string $updatedAt): void
    {
        $this->execute('UPDATE contact_relations SET function = :function, sort_order = :sort_order, is_primary = :is_primary,
            ended_at = NULL, updated_at = :updated_at WHERE id = :id',
            ['function' => $function, 'sort_order' => $sortOrder, 'is_primary' => $primary ? 1 : 0, 'updated_at' => $updatedAt, 'id' => $id]);
    }

    public function endRelation(string $id, string $endedAt): void
    {
        $this->execute('UPDATE contact_relations SET ended_at = :ended_at, is_primary = 0, updated_at = :ended_at WHERE id = :id AND ended_at IS NULL',
            ['ended_at' => $endedAt, 'id' => $id]);
    }

    /** @param array<string,mixed> $details knappe Angaben ohne vollständige vCard */
    public function insertEvent(string $id, ?string $contactId, ?string $bookId, string $type, array $details, ?string $userId, string $createdAt): void
    {
        $this->execute('INSERT INTO contact_events (id, contact_id, book_id, event_type, details_json, user_id, created_at)
            VALUES (:id, :contact_id, :book_id, :event_type, :details_json, :user_id, :created_at)', [
            'id' => $id, 'contact_id' => $contactId, 'book_id' => $bookId, 'event_type' => $type,
            'details_json' => json_encode($details === [] ? new \stdClass() : $details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'user_id' => $userId, 'created_at' => $createdAt,
        ]);
    }

    /** @return array<string,mixed>|null */
    private function one(string $sql, array $parameters): ?array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return list<array<string,mixed>> */
    private function all(string $sql, array $parameters): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function execute(string $sql, array $parameters): void
    {
        $this->pdo->prepare($sql)->execute($parameters);
    }
}
