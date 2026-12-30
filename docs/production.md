# Produktionsbetrieb auf OMV

Dieses Dokument beschreibt Image, Produktionsinstanz und Betrieb von Calight. Die Umstellung der Entwicklungsinstanz beschreibt [dev-migration.md](dev-migration.md), die Wiederherstellungsprobe [backup.md](backup.md) Abschnitt 9.

Vorlagen im Repository:

| Datei | Zweck |
|---|---|
| `Dockerfile`, `docker/` | gemeinsames Image für Entwicklung und Produktion (PHP-ini, Apache-Einstellungen, Entrypoint) |
| `deploy/compose.prod.yml`, `deploy/prod.env.example` | Compose-Projekt `calight` |
| `deploy/compose.dev.yml`, `deploy/dev.env.example` | Compose-Projekt `calight-dev` |
| `deploy/compose.restore-probe.yml`, `deploy/restore-probe.env.example` | Compose-Projekt `calight-restore` |
| `deploy/export-release.sh` | Release-Build Stufe A auf Manjaro (Git) |
| `deploy/build-image.sh` | Release-Build Stufe B auf OMV (Docker, ohne Git) |

Die Vorlagen enthalten keine systemeigenen Pfade (keine OMV-UUID), keine Zugangsdaten und kein `latest`.

## 1. Grundsätze

| Thema | Entwicklung | Produktion | Wiederherstellungsprobe |
|---|---|---|---|
| Compose-Projekt / Container | `calight-dev` | `calight` | `calight-restore` |
| Image | `calight:dev` | `calight:<Version>`, z. B. `calight:1.0.0-rc.1`, `calight:1.0.0` | Produktions-Image |
| Port | 8085 | 85 | nur `127.0.0.1:8095` (SSH-Tunnel) |
| Quellcode | live aus `APPDATA/calight-dev/app` | nur im Image, **kein** Mount | nur im Image |
| Daten | bestehende Entwicklungsdaten | eigene, anfangs leere Installation | eigenes leeres Probenverzeichnis |
| Schlüssel | bestehender Entwicklungsschlüssel | eigener Produktionsschlüssel | keiner (optional der Produktionsschlüssel) |
| Sitzungsname | `calight_dev` | `calight_prod` | `calight_restore` |

- **Images** werden ausschließlich lokal auf OMV gebaut. `pull_policy: never` verhindert jeden Bezug aus einer Registry; es gibt kein `latest`. Ein Release-Image wird nie überschrieben.
- **Getrennte Sitzungen:** Die drei Instanzen haben eigene Cookie-Namen und eigene Sitzungsdateien. Eine Anmeldung an der einen Instanz gilt nie für eine andere, auch nicht unter derselben IP-Adresse.
- **Zugriff** nur im LAN und über WireGuard. Keine Portfreigabe am Router, keine öffentliche Erreichbarkeit (Abschnitt 8).
- **Containerverwaltung** ausschließlich über das OMV-Compose-Plugin; die Vorlagen sind dafür geschrieben.

## 2. Verzeichnisse auf dem Host

`COMPOSE/<Projekt>` für die Konfiguration (vom OMV-Compose-Plugin verwaltet), `APPDATA/<Projekt>` für die Daten. Beide Bäume sind getrennt; die Compose-Dateien verwenden deshalb nur absolute Pfade aus der `.env`.

```text
<DOCKER> = /srv/dev-disk-by-uuid-<UUID>/DOCKER
├── COMPOSE/
│   ├── calight/           compose.yml (= deploy/compose.prod.yml), .env (aus prod.env.example)
│   ├── calight-dev/       compose.yml (= deploy/compose.dev.yml), .env (aus dev.env.example)
│   └── calight-restore/   nur während einer Probe
└── APPDATA/
    ├── calight/
    │   ├── data/              → /var/www/data             33:33   0750
    │   │   ├── database/app.sqlite
    │   │   ├── documents/
    │   │   ├── offers/
    │   │   └── sessions/      Sitzungsdateien (legt der Container an, 0700)
    │   ├── backups/           → /var/www/data/backups     33:33   0700
    │   └── secrets/           → /run/secrets/calight:ro   root:33 0750
    │       └── calight.key                                root:33 0440
    ├── calight-dev/           Git-Arbeitskopie + Entwicklungsdaten (dev-migration.md)
    └── calight-build/<Version>/   exportierte Build-Kontexte (Abschnitt 3)
```

