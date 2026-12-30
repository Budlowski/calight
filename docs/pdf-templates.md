# PDF-Dokumentvorlagen

Firmendaten und Dokumenttexte werden zentral unter **Einstellungen** gespeichert und nicht in Angebotsentwürfe kopiert. Vorschau und Download verwenden denselben PDF-Renderer und können den aktuellen, noch ungespeicherten Editorzustand verarbeiten.

Die Standardvorlage verarbeitet ausschließlich kundenrelevante Angaben: Gliederung, Texte, Mengen, Einheiten sowie Verkaufs- und Gesamtpreise. Einkaufspreise, interne Kostensätze, Zuschläge und Deckungsbeiträge werden nicht ausgegeben.

Normale, Bedarfs- und Alternativtitel werden mit ihrer jeweiligen Titelart ausgegeben. Ausgeschlossene Titel und ihre Inhalte bleiben vollständig sichtbar und erhalten eigene Titelsummen, tragen jedoch nicht zur regulären Angebots- oder übergeordneten Normalsumme bei. Frei platzierbare Textpositionen erscheinen ohne Positionsnummer und Preis exakt an ihrer Stelle in der Gliederung.

Ein einer Angebotsposition zugeordneter Schlepptext wird als unabhängiger Snapshot unmittelbar unter dem individuellen Positionslangtext dezent ausgegeben. Kürzel, zusätzliche Überschrift, Mengen- oder Preisfelder erscheinen dabei nicht.

Konfigurierbar sind Akzentfarbe, Logo, Schriftart, Schriftgröße, Projektinformationen, Kopf-, Fuß- und leere Titelzeilen sowie die Standardvorlage je Dokumentart (siehe unten). Positionen, Ränder und Logorahmen legt die Vorlage fest. Leere Titel sind standardmäßig ausgeblendet. Bedarfs- und Alternativpositionen werden sichtbar mit `[Bedarf]` beziehungsweise `[Alternative]` gekennzeichnet, bepreist und ausdrücklich von den regulären Summen ausgenommen.

Die standardmäßig aktive Abschlussseite listet ab zwei Zeilen die summenbildenden Haupttitel mit ihren Nettosummen auf. Positionen außerhalb eines Titels werden in einer eigenen Zeile zusammengefasst. Die Titelübersicht kann in den Dokumenteinstellungen deaktiviert werden. Netto-, Steuer- und Gesamtbetrag bleiben als untrennbarer Summenblock auf derselben Seite; Angebotsbedingungen werden ebenfalls möglichst als zusammenhängender Block umbrochen.

Einleitung, Schlusstext, Zahlungsbedingungen, zusätzliche Hinweise und Angebotsgültigkeit besitzen globale Standardwerte. Im Angebotseditor können diese Angaben je Entwurf überschrieben werden. Die individuellen Werte liegen im Angebots-JSON und werden deshalb bereits in der Vorschau des ungespeicherten Editorzustands berücksichtigt. Das Anpassen dieser Angaben vergibt keine Angebotsnummer.

Der Dateiname von PDF-Downloads ist über eine globale Vorlage konfigurierbar. Standard ist `{JJJJ}-{MM}-{TT}_{DOKUMENTTYP}_{DOKUMENTNUMMER}`. Unterstützt werden `{JJJJ}`, `{MM}`, `{TT}`, `{DOKUMENTTYP}` und `{DOKUMENTNUMMER}`. Ein Angebotsentwurf ohne vergebene Geschäftsnummer verwendet `Entwurf` als Dokumentnummer und verbraucht dadurch weiterhin keine Angebotsnummer.

Die Steuerberechnung liegt außerhalb des PDF-Renderers. Die Dokumentlogik liefert Netto-, Steuer- und Bruttobetrag für die gewählte Behandlung `standard` oder `exempt`; dadurch bleibt der Renderer frei von fest hinterlegten Steuersätzen.

Ein angebotsweiter Rabatt oder Aufschlag wird im Summenblock zwischen regulärer Netto-Zwischensumme und angepasster Angebotsnettosumme ausgewiesen. Erst die angepasste Nettosumme bildet die Grundlage der Umsatzsteuer.


## Gemeinsame Vorlagen „Klassisch“ und „Kompakt“ (Phase 5.7.1)

Alle kundenrelevanten PDF-Dokumente entstehen über die gemeinsame Layout-Engine `LetterheadPdf` auf Basis des eigenen, abhängigkeitsfreien Renderers `SimplePdf` (WinAnsi). Calight verwendet **kein mPDF**; die Anforderung „bestehende mPDF-Integration“ trifft auf den Code nicht zu. Textbreiten werden exakt über die Metriken der verwendeten Schrift berechnet (`NotoSansMetrics`, `HelveticaMetrics`); dadurch sind Rechtsbündigkeit und Umbruch genau. Zwischen Zahl und `€`/`%` steht ein geschütztes Leerzeichen, damit Beträge nie getrennt werden.

