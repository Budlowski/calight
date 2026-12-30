# Calight

**Open-Source-Software für Angebots- und Auftragsabwicklung im Handwerk und Dienstleistungsbereich.**

Calight ist eine schlanke, selbst gehostete Webanwendung zur Erstellung, Kalkulation und Verwaltung von Angeboten. Sie richtet sich an Handwerksbetriebe, Einzelunternehmer und Dienstleister, die ihre Leistungen transparent und nachvollziehbar kalkulieren möchten.

Der Fokus liegt auf einer übersichtlichen Bedienung, detaillierter Kalkulation und möglichst geringer technischer Komplexität.

> **Status:** Calight steht vor der ersten produktiven Version 1.0.0. Der Release Candidate `1.0.0-rc.1` dient der Praxisabnahme in einer getrennten, leeren Instanz; bis 1.0.0 folgen nur noch Fehlerbehebungen. Die installierte Version zeigen das Benutzermenü und `php bin/console version`; Änderungen stehen im [CHANGELOG](../CHANGELOG.md).

## Funktionen

### Angebotsverwaltung
- Angebote mit beliebig verschachtelten Titeln und Positionen
- Normal-, Bedarfs-, Alternativ- und Textpositionen
- Angebotsnummern und Angebotsstatus
- Angebotsprüfung vor der Abgabe
- Revisionen und Nachträge; Empfängerwechsel bei regulären Entwürfen
- Interne Positionsvermerke (nur im internen Kalkulationsdruck)
- Unveränderliche Archivierung abgegebener Angebote
- PDF-Ausgabe und JSON-Import/-Export

### Kalkulation
- Kalkulation von Material, Lohn, Fremdleistungen und sonstigen Kosten
- Einkaufspreise, Aufschläge und Verkaufspreise
- Manuelle Verkaufspreise bei weiterhin nachvollziehbarer Kalkulation
- Artikel- und Positionsstamm
- Wiederverwendbare Kalkulationsbausteine
- Interne Kalkulationsübersicht und detaillierte Kalkulations-PDF

### Übersicht
- Persönliche Startseite: Begrüßung mit Zusammenfassung, Kennzahlen (verlinkt auf gleich gefilterte Listen), gruppierter Handlungsbedarf, offene Vorgänge aller Module, eigene Arbeitswoche und zuletzt geänderte Vorgänge
- Inhalte nach Rolle und aktiven Modulen; Monteure sehen keine verkaufsseitigen Werte

### Stammdaten
- Kontaktverwaltung mit Kunden- und Lieferantenrollen (vCard-basiert, lokale Kontaktbücher, optional CardDAV)
- Ansprechpartner als eigenständige Kontakte, objektbezogene Ansprechpartner
- Objektverwaltung (kundenunabhängige Gebäude, Standorte, Anlagen und Bauvorhaben)
- Artikel- und Positionsstamm
- Lohnkostengruppen

Die Objektzuordnung von Angeboten und Aufträgen ist optional. Objekte gehören keinem Kunden; der Kundenbezug entsteht über Angebote und Aufträge (Migration `0055`).

## Auftragsabwicklung

Langfristig soll Calight nicht nur Angebote kalkulieren, sondern auch deren anschließende Ausführung und wirtschaftliche Auswertung begleiten.

Dabei werden zwei grundlegende Abläufe unterstützt:

- **Angebotsarbeiten:** Angebot → Auftrag → Aufmaß → Abrechnung
- **Regiearbeiten:** Direkter Auftrag → Rapport → Abrechnung

Tagesberichte dienen der internen Dokumentation und Ist-Kostenerfassung. Die geplante Nachkalkulation (Phase 6) stellt kalkulierte beziehungsweise abrechenbare Leistungen den tatsächlich entstandenen Kosten gegenüber.

Bereits umgesetzt:

- Aufträge aus Angeboten und direkte Regieaufträge, Nachträge, Mitarbeiterzuordnung und Statusregeln
- Aufmaße, Rapporte (mit digitaler Kundenbestätigung) und Tagesberichte, jeweils mit PDF
- Zeiterfassung mit Freigabe, Reisezeiten, Kilometern und Auslagen; allgemeine Kostenstellen
- Bestellungen als Vorgang (Auftragsbestätigung, Lieferung, Rechnung, Zahlung) und Materialanforderungen
- Zentrale Dokumentenübersicht und mobiles Monteurs-Frontend unter `/mobile/`

### Geplanter Geschäftsprozess