- `database/`, `documents/`, `offers/` und `sessions/` legt der Container beim Start an, falls sie fehlen (www-data); vorhandene Ordner bleiben unverändert. `data/backups/` erscheint leer als Einhängepunkt; die Sicherungen liegen auf dem Host in `APPDATA/calight/backups/`.
- **Fehlende Hostverzeichnisse:** Alle Einbindungen verwenden `create_host_path: false`, und der Entrypoint prüft die Pflicht-Mounts (`CALIGHT_REQUIRED_MOUNTS`). Fehlt ein Verzeichnis oder ist das Laufwerk nicht eingehängt, startet der Container **nicht** (Meldung im Containerprotokoll), statt still eine leere Installation im Containerdateisystem anzulegen.
- **Schlüssel:** gehört root, Gruppe www-data (33), Rechte 0440, nur lesend eingebunden. www-data kann ihn lesen, aber weder ändern noch ersetzen. Er liegt außerhalb der Datenverzeichnisse (Calight lehnt eine Schlüsseldatei darin ab) und ist **nicht** Teil der Gesamtsicherung; eine Kopie wird offline aufbewahrt (`docs/backup.md` Abschnitt 7).

## 3. Release-Build in zwei Stufen

Manjaro hat Git, aber kein Docker; OMV hat Docker, aber kein Git. Der Build ist deshalb geteilt. Der Build-Kontext wandert über die SMB-Freigabe `/mnt/omv/DOCKER_DATA` (= `<DOCKER>/APPDATA`).

**Stufe A – Manjaro, im Repository:**

```bash
sh deploy/export-release.sh v1.0.0-rc.1        # → /mnt/omv/DOCKER_DATA/calight-build/1.0.0-rc.1/
sh deploy/export-release.sh <Commit>           # Probebuild → …/calight-build/git-<SHA>/
```

- Exportiert per `git archive` genau den genannten Tag oder Commit: `Dockerfile`, `.dockerignore`, `docker/`, `app/` ohne Tests, `deploy/build-image.sh`. Nur versionierte Dateien; Laufzeitdaten, Sicherungen, Schlüssel und lokale Änderungen sind nie enthalten.
- Die Arbeitskopie bleibt unverändert (kein Checkout, kein Tag). Tags legt der Betreiber selbst an (`git tag -a v1.0.0-rc.1 -m …`).
- Nur Tags der Form `vX.Y.Z` oder `vX.Y.Z-rc.N`; für einen Tag muss `CHANGELOG.md` im getaggten Stand einen Abschnitt `## [X.Y.Z…]` enthalten, sonst bricht der Export ab.
- `RELEASE` enthält Version, Kanal (`stable`, `release-candidate`, `build`), Commit, Commit-Zeitpunkt und Referenz; `SHA256SUMS` alle Dateien. Ein vorhandener Exportordner wird nie überschrieben.

**Stufe B – OMV, als root:**

```bash
A=/srv/dev-disk-by-uuid-<UUID>/DOCKER/APPDATA
sh $A/calight-build/1.0.0-rc.1/deploy/build-image.sh       # → calight:1.0.0-rc.1
docker image inspect calight:1.0.0-rc.1 --format '{{json .Config.Labels}}'
docker run --rm calight:1.0.0-rc.1 php -r 'echo getenv("APP_VERSION"), PHP_EOL;'
```

- Prüft `SHA256SUMS` (auch auf zusätzliche Dateien), übernimmt Version und Commit (`APP_VERSION`, Labels `org.opencontainers.image.version/revision/created`).
- Bricht ab, wenn `calight:<Version>` bereits existiert. Ein fehlerhaftes RC wird nicht überschrieben, sondern als nächstes RC neu getaggt.
- Basisimages sind im `Dockerfile` festgelegt (`php:8.4.27-apache`, `composer:2.11`); Docker lädt sie nur, wenn sie lokal fehlen.

**Build-Kontext:** `.dockerignore` ist eine Positivliste: Nur `Dockerfile`, `docker/` und `app/` (ohne `vendor/`, `var/`, SQLite-Dateien, Schlüssel, `.env`, Protokolle) gelangen in den Kontext. Datenbanken, Sicherungen, Dokumente, Angebote, Vorlagenordner, Schlüssel und `.git` der Entwicklungs-Arbeitskopie werden so nie an Docker übertragen; `build-image.sh` gleicht exportierte Kontexte zusätzlich exakt mit `SHA256SUMS` ab (keine symbolischen Links, keine Zusatzdateien).

