# Abrechnungsmanagement – Bestandsanalyse und Konzept (Phase 5.0)

**Stand:** 20.12.2026 · **Status:** Konzept zur gemeinsamen Prüfung. Nichts davon ist implementiert; es gibt keine Migration und keine Codeänderung.

Kennzeichnung in diesem Dokument:

- **[Bestand]** – im aktuellen Code oder in den Migrationen bis `0064` nachgewiesen (mit Pfad);
- **[Vorschlag]** – Empfehlung dieses Konzepts;
- **[Entscheidung]** – fachliche Frage, die vor der betroffenen Teilphase gemeinsam entschieden werden muss (Liste in Abschnitt 18).

Grundlage der Analyse sind der Code in `app/src`, `app/templates`, `app/public/assets`, die Migrationen `0001`–`0064`, die Tests unter `app/tests` sowie `AGENTS.md` und `docs/ROADMAP.md`.

---

## 1. Zielsetzung und Systemgrenzen

### 1.1 Ziel

Calight übernimmt die **auftragsbezogene Abrechnungsvorbereitung und -verfolgung**:

- Es ermittelt, was abrechenbar ist.
- Es stellt Abrechnungen zusammen und verhindert Doppelabrechnungen.
- Es führt die Abrechnungshistorie je Auftrag, ordnet externe Rechnungsbelege zu und bildet Korrekturen nachvollziehbar ab.
- Es ermöglicht einen bewussten kaufmännischen Abschluss.

Damit entsteht zugleich die Erlösseite der späteren Nachkalkulation (Phase 6).

### 1.2 Systemgrenzen

| Zuständig | Lexware Office (extern) | Calight |
|---|---|---|
| Rechnungsstellung, Rechnungsnummern | ✔ | – (nur Referenz) |
| Endgültige Rechnungsbeträge, Umsatzsteuer, steuerliche Behandlung | ✔ | Übernahme des Nettobetrags als Referenz |
| Buchhaltung, Zahlungsüberwachung, Mahnwesen | ✔ | – |
| Ermittlung abrechenbarer Leistungen | – | ✔ |
| Zusammenstellung, Reservierung, Leistungsnachweise | – | ✔ |
| Zuordnung externer Belege, Korrektur- und Stornohistorie | – | ✔ |
| Kaufmännischer Auftragsabschluss | – | ✔ |
| Erlösdaten für die Nachkalkulation | – | ✔ |

Calight erzeugt **keine Rechnung** und **keine Rechnungsnummer**. Eine Abrechnungsaufstellung aus Calight ist ausdrücklich als „Abrechnungsaufstellung“ oder „Leistungsnachweis“ bezeichnet, nie als Rechnung (`AGENTS.md` 4.1, 4.18).

Es gibt keine zwingende API-Anbindung: Lexware-Belege werden manuell referenziert. Eine spätere Lexware-API ist eine optionale Perspektive (Abschnitt 13.9).

---

## 2. Dokumentierter Ist-Zustand

### 2.1 Angebote und Nachträge [Bestand]

| Thema | Ist-Zustand | Fundstelle |
|---|---|---|
| Übernahme in Aufträge | Nur aus einer angenommenen normalen Angebotsrevision. Das vollständige berechnete Angebots-JSON (inkl. `calculation`) wird als `orders.basis_json` mit SHA-256 eingefroren. | `OrderService::createFromOffer`, Migration `0018` |
| Struktur | Titel beliebig tief, Positionen, Textknoten. Stabile Knoten-IDs. | `docs/offer-json-schema.md`, `OfferStructure` |
| Positionsarten | Normal, Bedarf, Alternative. Bedarf/Alternative sind bepreist, zählen aber nicht zur Summe. | `AGENTS.md` 4.5 |
| Preise | Menge, Einheit, `effectiveUnitPrice` (serverseitig berechnet, im Snapshot enthalten). | `OrderBasisPositions` |
| Rabatt/Aufschlag | Genau ein angebotsweiter `offerAdjustment` auf die reguläre Netto-Zwischensumme (`subtotalNet`, `adjustmentSigned`). | `offer-json-schema.md`, `MeasurementService::sourceTotals` |
| Nachträge | `offers.document_type='change_order'`; angenommen → unveränderlich in `order_addenda` (`basis_json`, `net_total`), eindeutig je Revision und Kette. | Migration `0019`, `OrderService::acceptChangeOrder` |
| Auftragssumme | `originalNetTotal` aus `basis.calculation.netTotal`; `acceptedAddendaNetTotal` = Summe `order_addenda.net_total`; `currentContractNetTotal` = beides. Ohne Grundlage und ohne Nachträge `null`. | `OrderService::detail`, `::contractNetTotal`; Spiegelung `orders.original_net_total` (`0022`) |
| Kalkulationsdaten | Kosten und Zuschläge liegen im Snapshot; nur mit `costs.read` sichtbar. Für die Abrechnung werden nur verkaufsseitige Werte benötigt. | `ConfidentialDataFilter` |

Ergebnis: Die Vertragsseite ist **vollständig, unveränderlich und positionsgenau adressierbar** (`order|addendum : Quell-ID : Knoten-ID`). Für die Abrechnung muss nichts neu kalkuliert werden.

### 2.2 Aufträge [Bestand]

- **Arten:** `order_type` ist `offer` (mit Grundlage) oder `regie` (ohne Angebot, ohne Summe). Regieaufträge entstehen auch automatisch beim Einreichen eines eigenständigen Rapports (`WorkReportService::submit` → `OrderService::createRegie`).
- **Status:** `orders.status` hat den CHECK `IN ('open','in_progress','completed','invoiced')` (Migration `0018`).
- **Übergänge:** Vorwärts nur `open → in_progress → completed → invoiced` (`OrderWorkRules::FORWARD`). Rücknahme um einen Schritt, nur Administratoren, mit Begründung (`REVERT`, Trigger `order_status_history_revert_reason`, Migration `0051`). Vor `completed` und `invoiced` werden offene Vorgänge angezeigt und müssen bestätigt werden (`OrderWorkRules::openItems`).
- **Wirkung von „Abgerechnet“ (`invoiced`):**
  - Keine neuen Leistungen (wie `completed`).
  - Zusätzlich keine Einreichung bestehender Entwürfe, keine Korrekturrapporte, keine Aufmaßkorrekturen, keine nachträgliche Zuordnung von Rapporten oder Tagesberichten (`acceptsChanges`).
  - Zeiterfassung und Kostenziel-Auswahl bieten keine abgerechneten Aufträge mehr an (`TimeTrackingService` ab Zeile ~1174, `CostTargets`).
  - Mobil: Filter „Abgerechnet“, keine Erfassungseinstiege (`MobileWorkspace`).
  - Hinweis auf der Auftragsdetailseite (`templates/orders/show.php`).
  - Kaufmännische Nachbearbeitung der Beschaffung bleibt immer zulässig.
- **Keine Datenbank-Trigger** auf den Auftragsstatus. Die Sperrlogik liegt vollständig in `OrderWorkRules` und ihren Aufrufern:
  - `DailyReportService`, `WorkReportService`, `MeasurementService`;
  - `MaterialRequestService`, `TimeTrackingService`/`TimeTrackingRepository`;
  - `MobileWorkspace`, `OrderService`;
  - Templates `orders/show.php` und `mobile/order.php`.
- **Verlauf:**
  - `order_status_history` mit Benutzer, Art, Begründung und bestätigten offenen Vorgängen;
  - `order_project_history` für Objektwechsel (`0053`).
- **Bezüge:**
  - Kunde ist Pflicht; Objekt optional.
  - Ansprechpartner liegen in `order_contacts` (`0059`).
  - **Es gibt keinen Rechnungsempfänger und keine Rechnungsanschrift am Auftrag.** Angebote haben `customer_address_key`; Anschriften mit Zweck `billing` werden bei der Kontaktauswahl bevorzugt (`BusinessPartnerInfo::chooseAddress`).
- **Kennzahlen der Detailseite:**
  - ursprüngliche und aktuelle Auftragssumme sowie Nachträge (nur mit `commercial.read`);
  - Stunden, Tagesberichte, Rapporte, Aufmaße, Materialanforderungen, Bestellungen, bekannte Bestell-Ist-Kosten (Bestellungen ohne Ist-Kosten werden gesondert genannt, nicht als 0).
- **Freitext-Rechnungsnummern:** Rechnungsnummern stehen bei Altaufträgen eventuell in `orders.description`. Es gibt kein strukturiertes Feld.

### 2.3 Rapporte [Bestand]

- **Leistungsnachweis:**
  - `work_reports`, `work_report_labor` (Mitarbeiter, Minuten, Leistungsdatum), `work_report_materials` (Freitext, Menge, Einheit, **ohne Preis**).
  - Status `draft → submitted → processed`.
  - Beim Einreichen werden Nummer (`RP`) und Prüfsumme `submitted_sha256` vergeben. Danach ist der Nachweis unveränderlich.
  - Korrekturen nur als neuer Rapport (`correction_of_id`). Er ersetzt den Vorgänger vollständig (`superseded_by_id`, Migration `0037`).
- **Kundenbestätigung:** unabhängig vom Status, einmalig, an `submitted_sha256` gebunden. Arten: Unterschrift, Rücklauf, manuell. „Versendet“ ist keine Bestätigung.
- **Kaufmännische Ebene (bereits vorhanden!):**
  - `work_report_billing_items` mit Art (`labor`, `material`, `travel`, `external`, `flat`, `other`), Bezeichnung, Menge, Einheit, Einzelpreis, `line_total` (HalfUp) und optional `cost_item_id`. Verkaufspreisvorschlag aus dem Artikelstamm über `PriceCalculator`.
  - Nur mit `workreports.process` (Büro/Admin): `saveBilling` (nur im Status `submitted`), `process` (schreibt `net_total` fest, mindestens eine Position, nicht negativ), `reopen` (zurück auf `submitted`, `net_total` gelöscht).
  - Die Oberfläche nennt `processed` „Bearbeitet“ (`work-reports.js`, `work-report-detail.js`, `MobileWorkspace`).
- **Preisgrundlagen:**
  - Die Preise der kaufmännischen Positionen sind frei erfasste Snapshots mit Vorschlag aus dem Artikelstamm.
  - **Keine Bindung an Angebotspositionen** (`AGENTS.md` 4.13).
  - Es gibt keine Verrechnungssätze je Auftrag oder Kunde.
- **PDF:** Das Rapport-PDF ist ein preisfreier Leistungsnachweis, archiviert über `DocumentArchive` (`WorkReportPdfService`).
- **Lücken:**
  - `reopen` und `saveBilling` prüfen den Auftragsstatus nicht. Ein „bearbeiteter“ Rapport eines abgerechneten Auftrags lässt sich wieder öffnen und neu bewerten.
  - Ein Korrekturrapport kann einen bereits bewerteten (`processed`) Rapport ersetzen. Die Bewertung des ersetzten Rapports bleibt dabei bestehen, der neue beginnt ohne Bewertung.