```mermaid
flowchart TD
    K["Kunde"]
    P["Objekt (optional, kundenunabhängig)"]
    A["Angebot"]
    AU["Auftrag"]
    BT["Tagesbericht"]
    AM["Aufmaß"]
    RP["Rapport"]
    RE["Rechnung (extern)"]
    NK["Nachkalkulation"]

    K --> A
    P --> A

    K -->|"Direkter Regieauftrag"| AU
    P -->|"Direkter Regieauftrag"| AU
    A --> AU

    AU --> BT
    AU --> AM
    AU --> RP

    AU -->|"Nachtrag"| NA["Nachtragsangebot"]
    NA --> AU

    AM --> RE
    RP --> RE

    BT -->|"Ist-Zeiten und Ist-Kosten"| NK
    AU -->|"Soll-Kalkulation"| NK
    RE -->|"Erlöse"| NK

    classDef main fill:#e3effa,stroke:#608bb2,color:#193d5c
    classDef docs fill:#e6f2e8,stroke:#76a17a,color:#24532b
    classDef result fill:#fff0d8,stroke:#bd9855,color:#654917

    class K,P,A,AU main
    class BT,AM,RP,NA docs
    class RE,NK result
```

Objekte sind dabei ein optionaler, kundenunabhängiger Bezugspunkt für Angebote und Aufträge auch verschiedener Kunden. Einfache Angebote und Regieaufträge sind auch ohne Objekt möglich.

Aufmaße und Rapporte sind eigenständige Leistungsnachweise. Tagesberichte sind davon unabhängig und dokumentieren die tatsächliche Ausführung.

## Roadmap

Überblick über umgesetzte und geplante Phasen (Stand 20.12.2026).

| Phase | Funktionen | Status |
|---|---|---|
| 0 | Technische Grundlagen, Anmeldung, Datenbankmigrationen | Abgeschlossen |
| 1 | Stammdaten, Artikel- und Positionsstamm | Abgeschlossen |
| 2.1–2.3 | Angebotseditor, Kalkulation, PDF und JSON | Abgeschlossen |
| 2.4 | Angebotsabgabe, Prüfung, Archivierung und Statusverwaltung | Implementiert |
| 2.5 | Angebotsrevisionen und Nachträge | Implementiert |
| 3.1 | Auftragsverwaltung, optionale Objekte (seit `0055` kundenunabhängig), direkte Regieaufträge, Rollen und Bearbeitungssperren | Implementiert |
| 3.2 | Tagesberichte mit Zeiterfassung, Materialanforderungen, Fotos und Anhängen; einheitliche Listen mit Pagination und URL-Status | Implementiert |
| 3.3 | Aufmaße für Angebotsarbeiten (Teilaufmaße, Fortschritt, Korrekturen) | Implementiert |
| 3.4 | Rapporte für Regiearbeiten (Leistungsnachweis, kaufmännische Bearbeitung, vorbereitete Kundenbestätigung) | Implementiert |
| 3.2.3 | PDF-Ausgabe für Rapporte, Aufmaße und Tagesberichte, digitale Kundenunterschrift, Rücklauf und Dokumentenarchiv | Implementiert; externe Ablage und E-Mail-Versand geplant |
| 3.4.1 | Bestellungen: interne Bestellungen mit Bestell-PDF, extern erfasste Bestellungen, Liefer- und Zahlungsstatus, Lieferantenrechnungen, Ist-Kosten und Kostenverteilung auf Aufträge | Implementiert; E-Mail-Versand geplant |
| 3.4.1.1 | Bestellungen als Vorgang: Auftragsbestätigungen, Lieferungen/Rücksendungen, Rechnungen/Gutschriften/Stornos, Zahlungen, Lieferantenanschrift | Implementiert |
| 3.4.2 | Zentrale Dokumentenübersicht und geschäftsbezogene Anhänge | Implementiert |
| 3.4.3 | Zeiterfassung mit Freigabe, Reisezeiten, Kilometern und Auslagen; Kostenstellen | Implementiert |
| 3.4.4 | Mobiles Monteurs-Frontend (Zeiterfassung, Berichte, Rapporte, Aufmaße, Materialbedarf) | Implementiert |
| 3.5 / 3.6 | Nachkalkulation / Abrechnungstracking | In Phase 6 bzw. 5 überführt |
| 3.7 | Lieferscheine mit PDF-Ausgabe | Geplant |
| 4.1 | Einheitliche Kontaktverwaltung: vCard-basierte Kontakte, lokale Kontaktbücher, Kunden- und Lieferantenrollen (Basissystem) | Implementiert |
| 4.2 | Kontaktoberfläche mit Ansprechpartnern als eigenständigen Kontakten | Implementiert |
| 4.3 | Einheitliche Kontaktauswahl in Geschäftsvorgängen | Implementiert |
| 4.4 | Optionales Modul „CardDAV-Anbindung“: externe Kontaktbücher synchronisieren und bearbeiten | Implementiert (Verbindungen, Einbinden, Abgleich, Schreiben mit ETags); offen: Verschieben zwischen externen Büchern |
| 4.4.4 | Abschluss Kontaktverwaltung (ohne Dublettenverwaltung/Zusammenführen) | Implementiert (`0062`) |
| 4.5 | Konsolidierung der bisherigen Kunden- und Lieferantenverwaltung | Implementiert |
| 4.6 | Objektbezogene Ansprechpartner (Eigentümer, Betreiber, Hausmeister …) | Implementiert |
| – | Persönliche Übersicht (Dashboard) und projektweites Designsystem „Werkbank“ | Implementiert |
| 5.0–5.9 | Abrechnungsmanagement: Abrechnungsvorbereitung, externe Rechnungen aus beliebiger Buchhaltungssoftware, Korrekturen, Teil-/Abschlags-/Schlussrechnungen, kaufmännischer Abschluss (keine Rechnungsstellung) | 5.1–5.8.2 implementiert ([BILLING_CONCEPT.md](BILLING_CONCEPT.md)); 5.9 Release-Audit und Qualitätssicherung für 1.0.0 läuft ([ROADMAP.md](ROADMAP.md)) |
| 6 | Nachkalkulation und Wirtschaftlichkeit | Geplant |
| 7.1–7.2 | Einsatzplanung und optionale CalDAV-Anbindung | Geplant |
| 8.1–8.2 | Erweiterte Dokumentablage und optionales Kundenportal | Geplant |
| 9.1–9.2 | Optionale Schnittstellen zu Buchhaltungssoftware und E-Mail-Versand | Geplant |

