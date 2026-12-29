<?php

declare(strict_types=1);

namespace App\Tests;

require_once __DIR__ . '/Support/ContactFixtureMapping.php';

use RuntimeException;
use Throwable;

abstract class TestCase
{
    protected function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException($message ?: sprintf(
                'Erwartet %s, erhalten %s.',
                var_export($expected, true),
                var_export($actual, true),
            ));
        }
    }

    protected function assertTrue(bool $condition, string $message = 'Bedingung ist nicht erfuellt.'): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    /**
     * Bisherige Auftragssichtbarkeit für Monteure (alle freigegebenen Aufträge) – für Tests, die die
     * Freigaberegel ohne Mitarbeiterzuordnung prüfen. Die Standardregel „nur zugewiesene Aufträge“
     * prüft OrderVisibilityTest.
     */
    protected static function useReleasedOrderVisibility(\PDO $pdo): void
    {
        $pdo->exec("INSERT OR REPLACE INTO operational_settings (setting_key, setting_value, updated_by_user_id, updated_at)
            VALUES ('orders.technician_visibility', 'released', NULL, '2026-01-01T00:00:00Z')");
    }

    /**
     * Testobjekt und unabhängiger Testkunde. Objekte gehören seit Migration 0055
     * keinem Kunden; Angebote und Aufträge tragen den Kunden selbst.
     *
     * @return array{0:string,1:string} [Objekt-ID, Kunden-ID]
     */
    protected static function objectAndCustomer(\PDO $pdo, string $objectName, string $customerName, string $siteAddress = ''): array
    {
        $now = '2026-01-01T00:00:00Z';
        $customer = self::insertCustomer($pdo, ['company_name' => $customerName]);
        $object = \App\Support\Uuid::v4();
        $pdo->prepare("INSERT INTO objects(id,name,site_address,status,created_at,updated_at) VALUES(:id,:name,:site,'active',:now,:now)")
            ->execute(['id' => $object, 'name' => $objectName, 'site' => $siteAddress, 'now' => $now]);
        return [$object, $customer];
    }

    /**
     * Testkunde über das Kontaktmodell (Kontakt im lokalen Standardbuch + Kundenrolle), der einzige
     * zulässige Weg. Nicht angegebene Felder sind leer; ohne customer_type Firmenkunde.
     *
     * @param array<string,mixed> $row Spalten der früheren customers-Tabelle (id, customer_number,
     *   customer_type, company_name, first_name, last_name, street, house_number, postal_code, city,
     *   country, email, phone, website, vat_id, notes, active) sowie optional addresses (weitere Anschriften:
     *   address_type invoice|site|other, label, street, house_number, postal_code, city, country)
     * @param list<array<string,mixed>> $persons Ansprechpartner (first_name, last_name, function, email, phone, mobile, salutation)
     */
    protected static function insertCustomer(\PDO $pdo, array $row, array $persons = []): string
    {
        $id = (string) ($row['id'] ?? \App\Support\Uuid::v4());
        $data = $row + [
            'customer_type' => 'company', 'company_name' => '', 'first_name' => '', 'last_name' => '', 'street' => '',
            'house_number' => '', 'postal_code' => '', 'city' => '', 'country' => 'Deutschland', 'email' => '', 'phone' => '',
            'website' => '', 'vat_id' => '', 'notes' => '', 'customer_number' => null,
        ];
        $persons = array_map(static fn (array $person): array => $person + [
            'salutation' => '', 'first_name' => '', 'last_name' => '', 'function' => '', 'email' => '', 'phone' => '', 'mobile' => '',
        ], $persons);
        [$contacts, $roles] = self::contactServices($pdo);
        $contactId = \App\Support\Uuid::v4();
        $bookId = $contacts->defaultBookId();
        $card = \App\Domain\Contact\VCardDocument::create($contactId, $data['customer_type'] === 'company' ? \App\Domain\Contact\VCardDocument::KIND_ORG : \App\Domain\Contact\VCardDocument::KIND_INDIVIDUAL);
        $addresses = array_map(static fn (array $address): array => $address + ['id' => \App\Support\Uuid::v4(), 'address_type' => 'other', 'label' => '',
            'street' => '', 'house_number' => '', 'postal_code' => '', 'city' => '', 'country' => ''], $row['addresses'] ?? []);
        \App\Tests\Support\ContactFixtureMapping::applyCustomer($card, $data, $addresses);
        $contacts->create($contactId, $bookId, $card, null);
        $now = \App\Support\Clock::now();
        $roles->insertCustomer([
            'id' => $id, 'customer_number' => $data['customer_number'], 'customer_type' => $data['customer_type'],
            'vat_id' => $data['vat_id'], 'notes' => $data['notes'], 'active' => 1, 'copied_from_id' => $data['copied_from_id'] ?? null,
            'contact_id' => $contactId, 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach (array_values($persons) as $index => $person) {
            $personId = \App\Support\Uuid::v4();
            $personCard = \App\Domain\Contact\VCardDocument::create($personId, \App\Domain\Contact\VCardDocument::KIND_INDIVIDUAL);
            \App\Tests\Support\ContactFixtureMapping::applyPerson($personCard, $person, true);
            $contacts->create($personId, $bookId, $personCard, null);
            $contacts->relate($personId, $contactId, (string) $person['function'], $index, $index === 0, null);
        }
        if (array_key_exists('active', $row) && !(bool) $row['active']) {
            $pdo->prepare('UPDATE customers SET active = 0 WHERE id = :id')->execute(['id' => $id]);
        }
        return $id;
    }

    /**
     * Testlieferant über das Kontaktmodell (Organisationskontakt + Lieferantenrolle).
     *
     * @param array<string,mixed> $row id, supplier_number, name, contact (Bestell-Empfängerzusatz), Anschrift, customer_number, active
     */
    protected static function insertSupplier(\PDO $pdo, array $row): string
    {
        $id = (string) ($row['id'] ?? \App\Support\Uuid::v4());
        $data = $row + [
            'supplier_number' => null, 'name' => '', 'contact' => '', 'street' => '', 'house_number' => '', 'postal_code' => '',
            'city' => '', 'country' => '', 'customer_number' => '',
        ];
        [$contacts, $roles] = self::contactServices($pdo);
        $contactId = \App\Support\Uuid::v4();
        $card = \App\Domain\Contact\VCardDocument::create($contactId, \App\Domain\Contact\VCardDocument::KIND_ORG);
        \App\Tests\Support\ContactFixtureMapping::applySupplier($card, $data);
        $contacts->create($contactId, $contacts->defaultBookId(), $card, null);
        $now = \App\Support\Clock::now();
        $roles->insertSupplier([
            'id' => $id, 'supplier_number' => $data['supplier_number'], 'customer_number' => (string) $data['customer_number'],
            'order_recipient' => (string) $data['contact'], 'active' => !array_key_exists('active', $row) || (bool) $row['active'] ? 1 : 0,
            'contact_id' => $contactId, 'created_at' => $now, 'updated_at' => $now,
        ]);
        return $id;
    }

    /**
     * Testdaten: Kontakt- und Rollenablage ohne die (seit Phase 4.5 entfernten) Schreibwege des
     * früheren Kunden-/Lieferantenmodells.
     *
     * @return array{0:\App\Application\ContactService,1:\App\Infrastructure\Persistence\BusinessRoleRepository}
     */
    private static function contactServices(\PDO $pdo): array
    {
        return [
            new \App\Application\ContactService(new \App\Infrastructure\Persistence\ContactRepository($pdo), new \App\Security\ContactBookAccess($pdo)),
            new \App\Infrastructure\Persistence\BusinessRoleRepository($pdo),
        ];
    }

    /**
     * Verzeichnis nur mit der Grundmigration 0001_initial: Datenbankstand vor 0002_cleanup (Entwicklungsdatenbanken
     * nach der Übernahme, ältere Sicherungen). Einmal je Testlauf angelegt und am Ende entfernt.
     */
    protected static function baselineOnlyMigrations(): string
    {
        static $directory = null;
        if ($directory === null) {
            $directory = sys_get_temp_dir() . '/calight-baseline-only-' . bin2hex(random_bytes(6));
            mkdir($directory, 0700);
            copy(dirname(__DIR__) . '/migrations/' . \App\Infrastructure\Database\LegacyMigrations::BASELINE . '.sql', $directory . '/' . \App\Infrastructure\Database\LegacyMigrations::BASELINE . '.sql');
            $cleanup = $directory;
            register_shutdown_function(static function () use ($cleanup): void {
                foreach (glob($cleanup . '/*') ?: [] as $file) {
                    unlink($file);
                }
                rmdir($cleanup);
            });
        }
        return $directory;
    }

    /**
     * Zeilen aller Tabellen außer schema_migrations (für Vorher-Nachher-Vergleiche über Migrationen).
     *
     * @return array<string,list<array<string,mixed>>>
     */
    protected static function tableRows(\PDO $pdo): array
    {
        $rows = [];
        foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' AND name <> 'schema_migrations' ORDER BY name")->fetchAll(\PDO::FETCH_COLUMN) as $table) {
            $rows[(string) $table] = $pdo->query('SELECT * FROM "' . $table . '"')->fetchAll(\PDO::FETCH_ASSOC);
        }
        return $rows;
    }

    /**
     * Inhalt eingeschränkt auf die Tabellen und Spalten des Zielstands, je Tabelle sortiert.
     *
     * @param array<string,list<array<string,mixed>>> $rows
     * @param array<string,list<array<string,mixed>>> $target Zeilen des Zielstands (bestimmt Tabellen und Spalten)
     * @return array<string,list<string>>
     */
    protected static function projectedRows(array $rows, array $target, \PDO $targetPdo): array
    {
        $result = [];
        foreach (array_keys($target) as $table) {
            $columns = array_column($targetPdo->query('PRAGMA table_info("' . $table . '")')->fetchAll(\PDO::FETCH_ASSOC), 'name');
            $lines = array_map(static fn (array $row): string => json_encode(array_map(static fn (string $column): mixed => array_key_exists($column, $row) ? $row[$column] : '<<Spalte fehlt>>', $columns),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $rows[$table] ?? []);
            sort($lines);
            $result[$table] = $lines;
        }
        return $result;
    }

    /** Datenbank auf den aktuellen Migrationsstand bringen. */
    protected static function migrateAll(\PDO $pdo): void
    {
        (new \App\Infrastructure\Database\Migrator($pdo, dirname(__DIR__) . '/migrations'))->migrate();
    }

    /** ID des ersten aktiven Ansprechpartners (Personenkontakt) eines Kunden. */
    protected static function firstContactPerson(\PDO $pdo, string $customerId): string
    {
        return (string) ((new \App\Application\BusinessPartnerInfo($pdo))->contactPersons($customerId)[0]['id'] ?? '');
    }

    /** @param class-string<Throwable> $class */
    protected function assertThrows(string $class, callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $exception) {
            if ($exception instanceof $class) {
                return;
            }
            throw new RuntimeException('Falsche Exception: ' . $exception::class, 0, $exception);
        }
        throw new RuntimeException('Erwartete Exception wurde nicht ausgeloest: ' . $class);
    }
}
