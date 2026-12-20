-- Phase 5.1: Trennung von operativem Auftragsstatus und kaufmännischem Abschluss
-- (docs/BILLING_CONCEPT.md, Abschnitte 6 und 11).
--
-- 1. Kaufmännischer Abschluss am Auftrag (gespeichert, weil bewusst gesetzt):
--    billing_closed_at/_by_user_id, billing_closure_kind (complete | no_billing | legacy),
--    billing_closure_reason. Leer = kaufmännisch offen. Abschluss setzt status = 'completed' voraus.
-- 2. order_billing_history: unveränderlicher Verlauf von Abschluss, Wiedereröffnung und Übernahme.
-- 3. Übernahme: bisher „Abgerechnet“ (invoiced) → operativ „Abgeschlossen“ (completed) + kaufmännisch
--    abgeschlossen (legacy). Zeitpunkt und Benutzer aus dem letzten Statusverlaufseintrag nach
--    „Abgerechnet“; fehlt er, ist updated_at ein ausdrücklich gekennzeichneter Ersatzzeitpunkt.
--    order_status_history bleibt unverändert. Keine Rechnungen, Beträge, Beschreibungsänderungen,
--    keine Kennzeichnung von Rapporten oder Aufmaßen. updated_at der Aufträge bleibt unverändert.
-- 4. Trigger: kein neues invoiced (INSERT/UPDATE; der CHECK von orders.status bleibt aus
--    Kompatibilitätsgründen, ein Neuaufbau der Tabelle wird vermieden), Konsistenz des Abschlusses,
--    Sperren abgeschlossener Aufträge für Leistungsnachweise, Bewertungen und Nachträge
--    (zusätzlich zu den Dienstprüfungen, wirksam auch bei konkurrierenden Änderungen).
-- 5. Rapporte: Bestätigung beim Ersetzen eines bereits bewerteten Rapports durch eine Korrektur.

-- 1. Abschlussfelder ----------------------------------------------------------------------------
ALTER TABLE orders ADD COLUMN billing_closed_at TEXT;
ALTER TABLE orders ADD COLUMN billing_closed_by_user_id TEXT REFERENCES users(id) ON DELETE RESTRICT;
ALTER TABLE orders ADD COLUMN billing_closure_kind TEXT;
ALTER TABLE orders ADD COLUMN billing_closure_reason TEXT NOT NULL DEFAULT '';
CREATE INDEX idx_orders_billing_closed ON orders(status, billing_closed_at);