Die Reihenfolge und der Funktionsumfang können sich während der Entwicklung ändern.

Weitere technische und fachliche Details sind in [ROADMAP.md](ROADMAP.md) dokumentiert.

## Keine Buchhaltungssoftware

Calight konzentriert sich auf Kalkulation, Angebotserstellung und perspektivisch die Auftragsabwicklung.

Die Software soll bestehende Rechnungs- und Buchhaltungsprogramme (z. B. Lexware Office, sevdesk) ergänzen, nicht ersetzen, und funktioniert unabhängig davon, welches Programm verwendet wird.

Rechnungen werden weiterhin extern erstellt. Seit Phase 5.2 lassen sich Rechnungsnummern, Belegdaten, Beträge und Rechnungs-PDFs je Auftrag erfassen und Abrechnungen vorbereiten.

## Technik

| Bereich | Technologie |
|---|---|
| Backend | PHP |
| Webserver | Apache |
| Datenbank | SQLite |
| Frontend | HTML, CSS, Vanilla JavaScript |
| PDF-Erzeugung | Projekteigene PDF-Infrastruktur (`SimplePdf`) |
| Angebotsdaten | JSON |
| Bereitstellung | Docker / Self-Hosting |
| Lizenz | AGPL-3.0 |

Calight setzt bewusst auf einen einfachen, wartbaren Technologie-Stack ohne umfangreiche Frontend-Frameworks oder Microservice-Architektur.

Die Anwendung ist für den eigenständigen Betrieb auf einem Server oder NAS konzipiert. Eine externe Cloud ist nicht erforderlich.

### Voraussetzungen

- Docker mit Docker Compose oder PHP 8.4 mit Apache
- PHP-Erweiterungen `fileinfo`, `iconv`, `json`, `mbstring`, `PDO` und `pdo_sqlite`; empfohlen `gd` (Bilder in Kontakten und PDFs), `sodium` und `curl` (CardDAV) – im Docker-Image enthalten
- Für Fotos und Anhänge zu Tagesberichten `upload_max_filesize` mindestens 16M und `post_max_size` mindestens 20M (im Docker-Image voreingestellt)
- Composer 2 für eine Installation ohne Docker
- Schreibbarer, dauerhaft gesicherter Datenpfad für SQLite, Angebots-JSON, Dokumente und Vorlagen

Calight verwendet derzeit **nicht mPDF**, sondern die im Projekt enthaltene PDF-Implementierung `SimplePdf`. `iconv` ist für Dateinamen und PDF-Texte zwingend erforderlich.

### Installation mit Docker

