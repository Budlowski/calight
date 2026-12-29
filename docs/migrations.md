# Datenbankmigrationen und Grundmigration (Calight 1.0.0)

## 1. Überblick

Bis zur Konsolidierung vor 1.0.0 bestand das Schema aus 85 Entwicklungsmigrationen, von `0001_foundation` bis `0085_objects_naming`. Seitdem gibt es eine einzige Grundmigration: `app/migrations/0001_initial.sql`. Sie erzeugt auf einer leeren Datenbank exakt dasselbe Schema und dieselben Startdaten.

| Begriff | Bedeutung |
|---|---|
| Grundmigration | `0001_initial`: vollständiges Schema und Startdaten, keine Geschäfts- oder Beispieldaten |
| Entwicklungsstand | Datenbank mit den Migrationen 0001–0085 in `schema_migrations` |
| Quell-Git-Stand | Commit `f1efcb8`, lokal markiert als Tag `legacy-migrations-0085`; letzter Stand mit den 85 Migrationsdateien |
| Übernahme | `db:adopt-baseline`: ersetzt nach Prüfung die 85 Einträge in `schema_migrations` durch `0001_initial` |

**Regeln ab 1.0.0:**
- Veröffentlichte Migrationen sind unveränderlich.
- Jede Schemaänderung kommt als neue Migration `0002_…`, `0003_…` usw.
- Die Migrationen laufen nacheinander in je einer Transaktion. Die Markierung `-- calight:foreign-keys-off` ist für Tabellenneubauten weiter möglich.
- `migrate` verweigert einen Entwicklungsstand (Meldung `calight_legacy_baseline`, Exitcode 2). Eine solche Datenbank wird nie stillschweigend weitermigriert.

## 2. Inhalt der Grundmigration

Die Grundmigration ist aus einer leeren Datenbank nach 0001–0085 erzeugt. Die Definitionstexte stammen wörtlich aus `sqlite_master`.

**Reihenfolge:**
1. 95 Tabellen; `schema_migrations` legt der Migrator selbst an, `sqlite_sequence` entsteht automatisch.
2. Startdaten.
3. 309 Indizes.
4. 170 Trigger in ursprünglicher Erstellungsreihenfolge. Das ist wichtig, denn SQLite führt Trigger in dieser Reihenfolge aus.

Sichten enthält das Schema nicht.

**Startdaten:**

| Daten | Inhalt |
|---|---|
| `number_ranges` | 16 Nummernkreise mit Präfixen, Formaten und Startzählern wie bisher, z. B. Kunden ab 10003, Lieferanten ab 70001 |
| `trailing_texts` | 5 feste Nachtextbausteine |
| `document_settings` | leere Firmenangaben mit Standardwerten |
| `operational_settings` | `time_tracking.times_optional = 1` |
| `contact_books`, `contact_book_permissions` | lokales Standardkontaktbuch „Calight“ (zufällige ID je Installation), Büro mit Schreibrecht |
| `contact_migration_runs` | Vermerk „Umschaltung auf das Kontaktmodell erfolgt“, auf den sich die Startsperre stützt (`MaintenanceGate`) |
| `sqlite_sequence` | Zählerstand wie bisher |

Rollen und Berechtigungen sind im Code definiert (`Security\RolePermissions`); dafür gibt es keine Startdaten in der Datenbank.

## 3. Nachweis: alte Kette gegen Grundmigration

Der Vergleich ist mit einem Befehl reproduzierbar. Er baut zwei leere Datenbanken im Speicher:
- **A** mit den Migrationen 0001–0085 aus dem Quell-Git-Stand;
- **B** mit `0001_initial`.

Verglichen werden:
- jeder Eintrag in `sqlite_master` (Tabellen, Indizes, Sichten, Trigger) samt Definitionstext;
- Spalten (`table_xinfo`, mit Typen, Standardwerten und NOT NULL), Fremdschlüssel und Indexlisten je Tabelle;
- die Ausführungsreihenfolge der Trigger;
- alle Startdaten.

```bash
cd /srv/dev-disk-by-uuid-ae80280b-9d9b-462e-8530-78a566de4a65/DOCKER/APPDATA/Kalkulationssoftware
rm -rf /tmp/calight-legacy && mkdir /tmp/calight-legacy
git archive legacy-migrations-0085 app/migrations | tar -x -C /tmp/calight-legacy
docker cp /tmp/calight-legacy/app/migrations kalkulationssoftware:/tmp/calight-legacy-migrations
docker exec -u www-data -w /var/www/app kalkulationssoftware php bin/console db:baseline-compare --legacy=/tmp/calight-legacy-migrations
docker exec kalkulationssoftware rm -rf /tmp/calight-legacy-migrations
```

Erwartet wird „Ergebnis: identisch.“ mit Exitcode 0.

