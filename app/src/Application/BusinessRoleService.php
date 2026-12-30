<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Contact\ContactConflictException;
use App\Domain\Contact\ContactConfirmationException;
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
 * Schreibwege des früheren Kunden-/Lieferantenmodells gibt es nicht mehr (alte Formulare und APIs,
 * Stammdaten-Lieferanten, Lieferanten-JSON-Import, Schnellanlage in Bestellungen): Kontaktdaten ändert
 * nur die Kontaktverwaltung, Rollen nur die Methoden hier.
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
        $number = $this->number('customer', $id, $data['customer_number'] ?? null, ($data['confirm_number_reuse'] ?? false) === true);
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
        $number = $this->number('supplier', $id, $data['supplier_number'] ?? null, ($data['confirm_number_reuse'] ?? false) === true);
        $now = Clock::now();
        $this->roles->insertSupplier([
            'id' => $id, 'supplier_number' => $number, 'customer_number' => trim((string) ($data['customer_number'] ?? '')),
            'order_recipient' => trim((string) ($data['order_recipient'] ?? '')), 'active' => 1, 'contact_id' => $contactId,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->contacts->event($contactId, 'role_assigned', ['role' => 'supplier', 'role_id' => $id, 'number' => $number], $userId);
        return $id;
    }

    /**
     * Kaufmännische Angaben der Kundenrolle. Eine fehlende Nummer wird einmalig vergeben; mit $number
     * (nicht null) wird die Kundennummer geändert (RC-008, siehe changeNumber).
     */
    public function updateCustomerRole(string $id, string $vatId, string $notes, ?string $userId, ?string $number = null, bool $reuseFormerNumber = false): void
    {
        $role = $this->roles->customer($id) ?? throw new ContactConflictException('Kunde wurde nicht gefunden.');
        $now = Clock::now();
        $this->roles->updateCustomer($id, trim($vatId), trim($notes), $now);
        $this->changeNumber('customer', $role, (string) ($role['customer_number'] ?? ''), $number, $userId, $reuseFormerNumber);
        $this->contacts->event((string) $role['contact_id'], 'role_changed', ['role' => 'customer', 'role_id' => $id], $userId);
    }

    /** Kaufmännische Angaben der Lieferantenrolle; fehlende Nummer wird einmalig vergeben, $number ändert sie. */
    public function updateSupplierRole(string $id, string $customerNumber, string $orderRecipient, ?string $userId, ?string $number = null, bool $reuseFormerNumber = false): void
    {
        $role = $this->roles->supplier($id) ?? throw new ContactConflictException('Lieferant wurde nicht gefunden.');
        $now = Clock::now();
        $current = trim((string) ($role['supplier_number'] ?? ''));
        $this->roles->updateSupplier($id, $current === '' ? null : $current, trim($customerNumber), trim($orderRecipient), null, $now);
        $this->changeNumber('supplier', $role, $current, $number, $userId, $reuseFormerNumber);
        $this->contacts->event((string) $role['contact_id'], 'role_changed', ['role' => 'supplier', 'role_id' => $id], $userId);
    }

    /**
     * Nummer einer bestehenden Rolle ändern (RC-008): Calight wird neben einer Buchhaltungssoftware
     * geführt, deren Kunden- und Lieferantennummern übereinstimmen sollen. Interne ID und Verknüpfungen
     * bleiben; abgegebene Angebote, festgeschriebene Dokumente und Rechnungen behalten ihren Stand
     * (Snapshots), neue Vorgänge verwenden die neue Nummer. Aktuell vergebene Nummern bleiben eindeutig.
     * Die bisherige Nummer bleibt als frühere Vergabe reserviert; die automatische Vergabe überspringt sie.
     * Eine früher vergebene, aktuell freie Nummer (z. B. für die Übernahme aus der Buchhaltungssoftware oder
     * einen Tausch über eine freie Zwischennummer) wird nur nach ausdrücklicher Bestätigung
     * ($reuseFormer) übernommen. Die Änderung wird mit alter und neuer Nummer protokolliert, eine
     * Wiederverwendung zusätzlich mit der früheren Zuordnung. Die Nummer gelangt nie in die vCard.
     *
     * @param array<string,mixed> $role
     */
    private function changeNumber(string $type, array $role, string $current, ?string $requested, ?string $userId, bool $reuseFormer = false): void
    {
        $id = (string) $role['id'];
        $requested = $requested === null ? null : trim($requested);
        if ($requested === null || $requested === '') {
            if ($current === '') {
                $this->roles->changeNumber($type, $id, $this->number($type, $id, null), Clock::now());
            }
            return;
        }
        if ($requested === $current) {
            return;
        }
        $label = $type === 'customer' ? 'Kundennummer' : 'Lieferantennummer';
        if (mb_strlen($requested) > 100) {
            throw new ContactValidationException(["Die {$label} ist zu lang."]);
        }
        $ranges = $this->numberRanges ?? throw new \LogicException('Nummernkreise sind nicht verfügbar.');
        $state = strcasecmp($requested, $current) === 0 ? 'free' : $ranges->numberState($type, $requested, $type, $id);
        if ($state === 'current') {
            throw new ContactValidationException([self::takenMessage($label, $requested)]);
        }
        if ($state === 'former' && !$reuseFormer) {
            throw new ContactConfirmationException(self::formerMessage($label, $requested));
        }
        try {
            $replaced = $ranges->replaceWithManual($type, $type, $id, Uuid::v4(), $requested, new DateTimeImmutable(), $reuseFormer);
        } catch (\RuntimeException $exception) {
            throw new ContactValidationException([$exception->getMessage()]);
        }
        $this->roles->changeNumber($type, $id, $requested, Clock::now());
        // Ereignisart „role_changed“ (CHECK der Grundmigration) mit alter und neuer Nummer; bei einer
        // Wiederverwendung zusätzlich die frühere Zuordnung (Rollen-ID und Zeitpunkt der früheren Vergabe).
        $details = ['role' => $type, 'role_id' => $id, 'number_from' => $current === '' ? null : $current, 'number_to' => $requested];
        if ($replaced !== []) {
            $details['reused_former_number'] = array_map(static fn (array $row): array => [
                'role_id' => explode(':', $row['entity_id'], 2)[0], 'assigned_at' => $row['assigned_at']], $replaced);
        }
        $this->contacts->event((string) $role['contact_id'], 'role_changed', $details, $userId);
    }

    private static function takenMessage(string $label, string $number): string
    {
        return "Die {$label} „{$number}“ ist bereits an einen anderen Kontakt vergeben. Bitte eine andere Nummer wählen. Für einen Tausch zuerst eine freie Zwischennummer vergeben.";
    }

    private static function formerMessage(string $label, string $number): string
    {
        return "Die {$label} „{$number}“ war früher bereits vergeben und ist aktuell frei. Bei einer Wiederverwendung behalten "
            . 'bestehende Dokumente, Rechnungen und Protokolle ihre bisherige Zuordnung; Nummern in Ausdrucken oder in der '
            . 'Buchhaltungssoftware können dann zwei Kontakte bezeichnen. Nur bestätigen, wenn die Nummer bewusst übernommen werden soll.';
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

    private function number(string $range, string $roleId, ?string $manual, bool $reuseFormer = false): string
    {
        $ranges = $this->numberRanges ?? throw new \LogicException('Nummernkreise sind nicht verfügbar.');
        $manual = trim((string) $manual);
        if (mb_strlen($manual) > 100) {
            throw new ContactValidationException(['Die Nummer ist zu lang.']);
        }
        $label = $range === 'customer' ? 'Kundennummer' : 'Lieferantennummer';
        $state = $manual === '' ? 'free' : $ranges->numberState($range, $manual, $range, $roleId);
        if ($state === 'current') {
            throw new ContactValidationException([self::takenMessage($label, $manual)]);
        }
        if ($state === 'former') {
            if (!$reuseFormer) throw new ContactConfirmationException(self::formerMessage($label, $manual));
            $ranges->replaceWithManual($range, $range, $roleId, Uuid::v4(), $manual, new DateTimeImmutable(), true);
            return $manual;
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