### Schrift, Typografie und Logo (5.7.1.1)

- **Schrift:** Standard ist **Noto Sans** (SIL Open Font License 1.1), eingebettet als Teilmenge im WinAnsi-Zeichenvorrat (Regular und Bold je etwa 17 KB, Flate-komprimiert; Herkunft: `app/resources/fonts/README.md`). Text bleibt durchsuchbar und kopierbar; es gibt keine externen Schriftdienste. Alternativ ist **Helvetica** wählbar (PDF-Standardschrift ohne Einbettung; die Darstellung übernimmt der Betrachter). Fehlen die Schriftdateien, wird Helvetica verwendet.
- **Schriftgrößen** (Standard „9 pt“): Positionen, Mengen und Preise 9 pt, Tabellenköpfe 8,25 pt, Fließtext 10 pt, Abschnittsüberschriften 11,5 pt, Beschriftungen im Informationsblock 8 pt, Fußzeile 7,5 pt. Wählbar sind 9, 9,5, 10 und 10,5 pt; alle Größen wachsen mit. Frühere Werte unter 9 pt werden auf 9 pt angehoben. Die Anschrift im Fenster bleibt unabhängig davon bei 10 pt (bei vielen Zeilen 9 bzw. 8 pt).
- **Kontrast:** Graue Beschriftungen sind dunkler als zuvor (etwa 6:1 bzw. 4,5:1 gegenüber Weiß).
- **Logo:** PNG wird verlustfrei mit Transparenz übernommen (RGB-Bild mit Alphamaske; erfordert GD, im Container vorhanden), JPEG unverändert. Beim Hochladen werden Logos auf höchstens 1600 × 640 Pixel verkleinert. Bereits gespeicherte Logos sind JPEG auf weißem Grund und bleiben so, bis ein neues Logo hochgeladen wird.
- **Fußzeile:** Spaltenbreiten richten sich nach dem Inhalt; lange IBAN, Banknamen oder Registereinträge bleiben vollständig. Passt sie nicht in eine Zeile, entstehen vier Spalten mit Mindestbreite für unteilbare Angaben (Telefon, E-Mail, IBAN in Vierergruppen, Bankverbindung), sonst ein 2×2-Raster; ihre Höhe bestimmt den Satzspiegel. Es wird nie gekürzt (ab RC3).
- **Seitenumbruch:** Ein Summenblock steht nie allein auf einer Folgeseite; die letzte Position (und eine folgende Titelsumme) wandert mit. Im Angebot entfällt die Titelübersicht bei nur einem Titel, weil sie der Angebotssumme entspräche und eine eigene Seite kosten würde.

### Seitenumbruch und Positionsdarstellung (5.7.1.2)

- **Kurze Titel bleiben zusammen:** Passt ein Titel mit allen Positionen und seiner Titelsumme auf höchstens 45 % einer Seite, beginnt er vollständig auf der nächsten Seite, statt getrennt zu werden. Längere Titel brechen weiterhin zeilen- bzw. positionsweise um; die Überschrift bleibt mindestens mit der ersten Position zusammen. Das gilt im Angebot (Titelzeilen) und in allen Tabellen der gemeinsamen Engine (Titelzeilen der Aufmaße, Abschnitte mit kurzer Tabelle).
- **Keine einzelne Position auf der Folgeseite:** Die vorletzte Position eines Titels wandert mit der letzten Position und der Titelsumme, sofern das wenig Platz kostet. Titelsummen bleiben immer bei ihrer letzten Position, der Summenblock nie allein.
- **Kurz- und Langtext:** Der Kurztext steht fett in Grundschrift, der Langtext regulär 0,5 pt kleiner in gedämpftem Grau mit 2,5 pt Abstand darunter. Beträge bleiben regulär (außer Positionssumme im Angebot).
- **Titelübersicht:** Im Angebot unverändert als Abschlussseite, sofern in den Einstellungen aktiv und mindestens zwei Zeilen vorhanden sind. Die Musterangebote folgen dieser Regel.
- **Grußformel:** Endet der Schlusstext mit einer Grußformel („Mit freundlichen Grüßen“, „Beste Grüße“, „Gruß“ …), folgt der Firmenname als Unterzeichner. Steht der Firmenname bereits im Schlusstext, wird nichts ergänzt; es wird nie eine Grußformel hinzugefügt. Ein Ersteller bzw. Ansprechpartner des Unternehmens ist im Angebot nicht hinterlegt und erscheint daher nicht.

