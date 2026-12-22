-- Phase 5.6: Schlussrechnung mit Abschlagsverrechnung (docs/BILLING_CONCEPT.md, Abschnitte 8.4a und 26).
--
-- Die Schlussrechnung (kind = 'final', final_mode = 'remaining') verrechnet Abschläge über Zeilen der
-- Art „progress_deduction“ (seit 0067 vorhanden, bisher ungenutzt). Diese Migration ergänzt nur
-- Integritätsregeln als zweite Schutzschicht zur Prüfung im Dienst (gleiche Transaktion):
--
-- 1. Eine Abschlagsverrechnung ist negativ und verweist auf die Abschlagszeile einer erfassten
--    Abschlagsrechnung desselben Auftrags (keine auftragsübergreifende Verrechnung, keine Entwürfe).
-- 2. Beim Vorbereiten und beim Erfassen übersteigt die Summe aller vorbereiteten und erfassten, nicht
--    stornierten Verrechnungen eines Abschlags nie dessen wirksamen Betrag (erfasster Betrag abzüglich
--    erfasster, nicht stornierter Korrekturen und Stornos des Abschlags).
--
-- Keine neuen Tabellen oder Spalten; bestehende Belege und Zeilen bleiben unverändert. Mehrstufige
-- Korrekturketten prüft ausschließlich der Dienst (BillingChain); die Regel hier ist bewusst großzügiger.

CREATE TRIGGER billing_lines_progress_deduction_target BEFORE INSERT ON billing_lines
WHEN NEW.line_kind = 'progress_deduction' AND NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (
    CAST(NEW.line_total AS REAL) >= 0
    OR NOT EXISTS (
        SELECT 1 FROM billing_lines p
        JOIN billings pb ON pb.id = p.billing_id
        JOIN billings fb ON fb.id = NEW.billing_id
        WHERE p.id = NEW.related_line_id AND p.line_kind = 'progress_amount' AND pb.kind = 'progress' AND pb.status = 'booked'
            AND pb.order_id IS NOT NULL AND pb.order_id = fb.order_id AND fb.kind IN ('final', 'partial')))
BEGIN SELECT RAISE(ABORT, 'calight_billing_invalid'); END;

CREATE TRIGGER billings_progress_deduction_limit BEFORE UPDATE OF status ON billings
WHEN NEW.status IN ('prepared', 'booked') AND NEW.status IS NOT OLD.status AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND EXISTS (
        SELECT 1 FROM billing_lines d
        JOIN billing_lines p ON p.id = d.related_line_id
        JOIN billings pb ON pb.id = p.billing_id
        WHERE d.billing_id = NEW.id AND d.line_kind = 'progress_deduction' AND (
            pb.status <> 'booked'
            OR (SELECT COALESCE(SUM(-CAST(x.line_total AS REAL)), 0)
                FROM billing_lines x JOIN billings xb ON xb.id = x.billing_id
                WHERE x.related_line_id = p.id AND x.line_kind = 'progress_deduction'
                    AND (xb.id = NEW.id OR (xb.status IN ('prepared', 'booked') AND NOT EXISTS (
                        SELECT 1 FROM billings c WHERE c.related_billing_id = xb.id AND c.kind = 'cancellation' AND c.status = 'booked'))))
            > CAST(pb.external_net_total AS REAL)
                - (SELECT COALESCE(SUM(CAST(k.external_net_total AS REAL)), 0) FROM billings k
                    WHERE k.related_billing_id = pb.id AND k.kind IN ('credit', 'cancellation') AND k.status = 'booked'
                        AND NOT EXISTS (SELECT 1 FROM billings kc WHERE kc.related_billing_id = k.id AND kc.kind = 'cancellation' AND kc.status = 'booked'))
                + 0.005))
BEGIN SELECT RAISE(ABORT, 'calight_billing_overcorrected'); END;
