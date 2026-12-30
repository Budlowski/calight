# Calight – Entwicklungsroadmap

**Stand:** 20.12.2026

**Status:** Fachliche Zielplanung. Noch nicht implementierte Funktionen sind ausdrücklich als geplant gekennzeichnet.

Calight ist eine schlanke, selbst gehostete Anwendung für **Angebots- und Auftragsabwicklung im Handwerk und Dienstleistungsbereich**. Sie unterstützt die Kalkulation und soll künftig die Ausführung, Leistungsnachweise und Nachkalkulation begleiten. Rechnungsstellung und Buchhaltung bleiben in externer Buchhaltungssoftware (z. B. Lexware Office, sevdesk) oder werden manuell erledigt; Calight ist von der verwendeten Software unabhängig.

> Diese Roadmap ist ein Planungsdokument und keine Zusage bestimmter Veröffentlichungstermine. Der öffentlich sichtbare GitHub-Stand kann gegenüber lokalen Entwicklungsständen zurückliegen.

## Überblick

| Phase | Inhalt | Status |
|---|---|---|
| 0 | Technische Grundlagen, Anmeldung, Migrationen | Abgeschlossen laut Entwicklungsstand |
| 1 | Kunden, Projekte, Artikel- und Positionsstamm | Abgeschlossen laut Entwicklungsstand |
| 2.1–2.3 | Angebotseditor, Kalkulation, PDF und JSON | Abgeschlossen laut Entwicklungsstand |
| 2.4 | Angebotsabgabe, Validierung, Snapshot, archivierte PDF, Status | Implementiert; Integrationstests für Abgabe, Archivierung und Revisionen vorhanden (`OfferSubmissionTest`, `OfferRevisionTest`) |
| 2.5 | Angebotsrevisionen und Nachträge | Implementiert (Revisionen `0017`, Nachträge `0019`) |
| 3.1 | Auftragsverwaltung, projektfreie Angebote, direkte Regieaufträge | Implementiert (`0018`), Rollen und Bearbeitungssperren (`0020`), Mitarbeiterzuordnung (`0048`), Statusrücknahme mit Prüfung offener Vorgänge (`0051`), nachträgliche Projektzuordnung mit Projektverlauf (`0053`) |
| 3.2 | Tagesberichte und interne Ist-Erfassung | Implementiert: Mitarbeiter, Tagesberichte und berichtsbezogene Ist-Zeiten (`0021`); übergreifende Zeiterfassung seit Phase 3.4.3; Berichte ohne Auftrag (`0035`) |
| 3.2.2 | Materialanforderungen, Fotos und Anhänge zu Tagesberichten | Implementiert (`0023`); PDF-Ausgabe mit Phase 3.2.3 |
| 3.2.1.x | Einheitliche Übersichts- und Detailseiten; serverseitige Pagination, Sortierung und URL-basierter Listenstatus | Implementiert (`0022`) |
| 3.2.3 | Gemeinsamer Briefbogen, PDFs für Rapporte, Aufmaße und Tagesberichte, digitale Kundenunterschrift, Rücklauf und Dokumentarchiv | Implementiert (`0027`); externe Ablage (NAS/SMB), E-Mail-Versand und Kundenportal geplant |
| 3.3 | Aufmaße für vereinbarte Angebotsleistungen | Implementiert (`0024`), PDF seit Phase 3.2.3 |
| 3.4 | Rapporte für Regieleistungen; Entwurf ohne Auftrag, Auftrag spätestens beim Einreichen | Implementiert (`0025`, `0026`), PDF und Kundenbestätigung seit Phase 3.2.3, Einsatzort / Objekt (`0028`), Auftragspflicht beim Einreichen (ohne Migration), Leistungsdatum je Stundenposition und Einreichungsdatum (`0036`) |
| 3.4.1 | Bestellungen mit PDF-Ausgabe (schlanke Materialbeschaffung) | Implementiert (`0029`); Versand per E-Mail und Bestellungen am Auftragsdetail geplant |
| 3.4.1.1 | Bestellverwaltung als Vorgang: AB, Lieferungen, Belege, Zahlungen, Lieferantenanschrift | Implementiert (`0030`); Phase 3.4.1 damit abgeschlossen |
| 3.4.2 | Zentrale Dokumentenübersicht und geschäftsbezogene Anhänge | Implementiert (`0031`) |
| 3.4.3 | Zeiterfassung: Arbeits- und Reisezeiten, Einsatz, Kilometer und Auslagen | Abgeschlossen (`0032`, Korrekturen `0033`, `0034`); zentrale Stundenbasis `0037`, Bereinigung `0038`; Einsatzort je Zeitbuchung (`0049`); manuelle Buchungen immer mit Beginn und Ende (ohne Migration) |
| 3.4.4 | Monteurs-Interface (mobile Oberfläche für Zeiterfassung, Berichte, Rapporte) | Phase 1 implementiert (`0046`): mobiles Frontend unter `/mobile/`; Phase 2 implementiert (ohne Migration): vollständige persönliche Zeiterfassung mobil, Schutz verkaufsseitiger Werte für Monteure (`commercial.read`); Phase 3 implementiert (ohne Migration): Tagesberichte und Rapporte mobil inkl. Kundenunterschrift; Materialbedarf und Aufmaße mobil sowie preisfreier Aufmaßnachweis (ohne Migration); **Monteurs-Frontend abgeschlossen** (Abschlussreview) |
| 3.5 | Nachkalkulation und Soll-Ist-Vergleich | In Phase 6 überführt (20.12.2026) |
| 3.6 | Abrechnungstracking, ohne Rechnungsstellung | In Phase 5 überführt (20.12.2026) |
| 3.7 | Lieferscheine mit PDF-Ausgabe (Liefernachweise) | Geplant |
| 4.1 | Kontaktgrundlage: vCard-basierte Kontakte, lokale Kontaktbücher, Kunden-/Lieferantenrollen, wiederaufnehmbare Migration mit atomarer Umschaltung | Implementiert (`0056`, `0057`, `contacts:migrate`; Abweichungen `docs/CONTACTS_CONCEPT.md` Abschnitt 19) |
| 4.2 | Kontaktoberfläche „Kontakte“, Rollen, Ansprechpartner als eigenständige Kontakte, Kontaktbuchrechte | Implementiert (`0058`, GD im Docker-Image; Abweichungen `docs/CONTACTS_CONCEPT.md` Abschnitt 20) |
| 4.3 | Einheitliche Kontakt-/Rollenauswahl in Angeboten, Aufträgen, Berichten, Bestellungen und Artikeln | Implementiert (`0059`): gemeinsame Partnerauswahl, Ansprechpartner und Anschriften in Vorgängen, siehe CONTACTS_CONCEPT §21 |
| 4.4 | Optionales Modul „CardDAV-Anbindung“ (standardmäßig aus): Lesecache mit Abgleich, Pausen je Verbindung/Buch, Umwandlung in lokale Bücher, danach direktes Schreiben mit ETags | 4.4.1 implementiert (`0060`): Modul aktivierbar (Standard aus), Verbindungsverwaltung mit verschlüsselten Zugangsdaten, Verbindungstest und Adressbuchermittlung, siehe `docs/carddav.md`; 4.4.2 implementiert (`0061`): Einbinden ganzer Adressbücher, lesender Abgleich (sync-collection, ETag-Rückfall, Löschregeln „Quelle fehlt“), Pausen, Umwandeln/Entfernen, `contacts:sync`; 4.4.3 implementiert (ohne Migration): direktes Schreiben mit ETags (If-None-Match/If-Match) in ausdrücklich freigegebene Bücher, Konfliktschutz, unklare Ausgänge, Übernahme/Veröffentlichen, siehe `docs/carddav.md`; Feinschliff (`0062`): Schreibfreigabe getrennt vom Bürozugriff, externes Standardbuch, Kopieren, Grabsteine gegen Doppelimporte; offen: Verschieben zwischen externen Büchern |
| 4.4.4 | Abschluss Kontaktverwaltung: Übersicht, Detail, Editor, lokale Rollenfelder, Schnellanlage von Vorgängen, CardDAV-Feinschliff; keine Dublettenverwaltung/kein Zusammenführen (Pflege über CardDAV-Clients) | Implementiert (`0062`), siehe `docs/CONTACTS_CONCEPT.md` Abschnitt 27; Typisierung Telefon/E-Mail/Anschriften Abschnitt 28 |
| 4.5 | Technische Konsolidierung der Kontaktverwaltung: alte Kunden-/Lieferantenoberflächen und Schreibwege entfernt, einheitliche Rechte `contacts.*`, gemeinsames Standardbuch für Auswahl und Anlage | Implementiert (ohne Migration; Altspalten/-tabellen bleiben als Nachweis, `docs/CONTACTS_CONCEPT.md` Abschnitt 29); Anonymisierung (E8) offen |
| 4.6 | Objektbezogene Ansprechpartner: bestehende Kontakte mit objektbezogenen Rollen (auch eigene Bezeichnung), Bemerkung und Hauptansprechpartner; Anzeige im Objekt, im Kontakt und als eigene Gruppe in Aufträgen (Büro und mobil); systemübergreifendes Abschlussreview Kapitel 4 | Implementiert (`0063`; `docs/CONTACTS_CONCEPT.md` Abschnitt 30); abschließende Optimierungen: Objektdetail/-editor, Monteure nur geschäftliche Kommunikationsdaten, Versionsprüfung (`0064`, Abschnitt 32); Abschluss Kapitel 4 nach Abnahme |
| 5.0 | Abrechnungsmanagement: Bestandsanalyse und fachliches Gesamtkonzept | Konzept freigegeben (20.12.2026), Entscheidungen E1–E18: [`BILLING_CONCEPT.md`](BILLING_CONCEPT.md) |
| 5.1 | Trennung operativer Auftragsstatus / kaufmännischer Abschluss, Migration „Abgerechnet“ → Altbestand, Sperrmatrix zentral und per Trigger, Schutz vor unbemerktem Ersatz bewerteter Rapporte | Implementiert (`0065`, `0066`), auf OMV migriert, getestet und abgenommen (20.12.2026) |
| 5.2 | Abrechnungsverwaltung: Menü „Abrechnungen“, Reiter „Abrechnung“ im Auftrag, Entwurf/Vorbereiten/Rechnung erfassen/Verwerfen, Nacherfassung bestehender Rechnungen (auch an abgeschlossenen Aufträgen), Abschlagsrechnungen als Beträge, Berichtigung mit Verlauf, Rechnungs-PDF, Prüfstand Altbestand, Modul `billing`, Rechte `billing.read`/`billing.write`; herstellerneutral | Implementiert (`0067`; `BILLING_CONCEPT.md` Abschnitt 19), PHP-Tests und Migration auf OMV ausstehend |
| 5.2.1 | Bedienkonzept und Bereinigung der Abrechnung: Auftragskontext in den Dialogen, Übernahme vorbereiteter Abrechnungen bei der Rechnungserfassung, überarbeiteter Editor mit gemeinsamer Aktionsleiste, Rechnungsanschrift ohne Lieferadressen, Kennzahlen je Auftragsart, Listenangleichung, „Leistungsbewertung“ im Rapport; Review-Fehler behoben (Nummernschlüssel, Modulabschaltung, Sortierung) | Implementiert (`0068`; `BILLING_CONCEPT.md` Abschnitt 20), PHP-Tests und Migration auf OMV ausstehend |
| 5.4 | Rapportabrechnung (vor 5.3 vorgezogen): Entwurf direkt aus bewerteten Rapporten, abrechenbare Leistungen im Auftrag mit „Auswahl abrechnen“, „Rapporte übernehmen“ im Editor, Abrechnungsart und abrechenbare Menge je Position, Reservierung beim Vorbereiten, nachträgliche Leistungszuordnung zu erfassten Rechnungen (auch nach Abschluss), Doppelabrechnungsschutz per Dienst und Trigger, Korrekturrapporte nur bewusst | Implementiert (`0069`; `BILLING_CONCEPT.md` Abschnitt 21), PHP-Tests und Migration auf OMV ausstehend |
| 5.4.1 | Zwischenphase Auftragsverwaltung: fünf Hauptbereiche (Übersicht, Leistungen, Ausführung, Abrechnung, Dokumente), Übersicht mit Handlungsbedarf und drei schlanken Visualisierungen, Leistungsverzeichnis aus Grundlage und Nachträgen, zentrale Leistungsstandsberechnung (`OrderProgress`), automatischer Status „Offen → In Bearbeitung“, Live-Summen und Restmengen im Aufmaß, Gesamtaufmaß, überarbeitete Aufmaß-PDFs, Leistungszeitraum | Implementiert (`0070`; `BILLING_CONCEPT.md` Abschnitt 22), PHP-Tests und Migration auf OMV ausstehend |
| 5.4.2 | UI-Konsolidierung der Auftragsverwaltung: Auftragskopf mit Stammdaten, Kennzahlenzeile, Handlungsbedarf im Dashboard-Stil, drei Auswertungsbereiche mit klarer Bezugsgröße („Restlicher Auftragswert“), Stundenbudget inkl. Nachträgen (`PlannedEffort`), Titelfortschritt und Bedienung im Leistungsverzeichnis, Gesamtaufmaß-Dialog, Ausführung mit Direktaktionen, abgeschlossenes Aufmaß als Dokument mit kumuliertem Stand | Implementiert (ohne Migration; `BILLING_CONCEPT.md` Abschnitt 23), PHP-Tests auf OMV ausstehend |
| 5.3 | Rechnungskorrekturen, Gutschriften (an Kunden und des Auftraggebers), Stornos, Ersatzrechnungen (auch atomar mit Storno), Ausbuchung nicht berechneter Leistungen, ausdrückliche Leistungsfreigaben, Wirkungsübersicht vor dem Speichern, Dublettenschutz je Aussteller | Implementiert (`0071`; `BILLING_CONCEPT.md` Abschnitt 24), PHP-Tests und Migration auf OMV ausstehend |
| 5.3.1 | Nachbesserung Abrechnung: zentrale Leistungszuordnung je Beleg (ohne/teilweise/vollständig), fachliche Einordnung von Rechnungsdifferenzen (Rundung, Preisnachlass, Kulanz, Teilabrechnung, Sonstiges; Bestand ungeklärt), Sperre „Zuordnung aufheben“ nach Abschluss, Storno freigebender Korrekturen nur bei verfügbarer Leistung, Leistungsnachweise je Rapport, eine Aktion „Rechnungskorrektur“, Verlauf mit Vorher/Nachher, Gesamtaufmaß ohne abgeleiteten Leistungszeitraum | Implementiert (`0072`; `BILLING_CONCEPT.md` Abschnitt 25), PHP-Tests und Migration auf OMV ausstehend |
| 5.5–5.8.2 | Abrechnungsmanagement: Aufmaße, Schlussrechnungen, Leistungsnachweise, Übersicht, Dashboard | Implementiert (5.5–5.8.2); Testlauf, Sichtprüfung und Praxisabnahme ab 5.5.5 auf OMV ausstehend (Reihenfolge und Entscheidungen in `BILLING_CONCEPT.md` Abschnitte 17 und 18) |
| 5.9–5.9.5 | Release-Audit und Qualitätssicherung für 1.0.0 (siehe Abschnitt „Releaseplanung 1.0.0“, Befunde in [`RELEASE_AUDIT_1.0.0.md`](RELEASE_AUDIT_1.0.0.md)) | Audit erstellt (29.12.2026); 5.9.4 und 5.9.5a auf OMV geprüft, Wiederherstellungsprobe erfolgreich (30.12.2026); Produktionsvorlage, Migrationskonsolidierung und technische Bereinigung (`0002_cleanup`) abgenommen; 5.9.5b umgesetzt, `calight-dev` abgenommen; übrige Punkte offen |
| 1.0.0-RC2 | Praxisabnahme RC1 mit echten Daten (Einrichtung, CardDAV mit eigener CA): RC-001–RC-013 (RC-013: korrigierbares Abgabedatum von Angeboten mit Migration `0004_offer_handover_date`); Rückweg auf rc.1 über die automatische Sicherung `vor-migration` (Audit Abschnitt 25) | Umgesetzt und lokal geprüft; CHANGELOG `1.0.0-rc.2` vorbereitet; OMV-Prüfung und Tag durch den Betreiber offen |
| 1.0.0-RC3 | UI-Feinschliff der Übersichten (RC-014–RC-043) und PDF-Feinschliff (RC-044–RC-076), ohne Migration (Audit Abschnitte 26–28) | Umgesetzt und lokal geprüft (592 Tests, 0 Fehler); Containerprüfung nach RC-067 ff. und Abnahme durch den Betreiber offen |
| 1.0.0 | Erste produktive Version: RC1 mit Praxisabnahme in getrennter, leerer Installation, danach Release | Geplant |
| 6 | Nachkalkulation und Wirtschaftlichkeit (Soll-/Ist-Vergleich, Ist-Kosten, Erlöse, Deckungsbeiträge, Prognosen) | Geplant nach 1.0.0, setzt Phase 5 voraus; Datengrundlagen in 5.9.4 gesichert; **Festlegung DATA-008a:** Ist-Material nur aus erfassten Bestellungen (siehe Abschnitt Nachkalkulation) |
| 7.1–7.2 | Einsatzplanung und optionale CalDAV-Anbindung (bisher Phase 5) | Geplant |
| 8.1–8.2 | Erweiterte Dokumentablage und optionales Kundenportal (bisher Phase 6) | Geplant |
| 9.1–9.2 | Optionale Schnittstellen zu Buchhaltungssoftware (z. B. Lexware Office, sevdesk) und E-Mail-Versand (bisher Phase 7) | Geplant |
| Übersicht | Persönliches Dashboard: Begrüßung mit Zusammenfassung, Kennzahlen mit gleich gefilterten Listen, gruppierter Handlungsbedarf, offene Vorgänge (Reiter „Alle“), eigene Arbeitswoche mit Wochenwechsel, zuletzt geändert; rollen- und modulabhängig, ausschließlich aus den bestehenden Modullisten (`DashboardService`). Neue Listenfilter: Angebote „In Entscheidung“ (`status=awaiting`: zuletzt abgegebener Stand je Angebotskette, bis eine Folgerevision abgegeben, angenommen oder abgelehnt ist), Aufträge „Laufend“ (`active`), Bestellungen „Nicht vollständig geliefert“ (`delivery=open`) | Implementiert (ohne Migration); PHP-Tests inkl. `DashboardTest` auf OMV bestanden (20.12.2026, 307 Tests); Angebotsgültigkeit, persönlicher Bearbeitungsverlauf und Umsatzstatistik bewusst nicht enthalten |
| Angebot | Interner Positionsvermerk (`position.internalNote`, nur im Kalkulationsdruck), Empfängerwechsel regulärer Entwürfe (`docs/CONTACTS_CONCEPT.md` Abschnitt 33), Textelemente im Positionsraster des Editors | Implementiert (ohne Migration); PHP-Tests auf OMV bestanden (20.12.2026, 307 Tests) |
| UX | Projektweite Vereinheitlichung von Layout, Navigation und Aktionen | Umgesetzt (Regeln in `docs/ui-guidelines.md`); offene Einzelpunkte dort dokumentiert |
| Admin | Benutzer/Mitarbeiter (`0047`), Datenbereinigung und Produktivstatus (`0050`), Anmeldedrosselung (`0052`), Nummernkreisverwaltung mit Änderungsverlauf (`0054`) | Implementiert; PHP-Tests auf OMV bestanden (20.12.2026, 307 Tests) |
| Objekte | Universelle, kundenunabhängige Objektverwaltung ersetzt die Projektverwaltung (`0055`) | Implementiert; PHP-Tests auf OMV bestanden (20.12.2026, 307 Tests) |