### Abschließender Feinschliff 5.7.1

- **Einstellungen → Dokumentlayout** ist in sechs Karten gegliedert: Logo und Akzentfarbe, Typografie (Schriftart und Schriftgröße nebeneinander), PDF-Vorlagen je Dokumentart, Dokumentinhalt, PDF-Vorschau, Dateiname und Fußtext. Auf schmalen Bildschirmen stehen die Karten untereinander.
- **Musterangebote** werden mit dem echten Angebotsrenderer erzeugt (`OfferPdfService::preview()`, gemeinsamer Ablauf mit `render()`). Dafür werden die gespeicherten Angebotsbedingungen verwendet: Einleitung, Schlusstext, Zahlungsbedingungen, zusätzliche Bedingungen, Gültigkeit und die aktiven Dokumentoptionen. Empfänger, Objekt und Positionen sind erfunden. Das Wasserzeichen lautet „MUSTER“. Nichts wird gespeichert oder archiviert.
- **Umbruchschätzung**: Für das Zusammenhalten von Titelgruppen (`LetterheadPdf::rowAdvance()`, `tableKeep()`) werden jetzt die tatsächlichen Zeilenvorschübe verwendet, ohne den Puffer für die letzte Zeile. Die Regeln selbst sind unverändert. Titelgruppen werden dadurch seltener unnötig auf die nächste Seite geschoben.

### Frühere Seitenlayout-Einstellungen

Logorahmen und -position, Seitenränder, Anschriftenmodus und die Auswahl „Vorlage“ sind seit den gemeinsamen Vorlagen wirkungslos (Geometrie und Ränder legt die Vorlage fest, in „Klassisch“ normativ). Sie erscheinen nicht mehr in der Oberfläche und werden beim nächsten Speichern der Einstellungen aus den gespeicherten Werten entfernt (`DocumentSettingsService::OBSOLETE`). Eine Migration ist dafür nicht nötig; bis zum nächsten Speichern liegen die alten Werte ungenutzt vor. Auch die interne Kalkulation verwendet jetzt einen festen Satzspiegel und Logorahmen.

Ein visueller Vorlageneditor ist bewusst nicht vorgesehen.

### Unterschiede

| | Klassisch | Kompakt |
|---|---|---|
| Zweck | Geschäftsbrief, Fensterumschlag DIN lang | digitaler Versand, Nachweise, Anlagen |
| Ränder links/rechts | 25 / 20 mm | 18 / 18 mm |
| Kopf | Logo bzw. Firmenname rechts oben (Rahmen 80 × 27 mm) | kleiner Kopf links (52 × 14 mm), Dokumentart rechts |
| Empfänger | Anschriftfeld DIN 5008 Form B mit Rücksendeangabe | Empfänger links neben den Dokumentangaben |
| Dokumentangaben | Informationsblock ab 125 mm, Oberkante 50 mm | rechte Spalte neben dem Empfänger |
| Inhaltsbeginn | Betreffzeile bei ca. 103,5 mm | ca. 55–70 mm |
| Falz- und Lochmarken | ja (105 / 210 mm, Loch 148,5 mm) | nein |

Gemeinsam sind Farben (Akzentfarbe aus den Einstellungen, sonst Blau), Abstandssystem (mehr Abstand über Überschriften als darunter), Tabellen- und Summengestaltung, Folgeseiten und Fußzeile. Ist ein Logo vorhanden, erscheint der Firmenname im Kopf nicht zusätzlich als Schriftzug. Logos werden proportional in den Rahmen eingepasst; beim Hochladen werden sie zu JPEG auf weißem Grund umgewandelt (Transparenz wird weiß).

### Seitenaufbau

- Überschriften bleiben mit dem folgenden Inhalt zusammen; Tabellenzeilen werden nicht getrennt, überlange Zeilen zeilenweise umbrochen; Tabellenköpfe wiederholen sich auf Folgeseiten.
- Folgeseiten tragen nur einen kleinen Kopf (Firmenname, Dokumentart · Nummer, Empfänger), keinen erneuten Briefkopf.
- „Seite x von n“ erscheint erst ab zwei Seiten.
- Fußzeile: Angebote, Nachträge und Bestellungen zeigen die vollständige Fußzeile mit Inhaber, Register, Steuer- und Bankdaten. Technische Nachweise (Aufmaß, Gesamtaufmaß, Rapport, Tagesbericht, Stundennachweis) zeigen nur eine Kontaktzeile ohne Bank- und Steuerangaben.

