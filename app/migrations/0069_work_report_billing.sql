-- Phase 5.4 (vorgezogen): Rapportabrechnung (docs/BILLING_CONCEPT.md, Abschnitte 20.3 und 21).
--
-- 1. Abrechnungsart je Rapport (Vorgabe) und je Bewertungsposition (Abweichung), dazu die
--    abrechenbare Menge getrennt von der bewerteten Menge (z. B. 6 h bewertet, 4 h abrechenbar,
--    2 h Kulanz). Die tatsächlichen Stunden des Leistungsnachweises bleiben unberührt.
-- 2. Nachträgliche Leistungszuordnung zu bereits erfassten Rechnungen (billing_allocations):
--    keine neue Rechnung, kein zusätzlicher Erlös, Rechnungsbeträge und Belegzeilen unverändert.
--    Zuordnungen sind unveränderlich; aufgehoben wird nur durch eine begründete Gegenbuchung.
-- 3. Doppelabrechnungsschutz: Rapportpositionen sind über Belegzeilen vorbereiteter (reserviert) und
--    gebuchter Abrechnungen (abgerechnet) sowie über Zuordnungen verbraucht. Entwürfe reservieren nichts.
--    Verbrauchte Bewertungen lassen sich nicht wieder öffnen oder ändern.
--
-- Bestehende Daten bleiben unverändert: ohne Angabe gilt „Nach Aufwand“ und die volle Menge.

ALTER TABLE work_reports ADD COLUMN billing_mode TEXT NOT NULL DEFAULT 'effort'
    CHECK (billing_mode IN ('effort', 'flat', 'included', 'warranty', 'goodwill', 'internal', 'proof_only'));
-- NULL = Vorgabe des Rapports.
ALTER TABLE work_report_billing_items ADD COLUMN billing_mode TEXT
    CHECK (billing_mode IS NULL OR billing_mode IN ('effort', 'flat', 'included', 'warranty', 'goodwill', 'internal', 'proof_only'));
-- NULL = volle bewertete Menge. Nicht abrechenbare Arten: 0.
ALTER TABLE work_report_billing_items ADD COLUMN billable_quantity TEXT
    CHECK (billable_quantity IS NULL OR CAST(billable_quantity AS REAL) >= 0);

CREATE TABLE billing_allocations (
    id TEXT PRIMARY KEY,
    billing_id TEXT NOT NULL,
    order_id TEXT NOT NULL,
    work_report_id TEXT NOT NULL,
    work_report_billing_item_id TEXT NOT NULL,
    direction TEXT NOT NULL CHECK (direction IN ('allocate', 'reverse')),
    -- Gegenbuchung: verweist auf die aufgehobene Zuordnung (höchstens einmal).
    reverses_allocation_id TEXT UNIQUE,
    quantity TEXT NOT NULL CHECK (CAST(quantity AS REAL) > 0),
    unit_price TEXT NOT NULL,
    amount TEXT NOT NULL CHECK (CAST(amount AS REAL) >= 0),
    reason TEXT NOT NULL DEFAULT '',
    user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (billing_id) REFERENCES billings(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (work_report_id) REFERENCES work_reports(id) ON DELETE RESTRICT,
    -- Ohne RESTRICT: Prüfung am Anweisungsende, damit die Systembereinigung beide Zeilen gemeinsam entfernen kann.
    FOREIGN KEY (reverses_allocation_id) REFERENCES billing_allocations(id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK ((direction = 'reverse') = (reverses_allocation_id IS NOT NULL)),
    CHECK (direction <> 'reverse' OR trim(reason) <> '')
);
CREATE INDEX idx_billing_allocations_billing ON billing_allocations(billing_id, created_at);
CREATE INDEX idx_billing_allocations_item ON billing_allocations(work_report_billing_item_id);
CREATE INDEX idx_billing_allocations_report ON billing_allocations(work_report_id);
CREATE INDEX idx_billing_allocations_order ON billing_allocations(order_id);

-- Zuordnungen nur zu erfassten (gebuchten) Rechnungen und nur zu bewerteten Positionen desselben Auftrags.
CREATE TRIGGER billing_allocations_insert BEFORE INSERT ON billing_allocations
WHEN NOT EXISTS (SELECT 1 FROM billings b WHERE b.id = NEW.billing_id AND b.status = 'booked')
    OR NOT EXISTS (SELECT 1 FROM work_report_billing_items i JOIN work_reports w ON w.id = i.report_id
        WHERE i.id = NEW.work_report_billing_item_id AND w.id = NEW.work_report_id AND w.status = 'processed' AND w.order_id = NEW.order_id)
BEGIN SELECT RAISE(ABORT, 'calight_billing_allocation_invalid'); END;

-- Gegenbuchung nur zur eigenen Zuordnung mit gleicher Menge und gleichem Betrag.
CREATE TRIGGER billing_allocations_reverse BEFORE INSERT ON billing_allocations
WHEN NEW.direction = 'reverse' AND NOT EXISTS (SELECT 1 FROM billing_allocations a WHERE a.id = NEW.reverses_allocation_id
    AND a.direction = 'allocate' AND a.billing_id = NEW.billing_id AND a.work_report_billing_item_id = NEW.work_report_billing_item_id
    AND a.quantity = NEW.quantity AND a.amount = NEW.amount)
BEGIN SELECT RAISE(ABORT, 'calight_billing_allocation_invalid'); END;

-- Keine Zuordnung über die abrechenbare Menge hinaus (Absicherung zusätzlich zur exakten Dienstprüfung).
CREATE TRIGGER billing_allocations_capacity BEFORE INSERT ON billing_allocations
WHEN NEW.direction = 'allocate' AND EXISTS (SELECT 1 FROM work_report_billing_items i JOIN work_reports w ON w.id = i.report_id
    WHERE i.id = NEW.work_report_billing_item_id AND CAST(NEW.quantity AS REAL)
        + (SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l JOIN billings b ON b.id = l.billing_id
            WHERE l.work_report_billing_item_id = i.id AND l.line_kind = 'work_report_item' AND b.status IN ('prepared', 'booked'))
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_allocations a WHERE a.work_report_billing_item_id = i.id)
        > (CASE WHEN COALESCE(i.billing_mode, w.billing_mode) IN ('effort', 'flat') THEN CAST(COALESCE(i.billable_quantity, i.quantity) AS REAL) ELSE 0 END) + 0.0005)
BEGIN SELECT RAISE(ABORT, 'calight_work_report_overbilled'); END;

CREATE TRIGGER billing_allocations_no_update BEFORE UPDATE ON billing_allocations
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billing_allocations_no_delete BEFORE DELETE ON billing_allocations
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

-- Rapportzeilen einer Abrechnung: Position muss zum Rapport und zum Auftrag der Zeile gehören.
CREATE TRIGGER billing_lines_work_report_item BEFORE INSERT ON billing_lines
WHEN NEW.line_kind = 'work_report_item' AND NOT EXISTS (SELECT 1 FROM work_report_billing_items i JOIN work_reports w ON w.id = i.report_id
    WHERE i.id = NEW.work_report_billing_item_id AND w.id = NEW.work_report_id AND w.order_id = NEW.order_id)
BEGIN SELECT RAISE(ABORT, 'calight_billing_invalid'); END;

-- Vorbereiten reserviert: keine Position über ihre abrechenbare Menge hinaus (auch bei gleichzeitigen Vorgängen).
CREATE TRIGGER billings_work_report_capacity BEFORE UPDATE OF status ON billings
WHEN NEW.status = 'prepared' AND OLD.status = 'draft' AND EXISTS (
    SELECT 1 FROM billing_lines own JOIN work_report_billing_items i ON i.id = own.work_report_billing_item_id JOIN work_reports w ON w.id = i.report_id
    WHERE own.billing_id = NEW.id AND own.line_kind = 'work_report_item' AND (
        w.status <> 'processed'
        OR (SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l JOIN billings b ON b.id = l.billing_id
            WHERE l.work_report_billing_item_id = i.id AND l.line_kind = 'work_report_item' AND (b.status IN ('prepared', 'booked') OR b.id = NEW.id))
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_allocations a WHERE a.work_report_billing_item_id = i.id)
        > (CASE WHEN COALESCE(i.billing_mode, w.billing_mode) IN ('effort', 'flat') THEN CAST(COALESCE(i.billable_quantity, i.quantity) AS REAL) ELSE 0 END) + 0.0005))
