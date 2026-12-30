# Umstellung der Entwicklungsinstanz auf `calight-dev`

> **Abgeschlossen am 30.12.2026.** Aktiv sind seither `APPDATA/calight-dev`, Container `calight-dev`, Image `calight:dev`, Port 8085, Arbeitsordner `/mnt/omv/DOCKER_DATA/calight-dev/`; verwaltet über die OMV-Compose-Oberfläche. Die Anleitung bleibt als Nachweis und für den Rückweg (Abschnitt 9) stehen.

Anleitung zur einmaligen Umstellung der bisherigen Entwicklungsinstanz (Compose-Projekt und Container `kalkulationssoftware`, Ordner `APPDATA/Kalkulationssoftware`) auf das Compose-Projekt `calight-dev`. Der Betreiber führt alle Schritte selbst aus. Daten, Git-Repository und Schlüssel bleiben erhalten; es wird nichts gelöscht, bis die neue Instanz abgenommen ist.

| | vorher | nachher |
|---|---|---|
| Compose-Projekt (OMV-Plugin) | `Kalkulationssoftware` | `calight-dev` |
| Container / Image | `kalkulationssoftware` / `kalkulationssoftware:latest` | `calight-dev` / `calight:dev` |
| Port | 8085 | 8085 |
| Daten + Git-Arbeitskopie (OMV) | `<DOCKER>/APPDATA/Kalkulationssoftware` | `<DOCKER>/APPDATA/calight-dev` |
| Arbeitsordner auf Manjaro (SMB) | `/mnt/omv/DOCKER_DATA/Kalkulationssoftware` | `/mnt/omv/DOCKER_DATA/calight-dev` |
| Schlüssel | `/srv/calight-secrets` | unverändert `/srv/calight-secrets` |
| Sitzungsname | `kalkulation_session` | `calight_dev` (einmal neu anmelden) |
| Vorlagenordner `templates/` | eingebunden | nicht mehr eingebunden, bleibt unberührt liegen |

Im Folgenden `D=/srv/dev-disk-by-uuid-<UUID>/DOCKER` (OMV, als root).

## 1. Prüfen und sichern

Manjaro, im bisherigen Arbeitsordner:

```bash
git status                 # sauber; sonst zuerst committen
git log --oneline -1       # Stand notieren
```

OMV:

```bash
K="docker exec -u www-data -w /var/www/app kalkulationssoftware"
$K php bin/console backup:create --reason=vor-umstellung-calight-dev
$K php bin/console backup:list            # Name notieren
$K php bin/console backup:verify /var/www/data/backups/full/<NAME>
$K php bin/console db:verify
$K php bin/console documents:verify
ls -la $D/APPDATA/Kalkulationssoftware    # app, database, offers, documents, templates, backups vorhanden
ls -la /srv/calight-secrets
```

Zusätzlich die Datei `$D/COMPOSE/Kalkulationssoftware/compose.yaml` und `.env` aufbewahren (sie bleiben ohnehin unverändert).

## 2. Alte Instanz stoppen

1. VS Code auf Manjaro schließen; keine Claude-Sitzung im Arbeitsordner offen lassen.
2. OMV-Compose-Plugin: Projekt **Kalkulationssoftware** → **Stop** (nicht „Down“ mit Volumes, nicht löschen).
3. Kontrolle: `docker ps -a --filter name=kalkulationssoftware` zeigt „Exited“.

## 3. Ordner umbenennen

```bash
test ! -e $D/APPDATA/calight-dev && mv $D/APPDATA/Kalkulationssoftware $D/APPDATA/calight-dev
ls -la $D/APPDATA/calight-dev
```

Die Git-Arbeitskopie wandert mit; sie enthält keine absoluten Pfade. Auf Manjaro heißt der Ordner danach `/mnt/omv/DOCKER_DATA/calight-dev`.

## 4. Arbeitsplatz auf Manjaro nachziehen

```bash
cd /mnt/omv/DOCKER_DATA/calight-dev && git status && git log --oneline -1     # gleicher Stand wie in Schritt 1
code /mnt/omv/DOCKER_DATA/calight-dev
```

