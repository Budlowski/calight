# Gesamtsicherung und Wiederherstellung (BAK-001)

Calight lässt sich nach dem Verlust des Containers oder des Servers aus einer Gesamtsicherung vollständig in einer neuen Installation wiederherstellen. Das Verfahren ist lokal, braucht keine Zusatzdienste und lässt sich über einen geplanten Task in OMV automatisieren.

Alle Befehle laufen im Container als Webserver-Benutzer:

```bash
C="docker exec -u www-data -w /var/www/app calight-dev"
```

## 1. Was gesichert wird

| Bestandteil | Ort | In der Sicherung |
|---|---|---|
| SQLite-Datenbank: alle Geschäftsdaten, Einstellungen inkl. Firmenlogo und PDF-Vorlagenwahl, Nummernkreise und vergebene Nummern, Benutzer, Rechte, Module, Protokolle, verschlüsselte CardDAV-Zugangsdaten, Fingerabdruck des Schlüssels | `APP_DATABASE_PATH` | `database.sqlite` (konsistente Kopie über `VACUUM INTO`) |
| Archivierte Originale (Angebots-, Rapport-, Aufmaß-, Rechnungs-PDFs, Stundennachweise, Tagesberichte), Anhänge, Fotos, Belege, Kontaktfotos | `APP_DOCUMENTS_PATH` | `documents/` |
| Angebotsentwürfe, Snapshots, Angebots-PDFs | `APP_OFFERS_PATH` | `offers/` |
| Prüfdaten | – | `manifest.json` |

**Nicht** enthalten (bewusst, getrennt sichern):

- **Schlüsseldatei** `APP_SECRET_KEY_FILE` (CardDAV-Zugangsdaten). Sie liegt absichtlich außerhalb der Datenverzeichnisse und darf nicht neben den Sicherungen liegen. Ohne sie sind gesicherte Zugangsdaten unbrauchbar; alle übrigen Daten bleiben vollständig nutzbar.
- **Container-Konfiguration** (`compose.yml`, `.env`, Port, `APP_SESSION_NAME`, Mounts).
- Bestehende Sicherungen (`APP_BACKUPS_PATH`) – keine rekursive Sicherung.
- Sitzungen, Sperren und temporäre Dateien.

## 2. Aufbau einer Sicherung

```text
<APP_BACKUPS_PATH>/full/
├── .backup.lock                              Sperre gegen parallele Läufe
└── calight-backup-20261229-021500-3fa2c1/    Datum und Uhrzeit (UTC), Zufallsanteil
    ├── manifest.json
    ├── database.sqlite
    ├── documents/…
    └── offers/…
```

`manifest.json` enthält:
- Formatversion (`calight-backup`, Version 1) und Anlass;
- Anwendungsversion (`APP_VERSION`, sofern gesetzt), PHP- und SQLite-Version;
- Migrationsstand mit allen Migrationen und der letzten;
- Prüfsumme, Größe, Inhaltsfingerabdruck und Zeilenzahl je Tabelle der Datenbank;
- jede Datei mit Pfad, Größe und SHA-256;
- zu Zugangsdaten nur Anzahl und Schlüssel-Fingerabdruck, nie Klartext oder Schlüssel.

Verzeichnisse haben die Rechte `0700`, Dateien `0600`, nur für `www-data`.

## 3. Ablauf von `backup:create`

1. Sperre `.backup.lock` setzen. Läuft bereits eine Sicherung, bricht der Befehl mit Exitcode 4 ab.
2. Reste abgebrochener Läufe (`.partial-…`) entfernen. Sie waren nie gültige Sicherungen.
3. Dateien in das Arbeitsverzeichnis `.partial-<Name>` kopieren. Jede Kopie wird per SHA-256 bestätigt.
4. **Konsistenter Zeitpunkt:** Eine eigene Verbindung hält kurz die Schreibsperre der Datenbank (`BEGIN IMMEDIATE`). Schreibende Anfragen der Anwendung warten in dieser Zeit, lesende laufen weiter. Unter der Sperre:
   - `VACUUM INTO` (SQLite-konforme Kopie, auch im WAL-Betrieb);
   - Abgleich der Dateien: nur neue, geänderte oder entfernte Dateien seit Schritt 3.

   Datenbank und Dateien entsprechen damit demselben Zeitpunkt.
5. Manifest schreiben, Rechte einschränken.
6. Vollständige Prüfung wie bei `backup:verify`.
7. Erst danach wird `.partial-<Name>` in `<Name>` umbenannt. Ein Abbruch an beliebiger Stelle hinterlässt keine Sicherung mit gültigem Namen.
8. Aufbewahrung nur bei ausdrücklicher Konfiguration (Abschnitt 6).

