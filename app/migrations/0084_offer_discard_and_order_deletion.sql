-- Phase 5.9.1: Angebotsstatus „Verworfen“ (FUNC-021), Sperre der Angebotsrücknahme bei bestehendem
-- Auftrag (FUNC-002) und Protokoll gelöschter Aufträge ohne Folgedaten (FUNC-003).
--
-- calight:foreign-keys-off
-- Der CHECK auf offers.status lässt sich in SQLite nur durch einen Neuaufbau der Tabelle erweitern.
-- Vorgehen nach dem offiziellen SQLite-Verfahren für Tabellenumbauten: Der Migrator schaltet wegen der
-- Kennzeichnung oben die Fremdschlüsselprüfung VOR der Transaktion ab (innerhalb einer Transaktion ist
-- das nicht möglich), führt die Datei in einer Transaktion aus, prüft danach PRAGMA foreign_key_check
-- und bricht bei jeder Verletzung vollständig ab. Ablauf: neue Tabelle anlegen, alle Zeilen unverändert
-- übernehmen, alte Tabelle entfernen, neue umbenennen, alle Indizes und Trigger wiederherstellen. Die
-- Fremdschlüssel anderer Tabellen (orders, order_addenda, order_quantity_decisions) verweisen über den
-- Tabellennamen „offers“ und gelten danach unverändert für die neue Tabelle.

-- Trigger mit Bezug auf offers vorübergehend entfernen (werden unten unverändert wiederhergestellt).
DROP TRIGGER IF EXISTS order_quantity_decisions_insert;
DROP TRIGGER IF EXISTS offers_change_order_billing_closed_insert;
DROP TRIGGER IF EXISTS offers_change_order_billing_closed_status;
DROP TRIGGER IF EXISTS offers_change_order_billing_closed_update;
DROP TRIGGER IF EXISTS offers_change_order_billing_closed_delete;
DROP TRIGGER IF EXISTS offers_submitted_pdf_immutable;
DROP TRIGGER IF EXISTS offers_submitted_no_delete;

CREATE TABLE offers_rebuilt (
    id TEXT PRIMARY KEY,
    project_id TEXT,
    customer_id TEXT,
    storage_key TEXT NOT NULL,
    offer_number TEXT UNIQUE,
    status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','submitted','commissioned','rejected','discarded')),
    draft_relative_path TEXT NOT NULL,
    draft_etag TEXT NOT NULL,
    draft_version INTEGER NOT NULL DEFAULT 1 CHECK (draft_version > 0),
    latest_revision INTEGER NOT NULL DEFAULT 0 CHECK (latest_revision >= 0),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    snapshot_relative_path TEXT,
    snapshot_etag TEXT,
    submitted_pdf_relative_path TEXT,
    submitted_pdf_sha256 TEXT,
    submitted_at TEXT,
    document_date TEXT,
    revision_root_id TEXT REFERENCES offers(id) ON DELETE RESTRICT,
    revision_number INTEGER NOT NULL DEFAULT 0 CHECK (revision_number >= 0),
    previous_revision_id TEXT REFERENCES offers(id) ON DELETE RESTRICT,
    document_type TEXT NOT NULL DEFAULT 'offer' CHECK (document_type IN ('offer','change_order')),
    order_id TEXT REFERENCES orders(id) ON DELETE RESTRICT,
    list_title TEXT,
    list_net_total TEXT,
    list_etag TEXT,
    contact_person_id TEXT REFERENCES contacts(id) ON DELETE RESTRICT,
    customer_address_key TEXT NOT NULL DEFAULT '',
    -- Verwerfen (nur nie abgegebene Entwürfe) und letzte Reaktivierung; der vollständige Verlauf steht in offer_events.
    discarded_at TEXT,
    discarded_by_user_id TEXT REFERENCES users(id) ON DELETE RESTRICT,
    discard_reason TEXT NOT NULL DEFAULT '',
    reactivated_at TEXT,
    reactivated_by_user_id TEXT REFERENCES users(id) ON DELETE RESTRICT,
    -- Listen-Cache: Gültigkeitsende aus den im Abgabe-Snapshot festgeschriebenen Angebotsbedingungen.
    list_valid_until TEXT,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE RESTRICT,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
    CHECK (status <> 'discarded' OR (discarded_at IS NOT NULL AND discarded_by_user_id IS NOT NULL
        AND offer_number IS NULL AND snapshot_etag IS NULL AND submitted_pdf_sha256 IS NULL AND submitted_at IS NULL))
);

