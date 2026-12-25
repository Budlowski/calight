# PDF-Dokumentvorlagen

Firmendaten und Dokumenttexte werden zentral unter **Einstellungen** gespeichert und nicht in Angebotsentwürfe kopiert. Vorschau und Download verwenden denselben PDF-Renderer und können den aktuellen, noch ungespeicherten Editorzustand verarbeiten.

Die Standardvorlage verarbeitet ausschließlich kundenrelevante Angaben: Gliederung, Texte, Mengen, Einheiten sowie Verkaufs- und Gesamtpreise. Einkaufspreise, interne Kostensätze, Zuschläge und Deckungsbeiträge werden nicht ausgegeben.

Normale, Bedarfs- und Alternativtitel werden mit ihrer jeweiligen Titelart ausgegeben. Ausgeschlossene Titel und ihre Inhalte bleiben vollständig sichtbar und erhalten eigene Titelsummen, tragen jedoch nicht zur regulären Angebots- oder übergeordneten Normalsumme bei. Frei platzierbare Textpositionen erscheinen ohne Positionsnummer und Preis exakt an ihrer Stelle in der Gliederung.

Ein einer Angebotsposition zugeordneter Schlepptext wird als unabhängiger Snapshot unmittelbar unter dem individuellen Positionslangtext dezent ausgegeben. Kürzel, zusätzliche Überschrift, Mengen- oder Preisfelder erscheinen dabei nicht.

Konfigurierbar sind Akzentfarbe, Logo, Grundschrift, Projektinformationen, Kopf-, Fuß- und leere Titelzeilen sowie die Standardvorlage je Dokumentart (siehe unten). Frühere Einstellungen zu Logorahmen, Logoposition, Seitenrändern und Anschriftenmodus bleiben gespeichert, werden aber von den gemeinsamen Vorlagen nicht mehr ausgewertet: Positionen und Ränder legt die Vorlage fest. Leere Titel sind standardmäßig ausgeblendet. Bedarfs- und Alternativpositionen werden sichtbar mit `[Bedarf]` beziehungsweise `[Alternative]` gekennzeichnet, bepreist und ausdrücklich von den regulären Summen ausgenommen.

Die standardmäßig aktive Abschlussseite listet die summenbildenden Haupttitel mit ihren Nettosummen auf. Positionen außerhalb eines Titels werden in einer eigenen Zeile zusammengefasst. Die Titelübersicht kann in den Dokumenteinstellungen deaktiviert werden. Netto-, Steuer- und Gesamtbetrag bleiben als untrennbarer Summenblock auf derselben Seite; Angebotsbedingungen werden ebenfalls möglichst als zusammenhängender Block umbrochen.

Einleitung, Schlusstext, Zahlungsbedingungen, zusätzliche Hinweise und Angebotsgültigkeit besitzen globale Standardwerte. Im Angebotseditor können diese Angaben je Entwurf überschrieben werden. Die individuellen Werte liegen im Angebots-JSON und werden deshalb bereits in der Vorschau des ungespeicherten Editorzustands berücksichtigt. Das Anpassen dieser Angaben vergibt keine Angebotsnummer.

Der Dateiname von PDF-Downloads ist über eine globale Vorlage konfigurierbar. Standard ist `{JJJJ}-{MM}-{TT}_{DOKUMENTTYP}_{DOKUMENTNUMMER}`. Unterstützt werden `{JJJJ}`, `{MM}`, `{TT}`, `{DOKUMENTTYP}` und `{DOKUMENTNUMMER}`. Ein Angebotsentwurf ohne vergebene Geschäftsnummer verwendet `Entwurf` als Dokumentnummer und verbraucht dadurch weiterhin keine Angebotsnummer.

Die Steuerberechnung liegt außerhalb des PDF-Renderers. Die Dokumentlogik liefert Netto-, Steuer- und Bruttobetrag für die gewählte Behandlung `standard` oder `exempt`; dadurch bleibt der Renderer frei von fest hinterlegten Steuersätzen.

Ein angebotsweiter Rabatt oder Aufschlag wird im Summenblock zwischen regulärer Netto-Zwischensumme und angepasster Angebotsnettosumme ausgewiesen. Erst die angepasste Nettosumme bildet die Grundlage der Umsatzsteuer.


## Gemeinsame Vorlagen „Klassisch“ und „Kompakt“ (Phase 5.7.1)

Alle kundenrelevanten PDF-Dokumente entstehen über die gemeinsame Layout-Engine `LetterheadPdf` auf Basis des eigenen, abhängigkeitsfreien Renderers `SimplePdf` (Standardschrift Helvetica, WinAnsi). Calight verwendet **kein mPDF**; die Anforderung „bestehende mPDF-Integration“ trifft auf den Code nicht zu. Textbreiten werden exakt über die Helvetica-Metriken (`HelveticaMetrics`) berechnet; dadurch sind Rechtsbündigkeit und Umbruch genau. Zwischen Zahl und `€`/`%` steht ein geschütztes Leerzeichen, damit Beträge nie getrennt werden.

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

- Unter **Einstellungen → PDF-Vorlagen** wird je Dokumentart die Standardvorlage gewählt (gespeichert in `document_settings` unter `pdfTemplates`, keine Migration). Voreinstellung: Angebot, Nachtrag, Bestellung → Klassisch; Aufmaßnachweis, bewertetes Aufmaß, Gesamtaufmaß, Rapport, Tagesbericht, Stundennachweis → Kompakt. Auftragsbestätigung, Leistungsaufstellung und Rechnung sind vorgemerkt und erscheinen erst mit ihrer Funktion.
- Die Vorschau mit Beispieldaten (`/api/settings/pdf-preview?layout=classic|compact`) verwendet die gespeicherten Firmenangaben und ist als „MUSTER“ gekennzeichnet.
- PDF-Schaltflächen sind geteilt: Ein Klick verwendet die Standardvorlage; das Menü „Einmalig als“ bietet Klassisch oder Kompakt, ohne die Einstellung zu ändern. Technisch hängt es `?layout=classic|compact` an.

### Archiv

- Archivierte bzw. unveränderliche PDFs (eingereichte Angebote, archivierte Aufmaß- und Rapportnachweise, freigegebene Tagesberichte, Stundennachweise, ausgelöste Bestellungen) werden nie neu erzeugt. Eine spätere Änderung der Standardvorlage ändert sie nicht.
- Der normale Export eines archivierten Aufmaßes oder Rapports liefert das Original. Eine ausdrücklich gewählte andere Vorlage erzeugt eine **nicht archivierte** Kopie mit Dateinamenszusatz `_Klassisch` bzw. `_Kompakt`.
- Bei reinen Originaldokumenten (freigegebener Tagesbericht, ausgelöste Bestellung, eingereichtes Angebot) gibt es keine Vorlagenwahl.
- Der Angebotseditor ist funktional unverändert; seine Vorschau verwendet die Standardvorlage.

### Musterdokumente auf dem Server

```
docker exec -u www-data -w /var/www/app kalkulationssoftware php bin/pdf-samples.php
```

Die Musterdokumente werden mit einer isolierten Testdatenbank und fiktiven Daten erzeugt und unter `var/pdf-samples/<Zeitstempel>/` abgelegt. Ein optionales Argument bestimmt das Zielverzeichnis. Produktive Daten werden nicht gelesen oder verändert.