-- 2. Verlauf ------------------------------------------------------------------------------------
-- action: close (Abschluss), reopen (Wiedereröffnung, Begründung und Benutzer Pflicht),
-- migrate (Übernahme aus „Abgerechnet“). closure_kind: bei reopen die zurückgenommene Art.
-- changed_at_estimated = 1: Ersatzzeitpunkt (kein Verlaufseintrag nach „Abgerechnet“ vorhanden).
-- source_status_history_id: Herkunftseintrag in order_status_history (nur Nachweis, ohne Fremdschlüssel).
CREATE TABLE order_billing_history (
    id TEXT PRIMARY KEY,
    order_id TEXT NOT NULL,
    action TEXT NOT NULL CHECK (action IN ('close', 'reopen', 'migrate')),
    closure_kind TEXT NOT NULL CHECK (closure_kind IN ('complete', 'no_billing', 'legacy')),
    reason TEXT NOT NULL DEFAULT '',
    open_items_json TEXT NOT NULL DEFAULT '[]',
    changed_by_user_id TEXT,
    changed_at TEXT NOT NULL,
    changed_at_estimated INTEGER NOT NULL DEFAULT 0 CHECK (changed_at_estimated IN (0, 1)),
    source_status_history_id TEXT,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (changed_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK (action <> 'reopen' OR (trim(reason) <> '' AND changed_by_user_id IS NOT NULL)),
    CHECK (action <> 'close' OR (changed_by_user_id IS NOT NULL AND closure_kind IN ('complete', 'no_billing'))),
    CHECK (action <> 'migrate' OR closure_kind = 'legacy'),
    CHECK (action = 'migrate' OR changed_at_estimated = 0)
);
CREATE INDEX idx_order_billing_history_order ON order_billing_history(order_id, changed_at DESC);

-- 3. Übernahme „Abgerechnet“ ---------------------------------------------------------------------
INSERT INTO order_billing_history
    (id, order_id, action, closure_kind, reason, changed_by_user_id, changed_at, changed_at_estimated, source_status_history_id)
SELECT
    lower(hex(randomblob(4)) || '-' || hex(randomblob(2)) || '-4' || substr(hex(randomblob(2)), 2) || '-8'
        || substr(hex(randomblob(2)), 2) || '-' || hex(randomblob(6))),
    o.id, 'migrate', 'legacy',
    'Übernommen aus dem bisherigen Auftragsstatus „Abgerechnet“ (Migration 0065).',
    (SELECT h.changed_by_user_id FROM order_status_history h WHERE h.order_id = o.id AND h.new_status = 'invoiced'
        ORDER BY h.changed_at DESC, h.rowid DESC LIMIT 1),
    COALESCE((SELECT h.changed_at FROM order_status_history h WHERE h.order_id = o.id AND h.new_status = 'invoiced'
        ORDER BY h.changed_at DESC, h.rowid DESC LIMIT 1), o.updated_at),
    CASE WHEN EXISTS (SELECT 1 FROM order_status_history h WHERE h.order_id = o.id AND h.new_status = 'invoiced') THEN 0 ELSE 1 END,
    (SELECT h.id FROM order_status_history h WHERE h.order_id = o.id AND h.new_status = 'invoiced'
        ORDER BY h.changed_at DESC, h.rowid DESC LIMIT 1)
FROM orders o
WHERE o.status = 'invoiced';

UPDATE orders
SET status = 'completed',
    billing_closure_kind = 'legacy',
    billing_closed_at = (SELECT b.changed_at FROM order_billing_history b WHERE b.order_id = orders.id AND b.action = 'migrate'),
    billing_closed_by_user_id = (SELECT b.changed_by_user_id FROM order_billing_history b WHERE b.order_id = orders.id AND b.action = 'migrate')
WHERE status = 'invoiced';

-- 4a. Kein neues „Abgerechnet“, konsistenter Abschluss ------------------------------------------
CREATE TRIGGER orders_no_invoiced_insert BEFORE INSERT ON orders
WHEN NEW.status = 'invoiced'
BEGIN SELECT RAISE(ABORT, 'calight_order_invoiced_retired'); END;

CREATE TRIGGER orders_no_invoiced_update BEFORE UPDATE OF status ON orders
WHEN NEW.status = 'invoiced'
BEGIN SELECT RAISE(ABORT, 'calight_order_invoiced_retired'); END;

-- Neue Aufträge sind nie kaufmännisch abgeschlossen.
CREATE TRIGGER orders_billing_closure_insert BEFORE INSERT ON orders
WHEN NEW.billing_closed_at IS NOT NULL OR NEW.billing_closure_kind IS NOT NULL OR NEW.billing_closed_by_user_id IS NOT NULL
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_invalid'); END;

-- Zeitpunkt und Art nur gemeinsam; „Altbestand“ entsteht ausschließlich durch diese Migration.
CREATE TRIGGER orders_billing_closure_update BEFORE UPDATE OF billing_closed_at, billing_closure_kind, billing_closed_by_user_id ON orders
WHEN (NEW.billing_closed_at IS NULL) <> (NEW.billing_closure_kind IS NULL)
    OR (NEW.billing_closure_kind IS NOT NULL AND NEW.billing_closure_kind NOT IN ('complete', 'no_billing', 'legacy'))
    OR (NEW.billing_closure_kind IS NULL AND NEW.billing_closed_by_user_id IS NOT NULL)
    OR (NEW.billing_closure_kind = 'legacy' AND OLD.billing_closure_kind IS NOT 'legacy')
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_invalid'); END;

-- Kaufmännisch abgeschlossen setzt operativ „Abgeschlossen“ voraus (keine operative Rücknahme
-- ohne vorherige Wiedereröffnung der Abrechnung).
CREATE TRIGGER orders_billing_closed_status BEFORE UPDATE OF status, billing_closed_at ON orders
WHEN NEW.billing_closed_at IS NOT NULL AND NEW.status <> 'completed'
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER order_billing_history_no_update BEFORE UPDATE ON order_billing_history
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_history_immutable'); END;

CREATE TRIGGER order_billing_history_no_delete BEFORE DELETE ON order_billing_history
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_history_immutable'); END;

-- 4b. Sperren kaufmännisch abgeschlossener Aufträge ----------------------------------------------
-- Rapporte: keine neuen (auch keine Korrekturen), keine Zuordnung, kein Einreichen, Bewerten,
-- Wiedereröffnen der Bewertung oder Ersetzen. Kundenbestätigungen bleiben möglich.
CREATE TRIGGER work_reports_billing_closed_insert BEFORE INSERT ON work_reports
WHEN NEW.order_id IS NOT NULL
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER work_reports_billing_closed_update BEFORE UPDATE OF order_id, status, superseded_by_id, net_total ON work_reports
WHEN NEW.order_id IS NOT NULL
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
    AND (NEW.order_id IS NOT OLD.order_id OR NEW.status IS NOT OLD.status
        OR NEW.superseded_by_id IS NOT OLD.superseded_by_id OR NEW.net_total IS NOT OLD.net_total)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER work_report_billing_items_closed_insert BEFORE INSERT ON work_report_billing_items
WHEN EXISTS (SELECT 1 FROM work_reports w JOIN orders o ON o.id = w.order_id
    WHERE w.id = NEW.report_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER work_report_billing_items_closed_delete BEFORE DELETE ON work_report_billing_items
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND EXISTS (SELECT 1 FROM work_reports w JOIN orders o ON o.id = w.order_id
    WHERE w.id = OLD.report_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

-- Aufmaße: keine neuen (auch keine Korrekturen) und kein Abschluss.
CREATE TRIGGER measurements_billing_closed_insert BEFORE INSERT ON measurements
WHEN EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER measurements_billing_closed_update BEFORE UPDATE OF status ON measurements
WHEN NEW.status IS NOT OLD.status
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

-- Tagesberichte: keine neue Zuordnung, kein Einreichen.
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

-- Materialanforderungen: keine neuen.
CREATE TRIGGER material_requests_billing_closed_insert BEFORE INSERT ON material_requests
WHEN NEW.order_id IS NOT NULL
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

-- Nachträge (E15): keine Anlage/Revision, keine Abgabe oder Annahme, keine Übernahme.
CREATE TRIGGER offers_change_order_billing_closed_insert BEFORE INSERT ON offers
WHEN NEW.document_type = 'change_order' AND NEW.order_id IS NOT NULL
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER offers_change_order_billing_closed_status BEFORE UPDATE OF status ON offers
WHEN NEW.document_type = 'change_order' AND NEW.order_id IS NOT NULL
    AND NEW.status IN ('submitted', 'commissioned') AND NEW.status IS NOT OLD.status
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER order_addenda_billing_closed_insert BEFORE INSERT ON order_addenda
WHEN EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

-- 5. Ersetzen bewerteter Rapporte nur nach ausdrücklicher Bestätigung (E13) -----------------------
ALTER TABLE work_reports ADD COLUMN evaluated_replacement_confirmed_at TEXT;
ALTER TABLE work_reports ADD COLUMN evaluated_replacement_confirmed_by_user_id TEXT REFERENCES users(id) ON DELETE RESTRICT;

CREATE TRIGGER work_reports_evaluated_replacement BEFORE UPDATE OF superseded_by_id ON work_reports
WHEN OLD.status = 'processed' AND OLD.superseded_by_id IS NULL AND NEW.superseded_by_id IS NOT NULL
    AND NOT EXISTS (SELECT 1 FROM work_reports c WHERE c.id = NEW.superseded_by_id
        AND c.evaluated_replacement_confirmed_at IS NOT NULL AND c.evaluated_replacement_confirmed_by_user_id IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_evaluated_replacement_unconfirmed'); END;

-- Ersetzte Rapporte werden nicht mehr bewertet (sonst doppelte Bewertung neben der gültigen Fassung).
CREATE TRIGGER work_reports_superseded_no_processing BEFORE UPDATE OF status ON work_reports
WHEN NEW.status = 'processed' AND OLD.status IS NOT 'processed' AND NEW.superseded_by_id IS NOT NULL
BEGIN SELECT RAISE(ABORT, 'calight_work_report_superseded'); END;
