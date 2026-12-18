-- Atomare Änderungserkennung für Objekte (docs/CONTACTS_CONCEPT.md, Abschnitt 30).
--
-- Bisher verglich das Speichern den sekundengenauen Zeitstempel updated_at; zwei Änderungen in
-- derselben Sekunde blieben unerkannt. Die Versionsnummer wird bei jedem Speichern im selben
-- UPDATE geprüft und erhöht (WHERE id = ? AND version = ?).
--
-- Rein additiv: bestehende Objekte erhalten Version 1, sonst bleibt alles unverändert.

ALTER TABLE projects ADD COLUMN version INTEGER NOT NULL DEFAULT 1;
