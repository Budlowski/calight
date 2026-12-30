# UI-Richtlinien

Kurze, verbindliche Regeln für eine einheitliche Oberfläche. Grundlage ist das bestehende Erscheinungsbild: dunkelblaue Navigation, helle Inhaltsflächen, kompakte Formulare, lokale Lucide-Icons. Kein Framework, keine UI-Bibliothek.

Technische Bausteine: `app.css` (Variablen und der Abschnitt „Gemeinsame UI-Muster“ am Dateiende), `calight.js` (u. a. `Calight.suggest`), `modal.js`, `list-view.js` und `ui.js` (Icons, Aktionsmenüs, Löschbestätigung, `Strg+S`).

## Designsystem „Werkbank“ (verbindlich für neue Module)

Leitidee: ruhige, technische Arbeitsfläche. Dunkelblaue Navigation, helle Flächen, Haarlinien statt Kästen, wenige gezielte Farbakzente, tabellarische Ziffern. Gliederung entsteht über Typografie, Abstand und Trennlinien – nicht über zusätzliche Rahmen.

**Tokens** (`:root` in `app.css`, nie Farbwerte direkt in Modulregeln):

| Gruppe | Variablen |
|---|---|
| Farben | `--ink`, `--ink-soft`, `--muted`, `--navy`, `--navy-2`, `--primary`, `--surface`, `--surface-sunken`, `--surface-hover`, `--surface-selected`, `--border`, `--border-strong`, `--hairline` |
| Status | `--status-{neutral,info,warning,success,special,muted,danger}-{bg,fg}`, `--danger`, `--success`, `--warning`, `--info` |
| Schrift | `--font-family`, `--font-xs` 11, `--font-small` 12, `--font-base` 14, `--font-md` 15, `--font-lg` 16 (Abschnitte), `--font-xl` 22 (Seitentitel); `--weight-regular/-medium/-semibold/-bold` |
| Abstände | `--space-1` … `--space-6`, `--section-gap` 16 px zwischen gleichrangigen Bereichen |
| Formen | `--radius` 4 (Bedienelemente), `--radius-md` 6 (Flächen, Dialoge, Toasts), `--radius-pill`; `--shadow-raised`, `--shadow-overlay` (nur schwebende Elemente) |
| Bedienung | `--control-height` 34, `--control-height-sm` 28, `--control-height-touch` 40, `--focus-outline`, `--hover-bg`, `--duration` |
| Breakpoints | 480 (Smartphone), 800 (Tablet hoch), 1024 (Navigation klappt ein), 1400 (Inhaltsbreite) – nur dokumentiert |

**Regeln gegen generische Muster:**
- Keine farbigen Randstreifen links an Karten, Hinweisen oder Editoren. Hervorhebung über Flächenton, Schriftgewicht oder eine 1-px-Kontur.
- Keine Karten in Karten: `.card .card` wird automatisch zur Gliederung mit Haarlinie. Listen in Bereichen (`.offer-detail-list`, `.document-list`) haben keinen eigenen Rahmen.
- Kennzahlen als eine Leiste mit Haarlinien (`.order-value-summary`, `.order-kpi-grid`, `.time-summary`), keine Kästchen im Kasten.
- Badges nur für Status und fachliche Rollen; nicht als Dekoration.
- Leere Bereiche: ein linksbündiger Satz (`.empty-state`); Bereiche ohne Daten und ohne Aktion weglassen.
- Erklärtexte höchstens eine Zeile; Details in `<details>` oder Tooltip.

**Bausteine (Beispiele):**
```html
<!-- Seitenkopf -->
<div class="page-heading"><div><h1>Aufträge</h1><p>Kurzer Untertitel</p></div><button class="button" data-icon="plus">Auftrag anlegen</button></div>
<!-- Bereich mit Anzahl in der Überschrift (keine zweite Zählzeile) -->
<section class="card"><div class="section-heading"><h2>Aufträge (3)</h2><button class="button button-light">…</button></div>…</section>
<!-- Kleinbeschriftung über Werten/Gruppen -->
<h2 class="eyebrow">Kennzahlen</h2>
<!-- Formulargruppe: Stern direkt an der Beschriftung -->
<label><span class="field-label">Kunde <span aria-hidden="true">*</span></span><select required>…</select><small>Hinweis</small></label>
<!-- Einklappbarer Bereich -->
<details class="card"><summary class="section-heading"><h2>Verlauf (4)</h2></summary>…</details>
<!-- Kompakter dauerhafter Hinweis -->
<details class="notice notice-warning notice-compact"><summary>Kurzfassung</summary><p>Details</p></details>
```
Feldbreiten nach Inhalt: `.input-xs` (90), `.input-sm` (140), `.input-md` (260); Formulare auf Detailseiten höchstens `.form-narrow` (760) oder in Rastern. Buttons in Formularrastern werden nie gestreckt.

## Aktionen und Buttons

- **Hierarchie:** höchstens eine Primäraktion (`.button`) je Bereich. Sekundäraktionen nutzen `.button-light`, Löschen `.button-danger-light` oder einen Menüeintrag. Löschen wird global über `ui.js` bestätigt.
- **Ort:** Seitenaktionen stehen rechts im Seitenkopf (Smartphone: unter dem Titel). Abschnittsbezogene Aktionen gehören an den jeweiligen Abschnitt, z. B. die kaufmännische Bearbeitung am Rapport.
- **Menüs:** Seltene Aktionen kommen unter „Weitere Aktionen“ (`details.context-menu`, Icon `menu`). Fachlich zusammengehörige Wege erhalten ein eigenes Menü, z. B. „Bestätigung“. Häufige Aktionen bleiben direkt sichtbar. Menüs werden nicht verschachtelt.
- **Beschriftung:** kurz und einheitlich.
  - Neue Datensätze in Listen: „<Objekt> anlegen“ (z. B. „Kunde anlegen“, „Artikel anlegen“). Im Dialog „Anlegen“.
  - Formulare: „Speichern“. Bei Entwürfen „Entwurf speichern“, wo der Unterschied zum Einreichen wichtig ist.
  - Statuswechsel: „Einreichen …“, „Abschließen …“ (Auslassungspunkte, wenn ein Dialog folgt), „Bearbeiten“ zum Wiederöffnen.
  - Dokumente im Seitenkopf: „PDF“ (Icon `file-down`), bei Entwürfen „PDF-Vorschau“.
- **Umbruch:** Beschriftungen brechen nie um (`white-space: nowrap`). Bei Platzmangel bricht die Aktionsleiste als Ganzes um.

## Icons

Nur lokale Lucide-SVGs (`assets/icons/lucide`, CSS-Klasse `.icon-<name>`), Größe 16 px, Abstand 7 px zur Beschriftung. Gleiche Funktion, gleiches Icon:

| Funktion | Icon |
|---|---|
| Anlegen/Hinzufügen | `plus` |
| Speichern | `save` |
| Bearbeiten/Unterschrift | `square-pen` |
| Löschen/Entfernen | `trash` |
| PDF/Download/Export | `file-down` |
| Hochladen/Import | `file-up` |
| Kopieren/Korrektur | `copy` |
| Zurücksetzen/Aktualisieren | `refresh-cw` |
| Einreichen/Abschließen/Bestätigung | `clipboard-check` |
| Weitere Aktionen | `menu` |

