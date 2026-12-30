# Release-Audit Calight 1.0.0

Stand: 29.12.2026 (ergänzt um FUNC-021) · Grundlage: Commit `c3db438` (Branch `main`) · Art: reine Analyse, keine Codeänderung

> **Fortschreibung bis 1.0.0-rc.1 (30.12.2026):** Die Abschnitte sind als Verlauf erhalten. Vermerke wie „OMV offen“, „ausstehend“ oder „offen“ in den älteren Abschnitten beschreiben den jeweiligen Zwischenstand; sie sind durch die späteren vollständigen Läufe auf OMV erledigt (zuletzt 562 Tests im Container, Abschnitt 23). Maßgeblich für den aktuellen Stand sind Abschnitt 23 und die Abschlussprüfung in Abschnitt 24.

Ziel ist die erste stabile Version 1.0.0 als **getrennte, leere Produktivinstallation** (zweiter Docker-Container auf OMV). Die Entwicklungsinstallation bleibt bestehen; Test- und Geschäftsdaten werden nicht übernommen.

## Methode und Belastbarkeit

- Der Code, die Migrationen `0001`–`0083`, die Tests, die Konfiguration und die Dokumentation wurden **gelesen** und gezielt mit grep und sed geprüft. Die Prüfung lief in vier parallelen Fachbereichen (Funktion, Daten/Performance/Sicherheit, Betrieb/PDF/Tests, UI/UX), die Ergebnisse wurden zusammengeführt. Zentrale Befunde wurden einzeln nachgeprüft: FUNC-002, OPS-002, OPS-008, SEC-002, DATA-008.
- **Es wurden keine PHP-Tests ausgeführt** (Projektregel: nur auf OMV). Es lief kein Container, und es wurde keine Datenbank geöffnet.
- **Sichtprüfung** gab es nur in statischen Nachbauten mit Testdaten und Stub-API: das Dashboard bei 1440 px und schmal, `/documents` bei 1440 und 500 px, die Abrechnungsübersicht (Karten) bei 1440 px. **Alle übrigen Ansichten und Breiten wurden nur anhand des Codes bewertet.**
- Prüfstatus je Befund:
  - **bestätigt**: im Code bzw. in der Doku nachgewiesen
  - **Risiko**: der Mechanismus ist nachgewiesen, die Auswirkung ist nicht reproduziert
  - **Annahme**: ungeprüft und auf OMV zu verifizieren
  - **Vorschlag**: eine Verbesserung, kein Fehler

---

## Umsetzungsstand Phase 5.9.4 (auf OMV geprüft, Stand 29.12.2026)

Auf OMV bestätigt: 541 Tests ohne Fehler, `db:verify` ohne Fehler, Warnungen oder Hinweise, `documents:verify` mit 17 von 17 bestätigten Dokumenten. Offen bleiben DATA-008 und SEC-002 (siehe Maßnahmenliste).

- **PDF-001 erledigt (implementiert):** `FinalizationArchive` erzeugt die Originale beim Festschreiben in derselben Transaktion. Das gilt für das Abschließen des Aufmaßes (Nachweis, mit `commercial.read` zusätzlich bewertet), für das Einreichen und Bestätigen eines Rapports (auch mit Nachweis) und für das Vorbereiten einer Abrechnung (Leistungsaufstellung, beide Varianten). Schlägt die PDF-Erzeugung oder das Schreiben fehl (Plattenplatz, Rechte), wird der Vorgang zurückgerollt, bereits geschriebene Dateien werden entfernt und eine verständliche Meldung wird ausgegeben. Bereits archivierte Originale werden nie ersetzt.
- **Altbestand:** Vor 5.9.4 festgeschriebene Vorgänge haben kein Original. Es wird beim ersten Abruf erzeugt und sichtbar mit „NACHERZEUGT“ gekennzeichnet, also nicht stillschweigend als Original ausgegeben. `db:verify` führt diese Vorgänge als Hinweis auf. Es gibt keine neue Migration.
- **DATA-004 / FUNC-007 erledigt (implementiert):** `php bin/console db:verify` läuft streng lesend (`PRAGMA query_only`). Geprüft werden:
  - Integrität, Fremdschlüssel und Migrationen;
  - Nummern, Revisionen, Angebots-/Auftragsbezug und Abschlüsse;
  - Summen, Korrekturen, Schlussrechnungen, Rechnungen, Rapport- und Positionsverbrauch;
  - Zeitquellen, Kostensätze und Freigaben;
  - Originale und Archivdateien.

  Die Ausgabe trennt Fehler, Warnungen und Hinweise und nennt Anzahlen und Belegnummern. Exitcodes: 0 = ohne Befund, 1 = Warnungen, 2 = Fehler, 3 = Abbruch. Es gibt keine automatische Reparatur.
- **TEST-003 / FUNC-015 / SEC-001 (implementiert):** `PermissionMatrixTest` prüft:
  - alle Monteur-GET-Routen mit fremden IDs: keine Daten nicht zugewiesener Aufträge;
  - nach der Zuweisung keine kaufmännischen Beträge;
  - deaktivierte Benutzer erhalten 401;
  - die Routenregeln: kein kaufmännisches Recht für Monteure, Admin-Rechte nur für Admins.

  Deaktivierte Module sind weiterhin durch `ModuleTest` abgedeckt.
- **TEST-004 teilweise:** Es gibt Regressionstests zu PDF-001 (Festschreiben vor dem ersten Abruf, Archivfehler, Altbestand), zu `db:verify` (leere Installation, präparierte Fehldaten, Daten danach unverändert) und zur Bereinigung.
- **Behobener Fehler (durch den Rollen-Test gefunden):** `GET /api/orders/{id}/deletion-check` prüfte nur `orders.read` ohne Sichtbarkeitsregel. Ein Monteur konnte darüber Nummer und Folgedaten nicht zugewiesener Aufträge abfragen. Die Route verlangt jetzt zusätzlich `orders.write`.
- **Behobener Fehler (durch den Rollen-Test gefunden):** Die Auftragsdetailseite brach für Monteure mit einem Serverfehler ab, sobald Leistungsfortschritt vorlag. Die Vorlage rechnete mit Beträgen, die der Vertraulichkeitsfilter bereits entfernt hatte. Die Prognose wird jetzt nur bei kaufmännischer Sicht berechnet.
- **Bereinigung und Migration 0084:** `offer_events`, `order_deletions` und verworfene Angebote waren bereits erfasst. Ein Regressionstest wurde ergänzt; ein Fehler wurde nicht festgestellt.
- **Unveränderlichkeit historischer Daten:** Snapshots und Trigger wurden geprüft. Darüber hinaus wurde kein konkreter Fehler festgestellt.
- **Offen:**
  - DATA-008 (Datengrundlagen der Nachkalkulation);
  - SEC-002 (Altrolle `employee`, unverändert);
  - `db:verify` prüft Fortschrittsabzüge nur indirekt über die Ketten- und Summenprüfung.

## Umsetzungsstand Phase 5.9.3 (abgeschlossen und auf OMV gemessen, Stand 29.12.2026)

Die Laufzeiten sind auf OMV gemessen (Tabellen unten). Die vollständige PHP-Testsuite nach Stufe 2 steht separat noch aus.

| Befund | Stand |
|---|---|
| PERF-001 | Stufe 1: Die Abschlussprüfung (offene Vorgänge, vorbereitete Rechnungen und Entwürfe) zählt für alle kaufmännisch offenen Aufträge gebündelt (`OrderWorkRules::openItemsFor`, `billingCountsFor`). Pro Auftrag entfallen 8 Einzelabfragen. Die Berechnung selbst (`BillingService::orderFigures`) ist unverändert. Ob Stufe 2 nötig ist, entscheidet die OMV-Messung. |
| PERF-002 / CODE-003 | Das Dashboard berechnet die Abrechnungszahlen nur noch über dieselbe Quelle wie die Übersicht. Abgeschlossene Aufträge werden nur gezählt. Die stille 2.000er-Grenze in `allPages` ist entfernt. |
| PERF-004 / PERF-005 | Messskript `bin/offer-performance-synthetic.php` für 300 und 1.000 Positionen: Neuberechnung, Antwortgröße, PDF beider Vorlagen. Editor und PDF-Renderer sind unverändert. |
| CODE-006 | Das Frontend übernimmt die Summen vom Server und rechnet in exakten Cent. Der Toleranzvergleich der Leistungszuordnung nutzt keine Gleitkommazahlen mehr. Es gab keine Debug-Ausgaben. |
| Listen | Seitengrößen sind auf höchstens 100 begrenzt. Ein N+1-Muster wurde nicht gefunden. Indizes auf `order_id` sind vorhanden, neue Indizes nicht begründbar. |
| PERF-003 / PERF-006 | Unverändert offen. |

### OMV-Messung nach Stufe 1 (Stand `af38247`, synthetische Daten)

| Bestand | Übersicht „kaufmännisch offen“ | Dashboard |
|---|---|---|
| 50 offen | 135 ms, 1.393 SQL | 116 ms, 1.186 SQL |
| 200 offen | 537 ms, 5.563 SQL | 461 ms, 4.666 SQL |
| 1.000 offen | 2.698 ms, 27.823 SQL | 2.311 ms, 23.246 SQL |
| 2.500 offen | 6.765 ms, 69.547 SQL | 7.049 ms, 58.070 SQL |
| 1.000, davon 723 kaufmännisch abgeschlossen | 805 ms, 8.180 SQL | 736 ms, 7.421 SQL |

Dashboard und Übersicht stimmten in allen Läufen überein. Großangebot mit 1.000 Positionen: Neuberechnung 140 ms, PDF 183 ms (40 Seiten). PERF-004/005 sind damit unkritisch.

### PERF-001 Stufe 2 (umgesetzt, auf OMV gemessen, Stand `5e53733`)

Die Aufmaßgrundlage wird je Auftrag nur noch einmal geladen: `figureBase` reicht den Positionskontext weiter, `MeasurementService::commercialProgress` rechnet aus der geladenen Grundlage. Die Fachlogik ist unverändert.

| Messung (1.000 Aufträge) | Vorher | Nachher |
|---|---|---|
| Übersicht, alle offen | 2.698 ms, 27.823 SQL | 1.915 ms, 16.017 SQL |
| Dashboard, alle offen | 2.311 ms, 23.246 SQL | 1.596 ms, 12.833 SQL |
| Übersicht, realistisch (723 abgeschlossen) | 805 ms, 8.180 SQL | 544 ms, 4.441 SQL |
| Dashboard, realistisch | 736 ms, 7.421 SQL | 490 ms, 3.913 SQL |
| 2.500 offen, Übersicht | 6.765 ms | 4.839 ms |

Alle 60 verglichenen Einträge (Prüfsummen und Trefferzahlen) stimmen mit dem Lauf vor Stufe 2 überein. Je offenem Auftrag bleiben 16 Abfragen, je eine aus 16 Repository-Methoden (`--origins`).

**Abschluss für 1.0.0:** Die Leistung ist für den vorgesehenen Einsatz ausreichend (Entscheidung des Projektinhabers, 29.12.2026). Damit ist PERF-001 für 1.0.0 abgeschlossen.

**Nach 1.0.0 (Architektur):** Das auftragsübergreifende Bündeln der verbleibenden 16 Abfragen ist verschoben. Ein unfertiger, ungetesteter Entwurf liegt auf dem lokalen Zweig `entwurf/perf-001-buendelung`. Zuvor geschätzt: je Auftrag etwa 8 bis 9 Grundabfragen: Belege, Belegzeilen, Zuordnungen, Freigaben, Rapporte, Bewertungen, Aufmaße und Mengenentscheidungen. Sie zu bündeln hieße, Repositories und Zustandsklassen auf Mehrauftragsdaten umzustellen. Das ist ein Umbau der Abrechnungsarchitektur und wird auf nach 1.0.0 verschoben. Persistente Caches oder Aggregattabellen sind ausdrücklich nicht vorgesehen.

**Dashboard:** Es berechnet nur die Kandidaten der verlinkten Ansichten, also kaufmännisch offene und abrechnungsrelevante Aufträge. Abgeschlossene Aufträge zählt es nur. Eine weitere Einschränkung würde die Gleichheit mit der Übersicht gefährden.

## Umsetzungsstand Phase 5.9.2 (abgeschlossen, Stand 29.12.2026)

„OMV offen“ heißt: Die PHP-Tests sind geschrieben bzw. angepasst, aber noch nicht ausgeführt (Projektregel). Lokal liefen PHP-Syntaxprüfung, JS-Build (`bun build --no-bundle`) und alle JS-Tests (`tests/js/*.test.js`, alle grün).

| Befund | Stand | Umsetzung | Test |
|---|---|---|---|
| Feiertage (Entscheidung aus 5.9.1) | umgesetzt | `PublicHolidays`: bundesweite und landesweite gesetzliche Feiertage offline berechnet (Ostern nach gregorianischem Algorithmus, Buß- und Bettag als Mittwoch vor dem 23.11.). Bundesland in Einstellungen → Unternehmen („Bundesland (Feiertage)“, leer = nur bundesweit; gespeichert in den Dokumenteinstellungen, ohne Migration). Erkannte Feiertage erzeugen keinen Hinweis „Keine Arbeitszeit erfasst“, keine Buchung, keine Gutschrift; Arbeit bleibt erfassbar (nur Hinweis „Arbeit am Feiertag“); manuelle Abwesenheiten „Feiertag“ bleiben unverändert und zählen nicht doppelt. Kalender (Büro, mobil) kennzeichnen Feiertage wie bisher über `holiday`. Festgeschriebene Zeiträume und archivierte Stundennachweise bleiben unverändert (Feiertag wird nur zur Anzeige und Prüfung berechnet). | `TimeApprovalTest::testHolidaysAreRecognizedAutomaticallyPerFederalStateWithoutBookings` ersetzt den bisherigen Test zur manuellen Eintragung (fachlich geänderte Regel); OMV offen |
| FUNC-004 | umgesetzt | Kategorien, Stammartikel, Stammpositionen und Schlepptexte liefern `updatedAt`; die Bearbeitungsdialoge senden `expectedUpdatedAt`. Abweichung → 409 mit verständlicher Meldung, Dialog und Eingaben bleiben erhalten. Ohne Angabe (Import) unverändert. Auflösung des Stands: Sekunden. | `MasterDataTest::testConcurrentEditsAreDetectedInsteadOfSilentlyOverwritten`; OMV offen |
| UI-001 | umgesetzt | Eine Wertgröße (26 px, `tabular-nums`) für Anzahlen und Beträge, Nebenwert einheitlich als Hinweiszeile | Sichtprüfung (Nachbau) |
| UI-002 / CODE-003 | umgesetzt | „Abrechnung offen“ → „Abschluss ausstehend“; „Laufende“ → „Aktive Aufträge“; „Jetzt abrechenbar“ und „Vorbereitet“ (noch keine Rechnung erfasst) bleiben eigene Kennzahlen; je Kennzahl eine Satzdefinition als Tooltip. Mit Abrechnungsmodul kommen alle kaufmännischen Kennzahlen ausschließlich aus der Abrechnungsübersicht; ohne Modul gilt dieselbe Definition aus der Auftragsliste (die Abrechnungsdaten fehlen dann). „Kaufmännisch abschließen“ nur im Handlungsbedarf. | `DashboardTest` fachlich angepasst; OMV offen |
| UI-003 | umgesetzt | Fußzeile „Alle“ ohne wiederholte Zähler, Vorgangsart nur in „Alle“, operativ abgeschlossene Aufträge nicht mehr unter „Offene Vorgänge“ | OMV offen |
| UI-004 | teilweise | KW aus der Kopfzeile entfernt; Tagesblatt bleibt als Charakterelement erhalten (bewusst) | – |
| UI-005 | umgesetzt | Schnellaktionen „<Objekt> anlegen“ nach Rechten und Modulen (Abrechnen, Angebot, Regieauftrag, Zeit, Tagesbericht, Rapport, Kontakt, Bestellung), Primäraktion aus dem Dienst, höchstens fünf sichtbar, Rest unter „Weitere“; Tagesberichte und Rapporte öffnen den Anlegedialog über `?new=1`. „Materialbedarf melden“ entfällt, weil Materialanforderungen nur aus Bericht oder Auftrag entstehen. | Sichtprüfung (Nachbau) |
| UI-006 | umgesetzt | Verb in der Zusammenfassung nur bei gleichem Numerus geteilt; Satzschreibung der Kennzahlen; „Aktive Aufträge“ passend zur Zählung | – |
| UI-007 | teilweise | Reisezeit 0:00 h ausgeblendet; `chevron-left` fehlt in den Icons, daher bleibt das gedrehte `chevron-right` | – |
| UI-008 | umgesetzt | Template nutzt den zentralen, kaufmännisch rundenden Formatierer `DashboardService::money` | – |
| UI-010 | verschoben | Breakpoints nicht konsolidiert: ohne Sichtprüfung aller Module zu riskant; schrittweise je Modul | – |
| UI-011 | verschoben | Hartfarben in Modulregeln nicht flächig ersetzt; Zeiterfassungsfarben bewusst unverändert | – |
| UI-012 | begonnen | Brotkrümel-Regeln aus fünf Blöcken zusammengeführt (Screenshot-Vergleich pixelgleich), `--text` als Alias von `--ink` | Sichtprüfung |
| UI-013 | verschoben | Randstreifen im Angebotseditor (Abgrenzung: keine Editor-Überarbeitung); Zeiterfassungsblöcke behalten ihre Farbleiste bewusst | – |
| UI-014 | umgesetzt | Pflichtfeldstern zentral (`calight.js` `markRequired`, auch in Dialogen, ohne Doppelung) | Sichtprüfung offen |
| UI-015 | umgesetzt | Glossar in `docs/ui-guidelines.md`; „Rollen & Rechte“ → „Rollen und Berechtigungen“, Zeitfreigaben im Dashboard „Festschreiben“ | – |
| UI-016 | teilweise | Format-API um `duration` („7:30 h“) und `percent` ergänzt, Formate verbindlich dokumentiert; bestehende Modulformatierer noch nicht umgestellt | `tests/js/calight.test.js` |
| UI-017 / UI-018 | verschoben | Umstellung der Stammdaten- und Mitarbeiterlisten auf `createListPage` und zentrale `.num`-Klasse ist eine größere Änderung | – |
| UI-019 | unverändert | – | – |
| UI-020 | umgesetzt | Unter `pointer: coarse` `.button-small` und `.icon-button` mindestens 40 px | – |
| UI-021 / UI-022 | offen | Ladezustand der Detailköpfe und Fokusführung der Modale bleiben für die Praxisabnahme | – |
| UI-023 | teilweise | Dashboard-Beträge durchgängig als netto gekennzeichnet; übrige Listen nach Glossar bei Berührung | – |
| SMALL-002/007/008/010/011 | verschoben | nicht Teil dieses Durchgangs (keine größeren Funktionen) | – |

**Nebenbefund behoben:** `DailyReportService::orderTotals()` liefert seit 5.9.1 zusätzlich `costsComplete`. Die Erwartung in `DailyReportTest` (Zeile 43) war darauf nicht angepasst und wäre auf OMV gescheitert; sie ist ergänzt. Ohne `costs.read` blendet die API `costsComplete` jetzt zusammen mit `costs` aus.

**Feiertage – berücksichtigt und Grenzen:**
- Bundesweit: Neujahr, Karfreitag, Ostermontag, Tag der Arbeit, Christi Himmelfahrt, Pfingstmontag, Tag der Deutschen Einheit, 1. und 2. Weihnachtstag.
- Landesweit: Heilige Drei Könige (BW, BY, ST), Internationaler Frauentag (BE ab 2019, MV ab 2023), Fronleichnam (BW, BY, HE, NW, RP, SL), Mariä Himmelfahrt (SL), Weltkindertag (TH ab 2019), Reformationstag (BB, MV, SN, ST, TH; HB, HH, NI, SH ab 2018; bundesweit 2017), Allerheiligen (BW, BY, NW, RP, SL), Buß- und Bettag (SN).
- Nicht automatisch, weil sie nur in einzelnen Gemeinden gelten: Fronleichnam in Teilen Sachsens und Thüringens, Mariä Himmelfahrt in überwiegend katholischen Gemeinden Bayerns, Augsburger Friedensfest. Ostersonntag und Pfingstsonntag (Brandenburg) sind ohnehin Sonntage. Diese Fälle bleiben als manuelle Abwesenheit „Feiertag“ erfassbar.
- Das Bundesland gilt für das ganze Unternehmen, nicht je Mitarbeiter oder Einsatzort.
- Eine nachträgliche Änderung des Bundeslands ändert nur Anzeige und Prüfhinweise, nicht festgeschriebene Zeiträume oder archivierte Nachweise.

**Sichtprüfung 5.9.2:** Dashboard als statischer Nachbau der Vorlage (eigene Testdaten, echtes `app.css`/`dashboard.js`, CSP aktiv) bei 1920, 1440, 1280, 768 und 390 px (390 px im Iframe), zusätzlich mit geöffnetem Menü „Weitere“; Brotkrümel als Vorher-/Nachher-Screenshot. **Nicht visuell geprüft** (nur Code): Einstellungsseite mit Bundeslandauswahl, Stammdaten-Konfliktmeldung, Pflichtfeldsterne in den übrigen Formularen, Touch-Größen auf echten Geräten, Feiertagskennzeichnung mit echten Serverdaten (die Darstellung selbst ist seit dem Kalenderumbau unverändert).

## Umsetzungsstand Phase 5.9.1 (abgeschlossen, Stand 29.12.2026)

„Umgesetzt“ heißt: Code und Migration fertig, lokale Prüfungen (PHP-Syntax, JS-Tests, Migrationstest mit repräsentativen Daten per SQLite) bestanden. „OMV-Test offen“ heißt: Die PHP-Tests sind geschrieben, aber noch nicht ausgeführt.