- **Abgrenzung:** Rapportstunden sind zugleich tatsächliche Arbeitszeit (zentrale Buchung in `time_entries`). Die **abgerechneten** Stunden stehen ausschließlich in `work_report_billing_items` und dürfen von den erfassten Stunden abweichen. Das ist fachlich richtig: Die Dokumentation unterscheidet sich von der Berechnung.

### 2.4 Aufmaße [Bestand]

- `measurements` (Status `draft → completed`, Nummer `AM`, `net_total`), `measurement_items`, `measurement_source_totals` (Migration `0024`).
- **Mengenmodell: Zuwachs, nicht kumulativ.** Jedes Aufmaß erfasst *zusätzliche* Mengen. Der Fortschritt je Position ist die Summe aller abgeschlossenen Aufmaße.
  - Korrekturaufmaße (`correction_of_id`) dürfen negative Mengen enthalten; die Gesamtmenge muss ≥ 0 bleiben (`assertNotBelowZero`).
  - Eine Überschreitung der vereinbarten Menge erfordert `confirmOverrun`.
- **Positionsbezug:** Ziele aus Auftragsgrundlage und angenommenen Nachträgen über `OrderBasisPositions`. Snapshot von Text, Einheit, vereinbarter Menge, Einzelpreis und Art (normal/Bedarf/Alternative).
- **Bewertung:** Menge × Einzelpreis (HalfUp). Der Nachlass oder Aufschlag des Quelldokuments wird **je Aufmaß** anteilig auf die Normalpositionen gerechnet und gerundet. Deshalb weicht die Summe aller Aufmaße um Rundungscent von „Gesamtmenge × Preis − Nachlass“ ab.
- **Regieaufträge** ohne Grundlage haben keine messbaren Positionen, außer über angenommene Nachträge.
- **PDF:** bewertetes Aufmaß (nur `commercial.read`) und preisfreier Aufmaßnachweis.
- **Es gibt keine Information darüber, welche Mengen bereits abgerechnet sind.**

### 2.5 Tagesberichte und Zeiterfassung [Bestand]

- Tagesberichte sind interne Dokumentation, kein abrechenbarer Leistungsnachweis (`AGENTS.md` 4.18). Sie haben einen Lebenszyklus mit Festschreibung (`0045`).
- **Eine zentrale Stundenbasis:** `time_entries` (`0037`). Jede Rapport- und Tagesberichtsposition ist genau eine Buchung.
  - `TimeTrackingService::actualHoursForOrder` bzw. `DailyReportService::orderHours` liefern Ist-Stunden und, mit `costs.read`, Ist-Lohnkosten.
- **Doppelzählung von Arbeitszeit** ist für die Kostenseite bereits gelöst. Für die Erlösseite ist sie irrelevant, weil Stunden nur über Rapportbewertungen abgerechnet werden.
- **Festgeschrieben/vorläufig:** wird bei Stunden je Kalendertag geführt (`time_day_locks`). Für die Abrechnung zählt der eingereichte Rapport, nicht die Tagesfreigabe.

### 2.6 Material und Beschaffung [Bestand]

- **Materialanforderungen** sind Bedarfsmeldungen: keine Bestellung, keine Kosten.
- **Bestellungen** mit unveränderlichen Ereignissen. Lieferantenbelege in `purchase_order_invoices` mit Belegart `invoice | partial | final | credit | reversal`, Schlussrechnungsmodus und `related_invoice_id`.
  - **Die Kostenwirkung berechnet ausschließlich `Domain\Purchase\PurchaseCostCalculator`.** Beträge werden positiv erfasst, Stornos wirken auf ihren Originalbeleg, eine Gesamt-Schlussrechnung zieht die Teilrechnungen ab.
  - Belege werden nie gelöscht.
- **Ist-Kosten je Auftrag** nur über `PurchaseOrderService::costsByOrder`; unbekannte Kosten werden nicht als 0 gewertet.
- **Abgrenzung:**
  - Einkaufskosten liefern die Bestellungen.
  - Einen artikelgenauen Materialverbrauch gibt es nicht.
  - Material, das dem Kunden berechnet wird, erscheint heute nur als Rapport-Abrechnungsposition (`material`) oder über die Angebotsgrundlage.
- **Wiederverwendbar:** Belegarten-, Storno- und Schlussrechnungslogik als Muster, nicht als Code.

### 2.7 Weitere Bereiche [Bestand]

| Bereich | Ist-Zustand | Bedeutung für die Abrechnung |
|---|---|---|
| Kontakte/Rechnungsanschrift | Kunden sind Rollen auf Kontakten. Anschriften haben Zwecke, `billing` wird bevorzugt. Am Auftrag gibt es keinen Rechnungsempfänger. | Rechnungsempfänger je Abrechnung als Kontakt + Anschriftenschlüssel + Text-Snapshot. |
| Dokumente | `DocumentService` ist eine Leseprojektion über die Modulablagen. Allgemeine Anhänge gibt es für Kunde, Ansprechpartner, Objekt, Angebot und Auftrag. | Rechnungs-PDF und Abrechnungsaufstellungen als neue Quelle der Projektion. |
| Übersicht | KPI „Abrechnung offen“ = Aufträge im Status `completed` (`DashboardService::orderData`), Summe aus vereinbarten Auftragssummen, Regie ohne Summe wird gezählt. | Wird durch echte offene Abrechnungswerte ersetzt. |
| Rechte | Feste Rollen in `RolePermissions`, Routen über `AuthorizationPolicy` (Standard-Verweigern). Verkaufsseitige Werte nur mit `commercial.read`. Es gibt keine Abrechnungsrechte. | Neue Rechte `billing.*`. |
| Mobile | Keine Preise und Summen, unabhängig von der Rolle (`MobileWorkspace`). | Abrechnung bleibt eine reine Bürofunktion. |
| Nummernkreise | `number_ranges`/`assigned_numbers`, Verwaltung mit Verlauf (`0054`). Rechnungsnummern ausdrücklich nicht. | Interne Abrechnungsnummer als neuer Kreis, klar von Rechnungsnummern unterscheidbar. |
| Änderungsverfolgung | Je Modul eigene Ereignistabellen (`order_status_history`, `purchase_order_history`, `daily_report_events`, `time_lock_events`). | Eigene, unveränderliche `billing_events`. |
| Datenexport | Stammdaten-JSON je Bereich. Für Vorgänge gibt es keinen Export. | Ein CSV-Export der Abrechnungsliste genügt, später (5.8). |
| Datenbereinigung | `SystemPurgePlanner` mit `TABLE_AREAS` und `TABLE_LABELS`. Unveränderlichkeitstrigger brauchen die Ausnahme `system_purge_guard`. | Neue Tabellen müssen zugeordnet werden (Bereich „Abrechnungen“). |
| Module | `billing` und `job_costing` sind in `ModuleService::DEFINITIONS` vorgesehen, aber `implemented: false`. | Werden aktivierbar. Lesende Aufrufe bleiben bei deaktiviertem Modul erlaubt. |
| Tests | Unter anderem `OrderStatusRulesTest`, `OrderManagementTest`, `WorkReportTest`, `MeasurementTest`, `PurchaseOrderTest`, `DashboardTest`, `RouteAuthorizationTest`, `SystemPurgeTest`. | Müssen bei Phase 5.1 angepasst werden. |

### 2.8 Annahmen im Bestand, die dem neuen Modell entgegenstehen

1. **„Abgerechnet“ ist ein Auftragsstatus.** Er vermischt die operative Erledigung mit dem kaufmännischen Abschluss und ist die einzige Sperre gegen spätere Korrekturen von Nachweisen.
2. **„Abrechnung offen“ = Status `completed`.** Teilabrechnungen laufender Aufträge sind nicht darstellbar. Ein abgeschlossener Auftrag mit fertiger Schlussrechnung gilt weiter als „offen“, bis jemand den Status setzt.
3. **Rapport `processed` ist keine Sperre.** Er lässt sich ohne Bedingung wieder öffnen (`WorkReportService::reopen`).
4. **Ein Korrekturrapport** übernimmt keine Bewertung und weiß nicht, ob sein Vorgänger abgerechnet wurde.
5. **Ein Aufmaßkorrektur** darf die Menge unter einen (künftig) bereits abgerechneten Stand senken.
6. **Nachträge** werden ohne Statusprüfung angelegt und angenommen, auch an „abgerechneten“ Aufträgen (`OfferService::createChangeOrder`, `OrderService::acceptChangeOrder`).
7. **Die Status-Konstante `invoiced`** und ihre Beschriftung „Abgerechnet“ stehen verteilt in Templates und JavaScript:
   - `orders/show.php`, `orders/index.php`, `projects/show.php`, `contacts/show.php`;
   - `orders.js`, `app.css` (`.status-invoiced`);
   - `MobileWorkspace`, `DashboardService`.

---

## 3. Wiederverwendbare bestehende Strukturen

| Baustein | Wiederverwendung |
|---|---|
| `OrderBasisPositions` + Zielschlüssel `order\|addendum:Quell-ID:Knoten-ID` | Positionsgenaue Adressierung vertraglicher Leistungen, Preise ohne Neuberechnung |
| `MeasurementService::sourceTotals` (anteiliger Nachlass) | Gleiche Rechenregel für Positionsabrechnungen; als gemeinsame Domain-Funktion herauslösen statt duplizieren |
| `work_report_billing_items` + `process` | Bewertete Rapportleistungen sind die abrechenbare Einheit für Regie |
| `PurchaseCostCalculator` | Fachliches Vorbild (Belegarten, Storno auf Original, Gesamt-Schlussrechnung abzüglich Teilrechnungen) für einen eigenen `BillingCalculator` auf der Erlösseite |
| `OrderWorkRules` | Bleibt die einzige Sperrstelle und wird um den kaufmännischen Abschluss erweitert |
| `order_status_history` + Revert-Trigger | Vorbild für Abschluss und Wiedereröffnung mit Begründung |
| `DocumentArchive`, `LetterheadPdf`, `FileResponse`, `AttachmentStore` | Archivierte Abrechnungsaufstellung, Upload des Lexware-PDF |
| `NumberRangeRepository` | Interne Abrechnungsnummer |
| `CalightListView`, `ListQuery`, `Paginator` | Liste „Abrechnungen“ mit serverseitigem Filter, Sortierung und Pagination |
| `CalightModal`, Toasts, `.status-badge`, Kennzahlenleiste, Reiter der Auftragsdetailseite | UI ohne neue Komponenten |
| `ModuleService`, `AuthorizationPolicy`, `RolePermissions`, `ConfidentialDataFilter` | Modul, Routen, Rechte, Filter verkaufsseitiger Werte |
| `SystemPurgePlanner` | Bereich „Abrechnungen“ |
| `DashboardService` (liest nur über `page()`-Methoden) | KPI und Handlungsbedarf über die Abrechnungsliste |

---

## 4. Fachliches Soll-Konzept

### 4.1 Drei getrennte Ebenen

```text
 Erbrachte Leistung          Abrechnung (Calight)            Externer Beleg (Lexware)
 ─────────────────           ────────────────────            ────────────────────────
 Auftragsposition  ─┐        Abrechnung ABR-2027-001  ──────▶ Rechnung RE-1234
   + Aufmaßmengen   ├──────▶   Zeilen mit Menge/Betrag        Datum, Nettobetrag, PDF
 Rapport-Bewertung ─┤          Status, Empfänger, Zeitraum
 Manuelle Leistung ─┘          Leistungsnachweise
```