Reine Icon-Buttons brauchen `aria-label` und `title`.

### Seitenkopf und Brotkrümel

- **Übersichten** (Listen): `.page-heading` mit `h1` und Untertitel direkt auf dem Seitenhintergrund, ohne Brotkrümel und ohne Kopfkarte.
- **Detail- und Bearbeitungsseiten**: zuerst `nav.breadcrumb` (außerhalb jeder Karte), darauf der Kopf als Karte `section.card.order-header-card` mit `.page-heading.order-detail-heading` (bzw. die erste Karte der Seite mit dem `h1`). Aktionen rechts im Kopf.
- Brotkrümel: erster Eintrag mit Startsymbol, Trenner als Chevron, Links mit Hover-Fläche, aktuelle Seite (`aria-current="page"`) dunkel ohne Link.

### Kontaktkarte und Kontaktlinks

Ansprechpartner an Objekt und Auftrag erscheinen als Kontaktkarte (Bild/Initialen, Name, Kennzeichen, Telefon/E-Mail mit Kopierknopf): PHP `templates/partials/contact-card.php`, JS `Calight.contactCard()` – gleiches Markup, keine eigenen Varianten. Wo nur ein Name steht (Kunde, Lieferant in Vorgängen), ist er mit Recht `contacts.read` ein Link: Kunden `/customers/{Rollen-ID}`, Lieferanten `/suppliers/{Rollen-ID}` (Weiterleitung auf den Kontakt nach Buchrechtsprüfung), in JS über `Calight.partnerLink()`. Die mobile Oberfläche verlinkt nicht.

### Abschnittsüberschriften

Alle Bereichsüberschriften sehen gleich aus: **Symbol im Kreis · Titel 16 px · optionaler Untertitel 12 px darunter · Aktionen rechts · Haarlinie unten**. Schrittnummern (`.step-section-number`) werden nicht mehr verwendet; auch Seiten mit festem Ablauf (Tagesbericht, Rapport, Bestellung) gliedern über Symbole.

```html
<!-- Bereichskarte -->
<div class="section-heading"><div><h2><span class="section-icon" data-icon="users" aria-hidden="true"></span>Ansprechpartner (2)</h2><span class="muted">Untertitel</span></div><button …>Aktion</button></div>
<!-- Formularabschnitt -->
<div class="step-section-heading"><span class="section-icon" data-icon="clock-3" aria-hidden="true"></span><div><h2>Arbeitszeiten</h2><small>Untertitel</small></div><div class="step-section-actions">…</div></div>
```

Zählt ein Skript die Überschrift hoch, gehört der Text in ein eigenes `<span>`, damit das Symbol erhalten bleibt. Einstellungsseiten (`.settings-section-heading`) folgen derselben Typografie ohne Symbol. Das Symbol entspricht dem der Hauptnavigation:

| Bereich | Icon |
|---|---|
| Ansprechpartner | `users` |
| Zugeordnete Mitarbeiter | `user-check` |
| Angebote, Auftragsgrundlage | `file-text` |
| Aufträge | `clipboard-list` |
| Nachträge | `file-plus` |
| Arbeitsstunden | `clock-3` |
| Tagesberichte | `calendar-days` |
| Rapporte | `clipboard-check` |
| Aufmaße | `ruler` |
| Materialanforderungen | `package` |
| Bestellungen | `shopping-cart` |
| Dokumente | `files` |
| Verlauf | `history` |
| Zuordnung/Grunddaten | `clipboard-list` |
| Tätigkeitsbeschreibung | `wrench` |
| Bemerkungen | `info` |
| Fotos und Anhänge | `image-plus` |
| Kaufmännisches, Summen, Zahlungen | `badge-euro` |
| Lieferungen, Lieferant | `truck` |
| Objekte | `building` |

## Suchfelder für Stammdaten

- Listen-Suchfelder: `type="search"`, Platzhalter „<Felder> durchsuchen“, volle Breite auf dem Smartphone.
- Suche mit Vorschlagsliste: `Calight.suggest({ input, list, clear, load, render, choose })`.
  - Daten liefert immer ein berechtigungsgeprüfter Serverendpunkt.
  - Bedienung: Pfeiltasten, Enter, Escape, Leeren-Knopf (×), ab 2 Zeichen, „Keine Treffer.“.
  - Veraltete Antworten werden verworfen.
- Auswahl aus vielen Stammdaten in Dialogen: `Calight.searchableSelect(select)`.
  - Erweitert ein vorhandenes `<select>` um ein Suchfeld mit Vorschlägen. Durchsucht werden nur die bereits vom Server gelieferten, berechtigungsgeprüften Optionen.
  - Der Wert bleibt im `<select>`, Formulardaten und `change`-Ereignisse sind unverändert.
  - Freitext ohne Auswahl ist ungültig.
  - Eingesetzt für die Kundenauswahl (Rapport, Regieauftrag, Angebot) und die Auftragsauswahl (Aufmaß). Tagesberichte wählen zuerst „Auftrag / Kostenstelle“; mit Auftrag erscheint der Kunde als Kontexttext, sonst sind Kunde („Ohne Kunde“) und Projekt optionale Felder. Fehlende Kunden werden in Listen als „–“ angezeigt.
- Kurze, feste Auswahllisten und Listenfilter bleiben `<select>`.

## Formulare

- Beschriftung über dem Feld (`label > .field-label`). Pflichtfelder sind mit „*“ markiert, optionale Felder mit „(optional)“, wo es Missverständnisse vermeidet. Den Stern setzt `calight.js` (`markRequired`) zentral an jede Beschriftung mit `required`-Feld, auch in später geöffneten Dialogen; vorhandene Sterne werden nicht verdoppelt, `data-no-required-marks` schaltet das je Formular ab.
- **Gleichzeitige Bearbeitung:** Bearbeitungsdialoge senden den beim Öffnen gelesenen Stand mit (Stammdaten: `expectedUpdatedAt`, Belege: `version`). Hat inzwischen jemand anderes gespeichert, antwortet der Server mit 409 und einer verständlichen Meldung; der Dialog bleibt mit allen Eingaben offen.
- Höhe `--control-height` (34 px), ab Tablet 40 px. Auf dem Smartphone 16 px Schrift, damit iOS nicht zoomt.
- Deaktivierte und schreibgeschützte Felder sind einheitlich grau hinterlegt.
- Ungespeicherte Änderungen:
  - werden auf Bearbeitungsseiten gekennzeichnet bzw. beim Verlassen abgefragt (`beforeunload`, Dialog-Dirty-Guard);
  - Speichern ist gegen doppeltes Absenden geschützt;
  - Rückmeldungen erscheinen als Toast; Feldfehler und dauerhafte Hinweise im Kontext.

## Listen

`list-view.js` regelt Suche, Filter, Sortierung, Pagination, URL-Zustand und Karten-/Tabellenansicht.

