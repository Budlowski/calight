# Claude Code – Einstieg in Calight

Vor jeder Entwicklungsaufgabe musst du [`AGENTS.md`](AGENTS.md) vollständig lesen und die dort dokumentierten fachlichen, technischen, Sicherheits-, Test- und Git-Regeln einhalten.

Berücksichtige bei Bedarf außerdem [`docs/README.md`](docs/README.md), [`docs/ROADMAP.md`](docs/ROADMAP.md) und die thematisch passenden Dokumente unter `docs/`. Prüfe Aussagen immer gegen den aktuellen Code, die Migrationen und Tests. Melde Widersprüche zwischen Implementierung und Dokumentation offen, statt sie stillschweigend umzudeuten.

Führe keine parallelen oder abweichenden Projektregeln, Berechnungsmodelle, Berechtigungsmodelle oder UI-Komponenten ein. Erweitere die vorhandene Calight-Architektur gezielt und respektiere bestehende Daten, Archive und uncommittierte Änderungen.

## Lokale Entwicklungsumgebung (Manjaro)

Übereinstimmend mit `AGENTS.md` Abschnitt 9 und `docs/quality.md`:

- PHP CLI 8.5 (mit `sodium` und `gd`) und Composer sind lokal installiert; `composer check-platform-reqs` ist erfüllt. PHP direkt über die Bash ausführen; keine JavaScript-basierten PHP-Ersatzparser verwenden.
- Syntaxprüfung mit `php -l` (auch `app/bin/console`).
- Nach relevanten Änderungen die vollständige Testsuite eigenständig ausführen: `cd app && php tests/run.php`, dazu `sh tools/check-local.sh`. Stand 30.12.2026: 568 Tests, 0 Fehler. Der Testläufer wertet unerwartete PHP-Warnungen, -Hinweise und Deprecations als Fehlschlag.
- Ausschließlich isolierte temporäre Testdaten (`sys_get_temp_dir()`, lokal `/tmp`). Keine bestehenden Anwendungsdaten, Datenbanken, Sicherungen, Schlüssel oder Konfigurationen verändern.
- Keine eigenständigen Systeminstallationen (Pakete, PHP-Erweiterungen); fehlende Werkzeuge melden.
- PHP-8.4-Kompatibilität sicherstellen: Das Image nutzt `php:8.4.27-apache` (`Dockerfile`). Keine erst ab PHP 8.5 verfügbaren Sprachmittel ohne Laufzeitprüfung.
- Der Docker-Container (`app/bin/check.sh` auf OMV) bleibt der maßgebliche Prüfstand für die Release-Abnahme.
- Weitere Werkzeuge: Git, `bun`, `sqlite3`, `python3`. Kein Docker auf Manjaro; Docker/Compose nur auf OMV.