**Entwicklungs-Image** (aus der Arbeitskopie, darf überschrieben werden):

```bash
sh $A/calight-dev/deploy/build-image.sh --dev $A/calight-dev     # → calight:dev
```

## 4. PHP, Apache und Sitzungen im Image

| Einstellung | Wert | Grund |
|---|---|---|
| `display_errors`, `display_startup_errors` | Off | keine internen Details im Browser (SEC-009) |
| `log_errors`, `error_log` | On, Standardfehlerausgabe | Meldungen in `docker logs calight` |
| `expose_php`, `ServerTokens`, `ServerSignature` | Off / Prod / Off | keine Versionsangaben |
| `date.timezone`, `TZ` | Europe/Berlin | Datumswerte, Nummernkreise zum Jahreswechsel (OPS-014) |
| `session.save_path` | `/var/www/data/sessions` | im Datenvolume statt `/tmp`; Anmeldungen überstehen Neustarts |
| `session.gc_maxlifetime` | 36000 s (10 h) | bewusst ein Arbeitstag Leerlauf; danach neue Anmeldung (SEC-004) |
| `session.use_strict_mode`, `use_only_cookies` | 1 | keine fremd vorgegebenen Sitzungs-IDs |
| Cookie | Sitzungscookie, HttpOnly, SameSite=Lax, `Secure` über `APP_SECURE_COOKIES` | `Session.php` |
| OPcache | an, Zeitstempelprüfung alle 2 s | gleiche Einstellung für Entwicklung mit Live-Code |
| Uploads | 16 MB je Datei, 20 MB je Anfrage | Handyfotos zu Bautagesberichten |

**Dateirechte:** Apache läuft als www-data (33). Datenverzeichnisse gehören 33:33. Konsolenbefehle immer mit `docker exec -u www-data …` ausführen, sonst entstehen root-eigene Dateien (z. B. SQLite-`-wal`).

**Healthcheck:** `GET /health` (ohne Anmeldung, ohne Sitzung) prüft Datenbank, vollständige Migrationen und beschreibbare Datenverzeichnisse und antwortet nur mit Prüfnamen und ok/Fehler. Der Docker-`HEALTHCHECK` ruft ihn als HTTP-Anfrage im Container auf. Eine noch nicht eingerichtete Installation ist bis zum ersten `migrate` „unhealthy“; das ist gewollt.

**Startsperre:** Ohne Grundmigration oder mit ausstehenden Migrationen (neues Image auf älterem Datenstand) beantwortet Calight alle Seiten und APIs mit 503 und einer Wartungsseite. Migriert wird nie automatisch, sondern bewusst nach einer Sicherung (Abschnitt 7).

## 5. Ersteinrichtung der Produktion (leere Installation)

```bash
D=/srv/dev-disk-by-uuid-<UUID>/DOCKER
mkdir -p $D/APPDATA/calight/data $D/APPDATA/calight/backups $D/APPDATA/calight/secrets
chown 33:33 $D/APPDATA/calight/data $D/APPDATA/calight/backups
chmod 0750 $D/APPDATA/calight/data && chmod 0700 $D/APPDATA/calight/backups

# Eigener Produktionsschlüssel (nie den der Entwicklung übernehmen); wird nie überschrieben
test -e $D/APPDATA/calight/secrets/calight.key || sh -c "umask 077; openssl rand -base64 32 > $D/APPDATA/calight/secrets/calight.key"
chown root:33 $D/APPDATA/calight/secrets $D/APPDATA/calight/secrets/calight.key
chmod 0750 $D/APPDATA/calight/secrets && chmod 0440 $D/APPDATA/calight/secrets/calight.key
```

Dann im OMV-Compose-Plugin: neues Projekt **calight**, Inhalt von `deploy/compose.prod.yml` einfügen, `.env` aus `deploy/prod.env.example` (`CALIGHT_IMAGE`, `CALIGHT_APPDATA` anpassen), speichern, starten. Danach als root:

