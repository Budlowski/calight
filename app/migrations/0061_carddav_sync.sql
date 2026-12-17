-- Phase 4.4.2: Externe CardDAV-Adressbücher einbinden und lesend synchronisieren.
-- Der CardDAV-Server bleibt führend; Calight hält einen lokalen Lesecache in contacts.
-- contact_remote ordnet jeden gecachten Kontakt seiner Serverressource zu (href, ETag).

CREATE TABLE contact_remote (
    contact_id TEXT PRIMARY KEY,
    book_id TEXT NOT NULL,
    href TEXT NOT NULL CHECK (trim(href) <> ''),
    etag TEXT NOT NULL DEFAULT '',
    raw_sha256 TEXT NOT NULL DEFAULT '',
    last_seen_at TEXT NOT NULL,
    -- Leer = in Ordnung; sonst knapper Prüfhinweis (z. B. ungültige vCard, UID-Konflikt, Artwechsel).
    issue TEXT NOT NULL DEFAULT '',
    UNIQUE (book_id, href),
    FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE RESTRICT,
    FOREIGN KEY (book_id) REFERENCES contact_books(id) ON DELETE RESTRICT
);
CREATE INDEX idx_contact_remote_book ON contact_remote(book_id);

-- Zuordnung nur zu CardDAV-Büchern und nur zum Buch des Kontakts.
CREATE TRIGGER contact_remote_insert_check BEFORE INSERT ON contact_remote
BEGIN
    SELECT RAISE(ABORT, 'contact_remote requires carddav book')
        WHERE (SELECT kind FROM contact_books WHERE id = NEW.book_id) IS NOT 'carddav';
    SELECT RAISE(ABORT, 'contact_remote book mismatch')
        WHERE (SELECT book_id FROM contacts WHERE id = NEW.contact_id) IS NOT NEW.book_id;
END;
CREATE TRIGGER contact_remote_update_check BEFORE UPDATE OF contact_id, book_id ON contact_remote
BEGIN
    SELECT RAISE(ABORT, 'contact_remote identity is immutable');
END;
-- Ein Kontakt mit Serverzuordnung kann nicht in ein anderes Buch verschoben werden.
CREATE TRIGGER contacts_remote_book_fixed BEFORE UPDATE OF book_id ON contacts
    WHEN NEW.book_id IS NOT OLD.book_id AND EXISTS (SELECT 1 FROM contact_remote WHERE contact_id = OLD.id)
BEGIN
    SELECT RAISE(ABORT, 'contact with remote mapping cannot change book');
END;

-- Anzeige ohne Serveranfrage: Name und Recht des Adressbuchs auf dem Server, Zusammenfassung
-- des letzten Abgleichs (Zähler, keine Inhalte).
ALTER TABLE contact_books ADD COLUMN remote_name TEXT NOT NULL DEFAULT '';
ALTER TABLE contact_books ADD COLUMN remote_access TEXT NOT NULL DEFAULT 'unknown' CHECK (remote_access IN ('read', 'write', 'none', 'unknown'));
ALTER TABLE contact_books ADD COLUMN last_sync_summary_json TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(last_sync_summary_json));

