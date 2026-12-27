-- Phase 5.7.3: optionale eigene Rechnungserstellung (Modul „invoicing“, standardmäßig deaktiviert).
--
-- Eine in Calight erstellte Rechnung ist fachlich eine vorbereitete Abrechnung, die – statt einer extern
-- erfassten Rechnung – mit einer eigenen Rechnungsnummer gebucht wird. Abrechnungslogik, Kennzahlen,
-- Korrekturketten und der Doppelschutz der Rechnungsnummern bleiben unverändert (billings.external_*).
-- Neu ist ausschließlich die unveränderliche Festschreibung der Rechnungsangaben (billing_invoices) und je
-- ein Nummernkreis für Rechnungen und Rechnungskorrekturen. Rein additiv: keine bestehende Tabelle, Spalte,
-- kein Trigger und kein Datensatz wird verändert.

-- OR IGNORE (Phase 5.7.3.1): Besteht ein Nummernkreis mit diesem Code bzw. dieser ID bereits, bleibt er
-- unverändert erhalten und wird verwendet; die Migration bricht nicht ab.
INSERT OR IGNORE INTO number_ranges
    (id, code, label, prefix, format, minimum_length, next_counter, reset_mode, manual_numbers_allowed, created_at, updated_at)
VALUES
    ('00000000-0000-4000-8000-000000000016', 'invoice', 'Rechnungen', 'RE', '{K}{JJJJ}{MM}{NR}', 3, 1, 'none', 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
    ('00000000-0000-4000-8000-000000000017', 'invoice_correction', 'Rechnungskorrekturen', 'RK', '{K}{JJJJ}{MM}{NR}', 3, 1, 'none', 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);

-- Festgeschriebene eigene Rechnung bzw. eigener Korrekturbeleg: je Abrechnung höchstens einer, Nummer
-- eindeutig. data_json enthält alle für das Original maßgeblichen Angaben (Aussteller, Empfänger, Steuer,
-- Texte, Positionen, Abschluss); das archivierte PDF liegt in generated_documents (document_id).
CREATE TABLE billing_invoices (
    id TEXT PRIMARY KEY,
    billing_id TEXT NOT NULL UNIQUE,
    document_kind TEXT NOT NULL CHECK (document_kind IN ('invoice', 'correction')),
    invoice_number TEXT NOT NULL UNIQUE COLLATE NOCASE,
    invoice_date TEXT NOT NULL,
    tax_mode TEXT NOT NULL CHECK (tax_mode IN ('standard', 'reverse_charge', 'small_business')),
    vat_rate TEXT NOT NULL,
    net_total TEXT NOT NULL,
    tax_total TEXT NOT NULL,
    gross_total TEXT NOT NULL,
    data_json TEXT NOT NULL,
    data_sha256 TEXT NOT NULL,
    document_id TEXT NOT NULL UNIQUE,
    created_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (billing_id) REFERENCES billings(id) ON DELETE RESTRICT,
    FOREIGN KEY (document_id) REFERENCES generated_documents(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK (tax_mode = 'standard' OR tax_total = '0.00')
);

-- Unveränderlich; Löschen nur durch die Datenbereinigung (vor dem Produktivbetrieb).
CREATE TRIGGER billing_invoices_no_update BEFORE UPDATE ON billing_invoices
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billing_invoices_no_delete BEFORE DELETE ON billing_invoices
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

-- Nur zu gebuchten Abrechnungen mit derselben Rechnungsnummer (Buchung in derselben Transaktion).
CREATE TRIGGER billing_invoices_insert BEFORE INSERT ON billing_invoices
WHEN NOT EXISTS (SELECT 1 FROM billings b WHERE b.id = NEW.billing_id AND b.status = 'booked'
    AND b.external_number = NEW.invoice_number AND b.external_issuer = '')
BEGIN SELECT RAISE(ABORT, 'calight_billing_invalid'); END;

-- Eine eigene Rechnung wird nie über die Berichtigung von Erfassungsfehlern überschrieben (Rechnungsnummer,
-- Datum, Beträge); Berichtigungen laufen ausschließlich über Rechnungskorrektur bzw. Storno.
CREATE TRIGGER billings_own_invoice_frozen BEFORE UPDATE ON billings
WHEN EXISTS (SELECT 1 FROM billing_invoices i WHERE i.billing_id = OLD.id) AND NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (
    NEW.external_number IS NOT OLD.external_number OR NEW.external_number_key IS NOT OLD.external_number_key
    OR NEW.external_date IS NOT OLD.external_date OR NEW.external_net_total IS NOT OLD.external_net_total
    OR NEW.external_gross_total IS NOT OLD.external_gross_total OR NEW.external_issuer IS NOT OLD.external_issuer
    OR NEW.external_system IS NOT OLD.external_system)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;