| Befund | Stand | Umsetzung | Test |
|---|---|---|---|
| FUNC-021 | umgesetzt, getestet (OMV) | Migration `0084` (Neuaufbau `offers` mit Status `discarded`, Verwerfungs- und Reaktivierungsdaten, `offer_events`), Aktionen „Entwurf verwerfen“ und „Als Entwurf reaktivieren“, Statusfilter, graues Badge, ausgeblendet in Listen, Dashboard und Quoten | Migrationstest lokal bestanden; `OfferDiscardOrderDeletionTest` auf OMV grün |
| FUNC-002 | umgesetzt, getestet (OMV) | Sperre im Dienst und per Trigger `offers_order_status_guard`; Statusmenü bei verknüpftem Auftrag ausgeblendet; Altbestände unverändert | auf OMV grün |
| FUNC-003 | umgesetzt | Löschprüfung über alle Auftragsbezüge, Bestätigung per Auftragsnummer, Protokoll `order_deletions`, Trigger gegen Nummernwiederverwendung, Ursprungsangebot zurück auf „Abgegeben“ | auf OMV grün |
| SMALL-001 | umgesetzt | Angebot zeigt „Zum Auftrag X“; Auftrag verlinkte bereits auf Angebot und Revision | Sichtprüfung offen |
| FUNC-011 | umgesetzt | „Gültig bis“ und „Abgelaufen“ im Angebot und in der Liste. Der bestehende Dashboard-Hinweis wird zu „Angebot(e) nachfassen“, sobald abgegebene Angebote abgelaufen sind oder in 7 Tagen ablaufen. Kein automatischer Statuswechsel; Angebote ohne Gültigkeit erhalten keinen Hinweis. | seit 5.9.2 `DashboardTest::testOffersToFollowUpUseValidityExpiredOrWithinSevenDays` (OMV offen); Sichtprüfung offen |
| DATA-008 / SMALL-012 | umgesetzt | Kostensatz am Mitarbeiter optional („nicht hinterlegt“ statt 0,00 €). Zeiten bleiben erfassbar. Zeitbuchungen speichern NULL, Tagesberichtszeilen einen leeren Satz und leere Kosten. Summen werden als unvollständig ausgewiesen. Dashboard-Hinweis „Mitarbeiter ohne Kostensatz“ nur mit `costs.read`. Historische Sätze bleiben je Buchung fest. | `TimeTrackingTest::testMissingCostRateStaysUnknownAndHistoricRatesAreStable`; Tagesberichtspfad seit 5.9.2 `DailyReportTest::testMissingCostRateIsShownAsUnknownNeverAsZero` (beide OMV offen) |

**Zwischenschritt UI Zeiterfassung (29.12.2026, außerhalb der Befundliste):**
- Büroansicht (`/time-tracking`) und mobile Ansicht (`/mobile/times`) nutzen jetzt den gemeinsamen Baustein `time-calendar.js` mit gemeinsamen CSS-Regeln.
- Segmentierte Umschalter: Tag, Woche und Monat zusammen, Auswertung und Freigaben abgesetzt.
- Tag und Woche als Stundenraster:
  - 00–24 Uhr erreichbar, Öffnen ab 06:00, Hinweis auf frühere und spätere Buchungen;
  - Überlappungen nebeneinander, Linie für die aktuelle Uhrzeit;
  - Bereich „Ohne Uhrzeit“ (keine künstlichen Uhrzeiten).
- Monat mit kompakten Buchungseinträgen, „+n weitere“ und KW-Spalte.
- Herkunftsfarben mit Textbezeichnung; ein Kennzeichen je Sachverhalt.
- Klick auf eine Buchung öffnet die Details mit dem vorhandenen Bearbeitungsdialog. Klick in ein freies Zeitfenster öffnet die Erfassung mit vorbelegter Startzeit.
- Serverseitig liefert `TimeTrackingService::range()` zusätzlich die Einzelbuchungen je Tag (`entries`, Abbildung wie in der Tagesansicht), Feiertage und `carriedIn`. Das ist ein Abruf je Zeitraum. Berechnungen, Sperren und Freigaberegeln sind unverändert, es gibt keine Migration.
- Getestet:
  - JS-Test `tests/js/time-calendar.test.js`;
  - Sichtprüfung mit simulierten Daten bei 1920, 1440, 1280, 768 und 390 px.
- Noch offen:
  - Praxisprüfung auf OMV mit echten Daten;
  - PHP-Abdeckung der erweiterten `range()`-Antwort.

**DATA-008, Bewertung für die spätere Nachkalkulation:**
- Entschieden:
  - Materialkosten nur über Bestellungen und Lieferantenbelege mit Kostenverteilung.
  - Berichtsmaterial bleibt Freitext.
  - Kein Pflichtartikel, keine Lagerverwaltung, keine doppelte Kostenerfassung.
- Lohnkosten: Für eine Nachkalkulation reicht das, weil jede Buchung den Satz zum Buchungszeitpunkt trägt. Fehlende Sätze sind erkennbar, nicht als 0,00 € versteckt.
- Materialkosten: Material ohne Bestellung, etwa aus dem Lager, erscheint bewusst nicht. Das muss in der Nachkalkulation als Einschränkung sichtbar sein.
- Plan: kalkulierte Kosten und Stunden aus der angenommenen Revision (DATA-008b, P2) bleiben für die Nachkalkulation geplant.

**Weitere FUNC/SMALL-Punkte:**
- In 5.9.1 nicht umgesetzt, weil nicht risikoarm oder eigene Entscheidung nötig: FUNC-004, UI-002/CODE-003, SMALL-002/005/007/008/010/011.
- Empfehlung: in 5.9.2 gebündelt mit der UI-Vereinheitlichung. Die Einrichtungscheckliste (OPS-009) gehört zu 5.9.5.

**Entscheidung Zeiterfassung (umgesetzt in 5.9.2):** Gesetzliche Feiertage werden automatisch erkannt, siehe „Umsetzungsstand Phase 5.9.2“.

Der Migrator kennt die Markierung `-- calight:foreign-keys-off`. Damit lassen sich Tabellen nach dem offiziellen SQLite-Verfahren neu aufbauen. Die Fremdschlüsselprüfung ist vor dem Commit Pflicht.

## 1. Zusammenfassung und Gesamtbewertung

Calight ist fachlich **erstaunlich tief und in seinen Grundlagen sorgfältig gebaut**.

**Stärken**
- Geld wird mit BigDecimal als TEXT gespeichert.
- Unveränderlichkeit wird über DB-Trigger erzwungen.
- Nummernkreise laufen über `BEGIN IMMEDIATE` mit UNIQUE.
- Die Rechteprüfung ist zentral und lehnt unbekannte Routen ab.
- CSRF-Schutz, Anmeldedrosselung, `session_version` und eine strenge CSP sind vorhanden.
- Archivierte Dokumente werden per SHA-256 geprüft.
- Optimistisches Sperren gilt für fast alle Belege.
- Es gibt ein dokumentiertes Designsystem mit gemeinsamer Listenkomponente.
- Es gibt keine TODO/FIXME-Marker und keine Debug-Ausgaben.

**Schwächen**
- Die Schwächen liegen weniger in der Fachlogik als im **Betrieb** und in der **Absicherung des zuletzt gebauten Kerns**:
  1. Seit Phase 5.5.5 (Abrechnung, Schlussrechnung, Rechnungen, PDF-Archiv, Dashboard) ist nichts auf OMV **ausgeführt** worden. Tests, Migrationen `0077`–`0083`, Sichtprüfung und Praxisabnahme fehlen.
  2. Es gibt **keine Gesamtsicherung und keine getestete Wiederherstellung**.
  3. Die **Installation einer zweiten, leeren Instanz** ist nicht dokumentiert. Die vorhandene Anleitung kann root-eigene Datenbankdateien erzeugen.
  4. Die **Laufzeit** der Abrechnungsübersicht und des Dashboards wächst linear mit der Auftragszahl (gemessen 3,6 s bei 1000 Aufträgen).
  5. Einige **Zustandslücken**: Ein Angebot mit Auftrag lässt sich auf „Abgelehnt“ setzen, Angebotsentwürfe lassen sich nicht verwerfen, ein falsch angelegter Auftrag lässt sich nicht stornieren, und Dokumente werden erst beim ersten Abruf archiviert.

**Gesamturteil:** Calight ist **nach Abschluss der P0- und P1-Maßnahmen (Phase 5.9.x) und einer bestandenen Praxisabnahme auf OMV** für den produktiven Einsatz in einem kleinen Betrieb geeignet. In dieser Form ist es **heute noch nicht** releasefähig. Es gibt keinen Hinweis auf einen grundlegenden Architekturfehler, und der Weg dorthin ist überschaubar (siehe Abschnitt 16).

**Anzahl der Befunde je Priorität** (ohne reine Positivbefunde; inhaltlich zusammengeführte IDs wie FUNC-007/DATA-004 einfach gezählt):

| Priorität | Anzahl |
|---|---|
| P0 – Release-Blocker | 4 |
| P1 – vor 1.0.0 beheben | 28 |
| P2 – sinnvoll vor Veröffentlichung | 45 |
| P3 – nach 1.0.0 | 28 |

---

## 2. Reifegrad der einzelnen Module

Skala: 1 = Skizze, 2 = funktionsfähig mit Lücken, 3 = vollständig, aber ungeprüft oder mit bekannten Lücken, 4 = ausgereift, 5 = bewährt im Praxisbetrieb. Da es noch keinen Produktivbetrieb gibt, erreicht kein Modul die 5.

| Modul | Reife | Begründung / wichtigste Befunde |
|---|---|---|
| Dashboard | 3 | Funktional vollständig (5.8.2); Tests ungelaufen; Begriffe, Redundanz und Laufzeit (UI-002, UI-003, PERF-002) |
| Kontakte / Kontaktbücher | 4 | Konsolidiert, versioniert, Schutz-Trigger; Anonymisierung fehlt (FUNC-009) |
| CardDAV | 3 | Optional, ETag-Konfliktschutz, verschlüsselte Zugangsdaten; Verschieben zwischen Büchern fehlt |
| Objekte | 4 | Archivieren statt Löschen, Versionsprüfung |
| Dokumente / Archiv | 4 | Zentrale Übersicht, SHA-256-Prüfung, `documents:verify`; Archivierung beim Abruf (PDF-001) |
| Angebote / Editor / Kalkulation | 4 | Revisionen, ETag, Sperre, serverseitige Berechnung; Statuslücken FUNC-002 und FUNC-021 (Entwürfe nicht verwerfbar); Gültigkeit nicht ausgewertet (FUNC-011) |
| Aufträge | 3 | Klare Statusregeln; kein Storno oder Löschen (FUNC-003); `overview()` ungebremst |
| Regieaufträge | 4 | Gut integriert; Risiko doppelter automatisch angelegter Regieaufträge (FUNC-016) |
| Nachträge | 4 | Annahme nur über den Auftrag, Sperre nach Abschluss |
| Aufmaße | 4 | Mengenmodell, Korrekturketten; Praxisabnahme offen |
| Zeiterfassung / Freigabe | 4 | Stundenbasis zentral, Kostensatz-Snapshot; kein Offline-Betrieb |
| Tagesberichte | 4 | Lebenszyklus mit Storno und Revisionen |
| Rapporte | 4 | Kundenbestätigung, Prüfsumme; Material ohne Kostenbezug (DATA-008) |
| Abrechnungen (Abschlag/Teil/Schluss) | 3 | Fachlich sehr tief; seit 5.5.5 nicht ausgeführt (FUNC-001); Laufzeit (PERF-001) |
| Eigene Rechnungen | 2–3 | Neu, ungetestet, keine E-Rechnung; Modul standardmäßig aus |
| Externe Rechnungen / Korrekturen | 3 | Umfangreich, Dublettenwarnung; Tests ungelaufen |
| Leistungsaufstellungen | 3 | Implementiert; Sichtprüfung offen; Archivierung beim Abruf |
| Bestellungen / Beschaffung | 4 | Vollständiger Ablauf, Kostenverteilung, Versionsprüfung |
| Materialbedarf | 4 | Einfach und passend; Begriff uneinheitlich (UI-015) |
| Stammdaten | 3 | Keine Versionsprüfung (FUNC-004); eigene Listenlogik (UI-017) |
| Benutzer / Rollen / Rechte | 3–4 | Zentrale Policy, deny-by-default; Altrolle `employee` (SEC-002); Datensatzrechte nur stichprobenartig getestet |
| Nummernkreise | 4 | Versioniert, Historie, Wettlauf-sicher |
| Einstellungen / Module | 4 | Modulabschaltung mit Prüfung offener Vorgänge |
| Datenbereinigung | 3 | Mit Sicherung und Schutz-Trigger; für die Produktivinstanz kaum relevant |
| Betrieb / Installation | 2 | Kein Backup, kein Healthcheck, keine Version, keine Zweitinstanz-Anleitung (Abschnitt 11/12) |
| PDF-Engine | 4 | Eigene Engine, zwei Vorlagen, Archiv; Sichtprüfung 5.7.1–5.8.1 offen |

---

## 3. Aktueller Stand der Releasefähigkeit

| Bereich | Stand | Ampel |
|---|---|---|
| Fachliche Abdeckung des Kernbetriebs | Angebot → Auftrag → Ausführung → Abrechnung → Abschluss durchgängig modelliert | grün |
| Testlauf des Phase-5-Kerns | nicht ausgeführt (5.5.5–5.8.2) | **rot** |
| Neuinstallation leer | Weg plausibel (0057 erlaubt leeren Altbestand), aber unbewiesen; Anleitung fehlerhaft | **rot** |
| Sicherung / Wiederherstellung | nur zweckgebundene Teilsicherungen | **rot** |
| Updates / Rückweg | Migration manuell, keine Sicherung davor, keine Version | gelb |
| Sicherheit | solide Basis; Produktionsparameter (Cookie, Sitzung, Fehleranzeige) offen | gelb |
| Performance | Abrechnungsübersicht/Dashboard linear; im ersten Jahr unkritisch | gelb |
| UI/UX | konsistent mit gewachsenen Ausreißern; Dashboard-Begriffe nachschärfen | gelb |
| Dokumentation | umfangreich, aber phasenbezogen; Betriebshandbuch fehlt | gelb |

**Offene Arbeiten aus Phase 5.8.2** (separat ausgewiesen):
- Die PHP-Tests `DashboardTest` und `BillingOverviewTest` sind auf OMV auszuführen.
- Die Laufzeitmessung (`bin/billing-performance-check.php [--synthetic]`) mit Dashboard-Zeile ist auf OMV auszuführen.
- Die Sichtprüfung des Dashboards im echten Container fehlt; geprüft wurde nur im statischen Nachbau.
- Die Dashboard-Befunde dieses Audits (UI-001 bis UI-008, PERF-002, CODE-003) gehören in 5.9.1/5.9.2 und **nicht** in 5.8.2.
- 5.8.3 (CSV-Export) wird nach 1.0.0 verschoben. 5.8.4 (Konsistenzprüfung) geht in 5.9.4 auf.

---

## 4. Release-Blocker (P0)

| ID | Modul | Istzustand | Fundstelle | Auswirkung | Lösung | Aufw. | Abh. | Status |
|---|---|---|---|---|---|---|---|---|
| **TEST-001** | Alle, v. a. Abrechnung | Tests, Migrationen `0077`–`0083`, Sichtprüfung und Praxisfälle für 5.5.5–5.8.2 sind nicht auf OMV gelaufen; 5.5.6 nur syntaxgeprüft | `docs/ROADMAP.md` Phase-5-Tabelle (5.5.5–5.8.2) | Ein Fehler im Abrechnungskern erzeugt falsche Rechnungsbeträge | Vollständige Suite auf OMV; Praxisfälle (u. a. 5.753,34 / 5.653,34 / 5.738,40 €) nachrechnen; `pdf-samples.php` sichten | M | – | bestätigt |
| **BAK-001** | Betrieb | Keine Gesamtsicherung (DB + `documents/` + `offers/` + Vorlagen/Logo + Schlüsseldatei), keine Wiederherstellung; `VACUUM INTO` nur in `contacts:backup` und der Bereinigung; README rät zum Volume-Kopieren, inkonsistent unter WAL | `app/src/Application/DatabaseBackup.php:40`, `app/bin/console:52`, `docs/README.md:197` | Datenverlust bei Hardware-, Bedien- oder Updatefehler | `backup:create` (VACUUM INTO + tar + Manifest mit Version, Migration, SHA-256), `backup:verify`, dokumentierte Wiederherstellung in leere Instanz, cron-Beispiel für OMV mit Aufbewahrung und externem Ziel | M | OPS-005 | bestätigt |
| **OPS-002** | Installation | README führt `migrate` und `user:create` als root aus (`docker compose exec` ohne `-u www-data`); README warnt an anderer Stelle selbst vor root-eigenen SQLite-Dateien | `docs/README.md:193–194`, `:205` | Neuinstallation: `app.sqlite`/`-wal`/`-shm` gehören root, Apache kann nicht schreiben, die Anmeldung scheitert | Überall `exec -u www-data`; Startprüfung auf Schreibbarkeit (`storage:check`) | XS | – | bestätigt (Doku), Folge Annahme |
| **OPS-012** | Installation | Eine vollständige Migration einer **leeren** DB bis `0083` mit anschließender Anmeldung ist nicht nachgewiesen, ebenso nicht der Betrieb einer zweiten Instanz neben der Entwicklung (Volume- und Projektnamen aus Verzeichnisname, gemeinsamer Session-Cookie-Name) | `compose.yml`, `app/migrations/0057_contacts_switch.sql:25ff` | Produktivstart scheitert oder vermischt Daten mit der Entwicklung | Probeinstallation auf OMV in eigenem Verzeichnis mit eigenem `name:`, Port, `APP_SESSION_NAME`, leerem Volume (siehe OPS-006, Praxisabnahme Schritt 1–2) | S | OPS-002, OPS-006 | Annahme |

---

## 5. Funktionale Fehler und Lücken

| ID | Modul | Istzustand | Fundstelle | Auswirkung | Lösung | Prio | Aufw. | Status |
|---|---|---|---|---|---|---|---|---|
| FUNC-002 | Angebote/Aufträge | `changeStatus` erlaubt `commissioned → rejected` (und zurück), ohne zu prüfen, ob ein Auftrag aus dem Angebot existiert; die UI bietet „Als abgelehnt markieren“ an | `app/src/Application/OfferService.php:511`, `app/templates/offers/edit.php:15` | Laufender, abgerechneter Auftrag zu „abgelehntem“ Angebot; Kennzahlen und Angebotsquote falsch | Rücknahme sperren, sobald `orders.source_offer_id` existiert (im Dienst, die UI blendet sie mit Begründung aus) | P1 | S | bestätigt im Dienst; DB-Trigger nicht vorhanden (geprüft im Dienst, nicht in allen Triggern) |
| FUNC-003 | Aufträge | Kein Storno und kein Löschen; nur `completed → in_progress` als Rücknahme; Storno ist als E1 bewusst nach Phase 5 verschoben (erfordert Neuaufbau `orders`) | `app/src/Application/OrderWorkRules.php:39–48`, `docs/ROADMAP.md` „Spätere Ausbauten“ | Versehentlich angelegte oder abgesagte Aufträge bleiben als „Abgeschlossen“ in Listen und Statistik | Für 1.0 **minimal**: Löschen eines Auftrags **ohne Folgedaten** (keine Zeiten, Berichte, Belege, Bestellungen, Dokumente) mit Protokoll der Nummernlücke; vollständiges Storno (E1) bleibt nach 1.0 | P1 | S–M | bestätigt |
| PDF-001 | Rapport, Aufmaß, Leistungsaufstellung | Das archivierte PDF entsteht erst beim ersten Abruf mit den dann gültigen Firmendaten, Logo, Anschrift und Positionstexten; der Prüfwert umfasst nur Layout-Stand, ID, Nummer, Abschlusszeit und Netto | `app/src/Application/MeasurementPdfService.php:62–63`, `app/src/Application/DocumentArchive.php:33`, `docs/ROADMAP.md` 5.9 | „Original“ enthält ggf. Daten von später; widerspricht der Unveränderlichkeit; vorgemerkter offener Punkt aus 5.7.5 | Beim Festschreiben in derselben Transaktion archivieren (bevorzugt, da die Produktivinstanz keinen Altbestand hat); Nacherfassung für Altbestand in der Entwicklung nicht nötig | P1 | M | Mechanismus bestätigt |
| FUNC-007 | Abrechnung/Archiv | Lesende Konsistenzprüfung (5.8.4) nur geplant | `docs/ROADMAP.md` 5.8.4 | Ohne sie ist ein Update oder eine Wiederherstellung fachlich nicht prüfbar | → zusammengeführt mit DATA-004 | P1 | M | bestätigt |
| FUNC-015 | Rechte | Datensatzrechte (Monteur sieht nur freigegebene/zugewiesene Aufträge) werden in den Fachdiensten geprüft; ein vollständiger Test „fremde ID je Detail-API je Rolle“ fehlt | `app/src/Security/AuthorizationPolicy.php`, `OrderVisibility` | Mögliche Einsicht in nicht zugewiesene Aufträge | Tabellengetriebener Test über alle Routen und Rollen inkl. fremder IDs (TEST-003) | P1 | S | Risiko |
| FUNC-021 | Angebote | **Angebotsentwürfe lassen sich nicht verwerfen.** Nie abzugebende Entwürfe bleiben dauerhaft `draft` und stehen als offene Vorgänge im Dashboard (`DashboardService.php:170`). Technische Randbedingungen: `offers.status` hat ein festes `CHECK (status IN ('draft','submitted','commissioned','rejected'))` (`app/migrations/0001_foundation.sql:27`); je Revisionskette ist nur **ein** Entwurf zulässig (`idx_offers_single_open_revision`, `app/migrations/0017_offer_revisions.sql:10–12`) | `app/src/Application/OfferService.php:511`, Migrationen `0001`, `0017` | Dashboard und Angebotsliste füllen sich mit Altlasten; Handlungsbedarf verliert Aussagekraft; Statistiken ungenau | Siehe Abschnitt 5a; gemeinsam mit FUNC-002 als eine überarbeitete Statuslogik umsetzen | P1 | M | bestätigt im Code (Lücke und Randbedingungen) |
| FUNC-004 | Stammdaten | `updateService`/`updateCostItem` ohne Versionsprüfung, letzter Schreiber gewinnt | `app/src/Application/MasterDataService.php:342`, `:415–436` | Preisänderungen gehen still verloren | `updated_at` als Vergleichswert, 409 bei Abweichung (Muster der Nummernkreise) | P2 | S | bestätigt |
| FUNC-005 | Aufträge | `OrderService::overview()` lädt alle Aufträge ohne LIMIT | `app/src/Application/OrderService.php:28` | Wird nach Jahren langsam | Aufrufer prüfen, auf `page()`/Suche umstellen | P3 | S | Risiko |
| FUNC-006 | Abrechnung | 5.5.2.1 verweist auf offene Punkte in Konzept 19.9 (Listenfilter, globale Auftragsauswahl, D11) | `docs/ROADMAP.md`, `docs/BILLING_MEASUREMENT_CONCEPT.md` 19.9 | Unklar, was davon noch fehlt | Liste sichten; je Punkt umsetzen, verschieben oder streichen | P2 | XS | bestätigt (Doku) |
| FUNC-009 | Kontakte | Keine Anonymisierung einzelner Personen (E8 offen) | `docs/ROADMAP.md` (Phase 4) | DSGVO-Löschbegehren nicht sauber erfüllbar | Anonymisieren von Kontakten ohne aufbewahrungspflichtige Belege; Beleg-Snapshots bleiben | P2 | M | bestätigt (Doku) |
| FUNC-011 | Angebote | Gültig-bis wird nicht ausgewertet | `docs/ui-guidelines.md` „Bekannte offene Punkte“ | Angebote bleiben ewig „in Entscheidung“, kein Nachfassen | Gültig-bis in Liste; Handlungsbedarf „Nachfassen“ (SMALL-005) | P2 | S | bestätigt |
| FUNC-012 | Aufträge | Nach kaufmännischem Abschluss nur Admin-Wiederöffnung; Mehrarbeit/Gewährleistung → neuer Regieauftrag ohne Bezug | `app/src/Application/OrderWorkRules.php:117`, `OrderService.php:401` | Bezug zum Ursprungsauftrag geht verloren | Ablauf dokumentieren; optional Feld „Bezug auf Auftrag“ (nach 1.0) | P2 | XS (Doku) | Vorschlag |
| FUNC-013 | Eigene Rechnungen | Nur PDF, keine strukturierte E-Rechnung; Modul standardmäßig aus | `app/src/Application/ModuleService.php:31` | Für B2B-Pflicht (ab 2027/2028 je nach Umsatz) nicht geeignet | Für 1.0 klar dokumentieren: Rechnungen über externe Software; ZUGFeRD/XRechnung nach 1.0 | P2 | XS | bestätigt |
| FUNC-016 | Rapporte/Regie | Automatisch angelegte Regieaufträge beim Einreichen können doppelt entstehen, wenn der Monteur bestehende nicht sieht | `docs/ROADMAP.md` (Phase 3.4) | Mehrere Regieaufträge je Baustelle | Büro-Hinweis „weiterer offener Regieauftrag desselben Kunden“ mit Neuzuordnung | P2 | S | Annahme |
| FUNC-017 | Projektweit | Doppelklickschutz in Modalen und Rechnungserstellung vorhanden; bei Inline-Aktionen (Statusmenüs, Listenaktionen) kein einheitlicher Mechanismus | `app/public/assets/modal.js:122–135`, `InvoiceService.php:201–205` | Doppelte Statuswechsel/Anlagen möglich (serverseitig meist durch Version abgefangen) | Zentraler Helfer `busy(button, promise)` | P2 | S | Risiko |
| FUNC-018 | Dashboard | Docblock „höchstens vier Kennzahlen“, Code und Leitlinie: sechs | `app/src/Application/DashboardService.php:514–516` | Irreführend für die Wartung | Docblock korrigieren | P3 | XS | bestätigt |
| FUNC-019 | Mobil | Keine Offline-Erfassung (bewusst offen) | `docs/ROADMAP.md` (3.4.4) | Funkloch auf der Baustelle → Eingaben verloren? | In der Praxisabnahme prüfen, ob Fehlermeldung und Erhalt der Eingabe ausreichen; Offline nach 1.0 | P2 | XS (Prüfung) | Annahme |
| FUNC-020 | Dokumente | Fehlschlag der Integritätsprüfung wird korrekt gemeldet, ein geführter Wiederherstellungsweg (aus Sicherung) fehlt | 5.7.5 | Ratlosigkeit im Ernstfall | Ablauf im Betriebshandbuch (BAK-001) | P2 | XS | Vorschlag |

