# Calight – Konzept: Einheitliche Kontaktverwaltung mit lokalen und CardDAV-Kontaktbüchern

**Stand:** 16.12.2026 (Überarbeitung 2: Modularität) · **Status:** Phase 4.1 (Kontaktgrundlage und Migration, `0056`/`0057`) und Phase 4.2 (Kontaktoberfläche, Rollen, Beziehungen, `0058`) **implementiert**; Phasen 4.3–4.5 Konzeption. Umsetzungsstand und Abweichungen siehe Abschnitte 19 und 20. Freigegebene Entscheidungen siehe Abschnitt 17.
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
| `objects` | seit `0055` (bis `0085`: `projects`) **kundenunabhängige Objekte**; `customer_id`, `contact_id`, `customer_name` sind per Trigger dauerhaft leer | `object_legacy_customers` sichert frühere Kundenbezüge als Text |

### 1.2 Fremdschlüssel auf Kunden, Lieferanten und Ansprechpartner

| Referenz | Ziel | Löschregel |
|---|---|---|
| `offers.customer_id` | `customers` | RESTRICT |
| `orders.customer_id` | `customers` | RESTRICT |
| `work_reports.customer_id` | `customers` | RESTRICT |
| `daily_reports.customer_id` (nullable seit `0041`) | `customers` | RESTRICT |
| `material_requests.customer_id` (nullable) | `customers` | RESTRICT |
| `objects.customer_id` / `objects.contact_id` | `customers` / `customer_contacts` | RESTRICT / SET NULL (seit `0055` immer NULL) |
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
   - **Nummern ändern (RC-008, 1.0.0-rc.2):** Kunden- und Lieferantennummer sind im Dialog „Rolle bearbeiten“ änderbar. Aktuell vergebene Nummern bleiben eindeutig. Die bisherige Nummer bleibt als frühere Vergabe in `assigned_numbers` reserviert (`entity_type` „customer:former“ bzw. „supplier:former“); die automatische Vergabe überspringt sie. Eine früher vergebene, aktuell freie Nummer übernimmt Calight nur nach ausdrücklicher Bestätigung (Warnhinweis, HTTP 409 `requiresConfirmation`, Feld `confirm_number_reuse`); ihre frühere Reservierung wird dabei durch die neue Vergabe ersetzt, die Wiederverwendung wird mit der früheren Rollen-ID protokolliert (`role_changed`, `reused_former_number`). Tausch zweier Nummern über eine freie Zwischennummer. Interne IDs, Verknüpfungen, Dokumentstände (Snapshots) und Ereignisse früherer Inhaber bleiben unverändert.
5. **Geschäftsvorgänge verweisen auf Rollen, nicht auf Kontakte.** Angebote, Aufträge, Rapporte, Berichte und Materialanforderungen verweisen weiterhin auf `customers.id` (Kundenrolle), Bestellungen und Artikel auf `suppliers.id` (Lieferantenrolle). Dadurch ist die Rollenprüfung zusätzlich zur Dienstprüfung durch Fremdschlüssel abgesichert.
6. **Ansprechpartner sind eigenständige Kontakte.** Die Beziehung „Person ist Ansprechpartner für Organisation oder Person“ (mit Funktion) liegt in Calight, unabhängig vom Kontaktbuch. Für Privatpersonen wird keine künstliche Organisation erzeugt.
7. **CardDAV schreibt direkt.** Eine Änderung an einem CardDAV-Kontakt gilt erst nach erfolgreicher Serverantwort als gespeichert. Keine Offline-Warteschlange, keine verdeckten Wiederholungen.
8. **Der Cache ist nie eine zweite Datenquelle.** CardDAV-Kontakte sind lokal nur über den Schreibweg zum Server änderbar.
9. **Historische Geschäftsbeziehungen bleiben erhalten.** Externes Löschen, Entfernen eines Kontaktbuchs oder Beenden einer Rolle löscht keine Geschäftsvorgänge, Nummern oder Archive. Keine stillen Kaskaden.
10. **Keine Zusammenführung und keine Dublettenverwaltung in Calight** (Entscheidung Phase 4.4.4). Umfangreiche Kontaktpflege erfolgt in Thunderbird bzw. anderen CardDAV-Clients.
11. **Nummernkreise unverändert:** `customer`/`supplier` werden bei Vergabe der Rolle verbraucht, nicht beim Anlegen eines Kontakts.
12. **Geschäftsvorgänge sind unabhängig von CardDAV.** Bestehende Kunden und Lieferanten bleiben für neue Vorgänge nutzbar – bei Serverausfall, pausierter Verbindung oder deaktiviertem Modul. Lokale Kontaktverwaltung und Geschäftsvorgänge funktionieren vollständig ohne CardDAV-Verbindung, ohne Schlüsseldatei und ohne erreichbaren Server.
13. **Basissystem und Module:** Kontaktverwaltung, lokale Kontaktbücher, Kunden- und Lieferantenrollen, Beziehungen und Kontaktbuchrechte gehören **dauerhaft zum Basissystem** und haben keine Laufzeitabhängigkeit von CardDAV. Die CardDAV-Anbindung ist das optionale Modul `carddav` (standardmäßig deaktiviert, siehe 6.6). Der Kalender ist ein davon unabhängiges optionales Modul.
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

### 3.1 Komponenten und Modulgrenzen

| Bereich | Komponenten | Modul |
|---|---|---|
| Domain | `Domain\Contact\VCardDocument` (Adapter um `sabre/vobject`), `ContactValidator` | Basissystem |
| Application | `ContactService`, `ContactBookService` (lokale Bücher, Rechte, Umwandlung 11.1), `ContactRelationService`, `BusinessRoleService`, `BusinessPartnerInfo` | Basissystem |
| Infrastructure | `ContactRepository`, `ContactBookRepository` | Basissystem |
| Security | `ContactBookAccess` (zentral wie `OrderVisibility`) | Basissystem |
| Http | `ContactController`, `ContactBookController` | Basissystem |
| CardDAV-Integration | `CardDavClient` (CardDAV-spezifische `REPORT`s), `CardDavConnectionService`, `CardDavSyncService`, `CardDavContactGateway` (entfernt anlegen/ändern/löschen/verschieben), `CardDavController` | Modul `carddav` |
| Gemeinsame Technik | `Infrastructure\WebDav\WebDavClient` (HTTP, SSRF-Schutz, Multistatus, Zeitlimits), `Infrastructure\Security\SecretBox` (Schlüsseldatei, Fingerabdruck, Rotation, 15.1) | Basisinfrastruktur ohne Fachbezug; später auch von CalDAV genutzt |

**Abhängigkeitsrichtung:** CardDAV → Basissystem, nie umgekehrt. Die Basisdienste lesen CardDAV-Kontakte wie jeden Kontakt aus `contacts`; der Cache ist für sie gewöhnlicher Kontaktbestand mit Status.

**Anbindung ohne Plugin-System:** `ContactService` erhält wie bestehende Dienste einen optionalen Parameter `?CardDavContactGateway $remote = null` und `?ModuleService $modules = null`. Schreiben in ein CardDAV-Buch ist nur möglich, wenn das Gateway vorhanden ist **und** das Buch aktiv beschreibbar ist (6.6); sonst Ablehnung mit 409. `Bootstrap` verdrahtet wie bisher alle Dienste ohne DI-Framework.

`ObjectService` und `MasterDataService` behalten ihre Rolle für Objekte beziehungsweise Artikel. Ihre Kunden- und Lieferantenteile gehen in Phase 1 in `BusinessRoleService` über.

### 3.2 Keine allgemeine Quellenabstraktion

Es gibt genau zwei Kontaktbucharten (`local`, `carddav`). Eine generische „Datenquellen“-Schnittstelle wird **nicht** eingeführt. Eine spätere weitere Quelle (z. B. LDAP lesend) ließe sich als dritter Wert von `contact_books.kind` mit eigenem Sync-Dienst ergänzen, da Cache, Status und `source_missing`-Logik bereits quellenneutral modelliert sind.

---

## 4. Datenbankschema

Alle Tabellen entstehen in **neuen additiven Migrationen**. Bestehende Migrationen werden nicht verändert. **Keine Neubauten von `customers` oder `suppliers`.** Migrationen laufen unabhängig vom Modulstatus.

Zuschnitt: `0056` legt alle Tabellen und Prüfbedingungen an, die **später nur per Tabellenneubau** änderbar wären – auch wenn sie erst mit CardDAV genutzt werden: `carddav_connections` (Ziel des Fremdschlüssels aus `contact_books`), `contact_books` mit `kind IN ('local','carddav')`, `contacts` mit `status` einschließlich `source_missing`. Rein additive, unabhängige Tabellen entstehen erst mit ihrer Phase: `contact_remote` (Phase 4, CardDAV) und `contact_photos` (Phase 2, Oberfläche).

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
| `paused_at` | TEXT | gesetzt = Verbindung vom Administrator pausiert (6.6) |
| `resumed_at` | TEXT | letzte Wiederaufnahme; erzwingt einen manuellen Abgleich (6.6) |
| `health` | TEXT NOT NULL DEFAULT 'unknown' | technischer Zustand: `unknown`, `ok`, `error`, `unreachable`, `credentials_missing` (Schlüssel fehlt oder passt nicht, 15.1) |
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
| `sync_health` | TEXT NOT NULL DEFAULT 'unknown' | technischer Zustand des letzten Abgleichs: `unknown`, `ok`, `error`, `unreachable` |
| `paused_at` | TEXT | gesetzt = Kontaktbuch vom Administrator pausiert (6.6) |
| `resumed_at` | TEXT | letzte Wiederaufnahme des Buchs (6.6) |
| `converted_at` | TEXT | Zeitpunkt der Umwandlung eines CardDAV-Buchs in ein lokales Buch (11.1); Herkunft steht in `contact_events` |
| `sync_locked_until` | TEXT | Sperre gegen parallelen Abgleich (zugleich Anzeige „läuft“) |
| `last_sync_attempt_at`, `last_sync_success_at` | TEXT | |
| `last_error` | TEXT NOT NULL DEFAULT '' | verständliche Meldung |
| `is_default` | INTEGER NOT NULL DEFAULT 0 | genau ein lokales Standardbuch (partieller UNIQUE-Index `WHERE is_default = 1`) |
| `archived_at` | TEXT | ausgeblendetes Kontaktbuch ohne Kontakte (11.1) |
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

### 4.5 `contact_remote` (CardDAV-Ressourcen, Migration mit Phase 4)

| Spalte | Typ | Regel |
|---|---|---|
| `contact_id` | TEXT PK → `contacts` RESTRICT | |
| `book_id` | TEXT NOT NULL → `contact_books` RESTRICT | redundant zu `contacts.book_id`, für den UNIQUE-Index; Trigger prüft Gleichheit |
| `href` | TEXT NOT NULL | Ressourcenpfad; UNIQUE (`book_id`, `href`) |
| `etag` | TEXT NOT NULL | starkes ETag der zuletzt bekannten Fassung |
| `last_seen_at` | TEXT NOT NULL | letzter Abgleich, in dem die Ressource existierte |
| `raw_sha256` | TEXT NOT NULL | Prüfsumme der Server-vCard, erkennt Änderungen ohne ETag-Wechsel |

Lokale Kontakte haben keinen Eintrag. Ein Trigger verhindert `contact_remote` für Kontakte in lokalen Büchern.

### 4.6 `contact_photos` (abgeleiteter Anzeigecache, Migration mit Phase 2)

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

**Auslöser** (kein Cron im Container; jeder Auslöser nur, wenn das Buch nach 6.6 aktiv abgleichbar ist – die Prüfung liegt in `CardDavSyncService`, gilt also auch für Konsolenbefehle):
- Manuelle Aktion „Jetzt aktualisieren“ (auch nötig für den ersten Abgleich nach einer Wiederaufnahme).
- **Bedarfsabgleich** (nicht im Zustand „Abgleich ausstehend“): Beim Öffnen von Kontaktliste oder Kontaktauswahl, wenn der letzte erfolgreiche Abgleich älter als 15 Minuten ist (Wert in `operational_settings`). Der Abgleich läuft mit kurzem Zeitlimit (z. B. 10 s) **nach** Auslieferung der Antwort aus dem Cache (`fastcgi_finish_request` ist unter Apache/mod_php nicht verfügbar; daher getrennte asynchrone API-Anfrage aus dem Browser, die Oberfläche zeigt bis dahin den Cache mit Stand).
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
- Rollenvergabe und Geschäftsvorgänge mit bereits bekannten Kontakten bleiben möglich, da Rollen & Beziehungen lokal in Calight liegen.

