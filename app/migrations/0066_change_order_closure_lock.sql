-- Phase 5.1 (Restpunkt): Nachträge kaufmännisch abgeschlossener Aufträge vollständig schreibschützen.
-- 0065 sperrt Anlage, Abgabe und Annahme. Ergänzt werden Entwurfsänderungen (der Inhalt liegt im
-- Dateispeicher; jede Speicherung schreibt draft_etag/draft_version in derselben Transaktion fort),
-- Ansprechpartner/Anschrift, jeder Statuswechsel (auch „abgelehnt“) und das Löschen von Entwürfen.
-- Listen-Zwischenspeicher (list_*) bleiben unberührt, damit Lesezugriffe nicht scheitern.
-- Ausnahme: Systembereinigung (system_purge_guard). Keine Datenänderung.

CREATE TRIGGER offers_change_order_billing_closed_update
BEFORE UPDATE OF draft_etag, draft_version, contact_person_id, customer_address_key, status, offer_number, submitted_at ON offers
WHEN OLD.document_type = 'change_order' AND OLD.order_id IS NOT NULL
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = OLD.order_id AND o.billing_closed_at IS NOT NULL)
    AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER offers_change_order_billing_closed_delete BEFORE DELETE ON offers
WHEN OLD.document_type = 'change_order' AND OLD.order_id IS NOT NULL
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = OLD.order_id AND o.billing_closed_at IS NOT NULL)
    AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;