1. **Erbrachte Leistungen** [Bestand]: Auftragsgrundlage und Nachträge (Soll), abgeschlossene Aufmaße (erbrachte Mengen), bewertete Rapporte (Regieleistungen). Sie werden durch die Abrechnung nie verändert.
2. **Abrechnung** [Vorschlag]: ein Calight-Vorgang mit interner Nummer und Zeilen, die auf Leistungen verweisen (Menge und/oder Betrag). Eine Abrechnung entspricht genau **einem** (geplanten) externen Beleg.
3. **Externer Beleg** [Vorschlag]: Lexware-Belegnummer, Datum, tatsächlicher Nettobetrag und optional das PDF. Er wird als Teil der Abrechnung erfasst; einen eigenen Datensatztyp gibt es nicht (Abschnitt 7.2).

### 4.2 Grundsätze [Vorschlag]

1. **Eine Abrechnung = ein externer Beleg.** Auch Korrekturen, Gutschriften und Stornos sind eigene Abrechnungen mit Bezug auf ihr Original. Das hält das Modell flach und deckt sich mit Lexware.
2. **Mengen werden je Leistungsziel geführt, nicht je Nachweis.** Für eine Auftragsposition gilt: *abrechenbar* = aufgemessene Menge − effektiv abgerechnete Menge − reservierte Menge. Welche Aufmaße als Nachweis beiliegen, ist Dokumentation, keine Mengenquelle.
3. **Erlöswirkung und Leistungswirkung sind getrennt.** Jede Korrektur sagt ausdrücklich, ob sie Leistungen wieder freigibt (Mengenwirkung) oder nur den Erlös mindert (Betragswirkung). Eine Erlösminderung gibt nie automatisch Leistungen frei.
4. **Nicht-Berechnen ist eine bewusste Buchung.** Kulanz, „im Vertrag enthalten“ und Gewährleistung werden als interne Ausbuchung erfasst (Abrechnungsart `write_off`, ohne externen Beleg). So verschwinden sie aus „noch abrechenbar“, ohne als Erlös zu zählen.
5. **Unbekannt ist nicht null.** Fehlende Beträge (Regie ohne Summe, Altbelege ohne Betrag, Rapporte ohne Bewertung) werden als „unbekannt“ geführt und getrennt angezeigt.
6. **Nichts wird überschrieben.** Abrechnungen mit externem Beleg sind unveränderlich. Korrekturen der Referenzdaten (Tippfehler in der Belegnummer) laufen über ein protokolliertes Berichtigungsereignis mit Vorher-/Nachher-Wert.
7. **Der kaufmännische Abschluss ist eine bewusste Handlung.** Betragsgleichheit erzeugt höchstens einen Hinweis.

---

## 5. Geschäftsfälle und Arbeitsabläufe [Vorschlag]

### 5.1 Regulärer Ablauf (vorbereitete Abrechnung)

1. Im Auftrag den Reiter **Abrechnung** öffnen und „Neue Abrechnung“ wählen. Belegart wählen (Rechnung, Teilrechnung, Abschlag, Schlussrechnung).
2. Calight schlägt die **offenen Leistungen** vor:
   - Positionen mit aufgemessener, noch nicht abgerechneter Menge;
   - bewertete Rapporte mit offenen Abrechnungspositionen;
   - bei einer Schlussrechnung zusätzlich die zu verrechnenden Abschläge.
3. Leistungen auswählen und Teilmengen anpassen (nie über die verfügbare Menge hinaus); manuelle Zeilen oder Pauschalen ergänzen.
4. **„Vorbereiten“:** In einer Transaktion (`BEGIN IMMEDIATE`) prüft Calight erneut die Verfügbarkeit. Es reserviert die Mengen, vergibt die interne Nummer und schreibt die Zeilen und `prepared_net_total` fest. Es erzeugt die Abrechnungsaufstellung als archiviertes PDF.
5. Rechnung in Lexware erstellen (manuell anhand der Aufstellung).
6. **„Externen Beleg erfassen“:**
   - Lexware-Nummer, Rechnungsdatum und tatsächlichen Nettobetrag eintragen, optional das PDF hochladen.
   - Weicht der Nettobetrag ab, ist eine Begründung Pflicht.
   - Die Reservierung wird zu „abgerechnet“. Die Abrechnung ist ab dann unveränderlich.
7. Optional: **„Verwerfen“** einer vorbereiteten Abrechnung ohne externen Beleg. Die Reservierung wird aufgehoben; Nummer und Protokoll bleiben erhalten.

### 5.2 Nacherfassung (Rechnung ohne vorherige Vorbereitung)

Typisch für Altbestand oder wenn direkt in Lexware fakturiert wurde:

1. Im Auftrag oder unter „Abrechnungen“ wählen: „Bestehende Rechnung nacherfassen“.
2. Lexware-Daten eintragen.
3. Optional Leistungen zuordnen (gleiche Auswahl wie in 5.1, Verfügbarkeit wird geprüft) oder als **Betragsbeleg ohne Leistungszuordnung** speichern.
4. Ein Betragsbeleg mindert den vertraglich verbleibenden Betrag, aber keine Mengen. Der Auftrag erhält dann den Hinweis „Belege ohne Leistungszuordnung – offene Mengen ggf. zu hoch“.

### 5.3 Abschlagsrechnung

Eine Abschlagsrechnung ist ein reiner Betrag (optional „x % des Auftragswerts“ als Berechnungshilfe) ohne Mengenbezug. Sie zählt als gestellter Betrag, aber nicht als abgerechnete Leistung.

### 5.4 Teilrechnung

Eine Teilrechnung rechnet konkrete Mengen oder Rapportleistungen ab. Sie zählt als Betrag und als Leistung.

### 5.5 Schlussrechnung

1. Sie enthält die noch offenen Leistungen.
2. Die bisherigen **Abschläge** werden als Verrechnungszeilen ausgewiesen.
3. Zwei Erfassungsarten, analog zur Lieferantenseite:
   - *Gesamtrechnung*: Der Beleg weist den Gesamtwert aus und zieht die Abschläge ab.
   - *Restrechnung*: Der Beleg enthält nur den Rest.
4. Beide Varianten liefern denselben effektiven Erlös, weil `BillingCalculator` die Abschläge nur einmal zählt.

### 5.6 Sammelrechnung (mehrere Aufträge eines Kunden)

Im Datenmodell ist sie vorgesehen: Jede Zeile trägt ihren Auftrag, der Kopf trägt Kunde und Empfänger.
- In der Oberfläche zunächst nur als Nacherfassung oder Zusammenstellung aus der Liste „Abrechnungen“ (Filter Kunde).
- Alle Aufträge müssen zum selben Kunden gehören.
- Abschläge und Schlussrechnungen bleiben auftragsbezogen (eine Schlussrechnung je Auftrag). [Entscheidung E9]

### 5.7 Korrektur, Gutschrift, Storno, Ersatz

Siehe Abschnitt 9.

### 5.8 Kaufmännischer Abschluss

1. Voraussetzung: Der Auftrag ist operativ abgeschlossen.
2. Calight zeigt eine Prüfliste, analog zu `openItems`:
   - offene abrechenbare Leistungen;
   - vorbereitete, nicht erfasste Abrechnungen;
   - Rapporte ohne Bewertung;
   - Aufmaßentwürfe;
   - Korrekturhinweise.
3. Abschlussarten:
   - *Vollständig abgerechnet*;
   - *Keine Abrechnung erforderlich* (z. B. Gewährleistung, interne Arbeiten), Begründung Pflicht.
4. Bleiben offene Leistungen übrig, muss der Anwender sie ausdrücklich bestätigen. Calight bucht sie nicht automatisch aus [Entscheidung E6]; optional bietet der Dialog eine Ausbuchung (`write_off`) mit Begründung an.
5. **Wiedereröffnung:** nur Administratoren, mit Begründung, protokolliert (wie die heutige Statusrücknahme).

---

## 6. Statusmodell und Sperrmatrix

### 6.1 Operativer Auftragsstatus [Vorschlag]

`open` (Offen) → `in_progress` (In Bearbeitung) → `completed` (Abgeschlossen). Die Rücknahme um einen Schritt bleibt unverändert (nur Administratoren, mit Begründung). `invoiced` wird nicht mehr gesetzt.

**Storniert** [Entscheidung E1]: fachlich sinnvoll für Aufträge, die nie ausgeführt werden. Technisch erfordert ein neuer Wert im CHECK von `orders.status` unter SQLite einen **Neuaufbau der Tabelle `orders`**. Auf sie verweisen rund 16 Tabellen; Vorbild für einen solchen Neuaufbau ist Migration `0018`. Empfehlung:

- Storno jetzt **nicht** als Status einführen.
- Stattdessen Abschluss mit „Keine Abrechnung erforderlich“ und Begründung „Auftrag storniert“.
- Falls später nötig, gemeinsam mit einem ohnehin fälligen Neuaufbau einführen.

Den alten Wert `invoiced` aus dem CHECK zu entfernen, erfordert denselben Neuaufbau. Empfehlung: Der CHECK bleibt. Ein Trigger verhindert neue `invoiced`-Werte (`BEFORE UPDATE OF status … WHEN NEW.status = 'invoiced'`).

### 6.2 Kaufmännischer Status [Vorschlag]

**Gespeichert** (am Auftrag, weil bewusst gesetzt):

| Feld | Bedeutung |
|---|---|
| `billing_closed_at`, `billing_closed_by_user_id` | Kaufmännisch abgeschlossen (leer = offen) |
| `billing_closure_kind` | `complete` (vollständig abgerechnet), `no_billing` (keine Abrechnung erforderlich), `legacy` (Altbestand aus „Abgerechnet“) |
| `billing_closure_reason` | Pflicht bei `no_billing`, Wiedereröffnung im Verlauf |

**Berechnet** (nie gespeichert, aus Abrechnungen und Leistungen):

| Anzeige | Regel |
|---|---|
| Nicht abgerechnet | nicht abgeschlossen, keine wirksame Abrechnung |
| Teilweise abgerechnet | nicht abgeschlossen, mindestens eine wirksame Abrechnung |
| Rechnerisch vollständig | nicht abgeschlossen, keine offenen Leistungen, vertraglicher Restbetrag ≤ 0 (nur Hinweis „Abschluss möglich“) |
| Vollständig abgerechnet / Keine Abrechnung erforderlich / Abgeschlossen (Altbestand) | aus `billing_closure_kind` |

**Zusatzkennzeichen** (berechnet, kombinierbar):

- „Abrechnung vorbereitet“ (vorbereitete Abrechnung ohne Beleg);
- „Korrektur offen“ (Nachweis nach Abrechnung geändert, Überabrechnung nach Aufmaßkorrektur, Differenz ohne Begründung);
- „Belege ohne Leistungszuordnung“.

