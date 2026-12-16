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
        return $this->one('SELECT id, customer_number, vat_id, notes, active, role_ended_at, copied_from_id, contact_id, created_at, updated_at
            FROM customers WHERE id = :id', ['id' => $id]);
    }

    /** @return array<string,mixed>|null */
    public function supplier(string $id): ?array
    {
        return $this->one('SELECT id, supplier_number, customer_number, order_recipient, active, role_ended_at, contact_id, created_at, updated_at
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
            order_recipient = :order_recipient, active = COALESCE(:active, active), updated_at = :updated_at WHERE id = :id', [
            'supplier_number' => $supplierNumber, 'customer_number' => $customerNumber, 'order_recipient' => $orderRecipient,
            'active' => $active, 'updated_at' => $updatedAt, 'id' => $id,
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

    private function execute(string $sql, array $parameters): void
    {
        $this->pdo->prepare($sql)->execute($parameters);
    }
}
