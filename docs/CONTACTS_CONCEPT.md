# Calight – Konzept: Einheitliche Kontaktverwaltung mit lokalen und CardDAV-Kontaktbüchern

**Stand:** 16.12.2026 (Überarbeitung 1) · **Status:** Fachliche und technische Konzeption, **nicht implementiert**. Freigegebene Entscheidungen: E1, E2, E3, E4, E9, E10 (siehe Abschnitt 17).
Grundlage: Code und Migrationen bis `0055` (kundenunabhängige Objekte), `AGENTS.md`, `docs/ROADMAP.md`, `docs/ui-guidelines.md`, `docs/system-purge.md`, `docs/master-data-json.md`.

> Dieses Dokument ersetzt die frühere Planung in `ROADMAP.md`, Phase 4 („CardDAV lesend, manuelle Kontaktübernahme, keine allgemeine lokale Kontaktverwaltung“). Die Roadmap ist entsprechend angepasst (E10).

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
17. Entscheidungen und offene Fragen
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
- **Laufzeitumgebung:** `php:8.4-apache`, installierte Erweiterungen u. a. `mbstring`, `pdo_sqlite`. Im offiziellen Image sind `curl`, `openssl`, `dom`/`xml` und `sodium` einkompiliert (vor der Umsetzung im gebauten Image verifizieren); `gd` für die Aufbereitung von Kontaktfotos ist **nicht** installiert und müsste im `Dockerfile` ergänzt werden. **Kein Cron im Container.** Einzige fachliche Composer-Bibliothek ist `brick/math`.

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
6. **Ansprechpartner sind eigenständige Kontakte.** Die Beziehung „Person ist Ansprechpartner für Organisation oder Person“ (mit Funktion) liegt in Calight, unabhängig vom Kontaktbuch. Für Privatpersonen wird keine künstliche Organisation erzeugt.
7. **CardDAV schreibt direkt.** Eine Änderung an einem CardDAV-Kontakt gilt erst nach erfolgreicher Serverantwort als gespeichert. Keine Offline-Warteschlange, keine verdeckten Wiederholungen.
8. **Der Cache ist nie eine zweite Datenquelle.** CardDAV-Kontakte sind lokal nur über den Schreibweg zum Server änderbar.
9. **Historische Geschäftsbeziehungen bleiben erhalten.** Externes Löschen, Entfernen eines Kontaktbuchs oder Beenden einer Rolle löscht keine Geschäftsvorgänge, Nummern oder Archive. Keine stillen Kaskaden.
10. **Keine automatische Zusammenführung** anhand von Namen, Anschriften oder E-Mail-Adressen. Zusammenführen nur ausdrücklich durch einen Administrator.
11. **Nummernkreise unverändert:** `customer`/`supplier` werden bei Vergabe der Rolle verbraucht, nicht beim Anlegen eines Kontakts.
12. **Geschäftsvorgänge sind unabhängig von CardDAV-Erreichbarkeit.** Bekannte Geschäftspartner bleiben nutzbar, wenn der Server ausfällt.
13. **Basissystem:** Kontakte und lokale Kontaktbücher gehören zum Basissystem; CardDAV ist optional konfigurierbar.
14. **Neue Identität:** Jeder Kontakt erhält eine neue, eigenständige UUID. Rollen-IDs (`customers.id`, `suppliers.id`) bleiben unverändert und sind weiterhin das Ziel aller Geschäftsreferenzen.
15. **Die Original-vCard ist vollständig führend**, einschließlich eingebetteter Fotos und unbekannter Eigenschaften. Abgeleitete Daten (Suchindex, Anzeigebild) sind jederzeit aus ihr neu erzeugbar.
16. **Keine teilweise umgestellte Anwendung:** Die Geschäftslogik arbeitet entweder vollständig auf dem bisherigen oder vollständig auf dem neuen Modell. Umgeschaltet wird erst nach vollständiger, geprüfter Datenübernahme.

---

## 3. Architekturübersicht