- **Werkzeugleiste der Übersichten (zweistufig, `list-view.js`):** eine Zeile mit Suche, Hauptfilter (Modul wählt per `primaryFilters`, Standard: erster Filter), Knopf „Filter (n)“, Sortierung, Anzahl und Ansicht. Weitere Filter liegen im aufklappbaren Filterbereich; aktive Filter erscheinen darunter als Chips mit × sowie „Alle zurücksetzen“. Filter brauchen ein `aria-label` (dient als Beschriftung im Filterbereich und auf den Chips).
- Geldbeträge und Mengen stehen rechtsbündig.
- **Stammdaten** (Artikel, Positionen, Schlepptexte, Kategorien, Lieferanten) nutzen dieselbe Tabellen-/Kartenansicht je Reiter (`master-data.js`). Bearbeitung im Modal; Stammpositionen mit Kalkulationsbausteinen auf eigener Seite (`/master-data/services/{id}`). Suche und Filter laufen hier bewusst im Browser, weil der Stamm einmal vollständig geladen wird; der gewählte Reiter steht in der URL (`#suppliers`).
- Leere Listen zeigen einen Text statt einer leeren Tabelle.
- **Spaltenbreiten (`.overview-table`, ab RC3):** feste Spalten nach Bedarf einschließlich Sortiersymbol, Kunde/Objekt/Mitarbeiter anteilig, die Bezeichnung erhält den Rest. Nachrangige Spalten tragen `is-optional` und entfallen unter 1500 px. Zellen dürfen zweizeilig sein; ein Tooltip erscheint nur, wenn der Text tatsächlich gekürzt ist.
- Auf dem Smartphone steht die Suche über die volle Breite, Filter stehen zweispaltig.

- **Dokumente:** Die zentrale Seite „Dokumente“ ist nur lesend (keine Upload- oder Löschaktionen). Hochladen geschieht im Bereich „Dokumente“ des Geschäftsobjekts (`templates/partials/document-section.php`, `document-section.js`); kein Ordner- oder Baumlayout.

### Karten der Übersichten (RC-042)

Gemeinsamer Aufbau `.overview-card`: Kopf mit Nummer (ohne Nummer „Noch ohne Nummer“, nie zusätzlich „Entwurf“) und Status rechts; Bezeichnung; Kunde und Objekt gruppiert (gleichlautend nur einmal); nachrangige Angaben; Fuß `.overview-card-foot` mit Datumsangaben, hervorgehobenem Betrag (nur mit Preisrecht) und Aktionen rechts. Ein leerer Fuß entfällt. Weitere Status (Lieferung, Zahlung, Abrechnungsstand) stehen im Fuß, nie ein Status doppelt. Karte und Tabellenzeile zeigen dieselben wesentlichen Angaben.

### Sortierung (RC-041)

Leere Werte (NULL und leere Zeichenkette) stehen in beiden Richtungen am Ende (`Paginator`). Beträge, Mengen und Stunden werden numerisch (`CAST … AS REAL`), Datumsangaben über ISO-Werte sortiert. Spaltenkopf, Sortierauswahl und URL zeigen denselben Zustand; Sortieren erhält Suche und Filter und setzt auf Seite 1 zurück. Die Scrollposition wird beim Zurückkehren aus einer Detailansicht im tatsächlich scrollenden Bereich (`main.content` bzw. Dokument) wiederhergestellt.

## Status und Meldungen

Status-Badges (`.status-badge`) nutzen eine gemeinsame Palette (`--status-*` in `app.css`) und immer eine Textbezeichnung, nie nur Farbe:

| Bedeutung | Beispiele |
|---|---|
| neutral | Entwurf, Offen |
| info | Eingereicht, Abgeschlossen |
| warning | In Bearbeitung, offene Materialanforderung |
| success | Aktiv, Bearbeitet, Erledigt |
| special | Vom Kunden bestätigt |
| muted | Archiviert, Abgelehnt |

### Meldungen

- **Toasts** (`Calight.toast(text, { type, sticky, duration, persistAcrossReload })`): kurze Rückmeldungen unten rechts, unabhängig vom Scrollen, über fixierten Aktionsleisten. Typen `success` (4 s), `info` (5 s), `warning` (8 s), `error` (10 s); `sticky: true` bleibt bis zum Schließen (kritische Fehler, nötige Benutzeraktion). Gleiche Meldungen werden nicht gestapelt, höchstens fünf sichtbar; Hover und Tastaturfokus pausieren das Ausblenden; Live-Regionen `status`/`alert`; `prefers-reduced-motion` ohne Animation.
- **`Calight.notify(element, text, type)`** bleibt die Standardschnittstelle der Module: Erfolg/Information/Fehler werden zu Toasts; in Dialogen und bei `data-notice="inline"` erscheint die Meldung im Element; **Warnungen bleiben im Kontext**.
- **Flash-Meldungen** (`Session::flash`) werden mit `data-flash` gerendert und beim Laden zu Toasts (ohne JavaScript bleiben sie als Hinweis). Nach Neuladen: `persistAcrossReload: true`.
- **Dauerhafte Hinweise** (`.notice`, `.notice-warning`, `.notice-error`) für Schreibschutz, Versionskonflikte, gesperrte Vorgänge und fehlende Voraussetzungen – im Kontext, ohne Randstreifen. Feldfehler direkt am Feld (`.field-error`, `aria-invalid`).
- Hintergrundaktionen und automatisches Speichern erzeugen keine Toasts.

## Dialoge

Nur `CalightModal` bzw. `Calight.createDialog`. Aufbau:
- Titel, Schließen-Knopf (×), Inhalt scrollbar.
- Fußzeile rechts: „Abbrechen“ links von der Primäraktion.
- Escape schließt. Bei ungespeicherten Eingaben wird nachgefragt.
- Kritische Aktionen nutzen `CalightModal.confirm` mit eindeutigem Text.
- Ein kleiner Dialog über einem offenen Dialog (z. B. „Lieferant anlegen“ im Bestelldialog) nutzt `CalightModal.openOver`; der untere Dialog behält seine Eingaben.
- Aktionsmenüs in scrollenden Tabellen öffnen am Bildschirm ausgerichtet (`ui.js`), damit der Tabellencontainer sie nicht abschneidet; beim Scrollen schließen sie.

## Navigation

**Verwaltungsbereiche (Stammdaten, Einstellungen):** gemeinsame vertikale Unternavigation (`partials/admin-nav.php`, `.admin-shell`/`.admin-nav`, ca. 210 px, hell, Gruppenüberschriften in Kapitälchen, aktiver Eintrag mit blauer Randmarkierung). Unter 900 px ersetzt ein einklappbares Menü (`.admin-nav-compact`) die Liste. Keine horizontalen Reiter für Verwaltungsbereiche und keine Brotkrümel auf diesen Seiten; Bereiche derselben Seite schalten über den URL-Hash um (`data-tab`, `data-settings-tab`). Neue Verwaltungsseiten werden nur im Partial ergänzt – mit Recht und Modulprüfung, ohne leere Platzhalter.

