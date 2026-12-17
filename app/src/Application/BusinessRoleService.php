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
 * Seit Phase 4.5 gibt es keine Schreibwege des früheren Kunden-/Lieferantenmodells mehr (alte
 * Formulare, /api/customers…, Stammdaten-Lieferanten, Lieferanten-JSON-Import, Schnellanlage in
 * Bestellungen): Kontaktdaten ändert nur die Kontaktverwaltung, Rollen nur die Methoden hier.
 * Die Abbildung des Altformats auf vCards für die Datenübernahme liegt in LegacyContactMapping.
 * Alle Methoden laufen in der Transaktion des Aufrufers.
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

    /** Lesender Zugriff für Dienste, die den bisherigen Zuschnitt erwarten. */
    public function partners(): BusinessPartnerInfo
    {
        return $this->partners;
    }
}