### Geprüfte Norm- und Postangaben

Der Normtext DIN 5008 lag nicht vor (kostenpflichtig). Verwendet wurden öffentlich zugängliche Sekundärquellen (Druckdienstleister-Merkblatt Typ B, Hinweise der Deutschen Post, Fachartikel). Umgesetzt und durch Tests auf feste Koordinaten geprüft:

- A4, Anschriftfeld 85 × 45 mm, 20 mm vom linken und 45 mm vom oberen Rand; Zusatz- und Vermerkzone 17,7 mm, Rücksendeangabe darin, Anschriftzone darunter; Text 5 mm eingerückt.
- Position unabhängig von Logo, Firmennamen und Inhalt.
- Bis zu 6 Anschriftzeilen bei 10 pt; bei mehr Zeilen schrittweise 9 bzw. 8 pt. Passt die Anschrift trotzdem nicht, erscheint im PDF ein sichtbarer Hinweis, es wird nichts abgeschnitten.
- Falzmarken bei 105 und 210 mm, Lochmarke bei 148,5 mm.

Eine vollständige Normkonformität wird nicht behauptet. Ein Probedruck in 100 % mit echtem Fensterumschlag steht aus.

### Einstellungen und Export

- Unter **Einstellungen → PDF-Vorlagen** wird je Dokumentart die Standardvorlage gewählt (gespeichert in `document_settings` unter `pdfTemplates`, keine Migration). Voreinstellung: Angebot, Nachtrag, Bestellung → Klassisch; Aufmaßnachweis, bewertetes Aufmaß, Gesamtaufmaß, Rapport, Tagesbericht, Stundennachweis → Kompakt. Leistungsaufstellung (Phase 5.7.2) → Kompakt; sie erscheint nur bei aktivem Abrechnungsmodul. Rechnung und Rechnungskorrektur (Phase 5.7.3) → Klassisch; sie erscheinen nur bei aktivem Modul „Eigene Rechnungen erstellen“. Bei Rechnungen werden Kopf- und Fußbereich (Unternehmen, Steuernummer bzw. USt-IdNr., Bankverbindung) unabhängig von den allgemeinen Ausblendoptionen immer gezeigt. Die Auftragsbestätigung ist vorgemerkt und erscheint erst mit ihrer Funktion.
- Die Vorschau mit Beispieldaten (`/api/settings/pdf-preview?kind=…&layout=classic|compact`) bietet Angebot, mehrseitiges Angebot, Aufmaßnachweis, bewertetes Aufmaß, Gesamtaufmaß und Rapport mit jeweils dokumenttypischem Aufbau (z. B. Aufmaße ohne Anrede und ohne Zahlungsbedingungen) und denselben Daten in beiden Vorlagen. Sie verwendet erfundene Empfänger- und Projektdaten mit den gespeicherten Firmenangaben und ist als „MUSTER“ gekennzeichnet.
- PDF-Schaltflächen sind geteilt: Ein Klick verwendet die Standardvorlage; das Menü „Einmalig als“ bietet Klassisch oder Kompakt, ohne die Einstellung zu ändern. Technisch hängt es `?layout=classic|compact` an.

### Archiv

- Archivierte bzw. unveränderliche PDFs (eingereichte Angebote, archivierte Aufmaß- und Rapportnachweise, freigegebene Tagesberichte, Stundennachweise, ausgelöste Bestellungen) werden nie neu erzeugt. Eine spätere Änderung der Standardvorlage ändert sie nicht.
- Jeder Abruf eines archivierten Originals prüft die Datei gegen ihre SHA-256-Prüfsumme; abweichende oder fehlende Dateien werden nicht ausgeliefert (Phase 5.7.5, `BILLING_MEASUREMENT_CONCEPT.md` 29).
- Der normale Export eines archivierten Aufmaßes oder Rapports liefert das Original. Eine ausdrücklich gewählte andere Vorlage erzeugt eine **nicht archivierte** Kopie mit Dateinamenszusatz `_Klassisch` bzw. `_Kompakt`.
- Bei reinen Originaldokumenten (freigegebener Tagesbericht, ausgelöste Bestellung, eingereichtes Angebot) gibt es keine Vorlagenwahl.
- Der Angebotseditor ist funktional unverändert; seine Vorschau verwendet die Standardvorlage.

### Musterdokumente auf dem Server

```
docker exec -u www-data -w /var/www/app calight-dev php bin/pdf-samples.php
```

