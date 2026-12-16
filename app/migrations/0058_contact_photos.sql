-- Phase 4.2 der Kontaktverwaltung (docs/CONTACTS_CONCEPT.md, Abschnitte 4.6, 5.5 und 8).
--
-- 1. contact_photos: abgeleitete Vorschaubilder (JPEG, höchstens 256 × 256 Pixel) der in der vCard
--    eingebetteten Fotos. Das Original bleibt ausschließlich in der vCard; die Vorschau ist jederzeit
--    neu erzeugbar. Kein Eintrag bedeutet Platzhalter.
-- 2. Rollenzustand: Eine beendete Rolle (role_ended_at gesetzt) ist nie aktiv. Bisherige Rollen,
--    die über die alte Oberfläche deaktiviert wurden (active = 0 ohne Enddatum), bleiben gültig und
--    gelten in der Kontaktverwaltung als beendet.

CREATE TABLE contact_photos (
    contact_id TEXT PRIMARY KEY REFERENCES contacts(id) ON DELETE CASCADE,
    source_sha256 TEXT NOT NULL,
    mime_type TEXT NOT NULL DEFAULT 'image/jpeg' CHECK (mime_type = 'image/jpeg'),
    storage_path TEXT NOT NULL,
    created_at TEXT NOT NULL
);

UPDATE customers SET active = 0 WHERE role_ended_at IS NOT NULL AND active <> 0;
UPDATE suppliers SET active = 0 WHERE role_ended_at IS NOT NULL AND active <> 0;

CREATE TRIGGER customers_role_state_insert BEFORE INSERT ON customers
WHEN NEW.role_ended_at IS NOT NULL AND NEW.active <> 0
BEGIN SELECT RAISE(ABORT, 'calight_role_ended_active'); END;

CREATE TRIGGER customers_role_state_update BEFORE UPDATE OF active, role_ended_at ON customers
WHEN NEW.role_ended_at IS NOT NULL AND NEW.active <> 0
BEGIN SELECT RAISE(ABORT, 'calight_role_ended_active'); END;

CREATE TRIGGER suppliers_role_state_insert BEFORE INSERT ON suppliers
WHEN NEW.role_ended_at IS NOT NULL AND NEW.active <> 0
BEGIN SELECT RAISE(ABORT, 'calight_role_ended_active'); END;

CREATE TRIGGER suppliers_role_state_update BEFORE UPDATE OF active, role_ended_at ON suppliers
WHEN NEW.role_ended_at IS NOT NULL AND NEW.active <> 0
BEGIN SELECT RAISE(ABORT, 'calight_role_ended_active'); END;
