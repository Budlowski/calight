# CardDAV-Anbindung – Einrichtung und Betrieb

Stand: Phase 4.4.1 (Verbindungen, Verbindungstest, Adressbuchermittlung). Kontakte werden in dieser Ausbaustufe **noch nicht** abgeglichen, importiert oder auf dem Server verändert. Fachliche Grundlage: [CONTACTS_CONCEPT.md](CONTACTS_CONCEPT.md) (Abschnitte 6, 7.5, 15, 15.1, 23).

## Überblick

- Modul **„CardDAV-Anbindung“** unter *Einstellungen → Module*, standardmäßig **aus**, nur Administratoren schalten es.
- Ohne aktives Modul sendet Calight keine Anfrage an einen CardDAV-Server – weder aus der Oberfläche noch aus der Konsole. Gespeicherte Verbindungen bleiben erhalten; Entfernen ist jederzeit möglich.
- Verbindungen verwalten Administratoren unter *Einstellungen → Kontaktbücher → CardDAV-Verbindungen*.
- Lokale Kontakte, Kunden, Lieferanten und alle Geschäftsvorgänge sind unabhängig vom Modul, vom Schlüssel und von der Erreichbarkeit eines Servers.

## Voraussetzungen im Container

Benötigt werden die PHP-Erweiterungen `curl`, `sodium`, `dom`/`libxml`. Im offiziellen Image `php:8.4-apache` sind sie bereits enthalten; das `Dockerfile` muss **nicht** geändert werden. Prüfen:

```sh
docker exec kalkulationssoftware php -m | grep -Ei '^(curl|sodium|dom|libxml)$'
```

## Schlüssel für Zugangsdaten

Passwörter und App-Passwörter werden mit einem 256-Bit-Schlüssel verschlüsselt (`sodium_crypto_secretbox`). Der Schlüssel liegt **außerhalb** von Datenbank, Anwendungsdaten und Webverzeichnis; die Datenbank enthält nur das Chiffrat und einen Fingerabdruck.

### 1. Schlüssel auf dem OMV-Host erzeugen

Ein eigenes Verzeichnis außerhalb von `/var/www/data`-Bind-Mounts und außerhalb des Anwendungsordners, z. B. neben dem Compose-Verzeichnis:

```sh
sudo mkdir -p /srv/calight-secrets
sudo sh -c 'umask 077; openssl rand -base64 32 > /srv/calight-secrets/calight.key'
sudo chown 33:33 /srv/calight-secrets/calight.key   # 33 = www-data im Container
sudo chmod 400 /srv/calight-secrets/calight.key
```

Eine vorhandene Datei nie überschreiben. Alternativ erzeugt Calight die Datei selbst (Verzeichnis dann vorübergehend beschreibbar einbinden): `php bin/console secrets:generate-key`.

### 2. Compose-Konfiguration ergänzen

Im Dienst des Containers `kalkulationssoftware` (eigene Compose-Datei, getrennt vom Anwendungsordner):

```yaml
    environment:
      # … bestehende APP_*-Einträge bleiben unverändert …
      APP_SECRET_KEY_FILE: /run/secrets/calight/calight.key
      # optional: erlaubte Zielports externer Server (Standard 80,443,5232,8443)
      # APP_DAV_PORTS: "80,443,5232,8443"
    volumes:
      # … bestehende Bind-Mounts (app, database, documents, offers, templates, backups) bleiben …
      - /srv/calight-secrets:/run/secrets/calight:ro
```

Danach den Container mit der neuen Konfiguration neu erstellen (kein Neubau des Images nötig):

```sh
cd <Compose-Verzeichnis>
docker compose up -d
docker exec -u www-data -w /var/www/app kalkulationssoftware php bin/console secrets:status
```

Erwartet: `Schluessel: ok` und ein Fingerabdruck.

Calight verweigert eine Schlüsseldatei in einem Datenverzeichnis (`APP_DATABASE_PATH`, `APP_OFFERS_PATH`, `APP_DOCUMENTS_PATH`, `APP_TEMPLATES_PATH`, `APP_BACKUPS_PATH`) oder unter `public/`.

### 3. Sichern

- Die Schlüsseldatei **getrennt** von den Datenbanksicherungen sichern (z. B. Passwortmanager oder eigenes Sicherungsziel). Datenbanksicherungen enthalten nur Chiffrat.
- Wiederherstellung: Datenbank zurückspielen **und** dieselbe Schlüsseldatei einbinden. Der Fingerabdruck bestätigt den richtigen Schlüssel.

### Schlüssel verloren oder falsch

