-- Phase 5.5.2: Abrechnung aus Aufmaßen, Teilmengen, kumulierte Abrechnung und gemischte Leistungsquellen
-- (docs/BILLING_MEASUREMENT_CONCEPT.md, Abschnitte 5.2, 5.4, 5.5 und 18).
--
-- 1. measurements.completion_sequence – eindeutige, dauerhafte Abschlussfolge. Bisher wurde bei gleichem
--    Abschlusszeitpunkt (Sekundenauflösung) nach Länge und Text der Aufmaßnummer geordnet; das hängt vom
--    Nummernformat ab. Die Folge wird für bestehende Aufmaße genau in dieser bisherigen Reihenfolge
--    vergeben (historische Reihenfolgen und Bewertungen bleiben unverändert) und bei jedem neuen
--    Abschluss fortlaufend vergeben.
-- 2. billing_lines.pricing_basis – Herkunft einer Positionszeile: 'measured' (aus Aufmaßbeiträgen, mit
--    Anteilen) oder 'contract' (nach Vertrag ohne Aufmaß, D6). billing_lines.quantity_decision_id (0073)
--    kennzeichnet ab jetzt auch Abrechnungszeilen einer Mehrmenge zu abweichendem Einheitspreis.
--    Nachlass bzw. Aufschlag einer Quelle: Zeile 'amount_correction' mit Quelle, ohne Knoten.
-- 3. billing_measurement_shares – Aufmaßanteile je Positionszeile (bzw. später je Freigabe): welcher
--    Aufmaßbeitrag (Ursprungsaufmaß und Position, Korrekturen eingerechnet) wie viel einer Zeile trägt.
--    Anteile gehören zum Inhalt der Zeile: veränderbar nur im Entwurf, danach unveränderlich.
-- 4. billing_releases.quantity_decision_id – Freigaben einer Vertragsposition treffen denselben
--    Mengentopf wie die freigegebene Zeile (Dienstfreigabe folgt mit den Positionskorrekturen).
-- 5. billings.cumulative_net_total / cumulative_previous_net_total – strukturierte Angaben einer extern
--    kumuliert gestellten Rechnung (D11). Erlös bleibt ausschließlich external_net_total.
-- 6. Absicherungen (zusätzlich zur exakten Dienstprüfung unter BEGIN IMMEDIATE): Anteile nur aus
--    abgeschlossenen Aufmaßen desselben Auftrags, Summe der Anteile = Zeilenmenge, keine Abrechnung
--    eines Aufmaßbeitrags über seine Menge, „nach Vertrag“ nur ohne abgeschlossenes Aufmaß, Mehrmengen
--    zu abweichendem Preis nur aus einer wirksamen Entscheidung mit ihrem Preis und ihrer Menge.
--
-- Bestehende Belege, Zeilen, Aufmaße und Beträge werden nicht verändert (nur die neue Spalte
-- completion_sequence wird für abgeschlossene Aufmaße gefüllt).

ALTER TABLE measurements ADD COLUMN completion_sequence INTEGER;
UPDATE measurements SET completion_sequence = (
    SELECT ranked.sequence FROM (
        SELECT id, ROW_NUMBER() OVER (ORDER BY completed_at, length(measurement_number), measurement_number, id) AS sequence
        FROM measurements WHERE status = 'completed'
    ) ranked WHERE ranked.id = measurements.id
) WHERE status = 'completed';
CREATE UNIQUE INDEX idx_measurements_completion_sequence ON measurements(completion_sequence) WHERE completion_sequence IS NOT NULL;

-- Abgeschlossene Aufmaße tragen immer eine Abschlussfolge; sie ändert sich danach nicht mehr.
CREATE TRIGGER measurements_completion_sequence BEFORE UPDATE OF status ON measurements
WHEN NEW.status = 'completed' AND OLD.status <> 'completed' AND NEW.completion_sequence IS NULL
BEGIN SELECT RAISE(ABORT, 'calight_measurement_sequence_missing'); END;