Die Musterdokumente werden mit einer isolierten Testdatenbank und fiktiven Daten erzeugt und unter `var/pdf-samples/<Zeitstempel>/` abgelegt. Ein optionales Argument bestimmt das Zielverzeichnis. Produktive Daten werden nicht gelesen oder verändert. Jede Dokumentart liegt mit denselben Daten in beiden Vorlagen vor (Dateiname endet auf `_Klassisch` bzw. `_Kompakt`):

- `0x`: Einstellungsvorschau aller Musterdokumente;
- `1x`: Angebote mit dem echten Renderer (einseitig, drei Titel, mehrseitig);
- `2x`: Aufmaßnachweis, bewertetes Aufmaß, Gesamtaufmaß (bewertet und ohne Preise), Rapport;
- `3x`: Tagesbericht, Bestellung;
- `4x`: Varianten (transparentes PNG-Logo, hohes Logo, ohne Logo mit langem bzw. kurzem Namen, Helvetica, 10 pt, Graustufen, lange Anschrift).

### Leistungsaufstellung (5.7.2)

- Dokumentart `service_statement` (Standard Kompakt, Fußzeile Unternehmen und Kontakt), Renderer `ServiceStatementPdfService` auf `LetterheadPdf`; Inhalt aus dem Modell `Domain\Billing\ServiceStatement` (fachlich: `BILLING_MEASUREMENT_CONCEPT.md` 26.2.1).
- Archiv: `generated_documents` mit `document_type = 'billing'` (Migration 0080, Neuaufbau nur der Archivtabelle mit erweiterter Prüfbedingung; Bestand unverändert kopiert). Ablage unter `billing-statements/<Abrechnung>/`. Die Systembereinigung „Abrechnungen“ entfernt diese Einträge mit.
- Dateiname nach der Dateinamenvorlage: `{DOKUMENTTYP}` = „Leistungsaufstellung“ (Schlussrechnung: „…_Gesamtleistung“ bzw. „…_Restleistung“), `{DOKUMENTNUMMER}` = ABR-Nummer, Datum = Vorbereitung.
- Mustervorschau in den Einstellungen: „Leistungsaufstellung (Teilrechnung)“ und „(Schlussrechnung)“ mit erfundenen Daten über dasselbe Modell und denselben Renderer.
- 5.7.2.1: Datengrundlage beim Vorbereiten festgeschrieben (`billings.statement_snapshot`, Migration 0081); Seitenumbruch der Layout-Engine nutzt freien Platz (Verschieben nur bei höchstens 30 % Leerraum), Summenblock bricht lange Beschriftungen um statt zu kürzen, einzeilige Spalten werden bei Bedarf verbreitert (Details: `BILLING_MEASUREMENT_CONCEPT.md` 26.2.2).
- `bin/pdf-samples.php`: 25–29 aus dem Praxisfall (Teilrechnung AM2 + AM3, Abschlag, Schlussrechnung als Gesamt- und Restleistung, Ausgabe mit Rechnungsnummer); das Skript gibt zusätzlich den Rechnungstext-Vorschlag aus.
- `bin/pdf-samples.php`: 50–56 eigene Rechnungen (Phase 5.7.3) in beiden Vorlagen: 19 %, § 13b, § 19, Schlussrechnung mit Abschlag, Rechnungskorrektur, Stornorechnung, Vorschau mit „ENTWURF“. Mustervorschau unter Einstellungen → Dokumentlayout: „Rechnung (Teilrechnung)“, „Schlussrechnung mit Abschlag“, „Rechnungskorrektur“ (nur bei aktivem Modul).

## Kopfbereich (Phase 5.7.4, gemeinsame Layout-Engine)
- **Informationsblock** (beide Vorlagen): rechtsbündiger Block, rechte Kante fluchtet mit dem rechten Inhaltsrand (Tabellen, Trennlinien). Beschriftungen linksbündig in eigener Spalte, Werte rechtsbündig an der gemeinsamen Kante, 6 mm Abstand dazwischen. Spaltenbreiten nach Inhalt; lange Beschriftungen und Werte brechen um, nichts wird gekürzt. Der Block bleibt in seiner Zone: Klassisch ab 125 mm (DIN 5008, Beginn 50 mm oben unverändert), Kompakt ab 90 mm vom linken Rand.
- **Dokumentart (Kompakt)**: rechtsbündig, Grundlinie auf der Unterkante von Logo bzw. Wortmarke und damit 3 mm über der Trennlinie; ohne Logo bzw. ohne Kopf gilt die Mindesthöhe des Kopfbereichs (24 mm).
- **Projektüberschrift (Kompakt)**: Grundlinie 10 mm unter der letzten Zeile der tieferen Spalte (Empfänger bzw. Informationsblock).
- Keine neuen Einstellungen; Schriftgrößen, Farben, Logoabmessungen und Briefgeometrie unverändert. Archivierte PDFs bleiben unverändert.