### 6.6 Modul, Pausen und Wiederaufnahme

**Zustände (bewusst einfach):** Es gibt nur drei Schalter, alle ohne Datenänderung umkehrbar:

| Ebene | Schalter | Wer |
|---|---|---|
| Modul `carddav` | `operational_settings` `modules.carddav` (Standard **aus**) | `operations.manage` (Einstellungen → Module) |
| Verbindung | `carddav_connections.paused_at` | `contact_books.manage` |
| Kontaktbuch | `contact_books.paused_at` | `contact_books.manage` |

Daneben gibt es nur technische Gesundheitswerte (`health`, `sync_health`), die Calight selbst setzt. Der **wirksame Zustand** eines CardDAV-Buchs wird berechnet (`CardDavBookState`, eine Funktion, keine gespeicherte Statusmaschine); es gilt die erste zutreffende Zeile:

| Wirksamer Zustand | Bedingung | Anzeige |
|---|---|---|
| Anbindung deaktiviert | Modul aus | „CardDAV-Anbindung deaktiviert · Stand: …“ |
| Verbindung pausiert | Verbindung `paused_at` gesetzt | „Verbindung pausiert · Stand: …“ |
| Kontaktbuch pausiert | Buch `paused_at` gesetzt | „Kontaktbuch pausiert · Stand: …“ |
| Zugangsdaten fehlen | `health = credentials_missing` | „Zugangsdaten neu eingeben“ |
| Abgleich ausstehend | letzter Abgleichsversuch liegt vor der letzten Modulaktivierung (`operational_settings.updated_at` von `modules.carddav`) oder vor `resumed_at` der Verbindung oder des Buchs | „Bitte Abgleich starten“ |
| Aktiv | sonst; zusätzlich `sync_health` (`ok`, `error`, `unreachable`) | „Stand: …“ bzw. Fehlermeldung |

**Regeln:**
- **Externe Kommunikation nur im Zustand „Aktiv“** (Abgleich bei Bedarf, Schreiben) bzw. „Abgleich ausstehend“ (nur manueller Abgleich). In allen anderen Zuständen sendet Calight keinerlei Anfrage an den Server – weder aus der Oberfläche noch aus Hintergrund- oder Konsolenaufrufen. Verbindungstest und Adressbuchermittlung erfordern ein aktives Modul und eine nicht pausierte Verbindung.
- **Wiederaktivierung des Moduls** aktiviert nichts, was bewusst pausiert wurde: `paused_at` von Verbindungen und Büchern bleibt unverändert. Nicht pausierte Bücher stehen auf „Abgleich ausstehend“ und werden erst nach einem manuellen Abgleich wieder automatisch aktualisiert (kontrollierte Wiederaufnahme).
- **Wiederaufnahme** einer Verbindung oder eines Buchs setzt `paused_at = NULL`, `resumed_at = jetzt` → „Abgleich ausstehend“.
- **Pausierte oder deaktivierte Bücher** verhalten sich identisch: Cache lesbar, vCard-Daten schreibgeschützt, keine neuen Kontakte in diesem Buch, kein Verschieben hinein oder hinaus über den Server.
- **Immer erlaubt** (Calight-Daten, keine Serverkommunikation), jeweils nach Berechtigung: Kunden-/Lieferantenrollen vergeben, ändern, beenden; Beziehungen pflegen; Dokumente verknüpfen; bestehende Kunden und Lieferanten in **neuen** Angeboten, Aufträgen, Berichten, Rapporten, Bestellungen und Artikeln verwenden (Entscheidung A); Kontakte mit `source_missing` in ein lokales Buch übernehmen oder archivieren; Buch in ein lokales Kontaktbuch umwandeln (Entscheidung B, 11.1).
- **`source_missing`** entsteht nur durch einen Abgleich. Während Deaktivierung oder Pause bleiben alle Status unverändert; der erste Abgleich danach kann gesammelt externe Löschungen feststellen (Hinweis im Bestätigungsdialog der Deaktivierung).
- **Server nicht erreichbar** (Modul aktiv, nichts pausiert): wie 6.5; Anzeige „Server nicht erreichbar“, ausdrücklich unterschieden von „deaktiviert“/„pausiert“.
- **Schlüssel fehlt:** nur CardDAV betroffen (`credentials_missing`); lokale Kontakte und Geschäftsvorgänge unberührt.
- **Laufender Abgleich beim Deaktivieren/Pausieren:** Der laufende Block wird regulär beendet; jeder Block prüft vor dem nächsten HTTP-Aufruf erneut den wirksamen Zustand und bricht dann ab (`sync_token` bleibt unverändert, siehe 6.2).
- **Deaktivieren löscht keine Daten:** Verbindungen, verschlüsselte Zugangsdaten, Bücher, Cache, Zuordnungen und Ereignisse bleiben erhalten.
- **Bestätigungsdialog beim Deaktivieren** (`ModuleService::openItems('carddav')`): Anzahl Verbindungen und Bücher, Anzahl Kontakte mit Geschäftsrolle in CardDAV-Büchern, laufende Abgleiche, Hinweis auf den manuellen Abgleich nach Wiederaktivierung.

**Änderungen an `ModuleService`** (Phase 1 bzw. 4):
1. Phase 1: Eintrag `contacts` in **`carddav`** umbenennen (Bezeichnung „CardDAV-Anbindung“, Beschreibung „Externe Kontaktbücher über CardDAV synchronisieren und verwalten.“, weiterhin `implemented => false`). Gefahrlos, da `setEnabled` nicht implementierte Module ablehnt und kein Wert `modules.contacts` gespeichert sein kann. Beschreibung von `core`: „Kontakte mit lokalen Kontaktbüchern, Kunden- und Lieferantenrollen, Objekte, Angebote, Aufträge, Aufmaße, Dokumente und Stammdaten.“
2. Phase 4: **Standardwert je Modul** (`'default' => false` für `carddav`); `isEnabled` nutzt ihn, wenn kein Eintrag existiert. Bestehende Module bleiben standardmäßig aktiv.
3. Phase 4: `ROUTES['carddav'] = ['/api/carddav', '/settings/carddav']` (zentrale 409-Sperre schreibender Aufrufe), `openItems('carddav')`.
4. Kein allgemeiner Abhängigkeitsmechanismus. Modulsperren für Datensätze, die über Routen des Basissystems erreichbar sind (`/api/contacts…`), prüft der Fachdienst (`ContactService` über `CardDavBookState`) – Muster `MaterialRequestService`.

---

## 7. Berechtigungskonzept

### 7.1 Neue Rechte in `RolePermissions`

| Recht | Bedeutung | admin | office | technician |
|---|---|---|---|---|
| `contacts.read` | Kontaktbereich öffnen; konkrete Bücher zusätzlich über `contact_book_permissions` | ✓ | ✓ | – (Standard) |
| `contacts.write` | Kontakte bearbeiten, sofern das Buch `write` erlaubt | ✓ | ✓ | – |
| `contacts.roles` | Kunden- und Lieferantenrollen vergeben/beenden, Beziehungen pflegen | ✓ | ✓ | – |
| `contact_books.manage` | Kontaktbücher verwalten, Rechte setzen, Bücher umwandeln; CardDAV-Verbindungen zusätzlich nur bei aktivem Modul `carddav` | ✓ | – | – |

`customers.read`/`customers.write` bleiben während der Übergangsphase als Aliase bestehen (Routen der Kundenansicht) und werden in Phase 4.5 auf `contacts.*` abgebildet (umgesetzt, Abschnitt 29). Bestehende Rechte werden nicht entzogen.

### 7.2 Durchsetzung

- **Zweistufig:** Rollenrecht (`contacts.read`) **und** Buchrecht (`contact_book_permissions`). Administratoren haben implizit Zugriff auf alle Bücher.
- **Zentral:** `Security\ContactBookAccess::condition($actor)` liefert die SQL-Bedingung für alle Kontaktabfragen (Liste, Suche, Auswahl, Detail, Dokumente). Keine eigenen Prüfungen in Controllern oder JavaScript (Muster `OrderVisibility`).
- **Eingeschränkte Bücher:** Ein Buch ohne Eintrag für eine Rolle ist für diese unsichtbar (z. B. „Geschäftsführung privat“ nur Administratoren).
- **Schreibbarkeit:** `ContactBookAccess::canWrite` verlangt Buchrecht `write` und bei CardDAV-Büchern den wirksamen Zustand „Aktiv“ (6.6). Lesen hängt nie vom Modul- oder Pausenzustand ab.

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
- **Neue Zuordnungen** bestehender Kunden und Lieferanten zu Vorgängen folgen ebenfalls dem Recht des Vorgangs (7.4); nur Kontakte ohne Rolle und die Rollenvergabe sind durch Buchrechte geschützt.
- Monteure behalten damit ihre heutige Sicht in Aufträgen, Berichten und Rapporten, ohne Rechte an Kontaktbüchern. Ob Ansprechpartner Aufträgen künftig ausdrücklich zugeordnet werden, bleibt offen (E5).

### 7.4 Auswahllisten

Die Auswahl eines Geschäftspartners in einem Vorgang ist **Geschäftspartnerinformation** (7.3), keine Kontaktverwaltung:
- Die Auswahl (`/api/contact-picker`) liefert **aktive Rollen** (`customers`/`suppliers`) mit Name, Nummer und Ort – berechtigt durch das Schreibrecht des jeweiligen Vorgangs (z. B. `offers.write`, `purchases.write`, für Monteure bei Berichten ohne Auftrag wie bisher `reports.write`), **unabhängig vom Kontaktbuch** und vom CardDAV-Zustand (Entscheidung A).
- Kontakte **ohne** Geschäftsrolle erscheinen dort nie; sie bleiben durch Buchrechte geschützt.
- Eine neue Rolle für einen Kontakt zu vergeben, erfordert dagegen `contacts.roles` **und** Leserecht am Buch des Kontakts.
- Der Server prüft beim Speichern die aktive Rolle (8.3).

Damit bleibt die heutige Funktion erhalten, dass Monteure für Berichte ohne Auftrag aktive Kunden mit Nummer und Name auswählen können, ohne Kontaktbuchrechte zu besitzen. Eine frühere Fassung dieses Konzepts verlangte hier das Buchrecht; das hätte diese Funktion entfernt.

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
| Angebot, Nachtrag, Auftrag, Rapport, Tagesbericht, Materialanforderung | aktive Kundenrolle | FK `customer_id → customers` + Dienstprüfung `active = 1 AND role_ended_at IS NULL` (nur bei Neuanlage/Wechsel; bestehende Vorgänge behalten beendete Rollen) + Recht des Vorgangs; unabhängig von Kontaktbuchrecht und CardDAV-Zustand (7.4) |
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
6. **Keine Zusammenführung** von Kontakten in Calight (siehe Abschnitt 27).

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

Der Übernahmeschritt bleibt ein eigenständiger Konsolenbefehl (E6); der Migrator wird nicht erweitert.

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

Erst danach gibt die Startsperre die neue Programmversion frei. Die bisherigen Tabellen und Spalten bleiben unverändert lesbar als Nachweis; ihr Entfernen ist frühestens Teil der Konsolidierung (Phase 4.5; dort bewusst zurückgestellt, Abschnitt 29).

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
| P9 | **Unveränderte Geschäftsdaten:** Prüfsummen (Verfahren wie `SystemPurgeBackup::contentHash`) über `offers`, `orders`, `work_reports`, `daily_reports`, `material_requests`, `purchase_orders`, `cost_items`, `assigned_numbers`, `number_ranges`, `number_range_history`, `attachment_links (customer)`, `object_legacy_customers` zu Beginn des jeweiligen Übernahmelaufs und nach der Prüfung identisch (Übernahme und Prüfung verändern keine Geschäftsdaten) |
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
| Firma als Kunde **und** Lieferant | ein Kontakt kann beide Rollen tragen; bereits getrennt migrierte Kontakte bleiben getrennt. Ein Zusammenführungswerkzeug ist nicht vorgesehen (Abschnitt 27). |
| `objects.contact_id` (seit `0055` NULL) / `object_legacy_customers` | keine Änderung |
| Archivierte PDFs, `snapshot.json`, `basis_json`, `supplier_snapshot` | keine Änderung |
| Stammdaten-JSON (Lieferanten) | Export liefert weiterhin das bisherige Format (abgeleitet aus Kontakt + Rolle); Import älterer Dateien legt Kontakt + Rolle an bzw. aktualisiert sie über `supplierNumber`. `docs/master-data-json.md` anpassen. |
| `customers.copied_from_id` | bleibt als historischer Wert; keine Entsprechung im Kontaktmodell |