**Zugeordnete Mitarbeiter (Auftragsdetail, Übersicht):** kompakte Liste als Kennzeichen mit Entfernen-Symbol und ein Suchfeld (`Calight.searchableSelect`) mit „Zuordnen“; Entfernen mit Bestätigung. Nur mit `orders.write` sichtbar. Mobil erklären leere Auftragslisten und gesperrte Aufträge, dass Aufträge freigegeben oder zugeordnet sein müssen.

**Verwaltungsformulare:** Anlegen/Bearbeiten im globalen Dialog (`Calight.createDialog`, `wide: true` = 760 px) mit `.admin-form`/`.admin-form-grid` (zwei Spalten, mobil eine; lange Felder `.span-all`), Hilfetexte als `.field-hint` direkt unter dem Feld, abgesetzte Abschnitte `.admin-form-section` (z. B. „Status und Sicherheit“, „Benutzerkonto“ mit Auswahlkarten `.radio-cards`), Protokolle einklappbar am Ende. Fußbereich nur Abbrechen und Speichern/Anlegen; Zusatzaktionen wie „Passwort zurücksetzen“ stehen im Formular und öffnen einen gestapelten Dialog (`CalightModal.openOver`), damit Eingaben erhalten bleiben. Listen nutzen die volle Breite (keine dauerhaft eingeblendeten Editoren). Kostensätze und Beträge zeigen zwei Nachkommastellen; Eingabefelder behalten die gespeicherte Genauigkeit.

**Einstellungsformulare (Arbeitserfassung):** Zeilen mit Beschriftung und Hilfetext links, Eingabe mit Einheit (Std., Min., €, %, €/km) in fester rechter Spalte (`.operations-row`), fachliche Untergruppen (z. B. Pausen), mobil untereinander. Änderungen werden gesammelt und wie auf den übrigen Einstellungsseiten über „Speichern“ oben rechts im Seitenkopf (Strg+S) gespeichert; ungespeicherte Änderungen werden angezeigt und beim Verlassen nachgefragt.

**Rollen & Rechte:** einklappbare Gruppen je Fachbereich, auf Desktop Vergleichstabelle der drei Rollen, mobil Liste mit Rollenkennzeichen; technische Rechteschlüssel nur auf Wunsch („Technische Schlüssel anzeigen“). Reine Information, keine Bearbeitung.

Die Sidebar ist nach Arbeitsbereichen gegliedert: **Allgemein** (Übersicht, Kontakte, Projekte, Dokumente; „Kontakte“ ersetzt seit Phase 4.2 „Kunden“, Kunden und Lieferanten sind Reiter bzw. Rollen), **Auftragsabwicklung** (Angebote, Aufträge, Aufmaße), **Arbeitserfassung** (Zeiterfassung, Tagesberichte, Rapporte), **Beschaffung** (Bestellungen), **Verwaltung**.
- Ein Eintrag erscheint nur für implementierte, aktive Module (`ModuleService`, im Template `$moduleEnabled`) und mit Leserecht; eine Gruppe nur mit mindestens einem Eintrag.
- Es gibt keine deaktivierten Platzhalter. **Kaufmännisch** (Abrechnung, Nachkalkulation), Kontakte und Kalender kommen erst mit ihrer Implementierung hinzu.
- Materialbedarf ist ein Reiter unter Bestellungen (`partials/procurement-tabs.php`, „Bestellungen | Materialbedarf“); ohne Bestellrecht führt der Beschaffungseintrag direkt zum Materialbedarf.
- Seiten deaktivierter Module bleiben lesbar und zeigen oben einen Warnhinweis; alle Bearbeitungs-, Erstellungs-, Lösch- und Statusaktionen sind ausgeblendet (`Calight.moduleReadOnly`/`Calight.readOnly`).
- Einstellungen → Module: kompakte vertikale Liste (Icon, Bezeichnung, Beschreibung, Schalter); Basissystem „Immer aktiv“, geplante Module gedämpft „In Planung“; offene Vorgänge erst im Bestätigungsdialog beim Deaktivieren.
- Auftragsdetail: Reiter (`.tabs`, Auswahl im URL-Hash) Übersicht · Leistungen · Ausführung · Material · Aufmaße · Dokumente; Kennzahlen als kompaktes Raster (`.order-kpi-grid`), keine leeren Reiter.
- Die Zeiterfassung steht unter „Arbeitserfassung“ (Woche als Startansicht, Woche und Monat als Kalenderraster mit immer sieben Spalten, kompakte Zeitblöcke statt breiter Tabelle, Summenbegriffe „Nettozeit gesamt / Davon Reisezeit / Übrige Arbeitszeit“, optionale Tagesangaben im Dialog „Reisekosten und Auslagen“ mit den Abschnitten Auswärtstätigkeit und Verpflegung, dienstliche Privat-Pkw-Fahrten (Liste mit „+ Fahrt“) und Auslagen; Beträge nur als „rechnerisch“ gekennzeichnete Referenzwerte vom Server). Die Zeiterfassung ist ein Stundenzettel: Kennzahlen „Arbeitszeit / Davon Reisezeit / Ohne Uhrzeit“ gleichwertig und zurückhaltend, je Buchung eine kompakte Zeile (Uhrzeit bzw. „Ohne Uhrzeit“ · Tätigkeit oder Bericht als Link · Herkunft, Auftrag/Kunde · Stunden rechts · Aktion), Änderungsangaben nur im Bearbeitungsdialog, Plausibilitätshinweise als dezente Zeile. Buchungen zeigen ihre Herkunft als neutrales Textkennzeichen (`time-source`: Rapport, Tagesbericht, Manuell) mit Link zum Bericht; Berichtsdauern sind in der Zeiterfassung nicht editierbar („Uhrzeiten ergänzen“). „Ohne Uhrzeit“ ist neutral; nur bei deaktivierter Betriebseinstellung wird es als unvollständig markiert. Kostenziele werden immer über ein gemeinsames Feld „Auftrag / Kostenstelle“ gewählt (`Calight.costTargetSelect`, Kostenstellen mit dezentem Zusatz „(Kostenstelle)“); keine getrennten Auswahlfelder oder Typumschalter. Freigabe der Zeiterfassung: Tagesstatus als kleines Kennzeichen in Kalenderzellen (⧗ eingereicht, ✓ festgeschrieben, ↺ zur Korrektur geöffnet), Zeitraumstatus als `time-lock-badge`, darunter die kompakte Freigabekarte (Sperrfehler sichtbar, Hinweise eingeklappt, Nachweise mit Revision, Protokoll eingeklappt); gesperrte Tage blenden Bearbeitungsaktionen aus. Prüfhinweise am Kalendertag: Sperrfehler rot mit ✕ (Vorrang), Warnungen orange mit ⚠ und Eckmarkierung der Zelle (Raute; Sperrfehler Punkt), sonst neutral; die Tagesansicht zeigt die konkreten Hinweise, die Gesamtliste unter dem Kalender ist eingeklappt. Abwesenheiten erscheinen mit Bezeichnung und dezenter Hintergrundfarbe (Kalenderzelle, eigene Zeile „keine Arbeitszeit“ in der Tagesansicht). Tagesbericht-Detail: Status (`status-badge is-report-*`) und Aktionen im Kopfbereich wie beim Rapport (Speichern, Einreichen, PDF bzw. PDF-Vorschau, Festschreiben, Zurückgeben, Wieder öffnen, Stornieren, Löschen nur je Status); Berichtsdatum kompakt (200 px), Bezeichnung über die Restbreite, mobil untereinander; Stundenzeilen Mitarbeiter · Datum · Dauer · Tätigkeit · Entfernen, Stunden ohne nachgestellte Nullen. Büroprüfung als Reiter „Freigaben“ in der Zeiterfassung (keine eigene Navigation). Vorschlagslisten (`Calight.searchableSelect`/`suggest`) richten sich in Dialogen und scrollenden Containern am Bildschirm aus und klappen bei Platzmangel nach oben auf.

