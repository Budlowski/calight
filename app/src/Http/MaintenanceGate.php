<?php

declare(strict_types=1);

namespace App\Http;

use App\Infrastructure\Database\LegacyMigrations;
use App\Infrastructure\Database\Migrator;
use PDO;
use Throwable;

/**
 * Startsperre, solange die Datenbank nicht eingerichtet ist.
 *
 * Maßgeblich ist die angewendete Grundmigration 0001_initial in schema_migrations. Fehlt sie – leere
 * Datenbank oder Entwicklungsstand vor der Übernahme (db:adopt-baseline) –, beantwortet die Anwendung alle
 * Seiten und APIs mit HTTP 503, statt aus einem unvollständigen Stand zu lesen oder zu schreiben. Konsolenbefehle (migrate, storage:check, user:create) bleiben verfügbar.
 *
 * Mit Migrationsverzeichnis gilt die Sperre zusätzlich, solange Migrationsdateien noch nicht angewendet sind
 * (neues Image auf älterem Datenstand, OPS-001): Erst „php bin/console migrate“ gibt die Anwendung frei.
 */
final class MaintenanceGate
{
    public static function response(PDO $pdo, string $path, ?string $migrationDirectory = null): ?Response
    {
        if (self::ready($pdo, $migrationDirectory)) {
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

    public static function ready(PDO $pdo, ?string $migrationDirectory = null): bool
    {
        try {
            $statement = $pdo->prepare('SELECT EXISTS(SELECT 1 FROM schema_migrations WHERE version = :version)');
            $statement->execute(['version' => LegacyMigrations::BASELINE]);
            if (!(bool) $statement->fetchColumn()) {
                return false;
            }
            return $migrationDirectory === null || (new Migrator($pdo, $migrationDirectory))->pending() === [];
        } catch (Throwable) {
            return false;
        }
    }
}
