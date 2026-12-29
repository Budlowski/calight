<?php

declare(strict_types=1);

namespace App\Http;

use PDO;
use Throwable;

/**
 * Startsperre, solange die Datenbank nicht eingerichtet ist.
 *
 * Maßgeblich ist der Vermerk der Kontaktumstellung in contact_migration_runs, den die Grundmigration
 * 0001_initial anlegt (früher Migration 0057). Fehlt er – leere oder nicht migrierte Datenbank –,
 * beantwortet die Anwendung alle Seiten und APIs mit HTTP 503, statt aus einem unvollständigen Stand zu
 * lesen oder zu schreiben. Konsolenbefehle (migrate, storage:check, user:create) bleiben verfügbar.
 */
final class MaintenanceGate
{
    public static function response(PDO $pdo, string $path): ?Response
    {
        if (self::ready($pdo)) {
            return null;
        }
        $headers = ['Retry-After' => '300', 'Cache-Control' => 'no-store'];
        if (str_starts_with($path, '/api/')) {
            return Response::json(['error' => 'Calight ist noch nicht eingerichtet oder wird aktualisiert. Bitte später erneut versuchen.'], 503, $headers);
        }
        $body = '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Wartung – Calight</title></head><body><main><h1>Calight wird aktualisiert</h1>'
            . '<p>Die Datenbank ist noch nicht eingerichtet oder wird aktualisiert. Bis zum Abschluss sind Seiten und Schnittstellen nicht verfügbar. '
            . 'Es gehen keine Daten verloren.</p><p>Administratoren: <code>php bin/console migrate</code> ausführen (siehe docs/migrations.md).</p>'
            . '</main></body></html>';
        return new Response($body, 503, ['Content-Type' => 'text/html; charset=utf-8'] + $headers);
    }

    private static function ready(PDO $pdo): bool
    {
        try {
            return (bool) $pdo->query("SELECT EXISTS(SELECT 1 FROM contact_migration_runs WHERE stage = 'switch' AND status = 'succeeded')")->fetchColumn();
        } catch (Throwable) {
            return false;
        }
    }
}
