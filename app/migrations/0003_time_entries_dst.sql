-- calight:foreign-keys-off
--
-- 0003_time_entries_dst: Zeitblöcke mit Uhrzeiten zählen die tatsächlich verstrichene Zeit in der Zeitzone
-- der Installation (Europe/Berlin), auch in der Nacht der Zeitumstellung (OPS-014, docs/migrations.md Abschnitt 9).
-- Die bisherige Tabellenprüfung verlangte Netto + Pause = Wanduhrdauer; sie lässt jetzt zusätzlich genau
-- ±60 Minuten zu. Neuaufbau der Tabelle, weil SQLite CHECK-Bedingungen nicht ändern kann.
--
-- Keine Datenänderung: alle Zeilen, IDs, Werte, Fremdschlüssel, Indizes und Sperr-Trigger bleiben
-- unverändert; bestehende Buchungen werden nicht neu berechnet. Abschluss foreign_key_check.

CREATE TEMP TABLE calight_0003_guard (
    copied INTEGER CONSTRAINT calight_0003_copy_incomplete CHECK (copied = 1)
);

CREATE TABLE time_entries_0003 (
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
    -- Mit Uhrzeiten entspricht Netto + Pause der verstrichenen Zeit: Wanduhrdauer Ende − Beginn, in der Nacht einer
    -- Zeitumstellung genau eine Stunde mehr oder weniger (OPS-014; die exakte Prüfung in Ortszeit macht die Anwendung).
    CHECK (start_time IS NULL OR net_minutes + break_minutes -
        (((CAST(substr(end_time, 1, 2) AS INTEGER) * 60 + CAST(substr(end_time, 4, 2) AS INTEGER)) + ends_next_day * 1440)
        - (CAST(substr(start_time, 1, 2) AS INTEGER) * 60 + CAST(substr(start_time, 4, 2) AS INTEGER))) IN (-60, 0, 60))
);

INSERT INTO time_entries_0003 (id, employee_id, work_date, source_kind, daily_report_entry_id, work_report_labor_id, start_time, end_time, ends_next_day, break_minutes, net_minutes, travel_minutes, assignment_kind, activity, order_id, notes, hourly_cost_rate_snapshot, version, created_by_user_id, created_at, updated_by_user_id, updated_at, cost_center_id, work_location)
SELECT id, employee_id, work_date, source_kind, daily_report_entry_id, work_report_labor_id, start_time, end_time, ends_next_day, break_minutes, net_minutes, travel_minutes, assignment_kind, activity, order_id, notes, hourly_cost_rate_snapshot, version, created_by_user_id, created_at, updated_by_user_id, updated_at, cost_center_id, work_location FROM time_entries;

INSERT INTO calight_0003_guard (copied) SELECT (SELECT COUNT(*) FROM time_entries_0003) = (SELECT COUNT(*) FROM time_entries);

-- Trigger anderer Tabellen, die auf time_entries verweisen, vor dem Umbenennen entfernen und danach unverändert neu anlegen.
DROP TRIGGER daily_report_entries_lock_delete;
DROP TRIGGER daily_report_entries_lock_insert;
DROP TRIGGER daily_report_entries_lock_update;

DROP TABLE time_entries;
ALTER TABLE time_entries_0003 RENAME TO time_entries;

CREATE INDEX idx_time_entries_cost_center ON time_entries(cost_center_id, work_date);

CREATE INDEX idx_time_entries_employee_date ON time_entries(employee_id, work_date);

CREATE INDEX idx_time_entries_order ON time_entries(order_id, work_date);

CREATE TRIGGER time_entries_lock_delete BEFORE DELETE ON time_entries
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND EXISTS (SELECT 1 FROM time_day_locks l WHERE l.status <> 'reopened' AND l.employee_id = OLD.employee_id
    AND (l.work_date = OLD.work_date OR (OLD.ends_next_day = 1 AND l.work_date = date(OLD.work_date, '+1 day'))))
BEGIN SELECT RAISE(ABORT, 'calight_time_locked'); END;

CREATE TRIGGER time_entries_lock_insert BEFORE INSERT ON time_entries
WHEN EXISTS (SELECT 1 FROM time_day_locks l WHERE l.status <> 'reopened' AND l.employee_id = NEW.employee_id
    AND (l.work_date = NEW.work_date OR (NEW.ends_next_day = 1 AND l.work_date = date(NEW.work_date, '+1 day'))))
BEGIN SELECT RAISE(ABORT, 'calight_time_locked'); END;

CREATE TRIGGER time_entries_lock_update BEFORE UPDATE ON time_entries
WHEN EXISTS (SELECT 1 FROM time_day_locks l WHERE l.status <> 'reopened' AND (
    (l.employee_id = OLD.employee_id AND (l.work_date = OLD.work_date OR (OLD.ends_next_day = 1 AND l.work_date = date(OLD.work_date, '+1 day'))))
    OR (l.employee_id = NEW.employee_id AND (l.work_date = NEW.work_date OR (NEW.ends_next_day = 1 AND l.work_date = date(NEW.work_date, '+1 day'))))))
BEGIN SELECT RAISE(ABORT, 'calight_time_locked'); END;

CREATE TRIGGER daily_report_entries_lock_delete BEFORE DELETE ON daily_report_time_entries
WHEN NOT EXISTS (SELECT 1 FROM system_purge_guard)
    AND (SELECT status FROM daily_reports WHERE id = OLD.report_id) IN ('submitted', 'approved', 'cancelled')
BEGIN SELECT RAISE(ABORT, 'calight_report_locked'); END;

CREATE TRIGGER daily_report_entries_lock_insert BEFORE INSERT ON daily_report_time_entries
WHEN (SELECT status FROM daily_reports WHERE id = NEW.report_id) IN ('submitted', 'approved', 'cancelled')
BEGIN SELECT RAISE(ABORT, 'calight_report_locked'); END;

CREATE TRIGGER daily_report_entries_lock_update BEFORE UPDATE ON daily_report_time_entries
WHEN (SELECT status FROM daily_reports WHERE id = OLD.report_id) IN ('submitted', 'approved', 'cancelled')
BEGIN SELECT RAISE(ABORT, 'calight_report_locked'); END;

DROP TABLE temp.calight_0003_guard;