- Ein fehlender Schlüssel wird nie automatisch neu erzeugt. Verbindungen zeigen „Zugangsdaten neu eingeben“; alles andere arbeitet normal.
- Falscher Schlüssel (Fingerabdruck passt nicht): ursprüngliche Datei einbinden. Ist sie verloren: neuen Schlüssel erzeugen (Schritt 1), dann
  `docker exec -u www-data -w /var/www/app kalkulationssoftware php bin/console secrets:reset --confirm`
  und die Passwörter je Verbindung neu eingeben. Auf den Servern ändert sich nichts.

## Netzwerk und Sicherheit

- Nur `https`; unverschlüsseltes `http` nur für Server im lokalen Netz.
- **Lokales Netz** (RFC 1918, z. B. `192.168.x.x`, Docker-Netze `172.16–31.x.x`, IPv6-ULA) nur, wenn die Verbindung ausdrücklich mit „Server im lokalen Netz“ freigegeben ist. Die Freigabe gilt nur für den Server dieser Verbindung; Weiterleitungen auf andere Hosts werden nie verfolgt.
- Immer gesperrt: `localhost`/Loopback, Link-Local (inkl. `169.254.169.254`), Multicast und reservierte Netze.
- Calight löst den Namen selbst auf, prüft **alle** Adressen und verbindet sich fest mit der geprüften Adresse (Schutz vor DNS-Rebinding). Kein Proxy.
- Ports nur aus `APP_DAV_PORTS`. Zeitlimits (Verbindungsaufbau 8 s, Anfrage 20 s) und Größenbegrenzung der Antworten.
- TLS-Zertifikate werden geprüft. Für eine eigene CA (z. B. Radicale mit selbst ausgestelltem Zertifikat) unter *Erweiterte Einstellungen* den Pfad einer im Container eingebundenen CA-Datei angeben. Abschalten der Prüfung nur nach ausdrücklicher Bestätigung (nicht empfohlen).
- Passwörter erscheinen nie in API-Antworten, Protokollen oder Fehlermeldungen.

## Erste Verbindung mit Radicale (OMV)

1. **Erreichbarkeit klären.** Calight muss Radicale aus seinem Container erreichen:
   - über die LAN-Adresse des OMV-Hosts und den veröffentlichten Radicale-Port, z. B. `http://192.168.178.10:5232/`, oder
   - über ein gemeinsames Docker-Netz und den Containernamen, z. B. `http://radicale:5232/` (beide Container im selben Compose-Netz oder `docker network connect <netz> kalkulationssoftware`).
   Test aus dem Container: `docker exec kalkulationssoftware curl -sS -o /dev/null -w '%{http_code}\n' http://192.168.178.10:5232/` (erwartet z. B. `401` oder `200`).
2. **Modul aktivieren:** *Einstellungen → Module → CardDAV-Anbindung* einschalten.
3. **Schlüssel prüfen:** unter *Einstellungen → Kontaktbücher* erscheint kein Schlüsselhinweis (sonst Abschnitt „Schlüssel“).
4. **Verbindung hinzufügen:**
   - Bezeichnung: z. B. „Radicale Büro“
   - Serveradresse: `http://192.168.178.10:5232/` (oder direkt ein Adressbuch, z. B. `http://192.168.178.10:5232/anna/kontakte/`)
   - Benutzername und Passwort des Radicale-Kontos
   - „Server im lokalen Netz“ anhaken (Hinweis lesen)
5. **„Verbindung testen“** – Calight ermittelt Principal und Adressbücher und zeigt sie mit Rechten („Lesen und schreiben“ / „Nur lesen“). Dann speichern.
6. Optional aus der Konsole: `docker exec -u www-data -w /var/www/app kalkulationssoftware php bin/console carddav:check` (Liste) bzw. `… carddav:check <ID>`.

Typische Meldungen: „Anmeldung abgelehnt (401)“ → Benutzername/Passwort; „Der Server liegt im lokalen Netz …“ → Freigabe anhaken; „Port … ist nicht freigegeben“ → `APP_DAV_PORTS`; „Server nicht erreichbar“ → Netzwerk/Docker-Netz; „kein CardDAV-Dienst gefunden“ → Adresse des Adressbuchs direkt eintragen.

Nextcloud: Serveradresse `https://cloud.example.de/` genügt (Ermittlung über `/.well-known/carddav`); als Passwort ein App-Passwort verwenden.

## Konsolenbefehle

| Befehl | Zweck |
|---|---|
| `php bin/console secrets:generate-key [--file=<Pfad>]` | Schlüsseldatei erzeugen (überschreibt nie) |
| `php bin/console secrets:status` | Zustand und Fingerabdruck des Schlüssels |
| `php bin/console secrets:reset --confirm` | nach Schlüsselverlust gespeicherte Passwörter verwerfen |
| `php bin/console carddav:check [<ID>]` | Verbindungen auflisten bzw. prüfen (nur bei aktivem Modul, nicht pausiert) |
