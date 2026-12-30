# AGENTS.md – Verbindliche Arbeitsgrundlage für Calight

Diese Datei gilt für das gesamte Repository. Sie richtet sich modellunabhängig an Codex, Claude Code und andere Entwicklungsagenten. Lies sie vor jeder Entwicklungsaufgabe vollständig. Ergänzende Anweisungen in tiefer liegenden `AGENTS.md`-Dateien gelten nur für deren Verzeichnis; derzeit existieren keine solchen Ergänzungen.

Die Schlüsselwörter **MUSS**, **DARF NICHT**, **SOLL** und **SOLLTE** kennzeichnen verbindliche Regeln beziehungsweise begründete Empfehlungen. Bei Widersprüchen haben explizite aktuelle Benutzeranforderungen Vorrang. Fachliche Widersprüche zwischen Auftrag, Code und Dokumentation sind offenzulegen, nicht stillschweigend umzudeuten.

## 1. Projekt in Kürze

Calight ist eine schlanke, selbst gehostete Open-Source-Anwendung für Handwerksbetriebe und Dienstleister. Der Schwerpunkt liegt auf:

- Artikel- und Positionsstammdaten;
- nachvollziehbarer Angebotskalkulation;
- Kunden, optionalen kundenunabhängigen Objekten, Angeboten, Revisionen und Aufträgen;
- unveränderlichen abgegebenen Dokumentständen;
- Nachträgen, Mitarbeitern, Tagesberichten und Ist-Zeiten;
- einer schrittweisen Erweiterung zur Ausführungsdokumentation und Nachkalkulation.

Calight ist **keine Buchhaltungs- oder Fakturasoftware**. Standard bleibt: Rechnungen und Buchhaltung in externer Buchhaltungssoftware (z. B. Lexware Office, sevdesk) oder manuell erstellt; Calight referenziert externe Rechnungsnummern und Abrechnungsstände. Seit Phase 5.7.3 kann Calight optional (Modul `invoicing`, standardmäßig aus) zu einer vorbereiteten Abrechnung eine eigene Rechnung als PDF erstellen – ohne zweite Abrechnungslogik, ohne E-Rechnung/XRechnung/ZUGFeRD, Buchhaltung, Zahlungs- oder Mahnwesen (`docs/BILLING_MEASUREMENT_CONCEPT.md` Abschnitt 27). Calight baut keine Buchhaltungssoftware nach.

**Architekturentscheidung (verbindlich für Phase 5 und alle späteren Phasen):** Calight ist vollständig unabhängig von der verwendeten Buchhaltungssoftware. Herstellerspezifische Benennungen sind in Oberfläche, Datenbank, Diensten, API/JSON, Meldungen, Tests und Dokumentation verboten (Ausnahme: Beispiele in der Dokumentation). Begriffe: Externe Belegnummer, Rechnungsnummer, Belegdatum, Rechnungsbetrag, Rechnung erfassen, Externer Buchhaltungsbeleg, Rechnungs-PDF, Buchhaltungssoftware; technisch `external_number`, `external_date`, `external_net_total`, `external_gross_total`, `external_reference`, `external_system`. Die interne Abrechnungsnummer bleibt unabhängig. Keine Herstellerabhängigkeit; künftige Schnittstellen nur austauschbar über das Modul `accounting` (`docs/BILLING_CONCEPT.md` Abschnitt 1.3).

### Projektphilosophie

- Self-Hosting ohne Cloudzwang oder externe Laufzeitdienste.
- Der reguläre Betrieb muss ohne Internetverbindung möglich sein. Lokale Assets statt CDN verwenden.
- Einfache Installation und Wartung, primär mit Docker.
- Verständlicher, modularer und langfristig wartbarer Code.
- Möglichst wenige Abhängigkeiten; keine unnötigen Frameworks oder Abstraktionsschichten.
- Professionelle, kompakte und konsistente Bedienung auf Desktop, Tablet und Smartphone.
- Mehrbenutzerbetrieb mit serverseitigen Rechten, Datenintegrität und nachvollziehbaren Änderungen.
- Bestehende Installationen, JSON-Dokumente und Archive langfristig kompatibel halten.
- Overengineering vermeiden. Die kleinste robuste, fachlich richtige Lösung ist vorzuziehen.

## 2. Verlässliche Informationsquellen

Vor einer Änderung sind die betroffenen Implementierungen und Dokumente zu lesen. Frühere Chats stehen neuen Agenten möglicherweise nicht zur Verfügung und sind keine verlässliche Repository-Quelle.

| Quelle | Aufgabe und Verbindlichkeit |
|---|---|
| `AGENTS.md` | Verbindliche Arbeits-, Architektur-, Sicherheits- und Qualitätsregeln für Entwicklungsagenten. |
| `CLAUDE.md` | Kurzer Einstieg für Claude Code; verweist auf diese Datei und ersetzt sie nicht. |
| `docs/README.md` | Öffentliche Projektbeschreibung, Installation, Betrieb und allgemeiner Einstieg. Im Repository gibt es derzeit keine `README.md` im Hauptverzeichnis. |
| `docs/ROADMAP.md` | Fachliches Zielbild und geplante Phasen. Statusangaben können dem lokalen Implementierungsstand hinterherhinken. |
| `docs/BILLING_CONCEPT.md` | Bestandsanalyse und Konzept des Abrechnungsmanagements (Phase 5) mit offenen Entscheidungen. Noch nicht implementiert; bis zur Abnahme gilt der Ist-Zustand dieser Datei. |
| `docs/offer-json-schema.md` und `app/config/offer-schema-v1.json` | Beschreibung beziehungsweise maschinenlesbare Ausgangsdefinition des Angebotsformats. Immer zusätzlich Validator und Normalizer prüfen. |
| `docs/kalkulationsbausteine.md` | Preisquellen und Kalkulationsverhalten. |
| `docs/master-data-json.md` | Vollständiger Import/Export einzelner Stammdatenbereiche. |
| `docs/pdf-templates.md` | Fachliche Regeln des Angebotsdrucks und der Dokumenteinstellungen. |
| `app/migrations/*.sql` | Tatsächlich eingeführtes SQLite-Schema: Grundmigration `0001_initial` (konsolidierter Stand der Entwicklungsmigrationen 0001–0085, siehe `docs/migrations.md`) und Folgemigrationen. |
| `app/src`, `app/templates`, `app/public/assets` | Maßgeblicher aktueller Implementierungsstand. |
| `app/tests` und `.github/workflows/quality.yml` | Erwartetes Verhalten und automatisierte Qualitätsprüfungen. |

### Bekannte Dokumentationsabweichungen

Stand 20.12.2026 gibt die Statustabelle in `docs/ROADMAP.md` den Implementierungsstand bis Migration `0065` (Phase 5.1 Trennung operativer Status / kaufmännischer Abschluss – PHP-Tests auf OMV noch ausstehend; `0064` Versionsprüfung für Objekte; `0063` objektbezogene Ansprechpartner, Abschluss Kapitel 4) sowie die migrationsfreien Ergänzungen danach (Übersicht/Dashboard, interner Positionsvermerk, Empfängerwechsel) wieder; der letzte vollständige PHP-Testlauf auf OMV (20.12.2026) war grün (307 Tests); frühere Stände (u. a. Einsatzort je Zeitbuchung `0049`, Datenbereinigung `0050`, Statusrücknahme `0051`, Anmeldedrosselung `0052`, nachträgliche Objektzuordnung von Aufträgen `0053`, Nummernkreisverwaltung `0054`, kundenunabhängige Objekte `0055`). `docs/README.md` ist weniger detailliert und kann hinterherhinken. Verbleibende bekannte Abweichungen:

- `app/config/offer-schema-v1.json` bezeichnet `objectId` noch ausschließlich als UUID und bildet nicht alle später ergänzten Dokumentfelder ab. Der tatsächliche Import- und Speichervertrag ergibt sich aus `OfferValidator`, `OfferNormalizer`, `OfferService` und den Tests. Das Schema nicht isoliert als einzige Wahrheit behandeln.
- Seit Migration `0057` (Phase 4.1) sind Kunden und Lieferanten Rollen (`customers`, `suppliers`) auf vCard-basierten Kontakten (`contacts`, `sabre/vobject`) in lokalen Kontaktbüchern; Ansprechpartner sind Personenkontakte mit `contact_relations`. Namen, Anschriften und Kommunikation nur über `ContactService`/`BusinessRoleService` schreiben und über `BusinessPartnerInfo` lesen. Die Altspalten und `customer_contacts`/`customer_addresses` sind eingefroren (nur Nachweis). Verbindlich: `docs/CONTACTS_CONCEPT.md` (Abweichungen Abschnitte 19 und 20). Seit Phase 4.2 (`0058`): Kontaktverwaltung über `ContactManagementService` (Rollen- und Buchrechte je Kontakt), Rollenlebenszyklus nur über `BusinessRoleService` (`role_ended_at` ⇒ `active = 0`, Trigger), Kontaktbücher über `ContactBookService`, Fotos über `ContactPhotoService` (GD). Seit Phase 4.4.4 (`0062`) bleibt die Kontaktverwaltung bewusst schlank: keine Dublettenverwaltung, kein Zusammenführen, keine automatische Bereinigung oder CRM-Funktionen (Pflege über CardDAV-Clients); Schreibfreigabe externer Bücher (`write_enabled`) ist vom Bürozugriff getrennt; kaufmännische Rollenfelder bleiben lokal (Abschnitt 27 des Konzepts).

Diese Hinweise sind keine Erlaubnis, Dokumente oder Verträge nebenbei umzuschreiben. Bei einer betroffenen Aufgabe den Ist-Zustand prüfen und Abweichungen gezielt korrigieren oder im Abschlussbericht nennen.

## 3. Technischer Stack und Repository-Aufbau

### Verbindlicher Stack

