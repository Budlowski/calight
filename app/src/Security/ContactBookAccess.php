<?php

declare(strict_types=1);

namespace App\Security;

use PDO;

/**
 * Zentrale Buchrechte der Kontaktverwaltung (docs/CONTACTS_CONCEPT.md, Abschnitt 7.2), Muster
 * OrderVisibility: Rollenrecht (contacts.read/contacts.write) und zusätzlich ein Eintrag in
 * contact_book_permissions. Administratoren haben implizit Zugriff auf alle Bücher.
 *
 * Gilt ausschließlich für die Kontaktverwaltung. Geschäftspartnerinformationen in Vorgängen
 * (Name, Nummer, Anschrift, Ansprechpartner eines Auftrags) liefert BusinessPartnerInfo ohne
 * Buchprüfung, berechtigt durch das Recht des jeweiligen Vorgangs (Abschnitt 7.3).
 */
final readonly class ContactBookAccess
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * SQL-Bedingung für alle Kontaktabfragen der Kontaktverwaltung.
     *
     * @return array{0:string,1:array<string,string>} [Bedingung, Parameter]
     */
    public static function condition(string $role, string $bookColumn = 'c.book_id'): array
    {
        if (self::isAdministrator($role)) {
            return ['1 = 1', []];
        }
        if (!RolePermissions::allows($role, 'contacts.read')) {
            return ['1 = 0', []];
        }
        return ["EXISTS (SELECT 1 FROM contact_book_permissions cba WHERE cba.book_id = {$bookColumn} AND cba.role = :contact_book_role)",
            ['contact_book_role' => $role]];
    }

    public function canRead(string $role, string $bookId): bool
    {
        if (self::isAdministrator($role)) {
            return $this->bookExists($bookId);
        }
        return RolePermissions::allows($role, 'contacts.read') && $this->access($role, $bookId) !== null;
    }

    /**
     * Schreiben verlangt das Buchrecht „write“ und ein beschreibbares Buch. CardDAV-Bücher sind
     * ohne aktives Modul carddav nie beschreibbar (Phase 4); lokale archivierte Bücher ebenfalls nicht.
     */
    public function canWrite(string $role, string $bookId): bool
    {
        $book = $this->book($bookId);
        if ($book === null || $book['kind'] !== 'local' || $book['archived_at'] !== null) {
            return false;
        }
        if (self::isAdministrator($role)) {
            return true;
        }
        return RolePermissions::allows($role, 'contacts.write') && $this->access($role, $bookId) === 'write';
    }

    private static function isAdministrator(string $role): bool
    {
        return RolePermissions::allows($role, 'contact_books.manage');
    }

    private function access(string $role, string $bookId): ?string
    {
        $statement = $this->pdo->prepare('SELECT access FROM contact_book_permissions WHERE book_id = :book AND role = :role');
        $statement->execute(['book' => $bookId, 'role' => $role]);
        $access = $statement->fetchColumn();
        return is_string($access) ? $access : null;
    }

    private function bookExists(string $bookId): bool
    {
        return $this->book($bookId) !== null;
    }

    /** @return array<string,mixed>|null */
    private function book(string $bookId): ?array
    {
        $statement = $this->pdo->prepare('SELECT kind, archived_at FROM contact_books WHERE id = :id');
        $statement->execute(['id' => $bookId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }
}
