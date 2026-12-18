-- Abschluss Kapitel 4: objektbezogene Ansprechpartner (docs/CONTACTS_CONCEPT.md, Abschnitt 30).
--
-- Einem Objekt (technisch projects) werden bestehende Kontakte (Personen oder Organisationen) mit
-- einer objektbezogenen Rolle zugeordnet. Die Zuordnung ist ausschließlich lokal (nie in vCards
-- bzw. auf CardDAV-Servern) und beeinflusst weder Kunden- noch Lieferantenrollen. Kontaktdaten
-- werden nicht kopiert; das Entfernen einer Zuordnung ändert den Kontakt nicht.
--
-- Rein additiv: bestehende Objekte und Kontakte bleiben unverändert.

CREATE TABLE project_contacts (
    id TEXT PRIMARY KEY,
    project_id TEXT NOT NULL,
    contact_id TEXT NOT NULL,
    -- Feste Rollen; 'custom' mit frei definierter Bezeichnung in role_label.
    role TEXT NOT NULL CHECK (role IN ('owner', 'operator', 'client', 'site_management', 'project_management',
        'technical_management', 'technical_contact', 'property_management', 'caretaker', 'facility_management',
        'planner', 'electrical_planner', 'electrical_contractor', 'onsite_contact', 'other', 'custom')),
    role_label TEXT NOT NULL DEFAULT '' CHECK (length(role_label) <= 100),
    note TEXT NOT NULL DEFAULT '' CHECK (length(note) <= 1000),
    is_primary INTEGER NOT NULL DEFAULT 0 CHECK (is_primary IN (0, 1)),
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    CHECK ((role = 'custom') = (trim(role_label) <> '')),
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE RESTRICT
);
-- Identische Zuordnungen (gleicher Kontakt, gleiche Rolle) sind ausgeschlossen; verschiedene
-- Rollen desselben Kontakts im selben Objekt sind zulässig.
CREATE UNIQUE INDEX idx_project_contacts_unique ON project_contacts(project_id, contact_id, role, lower(role_label));
-- Höchstens ein Hauptansprechpartner je Objekt.
CREATE UNIQUE INDEX idx_project_contacts_primary ON project_contacts(project_id) WHERE is_primary = 1;
CREATE INDEX idx_project_contacts_contact ON project_contacts(contact_id);