## Übersicht (Startseite)

Die Startseite (`templates/dashboard/index.php`, Daten aus `DashboardService`) ist bewusst lebendiger als Detailseiten, nutzt aber nur Werkbank-Tokens, vorhandene Komponenten und Icons (`.dash-*` in `app.css`, Reiter und Wochenwechsel in `dashboard.js`). Sie nutzt die volle Inhaltsbreite (`content-wide`).

- **Kopfband** in `--navy` mit dezentem Planraster: Datum als Eyebrow (die KW steht im Tagesblatt und in „Meine Woche“), Begrüßung nach Tageszeit mit Vorname, ein Satz aus höchstens drei echten Vorgangsarten (dringliche zuerst; das Verb entfällt nur bei gleichem Numerus, z. B. „1 Angebot wartet auf Entscheidung, 1 Rapport auf Bearbeitung und 2 Tagesberichte warten auf Festschreibung.“). Schnellaktionen nach Rechten und Modulen im Schema „<Objekt> anlegen“ (Abrechnen · Angebot · Regieauftrag · Zeit erfassen · Tagesbericht · Rapport · Kontakt · Bestellung); die Primäraktion legt der Dienst fest (`primary`), höchstens fünf sind sichtbar, der Rest steht im Menü „Weitere“. „Abrechnen“ nur mit `billing.write` und abrechenbaren Leistungen. Rechts ein „Tagesblatt“ (unter 600 px ausgeblendet). Keine Wiederholung der Seitennavigation, keine Motivationssprüche.
- **Kennzahlen-Leiste** (`.dash-ledger`) überlappt das Kopfband, höchstens sechs Kennzahlen mit Haarlinien statt Kachelraster (mehr als vier: bis 1500 px 3 × 2). Anzahlen und Beträge in einer Wertgröße (26 px, `tabular-nums`), Beschriftung in Satzschreibung, Nebenwert einheitlich als Hinweiszeile; „Jetzt abrechenbar“ in Akzentfarbe. Jede Kennzahl trägt eine Satzdefinition als Tooltip (`definition`) und verlinkt auf eine Liste mit **identischem Filter**: „Angebote in Entscheidung“ → `/offers?status=awaiting&type=offer`, „Aktive Aufträge“ (Status Offen oder In Bearbeitung) → `/orders?status=active`, „Abschluss ausstehend“ (operativ abgeschlossen, kaufmännisch offen) → `/billings?state=completed_open` (ohne Modul „Abrechnung“ dieselbe Definition aus der Auftragsliste: `/orders?status=completed&billing=open`), „Jetzt abrechenbar“ → `/billings?state=billable`, „Vorbereitet“ (noch keine Rechnung erfasst) → `/billings?state=prepared`, „Offene Bestellungen“ → `/purchase-orders?status=ordered&delivery=open`. „Kaufmännisch abschließen“ steht nur im Handlungsbedarf. Beträge nur mit `commercial.read`, immer netto, über den zentralen Formatierer `DashboardService::money` (rundet auf Cent).
- **Handlungsbedarf**: je Art höchstens ein Eintrag (Gruppe). Ein einzelner Vorgang nennt Nummer, Bezeichnung, Kunde bzw. Lieferant und Datum und verlinkt direkt; mehrere nennen Anzahl, betroffene Kunden/Lieferanten („A, B und 2 weitere“) und verlinken auf die gefilterte Liste. Prüfhinweise der Zeiterfassung werden je Art zusammengefasst („3 Tage ohne Arbeitszeiterfassung · KW 51“, darunter „Montag, Dienstag und Donnerstag“). Stufen `critical` (überschrittene Liefertermine, zur Korrektur geöffnete Arbeitszeit), `warning` (Freigaben, Abrechnung, Bearbeitung, sperrende Zeitfehler), `info` (eigene Entwürfe, Angebote/Nachträge in Entscheidung, Bestellentwürfe). Die Zahl am Bereich ist die Anzahl der Gruppen; rot nur bei kritischen, gelb bei wichtigen, sonst neutral. Fünf Einträge sichtbar, der Rest unter „n weitere Hinweise“. Kaufmännische Gruppen (Phase 5.8.2) kommen aus der Abrechnungsübersicht und verlinken auf deren Ansichten bzw. direkt auf den Auftragsreiter „Abrechnung“. Leer: grüner Haken „Alles im Griff“; neue Installation ohne Geschäftsdaten: Einstieg „Willkommen bei Calight“ mit ersten Schritten, ohne Kennzahlenleiste. Keine Aufgabenverwaltung.
- **Offene Vorgänge** als Pill-Reiter mit Anzahl; „Alle“ ist Standard (modulübergreifend nach letzter Änderung, höchstens acht Zeilen, darunter Links zu jeder vollständigen Liste ohne erneute Zähler), danach je Modul höchstens sechs Zeilen und „Alle n anzeigen“. Die Vorgangsart steht nur in „Alle“. Operativ abgeschlossene Aufträge erscheinen nicht hier, sondern in „Abschluss ausstehend“ und im Handlungsbedarf. Leere Gruppen und deaktivierte Module erscheinen nicht.
- **Meine Woche**: Kopf mit KW und Datumsbereich, Wochenwechsel (‹ ›, „Aktuelle Woche“) über `/dashboard?week=JJJJ-MM-TT` – per Skript wird nur der Bereich ausgetauscht, ohne Skript ganz normal geladen. Stunden im Format der Zeiterfassung („7:30 h“), Reisezeit nur, wenn vorhanden, Balken je Tag in CSS (heute navy, künftige Tage gestrichelt), jeder Tag führt zur Tagesansicht der Zeiterfassung. Ohne Buchungen statt leerer Diagrammfläche eine kompakte Tagesleiste (Abwesenheiten benannt). Keine Soll-Stunden oder Fortschrittswerte.
- **Zuletzt geändert**: höchstens sieben Angebote, Aufträge, Abrechnungen und Objekte nach Änderungszeit (kein persönliches Bearbeitungsprotokoll).
- Layout: zwei Spalten ab 1180 px Breite, darunter einspaltig; Kennzahlen unter 900 px zweispaltig; auf dem Smartphone wird die Aktion je Hinweis zum runden Pfeil rechts.

