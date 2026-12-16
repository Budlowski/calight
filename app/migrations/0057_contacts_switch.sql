-- Phase 4.1: Umschaltung auf das Kontaktmodell (docs/CONTACTS_CONCEPT.md, Abschnitt 10.5).
--
-- Läuft wie jede Migration in genau einer Transaktion. Vorbedingung: Entweder ist der Altbestand
-- leer (Neuinstallation) oder der letzte Lauf von `php bin/console contacts:migrate` hat die
-- Integritätsprüfung bestanden und die Altdaten haben sich seitdem nicht verändert
-- (Fingerabdruck). Andernfalls bricht die Migration ab und ändert nichts. Die Meldung
-- „calight_contacts_not_verified“ erkennt der Konsolenbefehl `migrate` und zeigt die Folgebefehle.
--
-- WICHTIG: Der Fingerabdruck-Ausdruck muss exakt ContactMigrationService::LEGACY_FINGERPRINT_SQL
-- entsprechen (Test ContactMigrationTest::testSwitchFingerprintMatchesService).

CREATE TEMP TABLE contact_switch_checks (
    check_name TEXT NOT NULL,
    ok INTEGER NOT NULL
);

CREATE TEMP TRIGGER contact_switch_precondition BEFORE INSERT ON contact_switch_checks
WHEN NEW.check_name = 'precondition' AND NEW.ok <> 1
BEGIN SELECT RAISE(ABORT, 'calight_contacts_not_verified: Kontaktübernahme fehlt oder ist nicht geprüft. Bitte „php bin/console contacts:migrate“ ausführen.'); END;

CREATE TEMP TRIGGER contact_switch_result BEFORE INSERT ON contact_switch_checks
WHEN NEW.check_name = 'result' AND NEW.ok <> 1
BEGIN SELECT RAISE(ABORT, 'calight_contacts_switch_inconsistent: Die Umschaltung auf das Kontaktmodell ist unvollständig und wurde vollständig zurückgerollt.'); END;

-- 1. Vorbedingung
INSERT INTO contact_switch_checks (check_name, ok)
SELECT 'precondition', CASE
    WHEN (SELECT COUNT(*) FROM customers) + (SELECT COUNT(*) FROM suppliers)
        + (SELECT COUNT(*) FROM customer_contacts) + (SELECT COUNT(*) FROM customer_addresses) = 0
        AND (SELECT COUNT(*) FROM contact_migration_map) = 0
        THEN 1
    WHEN EXISTS (
        SELECT 1 FROM contact_migration_runs r
        WHERE r.run_no = (SELECT MAX(run_no) FROM contact_migration_runs WHERE stage IN ('copy', 'verify', 'discard'))
          AND r.stage = 'verify' AND r.status = 'succeeded'
          AND r.legacy_fingerprint = (
            (SELECT COUNT(*) || ':' || COALESCE(MAX(updated_at), '') || ':' || COALESCE(SUM(length(CAST(
                id || customer_type || company_name || first_name || last_name || street || house_number || postal_code || city
                || country || email || phone || website || active AS BLOB))), 0) FROM customers)
            || '|' || (SELECT COUNT(*) || ':' || COALESCE(MAX(updated_at), '') || ':' || COALESCE(SUM(length(CAST(
                id || customer_id || salutation || first_name || last_name || function || email || phone || mobile || sort_order AS BLOB))), 0)
                FROM customer_contacts)
            || '|' || (SELECT COUNT(*) || ':' || COALESCE(MAX(updated_at), '') || ':' || COALESCE(SUM(length(CAST(
                id || customer_id || address_type || label || street || house_number || postal_code || city || country || sort_order AS BLOB))), 0)
                FROM customer_addresses)
            || '|' || (SELECT COUNT(*) || ':' || COALESCE(MAX(updated_at), '') || ':' || COALESCE(SUM(length(CAST(
                id || name || contact || street || house_number || postal_code || city || country || active AS BLOB))), 0) FROM suppliers)
            || '|' || (SELECT COUNT(*) FROM attachment_links WHERE target_type = 'contact')
          )
    ) THEN 1
    ELSE 0
END;

-- 2. Rollen mit ihrem Kontakt verbinden
UPDATE customers SET contact_id = (
    SELECT m.contact_id FROM contact_migration_map m WHERE m.source_table = 'customers' AND m.source_id = customers.id
) WHERE contact_id IS NULL;

UPDATE suppliers SET contact_id = (
    SELECT m.contact_id FROM contact_migration_map m WHERE m.source_table = 'suppliers' AND m.source_id = suppliers.id
) WHERE contact_id IS NULL;