-- Alle Bestandszeilen unverändert übernehmen. Nur der Listen-Cache (list_etag) wird geleert, damit
-- Titel, Summe und Gültigkeit einmalig aus den unveränderten Dokumenten neu berechnet werden.
INSERT INTO offers_rebuilt (
    id, project_id, customer_id, storage_key, offer_number, status, draft_relative_path, draft_etag, draft_version,
    latest_revision, created_at, updated_at, snapshot_relative_path, snapshot_etag, submitted_pdf_relative_path,
    submitted_pdf_sha256, submitted_at, document_date, revision_root_id, revision_number, previous_revision_id,
    document_type, order_id, list_title, list_net_total, list_etag, contact_person_id, customer_address_key)
SELECT
    id, project_id, customer_id, storage_key, offer_number, status, draft_relative_path, draft_etag, draft_version,
    latest_revision, created_at, updated_at, snapshot_relative_path, snapshot_etag, submitted_pdf_relative_path,
    submitted_pdf_sha256, submitted_at, document_date, revision_root_id, revision_number, previous_revision_id,
    document_type, order_id, list_title, list_net_total, NULL, contact_person_id, customer_address_key
FROM offers;

DROP TABLE offers;
ALTER TABLE offers_rebuilt RENAME TO offers;

-- Indizes (unverändert aus 0018, 0019, 0022, 0059).
CREATE INDEX idx_offers_project ON offers(project_id);
CREATE INDEX idx_offers_customer ON offers(customer_id);
CREATE UNIQUE INDEX idx_offers_revision_number ON offers(revision_root_id,revision_number);
CREATE UNIQUE INDEX idx_offers_single_open_revision ON offers(revision_root_id) WHERE status='draft';
CREATE UNIQUE INDEX idx_offers_single_commissioned_revision ON offers(revision_root_id) WHERE status='commissioned';
CREATE INDEX idx_offers_revision_root ON offers(revision_root_id,revision_number DESC);
CREATE INDEX idx_offers_order ON offers(order_id,document_type,updated_at DESC);
CREATE INDEX idx_offers_updated ON offers(updated_at DESC);
CREATE INDEX idx_offers_contact_person ON offers(contact_person_id) WHERE contact_person_id IS NOT NULL;

-- Trigger (unverändert aus 0065, 0066, 0073, 0083).
CREATE TRIGGER offers_change_order_billing_closed_insert BEFORE INSERT ON offers
WHEN NEW.document_type = 'change_order' AND NEW.order_id IS NOT NULL
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER offers_change_order_billing_closed_status BEFORE UPDATE OF status ON offers
WHEN NEW.document_type = 'change_order' AND NEW.order_id IS NOT NULL
    AND NEW.status IN ('submitted', 'commissioned') AND NEW.status IS NOT OLD.status
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER offers_change_order_billing_closed_update
BEFORE UPDATE OF draft_etag, draft_version, contact_person_id, customer_address_key, status, offer_number, submitted_at ON offers
WHEN OLD.document_type = 'change_order' AND OLD.order_id IS NOT NULL
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = OLD.order_id AND o.billing_closed_at IS NOT NULL)
    AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER offers_change_order_billing_closed_delete BEFORE DELETE ON offers
WHEN OLD.document_type = 'change_order' AND OLD.order_id IS NOT NULL
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = OLD.order_id AND o.billing_closed_at IS NOT NULL)
    AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER offers_submitted_pdf_immutable BEFORE UPDATE OF submitted_pdf_relative_path, submitted_pdf_sha256 ON offers
WHEN OLD.submitted_pdf_sha256 IS NOT NULL AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND (NEW.submitted_pdf_sha256 IS NOT OLD.submitted_pdf_sha256 OR NEW.submitted_pdf_relative_path IS NOT OLD.submitted_pdf_relative_path)
BEGIN SELECT RAISE(ABORT, 'calight_archive_immutable'); END;

CREATE TRIGGER offers_submitted_no_delete BEFORE DELETE ON offers
WHEN OLD.submitted_pdf_sha256 IS NOT NULL AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_archive_immutable'); END;

