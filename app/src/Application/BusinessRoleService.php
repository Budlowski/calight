<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Contact\ContactConflictException;
use App\Domain\Contact\ContactValidationException;
use App\Domain\Contact\VCardDocument;
use App\Infrastructure\Persistence\BusinessRoleRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use DateTimeImmutable;
use App\Support\Clock;
use App\Support\Uuid;

/**
 * Kunden- und Lieferantenrollen (docs/CONTACTS_CONCEPT.md, Abschnitte 4.8, 4.9, 8).
 *
 * Eine Rolle ist eine Zeile in customers bzw. suppliers mit kaufmännischen Angaben (Nummer,
 * USt-ID, kaufmännische Notiz, Bestell-Empfängerzusatz, Aktivstatus) und genau einem Kontakt.
 * Rollen-IDs bleiben das Ziel aller Geschäftsreferenzen. Kontaktdaten (Namen, Anschriften,
 * Kommunikation) schreibt ausschließlich ContactService in die vCard.
 *
 * Die bisherigen Kunden- und Lieferantenoberflächen nutzen diese Methoden über
 * CustomerProjectService bzw. MasterDataService weiter (gleiche Eingaben, gleiche Ausgaben).
 * Validierung der Eingaben bleibt dort; hier kommen bereits geprüfte Werte an. Alle Methoden
 * laufen in der Transaktion des Aufrufers.
 */
