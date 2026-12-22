-- Phase 5.5.4: Nachträgliche Leistungszuordnung für Aufmaß- und Vertragspositionen und bewusster
-- Abschluss der Leistungszuordnung (docs/BILLING_MEASUREMENT_CONCEPT.md, Abschnitt 23).
--
-- 1. billing_position_allocations – Schwestertabelle zu billing_allocations (Rapporte, 0069) für
--    Vertragspositionen [D12]. Eine Zeile je Aufmaßbeitrag (Ursprungsaufmaß und Position) bzw. je
--    Position „nach Vertrag“ (ohne Aufmaß): Preisgrundlage (Vertrag oder Mengenentscheidung), Menge,
--    Einheitspreis, Betrag und anteiliger Nachlass der Quelle (Vorzeichen wie die Nachlasszeile).
--    Die Zeile ist zugleich ihr eigener Aufmaßanteil; billing_measurement_shares bleibt unverändert.
--    Aufheben ist eine begründete Gegenbuchung (direction = 'reverse') mit gleichen Werten.
-- 2. billings.assignment_completed_at / _by_user_id – der Anwender bestätigt bewusst, dass die
--    Leistungszuordnung einer erfassten Rechnung vollständig ist (auch mit Betragsabweichung). Ohne
--    Bestätigung gilt eine Zuordnung unterhalb des Rechnungsbetrags als noch offen.
-- 3. Absicherungen (zusätzlich zur exakten Dienstprüfung unter BEGIN IMMEDIATE): Zuordnungen nur zu
--    erfassten Basisbelegen desselben Auftrags, Aufmaßbeiträge nur aus abgeschlossenen Aufmaßen, nie über
--    die aufgemessene Menge (alle Quellen: Belegzeilen, Zuordnungen, Freigaben); Aufheben nur, soweit
--    nicht bereits durch eine Korrektur freigegeben, und nicht bei abgeschlossenem Auftrag.
-- 4. Die Kapazitäts- und Freigabetrigger aus 0074/0075 werden um die Zuordnungen erweitert (gleiche
--    Namen, gleiche Fehlercodes). Bestehende Belege, Zeilen, Anteile, Freigaben und Rapportzuordnungen
--    werden nicht verändert.

ALTER TABLE billings ADD COLUMN assignment_completed_at TEXT;
ALTER TABLE billings ADD COLUMN assignment_completed_by_user_id TEXT REFERENCES users(id);