### 5a. FUNC-021 – Angebotsentwürfe verwerfen (Lösungsvorgabe, P1, Phase 5.9.1)

**Fachliche Vorgabe**
- Neuer Angebotsstatus **„Verworfen“**, nur für **nie abgegebene** Stände (Übergang ausschließlich `draft → discarded`).
- Aktion „Entwurf verwerfen“ unter den weiteren Aktionen, mit kurzer Sicherheitsabfrage (`CalightModal.confirm`) und optionalem Verwerfungsgrund (Freitext).
- Kalkulation und alle Positionen bleiben vollständig erhalten. Im verworfenen Zustand ist alles schreibgeschützt (dieselbe Sperre wie bei ausgegebenen Ständen).
- Wiederaufnahme über **„Als Entwurf reaktivieren“** (`discarded → draft`). Kopieren (`copyAsDraft`) bleibt möglich.
- Das Verwerfen vergibt **keine Angebotsnummer**, erzeugt keine Abgabe und keine PDF-Archivierung.
- Der Statuswechsel wird mit Benutzer, Zeitpunkt und Grund protokolliert.
- Verworfene Angebote erscheinen nicht unter „Offene Vorgänge“ und erzeugen keinen Handlungsbedarf. Sie zählen nicht zu Angebotsvolumen, Erfolgsquote oder Entscheidungsstatistik.
- Sie bleiben in der Angebotsübersicht auffindbar: standardmäßig ausgeblendet, über den Statusfilter „Verworfen“ erreichbar, mit dezentem grauem Badge.

**Revisionshistorie und Sonderfall**
- Abgegebene, beauftragte und abgelehnte Revisionen bleiben unberührt. „Verworfen“ gilt immer nur für die einzelne Entwurfsrevision, nie für die ganze Kette.
- **Sonderfall: neue, noch nicht abgegebene Revision eines bereits abgegebenen Angebots.** Verwerfen betrifft nur diese Entwurfsrevision. Die zuletzt abgegebene Revision bleibt der maßgebliche Stand der Kette, mit ihrem Status, ihrer Nummer und ihrem Archiv-PDF. Die Kette erscheint daher weiter unter „In Entscheidung“, die verworfene Revision in der Revisionsliste grau. Die Revisionsnummer der verworfenen Revision bleibt belegt (keine Wiederverwendung, eindeutiger Index `idx_offers_revision_number`). Danach ist eine neue Revision wieder möglich.
- **Reaktivieren** ist nur zulässig, wenn die Kette keinen anderen Entwurf hat (Index `idx_offers_single_open_revision`). Das gilt auch, solange die Kette keine beauftragte Revision hat; andernfalls freundlich ablehnen.
- Nachträge (`document_type = change_order`) behandeln: Verwerfen ist nur für Entwürfe zulässig, die noch nicht angenommen sind. `assertChangeOrderWritable` bleibt maßgeblich.

**Technische Randbedingungen und Optionen** (Entscheidung bei Umsetzung)
- Option A, **neuer Statuswert `discarded`**: Er erfordert eine Erweiterung des CHECK in `0001`. Unter SQLite geht das nur durch einen Neuaufbau der Tabelle `offers` (additiv, mit Übernahme aller Spalten, Indizes und Trigger, z. B. aus `0016`, `0017`, `0019`, `0065`, `0066`, `0083`). Das ist fachlich sauber, kostet aber Aufwand M und hat Risiko wegen der Trigger.
- Option B, **zusätzliche Spalten `discarded_at`, `discarded_by`, `discard_reason`** bei unverändertem Status `draft` (rein additive Migration). Das ist weniger riskant, aber jede Abfrage auf `status = 'draft'` (Dashboard, Liste, Statistik, Listen-Cache `0022`) muss `discarded_at IS NULL` berücksichtigen. Zudem blockiert ein verworfener Entwurf den eindeutigen Entwurfsindex, sodass in der Kette keine neue Revision möglich wäre. Der Index müsste ersetzt werden (`WHERE status = 'draft' AND discarded_at IS NULL`).
- Empfehlung: **Option A**, weil der Status dann an einer Stelle definiert ist und der Index für einzelne Entwürfe automatisch passt. Der Tabellenneuaufbau ist ohnehin für die Statusbereinigung mit FUNC-002 (Sperre der Rücknahme bei bestehendem Auftrag) zu bewerten. Beides wird **zusammen** als eine überarbeitete Statusmatrix in `OfferService::changeStatus` umgesetzt.

**Tests (in 5.9.4 als Regression aufnehmen)**
- Verwerfen und Reaktivieren eines Erstentwurfs ohne Nummer.
- Verwerfen einer neuen Revision eines abgegebenen Angebots: der Kettenstatus bleibt „Abgegeben“, eine neue Revision ist danach möglich.
- Reaktivieren ist abgelehnt, wenn ein anderer Entwurf existiert.
- Keine Nummernvergabe und kein Archiv-PDF.
- Dashboard, Statistik und Liste ohne verworfene Angebote; Statusfilter „Verworfen“.
- Schreibschutz über die API.
- Monteur hat keinen Zugriff (bestehende Rechte).

### Durchgängige Arbeitsabläufe (Bewertung)

1. **Angebotsauftrag**
   - Ablauf: Kontakt → Objekt → Angebot (Revision) → Abgabe → Auftrag → Nachtrag → Aufmaß → Teil-/Schlussrechnung → Abschluss.
   - Der Ablauf ist durchgängig modelliert und per Trigger abgesichert (`0065`, `0066`, `0078`, `0079`).
   - Bruchstellen: FUNC-002, FUNC-003, PDF-001 und die fehlende Ausführung (TEST-001).
   - Medienbruch: Die Rechnung wird standardmäßig extern erstellt. Das ist bewusst so gewollt und kein Mangel.
2. **Regieauftrag**
   - Ablauf: Regieauftrag → Zeiterfassung → Rapport → Kundenbestätigung → Abrechnung → Rechnung → Abschluss.
   - Vollständig, inklusive Korrekturketten. Risiko: FUNC-016.
3. **Externe Rechnung**
   - Ablauf: Aufmaß/Rapport → Abrechnung vorbereiten → Leistungsaufstellung → externe Rechnung → Erfassung in Calight mit Dublettenwarnung → Abschluss.
   - Schlüssig. Sackgassenfrei, sofern die Leistungsaufstellung vor dem Abruf festgeschrieben ist (PDF-001).
4. **Beschaffung**
   - Ablauf: Materialbedarf → Bestellung → Auftragsbestätigung → Lieferung → Lieferantenrechnung → Kostenverteilung auf Aufträge.
   - Vollständig. Bewusst offen sind E-Mail-Versand, Wareneingang je Position und die direkte Bestellung aus dem Materialbedarf. Das ist für 1.0 vertretbar; SMALL-009 ist ein kleiner Zwischenschritt.
5. **Mitarbeiter**
   - Ablauf: Anmeldung → Zeit → Tagesbericht → Rapport → Einreichung → Freigabe.
   - Vollständig. Risiken: Sitzungsablauf nach 24 min Leerlauf (SEC-004) und fehlender Offline-Betrieb (FUNC-019).
6. **Korrekturen**
   - Abgelehntes Angebot (Wiederaufnahme möglich), verworfene Abrechnung (Entwurf löschen), korrigiertes Aufmaß (Korrektur am Ursprung), stornierte Rechnung (Storno/Ersatz atomar), Mehr- und Minderleistungen über das Mengenmodell: alles vorhanden.
   - Lücken: Zusatzleistung nach der Schlussrechnung (FUNC-012), beschädigtes Dokument (FUNC-020).

---

## 6. Kleine fehlende Funktionen und Komfortverbesserungen

Bewertung: Nutzen hoch/mittel/niedrig · Aufwand · Risiko · Priorität.

| ID | Vorschlag | Nutzen | Aufw. | Risiko | Prio |
|---|---|---|---|---|---|
| SMALL-001 | Im Auftrag Rücklink „Aus Angebot AG… Rev. n“, am angenommenen Angebot „Zum Auftrag“ (Daten vorhanden: `source_offer_id`) | hoch | XS | gering | P2 |
| SMALL-002 | Regieauftrag/Angebot aus Kontakt- und Objektdetail **vorbelegt** anlegen | hoch | S | gering | P2 |
| SMALL-003 | Regieauftrag kopieren (Wartungskunden) | mittel | S | gering | P3 |
| SMALL-004 | Filter und Scrollposition: `list-view.js` merkt sie bereits; dasselbe für Listen außerhalb (Zeiterfassung, Stammdaten) | mittel | S | gering | P3 |
| SMALL-005 | Handlungsbedarf „Angebote nachfassen“ (Gültigkeit abgelaufen oder > n Tage in Entscheidung) | hoch | S | gering | P2 |
| SMALL-006 | Bei abgelehntem Angebot Freitext „Ablehnungsgrund“; „Als neue Revision kopieren“ prominent | mittel | S | gering | P3 |
| SMALL-007 | Nie verwendete Artikel/Positionen löschen (heute nur Archivieren) – wichtig für Fehleingaben bei der Ersteinrichtung | mittel | S | gering (Prüfung auf Verwendung) | P2 |
| SMALL-008 | Tagesbericht/Rapport „wie gestern“ (Mitarbeiter, Auftrag, Ort des Vortags vorbelegen) | hoch (Monteur) | S | gering | P2 |
| SMALL-009 | Aus Materialbedarf „Bestellung anlegen“ mit Vorbelegung des Freitexts | mittel | S | gering | P3 |
| SMALL-010 | Einheitliche Rücksprungleiste „← Auftrag AU…“ auf allen Kind-Belegen (Aufmaß, Rapport, Abrechnung, Nachtrag) | mittel | S | gering | P2 |
| SMALL-011 | Kopier-Symbol an Belegnummern und Beträgen in Detailköpfen (Muster `data-copy` existiert) | mittel | XS | gering | P2 |
| SMALL-012 | Hinweis bei fehlenden Stammdaten an der Stelle des Bedarfs, z. B. „Kein Kostensatz für Mitarbeiter X – Zeiten werden ohne Kosten gespeichert“ (verbunden mit DATA-008) | hoch | S | gering | P1 |
| SMALL-013 | Einrichtungscheckliste im Admin-Bereich (siehe OPS-009) | hoch | M | gering | P1 |
| SMALL-014 | Tastatur: `/` fokussiert die Listensuche, `Esc` leert sie | niedrig | XS | gering | P3 |
| SMALL-015 | Globale Suche nach Belegnummer (AU…, AG…, RP…, RE…) in der Kopfzeile | hoch | M | gering | P3 |

---

## 7. UI/UX-Befunde

**Betrachtet:**
- Dashboard bei 1440 px und schmal im statischen Nachbau
- `/documents` (Tabelle, Karten, Dialog) bei 1440 und 500 px
- Abrechnungsübersicht (Karten) bei 1440 px

**Nur anhand des Codes bewertet:** alle anderen Seiten und Breiten (1920, 1280, 768 und 390 px echt).

### Dashboard

| ID | Istzustand | Fundstelle | Lösung | Prio | Aufw. | Status |
|---|---|---|---|---|---|---|
| UI-001 | Kennzahlen mischen 30-px-Anzahlen und 22-px-Beträge (`.is-money`) und eine dritte Nebenzeile; die Basislinien springen | `app/public/assets/app.css:2480–2484`, `DashboardService.php:539–542` | Eine Wertgröße (24–26 px, `tabular-nums`) für alle; Nebenwert einheitlich in `.dash-kpi-hint` | P2 | S | bestätigt |
| UI-002 | **„Abrechnung offen“** bedeutet mit Abrechnungsmodul „operativ abgeschlossen, kaufmännisch offen“, ohne Modul „Summe netto vereinbart“; daneben stehen „Jetzt abrechenbar“ und „Vorbereitet“; die Zusammenfassung sagt „abzurechnen“ bzw. „kaufmännisch abzuschließen“ | `DashboardService.php:228`, `:480–482`, `:536–547`, `:622` | Feste Begriffe: KPI „Noch abzurechnen“ (abgeschlossen, nicht abgerechnet), „Abrechenbar“, „Vorbereitet“ mit Hinweis „noch keine Rechnung erfasst“, „Kaufmännisch abschließen“ nur im Handlungsbedarf; je KPI ein `title` mit einer Satzdefinition | **P1** | S | bestätigt |
| UI-003 | Doppelte Angaben: Fußzeile im Reiter „Alle“ wiederholt die Zähler der Reiter; Typ steht auch im Fachreiter; abgeschlossene Aufträge erscheinen in KPI, Handlungsbedarf und offenen Vorgängen; das Datum der Aufträge ist immer „geändert“ | `app/templates/dashboard/index.php:113–138`, `DashboardService.php:225–231` | Fußzeile auf einen Link reduzieren; Typ nur in „Alle“; Aufträge mit Status „Abrechnung offen“ nicht in „Offene Vorgänge“; fachliches Datum | P2 | S | bestätigt |
| UI-004 | Datum und KW stehen dreifach (Eyebrow, Kalenderblatt, „Meine Woche“); das Kalenderblatt hat Hartfarben und eine Drehung | `index.php:40`, `:51–56`, `:152`; `app.css:2467–2471` | Kalenderblatt entfernen oder Eyebrow kürzen; KW nur in „Meine Woche“ | P3 | XS | bestätigt |
| UI-005 | Schnellaktionen unvollständig: „Tagesbericht“ ohne Verb und nur Liste; es fehlen „Kontakt anlegen“, „Rapport anlegen“, „Aufmaß anlegen“, „Bestellung anlegen“, „Materialbedarf melden“; die Primäraktion ergibt sich zufällig aus `:first-child`; die Icons weichen von der Icon-Tabelle ab | `DashboardService.php:501–512`, `app.css:2464` | Schema „<Objekt> anlegen“ nach Rechten, Primäraktion im Dienst setzen, höchstens fünf sichtbar und Rest unter „Weitere“; Monteur: Zeit, Tagesbericht, Rapport, Materialbedarf | P2 | S | bestätigt |
| UI-006 | Sprache: Die Zusammenfassung lässt bei gleichem Verb das zweite weg, auch bei unterschiedlichem Numerus; zwei Leerzustandstexte für denselben Fall; Versalien bei langen KPI-Labels; „Laufend“ zählt auch Aufträge im Status „Offen“, der Hinweis sagt „keine offenen Aufträge“ | `DashboardService.php:467–499`, `:527–562`; `app.css:2478` | Verb nur bei gleichem Numerus weglassen; ein Leerzustand; Labels in Satzschreibung; „Laufend“ → „Aktiv“ oder Zählung angleichen | P2 | S | bestätigt |
| UI-007 | „Vorherige Woche“ nutzt ein um 180° gedrehtes `chevron-right`; „Davon Reisezeit 0:00 h“ wird angezeigt | `index.php:156–167`, `app.css:2566` | `chevron-left`; Nullzeilen ausblenden (wie bei den KPI-Hinweisen) | P3 | XS | bestätigt |
| UI-008 | Eigener Geldformatierer im Template mit `substr` (schneidet ab statt zu runden) | `index.php:13–19` | Zentralen Formatierer verwenden | P2 | XS | bestätigt; Auswirkung Annahme |

### Projektweit (zentral behebbar)

| ID | Istzustand | Fundstelle | Lösung | Prio | Aufw. | Status |
|---|---|---|---|---|---|---|
| UI-010 | ~20 Breakpoints (420…1500) statt der vier dokumentierten; `list-view.js` schaltet bei 700 px auf Karten, die Leitlinie nennt 800 | `app.css` (diverse), `app/public/assets/list-view.js:7` | Auf 480/800/1024/1280/1440 konsolidieren, schrittweise je Modul | P2 | M | bestätigt |
| UI-011 | 489 Hex-Farben und 15 `rgba()` direkt in Modulregeln; Schriftgrößen 9/10/13/17/18/20 px außerhalb der Skala | `app.css` | Tokens erzwingen, nichts unter 11 px, grep-Regel im Review | P2 | L (schrittweise) | bestätigt |
| UI-012 | ~100 mehrfach definierte Selektoren (z. B. `.breadcrumb li + li::before` 5×), `--text` und `--ink` identisch, 12× `!important` | `app.css:446`, `:2767–2793`, `:5`, `:37` | Altdesign-Regeln mit dem Werkbank-Block zusammenführen; `--text` → `--ink` | P2 | M | bestätigt |
| UI-013 | Farbige Randstreifen links entgegen der Leitlinie | `app.css:982`, `:1761` | Entfernen bzw. Hintergrundmarkierung | P3 | XS | bestätigt |
| UI-014 | Pflichtfeldsterne nur teilweise (157 `required` gegenüber 88 Sternen), keine Legende | Templates | Stern zentral per `label:has(:required)`; Legende im Formularfuß | P2 | S | Annahme (Zählung grob) |
| UI-015 | Begriffe uneinheitlich: Materialanforderung/Materialbedarf, Festschreibung/Freigabe, Arbeitserfassung/Zeiterfassung, „Rollen & Rechte“/Berechtigungen, netto/Netto | `admin-nav.php:54`, `layout/app.php:106`, diverse | Glossar in `ui-guidelines.md`, ein Begriff je Objekt und Status | P2 | S | bestätigt |
| UI-016 | Zahl-, Geld- und Stundenformat in ≥ 8 JS-Dateien und 2 PHP-Stellen eigenständig; Stunden teils `7:30 h`, teils dezimal | `calight.js:43/47`, `employees.js:12`, `daily-report-detail.js:39`, `offer-editor.js:67–72` u. a. | Eine Format-API; ein Stundenformat festlegen | P2 | M | bestätigt |
| UI-017 | Mitarbeiter, Stammdaten, Zeiterfassung und Einstellungen nutzen nicht `createListPage`; die Trefferzahl wird nur in 4 Listen angezeigt | `employees.js`, `master-data.js` | Umstellen; Trefferzahl zentral in `list-view.js` | P2 | M | bestätigt |
| UI-018 | Rechtsbündige Beträge und Mengen nicht zentral erzwungen; der Angebotseditor hat ein starres Raster > 1000 px | `app.css:982` | Klasse `.num` in `createListPage`; Editor bei 1280 px prüfen | P2 | S–M | Annahme |
| UI-019 | Kontakt-Kopierknöpfe doppelt implementiert (Partial und Detailseite) | `partials/contact-card.php:14`, `contacts/show.php:51` | Auf das Partial umstellen | P3 | XS | bestätigt |
| UI-020 | Kleine Bedienelemente (28 px) auch auf Touch-Geräten | `app.css:3364` (`pointer: coarse`) | Unter `pointer: coarse` alle `.button-small` und `.icon-button` ≥ 40 px | P2 | XS | Annahme |
| UI-021 | Detailseiten zeigen „… wird geladen …“ als `<h1>`; im Fehlerfall bleibt das stehen? | Abrechnung, Aufmaß, Bestellung, Rapport | Server-seitig Nummer vorbelegen oder `aria-busy` plus Fehlertitel | P3 | S | Annahme |
| UI-022 | Modale: Schließschutz zentral vorhanden; Fokusfalle, Fokusrückgabe und Scrollen bei 390 px Höhe ungeprüft | `modal.js:16` | In der Praxisabnahme prüfen | P2 | S | Annahme |
| UI-023 | Netto/Brutto: „brutto“ kommt nur 5× vor; Beträge in Listen und auf dem Dashboard sind nicht durchgängig als „netto“ gekennzeichnet | Templates/JS | Spaltenkopf „Netto“ und Hinweis an jeder Summe | P2 | S | bestätigt (Zählung) |

**Positiv:**
- Es gibt keine Inline-Styles in den Templates.
- Die Löschbestätigung läuft zentral.
- 13 Editoren haben `beforeunload`.
- Die gemeinsame Listenkomponente mit Tabellen- und Kartenwechsel wird in 13 Listen genutzt.
- Icon-Buttons haben `title` und `aria-label`.

**Besonders lohnend:** UI-002, UI-005, UI-001, UI-003, UI-015 (Glossar), UI-017 (Trefferzahl), UI-020.

---

## 8. Performance und technische Schulden

