<?php

declare(strict_types=1);

namespace App\Application;

final readonly class Config
{
    public function __construct(
        public string $databasePath,
        public string $offersPath,
        public string $documentsPath,
        public string $templatesPath,
        public string $sessionName,
        public bool $secureCookies,
        public string $timezone,
        // Optionaler eigener Hostname des mobilen Frontends (z. B. m.calight.example.de), ohne Port.
        // Leer: Das mobile Frontend ist nur unter /mobile/ auf demselben Host erreichbar.
        public string $mobileHost = '',
        // Sicherungen der Datenbereinigung (APP_BACKUPS_PATH). Leer: <Datenverzeichnis>/backups neben der Datenbank.
        public string $backupsPath = '',
        // Vertrauenswürdige Reverse Proxys (APP_TRUSTED_PROXIES, kommagetrennt: IPs oder IPv4-CIDR).
        // Nur deren X-Forwarded-For wird für die Quell-IP der Anmeldedrosselung ausgewertet.
        /** @var list<string> */
        public array $trustedProxies = [],
        // Schlüssel für Zugangsdaten externer Anbindungen (CardDAV, später CalDAV; CONTACTS_CONCEPT 15.1):
        // Datei außerhalb aller Datenverzeichnisse (APP_SECRET_KEY_FILE) oder Base64-Wert (APP_SECRET_KEY).
        // Leer: Calight läuft normal, nur externe Anbindungen sind nicht nutzbar.
        public string $secretKeyFile = '',
        public string $secretKey = '',
        // Erlaubte Zielports externer WebDAV-Anbindungen (APP_DAV_PORTS, kommagetrennt).
        /** @var list<int> */
        public array $davPorts = [80, 443, 5232, 8443],
        // Aufbewahrung der Gesamtsicherungen (APP_BACKUP_KEEP): Anzahl der neuesten vollständigen
        // Sicherungen, die nach einer erfolgreichen Sicherung erhalten bleiben. 0: nie löschen.
        public int $backupKeep = 0,
    ) {
    }
}
