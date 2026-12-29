# Abrechnungsmanagement – Bestandsanalyse und Konzept (Phase 5.0)

**Stand:** 20.12.2026 · **Status:** Architektur und Phasenaufteilung freigegeben (20.12.2026); Entscheidungen E1–E18 getroffen (Abschnitt 18). Phase 5.1 (Statustrennung, Migrationen `0065`/`0066`) ist umgesetzt und abgenommen; Phase 5.2 (Abrechnungsverwaltung, Migration `0067`) ist umgesetzt (Stand und Abweichungen in Abschnitt 19, PHP-Tests auf OMV ausstehend). Abschnitte späterer Teilphasen bleiben bis zu ihrer Umsetzung Planung. Seit 20.12.2026 gilt die Architekturentscheidung „Unabhängigkeit von der Buchhaltungssoftware“ (Abschnitt 1.3) für die gesamte Phase 5.

Kennzeichnung in diesem Dokument:

- **[Bestand]** – im aktuellen Code oder in den Migrationen bis `0064` nachgewiesen (mit Pfad);
- **[Vorschlag]** – Empfehlung dieses Konzepts;
- **[Entscheidung]** – fachliche Frage, die gemeinsam entschieden wurde (Liste und Ergebnis in Abschnitt 18).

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

| Zuständig | Buchhaltungssoftware (extern, z. B. Lexware Office, sevdesk, manuell) | Calight |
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

Es gibt keine zwingende API-Anbindung: externe Belege werden manuell referenziert. Spätere Schnittstellen zu Buchhaltungssoftware sind eine optionale Perspektive (Abschnitt 13.9).

### 1.3 Architekturentscheidung: Unabhängigkeit von der Buchhaltungssoftware (verbindlich, 20.12.2026)

Calight funktioniert vollständig unabhängig von der verwendeten Buchhaltungssoftware. Lexware Office ist nur ein Beispiel für ein mögliches externes Programm; ebenso müssen andere Programme (z. B. sevdesk) und manuell erstellte Rechnungen funktionieren. Für alle Teilphasen von Phase 5 und spätere Phasen gilt:

- Oberfläche, Datenbank, Dienste, API/JSON, Meldungen, Tests und Dokumentation verwenden **herstellerneutrale Begriffe**. Bevorzugte Begriffe der Oberfläche: Externe Belegnummer, Rechnungsnummer, Belegdatum, Rechnungsbetrag, Rechnung erfassen, Externer Buchhaltungsbeleg, Rechnungs-PDF, Buchhaltungssoftware.
- Technische Namen: `external_number`, `external_date`, `external_net_total`, `external_gross_total`, `external_reference`, `external_system` (optionale Angabe des Programms, nie Voraussetzung), dazu `external_issuer` (künftige Aussteller/Nummernkreise im Doppelschutz).
- Die interne Abrechnungsnummer (`ABR…`) bleibt unabhängig von externen Belegnummern.
- Keine Herstellerabhängigkeit und keine konkrete Schnittstelle in Phase 5. Künftige Schnittstellen (z. B. Lexware Office, sevdesk) werden austauschbar über das vorgesehene Modul `accounting` („Buchhaltungsanbindung“) angebunden; die Buchhaltungssoftware kann später optional in den Einstellungen hinterlegt werden.
- Hersteller dürfen in der Dokumentation als Beispiel genannt werden.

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
  - `order_object_history` für Objektwechsel (`0053`, umbenannt in `0085`).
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
   - `orders/show.php`, `orders/index.php`, `objects/show.php`, `contacts/show.php`;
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
| `DocumentArchive`, `LetterheadPdf`, `FileResponse`, `AttachmentStore` | Archivierte Abrechnungsaufstellung, Upload des Rechnungs-PDF |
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
 Erbrachte Leistung          Abrechnung (Calight)            Externer Beleg (Buchhaltungssoftware)
 ─────────────────           ────────────────────            ────────────────────────
 Auftragsposition  ─┐        Abrechnung ABR-2027-001  ──────▶ Rechnung RE-1234
   + Aufmaßmengen   ├──────▶   Zeilen mit Menge/Betrag        Datum, Nettobetrag, PDF
 Rapport-Bewertung ─┤          Status, Empfänger, Zeitraum
 Manuelle Leistung ─┘          Leistungsnachweise
```

1. **Erbrachte Leistungen** [Bestand]: Auftragsgrundlage und Nachträge (Soll), abgeschlossene Aufmaße (erbrachte Mengen), bewertete Rapporte (Regieleistungen). Sie werden durch die Abrechnung nie verändert.
2. **Abrechnung** [Vorschlag]: ein Calight-Vorgang mit interner Nummer und Zeilen, die auf Leistungen verweisen (Menge und/oder Betrag). Eine Abrechnung entspricht genau **einem** (geplanten) externen Beleg.
3. **Externer Beleg** [Vorschlag]: externe Belegnummer, Belegdatum, tatsächlicher Nettobetrag und optional das PDF. Er wird als Teil der Abrechnung erfasst; einen eigenen Datensatztyp gibt es nicht (Abschnitt 7.2).

### 4.2 Grundsätze [Vorschlag]

1. **Eine Abrechnung = ein externer Beleg.** Auch Korrekturen, Gutschriften und Stornos sind eigene Abrechnungen mit Bezug auf ihr Original. Das hält das Modell flach und deckt sich mit üblicher Buchhaltungssoftware.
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
5. Rechnung in der Buchhaltungssoftware erstellen (manuell anhand der Aufstellung).
6. **„Externen Beleg erfassen“:**
   - Rechnungsnummer, Belegdatum und tatsächlichen Nettobetrag eintragen, optional das PDF hochladen.
   - Weicht der Nettobetrag ab, ist eine Begründung Pflicht.
   - Die Reservierung wird zu „abgerechnet“. Die Abrechnung ist ab dann unveränderlich.
7. Optional: **„Verwerfen“** einer vorbereiteten Abrechnung ohne externen Beleg. Die Reservierung wird aufgehoben; Nummer und Protokoll bleiben erhalten.

### 5.2 Nacherfassung (Rechnung ohne vorherige Vorbereitung)

Typisch für Altbestand oder wenn direkt in der Buchhaltungssoftware fakturiert wurde:

1. Im Auftrag oder unter „Abrechnungen“ wählen: „Bestehende Rechnung nacherfassen“.
2. Externe Belegdaten (Rechnungsnummer, Belegdatum, Rechnungsbetrag) eintragen.
3. Optional Leistungen zuordnen (gleiche Auswahl wie in 5.1, Verfügbarkeit wird geprüft) oder als **Betragsbeleg ohne Leistungszuordnung** speichern.
4. Ein Betragsbeleg mindert den vertraglich verbleibenden Betrag, aber keine Mengen. Der Auftrag erhält dann den Hinweis „Belege ohne Leistungszuordnung – offene Mengen ggf. zu hoch“.

### 5.3 Abschlagsrechnung

Eine Abschlagsrechnung ist ein reiner Nettobetrag (mit Bezeichnung, Leistungszeitraum und Bemerkung) ohne Mengenbezug. Sie zählt als gestellter Betrag, aber nicht als abgerechnete Leistung. Prozentsätze, Zahlungspläne, Meilensteine und Leistungsfortschritt sind bewusst nicht vorgesehen (Phase 5.6, Abschnitt 30).

### 5.4 Teilrechnung

Eine Teilrechnung rechnet konkrete Mengen oder Rapportleistungen endgültig ab. Sie zählt als Betrag und als Leistung. Abschläge werden ausschließlich in der Schlussrechnung verrechnet (Entscheidung Phase 5.6, Abschnitt 30); die Schlussrechnung zieht Teilrechnungen nicht erneut ab, weil deren Leistungen bereits verbraucht sind.

### 5.5 Schlussrechnung

1. Sie enthält die noch verfügbaren Leistungen (Vorschlag, im Editor änderbar).
2. Die bisherigen **Abschläge** werden als Verrechnungszeilen ausgewiesen.
3. Neue Schlussrechnungen werden als *Restrechnung* (`final_mode = 'remaining'`) geführt: Der Rechnungsbetrag ist der Rest nach Verrechnung. Der Modus *Gesamtrechnung* (`total`) bleibt in der Berechnung für Altbestände unterstützt.
4. Beide Varianten liefern denselben effektiven Erlös, weil `BillingCalculator` die Abschläge nur einmal zählt (8.4a). Regeln im Einzelnen: Abschnitt 30.

### 5.6 Sammelrechnung (entfallen)

Auftragsübergreifende Sammelrechnungen sind mit Phase 5.6 als Anforderung entfallen (Entscheidung vom 22.12.2026). Jede Abrechnung bezieht sich auf genau einen Auftrag; innerhalb eines Auftrags werden Aufmaß-, Vertrags- und Rapportleistungen weiterhin gemeinsam abgerechnet. Abschläge und Schlussrechnungen sind auftragsbezogen (höchstens eine wirksame Schlussrechnung je Auftrag, E9). Die vorhandenen Spalten (`billing_lines.order_id`) bleiben unverändert.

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
4. Bleiben offene Vorgänge oder Leistungen übrig, muss der Anwender sie ausdrücklich bestätigen **und begründen** [E6]. Calight bucht sie nicht automatisch aus; ab 5.3 bietet der Dialog eine Ausbuchung (`write_off`) an.
5. Vorbereitete Abrechnungen (Reservierungen, ab 5.2) blockieren den Abschluss, bis ihr Beleg erfasst oder sie verworfen sind [E6].
6. Recht: `billing.close` (Büro, Administratoren) [E13].
7. **Wiedereröffnung:** nur Administratoren, mit Begründung, protokolliert in `order_billing_history`.

---

## 6. Statusmodell und Sperrmatrix

### 6.1 Operativer Auftragsstatus [Vorschlag]

`open` (Offen) → `in_progress` (In Bearbeitung) → `completed` (Abgeschlossen). Die Rücknahme um einen Schritt bleibt unverändert (nur Administratoren, mit Begründung). `invoiced` wird nicht mehr gesetzt.

**Storniert** [Entscheidung E1]: fachlich sinnvoll für Aufträge, die nie ausgeführt werden. Technisch erfordert ein neuer Wert im CHECK von `orders.status` unter SQLite einen **Neuaufbau der Tabelle `orders`**. Auf sie verweisen rund 16 Tabellen; Vorbild für einen solchen Neuaufbau ist Migration `0018`. Entschieden (E1):

- „Storniert“ wird **vorerst nicht** als Status eingeführt (späterer Ausbau, ROADMAP).
- Bis dahin: operativ abschließen und kaufmännisch „Keine Abrechnung erforderlich“ mit Begründung „Auftrag storniert“.
- Ein späterer Ausbau erfolgt gemeinsam mit einem ohnehin fälligen Neuaufbau der Tabelle `orders`.

Den alten Wert `invoiced` aus dem CHECK zu entfernen, erfordert denselben Neuaufbau. Der CHECK bleibt deshalb; Trigger verhindern neue `invoiced`-Werte bei `INSERT` und `UPDATE`.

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

**Warum so:** Gespeichert wird nur, was ein Mensch entscheidet. Alles andere würde bei jeder Korrektur veralten. Die Berechnung läuft je Auftrag und in Listen direkt über aggregierte SQL-Abfragen. **Kein Spiegelwert** (`orders.billing_state` entfällt): Es gibt keine zweite, potenziell veraltete Wahrheitsquelle. Ob für Filter und Sortierung später eine Optimierung nötig ist, wird in Phase 5.2 anhand gemessener Anforderungen entschieden (Abschnitt 16).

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
| Berichtigung externer Referenzdaten | ✔ | ✔ | ✔ | ✔ | neu |
| Ausbuchung (`write_off`) | ✔ | ✔ | ✔ | ✖ | neu |
| Beschaffung (Bestellungen, Lieferungen, Lieferantenbelege, Zahlungen) | ✔ | ✔ | ✔ | ✔ | ✔ (unverändert) |
| Auftragsdaten (Bezeichnung, Beschreibung, Objekt, Ansprechpartner, Mitarbeiter) | ✔ | ✔ | ✔ | ✔ | ✔ (unverändert) |
| Operative Statusrücknahme `completed → in_progress` | – | – | ✔ (Admin) | ✖ (erst kaufm. Wiedereröffnung) | Admin |
| Kaufmännischer Abschluss (`billing.close`) | ✖ | ✖ | ✔ | – | „Abgerechnet“ setzen |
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
    billings ||--o{ billing_files : "Aufstellung, Rechnungs-PDF"
    orders ||--o{ order_billing_history : "Abschluss/Wiedereröffnung"
```

### 7.2 Tabellen

**`billings`** – eine Abrechnung bzw. ein externer Beleg

| Spalte | Inhalt |
|---|---|
| `id` | UUID |
| `billing_number` | intern, Nummernkreis `billing` mit Präfix `ABR` (in der Nummernkreisverwaltung wie alle Kreise konfigurierbar, [E2]), erst bei „Vorbereiten“ bzw. Nacherfassung |
| `kind` | Basisbelege: `invoice` · `partial` · `progress` (Abschlag) · `final` · `replacement` (Ersatzrechnung) · `client_credit` (Abrechnungsgutschrift des Auftraggebers = Gutschriftsverfahren, erlöserhöhend). Korrekturbelege: `credit` (Rechnungskorrektur/Gutschrift an unseren Kunden) · `cancellation` (Storno). Intern: `write_off` (ohne externen Beleg). Vorzeichen siehe 8.4 |
| `final_mode` | bei `final`: `total` (Gesamtrechnung abzüglich Abschläge) oder `remaining` |
| `status` | `draft` · `prepared` · `booked` · `discarded` |
| `origin` | `prepared` (Ablauf 5.1) · `recorded` (Nacherfassung) · `legacy` (Migration, siehe 11) |
| `customer_id` | Pflicht (Auftraggeber). Alle Zeilenaufträge gehören zu diesem Kunden (Dienstprüfung) |
| `recipient_contact_id`, `recipient_address_key`, `recipient_snapshot` | Rechnungsempfänger (Kontakt + Anschrift, Text-Snapshot bei „Vorbereiten“) |
| `related_billing_id` | Ursprungsbeleg bei `credit`, `cancellation` (Pflicht) und `replacement` (storniertes Original); optional bei `client_credit` (Bezug auf eine ersetzte Auftraggebergutschrift) |
| `reason_code`, `reason_text` | Pflicht bei Korrekturen und `write_off` (Abschnitt 9.2) |
| `release_mode` | bei Korrekturen: `none` · `partial` · `full` (Leistungsfreigabe) |
| `period_from`, `period_to` | Leistungszeitraum |
| `prepared_net_total` | Summe der Zeilen beim Vorbereiten (unveränderlich) |
| `external_number`, `external_kind_label`, `external_date`, `external_net_total`, `external_gross_total` (optional, [E7]) | Externe Belegdaten (herstellerneutral) |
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

**`billing_files`**: Aufstellungs-PDF (archiviert, Prüfsumme) und hochgeladenes Rechnungs-PDF (Inhaltstyp mit `finfo` geprüft), Ablage unter `APP_DOCUMENTS_PATH/billings/<id>/`.

**`billing_events`**: unveränderlicher Verlauf (Anlage, Vorbereiten, Verwerfen, Beleg erfasst, Referenzberichtigung mit `before_json`/`after_json`, Notizen) mit Benutzer und Zeitpunkt, ohne Beträge im Freitext (wie `purchase_order_history`).

**`orders`** (additiv): `billing_closed_at`, `billing_closed_by_user_id`, `billing_closure_kind`, `billing_closure_reason` (Phase 5.1); optional `billing_recipient_contact_id`/`billing_recipient_address_key` als Vorbelegung [E12, Phase 5.2]. Kein Spiegelwert des berechneten Abrechnungsstands.

**`order_billing_history`**: Abschluss und Wiedereröffnung (Art, Begründung, Benutzer, offene Punkte als JSON), analog `order_status_history`. Alternative: die bestehende `order_status_history` um Arten erweitern. Das erfordert wegen der CHECKs einen Neuaufbau, daher wird eine eigene Tabelle empfohlen.

### 7.3 Datenbankregeln

- Trigger gegen `UPDATE`/`DELETE` von `booked`-Abrechnungen und ihren Zeilen. Ausnahmen: die protokollierte Referenzberichtigung (nur die Spalten `external_*`, nur über den Dienst, mit Ereignis in derselben Transaktion) und `system_purge_guard`.
- CHECKs: Zeilenart passt zu den Referenzspalten; `related_billing_id` ist Pflicht bei `credit`/`cancellation`/`replacement`; `write_off` hat keine `external_*`-Werte.
- Indizes: `billing_lines(order_id)`, `(target_source_type,target_source_id,target_node_id)`, `(work_report_billing_item_id)`, `billings(customer_id,status)`, `billings(related_billing_id)`.
- **Doppelabrechnungsschutz** im Dienst innerhalb von `BEGIN IMMEDIATE`. Ein UNIQUE-Index reicht nicht, weil Teilmengen erlaubt sind (Abschnitt 8.6).

### 7.4 Bewusst nicht vorgesehen

- keine Kopie der Rechnungspositionen aus der Buchhaltungssoftware;
- keine Zahlungen, Fälligkeiten oder Mahnstufen;
- keine Steuerlogik;
- kein eigener Belegeditor.

---

## 8. Berechnungsregeln und Beispielrechnungen [Vorschlag]

Alle Werte netto, `BigDecimal`, Geld HalfUp auf 2 Stellen, Mengen 3 Stellen (`Domain\Calculation\Decimal`). Eine einzige neue Berechnungsstelle `Domain\Billing\BillingCalculator`: PDF, Liste, Übersicht und Nachkalkulation konsumieren ihr Ergebnis.

### 8.1 Leistungsarten und Leistungswert

Nicht jede dokumentierte Leistung ist zusätzlich abrechenbar. Jede Leistung gehört genau zu einer Art; nur die ersten beiden bilden den **Leistungswert**:

