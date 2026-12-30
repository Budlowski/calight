# Datenbankmigrationen und Grundmigration (Calight 1.0.0)

## 1. Überblick

Bis zur Konsolidierung vor 1.0.0 bestand das Schema aus 85 Entwicklungsmigrationen, von `0001_foundation` bis `0085_objects_naming`. Seitdem gibt es eine Grundmigration: `app/migrations/0001_initial.sql`. Sie erzeugt auf einer leeren Datenbank exakt dasselbe Schema und dieselben Startdaten wie die frühere Kette. Sie ist seit der Umstellung der Entwicklungsinstanz auf OMV **eingefroren**.

Die erste reguläre Folgemigration `0002_cleanup` entfernt danach die verbliebenen Altstrukturen (Abschnitt 8). Neue Installationen führen beide nacheinander aus; übernommene Entwicklungsdatenbanken erhalten `0002_cleanup` mit dem nächsten `migrate`.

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
| `contact_migration_runs` | Vermerk „Umschaltung auf das Kontaktmodell erfolgt“; historischer Nachweis. Die Startsperre (`MaintenanceGate`) stützt sich seit `0002_cleanup` nicht mehr darauf, sondern auf `0001_initial` in `schema_migrations` |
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

**Blieben mit der Konsolidierung, weil sie zum Schema gehören oder zur Laufzeit gelesen werden:**
- die eingefrorenen Alttabellen (`customer_contacts`, `customer_addresses`); inzwischen mit `0002_cleanup` entfernt (Abschnitt 8);
- `object_legacy_customers` (Anzeige früherer Kundenbezüge am Objekt);
- die Herkunftszuordnung `contact_migration_map` und der Umschaltvermerk;
- die Startsperre `MaintenanceGate`. Sie greift bei nicht eingerichteter Datenbank und, seit `0002_cleanup`, auch bei einem noch nicht übernommenen Entwicklungsstand.

**Bleibt ebenfalls:** Die Lesekompatibilität historischer Angebotsdateien und Dokument-Snapshots, z. B. `projectId` → `objectId` und `projectNumber` → `objectNumber`, ist unverändert.

Die Sperrdatei `database/app.sqlite.contacts-migrate.lock` und eine frühere Sicherungsablage `backups/database/` auf dem Host werden nicht mehr benutzt. Sie können von Hand entfernt werden; Calight löscht sie nicht.

## 8. Folgemigration `0002_cleanup`

Erste reguläre Migration nach der eingefrorenen Grundmigration. Sie ändert keine Fachlogik und läuft wie jede Migration in einer einzigen Transaktion, mit `-- calight:foreign-keys-off` für die Tabellenneubauten. Vor dem Abschluss prüft der Migrator `foreign_key_check`.

### Was sie entfernt

| Struktur | Ursprung | Heute | Bei der Migration vorausgesetzt |
|---|---|---|---|
| `customer_contacts`, `customer_addresses` mit Index und je 3 Schreibschutz-Triggern | Ansprechpartner und Anschriften vor 4.1/4.2 | seit der Kontaktübernahme eingefroren, nirgends gelesen | Tabellen leer |
| `objects.contact_id` (Fremdschlüssel auf `customer_contacts`) | Objekt-Ansprechpartner vor 4.5 | per Trigger immer `NULL`; Objekt-Ansprechpartner stehen in `object_contacts` | alle Werte `NULL` (der Trigger erzwingt das ohnehin) |
| `daily_reports.labor_assigned_at`, `labor_assigned_by_user_id` | Übernahme von Tagesberichten ohne Auftrag (0035) | nie gelesen oder geschrieben | alle Werte `NULL` |
| `offers.latest_revision` | Revisionszähler der ersten Angebotsversion | nie beschrieben; Revisionen über `revision_number`, `revision_root_id`, `previous_revision_id` | alle Werte 0 |
| `idx_service_components_template`, `idx_purchase_order_documents_order`, `idx_contact_remote_book` | — | jeweils durch einen UNIQUE-Index mit derselben führenden Spalte abgedeckt | — |