## Fachliche Grundregeln

- **Kunde:** Eigenständiger Geschäftspartner mit vollständig gespeicherten Stammdaten in SQLite.

- **Projekt:** Optionale organisatorische Klammer für mehrere Angebote und Aufträge eines Kunden. Einfache Vorgänge benötigen kein Projekt.

- **Angebot:** Kalkulierte, angebotene Leistungen. Die konkret abgegebene Fassung bleibt unveränderlich.

- **Auftrag:** Eigenständiger Vorgang zur Ausführung. Entsteht aus einem angenommenen Angebot **oder direkt ohne Angebot** als Regieauftrag.

- **Tagesbericht:** Interne Dokumentation tatsächlicher Arbeiten und Termine; kein Abrechnungsnachweis. Auftrag, Kostenstelle und Kunde sind optional; Auftrag und Kostenstelle schließen sich aus (seit `0041` „Tagesbericht“).

- **Aufmaß:** Nachweis ausgeführter Mengen zu vereinbarten Angebotspositionen.

- **Rapport:** Abrechenbarer Leistungsnachweis für Regieleistungen, typischerweise Stunden, Material und Anfahrt. Neue eingereichte Rapporte benötigen einen Auftrag.

- **Bestellung:** Beauftragung eines Lieferanten zur Materialbeschaffung; kein Wareneingangs- oder Lagerverwaltungssystem.

- **Lieferschein:** Nachweis tatsächlich an Kunden oder Baustellen gelieferter Materialien bzw. Gegenstände; keine Rechnung und kein Aufmaß.

- **Zeiterfassung:** Mitarbeiterbezogene Erfassung der gesamten Arbeitszeit, unabhängig davon, ob sie auftragsbezogen oder abrechenbar ist.
- **Einsatzplanung:** Terminliche Zuordnung von Mitarbeitern zu Aufträgen oder sonstigen Tätigkeiten; geplante Zeiten sind keine automatisch geleisteten Stunden.
- **Nachkalkulation:** Wirtschaftliche Auswertung von Soll-Leistungen, Ist-Kosten und Erlösen.

- **Abrechnung:** Rechnungen werden extern erstellt (beliebige Buchhaltungssoftware oder manuell). Calight bereitet Abrechnungen vor, verhindert Doppelabrechnungen, referenziert externe Belege samt Korrekturen und führt den kaufmännischen Abschluss (Phase 5, [`BILLING_CONCEPT.md`](BILLING_CONCEPT.md)).

### Geplanter Geschäftsprozess

```mermaid

flowchart TD

    K["Kunde"]

    P["Projekt (optional)"]

    A["Angebot"]

    AU["Auftrag"]

    BT["Tagesbericht"]

    AM["Aufmaß"]

    RP["Rapport"]

    BE["Bestellung (Lieferant)"]

    LS["Lieferschein"]

    RE["Rechnung (extern)"]

    NK["Nachkalkulation"]
    ZE["Mitarbeiter-Zeiterfassung"]
    EP["Einsatzplanung (optional)"]

    K --> P

    K --> A

    P --> A

    K -->|"Direkter Regieauftrag"| AU

    P -->|"Direkter Regieauftrag"| AU

    A --> AU

    AU --> BT

    AU --> AM

    AU --> RP

    AU --> BE

    AU --> LS

    BE -->|"Ist-Bestellkosten"| NK

    AU -->|"Nachtrag"| NA["Nachtragsangebot"]

    NA --> AU

    AM --> RE

    RP --> RE

    BT -->|"Ist-Zeiten und Ist-Kosten"| NK
    BT -.->|"Zeitübernahme mit Dublettenprüfung"| ZE
    RP -.->|"Zeitübernahme mit Dublettenprüfung"| ZE
    EP -.->|"geplante Einsätze"| ZE
    ZE -->|"auftragsbezogene Ist-Zeiten"| NK

    AU -->|"Soll-Kalkulation"| NK

    RE -->|"Erlöse"| NK

```

Aufmaße, Rapporte und Tagesberichte sind **unabhängig** voneinander. Bestellungen und Lieferscheine sind davon ebenfalls fachlich getrennt; sie verwenden jedoch dieselben zentralen Auftrags- und Stammdaten. Innerhalb eines Auftrags können Aufmaße und Rapporte nebeneinander vorkommen. Die Nachkalkulation kann bereits während der Ausführung erfolgen, nicht erst nach der Schlussrechnung.

## Phase 2.5 – Angebotsrevisionen und Nachträge

### Angebotsrevisionen

- Abgegebene Angebotsfassungen niemals direkt bearbeiten.

- Neue, bearbeitbare Revision mit gleicher Angebotsnummer und fortlaufender Revisionsnummer erstellen.

- Jede abgegebene Revision erhält ihren eigenen unveränderlichen Snapshot und ein archiviertes PDF.

- Vorherige Fassungen und Revisionshistorie erhalten; Revision 0 nicht eigens als „Revision 0“ anzeigen.

- Eindeutig speichern, welche Angebotsrevision tatsächlich angenommen wurde.

- Geschäftsstatus werden je abgegebener Revision geführt. Pro Angebotskette darf höchstens eine Revision gleichzeitig als angenommen markiert sein; ältere Stände und ihre Archive bleiben unverändert erhalten.

### Nachträge

- Ein Nachtrag beschreibt zusätzliche oder geänderte Leistungen **zu einem bestehenden Auftrag**; er ist nicht bloß eine neue Angebotsrevision.

- Nachträge separat kalkulieren und dem Auftrag zuordnen.

- Erst nach Annahme in den verbindlichen Leistungsumfang und die Soll-Kalkulation übernehmen.

- Originalangebot, ursprünglicher Leistungsumfang und Nachtragshistorie bleiben nachvollziehbar.

- Bestehende Kalkulations- und Angebotslogik wiederverwenden; keine zweite Kalkulationsengine schaffen.

## Phase 3.1 – Auftragsverwaltung und optionale Projekte

### Projekte werden optional

Umgesetzt: Für neue Angebote ist nur noch ein Kunde erforderlich, das Projekt ist optional.

- **Kunde ist Pflicht, Projekt ist optional** bei neuen Angeboten.

- Angebote ohne Projekt erstellen, verwalten, abgeben und bei Bedarf später einem Projekt zuordnen, ohne abgegebene Dokumente nachträglich zu verändern.

- Keine automatisch angelegten Dummy-/Standardprojekte.

- Bestehende Projekt- und Angebotszuordnungen erhalten; Validierungen, API und Datenbank auf optionalen Projektbezug anpassen.

- Projekte bleiben als eigener Menüpunkt erhalten und bündeln mehrere Angebote, Aufträge und deren Zusammenhänge; keine eigene Projekt-Kalkulationsengine.

### Zwei gleichberechtigte Wege zum Auftrag

**Angebotsauftrag**

- Entsteht aus einer angenommenen, eindeutig referenzierten Angebotsrevision.

- Nutzt den verbindlichen Angebotsumfang als Soll-Grundlage, ohne ihn als zweite unabhängige Kalkulation zu duplizieren.

- Übernimmt optionalen Projektbezug.

**Direkter Regieauftrag**

- Wird ohne Angebot und ohne Projektpflicht erstellt.

- Geeignet für Service, Wartung, Störungen und Arbeiten nach Aufwand.

- Nutzt dieselbe Auftragsverwaltung wie Angebotsaufträge.

**Gemeinsam**

- Eigene Auftragsnummer, Kunde, optionales Projekt, Beschreibung und Auftragsdatum.

- Auftragsstatus: **Offen → In Bearbeitung → Abgeschlossen → Abgerechnet**; „Abgerechnet“ nicht allein anhand einer Prozentzahl automatisch setzen.

- Ein Auftrag kann sowohl vereinbarte Angebotsleistungen als auch zusätzliche Regieleistungen und angenommene Nachträge umfassen.

- Übersicht, Suche, Filter und zentrale auftragsbezogene Detailansicht.

## Phase 3.2 – Tagesberichte und Ist-Erfassung

Tagesberichte dokumentieren die tatsächliche Ausführung und sind **keine** Aufmaße oder Rapporte.

- Je Auftrag beliebig viele Berichte mit Datum, Tätigkeiten und Bemerkungen. **(implementiert)**

- **Berichte ohne Auftrag** (Migration `0035`): z. B. Besichtigung vor dem Angebot, Bestandsaufnahme, allgemeiner Kundentermin. Kunde Pflicht, Projekt optional; kein künstlicher Auftrag. Zeiten, Materialanforderungen (mit Kundenbezug), Fotos/Anhänge und PDF (ohne Auftragszeile) funktionieren wie bisher. Übersicht mit Filtern Kunde, Projekt, „mit/ohne Auftrag“. Das Büro kann den Bericht später einem Auftrag desselben Kunden zuordnen (organisatorisch, mit Benutzer und Zeitpunkt). Seit der zentralen Stundenbasis (`0037`) folgen die Stunden dem Auftrag des Berichts; eine separate Übernahme gibt es nicht mehr. Bestehende auftragsbezogene Berichte zählen unverändert. **(implementiert)**

- Ein oder mehrere Mitarbeiter mit Arbeitszeiten und Zuordnung zu Auftrag, Titel oder Position der verbindlichen Grundlage; Kostensatz als Snapshot. **(implementiert)**

- Fotos und Anhänge je Bericht (Bilder, PDF, Text bis 15 MB), serverseitig zugriffsgeschützt. **(implementiert, Phase 3.2.2)**

- **Materialanforderungen** statt täglicher Materialverbrauchserfassung: Monteure melden benötigtes Material als Freitext mit optionaler Bemerkung und Wunschtermin aus dem Bericht oder direkt am Auftrag; das Büro bearbeitet sie zentral (offen/erledigt). Materialanforderungen sind eigenständige Datensätze mit Auftragsbezug, keine Bestellungen und keine Ist-Kosten. Eine Übernahme in Bestellungen gibt es seit Phase 3.4.1.1 bewusst nicht mehr; bestehende Verknüpfungen werden nur noch angezeigt. **(implementiert, Phase 3.2.2)**

- Artikelgenaue Ist-Materialkosten, Fahrzeiten und weitere Aufwendungen sind bewusst noch nicht umgesetzt; sie werden bei Bedarf im Zusammenhang mit der Nachkalkulation (Phase 6) geklärt.
- **Festlegung DATA-008a (verbindlich ab 1.0.0):** Ist-Materialkosten stammen **ausschließlich aus erfassten Bestellungen** (mit Lieferantenrechnung und Kostenverteilung). Material aus Lagerbeständen ohne Bestellung bleibt in der Nachkalkulation unberücksichtigt; Materialzeilen in Rapporten und Tagesberichten sind Freitext ohne Preisbezug und gehen nicht in die Ist-Kosten ein. Die Nachkalkulation muss diese Einschränkung sichtbar ausweisen („Ist-Material nur aus Bestellungen“). Eine Lager- oder Materialverwaltung ist nicht vorgesehen; eine spätere optionale Artikelzuordnung je Materialzeile wäre additiv möglich.

- **PDF-Ausgabe** zur internen Dokumentation (Tätigkeiten, Arbeitszeiten ohne Kosten, Bemerkungen, JPEG-Fotos verkleinert eingebunden; Materialanforderungen nicht enthalten). **(implementiert, Phase 3.2.3)**

- Tatsächliche Stunden und Kosten für die Nachkalkulation bereitstellen.

- Interne Stunden **nicht** automatisch mit abrechenbaren Rapportstunden gleichsetzen.

- Eine übergreifende Zeitauswertung kann dieselben Daten nutzen; keine doppelte Zeiterfassung.

- Tagesberichte sind optional. Aufmaß oder Rapport dürfen nicht davon abhängen.

## Phase 3.2.3 – Dokumentausgabe und Kundenbestätigung

**Umgesetzt (Migration `0027`):**

- **Gemeinsame PDF-Grundlage:** projekteigene Engine `SimplePdf` (jetzt mit beliebig vielen JPEG-Bildern und optionalem Wasserzeichen) und ein gemeinsamer Briefbogen (`LetterheadPdf`) für Rapporte, Aufmaße und Tagesberichte: Logo, Firmenangaben, Kopf-/Fußbereich, Empfänger, Metadaten, Tabellen mit wiederholtem Kopf, automatische Seitenumbrüche und Seitenzahlen. Alle Firmendaten stammen aus den Dokumenteinstellungen. Der Angebots-Generator bleibt bewusst eigenständig (kein Risiko für abgabefähige Angebote); er verwendet dieselbe Engine und Einstellungen.

- **Wasserzeichen:** „ENTWURF“ nur noch auf Entwürfen. Bereits archivierte PDFs abgegebener Angebote bleiben unverändert (sie wurden mit dem früheren Verhalten erzeugt und werden nie neu erzeugt).

- **Rapport-PDF:** eingereichter Leistungsnachweis (Arbeiten, Stunden, Material, Bemerkungen, Ansprechpartner, optionaler Einsatzort / Objekt, optional Auftrag/Projekt) mit Bestätigungsbereich – nie kaufmännische Positionen, Verkaufspreise oder Kosten; auch für eigenständige Rapporte ohne Auftrag.

- **Kundenbestätigung mit getrennten Nachweisarten:**

  - **Digital unterschrieben** (`signature`): Der Monteur öffnet die Kundenansicht (ohne Navigation und Preise), der Kunde unterschreibt mit Finger, Stift oder Maus. Die Unterschrift (JPEG) wird nur angenommen, wenn die angezeigte Prüfsumme dem eingereichten Leistungsnachweis entspricht.

  - **Unterschriebenes Dokument zurückerhalten** (`returned_document`): Das Büro lädt das unterschriebene PDF oder Foto hoch; das Original wird unverändert archiviert.

  - **Manuell dokumentiert** (`manual`): nur Name und Datum ohne Nachweisdatei; ausdrücklich gekennzeichnet und kein gleichwertiger Unterschriftsnachweis.

  - **Zur Bestätigung versendet**: reiner Hinweis (Zeitpunkt, Benutzer), keine Bestätigung.

  - Jede Bestätigung ist per Datenbank-CHECK an die Prüfsumme des eingereichten Stands gebunden und einmalig; Korrekturrapporte erhalten eigene Bestätigungen.

- **Aufmaß- und Tagesbericht-PDF:** siehe Phasen 3.2 und 3.3.

- **Dokumentarchiv:** Verbindliche PDFs (Rapporte ab Einreichung, abgeschlossene Aufmaße) werden je fachlichem Stand einmal erzeugt und unter `APP_DOCUMENTS_PATH` abgelegt (`generated_documents`); spätere Abrufe liefern genau diese Datei. Ein neuer Stand (z. B. nach Kundenbestätigung) erhält eine eigene Datei, ältere bleiben erhalten.

**Geplant:** zusätzliche Ablage erzeugter Dokumente in einer konfigurierbaren Verzeichnisstruktur (z. B. eingebundenes NAS nach Kunde/Projekt/Auftrag/Dokumenttyp), E-Mail-Versand, öffentliches Bestätigungsportal, Bestellungen und Lieferscheine auf derselben Grundlage.

**Grundsätze (weiterhin gültig):**

Ziel ist, **aus einer gemeinsamen Datenbasis einheitlich gestaltete PDF-Dokumente** zu erzeugen, ohne für jede Dokumentart eine zweite Infrastruktur oder einen universellen Dokumenteneditor zu entwickeln. Die bestehende projekteigene PDF-Infrastruktur und vorhandene Angebotsvorlagen sind Ausgangspunkt; diese Phase wird bei Bedarf schrittweise mit den jeweiligen Dokumentmodulen umgesetzt.

- Zentrale, wiederverwendbare Einstellungen für Logo, Firmenanschrift, Kontaktdaten, Briefpapier, Kopf-/Fußbereich und Seitennummerierung.

- Einheitliche Grundgestaltung für Angebote, Bestellungen, Lieferscheine, Aufmaße, Rapporte und Tagesberichte; fachlich unterschiedliche Inhalte und Tabellen bleiben erlaubt.

- Kundendaten, Ansprechpartner, Lieferanten, Projekt- und Auftragsdaten aus bestehenden Stammdaten beziehungsweise verbindlichen Dokumentständen übernehmen, statt sie mehrfach zu pflegen.

- Dokumenttypbezogene PDF-Ausgabe mit sinnvoller Vorschau und nachvollziehbarer Archivierung.

- Verbindlich ausgestellte beziehungsweise abgeschlossene Dokumente als unveränderliche Fassungen aufbewahren; Korrekturen über nachvollziehbare neue Stände statt stilles Überschreiben.

- Bestehende Angebots-Snapshots und archivierte PDFs dürfen durch eine Vorlagenvereinheitlichung **niemals nachträglich verändert oder neu erzeugt** werden.

- Keine allgemeine WYSIWYG-Dokumentenverwaltung, kein separates DMS und keine zweite PDF-Engine ohne konkreten Bedarf.

- Technische Details und genaue Ausbaustufen anhand der vorhandenen Implementierung entscheiden; vorhandene Architektur bevorzugt erweitern.

## Phase 3.3 – Aufmaße

Aufmaße dokumentieren die **abrechenbaren ausgeführten Mengen vereinbarter Leistungen**.

**Umgesetzt (Phase 3.3, Migration `0024`):**

- Positionen aus der verbindlichen Auftragsgrundlage und angenommenen Nachträgen werden stabil über interne IDs referenziert (`order|addendum : Quell-ID : Knoten-ID`); offene oder abgelehnte Nachträge erscheinen nicht.

- Mehrere Aufmaße je Auftrag. Mengen eines Aufmaßes sind **Zusatzmengen**; der Fortschritt (vereinbart, bisher, dieses Aufmaß, gesamt, offen) ergibt sich aus der Summe abgeschlossener Aufmaße. Nur Positionen mit Menge werden gespeichert.

- Bewertung ausschließlich zu den verbindlichen Einzelpreisen (`effectiveUnitPrice`) ohne Neukalkulation; Zeilenbetrag = Menge × Einzelpreis, kaufmännisch auf Cent. Bedarfs- und Alternativpositionen (auch geerbt über Bedarfs-/Alternativtitel) sind gekennzeichnet und werden mit ihrem Preis bewertet. Der Angebotsnachlass bzw. -aufschlag des jeweiligen Quelldokuments wird – wie in der Kalkulation – nur auf Normalpositionen und im Verhältnis zur vereinbarten Normalsumme angewendet. Ein vollständig aufgemessener Auftrag entspricht damit (bis auf Cent-Rundungen je Aufmaß) der Auftragssumme.