CREATE TRIGGER measurements_completion_sequence_fixed BEFORE UPDATE OF completion_sequence ON measurements
WHEN OLD.completion_sequence IS NOT NULL AND NEW.completion_sequence IS NOT OLD.completion_sequence
    AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_measurement_sequence_missing'); END;

ALTER TABLE billing_lines ADD COLUMN pricing_basis TEXT CHECK (pricing_basis IS NULL OR pricing_basis IN ('measured', 'contract'));

ALTER TABLE billing_releases ADD COLUMN quantity_decision_id TEXT;

ALTER TABLE billings ADD COLUMN cumulative_net_total TEXT CHECK (cumulative_net_total IS NULL OR CAST(cumulative_net_total AS REAL) >= 0);
ALTER TABLE billings ADD COLUMN cumulative_previous_net_total TEXT
    CHECK (cumulative_previous_net_total IS NULL OR CAST(cumulative_previous_net_total AS REAL) >= 0);

CREATE TABLE billing_measurement_shares (
    id TEXT PRIMARY KEY,
    -- Genau eines: Belegzeile (Verbrauch) oder Freigabe.
    billing_line_id TEXT,
    release_id TEXT,
    order_id TEXT NOT NULL,
    -- Aufmaßbeitrag: Ursprungsaufmaß (Korrekturaufmaße werden ihrem Ursprung zugerechnet) und Position.
    measurement_id TEXT NOT NULL,
    source_type TEXT NOT NULL CHECK (source_type IN ('order', 'addendum')),
    source_id TEXT NOT NULL,
    node_id TEXT NOT NULL,
    quantity TEXT NOT NULL CHECK (CAST(quantity AS REAL) > 0),
    created_at TEXT NOT NULL,
    -- Anteile gehören zur Zeile: beim Ersetzen der Entwurfszeilen werden sie mit entfernt.
    FOREIGN KEY (billing_line_id) REFERENCES billing_lines(id) ON DELETE CASCADE,
    FOREIGN KEY (release_id) REFERENCES billing_releases(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (measurement_id) REFERENCES measurements(id) ON DELETE RESTRICT,
    CHECK ((billing_line_id IS NULL) <> (release_id IS NULL))
);
CREATE INDEX idx_billing_measurement_shares_line ON billing_measurement_shares(billing_line_id);
CREATE INDEX idx_billing_measurement_shares_release ON billing_measurement_shares(release_id);
CREATE INDEX idx_billing_measurement_shares_contribution ON billing_measurement_shares(measurement_id, source_type, source_id, node_id);
CREATE INDEX idx_billing_measurement_shares_order ON billing_measurement_shares(order_id);

-- Anteile nur zu Positionszeilen eines Entwurfs bzw. zu Positionsfreigaben, nur aus abgeschlossenen
-- Aufmaßen desselben Auftrags.
CREATE TRIGGER billing_measurement_shares_insert BEFORE INSERT ON billing_measurement_shares
WHEN NOT EXISTS (SELECT 1 FROM measurements m WHERE m.id = NEW.measurement_id AND m.order_id = NEW.order_id AND m.status = 'completed')
    OR (NEW.billing_line_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM billing_lines l JOIN billings b ON b.id = l.billing_id
        WHERE l.id = NEW.billing_line_id AND l.line_kind = 'position' AND l.pricing_basis = 'measured' AND l.order_id = NEW.order_id AND b.status = 'draft'))
    OR (NEW.release_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM billing_releases r WHERE r.id = NEW.release_id AND r.target_kind = 'position' AND r.order_id = NEW.order_id))
BEGIN SELECT RAISE(ABORT, 'calight_billing_share_invalid'); END;

CREATE TRIGGER billing_measurement_shares_no_update BEFORE UPDATE ON billing_measurement_shares
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