| Leistungsart | Herkunft | Leistungswert | Auftrags-/Vertragswert | Abrechenbar |
|---|---|---|---|---|
| **Vertragsleistung** | Positionen der Auftragsgrundlage und angenommener Nachträge (Mengen aus Aufmaßen oder „nach Vertrag“, E3) | ✔ Menge × Vertragspreis (mit anteiligem Nachlass) | ist Teil davon | ✔ |
| **Zusätzlich abrechenbare Regieleistung** | bewertete Rapportpositionen, die ausdrücklich als zusätzlich abrechenbar gelten (Regieaufträge immer; bei Angebotsaufträgen Mehrleistung ohne Nachtrag) | ✔ Bewertung | nicht Teil davon, getrennt ausgewiesen („Mehrleistungen außerhalb des Vertrags“) | ✔ |
| **Vertraglich enthaltene Leistung** | Rapport dokumentiert Arbeiten, die durch Vertragspositionen oder Pauschalen abgegolten sind | ✖ (sonst doppelt) | mindert den verbleibenden Vertragswert **nicht** zusätzlich | ✖ |
| **Reiner Leistungsnachweis** | Rapport ohne Abrechnungsabsicht (z. B. Dokumentation, Bestätigung vor Ort) | ✖ | – | ✖ |
| **Gewährleistungsarbeit** | Nachbesserung eigener Leistung | ✖ | – | ✖ |
| **Nicht berechnete Leistung** | an sich abrechenbare Leistung, bewusst nicht berechnet (Kulanz, Ausbuchung `write_off`) | zählt als erbracht, Wert gesondert („nicht berechnet“) | wie abgerechnet behandelt (erledigt) | ✖ (erledigt) |

Regeln:
- Ein Rapport erhält in Phase 5.4 eine **Abrechnungseinordnung** (zusätzlich abrechenbar · vertraglich enthalten · reiner Nachweis · Gewährleistung). Standard: Regieauftrag → zusätzlich abrechenbar; Angebotsauftrag → bewusst zu wählen. Nur „zusätzlich abrechenbar“ verlangt eine Bewertung und erscheint unter den offenen Leistungen.
- Rapporte der übrigen Arten verändern weder Leistungswert noch verbleibenden Vertragswert. Ihre **Arbeitszeiten und tatsächlichen Kosten** bleiben unverändert vollständig Teil der zentralen Stundenbasis und der Nachkalkulation (Gewährleistungskosten werden dort gesondert ausgewiesen).
- Eine nicht berechnete Leistung ist erledigt, ohne Erlös. Sie wird nie zur offenen Leistung, auch nicht durch Korrekturen anderer Belege.

### 8.2 Kennzahlen je Auftrag

| Kennzahl | Definition | Bei unvollständigen Daten |
|---|---|---|
| Ursprünglicher Auftragswert | `basis.calculation.netTotal` [Bestand] | Regieauftrag: „keine vereinbarte Summe“ |
| Angenommene Nachträge | Σ `order_addenda.net_total` [Bestand] | – (0, wenn keine) |
| Aktueller Auftragswert | beides zusammen [Bestand, `currentContractNetTotal`] | Regie ohne Nachträge: „keine vereinbarte Summe“ |
| Erbrachter Leistungswert | Vertragsleistung (8.1) + zusätzlich abrechenbare Regieleistung | Rapporte „zusätzlich abrechenbar“ ohne Bewertung: „mindestens“ (sie können nur erhöhen) |
| Abgerechnete Leistung | Σ Leistungszeilen (position, work_report_item, manual, flat) wirksamer Belege − Σ Freigaben (`release`) | – |
| Zur Abrechnung vorbereitet | Σ `prepared_net_total` der Abrechnungen im Status `prepared` | – |
| Gestellte Belege | Σ Wirkung (8.4) aller gebuchten Basisbelege | siehe 8.3 „Unbekannte Beträge“ |
| Korrekturen und Stornos | Σ Wirkung aller gebuchten Korrekturbelege | siehe 8.3 |
| Effektiv abgerechnet (Erlös) | gestellte Belege + Korrekturen (Schlussrechnung `total`: abzüglich verrechneter Abschläge) | siehe 8.3 |
| Endgültig nicht berechnet | Σ `line_total` der `write_off`-Zeilen (zu Vertrags-/Bewertungspreisen, kein Erlös) | – |
| Offene Abschläge | Σ Wirkung der Abschlagsrechnungen − Σ bereits verrechnete Abschläge (`progress_deduction`) | – |
| **Mengenmäßig offene Leistung** | erbrachter Leistungswert − abgerechnete Leistung − nicht berechnet − reserviert (Leistungsebene, je Ziel 8.6) | Rapporte ohne Bewertung: „mindestens“ |
| **Finanziell noch abrechenbar** | max(0; mengenmäßig offene Leistung − offene Abschläge) | wie oben |
| Abschlagsüberhang | max(0; offene Abschläge − mengenmäßig offene Leistung) | – |
| Verbleibender Vertragswert | aktueller Auftragswert − abgerechnete Vertragsleistung − nicht berechnete Vertragsleistung − offene Abschläge | Regie ohne Summe: „keine vereinbarte Summe“ |
| Noch nicht erbracht | aktueller Auftragswert − erbrachte Vertragsleistung (≥ 0, Überschreitung gesondert) | Regie: entfällt |

Zusätzlich abrechenbare Regieleistung an Angebotsaufträgen gehört nicht zum Vertragswert. Sie mindert den verbleibenden Vertragswert nicht und wird als „Mehrleistungen außerhalb des Vertrags“ getrennt gezeigt.

### 8.3 Unbekannte Beträge

Fehlende Werte werden nie als 0 € angezeigt. Die Darstellung hängt davon ab, in welche Richtung die unbekannten Bestandteile wirken können:

- **„mindestens X €“** nur, wenn unbekannte Bestandteile den Wert ausschließlich **erhöhen** können (z. B. erbrachter Leistungswert oder mengenmäßig offene Leistung mit noch nicht bewerteten, als abrechenbar eingeordneten Rapporten).
- In **allen anderen Fällen** (z. B. effektiv abgerechnet, wenn eine Korrektur, ein Storno oder eine Auftraggebergutschrift ohne bekannten Betrag vorliegt; verbleibender Vertragswert mit unbekannten Belegen): **„bekannte Teilsumme X €“** mit dem Hinweis „Datenstand unvollständig: n Belege ohne Betrag“. Keine Mindest- oder Höchstangabe.
- Ein Ergebnis, das von einem unbekannten Wert abhängt (z. B. „Finanziell noch abrechenbar“ bei unbekannten Abschlagsbeträgen), wird als „nicht bestimmbar“ gezeigt.

Nach Konzept ist der Nettobetrag bei der Belegerfassung Pflicht (11.3); unbekannte Belegbeträge sollen daher die Ausnahme bleiben. Die Regel gilt trotzdem für alle Kennzahlen, Listen, die Übersicht und die Nachkalkulation.

### 8.4 Vorzeichen, Wirkung und Korrekturgrenzen

Externe Beträge werden immer **positiv** erfasst (wie bei Lieferantenbelegen). Die Wirkung ergibt sich aus dem **wirtschaftlichen Vorzeichen** σ:

| Belegart | σ | Bedeutung |
|---|:-:|---|
| `invoice`, `partial`, `progress`, `final`, `replacement` | +1 | eigene Rechnung, erhöht den Erlös |
| `client_credit` | +1 | Abrechnungsgutschrift des Auftraggebers für unsere Leistung (Gutschriftsverfahren): ersetzt unsere Rechnung, **erhöht den Erlös** |
| `credit` | −σ(Ursprung) | Rechnungskorrektur/Gutschrift an unseren Kunden: kehrt die Wirkung des Ursprungsbelegs (teilweise) um |
| `cancellation` | −σ(Ursprung) | Storno: kehrt die Wirkung des Ursprungsbelegs ganz oder teilweise um |
| `write_off` | 0 | kein Erlös |

- **Wirkung** eines Belegs = σ × Betrag; Schlussrechnung `total`: σ × (Betrag − verrechnete Abschläge).
- Ein Korrekturbeleg verweist immer auf genau einen Ursprungsbeleg. Ursprung kann ein Basisbeleg oder selbst ein Korrekturbeleg sein (z. B. Storno einer fehlerhaften Gutschrift: σ = −(−1) = +1). Damit gilt für jede Kette dieselbe Regel; Sonderfälle je Art entfallen.
- Eine Korrektur der Auftraggebergutschrift (der Auftraggeber kürzt seine eigene Gutschrift) wird als `credit` mit Ursprung `client_credit` erfasst und **mindert** den Erlös. Eine zusätzliche Gutschrift des Auftraggebers ist ein neuer `client_credit` (+1).
- **Korrekturgrenze:** Σ Beträge aller direkten Korrekturbelege eines Ursprungs ≤ Betrag des Ursprungs abzüglich der Beträge bereits wirksamer Stornos dieses Ursprungs (Restbetrag, wie `remaining` im `PurchaseCostCalculator`). Für Brutto gilt dieselbe Grenze, sofern Bruttobeträge erfasst sind (E7).
- **Mengengrenze:** Freigaben (`release`) dürfen je Originalzeile höchstens deren Menge abzüglich bisheriger Freigaben freigeben.
- **Zeilen:** `release` und `progress_deduction` wirken negativ; `amount_correction` mit ausdrücklichem Vorzeichen innerhalb der Korrekturgrenze.
- Berechnet wird ausschließlich in `BillingCalculator`.

### 8.4a Abschläge und Leistungsverrechnung

Mengenmäßig offene Leistung (Leistungsebene) und finanziell noch abrechenbarer Betrag (Betragsebene) werden getrennt geführt.

| Beispiel | Betrag |
|---|---:|
| Auftragswert | 20.000,00 € |
| Abschlag (gebucht, noch nicht verrechnet) | 10.000,00 € |
| Erbrachter Leistungswert (noch nicht abgerechnet) | 15.000,00 € |
| Mengenmäßig offene Leistung | 15.000,00 € |
| **Finanziell noch abrechenbar** | **5.000,00 €** |

Eine Teil- oder Schlussrechnung schlägt die offenen Leistungen (15.000 €) **und** die Verrechnung des offenen Abschlags (−10.000 €) vor; der Beleg beträgt 5.000 €. Danach sind 15.000 € Leistung abgerechnet, der Abschlag ist verrechnet, offen sind 0 €. Calight schlägt nie erneut 15.000 € vor, solange der Abschlag unverrechnet ist; der Vorschlag zeigt immer beide Ebenen.

- Verrechnung (`progress_deduction`) ist seit Phase 5.6 nur in Schlussrechnungen zulässig, je Abschlag höchstens dessen noch verrechenbarer Betrag und insgesamt höchstens die Leistungszeilen des Belegs (keine negativen Rechnungen, 0,00 € zulässig). Die Schlussrechnung schlägt alle offenen Abschläge des Auftrags vor; Teilverrechnung und Ausschluss sind möglich.
- **Abschläge übersteigen den Leistungsstand** (z. B. Abschläge 18.000 €, erbracht 15.000 €): Die Schlussrechnung zeigt die Überdeckung von 3.000 € deutlich an und lässt sich erst nach Kürzung der Verrechnung vorbereiten (keine stille Kappung). Der nicht verrechnete Abschlagsrest bleibt sichtbar offen; die Klärung (z. B. Rechnungskorrektur des Abschlags) erfolgt bewusst außerhalb der Schlussrechnung. Calight erzeugt keine Gutschrift und bucht nichts automatisch aus (Phase 5.6, Abschnitt 30.6).
- Wird ein Abschlag storniert, sinken die offenen Abschläge; bereits verrechnete Teile müssen vorher durch Korrektur des verrechnenden Belegs gelöst werden (Grenze 8.4).

Weiteres Beispiel (Erlösminderung ist nicht „wieder offen“):

| | Betrag |
|---|---:|
| Aktueller Auftragswert | 27.500,00 € |
| Gestellte Rechnungen (Leistung) | 20.000,00 € |
| Kulanzgutschrift (`credit`, `goodwill`, `release_mode=none`) | −500,00 € |
| **Effektiv abgerechnet** | **19.500,00 €** |
| **Verbleibender Vertragswert** | **7.500,00 €** |

Die Kulanz mindert nur den Erlös, nicht die abgerechnete Leistung (27.500 − 20.000 = 7.500 €).

Schlussrechnung mit zwei Abschlägen:

| Beleg | Art | Betrag | Wirkung |
|---|---|---:|---:|
| Abschlag 1 | progress | 10.000,00 | +10.000,00 |
| Abschlag 2 | progress | 8.000,00 | +8.000,00 |
| Schlussrechnung (Gesamt 27.500, `final_mode=total`, Verrechnung 18.000) | final | 27.500,00 | +9.500,00 |
| **Summe** | | | **27.500,00** |

Mit `final_mode=remaining` weist der Beleg 9.500,00 aus, mit gleicher Wirkung.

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
- Entschieden (E3): Eine Position darf ohne Aufmaß abgerechnet werden, wenn der Anwender „nach Vertrag abrechnen“ **ausdrücklich je Position** wählt. Grenze: vereinbarte Menge abzüglich bereits abgerechneter, reservierter und nicht berechneter Mengen. Die Zeile erhält das Kennzeichen „ohne Aufmaß“.
- Liegen für dieselbe Position Aufmaße vor, gilt als erbracht das Maximum aus aufgemessener Menge und (bei „nach Vertrag“) vereinbarter Menge; eine Mengenüberschreitung der vereinbarten Menge bleibt nur über Aufmaße möglich.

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
  - Ein vertraglich abgegoltener Rapport wird als „vertraglich enthalten“ eingeordnet (8.1) und ist damit nicht abrechenbar; er braucht keine Ausbuchung.
  - Ein Rapport mit abgerechneten Positionen kann nicht wieder geöffnet werden.
  - Ein Korrekturrapport, der einen abgerechneten Rapport ersetzt, übernimmt nichts automatisch. Er erzeugt den Hinweis „Nachweis nach Abrechnung geändert“. Das Büro bewertet die neue Fassung; abrechenbar ist nur die Differenz, die es ausdrücklich zuordnet [E13].

### 8.7 Regieaufträge

- Ohne vereinbarte Summe gibt es keinen verbleibenden Vertragswert („keine vereinbarte Summe“), aber „noch abrechenbar“ aus bewerteten Rapporten.
- Rapporte ohne Bewertung werden als Anzahl angezeigt und nie als 0 € gewertet.
- Nachträgliche Preisvereinbarung (z. B. Pauschale statt Stunden): Rapportpositionen per `write_off` mit Grund „durch Pauschale abgegolten“ ausbuchen und eine `flat`-Zeile abrechnen. Beides ist sichtbar verknüpft (gleiche Abrechnung oder Verweis im Grundtext).

### 8.8 Rundungsdifferenzen

- `prepared_net_total` ist die Summe der gerundeten Zeilen; die Buchhaltungssoftware rundet unter Umständen anders.
- Jede Abweichung wird angezeigt. Eine Begründung ist immer Pflicht; bis einschließlich 0,05 € ist „Rundungsdifferenz“ vorbelegt [E5].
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
| Rechnungskorrektur/Gutschrift an Kunden (`credit`) | Ursprung Pflicht | kehrt die Wirkung des Ursprungs teilweise um (bei eigener Rechnung: Erlös −), Leistungen je `release_mode` |
| Storno (`cancellation`) | Ursprung Pflicht | kehrt die Wirkung des Ursprungs ganz/teilweise um, Leistungen je `release_mode` |
| Ersatzrechnung (`replacement`) | storniertes Original | Erlös +, Leistungen erneut abgerechnet |
| Abrechnungsgutschrift des Auftraggebers (`client_credit`) | – | Gutschriftsverfahren: der Auftraggeber rechnet unsere Leistung ab. **Erlös +**, Leistungen abgerechnet wie bei einer Rechnung. Kürzungen durch den Auftraggeber: `credit` mit Ursprung `client_credit` (Erlös −) |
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

- Mehrere Korrekturen zu einem Beleg sind erlaubt. Vorzeichen und Grenzen ausschließlich nach 8.4: Die Summe der Korrekturbeträge eines Ursprungs darf dessen Restbetrag nicht übersteigen; die Wirkung richtet sich immer nach dem wirtschaftlichen Vorzeichen des Ursprungs. Freigaben dürfen nie mehr Menge freigeben, als die Originalzeile abzüglich bisheriger Freigaben enthält.
- Korrekturen sind bei kaufmännisch abgeschlossenen Aufträgen erlaubt (Sperrmatrix). Gibt eine Korrektur Leistungen frei (`partial`/`full`), muss der Auftrag vorher wieder geöffnet werden, außer die Ersatzrechnung wird **atomar in derselben Transaktion** erfasst und übernimmt alle freigegebenen Leistungen. Ohne diese Regel entstünden offene Leistungen an einem abgeschlossenen Auftrag [E14].
- Ein storniertes Original bleibt sichtbar („storniert durch …“). Nichts wird gelöscht oder umnummeriert.

### 9.4 Berichtigung falsch erfasster externer Belegdaten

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
| `billing.write` | Abrechnungen anlegen, vorbereiten, Belege erfassen und berichtigen, Korrekturen, Ausbuchungen | ✔ | ✔ | – |
| `billing.close` | Kaufmännischer Abschluss (Basissystem, ab Phase 5.1) | ✔ | ✔ | – |
| Kaufmännische Wiedereröffnung | nur Administratoren, Begründung Pflicht, protokolliert | – | ✔ | – |

- Jeder Zugriff erfordert zusätzlich `commercial.read`. Abrechnungen bestehen aus Verkaufswerten; `ConfidentialDataFilter` bleibt zusätzliche Grenze.
- `costs.read` ist nicht nötig. Abrechnungen enthalten keine Kosten.
- Der Abschluss hat ein eigenes Recht `billing.close` (E13); Büro und Administratoren erhalten es zunächst. Es gehört zum Basissystem und wirkt unabhängig vom Modul `billing`.
- Monteure: nichts von der Abrechnung. Auftragssichtbarkeit und mobile Projektion bleiben unverändert. „Kaufmännisch abgeschlossen“ wirkt für sie nur als Sperre („Auftrag abgeschlossen“).
- Rapportbewertung bleibt `workreports.process`. Abrechnen erfordert `billing.write`.
- Alle Routen werden in `AuthorizationPolicy` eingetragen (Standard-Verweigern, `RouteAuthorizationTest`) und unter `ModuleService::ROUTES['billing']` registriert.