CREATE TABLE billing_position_allocations (
    id TEXT PRIMARY KEY,
    billing_id TEXT NOT NULL,
    order_id TEXT NOT NULL,
    target_source_type TEXT NOT NULL CHECK (target_source_type IN ('order', 'addendum')),
    target_source_id TEXT NOT NULL,
    target_node_id TEXT NOT NULL,
    quantity_decision_id TEXT,
    pricing_basis TEXT NOT NULL CHECK (pricing_basis IN ('measured', 'contract')),
    -- Aufmaßbeitrag (Ursprungsaufmaß); nur bei Preisgrundlage „nach Aufmaß“.
    measurement_id TEXT,
    direction TEXT NOT NULL CHECK (direction IN ('allocate', 'reverse')),
    reverses_allocation_id TEXT UNIQUE,
    quantity TEXT NOT NULL CHECK (CAST(quantity AS REAL) > 0),
    unit_price TEXT NOT NULL,
    amount TEXT NOT NULL CHECK (CAST(amount AS REAL) >= 0),
    discount_amount TEXT NOT NULL DEFAULT '0.00',
    description TEXT NOT NULL DEFAULT '',
    unit TEXT NOT NULL DEFAULT '',
    reason TEXT NOT NULL DEFAULT '',
    user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (billing_id) REFERENCES billings(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (measurement_id) REFERENCES measurements(id) ON DELETE RESTRICT,
    -- Ohne RESTRICT: Prüfung am Anweisungsende, damit die Systembereinigung beide Zeilen gemeinsam entfernen kann.
    FOREIGN KEY (reverses_allocation_id) REFERENCES billing_position_allocations(id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK ((pricing_basis = 'measured') = (measurement_id IS NOT NULL)),
    CHECK ((direction = 'reverse') = (reverses_allocation_id IS NOT NULL)),
    CHECK (direction <> 'reverse' OR trim(reason) <> '')
);
CREATE INDEX idx_billing_position_allocations_billing ON billing_position_allocations(billing_id, created_at);
CREATE INDEX idx_billing_position_allocations_order ON billing_position_allocations(order_id);
CREATE INDEX idx_billing_position_allocations_target ON billing_position_allocations(target_source_type, target_source_id, target_node_id);
CREATE INDEX idx_billing_position_allocations_measurement ON billing_position_allocations(measurement_id, target_source_type, target_source_id, target_node_id);

-- Zuordnungen nur zu erfassten Rechnungen bzw. Auftraggebergutschriften desselben Auftrags; Aufmaßbeiträge
-- nur aus abgeschlossenen Aufmaßen des Auftrags; „nach Vertrag“ nur ohne abgeschlossenes Aufmaß der Position;
-- abweichender Preis nur aus einer wirksamen Mengenentscheidung derselben Position mit genau diesem Preis.
CREATE TRIGGER billing_position_allocations_insert BEFORE INSERT ON billing_position_allocations
WHEN NOT EXISTS (SELECT 1 FROM billings b WHERE b.id = NEW.billing_id AND b.status = 'booked' AND b.order_id = NEW.order_id
        AND b.kind IN ('invoice', 'partial', 'final', 'replacement', 'client_credit'))
    OR (NEW.measurement_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM measurements m WHERE m.id = NEW.measurement_id AND m.order_id = NEW.order_id AND m.status = 'completed'))
    OR (NEW.direction = 'allocate' AND NEW.pricing_basis = 'contract' AND EXISTS (SELECT 1 FROM measurement_items i JOIN measurements m ON m.id = i.measurement_id
        WHERE m.order_id = NEW.order_id AND m.status = 'completed'
            AND i.source_type = NEW.target_source_type AND i.source_id = NEW.target_source_id AND i.node_id = NEW.target_node_id))
    OR (NEW.direction = 'allocate' AND NEW.quantity_decision_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM order_quantity_decisions d WHERE d.id = NEW.quantity_decision_id AND d.order_id = NEW.order_id
            AND d.kind = 'overrun' AND d.decision = 'deviating_price' AND d.unit_price = NEW.unit_price
            AND d.target_source_type = NEW.target_source_type AND d.target_source_id = NEW.target_source_id AND d.target_node_id = NEW.target_node_id
            AND NOT EXISTS (SELECT 1 FROM order_quantity_decisions s WHERE s.supersedes_id = d.id)))
BEGIN SELECT RAISE(ABORT, 'calight_billing_allocation_invalid'); END;

-- Gegenbuchung nur zur eigenen Zuordnung mit gleichen Werten.
CREATE TRIGGER billing_position_allocations_reverse BEFORE INSERT ON billing_position_allocations
WHEN NEW.direction = 'reverse' AND NOT EXISTS (SELECT 1 FROM billing_position_allocations a WHERE a.id = NEW.reverses_allocation_id
    AND a.direction = 'allocate' AND a.billing_id = NEW.billing_id AND a.order_id = NEW.order_id
    AND a.target_source_type = NEW.target_source_type AND a.target_source_id = NEW.target_source_id AND a.target_node_id = NEW.target_node_id
    AND a.quantity_decision_id IS NEW.quantity_decision_id AND a.measurement_id IS NEW.measurement_id AND a.pricing_basis = NEW.pricing_basis
    AND a.quantity = NEW.quantity AND a.amount = NEW.amount AND a.discount_amount = NEW.discount_amount)
BEGIN SELECT RAISE(ABORT, 'calight_billing_allocation_invalid'); END;

-- Aufheben macht Leistung wieder abrechenbar: wie jede Freigabe nicht bei abgeschlossenem Auftrag.
CREATE TRIGGER billing_position_allocations_reverse_closed BEFORE INSERT ON billing_position_allocations
WHEN NEW.direction = 'reverse' AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