Neu gebaut werden `objects` und `daily_reports`: neue Tabelle anlegen, alle Zeilen mit unveränderten IDs kopieren, Anzahl prüfen, alte Tabelle löschen, umbenennen. Danach werden alle Indizes und Trigger wörtlich neu angelegt. Das gilt auch für die drei Sperrtrigger von `daily_report_time_entries`, die auf `daily_reports` verweisen. Nur die Trigger `objects_model_insert/update` verlieren die Bedingung auf die entfernte Spalte `contact_id`. Alle Fremdschlüssel, die auf diese Tabellen verweisen, bleiben bestehen.

### Abbruch statt Teiländerung

Die Migration nimmt nicht an, dass die Altstrukturen leer sind. Sie prüft das zu Beginn. Enthält eine der Strukturen Daten, die nicht verlustfrei entfernt werden können, bricht sie mit einer der folgenden Meldungen ab:

```
CHECK constraint failed: calight_0002_customer_contacts_not_empty
CHECK constraint failed: calight_0002_customer_addresses_not_empty
CHECK constraint failed: calight_0002_objects_contact_id_in_use
CHECK constraint failed: calight_0002_daily_reports_labor_assigned_in_use
CHECK constraint failed: calight_0002_offers_latest_revision_in_use
CHECK constraint failed: calight_0002_copy_incomplete
```

Der Migrator verwirft dann die gesamte Transaktion. Schema, Daten und `schema_migrations` bleiben unverändert, die Startsperre bleibt aus. Eine solche Datenbank bitte nicht von Hand anpassen. Sie ist ein Fall für eine Klärung im Einzelfall.

### Nummernkreis „Objekte“

Das Standardpräfix ist jetzt `OB` statt `PR`, das noch aus „Projekt“ stammt. Die eingefrorene Grundmigration legt weiterhin `PR` an. `0002_cleanup` ändert es auf `OB`, aber nur, wenn der Nummernkreis nachweislich unberührt ist:
- Präfix `PR`;
- Zähler 1, kein Zeitraum;
- nie geändert (`updated_at = created_at`), auch nicht durch die Datenbereinigung;
- keine Historie;
- kein Objekt vorhanden.

Damit erhalten neue Installationen `OB`. Bestehende Nummernkreise, eigene Präfixe, ein bereits verwendetes `PR` und alle vergebenen Objektnummern bleiben unverändert.

### Bewusst erhalten

| Struktur | Grund |
|---|---|
| `contact_migration_runs` (Entwicklungsdatenbank: 3 Läufe) | historischer Nachweis der Kontaktübernahme 4.1 mit Zählungen. Eine operative Abhängigkeit gibt es nicht mehr: `MaintenanceGate` prüft `schema_migrations`. Nur noch die Übernahme eines Entwicklungsstands verlangt den Umschaltvermerk. |
| `contact_migration_map` (Entwicklungsdatenbank: 4 Zuordnungen) | Herkunftsnachweis alter Kunden, Lieferanten und Ansprechpartner. Er schützt übernommene Kontakte vor dem physischen Löschen (`ContactRepository::references`). Eine eigene Archivablage wäre neue Architektur ohne Nutzen. |
| Eingefrorene Stammdatenspalten in `customers` (Name, Anschrift, Kommunikation) und `suppliers` (`name`, `contact`, Anschrift) | Bei übernommenen Datensätzen enthalten sie die Originalwerte vor 4.1. Ein verlustfreier Erhalt an anderer Stelle lässt sich in SQL nicht nachweisen: Die Kontakte können seitdem bearbeitet worden sein, und die Prüfsummen in `contact_migration_map` beziehen sich auf den Quelldatensatz. Bei neuen Datensätzen sind sie per Trigger leer. |
| `customers.customer_type` | wird geschrieben (`NOT NULL`, CHECK), nicht mehr gelesen; maßgeblich ist `contacts.kind`. Entfernen verlangt einen Neubau von `customers` (zahlreiche abhängige Tabellen) ohne fachlichen Gewinn. |
| `customers.copied_from_id` | immer `NULL` (Kopierfunktion entfallen), aber Fremdschlüssel auf sich selbst; dieselbe Abwägung wie bei `customer_type` |
| `order_billing_history.source_status_history_id`, Kennzeichnung `legacy`/`migrate` im kaufmännischen Abschluss | historische Abschlussinformation (Entwicklungsdatenbank: 1 Abschlussmigration mit Herkunftsverweis) |
| `object_legacy_customers` | Anzeige früherer Kundenbezüge am Objekt |