**Modul:**
- `billing` wird in Phase 5.2 aktivierbar und ist standardmäßig aktiv [E10].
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
   - `billing_closed_at` = Zeitpunkt des letzten `order_status_history`-Eintrags mit `new_status = 'invoiced'`; falls keiner vorhanden: `updated_at`, im Verlauf ausdrücklich als **Ersatzzeitpunkt** gekennzeichnet;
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
- Offene, nicht als „Abgerechnet“ markierte Aufträge, die bereits teilweise extern abgerechnet wurden, wo Calight davon nichts weiß: Sie gelten zunächst als „nicht abgerechnet“. Entschieden (E11, ab Phase 5.2): Solche Aufträge (vor Einführung der Abrechnung angelegt, nicht kaufmännisch abgeschlossen, ohne Abrechnung) werden als **„Abrechnungsstand ungeprüft“** gekennzeichnet; die Übersicht zeigt einen Handlungshinweis mit „Nacherfassen“ oder „Geprüft, nichts abgerechnet“ (Kennzeichen `billing_reviewed_at`). Ungeprüfte Stände fließen nur mit diesem Hinweis in Kennzahlen ein.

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
- Eine eigene Gruppe „Kaufmännisch“ entfällt [E16].

### 12.2 Auftragsliste

- Zwei Statusanzeigen nebeneinander: operativer Status (wie heute) und Abrechnungsstand (Badge: „nicht abgerechnet“, „teilweise“, „vorbereitet“, „abgeschlossen“, „keine Abrechnung“, „Altbestand“).
- Neuer Filter **„Abrechnung“**: in 5.1 „kaufmännisch offen“ (operativ abgeschlossen, nicht kaufmännisch abgeschlossen) und „kaufmännisch abgeschlossen“; ab 5.2 zusätzlich vorbereitet · teilweise · Korrektur offen, serverseitig direkt berechnet (kein Spiegelwert).
- Der Statusfilter „Abgerechnet“ entfällt; Altlinks auf `status=invoiced` werden auf „kaufmännisch abgeschlossen“ umgeleitet.

### 12.3 Auftragsdetail – Reiter „Abrechnung“ (nur mit `billing.read`)

1. **Kennzahlenleiste:** Auftragswert · Erbracht · Effektiv abgerechnet · Vorbereitet · Noch abrechenbar · Verbleibend (unbekannte Werte als Hinweis).
2. **Offene Leistungen** (Abschnittsüberschrift mit Anzahl): Positionen mit Menge aufgemessen/abgerechnet/offen und Rapporte mit offenem Betrag. Mehrfachauswahl und Aktion „Abrechnung erstellen“.
3. **Abrechnungen und Belege:** chronologische Tabelle mit Nummer, Art, Rechnungsnummer, Datum, vorbereitet und tatsächlich, Status, Korrekturkette eingerückt („storniert durch …“).
4. **Kaufmännischer Abschluss:** Statuszeile und Aktion „Kaufmännisch abschließen“ bzw. „Wieder öffnen“ (Admin), Prüfdialog mit offenen Punkten.

Die Kopfkarte des Auftrags zeigt zusätzlich das Abrechnungs-Badge. Der Statusschritt „Abgerechnet“ in der Statusleiste entfällt.

### 12.4 Abrechnungseditor

Eigene Detailseite `/billings/{id}`, kein Modal, weil die Formulare lang sind:

- **Kopf:** Art, Empfänger (Partnerauswahl mit Anschriften, Vorbelegung aus dem Auftragskunden), Zeitraum, Bemerkung.
- **Zeilen:** gruppiert nach Auftrag und Quelle. Mengenfeld mit Anzeige „verfügbar: 350,000 m“. Zeilen hinzufügen über „Offene Leistungen“, „Manuelle Zeile“, „Pauschale“.
- **Aktionen:** Speichern (Entwurf), Vorbereiten, Aufstellung (PDF), Beleg erfassen, Verwerfen.
- **Beleg erfassen:** Dialog mit Rechnungsnummer, Belegdatum, Netto, PDF-Upload und Differenzanzeige mit Pflichtbegründung.
- **Korrekturbeleg:** aus einem gebuchten Beleg über das Kontextmenü „Korrektur / Gutschrift“, „Stornieren“, „Ersatzrechnung“. Grundauswahl mit Vorschau der Freigaben.

### 12.5 Liste „Abrechnungen“

- Serverseitige Liste mit Suche (interne Nummer und Rechnungsnummer, Kunde, Auftrag).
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

Aufstellungs-PDF und Rechnungs-PDF erscheinen als neue Quellen in `DocumentService` (Rechte: `documents.read` + `billing.read`), mit Kontext Auftrag und Kunde.

### 12.9 Einzelunternehmer-Pfad

Minimalablauf ohne Vorbereitung: Auftrag abschließen → „Bestehende Rechnung erfassen“ (Rechnungsnummer, Belegdatum, Betrag, optional „alle offenen Leistungen zuordnen“) → „Kaufmännisch abschließen“. Drei Klicks und ein Formular. Die Vorbereitung ist ein Angebot, keine Pflicht.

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

### 13.9 Perspektive Schnittstellen zu Buchhaltungssoftware (später, optional, Modul `accounting`)

Anbieter wie Lexware Office oder sevdesk bieten öffentliche REST-APIs. Schnittstellen werden austauschbar je Anbieter umgesetzt (Abschnitt 1.3). Umfang, Belegarten, Ratenbegrenzung und Nutzungsbedingungen sind vor einer Umsetzung zu prüfen. Mögliche Ausbaustufen:

1. *Abgleich lesend:* Belegnummer, Datum, Betrag und Status zu bereits erfassten Calight-Abrechnungen abrufen und das PDF übernehmen.
2. *Entwurf übertragen:* eine vorbereitete Abrechnung als Rechnungsentwurf in der Buchhaltungssoftware anlegen. Calight bleibt dabei nicht führend für Nummern und Steuern.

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
3. **Direkte Berechnung des Abrechnungsstands in Listen:** Ohne Spiegelwert werden Filter und Sortierung per Unterabfrage berechnet. Für die erwarteten Datenmengen (einige hundert bis wenige tausend Aufträge) ausreichend; wird in Phase 5.2 gemessen. Eine Optimierung darf keine zweite fachliche Wahrheitsquelle einführen (z. B. nur ein Index oder eine zentral gepflegte Hilfstabelle mit Konsistenztest).
4. **Rundung des anteiligen Nachlasses:** Die Aufmaßsummen runden je Aufmaß. Die Abrechnung rechnet kumulativ (8.5). Beide Werte können um Cent abweichen. Das ist erklärbar, muss aber in der Oberfläche benannt werden.
5. **Rapportbewertung ist frei bepreist.** Es gibt keine Verrechnungssätze, daher hängt die Qualität der Regieabrechnung an der manuellen Bewertung. Verrechnungssätze je Auftrag oder Kunde sind ein möglicher späterer Ausbau (ROADMAP „Vor einer Implementierung noch festzulegen“, Punkt 2).
6. **Altbestand ohne Leistungszuordnung:** Offene Mengen sind dort zu hoch. Ein deutlicher Hinweis ist Pflicht; eine automatische Korrektur gibt es nicht.
7. **PDF-Anlagen:** `SimplePdf` erzeugt PDFs, kann aber vermutlich keine bestehenden PDFs zusammenführen. Ein Gesamt-PDF aus Aufstellung, Rapport- und Aufmaß-PDFs bräuchte eine Erweiterung oder eine neue Abhängigkeit, die nicht gewünscht ist. Vorschlag: Aufstellung mit Anlagenverzeichnis; die Anlagen werden als einzelne archivierte PDFs bzw. als ZIP-Download ausgeliefert (ZIP mit PHP-Bordmitteln, `ZipArchive`, im Image prüfen) [E17].
8. **Bekannte Altlücken** (Rapport `reopen`/`saveBilling`/`process` ohne Statusprüfung, Nachträge ohne Statusprüfung, unbemerkter Ersatz bewerteter Rapporte): in 5.1 geschlossen (Dienstprüfung plus Trigger). Zusätzlich gefunden und geschlossen: ersetzte Rapportfassungen waren weiter bewertbar; Korrekturrapporte wurden ohne Auftragsprüfung angelegt. Offen bleibt: Inhaltliche Bearbeitung eines bereits angelegten Nachtragsentwurfs (Dateispeicher) ist nach dem Abschluss nicht gesperrt; Abgabe, Revision und Annahme sind es.
9. **Kompakter Bestandscode** in `OrderService` (Einzeiler): Änderungen nur im betroffenen Bereich lesbarer formatieren (`AGENTS.md` 8). Kein Gesamt-Refactoring.

---

## 17. Empfohlene Implementierungsreihenfolge

| Phase | Inhalt | Migration | Bemerkung |
|---|---|---|---|
| 5.0 | Dieses Konzept, Entscheidungen | – | Abnahme vor 5.1 |
| 5.1 | Statustrennung: `orders.billing_*`, `order_billing_history`, Migration `invoiced` → Altbestand, `OrderWorkRules` auf Zustand, kaufmännischer Abschluss (`billing.close`)/Wiedereröffnung im Basissystem, Schließen der drei Lücken, Beschriftungen („Bewertet“, E8), Filter, Übersicht vorläufig „abgeschlossen, kaufmännisch offen“ | ja | ohne Abrechnungsfunktion; vollständig regressionsgetestet |
| 5.2 | Abrechnungsverwaltung: `billings`, `billing_lines` (manual, flat, progress_amount, unassigned_amount), `billing_events`, `billing_files`, Nacherfassung, Vorbereiten/Beleg erfassen/Verwerfen, Referenzberichtigung, Reiter und Menü, Modul aktivierbar, Rechte, `BillingCalculator` (Grundkennzahlen) | ja | Abschlagsrechnungen als reine Beträge sind hier bereits nutzbar |
| 5.3 | Korrekturen, Gutschriften, Stornos, Ersatzrechnung, Auftraggebergutschrift, Ausbuchung; Freigabelogik | ggf. nein | Freigabelogik ist im Datenmodell von 5.2 schon enthalten |
| 5.4 | Abrechnung aus Rapporten: Verfügbarkeit, Teilmengen, Sperre von `reopen`, Korrekturhinweis, Abrechnungsstand in Rapportlisten | nein | |
| 5.5 | Abrechnung aus Aufmaßen: Positionsmengen, kumulativer Nachlass, Unterschreitungsprüfung, Pauschalpositionen [E3], Abrechnungsspalte im Aufmaß | nein | |
| 5.6 | Schlussrechnung mit Abschlagsverrechnung (Restrechnung; Gesamtrechnung nur Altbestand). Sammelrechnung entfallen (22.12.2026) | ja (0078, nur Integritätsregeln) | Abschnitt 30 |
| 5.7 | Abrechnungsaufstellung/Leistungsnachweis als PDF, Anlagen, Dokumentprojektion | nein | [E17] |
| 5.8 | Übersicht (KPI, Handlungsbedarf), Auftragslistenfilter, CSV-Export, Prüfung „Altbestand“ [E11] | nein | |
| 5.9 | Gesamtreview, Datenbereinigung, Doku, Abnahme | – | |

**Abweichungen vom vorgegebenen Zuschnitt und Gründe:**

- **5.1 ohne jede Abrechnungsfunktion.** Die Statustrennung betrifft alle Module und muss für sich abgenommen werden.
- **Abschlagsrechnungen gehören in 5.2**, nicht erst in 5.6. Ein reiner Betragsbeleg ist trivial und für Bestandsaufträge sofort nützlich. 5.6 behandelt nur die Verrechnung in der Schlussrechnung (Sammelrechnungen sind mit 5.6 entfallen).
- **Datenmodell für Korrekturen schon in 5.2.** Die Verwendung folgt in 5.3, damit später keine Migration der Zeilen nötig ist.
- **5.4/5.5** können getauscht werden, je nachdem, ob in der Praxis mehr Regie- oder mehr Angebotsaufträge abgerechnet werden.

---

## 18. Fachliche Entscheidungen (getroffen am 20.12.2026)

| Nr. | Entscheidung | Umsetzung |
|---|---|---|
| E1 | Operativer Status „Storniert“ vorerst zurückgestellt; späterer Ausbau (ROADMAP). Bis dahin „Keine Abrechnung erforderlich“ mit Begründung | – |
| E2 | Interner Nummernkreis `billing` mit Präfix `ABR`, konfigurierbar wie die bestehenden Nummernkreise | 5.2 |
| E3 | Abrechnung „nach Vertrag“ ohne Aufmaß, ausdrücklich je Position, innerhalb der vereinbarten Menge abzüglich bereits abgerechneter, reservierter und nicht berechneter Mengen | 5.5 |
| E4 | Reservierung erst beim Vorbereiten | 5.2 |
| E5 | Begründung bei jeder Betragsabweichung verpflichtend; bis einschließlich 0,05 € „Rundungsdifferenz“ vorbelegt | 5.2 |
| E6 | Kaufmännischer Abschluss trotz offener Leistungen nach ausdrücklicher Bestätigung **und Begründung**; keine automatische Ausbuchung; bestehende Reservierungen (vorbereitete Abrechnungen) müssen vorher geklärt werden (Beleg erfassen oder verwerfen) | 5.1 (offene Vorgänge), Reservierungen ab 5.2 |
| E7 | Bruttobeträge optional erfassbar; keine eigene Steuerberechnung | 5.2 |
| E8 | Rapportstatus „Bearbeitet“ heißt „Bewertet“; zunächst nur Beschriftung | 5.1 |
| E9 | Sammelrechnungen im Datenmodell ab 5.2. **Geändert 22.12.2026:** Sammelrechnungen entfallen; höchstens eine wirksame Schlussrechnung je Auftrag | 5.2/5.6 |
| E10 | Modul `billing` standardmäßig aktiv | 5.2 |
| E11 | Bestandsprüfung ab 5.2; ungeprüfte Abrechnungsstände ausdrücklich gekennzeichnet | 5.2 |
| E12 | Optionaler Rechnungsempfänger am Auftrag; Standard: Auftragskunde mit Rechnungsanschrift | 5.2 |
| E13 | Korrekturrapporte übernehmen keine Bewertung automatisch; bereits bewertete bzw. abgerechnete Leistungen nur bewusst korrigieren (Bestätigung beim Ersetzen eines bewerteten Rapports ab 5.1). Eigenes Recht `billing.close` (Büro und Administratoren). Wiedereröffnung ausschließlich durch Administratoren mit Begründung und Protokoll | 5.1 |
| E14 | Freigebende Korrekturen nach kaufmännischem Abschluss nur nach Wiedereröffnung oder mit atomarer gleichzeitiger Ersatzrechnung | 5.3 |
| E15 | Nachträge an kaufmännisch abgeschlossenen Aufträgen gesperrt (Anlage, Revision, Abgabe, Annahme) | 5.1 |
| E16 | „Abrechnungen“ unter Auftragsabwicklung; keine Gruppe „Kaufmännisch“ | 5.2 |
| E17 | Leistungsnachweis mit Anlagenverzeichnis; einzelne PDFs, optional ZIP-Download; keine zusätzliche Abhängigkeit. Umgesetzt in 5.7.2 als Leistungsaufstellung mit Nachweisverzeichnis, ohne ZIP (`BILLING_MEASUREMENT_CONCEPT.md` 26.2.1) | 5.7 |
| E18 | Verrechnungssätze für Regieleistungen später; eigener offener Roadmap-Punkt | später |

Ergänzend korrigiert (20.12.2026): Vorzeichen- und Grenzregeln aller Belegarten inklusive Auftraggebergutschrift (8.4, 9.1, 9.3), Leistungsarten ohne Doppelzählung (8.1), Trennung mengenmäßig offener Leistung und finanziell abrechenbarer Beträge bei Abschlägen (8.2, 8.4a), Darstellung unbekannter Beträge (8.3), kein Spiegelwert `orders.billing_state` (6.2, 16).

---

## 19. Umsetzungsstand Phase 5.2 (Abrechnungsverwaltung)

**Umgesetzt (Migration `0067_billing`):**

- Tabellen `billings`, `billing_lines`, `billing_events`, `billing_files`. Datenbanktrigger erzwingen die Statusübergänge, den unveränderlichen Stand ab dem Vorbereiten, unveränderliche Buchungsangaben, den Verlauf ohne Änderungen, Dateien ohne Löschen sowie die Sperren an kaufmännisch abgeschlossenen Aufträgen. Löschen ist nur über die Datenbereinigung (`system_purge_guard`) möglich.
- Ergänzungen in `orders`: abweichender Rechnungsempfänger (`billing_recipient_customer_id`, `billing_recipient_address_key`) und Prüfstand des Altbestands (`billing_review_required`, `billing_reviewed_at`, `billing_reviewed_by_user_id`). Alle vor der Migration angelegten Aufträge gelten als „Abrechnungsstand ungeprüft“ [E11].
- Nummernkreis `billing` („Abrechnungen“, Präfix `ABR`, Format `{K}{JJJJ}{MM}{NR}`), in Einstellungen → Nummernkreise und in der Datenbereinigung.
- `BillingCalculator` (BigDecimal) für alle Kennzahlen: Auftragswert, berechnet, vorbereitet, Abschläge, ohne Leistungszuordnung, restlicher Auftragswert (nur bei vereinbarter Summe und vollständigem Datenstand, sonst ausdrücklich unbekannt), Überschreitung und Abrechnungszustand.
- `BillingService`/`BillingController`: Übersicht, Abrechnungsseite, Auftragsreiter „Abrechnung“; Entwurf → Vorbereitet (Nummer, Snapshot) → Rechnung erfasst; Verwerfen mit Begründung; Nacherfassung bestehender Rechnungen (auch an abgeschlossenen Aufträgen); Berichtigung externer Referenzdaten mit Vorher-/Nachher-Werten; Rechnungs-PDF mit Ersetzen ohne Verlust.
- Rechte `billing.read`/`billing.write` (Büro und Administratoren, jeweils zusätzlich `commercial.read`); Monteure haben keinen Zugriff. Modul `billing` implementiert und standardmäßig aktiv [E10]; das frühere vorgesehene Modul `lexware` heißt herstellerneutral `accounting` („Buchhaltungsanbindung“, nicht implementiert).
- Rechnungs-PDFs in der Dokumentenübersicht (Typ „Rechnungs-PDF“, nur mit `documents.read`, `billing.read` und `commercial.read`; ersetzte Fassungen nur auf der Abrechnungsseite).
- Datenbereinigung: Bereich „Abrechnungen“; Aufträge und Kunden lassen sich nur zusammen mit ihren Abrechnungen bereinigen.