-- Aufheben höchstens, soweit die Menge des Belegs nicht bereits durch eine Korrektur freigegeben ist
-- (je Position und Preisgrundlage sowie je Aufmaßbeitrag).
CREATE TRIGGER billing_position_allocations_reverse_released BEFORE INSERT ON billing_position_allocations
WHEN NEW.direction = 'reverse' AND (
    (SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l
        WHERE l.billing_id = NEW.billing_id AND l.line_kind = 'position' AND l.effect = 'billed'
            AND l.target_source_type = NEW.target_source_type AND l.target_source_id = NEW.target_source_id AND l.target_node_id = NEW.target_node_id
            AND l.quantity_decision_id IS NEW.quantity_decision_id)
    + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
        FROM billing_position_allocations a WHERE a.billing_id = NEW.billing_id
            AND a.target_source_type = NEW.target_source_type AND a.target_source_id = NEW.target_source_id AND a.target_node_id = NEW.target_node_id
            AND a.quantity_decision_id IS NEW.quantity_decision_id)
    - CAST(NEW.quantity AS REAL)
    < (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
        FROM billing_releases r WHERE r.source_billing_id = NEW.billing_id AND r.target_kind = 'position'
            AND r.target_source_type = NEW.target_source_type AND r.target_source_id = NEW.target_source_id AND r.target_node_id = NEW.target_node_id
            AND r.quantity_decision_id IS NEW.quantity_decision_id) - 0.0005
    OR (NEW.measurement_id IS NOT NULL AND
        (SELECT COALESCE(SUM(CAST(s.quantity AS REAL)), 0) FROM billing_measurement_shares s JOIN billing_lines l ON l.id = s.billing_line_id
            WHERE l.billing_id = NEW.billing_id AND s.measurement_id = NEW.measurement_id
                AND s.source_type = NEW.target_source_type AND s.source_id = NEW.target_source_id AND s.node_id = NEW.target_node_id)
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_position_allocations a WHERE a.billing_id = NEW.billing_id AND a.measurement_id = NEW.measurement_id
                AND a.target_source_type = NEW.target_source_type AND a.target_source_id = NEW.target_source_id AND a.target_node_id = NEW.target_node_id)
        - CAST(NEW.quantity AS REAL)
        < (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(s.quantity AS REAL) ELSE -CAST(s.quantity AS REAL) END), 0)
            FROM billing_measurement_shares s JOIN billing_releases r ON r.id = s.release_id
            WHERE r.source_billing_id = NEW.billing_id AND s.measurement_id = NEW.measurement_id
                AND s.source_type = NEW.target_source_type AND s.source_id = NEW.target_source_id AND s.node_id = NEW.target_node_id) - 0.0005))
BEGIN SELECT RAISE(ABORT, 'calight_billing_overcorrected'); END;

