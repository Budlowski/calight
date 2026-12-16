# Calight – Konzept: Einheitliche Kontaktverwaltung mit lokalen und CardDAV-Kontaktbüchern

**Stand:** 16.12.2026 · **Status:** Fachliche und technische Konzeption, **nicht implementiert**.
Grundlage: Code und Migrationen bis `0055` (kundenunabhängige Objekte), `AGENTS.md`, `docs/ROADMAP.md`, `docs/ui-guidelines.md`, `docs/system-purge.md`, `docs/master-data-json.md`.

> Dieses Dokument ersetzt die bisherige Planung in `ROADMAP.md`, Phase 4 („CardDAV lesend, manuelle Kontaktübernahme, keine allgemeine lokale Kontaktverwaltung“). Die Roadmap ist bei Freigabe dieses Konzepts anzupassen (siehe Abschnitt 17).

---

## Inhalt

1. Ausgangssituation und Bestandsaufnahme
2. Verbindliche fachliche Grundregeln
3. Architekturübersicht
4. Datenbankschema
5. vCard-Feldmodell und Kompatibilitätsstrategie
6. CardDAV-Lese- und Schreibabläufe
7. Berechtigungskonzept
8. Kunden- und Lieferantenrollen
9. Ansprechpartner- und Unternehmensbeziehungen
10. Migration bestehender Daten
11. Datenbereinigung und Historisierung
12. UI-/UX-Konzept
13. API-Konzept
14. Fehler- und Konfliktbehandlung
15. Sicherheitsrisiken und Gegenmaßnahmen
16. Teststrategie
17. Offene Fragen und notwendige Entscheidungen
18. Entwicklungsphasen

---

## 1. Ausgangssituation und Bestandsaufnahme

### 1.1 Tabellen (Schema nach Migration `0055`)

| Tabelle | Inhalt | Besonderheiten |
|---|---|---|
| `customers` | Kunde = Stammdatensatz mit Name, **einer** Hauptanschrift, **einer** E-Mail, **einer** Telefonnummer, Website, USt-ID, Notizen, `active`, `customer_type` (`private`/`company`), `customer_number` (UNIQUE NOCASE) | `copied_from_id` (Selbstverweis, SET NULL) |
| `customer_contacts` | Ansprechpartner je Kunde: Anrede, Vor-/Nachname, Funktion, E-Mail, Telefon, Mobil, Sortierung | `customer_id` **ON DELETE CASCADE** |
| `customer_addresses` | Weitere Anschriften je Kunde, Typ `invoice`/`site`/`other`, Bezeichnung | `customer_id` **ON DELETE CASCADE** |
| `suppliers` | Lieferant = Name, Freitext `contact` (mehrzeilig, wird im Bestell-PDF als Empfängerzeilen gedruckt), Anschrift, `supplier_number` (UNIQUE NOCASE), `customer_number` (= unsere Kundennummer beim Lieferanten), `active` | Teil der Stammdaten (Artikelstamm, JSON-Austausch) |
| `projects` | seit `0055` **kundenunabhängige Objekte**; `customer_id`, `contact_id`, `customer_name` sind per Trigger dauerhaft leer | `project_legacy_customers` sichert frühere Kundenbezüge als Text |

### 1.2 Fremdschlüssel auf Kunden, Lieferanten und Ansprechpartner

| Referenz | Ziel | Löschregel |
|---|---|---|
| `offers.customer_id` | `customers` | RESTRICT |
| `orders.customer_id` | `customers` | RESTRICT |
| `work_reports.customer_id` | `customers` | RESTRICT |
| `daily_reports.customer_id` (nullable seit `0041`) | `customers` | RESTRICT |
| `material_requests.customer_id` (nullable) | `customers` | RESTRICT |
| `projects.customer_id` / `projects.contact_id` | `customers` / `customer_contacts` | RESTRICT / SET NULL (seit `0055` immer NULL) |
| `customer_contacts.customer_id`, `customer_addresses.customer_id` | `customers` | **CASCADE** |
| `purchase_orders.supplier_id` | `suppliers` | RESTRICT |
| `cost_items.supplier_id` | `suppliers` | RESTRICT |
| `attachment_links (target_type='customer'/'contact', target_id)` | `customers` / `customer_contacts` | polymorph, **ohne** Fremdschlüssel |
| `assigned_numbers (entity_type='customer'/'supplier', entity_id)` | `customers.id` / `suppliers.id` | polymorph, ohne Fremdschlüssel |

### 1.3 Nutzung im Code

- **Live-Joins:** Kundennamen und -anschriften werden an rund 20 Stellen live aus `customers` gelesen (`OfferRepository`, `OrderRepository`, `WorkReportRepository`, `DailyReportRepository`, `MeasurementRepository`, `MaterialRequestRepository`, `DocumentRepository`, `AttachmentRepository`, `TimeTrackingRepository`, `OfferPdfService` u. a.). Der Angebotsdruck übernimmt Empfänger und Anschrift live aus `customers`, bis das Angebot abgegeben und als PDF archiviert ist.
- **Ansprechpartner:** `OrderRepository` liefert für die mobile Auftragsansicht bis zu fünf `customer_contacts` des Auftragskunden. `work_reports.contact_person` ist Freitext (kein Verweis). Angebote kennen keinen Ansprechpartner.
- **Lieferanten:** `PurchaseOrderService` schreibt beim Auslösen `purchase_orders.supplier_snapshot` (JSON mit Name, Nummer, `contact`, Anschrift, unserer Kundennummer). Bestell-PDFs drucken aus dem Snapshot. `MasterDataService`/`MasterDataRepository` verwalten Lieferanten im Stammdatenbereich mit JSON-Import/-Export (`docs/master-data-json.md`).
- **Snapshots und Archive:** Abgegebene Angebote (`snapshot.json`, `submitted.pdf`), Auftragsgrundlagen (`basis_json`), festgeschriebene Rapporte, Aufmaße, Tagesberichte und Stundennachweise sind unveränderlich. Sie enthalten Kundendaten nur im archivierten PDF beziehungsweise als Kunden-ID, nicht als eigene Datenkopie.
- **Nummernkreise:** `customer` und `supplier` (Format `{NR}`), Vergabe über `NumberRangeRepository`, Reservierung in `assigned_numbers` mit `entity_id = customers.id/suppliers.id`, Änderungen in `number_range_history` (`0054`).
- **Rechte:** feste Rollen `admin`, `office`, `technician` (`RolePermissions`). `customers.read`/`customers.write` für Kunden, `master_data.*` für Lieferanten. Monteure haben **kein** `customers.read`, sehen Kundennamen aber über Aufträge, Berichte und Rapporte (mobil).
- **Module:** `ModuleService` enthält bereits einen nicht implementierten Eintrag `contacts` („Erweitertes Adressbuch mit CardDAV“). Lieferanten sind ausdrücklich immer verfügbar (Beschaffungsmodul-Hinweis).
- **Datenbereinigung:** Bereich „Kunden“ (`customers`, `customer_contacts`, `customer_addresses`) im Geschäftsbereich, „Lieferanten“ im Stammdatenbereich. Generische Fremdschlüsselprüfung, keine stillen Kaskaden.
- **Laufzeitumgebung:** `php:8.4-apache`, installierte Erweiterungen u. a. `mbstring`, `pdo_sqlite`. Im offiziellen Image sind `curl`, `openssl`, `dom`/`xml` und `sodium` einkompiliert (vor der Umsetzung im gebauten Image verifizieren). **Kein Cron im Container.** Einzige fachliche Composer-Bibliothek ist `brick/math`.

### 1.4 Schwierigkeiten einer Umstellung

1. **Viele harte Verweise auf `customers.id` und `suppliers.id`.** Ein Austausch dieser Fremdschlüssel würde Tabellenneubauten mit Sperr- und Unveränderlichkeitstriggern erzwingen (siehe `0026`, `0055`). Das ist das größte technische Risiko und wird im Konzept bewusst vermieden.
2. **Polymorphe Verweise ohne Fremdschlüssel** (`attachment_links`, `assigned_numbers`) müssen bei jeder ID-Änderung manuell mitgezogen werden.
3. **Einfeldmodell:** Kunden besitzen je ein E-Mail-, Telefon- und Hauptanschriftsfeld, Lieferanten einen unstrukturierten Kontaktfreitext.
4. **Ansprechpartner sind kundengebunden** (CASCADE) und haben keine eigene Identität außerhalb eines Kunden.
5. **Doppelte Firmen:** Dieselbe Firma kann heute als Kunde und als Lieferant getrennt existieren.
6. **Live-Joins** zeigen Namensänderungen auch in historischen Listen (bereits heute so; Archiv-PDFs bleiben unberührt).
7. **Monteure** sehen Kundennamen ohne `customers.read`. Neue Kontaktbuchrechte dürfen diese Sicht nicht brechen.
8. **Lieferanten im Stammdaten-JSON:** Import/Export muss kompatibel bleiben.

---

## 2. Verbindliche fachliche Grundregeln

