-- Calight 1.0.0 – Grundmigration (konsolidierter Schemastand).
--
-- Entspricht exakt dem Ergebnis der Entwicklungsmigrationen 0001_foundation … 0085_objects_naming auf einer
-- leeren Datenbank (Git-Stand f1efcb8). Schematexte sind wörtlich aus sqlite_master übernommen, damit
-- `db:adopt-baseline` bestehende Entwicklungsdatenbanken durch exakten Vergleich prüfen kann.
-- Nachweis: `php bin/console db:baseline-compare --legacy=<Verzeichnis mit 0001–0085>`, docs/migrations.md.
--
-- Ab Version 1.0.0 unveränderlich. Schemaänderungen nur als neue Migration 0002_… usw.
-- Reihenfolge: Tabellen, Startdaten, Indizes, Sichten, Trigger (in ursprünglicher Erstellungsreihenfolge).

-- ------------------------------------------------------------------ Tabellen

CREATE TABLE number_ranges (
    id TEXT PRIMARY KEY,
    code TEXT NOT NULL UNIQUE,
    label TEXT NOT NULL,
    prefix TEXT NOT NULL,
    format TEXT NOT NULL,
    minimum_length INTEGER NOT NULL DEFAULT 3 CHECK (minimum_length BETWEEN 1 AND 12),
    next_counter INTEGER NOT NULL DEFAULT 1 CHECK (next_counter > 0),
    reset_mode TEXT NOT NULL DEFAULT 'none' CHECK (reset_mode IN ('none', 'yearly', 'monthly')),
    counter_period TEXT,
    manual_numbers_allowed INTEGER NOT NULL DEFAULT 1 CHECK (manual_numbers_allowed IN (0, 1)),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE assigned_numbers (
    id TEXT PRIMARY KEY,
    number_range_id TEXT NOT NULL,
    business_number TEXT NOT NULL,
    entity_type TEXT NOT NULL,
    entity_id TEXT NOT NULL,
    counter_value INTEGER,
    assigned_manually INTEGER NOT NULL DEFAULT 0 CHECK (assigned_manually IN (0, 1)),
    assigned_at TEXT NOT NULL,
    FOREIGN KEY (number_range_id) REFERENCES number_ranges(id) ON DELETE RESTRICT,
    UNIQUE (number_range_id, business_number),
    UNIQUE (entity_type, entity_id)
);

CREATE TABLE master_categories (
    id TEXT PRIMARY KEY,
    parent_id TEXT,
    name TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1)),
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (parent_id) REFERENCES master_categories(id) ON DELETE RESTRICT,
    CHECK (parent_id IS NULL OR parent_id <> id)
);

CREATE TABLE suppliers (
    id TEXT PRIMARY KEY,
    supplier_number TEXT COLLATE NOCASE UNIQUE,
    name TEXT NOT NULL,
    contact TEXT NOT NULL DEFAULT '',
    active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1)),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
, street TEXT NOT NULL DEFAULT '', house_number TEXT NOT NULL DEFAULT '', postal_code TEXT NOT NULL DEFAULT '', city TEXT NOT NULL DEFAULT '', country TEXT NOT NULL DEFAULT '', customer_number TEXT NOT NULL DEFAULT '', contact_id TEXT REFERENCES contacts(id) ON DELETE RESTRICT, role_ended_at TEXT, order_recipient TEXT NOT NULL DEFAULT '', order_email TEXT NOT NULL DEFAULT '', notes TEXT NOT NULL DEFAULT '');

CREATE TABLE cost_items (
    id TEXT PRIMARY KEY,
    article_number TEXT COLLATE NOCASE UNIQUE,
    name TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    category_id TEXT,
    calculation_type TEXT NOT NULL CHECK (calculation_type IN ('material', 'labor', 'external', 'other')),
    unit TEXT NOT NULL,
    cost_price TEXT NOT NULL,
    markup_percent TEXT NOT NULL,
    supplier_id TEXT,
    supplier_article_number TEXT NOT NULL DEFAULT '',
    copied_from_id TEXT,
    active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1)),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (category_id) REFERENCES master_categories(id) ON DELETE RESTRICT,
    FOREIGN KEY (supplier_id) REFERENCES suppliers(id) ON DELETE RESTRICT,
    FOREIGN KEY (copied_from_id) REFERENCES cost_items(id) ON DELETE SET NULL
);

CREATE TABLE service_templates (
    id TEXT PRIMARY KEY,
    short_text TEXT NOT NULL,
    long_text TEXT NOT NULL DEFAULT '',
    unit TEXT NOT NULL,
    copied_from_id TEXT,
    active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1)),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL, article_number TEXT COLLATE NOCASE, trailing_text_id TEXT REFERENCES trailing_texts(id) ON DELETE RESTRICT,
    FOREIGN KEY (copied_from_id) REFERENCES service_templates(id) ON DELETE SET NULL
);

CREATE TABLE service_template_components (
    id TEXT PRIMARY KEY,
    service_template_id TEXT NOT NULL,
    master_data_id TEXT,
    name TEXT NOT NULL,
    calculation_type TEXT NOT NULL CHECK (calculation_type IN ('material', 'labor', 'external', 'other')),
    unit TEXT NOT NULL,
    quantity TEXT NOT NULL,
    cost_price TEXT NOT NULL,
    markup_percent TEXT NOT NULL,
    sort_order INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL, price_mode TEXT NOT NULL DEFAULT 'manual'
    CHECK (price_mode IN ('master', 'locked', 'manual')), source_article_number TEXT,
    FOREIGN KEY (service_template_id) REFERENCES service_templates(id) ON DELETE CASCADE,
    FOREIGN KEY (master_data_id) REFERENCES cost_items(id) ON DELETE SET NULL,
    UNIQUE (service_template_id, sort_order)
);

CREATE TABLE customers (
    id TEXT PRIMARY KEY,
    customer_number TEXT COLLATE NOCASE UNIQUE,
    customer_type TEXT NOT NULL CHECK (customer_type IN ('private', 'company')),
    company_name TEXT NOT NULL DEFAULT '',
    first_name TEXT NOT NULL DEFAULT '',
    last_name TEXT NOT NULL DEFAULT '',
    street TEXT NOT NULL DEFAULT '',
    house_number TEXT NOT NULL DEFAULT '',
    postal_code TEXT NOT NULL DEFAULT '',
    city TEXT NOT NULL DEFAULT '',
    country TEXT NOT NULL DEFAULT 'Deutschland',
    email TEXT NOT NULL DEFAULT '',
    phone TEXT NOT NULL DEFAULT '',
    website TEXT NOT NULL DEFAULT '',
    vat_id TEXT NOT NULL DEFAULT '',
    notes TEXT NOT NULL DEFAULT '',
    active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1)),
    copied_from_id TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL, contact_id TEXT REFERENCES contacts(id) ON DELETE RESTRICT, role_ended_at TEXT, invoice_email TEXT NOT NULL DEFAULT '', our_supplier_number TEXT NOT NULL DEFAULT '',
    FOREIGN KEY (copied_from_id) REFERENCES customers(id) ON DELETE SET NULL
);

CREATE TABLE customer_contacts (
    id TEXT PRIMARY KEY,
    customer_id TEXT NOT NULL,
    salutation TEXT NOT NULL DEFAULT '',
    first_name TEXT NOT NULL DEFAULT '',
    last_name TEXT NOT NULL DEFAULT '',
    function TEXT NOT NULL DEFAULT '',
    email TEXT NOT NULL DEFAULT '',
    phone TEXT NOT NULL DEFAULT '',
    mobile TEXT NOT NULL DEFAULT '',
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
);

CREATE TABLE customer_addresses (
    id TEXT PRIMARY KEY,
    customer_id TEXT NOT NULL,
    address_type TEXT NOT NULL CHECK (address_type IN ('invoice', 'site', 'other')),
    label TEXT NOT NULL DEFAULT '',
    street TEXT NOT NULL DEFAULT '',
    house_number TEXT NOT NULL DEFAULT '',
    postal_code TEXT NOT NULL DEFAULT '',
    city TEXT NOT NULL DEFAULT '',
    country TEXT NOT NULL DEFAULT 'Deutschland',
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
);

CREATE TABLE "objects" (
    id TEXT PRIMARY KEY,
    object_number TEXT COLLATE NOCASE UNIQUE,
    name TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    customer_id TEXT,
    contact_id TEXT,
    customer_name TEXT NOT NULL DEFAULT '',
    site_street TEXT NOT NULL DEFAULT '',
    site_house_number TEXT NOT NULL DEFAULT '',
    site_postal_code TEXT NOT NULL DEFAULT '',
    site_city TEXT NOT NULL DEFAULT '',
    site_country TEXT NOT NULL DEFAULT 'Deutschland',
    site_address TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'active', 'completed', 'archived')),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL, object_type TEXT
    CHECK (object_type IS NULL OR object_type IN ('building', 'site', 'facility', 'project', 'other')), version INTEGER NOT NULL DEFAULT 1,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
    FOREIGN KEY (contact_id) REFERENCES customer_contacts(id) ON DELETE SET NULL
);

CREATE TABLE document_settings (
    id INTEGER PRIMARY KEY CHECK (id = 1),
    settings_json TEXT NOT NULL,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE trailing_texts (
    id TEXT PRIMARY KEY,
    code TEXT NOT NULL COLLATE NOCASE UNIQUE,
    name TEXT NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE orders (
    id TEXT PRIMARY KEY,
    order_number TEXT NOT NULL UNIQUE,
    customer_id TEXT NOT NULL,
    object_id TEXT,
    source_offer_id TEXT UNIQUE,
    order_type TEXT NOT NULL CHECK (order_type IN ('offer','regie')),
    title TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    order_date TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open','in_progress','completed','invoiced')),
    basis_json TEXT,
    basis_sha256 TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL, original_net_total TEXT, billing_closed_at TEXT, billing_closed_by_user_id TEXT REFERENCES users(id) ON DELETE RESTRICT, billing_closure_kind TEXT, billing_closure_reason TEXT NOT NULL DEFAULT '', billing_recipient_customer_id TEXT REFERENCES customers(id) ON DELETE RESTRICT, billing_recipient_address_key TEXT NOT NULL DEFAULT '', billing_review_required INTEGER NOT NULL DEFAULT 0 CHECK (billing_review_required IN (0, 1)), billing_reviewed_at TEXT, billing_reviewed_by_user_id TEXT REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
    FOREIGN KEY (object_id) REFERENCES "objects"(id) ON DELETE RESTRICT,
    FOREIGN KEY (source_offer_id) REFERENCES offers(id) ON DELETE RESTRICT,
    CHECK ((order_type='offer' AND source_offer_id IS NOT NULL AND basis_json IS NOT NULL AND basis_sha256 IS NOT NULL)
        OR (order_type='regie' AND source_offer_id IS NULL))
);

CREATE TABLE order_status_history (
    id TEXT PRIMARY KEY,
    order_id TEXT NOT NULL,
    previous_status TEXT,
    new_status TEXT NOT NULL CHECK (new_status IN ('open','in_progress','completed','invoiced')),
    changed_at TEXT NOT NULL, changed_by_user_id TEXT REFERENCES users(id) ON DELETE RESTRICT, change_kind TEXT NOT NULL DEFAULT 'advance' CHECK (change_kind IN ('create', 'advance', 'revert')), reason TEXT NOT NULL DEFAULT '', open_items_json TEXT NOT NULL DEFAULT '[]',
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT
);

CREATE TABLE order_addenda (
    id TEXT PRIMARY KEY,
    order_id TEXT NOT NULL,
    offer_revision_id TEXT NOT NULL UNIQUE,
    revision_root_id TEXT NOT NULL UNIQUE,
    basis_json TEXT NOT NULL,
    basis_sha256 TEXT NOT NULL,
    net_total TEXT NOT NULL,
    accepted_at TEXT NOT NULL,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (offer_revision_id) REFERENCES offers(id) ON DELETE RESTRICT,
    FOREIGN KEY (revision_root_id) REFERENCES offers(id) ON DELETE RESTRICT
);

CREATE TABLE users (
    id TEXT PRIMARY KEY,
    username TEXT NOT NULL COLLATE NOCASE UNIQUE,
    password_hash TEXT NOT NULL,
    display_name TEXT NOT NULL,
    role TEXT NOT NULL DEFAULT 'office' CHECK (role IN ('admin', 'office', 'technician')),
    active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1)),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
, preferred_interface TEXT
    CHECK (preferred_interface IS NULL OR preferred_interface IN ('office', 'mobile')), session_version INTEGER NOT NULL DEFAULT 1 CHECK (session_version >= 1));