| ID | Modul | Istzustand | Fundstelle | Auswirkung | Lösung | Prio | Aufw. | Status |
|---|---|---|---|---|---|---|---|---|
| PERF-001 | Abrechnungsübersicht | Für jeden Kandidaten volle Berechnung (`orderFigures`, `OrderClosureCheck::commercial` mit eigenen Abfragen für offene Punkte, vorbereitete Abrechnungen, Entwürfe, Mengen); Filtern, Sortieren und Seitenbildung erst danach in PHP | `app/src/Application/BillingOverviewService.php:174–240`, `:95–102`; `OrderClosureCheck.php:184` | **Gemessen** 3,5 ms je Auftrag, 3,6 s bei 1000 Aufträgen (`BILLING_MEASUREMENT_CONCEPT.md`); ein kleiner Betrieb erreicht 1000 Aufträge erst nach Jahren | Stufe 1: Zähler je gruppierter Abfrage für alle Kandidaten vorab laden; Stufe 2: SQL-Vorfilter verschärfen; erst danach Vorberechnung | P1 | M | bestätigt (gemessen) |
| PERF-002 | Dashboard | `billingOverview->dashboard()` berechnet alle Kandidaten; zusätzlich lädt `orderData()` über `allPages()` bis zu 2000 Aufträge zum Summieren (bricht still ab) | `DashboardService.php:214`, `:872–886`; `BillingOverviewService.php:119–121` | Dashboard-Ladezeit ≈ Übersicht + X; Zahlen aus zwei Quellen | Summe und Anzahl einmalig aus der Abrechnungsübersicht bzw. per SQL; Abbruch bei 2000 entfernen | P1 | S–M | bestätigt (Code) |
| CODE-003 | Dashboard | „Abrechnung offen“ wird auf zwei Wegen mit unterschiedlicher Definition berechnet | wie PERF-002 | Sich widersprechende Zahlen | Eine Quelle (gehört zu UI-002) | P1 | S | bestätigt (Code) |
| PERF-003 | DB | Indizes für Hauptlisten vorhanden; die Suche nutzt `LIKE '%…%'` und Unterabfragen auf `contacts` | `BillingOverviewService.php:186` | unkritisch bei Betriebsgröße | – | P3 | – | bestätigt |
| PERF-004 | Angebotseditor | Serverseitige Neuberechnung mit vollständigem Angebot je Änderung (250 ms Entprellung) | `offer-editor.js:841–852` | Bei > 300 Positionen spürbar? | Mit großem Angebot messen; Architektur richtig | P2 | XS (Messung) | Annahme |
| PERF-005 | PDF | Synchrone Erzeugung in der Anfrage | `LetterheadPdf.php` | Große Gesamtaufmaße langsam? | In der Praxisabnahme messen | P2 | XS | Annahme |
| PERF-006 | SQLite | WAL, `busy_timeout` 5000, `BEGIN IMMEDIATE` | `ConnectionFactory.php:25–27` | Unter WAL blockieren lange Lesevorgänge keine Schreibvorgänge | optional `synchronous=NORMAL` | P3 | XS | bestätigt (positiv) |
| CODE-001 | Struktur | `BillingService.php` 5592 Zeilen, `app.css` 3869, `offer-editor.js` 2158 | – | Wartung schwer, aber kein Fehler | Aufteilung nach 1.0 | P3 | L | bestätigt |
| CODE-002 | Routing | Angebotsrouten als lange einzeilige Closures mit Fachlogik | `app/src/Application/Application.php:356–441` | Schwer prüfbar | `OfferController` nach 1.0 | P3 | M | bestätigt |
| CODE-004 | Image | Mess- und Musterskripte im Produktiv-Image | `app/bin/*.php` | harmlos (eigene Testdatenbank) | belassen, dokumentieren | P3 | XS | bestätigt |
| CODE-006 | Abrechnung | Ob `billing-detail.js` Summen selbst berechnet, ist ungeprüft | `app/public/assets/billing-detail.js` | Mögliche Abweichung Client/Server | Prüfen; nur Server-Werte anzeigen | P2 | S | Annahme |
| CODE-007 | Stil | Gemischte Formatierung (kompakte Einzeiler und eingerückter Code) | z. B. `app/src/Http/Session.php` | Lesbarkeit | Formatierer nach 1.0 | P3 | M | bestätigt |
| CODE-008 | Konfiguration | Standard-Session-Name `kalkulation_session` (Code) gegenüber `calight_session` (compose) | `app/config/app.php:12` | Verwirrung | angleichen | P3 | XS | bestätigt |

**Positiv:**
- Keine `var_dump`- oder `console.log`-Reste.
- Keine TODO- oder FIXME-Marker.
- Berechnung serverseitig als einzige Quelle im Angebotseditor.

---

## 9. Datenintegrität und historische Datengrundlagen

| ID | Istzustand | Fundstelle | Auswirkung | Lösung | Prio | Aufw. | Status |
|---|---|---|---|---|---|---|---|
| DATA-001 | `foreign_keys=ON`, WAL, `busy_timeout` | `ConnectionFactory.php:25–27` | – | – | – | – | bestätigt (positiv) |
| DATA-002 | `ON DELETE CASCADE` in 24 Migrationen (Unterobjekte von Berichten, Rapporten, Aufmaßen) | Migrationen | Löschen eines Elternbelegs nimmt Zeiten und Material mit | Prüfen, dass jeder Löschpfad im Dienst an „Entwurf“ gebunden ist; in DATA-004 abprüfen | P2 | S | Risiko |
| DATA-003 | Nummernkreise UNIQUE und über `BEGIN IMMEDIATE` | `NumberRangeRepository.php:20,50` | – | – | – | – | bestätigt (positiv) |
| **DATA-004** | Keine lesende Gesamtprüfung; `documents:verify` prüft nur Archivdateien; `integrity_check`/`foreign_key_check` nur in Migration und Bereinigung | `app/bin/console:257`, `SystemPurgeService.php:371` | Nach Update oder Wiederherstellung keine fachliche Prüfung | **`db:verify` (rein lesend)**: `integrity_check`, `foreign_key_check`, Summen Abrechnung↔Positionen, Zuordnungen, Festschreibungen, Archivbezüge, Listen-Cache der Angebote, verwaiste und fehlende Dateien, kaufmännisch abgeschlossene Aufträge mit offenen Vorbereitungen; Exit-Codes wie `documents:verify`; ersetzt 5.8.4 | **P1** | M | Vorschlag (Notwendigkeit bestätigt) |
| DATA-006 | Unveränderlichkeit abgegebener Dokumente per Trigger | `app/migrations/0083_document_integrity.sql:22–47` | – | – | – | – | bestätigt (positiv) |
| DATA-007 | Angebotsdatei und DB nicht atomar; bei fehlgeschlagener Wiederherstellung nur Protokolleintrag | `OfferService.php:158,217,220,272` | Seltene Inkonsistenz | Durch DATA-004 erkennen | P2 | S | Risiko |
| DATA-009 | Float nur in Layout, Sortierung und Minutenumrechnung | `TimeTrackingService.php:1119` | unkritisch | – | P3 | – | bestätigt |
| DATA-010 | Entwicklungsdaten (`database/`, `documents/`, `offers/`, `backups/`) im Projektordner | Repo-Wurzel | Verwechslungsgefahr beim Aufsetzen der Produktivinstanz | Produktivdaten ausschließlich in eigenem Volume außerhalb des Projekts | P2 | XS | bestätigt |

### Grundlagen für die spätere Nachkalkulation (DATA-008, P1)

Was sich später nicht rekonstruieren lässt, muss **ab dem ersten produktiven Auftrag** gespeichert werden.

| Datengrundlage | Heute gespeichert | Bewertung |
|---|---|---|
| Lohnkostensätze | `hourly_cost_rate_snapshot` an Zeitbuchungen und Bericht-/Rapportzeilen (`0021`, `0032`, `0037`) | gut; **aber nullable** → Zeiten ohne Kostensatz möglich (**DATA-008c, P1**: Satz bei Mitarbeitern verpflichtend bzw. Warnung SMALL-012 plus Prüfung in DATA-004) |
| Kalkulierte Kosten und Zeiten | in der angenommenen, unveränderlichen Angebotsrevision (Dokument) und in angenommenen Nachträgen | ausreichend, solange Revisionen unveränderlich bleiben (bestätigt); der Bezug hängt am Dokumentformat (**DATA-008b, P2**: optionaler Snapshot „kalk. Kosten / kalk. Stunden“ am Auftrag bei Annahme) |
| Materialeinkaufspreise (Stamm) | `cost_price` in den Stammdaten, Snapshot im Angebotsdokument | gut für das Soll |
| Tatsächliche Materialkosten | nur über Bestellungen und Lieferantenrechnungen mit Kostenverteilung (`0029`, `0030`) | **Lücke DATA-008a (P1, Entscheidung nötig):** Rapport- und Tagesbericht-Material ist Freitext ohne Artikel- und Preisbezug (`app/migrations/0025_work_reports.sql:78–86`). Lagermaterial ohne Bestellung erscheint in der Nachkalkulation nie. Entscheidung: (1) bewusst „Ist-Material nur aus Bestellungen“ dokumentieren **oder** (2) optional Artikelbezug und EK-Snapshot je Materialzeile ergänzen (additive Migration) |
| Tatsächliche Arbeitszeiten | zentrale Stundenbasis mit Auftragsbezug | gut |
| Mitarbeiterzuordnung | `order_employees` (`0048`) ohne Gültigkeitszeitraum; tatsächliche Zuordnung über Zeitbuchungen | ausreichend (Ist über Zeitbuchungen) |
| Nachträge / Mehrleistungen | `order_addenda.accepted_at`, Mengenmodell | gut |
| Erlöse und Erlöskorrekturen | Belege mit Snapshot (`0081`), Storno/Gutschrift/Ersatz, Ausbuchung | gut |
| Historische Firmen- und Kundendaten | in archivierten PDFs; bei Rapport, Aufmaß und Leistungsaufstellung erst beim Abruf (PDF-001) | Lücke → PDF-001 |

---

## 10. Sicherheit und Berechtigungen

**Bestehende Schutzmaßnahmen (bestätigt)**
- Zentrale `AuthorizationPolicy` mit deny-by-default für unbekannte Routen (`route.unregistered`), dazu ein Abgleichstest `RouteAuthorizationTest`.
- Rollen admin, office und technician. Der Monteur hat kein `offers.read`, `costs.read` oder `commercial.read` (`RolePermissions.php:38`). Danach folgt die Modulsperre (`Application.php:120–130`).
- Passwörter mit `password_hash`. Dummy-Hash gegen das Ausspähen von Benutzernamen (`Application.php:310`).
- Drosselung mit 5 Versuchen je Benutzer und 20 je IP in 15 Minuten. Vertrauenswürdige Proxys sind konfigurierbar.
- `session_regenerate_id` und ein neues CSRF-Token bei der Anmeldung. `session_version` beendet Sitzungen nach Deaktivierung oder Passwortwechsel.
- CSRF für Formulare und API (`hash_equals`).
- CSP `script-src 'self'; style-src 'self'`, `nosniff`, `X-Frame-Options DENY`. Downloads mit Sandbox-CSP (`FileResponse.php:19`).
- Uploads: MIME-Erkennung per `finfo`, Bildprüfung, Größenlimits (16/20 MB), Auslieferung als Anhang.
- Webroot `public/` getrennt von `/var/www/data`. Fehler werden nur protokolliert, Nutzer sehen eine allgemeine Meldung.
- CardDAV-Zugangsdaten verschlüsselt, Schlüsseldatei außerhalb von data, Verwaltung nur für Admins.

**Befunde**

| ID | Istzustand | Fundstelle | Lösung | Prio | Aufw. | Status |
|---|---|---|---|---|---|---|
| SEC-003 | `APP_SECURE_COOKIES` standardmäßig 0, kein HSTS | `compose.yml`, `app/src/Http/Session.php:18–24` | Produktivbetrieb nur über HTTPS-Proxy mit `APP_SECURE_COOKIES=1`; Warnung, wenn HTTPS erkannt wird, das Cookie aber nicht sicher ist | P1 | XS | bestätigt |
| SEC-004 | Keine bewusste Sitzungsdauer (PHP-Standard 1440 s), Sitzungen in `/tmp` des Containers | – | `session.gc_maxlifetime` (z. B. 10 h) und `session.save_path` auf das Datenvolume per ini | P1 | XS | Risiko |
| SEC-009 / OPS-003 | `display_errors` nicht ausdrücklich aus; kein `expose_php=Off` | `Dockerfile:12` | Produktions-ini: `display_errors=Off`, `log_errors=On`, `expose_php=Off`, opcache | P1 | XS | Annahme |
| SEC-002 | Altrolle `employee => ['*']` | `app/src/Security/RolePermissions.php:14` | Für 1.0 entfernen bzw. auf keine Rechte setzen (die Produktivinstanz hat keine Altsitzungen) | P2 | XS | **erledigt** (Gesamtbereinigung, Abschnitt 20): Rolle entfernt, Regressionstest in `UserManagementTest` |
| SEC-005 | Hinter einem Proxy ohne `APP_TRUSTED_PROXIES` teilen sich alle dieselbe IP → 20 Fehlversuche sperren alle | `LoginThrottle.php:25–27` | In die Betriebsanleitung aufnehmen | P2 | XS | bestätigt |
| SEC-001 | Datensatzrechte (fremde Auftrags-ID) nur stichprobenartig | `OrderVisibility` | → TEST-003 | P1 | S | Annahme |
| SEC-007 | Sicherheitsheader nur über `.htaccess` | `app/public/.htaccess` | Im Docker-Betrieb ausreichend; im Healthcheck mitprüfen | P3 | XS | bestätigt |
| SEC-011 | Kein Passwort-Reset per Konsole (nur Admin in der Oberfläche) | `app/bin/console` | `user:reset-password` für den Fall, dass der einzige Admin sein Passwort verliert | P2 | XS | bestätigt (Befehl fehlt) |
| SEC-012 | Datenschutz: keine Anonymisierung | → FUNC-009 | | P2 | M | bestätigt |

Es wurde **keine ausnutzbare Lücke** gefunden. Die Punkte betreffen die Produktionskonfiguration.

---

## 11. Installation und Produktionsbetrieb

| ID | Istzustand | Fundstelle | Lösung | Prio | Aufw. | Status |
|---|---|---|---|---|---|---|
| OPS-001 | Migrationen laufen nur manuell (`bin/console migrate`); offene Migrationen werden nicht erkannt (die `MaintenanceGate` deckt nur die Kontaktmigration ab) | `app/bin/console:30`, `app/src/Http/MaintenanceGate.php:20` | Beim Start prüfen, ob Migrationen offen sind, und dann eine Wartungsseite zeigen. Ausführen weiter bewusst per Befehl, vorher automatische Sicherung (BAK-002) | P1 | S | bestätigt |
| OPS-003 | Kein Healthcheck | `Dockerfile`, `compose.yml` | `/health` (DB lesbar, Verzeichnisse schreibbar, keine offenen Migrationen) und `HEALTHCHECK` | P1 | S | bestätigt |
| OPS-004 | Basis-Images grob gepinnt, kein Image-Tag, keine Git-Tags | `Dockerfile` (`php:8.4-apache`, `composer:2.11`) | Patch-Version pinnen, `image: calight:1.0.0`, Git-Tag `v1.0.0`, Label | P1 | XS | bestätigt |
| OPS-005 | Version nirgends sichtbar, kein CHANGELOG | – | `VERSION`-Datei, Anzeige von Version und letzter Migration unter Admin/System, `CHANGELOG.md` ab 1.0.0 | P1 | XS | bestätigt |
| OPS-006 | Kein `name:`/`container_name`; Volume und Projekt aus dem Verzeichnisnamen; Session-Name fest `calight_session`; README nennt den Container `kalkulationssoftware` | `compose.yml`, `docs/README.md:277` | Eigenes Verzeichnis, `name: calight-prod`, `.env.example` mit `CALIGHT_PORT`, `APP_SESSION_NAME`, `COMPOSE_PROJECT_NAME`; Anleitung „Zweitinstallation“. **Cookies trennen nicht nach Port**: Dev und Prod unter demselben Hostnamen würden sich ohne eigenen Session-Namen gegenseitig abmelden | P1 | S | Risiko |
| OPS-008 | `/backups/` steht weder in `.gitignore` noch in `.dockerignore` (Ordner liegt im Repo, gehört root) | `.gitignore`, `.dockerignore` | Aufnehmen | P1 | XS | bestätigt |
| OPS-009 | Erster Admin nur per Konsole (ok); keine Einrichtungscheckliste in der App; Dashboard-Einstieg für leere Installation vorhanden (5.8.2) | `app/bin/console:125` | Checkliste im Admin (Abschnitt 14) | P1 | M | bestätigt |
| OPS-010 | Migration einer leeren DB bis `0083` | `0057_contacts_switch.sql:25ff` | Auf OMV nachweisen (→ OPS-012) | P1 | XS | Annahme |
| OPS-011 | Upload-Grenze hinter einem Reverse Proxy (`client_max_body_size`) | – | Dokumentieren | P3 | XS | Vorschlag |
| OPS-013 | Kein Betriebshandbuch für 1.0 (Installation, HTTPS-Proxy, Sicherung, Update, Rückweg, Checkliste); README nennt Calight noch „nicht produktionsreif“ | `docs/README.md:9` | `docs/OPERATIONS.md` (eine Datei) und README zu RC1 anpassen | P1 | S | bestätigt |
| OPS-014 | Zeitzone Europe/Berlin und Jahreswechsel der Nummernkreise (Start am 1.1.) | – | In der Praxisabnahme prüfen (TZ im Image; Nummer im neuen Jahr) | P1 | XS | Annahme |

**Versteckte Abhängigkeiten zur Entwicklungsinstallation:**
- Es gibt keine festen Hostnamen und keine Produktivdaten im Code (Stichprobe).
- Risiken sind die gemeinsamen Namen in compose und Cookie (OPS-006) und die Datenordner im Projektverzeichnis (DATA-010, OPS-008).

---

## 12. Backup und Updates

**Was gesichert werden muss:**
- SQLite-Datenbank, konsistent per `VACUUM INTO`, nicht per Dateikopie unter WAL.
- `documents/` (Archiv und Anhänge), `offers/`, Logo und Vorlagen.
- Die Schlüsseldatei für Zugangsdaten. Ohne sie lassen sich die CardDAV-Zugangsdaten nicht mehr entschlüsseln. Sie muss getrennt und geschützt gesichert werden.
- `.env` bzw. die Compose-Konfiguration.

**Empfohlenes Verfahren (Docker Compose auf OMV):**
1. `backup:create` (BAK-001) erzeugt ein Verzeichnis mit Zeitstempel:
   - `db.sqlite` (VACUUM INTO und `integrity_check`)
   - `files.tar`
   - `manifest.json` mit Version, letzter Migration, SHA-256 je Datei und Anzahl der Datensätze
2. Ein OMV-Cron-Job ruft das nachts auf (`docker compose exec -u www-data …`), hält 14 Tage, 8 Wochen und 12 Monate vor und kopiert extern (USB/NAS/rsync).
3. `backup:verify <pfad>` prüft die Prüfsummen und öffnet die DB lesend.
4. **Wiederherstellung** in eine *neue* leere Instanz:
   - Volume befüllen, `migrate` (nur falls die Version neuer ist), `db:verify`, `documents:verify`.
   - Dokumentiert und einmal praktisch geprüft (Praxisabnahme Schritt 8).

**Updates:**
1. Neues Image mit Tag bauen. Das alte Image bleibt erhalten.
2. Die automatische Sicherung vor `migrate` läuft (BAK-002).
3. `docker compose up -d`. Die Wartungsseite erscheint bei offenen Migrationen (OPS-001).
4. `migrate`, `db:verify` und Healthcheck ausführen.
5. **Rückweg**: Es gibt keine Down-Migrationen, und das ist richtig so. Zurück heißt also „altes Image-Tag plus Sicherung von Schritt 2“. Deshalb ist die Sicherung vor jeder Migration Pflicht.

**Schutz vor Überschreiben:** Die Produktivinstanz liegt in einem eigenen Verzeichnis mit eigenem Projektnamen und benanntem Volume `calight-prod-data`. Kein Bind-Mount in den Entwicklungsordner.

**Releaseprozess:**
- Version in `VERSION`, `CHANGELOG.md` und Git-Tag `v1.0.0-rc1`, `v1.0.0` (es gibt bislang keine Tags).
- Anzeige der Version im Admin-Bereich.

| ID | Befund | Prio | Aufw. | Status |
|---|---|---|---|---|
| BAK-001 | Gesamtsicherung und Wiederherstellung fehlen (siehe P0) | P0 | M | umgesetzt in 5.9.5a (`backup:create/list/verify/restore`, [backup.md](backup.md)); auf OMV geprüft (552 Tests, Sicherung erstellt und geprüft); Wiederherstellungsprobe offen |
| BAK-002 | Keine Sicherung vor `migrate`, Rückweg nur für die Kontaktmigration beschrieben | P1 | S | bestätigt |
| BAK-003 | README-Update-Abschnitte phasenbezogen (4.1/4.2) | P2 | S | bestätigt |
| BAK-004 | `documents:verify` und `db:verify` als Teil von Sicherungs- und Wiederherstellungsprüfung | P2 | XS | Vorschlag |
| BAK-005 | Schlüsseldatei der Zugangsdaten nicht als eigener Sicherungsbestandteil beschrieben | P1 | XS | beschrieben in [backup.md](backup.md) Abschnitt 7; Wiederherstellung prüft den Fingerabdruck |

---

## 13. Testabdeckung

**Bestand:**
- 91 PHP-Testdateien (Unit/Integration), etwa 527 Testmethoden, eigener Runner `app/tests/run.php`.
- 19 JS-Testdateien.
- Es gibt Tests für Rechte (`RouteAuthorizationTest`, `PermissionsAndLocksTest`, `OrderVisibilityTest`), Abrechnung, Dashboard, Dokumentintegrität und Kontaktmigration.
- Alle Testdaten sind eigene Testdaten.

| ID | Lücke | Prio | Aufw. | Status |
|---|---|---|---|---|
| TEST-001 | Suite seit 5.5.5 nicht auf OMV gelaufen (P0, Abschnitt 4) | P0 | M | bestätigt |
| TEST-002 | Kein Test „leere DB → alle Migrationen → `user:create` → Anmeldung“; kein Test „Sicherung → Wiederherstellung → Prüfung“; kein Upgrade-Test zwischen Releases | P1 | S | bestätigt (fehlt) |
| TEST-003 | Kein tabellengetriebener Test über **alle** Routen × Rollen inkl. fremder Datensatz-IDs | P1 | M | bestätigt (fehlt) |
| TEST-004 | Kein Regressionstest für FUNC-002 (Angebotsstatus mit Auftrag), FUNC-021 (Verwerfen/Reaktivieren, Revisionssonderfall) und PDF-001 (Archivstand nach Stammdatenänderung) | P1 | S | bestätigt |
| TEST-005 | `MeasurementPractice.php` ist kein `*Test`, läuft vermutlich nicht automatisch | P3 | XS | Annahme |
| TEST-006 | Ob Tests teilweise nur die Implementierung spiegeln (z. B. Fingerabdruck-Vergleiche), ist ungeprüft; die Praxisfälle mit festen Erwartungsbeträgen sind dagegen gut | P3 | S | Annahme |
| TEST-007 | Laufzeitmessung mit Dashboard (`billing-performance-check.php --synthetic`) auf OMV ausstehend | P1 | XS | erledigt (5.9.3 auf OMV gemessen) |

---

