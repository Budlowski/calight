# Datenbereinigung und Produktivstatus

**Einstellungen → System → Datenbereinigung** (nur Administratoren, Recht `system.purge`, Migration `0050`).

Mit dieser Funktion werden Testdaten vor der Produktivnahme entfernt. Benutzerkonten und Einstellungen bleiben erhalten, Stammdaten nur, solange sie nicht ausgewählt sind. Geschäftsunterlagen können gesetzlichen Aufbewahrungspflichten unterliegen. Nach der Produktivnahme ist die Funktion deshalb dauerhaft gesperrt (siehe Produktivstatus).

Code:
- `app/src/Application/SystemPurgePlanner.php`: Analyse.
- `app/src/Application/SystemPurgeService.php`: Ablauf, Ausführung und Protokoll.
- `app/src/Application/SystemPurgeBackup.php`: Sicherung.
- `app/src/Http/SystemPurgeController.php`: Routen.
- `app/public/assets/system-purge.js`: Oberfläche.

## Bereiche

| Bereich | Tabellen (zusätzlich zur Haupttabelle) | Zeitraum |
|---|---|---|
| Kunden | Ansprechpartner, Adressen, frühere Kundenbezüge von Objekten dieses Kunden | – |
| Objekte | frühere Kundenbezüge (`object_legacy_customers`), objektbezogene Ansprechpartner (`object_contacts`, nur die Zuordnung) | – |
| Aufträge einschließlich Nachträge | Statusverlauf, Mitarbeiterzuordnung, angenommene Nachträge, Nachtragsdokumente (`offers` mit `document_type = 'change_order'`) | – |
| Angebote einschließlich Revisionen | alle Revisionen (`document_type = 'offer'`), JSON/Snapshots/PDFs unter `APP_OFFERS_PATH` | – |
| Aufmaße | Positionen, Summen, archivierte PDFs | – |
| Rapporte einschließlich Korrekturen | Stunden-, Material-, Abrechnungspositionen, zentrale Zeitbuchungen der Positionen, archivierte PDFs, Rücklaufnachweise | Leistungszeitraum **und** jedes Positionsdatum im Zeitraum |
| Tagesberichte | Stundenpositionen, zentrale Zeitbuchungen, Protokolle, Anhänge, festgeschriebene Fassungen (PDF) | Berichtsdatum |
| Zeiterfassung einschließlich Abwesenheiten und Freigaben | manuelle Zeitbuchungen, Abwesenheiten, Einreichungen, Tagessperren, Freigabeprotokoll, Stundennachweise (PDF) | Buchungs-/Abwesenheitstag; Einreichungen nur, wenn ihr ganzer Zeitraum enthalten ist |
| Reisekosten und Auslagen | Tagesangaben (Auswärtstätigkeit/Verpflegung), Privat-Pkw-Fahrten, Auslagen mit Beleg | Tag |
| Bestellungen | Positionen, Kostenverteilungen, Bestätigungen, Lieferungen, Rechnungen/Gutschriften, Zahlungen, Belege, Protokoll, Verknüpfungen zu Materialanforderungen | – |
| Materialanforderungen | – | – |
| Sonstige Geschäftsdokumente | allgemeine Dokumente und ihre Verknüpfungen | – |
| Mitarbeiter, Lieferanten, Artikelstamm, Positionsstamm (mit Bestandteilen), Kategorien und Schlepptexte, Kostenstellen | – | – |

Bereiche ohne eindeutiges fachliches Datum oder mit zeitraumübergreifenden Abhängigkeiten lassen sich nur vollständig bereinigen. Im Zeitraummodus sind sie deshalb mit Begründung deaktiviert.

Standardauswahl: alle Geschäftsdaten. Stammdaten bleiben erhalten.

Nie bereinigt werden:
- Benutzerkonten, Rollen und Rechte,
- Firmen-, Dokument- und Betriebseinstellungen und die Modulkonfiguration,
- die Nummernkreiskonfiguration,
- Migrationen,
- Benutzer- und Bereinigungsprotokolle,
- Sicherungen.

## Abhängigkeiten und Löschregeln