- **VS Code:** neuen Ordner öffnen; eine gespeicherte `.code-workspace`-Datei oder „Zuletzt geöffnet“ zeigt noch auf den alten Pfad und wird ersetzt.
- **Claude-Gedächtnis:** Der Speicherort richtet sich nach dem Arbeitsordner. Vorhandene Notizen übernehmen (kopieren, alten Ordner erst später entfernen):
  ```bash
  cp -a ~/.claude/projects/-mnt-omv-DOCKER-DATA-Kalkulationssoftware/memory ~/.claude/projects/-mnt-omv-DOCKER-DATA-calight-dev/
  ```
  Falls der Zielordner noch nicht existiert, zuerst einmal Claude im neuen Ordner starten oder ihn mit `mkdir -p` anlegen.

## 5. Image `calight:dev` bauen

Voraussetzung: Der aktuelle Stand mit `docker/` und `deploy/build-image.sh` ist committed (ab Phase 5.9.5b).

```bash
sh $D/APPDATA/calight-dev/deploy/build-image.sh --dev $D/APPDATA/calight-dev
docker image ls calight
```

## 6. Neues Compose-Projekt anlegen

OMV-Compose-Plugin → **Dateien → Hinzufügen**:
- Name: **calight-dev**
- Datei: Inhalt von `deploy/compose.dev.yml`
- Umgebung (`.env`): aus `deploy/dev.env.example`:
  ```text
  CALIGHT_DEV_BASE=/srv/dev-disk-by-uuid-<UUID>/DOCKER/APPDATA/calight-dev
  CALIGHT_DEV_SECRETS=/srv/calight-secrets
  CALIGHT_DEV_PORT=8085
  ```
- Speichern, **Up**.

Fehlt ein eingebundenes Verzeichnis, bricht der Start mit „Pflicht-Mount fehlt“ bzw. einer Docker-Meldung ab; dann Pfade in der `.env` prüfen.

## 7. Prüfen

```bash
P="docker exec -u www-data -w /var/www/app calight-dev"
docker inspect --format '{{.State.Health.Status}}' calight-dev   # nach etwa 1 Minute: healthy
curl -s http://127.0.0.1:8085/health                             # {"status":"ok",…}
$P php bin/console storage:check
$P php bin/console secrets:status
$P php bin/console db:verify
$P php bin/console documents:verify
$P php bin/console backup:list            # Sicherung aus Schritt 1 sichtbar
docker exec -u www-data -w /var/www/app calight-dev sh bin/check.sh
```

Im Browser `http://<NAS>:8085`: anmelden, ein Angebot, eine Rechnung, ein archiviertes PDF und einen Anhang öffnen, eine Änderung im Quellcode auf Manjaro ist nach Neuladen sichtbar (Live-Mount). CardDAV-Abgleich prüfen, falls eingerichtet.

## 8. Abschluss (erst nach Abnahme)

- OMV-Compose-Plugin: Projekt **Kalkulationssoftware** löschen. Dabei werden nur Container und Compose-Eintrag entfernt; `APPDATA/calight-dev` bleibt unberührt.
- Optional später: `docker image rm kalkulationssoftware:latest`, alter Claude-Gedächtnisordner, alter Ordner `templates/` (nicht mehr benötigt).

## 9. Rückweg

Jederzeit vor Schritt 8 möglich, ohne Datenverlust:

1. OMV-Compose-Plugin: Projekt **calight-dev** stoppen.
2. `test ! -e $D/APPDATA/Kalkulationssoftware && mv $D/APPDATA/calight-dev $D/APPDATA/Kalkulationssoftware`
3. Projekt **Kalkulationssoftware** starten (altes Image und alte Compose-Datei unverändert).
4. Manjaro: wieder `/mnt/omv/DOCKER_DATA/Kalkulationssoftware` öffnen.

Hat die neue Instanz bereits Daten verändert, gelten diese Änderungen auch im alten Projekt (gleiche Dateien). Für einen Stand exakt vor der Umstellung dient die Sicherung aus Schritt 1 (`docs/backup.md` Abschnitt 8).