## Inhaltsblöcke und Summenzeile (Phase 5.7.4)
- **Angabenblöcke im Inhalt** (`facts()`, z. B. Auftrag/Objekt, Nachweise): Die Beschriftungsspalte ist so breit wie die längste tatsächlich vorhandene Beschriftung des Blocks plus 2 pt Reserve (höchstens 40 % des Satzspiegels, nur darüber Umbruch), danach 4 mm bis zum Wert (zusammen rund 4,7 mm); Werte stehen linksbündig untereinander. Kurze Beschriftungen werden nie umbrochen. Mit `skipRepeated` entfallen Werte, die die Projektüberschrift schon nennt. Der Informationsblock im Kopf ist davon unberührt.
- **Einfache Leistungsaufstellung**: Besteht die Zusammenfassung nur aus der abschließenden Nettosumme, entfällt die Überschrift „Zusammenfassung“. Die Zeile „Summe der Leistungen netto“ steht direkt unter der letzten Tabelle (dezente Trennlinie, Betrag fett in Akzentfarbe, rechtsbündig zur Spalte „Gesamt netto“) und bleibt mit der letzten Position zusammen. Mit Nachlässen, früheren Rechnungen oder Abschlägen bleibt die ausführliche Zusammenfassung.

## Abschluss Phase 5.7.4
- **Tabellenköpfe** höchstens zweizeilig mit Wortumbruch, unten ausgerichtet, nie abgeschnitten; die Spaltenbreite berücksichtigt das längste Wort des Kopfes.
- **Titel- und Titelsummenzeilen** (fett bzw. mit leeren Folgezellen) überspannen leere Spalten bis zur nächsten gefüllten Zelle.
- **Spaltenoption `strong`**: ganze Spalte fett (Menge „Dieses Aufmaß“ in Aufmaßnachweis und bewertetem Aufmaß).
- **Bewertetes Aufmaß** mit einer Abrechnungsgrundlage: Summenzeile „Nettosumme dieses Aufmaßes“ direkt unter der Tabelle statt Abschnitt „Summen“; mehrere Grundlagen behalten die Übersicht.
- **Rapport**: Informationsblock mit Rapportnummer, Eingereicht am, Leistungsdatum, Kundennummer, Auftrag (nur Nummer), Objekt; Auftragstitel als Projektüberschrift; Objekt, Einsatzort und Ansprechpartner als Angabenblock.
- **Bestätigungsblock** (`confirmationBlock`): Unterschrift, Name, Zeitpunkt, Art und Prüfsumme werden gemeinsam vermessen und nur gemeinsam auf die nächste Seite verschoben. Prüfsumme vollständig in 7,5 pt, gedämpft, mit Umbruch statt Kürzung und Bezug („Prüfsumme der eingereichten Nachweisdaten zu Rapport … (SHA-256)“).
- **Grundregel für alle Dokumente**: Im Informationsblock stehen nur Nummern (Auftrag, Objekt, Kostenstelle, Angebot), nie „Nummer · Bezeichnung“. Auftrags- und Objektbezeichnungen stehen im Angabenblock unter der Projektüberschrift („Auftrag“, „Objekt“), sofern die Überschrift sie nicht bereits nennt. Gilt für Rapport, Aufmaß, Gesamtaufmaß, Tagesbericht, Leistungsaufstellung, Rechnung (neue Rechnungen; ausgestellte sind festgeschrieben), Bestellung und Angebot.
- **Tagesbericht**: Informationsblock mit Berichtsdatum, Revision, Kundennummer, Auftrags- bzw. Kostenstellennummer und Objektnummer; Projektüberschrift = Berichtstitel, sonst Auftragstitel; Auftragstitel, Kostenstellen- und Objektbezeichnung sowie „Erstellt von“ im Angabenblock (ohne Wiederholung der Überschrift).
- **Angebot und Nachtrag**: Informationsblock mit Angebots-Nr. bzw. Nachtrags-Nr., Datum und Objektnummer, Objektbezeichnung im Angabenblock (beides nur bei „Objektangaben anzeigen“). Spaltenköpfe „EP netto“ und „Gesamt netto“; Titelsummen und „Rechnerischer Titelwert“ brechen rechtsbündig um statt gekürzt zu werden. Positionen, Berechnung und Angebotseditor unverändert.
- Archivierte Originale bleiben unverändert: Ein vor 5.7.4 archivierter Rapport, ein freigegebener Tagesbericht oder ein abgegebenes Angebot zeigt den früheren Aufbau; neu erzeugt werden nur Entwürfe, Vorschauen und neue Freigaben bzw. Abgaben.
- Fachliche Zusammenfassung: `BILLING_MEASUREMENT_CONCEPT.md` 28.