-- Bisheriger Lieferanten-Freitext wird Bestell-Empfängerzusatz (E9) und weiter gedruckt.
UPDATE suppliers SET order_recipient = contact WHERE order_recipient = '' AND contact <> '';

-- 3. Dokumentverknüpfungen zu Ansprechpartnern auf die neuen Personenkontakte umschreiben.
-- Verknüpfungen auf bereits früher gelöschte Ansprechpartner (ohne Zuordnung) bleiben unverändert.
UPDATE attachment_links SET target_id = (
    SELECT m.contact_id FROM contact_migration_map m WHERE m.source_table = 'customer_contacts' AND m.source_id = attachment_links.target_id
) WHERE target_type = 'contact' AND EXISTS (
    SELECT 1 FROM contact_migration_map m WHERE m.source_table = 'customer_contacts' AND m.source_id = attachment_links.target_id
);

-- 4. Abschlussprüfung in derselben Transaktion
INSERT INTO contact_switch_checks (check_name, ok)
SELECT 'result', CASE WHEN
    NOT EXISTS (SELECT 1 FROM customers WHERE contact_id IS NULL)
    AND NOT EXISTS (SELECT 1 FROM suppliers WHERE contact_id IS NULL)
    AND NOT EXISTS (SELECT 1 FROM attachment_links l JOIN customer_contacts cc ON cc.id = l.target_id WHERE l.target_type = 'contact')
    AND NOT EXISTS (SELECT 1 FROM suppliers WHERE contact <> '' AND order_recipient <> contact)
    AND (SELECT COUNT(*) FROM contact_relations r JOIN contact_migration_map m ON m.relation_id = r.id) = (SELECT COUNT(*) FROM customer_contacts)
THEN 1 ELSE 0 END;

-- 5. Neue Integritätsregeln
-- Jede Rolle verweist ab jetzt auf einen Kontakt.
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

-- Kontaktdaten der Rollentabellen sind eingefrorener Altbestand (Nachweis); maßgeblich ist der Kontakt.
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

-- Neue Rollen tragen keine Kontaktdaten mehr in den Altspalten (nur Pflichtwerte des Schemas).
CREATE TRIGGER customers_legacy_empty_insert BEFORE INSERT ON customers
WHEN NEW.company_name <> '' OR NEW.first_name <> '' OR NEW.last_name <> '' OR NEW.street <> '' OR NEW.house_number <> ''
    OR NEW.postal_code <> '' OR NEW.city <> '' OR NEW.email <> '' OR NEW.phone <> '' OR NEW.website <> ''
BEGIN SELECT RAISE(ABORT, 'calight_legacy_contact_data_frozen'); END;

CREATE TRIGGER suppliers_legacy_empty_insert BEFORE INSERT ON suppliers
WHEN NEW.name <> '' OR NEW.contact <> '' OR NEW.street <> '' OR NEW.house_number <> '' OR NEW.postal_code <> ''
    OR NEW.city <> '' OR NEW.country <> ''
BEGIN SELECT RAISE(ABORT, 'calight_legacy_contact_data_frozen'); END;

-- Bisherige Ansprechpartner und Zusatzadressen bleiben unverändert als Nachweis erhalten.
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

-- 6. Laufprotokoll: Ab hier gibt die Startsperre die Anwendung frei.
INSERT INTO contact_migration_runs (id, stage, status, started_at, finished_at, counts_json, actor)
SELECT
    lower(hex(randomblob(4))) || '-' || lower(hex(randomblob(2))) || '-4' || substr(lower(hex(randomblob(2))), 2) || '-'
        || substr('89ab', 1 + (abs(random()) % 4), 1) || substr(lower(hex(randomblob(2))), 2) || '-' || lower(hex(randomblob(6))),
    'switch', 'succeeded', strftime('%Y-%m-%dT%H:%M:%SZ', 'now'), strftime('%Y-%m-%dT%H:%M:%SZ', 'now'),
    json_object(
        'customers', (SELECT COUNT(*) FROM customers),
        'suppliers', (SELECT COUNT(*) FROM suppliers),
        'relations', (SELECT COUNT(*) FROM contact_relations),
        'contactLinks', (SELECT COUNT(*) FROM attachment_links WHERE target_type = 'contact')
    ),
    'migration';

DROP TRIGGER temp.contact_switch_precondition;
DROP TRIGGER temp.contact_switch_result;
DROP TABLE temp.contact_switch_checks;