- Entwürfe sind bearbeitbar (Versionsprüfung) und löschbar; der Abschluss vergibt die Aufmaßnummer (Nummernkreis „Aufmaße“, `AM`), schreibt Summen je Quelldokument fest und macht das Aufmaß unveränderlich. Positionstexte, Einheiten, vereinbarte Mengen und Preise werden je Zeile als Snapshot gespeichert.

- Mengenüberschreitungen werden angezeigt und erfordern beim Abschluss eine ausdrückliche Bestätigung (je Zeile protokolliert); zusätzliche Leistungen bleiben Sache eines Nachtrags.

- Prüfung gegen bereits abgeschlossene Mengen und Abschluss laufen in einer Schreibtransaktion, sodass gleichzeitig abgeschlossene Aufmaße desselben Auftrags berücksichtigt werden.

- Korrekturen abgeschlossener Aufmaße erfolgen über ein **Korrekturaufmaß** (Verweis auf das korrigierte Aufmaß, auch negative Mengen; die Gesamtmenge darf nicht unter null fallen). Ein Storno- oder Rechnungswesen ist bewusst nicht enthalten.

- Rechte: `measurements.read`/`measurements.write` (Büro, Monteur – Monteure nur freigegebene Aufträge und eigene Entwürfe), `measurements.complete` für Abschluss und Korrektur (Büro/Admin).

**PDF (Phase 3.2.3):** Abgeschlossene Aufmaße und Korrekturaufmaße als PDF mit Titelhierarchie, vereinbarter, bisheriger, aktueller und kumulierter Menge, Mehrmengen und den festgeschriebenen Summen; einmal erzeugt und archiviert. Entwürfe nur als Vorschau mit Wasserzeichen.

- Als Anlage bzw. Grundlage für Abschlags- und Schlussrechnungen verwendbar.

- Keine Gleichsetzung aufgemessener Mengen mit tatsächlichem Materialverbrauch.

## Phase 3.4 – Rapporte

Rapporte dokumentieren **abrechenbare Regieleistungen** und entsprechen in ihrer Abrechnungsfunktion dem Aufmaß. Ein Rapport ist ein **eigenständiger Leistungsnachweis**: Für den Entwurf ist nur der Kunde Pflicht. **Ein Rapport darf ohne Auftrag begonnen werden. Spätestens bei der Einreichung muss ein Auftrag zugeordnet oder automatisch angelegt werden.** Historische, vor dieser Regel eingereichte Rapporte ohne Auftrag bleiben gültig und können vom Büro nachträglich zugeordnet werden. Es gibt keine Zuordnung zu Angebotspositionen.

**Umgesetzt (Phase 3.4, Migration `0025`):**

- **Zwei getrennte Ebenen:** Der Monteur erfasst den **Leistungsnachweis** (Leistungsdatum/-zeitraum, Ansprechpartner vor Ort, optionaler Einsatzort / Objekt als Freitext – z. B. „Werk 2, Produktionshalle 4“, unabhängig von Kunde, Projekt und Auftrag, Migration `0028` –, ausgeführte Arbeiten, Bemerkungen, Stunden je Mitarbeiter mit optionaler Lohnkostengruppe, Material und sonstige Leistungen als Freitext mit Menge) – ohne Preise. Das Büro erstellt daraus die **kaufmännischen Abrechnungspositionen** (Arbeitsstunden, Material, Anfahrt/Fahrtkosten, Fremdleistung, Pauschale, sonstige Leistung) mit Menge, Einheit und Verkaufspreis; Artikel und Lohnkostengruppen können mit ihrem Verkaufspreis aus dem Stamm übernommen werden (Snapshot, keine spätere Aktualisierung).

- **Status:** Entwurf → Eingereicht → Bearbeitet. Beim Einreichen erhält der Rapport seine Nummer (Nummernkreis „Rapporte“, `RP`), der Leistungsnachweis wird gesperrt und per SHA-256 festgeschrieben. „Bearbeitet“ schreibt den Nettobetrag fest und kann vom Büro wieder geöffnet werden; der Leistungsnachweis bleibt davon unberührt.

- **Eigenständige Rapporte (Migration `0026`):** Monteure legen vor Ort für einen bestehenden Kunden einen Rapport an, ohne dass vorher ein Auftrag existieren muss; beim Anlegen wird kein Auftrag erzeugt. Wird ein Auftrag gewählt, muss er zum Kunden gehören.
- **Leistungsdatum je Stundenposition (Migration `0036`):** Jede Stundenposition hat ein eigenes Datum (vorbelegt mit dem Datum der vorherigen Position bzw. heute); mehrere Mitarbeiter je Tag, ein Mitarbeiter an mehreren Tagen und mehrere Positionen je Mitarbeiter und Tag sind möglich, weiterhin ohne Uhrzeiten. Die allgemeinen Felder „Leistungsdatum“ und „Bis“ entfallen. Der Rapportkopf zeigt das Einreichungsdatum (Serverzeit beim Einreichen), Entwürfe „Rapport · Entwurf“. PDF und Unterschriftsseite zeigen die Positionen mit Datum, nach Datum geordnet. Die Zeiterfassung zeigt Rapportstunden am jeweiligen Positionsdatum (nur Referenz). Historische eingereichte Rapporte bleiben unverändert (Prüfsumme, PDF, Bestätigung, Leistungsdatum im Kopf); bestehende Entwürfe übernehmen ihr bisheriges Leistungsdatum je Position.
- **Auftragspflicht beim Einreichen:** Hat der Entwurf keinen Auftrag, fragt der Dialog „Auftrag für Rapport festlegen“: bestehenden Auftrag des Rapportkunden wählen (Suche über Nummer und Bezeichnung; nur offene oder laufende Aufträge, für Monteure nur freigegebene) oder einen neuen Regieauftrag anlegen lassen. Der Regieauftrag entsteht über die vorhandene Regieauftragslogik (reguläre Nummer, Status „offen“, Kunde, Bezeichnung „Regiearbeiten – Einsatzort“ bzw. „– Leistungsdatum“, Auftragsdatum = Leistungsdatum, ohne Angebot oder Positionen). Monteure dürfen das nur für ihren eigenen Entwurf; ein allgemeines Recht zur Auftragsanlage entsteht nicht. Zuordnung, Auftragsanlage und Einreichung sind eine Transaktion mit Versionsprüfung; wiederholte oder parallele Anfragen erzeugen keinen zweiten Auftrag. Der Auftrag ist Teil der Prüfsumme und wird vor ihr gesetzt; PDFs werden erst beim Abruf archiviert. Korrekturen übernehmen den Auftrag des Originals (auch einen nachträglich zugeordneten). Das Büro kann einen eigenständigen Rapport nachträglich einem Auftrag desselben Kunden zuordnen (einmalig, mit Benutzer und Zeitpunkt); Leistungsnachweis, Prüfsumme, Kundenbestätigung und Abrechnungspositionen bleiben dabei unverändert. Die Übersicht filtert nach Kunde und „mit/ohne Auftrag“.

- **Korrekturen:** neuer Korrekturrapport mit Verweis auf das Original und dessen Stand als Ausgangspunkt; das Original und eine vorhandene Kundenbestätigung bleiben unverändert.

- **Kundenbestätigung (vorbereitet):** unabhängig vom Bearbeitungsstatus, einmalig mit Name, Zeitpunkt und Art (vor Ort/nachträglich); sie ist datenbankseitig an die Prüfsumme des eingereichten Leistungsnachweises gebunden und wird nie auf einen geänderten Stand übertragen. Rapporte ohne Bestätigung sind zulässig.

- **Rechte:** `workreports.read`/`workreports.write` (Büro, Monteur – Monteure sehen eigene Rapporte immer, fremde nur an freigegebenen Aufträgen und fremde eigenständige Rapporte nie; sie bearbeiten nur eigene Entwürfe, Bestätigungen und Korrekturen), `workreports.process` (Büro/Admin) für Abrechnungspositionen, Stammübernahme, Abschluss, Wiederöffnen und nachträgliche Auftragszuordnung. Preise und Beträge liefert auch die API nur mit diesem Recht aus.

- Rapportstunden mit Mitarbeiter sind tatsächliche Arbeitszeit und zählen genau einmal in der zentralen Stundenbasis (`time_entries`); Rapportarbeiten gehören nicht zusätzlich in einen Tagesbericht. Rapportbeträge (Verkaufspreise) verändern keine Ist-Kosten.

**PDF und Kundenbestätigung (Phase 3.2.3):** Rapport-PDF des eingereichten Leistungsnachweises ohne Preise, mit Unterschriftsbereich; digitale Unterschrift vor Ort, Rücklauf unterschriebener Dokumente und manuelle Dokumentation als getrennte Nachweisarten (siehe Phase 3.2.3).

**Offen:** E-Mail-Versand und ein öffentliches Bestätigungsportal; optionale Übernahme aus Tagesberichten.

## Phase 3.4.1 / 3.4.1.1 – Bestellungen und Beschaffung (abgeschlossen, Migrationen `0029`, `0030`)

**Grundsatz:** schlanke, vorgangsorientierte Beschaffung – keine Warenwirtschaft, kein Lager, keine Buchhaltung. Übersicht unter „Kaufmännisch → Bestellungen“.

**Erfassen:**
- **Neue Bestellung:** Lieferant wählen oder direkt im Dialog anlegen (nur Name Pflicht), optional Auftrag; Positionen manuell oder aus dem Artikelstamm; Bestell-PDF; ausgegebene Fassungen unveränderlich archiviert.
- **Externe Bestellung aufnehmen:** Lieferant (auch neu), Datum, externe Referenz, optional Betrag und Datei; keine Positionen, kein eigenes PDF.
- Die Übernahme aus Materialanforderungen wurde gestrichen; Bestandsverknüpfungen aus `0029` werden nur angezeigt.

**Lieferantenstamm:** optional Straße, Hausnummer, PLZ, Ort, Land und die eigene Kundennummer beim Lieferanten. Anschrift und Kundennummer stehen im Snapshot und auf dem Bestell-PDF. Ältere JSON-Importe ohne diese Felder leeren sie nicht.

**Vorgänge (beliebige Reihenfolge, unveränderlich, je mit optionalem Beleg):**
- **Auftragsbestätigungen:** Nummer, Datum, bestätigter Netto­betrag und Liefertermin, Bemerkung. Mehrere Fassungen; genau eine ist ausdrücklich „aktuell“.
- **Lieferungen:** Teillieferung, vollständige Lieferung (ohne Mengenabgleich), Rücksendung, Lieferkorrektur. Der Lieferstatus ist der Status nach dem zuletzt erfassten Ereignis; bei Rücksendung und Korrektur wird er gewählt. Lieferungen ändern nie Kosten.
- **Lieferantenbelege:** Rechnung, Teilrechnung, Schlussrechnung, Gutschrift, Stornobeleg. Beträge positiv erfasst; Kostenwirkung berechnet ausschließlich `Domain\Purchase\PurchaseCostCalculator`: Rechnungen erhöhen, Gutschriften senken, Stornobelege mindern ihren Originalbeleg. Schlussrechnung entweder „zusätzlicher Betrag“ oder „Gesamtrechnung einschließlich Teilrechnungen“ (dann werden die wirksamen Teilrechnungen abgezogen; danach keine weiteren Teilrechnungen). Belege werden nie gelöscht; Kosten dürfen nicht negativ werden.
- **Zahlungen:** Zahlung (optional „vollständig bezahlt“), Rückerstattung, Statuskorrektur. Zahlungen ändern keine Kosten; offener Bruttobetrag nur, wenn alle Belege einen Bruttobetrag haben.

**Beträge strikt getrennt:** ursprünglicher Bestellwert (`expected_net_total`), aktuell bestätigter Wert (aktuelle AB), tatsächliche Nettokosten.

**Ist-Kosten:** direkt erfasster Betrag **oder** Belege, nie beides. Der erste Beleg ersetzt einen direkten Betrag nur nach ausdrücklicher Bestätigung (protokolliert).

**Kostenverteilung:** Standard ist der Auftrag der Bestellung; optional feste Beträge. Gespeicherte Verteilungen dürfen die Ist-Kosten nie übersteigen. Sinken die Ist-Kosten später (Gutschrift, Storno, geänderter direkter Betrag), wird der Beleg trotzdem erfasst; die Verteilung wird nicht still gekürzt, sondern als ungültig markiert (Hinweis mit „Verteilung korrigieren …“, Verlaufseintrag, `allocationExceeded` in Detail und `costsByOrder`). `costsByOrder` bezieht stornierte Bestellungen mit ein.

**Stornieren:** über „Weitere Aktionen“ mit optionalem Grund; Lieferungen, Belege, Zahlungen, Dokumente und Ist-Kosten bleiben, Gutschriften und Rücksendungen sind weiter möglich, neue Fassungen nicht.

**Oberfläche:** kompakter Kopf mit drei Status, drei Beträgen (einzige Betragsübersicht) und Lieferanten-/Kundennummer; Bereiche Bestellung (Bearbeiten über eigene Aktion), Auftragsbestätigungen, Lieferungen, Rechnungen und Gutschriften, Zahlungen, Dokumente und Verlauf (einklappbar); jede Erfassung in einem kleinen Dialog (`purchase-order-dialogs.js`). Die Übersicht hat kein Aktionsmenü je Zeile; Vorgänge werden auf der Detailseite erfasst. Status in der Liste: „Entwurf“, „Storniert“ oder „Bestellt · Lieferung · Zahlung“. Lieferanten-Schnellanlage über den Plus-Knopf neben der Suche (eigener Dialog über dem Bestelldialog).

**Bestandsdaten (`0030`):** bisherige Rechnungen gelten als normale Rechnungen; manuell gesetzte Liefer-/Zahlungsstatus werden als Korrekturereignis übernommen.

**Bewusst offen:** E-Mail-Versand an den Lieferanten, Bestellungen auf der Auftragsdetailseite, Positionsvorschläge aus der Auftragsgrundlage, Wareneingang je Position, Mahnwesen/Bankanbindung. Abgrenzung: Lieferscheine (Phase 3.4.2) betreffen die Übergabe von Material an Kunden/Baustellen, nicht die Beschaffung.

Ursprüngliche Planung:

Bestellungen sind **an Lieferanten gerichtete Beschaffungsdokumente**, keine Rechnungen und keine Lager- oder Wareneingangsbuchungen. Ziel ist die einfache Erstellung einer einheitlichen Bestellung als PDF aus Calight.

- Bestellung zu einem Auftrag erstellen; bei Bedarf auch projekt- und auftragsunabhängige Beschaffung ermöglichen.

- Lieferant aus vorhandenen Stammdaten wählen; Liefer- und Bestellanschrift sowie Ansprechpartner bei Bedarf ergänzen.

- Materialbedarf aus der verbindlichen Auftragsgrundlage einschließlich angenommener Nachträge als Vorschlag übernehmen oder Positionen frei erfassen; Übernahme bleibt bewusst editierbar.

- Positionen mit Bezeichnung, Menge, Einheit und gegebenenfalls Einkaufspreis für den Bestellbeleg speichern, damit der ursprüngliche Beleg später reproduzierbar bleibt.

- Eigene Bestellnummer, Datum, optional Liefertermin, Referenz und knapper Bearbeitungsstatus; konkrete Statusfolge vor Implementierung festlegen.

- Einheitliches Bestell-PDF über die zentrale Dokumentvorlage erzeugen und ausgestellte Fassungen unveränderlich archivieren.

- Für die Nachkalkulation **tatsächliche Gesamtkosten je Bestellung** erfassen; Einzelartikel müssen nicht als eigener Wareneingangs- oder Verbrauchsprozess nachverfolgt werden.

- Keine Lagerbestände, Reservierungen, Wareneingangspositionen, automatische Lieferantenkommunikation oder vollständige Warenwirtschaft als Voraussetzung.

- Bestehende Materialbedarfslisten erhalten und bei Bedarf als Ausgangspunkt nutzen; keine doppelte Material- oder Preislogik schaffen.

## Phase 3.4.2 – Zentrale Dokumentenübersicht und geschäftsbezogene Anhänge (implementiert, Migration `0031`)

**Grundsatz:** Calight ist **kein Dokumentenmanagementsystem** und kein allgemeiner Datei- oder Projektdateimanager. Es gibt keine Ordner, Tags, Volltextsuche, Versionierung, Freigabe-Workflows, öffentliche Links oder DMS-Anbindung.

**Architektur:**
- Vorhandene Fachdokumente bleiben unverändert in ihren Modulen und Ablagen (Angebots-PDFs, Bestell-PDFs und Lieferantenbelege, Rapport-PDFs und Bestätigungsnachweise, Aufmaß-PDFs, Tagesbericht-PDFs und -Anhänge). Die Übersicht ist eine **Leseprojektion** (`DocumentService`, `DocumentRepository`) und verlinkt auf die bestehenden, rechtegeprüften Download-Routen. Keine Kopien, keine Verschiebung, keine zweite Archivierung.
- Neu sind nur **allgemeine Anhänge** (`attachments`) mit Zuordnungen (`attachment_links`) zu Kunde, Ansprechpartner, Projekt, Angebot und Auftrag. Eine Datei wird einmal gespeichert (`APP_DOCUMENTS_PATH/attachments/JJJJ/MM/<uuid>.<ext>`), Typ am Inhalt geprüft (PDF, Bilder), höchstens 15 MB.
- Kontext: Dokumente erscheinen direkt beim zugeordneten Objekt und indirekt bei dessen Kunde/Projekt/Auftrag (z. B. Rapport-PDF beim Auftrag), je Liste nur einmal.

**Oberfläche:**
- „Allgemein → Dokumente“: reine Lese- und Downloadübersicht (Suche, Dokumentart, Kunde, Projekt, Auftrag – auch indirekt –, Zeitraum, Dateityp, Sortierung, Seiten, Tabelle/Karten). Kein Hochladen, Bearbeiten oder Löschen.
- Bereich „Dokumente“ bei Kunde, Projekt, Angebot und Auftrag: zugehörige Dokumente, „Dokument hochladen“ (Datei, optional Titel/Beschreibung; beim Kunden optional zusätzlich ein Ansprechpartner) und Entfernen eigener Anhänge.

**Rechte:**
- Übersicht und Dokumentbereiche setzen `documents.read` voraus (Büro/Admin). Techniker sehen ihre Dokumente weiterhin nur in den Fachmodulen.
- Fachdokumente: Rechte des Fachmoduls (z. B. `offers.read`, `workreports.read`); Lieferantenrechnungen und ausgegebene Bestell-PDFs (mit Preisen) zusätzlich `costs.read`.
- Allgemeine Anhänge: sichtbar nur, wenn der Benutzer **jedes** zugeordnete Objekt lesen darf (keine Rechteausweitung durch Mehrfachzuordnung). Hochladen/Zuordnen erfordert Schreibrecht auf jedes Ziel; Entfernen einer Zuordnung Schreibrecht auf dieses Objekt. Mit der letzten Zuordnung wird der Anhang samt Datei gelöscht; Fachdokumente sind über diesen Weg nie löschbar.
- Zuordnungen auf nicht mehr vorhandene Objekte werden ignoriert.

