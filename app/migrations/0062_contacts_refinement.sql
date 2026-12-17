-- Abschluss vor Phase 4.5: Optimierung Kontaktverwaltung und CardDAV (rein additiv).

-- Schreibfreigabe externer Bücher getrennt vom Bürozugriff: Ein externes Buch ist für Calight
-- nur beschreibbar, wenn ein Administrator es ausdrücklich freigegeben hat. Das Bürorecht
-- („Lesen“ / „Lesen und schreiben“) gilt zusätzlich und unabhängig davon.
ALTER TABLE contact_books ADD COLUMN write_enabled INTEGER NOT NULL DEFAULT 0 CHECK (write_enabled IN (0, 1));
-- Bisher wirksame Rechte unverändert übernehmen (keine Erweiterung): Freigabe nur dort, wo
-- bereits ein Schreibrecht für ein externes Buch bestand.
UPDATE contact_books SET write_enabled = 1
    WHERE kind = 'carddav' AND EXISTS (SELECT 1 FROM contact_book_permissions p WHERE p.book_id = contact_books.id AND p.access = 'write');

-- Übernommene Serverressourcen, deren Löschung auf dem Server unklar blieb: Der Abgleich legt
-- sie nicht erneut als neuen Kontakt an, sondern meldet sie zur Prüfung. Eintrag entfällt, sobald
-- die Ressource auf dem Server fehlt.
CREATE TABLE carddav_tombstones (
    book_id TEXT NOT NULL,
    href TEXT NOT NULL CHECK (trim(href) <> ''),
    uid TEXT NOT NULL DEFAULT '',
    contact_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    PRIMARY KEY (book_id, href),
    FOREIGN KEY (book_id) REFERENCES contact_books(id) ON DELETE CASCADE
);

-- Kaufmännische Rollenangaben (nur lokal, nie in vCards).
ALTER TABLE customers ADD COLUMN invoice_email TEXT NOT NULL DEFAULT '';
ALTER TABLE customers ADD COLUMN our_supplier_number TEXT NOT NULL DEFAULT '';
ALTER TABLE suppliers ADD COLUMN order_email TEXT NOT NULL DEFAULT '';
ALTER TABLE suppliers ADD COLUMN notes TEXT NOT NULL DEFAULT '';
