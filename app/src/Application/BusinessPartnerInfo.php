<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Contact\ContactValidationException;
use App\Domain\Contact\VCardDocument;
use PDO;

/**
 * Geschäftspartnerinformationen aus Rolle (customers/suppliers) und Kontakt
 * (docs/CONTACTS_CONCEPT.md, Abschnitte 7.3 und 10.10).
 *
 * Einzige Stelle, die Kunden- und Lieferantennamen, Anschriften und Ansprechpartner für
 * Geschäftsvorgänge, Listen und PDFs liefert – statt verstreuter Ausdrücke über die
 * eingefrorenen Altspalten. Prüft bewusst **kein** Kontaktbuchrecht: Berechtigt ist der Aufrufer
 * durch das Recht seines Vorgangs. Gibt nie die vollständige vCard heraus.
 *
 * Die Rückgabeform entspricht den bisherigen Spalten (company_name, first_name, street …), damit
 * bestehende Dienste, Oberflächen und Druckvorlagen unverändert weiterarbeiten.
 */
final readonly class BusinessPartnerInfo
{
    public function __construct(private PDO $pdo)
    {
    }

    /** SQL-Ausdruck: Anzeigename des Kunden zur Rollenzeile mit dem Alias $alias. */
    public static function customerName(string $alias = 'c'): string
    {
        return "(SELECT bp_name.display_name FROM contacts bp_name WHERE bp_name.id = {$alias}.contact_id)";
    }

    /** SQL-Ausdruck: Anzeigename des Lieferanten (Rollenzeile $alias). */
    public static function supplierName(string $alias = 's'): string
    {
        return self::customerName($alias);
    }

    /** SQL-Ausdruck: Ort der Hauptanschrift (Index des Kontakts). */
    public static function city(string $alias = 'c'): string
    {
        return "(SELECT bp_city.primary_city FROM contacts bp_city WHERE bp_city.id = {$alias}.contact_id)";
    }

    /** SQL-Ausdruck: Postleitzahl der Hauptanschrift (Index des Kontakts). */
    public static function postalCode(string $alias = 'c'): string
    {
        return "(SELECT bp_zip.primary_postal_code FROM contacts bp_zip WHERE bp_zip.id = {$alias}.contact_id)";
    }

    /** SQL-Ausdruck: Kundenart wie bisher (company/private) aus der Kontaktart. */
    public static function customerType(string $alias = 'c'): string
    {
        return "(SELECT CASE bp_kind.kind WHEN 'org' THEN 'company' ELSE 'private' END FROM contacts bp_kind WHERE bp_kind.id = {$alias}.contact_id)";
    }

    /** SQL-Ausdruck: Suchtext des Kontakts (Namen, E-Mail, Telefon, Orte). */
    public static function searchText(string $alias = 'c'): string
    {
        return "(SELECT bp_search.search_text FROM contacts bp_search WHERE bp_search.id = {$alias}.contact_id)";
    }

    /** SQL-Ausdruck: Namen der aktiven Ansprechpartner (für die Suche). */
    public static function contactPersonNames(string $alias = 'c'): string
    {
        return "(SELECT group_concat(bp_person.display_name, ' ') FROM contact_relations bp_rel
            JOIN contacts bp_person ON bp_person.id = bp_rel.person_contact_id
            WHERE bp_rel.target_contact_id = {$alias}.contact_id AND bp_rel.ended_at IS NULL)";
    }

    /** SQL-Ausdruck: Anzahl aktiver Ansprechpartner. */
    public static function contactPersonCount(string $alias = 'c'): string
    {
        return "(SELECT COUNT(*) FROM contact_relations bp_count WHERE bp_count.target_contact_id = {$alias}.contact_id AND bp_count.ended_at IS NULL)";
    }

    /**
     * Kunde in der bisherigen Form (Rolle + Kontaktdaten aus der vCard).
     *
     * @return array<string,mixed>|null
     */
    public function customer(string $customerId): ?array
    {
        $statement = $this->pdo->prepare('SELECT r.id, r.customer_number, r.vat_id, r.notes, r.active, r.role_ended_at, r.copied_from_id,
            r.created_at, r.updated_at, r.contact_id, k.kind, k.vcard, k.display_name, k.status AS contact_status, k.book_id, k.version AS contact_version
            FROM customers r JOIN contacts k ON k.id = r.contact_id WHERE r.id = :id');
        $statement->execute(['id' => $customerId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? self::customerShape($row) : null;
    }

    /**
     * Lieferant in der bisherigen Form (Rolle + Kontaktdaten aus der vCard).
     *
     * @return array<string,mixed>|null
     */
    public function supplier(string $supplierId): ?array
    {
        $statement = $this->pdo->prepare('SELECT r.id, r.supplier_number, r.customer_number, r.order_recipient, r.active, r.role_ended_at,
            r.created_at, r.updated_at, r.contact_id, k.kind, k.vcard, k.display_name, k.status AS contact_status, k.book_id, k.version AS contact_version
            FROM suppliers r JOIN contacts k ON k.id = r.contact_id WHERE r.id = :id');
        $statement->execute(['id' => $supplierId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? self::supplierShape($row) : null;
    }

    /**
     * Alle Lieferanten in der bisherigen Form, sortiert nach Name.
     *
     * @return list<array<string,mixed>>
     */
    public function suppliers(bool $includeInactive = true): array
    {
        $rows = $this->pdo->query('SELECT r.id, r.supplier_number, r.customer_number, r.order_recipient, r.active, r.role_ended_at,
            r.created_at, r.updated_at, r.contact_id, k.kind, k.vcard, k.display_name, k.status AS contact_status, k.book_id, k.version AS contact_version
            FROM suppliers r JOIN contacts k ON k.id = r.contact_id' . ($includeInactive ? '' : ' WHERE r.active = 1')
            . ' ORDER BY k.display_name COLLATE NOCASE, r.id')->fetchAll(PDO::FETCH_ASSOC);
        return array_map(self::supplierShape(...), $rows);
    }

    /**
     * Aktive Ansprechpartner eines Kunden in der bisherigen Form (Reihenfolge der Beziehung).
     * Die ID ist die Kontakt-ID der Person.
     *
     * @return list<array<string,mixed>>
     */
    public function contactPersons(string $customerId, ?int $limit = null): array
    {
        $statement = $this->pdo->prepare('SELECT p.id, p.vcard, p.display_name, rel.function, rel.sort_order, rel.is_primary, rel.id AS relation_id
            FROM customers r JOIN contact_relations rel ON rel.target_contact_id = r.contact_id AND rel.ended_at IS NULL
            JOIN contacts p ON p.id = rel.person_contact_id
            WHERE r.id = :id ORDER BY rel.sort_order, p.sort_name COLLATE NOCASE, rel.id' . ($limit !== null ? ' LIMIT ' . max(1, $limit) : ''));
        $statement->execute(['id' => $customerId]);
        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $card = self::document((string) $row['vcard']);
            [$salutation, $first, $last] = $card?->personName() ?? ['', '', ''];
            $result[] = [
                'id' => $row['id'], 'relation_id' => $row['relation_id'], 'customer_id' => $customerId,
                'salutation' => $salutation, 'first_name' => $first, 'last_name' => $last,
                'display_name' => $row['display_name'], 'function' => $row['function'],
                'email' => $card?->email() ?? '', 'phone' => $card?->phone() ?? '', 'mobile' => $card?->mobile() ?? '',
                'sort_order' => (int) $row['sort_order'], 'is_primary' => (int) $row['is_primary'],
            ];
        }
        return $result;
    }

    /**
     * Weitere Anschriften eines Kunden in der bisherigen Form.
     *
     * @return list<array<string,mixed>>
     */
    public function customerAddresses(string $customerId): array
    {
        $customer = $this->customer($customerId);
        return $customer === null ? [] : $customer['addresses'];
    }

    /**
     * @param array<string,mixed> $row Rollenzeile mit kind, vcard, display_name
     * @return array<string,mixed>
     */
    public static function customerShape(array $row): array
    {
        $card = self::document((string) $row['vcard']);
        $organization = $card?->organization() ?? '';
        [, $first, $last] = $card?->personName() ?? ['', '', ''];
        $company = $row['kind'] === VCardDocument::KIND_ORG ? ($organization !== '' ? $organization : (string) $row['display_name']) : $organization;
        $main = $card?->mainAddress() ?? ['street' => '', 'house_number' => '', 'postal_code' => '', 'city' => '', 'country' => ''];
        $addresses = [];
        foreach ($card?->additionalAddresses() ?? [] as $index => $address) {
            $addresses[] = $address + ['sort_order' => $index];
        }
        $shape = [
            'id' => $row['id'],
            'customer_number' => $row['customer_number'],
            'customer_type' => $row['kind'] === VCardDocument::KIND_ORG ? 'company' : 'private',
            'company_name' => $company,
            'first_name' => $first,
            'last_name' => $last,
            'display_name' => (string) $row['display_name'],
            'email' => $card?->email() ?? '',
            'phone' => $card?->phone() ?? '',
            'website' => $card?->website() ?? '',
            'vat_id' => (string) $row['vat_id'],
            'notes' => (string) $row['notes'],
            'active' => (int) $row['active'],
            'role_ended_at' => $row['role_ended_at'],
            'copied_from_id' => $row['copied_from_id'] ?? null,
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
            'contact_id' => $row['contact_id'],
            'contact_status' => $row['contact_status'] ?? 'active',
            'contact_version' => (int) ($row['contact_version'] ?? 1),
            'book_id' => $row['book_id'] ?? null,
            'addresses' => $addresses,
        ];
        return $shape + $main;
    }

    /**
     * @param array<string,mixed> $row Rollenzeile mit kind, vcard, display_name
     * @return array<string,mixed>
     */
    public static function supplierShape(array $row): array
    {
        $card = self::document((string) $row['vcard']);
        $main = $card?->mainAddress() ?? ['street' => '', 'house_number' => '', 'postal_code' => '', 'city' => '', 'country' => ''];
        return [
            'id' => $row['id'],
            'supplier_number' => $row['supplier_number'],
            'name' => (string) $row['display_name'],
            'contact' => (string) $row['order_recipient'],
            'order_recipient' => (string) $row['order_recipient'],
            'customer_number' => (string) $row['customer_number'],
            'active' => (int) $row['active'],
            'role_ended_at' => $row['role_ended_at'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
            'contact_id' => $row['contact_id'],
            'contact_status' => $row['contact_status'] ?? 'active',
            'contact_version' => (int) ($row['contact_version'] ?? 1),
            'book_id' => $row['book_id'] ?? null,
            'email' => $card?->email() ?? '',
            'phone' => $card?->phone() ?? '',
        ] + $main;
    }

    /**
     * Eine beschädigte vCard darf einen Vorgang nie unlesbar machen: Dann bleiben nur Name und
     * Index (Anzeige aus der letzten bekannten Fassung).
     */
    private static function document(string $vcard): ?VCardDocument
    {
        try {
            return VCardDocument::parse($vcard);
        } catch (ContactValidationException) {
            return null;
        }
    }
}
