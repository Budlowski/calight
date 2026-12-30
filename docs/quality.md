# Qualitätssicherung

Calight wird in zwei Umgebungen geprüft, die sich den Quellcode über eine SMB-Freigabe teilen:

| Umgebung | Vorhanden | Prüft |
|---|---|---|
| Entwicklungsrechner (Manjaro) | Git, PHP CLI 8.5 mit `sodium` und `gd`, Composer, `bun` | PHP-Syntax, vollständige PHP-Testsuite, Leerzeichenfehler, JavaScript-Syntax und -Tests, Shell-Skripte, Kontextprüfung des Release-Builds, JSON |
| OMV (Docker) | Container mit PHP 8.4, Composer | maßgebliche Abnahme: PHP-Erweiterungen, PHP-Syntax unter 8.4, `composer validate`, PHP-Tests |

Auf dem Entwicklungsrechner gibt es kein Docker, auf OMV kein Git. Es gibt keinen JavaScript-Bundler und keine zusätzlichen
Abhängigkeiten. `bun` dient nur als Laufzeit für Syntaxprüfung und Tests der unveränderten Assets.

## 1. Entwicklungsrechner

```sh
cd app && for f in $(git ls-files '*.php') bin/console; do php -l "$f" >/dev/null || echo "$f"; done
cd app && php tests/run.php          # Stand 30.12.2026: 551 Tests, 0 Fehler (PHP 8.5.13, SQLite 3.55)
composer check-platform-reqs          # in app/, einschließlich require-dev (ext-gd, ext-sodium)
sh tools/check-local.sh
```

**Strenger Testläufer:** `tests/run.php` fängt PHP-Warnungen, -Hinweise und Deprecations ab und lässt den gerade laufenden Test mit „Unerwartete PHP-Meldung(en)“ fehlschlagen, statt sie nur ins Protokoll zu schreiben. Mit `@` bewusst unterdrückte Meldungen zählen nicht. Absichtlich erzeugte Betriebsmeldungen über `error_log()` (z. B. „Calight: Archivierung … fehlgeschlagen“ in Fehlerfalltests) sind keine PHP-Warnungen und bleiben sichtbar.

Die PHP-Tests arbeiten ausschließlich mit temporären Datenbanken und Verzeichnissen unter `sys_get_temp_dir()` (lokal `/tmp`,
außerhalb der SMB-Freigabe); die Datenordner der Arbeitskopie (`database/`, `offers/`, `documents/`, `backups/`) werden weder
gelesen noch verändert. Lokal läuft PHP 8.5, im Image PHP 8.4: Code muss mit PHP 8.4 kompatibel bleiben (AGENTS.md
Abschnitt 9); maßgeblich für die Release-Abnahme ist der Container.

`tools/check-local.sh` prüft:

- `git diff --check` für den Arbeitsbaum und den gesamten eingecheckten Stand;
- die Syntax aller Dateien unter `app/public/assets/*.js` mit `bun build --no-bundle`, ohne Ausgabe;
- alle Tests unter `app/tests/js/*.test.js`;
- die Syntax der Shell-Skripte und mit `tools/test-build-image.sh` die Kontextprüfung von `deploy/build-image.sh`;
- `composer.json` und `composer.lock` auf gültiges JSON.

Es ändert keine Dateien.

**Composer-Plattformanforderungen:** `ext-sodium` und `ext-gd` stehen in `require-dev` (die Testsuite braucht sie) und unter
`suggest`. Im Betrieb sind sie optional: Ohne `sodium` ist nur CardDAV nicht nutzbar (`secrets:status` meldet `no_sodium`),
ohne `gd` werden Bilder nicht verarbeitet. Das Image enthält beide. `composer install --no-dev` im Image prüft sie bewusst nicht.

## 2. OMV

Im laufenden Entwicklungscontainer:

```sh
docker exec -u www-data -w /var/www/app kalkulationssoftware sh bin/check.sh
```

Nach der Umstellung ([dev-migration.md](dev-migration.md)) heißt der Container `calight-dev`. Release-Images enthalten keine Tests (`deploy/export-release.sh` lässt `app/tests` weg); geprüft wird deshalb immer in der Entwicklungsinstanz auf dem Commit, aus dem exportiert wird. Zusätzlich prüft `tools/check-local.sh` die Shell-Skripte unter `deploy/` und `docker/`.

Das Skript prüft:

- die Erweiterungen `pdo_sqlite`, `sqlite3`, `mbstring`, `iconv`, `gd` und `sodium`; es gibt außerdem die SQLite-Version aus;
- die Syntax aller PHP-Dateien und von `bin/console`;
- `composer validate --strict`;
- danach führt es `php tests/run.php` aus.

Die Tests arbeiten ausschließlich mit temporären Datenbanken und Verzeichnissen. Laufende Daten werden weder gelesen noch
verändert. Einzelner Testlauf wie bisher: `php tests/run.php`.

## 3. CI

`.github/workflows/quality.yml` führt nach einem Push dieselben Skripte aus. Zusätzlich prüft sie die drei Compose-Vorlagen unter `deploy/` mit `docker compose config`
und baut das Image. PHP läuft dort mit denselben Erweiterungen wie im Image, einschließlich `gd` und `sodium`. Die CI
ersetzt die Prüfung auf OMV nicht, solange nicht gepusht wird.

## 4. Reihenfolge vor einem Commit bzw. einer Abnahme

1. Manjaro: `php -l`, `php tests/run.php` und `sh tools/check-local.sh`.
2. OMV (Abnahme): `sh bin/check.sh` im Container.
3. Bei Änderungen an Migrationen zusätzlich die Schritte aus [migrations.md](migrations.md).