CREATE TABLE document_locks (
    document_type TEXT NOT NULL,
    document_id TEXT NOT NULL,
    user_id TEXT NOT NULL,
    token_hash TEXT NOT NULL UNIQUE,
    expires_at TEXT NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    PRIMARY KEY (document_type, document_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE employees (
    id TEXT PRIMARY KEY,
    user_id TEXT UNIQUE,
    personnel_number TEXT COLLATE NOCASE UNIQUE,
    display_name TEXT NOT NULL,
    hourly_cost_rate TEXT NOT NULL,
    active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TABLE measurements (
    id TEXT PRIMARY KEY,
    order_id TEXT NOT NULL,
    measurement_number TEXT UNIQUE,
    title TEXT NOT NULL,
    measurement_date TEXT NOT NULL,
    notes TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'completed')),
    correction_of_id TEXT,
    net_total TEXT,
    version INTEGER NOT NULL DEFAULT 1 CHECK (version > 0),
    created_by_user_id TEXT NOT NULL,
    completed_by_user_id TEXT,
    completed_at TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL, service_from TEXT, service_to TEXT, completion_sequence INTEGER,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (correction_of_id) REFERENCES measurements(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (completed_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK ((status = 'draft' AND measurement_number IS NULL AND completed_at IS NULL AND completed_by_user_id IS NULL AND net_total IS NULL)
        OR (status = 'completed' AND measurement_number IS NOT NULL AND completed_at IS NOT NULL AND completed_by_user_id IS NOT NULL AND net_total IS NOT NULL))
);

CREATE TABLE measurement_items (
    id TEXT PRIMARY KEY,
    measurement_id TEXT NOT NULL,
    source_type TEXT NOT NULL CHECK (source_type IN ('order', 'addendum')),
    source_id TEXT NOT NULL,
    node_id TEXT NOT NULL,
    position_number TEXT NOT NULL,
    short_text TEXT NOT NULL,
    unit TEXT NOT NULL,
    effective_type TEXT NOT NULL CHECK (effective_type IN ('normal', 'bedarf', 'alternative')),
    agreed_quantity TEXT NOT NULL,
    unit_price TEXT NOT NULL,
    quantity TEXT NOT NULL,
    line_total TEXT NOT NULL,
    overrun_confirmed INTEGER NOT NULL DEFAULT 0 CHECK (overrun_confirmed IN (0, 1)),
    sort_order INTEGER NOT NULL,
    FOREIGN KEY (measurement_id) REFERENCES measurements(id) ON DELETE CASCADE,
    UNIQUE (measurement_id, source_type, source_id, node_id)
);

CREATE TABLE measurement_source_totals (
    measurement_id TEXT NOT NULL,
    source_type TEXT NOT NULL CHECK (source_type IN ('order', 'addendum')),
    source_id TEXT NOT NULL,
    label TEXT NOT NULL,
    items_total TEXT NOT NULL,
    adjustable_total TEXT NOT NULL,
    adjustment_amount TEXT NOT NULL,
    net_total TEXT NOT NULL,
    PRIMARY KEY (measurement_id, source_type, source_id),
    FOREIGN KEY (measurement_id) REFERENCES measurements(id) ON DELETE CASCADE
);

CREATE TABLE work_reports (
    id TEXT PRIMARY KEY,
    customer_id TEXT NOT NULL,
    order_id TEXT,
    order_assigned_at TEXT,
    order_assigned_by_user_id TEXT,
    report_number TEXT UNIQUE,
    work_date TEXT NOT NULL,
    work_date_to TEXT,
    contact_person TEXT NOT NULL DEFAULT '',
    description TEXT NOT NULL DEFAULT '',
    notes TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'submitted', 'processed')),
    correction_of_id TEXT,
    version INTEGER NOT NULL DEFAULT 1 CHECK (version > 0),
    created_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    submitted_by_user_id TEXT,
    submitted_at TEXT,
    submitted_sha256 TEXT,
    processed_by_user_id TEXT,
    processed_at TEXT,
    net_total TEXT,
    confirmation_status TEXT NOT NULL DEFAULT 'none' CHECK (confirmation_status IN ('none', 'confirmed')),
    confirmation_method TEXT CHECK (confirmation_method IN ('on_site', 'later')),
    confirmed_by_name TEXT,
    confirmed_at TEXT,
    confirmation_recorded_by_user_id TEXT,
    confirmation_sha256 TEXT, confirmation_kind TEXT CHECK (confirmation_kind IN ('manual', 'signature', 'returned_document')), confirmation_evidence_path TEXT, confirmation_evidence_name TEXT, confirmation_evidence_mime TEXT, confirmation_evidence_size INTEGER, confirmation_evidence_sha256 TEXT, confirmation_requested_at TEXT, confirmation_requested_by_user_id TEXT REFERENCES users(id) ON DELETE RESTRICT, work_location TEXT NOT NULL DEFAULT '', superseded_by_id TEXT REFERENCES work_reports(id) ON DELETE RESTRICT, superseded_at TEXT, object_id TEXT REFERENCES "objects"(id) ON DELETE RESTRICT, contact_person_id TEXT REFERENCES contacts(id) ON DELETE RESTRICT, evaluated_replacement_confirmed_at TEXT, evaluated_replacement_confirmed_by_user_id TEXT REFERENCES users(id) ON DELETE RESTRICT, billing_mode TEXT NOT NULL DEFAULT 'effort'
    CHECK (billing_mode IN ('effort', 'flat', 'included', 'warranty', 'goodwill', 'internal', 'proof_only')),
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_assigned_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (correction_of_id) REFERENCES work_reports(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (submitted_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (processed_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (confirmation_recorded_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK ((status = 'draft' AND report_number IS NULL AND submitted_at IS NULL AND submitted_sha256 IS NULL)
        OR (status IN ('submitted', 'processed') AND report_number IS NOT NULL AND submitted_at IS NOT NULL
            AND submitted_by_user_id IS NOT NULL AND submitted_sha256 IS NOT NULL)),
    CHECK ((status = 'processed') = (processed_at IS NOT NULL AND processed_by_user_id IS NOT NULL AND net_total IS NOT NULL)),
    CHECK ((confirmation_status = 'none' AND confirmed_at IS NULL AND confirmation_sha256 IS NULL)
        OR (confirmation_status = 'confirmed' AND status <> 'draft' AND confirmed_at IS NOT NULL AND confirmed_by_name IS NOT NULL
            AND confirmation_method IS NOT NULL AND confirmation_sha256 = submitted_sha256)),
    -- Eine nachträgliche Zuordnung ist nur zusammen mit Auftrag, Zeitpunkt und Benutzer gültig.
    CHECK ((order_assigned_at IS NULL AND order_assigned_by_user_id IS NULL)
        OR (order_id IS NOT NULL AND order_assigned_at IS NOT NULL AND order_assigned_by_user_id IS NOT NULL))
);

CREATE TABLE work_report_labor (
    id TEXT PRIMARY KEY,
    report_id TEXT NOT NULL,
    employee_id TEXT,
    worker_name TEXT NOT NULL,
    hours TEXT NOT NULL,
    labor_item_id TEXT,
    labor_item_name TEXT NOT NULL DEFAULT '',
    activity TEXT NOT NULL DEFAULT '',
    sort_order INTEGER NOT NULL, work_date TEXT CHECK (work_date IS NULL OR (length(work_date) = 10 AND work_date GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]')),
    FOREIGN KEY (report_id) REFERENCES work_reports(id) ON DELETE CASCADE,
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT,
    FOREIGN KEY (labor_item_id) REFERENCES cost_items(id) ON DELETE SET NULL
);

CREATE TABLE work_report_materials (
    id TEXT PRIMARY KEY,
    report_id TEXT NOT NULL,
    quantity TEXT NOT NULL,
    unit TEXT NOT NULL DEFAULT '',
    description TEXT NOT NULL,
    sort_order INTEGER NOT NULL,
    FOREIGN KEY (report_id) REFERENCES work_reports(id) ON DELETE CASCADE
);

CREATE TABLE work_report_billing_items (
    id TEXT PRIMARY KEY,
    report_id TEXT NOT NULL,
    item_type TEXT NOT NULL CHECK (item_type IN ('labor', 'material', 'travel', 'external', 'flat', 'other')),
    description TEXT NOT NULL,
    quantity TEXT NOT NULL,
    unit TEXT NOT NULL DEFAULT '',
    unit_price TEXT NOT NULL,
    line_total TEXT NOT NULL,
    cost_item_id TEXT,
    sort_order INTEGER NOT NULL, billing_mode TEXT
    CHECK (billing_mode IS NULL OR billing_mode IN ('effort', 'flat', 'included', 'warranty', 'goodwill', 'internal', 'proof_only')), billable_quantity TEXT
    CHECK (billable_quantity IS NULL OR CAST(billable_quantity AS REAL) >= 0),
    FOREIGN KEY (report_id) REFERENCES work_reports(id) ON DELETE CASCADE,
    FOREIGN KEY (cost_item_id) REFERENCES cost_items(id) ON DELETE SET NULL
);

CREATE TABLE purchase_orders (
    id TEXT PRIMARY KEY,
    order_number TEXT NOT NULL UNIQUE,
    origin TEXT NOT NULL CHECK (origin IN ('internal', 'external')),
    status TEXT NOT NULL CHECK (status IN ('draft', 'ordered', 'cancelled')),
    delivery_status TEXT NOT NULL DEFAULT 'pending' CHECK (delivery_status IN ('pending', 'partial', 'delivered')),
    payment_status TEXT NOT NULL DEFAULT 'open' CHECK (payment_status IN ('open', 'partial', 'paid')),
    supplier_id TEXT NOT NULL,
    -- Lieferantendaten zum Zeitpunkt des Auslösens bzw. der externen Erfassung (JSON).
    supplier_snapshot TEXT,
    external_reference TEXT NOT NULL DEFAULT '',
    title TEXT NOT NULL DEFAULT '',
    order_date TEXT,
    expected_delivery_date TEXT,
    order_id TEXT,
    delivery_address TEXT NOT NULL DEFAULT '',
    notes TEXT NOT NULL DEFAULT '',
    expected_net_total TEXT,
    actual_net_total TEXT,
    revision INTEGER NOT NULL DEFAULT 0 CHECK (revision >= 0),
    issued_at TEXT,
    issued_by_user_id TEXT,
    cancelled_at TEXT,
    cancelled_by_user_id TEXT,
    version INTEGER NOT NULL DEFAULT 1 CHECK (version > 0),
    created_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL, invoiced_net_total TEXT, cost_center_id TEXT REFERENCES cost_centers(id) ON DELETE RESTRICT
    CHECK (cost_center_id IS NULL OR order_id IS NULL), contact_person_id TEXT REFERENCES contacts(id) ON DELETE RESTRICT, supplier_address_key TEXT NOT NULL DEFAULT '',
    FOREIGN KEY (supplier_id) REFERENCES suppliers(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (issued_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (cancelled_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    -- Entwürfe gibt es nur bei internen Bestellungen.
    CHECK (status <> 'draft' OR origin = 'internal'),
    CHECK ((status = 'cancelled') = (cancelled_at IS NOT NULL))
);

CREATE TABLE purchase_order_items (
    id TEXT PRIMARY KEY,
    purchase_order_id TEXT NOT NULL,
    position INTEGER NOT NULL CHECK (position > 0),
    cost_item_id TEXT,
    article_number TEXT NOT NULL DEFAULT '',
    description TEXT NOT NULL,
    quantity TEXT,
    unit TEXT NOT NULL DEFAULT '',
    unit_price TEXT,
    line_total TEXT,
    notes TEXT NOT NULL DEFAULT '',
    FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders(id) ON DELETE CASCADE,
    FOREIGN KEY (cost_item_id) REFERENCES cost_items(id) ON DELETE SET NULL,
    UNIQUE (purchase_order_id, position)
);

CREATE TABLE purchase_order_documents (
    id TEXT PRIMARY KEY,
    purchase_order_id TEXT NOT NULL,
    kind TEXT NOT NULL CHECK (kind IN ('own_order', 'order_confirmation', 'supplier_confirmation', 'delivery_note', 'invoice', 'other')),
    revision INTEGER,
    original_name TEXT NOT NULL,
    mime_type TEXT NOT NULL,
    size_bytes INTEGER NOT NULL CHECK (size_bytes > 0),
    sha256 TEXT NOT NULL,
    storage_path TEXT NOT NULL UNIQUE,
    uploaded_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (uploaded_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK ((kind = 'own_order') = (revision IS NOT NULL)),
    UNIQUE (purchase_order_id, kind, revision)
);

CREATE TABLE purchase_order_invoices (
    id TEXT PRIMARY KEY,
    purchase_order_id TEXT NOT NULL,
    invoice_number TEXT NOT NULL,
    invoice_date TEXT NOT NULL,
    net_amount TEXT NOT NULL,
    vat_amount TEXT,
    gross_amount TEXT,
    document_id TEXT,
    notes TEXT NOT NULL DEFAULT '',
    created_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL, kind TEXT NOT NULL DEFAULT 'invoice'
    CHECK (kind IN ('invoice', 'partial', 'final', 'credit', 'reversal')), final_mode TEXT
    CHECK ((kind = 'final') = (final_mode IS NOT NULL) AND (final_mode IS NULL OR final_mode IN ('additional', 'total'))), related_invoice_id TEXT
    REFERENCES purchase_order_invoices(id) ON DELETE RESTRICT
    CHECK (kind <> 'reversal' OR related_invoice_id IS NOT NULL),
    FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (document_id) REFERENCES purchase_order_documents(id) ON DELETE SET NULL,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TABLE purchase_order_confirmations (
    id TEXT PRIMARY KEY,
    purchase_order_id TEXT NOT NULL,
    confirmation_number TEXT NOT NULL DEFAULT '',
    confirmation_date TEXT NOT NULL,
    confirmed_net_total TEXT,
    confirmed_delivery_date TEXT,
    document_id TEXT,
    notes TEXT NOT NULL DEFAULT '',
    is_current INTEGER NOT NULL DEFAULT 0 CHECK (is_current IN (0, 1)),
    created_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (document_id) REFERENCES purchase_order_documents(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TABLE purchase_order_deliveries (
    id TEXT PRIMARY KEY,
    purchase_order_id TEXT NOT NULL,
    kind TEXT NOT NULL CHECK (kind IN ('partial', 'complete', 'return', 'correction')),
    delivery_date TEXT NOT NULL,
    delivery_note_number TEXT NOT NULL DEFAULT '',
    document_id TEXT,
    notes TEXT NOT NULL DEFAULT '',
    resulting_status TEXT NOT NULL CHECK (resulting_status IN ('pending', 'partial', 'delivered')),
    created_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (document_id) REFERENCES purchase_order_documents(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK (kind <> 'partial' OR resulting_status = 'partial'),
    CHECK (kind <> 'complete' OR resulting_status = 'delivered')
);

CREATE TABLE purchase_order_payments (
    id TEXT PRIMARY KEY,
    purchase_order_id TEXT NOT NULL,
    kind TEXT NOT NULL CHECK (kind IN ('payment', 'refund', 'correction')),
    payment_date TEXT NOT NULL,
    amount TEXT,
    notes TEXT NOT NULL DEFAULT '',
    resulting_status TEXT NOT NULL CHECK (resulting_status IN ('open', 'partial', 'paid')),
    created_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    -- Zahlung und Rückerstattung haben einen Betrag, eine reine Statuskorrektur nicht.
    CHECK ((kind = 'correction') = (amount IS NULL))
);

CREATE TABLE "purchase_order_history" (
    id TEXT PRIMARY KEY,
    purchase_order_id TEXT NOT NULL,
    field TEXT NOT NULL CHECK (field IN ('status', 'delivery', 'payment', 'revision', 'confirmation', 'invoice', 'cost', 'allocation', 'edit')),
    old_value TEXT,
    new_value TEXT NOT NULL,
    note TEXT NOT NULL DEFAULT '',
    user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TABLE attachments (
    id TEXT PRIMARY KEY,
    original_name TEXT NOT NULL,
    title TEXT NOT NULL DEFAULT '',
    description TEXT NOT NULL DEFAULT '',
    mime_type TEXT NOT NULL,
    size_bytes INTEGER NOT NULL CHECK (size_bytes > 0),
    sha256 TEXT NOT NULL,
    storage_path TEXT NOT NULL UNIQUE,
    uploaded_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (uploaded_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TABLE time_expenses (
    id TEXT PRIMARY KEY,
    employee_id TEXT NOT NULL,
    work_date TEXT NOT NULL,
    amount TEXT NOT NULL,
    purpose TEXT NOT NULL,
    order_id TEXT,
    receipt_path TEXT UNIQUE,
    receipt_name TEXT,
    receipt_mime TEXT,
    receipt_size INTEGER,
    receipt_sha256 TEXT,
    created_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL, cost_center_id TEXT REFERENCES cost_centers(id) ON DELETE RESTRICT
    CHECK (cost_center_id IS NULL OR order_id IS NULL),
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK ((receipt_path IS NULL) = (receipt_name IS NULL))
);

CREATE TABLE operational_settings (
    setting_key TEXT PRIMARY KEY,
    setting_value TEXT NOT NULL,
    updated_by_user_id TEXT,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TABLE cost_centers (
    id TEXT PRIMARY KEY,
    number TEXT NOT NULL COLLATE NOCASE UNIQUE CHECK (length(trim(number)) BETWEEN 1 AND 20),
    name TEXT NOT NULL CHECK (length(trim(name)) BETWEEN 1 AND 120),
    description TEXT NOT NULL DEFAULT '',
    active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1)),
    version INTEGER NOT NULL DEFAULT 1 CHECK (version > 0),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE purchase_order_allocations (
    id TEXT PRIMARY KEY,
    purchase_order_id TEXT NOT NULL,
    order_id TEXT,
    cost_center_id TEXT,
    amount TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders(id) ON DELETE CASCADE,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (cost_center_id) REFERENCES cost_centers(id) ON DELETE RESTRICT,
    CHECK ((order_id IS NULL) <> (cost_center_id IS NULL)),
    UNIQUE (purchase_order_id, order_id),
    UNIQUE (purchase_order_id, cost_center_id)
);

CREATE TABLE daily_reports (
    id TEXT PRIMARY KEY,
    customer_id TEXT,
    object_id TEXT,
    order_id TEXT,
    order_assigned_at TEXT,
    order_assigned_by_user_id TEXT,
    labor_counts_for_order INTEGER NOT NULL DEFAULT 0 CHECK (labor_counts_for_order IN (0, 1)),
    labor_assigned_at TEXT,
    labor_assigned_by_user_id TEXT,
    report_date TEXT NOT NULL,
    title TEXT NOT NULL DEFAULT '',
    activities TEXT NOT NULL,
    notes TEXT NOT NULL DEFAULT '',
    created_by_user_id TEXT NOT NULL,
    version INTEGER NOT NULL DEFAULT 1 CHECK (version > 0),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    cost_center_id TEXT REFERENCES cost_centers(id) ON DELETE RESTRICT
    CHECK (cost_center_id IS NULL OR order_id IS NULL), status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'submitted', 'approved', 'reopened', 'cancelled')), submitted_once INTEGER NOT NULL DEFAULT 0 CHECK (submitted_once IN (0, 1)),
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
    FOREIGN KEY (object_id) REFERENCES "objects"(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_assigned_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (labor_assigned_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK (order_id IS NOT NULL OR labor_counts_for_order = 0),
    CHECK ((order_assigned_at IS NULL) = (order_assigned_by_user_id IS NULL)),
    CHECK ((labor_assigned_at IS NULL) = (labor_assigned_by_user_id IS NULL))
);

CREATE TABLE daily_report_time_entries (
    id TEXT PRIMARY KEY,
    report_id TEXT NOT NULL,
    employee_id TEXT NOT NULL,
    work_date TEXT NOT NULL,
    duration_hours TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    target_kind TEXT NOT NULL DEFAULT 'order' CHECK (target_kind IN ('order','title','position')),
    target_basis_type TEXT CHECK (target_basis_type IN ('order','addendum')),
    target_basis_id TEXT,
    target_node_id TEXT,
    hourly_cost_rate_snapshot TEXT NOT NULL,
    labor_cost TEXT NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    updated_by_user_id TEXT REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (report_id) REFERENCES daily_reports(id) ON DELETE CASCADE,
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT,
    CHECK ((target_kind='order' AND target_basis_type IS NULL AND target_basis_id IS NULL AND target_node_id IS NULL)
        OR (target_kind IN ('title','position') AND target_basis_type IS NOT NULL AND target_basis_id IS NOT NULL AND target_node_id IS NOT NULL))
);

CREATE TABLE daily_report_attachments (
    id TEXT PRIMARY KEY,
    report_id TEXT NOT NULL,
    original_name TEXT NOT NULL,
    mime_type TEXT NOT NULL,
    size_bytes INTEGER NOT NULL CHECK (size_bytes > 0),
    sha256 TEXT NOT NULL,
    storage_path TEXT NOT NULL UNIQUE,
    uploaded_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (report_id) REFERENCES daily_reports(id) ON DELETE CASCADE,
    FOREIGN KEY (uploaded_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TABLE daily_report_order_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    report_id TEXT NOT NULL,
    previous_order_id TEXT,
    order_id TEXT,
    changed_by_user_id TEXT NOT NULL,
    changed_at TEXT NOT NULL,
    previous_cost_center_id TEXT REFERENCES cost_centers(id) ON DELETE RESTRICT,
    cost_center_id TEXT REFERENCES cost_centers(id) ON DELETE RESTRICT,
    FOREIGN KEY (report_id) REFERENCES daily_reports(id) ON DELETE CASCADE,
    FOREIGN KEY (previous_order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (changed_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TABLE material_requests (
    id TEXT PRIMARY KEY,
    customer_id TEXT,
    order_id TEXT,
    cost_center_id TEXT,
    daily_report_id TEXT,
    description TEXT NOT NULL,
    notes TEXT NOT NULL DEFAULT '',
    needed_by TEXT,
    status TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'done')),
    created_by_user_id TEXT NOT NULL,
    completed_by_user_id TEXT,
    completed_at TEXT,
    version INTEGER NOT NULL DEFAULT 1 CHECK (version > 0),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (cost_center_id) REFERENCES cost_centers(id) ON DELETE RESTRICT,
    CHECK (cost_center_id IS NULL OR order_id IS NULL),
    FOREIGN KEY (daily_report_id) REFERENCES daily_reports(id) ON DELETE SET NULL,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (completed_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK ((status = 'open' AND completed_at IS NULL AND completed_by_user_id IS NULL)
        OR (status = 'done' AND completed_at IS NOT NULL AND completed_by_user_id IS NOT NULL))
);

CREATE TABLE purchase_order_material_requests (
    purchase_order_id TEXT NOT NULL,
    material_request_id TEXT NOT NULL,
    PRIMARY KEY (purchase_order_id, material_request_id),
    FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders(id) ON DELETE CASCADE,
    FOREIGN KEY (material_request_id) REFERENCES material_requests(id) ON DELETE CASCADE
);

CREATE TABLE time_entries (
    id TEXT PRIMARY KEY,
    employee_id TEXT NOT NULL,
    work_date TEXT NOT NULL,
    source_kind TEXT NOT NULL DEFAULT 'manual' CHECK (source_kind IN ('manual', 'daily_report', 'work_report')),
    daily_report_entry_id TEXT UNIQUE,
    work_report_labor_id TEXT UNIQUE,
    start_time TEXT CHECK (start_time IS NULL OR length(start_time) = 5),
    end_time TEXT CHECK (end_time IS NULL OR length(end_time) = 5),
    ends_next_day INTEGER NOT NULL DEFAULT 0 CHECK (ends_next_day IN (0, 1)),
    break_minutes INTEGER NOT NULL DEFAULT 0 CHECK (break_minutes >= 0),
    net_minutes INTEGER NOT NULL CHECK (net_minutes > 0),
    travel_minutes INTEGER NOT NULL DEFAULT 0 CHECK (travel_minutes >= 0 AND travel_minutes <= net_minutes),
    assignment_kind TEXT CHECK (assignment_kind IS NULL OR assignment_kind IN ('regular', 'external')),
    activity TEXT NOT NULL CHECK (activity IN ('work', 'travel', 'preparation', 'internal', 'other')),
    order_id TEXT,
    notes TEXT NOT NULL DEFAULT '',
    hourly_cost_rate_snapshot TEXT,
    version INTEGER NOT NULL DEFAULT 1 CHECK (version > 0),
    created_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    updated_by_user_id TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    cost_center_id TEXT, work_location TEXT NOT NULL DEFAULT '',
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT,
    FOREIGN KEY (daily_report_entry_id) REFERENCES daily_report_time_entries(id) ON DELETE CASCADE,
    FOREIGN KEY (work_report_labor_id) REFERENCES work_report_labor(id) ON DELETE CASCADE,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (cost_center_id) REFERENCES cost_centers(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    -- Genau eine Herkunft.
    CHECK ((source_kind = 'manual' AND daily_report_entry_id IS NULL AND work_report_labor_id IS NULL)
        OR (source_kind = 'daily_report' AND daily_report_entry_id IS NOT NULL AND work_report_labor_id IS NULL)
        OR (source_kind = 'work_report' AND work_report_labor_id IS NOT NULL AND daily_report_entry_id IS NULL)),
    -- Höchstens ein Kostenziel; Rapportstunden nie auf Kostenstellen.
    CHECK (cost_center_id IS NULL OR (order_id IS NULL AND source_kind IN ('manual', 'daily_report'))),
    -- Uhrzeiten nur paarweise; ohne Uhrzeiten keine Pause und kein Folgetag.
    CHECK ((start_time IS NULL) = (end_time IS NULL)),
    CHECK (start_time IS NOT NULL OR (break_minutes = 0 AND ends_next_day = 0)),
    -- Mit Uhrzeiten entspricht die Nettozeit exakt Ende − Beginn − Pause.
    CHECK (start_time IS NULL OR net_minutes + break_minutes =
        ((CAST(substr(end_time, 1, 2) AS INTEGER) * 60 + CAST(substr(end_time, 4, 2) AS INTEGER)) + ends_next_day * 1440)
        - (CAST(substr(start_time, 1, 2) AS INTEGER) * 60 + CAST(substr(start_time, 4, 2) AS INTEGER)))
);

CREATE TABLE time_submissions (
    id TEXT PRIMARY KEY,
    employee_id TEXT NOT NULL,
    period_type TEXT NOT NULL CHECK (period_type IN ('week', 'month')),
    period_key TEXT NOT NULL,
    from_date TEXT NOT NULL,
    to_date TEXT NOT NULL CHECK (to_date >= from_date),
    status TEXT NOT NULL CHECK (status IN ('submitted', 'approved', 'returned')),
    -- Prüfergebnis bei Einreichung (Warnungen, Summen) als JSON.
    summary_json TEXT NOT NULL,
    submitted_by_user_id TEXT NOT NULL,
    submitted_at TEXT NOT NULL,
    decided_by_user_id TEXT,
    decided_at TEXT,
    decision_comment TEXT NOT NULL DEFAULT '',
    warnings_acknowledged INTEGER NOT NULL DEFAULT 0 CHECK (warnings_acknowledged IN (0, 1)),
    version INTEGER NOT NULL DEFAULT 1 CHECK (version > 0),
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT,
    FOREIGN KEY (submitted_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (decided_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK ((status = 'submitted') = (decided_at IS NULL))
);

CREATE TABLE time_day_locks (
    employee_id TEXT NOT NULL,
    work_date TEXT NOT NULL CHECK (length(work_date) = 10),
    status TEXT NOT NULL CHECK (status IN ('submitted', 'approved', 'reopened')),
    submission_id TEXT,
    updated_by_user_id TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    PRIMARY KEY (employee_id, work_date),
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT,
    FOREIGN KEY (submission_id) REFERENCES time_submissions(id) ON DELETE RESTRICT,
    FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK (status = 'reopened' OR submission_id IS NOT NULL)
);

CREATE TABLE time_lock_events (
    id TEXT PRIMARY KEY,
    employee_id TEXT NOT NULL,
    from_date TEXT NOT NULL,
    to_date TEXT NOT NULL,
    action TEXT NOT NULL CHECK (action IN ('submit', 'approve', 'return', 'reopen')),
    submission_id TEXT,
    reason TEXT NOT NULL DEFAULT '',
    user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT,
    FOREIGN KEY (submission_id) REFERENCES time_submissions(id) ON DELETE RESTRICT,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK (action NOT IN ('return', 'reopen') OR length(trim(reason)) > 0)
);

CREATE TABLE time_statements (
    id TEXT PRIMARY KEY,
    employee_id TEXT NOT NULL,
    period_type TEXT NOT NULL CHECK (period_type IN ('week', 'month')),
    period_key TEXT NOT NULL,
    from_date TEXT NOT NULL,
    to_date TEXT NOT NULL,
    revision INTEGER NOT NULL CHECK (revision > 0),
    status TEXT NOT NULL CHECK (status IN ('current', 'superseded')),
    submission_id TEXT,
    snapshot_json TEXT NOT NULL,
    file_name TEXT NOT NULL,
    storage_path TEXT NOT NULL UNIQUE,
    sha256 TEXT NOT NULL,
    size_bytes INTEGER NOT NULL,
    created_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    superseded_at TEXT,
    superseded_by_user_id TEXT,
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT,
    FOREIGN KEY (submission_id) REFERENCES time_submissions(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (superseded_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    UNIQUE (employee_id, period_type, period_key, revision),
    CHECK ((status = 'superseded') = (superseded_at IS NOT NULL))
);

CREATE TABLE time_day_details (
    employee_id TEXT NOT NULL,
    work_date TEXT NOT NULL,
    travel_category TEXT NOT NULL DEFAULT 'none' CHECK (travel_category IN ('none', 'single_short', 'single_long', 'arrival', 'full', 'departure')),
    abroad INTEGER NOT NULL DEFAULT 0 CHECK (abroad IN (0, 1)),
    absence_minutes INTEGER CHECK (absence_minutes IS NULL OR absence_minutes BETWEEN 0 AND 1440),
    overnight INTEGER NOT NULL DEFAULT 0 CHECK (overnight IN (0, 1)),
    meal_breakfast INTEGER NOT NULL DEFAULT 0 CHECK (meal_breakfast IN (0, 1)),
    meal_lunch INTEGER NOT NULL DEFAULT 0 CHECK (meal_lunch IN (0, 1)),
    meal_dinner INTEGER NOT NULL DEFAULT 0 CHECK (meal_dinner IN (0, 1)),
    location TEXT NOT NULL DEFAULT '',
    notes TEXT NOT NULL DEFAULT '',
    updated_by_user_id TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    PRIMARY KEY (employee_id, work_date),
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT,
    FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TABLE time_private_trips (
    id TEXT PRIMARY KEY,
    employee_id TEXT NOT NULL,
    work_date TEXT NOT NULL,
    kilometers TEXT NOT NULL,
    route TEXT NOT NULL DEFAULT '',
    purpose TEXT NOT NULL DEFAULT '',
    order_id TEXT,
    cost_center_id TEXT,
    notes TEXT NOT NULL DEFAULT '',
    version INTEGER NOT NULL DEFAULT 1 CHECK (version > 0),
    created_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    updated_by_user_id TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (cost_center_id) REFERENCES cost_centers(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK (cost_center_id IS NULL OR order_id IS NULL),
    CHECK (CAST(kilometers AS REAL) > 0 AND CAST(kilometers AS REAL) <= 5000)
);

CREATE TABLE time_absences (
    id TEXT PRIMARY KEY,
    employee_id TEXT NOT NULL,
    work_date TEXT NOT NULL CHECK (length(work_date) = 10),
    absence_type TEXT NOT NULL CHECK (absence_type IN ('vacation', 'holiday', 'sick', 'compensatory', 'day_off', 'other')),
    full_day INTEGER NOT NULL CHECK (full_day IN (0, 1)),
    minutes INTEGER,
    notes TEXT NOT NULL DEFAULT '',
    version INTEGER NOT NULL DEFAULT 1 CHECK (version > 0),
    created_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    updated_by_user_id TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK ((full_day = 1 AND minutes IS NULL) OR (full_day = 0 AND minutes BETWEEN 1 AND 1440))
);

CREATE TABLE daily_report_events (
    id TEXT PRIMARY KEY,
    report_id TEXT NOT NULL,
    action TEXT NOT NULL CHECK (action IN ('submit', 'return', 'approve', 'reopen', 'cancel')),
    reason TEXT NOT NULL DEFAULT '',
    user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (report_id) REFERENCES daily_reports(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK (action NOT IN ('return', 'reopen', 'cancel') OR length(trim(reason)) > 0)
);

CREATE TABLE daily_report_statements (
    id TEXT PRIMARY KEY,
    report_id TEXT NOT NULL,
    revision INTEGER NOT NULL CHECK (revision > 0),
    status TEXT NOT NULL CHECK (status IN ('current', 'superseded')),
    snapshot_json TEXT NOT NULL,
    file_name TEXT NOT NULL,
    storage_path TEXT NOT NULL UNIQUE,
    sha256 TEXT NOT NULL,
    size_bytes INTEGER NOT NULL,
    created_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    superseded_at TEXT,
    superseded_by_user_id TEXT,
    FOREIGN KEY (report_id) REFERENCES daily_reports(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (superseded_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    UNIQUE (report_id, revision),
    CHECK ((status = 'superseded') = (superseded_at IS NOT NULL))
);

CREATE TABLE user_account_events (
    id TEXT PRIMARY KEY,
    user_id TEXT NOT NULL,
    actor_user_id TEXT,
    action TEXT NOT NULL CHECK (action IN (
        'created', 'updated', 'role_changed', 'activated', 'deactivated', 'password_reset', 'employee_linked', 'employee_unlinked'
    )),
    details TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TABLE order_employees (
    order_id TEXT NOT NULL,
    employee_id TEXT NOT NULL,
    assigned_by_user_id TEXT,
    assigned_at TEXT NOT NULL,
    PRIMARY KEY (order_id, employee_id),
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT,
    FOREIGN KEY (assigned_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TABLE system_purge_previews (
    id TEXT PRIMARY KEY,
    user_id TEXT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    selection_json TEXT NOT NULL,
    fingerprint TEXT NOT NULL,
    summary_json TEXT NOT NULL,
    executable INTEGER NOT NULL CHECK (executable IN (0, 1)),
    created_at TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    used_at TEXT
);

CREATE TABLE system_purge_backups (
    id TEXT PRIMARY KEY,
    preview_id TEXT NOT NULL REFERENCES system_purge_previews(id) ON DELETE RESTRICT,
    directory TEXT NOT NULL,
    database_sha256 TEXT NOT NULL,
    content_sha256 TEXT NOT NULL,
    file_count INTEGER NOT NULL CHECK (file_count >= 0),
    total_bytes INTEGER NOT NULL CHECK (total_bytes >= 0),
    created_by_user_id TEXT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    created_at TEXT NOT NULL
);

CREATE TABLE system_purge_runs (
    id TEXT PRIMARY KEY,
    preview_id TEXT NOT NULL REFERENCES system_purge_previews(id) ON DELETE RESTRICT,
    backup_id TEXT REFERENCES system_purge_backups(id) ON DELETE RESTRICT,
    user_id TEXT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    selection_json TEXT NOT NULL,
    counts_json TEXT NOT NULL DEFAULT '{}',
    status TEXT NOT NULL CHECK (status IN ('succeeded', 'failed')),
    message TEXT NOT NULL DEFAULT '',
    file_warnings_json TEXT NOT NULL DEFAULT '[]',
    started_at TEXT NOT NULL,
    finished_at TEXT NOT NULL
);

CREATE TABLE system_purge_guard (
    run_id TEXT PRIMARY KEY
);

CREATE TABLE system_production_status (
    id INTEGER PRIMARY KEY CHECK (id = 1),
    activated_by_user_id TEXT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    activated_at TEXT NOT NULL
);

CREATE TABLE login_attempts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username_hash TEXT NOT NULL CHECK (length(username_hash) = 64),
    ip_address TEXT NOT NULL,
    outcome TEXT NOT NULL CHECK (outcome IN ('pending', 'failed', 'succeeded', 'blocked')),
    attempted_at TEXT NOT NULL
);

CREATE TABLE "order_object_history" (
    id TEXT PRIMARY KEY,
    order_id TEXT NOT NULL,
    previous_object_id TEXT,
    new_object_id TEXT,
    changed_by_user_id TEXT NOT NULL,
    changed_at TEXT NOT NULL,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (previous_object_id) REFERENCES "objects"(id) ON DELETE RESTRICT,
    FOREIGN KEY (new_object_id) REFERENCES "objects"(id) ON DELETE RESTRICT,
    FOREIGN KEY (changed_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK (previous_object_id IS NOT new_object_id)
);

CREATE TABLE number_range_history (
    id TEXT PRIMARY KEY,
    number_range_id TEXT NOT NULL,
    changed_by_user_id TEXT NOT NULL,
    previous_config_json TEXT NOT NULL,
    new_config_json TEXT NOT NULL,
    changed_at TEXT NOT NULL,
    FOREIGN KEY (number_range_id) REFERENCES number_ranges(id) ON DELETE RESTRICT,
    FOREIGN KEY (changed_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TABLE "object_legacy_customers" (
    object_id TEXT PRIMARY KEY,
    customer_id TEXT,
    customer_number TEXT NOT NULL DEFAULT '',
    customer_name TEXT NOT NULL DEFAULT '',
    contact_name TEXT NOT NULL DEFAULT '',
    previous_status TEXT NOT NULL,
    migrated_at TEXT NOT NULL,
    FOREIGN KEY (object_id) REFERENCES "objects"(id) ON DELETE RESTRICT
);

CREATE TABLE carddav_connections (
    id TEXT PRIMARY KEY,
    name TEXT NOT NULL,
    base_url TEXT NOT NULL CHECK (base_url LIKE 'https://%' OR base_url LIKE 'http://%'),
    username TEXT NOT NULL DEFAULT '',
    secret_ciphertext TEXT,
    auth_scheme TEXT NOT NULL DEFAULT 'basic' CHECK (auth_scheme IN ('basic', 'digest', 'bearer')),
    tls_verify INTEGER NOT NULL DEFAULT 1 CHECK (tls_verify IN (0, 1)),
    ca_bundle_path TEXT,
    network_scope TEXT NOT NULL DEFAULT 'public' CHECK (network_scope IN ('public', 'private')),
    paused_at TEXT,
    resumed_at TEXT,
    health TEXT NOT NULL DEFAULT 'unknown' CHECK (health IN ('unknown', 'ok', 'error', 'unreachable', 'credentials_missing')),
    last_error TEXT NOT NULL DEFAULT '',
    created_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL, last_checked_at TEXT, discovery_json TEXT NOT NULL DEFAULT '[]' CHECK (json_valid(discovery_json)),
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TABLE contact_books (
    id TEXT PRIMARY KEY,
    kind TEXT NOT NULL CHECK (kind IN ('local', 'carddav')),
    name TEXT NOT NULL COLLATE NOCASE UNIQUE CHECK (trim(name) <> ''),
    description TEXT NOT NULL DEFAULT '',
    connection_id TEXT,
    remote_url TEXT,
    vcard_version TEXT CHECK (vcard_version IS NULL OR vcard_version IN ('3.0', '4.0')),
    sync_token TEXT,
    ctag TEXT,
    sync_health TEXT NOT NULL DEFAULT 'unknown' CHECK (sync_health IN ('unknown', 'ok', 'error', 'unreachable')),
    paused_at TEXT,
    resumed_at TEXT,
    converted_at TEXT,
    sync_locked_until TEXT,
    last_sync_attempt_at TEXT,
    last_sync_success_at TEXT,
    last_error TEXT NOT NULL DEFAULT '',
    is_default INTEGER NOT NULL DEFAULT 0 CHECK (is_default IN (0, 1)),
    archived_at TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL, remote_name TEXT NOT NULL DEFAULT '', remote_access TEXT NOT NULL DEFAULT 'unknown' CHECK (remote_access IN ('read', 'write', 'none', 'unknown')), last_sync_summary_json TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(last_sync_summary_json)), write_enabled INTEGER NOT NULL DEFAULT 0 CHECK (write_enabled IN (0, 1)),
    -- Lokale Bücher haben keine Verbindung, CardDAV-Bücher immer eine Verbindung und Adressbuch-URL.
    CHECK ((kind = 'local' AND connection_id IS NULL AND remote_url IS NULL)
        OR (kind = 'carddav' AND connection_id IS NOT NULL AND remote_url IS NOT NULL)),
    -- Standardbuch ist immer ein nicht archiviertes lokales Buch.
    CHECK (is_default = 0 OR (kind = 'local' AND archived_at IS NULL)),
    UNIQUE (connection_id, remote_url),
    FOREIGN KEY (connection_id) REFERENCES carddav_connections(id) ON DELETE RESTRICT
);

CREATE TABLE contact_book_permissions (
    book_id TEXT NOT NULL,
    role TEXT NOT NULL CHECK (role IN ('office', 'technician')),
    access TEXT NOT NULL CHECK (access IN ('read', 'write')),
    PRIMARY KEY (book_id, role),
    FOREIGN KEY (book_id) REFERENCES contact_books(id) ON DELETE CASCADE
);

CREATE TABLE contacts (
    id TEXT PRIMARY KEY,
    book_id TEXT NOT NULL,
    kind TEXT NOT NULL CHECK (kind IN ('individual', 'org')),
    vcard TEXT NOT NULL CHECK (length(CAST(vcard AS BLOB)) <= 10485760),
    vcard_sha256 TEXT NOT NULL CHECK (length(vcard_sha256) = 64),
    vcard_version TEXT NOT NULL CHECK (vcard_version IN ('3.0', '4.0')),
    uid TEXT NOT NULL CHECK (uid <> ''),
    display_name TEXT NOT NULL CHECK (trim(display_name) <> ''),
    sort_name TEXT NOT NULL,
    organization TEXT NOT NULL DEFAULT '',
    search_text TEXT NOT NULL DEFAULT '',
    primary_email TEXT NOT NULL DEFAULT '',
    primary_phone TEXT NOT NULL DEFAULT '',
    primary_postal_code TEXT NOT NULL DEFAULT '',
    primary_city TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'archived', 'source_missing')),
    source_missing_since TEXT,
    version INTEGER NOT NULL DEFAULT 1 CHECK (version >= 1),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    CHECK ((status = 'source_missing') = (source_missing_since IS NOT NULL)),
    UNIQUE (book_id, uid),
    FOREIGN KEY (book_id) REFERENCES contact_books(id) ON DELETE RESTRICT
);

CREATE TABLE contact_relations (
    id TEXT PRIMARY KEY,
    person_contact_id TEXT NOT NULL,
    target_contact_id TEXT NOT NULL,
    function TEXT NOT NULL DEFAULT '',
    department TEXT NOT NULL DEFAULT '',
    is_primary INTEGER NOT NULL DEFAULT 0 CHECK (is_primary IN (0, 1)),
    sort_order INTEGER NOT NULL DEFAULT 0,
    ended_at TEXT,
    created_by_user_id TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    CHECK (person_contact_id <> target_contact_id),
    UNIQUE (person_contact_id, target_contact_id),
    FOREIGN KEY (person_contact_id) REFERENCES contacts(id) ON DELETE RESTRICT,
    FOREIGN KEY (target_contact_id) REFERENCES contacts(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TABLE contact_events (
    id TEXT PRIMARY KEY,
    contact_id TEXT,
    book_id TEXT,
    event_type TEXT NOT NULL CHECK (event_type IN (
        'created', 'updated', 'archived', 'restored', 'source_missing', 'source_restored', 'moved_book', 'merged',
        'deleted_remote', 'role_assigned', 'role_changed', 'role_ended', 'role_restored', 'relation_changed',
        'book_converted', 'migrated', 'needs_review'
    )),
    details_json TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(details_json)),
    user_id TEXT,
    created_at TEXT NOT NULL,
    CHECK (contact_id IS NOT NULL OR book_id IS NOT NULL),
    FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE RESTRICT,
    FOREIGN KEY (book_id) REFERENCES contact_books(id) ON DELETE RESTRICT,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TABLE contact_migration_map (
    source_table TEXT NOT NULL CHECK (source_table IN ('customers', 'customer_contacts', 'suppliers')),
    source_id TEXT NOT NULL,
    source_sha256 TEXT NOT NULL CHECK (length(source_sha256) = 64),
    contact_id TEXT NOT NULL UNIQUE,
    relation_id TEXT,
    migrated_at TEXT NOT NULL,
    PRIMARY KEY (source_table, source_id),
    CHECK (relation_id IS NULL OR source_table = 'customer_contacts'),
    FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE RESTRICT,
    FOREIGN KEY (relation_id) REFERENCES contact_relations(id) ON DELETE RESTRICT
);

CREATE TABLE contact_migration_runs (
    run_no INTEGER PRIMARY KEY AUTOINCREMENT,
    id TEXT NOT NULL UNIQUE,
    stage TEXT NOT NULL CHECK (stage IN ('copy', 'verify', 'switch', 'discard')),
    status TEXT NOT NULL CHECK (status IN ('running', 'succeeded', 'failed')),
    started_at TEXT NOT NULL,
    finished_at TEXT,
    counts_json TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(counts_json)),
    report_json TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(report_json)),
    backup_path TEXT NOT NULL DEFAULT '',
    backup_sha256 TEXT NOT NULL DEFAULT '',
    legacy_fingerprint TEXT NOT NULL DEFAULT '',
    actor TEXT NOT NULL DEFAULT 'console',
    CHECK ((status = 'running') = (finished_at IS NULL))
);

CREATE TABLE contact_photos (
    contact_id TEXT PRIMARY KEY REFERENCES contacts(id) ON DELETE CASCADE,
    source_sha256 TEXT NOT NULL,
    mime_type TEXT NOT NULL DEFAULT 'image/jpeg' CHECK (mime_type = 'image/jpeg'),
    storage_path TEXT NOT NULL,
    created_at TEXT NOT NULL
);

CREATE TABLE order_contacts (
    order_id TEXT NOT NULL,
    contact_id TEXT NOT NULL,
    is_primary INTEGER NOT NULL DEFAULT 0 CHECK (is_primary IN (0, 1)),
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    PRIMARY KEY (order_id, contact_id),
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE RESTRICT
);

CREATE TABLE contact_remote (
    contact_id TEXT PRIMARY KEY,
    book_id TEXT NOT NULL,
    href TEXT NOT NULL CHECK (trim(href) <> ''),
    etag TEXT NOT NULL DEFAULT '',
    raw_sha256 TEXT NOT NULL DEFAULT '',
    last_seen_at TEXT NOT NULL,
    -- Leer = in Ordnung; sonst knapper Prüfhinweis (z. B. ungültige vCard, UID-Konflikt, Artwechsel).
    issue TEXT NOT NULL DEFAULT '',
    UNIQUE (book_id, href),
    FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE RESTRICT,
    FOREIGN KEY (book_id) REFERENCES contact_books(id) ON DELETE RESTRICT
);

CREATE TABLE carddav_tombstones (
    book_id TEXT NOT NULL,
    href TEXT NOT NULL CHECK (trim(href) <> ''),
    uid TEXT NOT NULL DEFAULT '',
    contact_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    PRIMARY KEY (book_id, href),
    FOREIGN KEY (book_id) REFERENCES contact_books(id) ON DELETE CASCADE
);

CREATE TABLE "object_contacts" (
    id TEXT PRIMARY KEY,
    object_id TEXT NOT NULL,
    contact_id TEXT NOT NULL,
    -- Feste Rollen; 'custom' mit frei definierter Bezeichnung in role_label.
    role TEXT NOT NULL CHECK (role IN ('owner', 'operator', 'client', 'site_management', 'project_management',
        'technical_management', 'technical_contact', 'property_management', 'caretaker', 'facility_management',
        'planner', 'electrical_planner', 'electrical_contractor', 'onsite_contact', 'other', 'custom')),
    role_label TEXT NOT NULL DEFAULT '' CHECK (length(role_label) <= 100),
    note TEXT NOT NULL DEFAULT '' CHECK (length(note) <= 1000),
    is_primary INTEGER NOT NULL DEFAULT 0 CHECK (is_primary IN (0, 1)),
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    CHECK ((role = 'custom') = (trim(role_label) <> '')),
    FOREIGN KEY (object_id) REFERENCES "objects"(id) ON DELETE CASCADE,
    FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE RESTRICT
);

CREATE TABLE order_billing_history (
    id TEXT PRIMARY KEY,
    order_id TEXT NOT NULL,
    action TEXT NOT NULL CHECK (action IN ('close', 'reopen', 'migrate')),
    closure_kind TEXT NOT NULL CHECK (closure_kind IN ('complete', 'no_billing', 'legacy')),
    reason TEXT NOT NULL DEFAULT '',
    open_items_json TEXT NOT NULL DEFAULT '[]',
    changed_by_user_id TEXT,
    changed_at TEXT NOT NULL,
    changed_at_estimated INTEGER NOT NULL DEFAULT 0 CHECK (changed_at_estimated IN (0, 1)),
    source_status_history_id TEXT,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (changed_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK (action <> 'reopen' OR (trim(reason) <> '' AND changed_by_user_id IS NOT NULL)),
    CHECK (action <> 'close' OR (changed_by_user_id IS NOT NULL AND closure_kind IN ('complete', 'no_billing'))),
    CHECK (action <> 'migrate' OR closure_kind = 'legacy'),
    CHECK (action = 'migrate' OR changed_at_estimated = 0)
);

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
    updated_at TEXT NOT NULL, difference_kind TEXT
    CHECK (difference_kind IS NULL OR difference_kind IN ('rounding', 'discount', 'goodwill', 'partial', 'other')), cumulative_net_total TEXT CHECK (cumulative_net_total IS NULL OR CAST(cumulative_net_total AS REAL) >= 0), cumulative_previous_net_total TEXT
    CHECK (cumulative_previous_net_total IS NULL OR CAST(cumulative_previous_net_total AS REAL) >= 0), assignment_completed_at TEXT, assignment_completed_by_user_id TEXT REFERENCES users(id), statement_snapshot TEXT,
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
    created_at TEXT NOT NULL, quantity_decision_id TEXT, pricing_basis TEXT CHECK (pricing_basis IS NULL OR pricing_basis IN ('measured', 'contract')),
    FOREIGN KEY (billing_id) REFERENCES billings(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (work_report_id) REFERENCES work_reports(id) ON DELETE RESTRICT,
    FOREIGN KEY (related_line_id) REFERENCES billing_lines(id) ON DELETE RESTRICT,
    CHECK (line_kind <> 'position' OR (target_source_type IS NOT NULL AND target_source_id IS NOT NULL AND target_node_id IS NOT NULL)),
    CHECK (line_kind <> 'work_report_item' OR (work_report_id IS NOT NULL AND work_report_billing_item_id IS NOT NULL)),
    CHECK (line_kind NOT IN ('release', 'progress_deduction') OR related_line_id IS NOT NULL)
);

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

CREATE TABLE billing_allocations (
    id TEXT PRIMARY KEY,
    billing_id TEXT NOT NULL,
    order_id TEXT NOT NULL,
    work_report_id TEXT NOT NULL,
    work_report_billing_item_id TEXT NOT NULL,
    direction TEXT NOT NULL CHECK (direction IN ('allocate', 'reverse')),
    -- Gegenbuchung: verweist auf die aufgehobene Zuordnung (höchstens einmal).
    reverses_allocation_id TEXT UNIQUE,
    quantity TEXT NOT NULL CHECK (CAST(quantity AS REAL) > 0),
    unit_price TEXT NOT NULL,
    amount TEXT NOT NULL CHECK (CAST(amount AS REAL) >= 0),
    reason TEXT NOT NULL DEFAULT '',
    user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (billing_id) REFERENCES billings(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (work_report_id) REFERENCES work_reports(id) ON DELETE RESTRICT,
    -- Ohne RESTRICT: Prüfung am Anweisungsende, damit die Systembereinigung beide Zeilen gemeinsam entfernen kann.
    FOREIGN KEY (reverses_allocation_id) REFERENCES billing_allocations(id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK ((direction = 'reverse') = (reverses_allocation_id IS NOT NULL)),
    CHECK (direction <> 'reverse' OR trim(reason) <> '')
);

CREATE TABLE billing_releases (
    id TEXT PRIMARY KEY,
    -- Korrekturbeleg (Rechnungskorrektur, Storno) bzw. Aufhebung einer Ausbuchung.
    billing_id TEXT NOT NULL,
    -- Beleg, dessen Leistungsverbrauch freigegeben (release) bzw. erneut belastet (rebill) wird.
    source_billing_id TEXT NOT NULL,
    order_id TEXT NOT NULL,
    target_kind TEXT NOT NULL CHECK (target_kind IN ('work_report_item', 'position')),
    work_report_id TEXT,
    work_report_billing_item_id TEXT,
    target_source_type TEXT,
    target_source_id TEXT,
    target_node_id TEXT,
    direction TEXT NOT NULL CHECK (direction IN ('release', 'rebill')),
    quantity TEXT NOT NULL CHECK (CAST(quantity AS REAL) > 0),
    unit_price TEXT NOT NULL,
    amount TEXT NOT NULL CHECK (CAST(amount AS REAL) >= 0),
    user_id TEXT NOT NULL,
    created_at TEXT NOT NULL, quantity_decision_id TEXT, discount_amount TEXT NOT NULL DEFAULT '0.00',
    FOREIGN KEY (billing_id) REFERENCES billings(id) ON DELETE RESTRICT,
    FOREIGN KEY (source_billing_id) REFERENCES billings(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (work_report_id) REFERENCES work_reports(id) ON DELETE RESTRICT,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK (billing_id <> source_billing_id),
    CHECK (target_kind <> 'work_report_item' OR (work_report_id IS NOT NULL AND work_report_billing_item_id IS NOT NULL)),
    CHECK (target_kind <> 'position' OR (target_source_type IS NOT NULL AND target_source_id IS NOT NULL AND target_node_id IS NOT NULL))
);

CREATE TABLE order_quantity_decisions (
    id TEXT PRIMARY KEY,
    order_id TEXT NOT NULL,
    target_source_type TEXT NOT NULL CHECK (target_source_type IN ('order', 'addendum')),
    target_source_id TEXT NOT NULL,
    target_node_id TEXT NOT NULL,
    position_number TEXT NOT NULL,
    short_text TEXT NOT NULL,
    unit TEXT NOT NULL,
    contract_unit_price TEXT NOT NULL,
    kind TEXT NOT NULL CHECK (kind IN ('overrun', 'shortfall', 'alternative')),
    decision TEXT NOT NULL,
    quantity TEXT,
    unit_price TEXT,
    basis_quantity TEXT NOT NULL,
    after_measurement_id TEXT,
    change_order_id TEXT,
    addendum_id TEXT,
    addendum_node_id TEXT,
    write_off_billing_id TEXT,
    measurement_id TEXT,
    agreement_reference TEXT NOT NULL DEFAULT '',
    reason TEXT NOT NULL DEFAULT '',
    supersedes_id TEXT UNIQUE,
    user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (after_measurement_id) REFERENCES measurements(id) ON DELETE RESTRICT,
    FOREIGN KEY (measurement_id) REFERENCES measurements(id) ON DELETE RESTRICT,
    FOREIGN KEY (change_order_id) REFERENCES offers(id) ON DELETE RESTRICT,
    FOREIGN KEY (addendum_id) REFERENCES order_addenda(id) ON DELETE RESTRICT,
    FOREIGN KEY (write_off_billing_id) REFERENCES billings(id) ON DELETE RESTRICT,
    FOREIGN KEY (supersedes_id) REFERENCES order_quantity_decisions(id) ON DELETE RESTRICT,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK ((kind = 'overrun' AND decision IN ('contract_price', 'deviating_price', 'addendum', 'not_charged', 'pending', 'withdrawn'))
        OR (kind = 'shortfall' AND decision IN ('execute', 'reduced_complete', 'omitted', 'position_omitted', 'pending'))
        OR (kind = 'alternative' AND decision IN ('commissioned', 'withdrawn'))),
    -- Menge: Pflicht und positiv, außer bei Aufhebung, „noch auszuführen“ und Beauftragung.
    CHECK ((decision IN ('withdrawn', 'execute', 'commissioned') AND quantity IS NULL)
        OR (decision NOT IN ('withdrawn', 'execute', 'commissioned') AND quantity IS NOT NULL AND CAST(quantity AS REAL) > 0)),
    CHECK ((decision = 'deviating_price') = (unit_price IS NOT NULL)),
    CHECK (unit_price IS NULL OR CAST(unit_price AS REAL) >= 0),
    CHECK (decision = 'addendum' OR (change_order_id IS NULL AND addendum_id IS NULL AND addendum_node_id IS NULL)),
    CHECK ((addendum_id IS NULL) = (addendum_node_id IS NULL)),
    CHECK ((decision = 'not_charged') = (write_off_billing_id IS NOT NULL)),
    CHECK (decision <> 'withdrawn' OR supersedes_id IS NOT NULL),
    CHECK (decision IN ('contract_price', 'execute', 'commissioned') OR trim(reason) <> ''),
    CHECK (supersedes_id IS NULL OR supersedes_id <> id)
);

CREATE TABLE billing_measurement_shares (
    id TEXT PRIMARY KEY,
    -- Genau eines: Belegzeile (Verbrauch) oder Freigabe.
    billing_line_id TEXT,
    release_id TEXT,
    order_id TEXT NOT NULL,
    -- Aufmaßbeitrag: Ursprungsaufmaß (Korrekturaufmaße werden ihrem Ursprung zugerechnet) und Position.
    measurement_id TEXT NOT NULL,
    source_type TEXT NOT NULL CHECK (source_type IN ('order', 'addendum')),
    source_id TEXT NOT NULL,
    node_id TEXT NOT NULL,
    quantity TEXT NOT NULL CHECK (CAST(quantity AS REAL) > 0),
    created_at TEXT NOT NULL,
    -- Anteile gehören zur Zeile: beim Ersetzen der Entwurfszeilen werden sie mit entfernt.
    FOREIGN KEY (billing_line_id) REFERENCES billing_lines(id) ON DELETE CASCADE,
    FOREIGN KEY (release_id) REFERENCES billing_releases(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (measurement_id) REFERENCES measurements(id) ON DELETE RESTRICT,
    CHECK ((billing_line_id IS NULL) <> (release_id IS NULL))
);

CREATE TABLE billing_position_allocations (
    id TEXT PRIMARY KEY,
    billing_id TEXT NOT NULL,
    order_id TEXT NOT NULL,
    target_source_type TEXT NOT NULL CHECK (target_source_type IN ('order', 'addendum')),
    target_source_id TEXT NOT NULL,
    target_node_id TEXT NOT NULL,
    quantity_decision_id TEXT,
    pricing_basis TEXT NOT NULL CHECK (pricing_basis IN ('measured', 'contract')),
    -- Aufmaßbeitrag (Ursprungsaufmaß); nur bei Preisgrundlage „nach Aufmaß“.
    measurement_id TEXT,
    direction TEXT NOT NULL CHECK (direction IN ('allocate', 'reverse')),
    reverses_allocation_id TEXT UNIQUE,
    quantity TEXT NOT NULL CHECK (CAST(quantity AS REAL) > 0),
    unit_price TEXT NOT NULL,
    amount TEXT NOT NULL CHECK (CAST(amount AS REAL) >= 0),
    discount_amount TEXT NOT NULL DEFAULT '0.00',
    description TEXT NOT NULL DEFAULT '',
    unit TEXT NOT NULL DEFAULT '',
    reason TEXT NOT NULL DEFAULT '',
    user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (billing_id) REFERENCES billings(id) ON DELETE RESTRICT,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (measurement_id) REFERENCES measurements(id) ON DELETE RESTRICT,
    -- Ohne RESTRICT: Prüfung am Anweisungsende, damit die Systembereinigung beide Zeilen gemeinsam entfernen kann.
    FOREIGN KEY (reverses_allocation_id) REFERENCES billing_position_allocations(id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CHECK ((pricing_basis = 'measured') = (measurement_id IS NOT NULL)),
    CHECK ((direction = 'reverse') = (reverses_allocation_id IS NOT NULL)),
    CHECK (direction <> 'reverse' OR trim(reason) <> '')
);

CREATE TABLE "generated_documents" (
    id TEXT PRIMARY KEY,
    document_type TEXT NOT NULL CHECK (document_type IN ('work_report', 'measurement', 'billing')),
    entity_id TEXT NOT NULL,
    source_sha256 TEXT NOT NULL,
    file_name TEXT NOT NULL,
    storage_path TEXT NOT NULL UNIQUE,
    sha256 TEXT NOT NULL,
    size_bytes INTEGER NOT NULL CHECK (size_bytes > 0),
    created_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    UNIQUE (document_type, entity_id, source_sha256)
);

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

CREATE TABLE "offers" (
    id TEXT PRIMARY KEY,
    object_id TEXT,
    customer_id TEXT,
    storage_key TEXT NOT NULL,
    offer_number TEXT UNIQUE,
    status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','submitted','commissioned','rejected','discarded')),
    draft_relative_path TEXT NOT NULL,
    draft_etag TEXT NOT NULL,
    draft_version INTEGER NOT NULL DEFAULT 1 CHECK (draft_version > 0),
    latest_revision INTEGER NOT NULL DEFAULT 0 CHECK (latest_revision >= 0),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    snapshot_relative_path TEXT,
    snapshot_etag TEXT,
    submitted_pdf_relative_path TEXT,
    submitted_pdf_sha256 TEXT,
    submitted_at TEXT,
    document_date TEXT,
    revision_root_id TEXT REFERENCES offers(id) ON DELETE RESTRICT,
    revision_number INTEGER NOT NULL DEFAULT 0 CHECK (revision_number >= 0),
    previous_revision_id TEXT REFERENCES offers(id) ON DELETE RESTRICT,
    document_type TEXT NOT NULL DEFAULT 'offer' CHECK (document_type IN ('offer','change_order')),
    order_id TEXT REFERENCES orders(id) ON DELETE RESTRICT,
    list_title TEXT,
    list_net_total TEXT,
    list_etag TEXT,
    contact_person_id TEXT REFERENCES contacts(id) ON DELETE RESTRICT,
    customer_address_key TEXT NOT NULL DEFAULT '',
    -- Verwerfen (nur nie abgegebene Entwürfe) und letzte Reaktivierung; der vollständige Verlauf steht in offer_events.
    discarded_at TEXT,
    discarded_by_user_id TEXT REFERENCES users(id) ON DELETE RESTRICT,
    discard_reason TEXT NOT NULL DEFAULT '',
    reactivated_at TEXT,
    reactivated_by_user_id TEXT REFERENCES users(id) ON DELETE RESTRICT,
    -- Listen-Cache: Gültigkeitsende aus den im Abgabe-Snapshot festgeschriebenen Angebotsbedingungen.
    list_valid_until TEXT,
    FOREIGN KEY (object_id) REFERENCES "objects"(id) ON DELETE RESTRICT,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
    CHECK (status <> 'discarded' OR (discarded_at IS NOT NULL AND discarded_by_user_id IS NOT NULL
        AND offer_number IS NULL AND snapshot_etag IS NULL AND submitted_pdf_sha256 IS NULL AND submitted_at IS NULL))
);

CREATE TABLE offer_events (
    id TEXT PRIMARY KEY,
    offer_id TEXT NOT NULL,
    action TEXT NOT NULL CHECK (action IN ('discarded', 'reactivated', 'status_changed')),
    previous_status TEXT NOT NULL,
    new_status TEXT NOT NULL,
    reason TEXT NOT NULL DEFAULT '',
    user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (offer_id) REFERENCES offers(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TABLE order_deletions (
    id TEXT PRIMARY KEY,
    order_id TEXT NOT NULL UNIQUE,
    order_number TEXT NOT NULL UNIQUE,
    order_type TEXT NOT NULL CHECK (order_type IN ('offer', 'regie')),
    title TEXT NOT NULL,
    customer_id TEXT,
    source_offer_id TEXT,
    source_offer_status TEXT,
    reason TEXT NOT NULL DEFAULT '',
    snapshot_json TEXT NOT NULL CHECK (json_valid(snapshot_json)),
    deleted_by_user_id TEXT NOT NULL,
    deleted_at TEXT NOT NULL,
    FOREIGN KEY (deleted_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TABLE "attachment_links" (
    attachment_id TEXT NOT NULL,
    target_type TEXT NOT NULL CHECK (target_type IN ('customer', 'contact', 'object', 'offer', 'order')),
    target_id TEXT NOT NULL,
    created_by_user_id TEXT NOT NULL,
    created_at TEXT NOT NULL,
    PRIMARY KEY (attachment_id, target_type, target_id),
    FOREIGN KEY (attachment_id) REFERENCES attachments(id) ON DELETE CASCADE,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
);

-- ------------------------------------------------------------------ Startdaten (keine Geschäftsdaten)

-- Nummernkreise (Zählerstände, Präfixe und Formate wie bisher; Zeitpunkte der Installation).
INSERT INTO number_ranges (id, code, label, prefix, format, minimum_length, next_counter, reset_mode, counter_period, manual_numbers_allowed, created_at, updated_at) VALUES ('00000000-0000-4000-8000-000000000001', 'offer', 'Angebote', 'AG', '{K}{JJJJ}{MM}{NR}', 3, 1, 'none', NULL, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
INSERT INTO number_ranges (id, code, label, prefix, format, minimum_length, next_counter, reset_mode, counter_period, manual_numbers_allowed, created_at, updated_at) VALUES ('00000000-0000-4000-8000-000000000002', 'order_confirmation', 'Auftragsbestätigungen', 'AB', '{K}{JJJJ}{MM}{NR}', 3, 1, 'none', NULL, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
INSERT INTO number_ranges (id, code, label, prefix, format, minimum_length, next_counter, reset_mode, counter_period, manual_numbers_allowed, created_at, updated_at) VALUES ('00000000-0000-4000-8000-000000000003', 'measurement', 'Aufmaße', 'AM', '{K}{JJJJ}{MM}{NR}', 3, 1, 'none', NULL, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
INSERT INTO number_ranges (id, code, label, prefix, format, minimum_length, next_counter, reset_mode, counter_period, manual_numbers_allowed, created_at, updated_at) VALUES ('00000000-0000-4000-8000-000000000004', 'supplement', 'Nachträge', 'NT', '{K}{JJJJ}{MM}{NR}', 3, 1, 'none', NULL, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
INSERT INTO number_ranges (id, code, label, prefix, format, minimum_length, next_counter, reset_mode, counter_period, manual_numbers_allowed, created_at, updated_at) VALUES ('00000000-0000-4000-8000-000000000005', 'object', 'Objekte', 'PR', '{K}{JJJJ}{MM}{NR}', 3, 1, 'none', NULL, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
INSERT INTO number_ranges (id, code, label, prefix, format, minimum_length, next_counter, reset_mode, counter_period, manual_numbers_allowed, created_at, updated_at) VALUES ('00000000-0000-4000-8000-000000000006', 'material_requirement', 'Materialbedarfslisten', 'MB', '{K}{JJJJ}{MM}{NR}', 3, 1, 'none', NULL, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
INSERT INTO number_ranges (id, code, label, prefix, format, minimum_length, next_counter, reset_mode, counter_period, manual_numbers_allowed, created_at, updated_at) VALUES ('00000000-0000-4000-8000-000000000007', 'customer', 'Kunden', '', '{NR}', 5, 10003, 'none', NULL, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
INSERT INTO number_ranges (id, code, label, prefix, format, minimum_length, next_counter, reset_mode, counter_period, manual_numbers_allowed, created_at, updated_at) VALUES ('00000000-0000-4000-8000-000000000008', 'supplier', 'Lieferanten', '', '{NR}', 5, 70001, 'none', NULL, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
INSERT INTO number_ranges (id, code, label, prefix, format, minimum_length, next_counter, reset_mode, counter_period, manual_numbers_allowed, created_at, updated_at) VALUES ('00000000-0000-4000-8000-000000000009', 'service_template', 'Leistungspositionen', 'LP', '{K}{NR}', 5, 1, 'none', NULL, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
INSERT INTO number_ranges (id, code, label, prefix, format, minimum_length, next_counter, reset_mode, counter_period, manual_numbers_allowed, created_at, updated_at) VALUES ('00000000-0000-4000-8000-000000000010', 'order', 'Aufträge', 'AU', '{K}{JJJJ}{MM}{NR}', 3, 1, 'none', NULL, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
INSERT INTO number_ranges (id, code, label, prefix, format, minimum_length, next_counter, reset_mode, counter_period, manual_numbers_allowed, created_at, updated_at) VALUES ('00000000-0000-4000-8000-000000000011', 'change_order', 'Nachträge', 'NA', '{K}{JJJJ}{MM}{NR}', 3, 1, 'none', NULL, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
INSERT INTO number_ranges (id, code, label, prefix, format, minimum_length, next_counter, reset_mode, counter_period, manual_numbers_allowed, created_at, updated_at) VALUES ('00000000-0000-4000-8000-000000000013', 'work_report', 'Rapporte', 'RP', '{K}{JJJJ}{MM}{NR}', 3, 1, 'none', NULL, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
INSERT INTO number_ranges (id, code, label, prefix, format, minimum_length, next_counter, reset_mode, counter_period, manual_numbers_allowed, created_at, updated_at) VALUES ('00000000-0000-4000-8000-000000000014', 'purchase_order', 'Bestellungen', 'BE', '{K}{JJJJ}{MM}{NR}', 3, 1, 'none', NULL, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
INSERT INTO number_ranges (id, code, label, prefix, format, minimum_length, next_counter, reset_mode, counter_period, manual_numbers_allowed, created_at, updated_at) VALUES ('00000000-0000-4000-8000-000000000015', 'billing', 'Abrechnungen', 'ABR', '{K}{JJJJ}{MM}{NR}', 3, 1, 'none', NULL, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
INSERT INTO number_ranges (id, code, label, prefix, format, minimum_length, next_counter, reset_mode, counter_period, manual_numbers_allowed, created_at, updated_at) VALUES ('00000000-0000-4000-8000-000000000016', 'invoice', 'Rechnungen', 'RE', '{K}{JJJJ}{MM}{NR}', 3, 1, 'none', NULL, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
INSERT INTO number_ranges (id, code, label, prefix, format, minimum_length, next_counter, reset_mode, counter_period, manual_numbers_allowed, created_at, updated_at) VALUES ('00000000-0000-4000-8000-000000000017', 'invoice_correction', 'Rechnungskorrekturen', 'RK', '{K}{JJJJ}{MM}{NR}', 3, 1, 'none', NULL, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);

-- Feste Nachtextbausteine.
INSERT INTO trailing_texts (id, code, name, created_at, updated_at) VALUES ('10000000-0000-4000-8000-000000000001', 'L', 'Lieferung', '2026-11-08T00:00:00Z', '2026-11-08T00:00:00Z');
INSERT INTO trailing_texts (id, code, name, created_at, updated_at) VALUES ('10000000-0000-4000-8000-000000000002', 'M', 'Montage', '2026-11-08T00:00:00Z', '2026-11-08T00:00:00Z');
INSERT INTO trailing_texts (id, code, name, created_at, updated_at) VALUES ('10000000-0000-4000-8000-000000000003', 'LM', 'Lieferung und Montage', '2026-11-08T00:00:00Z', '2026-11-08T00:00:00Z');
INSERT INTO trailing_texts (id, code, name, created_at, updated_at) VALUES ('10000000-0000-4000-8000-000000000004', 'DL', 'Dienstleistung', '2026-11-08T00:00:00Z', '2026-11-08T00:00:00Z');
INSERT INTO trailing_texts (id, code, name, created_at, updated_at) VALUES ('10000000-0000-4000-8000-000000000005', 'AN', 'Abrechnung auf Nachweis', '2026-11-08T00:00:00Z', '2026-11-08T00:00:00Z');

-- Leere Dokumenteinstellungen (Firmenangaben pflegt der Betrieb).
INSERT INTO document_settings (id, settings_json) VALUES (1, '{"companyName":"","legalForm":"","owner":"","street":"","houseNumber":"","postalCode":"","city":"","country":"Deutschland","phone":"","email":"","website":"","taxNumber":"","vatId":"","iban":"","bic":"","bankName":"","commercialRegister":"","logoData":null,"activeTemplate":"standard","accentColor":"#155a8a","vatRate":"19.00","introText":"Sehr geehrte Damen und Herren,\n\nvielen Dank für Ihre Anfrage. Gerne bieten wir Ihnen nachfolgend an:","closingText":"Wir freuen uns auf Ihre Beauftragung.","paymentTerms":"Zahlbar innerhalb von 14 Tagen ohne Abzug.","footerText":"","showEmptyTitles":false,"logoWidth":180,"logoPosition":"right","addressMode":"standard","baseFontSize":8,"marginLeft":45,"marginRight":45,"marginTop":42,"marginBottom":82,"showHeader":true,"showFooter":true,"taxMode":"standard","taxNote":"","logoHeight":100,"validityMode":"duration","validityDays":30,"validityDate":"","additionalTerms":"","showTitleSummary":true,"fileNamePattern":"{JJJJ}-{MM}-{TT}_{DOKUMENTTYP}_{DOKUMENTNUMMER}","showObjectInfo":true}');

-- Betriebseinstellung: Zeiten in der Zeiterfassung optional.
INSERT INTO operational_settings (setting_key, setting_value, updated_by_user_id, updated_at)
VALUES ('time_tracking.times_optional', '1', NULL, strftime('%Y-%m-%dT%H:%M:%SZ', 'now'));

-- Lokales Standardkontaktbuch „Calight“ (zufällige ID je Installation); Büro darf lesen und schreiben.
INSERT INTO contact_books (id, kind, name, description, is_default, created_at, updated_at)
VALUES (
    lower(hex(randomblob(4))) || '-' || lower(hex(randomblob(2))) || '-4' || substr(lower(hex(randomblob(2))), 2) || '-'
        || substr('89ab', 1 + (abs(random()) % 4), 1) || substr(lower(hex(randomblob(2))), 2) || '-' || lower(hex(randomblob(6))),
    'local', 'Calight', 'Lokales Standardkontaktbuch', 1, strftime('%Y-%m-%dT%H:%M:%SZ', 'now'), strftime('%Y-%m-%dT%H:%M:%SZ', 'now')
);
INSERT INTO contact_book_permissions (book_id, role, access)
SELECT id, 'office', 'write' FROM contact_books WHERE is_default = 1;

-- Kontaktmodell ist Grundzustand: Umschaltvermerk wie nach Migration 0057 auf leerer Datenbank.
INSERT INTO contact_migration_runs (id, stage, status, started_at, finished_at, counts_json, actor)
SELECT
    lower(hex(randomblob(4))) || '-' || lower(hex(randomblob(2))) || '-4' || substr(lower(hex(randomblob(2))), 2) || '-'
        || substr('89ab', 1 + (abs(random()) % 4), 1) || substr(lower(hex(randomblob(2))), 2) || '-' || lower(hex(randomblob(6))),
    'switch', 'succeeded', strftime('%Y-%m-%dT%H:%M:%SZ', 'now'), strftime('%Y-%m-%dT%H:%M:%SZ', 'now'),
    json_object('customers', 0, 'suppliers', 0, 'relations', 0, 'contactLinks', 0),
    'migration';

-- Zählerstand der AUTOINCREMENT-Tabelle wie im bisherigen Stand.
INSERT INTO sqlite_sequence (name, seq) VALUES ('daily_report_order_events', 0);

-- ------------------------------------------------------------------ Indizes

CREATE UNIQUE INDEX uq_master_categories_parent_name
    ON master_categories(COALESCE(parent_id, ''), name COLLATE NOCASE);

CREATE INDEX idx_master_categories_parent ON master_categories(parent_id);

CREATE INDEX idx_cost_items_category ON cost_items(category_id);

CREATE INDEX idx_cost_items_type ON cost_items(calculation_type);

CREATE INDEX idx_cost_items_supplier ON cost_items(supplier_id);

CREATE INDEX idx_cost_items_active ON cost_items(active);

CREATE INDEX idx_service_templates_active ON service_templates(active);

CREATE INDEX idx_service_components_template ON service_template_components(service_template_id);

CREATE INDEX idx_service_components_master_data ON service_template_components(master_data_id);

CREATE UNIQUE INDEX uq_service_templates_article_number
    ON service_templates(article_number)
    WHERE article_number IS NOT NULL;

CREATE INDEX idx_customer_contacts_customer ON customer_contacts(customer_id, sort_order);

CREATE INDEX idx_customer_addresses_customer ON customer_addresses(customer_id, sort_order);

CREATE INDEX idx_service_templates_trailing_text ON service_templates(trailing_text_id);

CREATE INDEX idx_orders_customer ON orders(customer_id);

CREATE INDEX idx_orders_status ON orders(status,updated_at DESC);

CREATE INDEX idx_order_status_history_order ON order_status_history(order_id,changed_at DESC);

CREATE INDEX idx_order_addenda_order ON order_addenda(order_id,accepted_at);

CREATE INDEX idx_document_locks_expiry ON document_locks(expires_at);

CREATE INDEX idx_document_locks_user ON document_locks(user_id);

CREATE INDEX idx_employees_active_name ON employees(active, display_name COLLATE NOCASE);

CREATE INDEX idx_customers_updated ON customers(updated_at DESC);

CREATE INDEX idx_orders_updated ON orders(updated_at DESC);

CREATE INDEX idx_measurements_order ON measurements(order_id, status, measurement_date DESC);

CREATE INDEX idx_measurements_updated ON measurements(updated_at DESC);

CREATE INDEX idx_measurement_items_target ON measurement_items(source_type, source_id, node_id);

CREATE INDEX idx_work_report_labor_report ON work_report_labor(report_id, sort_order);

CREATE INDEX idx_work_report_materials_report ON work_report_materials(report_id, sort_order);

CREATE INDEX idx_work_report_billing_report ON work_report_billing_items(report_id, sort_order);

CREATE INDEX idx_work_reports_customer ON work_reports(customer_id, work_date DESC);

CREATE INDEX idx_work_reports_order ON work_reports(order_id, status, work_date DESC);

CREATE INDEX idx_work_reports_updated ON work_reports(updated_at DESC);

CREATE INDEX idx_work_reports_status ON work_reports(status, updated_at DESC);

CREATE INDEX idx_work_reports_creator ON work_reports(created_by_user_id, updated_at DESC);

CREATE INDEX idx_purchase_orders_supplier ON purchase_orders(supplier_id);

CREATE INDEX idx_purchase_orders_order ON purchase_orders(order_id);

CREATE INDEX idx_purchase_orders_updated ON purchase_orders(updated_at);

CREATE INDEX idx_purchase_order_documents_order ON purchase_order_documents(purchase_order_id);

CREATE INDEX idx_purchase_order_invoices_order ON purchase_order_invoices(purchase_order_id);

CREATE INDEX idx_purchase_order_confirmations_order ON purchase_order_confirmations(purchase_order_id, created_at);

CREATE UNIQUE INDEX ux_purchase_order_confirmations_current ON purchase_order_confirmations(purchase_order_id) WHERE is_current = 1;

CREATE INDEX idx_purchase_order_deliveries_order ON purchase_order_deliveries(purchase_order_id, created_at);

CREATE INDEX idx_purchase_order_payments_order ON purchase_order_payments(purchase_order_id, created_at);

CREATE INDEX idx_purchase_order_invoices_related ON purchase_order_invoices(related_invoice_id);

CREATE INDEX idx_purchase_order_history_order ON purchase_order_history(purchase_order_id, created_at);

CREATE INDEX idx_attachments_created ON attachments(created_at);

CREATE INDEX idx_time_expenses_employee_date ON time_expenses(employee_id, work_date);

CREATE INDEX idx_work_report_labor_employee_date ON work_report_labor(employee_id, work_date);

CREATE INDEX idx_work_reports_superseded ON work_reports(superseded_by_id);

CREATE INDEX idx_work_reports_correction_of ON work_reports(correction_of_id, status);

CREATE INDEX idx_cost_centers_active ON cost_centers(active, number);

CREATE INDEX idx_time_expenses_cost_center ON time_expenses(cost_center_id, work_date);

CREATE INDEX idx_purchase_orders_cost_center ON purchase_orders(cost_center_id);

CREATE INDEX idx_purchase_order_allocations_order ON purchase_order_allocations(order_id);

CREATE INDEX idx_purchase_order_allocations_cost_center ON purchase_order_allocations(cost_center_id);

CREATE INDEX idx_daily_reports_cost_center ON daily_reports(cost_center_id, report_date DESC);

CREATE INDEX idx_daily_reports_customer ON daily_reports(customer_id, report_date DESC);

CREATE INDEX idx_daily_reports_date ON daily_reports(report_date DESC);

CREATE INDEX idx_daily_reports_order_date ON daily_reports(order_id, report_date DESC, created_at DESC);

CREATE INDEX idx_daily_reports_updated ON daily_reports(updated_at DESC);

CREATE INDEX idx_daily_report_entries_employee_date ON daily_report_time_entries(employee_id, work_date);

CREATE INDEX idx_daily_report_entries_report ON daily_report_time_entries(report_id, work_date, created_at);

CREATE INDEX idx_daily_report_attachments_report ON daily_report_attachments(report_id, created_at);

CREATE INDEX idx_daily_report_order_events_report ON daily_report_order_events(report_id, id);

CREATE INDEX idx_material_requests_customer ON material_requests(customer_id, status);

CREATE INDEX idx_material_requests_order ON material_requests(order_id, status);

CREATE INDEX idx_material_requests_report ON material_requests(daily_report_id);

CREATE INDEX idx_material_requests_status_created ON material_requests(status, created_at DESC);

CREATE INDEX idx_purchase_order_requests_request ON purchase_order_material_requests(material_request_id);

CREATE INDEX idx_time_entries_cost_center ON time_entries(cost_center_id, work_date);

CREATE INDEX idx_time_entries_employee_date ON time_entries(employee_id, work_date);

CREATE INDEX idx_time_entries_order ON time_entries(order_id, work_date);

CREATE INDEX idx_material_requests_cost_center ON material_requests(cost_center_id, status);

CREATE INDEX idx_time_submissions_status ON time_submissions(status, submitted_at);

CREATE INDEX idx_time_submissions_employee ON time_submissions(employee_id, from_date);

CREATE INDEX idx_time_day_locks_submission ON time_day_locks(submission_id);

CREATE INDEX idx_time_lock_events_employee ON time_lock_events(employee_id, from_date);

CREATE UNIQUE INDEX idx_time_statements_current ON time_statements(employee_id, period_type, period_key) WHERE status = 'current';

CREATE INDEX idx_time_statements_employee ON time_statements(employee_id, from_date);

CREATE INDEX idx_time_private_trips_employee_date ON time_private_trips(employee_id, work_date);

CREATE INDEX idx_time_private_trips_order ON time_private_trips(order_id);

CREATE INDEX idx_time_private_trips_cost_center ON time_private_trips(cost_center_id);

CREATE INDEX idx_time_absences_employee_date ON time_absences(employee_id, work_date);

CREATE INDEX idx_daily_reports_status ON daily_reports(status, report_date DESC);

CREATE INDEX idx_daily_report_events_report ON daily_report_events(report_id, created_at);

CREATE UNIQUE INDEX idx_daily_report_statements_current ON daily_report_statements(report_id) WHERE status = 'current';

CREATE INDEX idx_user_account_events_user ON user_account_events(user_id, created_at);

CREATE INDEX idx_order_employees_employee ON order_employees(employee_id, order_id);

CREATE INDEX idx_system_purge_runs_started ON system_purge_runs(started_at);

CREATE INDEX idx_login_attempts_username ON login_attempts(username_hash, attempted_at);

CREATE INDEX idx_login_attempts_ip ON login_attempts(ip_address, attempted_at);

CREATE INDEX idx_number_range_history_range
    ON number_range_history(number_range_id, changed_at DESC);

CREATE UNIQUE INDEX idx_contact_books_single_default ON contact_books(is_default) WHERE is_default = 1;

CREATE INDEX idx_contacts_book_sort ON contacts(book_id, sort_name COLLATE NOCASE);

CREATE INDEX idx_contacts_status ON contacts(status);

CREATE INDEX idx_contacts_uid ON contacts(uid);

CREATE INDEX idx_contact_relations_target ON contact_relations(target_contact_id, sort_order);

CREATE UNIQUE INDEX idx_contact_relations_primary ON contact_relations(target_contact_id)
    WHERE is_primary = 1 AND ended_at IS NULL;

CREATE INDEX idx_contact_events_contact ON contact_events(contact_id, created_at);

CREATE UNIQUE INDEX idx_customers_contact ON customers(contact_id) WHERE contact_id IS NOT NULL;

CREATE UNIQUE INDEX idx_suppliers_contact ON suppliers(contact_id) WHERE contact_id IS NOT NULL;

CREATE INDEX idx_work_reports_contact_person ON work_reports(contact_person_id) WHERE contact_person_id IS NOT NULL;

CREATE INDEX idx_purchase_orders_contact_person ON purchase_orders(contact_person_id) WHERE contact_person_id IS NOT NULL;

CREATE UNIQUE INDEX idx_order_contacts_primary ON order_contacts(order_id) WHERE is_primary = 1;

CREATE INDEX idx_order_contacts_contact ON order_contacts(contact_id);

CREATE INDEX idx_contact_remote_book ON contact_remote(book_id);

CREATE INDEX idx_orders_billing_closed ON orders(status, billing_closed_at);

CREATE INDEX idx_order_billing_history_order ON order_billing_history(order_id, changed_at DESC);

CREATE INDEX idx_billings_order ON billings(order_id, status);

CREATE INDEX idx_billings_customer ON billings(customer_id, status);

CREATE INDEX idx_billings_related ON billings(related_billing_id);

CREATE INDEX idx_billings_external_date ON billings(external_date);

CREATE UNIQUE INDEX idx_billings_external_unique ON billings(external_system, external_issuer, external_number_key)
    WHERE status = 'booked' AND external_number_key IS NOT NULL;

CREATE INDEX idx_billing_lines_billing ON billing_lines(billing_id, sort_order);

CREATE INDEX idx_billing_lines_order ON billing_lines(order_id);

CREATE INDEX idx_billing_lines_target ON billing_lines(target_source_type, target_source_id, target_node_id);

CREATE INDEX idx_billing_lines_work_item ON billing_lines(work_report_billing_item_id);

CREATE INDEX idx_billing_lines_related ON billing_lines(related_line_id);

CREATE INDEX idx_billing_events_billing ON billing_events(billing_id, created_at);

CREATE UNIQUE INDEX idx_billing_files_current ON billing_files(billing_id, kind) WHERE status = 'current';

CREATE INDEX idx_billing_allocations_billing ON billing_allocations(billing_id, created_at);

CREATE INDEX idx_billing_allocations_item ON billing_allocations(work_report_billing_item_id);

CREATE INDEX idx_billing_allocations_report ON billing_allocations(work_report_id);

CREATE INDEX idx_billing_allocations_order ON billing_allocations(order_id);

CREATE INDEX idx_billing_releases_billing ON billing_releases(billing_id);

CREATE INDEX idx_billing_releases_source ON billing_releases(source_billing_id, work_report_billing_item_id);

CREATE INDEX idx_billing_releases_item ON billing_releases(work_report_billing_item_id);

CREATE INDEX idx_billing_releases_order ON billing_releases(order_id);

CREATE INDEX idx_order_quantity_decisions_order ON order_quantity_decisions(order_id, created_at);

CREATE INDEX idx_order_quantity_decisions_target ON order_quantity_decisions(target_source_type, target_source_id, target_node_id);

CREATE INDEX idx_order_quantity_decisions_write_off ON order_quantity_decisions(write_off_billing_id);

CREATE INDEX idx_billing_lines_quantity_decision ON billing_lines(quantity_decision_id);

CREATE UNIQUE INDEX idx_measurements_completion_sequence ON measurements(completion_sequence) WHERE completion_sequence IS NOT NULL;

CREATE INDEX idx_billing_measurement_shares_line ON billing_measurement_shares(billing_line_id);

CREATE INDEX idx_billing_measurement_shares_release ON billing_measurement_shares(release_id);

CREATE INDEX idx_billing_measurement_shares_contribution ON billing_measurement_shares(measurement_id, source_type, source_id, node_id);

CREATE INDEX idx_billing_measurement_shares_order ON billing_measurement_shares(order_id);

CREATE INDEX idx_billing_releases_position ON billing_releases(source_billing_id, target_source_type, target_source_id, target_node_id)
    WHERE target_kind = 'position';

CREATE INDEX idx_billing_position_allocations_billing ON billing_position_allocations(billing_id, created_at);

CREATE INDEX idx_billing_position_allocations_order ON billing_position_allocations(order_id);

CREATE INDEX idx_billing_position_allocations_target ON billing_position_allocations(target_source_type, target_source_id, target_node_id);

CREATE INDEX idx_billing_position_allocations_measurement ON billing_position_allocations(measurement_id, target_source_type, target_source_id, target_node_id);

CREATE INDEX idx_generated_documents_entity ON generated_documents(document_type, entity_id, created_at DESC);

CREATE INDEX idx_offers_customer ON offers(customer_id);

CREATE UNIQUE INDEX idx_offers_revision_number ON offers(revision_root_id,revision_number);

CREATE UNIQUE INDEX idx_offers_single_open_revision ON offers(revision_root_id) WHERE status='draft';

CREATE UNIQUE INDEX idx_offers_single_commissioned_revision ON offers(revision_root_id) WHERE status='commissioned';

CREATE INDEX idx_offers_revision_root ON offers(revision_root_id,revision_number DESC);

CREATE INDEX idx_offers_order ON offers(order_id,document_type,updated_at DESC);

CREATE INDEX idx_offers_updated ON offers(updated_at DESC);

CREATE INDEX idx_offers_contact_person ON offers(contact_person_id) WHERE contact_person_id IS NOT NULL;

CREATE INDEX idx_offer_events_offer ON offer_events(offer_id, created_at);

CREATE INDEX idx_objects_updated ON objects(updated_at DESC);

CREATE INDEX idx_objects_status_name ON objects(status, name COLLATE NOCASE);

CREATE UNIQUE INDEX idx_object_contacts_unique ON object_contacts(object_id, contact_id, role, lower(role_label));

CREATE UNIQUE INDEX idx_object_contacts_primary ON object_contacts(object_id) WHERE is_primary = 1;

CREATE INDEX idx_object_contacts_contact ON object_contacts(contact_id);

CREATE INDEX idx_order_object_history_order ON order_object_history(order_id, changed_at DESC);

CREATE INDEX idx_orders_object ON orders(object_id);

CREATE INDEX idx_offers_object ON offers(object_id);

CREATE INDEX idx_work_reports_object ON work_reports(object_id, work_date DESC);

CREATE INDEX idx_daily_reports_object ON daily_reports(object_id, report_date DESC);

CREATE INDEX idx_attachment_links_target ON attachment_links(target_type, target_id);


-- ------------------------------------------------------------------ Sichten


-- ------------------------------------------------------------------ Trigger

CREATE TRIGGER time_statements_immutable BEFORE UPDATE ON time_statements
WHEN NEW.snapshot_json IS NOT OLD.snapshot_json OR NEW.storage_path IS NOT OLD.storage_path OR NEW.sha256 IS NOT OLD.sha256
    OR NEW.revision IS NOT OLD.revision OR NEW.from_date IS NOT OLD.from_date OR NEW.to_date IS NOT OLD.to_date OR OLD.status = 'superseded'
BEGIN SELECT RAISE(ABORT, 'calight_statement_immutable'); END;

CREATE TRIGGER time_entries_lock_insert BEFORE INSERT ON time_entries
WHEN EXISTS (SELECT 1 FROM time_day_locks l WHERE l.status <> 'reopened' AND l.employee_id = NEW.employee_id
    AND (l.work_date = NEW.work_date OR (NEW.ends_next_day = 1 AND l.work_date = date(NEW.work_date, '+1 day'))))
BEGIN SELECT RAISE(ABORT, 'calight_time_locked'); END;

CREATE TRIGGER time_entries_lock_update BEFORE UPDATE ON time_entries
WHEN EXISTS (SELECT 1 FROM time_day_locks l WHERE l.status <> 'reopened' AND (
    (l.employee_id = OLD.employee_id AND (l.work_date = OLD.work_date OR (OLD.ends_next_day = 1 AND l.work_date = date(OLD.work_date, '+1 day'))))
    OR (l.employee_id = NEW.employee_id AND (l.work_date = NEW.work_date OR (NEW.ends_next_day = 1 AND l.work_date = date(NEW.work_date, '+1 day'))))))
BEGIN SELECT RAISE(ABORT, 'calight_time_locked'); END;

CREATE TRIGGER time_expenses_lock_insert BEFORE INSERT ON time_expenses
WHEN EXISTS (SELECT 1 FROM time_day_locks l WHERE l.status <> 'reopened' AND l.employee_id = NEW.employee_id AND l.work_date = NEW.work_date)
BEGIN SELECT RAISE(ABORT, 'calight_time_locked'); END;

CREATE TRIGGER time_expenses_lock_update BEFORE UPDATE ON time_expenses
WHEN EXISTS (SELECT 1 FROM time_day_locks l WHERE l.status <> 'reopened' AND ((l.employee_id = OLD.employee_id AND l.work_date = OLD.work_date) OR (l.employee_id = NEW.employee_id AND l.work_date = NEW.work_date)))
BEGIN SELECT RAISE(ABORT, 'calight_time_locked'); END;

CREATE TRIGGER time_day_details_lock_insert BEFORE INSERT ON time_day_details
WHEN EXISTS (SELECT 1 FROM time_day_locks l WHERE l.status <> 'reopened' AND l.employee_id = NEW.employee_id AND l.work_date = NEW.work_date)
BEGIN SELECT RAISE(ABORT, 'calight_time_locked'); END;

CREATE TRIGGER time_day_details_lock_update BEFORE UPDATE ON time_day_details
WHEN EXISTS (SELECT 1 FROM time_day_locks l WHERE l.status <> 'reopened' AND ((l.employee_id = OLD.employee_id AND l.work_date = OLD.work_date) OR (l.employee_id = NEW.employee_id AND l.work_date = NEW.work_date)))
BEGIN SELECT RAISE(ABORT, 'calight_time_locked'); END;

CREATE TRIGGER time_private_trips_lock_insert BEFORE INSERT ON time_private_trips
WHEN EXISTS (SELECT 1 FROM time_day_locks l WHERE l.status <> 'reopened' AND l.employee_id = NEW.employee_id AND l.work_date = NEW.work_date)
BEGIN SELECT RAISE(ABORT, 'calight_time_locked'); END;

CREATE TRIGGER time_private_trips_lock_update BEFORE UPDATE ON time_private_trips
WHEN EXISTS (SELECT 1 FROM time_day_locks l WHERE l.status <> 'reopened' AND ((l.employee_id = OLD.employee_id AND l.work_date = OLD.work_date) OR (l.employee_id = NEW.employee_id AND l.work_date = NEW.work_date)))
BEGIN SELECT RAISE(ABORT, 'calight_time_locked'); END;

CREATE TRIGGER time_absences_lock_insert BEFORE INSERT ON time_absences
WHEN EXISTS (SELECT 1 FROM time_day_locks l WHERE l.status <> 'reopened' AND l.employee_id = NEW.employee_id AND l.work_date = NEW.work_date)
BEGIN SELECT RAISE(ABORT, 'calight_time_locked'); END;

CREATE TRIGGER time_absences_lock_update BEFORE UPDATE ON time_absences
WHEN EXISTS (SELECT 1 FROM time_day_locks l WHERE l.status <> 'reopened' AND ((l.employee_id = OLD.employee_id AND l.work_date = OLD.work_date) OR (l.employee_id = NEW.employee_id AND l.work_date = NEW.work_date)))
BEGIN SELECT RAISE(ABORT, 'calight_time_locked'); END;

CREATE TRIGGER daily_report_statements_immutable BEFORE UPDATE ON daily_report_statements
WHEN NEW.snapshot_json IS NOT OLD.snapshot_json OR NEW.storage_path IS NOT OLD.storage_path OR NEW.sha256 IS NOT OLD.sha256
    OR NEW.revision IS NOT OLD.revision OR NEW.report_id IS NOT OLD.report_id OR OLD.status = 'superseded'
BEGIN SELECT RAISE(ABORT, 'calight_statement_immutable'); END;

CREATE TRIGGER daily_reports_target_lock BEFORE UPDATE OF order_id, cost_center_id ON daily_reports
WHEN OLD.status IN ('submitted', 'approved', 'cancelled')
    AND (NEW.order_id IS NOT OLD.order_id OR NEW.cost_center_id IS NOT OLD.cost_center_id)
BEGIN SELECT RAISE(ABORT, 'calight_report_locked'); END;

CREATE TRIGGER daily_report_entries_lock_insert BEFORE INSERT ON daily_report_time_entries
WHEN (SELECT status FROM daily_reports WHERE id = NEW.report_id) IN ('submitted', 'approved', 'cancelled')
BEGIN SELECT RAISE(ABORT, 'calight_report_locked'); END;

CREATE TRIGGER daily_report_entries_lock_update BEFORE UPDATE ON daily_report_time_entries
WHEN (SELECT status FROM daily_reports WHERE id = OLD.report_id) IN ('submitted', 'approved', 'cancelled')
BEGIN SELECT RAISE(ABORT, 'calight_report_locked'); END;

CREATE TRIGGER system_purge_runs_no_update BEFORE UPDATE ON system_purge_runs
BEGIN SELECT RAISE(ABORT, 'calight_purge_log_immutable'); END;

CREATE TRIGGER system_purge_runs_no_delete BEFORE DELETE ON system_purge_runs
BEGIN SELECT RAISE(ABORT, 'calight_purge_log_immutable'); END;

CREATE TRIGGER system_production_status_no_update BEFORE UPDATE ON system_production_status
BEGIN SELECT RAISE(ABORT, 'calight_production_status_final'); END;

CREATE TRIGGER system_production_status_no_delete BEFORE DELETE ON system_production_status
BEGIN SELECT RAISE(ABORT, 'calight_production_status_final'); END;

CREATE TRIGGER system_purge_guard_production BEFORE INSERT ON system_purge_guard
WHEN EXISTS (SELECT 1 FROM system_production_status)
BEGIN SELECT RAISE(ABORT, 'calight_production_locked'); END;

CREATE TRIGGER time_statements_no_delete BEFORE DELETE ON time_statements
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_statement_immutable'); END;

CREATE TRIGGER time_entries_lock_delete BEFORE DELETE ON time_entries
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND EXISTS (SELECT 1 FROM time_day_locks l WHERE l.status <> 'reopened' AND l.employee_id = OLD.employee_id
    AND (l.work_date = OLD.work_date OR (OLD.ends_next_day = 1 AND l.work_date = date(OLD.work_date, '+1 day'))))
BEGIN SELECT RAISE(ABORT, 'calight_time_locked'); END;

CREATE TRIGGER time_expenses_lock_delete BEFORE DELETE ON time_expenses
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND EXISTS (SELECT 1 FROM time_day_locks l WHERE l.status <> 'reopened' AND l.employee_id = OLD.employee_id AND l.work_date = OLD.work_date)
BEGIN SELECT RAISE(ABORT, 'calight_time_locked'); END;

CREATE TRIGGER time_day_details_lock_delete BEFORE DELETE ON time_day_details
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND EXISTS (SELECT 1 FROM time_day_locks l WHERE l.status <> 'reopened' AND l.employee_id = OLD.employee_id AND l.work_date = OLD.work_date)
BEGIN SELECT RAISE(ABORT, 'calight_time_locked'); END;

CREATE TRIGGER time_private_trips_lock_delete BEFORE DELETE ON time_private_trips
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND EXISTS (SELECT 1 FROM time_day_locks l WHERE l.status <> 'reopened' AND l.employee_id = OLD.employee_id AND l.work_date = OLD.work_date)
BEGIN SELECT RAISE(ABORT, 'calight_time_locked'); END;

CREATE TRIGGER time_absences_lock_delete BEFORE DELETE ON time_absences
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND EXISTS (SELECT 1 FROM time_day_locks l WHERE l.status <> 'reopened' AND l.employee_id = OLD.employee_id AND l.work_date = OLD.work_date)
BEGIN SELECT RAISE(ABORT, 'calight_time_locked'); END;

CREATE TRIGGER daily_report_statements_no_delete BEFORE DELETE ON daily_report_statements
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_statement_immutable'); END;

CREATE TRIGGER daily_reports_no_delete BEFORE DELETE ON daily_reports
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (OLD.submitted_once = 1 OR OLD.status <> 'draft')
BEGIN SELECT RAISE(ABORT, 'calight_report_locked'); END;

CREATE TRIGGER daily_report_entries_lock_delete BEFORE DELETE ON daily_report_time_entries
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND (SELECT status FROM daily_reports WHERE id = OLD.report_id) IN ('submitted', 'approved', 'cancelled')
BEGIN SELECT RAISE(ABORT, 'calight_report_locked'); END;

CREATE TRIGGER order_status_history_revert_reason BEFORE INSERT ON order_status_history
WHEN NEW.change_kind = 'revert' AND (trim(NEW.reason) = '' OR NEW.changed_by_user_id IS NULL)
BEGIN SELECT RAISE(ABORT, 'calight_revert_reason_required'); END;

CREATE TRIGGER contact_relations_person_insert BEFORE INSERT ON contact_relations
WHEN (SELECT kind FROM contacts WHERE id = NEW.person_contact_id) IS NOT 'individual'
BEGIN SELECT RAISE(ABORT, 'calight_relation_person_required'); END;

CREATE TRIGGER contact_relations_person_update BEFORE UPDATE OF person_contact_id ON contact_relations
WHEN (SELECT kind FROM contacts WHERE id = NEW.person_contact_id) IS NOT 'individual'
BEGIN SELECT RAISE(ABORT, 'calight_relation_person_required'); END;

CREATE TRIGGER contacts_relation_person_kind BEFORE UPDATE OF kind ON contacts
WHEN NEW.kind <> 'individual' AND EXISTS (SELECT 1 FROM contact_relations WHERE person_contact_id = NEW.id)
BEGIN SELECT RAISE(ABORT, 'calight_relation_person_required'); END;

CREATE TRIGGER contact_events_immutable BEFORE UPDATE ON contact_events
BEGIN SELECT RAISE(ABORT, 'calight_contact_event_immutable'); END;

CREATE TRIGGER contact_migration_runs_immutable BEFORE UPDATE ON contact_migration_runs
WHEN OLD.status <> 'running'
BEGIN SELECT RAISE(ABORT, 'calight_migration_run_immutable'); END;

CREATE TRIGGER contact_migration_runs_keep BEFORE DELETE ON contact_migration_runs
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_migration_run_immutable'); END;

CREATE TRIGGER customers_contact_required_insert BEFORE INSERT ON customers
WHEN NEW.contact_id IS NULL
BEGIN SELECT RAISE(ABORT, 'calight_contact_required'); END;

CREATE TRIGGER customers_contact_required_update BEFORE UPDATE OF contact_id ON customers
WHEN NEW.contact_id IS NULL
BEGIN SELECT RAISE(ABORT, 'calight_contact_required'); END;

CREATE TRIGGER suppliers_contact_required_insert BEFORE INSERT ON suppliers
WHEN NEW.contact_id IS NULL
BEGIN SELECT RAISE(ABORT, 'calight_contact_required'); END;

CREATE TRIGGER suppliers_contact_required_update BEFORE UPDATE OF contact_id ON suppliers
WHEN NEW.contact_id IS NULL
BEGIN SELECT RAISE(ABORT, 'calight_contact_required'); END;

CREATE TRIGGER customers_legacy_frozen BEFORE UPDATE OF customer_type, company_name, first_name, last_name, street, house_number,
    postal_code, city, country, email, phone, website ON customers
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND (OLD.customer_type IS NOT NEW.customer_type OR OLD.company_name IS NOT NEW.company_name OR OLD.first_name IS NOT NEW.first_name
        OR OLD.last_name IS NOT NEW.last_name OR OLD.street IS NOT NEW.street OR OLD.house_number IS NOT NEW.house_number
        OR OLD.postal_code IS NOT NEW.postal_code OR OLD.city IS NOT NEW.city OR OLD.country IS NOT NEW.country
        OR OLD.email IS NOT NEW.email OR OLD.phone IS NOT NEW.phone OR OLD.website IS NOT NEW.website)
BEGIN SELECT RAISE(ABORT, 'calight_legacy_contact_data_frozen'); END;

CREATE TRIGGER suppliers_legacy_frozen BEFORE UPDATE OF name, contact, street, house_number, postal_code, city, country ON suppliers
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND (OLD.name IS NOT NEW.name OR OLD.contact IS NOT NEW.contact OR OLD.street IS NOT NEW.street
        OR OLD.house_number IS NOT NEW.house_number OR OLD.postal_code IS NOT NEW.postal_code OR OLD.city IS NOT NEW.city
        OR OLD.country IS NOT NEW.country)
BEGIN SELECT RAISE(ABORT, 'calight_legacy_contact_data_frozen'); END;

CREATE TRIGGER customers_legacy_empty_insert BEFORE INSERT ON customers
WHEN NEW.company_name <> '' OR NEW.first_name <> '' OR NEW.last_name <> '' OR NEW.street <> '' OR NEW.house_number <> ''
    OR NEW.postal_code <> '' OR NEW.city <> '' OR NEW.email <> '' OR NEW.phone <> '' OR NEW.website <> ''
BEGIN SELECT RAISE(ABORT, 'calight_legacy_contact_data_frozen'); END;

CREATE TRIGGER suppliers_legacy_empty_insert BEFORE INSERT ON suppliers
WHEN NEW.name <> '' OR NEW.contact <> '' OR NEW.street <> '' OR NEW.house_number <> '' OR NEW.postal_code <> ''
    OR NEW.city <> '' OR NEW.country <> ''
BEGIN SELECT RAISE(ABORT, 'calight_legacy_contact_data_frozen'); END;

CREATE TRIGGER customer_contacts_frozen_insert BEFORE INSERT ON customer_contacts
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_legacy_contact_data_frozen'); END;

CREATE TRIGGER customer_contacts_frozen_update BEFORE UPDATE ON customer_contacts
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_legacy_contact_data_frozen'); END;

CREATE TRIGGER customer_contacts_frozen_delete BEFORE DELETE ON customer_contacts
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_legacy_contact_data_frozen'); END;

CREATE TRIGGER customer_addresses_frozen_insert BEFORE INSERT ON customer_addresses
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_legacy_contact_data_frozen'); END;

CREATE TRIGGER customer_addresses_frozen_update BEFORE UPDATE ON customer_addresses
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_legacy_contact_data_frozen'); END;

CREATE TRIGGER customer_addresses_frozen_delete BEFORE DELETE ON customer_addresses
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_legacy_contact_data_frozen'); END;

CREATE TRIGGER customers_role_state_insert BEFORE INSERT ON customers
WHEN NEW.role_ended_at IS NOT NULL AND NEW.active <> 0
BEGIN SELECT RAISE(ABORT, 'calight_role_ended_active'); END;

CREATE TRIGGER customers_role_state_update BEFORE UPDATE OF active, role_ended_at ON customers
WHEN NEW.role_ended_at IS NOT NULL AND NEW.active <> 0
BEGIN SELECT RAISE(ABORT, 'calight_role_ended_active'); END;

CREATE TRIGGER suppliers_role_state_insert BEFORE INSERT ON suppliers
WHEN NEW.role_ended_at IS NOT NULL AND NEW.active <> 0
BEGIN SELECT RAISE(ABORT, 'calight_role_ended_active'); END;

CREATE TRIGGER suppliers_role_state_update BEFORE UPDATE OF active, role_ended_at ON suppliers
WHEN NEW.role_ended_at IS NOT NULL AND NEW.active <> 0
BEGIN SELECT RAISE(ABORT, 'calight_role_ended_active'); END;

CREATE TRIGGER order_contacts_person_insert BEFORE INSERT ON order_contacts
WHEN COALESCE((SELECT kind FROM contacts WHERE id = NEW.contact_id), '') <> 'individual'
BEGIN
    SELECT RAISE(ABORT, 'calight_order_contact_person');
END;

CREATE TRIGGER order_contacts_person_update BEFORE UPDATE OF contact_id ON order_contacts
WHEN COALESCE((SELECT kind FROM contacts WHERE id = NEW.contact_id), '') <> 'individual'
BEGIN
    SELECT RAISE(ABORT, 'calight_order_contact_person');
END;

CREATE TRIGGER contact_remote_insert_check BEFORE INSERT ON contact_remote
BEGIN
    SELECT RAISE(ABORT, 'contact_remote requires carddav book')
        WHERE (SELECT kind FROM contact_books WHERE id = NEW.book_id) IS NOT 'carddav';
    SELECT RAISE(ABORT, 'contact_remote book mismatch')
        WHERE (SELECT book_id FROM contacts WHERE id = NEW.contact_id) IS NOT NEW.book_id;
END;

CREATE TRIGGER contact_remote_update_check BEFORE UPDATE OF contact_id, book_id ON contact_remote
BEGIN
    SELECT RAISE(ABORT, 'contact_remote identity is immutable');
END;

CREATE TRIGGER contacts_remote_book_fixed BEFORE UPDATE OF book_id ON contacts
    WHEN NEW.book_id IS NOT OLD.book_id AND EXISTS (SELECT 1 FROM contact_remote WHERE contact_id = OLD.id)
BEGIN
    SELECT RAISE(ABORT, 'contact with remote mapping cannot change book');
END;

CREATE TRIGGER orders_no_invoiced_insert BEFORE INSERT ON orders
WHEN NEW.status = 'invoiced'
BEGIN SELECT RAISE(ABORT, 'calight_order_invoiced_retired'); END;

CREATE TRIGGER orders_no_invoiced_update BEFORE UPDATE OF status ON orders
WHEN NEW.status = 'invoiced'
BEGIN SELECT RAISE(ABORT, 'calight_order_invoiced_retired'); END;

CREATE TRIGGER orders_billing_closure_insert BEFORE INSERT ON orders
WHEN NEW.billing_closed_at IS NOT NULL OR NEW.billing_closure_kind IS NOT NULL OR NEW.billing_closed_by_user_id IS NOT NULL
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_invalid'); END;

CREATE TRIGGER orders_billing_closure_update BEFORE UPDATE OF billing_closed_at, billing_closure_kind, billing_closed_by_user_id ON orders
WHEN (NEW.billing_closed_at IS NULL) <> (NEW.billing_closure_kind IS NULL)
    OR (NEW.billing_closure_kind IS NOT NULL AND NEW.billing_closure_kind NOT IN ('complete', 'no_billing', 'legacy'))
    OR (NEW.billing_closure_kind IS NULL AND NEW.billing_closed_by_user_id IS NOT NULL)
    OR (NEW.billing_closure_kind = 'legacy' AND OLD.billing_closure_kind IS NOT 'legacy')
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_invalid'); END;

CREATE TRIGGER orders_billing_closed_status BEFORE UPDATE OF status, billing_closed_at ON orders
WHEN NEW.billing_closed_at IS NOT NULL AND NEW.status <> 'completed'
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER order_billing_history_no_update BEFORE UPDATE ON order_billing_history
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_history_immutable'); END;

CREATE TRIGGER order_billing_history_no_delete BEFORE DELETE ON order_billing_history
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_history_immutable'); END;

CREATE TRIGGER work_reports_billing_closed_insert BEFORE INSERT ON work_reports
WHEN NEW.order_id IS NOT NULL
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER work_reports_billing_closed_update BEFORE UPDATE OF order_id, status, superseded_by_id, net_total ON work_reports
WHEN NEW.order_id IS NOT NULL
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
    AND (NEW.order_id IS NOT OLD.order_id OR NEW.status IS NOT OLD.status
        OR NEW.superseded_by_id IS NOT OLD.superseded_by_id OR NEW.net_total IS NOT OLD.net_total)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER work_report_billing_items_closed_insert BEFORE INSERT ON work_report_billing_items
WHEN EXISTS (SELECT 1 FROM work_reports w JOIN orders o ON o.id = w.order_id
    WHERE w.id = NEW.report_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER work_report_billing_items_closed_delete BEFORE DELETE ON work_report_billing_items
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND EXISTS (SELECT 1 FROM work_reports w JOIN orders o ON o.id = w.order_id
    WHERE w.id = OLD.report_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER measurements_billing_closed_insert BEFORE INSERT ON measurements
WHEN EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER measurements_billing_closed_update BEFORE UPDATE OF status ON measurements
WHEN NEW.status IS NOT OLD.status
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER daily_reports_billing_closed_insert BEFORE INSERT ON daily_reports
WHEN NEW.order_id IS NOT NULL
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER daily_reports_billing_closed_assign BEFORE UPDATE OF order_id ON daily_reports
WHEN NEW.order_id IS NOT NULL AND NEW.order_id IS NOT OLD.order_id
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER daily_reports_billing_closed_submit BEFORE UPDATE OF status ON daily_reports
WHEN NEW.status = 'submitted' AND OLD.status IS NOT 'submitted' AND NEW.order_id IS NOT NULL
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER material_requests_billing_closed_insert BEFORE INSERT ON material_requests
WHEN NEW.order_id IS NOT NULL
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER order_addenda_billing_closed_insert BEFORE INSERT ON order_addenda
WHEN EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER work_reports_evaluated_replacement BEFORE UPDATE OF superseded_by_id ON work_reports
WHEN OLD.status = 'processed' AND OLD.superseded_by_id IS NULL AND NEW.superseded_by_id IS NOT NULL
    AND NOT EXISTS (SELECT 1 FROM work_reports c WHERE c.id = NEW.superseded_by_id
        AND c.evaluated_replacement_confirmed_at IS NOT NULL AND c.evaluated_replacement_confirmed_by_user_id IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_evaluated_replacement_unconfirmed'); END;

CREATE TRIGGER work_reports_superseded_no_processing BEFORE UPDATE OF status ON work_reports
WHEN NEW.status = 'processed' AND OLD.status IS NOT 'processed' AND NEW.superseded_by_id IS NOT NULL
BEGIN SELECT RAISE(ABORT, 'calight_work_report_superseded'); END;

CREATE TRIGGER billings_insert_draft BEFORE INSERT ON billings
WHEN NEW.status <> 'draft'
BEGIN SELECT RAISE(ABORT, 'calight_billing_invalid'); END;

CREATE TRIGGER billings_status_transition BEFORE UPDATE OF status ON billings
WHEN NEW.status IS NOT OLD.status AND NOT EXISTS (SELECT 1 FROM system_purge_guard) AND NOT (
    (OLD.status = 'draft' AND NEW.status = 'prepared' AND OLD.origin = 'prepared')
    OR (OLD.status = 'prepared' AND NEW.status IN ('booked', 'discarded'))
    OR (OLD.status = 'draft' AND NEW.status = 'booked' AND OLD.origin IN ('recorded', 'legacy')))
BEGIN SELECT RAISE(ABORT, 'calight_billing_invalid'); END;

CREATE TRIGGER billings_closed_insert BEFORE INSERT ON billings
WHEN NEW.origin = 'prepared' AND NEW.order_id IS NOT NULL
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER billings_closed_prepare BEFORE UPDATE OF status ON billings
WHEN NEW.status = 'prepared' AND OLD.status = 'draft'
    AND EXISTS (SELECT 1 FROM billing_lines l JOIN orders o ON o.id = l.order_id WHERE l.billing_id = NEW.id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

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

CREATE TRIGGER billing_events_no_update BEFORE UPDATE ON billing_events
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billing_events_no_delete BEFORE DELETE ON billing_events
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND NOT EXISTS (SELECT 1 FROM billings b WHERE b.id = OLD.billing_id AND b.status = 'draft')
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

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

CREATE TRIGGER orders_billing_close_prepared BEFORE UPDATE OF billing_closed_at ON orders
WHEN NEW.billing_closed_at IS NOT NULL AND OLD.billing_closed_at IS NULL
    AND EXISTS (SELECT 1 FROM billings b WHERE b.status = 'prepared'
        AND (b.order_id = NEW.id OR EXISTS (SELECT 1 FROM billing_lines l WHERE l.billing_id = b.id AND l.order_id = NEW.id)))
BEGIN SELECT RAISE(ABORT, 'calight_billing_prepared_open'); END;

CREATE TRIGGER billing_allocations_insert BEFORE INSERT ON billing_allocations
WHEN NOT EXISTS (SELECT 1 FROM billings b WHERE b.id = NEW.billing_id AND b.status = 'booked')
    OR NOT EXISTS (SELECT 1 FROM work_report_billing_items i JOIN work_reports w ON w.id = i.report_id
        WHERE i.id = NEW.work_report_billing_item_id AND w.id = NEW.work_report_id AND w.status = 'processed' AND w.order_id = NEW.order_id)
BEGIN SELECT RAISE(ABORT, 'calight_billing_allocation_invalid'); END;

CREATE TRIGGER billing_allocations_reverse BEFORE INSERT ON billing_allocations
WHEN NEW.direction = 'reverse' AND NOT EXISTS (SELECT 1 FROM billing_allocations a WHERE a.id = NEW.reverses_allocation_id
    AND a.direction = 'allocate' AND a.billing_id = NEW.billing_id AND a.work_report_billing_item_id = NEW.work_report_billing_item_id
    AND a.quantity = NEW.quantity AND a.amount = NEW.amount)
BEGIN SELECT RAISE(ABORT, 'calight_billing_allocation_invalid'); END;

CREATE TRIGGER billing_allocations_no_update BEFORE UPDATE ON billing_allocations
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billing_allocations_no_delete BEFORE DELETE ON billing_allocations
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billing_lines_work_report_item BEFORE INSERT ON billing_lines
WHEN NEW.line_kind = 'work_report_item' AND NOT EXISTS (SELECT 1 FROM work_report_billing_items i JOIN work_reports w ON w.id = i.report_id
    WHERE i.id = NEW.work_report_billing_item_id AND w.id = NEW.work_report_id AND w.order_id = NEW.order_id)
BEGIN SELECT RAISE(ABORT, 'calight_billing_invalid'); END;

CREATE TRIGGER work_reports_billed_reopen BEFORE UPDATE OF status ON work_reports
WHEN OLD.status = 'processed' AND NEW.status <> 'processed' AND NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (
    EXISTS (SELECT 1 FROM billing_lines l JOIN billings b ON b.id = l.billing_id
        WHERE l.work_report_id = OLD.id AND l.line_kind = 'work_report_item' AND b.status IN ('prepared', 'booked'))
    OR EXISTS (SELECT 1 FROM billing_allocations a WHERE a.work_report_id = OLD.id))
BEGIN SELECT RAISE(ABORT, 'calight_work_report_billed'); END;

CREATE TRIGGER work_reports_billed_mode BEFORE UPDATE OF billing_mode ON work_reports
WHEN NEW.billing_mode IS NOT OLD.billing_mode AND NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (
    EXISTS (SELECT 1 FROM billing_lines l JOIN billings b ON b.id = l.billing_id
        WHERE l.work_report_id = OLD.id AND l.line_kind = 'work_report_item' AND b.status IN ('prepared', 'booked'))
    OR EXISTS (SELECT 1 FROM billing_allocations a WHERE a.work_report_id = OLD.id))
BEGIN SELECT RAISE(ABORT, 'calight_work_report_billed'); END;

CREATE TRIGGER work_report_billing_items_billed_update BEFORE UPDATE ON work_report_billing_items
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (
    EXISTS (SELECT 1 FROM billing_lines l JOIN billings b ON b.id = l.billing_id
        WHERE l.work_report_billing_item_id = OLD.id AND l.line_kind = 'work_report_item' AND b.status IN ('prepared', 'booked'))
    OR EXISTS (SELECT 1 FROM billing_allocations a WHERE a.work_report_billing_item_id = OLD.id))
BEGIN SELECT RAISE(ABORT, 'calight_work_report_billed'); END;

CREATE TRIGGER work_report_billing_items_billed_delete BEFORE DELETE ON work_report_billing_items
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (
    EXISTS (SELECT 1 FROM billing_lines l JOIN billings b ON b.id = l.billing_id
        WHERE l.work_report_billing_item_id = OLD.id AND l.line_kind = 'work_report_item' AND b.status IN ('prepared', 'booked'))
    OR EXISTS (SELECT 1 FROM billing_allocations a WHERE a.work_report_billing_item_id = OLD.id))
BEGIN SELECT RAISE(ABORT, 'calight_work_report_billed'); END;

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

CREATE TRIGGER billing_releases_insert BEFORE INSERT ON billing_releases
WHEN NOT EXISTS (SELECT 1 FROM billings b WHERE b.id = NEW.billing_id AND b.status = 'booked'
        AND b.kind IN ('credit', 'cancellation', 'write_off') AND b.order_id = NEW.order_id)
    OR NOT EXISTS (SELECT 1 FROM billings s WHERE s.id = NEW.source_billing_id AND s.status = 'booked' AND s.order_id = NEW.order_id)
    OR (NEW.target_kind = 'work_report_item' AND NOT EXISTS (SELECT 1 FROM work_report_billing_items i JOIN work_reports w ON w.id = i.report_id
        WHERE i.id = NEW.work_report_billing_item_id AND w.id = NEW.work_report_id AND w.order_id = NEW.order_id))
BEGIN SELECT RAISE(ABORT, 'calight_billing_release_invalid'); END;

CREATE TRIGGER billing_releases_limit BEFORE INSERT ON billing_releases
WHEN NEW.target_kind = 'work_report_item' AND (
    (NEW.direction = 'release' AND CAST(NEW.quantity AS REAL)
        + (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
            FROM billing_releases r WHERE r.source_billing_id = NEW.source_billing_id AND r.work_report_billing_item_id = NEW.work_report_billing_item_id)
        > (SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l
            WHERE l.billing_id = NEW.source_billing_id AND l.line_kind = 'work_report_item' AND l.work_report_billing_item_id = NEW.work_report_billing_item_id)
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_allocations a WHERE a.billing_id = NEW.source_billing_id AND a.work_report_billing_item_id = NEW.work_report_billing_item_id)
        + 0.0005)
    OR (NEW.direction = 'rebill' AND CAST(NEW.quantity AS REAL)
        > (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
            FROM billing_releases r WHERE r.source_billing_id = NEW.source_billing_id AND r.work_report_billing_item_id = NEW.work_report_billing_item_id)
        + 0.0005))
BEGIN SELECT RAISE(ABORT, 'calight_billing_overcorrected'); END;

CREATE TRIGGER billing_releases_rebill_capacity BEFORE INSERT ON billing_releases
WHEN NEW.direction = 'rebill' AND NEW.target_kind = 'work_report_item' AND EXISTS (SELECT 1 FROM work_report_billing_items i JOIN work_reports w ON w.id = i.report_id
    WHERE i.id = NEW.work_report_billing_item_id AND CAST(NEW.quantity AS REAL)
        + (SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l JOIN billings b ON b.id = l.billing_id
            WHERE l.work_report_billing_item_id = i.id AND l.line_kind = 'work_report_item' AND b.status IN ('prepared', 'booked'))
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_allocations a WHERE a.work_report_billing_item_id = i.id)
        - (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
            FROM billing_releases r WHERE r.work_report_billing_item_id = i.id)
        > (CASE WHEN COALESCE(i.billing_mode, w.billing_mode) IN ('effort', 'flat') THEN CAST(COALESCE(i.billable_quantity, i.quantity) AS REAL) ELSE 0 END) + 0.0005)
BEGIN SELECT RAISE(ABORT, 'calight_work_report_overbilled'); END;

CREATE TRIGGER billing_releases_no_update BEFORE UPDATE ON billing_releases
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billing_releases_no_delete BEFORE DELETE ON billing_releases
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billing_allocations_reverse_released BEFORE INSERT ON billing_allocations
WHEN NEW.direction = 'reverse' AND
    (SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l
        WHERE l.billing_id = NEW.billing_id AND l.line_kind = 'work_report_item' AND l.work_report_billing_item_id = NEW.work_report_billing_item_id)
    + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
        FROM billing_allocations a WHERE a.billing_id = NEW.billing_id AND a.work_report_billing_item_id = NEW.work_report_billing_item_id)
    - CAST(NEW.quantity AS REAL)
    < (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
        FROM billing_releases r WHERE r.source_billing_id = NEW.billing_id AND r.work_report_billing_item_id = NEW.work_report_billing_item_id) - 0.0005
BEGIN SELECT RAISE(ABORT, 'calight_billing_overcorrected'); END;

CREATE TRIGGER billing_allocations_capacity BEFORE INSERT ON billing_allocations
WHEN NEW.direction = 'allocate' AND EXISTS (SELECT 1 FROM work_report_billing_items i JOIN work_reports w ON w.id = i.report_id
    WHERE i.id = NEW.work_report_billing_item_id AND CAST(NEW.quantity AS REAL)
        + (SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l JOIN billings b ON b.id = l.billing_id
            WHERE l.work_report_billing_item_id = i.id AND l.line_kind = 'work_report_item' AND b.status IN ('prepared', 'booked'))
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_allocations a WHERE a.work_report_billing_item_id = i.id)
        - (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
            FROM billing_releases r WHERE r.work_report_billing_item_id = i.id)
        > (CASE WHEN COALESCE(i.billing_mode, w.billing_mode) IN ('effort', 'flat') THEN CAST(COALESCE(i.billable_quantity, i.quantity) AS REAL) ELSE 0 END) + 0.0005)
BEGIN SELECT RAISE(ABORT, 'calight_work_report_overbilled'); END;

CREATE TRIGGER billings_work_report_capacity BEFORE UPDATE OF status ON billings
WHEN OLD.status = 'draft' AND NEW.status IN ('prepared', 'booked') AND EXISTS (
    SELECT 1 FROM billing_lines own JOIN work_report_billing_items i ON i.id = own.work_report_billing_item_id JOIN work_reports w ON w.id = i.report_id
    WHERE own.billing_id = NEW.id AND own.line_kind = 'work_report_item' AND (
        w.status <> 'processed'
        OR (SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l JOIN billings b ON b.id = l.billing_id
            WHERE l.work_report_billing_item_id = i.id AND l.line_kind = 'work_report_item' AND (b.status IN ('prepared', 'booked') OR b.id = NEW.id))
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_allocations a WHERE a.work_report_billing_item_id = i.id)
        - (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
            FROM billing_releases r WHERE r.work_report_billing_item_id = i.id)
        > (CASE WHEN COALESCE(i.billing_mode, w.billing_mode) IN ('effort', 'flat') THEN CAST(COALESCE(i.billable_quantity, i.quantity) AS REAL) ELSE 0 END) + 0.0005))
BEGIN SELECT RAISE(ABORT, 'calight_work_report_overbilled'); END;

CREATE TRIGGER billings_related_insert BEFORE INSERT ON billings
WHEN (NEW.related_billing_id IS NOT NULL AND (
        NOT EXISTS (SELECT 1 FROM billings r WHERE r.id = NEW.related_billing_id AND r.status = 'booked' AND r.order_id IS NEW.order_id)
        OR (NEW.kind IN ('credit', 'cancellation') AND EXISTS (SELECT 1 FROM billings r WHERE r.id = NEW.related_billing_id AND r.kind = 'write_off'))
        OR (NEW.kind = 'write_off' AND NOT EXISTS (SELECT 1 FROM billings r WHERE r.id = NEW.related_billing_id AND r.kind = 'write_off' AND r.related_billing_id IS NULL))
        OR (NEW.kind = 'replacement' AND NOT EXISTS (SELECT 1 FROM billings r WHERE r.id = NEW.related_billing_id
            AND r.kind IN ('invoice', 'partial', 'progress', 'final', 'replacement', 'client_credit')))
        OR NEW.kind IN ('invoice', 'partial', 'progress', 'final')))
BEGIN SELECT RAISE(ABORT, 'calight_billing_relation_invalid'); END;

CREATE TRIGGER billings_correction_limit BEFORE UPDATE OF status ON billings
WHEN NEW.status = 'booked' AND OLD.status <> 'booked' AND NEW.kind IN ('credit', 'cancellation') AND
    CAST(NEW.external_net_total AS REAL)
    + (SELECT COALESCE(SUM(CAST(c.external_net_total AS REAL)), 0) FROM billings c
        WHERE c.related_billing_id = NEW.related_billing_id AND c.status = 'booked' AND c.kind IN ('credit', 'cancellation') AND c.id <> NEW.id)
    - (SELECT COALESCE(SUM(CAST(g.external_net_total AS REAL)), 0) FROM billings g JOIN billings c ON c.id = g.related_billing_id
        WHERE c.related_billing_id = NEW.related_billing_id AND c.status = 'booked' AND c.kind IN ('credit', 'cancellation')
            AND g.status = 'booked' AND g.kind = 'cancellation')
    > (SELECT CAST(o.external_net_total AS REAL) FROM billings o WHERE o.id = NEW.related_billing_id) + 0.005
BEGIN SELECT RAISE(ABORT, 'calight_billing_overcorrected'); END;

CREATE TRIGGER billings_correction_origin_amount BEFORE UPDATE OF external_net_total ON billings
WHEN OLD.status = 'booked' AND NEW.external_net_total IS NOT OLD.external_net_total AND
    (SELECT COALESCE(SUM(CAST(c.external_net_total AS REAL)), 0) FROM billings c
        WHERE c.related_billing_id = NEW.id AND c.status = 'booked' AND c.kind IN ('credit', 'cancellation'))
    - (SELECT COALESCE(SUM(CAST(g.external_net_total AS REAL)), 0) FROM billings g JOIN billings c ON c.id = g.related_billing_id
        WHERE c.related_billing_id = NEW.id AND c.status = 'booked' AND c.kind IN ('credit', 'cancellation')
            AND g.status = 'booked' AND g.kind = 'cancellation')
    > CAST(NEW.external_net_total AS REAL) + 0.005
BEGIN SELECT RAISE(ABORT, 'calight_billing_overcorrected'); END;

CREATE TRIGGER billings_external_issuer_unique BEFORE UPDATE ON billings
WHEN NEW.status = 'booked' AND NEW.external_number_key IS NOT NULL
    AND (OLD.status <> 'booked' OR NEW.external_number_key IS NOT OLD.external_number_key OR NEW.external_issuer IS NOT OLD.external_issuer)
    AND EXISTS (SELECT 1 FROM billings o WHERE o.id <> NEW.id AND o.status = 'booked'
        AND o.external_issuer = NEW.external_issuer AND o.external_number_key = NEW.external_number_key)
BEGIN SELECT RAISE(ABORT, 'calight_billing_external_duplicate'); END;

CREATE TRIGGER billing_allocations_reverse_closed BEFORE INSERT ON billing_allocations
WHEN NEW.direction = 'reverse'
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER order_quantity_decisions_no_update BEFORE UPDATE ON order_quantity_decisions
BEGIN SELECT RAISE(ABORT, 'calight_quantity_decision_immutable'); END;

CREATE TRIGGER order_quantity_decisions_no_delete BEFORE DELETE ON order_quantity_decisions
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_quantity_decision_immutable'); END;

CREATE TRIGGER order_quantity_decisions_closed BEFORE INSERT ON order_quantity_decisions
WHEN EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER measurements_completion_sequence BEFORE UPDATE OF status ON measurements
WHEN NEW.status = 'completed' AND OLD.status <> 'completed' AND NEW.completion_sequence IS NULL
BEGIN SELECT RAISE(ABORT, 'calight_measurement_sequence_missing'); END;

CREATE TRIGGER measurements_completion_sequence_fixed BEFORE UPDATE OF completion_sequence ON measurements
WHEN OLD.completion_sequence IS NOT NULL AND NEW.completion_sequence IS NOT OLD.completion_sequence
    AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_measurement_sequence_missing'); END;

CREATE TRIGGER billing_measurement_shares_insert BEFORE INSERT ON billing_measurement_shares
WHEN NOT EXISTS (SELECT 1 FROM measurements m WHERE m.id = NEW.measurement_id AND m.order_id = NEW.order_id AND m.status = 'completed')
    OR (NEW.billing_line_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM billing_lines l JOIN billings b ON b.id = l.billing_id
        WHERE l.id = NEW.billing_line_id AND l.line_kind = 'position' AND l.pricing_basis = 'measured' AND l.order_id = NEW.order_id AND b.status = 'draft'))
    OR (NEW.release_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM billing_releases r WHERE r.id = NEW.release_id AND r.target_kind = 'position' AND r.order_id = NEW.order_id))
BEGIN SELECT RAISE(ABORT, 'calight_billing_share_invalid'); END;

CREATE TRIGGER billing_measurement_shares_no_update BEFORE UPDATE ON billing_measurement_shares
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billing_measurement_shares_no_delete BEFORE DELETE ON billing_measurement_shares
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (OLD.billing_line_id IS NULL
    OR EXISTS (SELECT 1 FROM billing_lines l JOIN billings b ON b.id = l.billing_id WHERE l.id = OLD.billing_line_id AND b.status <> 'draft'))
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billing_lines_position_basis BEFORE INSERT ON billing_lines
WHEN (NEW.pricing_basis IS NOT NULL AND NEW.line_kind <> 'position')
    OR (NEW.line_kind = 'position' AND NEW.effect = 'billed' AND NEW.pricing_basis IS NULL)
    OR (NEW.line_kind = 'position' AND NEW.effect = 'billed' AND NEW.quantity_decision_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM order_quantity_decisions d WHERE d.id = NEW.quantity_decision_id AND d.order_id = NEW.order_id
            AND d.kind = 'overrun' AND d.decision = 'deviating_price' AND d.unit_price = NEW.unit_price
            AND d.target_source_type = NEW.target_source_type AND d.target_source_id = NEW.target_source_id AND d.target_node_id = NEW.target_node_id
            AND NOT EXISTS (SELECT 1 FROM order_quantity_decisions s WHERE s.supersedes_id = d.id)))
    OR (NEW.line_kind = 'amount_correction' AND NEW.target_node_id IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_billing_invalid'); END;

CREATE TRIGGER billing_position_allocations_insert BEFORE INSERT ON billing_position_allocations
WHEN NOT EXISTS (SELECT 1 FROM billings b WHERE b.id = NEW.billing_id AND b.status = 'booked' AND b.order_id = NEW.order_id
        AND b.kind IN ('invoice', 'partial', 'final', 'replacement', 'client_credit'))
    OR (NEW.measurement_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM measurements m WHERE m.id = NEW.measurement_id AND m.order_id = NEW.order_id AND m.status = 'completed'))
    OR (NEW.direction = 'allocate' AND NEW.pricing_basis = 'contract' AND EXISTS (SELECT 1 FROM measurement_items i JOIN measurements m ON m.id = i.measurement_id
        WHERE m.order_id = NEW.order_id AND m.status = 'completed'
            AND i.source_type = NEW.target_source_type AND i.source_id = NEW.target_source_id AND i.node_id = NEW.target_node_id))
    OR (NEW.direction = 'allocate' AND NEW.quantity_decision_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM order_quantity_decisions d WHERE d.id = NEW.quantity_decision_id AND d.order_id = NEW.order_id
            AND d.kind = 'overrun' AND d.decision = 'deviating_price' AND d.unit_price = NEW.unit_price
            AND d.target_source_type = NEW.target_source_type AND d.target_source_id = NEW.target_source_id AND d.target_node_id = NEW.target_node_id
            AND NOT EXISTS (SELECT 1 FROM order_quantity_decisions s WHERE s.supersedes_id = d.id)))
BEGIN SELECT RAISE(ABORT, 'calight_billing_allocation_invalid'); END;

CREATE TRIGGER billing_position_allocations_reverse BEFORE INSERT ON billing_position_allocations
WHEN NEW.direction = 'reverse' AND NOT EXISTS (SELECT 1 FROM billing_position_allocations a WHERE a.id = NEW.reverses_allocation_id
    AND a.direction = 'allocate' AND a.billing_id = NEW.billing_id AND a.order_id = NEW.order_id
    AND a.target_source_type = NEW.target_source_type AND a.target_source_id = NEW.target_source_id AND a.target_node_id = NEW.target_node_id
    AND a.quantity_decision_id IS NEW.quantity_decision_id AND a.measurement_id IS NEW.measurement_id AND a.pricing_basis = NEW.pricing_basis
    AND a.quantity = NEW.quantity AND a.amount = NEW.amount AND a.discount_amount = NEW.discount_amount)
BEGIN SELECT RAISE(ABORT, 'calight_billing_allocation_invalid'); END;

CREATE TRIGGER billing_position_allocations_reverse_closed BEFORE INSERT ON billing_position_allocations
WHEN NEW.direction = 'reverse' AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER billing_position_allocations_reverse_released BEFORE INSERT ON billing_position_allocations
WHEN NEW.direction = 'reverse' AND (
    (SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l
        WHERE l.billing_id = NEW.billing_id AND l.line_kind = 'position' AND l.effect = 'billed'
            AND l.target_source_type = NEW.target_source_type AND l.target_source_id = NEW.target_source_id AND l.target_node_id = NEW.target_node_id
            AND l.quantity_decision_id IS NEW.quantity_decision_id)
    + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
        FROM billing_position_allocations a WHERE a.billing_id = NEW.billing_id
            AND a.target_source_type = NEW.target_source_type AND a.target_source_id = NEW.target_source_id AND a.target_node_id = NEW.target_node_id
            AND a.quantity_decision_id IS NEW.quantity_decision_id)
    - CAST(NEW.quantity AS REAL)
    < (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
        FROM billing_releases r WHERE r.source_billing_id = NEW.billing_id AND r.target_kind = 'position'
            AND r.target_source_type = NEW.target_source_type AND r.target_source_id = NEW.target_source_id AND r.target_node_id = NEW.target_node_id
            AND r.quantity_decision_id IS NEW.quantity_decision_id) - 0.0005
    OR (NEW.measurement_id IS NOT NULL AND
        (SELECT COALESCE(SUM(CAST(s.quantity AS REAL)), 0) FROM billing_measurement_shares s JOIN billing_lines l ON l.id = s.billing_line_id
            WHERE l.billing_id = NEW.billing_id AND s.measurement_id = NEW.measurement_id
                AND s.source_type = NEW.target_source_type AND s.source_id = NEW.target_source_id AND s.node_id = NEW.target_node_id)
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_position_allocations a WHERE a.billing_id = NEW.billing_id AND a.measurement_id = NEW.measurement_id
                AND a.target_source_type = NEW.target_source_type AND a.target_source_id = NEW.target_source_id AND a.target_node_id = NEW.target_node_id)
        - CAST(NEW.quantity AS REAL)
        < (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(s.quantity AS REAL) ELSE -CAST(s.quantity AS REAL) END), 0)
            FROM billing_measurement_shares s JOIN billing_releases r ON r.id = s.release_id
            WHERE r.source_billing_id = NEW.billing_id AND s.measurement_id = NEW.measurement_id
                AND s.source_type = NEW.target_source_type AND s.source_id = NEW.target_source_id AND s.node_id = NEW.target_node_id) - 0.0005))
BEGIN SELECT RAISE(ABORT, 'calight_billing_overcorrected'); END;

CREATE TRIGGER billing_position_allocations_capacity BEFORE INSERT ON billing_position_allocations
WHEN NEW.direction = 'allocate' AND (
    (NEW.measurement_id IS NOT NULL AND CAST(NEW.quantity AS REAL)
        + (SELECT COALESCE(SUM(CAST(s.quantity AS REAL)), 0) FROM billing_measurement_shares s
            JOIN billing_lines l ON l.id = s.billing_line_id JOIN billings b ON b.id = l.billing_id
            WHERE s.measurement_id = NEW.measurement_id AND s.source_type = NEW.target_source_type AND s.source_id = NEW.target_source_id
                AND s.node_id = NEW.target_node_id AND b.status IN ('prepared', 'booked'))
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_position_allocations a WHERE a.measurement_id = NEW.measurement_id
                AND a.target_source_type = NEW.target_source_type AND a.target_source_id = NEW.target_source_id AND a.target_node_id = NEW.target_node_id)
        - (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(s.quantity AS REAL) ELSE -CAST(s.quantity AS REAL) END), 0)
            FROM billing_measurement_shares s JOIN billing_releases r ON r.id = s.release_id
            WHERE s.measurement_id = NEW.measurement_id AND s.source_type = NEW.target_source_type AND s.source_id = NEW.target_source_id
                AND s.node_id = NEW.target_node_id)
        > (SELECT COALESCE(SUM(CAST(i.quantity AS REAL)), 0) FROM measurement_items i JOIN measurements m ON m.id = i.measurement_id
            WHERE m.status = 'completed' AND (m.id = NEW.measurement_id OR m.correction_of_id = NEW.measurement_id)
                AND i.source_type = NEW.target_source_type AND i.source_id = NEW.target_source_id AND i.node_id = NEW.target_node_id) + 0.0005)
    OR (NEW.quantity_decision_id IS NOT NULL AND CAST(NEW.quantity AS REAL)
        + (SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l JOIN billings b ON b.id = l.billing_id
            WHERE l.quantity_decision_id = NEW.quantity_decision_id AND l.line_kind = 'position' AND l.effect = 'billed' AND b.status IN ('prepared', 'booked'))
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_position_allocations a WHERE a.quantity_decision_id = NEW.quantity_decision_id)
        - (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
            FROM billing_releases r WHERE r.quantity_decision_id = NEW.quantity_decision_id AND r.target_kind = 'position')
        > (SELECT CAST(d.quantity AS REAL) FROM order_quantity_decisions d WHERE d.id = NEW.quantity_decision_id) + 0.0005))
BEGIN SELECT RAISE(ABORT, 'calight_position_overbilled'); END;

CREATE TRIGGER billing_position_allocations_no_update BEFORE UPDATE ON billing_position_allocations
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billing_position_allocations_no_delete BEFORE DELETE ON billing_position_allocations
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billings_assignment_completed BEFORE UPDATE OF assignment_completed_at ON billings
WHEN NEW.assignment_completed_at IS NOT NULL AND (NEW.status <> 'booked' OR NEW.kind NOT IN ('invoice', 'partial', 'final', 'replacement', 'client_credit'))
BEGIN SELECT RAISE(ABORT, 'calight_billing_invalid'); END;

CREATE TRIGGER billings_position_capacity BEFORE UPDATE OF status ON billings
WHEN OLD.status = 'draft' AND NEW.status IN ('prepared', 'booked') AND EXISTS (
    SELECT 1 FROM billing_lines own WHERE own.billing_id = NEW.id AND own.line_kind = 'position' AND own.effect = 'billed' AND (
        (own.pricing_basis = 'measured' AND abs(CAST(own.quantity AS REAL)
            - (SELECT COALESCE(SUM(CAST(s.quantity AS REAL)), 0) FROM billing_measurement_shares s WHERE s.billing_line_id = own.id)) > 0.0005)
        OR (own.pricing_basis = 'contract' AND EXISTS (SELECT 1 FROM measurement_items i JOIN measurements m ON m.id = i.measurement_id
            WHERE m.order_id = own.order_id AND m.status = 'completed'
                AND i.source_type = own.target_source_type AND i.source_id = own.target_source_id AND i.node_id = own.target_node_id))
        OR (own.quantity_decision_id IS NOT NULL AND
            (SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l JOIN billings b ON b.id = l.billing_id
                WHERE l.quantity_decision_id = own.quantity_decision_id AND l.line_kind = 'position' AND l.effect = 'billed'
                    AND (b.status IN ('prepared', 'booked') OR b.id = NEW.id))
            + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
                FROM billing_position_allocations a WHERE a.quantity_decision_id = own.quantity_decision_id)
            - (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
                FROM billing_releases r WHERE r.quantity_decision_id = own.quantity_decision_id AND r.target_kind = 'position')
            > (SELECT CAST(d.quantity AS REAL) FROM order_quantity_decisions d WHERE d.id = own.quantity_decision_id) + 0.0005)
        OR EXISTS (SELECT 1 FROM billing_measurement_shares mine WHERE mine.billing_line_id = own.id AND
            (SELECT COALESCE(SUM(CAST(s.quantity AS REAL)), 0) FROM billing_measurement_shares s
                JOIN billing_lines l ON l.id = s.billing_line_id JOIN billings b ON b.id = l.billing_id
                WHERE s.measurement_id = mine.measurement_id AND s.source_type = mine.source_type AND s.source_id = mine.source_id
                    AND s.node_id = mine.node_id AND (b.status IN ('prepared', 'booked') OR b.id = NEW.id))
            + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
                FROM billing_position_allocations a WHERE a.measurement_id = mine.measurement_id AND a.target_source_type = mine.source_type
                    AND a.target_source_id = mine.source_id AND a.target_node_id = mine.node_id)
            - (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(s.quantity AS REAL) ELSE -CAST(s.quantity AS REAL) END), 0)
                FROM billing_measurement_shares s JOIN billing_releases r ON r.id = s.release_id
                WHERE s.measurement_id = mine.measurement_id AND s.source_type = mine.source_type AND s.source_id = mine.source_id AND s.node_id = mine.node_id)
            > (SELECT COALESCE(SUM(CAST(i.quantity AS REAL)), 0) FROM measurement_items i JOIN measurements m ON m.id = i.measurement_id
                WHERE m.status = 'completed' AND (m.id = mine.measurement_id OR m.correction_of_id = mine.measurement_id)
                    AND i.source_type = mine.source_type AND i.source_id = mine.source_id AND i.node_id = mine.node_id) + 0.0005)))
BEGIN SELECT RAISE(ABORT, 'calight_position_overbilled'); END;

CREATE TRIGGER billing_measurement_shares_release_limit BEFORE INSERT ON billing_measurement_shares
WHEN NEW.release_id IS NOT NULL AND EXISTS (SELECT 1 FROM billing_releases nr WHERE nr.id = NEW.release_id AND (
    (nr.direction = 'release' AND CAST(NEW.quantity AS REAL)
        + (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(s.quantity AS REAL) ELSE -CAST(s.quantity AS REAL) END), 0)
            FROM billing_measurement_shares s JOIN billing_releases r ON r.id = s.release_id
            WHERE r.source_billing_id = nr.source_billing_id AND s.measurement_id = NEW.measurement_id
                AND s.source_type = NEW.source_type AND s.source_id = NEW.source_id AND s.node_id = NEW.node_id)
        > (SELECT COALESCE(SUM(CAST(s.quantity AS REAL)), 0) FROM billing_measurement_shares s JOIN billing_lines l ON l.id = s.billing_line_id
            WHERE l.billing_id = nr.source_billing_id AND s.measurement_id = NEW.measurement_id
                AND s.source_type = NEW.source_type AND s.source_id = NEW.source_id AND s.node_id = NEW.node_id)
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_position_allocations a WHERE a.billing_id = nr.source_billing_id AND a.measurement_id = NEW.measurement_id
                AND a.target_source_type = NEW.source_type AND a.target_source_id = NEW.source_id AND a.target_node_id = NEW.node_id)
        + 0.0005)
    OR (nr.direction = 'rebill' AND CAST(NEW.quantity AS REAL)
        > (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(s.quantity AS REAL) ELSE -CAST(s.quantity AS REAL) END), 0)
            FROM billing_measurement_shares s JOIN billing_releases r ON r.id = s.release_id
            WHERE r.source_billing_id = nr.source_billing_id AND s.measurement_id = NEW.measurement_id
                AND s.source_type = NEW.source_type AND s.source_id = NEW.source_id AND s.node_id = NEW.node_id)
        + 0.0005)))
BEGIN SELECT RAISE(ABORT, 'calight_billing_overcorrected'); END;

CREATE TRIGGER billing_measurement_shares_rebill_capacity BEFORE INSERT ON billing_measurement_shares
WHEN NEW.release_id IS NOT NULL AND EXISTS (SELECT 1 FROM billing_releases nr WHERE nr.id = NEW.release_id AND nr.direction = 'rebill')
    AND CAST(NEW.quantity AS REAL)
        + (SELECT COALESCE(SUM(CAST(s.quantity AS REAL)), 0) FROM billing_measurement_shares s
            JOIN billing_lines l ON l.id = s.billing_line_id JOIN billings b ON b.id = l.billing_id
            WHERE s.measurement_id = NEW.measurement_id AND s.source_type = NEW.source_type AND s.source_id = NEW.source_id AND s.node_id = NEW.node_id
                AND b.status IN ('prepared', 'booked'))
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_position_allocations a WHERE a.measurement_id = NEW.measurement_id
                AND a.target_source_type = NEW.source_type AND a.target_source_id = NEW.source_id AND a.target_node_id = NEW.node_id)
        - (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(s.quantity AS REAL) ELSE -CAST(s.quantity AS REAL) END), 0)
            FROM billing_measurement_shares s JOIN billing_releases r ON r.id = s.release_id
            WHERE s.measurement_id = NEW.measurement_id AND s.source_type = NEW.source_type AND s.source_id = NEW.source_id AND s.node_id = NEW.node_id)
        > (SELECT COALESCE(SUM(CAST(i.quantity AS REAL)), 0) FROM measurement_items i JOIN measurements m ON m.id = i.measurement_id
            WHERE m.status = 'completed' AND (m.id = NEW.measurement_id OR m.correction_of_id = NEW.measurement_id)
                AND i.source_type = NEW.source_type AND i.source_id = NEW.source_id AND i.node_id = NEW.node_id) + 0.0005
BEGIN SELECT RAISE(ABORT, 'calight_position_overbilled'); END;

CREATE TRIGGER billing_releases_position_limit BEFORE INSERT ON billing_releases
WHEN NEW.target_kind = 'position' AND (
    (NEW.direction = 'release' AND CAST(NEW.quantity AS REAL)
        + (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
            FROM billing_releases r WHERE r.source_billing_id = NEW.source_billing_id AND r.target_kind = 'position'
                AND r.target_source_type = NEW.target_source_type AND r.target_source_id = NEW.target_source_id AND r.target_node_id = NEW.target_node_id
                AND r.quantity_decision_id IS NEW.quantity_decision_id)
        > (SELECT COALESCE(SUM(CAST(l.quantity AS REAL)), 0) FROM billing_lines l
            WHERE l.billing_id = NEW.source_billing_id AND l.line_kind = 'position'
                AND (l.effect = 'billed' OR (l.effect = 'not_charged' AND l.quantity_decision_id IS NULL
                    AND EXISTS (SELECT 1 FROM billings s WHERE s.id = NEW.source_billing_id AND s.kind = 'write_off')))
                AND l.target_source_type = NEW.target_source_type AND l.target_source_id = NEW.target_source_id AND l.target_node_id = NEW.target_node_id
                AND l.quantity_decision_id IS NEW.quantity_decision_id)
        + (SELECT COALESCE(SUM(CASE a.direction WHEN 'allocate' THEN CAST(a.quantity AS REAL) ELSE -CAST(a.quantity AS REAL) END), 0)
            FROM billing_position_allocations a WHERE a.billing_id = NEW.source_billing_id
                AND a.target_source_type = NEW.target_source_type AND a.target_source_id = NEW.target_source_id AND a.target_node_id = NEW.target_node_id
                AND a.quantity_decision_id IS NEW.quantity_decision_id)
        + 0.0005)
    OR (NEW.direction = 'rebill' AND CAST(NEW.quantity AS REAL)
        > (SELECT COALESCE(SUM(CASE r.direction WHEN 'release' THEN CAST(r.quantity AS REAL) ELSE -CAST(r.quantity AS REAL) END), 0)
            FROM billing_releases r WHERE r.source_billing_id = NEW.source_billing_id AND r.target_kind = 'position'
                AND r.target_source_type = NEW.target_source_type AND r.target_source_id = NEW.target_source_id AND r.target_node_id = NEW.target_node_id
                AND r.quantity_decision_id IS NEW.quantity_decision_id)
        + 0.0005))
BEGIN SELECT RAISE(ABORT, 'calight_billing_overcorrected'); END;

CREATE TRIGGER billing_lines_progress_deduction_target BEFORE INSERT ON billing_lines
WHEN NEW.line_kind = 'progress_deduction' AND NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (
    CAST(ROUND(CAST(NEW.line_total AS REAL) * 100) AS INTEGER) >= 0
    OR NOT EXISTS (
        SELECT 1 FROM billing_lines p
        JOIN billings pb ON pb.id = p.billing_id
        JOIN billings fb ON fb.id = NEW.billing_id
        WHERE p.id = NEW.related_line_id AND p.line_kind = 'progress_amount' AND pb.kind = 'progress' AND pb.status = 'booked'
            AND pb.order_id IS NOT NULL AND pb.order_id = fb.order_id AND fb.kind = 'final'))
BEGIN SELECT RAISE(ABORT, 'calight_billing_invalid'); END;

CREATE TRIGGER billings_progress_deduction_limit BEFORE UPDATE OF status ON billings
WHEN NEW.status IN ('prepared', 'booked') AND NEW.status IS NOT OLD.status AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND EXISTS (
        SELECT 1 FROM billing_lines d
        JOIN billing_lines p ON p.id = d.related_line_id
        JOIN billings pb ON pb.id = p.billing_id
        WHERE d.billing_id = NEW.id AND d.line_kind = 'progress_deduction' AND (
            pb.status <> 'booked'
            OR (SELECT COALESCE(SUM(-CAST(ROUND(CAST(x.line_total AS REAL) * 100) AS INTEGER)), 0)
                FROM billing_lines x JOIN billings xb ON xb.id = x.billing_id
                WHERE x.related_line_id = p.id AND x.line_kind = 'progress_deduction'
                    AND (xb.id = NEW.id OR (xb.status IN ('prepared', 'booked') AND NOT EXISTS (SELECT 1 FROM billings c WHERE c.related_billing_id = xb.id AND c.kind = 'cancellation' AND c.status = 'booked' AND (
                    CAST(ROUND(CAST(c.external_net_total AS REAL) * 100) AS INTEGER) - (WITH RECURSIVE chain_c(id, depth) AS (
                SELECT k.id, 1 FROM billings k WHERE k.related_billing_id = c.id AND k.kind IN ('credit', 'cancellation') AND k.status = 'booked'
                UNION ALL
                SELECT k.id, chain_c.depth + 1 FROM billings k JOIN chain_c ON k.related_billing_id = chain_c.id
                WHERE k.kind = 'cancellation' AND k.status = 'booked' AND chain_c.depth < 20)
            SELECT COALESCE(SUM(CASE WHEN chain_c.depth % 2 = 1 THEN 1 ELSE -1 END * CAST(ROUND(CAST(k.external_net_total AS REAL) * 100) AS INTEGER)), 0)
            FROM chain_c JOIN billings k ON k.id = chain_c.id) > 0
                    OR (CAST(ROUND(CAST(c.external_net_total AS REAL) * 100) AS INTEGER) = 0 AND CAST(ROUND(CAST(xb.external_net_total AS REAL) * 100) AS INTEGER) = 0
                        AND NOT EXISTS (SELECT 1 FROM billings cc WHERE cc.related_billing_id = c.id AND cc.kind = 'cancellation' AND cc.status = 'booked')))))))
            > MAX(CAST(ROUND(CAST(pb.external_net_total AS REAL) * 100) AS INTEGER) - (WITH RECURSIVE chain_p(id, depth) AS (
                SELECT k.id, 1 FROM billings k WHERE k.related_billing_id = pb.id AND k.kind IN ('credit', 'cancellation') AND k.status = 'booked'
                UNION ALL
                SELECT k.id, chain_p.depth + 1 FROM billings k JOIN chain_p ON k.related_billing_id = chain_p.id
                WHERE k.kind = 'cancellation' AND k.status = 'booked' AND chain_p.depth < 20)
            SELECT COALESCE(SUM(CASE WHEN chain_p.depth % 2 = 1 THEN 1 ELSE -1 END * CAST(ROUND(CAST(k.external_net_total AS REAL) * 100) AS INTEGER)), 0)
            FROM chain_p JOIN billings k ON k.id = chain_p.id), 0)))
BEGIN SELECT RAISE(ABORT, 'calight_billing_overcorrected'); END;

CREATE TRIGGER billings_statement_snapshot_once BEFORE UPDATE OF statement_snapshot ON billings
WHEN OLD.statement_snapshot IS NOT NULL AND NEW.statement_snapshot IS NOT OLD.statement_snapshot
    AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billing_invoices_no_update BEFORE UPDATE ON billing_invoices
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billing_invoices_no_delete BEFORE DELETE ON billing_invoices
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER billing_invoices_insert BEFORE INSERT ON billing_invoices
WHEN NOT EXISTS (SELECT 1 FROM billings b WHERE b.id = NEW.billing_id AND b.status = 'booked'
    AND b.external_number = NEW.invoice_number AND b.external_issuer = '')
BEGIN SELECT RAISE(ABORT, 'calight_billing_invalid'); END;

CREATE TRIGGER billings_own_invoice_frozen BEFORE UPDATE ON billings
WHEN EXISTS (SELECT 1 FROM billing_invoices i WHERE i.billing_id = OLD.id) AND NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (
    NEW.external_number IS NOT OLD.external_number OR NEW.external_number_key IS NOT OLD.external_number_key
    OR NEW.external_date IS NOT OLD.external_date OR NEW.external_net_total IS NOT OLD.external_net_total
    OR NEW.external_gross_total IS NOT OLD.external_gross_total OR NEW.external_issuer IS NOT OLD.external_issuer
    OR NEW.external_system IS NOT OLD.external_system)
BEGIN SELECT RAISE(ABORT, 'calight_billing_immutable'); END;

CREATE TRIGGER generated_documents_no_update BEFORE UPDATE ON generated_documents
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_archive_immutable'); END;

CREATE TRIGGER generated_documents_no_delete BEFORE DELETE ON generated_documents
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_archive_immutable'); END;

CREATE TRIGGER purchase_order_documents_no_update BEFORE UPDATE OF purchase_order_id, kind, revision, size_bytes, sha256, storage_path ON purchase_order_documents
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_archive_immutable'); END;

CREATE TRIGGER purchase_order_documents_own_no_delete BEFORE DELETE ON purchase_order_documents
WHEN OLD.kind = 'own_order' AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_archive_immutable'); END;

CREATE TRIGGER work_reports_integrity_immutable BEFORE UPDATE OF submitted_sha256, confirmation_evidence_path, confirmation_evidence_sha256 ON work_reports
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard) AND (
    (OLD.submitted_sha256 IS NOT NULL AND NEW.submitted_sha256 IS NOT OLD.submitted_sha256)
    OR (OLD.confirmation_evidence_path IS NOT NULL AND NEW.confirmation_evidence_path IS NOT OLD.confirmation_evidence_path)
    OR (OLD.confirmation_evidence_sha256 IS NOT NULL AND NEW.confirmation_evidence_sha256 IS NOT OLD.confirmation_evidence_sha256))
BEGIN SELECT RAISE(ABORT, 'calight_archive_immutable'); END;

CREATE TRIGGER work_reports_submitted_no_delete BEFORE DELETE ON work_reports
WHEN OLD.status <> 'draft' AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_archive_immutable'); END;

CREATE TRIGGER measurements_completed_no_delete BEFORE DELETE ON measurements
WHEN OLD.status <> 'draft' AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_archive_immutable'); END;

CREATE TRIGGER offers_change_order_billing_closed_insert BEFORE INSERT ON offers
WHEN NEW.document_type = 'change_order' AND NEW.order_id IS NOT NULL
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

CREATE TRIGGER offers_change_order_billing_closed_status BEFORE UPDATE OF status ON offers
WHEN NEW.document_type = 'change_order' AND NEW.order_id IS NOT NULL
    AND NEW.status IN ('submitted', 'commissioned') AND NEW.status IS NOT OLD.status
    AND EXISTS (SELECT 1 FROM orders o WHERE o.id = NEW.order_id AND o.billing_closed_at IS NOT NULL)
BEGIN SELECT RAISE(ABORT, 'calight_order_billing_closed'); END;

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

CREATE TRIGGER offers_submitted_pdf_immutable BEFORE UPDATE OF submitted_pdf_relative_path, submitted_pdf_sha256 ON offers
WHEN OLD.submitted_pdf_sha256 IS NOT NULL AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND (NEW.submitted_pdf_sha256 IS NOT OLD.submitted_pdf_sha256 OR NEW.submitted_pdf_relative_path IS NOT OLD.submitted_pdf_relative_path)
BEGIN SELECT RAISE(ABORT, 'calight_archive_immutable'); END;

CREATE TRIGGER offers_submitted_no_delete BEFORE DELETE ON offers
WHEN OLD.submitted_pdf_sha256 IS NOT NULL AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_archive_immutable'); END;

CREATE TRIGGER order_quantity_decisions_insert BEFORE INSERT ON order_quantity_decisions
WHEN (NEW.supersedes_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM order_quantity_decisions d WHERE d.id = NEW.supersedes_id
        AND d.order_id = NEW.order_id AND d.kind = NEW.kind AND d.target_source_type = NEW.target_source_type
        AND d.target_source_id = NEW.target_source_id AND d.target_node_id = NEW.target_node_id))
    OR (NEW.after_measurement_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM measurements m WHERE m.id = NEW.after_measurement_id
        AND m.order_id = NEW.order_id AND m.status = 'completed'))
    OR (NEW.measurement_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM measurements m WHERE m.id = NEW.measurement_id AND m.order_id = NEW.order_id))
    OR (NEW.change_order_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM offers o WHERE o.id = NEW.change_order_id
        AND o.order_id = NEW.order_id AND o.document_type = 'change_order'))
    OR (NEW.addendum_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM order_addenda a WHERE a.id = NEW.addendum_id AND a.order_id = NEW.order_id))
    OR (NEW.write_off_billing_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM billings b WHERE b.id = NEW.write_off_billing_id
        AND b.order_id = NEW.order_id AND b.kind = 'write_off' AND b.status = 'booked' AND b.related_billing_id IS NULL))
BEGIN SELECT RAISE(ABORT, 'calight_quantity_decision_invalid'); END;

CREATE TRIGGER offers_discard_transition BEFORE UPDATE OF status ON offers
WHEN NEW.status IS NOT OLD.status AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND ((NEW.status = 'discarded' AND OLD.status <> 'draft') OR (OLD.status = 'discarded' AND NEW.status <> 'draft'))
BEGIN SELECT RAISE(ABORT, 'calight_offer_status_invalid'); END;

CREATE TRIGGER offers_discarded_readonly
BEFORE UPDATE OF draft_etag, draft_version, offer_number, snapshot_etag, snapshot_relative_path, submitted_at, document_date ON offers
WHEN OLD.status = 'discarded' AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN SELECT RAISE(ABORT, 'calight_offer_discarded'); END;

CREATE TRIGGER offers_order_status_guard BEFORE UPDATE OF status ON offers
WHEN NEW.status IS NOT OLD.status AND NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND ((NEW.status = 'rejected' AND EXISTS (SELECT 1 FROM orders o JOIN offers r ON r.id = o.source_offer_id
            WHERE COALESCE(r.revision_root_id, r.id) = COALESCE(NEW.revision_root_id, NEW.id)))
        OR (OLD.status = 'commissioned' AND EXISTS (SELECT 1 FROM orders o WHERE o.source_offer_id = NEW.id)))
BEGIN SELECT RAISE(ABORT, 'calight_offer_has_order'); END;

CREATE TRIGGER orders_number_retired BEFORE INSERT ON orders
WHEN EXISTS (SELECT 1 FROM order_deletions d WHERE d.order_number = NEW.order_number COLLATE NOCASE)
BEGIN SELECT RAISE(ABORT, 'calight_order_number_retired'); END;

CREATE TRIGGER objects_model_insert
BEFORE INSERT ON objects
WHEN NEW.customer_id IS NOT NULL OR NEW.contact_id IS NOT NULL OR NEW.customer_name <> ''
    OR NEW.status NOT IN ('active', 'archived')
BEGIN
    SELECT RAISE(ABORT, 'calight_object_model');
END;

CREATE TRIGGER objects_model_update
BEFORE UPDATE OF customer_id, contact_id, customer_name, status ON objects
WHEN NEW.customer_id IS NOT NULL OR NEW.contact_id IS NOT NULL OR NEW.customer_name <> ''
    OR NEW.status NOT IN ('active', 'archived')
BEGIN
    SELECT RAISE(ABORT, 'calight_object_model');
END;

CREATE TRIGGER object_legacy_customers_immutable
BEFORE UPDATE ON object_legacy_customers
BEGIN
    SELECT RAISE(ABORT, 'calight_object_legacy_immutable');
END;

CREATE TRIGGER object_legacy_customers_no_delete
BEFORE DELETE ON object_legacy_customers
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
BEGIN
    SELECT RAISE(ABORT, 'calight_object_legacy_immutable');
END;

CREATE TRIGGER contacts_keep_linked BEFORE DELETE ON contacts
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND EXISTS (SELECT 1 FROM attachment_links WHERE target_type = 'contact' AND target_id = OLD.id)
BEGIN SELECT RAISE(ABORT, 'calight_contact_referenced'); END;