### 10.9 Lokale Kontakte später nach CardDAV überführen

Aktion „In Kontaktbuch verschieben“: vCard (ggf. in die Version des Zielbuchs gewandelt) per `PUT` mit `If-None-Match: *` anlegen; bei Erfolg in einer Transaktion `contacts.book_id` ändern, `contact_remote` anlegen. **`contacts.id`, Rollen, Beziehungen und Dokumente bleiben unverändert.** Umgekehrt (CardDAV → lokal) analog ohne Serverzugriff außer optionalem Löschen auf dem Server (getrennte, bestätigte Aktion).

### 10.10 Code-Umstellung

Alle Live-Joins (1.3), Kunden- und Lieferantendienste, Dokumentverknüpfungen, Datenbereinigung und PDFs werden **in derselben Programmversion** umgestellt, die `0056`/`0057` mitbringt; sie arbeitet ausschließlich auf dem neuen Modell und startet erst nach der Umschaltung (Startsperre). Zur Begrenzung des Änderungsumfangs liefert eine zentrale Hilfsklasse (`BusinessPartnerInfo`, 7.3) die SQL-Ausdrücke und Anzeigewerte für Kunden- und Lieferantennamen und -anschriften statt verstreuter `CASE customer_type …`-Ausdrücke. Kein ORM, keine Views mit Schreiblogik.

## 11. Datenbereinigung und Historisierung

### 11.1 Löschen, Pausieren und Entkoppeln

| Aktion | Wirkung |
|---|---|
| Kontakt in Calight löschen (lokal) | nur ohne Rollen, Beziehungen, Dokumentverknüpfungen; sonst „Archivieren“ |
| Kontakt auf dem CardDAV-Server löschen | nur im wirksamen Zustand „Aktiv“; eigene Aktion mit Warnung; bei Rollen/Beziehungen/Dokumenten Hinweis, dass Calight den Kontakt als „Externe Kontaktquelle nicht mehr verfügbar“ behält. `DELETE` mit `If-Match`. |
| Kontakt wird extern gelöscht | beim nächsten Abgleich `status = source_missing`, letzte bekannte vCard bleibt lesbar (schreibgeschützt). Aktionen: „In lokales Kontaktbuch übernehmen“ (gleiche `contacts.id`, wieder bearbeitbar) oder „Archivieren“. Ohne Rollen/Beziehungen/Dokumente wird er aus dem Cache entfernt. |
| Modul deaktivieren / Verbindung oder Buch pausieren | **vorübergehend**: keine Serverkommunikation, Cache lesbar und schreibgeschützt, alles bleibt verbunden und ist wieder aufnehmbar (6.6) |
| **CardDAV-Buch in lokales Kontaktbuch umwandeln** (Entscheidung B) | **dauerhaft**, nur Administratoren (`contact_books.manage`), **in jedem Modul- und Pausenzustand**, ohne Serverzugriff. Siehe unten. |
| Kontaktbuch entfernen | nur wenn **kein** Kontakt des Buchs eine Rolle, Beziehung oder Dokumentverknüpfung hat; löscht dann Cache bzw. lokale Kontakte und blendet das Buch aus (`archived_at`). Mit Bezügen ist nur die Umwandlung möglich. Bei CardDAV-Büchern ohne Serverzugriff. |
| Rolle entfernen | „Rolle beenden“ (8.2); Löschen nur unbenutzter Rollen |

**Umwandlung CardDAV → lokal** (eine Transaktion, kein Netzwerkzugriff):
1. Vorschau mit verständlicher Erklärung: Anzahl Kontakte, davon mit Rollen/Beziehungen/Dokumenten, davon `source_missing`; Hinweis: „Die Kontakte werden ab sofort nur noch in Calight gepflegt. Änderungen auf dem CardDAV-Server werden nicht mehr übernommen, Änderungen in Calight nicht mehr übertragen. Auf dem Server wird nichts geändert oder gelöscht. Dies ist keine vorübergehende Pause.“ Bestätigung durch Eingabe des Buchnamens.
2. `contact_books`: `kind = 'local'`, `connection_id`, `remote_url`, `sync_token`, `ctag`, `paused_at`, `resumed_at` = NULL, `converted_at = jetzt`; **ID, Name, Beschreibung und `contact_book_permissions` bleiben**.
3. `contacts`: **IDs, vCards (inkl. UID und Fotos), Rollen, Beziehungen, Dokumentverknüpfungen bleiben unverändert**; `source_missing` wird zu `active` (lokal gibt es keine externe Quelle mehr).
4. `contact_remote` der Kontakte wird gelöscht; Herkunft (Verbindung, Adressbuch-URL, Anzahl, Zeitpunkt, Benutzer) steht in `contact_events` (Ereignis `book_converted` am Buch).
5. Die Verbindung bleibt bestehen (kann weitere Bücher haben) und kann separat entfernt werden, sobald ihr kein Buch mehr zugeordnet ist.
Eine Rückumwandlung gibt es nicht; ein lokaler Kontakt kann später einzeln in ein CardDAV-Buch verschoben werden (10.9).

### 11.2 Datenbereinigung (`SystemPurgePlanner`)

- Neuer Bereich **„Kontakte“** (Geschäftsbereich): `contacts`, `contact_relations`, `contact_remote`, `contact_photos` (abgeleitet, Dateispalte), `contact_events`. `contact_migration_map` und `contact_migration_runs` sind Migrationsnachweis und werden wie `object_legacy_customers` nur zusammen mit ihren Bezugsdaten bereinigt.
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
- Stammdaten → Lieferanten: zunächst Verweis „Lieferanten werden unter Kontakte verwaltet“ mit Filterlink; Entfernung in Phase 4.5 (umgesetzt).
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

### 12.6 Kontaktbuchverwaltung (Einstellungen → Kontakte → Kontaktbücher)

- **Immer verfügbar:** Liste aller Bücher (Art, Kontakte, Rechte je Rolle, wirksamer Zustand und Stand bei CardDAV-Büchern), lokale Bücher anlegen, umbenennen, Rechte ändern, entfernen (11.1), CardDAV-Buch in lokales Buch umwandeln (11.1).
- **Nur bei aktivem Modul `carddav`:** CardDAV-Verbindung hinzufügen (Assistent: Server → Prüfung → Adressbücher auswählen → Rechte), Verbindung prüfen, Zugangsdaten erneuern, Verbindung oder Buch pausieren und wieder aufnehmen, „Jetzt aktualisieren“.
- **Bei deaktiviertem Modul:** bestehende Verbindungen und Bücher bleiben sichtbar mit Hinweis „CardDAV-Anbindung deaktiviert“ (bestehendes Muster `data-module-readonly`); verfügbar bleiben nur Umwandeln und Entfernen.
- Pausieren und Umwandeln sind optisch und sprachlich klar getrennt („Vorübergehend pausieren“ vs. „Dauerhaft in lokales Kontaktbuch umwandeln“).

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
| GET/POST/PATCH/DELETE | `/api/contact-books[/{id}]` | `contact_books.manage` | lokale Bücher, Rechte, Entfernen (Basissystem) |
| POST | `/api/contact-books/{id}/convert-to-local` | `contact_books.manage` | Umwandlung CardDAV → lokal (Basissystem, ohne Serverzugriff, in jedem Modulzustand) |
| POST | `/api/carddav/books/{id}/sync` | `contacts.read` + Buch | Abgleich anstoßen (gedrosselt) – Modul `carddav` |
| POST | `/api/carddav/books/{id}/pause` / `resume` | `contact_books.manage` | Buch pausieren/aufnehmen – Modul `carddav` |
| POST | `/api/carddav/connections/test` | `contact_books.manage` | Verbindung prüfen, Adressbücher ermitteln – Modul `carddav` |
| GET/POST/PATCH/DELETE | `/api/carddav/connections[/{id}]` | `contact_books.manage` | Verbindungen (Geheimnisse nur schreibend), `pause`/`resume` – Modul `carddav` |

Alle CardDAV-Routen liegen unter dem Präfix `/api/carddav` bzw. `/settings/carddav` und werden über `ModuleService::ROUTES` zentral gesperrt (schreibend, 409); lesende CardDAV-Routen bleiben wie bei allen Modulen erlaubt. Schreibende Aufrufe auf CardDAV-Kontakte über `/api/contacts…` sperrt der Fachdienst (6.6).

Bestehende Routen `/api/customers…` bleiben in der Übergangszeit als Kompatibilitätsschicht (lesen über Kontakt + Rolle) und werden in Phase 4.5 entfernt (umgesetzt).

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
| Doppelte Kontakte | Hinweis beim Anlegen auf mögliche Dubletten (Name/E-Mail, nur Anzeige); keine Dublettenverwaltung und kein Zusammenführen in Calight |
| Gleichnamige Kontakte in verschiedenen Büchern | Buchname in Auswahl und Liste sichtbar |
| Abgleich überlastet Server/Calight | Drosselung (max. 1 Abgleich je Buch gleichzeitig, Mindestabstand 60 s für manuelle Auslösung), Blockgröße, Zeitlimits |
| Unvollständige Migration | wiederaufnehmbare Übernahme, vollständige Prüfung vor atomarer Umschaltung, Startsperre bis zur Umschaltung, Pflichtsicherung (10.3–10.7) |
| Datenschutz | Rechte je Buch, Datenminimierung im Protokoll, Anonymisierung, keine Kontaktdaten in Logs |

---

### 15.1 Schlüssel für Zugangsdaten externer Anbindungen (E4)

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
| Ohne Schlüssel | Der Schlüssel ist **optional**: Ohne `APP_SECRET_KEY_FILE`/`APP_SECRET_KEY` startet Calight normal; nur CardDAV-Verbindungen können nicht angelegt bzw. genutzt werden (verständliche Meldung). Die Startprüfung der Pfadlage greift nur, wenn ein Pfad konfiguriert ist. |
| Zuordnung | `SecretBox` ist Basisinfrastruktur ohne Fachbezug und wird später auch von CalDAV genutzt; ein Schlüsselverlust betrifft dann beide Anbindungen gleich. |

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
| Integration Modul/Pausen | Modul standardmäßig aus; bei Modul aus, pausierter Verbindung oder pausiertem Buch: Lesen erlaubt, Schreiben über `/api/carddav…` (409, Route) und über `/api/contacts…` (Fachdienst) abgelehnt, `contacts:sync` sendet **keine** Anfrage (Fake-Server zählt Aufrufe); Rollen, Beziehungen, Dokumente bearbeitbar; bestehender Kunde aus deaktiviertem Buch in neuem Angebot wählbar; Wiederaktivierung → „Abgleich ausstehend“, pausierte Bücher bleiben pausiert; `RouteAuthorizationTest` mit CardDAV-Präfixen |
| Integration Umwandlung | CardDAV-Buch → lokal in jedem Modulzustand: gleiche Buch- und Kontakt-IDs, Rechte, Rollen, Beziehungen, Dokumentlinks, vCards byte-gleich; kein HTTP-Aufruf; `source_missing` → `active`; danach lokal bearbeitbar |
| Integration ohne CardDAV | gesamter Kontakt- und Geschäftsablauf ohne Schlüssel, ohne Verbindung, ohne `contact_remote`-Tabelle (Phase 1–3) |
| Integration Auswahl | Monteur ohne Buchrecht wählt aktiven Kunden für Bericht ohne Auftrag; Kontakt ohne Rolle nie in der Auswahl |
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
| E4 | Zugangsdaten mit dauerhaftem Schlüssel außerhalb der Datenbank (15.1); Schlüssel optional für den Betrieb ohne CardDAV. |
| E6 | `contacts:migrate` bleibt ein eigenständiger Konsolenbefehl mit Prüfungen und abgesicherter Umschaltung (`0057` mit Vorbedingung). |
| E9 | Lieferanten-Freitext `contact` wird als `suppliers.order_recipient` (Bestell-Empfängerzusatz) weitergeführt. |
| E10 | `ROADMAP.md` Phase 4 ist durch dieses Konzept ersetzt. |
| M1 | Lokale Kontaktverwaltung (Bücher, Rollen, Beziehungen, Rechte) dauerhaft im Basissystem; CardDAV eigenes optionales Modul `carddav`, standardmäßig aus; Kalender unabhängiges Modul mit optionaler CalDAV-Anbindung; gemeinsame Technik (`WebDavClient`, `SecretBox`) erlaubt; keine Plugin-Plattform, keine Abhängigkeitsverwaltung. |
| A | Bestehende Kunden und Lieferanten bleiben bei deaktiviertem Modul (und pausierten Büchern) für neue Vorgänge nutzbar; Rollen, Beziehungen, Dokumente bleiben bearbeitbar; externe Kontaktdaten lesbar und schreibgeschützt mit erkennbarem Stand. |
| B | CardDAV-Buch kann jederzeit ohne Serverzugriff in ein lokales Buch umgewandelt werden; alle IDs, Rollen, Beziehungen, Dokumentverknüpfungen und Rechte bleiben; ausdrückliche Bestätigung, klar getrennt von Pausen. |
| P | Verbindungen und Bücher einzeln pausierbar; globale Wiederaktivierung hebt bewusste Pausen nicht auf; Wiederaufnahme nur mit manuellem erstem Abgleich (6.6). |

