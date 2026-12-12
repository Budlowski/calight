<?php

declare(strict_types=1);

namespace App\Tests;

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
     * Testobjekt und unabhängiger Testkunde. Objekte (technisch projects) gehören seit Migration 0055
     * keinem Kunden; Angebote und Aufträge tragen den Kunden selbst.
     *
     * @return array{0:string,1:string} [Objekt-ID, Kunden-ID]
     */
    protected static function objectAndCustomer(\PDO $pdo, string $objectName, string $customerName, string $siteAddress = ''): array
    {
        $now = '2026-01-01T00:00:00Z';
        $customer = \App\Support\Uuid::v4();
        $pdo->prepare("INSERT INTO customers(id,customer_type,company_name,first_name,last_name,country,created_at,updated_at)
            VALUES(:id,'company',:name,'','','Deutschland',:now,:now)")->execute(['id' => $customer, 'name' => $customerName, 'now' => $now]);
        $object = \App\Support\Uuid::v4();
        $pdo->prepare("INSERT INTO projects(id,name,site_address,status,created_at,updated_at) VALUES(:id,:name,:site,'active',:now,:now)")
            ->execute(['id' => $object, 'name' => $objectName, 'site' => $siteAddress, 'now' => $now]);
        return [$object, $customer];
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