**Entscheidungen der Umsetzung:**

| Thema | Umsetzung | Grund |
|---|---|---|
| Belegarten in 5.2 | Rechnung, Teilrechnung, Abschlagsrechnung | Korrekturen, Gutschriften, Storno, Ausbuchung folgen in 5.3, die Schlussrechnung in 5.6; das Datenmodell enthält sie bereits |
| Zeilenarten im Editor | Leistung, Pauschale (Rechnung/Teilrechnung), Abschlagsbetrag (Abschlagsrechnung); Nacherfassung als „Betrag ohne Leistungszuordnung“ bzw. Abschlagsbetrag | Leistungsbezogene Zeilen (Rapport, Aufmaß, Position) folgen in 5.4/5.5; ohne sie gibt es in 5.2 noch keine Reservierung von Leistungen [E4] |
| Nacherfassung an abgeschlossenen Aufträgen | erlaubt für Belege bis zum Abschlussdatum, gekennzeichnet „nach Abschluss erfasst“; Abschluss und Sperren bleiben unverändert | Altbestand ohne Wiedereröffnung nacherfassen; spätere Rechnungen erfordern die Wiedereröffnung |
| Vorbereitete Abrechnungen beim Abschluss | sperren den kaufmännischen Abschluss (Dienst und Trigger) [E6]; Entwürfe erscheinen als offener Vorgang | keine ungeklärten Vorbereitungen nach Abschluss |
| Prüfstand Altbestand [E11] | Aktion „Abrechnungsstand als geprüft markieren“ im Reiter; vorher keine Restwerte | ungeprüfte Bestände dürfen nie als vollständig erscheinen |
| Doppelschutz | gleiche Rechnungsnummer (normalisiert: ohne Leer-, Binde- und Trennzeichen, Großschreibung) je `external_system`/`external_issuer` nur einmal (eindeutiger Index); gleicher Betrag und gleiches Datum am selben Auftrag nur nach Bestätigung | künftige Aussteller und Nummernkreise vorbereitet |
| Warnungen | Abschläge bzw. Summe über dem aktuellen Auftragswert: Bestätigung, keine Sperre (8.6) | Mehrleistungen ohne Nachtrag bleiben abrechenbar |
| Offene Leistung | wird in 5.2 nicht berechnet; der restliche Auftragswert ist ausdrücklich keine abrechenbare Leistung | keine scheinbar exakten Werte vor 5.4/5.5 |
| Abrechnungsaufstellung als PDF | nicht in 5.2; `billing_files.kind = 'statement'` ist für 5.7 reserviert | [E17] |
| Übersicht | ein Statusfilter (Offen, Entwürfe, Vorbereitet, Rechnung erfasst, Verworfen, Alle) statt Reiter | gleiche Bedienung wie die übrigen Listen, Filter in der URL |

**Abweichungen vom Konzept und Gründe:**

- **Rechnungsempfänger als Kundenrolle** (`recipient_customer_id`, Anschrift über `recipient_address_key`) statt Kontakt-ID: Die zentrale Geschäftspartnerauswahl (`ContactPickerService`, Zweck `billings`) arbeitet mit Kundenrollen und berücksichtigt Kontaktbuchrechte und Archivierung. Der Snapshot (Name, Kundennummer, Anschrift) entsteht beim Vorbereiten bzw. Erfassen. Objektkontakte werden nie automatisch übernommen.
- **Auftrag im Kopf der Abrechnung** (`billings.order_id`) zusätzlich zur Zeilenzuordnung: In 5.2 bezieht sich jede Abrechnung auf genau einen Auftrag; Sammelrechnungen nutzen ab 5.6 die Zeilen (`billing_lines.order_id`) [E9].
- **Herstellerneutrale Benennung** (Abschnitt 1.3) statt der Lexware-Begriffe der ursprünglichen Konzeptfassung; zusätzlich `external_system` und `external_issuer`.

**Offen für spätere Teilphasen:** Korrekturen (5.3), Rapporte (5.4), Aufmaße (5.5), Schlussrechnung/Sammelrechnung (5.6), Abrechnungsaufstellung als PDF (5.7), Übersicht/Handlungsbedarf/CSV und Auftragslistenfilter nach Abrechnungszustand (5.8).

## 20. Phase 5.2.1 – Bedienkonzept, Automatisierung, Bereinigung

Zwischenschritt nach dem ersten Praxistest von 5.2 (Migration `0068_billing_number_key`). Leitlinie: Calight belegt vor, was eindeutig zuordenbar ist (Auftrag, Bezeichnung, Empfänger, Beträge vorbereiteter Abrechnungen), manuelle Änderungen bleiben möglich; keine Doppelpflege von Leistungen, Preisen, Empfängern und Leistungszeiträumen; Freitexte werden nie ausgewertet.

### 20.1 Umgesetzt

- **Dialog „Abrechnung vorbereiten“:** nach der Auftragswahl kompakter Kontext (Auftrag, Auftragsart, Status, Kunde, Objekt, kaufmännischer Status, Auftragssumme falls vereinbart, bereits berechnet, vorbereitet, bewertete Rapporte als Information), bestehende Entwürfe und vorbereitete Abrechnungen als Links; Bezeichnung aus dem Auftrag vorbelegt; aus dem Auftrag aufgerufen ist der Auftrag gesetzt. Weitere Entwürfe bleiben möglich, ein vorhandener Entwurf wird zuerst angeboten. Datenquelle ist `GET /api/billings/order/{id}` (gleiche Rechte und Kennzahlen wie der Reiter).
- **Dialog „Bestehende Rechnung erfassen“:** im Vordergrund Auftrag, Belegart, Rechnungsnummer, Rechnungsdatum (änderbar für rückwirkende Erfassung), Nettobetrag, PDF; Bezeichnung, Brutto, externe Referenz, Leistungszeitraum und Bemerkung aufklappbar. Kontext mit Rechnungsempfänger (samt Anschrift) und erfassten Rechnungen. Gibt es vorbereitete Abrechnungen, wird angeboten, die Rechnung dort zu erfassen (bei genau einer vorgewählt, Betrag vorbelegt, Differenz mit Begründung [E5]); dann entsteht **keine** zusätzliche Abrechnung. Serverseitig verlangt eine unabhängige Nacherfassung trotz vorbereiteter Abrechnung eine Bestätigung (ebenso an Aufträgen „Keine Abrechnung erforderlich“).
- **Abrechnungseditor:** gemeinsame Aktionsleiste im Kopf („Entwurf speichern“, „Vorbereiten“, Hinweis „Ungespeicherte Änderungen“, Strg+S); Bezeichnung breit, Leistungszeitraum von/bis nebeneinander, Empfänger und Anschrift gruppiert; Positionstabelle mit festen Spaltenbreiten, mehrzeiliger Beschreibung, kompakter Menge/Einheit, rechtsbündigen Beträgen und hervorgehobener Summe. Vollständig leere Zeilen werden ignoriert (Client und Server). Vor dem Vorbereiten werden ungespeicherte Eingaben gespeichert; scheitert das (z. B. Versionskonflikt, jetzt HTTP 409), bleiben sie im Formular. Der Bestätigungsdialog nennt Empfänger, Zeitraum, Summe und die Wirkungen des Vorbereitens. Doppelte Status- und Erklärungstexte entfallen.
- **Rechnungsanschrift (`BusinessPartnerInfo::billingAddress`):** ausdrücklich gewählt (am Auftrag bzw. im Entwurf) → Rechnungsadresse → Geschäftsanschrift → sonstige Hauptanschrift → sonstige Anschrift. Lieferadressen werden nie automatisch gewählt; gibt es nur solche, bleibt die Auswahl leer mit Hinweis und muss bewusst getroffen werden (Vorbereiten sonst gesperrt). Der Vorschlag der zentralen Kontaktauswahl für Kunden nutzt dieselbe Regel (gilt damit auch für neue Angebotsauswahlen). Bestehende Angebote und deren Darstellung bleiben bei `chooseAddress` (keine Veränderung historischer Dokumente). Keine Änderung an Kontakten oder vCards.
- **Reiter „Abrechnung“:** Kennzahlen je Auftragsart – mit vereinbarter Summe Auftragswert, berechnet, vorbereitet, restlicher Auftragswert (plus gesondert ausgewiesene Abweichungen zu vorbereiteten Beträgen, z. B. Nachlässe); ohne Summe (Regie) keine Platzhalter, sondern „Bewertete Rapporte“ (nur gültige, nicht ersetzte Fassungen, nur mit `workreports.process`, ausdrücklich kein offener Betrag), berechnet und ggf. vorbereitet. „Noch abrechenbare Leistungen“ werden erst in 5.4 ermittelt. Der wirksame Rechnungsempfänger mit Anschrift ist ohne Dialog sichtbar.
- **Liste:** Ergebnisanzeige und „Pro Seite“ wie in den übrigen Listen (Pagination rechtsbündig, auch global korrigiert); Bezeichnung mit Vorrang bei der Breite; getrennte Spalten Rechnungsdatum (nur erfasste Rechnungen) und Geändert; Entwürfe ohne Positionen „Keine Positionen“ statt 0,00 € (echte Nullbeträge bleiben).
- **Rapport:** Abschnitt „Kaufmännische Bearbeitung“ heißt „Leistungsbewertung“ (Rechtebezeichnung entsprechend); Logik und Daten unverändert.

### 20.2 Review Phase 5.2 – Ergebnisse

| Punkt | Ergebnis |
|---|---|
| Recht `billing.close` | Konsequent: nur `OrderService::closeBilling` und Route `…/billing/close`; Wiedereröffnung nur Administratoren. Keine Abweichung. |
| Doppelschutz externer Nummern | **Behoben:** Der Schlüssel entfernte alle Trennzeichen („RE-2026-1“ = „RE-20261“) und sperrte dadurch echte Rechnungen. Harter Schlüssel jetzt nur ohne Groß-/Kleinschreibung (`0068` berechnet Bestandsschlüssel neu); gleiche Nummer ohne Trennzeichen → Hinweis mit Bestätigung, auch über Buchhaltungssoftware hinweg. |
| Rechnungsaussteller | `external_issuer` ist bisher immer leer (= eigener Betrieb). Eindeutig je (Software, Aussteller, Nummer). Für Gutschriften des Auftraggebers (5.3) Aussteller = Auftraggeber setzen. |
| Deaktiviertes Modul mit vorbereiteten Abrechnungen | **Behoben:** Vorbereitete Abrechnungen blockierten den kaufmännischen Abschluss dauerhaft. „Rechnung erfassen“ und „Verwerfen“ bleiben jetzt auch bei deaktiviertem Modul möglich (`ModuleService::ALWAYS_ALLOWED`, Dienst); alles andere bleibt gesperrt. |
| Nacherfassung an abgeschlossenen Aufträgen | Korrekt (nur Belege bis Abschlussdatum, Abschluss bleibt). Ergänzt: Bestätigung bei „Keine Abrechnung erforderlich“. |
| Empfänger-Snapshot | Ergänzt um Kontakt-ID, Adresstyp, Adressbezeichnung und Auswahlstatus; Lieferadresse nur bewusst, entfernte Anschrift blockiert das Vorbereiten. Bestehende Snapshots bleiben unverändert. |
| PDFs und frühere Fassungen | Abruf nur mit `billing.read` + `commercial.read` (Dienst und Route), ersetzte PDFs bleiben für diese Berechtigten abrufbar; keine Lücke gefunden. |
| Abweichungen, Nachlässe, Restwert | Restwert = Auftragswert − berechnete Beträge. Ein Nachlass erhöht den Restwert rechnerisch; er wird nicht als offene Leistung gedeutet, sondern als `preparedDeviationNetTotal` gesondert ausgewiesen. Klassifizierte Nachlässe/Ausbuchungen folgen mit 5.3. |
| Sammelrechnungen | Datenmodell trägt sie (`billings.order_id` leer, `billing_lines.order_id`). Mit Phase 5.6 als Anforderung entfallen (5.6, Abschnitt 30); keine Umsetzung vorgesehen. |
| Parallele Bearbeitung | Versionsprüfung bei allen Änderungen; Konflikt jetzt als HTTP 409 (`BillingConflictException`), Editor behält Eingaben. Keine Bearbeitungssperre (bewusst, kurze Entwürfe). |
| Weiterer Fehler | **Behoben:** Listensortierung „Nummer“ erzeugte im Paginator einen ungültigen Zeilenwert-Ausdruck. |

### 20.3 Verbindliche Anforderungen für Phase 5.4 (Rapportabrechnung)

**Leistungsbewertung.** Die kaufmännische Bewertung bleibt eigenständige Leistungsbewertung am Rapport; der eingereichte (ggf. vom Kunden bestätigte) Leistungsnachweis bleibt unveränderlich. Erreichbar aus Rapportdetail, Auftrag (Reiter „Abrechnung“) und Abrechnungsverwaltung – stets dieselbe Logik, dieselben Positionen (`work_report_billing_items`), dieselbe Datenquelle; keine zweite Preispflege oder Bewertung.

**Automatische Leistungsübernahme.** Nach Auswahl eines Auftrags werden dessen abrechenbare Rapporte (gültige Fassung, bewertet, nicht bereits abgerechnet) ermittelt und im Dialog „Abrechnung vorbereiten“ angeboten (Ansatzpunkt `newDraftDialog`). Bei genau einem vollständig bewerteten verfügbaren Rapport eines Regieauftrags ist er vorausgewählt; bei mehreren Einzel- und Gesamtauswahl. Vorbelegt werden Positionen, Mengen, Einheiten, Verkaufspreise, Beschreibungen, Leistungsnachweise (Verweis), Nettosumme und der Leistungszeitraum aus den **tatsächlichen Leistungstagen** (Arbeitszeilen, nicht Einreichungsdatum). Zusätzliche manuelle Positionen bleiben möglich. Keine fest codierten Sonderfälle.

*Praxisbeispiel:* Auftrag AU202611003, Rapport RP202611004 mit 30.10.2026 (4 h Messung) und 31.10.2026 (2 h Protokolle), bewertet 6 h × 60,00 € → Entwurf „Arbeitszeit Monteur 6,00 h × 60,00 € = 360,00 €“, Leistungszeitraum 30.10.–31.10.2026 (heute: leerer Entwurf, 5.2-Stand).

**Abrechnungsart je Leistung.** Nach Aufwand, Pauschal, Im Auftrag enthalten, Gewährleistung, Kulanz, Interne Leistung, Reiner Leistungsnachweis – Vorbelegung für den Rapport, Abweichung je Position. Vertraglich abgegoltene Leistungen werden nicht nochmals abgerechnet; geleistete Stunden und Kosten bleiben für die Nachkalkulation vollständig erhalten.

**Nachträgliche Leistungszuordnung.** Bereits erfassten externen Rechnungen (auch nacherfassten, Zeile `unassigned_amount`) können später Rapporte und Aufmaße ganz oder teilweise zugeordnet werden: keine neue Rechnung, kein zusätzlicher Erlös, Rechnungsbeträge und unveränderliche Belegdaten unverändert, Doppelabrechnung verhindert, jede Zuordnung protokolliert.

*Eignung des 5.2-Datenmodells:* Belegzeilen sind ab dem Vorbereiten per Trigger eingefroren; eine Zuordnung darf daher **nicht** als neue Belegzeile umgesetzt werden. Erforderlich ist eine eigene additive Tabelle (z. B. `billing_allocations`: Beleg, Rapport-/Aufmaßposition, Menge/Betrag, Zeitpunkt, Benutzer, Begründung, Aufhebung nur als Gegenbuchung) samt Eindeutigkeitsprüfung gegen bereits abgerechnete Positionen (`billing_lines.work_report_billing_item_id` und Zuordnungen gemeinsam). Der zugeordnete Betrag reduziert den Anteil „ohne Leistungszuordnung“ in `BillingCalculator`, nie den Rechnungsbetrag. Die Sperre der Wiedereröffnung abgerechneter Bewertungen muss beide Quellen berücksichtigen.

## 21. Phase 5.4 (vorgezogen) – Rapportabrechnung

Phase 5.4 wurde vor 5.3 umgesetzt; die Phasennummern bleiben unverändert (ROADMAP). Grundlage sind die verbindlichen Anforderungen aus 20.3.

### 21.1 Abhängigkeiten zu Phase 5.3

Die Rapportabrechnung benötigt aus 5.3 nur zwei Grundlagen, die jetzt mit umgesetzt sind:

1. **Verbrauch statt Belegzeilen.** Der Abrechnungsstand einer Rapportposition wird aus Belegzeilen (`billing_lines.line_kind = 'work_report_item'`) und aus Zuordnungen (`billing_allocations`) gemeinsam berechnet. Spätere Korrekturen, Gutschriften und Stornos (5.3) setzen hier mit eigenen Belegarten an: Sie geben Leistungen nur über ausdrücklich gewählte Freigaben wieder frei (Grundsatz aus Abschnitt 8.4, unverändert).
2. **Aufhebung nur als Gegenbuchung.** Zuordnungen werden nie gelöscht oder geändert, sondern begründet durch eine Gegenbuchung aufgehoben. Das ist dasselbe Muster, das 5.3 für Korrekturbelege nutzt.

