<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use DateTimeImmutable;
use PDO;
use RuntimeException;

final readonly class NumberRangeRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public function allocate(string $rangeCode, string $entityType, string $entityId, string $assignmentId, DateTimeImmutable $now): string
    {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $existing = $this->assignment($entityType, $entityId);
            if ($existing !== null) {
                if ($ownsTransaction) $this->pdo->commit();
                return (string) $existing['business_number'];
            }

            $range = $this->range($rangeCode);
            $next = $this->nextAvailable($range, $now);
            $this->insertAssignment($assignmentId, $range, $next['number'], $entityType, $entityId, $next['counter'], false, $now);
            $statement = $this->pdo->prepare(
                'UPDATE number_ranges SET next_counter = :next_counter, counter_period = :counter_period,
                 updated_at = :updated_at WHERE id = :id'
            );
            $statement->execute([
                'next_counter' => $next['counter'] + 1, 'counter_period' => $next['period'],
                'updated_at' => $now->format(DATE_ATOM), 'id' => $range['id'],
            ]);
            if ($ownsTransaction) $this->pdo->commit();
            return $next['number'];
        } catch (\Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function reserveManual(string $rangeCode, string $entityType, string $entityId, string $assignmentId, string $number, DateTimeImmutable $now): string
    {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $existing = $this->assignment($entityType, $entityId);
            if ($existing !== null) {
                if (strcasecmp((string) $existing['business_number'], $number) !== 0) {
                    throw new RuntimeException('Eine bereits verwendete Nummer kann nicht geändert werden.');
                }
                if ($ownsTransaction) $this->pdo->commit();
                return (string) $existing['business_number'];
            }
            $range = $this->range($rangeCode);
            if (!(bool) $range['manual_numbers_allowed']) throw new RuntimeException('Manuelle Nummern sind in diesem Nummernkreis nicht erlaubt.');
            $this->insertAssignment($assignmentId, $range, $number, $entityType, $entityId, null, true, $now);
            if ($ownsTransaction) $this->pdo->commit();
            return $number;
        } catch (\Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /**
     * Prüft, ob eine Nummer im Nummernkreis bereits vergeben oder früher vergeben war (auch an einen
     * anderen Datensatz derselben Tabelle). Die eigene aktuelle Vergabe des Datensatzes zählt nicht.
     */
    public function isTaken(string $rangeCode, string $number, string $entityType, ?string $entityId): bool
    {
        $range = $this->range($rangeCode);
        $statement = $this->pdo->prepare('SELECT EXISTS(SELECT 1 FROM assigned_numbers WHERE number_range_id = :range_id
            AND business_number = :number COLLATE NOCASE AND NOT (entity_type = :type AND entity_id = :id))');
        $statement->execute(['range_id' => $range['id'], 'number' => $number, 'type' => $entityType, 'id' => (string) $entityId]);
        if ((bool) $statement->fetchColumn()) return true;
        $source = $this->entitySource($rangeCode);
        if ($source === null) return false;
        [$table, $column] = explode(' ', $source, 2);
        $entity = $this->pdo->prepare(sprintf('SELECT EXISTS(SELECT 1 FROM %s WHERE %s = :number COLLATE NOCASE AND id <> :id)', $table, $column));
        $entity->execute(['number' => $number, 'id' => (string) $entityId]);
        return (bool) $entity->fetchColumn();
    }

    /**
     * Ändert die Nummer eines Datensatzes auf eine manuelle Nummer (RC-008, Kunden- und Lieferantennummern).
     * Die bisherige Vergabe bleibt als frühere Vergabe (entity_type „<typ>:former“) reserviert und wird nie
     * erneut vergeben; der automatische Zähler bleibt unverändert. Läuft in der Transaktion des Aufrufers.
     */
    public function replaceWithManual(string $rangeCode, string $entityType, string $entityId, string $assignmentId, string $number, DateTimeImmutable $now): void
    {
        $range = $this->range($rangeCode);
        if (!(bool) $range['manual_numbers_allowed']) throw new RuntimeException('Manuelle Nummern sind in diesem Nummernkreis nicht erlaubt.');
        $existing = $this->assignment($entityType, $entityId);
        if ($existing !== null && strcasecmp((string) $existing['business_number'], $number) === 0) {
            // Nur die Schreibweise ändert sich: dieselbe Reservierung.
            $this->pdo->prepare('UPDATE assigned_numbers SET business_number = :number WHERE id = :id')
                ->execute(['number' => $number, 'id' => $existing['id']]);
            return;
        }
        if ($existing !== null) {
            $this->pdo->prepare("UPDATE assigned_numbers SET entity_type = entity_type || ':former', entity_id = entity_id || ':' || id WHERE id = :id")
                ->execute(['id' => $existing['id']]);
        }
        $this->insertAssignment($assignmentId, $range, $number, $entityType, $entityId, null, true, $now);
    }

    /** @return array<string,mixed> */
    public function range(string $code): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM number_ranges WHERE code = :code');
        $statement->execute(['code' => $code]);
        $range = $statement->fetch();
        if (!is_array($range)) throw new RuntimeException('Nummernkreis fehlt: ' . $code);
        return $range;
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        $rows = $this->pdo->query('SELECT * FROM number_ranges ORDER BY label, code')->fetchAll();
        return is_array($rows) ? $rows : [];
    }

    /**
     * Ermittelt die tatsächlich nächste freie Nummer mit derselben Format- und Kollisionslogik
     * wie allocate(), ohne den Nummernkreis oder Reservierungen zu verändern.
     *
     * @param array<string,mixed> $range
     * @return array{number:string,counter:int,period:?string}
     */
    public function preview(array $range, DateTimeImmutable $now): array
    {
        return $this->nextAvailable($range, $now);
    }

    /** @param array{prefix:string,format:string,minimum_length:int,next_counter:int,reset_mode:string,counter_period:?string,updated_at:string} $configuration */
    public function updateConfiguration(string $id, string $expectedUpdatedAt, array $configuration): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE number_ranges SET prefix = :prefix, format = :format, minimum_length = :minimum_length,
             next_counter = :next_counter, reset_mode = :reset_mode, counter_period = :counter_period,
             updated_at = :updated_at WHERE id = :id AND updated_at = :expected_updated_at'
        );
        $statement->execute($configuration + ['id' => $id, 'expected_updated_at' => $expectedUpdatedAt]);
        return $statement->rowCount() === 1;
    }

    /** @param array<string,mixed> $range */
    private function nextAvailable(array $range, DateTimeImmutable $now): array
    {
        $period = match ($range['reset_mode']) {
            'yearly' => $now->format('Y'),
            'monthly' => $now->format('Y-m'),
            default => null,
        };
        $counter = (int) $range['next_counter'];
        if ($period !== null && $range['counter_period'] !== $period) $counter = 1;

        $entitySource = $this->entitySource((string) $range['code']);
        $entityCollision = $entitySource === null ? null : $this->entityCollisionStatement($entitySource);
        $collision = $this->pdo->prepare('SELECT EXISTS(SELECT 1 FROM assigned_numbers WHERE number_range_id = :range_id AND business_number = :number COLLATE NOCASE)');
        for ($attempt = 0; $attempt < 100000; $attempt++, $counter++) {
            $number = $this->format($range, $counter, $now);
            $collision->execute(['range_id' => $range['id'], 'number' => $number]);
            if ((bool) $collision->fetchColumn()) continue;
            if ($entityCollision !== null) {
                $entityCollision->execute(['number' => $number]);
                if ((bool) $entityCollision->fetchColumn()) continue;
            }
            return ['number' => $number, 'counter' => $counter, 'period' => $period];
        }
        throw new RuntimeException('Keine freie Nummer im Nummernkreis gefunden.');
    }

    private function entitySource(string $rangeCode): ?string
    {
        return match ($rangeCode) {
            'customer' => 'customers customer_number',
            'supplier' => 'suppliers supplier_number',
            'object' => 'objects object_number',
            'service_template' => 'service_templates article_number',
            'offer' => 'offers offer_number',
            'change_order' => 'offers offer_number',
            'order' => 'orders order_number',
            'measurement' => 'measurements measurement_number',
            'work_report' => 'work_reports report_number',
            'purchase_order' => 'purchase_orders order_number',
            // Phase 5.7.3: eigene Rechnungsnummern nie gleich einer bereits erfassten Rechnungsnummer (z. B. aus der
            // Buchhaltungssoftware im Parallelbetrieb); solche Nummern werden übersprungen.
            'invoice', 'invoice_correction' => 'billings external_number',
            default => null,
        };
    }

    /** @return array<string,mixed>|null */
    private function assignment(string $entityType, string $entityId): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM assigned_numbers WHERE entity_type = :type AND entity_id = :id');
        $statement->execute(['type' => $entityType, 'id' => $entityId]);
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    /** @param array<string,mixed> $range */
    private function format(array $range, int $counter, DateTimeImmutable $now): string
    {
        return strtr((string) $range['format'], [
            '{K}' => (string) $range['prefix'], '{JJJJ}' => $now->format('Y'), '{JJ}' => $now->format('y'),
            '{MM}' => $now->format('m'), '{NR}' => str_pad((string) $counter, (int) $range['minimum_length'], '0', STR_PAD_LEFT),
        ]);
    }

    /** @param array<string,mixed> $range */
    private function insertAssignment(string $id, array $range, string $number, string $entityType, string $entityId, ?int $counter, bool $manual, DateTimeImmutable $now): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO assigned_numbers
             (id, number_range_id, business_number, entity_type, entity_id, counter_value, assigned_manually, assigned_at)
             VALUES (:id, :range_id, :number, :entity_type, :entity_id, :counter, :manual, :assigned_at)'
        );
        $statement->execute([
            'id' => $id, 'range_id' => $range['id'], 'number' => $number, 'entity_type' => $entityType,
            'entity_id' => $entityId, 'counter' => $counter, 'manual' => $manual ? 1 : 0, 'assigned_at' => $now->format(DATE_ATOM),
        ]);
    }

    private function entityCollisionStatement(string $source): \PDOStatement
    {
        [$table, $column] = explode(' ', $source, 2);
        return $this->pdo->prepare(sprintf('SELECT EXISTS(SELECT 1 FROM %s WHERE %s = :number COLLATE NOCASE)', $table, $column));
    }
}
