# Qualitätssicherung

Calight wird in zwei Umgebungen geprüft, die sich den Quellcode über eine SMB-Freigabe teilen:

| Umgebung | Vorhanden | Prüft |
|---|---|---|
| Entwicklungsrechner (Manjaro) | Git, Quellcode, `bun` | Leerzeichenfehler, JavaScript-Syntax, JavaScript-Tests, Shell-Skripte, JSON |
| OMV (Docker) | Container mit PHP 8.4, Composer | PHP-Erweiterungen, PHP-Syntax (einschließlich `bin/console`), `composer validate`, PHP-Tests |

Auf dem Entwicklungsrechner gibt es kein PHP und kein Docker, auf OMV kein Git. Es gibt keinen JavaScript-Bundler und
keine zusätzlichen Abhängigkeiten. `bun` dient nur als Laufzeit für Syntaxprüfung und Tests der unveränderten Assets.

## 1. Entwicklungsrechner

```sh
sh tools/check-local.sh
```

Das Skript prüft:

- `git diff --check` für den Arbeitsbaum und den gesamten eingecheckten Stand;
- die Syntax aller Dateien unter `app/public/assets/*.js` mit `bun build --no-bundle`, ohne Ausgabe;
- alle Tests unter `app/tests/js/*.test.js`;
- die Syntax der Shell-Skripte;
- `composer.json` und `composer.lock` auf gültiges JSON.

Es ändert keine Dateien.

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

`.github/workflows/quality.yml` führt nach einem Push dieselben Skripte aus. Zusätzlich prüft sie `docker compose config`
und baut das Image. PHP läuft dort mit denselben Erweiterungen wie im Image, einschließlich `gd` und `sodium`. Die CI
ersetzt die Prüfung auf OMV nicht, solange nicht gepusht wird.

## 4. Reihenfolge vor einem Commit bzw. einer Abnahme

1. Manjaro: `sh tools/check-local.sh`.
2. OMV: `sh bin/check.sh` im Container.
3. Bei Änderungen an Migrationen zusätzlich die Schritte aus [migrations.md](migrations.md).
