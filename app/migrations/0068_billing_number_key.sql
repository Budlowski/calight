-- Phase 5.2.1: Doppelschutz externer Rechnungsnummern ohne falsch positive Sperren.
--
-- Bisher entfernte der Schlüssel external_number_key sämtliche Leer- und Trennzeichen. Dadurch
-- galten verschiedene Rechnungen wie „RE-2026-1“ und „RE-20261“ als identisch und die zweite war
-- dauerhaft gesperrt. Künftig unterscheidet der harte Schlüssel nur Groß- und Kleinschreibung nicht
-- (BillingService::numberKey, ASCII wie upper()); ähnliche Nummern ohne Trennzeichen führen
-- stattdessen zu einem Hinweis mit Bestätigung.
--
-- Nur der technische Vergleichsschlüssel wird neu berechnet. Die erfasste Rechnungsnummer, Beträge,
-- Verlauf und alle übrigen Belegangaben bleiben unverändert; die Unveränderlichkeitstrigger schützen
-- diese Spalte nicht. Der neue Schlüssel ist feiner als der bisherige, daher kann der eindeutige
-- Index idx_billings_external_unique nicht verletzt werden.

UPDATE billings
SET external_number_key = upper(external_number)
WHERE external_number IS NOT NULL
  AND external_number_key IS NOT upper(external_number);
