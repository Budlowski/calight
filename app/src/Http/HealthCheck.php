<?php

declare(strict_types=1);

namespace App\Http;

use App\Application\Config;
use App\Application\StoragePaths;
use PDO;
use Throwable;

/**
 * Betriebszustand für den Docker-Healthcheck (GET /health, ohne Anmeldung und ohne Sitzung).
 *
 * Gesund ist die Installation, wenn die Datenbank lesbar ist, alle Migrationen angewendet sind und die
 * Datenverzeichnisse beschreibbar sind. Die Antwort nennt nur Prüfnamen und ok/Fehler – keine Pfade,
 * keine Versionen, keine Zugangsdaten.
 */
final class HealthCheck
{
    /** @return array<string,bool> */
    public static function checks(PDO $pdo, Config $config, string $applicationRoot): array
    {
        $checks = [];
        try {
            $checks['database'] = (int) $pdo->query('SELECT 1')->fetchColumn() === 1;
        } catch (Throwable) {
            $checks['database'] = false;
        }
        $checks['migrations'] = $checks['database'] && MaintenanceGate::ready($pdo, $applicationRoot . '/migrations');
        $storage = new StoragePaths($config, $applicationRoot);
        $writable = $storage->blockingProblems() === [];
        foreach ($storage->report() as $entry) {
            $writable = $writable && $entry['writable'];
        }
        $checks['storage'] = $writable;
        return $checks;
    }

    public static function response(PDO $pdo, Config $config, string $applicationRoot): Response
    {
        $checks = self::checks($pdo, $config, $applicationRoot);
        $healthy = !in_array(false, $checks, true);
        return Response::json(['status' => $healthy ? 'ok' : 'error', 'checks' => $checks], $healthy ? 200 : 503, ['Cache-Control' => 'no-store']);
    }
}
