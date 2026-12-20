-- Phase 5.2: Abrechnungsverwaltung (docs/BILLING_CONCEPT.md, Abschnitte 6.3, 7, 11.3).
--
-- Calight bereitet Abrechnungen vor, ordnet extern erstellte Rechnungen zu und dokumentiert sie.
-- Die verbindliche Rechnungsstellung erfolgt in einer beliebigen Buchhaltungssoftware (oder manuell);
-- Calight ist von ihr unabhängig. Externe Angaben heißen deshalb allgemein external_* (Belegnummer,
-- Belegdatum, Beträge, optionale Referenz und Buchhaltungssoftware). Die interne Abrechnungsnummer
-- (Nummernkreis „billing“, Präfix ABR) ist unabhängig von der externen Belegnummer.
--
-- Das Datenmodell trägt bereits die späteren Phasen (Korrekturen, Gutschriften, Stornos,
-- Ersatzrechnungen, Rapport- und Aufmaßzeilen, Abschlagsverrechnung, Schluss- und Sammelrechnungen,
-- Ausbuchungen). Phase 5.2 nutzt davon nur Rechnung, Teilrechnung und Abschlagsrechnung mit den
-- Zeilenarten manual, flat, progress_amount und unassigned_amount (Prüfung im Dienst).
--
-- Status: draft → prepared → booked bzw. prepared → discarded; Nacherfassung draft → booked in
-- derselben Transaktion. Gebuchte Belege sind unveränderlich bis auf die protokollierte
-- Berichtigung der externen Referenzdaten. Bestehende Daten werden nicht verändert; Auftragsbeschreibungen
-- werden weder ausgewertet noch übernommen. Alle vorhandenen Aufträge erhalten lediglich das
-- Kennzeichen „Abrechnungsstand zu prüfen“ (E11).

INSERT INTO number_ranges
    (id, code, label, prefix, format, minimum_length, next_counter, reset_mode, manual_numbers_allowed, created_at, updated_at)
VALUES
    ('00000000-0000-4000-8000-000000000015', 'billing', 'Abrechnungen', 'ABR', '{K}{JJJJ}{MM}{NR}', 3, 1, 'none', 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);

-- Auftrag: optionaler abweichender Rechnungsempfänger (Kundenrolle + Anschrift, E12) und Prüfkennzeichen.
ALTER TABLE orders ADD COLUMN billing_recipient_customer_id TEXT REFERENCES customers(id) ON DELETE RESTRICT;
ALTER TABLE orders ADD COLUMN billing_recipient_address_key TEXT NOT NULL DEFAULT '';
ALTER TABLE orders ADD COLUMN billing_review_required INTEGER NOT NULL DEFAULT 0 CHECK (billing_review_required IN (0, 1));
ALTER TABLE orders ADD COLUMN billing_reviewed_at TEXT;
ALTER TABLE orders ADD COLUMN billing_reviewed_by_user_id TEXT REFERENCES users(id) ON DELETE RESTRICT;
-- Vor Einführung der Abrechnungsverwaltung angelegte Aufträge: Abrechnungsstand unbekannt (E11).
UPDATE orders SET billing_review_required = 1;