## 14. Empfohlene Praxisabnahme (vor 1.0.0, auf OMV)

Durchführung in einem **zweiten Container mit leerem Volume** und dem Tag `1.0.0-rc1`. Jede Zeile wird abgehakt und Abweichungen werden als Befund notiert.

1. **Installation**
   - Eigenes Verzeichnis, `name:`, Port und `APP_SESSION_NAME`.
   - `build` → `up` → `migrate` (als www-data) bis zur letzten Migration.
   - `storage:check` grün, `user:create`, Anmeldung, Healthcheck grün.
2. **Trennung**
   - Entwicklung und RC1 parallel im selben Browser öffnen.
   - Gegenseitige Abmeldung ausschließen. Volumes sind getrennt (`docker volume ls`).
3. **Ersteinrichtung nach Checkliste** (Abschnitt 14a): Zeit stoppen und Unklarheiten notieren.
4. **Angebotsauftrag mit realistischen Daten**
   - Kunde und Objekt anlegen, Angebot mit 30+ Positionen und Langtexten erstellen, eine Revision anlegen, abgeben.
   - PDF in Klassisch und Kompakt erzeugen, daraus den Auftrag anlegen.
   - Nachtrag, Aufmaß mit Mehr- und Minderleistung, Abschlagsrechnung, Teilabrechnung.
   - Leistungsaufstellung, externe Rechnung erfassen, Schlussabrechnung, kaufmännischer Abschluss.
   - Die Beträge von Hand nachrechnen.
5. **Regieauftrag**
   - Monteur mobil über HTTPS: Zeit erfassen, Tagesbericht mit Foto, Rapport.
   - Kundenbestätigung, Büro-Freigabe, Abrechnung, Rechnung, Abschluss.
6. **Beschaffung**: Materialbedarf → Bestellung → Lieferung → Lieferantenrechnung → Kostenverteilung.
7. **Korrekturen**
   - Angebot ablehnen und wieder aufnehmen.
   - Abrechnungsentwurf verwerfen, Aufmaß korrigieren, Rechnung stornieren und ersetzen.
   - Nachträglich zuordnen, Zusatzleistung nach Schlussrechnung (Ablauf FUNC-012).
8. **Sicherung und Wiederherstellung**
   - `backup:create`, dann in eine **dritte**, leere Instanz zurückspielen.
   - `db:verify` und `documents:verify` grün, Stichprobe der PDFs öffnen.
9. **Dokumentstand**: Nach dem Festschreiben eines Aufmaßes Briefkopf und Kundenanschrift ändern. Das archivierte PDF bleibt unverändert (PDF-001).
10. **Rechte**: Als Monteur keine Preise, Kosten oder Büroaktionen, auch nicht per direkter URL oder API mit fremder Auftrags-ID. Büro gegen Admin abgrenzen.
11. **Update-Probe**: rc1 → rc2 mit automatischer Sicherung, Migration und Rückweg auf rc1.
12. **Betrieb**
    - Container und OMV neu starten (`restart: unless-stopped`).
    - `docker logs` ohne Warnungen, Sitzung bleibt erhalten (SEC-004).
    - Funkloch simulieren (FUNC-019).
13. **Darstellung**: Dashboard, Auftrag, Abrechnungsübersicht, Angebotseditor, Zeiterfassung und mobile Ansichten bei 1920, 1440, 1280, 768 und 390 px. Modale per Tastatur bedienen.
14. **Datum und Laufzeit**
    - Zeitzone und eine Nummer im neuen Jahr (Jahreswechsel) prüfen.
    - `billing-performance-check.php --synthetic` ausführen und Ergebnis festhalten.

### 14a. Ersteinrichtung (Weg bis zum ersten echten Auftrag)

Reihenfolge, die auch die Einrichtungscheckliste (OPS-009/SMALL-013) abbilden sollte:

1. Admin-Konto, danach eigenes Passwort und ggf. weitere Benutzer mit Rollen (Büro, Monteur).
2. Unternehmensdaten: Name, Anschrift, Kontakt, Steuernummer bzw. USt-IdNr., Bankverbindung, Logo.
3. PDF-Vorlage (Klassisch/Kompakt), Dateinamensmuster, Schlusstexte, Zahlungsbedingungen, AGB-Hinweis.
4. Nummernkreise mit gewünschten Startnummern (Angebot, Auftrag, Abrechnung, Aufmaß, Rapport, Rechnung, Bestellung).
5. Module aktivieren bzw. deaktivieren (`invoicing` ist standardmäßig aus und bleibt für den externen Rechnungsweg aus).
6. Einheiten, Kategorien, Lohngruppen und Kostensätze, Kostenstellen.
7. Mitarbeiter mit **Kostensatz** (sonst Zeiten ohne Kosten, DATA-008c) und Zuordnung zu Benutzern.
8. Artikel- und Leistungsstamm (Kalkulationsgrundlagen).
9. Kontaktbuch bzw. CardDAV (optional).

**Bewertung:** Alle Einstellungen sind vorhanden, aber über mehrere Admin-Seiten verteilt, und es gibt keinen Fortschrittshinweis. Eine **schlanke Checkliste mit Status je Punkt** (vorhanden/fehlt, mit Link) genügt; ein Assistent ist nicht nötig. **Keine Beispieldaten.**

---

## 15. Priorisierte Maßnahmenliste

### P0 – Release-Blocker

| ID | Maßnahme | Aufw. | Phase |
|---|---|---|---|
| TEST-001 | Vollständiger Testlauf, Migrationen `0077`–`0083`, Praxisfälle und PDF-Sichtung auf OMV | M | 5.9 |
| BAK-001 | `backup:create` / `backup:verify`, Wiederherstellungsanleitung, Cron-Beispiel | M | 5.9.5 |
| OPS-002 | Installationsanleitung mit `-u www-data` | XS | 5.9.5 |
| OPS-012 | Leere Probeinstallation als getrennte Instanz nachweisen | S | 5.9.5 / RC1 |

### P1 – vor 1.0.0

| ID | Maßnahme | Aufw. | Phase |
|---|---|---|---|
| FUNC-002 | Angebotsrücknahme bei bestehendem Auftrag sperren | S | 5.9.1 |
| FUNC-021 | Angebotsentwürfe verwerfen und reaktivieren (gemeinsame Statuslogik mit FUNC-002) | M | 5.9.1 |
| FUNC-003 | Löschen von Aufträgen ohne Folgedaten | S–M | 5.9.1 |
| UI-002 / CODE-003 | Begriffe der Abrechnungs-KPIs und eine einzige Datenquelle | S | 5.9.1 |
| SMALL-012 | Hinweis bei fehlendem Kostensatz bzw. fehlenden Stammdaten | S | 5.9.1 |
| SMALL-013 / OPS-009 | Einrichtungscheckliste | M | 5.9.1 |
| PERF-001 | Abrechnungsübersicht: gebündelte Zähler-Abfragen | M | 5.9.3 |
| PERF-002 | Dashboard: Abrechnungszahlen einmal berechnen, `allPages` entfernen | S–M | 5.9.3 |
| PDF-001 | Archivierung beim Festschreiben (Rapport, Aufmaß, Leistungsaufstellung) | M | 5.9.4 |
| DATA-004 / FUNC-007 | `db:verify` (ersetzt 5.8.4) | M | 5.9.4 |
| DATA-008a/c | Entscheidung Ist-Material; Kostensatz verpflichtend bzw. geprüft | S–M | 5.9.4 |
| TEST-003 / FUNC-015 / SEC-001 | Routen × Rollen × fremde IDs | M | 5.9.4 |
| TEST-004 | Regressionstests FUNC-002, PDF-001 | S | 5.9.4 |
| SEC-003 / SEC-004 / SEC-009 | Produktions-ini: Cookie, Sitzungsdauer und -ort, Fehleranzeige | XS | 5.9.5 |
| OPS-001 | Erkennung offener Migrationen und Wartungsseite | S | 5.9.5 |
| OPS-003 | Healthcheck | S | 5.9.5 |
| OPS-004 / OPS-005 | Image-Tag, Git-Tag, VERSION, CHANGELOG, Versionsanzeige | XS | 5.9.5 |
| OPS-006 | Compose für Zweitinstanz, `.env.example` | S | 5.9.5 |
| OPS-008 | `/backups/` ignorieren | XS | 5.9.5 |
| OPS-013 | Betriebshandbuch und README auf 1.0 | S | 5.9.5 |
| OPS-014 | Zeitzone und Jahreswechsel prüfen | XS | RC1 |
| BAK-002 / BAK-005 | Sicherung vor `migrate`; Schlüsseldatei sichern | S | 5.9.5 |
| TEST-002 / TEST-007 | Installations-, Backup- und Update-Test; Laufzeitmessung | S | 5.9.5 |

### P2 (sinnvoll vor Veröffentlichung, gebündelt)

| Gruppe | Befunde | Phase |
|---|---|---|
| Funktion | FUNC-004, FUNC-006, FUNC-009, FUNC-011, FUNC-012, FUNC-013, FUNC-016, FUNC-017, FUNC-019, FUNC-020 | 5.9.1 |
| Komfort | SMALL-001, SMALL-002, SMALL-005, SMALL-007, SMALL-008, SMALL-010, SMALL-011 | 5.9.1 |
| UI | UI-001, UI-003, UI-005, UI-006, UI-008, UI-010, UI-011 (Start), UI-012, UI-014, UI-015, UI-016, UI-017, UI-018, UI-020, UI-022, UI-023 | 5.9.2 |
| Performance und Code | PERF-004, PERF-005, CODE-006 | 5.9.3 |
| Daten | DATA-002, DATA-007, DATA-008b, DATA-010 | 5.9.4 |
| Sicherheit | SEC-002, SEC-005, SEC-011 | 5.9.4 |
| Betrieb | BAK-003, BAK-004 | 5.9.5 |

### P3 – nach 1.0.0

FUNC-005, FUNC-010 (Kontakt zwischen CardDAV-Büchern verschieben), FUNC-018 (XS, kann mitlaufen), UI-004, UI-007, UI-013, UI-019, UI-021, PERF-003, PERF-006, CODE-001, CODE-002, CODE-004, CODE-007, CODE-008, DATA-009, SEC-007, OPS-011, TEST-005, TEST-006, SMALL-003, SMALL-004, SMALL-006, SMALL-009, SMALL-014, SMALL-015, DOC-001 (README im Repo-Wurzelverzeichnis), DOC-002 (Widerspruch im ROADMAP-Kopf, wird mit dieser Anpassung behoben).

### Quick Wins (hoher Nutzen, Aufwand XS–S)

| ID | Maßnahme |
|---|---|
| OPS-002 | `-u www-data` in der Anleitung |
| OPS-008 | `/backups/` ignorieren |
| SEC-003/004/009 | Produktions-ini (eine Datei) |
| OPS-004/005 | Version, Tags, CHANGELOG |
| FUNC-002 | Angebotsrücknahme sperren |
| UI-002 | KPI-Begriffe und Tooltips |
| UI-005 | Schnellaktionen vervollständigen |
| UI-003 | Doppelte Dashboard-Angaben entfernen |
| SMALL-001 | Angebot ↔ Auftrag verlinken |
| SMALL-011 | Kopier-Symbol an Belegnummern |
| UI-020 | Touch-Mindestgröße zentral |
| SEC-002 | Altrolle entfernen |
| FUNC-018 | Docblock korrigieren |

---

## 16. Empfohlene Reihenfolge der Umsetzung

1. **5.9: Bestandsprüfung auf OMV.** Zuerst laufen lassen, was schon existiert: vollständige Testsuite, Praxisfälle, PDF-Muster, Laufzeitmessung. Ergebnisse als Befunde nachtragen. Ohne diesen Schritt ist jede weitere Priorisierung unsicher.
2. **5.9.1: Funktionale Fehler und kleine Ergänzungen.** FUNC-002 zusammen mit FUNC-021 (Angebotsstatuslogik), FUNC-003, UI-002/CODE-003, SMALL-012, Einrichtungscheckliste, danach die Komfort-Quick-Wins.
3. **5.9.4: Datenintegrität und Berechtigungen** (vorgezogen vor UI und Performance, weil sie die Daten ab dem ersten Auftrag betreffen): PDF-001, `db:verify`, DATA-008, Rechte- und Regressionstests.
4. **5.9.3: Performance und technische Bereinigung.** PERF-001/002. Lohnt sich, weil das Dashboard die Startseite ist.
5. **5.9.2: UI/UX und Vereinheitlichung.** Dashboard-Feinschliff, Glossar, Listenkomponente, Touch, Pflichtfelder. Bewusst **nach** den funktionalen Änderungen, damit nicht doppelt gestaltet wird.
6. **5.9.5: Installation, Betrieb, Backup und Updates.** Kann parallel zu 3–5 laufen, muss aber vor RC1 fertig sein.
7. **1.0.0-RC1:** Praxisabnahme (Abschnitt 14) in getrennter Instanz, Befunde nur noch als Fehlerbehebung.
8. **1.0.0:** Tag, CHANGELOG, Image, leere Produktivinstallation, erste echte Daten. Danach gilt für Migrationen eine strenge Abwärtskompatibilität mit Sicherung vor jedem Update.

**Hinweis zur Unterteilung:**
- Die vorgeschlagene Struktur passt. Vorgeschlagen wird nur eine **Änderung der Reihenfolge**: 5.9.4 vor 5.9.2/5.9.3 und 5.9.5 parallel. Die Nummern bleiben, damit Verweise stabil sind.
- 5.8.3 (CSV-Export) wird nach 1.0.0 verschoben. 5.8.4 geht in 5.9.4 auf.

## 17. Zwischenaufgabe: Objects-Umstellung und Altlastenprüfung

**Status:** umgesetzt (Commits `66ae801`, StorageTest, `bef896b`). Auf OMV noch **nicht** geprüft: PHP-Tests, Migration und `db:verify` stehen aus. Lokal geprüft: PHP-Syntax, JS-Build, JS-Tests und Migration `0085` gegen SQLite-Kopien mit Testdaten.

### 17.1 Umgesetzt
- Migration `0085_objects_naming`:
  - Tabellen umbenannt: `objects`, `object_contacts`, `object_legacy_customers`, `order_object_history`;
  - Spalten umbenannt: `object_id`, `object_number`;
  - Indizes und Trigger neu angelegt; `attachment_links.target_type` `'project'` → `'object'`;
  - Nummernkreis `project` → `object`, `assigned_numbers` mitgezogen;
  - Einstellung `showProjectInfo` → `showObjectInfo`.
- Routen `/objects`, `/api/objects` und Berechtigungen `objects.*`. Die alten Routen `/projects` sind **ersatzlos entfallen**.
- Klassen, Templates, JS, CSS und Tests umbenannt. Die Dokument-Verweisliste heißt jetzt `links`, um eine Kollision mit dem Fachbegriff „Objekt“ zu vermeiden.
- Lesezuordnungen für unveränderliche Altdaten; gespeicherte Dateien werden nicht umgeschrieben:
  - `OfferNormalizer::withObjectId` (`projectId` → `objectId`);
  - `BillingService::statementSource` (`projectNumber`/`projectName` in Abrechnungs-Snapshots).

### 17.2 Verbleibende Treffer für „project“, jeweils begründet
| Fundstelle | Begründung |
|---|---|
| Objekttyp `'project'` („Projekt / Bauvorhaben“) in `ObjectService`, `ObjectRepository` und CHECK | Fachbegriff: Ein Objekt kann ein Bauprojekt sein |
| Rolle `'project_management'` (`ObjectContacts`) | Fachbegriff „Projektleitung“ |
| Migrationen `0001`–`0084`, Kommentare und alte Namen in `0085` | Historisch, bleiben unverändert |
| `OfferNormalizer`, `BillingService` | Lesezuordnung für archivierte Altdaten |
| `ObjectMigrationTest`, `ObjectNamingTest`, `ServiceStatementTest`, `FoundationTest` (Migrationsdateinamen) | Testen den Altbestand |
| `StorageTest` (…ProjectFolders) | Meint den Anwendungsordner |
| `composer.json`/`.lock`, Lucide-LICENSE, OFL-Fonts | Fremdtexte |
| `order_deletions.snapshot_json`, `number_range_history`, `system_purge_*` | Historische Protokolle, unveränderlich |
| `docs/SYSTEM_AUDIT.md`, CONTACTS_CONCEPT (entfernter Endpunkt), ROADMAP-Migrationshinweis, OPS-006 (`COMPOSE_PROJECT_NAME`) | Historisch bzw. Docker-Begriff |

### 17.3 Weitere Altlasten (nur bewertet, nicht geändert)
| Fund | Bewertung | Empfehlung |
|---|---|---|
| Rolle `employee` => `['*']` (SEC-002) | Echte Altlast, sicherheitsrelevant | Vor 1.0.0 entfernen bzw. migrieren (P0) |
| Ungenutzte Spalten: `daily_reports.labor_assigned_at` und `labor_assigned_by_user_id`, `order_billing_history.changed_at_estimated` und `source_status_history_id`, `offers.latest_revision` | Echte Altlast, harmlos | Nach Prüfung auf OMV per Tabellenumbau entfernen oder belassen |
| `objects`: `customer_id`, `contact_id`, `customer_name`, `site_address`; Status-CHECK enthält noch `draft`/`completed` | Altlast, durch Trigger leer gehalten | Bereinigung erst nach Abschluss der Kontaktmigration |
| Tabellen `customers`, `suppliers`, `customer_contacts` | Wird noch für die Kontaktmigration (`ContactMigrationService`, Konsolenbefehle, MaintenanceGate) benötigt | Nach 1.0.0 mit der Kontaktmigration abbauen |
| Nummernkreise `order_confirmation`, `supplement` (durch `change_order` abgelöst), `material_requirement`, `supplier` | Ungenutzt | Deaktivieren oder entfernen; Historie bleibt erhalten |
| Weiterleitungen `/customers…`, `/suppliers/{id}`, `/settings/employees`, `/settings/operations`; 410-Antworten der alten Kunden- und Lieferanten-APIs | Übergangsschicht; die Kundenrouten liegen fälschlich im `ObjectController` | Für 1.0.0 ersatzlos entfernen (wie `/projects`) |
| `ObjectLookupRepository` neben `ObjectRepository`; enthält zusätzlich `customers()` | Doppelung | Zusammenführen |
| SQL-Alias `p` für `objects` in `OrderRepository` | Kosmetisch | Bei Gelegenheit auf `o` umstellen |
| `offer-schema-v1.json` | Veraltet (siehe AGENTS) | Aktualisieren oder entfernen |
| Etwa 129 CSS-Klassen ohne direkten Treffer | Teilweise dynamisch zusammengesetzt (z. B. `dash-bar-h*`, `toast-*`, `work-status-*`) | Einzeln prüfen, bevor etwas gelöscht wird |
| Kompatibilitätszweige in `ContactMigrationService`, `BillingService`, `InvoiceService`, `DocumentSettingsService::OBSOLETE`, `OrderWorkRules` und beim alten gesperrten Preis im Angebot | Werden für unveränderliche Altdaten weiterhin benötigt | Belassen; erst nach dem Datenstand von 1.0.0 neu bewerten |

## 18. Umsetzungsstand 5.9.5a – Gesamtsicherung und Wiederherstellung (BAK-001)

**Status:** implementiert und auf OMV geprüft (29.12.2026):
- 552 Tests, 0 Fehler; Migrationsstand `0085_objects_naming`;
- `db:verify` und `documents:verify` fehlerfrei;
- Gesamtsicherung `calight-backup-20261229-134714-90be70` erstellt und separat mit `backup:verify` geprüft: 31 Dateien, 18 bestätigte Archivoriginale.

**Offen:** die praktische Wiederherstellungsprobe in einer getrennten Instanz nach [backup.md](backup.md) Abschnitt 9.

- **Bestandsaufnahme:**
  - Persistente Daten sind die SQLite-Datenbank (inkl. Logo, Einstellungen, Nummernkreise, verschlüsselte Zugangsdaten), `documents/` und `offers/`. Das nie genutzte `templates/` (`APP_TEMPLATES_PATH`) ist inzwischen entfallen; ältere Sicherungen mit leerem `templates`-Eintrag bleiben gültig.
  - Schlüsseldatei und Compose-Konfiguration liegen bewusst außerhalb und werden getrennt gesichert.
  - Migrationen laufen nur über `migrate`.
- **Befehle:** `backup:create [--keep] [--reason]`, `backup:list`, `backup:verify`, `backup:restore [--allow-missing-key]`; Exitcodes 0–5.
- **Konsistenz:**
  - Dateien werden zuerst ohne Sperre kopiert.
  - Danach kurze Schreibsperre für `VACUUM INTO` und den Abgleich der Dateien.
  - Erst nach bestandener Prüfung wird das Arbeitsverzeichnis `.partial-…` umbenannt.
  - Eine Dateisperre verhindert parallele Läufe; eine rekursive Sicherung ist ausgeschlossen.
- **Wiederherstellung:**
  - nur in leere Installationen, nach vollständiger Prüfung;
  - ältere Migrationsstände werden übernommen (danach `migrate`), neuere abgelehnt;
  - fehlender oder falscher Schlüssel führt zum Abbruch (bewusst übergehbar mit `--allow-missing-key`), Ersatzschlüssel werden nie erzeugt;
  - Übernahme über Arbeitsverzeichnisse, Freigabe zuletzt über die Datenbank, Rücknahme bei Fehlern;
  - abschließend Integritätsprüfung und `db:verify`.
- **Aufbewahrung:** nur mit `--keep`/`APP_BACKUP_KEEP`; ohne Konfiguration wird nie gelöscht.
- **Gemeinsame Bausteine:** `BackupFiles`, auch von `SystemPurgeBackup` verwendet; dessen Verhalten ist unverändert.
- **Vorbereitung BAK-002:** `FullBackup::create('vor-migration')`; die Anbindung an `migrate` folgt in 5.9.5c.

**Nachtrag Objects-Umstellung (OMV-Lauf nach `0085`, 544 Tests, 10 Fehler), behoben:**
- Die Kontaktübernahme läuft vor 0057 und damit vor 0085; sie verwendet wieder den historischen Tabellennamen `project_legacy_customers`.
- `ObjectMigrationTest` führt die Kontaktübernahme aus.
- Die Lesezuordnung `projectId` → `objectId` erhält die Reihenfolge der Schlüssel.
- **Neu sichtbar, bereits vorher vorhanden:** `/api/daily-reports/reference-data` lieferte Monteuren vollständige Auftragszeilen mit Summen. Monteure erhalten dort jetzt nur Ausführungsangaben (SEC, aufgedeckt durch `PermissionMatrixTest`).

**Verbleibende Risiken:**
- Während der kurzen Schreibsperre können Speichervorgänge länger als 5 Sekunden warten, dann erscheint „database is locked“. Deshalb nachts sichern.
- Die Wiederherstellung setzt eine noch nicht freigegebene Instanz voraus.
- Gestaffelte Aufbewahrung (Wochen, Monate) und externe Kopie leistet OMV (rsync/Rsnapshot), nicht Calight.
- Für die Schlüsseldatei ist der Betreiber verantwortlich.
- Die Anwendungsversion steht erst mit OPS-004/005 (`APP_VERSION`) im Manifest.