Vorlagen liegen unter `deploy/` (Compose-Projekte `calight-dev`, `calight`, `calight-restore` mit `.env`-Beispielen); Image-Bau, Ersteinrichtung und Betrieb beschreibt [production.md](production.md). Kurzform für eine neue Installation:

```bash
sh deploy/export-release.sh v1.0.0              # Manjaro: Build-Kontext exportieren
sh <Kontext>/deploy/build-image.sh               # OMV: Image calight:1.0.0 bauen
# Compose-Projekt „calight“ aus deploy/compose.prod.yml und deploy/prod.env.example anlegen und starten, dann:
docker exec -u www-data -w /var/www/app calight php bin/console migrate
docker exec -u www-data -w /var/www/app calight php bin/console user:create admin "Administrator"
```

Vor Updates und täglich per OMV-Zeitplan erstellt `php bin/console backup:create` eine geprüfte Gesamtsicherung; Prüfung, Wiederherstellung und Aufbewahrung beschreibt [backup.md](backup.md). Den Produktionsbetrieb (versioniertes Image, Container `calight`, Port 85, Verzeichnisse unter OMV `COMPOSE`/`APPDATA`, zweistufiger Release-Build, Healthcheck `/health`) beschreibt [production.md](production.md), die abgeschlossene Umstellung der Entwicklungsinstanz auf `calight-dev` (Container `calight-dev`, Port 8085, Image `calight:dev`, Verwaltung über die OMV-Compose-Oberfläche) [dev-migration.md](dev-migration.md). Wer stattdessen ein Host-Verzeichnis einbindet, muss es **außerhalb des Projektordners** anlegen; Aufbau, Prüfung (`php bin/console storage:check`) und Umzug beschreibt [storage.md](storage.md). Regeln für eine einheitliche Oberfläche stehen in [ui-guidelines.md](ui-guidelines.md). Die optionale CardDAV-Anbindung (Schlüsseldatei, Compose-Ergänzung, erste Verbindung mit Radicale) (einschließlich erstem Abgleich und optionalem Zeitplan `contacts:sync`) beschreibt [carddav.md](carddav.md).

Für den Betrieb hinter HTTPS muss `APP_SECURE_COOKIES=1` in der `.env` des Compose-Projekts gesetzt werden. Dort wird auch der Host-Port über `CALIGHT_PORT` festgelegt. Zugangsdaten gehören nicht in Compose-Dateien oder das Git-Repository.

Das mobile Monteurs-Frontend ist unter `/mobile/` erreichbar und lässt sich als App installieren (PWA; der Service Worker setzt HTTPS voraus). Optional kann es über einen eigenen Hostnamen angeboten werden: `APP_MOBILE_HOST=m.calight.example.de` in der `.env` setzen und den Hostnamen im Reverse Proxy auf dieselbe Calight-Instanz leiten. Auf diesem Host führt der Einstieg nach der Anmeldung immer zur mobilen Oberfläche; Rechte und Daten bleiben identisch. Die Sitzung gilt je Hostname, eine erneute Anmeldung ist dort also nötig.

### Updates und Migrationen

Seit der Konsolidierung vor 1.0.0 gibt es die eingefrorene Grundmigration `0001_initial` und reguläre Folgemigrationen (`0002_cleanup`, `0003_time_entries_dst`). Neue Installationen führen nur `migrate` aus. Bei einer bestehenden Installation mit offenen Migrationen erstellt `migrate` vorher automatisch eine geschützte Gesamtsicherung und migriert nicht, wenn sie fehlschlägt; Update, Freigabe der Sicherung (`backup:release`) und Rückweg beschreibt [production.md](production.md) Abschnitt 7. Bestehende Entwicklungsdatenbanken mit den früheren Migrationen 0001–0085 werden einmalig mit `db:adopt-baseline` übernommen; die früheren Update-Anleitungen für einzelne Entwicklungsphasen (Kontaktumstellung 4.1, Kontaktfotos 4.2) sind damit entfallen. Ablauf, Nachweis und Rückweg: [migrations.md](migrations.md).

### Installation ohne Docker

Der Document-Root des Webservers muss auf `app/public` zeigen. Anschließend:

```bash
cd app
composer install --no-dev --classmap-authoritative
export APP_DATABASE_PATH=/absoluter/pfad/database/app.sqlite
export APP_OFFERS_PATH=/absoluter/pfad/offers
export APP_DOCUMENTS_PATH=/absoluter/pfad/documents
export APP_BACKUPS_PATH=/absoluter/pfad/backups
php bin/console migrate
php bin/console user:create admin "Administrator"
```