BEGIN SELECT RAISE(ABORT, 'calight_work_report_overbilled'); END;

-- Reservierte oder abgerechnete Bewertungen: nicht wieder öffnen, ändern oder löschen.
CREATE TRIGGER work_reports_billed_reopen BEFORE UPDATE OF status ON work_reports
WHEN OLD.status = 'processed' AND NEW.status <> 'processed' AND NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (
    EXISTS (SELECT 1 FROM billing_lines l JOIN billings b ON b.id = l.billing_id
        WHERE l.work_report_id = OLD.id AND l.line_kind = 'work_report_item' AND b.status IN ('prepared', 'booked'))
    OR EXISTS (SELECT 1 FROM billing_allocations a WHERE a.work_report_id = OLD.id))
BEGIN SELECT RAISE(ABORT, 'calight_work_report_billed'); END;

CREATE TRIGGER work_reports_billed_mode BEFORE UPDATE OF billing_mode ON work_reports
WHEN NEW.billing_mode IS NOT OLD.billing_mode AND NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (
    EXISTS (SELECT 1 FROM billing_lines l JOIN billings b ON b.id = l.billing_id
        WHERE l.work_report_id = OLD.id AND l.line_kind = 'work_report_item' AND b.status IN ('prepared', 'booked'))
    OR EXISTS (SELECT 1 FROM billing_allocations a WHERE a.work_report_id = OLD.id))
BEGIN SELECT RAISE(ABORT, 'calight_work_report_billed'); END;

CREATE TRIGGER work_report_billing_items_billed_update BEFORE UPDATE ON work_report_billing_items
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (
    EXISTS (SELECT 1 FROM billing_lines l JOIN billings b ON b.id = l.billing_id
        WHERE l.work_report_billing_item_id = OLD.id AND l.line_kind = 'work_report_item' AND b.status IN ('prepared', 'booked'))
    OR EXISTS (SELECT 1 FROM billing_allocations a WHERE a.work_report_billing_item_id = OLD.id))
BEGIN SELECT RAISE(ABORT, 'calight_work_report_billed'); END;

CREATE TRIGGER work_report_billing_items_billed_delete BEFORE DELETE ON work_report_billing_items
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (
    EXISTS (SELECT 1 FROM billing_lines l JOIN billings b ON b.id = l.billing_id
        WHERE l.work_report_billing_item_id = OLD.id AND l.line_kind = 'work_report_item' AND b.status IN ('prepared', 'booked'))
    OR EXISTS (SELECT 1 FROM billing_allocations a WHERE a.work_report_billing_item_id = OLD.id))
BEGIN SELECT RAISE(ABORT, 'calight_work_report_billed'); END;