## 19. Zwischenschritt vor 5.9.5b – Produktionsvorlage und Migrationskonsolidierung

**Status:** umgesetzt, Stand 29.12.2026. Lokal geprüft: PHP-Syntax und der Schemavergleich mit isolierten SQLite-Datenbanken. Ausstehend auf OMV: PHP-Tests, `db:baseline-compare`, `db:adopt-baseline` an der Entwicklungsinstanz ([migrations.md](migrations.md) Abschnitt 6).

- **Produktion** ([production.md](production.md), `deploy/`):
  - versioniertes, lokal gebautes Image `calight:<Version>` (`APP_VERSION` aus dem Git-Tag);
  - Container `calight`, Port 85;
  - genau drei Einbindungen unter OMV `APPDATA/Calight`: Daten, Sicherungen, Schlüssel nur lesend (root:33, 0440); Compose unter `COMPOSE/Calight`;
  - kein Quellcode-Mount.
  - Das nie genutzte `APP_TEMPLATES_PATH` ist entfallen; alte Sicherungen mit leerem `templates`-Eintrag bleiben gültig.
- **Grundmigration** `0001_initial` ersetzt die Entwicklungsmigrationen 0001–0085 (Git-Tag `legacy-migrations-0085` = `f1efcb8`).
  - Schema identisch: 429 Objekte, Spalten, Fremdschlüssel, Triggerreihenfolge.
  - Startdaten identisch bis auf Installationszeitpunkte und zufällige IDs.
  - Nachweis per `db:baseline-compare`.
- **Übernahme** bestehender Entwicklungsdatenbanken per `db:adopt-baseline`:
  - Prüfung von Migrationsstand, exaktem Schema, Integrität und Startdaten;
  - Gesamtsicherung vorab;
  - Änderung ausschließlich an `schema_migrations`, Datenfingerabdruck in derselben Transaktion bestätigt.
  - `migrate` verweigert Entwicklungsstände.
  - Gesamtsicherungen mit vollständigem Entwicklungsstand bleiben wiederherstellbar.
- **Entfallen:**
  - Kontaktübernahme (`ContactMigrationService`, `contacts:migrate|status|backup`, `DatabaseBackup`, Sperrdatei);
  - die Update-Anleitungen 4.1/4.2;
  - ausschließlich historische Migrationstests. Ihre strukturellen Zusagen prüft `BaselineMigrationTest`.
- **OPS-012** (Neuinstallation einer leeren Datenbank) ist durch `BaselineMigrationTest::testFreshInstallationUsesOnlyTheBaselineWithAllStartData` abgedeckt.
- **Nebenbefund behoben:** `documents:verify --type=…` scheiterte an der Optionsprüfung der Konsole.
- **Vorschlag (nicht umgesetzt):** Die eingefrorenen Alttabellen (`customer_contacts`, `customer_addresses`) und die Altspalten in `customers`/`suppliers` sind Teil des Schemas und werden teils zur Laufzeit gelesen (`contact_migration_map`, `object_legacy_customers`). Eine Entfernung wäre eine eigene, destruktive Folgemigration und wird deshalb gesondert entschieden.

## 20. Technische Gesamtbereinigung vor 1.0.0

**Status:** umgesetzt, Stand 29.12.2026, nach der Migrationskonsolidierung.
- Lokal geprüft: PHP-Syntax aller geänderten Dateien, alle JS-Tests (`bun`), JS-Syntax aller Assets, `git diff --check`.
- Für die CSS-Bereinigung wurde maschinell nachgewiesen, dass keine verwendete Klasse entfallen ist. Eine Sichtprüfung im Browser gab es nicht.
- PHP-Tests stehen auf OMV aus.

**Methode:**
- maschinelle Referenzsuche über Anwendung, Templates, Konsole, Assets und Tests, einschließlich dynamisch zusammengesetzter CSS-Klassen, Router-Registrierungen und Aufrufe per String;
- jeder Kandidat einzeln nachgeprüft;
- entfernt wurde nur, was nachweislich nirgends verwendet wird.

| Kat. | Befund | Maßnahme |
|---|---|---|
| A | 16 PHP-Methoden ohne jeden Aufruf: `BillingService::hasPositionConsumption`, `CardDavContactWriter::blocker`, `LetterheadPdf::moveTo/ruleColor/wrap`, `PositionBillingState::hasAdjustment`, `SimplePdf::textCenter/fillRect/pageNumber/rect/jpegContained`, `BillingRepository::preparedCount`, `EmployeeRepository::findByUser`, `GeneratedDocumentRepository::forEntity`, `PositionBillingRepository::updateDraftLineTotal/shareQuantities` | entfernt |
| A | 45 ungenutzte `use`-Importe (Anwendung, Konsole, Tests) | entfernt |
| A | `app.css`: 66 Klassen ohne Verwendung, auch nicht dynamisch; 126 Regeln entfernt, 8 Selektorlisten gekürzt | entfernt |
| A | JS: `kindLine` (billings.js), `fragment` (system-purge.js) | entfernt |
| A | Kontaktübernahme 4.1, `contacts:*`-Übernahmebefehle, `DatabaseBackup`, historische Migrationstests | mit der Konsolidierung entfernt (Abschnitt 19) |
| B | SEC-002: Altrolle `employee` mit Vollzugriff | entfernt; Regressionstest: Alt- und unbekannte Rollen ohne Rechte |
| B | `LegacyContactMapping` wurde nur noch von Testhilfen genutzt | als `tests/Support/ContactFixtureMapping` verschoben, nicht mehr im Anwendungscode |
| B | `.gitignore` ohne `/backups/` (Entwicklungsinstanz bindet `backups/` im Projektordner ein) | ergänzt |
| B | README-Roadmap veraltet (5.1/5.2) | aktualisiert |
| C | API-Endpunkte ohne Aufrufer im Frontend: `GET /api/daily-reports/order/{id}/totals`, `POST /api/billings/from-services`, `GET /api/contacts/{id}/events` | erledigt: Routen entfernt (Abschnitt 21) |
| C | Alte Pfade mit Weiterleitung bzw. 410: frühere Kundenseiten, `/api/customers…`, Lieferanten-Schnellanlage, frühere Pfade von Betrieb und Mitarbeitern. Für eine leere Produktion ohne Lesezeichen entbehrlich | erledigt: entfernt, Partnerlinks bleiben (Abschnitt 21) |
| C | Redundante Indizes, jeweils durch einen UNIQUE-Index mit gleicher führender Spalte abgedeckt: `idx_service_components_template`, `idx_purchase_order_documents_order`, `idx_contact_remote_book` | erledigt: `0002_cleanup` (Abschnitt 21) |
| C | Ungenutzte Spalten: `daily_reports.labor_assigned_at/_by_user_id`, `offers.latest_revision`, `order_billing_history.source_status_history_id`, Laufprotokollspalten in `contact_migration_runs`, `contact_migration_map.source_table`; eingefrorene Alttabellen `customer_contacts`/`customer_addresses` und Altspalten in `customers`/`suppliers` | teilweise erledigt: `0002_cleanup`; Nachweise bewusst erhalten (Abschnitt 21) |
| C | Startdaten: `document_settings` enthält die wirkungslosen Schlüssel aus `DocumentSettingsService::OBSOLETE` (werden beim Speichern entfernt); Nummernkreis `object` mit Präfix `PR` (aus „Projekt“) | Präfix erledigt: `OB` über `0002_cleanup`; Dokumenteinstellungen unverändert (Abschnitt 21) |
| C | 13 `!important` in responsiven Überschreibungen (`app.css`, `mobile.css`) | nur mit Sichtprüfung aller Breiten ändern |
| C | CI (`.github/workflows/quality.yml`): ohne `gd`/`sodium`, ohne JS-Tests, `bin/console` nicht in der Syntaxprüfung | erledigt: Prüfskripte und CI (Abschnitt 21) |
| C | `BillingService` (rund 3.800 Zeilen) und `LetterheadPdf` sind sehr groß | nach 1.0.0 schrittweise teilen, keine Umstrukturierung vor dem Release |
| D | Eigene `esc`-Hilfen in `contacts.js`, `time-calendar.js`, `offer-editor.js` | bewusst DOM-frei und einzeln testbar |
| D | Lesekompatibilität: `projectId`/`projectNumber` in Angebotsdateien und Snapshots (`OfferNormalizer`, `BillingService`), Leselogik für `DocumentSettingsService::OBSOLETE`, Altbestand `legacy` des kaufmännischen Abschlusses, `invoiced`-Links | erhalten |
| D | Schutz auf mehreren Ebenen (Anwendung und Trigger), Startsperre `MaintenanceGate`, `error_log` bei nicht kritischen Folgefehlern | erhalten |
| D | Verweise auf Migrationsnummern 0001–0085 in Kommentaren und Konzepten | erhalten, beziehen sich auf Tag `legacy-migrations-0085` (AGENTS.md) |
| D | Wartungsskripte `bin/pdf-samples.php`, `bin/*-performance-*.php` | erhalten (Sichtprüfung, Messungen 5.9.3) |
| D | Getestete, aber nur von Tests aufgerufene Methoden (`TimeTrackingService::actualHoursForOrder`, `OrderWorkRules::closureItems`, `RolePermissions::forRole`, `BusinessRoleService::forPdo`) | erhalten; fachliche Prüfpunkte bzw. Testzugänge |

Es gab keine TODO-, FIXME-, HACK- oder XXX-Kommentare und keine Debug-Ausgaben. Ungenutzte Composer-Abhängigkeiten gibt es nicht (`brick/math`, `sabre/vobject` werden genutzt). Ungenutzte Icons oder Assets gibt es ebenfalls nicht.

**Umfang** gegenüber dem Stand nach der Konsolidierung (`02d08d5`):
- Anwendungscode (`src`, `public`, `templates`, `bin`): netto −367 Zeilen.
- Zusammen mit der Konsolidierung seit `dfa2b1d~1`: rund −4.200 Zeilen. Davon entfallen −2.540 auf die Migrationen; die 85 Dateien wurden durch eine Grundmigration mit 3.248 Zeilen ersetzt.

## 21. Abschließende technische Bereinigung vor 1.0.0

**Status:** umgesetzt, Stand 29.12.2026, nach der OMV-Abnahme der Konsolidierung:
- 430 Schemaobjekte identisch;
- Inhaltsfingerabdruck unverändert;
- 543 Tests ohne Fehler;
- `db:verify` ohne Befund;
- 18 von 18 Archivdokumenten bestätigt.

Die Grundmigration `0001_initial` ist eingefroren.

**Lokal geprüft:**
- PHP-Syntax aller geänderten Dateien;
- `sh tools/check-local.sh`: `git diff --check`, JS-Syntax, alle JS-Tests, Shell-Skripte, JSON;
- `0002_cleanup` mit sqlite3 3.55: neue Installation, Datenbestand der Datenbereinigungstests mit Zeilenvergleich aller Tabellen, Abbruchfälle.

**OMV-Abnahme (30.12.2026):**
- `bin/check.sh`: PHP 8.4.27, SQLite 3.46.1, alle Erweiterungen einschließlich `gd`/`sodium`, Syntax und Composer OK, alle 546 Tests ohne Fehler (nach dem Nachziehen zweier Tests, `3c19140`);
- Sicherung `vor-0002` (`calight-backup-20261229-193623-2b12b3`);
- `0002_cleanup` angewendet;
- `db:verify`: 0 Fehler, 0 Warnungen, Migrationsstand 2;
- `documents:verify`: 18 von 18 bestätigt;
- Sicherung `nach-0002` (`calight-backup-20261230-070414-da61c4`) erstellt und geprüft.

| Bereich | Maßnahme |
|---|---|
| API | Entfernt: `GET /api/daily-reports/order/{id}/totals`, `POST /api/billings/from-services`, `GET /api/contacts/{id}/events`. Erhalten bleiben die Methoden `DailyReportService::orderTotals`/`assertOrderReadable`, `BillingService::fromPositions` (genutzt von `from-selection`) und `ContactManagementService::events`. Der Ereignisverlauf wird weiter geschrieben. Nebenbei entfällt die protokollierte Ausnahme der `totals`-Route im `PermissionMatrixTest`. |
| Historische Routen | Entfernt: `/customers`, `/customers/{id}/edit`, vier `/api/customers…`-Schreibwege (410), drei `/api/master-data/suppliers…` (410), `POST /api/purchase-orders/suppliers` (410), `/settings/employees`, `/settings/operations`. Die Rechteregeln dazu sind gestrichen (Default-Deny). Erhalten: die aktiven Partnerlinks `/customers/{id}` und `/suppliers/{id}` (aus `calight.js`, Auftragsansicht, Dokumentverknüpfungen) sowie `/mobile`. PDFs enthalten keine Links und QR-Codes; Dokumentverknüpfungen werden beim Abruf berechnet. |
| Datenbank | `0002_cleanup` entfernt `customer_contacts`, `customer_addresses`, `objects.contact_id`, `daily_reports.labor_assigned_at/_by_user_id`, `offers.latest_revision` und drei redundante Indizes. `objects` und `daily_reports` werden neu gebaut; alle Trigger, Fremdschlüssel und übrigen Indizes bleiben erhalten. Bei unerwarteten Daten bricht die Migration vollständig ab (`calight_0002_…`). |
| Startsperre | `MaintenanceGate` prüft `0001_initial` in `schema_migrations` statt des Umschaltvermerks der Kontaktübernahme. Ein nicht übernommener Entwicklungsstand ist jetzt ebenfalls gesperrt. |
| Nummernkreis | Standardpräfix für Objekte `OB`, nur bei einem unberührten Nummernkreis ohne Objekte. Bestehende Präfixe und Nummern bleiben unverändert. |
| Datenbereinigung | Bereich „Kunden“ ohne die entfernten Alttabellen |
| Qualitätssicherung | `tools/check-local.sh` (Manjaro: Git, JavaScript mit `bun`) und `app/bin/check.sh` (OMV-Container: Erweiterungen einschließlich `gd`/`sodium`, PHP-Syntax einschließlich `bin/console`, Composer, PHP-Tests). Die CI führt beide aus und prüft zusätzlich Compose und das Image ([quality.md](quality.md)). |
| Tests | `BaselineMigrationTest`:<br>- Neuinstallation über 0001 und 0002;<br>- Übernahme mit anschließendem 0002 ohne Datenänderung;<br>- Daten, Fremdschlüssel und Trigger nach 0002;<br>- vollständiger Abbruch je Altstruktur;<br>- Objektpräfix in fünf Ausgangslagen;<br>- Folgemigration 0099 nach beiden Wegen;<br>- Startsperre.<br><br>`BackupTest`:<br>- Sicherung vor 0002 wird wiederhergestellt und nachmigriert, danach erneut gesichert und geprüft;<br>- Sicherung nach 0002 wird von einem älteren Stand abgelehnt;<br>- Entwicklungssicherung (Stand 0085): Startsperre, Übernahme, dann 0002.<br><br>Routen-, Rechte- und Nummernkreistests sind angepasst. |

**Bewusst erhalten (begründet in [migrations.md](migrations.md) Abschnitt 8):**
- `contact_migration_runs` und `contact_migration_map`: historische Nachweise mit Daten; die Zuordnung schützt übernommene Kontakte vor dem Löschen;
- die eingefrorenen Stammdatenspalten in `customers`/`suppliers`: Originalwerte, deren Erhalt an anderer Stelle sich nicht verlustfrei nachweisen lässt;
- `customers.customer_type` und `copied_from_id`: Entfernen nur über einen Neubau von `customers`, ohne fachlichen Gewinn;
- `order_billing_history.source_status_history_id`, `object_legacy_customers` und die Kennzeichnungen des Altbestands;
- in `document_settings` die wirkungslosen Altschlüssel (Startdaten der eingefrorenen Grundmigration; werden beim Speichern entfernt).

**Verbleibende technische Altlasten:**

| Kat. | Befund | Empfehlung |
|---|---|---|
| ~~C~~ erledigt (5.9.5b, Abschnitt 22) | `deploy/build.sh` setzte Git (sauberer Stand, Tag) **und** Docker auf derselben Maschine voraus. Auf Manjaro gibt es kein Docker, auf OMV kein Git. | Vor dem ersten Produktions-Build lösen (5.9.5b), z. B. Tag und Prüfung auf Manjaro, Build auf OMV aus einem exportierten Stand (`git archive`). Ein Vorschlag folgt mit der Releaseplanung. |
| C | Die Abschnitte 6 und 7 in [migrations.md](migrations.md) nennen Git-Befehle auf OMV. Der Ablauf ist abgeschlossen und bleibt als Nachweis stehen. | Bei der nächsten Überarbeitung kennzeichnen |
| C | JS-Tests laufen nur mit `bun`. Unter Node sind sie nicht geprüft. | belassen; `bun` ist das Werkzeug auf Manjaro und in der CI |
| D | `customers`/`suppliers`-Altspalten, Übernahmetabellen | siehe oben |
| — | Aufteilung von `BillingService` und `LetterheadPdf`, `!important`- und weitere CSS-Umbauten | bewusst nach 1.0.0 |

## 22. Umsetzungsstand 5.9.5b – Produktionsumgebung und Docker-Infrastruktur (Stand 30.12.2026, auf OMV abgenommen)

Featurefreeze: keine neuen fachlichen Funktionen. Laufende Container, Verzeichnisse und Daten wurden nicht verändert; die Umstellung der Entwicklungsinstanz führt der Betreiber nach [dev-migration.md](dev-migration.md) aus.

| Befund | Umsetzung |
|---|---|
| OPS-001 | `MaintenanceGate` sperrt zusätzlich bei ausstehenden Migrationsdateien (`Migrator::pending()`, ohne Schreibzugriff); `index.php` übergibt das Migrationsverzeichnis. Test `HealthCheckTest`. |
| OPS-003 | `GET /health` vor Sitzung und Startsperre: Datenbank, Migrationen, Datenverzeichnisse; Antwort nur Prüfnamen und ok/Fehler (200/503). Docker-`HEALTHCHECK` per HTTP als www-data (keine root-eigenen SQLite-Dateien). |
| SEC-004 | Sitzungen unter `/var/www/data/sessions`, Leerlauf bewusst 10 h, `use_strict_mode`, nur Cookies; getrennte Sitzungsnamen `calight_dev`/`calight_prod`/`calight_restore`. |
| SEC-009 | `display_errors` aus, Fehlerprotokoll nach `docker logs`, `expose_php` aus, Apache `ServerTokens Prod`/`ServerSignature Off`, OPcache. |
| SEC-003 | `APP_SECURE_COOKIES` bleibt bis HTTPS 0; Grenzen von HTTP, kein HSTS und Weg zu Caddy dokumentiert ([production.md](production.md) Abschnitte 8–9). Offen bis Caddy. |
| OPS-004 | Basisimages `php:8.4.27-apache`, `composer:2.11` festgelegt; OCI-Labels Version/Revision/Erstellt; kein `latest`; Release-Images werden nie überschrieben. |
| OPS-005 | `APP_VERSION` aus dem Release-Export gesetzt. Versionsanzeige in der Oberfläche und CHANGELOG weiterhin offen. |
| OPS-006 | Compose-Projekte `calight-dev`, `calight`, `calight-restore` mit festen Container- und Sitzungsnamen, `.env`-Beispiele ohne systemeigene Pfade (UUID aus `prod.env.example` entfernt). |
| OPS-011 | Upload-Grenze für den späteren Proxy dokumentiert. |
| OPS-013 | [production.md](production.md) neu (Release-Build, Ersteinrichtung, Betrieb, Update, Rückweg, Netz), [dev-migration.md](dev-migration.md), [backup.md](backup.md) Abschnitt 9 auf `calight-restore`. |
| OPS-014 | `TZ=Europe/Berlin` und `date.timezone` im Image (tzdata); Jahreswechsel weiter in der Praxisabnahme. |
| Release-Build | `deploy/export-release.sh` (Manjaro, `git archive` eines exakten Tags/Commits, `RELEASE`, `SHA256SUMS`, Arbeitskopie unberührt) und `deploy/build-image.sh` (OMV, ohne Git, prüft Prüfsummen, verweigert vorhandene Tags; `--dev` für `calight:dev`) ersetzen `deploy/build.sh`. |
| Leere Installation | Pflicht-Mounts mit `create_host_path: false` und Prüfung im Entrypoint: fehlende Hostverzeichnisse verhindern den Start statt einer stillen leeren Installation. Keine automatische Migration. |

**Offen nach 5.9.5b:** OMV-Prüfung (Tests, Image-Bau, Umstellung `calight-dev`, Ersteinrichtung `calight`, Wiederherstellungsprobe), HTTPS über Caddy, Versionsanzeige und CHANGELOG (OPS-005), zweite Sicherungskopie.

**Nachprüfung vor der Umstellung (30.12.2026):**
- Lokale PHP-Testsuite (PHP 8.5.13, SQLite 3.55, mit `sodium`): 548 Tests, 0 Fehler; `php -l` ohne Befund; keine Deprecation-Meldungen. Ohne `sodium` scheiterten zuvor 21 CardDAV-/Schlüsseltests umgebungsbedingt.
- `build-image.sh`: exakter Abgleich von Dateiliste und `SHA256SUMS` statt Teilzeichenkettensuche (`app/example` neben `app/example.php` wurde zuvor akzeptiert), Ablehnung symbolischer Links, Sonderdateien, Doppel- und `..`-Einträge sowie weiterer `SHA256SUMS`; Regressionstest `tools/test-build-image.sh`.
- `calight-restore`: internes Netz ohne Weg nach außen, Zugang nur über Weiterleiter auf `127.0.0.1:8095`; optionaler Secrets-Mount mit `create_host_path: false` und Pflicht-Mount-Variante.
- `.dockerignore` als Positivliste (`Dockerfile`, `docker/`, `app/`).
- PHP-8.4-Kompatibilität: keine erst ab 8.5 verfügbaren Sprachmittel; `Pdo\Sqlite::setAuthorizer` nur hinter `method_exists` im Messskript.
- `composer.json`: `ext-sodium`, `ext-gd` in `require-dev` und `suggest` (Betrieb optional); `composer check-platform-reqs` hatte `sodium` zuvor nicht beanstandet, weil es nirgends deklariert war.

**OMV-Prüfung des Images `calight:dev` (30.12.2026):**
- Build ohne Git auf OMV erfolgreich (Kontext rund 90 kB). Zwei Fehler beim ersten Bau behoben: fehlendes `unzip` sowie der Ladetest im Dockerfile (Shell-Quoting).
- `bin/check.sh` im Image (`--network none`, www-data): PHP 8.4.27, SQLite 3.46.1, alle Erweiterungen, 548 Tests, 0 Fehler. Der Test für gleichzeitige erste Verbindungen kam erst danach dazu; lokal laufen 549 Tests.
- Eigenständiger Start ohne Quellcode-Mount: `/health` liefert vor `migrate` 503 als JSON und danach 200; Login 200; der Status wechselt auf „healthy“; Pflicht-Mount-Prüfung mit Exitcode 64; `apache2ctl -t` ohne Warnung.
- Befund und Korrektur: Gleichzeitige erste Zugriffe auf eine neue Datenbank (Healthcheck und Anfrage) scheiterten mit „database is locked“; die WAL-Umschaltung wird jetzt kurz wiederholt (`ConnectionFactory`, Test in `HealthCheckTest`).
- Offen: Umstellung auf `calight-dev`, Ersteinrichtung `calight`, Wiederherstellungsprobe.