- PHP `^8.4`, Apache und SQLite.
- Serverseitig gerenderte PHP-Templates in `app/templates`.
- HTML, CSS und Vanilla JavaScript; kein Frontend-Buildsystem erforderlich.
- Composer mit PSR-4-Autoloading für `App\` aus `app/src`.
- `brick/math` ist die einzige fachliche Composer-Bibliothek und dient exakter Dezimalarithmetik.
- Projekteigene PDF-Infrastruktur `App\Infrastructure\Pdf\SimplePdf`; **kein mPDF**.
- Angebotsinhalte als JSON-Dateien, Metadaten und übrige Fachdatensätze in SQLite.
- Docker/Compose als primärer Bereitstellungsweg.

React, Vue, Svelte, Angular, zusätzliche UI-Frameworks, ORMs, Microservices oder neue PDF-Bibliotheken dürfen nur nach ausdrücklichem Auftrag eingeführt werden. Externe CDNs und Cloud-Abhängigkeiten sind mit dem Offline-Ziel unvereinbar.

### Wichtige Pfade

```text
.
├── app/
│   ├── bin/console                 # migrate, user:create
│   ├── config/                     # Laufzeitkonfiguration und Angebots-Schema
│   ├── migrations/                 # Grundmigration 0001_initial und additive Folgemigrationen
│   ├── public/                     # Apache DocumentRoot, Front Controller, Assets
│   ├── src/
│   │   ├── Application/            # Anwendungsservices und Bootstrap
│   │   ├── Domain/                 # Kalkulation, Validierung, Fachausnahmen
│   │   ├── Http/                   # Router, Request/Response, Controller, Session
│   │   ├── Infrastructure/         # SQLite, Repositories, JSON- und PDF-Speicher
│   │   ├── Security/               # Rollen, Autorisierung, vertrauliche Daten
│   │   ├── Support/                # Uhr, UUID und kleine Hilfen
│   │   └── View/                   # Template-Rendering
│   ├── templates/                  # Seiten und gemeinsames Layout
│   └── tests/                      # eigener PHP-Testläufer, Unit/Integration/JS
├── docs/                            # öffentliche und fachliche Dokumentation
├── .github/workflows/quality.yml    # CI
├── deploy/                          # Compose-Vorlagen (calight-dev, calight, calight-restore), Release-Build
├── docker/                          # PHP-ini, Apache-Konfiguration, Entrypoint des Images
├── tools/                           # lokale Prüfskripte
└── Dockerfile
```

Laufzeitdaten liegen außerhalb des Anwendungscodes in den über `Config` konfigurierten Verzeichnissen:

- `APP_DATABASE_PATH` – SQLite-Datei;
- `APP_OFFERS_PATH` – Entwürfe, Snapshots und archivierte Angebots-PDFs;
- `APP_DOCUMENTS_PATH` – Dokumentdaten;
- `APP_BACKUPS_PATH` – Sicherungen der Datenbereinigung (außerhalb von Dokument- und Angebotsverzeichnis; siehe `docs/system-purge.md`; Gesamtsicherungen unter `full/` per `backup:create`, siehe `docs/backup.md`). Neue persistente Dateiablagen müssen unter `APP_DOCUMENTS_PATH` oder `APP_OFFERS_PATH` liegen, sonst fehlen sie in der Gesamtsicherung (`FullBackup::SOURCES`).

In Docker sind diese Pfade Unterverzeichnisse von `/var/www/data`. Compose-Projekte: `calight-dev` (Port 8085, Quellcode live, Sitzung `calight_dev`), `calight` (Produktion, Port 85, versioniertes Image `calight:<Version>` ohne Quellcode-Mount, genau drei Einbindungen: Daten, Sicherungen, Schlüssel nur lesend, Sitzung `calight_prod`) und `calight-restore` (Wiederherstellungsprobe, nur 127.0.0.1:8095), siehe `docs/production.md`, `docs/dev-migration.md` und `deploy/`. Images entstehen nur über `deploy/export-release.sh` (Manjaro) und `deploy/build-image.sh` (OMV); kein `latest`, keine Registry, keine Release-Tags durch Agenten. Gemeinsame Laufzeiteinstellungen nur in `docker/`; `/health` und die Startsperre (`MaintenanceGate`, auch bei ausstehenden Migrationen) bleiben ohne Sitzung erreichbar bzw. wirksam. Datenbanken, Angebote, Dokumente, Logs, `.env` und andere Laufzeitdateien dürfen nicht eingecheckt werden. Datenverzeichnisse dürfen nie im Projektordner oder unter `app/public` liegen; `StoragePaths` verhindert den Start bei Datenpfaden im Webverzeichnis, `php bin/console storage:check` zeigt die Konfiguration. Neue Dateiablagen nutzen Unterordner von `APP_DOCUMENTS_PATH` (z. B. `daily-reports/`), speichern Pfade relativ und nur aus internen IDs. Details: `docs/storage.md`.

### Laufzeitfluss

1. `app/public/index.php` lädt Composer, `Bootstrap`, Session und Request.
2. `Application\Bootstrap` verdrahtet PDO, Repositories, Services und Controller ohne Dependency-Injection-Framework.
3. `Application` registriert Kernrouten und führt vor dem Router die zentrale `AuthorizationPolicy` aus.
4. Controller übersetzen HTTP in Service-Aufrufe; Fachlogik gehört in Domain- oder Application-Klassen.
5. Repositories kapseln vorbereitete SQL-Abfragen. Templates geben bereits vorbereitete Daten aus und escapen über `$escape`.

Diese Schichtung SOLL beibehalten werden. Geschäftsregeln nicht in Templates oder parallel im JavaScript implementieren. Das Frontend darf Vorschauen und Interaktion anbieten; der Server bleibt maßgeblich für Validierung, Berechnung, Autorisierung und Persistenz.

## 4. Fachliche Grundregeln

### 4.1 IDs, Geschäftsnummern und Nummernkreise

- Interne Beziehungen verwenden UUIDs. Sichtbare Geschäftsnummern sind davon strikt getrennt.
- Nummernkreise liegen in `number_ranges`; vergebene Werte werden in `assigned_numbers` dauerhaft reserviert.
- Vergabe erfolgt serverseitig und transaktionssicher über `NumberRangeRepository`/SQLite.
- Vergebene Nummern dürfen nicht wiederverwendet werden. Lücken sind zulässig.
- Manuelle Nummern müssen eindeutig sein und verändern den automatischen Zähler nicht.
- Formate verwenden insbesondere `{K}`, `{JJJJ}`, `{JJ}`, `{MM}` und `{NR}`; Reset kann nie, jährlich oder monatlich erfolgen.
- Eine Entwurfserstellung darf keine verbindliche Angebots- oder Nachtragsnummer verbrauchen.
- Bestehende Kreise umfassen unter anderem Kunden, Objekte (technischer Code `object`, Präfix `PR`), Stammpositionen, Angebote, Aufträge und Nachträge. Nachträge verwenden den Kreis `change_order` mit Standardpräfix `NA`.
- Rechnungsnummern vergibt Calight ausschließlich für optional in Calight erstellte Rechnungen (Modul `invoicing`, Nummernkreise `invoice` und `invoice_correction`, Vergabe erst bei der verbindlichen Erstellung). Externe Belegnummern aus der Buchhaltungssoftware sind fachlich davon getrennt; die interne Abrechnungsnummer (`ABR…`, Nummernkreis `billing`) ist keine Rechnungsnummer.

- **Nummernkreisverwaltung (Migration `0054`):** Nur Administratoren ändern Präfix, Format, Rücksetzmodus und nächsten Zählerstand (`NumberRangeService`, Einstellungen). Jede Konfigurationsänderung wird mit Stand vorher/nachher in `number_range_history` protokolliert; das gilt auch für den optionalen Zähler-Reset der Datenbereinigung (gleiche Transaktion). Automatische Vergaben stehen weiterhin ausschließlich in `assigned_numbers`.

Keine zweite Nummernlogik in einem Controller oder Frontend anlegen.

### 4.2 Dezimalwerte und Berechnung

- Verbindliche Berechnungen verwenden `Brick\Math\BigDecimal`, niemals PHP-Floats.
- `Domain\Calculation\Decimal` definiert: Kosten 4, Mengen 3, Zeiten 3, Prozente 2, Geld 2 Nachkommastellen.
- Intern/API/JSON werden Dezimalstrings mit Punkt verwendet; die UI formatiert deutsch.
- Kaufmännische Rundung erfolgt mit `RoundingMode::HalfUp` an den fachlich festgelegten Stellen.
- Der `PriceCalculator` rundet den kalkulierten Einheitspreis auf zwei Stellen, dann den Positionsgesamtpreis. Einzelne Bausteine dürfen nicht vorzeitig gerundet werden.
- Ein manueller Verkaufspreis ändert interne Kosten und Kalkulationsbausteine nicht.
- Kalkulations- und Summenlogik aus `OfferCalculator`, `PriceCalculator` und `DocumentTaxCalculator` wiederverwenden. Keine zweite Berechnungsengine in PDF, Controller oder JavaScript schaffen.

### 4.3 Stammdaten

- Der Artikelstamm (`cost_items`) umfasst Material, Lohn, Fremdleistungen und sonstige Kosten.
- Stammartikel enthalten Kosten-/Einkaufspreis, Zuschlag und daraus berechneten Verkaufspreis; Lieferant und Lieferantenartikelnummer sind optional.
- Der Positionsstamm (`service_templates`) enthält wiederverwendbare Leistungspositionen mit beliebig vielen Kalkulationsbausteinen.
- Kategorien sind hierarchisch; Zyklen und ungültige Referenzen müssen verhindert werden.
- Schlepptexte sind eigenständige Stammdaten. Lieferanten sind seit Phase 4.5 ausschließlich Rollen auf Kontakten (Pflege in der Kontaktverwaltung); Artikel referenzieren sie weiter über `supplier_id`.
- `priceMode=master` bedeutet: Preis stammt aus Artikelstamm, wird aber nur durch eine ausdrücklich ausgelöste Aktualisierung übernommen.
- `priceMode=manual` bedeutet eigener, vom Artikelstamm unabhängiger Kostenpreis/Aufschlag. Legacy `locked` wird als `manual` normalisiert.
- Eine Stammdatenreferenz darf gespeicherte Dokumente niemals beim Öffnen unbemerkt verändern.
- Vollständiger JSON-Austausch erfolgt je Bereich (`categories`, `suppliers` nur Export, `cost-items`, `trailing-texts`, `services`; ein Lieferantenimport wird seit Phase 4.5 mit HTTP 422 abgelehnt), transaktional und ohne implizites Löschen fehlender Datensätze. Reihenfolge bei Systemübertragung gemäß `docs/master-data-json.md` beachten.

### 4.4 Kunden und Objekte

- Kunden sind Rollen auf Kontakten (siehe Abschnitt 2 und `docs/CONTACTS_CONCEPT.md`). Automatische oder manuelle Kundennummern sind zulässig.
- Privatpersonen und Organisationen, Ansprechpartner und mehrere Anschriften werden über die Kontaktverwaltung gepflegt.
- Referenzierte Kunden dürfen nicht physisch gelöscht werden; Archivierung erhält Beziehungen und Nummern.
- Seit Phase 4.5 gibt es keine eigene Kundenverwaltung mehr. Vorgänge verlinken Kunden und Lieferanten über ihre Rollen-ID: `/customers/{id}` und `/suppliers/{id}` leiten auf den Kontakt weiter (ohne Buchrecht 404). Die früheren Übergangsrouten (`/customers`, `/customers/{id}/edit`, `/api/customers…`, Lieferanten-Schreibwege der Stammdaten und Bestellungen, `/settings/employees`, `/settings/operations`) sind vor 1.0.0 entfernt und nicht mehr geregelt (Default-Deny). Rechte sind `contacts.read`/`contacts.write`; `customers.*` entfällt. Angebote und Aufträge der Kontaktdetailansicht kommen ausschließlich über ihren Kunden (`OfferService::overview(null, $customerId)`, `OrderService::forCustomer` mit `OrderVisibility`), nie über gemeinsam genutzte Objekte, und ohne Beträge.
- **Objekte (Migration `0055`)** ersetzen die frühere Projektverwaltung. Ein Objekt (Gebäude, Standort, Anlage, Bauvorhaben …) ist ein eigenständiger, **kundenunabhängiger** Stammdatensatz: Objektnummer (Nummernkreis `object`), Bezeichnung, optionaler Objekttyp (`building`, `site`, `facility`, `project`, `other`; nur Organisation/Filter, keine Fachlogik), Objektadresse, Beschreibung/interne Notizen und Archivierungsstatus (`active`/`archived`). Keine Objekthierarchie, keine zweite Projektverwaltung.
- Technisch heißen Objekte seit Migration `0085` durchgängig `object` (Tabelle `objects`, Spalten `object_id`/`object_number`, JSON `objectId`, Routen `/objects` und `/api/objects`, Rechte `objects.read`/`objects.write`, Nummernkreis und Dokumentzuordnung `object`, Bereinigungsbereich `objects`). Keine neuen `project`-Bezeichner einführen. Fachlich gemeint und daher unverändert: Objekttyp `project` („Projekt / Bauvorhaben“) und Ansprechpartnerrolle `project_management` („Projektleitung“). Unveränderliche Daten von vor `0085` (Angebots-Snapshots, Auftragsgrundlagen, exportierte Angebotsdateien mit `projectId`; Abrechnungs-Snapshots mit `projectNumber`/`projectName`) werden nicht umgeschrieben, sondern beim Lesen abgebildet (`OfferNormalizer::withObjectId`, `BillingService::statementSource`).
- **Objektbezogene Ansprechpartner (Migration `0063`, `ObjectContacts`):** beliebige bestehende Kontakte (Personen und Organisationen) mit objektbezogener Rolle (`object_contacts.role`, eigene Bezeichnung über `custom`), optionaler Bemerkung und höchstens einem Hauptansprechpartner je Objekt. Rein lokal, nie in vCards; keine Auswirkung auf Kunden-/Lieferantenrollen und nie Grundlage für Kunde, Auftraggeber oder Rechnungsempfänger. Gespeichert gemeinsam mit dem Objekt (`PUT /api/objects/{id}` mit `contacts`); neue Zuordnungen nur für aktive Kontakte mit `contacts.read` und Leserecht im Kontaktbuch; bestehende Zuordnungen archivierter oder extern fehlender Kontakte bleiben. Zählt als Verwendung (`ContactRepository::references()['objects']`, Löschschutz, CardDAV-Löschung → `source_missing`). Aufträge bieten Personen des Auftragsobjekts als eigene Gruppe an; Monteure sehen sie im Rahmen sichtbarer Aufträge, dabei serverseitig nur geschäftliche Kommunikationsdaten (`VCardDocument::businessCommunication()`: nie TYPE=HOME, nie Fax). Objekte speichern mit atomarer Versionsprüfung (`objects.version`, Migration `0064`).
- Ein Objekt gehört keinem Kunden. `objects.customer_id`, `contact_id` und `customer_name` sind seit `0055` leer und per Trigger (`calight_object_model`) gesperrt; Status nur `active`/`archived`. Der Kundenbezug ergibt sich ausschließlich aus Angeboten und Aufträgen; an einem Objekt dürfen Vorgänge verschiedener Kunden hängen. Frühere Kundenbezüge und Projektstatus stehen unveränderlich in `object_legacy_customers` (nur Nachweis, kein Fremdschlüssel auf Kunden).
- Angebote und Aufträge dürfen ohne Objekt existieren; ein Kunde bleibt Pflicht und wird nie aus dem Objekt abgeleitet. Neue Zuordnungen nur zu aktiven Objekten; bestehende Zuordnungen archivierter Objekte bleiben lesbar.
- Die Objektübersicht zeigt Vorgänge nur über die Dienste der Fachmodule: Angebote mit `offers.read`, Aufträge mit `orders.read` und `OrderVisibility`, ohne Beträge.
- Keine Dummy-Kunden oder Dummy-Objekte automatisch erzeugen.
- Bestehende objektfreie und ältere projektgebundene Datensätze müssen weiter lesbar bleiben.

### 4.5 Angebote und Angebots-JSON

- Angebotsmetadaten liegen in SQLite (`offers`), der vollständige Entwurf in `APP_OFFERS_PATH`.
- `OfferJsonStore` schreibt `draft.json` atomar über eine temporäre Datei und Dateisperre.
- Das aktuelle Dokumentformat trägt `schemaVersion: 1`. Neue kompatible Felder sind sorgfältig durch Validator, Normalizer, Speicherung, Import/Export, Berechnung, UI und Tests zu führen.
- Titel können beliebig tief verschachtelt sein. Knoten sind Titel, Position oder Text.
- Positionen unterstützen normal, Bedarf und Alternative. Ausgeschlossene Titel vererben ihre Ausschlusswirkung an Unterelemente.
- Bedarf und Alternative werden angeboten und bepreist, zählen aber nicht zur regulären Angebots- und übergeordneten Normalsumme.
- Berechnete Felder werden serverseitig erzeugt und nicht im kanonischen Entwurfs-/Export-JSON gespeichert.
- Importierte Berechnungsergebnisse sind nicht vertrauenswürdig und werden verworfen; IDs und geschützte Dokumentidentität werden validiert.
- Ein Schlepptext in einer Position ist ein unabhängiger Snapshot und wird nicht automatisch aus dem Stamm aktualisiert.
- `position.internalNote` ist ein interner Vermerk: nur im internen Kalkulationsdruck, nie im Angebots-PDF; leere Werte werden beim Speichern weggelassen.
- Listenfilter `status=awaiting` („In Entscheidung“): je Angebotskette der zuletzt abgegebene Stand, bis eine Folgerevision abgegeben, angenommen oder abgelehnt ist; ein Revisionsentwurf ersetzt ihn nicht. Der Filter `submitted` zeigt weiterhin nur die neueste Revision. Kennzahlen (z. B. Übersicht) und verlinkte Listen müssen denselben Filter nutzen.
- JSON-Import in einen bestehenden Entwurf benötigt Vorschau, Bestätigung und aktuellen ETag.
- Kunden-PDF und interne Kalkulations-PDF sind getrennte Ausgaben. Vertrauliche Kosten dürfen nie in den normalen Angebotsdruck gelangen.

### 4.6 Prüfung, Abgabe, Status und Unveränderlichkeit

- Entwürfe haben Status `draft` und zunächst keine Geschäftsnummer.
- Bei erster verbindlicher Abgabe führt `OfferSubmissionValidator` die zentrale Prüfung aus. Blockierende Fehler und ausdrücklich zu bestätigende Warnungen bleiben getrennt.
- Der Abschluss vergibt die Nummer, erzeugt `snapshot.json` und `submitted.pdf`, speichert SHA-256-Prüfsummen und markiert Dateien schreibgeschützt.
- Abgegebene Stände dürfen inhaltlich **niemals** verändert, neu berechnet oder aus aktuellen Stammdaten/PDF-Einstellungen nachgeneriert werden.
- Das archivierte Kunden-PDF ist der verbindliche Originaldruck. Eine interne Kalkulations-PDF darf es nicht ersetzen.
- Statuswerte sind `draft`, `submitted` (Abgegeben), `commissioned` (Angenommen) und `rejected` (Abgelehnt).
- Inhaltsänderungen sind nur am Entwurf zulässig. Geschäftsstatuswechsel verändern weder Snapshot noch PDF.
- Die API muss Schreibschutz, Prüfung und Konfliktschutz ebenso durchsetzen wie die UI.

### 4.7 Revisionen

- Eine neue Revision entsteht aus einem bereits abgegebenen Stand, bleibt unter derselben Angebotsnummer und erhält eine fortlaufende `revision_number`.
- Revision 0 wird in der Oberfläche nicht ausdrücklich als „Revision 0“ bezeichnet.
- Jede abgegebene Revision besitzt eigene unveränderliche Snapshot- und PDF-Dateien.
- Pro Revisionskette darf höchstens ein Entwurf offen und höchstens eine Revision angenommen sein; partielle eindeutige SQLite-Indizes sichern dies zusätzlich.
- `revision_root_id` und `previous_revision_id` bilden die Historie. Vorherige Revisionen nicht überschreiben.
- Kopieren erzeugt einen neuen unabhängigen Entwurf ohne Geschäftsnummer, keine heimliche Revision.

### 4.8 Aufträge

- Ein Angebotsauftrag kann nur aus einer angenommenen normalen Angebotsrevision entstehen. Dieselbe Revision darf nicht doppelt beauftragt werden.
- Die Auftragsgrundlage wird als unveränderliches `basis_json` mit SHA-256-Prüfsumme gespeichert. Angebots-, Stamm- oder Kundendatenänderungen dürfen sie nicht verändern.
- Direkte Regieaufträge benötigen einen Kunden, aber weder Angebot noch Objekt. Für sie keine fiktive ursprüngliche Auftragssumme erzeugen.
- **Operativer Auftragsstatus** folgt vorwärts ausschließlich `open → in_progress → completed` (Offen → In Bearbeitung → Abgeschlossen). Vor „Abgeschlossen“ werden offene Vorgänge (Rapporte, Tagesberichte, Aufmaß- und Bestellentwürfe, offene Materialanforderungen) angezeigt und müssen ausdrücklich bestätigt werden; nichts wird automatisch abgeschlossen oder storniert. Rücknahme nur `completed → in_progress`, nur Administratoren, mit Begründung (Migration `0051`), und erst nachdem ein kaufmännischer Abschluss wieder geöffnet wurde.
- **Kaufmännischer Abschluss (Phase 5.1, Migration `0065`, Basissystem):** getrennt vom operativen Status in `orders.billing_closed_at`/`billing_closed_by_user_id`/`billing_closure_kind`/`billing_closure_reason`; Arten `complete` (Vollständig abgerechnet), `no_billing` (Keine Abrechnung erforderlich, Begründung Pflicht), `legacy` (Abgeschlossen (Altbestand), nur durch die Migration). Voraussetzung `completed`; offene Vorgänge werden angezeigt und nur mit Bestätigung **und** Begründung übergangen. Recht `billing.close` (Büro, Administration); Wiederöffnen nur Administratoren mit Begründung und erwarteter Abschlussart (`OrderService::closeBilling`/`reopenBilling`, Routen `POST /api/orders/{id}/billing/close|reopen`). Unveränderlicher Verlauf `order_billing_history` (`close`/`reopen`/`migrate`, Benutzer, Zeit, Begründung, bestätigte offene Vorgänge, `changed_at_estimated` für Ersatzzeitpunkte). Kein Spiegelfeld `orders.billing_state`. Monteure sehen keine Abschlussangaben (`ConfidentialDataFilter`, Filter `billing` serverseitig entfernt), nur die Sperrwirkung (`acceptsChanges`).
- `invoiced` wird nie mehr gesetzt (Trigger `calight_order_invoiced_retired` auf INSERT und UPDATE); Bestandsaufträge wurden zu `completed` + `legacy` migriert. Der CHECK bleibt aus Kompatibilität, die Bezeichnung „Abgerechnet (bisheriger Status)“ nur für historische Verlaufseinträge (`OrderWorkRules::HISTORICAL_STATUS_LABELS`). `?status=invoiced` wird als „kaufmännisch abgeschlossen“ gelesen.
- Statuswechsel werden transaktional in `order_status_history` protokolliert (Benutzer, Art `create`/`advance`/`revert`, Begründung, bestätigte offene Vorgänge).
- **Zentrale Statusregeln ausschließlich über `Application\OrderWorkRules`:** neue Leistungen (manuelle Zeitbuchung auf einen Auftrag, neuer bzw. neu zugeordneter Tagesbericht oder Rapport, neues Aufmaß, neue Materialanforderung) nur bei `open`/`in_progress` (`acceptsNewWork`); bestehende Entwürfe einreichen, Korrekturrapporte/Aufmaßkorrekturen, Rapportbewertung (Abrechnungspositionen, Abschluss, Wiederöffnen), Nachträge (Anlage, Revision, Abgabe, Annahme) und die nachträgliche Zuordnung eingereichter Rapporte zusätzlich bei `completed`, nie nach dem kaufmännischen Abschluss (`acceptsChanges(array $order)` mit Auftragszeile, fehlender Abschlussstand wirft `LogicException`); dieselben Sperren sichern Datenbank-Trigger (`calight_order_billing_closed`, Migration `0065`) auch gegen direkte Zugriffe und konkurrierende Änderungen ab; Nachtragsentwürfe kaufmännisch abgeschlossener Aufträge sind vollständig schreibgeschützt, auch der Dateispeicher (`OfferService::assertChangeOrderWritable` unter der Schreibsperre, Trigger auf `draft_etag`/Status/Ansprechpartner/Löschen, Migration `0066`); Auftragslisten ohne `commercial.read` bieten weder Sortierung nach Auftragssumme noch eine Statussortierung, die den Abschluss verrät; kaufmännische Nachbearbeitung (Bestellungen, Lieferungen, Rechnungen, Gutschriften, Zahlungen, Kostenverteilungen) unabhängig vom Status. Keine eigenen Statuslisten in Modulen.
- Auftragsbezeichnung, optionale Beschreibung und Objektzuordnung dürfen mit `orders.write` bearbeitet werden; Nummer, Herkunft und Snapshots bleiben unverändert. Jedes vorhandene aktive Objekt ist zulässig (kein Kundenfilter, seit `0055`); ein bereits zugeordnetes archiviertes Objekt darf bleiben. Ein Objektwechsel ändert weder das Angebot noch die Auftragsgrundlage. Objektwechsel werden in `order_project_history` protokolliert; Rapporte und Tagesberichte speichern ihren Objektkontext und behalten ihn bei späteren Wechseln (Migration `0053`).
- Der kaufmännische Abschluss ist ein nachgehaltener Geschäftsstatus, keine eigene Rechnungsstellung durch Calight; er erfindet keine Rechnungen oder Beträge und markiert keine Rapporte oder Aufmaße als abgerechnet.
- **Ersatz bewerteter Rapporte (E13):** Eine Korrektur eines bereits bewerteten Rapports (`processed`, Anzeige „Bewertet“) verlangt `confirmEvaluated` beim Anlegen bzw. – wenn das Original erst danach bewertet wurde – beim Einreichen; gespeichert in `work_reports.evaluated_replacement_confirmed_at/_by_user_id`, Trigger `calight_evaluated_replacement_unconfirmed`. Die Bewertung wird nie übertragen; ersetzte Fassungen sind nicht mehr bewertbar (`calight_work_report_superseded`).

### 4.9 Nachträge

- Nachträge sind `offers` mit `document_type=change_order` und gehören zu genau einem Auftrag.
- Sie verwenden den vorhandenen Angebotseditor, dieselbe Kalkulation, Abgabeprüfung, Revisionen und PDF-Infrastruktur.
- Nachträge erhalten erst bei Abgabe eine eigene Nummer aus dem Nummernkreis `change_order`/`NA`.
- Ein Nachtrag wird nur über den zugehörigen Auftrag angenommen. Allgemeine Angebots-Statusaktionen dürfen diese Regel nicht umgehen.
- Erst der angenommene Nachtrag wird als unveränderliche zusätzliche Auftragsgrundlage in `order_addenda` übernommen.
- `offer_revision_id` und `revision_root_id` sind eindeutig; doppelte Übernahme ist verboten.
- Der ursprüngliche Auftragssnapshot bleibt unverändert. Ursprüngliche Summe, angenommene Nachträge und aktuelle Gesamtauftragssumme bleiben getrennt.
- Offene oder abgelehnte Nachträge zählen nicht zur Auftragssumme.

### 4.10 Benutzer, Mitarbeiter und vertrauliche Kosten

- Benutzerkonten authentifizieren Personen. Mitarbeiter bilden interne Arbeitskräfte für Zeit- und Kostenbuchungen ab. Es sind bewusst verschiedene Konzepte.
- Ein Mitarbeiter kann optional genau einem Benutzer zugeordnet sein. Mitarbeiter ohne Login und Benutzer ohne Mitarbeiterdatensatz sind zulässig.
- Mitarbeiter besitzen Anzeigename, optionale Personalnummer, internen Stundenkostensatz und Aktivstatus.
- Der interne Stundenkostensatz ist tatsächlicher kalkulatorischer Personalaufwand, kein Verkaufssatz und keine Angebots-Lohnkostengruppe.
- Beim Zeitbucheintrag werden Kostensatz und Lohnkosten als historischer Snapshot gespeichert. Spätere Mitarbeiteränderungen dürfen alte Buchungen nicht verändern.
- Deaktivierung erhält historische Beziehungen.

### 4.11 Tagesberichte und Zeiterfassung

- Tagesberichte (sichtbarer Name seit Migration `0041`, technisch weiterhin `daily_reports`/`DailyReportService`) sind interne Dokumentation. Kostenziel optional: Auftrag ODER Kostenstelle ODER keines (nie beides). Kunde und Objekt sind optionaler, voneinander unabhängiger Kontext (`daily_reports.customer_id` seit `0041` nullable; Objekte kundenunabhängig seit `0055`, neu nur aktive Objekte). Mit Auftrag kommen Kunde und Objekt aus dem Auftrag (Widersprüche werden abgelehnt; ein kundenloser Bericht übernimmt beim Zuordnen den Auftragskunden). Kundenlose Berichte (z. B. Lagerinventur auf K120) funktionieren vollständig inkl. Stunden, Anhängen, Materialanforderungen (`material_requests.customer_id` nullable, `cost_center_id` aus dem Bericht; kein künstlicher Kunde/Auftrag) und PDF (ohne Empfänger und leere Zeilen). Es wird nie ein Auftrag für einen Bericht angelegt. Mehrere Berichte pro Auftrag und Tag sind zulässig.
- Kostenziel (Auftrag desselben Kunden und passenden Objekts ODER allgemeine Kostenstelle ODER keines) setzen, wechseln oder entfernen nur mit `orders.write` (`DailyReportService::assignOrder`), protokolliert in `daily_report_order_events` (Auftrag und Kostenstelle). Die Stunden folgen dem Kostenziel des Berichts (keine neue Buchung, kein separater Übernahmeschritt). Materialanforderungen behalten Kunde und ggf. Auftrag des Berichts; eine Kostenstelle erzeugt nie einen Auftrag.
- Jede Mitarbeiterstundenposition ist tatsächliche Arbeitszeit mit genau einer zentralen Buchung (siehe 4.17); Stundenkorrekturen am Bericht (Büro, bzw. Ersteller beim eigenen Bericht) wirken sofort, nachvollziehbar über `daily_report_time_entries.updated_by_user_id`. Positionen werden per Upsert gespeichert (stabile IDs), damit ergänzte Uhrzeiten erhalten bleiben. Dauer in ganzen Minuten. `labor_counts_for_order` ist nur noch historisch relevant (Migration `0037`).
- **Lebenszyklus der Tagesberichte (Migration `0045`):** `daily_reports.status` = Entwurf → eingereicht (für den Mitarbeiter gesperrt) → festgeschrieben; das Büro (`orders.write`) gibt begründet zurück, öffnet festgeschriebene Berichte wieder oder storniert. Nur nie eingereichte Entwürfe (`submitted_once = 0`) werden gelöscht; stornierte Berichte bleiben erhalten, ihre Zeitbuchungen entfallen (`ReportTimeBookings`) – auf gesperrten Zeiterfassungstagen verhindert das der Trigger, bis die Tage wieder geöffnet sind. Trigger sperren Stundenpositionen und Kostenziel eingereichter, festgeschriebener und stornierter Berichte (`calight_report_locked`). Festschreibung archiviert ein unveränderliches PDF mit festem Datenstand ohne Kostensätze (`daily_report_statements`, Revisionen; ersetzte Fassungen bleiben); nicht festgeschriebene Stände nur als Vorschau mit Wasserzeichen. Einzelfestschreibung oder Sammelfestschreibung mit der Arbeitszeitfreigabe (`DailyReportService::approveCovered`: nur Berichte, deren sämtliche Mitarbeiter-Tage festgeschrieben sind; nie werden Zeiterfassungstage festgeschrieben). Offene Tagesberichte (Entwurf/Korrektur) mit Stunden eines Mitarbeiters sind ein Sperrfehler seiner Zeiterfassungseinreichung. Keine Positionszuordnung je Stundenzeile mehr: alle Stunden folgen dem Kostenziel des Berichts. Protokoll in `daily_report_events`.
- Ein Bericht enthält Datum, optionale Bezeichnung, Tätigkeit, Bemerkungen und mehrere Zeiteinträge.
- Zeiteinträge enthalten Mitarbeiter, Arbeitsdatum, Dauer, optionale Tätigkeit und optional ein stabiles Ziel in der Auftragsgrundlage.
- Zuordnung erfolgt anhand interner IDs als Auftrag, Titel oder Position; niemals anhand sichtbarer Nummern oder Texte.
- Ziele können aus ursprünglicher Auftragsgrundlage oder angenommenem Nachtrag stammen. Direkte Regieaufträge ohne Struktur bleiben auf Auftragsebene.
- Dauer × Kostensatz-Snapshot ergibt die Ist-Lohnkosten mit exakter Dezimalarithmetik.
- Kostenfelder werden nur mit `costs.read` ausgeliefert/angezeigt.
- Techniker sehen eigene Berichte immer, fremde nur an freigegebenen Aufträgen (derzeit nicht Status `open`) und fremde Berichte ohne Auftrag nie; sie buchen nur eigene Zeiten und bearbeiten nur eigene Berichte. Für Berichte ohne Auftrag erhalten sie aktive Kunden und aktive Objekte nur mit Nummer und Name.
- Berichte verwenden ihre eigene Versionsnummer für konkurrierende Änderungen. Sie benötigen bewusst keine globale Auftragssperre.
- **Anhänge** (`daily_report_attachments`) liegen über `AttachmentStore` unter `APP_DOCUMENTS_PATH/daily-reports/<bericht>/<anhang>.<ext>`. Der Dateityp wird mit `finfo` am Inhalt geprüft (Whitelist in `DailyReportService::ATTACHMENT_TYPES`), Speicherpfade entstehen nur aus UUIDs. Auslieferung ausschließlich über die geschützte Route mit denselben Leserechten wie der Bericht; nur Vorschaubilder inline, alles andere als Download. Hinzufügen/Entfernen wie Bearbeiten des Berichts.
- **Materialanforderungen** (`material_requests`) sind eigenständige Datensätze mit Pflicht-Kundenbezug (`customer_id`), Auftragsbezug (Pflicht außer bei Anforderungen aus einem Bericht ohne Auftrag; es wird nie ein Auftrag erzeugt) und optionalem Bericht (`ON DELETE SET NULL`). Sie werden nur über die eigene API geändert, nie über das Speichern eines Berichts. Erfassen mit `reports.write`, Erledigen/Wiedereröffnen nur mit `materials.manage` (Büro/Admin); Monteure ändern nur eigene offene Anforderungen freigegebener Aufträge. Erledigte Anforderungen bleiben erhalten. Sie sind keine Bestellung und keine Ist-Kosten.

### 4.12 Aufmaße

- Aufmaße (`measurements`, `measurement_items`, `measurement_source_totals`) erfassen **Zusatzmengen** verbindlicher Positionen; der Fortschritt ist die Summe abgeschlossener Aufmaße. Positionsziele: `order|addendum : Quell-ID : Knoten-ID` (gleiches Schema wie die Zeitzuordnung der Tagesberichte).
- Verbindliche Positionen liefert ausschließlich `Domain\Order\OrderBasisPositions` aus `orders.basis_json` und `order_addenda`; nur verkaufsseitige Werte (Menge, Einheit, `effectiveUnitPrice`), niemals Kosten. Keine Neukalkulation und kein Rückgriff auf Stammdaten.
- Bewertung: Menge × Einzelpreis, HalfUp auf Cent; Nachlass/Aufschlag je Quelldokument nur anteilig auf Normalpositionen (`subtotalNet`/`adjustmentSigned`).
- Abschluss (`measurements.complete`) vergibt die Nummer, schreibt Summen fest und ist unveränderlich. Überschreitungen der vereinbarten Menge brauchen `confirmOverrun`. Korrekturen nur über neue Korrekturaufmaße (`correction_of_id`, negative Mengen zulässig, Gesamtmenge ≥ 0).
- Die Überschreitungs- und Nullprüfung gegen abgeschlossene Mengen erfolgt im selben `BEGIN IMMEDIATE` wie der Abschluss; Entwürfe sind über `version` geschützt.

### 4.13 Rapporte

- Tabellen `work_reports`, `work_report_labor`, `work_report_materials` (Leistungsnachweis) und `work_report_billing_items` (kaufmännische Ebene). Der Leistungsnachweis enthält nie Preise; die kaufmännischen Positionen verändern ihn nie.
- **Datumslogik:** Leistungsdatum je Stundenposition (`work_report_labor.work_date`, Migration `0036`), Einreichungsdatum ausschließlich `submitted_at` (Serverzeit beim Einreichen, keine Eingabe). `work_reports.work_date/work_date_to` ist nur der aus den Positionen abgeleitete Leistungszeitraum (Listen, Suche, Sortierung); ohne Stunden bleibt das Anlagedatum. Die Prüfsumme enthält das Positionsdatum nur, wenn es gesetzt ist – historische eingereichte Rapporte (Positionen ohne Datum) behalten ihre Prüfsummenbildung und zeigen ihr Leistungsdatum im Kopf. Korrekturen übernehmen die Positionsdaten (historisch: Leistungsdatum des Originals). Die Zeiterfassung zeigt Rapportstunden am Positionsdatum (`COALESCE(l.work_date, w.work_date)`), nur als Referenz.
- Status `draft → submitted → processed`; `submitted` vergibt die Nummer (`work_report`/`RP`) und schreibt `submitted_sha256` fest. Danach sind Kopf, Stunden und Material unveränderlich; Korrekturen nur als neuer Rapport mit `correction_of_id`.
- Kundenbestätigung (`confirmation_*`) ist unabhängig vom Status, einmalig und per CHECK an `submitted_sha256` gebunden.
- Ein Rapport gehört direkt zu einem Kunden (`work_reports.customer_id`, Pflicht); `order_id` ist im Entwurf optional. **Ein Rapport darf ohne Auftrag begonnen werden; spätestens bei der Einreichung muss ein Auftrag zugeordnet oder automatisch angelegt werden** (`WorkReportService::submit`: bestehender Auftrag des Rapportkunden im Status `open`/`in_progress`, für Techniker nur freigegebene, oder `createOrder` → `OrderService::createRegie` mit „Regiearbeiten – Einsatzort/Leistungsdatum“). Diese Anlage ist das einzige Auftragsanlegen ohne `orders.write` und nur für den eigenen bearbeitbaren Entwurf und dessen Kunden zulässig. Zuordnung, Auftragsanlage, Nummernvergabe und Prüfsumme laufen in einer Transaktion (`BEGIN IMMEDIATE`, Versionsprüfung; `OrderService::create` startet in einer laufenden Transaktion keine eigene). Der Auftrag wird vor der Prüfsumme gesetzt. Korrekturen übernehmen den Auftrag des Originals. Bei Anlage mit Auftrag muss dieser zum Kunden gehören. Historische eingereichte Rapporte ohne Auftrag bleiben gültig. Nachträgliche Zuordnung nur mit `workreports.process`, nur solange `order_id` leer ist, protokolliert über `order_assigned_at`/`order_assigned_by_user_id`; Prüfsumme, Bestätigung und Abrechnung bleiben unverändert.
- Sichtbarkeit für Techniker: eigene Rapporte immer, fremde nur an freigegebenen Aufträgen, fremde eigenständige nie (Repository-Filter und `accessibleReport`). Die Kundenauswahl für Rapporte liefert nur Nummer und Name aktiver Kunden.
- Tabellenneubauten mit Kindtabellen (`ON DELETE CASCADE`): Bei aktiven Fremdschlüsseln schreibt SQLite Verweise beim Umbenennen um; das Löschen der umbenannten Alttabelle würde Kindzeilen löschen. Kindtabellen deshalb mit neu aufbauen und vor der Alttabelle entfernen (Vorbild: Migration `0026`).
- Preise, Beträge, Abrechnungspositionen und der Artikelkatalog (nur Verkaufspreise) sind ausschließlich mit `workreports.process` zugänglich – serverseitig in `WorkReportService`, nicht nur in der Oberfläche.
- **Leistungsstand und Auftragsbereiche (Phase 5.4.1, Migration `0070`, `docs/BILLING_CONCEPT.md` Abschnitt 22):** Aufmaßbasierter Leistungsstand (innerhalb des Vertrags, offener Rest, Mehrmenge, wertgewichteter Fortschritt, Prognose) wird ausschließlich in `Domain\Order\OrderProgress` berechnet und über `MeasurementService::orderProgress()`/`forOrder()['summary']` genutzt; keine gespeicherten Summen oder Fortschrittsstatus, keine zweite Berechnung in Templates oder JavaScript (die Live-Summe im Aufmaßentwurf ist nur Vorschau nach denselben Regeln). Mehrmengen gleichen Mindermengen nicht aus; Bedarf/Alternative zählen getrennt. Der Auftrag hat fünf Hauptbereiche ohne verschachtelte Reiter (Übersicht, Leistungen, Ausführung, Abrechnung, Dokumente); alte Hash-Links bleiben über `order-detail.js` gültig. „Offen → In Bearbeitung“ setzt nur `OrderWorkRules::startExecution()` beim ersten verbindlichen Nachweis (abgeschlossenes Aufmaß, eingereichter Rapport/Tagesbericht; nicht für beim Einreichen automatisch angelegte Aufträge); keine automatische Rückstufung oder Fertigstellung. Wertangaben des Leistungsstands sind über `ConfidentialDataFilter` für Monteure gesperrt. Phase 5.4.2 (`docs/BILLING_CONCEPT.md` Abschnitt 23): Kalkulierte Stunden/Kosten nur über `Domain\Order\PlannedEffort` (Grundlage + angenommene Nachträge, unbekannt = `null`, nie 0); der kumulierte Stand je Aufmaß kommt aus `MeasurementService::detail()['cumulative']` und ist historisch. Balken der Auftragsübersicht haben immer eine ausgewiesene Bezugsgröße (Vertragswert, Auftragswert, Stundenbudget) und nutzen die CSP-sicheren `bar-pct-*`-Klassen; Wertbalken entfallen ohne `commercial.read` vollständig. Handlungsbedarf nur mit konkretem Ziel. Automatisch beim Rapport angelegte Aufträge bleiben bewusst „Offen“.
- **Rapportabrechnung (Phase 5.4, Migration `0069`, `docs/BILLING_CONCEPT.md` Abschnitt 21):** Abrechnungsart je Rapport (`work_reports.billing_mode`) und je Position (`work_report_billing_items.billing_mode`, `NULL` = Vorgabe), abrechenbare Menge `billable_quantity` (`NULL` = volle bewertete Menge) getrennt von der bewerteten Menge; der Leistungsnachweis bleibt unverändert. Abrechenbar, reserviert (vorbereitete Belegzeilen `work_report_item`), abgerechnet (gebuchte Zeilen + `billing_allocations` netto) und verfügbar berechnet ausschließlich `Domain\Billing\WorkReportBillingState`; Entwürfe reservieren nichts. Verfügbarkeit wird beim Vorbereiten und Zuordnen in derselben Transaktion geprüft und per Trigger abgesichert (`calight_work_report_overbilled`); reservierte/abgerechnete Bewertungen sind nicht wieder zu öffnen oder zu ändern (`calight_work_report_billed`). Nachträgliche Zuordnungen zu erfassten Rechnungen sind unveränderlich, Aufhebung nur als begründete Gegenbuchung; sie ändern weder Rechnungsbetrag noch Belegzeilen und sind auch nach dem kaufmännischen Abschluss möglich. Keine zweite Preis- oder Bewertungslogik.
- **Korrekturen (Phase 5.3, Migration `0071`, `docs/BILLING_CONCEPT.md` Abschnitt 24):** Korrektur (`credit`), Storno (`cancellation`), Ersatzrechnung (`replacement`), Gutschrift des Auftraggebers (`client_credit`, Aussteller `customer:<Kundenrolle>`) und Ausbuchung (`write_off`) nur über `BillingService::correct`/`record`/`writeOff`/`reverseWriteOff`. Beträge positiv, Wirkung über σ; Ketten, Restbeträge und Korrekturstand ausschließlich über `Domain\Billing\BillingChain`, Kennzahlen über `BillingCalculator`. Eine finanzielle Korrektur gibt nie automatisch Leistungen frei; Freigaben nur ausdrücklich über `billing_releases` (unveränderlich, Storno belastet erneut). Freigebende Korrekturen an abgeschlossenen Aufträgen nur atomar mit Ersatzrechnung [E14]. Dublettenschutz externer Belegnummern je Aussteller unabhängig von der Buchhaltungssoftware. Verbindliche Vorgänge zeigen vorher die Wirkung (Probelauf `dryRun`).
- Rapportstunden mit Mitarbeiter sind tatsächliche Arbeitszeit (zentrale Buchung, siehe 4.17); Arbeiten im Rapport gehören nicht zusätzlich in einen Tagesbericht. Maßgeblich sind Entwürfe ohne Korrekturbezug und die gültige eingereichte Fassung. **Ein Korrekturrapport ersetzt seinen Vorgänger vollständig** (`superseded_by_id`, atomar beim Einreichen über `WorkReportRepository::supersede`; konkurrierende Korrekturen scheitern). Nur die gültige Fassung wird korrigiert. Ersetzte Fassungen bleiben vollständig erhalten (Nummer, Inhalt, PDF, Prüfsumme, Bestätigung), zählen aber nicht. Positionen werden per Upsert gespeichert (stabile IDs); Stunden in ganzen Minuten. Keine Bindung an Angebotspositionen.

### 4.14 Dokumentausgabe und Kundenbestätigung

- PDFs entstehen ausschließlich mit `SimplePdf`; neue Dokumentarten verwenden den gemeinsamen Briefbogen `Application\LetterheadPdf` (Firmendaten nur aus den Dokumenteinstellungen). Das Wasserzeichen „ENTWURF“ gehört nur auf Entwürfe.
- Kundenfähige Leistungsnachweise (Rapport-PDF, Kundenansicht zur Unterschrift) enthalten nie kaufmännische Positionen, Verkaufspreise oder Kosten. Tagesbericht-PDFs enthalten keine Kostensätze und keine Materialanforderungen.
- Verbindliche PDFs (eingereichte Rapporte, abgeschlossene Aufmaße) über `DocumentArchive` je fachlichem Stand (`source_sha256`) einmal erzeugen und danach unverändert ausliefern; nie überschreiben. Entwürfe werden nicht archiviert.
- Bestätigungsarten von Rapporten: `signature` (Unterschriftsbild), `returned_document` (hochgeladenes Original), `manual` (ohne Nachweis, ausdrücklich gekennzeichnet). Eine Unterschrift wird nur mit passender `submittedSha256` angenommen; jede Bestätigung ist einmalig und per CHECK an `submitted_sha256` gebunden. „Versendet“ (`confirmation_requested_*`) ist keine Bestätigung.
- Nachweise und archivierte PDFs liegen unter `APP_DOCUMENTS_PATH/work-reports/<rapport>/` bzw. `measurements/<aufmaß>/`, Auslieferung nur über geschützte Routen (`FileResponse`). Rücklauf-Upload und „versendet“ erfordern `workreports.process`; Unterschrift erfassen dürfen Ersteller und Büro.

### 4.15 Bestellungen (Phase 3.4.1, vorgangsorientiert seit 3.4.1.1)

- Eine Bestellung ist Beschaffung beim Lieferanten: intern (Entwurf → „Bestellen“ mit archiviertem PDF je Fassung) oder extern erfasst (sofort „Bestellt“, ohne Pflicht zu Positionen). Zwei getrennte Anlegedialoge; Lieferanten können darin mit demselben Stammdatenmodell (`MasterDataService::createSupplier`, keine Doppelanlage gleichen Namens) angelegt werden. Eine Übernahme aus Materialanforderungen ist bewusst gestrichen und darf nicht wieder eingeführt werden.
- Nach dem Bestellen folgen unveränderliche Ereignisse: `purchase_order_confirmations` (genau eine `is_current`), `purchase_order_deliveries`, `purchase_order_invoices` (Belegarten), `purchase_order_payments`. `delivery_status`/`payment_status` sind abgeleitet (Status des zuletzt erfassten Ereignisses); `invoiced_net_total` ist abgeleitet. Alles wird in `purchase_order_history` protokolliert, ohne Beträge im Text.
- Kostenwirkung der Belege ausschließlich über `Domain\Purchase\PurchaseCostCalculator`; Belege nie löschen (Korrektur über Gutschrift/Stornobeleg). Ist-Kosten: `actual_net_total` **oder** Belege – nie beides. Ursprünglicher Bestellwert, bestätigter Wert und Ist-Kosten bleiben getrennt. Kosten je Auftrag nur über `PurchaseOrderService::costsByOrder`. Gespeicherte Verteilungen ≤ Ist-Kosten; sinken die Ist-Kosten später, wird die Verteilung als ungültig gekennzeichnet (`allocationExceeded`, Verlauf), nie still gekürzt.
- Ausgegebene PDFs (`kind = own_order`) und Belege von Vorgängen nie überschreiben oder löschen.
- Rechte: `purchases.read`/`purchases.write`; Beträge, Preise, Belege und Zahlungen zusätzlich `costs.read` (serverseitig gefiltert). Dateien unter `APP_DOCUMENTS_PATH/purchase-orders/<bestellung>/`.

### 4.16 Dokumente und Anhänge (Phase 3.4.2)

- Calight ist kein DMS. Fachdokumente bleiben in ihren Modulen; `DocumentService` liefert nur eine Leseprojektion mit Links auf die Download-Routen der Module. Keine Kopien, keine Verschiebung bestehender Dateien.
- Allgemeine Anhänge: `attachments` + `attachment_links` (Kunde, Ansprechpartner, Objekt, Angebot, Auftrag; Objektdokumente erscheinen nicht beim Kunden); Datei einmal unter `attachments/JJJJ/MM/<uuid>.<ext>`.
- Rechte: `documents.read` für Übersicht und Dokumentbereiche; je Quelle zusätzlich das Leserecht des Fachmoduls (Lieferantenrechnungen und Bestell-PDFs `costs.read`). Anhänge nur sichtbar, wenn **alle** zugeordneten Objekte lesbar sind; Schreiben erfordert Schreibrecht auf jedes Ziel. Neue Dokumentquellen (z. B. Lieferscheine) als weitere Methode in `DocumentRepository`/`DocumentService` ergänzen.

### 4.17 Zeiterfassung (Phase 3.4.3)

- **Zentrale Stundenbasis (Migration `0037`):** `time_entries` ist die einzige maßgebliche Basis tatsächlich geleisteter Mitarbeiterstunden. Herkunft `source_kind` = `work_report` (je Rapport-Stundenposition genau eine Buchung, `work_report_labor_id` UNIQUE), `daily_report` (`daily_report_entry_id` UNIQUE) oder `manual`. Berichtsbuchungen pflegt ausschließlich `ReportTimeBookings` in der Transaktion des Berichtsdienstes; ihre Dauer kommt aus dem Bericht und ist in der Zeiterfassung nicht änderbar. Ergänzt werden nur Beginn/Ende/Pause (Ende − Beginn − Pause muss exakt passen, DB-CHECK), Reisezeit (Teil der Nettozeit), Einsatzart und Einsatzort (Freitext `time_entries.work_location`, Migration `0049`). Ändern sich Dauer, Datum oder Mitarbeiter im Bericht, werden ergänzte Uhrzeiten entfernt (nie erfunden). **Manuelle Buchungen benötigen immer Beginn und Ende** (serverseitig, Desktop und mobil). Nur Stunden aus Tagesberichten und Rapporten dürfen ohne Uhrzeiten bestehen (`start_time/end_time` NULL); die Betriebseinstellung `time_tracking.times_optional` („Berichtsstunden ohne Uhrzeiten erlauben“, `operational_settings`, nur `operations.manage`) bestimmt, ob solche Berichtsbuchungen vollständig sind. Weitere Tabellen: `time_day_details`, `time_private_trips`, `time_expenses` (Beleg unter `expenses/`). Die frühere Quellenwahl und die Altfallangaben wurden mit Migration `0038` entfernt; es gibt keine konkurrierenden Stundenquellen. **Rapporte, Tagesberichte und manuelle Zeiterfassung erzeugen gemeinsam genau eine zentrale Ist-Stundenbasis.** `daily_reports.labor_counts_for_order`/`labor_assigned_*` bestehen nur noch aus Schemagründen und werden nicht ausgewertet. Keine Lohn-, Steuer- oder vollständige Reisekostenabrechnung. Tagesanteile über Mitternacht nur über `TimeTrackingService::split` (ohne Uhrzeiten: ganz am Buchungstag).
- **Einreichung und Festschreibung (Migration `0042`):** Verbindlich ist der Status je Mitarbeiter und Kalendertag (`time_day_locks`: ohne Eintrag offen, `submitted`, `approved`, `reopened`). Woche (ISO-KW) und Monat sind Sammelaktionen (`TimeApprovalService`): Eine Einreichung sperrt die noch offenen bzw. geöffneten Tage ihres abgeschlossenen Zeitraums – auch arbeitsfreie; bereits eingereichte/festgeschriebene Tage bleiben unverändert. Die Sperre greift **zentral per Datenbank-Trigger** auf `time_entries` (alter und neuer Tag, Folgetag über Mitternacht, auch Kaskaden aus Tages- und Rapportpositionen), `time_day_details` und `time_expenses`; der Abbruch `calight_time_locked` wird in `Application` zu einer 422-Meldung. Auch Büro und Administrator müssen zuerst wieder öffnen. Prüfungen: Sperrfehler (Überschneidungen, fehlende Pflicht-Uhrzeiten, ungültige Intervalle/Reisezeit, inkonsistente Berichtsbuchungen, Stunden aus normalen Rapportentwürfen, unzulässiger Zeitraum) verhindern Einreichung und Festschreibung; Warnungen (Tagesarbeitszeit, Pausen, ununterbrochene Arbeitszeit, Ruhezeit, Sonn-/bundesweite Feiertage, leere Werktage, fehlende Zuordnung, Uhrzeiten fehlen, Reiseangaben, offene Korrekturentwürfe) muss das Büro gesammelt bestätigen. Grenzwerte sind Betriebseinstellungen (`time_limits.*`). Festschreibung erzeugt atomar einen unveränderlichen PDF-Stundennachweis mit festem Datenstand (`time_statements`, Trigger gegen Änderung/Löschung, Datei unter `time-statements/<Mitarbeiter>/`); ein vollständig über Wochen festgeschriebener Monat erhält automatisch seinen Monatsnachweis. Wiederöffnen/Zurückgeben nur mit Begründung (`time_lock_events`); betroffene Wochen- und Monatsnachweise werden „ersetzt“, nach erneuter Festschreibung entsteht die nächste Revision.
- **Reisekosten und Auslagen (Migration `0043`):** Je Mitarbeiter und Tag (`time_day_details`): Kategorie der Auswärtstätigkeit (`none`, `single_short`, `single_long`, `arrival`, `full`, `departure`), Inland/Ausland, optionale Abwesenheitsdauer, Übernachtung, gestellte Mahlzeiten, Einsatzort, Bemerkung. Mehrere dienstliche Privat-Pkw-Fahrten je Tag (`time_private_trips`: Kilometer, Strecke, Zweck, optional Auftrag ODER Kostenstelle). Auslagen unverändert (`time_expenses`, ein Belegspeicher). Die Verpflegungspauschale ist ein **rechnerischer Referenzbetrag** (`TravelAllowance`): ausschließlich aus Kategorie, Mahlzeiten und Betriebseinstellungen (`travel.*`, Standard nach § 9 EStG: 14/14/28/14 €, Kürzung 20/40/40 % der vollen Tagespauschale, nie negativ, Cent-Arithmetik), **nie aus der Arbeitszeit**; Ausland wird dokumentiert, aber nicht berechnet. Kilometerbetrag = km × `travel.km_rate`. Keine Beträge in PHP/JS verdrahten, keine Auszahlung oder Lohnbuchung. Alle Reiseangaben unterliegen der Tagessperre (Trigger) und erscheinen mit Summen im festgeschriebenen Nachweis (Werte zum Zeitpunkt der Festschreibung).
- **Abwesenheiten (Migration `0044`):** `time_absences` je Mitarbeiter und Tag: Urlaub, Feiertag, Krankheit, Zeitausgleich, Arbeitsfrei, Sonstige – ganztägig (ohne Stundenzahl, keine angenommene Sollzeit) oder mit konkreter Dauer. Streng getrennt von `time_entries`: keine Addition zu Ist-Stunden, kein Auftrag/keine Kostenstelle, keine Arbeitszeitgrenzen, keine Auftragskosten; keine Diagnosen. Dokumentierte Abwesenheit unterdrückt den Fehlzeit-Hinweis; ganztägig Urlaub/Krankheit mit Arbeitszeit ergibt den Hinweis `absence_conflict`; Feiertag mit Arbeit ist zulässig. Feiertage trägt der Mitarbeiter selbst ein (keine Feiertagsverwaltung). Auswertung getrennt (ganztägig in Tagen, stundenweise in Stunden); Abwesenheiten stehen in Snapshot und PDF-Nachweis und unterliegen der Tagessperre (Trigger). **Nicht** vorgesehen: Urlaubsanspruch, Anträge, Sollzeiten, Arbeitszeit-/Überstundenkonten, Lohnfortzahlung.
- **Erfassung und Einreichung:** Tätigkeitsarten entfallen (neue Blöcke `activity = 'work'`, Unterscheidung über Auftrag/Kostenstelle und Bemerkung). Der Dialog bietet „Arbeitszeit“ oder „Abwesenheit“. Einreichen ist ab dem letzten Kalendertag des Zeitraums möglich und erfordert die Bestätigung der Vollständigkeit (`confirmComplete`). Fehlzeit-Hinweise gibt es nicht für zukünftige Tage. Sperrfehler und Warnungen tragen ihr Datum und werden im Kalender am Tag angezeigt.
- **Prüflogik (Stand Abschlussreview):** Alle Arbeitszeit-Hinweise stammen ausschließlich aus `TimeApprovalService::check` mit den konfigurierbaren Grenzwerten; die früheren festen Tagesprüfungen (10 h, 11 h) sind entfernt. Feiertage werden manuell als Abwesenheit eingetragen; der eingebaute bundesweite Kalender dient nur als Hinweisquelle (Feiertagsarbeit, Hinweis „bitte eintragen“) und unterdrückt keine Fehlzeit-Hinweise.
- Ist-Stunden eines Auftrags ausschließlich über `TimeTrackingService::actualHoursForOrder` bzw. für die Auftragsdetailseite `DailyReportService::orderHours` (gesamt, festgeschrieben, vorläufig, je Herkunft, Ist-Lohnkosten) aus der zentralen Basis: alle Buchungen mit diesem Auftrag (alle Herkünfte, jede genau einmal). Keine zusätzliche Summierung aus den Berichtstabellen. Korrekturrapporte: Nur die gültige Fassung hat Buchungen; der Zustand „ersetzt“ (`superseded_by_id`) ist reguläre Fachlogik. Allgemeine Zeiten ohne Auftrag werden nie einem Auftrag zugeschlagen. Auslagen und Kilometer werden nicht bewertet.
- Rechte: `timesheet.own` (eigener Mitarbeiterdatensatz über `employees.user_id`, nur aktiv, Techniker nur freigegebene Aufträge), `timesheet.manage` (alle Mitarbeiter, Korrektur, Auswertung). Kostensatz-Snapshots nur mit `costs.read`.

### 4.17a Allgemeine Kostenstellen und gemeinsames Kostenziel (Migration `0039`)

- `cost_centers` (Stammdaten → Kostenstellen): dauerhafte, eindeutige Nummer ohne Jahresbezug (z. B. `K100`, Eindeutigkeit ohne Groß-/Kleinschreibung), Bezeichnung, Beschreibung, aktiv/inaktiv. Verwendete Kostenstellen werden nie gelöscht, nur deaktiviert; deaktivierte bleiben in bisherigen Zuordnungen und Auswertungen. Pflege nur mit `cost_centers.manage` (Administratoren), Übersicht mit `master_data.read`, Beträge nur mit `costs.read` (`CostCenterService`). Die Beispielliste K100–K190 liegt in `config/cost-center-template.json` und wird nur auf ausdrücklichen Wunsch übernommen (idempotent, vorhandene Nummern unverändert); keine automatische Anlage.
- **Grundregel:** Jede Arbeitszeitbuchung und jede kostenrelevante Zuordnung hat höchstens ein Kostenziel – `order_id` ODER `cost_center_id` (DB-CHECK). Betroffen: `time_entries` (manuelle Buchungen und – seit `0040` – Tagesberichtstunden, die dem Kostenziel ihres Berichts folgen; Rapportstunden nie, DB-CHECK), `daily_reports` (`0040`: Auftrag ODER Kostenstelle ODER keines; der Kunde ist optional (seit `0041`) und kein Kostenziel; Zielwechsel über `DailyReportService::assignOrder`, protokolliert in `daily_report_order_events` inkl. Kostenstelle), `time_expenses`, `purchase_orders` und `purchase_order_allocations` (je Verteilzeile genau ein Ziel). Auftrags-Ist-Stunden und Auftragskosten berücksichtigen nur `order_id`.
- **Gemeinsames Suchfeld „Auftrag / Kostenstelle“:** `CostTargets` liefert die Auswahl (Aufträge mit den Freigaberegeln des Fachmoduls plus Kostenstellen, ohne Beträge) und prüft die Auswahl einheitlich (neu nur aktive Kostenstellen, nie beides). Im Client `Calight.costTargetOptions/costTargetSelect/parseCostTarget` auf Basis von `searchableSelect`; der Wert trägt Typ und ID (`order:<id>`/`cost_center:<id>`), nie wird anhand des Nummernpräfixes entschieden.
- Keine Buchhaltung: keine Konten, Steuern, Umlagen, Zuschläge oder Kostenstellenhierarchie. Bestellkosten je Kostenstelle nutzen dieselbe Ist-Kosten-Regel wie Aufträge (`PurchaseOrderService::actualCostOf`).

### 4.17b Module (Einstellungen → Module)

- Zentrale Registrierung ausschließlich in `Application\ModuleService` (Definitionen, Routenpräfixe `ROUTES`, offene Vorgänge). Keine Modulprüfungen anhand verstreuter Listen in Controllern, Templates oder JavaScript; Templates nutzen `$moduleEnabled('<schlüssel>')` bzw. `$modules`.
- Module: `core` (immer aktiv), `work_tracking`, `procurement`, `billing` (Abrechnung, seit 5.2, standardmäßig aktiv); `job_costing`, `carddav` („CardDAV-Anbindung“), `calendar`, `accounting` („Buchhaltungsanbindung“, früher `lexware`) sind vorgesehen, aber nicht aktivierbar, bis sie implementiert sind. Die lokale Kontaktverwaltung gehört zum Basissystem.
- Persistenz `operational_settings` (`modules.<schlüssel>` = 1/0), ohne Eintrag aktiv. Ändern nur mit `operations.manage`. Migrationen laufen unabhängig von Modulen.
- Modul **und** Berechtigung müssen erfüllt sein. `Application::handle` lehnt schreibende Aufrufe deaktivierter Module mit 409 ab; lesende Aufrufe (historische Daten, Archiv-PDFs) bleiben erlaubt. Neue Routen eines Moduls MÜSSEN in `ModuleService::ROUTES` liegen; modulübergreifende Erzeugung zusätzlich im Dienst prüfen (Vorbild `MaterialRequestService::assertEnabled`).
- Deaktivierung löscht oder ändert nie Daten und ist auch bei offenen Vorgängen möglich, die `openItems` aufführt und die ausdrücklich bestätigt werden müssen (`confirmOpen`). Keine automatischen Abschlüsse, Freigaben oder Stornierungen; nach Wiederaktivierung geht die Bearbeitung regulär weiter. Eine technische Sperre ist nicht nötig (atomarer Schalter, Fachänderungen in eigenen Transaktionen mit den bestehenden Sperren).
- Dynamische Oberflächen: Das Layout setzt auf Seiten deaktivierter Module `data-module-readonly`; Skripte blenden Aktionen über `Calight.moduleReadOnly` bzw. `Calight.readOnly(daten)` (alle `can*`-Kennzeichen false) aus. Einstellungen deaktivierter Module (`OperationalSettingsService::GROUP_MODULES`) werden ausgeblendet, nicht gelöscht.
- Kostenstellen: sichtbar und pflegbar, solange Arbeitserfassung oder Beschaffung aktiv ist. Lieferanten und Mitarbeiter sind gemeinsame Stammdaten.

### 4.19 Mobiles Monteurs-Frontend (Phase 3.4.4, Migration `0046`)

- Eigenständiges Frontend unter `/mobile/` in derselben Anwendung (Routen in `Http\MobileController`, Layout `templates/layout/mobile.php`, Seiten `templates/mobile/`, Assets `mobile.css`/`mobile.js`/`mobile-sw.js`). Keine zweite Fachlogik, Datenhaltung, Authentifizierung oder Instanz; Bürooberfläche bleibt unverändert nutzbar.
- Lesende Projektionen ausschließlich über `Application\MobileWorkspace`, das die bestehenden Dienste aufruft und nur ausführungsrelevante Felder weitergibt. **Keine Preise, Summen, Kostensätze oder Kalkulationsdaten** in mobilen Seiten – unabhängig von der Rolle. Neue mobile Ansichten müssen diese Projektion erweitern, nicht Rohdaten der Dienste ausgeben.
- Die Oberfläche ist keine Sicherheitsgrenze: neue mobile Routen in `AuthorizationPolicy` mit den bestehenden Rechten einordnen; Datensatz- und Modulregeln bleiben in den Fachdiensten bzw. `ModuleService` (z. B. `/mobile/times` gehört zu `work_tracking`). Auftragsfreigabe für Techniker zentral über `OrderService::readableDetail`.
- Einstieg: `Application\UserInterface` (Monteure immer mobil; Büro/Administratoren nach `users.preferred_interface`, Standard Büro; Wechsel nur mit `interface.switch`; optional `APP_MOBILE_HOST`). Keine Weiterleitung nach Bildschirmgröße.
- PWA: Manifest und Service Worker unter `/mobile/` (öffentlich, ohne Daten). Der Service Worker speichert nichts; mobile Seiten senden `Cache-Control: no-store`. Spätere Offline-Entwürfe (IndexedDB) erfordern eine eigene Entscheidung zu Benutzerwechsel, Abmeldung und Löschung; nie Zugangsdaten oder dauerhafte Tokens lokal ablegen.
- Materialbedarf und Aufmaße mobil: `/mobile/material-requests` (Bausteine `CalightMaterialRequests`) und `/mobile/measurements` (Editor `measurement-detail.js` im mobilen Layout, `$mobile` im Template). Aufmaß-PDFs: preisfreier Aufmaßnachweis `/api/measurements/{id}/proof-pdf` (`measurements.read`, `MeasurementPdfService::proof`) und bewertetes Aufmaß `/pdf` nur mit `commercial.read`.
- Tagesberichte und Rapporte mobil (Phase 3): eigene Übersichten (`/mobile/daily-reports`, `/mobile/rapports`), Bearbeitung mit denselben Editoren und Templates wie im Büro (`$mobile`-Flag im Template, `Calight.ui`/`Calight.paths` im Skript). Gemeinsame Editoren dürfen keine festen Büropfade enthalten; Büroaufgaben (Festschreiben, Rückgabe, Storno, kaufmännische Bearbeitung, Rücklauf, Auftragszuordnung) erscheinen mobil nicht. Anlegedialoge liegen als `CalightDailyReports.create` und `CalightWorkReports.openCreateDialog` vor und werden nicht dupliziert.
- Persönliche Zeiterfassung mobil (Phase 2, `/mobile/times`, `assets/mobile-times.js`): reiner Client der API `/api/time-tracking/*` ohne eigene Rechen-, Prüf- oder Sperrlogik; nur der über `employees.user_id` zugeordnete Mitarbeiter (`TimeTrackingService::ownEmployee`), keine Mitarbeiterauswahl, keine Zuordnung über Namen, keine Bürofreigaben. Mobile Formulare für Tagesberichte, Rapporte, Material und Aufmaß folgen; bis dahin verweisen Einstiege auf die vorhandenen responsiven Seiten (`create_for`, Auftragsreiter).

### 4.18 Fachliche Abgrenzung späterer Module

Folgende Punkte sind Zielbild, soweit nicht durch aktuelle Migrationen/Code implementiert:

- **Tagesbericht:** interne Dokumentation tatsächlicher Arbeiten und Termine; kein abrechenbarer Leistungsnachweis. Ein Auftrag ist optional, auch dauerhaft. Die organisatorische Zuordnung zu einem Auftrag ist nicht gleichbedeutend mit der Zuordnung seiner Zeiten als Auftragskosten.
- **Rapport (Abgrenzung):** abrechenbarer Leistungsnachweis; neue eingereichte Rapporte benötigen einen Auftrag (siehe 4.13).
- **Aufmaß:** seit Phase 3.3 implementiert (siehe 4.12); Nachweis ausgeführter Mengen vereinbarter Leistungen, keine Rechnung und kein Materialverbrauch. Die PDF-Ausgabe folgt in Phase 3.2.3.
- **Rapport:** seit Phase 3.4 implementiert (siehe 4.13); Nachweis abrechenbarer Regieleistungen, nicht identisch mit internen Zeiten. PDF, Unterschrift und Übermittlung folgen in Phase 3.2.3.
- **Nachkalkulation (Phase 6):** späterer Soll-Ist-Vergleich aus unveränderlichen Grundlagen, Ist-Kosten und der Erlösseite aus Phase 5.
- **Abrechnungsmanagement (Phase 5, Konzept `docs/BILLING_CONCEPT.md`; umgesetzt sind 5.1 Statustrennung, 5.2 Abrechnungsverwaltung (Abschnitt 19), 5.2.1 (Abschnitt 20) vorgezogen 5.4 Rapportabrechnung (Abschnitt 21) und 5.3 Korrekturen (Abschnitt 24)):** Abrechnungsvorbereitung, Schutz vor Doppelabrechnung, Referenzen auf extern erstellte Belege (beliebige Buchhaltungssoftware oder manuell) einschließlich Korrekturen und kaufmännischer Abschluss. Eigene Rechnungsstellung nur optional über das Modul `invoicing` (Phase 5.7.3, siehe unten); keine Faktura im Sinne einer Buchhaltung, keine Zahlungsbuchhaltung.
- **Abrechnungen (Phase 5.2, Migration `0067`):** `billings` (Status `draft` → `prepared` → `booked`, `prepared` → `discarded`; Nacherfassung `draft` → `booked` mit Herkunft `recorded`), `billing_lines`, `billing_events` (unveränderlich), `billing_files` (nie gelöscht, nur `current` → `replaced`). Ab dem Vorbereiten unveränderlich (Trigger `calight_billing_immutable`); Entwürfe ohne Nummer, Nummer (`ABR`) beim Vorbereiten bzw. Erfassen. Alle Kennzahlen ausschließlich über `Domain\Billing\BillingCalculator`; unbekannte Werte sind `null`, nie 0 €; offene Leistungen werden in 5.2 nicht berechnet. Betragsabweichungen nur mit Begründung [E5]; gleiche Rechnungsnummer (ohne Groß-/Kleinschreibung, je `external_system`/`external_issuer`, seit `0068`) nie zweimal, abweichende Trennzeichen nur Hinweis mit Bestätigung; Berichtigungen nur mit Begründung und Vorher-/Nachher-Verlauf. Vorbereitete Abrechnungen sperren den kaufmännischen Abschluss (`calight_billing_prepared_open`); an abgeschlossenen Aufträgen keine neuen Abrechnungen, aber Nacherfassung von Belegen bis zum Abschlussdatum ohne Wiedereröffnung. Altbestand (`orders.billing_review_required`) gilt bis zur Prüfung als „Abrechnungsstand ungeprüft“. Rechte `billing.read`/`billing.write` immer zusammen mit `commercial.read`; Monteure ohne Zugriff, auch nicht über Dokumentenübersicht oder Direktlinks. Rechnungsempfänger über die zentrale Geschäftspartnerauswahl (Zweck `billings`), Snapshot beim Vorbereiten/Erfassen. Seit 5.2.1: Rechnungsanschrift über `BusinessPartnerInfo::billingAddress` (Lieferadressen nie automatisch), Versionskonflikte als HTTP 409 (`BillingConflictException`), bei deaktiviertem Modul nur noch Erfassen/Verwerfen vorbereiteter Abrechnungen; Anforderungen für 5.4 in `docs/BILLING_CONCEPT.md` Abschnitt 20.
- **Eigene Rechnungen (Phase 5.7.3, Migration `0082`, `Application\InvoiceService`, `Domain\Billing\InvoiceDocument`, `Application\InvoicePdf`):** optional über das Modul `invoicing` (setzt `billing` voraus, standardmäßig aus). Eine eigene Rechnung ist die vorbereitete Abrechnung, gebucht über `BillingService::book()` mit eigener Nummer (`external_issuer` leer, `external_system` „Calight“); keine zweite Abrechnungslogik. Beträge nur aus der vorbereiteten Abrechnung bzw. der festgeschriebenen Leistungsaufstellung; Umsatzsteuer je Betrag kaufmännisch gerundet, in der Schlussrechnung Steuer der Gesamtleistung minus Steuer jeder früheren Rechnung und jedes vereinnahmten Abschlags. Steuerbehandlungen `standard`, `reverse_charge` (§ 13b), `small_business` (§ 19) – keine 0-%-Sätze, keine automatische Einordnung. Nummer, Buchung, Festschreibung (`billing_invoices`, unveränderlich per Trigger) und PDF-Ablage (`generated_documents`, Typ `billing`) in einer Transaktion; Vorschau ohne Nummer. Korrektur/Storno nur als eigener Beleg (`InvoiceService::correct` → `BillingService::correct(..., ownIssue: true)`), nie über „Referenzdaten berichtigen“; der Begriff „Gutschrift“ wird für eigene Belege nicht verwendet. Bei deaktiviertem Modul bleiben Originale abrufbar und Korrekturen möglich. Keine Aussage über Rechtskonformität in Oberfläche oder Doku.
- Artikelgenauer Materialverbrauch, Lager und Wareneingang sowie CardDAV sind noch keine implementierten Prozesse, solange Code und Migrationen nichts anderes zeigen. Die mobile Monteursoberfläche ist umgesetzt (siehe 4.19): Zeiterfassung, Tagesberichte, Rapporte mit Kundenunterschrift, Materialbedarf und Aufmaße werden mobil erfasst. Materialanforderungen und Berichtsanhänge sind seit Phase 3.2.2 implementiert.

**Ein Tagesbericht ist kein Rapport. Ein Aufmaß ist keine Rechnung. Calight ersetzt keine Buchhaltung; eigene Rechnungen sind eine optionale PDF-Ausgabe vorbereiteter Abrechnungen.** Künftige Module dürfen diese Datenarten nicht aus Bequemlichkeit vermischen.

## 5. Sicherheit, Rechte und Konkurrenzschutz

### Rollen und Berechtigungen

`Security\RolePermissions` definiert feste Gruppen:

- `admin`: alle Rechte (`*`);
- `office`: Kontakte (Kunden/Lieferanten), Objekte, Angebote, Aufträge, Stammdaten, Kosten, Einstellungen, Mitarbeiter und Berichte gemäß Matrix;
- `technician`: Dashboard, freigegebene Aufträge und Berichte; keine vertraulichen Kosten und keine verkaufsseitigen Werte (`commercial.read`).

Datenbankrollen sind ausschließlich `admin`, `office`, `technician` (CHECK-Constraint). Die frühere Rolle `employee` hat seit SEC-002 (vor 1.0.0) keinerlei Rechte mehr; unbekannte Rollen erhalten nie Rechte (deny by default).

Verbindliche Regeln:

- `AuthorizationPolicy` ist die zentrale HTTP-Rechtematrix. Neue Routen MÜSSEN dort passend eingeordnet werden.
- Servicebezogene Zusatzregeln, etwa „Techniker nur eigene Berichte“, bleiben serverseitig im zuständigen Service.
- UI-Ausblendung ist Komfort, niemals Sicherheitsgrenze.
- Fehlende Rechte liefern für APIs HTTP 403 mit „Keine Berechtigung“.
- `ConfidentialDataFilter` und gezielte Response-Filter schützen Kosten, Deckungsbeiträge und Kalkulationsdetails. Neue Listen-/Export-APIs müssen auf Datenlecks geprüft werden.
- Auftragssichtbarkeit für Monteure ausschließlich über `Infrastructure\Persistence\OrderVisibility` (SQL-Bedingung `condition()` bzw. `visible()`/`visibleIds()`, im Repository `OrderRepository::visibleTo`): freigegeben (nicht „Offen“) UND (Einstellung `orders.technician_visibility` = alle freigegebenen ODER Mitarbeiter über `order_employees` zugeordnet). Keine eigenen Status- oder Zuordnungsprüfungen in Diensten, Controllern oder JavaScript. Eigene Vorgänge (Ersteller) bleiben unabhängig davon erreichbar. Tests, die die bisherige Freigaberegel ohne Zuordnung prüfen, setzen `TestCase::useReleasedOrderVisibility`.
- Verkaufsseitige Werte (Einzelpreise, Auftrags-/Nachtragssummen, Aufmaßbeträge, Auftragsgrundlage) nur mit `commercial.read` (Büro, Administratoren). Ohne dieses Recht filtern Controller die Antworten mit `ConfidentialDataFilter::salesValues` (Werte null, Summentabellen leer); PDFs mit Preisen erfordern das Recht in `AuthorizationPolicy`. Monteure sehen Leistungsbeschreibungen, Mengen, Einsatzorte und notwendige Kontaktdaten, nie Preise, Summen, Kostensätze oder Kalkulationsdaten.
- Keine parallele improvisierte Rollenmatrix in Controller oder JavaScript anlegen.
- **Standard-Verweigern (Systemaudit F-03):** Pfade ohne Regel in `AuthorizationPolicy` liefern `AuthorizationPolicy::UNREGISTERED`, das `RolePermissions` keiner Rolle erlaubt (auch nicht Administratoren). Öffentlich sind ausschließlich `AuthorizationPolicy::PUBLIC_PATHS`. `RouteAuthorizationTest` gleicht alle registrierten Routen ab; eine neue Route ohne Regel lässt die Tests fehlschlagen.

### Authentifizierung und Konten

- Bestehende Session-Authentifizierung weiterverwenden, keine zweite Authentifizierung einführen.
- Nur aktive Benutzer können angemeldet bleiben; `Application::handle` aktualisiert Sitzungsrolle/-name aus der Datenbank.
- Anmeldedrosselung (`Security\LoginThrottle`, Migration `0052`, Systemaudit F-04): je Benutzerkennung 5, je Quell-IP 20 Fehlversuche in 15 Minuten, dann zeitlich begrenzte Sperre mit einheitlicher Meldung; Versuche werden vor der Passwortprüfung erfasst (parallel sicher), protokolliert ohne Passwörter (nur Hash des Benutzernamens). Proxy-Header nur von `APP_TRUSTED_PROXIES`.
- Login regeneriert die Session-ID. Cookies sind `HttpOnly`, `SameSite=Lax` und bei `APP_SECURE_COOKIES=1` sicher.
- Passwörter werden mit PHP `password_hash`/`password_verify` verwaltet; CLI-Mindestlänge ist acht Zeichen.
- Das letzte aktive Administratorkonto darf nicht deaktiviert oder herabgestuft werden.
- Benutzerkonten werden über `UserAccessService` verwaltet (Einstellungen → Benutzerkonten, `users.manage`): nie löschen, nur deaktivieren; eigene Rolle/eigenen Aktivstatus nicht ändern; Passwortwechsel und Deaktivierung erhöhen `users.session_version` und beenden damit bestehende Sitzungen (Prüfung in `Application::handle`); Änderungen in `user_account_events` protokollieren, nie Passwörter oder Hashes.
- Mitarbeiter und Benutzerkonten bleiben getrennt (1:1 über `employees.user_id`, nie über Namen). Gemeinsame Anlage nur transaktional über `EmployeeService` mit `UserAccessService::createWithinTransaction`.
- Zugangsdaten, Hashes und Sessions dürfen weder geloggt noch exportiert werden.

### CSRF, Validierung und SQL

- Jede zustandsändernde Browser-/API-Anfrage benötigt den bestehenden CSRF-Schutz. JSON-APIs verwenden üblicherweise `X-CSRF-Token`.
- Eingaben serverseitig validieren; `required`, Clientprüfungen und Modale verbessern nur die Bedienung.
- SQL-Werte über vorbereitete PDO-Abfragen binden. Keine Nutzereingaben in SQL konkatenieren.
- HTML über `$escape` ausgeben. Nur bewusst erzeugtes, geprüftes Markup darf ungeescaped sein.
- API-Fehlercodes unterscheiden: 401 Anmeldung, 403 Rechte, 409 Fach-/Versionskonflikt, 419 CSRF, 422 Validierung, 423 Sperre, 428 fehlende Vorbedingung, soweit bestehender Vertrag.

### Bearbeitungssperren und ETags

- Angebotsentwürfe verwenden eine kurzlebige serverseitige Bearbeitungssperre (`document_locks`, derzeit 120 Sekunden).
- Nur der Eigentümer mit gültigem Lock-Token darf schreiben; aktive Bearbeitung verlängert die Sperre. Abgelaufene Sperren dürfen nicht dauerhaft blockieren.
- Nur Administratoren dürfen eine fremde Sperre bewusst übernehmen. Die eigene Sperre ist kein Übernahmefall.
- Sperren gelten pro Dokument, niemals pauschal für den gesamten Auftrag.
- ETag/`If-Match`, Datenbankversion und Dateisperre bleiben zusätzlicher Optimistic-Locking-Schutz. Eine Bearbeitungssperre ersetzt ETags nicht.
- Tagesberichte verwenden Versionsprüfung, damit mehrere Benutzer verschiedene Berichte desselben Auftrags parallel bearbeiten können.

## 6. Datenbank, Dateien und Migrationen

- SQLite-Verbindungen aktivieren Fremdschlüssel, `busy_timeout=5000` und WAL-Modus.
- Migrationen sind lexikografisch sortierte, versionierte SQL-Dateien in `app/migrations`; `schema_migrations` protokolliert jede Anwendung.
- Seit der Konsolidierung vor 1.0.0 ist `0001_initial` die Grundmigration. Sie ist eingefroren; sie und jede spätere veröffentlichte Migration sind **unveränderlich**. Neue Schemaänderungen ausschließlich als nächste Migration (nach `0002_cleanup` also `0003_…`). Verweise auf Migrationsnummern 0001–0085 in Dokumentation und Kommentaren beziehen sich auf die Entwicklungsmigrationen im Git-Stand `legacy-migrations-0085` (`f1efcb8`).
- Entwicklungsdatenbanken mit den Migrationen 0001–0085 verweigert `migrate`; sie werden einmalig und geprüft mit `db:adopt-baseline` übernommen (`docs/migrations.md`). Keine weiteren Übergangs- oder Übernahmewege für Altstände einführen.
- Migrationen müssen in einer Transaktion laufen, vorhandene Daten übernehmen und Fremdschlüssel/Indizes/Checks bewusst behandeln.
- Für komplexe Tabellenneubauten unter SQLite bestehende Beziehungen, Self-References und `PRAGMA defer_foreign_keys` prüfen; Migration `0018` (Git-Stand `legacy-migrations-0085`) ist ein relevantes Beispiel.
- Referenz für Tabellenneubau und Bereinigung ist `0002_cleanup`: `-- calight:foreign-keys-off`, neue Tabelle anlegen, kopieren, Anzahl prüfen, alte Tabelle löschen, umbenennen; Indizes und Trigger wörtlich neu anlegen, auch Trigger anderer Tabellen, die auf die umgebaute Tabelle verweisen (sonst scheitert das Umbenennen). Strukturen mit Daten nie stillschweigend entfernen: zu Beginn per benannter CHECK-Bedingung einer temporären Prüftabelle abbrechen, damit die ganze Transaktion verworfen wird.
- Keine produktive Datenbank löschen, zurücksetzen, leeren oder als Experiment migrieren.
- Migrationen niemals eigenständig gegen eine produktive Installation ausführen. Nur den erforderlichen Befehl dokumentieren.
- Tests dürfen ausschließlich temporäre isolierte SQLite-Dateien und temporäre Angebotsverzeichnisse verwenden.
- Entwürfe, Snapshots und PDFs nicht durch Reparaturskripte stillschweigend verändern.
- Atomare Dateischreibweise, Prüfsummen und Transaktionsgrenzen bei kombinierten Datei-/DB-Vorgängen erhalten. Fehlschläge müssen aufräumen oder zurückrollen.
- Löschregeln bewusst wählen: Geschäfts- und Archivdaten meist `RESTRICT`; abhängige reine Bearbeitungsdaten nur bei fachlich sicherem Besitz `CASCADE`.
- Massenlöschungen ausschließlich über die Datenbereinigung (`SystemPurgePlanner`/`SystemPurgeService`, Migration `0050`, `docs/system-purge.md`): Vorschau mit Fingerabdruck, verpflichtende Sicherung, keine stillen Kaskaden, Produktivstatus sperrt dauerhaft. Neue Tabellen mit Geschäftsdaten müssen dort einem Bereich zugeordnet werden (`selectArea`, `TABLE_AREAS`, `TABLE_LABELS`, ggf. Dateispalten); neue Lösch- oder Unveränderlichkeitstrigger brauchen die Ausnahme `NOT EXISTS (SELECT 1 FROM system_purge_guard)`.

Vor jeder Migration sind Upgrade-Pfad, Datenübernahme, Downtime/Locking, eindeutige Indizes und Verhalten alter Datensätze zu prüfen.

## 7. Frontend- und UI-Konventionen

### Gemeinsame Bausteine

- `app/templates/layout/app.php`: Topbar, berechtigungs- und modulabhängige Sidebar, Modulhinweis, Flashmeldungen, globale Assets.
- `app/public/assets/app.css`: zentrale Variablen, Buttons, Karten, Tabellen, Formulare, Breadcrumbs, Badges, responsive Regeln.
- `app/public/assets/calight.js`: gemeinsame Fetch-/Form-/Format-Hilfen; vor neuer Logik prüfen.
- `app/public/assets/modal.js`: globales natives `<dialog>` mit Fokusmanagement, Tastaturbedienung, Validierung und Dirty-Guard.
- `app/public/assets/list-view.js`: persistenter Karten-/Tabellenumschalter und zugängliche Zeilen-/Kartennavigation.
- `app/public/assets/ui.js`: Lucide-Icon-Dekoration, Aktionsmenüs, globale Löschbestätigung und `Strg/Cmd+S`.
- `app/templates/partials/admin-nav.php`: gemeinsame vertikale Unternavigation für Stammdaten und Einstellungen (Gliederung, Rechte, Module zentral an dieser Stelle).
- `app/templates/layout/mobile.php`, `app/public/assets/mobile.css`, `app/public/assets/mobile.js`: Layout und Hilfen des mobilen Frontends (siehe 4.19); nutzen `app.css` und die globalen Helfer weiter.
- Lokale Lucide-SVGs liegen in `app/public/assets/icons/lucide`; keine CDN-Icons.
- Kontakte in Vorgängen: Kontaktkarte als PHP-Partial `app/templates/partials/contact-card.php` (liefert eine Funktion) und gleiches Markup per `Calight.contactCard`; Kunden-/Lieferantennamen über `Calight.partnerLink` (Links `/customers/{id}` bzw. `/suppliers/{id}` leiten mit Buchrechtprüfung auf den Kontakt).
- Startseite: `DashboardService` liest ausschließlich über die `page()`-Methoden der Fachdienste (gleiche Rechte, Sichtbarkeit und Filter wie die Modullisten) und für Abrechnungen über `BillingOverviewService::dashboard()` (dieselben Zeilen und Filter wie `/billings`, Phase 5.8.2); keine eigene Status- oder Berechnungslogik, keine Angebots-JSONs. Gestaltung in `docs/ui-guidelines.md`, Abschnitt „Übersicht (Startseite)“.

Vor einer neuen UI-Komponente vorhandene Helfer und CSS-Klassen durchsuchen und wiederverwenden.

Verbindliche Regeln für Buttons, Menüs, Suchfelder, Formulare, Status, Dialoge und responsive Darstellung stehen in [`docs/ui-guidelines.md`](docs/ui-guidelines.md). Seit der UI/UX-Überarbeitung (Dezember 2026) gilt das Designsystem „Werkbank“ (Tokens in `:root`, Abschnitt „Designsystem“ in den UI-Richtlinien): keine farbigen Randstreifen, keine Karten in Karten, Kennzahlen als Leiste, Anzahl in Abschnittsüberschriften. Rückmeldungen über `Calight.toast`/`Calight.notify` (Toasts), dauerhafte fachliche Hinweise als `.notice` im Kontext. Änderungen an `app.css` an der zuständigen Stelle vornehmen statt neue Überschreibungen anzuhängen. Stammdatensuche mit Vorschlägen nutzt `Calight.suggest`.

### Übersichts- und Detailseiten

Der aktuelle Standard aus Phase 3.2.1.2 gilt für Kunden, Objekte, Angebote, Aufträge und Tagesberichte:

- Übersichten nutzen die volle Inhaltsbreite für Suche, Filter, Sortierung und Ergebnisse.
- Kein dauerhaft sichtbares großes Erstellungs-/Bearbeitungsformular neben der Liste.
- Einheitlicher Seitenkopf mit Beschreibung und primärer „Neu“-Aktion.
- Kompakte Neuanlage im globalen Dialog; komplexe Bearbeitung auf eigener Detailseite.
- Tabellenansicht ist Desktop-Standard, Kartenansicht Mobil-Standard; bewusste Auswahl wird pro Benutzer/Modul in `localStorage` gespeichert.
- Karten und Tabellenzeilen dürfen den Datensatz öffnen. Redundante „Öffnen/Ansehen“-Aktionen vermeiden.
- Aktionen innerhalb klickbarer Zeilen müssen die Zeilennavigation stoppen.
- Bei vielen Nebenaktionen ein bestehendes Drei-Punkte-/Kontextmenü verwenden.
- Breadcrumbs sind echte Links; letzter Eintrag ist die aktuelle Seite. Listen-/Übersichtsseiten: `.page-heading` ohne Kasten und ohne Brotkrümel; Detailseiten: Brotkrümel außerhalb, darunter die Kopfkarte (`section.card.order-header-card`).
- Abschnittsüberschriften einheitlich (`.section-heading`, `.step-section-heading`) mit Icon im Kreis (`.section-icon`) statt Schrittnummern (der Angebotseditor behält seine nummerierten Abschnitte).
- Leere, Lade-, Fehler-, Erfolg- und deaktivierte Zustände müssen verständlich sein.

### Listenstatus, Pagination und Sortierung

Seit Phase 3.2.1.3 gilt für die fünf Übersichten:

- Suche, Filter, Sortierung und Pagination laufen **serverseitig**. Keine Liste lädt alle Datensätze, um im Browser zu filtern oder zu blättern.
- Backend: `Support\ListQuery` validiert Parameter (`q`, Modulfilter, `sort`, `dir`, `page`, `per_page` mit 10/25/50/100), `Infrastructure\Persistence\Paginator` baut Zähl- und Seitenabfrage. Jedes Repository definiert seine sortierbaren SQL-Ausdrücke als Whitelist (`*_SORTS` mit natürlicher Richtung) und einen eindeutigen Tie-Breaker. Nutzereingaben gelangen nur als gebundene Parameter in SQL.
- Listen-APIs antworten mit `{data: {items, total, page, perPage, pageCount, sort, dir}}`; zu große Seitenzahlen werden auf die letzte Seite begrenzt.
- Textsuche nutzt die in `ConnectionFactory` registrierte SQLite-Funktion `calight_fold()` für Unicode-gerechte Groß-/Kleinschreibung. Direkt erzeugte PDO-Verbindungen ohne diese Funktion können die Listensuche nicht ausführen.
- Werte aus Dokument-JSON, die gelistet oder sortiert werden (Angebotstitel und -nettosumme), werden in SQLite gespiegelt: `offers.list_*` wird über `list_etag` als veraltet erkannt und von `OfferService` beim Listenabruf aktualisiert. Für sortierbare Geldwerte nur zum Ordnen `CAST(... AS REAL)` verwenden; angezeigte Beträge bleiben exakte Dezimalstrings.
- Frontend: `CalightListView.createListPage` in `list-view.js` hält URL, Bedienelemente, Browser-History, Sortierköpfe (`header()`), Sortierauswahl und Pagination synchron. Module liefern nur Endpunkt, Filterfelder, Sortierdefinitionen und Tabellen-/Karteninhalt.
- Die URL ist die maßgebliche Quelle des Listenstatus; Standardwerte stehen nicht in der URL. Nur die Tabellen-/Kartenansicht liegt in `localStorage`. Suche erzeugt pro Eingabe höchstens einen History-Eintrag; Filter, Sortierung und Seitenwechsel sind über Zurück/Vorwärts nachvollziehbar.
- Neue Sortierfelder müssen im Repository (`*_SORTS`) und in der Moduldefinition im JavaScript (`sorts`) mit gleicher natürlicher Richtung ergänzt werden.

### Buttons, Icons und Status

- Primäre Aktionen: `.button` (blau). Sekundäre Aktionen: `.button-light`/`.table-action`.
- Destruktive Aktionen: weiß/rot umrandet (`.button-danger-light`, `.danger-text`, `.icon-button-danger`), **niemals dunkelblauer Hintergrund**.
- Reine Kopier- und Löschaktionen dürfen kompakte Icon-Buttons ohne Text verwenden, benötigen aber `aria-label` und `title`.
- „Bearbeiten“ verwendet das lokale Lucide-Icon `square-pen`.
- Gleiche Aktion erhält überall dasselbe Icon und dieselbe deutsche Beschriftung.
- Status mit `.status-badge` und vorhandenen Statusklassen darstellen; fachliche Statuswerte nicht nur für Farben umbenennen.
- Buttons einer Zeile/Karte rechts ausrichten, wenn das gemeinsame Layout dies vorsieht.
- Alle Lösch-/Entfernen-Aktionen müssen über `CalightModal.confirm` beziehungsweise den globalen Interceptor bestätigt werden. Kein natives `confirm()`/`alert()` einführen.

### Formulare und Zugänglichkeit

- Labels, Pflichtstern und Eingaben so ausrichten, dass Felder derselben Zeile gleich hoch starten.
- Zusammengehörige Felder semantisch gruppieren; lange Formulare gehören auf Detailseiten, nicht in überladene Modale.
- Native Elemente und sichtbare Fokuszustände beibehalten. Icon-only-Buttons brauchen zugängliche Namen.
- Escape, Fokus-Rückgabe, Fokusfalle und Schutz ungespeicherter Dialogwerte über das globale Modal lösen.
- `Strg+S`/`Cmd+S` über vorhandene globale Logik integrieren, nicht pro Seite neu erfinden.
- Das wiederverwendbare Schrittdesign verwendet `.step-section-heading`, `.step-section-number` und `.step-section-actions`.
- Responsive Verhalten ohne globales horizontales Seiten-Overflow; Tabellen dürfen in ihrem eigenen Wrapper horizontal scrollen.
- Keine unnötigen Inline-Styles, duplizierten CSS-Blöcke oder seitenindividuellen Varianten bei vorhandener gemeinsamer Lösung.

### Angebotseditor

- Bestehenden Editor und seine Zustandsverwaltung erweitern, keinen zweiten Editor bauen.
- Verschachtelung, Drag-and-drop, Mehrfachaufklappen, Suche, Undo/Redo, Dirty-State, Lock und Read-only-Modus erhalten.
- Reine UI-Zustände wie Aufklappen und Filtern gehören nicht in Angebots-JSON oder Undo-History.
- Snapshot-basierte Undo/Redo-History bleibt browserlokal und ist kein Auditlog.
- Abgegebene/angenommene/abgelehnte Dokumente sauber read-only rendern; keine verbliebenen Event-Handler dürfen lokale Inhaltsänderungen verursachen.
- Serverberechnung bleibt autoritativ; asynchrone Antworten dürfen neueren oder wiederhergestellten Zustand nicht überschreiben.

### Texte der Benutzeroberfläche

- Keine Hinweise auf Entwicklungsphasen, Roadmap oder geplante Funktionen in der Oberfläche (z. B. „folgt in Phase 5.5“). Entwicklungsstände und technische Planungen gehören ausschließlich in die Dokumentation unter `docs/`.
- Gesperrte oder deaktivierte Aktionen nennen nach Möglichkeit den Grund und einen konkreten Lösungsweg, möglichst als direkte Aktion, ohne ungespeicherte Eingaben zu gefährden (z. B. Ziel in neuem Tab öffnen). Fachliche Sperren und Berechtigungen bleiben dabei unverändert.

## 8. Coding- und Architekturregeln

### Verbindlich für neuen oder geänderten Code

- `declare(strict_types=1);` in PHP-Dateien beibehalten.
- Verständliche Klassen-, Methoden- und Variablennamen verwenden.
- PHP möglichst PSR-12-konform und JavaScript/CSS konsistent formatieren.
- Keine minifizierten, extrem langen oder dicht aneinandergeketteten neuen Quellcodezeilen.
- Kleine, klar abgegrenzte Funktionen; Kommentare erklären fachliche Gründe und Sicherheitsgrenzen, nicht triviale Syntax.
- Bestehende Services, Repositories, Controller, Domain-Logik und UI-Helfer wiederverwenden.
- Fachlogik nur einmal implementieren. PDF, Listenansicht und Frontend konsumieren Ergebnisse, berechnen sie nicht unabhängig neu.
- Keine unnötigen globalen Zustände. Bestehende globale Browser-Helfer (`CalightModal`, `CalightListView`) nur gezielt erweitern.
- Exceptions und HTTP-Antworten müssen verständliche deutsche Meldungen liefern, ohne interne Pfade oder Geheimnisse preiszugeben.
- Öffentliche Verträge (JSON, APIs, gespeicherte Dokumente) kompatibel erweitern oder eine ausdrücklich geplante Migration vorsehen.

Im Bestand existieren einige sehr kompakte Einzeiler, besonders in jüngeren PHP-/JavaScript-Dateien. Das ist technischer Bestand, **kein Stilvorbild**. Bei gezielten Änderungen darf der unmittelbar betroffene Bereich lesbarer formatiert werden; keine globale Formatierungs- oder Refactoring-Aktion ohne Auftrag.

### Änderungsscope

- Nur den für die Aufgabe erforderlichen Bereich verändern.
- Keine „bei Gelegenheit“-Umbauten oder neue allgemeine Engines ohne nachgewiesenen Nutzen.
- Große Klassen nur gezielt refaktorieren, wenn die konkrete Aufgabe dadurch sicherer oder deutlich wartbarer wird.
- Keine grundlegende Architekturentscheidung eigenmächtig ändern.
- Bei unklarer Fachentscheidung zuerst Code, Tests, Git-Historie und Dokumentation prüfen; verbleibende Entscheidung offen benennen.

## 9. Tests und Qualitätssicherung

### Vorhandene Struktur

- `app/tests/run.php` ist ein projektspezifischer Testläufer, kein PHPUnit.
- `app/tests/Unit` prüft Kalkulation, Validierung, Normalisierung, Sicherheit und PDF-Bausteine.
- `app/tests/Integration` prüft Migrationen, Persistenz, Stammdaten, Kontakte/CardDAV, Objekte, Angebotsabgabe/-revision, Aufträge, Nachträge, Rechte/Sperren, Berichte, Aufmaße, Rapporte, Zeiterfassung, Bestellungen, Dokumente, Module, das mobile Frontend und die Übersicht (`DashboardTest`).
- `app/tests/js` enthält eigenständige JavaScript-Tests ohne Testframework; ausgeführt werden sie mit `bun` (kein Bundler, keine Abhängigkeiten).
- Composer-Script `test` ruft `php tests/run.php` auf.
- Prüfskripte ([docs/quality.md](docs/quality.md)): `tools/check-local.sh` auf dem Entwicklungsrechner (Git, JavaScript, Shell-Skripte; kein Docker), lokal `php -l` und `php tests/run.php` mit PHP 8.5, und `app/bin/check.sh` im Container auf OMV (PHP-Erweiterungen einschließlich `gd`/`sodium`, PHP-Syntax einschließlich `bin/console`, Composer, PHP-Tests). GitHub Actions (`Quality`) führt beide aus, validiert Compose und baut das Image.

### Verbindliche Agentenregel

Für alle Entwicklungsagenten (übereinstimmend mit `CLAUDE.md`):

- Lokale PHP-Syntaxprüfungen (`php -l`) und automatisierte Tests eigenständig durchführen.
- Nach relevanten Änderungen die vollständige Testsuite ausführen: `cd app && php tests/run.php` (bzw. `composer test`) und `sh tools/check-local.sh`.
- Ausschließlich isolierte temporäre Testdaten verwenden (Testläufer: temporäre Datenbanken und Verzeichnisse unter `sys_get_temp_dir()`). Keine bestehenden Anwendungsdaten, Datenbanken, Sicherungen, Schlüssel oder Konfigurationen verändern.
- Keine eigenständigen Systeminstallationen durchführen (keine Pakete, PHP-Erweiterungen oder Laufzeiten installieren oder aktivieren). Fehlt ein Werkzeug, dies melden.
- PHP-8.4-Kompatibilität sicherstellen: lokal läuft PHP 8.5, das Image `php:8.4.27-apache`. Keine Sprachmittel, Funktionen oder Klassen nutzen, die erst ab PHP 8.5 existieren (z. B. Pipe-Operator `|>`, `array_first`/`array_last`, `clone` mit Eigenschaftsliste, `#[\NoDiscard]`, `Uri\`-Klassen, `Pdo\Sqlite::setAuthorizer`), außer hinter einer Laufzeitprüfung (`method_exists`/`function_exists`).
- Der Docker-Container bleibt der maßgebliche Prüfstand für die Release-Abnahme: `app/bin/check.sh` in der Entwicklungsinstanz auf OMV (PHP 8.4), ausgeführt durch den Projektinhaber.

Agenten SOLLEN relevante PHP-Tests erstellen oder aktualisieren, sofern eine Änderung dies erfordert, und das tatsächliche Ergebnis des Laufs melden.

```bash
cd app && php tests/run.php   # vollständige PHP-Testsuite (lokal, temporäre Daten)
sh tools/check-local.sh       # git diff --check, JavaScript-Syntax und -Tests (bun), Shell-Skripte, Kontextprüfung build-image.sh, JSON
```

Keine erfolgreichen Browser-, PHP-, Docker- oder Datenbankprüfungen behaupten, wenn sie nicht tatsächlich liefen. Nicht verfügbare Werkzeuge, ausgelassene PHP-Tests und noch manuell zu prüfende Abläufe im Abschlussbericht nennen.

### Testdaten

- Tests müssen temporäre Verzeichnisse und isolierte SQLite-Datenbanken erzeugen und zuverlässig aufräumen.
- Niemals `database/app.sqlite`, Docker-Volumes oder konfigurierte Produktionspfade für Tests verwenden.
- Kritische Regeln serverseitig testen: Rechte, CSRF/Lock-Voraussetzungen, ETags/Versionen, Transaktionen, Unveränderlichkeit, Rundung und vertrauliche Daten.

## 10. Git und Arbeitsablauf

### Vor Beginn

1. `git status --short` prüfen.
2. Aktuellen Branch und relevante Historie prüfen.
3. Uncommittete Änderungen als Eigentum des Benutzers behandeln.
4. Betroffene Dokumentation, Codepfade, Migrationen und Tests lesen.

### Während der Arbeit

- Fremde Änderungen nicht überschreiben oder „aufräumen“.
- Keine destruktiven Befehle wie `git reset --hard`, `git clean -fd` oder unaufgefordertes Checkout/Restore.
- Keine produktiven Daten, Volumes, `.env` oder Zugangsdaten verändern.
- Änderungen in nachvollziehbaren Schritten implementieren und fokussierte Diffs prüfen.
- Bei einem unerwartet schmutzigen oder überlappenden Bereich stoppen und den Konflikt melden, statt zu raten.

### Abschluss

- `git diff` und `git diff --check` prüfen.
- `php -l`, die vollständige PHP-Testsuite und `tools/check-local.sh` ausführen; die Container-Abnahme (`app/bin/check.sh`) bleibt dem Besitzer auf OMV vorbehalten.
- Kleine, logisch abgegrenzte lokale Commits bevorzugen.
- Nur committen, wenn der Auftrag dies verlangt oder die laufende Aufgabenvereinbarung es ausdrücklich vorsieht.
- **Niemals eigenständig pushen.** Ein Push ist nur nach ausdrücklicher aktueller Anweisung zulässig.
- Abschlussbericht nennt Änderungen, Prüfungen, ausgelassene Prüfungen, Migrationen, manuelle Checks, Commit-Hash und verbleibenden Git-Status.

Empfohlener Ablauf größerer Aufgaben:

1. Ist-Zustand und Datenverträge analysieren.
2. Fachliche Anforderungen und Sicherheitsgrenzen klären.
3. Wiederverwendbare Komponenten identifizieren.
4. Datenmodelländerungen zuerst migrationssicher planen.
5. Backendregeln und danach UI implementieren.
6. Relevante Tests ergänzen und die vollständige PHP-Testsuite lokal ausführen.
7. Statische und JS-Prüfungen durchführen (`php -l`, `tools/check-local.sh`).
8. Diffs, Datenlecks, Rechte und Kompatibilität kontrollieren.
9. Lokal committen, falls beauftragt.
10. Ehrlich und knapp berichten.

## 11. Zusammenarbeit verschiedener Entwicklungsagenten

- Das Repository ist die gemeinsame technische Wissensgrundlage. Keine Kenntnis früherer Chats voraussetzen.
- Vorhandene Entscheidungen und Komponenten zuerst verstehen; nicht bei jedem Agentenwechsel neu entwerfen.
- Widersprüche zwischen Code, Tests und Dokumentation offen benennen.
- Keine parallelen Projektregeln, Rechte- oder Berechnungsmodelle einführen.
- Git-Historie und uncommittierte Änderungen respektieren.
- Bei Arbeitsteilung Zuständigkeiten und Dateibereiche klar trennen. Jeder Agent prüft dennoch die für seine Änderung geltenden Regeln selbst.
- Übergaben müssen konkrete geänderte Pfade, nicht ausgeführte Prüfungen und offene Risiken nennen.
- Autonomie ist erwünscht, solange fachliche Integrität, Sicherheit, Kompatibilität und der vereinbarte Scope eingehalten werden.

## 12. Typische Fehler, die zu vermeiden sind

- Dokumentations-Roadmap als aktuellen Implementierungsstand behandeln, ohne Code/Migrationen zu prüfen.
- `objectId` wieder verpflichtend machen, Dummy-Objekte anlegen oder Objekte wieder an Kunden binden.
- Angebotsnummer beim Entwurf verbrauchen.
- Abgegebene Snapshots/PDFs neu berechnen oder überschreiben.
- Stammdatenpreise beim Öffnen automatisch in Dokumente übernehmen.
- Floats für Geld, Mengen, Zuschläge oder Stundenkosten verwenden.
- Bedarf/Alternative in reguläre Summen einrechnen.
- Nachtrag wie eine normale Revision behandeln oder doppelt in den Auftrag übernehmen.
- Auftragsgrundlage statt einer separaten Nachtragsgrundlage verändern.
- Tagesbericht, Rapport, Aufmaß und Rechnung vermischen.
- Vertrauliche Kosten nur im Frontend verstecken, aber in API/Export ausliefern.
- Neue Route ohne `AuthorizationPolicy`, CSRF, Validierung oder Konfliktschutz ergänzen.
- Lock als Ersatz für ETag verwenden oder einen ganzen Auftrag wegen eines einzelnen Dokuments sperren.
- Eigenen Modal-, Bestätigungs-, Listenansichts- oder Icon-Mechanismus parallel zu den globalen Helfern bauen.
- Native `alert()`/`confirm()` verwenden.
- Rote Löschaktion auf dunkelblauem Primärbutton darstellen.
- Große Formulare dauerhaft auf Übersichtsseiten anzeigen.
- Externe Laufzeitassets/CDNs oder unnötige Abhängigkeiten einführen.
- Produktionsmigrationen eigenständig ausführen oder PHP-Tests gegen bestehende Anwendungsdaten laufen lassen.
- Testresultate, Browserprüfung oder visuelle Qualität behaupten, ohne sie geprüft zu haben.

## 13. Pflege dieser Datei

Diese Datei enthält dauerhafte Grundsätze, keine detaillierte Feature-Chronik. Bei Architektur- oder Prozessänderungen muss sie zusammen mit den betroffenen Fach- und Installationsdokumenten aktualisiert werden. Neue Regeln sollen:

- auf aktuellem Code oder einer ausdrücklichen fachlichen Entscheidung beruhen;
- Ist-Zustand und Planung klar trennen;
- konkrete Pfade oder Komponenten nennen, wenn dies die Regel prüfbar macht;
- bestehende Abschnitte präzisieren statt widersprüchliche Duplikate anzuhängen.

Ausführliche Installationsbefehle bleiben in `docs/README.md`, Phasenplanung in `docs/ROADMAP.md` und formatspezifische Details in den jeweiligen Dokumenten unter `docs/`.
