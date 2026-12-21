-- Phase 5.3: Rechnungskorrekturen, Gutschriften, Stornos, Ersatzrechnungen und Ausbuchungen
-- (docs/BILLING_CONCEPT.md, Abschnitte 8.4, 9 und 24).
--
-- Die Belegarten selbst sind seit 0067 im Datenmodell vorhanden. Diese Migration ergänzt:
--
-- 1. billing_releases – ausdrückliche Leistungsfreigaben (und Wiederbelastungen) durch Korrekturbelege.
--    Eine finanzielle Korrektur gibt nie automatisch Leistungsmengen frei; freigegeben wird nur, was der
--    Anwender ausdrücklich wählt. Die Freigabe verweist auf den Beleg, dessen Leistungsverbrauch sie
--    mindert (source_billing_id), unabhängig davon, ob der Verbrauch aus Belegzeilen oder aus
--    nachträglichen Zuordnungen stammt. Zielarten: Rapportposition (heute) und Vertragsposition
--    (Aufmaßabrechnung, Phase 5.5; Spalten bereits vorhanden, im Dienst noch nicht zugelassen).
--    Unveränderlich; aufgehoben wird eine Freigabe nur durch die Stornierung ihres Korrekturbelegs
--    (Richtung 'rebill', erneute Belastung derselben Menge).
-- 2. Kapazitätsprüfungen der Rapportabrechnung berücksichtigen Freigaben (Neuanlage der Trigger aus 0069).
-- 3. Belegbeziehungen: Ursprung muss ein erfasster Beleg desselben Auftrags sein; Korrekturgrenze als
--    Absicherung zur exakten Dienstprüfung; keine Mehrfachstornierung.
-- 4. Dublettenschutz externer Belegnummern je Aussteller unabhängig von der Buchhaltungssoftware
--    (Auftraggebergutschriften: Aussteller ist der Auftraggeber). Bestehende Daten bleiben unverändert;
--    die Prüfung gilt für neue Erfassungen und Berichtigungen.
--
-- Bestehende Belege, Zeilen, Zuordnungen und Beträge werden nicht verändert.