Ebenfalls festgelegt: neue Kontakt-UUIDs mit Zuordnungstabelle (10.4), vollständige Original-vCard inkl. Fotos (4.4, 5.5), wiederaufnehmbare Migration mit atomarer Umschaltung und Startsperre (10.3–10.7), Trennung von Kontaktbuchrechten und Geschäftspartnerinformationen inkl. Auswahl nach Vorgangsrecht (7.3, 7.4), Privatkunden-Ansprechpartner ohne künstliche Organisation (4.7).

### 17.2 Vor Phase 1 zu erledigen

| Nr. | Punkt |
|---|---|
| B1 | Bestandsabfragen (10.2) auf einer Kopie des Produktivbestands ausführen; Ergebnisse bestimmen Fixtures und Sonderfälle |

### 17.3 Offen für spätere Phasen

| Nr. | Frage | Phase |
|---|---|---|
| E5 | Ansprechpartner ausdrücklich Angeboten/Aufträgen zuordnen oder bei der Organisation belassen (Monteurssicht, Dokumente) | Phase 3 |
| E8 | Anonymisierung personenbezogener Kontakte mit Geschäftsbezug (DSGVO) | nach Phase 4.5 (offen) |

### 17.4 Technisch zu verifizieren (keine fachliche Entscheidung)

- Erweiterungen `curl`, `openssl`, `dom`, `sodium` im gebauten Image (Phase 4); `gd` ergänzen (Phase 2, Anzeigebilder).
- Radicale-Verhalten: `sync-collection`, ETag-Rückgabe nach `PUT`, unterstützte vCard-Versionen.
- Leistungsfähigkeit der Live-Joins über `contacts` bei realen Datenmengen (Index auf `customers.contact_id`, `suppliers.contact_id`).
- Dauer der Übernahme beim Produktivbestand (Blockgröße).

## 18. Entwicklungsphasen

Die Phasen 1–5 entsprechen den Roadmap-Schritten 4.1–4.5 in `ROADMAP.md`.

Die vorgeschlagene Reihenfolge weicht bewusst von der Ausgangsskizze ab: **CardDAV kommt nach der Integration.** Grund: Die Umstellung der Kunden- und Lieferantenverwaltung berührt nahezu alle Module (Live-Joins, Auswahllisten, PDFs, Bereinigung). Sie muss vollständig und konsistent laufen, bevor eine externe Datenquelle hinzukommt. Jede Phase hinterlässt eine vollständig nutzbare Anwendung.

### Phase 1 – Kontaktgrundlage und Migration
- B1 erledigt; `sabre/vobject` aufgenommen.
- Migration `0056` (additive Tabellen, Standardbuch, Zuordnungs- und Laufprotokoll), Konsolenbefehl `contacts:migrate` (Übernahme, Prüfung, `--discard`), Migration `0057` (geprüfte, atomare Umschaltung), Startsperre, Pflichtsicherung.
- `VCardDocument`, `ContactRepository`, `ContactService` (nur lokal; CardDAV-Bücher existieren noch nicht), `BusinessRoleService`, `BusinessPartnerInfo`, `ContactBookAccess`.
- `ModuleService`: `contacts` → `carddav` (weiterhin nicht implementiert), neue Beschreibung des Basissystems (6.6).
- **In derselben Programmversion** alle Live-Joins, Kunden- und Lieferantendienste, Dokumentverknüpfungen, PDFs und die Datenbereinigung auf das neue Modell umstellen. Die bisherigen Kunden- und Lieferantenoberflächen bleiben in Aufbau und Bedienung erhalten, lesen und schreiben aber über Kontakt + Rolle. Keine Mischform aus altem und neuem Datenzugriff.
- Stammdaten-JSON für Lieferanten kompatibel halten.
- Tests: Migration (inkl. Abbruch/Wiederaufnahme, Prüfungen P1–P11, Umschaltung), vCard-Roundtrip mit Fotos, Rollen, Geschäftspartnerinformation, Bereinigung.

### Phase 2 – Kontaktoberfläche, Rollen & Beziehungen
- Migration für `contact_photos`, `gd` im Image, Anzeigebilder.
- Menü „Kontakte“, Übersicht, Detail, Editor mit Mehrfachwerten, Rollenvergabe, Beziehungen (Ansprechpartner als eigenständige Kontakte).
- Kontaktbuchverwaltung für **lokale** Bücher, Buchrechte je Rolle (`ContactBookAccess`).
- `/customers` leitet um; Lieferantenpflege unter Stammdaten wird zum Verweis.

### Phase 3 – Einheitliche Auswahl in Geschäftsvorgängen
- Kontakt-/Rollenauswahl in Angeboten, Aufträgen, Rapporten, Berichten, Bestellungen, Artikelstamm über `/api/contact-picker` mit serverseitiger Rollen- und Buchprüfung.
- Anschriftenwahl für Dokumente (Rechnungs-/Baustellenzweck), Klärung E5.
- Monteurssicht (Mindestsicht) absichern.

### Phase 4 – Modul CardDAV-Anbindung
- 4a: Moduldefinition (`implemented`, Standard aus, `ROUTES`, `openItems`), Migration für `contact_remote`, `WebDavClient` mit SSRF-Schutz, `SecretBox` (15.1), Verbindungen, Ermittlung der Adressbücher, Abgleich (inkrementell + Fallback), Lesecache, `source_missing`, Pausen und wirksamer Zustand (6.6), Umwandlung in lokale Bücher (11.1).
- 4b: Direktes Schreiben (`PUT`/`DELETE` mit ETags) über `CardDavContactGateway`, Konfliktdialog, Verschieben lokal ↔ CardDAV, Neuverbindung.
- Test-Fake-Server (zählt Anfragen), manuelle Tests gegen Radicale.
- Der Kalender (eigenes Modul) nutzt später nur `WebDavClient` und `SecretBox`.

### Phase 4.5 – Konsolidierung
- Alte Kunden-/Lieferanten-Oberflächen und `/api/customers…` entfernen; Rechte `customers.*` auf `contacts.*` abbilden.
- Anonymisierung (E8). Zusammenführen entfällt (Abschnitt 27).
- Optionale Konsolidierungsmigration: eingefrorene Altspalten und `customer_contacts`/`customer_addresses` entfernen (nur nach Produktivbewährung und Sicherung; `contact_migration_map` bleibt als Herkunftsnachweis).
- Regressionstests, Prüfung Datenbereinigung und Berechtigungen, abschließende UI-Tests; Doku (`AGENTS.md`, `ROADMAP.md`, `master-data-json.md`, `system-purge.md`, `ui-guidelines.md`) nachziehen.

---

## 19. Umsetzungsstand Phase 4.1 und Abweichungen

**Umgesetzt:** `sabre/vobject` ^5.0 (Composer); Tabellen `carddav_connections` (nur Schema, ungenutzt), `contact_books`, `contact_book_permissions`, `contacts`, `contact_relations`, `contact_events`, `contact_migration_map`, `contact_migration_runs` (`0056`, additiv); Rollenspalten `customers.contact_id`/`role_ended_at`, `suppliers.contact_id`/`role_ended_at`/`order_recipient`; Standardbuch „Calight“ (lokal, Büro schreibend). `0057` schaltet atomar um (Zuordnung, Umschreiben der Dokumentverknüpfungen „Ansprechpartner“, Schutztrigger, Einfrieren der Altspalten und -tabellen) und verweigert sich mit `calight_contacts_not_verified`, solange kein aktueller bestandener Prüflauf vorliegt. Neuinstallationen (leerer Altbestand) laufen ohne Eingriff durch.

Dienste: `VCardDocument` (Adapter), `ContactService`, `BusinessRoleService`, `BusinessPartnerInfo`, `ContactBookAccess`, `ContactMigrationService`, `DatabaseBackup`, `MaintenanceGate`. Konsole: `contacts:backup`, `contacts:status`, `contacts:migrate [--backup=… --backup-sha256=…] [--verify-only] [--discard --confirm]`. Kunden-, Lieferanten-, Stammdaten-, Angebots-, Auftrags-, Rapport-, Tagesbericht-, Aufmaß-, Bestell-, Dokument-, Mobil- und PDF-Zugriffe lesen Namen, Anschriften und Ansprechpartner aus den Kontakten. Bereinigung: neuer Bereich „Kontakte“ (Stammdaten).

**Abweichungen (mit Begründung):**

1. Beschriftung weiterer Anschriften in `X-CALIGHT-LABEL` statt `LABEL`: `LABEL` bezeichnet in vCard die formatierte Postanschrift und würde von Clients als solche angezeigt.
2. Hausnummer zusätzlich in `X-CALIGHT-HOUSE-NUMBER`; die Straßenkomponente von `ADR` enthält „Straße Hausnummer“, damit externe Clients vollständige Anschriften zeigen und die Trennung verlustfrei bleibt.
3. Zusätzliche Indexspalte `contacts.primary_postal_code` (Suche und Listen nach PLZ wie bisher).
4. `customers.customer_type` wird bei neuen Rollen weiterhin geschrieben (Schemazwang `NOT NULL`), maßgeblich ist aber die Kontaktart; neue Lieferanten erhalten `name = ''`.
5. USt-ID und kaufmännische Notiz bleiben Rollendaten in `customers` (nicht in der vCard).
6. Funktion eines Ansprechpartners steht in `contact_relations.function`; `TITLE` der Person wird nur beim Anlegen gesetzt.
7. Verwaiste Altverknüpfungen „Ansprechpartner“ (Ziel bereits gelöscht) bleiben unverändert und sind nur eine Warnung (P8), kein Abbruchgrund.
8. Inaktive Kunden/Lieferanten: Kontakt bei der Migration archiviert; spätere Archivierung über die bisherige Oberfläche ändert nur `active` der Rolle.
9. Lokale Kontakte gehören zum Basissystem; das Modul heißt `carddav` (nicht implementiert, aus).

**Offen (Phase 4.3 ff.):** Auswahl in Vorgängen, CardDAV, Anonymisieren (Kontaktoberfläche und `role_ended_at` siehe Abschnitt 20).

## 20. Umsetzungsstand Phase 4.2 und Abweichungen

**Umgesetzt:**

