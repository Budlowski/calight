-- calight:foreign-keys-off
--
-- 0002_cleanup: Bereinigung der Altstrukturen nach der Grundmigration (Release-Audit Abschnitt 21,
-- docs/migrations.md). Keine fachliche Änderung; alle Daten, IDs, Fremdschlüssel, Trigger und
-- übrigen Indizes bleiben erhalten.
--
-- 1. Eingefrorene Alttabellen customer_contacts und customer_addresses (seit 4.1 in den Kontakten
--    geführt) samt Index und Schreibschutz-Triggern entfernen.
-- 2. objects.contact_id entfernen (Verweis auf customer_contacts, seit Phase 4.5 per Trigger immer NULL).
-- 3. daily_reports.labor_assigned_at / labor_assigned_by_user_id entfernen (nie verwendet).
-- 4. offers.latest_revision entfernen (nie beschrieben; Revisionen über revision_number/revision_root_id).
-- 5. Drei redundante Indizes entfernen (jeweils durch einen UNIQUE-Index mit derselben führenden Spalte
--    abgedeckt).
-- 6. Nummernkreis „Objekte“: Standardpräfix OB statt PR – nur für einen nachweislich unberührten
--    Nummernkreis (kein Objekt, keine Änderung, keine Historie). Bestehende Nummernkreise, Präfixe und
--    Objektnummern bleiben unverändert.
--
-- Bewusst erhalten (siehe docs/migrations.md): contact_migration_runs und contact_migration_map
-- (historischer Nachweis der Kontaktübernahme), die eingefrorenen Altspalten in customers/suppliers,
-- order_billing_history.source_status_history_id und alle Kennzeichnungen des Altbestands.
--
-- Sicherheit: Die Migration setzt keine leeren Tabellen voraus. Enthält eine zu entfernende Struktur
-- Daten, bricht sie mit „CHECK constraint failed: calight_0002_…“ ab; der Migrator verwirft dann die
-- gesamte Transaktion (keine Teiländerung). Tabellenumbau nach dem SQLite-Verfahren (neu anlegen,
-- kopieren, alte Tabelle löschen, umbenennen) ohne Fremdschlüsselprüfung; der Migrator prüft vor dem
-- Abschluss foreign_key_check.

CREATE TEMP TABLE calight_0002_guard (
    customer_contacts INTEGER CONSTRAINT calight_0002_customer_contacts_not_empty CHECK (customer_contacts = 0),
    customer_addresses INTEGER CONSTRAINT calight_0002_customer_addresses_not_empty CHECK (customer_addresses = 0),
    object_contacts INTEGER CONSTRAINT calight_0002_objects_contact_id_in_use CHECK (object_contacts = 0),
    labor_assigned INTEGER CONSTRAINT calight_0002_daily_reports_labor_assigned_in_use CHECK (labor_assigned = 0),
    latest_revision INTEGER CONSTRAINT calight_0002_offers_latest_revision_in_use CHECK (latest_revision = 0),
    copied INTEGER CONSTRAINT calight_0002_copy_incomplete CHECK (copied = 1)
);

INSERT INTO calight_0002_guard (customer_contacts, customer_addresses, object_contacts, labor_assigned, latest_revision)
SELECT (SELECT COUNT(*) FROM customer_contacts),
       (SELECT COUNT(*) FROM customer_addresses),
       (SELECT COUNT(*) FROM objects WHERE contact_id IS NOT NULL),
       (SELECT COUNT(*) FROM daily_reports WHERE labor_assigned_at IS NOT NULL OR labor_assigned_by_user_id IS NOT NULL),
       (SELECT COUNT(*) FROM offers WHERE latest_revision <> 0);

-- 1. Alttabellen (Index und Trigger werden mit der Tabelle entfernt).
DROP TABLE customer_contacts;
DROP TABLE customer_addresses;

-- 2. objects ohne contact_id.