Nicht vorgezogen und weiterhin Teil von 5.3: Rechnungskorrekturen, Gutschriften, Stornos, Ersatzrechnungen, Ausbuchungen und deren Freigaberegeln. Bis dahin kann eine reservierte Leistung nur durch Verwerfen der vorbereiteten Abrechnung freigegeben werden. Eine abgerechnete Leistung lässt sich nicht freigeben; die einzige Ausnahme ist die Aufhebung einer nachträglichen Zuordnung.

### 21.2 Datenmodell (Migration `0069_work_report_billing`, additiv)

**Abrechnungsart**

- `work_reports.billing_mode` ist die Vorgabe des Rapports, Standard `effort`.
- `work_report_billing_items.billing_mode` ist die Abweichung je Position; `NULL` bedeutet „wie Rapport“.
- Arten: `effort` (Nach Aufwand), `flat` (Pauschal), `included` (Im Auftrag enthalten), `warranty` (Gewährleistung), `goodwill` (Kulanz), `internal` (Interne Leistung), `proof_only` (Reiner Leistungsnachweis).
- Abrechenbar sind nur `effort` und `flat`.

**Abrechenbare Menge**

- `work_report_billing_items.billable_quantity` ist die abrechenbare Menge; `NULL` bedeutet die volle bewertete Menge.
- Die bewertete Menge (`quantity`) und `line_total` bleiben unverändert. Der Rapportnettobetrag (`net_total`) bleibt der bewertete Betrag.
- Die Arbeitszeilen des Leistungsnachweises werden nie verändert. Beispiel: 6 h geleistet, davon 4 h abrechenbar, 2 h als eigene Position „Kulanz“ bzw. als Differenz der abrechenbaren Menge.

**Nachträgliche Zuordnungen (`billing_allocations`)**

- Felder: Beleg, Auftrag, Rapport, Bewertungsposition, Richtung (`allocate`/`reverse`), Menge, Einzelpreis, Betrag, Begründung, Benutzer und Zeitpunkt.
- Zuordnungen gibt es nur zu gebuchten Belegen.
- Eine Gegenbuchung verweist genau einmal auf ihre Zuordnung (eindeutig), hat dieselbe Menge und denselben Betrag und braucht eine Begründung.
- Zuordnungen sind unveränderlich, außer durch die Systembereinigung (`system_purge_guard`).
- Die Tabelle ist zugleich das Protokoll. `billing_events` wurde nicht erweitert, weil dessen CHECK-Liste nur durch einen Tabellenneubau änderbar wäre.

**Trigger**

- Rapportzeilen gehören immer zum Rapport und zum Auftrag ihrer Zeile.
- Vorbereiten und Zuordnen prüfen die Kapazität: abrechenbare Menge ≥ vorbereitet + gebucht + Zuordnungen. Das gilt auch bei gleichzeitigen Vorgängen (`calight_work_report_overbilled`).
- Reservierte, gebuchte oder zugeordnete Bewertungen lassen sich nicht wieder öffnen, und ihre Abrechnungsart, Positionen und Löschungen sind gesperrt (`calight_work_report_billed`).
- Systembereinigung: `billing_allocations` gehört zum Bereich „Abrechnungen“.

### 21.3 Berechnung und Status

Die einzige Berechnungsstelle ist `Domain\Billing\WorkReportBillingState`; die Daten liefert `WorkReportBillingRepository`. Je Position gilt:

- **abrechenbar:** Menge × Preis bei abrechenbarer Art, sonst 0.
- **reserviert:** Zeilen vorbereiteter Abrechnungen.
- **abgerechnet:** Zeilen gebuchter Abrechnungen sowie Zuordnungen abzüglich Gegenbuchungen.
- **verfügbar:** abrechenbar − reserviert − abgerechnet, nie negativ.

**Entwürfe reservieren nichts.**

Der Abrechnungsstatus des Rapports ist vom Bearbeitungsstatus getrennt:

| Status | Bedingung |
|---|---|
| Noch nicht bewertet | Rapport noch nicht bewertet |
| Abrechenbar | Abrechenbare Menge vorhanden, noch nichts reserviert oder abgerechnet |
| Teilweise abgerechnet | Teile reserviert oder abgerechnet, Rest noch verfügbar |
| Zur Abrechnung vorbereitet | Nichts mehr verfügbar, ein Teil davon nur reserviert |
| Vollständig abgerechnet | Nichts mehr verfügbar, alles abgerechnet |
| Nicht abrechenbar | Keine abrechenbare Menge, mindestens eine Position nicht „Im Auftrag enthalten“ |
| Vertraglich enthalten | Alle Positionen „Im Auftrag enthalten“ |

**Auswirkung auf `BillingCalculator`**

- Zugeordnete Beträge mindern je Beleg nur den Anteil „ohne Leistungszuordnung“.
- Sie erhöhen die abgerechnete Leistung (`billedPerformanceNetTotal`, `allocatedNetTotal`), nie den berechneten Betrag.

**Kennzahlen eines Regieauftrags**

- bewertete Leistungen (gültige Fassungen),
- abrechenbar,
- abgerechnet,
- zur Abrechnung vorbereitet,
- noch abrechenbar.

Ersetzte Fassungen zählen nur mit dem, was bereits reserviert oder abgerechnet ist.

### 21.4 Abläufe

**1. Vom Rapport** (Kopfaktion „Abrechnung vorbereiten“, `POST /api/billings/from-work-reports`)

- Gibt es noch keinen Entwurf, entsteht der Entwurf direkt ohne Zwischendialog. Gibt es bereits einen Entwurf zum Auftrag, wird er zur Weiterverwendung angeboten.
- Vorbelegt werden:
  - Auftrag, Kunde und Empfänger aus der Auftragsvorgabe, dazu Objekt und Anschrift;
  - Bezeichnung „Auftragstitel – Rapport RP…“;
  - Leistungszeitraum aus den Arbeitszeilen (Fallback: Rapportzeitraum);
  - je Position die verfügbare Menge mit Einheit und Preis aus der Leistungsbewertung;
  - der Leistungsnachweis als verknüpftes Dokument (Rapport-PDF).

**2. Auftragsreiter „Abrechnung“**

- Abschnitt „Abrechenbare Leistungen aus Rapporten“ mit Nummer, Zeitraum, Arbeiten, Bewertung, bewertet, abgerechnet, vorbereitet, noch abrechenbar und Abrechnungsstatus.
- Einzel- und Gesamtauswahl mit „Auswahl abrechnen“.
- „Bewerten“ öffnet die Leistungsbewertung am Rapport (`#leistungsbewertung`).
- Vollständig abgerechnete Rapporte sind ausblendbar.
- Ungeprüfte Altaufträge: Neue Rapportabrechnungen sind gesperrt, bis bestehende Rechnungen geklärt sind; Zuordnungen bleiben möglich.

**3. Dialog „Abrechnung vorbereiten“ und Editor**

- Nach der Auftragswahl werden die Rapporte angeboten. Vorauswahl nur bei genau einem vollständig verfügbaren Rapport eines geprüften Regieauftrags.
- Im Editor fügt „Rapporte übernehmen“ (neben „Position hinzufügen“) Rapportzeilen hinzu, auch zu bestehenden Entwürfen.
- Rapportzeilen behalten Rapportverweis, Einheit und Preis aus der Bewertung. Beschreibung und Menge sind änderbar (Teilabrechnung).
- Manuelle Positionen bleiben möglich.

**4. Vorbereiten**

In derselben Transaktion (`BEGIN IMMEDIATE`) wird erneut geprüft:

- Die Position existiert noch und der Preis ist unverändert; sonst ist die Zeile „Bewertung geändert“ und muss neu übernommen werden.
- Der Rapport ist bewertet und nicht ersetzt.
- Die angeforderte Menge, summiert über Mehrfachnennungen im Entwurf, ist ≤ verfügbar.

Danach sichert der Trigger die Prüfung zusätzlich ab.

**5. Nachträgliche Zuordnung** (`POST /api/billings/{id}/allocations`, Aufhebung `…/allocations/{a}/reverse`)

- Erreichbar aus dem Rapport, dem Auftrag, der Abrechnungsseite und direkt nach „Bestehende Rechnung erfassen“.
- Teilmengen sind möglich; eine Rechnung kann mehrere Rapporte abdecken, und ein Rapport kann auf mehrere Rechnungen verteilt werden.
- Liegt die Summe über dem noch nicht zugeordneten Rechnungsbetrag, ist eine Bestätigung nötig (z. B. bei einem Nachlass).
- Zuordnungen sind auch an kaufmännisch abgeschlossenen Aufträgen möglich, ohne Wiedereröffnung und ohne Aufhebung der Sperren.

**6. Korrekturrapporte (E13)**

- Ein Korrekturrapport zu einem bereits reservierten oder abgerechneten Rapport übernimmt nichts automatisch.
- Er wird nicht vorausgewählt und trägt den Hinweis „Korrektur zu bereits abgerechnetem Rapport …“.
- Übernahme und Vorbereiten verlangen eine ausdrückliche Bestätigung; abzurechnen ist nur die Differenz.
- Ersetzte Fassungen können nicht neu abgerechnet werden.

**7. Leistungsbewertung**

- Sie bleibt am Rapport mit derselben Funktion und denselben Positionen und wird aus Auftrag und Abrechnung verlinkt.
- Je Rapport gibt es eine Vorgabe der Abrechnungsart, je Position eine abweichende Art und eine abrechenbare Menge.
- Ist die Bewertung reserviert oder abgerechnet, ist „Bearbeiten“ gesperrt.

**8. Rapportliste**

Filter „Abrechnungsstand“, nur mit Preisrecht: noch nicht bewertet, noch abrechenbar, abrechenbar, teilweise, vollständig, nicht abrechenbar.

**Rechte**

- Alle Rapportabrechnungs-Routen liegen unter `/api/billings` und verlangen `billing.read` bzw. `billing.write` jeweils mit `commercial.read`.
- Das Modul `billing` muss aktiv sein.
- Bewertungsänderungen verlangen weiterhin `workreports.process`.

### 21.5 Offene Punkte

- Aufmaßleistungen (5.5) nutzen dasselbe Muster (Zeilen plus `billing_allocations`) mit einer eigenen Positionsreferenz; die Tabelle trägt dafür bisher nur Rapportpositionen.
- Freigabe abgerechneter Leistungen über Korrekturbelege (5.3).
- Abrechnungsaufstellung bzw. Leistungsnachweis als gemeinsames PDF (5.7). Heute wird je Rapport das vorhandene Rapport-PDF verlinkt.
- Der Listenfilter „Abrechnungsstand“ nutzt eine SQL-Fassung derselben Regeln (Toleranz 0,0005 Mengeneinheiten); maßgeblich ist `WorkReportBillingState`.
- Sammelrechnungen über mehrere Aufträge (5.6).

## 22. Zwischenphase 5.4.1 – Auftragsverwaltung, Leistungsstand und Aufmaße

Anlass ist ein Praxistest (Elektro-Rohinstallation, Auftragssumme 4.936,08 €, zwei Teilaufmaße). Die Phase ändert keine Abrechnungsregeln, sondern schafft die Grundlage für 5.5: eine zentrale Leistungsstandsberechnung, ein echtes Leistungsverzeichnis im Auftrag und brauchbare Aufmaßdokumente. Abgleich mit dem Bestand: Aufmaßmodell (2.4), Mehrmengenbestätigung und Nachlassverteilung bleiben unverändert; neu ist nur, was unten aufgeführt ist.

### 22.1 Informationsarchitektur des Auftrags

Fünf Hauptbereiche ohne verschachtelte Reiter:

| Bereich | Inhalt (einklappbare Abschnitte) |
|---|---|
| Übersicht | Handlungsbedarf, Auftragsdaten, Vertragswerte, Leistungsstand, Abrechnung, Ausführung und Kosten; Ansprechpartner, Mitarbeiter, Verlauf |
| Leistungen | Leistungsverzeichnis, Aufmaße mit Gesamtaufmaß, Nachträge, ursprüngliche Auftragsgrundlage |
| Ausführung | Rapporte, Tagesberichte, Arbeitszeiten, Materialanforderungen, Bestellungen |
| Abrechnung | unverändert (Phase 5.2–5.4) |
| Dokumente | unverändert |

- Frühere Direktlinks bleiben gültig: `#measurements` führt auf „Leistungen › Aufmaße“, `#material` auf „Ausführung › Materialanforderungen“, `#execution`, `#billing` und `#documents` unverändert.
- Kennzahlen sind Navigationsziele (`bereich:abschnitt[:filter]`, z. B. Mehrmengen → Leistungsverzeichnis mit Filter „Mit Mehrmenge“).
- Abschnitte ohne Daten und ohne Anlegeaktion entfallen. Leere Abschnitte mit Anlegeaktion sind eingeklappt.
- Rechte und Module wie bisher. Monteure sehen Mengen und Positionszähler, aber keine Werte, Prozentanteile nach Wert, Vertrags- oder Abrechnungsangaben. Kalkulierte Stunden und Kosten der Grundlage sind interne Kalkulation und erfordern `costs.read`.
- Regieaufträge ohne Leistungsverzeichnis zeigen statt des Leistungsstands die bewerteten Rapporte; es gibt keinen fiktiven Vertragsumsatz.
- Der Kopfbereich enthält keine doppelten Stammdaten mehr; diese stehen unter „Auftragsdaten“.

### 22.2 Zentrale Leistungsstandsberechnung

`Domain\Order\OrderProgress` ist die einzige Berechnung. Sie wird verwendet von Übersicht, Leistungsverzeichnis, Gesamtaufmaß, PDFs und `MeasurementService::forOrder()::summary`. Es werden keine Summen oder Status gespeichert.

Je Normalposition (M = aufgemessen, V = vereinbart):
- innerhalb des Vertrags = min(M, V)
- offener Rest = max(V − M, 0)
- Mehrmenge = max(M − V, 0)

Beträge werden je Zeile mit dem verbindlichen EP berechnet und kaufmännisch auf Cent gerundet. Der offene Wert ergibt sich als „vereinbart − innerhalb“, damit beide exakt zusammenpassen.

Kennzahlen:
- **Gewichteter Fortschritt** = Wert innerhalb des Vertrags / Vertragswert. Mehrmengen gleichen Mindermengen nicht aus. Zusätzlich wird „aufgemessen / Vertragswert“ getrennt ausgewiesen.
- **Prognose Endwert** = Vertragswert + Mehrmengen + ausgeführte Bedarfs-/Alternativpositionen. Es ist ein Hinweiswert, keine Abrechnung.

Sonderfälle:

| Fall | Regel |
|---|---|
| Nachlass/Aufschlag | anteilig je Quelle auf die Normalpositionen, gleiche Formel wie beim Aufmaß; Positions- und Titelwerte ohne Nachlass, Quellsumme mit ausgewiesenem Anteil |
| Pauschalpositionen | normale Menge (1 psch) |
| Bedarf/Alternative | nicht im Vertragswert, nicht im Fortschritt, keine Mehrmenge; Ausführung getrennt als „Bedarfs-/Alternativpositionen ausgeführt“ |
| Nachträge | angenommene Nachträge sind eigene Quellen (markiert); offene/abgelehnte erscheinen nicht |
| Nullpreis | Mengenstatus bestimmbar; wertgewichteter Fortschritt nur, wenn der Vertragswert positiv ist |
| Vereinbarte Menge 0 | jede Menge ist Mehrmenge; kein Mengenfortschritt |
| Negative Positionen | gehen mit Vorzeichen in die Werte ein; ist der Vertragswert ≤ 0, ist der Fortschritt „nicht bestimmbar“ (mit Begründung) |
| Korrekturaufmaße | gehen mit ihrem Vorzeichen in die Summe ein und sind in den Beiträgen je Position als Korrektur gekennzeichnet |
| Positionen ohne verbindlichen EP | werden wie bisher nicht in das Leistungsverzeichnis übernommen (`OrderBasisPositions`) |

Bekannte Abweichung: Die Nettosummen der einzelnen Aufmaße runden den anteiligen Nachlass je Aufmaß. Die Leistungsstandsberechnung rechnet kumulativ. Bei Nachlass können beide Werte um Cent abweichen (siehe 16.4).

### 22.3 Automatischer Status „Offen“ → „In Bearbeitung“

`OrderWorkRules::startExecution()` läuft in der Transaktion des auslösenden Ereignisses. Auslöser sind:
- ein abgeschlossenes Aufmaß;
- ein eingereichter Rapport;
- ein eingereichter Tagesbericht mit Auftrag.

Der Wechsel wirkt atomar nur auf offene Aufträge und erzeugt einen Verlaufseintrag (`change_kind = advance`, Begründung „Automatisch: …“).

Kein Auslöser sind:
- Entwürfe;
- Auftragsanlage beim Einreichen eines Rapports ohne Auftrag (`createOrder`): Die Freigabe solcher Aufträge bleibt Sache des Büros, siehe Sichtbarkeitsregel.

Es gibt keine automatische Rückstufung, keinen automatischen Abschluss und keinen automatischen kaufmännischen Abschluss. Ist alles aufgemessen, erscheint unter Handlungsbedarf nur der Hinweis, den operativen Abschluss zu prüfen.

### 22.4 Aufmaße

- **Live-Summen** im Entwurf: gleiche Regeln wie der Server (Zeilenrundung, anteiliger Nachlass); verbindlich bleibt die Serverberechnung.
- **Restmengen übernehmen** je Position, je Titel und für alle Positionen:
  - nur in leere Felder;
  - nie negative Reste;
  - keine automatische Mehrmenge;
  - nicht in Korrekturaufmaßen.