**Warum so:** Gespeichert wird nur, was ein Mensch entscheidet. Alles andere würde bei jeder Korrektur veralten. Die Berechnung läuft je Auftrag über wenige aggregierte SQL-Abfragen. Für Listen spiegelt ein kleines Feld `orders.billing_state` den berechneten Stand, analog zu `offers.list_*`. Es wird in derselben Transaktion aktualisiert wie jede Abrechnungsänderung und nur für Filter und Sortierung genutzt [Vorschlag, Abschnitt 16].

**Invariante:** Kaufmännisch abgeschlossen setzt operativ `completed` voraus. Eine operative Rücknahme `completed → in_progress` ist erst nach Wiedereröffnung des kaufmännischen Abschlusses möglich.

### 6.3 Status der Abrechnung selbst [Vorschlag]

```text
draft ──Vorbereiten──▶ prepared ──Beleg erfassen──▶ booked
  │                       │
  └──Löschen (nur ohne    └──Verwerfen──▶ discarded
     Nummer)
Nacherfassung: direkt booked.  write_off: direkt booked, ohne externen Beleg.
```

- `draft`: frei bearbeitbar, reserviert nichts, hat keine Nummer und darf gelöscht werden.
- `prepared`: Zeilen sind fest, Mengen reserviert, Nummer und Aufstellungs-PDF sind archiviert. Erlaubt sind nur „Beleg erfassen“ und „Verwerfen“ (mit Begründung).
- `booked`: unveränderlich. Änderungen nur über Korrekturabrechnungen oder Berichtigung der Referenzdaten (Abschnitt 9.4).
- `discarded`: bleibt mit Nummer erhalten, ohne Wirkung.

### 6.4 Sperrmatrix [Vorschlag]

Spalten: **O** = Offen, **B** = In Bearbeitung, **A** = Abgeschlossen (kaufmännisch offen), **K** = Abgeschlossen und kaufmännisch abgeschlossen (ersetzt heutiges „Abgerechnet“). ✔ erlaubt, ✖ gesperrt, ⚠ erlaubt mit Bestätigung und Korrekturhinweis.

| Vorgang | O | B | A | K | Heute bei `invoiced` |
|---|:-:|:-:|:-:|:-:|---|
| Neue Leistung (manuelle Zeit, neuer/zugeordneter Tagesbericht, neuer Rapport, neues Aufmaß, Materialanforderung) | ✔ | ✔ | ✖ | ✖ | ✖ (unverändert) |
| Entwürfe einreichen, Korrekturrapport, Aufmaßkorrektur, nachträgliche Zuordnung | ✔ | ✔ | ✔ | ✖ | ✖ (unverändert) |
| Korrekturrapport zu einem bereits **abgerechneten** Rapport | ⚠ | ⚠ | ⚠ | ✖ | neu |
| Aufmaßkorrektur unter die abgerechnete + reservierte Menge | ⚠ | ⚠ | ⚠ | ✖ | neu |
| Rapport bewerten (`saveBilling`, `process`) | ✔ | ✔ | ✔ | ✖ | heute ✔ (Lücke) |
| Rapportbewertung wieder öffnen (`reopen`) | ✔¹ | ✔¹ | ✔¹ | ✖ | heute ✔ (Lücke) |
| Nachtrag anlegen / annehmen | ✔ | ✔ | ✔ | ✖ [E15] | heute ✔ (Lücke) |
| Abrechnung anlegen/vorbereiten (Rechnung, Teil-, Abschlag, Schluss) | ✔ | ✔ | ✔ | ✖ | neu |
| Nacherfassung externer Belege | ✔ | ✔ | ✔ | ✔² | neu |
| Korrektur, Gutschrift, Storno, Ersatzrechnung | ✔ | ✔ | ✔ | ✔ | neu |
| Berichtigung von Lexware-Referenzdaten | ✔ | ✔ | ✔ | ✔ | neu |
| Ausbuchung (`write_off`) | ✔ | ✔ | ✔ | ✖ | neu |
| Beschaffung (Bestellungen, Lieferungen, Lieferantenbelege, Zahlungen) | ✔ | ✔ | ✔ | ✔ | ✔ (unverändert) |
| Auftragsdaten (Bezeichnung, Beschreibung, Objekt, Ansprechpartner, Mitarbeiter) | ✔ | ✔ | ✔ | ✔ | ✔ (unverändert) |
| Operative Statusrücknahme `completed → in_progress` | – | – | ✔ (Admin) | ✖ (erst kaufm. Wiedereröffnung) | Admin |
| Kaufmännischer Abschluss | ✖ | ✖ | ✔ | – | „Abgerechnet“ setzen |
| Kaufmännische Wiedereröffnung | – | – | – | ✔ (Admin, Begründung) | Rücknahme `invoiced → completed` |

¹ Nur solange keine Abrechnungspositionen des Rapports reserviert oder abgerechnet sind. Sonst gesperrt mit Verweis auf die Abrechnung.
² Nur Belege, die *vor* dem Abschluss entstanden sind, ausdrücklich gekennzeichnet („nachträglich erfasst“). Die Leistungsverfügbarkeit ist nicht betroffen, weil ein abgeschlossener Auftrag keine offenen Leistungen anbietet.

**Kein bestehender Schutz wird aufgeweicht.** Alles, was heute bei `invoiced` gesperrt ist, ist bei **K** gesperrt. Drei bisher offene Lücken (Rapportbewertung, Wiedereröffnung, Nachträge) werden zusätzlich geschlossen.

**Umsetzung:** `OrderWorkRules` erhält statt eines Statusstrings den Auftragszustand (Status + Abschluss), z. B. `acceptsChanges(array $order)`. Alle Verwendungen (rund 35 Stellen in acht PHP-Dateien und zwei Templates) werden in Phase 5.1 umgestellt, damit es keine zweite Statusliste gibt.

### 6.5 Status der Leistungen (Anzeige in Rapport- und Aufmaßlisten) [Vorschlag]

| Leistung | Berechneter Abrechnungsstand |
|---|---|
| Rapport | *nicht bewertet* (`submitted`) · *offen* · *teilweise abgerechnet* · *reserviert* · *abgerechnet* · *nicht berechnet* (ausgebucht) · *ersetzt nach Abrechnung* (Korrekturhinweis) |
| Aufmaß (je Position aggregiert) | aufgemessen / abgerechnet / reserviert / offen (Menge und Betrag) |

Der Rapportstatus `processed` wird in der Oberfläche als **„Bewertet“** statt „Bearbeitet“ bezeichnet [Entscheidung E8]. Der Status bleibt Voraussetzung für die Abrechnung.

---

## 7. Datenmodell [Vorschlag]

### 7.1 Überblick

```mermaid
erDiagram
    customers ||--o{ billings : "Kunde"
    billings ||--o{ billing_lines : "enthält"
    billings |o--o{ billings : "korrigiert (related_billing_id)"
    orders ||--o{ billing_lines : "Auftrag je Zeile"
    billing_lines |o--o{ billing_lines : "gibt frei / verrechnet (related_line_id)"
    work_report_billing_items |o--o{ billing_lines : "Rapportleistung"
    billing_lines }o--o| measurements : "optional Nachweis"
    billings ||--o{ billing_events : "Verlauf"
    billings ||--o{ billing_files : "Aufstellung, Lexware-PDF"
    orders ||--o{ order_billing_history : "Abschluss/Wiedereröffnung"
```

### 7.2 Tabellen

**`billings`** – eine Abrechnung bzw. ein externer Beleg

| Spalte | Inhalt |
|---|---|
| `id` | UUID |
| `billing_number` | intern, Nummernkreis `billing` (Präfix z. B. `ABR`, [E2]), erst bei „Vorbereiten“ bzw. Nacherfassung |
| `kind` | `invoice` · `partial` · `progress` (Abschlag) · `final` · `credit` (Gutschrift/Korrektur an Kunden) · `cancellation` (Storno) · `replacement` (Ersatzrechnung) · `client_credit` (Abrechnungsgutschrift des Auftraggebers) · `write_off` (intern, ohne externen Beleg) |
| `final_mode` | bei `final`: `total` (Gesamtrechnung abzüglich Abschläge) oder `remaining` |
| `status` | `draft` · `prepared` · `booked` · `discarded` |
| `origin` | `prepared` (Ablauf 5.1) · `recorded` (Nacherfassung) · `legacy` (Migration, siehe 11) |
| `customer_id` | Pflicht (Auftraggeber). Alle Zeilenaufträge gehören zu diesem Kunden (Dienstprüfung) |
| `recipient_contact_id`, `recipient_address_key`, `recipient_snapshot` | Rechnungsempfänger (Kontakt + Anschrift, Text-Snapshot bei „Vorbereiten“) |
| `related_billing_id` | Originalbeleg bei `credit`, `cancellation`, `replacement` |
| `reason_code`, `reason_text` | Pflicht bei Korrekturen und `write_off` (Abschnitt 9.2) |
| `release_mode` | bei Korrekturen: `none` · `partial` · `full` (Leistungsfreigabe) |
| `period_from`, `period_to` | Leistungszeitraum |
| `prepared_net_total` | Summe der Zeilen beim Vorbereiten (unveränderlich) |
| `external_number`, `external_kind_label`, `external_date`, `external_net_total`, `external_gross_total` (optional, [E7]) | Lexware-Daten |
| `difference_reason` | Pflicht, wenn `external_net_total ≠ prepared_net_total` [E5] |
| `notes` | Bemerkungen |
| `version`, `created_*`, `prepared_*`, `booked_*`, `discarded_*`, `updated_at` | Konkurrenzschutz und Nachvollziehbarkeit |

**`billing_lines`** – was abgerechnet, verrechnet oder freigegeben wird

| Spalte | Inhalt |
|---|---|
| `id`, `billing_id`, `sort_order` | |
| `order_id` | Pflicht (ermöglicht Sammelrechnungen und auftragsgenaue Erlöse) |
| `line_kind` | `position` (Vertragsposition) · `work_report_item` · `manual` · `flat` (Pauschale) · `progress_amount` (Abschlagsbetrag) · `progress_deduction` (Verrechnung Abschlag in Schlussrechnung) · `release` (Freigabe in Korrekturbeleg) · `amount_correction` (reine Erlösminderung/-erhöhung) · `unassigned_amount` (Betragsbeleg ohne Leistungszuordnung) |
| `target_source_type`, `target_source_id`, `target_node_id` | bei `position` (gleicher Schlüssel wie Aufmaße) |
| `work_report_id`, `work_report_billing_item_id` | bei `work_report_item` |
| `related_line_id` | bei `release` (freigegebene Originalzeile), `progress_deduction` (verrechneter Abschlag) |
| `description`, `unit`, `unit_price` | Snapshots |
| `quantity` | Mengen 3 Stellen, bei reinen Betragszeilen leer |
| `line_total` | Geld 2 Stellen, HalfUp. Vorzeichenregel siehe 8.4 |
| `effect` | `billed` (abgerechnet) · `not_charged` (bei `write_off`: erledigt ohne Erlös) |

**`billing_files`**: Aufstellungs-PDF (archiviert, Prüfsumme) und hochgeladenes Lexware-PDF (Inhaltstyp mit `finfo` geprüft), Ablage unter `APP_DOCUMENTS_PATH/billings/<id>/`.