**Sitzungswarnungen im Testlauf (30.12.2026):**
- Ursache: `PermissionMatrixTest` meldet einen deaktivierten Benutzer mit gesetztem `$_SESSION`, aber ohne gestartete Sitzung ab; unter der CLI ist die Ausgabe bereits gesendet. `Session::logout()` setzte dann ein Löschcookie (Warnung „headers already sent“) und zerstörte eine nie gestartete Sitzung.
- Korrektur: `logout()` leert immer die Daten. Sitzung und Cookie werden nur bei aktiver Sitzung zerstört bzw. gelöscht; das Löschcookie wird nur gesetzt, solange die Header noch nicht gesendet sind. Bei HTTP-Anfragen ist die Sitzung stets aktiv (Verhalten unverändert). Das Löschcookie trägt jetzt auch `SameSite`. Keine Unterdrückung von Warnungen, keine Änderung an Sitzungsdauer, Cookie-Attributen oder Strict Mode.
- Tests: `SecurityTest::testLogoutWithoutActiveSessionOnlyClearsDataWithoutWarnings` und `testLogoutDestroysAnActiveSessionOnTheServer` (eigener Prozess, Sitzungsdatei wird gelöscht).
- Der Testläufer wertet unerwartete PHP-Meldungen jetzt als Fehlschlag; dabei kam außer diesem Befund keine weitere Meldung zutage.
- Abnahmestand lokal (PHP 8.5.13): 551 Tests, 0 Fehler, ohne PHP-Warnungen im Protokoll. Container-Lauf auf OMV mit 551 Tests ausstehend.

**Umstellung der Entwicklungsinstanz auf `calight-dev` abgenommen (30.12.2026):** Compose-Projekt `calight-dev` über die OMV-Compose-Oberfläche, Image `calight:dev`, Port 8085, Ordner `APPDATA/calight-dev`. `db:verify`: 0 Fehler, 0 Warnungen, 0 Hinweise (95 Fremdschlüssel, Migrationsstand 2); `documents:verify`: 18 von 18 bestätigt; `secrets:status`: Schlüssel ok (unveränderter Fingerabdruck der Entwicklungsinstanz); Container „healthy“. Offen: Ersteinrichtung `calight` (Produktion), Wiederherstellungsprobe `calight-restore`, Container-Testlauf mit 551 Tests.

**Wiederherstellungsprobe `calight-restore` auf OMV abgenommen (30.12.2026):**
- Compose-Projekt über die OMV-Oberfläche; Sicherung `calight-backup-20261230-073356-d2406a` (Migrationsstand `0002_cleanup`), `backup:verify` erfolgreich.
- `backup:restore` in leere Installation: Exitcode 0, Datenbank und 31 Dateien. `db:verify` 0/0/0, `documents:verify` 18/18, `secrets:status` ok mit identischem Fingerabdruck, `storage:check` alle Verzeichnisse beschreibbar.
- Gegenprobe: erneute Wiederherstellung mit Exitcode 5 abgelehnt, Bestand danach unverändert fehlerfrei.
- Container „healthy“; internes Netz bestätigt (`Internal=true`); Weiterleiter auf `127.0.0.1:8095` und SSH-Tunnel vom Arbeitsplatz funktionsfähig; Anmeldung und Übersicht mit wiederhergestellten Daten im Browser.
- Damit ist BAK-001 einschließlich Wiederherstellungsprobe abgeschlossen.
- Nachbereitung umgesetzt: `secrets:status` brach bei noch leerer Datenbank mit „no such table: operational_settings“ ab. Jetzt prüft der Befehl dort nur die Schlüsseldatei, gibt einen Hinweis aus und schreibt nichts in die Datenbank (Test `SecretsStatusTest`). [backup.md](backup.md) Abschnitt 9 beschreibt den SSH-Tunnel vom Arbeitsplatz und die nötige TCP-Weiterleitung auf OMV.
- Der alte Container `kalkulationssoftware` ist entfernt; `calight-dev` läuft.
- Offen in 5.9.5b: Container-Testlauf mit dem aktuellen Stand, Prüfung bestehender geplanter OMV-Aufgaben. Die Produktionsinstanz `calight` wird bewusst noch nicht eingerichtet.

**Phase 5.9.5b abgenommen (30.12.2026):** `bin/check.sh` in `calight-dev` (PHP 8.4.27, SQLite 3.46.1) vollständig ohne Befund, 552 Tests, 0 Fehler (einschließlich `SecretsStatusTest`). Keine geplanten Aufgaben mit altem oder neuem Containernamen in `/etc/cron.d/`, `/etc/crontab` und `/var/spool/cron/`. Damit sind OPS-001, OPS-003, OPS-004 (ohne Release-Tag), OPS-006, OPS-011 (dokumentiert), OPS-013, SEC-004 und SEC-009 erledigt; SEC-003 bleibt bis HTTPS offen.

## 23. Umsetzungsstand 5.9.5c – Updateprozess, Versionierung, Zeitzonen (Stand 30.12.2026, auf OMV abgenommen)

**BAK-002 – Sicherung vor Migrationen** (`MigrationUpdate`, `bin/console migrate`):
- Nur bei bestehender Installation (`0001_initial` angewendet) **und** offenen Migrationen wird zuerst eine Gesamtsicherung mit Anlass `vor-migration` erstellt; neue Installationen und Läufe ohne offene Migration sichern nicht.
- Schlägt die Sicherung fehl, wird nicht migriert. Eine Dateisperre verhindert parallele `migrate`-Läufe (Exitcode 4); die Sicherung selbst nutzt Sicherungs- und Schreibsperre.
- Updatesicherungen (Anlass `vor-…`) sind von `--keep` ausgenommen, bis `backup:release` sie freigibt (Markierung `<Name>.released`, Sicherung unverändert).
- Tests: `MigrationUpdateTest` (neue/aktuelle Installation ohne Sicherung, Sicherung vor Migration, Abbruch bei fehlgeschlagener Sicherung und paralleler Sperre, fehlerhafte Migration mit Rücksicherung in eine neue Installation und identischen Tabelleninhalten, Aufbewahrung und Freigabe).
- Sicherungsplan dokumentiert (`production.md` Abschnitt 6, `backup.md` Abschnitt 6): 02:00 Calight `--keep=7`, 03:30 OMV-BorgBackup über `DOCKER/APPDATA` und `DOCKER/COMPOSE` mit verschlüsseltem Repository; keine eigene Borg-Anbindung, kein interner Scheduler.

**OPS-005 – Versionierung:**
- Einzige Quelle ist das Git-Tag; `export-release.sh` akzeptiert nur `vX.Y.Z` und `vX.Y.Z-rc.N`, verlangt den CHANGELOG-Abschnitt und schreibt `VERSION`/`CHANNEL`; Commits werden `git-<sha>`, das Entwicklungsimage `dev`.
- `AppVersion` liest nur `APP_VERSION`; Anzeige im Benutzermenü (Büro, mobil), `bin/console version`, Sicherungsmanifest, `backup:list`. `CHANGELOG.md` im Wurzelverzeichnis.

**OPS-014 – Zeitzonen und Jahreswechsel** (Installationszeitzone `APP_TIMEZONE`, Standard Europe/Berlin; Zeitstempel in UTC):
- Behoben: Belegdaten wurden mit `substr(…, 0, 10)` aus UTC-Zeitstempeln gebildet; zwischen Mitternacht und 01:00/02:00 Uhr Ortszeit ergab das den Vortag, an Neujahr das Vorjahr. Betroffen: Datum des Leistungsnachweises (Text und PDF), Belegdatum in der Belegliste ohne externes Datum, Prüfung „Rechnungsdatum nicht vor dem Vorbereiten“, Abschlussgrenze für nachträglich erfasste Rechnungen. Neu: `Clock::localDate()`.
- Behoben: Die Nummernkreis-Vorschau in den Einstellungen rechnete die Periode in UTC; die Vergabe selbst nutzte bereits Ortszeit. Jetzt einheitlich Ortszeit.
- Geprüft ohne Befund: ISO-Kalenderwochen (`o`/`W`, KW 53/2026 vom 28.12.2026 bis 03.01.2027), Monats- und Berichtszeiträume (`periodRange`, `periodFor`), Tagesdifferenzen über die Zeitumstellung.
- ~~Bewusste Festlegung: Wanduhrrechnung~~ – nach Entscheidung des Betreibers vor RC1 korrigiert, siehe Abschnitt 24.
- Tests: `TimeZoneBoundaryTest`, `NumberRangeManagementTest::testYearlyResetFollowsTheLocalYearAtNewYearsEve`.

**Bereinigung offener Punkte:**
- TEST-001 und TEST-007 erledigt: Suite auf OMV mehrfach ohne Fehler (zuletzt 552 Tests im Image), Laufzeitmessung in 5.9.3.
- SEC-002 erledigt (Abschnitt 20). Der Hinweis „offen“ in der Zusammenfassung oben beschreibt den Stand 5.9.4.

**Empfehlungen (nicht umgesetzt):**

| Punkt | Empfehlung | Begründung |
|---|---|---|
| DATA-008a | **vor 1.0.0**, nur Dokumentation: „Ist-Material nur aus Bestellungen und Lieferantenrechnungen“ festlegen | Keine Migration nötig. Eine spätere optionale Artikelzuordnung je Materialzeile bleibt additiv möglich. |
| DATA-008b | **nach 1.0.0** (Phase 6 Nachkalkulation) | Die angenommenen Revisionen sind unveränderlich, die Daten gehen also nicht verloren. |
| DATA-008c | erledigt (SMALL-012) | – |
| UI-021, UI-022 | in der **RC-Praxisabnahme prüfen**; vor 1.0.0 nur bei konkretem Befund beheben | Bisher nur Annahmen, kein bestätigter Fehler. |
| UI-013 | **nach 1.0.0** (oder bei Berührung) | Rein optisch; XS. |
| UI-010, UI-011 | **nach 1.0.0**, schrittweise je Modul | Großflächige CSS-Änderungen bergen ohne vollständige Sichtprüfung ein hohes Risiko. |
| UI-017, UI-018 | **nach 1.0.0** | Größere Umstellung der Listen; die Funktion ist gegeben. |
| UI-023 | **nach 1.0.0** bei Berührung | Dashboard bereits gekennzeichnet; Rechnungs-PDFs weisen Netto/Brutto aus. |

**OMV-Abnahme 5.9.5c (30.12.2026):** PHP 8.4.27, SQLite 3.46.1; 562 Tests, 0 Fehler; Versionsanzeige in CLI und Büro korrekt; Zeitzone Europe/Berlin; keine offenen Migrationen, `migrate` erzeugt bei aktuellem Stand keine Sicherung; alle acht vorhandenen Sicherungen unverändert, `vor-baseline`, `vor-0002` und `vor-containerumstellung` korrekt als geschützt erkannt; `db:verify` ohne Befund, `documents:verify` 18/18, `secrets:status` ok, Container healthy.

## 24. Vorbereitung 1.0.0-rc.1 und Abschlussprüfung (Stand 30.12.2026, auf OMV abgenommen)

**Zeitumstellung in der Zeiterfassung (Entscheidung des Betreibers):**
- Zeitblöcke mit Uhrzeiten zählen die tatsächlich verstrichene Zeit in Europe/Berlin; Nachtschicht 22:00–06:00 = 7 h (Sommerzeitumstellung), 9 h (Winterzeitumstellung), sonst 8 h, jeweils abzüglich Pause.
- Nicht existierende Uhrzeiten werden abgelehnt; mehrdeutige gelten als erstes Auftreten (noch Sommerzeit). Überschneidungen und Kalendertag-Aufteilung auf der realen Zeitachse; gleiche Vorschau in Büro und mobil.
- Reine Dauerbuchungen unverändert. Keine Neuberechnung von Bestand: ältere Wanduhr-Buchungen bleiben gültig, festgeschriebene Zeiträume und Abrechnungen unberührt.
- Die Grundmigration erzwang die Wanduhrdauer per CHECK. Folgemigration `0003_time_entries_dst` baut `time_entries` ohne Datenänderung mit einer um genau ±60 Minuten erweiterten Prüfung neu auf ([migrations.md](migrations.md) Abschnitt 9). Bestehende Installationen werden vor der Migration automatisch gesichert (BAK-002).
- Tests: `TimeTrackingTest::testTimedBlocksCountTheElapsedTimeAcrossDaylightSavingChanges`, `TimeApprovalTest::testDaylightSavingBlocksAndEarlierWallClockBookingsPassTheApprovalCheck`, `TimeEntriesDstMigrationTest`, JS-Tests der Vorschau.

**DATA-008a (Entscheidung des Betreibers):** Ist-Material ausschließlich aus erfassten Bestellungen; Lagermaterial ohne Bestellung bleibt unberücksichtigt; keine Materialverwaltung. Festgehalten in der Roadmap (Phase 6 und Abschnitt Nachkalkulation).

**Rückweg nach einem Update (Prüfung):**
- Befürchtung: Die automatische Sicherung vor `migrate` trägt die Version des **neuen** Images im Manifest; das vorherige Image lehnt Sicherungen neuerer Versionen ab.
- Befund: Die Ablehnung richtet sich nicht nach der Versionsangabe, sondern nach dem **Migrationsstand** der gesicherten Datenbank (unbekannte Migrationen bzw. höhere Formatversion). Die Sicherung vor der Migration enthält den alten Migrationsstand und ist mit dem vorherigen Image wiederherstellbar; eine Sicherung nach dem Update wird vom vorherigen Image abgelehnt (Exitcode 5). Keine Codeänderung nötig.
- Regressionstest: `MigrationUpdateTest::testPreviousImageRestoresTheUpdateBackupDespiteTheNewerVersionInTheManifest`.
- Grenze: Würde eine künftige Version die Formatversion der Sicherung (`FullBackup::FORMAT_VERSION`) erhöhen, könnte das vorherige Image deren Sicherungen nicht lesen. Eine solche Änderung braucht einen eigenen Rückweg und ist im CHANGELOG zu vermerken.
- Bestehende Sicherungen `vor-baseline`, `vor-0002`, `vor-containerumstellung`: geschützt bis `backup:release` (Test `testExistingBackupsWithEarlierUpdateReasonsAreProtectedUntilReleased`, auf OMV bestätigt).

**Abschlussprüfung der Dokumentation:** README (Status, Voraussetzungen, Updates mit automatischer Sicherung, veralteter Hinweis zur Kontoübernahme entfernt, Prüfungen mit bun), `production.md` (Tag-Formen, CHANGELOG-Pflicht, Kanal, `version` bei der Ersteinrichtung), `backup.md` (Altsicherungen), `migrations.md` Abschnitt 9, CHANGELOG mit Abschnitt `1.0.0-rc.1` und leerem Abschnitt „Unveröffentlicht“ (vom Exportskript nicht berührt, es sucht nur `## [<Version>]`). Ältere Audit-Abschnitte als Verlauf gekennzeichnet; TEST-001, TEST-007, SEC-002 und DATA-008 bereinigt (Abschnitt 23).

**Voraussetzungen für RC1:**

| Voraussetzung | Stand |
|---|---|
| Vollständige Suite lokal und im Container | lokal 567 Tests ohne Fehler; Container-Lauf mit 0003 offen |
| Migrationen eingefroren bzw. additiv | `0001_initial` unverändert; `0002_cleanup`, `0003_time_entries_dst` additiv |
| Sicherung, Wiederherstellung, Update-Rückweg | BAK-001 auf OMV geprüft, BAK-002 auf OMV abgenommen, Rückweg getestet |
| Versionierung und CHANGELOG | umgesetzt; Abschnitt `1.0.0-rc.1` vorhanden |
| Zeitzonen, Jahreswechsel, Zeitumstellung | umgesetzt und getestet |
| Dokumentation | aktualisiert |

**Verbleibende Release-Blocker vor dem Tag `v1.0.0-rc.1`:**
1. ~~OMV-Prüfung dieses Stands~~ – erledigt (siehe unten).
2. Darstellungskorrektur tagesübergreifender Kalenderblöcke (nach der Abnahme, 568 Tests lokal): Sichtprüfung im Image.
3. Tag durch den Betreiber, Export, Build, Prüfung von `RELEASE` (`CHANNEL=release-candidate`) und Labels.

**Vor 1.0.0 (nach dem RC-Tag):** Praxisabnahme nach Abschnitt 14 in einer getrennten, leeren Instanz (darin UI-021/UI-022 prüfen); Produktionsinstanz `calight` mit eigenem Schlüssel, OMV-Aufgabe 02:00 und verschlüsseltem Borg-Job 03:30.

**Bewusst nach 1.0.0 verschoben (genehmigt):** DATA-008b (Phase 6), UI-010, UI-011, UI-013, UI-017, UI-018, UI-023; ferner die Punkte „P3 – nach 1.0.0“ (Abschnitt 15) und HTTPS über Caddy, sofern der Zugriff im LAN bleibt.

**OMV-Abnahme RC1-Stand und Rollback-Probe (30.12.2026):**
- 567 Tests, 0 Fehler (PHP 8.4.27, SQLite 3.46.1).
- `migrate` auf `calight-dev`: automatische Sicherung `vor-migration` erstellt und geschützt, `0003_time_entries_dst` erfolgreich; Startsperre während der offenen Migration bestätigt, danach automatisch healthy; `db:verify` ohne Befund, `documents:verify` 18/18, Schlüssel ok.
- Echte Rollback-Probe mit zwei Images: Die `vor-migration`-Sicherung des neuen Images `calight:dev` (mit 0003) wurde im alten Image `calight:dev-vor-0003` (Stand 0002) in einem isolierten temporären Container ohne Netzwerk und ohne Quellcode-Mount wiederhergestellt: Datenbank und 31 Dateien vollständig, Migrationsstand `0002_cleanup`, keine offenen Migrationen, alle Integritätsprüfungen erfolgreich, Exitcode 0. Damit ist der in diesem Abschnitt beschriebene Rückweg praktisch bestätigt.

**Nachtrag – Darstellung tagesübergreifender Buchungen (Praxisprüfung):** Kalenderblöcke zeigten bei einer Buchung über Mitternacht in beiden Blöcken die gesamte Nettozeit (Berechnung und Summen waren korrekt). Jetzt zeigt jeder Block den Anteil seines Kalendertags (`dayShares` aus derselben Aufteilung wie Summen und Auswertungen, Pause anteilig, Zeitumstellung berücksichtigt), z. B. 30.12. 22:00–24:00 2:00 h und 31.12. 00:00–06:00 6:00 h. Fortsetzung dezent gekennzeichnet (→ bzw. ↳), Tooltip mit Gesamtzeit und Tagesanteil, Detaildialog mit beiden Datumsangaben und Tagesanteilen; Bearbeiten und Löschen betreffen weiter die ganze Buchung (auch aus dem Fortsetzungsblock). Büro (Tag, Woche) und mobil (Tagesstrahl, Liste). Tests: `TimeTrackingTest::testBlocksAcrossMidnightCarryTheShareOfEachCalendarDay`, `tests/js/time-calendar.test.js`. Lokal 568 Tests ohne Fehler.

**Nachtrag – mobile Zeiterfassung (Praxisprüfung):** Eine Nachtschicht 30.12. 22:00 – 31.12. 06:00 zeigte am 31.12. nur die Tagessumme ohne Buchungsblock. Umgesetzt (nur Darstellung, keine neue Berechnung; Tagesanteile `dayShares` wie im Büro):
- Wochenansicht: Tageskopf (Wochentag und Datum links, Tagessumme rechts), darunter antippbare Blöcke mit Start–Ende und Nettoanteil, Kunde/Auftrag/Kostenstelle, Tätigkeit; Fortsetzung mit → und ↳ an beiden Tagen, am ersten Tag des Zeitraums aus `carriedIn` (Wochen-, Monats-, Jahreswechsel); beide Blöcke öffnen die ganze Buchung am Beginntag. Ohne Uhrzeit gekennzeichnet, leere Tage kompakt, heute dezent hinterlegt, Abwesenheiten und Feiertage als unterschiedliche Kennzeichen, Standardstatus „Offen“ ausgeblendet (abweichende Status, Hinweise und Sperrfehler bleiben).
- Tagesansicht: Fortsetzung vom Vortag als Block am Anfang der Liste; Monatsansicht: Fortsetzungsanteile in den Indikatoren.
- „Heute“ als kleine Schaltfläche in der Datumsnavigation; geringere Abstände.
- Fortsetzungen am Folgetag enthalten serverseitig die Anzeigeangaben der ganzen Buchung (nicht bearbeitbar über den Folgetag).
- Sichtprüfung im echten Browser (Chromium headless) mit den echten Vorlagen, CSS und JS und API-Antworten aus einer temporären Testdatenbank bei 360, 390, 430 und 900 px (maximale Breite 760 px); keine Prüfung auf einem Mobilgerät.
- Tests: `tests/js/mobile-times.test.js` (Fortsetzung, Start–Ende, ohne Uhrzeit, Zeitumstellung, Zeitraumwechsel), `TimeTrackingTest::testBlocksAcrossMidnightCarryTheShareOfEachCalendarDay`.

## 25. Praxisabnahme 1.0.0-rc.1 und Vorbereitung 1.0.0-rc.2 (Stand 30.12.2026, lokal geprüft, Nacharbeit nach Rückmeldung)

**Praxisabnahme RC1 (Betreiber):** Die RC1-Installation wurde mit echten Unternehmensdaten eingerichtet (Unternehmensdaten, Nummernkreise, Mitarbeiter, Kontakte) und ist in Benutzung; sie wird später auf rc.2 aktualisiert. CardDAV mit Radicale hinter Caddy und interner Zertifizierungsstelle wurde erfolgreich angebunden (Zertifikatsprüfung eingeschaltet, eigenes CA-Zertifikat; Anleitung in [carddav.md](carddav.md)).

**Umsetzung der Befunde:**