**Bewusst offen:** serverseitige SQL-Pagination der Projektion (derzeit Zusammenführung im Server, ausreichend für überschaubare Mengen); Upload-Ereignisse im fachlichen Verlauf der Objekte. Lieferscheine (Phase 3.4.3) werden als weitere Quelle der Projektion ergänzt.

## Zentrale Stundenbasis (Migration `0037`, Abschluss vor Phase 3.4.4)

**Grundsätze:** Rapporte und Tagesberichte sind eigenständige Quellen tatsächlicher Mitarbeiterstunden. Die Zeiterfassung führt alle Stunden zusammen und ergänzt allgemeine Tätigkeiten sowie Uhrzeiten. Ein Korrekturrapport ersetzt seinen Vorgänger vollständig; ausschließlich die jeweils gültige Fassung ist maßgeblich. Die Stundenmenge eines Berichts kann nicht durch die Zeiterfassung verändert werden. Die Nachkalkulation verwendet nur die zentrale Ist-Stundenbasis.

- **Eine Basis:** `time_entries` mit Herkunft Rapport, Tagesbericht oder manuell; je Berichtsstundenposition genau eine Buchung (eindeutige Referenz, Löschung per Kaskade). Gleiche Mitarbeiter, Tage oder Aufträge werden nie automatisch zusammengeführt.
- **Rapport:** Stunden erscheinen sofort am Leistungsdatum (Entwurf als „Entwurf“ gekennzeichnet); das Einreichen erzeugt keine zweite Buchung. Korrekturentwürfe wirken nicht; beim Einreichen ersetzt die Korrektur atomar die Buchungen der Vorgängerfassung. Ergänzte Uhrzeiten werden nur bei eindeutig gleicher Position (Mitarbeiter, Datum, Dauer) übernommen. Ersetzte Fassungen bleiben vollständig erhalten.
- **Tagesbericht:** Stunden erscheinen automatisch; Stundenkorrekturen am Bericht wirken sofort (ohne Differenzbuchung, mit Benutzer). Die Auftragszuordnung kann vom Büro gesetzt, geändert oder entfernt werden – die Stunden folgen (protokolliert). Die frühere separate „Stundenübernahme“ entfällt.
- **Zeiterfassung:** Tag/Woche/Monat zeigen alle Herkünfte mit Kennzeichnung und Link zum Bericht. Für Berichtsbuchungen werden nur Beginn, Ende, Pause, Reisezeit und Einsatzart ergänzt; Ende − Beginn − Pause muss exakt der Berichtsdauer entsprechen (sonst eigener Zeitblock oder Berichtskorrektur). Manuelle Zeitblöcke immer mit Beginn und Ende (keine reine Dauer); nur Stunden aus Tagesberichten und Rapporten dürfen ohne Uhrzeiten bestehen. Überschneidungsprüfung über alle Buchungen mit Uhrzeiten.
- **Einstellungen → Arbeitserfassung** (nur Administratoren): „Berichtsstunden ohne Uhrzeiten erlauben“ (Standard: an; betrifft nur Tagesberichts- und Rapportstunden). Aus: Berichtsstunden ohne Uhrzeiten zählen voll, sind aber „Uhrzeiten fehlen“; Auswertungen weisen sie gesondert aus.
- **Bereinigung (Migration `0038`):** Die für die Überführung eingeführte Altfallverwaltung und die frühere Quellenwahl (`time_source_choices`) wurden entfernt. **Rapporte, Tagesberichte und manuelle Zeiterfassung erzeugen gemeinsam genau eine zentrale Ist-Stundenbasis**; es gibt keine konkurrierenden Stundenquellen. Vorhandene Testbuchungen bleiben erhalten und zählen regulär.

## Phase 3.4.3 – Zeiterfassung (abgeschlossen, Migrationen `0032`, `0033`, `0034`; seit `0037` zentrale Stundenbasis)

**Grundsatz:** tatsächliche Arbeits- und Reisezeiten je Mitarbeiter und Tag – keine Lohn-, Reisekosten- oder Personalverwaltung, keine Stempeluhr, kein GPS, keine automatischen Pauschalen oder steuerlichen Einstufungen.

- **Zeitblöcke:** Datum, Beginn, Ende (Ende ≤ Beginn = Folgetag), Pause, Reisezeitanteil, Einsatzort (Freitext, `0049`) mit Schalter „Auswärtstätigkeit“ (setzt die Einsatzart: an = Auswärtstätigkeit, aus = Erste Tätigkeitsstätte bei angegebenem Ort), Auftrag/Kostenstelle und Bemerkung; Beginn und Ende sind Pflicht. Tätigkeitsarten gibt es seit Migration `0044` nicht mehr; der Erfassungsdialog bietet „Arbeitszeit“ oder „Abwesenheit“.
- **Begriffe und Rechnung überall gleich:** Nettozeit = Ende − Beginn − Pause; Reisezeit ist Teil der Nettozeit (≤ Nettozeit, ein reiner Fahrtblock hat Reisezeit = Nettozeit); übrige Arbeitszeit = Nettozeit − Reisezeit. Reisezeit gehört zum Auftrag des Blocks.
- **Über Mitternacht:** Die Bruttozeit wird nach Uhrzeit auf die Kalendertage verteilt; Pause und Reisezeit (ohne eigene Uhrzeit erfasst) im Verhältnis der Bruttozeit, auf Minuten gerundet. Tag, Woche, Monat, Büroauswertung und Ist-Stunden je Auftrag verwenden dieselben Kalendertag-Anteile (`split`); die Tagesansicht zeigt die Fortsetzung vom Vortag, die Auswertung zeigt bei Blöcken an der Zeitraumgrenze Anteil und Gesamtblock. Die Auftragssumme ohne Zeitraum ist unabhängig von der Aufteilung.
- **Reisekosten und Auslagen (Dialog je Tag, seit Migration `0043`):** 1. Auswärtstätigkeit und Verpflegung (Kategorie, Einsatzort, Inland/Ausland, optionale Abwesenheitsdauer, Übernachtung, gestellte Mahlzeiten, Bemerkung) mit rechnerischer Verpflegungspauschale; 2. mehrere dienstliche Privat-Pkw-Fahrten (Kilometer, Strecke, Zweck, optional Auftrag/Kostenstelle) mit rechnerischem Kilometerbetrag; 3. Auslagen mit Betrag, Zweck, Auftrag/Kostenstelle und Beleg. Pauschalen, Kürzungen, Abwesenheitsgrenze und Kilometersatz sind globale Betriebseinstellungen. Referenzwerte, keine steuerliche Freigabe, Auszahlung oder Lohnbuchung; Auslandspauschalen, Dreimonatsfrist, erste Tätigkeitsstätte und Eigenzahlungen prüft das Büro.
- **Ansichten:** Woche (Start) und Monat als Kalenderraster mit sieben Spalten Mo–So (auch auf Smartphones), ISO-Kalenderwoche, heutiger Tag hervorgehoben, Klick öffnet den Tag; Monat mit Summen für Nettozeit, Reisezeit, übrige Arbeitszeit, Kilometer und Auslagen. Für das Büro Mitarbeiterauswahl und Auswertung nach Zeitraum, Mitarbeiter und Auftrag.
- **Ist-Stunden (`TimeTrackingService::actualHoursForOrder`):** seit `0037` ausschließlich aus der zentralen Stundenbasis (siehe oben); die frühere Quellenwahl ist mit `0038` entfernt. Auslagen und Kilometer werden nicht bewertet.
- **Schnittstelle für die Nachkalkulation (Phase 6):** `actualHoursForOrder(orderId, actor, from?, to?)` liefert Kalendertag-Anteile (`items` mit Mitarbeiter, Kalendertag, Beginntag, Herkunft und Bericht, Netto-, Reise- und übriger Arbeitszeit, Kennzeichen „Uhrzeiten fehlen“, Kostensatz-Snapshot nur mit `costs.read`), Summen je Mitarbeiter und Herkunft sowie Gesamtsummen.
- **Kostensatz:** Snapshot beim Anlegen, nur mit `costs.read` sichtbar; Bewertung in Phase 6.
- **Rechte:** `timesheet.own` (eigener Mitarbeiterdatensatz, aktive Mitarbeiter, Techniker nur freigegebene Aufträge), `timesheet.manage` (alle Mitarbeiter, Korrekturen, Auswertung).
- **Bestandsdaten (`0033`):** bisherige Blöcke „Fahrt“ behalten ihre Tätigkeit und erhalten die gesamte Nettozeit als Reisezeit (keine Doppelzählung); eine bisherige Einsatzart je Tag wurde auf die Blöcke des Tages ohne eigene Angabe übertragen und bleibt als historischer Wert gespeichert.

**Bewusst offen:** Freigabe-Workflow, Export, Ruhezeit über mehrere Tage, Gültigkeitshistorie der Kostensätze (nur Snapshot je Eintrag), Bewertung der Ist-Stunden (Phase 6).

## Allgemeine Kostenstellen (Migration `0039`, implementiert)

Neben Kundenaufträgen gibt es frei verwaltbare interne Kostenstellen (Stammdaten → Kostenstellen, z. B. K100 Verwaltung & Büro). Überall, wo Arbeitszeiten oder Kosten zugeordnet werden, gibt es **ein** Suchfeld „Auftrag / Kostenstelle“ für Auftrags- und Kostenstellennummern und -bezeichnungen – ohne Typauswahl. Calight bleibt ausdrücklich keine Buchhaltungssoftware.

- **Zeiterfassung:** Manuelle Zeitblöcke und Auslagen auf Auftrag oder Kostenstelle. Rapportstunden folgen ausschließlich dem Auftrag ihres Rapports.
- **Tagesberichte (Migration `0040`):** Kostenziel über dasselbe Feld – Kundenauftrag, allgemeine Kostenstelle (z. B. Angebotsbesichtigung beim Kunden auf K110) oder keines; der Kunde ist seit `0041` optional. Die Zeitbuchungen übernehmen das Ziel; das Büro kann es nachträglich in alle Richtungen wechseln (protokolliert, keine neuen Buchungen). PDF zeigt die Kostenstelle statt einer Auftragsnummer. Rapporte bleiben ausschließlich auftragsbezogen. Gesamtstunden bleiben unverändert; Auftrags-Ist-Stunden enthalten keine Kostenstellenstunden. Die Auswertung gruppiert nach Auftrag / Kostenstelle.
- **Tagesberichte (Migration `0041`):** sichtbare Umbenennung „Bautagesbericht“ → „Tagesbericht“ (technische Namen unverändert). Kunde optional (`daily_reports.customer_id` und `material_requests.customer_id` nullable, Neuaufbau von sieben Tabellen mit Datenerhalt); Materialanforderungen übernehmen die Kostenstelle des Berichts (`material_requests.cost_center_id`). Anlegen: Auftrag/Kostenstelle → Berichtsdatum → Bezeichnung → Kunde → Projekt. Rapporte unverändert auftragsbezogen.
- **Einreichung und Festschreibung (Migration `0042`):** Mitarbeiter reichen Woche oder Monat ein (Betriebseinstellung „Einreichungsrhythmus“), das Büro prüft unter „Zeiterfassung → Freigaben“, bestätigt Hinweise, schreibt fest, gibt mit Begründung zurück oder öffnet einzelne Tage wieder. Sperre je Mitarbeiter und Tag, zentral per Trigger für alle Module (manuell, Tagesberichte, Rapporte inkl. Korrekturen, Tagesangaben, Auslagen). Global einstellbare Prüfgrenzwerte (Standard nach ArbZG). Archivierte, revisionierte PDF-Stundennachweise je Woche/Monat mit festem Datenstand; keine Kostensätze. Gesetzliche Feiertage seit 5.9.2 automatisch: bundesweit und – mit Bundesland in den Unternehmenseinstellungen – landesweit.
- **Abwesenheiten und Kalenderhinweise (Migration `0044`):** Abwesenheiten (Urlaub, Feiertag, Krankheit, Zeitausgleich, Arbeitsfrei, Sonstige; ganztägig oder stundenweise) getrennt von der Ist-Arbeitszeit, in Kalender, Auswertung und Nachweisen; Erfassungsdialog „Arbeitszeit / Abwesenheit“ ohne Tätigkeitsarten; Sperrfehler (rot ✕) und Warnungen (orange ⚠) direkt am Kalendertag; Einreichung ab dem letzten Tag des Zeitraums mit Vollständigkeitsbestätigung. Bewusst nicht: Urlaubsanspruch, Anträge, Sollzeiten, Zeitkonten. Feiertage erkennt das System seit 5.9.2 automatisch (ohne Buchung oder Gutschrift).
- **Tagesberichte abschließen (Migration `0045`):** Status Entwurf, eingereicht, festgeschrieben, zur Korrektur geöffnet, storniert mit Protokoll; archivierte PDF-Revisionen; Einzel- und Sammelfestschreibung mit der Arbeitszeitfreigabe; offene Tagesberichte blockieren die Zeiterfassungseinreichung; Storno entfernt die Zeitbuchungen (nur auf offenen Tagen). Oberfläche: Status und Aktionen im Kopfbereich, kompaktes Datumsfeld, vereinfachte Zuordnung, Stundenzeilen ohne Positionszuordnung, Statusfilter. Dokumentenübersicht mit festgeschriebenen Wochen-/Monatsstundennachweisen und archivierten Tagesbericht-PDFs (aktuell/ersetzt, nur referenziert, rechtegeprüft).
- **Bestellungen:** Hauptzuordnung auf Auftrag oder Kostenstelle; gemischte Bestellungen über die vorhandene Kostenverteilung (feste Nettobeträge je Auftrag oder Kostenstelle). Eine positionsweise Zuordnung sieht die Bestellarchitektur nicht vor und wurde bewusst nicht eingeführt.
- **Übersicht je Kostenstelle und Kalenderjahr:** Arbeitszeit (zentrale Zeitbuchungen nach Buchungstag); mit `costs.read` Bestellkosten (Bestelldatum, nur bekannte Ist-Kosten, bei Verteilung nur der zugeordnete Betrag) und Auslagen. Keine Umlagen, Zuschläge, Hierarchien oder Verteilungsschlüssel.
- **Vorlage:** Zehn typische Kostenstellen (K100–K190) optional übernehmbar, idempotent.

## Phase 3.4.4 – Monteurs-Interface

Mobile, auf das Wesentliche reduzierte Oberfläche für Monteure: Zeiterfassung als Einstieg, dazu Tagesberichte, Rapporte, Aufmaße und Materialanforderungen der freigegebenen Aufträge. Nutzt die vorhandenen Fachmodule und Rechte; keine eigene Datenhaltung.

### Phase 1 – mobile Grundarchitektur (implementiert, Migration `0046`)

- **Eigenständiges Frontend** unter `/mobile/` in derselben Anwendung: eigenes Layout (`templates/layout/mobile.php`, `assets/mobile.css`, `assets/mobile.js`), kompakter Kopf mit Benutzermenü, feste Navigation unten (Start · Aufträge · Zeiten · Mehr), Karten und Listen statt Tabellen. Dieselbe Session, API, Fachlogik, Datenbank, Benutzerverwaltung und Modulkonfiguration; keine zweite Instanz.
- **Routen:** `/mobile/` (Startseite), `/mobile/orders` (Suche, Filter Aktiv/Abgeschlossen/Abgerechnet/Alle, serverseitige Seiten), `/mobile/orders/{id}` (Auftragsdetail), `/mobile/times` (Tageszeiten, nur lesend), `/mobile/more`, `/mobile/manifest.webmanifest`, `/mobile/sw.js`, `POST /interface` (Oberflächenwechsel).
- **Einstieg:** Monteure landen nach der Anmeldung mobil, Büro und Administratoren in der Büroansicht. Büro/Administratoren wechseln über das Benutzermenü (Recht `interface.switch`); die Auswahl wird als `users.preferred_interface` gespeichert. Keine Weiterleitung nach Bildschirmgröße. Optional `APP_MOBILE_HOST`: Auf diesem Hostnamen führt der Einstieg immer zum mobilen Frontend (gleiche Routen, keine Cross-Origin-Aufrufe).
- **Rechte:** Die mobile Oberfläche ist keine Sicherheitsgrenze. `AuthorizationPolicy` ordnet die Routen den bestehenden Rechten zu (`dashboard.read`, `orders.read`, `timesheet.own`); Datensatzrechte (z. B. Monteure nur freigegebene Aufträge) prüfen die Fachdienste. Projektionen aus `MobileWorkspace` enthalten keine Preise, Summen, Kostensätze oder Kalkulationsdaten – für alle Rollen.
- **Startseite:** Arbeitszeit des Tages, Prüfhinweise der Woche aus `TimeApprovalService::check`, offene eigene Vorgänge (Tagesberichte, Rapport- und Aufmaßentwürfe, Materialbedarf), Schnellzugriffe und aktuelle Aufträge – nur tatsächliche Daten, nur aktive Module und Schreibrechte.
- **Auftragsdetail:** Kopf, Kunde/Projekt, Einsatzort (Baustellenadresse des Projekts, Kartenlink), Ansprechpartner mit `tel:`/`mailto:`-Links, beauftragte Leistungen (Nummer, Kurztext, Menge, Einheit; aus `OrderBasisPositions` ohne Preise), Unterlagen (`documents.read`), Tagesberichte, Rapporte, Materialbedarf und Aufmaße. Erfassungseinstiege übernehmen den Auftrag über die vorhandenen Einstiege (`create_for` bzw. Auftragsreiter).
- **PWA-Grundlagen:** Manifest (Name, Icons, `standalone`, Start und Scope `/mobile/`), Service Worker nur als Hinweisseite bei fehlender Verbindung; er speichert keine Seiten, API-Antworten, Dokumente oder Zugangsdaten. Mobile Seiten werden mit `Cache-Control: no-store` ausgeliefert. Service Worker benötigt HTTPS (oder localhost).
### Phase 2 – mobile Zeiterfassung (implementiert, ohne Migration)