CREATE TABLE billing_releases (
    id TEXT PRIMARY KEY,
    -- Korrekturbeleg (Rechnungskorrektur, Storno) bzw. Aufhebung einer Ausbuchung.
    billing_id TEXT NOT NULL,
    -- Beleg, dessen Leistungsverbrauch freigegeben (release) bzw. erneut belastet (rebill) wird.
    source_billing_id TEXT NOT NULL,
    order_id TEXT NOT NULL,
    target_kind TEXT NOT NULL CHECK (target_kind IN ('work_report_item', 'position')),
    work_report_id TEXT,
    work_report_billing_item_id TEXT,
    target_source_type TEXT,
    target_source_id TEXT,
    target_node_id TEXT,
    direction TEXT NOT NULL CHECK (direction IN ('release', 'rebill')),
    quantity TEXT NOT NULL CHECK (CAST(quantity AS REAL) > 0),
    unit_price TEXT NOT NULL,
    amount TEXT NOT NULL CHECK (CAST(amount AS REAL) >= 0),
    user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (billing_id) REFERENCES billings(id) ON DELETE RESTRICT,
    FOREIGN KEY (source_billing_id) REFERENCES billings(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (work_report_id) REFERENCES work_reports(id) ON DELETE RESTRICT,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK (billing_id <> source_billing_id),
    CHECK (target_kind <> 'work_report_item' OR (work_report_id IS NOT NULL AND work_report_billing_item_id IS NOT NULL)),
    CHECK (target_kind <> 'position' OR (target_source_type IS NOT NULL AND target_source_id IS NOT NULL AND target_node_id IS NOT NULL))
);
CREATE INDEX idx_billing_releases_billing ON billing_releases(billing_id);
CREATE INDEX idx_billing_releases_source ON billing_releases(source_billing_id, work_report_billing_item_id);
CREATE INDEX idx_billing_releases_item ON billing_releases(work_report_billing_item_id);
CREATE INDEX idx_billing_releases_order ON billing_releases(order_id);

-- Freigaben nur durch erfasste Korrekturbelege bzw. Ausbuchungsaufhebungen desselben Auftrags,
-- nur zu erfassten Belegen und nur zu Rapportpositionen dieses Auftrags.
CREATE TRIGGER billing_releases_insert BEFORE INSERT ON billing_releases
WHEN NOT EXISTS (SELECT 1 FROM billings b WHERE b.id = NEW.billing_id AND b.status = 'booked'
        AND b.kind IN ('credit', 'cancellation', 'write_off') AND b.order_id = NEW.order_id)
    OR NOT EXISTS (SELECT 1 FROM billings s WHERE s.id = NEW.source_billing_id AND s.status = 'booked' AND s.order_id = NEW.order_id)
    OR (NEW.target_kind = 'work_report_item' AND NOT EXISTS (SELECT 1 FROM work_report_billing_items i JOIN work_reports w ON w.id = i.report_id
        WHERE i.id = NEW.work_report_billing_item_id AND w.id = NEW.work_report_id AND w.order_id = NEW.order_id))
BEGIN SELECT RAISE(ABORT, 'calight_billing_release_invalid'); END;

-- Freigabe höchstens bis zum Verbrauch des Ursprungsbelegs (Belegzeilen und Zuordnungen) abzüglich
-- bisheriger Freigaben; Wiederbelastung höchstens bis zur bisherigen Freigabe (keine doppelte Freigabe).
CREATE TRIGGER billing_releases_limit BEFORE INSERT ON billing_releases
WHEN NEW.target_kind = 'work_report_item' AND (
    (NEW.direction = 'release' AND CAST(NEW.quantity AS REAL)
        + (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
            FROM billing_releases r WHERE r.source_billing_id = NEW.source_billing_id AND r.work_report_billing_item_id = NEW.work_report_billing_item_id)
        > (SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l
            WHERE l.billing_id = NEW.source_billing_id AND l.line_kind = 'work_report_item' AND l.work_report_billing_item_id = NEW.work_report_billing_item_id)
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_allocations a WHERE a.billing_id = NEW.source_billing_id AND a.work_report_billing_item_id = NEW.work_report_billing_item_id)
        + 0.0005)
    OR (NEW.direction = 'rebill' AND CAST(NEW.quantity AS REAL)
        > (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
            FROM billing_releases r WHERE r.source_billing_id = NEW.source_billing_id AND r.work_report_billing_item_id = NEW.work_report_billing_item_id)
        + 0.0005))
BEGIN SELECT RAISE(ABORT, 'calight_billing_overcorrected'); END;

-- Wiederbelastung nur, solange die Leistung nicht inzwischen erneut abgerechnet wurde.
CREATE TRIGGER billing_releases_rebill_capacity BEFORE INSERT ON billing_releases
WHEN NEW.direction = 'rebill' AND NEW.target_kind = 'work_report_item' AND EXISTS (SELECT 1 FROM work_report_billing_items i JOIN work_reports w ON w.id = i.report_id
    WHERE i.id = NEW.work_report_billing_item_id AND CAST(NEW.quantity AS REAL)
        + (SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l JOIN billings b ON b.id = l.billing_id
            WHERE l.work_report_billing_item_id = i.id AND l.line_kind = 'work_report_item' AND b.status IN ('prepared', 'booked'))
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_allocations a WHERE a.work_report_billing_item_id = i.id)
        - (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
            FROM billing_releases r WHERE r.work_report_billing_item_id = i.id)
        > (CASE WHEN COALESCE(i.billing_mode, w.billing_mode) IN ('effort', 'flat') THEN CAST(COALESCE(i.billable_quantity, i.quantity) AS REAL) ELSE 0 END) + 0.0005)
BEGIN SELECT RAISE(ABORT, 'calight_work_report_overbilled'); END;

CREATE TRIGGER billing_releases_no_update BEFORE UPDATE ON billing_releases
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billing_releases_no_delete BEFORE DELETE ON billing_releases
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