**Ergebnis der lokalen Prüfung** (SQLite 3.55, isolierte Datenbanken, 29.12.2026):
- Schema identisch: 429 Objekte, Spalten, Fremdschlüssel, Indexlisten und Triggerreihenfolge.
- Startdaten identisch bis auf die bewusst ausgeblendeten Werte unten.

**Unterschiede und ihre Begründung:**

| Unterschied | Grund |
|---|---|
| Zeitpunkte `created_at`/`updated_at` der Startdaten | Sie werden bei der Installation gesetzt, wie bisher (`CURRENT_TIMESTAMP` bzw. `strftime(…'now')`) |
| ID des Standardkontaktbuchs und des Umschaltvermerks | Zufällig je Installation, wie bisher in 0056/0057 |
| Inhalt von `schema_migrations` | A: 85 Einträge, B: `0001_initial` |

Zwei Neuinstallationen mit den alten Migrationen unterscheiden sich in genau diesen Werten ebenfalls. Fachliche oder strukturelle Unterschiede gibt es nicht.

## 4. Übernahme einer Entwicklungsdatenbank (`db:adopt-baseline`)

**Ohne `--confirm`:** Der Befehl prüft nur und ändert nichts. Die Prüfung umfasst:
1. **Migrationsstand:** genau die 85 Entwicklungsmigrationen.
   - Fehlende Einträge führen zur Ablehnung; der Altstand muss zuerst mit dem Quell-Git-Stand vollständig migriert werden.
   - Unbekannte Einträge führen ebenfalls zur Ablehnung.
2. **Integrität:** `PRAGMA integrity_check` und `foreign_key_check`.
3. **Schema:** exakter Vergleich mit einer Referenzdatenbank im Speicher aus `0001_initial`, wie in Abschnitt 3.
4. **Startdaten, auf die sich die Anwendung verlässt:** alle Nummernkreise, genau ein Standardkontaktbuch, Dokumenteinstellungen, Umschaltvermerk. Inhalte, die der Betrieb geändert hat (Präfixe, Zähler, Texte), bleiben unberührt.

**Mit `--confirm`:**
1. Gesamtsicherung mit dem Anlass `vor-baseline` (`backup:create`, einschließlich Prüfung).
2. In einer Transaktion `BEGIN IMMEDIATE`:
   - erneute Prüfung;
   - Inhaltsfingerabdruck aller Tabellen außer `schema_migrations`;
   - die 85 Einträge löschen und `0001_initial` eintragen;
   - Fingerabdruck und Schema erneut vergleichen.

   Weicht etwas ab, wird die Übernahme vollständig zurückgerollt.

Geändert wird ausschließlich `schema_migrations`. Die Übernahme ist einmalig: Ein zweiter Aufruf meldet „bereits übernommen“.

## 5. Gesamtsicherungen aus dem Entwicklungsstand

Sicherungen mit dem vollständigen Entwicklungsstand bleiben prüf- und wiederherstellbar, z. B. `calight-backup-20261229-134714-90be70`.

- **`backup:verify`:** Statt eines Fehlers erscheint der Hinweis „Sicherung aus der Entwicklungszeit … `db:adopt-baseline --confirm`“.
- **`backup:restore`:** Die Wiederherstellung in eine leere Installation läuft wie bisher. Anschließend nennt sie die nächsten Schritte: `db:adopt-baseline --confirm`, `migrate`, `db:verify`, `documents:verify`.
- **Sicherungen mit unvollständigem Entwicklungsstand** (weniger als 0001–0085) lehnt die neue Version ab (Exitcode 5). Sie lassen sich mit dem Quell-Git-Stand wiederherstellen:
  1. `git worktree add /tmp/calight-0085 legacy-migrations-0085`;
  2. aus diesem Stand ein Image bauen und darin wiederherstellen;
  3. dort `migrate` bis 0085 ausführen;
  4. neue Gesamtsicherung erstellen;
  5. diese wie oben übernehmen.

## 6. Umstellung der Entwicklungsinstanz auf OMV

**Wichtig vorab:** Die Entwicklungsinstanz `kalkulationssoftware` bindet `app/` live ein. Mit dem neuen Git-Stand läuft dort sofort der neue Code.
- Die Anwendung arbeitet unverändert weiter, weil das Schema identisch ist.
- Bis zur Übernahme verweigert `migrate` den Dienst (Exitcode 2). Neue Migrationen gibt es derzeit aber keine.