CREATE TABLE objects_0002 (
    id TEXT PRIMARY KEY,
    object_number TEXT COLLATE NOCASE UNIQUE,
    name TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    customer_id TEXT,
    customer_name TEXT NOT NULL DEFAULT '',
    site_street TEXT NOT NULL DEFAULT '',
    site_house_number TEXT NOT NULL DEFAULT '',
    site_postal_code TEXT NOT NULL DEFAULT '',
    site_city TEXT NOT NULL DEFAULT '',
    site_country TEXT NOT NULL DEFAULT 'Deutschland',
    site_address TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'active', 'completed', 'archived')),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL, object_type TEXT
    CHECK (object_type IS NULL OR object_type IN ('building', 'site', 'facility', 'project', 'other')), version INTEGER NOT NULL DEFAULT 1,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT
);

INSERT INTO objects_0002 (id, object_number, name, description, customer_id, customer_name, site_street, site_house_number, site_postal_code, site_city, site_country, site_address, status, created_at, updated_at, object_type, version)
SELECT id, object_number, name, description, customer_id, customer_name, site_street, site_house_number, site_postal_code, site_city, site_country, site_address, status, created_at, updated_at, object_type, version FROM objects;

INSERT INTO calight_0002_guard (copied) SELECT (SELECT COUNT(*) FROM objects_0002) = (SELECT COUNT(*) FROM objects);

DROP TABLE objects;
ALTER TABLE objects_0002 RENAME TO objects;

CREATE INDEX idx_objects_updated ON objects(updated_at DESC);

CREATE INDEX idx_objects_status_name ON objects(status, name COLLATE NOCASE);

CREATE TRIGGER objects_model_insert
BEFORE INSERT ON objects
WHEN NEW.customer_id IS NOT NULL OR NEW.customer_name <> ''
    OR NEW.status NOT IN ('active', 'archived')
BEGIN
    SELECT RAISE(ABORT, 'calight_object_model');
END;

CREATE TRIGGER objects_model_update
BEFORE UPDATE OF customer_id, customer_name, status ON objects
WHEN NEW.customer_id IS NOT NULL OR NEW.customer_name <> ''
    OR NEW.status NOT IN ('active', 'archived')
BEGIN
    SELECT RAISE(ABORT, 'calight_object_model');
END;
-- 3. daily_reports ohne labor_assigned_*.

CREATE TABLE daily_reports_0002 (
    id TEXT PRIMARY KEY,
    customer_id TEXT,
    object_id TEXT,
    order_id TEXT,
    order_assigned_at TEXT,
    order_assigned_by_user_id TEXT,
    labor_counts_for_order INTEGER NOT NULL DEFAULT 0 CHECK (labor_counts_for_order IN (0, 1)),
    report_date TEXT NOT NULL,
    title TEXT NOT NULL DEFAULT '',
    activities TEXT NOT NULL,
    notes TEXT NOT NULL DEFAULT '',
    created_by_user_id TEXT NOT NULL,
    version INTEGER NOT NULL DEFAULT 1 CHECK (version > 0),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    cost_center_id TEXT REFERENCES cost_centers(id) ON DELETE RESTRICT
    CHECK (cost_center_id IS NULL OR order_id IS NULL), status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'submitted', 'approved', 'reopened', 'cancelled')), submitted_once INTEGER NOT NULL DEFAULT 0 CHECK (submitted_once IN (0, 1)),
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
    FOREIGN KEY (object_id) REFERENCES "objects"(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_assigned_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK (order_id IS NOT NULL OR labor_counts_for_order = 0),
    CHECK ((order_assigned_at IS NULL) = (order_assigned_by_user_id IS NULL))
);

INSERT INTO daily_reports_0002 (id, customer_id, object_id, order_id, order_assigned_at, order_assigned_by_user_id, labor_counts_for_order, report_date, title, activities, notes, created_by_user_id, version, created_at, updated_at, cost_center_id, status, submitted_once)
SELECT id, customer_id, object_id, order_id, order_assigned_at, order_assigned_by_user_id, labor_counts_for_order, report_date, title, activities, notes, created_by_user_id, version, created_at, updated_at, cost_center_id, status, submitted_once FROM daily_reports;

INSERT INTO calight_0002_guard (copied) SELECT (SELECT COUNT(*) FROM daily_reports_0002) = (SELECT COUNT(*) FROM daily_reports);

