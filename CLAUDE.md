# Claude Code – Einstieg in Calight

Vor jeder Entwicklungsaufgabe musst du [`AGENTS.md`](AGENTS.md) vollständig lesen und die dort dokumentierten fachlichen, technischen, Sicherheits-, Test- und Git-Regeln einhalten.

Berücksichtige bei Bedarf außerdem [`docs/README.md`](docs/README.md), [`docs/ROADMAP.md`](docs/ROADMAP.md) und die thematisch passenden Dokumente unter `docs/`. Prüfe Aussagen immer gegen den aktuellen Code, die Migrationen und Tests. Melde Widersprüche zwischen Implementierung und Dokumentation offen, statt sie stillschweigend umzudeuten.

Führe keine parallelen oder abweichenden Projektregeln, Berechnungsmodelle, Berechtigungsmodelle oder UI-Komponenten ein. Erweitere die vorhandene Calight-Architektur gezielt und respektiere bestehende Daten, Archive und uncommittierte Änderungen.

## Lokale Entwicklungsumgebung (Manjaro)

- PHP CLI 8.5 und Composer sind lokal installiert (`composer check-platform-reqs` erfüllt). PHP direkt über die Bash ausführen; keine JavaScript-basierten PHP-Ersatzparser verwenden.
- Syntaxprüfung: `php -l <Datei>` (auch `app/bin/console`).
- Vollständige Test-Suite eigenständig ausführen: `cd app && php tests/run.php`. Tests verwenden ausschließlich isolierte, temporäre Datenbanken und Verzeichnisse; keine produktiven Datenbanken, Datenverzeichnisse (`database/`, `offers/`, `documents/`, `backups/`) oder Konfigurationen verändern.
- Ohne die Erweiterung `sodium` schlagen lokal die CardDAV-/Schlüsseltests fehl („Die PHP-Erweiterung sodium fehlt“); das ist ein Umgebungsbefund, kein Codefehler. Maßgeblich bleibt zusätzlich die Prüfung im Container (`app/bin/check.sh`).
- Versionsunterschied beachten: lokal PHP 8.5, im Image `php:8.4.27-apache` (siehe `Dockerfile`). Keine Sprachmittel verwenden, die erst ab PHP 8.5 verfügbar sind; Deprecations unter 8.5 melden.
- Weitere Werkzeuge: Git, `bun` (JavaScript-Tests, `tools/check-local.sh`), `sqlite3`, `python3`. Kein Docker auf Manjaro; Docker/Compose nur auf OMV.