- **Migration `0058`:** `contact_photos` (abgeleitete Vorschau, CASCADE) sowie Trigger, die den Widerspruch „Rolle beendet, aber aktiv“ (`role_ended_at` gesetzt und `active = 1`) für `customers` und `suppliers` verhindern.
- **Navigation:** Unter „Allgemein“ steht „Kontakte“ statt „Kunden“ (`contacts.read`). `/customers` und `/customers/{id}` leiten Benutzer mit Kontaktzugriff (und Buchleserecht) auf `/contacts?role=customer` bzw. die Kontaktseite um; ohne Kontaktzugriff bleiben die bisherigen Seiten. `/customers/{id}/edit` und alle `/api/customers…`-Endpunkte bleiben unverändert. Stammdaten → „Lieferanten“ und `/master-data#suppliers` führen zu `/contacts?role=supplier`; die Lieferantenauswahl der Stammartikel bleibt. Einstellungen → Kontakte → Kontaktbücher (`contact_books.manage`).
- **Übersicht `/contacts`:** Reiter Alle Kontakte / Kunden / Lieferanten / Ohne Geschäftsrolle (Reiter = aktive Rolle; Kontakte mit beiden Rollen erscheinen in beiden), Suche über `search_text` und Rollennummern, Filter Art, Kontaktbuch, Status (archivierte standardmäßig ausgeblendet), serverseitige Seiten über `list-view.js`, Rollenbadges mit Nummer, bevorzugte Kommunikation, Ort, Fotovorschau. Die Liste lädt nie vCards.
- **Detail `/contacts/{id}`:** Lesemodus mit Reitern Übersicht, Rollen & Beziehungen (Geschäftsrollen Kunde/Lieferant oben, darunter Ansprechpartner und Objekte; früherer Anker `#roles` führt dorthin), Vorgänge (Angebote/Aufträge über die Kundenrolle, Bestellungen über die Lieferantenrolle, je Modulrecht), Dokumente (Kundenrolle → Ziel `customer`, sonst `contact`). tel:/mailto:-Links, Kartenlink (OpenStreetMap-Suche, erst beim Klick). Aktionen im Menü „Weitere Aktionen“.
- **Editor `/contacts/new`, `/contacts/{id}/edit`:** ein Editor für Personen und Organisationen; mehrere Telefonnummern (geschäftlich, privat, mobil, Fax, sonstige) und E-Mail-Adressen mit genau einem bevorzugten Wert, mehrere Anschriften mit Zweck, Bezeichnung und Hauptanschrift, Websites, Kategorien, Notiz, optionaler Anzeigename. `VCardDocument::editable()/applyEditable()` arbeitet mit Eigenschaftsreferenzen (`TEL:0`) und ändert nur betroffene Eigenschaften (Parameter, Gruppen, unbekannte `TYPE`-Werte und alle übrigen Eigenschaften bleiben; Hinweis „Weitere vCard-Angaben bleiben erhalten“). Versionsprüfung (409), Warnung bei ungespeicherten Änderungen.
- **Rollen:** „Als Kunde/Lieferant führen“ vergibt die Nummer erst dann (Nummernkreis `customer`/`supplier` oder geprüfte manuelle Nummer). „Rolle beenden“ setzt `role_ended_at` und `active = 0`; Lieferantenrollen mit aktiven Stammartikeln lassen sich nicht beenden. „Rolle reaktivieren“ (auch „Als … führen“ bei beendeter Rolle) behält ID und Nummer und reaktiviert einen archivierten Kontakt. Archivieren der bisherigen Kunden- bzw. Lieferantenoberfläche beendet bzw. reaktiviert die Rolle über denselben Dienst (`BusinessRoleService`).
- **Archiv/Löschen:** Archivieren eines Kontakts beendet seine aktiven Rollen (im Dialog genannt); Reaktivieren stellt nur den Kontakt her. Archivierte Kontakte erhalten keine neue Rolle und werden nicht bearbeitet. Physisches Löschen nur ohne Rollen, Beziehungen (auch beendete), Dokumentverknüpfungen und Übernahmenachweis (`contact_migration_map`); Server prüft erneut.
- **Beziehungen:** bestehende Person verknüpfen oder neue Person direkt anlegen (`/contacts/new?relate_to=…`), Funktion, Hauptansprechpartner, Anzeige in beiden Richtungen („Ansprechpartner“ / „Ansprechpartner bei“), Ansprechpartner auch für Privatpersonen, Beziehung beenden ohne Kontaktverlust. Leserecht auf beide Kontakte, Schreibrecht auf den bearbeiteten; nicht lesbare Gegenseiten werden nur gezählt.
- **Kontaktbücher:** anlegen, umbenennen, Büro-Recht (kein/lesen/schreiben), Standardbuch wechseln, leere Bücher entfernen (archivieren; Name bleibt reserviert). Verschieben zwischen lokalen Büchern mit Schreibrecht in beiden Büchern; ID, UID, Rollen, Beziehungen und Dokumente bleiben (`moved_book`).
- **Fotos:** Upload JPEG/PNG/GIF bis 10 MiB (finfo), Verkleinerung auf höchstens 1024 px und 1 MiB als JPEG in `PHOTO` der vCard, Vorschau 256 × 256 unter `documents/contact-photos/<Kontakt>/<UUID>.jpg`. Ohne GD: Platzhalter, Upload mit Hinweis abgelehnt.
- **Rechte:** Pfadregeln `contacts.read` / `contacts.write` / `contacts.roles` / `contact_books.manage`; Datensatz- und Buchprüfung in `ContactManagementService`. Monteure haben weiterhin keinen Zugang; ihre Kundenauswahl und Kundendaten in Vorgängen laufen unverändert über `BusinessPartnerInfo`.
- **Bereinigung:** `contact_photos` gehört zum Bereich „Kontakte“, Vorschaudateien werden mit entfernt.

**Abweichungen (mit Begründung):**

1. Monteurrechte je Buch werden in der Oberfläche nicht angeboten (Monteure haben kein `contacts.read`); vorhandene Einträge bleiben unverändert, eine spätere Lesefreigabe braucht nur Rollenrecht und Buchrecht.
2. Entfernte Kontaktbücher werden archiviert statt gelöscht (Protokoll `contact_events` verweist per RESTRICT auf Bücher); ihr Name bleibt reserviert.
3. Rollen-Reiter zeigen nur aktive Rollen; Kontakte mit beendeter Rolle erscheinen unter „Ohne Geschäftsrolle“ und tragen ein gedämpftes Badge.
4. Altzustand „inaktiv ohne Enddatum“ (frühere Deaktivierung) gilt als beendete Rolle; neue Beendigungen setzen immer das Enddatum.
5. Die Funktion „Kopieren“ eines Kunden gibt es nur noch auf der bisherigen Bearbeitungsseite; die Kontaktverwaltung legt neue Kontakte an.
6. Der Kartenlink nutzt die OpenStreetMap-Suche; es werden keine Daten vorab übertragen.

## 21. Umsetzungsstand Phase 4.3 und Abweichungen

Migration `0059_business_contacts`: `offers.contact_person_id`/`customer_address_key`, `work_reports.contact_person_id`, `purchase_orders.contact_person_id`/`supplier_address_key`, Tabelle `order_contacts` (mehrere Ansprechpartner, höchstens ein Hauptansprechpartner, nur Personen; Bereinigung mit dem Bereich Aufträge).

- **Gemeinsame Auswahl** `public/assets/partner-picker.js` (`CalightPartnerPicker`) für Kunden und Lieferanten; API `GET /api/contact-picker?purpose=…&q=…` und `GET /api/contact-picker/{rollenId}`. Berechtigt über die Schreibberechtigung des Vorgangs (offers, orders, workreports, daily, purchases, articles); Treffer nur aktive Rollen nicht archivierter Kontakte, kompakt (Name, Nummer, Ort), Ansprechpartner ohne Kommunikationsdaten.
- **Direktanlage** mit `contacts.roles` + `contacts.write`: neuer Kunde/Lieferant mit Dublettenhinweis, Rolle für vorhandenen Kontakt (nur bewusst, bestehende Nummernkreise), neue oder vorhandene Person als Ansprechpartner. Eingaben des Elternformulars bleiben erhalten.
- **Vorgänge:** Angebote (Ansprechpartner, Anschrift; Rechnungsanschrift vorgeschlagen; Revisionen/Kopien übernehmen), Aufträge (übernehmen den Ansprechpartner des Angebots, danach unabhängig; mobile Ansicht mit Anruf/E-Mail), Rapporte (Name zusätzlich als Text), Tagesberichte (Kunde optional), Bestellungen (Ansprechpartner und Anschrift im Datenstand), Artikel (Lieferant).
- **Historie:** Ausgestellte Dokumente und Bestell-Datenstände bleiben unverändert; bestehende Zuordnungen beendeter Beziehungen bleiben sichtbar, werden aber nicht neu angeboten.

**Abweichungen:** Für Ansprechpartner im Picker werden Buchrechte nicht geprüft (Geschäftspartnerinformation nach 7.3). Die bisherige Lieferanten-Schnellanlage der Bestellungen bleibt als Ausweichweg ohne Kontaktrechte. Aufträge drucken keine Anschrift, daher keine Anschriftenwahl im Auftrag; Lieferanschrift bleibt Freitext. Kontaktfoto im Editor wird erst beim Speichern übernommen (Abbrechen verwirft es).

## 22. Review vor Phase 4.4 (CardDAV)

Modulübergreifende Prüfung von 4.1–4.3. Korrigiert:

- **Buchrechte in der Kompatibilitätsschicht (mittel):** `/customers/{id}`, `/customers/{id}/edit`, `/api/customers…` (Anlage, Änderung, Kopie, Archivierung), `/api/master-data/suppliers…` und die Lieferanten-Schnellanlage `/api/purchase-orders/suppliers` prüften nur `customers.*`/`master_data.write`. Seither gilt für Rollen mit Kontaktzugriff dasselbe Buchrecht wie in der Kontaktverwaltung (`ContactBookAccess::legacyPartner`; Anlage = Standardbuch). Das verhindert auch, dass die alte Pflege später CardDAV-Kontakte lokal überschreibt. `/customers/{id}/edit` leitet mit Kontaktzugriff in den Kontakteditor (verlustfrei, mit Versionsprüfung). Geschäftspartnerinformation und Auswahl bleiben buchunabhängig (7.3/7.4).
- **Beziehungen (niedrig):** Bearbeiten einer beendeten Beziehung reaktivierte sie stillschweigend; fehlte `primary`, wurde der Hauptansprechpartner entfernt. Jetzt 409 bzw. bisheriger Wert; erneutes Beenden bleibt folgenlos.
- **vCard-Gruppen (niedrig, CardDAV-relevant):** Beim Löschen eines gruppierten Werts (`item1.EMAIL`) bleiben keine verwaisten Begleiteigenschaften (`item1.X-ABLabel`) zurück; andere Gruppen und unbekannte Eigenschaften bleiben unverändert.

Empfehlungen (nicht umgesetzt, Grundsatz- oder Folgeentscheidungen):

1. **Alte Pflege ohne Versionsprüfung:** `BusinessRoleService::updateCustomer/updateSupplier` schreiben ohne erwartete Version und gleichen Ansprechpartner pauschal ab. Erreichbar nur noch für Rollen ohne Kontaktzugriff bzw. über die Stammdaten-API; Entfernung wie geplant in Phase 4.5 (umgesetzt, Abschnitt 29).
2. **Stammdatenimport (JSON)** legt Lieferanten weiterhin im Standardbuch ohne Buchprüfung an (`master_data.write`); vor CardDAV-Standardbüchern festlegen, ob der Import auf lokale Bücher beschränkt bleibt.
3. **Anschriftenschlüssel:** Ohne `X-CALIGHT-ID` ist der Schlüssel ein Hash der Anschrift. Externe Änderungen (4.4) lassen gewählte Anschriften in Entwürfen auf die vorgeschlagene Anschrift zurückfallen; ausgestellte Dokumente und Bestell-Datenstände sind nicht betroffen. Beim Abgleich `X-CALIGHT-ID` nachtragen oder Rückfall im Entwurf anzeigen.
4. **Externe Löschungen/Artwechsel (4.4):** Kontakte mit Rollen, Beziehungen oder Vorgangsbezug (`references()`) dürfen nie gelöscht werden (FK `RESTRICT`), sondern werden `source_missing`. Ein externer Wechsel Person → Organisation bei Ansprechpartnern muss im Abgleich als Konflikt behandelt werden (`order_contacts` prüft die Art nur beim Schreiben).
5. **Suche:** Picker und Übersicht suchen per `LIKE` über `search_text` (Tabellenscan, Grenze 20 bzw. Seitengröße). Für einige tausend Kontakte ausreichend; bei Bedarf FTS5 in Phase 5.

Einschätzung: Datenmodell, Rechte und vCard-Verarbeitung sind für Phase 4.4 tragfähig.

## 23. Umsetzungsstand Phase 4.4.1 (CardDAV-Grundlage)

Vor Beginn behoben (Review §22, Empfehlungen 1 und 2): Die alte Kunden- und Lieferantenpflege (`PUT /api/customers/{id}`, `PUT /api/master-data/suppliers/{id}`) verlangt die Kontaktversion `contactVersion` (409 bei fehlender oder veralteter Version); der Lieferantenimport (Stammdaten-JSON) prüft Schreibrechte im Buch vorhandener Lieferanten bzw. im Standardbuch (`ContactBookAccess::requireSupplierImport`).

Umgesetzt (Migration `0060`: `carddav_connections.last_checked_at`, `discovery_json`):

