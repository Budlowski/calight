# Produktionsbetrieb auf OMV

Dieses Dokument beschreibt die Produktionsinstanz von Calight. Sie läuft getrennt von der Entwicklungsinstanz.

- Die Entwicklungsinstanz (`kalkulationssoftware`, Port 8085) bleibt unverändert.
- Vorlagen im Repository: `deploy/compose.prod.yml`, `deploy/prod.env.example`, `deploy/build.sh`, `deploy/compose.restore-probe.yml`.

## 1. Grundsätze

| Thema | Entscheidung |
|---|---|
| Container | `calight` |
| Port | 85, erreichbar im LAN und über WireGuard; keine Portfreigabe am Router |
| Programmcode | vollständig im versionierten Image `calight:<Version>`; **kein** Bind-Mount des Quellcodes |
| Images | ausschließlich lokal gebaut (`deploy/build.sh`, `pull_policy: never`), nie überschrieben |
| Daten | genau drei Einbindungen: Daten, Sicherungen, Schlüssel (nur lesend) |
| Start | leerer Datenbestand |
| Betrieb | OMV, Docker Compose |
| Reverse Proxy | später Caddy (Abschnitt 7) |

Die Entwicklungsinstanz arbeitet anders: Sie bindet `app/` live ein, ihr Code stammt also nie aus dem Image. Produktion darf das nicht übernehmen. Sonst wäre die feste Version wirkungslos, und jede Bearbeitung im Arbeitsordner ginge sofort live.

## 2. Verzeichnisse auf dem Host

Die Struktur folgt der bestehenden OMV-Ordnung: `COMPOSE/<Name>` für die Konfiguration, `APPDATA/<Name>` für die Daten.

```text
/srv/dev-disk-by-uuid-ae80280b-9d9b-462e-8530-78a566de4a65/DOCKER/
├── COMPOSE/Calight/
│   ├── compose.yml            Kopie von deploy/compose.prod.yml
│   └── .env                   aus deploy/prod.env.example (keine Geheimnisse)
└── APPDATA/Calight/
    ├── data/                  → /var/www/data            33:33  0750
    │   ├── database/app.sqlite
    │   ├── documents/
    │   └── offers/
    ├── backups/               → /var/www/data/backups    33:33  0700
    └── secrets/               → /run/secrets/calight:ro  root:33 0750
        └── calight.key                                   root:33 0440
```

Erläuterungen:
- `CALIGHT_APPDATA` in der `.env` enthält den absoluten APPDATA-Pfad. COMPOSE und APPDATA sind getrennte Bäume, deshalb verwendet die Compose-Datei keine relativen Pfade.
- `database/`, `documents/` und `offers/` legt Calight beim ersten Start bzw. bei `migrate` selbst an.
- `backups/` wird zusätzlich in `/var/www/data/backups` eingebunden. Dadurch liegen die Sicherungen auf dem Host neben den Daten und nicht darin.
- **Schlüssel:** Er gehört root, Gruppe www-data (33), Rechte 0440, und wird nur lesend eingebunden. www-data kann ihn lesen, aber weder ändern noch löschen oder ersetzen. Calight lehnt eine Schlüsseldatei innerhalb der Datenverzeichnisse ab. `/run/secrets/calight` liegt außerhalb davon.
- Der Produktionsschlüssel ist ein eigener Schlüssel, nicht der der Entwicklungsinstanz. Eine Kopie wird zusätzlich offline aufbewahrt. Sie ist **nicht** Teil der Gesamtsicherung (`docs/backup.md` Abschnitt 7).
- Die externe Kopie von `APPDATA/Calight/backups` auf einen zweiten Datenträger richtet der Betreiber über OMV ein. Sie ist noch offen.

## 3. Image bauen

```bash
cd /srv/dev-disk-by-uuid-ae80280b-9d9b-462e-8530-78a566de4a65/DOCKER/APPDATA/Kalkulationssoftware
git status                    # muss sauber sein
git tag -a v1.0.0 -m "Calight 1.0.0"      # nur beim Veröffentlichen einer Version
deploy/build.sh               # → calight:1.0.0 (APP_VERSION und Git-Revision als Label)
docker image ls calight
```

`build.sh` bricht in drei Fällen ab:
- Der Arbeitsbaum ist nicht sauber.
- Der Stand trägt keinen Versions-Tag.
- Das Image `calight:<Version>` existiert bereits.

Eine veröffentlichte Version wird also nie überschrieben. Die Tests laufen gegen genau dieses Image: `docker run --rm -u www-data calight:1.0.0 php tests/run.php`.

## 4. Ersteinrichtung (leerer Datenbestand)

