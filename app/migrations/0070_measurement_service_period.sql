-- Phase 5.4.1: Leistungszeitraum eines Aufmaßes getrennt vom Aufmaßdatum.
--
-- Das Aufmaßdatum bezeichnet den Tag der Erfassung bzw. Abnahme vor Ort; der optionale
-- Leistungszeitraum (von/bis) den Zeitraum, in dem die aufgemessenen Leistungen ausgeführt
-- wurden. Er wird in den Aufmaß-PDFs und später (Phase 5.5) als Leistungszeitraum der
-- Abrechnung verwendet. Bestehende Aufmaße bleiben unverändert (beide Felder leer).
ALTER TABLE measurements ADD COLUMN service_from TEXT;
ALTER TABLE measurements ADD COLUMN service_to TEXT;

CREATE TRIGGER measurements_service_period_insert BEFORE INSERT ON measurements
WHEN (NEW.service_from IS NOT NULL AND date(NEW.service_from) IS NOT NEW.service_from)
  OR (NEW.service_to IS NOT NULL AND date(NEW.service_to) IS NOT NEW.service_to)
  OR (NEW.service_from IS NOT NULL AND NEW.service_to IS NOT NULL AND NEW.service_to < NEW.service_from)
BEGIN
    SELECT RAISE(ABORT, 'calight_measurement_service_period');
END;

CREATE TRIGGER measurements_service_period_update BEFORE UPDATE OF service_from, service_to ON measurements
WHEN (NEW.service_from IS NOT NULL AND date(NEW.service_from) IS NOT NEW.service_from)
  OR (NEW.service_to IS NOT NULL AND date(NEW.service_to) IS NOT NEW.service_to)
  OR (NEW.service_from IS NOT NULL AND NEW.service_to IS NOT NULL AND NEW.service_to < NEW.service_from)
  OR (OLD.status = 'completed' AND (NEW.service_from IS NOT OLD.service_from OR NEW.service_to IS NOT OLD.service_to))
BEGIN
    SELECT RAISE(ABORT, 'calight_measurement_service_period');
END;