-- Keine Zuordnung über die aufgemessene Menge eines Beitrags hinaus (Belegzeilen vorbereiteter und erfasster
-- Belege, Zuordnungen und Freigaben) bzw. über die Menge einer Mengenentscheidung zu abweichendem Preis.
CREATE TRIGGER billing_position_allocations_capacity BEFORE INSERT ON billing_position_allocations
WHEN NEW.direction = 'allocate' AND (
    (NEW.measurement_id IS NOT NULL AND CAST(NEW.quantity AS REAL)
        + (SELECT COALESCE(SUM(CAST(s.quantity AS REAL)), 0) FROM billing_measurement_shares s
            JOIN billing_lines l ON l.id = s.billing_line_id JOIN billings b ON b.id = l.billing_id
            WHERE s.measurement_id = NEW.measurement_id AND s.source_type = NEW.target_source_type AND s.source_id = NEW.target_source_id
                AND s.node_id = NEW.target_node_id AND b.status IN ('prepared', 'booked'))
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_position_allocations a WHERE a.measurement_id = NEW.measurement_id
                AND a.target_source_type = NEW.target_source_type AND a.target_source_id = NEW.target_source_id AND a.target_node_id = NEW.target_node_id)
        - (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(s.quantity AS REAL) ELSE -CAST(s.quantity AS REAL) END), 0)
            FROM billing_measurement_shares s JOIN billing_releases r ON r.id = s.release_id
            WHERE s.measurement_id = NEW.measurement_id AND s.source_type = NEW.target_source_type AND s.source_id = NEW.target_source_id
                AND s.node_id = NEW.target_node_id)
        > (SELECT COALESCE(SUM(CAST(i.quantity AS REAL)), 0) FROM measurement_items i JOIN measurements m ON m.id = i.measurement_id
            WHERE m.status = 'completed' AND (m.id = NEW.measurement_id OR m.correction_of_id = NEW.measurement_id)
                AND i.source_type = NEW.target_source_type AND i.source_id = NEW.target_source_id AND i.node_id = NEW.target_node_id) + 0.0005)
    OR (NEW.quantity_decision_id IS NOT NULL AND CAST(NEW.quantity AS REAL)
        + (SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l JOIN billings b ON b.id = l.billing_id
            WHERE l.quantity_decision_id = NEW.quantity_decision_id AND l.line_kind = 'position' AND l.effect = 'billed' AND b.status IN ('prepared', 'booked'))
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_position_allocations a WHERE a.quantity_decision_id = NEW.quantity_decision_id)
        - (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
            FROM billing_releases r WHERE r.quantity_decision_id = NEW.quantity_decision_id AND r.target_kind = 'position')
        > (SELECT CAST(d.quantity AS REAL) FROM order_quantity_decisions d WHERE d.id = NEW.quantity_decision_id) + 0.0005))
BEGIN SELECT RAISE(ABORT, 'calight_position_overbilled'); END;

CREATE TRIGGER billing_position_allocations_no_update BEFORE UPDATE ON billing_position_allocations
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billing_position_allocations_no_delete BEFORE DELETE ON billing_position_allocations
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

-- Abschluss der Leistungszuordnung nur an erfassten Basisbelegen (kein Abschlag, keine Korrektur).
CREATE TRIGGER billings_assignment_completed BEFORE UPDATE OF assignment_completed_at ON billings
WHEN NEW.assignment_completed_at IS NOT NULL AND (NEW.status <> 'booked' OR NEW.kind NOT IN ('invoice', 'partial', 'final', 'replacement', 'client_credit'))
BEGIN SELECT RAISE(ABORT, 'calight_billing_invalid'); END;

