# Datenablage und Speicherpfade

Calight trennt strikt zwischen **Quellcode**, **interner Anwendungsdaten** und (künftig) **ausgegebenen Dokumentarchiven**. `docs/` enthält ausschließlich Projektdokumentation.

## Verzeichnisse im Container

```text
/var/www/app/                    Anwendung (aus dem Image, wird bei Updates ersetzt)
/var/www/app/public/             einziges öffentliches Webverzeichnis (Apache DocumentRoot)
/var/www/data/                   persistente Anwendungsdaten (Volume bzw. Bind-Mount)
├── database/app.sqlite          SQLite-Datenbank             APP_DATABASE_PATH
├── offers/                      Angebotsentwürfe, Snapshots,  APP_OFFERS_PATH
│                                archivierte Angebots-PDFs
├── documents/                   Dokumente und Anhänge         APP_DOCUMENTS_PATH
│   ├── daily-reports/<bericht>/<anhang>.<ext>   Anhänge von Tagesberichten
│   ├── contact-photos/<kontakt>/<uuid>.jpg      Vorschaubilder der Kontaktfotos (Original steht in der vCard)
│   ├── daily-report-statements/<bericht>/<id>.pdf  festgeschriebene Tagesbericht-PDFs (Revisionen, unveränderlich)
│   ├── time-statements/<mitarbeiter>/<id>.pdf   festgeschriebene Wochen-/Monatsstundennachweise (Revisionen)
│   ├── work-reports/<rapport>/<datei>.<ext>     archivierte Rapport-PDFs, Unterschriften, Rückläufe
│   ├── measurements/<aufmaß>/<datei>.pdf        archivierte PDFs abgeschlossener Aufmaße
│   ├── purchase-orders/<bestellung>/<datei>.<ext>  Bestell-PDFs je Fassung, Belege des Lieferanten
│   ├── attachments/<JJJJ>/<MM>/<uuid>.<ext>        allgemeine Anhänge zu Kunde/Projekt/Angebot/Auftrag (Phase 3.4.2)
│   └── expenses/<mitarbeiter>/<uuid>.<ext>         Belege zu Auslagen der Zeiterfassung (Phase 3.4.3)
└── backups/                     Sicherungen                   APP_BACKUPS_PATH
    ├── full/                    Gesamtsicherungen von `backup:create` (siehe docs/backup.md)
    ├── calight-purge-…/         Sicherungen der Datenbereinigung (siehe docs/system-purge.md)
    └── database/                Datenbanksicherungen von `contacts:backup` (VACUUM INTO, 0600)
```

Weitere Unterordner von `documents/` (z. B. `measurements/`, `reports/`, `orders/`, `delivery-notes/`) entstehen erst, wenn die jeweilige Funktion Dateien speichert.

Die Pfade werden ausschließlich über die Umgebungsvariablen `APP_DATABASE_PATH`, `APP_OFFERS_PATH`, `APP_DOCUMENTS_PATH` und `APP_BACKUPS_PATH` festgelegt (`app/config/app.php`, Standardwerte wie oben). Im Docker-Betrieb genügt es, **ein** persistentes Verzeichnis nach `/var/www/data` einzubinden; die Variablen müssen dann nicht geändert werden. Die Produktion bindet genau drei Verzeichnisse ein (Daten, Sicherungen, Schlüssel), siehe `docs/production.md`.

Der frühere Pfad `APP_TEMPLATES_PATH` (`templates/`) wurde nie genutzt und ist entfallen. Ein vorhandenes leeres `templates/`-Verzeichnis auf dem Host stört nicht und kann von Hand entfernt werden; Calight liest und schreibt dort nichts.

## Regeln

- Datenverzeichnisse liegen nie im Projektordner (Git-Arbeitsverzeichnis) und nie unter `app/public`. Liegt ein Datenpfad im öffentlichen Webverzeichnis, startet Calight nicht.
- Dateien werden nur unter intern erzeugten Namen (UUIDs) gespeichert; Originalnamen sind reine Metadaten in der Datenbank. Die Datenbank speichert Pfade **relativ** zu `APP_DOCUMENTS_PATH` (z. B. `daily-reports/<bericht>/<anhang>.pdf`).
- Anhänge werden ausschließlich über berechtigungsgeprüfte Routen ausgeliefert; Zugriffe und Löschungen sind auf das jeweilige Ablageverzeichnis begrenzt (auch gegen Symlinks).
- `.gitignore` und `.dockerignore` schließen versehentlich im Projektordner liegende Laufzeitdaten aus.
- Archivierte PDFs werden in `generated_documents` mit Dokumenttyp, Datensatz, fachlichem Stand (Prüfsumme), Datei-Prüfsumme, Erzeuger und Zeitpunkt geführt; Dateien werden nie überschrieben. Tagesbericht-PDFs werden bei Bedarf neu erzeugt und nicht gespeichert.
- Künftige kundenseitige Dokumentarchive (PDF-Ausgabe, Phase 3.2.3) werden **zusätzlich** und getrennt von diesen internen Daten konfigurierbar sein.

## Prüfung

```bash
docker exec -w /var/www/app <container> php bin/console storage:check
```