```bash
C="docker exec -u www-data -w /var/www/app calight"
$C php bin/console version          # z. B. „Calight 1.0.0“, offene Migrationen 0
$C php bin/console migrate          # neue Installation: keine Sicherung nötig
$C php bin/console storage:check
$C php bin/console secrets:status
$C php bin/console user:create admin "Administrator"
$C php bin/console db:verify
docker inspect --format '{{.State.Health.Status}}' calight      # healthy
```

## 6. Laufender Betrieb

- **Sicherungsplan** (zeitliche Steuerung ausschließlich in OMV; Calight hat keinen eigenen Scheduler und keine Cron-Einträge):

  | Zeit | Was | Aufbewahrung |
  |---|---|---|
  | täglich 02:00 | OMV-Aufgabe: `docker exec -u www-data -w /var/www/app calight php bin/console backup:create --reason=scheduled --keep=7` (konsistente Gesamtsicherung) | 7 tägliche Sicherungen lokal |
  | täglich 03:30 | OMV-BorgBackup auf eine zweite physische Platte: gesamtes `DOCKER/APPDATA` und `DOCKER/COMPOSE` | langfristig, über die Borg-Aufbewahrung |
  | wöchentlich | `backup:verify` der neuesten Sicherung (`docs/backup.md` Abschnitt 5) | – |

  - `APP_BACKUP_KEEP=7`. Update-Sicherungen (Anlass `vor-…`) zählen nicht mit und werden von `--keep` nie gelöscht, bis sie nach einem erfolgreichen Update freigegeben sind (Abschnitt 7).
  - Borg erfasst damit die Calight-Sicherungen, die Datenablage, den Produktionsschlüssel (`APPDATA/calight/secrets`) und die Compose-Konfiguration (`COMPOSE/calight/compose.yml`, `.env`). Calight hat keine eigene Borg-Anbindung.
  - Weil Schlüssel und Daten im selben Borg-Repository liegen, muss das Repository **verschlüsselt** sein (`repokey`/`keyfile`). Die Borg-Passphrase und ggf. die Borg-Schlüsseldatei getrennt vom Server aufbewahren.
  - Die Borg-Sicherung startet nach der Calight-Sicherung; sie erfasst damit immer eine abgeschlossene Gesamtsicherung, nie eine halb geschriebene Live-Datenbank als einzigen Stand.
- **Wiederherstellungsprobe** vierteljährlich und nach größeren Updates (`docs/backup.md` Abschnitt 9).
- **Protokoll:** `docker logs calight`.

## 7. Update

```bash
# Manjaro
sh deploy/export-release.sh v1.1.0
# OMV
sh $A/calight-build/1.1.0/deploy/build-image.sh
C="docker exec -u www-data -w /var/www/app calight"
# OMV-Compose-Plugin: in der .env CALIGHT_IMAGE=calight:1.1.0, Projekt neu starten (Wartungsseite bis migrate)
$C php bin/console version
$C php bin/console migrate          # sichert bei offenen Migrationen vorher automatisch (BAK-002)
$C php bin/console db:verify
$C php bin/console documents:verify
# erst nach erfolgreicher fachlicher Prüfung: Update-Sicherung zur regulären Aufbewahrung freigeben
$C php bin/console backup:list
$C php bin/console backup:release <calight-backup-…>
```

**Automatische Sicherung vor Migrationen (BAK-002):**
- `migrate` erstellt bei einer bestehenden Installation mit offenen Migrationen zuerst eine Gesamtsicherung mit Anlass `vor-migration` (Programmversion und letzter Migrationsstand im Manifest).
- Schlägt die Sicherung fehl, wird **nicht** migriert (Exitcode der Sicherung, Meldung „Es wurde NICHT migriert“).
- Keine Sicherung bei einer neuen Installation und wenn nichts offen ist („Keine offenen Migrationen“).
- Eine Sperre verhindert parallele `migrate`-Läufe (Exitcode 4). Die Sicherung nutzt die Schreibsperre der Gesamtsicherung, gleichzeitige Schreibzugriffe warten.
- Jede Migration läuft in einer eigenen Transaktion; eine fehlerhafte Migration wird zurückgerollt, die Wartungsseite bleibt aktiv.
- Die Update-Sicherung ist geschützt, bis sie mit `backup:release` freigegeben wird. Eine zusätzliche manuelle Sicherung vor dem Update ist nicht mehr nötig, aber möglich (`--reason=vor-update-1.1.0`, ebenfalls geschützt).