-- Löschen nur mit der Entwurfszeile (Kaskade: die Zeile ist dann bereits entfernt) bzw. durch die
-- Systembereinigung; Anteile vorbereiteter oder erfasster Belege und von Freigaben bleiben.
CREATE TRIGGER billing_measurement_shares_no_delete BEFORE DELETE ON billing_measurement_shares
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (OLD.billing_line_id IS NULL
    OR EXISTS (SELECT 1 FROM billing_lines l JOIN billings b ON b.id = l.billing_id WHERE l.id = OLD.billing_line_id AND b.status <> 'draft'))
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

-- Positionszeilen: Preisgrundlage nur bei Positionen; abweichender Preis nur aus einer wirksamen
-- Mehrmengenentscheidung „zu anderem Einheitspreis“ derselben Position mit genau diesem Preis.
CREATE TRIGGER billing_lines_position_basis BEFORE INSERT ON billing_lines
WHEN (NEW.pricing_basis IS NOT NULL AND NEW.line_kind <> 'position')
    OR (NEW.line_kind = 'position' AND NEW.effect = 'billed' AND NEW.pricing_basis IS NULL)
    OR (NEW.line_kind = 'position' AND NEW.effect = 'billed' AND NEW.quantity_decision_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM order_quantity_decisions d WHERE d.id = NEW.quantity_decision_id AND d.order_id = NEW.order_id
            AND d.kind = 'overrun' AND d.decision = 'deviating_price' AND d.unit_price = NEW.unit_price
            AND d.target_source_type = NEW.target_source_type AND d.target_source_id = NEW.target_source_id AND d.target_node_id = NEW.target_node_id
            AND NOT EXISTS (SELECT 1 FROM order_quantity_decisions s WHERE s.supersedes_id = d.id)))
    OR (NEW.line_kind = 'amount_correction' AND NEW.target_node_id IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_billing_invalid'); END;

-- Vorbereiten (Reservierung) bzw. direktes Buchen: Anteile vollständig, Aufmaßbeiträge nicht überschritten,
-- „nach Vertrag“ nur ohne abgeschlossenes Aufmaß der Position, Mehrmenge zu abweichendem Preis höchstens
-- bis zur Menge ihrer Entscheidung.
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
            > (SELECT CAST(d.quantity AS REAL) FROM order_quantity_decisions d WHERE d.id = own.quantity_decision_id) + 0.0005)
        OR EXISTS (SELECT 1 FROM billing_measurement_shares mine WHERE mine.billing_line_id = own.id AND
            (SELECT COALESCE(SUM(CAST(s.quantity AS REAL)), 0) FROM billing_measurement_shares s
                JOIN billing_lines l ON l.id = s.billing_line_id JOIN billings b ON b.id = l.billing_id
                WHERE s.measurement_id = mine.measurement_id AND s.source_type = mine.source_type AND s.source_id = mine.source_id
                    AND s.node_id = mine.node_id AND (b.status IN ('prepared', 'booked') OR b.id = NEW.id))
            - (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(s.quantity AS REAL) ELSE -CAST(s.quantity AS REAL) END), 0)
                FROM billing_measurement_shares s JOIN billing_releases r ON r.id = s.release_id
                WHERE s.measurement_id = mine.measurement_id AND s.source_type = mine.source_type AND s.source_id = mine.source_id AND s.node_id = mine.node_id)
            > (SELECT COALESCE(SUM(CAST(i.quantity AS REAL)), 0) FROM measurement_items i JOIN measurements m ON m.id = i.measurement_id
                WHERE m.status = 'completed' AND (m.id = mine.measurement_id OR m.correction_of_id = mine.measurement_id)
                    AND i.source_type = mine.source_type AND i.source_id = mine.source_id AND i.node_id = mine.node_id) + 0.0005)))
BEGIN SELECT RAISE(ABORT, 'calight_position_overbilled'); END;
