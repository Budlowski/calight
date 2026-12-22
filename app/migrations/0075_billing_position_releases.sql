-- Phase 5.5.3: Rechnungskorrekturen und Mengenfreigaben für Vertragspositionen
-- (docs/BILLING_MEASUREMENT_CONCEPT.md, Abschnitt 22).
--
-- 1. billing_releases.discount_amount – anteiliger Nachlass bzw. Aufschlag der Quelle, der mit einer
--    Positionsfreigabe zurückgegeben wird (Vorzeichen wie die Nachlasszeile, Nachlass also negativ).
--    Der freigegebene Leistungswert ist amount + discount_amount. Bestehende Freigaben (Rapporte)
--    tragen keinen Nachlass: 0.00.
-- 2. Positionsfreigaben höchstens bis zum Positionsverbrauch des Ursprungsbelegs (gleiche Position und
--    Preisgrundlage) abzüglich bisheriger Freigaben; Wiederbelastung höchstens bis zur Freigabe.
-- 3. Aufmaßanteile einer Freigabe höchstens bis zu den Anteilen des Ursprungsbelegs am selben
--    Aufmaßbeitrag abzüglich bisher freigegebener Anteile; Wiederbelastung nur, soweit der Beitrag nicht
--    inzwischen erneut reserviert oder abgerechnet ist (kein Doppelverbrauch).
--
-- Alles zusätzlich zur exakten Dienstprüfung unter BEGIN IMMEDIATE. Bestehende Belege, Zeilen, Anteile
-- und Freigaben werden nicht verändert.

ALTER TABLE billing_releases ADD COLUMN discount_amount TEXT NOT NULL DEFAULT '0.00';

CREATE INDEX idx_billing_releases_position ON billing_releases(source_billing_id, target_source_type, target_source_id, target_node_id)
    WHERE target_kind = 'position';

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
        + 0.0005)
    OR (NEW.direction = 'rebill' AND CAST(NEW.quantity AS REAL)
        > (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
            FROM billing_releases r WHERE r.source_billing_id = NEW.source_billing_id AND r.target_kind = 'position'
                AND r.target_source_type = NEW.target_source_type AND r.target_source_id = NEW.target_source_id AND r.target_node_id = NEW.target_node_id
                AND r.quantity_decision_id IS NEW.quantity_decision_id)
        + 0.0005))
BEGIN SELECT RAISE(ABORT, 'calight_billing_overcorrected'); END;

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
        + 0.0005)
    OR (nr.direction = 'rebill' AND CAST(NEW.quantity AS REAL)
        > (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(s.quantity AS REAL) ELSE -CAST(s.quantity AS REAL) END), 0)
            FROM billing_measurement_shares s JOIN billing_releases r ON r.id = s.release_id
            WHERE r.source_billing_id = nr.source_billing_id AND s.measurement_id = NEW.measurement_id
                AND s.source_type = NEW.source_type AND s.source_id = NEW.source_id AND s.node_id = NEW.node_id)
        + 0.0005)))
BEGIN SELECT RAISE(ABORT, 'calight_billing_overcorrected'); END;

CREATE TRIGGER billing_measurement_shares_rebill_capacity BEFORE INSERT ON billing_measurement_shares
WHEN NEW.release_id IS NOT NULL AND EXISTS (SELECT 1 FROM billing_releases nr WHERE nr.id = NEW.release_id AND nr.direction = 'rebill')
    AND CAST(NEW.quantity AS REAL)
        + (SELECT COALESCE(SUM(CAST(s.quantity AS REAL)), 0) FROM billing_measurement_shares s
            JOIN billing_lines l ON l.id = s.billing_line_id JOIN billings b ON b.id = l.billing_id
            WHERE s.measurement_id = NEW.measurement_id AND s.source_type = NEW.source_type AND s.source_id = NEW.source_id AND s.node_id = NEW.node_id
                AND b.status IN ('prepared', 'booked'))
        - (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(s.quantity AS REAL) ELSE -CAST(s.quantity AS REAL) END), 0)
            FROM billing_measurement_shares s JOIN billing_releases r ON r.id = s.release_id
            WHERE s.measurement_id = NEW.measurement_id AND s.source_type = NEW.source_type AND s.source_id = NEW.source_id AND s.node_id = NEW.node_id)
        > (SELECT COALESCE(SUM(CAST(i.quantity AS REAL)), 0) FROM measurement_items i JOIN measurements m ON m.id = i.measurement_id
            WHERE m.status = 'completed' AND (m.id = NEW.measurement_id OR m.correction_of_id = NEW.measurement_id)
                AND i.source_type = NEW.source_type AND i.source_id = NEW.source_id AND i.node_id = NEW.node_id) + 0.0005
BEGIN SELECT RAISE(ABORT, 'calight_position_overbilled'); END;