### Umstellung der Entwicklungsinstanz auf OMV

Auf OMV gibt es kein Git. Den Code-Stand bringt die SMB-Freigabe mit. Der Container bindet ihn live ein. Bis zum `migrate` läuft der neue Code auf dem Stand `0001_initial`; das ist zulässig, weil er die entfernten Strukturen nicht mehr verwendet.

```bash
C="docker exec -u www-data -w /var/www/app kalkulationssoftware"

# 1. Prüfung und Tests (neuer Stand)
$C sh bin/check.sh

# 2. Gesamtsicherung vor der Migration und ihre Prüfung
$C php bin/console backup:create --reason=vor-0002
$C php bin/console backup:list
$C php bin/console backup:verify /var/www/data/backups/full/<Name aus backup:list>

# 3. Migration
$C php bin/console migrate                 # „0002_cleanup“ angewendet
$C php bin/console migrate                 # „Keine offenen Migrationen.“

# 4. Abnahme
$C php bin/console db:verify               # ohne Befund
$C php bin/console documents:verify        # alle Dokumente bestätigt
$C php bin/console backup:create --reason=nach-0002
$C php bin/console backup:verify /var/www/data/backups/full/<neuer Name>
$C php bin/console backup:verify /var/www/data/backups/full/calight-backup-20261229-134714-90be70   # Stand 0085: weiter prüfbar
# Stichprobe im Browser: Objekt, Tagesbericht, Angebot, Kontakt, Datenbereinigung (Vorschau)
```

### Rückweg

**Abbruch in Schritt 3:** Es wurde nichts verändert. Bitte die Meldung notieren und klären; nichts manuell ändern.

**Nach Schritt 3:**
1. Container stoppen.
2. `database/app.sqlite` beiseitelegen (umbenennen, nicht löschen).
3. `database.sqlite` aus der Sicherung `vor-0002` als `database/app.sqlite` kopieren, ohne `-wal`/`-shm`-Dateien. Eigentümer: `chown 33:33`.
4. Auf dem Entwicklungsrechner den Code-Stand vor `0002_cleanup` auschecken: `git checkout bb6e41a`.
5. Container starten und `db:verify` ausführen.

Änderungen nach der Sicherung gehen dabei verloren.

## 9. Folgemigration `0003_time_entries_dst` (Zeitumstellung, OPS-014)

Zeitblöcke mit Beginn und Ende zählen seit 1.0.0-rc.1 die **tatsächlich verstrichene Zeit** in der Zeitzone der Installation (`APP_TIMEZONE`, Standard Europe/Berlin):

| Nachtschicht 22:00–06:00 | Brutto |
|---|---|
| gewöhnliche Nacht | 8 h |
| Nacht der Umstellung auf Sommerzeit (letzter Sonntag im März) | 7 h |
| Nacht der Umstellung auf Winterzeit (letzter Sonntag im Oktober) | 9 h |

Regeln (`TimeTrackingService::elapsedMinutes`, gleiche Vorschau in Büro und mobil):
- Netto = verstrichene Zeit − Pause.
- Nicht existierende Uhrzeiten (02:00–02:59 bei der Umstellung auf Sommerzeit) werden bei der Erfassung abgelehnt.
- Mehrdeutige Uhrzeiten (02:00–02:59 bei der Umstellung auf Winterzeit) gelten als ihr **erstes** Auftreten (noch Sommerzeit).
- Reine Dauerbuchungen (Tagesberichte und Rapporte ohne Uhrzeiten) bleiben unverändert; ergänzte Uhrzeiten müssen zur Berichtsdauer passen, gemessen an der verstrichenen Zeit.
- Überschneidungen und die Aufteilung auf Kalendertage werden auf der realen Zeitachse berechnet.