Ist die Datenbank länger als 30 Sekunden durch einen Schreibvorgang belegt, bricht die Sicherung ab und kann wiederholt werden.

## 4. Befehle und Exitcodes

```bash
$C php bin/console backup:create [--keep=<Anzahl>] [--reason=<Anlass>]
$C php bin/console backup:list
$C php bin/console backup:release <Sicherungsname>
$C php bin/console backup:verify <Sicherungsverzeichnis>
$C php bin/console backup:restore <Sicherungsverzeichnis> [--allow-missing-key]
```

| Code | `backup:create` | `backup:verify` | `backup:restore` |
|---|---|---|---|
| 0 | erstellt und geprüft | vollständig und unbeschädigt | wiederhergestellt, `db:verify` ohne Befund |
| 1 | erstellt, mit Warnungen zum gesicherten Datenbestand | vollständig, mit Warnungen | wiederhergestellt; Warnungen, offene Migrationen oder Befunde von `db:verify` |
| 2 | Prüfung der neuen Sicherung fehlgeschlagen | **nicht verwendbar** (fehlend, beschädigt, verändert) | Sicherung ungültig, nichts übernommen |
| 3 | technischer Fehler (Pfad, Rechte, Speicherplatz, Schreibfehler) | Aufruf- oder technischer Fehler | technischer Fehler; Ziel bleibt leer |
| 4 | es läuft bereits eine Sicherung | – | es läuft bereits eine Wiederherstellung |
| 5 | – | – | abgelehnt: Ziel nicht leer, Sicherung aus neuerer Version oder Schlüssel fehlt |

`backup:verify` ist rein lesend:
- Die Sicherungsdatenbank wird schreibgeschützt geöffnet.
- Es werden keine Dateien angelegt oder verändert.
- Die laufende Installation wird nicht berührt.

Geprüft werden:
- Manifest und Formatversion;
- jede Datei mit Größe und SHA-256 sowie unerwartete Zusatzdateien;
- Datenbank: Prüfsumme, `integrity_check`, Fremdschlüssel, Zeilenzahlen, Inhaltsfingerabdruck und Migrationsstand;
- Kompatibilität mit der installierten Programmversion;
- Archivoriginale gegen ihre Referenzprüfsummen mit dem Baustein von `documents:verify`.

## 5. Automatische Sicherung in OMV

**Voraussetzung:** Das Sicherungsverzeichnis muss persistent und vom Host erreichbar sein. Empfohlen ist ein eigener Bind-Mount, getrennt vom Datenvolume (siehe [storage.md](storage.md)):

```yaml
    volumes:
      - <APPDATA>/calight/data:/var/www/data
      - <APPDATA>/calight/backups:/var/www/data/backups
```

```bash
sudo mkdir -p /srv/calight/backups
sudo chown 33:33 /srv/calight/backups && sudo chmod 700 /srv/calight/backups   # www-data im Image = UID 33
```

**Geplanter Task:** In OMV unter *System → Geplante Aufgaben* täglich um 02:00, als Benutzer `root` (Produktion: Container `calight`):

```bash
docker exec -u www-data -w /var/www/app calight-dev php bin/console backup:create --reason=scheduled --keep=7
```

Calight plant selbst nichts: kein interner Scheduler, keine Cron-Einträge im Image.

Mit aktivierter E-Mail-Benachrichtigung meldet OMV jede Ausgabe und jeden Fehler. Ein Exitcode ungleich 0 bedeutet: Die Sicherung nicht als erfolgreich betrachten und die Meldung lesen.

**Prüfung:** Wöchentlich als zweiten Task die jeweils neueste Sicherung prüfen:

```bash
docker exec -u www-data -w /var/www/app calight-dev sh -c 'php bin/console backup:verify "$(ls -d /var/www/data/backups/full/calight-backup-* | tail -n 1)"'
```

## 6. Aufbewahrung

Calight löscht **nie** ohne ausdrückliche Konfiguration. Aufbewahrung über `--keep=<n>` oder `APP_BACKUP_KEEP=<n>` in der `.env` des Compose-Projekts (`deploy/prod.env.example`):
- Nach einer **erfolgreichen** Sicherung bleiben die neuesten `n` vollständigen Gesamtsicherungen erhalten, die neue eingeschlossen.
- Gelöscht werden nur Verzeichnisse mit dem Namensmuster `calight-backup-…` und gültigem Manifest.
- Fremde Dateien und Sicherungen der Datenbereinigung bleiben unberührt.