```bash
D=/srv/dev-disk-by-uuid-ae80280b-9d9b-462e-8530-78a566de4a65/DOCKER
mkdir -p $D/COMPOSE/Calight $D/APPDATA/Calight/data $D/APPDATA/Calight/backups $D/APPDATA/Calight/secrets
cp deploy/compose.prod.yml $D/COMPOSE/Calight/compose.yml
cp deploy/prod.env.example $D/COMPOSE/Calight/.env           # CALIGHT_IMAGE und CALIGHT_APPDATA prüfen
chown 33:33 $D/APPDATA/Calight/data $D/APPDATA/Calight/backups
chmod 0750 $D/APPDATA/Calight/data && chmod 0700 $D/APPDATA/Calight/backups

# Eigener Produktionsschlüssel (32 Byte, Base64), siehe docs/carddav.md
sh -c "umask 077; openssl rand -base64 32 > $D/APPDATA/Calight/secrets/calight.key"   # wie docs/carddav.md
chown root:33 $D/APPDATA/Calight/secrets $D/APPDATA/Calight/secrets/calight.key
chmod 0750 $D/APPDATA/Calight/secrets && chmod 0440 $D/APPDATA/Calight/secrets/calight.key

cd $D/COMPOSE/Calight
docker compose config >/dev/null && docker compose up -d
C="docker exec -u www-data -w /var/www/app calight"
$C php bin/console migrate
$C php bin/console storage:check
$C php bin/console secrets:status
$C php bin/console user:create admin "Administrator"
$C php bin/console db:verify
```

Die Datei wird nie überschrieben. Wer eine vorhandene Schlüsseldatei übernimmt, kopiert sie statt neu zu erzeugen.

## 5. Laufender Betrieb

- **Sicherung täglich** als geplante Aufgabe in OMV:
  `docker exec -u www-data -w /var/www/app calight php bin/console backup:create --reason=scheduled`
  `APP_BACKUP_KEEP=14` steht in der `.env`. Danach `backup:verify` wöchentlich, siehe `docs/backup.md` Abschnitte 5 und 6.
- **Außerhalb der Gesamtsicherung sichern:** `COMPOSE/Calight/compose.yml`, `.env` und die Schlüsseldatei.
- **Wiederherstellungsprobe:** vierteljährlich und nach größeren Updates mit `deploy/compose.restore-probe.yml`, siehe `docs/backup.md` Abschnitt 9.

## 6. Update

```bash
cd …/APPDATA/Kalkulationssoftware && git checkout v1.1.0 && deploy/build.sh
cd …/COMPOSE/Calight
C="docker exec -u www-data -w /var/www/app calight"
$C php bin/console backup:create --reason=vor-update-1.1.0
sed -i 's/^CALIGHT_IMAGE=.*/CALIGHT_IMAGE=calight:1.1.0/' .env
docker compose up -d
$C php bin/console migrate
$C php bin/console db:verify
$C php bin/console documents:verify
```

**Rückweg:**
- **Ohne neue Migration:** In `.env` das vorherige Image eintragen und `docker compose up -d` ausführen.
- **Nach Migrationen:** Ein bloßer Image-Wechsel reicht nicht, denn ältere Versionen lehnen neuere Datenbanken ab. Der Ablauf ist dann:
  1. altes Image eintragen;
  2. `data/` umbenennen und nicht löschen;
  3. leeres `data/` anlegen;
  4. `backup:restore` der Sicherung „vor-update“ ausführen (`docs/backup.md` Abschnitt 8).

Die mit 1.0.0 veröffentlichten Migrationen sind unveränderlich. Jede Änderung am Schema kommt als neue Migration.

## 7. Spätere Anbindung über Caddy

1. Caddy und `calight` in ein gemeinsames Docker-Netz bringen (`networks:` in beiden Compose-Dateien).
2. In `compose.yml` die Zeile `ports` entfernen oder auf `"127.0.0.1:85:80"` beschränken; Caddy spricht `calight:80` an.
3. `APP_SECURE_COOKIES=1` setzen, sobald HTTPS aktiv ist.
4. `APP_TRUSTED_PROXIES` auf Adresse oder Netz von Caddy setzen. Erst dann wertet die Anmeldedrosselung `X-Forwarded-For` aus.
5. Bei getrenntem Hostnamen für das mobile Frontend zusätzlich `APP_MOBILE_HOST` setzen.

Am Programm ist dafür nichts zu ändern.

## 8. Offene Punkte

- Zweite Sicherungskopie auf einen anderen Datenträger, eingerichtet über OMV durch den Betreiber.
- Bis Caddy eingebunden ist, laufen Sitzungscookies im LAN unverschlüsselt. Über WireGuard ist die Verbindung selbst verschlüsselt.
- Port 85 ist auf OMV frei (geprüft am 29.12.2026).