- `/mobile/times` ist die vollständige persönliche Zeiterfassung: Ansichten Tag (Buchungen, Abwesenheiten, Reisekosten, Tageshinweise), Woche (sieben Tage als Liste mit Stunden, Status, Sperrfehlern/Warnungen) und Monat (kompakter Kalender), Datumsnavigation und „Zu heute“. Maßgeblich ist ausschließlich der über `employees.user_id` zugeordnete Mitarbeiter; keine Mitarbeiterauswahl und keine Zuordnung über Namen. Ohne Zuordnung erscheint ein Hinweis, persönliche Erfassungsaktionen sind ausgeblendet (`TimeTrackingService::ownEmployee`). Büro und Administratoren erfassen eigene Zeiten wie Monteure, sobald ihnen ein Mitarbeiter zugeordnet ist.
- Mobile Formulare (Vollbild-Blatt, Speichern unten erreichbar, Rückfrage bei ungespeicherten Änderungen, nach dem Speichern zurück zur Tagesansicht) für manuelle Zeitblöcke (Beginn/Ende/Pause/Reisezeit oder – laut Betriebseinstellung – nur Dauer, Auftrag/Kostenstelle, Einsatzart, Bemerkung), Uhrzeiten zu Rapport- und Tagesberichtstunden (Dauer unveränderlich), Abwesenheiten (alle Arten, ganztägig oder stundenweise), Auswärtstätigkeit und gestellte Mahlzeiten, mehrere Privat-Pkw-Fahrten, Auslagen mit Beleg per Kamera oder Datei. Aus einem Auftrag geöffnet, ist dessen Zuordnung vorbelegt (`/mobile/times?form=entry&order=<id>`).
- Einreichung von Woche bzw. Monat mit Vollständigkeitsbestätigung, Sperrfehler und Warnungen, Freigabestatus, Rückgabegründe und eigene archivierte Stundennachweise; eingereichte und festgeschriebene Tage nur lesend. Keine Bürofreigaben und keine fremden Zeiten.
- Umsetzung ausschließlich als Client der bestehenden API `/api/time-tracking/*` (`assets/mobile-times.js`); Berechnung, Validierung, Sperren und Pauschalen bleiben serverseitig.
- **Kaufmännischer Schutz:** neues Recht `commercial.read` (Büro, Administratoren). Ohne dieses Recht entfernt `ConfidentialDataFilter::salesValues` Einzelpreise, Auftrags- und Nachtragssummen, Aufmaßbeträge und die vollständige Auftragsgrundlage aus `/api/orders`, der Auftragsdetailseite und allen Aufmaß-Antworten; Sortierung nach Summe ist dann nicht möglich, das Aufmaß-PDF (Kundendokument mit Preisen) nur mit `commercial.read`. Leistungsbeschreibungen, Mengen, Einsatzorte und Kontaktdaten bleiben sichtbar.

### Phase 3 – mobile Tagesberichte und Rapporte (implementiert, ohne Migration)

- Übersichten `/mobile/daily-reports` und `/mobile/rapports` (serverseitige Suche, Statusfilter, Seiten, optional je Auftrag) mit Datum, Bezeichnung bzw. Nummer, Kunde, Auftrag/Kostenstelle, Stunden und Status; Datensatzrechte aus `DailyReportService::page` bzw. `WorkReportService::page`, ohne Kosten und Preise (`MobileWorkspace::dailyReports/workReports`).
- Anlegen über die gemeinsamen Anlegedialoge der Fachmodule (`CalightDailyReports.create`, `CalightWorkReports.openCreateDialog`) – dieselben wie in der Büroansicht; aus dem Auftrag mit vorbelegtem Auftrag (`?create_for=<auftrag>`).
- Bearbeiten unter `/mobile/daily-reports/{id}` und `/mobile/rapports/{id}` mit **denselben Editoren** (Templates `daily-reports/show`, `work-reports/show`, Skripte `daily-report-detail.js`, `work-report-detail.js`, `material-requests.js`) im mobilen Layout: alle berechtigten Funktionen (Zuordnung, Kunde/Projekt, Stunden mehrerer Mitarbeiter mit Datum und Tätigkeit, Material, Fotos/Anhänge per Kamera oder Datei, Materialbedarf bei aktiver Beschaffung, Speichern, Einreichen, PDF-Vorschau, archivierte Fassungen, Korrekturrapport, Kundenbestätigung). Links erzeugen die Editoren über `Calight.paths`, sodass sie in der jeweiligen Oberfläche bleiben. Stunden-/Materialpositionen erscheinen mobil als Karten.
- Neue Stundenpositionen werden mit dem eigenen Mitarbeiter vorbelegt, solange er noch keine Position hat (`ownEmployeeId` in den Referenzdaten, nur über `employees.user_id`); weitere Mitarbeiter bleiben frei wählbar.
- Mobil ausgeblendet (Büroaufgaben): Festschreiben, Zurückgeben, Wieder öffnen, Stornieren von Tagesberichten; kaufmännische Bearbeitung, Rücklauf-Upload, Versandvermerk und nachträgliche Auftragszuordnung von Rapporten.
- Kundenunterschrift `/mobile/rapports/{id}/sign`: bestehendes Template und Skript (ohne Navigation und Preise, an `submittedSha256` gebunden), Rückkehr in den mobilen Rapport. Bei deaktivierter Arbeitserfassung erscheint ein Hinweis, die Unterschrift ist gesperrt (zusätzlich lehnt der Server Schreibzugriffe ab).
- Lebenszyklen, zentrale Stundenbuchungen, Sperren, automatische Regieauftragsanlage und Korrekturlogik bleiben unverändert in den Diensten.

### Materialbedarf und Aufmaße mobil (ohne Migration)

- `/mobile/material-requests`: Übersicht (Suche, Status Offen/Erledigt/Alle, je Auftrag) als Karten mit Auftrag/Kunde und Herkunft aus dem Tagesbericht; Anlegen, Bearbeiten, Löschen und – mit `materials.manage` – Erledigen über die gemeinsamen Bausteine `CalightMaterialRequests` und die bestehende API. Erfasst wird wie bisher als Freitext (eine Position pro Zeile) mit Wunschtermin und Bemerkung; eine Artikelauswahl aus dem Artikelstamm oder getrennte Mengen-/Einheitenfelder gibt es im Materialbedarf nicht und wurden nicht neu eingeführt. Nur mit aktiver Beschaffung neue Anforderungen; Bestand bleibt lesbar.
- `/mobile/measurements` und `/mobile/measurements/{id}`: Übersicht ohne Beträge und derselbe Aufmaß-Editor wie im Büro (Positionen aus Auftragsgrundlage und Nachträgen, Mengen als Karten); ohne `commercial.read` liefert die API keine Preise. Anlegen über `CalightMeasurements.createForOrder` mit Auftragswahl bzw. vorbelegtem Auftrag (`?create_for=`), Auftragsauswahl nur aus sichtbaren aktiven Aufträgen (`MobileWorkspace::selectableOrders`, OrderVisibility).
- **Aufmaßnachweis ohne Preise** (`GET /api/measurements/{id}/proof-pdf`, `measurements.read`): gleiche Darstellung wie das Aufmaß-PDF ohne Summenteil; abgeschlossene Aufmaße werden je Stand archiviert (eigener Prüfwert). Das **bewertete Aufmaß** (`/pdf`) bleibt unverändert und erfordert `commercial.read`, auch bei direktem Aufruf.
- Schnellzugriffe, „Mehr“, Auftragsaktionen und offene Vorgänge führen in die mobilen Ansichten.
- Auftragswahl für neue Aufmaße kennzeichnet Aufträge ohne aufmaßfähige Positionen (`MobileWorkspace::selectableOrders(..., true)`, gleiche Positionsermittlung wie die Aufmaße) und bietet sie nicht zur Auswahl an; der Server prüft beim Anlegen weiterhin selbst.

### Abschluss Monteurs-Frontend

Funktionsumfang: Anmeldung und Oberflächenwahl, Startseite, Aufträge mit Sichtbarkeit und Zuordnung, persönliche Zeiterfassung mit Abwesenheiten, Reisekosten und Einreichung, Tagesberichte, Rapporte mit Korrektur und Kundenunterschrift, Materialbedarf, Aufmaße mit preisfreiem Nachweis, eigene Nachweise und historische Dokumente – jeweils über dieselben Dienste, API-Regeln, Rechte und Modulprüfungen wie die Büroansicht. PWA: Manifest mit Start und Scope `/mobile/`, Icons, `standalone`, Service Worker ohne Zwischenspeicher (nur Offline-Hinweis), mobile Seiten `Cache-Control: no-store`. Anmeldung (`/login`) liegt außerhalb des Scopes und öffnet sich in installierten Apps mit Browserleiste; iOS führt für installierte Web-Apps eine eigene Sitzung (erneute Anmeldung nötig).

Offen (nicht Teil des Monteurs-Frontends): Offline-Erfassung/Synchronisation, Push, native Apps, Einsatzplanung, mobile Dokumentenübersicht (Monteure haben kein `documents.read`), artikelbezogene Materialpositionen.

- **Bewusst noch nicht:** Offline-Erfassung/IndexedDB/Synchronisation, Push, native Apps und Einsatzplanung. Die Dokumentenübersicht öffnet mobil weiterhin die Standardansicht. (Mitarbeiterzuordnung zu Aufträgen siehe „Auftragssichtbarkeit für Monteure“.)

## Phase 3.5 und 3.6 – überführt

Die früheren Planungen „3.5 Nachkalkulation“ und „3.6 Abrechnungstracking“ sind seit 20.12.2026 in **Phase 5 (Abrechnungsmanagement)** und **Phase 6 (Nachkalkulation und Wirtschaftlichkeit)** zusammengeführt. Alle bisherigen Punkte sind dort enthalten (Abschlags-/Schlussrechnungen ohne Doppelzählung, Abrechnungsstand und offene Leistungen, bewusste Bestätigung des Abschlusses, keine Faktura/Zahlungsbuchhaltung; Soll aus Auftragsgrundlage und Nachträgen, Ist aus zentraler Stundenbasis und Bestellungen, Auslagen nur nach Entscheidung, Regieaufträge, fortlaufende Auswertung).

## Phase 3.7 – Lieferscheine und Liefernachweise (geplant)

Lieferscheine dokumentieren **an Kunden oder Baustellen tatsächlich übergebene Materialien beziehungsweise Gegenstände**. Sie sind unabhängig von Bestellungen, Tagesberichten, Aufmaßen und Rapporten.

- Lieferschein in der Regel zu einem Auftrag erstellen; ein unabhängiger Lieferschein kann bei echtem Bedarf später ergänzt werden.

- Empfänger, Lieferadresse, Datum und optionalen Ansprechpartner aus vorhandenen Daten vorbelegen; Änderungen im Dokument zulassen, ohne Stammdaten rückwirkend zu verändern.

- Gelieferte Positionen mit Bezeichnung, Menge, Einheit und optional Bemerkung erfassen; bei Bedarf aus vorhandenen Auftragspositionen oder Artikeln übernehmen.

- Eigener Lieferscheinnummernkreis und einheitliches PDF ohne standardmäßige Preisangaben.

- Optionale Empfangsbestätigung beziehungsweise Unterschrift; keine Pflicht zu einer komplexen digitalen Signaturfunktion.

- Ausgestellte Lieferscheine und zugehörige Empfängerdaten als unveränderliche Dokumentstände archivieren.

- Kein automatischer Materialverbrauch, keine Lagerbuchung und keine Gleichsetzung gelieferter Mengen mit aufgemessenen oder abrechenbaren Mengen.

## Phase 4 – Einheitliche Kontaktverwaltung mit CardDAV

Verbindliche Planung: [`CONTACTS_CONCEPT.md`](CONTACTS_CONCEPT.md). Die frühere Planung (CardDAV nur lesend, manuelle Kopie in Kundendatensätze, keine allgemeine lokale Kontaktverwaltung) ist damit ersetzt.

**Grundsätze**

- Kontakte (Personen und Organisationen) mit eigener UUID; führend ist die vollständige Original-vCard (4.0, Unterstützung 3.0) einschließlich Fotos und unbekannter Eigenschaften, verarbeitet mit `sabre/vobject`.
- Kontaktbücher: lokal (SQLite, Basissystem) oder CardDAV (externer Server führend, lokaler Lesecache, Schreiben direkt ohne Warteschlange). Rechte global je Rolle und Kontaktbuch; Verwaltung nur Administratoren.
- Geschäftsrollen Kunde und Lieferant werden ausdrücklich vergeben und nur in Calight gespeichert. `customers` und `suppliers` bleiben als Rollentabellen; alle Geschäftsreferenzen und Nummern bleiben unverändert.
- Ansprechpartner sind eigenständige Kontakte mit Beziehung „Ansprechpartner bei/für“ (auch für Privatkunden, ohne künstliche Organisation).
- Kontaktbuchrechte schützen Kontaktdetails; Geschäftspartnerinformationen in bereits berechtigten Vorgängen bleiben immer sichtbar und druckbar.
- Migration wiederaufnehmbar mit Integritätsprüfung, atomarer Umschaltung und Startsperre; keine teilweise umgestellte Anwendung. Keine automatische Zusammenführung von Datensätzen.
- CardDAV-Zugangsdaten verschlüsselt mit dauerhaftem Schlüssel außerhalb der Datenbank (Sicherung, Wiederherstellung und Schlüsselverlust dokumentiert); der Schlüssel ist für den Betrieb ohne CardDAV nicht nötig.
- **Modularität:** Lokale Kontaktverwaltung (Kontaktbücher, Rollen, Beziehungen, Rechte) gehört dauerhaft zum Basissystem und hat keine Laufzeitabhängigkeit von CardDAV. CardDAV ist das optionale Modul `carddav` (standardmäßig aus). Deaktivieren oder Pausieren einzelner Verbindungen und Bücher beendet jede externe Kommunikation, löscht nichts und lässt bestehende Kunden und Lieferanten für neue Vorgänge nutzbar; externe Kontakte bleiben aus dem Cache lesbar und schreibgeschützt. Ein CardDAV-Buch kann jederzeit ohne Serverzugriff dauerhaft in ein lokales Buch umgewandelt werden.

**Reihenfolge:** 4.1 Kontaktgrundlage und Migration → 4.2 Kontaktoberfläche → 4.3 Auswahl in Geschäftsvorgängen → 4.4 CardDAV (lesen, dann schreiben) → 4.5 Konsolidierung. Jeder Schritt hinterlässt eine vollständig konsistente Anwendung.

**Vor 4.1:** Bestandsabfragen auf einer Kopie des Produktivbestands (Konzept 10.2). Der Übernahmeschritt ist ein eigenständiger Konsolenbefehl `contacts:migrate` (entschieden).

## Phase 5 – Abrechnungsmanagement (5.1–5.8.2 implementiert; Testlauf, Sichtprüfung und Praxisabnahme ab 5.5.5 auf OMV ausstehend; 5.9 als Release-Audit fortgeführt, 5.8.3 nach 1.0.0 verschoben, 5.8.4 in 5.9.4 aufgegangen)

Verbindliches Konzept: [`BILLING_CONCEPT.md`](BILLING_CONCEPT.md) (Bestandsanalyse, Statusmodell, Sperrmatrix, Datenmodell, Berechnungsregeln, Migration, Entscheidungen E1–E18). Architektur und Phasenaufteilung am 20.12.2026 freigegeben; jede Teilphase wird einzeln freigegeben.

**Grundsätze:** Die externe Buchhaltungssoftware (beliebig, z. B. Lexware Office oder sevdesk, oder manuelle Rechnungen) bleibt zuständig für Rechnungsstellung, Rechnungsnummern, endgültige Beträge, Umsatzsteuer, Buchhaltung, Zahlungen und Mahnwesen. Calight ermittelt abrechenbare Leistungen, stellt Abrechnungen zusammen, reserviert Leistungen, erzeugt Leistungsnachweise, ordnet externe Belege zu, bildet Korrekturen und Stornos ohne Überschreiben ab und führt den kaufmännischen Auftragsabschluss. Keine zwingende API-Anbindung, keine Cloudabhängigkeit. Standardablauf mit Lexware Office: Calight bereitet vor (ABR-Nummer als gemeinsame Referenz), Lexware schreibt die Rechnung, Calight erfasst sie und schließt kaufmännisch ab (`BILLING_MEASUREMENT_CONCEPT.md` 25.1). Eine Abrechnung entspricht genau einem externen Beleg; Erlösminderungen geben Leistungen nie automatisch frei; fehlende Werte gelten nie als 0 €.

**Architekturentscheidung (20.12.2026, verbindlich für alle Phasen):** Calight ist vollständig unabhängig von der verwendeten Buchhaltungssoftware. Oberfläche, Datenbank, Dienste, API, Meldungen, Tests und Dokumentation sind herstellerneutral (externe Belegnummer, Rechnungsnummer, Belegdatum, Rechnungsbetrag, Rechnungs-PDF; technisch `external_*`). Keine Herstellerabhängigkeit; künftige Schnittstellen austauschbar über das Modul `accounting` (`BILLING_CONCEPT.md` Abschnitt 1.3).

