<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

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

    public function __construct(private PDO $pdo)
    {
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