**Geschützte Update-Sicherungen (BAK-002):**
- Der Anlass steht im Manifest (`reason`). Sicherungen mit einem Anlass, der mit `vor-` beginnt (`vor-migration` von `migrate`, manuell z. B. `vor-update-1.1.0`), sind **geschützt**.
- Geschützte Sicherungen zählen bei `--keep` nicht mit und werden nie gelöscht.
- Nach einem erfolgreich geprüften Update gibt `backup:release <Name>` die Sicherung frei: Calight legt daneben die Markierung `<Name>.released` an, die Sicherung selbst bleibt unverändert und fällt ab dann unter die reguläre Aufbewahrung. Andere Anlässe werden abgelehnt.
- `backup:list` zeigt Version, Anlass und `[geschuetzt]`.
- Bereits vorhandene Sicherungen mit Anlässen wie `vor-baseline`, `vor-0002` oder `vor-containerumstellung` (Entwicklungsinstanz) sind ebenso geschützt und bleiben unverändert, bis sie bewusst mit `backup:release` freigegeben werden. Solange sie nicht freigegeben sind, belegen sie zusätzlich Speicherplatz.

Aufbewahrung im Betrieb (Einzelheiten `production.md` Abschnitt 6):

| Ebene | Was | Aufbewahrung |
|---|---|---|
| lokal (OMV, Sicherungsverzeichnis) | täglich 02:00 `backup:create --keep=7` | 7 tägliche Sicherungen, dazu geschützte Update-Sicherungen bis zur Freigabe |
| zweite physische Platte im OMV | täglich 03:30 BorgBackup über `DOCKER/APPDATA` und `DOCKER/COMPOSE` (verschlüsseltes Repository) | langfristig, über die Borg-Aufbewahrung |
| außerhalb des Servers (empfohlen) | Kopie des Borg-Repositorys oder einzelner Sicherungen auf wechselnde USB-Platte oder entferntes NAS | mind. 4 Stände |

Die Sicherung ist ein gewöhnliches Verzeichnis. Für die Übertragung genügt `rsync -a` oder `tar`.

## 7. Schutz vertraulicher Daten und Schlüssel

- Sicherungen enthalten **alle** Geschäfts- und Personaldaten (Kunden, Stundensätze, Rechnungen). Rechte `0700`/`0600` beibehalten, externe Kopien verschlüsseln (z. B. LUKS-USB-Platte, verschlüsseltes Ziel-NAS) und nicht in Cloud-Ordner synchronisieren.
- **Schlüsseldatei** (`APP_SECRET_KEY_FILE`, z. B. `/srv/calight-secrets/calight.key`):
  - Einmalig nach der Einrichtung getrennt von den Sicherungen ablegen, z. B. auf einem Passwortmanager-Anhang oder einem verschlüsselten Stick im Tresor. Nicht im selben Sicherungsziel ablegen.
  - Der Fingerabdruck im Manifest (`secrets.keyFingerprint`) und `secrets:status` zeigen, ob ein Schlüssel passt.
  - Calight erzeugt nie automatisch einen Ersatzschlüssel.
- `compose.yml` und `.env` (ohne Geheimnisse im Klartext) mit der Installationsanleitung aufbewahren.

## 8. Wiederherstellung

Die Wiederherstellung erfolgt **nur in eine neue, leere Installation**. Als leer gilt:
- Die Datenverzeichnisse enthalten keine Dateien.
- Die Datenbank fehlt, ist leer oder ist frisch migriert, ohne Benutzer und ohne Geschäftsdaten.

Eine bestehende Installation wird nie überschrieben (Exitcode 5). Es gibt keine Option, die das umgeht.

1. Neue Instanz mit derselben oder einer neueren Calight-Version starten:
   - eigenes leeres Datenverzeichnis;
   - Port zunächst nur lokal veröffentlichen, damit noch niemand zugreift.
2. Sicherung in den Container bringen, z. B. als Mount mit `:ro`. Sie darf nicht in einem Datenverzeichnis der neuen Instanz liegen.
3. Falls die Sicherung verschlüsselte Zugangsdaten enthält: die **ursprüngliche** Schlüsseldatei einbinden (`APP_SECRET_KEY_FILE`).
4. `backup:restore <Verzeichnis>`:
   - prüft die Sicherung vollständig;
   - prüft das Ziel und den Schlüssel;
   - kopiert alles zunächst in Arbeitsverzeichnisse `.calight-restore-…` und bestätigt jede Datei;
   - setzt zuletzt die Datenbank an ihren Platz;
   - prüft dann Integrität, Inhaltsfingerabdruck und Archivoriginale;
   - führt `db:verify` aus.

   Bei einem Fehler werden alle übernommenen Dateien entfernt, die Installation bleibt leer.