**`billing_events`**: unveränderlicher Verlauf (Anlage, Vorbereiten, Verwerfen, Beleg erfasst, Referenzberichtigung mit `before_json`/`after_json`, Notizen) mit Benutzer und Zeitpunkt, ohne Beträge im Freitext (wie `purchase_order_history`).

**`orders`** (additiv): `billing_closed_at`, `billing_closed_by_user_id`, `billing_closure_kind`, `billing_closure_reason`, `billing_state` (Spiegelwert für Listen), optional `billing_recipient_contact_id`/`billing_recipient_address_key` als Vorbelegung [E12].

**`order_billing_history`**: Abschluss und Wiedereröffnung (Art, Begründung, Benutzer, offene Punkte als JSON), analog `order_status_history`. Alternative: die bestehende `order_status_history` um Arten erweitern. Das erfordert wegen der CHECKs einen Neuaufbau, daher wird eine eigene Tabelle empfohlen.

### 7.3 Datenbankregeln

- Trigger gegen `UPDATE`/`DELETE` von `booked`-Abrechnungen und ihren Zeilen. Ausnahmen: die protokollierte Referenzberichtigung (nur die Spalten `external_*`, nur über den Dienst, mit Ereignis in derselben Transaktion) und `system_purge_guard`.
- CHECKs: Zeilenart passt zu den Referenzspalten; `related_billing_id` ist Pflicht bei `credit`/`cancellation`/`replacement`; `write_off` hat keine `external_*`-Werte.
- Indizes: `billing_lines(order_id)`, `(target_source_type,target_source_id,target_node_id)`, `(work_report_billing_item_id)`, `billings(customer_id,status)`, `billings(related_billing_id)`.
- **Doppelabrechnungsschutz** im Dienst innerhalb von `BEGIN IMMEDIATE`. Ein UNIQUE-Index reicht nicht, weil Teilmengen erlaubt sind (Abschnitt 8.6).

### 7.4 Bewusst nicht vorgesehen

- keine Rechnungspositionen-Kopie aus Lexware;
- keine Zahlungen, Fälligkeiten oder Mahnstufen;
- keine Steuerlogik;
- kein eigener Belegeditor.

---

## 8. Berechnungsregeln und Beispielrechnungen [Vorschlag]

Alle Werte netto, `BigDecimal`, Geld HalfUp auf 2 Stellen, Mengen 3 Stellen (`Domain\Calculation\Decimal`). Eine einzige neue Berechnungsstelle `Domain\Billing\BillingCalculator`: PDF, Liste, Übersicht und Nachkalkulation konsumieren ihr Ergebnis.

### 8.1 Kennzahlen je Auftrag

| Kennzahl | Definition | Unbekannt, wenn … |
|---|---|---|
| Ursprünglicher Auftragswert | `basis.calculation.netTotal` [Bestand] | Regieauftrag |
| Angenommene Nachträge | Σ `order_addenda.net_total` [Bestand] | – (0, wenn keine) |
| Aktueller Auftragswert | beides zusammen [Bestand, `currentContractNetTotal`] | Regie ohne Nachträge |
| Erbrachter Leistungswert | Σ abgeschlossene Aufmaßbeträge + Σ `net_total` bewerteter Rapporte (gültige Fassungen) + Σ manuelle/pauschale Zeilen wirksamer Abrechnungen | teilweise: Rapporte ohne Bewertung werden als Anzahl gesondert genannt |
| Zur Abrechnung vorbereitet | Σ `prepared_net_total` der Abrechnungen im Status `prepared` | – |
| Gestellte Rechnungen | Σ wirksamer Betrag aller `booked` Belege der Arten invoice/partial/progress/final/replacement | Beleg ohne `external_net_total` (nur Altbestand): unbekannt, Anzahl nennen |
| Korrekturen und Stornos | Σ wirksamer Betrag von credit/cancellation/client_credit (negativ) | wie oben |
| Effektiv abgerechnet | gestellt + Korrekturen (Schlussrechnung `total` abzüglich verrechneter Abschläge, 8.3) | wie oben |
| Endgültig nicht berechnet | Σ `line_total` der `write_off`-Zeilen (Wert zu Vertragspreisen, kein Erlös) | – |
| Noch abrechenbar (erbracht, offen) | Σ offene Mengen × Preis (Positionen) + offene Rapportbeträge | Rapporte ohne Bewertung |
| Verbleibender Vertragswert | aktueller Auftragswert − effektiv abgerechnet (ohne Korrekturen der Erlösminderung, 8.2) − nicht berechnet | Regie ohne Summe: „keine vereinbarte Summe“ |
| Noch nicht erbracht | aktueller Auftragswert − erbrachter Leistungswert (≥ 0, Überschreitung gesondert) | Regie |

**Regel für „unbekannt“:** Eine Summe mit unbekannten Bestandteilen wird als „mindestens X €“ plus Hinweis auf die Anzahl unbekannter Bestandteile gezeigt, nie als glatte Zahl.

### 8.2 Erlösminderung ist nicht „wieder offen“

Beispiel aus dem Auftrag:

| | Betrag |
|---|---:|
| Aktueller Auftragswert | 27.500,00 € |
| Gestellte Rechnungen | 20.000,00 € |
| Kulanzgutschrift (`credit`, `reason_code=goodwill`, `release_mode=none`) | −500,00 € |
| **Effektiv abgerechnet** | **19.500,00 €** |
| **Vertraglich verbleibend** | **7.500,00 €** |

Der verbleibende Vertragswert ist **Auftragswert − abgerechnete Leistung**, nicht Auftragswert − Erlös. Die Kulanz von 500 € mindert den Erlös, aber nicht die abgerechnete Leistung. Sie erscheint deshalb nicht als offener Betrag. Formal:

- *abgerechnete Leistung* = Σ Zeilen mit Leistungsbezug (position, work_report_item, manual, flat) − freigegebene Zeilen (`release`);
- *verbleibend* = Auftragswert − abgerechnete Leistung − Abschläge, die noch nicht durch eine Schlussrechnung verrechnet sind − nicht berechnet.

Im Beispiel liegen 20.000 € abgerechnete Leistung vor: 27.500 − 20.000 = 7.500 €.

### 8.3 Abschläge und Schlussrechnung

| Beleg | Art | Betrag | Wirksamer Erlös |
|---|---|---:|---:|
| Abschlag 1 | progress | 10.000,00 | 10.000,00 |
| Abschlag 2 | progress | 8.000,00 | 8.000,00 |
| Schlussrechnung (Gesamt 27.500, `final_mode=total`, Verrechnung 18.000) | final | 27.500,00 | 9.500,00 |
| **Summe** | | | **27.500,00** |

Mit `final_mode=remaining` weist der Beleg 9.500,00 aus. Die Wirkung ist dieselbe. Abschläge zählen bis zur Schlussrechnung als „verbleibend gedeckt“, aber nicht als abgerechnete Leistung. Erst die Leistungszeilen der Schlussrechnung schreiben die Mengen ab. Wird ein Abschlag storniert, verringert sich die Verrechnung in derselben Logik wie im `PurchaseCostCalculator`.

### 8.4 Vorzeichen

- Externe Beträge werden immer **positiv** erfasst, wie bei Lieferantenbelegen.
- Die Wirkung ergibt sich aus der Art: Korrektur, Storno und Auftraggebergutschrift wirken negativ.
- Zeilen: `release` und `progress_deduction` wirken negativ; `amount_correction` mit ausdrücklichem Vorzeichen.

### 8.5 Aufmaßmengen (Teilabrechnung)

| Position 01.02 Leitung NYM 5×2,5 (vereinbart 900 m, 4,20 €/m) | Menge |
|---|---:|
| Aufgemessen (AM-001 600 m + AM-002 250 m) | 850,000 m |
| Abgerechnet (ABR-001, Teilrechnung) | 500,000 m |
| Reserviert (ABR-002, vorbereitet) | 0,000 m |
| **Offen abrechenbar** | **350,000 m = 1.470,00 €** |

- **Korrektur AM-003 −100 m:** Aufgemessen sind dann 750 m. Offen sind weiter 250 m; abgerechnet bleiben 500 m.
- **Korrektur auf 450 m:** Der Abschluss des Korrekturaufmaßes verlangt eine Bestätigung („Unterschreitet die abgerechnete Menge von 500 m“). Danach erhält der Auftrag den Hinweis „Überabrechnung 50 m“ und eine vorgeschlagene Korrekturabrechnung (Mengenfehler, `release_mode=partial`).
- Calight erzeugt die Korrektur **nicht** automatisch.

**Nachlass anteilig:**
- Der Nachlass des Quelldokuments wird je Abrechnung wie bei den Aufmaßen auf die Normalpositionen verteilt (`subtotalNet`/`adjustmentSigned`).
- Damit die Rundungscent sich über mehrere Teilrechnungen nicht aufsummieren, wird kumulativ gerechnet: Nachlass dieser Abrechnung = anteiliger Nachlass auf die (bisher + jetzt) abgerechneten Normalpositionen − bereits gewährter Nachlass. Die Schlussrechnung trifft dann centgenau den vertraglichen Gesamtbetrag. [Vorschlag; gleiche Funktion auch für Aufmaße prüfen, ohne bestehende Aufmaßsummen zu ändern]

**Bedarf/Alternative:**
- Nur abrechenbar, wenn aufgemessen. Die Aufmaßprüfung verlangt dafür bereits eine Bestätigung bei Mengenüberschreitung; eine Bedarfsposition mit vereinbarter Menge 0 ist immer Überschreitung.
- Kein Nachlass auf diese Positionen (wie im Angebot).

**Pauschalpositionen** [E3]: Positionen, die nicht aufgemessen werden (Einheit „psch“, Baustelleneinrichtung).
- Empfehlung: Eine Position darf ohne Aufmaß bis zur vereinbarten Menge abgerechnet werden, wenn der Anwender „nach Vertrag abrechnen“ ausdrücklich wählt. Die Zeile erhält das Kennzeichen „ohne Aufmaß“.
- Alternative: Aufmaß immer verpflichtend. Das ist sicherer, aber umständlich für Pauschalaufträge.

### 8.6 Doppelabrechnungsschutz

Für jedes Leistungsziel gilt innerhalb der Transaktion beim Vorbereiten, beim Nacherfassen mit Zuordnung und beim Ausbuchen:

```text
verfügbar(Ziel) = erbracht(Ziel) − Σ billed(Ziel) − Σ not_charged(Ziel) − Σ reserviert(Ziel) + Σ released(Ziel)
Anforderung ≤ verfügbar, sonst Abbruch mit Meldung je Ziel
```

- **Erbracht:**
  - Positionen: Σ abgeschlossene Aufmaßmengen (bzw. vereinbarte Menge bei „nach Vertrag“, [E3]);
  - Rapportpositionen: `work_report_billing_items.quantity` der gültigen (nicht ersetzten) Fassung.
