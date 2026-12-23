-- Phase 5.6.1: Abschlagsverrechnung – Datenbankschutz exakt in Cent und über vollständige Korrekturketten.
--
-- Ersetzt die beiden Trigger aus 0078 (dort unverändert ausgeliefert) durch gleichwertige, strengere Regeln:
--
-- 1. Beträge werden als ganzzahlige Centbeträge verglichen (keine Gleitkommatoleranz mehr).
-- 2. Wirksamer Abschlagsbetrag und Stornostand verrechnender Schlussrechnungen folgen der vollständigen
--    Korrekturkette wie BillingChain (wirksam = Betrag − Σ wirksame Korrekturen, rekursiv, höchstens 20 Ebenen).
-- 3. Eine Schlussrechnung über 0,00 € gilt durch ein Storno über 0,00 € als storniert (gibt Abschläge frei).
-- 4. Abschlagsverrechnung nur in Schlussrechnungen (Entscheidung 5.6; Teilrechnungen verrechnen keine Abschläge).
--
-- Keine neuen Tabellen oder Spalten; bestehende Belege und Zeilen bleiben unverändert. Die maßgebliche
-- Prüfung bleibt im Dienst (gleiche Transaktion); die Trigger sind die zweite Schutzschicht.

DROP TRIGGER IF EXISTS billing_lines_progress_deduction_target;
DROP TRIGGER IF EXISTS billings_progress_deduction_limit;

CREATE TRIGGER billing_lines_progress_deduction_target BEFORE INSERT ON billing_lines
WHEN NEW.line_kind = 'progress_deduction' AND NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (
    CAST(ROUND(CAST(NEW.line_total AS REAL) * 100) AS INTEGER) >= 0
    OR NOT EXISTS (
        SELECT 1 FROM billing_lines p
        JOIN billings pb ON pb.id = p.billing_id
        JOIN billings fb ON fb.id = NEW.billing_id
        WHERE p.id = NEW.related_line_id AND p.line_kind = 'progress_amount' AND pb.kind = 'progress' AND pb.status = 'booked'
            AND pb.order_id IS NOT NULL AND pb.order_id = fb.order_id AND fb.kind = 'final'))
BEGIN SELECT RAISE(ABORT, 'calight_billing_invalid'); END;

CREATE TRIGGER billings_progress_deduction_limit BEFORE UPDATE OF status ON billings
WHEN NEW.status IN ('prepared', 'booked') AND NEW.status IS NOT OLD.status AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND EXISTS (
        SELECT 1 FROM billing_lines d
        JOIN billing_lines p ON p.id = d.related_line_id
        JOIN billings pb ON pb.id = p.billing_id
        WHERE d.billing_id = NEW.id AND d.line_kind = 'progress_deduction' AND (
            pb.status <> 'booked'
            OR (SELECT COALESCE(SUM(-CAST(ROUND(CAST(x.line_total AS REAL) * 100) AS INTEGER)), 0)
                FROM billing_lines x JOIN billings xb ON xb.id = x.billing_id
                WHERE x.related_line_id = p.id AND x.line_kind = 'progress_deduction'
                    AND (xb.id = NEW.id OR (xb.status IN ('prepared', 'booked') AND NOT EXISTS (SELECT 1 FROM billings c WHERE c.related_billing_id = xb.id AND c.kind = 'cancellation' AND c.status = 'booked' AND (
                    CAST(ROUND(CAST(c.external_net_total AS REAL) * 100) AS INTEGER) - (WITH RECURSIVE chain_c(id, depth) AS (
                SELECT k.id, 1 FROM billings k WHERE k.related_billing_id = c.id AND k.kind IN ('credit', 'cancellation') AND k.status = 'booked'
                UNION ALL
                SELECT k.id, chain_c.depth + 1 FROM billings k JOIN chain_c ON k.related_billing_id = chain_c.id
                WHERE k.kind = 'cancellation' AND k.status = 'booked' AND chain_c.depth < 20)
            SELECT COALESCE(SUM(CASE WHEN chain_c.depth % 2 = 1 THEN 1 ELSE -1 END * CAST(ROUND(CAST(k.external_net_total AS REAL) * 100) AS INTEGER)), 0)
            FROM chain_c JOIN billings k ON k.id = chain_c.id) > 0
                    OR (CAST(ROUND(CAST(c.external_net_total AS REAL) * 100) AS INTEGER) = 0 AND CAST(ROUND(CAST(xb.external_net_total AS REAL) * 100) AS INTEGER) = 0
                        AND NOT EXISTS (SELECT 1 FROM billings cc WHERE cc.related_billing_id = c.id AND cc.kind = 'cancellation' AND cc.status = 'booked')))))))
            > MAX(CAST(ROUND(CAST(pb.external_net_total AS REAL) * 100) AS INTEGER) - (WITH RECURSIVE chain_p(id, depth) AS (
                SELECT k.id, 1 FROM billings k WHERE k.related_billing_id = pb.id AND k.kind IN ('credit', 'cancellation') AND k.status = 'booked'
                UNION ALL
                SELECT k.id, chain_p.depth + 1 FROM billings k JOIN chain_p ON k.related_billing_id = chain_p.id
                WHERE k.kind = 'cancellation' AND k.status = 'booked' AND chain_p.depth < 20)
            SELECT COALESCE(SUM(CASE WHEN chain_p.depth % 2 = 1 THEN 1 ELSE -1 END * CAST(ROUND(CAST(k.external_net_total AS REAL) * 100) AS INTEGER)), 0)
            FROM chain_p JOIN billings k ON k.id = chain_p.id), 0)))
BEGIN SELECT RAISE(ABORT, 'calight_billing_overcorrected'); END;