1. **Kontakt** = natürliche Person oder Organisation mit stabiler interner Calight-ID (UUID), unabhängig von vCard-`UID` und CardDAV-Ressourcenadresse.
2. **Kontaktbuch** = Speicherort eines Kontakts. Jeder Kontakt gehört zu genau **einem** Kontaktbuch. Zwei Arten: `local` (SQLite, in Calight führend) und `carddav` (externer Server führend, lokal nur Lesecache).
3. **Geschäftsrollen** (Kunde, Lieferant) existieren nur in Calight, werden ausschließlich **ausdrücklich** von berechtigten Benutzern vergeben und nie nach CardDAV übertragen. Kein Geschäftsvorgang erzeugt automatisch eine Rolle.
4. **Kaufmännische Daten** (Kunden- und Lieferantennummer, USt-ID, unsere Kundennummer beim Lieferanten, kaufmännische Notizen, Aktivstatus) gehören zur Rolle in Calight, nicht in die vCard.
5. **Geschäftsvorgänge verweisen auf Rollen, nicht auf Kontakte.** Angebote, Aufträge, Rapporte, Berichte und Materialanforderungen verweisen weiterhin auf `customers.id` (Kundenrolle), Bestellungen und Artikel auf `suppliers.id` (Lieferantenrolle). Dadurch ist die Rollenprüfung zusätzlich zur Dienstprüfung durch Fremdschlüssel abgesichert.
6. **Ansprechpartner sind eigenständige Kontakte.** Die Beziehung Person ↔ Organisation (mit Funktion) liegt in Calight, unabhängig vom Kontaktbuch.
7. **CardDAV schreibt direkt.** Eine Änderung an einem CardDAV-Kontakt gilt erst nach erfolgreicher Serverantwort als gespeichert. Keine Offline-Warteschlange, keine verdeckten Wiederholungen.
8. **Der Cache ist nie eine zweite Datenquelle.** CardDAV-Kontakte sind lokal nur über den Schreibweg zum Server änderbar.
9. **Historische Geschäftsbeziehungen bleiben erhalten.** Externes Löschen, Entfernen eines Kontaktbuchs oder Beenden einer Rolle löscht keine Geschäftsvorgänge, Nummern oder Archive. Keine stillen Kaskaden.
10. **Keine automatische Zusammenführung** anhand von Namen, Anschriften oder E-Mail-Adressen. Zusammenführen nur ausdrücklich durch einen Administrator.
11. **Nummernkreise unverändert:** `customer`/`supplier` werden bei Vergabe der Rolle verbraucht, nicht beim Anlegen eines Kontakts.
12. **Geschäftsvorgänge sind unabhängig von CardDAV-Erreichbarkeit.** Bekannte Geschäftspartner bleiben nutzbar, wenn der Server ausfällt.
13. **Basissystem:** Kontakte und lokale Kontaktbücher gehören zum Basissystem; CardDAV ist optional konfigurierbar.

---

## 3. Architekturübersicht

```
┌──────────────────────────── Calight (SQLite) ─────────────────────────────┐
│                                                                            │
│  contact_books ──< contacts >── contact_relations (Person ↔ Organisation)   │
│       │              │  ▲                                                  │
│       │              │  └── customers (Kundenrolle)  ◄── offers, orders,   │
│       │              │                                   work_reports, …   │
│       │              └───── suppliers (Lieferantenrolle) ◄── purchase_     │
│       │                                                  orders, cost_items│
│       └── carddav_connections          contact_remote (href, ETag, Sync)   │
│                                                                            │
└───────────────────────────────┬────────────────────────────────────────────┘
                                │  HTTPS/HTTP (PROPFIND, REPORT, GET, PUT, DELETE)
                                ▼
                      CardDAV-Server (z. B. Radicale)
```

### 3.1 Schichten (bestehende Calight-Architektur)

| Schicht | Neue Bausteine | Aufgabe |
|---|---|---|
| Domain | `Domain\Contact\VCardDocument` (Adapter um die vCard-Bibliothek), `ContactValidator` | vCard lesen, gezielt ändern, serialisieren; Validierung der strukturierten Eingaben |
| Application | `ContactService`, `ContactBookService`, `ContactRelationService`, `BusinessRoleService`, `CardDavSyncService`, `ContactMergeService` (später) | Fachabläufe, Transaktionen, Rollenvergabe, Abgleich |
| Infrastructure | `ContactRepository`, `ContactBookRepository`, `Infrastructure\CardDav\CardDavClient`, `SecretBox` | SQL, HTTP-Zugriff, Verschlüsselung der Zugangsdaten |
| Security | `ContactBookAccess` (zentral wie `OrderVisibility`) | Welche Kontaktbücher eine Rolle lesen/schreiben darf, als SQL-Bedingung |
| Http | `ContactController`, `ContactBookController` | Routen, CSRF, JSON |

`CustomerProjectService` und `MasterDataService` behalten ihre Rolle für Objekte beziehungsweise Artikel. Ihre Kunden- und Lieferantenteile wandern schrittweise in `BusinessRoleService` (siehe Phasen).

### 3.2 Keine allgemeine Quellenabstraktion

Es gibt genau zwei Kontaktbucharten (`local`, `carddav`). Eine generische „Datenquellen“-Schnittstelle wird **nicht** eingeführt. Eine spätere weitere Quelle (z. B. LDAP lesend) ließe sich als dritter Wert von `contact_books.kind` mit eigenem Sync-Dienst ergänzen, da Cache, Status und `source_missing`-Logik bereits quellenneutral modelliert sind.

---

## 4. Datenbankschema

Alle Tabellen entstehen in **neuen additiven Migrationen** (voraussichtlich `0056` ff.). Bestehende Migrationen werden nicht verändert. **Keine Neubauten von `customers` oder `suppliers`.**

### 4.1 `carddav_connections`

| Spalte | Typ | Regel |
|---|---|---|
| `id` | TEXT PK | UUID |
| `name` | TEXT NOT NULL | Anzeigename |
| `base_url` | TEXT NOT NULL | Server- oder Principal-URL; nur `https://` oder `http://` |
| `username` | TEXT NOT NULL DEFAULT '' | |
| `secret_ciphertext` | TEXT | Passwort/App-Token, mit `sodium_crypto_secretbox` verschlüsselt (Schlüssel außerhalb der DB, siehe 15) |
| `auth_scheme` | TEXT NOT NULL | `basic`, `digest`, `bearer` (CHECK) |
| `tls_verify` | INTEGER NOT NULL DEFAULT 1 | 0 nur mit ausdrücklicher Warnung |
| `ca_bundle_path` | TEXT | optional eigenes CA-Zertifikat (Radicale mit eigener CA) |
| `network_scope` | TEXT NOT NULL DEFAULT 'public' | `public` oder `private` (erlaubt RFC-1918-Ziele, siehe 15) |
| `status` | TEXT NOT NULL | `active`, `disabled`, `error` |
| `last_error` | TEXT NOT NULL DEFAULT '' | ohne Zugangsdaten |
| `created_by_user_id` | TEXT NOT NULL → `users` RESTRICT | |
| `created_at`, `updated_at` | TEXT NOT NULL | |

### 4.2 `contact_books`

| Spalte | Typ | Regel |
|---|---|---|
| `id` | TEXT PK | |
| `kind` | TEXT NOT NULL | CHECK `local`/`carddav` |
| `name` | TEXT NOT NULL | UNIQUE NOCASE |
| `description` | TEXT NOT NULL DEFAULT '' | |
| `connection_id` | TEXT → `carddav_connections` RESTRICT | Pflicht bei `carddav`, NULL bei `local` (CHECK) |
| `remote_url` | TEXT | absolute Adressbuch-URL; UNIQUE (`connection_id`, `remote_url`) |
| `vcard_version` | TEXT | vom Server unterstützte Version (`3.0`/`4.0`) für Neuanlagen |
| `sync_token` | TEXT | RFC 6578 |
| `ctag` | TEXT | `getctag` als Fallback-Änderungsmerkmal |
| `sync_status` | TEXT NOT NULL DEFAULT 'idle' | `idle`, `running`, `ok`, `error`, `unreachable` |
| `sync_locked_until` | TEXT | Sperre gegen parallelen Abgleich |
| `last_sync_attempt_at`, `last_sync_success_at` | TEXT | |
| `last_error` | TEXT NOT NULL DEFAULT '' | verständliche Meldung |
| `is_default` | INTEGER NOT NULL DEFAULT 0 | genau ein lokales Standardbuch (partieller UNIQUE-Index `WHERE is_default = 1`) |
| `archived_at` | TEXT | entferntes Kontaktbuch (siehe 11) |
| `created_at`, `updated_at` | TEXT NOT NULL | |

### 4.3 `contact_book_permissions`

Globale Rechte **je Rolle und Kontaktbuch** (keine Einzelbenutzerrechte).

| Spalte | Typ | Regel |
|---|---|---|
| `book_id` | TEXT NOT NULL → `contact_books` CASCADE | Kaskade zulässig: reine Konfiguration des Buches |
| `role` | TEXT NOT NULL | CHECK `office`, `technician` (Administratoren haben implizit Vollzugriff) |
| `access` | TEXT NOT NULL | CHECK `read`, `write` (`write` schließt `read` ein) |
| PK | (`book_id`, `role`) | |

Kein Eintrag = kein Zugriff. „Verwalten“ (anlegen, verbinden, Rechte setzen, entfernen) ist Administratoren vorbehalten (siehe 7).

### 4.4 `contacts`

Führende Daten sind die **vollständige vCard** (`vcard`). Die übrigen Spalten sind ein bei jedem Schreiben neu berechneter Such- und Anzeigeindex. Es gibt **keine** Kindtabellen für Telefon, E-Mail oder Anschrift (keine doppelte Datenhaltung).

| Spalte | Typ | Regel |
|---|---|---|
| `id` | TEXT PK | stabile Calight-ID |
| `book_id` | TEXT NOT NULL → `contact_books` RESTRICT | |
| `kind` | TEXT NOT NULL | CHECK `individual`/`org` (vCard `KIND`; `group`/`location` werden beim Abgleich als nicht unterstützt übersprungen und gezählt) |
| `vcard` | TEXT NOT NULL | vollständige vCard in der Originalversion des Kontaktbuchs, Fotos ausgelagert (siehe 5.5) |
| `vcard_version` | TEXT NOT NULL | `3.0`/`4.0` |
| `uid` | TEXT NOT NULL | vCard-`UID`; lokal erzeugt als `urn:uuid:<id>` |
| `display_name` | TEXT NOT NULL | aus `FN` |
| `sort_name` | TEXT NOT NULL | Nachname, Vorname bzw. Organisation, für Sortierung |
| `organization` | TEXT NOT NULL DEFAULT '' | erstes `ORG` |
| `search_text` | TEXT NOT NULL | normalisiert: Namen, ORG, alle E-Mails, Telefonnummern (Ziffern), PLZ/Orte, Kategorien |
| `primary_email`, `primary_phone`, `primary_city` | TEXT NOT NULL DEFAULT '' | bevorzugte Werte (`PREF`) für Listen |
| `photo_id` | TEXT → `contact_photos` SET NULL | Foto ist reine Darstellungsergänzung |
| `status` | TEXT NOT NULL DEFAULT 'active' | `active`, `archived`, `source_missing` |
| `source_missing_since` | TEXT | gesetzt bei `source_missing` |
| `version` | INTEGER NOT NULL DEFAULT 1 | optimistische Sperre für lokale Bearbeitung (wie Berichte) |
| `created_at`, `updated_at` | TEXT NOT NULL | |