Der Befehl ändert nichts. Er zeigt jeden Pfad, ob er existiert und beschreibbar ist, und warnt, wenn ein Pfad im Anwendungs- oder einem `docs`-Verzeichnis liegt oder sich Pfade überschneiden.

Die tatsächlichen Mounts eines Containers zeigt:

```bash
docker inspect <container> --format '{{range .Mounts}}{{.Source}} -> {{.Destination}}{{"\n"}}{{end}}'
```

### Integrität des Dokumentenarchivs (Phase 5.7.5)

```bash
docker exec -u www-data -w /var/www/app <container> php bin/console documents:verify [--type=<Art>]
```

Rein lesend: Jedes archivierte Original wird gegen seine bei der Archivierung gespeicherte SHA-256-Prüfsumme geprüft. Exit-Code 0 = in Ordnung, 1 = fehlende oder abweichende Dateien, 2 = technische Prüffehler. Gemeldete Dateien nicht neu erzeugen oder Prüfsummen anpassen: die betroffene Datei aus der Sicherung an denselben Pfad unterhalb von `APP_DOCUMENTS_PATH` bzw. `APP_OFFERS_PATH` zurückspielen und den Befehl erneut ausführen. Details: `BILLING_MEASUREMENT_CONCEPT.md` 29.

## Umzug falsch abgelegter Daten (manuell)

Hintergrund: Werden Datenverzeichnisse aus dem Projektordner eingebunden (z. B. `./docs` als Dokumentenablage), landen Anhänge in der Projektdokumentation. Der Umzug ist ein reines Kopieren auf dem Host; **Datenbankverweise müssen nicht angepasst werden**, weil sie relativ zum jeweiligen Ablageverzeichnis gespeichert sind.

Beispiel mit einem neuen Datenverzeichnis `/srv/calight-data` (Pfad frei wählbar, außerhalb des Projektordners):

1. **Ist-Zustand festhalten:** `docker inspect …` (siehe oben) und `storage:check` ausführen und notieren, welches Host-Verzeichnis auf welches Ziel zeigt.
2. **Container stoppen**, damit SQLite und Dateien in einem konsistenten Zustand sind.
3. **Sicherung** der bisherigen Host-Verzeichnisse anlegen (z. B. `tar czf calight-backup-$(date +%F).tar.gz <alte Verzeichnisse>`).
4. **Zielstruktur anlegen** und Daten **kopieren** (nicht verschieben):
   ```bash
   mkdir -p /srv/calight-data/{database,offers,documents}
   cp -a <alt>/database/.  /srv/calight-data/database/     # inkl. app.sqlite, ggf. -wal/-shm
   cp -a <alt>/offers/.    /srv/calight-data/offers/
   cp -a <alte Dokumentenablage>/daily-reports /srv/calight-data/documents/   # z. B. ./docs/daily-reports
   chown -R 33:33 /srv/calight-data      # www-data im Container
   ```
5. **Compose-Konfiguration** auf einen einzigen Mount umstellen und die `APP_*_PATH`-Standardwerte verwenden:
   ```yaml
   volumes:
     - /srv/calight-data:/var/www/data
   ```
6. **Container starten**, `storage:check` ausführen und stichprobenartig ein Angebot (PDF) und einen Anhang eines Tagesberichts öffnen.
7. Erst nach erfolgreicher Prüfung die alten Kopien im Projektordner **von Hand** entfernen (z. B. `docs/daily-reports/`). Die Sicherung aus Schritt 3 aufbewahren.

## Sicherungsverzeichnis persistent einbinden

`APP_BACKUPS_PATH` (Standard `/var/www/data/backups`) muss persistent sein, sonst gehen Sicherungen der Datenbereinigung und von `contacts:backup` beim Neuerstellen des Containers verloren. Mit dem Standard aus `compose.yml` (ein Volume für ganz `/var/www/data`) ist das gegeben. Wer – wie bei Einzel-Mounts für `database`, `documents`, `offers` – Unterverzeichnisse einzeln einbindet, ergänzt einen weiteren Mount, z. B.:

```yaml
    volumes:
      - /srv/calight/backups:/var/www/data/backups
```

Vorhandene Sicherungen **vor** dem Neuerstellen aus dem laufenden Container übernehmen (Host-Verzeichnis zuvor anlegen, Rechte `0700`, Eigentümer wie der Webserver-Benutzer `www-data`, im Image UID 33):

```bash
docker cp kalkulationssoftware:/var/www/data/backups/. /srv/calight/backups/
sudo chown -R 33:33 /srv/calight/backups && sudo chmod 700 /srv/calight/backups
```

Danach Mount ergänzen, Container neu erstellen und mit `storage:check` sowie `ls -l` im Container prüfen, dass die Dateien sichtbar sind.

## Gesamtsicherung

Sicherung, Prüfung, Wiederherstellung, OMV-Zeitplan und Aufbewahrung: [backup.md](backup.md).

## Schlüssel für Zugangsdaten externer Anbindungen

Für die CardDAV-Anbindung (und später CalDAV) verschlüsselt Calight Passwörter mit einer Schlüsseldatei (`APP_SECRET_KEY_FILE`). Sie gehört **nicht** in die Datenverzeichnisse, wird getrennt von den Datenbanksicherungen gesichert und nie automatisch neu erzeugt. Einrichtung, Compose-Ergänzung und Sicherung: [carddav.md](carddav.md).