- **Keine stillen Kaskaden.** Nach der Auswahl prüft der Planer generisch alle Fremdschlüssel (`PRAGMA foreign_key_list`). Jede nicht ausgewählte Zeile, die auf eine zu löschende verweist, blockiert die Ausführung. Das gilt bei `RESTRICT` ebenso wie bei `CASCADE` (würde unbemerkt mitgelöscht) und `SET NULL` (würde unbemerkt verändert). Die Vorschau nennt den fehlenden Bereich.
- **Gesperrte Zeiterfassungstage.** Buchungen, Tagesangaben, Fahrten, Auslagen und Abwesenheiten auf eingereichten oder festgeschriebenen Tagen werden nur zusammen mit der Sperre entfernt, also mit dem Bereich Zeiterfassung für denselben Zeitraum.
- **Dokumente.** Verknüpfungen zu gelöschten Kunden, Ansprechpartnern, Objekten, Angeboten oder Aufträgen werden entfernt. Ein Dokument mit weiterer Verknüpfung bleibt samt Datei erhalten. Ein Dokument, das ohne jede Verknüpfung zurückbliebe, blockiert, solange „Sonstige Geschäftsdokumente“ nicht ausgewählt ist.
- **Objekte (`objects`).** Seit Migration `0055` sind Objekte kundenunabhängig: Kunden und Objekte lassen sich unabhängig voneinander bereinigen. Der Nachweis früherer Kundenbezüge (`object_legacy_customers`, ohne Fremdschlüssel auf Kunden) wird mit dem jeweiligen Kunden bzw. dem Objekt entfernt. Seit Migration `0053` verweisen zwei weitere Tabellen mit `ON DELETE RESTRICT` auf Projekte: der Auftragsprojektverlauf (`order_object_history.previous_object_id`/`new_object_id`) und der gespeicherte Projektkontext von Rapporten (`work_reports.object_id`). Ein Projekt lässt sich deshalb nur bereinigen, wenn auch „Aufträge einschließlich Nachträge“ (enthält den Projektverlauf) und „Rapporte“ ausgewählt sind oder keine solchen Zeilen bestehen. Andernfalls blockiert die Vorschau und nennt den fehlenden Bereich. Das gilt auch für Projekte, die ein Auftrag früher hatte: Der Verlauf verweist weiterhin auf sie.
- **Dateien.** Gelöscht werden nur Dateien, auf die keine verbleibende Zeile mehr verweist. Pfade mit `..`, absolute Pfade oder Rückwärtsschrägstriche blockieren die Ausführung.
- **Leere Verzeichnisse.** Nach dem Löschen entfernt der Dienst die dadurch leer gewordenen Elternverzeichnisse (z. B. `daily-reports/<id>/`) bis unterhalb von `APP_DOCUMENTS_PATH` (Systemaudit F-14). Nie entfernt werden: das Basisverzeichnis selbst, Verzeichnisse außerhalb (Prüfung über `realpath`), symbolische Links und Verzeichnisse mit verbleibendem Inhalt, auch fremden, nicht referenzierten Dateien. Fehler beim Entfernen sind unkritisch und ändern das Ergebnis nicht.
- **Zeitraum.** Vorgänge, die über die Zeitraumgrenze reichen, blockieren statt teilweise gelöscht zu werden. Dazu zählen Korrekturketten, Einreichungen und Verweise von außerhalb.
- **Löschreihenfolge.** Kinder werden vor Eltern gelöscht, auch bei Selbstverweisen wie Revisionen und Korrekturen. Die Fremdschlüssel bleiben dabei aktiv. Die Unveränderlichkeits- und Sperrtrigger für Löschungen lassen nur während einer laufenden Bereinigung (`system_purge_guard`) Löschungen zu. Seit Migration `0083` (Phase 5.7.5) gilt das auch für das Archiv erzeugter Dokumente (`generated_documents`), ausgelöste Bestell-PDFs, abgegebene Angebote, eingereichte Rapporte und abgeschlossene Aufmaße. Alle übrigen Trigger und Prüfungen bleiben wirksam.

## Ablauf und Sicherheitsprüfungen