| ID | Befund | Umsetzung |
|---|---|---|
| RC-001 | Einrichtung ohne Orientierung | Einrichtungs-Checkliste auf der Übersicht (nur mit Nummernkreis- und Einstellungsrecht), aus dem Datenbestand, ausblendbar (browserlokal) |
| RC-002 | „Bitte im Büro melden“ für Administratoren | Hinweis mit Link zur Mitarbeiterzuordnung bei `employees.manage` |
| RC-003 | Entwarnung trotz Hinweisen | Begrüßung zählt angezeigte Hinweise |
| RC-004 | Fehlzeiten vor Anlage des Mitarbeiters | `empty_day` erst ab dem Anlagedatum |
| RC-005 | Eigene CA undokumentiert | [carddav.md](carddav.md) „Eigene Zertifizierungsstelle“ |
| RC-006 | Klartextwarnung bei https im LAN | Hinweise je nach Adresse und Zertifikatsprüfung |
| RC-007 | Standardkontaktbuch | Bereits vorhanden (`ContactBookService::makeDefault`) |
| RC-008 | Kunden-/Lieferantennummer nicht änderbar | Änderbar; aktuelle Nummern eindeutig; frühere Nummern bleiben in `assigned_numbers` reserviert (`entity_type` mit Suffix `:former`), automatisch nie neu vergeben, manuell nach ausdrücklicher Bestätigung wiederverwendbar (Warnhinweis); Tausch über freie Zwischennummer; Protokoll `role_changed` mit alter/neuer Nummer und früherer Zuordnung; vCard, Dokumente, Verknüpfungen unverändert |
| RC-009 | Regieauftrag nicht abschließbar, ungültige Löschaktion | `OrderWorkRules::forwardTargets` (Regie direkt nach „Abgeschlossen“), Abschlussprüfung unverändert; Löschen nur ohne Folgedaten sichtbar |
| RC-010 | Kennzahlen im Abrechnungsreiter | „Bewertete Rapporte“, „Noch abrechenbar“ aus `BillingService::orderOverview` |
| RC-011 | Abrechnungsstand im Reiter „Ausführung“ | Badge aus `WorkReportBillingState` (nur mit Abrechnungs- und Preisrecht) |
| RC-013 | Abgabedatum übernommener Angebote nicht korrigierbar (Nachtrag zur Abnahme) | Neue Spalte `offers.handed_over_on` und Protokolltabelle `offer_handover_corrections` (Migration `0004`); Erfassung beim Abgeben, Aktion „Abgabedatum korrigieren“; `submitted_at`, Snapshot, Archiv-PDF und Prüfsummen unverändert; siehe unten |
| RC-012 | Erinnerungen nicht abschaltbar | „An fehlende Arbeitszeiterfassung erinnern“ (abgeschaltet entfällt „Zeiterfassung unvollständig“ ganz, getestet) und „An ausstehende Zeitfreigaben erinnern“; Erinnerung an nicht eingereichte Zeiträume und Arbeitszeitmodelle je Mitarbeiter in der Roadmap vorgemerkt |

**RC-013 – tatsächliches Abgabedatum (Datenstruktur und Verwendungsstellen geprüft):**
- Bestand bis rc.1: `offers.submitted_at` war zugleich technischer Festschreibungszeitpunkt (Snapshot `submittedAt`, Archiv-PDF, Dokumentenliste, Archivprüfung) und fachliches Abgabedatum (Angebotskopf, Dashboard-Alter und -Hinweise, Angebotslisten an Kunde und Objekt). Ein eigenes Abgabedatum fehlte; `offer_events` lässt per CHECK nur drei Aktionen zu. Daher Migration `0004_offer_handover_date` (additiv: Spalte, Protokolltabelle, Trigger), bestehende Migrationen unverändert.
- Fachlich maßgeblich ist `OfferService::handoverDate` (`handed_over_on`, sonst Kalenderdatum von `submitted_at` in Ortszeit): Angebotsübersicht (Spalte, Sortierung `handover`), Angebotslisten an Kunde und Objekt, Angebotskopf („Abgegeben am …“, Tooltip mit Festschreibungszeitpunkt und Korrekturen), Dashboard (offene Vorgänge, „wartet auf Entscheidung“, Alter des ältesten Angebots). Nachfassen nach Gültigkeit bleibt am Dokumentdatum bzw. den festgeschriebenen Bedingungen (unverändert). Eigene Angebotsstatistiken außerhalb des Dashboards gibt es in 1.0.0 nicht.
- Technisch unverändert und weiterhin auf `submitted_at`: Dokumentenliste und Archivprüfung (`documents:verify`), Snapshot, PDF, Prüfsummen, JSON-Export.
- Grenzen (serverseitig, `offers.write` über Route und Dienst): kein Zukunftsdatum, Revisionsfolge, nicht nach Entscheidung bzw. Auftragsdatum; Protokoll mit alt/neu, Grund, Benutzer, Zeitpunkt.

**Migration und Update:** `0004_offer_handover_date`; `migrate` sichert bestehende Installationen vorher automatisch (`vor-migration`). Neue Einstellungsschlüssel fallen ohne Eintrag auf den Standard zurück ([production.md](production.md) Abschnitt 7).

**Rückweg nach `0004` (lokal mit dem Code des Tags `v1.0.0-rc.1` geprüft):** rc.1 meldet „Keine offenen Migrationen“, startet und arbeitet mit Angeboten weiter (Liste, Statuswechsel, Revision, Abgabe; neue Abgaben ohne Abgabedatum, korrigierte Daten und Protokoll bleiben erhalten und gelten nach erneutem Update wieder); `documents:verify` ohne Befund. Aber `backup:create` bricht ab (unbekannte Migration `0004_offer_handover_date`) und `db:verify` endet mit Exitcode 1 (Warnung Migrationsstand). Zulässiger Rückweg daher nur über die automatische Sicherung `vor-migration` (geprüfter Ablauf BAK-001/BAK-002, Audit Abschnitt 24), nicht durch bloßen Imagewechsel.

**Rückweg auf rc.1 mit geändertem Datenbestand (vor RC-013 praktisch geprüft):** Die folgende Prüfung belegt die Verträglichkeit der übrigen rc.2-Änderungen. Ein unveränderter Migrationsstand allein belegt keine Rückwärtskompatibilität. Deshalb wurde der Code des Tags `v1.0.0-rc.1` (separater Arbeitsbaum, gleiche Abhängigkeiten) gegen eine temporäre Datenbank betrieben, die zuvor mit rc.2 über die HTTP-Schnittstelle bearbeitet wurde: Kunden- und Lieferantennummern geändert, Tausch über eine Zwischennummer mit bestätigter Wiederverwendung, Erinnerungen abgeschaltet. Ergebnis mit rc.1:
- keine offenen Migrationen; Übersicht, Kontaktliste, Kontaktdetail und Einstellungen laden; Kontaktdetail zeigt die geänderten Nummern;
- Rollenbearbeitung (ohne Nummernfeld) und vier automatische Neuvergaben ohne Kollision, ohne frühere Nummern; Kundennummern eindeutig;
- Speichern der Betriebseinstellungen erhält die rc.2-Schlüssel; `db:verify` ohne Befund (Exitcode 0);
- manuelle Eingabe einer früher vergebenen Nummer bei der Rollenanlage: HTTP 500 (UNIQUE), vollständig zurückgerollt; vorbestehendes rc.1-Verhalten bei jeder doppelten manuellen Nummer, keine Datenänderung;
- Datenbereinigung: Nummernkreise mit früheren Vergaben werden nicht zurückgesetzt („unbekannte Zuordnung“), sicherer Ausgang.

**Einheitliche Begriffe:** „Jetzt abrechenbar“ (Übersicht, Abrechnungsübersicht, Filter) und „Noch abrechenbar“ (Auftrag) beruhen auf derselben Berechnung: verfügbare Aufmaßleistung (`PositionBillingState`, `availableValue`) plus verfügbare Rapportleistung (`WorkReportBillingState`, `availableAmount`), über `BillingService::orderFigures` bzw. `orderOverview`. Einheitlich „Noch abrechenbar“; Berechnung unverändert. Die Begriffe „Finanziell noch abrechenbar“ (BILLING_CONCEPT, Betragsebene) und der Rapportfilter „Noch abrechenbar“ bleiben eigene, dokumentierte Größen.

**CardDAV-Dokumentation:** Widersprüche bereinigt (Einbinden „nie beschreibbar“ gegenüber Schreibzugriff seit 4.4.3; Schnellanlage in externe Bücher seit 4.5), Stand auf rc.2 gesetzt; [CONTACTS_CONCEPT.md](CONTACTS_CONCEPT.md) entsprechend gekennzeichnet.

**Festlegungen:** Einrichtungs-Checkliste: browserlokale Ausblendung genügt für 1.0.0 (Betreiber). Erinnerung an nicht eingereichte Zeiträume nach 1.0.0.

**Tests:** `OfferHandoverDateTest` (übernommene Angebote, Jahreswechsel, unveränderte Archivdateien und Prüfsummen, Grenzen, Bestand ohne Abgabedatum, Revisionen, Entscheidung und Auftrag), `DashboardTest::testOfferAgeUsesTheActualHandoverDate`, Migrationstests auf `0004` erweitert, `ContactManagementTest::testCustomerAndSupplierNumbersCanBeChangedWithoutCollision`, `ContactManagementTest::testFormerNumbersCanBeReusedAfterConfirmationAndSwappedOverAFreeNumber`, `DashboardTest::testTimeHintsAreGroupedAndWeeksCanBeNavigated` (Hinweis entfällt ohne Erinnerung), `DashboardTest::testSetupChecklistAndRoleSpecificHintsForAdministrators`, `TimeApprovalTest::testMissingTimeRemindersStartWithTheEmployeeAndCanBeDisabled`, `WorkReportBillingTest::testOpenRegieOrderWithBilledReportCanBeCompletedDirectlyButNotDeleted`, `OrderDetailPageTest`, JS-Tests `carddav-connections`, `admin`. OMV-Prüfung im Container offen.

## 26. RC3: UI- und PDF-Feinschliff (Stand 30.12.2026, lokal geprüft)

Keine Migration, keine Änderung an Archiven, Prüfsummen, Snapshots oder Schutz-Triggern. Geschäftslogik nur ergänzt um den reinen Hinweis RC-040 (keine Berechnung, keine Buchung, keine Sperre). Testlauf lokal: 585 Tests, 0 Fehler (nach RC-067 ff.: 592, Abschnitt 28); `tools/check-local.sh` ohne Befund. Referenz-PDFs vorher/nachher außerhalb von Git: `/mnt/omv/DOCKER_DATA/calight-rc3-pdf-review/` (mit `nachher/logo-test`, `nachher/extremfaelle`).

| ID | Befund | Umsetzung | Status |
|---|---|---|---|
| RC-014 | db:verify meldet reguläre Rapportentwürfe | Prüfung präzisiert | Umgesetzt und geprüft |
| RC-015–RC-021, RC-023, RC-026, RC-029, RC-031–RC-033, RC-036, RC-037 | Übersichten uneinheitlich, Spalten gekürzt | Gemeinsame Spaltenbreiten, `is-optional`, Tooltips nur bei Kürzung | Umgesetzt und geprüft |
| RC-022 | Kontaktdetail | Kommunikationslinks einzeilig mit Tooltip, Brotkrümel mit Auslassung, Beziehungszeilen mit Hauptansprechpartner unter dem Namen, Reiterzahl erläutert | Umgesetzt und geprüft |
| RC-024, RC-027, RC-030, RC-035, RC-042, RC-043 | Karten, Status | Gemeinsamer Kartenaufbau in allen Modulen, kein doppelter Status, Badges mit Text (nicht nur Farbe) | Umgesetzt und geprüft |
| RC-025 | Dokumentverweise | Ursprungsnummer, „Stand vom“, Tooltip | Umgesetzt und geprüft |
| RC-028 | Schreibgeschützte Angebotsansicht | Dokumentansicht, Aktionsleiste, Randabstand der Nummern | Umgesetzt und geprüft |
| RC-034 | Rapporte | Abrechnungsstand je Zeile (Preisrecht), ausführende Mitarbeiter | Umgesetzt und geprüft |
| RC-038 | Zeiterfassung | Sperre 29.12. fachlich korrekt (Widerspruch in Demodaten); Tooltips, Legende, Hinweis/Sperrfehler, Stundenformat geprüft | Bewusst unverändert (Logik); visuell geprüft |
| RC-039 | Abrechnungsübersicht | „vorläufig“, „+n“, Begriffserklärung | Umgesetzt und geprüft |
| RC-040 | Offene Abschläge | Kennzeichnung „Noch abrechenbar“ und Hinweis beim Anlegen/im Entwurf (Stand je Abschlag) | Umgesetzt und geprüft |
| RC-041 | Sortierung/Filter | Modulübergreifend geprüft (10 Listen); leere Werte, Revisionen, Scrollposition behoben; Regressionstests | Umgesetzt und geprüft |
| RC-044 | Schriftverkleinerung | Dokumentiert (`pdf-templates.md`), Mindestgröße 7 pt für Inhalte getestet; nur Rücksendezeile und freier Fußzeilentext bis 6 pt | Umgesetzt und geprüft |
| RC-045, RC-047, RC-049, RC-051, RC-052, RC-054–RC-062, RC-065 | Kürzungen, Fußzeile, Umbrüche, Beschriftungen | Siehe `pdf-templates.md` Abschnitt „RC3“ | Umgesetzt und geprüft |
| RC-046 | „Nachweise“ allein auf Seite 2 | Analyse: rund 15 pt fehlen; nur über Abstände unter Standard lösbar. Nachgebessert in RC-069 (bessere Verteilung, Abschnitt 28) | Umgesetzt (RC-069) |
| RC-048, RC-050 | Schriftgrößen und Abstände | Vergleich aller 38 Dokumente, keine ungewollten Unterschiede; Absatzreserve korrigiert | Umgesetzt und geprüft |
| RC-053 | Logo/Wasserzeichen | 7 Logovarianten × 2 Vorlagen, ENTWURF/MUSTER visuell geprüft | Bereits vorher korrekt |
| RC-063 | Komponenten | Gemeinsame Bausteine decken alle Dokumente ab | Bewusst unverändert mit Begründung |
| RC-064 | Extremfälle | Trennung am Bindestrich, Extremfalltest | Umgesetzt und geprüft |
| RC-066 | Sichtprüfung | Referenz-PDFs aktualisiert; „…“ überall 0; Seitenzahl: Muster-Angebot 3→2, übrige unverändert | Umgesetzt und geprüft |

Bekannte Grenzen: Angebot AG202612018 (klassisch) zweiseitig (DIN-Geometrie); Muster-Leistungsaufstellung (klassisch) zweiseitig (seit RC-069 mit Summe und letzter Position gemeinsam auf Seite 2); Wochenansicht der Zeiterfassung auf Smartphones kürzt Uhrzeiten in den schmalen Spalten (Tagesansicht empfohlen); Prüfung im Docker-Container (`app/bin/check.sh`) und Zoomstufen 125/150 % nur stichprobenhaft.

## 27. Containerprüfung RC3 auf OMV `calight-dev` (Stand 30.12.2026, vom Betreiber durchgeführt)

Durchgeführt nach Abschnitt 26 (Stand vor RC-067):

| Prüfung | Ergebnis |
|---|---|
| Laufzeit | PHP 8.4.27, SQLite 3.46.1 |
| `app/bin/check.sh` | 585 Tests, 0 Fehler; ohne Befund |
| `db:verify` | keine Fehler, Warnungen oder Hinweise |
| `documents:verify` | 129/129 |
| `secrets:status` | OK |
| Migrationen | keine offenen |

Die Meldungen „Bilddatei für Tagesbericht …, Anhang regal.png / Trasse.jpg nicht verfügbar oder nicht lesbar“ und „Archivierung beim Festschreiben fehlgeschlagen (measurement …): Ablageverzeichnis konnte nicht angelegt werden“ im Testlauf sind **erwartete Ausgaben gezielter Testfälle** (Platzhalter für fehlende Bilddateien in `CostCenterTest`/`MaterialRequestAndAttachmentTest`, simulierter Ablagefehler in `MeasurementTest::testCompletionArchivesOriginalsBeforeFirstFetch`), kein Befund.

## 28. RC3: abschließende PDF-Nachprüfung RC-067 bis RC-076 (Stand 30.12.2026, lokal geprüft)

Keine Migration, keine Änderung an Berechnungslogik, Archiven, gespeicherten Prüfsummen, Snapshots oder Schutz-Triggern; keine dokumentbezogenen Sonderlösungen. Testlauf lokal: 592 Tests, 0 Fehler; `tools/check-local.sh` ohne Befund. Referenzen: `/mnt/omv/DOCKER_DATA/calight-rc3-pdf-review/final/` mit Vergleichstabelle `VERGLEICH.md` (`vorher/`, `nachher/` unverändert).

| ID | Befund | Ergebnis / Umsetzung | Status |
|---|---|---|---|
| RC-067 | Abweichende Rapport-Prüfsummen RP202612021/022 (334e1403…/9f8a7e58… gegenüber e42b1d05…/224b3851…) | Ursache: Die gedruckte Prüfsumme ist der beim Einreichen gespeicherte SHA-256 der Nachweisdaten (`work_reports.submitted_sha256`), gebildet u. a. aus internen IDs (Kunde, Auftrag, Mitarbeiter, Leistungsart). Verschiedene Demo-Seedings erzeugen daher verschiedene Werte für gleich nummerierte Rapporte. `vorher/` und `nachher/` enthalten beide e42b1d05…/224b3851… = gespeicherte Werte; 334e1403…/9f8a7e58… stammen aus keinem dieser PDFs und keiner Datenbankzeile, also aus einem anderen Datenbestand. Layout und erneutes Rendern ändern den Wert nicht; Archive werden byte-gleich ausgeliefert. Keine Reparatur. Regressionstest `DocumentOutputTest::testProofChecksumIsIndependentOfLayoutAndRendering` | Geklärt, kein Fehler |
| RC-068 | Stundennachweis W47: Seite 2 nur mit Schlusstext | Kurze Absätze nutzen bis 4 pt des vorangehenden Blockabstands; Auftrag/Kostenstelle nur mit Nummer; Folgeseiten ab Revision 2 mit Revision im Kopf. Jetzt einseitig | Umgesetzt und geprüft |
| RC-069 | „Nachweise“ allein auf Seite 2 (Leistungsaufstellung) | Letzte Position, Titelsumme und Summe wandern mit den Nachweisen | Umgesetzt und geprüft |
| RC-070 | Titelzeilen allein am Seitenende (Extremfall) | Titelerkennung unabhängig von der Textspalte, kein Leerblatt bei überhohen Blöcken; Test mit verschachtelten Titeln und überhoher erster Position (endet stets) | Umgesetzt und geprüft |
| RC-071 | Lange Artikelnummern | Spaltenbreite höchstens längstes Segment bzw. 20 %; Umbruch an `-`, `/`, `_` ohne Einzelzeichen-Rest; Extremfall 11→8 (klassisch), 9→7 (kompakt) Seiten, Obergrenze im Test | Umgesetzt und geprüft |
| RC-072 | Leere Unterschriftslinie mit „Digital vor Ort unterschrieben“ | Ursache: Das Muster-Rapport-PDF hatte den Hinweis ohne Unterschriftsgrafik. Einbettung (JPEG/PNG mit Transparenz, Seitenverhältnis, Position) ist korrekt. Muster jetzt mit lokal erzeugter, fiktiver Unterschrift; fehlt die Grafik oder ist sie defekt, nennt das PDF dies offen. Kompakter Rapport: Bestätigung braucht rund 30 pt mehr als auf Seite 1 frei; ohne Verkleinerung nicht einseitig, Block bleibt geschlossen auf Seite 2 | Umgesetzt und geprüft |
| RC-073 | Gesamtaufmaß-Spalten | Leistung breiter, Mengen-/Betragsspalten knapp und inhaltsabhängig wachsend, rechtsbündig; „NYM-J 3 × 1,5 mm²“, „200 × 60 mm“ ungetrennt | Umgesetzt und geprüft |
| RC-074 | Extremfall: positive Nettosumme, negativer Gesamtbetrag | Bewusst synthetischer Layout-Grenzfall, im Test benannt; zusätzlicher rechnerisch stimmiger Großbetragsfall | Umgesetzt und geprüft |
| RC-075 | Tagesbericht mit Fotos | 1/2/3/6 Fotos, hoch/quer/quadratisch, transparentes PNG, JPEG, langer Dateiname, fehlende Datei, Seitenumbruch: unverzerrt, gerahmt, Bildunterschrift beim Bild; „Fotos“ hält jetzt den tatsächlichen Platz der ersten Fotozeile | Umgesetzt und geprüft |
| RC-076 | Finale Referenzen | 55 PDFs (u. a. Abschlags-, Teil-, Schlussrechnung, Bestellung, Aufmaß, Tagesberichte mit Fotos, Rapport mit Musterunterschrift, mehrseitiger Stundennachweis), alle Seiten gesichtet | Umgesetzt und geprüft |

Bekannte Grenzen: Rapport (kompakt) mit Kundenbestätigung auf Seite 2; Spalten „EP netto“/„Betrag netto“ im Gesamtaufmaß bei vierstelligen Beträgen eng, aber getrennt; Abschlussprüfung im Container siehe Abschnitt 29.

## 29. Finale Containerprüfung und Freigabe 1.0.0-rc.3 (Stand 30.12.2026, auf OMV abgenommen)

Vom Betreiber im Container `calight-dev` mit dem Stand nach Abschnitt 28 durchgeführt:

| Prüfung | Ergebnis |
|---|---|
| Laufzeit | PHP 8.4.27, SQLite 3.46.1 |
| `app/bin/check.sh` | 592 Tests, 0 Fehler; ohne Befund |
| `db:verify` | 0 Fehler, 0 Warnungen, 0 Hinweise |
| `documents:verify` | 129/129, Integrität bestätigt |
| `secrets:status` | OK |
| Migrationen | keine offenen (seit rc.2 keine neue Migration) |

Inhaltliche und technische Abnahme von RC3 erteilt; die in den Abschnitten 26 und 28 genannten Einschränkungen sind vom Betreiber ausdrücklich akzeptiert. Feature-Freeze für RC3. Abschließende Kontrolle vor der Veröffentlichung: Diff gegenüber `v1.0.0-rc.2` ohne Datenbanken, Sicherungen, Schlüssel, generierte Dokumente oder temporäre Skripte; einziger Workflow `quality.yml` (Tests und CI-internes Image ohne Registry-Push oder Deployment). Veröffentlicht als Git-Tag `v1.0.0-rc.3` und GitHub-Pre-Release.

## 30. Freigabe 1.0.0 (Stand 30.12.2026)

Der in Abschnitt 29 abgenommene Anwendungsstand wird ohne weitere Code-Änderung als erste stabile Version 1.0.0 veröffentlicht (Tag `v1.0.0`; `v1.0.0-rc.3` zeigt auf denselben Anwendungsstand). Kontrolle vor der Veröffentlichung: keine offenen Release-Blocker; Migrationen `0001`–`0004` seit rc.2 unverändert; keine Datenbanken, Sicherungen, Schlüssel, generierten Dokumente oder temporären Skripte im Repository; einziger Workflow `quality.yml` ohne Registry-Veröffentlichung oder Deployment. Images werden weiterhin ausschließlich lokal auf OMV aus dem Export gebaut (`calight:1.0.0`).

Produktivumstellung: Die bisherige Produktivinstallation `calight-rc1` (Migrationsstand `0004`, bereits auf der Grundmigration `0001_initial`, kein `db:adopt-baseline` nötig) wird gesichert, gestoppt und per `backup:restore` mit unverändertem Schlüssel in die neue Installation `calight` übernommen; `calight-rc1` bleibt bis zur Abnahme unverändert erhalten. Bekannte Einschränkungen: Abschnitte 26 und 28.