```bash
C="docker exec -u www-data -w /var/www/app kalkulationssoftware"

# 0. Ausgangslage festhalten (nur lesend)
cd /srv/dev-disk-by-uuid-ae80280b-9d9b-462e-8530-78a566de4a65/DOCKER/APPDATA/Kalkulationssoftware
git log --oneline -1; git tag -l legacy-migrations-0085
$C php bin/console db:verify
$C php bin/console documents:verify

# 1. Tests (neuer Stand)
$C php tests/run.php

# 2. Nachweis alte Kette = Grundmigration (Abschnitt 3)
#    … db:baseline-compare … → „Ergebnis: identisch.“

# 3. Übernahme prüfen (ändert nichts)
$C php bin/console db:adopt-baseline

# 4. Übernahme ausführen (erstellt zuerst die Gesamtsicherung „vor-baseline“)
$C php bin/console db:adopt-baseline --confirm
$C php bin/console backup:list

# 5. Abnahme
$C php bin/console migrate                 # „Keine offenen Migrationen.“
$C php bin/console db:verify               # ohne Fehler
$C php bin/console documents:verify        # alle Dokumente bestätigt
$C php bin/console db:adopt-baseline       # „bereits … Grundmigration“, Exitcode 0
# Stichprobe im Browser: Anmeldung, Angebot, Auftrag, Rechnung, archiviertes PDF

# 6. Alte Entwicklungssicherung weiterhin prüfbar
$C php bin/console backup:verify /var/www/data/backups/full/calight-backup-20261229-134714-90be70
```

Optional, empfohlen: Wiederherstellungsprobe mit dieser alten Sicherung in einer dritten Instanz nach `docs/backup.md` Abschnitt 9, danach in der Probeinstanz `db:adopt-baseline --confirm`, `migrate` und `db:verify`.

### Rückweg

**Vor Schritt 4:** Nichts wurde verändert. Für den alten Code genügt es, den vorherigen Git-Stand auszuchecken, z. B. `git checkout legacy-migrations-0085`. Das ist nur nötig, wenn der neue Code verworfen werden soll.

**Nach Schritt 4:** Nur `schema_migrations` wurde geändert. Zwei Wege:
1. **Weiter mit dem neuen Code:** Es ist nichts zu tun. Die Daten sind unverändert.
2. **Zurück zum alten Code:**
   1. Container stoppen.
   2. `database/app.sqlite` beiseitelegen (umbenennen, nicht löschen).
   3. `database.sqlite` aus der Sicherung `…/backups/full/<vor-baseline-Sicherung>/` als `database/app.sqlite` kopieren und keine `-wal`/`-shm`-Dateien übernehmen. Eigentümer: `chown 33:33`.
   4. `git checkout legacy-migrations-0085`, Container starten, `db:verify` ausführen.

   Änderungen, die nach der Sicherung gemacht wurden, gehen dabei verloren. Den Weg also nur unmittelbar nach der Übernahme gehen.

## 7. Entfallene Übergangslogik

**Entfallen:**
- `ContactMigrationService` (Kontaktübernahme 4.1);
- die Befehle `contacts:migrate`, `contacts:status`, `contacts:backup` samt `DatabaseBackup` und der Sperrdatei `app.sqlite.contacts-migrate.lock`;
- die geführte Unterbrechung von `migrate` vor 0057;
- die Tests, die nur Übergänge zwischen alten Migrationsständen prüften:
  - `ContactMigrationTest`, `ObjectMigrationTest`, `OrderBillingMigrationTest`;
  - je ein Altstand-Test in `InvoiceTest`, `PurchaseOrderTest`, `TimeApprovalTest`, `CostCenterTest`, `PermissionsAndLocksTest`;
  - zwei Altstand-Tests in `TimeTrackingTest`.

  Ihre strukturellen Zusagen an das Endschema prüft jetzt `BaselineMigrationTest`: Sperrtrigger, entfernte Alttabellen und -spalten, Indizes, Kostenstellenspalten.

**Bleiben, weil sie zum Schema gehören oder zur Laufzeit gelesen werden:**
- die eingefrorenen Alttabellen (`customer_contacts`, `customer_addresses`; Schreibschutz per Trigger, Bereinigung über die Datenbereinigung) und `object_legacy_customers` (Anzeige früherer Kundenbezüge am Objekt);
- die Herkunftszuordnung `contact_migration_map`;
- der Umschaltvermerk;
- die Startsperre `MaintenanceGate`. Sie greift jetzt bei nicht eingerichteter Datenbank.

Eine Entfernung dieser Tabellen wäre eine eigene, destruktive Folgemigration. Sie ist im Release-Audit als Vorschlag geführt.

**Bleibt ebenfalls:** Die Lesekompatibilität historischer Angebotsdateien und Dokument-Snapshots, z. B. `projectId` → `objectId` und `projectNumber` → `objectNumber`, ist unverändert.

Die Sperrdatei `database/app.sqlite.contacts-migrate.lock` und eine frühere Sicherungsablage `backups/database/` auf dem Host werden nicht mehr benutzt. Sie können von Hand entfernt werden; Calight löscht sie nicht.