- **Konkurrenz:** `BEGIN IMMEDIATE` und Versionsprüfung der Abrechnung. Zwei gleichzeitige Vorbereitungen derselben Menge: Die zweite scheitert mit einer verständlichen Meldung. Entwürfe reservieren nichts; sie zeigen beim Öffnen und Speichern den aktuellen Verfügbarkeitsstand [E4].
- **Betragsebene:**
  - Für Positionen und Rapporte folgt der Betrag aus der Menge.
  - Manuelle Zeilen und Pauschalen haben keine Mengengrenze. Calight warnt, wenn effektiv abgerechnet + vorbereitet den aktuellen Auftragswert übersteigt (bei Angebotsaufträgen). Diese Überschreitung muss bestätigt werden; gesperrt wird sie nicht, weil Mehrleistungen ohne Nachtrag vorkommen.
  - Abschläge: Warnung, wenn Σ Abschläge > aktueller Auftragswert.
- **Rapporte:**
  - Eine Rapportposition kann in mehrere Abrechnungen aufgeteilt werden (Teilmenge).
  - Ein vertraglich abgegoltener Rapport wird per `write_off` (Grund „im Vertrag enthalten“) erledigt.
  - Ein Rapport mit abgerechneten Positionen kann nicht wieder geöffnet werden.
  - Ein Korrekturrapport, der einen abgerechneten Rapport ersetzt, übernimmt nichts automatisch. Er erzeugt den Hinweis „Nachweis nach Abrechnung geändert“. Das Büro bewertet die neue Fassung; abrechenbar ist nur die Differenz, die es ausdrücklich zuordnet [E13].

### 8.7 Regieaufträge

- Ohne vereinbarte Summe gibt es keinen verbleibenden Vertragswert („keine vereinbarte Summe“), aber „noch abrechenbar“ aus bewerteten Rapporten.
- Rapporte ohne Bewertung werden als Anzahl angezeigt und nie als 0 € gewertet.
- Nachträgliche Preisvereinbarung (z. B. Pauschale statt Stunden): Rapportpositionen per `write_off` mit Grund „durch Pauschale abgegolten“ ausbuchen und eine `flat`-Zeile abrechnen. Beides ist sichtbar verknüpft (gleiche Abrechnung oder Verweis im Grundtext).

### 8.8 Rundungsdifferenzen

- `prepared_net_total` ist die Summe der gerundeten Zeilen; Lexware rundet unter Umständen anders.
- Jede Abweichung wird angezeigt. Eine Begründung ist ab einer Toleranz Pflicht. Empfehlung: Begründung immer verlangen, für bis zu 0,05 € als Auswahl „Rundungsdifferenz“ vorbelegt [E5].
- Maßgeblich für den Erlös ist der externe Betrag. Die Leistungsmengen bleiben unverändert.

---

## 9. Korrektur- und Stornierungslogik [Vorschlag]

### 9.1 Belegarten

| Art | Bezug | Typische Wirkung |
|---|---|---|
| Rechnung (`invoice`) | – | Erlös +, Leistungen abgerechnet |
| Teilrechnung (`partial`) | – | wie Rechnung, Teilmengen |
| Abschlagsrechnung (`progress`) | – | Erlös +, keine Leistung |
| Schlussrechnung (`final`) | Abschläge desselben Auftrags | Erlös + (abzüglich Verrechnung), Leistungen abgerechnet |
| Rechnungskorrektur/Gutschrift an Kunden (`credit`) | Original Pflicht | Erlös −, Leistungen je `release_mode` |
| Storno (`cancellation`) | Original Pflicht | Erlös − (ganz/teilweise), Leistungen je `release_mode` |
| Ersatzrechnung (`replacement`) | storniertes Original | Erlös +, Leistungen erneut abgerechnet |
| Abrechnungsgutschrift des Auftraggebers (`client_credit`) | optional Original | Erlös ±, je nach Inhalt. Typisch bei Gutschriftsverfahren (der Auftraggeber rechnet selbst ab) |
| Ausbuchung (`write_off`) | – | kein Erlös, Leistungen erledigt („nicht berechnet“) |

### 9.2 Gründe und Standardwirkung

| Grund (`reason_code`) | Standard `release_mode` | Bemerkung |
|---|---|---|
| Kulanz (`goodwill`) | `none` | reine Erlösminderung |
| Nachträglicher Rabatt (`discount`) | `none` | |
| Mängelabzug (`defect_deduction`) | `none` | Leistung gilt als erbracht und abgerechnet |
| Mengenfehler (`quantity_error`) | `partial` | betroffene Zeilen und Mengen auswählen |
| Preisfehler (`price_error`) | `none` | Betrag korrigieren, Menge bleibt abgerechnet |
| Falscher Rechnungsempfänger (`wrong_recipient`) | `full` | gefolgt von Ersatzrechnung; Calight schlägt die Zeilen des Originals vor |
| Neuausstellung (`reissue`) | `full` | wie oben |
| Doppelte Berechnung (`duplicate`) | `none`¹ | Leistung bleibt durch den *anderen* Beleg abgerechnet |
| Sonstiges (`other`) | Auswahl Pflicht | Text Pflicht |

¹ Wurde dieselbe Leistung in Calight nachweislich zweimal zugeordnet, was der Schutz in 8.6 eigentlich verhindert (Nacherfassungen von Altbelegen ohne Zuordnung), wählt der Anwender `partial` für die doppelt zugeordneten Zeilen.

Der Standard ist nur Vorbelegung. Der Anwender sieht vor dem Speichern, welche Leistungen wieder offen werden.

### 9.3 Regeln

- Mehrere Korrekturen zu einem Beleg sind erlaubt. Ihre Summe darf den wirksamen Betrag des Originals nicht unterschreiten (Prüfung wie `remaining` im `PurchaseCostCalculator`). Freigaben dürfen nie mehr Menge freigeben, als die Originalzeile abzüglich bisheriger Freigaben enthält.
- Korrekturen sind bei kaufmännisch abgeschlossenen Aufträgen erlaubt (Sperrmatrix). Gibt eine Korrektur Leistungen frei (`partial`/`full`), muss der Auftrag vorher wieder geöffnet werden, außer die Ersatzrechnung wird in derselben Aktion erfasst. Ohne diese Regel entstünden offene Leistungen an einem abgeschlossenen Auftrag [E14].
- Ein storniertes Original bleibt sichtbar („storniert durch …“). Nichts wird gelöscht oder umnummeriert.

### 9.4 Berichtigung falsch erfasster Lexware-Daten

Belegnummer, Datum, Nettobetrag und PDF eines `booked`-Belegs können berichtigt werden:

- nur mit `billing.write`;
- Begründung Pflicht;
- `billing_events` speichert Vorher und Nachher;
- ein ersetztes PDF bleibt als frühere Fassung erhalten.

Der Beleg wird dadurch nicht zu einem neuen Geschäftsvorfall. Belegart und Zeilen sind nicht berichtigbar; dafür gibt es Storno und Ersatz.

---

## 10. Berechtigungen und Datenzugriff [Vorschlag]

| Recht | Inhalt | Büro | Admin | Monteur |
|---|---|:-:|:-:|:-:|
| `billing.read` | Abrechnungen, Beträge, Abrechnungsstand ansehen | ✔ | ✔ | – |
| `billing.write` | Abrechnungen anlegen, vorbereiten, Belege erfassen und berichtigen, Korrekturen, Ausbuchungen, kaufmännischer Abschluss | ✔ | ✔ | – |
| Kaufmännische Wiedereröffnung | nur Administratoren (wie heutige Statusrücknahme) | – | ✔ | – |

- Jeder Zugriff erfordert zusätzlich `commercial.read`. Abrechnungen bestehen aus Verkaufswerten; `ConfidentialDataFilter` bleibt zusätzliche Grenze.
- `costs.read` ist nicht nötig. Abrechnungen enthalten keine Kosten.
- Ob der Abschluss ein eigenes Recht `billing.close` braucht, ist [E13]. Empfehlung: nein, für kleine Betriebe genügt `billing.write`. Das Büro setzt heute auch „Abgerechnet“.
- Monteure: nichts von der Abrechnung. Auftragssichtbarkeit und mobile Projektion bleiben unverändert. „Kaufmännisch abgeschlossen“ wirkt für sie nur als Sperre („Auftrag abgeschlossen“).
- Rapportbewertung bleibt `workreports.process`. Abrechnen erfordert `billing.write`.
- Alle Routen werden in `AuthorizationPolicy` eingetragen (Standard-Verweigern, `RouteAuthorizationTest`) und unter `ModuleService::ROUTES['billing']` registriert.

**Modul:**
- `billing` wird aktivierbar, Standard [E10]. Empfehlung: aktiv, weil das bisherige „Abgerechnet“ ersetzt wird.
- Der **kaufmännische Abschluss gehört zum Basissystem** (Auftragsfunktion). Ohne Modul gibt es nur „Kaufmännisch abschließen / Keine Abrechnung erforderlich“ (wie heute „Abgerechnet“).
- Das Modul ergänzt Abrechnungen, Belege, Kennzahlen und den Menüpunkt.
- Deaktivierung löscht nichts. Bestehende Abrechnungen bleiben lesbar.

---

## 11. Migrations- und Bestandsschutzkonzept [Vorschlag]

### 11.1 Migration „Statustrennung“ (Phase 5.1, eine additive Migration)

1. Spalten an `orders`, neue Tabelle `order_billing_history`, Trigger gegen neue `invoiced`-Werte.
2. Für jeden Auftrag mit `status = 'invoiced'`:
   - `status = 'completed'`;
   - `billing_closure_kind = 'legacy'`;
   - `billing_closed_at` = Zeitpunkt des letzten `order_status_history`-Eintrags mit `new_status = 'invoiced'` (falls keiner vorhanden: `updated_at`);
   - `billing_closed_by_user_id` aus demselben Eintrag (kann leer sein, historisch ohne Benutzer);
   - je ein Eintrag in `order_status_history` (Art `migration`; erfordert eine CHECK-Erweiterung, alternativ nur in `order_billing_history` dokumentieren [Vorschlag: nur `order_billing_history`, damit `order_status_history` keinen Neuaufbau braucht]).
3. Den bisherigen Verlauf (`invoiced`-Einträge) unverändert lassen. Die Anzeige übersetzt den alten Wert als „Abgerechnet (bis Dezember 2026)“.
4. **Schutz bleibt gleich:** Alle Sperren von `invoiced` gelten für `legacy`-abgeschlossene Aufträge (Sperrmatrix **K**). Rapporte bleiben `processed`, Aufmaße unverändert.

### 11.2 Was die Migration ausdrücklich nicht tut

- keine Rechnungsdatensätze erzeugen, keine Beträge annehmen;
- `orders.description` nicht auswerten und nicht ändern (Freitext-Rechnungsnummern bleiben dort);
- keine Rapporte oder Aufmaße als abgerechnet kennzeichnen.

### 11.3 Rückwirkende Ergänzung