- **Modul** `carddav` implementiert, Standardwert **aus** (`DEFINITIONS[...]['default']`), `ROUTES['carddav'] = ['/api/carddav']` (zentrale 409-Sperre schreibender Aufrufe, Entfernen ausgenommen), `openItems('carddav')`. `CardDavConnectionService` prüft Modul und Pause zusätzlich selbst (auch für `carddav:check` in der Konsole).
- **Gemeinsame Infrastruktur** (ohne Fachbezug, für CalDAV wiederverwendbar): `Infrastructure\Security\SecretBox` (15.1, Fingerabdruck `secrets.key_fingerprint`), `Infrastructure\WebDav\WebDavClient` (SSRF-Schutz, IP-Pinning, Weiterleitungen nur gleicher Host, Zeit- und Größenlimits, kein Proxy), `AddressPolicy`, `MultiStatus` (ohne DTD/Entitäten).
- **CardDAV:** `Application\CardDav\CardDavClient` (direkte Adressbuch-URL, `current-user-principal`, `/.well-known/carddav`, `addressbook-home-set`, sonst Principal als Home-Set wie bei Radicale; Rechte aus `current-user-privilege-set`, vCard-Versionen), `CardDavConnectionService`, Routen unter `/api/carddav/connections` (`contact_books.manage`).
- **Oberfläche:** Abschnitt „CardDAV-Verbindungen“ unter Einstellungen → Kontaktbücher (`carddav-connections.js`), Dialog mit „Verbindung testen“ (speichert nichts), Status, letzte Prüfung, Adressbücher mit Rechten, technische Details aufklappbar.
- **Konsole:** `secrets:generate-key`, `secrets:status`, `secrets:reset --confirm`, `carddav:check`.

Abweichungen und Festlegungen:
- Freigabe privater Netze je Verbindung (`network_scope = private`) mit ausdrücklicher Bestätigung; sie gilt praktisch nur für den Host dieser Verbindung, da Weiterleitungen auf andere Hosts nie verfolgt werden. `http` nur zu privaten Adressen.
- Erlaubte Ports über `APP_DAV_PORTS` (Standard 80, 443, 5232, 8443) statt je Verbindung.
- Schlüsselrotation (`secrets:rotate-key`) ist noch nicht umgesetzt; nach Schlüsselverlust `secrets:reset --confirm` und Passwörter neu eingeben.
- Ermittelte Adressbücher werden nur angezeigt (`discovery_json`); `contact_books`-Einträge vom Typ `carddav`, Rechte je Buch und der Abgleich folgen mit Phase 4.4.2.

## 24. Umsetzungsstand Phase 4.4.2 (Einbinden und lesender Abgleich)

Umgesetzt (Migration `0061`: Tabelle `contact_remote` mit Triggern „nur CardDAV-Bücher“, „gleiches Buch wie der Kontakt“, unveränderliche Zuordnung, kein Buchwechsel zugeordneter Kontakte; `contact_books.remote_name`, `remote_access`, `last_sync_summary_json`):

- **Einbinden** (`CardDavBookService::integrate`, `POST /api/carddav/connections/{id}/books`): nur Adressbücher aus der letzten Ermittlung der Verbindung, je Verbindung einmal; lokaler Name frei wählbar, Büro-Recht „Lesen“ oder „Kein Zugriff“; danach sofort erster vollständiger Abgleich.
- **Abgleich** (`CardDavSyncService`, `CardDavSyncClient`): wirksamer Zustand nach 6.6 einschließlich „Abgleich ausstehend“ (nur manueller Start), atomare Sperre `sync_locked_until`, `sync-collection` mit Token (Erstabgleich mit leerem Token), bei ungültigem Token kontrollierter Neuabgleich, ohne Unterstützung getctag und PROPFIND mit ETag-Vergleich; `addressbook-multiget` in Blöcken zu 50 mit GET als Rückfall. Alle Serveradressen müssen im Adressbuch liegen (gleicher Ursprung, direkte Mitglieder) und laufen über `WebDavClient`. Die Original-vCard wird unverändert gespeichert (`contact_remote.raw_sha256`), Fotos nur eingebettet (keine URL-Abrufe). Token/ctag werden erst nach vollständiger Verarbeitung fortgeschrieben; Löschungen nur nach vollständiger Auflistung bzw. ausdrücklicher Löschmeldung. Zusammenfassung je Lauf (neu, aktualisiert, wieder vorhanden, entfernt, Quelle fehlt, fehlerhaft) ohne Inhalte.
- **Identität:** Zuordnung über `href`, sonst UID im Buch (verschobene oder wieder aufgetauchte Ressourcen behalten die Kontakt-ID). Doppelte UID, ungültige vCard und Artwechsel bei Rollen/Beziehungen → nicht übernommen, Prüfhinweis `contact_remote.issue`, Ereignis `needs_review`.
- **Auslöser:** manuell (Administratoren, `POST /api/contact-books/{id}/sync`), bei Bedarf aus Kontaktliste und Partnerauswahl (`POST /api/contacts/sync-due`, `contacts.read`, nur lesbare Bücher, Intervall `carddav.sync_interval_minutes`, Standard 15, Zeitbudget 10 s, Sitzung wird vorher freigegeben), Konsole `contacts:sync`.
- **Geschäftsdaten an externen Kontakten:** Rollen & Beziehungen verlangen bei CardDAV-Büchern `contacts.roles` und Leserecht im Buch (7.4); die vCard bleibt schreibgeschützt; Archivieren, Verschieben und Löschen bleiben gesperrt. Der Abgleich vergibt nie Rollen.
- **Pausen, Umwandeln, Entfernen** (`/api/contact-books/{id}/pause|resume|convert|remove`): ohne Serverzugriff in jedem Modulzustand. Umwandeln nach 11.1 (Bestätigung durch Buchnamen, `book_converted`). Entfernen nur ohne verwendete Kontakte: Cache löschen, Buch als lokales Buch archivieren; danach ist die Verbindung entfernbar (keine verwaisten Daten).
- **Oberfläche:** Einstellungen → Kontakte getrennt in „Kontaktbücher“ (gemeinsame Übersicht mit Quelle, Abgleichstatus, letzter Erfolg, Aktionen) und „CardDAV-Verbindungen“ (umrandete Karten, Adressbuchtabelle mit „Einbinden“ bzw. Verweis, volle URLs nur in den technischen Details, Warnung bei http). Ein erfolgreicher Formulartest wird beim Speichern unveränderter Angaben übernommen (serverseitig per HMAC in der Sitzung, ohne Passwortspeicherung).
- **Bereinigung:** `contact_remote` gehört zum Bereich „Kontakte“.

Abweichungen und Festlegungen:
- Multiget-Blockgröße 50 statt 100 (Antwortlimit 48 MiB je Anfrage für eingebettete Fotos).
- Manueller Abgleich nur für Administratoren; Benutzer mit Leserecht lösen nur den Abgleich bei Bedarf aus.
- Bei Zeitüberschreitung bleibt ein konsistenter Teilstand ohne Tokenfortschreibung; der nächste Lauf setzt ohne Duplikate fort.
- Geänderte Anschriften: Angebote zeigen einen Hinweis, wenn die gewählte Anschrift nicht mehr eindeutig vorhanden ist; die Auswahl wird nicht still umgestellt (gespeicherter Schlüssel bleibt).
- Schreiben auf den Server (ETags, If-Match) folgt mit Phase 4.4.3 (Abschnitt 26).

## 25. Feinschliff nach Phase 4.4.2 (Kommunikationsdaten und Darstellung)

- **Doppelte Telefonnummern** stammen aus den Original-vCards (z. B. `TEL;TYPE=HOME` und `TEL;TYPE=HOME,VOICE` mit gleicher Nummer, `TYPE=CAR` gleich `CELL,PREF`). Die vCards bleiben unverändert; `VCardDocument::communication()` fasst nur für die Anzeige gleiche Nummern (Vergleich über Ziffern, `00` = `+`) und E-Mail-Adressen (ohne Groß-/Kleinschreibung) zusammen und vereinigt deren Typen.
- **Bevorzugte Daten** werden zentral ermittelt: Reihenfolge nach PREF-Rang (vCard 4.0 `PREF=1..100`, vCard 3.0 `TYPE=pref`), sonst Originalreihenfolge; gruppierte Eigenschaften übernehmen ihr `X-ABLABEL`. `primaryPhone()` (erste Nummer ohne reines Fax) und `primaryEmail()` speisen Index, Liste, Karten, Detail und Geschäftspartner-Angaben gleichermaßen.
- **Sortierung**: Personen „Nachname, Vorname“, ohne strukturierten Namen aus dem Anzeigenamen abgeleitet; gespeicherte Daten bleiben unverändert.
- **Bestehende Kontakte**: `ContactIndexRefresher` berechnet die abgeleiteten Indexspalten einmal je Regelstand (`operational_settings` `contacts.index_version`) neu – ohne vCard, Version oder Änderungszeit zu verändern.
- **„Geändert“** in der Übersicht zeigt echte Datenänderungen: Ein Abgleich ohne inhaltliche Änderung setzt nur `contact_remote.last_seen_at`.

## 26. Umsetzungsstand Phase 4.4.3 (schreibender CardDAV-Zugriff)

Umgesetzt ohne Migration (vorhandene Spalten `contact_remote.etag/issue`, `contact_books.remote_access`, Sperre `sync_locked_until`; Ereignistypen aus dem bestehenden Bestand):

- **Rechte** (`ContactBookAccess::canWrite`, `hasWriteRight`): Externe Bücher sind nur mit ausdrücklichem Schreibrecht im Buch beschreibbar (auch für Administratoren ein Eintrag „write“ erforderlich) und nur, wenn `CardDavSyncService::writeBlocker()` keinen Grund meldet (Modul, Pausen, Zugangsdaten, vollständiger Abgleich, „Abgleich ausstehend“, `remote_access`). Nur die Kontaktverwaltung erhält den Prüfer; Stammdaten-, Bestell- und Kundenformulare behandeln externe Bücher weiter als lesbar. `ContactBookService::update` erlaubt „write“ für externe Bücher, sofern `remote_access` nicht `read`/`none` ist; der Verbindungstest aktualisiert `remote_access` eingebundener Bücher.
- **Schreiben** (`CardDavContactWriter`): Anlage mit Editor-ID (`client_id`) und `If-None-Match: *`, idempotent auch nach unklarem Ausgang (412 + gleiche UID → Übernahme); Änderung, Foto und Löschung mit `If-Match`; nach Erfolg Übernahme der tatsächlich gespeicherten Fassung und des ETags (schwache ETags → unbestätigt). Unklare Ausgänge setzen `etag = ''` und einen Prüfhinweis; weitere Schreibvorgänge verlangen „Serverstand laden“ (`POST /api/contacts/{id}/refresh`) oder einen Abgleich. Alle Anfragen laufen über `WebDavClient` mit denselben Netzwerkprüfungen, ohne Weiterleitungen.
- **vCard-Erhalt** (`VCardDocument`): Der Editor ändert nur tatsächlich geänderte Eigenschaften; unveränderte Namen, Listen, Typen, Zwecke, Kennzeichnungen und PREF-Angaben bleiben byteweise erhalten. „Bevorzugt“ entspricht dem Hauptwert (höchster PREF-Rang); nur eine geänderte Auswahl setzt PREF neu. `create()` unterstützt 3.0/4.0, `convertedTo()` die Umwandlung beim Veröffentlichen in ein 3.0-Buch.
- **Verschieben:** lokal → extern (Veröffentlichen, bei lokalem Fehler Rücknahme auf dem Server), extern → lokal (Übernahme, danach Löschung auf dem Server; bei eindeutiger Ablehnung Rücknahme, bei unklarem Ausgang Hinweis und Ereignis `needs_review`). ID, Rollen, Beziehungen, Dokumente und Geschichte bleiben.
- **Anlage mit Rollen/Beziehung:** Prüfung vor dem Serverzugriff; scheitert danach der lokale Teil, meldet Calight „teilweise gespeichert“, erneutes Speichern ergänzt nur das Fehlende (kein zweites PUT).
- **Archivieren** externer Kontakte ist eine lokale Angabe (internes Schreibrecht genügt, Server unbeteiligt). Löschen auf dem Server nur ohne Bezüge; sonst Archivieren oder Übernahme in ein lokales Buch.
- **Oberfläche:** gleicher Editor für lokale und externe Kontakte, Buchauswahl mit externen Büchern (nicht beschreibbare deaktiviert), Hinweis „wird direkt auf dem Server gespeichert“, Konfliktbereich mit erhaltenen Eingaben, Doppelklickschutz; Detailansicht mit „CardDAV“ bzw. „CardDAV · schreibgeschützt“ und Grund, „Serverstand laden“, getrennte Dialoge „Kontakt auf dem Server löschen“ und „In lokales Kontaktbuch übernehmen“.
- **Tests:** `CardDavWriteTest` (simulierter Server: Anlage, Wiederholung, Normalisierung, Bearbeiten mit Erhalt fremder Daten, 412, lokale Versionskonflikte, Zeitüberschreitung vor/nach dem Speichern, 403/500/Verbindungsabbruch, gesperrte Zustände, Rechte, Löschen, Übernahme, Veröffentlichen, keine Geschäftsdaten in vCards, keine Dubletten nach Abgleich), `VCardRoundTripTest`.