Optional kann beim Anlegen eines Kontos eine feste Rolle angegeben werden:

```bash
php bin/console user:create buero "Büro" office
php bin/console user:create monteur "Monteur" technician
```

Die Rollen `admin`, `office` und `technician` verwenden feste Berechtigungsgruppen. Nach der Ersteinrichtung verwalten Administratoren alle weiteren Benutzerkonten über **Einstellungen → Benutzerkonten** (Anlegen, Rolle, Aktivstatus, Passwort zurücksetzen, Mitarbeiterzuordnung); Mitarbeiter mit eigenem Konto können auch direkt unter **Stammdaten → Mitarbeiter** angelegt werden. Die Kommandozeile ist dafür nicht mehr nötig.

Alle konfigurierten Verzeichnisse müssen für den Webserver-Benutzer schreibbar sein. Im produktiven Betrieb sind HTTPS, sichere Cookies, regelmäßige Backups und restriktive Dateiberechtigungen erforderlich.

### Tests

Die Tests verwenden ausschließlich temporäre, isolierte SQLite-Datenbanken und verändern weder die konfigurierte Produktivdatenbank noch bestehende Angebotsdateien.

```bash
cd app
composer install
composer validate --strict
composer test
```

PHP-Syntax und JavaScript-Syntax können zusätzlich geprüft werden:

```bash
find app -path app/vendor -prune -o -name '*.php' -print0 | xargs -0 -n1 php -l
sh tools/check-local.sh   # Git-Prüfungen, JavaScript-Syntax und -Tests mit bun
```

Dieselben Prüfungen laufen über den GitHub-Actions-Workflow `Quality`.

In einer laufenden Docker-Installation (Container `calight-dev`) lassen sich die Tests ohne Eingriff in die Produktivdaten so ausführen:

```bash
docker exec -u www-data -w /var/www/app calight-dev php tests/run.php
```

Vollständige Prüfung einschließlich PHP-Erweiterungen, PHP-Syntax und Composer: `sh bin/check.sh` im Container; auf dem Entwicklungsrechner `sh tools/check-local.sh` (Git und JavaScript). Aufteilung und CI: [quality.md](quality.md).

## Entwicklung

Calight ist ein **Vibe-Coding-Projekt**, das überwiegend mithilfe von OpenAI Codex und GPT-5.6 entwickelt wird.

Die fachliche Konzeption basiert auf praktischen Anforderungen aus dem Elektrohandwerk und der Gebäudeautomation.

Ziel ist eine möglichst unkomplizierte Anwendung, die typische Abläufe kleiner Handwerksbetriebe abbildet, ohne den Funktionsumfang einer vollständigen ERP-Software anzustreben.

Beiträge, Fehlermeldungen und Verbesserungsvorschläge sind willkommen.

## Lizenz

Calight ist freie Open-Source-Software unter der **GNU Affero General Public License v3.0 (AGPL-3.0)**.

Die Software darf auch kommerziell kostenlos genutzt, verändert und weitergegeben werden. Dabei gelten die Bedingungen der AGPL-3.0.

Siehe [LICENSE](LICENSE).

## Screenshots

Alle Daten sind fiktive Demodaten. Weitere Ansichten unter [`images/`](images/).

### Übersicht – Dashboard

![Calight Übersicht – Dashboard](images/01-uebersicht-dashboard.png)

### Übersicht – offene Vorgänge und zuletzt geändert

![Calight Übersicht – offene Vorgänge und zuletzt geändert](images/02-uebersicht-offene-vorgaenge.png)

### Angebote

![Calight Angebote](images/08-angebote-liste.png)

### Angebot mit Titeln und Positionen

![Calight Angebot mit Titeln und Positionen](images/28-angebot-detail.png)

### Angebot – Kalkulationsübersicht

![Calight Angebot – Kalkulationsübersicht](images/29-angebot-kalkulationsuebersicht.png)

### Auftrag – Übersicht und Handlungsbedarf

![Calight Auftrag – Übersicht und Handlungsbedarf](images/30-auftrag-uebersicht.png)

### Auftrag – Abrechnung

![Calight Auftrag – Abrechnung](images/33-auftrag-abrechnung.png)

### Aufmaß

![Calight Aufmaß](images/34-aufmass-detail.png)

### Abrechnungen

![Calight Abrechnungen](images/12-abrechnungen-liste.png)

### Zeiterfassung – Monatsansicht

![Calight Zeiterfassung – Monatsansicht](images/14-zeiterfassung-monat.png)
