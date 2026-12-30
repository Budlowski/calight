<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use PDO;

/**
 * Rollentabellen customers (Kundenrolle) und suppliers (Lieferantenrolle). Schreibt nur
 * Rollenangaben; Kontaktdaten stehen ausschließlich im verknüpften Kontakt. Die bisherigen
 * Kontaktspalten der Rollentabellen sind seit Migration 0057 eingefroren und bleiben leer bzw.
 * unverändert (nur Pflichtwert customer_type bei neuen Kunden).
 */
final readonly class BusinessRoleRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    /** @return array<string,mixed>|null */
    public function customer(string $id): ?array
    {
        return $this->one('SELECT id, customer_number, vat_id, notes, invoice_email, our_supplier_number, active, role_ended_at, copied_from_id, contact_id, created_at, updated_at
            FROM customers WHERE id = :id', ['id' => $id]);
    }

    /** @return array<string,mixed>|null */
    public function supplier(string $id): ?array
    {
        return $this->one('SELECT id, supplier_number, customer_number, order_recipient, order_email, notes, active, role_ended_at, contact_id, created_at, updated_at
            FROM suppliers WHERE id = :id', ['id' => $id]);
    }

    /** @param array<string,mixed> $row */
    public function insertCustomer(array $row): void
    {
        $this->execute('INSERT INTO customers (id, customer_number, customer_type, vat_id, notes, active, copied_from_id, contact_id, created_at, updated_at)
            VALUES (:id, :customer_number, :customer_type, :vat_id, :notes, :active, :copied_from_id, :contact_id, :created_at, :updated_at)', $row);
    }

    public function updateCustomer(string $id, string $vatId, string $notes, string $updatedAt): void
    {
        $this->execute('UPDATE customers SET vat_id = :vat_id, notes = :notes, updated_at = :updated_at WHERE id = :id',
            ['vat_id' => $vatId, 'notes' => $notes, 'updated_at' => $updatedAt, 'id' => $id]);
    }

    /** Lokale kaufmännische Zusatzangaben der Kundenrolle (Migration 0062, nie in der vCard). */
    public function updateCustomerExtras(string $id, string $invoiceEmail, string $ourSupplierNumber, string $updatedAt): void
    {
        $this->execute('UPDATE customers SET invoice_email = :invoice_email, our_supplier_number = :our_supplier_number, updated_at = :updated_at WHERE id = :id',
            ['invoice_email' => $invoiceEmail, 'our_supplier_number' => $ourSupplierNumber, 'updated_at' => $updatedAt, 'id' => $id]);
    }

    /** Lokale kaufmännische Zusatzangaben der Lieferantenrolle (Migration 0062, nie in der vCard). */
    public function updateSupplierExtras(string $id, string $orderEmail, string $notes, string $updatedAt): void
    {
        $this->execute('UPDATE suppliers SET order_email = :order_email, notes = :notes, updated_at = :updated_at WHERE id = :id',
            ['order_email' => $orderEmail, 'notes' => $notes, 'updated_at' => $updatedAt, 'id' => $id]);
    }

    /** @param array<string,mixed> $row */
    public function insertSupplier(array $row): void
    {
        // name ist eine eingefrorene NOT-NULL-Altspalte; neue Lieferanten tragen dort nichts mehr ein.
        $this->execute("INSERT INTO suppliers (id, supplier_number, name, customer_number, order_recipient, active, contact_id, created_at, updated_at)
            VALUES (:id, :supplier_number, '', :customer_number, :order_recipient, :active, :contact_id, :created_at, :updated_at)", $row);
    }

    public function updateSupplier(string $id, ?string $supplierNumber, string $customerNumber, string $orderRecipient, ?int $active, string $updatedAt): void
    {
        $this->execute('UPDATE suppliers SET supplier_number = :supplier_number, customer_number = :customer_number,
            order_recipient = :order_recipient, active = COALESCE(:active, active),
            role_ended_at = CASE WHEN CAST(COALESCE(:active, active) AS INTEGER) = 1 THEN NULL ELSE COALESCE(role_ended_at, :updated_at) END,
            updated_at = :updated_at WHERE id = :id', [
            'supplier_number' => $supplierNumber, 'customer_number' => $customerNumber, 'order_recipient' => $orderRecipient,
            'active' => $active, 'updated_at' => $updatedAt, 'id' => $id,
        ]);
    }

    /** @return array<string,mixed>|null Kundenrolle eines Kontakts (aktiv oder beendet) */
    public function customerByContact(string $contactId): ?array
    {
        return $this->one('SELECT id, customer_number, customer_type, vat_id, notes, invoice_email, our_supplier_number, active, role_ended_at, copied_from_id, contact_id, created_at, updated_at
            FROM customers WHERE contact_id = :contact', ['contact' => $contactId]);
    }

    /** @return array<string,mixed>|null Lieferantenrolle eines Kontakts (aktiv oder beendet) */
    public function supplierByContact(string $contactId): ?array
    {
        return $this->one('SELECT id, supplier_number, customer_number, order_recipient, order_email, notes, active, role_ended_at, contact_id, created_at, updated_at
            FROM suppliers WHERE contact_id = :contact', ['contact' => $contactId]);
    }

    /**
     * Rollenzustand: aktiv (active = 1, kein Enddatum) oder beendet (active = 0, Enddatum).
     * Die Tabelle ist fest vorgegeben (keine Benutzereingabe).
     */
    public function setState(string $table, string $id, bool $active, ?string $endedAt, string $updatedAt): void
    {
        if (!in_array($table, ['customers', 'suppliers'], true)) {
            throw new \InvalidArgumentException('Unbekannte Rollentabelle.');
        }
        $this->execute("UPDATE {$table} SET active = :active, role_ended_at = :ended, updated_at = :updated_at WHERE id = :id",
            ['active' => $active ? 1 : 0, 'ended' => $active ? null : $endedAt, 'updated_at' => $updatedAt, 'id' => $id]);
    }

    public function setCustomerNumber(string $id, string $number, string $updatedAt): void
    {
        $this->execute('UPDATE customers SET customer_number = :number, updated_at = :updated_at WHERE id = :id AND customer_number IS NULL',
            ['number' => $number, 'updated_at' => $updatedAt, 'id' => $id]);
    }

    public function setSupplierNumber(string $id, string $number, string $updatedAt): void
    {
        $this->execute("UPDATE suppliers SET supplier_number = :number, updated_at = :updated_at WHERE id = :id AND COALESCE(supplier_number, '') = ''",
            ['number' => $number, 'updated_at' => $updatedAt, 'id' => $id]);
    }

    /** Nummernänderung einer bestehenden Rolle (RC-008); interne ID und alle Verknüpfungen bleiben. */
    public function changeNumber(string $type, string $id, string $number, string $updatedAt): void
    {
        $sql = $type === 'customer'
            ? 'UPDATE customers SET customer_number = :number, updated_at = :updated_at WHERE id = :id'
            : 'UPDATE suppliers SET supplier_number = :number, updated_at = :updated_at WHERE id = :id';
        $this->execute($sql, ['number' => $number, 'updated_at' => $updatedAt, 'id' => $id]);
    }

    /** Aktive Stammartikel, die diesem Lieferanten zugeordnet sind (Rollenende blockiert). */
    public function supplierHasActiveItems(string $id): bool
    {
        $statement = $this->pdo->prepare('SELECT EXISTS(SELECT 1 FROM cost_items WHERE supplier_id = :id AND active = 1)');
        $statement->execute(['id' => $id]);
        return (bool) $statement->fetchColumn();
    }

    /** @return array<string,mixed>|null */
    private function one(string $sql, array $parameters): ?array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private function execute(string $sql, array $parameters): void
    {
        $this->pdo->prepare($sql)->execute($parameters);
    }
}
