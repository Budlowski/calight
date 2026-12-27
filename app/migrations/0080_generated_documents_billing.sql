-- Phase 5.7.2: Leistungsaufstellung (Anlage zur externen Rechnung) im bestehenden Dokumentarchiv.
--
-- Archivierte Leistungsaufstellungen werden wie Aufmaß- und Rapport-PDFs in generated_documents abgelegt
-- (document_type = 'billing', entity_id = Abrechnung). Die Prüfbedingung der Dokumentart lässt sich in
-- SQLite nicht ändern; die Tabelle wird deshalb mit identischen Spalten, Schlüsseln und Index neu aufgebaut
-- und vollständig kopiert. Keine andere Tabelle verweist auf generated_documents; IDs, Dateipfade,
-- Prüfsummen und Zeitpunkte bleiben unverändert. Sonst keine Schemaänderung.
CREATE TABLE generated_documents_0080 (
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

INSERT INTO generated_documents_0080 (id, document_type, entity_id, source_sha256, file_name, storage_path, sha256, size_bytes, created_by_user_id, created_at)
SELECT id, document_type, entity_id, source_sha256, file_name, storage_path, sha256, size_bytes, created_by_user_id, created_at FROM generated_documents;

DROP INDEX idx_generated_documents_entity;
DROP TABLE generated_documents;
ALTER TABLE generated_documents_0080 RENAME TO generated_documents;
CREATE INDEX idx_generated_documents_entity ON generated_documents(document_type, entity_id, created_at DESC);