1. **Auswahl prüfen.** Der Server analysiert die Auswahl und speichert die Vorschau (`system_purge_previews`). Die Vorschau ist 30 Minuten gültig und enthält einen Fingerabdruck über Auswahl, Konflikte, Nummernkreise und den vollständigen Inhalt jeder betroffenen Zeile. Ändert sich die Auswahl im Browser, wird die Vorschau verworfen.
2. **Sicherung erstellen.** Pflicht für jede Vorschau. Gelingt die Sicherung nicht, wird nichts gelöscht.
3. **Ausführen.** Erforderlich sind:
   - das aktuelle Passwort des Administrators (serverseitig mit `password_verify` geprüft),
   - der exakt eingegebene Bestätigungstext `DATEN LÖSCHEN`,
   - die ausdrückliche Bestätigung,
   - eine ungenutzte, gültige Vorschau,
   - eine höchstens 30 Minuten alte, noch vollständig vorhandene Sicherung dieser Vorschau.

   Innerhalb von `BEGIN IMMEDIATE` prüft der Server dann zwei Dinge:
   - Der Inhaltsfingerabdruck der Datenbank entspricht noch der Sicherung, sonst gibt es einen Konflikt (HTTP 409).
   - Der Fingerabdruck der Vorschau ist unverändert.

   Danach löscht er die Zeilen und setzt die Nummernkreise zurück. Anschließend vergleicht er `PRAGMA foreign_key_check` mit dem Stand vor der Löschung. Die Vorschau wird als verwendet markiert, damit ein wiederholter Request keine zweite Löschung auslöst.

   Bei einem Fehler wird die Transaktion vollständig zurückgerollt; das Protokoll erhält den Eintrag `failed`, die Sicherung bleibt erhalten. Dateien werden erst nach erfolgreichem Festschreiben gelöscht. Fehler dabei werden als Hinweis protokolliert.
4. **Protokoll.** Jede Ausführung wird in `system_purge_runs` festgehalten, mit Administrator, Zeitpunkt, Bereichen, Datensatzanzahlen, Sicherung, Ergebnis und Dateihinweisen. Trigger verhindern, dass Einträge geändert oder gelöscht werden.

## Sicherung und Wiederherstellung

Ziel ist `APP_BACKUPS_PATH`, im Docker-Standard `/var/www/data/backups` im persistenten Volume. Das Verzeichnis darf nicht in `APP_DOCUMENTS_PATH` oder `APP_OFFERS_PATH` liegen und diese nicht enthalten. Je Sicherung entsteht `calight-purge-<Datum>-<Zeit>-<ID>/` mit folgendem Inhalt:

- `database.sqlite`: konsistente Kopie über SQLite `VACUUM INTO`. Sie wird mit `PRAGMA integrity_check` geprüft und ihr Inhaltsfingerabdruck mit der Live-Datenbank verglichen.
- `documents/` und `offers/`: vollständige Kopien, jede Datei per SHA-256 geprüft.
- `manifest.json`: Zeitpunkt, Vorschau, Auswahl, Quellpfade, Migrationsstand und Prüfsummen. Zugangsdaten enthält sie nicht.

Vorher prüft der Server Speicherplatz und Schreibrechte. Calight löscht Sicherungen nie.

**Dateirechte und Ablage (Systemaudit F-05):**
- Sicherungen entstehen mit `umask 0077`: Verzeichnisse `0700`, Dateien `0600` (auch Datenbankkopie, Manifest und kopierte Dokumente), lesbar nur für den Webserver-Benutzer (`www-data`). Nach der Erstellung prüft Calight alle Rechte; lassen sie sich nicht einschränken, bricht die Sicherung mit Meldung ab (keine Löschung).
- Ist `APP_BACKUPS_PATH` selbst für Gruppe/andere zugänglich, setzt Calight es auf `0700` oder bricht mit verständlicher Meldung ab.
- Das Verzeichnis darf nie unter `app/public` liegen (`StoragePaths` verhindert den Start); Apache liefert nur `public/` aus.
- **Docker:** `/var/www/data/backups` gehört `www-data` mit `0700` (Image). Bei Bind-Mounts auf dem Host: `chown 33:33 <pfad>/backups && chmod 700 <pfad>/backups` (UID/GID von `www-data` im Image). Sicherungen enthalten die vollständige Datenbank einschließlich Passwort-Hashes und alle Dokumente.
- **Aufbewahrung:** manuell. Nach erfolgreicher Produktivnahme Sicherungen auf ein geschütztes Medium verschieben oder bewusst löschen; Calight löscht sie nie automatisch.

