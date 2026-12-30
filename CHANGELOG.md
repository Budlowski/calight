# Änderungsprotokoll

Alle wesentlichen Änderungen an Calight. Format angelehnt an [Keep a Changelog](https://keepachangelog.com/de/1.1.0/),
Versionen nach [Semantic Versioning](https://semver.org/lang/de/).

**Versionsquelle:** Die Versionsnummer steht nur im Git-Tag (`v1.0.0-rc.1`, `v1.0.0`). `deploy/export-release.sh`
verlangt vor dem Export einen Abschnitt `## [<Version>]` in dieser Datei; ohne ihn wird nicht exportiert.
Neue Einträge zunächst unter „Unveröffentlicht“ sammeln und beim Release in einen Versionsabschnitt überführen.

## [Unveröffentlicht]

## [1.0.0] – Erste stabile Version

Erste stabile Produktivversion. Anwendungsstand identisch mit 1.0.0-rc.3 (auf OMV abgenommen: 592 Tests, 0 Fehler;
`db:verify`, `documents:verify`, `secrets:status` ohne Befund). **Keine Migration** gegenüber rc.2/rc.3; Update von
1.0.0-rc.1 benötigt nur `0004_offer_handover_date` (wird von `migrate` mit vorheriger automatischer Sicherung
angewendet). Archive, Prüfsummen und Snapshots bleiben unverändert.

## [1.0.0-rc.3] – Release Candidate

UI- und PDF-Feinschliff aus der Praxisabnahme von 1.0.0-rc.2 (RC-014 bis RC-076). **Keine Migration**; Archive,
gespeicherte Prüfsummen und Snapshots unverändert. Neue Layoutregeln gelten nur für neu erzeugte Dokumente.

### Geändert
- Übersichten (RC-015 bis RC-037): gemeinsame Spaltenbreiten, nachrangige Spalten unter 1500 px ausgeblendet, zweizeilige Zellen, Tooltips nur bei gekürztem Text; Kontakte, Aufträge, Tagesberichte, Rapporte, Bestellungen, Aufmaße und Artikelstamm mit aussagekräftigeren Spalten.
- Abrechnungsübersicht: „Noch abrechenbar“ bei offenen Abschlägen gekennzeichnet; Berechnung unverändert.
- Dokumente (RC-025): Angebotsrevisionen mit Nummer der Ursprungsfassung, Spalte „Stand vom“, erläuterter Integritäts-Tooltip.
- PDF (RC-044 bis RC-065): keine Kürzungen mit „…“ mehr; Fußzeile vollständig (vier Spalten oder Raster, IBAN in Vierergruppen), Folgeseitenkopf umbrechend, Beschriftungen als Kurzform (Kunden-Nr., Rapport-Nr. …), Zahl und Einheit geschützt verbunden, leere optionale Spalten entfallen, Titelsummen „Summe Titel n: …“, Stundennachweis und Aufmaß überarbeitet, bessere Seitenumbrüche. Bereits archivierte PDFs bleiben unverändert.

- Abrechnung (RC-040): dezenter Hinweis bei offenen Abschlagsrechnungen beim Anlegen einer Rechnung, in der Leistungsauswahl und im Rechnungsentwurf (Nummer, Datum, Betrag, verrechnet, verbleibend; „noch nicht verrechnet“ bzw. „teilweise verrechnet“). Keine automatische Verrechnung, keine Sperre, keine zusätzliche Bestätigung; Zahlungseingänge werden weiterhin nicht erfasst.
- Angebot (RC-028): schreibgeschützte Stände als Dokumentansicht – Aktionen in einer Leiste („Neue Revision“ als Hauptaktion, „Kopieren“ im Menü), keine Ziehpunkte und leeren Editoren, Nummern mit Randabstand, Spaltenköpfe „Art / Status · Menge · EP netto · Gesamt netto“; Bearbeitungsstand der Kalkulation nur im Entwurf.
- Angebotseditor: Ziehpunkte am Rand, Summen und Trennlinien verschachtelter Positionen fluchten mit den Titeln, Aktionsspalte ohne Überlauf auch auf schmalen Bildschirmen.
- Karten (RC-024, RC-027, RC-030, RC-035, RC-042, RC-043): gemeinsamer Aufbau aus Kopf (Nummer, Status), Bezeichnung, Kunde/Objekt und Fuß (Daten, Betrag, Aktionen) für Angebote, Aufträge, Objekte, Rapporte, Aufmaße, Bestellungen und Tagesberichte; kein doppelter Status.
- Rapporte (RC-034, RC-035): Abrechnungsstand je Zeile (nur mit Preisrecht) und ausführende Mitarbeiter getrennt vom Ersteller.
- Abrechnungsübersicht (RC-039): vorläufige Prognose als Text gekennzeichnet, „+n“ auf Badgehöhe, aufklappbare Begriffserklärung.
- Kontakte (RC-022): Telefon/E-Mail einzeilig mit Tooltip, Hauptansprechpartner unter dem Namen, Brotkrümel mit Auslassung langer Namen, Reiter „Rollen & Beziehungen“ ohne „(0)“ und mit Tooltip.
- PDF (RC-067 bis RC-076): Stundennachweis mit Auftrags-/Kostenstellennummer statt Bezeichnung und Revision im Folgeseitenkopf; kurze Absätze ohne eigene Folgeseite; Leistungsaufstellung nimmt Summe und letzte Position mit den Nachweisen auf die Folgeseite; keine Titelzeile allein am Seitenende; lange Artikelnummern begrenzt breit und an Trennzeichen umbrochen; Unterschriftsfeld nennt eine fehlende oder unlesbare Unterschriftsgrafik; Gesamtaufmaß mit breiterer Leistungsspalte, Maßangaben (3 × 1,5 mm²) ungetrennt; „Fotos“ im Tagesbericht nie allein am Seitenende. Gespeicherte Rapport-Prüfsummen und Archive unverändert.
- Listen (RC-041): leere Werte (auch leere Texte) stehen in beiden Sortierrichtungen am Ende; Angebotsrevisionen in Revisionsreihenfolge.
- Tagesbericht-PDF: Fotos (JPEG und PNG) als Raster mit Rahmen, Titel und Hochladedatum; Empfänger mit Anschrift.
- PDF: Tabellenzeilen mit mittig zwischen den Linien stehendem Text, Titel im Angebot mit derselben Trennlinie wie Positionen, überlange Wörter (Doppelnamen, Artikelnummern) bevorzugt am Binde- oder Schrägstrich getrennt, Absätze nutzen den Platz bis zum Seitenende genauer.

### Behoben
- Angebots-PDF: doppelte Linie an Titelsummen.
- Abrechnungsdetail: sporadisch großer Abstand zwischen Menü und Inhalt.
- Angebot: Positionen aus älteren Ständen ohne gespeicherten eigenen Einheitspreis wurden als „Eigener EP 0,00“ angezeigt.
- Listen: Die Rückkehr aus einer Detailansicht stellte die Scrollposition nicht wieder her (der Inhaltsbereich scrollt, nicht das Fenster).

## [1.0.0-rc.2] – Release Candidate

Korrekturen aus der Praxisabnahme von 1.0.0-rc.1. **Migration `0004_offer_handover_date`** (additiv, keine Änderung
bestehender Zeilen); `migrate` sichert vorher automatisch (`vor-migration`). Rückweg auf rc.1 nur über diese Sicherung
(`docs/production.md` Abschnitt 7, `docs/migrations.md` Abschnitt 10).

### Hinzugefügt
- Übersicht: Einrichtungs-Checkliste für Administratoren (Unternehmensdaten, Finanzen, Dokumente, Nummernkreise, Mitarbeiter, Kostensätze, Kontaktbuch), aus dem Datenbestand erkannt, ausblendbar, entfällt nach vollständiger Einrichtung (RC-001).
- Betriebseinstellungen „An fehlende Arbeitszeiterfassung erinnern“ und „An ausstehende Zeitfreigaben erinnern“ (eingereichte, noch nicht festgeschriebene Zeiträume; Standard an, unabhängig von den Arbeitszeitwarnungen) (RC-012).
- Kontakte: Kunden- und Lieferantennummer im Dialog „Rolle bearbeiten“ änderbar (RC-008). Aktuell vergebene Nummern bleiben eindeutig; die frühere Nummer bleibt reserviert und wird automatisch nicht neu vergeben. Eine früher vergebene, aktuell freie Nummer lässt sich nach ausdrücklicher Bestätigung mit Warnhinweis wiederverwenden (z. B. Übernahme aus der Buchhaltungssoftware, Tausch über eine freie Zwischennummer). Protokoll mit alter und neuer Nummer und früherer Zuordnung; Dokumente, Verknüpfungen und frühere Ereignisse unverändert.
- Aufträge: Abrechnungsstatus je bewertetem Rapport im Reiter „Ausführung“; Abrechnungsreiter mit „Bewertete Rapporte“ und „Noch abrechenbar“ (RC-010, RC-011).
- Angebote und Nachträge: tatsächliches Abgabedatum beim verbindlichen Abgeben zusätzlich zum Dokumentdatum (Standard heute, nie in der Zukunft) und Aktion „Abgabedatum korrigieren“ unter „Weitere Aktionen“, auch bei angenommenen oder abgelehnten Ständen (nicht nach Entscheidung oder Auftragsdatum, innerhalb der Revisionsfolge). Keine neue Revision; Nummer, Dokumentdatum, Gültigkeit, Festschreibungszeitpunkt, Snapshot, Kalkulation, Archiv-PDF, Prüfsummen und Auftragsverknüpfung bleiben unverändert. Protokoll mit altem und neuem Datum, Grund, Benutzer und Zeitpunkt. Maßgeblich für Angebotsübersicht (Spalte und Sortierung „Abgegeben“), Angebotslisten an Kunde und Objekt, Angebotskopf und Dashboard (offene Vorgänge, Entscheidung ausstehend, Alter). Bestehende Angebote behalten ihr bisheriges Datum (Migration `0004`).
- Dokumentation: CardDAV mit eigener Zertifizierungsstelle (Caddy `tls internal`) (RC-005); Update rc.1 → rc.2 mit Rückweg.

### Geändert
- Mitarbeiterverwaltung sieht bei fehlender Mitarbeiterzuordnung einen Link zur Zuordnung statt „Bitte im Büro melden“ (RC-002).
- Begrüßung meldet keine Entwarnung, solange Hinweise angezeigt werden (RC-003).
- Fehlende Arbeitszeit wird erst ab Anlage des Mitarbeiters gemeldet (RC-004).
- CardDAV-Verbindungsdialog: Hinweise je nach Lage (lokales Netz mit https ohne Klartextwarnung, Warnung bei http oder abgeschalteter Zertifikatsprüfung) (RC-006).
- Einheitlicher Begriff „Noch abrechenbar“ (bisher „Jetzt abrechenbar“) in Übersicht, Abrechnungsübersicht, Filtern und Auftrag; Berechnung unverändert (Aufmaße plus Rapporte).
- Offene Regieaufträge lassen sich direkt abschließen; Hinweis „Regiearbeiten vollständig abgerechnet“; „Auftrag löschen“ nur noch ohne Folgedaten sichtbar (RC-009).

### Behoben
- Dokumentation CardDAV: Widersprüche zum Schreibzugriff (Einbinden, Schnellanlage) mit dem Funktionsumfang abgeglichen.
- Rechnungs-PDF-Zeile in der Abrechnung: Schaltfläche „Herunterladen“ nicht mehr verschoben.
- Leistungsbewertung im Rapport: Anordnung der Abrechnungsart.

## [1.0.0-rc.1] – Release Candidate

Erste Vorabversion von Calight 1.0.0 für die Praxisabnahme in einer getrennten, leeren Instanz. Umfang: Angebote mit
Kalkulation, Revisionen und Nachträgen; Aufträge; Aufmaße, Rapporte, Tagesberichte; Bestellungen; Abrechnung mit
Leistungsnachweisen und Belegliste; Zeiterfassung mit Freigabe; Kontakte mit optionaler CardDAV-Anbindung;
mobiles Monteurs-Frontend; Stammdaten, Nummernkreise, Benutzer und Rollen (`admin`, `office`, `technician`).
Bekannte Einschränkungen und nach 1.0.0 verschobene Punkte: `docs/RELEASE_AUDIT_1.0.0.md` Abschnitt 24.

### Hinzugefügt
- Automatische Gesamtsicherung vor Migrationen einer bestehenden Installation (`migrate`, BAK-002); Updatesicherungen
  (Anlass `vor-…`) sind von der Aufbewahrung ausgenommen bis `backup:release`.
- Versionsanzeige im Benutzermenü, Befehl `version`, Version und Anlass in `backup:list` (OPS-005).
- Gesamtsicherung und Wiederherstellung (`backup:create/list/verify/restore`), Wiederherstellungsprobe `calight-restore`.
- Healthcheck `/health`, Startsperre bei ausstehenden Migrationen.
- Compose-Vorlagen `calight-dev`, `calight`, `calight-restore`; zweistufiger Release-Build ohne Git auf OMV.

### Geändert
- Empfohlene lokale Aufbewahrung 7 tägliche Sicherungen (`APP_BACKUP_KEEP=7`); Langzeit über OMV-BorgBackup.
- Grundmigration `0001_initial` ersetzt die Entwicklungsmigrationen `0001`–`0085`; Folgemigration `0002_cleanup`.
- Zeitblöcke mit Uhrzeiten zählen die tatsächlich verstrichene Zeit in Europe/Berlin: Nachtschicht 22–6 Uhr in der
  Nacht der Umstellung auf Sommerzeit 7 h, auf Winterzeit 9 h; nicht existierende Uhrzeiten werden abgelehnt,
  mehrdeutige gelten als erstes Auftreten. Bestehende Buchungen bleiben unverändert (Migration `0003_time_entries_dst`).
- Ist-Material für die spätere Nachkalkulation ausschließlich aus erfassten Bestellungen (Festlegung DATA-008a).
- PHP-Produktionseinstellungen (Fehlerprotokoll, Sitzungen im Datenvolume, 10 Stunden Leerlauf).

### Behoben
- Gleichzeitige erste Zugriffe auf eine neue Datenbank („database is locked“).
- `secrets:status` bei noch nicht eingerichteter Datenbank.
- Kalenderblöcke von Buchungen über Mitternacht zeigen den Nettoanteil ihres Kalendertags statt zweimal die Gesamtzeit.
- Mobile Zeiterfassung: Wochenansicht mit Tageskopf und antippbaren Buchungsblöcken (Start–Ende, Tagesanteil, Kunde/Auftrag, Tätigkeit); Buchungen über Mitternacht an beiden Tagen, auch über Wochen-, Monats- und Jahreswechsel; Standardstatus „Offen“ ausgeblendet; „Heute“ in der Datumsnavigation.
- Belegdaten (Leistungsnachweis, Belegliste, Prüfung des Rechnungsdatums, Abschlussgrenze) in Ortszeit statt aus dem
  UTC-Zeitstempel; Nummernkreis-Vorschau zum Jahres-/Monatswechsel in der Installationszeitzone (OPS-014).
