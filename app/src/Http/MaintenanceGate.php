<?php

declare(strict_types=1);

namespace App\Http;

use App\Application\ContactMigrationService;
use PDO;

/**
 * Startsperre der Kontaktumstellung (docs/CONTACTS_CONCEPT.md, Abschnitt 10.3, Stufe 5).
 *
 * Solange die Umschaltung (Migration 0057) nicht erfolgt ist, beantwortet die Anwendung alle
 * Seiten und APIs – auch lesende – mit HTTP 503, damit nie Daten aus einem halb übernommenen Stand
 * angezeigt oder geschrieben werden. Konsolenbefehle (migrate, contacts:*, storage:check,
 * user:create) laufen nicht über diese Sperre und bleiben verfügbar.
 */
final class MaintenanceGate
{
    public static function response(PDO $pdo, string $path): ?Response
    {
        if (ContactMigrationService::isSwitched($pdo)) {
            return null;
        }
        $headers = ['Retry-After' => '300', 'Cache-Control' => 'no-store'];
        if (str_starts_with($path, '/api/')) {
            return Response::json(['error' => 'Calight wird aktualisiert (Kontaktmigration). Bitte später erneut versuchen.'], 503, $headers);
        }
        $body = '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Wartung – Calight</title></head><body><main><h1>Calight wird aktualisiert</h1>'
            . '<p>Die Kontaktverwaltung wird auf ein neues Datenmodell umgestellt. Bis zum Abschluss sind Seiten und Schnittstellen nicht verfügbar. '
            . 'Es gehen keine Daten verloren.</p><p>Administratoren: <code>php bin/console contacts:status</code> zeigt den Stand und die nächsten Schritte.</p>'
            . '</main></body></html>';
        return new Response($body, 503, ['Content-Type' => 'text/html; charset=utf-8'] + $headers);
    }
}