5. Ältere Sicherung (Migrationsstand älter als die Programmversion): Die Wiederherstellung übernimmt den gesicherten Stand unverändert und meldet das. Danach:
   ```bash
   $C php bin/console migrate && $C php bin/console db:verify && $C php bin/console documents:verify
   ```
   Eine Sicherung aus einer **neueren** Programmversion wird abgelehnt. Zuerst mindestens diese Version installieren.
6. Fehlt der Schlüssel, wird abgebrochen. Mit `--allow-missing-key` wird bewusst ohne nutzbare Zugangsdaten wiederhergestellt. Danach `secrets:reset --confirm` ausführen und die CardDAV-Passwörter neu eingeben.
7. Dateirechte:
   - Als `www-data` ausgeführt, gehören alle Dateien `www-data`.
   - Als `root` ausgeführt, übernimmt die Wiederherstellung den Eigentümer des Datenbankverzeichnisses. Gehört dieses `root`, meldet sie, dass `chown -R 33:33` nötig ist.
8. Erst nach erfolgreicher Prüfung den Port freigeben bzw. DNS oder Reverse Proxy umstellen.

## 9. Wiederherstellungsprobe auf OMV (dritte Instanz `calight-restore`)

Ziel: Nachweis, dass eine echte Sicherung auf einer getrennten Instanz vollständig wiederherstellbar ist.
- Produktions- und Entwicklungsinstanz bleiben unberührt; es gibt keinen Mount auf deren Daten.
- Die zu prüfende Sicherung wird nur lesend eingebunden (`/restore-source`).
- Die Probe hat ein eigenes leeres Datenverzeichnis, den Sitzungsnamen `calight_restore` und ist nur über `127.0.0.1:8095` (SSH-Tunnel) erreichbar.
- **Netzwerkisolierung:** `calight-restore` hängt nur in einem internen Docker-Netz (`internal: true`) ohne Weg nach außen; wiederhergestellte Konfigurationen (z. B. CardDAV-Server) erreichen kein externes System. Den Zugriff vermittelt der Dienst `gateway` (Container `calight-restore-gateway`, dasselbe Image als reiner Apache-Weiterleiter) ausschließlich auf `127.0.0.1:8095`.
- Das Probenverzeichnis liegt in keinem Ordner, der extern synchronisiert oder gesichert wird; es wird nach der Probe gelöscht.
- Vorlage: `deploy/compose.restore-probe.yml` mit `deploy/restore-probe.env.example`. Image ist das Produktions-Image der zu prüfenden Version.

```bash
D=/srv/dev-disk-by-uuid-<UUID>/DOCKER
C="docker exec -u www-data -w /var/www/app calight"

# 1. Sicherung der Produktion erstellen und prüfen
$C php bin/console backup:create --reason=probe
$C php bin/console backup:list
NAME=calight-backup-…        # Name aus backup:list
$C php bin/console backup:verify /var/www/data/backups/full/$NAME

# 2. Leeres Probenverzeichnis
test ! -e $D/APPDATA/calight-restore && mkdir -p $D/APPDATA/calight-restore/data
chown -R 33:33 $D/APPDATA/calight-restore && chmod -R 0700 $D/APPDATA/calight-restore
```

3. OMV-Compose-Plugin: Projekt **calight-restore**, Inhalt von `deploy/compose.restore-probe.yml`, `.env`:
   ```text
   CALIGHT_IMAGE=calight:1.0.0
   CALIGHT_RESTORE_DIR=/srv/dev-disk-by-uuid-<UUID>/DOCKER/APPDATA/calight-restore
   CALIGHT_RESTORE_SOURCE=/srv/dev-disk-by-uuid-<UUID>/DOCKER/APPDATA/calight/backups/full/<NAME>
   ```
   Speichern, **Up**. Standard ist eine Probe ohne Schlüssel (`backup:restore … --allow-missing-key`). Für eine Probe mit Schlüssel in der Vorlage `APP_SECRET_KEY_FILE`, den Secrets-Mount (mit `create_host_path: false`) und die erweiterte Zeile `CALIGHT_REQUIRED_MOUNTS` aktivieren und `CALIGHT_RESTORE_SECRETS` setzen; fehlt das Schlüsselverzeichnis dann, startet die Probe nicht.