- **Mehrmengenbestätigung:** Zu bestätigen sind nur neue bzw. erhöhte Mehrmengen, also positive Menge in diesem Aufmaß und Gesamtmenge über der vereinbarten. Bereits bestätigte Mehrmengen früherer Aufmaße bleiben sichtbar („+50 m bestätigt“), ohne erneute Bestätigung. Der Bestätigungsdialog zeigt „bisher bestätigt“ und „neu“. Die Anzeige erfolgt ohne überflüssige Nachkommastellen und mit Einheit („+18 Stk“).
- **Leistungszeitraum** (Migration `0070`, optional): `service_from`/`service_to`, getrennt vom Aufmaßdatum. Er ist nach dem Abschluss unveränderlich (Trigger `calight_measurement_service_period`) und wird in PDFs und im Gesamtaufmaß ausgewiesen. Für 5.5 dient er als Leistungszeitraum der Abrechnung.
- **Gesamtaufmaß** (`GET /api/measurements/order/{id}/summary-proof-pdf` bzw. `/summary-pdf`; bewertet nur mit `commercial.read`):
  - kumuliert aus abgeschlossenen Aufmaßen, optional „bis einschließlich Aufmaß X“ oder bis zu einem Stichtag (Aufmaßdatum);
  - listet die einbezogenen Teilaufmaße und je Position die Beiträge;
  - optional mit Unterschriftsfeldern;
  - erzeugt keine Mengen und wird nicht archiviert, weil es eine Auswertung mit Stand ist.
- **PDF-Überarbeitung:**
  - Das bewertete Aufmaß zeigt EP, Betrag, Titelsummen, anteiligen Nachlass und Nettosumme. Vorher unterschied es sich vom Nachweis nur durch die Summentabelle.
  - Kopfbereich: Auftrag, Angebot, Objekt, Einsatzort und Leistungszeitraum.
  - Der Tabellenkopf wird nach jedem Seitenumbruch wiederholt; Mehrmengen erscheinen als „+X Einheit“.
  - Archivierte frühere Stände bleiben unverändert abrufbar. Das neue Layout erhält einen eigenen Archivstand (Layoutkennung im Prüfwert).

### 22.5 Mehr- und Mindermengen – Entscheidung

Umgesetzt in 5.4.1 ist nur die **Sichtbarkeit**:
- Mehrmengen und offene Reste je Position;
- Filter im Leistungsverzeichnis;
- Handlungsbedarf „Mehrmengen – kaufmännische Behandlung prüfen“;
- Prognose.

Die **kaufmännische Behandlung** wird nicht provisorisch umgesetzt, sondern mit 5.5. Sie braucht eine eigene, historisierte Entscheidung je Position, die die Abrechnung aus Aufmaßen unmittelbar verwendet. Ein Zwischenmodell müsste später ersetzt werden.

Zielmodell (5.5): Je Positionsschlüssel gibt es nur hinzufügbare Entscheidungen. Eine Änderung erfolgt als neue Entscheidung, die vorherige gilt als ersetzt.

Mehrmenge:

| Entscheidung | Bedeutung |
|---|---|
| zum Vertragspreis | abrechenbar zum EP |
| abweichender Preis | mit Begründung |
| Nachtrag erforderlich | nicht abrechenbar, bis ein Nachtrag angenommen ist |
| in Klärung | |
| nicht berechenbar | |

Mindermenge bzw. entfallene Position:

| Entscheidung |
|---|
| noch auszuführen |
| mit Mindermenge abgeschlossen |
| entfallen |
| in Klärung |

Regeln:
- Die Entscheidung ist getrennt von der Mengenbestätigung im Aufmaß.
- Die ursprüngliche Auftragssumme und historische Aufmaße bleiben unverändert.
- Keine Doppelzählung mit Nachträgen: Eine Mehrmenge mit „Nachtrag erforderlich“ fließt nach Annahme des Nachtrags nicht zusätzlich in die Prognose ein.
- „Entfallen“ und „mit Mindermenge abgeschlossen“ senken den offenen Rest, nicht den Vertragswert. Der Fortschritt wird zusätzlich als „bereinigt“ ausgewiesen.

### 22.6 Verbindliche Anforderungen an 5.5 (Abrechnung aus Aufmaßen)

1. Abrechnung aus einem oder mehreren abgeschlossenen Aufmaßen oder aus dem Gesamtaufmaß. Alternativ: alle offenen Leistungen übernehmen.
2. Auswahl einzelner Positionen und Teilmengen; die abrechenbare Menge ist höchstens aufgemessen − abgerechnet − reserviert.
3. Reservierung beim Vorbereiten und Doppelabrechnungsschutz per Dienst und Trigger. Es gilt dasselbe Muster wie bei Rapporten: Belegzeilen plus `billing_allocations` mit eigener Positionsreferenz.
4. Mehrmengen nur gemäß Entscheidung (22.5); Abschläge bleiben getrennt und werden erst in der Schlussrechnung verrechnet (5.5/5.8).
5. Korrekturaufmaße: eine Unterschreitung bereits abgerechneter Mengen nur mit Hinweis bzw. Bestätigung. Abgerechnete Mengen werden nie still geändert.
6. Leistungszeitraum automatisch aus den Leistungszeiträumen bzw. Aufmaßdaten der verwendeten Aufmaße.
7. Positionen werden nie neu eingegeben, sondern stets aus Grundlage, Nachträgen und Aufmaßen übernommen.
8. Nachvollziehbare Verbindung Aufmaß → Abrechnung → externe Rechnung, in beide Richtungen sichtbar (Aufmaßdetail: Spalte „abgerechnet“).
9. Nachträgliche Zuordnung von Aufmaßleistungen zu bereits erfassten Rechnungen (wie 5.4).
10. Kumulativ gerundeter Nachlass (8.5); Rundungsabweichungen werden ausgewiesen.
11. Herstellerneutral: keine Annahmen über die externe Buchhaltungssoftware.

### 22.7 Später (nur Konzept)

Die schnelle Direkteingabe der Menge je Position bleibt erhalten. Die folgenden Punkte sind optionale Erweiterungen:
- Mengenermittlung mit Rechenansätzen;
- Raum-/Geschosszuordnung;
- mehrere Rechenzeilen je Position;
- einfache Formeln;
- Fotos/Anlagen je Position;
- Bemerkung je Aufmaßposition (benötigt eine additive Spalte an `measurement_items`, Ausgabe im PDF);
- optimierte mobile Erfassung;
- Unterschriftsfelder im Einzelaufmaß-PDF (heute nur im Gesamtaufmaß, weil Einzelaufmaße je Stand archiviert werden).

## 23. Zwischenphase 5.4.2 – UI-Konsolidierung der Auftragsverwaltung

Phase 5.4.2 ist eine reine Konsolidierung der Oberfläche. Sie bringt keine neue Abrechnungslogik und keine Migration. Alle Werte stammen weiterhin aus `OrderProgress`, `BillingCalculator` und `PlannedEffort`.

### 23.1 Übersicht

- **Auftragskopf:** Nummer und Titel, operativer Status, kaufmännischer Status (nur mit Berechtigung, ab „Abgeschlossen“), Auftragsart, Kunde, Objekt, Auftragsdatum und Angebot. Der Kopf bleibt in allen Bereichen sichtbar. Die Statusaktion heißt „Auftrag abschließen“.
- **Kennzahlenzeile** im Dashboard-Stil mit höchstens fünf Kennzahlen, je nach Auftragsart und Berechtigung:
  - Angebotsauftrag: Auftragswert (ursprünglich + Nachträge), Aufgemessen, Leistungsfortschritt, Bereits abgerechnet, Prognose.
  - Regieauftrag: bewertete Rapporte, noch abrechenbar, abgerechnet.
  - Monteure: Mengen bzw. Positionen statt Werten.
- **Handlungsbedarf** im Stil von `dash-todo`. Er zeigt nur Punkte, bei denen etwas zu tun ist, jeweils mit Direktziel; ohne solche Punkte entfällt der Bereich. Die Punkte sind:
  - Auftrag nicht freigegeben, obwohl Rapporte eingereicht sind;
  - Mengenüberschreitungen (Ziel: LV mit Filter „Mehrmenge“);
  - Rapporte zur Bewertung;
  - Aufmaßentwürfe;
  - offene Nachträge;
  - vorbereitete Abrechnungen und Entwürfe, mit Hinweis auf eine fehlende Rechnungsanschrift;
  - Beträge ohne Leistungszuordnung;
  - ungeprüfter Altbestand;
  - als dezente Hinweise: „alle Positionen aufgemessen“ und „noch keine Arbeitszeiten erfasst“.
- **Drei Auswertungsbereiche** im Stil der Kalkulationsübersicht:
  1. **Leistungsstand.** Bezugsgröße ist der aktuelle Vertragswert: grün = innerhalb des Vertrags, grau = offen. Mehrmengen stehen in einer eigenen orangefarbenen Zeile auf derselben Skala (Praxisfall: 90,80 %, +467,26 €).
  2. **Abrechnungsstand.** Bezugsgröße ist der Auftragswert bzw. bei Überschreitung die berechnete Summe. Die Begriffe sind: Auftragswert, bereits abgerechnet (davon Abschläge), vorbereitet, **Restlicher Auftragswert** (ersetzt „Noch abrechenbar (Vertrag)“), über dem Auftragswert berechnet, Rapportleistungen noch abrechenbar, ohne Zuordnung. Bis 5.5 wird kein abrechenbarer Betrag aus Vertrags- oder Aufmaßwerten abgeleitet. Aufgemessene Leistungen erscheinen nur als Information (auch im Reiter „Abrechnung“). Ohne vereinbarte Summe (Regie) dienen die abrechenbaren Rapportleistungen als Bezugsgröße.
  3. **Ausführung und Kosten.** Leistungsfortschritt und Stundenverbrauch werden als zwei gleich skalierte Balken gezeigt. Die Skala reicht bis zum größeren Wert, mindestens 100 %. Der Anteil über 100 % ist orange. Kennzahlen: kalkuliert, erfasst, verbleibend bzw. überschritten. Es gibt keine Gewinn- oder Verlustaussage.

### 23.2 Kalkulierte Stunden und Kosten (`PlannedEffort`)

Kalkulierte Stunden und Kosten ergeben sich als Summe aus der Auftragsgrundlage und allen angenommenen Nachträgen (`calculation.analysis` des jeweiligen unveränderlichen Stands).
- Fehlt einer Quelle die Auswertung, ist das Ergebnis als unvollständig gekennzeichnet und die Quelle wird genannt.
- Ohne jede auswertbare Quelle ist das Budget unbekannt (`null`): Es wird weder 0 h noch 0 % angezeigt.
- Sichtbar nur mit `costs.read`.
- Regieaufträge zeigen kein Stundenbudget.

Für Phase 6 (Nachkalkulation) heißt das: Die Planbasis ist die Kalkulation der Stände. Nachträge ohne Auswertung bleiben ausgewiesen, statt sie zu schätzen.

### 23.3 Leistungsverzeichnis

- Eigene Spalte für die Einheit.
- Je Titel ein wertgewichteter Fortschritt: innerhalb des Vertrags / vereinbarter Titelwert, aus `OrderProgress`. Er bleibt auch bei eingeklapptem Titel sichtbar. Praxisfall: Titel 1 86,93 %, Titel 2 95,55 %.
- Werkzeugleiste und Tabellenkopf bleiben beim Scrollen sichtbar (breite Bildschirme).
- Ein Chevron je Position öffnet die Beiträge der einzelnen Aufmaße.
- Ist ein Filter aktiv, weist ein Hinweis darauf hin, dass sich die Summen weiter auf den gesamten Auftrag beziehen.
- Suche, Filter und eingeklappte Titel bleiben je Auftrag in der Sitzung erhalten (`sessionStorage`); ein Filter-Direktlink hat Vorrang.

### 23.4 Aufmaße

- **Gesamtaufmaß als Dialog.** Der Stand ist eindeutig wählbar: alle Aufmaße, bis Aufmaß oder bis Stichtag. Unterschriftsfelder sind optional. Ausgaben: „Nachweis ohne Preise“ und „Bewertet“ (nur mit `commercial.read`).
- **Abgeschlossenes Aufmaß als Dokument.** Statt eines gesperrten Formulars zeigt die Ansicht das Datum, den Leistungszeitraum und Bemerkungen (nur wenn vorhanden). Standardmäßig sind nur die Positionen dieses Aufmaßes sichtbar; ein Filter blendet alle Vertragspositionen ein.
- **Kumulierter Stand** aus `MeasurementService::detail()['cumulative']`: bisher, dieses Aufmaß, kumuliert, davon Mehrmengen.
  - Der Stand ist historisch: Als „bisher“ zählen nur vorher abgeschlossene Aufmaße, spätere ändern die Ansicht nicht.
  - Die Werte sind für Monteure gesperrt.
  - Praxisfall AM2: 2.984,20 / 1.964,94 / 4.949,14 / 467,26.
- **Für 5.5 vorgesehen:** ein Abrechnungsstatus je Aufmaß (nicht / teilweise / vollständig abgerechnet) aus den Zuordnungen nach 22.6. Er wird erst mit der Aufmaßabrechnung eingeführt und nicht vorher gespeichert.

### 23.5 Ausführung

- Kurzübersicht mit Direktaktionen über die vorhandenen Wege: Rapport-Dialog, Tagesbericht anlegen, Zeitauswertung des Auftrags, Material.
- Aktionen stehen im Abschnittskopf und bleiben auch bei eingeklapptem Abschnitt erreichbar.
- „Material und Bestellungen“ ist ein gemeinsamer Abschnitt.
- Welche Abschnitte geöffnet sind, merkt sich das Gerät je Auftrag (`localStorage`); Direktlinks haben Vorrang.
- Es gibt keinen neuen Erfassungsweg. Eine Arbeitszeiterfassung mit vorbelegtem Auftrag existiert nicht, daher führt die Aktion zur Zeitauswertung.

### 23.6 Automatisch angelegte Aufträge

Ein Auftrag, den ein Monteur beim Einreichen eines Rapports automatisch anlegt, bleibt ausdrücklich „Offen“. Andere Ereignisse geben ihn ebenfalls nicht frei. Büronutzer mit `orders.write` sehen im Handlungsbedarf „Auftrag noch nicht freigegeben“; der Hinweis führt zur Statusaktion im Kopf, ohne sie auszulösen.

### 23.7 Kleinere Bereinigungen

- Die Abrechnungsliste zeigt keine Zusätze „· geändert“ bzw. „· vorbereitet“ mehr. Die Bedeutung des Datums steht im Tooltip (Rechnungsdatum, vorbereitet am, zuletzt geändert).
- Mitarbeiter werden als „Name · Nr. X“ angezeigt.
- „Rapporte übernehmen“ ist nur aktiv, wenn übernehmbare Rapportleistungen vorliegen; sonst ist die Aktion deaktiviert und mit Hinweis versehen.
- Eine einzelne weitere Aktion im Aufmaß steht direkt als Schaltfläche da.
- Ungültige Icon-Namen (`alert-triangle`, `list-checks`) wurden ersetzt.

### 23.8 Feinschliff

- Der Auftragskopf zeigt den kaufmännischen Status für Berechtigte (`commercial.read`) unabhängig vom operativen Status. Ohne Objekt steht dort „–“.
- „Prognostizierter Auftragswert“ ersetzt „Prognose Endwert“.
- Die Positionsanzahl erscheint als „x vollständig · y teilweise · z offen“.
- Erfasste und festgeschriebene Stunden stehen in getrennten Zeilen.
- Das Leistungsverzeichnis hat eine Aktion „Zurücksetzen“ bei aktiver Suche oder aktivem Filter. Der Versatz des fixierten Tabellenkopfs folgt der tatsächlichen Höhe der Werkzeugleiste.
- Der Bereich „Ausführung“ hat nur noch die Kurzübersicht. Die Aktionen stehen ausschließlich in den Abschnittsköpfen.
- Abrechnungseditor bei ungeprüftem Abrechnungsstand:
  - Ein Hinweis erklärt die Sperre von „Rapporte übernehmen“.
  - Die Aktion „Abrechnungsstand prüfen“ öffnet den Reiter „Abrechnung“ des Auftrags in einem neuen Tab, damit der Entwurf erhalten bleibt.
  - Bei Rückkehr wird erneut geprüft.
  - Die Sperre selbst ist unverändert.
- Hinweise auf Entwicklungsphasen wurden aus der Oberfläche entfernt (Regel in `AGENTS.md`, Abschnitt 7).

---

## 24. Phase 5.3 – Rechnungskorrekturen, Gutschriften, Stornos, Ersatzrechnungen und Ausbuchungen

### 24.1 Ausgangsstand

Vor 5.3 waren die Belegarten (`credit`, `cancellation`, `replacement`, `client_credit`, `write_off`), Felder (`related_billing_id`, `reason_code`, `release_mode`, `external_issuer`) und die Vorzeichenregel (8.4, `BillingCalculator::sign/effect`) im Datenmodell bzw. in der Berechnung vorhanden, aber nicht nutzbar: Dienst und Oberfläche ließen nur Rechnung, Teil- und Abschlagsrechnung zu; Freigaben, Korrekturgrenzen, Ketten und Ausbuchungen fehlten. Abschnitt 21.1 beschreibt die vorgezogenen Grundlagen (Verbrauch aus Belegzeilen und Zuordnungen).

### 24.2 Datenmodell (Migration `0071_billing_corrections`, additiv)

- **`billing_releases`**: ausdrückliche Leistungsfreigaben (`release`) und Wiederbelastungen (`rebill`) eines Korrekturbelegs (`billing_id`) gegen den Verbrauch eines Ursprungsbelegs (`source_billing_id`). Ziel: Rapportposition (`work_report_item`) oder – vorbereitet für 5.5 – Vertragsposition (`position`, Spalten `target_*`, im Dienst noch nicht zugelassen). Unveränderlich; aufgehoben wird nur durch das Storno des Korrekturbelegs.
  - **Abweichung von 8.4:** Freigaben sind keine `billing_lines.release`-Zeilen, weil Verbrauch auch aus nachträglichen Zuordnungen (`billing_allocations`) ohne Belegzeile stammt und `release`-Zeilen eine Originalzeile verlangen. Eine eigene Tabelle trägt beide Fälle und später Aufmaßpositionen.
