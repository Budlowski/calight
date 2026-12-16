-- Phase 4.1: Kontaktgrundlage (docs/CONTACTS_CONCEPT.md, Abschnitte 4 und 10).
--
-- Rein additiv: neue Tabellen, neue NULL-Spalten an den Rollentabellen customers/suppliers und das
-- lokale Standardkontaktbuch. Keine Trigger auf Alttabellen und keine Datenübernahme – die
-- bisherige Programmversion bleibt mit diesem Stand lauffähig. Die Übernahme erledigt der
-- Konsolenbefehl `contacts:migrate`, die Umschaltung Migration 0057.
--
-- carddav_connections und die Prüfbedingungen von contact_books/contacts entstehen bereits hier,
-- weil sie später nur per Tabellenneubau änderbar wären. Genutzt werden sie erst vom Modul carddav.

CREATE TABLE carddav_connections (
    id TEXT PRIMARY KEY,
    name TEXT NOT NULL,
    base_url TEXT NOT NULL CHECK (base_url LIKE 'https://%' OR base_url LIKE 'http://%'),
    username TEXT NOT NULL DEFAULT '',
    secret_ciphertext TEXT,
    auth_scheme TEXT NOT NULL DEFAULT 'basic' CHECK (auth_scheme IN ('basic', 'digest', 'bearer')),
    tls_verify INTEGER NOT NULL DEFAULT 1 CHECK (tls_verify IN (0, 1)),
    ca_bundle_path TEXT,
    network_scope TEXT NOT NULL DEFAULT 'public' CHECK (network_scope IN ('public', 'private')),
    paused_at TEXT,
    resumed_at TEXT,
    health TEXT NOT NULL DEFAULT 'unknown' CHECK (health IN ('unknown', 'ok', 'error', 'unreachable', 'credentials_missing')),
    last_error TEXT NOT NULL DEFAULT '',
    created_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TABLE contact_books (
    id TEXT PRIMARY KEY,
    kind TEXT NOT NULL CHECK (kind IN ('local', 'carddav')),
    name TEXT NOT NULL COLLATE NOCASE UNIQUE CHECK (trim(name) <> ''),
    description TEXT NOT NULL DEFAULT '',
    connection_id TEXT,
    remote_url TEXT,
    vcard_version TEXT CHECK (vcard_version IS NULL OR vcard_version IN ('3.0', '4.0')),
    sync_token TEXT,
    ctag TEXT,
    sync_health TEXT NOT NULL DEFAULT 'unknown' CHECK (sync_health IN ('unknown', 'ok', 'error', 'unreachable')),
    paused_at TEXT,
    resumed_at TEXT,
    converted_at TEXT,
    sync_locked_until TEXT,
    last_sync_attempt_at TEXT,
    last_sync_success_at TEXT,
    last_error TEXT NOT NULL DEFAULT '',
    is_default INTEGER NOT NULL DEFAULT 0 CHECK (is_default IN (0, 1)),
    archived_at TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    -- Lokale Bücher haben keine Verbindung, CardDAV-Bücher immer eine Verbindung und Adressbuch-URL.
    CHECK ((kind = 'local' AND connection_id IS NULL AND remote_url IS NULL)
        OR (kind = 'carddav' AND connection_id IS NOT NULL AND remote_url IS NOT NULL)),
    -- Standardbuch ist immer ein nicht archiviertes lokales Buch.
    CHECK (is_default = 0 OR (kind = 'local' AND archived_at IS NULL)),
    UNIQUE (connection_id, remote_url),
    FOREIGN KEY (connection_id) REFERENCES carddav_connections(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX idx_contact_books_single_default ON contact_books(is_default) WHERE is_default = 1;

-- Globale Rechte je Rolle und Kontaktbuch (Administratoren haben implizit Vollzugriff).
-- Kaskade zulässig: reine Konfiguration des Buchs.
CREATE TABLE contact_book_permissions (
    book_id TEXT NOT NULL,
    role TEXT NOT NULL CHECK (role IN ('office', 'technician')),
    access TEXT NOT NULL CHECK (access IN ('read', 'write')),
    PRIMARY KEY (book_id, role),
    FOREIGN KEY (book_id) REFERENCES contact_books(id) ON DELETE CASCADE
);

-- Führend ist die vollständige Original-vCard. Alle übrigen Inhaltsspalten sind ein abgeleiteter,
-- bei jedem Schreiben neu berechneter Such- und Anzeigeindex.
CREATE TABLE contacts (
    id TEXT PRIMARY KEY,
    book_id TEXT NOT NULL,
    kind TEXT NOT NULL CHECK (kind IN ('individual', 'org')),
    vcard TEXT NOT NULL CHECK (length(CAST(vcard AS BLOB)) <= 10485760),
    vcard_sha256 TEXT NOT NULL CHECK (length(vcard_sha256) = 64),
    vcard_version TEXT NOT NULL CHECK (vcard_version IN ('3.0', '4.0')),
    uid TEXT NOT NULL CHECK (uid <> ''),
    display_name TEXT NOT NULL CHECK (trim(display_name) <> ''),
    sort_name TEXT NOT NULL,
    organization TEXT NOT NULL DEFAULT '',
    search_text TEXT NOT NULL DEFAULT '',
    primary_email TEXT NOT NULL DEFAULT '',
    primary_phone TEXT NOT NULL DEFAULT '',
    primary_postal_code TEXT NOT NULL DEFAULT '',
    primary_city TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'archived', 'source_missing')),
    source_missing_since TEXT,
    version INTEGER NOT NULL DEFAULT 1 CHECK (version >= 1),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    CHECK ((status = 'source_missing') = (source_missing_since IS NOT NULL)),
    UNIQUE (book_id, uid),
    FOREIGN KEY (book_id) REFERENCES contact_books(id) ON DELETE RESTRICT
);
CREATE INDEX idx_contacts_book_sort ON contacts(book_id, sort_name COLLATE NOCASE);
CREATE INDEX idx_contacts_status ON contacts(status);
CREATE INDEX idx_contacts_uid ON contacts(uid);

-- Kontakte mit Dokumentverknüpfung werden nie physisch gelöscht (polymorpher Verweis ohne
-- Fremdschlüssel); Ausnahme ist die Datenbereinigung.
CREATE TRIGGER contacts_keep_linked BEFORE DELETE ON contacts
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND EXISTS (SELECT 1 FROM attachment_links WHERE target_type = 'contact' AND target_id = OLD.id)
BEGIN SELECT RAISE(ABORT, 'calight_contact_referenced'); END;

-- „Person ist Ansprechpartner für“ eine Organisation oder eine Person (Privatkunde mit
-- Ansprechpartner ohne künstliche Organisation).
CREATE TABLE contact_relations (
    id TEXT PRIMARY KEY,
    person_contact_id TEXT NOT NULL,
    target_contact_id TEXT NOT NULL,
    function TEXT NOT NULL DEFAULT '',
    department TEXT NOT NULL DEFAULT '',
    is_primary INTEGER NOT NULL DEFAULT 0 CHECK (is_primary IN (0, 1)),
    sort_order INTEGER NOT NULL DEFAULT 0,
    ended_at TEXT,
    created_by_user_id TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    CHECK (person_contact_id <> target_contact_id),
    UNIQUE (person_contact_id, target_contact_id),
    FOREIGN KEY (person_contact_id) REFERENCES contacts(id) ON DELETE RESTRICT,
    FOREIGN KEY (target_contact_id) REFERENCES contacts(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
);
CREATE INDEX idx_contact_relations_target ON contact_relations(target_contact_id, sort_order);
CREATE UNIQUE INDEX idx_contact_relations_primary ON contact_relations(target_contact_id)
    WHERE is_primary = 1 AND ended_at IS NULL;

CREATE TRIGGER contact_relations_person_insert BEFORE INSERT ON contact_relations
WHEN (SELECT kind FROM contacts WHERE id = NEW.person_contact_id) IS NOT 'individual'
BEGIN SELECT RAISE(ABORT, 'calight_relation_person_required'); END;

CREATE TRIGGER contact_relations_person_update BEFORE UPDATE OF person_contact_id ON contact_relations
WHEN (SELECT kind FROM contacts WHERE id = NEW.person_contact_id) IS NOT 'individual'
BEGIN SELECT RAISE(ABORT, 'calight_relation_person_required'); END;

-- Ein Ansprechpartner bleibt eine Person, solange er in einer Beziehung als Ansprechpartner steht.
CREATE TRIGGER contacts_relation_person_kind BEFORE UPDATE OF kind ON contacts
WHEN NEW.kind <> 'individual' AND EXISTS (SELECT 1 FROM contact_relations WHERE person_contact_id = NEW.id)
BEGIN SELECT RAISE(ABORT, 'calight_relation_person_required'); END;

-- Protokoll ohne vollständige vCards (Datenminimierung). Einträge werden nie geändert.
CREATE TABLE contact_events (
    id TEXT PRIMARY KEY,
    contact_id TEXT,
    book_id TEXT,
    event_type TEXT NOT NULL CHECK (event_type IN (
        'created', 'updated', 'archived', 'restored', 'source_missing', 'source_restored', 'moved_book', 'merged',
        'deleted_remote', 'role_assigned', 'role_changed', 'role_ended', 'role_restored', 'relation_changed',
        'book_converted', 'migrated', 'needs_review'
    )),
    details_json TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(details_json)),
    user_id TEXT,
    created_at TEXT NOT NULL,
    CHECK (contact_id IS NOT NULL OR book_id IS NOT NULL),
    FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE RESTRICT,
    FOREIGN KEY (book_id) REFERENCES contact_books(id) ON DELETE RESTRICT,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
);
CREATE INDEX idx_contact_events_contact ON contact_events(contact_id, created_at);

CREATE TRIGGER contact_events_immutable BEFORE UPDATE ON contact_events
BEGIN SELECT RAISE(ABORT, 'calight_contact_event_immutable'); END;

-- Herkunft jedes übernommenen Kontakts und jeder übernommenen Beziehung (Abschnitt 10.4).
CREATE TABLE contact_migration_map (
    source_table TEXT NOT NULL CHECK (source_table IN ('customers', 'customer_contacts', 'suppliers')),
    source_id TEXT NOT NULL,
    source_sha256 TEXT NOT NULL CHECK (length(source_sha256) = 64),
    contact_id TEXT NOT NULL UNIQUE,
    relation_id TEXT,
    migrated_at TEXT NOT NULL,
    PRIMARY KEY (source_table, source_id),
    CHECK (relation_id IS NULL OR source_table = 'customer_contacts'),
    FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE RESTRICT,
    FOREIGN KEY (relation_id) REFERENCES contact_relations(id) ON DELETE RESTRICT
);

-- Laufprotokoll von contacts:migrate und der Umschaltung (Migration 0057). Nur Zahlen und IDs,
-- keine Kontaktinhalte. Nach Abschluss unveränderlich.
CREATE TABLE contact_migration_runs (
    run_no INTEGER PRIMARY KEY AUTOINCREMENT,
    id TEXT NOT NULL UNIQUE,
    stage TEXT NOT NULL CHECK (stage IN ('copy', 'verify', 'switch', 'discard')),
    status TEXT NOT NULL CHECK (status IN ('running', 'succeeded', 'failed')),
    started_at TEXT NOT NULL,
    finished_at TEXT,
    counts_json TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(counts_json)),
    report_json TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(report_json)),
    backup_path TEXT NOT NULL DEFAULT '',
    backup_sha256 TEXT NOT NULL DEFAULT '',
    legacy_fingerprint TEXT NOT NULL DEFAULT '',
    actor TEXT NOT NULL DEFAULT 'console',
    CHECK ((status = 'running') = (finished_at IS NULL))
);

