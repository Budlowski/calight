-- Universelle Objektverwaltung: Die bisherigen Projekte werden zu kundenunabhängigen Objekten.
--
-- Technisch bleibt die Tabelle projects (mit project_id in offers, orders, daily_reports,
-- work_reports und order_project_history) bestehen. Ein Neuaufbau der Elterntabelle würde unter
-- aktiven Fremdschlüsseln den Neuaufbau aller Kindtabellen samt Sperrtriggern erzwingen; alle
-- bestehenden Zuordnungen, Snapshots und Nummern bleiben so unverändert erhalten.
--
-- 1. Bisherige Kundenbezüge, Ansprechpartner und Projektstatus werden als unveränderlicher
--    Nachweis gesichert (Textsnapshot, ohne Fremdschlüssel auf Kunden, damit Kunden und Objekte
--    unabhängig voneinander bereinigt werden können).
-- 2. projects.customer_id, contact_id und customer_name werden geleert und per Trigger dauerhaft
--    leer gehalten. Der Kundenbezug ergibt sich ausschließlich aus Angeboten und Aufträgen.
-- 3. Der Status wird auf den Archivierungsstatus reduziert (active/archived).
-- 4. Optionaler Objekttyp zur Organisation und Filterung.

CREATE TABLE project_legacy_customers (
    project_id TEXT PRIMARY KEY,
    customer_id TEXT,
    customer_number TEXT NOT NULL DEFAULT '',
    customer_name TEXT NOT NULL DEFAULT '',
    contact_name TEXT NOT NULL DEFAULT '',
    previous_status TEXT NOT NULL,
    migrated_at TEXT NOT NULL,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE RESTRICT
);

INSERT INTO project_legacy_customers
    (project_id, customer_id, customer_number, customer_name, contact_name, previous_status, migrated_at)
SELECT p.id,
    p.customer_id,
    COALESCE(c.customer_number, ''),
    COALESCE(CASE WHEN c.customer_type = 'company' THEN c.company_name ELSE trim(c.first_name || ' ' || c.last_name) END,
        p.customer_name, ''),
    COALESCE(trim(co.first_name || ' ' || co.last_name), ''),
    p.status,
    strftime('%Y-%m-%dT%H:%M:%SZ', 'now')
FROM projects p
LEFT JOIN customers c ON c.id = p.customer_id
LEFT JOIN customer_contacts co ON co.id = p.contact_id
WHERE p.customer_id IS NOT NULL OR p.contact_id IS NOT NULL OR p.customer_name <> '' OR p.status NOT IN ('active', 'archived');

-- Der Nachweis wird nur von dieser Migration geschrieben (Löschen nur über die Datenbereinigung).
CREATE TRIGGER project_legacy_customers_immutable
BEFORE UPDATE ON project_legacy_customers
BEGIN
    SELECT RAISE(ABORT, 'calight_object_legacy_immutable');
END;

CREATE TRIGGER project_legacy_customers_no_delete
BEFORE DELETE ON project_legacy_customers
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN
    SELECT RAISE(ABORT, 'calight_object_legacy_immutable');
END;

-- updated_at bleibt unverändert: Die Umstellung ist keine fachliche Bearbeitung der Objekte.
UPDATE projects
SET customer_id = NULL,
    contact_id = NULL,
    customer_name = '',
    status = CASE WHEN status = 'archived' THEN 'archived' ELSE 'active' END;

ALTER TABLE projects ADD COLUMN object_type TEXT
    CHECK (object_type IS NULL OR object_type IN ('building', 'site', 'facility', 'project', 'other'));

CREATE INDEX idx_projects_status_name ON projects(status, name COLLATE NOCASE);

-- Objekte gehören keinem Kunden und kennen nur den Archivierungsstatus.
CREATE TRIGGER projects_object_model_insert
BEFORE INSERT ON projects
WHEN NEW.customer_id IS NOT NULL OR NEW.contact_id IS NOT NULL OR NEW.customer_name <> ''
    OR NEW.status NOT IN ('active', 'archived')
BEGIN
    SELECT RAISE(ABORT, 'calight_object_model');
END;

CREATE TRIGGER projects_object_model_update
BEFORE UPDATE OF customer_id, contact_id, customer_name, status ON projects
WHEN NEW.customer_id IS NOT NULL OR NEW.contact_id IS NOT NULL OR NEW.customer_name <> ''
    OR NEW.status NOT IN ('active', 'archived')
BEGIN
    SELECT RAISE(ABORT, 'calight_object_model');
END;

-- Sichtbare Bezeichnung des Nummernkreises; Präfix, Format und Zählerstand bleiben unverändert.
UPDATE number_ranges SET label = 'Objekte' WHERE code = 'project' AND label = 'Projekte';