-- Trigger anderer Tabellen, die auf daily_reports verweisen, vor dem Umbenennen entfernen und danach unverändert neu anlegen.
DROP TRIGGER daily_report_entries_lock_insert;
DROP TRIGGER daily_report_entries_lock_update;
DROP TRIGGER daily_report_entries_lock_delete;

DROP TABLE daily_reports;
ALTER TABLE daily_reports_0002 RENAME TO daily_reports;

CREATE INDEX idx_daily_reports_cost_center ON daily_reports(cost_center_id, report_date DESC);

CREATE INDEX idx_daily_reports_customer ON daily_reports(customer_id, report_date DESC);

CREATE INDEX idx_daily_reports_date ON daily_reports(report_date DESC);

CREATE INDEX idx_daily_reports_order_date ON daily_reports(order_id, report_date DESC, created_at DESC);

CREATE INDEX idx_daily_reports_updated ON daily_reports(updated_at DESC);

CREATE INDEX idx_daily_reports_status ON daily_reports(status, report_date DESC);

CREATE INDEX idx_daily_reports_object ON daily_reports(object_id, report_date DESC);

CREATE TRIGGER daily_reports_target_lock BEFORE UPDATE OF order_id, cost_center_id ON daily_reports
WHEN OLD.status IN ('submitted', 'approved', 'cancelled')
    AND (NEW.order_id IS NOT OLD.order_id OR NEW.cost_center_id IS NOT OLD.cost_center_id)
BEGIN SELECT RAISE(ABORT, 'calight_report_locked'); END;

CREATE TRIGGER daily_reports_no_delete BEFORE DELETE ON daily_reports
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (OLD.submitted_once = 1 OR OLD.status <> 'draft')
BEGIN SELECT RAISE(ABORT, 'calight_report_locked'); END;

CREATE TRIGGER daily_reports_billing_closed_insert BEFORE INSERT ON daily_reports
WHEN NEW.order_id IS NOT NULL
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER daily_reports_billing_closed_assign BEFORE UPDATE OF order_id ON daily_reports
WHEN NEW.order_id IS NOT NULL AND NEW.order_id IS NOT OLD.order_id
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER daily_reports_billing_closed_submit BEFORE UPDATE OF status ON daily_reports
WHEN NEW.status = 'submitted' AND OLD.status IS NOT 'submitted' AND NEW.order_id IS NOT NULL
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER daily_report_entries_lock_insert BEFORE INSERT ON daily_report_time_entries
WHEN (SELECT status FROM daily_reports WHERE id = NEW.report_id) IN ('submitted', 'approved', 'cancelled')
BEGIN SELECT RAISE(ABORT, 'calight_report_locked'); END;

CREATE TRIGGER daily_report_entries_lock_update BEFORE UPDATE ON daily_report_time_entries
WHEN (SELECT status FROM daily_reports WHERE id = OLD.report_id) IN ('submitted', 'approved', 'cancelled')
BEGIN SELECT RAISE(ABORT, 'calight_report_locked'); END;

CREATE TRIGGER daily_report_entries_lock_delete BEFORE DELETE ON daily_report_time_entries
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND (SELECT status FROM daily_reports WHERE id = OLD.report_id) IN ('submitted', 'approved', 'cancelled')
BEGIN SELECT RAISE(ABORT, 'calight_report_locked'); END;
-- 4. offers.latest_revision.
ALTER TABLE offers DROP COLUMN latest_revision;

-- 5. Redundante Indizes.
DROP INDEX idx_service_components_template;      -- abgedeckt durch UNIQUE (service_template_id, sort_order)
DROP INDEX idx_purchase_order_documents_order;   -- abgedeckt durch UNIQUE (purchase_order_id, kind, revision)
DROP INDEX idx_contact_remote_book;              -- abgedeckt durch UNIQUE (book_id, href)

-- 6. Standardpräfix für Objekte (nur unberührter Startwert der Grundmigration).
UPDATE number_ranges SET prefix = 'OB'
WHERE code = 'object' AND prefix = 'PR' AND next_counter = 1 AND counter_period IS NULL AND updated_at = created_at
  AND NOT EXISTS (SELECT 1 FROM number_range_history h WHERE h.number_range_id = number_ranges.id)
  AND NOT EXISTS (SELECT 1 FROM objects);

DROP TABLE temp.calight_0002_guard;
