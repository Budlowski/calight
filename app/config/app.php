<?php

declare(strict_types=1);

use App\Application\Config;

return new Config(
    databasePath: getenv('APP_DATABASE_PATH') ?: '/var/www/data/database/app.sqlite',
    offersPath: getenv('APP_OFFERS_PATH') ?: '/var/www/data/offers',
    documentsPath: getenv('APP_DOCUMENTS_PATH') ?: '/var/www/data/documents',
    templatesPath: getenv('APP_TEMPLATES_PATH') ?: '/var/www/data/templates',
    sessionName: getenv('APP_SESSION_NAME') ?: 'kalkulation_session',
    secureCookies: filter_var(getenv('APP_SECURE_COOKIES') ?: '0', FILTER_VALIDATE_BOOL),
    timezone: getenv('APP_TIMEZONE') ?: 'Europe/Berlin',
    mobileHost: strtolower(trim((string) (getenv('APP_MOBILE_HOST') ?: ''))),
    // Sicherungen der Datenbereinigung; außerhalb von Dokumenten-/Angebotsverzeichnis.
    backupsPath: getenv('APP_BACKUPS_PATH') ?: '/var/www/data/backups',
    trustedProxies: array_values(array_filter(array_map('trim', explode(',', (string) (getenv('APP_TRUSTED_PROXIES') ?: ''))))),
    // Schlüssel für Zugangsdaten externer Anbindungen (CardDAV); siehe docs/carddav.md.
    secretKeyFile: trim((string) (getenv('APP_SECRET_KEY_FILE') ?: '')),
    secretKey: trim((string) (getenv('APP_SECRET_KEY') ?: '')),
    davPorts: array_values(array_filter(array_map('intval', explode(',', (string) (getenv('APP_DAV_PORTS') ?: '80,443,5232,8443'))),
        static fn (int $port): bool => $port > 0 && $port < 65536)),
    // Gesamtsicherung (backup:create): Anzahl aufzubewahrender Sicherungen; leer/0 = nie automatisch löschen.
    backupKeep: max(0, (int) (getenv('APP_BACKUP_KEEP') ?: 0)),
);
