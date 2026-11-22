-- Administrativ geänderte Nummernkreiskonfigurationen nachvollziehbar protokollieren.
-- Automatische Nummernvergaben gehören weiterhin ausschließlich nach assigned_numbers.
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

CREATE INDEX idx_number_range_history_range
    ON number_range_history(number_range_id, changed_at DESC);