## RC3: Feinschliff (RC-044 bis RC-066)

- **Keine Kürzung:** Kein Text wird mit „…“ abgeschnitten; Zellen, Köpfe, Folgeseitenkopf und Rücksendezeile brechen um oder verkleinern die Schrift.
- **Beschriftungen** nur an Wortgrenzen umbrechen und als Kurzform: Kunden-Nr., Lieferanten-Nr., Bestell-Nr., Aufmaß-Nr., Rapport-Nr., Rechnungs-Nr., Angebots-/Nachtrags-Nr.
- **Zahl und Einheit** sind durch ein geschütztes Leerzeichen verbunden.
- **Optionale Spalten** (`optional`) entfallen, wenn keine Zeile einen Wert hat (Rapport: Tätigkeitsart, Tagesbericht: Tätigkeit).
- **Titelsummen** einheitlich „Summe Titel n: Bezeichnung“, im Angebot mit einer Linie.
- **Seitenumbruch:** Kurze Tabellen beginnen bei knappem Platz auf der aktuellen Seite (mindestens Kopf und erste Zeile), Absätze bis vier Zeilen bleiben ungeteilt.
- Änderungen wirken nur auf neu erzeugte Dokumente; archivierte Originale und Prüfsummen bleiben unverändert.

- **Tabellenzeilen:** Text steht mittig zwischen den Trennlinien (Grundlinie `0,87 × Schrift + 4 pt` unter der oberen, Linie `0,15 × Schrift + 4 pt` unter der Grundlinie); im Angebot tragen Titel dieselbe Trennlinie wie Positionen; nach der Akzentlinie des Tabellenkopfs etwas mehr Luft.
- **Absätze** reservieren unter der letzten Zeile nur die Unterlänge, nicht einen ganzen Zeilenabstand (kein einzelner Schlussabsatz mehr auf einer Folgeseite, wenn er passt).
- **Überlange Wörter** (Doppelnamen, Artikelnummern) werden bevorzugt nach dem letzten passenden Binde- oder Schrägstrich getrennt, erst dann zeichenweise.
- **Tagesbericht:** Fotoanhänge (JPEG und PNG) erscheinen als zweispaltiges Raster mit Rahmen, Dateiname als Titel und Hochladedatum, höchstens 150 pt hoch, je Zeile ungeteilt; nicht lesbare Bilder als Platzhalter „Bilddatei nicht verfügbar“. Der Empfänger enthält die Hauptanschrift des Kunden (wie beim Rapport). Beides gilt nur für neue Freigaben; freigegebene Tagesberichte bleiben unverändert.
- **Logo und Wasserzeichen (RC-053):** Sichtprüfung ohne Logo sowie mit quadratischem, sehr breitem, hochformatigem, transparentem, niedrig und hoch aufgelöstem Logo in beiden Vorlagen und mit den Wasserzeichen „ENTWURF“ und „MUSTER“: Seitenverhältnis gewahrt, keine Überschneidung mit Informationsblock oder Titel, Transparenz erhalten; ohne Codeänderung.
- **RC-046:** Im Muster der Leistungsaufstellung (klassisch) fehlen für „Nachweise“ auf Seite 1 rund 15 pt (Abstand, Überschrift, Linie, eine Zeile). Schließen ließe sich das nur durch kleinere Abschnittsabstände als im übrigen Dokument oder Kürzung; beides bewusst nicht umgesetzt. Kompakt bleibt einseitig.
- **RC-048/RC-050:** Schriftgrößen aller 38 Referenzdokumente verglichen: dieselben Stufen in allen Renderern; Unterschiede nur gewollt zwischen den Vorlagen (Dokumentart 17,5 bzw. 14,5 pt, Rücksendezeile nur klassisch). Abstände kommen einheitlich aus `LetterheadPdf`; das Angebot nutzt dieselben Zeilenmaße.
- **RC-063:** Kein eigener Komponentenumbau; die gemeinsamen Bausteine (`section`, `facts`, `table`, `totals`, `sumLine`, `confirmationBlock`, `photoGrid`) decken alle Dokumente ab.

### RC-044: Schriftverkleinerung und Mindestgrößen