| Teilphase | Inhalt |
|---|---|
| 5.0 | Bestandsanalyse und fachliches Gesamtkonzept (dieses Dokument und `BILLING_CONCEPT.md`) |
| 5.1 | Trennung von Auftragsstatus (Offen, In Bearbeitung, Abgeschlossen) und kaufmännischem Abschluss; Migration bisher „Abgerechnet“ → abgeschlossen + kaufmännisch abgeschlossen (Altbestand) mit unveränderten Schutzmechanismen; `OrderWorkRules` auf Auftragszustand; Schließen bekannter Lücken (Rapportbewertung und Nachträge ohne Statusprüfung). Ohne Abrechnungsfunktion. |
| 5.2 | Abrechnungsverwaltung (Menü „Abrechnungen“, Reiter „Abrechnung“ im Auftrag), externe Rechnungen aus beliebiger Buchhaltungssoftware, Nacherfassung bestehender Rechnungen, Vorbereiten/Reservieren, Abschlagsrechnungen als Betragsbelege, Modul `billing` aktivierbar, Rechte `billing.*` |
| 5.3 | **Umgesetzt (`BILLING_CONCEPT.md` Abschnitt 24).** Rechnungskorrekturen, Gutschriften, Stornos, Ersatzrechnungen, Abrechnungsgutschriften des Auftraggebers, Ausbuchung nicht berechneter Leistungen; Freigaberegeln je Grund |
| 5.4 | **Umgesetzt (vor 5.3 vorgezogen, `BILLING_CONCEPT.md` Abschnitt 21).** Abrechnung aus Rapporten (Teilmengen, Sperre der Wiedereröffnung abgerechneter Bewertungen, Korrekturhinweise); verbindlich: automatische Leistungsübernahme mit Vorauswahl, Leistungszeitraum aus tatsächlichen Leistungstagen, Abrechnungsart je Leistung (nach Aufwand, pauschal, im Auftrag enthalten, Gewährleistung, Kulanz, intern, reiner Nachweis), nachträgliche Leistungszuordnung zu erfassten Rechnungen ohne neuen Erlös (eigene Zuordnungstabelle) – `BILLING_CONCEPT.md` 20.3 |
| 5.4.1 | **Umgesetzt (Zwischenphase, `BILLING_CONCEPT.md` Abschnitt 22).** Neue Informationsarchitektur des Auftrags, Leistungsverzeichnis, zentrale Leistungsstandsberechnung, automatischer Start der Ausführung, Aufmaß-Bedienung (Live-Summen, Restmengen, nur neue Mehrmengen bestätigen, Leistungszeitraum), Gesamtaufmaß, bewertetes Aufmaß mit Preisen. Kaufmännische Behandlung von Mehr-/Mindermengen bewusst mit 5.5 (22.5) |
| 5.4.2 | **Umgesetzt (UI-Konsolidierung, `BILLING_CONCEPT.md` Abschnitt 23).** Übersicht mit Kennzahlen, Handlungsbedarf und drei Auswertungsbereichen, Stundenbudget aus Grundlage und Nachträgen, Leistungsverzeichnis mit Titelfortschritt und gemerktem Zustand, Gesamtaufmaß-Dialog, Ausführungsbereich, Aufmaß-Dokumentansicht mit kumuliertem Stand. Abrechnungsstatus je Aufmaß mit 5.5 |
| 5.5 | Abrechnung aus Aufmaßen einschließlich Teilmengen, kumulativ gerundeter Nachlass, Schutz bei Aufmaßkorrekturen; kaufmännische Entscheidung je Mehr-/Mindermenge; verbindliche Anforderungen in `BILLING_CONCEPT.md` 22.5 und 22.6. Konzept mit Entscheidungen D1–D18: `BILLING_MEASUREMENT_CONCEPT.md` (Teilphasen 5.5.1–5.5.6) |
| 5.5.1 | **Umgesetzt (`BILLING_MEASUREMENT_CONCEPT.md` Abschnitt 17, `BILLING_CONCEPT.md` Abschnitt 26).** Zentrales Mengenmodell (QuantityLedger), Mehrmengenentscheidungen (Vertragspreis, anderer Preis, Nachtrag, nicht berechnen, in Klärung) mit Teilmengen, Mindermengen/Entfall, Beauftragung von Alternativen, Überträge in Nachträge, Wiederaufnahme, Konflikte nach Aufmaßkorrekturen, Prognose nur aus anerkannten Mehrmengen, Abschlusssperre, Leistungsverzeichnis mit Chips, Filtern, Sammelanerkennung und Verlauf |
| 5.5.2 | **Umgesetzt (`BILLING_MEASUREMENT_CONCEPT.md` Abschnitt 18, `BILLING_CONCEPT.md` Abschnitt 27).** Abrechnung aus Aufmaßen: Preisgrundlagen und Segmente in fester Abschlussreihenfolge, Anteile je Aufmaß, Reservierung beim Vorbereiten, Kapazitätsschutz in der Datenbank (409), Rundung je Preisgrundlage, automatischer Nachlass, Dialog „Leistungen abrechnen“ mit allen Einstiegen, Abrechnungsstand je Aufmaß, Editor mit Herkunft und geschützten Preisen; offen: Listenfilter, globale Auftragsauswahl, D11-Oberfläche |
| 5.5.2.1 | **Teilweise umgesetzt (`BILLING_MEASUREMENT_CONCEPT.md` Abschnitt 19, `ui-guidelines.md` „Abrechnungsdialoge und Positionseditoren“).** D6-Korrektur (Nach Vertrag nur für unaufgemessene Positionen, Nullzeilen zählen nicht, ausgelassene Mengen ausgeschlossen, spätere Aufmaße verrechnen vertraglich berechnete Mengen), einheitliche Leistungsauswahl für Angebots-, Regie- und Mischaufträge mit Aufmaß-, LV- und Rapportansicht, Belegart-Vorschlag, Erkennung bestehender Entwürfe, globale Auftragsauswahl, Abrechnungsstand-Filter der Aufmaßliste, gruppierter Positionseditor mit Herkunft, Leistungsnachweise für Aufmaße, kumulierte Fremdrechnungen (D11), Modalgrößen, zentrale Mengenformatierung und Auto-Höhe für Textfelder; offen siehe Abschnitt 19.9 |
| 5.5.2.2 | **Umgesetzt (`BILLING_MEASUREMENT_CONCEPT.md` Abschnitt 20, `ui-guidelines.md` „Abrechnungsdialoge und Positionseditoren“).** Mengenfehler „Faktor 1000“ behoben (strikte Trennung API- und Eingabeformat, `services-model.js`), vereinfachter Ablauf im Reiter „Abrechnung“ (Kennzahlen, Berechnungsdetails, gemeinsame Auswahl „Abrechenbare Leistungen“ für Aufmaße und Rapporte, direkt in den Entwurf), `POST /api/billings/from-selection` mit Rapport-Teilmengen, einheitliches „Jetzt abrechenbar“, Editor mit „Leistungen übernehmen“ und zweizeiligem Kopf, „+“-Menü für Kundenaktionen, Rapportbewertung als Tabelle, Mitarbeiterzuordnung als Dialog, zentrale Korrektur doppelter Trennlinien |
| 5.5.2.3 | **Umgesetzt (`BILLING_MEASUREMENT_CONCEPT.md` Abschnitt 21, `ui-guidelines.md` „Bedienelemente, Felder und Bereiche“).** Fehlende Aufmaßnachweise in gemischten Entwürfen behoben (Anteile gingen beim Ergänzen von Rapporten verloren), Auftragsprognose inkl. zusätzlicher Rapportleistungen, Korrekturen stets am Ursprungsaufmaß (13.3 mit Test), verbindliche Button-, Feld- und Bereichsstandards, gemeinsamer Abrechnungsstand für Aufmaße und Rapporte, Aufmaßliste im festen Raster, vereinfachter Editorkopf, Nummerierung je Gruppe, Spaltenbreiten der globalen Listen |
| 5.5.3 | **Umgesetzt (`BILLING_MEASUREMENT_CONCEPT.md` Abschnitt 22, `BILLING_CONCEPT.md` Abschnitt 28).** Rechnungskorrekturen und Mengenfreigaben: Berichtigung, Korrektur und Storno abgegrenzt; Betrag getrennt von der Leistungsfreigabe (keine, bestimmte, alle); Positionsfreigaben je Aufmaßanteil (jüngstes zuerst) mit anteiligem Nachlass; Datenbankgrenzen (Migration 0075); „Freigegebene Leistungen abrechnen“; Prognose nur nach endgültigen Nachlässen; Freigabe an abgeschlossenen Aufträgen hebt den Abschluss auf (Admin); nachträgliche Zuordnung in 5.5.4 |
| 5.5.4 | **Umgesetzt (`BILLING_MEASUREMENT_CONCEPT.md` Abschnitt 23, `BILLING_CONCEPT.md` Abschnitt 29).** Nachträgliche Leistungszuordnung zu erfassten Rechnungen (Aufmaße, Vertragsleistungen, Rapporte, gemischt; Migration 0076) mit bewusstem Abschluss („Leistungszuordnung vollständig“, Abweichung nach D14, Mehrerlös); Stornieren und Ersetzen mit Aufmaßleistungen; gezielte Aufmaßfreigabe; Ausbuchungen in der Prognose; gruppierte Entwurfskonflikte; große Leistungsauswahl mit Suche, „Im Entwurf enthalten“ und Gesamtbeträgen; kompakte Leistungsnachweise; einheitliche Dateiauswahl; doppelte Titel im Abrechnungseditor behoben |
| 5.5.5 | **Implementiert; Tests geschrieben, auf OMV auszuführen; Praxisabnahme ausstehend (`BILLING_MEASUREMENT_CONCEPT.md` Abschnitt 25).** Auftragsabschluss: eine Abschlussprüfung (`OrderClosureCheck`) für operativen und kaufmännischen Abschluss und Handlungsbedarf (Sperren mit Lösungsweg, bestätigbare Vorgänge, Hinweise); Abschlussdialog mit Direktlinks; „Nicht berechnen“ für Aufmaß- und Vertragsleistungen (Migration 0077) mit eigenem Abrechnungsstand „Nicht berechnet“/„Erledigt“ (25.10); D13 entschieden (fünf Kacheln bleiben); Aufgabenteilung mit Lexware |
| 5.5.6 | **Tests geschrieben (`BillingClosureTest`, `PositionBillingStateTest`), lokal nur Syntax geprüft; Ausführung und Praxisabnahme auf OMV ausstehend (25.8, 25.12).** Praxiswerte 5.753,34 / 5.653,34 / 5.738,40 €; Szenarien A–O und 10.5 abgeglichen; Migration 0077 isoliert geprüft; schreibgeschützte Laufzeitprüfung `bin/billing-performance-check.php` |
| 5.6 | **Implementiert; Tests geschrieben, auf OMV auszuführen; Praxisabnahme ausstehend (`BILLING_CONCEPT.md` Abschnitt 30).** Abschlags- und Schlussrechnungen: Schlussrechnung als Vorschlag aller noch verfügbaren Leistungen im bestehenden Editor, Abschlagsverrechnung mit Vorschlag, Teilverrechnung und Ausschluss, Überdeckung sichtbar ohne Kappung, Zusammenfassung, offene Restmengen mit Sammelbestätigung „entfallen“, höchstens eine wirksame Schlussrechnung je Auftrag, Schutz beim Vorbereiten und Erfassen (Migration 0078, nur Trigger). Teilrechnungen rechnen Leistungen endgültig ab, verrechnen aber keine Abschläge. Auftragsübergreifende Sammelrechnungen entfallen (22.12.2026) |
| 5.6.1 | **Abgeschlossen (23.12.2026), Tests auf OMV auszuführen (`BillingFinalCorrectionsTest`).** Abschlusskorrekturen: Zusammenfassung, Reihenfolge vorbereiteter Abrechnungen, 0-€-Storno, Nacherfassung als Schlussrechnung, Trigger in Cent mit Korrekturkette (Migration 0079), überarbeitete Leistungsauswahl (`BILLING_CONCEPT.md` 30.12). Phase 5.6 ist damit abgeschlossen |
| 5.7 | Dokumente und Rechnungsanlage (Entscheidungen: `BILLING_MEASUREMENT_CONCEPT.md` Abschnitte 25.9 und 26). Bisherige Vormerkungen aus 5.3.1 und 5.5.2.1 gehen in 5.7.4 auf |
| 5.7.1 | **Implementiert; Tests (`PdfLayoutTest`, `PdfTemplateTest`) und Sichtprüfung per `bin/pdf-samples.php` auf OMV ausstehend (`pdf-templates.md`).** Gemeinsame PDF-Seitenvorlagen „Klassisch“ und „Kompakt“, Standard je Dokumentart in den Einstellungen, optionales Überschreiben beim Export, systemweite typografische Regeln (26.1) |
| 5.7.1.1 | **Implementiert; Tests und Sichtprüfung per `bin/pdf-samples.php` auf OMV ausstehend.** PDF-Feinschliff: eingebettete Schrift Noto Sans (Helvetica wählbar), größere Schriftgrößen und stärkere Kontraste, Fußzeile nach Inhaltsbreite, Summenblock nie allein auf Folgeseite, PNG-Logos mit Transparenz, realistische Musterdokumente je Dokumentart, wirkungslose Seitenlayout-Einstellungen entfernt (`pdf-templates.md`) |
| 5.7.1.2 | **Implementiert; Abschluss von 5.7.1. Tests und Sichtprüfung auf OMV ausstehend.** Kurze Titel zusammenhalten, keine einzelne Position auf Folgeseiten, Kurz-/Langtext-Hierarchie, Musterangebote mit Titelübersicht wie im echten Angebot, Firmenname nach Grußformel (`pdf-templates.md`) |
| 5.7.1 Feinschliff | **Implementiert; Phase 5.7.1 abgeschlossen. Tests und Sichtprüfung auf OMV ausstehend.** Neu gegliederte Einstellungen „Dokumentlayout“, Musterangebote über den echten Angebotsrenderer mit den gespeicherten Bedingungen, genauere Umbruchschätzung für Titelgruppen (`pdf-templates.md`) |
| 5.7.2 | **Implementiert, Feinschliff 5.7.2.1 (Seitenumbruch, keine gekürzten Angaben, Mehrmengen als Folgezeile, Belege einzeln in der Zusammenfassung, Festschreibung beim Vorbereiten); Tests (`ServiceStatementTest`, `ServiceStatementModelTest`, `PdfLayoutTest`) und Sichtprüfung per `bin/pdf-samples.php` auf OMV ausstehend (`BILLING_MEASUREMENT_CONCEPT.md` 26.2.1/26.2.2).** Leistungsaufstellung als Anlage zur externen Rechnung, ab „Vorbereitet“, ABR-Nummer als Referenz, kopierbarer Rechnungstext, Archivierung (26.2). Schlussrechnung wahlweise als Restleistungsaufstellung oder als Gesamtleistungsaufstellung mit nachvollziehbarer Verrechnung früherer Teilrechnungen und Abschläge; Vorlagen „Klassisch“ und „Kompakt“ bleiben |
| 5.7.3 | **Implementiert; Tests (`InvoiceTest`, `InvoiceDocumentTest`) und Sichtprüfung per `bin/pdf-samples.php` (50–56) auf OMV ausstehend (`BILLING_MEASUREMENT_CONCEPT.md` 27).** Optionale eigene Rechnungserstellung (Modul „Eigene Rechnungen erstellen“, standardmäßig aus): Vorschau ohne Nummer, verbindliche Erstellung mit Nummernkreis RE, Festschreibung und Archivierung in einer Transaktion; 19 %, § 13b, § 19; Teil-, Abschlags- und Schlussrechnung mit bestätigten Abschlagszahlungen; Korrektur und Storno als eigener Beleg (RK). Keine E-Rechnung, keine Buchhaltung |
| 5.7.3.1 | **Implementiert; Tests (`InvoiceTest`, `InvoiceDocumentTest`) auf OMV ausstehend (`BILLING_MEASUREMENT_CONCEPT.md` 27.9).** Feinschliff: breiterer, gruppierter Rechnungsdialog mit Feldvalidierung, Summenübersicht vom Server und Aktionsleiste mit PDF-Vorschau; kompakter Summenblock im PDF, Verrechnungstabelle nur bei Verrechnung, IBAN in Vierergruppen; Einstellung Positionslangtexte; Leistungszeitraum aus Aufmaß- und Rapportzeiträumen; festgeschriebene Steuer früherer Belege; Schutz ausgestellter Rechnungen in der Datenbereinigung |
| 5.7.4 | **Implementiert; Phase abgeschlossen. Tests (`PdfLayoutTest`, `DocumentOutputTest`) und Sichtprüfung per `bin/pdf-samples.php` auf OMV ausstehend (`pdf-templates.md`, `BILLING_MEASUREMENT_CONCEPT.md` 28).** Kopfbereich der Layout-Engine; Angabenblöcke mit dynamischer Beschriftungsspalte, nie abgeschnittene Tabellenköpfe, überspannende Titelzeilen, vereinfachte Summen beim bewerteten Aufmaß, Rapportkopf ohne Doppelungen, Bestätigungsblock mit vollständiger Prüfsumme als zusammenhängender Block. Archivierte Originale unverändert |
| 5.7.5 | **Implementiert; Tests (`DocumentIntegrityTest`, `documents.test.js`), Migration 0083 und Archivprüfung des Bestands auf OMV ausstehend (`BILLING_MEASUREMENT_CONCEPT.md` 29).** Dokumentintegrität: SHA-256-Prüfung jedes archivierten Originals beim Abruf, abweichende oder fehlende Dateien werden nie ausgeliefert und protokolliert; Trigger schützen Archivzeilen und Referenzprüfsummen; `php bin/console documents:verify`; Prüfung je Dokument in der Dokumentenübersicht. Keine Signatur, keine externen Dienste |
| 5.8 | Abrechnungsübersicht und Abschlussprüfungen (vorhandene Berechnungen wiederverwenden, performante Abfragen ohne Abfragen je Auftrag, Rechte und deaktivierte Module beachten, keine Zahlungs- oder Buchhaltungsfunktionen) |
| 5.8.1 | **Implementiert; Tests (`BillingOverviewTest`), Laufzeitmessung (`bin/billing-performance-check.php [--synthetic]`) und Sichtprüfung auf OMV ausstehend (`BILLING_MEASUREMENT_CONCEPT.md` 30).** „Abrechnungen“ mit zwei Reitern: Auftragsübersicht (eine Zeile je Auftrag: Prognose, Abgerechnet, Vorbereitet, Jetzt abrechenbar, Handlungsbedarf, ausklappbare Herleitung; Kennzahlenleiste über die gesamte Auswahl, Kennzahlen als Filter) und Belege (Zeitraum nach Belegdatum mit Vorgaben, eigene/externe Rechnungen, Kunde, Auftrag; Summen Rechnungen, Korrekturen, Ergebnis, Vorbereitet getrennt). Werte ausschließlich aus den zentralen Diensten des Reiters „Abrechnung“ und der Abschlussprüfung |
| 5.8.1.1 | **Implementiert; Tests und Messung auf OMV ausstehend (`BILLING_MEASUREMENT_CONCEPT.md` 30.7).** Praxisfall-Test korrigiert, Regression `ownInvoice` im Belegdetail behoben, vorläufige Erlösprognose für Regieaufträge (zentral), kompakter Handlungsbedarf mit „+n“, Detailansicht auch in Karten, Belegfilter und Kennzahl „Rechnungssumme netto“, gebündeltes Laden der Auftragsstände, SQL-Zählung im Performance-Skript |
| 5.8.1.2 | **Implementiert; Phase 5.8.1 abgeschlossen. Tests (`BillingOverviewTest`, `InvoiceTest`) auf OMV ausstehend (`BILLING_MEASUREMENT_CONCEPT.md` 30.8).** Einheitliche Reiter ohne Unterstreichung, Detailzeile in drei Bereichen, Handlungsbedarf als Statusbadge mit tastaturbedienbarem „+n“, „Restvertragswert“ mit Tooltip, vorläufige Prognose und Teilsumme als Symbol, Kennzahl „davon vorläufig“, Belegkarten ohne Doppelungen |
| 5.8.2 | **Implementiert; Tests (`DashboardTest`, `BillingOverviewTest`) und Laufzeitmessung (`bin/billing-performance-check.php [--synthetic]`) auf OMV ausstehend (`BILLING_MEASUREMENT_CONCEPT.md` 31).** Dashboard: Kennzahlen „Abrechnung offen“, „Jetzt abrechenbar“, „Vorbereitet“ mit Link auf die gleichgefilterte Ansicht; kaufmännischer Handlungsbedarf (Mengen, Klärungen, Zuordnung, vorbereitete Abrechnungen, Entwürfe, Abrechenbares, abschließbare Aufträge, nicht verrechnete Abschläge abgeschlossener Aufträge); Reiter „Abrechnungen“ unter „Offene Vorgänge“, Abrechnungen unter „Zuletzt geändert“, Schnellaktion „Abrechnen“, Zusammenfassung; Einstieg für neue Installationen. Vorauswahl abrechnungsrelevanter Aufträge per SQL und einmalige Mengenprüfung je Auftrag. Nachbesserung: Spaltenzahl der Kennzahlenleiste und Höhe der Wochenbalken per Klasse statt Inline-Style (CSP `style-src 'self'`), keine leeren Felder bei fünf oder sechs Kennzahlen; kürzere Hinweise ohne Nullwerte |
| 5.8.3 | **Nach 1.0.0 verschoben.** CSV-Export der Abrechnungsübersicht (gefilterte Liste, UTF-8, deutsches Zahlenformat, nur mit `billing.read` + `commercial.read`); kein Buchhaltungsexport |
| 5.8.4 | **Aufgegangen in 5.9.4 (`db:verify`, DATA-004).** Prüfung des Altbestands und Konsistenzprüfung: lesender Konsolenbefehl für Abrechnungsdaten (Summen, Zuordnungen, Festschreibungen, Archivbezüge), Ausgabe von Auffälligkeiten ohne automatische Korrektur |
| 5.9 | **Fortgeführt als Release-Audit (siehe „Releaseplanung 1.0.0“); die vorgemerkten Punkte sind dort als PDF-001 und PERF-001 eingeplant.** Gesamtreview Phase 5: fachlicher und technischer Review aller Teilphasen, Datenbereinigung, Dokumentation, Praxisabnahme. Vorgemerkt aus 5.7.5: Archivierung von Rapport, Aufmaß und Leistungsaufstellung beim Festschreiben statt beim ersten Abruf bewerten; bei Bedarf Nacherfassung von Prüfsummen für Altbestand (zuerst lesend, mit Herkunftsvermerk); Dokumentgrundlagen vor dem ersten PDF-Abruf festschreiben. Vorgemerkt aus 5.8.1: Laufzeit der Abrechnungsübersicht mit Praxisdaten bewerten (je Auftrag eine vollständige Berechnung; erst bei Bedarf gezielte Vorberechnung) |