```bash
# 4. Wiederherstellen und prüfen
P="docker exec -u www-data -w /var/www/app calight-restore"
$P php bin/console backup:restore /restore-source;  echo "Exitcode: $?"
$P php bin/console db:verify
$P php bin/console documents:verify
$P php bin/console storage:check
$P php bin/console secrets:status     # vor dem Restore nur Schlüsseldatei (Hinweis „Datenbank noch nicht eingerichtet“)
```

5. **Stichprobe im Browser über einen SSH-Tunnel.** Die Probe ist nur auf `127.0.0.1:8095` des NAS erreichbar.
   - Voraussetzung auf OMV: Für den SSH-Dienst muss TCP-Portweiterleitung erlaubt sein (OMV-Oberfläche *Dienste → SSH*, Option für TCP-Weiterleitung bzw. `AllowTcpForwarding yes`). Nach der Probe kann sie wieder deaktiviert werden.
   - Den Tunnel auf dem **lokalen Arbeitsplatz** starten (Manjaro), nicht auf OMV:
     ```bash
     ssh -N -L 8095:127.0.0.1:8095 root@<NAS>
     ```
     Solange der Befehl läuft, ist die Probe unter `http://localhost:8095` erreichbar; mit Strg+C beenden.
   - Anmeldung mit den bekannten Zugangsdaten; ein Angebot, eine Rechnung, ein archiviertes PDF und einen Anhang öffnen; Nummernkreise unter Einstellungen mit der Quelle vergleichen.

```bash
# 6. Gegenprobe: zweite Wiederherstellung in dieselbe Probe muss abgelehnt werden (Exitcode 5)
$P php bin/console backup:restore /restore-source;  echo "Exitcode: $?"
```

7. Aufräumen: SSH-Tunnel beenden, TCP-Weiterleitung in OMV bei Bedarf wieder deaktivieren, Projekt **calight-restore** (beide Container und beide Netze) im OMV-Compose-Plugin stoppen und löschen, dann `rm -rf $D/APPDATA/calight-restore`.

Erwartung: Exitcode 0 in Schritt 4 (bzw. 1 nur mit erklärtem Hinweis), `db:verify` ohne Fehler, `documents:verify` mit allen Dokumenten bestätigt, Exitcode 5 in Schritt 6.

Für eine Probe aus der Entwicklungsinstanz gilt dasselbe mit `calight:dev` bzw. einem Export des aktuellen Commits (`docs/production.md` Abschnitt 3) und `CALIGHT_RESTORE_SOURCE` auf `APPDATA/calight-dev/backups/full/<NAME>`.

## 10. Vorhandene Teilsicherungen

| Mechanismus | Zweck | Verhältnis zur Gesamtsicherung |
|---|---|---|
| Sicherung vor einer Datenbereinigung (`SystemPurgeBackup`) | Pflicht vor dem Löschen über die Oberfläche (Datenbank, `documents/`, `offers/`) | nutzt dieselben Bausteine (`BackupFiles`: Lage, Kopie mit SHA-256, Rechte, Fingerabdruck); eigenes Format `calight-purge-backup-1` |
| Gesamtsicherung (`FullBackup`) | Katastrophenfall, automatisierbar | vollständig inkl. Manifest, Prüfung und Wiederherstellung |

**Vorbereitung für 5.9.5c (Sicherung vor Migrationen):** `FullBackup::create('vor-migration')` ist programmatisch aufrufbar. Das Ergebnis enthält Pfad und Prüfsumme, der Anlass steht im Manifest. Wann `migrate` diese Sicherung verpflichtend auslöst, legt die Update-Strategie in 5.9.5c fest.

## 11. Grenzen

- **Schreibsperre:** Während der Sperre (Datenbankkopie und Dateiabgleich, bei kleinen Beständen Sekundenbruchteile bis wenige Sekunden) warten Schreibvorgänge. Länger als 5 Sekunden (`busy_timeout`) erhält ein Benutzer die Meldung „database is locked“ und muss erneut speichern. Deshalb die Sicherung nachts einplanen.
- **Datei vor Datenbankzeile:** Dateien, die die Anwendung vor dem zugehörigen Datenbankeintrag schreibt, können als Zusatzdateien ohne Verweis in der Sicherung liegen. Das ist unkritisch.
- **Plattenplatz:** Eine Sicherung braucht etwa den Platz der Daten. Vorab wird das 1,2-Fache plus 10 MB geprüft.
- **Freigabe während der Wiederherstellung:** Solange die Wiederherstellung läuft, muss die neue Instanz unzugänglich sein (Schritt 1 in Abschnitt 8). Eine gleichzeitige Webanfrage könnte sonst eine leere Datenbank anlegen, und die Wiederherstellung würde dann abbrechen.