Grundsatz: Umbruch vor Verkleinerung, Verkleinerung nur in festen Grenzen, nie Kürzung mit „…“. Die Grundschrift ist auf 9–10,5 pt begrenzt (`BASE_FONT_MIN`/`BASE_FONT_MAX`).

| Stelle | Regelgröße | Untergrenze | Verhalten bei Überlänge |
|---|---|---|---|
| Fließtext, Tabellenzellen | Grundschrift (9 pt) | – | Umbruch an Wortgrenzen; überlange Wörter bevorzugt nach Binde-/Schrägstrich (RC-064) |
| Tabellenköpfe | Grundschrift − 0,75 (8,25 pt) | – | Umbruch an Wortgrenzen, Spalte wird mindestens so breit wie das längste Wort |
| Langtext/Detail in Zellen | Grundschrift − 0,5 (8,5 pt) | – | Umbruch |
| Dokumentart im Kopf | 14,5 pt | 10 pt | Verkleinerung in 0,5-pt-Schritten |
| Wortmarke (ohne Logo) | 12,5 pt | 9 pt | Verkleinerung, danach zweizeilig |
| Name in der Unterschrift | Grundschrift + 1,5 | Grundschrift − 1 (8 pt) | Verkleinerung, danach Umbruch |
| Fußzeile | 7,5 pt | 7 pt | einzeilig 7,5/7 pt, sonst vierspaltig 7 pt mit Umbruch |
| Prüfsumme | 7,5 pt | 7,5 pt | Umbruch in feste Gruppen |
| Rücksendezeile im Anschriftfeld | 7 pt | 6 pt | Verkleinerung in 0,25-pt-Schritten, danach Umbruch |
| Zusätzlicher Fußzeilentext | 7 pt | 6 pt | Verkleinerung in 0,25-pt-Schritten, danach Umbruch |

Unter 7 pt können ausschließlich die Rücksendezeile (DIN-übliche Kleinschrift im Sichtfenster) und ein sehr langer freier Fußzeilentext fallen; beide bleiben vollständig. Inhaltliche Texte (Positionen, Beträge, Angaben, Summen, Unterschriften) unterschreiten 8 pt nicht. `PdfLayoutTest::testExtremeContentStaysCompleteAndReadable` sichert ab, dass auch Extremfälle keine Schrift unter 7 pt erzeugen.

## RC3: Nachprüfung (RC-067 bis RC-076)

- **Rapport-Prüfsumme:** gedruckt wird stets der beim Einreichen gespeicherte SHA-256 der Nachweisdaten (`submitted_sha256`), nie ein aus dem Layout berechneter Wert. Er enthält interne IDs und unterscheidet sich daher zwischen getrennt erzeugten Datenbeständen.
- **Absätze:** Fehlen einem kurzen Absatz höchstens 4 pt (`SQUEEZE_MAX`), rückt er in den vorangehenden Blockabstand statt allein auf eine Folgeseite.
- **Titelzeilen:** fett, Nummer in der ersten Spalte und genau ein weiterer Text, gleich in welcher Spalte; sie stehen nie allein am Seitenende. `ensure()` erzeugt am Seitenanfang kein Leerblatt.
- **Leistungsaufstellung:** passen die Nachweise nicht mehr hinter die Summe, wandern letzte Position und Summe mit.
- **Stundennachweis:** Auftrag/Kostenstelle nur mit Nummer; ab Revision 2 nennt der Folgeseitenkopf Zeitraum und Revision.
- **Kennungen:** Werte mit `-`, `/`, `_` zwischen Buchstaben/Ziffern (Artikelnummern) beanspruchen höchstens ihr längstes Segment bzw. 20 % der Textbreite und brechen an diesen Zeichen um; keine Restzeile mit nur einem oder zwei Zeichen.
- **Maßangaben:** „3 × 1,5“ und eine direkt vorangehende Typbezeichnung („NYM-J“) werden geschützt verbunden.
- **Unterschrift:** JPEG oder PNG (mit Transparenz) proportional im Feld über der Linie. Ist eine Unterschrift angekündigt (`signatureExpected`), die Grafik aber fehlend oder unlesbar, steht ein Hinweis statt einer stillen Leerlinie. Das Muster verwendet eine lokal erzeugte, fiktive Linienzug-Unterschrift.
- **Gesamtaufmaß:** knappe Grundbreiten für Mengen und Beträge, die mit dem Inhalt wachsen; die Leistungsspalte erhält den Rest.
- **Fotos (Tagesbericht):** die Überschrift „Fotos“ hält den tatsächlichen Platzbedarf der ersten Fotozeile (`photoGridKeep`), auch bei mehrzeiligen Dateinamen.