CREATE TABLE billings (
    id TEXT PRIMARY KEY,
    billing_number TEXT UNIQUE,
    kind TEXT NOT NULL CHECK (kind IN ('invoice', 'partial', 'progress', 'final', 'replacement', 'client_credit', 'credit', 'cancellation', 'write_off')),
    final_mode TEXT CHECK (final_mode IS NULL OR final_mode IN ('total', 'remaining')),
    status TEXT NOT NULL CHECK (status IN ('draft', 'prepared', 'booked', 'discarded')),
    origin TEXT NOT NULL CHECK (origin IN ('prepared', 'recorded', 'legacy')),
    title TEXT NOT NULL DEFAULT '',
    customer_id TEXT NOT NULL,
    -- Auftrag des Belegs; leer nur für spätere Sammelrechnungen (Zeilen tragen immer ihren Auftrag).
    order_id TEXT,
    recipient_customer_id TEXT,
    recipient_address_key TEXT NOT NULL DEFAULT '',
    -- Historischer Empfänger-Snapshot (JSON) beim Vorbereiten bzw. Erfassen; spätere Kontaktänderungen wirken nicht.
    recipient_snapshot TEXT,
    related_billing_id TEXT,
    reason_code TEXT,
    reason_text TEXT NOT NULL DEFAULT '',
    release_mode TEXT CHECK (release_mode IS NULL OR release_mode IN ('none', 'partial', 'full')),
    period_from TEXT,
    period_to TEXT,
    prepared_net_total TEXT,
    -- Externer Buchhaltungsbeleg (anbieterunabhängig). external_number_key: normalisierte Nummer für den Doppelschutz.
    external_system TEXT NOT NULL DEFAULT '',
    external_issuer TEXT NOT NULL DEFAULT '',
    external_number TEXT,
    external_number_key TEXT,
    external_kind_label TEXT NOT NULL DEFAULT '',
    external_date TEXT,
    external_net_total TEXT,
    external_gross_total TEXT,
    external_reference TEXT NOT NULL DEFAULT '',
    difference_reason TEXT NOT NULL DEFAULT '',
    -- Nacherfassung an einem bereits kaufmännisch abgeschlossenen Auftrag (Beleg vor dem Abschluss entstanden).
    recorded_after_closure INTEGER NOT NULL DEFAULT 0 CHECK (recorded_after_closure IN (0, 1)),
    notes TEXT NOT NULL DEFAULT '',
    version INTEGER NOT NULL DEFAULT 1 CHECK (version > 0),
    created_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    prepared_by_user_id TEXT,
    prepared_at TEXT,
    booked_by_user_id TEXT,
    booked_at TEXT,
    discarded_by_user_id TEXT,
    discarded_at TEXT,
    discard_reason TEXT NOT NULL DEFAULT '',
    updated_at TEXT NOT NULL,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (recipient_customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
    FOREIGN KEY (related_billing_id) REFERENCES billings(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (prepared_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (booked_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (discarded_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK ((kind = 'final') = (final_mode IS NOT NULL)),
    CHECK (kind NOT IN ('credit', 'cancellation', 'replacement') OR related_billing_id IS NOT NULL),
    CHECK (period_from IS NULL OR period_to IS NULL OR period_to >= period_from),
    CHECK ((status = 'draft') = (billing_number IS NULL)),
    CHECK (status NOT IN ('prepared') OR prepared_net_total IS NOT NULL),
    CHECK (kind <> 'write_off' OR (external_number IS NULL AND external_net_total IS NULL)),
    CHECK (status <> 'booked' OR kind = 'write_off' OR (external_number IS NOT NULL AND external_number_key IS NOT NULL
        AND external_date IS NOT NULL AND external_net_total IS NOT NULL AND booked_at IS NOT NULL)),
    CHECK (external_net_total IS NULL OR CAST(external_net_total AS REAL) >= 0),
    CHECK (external_gross_total IS NULL OR CAST(external_gross_total AS REAL) >= 0),
    CHECK (status <> 'discarded' OR (trim(discard_reason) <> '' AND discarded_at IS NOT NULL)),
    CHECK (status <> 'booked' OR recipient_snapshot IS NOT NULL OR kind = 'write_off')
);
CREATE INDEX idx_billings_order ON billings(order_id, status);
CREATE INDEX idx_billings_customer ON billings(customer_id, status);
CREATE INDEX idx_billings_related ON billings(related_billing_id);
CREATE INDEX idx_billings_external_date ON billings(external_date);
-- Doppelschutz: dieselbe externe Belegnummer desselben Ausstellers nur einmal gebucht.
CREATE UNIQUE INDEX idx_billings_external_unique ON billings(external_system, external_issuer, external_number_key)
    WHERE status = 'booked' AND external_number_key IS NOT NULL;

CREATE TABLE billing_lines (
    id TEXT PRIMARY KEY,
    billing_id TEXT NOT NULL,
    sort_order INTEGER NOT NULL,
    order_id TEXT NOT NULL,
    line_kind TEXT NOT NULL CHECK (line_kind IN ('position', 'work_report_item', 'manual', 'flat', 'progress_amount', 'progress_deduction',
        'release', 'amount_correction', 'unassigned_amount')),
    target_source_type TEXT,
    target_source_id TEXT,
    target_node_id TEXT,
    work_report_id TEXT,
    work_report_billing_item_id TEXT,
    related_line_id TEXT,
    description TEXT NOT NULL DEFAULT '',
    quantity TEXT,
    unit TEXT NOT NULL DEFAULT '',
    unit_price TEXT,
    line_total TEXT NOT NULL,
    effect TEXT NOT NULL DEFAULT 'billed' CHECK (effect IN ('billed', 'not_charged')),
    created_at TEXT NOT NULL,
    FOREIGN KEY (billing_id) REFERENCES billings(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (work_report_id) REFERENCES work_reports(id) ON DELETE RESTRICT,
    FOREIGN KEY (related_line_id) REFERENCES billing_lines(id) ON DELETE RESTRICT,
    CHECK (line_kind <> 'position' OR (target_source_type IS NOT NULL AND target_source_id IS NOT NULL AND target_node_id IS NOT NULL)),
    CHECK (line_kind <> 'work_report_item' OR (work_report_id IS NOT NULL AND work_report_billing_item_id IS NOT NULL)),
    CHECK (line_kind NOT IN ('release', 'progress_deduction') OR related_line_id IS NOT NULL)
);
CREATE INDEX idx_billing_lines_billing ON billing_lines(billing_id, sort_order);
CREATE INDEX idx_billing_lines_order ON billing_lines(order_id);
CREATE INDEX idx_billing_lines_target ON billing_lines(target_source_type, target_source_id, target_node_id);
CREATE INDEX idx_billing_lines_work_item ON billing_lines(work_report_billing_item_id);
CREATE INDEX idx_billing_lines_related ON billing_lines(related_line_id);

-- Unveränderlicher Verlauf (ohne Beträge im Freitext; Berichtigungen mit Vorher-/Nachher-Werten als JSON).
CREATE TABLE billing_events (
    id TEXT PRIMARY KEY,
    billing_id TEXT NOT NULL,
    action TEXT NOT NULL CHECK (action IN ('created', 'updated', 'prepared', 'discarded', 'booked', 'recorded',
        'reference_corrected', 'file_added', 'file_replaced')),
    before_json TEXT,
    after_json TEXT,
    note TEXT NOT NULL DEFAULT '',
    user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (billing_id) REFERENCES billings(id) ON DELETE RESTRICT,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK (action <> 'reference_corrected' OR (before_json IS NOT NULL AND after_json IS NOT NULL AND trim(note) <> '')),
    CHECK (action <> 'file_replaced' OR trim(note) <> '')
);
CREATE INDEX idx_billing_events_billing ON billing_events(billing_id, created_at);

-- Dateien: hochgeladene externe Rechnungs-PDFs und (ab Phase 5.7) archivierte Aufstellungen.
-- Ersetzte Dateien bleiben erhalten (status = replaced).
CREATE TABLE billing_files (
    id TEXT PRIMARY KEY,
    billing_id TEXT NOT NULL,
    kind TEXT NOT NULL CHECK (kind IN ('external_invoice', 'statement')),
    status TEXT NOT NULL DEFAULT 'current' CHECK (status IN ('current', 'replaced')),
    original_name TEXT NOT NULL,
    mime_type TEXT NOT NULL,
    size_bytes INTEGER NOT NULL CHECK (size_bytes > 0),
    sha256 TEXT NOT NULL,
    storage_path TEXT NOT NULL UNIQUE,
    uploaded_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    replaced_at TEXT,
    replaced_by_user_id TEXT,
    FOREIGN KEY (billing_id) REFERENCES billings(id) ON DELETE RESTRICT,
    FOREIGN KEY (uploaded_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (replaced_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK ((status = 'replaced') = (replaced_at IS NOT NULL))
);
CREATE UNIQUE INDEX idx_billing_files_current ON billing_files(billing_id, kind) WHERE status = 'current';

-- Integrität --------------------------------------------------------------------------------------

-- Jede Abrechnung beginnt als Entwurf (Nacherfassung wird in derselben Transaktion gebucht).
CREATE TRIGGER billings_insert_draft BEFORE INSERT ON billings
WHEN NEW.status <> 'draft'
BEGIN SELECT RAISE(ABORT, 'calight_billing_invalid'); END;

-- Zulässige Statuswechsel.
CREATE TRIGGER billings_status_transition BEFORE UPDATE OF status ON billings
WHEN NEW.status IS NOT OLD.status AND NOT EXISTS (SELECT 1 FROM system_purge_guard) AND NOT (
    (OLD.status = 'draft' AND NEW.status = 'prepared' AND OLD.origin = 'prepared')
    OR (OLD.status = 'prepared' AND NEW.status IN ('booked', 'discarded'))
    OR (OLD.status = 'draft' AND NEW.status = 'booked' AND OLD.origin IN ('recorded', 'legacy')))
BEGIN SELECT RAISE(ABORT, 'calight_billing_invalid'); END;

-- Kaufmännisch abgeschlossene Aufträge: keine neue Abrechnung anlegen oder vorbereiten (Sperrmatrix 6.4);
-- die Nacherfassung bereits entstandener Belege bleibt möglich.
CREATE TRIGGER billings_closed_insert BEFORE INSERT ON billings
WHEN NEW.origin = 'prepared' AND NEW.order_id IS NOT NULL
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER billings_closed_prepare BEFORE UPDATE OF status ON billings
WHEN NEW.status = 'prepared' AND OLD.status = 'draft'
    AND EXISTS (SELECT 1 FROM billing_lines l JOIN orders o ON o.id = l.order_id WHERE l.billing_id = NEW.id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

-- Ab dem Vorbereiten unveränderlich: Inhalt, Zuordnung, Empfänger und Vorbereitungsstand.
CREATE TRIGGER billings_frozen_content BEFORE UPDATE ON billings
WHEN OLD.status <> 'draft' AND NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (
    NEW.billing_number IS NOT OLD.billing_number OR NEW.kind IS NOT OLD.kind OR NEW.final_mode IS NOT OLD.final_mode
    OR NEW.origin IS NOT OLD.origin OR NEW.title IS NOT OLD.title OR NEW.customer_id IS NOT OLD.customer_id
    OR NEW.order_id IS NOT OLD.order_id OR NEW.recipient_customer_id IS NOT OLD.recipient_customer_id
    OR NEW.recipient_address_key IS NOT OLD.recipient_address_key OR NEW.recipient_snapshot IS NOT OLD.recipient_snapshot
    OR NEW.related_billing_id IS NOT OLD.related_billing_id OR NEW.reason_code IS NOT OLD.reason_code
    OR NEW.reason_text IS NOT OLD.reason_text OR NEW.release_mode IS NOT OLD.release_mode
    OR NEW.period_from IS NOT OLD.period_from OR NEW.period_to IS NOT OLD.period_to
    OR NEW.prepared_net_total IS NOT OLD.prepared_net_total OR NEW.notes IS NOT OLD.notes
    OR NEW.created_by_user_id IS NOT OLD.created_by_user_id OR NEW.created_at IS NOT OLD.created_at
    OR NEW.prepared_by_user_id IS NOT OLD.prepared_by_user_id OR NEW.prepared_at IS NOT OLD.prepared_at)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

-- Gebuchte Belege: Buchungs- und Verwerfungsangaben unveränderlich; externe Referenzdaten nur über
-- die protokollierte Berichtigung (Dienst schreibt das Ereignis in derselben Transaktion).
CREATE TRIGGER billings_frozen_booking BEFORE UPDATE ON billings
WHEN OLD.status = 'booked' AND NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (
    NEW.booked_by_user_id IS NOT OLD.booked_by_user_id OR NEW.booked_at IS NOT OLD.booked_at
    OR NEW.recorded_after_closure IS NOT OLD.recorded_after_closure
    OR NEW.discarded_by_user_id IS NOT OLD.discarded_by_user_id OR NEW.discarded_at IS NOT OLD.discarded_at
    OR NEW.discard_reason IS NOT OLD.discard_reason)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billings_frozen_discarded BEFORE UPDATE ON billings
WHEN OLD.status = 'discarded' AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billings_no_delete BEFORE DELETE ON billings
WHEN OLD.status <> 'draft' AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

-- Zeilen nur im Entwurf änderbar.
CREATE TRIGGER billing_lines_insert_draft BEFORE INSERT ON billing_lines
WHEN NOT EXISTS (SELECT 1 FROM billings b WHERE b.id = NEW.billing_id AND b.status = 'draft')
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billing_lines_update_draft BEFORE UPDATE ON billing_lines
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND NOT EXISTS (SELECT 1 FROM billings b WHERE b.id = OLD.billing_id AND b.status = 'draft')
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billing_lines_delete_draft BEFORE DELETE ON billing_lines
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND NOT EXISTS (SELECT 1 FROM billings b WHERE b.id = OLD.billing_id AND b.status = 'draft')
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

-- Verlauf unveränderlich; Entwürfe ohne Nummer dürfen samt Verlauf gelöscht werden.
CREATE TRIGGER billing_events_no_update BEFORE UPDATE ON billing_events
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billing_events_no_delete BEFORE DELETE ON billing_events
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND NOT EXISTS (SELECT 1 FROM billings b WHERE b.id = OLD.billing_id AND b.status = 'draft')
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

-- Dateien werden nie gelöscht; einzige Änderung: aktuelle Datei als ersetzt kennzeichnen.
CREATE TRIGGER billing_files_no_delete BEFORE DELETE ON billing_files
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billing_files_update BEFORE UPDATE ON billing_files
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (
    OLD.status <> 'current' OR NEW.status <> 'replaced'
    OR NEW.billing_id IS NOT OLD.billing_id OR NEW.kind IS NOT OLD.kind OR NEW.original_name IS NOT OLD.original_name
    OR NEW.mime_type IS NOT OLD.mime_type OR NEW.size_bytes IS NOT OLD.size_bytes OR NEW.sha256 IS NOT OLD.sha256
    OR NEW.storage_path IS NOT OLD.storage_path OR NEW.uploaded_by_user_id IS NOT OLD.uploaded_by_user_id
    OR NEW.created_at IS NOT OLD.created_at)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

-- E6: Vorbereitete Abrechnungen (Reservierungen) müssen vor dem kaufmännischen Abschluss
-- erfasst oder verworfen werden – auch gegen gleichzeitige Vorgänge.
CREATE TRIGGER orders_billing_close_prepared BEFORE UPDATE OF billing_closed_at ON orders
WHEN NEW.billing_closed_at IS NOT NULL AND OLD.billing_closed_at IS NULL
    AND EXISTS (SELECT 1 FROM billings b WHERE b.status = 'prepared'
        AND (b.order_id = NEW.id OR EXISTS (SELECT 1 FROM billing_lines l WHERE l.billing_id = b.id AND l.order_id = NEW.id)))
BEGIN SELECT RAISE(ABORT, 'calight_billing_prepared_open'); END;