CREATE TRIGGER contact_migration_runs_immutable BEFORE UPDATE ON contact_migration_runs
WHEN OLD.status <> 'running'
BEGIN SELECT RAISE(ABORT, 'calight_migration_run_immutable'); END;

CREATE TRIGGER contact_migration_runs_keep BEFORE DELETE ON contact_migration_runs
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_migration_run_immutable'); END;

-- Rollentabellen: Verweis auf den Kontakt (wird erst bei der Umschaltung gesetzt) und Rollenende.
ALTER TABLE customers ADD COLUMN contact_id TEXT REFERENCES contacts(id) ON DELETE RESTRICT;
ALTER TABLE customers ADD COLUMN role_ended_at TEXT;
CREATE UNIQUE INDEX idx_customers_contact ON customers(contact_id) WHERE contact_id IS NOT NULL;

ALTER TABLE suppliers ADD COLUMN contact_id TEXT REFERENCES contacts(id) ON DELETE RESTRICT;
ALTER TABLE suppliers ADD COLUMN role_ended_at TEXT;
-- Bestell-Empfängerzusatz (bisheriger Freitext suppliers.contact, Entscheidung E9).
ALTER TABLE suppliers ADD COLUMN order_recipient TEXT NOT NULL DEFAULT '';
CREATE UNIQUE INDEX idx_suppliers_contact ON suppliers(contact_id) WHERE contact_id IS NOT NULL;

-- Lokales Standardkontaktbuch „Calight“. Büro darf lesen und schreiben; Monteure erhalten keinen
-- Zugriff auf die Kontaktverwaltung (ihre Sicht in Vorgängen ist Geschäftspartnerinformation).
INSERT INTO contact_books (id, kind, name, description, is_default, created_at, updated_at)
VALUES (
    lower(hex(randomblob(4))) || '-' || lower(hex(randomblob(2))) || '-4' || substr(lower(hex(randomblob(2))), 2) || '-'
        || substr('89ab', 1 + (abs(random()) % 4), 1) || substr(lower(hex(randomblob(2))), 2) || '-' || lower(hex(randomblob(6))),
    'local', 'Calight', 'Lokales Standardkontaktbuch', 1,
    strftime('%Y-%m-%dT%H:%M:%SZ', 'now'), strftime('%Y-%m-%dT%H:%M:%SZ', 'now')
);
INSERT INTO contact_book_permissions (book_id, role, access)
SELECT id, 'office', 'write' FROM contact_books WHERE is_default = 1;