**Versionen (OPS-005):**
- Einzige Versionsquelle ist das Git-Tag (`v1.1.0` stabil, `v1.1.0-rc.1` Release Candidate). `export-release.sh` akzeptiert nur diese Formen, verlangt einen Abschnitt `## [1.1.0]` in `CHANGELOG.md` und schreibt `VERSION` und `CHANNEL` in `RELEASE`; daraus setzt `build-image.sh` `APP_VERSION` und die OCI-Labels.
- Exporte eines Commits erhalten `git-<sha>` (Probebuild), das Entwicklungsimage `dev`.
- Anzeige: Benutzermenü (Büro und mobil), `bin/console version`, Manifest jeder Sicherung, `backup:list`.
- Ablauf: `CHANGELOG.md` ergänzen und committen, Tag setzen, exportieren, bauen.

**Rückweg:**
- **Ohne neue Migration:** vorheriges Image in die `.env` eintragen und neu starten.
- **Fehlgeschlagene Migration:** Die betroffene Migration ist zurückgerollt, frühere Migrationen desselben Laufs bleiben angewendet. Altes Image eintragen und wie im nächsten Punkt aus der Sicherung `vor-migration` wiederherstellen.
- **Nach Migrationen:** Ältere Versionen lehnen neuere Datenbanken ab. Dann: altes Image eintragen, `data/` umbenennen (nicht löschen), leeres `data/` anlegen (33:33), `backup:restore` der Sicherung `vor-migration` (`docs/backup.md` Abschnitt 8). Diesen Ablauf deckt `MigrationUpdateTest` ab (fehlerhafte Migration, Rücksicherung in eine neue Installation, identische Tabelleninhalte).

**Update 1.0.0-rc.2 → 1.0.0-rc.3:**
- Keine Migration (`migrate` meldet nichts Offenes). Bereits archivierte PDFs werden unverändert ausgeliefert; neue Layoutregeln gelten für neu erzeugte Dokumente.
- `.env`: `CALIGHT_IMAGE=calight:1.0.0-rc.3`, Projekt neu starten; danach `version`, `db:verify`, `documents:verify`, `secrets:status` wie unten.

**Update 1.0.0-rc.1 → 1.0.0-rc.2:**
- rc.2 bringt die additive Migration **`0004_offer_handover_date`** (tatsächliches Abgabedatum von Angeboten, [migrations.md](migrations.md) Abschnitt 10): neue Spalte, neue Protokolltabelle, ein Trigger; keine Änderung bestehender Zeilen.
- `migrate` erstellt deshalb vor der Migration automatisch eine geschützte Gesamtsicherung (Anlass `vor-migration`, BAK-002). Eine zusätzliche manuelle Sicherung ist nicht nötig, aber möglich.
- Bestehende Angebote behalten ihr bisheriges Abgabedatum (Kalenderdatum der Festschreibung), bis es bewusst korrigiert wird. Neue Erinnerungseinstellungen gelten ohne Eintrag mit ihrem Standardwert „an“.

```bash
C="docker exec -u www-data -w /var/www/app calight"
# optional: $C php bin/console backup:create --reason=vor-update-1.0.0-rc.2
# .env: CALIGHT_IMAGE=calight:1.0.0-rc.2, Projekt neu starten (Wartungsseite, bis migrate gelaufen ist)
$C php bin/console version
$C php bin/console migrate            # erwartet: Sicherung vor-migration, dann 0004_offer_handover_date
$C php bin/console db:verify
$C php bin/console documents:verify   # Archivoriginale und Prüfsummen unverändert
$C php bin/console secrets:status
# nach erfolgreicher fachlicher Prüfung:
$C php bin/console backup:list
$C php bin/console backup:release <calight-backup-…>
```