- Trigger: Freigabe höchstens bis zum Verbrauch des Ursprungs abzüglich bisheriger Freigaben, Wiederbelastung höchstens bis zur Freigabe und nur bei freier Kapazität (`calight_billing_overcorrected`, `calight_work_report_overbilled`); alle Kapazitätsprüfungen aus `0069` berücksichtigen Freigaben; eine Zuordnung kann nicht unter ihre freigegebene Menge aufgehoben werden.
- Belegbeziehungen (`calight_billing_relation_invalid`): Ursprung gebucht und am selben Auftrag; Korrektur/Storno nie zu Ausbuchungen; Ersatzrechnung nur zu Basisbelegen; Rechnungen ohne Ursprung. Bezüge sind nach dem Buchen unveränderlich, Zyklen damit ausgeschlossen.
- Korrekturgrenze als Absicherung der exakten Dienstprüfung (Σ wirksame direkte Korrekturen ≤ Betrag des Ursprungs) und Schutz bei Berichtigung des Ursprungsbetrags.
- **Dublettenschutz je Aussteller unabhängig von der Buchhaltungssoftware** (`calight_billing_external_duplicate`, gilt für neue Erfassungen und Berichtigungen; bestehende Daten unverändert, der bisherige Index bleibt). Aussteller: leer = eigener Betrieb, `customer:<Kundenrolle>` = Auftraggeber (Gutschriftsverfahren). Gleiche Nummern verschiedener Aussteller sind zulässig.

### 24.3 Berechnung

- **`Domain\Billing\BillingChain`** (einzige Stelle für Ketten): wirksamer Betrag einer Korrektur = Betrag − ihre wirksamen Korrekturen; Restbetrag = Betrag − Σ wirksame direkte Korrekturen; Stand `open`, `corrected`, `fully_corrected`, `cancelled`.
- **`BillingCalculator::orderSummary`** (erweitert, weiterhin einzige Summenlogik): Erlös wie bisher über σ; Abschläge über den Ursprung der Kette (Korrekturen und Stornos von Abschlagsrechnungen mindern die wirksamen Abschläge, keine Mengen); freigegebene Leistung mindert die abgerechnete Leistung; neue Kennzahlen `correctionsNetTotal`, `reductionNetTotal` (gewährte Nachlässe), `waivedNetTotal` (Ausbuchungen), `releasedNetTotal` und Zähler `invoices`, `corrections`, `cancelled`, `corrected`, `writeOffs`.
- **Nachlass** = nicht freigegebener Teil einer Rechnungskorrektur mit kaufmännischem Grund (Kulanz, Nachlass, Mängelabzug, Preisfehler) sowie – **geänderte Regel gegenüber 5.2** – die Unterschreitung des vorbereiteten Betrags bei Rechnungen (nicht bei Abschlägen). Das Storno einer Korrektur hebt deren Nachlass auf; Stornos von Rechnungen sind kein Nachlass.
- **Verbleibender Vertragswert** = aktueller Auftragswert − Erlös − Nachlässe − Ausbuchungen. Historische Werte (ursprünglicher/aktueller Auftragswert, Belegbeträge) bleiben unverändert; ein Angebotsrabatt ist bereits im Auftragswert enthalten und wird nicht erneut gezählt.
- Rapportpositionen: zusätzlich „ausgebucht“ (`waivedQuantity`), Status „Ausgebucht (nicht berechnet)“.

### 24.4 Abläufe und Regeln

| Vorgang | Belegart | Betrag | Leistungsmengen |
|---|---|---|---|
| Korrigieren (Teilbetrag, auch Gutschrift an Kunden) | `credit` | ≤ Restbetrag | keine, Teilmengen oder alle – ausdrücklich gewählt, Vorbelegung nach Grund (9.2) |
| Stornieren | `cancellation` | = Restbetrag | wie oben |
| Stornieren und ersetzen (atomar) | `cancellation` + `replacement` | Storno = Restbetrag, Ersatz frei | alle Leistungen gehen per Zuordnung direkt auf die Ersatzrechnung über (keine Zwischenphase) |
| Ersatzrechnung nachträglich | `replacement` | frei | Zuordnung danach; nur zu vollständig storniertem Beleg, höchstens einmal |
| Gutschrift des Auftraggebers | `client_credit` | Erlös + | wie Rechnung; Korrekturen mindern |
| Korrektur stornieren | `cancellation` zur Korrektur | = wirksamer Betrag | Freigaben werden erneut belastet (nur bei freier Kapazität) |
| Nicht berechnen (Ausbuchung) | `write_off` | kein Erlös | Rapportleistungen „nicht berechnet“ und/oder Vertragsbetrag; Begründung Pflicht |
| Ausbuchung aufheben | `write_off` mit Bezug | kein Erlös | ausgebuchte Leistungen wieder abrechenbar; einmalig |

- Korrekturen sind nachträglich erfasste Belege (Herkunft `recorded`) mit eigener Belegnummer, Datum, Betrag (positiv), Grund und optionalem PDF; Empfänger und Leistungszeitraum stammen aus dem Ursprung.
- Vor jedem verbindlichen Vorgang führt der Dienst einen vollständigen Probelauf in einer zurückgerollten Transaktion aus (`dryRun`) und liefert die Wirkung (Belege, Erlöswirkung, Kennzahlen vorher/nachher, freigegebene Leistungen, Restbetrag). Alle Vorgänge laufen unter `BEGIN IMMEDIATE`; `expectedRemaining` erkennt zwischenzeitliche Änderungen (HTTP 409).
- **Abgeschlossene Aufträge [E14]:** Korrekturen ohne Leistungsfreigabe und Stornos von Korrekturen sind zulässig (gekennzeichnet „nach Abschluss erfasst“, ohne Datumsgrenze); steigt dadurch der rechnerische Vertragsrest, ist eine Bestätigung nötig. Freigebende Korrekturen nur als „Stornieren und ersetzen“, sonst Wiedereröffnung. Ausbuchen und Aufheben nur bei offener Abrechnung. Kein automatischer Status- oder Abschlusswechsel. Altbestand (`legacy`) folgt denselben Regeln.
- **Berichtigung ≠ Korrektur:** Die Berichtigung bleibt auf Übertragungsfehler beschränkt; der Aussteller bleibt erhalten, Stornobeträge sind nicht berichtigbar, Korrekturbeträge nur innerhalb des Restbetrags, Ursprünge nicht unter ihre Korrekturen; Ausbuchungen haben keine Referenzdaten. Ketten, Freigaben und Zuordnungen bleiben unberührt.
- Verlauf: Belegereignisse sind technisch fest (Aktionen aus `0067`); Folgebelege erscheinen am Ursprung als abgeleitete Einträge („Storniert durch …“), Freigaben mit Benutzer und Zeitpunkt.

### 24.5 Oberfläche

- Kontextaktionen am erfassten Beleg: Korrigieren, Stornieren, Stornieren und ersetzen, Ersatzrechnung erfassen, Ausbuchung aufheben (Rechte serverseitig, `detail()['correction']['permissions']`). Dialoge sind vorbelegt; die Wirkungsübersicht erscheint vor dem Speichern.
- Abschnitt „Bezüge und Korrekturen“ auf der Abrechnungsseite; Listen-Kennzeichen „Storniert“, „Korrigiert“, „zu …“, „Aussteller Auftraggeber“; Filter „Korrekturen“ in der Abrechnungsliste; alle Belegarten im Belegartfilter.
- Auftrag, Reiter Abrechnung: „Nicht berechnen“, Gutschrift des Auftraggebers bei „Bestehende Rechnung erfassen“, Kennzahlen mit Nachlässen und Ausbuchungen. Die Auftragsübersicht (5.4.2) zählt nur noch Rechnungen als „erfasste Rechnungen“; sonst unverändert.
- Neues Skript `billing-corrections.js` (gemeinsam für Abrechnungsseite und Auftrag), keine neuen Hauptmenüs oder Reiter.

### 24.6 Auswirkungen auf 5.4 und Vorbereitung 5.5

- Rapportabrechnung: verfügbar = abrechenbar − reserviert − abgerechnet (netto nach Freigaben) − ausgebucht; die Listenfilter der Rapporte rechnen Freigaben mit. Freigegebene Mengen sind sofort wieder über „Auswahl abrechnen“ verfügbar.
- 5.5 (Aufmaßabrechnung) nutzt dieselbe Freigabetabelle mit `target_kind = 'position'`; nötig sind dort nur die Verbrauchsermittlung je Vertragsposition und die Zulassung im Dienst. Schlussrechnung (`final`) und Sammelrechnung bleiben späteren Phasen vorbehalten; die wirksamen Abschlagsbeträge stehen über `progressNetTotal` bereit.

### 24.7 Risiken

- (Durch 5.3.1 ersetzt, siehe Abschnitt 25.3.) Die Abweichung „unter vorbereitetem Betrag = Nachlass“ ändert den Vertragsrest bestehender Aufträge mit solchen Rechnungen (bewusst, Anforderung „Nachlass nie offen“).
- Belegnummern, die bisher in verschiedenen Buchhaltungsprogrammen doppelt erfasst wurden, bleiben bestehen; neue Dubletten werden gesperrt.
- Die Wirkungsübersicht nutzt einen zurückgerollten Probelauf; die verbindliche Ausführung prüft erneut und kann bei zwischenzeitlichen Änderungen abweichen (dann Konflikt bzw. neue Bestätigung).

## 25. Phase 5.3.1 – Nachbesserung der Abrechnung

### 25.1 Leistungszuordnung je Beleg

Einzige Auswertung: `BillingCalculator::assignment()`. Maßstab ist der bei der Erfassung ohne Einzelpositionen übernommene Betrag (Zeilen „Betrag ohne Leistungszuordnung“), gemindert um wirksame nachträgliche Zuordnungen (Zuordnungen − Aufhebungen). Ergebnis: *Ohne Leistungszuordnung*, *Teilweise zugeordnet* (mit noch nicht zugeordnetem Betrag) oder *Vollständig zugeordnet* (keine Warnung). Korrekturen, Freigaben, Nachlässe und Ausbuchungen sind eigene Vorgänge und verändern diesen Stand nicht; eine Geldkorrektur erzeugt nie eine künstlich fehlende Zuordnung. Abschläge, Korrekturbelege, Ausbuchungen und stornierte Belege benötigen keine Zuordnung. Ersatzrechnungen übernehmen die Zuordnungen des stornierten Belegs; ein Mehrbetrag erscheint als „teilweise zugeordnet“. Liste, Karten, Filter (exakt in Cent), Auftrag und Belegdetail nutzen dieselbe Regel. Ursache des Praxisfehlers: Liste, Detail und Filter prüften bisher nur, ob eine solche Zeile existiert.

### 25.2 Leistungsnachweise

Je Rapport genau ein Block mit Positionen und nachträglichen Zuordnungen (Menge, Einheit, Einzelpreis, Netto, Art der Zuordnung, Benutzer und Zeitpunkt, Aufhebung), PDF-Link und Gegenüberstellung Rechnungsbetrag / zugeordnete Leistung / Differenz. „Rapportleistungen zuordnen“ ist deaktiviert und erläutert, wenn keine zuordenbaren Leistungen bestehen.

### 25.3 Rechnungsdifferenzen

Die Regel aus 5.3 („geringerer Betrag = Nachlass“) ist aufgehoben. Eine Unterschreitung des vorbereiteten Betrags muss eingeordnet werden (`billings.difference_kind`):

| Einordnung | Wirkung |
|---|---|
| Rundungsdifferenz (nur bis 0,05 €) | erledigt, nicht offen |
| Preisnachlass, Kulanz | gewährter Nachlass, nicht offen |
| Teilabrechnung | Rest bleibt offen, keine Mengenfreigabe |
| Sonstiges (Begründung Pflicht) | erledigt, nicht offen |
| nicht eingeordnet (Bestand) | offen, als „Differenz ungeklärt“ gekennzeichnet |

Überschreitungen und Abschläge: Begründung bzw. Rundung wie bisher. Bestehende Differenzen werden nicht rückwirkend gedeutet; sie lassen sich über „Differenz einordnen“ begründet nachträglich einordnen (Verlauf mit Vorher/Nachher). Doppelzählung: Angebotsnachlässe stecken im Auftragswert, Rechnungsdifferenzen im Unterschied zum vorbereiteten Betrag, Korrekturen in eigenen Belegen – jeder Betrag wird genau einmal berücksichtigt.

### 25.4 Korrekturketten

- Storno einer freigebenden Korrektur belastet die Freigabe erneut; abgewiesen (Dienst mit Erläuterung, Trigger als Absicherung), wenn die Leistung inzwischen erneut abgerechnet, reserviert oder ausgebucht ist.
- „Zuordnung aufheben“ ist eine Leistungsfreigabe und bei kaufmännisch abgeschlossenen Aufträgen gesperrt (Dienst und Trigger `billing_allocations_reverse_closed`).
- „Stornieren und ersetzen“ überträgt die Leistungen unmittelbar auf die Ersatzrechnung; keine zwischenzeitliche Verfügbarkeit.

### 25.5 Oberfläche

Eine Aktion „Rechnungskorrektur“ (Vorgang im Dialog), „Erfasste Rechnungsdaten berichtigen“ und „Differenz einordnen“ unter „Weitere Aktionen“, „Nicht berechnen“ im Auftrag unter „Weitere Aktionen“; „Vorschau“ statt „Wirkung prüfen“; nacherfasste Beträge ohne Einzelpositionen in reduzierter Tabelle; Verlauf mit Aktion, Benutzer, Zeitpunkt, Begründung und geänderten Werten (deutsch formatiert, nur tatsächliche Änderungen).

### 25.6 Gesamtaufmaß-PDF

„Stand“ erscheint nur noch einmal. Der Leistungszeitraum stammt ausschließlich aus erfassten Leistungszeiträumen der Aufmaße, nie aus dem Aufmaßdatum; fehlt er überall, entfällt die Angabe. Weitere Optimierungen sind für 5.7 vorgemerkt (ROADMAP). Archivierte Dokumente bleiben unverändert.

## 26. Phase 5.5.1 – Mengenmodell und kaufmännische Mengenentscheidungen

Details siehe `BILLING_MEASUREMENT_CONCEPT.md` Abschnitt 17. Für die Abrechnung relevant:

- **Mengenentscheidungen** (`order_quantity_decisions`, Migration 0073): Sie werden nur hinzugefügt und gelten je Position und Menge. Es gibt keine pauschale Bestätigung, technisch bestätigte Mehrmengen bleiben ungeklärt.
- **Prognose:** nur anerkannte Mehrmengen. Ungeklärte, zurückgestellte und noch nicht wirksam übertragene Mengen erscheinen als „möglich“. Entfall mindert den bereinigten Auftragswert.
- **„Nicht berechnen“:** Es wird die bestehende Ausbuchung (24) mit einer Positionszeile und `billing_lines.quantity_decision_id` verwendet. Die nicht berechnete Mehrmenge mindert den verbleibenden Vertragswert nicht, weil sie nie Teil des Vertragswerts war (`overrunWaivedNetTotal`). Das Aufheben der Ausbuchung macht die Mehrmenge wieder ungeklärt.
- **Kaufmännischer Abschluss:** zusätzlich gesperrt bei ungeklärten oder zurückgestellten Mengen, offenen Überträgen und Mengenkonflikten. Die Sperre ist nicht bestätigbar.
- **Rechte:** wie Abrechnungen (`billing.write` + `commercial.read`, aktives Modul). Monteure entscheiden nicht und sehen keine Werte.


## 27. Phase 5.5.2 – Abrechnung aus Aufmaßen

Positionszeilen (`line_kind = position`) entstehen ausschließlich über „Leistungen abrechnen“ bzw. „Aufmaßleistungen übernehmen“ und tragen dauerhaft ihre Preisgrundlage (`pricing_basis`, ggf. Mengenentscheidung) sowie ihre Aufmaßanteile (`billing_measurement_shares`). Einheit und Einzelpreis sind geschützt; Menge und Beschreibung bleiben im Entwurf änderbar. Entwürfe reservieren nichts; beim Vorbereiten werden Verfügbarkeit und Rundung neu berechnet, Konflikte führen zu HTTP 409 mit Hinweis im Editor. Der verbleibende Vertragswert berücksichtigt abgerechnete anerkannte Mehrmengen (`billedOverrunNetTotal`), sodass eine vollständig abgerechnete Leistung einschließlich Mehrmengen einen Restwert von 0,00 € ergibt. Details: `BILLING_MEASUREMENT_CONCEPT.md` Abschnitt 18.

## 28. Phase 5.5.3 – Rechnungskorrekturen und Mengenfreigaben

Korrekturen und Stornos (Abschnitt 25) gelten jetzt auch für Rechnungen mit Positionen aus Aufmaßen. Betrag und Leistungsfreigabe sind getrennt: nur Betrag, Teilfreigabe je Position oder Rapportleistung, vollständige Freigabe. Positionsfreigaben werden den Aufmaßanteilen zugeordnet, vom jüngsten Aufmaß an, und übernehmen den anteiligen Nachlass. Grenzen sichern Trigger aus Migration 0075. Bei Aufmaßleistungen ersetzen „Storno mit Freigabe“ und „Freigegebene Leistungen abrechnen“ das Stornieren und Ersetzen. Die Auftragsprognose mindert nur endgültige Nachlässe. Eine Freigabe an einem abgeschlossenen Auftrag hebt den Abschluss auf (nur Administratoren). Details: `BILLING_MEASUREMENT_CONCEPT.md` Abschnitt 22.

## 29. Phase 5.5.4 – Nachträgliche Leistungszuordnung und Konsolidierung

Erfasste Rechnungen ohne Leistungszuordnung können jetzt mit Aufmaß-, Vertrags- und Rapportleistungen belegt werden: über die gemeinsame Leistungsauswahl, mit sofortigem Mengenverbrauch und Aufhebung per Gegenbuchung (Migration 0076, `billing_position_allocations`). Die Zuordnung wird bewusst als vollständig bestätigt („Leistungszuordnung vollständig“); eine Abweichung zum Rechnungsbetrag wird wie eine Rechnungsdifferenz eingeordnet, ein bestätigter Mehrbetrag gilt als zusätzlicher Erlös. Stornieren und Ersetzen überträgt auch Aufmaßleistungen auf die Ersatzrechnung. Freigaben können gezielt einem Aufmaß zugeordnet werden. Ausbuchungen mindern die Prognose ohne Doppelabzug. Details: `BILLING_MEASUREMENT_CONCEPT.md` Abschnitt 23.