CREATE TRIGGER order_quantity_decisions_insert BEFORE INSERT ON order_quantity_decisions
WHEN (NEW.supersedes_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM order_quantity_decisions d WHERE d.id = NEW.supersedes_id
        AND d.order_id = NEW.order_id AND d.kind = NEW.kind AND d.target_source_type = NEW.target_source_type
        AND d.target_source_id = NEW.target_source_id AND d.target_node_id = NEW.target_node_id))
    OR (NEW.after_measurement_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM measurements m WHERE m.id = NEW.after_measurement_id
        AND m.order_id = NEW.order_id AND m.status = 'completed'))
    OR (NEW.measurement_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM measurements m WHERE m.id = NEW.measurement_id AND m.order_id = NEW.order_id))
    OR (NEW.change_order_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM offers o WHERE o.id = NEW.change_order_id
        AND o.order_id = NEW.order_id AND o.document_type = 'change_order'))
    OR (NEW.addendum_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM order_addenda a WHERE a.id = NEW.addendum_id AND a.order_id = NEW.order_id))
    OR (NEW.write_off_billing_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM billings b WHERE b.id = NEW.write_off_billing_id
        AND b.order_id = NEW.order_id AND b.kind = 'write_off' AND b.status = 'booked' AND b.related_billing_id IS NULL))
BEGIN SELECT RAISE(ABORT, 'calight_quantity_decision_invalid'); END;

-- Neu: zulässige Übergänge rund um „Verworfen“. Verwerfen nur aus dem Entwurf, verlassen nur zurück in den Entwurf.
CREATE TRIGGER offers_discard_transition BEFORE UPDATE OF status ON offers
WHEN NEW.status IS NOT OLD.status AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND ((NEW.status = 'discarded' AND OLD.status <> 'draft') OR (OLD.status = 'discarded' AND NEW.status <> 'draft'))
BEGIN SELECT RAISE(ABORT, 'calight_offer_status_invalid'); END;

-- Neu: verworfene Angebote sind schreibgeschützt (Dokumentstand, Nummer, Abgabe).
CREATE TRIGGER offers_discarded_readonly
BEFORE UPDATE OF draft_etag, draft_version, offer_number, snapshot_etag, snapshot_relative_path, submitted_at, document_date ON offers
WHEN OLD.status = 'discarded' AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_offer_discarded'); END;

-- Neu (FUNC-002): Ein Angebot, aus dem ein Auftrag entstanden ist, kann nicht abgelehnt werden
-- (gilt für alle Revisionen der Kette); die beauftragte Revision verliert ihren Status nicht,
-- solange der Auftrag besteht. Bestehende Datensätze bleiben unverändert (nur Übergänge geprüft).
CREATE TRIGGER offers_order_status_guard BEFORE UPDATE OF status ON offers
WHEN NEW.status IS NOT OLD.status AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND ((NEW.status = 'rejected' AND EXISTS (SELECT 1 FROM orders o JOIN offers r ON r.id = o.source_offer_id
            WHERE COALESCE(r.revision_root_id, r.id) = COALESCE(NEW.revision_root_id, NEW.id)))
        OR (OLD.status = 'commissioned' AND EXISTS (SELECT 1 FROM orders o WHERE o.source_offer_id = NEW.id)))
BEGIN SELECT RAISE(ABORT, 'calight_offer_has_order'); END;

-- Verlauf der Angebotsstatus (Verwerfen, Reaktivieren, manuelle Statuswechsel).
CREATE TABLE offer_events (
    id TEXT PRIMARY KEY,
    offer_id TEXT NOT NULL,
    action TEXT NOT NULL CHECK (action IN ('discarded', 'reactivated', 'status_changed')),
    previous_status TEXT NOT NULL,
    new_status TEXT NOT NULL,
    reason TEXT NOT NULL DEFAULT '',
    user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (offer_id) REFERENCES offers(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
);
CREATE INDEX idx_offer_events_offer ON offer_events(offer_id, created_at);

-- Protokoll gelöschter Aufträge ohne Folgedaten (FUNC-003). Ohne Fremdschlüssel auf orders, weil der
-- Auftrag nicht mehr existiert; die Nummer bleibt über assigned_numbers und diesen Eintrag belegt.
CREATE TABLE order_deletions (
    id TEXT PRIMARY KEY,
    order_id TEXT NOT NULL UNIQUE,
    order_number TEXT NOT NULL UNIQUE,
    order_type TEXT NOT NULL CHECK (order_type IN ('offer', 'regie')),
    title TEXT NOT NULL,
    customer_id TEXT,
    source_offer_id TEXT,
    source_offer_status TEXT,
    reason TEXT NOT NULL DEFAULT '',
    snapshot_json TEXT NOT NULL CHECK (json_valid(snapshot_json)),
    deleted_by_user_id TEXT NOT NULL,
    deleted_at TEXT NOT NULL,
    FOREIGN KEY (deleted_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TRIGGER orders_number_retired BEFORE INSERT ON orders
WHEN EXISTS (SELECT 1 FROM order_deletions d WHERE d.order_number = NEW.order_number COLLATE NOCASE)
BEGIN SELECT RAISE(ABORT, 'calight_order_number_retired'); END;