Abweichungen und Festlegungen:
- Kein feldweiser Konfliktdialog: Bei 412 bleiben die Eingaben sichtbar, der aktuelle Stand lässt sich vergleichen und neu laden.
- Verschieben zwischen zwei externen Büchern ist nicht umgesetzt (Folgeschritt; Weg: Übernahme in ein lokales Buch, dann Veröffentlichen).
- Stand Phase 4.4.3: Die bisherigen Kunden-/Lieferantenformulare und Schnellanlagen schrieben nur lokal (Standardbuch). Seit Phase 4.5 verwenden Schnellanlagen das Standardbuch für neue Kontakte, auch ein freigegebenes externes Buch ([carddav.md](carddav.md), „Standardbuch und abgeschaltetes Modul“).
- Foto-Änderungen im Editor werden nach den Kontaktdaten als zweiter, ebenfalls ETag-geschützter Schreibvorgang übertragen.
- Ist nach einer unklaren Übernahme die Serverressource doch noch vorhanden, verhindert seit Migration `0062` ein Grabstein (`carddav_tombstones`) den erneuten Import; der Hinweis und das Ereignis `needs_review` weisen darauf hin (Abschnitt 27).

## 27. Feinschliff Phase 4.4.4 (Kontaktverwaltung abgeschlossen)

**Abgrenzung.** Die Kontaktverwaltung bleibt bewusst schlank; umfangreiche Pflege erfolgt in Thunderbird bzw. anderen CardDAV-Clients. Keine Dublettenverwaltung, kein Zusammenführen, keine automatische Datenbereinigung, keine Warnungen wegen doppelter Kommunikationsdaten, keine CRM-Funktionen. Original-vCards bleiben verlustfrei; der Organisationstext der vCard (`ORG`) bleibt von tatsächlich verknüpften Organisationskontakten (Beziehungen) getrennt. Der Ereignistyp `merged` bleibt nur als Wert der bestehenden CHECK-Liste erhalten.

**Rechte und CardDAV (Migration `0062`).** Schreibfreigabe eines externen Buchs (`contact_books.write_enabled`) getrennt vom Bürozugriff; die Migration setzt sie nur für Bücher mit bisherigem Schreibrecht. Ein freigegebenes externes Buch kann Standardbuch für neue Kontakte sein (`operational_settings` `contacts.new_contact_book`); ist es nicht beschreibbar, zeigt der Editor einen Hinweis ohne Vorauswahl, der Server speichert nie still lokal. Verschieben eines externen Kontakts in ein lokales Buch löscht ihn auf dem Server (Bestätigung nennt die Wirkung); „Kopieren“ legt eine unabhängige Kopie mit neuer UID an. Grabsteine (`carddav_tombstones`) verhindern Doppelimporte nach unklarem Löschen bei der Übernahme. Verbindungskarten unterscheiden „Letzter Verbindungstest“ und „Letzter Kontaktabgleich“, Adressbuchadressen erscheinen in den technischen Details ohne erneute Serveradresse.

**Übersicht.** Reiter Alle Kontakte/Kunden/Lieferanten; „Ohne Geschäftsrolle“ und Kontaktart liegen in den erweiterten Filtern. Kunden/Lieferanten gelten als Reiter (`tabFilters` in `list-view.js`): kein Chip, „Alle zurücksetzen“ behält den Reiter. Der zuletzt verwendete Listenstatus liegt in `sessionStorage`; Brotkrümel und Abbrechen auf Detail- und Editorseite führen dorthin zurück, die Scrollposition wird bei Rückkehr wiederhergestellt. Firmensuche weiterhin über die Freitextsuche.

**Detail und Editor.** Initialen zentral nach derselben Regel (erstes und letztes Wort des Anzeigenamens: `VCardDocument::initials`, `CalightContacts.initials`). Stern nur bei mehreren Einträgen; im Editor wählt ein anklickbarer Stern den bevorzugten Wert. Logos und Bilder vollständig (`object-fit: contain`). Abteilung = zweite `ORG`-Komponente (weitere Komponenten bleiben). Herkunft und Abgleich einklappbar mit Kontaktbuch, Schreibmöglichkeit, letztem Abgleich und Prüfhinweis. Editor: Bild im Stammdatenbereich, zwei unabhängig fließende Spalten, Anschriften über volle Breite, Speicherziel bei externen Büchern oben, fehlgeschlagene Bildübertragung nach der Anlage als Hinweis auf der Detailseite. Die vCard-Notiz ist als „Notiz (Teil der vCard)“ von internen Rollennotizen getrennt.

**Geschäftsrollen.** Lokale Felder: Kunde – Rechnungs-E-Mail, unsere Lieferantennummer beim Kunden; Lieferant – Bestell-E-Mail, interne Notiz (zusätzlich bestehend: Umsatzsteuer-ID, interne Notiz Kunde, unsere Kundennummer beim Lieferanten, Bestell-Empfängerzusatz). Sie gelangen nie in eine vCard. Rollen kompakt; „Rolle beenden“ im Aktionsmenü.

**Vorgänge.** Schnellanlage aus dem Kontakt (Angebot, Regieauftrag, Bestellung) über die bestehenden Anlegedialoge der Übersichten (`?new=1&partner=…`, `CalightPartnerPicker.takeNewIntent`/`preselect`); nur mit Schreibrecht, aktiver Rolle und aktivem Modul, der Server prüft die Auswahl erneut. Personen zeigen zusätzlich Vorgänge, in denen sie Ansprechpartner sind (Angebote und Bestellungen über `contact_person_id`, Aufträge über `order_contacts`), nur mit Leserecht des Moduls und Aufträge nach `OrderVisibility`; je Art höchstens 25.

**Bewusst offen.** Verschieben zwischen zwei externen Büchern; Schnellanlage von Rapporten (bestehender Ablauf ohne Vorauswahl); Vorauswahl eines Ansprechpartners bei der Schnellanlage aus einem Personenkontakt.

## 28. Typisierung von Telefon, E-Mail und Anschriften

Ziel ist größtmögliche Kompatibilität mit vCard 3.0/4.0, Radicale, Thunderbird und iOS. Keine Migration: Typen werden beim Lesen abgebildet und nur bei einer Typänderung im Editor geschrieben; unveränderte Werte bleiben bytegleich.

**Telefon** (`VCardDocument::PHONE_TYPES`, Bezeichnungen `TYPE_LABELS`, im Editor, auf der Detailseite und in der Auswahl identisch):

| Calight | Anzeige | TYPE |
|---|---|---|
| `work` | Geschäftlich | WORK |
| `work_cell` | Geschäftlich mobil | WORK,CELL |
| `home` | Privat | HOME |
| `home_cell` | Privat mobil | HOME,CELL |
| `cell` | Mobil | CELL (gelesen auch MOBILE, IPHONE) |
| `work_fax` | Fax geschäftlich | WORK,FAX |
| `home_fax` | Fax privat | HOME,FAX |
| `fax` | Fax | FAX |
| `other` | Sonstige | keiner der obigen |

Beim Typwechsel werden nur WORK/HOME/CELL/MOBILE/IPHONE/FAX ersetzt; PREF, VOICE, eigene `X-…`-Typen, Gruppen und `X-ABLabel` bleiben. Kombinierte Werte mit Fax und Mobil gelten als mobil. Reine Fax-Nummern (auch WORK,FAX) werden nicht als Telefon für Schnellaktionen verwendet.

**E-Mail:** Geschäftlich (WORK), Privat (HOME), Sonstige; Behandlung wie bisher.

**Anschriften** („Adresstyp“, bisher „Zweck“): Geschäftlich (WORK), Privat (HOME), Rechnungsadresse, Lieferadresse, Sonstige Adresse. Die Hauptanschrift wird unabhängig vom Typ über „Bevorzugt“ (PREF) festgelegt; die optionale Bezeichnung (`X-CALIGHT-LABEL`) bleibt.

- vCard 4.0: Rechnungs-/Lieferadresse als `TYPE=billing` / `TYPE=delivery` (RFC 9554).
- vCard 3.0: diese Typen existieren dort nicht; Calight speichert sie als `X-CALIGHT-PURPOSE=billing|delivery`, fremde Clients sehen eine untypisierte Anschrift.
- Lesereihenfolge: `X-CALIGHT-PURPOSE` (Altwert `invoice` = Rechnungsadresse, `site` = Baustelle), dann TYPE (billing, delivery, work, home), sonst Sonstige.
- Eine Geschäftsanschrift gilt nie automatisch als Rechnungsadresse. Früher wurde eine Hauptanschrift ohne Calight-Parameter als Rechnungsadresse gelesen; das entfällt.
- Migrierte Kundenanschriften behalten `X-CALIGHT-PURPOSE=invoice` und erscheinen als Rechnungsadresse.
- Baustellen (`site`) bleiben lesbar und bearbeitbar; der Typ wird nur in bestehenden Zeilen angeboten, nicht bei Neuanlage.
- Neue Anschriften erhalten keinen festen TYPE mehr (bisher immer WORK), sondern den gewählten Adresstyp (Vorgabe Geschäftlich).
- Lieferantenanschriften aus dem alten Stammdatenpfad werden als Geschäftlich, nicht als Rechnungsadresse geschrieben.

**Vorschlag in Vorgängen** (`BusinessPartnerInfo::chooseAddress`): Angebote bevorzugen eine Rechnungsadresse, Bestellungen eine Geschäftsanschrift, sonst die Hauptanschrift, sonst die erste. Eine manuell gewählte Anschrift (Schlüssel) hat Vorrang. Abgegebene Angebote (Archiv-PDF) und ausgelöste Bestellungen (`supplier_snapshot`) bleiben unverändert.

Hinweis: Ein Entwurf ohne gespeicherte Anschriftenwahl kann nach dem Update eine andere Anschrift vorschlagen, wenn der Kontakt neben einer untypisierten Hauptanschrift eine als Rechnungsadresse markierte Nebenanschrift hat.

Tests: `VCardDocumentTest` (Typen, kombinierte TYPE-Werte, Byte-Stabilität), `AddressSelectionTest`, `ContactPickerTest`.

## 29. Umsetzungsstand Phase 4.5 (technische Konsolidierung)

**Entfernt:** Kundenseiten (`templates/customers/*`), Kunden-Schreib-APIs (`POST/PUT /api/customers…`, `/copy`, `/archive` → 410), `GET /api/customers` (404), Lieferanten-Schreibrouten der Stammdaten und die Lieferanten-Schnellanlage der Bestellungen (→ 410), die verlustbehafteten Pflegewege `BusinessRoleService::create/updateCustomer`, `create/update/upsertSupplier`, Ansprechpartnerabgleich, Kundenfunktionen in `ObjectService`/`-Repository`, `ContactBookAccess::legacyPartner`, Lieferantenimport (422), Rechte `customers.*` (Routen verlangen `contacts.*`; office/admin hatten beide, keine Rechteänderung).

**Weiterleitungen:** `/customers` → `/contacts?role=customer`; `/customers/{id}` und `/edit` → Kontakt (ohne Buchrecht 404). Bestehende Dokumentlinks bleiben gültig.

**Vereinheitlicht:** Aktivität einer Rolle zentral über `BusinessPartnerInfo::activeRole` (Rolle aktiv, nicht beendet, Kontakt nicht archiviert) in Tagesberichten, Rapporten, Aufträgen, Objekten, Bestellungen und Auswahl. Auswahl und Anlage nutzen dasselbe Standardbuch (`ContactService::newContactBookId`) und dieselbe Schreibprüfung inklusive CardDAV-Sperre. Faxnummern zählen nicht mehr als Telefon/Mobil. Schnellanlage von Vorgängen ist auch an einem Ansprechpartner möglich, wenn genau eine aktive Organisation mit passender Rolle eindeutig ist. Rechnungs- und Bestell-E-Mail bleiben lokale Rollenfelder; kein Modul versendet E-Mails.