Indizes: (`book_id`, `sort_name` NOCASE), (`status`), (`uid`), Volltext optional per FTS5 erst bei Bedarf (Phase 5); zunächst `LIKE` auf `search_text`.
UNIQUE: (`book_id`, `uid`) – innerhalb eines Kontaktbuchs ist eine UID eindeutig.

### 4.5 `contact_remote` (CardDAV-Ressourcen)

| Spalte | Typ | Regel |
|---|---|---|
| `contact_id` | TEXT PK → `contacts` RESTRICT | |
| `book_id` | TEXT NOT NULL → `contact_books` RESTRICT | redundant zu `contacts.book_id`, für den UNIQUE-Index; Trigger prüft Gleichheit |
| `href` | TEXT NOT NULL | Ressourcenpfad; UNIQUE (`book_id`, `href`) |
| `etag` | TEXT NOT NULL | starkes ETag der zuletzt bekannten Fassung |
| `last_seen_at` | TEXT NOT NULL | letzter Abgleich, in dem die Ressource existierte |
| `raw_sha256` | TEXT NOT NULL | Prüfsumme der Server-vCard, erkennt Änderungen ohne ETag-Wechsel |

Lokale Kontakte haben keinen Eintrag. Ein Trigger verhindert `contact_remote` für Kontakte in lokalen Büchern.

### 4.6 `contact_photos`

| Spalte | Typ | Regel |
|---|---|---|
| `id` | TEXT PK | |
| `sha256` | TEXT NOT NULL UNIQUE | Deduplizierung |
| `mime_type` | TEXT NOT NULL | nur `image/jpeg`, `image/png` (am Inhalt geprüft) |
| `storage_path` | TEXT NOT NULL | relativ unter `APP_DOCUMENTS_PATH/contact-photos/` |
| `size_bytes` | INTEGER NOT NULL | CHECK ≤ 1 MiB |

### 4.7 `contact_relations`

| Spalte | Typ | Regel |
|---|---|---|
| `id` | TEXT PK | |
| `person_contact_id` | TEXT NOT NULL → `contacts` RESTRICT | Trigger: `kind = 'individual'` |
| `organization_contact_id` | TEXT NOT NULL → `contacts` RESTRICT | Trigger: `kind = 'org'` |
| `function` | TEXT NOT NULL DEFAULT '' | z. B. „Technischer Leiter“ |
| `department` | TEXT NOT NULL DEFAULT '' | |
| `is_primary` | INTEGER NOT NULL DEFAULT 0 | Hauptansprechpartner der Organisation; partieller UNIQUE (`organization_contact_id`) `WHERE is_primary = 1` |
| `sort_order` | INTEGER NOT NULL DEFAULT 0 | Reihenfolge (übernimmt `customer_contacts.sort_order`) |
| `ended_at` | TEXT | Beziehung beendet, bleibt historisch sichtbar |
| `created_by_user_id` | TEXT NOT NULL → `users` RESTRICT | |
| `created_at`, `updated_at` | TEXT NOT NULL | |

UNIQUE (`person_contact_id`, `organization_contact_id`) verhindert doppelte Beziehungen. CHECK `person_contact_id <> organization_contact_id`. Kontakte aus unterschiedlichen Kontaktbüchern dürfen verknüpft werden.

**Sonderfall Privatkunde mit Ansprechpartnern** (heute möglich): Die Organisation entfällt; die Migration legt eine Beziehung zur Person nicht an, sondern übernimmt diese Ansprechpartner als eigenständige Personenkontakte mit Notiz und Dokumentverweis (siehe 10.4). Eine allgemeine Person↔Person-Beziehung wird bewusst nicht eingeführt.

### 4.8 Kundenrolle: bestehende Tabelle `customers`

`customers` bleibt als **Rollentabelle** erhalten. Alle bestehenden Fremdschlüssel bleiben unverändert gültig.

Änderungen per `ALTER TABLE … ADD COLUMN`:

| Spalte | Typ | Regel |
|---|---|---|
| `contact_id` | TEXT REFERENCES `contacts(id)` ON DELETE RESTRICT | nach Datenübernahme per Trigger Pflicht bei INSERT/UPDATE; partieller UNIQUE-Index `WHERE contact_id IS NOT NULL` (höchstens eine Kundenrolle je Kontakt) |
| `role_ended_at` | TEXT | Kundenrolle beendet (statt Löschen) |

Bleibende Rollen-Spalten: `customer_number`, `vat_id`, `notes` (als kaufmännische Notiz), `active`, `created_at`, `updated_at`.
Spalten mit Kontaktdaten (`customer_type`, `company_name`, `first_name`, `last_name`, Anschrift, `email`, `phone`, `website`) werden ab der Umstellung **nicht mehr gelesen oder geschrieben**. Sie bleiben als eingefrorener Altbestand stehen (Trigger verhindert Änderungen), weil `DROP COLUMN` unter aktiven Fremdschlüsseln und Triggern unnötiges Risiko ohne Nutzen ist. Entfernen frühestens in einer späteren Konsolidierungsmigration nach erfolgreicher Produktivphase.

`customers.copied_from_id` bleibt historisch; die Kopierfunktion für Kunden entfällt (Kontakte werden kopiert, die Rolle nicht).

### 4.9 Lieferantenrolle: bestehende Tabelle `suppliers`

Analog: `suppliers.contact_id` (RESTRICT, nach Übernahme Pflicht, partiell UNIQUE), `role_ended_at`.
Bleibende Rollen-Spalten: `supplier_number`, `customer_number` (unsere Kundennummer beim Lieferanten), `active`.
Neu: `order_recipient` TEXT NOT NULL DEFAULT '' – übernimmt den bisherigen Freitext `contact` als **Bestell-Empfängerzusatz** (z. B. „z. Hd. Innendienst“), weil er heute gedruckt wird und kein vCard-Feld ist.
`name`, Anschrift und `contact` werden eingefroren wie bei Kunden.

### 4.10 Historisierung

| Tabelle | Zweck |
|---|---|
| `contact_events` | Protokoll: `created`, `updated`, `archived`, `restored`, `source_missing`, `source_restored`, `moved_book`, `merged`, `deleted_remote`, `role_assigned`, `role_ended`, `relation_changed`; mit Benutzer (NULL beim automatischen Abgleich), Zeitpunkt und knapper JSON-Angabe **ohne** vollständige vCard (Datenminimierung) |

`assigned_numbers` und `number_range_history` bleiben unverändert maßgeblich für Nummern.

### 4.11 Transaktionsgrenzen

| Vorgang | Transaktion |
|---|---|
| Lokalen Kontakt speichern | `BEGIN IMMEDIATE`: Versionsprüfung, vCard + Indexspalten, Ereignis |
| CardDAV-Kontakt speichern | **Erst** HTTP-Schreiben (außerhalb einer DB-Transaktion, kein Sperren der DB während Netzwerkzugriff), **dann** `BEGIN IMMEDIATE`: Cache, `contact_remote`, Ereignis. Schlägt der zweite Teil fehl, korrigiert der nächste Abgleich den Cache (der Server ist führend). |
| Rolle vergeben | `BEGIN IMMEDIATE`: Nummer reservieren (`NumberRangeRepository`), `customers`/`suppliers`-Zeile anlegen, Ereignis |
| Abgleich eines Kontaktbuchs | HTTP-Abruf in Blöcken; je Block eine kurze Transaktion; `sync_token` erst nach dem letzten erfolgreichen Block speichern |
| Zusammenführen | eine Transaktion über alle umgehängten Rollen, Beziehungen und Dokumentverknüpfungen |

### 4.12 Integritätsprüfungen (Trigger)

- `customers`/`suppliers`: `contact_id` nach Übernahme Pflicht; eingefrorene Altspalten unveränderlich.
- `contact_relations`: Personen- und Organisationsart passend.
- `contact_remote`: nur für `carddav`-Bücher, `book_id` identisch mit `contacts.book_id`.
- `contacts`: Löschen nur, wenn keine Rolle, Beziehung oder Dokumentverknüpfung besteht (RESTRICT bzw. Dienstprüfung für polymorphe Verweise) oder während `system_purge_guard`.
- Neue Lösch- und Unveränderlichkeitstrigger erhalten die Ausnahme `NOT EXISTS (SELECT 1 FROM system_purge_guard)` (AGENTS.md, Abschnitt 6).

---

## 5. vCard-Feldmodell und Kompatibilitätsstrategie

### 5.1 Feldzuordnung

| Calight | vCard 4.0 | vCard 3.0 | Mehrfach | Hinweise |
|---|---|---|---|---|
| Anzeigename | `FN` | `FN` | nein | Pflicht; bei Organisationen = ORG |
| Name | `N` (Nachname;Vorname;weitere;Präfix;Suffix) | `N` | nein | Anrede → Präfix |
| Organisation | `ORG` (Name;Abteilung) | `ORG` | ja (erstes = Anzeige) | |
| Kontaktart | `KIND` (`individual`/`org`) | `X-ADDRESSBOOKSERVER-KIND` (Apple) bzw. Heuristik `N` leer + `ORG` gesetzt | – | Fehlt KIND: `individual`, außer Apple-Kennzeichen oder nur ORG |
| Telefon | `TEL;TYPE=work,voice;PREF=1;VALUE=uri:tel:+49…` | `TEL;TYPE=WORK,VOICE,PREF:+49…` | ja | Typen: `work`, `home`, `cell`, `fax`, `voice`, `text` |
| E-Mail | `EMAIL;TYPE=work;PREF=1` | `EMAIL;TYPE=INTERNET,WORK,PREF` | ja | |
| Anschrift | `ADR;TYPE=work;LABEL="…"` | `ADR;TYPE=WORK` | ja | Calight-Zweck über Parameter `X-CALIGHT-PURPOSE=invoice\|site\|other` |
| Website | `URL` | `URL` | ja | |
| Position | `TITLE` | `TITLE` | ja | |
| Funktion | `ROLE` | `ROLE` | ja | Funktion **innerhalb einer Beziehung** liegt in `contact_relations.function` |
| Notizen | `NOTE` | `NOTE` | ja | |
| Kategorien | `CATEGORIES` | `CATEGORIES` | ja | |
| Geburtstag | `BDAY` | `BDAY` | nein | nur anzeigen, nicht in Listen |
| Foto | `PHOTO` (data:-URI oder URI) | `PHOTO;ENCODING=b;TYPE=JPEG` | nein | siehe 5.5 |
| UID | `UID` | `UID` | nein | siehe 5.6 |
| Beziehungen | `RELATED;TYPE=…` | – (nicht standardisiert) | ja | nur gelesen/erhalten, nicht führend (siehe 9.3) |