-- Eine Zuordnung kann nicht aufgehoben werden, soweit ihre Menge bereits durch eine Korrektur freigegeben ist.
CREATE TRIGGER billing_allocations_reverse_released BEFORE INSERT ON billing_allocations
WHEN NEW.direction = 'reverse' AND
    (SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l
        WHERE l.billing_id = NEW.billing_id AND l.line_kind = 'work_report_item' AND l.work_report_billing_item_id = NEW.work_report_billing_item_id)
    + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
        FROM billing_allocations a WHERE a.billing_id = NEW.billing_id AND a.work_report_billing_item_id = NEW.work_report_billing_item_id)
    - CAST(NEW.quantity AS REAL)
    < (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
        FROM billing_releases r WHERE r.source_billing_id = NEW.billing_id AND r.work_report_billing_item_id = NEW.work_report_billing_item_id) - 0.0005
BEGIN SELECT RAISE(ABORT, 'calight_billing_overcorrected'); END;

-- Kapazität der Rapportabrechnung mit Freigaben (ersetzt die Trigger aus 0069) ---------------------

DROP TRIGGER billing_allocations_capacity;
CREATE TRIGGER billing_allocations_capacity BEFORE INSERT ON billing_allocations
WHEN NEW.direction = 'allocate' AND EXISTS (SELECT 1 FROM work_report_billing_items i JOIN work_reports w ON w.id = i.report_id
    WHERE i.id = NEW.work_report_billing_item_id AND CAST(NEW.quantity AS REAL)
        + (SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l JOIN billings b ON b.id = l.billing_id
            WHERE l.work_report_billing_item_id = i.id AND l.line_kind = 'work_report_item' AND b.status IN ('prepared', 'booked'))
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_allocations a WHERE a.work_report_billing_item_id = i.id)
        - (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
            FROM billing_releases r WHERE r.work_report_billing_item_id = i.id)
        > (CASE WHEN COALESCE(i.billing_mode, w.billing_mode) IN ('effort', 'flat') THEN CAST(COALESCE(i.billable_quantity, i.quantity) AS REAL) ELSE 0 END) + 0.0005)
BEGIN SELECT RAISE(ABORT, 'calight_work_report_overbilled'); END;

DROP TRIGGER billings_work_report_capacity;
-- Vorbereiten (Reservierung) und direktes Buchen (Ausbuchung) prüfen dieselbe Kapazität.
CREATE TRIGGER billings_work_report_capacity BEFORE UPDATE OF status ON billings
WHEN OLD.status = 'draft' AND NEW.status IN ('prepared', 'booked') AND EXISTS (
    SELECT 1 FROM billing_lines own JOIN work_report_billing_items i ON i.id = own.work_report_billing_item_id JOIN work_reports w ON w.id = i.report_id
    WHERE own.billing_id = NEW.id AND own.line_kind = 'work_report_item' AND (
        w.status <> 'processed'
        OR (SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l JOIN billings b ON b.id = l.billing_id
            WHERE l.work_report_billing_item_id = i.id AND l.line_kind = 'work_report_item' AND (b.status IN ('prepared', 'booked') OR b.id = NEW.id))
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_allocations a WHERE a.work_report_billing_item_id = i.id)
        - (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
            FROM billing_releases r WHERE r.work_report_billing_item_id = i.id)
        > (CASE WHEN COALESCE(i.billing_mode, w.billing_mode) IN ('effort', 'flat') THEN CAST(COALESCE(i.billable_quantity, i.quantity) AS REAL) ELSE 0 END) + 0.0005))
BEGIN SELECT RAISE(ABORT, 'calight_work_report_overbilled'); END;

-- Belegbeziehungen --------------------------------------------------------------------------------

-- Ursprung: erfasster Beleg desselben Auftrags. Korrektur und Storno nicht zu Ausbuchungen; Aufhebung
-- einer Ausbuchung nur zu einer Ausbuchung; Ersatzrechnung nur zu einem Basisbeleg; reguläre
-- Rechnungen ohne Ursprung. Belegbeziehungen sind danach unveränderlich (billings_frozen_content),
-- damit sind Zyklen ausgeschlossen.
CREATE TRIGGER billings_related_insert BEFORE INSERT ON billings
WHEN (NEW.related_billing_id IS NOT NULL AND (
        NOT EXISTS (SELECT 1 FROM billings r WHERE r.id = NEW.related_billing_id AND r.status = 'booked' AND r.order_id IS NEW.order_id)
        OR (NEW.kind IN ('credit', 'cancellation') AND EXISTS (SELECT 1 FROM billings r WHERE r.id = NEW.related_billing_id AND r.kind = 'write_off'))
        OR (NEW.kind = 'write_off' AND NOT EXISTS (SELECT 1 FROM billings r WHERE r.id = NEW.related_billing_id AND r.kind = 'write_off' AND r.related_billing_id IS NULL))
        OR (NEW.kind = 'replacement' AND NOT EXISTS (SELECT 1 FROM billings r WHERE r.id = NEW.related_billing_id
            AND r.kind IN ('invoice', 'partial', 'progress', 'final', 'replacement', 'client_credit')))
        OR NEW.kind IN ('invoice', 'partial', 'progress', 'final')))