```
┌──────────────────────────── Calight (SQLite) ─────────────────────────────┐
│                                                                            │
│  contact_books ──< contacts >── contact_relations (Ansprechpartner für …)    │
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
| `secret_ciphertext` | TEXT | Passwort/App-Token, mit `sodium_crypto_secretbox` verschlüsselt (dauerhafter Schlüssel außerhalb der DB, siehe 15.1) |
| `auth_scheme` | TEXT NOT NULL | `basic`, `digest`, `bearer` (CHECK) |
| `tls_verify` | INTEGER NOT NULL DEFAULT 1 | 0 nur mit ausdrücklicher Warnung |
| `ca_bundle_path` | TEXT | optional eigenes CA-Zertifikat (Radicale mit eigener CA) |
| `network_scope` | TEXT NOT NULL DEFAULT 'public' | `public` oder `private` (erlaubt RFC-1918-Ziele, siehe 15) |
| `status` | TEXT NOT NULL | `active`, `disabled`, `error`, `credentials_missing` (Schlüssel fehlt oder passt nicht, 15.1) |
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

Führend ist die **vollständige Original-vCard** (`vcard`), unverändert so, wie sie aus dem Kontaktbuch kam oder in Calight erzeugt wurde – **einschließlich eingebetteter Fotos, unbekannter Eigenschaften, Parameter und Gruppen**. Die übrigen Spalten sind ein bei jedem Schreiben neu berechneter Such- und Anzeigeindex (abgeleitet, jederzeit neu erzeugbar). Es gibt **keine** Kindtabellen für Telefon, E-Mail oder Anschrift (keine doppelte Datenhaltung).

| Spalte | Typ | Regel |
|---|---|---|
| `id` | TEXT PK | **neue** UUID, unabhängig von Kunden-, Lieferanten- und Ansprechpartner-IDs |
| `book_id` | TEXT NOT NULL → `contact_books` RESTRICT | |
| `kind` | TEXT NOT NULL | CHECK `individual`/`org` (vCard `KIND`; `group`/`location` werden beim Abgleich als nicht unterstützt übersprungen und gezählt) |
| `vcard` | TEXT NOT NULL | vollständige Original-vCard (Version des Kontaktbuchs), inklusive Fotos; CHECK Länge ≤ 10 MiB |
| `vcard_sha256` | TEXT NOT NULL | Prüfsumme von `vcard` (Integrität, Änderungserkennung) |
| `vcard_version` | TEXT NOT NULL | `3.0`/`4.0` |
| `uid` | TEXT NOT NULL | vCard-`UID`; lokal erzeugt als `urn:uuid:<id>` |
| `display_name` | TEXT NOT NULL | aus `FN` |
| `sort_name` | TEXT NOT NULL | Nachname, Vorname bzw. Organisation, für Sortierung |
| `organization` | TEXT NOT NULL DEFAULT '' | erstes `ORG` |
| `search_text` | TEXT NOT NULL | normalisiert: Namen, ORG, alle E-Mails, Telefonnummern (Ziffern), PLZ/Orte, Kategorien |
| `primary_email`, `primary_phone`, `primary_city` | TEXT NOT NULL DEFAULT '' | bevorzugte Werte (`PREF`) für Listen |
| `status` | TEXT NOT NULL DEFAULT 'active' | `active`, `archived`, `source_missing` |
| `source_missing_since` | TEXT | gesetzt bei `source_missing` |
| `version` | INTEGER NOT NULL DEFAULT 1 | optimistische Sperre für lokale Bearbeitung (wie Berichte) |
| `created_at`, `updated_at` | TEXT NOT NULL | |

Indizes: (`book_id`, `sort_name` NOCASE), (`status`), (`uid`); Volltext optional per FTS5 erst bei Bedarf (Phase 5), zunächst `LIKE` auf `search_text`.
UNIQUE: (`book_id`, `uid`) – innerhalb eines Kontaktbuchs ist eine UID eindeutig.

**Größe:** vCards über 10 MiB (praktisch nur durch sehr große eingebettete Fotos) werden beim Abgleich nicht übernommen und im Abgleichsbericht genannt; sie werden **nie gekürzt**. Ist ein solcher Kontakt bereits referenziert, bleibt die letzte vollständige Fassung erhalten und der Kontakt wird als „Serverfassung zu groß“ gekennzeichnet.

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

### 4.6 `contact_photos` (abgeleiteter Anzeigecache)

Das Foto bleibt **immer** in `contacts.vcard`. `contact_photos` enthält nur eine für die Anzeige aufbereitete, verkleinerte Kopie und ist jederzeit aus der vCard neu erzeugbar.

| Spalte | Typ | Regel |
|---|---|---|
| `contact_id` | TEXT PK → `contacts` CASCADE | Kaskade zulässig: reiner Ableitungscache |
| `source_sha256` | TEXT NOT NULL | Prüfsumme der Fotodaten in der vCard; ändert sie sich, wird neu erzeugt |
| `mime_type` | TEXT NOT NULL | Ausgabe immer `image/jpeg` (neu kodiert, max. 256 × 256 px) |
| `storage_path` | TEXT NOT NULL | relativ unter `APP_DOCUMENTS_PATH/contact-photos/` |
| `created_at` | TEXT NOT NULL | |

Ist die Aufbereitung nicht möglich (unbekanntes Format, defekt, zu groß zum Dekodieren), entsteht kein Eintrag; angezeigt wird ein Platzhalter. Die vCard bleibt unverändert.

### 4.7 `contact_relations`

Eine Beziehung „**Person ist Ansprechpartner für** Bezugskontakt“. Bezugskontakt ist meist eine Organisation, kann aber auch eine Person sein (Privatkunde mit Ansprechpartner, z. B. Hausverwaltung oder Angehöriger). Dadurch entsteht für Privatkunden **keine künstliche Organisation**.

| Spalte | Typ | Regel |
|---|---|---|
| `id` | TEXT PK | |
| `person_contact_id` | TEXT NOT NULL → `contacts` RESTRICT | Ansprechpartner; Trigger: `kind = 'individual'` |
| `target_contact_id` | TEXT NOT NULL → `contacts` RESTRICT | Bezugskontakt (`org` oder `individual`) |
| `function` | TEXT NOT NULL DEFAULT '' | z. B. „Technischer Leiter“, „Hausverwaltung“ |
| `department` | TEXT NOT NULL DEFAULT '' | |
| `is_primary` | INTEGER NOT NULL DEFAULT 0 | Hauptansprechpartner des Bezugskontakts; partieller UNIQUE (`target_contact_id`) `WHERE is_primary = 1 AND ended_at IS NULL` |
| `sort_order` | INTEGER NOT NULL DEFAULT 0 | Reihenfolge (übernimmt `customer_contacts.sort_order`) |
| `ended_at` | TEXT | Beziehung beendet, bleibt historisch sichtbar |
| `created_by_user_id` | TEXT → `users` RESTRICT | NULL bei Migration |
| `created_at`, `updated_at` | TEXT NOT NULL | |

UNIQUE (`person_contact_id`, `target_contact_id`) verhindert doppelte Beziehungen. CHECK `person_contact_id <> target_contact_id`. Kontakte aus unterschiedlichen Kontaktbüchern dürfen verknüpft werden. Die Oberfläche bezeichnet die Beziehung bei Organisationen als „Ansprechpartner bei“, bei Personen als „Ansprechpartner für“.

### 4.8 Kundenrolle: bestehende Tabelle `customers`

`customers` bleibt als **Rollentabelle** erhalten. Alle bestehenden Fremdschlüssel bleiben unverändert gültig.

Änderungen per `ALTER TABLE … ADD COLUMN`:

| Spalte | Typ | Regel |
|---|---|---|
| `contact_id` | TEXT REFERENCES `contacts(id)` ON DELETE RESTRICT | wird erst im Umschaltschritt (10.5) gesetzt und ab dann per Trigger Pflicht; partieller UNIQUE-Index `WHERE contact_id IS NOT NULL` (höchstens eine Kundenrolle je Kontakt) |
| `role_ended_at` | TEXT | Kundenrolle beendet (statt Löschen) |

Bleibende Rollen-Spalten: `customer_number`, `vat_id`, `notes` (als kaufmännische Notiz), `active`, `created_at`, `updated_at`.
Spalten mit Kontaktdaten (`customer_type`, `company_name`, `first_name`, `last_name`, Anschrift, `email`, `phone`, `website`) werden ab der Umstellung **nicht mehr gelesen oder geschrieben**. Sie bleiben als eingefrorener Altbestand stehen (Trigger verhindert Änderungen), weil `DROP COLUMN` unter aktiven Fremdschlüsseln und Triggern unnötiges Risiko ohne Nutzen ist. Entfernen frühestens in einer späteren Konsolidierungsmigration nach erfolgreicher Produktivphase.

`customers.copied_from_id` bleibt historisch; die Kopierfunktion für Kunden entfällt (Kontakte werden kopiert, die Rolle nicht).

### 4.9 Lieferantenrolle: bestehende Tabelle `suppliers`

Analog: `suppliers.contact_id` (RESTRICT, im Umschaltschritt gesetzt, danach Pflicht, partiell UNIQUE), `role_ended_at`.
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
| Datenmigration | je Block eine Transaktion (wiederaufnehmbar); Umschaltung in **einer** Transaktion (siehe 10) |

### 4.12 Integritätsprüfungen (Trigger)

- `customers`/`suppliers`: `contact_id` nach Übernahme Pflicht; eingefrorene Altspalten unveränderlich.
- `contact_relations`: Ansprechpartner ist eine Person; Bezugskontakt beliebiger Art; keine Selbstbeziehung.
- `contacts.vcard_sha256` muss zu `vcard` passen (Prüfung im Dienst und in der Migrationsprüfung; kein Trigger, da SQLite keine SHA-256-Funktion bietet).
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

- **Eingebettete Fotos bleiben vollständig in der führenden vCard** (`PHOTO` mit `data:`-URI bzw. `ENCODING=b`). Sie werden weder entfernt noch durch Platzhalter ersetzt; beim Zurückschreiben geht die vCard unverändert mit Foto an den Server.
- Für die Anzeige erzeugt Calight eine verkleinerte JPEG-Kopie in `contact_photos` (4.6), nur wenn das Bild als JPEG/PNG/GIF mit `finfo` erkannt und mit GD dekodierbar ist (GD im Image prüfen). Andernfalls Platzhalter.
- Listen und Auswahllisten laden **nie** die vCard mit Foto, sondern nur Indexspalten; die Detailseite lädt das aufbereitete Bild über eine geschützte Route.
- Ein neues oder geändertes Foto im Editor wird vor dem Einbetten auf höchstens 1 MiB und 1024 px begrenzt (Neukodierung); nur dieses neu gesetzte Foto wird verändert.
- **Referenzierte Fotos (URL) werden nie serverseitig abgerufen** (SSRF, Datenschutz); angezeigt wird ein Platzhalter, die URL bleibt in der vCard erhalten.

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

### 7.3 Kontaktbuchrechte und Geschäftspartnerinformationen

Zwei getrennte Ebenen:

| Ebene | Geschützt durch | Inhalt |
|---|---|---|
| **Kontaktverwaltung** | `contacts.read`/`contacts.write` **und** Buchrecht | vollständiger Kontakt: alle Kommunikationsdaten, Anschriften, Notizen, Kategorien, Foto, Beziehungen, Rollenpflege, Kontakt-Detailseite |
| **Geschäftspartnerinformation** | ausschließlich das Leserecht des **Geschäftsvorgangs** (`offers.read`, `orders.read` mit `OrderVisibility`, `purchases.read`, `reports.read`, `workreports.read`, …) | die für diesen Vorgang nötigen Angaben: Name, Kunden-/Lieferantennummer, die im Vorgang verwendete Anschrift (Rechnung/Baustelle), bei Lieferanten Bestell-Empfängerzusatz und unsere Kundennummer, bei Aufträgen die bisher angezeigten Ansprechpartner der Kundenorganisation (Name, Funktion, Telefon, E-Mail) |

Regeln:
- Geschäftspartnerinformationen liefert der jeweilige **Fachdienst** (`OfferService`, `OrderService`, `PurchaseOrderService`, …) über eine gemeinsame, schmale Hilfsklasse (`BusinessPartnerInfo`) aus Rolle und Kontakt. Sie prüft **kein** Buchrecht und gibt nie die vollständige vCard heraus.
- Ein fehlendes Buchrecht führt nie dazu, dass ein bereits berechtigter Vorgang leer, unvollständig oder nicht mehr druckbar ist. Das gilt auch für Kontakte mit Status `source_missing` (Anzeige aus der letzten bekannten Fassung).
- Ohne Buchrecht wird der Name **nicht** als Link zur Kontaktdetailseite dargestellt.
- PDFs (Angebot, Auftrag, Bestellung, Rapport usw.) nutzen dieselben Geschäftspartnerinformationen; archivierte PDFs und Snapshots bleiben unverändert.
- **Neue Zuordnungen** (Kunde für ein neues Angebot wählen, Lieferant für eine Bestellung) erfordern dagegen das Buchrecht (7.4), weil dabei der Kontaktbestand durchsucht wird.
- Monteure behalten damit ihre heutige Sicht in Aufträgen, Berichten und Rapporten, ohne Rechte an Kontaktbüchern. Ob Ansprechpartner Aufträgen künftig ausdrücklich zugeordnet werden, bleibt offen (E5).

### 7.4 Auswahllisten

Kontakt-Auswahllisten (Angebot, Auftrag, Bestellung, Artikel) zeigen nur Rollen (`customers`/`suppliers`), deren Kontakt in einem für die Rolle lesbaren Buch liegt. Der Server prüft beim Speichern zusätzlich Rolle **und** Buchrecht.

### 7.5 Zugangsdaten

CardDAV-Zugangsdaten werden nie an den Browser ausgeliefert („gesetzt“/„nicht gesetzt“), nie protokolliert und nur serverseitig für Anfragen entschlüsselt. Schlüsselverwaltung siehe 15.1.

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

`contact_relations` (4.7): Person ist Ansprechpartner für eine Organisation oder eine Person, mit Funktion, Abteilung, Hauptansprechpartner, Reihenfolge und optionalem Ende. Eine Person kann Ansprechpartner mehrerer Organisationen sein; eine Organisation hat beliebig viele Ansprechpartner. Kontakte aus verschiedenen Büchern dürfen verknüpft werden.

### 9.2 Regeln

- Doppelte Beziehung: UNIQUE (Person, Organisation). Eine beendete Beziehung wird reaktiviert statt neu angelegt.
- Widersprüche: Der Ansprechpartner muss `individual` sein (Trigger); Selbstbeziehungen sind verboten.
- Ein Kontakt mit Beziehungen kann nicht gelöscht werden; er wird archiviert oder die Beziehungen werden vorher ausdrücklich beendet.
- `source_missing` eines verknüpften Kontakts: Beziehung bleibt sichtbar mit Kennzeichnung.
- Sichtbarkeit: Eine Beziehung wird nur angezeigt, wenn beide Kontakte für den Benutzer lesbar sind; sonst „1 weiterer Ansprechpartner (keine Berechtigung)“.

### 9.3 Abbildung in vCard

- `ORG` und `TITLE` der Person werden beim Anlegen einer Beziehung zu einer Organisation **nicht automatisch** geändert (die vCard bleibt Eigentum des Kontaktbuchs). Der Editor bietet an, ORG/TITLE passend zu setzen.
- `RELATED` (vCard 4.0) wird gelesen und erhalten, aber nicht als führende Beziehungsquelle verwendet: Es gibt keine verlässliche Interoperabilität (vCard 3.0 kennt es nicht, Apple nutzt `X-ABRELATEDNAMES`, Verweise per UID sind buchübergreifend nicht auflösbar). Führend ist `contact_relations`.
- Optional (spätere Phase): beim Import Vorschläge aus `ORG`-Übereinstimmungen anzeigen, **nur als Vorschlag** mit Bestätigung.

---

## 10. Migration bestehender Daten

### 10.1 Grundsätze

1. **Rollen-IDs bleiben, Kontakte kommen mit neuen IDs hinzu.** `customers.id` und `suppliers.id` ändern sich nicht. Alle Fremdschlüssel aus Angeboten, Aufträgen, Rapporten, Berichten, Materialanforderungen, Bestellungen und Artikeln, alle `assigned_numbers` und alle `attachment_links (target_type='customer')` bleiben unverändert gültig. Kein Tabellenneubau, keine Änderung an Snapshots, `basis_json`, `supplier_snapshot` oder Archiv-PDFs.
2. **Jeder Kontakt erhält eine neue UUID.** Die Herkunft jedes Kontakts und jeder Beziehung steht in einer Zuordnungstabelle (`contact_migration_map`). Polymorphe Verweise auf Ansprechpartner (`attachment_links (target_type='contact')`) werden ausschließlich über diese Tabelle umgeschrieben.
3. **Ausfallsicher und wiederaufnehmbar:** Die Übernahme läuft in kleinen, idempotenten Blöcken. Ein Abbruch an jeder Stelle hinterlässt einen konsistenten Zustand, ein erneuter Start setzt fort.
4. **Keine teilweise umgestellte Anwendung:** Bis zur Umschaltung bleiben die bisherigen Tabellen die einzige Datenquelle der Geschäftslogik. Die neue Anwendungsversion bedient keine fachlichen Anfragen, bevor die Umschaltung abgeschlossen ist. Die Umschaltung ist eine einzige Transaktion.
5. **Erst prüfen, dann umschalten:** Umgeschaltet wird nur nach vollständig bestandener Integritätsprüfung (10.6).
6. **Keine automatische Zusammenführung** anhand von Namen, Anschriften oder E-Mail-Adressen.

### 10.2 Bestandsprüfung vor der Umsetzung

Vor Beginn von Phase 1 auf einer **Kopie** des Produktivbestands (nur lesend) ausführen; die Ergebnisse bestimmen die Testfixtures und die Sonderfallbehandlung:

```sql
-- Kunden je Art
SELECT customer_type, COUNT(*) FROM customers GROUP BY customer_type;
-- Ansprechpartner je Kundenart (Anzahl Ansprechpartner, Anzahl betroffener Kunden)
SELECT c.customer_type, COUNT(*), COUNT(DISTINCT cc.customer_id)
FROM customer_contacts cc JOIN customers c ON c.id = cc.customer_id GROUP BY c.customer_type;
-- Zusatzadressen je Typ
SELECT address_type, COUNT(*) FROM customer_addresses GROUP BY address_type;
-- Dokumentverknüpfungen je Zieltyp
SELECT target_type, COUNT(*) FROM attachment_links GROUP BY target_type;
-- Leere Pflichtnamen, inaktive Datensätze, Lieferanten mit Kontaktfreitext
SELECT COUNT(*) FROM customers WHERE (customer_type = 'company' AND trim(company_name) = '')
    OR (customer_type = 'private' AND trim(first_name || last_name) = '');
