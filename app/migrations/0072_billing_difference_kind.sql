-- Phase 5.3.1: Fachliche Einordnung von Rechnungsdifferenzen und Absicherung nachträglicher Zuordnungen
-- (docs/BILLING_CONCEPT.md, Abschnitt 25).
--
-- 1. billings.difference_kind – Art einer Abweichung des erfassten vom vorbereiteten Rechnungsbetrag:
--    rounding (Rundungsdifferenz), discount (Preisnachlass), goodwill (Kulanz), partial (Teilabrechnung,
--    Restbetrag bleibt offen), other (Sonstiges mit Begründung). NULL bedeutet „nicht eingeordnet“:
--    Bestandsdifferenzen werden nicht rückwirkend gedeutet, sondern als ungeklärt gekennzeichnet und
--    können begründet nachträglich eingeordnet werden. Die Spalte ist auch nach dem Erfassen änderbar
--    (Einordnung mit Verlaufseintrag); Betrag und Belegdaten bleiben unverändert.
-- 2. Aufheben einer nachträglichen Leistungszuordnung macht Leistung wieder abrechenbar und ist damit
--    eine Leistungsfreigabe. Bei kaufmännisch abgeschlossenen Aufträgen ist sie wie jede Freigabe
--    gesperrt (Wiedereröffnung der Abrechnung erforderlich).
--
-- Bestehende Belege, Beträge und Zuordnungen werden nicht verändert.

ALTER TABLE billings ADD COLUMN difference_kind TEXT
    CHECK (difference_kind IS NULL OR difference_kind IN ('rounding', 'discount', 'goodwill', 'partial', 'other'));

CREATE TRIGGER billing_allocations_reverse_closed BEFORE INSERT ON billing_allocations
WHEN NEW.direction = 'reverse'
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;