BEGIN SELECT RAISE(ABORT, 'calight_billing_relation_invalid'); END;

-- Korrekturgrenze (Absicherung der exakten Dienstprüfung): Summe der wirksamen direkten Korrekturen
-- (Korrektur abzüglich ihrer eigenen Stornierung) höchstens Betrag des Ursprungs.
CREATE TRIGGER billings_correction_limit BEFORE UPDATE OF status ON billings
WHEN NEW.status = 'booked' AND OLD.status <> 'booked' AND NEW.kind IN ('credit', 'cancellation') AND
    CAST(NEW.external_net_total AS REAL)
    + (SELECT COALESCE(SUM(CAST(c.external_net_total AS REAL)), 0) FROM billings c
        WHERE c.related_billing_id = NEW.related_billing_id AND c.status = 'booked' AND c.kind IN ('credit', 'cancellation') AND c.id <> NEW.id)
    - (SELECT COALESCE(SUM(CAST(g.external_net_total AS REAL)), 0) FROM billings g JOIN billings c ON c.id = g.related_billing_id
        WHERE c.related_billing_id = NEW.related_billing_id AND c.status = 'booked' AND c.kind IN ('credit', 'cancellation')
            AND g.status = 'booked' AND g.kind = 'cancellation')
    > (SELECT CAST(o.external_net_total AS REAL) FROM billings o WHERE o.id = NEW.related_billing_id) + 0.005
BEGIN SELECT RAISE(ABORT, 'calight_billing_overcorrected'); END;

-- Berichtigung des Ursprungsbetrags nicht unter die bereits wirksamen Korrekturen.
CREATE TRIGGER billings_correction_origin_amount BEFORE UPDATE OF external_net_total ON billings
WHEN OLD.status = 'booked' AND NEW.external_net_total IS NOT OLD.external_net_total AND
    (SELECT COALESCE(SUM(CAST(c.external_net_total AS REAL)), 0) FROM billings c
        WHERE c.related_billing_id = NEW.id AND c.status = 'booked' AND c.kind IN ('credit', 'cancellation'))
    - (SELECT COALESCE(SUM(CAST(g.external_net_total AS REAL)), 0) FROM billings g JOIN billings c ON c.id = g.related_billing_id
        WHERE c.related_billing_id = NEW.id AND c.status = 'booked' AND c.kind IN ('credit', 'cancellation')
            AND g.status = 'booked' AND g.kind = 'cancellation')
    > CAST(NEW.external_net_total AS REAL) + 0.005
BEGIN SELECT RAISE(ABORT, 'calight_billing_overcorrected'); END;

-- Dublettenschutz je Aussteller, unabhängig von der Buchhaltungssoftware (für neue Erfassungen und
-- Berichtigungen; der bisherige Index je Software und Aussteller bleibt bestehen).
CREATE TRIGGER billings_external_issuer_unique BEFORE UPDATE ON billings
WHEN NEW.status = 'booked' AND NEW.external_number_key IS NOT NULL
    AND (OLD.status <> 'booked' OR NEW.external_number_key IS NOT OLD.external_number_key OR NEW.external_issuer IS NOT OLD.external_issuer)
    AND EXISTS (SELECT 1 FROM billings o WHERE o.id <> NEW.id AND o.status = 'booked'
        AND o.external_issuer = NEW.external_issuer AND o.external_number_key = NEW.external_number_key)
BEGIN SELECT RAISE(ABORT, 'calight_billing_external_duplicate'); END;
