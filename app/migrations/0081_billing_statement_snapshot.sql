-- Phase 5.7.2.1: Datengrundlage der Leistungsaufstellung beim Vorbereiten festschreiben.
--
-- Bisher wurden Auftrags-, Objekt- und Schlussrechnungsangaben erst beim ersten Abruf der PDF gelesen.
-- Die neue Spalte enthält die beim Vorbereiten ermittelte Datengrundlage (JSON); sie wird einmalig gesetzt
-- und ist danach unveränderlich. Bestehende Abrechnungen bleiben unverändert (NULL: bisherige Ermittlung).
-- Rein additiv: keine Änderung bestehender Spalten, Daten, Trigger oder archivierter Dokumente.

ALTER TABLE billings ADD COLUMN statement_snapshot TEXT;

CREATE TRIGGER billings_statement_snapshot_once BEFORE UPDATE OF statement_snapshot ON billings
WHEN OLD.statement_snapshot IS NOT NULL AND NEW.statement_snapshot IS NOT OLD.statement_snapshot
    AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;