`PREF` (4.0, 1–100) beziehungsweise `TYPE=PREF` (3.0) bestimmt den bevorzugten Wert; ohne Kennzeichnung gilt der erste Wert.

### 5.2 Erhaltungsstrategie („Bearbeiten statt Neuschreiben“)

1. **Gespeichert wird die vollständige vCard** in der Version, in der sie aus dem Kontaktbuch kam (`contacts.vcard`). Lokale Kontakte werden als vCard 4.0 gespeichert.
2. **Lesen:** Die Bibliothek parst die vCard in ein Objektmodell. Calight liest daraus die unterstützten Eigenschaften und erzeugt die Indexspalten.
3. **Bearbeiten:** Der Editor liefert eine **Liste konkreter Änderungen** (z. B. „TEL Nr. 2 Wert ändern“, „EMAIL hinzufügen“). Der Dienst wendet sie auf das geparste Originalobjekt an. Jede bearbeitbare Eigenschaft trägt im API-Modell einen Bezeichner aus Eigenschaftsname und Position im Original sowie eine Prüfsumme ihres Originalwerts. So lassen sich einzelne Werte ändern, ohne alle anderen neu zu schreiben.
4. **Unbekannte Eigenschaften und Parameter** (`X-…`, herstellerspezifisch, `item1.`-Gruppen von Apple, `IMPP`, `GEO`, `ANNIVERSARY`, …) bleiben unangetastet im Objekt und werden unverändert serialisiert.
5. **Keine Versionsumwandlung beim Zurückschreiben:** Eine vCard 3.0 wird als 3.0 zurückgeschrieben. Umwandlung nur beim ausdrücklichen Verschieben in ein Kontaktbuch mit anderer Version (mit Hinweis, dass nicht abbildbare Parameter verloren gehen können).
6. **Kodierung:** Ein- und Ausgabe UTF-8. vCard-3.0-Altlasten (`CHARSET=`, `ENCODING=QUOTED-PRINTABLE`) dekodiert die Bibliothek beim Lesen; geschrieben wird ohne QP. Zeilenfaltung nach 75 Oktetten, CRLF, Escaping von `,`, `;`, `\` und Zeilenumbrüchen übernimmt die Bibliothek.
7. **Konfliktfreie Einzeländerungen:** Hat sich die Server-vCard seit dem Laden geändert (ETag), wird nicht blind überschrieben (siehe 6.4).

### 5.3 Bibliotheksempfehlung

**Empfehlung: `sabre/vobject` (Version 4.x).**

| Kriterium | Bewertung |
|---|---|
| Standard | vCard 2.1/3.0/4.0, iCalendar; Parser mit Fehlertoleranz (`Reader::OPTION_FORGIVING`), Validierung (`validate()`), Versionsumwandlung (`convert()`) |
| Erhalt unbekannter Daten | Eigenschaften, Parameter und Gruppen bleiben im Objektmodell erhalten |
| Verbreitung | Grundlage von sabre/dav, Nextcloud, Baïkal, ownCloud |
| Lizenz | BSD-3-Clause (verträglich mit AGPL-3.0) |
| Abhängigkeiten | `sabre/xml`, `sabre/uri` (klein) |
| PHP 8.4 | aktuelle 4.5.x-Versionen sind für PHP 8 freigegeben; **genaue Version und PHP-8.4-Kompatibilität vor Aufnahme in `composer.json` prüfen** |

Begründung gegen Eigenentwicklung: Zeilenfaltung, Parameter-Escaping (RFC 6868), QP-Altlasten, Gruppen, Versionsunterschiede und fehlerhafte Fremd-vCards sind fehleranfällig; ein eigener Parser würde genau die geforderte Erhaltung gefährden.

**CardDAV-Client: keine Bibliothek.** `sabre/dav` enthält zwar einen Client, bringt aber den kompletten Server mit. Benötigt werden nur sechs HTTP-Methoden und wenige XML-Antworten. Ein schlanker `CardDavClient` auf Basis von `ext-curl` und `DOMDocument` (beide im Image vorhanden, zu verifizieren) ist überschaubar, gut testbar und erlaubt die nötige SSRF-Kontrolle (siehe 15).

> Die Aufnahme von `sabre/vobject` ist eine neue Composer-Abhängigkeit und nach `AGENTS.md` nur mit ausdrücklicher Freigabe zulässig (offene Entscheidung E1).

### 5.4 Mehrere Werte in der Oberfläche

Der Editor zeigt Telefon, E-Mail, Anschrift und Website als wiederholbare Zeilen mit Typauswahl und „bevorzugt“-Schalter. Keine Begrenzung auf einen Wert.

### 5.5 Kontaktfotos

- Eingebettete Fotos werden beim Speichern aus `contacts.vcard` herausgelöst: Die gespeicherte vCard enthält stattdessen einen internen Platzhalter, das Bild liegt in `contact_photos` (dedupliziert, max. 1 MiB, nur JPEG/PNG, Inhalt mit `finfo` geprüft). Beim Zurückschreiben an den Server wird das Originalfoto wieder eingesetzt, solange es nicht geändert wurde.
- Größere Fotos: Kontakt wird übernommen, Foto nicht zwischengespeichert, Hinweis „Foto zu groß“. Beim Zurückschreiben bleibt das Foto auf dem Server unverändert (Teil der unveränderten Originaleigenschaft; dafür speichert `contacts.vcard` in diesem Fall das Original inklusive Foto bis zu einer Obergrenze der vCard von 5 MiB).
- **Referenzierte Fotos (URL) werden nie serverseitig abgerufen** (SSRF, Datenschutz); angezeigt wird ein Platzhalter.

### 5.6 UID

- Neue lokale Kontakte: `UID:urn:uuid:<contacts.id>`.
- Übernommene CardDAV-Kontakte behalten ihre UID. Fehlt sie, wird beim ersten Schreiben eine UID ergänzt (beim reinen Lesen nicht).
- Identität eines CardDAV-Kontakts im Cache: primär (`book_id`, `href`), sekundär `uid` (für Verschiebungen, siehe 14).

---

## 6. CardDAV-Lese- und Schreibabläufe

### 6.1 Verbindung einrichten (Administrator)

1. Server-URL, Benutzer, Passwort/Token, Netzbereich (`public`/`private`), optional CA-Zertifikat.
2. **Verbindungsprüfung:** URL-Prüfung (siehe 15) → `PROPFIND` auf `/.well-known/carddav` bzw. die angegebene URL → `current-user-principal` → `addressbook-home-set` → `PROPFIND Depth: 1` auf das Home-Set → Liste der Adressbücher mit `displayname`, `supported-address-data` (vCard-Versionen), `sync-token`, `getctag`.
3. Auswahl einzelner Adressbücher → je Adressbuch ein `contact_books`-Eintrag (`kind = carddav`), Rechte je Rolle festlegen.
4. Erster Abgleich (vollständig).

### 6.2 Abgleich (lesen)

| Schritt | Methode |
|---|---|
| Inkrementell (bevorzugt) | `REPORT sync-collection` (RFC 6578) mit gespeichertem `sync-token` → geänderte/gelöschte `href`s |
| Abruf geänderter Kontakte | `REPORT addressbook-multiget` in Blöcken von 100 `href`s (`getetag`, `address-data`) |
| Fallback ohne sync-token | `getctag` vergleichen; bei Änderung `PROPFIND Depth: 1` (`getetag`) über alle Ressourcen, Vergleich mit `contact_remote.etag`, dann `multiget` |
| Ungültiges sync-token (`403/409 valid-sync-token`) | Token verwerfen, vollständiger Abgleich |
| Gelöschte Ressource | Kontakt → `status = source_missing` (siehe 8), nie physisch löschen, wenn referenziert; unreferenzierte Kontakte ohne Rolle/Beziehung/Dokument werden aus dem Cache entfernt |
| Ungültige vCard | Kontakt wird übersprungen, gezählt und im Abgleichsbericht genannt; bisheriger Cache bleibt |

**Auslöser** (kein Cron im Container):
- Manuelle Aktion „Jetzt aktualisieren“.
- **Bedarfsabgleich:** Beim Öffnen von Kontaktliste oder Kontaktauswahl, wenn der letzte erfolgreiche Abgleich älter als 15 Minuten ist (Wert in `operational_settings`). Der Abgleich läuft mit kurzem Zeitlimit (z. B. 10 s) **nach** Auslieferung der Antwort aus dem Cache (`fastcgi_finish_request` ist unter Apache/mod_php nicht verfügbar; daher getrennte asynchrone API-Anfrage aus dem Browser, die Oberfläche zeigt bis dahin den Cache mit Stand).
- Optional: `php bin/console contacts:sync` für Host-Cron/systemd-Timer (dokumentiert, nicht vorausgesetzt).
- Parallele Abgleiche verhindert `contact_books.sync_locked_until` (atomar gesetzt).

### 6.3 Schreiben

| Aktion | HTTP | Bedingung |
|---|---|---|
| Neu anlegen | `PUT <book>/<uuid>.vcf` | `If-None-Match: *` |
| Ändern | `PUT <href>` | `If-Match: <etag>` |
| Löschen | `DELETE <href>` | `If-Match: <etag>` |

Ablauf (Ändern):

1. Benutzer speichert; Anfrage enthält `contacts.version` und das zuletzt bekannte ETag.
2. Server-Rechteprüfung (`ContactBookAccess::canWrite`) und Validierung.
3. Änderungen auf das Original-vCard-Objekt anwenden (5.2), serialisieren.
4. `PUT` mit `If-Match`.
5. Erfolg (`200/201/204`): neues ETag aus der Antwort; fehlt es (zulässig, wenn der Server die Daten umgeschrieben hat), sofort `GET`/`PROPFIND` derselben Ressource und die Serverfassung übernehmen.
6. Cache in einer Transaktion aktualisieren, Ereignis schreiben.
7. Antwort an den Browser mit dem neuen Stand.

Fehler (`412`, Netzwerk, `5xx`, Zeitüberschreitung): **nichts lokal ändern**, verständliche Meldung, Eingaben bleiben im Editor erhalten. Keine automatische Wiederholung. Bei Zeitüberschreitung nach dem Senden ist der Ausgang unbekannt: Die Meldung lautet entsprechend, und vor einem erneuten Speichern wird die Serverfassung neu geladen (verhindert doppelte Neuanlagen; Neuanlagen sind zudem durch `If-None-Match: *` auf feste UUID-Pfade idempotent).

### 6.4 Konflikte

- `412 Precondition Failed` → aktuelle Serverfassung laden, **feldweise Gegenüberstellung** („Ihre Änderung“ / „Auf dem Server geändert“) nur für die vom Benutzer bearbeiteten Eigenschaften. Hat der Server andere Eigenschaften geändert als der Benutzer, bietet Calight an, die Benutzeränderungen auf die neue Serverfassung anzuwenden (erneuter `PUT` erst nach Bestätigung).
- Lokale Kontakte: Versionskonflikt über `contacts.version` wie bei Berichten.

### 6.5 Verfügbarkeit bei Serverausfall

- Lesen aus dem Cache (mit Hinweis „Stand: <Zeitpunkt>, Server nicht erreichbar“).
- Anlegen, Ändern, Löschen externer Kontakte gesperrt (Schaltflächen deaktiviert mit Begründung; Server lehnt ebenfalls ab).
- Rollenvergabe und Geschäftsvorgänge mit bereits bekannten Kontakten bleiben möglich, da Rollen und Beziehungen lokal in Calight liegen.

---

## 7. Berechtigungskonzept

### 7.1 Neue Rechte in `RolePermissions`

| Recht | Bedeutung | admin | office | technician |
|---|---|---|---|---|
| `contacts.read` | Kontaktbereich öffnen; konkrete Bücher zusätzlich über `contact_book_permissions` | ✓ | ✓ | – (Standard) |
| `contacts.write` | Kontakte bearbeiten, sofern das Buch `write` erlaubt | ✓ | ✓ | – |
| `contacts.roles` | Kunden- und Lieferantenrollen vergeben/beenden, Beziehungen pflegen | ✓ | ✓ | – |
| `contact_books.manage` | Kontaktbücher und CardDAV-Verbindungen verwalten, Rechte setzen | ✓ | – | – |

`customers.read`/`customers.write` bleiben während der Übergangsphase als Aliase bestehen (Routen der Kundenansicht) und werden in Phase 5 auf `contacts.*` abgebildet. Bestehende Rechte werden nicht entzogen.

### 7.2 Durchsetzung

- **Zweistufig:** Rollenrecht (`contacts.read`) **und** Buchrecht (`contact_book_permissions`). Administratoren haben implizit Zugriff auf alle Bücher.
- **Zentral:** `Security\ContactBookAccess::condition($actor)` liefert die SQL-Bedingung für alle Kontaktabfragen (Liste, Suche, Auswahl, Detail, Dokumente). Keine eigenen Prüfungen in Controllern oder JavaScript (Muster `OrderVisibility`).
- **Eingeschränkte Bücher:** Ein Buch ohne Eintrag für eine Rolle ist für diese unsichtbar (z. B. „Geschäftsführung privat“ nur Administratoren).

### 7.3 Geschäftspartner-Mindestsicht

Kontaktbuchrechte schützen **Kontaktdetails**, nicht die Namen in Geschäftsvorgängen. Wer einen Auftrag, Rapport oder Bericht sehen darf, sieht wie heute Kundenname und -nummer sowie die für den Vorgang nötige Anschrift, unabhängig vom Buchrecht. Das erhält die mobile Monteursansicht. Die Auftragsansicht zeigt Ansprechpartner nur, wenn das Buch des Ansprechpartners für die Rolle lesbar ist **oder** der Ansprechpartner ausdrücklich dem Auftrag zugeordnet wurde (Folgeentscheidung, siehe E5).

### 7.4 Auswahllisten

Kontakt-Auswahllisten (Angebot, Auftrag, Bestellung, Artikel) zeigen nur Rollen (`customers`/`suppliers`), deren Kontakt in einem für die Rolle lesbaren Buch liegt. Der Server prüft beim Speichern zusätzlich Rolle **und** Buchrecht.

### 7.5 Zugangsdaten

CardDAV-Zugangsdaten werden nie an den Browser ausgeliefert („gesetzt“/„nicht gesetzt“), nie protokolliert und nur serverseitig für Anfragen entschlüsselt.

---

## 8. Kunden- und Lieferantenrollen

### 8.1 Datenaufteilung

| Angabe | Ort | Begründung |
|---|---|---|
| Namen, Anschriften, Telefon, E-Mail, Website, Notizen, Kategorien | vCard (`contacts`) | Kontaktdaten, CardDAV-fähig |
| Kundennummer, USt-ID, kaufmännische Notiz, Aktivstatus, Rollenende | `customers` | Calight-intern |
| Lieferantennummer, unsere Kundennummer beim Lieferanten, Bestell-Empfängerzusatz, Aktivstatus, Rollenende | `suppliers` | Calight-intern |
| Rechnungs-/Baustellenzweck einer Anschrift | vCard-Parameter `X-CALIGHT-PURPOSE` | gehört zur Anschrift; unbekannter Parameter wird von anderen Clients ignoriert und von Calight erhalten |

USt-ID als Rollenangabe: Sie ist steuerlich-kaufmännisch und soll nicht durch externe Clients unbemerkt verändert werden.

### 8.2 Vergabe und Ende

- **Vergabe:** Aktion „Als Kunde führen“ / „Als Lieferant führen“ am Kontakt (Recht `contacts.roles`). Erst dann wird eine Nummer aus dem Nummernkreis reserviert (automatisch oder manuell wie heute).
- **Kunde und Lieferant zugleich:** je eine Zeile in `customers` und `suppliers` mit derselben `contact_id`.
- **Rolle beenden:** `role_ended_at` + `active = 0`. Löschen der Rollenzeile nur, wenn keine Geschäftsvorgänge, Artikel oder Nummern daran hängen (RESTRICT) und nur über die Datenbereinigung oder bei nie verwendeten Rollen. Nummern werden nie wieder vergeben.
- **Reaktivieren:** `role_ended_at = NULL`, gleiche Nummer.

### 8.3 Auswahl in Geschäftsvorgängen (serverseitig)

| Vorgang | Erlaubt | Prüfung |
|---|---|---|
| Angebot, Nachtrag, Auftrag, Rapport, Tagesbericht, Materialanforderung | aktive Kundenrolle | FK `customer_id → customers` + Dienstprüfung `active = 1 AND role_ended_at IS NULL` (nur bei Neuanlage/Wechsel; bestehende Vorgänge behalten beendete Rollen) + Buchrecht |
| Bestellung | aktive Lieferantenrolle | FK `supplier_id → suppliers` + gleiche Prüfung |
| Artikelstamm (Lieferant) | aktive Lieferantenrolle | dito |

Ein Kontakt ohne Kundenrolle besitzt keine `customers.id` und kann deshalb auch per direktem API-Aufruf nicht als Auftraggeber gespeichert werden. Die API nimmt weiterhin `customerId` (= Rollen-ID) entgegen; eine `contactId` wird für Geschäftsvorgänge nicht akzeptiert.

### 8.4 Nummernkreise

Unverändert: `customer`/`supplier`-Kreise, `assigned_numbers.entity_id` = Rollen-ID, `number_range_history` für Konfigurationsänderungen. Keine zweite Nummernlogik.

---

## 9. Ansprechpartner- und Unternehmensbeziehungen

### 9.1 Modell

`contact_relations` (4.7): Person ↔ Organisation, mit Funktion, Abteilung, Hauptansprechpartner, Reihenfolge und optionalem Ende. Eine Person kann mehreren Organisationen zugeordnet sein; eine Organisation hat beliebig viele Ansprechpartner. Kontakte aus verschiedenen Büchern dürfen verknüpft werden.

### 9.2 Regeln

- Doppelte Beziehung: UNIQUE (Person, Organisation). Eine beendete Beziehung wird reaktiviert statt neu angelegt.
- Widersprüche: Person muss `individual`, Organisation `org` sein (Trigger).
- Ein Kontakt mit Beziehungen kann nicht gelöscht werden; er wird archiviert oder die Beziehungen werden vorher ausdrücklich beendet.
- `source_missing` eines verknüpften Kontakts: Beziehung bleibt sichtbar mit Kennzeichnung.
- Sichtbarkeit: Eine Beziehung wird nur angezeigt, wenn beide Kontakte für den Benutzer lesbar sind; sonst „1 weiterer Ansprechpartner (keine Berechtigung)“.

### 9.3 Abbildung in vCard

- `ORG` und `TITLE` der Person werden beim Anlegen einer Beziehung **nicht automatisch** geändert (die vCard bleibt Eigentum des Kontaktbuchs). Der Editor bietet an, ORG/TITLE passend zu setzen.
- `RELATED` (vCard 4.0) wird gelesen und erhalten, aber nicht als führende Beziehungsquelle verwendet: Es gibt keine verlässliche Interoperabilität (vCard 3.0 kennt es nicht, Apple nutzt `X-ABRELATEDNAMES`, Verweise per UID sind buchübergreifend nicht auflösbar). Führend ist `contact_relations`.
- Optional (spätere Phase): beim Import Vorschläge aus `ORG`-Übereinstimmungen anzeigen, **nur als Vorschlag** mit Bestätigung.

---

## 10. Migration bestehender Daten

### 10.1 Grundsatz

**Rollen-IDs bleiben, Kontakte kommen hinzu.** `customers.id` und `suppliers.id` ändern sich nicht. Damit bleiben alle Fremdschlüssel aus Angeboten, Aufträgen, Rapporten, Berichten, Materialanforderungen, Bestellungen und Artikeln, alle `assigned_numbers` und alle `attachment_links (customer)` unverändert gültig. Kein Tabellenneubau, keine Änderung an Snapshots oder Archiven.

### 10.2 Ablauf (eine Migration `0056_contacts.sql`, eine Transaktion)

1. Tabellen aus Abschnitt 4 anlegen (ohne Pflichttrigger auf `customers.contact_id`).
2. Lokales Standardkontaktbuch „Calight“ (`is_default = 1`) mit Rechten `office = write`; Monteure ohne Buchrecht (wie bisher kein `customers.read`).
3. **Kunden → Kontakte:** je `customers`-Zeile ein Kontakt; **`contacts.id = customers.id`** (Identitätsübernahme, siehe 10.3). `kind` aus `customer_type` (`company → org`, `private → individual`). vCard 4.0 erzeugen aus Name, Hauptanschrift (`X-CALIGHT-PURPOSE=invoice`, `PREF=1`), E-Mail, Telefon, Website; `customer_addresses` als weitere `ADR` mit Zweck und `LABEL`-Bezeichnung in Reihenfolge `sort_order`. `customers.notes` bleibt kaufmännische Notiz in der Rolle (keine Verdopplung in `NOTE`). `customers.contact_id = customers.id`.
4. **Ansprechpartner → Personenkontakte:** je `customer_contacts`-Zeile ein Kontakt mit **`contacts.id = customer_contacts.id`**; Anrede → `N`-Präfix, `function` → `contact_relations.function` (und `TITLE`), `email`, `phone` (`TYPE=work,voice`), `mobile` (`TYPE=cell`). Bei Firmenkunden Beziehung zur Organisation mit `sort_order`; der erste wird `is_primary`. Bei Privatkunden siehe 10.4.
5. **Lieferanten → Organisationskontakte:** je `suppliers`-Zeile ein Kontakt mit **`contacts.id = suppliers.id`**, `kind = org`, `FN/ORG = name`, Anschrift. `suppliers.contact` → `suppliers.order_recipient` (wird weiterhin gedruckt) **und** zusätzlich als `NOTE` zur Sichtbarkeit. `suppliers.contact_id = suppliers.id`.
6. vCard-Erzeugung in SQL ist fehleranfällig (Escaping, Faltung). Daher: **SQL-Migration legt Struktur und Zuordnung an; ein einmaliger, idempotenter PHP-Migrationsschritt** (`bin/console contacts:migrate-legacy`, vom Migrator nach `0056` automatisch aufgerufen oder als PHP-Migrationstyp eingeführt, siehe E6) erzeugt die vCards mit der Bibliothek und füllt die Indexspalten. Bis dahin gilt der Kontakt als `pending` (Hilfsspalte oder separate Steuerungstabelle), und der Start verweigert den Betrieb, bis der Schritt vollständig ist.
7. Prüfung am Ende: Anzahl `contacts` = `customers` + `customer_contacts` + `suppliers`; jede Rolle hat `contact_id`; `PRAGMA foreign_key_check` leer. Erst danach Trigger „`contact_id` Pflicht“ und „Altspalten eingefroren“ aktivieren (Folgemigration `0057`).
8. Alte Tabellen `customer_contacts` und `customer_addresses` bleiben bestehen, werden aber eingefroren (Trigger) und nicht mehr gelesen. Entfernen frühestens in der Konsolidierung (Phase 5), nach Prüfung von `attachment_links (contact)`.

### 10.3 Identitätsübernahme (IDs)

UUIDs aus `customers`, `customer_contacts` und `suppliers` kollidieren nicht. Die Übernahme als `contacts.id`:
- macht `attachment_links (target_type='contact')` ohne Umschreiben gültig (neues Ziel `contacts`),
- erleichtert Nachvollziehbarkeit und Tests („Kunde X ↔ Kontakt X“),
- bleibt korrekt, wenn später eine Rolle per Zusammenführung auf einen anderen Kontakt zeigt (dann sind IDs ungleich – fachlich unkritisch, da Verweise immer über `contact_id` laufen).

### 10.4 Sonderfälle

| Fall | Behandlung |
|---|---|
| Firma als Kunde **und** Lieferant | zwei Kontakte, zwei Rollen; **keine** automatische Zusammenführung. Später Werkzeug „Zusammenführen“ (Administrator): Ziel-Kontakt wählen, Rollen und Beziehungen umhängen, Quellkontakt `archived` mit Ereignis `merged`. |
| Privatkunde mit Ansprechpartnern | Personenkontakte ohne Organisationsbeziehung, Ereignis/Hinweis „aus Kunde K-123 übernommen“; Kundenansicht listet sie über eine Übergangsliste (`contact_events`) bis zur manuellen Klärung. Häufigkeit vor Umsetzung per Abfrage prüfen (E7). |
| Leere Pflichtwerte (z. B. Firma ohne Namen aus Altbestand) | `FN` = Kunden-/Lieferantennummer oder „Unbenannt“, Kennzeichnung zur Nacharbeit |
| Inaktive Kunden/Lieferanten | Kontakt `archived`, Rolle `active = 0` |
| `projects.contact_id` (seit `0055` NULL) / `project_legacy_customers` | keine Änderung |
| Archivierte PDFs, `snapshot.json`, `basis_json`, `supplier_snapshot` | keine Änderung |
| Stammdaten-JSON (Lieferanten) | Export liefert weiterhin das bisherige Format (abgeleitet aus Kontakt + Rolle); Import älterer Dateien legt Kontakt + Rolle an bzw. aktualisiert sie über `supplierNumber`. `docs/master-data-json.md` anpassen. |

### 10.5 Lokale Kontakte später nach CardDAV überführen

Aktion „In Kontaktbuch verschieben“: vCard (ggf. in die Version des Zielbuchs gewandelt) per `PUT` mit `If-None-Match: *` anlegen; bei Erfolg in einer Transaktion `contacts.book_id` ändern, `contact_remote` anlegen. **`contacts.id`, Rollen, Beziehungen und Dokumente bleiben unverändert.** Umgekehrt (CardDAV → lokal) analog ohne Serverzugriff außer optionalem Löschen auf dem Server (getrennte, bestätigte Aktion).

### 10.6 Code-Umstellung zur Migration

Live-Joins (1.3) lesen Namen und Anschrift ab derselben Version aus `contacts` über `customers.contact_id`/`suppliers.contact_id`. Zur Begrenzung des Änderungsumfangs: zentrale SQL-Ausdrücke in einer kleinen Hilfsklasse (`PartnerDisplay::customerName('c')` o. ä.) statt verstreuter `CASE customer_type …`-Ausdrücke. Kein ORM, keine Views mit Schreiblogik.

---

## 11. Datenbereinigung und Historisierung

### 11.1 Löschen und Entkoppeln

| Aktion | Wirkung |
|---|---|
| Kontakt in Calight löschen (lokal) | nur ohne Rollen, Beziehungen, Dokumentverknüpfungen; sonst „Archivieren“ |
| Kontakt auf dem CardDAV-Server löschen | eigene Aktion mit Warnung; bei Rollen/Beziehungen/Dokumenten: Hinweis, dass Calight den Kontakt als „Externe Kontaktquelle nicht mehr verfügbar“ behält. `DELETE` mit `If-Match`. |
| Kontakt wird extern gelöscht | `status = source_missing`, letzte bekannte vCard bleibt lesbar (schreibgeschützt). Aktionen: „In lokales Kontaktbuch übernehmen“ (macht ihn wieder bearbeitbar) oder „Archivieren“. Ohne Rollen/Beziehungen/Dokumente wird er aus dem Cache entfernt. |
| CardDAV-Kontaktbuch entfernen | Vorschau: Anzahl Kontakte mit Rollen/Beziehungen/Dokumenten. Diese werden in ein gewähltes lokales Buch übernommen (bleiben `contacts.id`), alle übrigen Cache-Einträge werden gelöscht. Buch → `archived_at`. Der Server wird nicht verändert. |
| Rolle entfernen | „Rolle beenden“ (8.2); Löschen nur unbenutzter Rollen |

### 11.2 Datenbereinigung (`SystemPurgePlanner`)

- Neuer Bereich **„Kontakte“** (Geschäftsbereich): `contacts`, `contact_relations`, `contact_remote`, `contact_photos` (Dateispalte), `contact_events`.
- Bereich „Kunden“ umfasst künftig die **Kundenrolle** (`customers`) und die eingefrorenen Alt-Tabellen; Bereich „Lieferanten“ die Lieferantenrolle.
- Die generische Fremdschlüsselprüfung erzwingt: Kontakte nur mit Kunden- **und** Lieferantenbereich (bzw. wenn keine Rollen auf sie zeigen); Kunden nur mit allen Vorgängen (wie heute).
- **CardDAV-Kontakte:** Die Bereinigung löscht ausschließlich den lokalen Cache, **nie** Daten auf dem Server. Kontaktbücher, Verbindungen und Rechte sind Konfiguration und werden nicht bereinigt.
- Neue Lösch-/Unveränderlichkeitstrigger erhalten die `system_purge_guard`-Ausnahme; `TABLE_AREAS`/`TABLE_LABELS` ergänzen.
- `attachment_links (contact)` → Ziel künftig `contacts`; `DocumentService`/`AttachmentRepository` anpassen.

### 11.3 Datenschutz

- Personenbezogene Daten: Kontakte sind überwiegend personenbezogen (DSGVO). Zweck: Geschäftsabwicklung.
- **Löschen auf Anfrage:** Kontakte ohne Geschäftsbezug werden gelöscht. Mit Geschäftsbezug gelten Aufbewahrungspflichten (HGB § 257, AO § 147: 6/10 Jahre für Handelsbriefe/Buchungsbelege). Daher Funktion **„Kontakt anonymisieren“** (spätere Phase, E8): vCard auf Namen/Nummer reduzieren, übrige Felder entfernen; archivierte Dokumente bleiben unverändert (rechtlich begründet).
- `contact_events` speichert keine vollständigen vCards.
- `BDAY` und Fotos nur in der Detailansicht, nie in Listen, nie in PDFs.

---

## 12. UI-/UX-Konzept

Alle Elemente nach `docs/ui-guidelines.md`: Übersichtsseiten mit serverseitiger Pagination und URL-Listenstatus (`list-view.js`), Detailseiten mit Seitenkopf-Aktionen, gemeinsame Modals, Statusbadges, Icons, keine Inline-Styles (CSP).

### 12.1 Navigation

- Hauptnavigation „Allgemein“: **„Kontakte“** ersetzt „Kunden“ (`/contacts`). `/customers…` leitet in der Übergangsphase auf die entsprechenden Kontaktseiten um (bestehende Lesezeichen).
- Stammdaten → Lieferanten: zunächst Verweis „Lieferanten werden unter Kontakte verwaltet“ mit Filterlink; Entfernung in Phase 5.
- Einstellungen → **Kontakte → Kontaktbücher** (nur Administratoren).

### 12.2 Kontaktübersicht

- Spalten: Name (mit Personen-/Organisationsicon), Organisation bzw. Ansprechpartnerzahl, Rollenbadges („Kunde K-1001“, „Lieferant L-12“), Ort, Telefon/E-Mail (bevorzugt), Kontaktbuch, Status (`source_missing`, archiviert).
- Suche über `search_text`; Filter: Kontaktbuch, Rolle (Kunde/Lieferant/beides/keine), Art (Person/Organisation), Status.
- Kopfzeile je CardDAV-Buch im Filter: Synchronisationsstatus, letzter Abgleich, „Jetzt aktualisieren“.

### 12.3 Kontaktdetail (Reiter)

1. **Übersicht:** Name, Art, Kontaktbuch (mit Quelle/Status), Kommunikationsdaten (alle Werte mit Typ, bevorzugte zuerst), Anschriften mit Zweck, Website, Notizen, Kategorien.
2. **Beziehungen:** bei Organisationen Ansprechpartner (Funktion, Hauptansprechpartner), bei Personen zugeordnete Organisationen; Aktionen „Ansprechpartner zuordnen“, „Beziehung beenden“.
3. **Geschäftsrollen:** Kundenrolle (Nummer, USt-ID, kaufmännische Notiz, Status) und Lieferantenrolle (Nummer, unsere Kundennummer, Bestell-Empfängerzusatz); Aktionen „Als Kunde führen“, „Als Lieferant führen“, „Rolle beenden“.
4. **Vorgänge:** Angebote, Aufträge, Rapporte, Bestellungen – nur mit den jeweiligen Leserechten, über bestehende Dienste (wie die Objektübersicht).
5. **Dokumente:** bestehender Dokumentbereich (`document-section.js`).

### 12.4 Bearbeitung

- Ein Editor für lokale und CardDAV-Kontakte; wiederholbare Zeilen für TEL/EMAIL/ADR/URL; Speichern im Seitenkopf (UI-Regel).
- CardDAV: Hinweis „Wird direkt auf <Server> gespeichert“; während des Speicherns gesperrt; Fehler- und Konfliktdialog (6.4).
- Nicht bearbeitbare, aber erhaltene Eigenschaften: aufklappbarer Hinweis „Weitere Angaben aus dem Adressbuch (werden unverändert beibehalten)“.

### 12.5 Auswahl in Geschäftsvorgängen

Bestehendes Suchfeld für Stammdaten (UI-Richtlinie „Suchfelder für Stammdaten“): Treffer zeigen Name, Nummer, Ort und Kontaktbuch; nur passende aktive Rollen. Anlegen eines neuen Kunden aus dem Vorgang heraus: Dialog „Kontakt suchen oder neu anlegen → als Kunde führen“ (bewusste Rollenvergabe in einem Schritt, kein automatischer Nebeneffekt).

### 12.6 Kontaktbuchverwaltung

Liste der Bücher (Art, Kontakte, Status, letzter Abgleich, Rechte je Rolle). Aktionen: lokales Buch anlegen, CardDAV-Verbindung hinzufügen (Assistent: Server → Prüfung → Adressbücher auswählen → Rechte), Buch umbenennen, Rechte ändern, Buch entfernen (mit Vorschau 11.1), Verbindung prüfen, Zugangsdaten erneuern.

### 12.7 Mobil

Monteure sehen Kunden und Ansprechpartner weiter in der Auftragsansicht (7.3); keine eigene mobile Kontaktverwaltung in dieser Ausbaustufe. `tel:`/`mailto:`-Links bleiben.

---

## 13. API-Konzept

Einheitliche Antwortform `{data}` bzw. `{error, details}` (Systemaudit F-09). Alle schreibenden Routen mit CSRF, alle Routen in `AuthorizationPolicy` registriert (Standard-Verweigern, `RouteAuthorizationTest`).

| Methode | Pfad | Recht | Zweck |
|---|---|---|---|
| GET | `/api/contacts` | `contacts.read` | Liste/Suche, Filter `book`, `role`, `kind`, `status`, Pagination |
| GET | `/api/contacts/{id}` | `contacts.read` + Buch | Detail inkl. bearbeitbarer Eigenschaften mit Bezeichnern, Rollen, Beziehungen |
| POST | `/api/contacts` | `contacts.write` + Buch `write` | Anlegen (lokal oder CardDAV) |
| PATCH | `/api/contacts/{id}` | dito | Änderungsliste (5.2) + `version`/`etag` |
| POST | `/api/contacts/{id}/archive` / `restore` | dito | |
| DELETE | `/api/contacts/{id}` | dito | nur ohne Bezüge; Parameter `remote=1` für Löschen auf dem Server |
| POST | `/api/contacts/{id}/move` | dito (Quelle und Ziel) | Buchwechsel (10.5) |
| POST | `/api/contacts/{id}/customer-role` / `supplier-role` | `contacts.roles` | Rolle vergeben/ändern |
| POST | `/api/contacts/{id}/customer-role/end` / `supplier-role/end` | `contacts.roles` | Rolle beenden |
| POST/PATCH/DELETE | `/api/contacts/{id}/relations[/{relationId}]` | `contacts.roles` | Beziehungen |
| GET | `/api/contact-picker?role=customer\|supplier&q=` | Leserecht des Vorgangs | Auswahl (liefert Rollen-IDs) |
| POST | `/api/contacts/merge` | Administrator | Zusammenführen (später) |
| GET/POST/PATCH/DELETE | `/api/contact-books[/{id}]` | `contact_books.manage` | Bücher, Rechte |
| POST | `/api/contact-books/{id}/sync` | `contacts.read` + Buch | Abgleich anstoßen (gedrosselt) |
| POST | `/api/carddav-connections/test` | `contact_books.manage` | Verbindung prüfen, Adressbücher ermitteln |
| GET/POST/PATCH/DELETE | `/api/carddav-connections[/{id}]` | `contact_books.manage` | Verbindungen (Geheimnisse nur schreibend) |

Bestehende Routen `/api/customers…` bleiben in der Übergangszeit als Kompatibilitätsschicht (lesen über Kontakt + Rolle) und werden in Phase 5 entfernt.

---

## 14. Fehler- und Konfliktbehandlung

| Situation | Verhalten |
|---|---|
| Server nicht erreichbar / DNS / TLS-Fehler | Buchstatus `unreachable` bzw. `error`, Meldung ohne Zugangsdaten („Zertifikat ungültig“, „Anmeldung abgelehnt (401)“, „Server antwortet nicht“), Cache bleibt lesbar |
| `401/403` | Status `error`, Hinweis an Administrator „Zugangsdaten prüfen“ |
| `412` beim Schreiben | Konfliktdialog (6.4) |
| `507`/Quota, `413` | verständliche Meldung, nichts lokal ändern |
| Zeitüberschreitung nach Senden | „Ergebnis unbekannt – Kontakt wird neu geladen“ (6.3) |
| Abbruch während Abgleich | bereits übernommene Blöcke bleiben, `sync_token` unverändert → nächster Lauf wiederholt idempotent |
| Ungültige/manipulierte vCard | übersprungen, im Abgleichsbericht genannt; keine Teilübernahme |
| UID-Duplikat in einem Buch | zweite Ressource wird übersprungen und gemeldet (UNIQUE) |
| Ressource verschoben (neuer `href`, gleiche UID im selben Buch) | Zuordnung zum bestehenden Kontakt (gleiche `contacts.id`), Ereignis `moved` |
| UID geändert (gleicher `href`) | Kontakt behalten, UID aktualisieren, Ereignis |
| Kontakt in anderes Adressbuch verschoben | im alten Buch `source_missing`; ist das neue Buch verbunden und die UID dort eindeutig: Vorschlag „Verknüpfung übernehmen“ (Administratorbestätigung), keine automatische Umhängung |
| Serverwechsel/Neuverbindung | Aktion „Kontaktbuch neu verbinden“: neues Buch-URL, Zuordnung über UID mit Vorschau (zugeordnet / neu / nicht gefunden); nicht gefundene → `source_missing` |
| Lokaler Versionskonflikt | wie Berichte: „Der Kontakt wurde zwischenzeitlich geändert. Bitte neu laden.“ |
| Rollenauswahl beendeter Rolle | 422 mit Meldung; bestehende Vorgänge unverändert |

---

## 15. Sicherheitsrisiken und Gegenmaßnahmen

| Risiko | Gegenmaßnahme |
|---|---|
| **SSRF** über CardDAV-URL | Nur Administratoren konfigurieren. Schema `https` (bei `network_scope = private` auch `http`). DNS-Auflösung durch Calight, Prüfung **aller** Adressen; immer gesperrt: Loopback, Link-Local (inkl. `169.254.169.254`), Multicast, `0.0.0.0/8`, IPv6-ULA nur bei `private`. RFC-1918/ULA nur bei `network_scope = private`. **IP-Pinning** (`CURLOPT_RESOLVE`) gegen DNS-Rebinding. Weiterleitungen nicht automatisch folgen; nur gleiche Herkunft, erneut geprüft. Nur Ports aus Erlaubnisliste (80, 443, 5232 Radicale, konfigurierbar). |
| **Heim-/Firmennetz (Radicale)** | `network_scope = private` als ausdrückliche Einstellung mit Warnhinweis; empfohlen: HTTPS mit eigenem CA-Zertifikat (`ca_bundle_path`); HTTP im LAN nur nach Bestätigung, Hinweis auf Klartextpasswort. Docker: Container muss den Radicale-Host erreichen (Netzwerkdoku). |
| Zugangsdaten in DB/Sicherung | `sodium_crypto_secretbox`, Schlüssel aus `APP_SECRET_KEY` (Umgebungsvariable oder Datei außerhalb Datenverzeichnis); ohne Schlüssel keine CardDAV-Nutzung (klare Meldung). Datenbereinigungs-Sicherungen enthalten nur Chiffrat. Nie an Browser, nie in Logs/Fehlermeldungen (URL ohne Userinfo). |
| TLS-Missbrauch | `tls_verify` standardmäßig an; Abschalten nur mit sichtbarer Dauerwarnung im Buchstatus |
| Manipulierte/übergroße vCards | Größenlimit je Ressource (5 MiB) und je Antwort; Parser im fehlertoleranten Modus mit anschließender Validierung; nur Text; keine externen Ressourcen laden; XML-Antworten mit `LIBXML_NONET`, ohne Entitäten (XXE) |
| Große Fotos / Bilddateien | 1 MiB, Typprüfung mit `finfo`, Auslieferung über geschützte Route mit Buch-Leserecht, `Content-Type` fest, `nosniff` |
| XSS über Kontaktfelder | Ausgabe ausschließlich escaped (`$escape`, `esc()` im JS); URLs aus `URL` nur `http(s)` verlinkt; `tel:`/`mailto:` normalisiert |
| Unberechtigter Buchzugriff | zentrale SQL-Bedingung `ContactBookAccess`; Tests für jede Route; IDs aus anderen Büchern liefern 404 |
| Rollen über API umgehen | FK auf Rollentabellen + Dienstprüfung (8.3) |
| Löschen referenzierter Partner | RESTRICT + Archivierung + `source_missing` |
| Doppelte Kontakte | Hinweis beim Anlegen auf mögliche Dubletten (Name/E-Mail, nur Anzeige), Zusammenführen nur manuell |
| Gleichnamige Kontakte in verschiedenen Büchern | Buchname in Auswahl und Liste sichtbar |
| Abgleich überlastet Server/Calight | Drosselung (max. 1 Abgleich je Buch gleichzeitig, Mindestabstand 60 s für manuelle Auslösung), Blockgröße, Zeitlimits |
| Unvollständige Migration | Prüfschritt mit Zählungen und `foreign_key_check`; Start verweigert bei unvollständigem PHP-Migrationsschritt; Datensicherung vor Migration (Betriebsdoku) |
| Datenschutz | Rechte je Buch, Datenminimierung im Protokoll, Anonymisierung, keine Kontaktdaten in Logs |

---

## 16. Teststrategie

Bestehende Struktur: `app/tests/run.php` (Unit/Integration, isolierte SQLite-Dateien), `app/tests/js` (bun/node). PHP-Tests führt der Besitzer auf OMV aus.

| Ebene | Inhalt |
|---|---|
| Unit `VCardDocument` | Roundtrip 3.0 und 4.0 **byte-stabil** für unveränderte Kontakte; Erhalt von `X-`-Eigenschaften, Gruppen (`item1.`), unbekannten Parametern; QP/CHARSET-Altlasten; Zeilenfaltung mit Mehrbyte-Zeichen; gezielte Einzeländerung ändert nur die betroffene Zeile; Fotos herauslösen/wiedereinsetzen; fehlerhafte vCards |
| Unit SSRF-Prüfung | IPv4/IPv6-Bereiche, gemischte DNS-Antworten, Weiterleitungen, Ports |
| Integration Migration | Fixture mit Kunden (privat/Firma, mehrere Adressen, Ansprechpartner), Lieferanten, Vorgängen, Dokumentlinks, Nummern: Anzahl, IDs, vCard-Inhalte, FKs, `attachment_links`, unveränderte Snapshots/Prüfsummen, Idempotenz des PHP-Schritts |
| Integration Rollen | Vergabe mit Nummer, beide Rollen, Beenden, Reaktivieren, API-Umgehung (Kontakt ohne Rolle als Auftraggeber → abgelehnt), beendete Rolle bei Neuanlage abgelehnt, bei Altvorgang erhalten |
| Integration Rechte | Buchrechte je Rolle, unsichtbare Bücher, Auswahllisten, Geschäftspartner-Mindestsicht für Monteure, `RouteAuthorizationTest` |
| Integration CardDAV | **Fake-CardDAV-Server** im Test (PHP-eingebauter Webserver `php -S` mit Skript oder injizierbarer HTTP-Transport im `CardDavClient`): sync-token, Fallback, 412, fehlendes ETag, Löschung → `source_missing`, Verschiebung, UID-Wechsel, Abbruch mitten im Abgleich, Timeout |
| Integration Bereinigung | neue Bereiche, Blocker, Cache-only für CardDAV |
| JS | Editor-Änderungsliste, Konfliktdialog-Logik, Listenfilter (`list-view`) |
| Manuell | gegen echten Radicale (HTTP im LAN und HTTPS mit eigener CA), Nextcloud, Apple-Kontakte-vCards; Darstellung Desktop/Tablet/Mobil |

---

## 17. Offene Fragen und notwendige Entscheidungen

Vor der Implementierung **notwendig**:

| Nr. | Entscheidung | Empfehlung |
|---|---|---|
| E1 | Aufnahme von `sabre/vobject` als Composer-Abhängigkeit (neben `brick/math`) | ja, nach Versionsprüfung für PHP 8.4 |
| E2 | Bestätigung „Rollentabellen bleiben `customers`/`suppliers`, Kontakte zusätzlich“ statt neuer Rollentabellen | ja (risikoärmster Weg, keine FK-Umstellung) |
| E3 | Reihenfolge: Kontaktgrundlage + Integration/Oberfläche **vor** CardDAV (siehe 18) | ja |
| E4 | Schlüsselverwaltung für CardDAV-Zugangsdaten (`APP_SECRET_KEY` als Umgebungsvariable/Datei) | ja; Doku in `storage.md`/README |
| E5 | Sollen Ansprechpartner Aufträgen/Angeboten ausdrücklich zugeordnet werden (eigene Verknüpfung) oder genügt die Organisation? Betrifft Monteurssicht und spätere Dokumente | Phase 3 klären; zunächst Organisation |
| E6 | Einmaliger PHP-Migrationsschritt: Einführung eines PHP-Migrationstyps im `Migrator` oder separater Konsolenbefehl mit Startsperre | PHP-Migrationstyp (läuft zuverlässig mit `migrate`) |
| E7 | Umgang mit Privatkunden, die Ansprechpartner besitzen (Anzahl im Bestand vorher abfragen) | Personenkontakte ohne Beziehung + Hinweis |
| E8 | Anonymisierungsfunktion (DSGVO) in diesem Vorhaben oder später | später (Phase 5) |
| E9 | Lieferanten-Freitext `contact`: als `order_recipient` an der Rolle weiterführen | ja |
| E10 | Roadmap Phase 4 (bisher „CardDAV nur lesend, manuelle Kopie in Kundendatensätze“) wird durch dieses Konzept ersetzt | ja, `ROADMAP.md` bei Freigabe anpassen |

Technisch **vor Umsetzung zu verifizieren** (keine fachliche Entscheidung):
- Erweiterungen `curl`, `openssl`, `dom`, `sodium` im gebauten Image.
- Radicale-Verhalten: `sync-collection` (unterstützt), ETag-Rückgabe nach `PUT`, unterstützte vCard-Versionen.
- Leistungsfähigkeit der Live-Joins über `contacts` bei realen Datenmengen (Index auf `customers.contact_id`).
- Anzahl Kunden mit Zusatzadressen/Ansprechpartnern im Produktivbestand.

---

## 18. Entwicklungsphasen

Die vorgeschlagene Reihenfolge weicht bewusst von der Ausgangsskizze ab: **CardDAV kommt nach der Integration.** Grund: Die Umstellung der Kunden- und Lieferantenverwaltung berührt nahezu alle Module (Live-Joins, Auswahllisten, PDFs, Bereinigung). Sie muss vollständig und konsistent laufen, bevor eine externe Datenquelle hinzukommt. Jede Phase hinterlässt eine vollständig nutzbare Anwendung.

### Phase 1 – Kontaktgrundlage und Migration
- E1–E4, E6, E7, E9 entschieden; `sabre/vobject` aufgenommen.
- Migrationen `0056` (Tabellen, Standardbuch, Rollenverknüpfung, Datenübernahme) und `0057` (Pflicht-/Einfriertrigger), PHP-Migrationsschritt.
- `VCardDocument`, `ContactRepository`, `ContactService` (nur lokal), `BusinessRoleService`.
- Alle Live-Joins auf `contacts` umstellen; bestehende Kunden- und Lieferantenoberflächen arbeiten unverändert weiter, schreiben aber über Kontakt + Rolle (Kompatibilitätsschicht).
- Stammdaten-JSON für Lieferanten kompatibel halten; Datenbereinigung um neue Tabellen ergänzen.
- Tests: Migration, Roundtrip, Rollen, Bereinigung.

### Phase 2 – Kontaktoberfläche, Rollen und Beziehungen
- Menü „Kontakte“, Übersicht, Detail, Editor mit Mehrfachwerten, Rollenvergabe, Beziehungen (Ansprechpartner als eigenständige Kontakte).
- Kontaktbuchverwaltung für **lokale** Bücher, Buchrechte je Rolle (`ContactBookAccess`).
- `/customers` leitet um; Lieferantenpflege unter Stammdaten wird zum Verweis.

### Phase 3 – Einheitliche Auswahl in Geschäftsvorgängen
- Kontakt-/Rollenauswahl in Angeboten, Aufträgen, Rapporten, Berichten, Bestellungen, Artikelstamm über `/api/contact-picker` mit serverseitiger Rollen- und Buchprüfung.
- Anschriftenwahl für Dokumente (Rechnungs-/Baustellenzweck), Klärung E5.
- Monteurssicht (Mindestsicht) absichern.

### Phase 4 – CardDAV
- 4a: Verbindungen, SSRF-Schutz, Zugangsdatenverschlüsselung, Ermittlung der Adressbücher, Abgleich (inkrementell + Fallback), Lesecache, Status, `source_missing`.
- 4b: Direktes Schreiben (`PUT`/`DELETE` mit ETags), Konfliktdialog, Verschieben lokal ↔ CardDAV, Neuverbindung.
- Test-Fake-Server, manuelle Tests gegen Radicale.
- `ModuleService`: Eintrag `contacts` wird zu „CardDAV-Anbindung“ (optional aktivierbar); lokale Kontakte bleiben Basissystem.

### Phase 5 – Konsolidierung
- Alte Kunden-/Lieferanten-Oberflächen und `/api/customers…` entfernen; Rechte `customers.*` auf `contacts.*` abbilden.
- Zusammenführen (Administrator), Anonymisierung (E8).
- Optionale Konsolidierungsmigration: eingefrorene Altspalten und `customer_contacts`/`customer_addresses` entfernen (nur nach Produktivbewährung und Sicherung).
- Regressionstests, Prüfung Datenbereinigung und Berechtigungen, abschließende UI-Tests; Doku (`AGENTS.md`, `ROADMAP.md`, `master-data-json.md`, `system-purge.md`, `ui-guidelines.md`) nachziehen.
