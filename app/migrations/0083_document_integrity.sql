-- Phase 5.7.5: Dokumentenintegrität – Schutz archivierter Originale und ihrer Referenzprüfsummen.
--
-- Rein additiv: nur Trigger, keine Tabellen- oder Datenänderung. Bestehende Prüfsummen, Dateien und
-- Zuordnungen bleiben unverändert. Ausnahme ist wie bisher ausschließlich die administrative
-- Systembereinigung (Zeile in system_purge_guard, nur vor dem Produktivstatus möglich).
--
-- Bereits geschützt (unverändert): billing_files (0067), billing_invoices (0082), time_statements und
-- daily_report_statements (0042/0045/0050).

-- 1. Archiv erzeugter PDFs (Rapporte, Aufmaße, Leistungsaufstellungen, eigene Rechnungen): unveränderlich,
--    Löschen nur in der Systembereinigung.
CREATE TRIGGER generated_documents_no_update BEFORE UPDATE ON generated_documents
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_archive_immutable'); END;

CREATE TRIGGER generated_documents_no_delete BEFORE DELETE ON generated_documents
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_archive_immutable'); END;

-- 2. Bestellunterlagen: Datei, Prüfsumme und Zuordnung nie ändern; ausgegebene Bestell-PDFs nie löschen.
--    Hochgeladene, nicht verwendete Lieferantenbelege dürfen wie bisher entfernt werden.
CREATE TRIGGER purchase_order_documents_no_update BEFORE UPDATE OF purchase_order_id, kind, revision, size_bytes, sha256, storage_path ON purchase_order_documents
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_archive_immutable'); END;

CREATE TRIGGER purchase_order_documents_own_no_delete BEFORE DELETE ON purchase_order_documents
WHEN OLD.kind = 'own_order' AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_archive_immutable'); END;

-- 3. Abgegebene Angebote und Nachträge: Pfad und Prüfsumme des archivierten PDFs werden einmalig bei der
--    Abgabe gesetzt; danach weder änderbar noch löschbar.
CREATE TRIGGER offers_submitted_pdf_immutable BEFORE UPDATE OF submitted_pdf_relative_path, submitted_pdf_sha256 ON offers
WHEN OLD.submitted_pdf_sha256 IS NOT NULL AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND (NEW.submitted_pdf_sha256 IS NOT OLD.submitted_pdf_sha256 OR NEW.submitted_pdf_relative_path IS NOT OLD.submitted_pdf_relative_path)
BEGIN SELECT RAISE(ABORT, 'calight_archive_immutable'); END;

CREATE TRIGGER offers_submitted_no_delete BEFORE DELETE ON offers
WHEN OLD.submitted_pdf_sha256 IS NOT NULL AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_archive_immutable'); END;

-- 4. Rapporte: Prüfsumme der eingereichten Nachweisdaten und Bestätigungsnachweis (Unterschrift bzw.
--    Rücklauf) werden einmalig gesetzt; eingereichte Rapporte werden nicht gelöscht.
CREATE TRIGGER work_reports_integrity_immutable BEFORE UPDATE OF submitted_sha256, confirmation_evidence_path, confirmation_evidence_sha256 ON work_reports
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (
    (OLD.submitted_sha256 IS NOT NULL AND NEW.submitted_sha256 IS NOT OLD.submitted_sha256)
    OR (OLD.confirmation_evidence_path IS NOT NULL AND NEW.confirmation_evidence_path IS NOT OLD.confirmation_evidence_path)
    OR (OLD.confirmation_evidence_sha256 IS NOT NULL AND NEW.confirmation_evidence_sha256 IS NOT OLD.confirmation_evidence_sha256))
BEGIN SELECT RAISE(ABORT, 'calight_archive_immutable'); END;

CREATE TRIGGER work_reports_submitted_no_delete BEFORE DELETE ON work_reports
WHEN OLD.status <> 'draft' AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_archive_immutable'); END;

-- 5. Abgeschlossene Aufmaße werden nicht gelöscht (ihre archivierten PDFs bleiben zuordenbar).
CREATE TRIGGER measurements_completed_no_delete BEFORE DELETE ON measurements
WHEN OLD.status <> 'draft' AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_archive_immutable'); END;
