-- Vor 1.0.0: durchgängige Bezeichnung „Objekte“ statt „Projekte“ im Datenmodell.
--
-- Seit 0055 sind Projekte fachlich kundenunabhängige Objekte; technisch hießen sie weiter „projects“.
-- Diese Migration benennt Tabellen, Spalten, Indizes, Trigger und interne Schlüssel um. Alle Zeilen,
-- Beziehungen, Nummern und Zählerstände bleiben unverändert erhalten; es wird nichts gelöscht.
--
-- calight:foreign-keys-off
-- Nur für den Neuaufbau von attachment_links (CHECK auf target_type). Der Migrator prüft danach
-- PRAGMA foreign_key_check und verwirft die gesamte Migration bei jeder Verletzung.
--
-- ALTER TABLE … RENAME passt Fremdschlüssel, CHECK-Bedingungen, Indizes und Trigger-Rümpfe anderer
-- Tabellen automatisch an. Indizes und Trigger werden zusätzlich unter neuem Namen und mit
-- unveränderter Wirkung neu angelegt.
--
-- Nicht umbenannt (fachlich gemeint): Objekttyp 'project' („Projekt / Bauvorhaben“) und die
-- Ansprechpartnerrolle 'project_management' („Projektleitung“).
-- Nicht verändert (historisch): Protokolle mit eingefrorenem Inhalt, etwa order_deletions.snapshot_json,
-- number_range_history und system_purge_*; sie beschreiben den Zustand zum damaligen Zeitpunkt.

-- 1. Tabellen und Spalten
ALTER TABLE projects RENAME TO objects;
ALTER TABLE objects RENAME COLUMN project_number TO object_number;

ALTER TABLE project_contacts RENAME TO object_contacts;
ALTER TABLE object_contacts RENAME COLUMN project_id TO object_id;

ALTER TABLE project_legacy_customers RENAME TO object_legacy_customers;
ALTER TABLE object_legacy_customers RENAME COLUMN project_id TO object_id;

ALTER TABLE order_project_history RENAME TO order_object_history;
ALTER TABLE order_object_history RENAME COLUMN previous_project_id TO previous_object_id;
ALTER TABLE order_object_history RENAME COLUMN new_project_id TO new_object_id;

ALTER TABLE orders RENAME COLUMN project_id TO object_id;
ALTER TABLE offers RENAME COLUMN project_id TO object_id;
ALTER TABLE work_reports RENAME COLUMN project_id TO object_id;
ALTER TABLE daily_reports RENAME COLUMN project_id TO object_id;

-- 2. Indizes unter neuem Namen (gleiche Spalten, gleiche Eindeutigkeit)
DROP INDEX idx_projects_updated;
CREATE INDEX idx_objects_updated ON objects(updated_at DESC);
DROP INDEX idx_projects_status_name;
CREATE INDEX idx_objects_status_name ON objects(status, name COLLATE NOCASE);
DROP INDEX idx_project_contacts_unique;
CREATE UNIQUE INDEX idx_object_contacts_unique ON object_contacts(object_id, contact_id, role, lower(role_label));
DROP INDEX idx_project_contacts_primary;
CREATE UNIQUE INDEX idx_object_contacts_primary ON object_contacts(object_id) WHERE is_primary = 1;
DROP INDEX idx_project_contacts_contact;
CREATE INDEX idx_object_contacts_contact ON object_contacts(contact_id);
DROP INDEX idx_order_project_history_order;
CREATE INDEX idx_order_object_history_order ON order_object_history(order_id, changed_at DESC);
DROP INDEX idx_orders_project;
CREATE INDEX idx_orders_object ON orders(object_id);
DROP INDEX idx_offers_project;
CREATE INDEX idx_offers_object ON offers(object_id);
DROP INDEX idx_work_reports_project;
CREATE INDEX idx_work_reports_object ON work_reports(object_id, work_date DESC);
DROP INDEX idx_daily_reports_project;
CREATE INDEX idx_daily_reports_object ON daily_reports(object_id, report_date DESC);