-- Vorbereiten bzw. direktes Buchen (ersetzt 0074): Zuordnungen belasten Aufmaßbeiträge und Mengenentscheidungen wie Belegzeilen.
DROP TRIGGER billings_position_capacity;
CREATE TRIGGER billings_position_capacity BEFORE UPDATE OF status ON billings
WHEN OLD.status = 'draft' AND NEW.status IN ('prepared', 'booked') AND EXISTS (
    SELECT 1 FROM billing_lines own WHERE own.billing_id = NEW.id AND own.line_kind = 'position' AND own.effect = 'billed' AND (
        (own.pricing_basis = 'measured' AND abs(CAST(own.quantity AS REAL)
            - (SELECT COALESCE(SUM(CAST(s.quantity AS REAL)), 0) FROM billing_measurement_shares s WHERE s.billing_line_id = own.id)) > 0.0005)
        OR (own.pricing_basis = 'contract' AND EXISTS (SELECT 1 FROM measurement_items i JOIN measurements m ON m.id = i.measurement_id
            WHERE m.order_id = own.order_id AND m.status = 'completed'
                AND i.source_type = own.target_source_type AND i.source_id = own.target_source_id AND i.node_id = own.target_node_id))
        OR (own.quantity_decision_id IS NOT NULL AND
            (SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l JOIN billings b ON b.id = l.billing_id
                WHERE l.quantity_decision_id = own.quantity_decision_id AND l.line_kind = 'position' AND l.effect = 'billed'
                    AND (b.status IN ('prepared', 'booked') OR b.id = NEW.id))
            + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
                FROM billing_position_allocations a WHERE a.quantity_decision_id = own.quantity_decision_id)
            - (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
                FROM billing_releases r WHERE r.quantity_decision_id = own.quantity_decision_id AND r.target_kind = 'position')
            > (SELECT CAST(d.quantity AS REAL) FROM order_quantity_decisions d WHERE d.id = own.quantity_decision_id) + 0.0005)
        OR EXISTS (SELECT 1 FROM billing_measurement_shares mine WHERE mine.billing_line_id = own.id AND
            (SELECT COALESCE(SUM(CAST(s.quantity AS REAL)), 0) FROM billing_measurement_shares s
                JOIN billing_lines l ON l.id = s.billing_line_id JOIN billings b ON b.id = l.billing_id
                WHERE s.measurement_id = mine.measurement_id AND s.source_type = mine.source_type AND s.source_id = mine.source_id
                    AND s.node_id = mine.node_id AND (b.status IN ('prepared', 'booked') OR b.id = NEW.id))
            + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
                FROM billing_position_allocations a WHERE a.measurement_id = mine.measurement_id AND a.target_source_type = mine.source_type
                    AND a.target_source_id = mine.source_id AND a.target_node_id = mine.node_id)
            - (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(s.quantity AS REAL) ELSE -CAST(s.quantity AS REAL) END), 0)
                FROM billing_measurement_shares s JOIN billing_releases r ON r.id = s.release_id
                WHERE s.measurement_id = mine.measurement_id AND s.source_type = mine.source_type AND s.source_id = mine.source_id AND s.node_id = mine.node_id)
            > (SELECT COALESCE(SUM(CAST(i.quantity AS REAL)), 0) FROM measurement_items i JOIN measurements m ON m.id = i.measurement_id
                WHERE m.status = 'completed' AND (m.id = mine.measurement_id OR m.correction_of_id = mine.measurement_id)
                    AND i.source_type = mine.source_type AND i.source_id = mine.source_id AND i.node_id = mine.node_id) + 0.0005)))
BEGIN SELECT RAISE(ABORT, 'calight_position_overbilled'); END;

-- Freigaben (ersetzt 0075): Positionsverbrauch des Ursprungsbelegs umfasst seine Zuordnungen.
DROP TRIGGER billing_releases_position_limit;
CREATE TRIGGER billing_releases_position_limit BEFORE INSERT ON billing_releases
WHEN NEW.target_kind = 'position' AND (
    (NEW.direction = 'release' AND CAST(NEW.quantity AS REAL)
        + (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
            FROM billing_releases r WHERE r.source_billing_id = NEW.source_billing_id AND r.target_kind = 'position'
                AND r.target_source_type = NEW.target_source_type AND r.target_source_id = NEW.target_source_id AND r.target_node_id = NEW.target_node_id
                AND r.quantity_decision_id IS NEW.quantity_decision_id)
        > (SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l
            WHERE l.billing_id = NEW.source_billing_id AND l.line_kind = 'position' AND l.effect = 'billed'
                AND l.target_source_type = NEW.target_source_type AND l.target_source_id = NEW.target_source_id AND l.target_node_id = NEW.target_node_id
                AND l.quantity_decision_id IS NEW.quantity_decision_id)
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_position_allocations a WHERE a.billing_id = NEW.source_billing_id
                AND a.target_source_type = NEW.target_source_type AND a.target_source_id = NEW.target_source_id AND a.target_node_id = NEW.target_node_id
                AND a.quantity_decision_id IS NEW.quantity_decision_id)
        + 0.0005)
    OR (NEW.direction = 'rebill' AND CAST(NEW.quantity AS REAL)
        > (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
            FROM billing_releases r WHERE r.source_billing_id = NEW.source_billing_id AND r.target_kind = 'position'
                AND r.target_source_type = NEW.target_source_type AND r.target_source_id = NEW.target_source_id AND r.target_node_id = NEW.target_node_id
                AND r.quantity_decision_id IS NEW.quantity_decision_id)
        + 0.0005))
BEGIN SELECT RAISE(ABORT, 'calight_billing_overcorrected'); END;

