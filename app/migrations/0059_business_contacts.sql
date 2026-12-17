-- Phase 4.3: einheitliche Kontaktauswahl in Geschäftsvorgängen (docs/CONTACTS_CONCEPT.md, Abschnitt 21).
--
-- Ansprechpartner sind eigenständige Personenkontakte (contacts.kind = 'individual'). Vorgänge
-- verweisen auf die Person (RESTRICT); ob sie zum Geschäftspartner gehört, prüft der Fachdienst bei
-- jeder neuen Zuordnung. Bestehende Zuordnungen bleiben auch nach Ende der Beziehung erhalten.
--
-- Anschriften werden über ihren Schlüssel in der vCard gewählt (X-CALIGHT-ID bzw. Inhaltsschlüssel,
-- leer = Standardanschrift). Ausgegebene Stände bleiben über die bestehenden Archive (Angebots-PDF,
-- Bestell-Snapshot, archivierte Rapport-PDFs) unverändert.

ALTER TABLE offers ADD COLUMN contact_person_id TEXT REFERENCES contacts(id) ON DELETE RESTRICT;
ALTER TABLE offers ADD COLUMN customer_address_key TEXT NOT NULL DEFAULT '';
CREATE INDEX idx_offers_contact_person ON offers(contact_person_id) WHERE contact_person_id IS NOT NULL;

ALTER TABLE work_reports ADD COLUMN contact_person_id TEXT REFERENCES contacts(id) ON DELETE RESTRICT;
CREATE INDEX idx_work_reports_contact_person ON work_reports(contact_person_id) WHERE contact_person_id IS NOT NULL;

ALTER TABLE purchase_orders ADD COLUMN contact_person_id TEXT REFERENCES contacts(id) ON DELETE RESTRICT;
ALTER TABLE purchase_orders ADD COLUMN supplier_address_key TEXT NOT NULL DEFAULT '';
CREATE INDEX idx_purchase_orders_contact_person ON purchase_orders(contact_person_id) WHERE contact_person_id IS NOT NULL;

-- Aufträge: mehrere Ansprechpartner, höchstens einer als Hauptansprechpartner.
CREATE TABLE order_contacts (
    order_id TEXT NOT NULL,
    contact_id TEXT NOT NULL,
    is_primary INTEGER NOT NULL DEFAULT 0 CHECK (is_primary IN (0, 1)),
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    PRIMARY KEY (order_id, contact_id),
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX idx_order_contacts_primary ON order_contacts(order_id) WHERE is_primary = 1;
CREATE INDEX idx_order_contacts_contact ON order_contacts(contact_id);

CREATE TRIGGER order_contacts_person_insert BEFORE INSERT ON order_contacts
WHEN COALESCE((SELECT kind FROM contacts WHERE id = NEW.contact_id), '') <> 'individual'
BEGIN
    SELECT RAISE(ABORT, 'calight_order_contact_person');
END;

CREATE TRIGGER order_contacts_person_update BEFORE UPDATE OF contact_id ON order_contacts
WHEN COALESCE((SELECT kind FROM contacts WHERE id = NEW.contact_id), '') <> 'individual'
BEGIN
    SELECT RAISE(ABORT, 'calight_order_contact_person');
END;
