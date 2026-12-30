# Änderungsprotokoll

Alle wesentlichen Änderungen an Calight. Format angelehnt an [Keep a Changelog](https://keepachangelog.com/de/1.1.0/),
Versionen nach [Semantic Versioning](https://semver.org/lang/de/).

**Versionsquelle:** Die Versionsnummer steht nur im Git-Tag (`v1.0.0-rc.1`, `v1.0.0`). `deploy/export-release.sh`
verlangt vor dem Export einen Abschnitt `## [<Version>]` in dieser Datei; ohne ihn wird nicht exportiert.
Neue Einträge zunächst unter „Unveröffentlicht“ sammeln und beim Release in einen Versionsabschnitt überführen.

## [Unveröffentlicht]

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
