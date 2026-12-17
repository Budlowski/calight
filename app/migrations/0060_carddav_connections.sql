-- Phase 4.4.1: CardDAV-Verbindungen prüfen und Adressbücher ermitteln (ohne Synchronisierung).
-- Die Tabelle carddav_connections besteht seit 0056; ergänzt werden nur Prüfzeitpunkt und das
-- Ergebnis der letzten Adressbuchermittlung (Anzeige ohne erneute Serveranfrage).
ALTER TABLE carddav_connections ADD COLUMN last_checked_at TEXT;
ALTER TABLE carddav_connections ADD COLUMN discovery_json TEXT NOT NULL DEFAULT '[]' CHECK (json_valid(discovery_json));
