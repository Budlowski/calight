-- 0004_offer_handover_date: tatsächliches Abgabedatum abgegebener Angebote und Nachträge (1.0.0-rc.2).
--
-- offers.submitted_at bleibt der unveränderliche technische Festschreibungszeitpunkt (Snapshot, Archiv-PDF,
-- Prüfsumme). Neu ist das fachliche Abgabedatum handed_over_on (Kalenderdatum, Y-m-d): beim Abgeben erfasst,
-- nachträglich korrigierbar (z. B. Übernahme bestehender Angebote). NULL bedeutet „nie erfasst oder
-- korrigiert“; dann gilt wie bisher das Kalenderdatum von submitted_at in der Zeitzone der Installation.
-- Keine Datenänderung an bestehenden Zeilen.
--
-- offer_handover_corrections protokolliert jede Korrektur mit altem und neuem Datum, Benutzer und Zeitpunkt.

ALTER TABLE offers ADD COLUMN handed_over_on TEXT
    CONSTRAINT calight_0004_offers_handed_over_on_format
    CHECK (handed_over_on IS NULL OR (length(handed_over_on) = 10 AND handed_over_on GLOB '[0-9][0-9][0-9][0-9]-[0-1][0-9]-[0-3][0-9]'));

CREATE TABLE offer_handover_corrections (
    id TEXT PRIMARY KEY,
    offer_id TEXT NOT NULL,
    previous_date TEXT NOT NULL CHECK (length(previous_date) = 10),
    new_date TEXT NOT NULL CHECK (length(new_date) = 10),
    reason TEXT NOT NULL DEFAULT '',
    user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (offer_id) REFERENCES offers(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE INDEX offer_handover_corrections_offer ON offer_handover_corrections(offer_id, created_at);

-- Abgabedatum nur bei abgegebenen Ständen (nie bei Entwürfen oder verworfenen Entwürfen).
CREATE TRIGGER offers_handed_over_on_requires_submission
BEFORE UPDATE OF handed_over_on ON offers
WHEN NEW.handed_over_on IS NOT NULL AND NEW.submitted_at IS NULL
BEGIN
    SELECT RAISE(ABORT, 'Ein Abgabedatum ist nur für abgegebene Angebote zulässig.');
END;