- Schlüsselverzeichnis und ein eingebundenes CA-Zertifikat (z. B. `/run/secrets/calight/caddy-root.crt`, [carddav.md](carddav.md)) liegen außerhalb des Images und bleiben beim Imagewechsel unverändert; sie sind nicht Teil von `backup:create`.
- **Rückweg:** Mit der Sicherung `vor-migration` (Ablauf „Nach Migrationen“ unten): Image rc.1 eintragen, `data/` umbenennen (nicht löschen), leeres `data/` anlegen (33:33), `backup:restore` der Sicherung `vor-migration`. Seit dem Update erfasste Daten gehen dabei verloren; deshalb vor der fachlichen Freigabe nur prüfen, nicht produktiv weiterarbeiten.
- **Nur Imagewechsel ohne Wiederherstellung ist nicht zulässig** (lokal mit dem Code des Tags `v1.0.0-rc.1` geprüft): rc.1 startet zwar und arbeitet mit Angeboten weiter (Liste, Statuswechsel, Revision, Abgabe; korrigierte Abgabedaten bleiben gespeichert, rc.1 zeigt den Festschreibungszeitpunkt), aber `backup:create` bricht ab („Sicherung stammt aus einer neueren Programmversion, unbekannte Migrationen: 0004_offer_handover_date“) und `db:verify` endet mit Exitcode 1 (Warnung Migrationsstand). Die nächtliche Sicherung würde damit ausfallen.
- Ergänzend vor `0004` geprüft (lokal, Code des Tags `v1.0.0-rc.1` gegen einen mit rc.2 bearbeiteten Datenbestand ohne `0004`): Nummernänderungen, Nummerntausch über eine Zwischennummer, bestätigte Wiederverwendung und abgeschaltete Erinnerungen sind mit rc.1 lesbar; rc.1 vergibt automatisch ohne Kollision weiter, `db:verify` ohne Befund. Einschränkung: die manuelle Eingabe einer früher vergebenen Nummer bei der Rollenanlage endet in rc.1 mit einem technischen Fehler (HTTP 500) und wird vollständig zurückgerollt (vorbestehendes rc.1-Verhalten bei doppelten manuellen Nummern). Mit `0004` ist dieser Weg nur noch über die Wiederherstellung relevant.

Veröffentlichte Migrationen sind unveränderlich; jede Schemaänderung kommt als neue Migration.

## 8. Netz, HTTP und Firewall

- Port 85 (Produktion) und 8085 (Entwicklung) sind nur im LAN und über WireGuard erreichbar. **Keine** Portweiterleitung im Router, kein DynDNS-Eintrag auf diese Ports.
- WireGuard-Clients erreichen den NAS über die interne Adresse; dafür muss das WireGuard-Netz Zugriff auf das LAN bzw. die NAS-Adresse haben (AllowedIPs).
- Optional enger: in `.env` `CALIGHT_BIND` auf die LAN-Adresse des NAS setzen; die OMV-Firewall (Netzwerk → Firewall) kann Port 85 auf LAN- und WireGuard-Netz beschränken.
- **Grenzen von HTTP:** Bis HTTPS eingerichtet ist, laufen Passwörter und Sitzungscookies im LAN unverschlüsselt (über WireGuard ist der Tunnel verschlüsselt). `APP_SECURE_COOKIES` bleibt 0, sonst verwirft der Browser das Cookie. Kein HSTS. Die mobile PWA (Service Worker) arbeitet nur auf `localhost` oder unter HTTPS vollständig.

## 9. Spätere Anbindung über Caddy (ohne Umbau)

1. Caddy und `calight` in ein gemeinsames Docker-Netz bringen (`networks:` in beiden Compose-Projekten).
2. `ports` entfernen oder auf `CALIGHT_BIND=127.0.0.1` beschränken; Caddy spricht `calight:80` an.
3. `APP_SECURE_COOKIES=1`, sobald HTTPS aktiv ist.
4. `APP_TRUSTED_PROXIES` auf Adresse oder Netz von Caddy setzen; erst dann wertet die Anmeldedrosselung `X-Forwarded-For` aus.
5. Upload-Grenze im Proxy mindestens 20 MB (Caddy hat standardmäßig keine; OPS-011).
6. Bei eigenem Hostnamen für das mobile Frontend `APP_MOBILE_HOST` setzen.

Am Programm und an der Verzeichnisstruktur ist dafür nichts zu ändern.

## 10. Offene Punkte

- Einrichtung der OMV-Aufgaben (02:00 Calight, 03:30 Borg) bei der Produktionseinrichtung; Borg-Repository verschlüsselt.
- HTTPS über Caddy (Abschnitt 9).
- Ausnahmslos lokale Images: ein Verlust des Docker-Speichers erfordert einen Neubau aus dem Export bzw. Tag.