**Bewusst erhalten (Altstrukturen):**
- Altspalten in `customers`/`suppliers` und ihre Schutz-Trigger: Nachweis der Übernahme (bewusst erhalten, `docs/migrations.md` Abschnitt 8). Die leeren Tabellen `customer_contacts`/`customer_addresses` und `objects.contact_id` hat `0002_cleanup` entfernt.
- ~~`ContactMigrationService` und `contacts:backup|migrate|status`~~: mit der Konsolidierung der Migrationen vor 1.0.0 entfallen (`docs/migrations.md`); `LegacyContactMapping` dient nur noch Testdaten.
- `customers.customer_type` wird geschrieben (`NOT NULL`), aber nicht mehr gelesen; maßgeblich ist `contacts.kind`.
- Lieferantenexport (nur API) und `supplierId` in Artikeln.
- Historische Schnappschüsse in Vorgängen bleiben unverändert.
- Technische Bezeichner (`customers`, `customer_id`, Routen `/customers` als Weiterleitung).

## 30. Objektbezogene Ansprechpartner (Migration 0063, Abschluss Kapitel 4)

**Modell.** `object_contacts` (id, object_id → objects CASCADE, contact_id → contacts RESTRICT, role, role_label, note, is_primary, sort_order). Feste Rollen: Eigentümer, Betreiber, Bauherr, Bauleitung, Projektleitung, Technische Leitung, Technischer Ansprechpartner, Hausverwaltung, Hausmeister, Facility Management, Fachplaner, Elektroplaner, Elektroinstallateur, Ansprechpartner vor Ort, Sonstige sowie `custom` mit freier Bezeichnung. Eindeutig je (Objekt, Kontakt, Rolle, Bezeichnung ohne Groß-/Kleinschreibung); höchstens ein Hauptansprechpartner je Objekt (Teilindex). Ein Kontakt kann mehreren Objekten und je Objekt mehreren Rollen zugeordnet sein; mehrere Kontakte dürfen dieselbe Rolle haben. Keine Kopie von Kontaktdaten; Kommunikationsdaten werden aus der aktuellen vCard gelesen. Die Zuordnung ist lokal und nie Teil der vCard.

**Bearbeiten.** Bereich „Ansprechpartner“ in der Objektbearbeitung (neue Objekte öffnen nach dem Anlegen direkt dort). Suche über die zentrale Kontaktsuche (`CalightPartnerPicker.contactSearch`, `/api/contacts/search`): alle aktiven Kontakte lesbarer Bücher, unabhängig von Geschäftsrollen. Rolle, eigene Bezeichnung, Bemerkung und Stern für den Hauptansprechpartner je Zeile; gespeichert gemeinsam mit dem Objekt, Abbrechen verwirft. Speichern prüft serverseitig jede ID; Stammdaten und Zuordnungen werden in einer Transaktion gespeichert. Zwischenzeitliche Änderungen erkennt seit Migration `0064` eine Versionsnummer atomar (`UPDATE … WHERE version = erwartet`, siehe Abschnitt 32); vorher wurde der sekundengenaue Zeitstempel `updatedAt` verglichen.

**Anzeige.** Objektdetail: Hauptansprechpartner zuerst, Rolle, Organisation, Telefon/E-Mail als direkte Links, Bemerkung, Link zum Kontakt nur mit Buchleserecht. Kontaktdetail (Reiter „Rollen & Beziehungen“): Bereich „Objekte“ mit Nummer, Bezeichnung, Ort und Rollen (nur mit `objects.read`).

**Vorgänge.** Aufträge zeigen „Ansprechpartner am Objekt“ als eigene Gruppe (Büro und mobile Auftragsansicht, ohne archivierte Kontakte) und bieten Personen daraus bei der Auswahl der Auftragsansprechpartner in einer eigenen Gruppe an; ihre Funktion erscheint als „Rolle (Objekt)“. Organisationen sind keine Auftragsansprechpartner (bestehende Regel). Angebote und Rapporte behalten bewusst den kaufmännischen Ansprechpartner des Kunden (erscheint in Dokumenten und PDFs); Objektansprechpartner werden dort nicht angeboten, damit Objekt- und kaufmännische Rolle getrennt bleiben. Keine Person wird dadurch Kunde, Auftraggeber oder Rechnungsempfänger; bestehende Zuordnungen und Archive bleiben unverändert.

**Rechte und Lebenszyklus.** Schreiben mit `objects.write`; neue Zuordnung zusätzlich `contacts.read` und Leserecht im Kontaktbuch, nur aktive Kontakte. Archivierte und extern fehlende Kontakte bleiben in bestehenden Zuordnungen (gekennzeichnet). Monteure haben keinen Objekt- oder Kontaktzugriff, sehen aber in sichtbaren Aufträgen Name, Rolle, Bemerkung und geschäftliche Kommunikationsdaten. Eine Objektzuordnung zählt als Verwendung (`references()['objects']`): kein Löschen, CardDAV-Löschung führt zu `source_missing`. Entfernen einer Zuordnung ändert den Kontakt nicht. Datenbereinigung: Bereich „Objekte“; Kontaktbereinigung entfernt die Zuordnungen mit.

## 31. Abschlussreview Kapitel 4 (Kontaktintegration)

Systemübergreifend geprüft (statisch, gegen Code, Migrationen und Tests): Kontakte/Bücher, Objekte, Angebote, Aufträge, Aufmaße, Zeiterfassung, Tagesberichte, Rapporte, Bestellungen, Artikelstamm, Dokumente, PDF, Stammdaten-Import/-Export, Rechte, Module, mobile Ansichten, Konsole, Bereinigung, CardDAV.

Korrigiert:
- **Dokumente an Kontakten** prüfen zusätzlich das Leserecht im Kontaktbuch (vorher genügte `contacts.read`; Titel, Dateiname und Kontaktname vertraulicher Bücher waren in der Dokumentenübersicht sichtbar).
- **Artwechsel Person → Organisation** wird auch verhindert, wenn die Person Ansprechpartner in Vorgängen ist (lokaler Editor und CardDAV-Abgleich; vorher nur bei Rollen/Beziehungen).
- **Ungenutzter Endpunkt** `GET /api/customer-projects` (lud alle Objekte) entfernt; die Objektbearbeitung erhält ihre Daten serverseitig.
- Veraltete Verweise auf „Phase 5“ für die Konsolidierung vereinheitlicht.

Bewusst unverändert (Begründung): Geschäftspartnerinformation in Vorgängen bleibt buchunabhängig (Abschnitt 7.3); Dokumentlinks auf `/customers/{id}` funktionieren über die Weiterleitung; Kommunikationsdaten in Vorgängen und Objekten zeigen den bevorzugten Wert der vCard (wie bisher bei Auftragsansprechpartnern), auch wenn er privat typisiert ist.

## 32. Abschließende Optimierungen Objekte und Kontaktintegration (Migration 0064)

**Objektdetail.** Kompakter Kopf mit Objektnummer, Bezeichnung, Status- und Objekttyp-Badge (keine doppelte Typangabe, keine Vorgangszähler), „Bearbeiten“ oben rechts. Objektadresse mit Kartenlink (OpenStreetMap-Suche, neuer Tab) und Kopierknopf. Beschreibungen erscheinen vollständig; lange Texte (auch übernommene Migrationstexte) sind einklappbar, nie gekürzt gespeichert. Abschnitte einheitlich „Ansprechpartner (n)“, „Angebote (n)“, „Aufträge (n)“, „Dokumente (n)“ mit 16 px Abstand. Dokumente zeigen nur weitere Zuordnungen (nicht das aktuelle Objekt). „Regieauftrag anlegen“ mit `orders.write` bei aktiven Objekten: Objekt vorbelegt, Kunde wird bewusst gewählt.

**Ansprechpartner (Lesesicht).** Je Kontakt eine kompakte Karte (Foto nur mit Buchleserecht, sonst Initialen), Name und Organisation, alle Objektrollen als Badges zusammengefasst, Hauptansprechpartner zuerst und farblich hervorgehoben, Telefon/E-Mail mit Symbol, direktem Link und Kopierknopf (gemeinsamer Handler `[data-copy]` in `calight.js`), Bemerkungen. Mobil einspaltig mit großen Tippflächen.

**Objekteditor.** Pflichtstern am Label, Objektnummer/Bezeichnung und Status/Objekttyp je in einer Zeile, Beschreibung volle Breite, Adresse gruppiert (Straße/Hausnummer, PLZ/Ort/Land), Aktionsleiste unten fixiert wie im Kontakteditor (`.contact-form-actions`). Rollen alphabetisch, „Sonstige“ und „Eigene Bezeichnung“ am Ende (`ProjectContacts::sortedRoleLabels()`).

**Kommunikationsdaten für Monteure.** Benutzer ohne `contacts.read` (Monteure) erhalten in Auftragsdetail (`OrderService::readableDetail`, auch API) und mobilem Ausführungskontext (`OrderRepository::executionContext`) nur `VCardDocument::businessCommunication()`: Mobil geschäftlich vor Mobil ohne Bereich, Telefon geschäftlich vor nicht typisiert, E-Mail geschäftlich vor nicht typisiert. Ausdrücklich private Werte (TYPE=HOME, auch kombiniert) werden nie geliefert, auch wenn bevorzugt; Fax ist nie Anrufziel. Büro und Administration sehen unverändert die bevorzugten Werte.

**Änderungserkennung.** `objects.version` (Migration `0064`, additiv, Startwert 1) wird beim Speichern im selben `UPDATE` geprüft und erhöht; Stammdaten und Ansprechpartner liegen in derselben Transaktion. Bei Konflikt wird nichts gespeichert (HTTP 422 mit verständlichem Hinweis); die Eingaben bleiben im Editor erhalten.

**Einzahl/Mehrzahl.** Zählangaben nutzen `$countLabel()` (Templates) bzw. `Calight.format.count()` (JavaScript), z. B. „1 Auftrag“, „1 Zuordnung“, „1 Position“.

## 33. Empfängerwechsel bei Angebotsentwürfen (UI/UX-Überarbeitung)

Reguläre Angebotsentwürfe ohne Revision (`revision_number = 0`, kein Nachtrag) können den Kunden über die zentrale Kontaktauswahl wechseln (`PUT /api/offers/{id}/partner` mit `customerId`, `OfferService::changeCustomer`). Der neue Kunde muss eine aktive Kundenrolle haben; Ansprechpartner und Anschrift werden gegen ihn geprüft, ungültige Zuordnungen nie übernommen. Dokument (`customerId`) und Metadaten werden in einer Transaktion mit ETag-Prüfung umgestellt; Positionen und Kalkulation bleiben unverändert. Abgelehnt (409): ausgegebene Stände, Revisionen (Empfänger des ursprünglichen Angebots), Nachträge (Auftragskunde) und Entwürfe mit Bearbeitungssperre eines anderen Benutzers. Die Oberfläche verlangt einen gespeicherten Editorstand und lädt den Entwurf danach neu.

## 34. Kontakte in Vorgängen (UI-Überarbeitung, ohne Migration)

- **Ansprechpartner zuordnen:** Der Personendialog (`partner-picker.js`, `personDialog`) startet im Modus „Vorhandenen Kontakt verknüpfen“ (Suche über `/api/contacts/search?kind=individual`); „Neue Person anlegen“ ist der zweite Modus. Im Auftrag öffnet ein kleiner Kopfknopf das Zuordnungsformular; es gibt kein dauerhaft sichtbares Auswahlfeld mehr.
- **Kontaktkarte:** Ansprechpartner an Objekt und Auftrag (auch „Ansprechpartner am Objekt“) erscheinen einheitlich als Karte – PHP-Partial `templates/partials/contact-card.php`, gleiches Markup per `Calight.contactCard`. Der Name verlinkt nur mit `contacts.read` auf den Kontakt. Monteure erhalten weiterhin nur geschäftliche Kommunikationsdaten (Abschnitt 32).
- **Verlinkte Partnernamen:** Kunden- und Lieferantennamen in Auftrag, Angebot, Tagesbericht, Rapport, Aufmaß und Bestellung verlinken mit `contacts.read` (`Calight.partnerLink`). Ziel sind `/customers/{id}` bzw. `/suppliers/{id}`; beide leiten nach Prüfung des Buchrechts auf `/contacts/{id}` weiter (`/suppliers/{id}` nur GET). Ohne Buchrecht antwortet die Weiterleitung mit 404; der Link selbst wird nur nach Rolle, nicht nach Buch eingeblendet.
- **Kontaktdetail:** Die Reiter „Geschäftsrollen“ und „Beziehungen“ sind zu „Rollen & Beziehungen“ zusammengeführt (`#roles` führt dorthin); „Ansprechpartner“ und „Ansprechpartner bei“ stehen nebeneinander.