**Geänderte Reihenfolge (20.12.2026):** 5.4 (Rapportabrechnung) wurde vor 5.3 umgesetzt. Aus 5.3 vorgezogen sind nur die Grundlagen für spätere Korrektur- und Freigabelogik (Verbrauch aus Belegzeilen und Zuordnungen, Aufhebung nur als Gegenbuchung); die vollständige Gutschriften- und Stornoverwaltung bleibt Teil von 5.3.

**Spätere Ausbauten (nicht Teil von Phase 5):** operativer Auftragsstatus „Storniert“ (E1, erfordert Neuaufbau der Tabelle `orders`); Verrechnungssätze für Regieleistungen (E18); zentrale chronologische Auftragshistorie: Ausbau des heutigen Auftragsverlaufs (Statusänderungen) zu einer Zeitleiste aller Vorgänge des Auftrags – Aufmaße, Rapporte, Tagesberichte, Nachträge, Abrechnungen, Korrekturen und Statusänderungen – mit direkten Verlinkungen; Einträge nur gemäß den Leserechten des jeweiligen Vorgangs (z. B. Abrechnungen nur mit `billing.read`, Werte nur mit `commercial.read`). Noch nicht umgesetzt.

**Perspektive:** Optionale, austauschbare Schnittstellen zu Buchhaltungssoftware (Phase 9.1) erst nach Abschluss von Phase 5: zunächst lesender Abgleich von Belegdaten, später ggf. Übertragung vorbereiteter Abrechnungen als Entwurf.

## Releaseplanung 1.0.0 (Audit 29.12.2026)

Ziel: erste stabile Version 1.0.0 als **getrennte, leere Produktivinstallation** (eigener Docker-Container auf OMV). Die Entwicklungsinstallation bleibt bestehen; Test- und Geschäftsdaten werden nicht übernommen. Befunde mit IDs, Prioritäten (P0–P3) und Aufwand: [`RELEASE_AUDIT_1.0.0.md`](RELEASE_AUDIT_1.0.0.md).

**Nach 1.0.0 verschoben:** umfangreiche kaufmännische Auswertungen, CSV-Exporte (5.8.3), Nachkalkulation (Phase 6), Einsatzplanung (Phase 7), Kundenportal (Phase 8), größere externe Integrationen (Phase 9), weitere umfangreiche Fachmodule, strukturierte E-Rechnung, Auftragsstatus „Storniert“ (E1).

| Phase | Inhalt | Stand |
|---|---|---|
| 5.8.2 | Dashboard und Handlungsbedarf | Implementiert; offen: `DashboardTest`, `BillingOverviewTest` und Laufzeitmessung auf OMV, Sichtprüfung im Container |
| 5.9 | Release-Audit und Qualitätssicherung: Audit-Dokument; **vollständiger Testlauf, Migrationen `0077`–`0083`, Praxisfälle, PDF-Muster und Laufzeitmessung auf OMV** (TEST-001, TEST-007) | Abgeschlossen: Suite mehrfach auf OMV ohne Fehler (zuletzt 552 Tests im Image `calight:dev`), Laufzeitmessung in 5.9.3 auf OMV (TEST-007, Audit Phase 5.9.3); Stand Audit Abschnitt 23 |
| 5.9.1 | Funktionale Fehler und kleine Ergänzungen: überarbeitete Angebotsstatuslogik mit Sperre der Rücknahme bei bestehendem Auftrag (FUNC-002) und neuem Status „Verworfen“ für nie abgegebene Entwürfe (FUNC-021: Aktion „Entwurf verwerfen“ mit Sicherheitsabfrage und optionalem Grund, Kalkulation erhalten und schreibgeschützt, „Als Entwurf reaktivieren“, Kopieren möglich, keine Nummer, keine Abgabe, kein Archiv-PDF, protokolliert; nicht in offenen Vorgängen, Handlungsbedarf und Statistiken; Statusfilter, graues Badge; Sonderfall neue Revision eines abgegebenen Angebots), Löschen von Aufträgen ohne Folgedaten (FUNC-003), eindeutige Abrechnungskennzahlen aus einer Quelle (UI-002, CODE-003), Hinweis auf fehlende Kostensätze/Stammdaten (SMALL-012), Einrichtungscheckliste (OPS-009), Komfort-Quick-Wins (SMALL-001/002/005/007/008/010/011), Versionsprüfung Stammdaten (FUNC-004), Angebotsgültigkeit (FUNC-011) | Umgesetzt: FUNC-002/003/011/021, SMALL-001, DATA-008/SMALL-012; offen verschoben nach 5.9.2: UI-002/CODE-003, FUNC-004, weitere SMALL-Punkte; OPS-009 in 5.9.5 (Stand im Release-Audit) |
| 5.9.2 | UI/UX und Vereinheitlichung: Dashboard-Feinschliff (UI-001, UI-003–UI-008), Glossar (UI-015), Formatierung (UI-016), Listenkomponente und Trefferzahl (UI-017/018), Touch-Größen (UI-020), Pflichtfelder (UI-014), Breakpoints und CSS-Bereinigung (UI-010–UI-012), Netto-Kennzeichnung (UI-023); zusätzlich automatische Feiertage je Bundesland, FUNC-004 und offene Tests aus 5.9.1 | Umgesetzt: Feiertage, UI-001–UI-008, CODE-003, FUNC-004, UI-012 (Start), UI-014, UI-015, UI-016 (Format-API), UI-020; teilweise bzw. verschoben: UI-010, UI-011, UI-013, UI-017, UI-018, UI-021–UI-023 (Stand im Release-Audit) |
| 5.9.3 | Performance und technische Bereinigung: gebündelte Abfragen der Abrechnungsübersicht (PERF-001), Dashboard ohne Doppelberechnung (PERF-002), Messung Angebotseditor und PDF (PERF-004/005) | Abgeschlossen und auf OMV gemessen; weiteres Bündeln nach 1.0.0 |
| 5.9.4 | Datenintegrität und Berechtigungen: Archivierung beim Festschreiben für Rapport, Aufmaß, Leistungsaufstellung (PDF-001, aus 5.7.5), lesender Befehl `db:verify` (DATA-004, ersetzt 5.8.4), Datengrundlagen der Nachkalkulation (DATA-008), Routen-×-Rollen-Test mit fremden IDs (TEST-003), Regressionstests (TEST-004), Altrolle entfernen (SEC-002) | Implementiert und auf OMV geprüft (541 Tests ohne Fehler, `db:verify` ohne Befund, `documents:verify` 17/17); SEC-002 in der Gesamtbereinigung erledigt (Audit Abschnitt 20); DATA-008c mit SMALL-012 umgesetzt, DATA-008a als Festlegung „Ist-Material nur aus Bestellungen“ für 1.0.0, DATA-008b nach 1.0.0 (Audit Abschnitt 23) |
| 5.9.5 | Installation, Betrieb, Backup und Updates: `backup:create`/`backup:verify` und Wiederherstellung (BAK-001), Sicherung vor `migrate` (BAK-002), Anleitung mit `-u www-data` (OPS-002), Produktions-ini für Cookie, Sitzung, Fehleranzeige (SEC-003/004/009), Erkennung offener Migrationen (OPS-001), Healthcheck (OPS-003), Version, Tags, CHANGELOG (OPS-004/005), Compose für Zweitinstanz (OPS-006), `.gitignore` (OPS-008), Betriebshandbuch (OPS-013), Installations-/Backup-Test (TEST-002) | 5.9.5a (BAK-001: `backup:create/list/verify/restore`, [backup.md](backup.md)) implementiert und auf OMV geprüft (552 Tests ohne Fehler, Sicherung `calight-backup-20261229-134714-90be70` erstellt und geprüft: 31 Dateien, 18 Archivoriginale). Zwischenschritt: Produktionsvorlage ([production.md](production.md)), Konsolidierung der Migrationen ([migrations.md](migrations.md)) und technische Gesamtbereinigung inkl. SEC-002 (Audit Abschnitt 20) auf OMV abgenommen (543 Tests, Grundmigration eingefroren); abschließende Bereinigung mit Folgemigration `0002_cleanup`, Routenbereinigung, Objektpräfix `OB` und Prüfskripten ([quality.md](quality.md), Audit Abschnitt 21) umgesetzt und auf OMV abgenommen (546 Tests, `db:verify` ohne Befund); 5.9.5b (Produktionsumgebung und Docker-Infrastruktur: Healthcheck, Erkennung offener Migrationen, Produktions-ini, Compose-Projekte `calight-dev`/`calight`/`calight-restore`, zweistufiger Release-Build, [production.md](production.md), [dev-migration.md](dev-migration.md); Audit Abschnitt 22) umgesetzt; Image `calight:dev` auf OMV gebaut und geprüft, Entwicklungsinstanz auf `calight-dev` umgestellt und abgenommen, Wiederherstellungsprobe `calight-restore` erfolgreich (BAK-001 abgeschlossen, 30.12.2026); 5.9.5b abgenommen (552 Tests im Container ohne Fehler, keine geplanten Aufgaben mit alten Namen); Produktionsinstanz `calight` bewusst noch nicht eingerichtet; 5.9.5c (BAK-002 automatische, geschützte Sicherung vor `migrate` mit `backup:release`; OPS-005 Version aus dem Git-Tag, CHANGELOG, Versionsanzeige; OPS-014 Zeitzonen und Jahreswechsel; Sicherungsplan mit BorgBackup; Audit Abschnitt 23) umgesetzt und auf OMV abgenommen (562 Tests im Container, Sicherungen unverändert, Altsicherungen geschützt); RC1-Vorbereitung (Zeitumstellung mit Migration `0003_time_entries_dst`, DATA-008a, Rückweg geprüft, CHANGELOG `1.0.0-rc.1`; Audit Abschnitt 24) umgesetzt und auf OMV abgenommen (567 Tests, Migration 0003 mit automatischer Sicherung, echte Rollback-Probe mit altem Image erfolgreich); Nachtrag Darstellung tagesübergreifender Kalenderblöcke (568 Tests lokal, Sichtprüfung offen) |
| 1.0.0-RC1 | Release Candidate: Praxisabnahme nach Audit Abschnitt 14 in getrennter, leerer Instanz; nur noch Fehlerbehebungen | Vorbereitet (Audit Abschnitt 24); Tag nach OMV-Prüfung durch den Betreiber |
| 1.0.0 | Erste produktive Version: Git-Tag, CHANGELOG, versioniertes Image, leere Produktivinstallation | Geplant |

**Nach 1.0.0 vorgemerkt (aus der RC1-Praxisabnahme):**
- Individuelle Arbeitszeitmodelle je Mitarbeiter (Sollzeiten, Arbeitstage, Teilzeit) statt der betriebsweiten Arbeitszeitregeln (RC-012).
- Erinnerung an noch nicht eingereichte Zeiträume der Mitarbeiter (die rc.2-Einstellung „An ausstehende Zeitfreigaben erinnern“ betrifft eingereichte, noch nicht festgeschriebene Zeiträume).

**Empfohlene Reihenfolge:** 5.9 (OMV-Lauf) → 5.9.1 → 5.9.4 → 5.9.3 → 5.9.2; 5.9.5 parallel, spätestens vor RC1 abgeschlossen. Die Nummern bleiben unverändert, damit Verweise stabil sind.

## Phase 6 – Nachkalkulation und Wirtschaftlichkeit (geplant nach 1.0.0)

Setzt die Erlösseite aus Phase 5 voraus; Modul `job_costing`.

- **Soll-/Ist-Vergleich:** Soll aus angenommener Angebotsrevision und angenommenen Nachträgen (unveränderliche Grundlagen); direkte Regieaufträge ohne Soll-Kalkulation trotzdem auswerten.
- **Tatsächliche Material- und Fremdleistungskosten:** aus Bestellungen über `PurchaseOrderService::costsByOrder` (Ist-Kosten-Regel und Verteilungen); unbekannte Kosten nicht als 0 werten; Doppelzählung gegenüber späterem Materialverbrauch vermeiden.
- **Tatsächliche Arbeitszeiten und Personalkosten:** ausschließlich die zentrale Stundenbasis (`TimeTrackingService::actualHoursForOrder`), bewertet mit den gespeicherten Kostensatz-Snapshots; Auslagen und Privat-Pkw nur nach ausdrücklicher Entscheidung, Abwesenheiten nie.
- **Tatsächlich abgerechnete Erlöse:** effektiv abgerechnete Beträge nach Korrekturen, nicht berechnete Leistungen getrennt (Phase 5).
- **Deckungsbeiträge und Wirtschaftlichkeit** je Auftrag, fortlaufend während der Bearbeitung.
- **Budgetüberschreitungen und Prognosen** (erbrachter Leistungswert vs. bisherige Kosten).
- **Auftragsübergreifende Auswertungen** (Zeitraum, Kunde, Auftragsart).
- Kosten und Deckungsbeiträge nur mit `costs.read`; keine Buchhaltung.
- **Übersicht:** Kennzahlen der Nachkalkulation später in `/dashboard` integrieren (auf Basis von 5.8).

## Phase 7 – Einsatzplanung und CalDAV (geplant, Modul „Kalender“, bisher Phase 5)

Eigenständiges optionales Modul `calendar`, unabhängig von Kontakten und CardDAV. Die CalDAV-Anbindung ist innerhalb dieses Moduls je Verbindung konfigurierbar; eine Aufteilung in ein separates CalDAV-Modul wird erst bei konkretem Bedarf geprüft. Gemeinsam mit CardDAV genutzt wird nur technische Infrastruktur (WebDAV-Client mit SSRF-Schutz, Schlüsselverwaltung für Zugangsdaten), keine Fachlogik.

### 7.1 Einfache interne Einsatzplanung

- Kalenderansichten für Tag, Woche und Monat; Termine und Einsätze mit Beginn, Ende, Beschreibung und optionalem Einsatzort.
- Zuordnung zu einem oder mehreren Mitarbeitern sowie optional zu Kunde, Projekt oder Auftrag; auch interne Termine ohne Auftrag ermöglichen.
- Einfache Übersicht, wer wann für welchen Einsatz vorgesehen ist; übersichtliche Darstellung von Überschneidungen.
- Verknüpfung mit der Mitarbeiter-Zeiterfassung nur als Planungshilfe: geplante Stunden werden niemals automatisch als geleistet oder abrechenbar gebucht.
- Rollen und Zugriffsrechte beachten. Keine Gantt-Planung, automatische Tourenoptimierung oder komplexe Ressourcenverwaltung.

### 7.2 Optionale CalDAV-Anbindung

- Externe Kalender über CalDAV anbinden, beispielsweise selbst gehostete Kalenderdienste.
- Zunächst eine klar begrenzte Richtung der Übertragung festlegen, vorzugsweise Calight-Einsätze in externe Kalender bereitstellen; Synchronisationsumfang vor Implementierung definieren.
- Optional später bidirektionale Synchronisation mit eindeutigen Ereignis-IDs, Konfliktbehandlung und Schutz vor doppelten Terminen.
- Zugangsdaten geschützt speichern; Fehler und Nichterreichbarkeit dürfen die interne Einsatzplanung nicht blockieren.
- Calight bleibt ohne CalDAV vollständig nutzbar; keine Cloudpflicht.

## Phase 8 – Erweiterte Dokumentablage und Kundenportal (geplant, bisher Phase 6)

Die bestehende gemeinsame PDF-Ausgabe und Archivierung aus Phase 3.2.3 bleibt Grundlage. **Keine neue PDF-Engine und kein eigenständiges DMS** einführen.

### 8.1 Konfigurierbare externe Dokumentablage

- Optional zusätzliche strukturierte Ablage auf einem eingebundenen NAS-/SMB-Verzeichnis, etwa nach Kunde, Projekt, Auftrag und Dokumentart.
- Pfade, Dateinamen und Zugriffsschutz zentral konfigurieren; vorhandenes `APP_DOCUMENTS_PATH` und unveränderliche archivierte Dokumentstände respektieren.
- Fehler der externen Ablage nachvollziehbar behandeln; keine stillschweigende Löschung oder Veränderung bestehender Dateien.

### 8.2 Optionales Kundenportal zur Bestätigung

- Zeitlich begrenzter, geschützter Zugriff auf gezielt freigegebene Leistungsnachweise und deren Bestätigung.
- Bestehende Prüfsummen-, Unterschrifts- und Archivierungslogik wiederverwenden; keine allgemeine Kundenplattform voraussetzen.
- Berechtigungen, Datenschutz, Widerruf von Freigaben und Protokollierung vor Umsetzung festlegen.

## Phase 9 – Optionale externe Integrationen (geplant, bisher Phase 7)

### 9.1 Schnittstellen zu Buchhaltungssoftware

- Optionaler Austausch abrechnungsrelevanter Auftrags-, Kunden-, Aufmaß- und Rapportdaten mit einer Buchhaltungssoftware (z. B. Lexware Office, sevdesk) über austauschbare Anbindungen (Modul `accounting`), soweit die jeweilige API dies unterstützt.
- Externe Rechnungsnummern, Beträge, PDFs und Status den Abrechnungen aus Phase 5 zuordnen (Datenmodell vorbereitet, `BILLING_CONCEPT.md` Abschnitt 13.9); keine doppelte Rechnungserstellung oder unkontrollierte Synchronisation. Calight bleibt ohne Anbindung führend für die Abrechnungsvorbereitung, die Buchhaltungssoftware für Rechnungen.
- Authentifizierung, API-Grenzen und verfügbare Funktionen erst vor Implementierung prüfen. Calight bleibt ohne jede Anbindung voll nutzbar und ersetzt keine Buchhaltung.

### 9.2 E-Mail-Versand

- Angebote, Rapporte und weitere freigegebene Dokumente optional direkt per SMTP versenden.
- Konfigurierbare, sicher gespeicherte SMTP-Zugangsdaten; Empfänger vor Versand prüfen und Versandstatus dokumentieren.
- Bestehende archivierte PDF-Fassungen versenden, nicht unbemerkt neu erzeugen. Kein eigener Mailserver und keine umfangreiche E-Mail-Verwaltung.

## Projektweite UX- und Navigationsvereinheitlichung (umgesetzt)

Umgesetzt: einheitliche Aktionen, Menüs, Statusfarben, Formulare und Suchkomponenten (`Calight.suggest`, `Calight.searchableSelect`) sowie die Sidebar nach Arbeitsbereichen. Verbindliche Regeln und verbleibende Einzelpunkte stehen in [`ui-guidelines.md`](ui-guidelines.md).


