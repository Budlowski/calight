-- Phase 5.5.5: Nicht berechnen von Aufmaß- und Vertragsleistungen (docs/BILLING_MEASUREMENT_CONCEPT.md, Abschnitt 25).
--
-- Eine Ausbuchung kann jetzt auch Positionsmengen der Vertragspreisgrundlage enthalten (Positionszeilen mit
-- Wirkung „nicht berechnet“, Aufmaßanteile wie bei einer Abrechnung). Diese Mengen gelten als verbraucht.
-- „Ausbuchung aufheben“ gibt sie über Positionsfreigaben wieder frei. Die Freigabegrenze berücksichtigt dafür
-- zusätzlich die nicht berechneten Positionszeilen der Ausbuchung (ohne Mengenentscheidung; nicht berechnete
-- Mehrmengen werden weiterhin über die Mengenentscheidung zurückgenommen).
--
-- Keine neuen Tabellen oder Spalten; bestehende Belege, Zeilen, Anteile und Freigaben bleiben unverändert.

DROP TRIGGER billing_releases_position_limit;
CREATE TRIGGER billing_releases_position_limit BEFORE INSERT ON billing_releases
WHEN NEW.target_kind = 'position' AND (
    (NEW.direction = 'release' AND CAST(NEW.quantity AS REAL)
        + (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
            FROM billing_releases r WHERE r.source_billing_id = NEW.source_billing_id AND r.target_kind = 'position'
                AND r.target_source_type = NEW.target_source_type AND r.target_source_id = NEW.target_source_id AND r.target_node_id = NEW.target_node_id
                AND r.quantity_decision_id IS NEW.quantity_decision_id)
        > (SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l
            WHERE l.billing_id = NEW.source_billing_id AND l.line_kind = 'position'
                AND (l.effect = 'billed' OR (l.effect = 'not_charged' AND l.quantity_decision_id IS NULL
                    AND EXISTS (SELECT 1 FROM billings s WHERE s.id = NEW.source_billing_id AND s.kind = 'write_off')))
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
