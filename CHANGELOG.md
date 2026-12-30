# Änderungsprotokoll

Alle wesentlichen Änderungen an Calight. Format angelehnt an [Keep a Changelog](https://keepachangelog.com/de/1.1.0/),
Versionen nach [Semantic Versioning](https://semver.org/lang/de/).

**Versionsquelle:** Die Versionsnummer steht nur im Git-Tag (`v1.0.0-rc.1`, `v1.0.0`). `deploy/export-release.sh`
verlangt vor dem Export einen Abschnitt `## [<Version>]` in dieser Datei; ohne ihn wird nicht exportiert.
Neue Einträge zunächst unter „Unveröffentlicht“ sammeln und beim Release in einen Versionsabschnitt überführen.

## [Unveröffentlicht]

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
- PHP-Produktionseinstellungen (Fehlerprotokoll, Sitzungen im Datenvolume, 10 Stunden Leerlauf).

### Behoben
- Gleichzeitige erste Zugriffe auf eine neue Datenbank („database is locked“).
- `secrets:status` bei noch nicht eingerichteter Datenbank.
- Belegdaten (Leistungsnachweis, Belegliste, Prüfung des Rechnungsdatums, Abschlussgrenze) in Ortszeit statt aus dem
  UTC-Zeitstempel; Nummernkreis-Vorschau zum Jahres-/Monatswechsel in der Installationszeitzone (OPS-014).