## Begriffe und Formate (Glossar, verbindlich ab Phase 5.9.2)

Ein Begriff je Objekt, Zustand und Handlung. Neue Texte verwenden ausschließlich die linke Spalte; abweichende ältere Bezeichnungen werden bei Berührung angeglichen.

| Begriff | Bedeutung | Nicht verwenden |
| --- | --- | --- |
| **Materialbedarf** | Bereich und Liste (`/material-requests`), Kennzahl „Materialbedarf offen“ | – |
| **Materialanforderung** | ein einzelner Eintrag im Materialbedarf („Materialanforderung bearbeiten“) | Materialbestellung (das ist eine Bestellung) |
| **Arbeitserfassung** | Modul bzw. Navigationsgruppe aus Zeiterfassung, Tagesberichten und Rapporten | – |
| **Zeiterfassung** | Erfassen und Prüfen von Arbeitszeiten, Abwesenheiten und Reisen | Arbeitszeiterfassung (nur im Fließtext zulässig) |
| **Arbeitszeit** | gebuchte Nettozeit; Dauer im Format „7:30 h“ | Stunden (nur in Mengen, z. B. „2,5 h“ in Rapporten) |
| **Einreichen** | Mitarbeiter übergibt einen Zeitraum, Tagesbericht oder Rapport ans Büro | Abschicken, Freigabe anfordern |
| **Festschreiben** / **Festschreibung** | Büro macht Arbeitszeit bzw. Tagesbericht verbindlich (Knopf „Festschreiben“) | Freigeben für Arbeitszeit |
| **Freigabe** | nur für Auftragssichtbarkeit (Auftrag für Monteure freigegeben) und Abrechnungskorrekturen | – |
| **Rollen** | Administrator, Büro, Monteur (feste Rollen); Seite „Rollen und Berechtigungen“ | Rollen & Rechte, Benutzergruppe |
| **Berechtigung** | einzelnes Recht einer Rolle (z. B. `orders.write`) | Recht (im UI) |
| **Abschluss ausstehend** | operativ abgeschlossen, kaufmännisch offen | Abrechnung offen |
| **Noch abrechenbar** (bis 1.0.0-rc.1 „Jetzt abrechenbar“) | erbrachte, noch nicht abgerechnete Leistungen | offen zur Abrechnung |
| **Vorbereitet** | Abrechnung vorbereitet, noch keine Rechnung erfasst | – |
| **Kaufmännisch abschließen** | Handlung im Handlungsbedarf und am Auftrag | abrechnen (für den Abschluss) |
| **netto** / **brutto** | kleingeschrieben hinter Beträgen („1.234,50 € netto“); als Spaltenkopf „Netto“/„Brutto“ | Netto im Fließtext |

**Formate** (JavaScript: `Calight.format`, PHP: `PdfNumberFormatter` bzw. `DashboardService::money`; keine eigenen Formatierer in Modulen):

| Art | Format | Funktion |
| --- | --- | --- |
| Geld | „1.234,50 €“, kaufmännisch auf Cent gerundet, negativ mit „−“ | `format.money` |
| Menge | ohne überflüssige Nullen, höchstens drei Stellen, Einheit mit festem Leerzeichen: „12,5 m“ | `format.quantity` |
| Datum | „10.11.2026“; in Listen platzsparend „10.11.“ nur innerhalb des laufenden Jahres | `format.date` |
| Uhrzeit | „07:30“ (24 h, ohne „Uhr“ in Tabellen) | – |
| Dauer | Stunden:Minuten mit „h“: „7:30 h“ | `format.duration` (Minuten) |
| Stunden als Menge | dezimal: „2,5 h“ (Rapporte, Tagesberichte) | `format.hours` |
| Prozent | „19 %“, „12,5 %“ | `format.percent` |
| Anzahl | Einzahl/Mehrzahl passend: „1 Auftrag“, „2 Aufträge“ | `format.count` |

Beträge und Mengen stehen in Tabellen rechtsbündig mit `tabular-nums`; Summen und Kennzahlen nennen „netto“, wenn nicht ausdrücklich brutto.

## Responsive und Barrierearmut

- Sichtprüfung bei 1920, 1440, 1280, 768 und 390 px.
  - **Hinweis:** Headless-Chromium rendert mindestens 500 px breit. Für echte 390 px die Seite in einem 390 px breiten `iframe` aufnehmen.
- Keine horizontale Überbreite. Tabellen scrollen in ihrem eigenen Container.
- Touch-Ziele ab Tablet mindestens 40 px; unter `pointer: coarse` gilt das auch für `.button-small` und `.icon-button`.
- Sichtbare Fokusmarkierung (`--focus-ring`).
- Keine Funktion nur per Hover.
- Aktionsmenüs:
  - öffnen in Richtung Bildschirmmitte und bleiben im Bildschirm;
  - werden bei wenig Höhe scrollbar;
  - lassen sich mit Pfeiltasten und Escape bedienen;
  - melden `aria-expanded`.

## Mobiles Frontend (`/mobile/`)

Eigenständige Oberfläche für Monteure (`templates/layout/mobile.php`, `templates/mobile/*`, `assets/mobile.css`, `assets/mobile.js`). Sie baut auf `app.css` auf (Variablen, Buttons, Statusbadges, Kontextmenü, Hinweise) und führt keine zweite Komponentensammlung ein.