-- 3. Schutztrigger unter neuem Namen (Bedingungen und Fehlermeldungen unverändert)
DROP TRIGGER projects_object_model_insert;
CREATE TRIGGER objects_model_insert
BEFORE INSERT ON objects
WHEN NEW.customer_id IS NOT NULL OR NEW.contact_id IS NOT NULL OR NEW.customer_name <> ''
    OR NEW.status NOT IN ('active', 'archived')
BEGIN
    SELECT RAISE(ABORT, 'calight_object_model');
END;
DROP TRIGGER projects_object_model_update;
CREATE TRIGGER objects_model_update
BEFORE UPDATE OF customer_id, contact_id, customer_name, status ON objects
WHEN NEW.customer_id IS NOT NULL OR NEW.contact_id IS NOT NULL OR NEW.customer_name <> ''
    OR NEW.status NOT IN ('active', 'archived')
BEGIN
    SELECT RAISE(ABORT, 'calight_object_model');
END;
DROP TRIGGER project_legacy_customers_immutable;
CREATE TRIGGER object_legacy_customers_immutable
BEFORE UPDATE ON object_legacy_customers
BEGIN
    SELECT RAISE(ABORT, 'calight_object_legacy_immutable');
END;
DROP TRIGGER project_legacy_customers_no_delete;
CREATE TRIGGER object_legacy_customers_no_delete
BEFORE DELETE ON object_legacy_customers
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN
    SELECT RAISE(ABORT, 'calight_object_legacy_immutable');
END;

-- 4. Dokumentzuordnungen: Zieltyp 'project' → 'object' (CHECK erfordert Neuaufbau)
DROP TRIGGER contacts_keep_linked;
CREATE TABLE attachment_links_rebuilt (
    attachment_id TEXT NOT NULL,
    target_type TEXT NOT NULL CHECK (target_type IN ('customer', 'contact', 'object', 'offer', 'order')),
    target_id TEXT NOT NULL,
    created_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    PRIMARY KEY (attachment_id, target_type, target_id),
    FOREIGN KEY (attachment_id) REFERENCES attachments(id) ON DELETE CASCADE,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
);
INSERT INTO attachment_links_rebuilt (attachment_id, target_type, target_id, created_by_user_id, created_at)
    SELECT attachment_id, CASE target_type WHEN 'project' THEN 'object' ELSE target_type END, target_id, created_by_user_id, created_at
    FROM attachment_links;
DROP TABLE attachment_links;
ALTER TABLE attachment_links_rebuilt RENAME TO attachment_links;
CREATE INDEX idx_attachment_links_target ON attachment_links(target_type, target_id);
CREATE TRIGGER contacts_keep_linked BEFORE DELETE ON contacts
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND EXISTS (SELECT 1 FROM attachment_links WHERE target_type = 'contact' AND target_id = OLD.id)
BEGIN SELECT RAISE(ABORT, 'calight_contact_referenced'); END;

-- 5. Interne Schlüssel: Nummernkreis und Nummernvergabe (Präfix, Format und Zählerstand unverändert)
UPDATE number_ranges SET code = 'object' WHERE code = 'project';
UPDATE assigned_numbers SET entity_type = 'object' WHERE entity_type = 'project';

-- 6. Gespeicherte Dokumenteinstellung „Beleg- und Objektangaben anzeigen“: Schlüssel showProjectInfo → showObjectInfo
--    (Wert unverändert, auch der JSON-Typ true/false).
UPDATE document_settings
SET settings_json = json_remove(json_set(settings_json, '$.showObjectInfo',
        CASE json_type(settings_json, '$.showProjectInfo') WHEN 'true' THEN json('true') WHEN 'false' THEN json('false')
            ELSE json_extract(settings_json, '$.showProjectInfo') END), '$.showProjectInfo')
WHERE json_type(settings_json, '$.showProjectInfo') IS NOT NULL;