DROP TRIGGER billing_measurement_shares_release_limit;
CREATE TRIGGER billing_measurement_shares_release_limit BEFORE INSERT ON billing_measurement_shares
WHEN NEW.release_id IS NOT NULL AND EXISTS (SELECT 1 FROM billing_releases nr WHERE nr.id = NEW.release_id AND (
    (nr.direction = 'release' AND CAST(NEW.quantity AS REAL)
        + (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(s.quantity AS REAL) ELSE -CAST(s.quantity AS REAL) END), 0)
            FROM billing_measurement_shares s JOIN billing_releases r ON r.id = s.release_id
            WHERE r.source_billing_id = nr.source_billing_id AND s.measurement_id = NEW.measurement_id
                AND s.source_type = NEW.source_type AND s.source_id = NEW.source_id AND s.node_id = NEW.node_id)
        > (SELECT COALESCE(SUM(CAST(s.quantity AS REAL)), 0) FROM billing_measurement_shares s JOIN billing_lines l ON l.id = s.billing_line_id
            WHERE l.billing_id = nr.source_billing_id AND s.measurement_id = NEW.measurement_id
                AND s.source_type = NEW.source_type AND s.source_id = NEW.source_id AND s.node_id = NEW.node_id)
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_position_allocations a WHERE a.billing_id = nr.source_billing_id AND a.measurement_id = NEW.measurement_id
                AND a.target_source_type = NEW.source_type AND a.target_source_id = NEW.source_id AND a.target_node_id = NEW.node_id)
        + 0.0005)
    OR (nr.direction = 'rebill' AND CAST(NEW.quantity AS REAL)
        > (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(s.quantity AS REAL) ELSE -CAST(s.quantity AS REAL) END), 0)
            FROM billing_measurement_shares s JOIN billing_releases r ON r.id = s.release_id
            WHERE r.source_billing_id = nr.source_billing_id AND s.measurement_id = NEW.measurement_id
                AND s.source_type = NEW.source_type AND s.source_id = NEW.source_id AND s.node_id = NEW.node_id)
        + 0.0005)))
BEGIN SELECT RAISE(ABORT, 'calight_billing_overcorrected'); END;

DROP TRIGGER billing_measurement_shares_rebill_capacity;
CREATE TRIGGER billing_measurement_shares_rebill_capacity BEFORE INSERT ON billing_measurement_shares
WHEN NEW.release_id IS NOT NULL AND EXISTS (SELECT 1 FROM billing_releases nr WHERE nr.id = NEW.release_id AND nr.direction = 'rebill')
    AND CAST(NEW.quantity AS REAL)
        + (SELECT COALESCE(SUM(CAST(s.quantity AS REAL)), 0) FROM billing_measurement_shares s
            JOIN billing_lines l ON l.id = s.billing_line_id JOIN billings b ON b.id = l.billing_id
            WHERE s.measurement_id = NEW.measurement_id AND s.source_type = NEW.source_type AND s.source_id = NEW.source_id AND s.node_id = NEW.node_id
                AND b.status IN ('prepared', 'booked'))
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_position_allocations a WHERE a.measurement_id = NEW.measurement_id
                AND a.target_source_type = NEW.source_type AND a.target_source_id = NEW.source_id AND a.target_node_id = NEW.node_id)
        - (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(s.quantity AS REAL) ELSE -CAST(s.quantity AS REAL) END), 0)
            FROM billing_measurement_shares s JOIN billing_releases r ON r.id = s.release_id
            WHERE s.measurement_id = NEW.measurement_id AND s.source_type = NEW.source_type AND s.source_id = NEW.source_id AND s.node_id = NEW.node_id)
        > (SELECT COALESCE(SUM(CAST(i.quantity AS REAL)), 0) FROM measurement_items i JOIN measurements m ON m.id = i.measurement_id
            WHERE m.status = 'completed' AND (m.id = NEW.measurement_id OR m.correction_of_id = NEW.measurement_id)
                AND i.source_type = NEW.source_type AND i.source_id = NEW.source_id AND i.node_id = NEW.node_id) + 0.0005
BEGIN SELECT RAISE(ABORT, 'calight_position_overbilled'); END;