final readonly class BusinessRoleService
{
    public function __construct(
        private BusinessRoleRepository $roles,
        private ContactService $contacts,
        private BusinessPartnerInfo $partners,
        private ?NumberRangeRepository $numberRanges = null,
    ) {
    }

    /** Verdrahtung ohne DI-Framework für Dienste, die nur eine PDO-Verbindung kennen. */
    public static function forPdo(\PDO $pdo): self
    {
        return new self(
            new BusinessRoleRepository($pdo),
            new ContactService(new \App\Infrastructure\Persistence\ContactRepository($pdo), new \App\Security\ContactBookAccess($pdo)),
            new BusinessPartnerInfo($pdo),
            new NumberRangeRepository($pdo),
        );
    }

    // ---------------------------------------------------------------------
    // Rollenlebenszyklus der Kontaktverwaltung (Abschnitt 8)
    // ---------------------------------------------------------------------

    /**
     * Zustand einer Rolle für die Oberfläche: active, ended oder none. Alte Deaktivierungen
     * (active = 0 ohne Enddatum) gelten als beendet.
     *
     * @param array<string,mixed>|null $role
     */
    public static function state(?array $role): string
    {
        if ($role === null) {
            return 'none';
        }
        return (int) $role['active'] === 1 && $role['role_ended_at'] === null ? 'active' : 'ended';
    }

    /** @return array{customer:array<string,mixed>|null,supplier:array<string,mixed>|null} */
    public function rolesOf(string $contactId): array
    {
        return ['customer' => $this->roles->customerByContact($contactId), 'supplier' => $this->roles->supplierByContact($contactId)];
    }

    /**
     * „Als Kunde führen“: neue Kundenrolle mit Nummer aus dem Nummernkreis (oder geprüfter manueller
     * Nummer). Eine beendete Kundenrolle wird stattdessen reaktiviert (Nummer und ID bleiben).
     *
     * @param array{customer_number?:?string,vat_id?:string,notes?:string} $data
     */
    public function assignCustomer(string $contactId, array $data, ?string $userId): string
    {
        $contact = $this->activeContact($contactId);
        $existing = $this->roles->customerByContact($contactId);
        if ($existing !== null) {
            if (self::state($existing) === 'active') {
                throw new ContactConflictException('Der Kontakt wird bereits als Kunde geführt.');
            }
            $this->reactivateCustomer((string) $existing['id'], $userId);
            return (string) $existing['id'];
        }
        $id = Uuid::v4();
        $number = $this->number('customer', $id, $data['customer_number'] ?? null);
        $now = Clock::now();
        $this->roles->insertCustomer([
            'id' => $id, 'customer_number' => $number,
            'customer_type' => $contact['kind'] === VCardDocument::KIND_ORG ? 'company' : 'private',
            'vat_id' => trim((string) ($data['vat_id'] ?? '')), 'notes' => trim((string) ($data['notes'] ?? '')), 'active' => 1,
            'copied_from_id' => null, 'contact_id' => $contactId, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->contacts->event($contactId, 'role_assigned', ['role' => 'customer', 'role_id' => $id, 'number' => $number], $userId);
        return $id;
    }

    /**
     * „Als Lieferant führen“: neue Lieferantenrolle mit Nummer aus dem Nummernkreis (oder manueller
     * Nummer). Eine beendete Lieferantenrolle wird reaktiviert.
     *
     * @param array{supplier_number?:?string,customer_number?:string,order_recipient?:string} $data
     */
    public function assignSupplier(string $contactId, array $data, ?string $userId): string
    {
        $this->activeContact($contactId);
        $existing = $this->roles->supplierByContact($contactId);
        if ($existing !== null) {
            if (self::state($existing) === 'active') {
                throw new ContactConflictException('Der Kontakt wird bereits als Lieferant geführt.');
            }
            $this->reactivateSupplier((string) $existing['id'], $userId);
            return (string) $existing['id'];
        }
        $id = Uuid::v4();
        $number = $this->number('supplier', $id, $data['supplier_number'] ?? null);
        $now = Clock::now();
        $this->roles->insertSupplier([
            'id' => $id, 'supplier_number' => $number, 'customer_number' => trim((string) ($data['customer_number'] ?? '')),
            'order_recipient' => trim((string) ($data['order_recipient'] ?? '')), 'active' => 1, 'contact_id' => $contactId,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->contacts->event($contactId, 'role_assigned', ['role' => 'supplier', 'role_id' => $id, 'number' => $number], $userId);
        return $id;
    }

    /** Kaufmännische Angaben der Kundenrolle (Nummer bleibt nach der Vergabe unveränderlich). */
    public function updateCustomerRole(string $id, string $vatId, string $notes, ?string $userId): void
    {
        $role = $this->roles->customer($id) ?? throw new ContactConflictException('Kunde wurde nicht gefunden.');
        $now = Clock::now();
        $this->roles->updateCustomer($id, trim($vatId), trim($notes), $now);
        if ($role['customer_number'] === null) {
            $this->roles->setCustomerNumber($id, $this->number('customer', $id, null), $now);
        }
        $this->contacts->event((string) $role['contact_id'], 'role_changed', ['role' => 'customer', 'role_id' => $id], $userId);
    }

    /** Kaufmännische Angaben der Lieferantenrolle; fehlende Nummer wird einmalig vergeben. */
    public function updateSupplierRole(string $id, string $customerNumber, string $orderRecipient, ?string $userId): void
    {
        $role = $this->roles->supplier($id) ?? throw new ContactConflictException('Lieferant wurde nicht gefunden.');
        $now = Clock::now();
        $number = trim((string) ($role['supplier_number'] ?? ''));
        $this->roles->updateSupplier($id, $number === '' ? null : $number, trim($customerNumber), trim($orderRecipient), null, $now);
        if ($number === '') {
            $this->roles->setSupplierNumber($id, $this->number('supplier', $id, null), $now);
        }
        $this->contacts->event((string) $role['contact_id'], 'role_changed', ['role' => 'supplier', 'role_id' => $id], $userId);
    }

    /**
     * Lokale Zusatzangaben einer Rolle (Rechnungs-/Bestell-E-Mail, eigene Lieferantennummer beim
     * Kunden, interne Notiz zum Lieferanten). Sie bleiben ausschließlich in Calight.
     *
     * @param array<string,string> $extras
     */
    public function updateRoleExtras(string $type, string $id, array $extras, ?string $userId): void
    {
        $now = Clock::now();
        if ($type === 'customer') {
            $role = $this->roles->customer($id) ?? throw new ContactConflictException('Kunde wurde nicht gefunden.');
            $this->roles->updateCustomerExtras($id, trim($extras['invoice_email'] ?? ''), trim($extras['our_supplier_number'] ?? ''), $now);
        } else {
            $role = $this->roles->supplier($id) ?? throw new ContactConflictException('Lieferant wurde nicht gefunden.');
            $this->roles->updateSupplierExtras($id, trim($extras['order_email'] ?? ''), trim($extras['notes'] ?? ''), $now);
        }
        $this->contacts->event((string) $role['contact_id'], 'role_changed', ['role' => $type, 'role_id' => $id], $userId);
    }

    /** „Rolle beenden“: Rolle bleibt mit Nummer erhalten, Vorgänge und Dokumente bleiben unverändert. */
    public function endCustomer(string $id, ?string $userId): void
    {
        $role = $this->roles->customer($id) ?? throw new ContactConflictException('Kunde wurde nicht gefunden.');
        if ($role['role_ended_at'] !== null) {
            return;
        }
        $now = Clock::now();
        $this->roles->setState('customers', $id, false, $now, $now);
        $this->contacts->event((string) $role['contact_id'], 'role_ended', ['role' => 'customer', 'role_id' => $id], $userId);
    }

    public function endSupplier(string $id, ?string $userId): void
    {
        $role = $this->roles->supplier($id) ?? throw new ContactConflictException('Lieferant wurde nicht gefunden.');
        if ($role['role_ended_at'] !== null) {
            return;
        }
        if ($this->roles->supplierHasActiveItems($id)) {
            throw new ContactConflictException('Die Lieferantenrolle kann erst beendet werden, wenn zugeordnete aktive Stammartikel geändert oder archiviert wurden.');
        }
        $now = Clock::now();
        $this->roles->setState('suppliers', $id, false, $now, $now);
        $this->contacts->event((string) $role['contact_id'], 'role_ended', ['role' => 'supplier', 'role_id' => $id], $userId);
    }

    /** „Rolle reaktivieren“: gleiche Rollen-ID und Nummer; ein archivierter Kontakt wird reaktiviert. */
    public function reactivateCustomer(string $id, ?string $userId): void
    {
        $role = $this->roles->customer($id) ?? throw new ContactConflictException('Kunde wurde nicht gefunden.');
        if (self::state($role) === 'active') {
            return;
        }
        $this->contacts->setArchived((string) $role['contact_id'], false, $userId);
        $this->roles->setState('customers', $id, true, null, Clock::now());
        $this->contacts->event((string) $role['contact_id'], 'role_restored', ['role' => 'customer', 'role_id' => $id], $userId);
    }

    public function reactivateSupplier(string $id, ?string $userId): void
    {
        $role = $this->roles->supplier($id) ?? throw new ContactConflictException('Lieferant wurde nicht gefunden.');
        if (self::state($role) === 'active') {
            return;
        }
        $this->contacts->setArchived((string) $role['contact_id'], false, $userId);
        $this->roles->setState('suppliers', $id, true, null, Clock::now());
        $this->contacts->event((string) $role['contact_id'], 'role_restored', ['role' => 'supplier', 'role_id' => $id], $userId);
    }

    /** Beim Archivieren eines Kontakts enden seine aktiven Rollen (keine widersprüchlichen Zustände). */
    public function endRolesOf(string $contactId, ?string $userId): void
    {
        $roles = $this->rolesOf($contactId);
        if ($roles['supplier'] !== null && $roles['supplier']['role_ended_at'] === null) {
            $this->endSupplier((string) $roles['supplier']['id'], $userId);
        }
        if ($roles['customer'] !== null && $roles['customer']['role_ended_at'] === null) {
            $this->endCustomer((string) $roles['customer']['id'], $userId);
        }
    }

    /** @return array<string,mixed> */
    private function activeContact(string $contactId): array
    {
        $contact = $this->contacts->require($contactId);
        if ($contact['status'] !== 'active') {
            throw new ContactConflictException('Archivierte oder schreibgeschützte Kontakte erhalten keine neue Rolle. Bitte zuerst reaktivieren.');
        }
        return $contact;
    }

    private function number(string $range, string $roleId, ?string $manual): string
    {
        $ranges = $this->numberRanges ?? throw new \LogicException('Nummernkreise sind nicht verfügbar.');
        $manual = trim((string) $manual);
        if (mb_strlen($manual) > 100) {
            throw new ContactValidationException(['Die Nummer ist zu lang.']);
        }
        $now = new DateTimeImmutable();
        return $manual === ''
            ? $ranges->allocate($range, $range, $roleId, Uuid::v4(), $now)
            : $ranges->reserveManual($range, $range, $roleId, Uuid::v4(), $manual, $now);
    }

    /**
     * Neuer Kunde: neuer Kontakt im Standardbuch, Kundenrolle, Ansprechpartner als eigene Personen.
     *
     * @param array<string,mixed> $data geprüfte Werte (customer_type, company_name, first_name, last_name,
     *   street, house_number, postal_code, city, country, email, phone, website, vat_id, notes,
     *   customer_number, copied_from_id)
     * @param list<array<string,mixed>> $persons geprüfte Ansprechpartner
     * @param list<array<string,mixed>> $addresses geprüfte weitere Anschriften
     */
    public function createCustomer(string $id, array $data, array $persons, array $addresses, ?string $userId = null): void
    {
        $contactId = Uuid::v4();
        $bookId = $this->contacts->defaultBookId();
        $card = VCardDocument::create($contactId, $data['customer_type'] === 'company' ? VCardDocument::KIND_ORG : VCardDocument::KIND_INDIVIDUAL);
        self::applyCustomer($card, $data, $addresses);
        $this->contacts->create($contactId, $bookId, $card, $userId);
        $now = Clock::now();
        $this->roles->insertCustomer([
            'id' => $id, 'customer_number' => $data['customer_number'], 'customer_type' => $data['customer_type'],
            'vat_id' => $data['vat_id'], 'notes' => $data['notes'], 'active' => 1, 'copied_from_id' => $data['copied_from_id'] ?? null,
            'contact_id' => $contactId, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->syncContactPersons($contactId, $bookId, $persons, $userId);
    }

    /**
     * Änderung über das bisherige Kundenformular: Rollenangaben in customers, Kontaktdaten gezielt
     * in der vCard (unbekannte Eigenschaften bleiben), Ansprechpartner als Beziehungen.
     *
     * @param array<string,mixed> $data
     * @param list<array<string,mixed>> $persons
     * @param list<array<string,mixed>> $addresses
     */
    public function updateCustomer(string $id, array $data, array $persons, array $addresses, ?string $userId = null, ?int $expectedVersion = null): void
    {
        $role = $this->roles->customer($id) ?? throw new ContactConflictException('Kunde wurde nicht gefunden.');
        $contactId = (string) $role['contact_id'];
        $contact = $this->contacts->require($contactId);
        $card = VCardDocument::parse((string) $contact['vcard']);
        $card->setKind($data['customer_type'] === 'company' ? VCardDocument::KIND_ORG : VCardDocument::KIND_INDIVIDUAL);
        self::applyCustomer($card, $data, $addresses);
        $this->contacts->update($contactId, $card, $expectedVersion, $userId);
        $this->roles->updateCustomer($id, (string) $data['vat_id'], (string) $data['notes'], Clock::now());
        $this->syncContactPersons($contactId, (string) $contact['book_id'], $persons, $userId);
    }

    /**
     * Neuer Lieferant: Organisationskontakt im Standardbuch und Lieferantenrolle.
     *
     * @param array<string,mixed> $data geprüfte Werte (supplier_number, name, contact, street, house_number,
     *   postal_code, city, country, customer_number)
     */
    public function createSupplier(string $id, array $data, bool $active = true, ?string $userId = null): void
    {
        $contactId = Uuid::v4();
        $card = VCardDocument::create($contactId, VCardDocument::KIND_ORG);
        self::applySupplier($card, $data);
        $this->contacts->create($contactId, $this->contacts->defaultBookId(), $card, $userId);
        $now = Clock::now();
        $this->roles->insertSupplier([
            'id' => $id, 'supplier_number' => $data['supplier_number'], 'customer_number' => (string) $data['customer_number'],
            'order_recipient' => (string) $data['contact'], 'active' => $active ? 1 : 0, 'contact_id' => $contactId,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** @param array<string,mixed> $data */
    public function updateSupplier(string $id, array $data, ?bool $active = null, ?string $userId = null, ?int $expectedVersion = null): void
    {
        $role = $this->roles->supplier($id) ?? throw new ContactConflictException('Lieferant wurde nicht gefunden.');
        $contactId = (string) $role['contact_id'];
        $card = VCardDocument::parse((string) $this->contacts->require($contactId)['vcard']);
        self::applySupplier($card, $data);
        $this->contacts->update($contactId, $card, $expectedVersion, $userId);
        $this->roles->updateSupplier($id, $data['supplier_number'], (string) $data['customer_number'], (string) $data['contact'],
            $active === null ? null : ($active ? 1 : 0), Clock::now());
    }

    /** Stammdatenimport mit stabiler Lieferanten-ID: vorhandene Rolle ändern, sonst anlegen. */
    public function upsertSupplier(string $id, array $data, bool $active, ?string $userId = null): void
    {
        if ($this->roles->supplier($id) === null) {
            $this->createSupplier($id, $data, $active, $userId);
            return;
        }
        $this->updateSupplier($id, $data, $active, $userId);
    }

    /**
     * Kontaktdaten eines Kunden auf die vCard anwenden. Firmen sind Organisationen (FN = ORG =
     * Firmenname, optional zusätzlich N), Privatkunden Personen (N/FN, optional ORG).
     *
     * @param array<string,mixed> $data
     * @param list<array<string,mixed>> $addresses
     */
    public static function applyCustomer(VCardDocument $card, array $data, array $addresses, ?string $formattedName = null): void
    {
        $company = $data['customer_type'] === 'company';
        $type = $company ? 'work' : 'home';
        $card->setPersonName('', (string) $data['first_name'], (string) $data['last_name']);
        $card->setOrganization((string) $data['company_name']);
        $card->setFormattedName($formattedName ?? ($company ? (string) $data['company_name'] : trim($data['first_name'] . ' ' . $data['last_name'])));
        $card->setEmail((string) $data['email'], [$type]);
        $card->setPhone((string) $data['phone'], [$type, 'voice']);
        $card->setWebsite((string) $data['website']);
        $card->replaceAddresses(self::address($data), array_map(static fn (array $row): array => [
            'id' => (string) $row['id'], 'address_type' => (string) $row['address_type'], 'label' => (string) $row['label'],
        ] + self::address($row), $addresses), $type);
    }

    /** @param array<string,mixed> $data */
    public static function applySupplier(VCardDocument $card, array $data, ?string $formattedName = null): void
    {
        $card->setFormattedName($formattedName ?? (string) $data['name']);
        $card->setOrganization((string) $data['name']);
        // Lieferantenanschrift ist eine Geschäftsanschrift (TYPE=work), keine Rechnungsadresse.
        $card->replaceAddresses(self::address($data), [], 'work', '');
    }

    /**
     * Ansprechpartner des Formulars mit den aktiven Beziehungen abgleichen. Nur bereits aktive
     * Ansprechpartner dieses Bezugskontakts werden geändert (keine fremden Kontakte über IDs);
     * entfernte Ansprechpartner werden als beendete Beziehung erhalten.
     *
     * @param list<array<string,mixed>> $persons
     */
    private function syncContactPersons(string $targetContactId, string $bookId, array $persons, ?string $userId): void
    {
        $existing = [];
        foreach ($this->contacts->activeRelationsFor($targetContactId) as $relation) {
            $existing[(string) $relation['person_contact_id']] = $relation;
        }
        $submitted = array_map(static fn (array $row): string => (string) ($row['id'] ?? ''), $persons);
        foreach ($existing as $personId => $relation) {
            if (!in_array($personId, $submitted, true)) {
                $this->contacts->endRelation((string) $relation['id'], $targetContactId, $userId);
            }
        }
        foreach (array_values($persons) as $index => $row) {
            $personId = (string) ($row['id'] ?? '');
            if (isset($existing[$personId])) {
                $card = VCardDocument::parse((string) $existing[$personId]['person_vcard']);
                self::applyPerson($card, $row, false);
                $this->contacts->update($personId, $card, null, $userId);
            } else {
                $personId = Uuid::v4();
                $card = VCardDocument::create($personId, VCardDocument::KIND_INDIVIDUAL);
                self::applyPerson($card, $row, true);
                $this->contacts->create($personId, $bookId, $card, $userId);
            }
            $this->contacts->relate($personId, $targetContactId, (string) $row['function'], $index, $index === 0, $userId);
        }
    }

    /** @param array<string,mixed> $row */
    public static function applyPerson(VCardDocument $card, array $row, bool $new, ?string $formattedName = null): void
    {
        $first = (string) $row['first_name'];
        $last = (string) $row['last_name'];
        $card->setPersonName((string) $row['salutation'], $first, $last);
        $name = trim($first . ' ' . $last);
        $card->setFormattedName($formattedName ?? ($name !== '' ? $name : ((string) $row['function'] !== '' ? (string) $row['function'] : 'Ansprechpartner')));
        $card->setEmail((string) $row['email'], ['work']);
        $card->setPhone((string) $row['phone'], ['work', 'voice']);
        $card->setMobile((string) $row['mobile']);
        if ($new) {
            // Die Funktion gehört zur Beziehung; TITLE wird nur bei der Anlage vorbelegt.
            $card->setTitle((string) $row['function']);
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array{street:string,house_number:string,postal_code:string,city:string,country:string}
     */
    private static function address(array $row): array
    {
        return [
            'street' => (string) ($row['street'] ?? ''), 'house_number' => (string) ($row['house_number'] ?? ''),
            'postal_code' => (string) ($row['postal_code'] ?? ''), 'city' => (string) ($row['city'] ?? ''),
            'country' => (string) ($row['country'] ?? ''),
        ];
    }

    /** Lesender Zugriff für Dienste, die den bisherigen Zuschnitt erwarten. */
    public function partners(): BusinessPartnerInfo
    {
        return $this->partners;
    }
}
