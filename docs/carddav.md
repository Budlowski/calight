# CardDAV-Anbindung – Einrichtung und Betrieb

Stand: 1.0.0-rc.2 (Verbindungen, Adressbuchermittlung, Einbinden ganzer Adressbücher, lesender Abgleich, **schreibender Zugriff** auf ausdrücklich freigegebene Bücher seit Phase 4.4.3, Standardbuch für neue Kontakte seit Phase 4.5, eigene Zertifizierungsstelle und lageabhängige Hinweise seit rc.2). Fachliche Grundlage: [CONTACTS_CONCEPT.md](CONTACTS_CONCEPT.md) (Abschnitte 6, 7.5, 11.1, 15, 15.1, 23, 24, 26).

## Überblick

- Modul **„CardDAV-Anbindung“** unter *Einstellungen → Module*, standardmäßig **aus**, nur Administratoren schalten es.
- Ohne aktives Modul sendet Calight keine Anfrage an einen CardDAV-Server – weder aus der Oberfläche noch aus der Konsole. Gespeicherte Verbindungen bleiben erhalten; Entfernen ist jederzeit möglich.
- Verbindungen verwalten Administratoren unter *Einstellungen → Kontakte → CardDAV-Verbindungen*; eingebundene Adressbücher erscheinen zusammen mit den lokalen unter *Einstellungen → Kontakte → Kontaktbücher*.
- Der Server ist führend; Calight hält einen Cache. Externe Kontakte werden erst geschrieben, wenn ein Administrator das Buch ausdrücklich zum Schreiben freigibt (siehe [Schreibender Zugriff](#schreibender-zugriff-phase-443)). Kunden- und Lieferantenrollen, Ansprechpartner und Dokumentverknüpfungen bleiben immer in Calight und gelangen nie in eine vCard.
- Lokale Kontakte, Kunden, Lieferanten und alle Geschäftsvorgänge sind unabhängig vom Modul, vom Schlüssel und von der Erreichbarkeit eines Servers.

## Voraussetzungen im Container

Benötigt werden die PHP-Erweiterungen `curl`, `sodium`, `dom`/`libxml`. Im offiziellen Image `php:8.4-apache` sind sie bereits enthalten; das `Dockerfile` muss **nicht** geändert werden. Prüfen:

```sh
docker exec calight-dev php -m | grep -Ei '^(curl|sodium|dom|libxml)$'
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

Die Vorlagen unter `deploy/` enthalten diese Einträge bereits (`calight-dev`: `CALIGHT_DEV_SECRETS`, `calight`: `APPDATA/calight/secrets`). Für eine eigene Compose-Datei im Dienst ergänzen:

```yaml
    environment:
      # … bestehende APP_*-Einträge bleiben unverändert …
      APP_SECRET_KEY_FILE: /run/secrets/calight/calight.key
      # optional: erlaubte Zielports externer Server (Standard 80,443,5232,8443)
      # APP_DAV_PORTS: "80,443,5232,8443"
    volumes:
      # … bestehende Bind-Mounts (app, database, documents, offers, backups) bleiben …
      - /srv/calight-secrets:/run/secrets/calight:ro
```

Danach den Container mit der neuen Konfiguration neu erstellen (kein Neubau des Images nötig):

Danach das Compose-Projekt in der OMV-Compose-Oberfläche neu starten (**Up**), dann prüfen:

```sh
docker exec -u www-data -w /var/www/app calight-dev php bin/console secrets:status
```

Erwartet: `Schluessel: ok` und ein Fingerabdruck.

Calight verweigert eine Schlüsseldatei in einem Datenverzeichnis (`APP_DATABASE_PATH`, `APP_OFFERS_PATH`, `APP_DOCUMENTS_PATH`, `APP_BACKUPS_PATH`) oder unter `public/`.

### 3. Sichern

- Die Schlüsseldatei **getrennt** von den Datenbanksicherungen sichern (z. B. Passwortmanager oder eigenes Sicherungsziel). Datenbanksicherungen enthalten nur Chiffrat.
- Wiederherstellung: Datenbank zurückspielen **und** dieselbe Schlüsseldatei einbinden. Der Fingerabdruck bestätigt den richtigen Schlüssel.

### Schlüssel verloren oder falsch

- Ein fehlender Schlüssel wird nie automatisch neu erzeugt. Verbindungen zeigen „Zugangsdaten neu eingeben“; alles andere arbeitet normal.
- Falscher Schlüssel (Fingerabdruck passt nicht): ursprüngliche Datei einbinden. Ist sie verloren: neuen Schlüssel erzeugen (Schritt 1), dann
  `docker exec -u www-data -w /var/www/app calight-dev php bin/console secrets:reset --confirm`
  und die Passwörter je Verbindung neu eingeben. Auf den Servern ändert sich nichts.

## Netzwerk und Sicherheit

- Nur `https`; unverschlüsseltes `http` nur für Server im lokalen Netz.
- **Lokales Netz** (RFC 1918, z. B. `192.168.x.x`, Docker-Netze `172.16–31.x.x`, IPv6-ULA) nur, wenn die Verbindung ausdrücklich mit „Server im lokalen Netz“ freigegeben ist. Die Freigabe gilt nur für den Server dieser Verbindung; Weiterleitungen auf andere Hosts werden nie verfolgt.
- Immer gesperrt: `localhost`/Loopback, Link-Local (inkl. `169.254.169.254`), Multicast und reservierte Netze.
- Calight löst den Namen selbst auf, prüft **alle** Adressen und verbindet sich fest mit der geprüften Adresse (Schutz vor DNS-Rebinding). Kein Proxy.
- Ports nur aus `APP_DAV_PORTS`. Zeitlimits (Verbindungsaufbau 8 s, Anfrage 20 s) und Größenbegrenzung der Antworten.
- TLS-Zertifikate werden geprüft. Für eine eigene CA (z. B. Radicale mit selbst ausgestelltem Zertifikat) unter *Erweiterte Einstellungen* den Pfad einer im Container eingebundenen CA-Datei angeben. Abschalten der Prüfung nur nach ausdrücklicher Bestätigung (nicht empfohlen).
- Passwörter erscheinen nie in API-Antworten, Protokollen oder Fehlermeldungen.

## Eigene Zertifizierungsstelle (z. B. Radicale hinter Caddy mit interner CA)

In der RC1-Praxisabnahme erprobt: Radicale im lokalen Netz hinter Caddy, dessen interne Zertifizierungsstelle (`tls internal`) das Serverzertifikat ausstellt. Calight prüft das Zertifikat gegen diese CA; die Zertifikatsprüfung bleibt eingeschaltet.

1. **Öffentliches Root-CA-Zertifikat aus Caddy übernehmen.** Caddy legt es unter seinem Datenverzeichnis ab, z. B. `…/caddy/pki/authorities/local/root.crt` (im Caddy-Container `/data/caddy/pki/authorities/local/root.crt`). Nur `root.crt` kopieren – **niemals** `root.key` oder `intermediate.key`: private Schlüssel der CA gehören ausschließlich zu Caddy.
2. **Für den Container lesbar und schreibgeschützt bereitstellen.** Am einfachsten im ohnehin nur lesend eingebundenen Schlüsselverzeichnis (keine zusätzliche Einbindung, die Produktions-Compose behält ihre drei Einbindungen):
   ```sh
   sudo cp /pfad/zu/caddy/pki/authorities/local/root.crt "$CALIGHT_APPDATA/secrets/caddy-root.crt"   # Entwicklung: $CALIGHT_DEV_SECRETS
   sudo chown 33:33 "$CALIGHT_APPDATA/secrets/caddy-root.crt" && sudo chmod 444 "$CALIGHT_APPDATA/secrets/caddy-root.crt"
   docker exec -u www-data calight test -r /run/secrets/calight/caddy-root.crt && echo lesbar
   ```
   Das Zertifikat ist öffentlich und kein Geheimnis; es liegt dort nur, weil das Verzeichnis bereits schreibgeschützt eingebunden ist.
3. **Pfad hinterlegen:** *Einstellungen → Kontakte → CardDAV-Verbindungen → Bearbeiten → Erweiterte Einstellungen → Eigenes CA-Zertifikat*: `/run/secrets/calight/caddy-root.crt`. Danach „Verbindung testen“.
4. **Zertifikatsprüfung aktiviert lassen.** „Zertifikatsprüfung abschalten“ ist mit eigener CA nicht nötig; die Oberfläche warnt, solange sie abgeschaltet ist.
5. **Wiederherstellung und Serverwechsel:** Das CA-Zertifikat ist – wie die Schlüsseldatei – **nicht** Teil der Calight-Gesamtsicherung (`backup:create` sichert Datenbank, Dokumente und Angebote). Es mit dem Schlüsselverzeichnis getrennt sichern und bei einer Wiederherstellung oder auf einem neuen Server unter demselben Pfad bereitstellen; der Pfad steht in der Verbindung (Datenbank) und wird mit ihr wiederhergestellt. Erneuert Caddy seine Root-CA (z. B. nach Löschen des Caddy-Datenverzeichnisses), die neue `root.crt` erneut übernehmen; bis dahin meldet der Verbindungstest einen Zertifikatsfehler, gespeicherte Kontakte bleiben lesbar.

**Hinweise im Verbindungsdialog (RC-006):** Für „Server im lokalen Netz“ mit `https` erscheint nur der Hinweis zur Freigabe des lokalen Netzes und zum CA-Zertifikat, keine Klartextwarnung. Bei `http` warnt Calight zusätzlich, dass Passwort und Kontaktdaten im Klartext übertragen werden; bei abgeschalteter Zertifikatsprüfung, dass die Identität des Servers nicht geprüft wird. Die Sicherheitsprüfungen selbst (Freigabe lokaler Netze, gesperrte Adressbereiche, Ports, Zertifikatsprüfung) sind unverändert.

## Erste Verbindung mit Radicale (OMV)

1. **Erreichbarkeit klären.** Calight muss Radicale aus seinem Container erreichen:
   - über die LAN-Adresse des OMV-Hosts und den veröffentlichten Radicale-Port, z. B. `http://192.168.178.10:5232/`, oder
   - über ein gemeinsames Docker-Netz und den Containernamen, z. B. `http://radicale:5232/` (beide Container im selben Compose-Netz oder `docker network connect <netz> calight-dev`).
   Test aus dem Container: `docker exec calight-dev curl -sS -o /dev/null -w '%{http_code}\n' http://192.168.178.10:5232/` (erwartet z. B. `401` oder `200`).
2. **Modul aktivieren:** *Einstellungen → Module → CardDAV-Anbindung* einschalten.
3. **Schlüssel prüfen:** unter *Einstellungen → Kontakte → CardDAV-Verbindungen* erscheint kein Schlüsselhinweis (sonst Abschnitt „Schlüssel“).
4. **Verbindung hinzufügen:**
   - Bezeichnung: z. B. „Radicale Büro“
   - Serveradresse: `http://192.168.178.10:5232/` (oder direkt ein Adressbuch, z. B. `http://192.168.178.10:5232/anna/kontakte/`)
   - Benutzername und Passwort des Radicale-Kontos
   - „Server im lokalen Netz“ anhaken (Hinweis lesen)
5. **„Verbindung testen“** – Calight ermittelt Principal und Adressbücher und zeigt sie mit Rechten („Lesen und schreiben“ / „Nur lesen“). Dann speichern: Ein erfolgreicher Test mit unveränderten Angaben wird übernommen (Status „Verbunden“, Adressbücher sichtbar), ein erneuter Test ist nicht nötig.
6. Optional aus der Konsole: `docker exec -u www-data -w /var/www/app calight-dev php bin/console carddav:check` (Liste) bzw. `… carddav:check <ID>`.

Typische Meldungen: „Anmeldung abgelehnt (401)“ → Benutzername/Passwort; „Der Server liegt im lokalen Netz …“ → Freigabe anhaken; „Port … ist nicht freigegeben“ → `APP_DAV_PORTS`; „Server nicht erreichbar“ → Netzwerk/Docker-Netz; „kein CardDAV-Dienst gefunden“ → Adresse des Adressbuchs direkt eintragen.

Nextcloud: Serveradresse `https://cloud.example.de/` genügt (Ermittlung über `/.well-known/carddav`); als Passwort ein App-Passwort verwenden.

## Erster Abgleich (Adressbuch einbinden)

1. In der Verbindungskarte zeigt die Tabelle alle ermittelten Adressbücher mit Server-Recht und Status „Nicht eingebunden“. Fehlt ein Adressbuch, „Verbindung testen“ wählen.
2. **„Einbinden“** beim gewünschten Adressbuch (z. B. „Geschäftlich Kontakte“):
   - *Name in Calight* ist mit dem Servernamen vorbelegt und kann später unabhängig geändert werden,
   - *Bürozugriff*: „Lesen“ oder „Kein Zugriff“. Ein neu eingebundenes Buch ist zunächst nur lesbar; „Lesen und schreiben“ und die Schreibfreigabe auf dem Server werden danach bewusst unter *Kontaktbücher → Bearbeiten* gesetzt (siehe [Schreibender Zugriff](#schreibender-zugriff-phase-443)),
   - das Server-Recht wird angezeigt; Einbinden und Abgleich senden ausschließlich lesende Anfragen.
3. **„Einbinden und abgleichen“** – das Buch wird angelegt und sofort vollständig geladen. Die Meldung fasst zusammen: neu, aktualisiert, entfernt, „Quelle fehlt“, fehlerhaft.
4. Unter *Einstellungen → Kontakte → Kontaktbücher* stehen Quelle, Kontaktzahl, Büro-Recht, Abgleichstatus, letzter erfolgreicher Abgleich und Aktionen (*Jetzt aktualisieren*, *Bearbeiten*, *Pausieren/Fortsetzen*, *In lokales Buch umwandeln*, *Entfernen*).
5. In *Kontakte* erscheinen die externen Kontakte mit gemeinsamer Suche; bei mehreren lesbaren Büchern stehen Buchfilter und Buchname zur Verfügung. Die Detailansicht zeigt Herkunft, letzten Abgleich und ggf. Prüfhinweise.

Ein Adressbuch kann je Verbindung nur einmal eingebunden werden. Danach gleicht Calight inkrementell ab (`sync-collection` mit Token; ohne Unterstützung ctag bzw. PROPFIND mit ETag-Vergleich) und lädt nur neue oder geänderte vCards.

## Laufender Abgleich

- **Bei Bedarf:** Öffnen der Kontaktliste oder einer Kunden-/Lieferantenauswahl stößt im Hintergrund einen Abgleich der lesbaren Bücher an, deren letzter Versuch länger als 15 Minuten zurückliegt (Zeitbudget ca. 10 Sekunden; die Seite wartet nicht darauf). Das Intervall ist über die Einstellung `carddav.sync_interval_minutes` in `operational_settings` änderbar (1–1440).
- **Manuell:** *Jetzt aktualisieren* je Buch (Administratoren).
- **Zeitplan (optional):** `contacts:sync` per Systemd-Timer oder Cron auf dem OMV-Host (siehe unten). Es läuft kein Dauerdienst.
- Je Buch läuft höchstens ein Abgleich gleichzeitig; ein langsamer oder nicht erreichbarer Server blockiert die übrige Arbeit nicht.
- **Pausen:** Modul aus, Verbindung pausiert oder Buch pausiert bedeuten jeweils: keine Serveranfrage, lokale Daten bleiben lesbar und Kunden/Lieferanten nutzbar. Nach dem Fortsetzen oder einer Modulaktivierung startet der Abgleich erst wieder nach einem manuellen *Jetzt aktualisieren* („Abgleich ausstehend“). Bewusste Pausen bleiben über eine Modulaktivierung hinweg bestehen.
- **Löschungen auf dem Server:** Kontakte mit Rollen, Beziehungen, Dokumenten oder Vorgängen bleiben mit letztem Stand als „Quelle fehlt“ erhalten; unverknüpfte werden aus dem Cache entfernt. Taucht ein Kontakt (gleiche UID) wieder auf, wird er derselben Calight-Identität zugeordnet. Unvollständige Antworten, Abbrüche oder Rechtefehler führen nie zu Löschungen.
- **Konflikte:** ungültige vCards, doppelte UIDs und ein Wechsel Person ↔ Organisation bei bestehenden Rollen/Beziehungen werden nicht übernommen, gezählt und am Kontakt als Prüfhinweis angezeigt. Es wird nie automatisch zusammengeführt.
- **Anschriften:** Ändert sich eine in einem Angebot gewählte Anschrift extern, zeigt der Angebotskopf einen Hinweis; ausgegebene Dokumente bleiben unverändert.

## Umwandeln und Entfernen

- **In lokales Buch umwandeln** (Administratoren, in jedem Modulzustand, ohne Serverzugriff): Vorschau, Bestätigung durch Eingabe des Buchnamens. IDs, vCards, Rollen, Beziehungen, Dokumente und Rechte bleiben; „Quelle fehlt“ wird wieder aktiv; die Serverzuordnung entfällt. Nicht umkehrbar.
- **Entfernen** eines externen Buchs ist nur möglich, wenn kein Kontakt verwendet wird; der Cache wird gelöscht, das Buch archiviert. Eine Verbindung lässt sich erst entfernen, wenn keine eingebundenen Bücher mehr daran hängen.

## Regelmäßiger Abgleich auf dem OMV-Host (optional)

Systemd-Timer (empfohlen), als root auf dem OMV-Host:

```bash
cat > /etc/systemd/system/calight-contacts-sync.service <<'UNIT'
[Unit]
Description=Calight: externe Kontaktbücher abgleichen
[Service]
Type=oneshot
ExecStart=/usr/bin/docker exec -u www-data -w /var/www/app calight-dev php bin/console contacts:sync
UNIT
cat > /etc/systemd/system/calight-contacts-sync.timer <<'UNIT'
[Unit]
Description=Calight: Kontaktabgleich alle 15 Minuten
[Timer]
OnCalendar=*:0/15
RandomizedDelaySec=60
Persistent=true
[Install]
WantedBy=timers.target
UNIT
systemctl daemon-reload && systemctl enable --now calight-contacts-sync.timer
systemctl list-timers calight-contacts-sync.timer
```

Alternativ in OMV unter *System → Geplante Aufgaben* (Benutzer root, alle 15 Minuten) den Befehl `docker exec -u www-data -w /var/www/app calight-dev php bin/console contacts:sync` eintragen. Ohne Optionen gleicht der Befehl nur fällige, aktive Bücher ab; pausierte Bücher und „Abgleich ausstehend“ werden übersprungen.

## Konsolenbefehle

| Befehl | Zweck |
|---|---|
| `php bin/console secrets:generate-key [--file=<Pfad>]` | Schlüsseldatei erzeugen (überschreibt nie) |
| `php bin/console secrets:status` | Zustand und Fingerabdruck des Schlüssels |
| `php bin/console secrets:reset --confirm` | nach Schlüsselverlust gespeicherte Passwörter verwerfen |
| `php bin/console carddav:check [<ID>]` | Verbindungen auflisten bzw. prüfen (nur bei aktivem Modul, nicht pausiert) |
| `php bin/console contacts:sync` | fällige externe Kontaktbücher lesend abgleichen (Zeitplan) |
| `php bin/console contacts:sync --force` | alle aktiven externen Bücher sofort abgleichen |
| `php bin/console contacts:sync --book=<ID> [--force]` | ein Buch abgleichen; mit `--force` auch im Zustand „Abgleich ausstehend“ |

## Schreibender Zugriff (Phase 4.4.3)

Calight schreibt **direkt** auf den Server; der lokale Stand folgt erst nach bestätigtem Erfolg. Es gibt keine Offline-Bearbeitung, keine Warteschlange und keine automatischen Wiederholungen.

**Schreibfreigabe und Bürozugriff (Migration `0062`).** Unter *Einstellungen → Kontakte → Kontaktbücher → Bearbeiten* hat ein externes Buch zwei getrennte Einstellungen: „Schreiben auf dem Server freigeben“ (`contact_books.write_enabled`) und den Bürozugriff („Kein Zugriff“, „Lesen“, „Lesen und schreiben“). Die Schreibfreigabe ist nur möglich, wenn der Server das Schreiben nicht ausdrücklich verweigert (`remote_access` `write` oder `unknown`). Administratoren schreiben, sobald die Freigabe gesetzt ist; das Büro braucht zusätzlich „Lesen und schreiben“, das ohne Freigabe nicht wählbar ist. Die Migration setzt die Freigabe nur für Bücher, die bereits ein Schreibrecht hatten – Rechte werden nie automatisch erweitert. Ein freigegebenes Buch kann als Standardbuch für neue Kontakte gewählt werden (Einstellung `contacts.new_contact_book`); ist es später nicht beschreibbar, wird nicht stillschweigend lokal gespeichert, sondern eine Meldung angezeigt.

**Verschieben, Kopieren, Übernahme.** „Verschieben“ eines externen Kontakts in ein lokales Buch löscht ihn auf dem Server (Bestätigung nennt die Wirkung). „Kopieren“ legt eine unabhängige Kopie mit neuer UID an und verändert das Original nicht. Bleibt das DELETE einer Übernahme unklar, prüft Calight lesend, ob die Karte noch existiert; wenn ja oder unbekannt, wird ein Grabstein (`carddav_tombstones`) gesetzt, damit der nächste Abgleich keinen Doppelgänger importiert, und der Fall als „Prüfung nötig“ markiert. Kein blindes Wiederholen.

Geschrieben wird nur, wenn **alles** zutrifft (serverseitig geprüft): Modul aktiv, Verbindung und Buch nicht pausiert, Zugangsdaten lesbar, Buch mindestens einmal vollständig abgeglichen und nicht „Abgleich ausstehend“, Server erlaubt das Schreiben, Rolle mit `contacts.write`, Schreibfreigabe des Buchs und – für Nicht-Administratoren – Bürozugriff „Lesen und schreiben“. Andernfalls zeigt die Detailansicht „CardDAV · schreibgeschützt“ mit dem Grund.

**Ablauf je Aktion**

| Aktion | Anfrage | Hinweise |
|---|---|---|
| Anlegen | `PUT <buch>/<kontakt-id>.vcf` mit `If-None-Match: *` | Die Kontakt-ID erzeugt der Editor; erneutes Senden (Doppelklick, Verbindungsabbruch) legt nichts doppelt an. Bei 412 übernimmt Calight die vorhandene Ressource nur bei gleicher UID. vCard-Version nach Buch (3.0 oder 4.0). |
| Bearbeiten, Foto | `PUT` mit `If-Match: <ETag>` | Basis ist immer die Original-vCard; unbekannte Eigenschaften, Gruppen (`item1.TEL`/`X-ABLabel`), Fotos, UID und Herstellererweiterungen bleiben erhalten. Unveränderte Fassungen werden nicht gesendet. |
| Auf dem Server löschen | `DELETE` mit `If-Match` | Nur ohne Geschäftsrollen, Beziehungen, Dokumente und Vorgangsbezüge. |
| In lokales Buch übernehmen | lokal umstellen, dann `DELETE` mit `If-Match` | Lehnt der Server ab, wird die Übernahme zurückgenommen. |
| Lokal → extern verschieben | `PUT` (neu), dann lokal umstellen | Scheitert die lokale Umstellung, entfernt Calight die neue Ressource wieder. |

Nach jedem Schreiben lädt Calight die tatsächlich gespeicherte Fassung (Normalisierung durch den Server) samt ETag. Schreibvorgänge und Abgleich eines Buchs laufen nie gleichzeitig (gemeinsame Sperre `sync_locked_until`).

**Konflikte und unklare Ausgänge**
- **412** (Kontakt woanders geändert): Nichts wird überschrieben; Calight lädt den Serverstand, der Editor behält die Eingaben und bietet „Aktuellen Stand ansehen“ und „Serverstand laden und neu bearbeiten“.
- **Unklarer Ausgang** (Zeitüberschreitung, Abbruch während der Übertragung, 502/504): Die Zuordnung wird als „Speicherergebnis unklar“ markiert. Erneutes Schreiben ist erst nach „Serverstand laden“ (Detailansicht) oder dem nächsten Abgleich möglich. Eine unklare Anlage wird durch erneutes Speichern sicher geklärt.
- **Nicht gesendet** (Verbindung abgelehnt, DNS, TLS) und eindeutige Fehler (401, 403, 5xx): nichts geändert, verständliche Meldung ohne Server-URL oder Zugangsdaten.

**Trennung.** Rollen, Nummern, kaufmännische Angaben, interne Notizen, Beziehungen, Dokument- und Vorgangsbezüge sowie interne Rechte werden nie übertragen. Archivieren ist eine reine Calight-Angabe (braucht kein erreichbares Netz); Geschäftsrollen beenden, Archivieren, Kontaktbuch entkoppeln (Umwandeln/Entfernen) und „Kontakt auf dem Server löschen“ sind getrennte Aktionen.

**Nicht enthalten:** Verschieben zwischen zwei externen Büchern (bitte zuerst in ein lokales Buch übernehmen). Schnellanlagen in Vorgängen verwenden das Standardbuch für neue Kontakte, auch ein freigegebenes externes Buch (Abschnitt „Standardbuch und abgeschaltetes Modul“).

## Typen von Telefon, E-Mail und Anschriften

Abbildung auf vCard-TYPE-Werte (kombiniert, z. B. `WORK,CELL`; Rechnungs-/Lieferadresse in vCard 4.0 nach RFC 9554, in 3.0 über `X-CALIGHT-PURPOSE`): siehe `docs/CONTACTS_CONCEPT.md` Abschnitt 28. Bestehende Kontakte werden dadurch nicht verändert; geschrieben wird nur bei einer Typänderung.

## Anzeige abgeglichener Kontakte

Abgeglichene vCards werden unverändert gespeichert. Doppelte Telefonnummern oder E-Mail-Adressen aus der Quelle (z. B. gleiche Nummer mit `HOME` und `HOME,VOICE`) fasst Calight nur in der Anzeige zusammen; bevorzugte Werte folgen `PREF` (siehe `docs/CONTACTS_CONCEPT.md`, Abschnitt 25). Die Verbindungsübersicht unterscheidet „Letzter Verbindungstest“ (Erreichbarkeit und Rechte) vom „Letzten Kontaktabgleich“ (Kontaktdaten); Adressbuchadressen erscheinen in den technischen Details ohne erneute Serveradresse.

## Standardbuch und abgeschaltetes Modul (Phase 4.5)

Kontaktanlage und Partnerauswahl (Schnellanlage in Vorgängen) verwenden dasselbe Zielbuch: die Einstellung `contacts.new_contact_book`, sonst das lokale Standardbuch, und dieselbe Schreibprüfung. Ist das Modul abgeschaltet oder das gewählte externe Buch nicht beschreibbar, bietet die Auswahl keine Neuanlage an und eine Anlage ohne ausdrückliche Buchwahl wird abgelehnt – es wird nie stillschweigend lokal gespeichert. Ein lokales Buch kann weiterhin bewusst gewählt werden. Die Einstellung des externen Standardbuchs bleibt erhalten und gilt wieder, sobald das Modul eingeschaltet ist.

## Objektbezogene Ansprechpartner (Migration 0063)

Die Zuordnung von Kontakten zu Objekten (Rolle, Bemerkung, Hauptansprechpartner) ist ausschließlich lokal in `object_contacts` gespeichert und wird nie in vCards oder auf den CardDAV-Server geschrieben. Eine Objektzuordnung zählt als Verwendung: Wird ein solcher Kontakt auf dem Server gelöscht, bleibt er als „Quelle fehlt“ (`source_missing`) erhalten und wird in Objekt- und Kontaktansicht gekennzeichnet; eine Neuzuordnung ist dann nicht möglich.