- Einheitliche Positionierung, Benennung, Reihenfolge und Darstellung von primären, sekundären und destruktiven Aktionen.
- Gleiche Such- und Auswahlkomponenten für Kunden, Projekte, Artikel, Mitarbeiter, Lieferanten und andere Stammdaten, soweit fachlich sinnvoll.
- Kontextabhängige Aktionen in vorhandene Dropdown-/Kontextmenüs bündeln; wichtige Hauptaktionen direkt sichtbar halten.
- Lokale Lucide-Icons konsistent einsetzen, keine dekorative Icon-Flut. Dialoge, Statusanzeigen, Filter, Tabellen, Karten und mobile Ansichten vereinheitlichen.
- Navigation nach Arbeitsabläufen statt nach jeder einzelnen Datenbankentität gliedern; Berechtigungen und bestehende URLs erhalten. Keine umfassende Neugestaltung auf Kosten der Bedienbarkeit.

## Dokumente und Datenintegrität

- Kundendaten bleiben in SQLite eigenständig, auch wenn Kontaktverknüpfungen geändert oder gelöscht werden.

- Bei Erstellung eines Dokuments werden relevante Kunden- und Ansprechpartnerdaten übernommen.

- Angebotsentwürfe behalten diese Werte bis zu einer ausdrücklich ausgelösten Aktualisierung.

- Abgegebene Angebote, archivierte PDFs und verbindliche ausgestellte Aufmaße/Rapporte bleiben mit ihren ursprünglichen Empfänger- und Leistungsdaten unverändert.

- Dasselbe gilt künftig für ausgestellte Bestellungen und Lieferscheine: Empfänger, Positionen und PDF-Stand bleiben historisch nachvollziehbar.

- Einheitliches Briefpapier und gemeinsame PDF-Vorlagen werden zentral gepflegt; Vorlagenänderungen wirken nur auf neue Ausgaben, niemals rückwirkend auf archivierte Dokumente.

- Bereits abgegebene Dokumente nicht rückwirkend durch Stammdaten-Updates ändern.

- Bestehende Angebots-JSONs, SQLite-Dateien und Archivdateien dürfen durch Migrationen, Tests oder Git-Operationen nicht beschädigt oder versehentlich eingecheckt werden.

## Modularisierung (implementiert, ohne Migration)

Funktionsbereiche lassen sich global unter **Einstellungen → Module** schalten (nur Administratoren, `operations.manage`). Zentrale Registrierung: `Application\ModuleService` (Definitionen, Routenpräfixe, offene Vorgänge); Persistenz in `operational_settings` (`modules.<schlüssel>`), ohne Eintrag aktiv – bestehende Installationen behalten den vollen Umfang.

| Modul | Schlüssel | Stand |
|---|---|---|
| Basissystem | `core` | immer aktiv |
| Arbeitserfassung | `work_tracking` | implementiert, schaltbar |
| Beschaffung | `procurement` | implementiert, schaltbar (inkl. Materialbedarf) |
| Abrechnung | `billing` | implementiert (Phase 5.2), standardmäßig aktiv; deaktiviert: keine neuen Abrechnungen oder Erfassungen, Bestehendes lesbar, vorbereitete Abrechnungen können noch erfasst oder verworfen werden (5.2.1), kaufmännischer Abschluss bleibt im Basissystem |
| Nachkalkulation, CardDAV-Anbindung, Kalender, Buchhaltungsanbindung | `job_costing`, `carddav`, `calendar`, `accounting` | vorgesehen, noch nicht aktivierbar (`accounting` ersetzt seit Phase 5.2 den früheren Schlüssel `lexware`) (`contacts` heißt seit Phase 4.1 `carddav` „CardDAV-Anbindung“, standardmäßig aus; lokale Kontakte gehören zum Basissystem) |

- Deaktiviert: lesende Aufrufe und Direktlinks bleiben möglich (Hinweis im Seitenkopf), schreibende Aufrufe der Modulrouten lehnt `Application::handle` mit 409 ab – zusätzlich zur Berechtigung. Keine Daten werden gelöscht; Einstellungen bleiben gespeichert und sind nach Reaktivierung wieder sichtbar.
- Deaktivierung ist nach ausdrücklicher Bestätigung auch bei offenen Vorgängen möglich; der Dialog führt Entwürfe, offene Berichte, Freigaben, nicht eingereichte Arbeitszeiten, Bestellungen und Materialanforderungen auf. Nichts wird geändert, abgeschlossen oder storniert; nach Wiederaktivierung geht es regulär weiter. Dynamisch aufgebaute Seiten deaktivierter Module blenden alle Bearbeitungs-, Lösch- und Statusaktionen aus.
- Kostenstellen sind sichtbar und pflegbar, solange Arbeitserfassung oder Beschaffung aktiv ist. Lieferanten und Mitarbeiter bleiben gemeinsame Stammdaten des Basissystems.
- Ohne Beschaffung keine neuen Materialanforderungen (auch nicht aus Tagesberichten, Prüfung zusätzlich in `MaterialRequestService`).

## Navigation

Aktuell umgesetzt (nur implementierte, aktive und berechtigte Einträge; leere Gruppen entfallen):
- **Allgemein:** Übersicht · Kunden · Objekte · Dokumente
- **Auftragsabwicklung:** Angebote · Aufträge · Aufmaße
- **Arbeitserfassung:** Zeiterfassung · Tagesberichte · Rapporte
- **Beschaffung:** Bestellungen (Reiter „Bestellungen | Materialbedarf“; ohne Bestellrecht direkt „Materialbedarf“)
- **Verwaltung:** Stammdaten · Einstellungen

Beide Verwaltungsbereiche verwenden eine gemeinsame vertikale Unternavigation (`templates/partials/admin-nav.php`, auf kleinen Bildschirmen einklappbar; Einträge nur mit Recht und aktivem Modul):
- **Stammdaten:** Kalkulation (Artikelstamm, Positionsstamm, Schlepptexte, Kategorien) · Organisation (Mitarbeiter, Kostenstellen) · Geschäftspartner (Lieferanten).
- **Einstellungen:** Allgemein (Unternehmen, Steuern & Bank, Module) · Benutzerverwaltung (Benutzerkonten, Berechtigungen) · Dokumente (Dokumentlayout, Angebotsbedingungen) · Fachmodule (Auftragsabwicklung, Arbeitserfassung) · System (Nummernkreise, Datenbereinigung).
- **Nummernkreise** (nur Administratoren, `number_ranges.manage`): aktive Kreise für Geschäftsvorgänge und Stammdaten einzeln bearbeiten, mit serverseitiger Live-Vorschau und unveränderlicher Historie der Konfigurationsänderungen. Historische Kreise bleiben gespeichert, werden aber nicht angeboten. Formate und Zähler wirken ausschließlich auf künftige Vergaben; reservierte und bereits in Dokumenten gespeicherte Nummern bleiben unverändert.
- Bestehende Pfade bleiben gültig (`/master-data#suppliers`, `/settings#settings-finance`); `/settings/employees` leitet auf `/master-data/employees`, `/settings/operations` („Betrieb“) auf `/settings/work-tracking` weiter. Die Werte der früheren Seite „Betrieb“ sind unverändert gespeichert und stehen unter Arbeitserfassung.

### Auftragssichtbarkeit für Monteure (Migration `0048`)

- **Mitarbeiterzuordnung** (`order_employees`, n:m, nur über die Mitarbeiter-ID): auf der Büro-Auftragsdetailseite unter „Zugeordnete Mitarbeiter“ suchen, hinzufügen und entfernen (`orders.write`). Keine Gruppen, Einsatzplanung oder automatische Zuordnung aus Stundenbuchungen.
- **Einstellung** „Sichtbare Aufträge für Monteure“ unter Einstellungen → Auftragsabwicklung (`orders.technician_visibility`, `operations.manage`): *Nur zugewiesene Aufträge* (Standard) oder *Alle für Monteure freigegebenen Aufträge*. Die Freigaberegel (nicht „Offen“) gilt immer zusätzlich. Installationen, die beim Update bereits Aufträge haben, erhalten durch die Migration „Alle freigegebenen“ – also exakt die bisherige Sichtbarkeit, nichts wird zusätzlich offengelegt; die Umstellung auf „Nur zugewiesene“ erfolgt bewusst nach dem Zuordnen.
- **Zentrale Prüfung** `Infrastructure\Persistence\OrderVisibility` (SQL-Bedingung und Einzelprüfung) in Auftragsliste und -detail (Büro, mobil, API), Auswahllisten der Erfassungsformulare (Tagesbericht, Rapport, Zeiterfassung), Tagesberichten, Rapporten, Aufmaßen, Materialbedarf, Anhängen an Aufträgen und Auswertungen je Auftrag.
- **Entzug einer Zuordnung:** löscht nichts; Zeiten, Nachweise und eigene Berichte, Rapporte und Aufmaße bleiben für den Monteur erreichbar, eigene Entwürfe lassen sich fertigstellen (oder vom Büro übernehmen), bestehende Buchungen behalten ihren Auftrag. Neue Vorgänge für den Auftrag sind gesperrt.
- **Eigenständige Rapporte:** wird beim Einreichen ein Regieauftrag angelegt, wird der erstellende Mitarbeiter zugeordnet (gleiche Transaktion); die Freigabe (Status) bleibt Sache des Büros.

### Benutzer- und Mitarbeiterverwaltung (Migration `0047`)

- **Benutzerkonten** (Einstellungen → Benutzerverwaltung, nur Administratoren, `users.manage`): Liste mit Suche, Anlegen mit Passwort, Bearbeiten von Benutzername, Anzeigename, Rolle (Administrator, Büro, Monteur), Aktivstatus, bevorzugter Oberfläche und Mitarbeiterzuordnung; Passwort administrativ zurücksetzen. Passwörter nur als `password_hash`; Benutzernamen eindeutig (ohne Groß-/Kleinschreibung). Konten werden nie gelöscht, nur deaktiviert.
- **Sitzungen:** `users.session_version` wird bei Passwortwechsel und Deaktivierung erhöht; `Application::handle` beendet Sitzungen mit abweichender Version sofort (eigene Passwortänderung: aktuelle Sitzung bleibt).
- **Schutzregeln:** letzter aktiver Administrator bleibt (Prüfung in der Transaktion); eigene Rolle und eigener Aktivstatus sind nicht änderbar; nur `users.manage` legt Konten an. Änderungen werden in `user_account_events` protokolliert (ohne Passwörter) und im Bearbeitungsdialog angezeigt.
- **Berechtigungen:** Anzeige der festen Rollenrechte aus `RolePermissions` (`DESCRIPTIONS`), keine eigene Rechteverwaltung.
- **Mitarbeiter** (Stammdaten → Organisation): kein Konto, vorhandenes Konto verknüpfen oder – mit `users.manage` – neues Konto in derselben Transaktion anlegen. Ein Konto gehört höchstens zu einem Mitarbeiter und umgekehrt (`UNIQUE employees.user_id`); keine Zuordnung über Namen. Mitarbeiter- und Benutzerdeaktivierung bleiben getrennt, mit Hinweis auf die jeweils andere Seite. Kostensätze wirken nur auf künftige Buchungen.
- Die CLI `php bin/console user:create` bleibt für die Ersteinrichtung verfügbar.

Kontakte (seit Phase 4.2, Basissystem, ersetzt „Kunden“) unter Allgemein; Kalender (Modul) unter Allgemein; „Abrechnungen“ (Phase 5) unter Auftragsabwicklung und die Nachkalkulation (Phase 6) erscheinen erst mit ihrer Implementierung (eine eigene Gruppe „Kaufmännisch“ ist laut `BILLING_CONCEPT.md` E16 nicht vorgesehen). Die Buchhaltungsanbindung und weitere Integrationen gehören später unter Einstellungen.

Die Auftragsdetailseite ist in Reiter gegliedert: Übersicht (Summen, Kennzahlen, Statusverlauf), Leistungen (Auftragsgrundlage, Nachträge), Ausführung (Tagesberichte, Rapporte), Material (Materialbedarf, Bestellungen), Aufmaße, Dokumente. Reiter abgeschalteter Module erscheinen nur bei vorhandenen Daten und ohne Anlegeaktionen. Stunden kommen in Übersicht und Ausführung aus derselben Aggregation der zentralen Basis (`DailyReportService::orderHours`): gesamt, festgeschrieben, vorläufig sowie davon aus Rapporten, Tagesberichten und manuell; Bestell-Ist-Kosten nur mit `costs.read`, Bestellungen ohne bekannte Ist-Kosten werden gesondert genannt und nicht als 0 gewertet.

### Kundendetailansicht (ohne Migration)

Kunden öffnen wie Objekte zunächst eine schreibgeschützte Detailansicht (`/customers/{id}`: Kopf mit Nummer, Typ und Status, Hauptanschrift, anklickbare Telefonnummer/E-Mail, Website, USt-ID, interne Notizen, Ansprechpartner, weitere Adressen, Angebote und Aufträge des Kunden mit ergänzender Objektbezeichnung, Dokumente). „Bearbeiten“ öffnet den bestehenden Editor unter `/customers/{id}/edit` (nur mit `customers.write`); Speichern und Abbrechen führen zurück. Vorgänge werden ausschließlich über ihren Kunden ermittelt (`OrderVisibility` für Aufträge, keine Beträge).

### Universelle Objektverwaltung (Migration `0055`)

Die bisherige Projektverwaltung ist durch eine kundenunabhängige Objektverwaltung ersetzt (seit Migration `0085` auch technisch durchgängig `objects`/`object_id`). Ein Objekt hat Objektnummer (Nummernkreis `object`, Präfix unverändert), Bezeichnung, optionalen Objekttyp (Gebäude/Liegenschaft, Standort/Werk, Technische Anlage, Projekt/Bauvorhaben, Sonstiges), Objektadresse, Beschreibung/interne Notizen und Archivierungsstatus. Keine Hierarchie.

- **Migration:** Alle Projekte bleiben als Objekte mit Nummer, Zuordnungen und Änderungszeitpunkt erhalten. Kunde, Ansprechpartner, Freitextkunde und alter Status (Entwurf/Abgeschlossen) werden unveränderlich in `object_legacy_customers` (bis `0085`: `project_legacy_customers`) gesichert, danach am Objekt geleert; Status nur noch aktiv/archiviert (Trigger `calight_object_model`). Das Objektdetail zeigt den früheren Bezug als Hinweis.
- **Zuordnung:** Angebote, Aufträge und Tagesberichte wählen jedes aktive Objekt ohne Kundenfilter; der Kunde kommt nie aus dem Objekt. Objektwechsel am Auftrag ändern weder Angebot noch Auftragsgrundlage; Rapporte, Tagesberichte und `order_object_history` behalten ihren historischen Objektkontext.
- **Objektübersicht:** Stammdaten, Angebote (`offers.read`) und Aufträge (`orders.read`, `OrderVisibility`) je mit Kunde und Status, ohne Beträge. Monteure haben keinen Zugriff auf die Objektverwaltung.
- **Bekannte Verhaltensänderungen:** Ansprechpartner hängen nicht mehr am Objekt (Ausführungskontext nutzt die Kontakte des Auftragskunden); Objektdokumente erscheinen nicht mehr indirekt beim Kunden; Angebots-PDF-Empfänger stammt ausschließlich aus dem Angebotskunden.

### Nummernkreisverwaltung (Migration `0054`)

Einstellungen → Nummernkreise (nur Administratoren): Präfix, Format, Rücksetzmodus und nächster Zählerstand je Kreis mit Vorschau. Jede Änderung steht mit Stand vorher/nachher in `number_range_history`, ebenso ein Zähler-Reset durch die Datenbereinigung. Vergebene Nummern bleiben in `assigned_numbers` reserviert.

### Datenbereinigung und Produktivstatus (Migration `0050`)

Einstellungen → System → Datenbereinigung (nur Administratoren, `system.purge`): einzeln wählbare Geschäfts- und Stammdatenbereiche (Standard: alle Geschäftsdaten), optional Zeitraum nur für Rapporte, Tagesberichte, Zeiterfassung sowie Reisekosten/Auslagen, optionales Zurücksetzen von Nummernkreisen. Serverseitige Vorschau mit Fingerabdruck, generischer Fremdschlüsselprüfung (keine stillen Kaskaden), Sperr-, Dokument- und Dateiprüfung; verpflichtende geprüfte Sicherung (`VACUUM INTO`, Dateien mit SHA-256, `APP_BACKUPS_PATH`); Ausführung nur mit Passwort, Bestätigungstext `DATEN LÖSCHEN` und ausdrücklicher Bestätigung, transaktional mit Integritätsprüfung und unveränderlichem Protokoll. Ein einmal gesetzter Produktivstatus sperrt die Bereinigung dauerhaft. Details: [`system-purge.md`](system-purge.md).

## Technische Leitlinien

- Bestehender Stack: **PHP, Apache, SQLite, HTML/CSS/Vanilla JavaScript, JSON und die projekteigene PDF-Infrastruktur**.

- Self-Hosting ohne Cloudzwang; Docker als derzeit primärer Betriebsweg.

- Vorhandene Kalkulationslogik, Datenmodelle und PDF-Infrastruktur wiederverwenden.

- Gemeinsame PDF-Vorlagen und zentrale Dokumentdaten bevorzugen; fachlich getrennte Dokumenttypen statt eines universellen Dokumenteneditors.

- Fachliche Ziele verbindlich halten, konkrete technische Umsetzung nach Prüfung des aktuellen Codes eigenständig und möglichst einfach wählen.

- Änderungen klein, testbar und migrationssicher halten; keine unnötigen Frameworks oder Microservices.

- SQLite mit passenden Indizes und kurzen Transaktionen nutzen; Dateispeicherung und Archivierung beibehalten.

- Berechtigungen, CSRF, ETag/Konkurrenzschutz, Datenschutz und konsistente Backups berücksichtigen.

- Öffentliche README dokumentiert die groben Phasen; diese Datei dient als fachliche Detailreferenz.

## Vor einer Implementierung noch festzulegen

1\. Nummerierung, Status und Freigabe von Nachträgen.

2\. Preisgrundlagen und Verrechnungssätze für Regiearbeiten (Stundensätze je Auftrag/Kunde; bewusst nach Phase 5, `BILLING_CONCEPT.md` E18).

3\. Mengenänderungen und Freigabe von Teilaufmaßen.

4\. Korrektur, Unterschrift und Archivierung von Rapporten.

5\. Ist-Kostenerfassung ohne Tagesbericht.

6\. Behandlung von Abschlags-/Schlussrechnungen ohne Doppelzählung: Vorschlag in `BILLING_CONCEPT.md` (Abschnitte 8 und 18).

7\. Datenmigration für Ansprechpartner: siehe `CONTACTS_CONCEPT.md`, Abschnitt 10.

8\. CardDAV-Feldzuordnung und Umgang mit verschobenen Kontakten: siehe `CONTACTS_CONCEPT.md`, Abschnitte 5 und 14.

Diese Fragen jeweils vor der betroffenen Phase klären, nicht alles vorab implementieren.

---

**Entwicklungsprozess:** Die Roadmap beschreibt das Zielbild. Umsetzung erfolgt in gesondert beauftragten Phasen; lokale Git-Commits ohne automatisches Pushen.