**Wiederherstellung (manuell, keine Automatik):**
1. Calight anhalten (Container stoppen).
2. Die aktuelle Datenbank samt `-wal`/`-shm` beiseitelegen.
3. `database.sqlite` nach `APP_DATABASE_PATH` kopieren.
4. `documents/` und `offers/` an die Pfade aus `manifest.json` zurückkopieren und vorhandene Inhalte vorher sichern.
5. Prüfsummen mit `manifest.json` vergleichen.
6. Calight starten.

## Nummernkreise (Option)

Ohne Option bleiben alle Reservierungen (`assigned_numbers`) und Zählerstände unverändert; gelöschte Nummern werden nie wieder vergeben.

Mit Option, die nur bei vollständiger Bereinigung möglich ist:
- **Zurückgesetzt** wird ein Kreis nur, wenn keine vergebene Nummer mehr zu einem verbleibenden Datensatz gehört.
- **Reservierungen.** Die Reservierungen dieses Kreises werden entfernt.
- **Neuer Zählerstand.** Der Zähler wird auf den kleinsten automatisch vergebenen Wert gesetzt.
- **Konfiguration.** Format, Präfix und Rücksetzmodus bleiben unverändert.
- **Nummernkreisverlauf.** Jeder tatsächlich zurückgesetzte Kreis erhält in derselben Transaktion einen Eintrag in `number_range_history` (ausführender Administrator, Konfigurationsstand vorher/nachher), wie bei einer Änderung in der Nummernkreisverwaltung. Der Verlauf wird nie bereinigt. Hat sich ein Zähler seit der Vorschau geändert, bricht die Bereinigung vollständig ab (Rollback).
- **Vorschau.** Sie zeigt jeden betroffenen Kreis mit altem und neuem Zählerstand bzw. dem Grund, warum er nicht zurückgesetzt wird.

## Produktivstatus

Auf derselben Seite lässt sich der Produktivstatus aktivieren, mit Passwort und dem Bestätigungstext `PRODUKTIVBETRIEB` (`system_production_status`). Danach ist die Datenbereinigung dauerhaft gesperrt:
- in der Oberfläche,
- im Dienst,
- in der Datenbank selbst: Ein Trigger verhindert das Setzen von `system_purge_guard`.

Trigger verhindern Ändern und Löschen des Status. Eine Rücknahme über die Anwendung gibt es nicht.

## Kontakte (seit Phase 4.1)

Bereich „Kontakte“ (Stammdaten): `contacts`, `contact_relations`, `contact_events`, `contact_migration_map`, `contact_photos` (seit Phase 4.2; Vorschaudateien unter `documents/contact-photos/` werden mit entfernt). Kunden- und Lieferantenrollen verweisen auf Kontakte; der Bereich ist daher nur zusammen mit „Kunden“ und „Lieferanten“ ausführbar (sonst Konflikt in der Vorschau). Wird nur „Kunden“ bereinigt, bleiben die Kontakte als eigenständige Stammdaten erhalten. Dokumentverknüpfungen mit Ziel „Ansprechpartner“ verweisen auf `contacts`. Kontaktbücher, Buchrechte, CardDAV-Verbindungen und Kontaktmigrationsläufe bleiben immer erhalten.

## Hinweis Phase 4.5

Die Konsolidierung hat keine Tabellen hinzugefügt oder entfernt. `0002_cleanup` hat die leeren Alttabellen `customer_contacts` und `customer_addresses` entfernt; sie gehören nicht mehr zum Bereich „Kunden“. Die eingefrorenen Altspalten in `customers`/`suppliers` werden weiterhin mit ihrem Bereich bereinigt.

Seit Migration `0063` gehören objektbezogene Ansprechpartner (`object_contacts`) zum Bereich „Objekte“. Werden Kontakte bereinigt, entfallen auch ihre Objektzuordnungen (in der Vorschau aufgeführt); die Objekte selbst bleiben erhalten.