- **Aufbau:** kompakter Kopf (Calight, Benutzermenü als `details.context-menu`), Inhalt mit normalem Dokument-Scrolling, feste Navigation unten mit höchstens vier Einträgen (Start · Aufträge · Zeiten · Mehr). Keine Seitenleiste. Einträge nur für aktive Module und vorhandene Rechte.
- **Darstellung:** Karten (`.mobile-card`) und kompakte Listen (`.mobile-list`, ganze Zeile als Link, Status rechts). Keine Tabellen, keine horizontale Überbreite. Lange Texte brechen um (`overflow-wrap: anywhere`).
- **Bedienung:** Touch-Ziele mindestens 44 px (`--mobile-touch`), Eingabefelder mit 16 px Schrift (kein Zoom unter iOS), Suche als normales GET-Formular. Telefonnummern als `tel:`, E-Mail als `mailto:`, Adressen mit ausdrücklichem Link „In Karte öffnen“ (öffnet einen externen Kartendienst nur auf Antippen).
- **Ränder:** `viewport-fit=cover` und `env(safe-area-inset-*)` für Kopf, Inhalt und Navigation; bei geöffneter Bildschirmtastatur wird die untere Navigation ausgeblendet (`mobile-keyboard-open`).
- **Breiten:** Inhalt maximal 760 px, Tablet/Desktop mit dreispaltigen Schnellzugriffen; dieselbe Struktur auf allen Geräten.
- **Kaufmännische Werte:** Mobile Seiten zeigen keine Preise, Summen, Kosten oder Kalkulationsdaten – auch nicht für Büro und Administratoren. Persönliche Beträge der Zeiterfassung (rechnerische Verpflegungspauschale, Kilometerbetrag, eigene Auslagen) sind keine kaufmännischen Auftragswerte und werden angezeigt.
- **Monteure in der Büroansicht:** Ohne `commercial.read` blenden Auftragsdetail (Summen), Auftragsliste (Summe) und Aufmaße (EP, Betrag, Summen, PDF) die Beträge aus; die Oberfläche bleibt ohne leere Spalten bedienbar.
- **Keine Attrappen:** Noch nicht umgesetzte mobile Funktionen erscheinen nicht als Schaltflächen. Vorübergehend führen Einstiege zu den vorhandenen responsiven Seiten (z. B. `/daily-reports?create_for=<auftrag>`); „Mehr“ weist darauf hin.
- **Verbindung:** Ohne Verbindung erscheint oben ein Warnhinweis; Seitenaufrufe ohne Verbindung beantwortet der Service Worker mit einer Hinweisseite. Es wird nichts zwischengespeichert.
- **Zeiterfassung mobil:** Umschalter Tag · Woche · Monat (`.mobile-segmented`), Vor/Zurück und „Zu heute“. Woche als vertikale Liste der sieben Tage, Monat als Raster mit sieben schmalen Spalten (kein horizontales Scrollen); Tagesstatus mit denselben Zeichen wie die Büroansicht (⧗ eingereicht, ✓ festgeschrieben, ↺ geöffnet), Sperrfehler rot ✕, Warnungen orange ⚠, Abwesenheiten mit Hintergrundfarbe.
- **Formulare mobil:** als Vollbild-Blatt (`.mobile-sheet`) über der Navigation mit Kopf (Zurück/Titel), einer Spalte großer Felder (`.mobile-field`, Zeitfelder paarweise), festen Aktionen unten (Löschen · Abbrechen · Speichern). Zurück-Taste und Abbrechen fragen bei ungespeicherten Eingaben nach (`CalightModal.confirm`), ebenso das Verlassen der Seite. Nach dem Speichern zurück zur Tagesansicht mit kurzer Erfolgsmeldung. Belege per „Foto aufnehmen“ (`capture="environment"`) oder „Datei wählen“.
- **Tagesberichte und Rapporte mobil:** Übersicht als Karten mit Status-Chips (Suche als GET-Formular, „Neu“ oben rechts); Bearbeitung im gemeinsamen Editor der Büroansicht im mobilen Layout: Abschnitte als Karten, Felder einspaltig in voller Breite, Stunden- und Materialpositionen als Karten mit Löschen unten rechts, Aktionen als große, umbrechende Schaltflächen oben. Neue Links in gemeinsamen Skripten immer über `Calight.paths` erzeugen, nie fest auf `/daily-reports` o. Ä.
- **Oberflächenwechsel:** Büro/Administratoren über „Mobile Ansicht“ in der Kopfleiste der Büroansicht bzw. „Zur Büroansicht“ im mobilen Benutzermenü; die Auswahl wird gespeichert.

## Bekannte offene Punkte

- **Projektauswahl** (Angebot, Regieauftrag) bleibt ein `<select>`, weil ihre Optionen je nach Kunde dynamisch ein- und ausgeblendet werden. Das Zusammenspiel mit `searchableSelect` müsste dafür erweitert werden.
- **Auftragsauswahl im Rapport-Dialog** bleibt ein `<select>`. Sie ist auf die Aufträge des gewählten Kunden beschränkt und daher kurz.
- **Artikelauswahl** im Angebotseditor und in den Stammdaten-Bausteinen nutzt `<datalist>` mit clientseitig geladenen Stammdaten. Eine Umstellung auf `Calight.suggest` braucht eigene Suchendpunkte und war nicht Teil des UI-Durchgangs.
- **Übersicht (Dashboard):** persönliches Dashboard (siehe „Übersicht (Startseite)“). Abgelaufene oder in 7 Tagen ablaufende Angebote erscheinen als „Angebot(e) nachfassen“; ein persönliches Bearbeitungsprotokoll gibt es nicht, daher „Zuletzt geändert“. Freigaben der Zeiterfassung werden nur gezählt (ohne Mitarbeiternamen).
- **Angebotseditor:** Er ist ein bewusstes Speziallayout. Die dichte Positionstabelle konnte ohne PHP-Laufzeit nicht mit echten Daten geprüft werden.
- **Mobiles Frontend:** Die Sichtprüfung von Startseite und Auftragsdetail lief nur über statische Nachbauten bei 390 und 1000 px; Verhalten auf echten Geräten (Safe Areas, Tastatur, Installation als App) ist noch manuell zu prüfen.
- **Sichtprüfung:** Ohne PHP lief sie nur über statische Nachbauten der Vorlagen mit Testdaten. Serverseitig gerenderte Inhalte (Auftragsdetail, Dashboard, Angebotskopf) zeigen dabei alle Zweige zugleich bzw. keine echten Werte.

## Abrechnungsdialoge und Positionseditoren (Phase 5.5.2.1)

- **Modalgrößen:** `CalightModal.open({ size })` mit `sm` (460 px), `md` (Standard), `lg` (760 px, bisher `wide`) und `xl` (1280 px, für Leistungsauswahl). Nur der Inhaltsbereich scrollt; auf dem Desktop gibt es keinen horizontalen Scroll. Eine kurze Kontextzeile („AU… · Kunde“) steht über `context` neben dem Titel.
- **Bestätigungen:** Wenige Kernwerte, ein kurzer Satz zur Wirkung, Details in „Weitere Informationen“ (`details`), Warnungen immer sichtbar.
- **Kompakte Positionseditoren:** Spalten Pos. | Leistung | Menge | Einh. | EP | Gesamt netto | Aktionen. Gruppiert nach Grundlage und Titeln mit Titelsummen rechts und ein-/ausklappbaren Titeln. Geschützte Werte (Einheit, Preis) erscheinen als Text, Herkunft per Aufklapppfeil. Die Summe betrifft immer den ganzen Entwurf, auch bei Suche oder eingeklappten Titeln.
- **Abrechnungsdaten** (Belegart, Bezeichnung, Zeitraum, Empfänger) stehen im Kopf und sind von den Positionen getrennt.
- **Auto-Höhe:** `textarea[data-autogrow]` (optional `data-autogrow-max`) ist einzeilig und wächst mit dem Inhalt. Berechnet wird über `Calight.autosize(root)` nach dem Rendern, bei Eingabe, Größenänderung und beim Aufklappen. Nicht im Angebotseditor verwenden.
- **Mengen:** `Calight.format.quantity(value, unit)` ohne nachgestellte Nullen, mit deutschem Dezimalkomma. Geldbeträge haben immer zwei Nachkommastellen. Eingabefelder behalten den eingegebenen Wert.
- **Tabellen:** Zahlen rechtsbündig mit `tabular-nums`; Datum und Beträge ohne Umbruch; Spaltenbreiten über `colgroup`; Aktionen in der letzten Spalte.
- **Bestehende Entwürfe:** Vor dem Anlegen prüfen, ob die Auswahl schon in einem Entwurf steht. Dann „Entwurf öffnen“ oder „In diesen Entwurf übernehmen“ anbieten, nie stillschweigend doppeln. Absendeknöpfe sind während der Anfrage gesperrt.