- In Altaufträgen bietet der Reiter „Abrechnung“ die **Nacherfassung** an (5.2). Die Auftragsbeschreibung wird daneben angezeigt, damit Freitextnummern abgeschrieben werden können. Calight übernimmt nichts automatisch.
- Für Altbelege mit `origin = legacy`/`recorded` ist der Nettobetrag Pflicht. Ist er unbekannt, wird der Beleg nicht erfasst; es gibt keinen Platzhalterbetrag.
- Offene, nicht als „Abgerechnet“ markierte Aufträge, die bereits teilweise extern abgerechnet wurden, wo Calight davon nichts weiß: Sie gelten zunächst als „nicht abgerechnet“. Optional zeigt die Übersicht einmalig einen Handlungshinweis „Abrechnungsstand bestehender Aufträge prüfen“: Aufträge ab Status `in_progress`, die vor der Migration angelegt wurden und keine Abrechnung haben, mit Aktion „Nacherfassen“ oder „Geprüft, nichts abgerechnet“ (Kennzeichen `billing_reviewed_at`) [E11].

### 11.4 Upgrade-Prüfung

- Vor der Migration: Anzahl `invoiced`, Anzahl Verlaufseinträge, Stichprobe.
- Nachher: gleiche Anzahl `legacy`, kein `invoiced` mehr.
- Testmigration auf einer Kopie des Produktivbestands (wie bei `0055`/`0057`).
- `SystemPurgePlanner`: neue Tabellen dem Bereich „Abrechnungen“ zuordnen. Die Abhängigkeit zu Aufträgen über `RESTRICT` ist bewusst.

---

## 12. UI- und Navigationskonzept [Vorschlag]

Alle Bausteine existieren bereits: Seitenkopf, `CalightListView`, Reiter, Kennzahlenleiste, `.status-badge`, `CalightModal`, Toasts, Kontaktkarte und Partnerauswahl. Es entstehen keine neuen Komponentenarten.

### 12.1 Navigation

- **Auftragsabwicklung:** Angebote · Aufträge · Aufmaße · **Abrechnungen** (neu, Modul `billing`, `billing.read`).
- Die in der ROADMAP vorgesehene eigene Gruppe „Kaufmännisch“ wird nicht benötigt [E16].

### 12.2 Auftragsliste

- Zwei Statusanzeigen nebeneinander: operativer Status (wie heute) und Abrechnungsstand (Badge: „nicht abgerechnet“, „teilweise“, „vorbereitet“, „abgeschlossen“, „keine Abrechnung“, „Altbestand“).
- Neuer Filter **„Abrechnung“** (offen · vorbereitet · teilweise · abgeschlossen · Korrektur offen), serverseitig über `orders.billing_state`.
- Der Statusfilter „Abgerechnet“ entfällt; Altlinks auf `status=invoiced` werden auf „kaufmännisch abgeschlossen“ umgeleitet.

### 12.3 Auftragsdetail – Reiter „Abrechnung“ (nur mit `billing.read`)

1. **Kennzahlenleiste:** Auftragswert · Erbracht · Effektiv abgerechnet · Vorbereitet · Noch abrechenbar · Verbleibend (unbekannte Werte als Hinweis).
2. **Offene Leistungen** (Abschnittsüberschrift mit Anzahl): Positionen mit Menge aufgemessen/abgerechnet/offen und Rapporte mit offenem Betrag. Mehrfachauswahl und Aktion „Abrechnung erstellen“.
3. **Abrechnungen und Belege:** chronologische Tabelle mit Nummer, Art, Lexware-Nummer, Datum, vorbereitet und tatsächlich, Status, Korrekturkette eingerückt („storniert durch …“).
4. **Kaufmännischer Abschluss:** Statuszeile und Aktion „Kaufmännisch abschließen“ bzw. „Wieder öffnen“ (Admin), Prüfdialog mit offenen Punkten.

Die Kopfkarte des Auftrags zeigt zusätzlich das Abrechnungs-Badge. Der Statusschritt „Abgerechnet“ in der Statusleiste entfällt.

### 12.4 Abrechnungseditor

Eigene Detailseite `/billings/{id}`, kein Modal, weil die Formulare lang sind:

- **Kopf:** Art, Empfänger (Partnerauswahl mit Anschriften, Vorbelegung aus dem Auftragskunden), Zeitraum, Bemerkung.
- **Zeilen:** gruppiert nach Auftrag und Quelle. Mengenfeld mit Anzeige „verfügbar: 350,000 m“. Zeilen hinzufügen über „Offene Leistungen“, „Manuelle Zeile“, „Pauschale“.
- **Aktionen:** Speichern (Entwurf), Vorbereiten, Aufstellung (PDF), Beleg erfassen, Verwerfen.
- **Beleg erfassen:** Dialog mit Lexware-Nummer, Datum, Netto, PDF-Upload und Differenzanzeige mit Pflichtbegründung.
- **Korrekturbeleg:** aus einem gebuchten Beleg über das Kontextmenü „Korrektur / Gutschrift“, „Stornieren“, „Ersatzrechnung“. Grundauswahl mit Vorschau der Freigaben.

### 12.5 Liste „Abrechnungen“

- Serverseitige Liste mit Suche (interne und Lexware-Nummer, Kunde, Auftrag).
- Filter: Status, Art, Kunde, Zeitraum, „ohne Beleg“, „mit Differenz“.
- Sortierung; Karten- und Tabellenansicht.
- Primäraktion „Rechnung nacherfassen“. Die Neuanlage einer vorbereiteten Abrechnung startet vorzugsweise im Auftrag.

### 12.6 Rapporte und Aufmaße

- Rapportliste und -detail: Abrechnungsbadge (6.5) und Link auf die Abrechnung(en). Der Bewertungsbereich zeigt „abgerechnet in ABR-…“; „Wieder öffnen“ ist dann deaktiviert, mit Begründung.
- Aufmaßdetail: Spalte „abgerechnet“ je Position (nur `billing.read`). Hinweis bei Unterschreitung.

### 12.7 Übersicht (Startseite)

- KPI **„Abrechnung offen“** = Summe „Noch abrechenbar“ über alle nicht abgeschlossenen Aufträge, Hinweis „+ n Rapporte ohne Bewertung“. Link: Auftragsliste mit Filter „Abrechnung offen“.
- **Handlungsbedarf** (gruppiert, wie bestehend):
  - „n Abrechnungen vorbereitet, Beleg fehlt“;
  - „n Aufträge abgeschlossen, Abrechnung offen“;
  - „n Korrekturhinweise“ (Nachweis nach Abrechnung geändert, Überabrechnung);
  - „n Belege mit ungeklärter Differenz“.
- Datenquelle sind ausschließlich die `page()`-Methoden der Abrechnungs- und Auftragsdienste (Regel aus `AGENTS.md`).

### 12.8 Dokumente

Aufstellungs-PDF und Lexware-PDF erscheinen als neue Quellen in `DocumentService` (Rechte: `documents.read` + `billing.read`), mit Kontext Auftrag und Kunde.

### 12.9 Einzelunternehmer-Pfad

Minimalablauf ohne Vorbereitung: Auftrag abschließen → „Rechnung nacherfassen“ (Lexware-Nummer, Datum, Betrag, optional „alle offenen Leistungen zuordnen“) → „Kaufmännisch abschließen“. Drei Klicks und ein Formular. Die Vorbereitung ist ein Angebot, keine Pflicht.

---

## 13. Integration in bestehende Module [Vorschlag]

| Modul | Änderung |
|---|---|
| `OrderWorkRules` | Zustand statt Statusstring; Abschluss ersetzt `invoiced`; Prüfliste für den Abschluss |
| `OrderService` | `FORWARD` ohne `invoiced`; `closeBilling`, `reopenBilling`; Kennzahlen aus `BillingCalculator` |
| `WorkReportService` | `reopen`/`saveBilling` prüfen Abschluss und Abrechnungsbezug; Hinweis bei Korrektur eines abgerechneten Rapports; Abrechnungsstand in Liste/Detail |
| `MeasurementService` | Bestätigung bei Unterschreitung der abgerechneten Menge (im selben `BEGIN IMMEDIATE`) |
| `OfferService`/`OrderService` (Nachträge) | Statusprüfung beim Anlegen und Annehmen [E15] |
| `TimeTrackingService`, `CostTargets`, `DailyReportService`, `MaterialRequestService` | nur über `OrderWorkRules` (keine eigene Logik) |
| `MobileWorkspace` | Filter „Abgerechnet“ → „Abgeschlossen“ (kaufmännischer Stand für Monteure ohne Bedeutung), Beschriftungen |
| `DashboardService` | KPI und Handlungsbedarf (12.7) |
| `DocumentService` | neue Quellen |
| `SystemPurgePlanner` | Bereich „Abrechnungen“ |
| `ModuleService`, `AuthorizationPolicy`, `RolePermissions` | Modul aktivierbar, Routen, Rechte |
| Templates/JS mit Statusbeschriftungen | `invoiced` nur noch als historische Beschriftung |

### 13.9 Perspektive Lexware-API (später, optional, Modul `lexware`)

Lexware Office bietet eine öffentliche REST-API (API-Schlüssel je Organisation). Umfang, Belegarten, Ratenbegrenzung und Nutzungsbedingungen sind vor einer Umsetzung zu prüfen. Mögliche Ausbaustufen:

1. *Abgleich lesend:* Belegnummer, Datum, Betrag und Status zu bereits erfassten Calight-Abrechnungen abrufen und das PDF übernehmen.
2. *Entwurf übertragen:* eine vorbereitete Abrechnung als Rechnungsentwurf in Lexware anlegen. Calight bleibt dabei nicht führend für Nummern und Steuern.

Das Datenmodell braucht dafür nur `external_id`/`external_source` an `billings` (ergänzbar). Calight bleibt ohne Anbindung voll nutzbar. Zugangsdaten werden nach dem CardDAV-Muster verschlüsselt gespeichert.

---

## 14. Auswirkungen auf die spätere Nachkalkulation (Phase 6)

Die Abrechnung liefert die **Erlösseite** je Auftrag:

- effektiv abgerechnet (externe Beträge, nach Korrekturen);
- nicht berechnet (Kulanz und Gewährleistung zu Vertragspreisen);
- noch abrechenbar.

Durch `billing_lines.order_id` lassen sich Sammelrechnungen exakt aufteilen.

Phase 6 kombiniert:

- **Soll:** Auftragsgrundlage und Nachträge, inklusive Kalkulationskosten (`costs.read`).
- **Ist-Kosten:** Lohn aus `actualHoursForOrder` (Kostensatz-Snapshots), Material und Fremdleistung aus `costsByOrder`, optional Auslagen und Kilometer [Entscheidung in Phase 6].
- **Ist-Erlös:** aus `BillingCalculator`.

Daraus ergeben sich Deckungsbeitrag, Budgetverbrauch und Prognose (erbracht vs. Kosten bisher).

Voraussetzungen, die Phase 5 schafft:

- auftragsgenaue Erlöse;
- Trennung von Erlösminderung und Leistung;
- „unbekannt“ statt 0;
- Leistungswert je Position.

Mehr ist für Phase 6 nicht vorab nötig.

---

## 15. Teststrategie und kritische Sonderfälle

PHP-Tests werden vom Projektinhaber auf OMV ausgeführt. Je Teilphase sind neue Integrationstests vorgesehen, außerdem die Anpassung von `OrderStatusRulesTest`, `OrderManagementTest`, `WorkReportTest`, `MeasurementTest`, `DashboardTest`, `RouteAuthorizationTest`, `SystemPurgeTest` und `ModuleTest`.