Die Grundmigration verlangte per Tabellenprüfung Netto + Pause = Wanduhrdauer. `0003_time_entries_dst` baut `time_entries` deshalb mit einer Prüfung neu auf, die zusätzlich genau ±60 Minuten zulässt; Daten, IDs, Fremdschlüssel, Indizes und Sperr-Trigger bleiben unverändert (`TimeEntriesDstMigrationTest`).

**Bestand:** Bestehende Buchungen werden nicht neu berechnet. Vor der Änderung nach Wanduhr gespeicherte Blöcke in einer Umstellungsnacht bleiben gültig (die Freigabeprüfung akzeptiert beide Rechenweisen); festgeschriebene Zeiträume, Stundenzettel und Abrechnungen ändern sich nicht. Wer eine solche Altbuchung korrigieren will, bearbeitet sie in einem wieder geöffneten Zeitraum; beim Speichern gilt die neue Rechnung.

**Update:** `migrate` sichert bestehende Installationen vor `0003` automatisch (Anlass `vor-migration`, BAK-002).

## 10. Folgemigration `0004_offer_handover_date` (tatsächliches Abgabedatum, 1.0.0-rc.2)

Abgegebene Angebote und Nachträge erhalten ein fachliches **Abgabedatum**, getrennt vom technischen Festschreibungszeitpunkt:

| Spalte | Bedeutung | änderbar |
|---|---|---|
| `offers.submitted_at` | Zeitpunkt der Festschreibung (Snapshot, Archiv-PDF, Prüfsumme) | nie |
| `offers.document_date` | Dokumentdatum im PDF, Grundlage der Gültigkeit | nie |
| `offers.handed_over_on` (neu, `Y-m-d`) | tatsächliche Abgabe an den Kunden | beim Abgeben erfasst, danach über „Abgabedatum korrigieren“ |

- Additiv: `ALTER TABLE offers ADD COLUMN handed_over_on` (Formatprüfung), neue Tabelle `offer_handover_corrections` (altes und neues Datum, Grund, Benutzer, Zeitpunkt) und ein Trigger, der ein Abgabedatum nur bei abgegebenen Ständen zulässt. Kein Tabellenneuaufbau, keine Datenänderung.
- **Bestand:** Bestehende Zeilen behalten `NULL`; maßgeblich ist dann wie bisher das Kalenderdatum von `submitted_at` in der Zeitzone der Installation (`OfferService::handoverDate`). Die Sortierung der Angebotsliste nutzt dafür die ersten zehn Zeichen von `submitted_at` (mit Ortszeit-Versatz gespeichert).
- **Grenzen der Korrektur** (serverseitig, `offers.write`): gültiges Datum, nicht in der Zukunft, nicht vor dem Abgabedatum des vorherigen und nicht nach dem des folgenden abgegebenen Stands der Kette, bei angenommenen oder abgelehnten Ständen nicht nach der Entscheidung und nicht nach dem Datum eines daraus entstandenen Auftrags. Keine neue Revision.
- Maßgeblich für: Angebotsübersicht (Spalte und Sortierung „Abgegeben“), Angebotslisten an Kunde und Objekt, Angebotskopf, Dashboard (offene Vorgänge, „wartet auf Entscheidung“, Alter des ältesten Angebots).
- Tests: `OfferHandoverDateTest`, `DashboardTest::testOfferAgeUsesTheActualHandoverDate`.

**Update:** `migrate` sichert bestehende Installationen vor `0004` automatisch (Anlass `vor-migration`, BAK-002).

**Rückweg:** Über die Sicherung `vor-migration` mit dem vorherigen Image (`docs/production.md` Abschnitt 7); seither erfasste Daten gehen dabei verloren. Ein Image ohne `0004` (1.0.0-rc.1) startet auf der migrierten Datenbank zwar und ignoriert die neue Spalte (neue Abgaben erhalten `NULL`, die Protokolltabelle bleibt unberührt), aber `backup:create` lehnt die Datenbank ab und `db:verify` meldet den Migrationsstand als Warnung (Exitcode 1). Ein Imagewechsel ohne Wiederherstellung ist deshalb kein zulässiger Rückweg.
