-- Phase 5.5.1: Kaufmännische Mengenentscheidungen je Vertragsposition
-- (docs/BILLING_MEASUREMENT_CONCEPT.md, Abschnitte 4 und 5.1).
--
-- 1. order_quantity_decisions – nur hinzufügbare Entscheidungen zu Mehrmengen, Mindermengen bzw.
--    entfallenen Leistungen und zur Beauftragung von Alternativpositionen. Eine Änderung ist eine neue
--    Entscheidung, die die vorherige ausdrücklich ablöst (supersedes_id, genau eine Nachfolgerin).
--    Die technische Mehrmengenbestätigung im Aufmaß (measurement_items.overrun_confirmed) bleibt
--    unverändert und ist keine kaufmännische Anerkennung; bestehende Mehrmengen gelten als ungeklärt.
--    after_measurement_id ordnet die Entscheidung in die Folge der abgeschlossenen Aufmaße ein
--    (letztes abgeschlossenes Aufmaß des Auftrags beim Entscheiden), damit spätere Korrekturen und
--    neue Leistungen eindeutig vor- oder nachgelagert sind. basis_quantity ist die damals ausgeführte
--    Menge der Position (Nachvollziehbarkeit).
-- 2. billing_lines.quantity_decision_id – kennzeichnet Belegzeilen, die eine Mehrmengenentscheidung
--    betreffen (ab 5.5.1: Ausbuchung „nicht berechnen“; ab 5.5.2: Abrechnung aus dem Mehrmengentopf).
--    Ohne Fremdschlüssel, weil Ausbuchung und Entscheidung in derselben Transaktion entstehen.
--
-- Es werden keine bestehenden Daten verändert oder angelegt.

CREATE TABLE order_quantity_decisions (
    id TEXT PRIMARY KEY,
    order_id TEXT NOT NULL,
    target_source_type TEXT NOT NULL CHECK (target_source_type IN ('order', 'addendum')),
    target_source_id TEXT NOT NULL,
    target_node_id TEXT NOT NULL,
    position_number TEXT NOT NULL,
    short_text TEXT NOT NULL,
    unit TEXT NOT NULL,
    contract_unit_price TEXT NOT NULL,
    kind TEXT NOT NULL CHECK (kind IN ('overrun', 'shortfall', 'alternative')),
    decision TEXT NOT NULL,
    quantity TEXT,
    unit_price TEXT,
    basis_quantity TEXT NOT NULL,
    after_measurement_id TEXT,
    change_order_id TEXT,
    addendum_id TEXT,
    addendum_node_id TEXT,
    write_off_billing_id TEXT,
    measurement_id TEXT,
    agreement_reference TEXT NOT NULL DEFAULT '',
    reason TEXT NOT NULL DEFAULT '',
    supersedes_id TEXT UNIQUE,
    user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (after_measurement_id) REFERENCES measurements(id) ON DELETE RESTRICT,
    FOREIGN KEY (measurement_id) REFERENCES measurements(id) ON DELETE RESTRICT,
    FOREIGN KEY (change_order_id) REFERENCES offers(id) ON DELETE RESTRICT,
    FOREIGN KEY (addendum_id) REFERENCES order_addenda(id) ON DELETE RESTRICT,
    FOREIGN KEY (write_off_billing_id) REFERENCES billings(id) ON DELETE RESTRICT,
    FOREIGN KEY (supersedes_id) REFERENCES order_quantity_decisions(id) ON DELETE RESTRICT,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK ((kind = 'overrun' AND decision IN ('contract_price', 'deviating_price', 'addendum', 'not_charged', 'pending', 'withdrawn'))
        OR (kind = 'shortfall' AND decision IN ('execute', 'reduced_complete', 'omitted', 'position_omitted', 'pending'))
        OR (kind = 'alternative' AND decision IN ('commissioned', 'withdrawn'))),
    -- Menge: Pflicht und positiv, außer bei Aufhebung, „noch auszuführen“ und Beauftragung.
    CHECK ((decision IN ('withdrawn', 'execute', 'commissioned') AND quantity IS NULL)
        OR (decision NOT IN ('withdrawn', 'execute', 'commissioned') AND quantity IS NOT NULL AND CAST(quantity AS REAL) > 0)),
    CHECK ((decision = 'deviating_price') = (unit_price IS NOT NULL)),
    CHECK (unit_price IS NULL OR CAST(unit_price AS REAL) >= 0),
    CHECK (decision = 'addendum' OR (change_order_id IS NULL AND addendum_id IS NULL AND addendum_node_id IS NULL)),
    CHECK ((addendum_id IS NULL) = (addendum_node_id IS NULL)),
    CHECK ((decision = 'not_charged') = (write_off_billing_id IS NOT NULL)),
    CHECK (decision <> 'withdrawn' OR supersedes_id IS NOT NULL),
    CHECK (decision IN ('contract_price', 'execute', 'commissioned') OR trim(reason) <> ''),
    CHECK (supersedes_id IS NULL OR supersedes_id <> id)
);
CREATE INDEX idx_order_quantity_decisions_order ON order_quantity_decisions(order_id, created_at);
CREATE INDEX idx_order_quantity_decisions_target ON order_quantity_decisions(target_source_type, target_source_id, target_node_id);
CREATE INDEX idx_order_quantity_decisions_write_off ON order_quantity_decisions(write_off_billing_id);

-- Unveränderlich; gelöscht wird nur über die Systembereinigung.
CREATE TRIGGER order_quantity_decisions_no_update BEFORE UPDATE ON order_quantity_decisions
BEGIN SELECT RAISE(ABORT, 'calight_quantity_decision_immutable'); END;

CREATE TRIGGER order_quantity_decisions_no_delete BEFORE DELETE ON order_quantity_decisions
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_quantity_decision_immutable'); END;

-- Kaufmännisch abgeschlossene Aufträge: keine neuen Entscheidungen (Wiedereröffnung erforderlich).
CREATE TRIGGER order_quantity_decisions_closed BEFORE INSERT ON order_quantity_decisions
WHEN EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

-- Bezüge: Ablösung nur derselben Position und Art; Aufmaße, Nachträge und Ausbuchung desselben Auftrags.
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

ALTER TABLE billing_lines ADD COLUMN quantity_decision_id TEXT;
CREATE INDEX idx_billing_lines_quantity_decision ON billing_lines(quantity_decision_id);