SELECT SUM(active = 0) FROM customers;  SELECT SUM(active = 0), SUM(trim(contact) <> '') FROM suppliers;
-- Ansprechpartner ohne Namen (nur Kommunikationsdaten)
SELECT COUNT(*) FROM customer_contacts WHERE trim(first_name || last_name) = '';
```

Stand der lokalen Entwicklungsdatenbank (`database/app.sqlite`, Schema `0055`, 16.12.2026): 2 Firmenkunden, 1 Privatkunde, **keine** Ansprechpartner, 1 Zusatzadresse, 1 Lieferant, keine Dokumentverknüpfungen. Dieser Bestand ist nicht repräsentativ. Für den Produktivbestand im Docker-Volume liegen keine Zahlen vor; die Abfragen sind dort vor der Umsetzung auszuführen.

### 10.3 Stufenmodell

| Stufe | Inhalt | Anwendung | Rückweg |
|---|---|---|---|
| 0 Sicherung | Pflichtsicherung der Datenbank vor dem Update (`VACUUM INTO` bzw. Kopie bei gestoppter Anwendung, mit SHA-256). `contacts:migrate` verlangt Pfad oder Prüfsumme dieser Sicherung und trägt sie in `contact_migration_runs` ein; ohne Nachweis keine Übernahme. (Ein CardDAV-Schlüssel existiert zu diesem Zeitpunkt noch nicht.) | bisherige Version, danach gestoppt | – |
| 1 Schema | Migration `0056_contacts.sql`: **nur additive** Tabellen (Abschnitt 4), `customers.contact_id`/`suppliers.contact_id`/`role_ended_at`/`order_recipient` als NULL-Spalten, Zuordnungs- und Laufprotokoll-Tabellen, lokales Standardkontaktbuch, **keine** Trigger auf Alttabellen | bisherige Version wäre noch voll lauffähig | vorherige Programmversion starten |
| 2 Übernahme | PHP-Schritt `contacts:migrate`: Kontakte und Beziehungen in Blöcken erzeugen (10.4) | Wartungsmodus | Fortsetzen oder `--discard` |
| 3 Prüfung | Integritätsprüfung (10.6), Ergebnis in `contact_migration_runs` | Wartungsmodus | Fehler beheben, Stufe 2 fortsetzen |
| 4 Umschaltung | Migration `0057_contacts_switch.sql`, **eine** Transaktion (10.5); läuft nur bei bestandener Prüfung | danach neue Geschäftslogik | nur über Sicherung (10.7) |
| 5 Freigabe | Startsperre gibt den Betrieb frei | normaler Betrieb | Sicherung |

**Startsperre:** Die neue Programmversion prüft beim Start (Muster `StoragePaths`), ob `contact_migration_runs` einen erfolgreichen Umschaltlauf enthält. Solange nicht, beantwortet sie alle Seiten und APIs mit einer Wartungsseite (HTTP 503) – auch Lesezugriffe, damit nie Daten aus einem halb übernommenen Stand angezeigt werden. Die bisherige Programmversion kennt die neuen Tabellen nicht und bleibt bis einschließlich Stufe 3 lauffähig (additive Änderungen); sie darf während Stufe 2–3 aber nicht parallel schreiben (Wartungsmodus bzw. Container gestoppt). Änderungen an Altdaten zwischen zwei Übernahmeläufen werden zusätzlich über Prüfsummen erkannt (10.4).

**Ablauf im Betrieb** (Dokumentation in `docs/README.md`):
1. Sicherung anlegen (Stufe 0).
2. Neue Version deployen; `php bin/console migrate` wendet `0056` an und bricht bei `0057` mit dem Hinweis „Kontaktübernahme noch nicht geprüft“ ab (Vorbedingung, siehe 10.5); `0056` bleibt angewendet.
3. `php bin/console contacts:migrate` (Übernahme + Prüfung, wiederholbar bis „bestanden“).
4. `php bin/console migrate` wendet `0057` an (Umschaltung).
5. Start; Startsperre gibt frei.

Ob der Migrator den PHP-Schritt künftig selbst vor `0057` aufruft, ist offene Entscheidung E6; der Ablauf oben funktioniert auch ohne diese Erweiterung.

### 10.4 Übernahme (Stufe 2)

**Neue Hilfstabellen** (Teil von `0056`):

`contact_migration_map`

| Spalte | Regel |
|---|---|
| `source_table` | CHECK `customers`, `customer_contacts`, `suppliers` |
| `source_id` | bisherige ID |
| `source_sha256` | Prüfsumme der kanonisch serialisierten Altzeile (inkl. Zusatzadressen bei Kunden) zum Übernahmezeitpunkt |
| `contact_id` | → `contacts` RESTRICT; neue UUID |
| `relation_id` | → `contact_relations` RESTRICT; nur bei Ansprechpartnern mit Bezugskontakt |
| `migrated_at` | |
| PK | (`source_table`, `source_id`); UNIQUE (`contact_id`) |

`contact_migration_runs`: `id`, `started_at`, `finished_at`, `stage` (`copy`, `verify`, `switch`), `status` (`running`, `succeeded`, `failed`), `counts_json`, `report_json` (Prüfergebnisse ohne personenbezogene Inhalte), `backup_sha256`, `actor` (Konsole). Unveränderlich nach Abschluss (Trigger mit `system_purge_guard`-Ausnahme).

**Regeln je Quelle:**

| Quelle | Ergebnis |
|---|---|
| `customers` (`company`) | Organisationskontakt: `KIND:org`, `FN`/`ORG` = Firmenname, Hauptanschrift als `ADR;TYPE=work;PREF=1;X-CALIGHT-PURPOSE=invoice`, weitere `customer_addresses` als `ADR` mit Zweck (`invoice`/`site`/`other`) und `LABEL` in `sort_order`-Reihenfolge, `EMAIL`, `TEL;TYPE=work,voice`, `URL`. Sind bei einem Firmenkunden zusätzlich Vor-/Nachname gefüllt, werden sie verlustfrei als `N` übernommen. |
| `customers` (`private`) | Personenkontakt: `KIND:individual`, `N`/`FN` aus Vor-/Nachname, ggf. `ORG` aus `company_name`, Anschriften und Kommunikationsdaten wie oben (`TYPE=home`). |
| `customer_contacts` eines Firmenkunden | Personenkontakt + Beziehung „Ansprechpartner bei“ zur Organisation; Anrede → `N`-Präfix, `function` → `contact_relations.function` **und** `TITLE`, `email` → `EMAIL;TYPE=work`, `phone` → `TEL;TYPE=work,voice`, `mobile` → `TEL;TYPE=cell`; `sort_order` übernommen, erster Ansprechpartner `is_primary`. |
| `customer_contacts` eines Privatkunden | Personenkontakt + Beziehung „**Ansprechpartner für**“ zum Personenkontakt des Privatkunden (4.7) mit Funktion und Reihenfolge – **verlustfrei, ohne künstliche Organisation**. Kein `ORG`. |
| `customer_contacts` ohne Namen | `FN` aus Funktion, sonst „Ansprechpartner von <Kundennummer>“; Ereignis zur Nacharbeit |
| `suppliers` | Organisationskontakt mit Name und Anschrift; Freitext `contact` → `suppliers.order_recipient` (E9, wird weiter gedruckt) und zusätzlich als `NOTE` |
| Kaufmännische Felder | bleiben in den Rollen: `customers.customer_number`, `vat_id`, `notes`, `active`; `suppliers.supplier_number`, `customer_number`, `active` |
| Inaktive Kunden/Lieferanten | Kontakt `archived`, Rolle unverändert `active = 0` |
| Leere Pflichtnamen | `FN` = Kunden-/Lieferantennummer bzw. „Unbenannt“, Ereignis zur Nacharbeit |

Alle Kontakte landen im lokalen Standardbuch „Calight“ als vCard 4.0, erzeugt mit `sabre/vobject` (keine vCard-Erzeugung in SQL). `customers.notes` wird **nicht** in `NOTE` verdoppelt (kaufmännische Notiz der Rolle).

**Wiederaufnahme und Idempotenz:**
- Verarbeitung je Quelltabelle in fester Reihenfolge (`customers` → `suppliers` → `customer_contacts`, weil Beziehungen den Bezugskontakt brauchen), sortiert nach `rowid`, in Blöcken von z. B. 200 Zeilen; **je Block eine Transaktion** (Kontakte, Beziehungen, Zuordnungszeilen, Ereignisse).
- Bereits zugeordnete Zeilen (`contact_migration_map`) werden übersprungen, wenn `source_sha256` unverändert ist. Hat sich die Altzeile seit der Übernahme geändert, wird der zugehörige Kontakt in einem Block neu erzeugt (vCard ersetzt, gleiche `contact_id`).
- Gelöschte Altzeilen (nur theoretisch, da Wartungsmodus) werden in der Prüfung als Fehler gemeldet; sie verhindern die Umschaltung.
- Ein Abbruch (Prozessende, Stromausfall, voller Datenträger) verliert höchstens den laufenden Block (SQLite-WAL-Transaktion).

### 10.5 Umschaltung (Stufe 4, Migration `0057`)

`0057_contacts_switch.sql` läuft wie jede Migration in einer Transaktion:

1. **Vorbedingung:** Einfügen in eine Hilfstabelle mit `CHECK (ok = 1)` aus dem letzten Prüflauf (`stage = 'verify' AND status = 'succeeded'` und keine spätere Übernahme). Ist die Prüfung nicht bestanden, schlägt die Migration fehl und **nichts** wird geändert.
2. `customers.contact_id` und `suppliers.contact_id` aus `contact_migration_map` setzen.
3. `attachment_links` mit `target_type = 'contact'`: `target_id` von `customer_contacts.id` auf `contact_migration_map.contact_id` umschreiben. Das CHECK der Spalte `target_type` bleibt unverändert (`contact` bezeichnet künftig `contacts`). `target_type = 'customer'` bleibt auf `customers.id` (Kundenrolle) – fachlich „Dokument zum Kunden“.
4. Trigger aktivieren: `contact_id` Pflicht bei neuen und geänderten Rollen; Kontaktspalten von `customers`/`suppliers` eingefroren; `customer_contacts` und `customer_addresses` unveränderlich (Löschen nur mit `system_purge_guard`).
5. Abschlussprüfung in derselben Transaktion (Anzahl gesetzter `contact_id` = Anzahl Rollen; alle `contact`-Links auflösbar). Weicht etwas ab, bricht die Migration über dieselbe CHECK-Technik ab.
6. Laufprotokoll `stage = 'switch'`, `status = 'succeeded'`.

Erst danach gibt die Startsperre die neue Programmversion frei. Die bisherigen Tabellen und Spalten bleiben unverändert lesbar als Nachweis; ihr Entfernen ist frühestens Teil der Konsolidierung (Phase 5).

### 10.6 Integritätsprüfungen (Stufe 3)

Alle Prüfungen müssen bestanden sein; das Ergebnis steht in `contact_migration_runs.report_json` (nur Zahlen und IDs, keine Kontaktinhalte).

| Nr. | Prüfung |
|---|---|
| P1 | Vollständigkeit: jede Zeile aus `customers`, `suppliers`, `customer_contacts` hat genau eine Zuordnung; keine Zuordnung ohne Quelle |
| P2 | Aktualität: `source_sha256` jeder Zuordnung entspricht der aktuellen Altzeile |
| P3 | Eindeutigkeit: jede `contact_id` genau einmal zugeordnet; keine Kontakte ohne Zuordnung (außer nach der Umschaltung neu angelegte) |
| P4 | vCard-Gültigkeit: jede vCard parst fehlerfrei, `vcard_sha256` stimmt, `FN` nicht leer, `UID` vorhanden und im Buch eindeutig |
| P5 | **Feldweiser Vergleich:** aus der vCard zurückgelesene Werte stimmen mit der Altzeile überein (Namen, Firma, jede Anschrift inkl. Zweck und Reihenfolge, E-Mail, Telefon, Mobil, Website, Funktion, Anrede); bei Lieferanten zusätzlich `order_recipient` = `contact` |
| P6 | Beziehungen: Anzahl = Anzahl `customer_contacts`; Bezugskontakt = Kontakt des jeweiligen Kunden; Ansprechpartner sind Personen; genau ein `is_primary` je Kunde mit Ansprechpartnern |
| P7 | Art: `company → org`, `private → individual` |
| P8 | Dokumentverknüpfungen: jede `attachment_links (contact)`-Zeile hat eine Zuordnung; nach Umschreibung keine Kollision im Primärschlüssel |
| P9 | **Unveränderte Geschäftsdaten:** Prüfsummen (Verfahren wie `SystemPurgeBackup::contentHash`) über `offers`, `orders`, `work_reports`, `daily_reports`, `material_requests`, `purchase_orders`, `cost_items`, `assigned_numbers`, `number_ranges`, `number_range_history`, `attachment_links (customer)`, `project_legacy_customers` zu Beginn des jeweiligen Übernahmelaufs und nach der Prüfung identisch (Übernahme und Prüfung verändern keine Geschäftsdaten) |
| P10 | `PRAGMA foreign_key_check` leer, `PRAGMA integrity_check` = `ok` |
| P11 | Nummern: jede Kunden-/Lieferantennummer weiterhin genau einmal in `assigned_numbers` bzw. unverändert in den Rollen |

### 10.7 Wiederherstellung

| Situation | Vorgehen |
|---|---|
| Abbruch in Stufe 2 | `contacts:migrate` erneut starten (setzt fort) |
| Prüfung in Stufe 3 fehlgeschlagen | Bericht auswerten; Altdaten korrigieren **mit der bisherigen Programmversion** oder Übernahmeregel korrigieren (neue Programmversion); `contacts:migrate` erneut; bei Bedarf `contacts:migrate --discard`: löscht alle übernommenen Kontakte, Beziehungen und Zuordnungen (nur erlaubt, solange keine Umschaltung erfolgt ist) |
| Neue Version soll vor der Umschaltung zurückgenommen werden | bisherige Programmversion starten; die additiven Tabellen aus `0056` stören nicht. Bei einer späteren Wiederholung setzt die neue Version mit `--discard` oder Fortsetzen an. |
| Fehler in `0057` | Transaktion wird vollständig zurückgerollt; Zustand wie nach Stufe 3 |
| Fachlicher Fehler nach der Umschaltung | Anwendung stoppen, Sicherung aus Stufe 0 zurückspielen (Datenbankdatei ersetzen, WAL/SHM entfernen, Prüfsumme gegen Nachweis), bisherige Programmversion starten. Änderungen seit der Umschaltung gehen dabei verloren; deshalb Abnahme direkt nach Freigabe (Checkliste: Stichproben Kunden/Lieferanten/Ansprechpartner, ein Angebot drucken, eine Bestellung öffnen, Dokumente am Kunden). |
| Dateien | Die Migration verändert keine Dateien unter `APP_OFFERS_PATH`/`APP_DOCUMENTS_PATH`; `contact-photos/` ist abgeleitet und darf bei einer Wiederherstellung gelöscht werden. |

### 10.8 Weitere Sonderfälle

| Fall | Behandlung |
|---|---|
| Firma als Kunde **und** Lieferant | zwei Kontakte, zwei Rollen; **keine** automatische Zusammenführung. Später Werkzeug „Zusammenführen“ (Administrator): Zielkontakt wählen, Rollen, Beziehungen und Dokumentverknüpfungen umhängen, Quellkontakt `archived` mit Ereignis `merged`. |
| `projects.contact_id` (seit `0055` NULL) / `project_legacy_customers` | keine Änderung |
| Archivierte PDFs, `snapshot.json`, `basis_json`, `supplier_snapshot` | keine Änderung |
| Stammdaten-JSON (Lieferanten) | Export liefert weiterhin das bisherige Format (abgeleitet aus Kontakt + Rolle); Import älterer Dateien legt Kontakt + Rolle an bzw. aktualisiert sie über `supplierNumber`. `docs/master-data-json.md` anpassen. |
| `customers.copied_from_id` | bleibt als historischer Wert; keine Entsprechung im Kontaktmodell |

### 10.9 Lokale Kontakte später nach CardDAV überführen

Aktion „In Kontaktbuch verschieben“: vCard (ggf. in die Version des Zielbuchs gewandelt) per `PUT` mit `If-None-Match: *` anlegen; bei Erfolg in einer Transaktion `contacts.book_id` ändern, `contact_remote` anlegen. **`contacts.id`, Rollen, Beziehungen und Dokumente bleiben unverändert.** Umgekehrt (CardDAV → lokal) analog ohne Serverzugriff außer optionalem Löschen auf dem Server (getrennte, bestätigte Aktion).

### 10.10 Code-Umstellung

Alle Live-Joins (1.3), Kunden- und Lieferantendienste, Dokumentverknüpfungen, Datenbereinigung und PDFs werden **in derselben Programmversion** umgestellt, die `0056`/`0057` mitbringt; sie arbeitet ausschließlich auf dem neuen Modell und startet erst nach der Umschaltung (Startsperre). Zur Begrenzung des Änderungsumfangs liefert eine zentrale Hilfsklasse (`BusinessPartnerInfo`, 7.3) die SQL-Ausdrücke und Anzeigewerte für Kunden- und Lieferantennamen und -anschriften statt verstreuter `CASE customer_type …`-Ausdrücke. Kein ORM, keine Views mit Schreiblogik.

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

- Neuer Bereich **„Kontakte“** (Geschäftsbereich): `contacts`, `contact_relations`, `contact_remote`, `contact_photos` (abgeleitet, Dateispalte), `contact_events`. `contact_migration_map` und `contact_migration_runs` sind Migrationsnachweis und werden wie `project_legacy_customers` nur zusammen mit ihren Bezugsdaten bereinigt.
- Bereich „Kunden“ umfasst künftig die **Kundenrolle** (`customers`) und die eingefrorenen Alt-Tabellen; Bereich „Lieferanten“ die Lieferantenrolle.
- Die generische Fremdschlüsselprüfung erzwingt: Kontakte nur mit Kunden- **und** Lieferantenbereich (bzw. wenn keine Rollen auf sie zeigen); Kunden nur mit allen Vorgängen (wie heute).
- **CardDAV-Kontakte:** Die Bereinigung löscht ausschließlich den lokalen Cache, **nie** Daten auf dem Server. Kontaktbücher, Verbindungen und Rechte sind Konfiguration und werden nicht bereinigt.
- Neue Lösch-/Unveränderlichkeitstrigger erhalten die `system_purge_guard`-Ausnahme; `TABLE_AREAS`/`TABLE_LABELS` ergänzen.
- `attachment_links (contact)` verweist ab der Umschaltung auf `contacts.id` (Umschreiben über `contact_migration_map`, siehe 10.5); `DocumentService`, `AttachmentRepository::TARGET_TABLES` und die Zieltabellen-Zuordnung in `SystemPurgePlanner` werden in derselben Programmversion umgestellt.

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
2. **Beziehungen:** Ansprechpartner des Kontakts (bei Organisationen und Privatpersonen, mit Funktion und Hauptansprechpartner) sowie bei Personen die Kontakte, für die sie Ansprechpartner sind; Aktionen „Ansprechpartner zuordnen“, „Beziehung beenden“.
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
| Zugangsdaten in DB/Sicherung | `sodium_crypto_secretbox` mit dauerhaftem externem Schlüssel (15.1). Datenbank- und Bereinigungssicherungen enthalten nur Chiffrat. Nie an Browser, nie in Logs/Fehlermeldungen (URL ohne Userinfo). |
| TLS-Missbrauch | `tls_verify` standardmäßig an; Abschalten nur mit sichtbarer Dauerwarnung im Buchstatus |
| Manipulierte/übergroße vCards | Größenlimit je Ressource (5 MiB) und je Antwort; Parser im fehlertoleranten Modus mit anschließender Validierung; nur Text; keine externen Ressourcen laden; XML-Antworten mit `LIBXML_NONET`, ohne Entitäten (XXE) |
| Große Fotos / Bilddateien | Foto bleibt in der vCard (Obergrenze vCard 10 MiB, nie gekürzt); Anzeige nur über neu kodierte Kopie (max. 256 px, JPEG), Typprüfung mit `finfo`, Dekodierung mit Speicher-/Pixelgrenze (Dekompressionsbomben), Auslieferung über geschützte Route mit Buch-Leserecht, `Content-Type` fest, `nosniff` |
| XSS über Kontaktfelder | Ausgabe ausschließlich escaped (`$escape`, `esc()` im JS); URLs aus `URL` nur `http(s)` verlinkt; `tel:`/`mailto:` normalisiert |
| Unberechtigter Buchzugriff | zentrale SQL-Bedingung `ContactBookAccess`; Tests für jede Route; IDs aus anderen Büchern liefern 404 |
| Rollen über API umgehen | FK auf Rollentabellen + Dienstprüfung (8.3) |
| Löschen referenzierter Partner | RESTRICT + Archivierung + `source_missing` |
| Doppelte Kontakte | Hinweis beim Anlegen auf mögliche Dubletten (Name/E-Mail, nur Anzeige), Zusammenführen nur manuell |
| Gleichnamige Kontakte in verschiedenen Büchern | Buchname in Auswahl und Liste sichtbar |
| Abgleich überlastet Server/Calight | Drosselung (max. 1 Abgleich je Buch gleichzeitig, Mindestabstand 60 s für manuelle Auslösung), Blockgröße, Zeitlimits |
| Unvollständige Migration | wiederaufnehmbare Übernahme, vollständige Prüfung vor atomarer Umschaltung, Startsperre bis zur Umschaltung, Pflichtsicherung (10.3–10.7) |
| Datenschutz | Rechte je Buch, Datenminimierung im Protokoll, Anonymisierung, keine Kontaktdaten in Logs |

---

### 15.1 Schlüssel für CardDAV-Zugangsdaten (E4)

**Festlegung:** Die Zugangsdaten werden mit einem dauerhaft verfügbaren 256-Bit-Schlüssel (`sodium_crypto_secretbox`) verschlüsselt, der **außerhalb der Datenbank** liegt.

| Thema | Regel |
|---|---|
| Ort | Schlüsseldatei, Pfad über `APP_SECRET_KEY_FILE` (Docker-Standard: eigenes Volume oder Docker-Secret, z. B. `/run/secrets/calight_key`). **Nicht** in `APP_DATABASE_PATH`, `APP_DOCUMENTS_PATH`, `APP_OFFERS_PATH`, `APP_BACKUPS_PATH`, nicht unter `app/public` (Startprüfung wie `StoragePaths`). Alternativ `APP_SECRET_KEY` als Umgebungsvariable (Base64), wenn kein Dateisystem-Secret möglich ist. |
| Erzeugung | einmalig `php bin/console secrets:generate-key` (zufällig, `random_bytes`); schreibt die Datei mit Rechten `0600` und überschreibt nie eine vorhandene. |
| Dauerhaftigkeit | Der Schlüssel muss Neustarts, Container-Neuaufbau und Updates überstehen (persistentes Volume bzw. Secret). Ein beim Start fehlender Schlüssel wird **nicht** automatisch neu erzeugt, da sonst alle Zugangsdaten unbemerkt unlesbar würden. |
| Fingerabdruck | Die Datenbank speichert nur einen Fingerabdruck (`carddav_key_fingerprint`, BLAKE2b über den Schlüssel, in `operational_settings`). Passt der vorhandene Schlüssel nicht, erkennt Calight das sofort. |
| Sicherung | Der Schlüssel wird **getrennt** von den Datenbanksicherungen gesichert (z. B. Passwortmanager oder separates Sicherungsziel). Datenbank- und Bereinigungssicherungen enthalten nur Chiffrat; wer nur eine Datenbanksicherung besitzt, kann die Zugangsdaten nicht lesen. Die Betriebsdoku (`docs/storage.md`, README) nennt den Schlüssel ausdrücklich als zu sichernden Bestandteil. |
| Wiederherstellung | Datenbank zurückspielen **und** dieselbe Schlüsseldatei bereitstellen. Fingerabdruck stimmt → CardDAV arbeitet sofort weiter. |
| Schlüsselverlust | Keine Wiederherstellung der Geheimnisse möglich (beabsichtigt). Folgen: Verbindungen erhalten Status `credentials_missing`, kein Abgleich und kein Schreiben in CardDAV-Bücher; **Kontaktcache, Rollen, Beziehungen und alle Geschäftsvorgänge bleiben vollständig nutzbar**. Abhilfe: neuen Schlüssel erzeugen (`secrets:generate-key --replace` nach Bestätigung), Zugangsdaten je Verbindung neu eingeben; Server-Zugangsdaten bleiben unverändert. |
| Rotation | `php bin/console secrets:rotate-key` entschlüsselt alle Geheimnisse mit dem alten und verschlüsselt sie in **einer** Transaktion mit dem neuen Schlüssel; erst danach wird die neue Datei aktiviert und der Fingerabdruck ersetzt. |
| Ohne Schlüssel | CardDAV-Verbindungen können nicht angelegt werden (verständliche Meldung im Assistenten); lokale Kontaktbücher funktionieren uneingeschränkt. |

## 16. Teststrategie

Bestehende Struktur: `app/tests/run.php` (Unit/Integration, isolierte SQLite-Dateien), `app/tests/js` (bun/node). PHP-Tests führt der Besitzer auf OMV aus.

| Ebene | Inhalt |
|---|---|
| Unit `VCardDocument` | Roundtrip 3.0 und 4.0 **byte-stabil** für unveränderte Kontakte; Erhalt von `X-`-Eigenschaften, Gruppen (`item1.`), unbekannten Parametern und **eingebetteten Fotos**; QP/CHARSET-Altlasten; Zeilenfaltung mit Mehrbyte-Zeichen; gezielte Einzeländerung ändert nur die betroffene Zeile; Anzeigebild-Ableitung ändert die vCard nicht; fehlerhafte vCards |
| Unit SSRF-Prüfung | IPv4/IPv6-Bereiche, gemischte DNS-Antworten, Weiterleitungen, Ports |
| Integration Migration | Fixture mit Kunden (privat/Firma, mehrere Adressen, Ansprechpartner), Lieferanten, Vorgängen, Dokumentlinks, Nummern: Anzahl, IDs, vCard-Inhalte, FKs, `attachment_links`, unveränderte Snapshots/Prüfsummen, Idempotenz des PHP-Schritts |
| Integration Rollen | Vergabe mit Nummer, beide Rollen, Beenden, Reaktivieren, API-Umgehung (Kontakt ohne Rolle als Auftraggeber → abgelehnt), beendete Rolle bei Neuanlage abgelehnt, bei Altvorgang erhalten |
| Integration Rechte | Buchrechte je Rolle, unsichtbare Bücher, Auswahllisten, Geschäftspartner-Mindestsicht für Monteure, `RouteAuthorizationTest` |
| Integration CardDAV | Integration Migration (Wiederaufnahme) | Abbruch nach jedem Block simulieren und erneut starten; geänderte Altzeile zwischen zwei Läufen (Prüfsumme) wird neu übernommen; Prüfung schlägt bei manipulierter Zuordnung fehl und verhindert die Umschaltung; Umschaltung ist atomar (Fehler in letzter Anweisung → alles zurück); Startsperre bei nicht umgeschaltetem Stand |
| Integration Privatkunden | Privatkunde mit Ansprechpartnern → Personenkontakte mit Beziehung „Ansprechpartner für“ zur Privatperson, keine Organisation, alle Felder erhalten |
| Integration Geschäftspartnerinformation | Vorgang ohne Buchrecht vollständig lesbar und druckbar, keine vollständige vCard in der Antwort, kein Link zur Kontaktseite |
| Unit Schlüssel | falscher Schlüssel (Fingerabdruck) → Verbindungen `credentials_missing`, keine Ausnahme im Geschäftsbetrieb; Rotation verschlüsselt alle Geheimnisse neu |
| **Fake-CardDAV-Server** im Test (PHP-eingebauter Webserver `php -S` mit Skript oder injizierbarer HTTP-Transport im `CardDavClient`): sync-token, Fallback, 412, fehlendes ETag, Löschung → `source_missing`, Verschiebung, UID-Wechsel, Abbruch mitten im Abgleich, Timeout |
| Integration Bereinigung | neue Bereiche, Blocker, Cache-only für CardDAV |
| JS | Editor-Änderungsliste, Konfliktdialog-Logik, Listenfilter (`list-view`) |
| Manuell | gegen echten Radicale (HTTP im LAN und HTTPS mit eigener CA), Nextcloud, Apple-Kontakte-vCards; Darstellung Desktop/Tablet/Mobil |

---

## 17. Entscheidungen und offene Fragen

### 17.1 Freigegeben (16.12.2026)

| Nr. | Entscheidung |
|---|---|
| E1 | `sabre/vobject` wird als Composer-Abhängigkeit aufgenommen (genaue Version mit PHP-8.4-Freigabe bei Umsetzung festlegen). |
| E2 | `customers` und `suppliers` bleiben als Rollentabellen; Kontakte kommen hinzu. |
| E3 | CardDAV folgt erst nach der lokalen Kontaktgrundlage und Integration. |
| E4 | Zugangsdaten mit dauerhaftem Schlüssel außerhalb der Datenbank (15.1). |
| E9 | Lieferanten-Freitext `contact` wird als `suppliers.order_recipient` (Bestell-Empfängerzusatz) weitergeführt. |
| E10 | `ROADMAP.md` Phase 4 ist durch dieses Konzept ersetzt. |

Zusätzlich festgelegt mit Überarbeitung 1: neue Kontakt-UUIDs mit Zuordnungstabelle (10.4), vollständige Original-vCard inkl. Fotos (4.4, 5.5), wiederaufnehmbare Migration mit atomarer Umschaltung und Startsperre (10.3–10.7), Trennung von Kontaktbuchrechten und Geschäftspartnerinformationen (7.3), Privatkunden-Ansprechpartner als Beziehung „Ansprechpartner für“ ohne künstliche Organisation (4.7).

### 17.2 Offen, vor Phase 1 zu klären

| Nr. | Frage | Empfehlung |
|---|---|---|
| E6 | Soll der Migrator den PHP-Übernahmeschritt selbst vor `0057` ausführen (PHP-Migrationstyp) oder bleibt `contacts:migrate` ein eigener Konsolenbefehl im Betriebsablauf (10.3)? | eigener Konsolenbefehl; die Vorbedingung in `0057` schützt in beiden Fällen |
| B1 | Ergebnisse der Bestandsabfragen (10.2) auf einer Kopie des Produktivbestands | vor Beginn der Implementierung ausführen |

### 17.3 Offen für spätere Phasen

| Nr. | Frage | Phase |
|---|---|---|
| E5 | Ansprechpartner ausdrücklich Angeboten/Aufträgen zuordnen oder bei der Organisation belassen (Monteurssicht, Dokumente) | Phase 3 |
| E8 | Anonymisierung personenbezogener Kontakte mit Geschäftsbezug (DSGVO) | Phase 5 |

### 17.4 Technisch zu verifizieren (keine fachliche Entscheidung)

- Erweiterungen `curl`, `openssl`, `dom`, `sodium` im gebauten Image; `gd` ergänzen.
- Radicale-Verhalten: `sync-collection`, ETag-Rückgabe nach `PUT`, unterstützte vCard-Versionen.
- Leistungsfähigkeit der Live-Joins über `contacts` bei realen Datenmengen (Index auf `customers.contact_id`, `suppliers.contact_id`).
- Dauer der Übernahme beim Produktivbestand (Blockgröße).

## 18. Entwicklungsphasen

Die Phasen 1–5 entsprechen den Roadmap-Schritten 4.1–4.5 in `ROADMAP.md`.

Die vorgeschlagene Reihenfolge weicht bewusst von der Ausgangsskizze ab: **CardDAV kommt nach der Integration.** Grund: Die Umstellung der Kunden- und Lieferantenverwaltung berührt nahezu alle Module (Live-Joins, Auswahllisten, PDFs, Bereinigung). Sie muss vollständig und konsistent laufen, bevor eine externe Datenquelle hinzukommt. Jede Phase hinterlässt eine vollständig nutzbare Anwendung.

### Phase 1 – Kontaktgrundlage und Migration
- E6 und B1 geklärt; `sabre/vobject` aufgenommen, `gd` im Image.
- Migration `0056` (additive Tabellen, Standardbuch, Zuordnungs- und Laufprotokoll), Konsolenbefehl `contacts:migrate` (Übernahme, Prüfung, `--discard`), Migration `0057` (geprüfte, atomare Umschaltung), Startsperre, Pflichtsicherung.
- `VCardDocument`, `ContactRepository`, `ContactService` (nur lokal), `BusinessRoleService`, `BusinessPartnerInfo`.
- **In derselben Programmversion** alle Live-Joins, Kunden- und Lieferantendienste, Dokumentverknüpfungen, PDFs und die Datenbereinigung auf das neue Modell umstellen. Die bisherigen Kunden- und Lieferantenoberflächen bleiben in Aufbau und Bedienung erhalten, lesen und schreiben aber über Kontakt + Rolle. Keine Mischform aus altem und neuem Datenzugriff.
- Stammdaten-JSON für Lieferanten kompatibel halten.
- Tests: Migration (inkl. Abbruch/Wiederaufnahme, Prüfungen P1–P11, Umschaltung), vCard-Roundtrip mit Fotos, Rollen, Geschäftspartnerinformation, Bereinigung.

### Phase 2 – Kontaktoberfläche, Rollen und Beziehungen
- Menü „Kontakte“, Übersicht, Detail, Editor mit Mehrfachwerten, Rollenvergabe, Beziehungen (Ansprechpartner als eigenständige Kontakte).
- Kontaktbuchverwaltung für **lokale** Bücher, Buchrechte je Rolle (`ContactBookAccess`).
- `/customers` leitet um; Lieferantenpflege unter Stammdaten wird zum Verweis.

### Phase 3 – Einheitliche Auswahl in Geschäftsvorgängen
- Kontakt-/Rollenauswahl in Angeboten, Aufträgen, Rapporten, Berichten, Bestellungen, Artikelstamm über `/api/contact-picker` mit serverseitiger Rollen- und Buchprüfung.
- Anschriftenwahl für Dokumente (Rechnungs-/Baustellenzweck), Klärung E5.
- Monteurssicht (Mindestsicht) absichern.

### Phase 4 – CardDAV
- 4a: Verbindungen, SSRF-Schutz, Schlüsselverwaltung und Zugangsdatenverschlüsselung (15.1), Ermittlung der Adressbücher, Abgleich (inkrementell + Fallback), Lesecache, Status, `source_missing`.
- 4b: Direktes Schreiben (`PUT`/`DELETE` mit ETags), Konfliktdialog, Verschieben lokal ↔ CardDAV, Neuverbindung.
- Test-Fake-Server, manuelle Tests gegen Radicale.
- `ModuleService`: Eintrag `contacts` wird zu „CardDAV-Anbindung“ (optional aktivierbar); lokale Kontakte bleiben Basissystem.

### Phase 5 – Konsolidierung
- Alte Kunden-/Lieferanten-Oberflächen und `/api/customers…` entfernen; Rechte `customers.*` auf `contacts.*` abbilden.
- Zusammenführen (Administrator), Anonymisierung (E8).
- Optionale Konsolidierungsmigration: eingefrorene Altspalten und `customer_contacts`/`customer_addresses` entfernen (nur nach Produktivbewährung und Sicherung; `contact_migration_map` bleibt als Herkunftsnachweis).
- Regressionstests, Prüfung Datenbereinigung und Berechtigungen, abschließende UI-Tests; Doku (`AGENTS.md`, `ROADMAP.md`, `master-data-json.md`, `system-purge.md`, `ui-guidelines.md`) nachziehen.
