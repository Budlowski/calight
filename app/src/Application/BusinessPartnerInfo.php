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

    /**
     * SQL-Bedingung „auswählbare Geschäftsrolle“ (wie role()['active']): Rolle aktiv und nicht beendet,
     * Kontakt nicht archiviert. Einheitlich für alle Auswahllisten und Prüfungen bei Neuanlagen.
     */
    public static function activeRole(string $roleAlias, string $contactAlias): string
    {
        return "({$roleAlias}.active = 1 AND {$roleAlias}.role_ended_at IS NULL AND {$contactAlias}.status <> 'archived')";
    }

    /** SQL-Ausdruck: Ort der Hauptanschrift (Index des Kontakts). */
    public static function city(string $alias = 'c'): string
    {
        return "(SELECT bp_city.primary_city FROM contacts bp_city WHERE bp_city.id = {$alias}.contact_id)";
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
            FROM suppliers r JOIN contacts k ON k.id = r.contact_id' . ($includeInactive ? '' : ' WHERE ' . self::activeRole('r', 'k'))
            . ' ORDER BY k.display_name COLLATE NOCASE, r.id')->fetchAll(PDO::FETCH_ASSOC);
        return array_map(self::supplierShape(...), $rows);
    }

    /**
     * Aktive Ansprechpartner eines Kunden in der bisherigen Form (Reihenfolge der Beziehung).
     * Die ID ist die Kontakt-ID der Person.
     *
     * @return list<array<string,mixed>>
     */
    public function contactPersons(string $customerId, ?int $limit = null, bool $businessOnly = false): array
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
                ...self::communication($card, $businessOnly),
                'sort_order' => (int) $row['sort_order'], 'is_primary' => (int) $row['is_primary'],
            ];
        }
        return $result;
    }

    /**
     * Telefon, Mobil und E-Mail einer Karte. Mit $businessOnly (Monteure ohne Kontaktzugriff) nur
     * geschäftliche bzw. nicht ausdrücklich private Werte, nie Fax.
     *
     * @return array{phone:string,mobile:string,email:string}
     */
    public static function communication(?VCardDocument $card, bool $businessOnly = false): array
    {
        if ($card === null) {
            return ['phone' => '', 'mobile' => '', 'email' => ''];
        }
        return $businessOnly ? $card->businessCommunication() : ['phone' => $card->phone(), 'mobile' => $card->mobile(), 'email' => $card->email()];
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
            'phone' => $card?->primaryPhone() ?? '',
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
            'phone' => $card?->primaryPhone() ?? '',
        ] + $main;
    }

    // ---------------------------------------------------------------------
    // Phase 4.3: Ansprechpartner und Anschriften für Geschäftsvorgänge
    // ---------------------------------------------------------------------

    /**
     * Rollenzeile mit Kontaktbezug (ohne vCard). Typ customer oder supplier.
     *
     * @return array{id:string,contact_id:string,number:string,name:string,active:bool,contact_status:string,city:string}|null
     */
    public function role(string $type, string $roleId): ?array
    {
        $table = $type === 'supplier' ? 'suppliers' : 'customers';
        $number = $type === 'supplier' ? 'supplier_number' : 'customer_number';
        $statement = $this->pdo->prepare("SELECT r.id, r.contact_id, COALESCE(r.{$number}, '') AS number, r.active, r.role_ended_at,
            k.display_name, k.status AS contact_status, COALESCE(k.primary_city, '') AS city
            FROM {$table} r JOIN contacts k ON k.id = r.contact_id WHERE r.id = :id");
        $statement->execute(['id' => $roleId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return ['id' => (string) $row['id'], 'contact_id' => (string) $row['contact_id'], 'number' => (string) $row['number'],
            'name' => (string) $row['display_name'], 'contact_status' => (string) $row['contact_status'], 'city' => (string) $row['city'],
            'active' => (int) $row['active'] === 1 && $row['role_ended_at'] === null && $row['contact_status'] !== 'archived'];
    }

    /**
     * Ansprechpartner eines Bezugskontakts (Beziehungen „Person ist Ansprechpartner für“).
     * Nur aktive Beziehungen zu nicht archivierten Personen; Hauptansprechpartner zuerst.
     * Kommunikationsdaten nur auf ausdrücklichen Wunsch (Auftragsansicht).
     *
     * @return list<array{id:string,name:string,function:string,primary:bool,phone?:string,mobile?:string,email?:string}>
     */
    public function persons(string $contactId, bool $withCommunication = false, bool $businessOnly = false): array
    {
        $statement = $this->pdo->prepare("SELECT p.id, p.display_name, p.vcard, rel.function, rel.is_primary
            FROM contact_relations rel JOIN contacts p ON p.id = rel.person_contact_id
            WHERE rel.target_contact_id = :id AND rel.ended_at IS NULL AND p.status <> 'archived'
            ORDER BY rel.is_primary DESC, rel.sort_order, p.sort_name COLLATE NOCASE, rel.id");
        $statement->execute(['id' => $contactId]);
        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $person = ['id' => (string) $row['id'], 'name' => (string) $row['display_name'], 'function' => (string) $row['function'],
                'primary' => (int) $row['is_primary'] === 1];
            if ($withCommunication) {
                $card = self::document((string) $row['vcard']);
                $person += self::communication($card, $businessOnly);
            }
            $result[] = $person;
        }
        return $result;
    }

    /**
     * Ein zugeordneter Ansprechpartner (auch archiviert oder mit beendeter Beziehung: bestehende
     * Vorgänge bleiben nachvollziehbar). Funktion aus der Beziehung zum Bezugskontakt, falls vorhanden.
     *
     * @return array{id:string,name:string,function:string,phone:string,mobile:string,email:string,archived:bool,related:bool}|null
     */
    public function person(string $personId, ?string $targetContactId = null, bool $businessOnly = false): ?array
    {
        $statement = $this->pdo->prepare('SELECT p.id, p.display_name, p.vcard, p.status, rel.function, rel.ended_at, rel.id AS relation_id
            FROM contacts p LEFT JOIN contact_relations rel ON rel.person_contact_id = p.id AND rel.target_contact_id = :target
            WHERE p.id = :id');
        $statement->execute(['id' => $personId, 'target' => (string) $targetContactId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $card = self::document((string) $row['vcard']);
        return ['id' => (string) $row['id'], 'name' => (string) $row['display_name'], 'function' => (string) ($row['function'] ?? ''),
            ...self::communication($card, $businessOnly),
            'archived' => $row['status'] === 'archived', 'related' => $row['relation_id'] !== null && $row['ended_at'] === null];
    }

    /** Neue Zuordnung: Person muss aktiver, nicht archivierter Ansprechpartner des Bezugskontakts sein. */
    public function isActivePerson(string $personId, string $targetContactId): bool
    {
        $statement = $this->pdo->prepare("SELECT 1 FROM contact_relations rel JOIN contacts p ON p.id = rel.person_contact_id
            WHERE rel.person_contact_id = :person AND rel.target_contact_id = :target AND rel.ended_at IS NULL AND p.status <> 'archived'");
        $statement->execute(['person' => $personId, 'target' => $targetContactId]);
        return $statement->fetchColumn() !== false;
    }

    /**
     * Anschriften eines Kontakts mit Auswahlschlüssel (inklusive Adresszusatz).
     *
     * @return list<array<string,mixed>>
     */
    public function addresses(string $contactId): array
    {
        $statement = $this->pdo->prepare('SELECT vcard FROM contacts WHERE id = :id');
        $statement->execute(['id' => $contactId]);
        $vcard = $statement->fetchColumn();
        return is_string($vcard) ? (self::document($vcard)?->addressList() ?? []) : [];
    }

    /**
     * Gewählte Anschrift: Schlüssel, sonst erste Anschrift mit bevorzugtem Adresstyp (Angebote: billing,
     * Bestellungen: work), sonst Hauptanschrift, sonst erste. Geschäftsanschriften gelten nie
     * automatisch als Rechnungsadresse. Ein nicht mehr vorhandener Schlüssel fällt auf den Vorschlag zurück.
     *
     * @param list<array<string,mixed>> $addresses
     * @param list<string> $purposes
     * @return array<string,mixed>|null
     */
    public static function chooseAddress(array $addresses, string $key, array $purposes = ['billing']): ?array
    {
        if ($key !== '') {
            foreach ($addresses as $address) {
                if ($address['key'] === $key) {
                    return $address;
                }
            }
        }
        foreach ($purposes as $purpose) {
            foreach ($addresses as $address) {
                if ($address['purpose'] === $purpose && $address['main']) {
                    return $address;
                }
            }
            foreach ($addresses as $address) {
                if ($address['purpose'] === $purpose) {
                    return $address;
                }
            }
        }
        foreach ($addresses as $address) {
            if ($address['main']) {
                return $address;
            }
        }
        return $addresses[0] ?? null;
    }

    /**
     * Rechnungsanschrift für neue Auswahlen (Phase 5.2.1, Abrechnungen und Vorschlag der zentralen
     * Kontaktauswahl). Reihenfolge: ausdrücklich gewählter Schlüssel (z. B. am Auftrag hinterlegt),
     * als Rechnungsadresse gekennzeichnete Anschrift, Geschäftsanschrift, sonstige Hauptanschrift,
     * sonstige Anschrift. Ausdrücklich als Lieferadresse gekennzeichnete Anschriften werden nie
     * automatisch gewählt: Gibt es nur solche, bleibt die Auswahl leer (Status delivery_only) und
     * die Anschrift muss bewusst übernommen werden. Bestehende Dokumente nutzen weiter chooseAddress.
     *
     * @param list<array<string,mixed>> $addresses
     * @return array{address:array<string,mixed>|null,status:string} status: selected, suggested, missing, delivery_only, none
     */
    public static function billingAddress(array $addresses, string $key = ''): array
    {
        if ($key !== '') {
            foreach ($addresses as $address) {
                if ($address['key'] === $key) {
                    return ['address' => $address, 'status' => 'selected'];
                }
            }
        }
        $candidates = array_values(array_filter($addresses, static fn (array $address): bool => $address['purpose'] !== 'delivery'));
        $ranked = [
            static fn (array $address): bool => $address['purpose'] === 'billing' && $address['main'],
            static fn (array $address): bool => $address['purpose'] === 'billing',
            static fn (array $address): bool => $address['purpose'] === 'work' && $address['main'],
            static fn (array $address): bool => $address['purpose'] === 'work',
            static fn (array $address): bool => (bool) $address['main'],
            static fn (array $address): bool => true,
        ];
        foreach ($ranked as $matches) {
            foreach ($candidates as $address) {
                if ($matches($address)) {
                    return ['address' => $address, 'status' => $key !== '' ? 'missing' : 'suggested'];
                }
            }
        }
        if ($key !== '') {
            return ['address' => null, 'status' => 'missing'];
        }
        return ['address' => null, 'status' => $addresses !== [] ? 'delivery_only' : 'none'];
    }

    /**
     * Druckzeilen einer Anschrift (Adresszusatz, Straße, Ort, Land außer Deutschland).
     *
     * @param array<string,mixed> $address
     * @return list<string>
     */
    public static function addressLines(array $address): array
    {
        $country = trim((string) ($address['country'] ?? ''));
        return array_values(array_filter([
            trim((string) ($address['extension'] ?? '')),
            trim(($address['street'] ?? '') . ' ' . ($address['house_number'] ?? '')),
            trim(($address['postal_code'] ?? '') . ' ' . ($address['city'] ?? '')),
            in_array(mb_strtolower($country), ['', 'deutschland', 'germany', 'de'], true) ? '' : $country,
        ], static fn (string $line): bool => $line !== ''));
    }

    /**
     * Prüfung einer neuen Zuordnung in einem Vorgang (Konzept 8.3). Liefert eine Fehlermeldung
     * oder null. $requireActive = false für unveränderte Bestandszuordnungen.
     */
    public function selectionError(string $type, string $roleId, ?string $personId = null, ?string $addressKey = null, bool $requireActive = true): ?string
    {
        $label = $type === 'supplier' ? 'Lieferant' : 'Kunde';
        $role = $roleId !== '' ? $this->role($type, $roleId) : null;
        if ($role === null) {
            return "{$label} wurde nicht gefunden.";
        }
        if ($requireActive && !$role['active']) {
            return "Bitte einen aktiven {$label}n auswählen (Rolle beendet oder Kontakt archiviert).";
        }
        if ($personId !== null && $personId !== '' && !$this->isActivePerson($personId, $role['contact_id'])) {
            return "Der Ansprechpartner gehört nicht (mehr) zum ausgewählten {$label}n.";
        }
        if ($addressKey !== null && $addressKey !== '' && !in_array($addressKey, array_column($this->addresses($role['contact_id']), 'key'), true)) {
            return 'Die gewählte Anschrift ist beim Kontakt nicht mehr vorhanden.';
        }
        return null;
    }

    /**
     * Eine beschädigte vCard darf einen Vorgang nie unlesbar machen: Dann bleiben nur Name und
     * Index (Anzeige aus der letzten bekannten Fassung).
     */
    public static function document(string $vcard): ?VCardDocument
    {
        try {
            return VCardDocument::parse($vcard);
        } catch (ContactValidationException) {
            return null;
        }
    }
}