### Ergänzungen Phase 5.5.2.2
- **Leistungsauswahl:** Es gibt eine Komponente für Reiter und Dialog (`CalightServices.mount`). Der Dialog nutzt die Größe `fit`, hat einen einzigen Scrollbereich und auf dem Desktop keine horizontale Scrollleiste.
- **Mengen:** API-Werte werden nur mit `CalightServicesModel.apiUnits` gelesen, Benutzereingaben nur mit `inputUnits`. Ein Format darf nie mit dem Parser des anderen gelesen werden.
- **Trennlinien:** Kopf und folgende Liste ergeben genau eine Linie; zugeklappte Bereiche haben keine Unterkante. Das ist zentral in `app.css` geregelt; einzelne Masken brauchen keine eigenen Korrekturen.
- **Bereichsköpfe:** Links stehen Symbol, Titel, Anzahl und Hinweis, rechts `.section-actions` mit Aktionen. Aktionen in einem aufklappbaren Kopf klappen ihn nicht um.
- **Zuordnungen** (Ansprechpartner, Mitarbeiter): Kopf „Titel (n)“ mit „Zuordnen“, Liste mit Entfernen-Aktion und Auswahl im Dialog mit Suche. Bereits Zugeordnete werden nicht angeboten.
- **Geschäftspartnerfeld:** „Anlegen“ und „Vorhandenen Kontakt zuordnen“ stehen als „+“-Menü direkt neben dem Feld.

## Bedienelemente, Felder und Bereiche (verbindlich ab Phase 5.5.2.3)
Alle Werte stehen als Design-Tokens in `app.css` (`--button-*`, `--control-height`, `--action-gap`, `--chevron-url`). Module setzen **keine** eigenen Höhen, Innenabstände oder Schriftgrößen für Buttons und Felder.

| | Standard | Kompakt |
|---|---|---|
| Einsatz | Seiten- und Abschnittsköpfe, Formulare, Such-, Filter- und Werkzeugleisten, Modal-Fuß | nur Aktionen in Tabellenzeilen und Listeneinträgen |
| Klassen | `.button`, `.button-light`, `.button-danger-light`, `.button-small` außerhalb von Zeilen | `.table-action`, `.button-compact`, `.button`/`.button-small` innerhalb `td`/`li`/Listenzeilen |
| Höhe | 34 px | 28 px |
| Schrift | 14 px, Stärke 600 | 13 px, Stärke 600 |
| Icon | 16 px | 14 px |
| Innenabstand horizontal | 12 px | 9 px |
| Abstand Icon/Text | 6 px | 5 px |
| Eckenradius | 4 px | 4 px |
| Icon-Button | 34 × 34 | 28 × 28 |

**Für alle Buttons gilt:**
- Primär- und Sekundärbuttons haben dieselben Maße und einen 1-px-Rahmen; der Rahmen der Primärbuttons ist transparent.
- `line-height: 1` und kein Zeilenumbruch.
- Abstand zwischen Buttons einer Gruppe: 6 px.
- Destruktive Hauptaktionen (`.button-danger-light` in `.order-detail-actions`) stehen mit 12 px Abstand abgesetzt.
- Breiten richten sich nach dem Inhalt; für gleichartige Abschnittsaktionen ist eine gemeinsame Mindestbreite zulässig.
- Auf Touch-Geräten vergrößert ein Pseudo-Element die Trefferfläche von Icon- und Zeilenbuttons.

**Felder:**
- Eingabefelder und Selects sind 34 px hoch, in Tabellenzeilen 30 px.
- Ausnahme sind die Mengenfelder der Leistungsauswahl und des Abrechnungseditors mit 34 px.
- Textareas behalten die dynamische Höhe (`data-autogrow`).
- Buttons neben Feldern sind exakt gleich hoch; geprüft wird das über berechnete Maße.

**Bereiche:**
- Boxen haben 16 px Abstand und 16 px Innenabstand.
- Im Kopf stehen links Symbol, Titel, Anzahl und Hinweis, rechts `.section-actions` in Standardgröße und gegebenenfalls das Aufklappsymbol.
- Das Aufklappsymbol ist ein Chevron aus dem Iconsystem (`chevron-right`), geschlossen nach rechts und geöffnet nach unten (Drehung um 90°), mit 28 px Bedienfläche. Dreieckszeichen werden nicht mehr verwendet.

**Aktionsmenüs:**
- Alle Menüs verwenden `details.context-menu` mit `.context-menu-panel`: 14 px, Stärke 500, Zeilen 34 px hoch, Icons 16 px, ein gemeinsamer Schatten.
- Escape, Pfeiltasten und Schutz vor abgeschnittenen Menüs regelt `ui.js` zentral.
- „Weitere Aktionen“ ist kaufmännischen Sonderfunktionen vorbehalten, „Auswahloptionen“ den Auswahlhilfen der Leistungsauswahl.

**Abrechnungsstand:**
- Für Aufmaße und Rapporte gibt es eine gemeinsame Darstellung (`CalightServicesModel.billingStage` bzw. `App\Domain\Billing\BillingStage`):

  | Farbe | Stand |
  |---|---|
  | grau | Noch nicht abrechenbar |
  | blau | Abrechenbar |
  | violett | Teilweise vorbereitet / Vorbereitet |
  | orange | Teilweise abgerechnet |
  | grün | Abgerechnet |

- Der operative Status (abgeschlossen, bewertet) bleibt ein eigenes Badge.
- Entwürfe sind nur ein Hinweis („In Entwurf enthalten“).

**Listen:**
- Listen im Auftrag nutzen `.order-grid-row` mit festem Raster: Nummer/Bezeichnung · Status · Abrechnungsstand · Netto (rechtsbündig) · Datum · Aktionen.
- In globalen Listen (`.overview-table`) ist die Bezeichnung die flexible Spalte; Kunde mindestens 200 px; Datums-, Status- und Betragsspalten bieten Platz für das Sortiersymbol.

**Zahlen:**
- Beträge verwenden tabellarische Ziffern und stehen mit geschütztem Leerzeichen vor „€“.
- Darstellungsfunktionen verändern nie interne Mengen: API-Format und deutsche Eingabe bleiben getrennt (siehe Abschnitt 20.1 im Konzept).

### Köpfe mit Aktionen auf schmalen Bildschirmen

- Seiten- und Abschnittsköpfe (`.page-heading`, `.section-heading`, `.step-section-heading`, `.settings-section-heading`, aufklappbare `summary.section-heading`) halten ihre Aktionen bis 800 px Breite rechts oben auf der Linie der Überschrift; Beschreibung und Kennzahlen stehen darunter.
- Buttons in diesen Köpfen zeigen dort nur ihr Icon. Jeder Kopf-Button braucht deshalb ein `data-icon` (Lucide, unter `public/assets/icons/lucide/`); `ui.js` setzt den Buttontext als Tooltip, der Text bleibt für Screenreader im DOM.
- Köpfe mit Eingabefeldern (Suche, Filter) dürfen umbrechen.