| Bereich | Fälle |
|---|---|
| Migration | `invoiced` → `completed` + `legacy` mit Zeitpunkt aus dem Verlauf; keine erfundenen Belege; Sperren identisch; Beschreibung unverändert; Trigger verhindert neues `invoiced` |
| Sperrmatrix | jede Zeile aus 6.4 je Spalte, auch API-seitig; Monteur ohne Zugriff; Modul deaktiviert → 409 bei Schreiben |
| Mengen | 850/500/350; Teilmengen über mehrere Abrechnungen; Aufmaßkorrektur unter abgerechnet (Bestätigung, Hinweis); Bedarfsposition; Pauschalposition [E3] |
| Konkurrenz | zwei parallele Vorbereitungen derselben Menge; Versionskonflikt; Verwerfen gibt Reservierung frei |
| Rapporte | Teilabrechnung einer Position; `reopen` gesperrt nach Abrechnung; Korrekturrapport nach Abrechnung; Ausbuchung „im Vertrag enthalten“ |
| Abschläge | Gesamt- und Rest-Schlussrechnung, Storno eines Abschlags vor und nach der Schlussrechnung |
| Korrekturen | Kulanz (keine Freigabe), Mengenfehler (Teilfreigabe), Neuausstellung (Voll + Ersatz), mehrere Korrekturen, Untergrenze, Korrektur am abgeschlossenen Auftrag |
| Beträge | Differenz mit und ohne Begründung, Rundungscent, kumulierter Nachlass über drei Teilrechnungen trifft den Vertragsbetrag centgenau |
| Unbekannt | Regie ohne Summe, Rapporte ohne Bewertung, Betragsbeleg ohne Zuordnung → keine 0-Anzeige |
| Sammelrechnung | zwei Aufträge, ein Kunde; fremder Kunde abgelehnt; Erlös je Auftrag |
| Unveränderlichkeit | Trigger gegen Änderung gebuchter Belege; Referenzberichtigung nur mit Ereignis |
| Rechte/Lecks | Listen- und Detail-APIs ohne `commercial.read` bzw. `billing.read`; Dokumentprojektion |
| Datenbereinigung | Bereich vollständig, keine stille Kaskade |

---

## 16. Risiken und technische Schulden

1. **Umstellung von `OrderWorkRules`** (rund 35 Stellen in acht PHP-Dateien und zwei Templates): hohes Regressionsrisiko. Phase 5.1 deshalb ohne jede Abrechnungsfunktion durchführen und vollständig testen.
2. **CHECK auf `orders.status`:** Ein Entfernen von `invoiced` oder Hinzufügen von `cancelled` erzwingt den Neuaufbau einer zentralen Tabelle. Vermieden durch Trigger und Verzicht auf „Storniert“ [E1].
3. **Spiegelwert `orders.billing_state`:** kann veralten, wenn eine Änderung (z. B. Aufmaßabschluss, Rapportbewertung) ihn nicht aktualisiert. Gegenmaßnahmen: Aktualisierung zentral in einer Methode, Aufruf aus allen betroffenen Diensten in deren Transaktion, Test „Spiegelwert = Berechnung“. Alternative ohne Spiegel: Filter per Unterabfrage (bei wenigen hundert Aufträgen performant genug, aber ohne Sortierung). Entscheidung bei 5.2.
4. **Rundung des anteiligen Nachlasses:** Die Aufmaßsummen runden je Aufmaß. Die Abrechnung rechnet kumulativ (8.5). Beide Werte können um Cent abweichen. Das ist erklärbar, muss aber in der Oberfläche benannt werden.
5. **Rapportbewertung ist frei bepreist.** Es gibt keine Verrechnungssätze, daher hängt die Qualität der Regieabrechnung an der manuellen Bewertung. Verrechnungssätze je Auftrag oder Kunde sind ein möglicher späterer Ausbau (ROADMAP „Vor einer Implementierung noch festzulegen“, Punkt 2).
6. **Altbestand ohne Leistungszuordnung:** Offene Mengen sind dort zu hoch. Ein deutlicher Hinweis ist Pflicht; eine automatische Korrektur gibt es nicht.
7. **PDF-Anlagen:** `SimplePdf` erzeugt PDFs, kann aber vermutlich keine bestehenden PDFs zusammenführen. Ein Gesamt-PDF aus Aufstellung, Rapport- und Aufmaß-PDFs bräuchte eine Erweiterung oder eine neue Abhängigkeit, die nicht gewünscht ist. Vorschlag: Aufstellung mit Anlagenverzeichnis; die Anlagen werden als einzelne archivierte PDFs bzw. als ZIP-Download ausgeliefert (ZIP mit PHP-Bordmitteln, `ZipArchive`, im Image prüfen) [E17].
8. **Bekannte Altlücken** (Rapport `reopen`/`saveBilling` ohne Statusprüfung, Nachträge ohne Statusprüfung): werden in 5.1 geschlossen. Bis dahin unverändert.
9. **Kompakter Bestandscode** in `OrderService` (Einzeiler): Änderungen nur im betroffenen Bereich lesbarer formatieren (`AGENTS.md` 8). Kein Gesamt-Refactoring.

---

## 17. Empfohlene Implementierungsreihenfolge

| Phase | Inhalt | Migration | Bemerkung |
|---|---|---|---|
| 5.0 | Dieses Konzept, Entscheidungen | – | Abnahme vor 5.1 |
| 5.1 | Statustrennung: `orders.billing_*`, `order_billing_history`, Migration `invoiced` → Altbestand, `OrderWorkRules` auf Zustand, kaufmännischer Abschluss/Wiedereröffnung im Basissystem, Schließen der drei Lücken, Beschriftungen, Filter, Übersicht vorläufig „abgeschlossen, kaufmännisch offen“ | ja | ohne Abrechnungsfunktion; vollständig regressionsgetestet |
| 5.2 | Abrechnungsverwaltung: `billings`, `billing_lines` (manual, flat, progress_amount, unassigned_amount), `billing_events`, `billing_files`, Nacherfassung, Vorbereiten/Beleg erfassen/Verwerfen, Referenzberichtigung, Reiter und Menü, Modul aktivierbar, Rechte, `BillingCalculator` (Grundkennzahlen) | ja | Abschlagsrechnungen als reine Beträge sind hier bereits nutzbar |
| 5.3 | Korrekturen, Gutschriften, Stornos, Ersatzrechnung, Auftraggebergutschrift, Ausbuchung; Freigabelogik | ggf. nein | Freigabelogik ist im Datenmodell von 5.2 schon enthalten |
| 5.4 | Abrechnung aus Rapporten: Verfügbarkeit, Teilmengen, Sperre von `reopen`, Korrekturhinweis, Abrechnungsstand in Rapportlisten | nein | |
| 5.5 | Abrechnung aus Aufmaßen: Positionsmengen, kumulativer Nachlass, Unterschreitungsprüfung, Pauschalpositionen [E3], Abrechnungsspalte im Aufmaß | nein | |
| 5.6 | Schlussrechnung mit Abschlagsverrechnung (beide Modi), Teilrechnungen über mehrere Aufträge (Sammelrechnung) | nein | |
| 5.7 | Abrechnungsaufstellung/Leistungsnachweis als PDF, Anlagen, Dokumentprojektion | nein | [E17] |
| 5.8 | Übersicht (KPI, Handlungsbedarf), Auftragslistenfilter, CSV-Export, Prüfung „Altbestand“ [E11] | nein | |
| 5.9 | Gesamtreview, Datenbereinigung, Doku, Abnahme | – | |

**Abweichungen vom vorgegebenen Zuschnitt und Gründe:**

- **5.1 ohne jede Abrechnungsfunktion.** Die Statustrennung betrifft alle Module und muss für sich abgenommen werden.
- **Abschlagsrechnungen gehören in 5.2**, nicht erst in 5.6. Ein reiner Betragsbeleg ist trivial und für Bestandsaufträge sofort nützlich. 5.6 behandelt nur die Verrechnung in der Schlussrechnung und Sammelrechnungen.
- **Datenmodell für Korrekturen schon in 5.2.** Die Verwendung folgt in 5.3, damit später keine Migration der Zeilen nötig ist.
- **5.4/5.5** können getauscht werden, je nachdem, ob in der Praxis mehr Regie- oder mehr Angebotsaufträge abgerechnet werden.

---

## 18. Offene fachliche Entscheidungen

| Nr. | Frage | Empfehlung |
|---|---|---|
| E1 | Operativer Status „Storniert“? | Vorerst nein; Abschluss „Keine Abrechnung erforderlich“ mit Grund „storniert“ |
| E2 | Präfix der internen Abrechnungsnummer | `ABR`, ohne Verwechslungsgefahr mit Rechnungsnummern |
| E3 | Positionen ohne Aufmaß „nach Vertrag“ abrechnen? | Ja, ausdrücklich je Zeile, bis zur vereinbarten Menge |
| E4 | Reservierung erst beim Vorbereiten oder schon im Entwurf? | Erst beim Vorbereiten; Entwürfe zeigen den Verfügbarkeitsstand |
| E5 | Toleranz für Differenzen vorbereitet ↔ Lexware | Begründung immer Pflicht, bis 0,05 € „Rundungsdifferenz“ vorbelegt |
| E6 | Kaufmännischer Abschluss trotz offener Leistungen? | Ja, nach ausdrücklicher Bestätigung; Ausbuchung angeboten, nicht automatisch |
| E7 | Bruttobeträge erfassen? | Optional, nur zur Kontrolle; keine Steuerlogik |
| E8 | Rapportstatus „Bearbeitet“ in „Bewertet“ umbenennen? | Ja (nur Beschriftung) |
| E9 | Sammelrechnungen in der Oberfläche ab wann? | Datenmodell ab 5.2, Oberfläche in 5.6 |
| E10 | Modul `billing` standardmäßig aktiv? | Ja |
| E11 | Prüfhinweis für Bestandsaufträge ohne Abrechnungsdaten? | Ja, einmalig mit „Geprüft“ |
| E12 | Vorbelegter Rechnungsempfänger am Auftrag? | Ja, optional; sonst Auftragskunde mit Rechnungsanschrift |
| E13 | Korrekturrapport nach Abrechnung: neue Fassung automatisch übernehmen? Eigenes Recht `billing.close`? | Nein (nur Hinweis, Differenz bewusst abrechnen); kein eigenes Abschlussrecht |
| E14 | Freigebende Korrektur an kaufmännisch abgeschlossenem Auftrag | Nur nach Wiedereröffnung, außer mit gleichzeitiger Ersatzrechnung |
| E15 | Nachträge an kaufmännisch abgeschlossenen Aufträgen sperren? | Ja (bisher ungeprüft) |
| E16 | Eigene Navigationsgruppe „Kaufmännisch“? | Nein, „Abrechnungen“ unter Auftragsabwicklung |
| E17 | Anlagen zur Abrechnungsaufstellung als ein PDF? | Nein; Anlagenverzeichnis und einzelne PDFs oder ZIP; keine neue Abhängigkeit |
| E18 | Verrechnungssätze für Regie (Stundensatz je Auftrag/Kunde)? | Nicht in Phase 5; späterer Ausbau |