## 30. Phase 5.6 – Abschlags- und Schlussrechnungen

Calight bleibt schlank: keine Buchhaltung, keine Zahlungs- oder Offene-Posten-Verwaltung, kein Mahnwesen. Zahlungen werden nie unterstellt; die Buchhaltungssoftware bleibt führend (1.3).

### 30.1 Belegarten und Wirkung

| Art | Mengenwirkung | Betragswirkung | Leistungs-KPI | Prognose |
|---|---|---|---|---|
| Rechnung / Teilrechnung | rechnet konkrete Leistungen endgültig ab (Verbrauch) | Erlös | abgerechnete Leistung | unverändert |
| Abschlagsrechnung | keine | Erlös ohne Leistungsbezug | keine | unverändert |
| Schlussrechnung | rechnet die übrigen Leistungen endgültig ab | Erlös = Leistungen − verrechnete Abschläge | abgerechnete Leistung (volle Leistungszeilen) | unverändert |

- Bestehende Daten bleiben kompatibel: Art `final` und `progress_deduction` sind seit 0067 im Datenmodell vorhanden; vor 5.6 gab es keine Schlussrechnungen.
- Teil- und Schlussrechnung unterscheiden sich nur in der Abschlagsverrechnung und darin, dass es höchstens eine wirksame (vorbereitete oder erfasste, nicht stornierte) Schlussrechnung je Auftrag gibt (E9). Später hinzukommende Leistungen werden als Rechnung abgerechnet; soll die Schlussrechnung ersetzt werden, wird sie zuerst storniert.
- Abschläge: Bestand reicht aus (Entwurf → Vorbereiten → Rechnung erfassen; Nacherfassung externer Abschläge einschließlich kumulierter Fremdrechnungen nach D11, erfasst wird der neu berechnete Betrag). Kein Prozentsatz, kein Zahlungsplan, keine Positionen.

### 30.2 Schlussrechnung vorschlagen

Abrechnungsreiter → Weitere Aktionen → „Schlussrechnung“ (bzw. „Schlussrechnungsentwurf öffnen“). Es gibt keinen Assistenten; der Entwurf öffnet sich im bestehenden Editor.

- Vorgeschlagen werden alle noch verfügbaren Leistungen: Aufmaßbeiträge mit Preisgrundlage (Vertrags- und Nachtragsmengen, anerkannte Mehrmengen zum Vertragspreis, abweichende Preise, wieder freigegebene Leistungen) und bewertete Rapportleistungen – über die bestehende Leistungsauswahl (`fromSelection`, gleiche Prüfungen und Nachlassberechnung).
- **Nicht** vorgeschlagen werden Vertragsmengen ohne Aufmaß („Nach Vertrag“, D6): Sie bleiben eine bewusste Auswahl mit Bestätigung über „Leistungen übernehmen“. Damit gelangen nicht ausgeführte Positionen nie versehentlich in die Schlussrechnung.
- Vorhandener Schlussrechnungsentwurf: Er wird geöffnet statt eines zweiten (wiederholte Anfragen, parallele Fenster). Entwürfe reservieren nichts (E4).
- Funktioniert mit entfallenen Positionen, Teilmengen, Summen unter oder über dem Vertrag, mit oder ohne Teil- und Abschlagsrechnungen, für reine Regie- und für gemischte Aufträge; 100 % Ausführung ist keine Voraussetzung.

### 30.3 Mindermengen und offene Restmengen

- Der Editor zeigt kompakt: „Bei 3 Positionen bestehen noch nicht ausgeführte Vertragsmengen im Wert von 850,00 € netto.“ Grundlage ist dieselbe Ermittlung wie in der Abschlussprüfung (offene Restmenge ohne Mindermengenentscheidung oder zurückgestellt).
- Aktionen: „Positionen anzeigen“, „Einzeln entscheiden“ (Leistungsverzeichnis, Filter „offen“) und „Alle als entfallen bestätigen“ (bestehende Mindermengenentscheidung: „Rest entfällt“ bei teilweise, „Position entfällt“ bei nicht ausgeführten Positionen; Begründung Pflicht; Prüfwert je Position; `POST /api/billings/order/{id}/quantity-decisions/omit-remaining`).
- **Sicherer Zeitpunkt:** Eine Mindermengenentscheidung entsteht nur durch die ausdrückliche Bestätigung im Dialog und ist sofort wirksam – unabhängig vom Entwurf. Vorschau, Entwurf, Verwerfen, Löschen und Wiedereröffnen legen nichts fest. Rückgängig bleibt sie über „Wird noch ausgeführt“.
- Keine automatische Entfallwertung, keine Nullpositionen. Eine Schlussrechnung darf mit offenen Restmengen vorbereitet werden; die Restmengen bleiben sichtbar, und der kaufmännische Abschluss fragt sie wie bisher als bestätigbaren Vorgang ab.

Drei Fälle bleiben getrennt:

| Fall | Werkzeug | Prognose | Nachkalkulation |
|---|---|---|---|
| Leistung entfällt | Mindermengenentscheidung | sinkt | keine Leistung, kein Erlös |
| ausgeführt, nicht berechnet | Ausbuchung (25) | sinkt (endgültiger Verzicht) | Leistung ohne Erlös |
| Nachlass / Rechnungsdifferenz | Differenzeinordnung bzw. Korrektur (24, 25) | sinkt nur bei endgültigem Nachlass | Erlösminderung |

Die Abschlagsverrechnung ist keiner dieser Fälle: weder Nachlass noch Verzicht noch Differenz.

### 30.4 Abschlagsverrechnung

- Gefunden werden automatisch alle erfassten Abschlagsrechnungen des Auftrags. Je Abschlag: Nummer, Datum, ursprünglicher Betrag, bereits verrechnet bzw. vorbereitet, noch verrechenbar, Verrechnung dieser Rechnung (Eingabe).
- Wirksamer Abschlag = erfasster Betrag abzüglich wirksamer Korrekturen und Stornos (`BillingChain`). Verrechenbar = wirksam − in erfassten, nicht stornierten Rechnungen verrechnet − in vorbereiteten Rechnungen verrechnet.
- Vorschlag: der verrechenbare Betrag je Abschlag. Teilbeträge, Ausschluss (Haken entfernen bzw. 0,00) und Teilverrechnung sind möglich.
- Gespeichert wird je Abschlag eine Zeile `progress_deduction` mit negativem Betrag und Bezug (`related_line_id`) auf die Abschlagszeile; die Bezeichnung nennt Belegnummer und Datum.
- Altbestand ohne Abschlagszeile (nur theoretisch, Nacherfassung legt seit 5.2 immer eine an) wird angezeigt, ist aber nicht verrechenbar.

### 30.5 Zusammenfassung im Editor

Nur relevante Zeilen: Gesamtleistung und „bereits endgültig abgerechnete Leistungen“ nur, wenn es solche gibt; „verrechnete Abschläge“ nur bei Verrechnung.

| Beispiel 1 | | Beispiel 2 (Teilrechnung 4.000) | | Beispiel 3 (Mindermengen) | |
|---|---:|---|---:|---|---:|
| Aktuelle Leistungen | 22.350,00 | Gesamtleistung | 22.350,00 | Vertrag | 20.000,00 |
| Abschlag 1 | −5.000,00 | bereits abgerechnet | −4.000,00 | entfallen (Mindermengen) | −2.000,00 |
| Abschlag 2 | −8.000,00 | aktuelle Leistungen | 18.350,00 | aktuelle Leistungen | 18.000,00 |
| | | Abschläge | −8.000,00 | Abschläge | −10.000,00 |
| **Restbetrag** | **9.350,00** | **Restbetrag** | **10.350,00** | **Restbetrag** | **8.000,00** |

Teilrechnungen werden nie ein zweites Mal von der aktuellen Auswahl abgezogen: Ihre Leistungen sind verbraucht und erscheinen nicht mehr im Vorschlag. Zusätzlich angezeigt: nicht verrechnete Abschläge, die offen bleiben, erfasste Rechnungen ohne Leistungszuordnung (D15) und weitere vorbereitete Abrechnungen.

### 30.6 Sonderfälle

| Fall | Verhalten |
|---|---|
| Abschlag vollständig bzw. teilweise verrechnet | Verrechenbar 0 bzw. Rest; Rest bleibt Hinweis „Abschläge … noch nicht verrechnet“ |
| Abschlag korrigiert | Verrechenbar nur noch der wirksame Betrag. Eine Korrektur bzw. Berichtigung unter den verrechneten oder vorbereiteten Betrag wird abgewiesen (zuerst Schlussrechnung korrigieren/stornieren bzw. Vorbereitung verwerfen) |
| Abschlag storniert / storniert und neu erfasst | Storniert: nicht verrechenbar. „Stornieren und ersetzen“ gibt es für Abschläge weiterhin nicht; der neu erfasste Abschlag ist ein eigener verrechenbarer Beleg |
| Kumulierte externe Abschläge (D11) | Erfasst wird je Fremdrechnung der neu berechnete Betrag; jeder ist für sich verrechenbar |
| Schlussrechnung 0,00 € | Zulässig, wenn Abschläge die Leistungen genau decken |
| Überdeckung | Deutlich angezeigt; Vorbereiten erst nach Kürzung. Keine stille Kappung, keine automatische Gutschrift oder Ausbuchung; Rest bleibt offen |
| Keine weiteren offenen Leistungen | Schlussrechnung besteht ggf. nur aus Abschlagsverrechnungen; ohne jede Zeile kann sie nicht vorbereitet werden |
| Vorbereitet ≠ erfasst | Unverändert wie jede Rechnung: Differenz begründen und einordnen (E5, 5.3.1); die Verrechnung bleibt wie vorbereitet |
| Korrektur / Storno der Schlussrechnung | Korrektur lässt die Verrechnung bestehen; Storno gibt die Abschläge wieder zur Verrechnung frei (Leistungsfreigabe wie bei jeder Rechnung wählbar). Danach ist eine neue Schlussrechnung möglich. Eine Schlussrechnung über 0,00 € kann mangels Betrag nicht storniert werden |
| Später hinzukommende Leistungen | Als Rechnung abrechnen (E9) |

### 30.7 Reservierung und Schutz

- Entwurf: reserviert nichts; beim Speichern wird nur geprüft (gleiche Regeln wie unten).
- Vorbereiten: prüft in derselben Transaktion (`BEGIN IMMEDIATE`) Leistungen und Verrechnungen und schützt die verrechneten Beträge gegen weitere Verrechnung und gegen Korrekturen des Abschlags. Erfassen: erneute Prüfung; erst dann ist die Verrechnung wirksam. Verwerfen gibt frei; Korrekturen und Stornos sind über die bestehende Belegkette nachvollziehbar.
- Verhindert werden: doppelte Verrechnung (auch je Rechnung doppelt), Verrechnung über den wirksamen Betrag, auftragsübergreifende Verrechnung, Verrechnung stornierter Beträge, parallele Fenster (Versionsprüfung, 409) und wiederholte Anfragen (vorhandener Entwurf wird geöffnet).
- Zweite Schutzschicht in der Datenbank (Migration `0078_billing_progress_deductions`, nur Trigger): Verrechnungszeilen sind negativ und verweisen auf die Abschlagszeile einer erfassten Abschlagsrechnung desselben Auftrags; beim Vorbereiten und Erfassen übersteigt die Summe aller vorbereiteten und erfassten, nicht stornierten Verrechnungen nie den wirksamen Abschlag (Korrekturen einstufig; mehrstufige Ketten prüft der Dienst).

### 30.8 Kennzahlen

- Abschläge erhöhen weder Leistungsfortschritt noch Prognose noch „Jetzt abrechenbar“. „Abgerechnet“ (Erlös) enthält sie; der Hinweis der Kachel nennt noch nicht verrechnete Abschläge. Die fünf Kacheln bleiben (D13); weitere Angaben stehen in den Berechnungsdetails.
- Beispiel: Leistung 10.000 €, Abschlag 4.000 €, Schlussrechnung 6.000 € → abgerechnet 10.000 €, abgerechnete Leistung 10.000 €, Prognose 10.000 €, offene Abschläge 0 €.
- Abzüge stornierter Schlussrechnungen zählen nicht mehr als verrechnet (`BillingCalculator`).

### 30.9 Abschluss

Keine automatische Abschlussaktion; Schlussrechnung und kaufmännischer Abschluss bleiben getrennt. Bestehende Regeln decken die Fälle ab: Schlussrechnungsentwurf und vorbereitete Schlussrechnung sperren (wie jeder Entwurf bzw. jede vorbereitete Abrechnung); offene Restmengen ohne Entscheidung sind bestätigbar; nicht oder teilweise verrechnete Abschläge – auch nach einer Überdeckung – sind ein Hinweis; freigegebene, noch nicht abgerechnete Leistungen sperren als „noch abrechenbar“. Keine zusätzliche Sperre; Wiedereröffnung und Verlauf unverändert.

### 30.10 Nachvollziehbarkeit (Vorbereitung 5.7)

Nach dem Vorbereiten ist der Stand unveränderlich (Trigger aus 0067): Positionen, Mengen, Preise, Nachlass, Verrechnungszeilen mit Bezug und Bezeichnung des Abschlags sowie der Betrag. Bereits abgerechnete Teilrechnungen und die Gesamtleistung ergeben sich aus den erfassten Belegen. Historische Abrechnungen werden nicht verändert. Kein PDF, keine interne Rechnungserstellung, keine E-Rechnung, keine Lexware-Schnittstelle in 5.6.

### 30.11 Technische Entscheidungen

- Kein neues Datenmodell: `billings.kind = 'final'` mit `final_mode = 'remaining'`, Zeilen `progress_deduction` mit `related_line_id` (0067). Migration 0078 ergänzt nur Trigger; Bestand bleibt unverändert, keine erfundenen Altzuordnungen, keine neuen Tabellen (SystemPurgePlanner unverändert).
- Dienst: `BillingService::finalDraft` (über `createDraft` mit `kind = final`), `progressOffsetRows`, `assertDeductions`, `assertSingleFinal`; Korrekturgrenze in `correct` und `correctReference`. `QuantityDecisionService::omitRemaining`, `PositionBillingService::remainders`.
- Berechnung ausschließlich in `BillingCalculator` (BigDecimal, Cent); Oberfläche rechnet nur eine exakte Vorschau in Cent.
- Teilrechnungen verrechnen keine Abschläge (bewusste Vereinfachung gegenüber 8.4a in 5.0).
- Externe Schlussrechnungen: seit 5.6.1 als Schlussrechnung nacherfassbar (siehe 30.12).
- Rechte unverändert (`billing.write` + `commercial.read`); Monteure sehen keine Beträge.

### 30.12 Phase 5.6.1 – Abschlusskorrekturen (23.12.2026)

- **Reihenfolge:** Ein Schlussrechnungsentwurf ist jederzeit möglich. Andere vorbereitete Abrechnungen des Auftrags werden im Editor mit Nummer, Betrag und Link angezeigt. Vorbereiten der Schlussrechnung erst, wenn diese erfasst oder verworfen sind; solange eine Schlussrechnung vorbereitet ist, wird keine andere Abrechnung vorbereitet (serverseitig, `assertPrepareSequence`). Entwürfe werden nie automatisch gelöscht oder umgewandelt. Leistungen, die nach dem Verwerfen wieder verfügbar sind, aber im Entwurf fehlen, werden mit „Leistungen übernehmen“ angezeigt.
- **Zusammenfassung (rechtsbündig unter den Positionen):** Gesamtleistung des Auftrags = bereits abgerechnet + anderweitig vorbereitet + aktuell abzurechnende Leistungen; abzüglich verrechneter Abschläge = verbleibender Rechnungsbetrag. Nullzeilen werden ausgeblendet. Der Vertragswert ist nur ein Hinweis, die Erlösprognose bleibt im Abrechnungsreiter.
- **Leistungsnachweise:** zustandsabhängige Bezeichnung (Im Entwurf enthalten, Reserviert, Abgerechnet, Freigegeben, Storniert); nachträgliche Zuordnung bleibt erkennbar.
- **Storno 0,00 €:** Eine wirksame Schlussrechnung über 0,00 € kann storniert werden (Freigabe von Mengen und Abschlagsverrechnung); ein Storno über 0,00 € gilt als wirksam, solange es nicht selbst storniert ist (`BillingChain::cancelledBy`).
- **Nacherfassung als Schlussrechnung** mit optionaler Abschlagsverrechnung je Abschlag. Es gelten dieselben Grenzen wie in vorbereiteten Schlussrechnungen und höchstens eine wirksame Schlussrechnung je Auftrag. Spätere Zusatzleistungen bleiben als Rechnung abrechenbar.
- **Leistungszeitraum** des Schlussrechnungsentwurfs: aus vorhandenen Daten des gesamten Auftrags (abgerechnete und vorbereitete Belege, Aufmaße, Rapporte); ohne Daten bleibt er leer.
- **Migration 0079 (nur Trigger):** Verrechnungsgrenze in ganzen Cent, Korrekturkette vollständig (rekursiv), Storno-Wirksamkeit wie in `BillingChain`.
- **Leistungsauswahl (gemeinsame Komponente für Abrechnungsreiter, Zuordnung, Nicht berechnen):** Reservierte Leistungen anderer vorbereiteter Abrechnungen werden nicht angeboten; Entwürfe reservieren weiterhin nichts. Leere Gruppen werden ausgeblendet, Anzeigeoptionen stehen in „Auswahloptionen“. Die Spalten Abgerechnet und Reserviert erscheinen nur bei Bedarf. In der Schlussrechnung entspricht die Summe dem Leistungswert vor Abschlagsverrechnung.
- Unverändert: Abschläge nur als manuelle Nettobeträge, Verrechnung nur in Schlussrechnungen, kein automatischer Ausgleich, kein automatischer Abschluss, keine Zahlungsverwaltung.
