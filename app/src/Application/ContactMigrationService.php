<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Contact\ContactValidationException;
use App\Domain\Contact\VCardDocument;
use App\Support\Clock;
use App\Support\Uuid;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Übernahme der bisherigen Kunden, Ansprechpartner und Lieferanten in das Kontaktmodell
 * (docs/CONTACTS_CONCEPT.md, Abschnitte 10.3–10.7). Aufgerufen ausschließlich über
 * `php bin/console contacts:migrate` (Entscheidung E6), nie über HTTP.
 *
 * - Stufe 2 (copy): je Quelltabelle in fester Reihenfolge (customers → suppliers →
 *   customer_contacts) und in Blöcken; je Block eine Transaktion. Bereits übernommene Zeilen mit
 *   unveränderter Prüfsumme werden übersprungen, geänderte neu erzeugt (gleiche Kontakt-ID).
 *   Die Übernahme schreibt nur neue Tabellen; Alttabellen und Geschäftsdaten bleiben unverändert.
 * - Stufe 3 (verify): Prüfungen P1–P11. Nur ein bestandener Prüflauf mit unverändertem
 *   Altbestand (Fingerabdruck) erlaubt die Umschaltung durch Migration 0057.
 * - discard: verwirft alle übernommenen Kontakte, solange nicht umgeschaltet wurde.
 */
final class ContactMigrationService
{
    public const BLOCK_SIZE = 200;

    /**
     * Fingerabdruck der Altdaten. Muss exakt dem Ausdruck in Migration 0057 entsprechen.
     */
    public const LEGACY_FINGERPRINT_SQL = "SELECT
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
            || '|' || (SELECT COUNT(*) FROM attachment_links WHERE target_type = 'contact')";

    /** Geschäftsdaten, die Übernahme und Prüfung nie verändern dürfen (P9). */
    private const BUSINESS_TABLES = [
        'offers' => null, 'orders' => null, 'work_reports' => null, 'daily_reports' => null, 'material_requests' => null,
        'purchase_orders' => null, 'cost_items' => null, 'assigned_numbers' => null, 'number_ranges' => null,
        'number_range_history' => null, 'attachment_links' => "target_type = 'customer'",
        // Die Kontaktübernahme läuft vor Migration 0057 und damit vor 0085: historischer Tabellenname.
        'project_legacy_customers' => null,
    ];

    /** @var (callable(string):void)|null */
    private $output = null;

    public function __construct(private readonly PDO $pdo, private readonly int $blockSize = self::BLOCK_SIZE)
    {
    }

    /** @param callable(string):void $output */
    public function setOutput(callable $output): void
    {
        $this->output = $output;
    }

    /** Ist die Umschaltung (Migration 0057) bereits erfolgt? */
    public static function isSwitched(PDO $pdo): bool
    {
        try {
            return (bool) $pdo->query("SELECT EXISTS(SELECT 1 FROM contact_migration_runs WHERE stage = 'switch' AND status = 'succeeded')")->fetchColumn();
        } catch (Throwable) {
            return false;
        }
    }

    public function legacyFingerprint(): string
    {
        return (string) $this->pdo->query(self::LEGACY_FINGERPRINT_SQL)->fetchColumn();
    }

    /**
     * Stand der Umstellung für `contacts:status` und die geführte Unterbrechung von `migrate`.
     *
     * @return array<string,mixed>
     */
    public function status(): array
    {
        $this->assertSchema();
        $last = $this->pdo->query("SELECT stage, status, started_at, finished_at, report_json FROM contact_migration_runs
            WHERE stage IN ('copy', 'verify', 'discard') ORDER BY run_no DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $counts = [];
        foreach (['customers', 'customer_contacts', 'customer_addresses', 'suppliers'] as $table) {
            $counts[$table] = (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
        }
        $counts['contacts'] = (int) $this->pdo->query('SELECT COUNT(*) FROM contacts')->fetchColumn();
        $counts['mapped'] = (int) $this->pdo->query('SELECT COUNT(*) FROM contact_migration_map')->fetchColumn();
        return [
            'switched' => self::isSwitched($this->pdo),
            'lastRun' => $last === false ? null : $last,
            'counts' => $counts,
            'verifiedAndCurrent' => $this->verifiedAndCurrent(),
        ];
    }

    /**
     * Stufe 2 und 3: Übernahme in Blöcken, anschließend vollständige Prüfung.
     *
     * @return array{copy:array<string,int>,verify:array<string,mixed>}
     */
    public function migrate(string $backupPath, string $backupSha256): array
    {
        $this->assertCanChange();
        if ($backupSha256 === '' || preg_match('/^[0-9a-f]{64}$/', $backupSha256) !== 1) {
            throw new RuntimeException('Ohne Nachweis einer Sicherung (Pfad oder SHA-256-Prüfsumme) findet keine Übernahme statt.');
        }
        $copy = $this->copy($backupPath, $backupSha256);
        return ['copy' => $copy, 'verify' => $this->verify()];
    }

    /**
     * Stufe 2: Übernahme.
     *
     * @return array<string,int>
     */
    public function copy(string $backupPath, string $backupSha256): array
    {
        $this->assertCanChange();
        $this->closeStaleRuns();
        $runId = Uuid::v4();
        $baseline = ['business' => $this->businessHash(), 'numbers' => $this->numbersHash()];
        $this->pdo->prepare("INSERT INTO contact_migration_runs (id, stage, status, started_at, report_json, backup_path, backup_sha256, actor)
            VALUES (:id, 'copy', 'running', :now, :report, :path, :sha, 'console')")->execute([
            'id' => $runId, 'now' => Clock::now(), 'report' => json_encode(['baseline' => $baseline], JSON_THROW_ON_ERROR),
            'path' => $backupPath, 'sha' => $backupSha256,
        ]);
        $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'needsReview' => 0];
        try {
            $bookId = $this->defaultBookId();
            foreach (['customers', 'suppliers', 'customer_contacts'] as $table) {
                $this->say("Übernahme {$table} …");
                $lastRowId = 0;
                while (true) {
                    $rows = $this->sourceBlock($table, $lastRowId);
                    if ($rows === []) {
                        break;
                    }
                    $this->pdo->exec('BEGIN IMMEDIATE');
                    try {
                        foreach ($rows as $row) {
                            $result = $this->copyRow($table, $row, $bookId);
                            $counts[$result[0]]++;
                            $counts['needsReview'] += $result[1] ? 1 : 0;
                        }
                        $this->pdo->commit();
                    } catch (Throwable $exception) {
                        if ($this->pdo->inTransaction()) {
                            $this->pdo->rollBack();
                        }
                        throw $exception;
                    }
                    $lastRowId = (int) end($rows)['_rowid'];
                    $this->say(sprintf('  … bis Zeile %d übernommen', $lastRowId));
                }
            }
            $this->normalizePrimaries();
            $this->finishRun($runId, 'succeeded', $counts, ['baseline' => $baseline]);
        } catch (Throwable $exception) {
            $this->finishRun($runId, 'failed', $counts, ['baseline' => $baseline, 'error' => self::safeMessage($exception)]);
            throw $exception;
        }
        return $counts;
    }

    /**
     * Stufe 3: Integritätsprüfungen P1–P11. Ergebnis (nur Zahlen und IDs) im Laufprotokoll.
     *
     * @return array{passed:bool,failures:array<string,list<string>>,warnings:array<string,list<string>>,counts:array<string,int>}
     */
    public function verify(): array
    {
        $this->assertCanChange();
        $this->closeStaleRuns();
        $runId = Uuid::v4();
        $this->pdo->prepare("INSERT INTO contact_migration_runs (id, stage, status, started_at, actor)
            VALUES (:id, 'verify', 'running', :now, 'console')")->execute(['id' => $runId, 'now' => Clock::now()]);
        // Lesende Prüfung in einer Lesetransaktion: konsistenter Stand über alle Prüfungen.
        $this->pdo->exec('BEGIN');
        try {
            $fingerprint = $this->legacyFingerprint();
            $result = $this->checks();
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->finishRun($runId, 'failed', [], ['error' => self::safeMessage($exception)]);
            throw $exception;
        }
        $this->finishRun($runId, $result['passed'] ? 'succeeded' : 'failed', $result['counts'],
            ['failures' => $result['failures'], 'warnings' => $result['warnings']], $result['passed'] ? $fingerprint : '');
        return $result;
    }

    /**
     * Verwirft alle übernommenen Kontakte, Beziehungen, Zuordnungen und Kontaktereignisse.
     * Nur vor der Umschaltung zulässig; Alt- und Geschäftsdaten bleiben unberührt.
     *
     * @return array<string,int>
     */
    public function discard(): array
    {
        $this->assertCanChange();
        $this->closeStaleRuns();
        $runId = Uuid::v4();
        $this->pdo->prepare("INSERT INTO contact_migration_runs (id, stage, status, started_at, actor)
            VALUES (:id, 'discard', 'running', :now, 'console')")->execute(['id' => $runId, 'now' => Clock::now()]);
        $counts = [];
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $counts['map'] = $this->pdo->exec('DELETE FROM contact_migration_map');
            $counts['events'] = $this->pdo->exec('DELETE FROM contact_events WHERE contact_id IS NOT NULL');
            $counts['relations'] = $this->pdo->exec('DELETE FROM contact_relations');
            $counts['contacts'] = $this->pdo->exec('DELETE FROM contacts');
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->finishRun($runId, 'failed', [], ['error' => self::safeMessage($exception)]);
            throw $exception;
        }
        $this->finishRun($runId, 'succeeded', array_map('intval', $counts), []);
        return array_map('intval', $counts);
    }

    /** Letzter Prüflauf bestanden und Altbestand seitdem unverändert (Vorbedingung von 0057). */
    public function verifiedAndCurrent(): bool
    {
        $row = $this->pdo->query("SELECT stage, status, legacy_fingerprint FROM contact_migration_runs
            WHERE stage IN ('copy', 'verify', 'discard') ORDER BY run_no DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        return is_array($row) && $row['stage'] === 'verify' && $row['status'] === 'succeeded'
            && $row['legacy_fingerprint'] === $this->legacyFingerprint();
    }

    // ---------------------------------------------------------------------
    // Übernahme
    // ---------------------------------------------------------------------

    /**
     * @param array<string,mixed> $row
     * @return array{0:string,1:bool} [created|updated|unchanged, Nacharbeit nötig]
     */
    private function copyRow(string $table, array $row, string $bookId): array
    {
        $sourceSha = $this->sourceSha($table, $row);
        $map = $this->mapping($table, (string) $row['id']);
        if ($map !== null && $map['source_sha256'] === $sourceSha) {
            return ['unchanged', false];
        }
        $contactId = $map !== null ? (string) $map['contact_id'] : Uuid::v4();
        [$card, $status, $needsReview] = $this->buildCard($table, $row, $contactId);
        $now = Clock::now();
        $index = ContactService::row($card);
        if ($map === null) {
            $this->insertContact($contactId, $bookId, $index, $status, $row, $now);
        } else {
            $this->updateContact($contactId, $index, $status, $now);
        }
        $relationId = $table === 'customer_contacts' ? $this->relationFor($row, $contactId, $now) : null;
        $this->pdo->prepare('INSERT INTO contact_migration_map (source_table, source_id, source_sha256, contact_id, relation_id, migrated_at)
            VALUES (:table, :source, :sha, :contact, :relation, :now)
            ON CONFLICT(source_table, source_id) DO UPDATE SET source_sha256 = excluded.source_sha256,
                relation_id = excluded.relation_id, migrated_at = excluded.migrated_at')->execute([
            'table' => $table, 'source' => $row['id'], 'sha' => $sourceSha, 'contact' => $contactId, 'relation' => $relationId, 'now' => $now,
        ]);
        $this->event($contactId, 'migrated', ['source' => $table, 'sourceId' => (string) $row['id'], 'again' => $map !== null], $now);
        if ($needsReview) {
            $this->event($contactId, 'needs_review', ['source' => $table, 'sourceId' => (string) $row['id'], 'reason' => 'missing_name'], $now);
        }
        return [$map === null ? 'created' : 'updated', $needsReview];
    }

    /**
     * vCard nach den Übernahmeregeln (Abschnitt 10.4) mit derselben Abbildung wie das Kundenformular.
     *
     * @param array<string,mixed> $row
     * @return array{0:VCardDocument,1:string,2:bool}
     */
    private function buildCard(string $table, array $row, string $contactId): array
    {
        if ($table === 'customers') {
            $company = $row['customer_type'] === 'company';
            $card = VCardDocument::create($contactId, $company ? VCardDocument::KIND_ORG : VCardDocument::KIND_INDIVIDUAL);
            $name = $company ? self::clean($row['company_name']) : trim(self::clean($row['first_name']) . ' ' . self::clean($row['last_name']));
            $fallback = $name === '' ? (self::clean($row['customer_number'] ?? '') !== '' ? self::clean($row['customer_number']) : 'Unbenannt') : null;
            LegacyContactMapping::applyCustomer($card, $row, $this->legacyAddresses((string) $row['id']), $fallback);
            return [$card, (int) $row['active'] === 1 ? 'active' : 'archived', $fallback !== null];
        }
        if ($table === 'suppliers') {
            $card = VCardDocument::create($contactId, VCardDocument::KIND_ORG);
            $name = self::clean($row['name']);
            $fallback = $name === '' ? (self::clean($row['supplier_number'] ?? '') !== '' ? self::clean($row['supplier_number']) : 'Unbenannt') : null;
            LegacyContactMapping::applySupplier($card, $row, $fallback);
            // Freitext bleibt als Bestell-Empfängerzusatz der Rolle (E9, bei der Umschaltung) und zusätzlich als NOTE.
            $card->setNote((string) $row['contact']);
            return [$card, (int) $row['active'] === 1 ? 'active' : 'archived', $fallback !== null];
        }
        $card = VCardDocument::create($contactId, VCardDocument::KIND_INDIVIDUAL);
        $name = trim(self::clean($row['first_name']) . ' ' . self::clean($row['last_name']));
        $fallback = null;
        if ($name === '') {
            $function = self::clean($row['function']);
            $fallback = $function !== '' ? $function : 'Ansprechpartner von ' . $this->customerNumberOrName((string) $row['customer_id']);
        }
        LegacyContactMapping::applyPerson($card, $row, true, $fallback);
        return [$card, 'active', $fallback !== null];
    }

    /**
     * Beziehung „Ansprechpartner bei/für“ zum Kontakt des Kunden. Den Hauptansprechpartner setzt
     * normalizePrimaries() am Ende jedes Laufs (hängt von allen Ansprechpartnern des Kunden ab).
     */
    private function relationFor(array $row, string $personId, string $now): string
    {
        $target = $this->mapping('customers', (string) $row['customer_id'])
            ?? throw new RuntimeException('Der Kunde eines Ansprechpartners wurde noch nicht übernommen.');
        $targetId = (string) $target['contact_id'];
        $primary = false;
        $existing = $this->pdo->prepare('SELECT id FROM contact_relations WHERE person_contact_id = :person AND target_contact_id = :target');
        $existing->execute(['person' => $personId, 'target' => $targetId]);
        $relationId = $existing->fetchColumn();
        if (is_string($relationId)) {
            $this->pdo->prepare('UPDATE contact_relations SET function = :function, sort_order = :sort, is_primary = :primary, ended_at = NULL,
                updated_at = :now WHERE id = :id')->execute([
                'function' => self::clean($row['function']), 'sort' => (int) $row['sort_order'], 'primary' => $primary ? 1 : 0, 'now' => $now, 'id' => $relationId,
            ]);
            return $relationId;
        }
        $relationId = Uuid::v4();
        $this->pdo->prepare('INSERT INTO contact_relations (id, person_contact_id, target_contact_id, function, department, is_primary, sort_order,
            created_by_user_id, created_at, updated_at) VALUES (:id, :person, :target, :function, \'\', :primary, :sort, NULL, :created, :now)')
            ->execute([
                'id' => $relationId, 'person' => $personId, 'target' => $targetId, 'function' => self::clean($row['function']),
                'primary' => $primary ? 1 : 0, 'sort' => (int) $row['sort_order'], 'created' => (string) $row['created_at'], 'now' => $now,
            ]);
        return $relationId;
    }

    /**
     * Erster Ansprechpartner eines Kunden (bisherige Reihenfolge: Sortierung, Nachname) wird
     * Hauptansprechpartner; genau einer je Kunde mit Ansprechpartnern (P6).
     */
    private function normalizePrimaries(): void
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $this->pdo->exec("UPDATE contact_relations SET is_primary = 0 WHERE is_primary = 1 AND id IN (
                SELECT relation_id FROM contact_migration_map WHERE source_table = 'customer_contacts' AND relation_id IS NOT NULL)");
            $this->pdo->exec("UPDATE contact_relations SET is_primary = 1 WHERE id IN (
                SELECT m.relation_id FROM customer_contacts cc
                JOIN contact_migration_map m ON m.source_table = 'customer_contacts' AND m.source_id = cc.id
                WHERE cc.id = (SELECT c2.id FROM customer_contacts c2 WHERE c2.customer_id = cc.customer_id
                    ORDER BY c2.sort_order, c2.last_name COLLATE NOCASE, c2.rowid LIMIT 1))");
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @param array<string,mixed> $index @param array<string,mixed> $row */
    private function insertContact(string $id, string $bookId, array $index, string $status, array $row, string $now): void
    {
        $values = $index + ['id' => $id, 'book_id' => $bookId, 'status' => $status, 'created_at' => (string) ($row['created_at'] ?? $now), 'updated_at' => $now];
        $columns = array_keys($values);
        $this->pdo->prepare('INSERT INTO contacts (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')')->execute($values);
    }

    /** @param array<string,mixed> $index */
    private function updateContact(string $id, array $index, string $status, string $now): void
    {
        $values = $index + ['status' => $status, 'updated_at' => $now];
        $assignments = array_map(static fn (string $column): string => "{$column} = :{$column}", array_keys($values));
        $this->pdo->prepare('UPDATE contacts SET ' . implode(', ', $assignments) . ', version = version + 1 WHERE id = :contact_id')
            ->execute($values + ['contact_id' => $id]);
    }

    /** @return list<array<string,mixed>> */
    private function sourceBlock(string $table, int $afterRowId): array
    {
        $statement = $this->pdo->prepare("SELECT rowid AS _rowid, * FROM {$table} WHERE rowid > :after ORDER BY rowid LIMIT " . $this->blockSize);
        $statement->execute(['after' => $afterRowId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Kanonische Prüfsumme einer Altzeile (bei Kunden einschließlich Zusatzadressen).
     *
     * @param array<string,mixed> $row
     */
    private function sourceSha(string $table, array $row): string
    {
        unset($row['_rowid']);
        $payload = ['row' => self::legacyColumns($table, $row)];
        if ($table === 'customers') {
            $payload['addresses'] = $this->legacyAddressRows((string) $row['id']);
        }
        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Nur die Altspalten (ohne die neuen Rollenspalten aus 0056), damit die Prüfsumme nicht von der
     * Umschaltung abhängt.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function legacyColumns(string $table, array $row): array
    {
        unset($row['contact_id'], $row['role_ended_at'], $row['order_recipient']);
        ksort($row);
        return $row;
    }

    /** @return list<array<string,mixed>> */
    private function legacyAddressRows(string $customerId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM customer_addresses WHERE customer_id = :id ORDER BY sort_order, label COLLATE NOCASE, rowid');
        $statement->execute(['id' => $customerId]);
        return array_map(static function (array $row): array {
            ksort($row);
            return $row;
        }, $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return list<array<string,string>> */
    private function legacyAddresses(string $customerId): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (string) $row['id'], 'address_type' => (string) $row['address_type'], 'label' => (string) $row['label'],
            'street' => (string) $row['street'], 'house_number' => (string) $row['house_number'], 'postal_code' => (string) $row['postal_code'],
            'city' => (string) $row['city'], 'country' => (string) $row['country'],
        ], $this->legacyAddressRows($customerId));
    }

    private function customerNumberOrName(string $customerId): string
    {
        $statement = $this->pdo->prepare("SELECT COALESCE(NULLIF(customer_number, ''), NULLIF(company_name, ''), trim(first_name || ' ' || last_name)) FROM customers WHERE id = :id");
        $statement->execute(['id' => $customerId]);
        $value = trim((string) $statement->fetchColumn());
        return $value !== '' ? $value : 'unbenanntem Kunden';
    }

    /** @return array<string,mixed>|null */
    private function mapping(string $table, string $sourceId): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM contact_migration_map WHERE source_table = :table AND source_id = :id');
        $statement->execute(['table' => $table, 'id' => $sourceId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    // ---------------------------------------------------------------------
    // Prüfung (P1–P11)
    // ---------------------------------------------------------------------

    /** @return array{passed:bool,failures:array<string,list<string>>,warnings:array<string,list<string>>,counts:array<string,int>} */
    private function checks(): array
    {
        $failures = [];
        $warnings = [];
        $fail = static function (string $check, string $message) use (&$failures): void {
            $failures[$check][] = $message;
        };

        // P1 Vollständigkeit
        foreach (['customers', 'suppliers', 'customer_contacts'] as $table) {
            $missing = $this->ids("SELECT t.id FROM {$table} t WHERE NOT EXISTS (SELECT 1 FROM contact_migration_map m WHERE m.source_table = '{$table}' AND m.source_id = t.id)");
            foreach ($missing as $id) {
                $fail('P1', "{$table} {$id}: keine Zuordnung");
            }
            $orphans = $this->ids("SELECT m.source_id FROM contact_migration_map m WHERE m.source_table = '{$table}' AND NOT EXISTS (SELECT 1 FROM {$table} t WHERE t.id = m.source_id)");
            foreach ($orphans as $id) {
                $fail('P1', "{$table} {$id}: Zuordnung ohne Quelle (Altzeile gelöscht)");
            }
        }

        // P2 Aktualität
        foreach (['customers', 'suppliers', 'customer_contacts'] as $table) {
            $statement = $this->pdo->query("SELECT t.*, m.source_sha256 AS _map_sha FROM {$table} t JOIN contact_migration_map m ON m.source_table = '{$table}' AND m.source_id = t.id");
            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                $mapSha = (string) $row['_map_sha'];
                unset($row['_map_sha']);
                if ($this->sourceSha($table, $row) !== $mapSha) {
                    $fail('P2', "{$table} {$row['id']}: seit der Übernahme geändert");
                }
            }
        }

        // P3 Eindeutigkeit
        foreach ($this->ids('SELECT c.id FROM contacts c WHERE NOT EXISTS (SELECT 1 FROM contact_migration_map m WHERE m.contact_id = c.id)') as $id) {
            $fail('P3', "Kontakt {$id}: ohne Zuordnung");
        }

        // P4 vCard-Gültigkeit, P5 feldweiser Vergleich, P7 Art
        $cards = [];
        $statement = $this->pdo->query('SELECT c.id, c.kind, c.vcard, c.vcard_sha256, c.uid, c.display_name, c.status, m.source_table, m.source_id
            FROM contacts c JOIN contact_migration_map m ON m.contact_id = c.id');
        while (($contact = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $id = (string) $contact['id'];
            try {
                $card = VCardDocument::parse((string) $contact['vcard']);
            } catch (ContactValidationException) {
                $fail('P4', "Kontakt {$id}: vCard nicht lesbar");
                continue;
            }
            if (VCardDocument::sha256((string) $contact['vcard']) !== $contact['vcard_sha256']) {
                $fail('P4', "Kontakt {$id}: Prüfsumme passt nicht");
            }
            foreach ($card->problems() as $problem) {
                $fail('P4', "Kontakt {$id}: {$problem}");
            }
            if ($card->uid() !== (string) $contact['uid'] || $card->uid() !== 'urn:uuid:' . $id) {
                $fail('P4', "Kontakt {$id}: UID passt nicht");
            }
            $cards[$contact['source_table'] . ':' . $contact['source_id']] = [$card, $contact];
        }
        $this->compareCustomers($cards, $fail);
        $this->compareSuppliers($cards, $fail);
        $this->comparePersons($cards, $fail);

        // P6 Beziehungen
        $relations = (int) $this->pdo->query("SELECT COUNT(*) FROM contact_relations r JOIN contact_migration_map m ON m.relation_id = r.id AND m.source_table = 'customer_contacts'")->fetchColumn();
        $legacyPersons = (int) $this->pdo->query('SELECT COUNT(*) FROM customer_contacts')->fetchColumn();
        if ($relations !== $legacyPersons) {
            $fail('P6', "Anzahl Beziehungen {$relations} ≠ Anzahl Ansprechpartner {$legacyPersons}");
        }
        foreach ($this->ids("SELECT cc.id FROM customer_contacts cc
                JOIN contact_migration_map mp ON mp.source_table = 'customer_contacts' AND mp.source_id = cc.id
                JOIN contact_migration_map mc ON mc.source_table = 'customers' AND mc.source_id = cc.customer_id
                LEFT JOIN contact_relations r ON r.id = mp.relation_id
                WHERE r.id IS NULL OR r.person_contact_id <> mp.contact_id OR r.target_contact_id <> mc.contact_id OR r.ended_at IS NOT NULL") as $id) {
            $fail('P6', "Ansprechpartner {$id}: Beziehung fehlt oder zeigt auf den falschen Kontakt");
        }
        foreach ($this->ids("SELECT c.id FROM customers c WHERE EXISTS (SELECT 1 FROM customer_contacts cc WHERE cc.customer_id = c.id)
                AND (SELECT COUNT(*) FROM contact_relations r JOIN contact_migration_map mc ON mc.source_table = 'customers' AND mc.source_id = c.id
                     WHERE r.target_contact_id = mc.contact_id AND r.is_primary = 1 AND r.ended_at IS NULL) <> 1") as $id) {
            $fail('P6', "Kunde {$id}: nicht genau ein Hauptansprechpartner");
        }
        foreach ($this->ids("SELECT r.id FROM contact_relations r JOIN contacts p ON p.id = r.person_contact_id WHERE p.kind <> 'individual'") as $id) {
            $fail('P6', "Beziehung {$id}: Ansprechpartner ist keine Person");
        }

        // P8 Dokumentverknüpfungen
        foreach ($this->ids("SELECT l.attachment_id || '/' || l.target_id FROM attachment_links l
                JOIN customer_contacts cc ON cc.id = l.target_id
                WHERE l.target_type = 'contact' AND NOT EXISTS (SELECT 1 FROM contact_migration_map m WHERE m.source_table = 'customer_contacts' AND m.source_id = l.target_id)") as $id) {
            $fail('P8', "Dokumentverknüpfung {$id}: Ansprechpartner ohne Zuordnung");
        }
        foreach ($this->ids("SELECT l.attachment_id || '/' || l.target_id FROM attachment_links l JOIN contact_migration_map m
                ON m.source_table = 'customer_contacts' AND m.source_id = l.target_id
                WHERE l.target_type = 'contact' AND EXISTS (SELECT 1 FROM attachment_links o WHERE o.attachment_id = l.attachment_id AND o.target_type = 'contact' AND o.target_id = m.contact_id)") as $id) {
            $fail('P8', "Dokumentverknüpfung {$id}: Kollision nach Umschreibung");
        }
        $dangling = $this->ids("SELECT l.attachment_id || '/' || l.target_id FROM attachment_links l WHERE l.target_type = 'contact'
            AND NOT EXISTS (SELECT 1 FROM customer_contacts cc WHERE cc.id = l.target_id)");
        foreach ($dangling as $id) {
            $warnings['P8'][] = "Dokumentverknüpfung {$id}: verweist auf einen bereits früher gelöschten Ansprechpartner und bleibt unverändert";
        }

        // P9 Unveränderte Geschäftsdaten, P11 Nummern
        $baseline = $this->lastCopyBaseline();
        if ($baseline === null) {
            $fail('P9', 'Kein erfolgreicher Übernahmelauf vorhanden');
        } else {
            if ($baseline['business'] !== $this->businessHash()) {
                $fail('P9', 'Geschäftsdaten haben sich seit Beginn des Übernahmelaufs verändert');
            }
            if ($baseline['numbers'] !== $this->numbersHash()) {
                $fail('P11', 'Kunden- oder Lieferantennummern haben sich seit Beginn des Übernahmelaufs verändert');
            }
        }
        foreach ($this->ids("SELECT c.id FROM customers c WHERE c.customer_number IS NOT NULL AND (SELECT COUNT(*) FROM customers o WHERE o.customer_number = c.customer_number) > 1
                UNION ALL SELECT s.id FROM suppliers s WHERE s.supplier_number IS NOT NULL AND (SELECT COUNT(*) FROM suppliers o WHERE o.supplier_number = s.supplier_number) > 1") as $id) {
            $fail('P11', "Rolle {$id}: Nummer mehrfach vergeben");
        }
        foreach ($this->ids("SELECT c.id FROM customers c WHERE c.customer_number IS NOT NULL AND NOT EXISTS (SELECT 1 FROM assigned_numbers a
                WHERE a.entity_type = 'customer' AND a.entity_id = c.id AND a.business_number = c.customer_number)") as $id) {
            $warnings['P11'][] = "Kunde {$id}: Nummer ohne Eintrag in assigned_numbers (Altbestand, unverändert übernommen)";
        }

        // P10 Datenbankintegrität
        $foreignKeys = $this->pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC);
        if ($foreignKeys !== []) {
            $fail('P10', sprintf('%d Fremdschlüsselverletzung(en)', count($foreignKeys)));
        }
        $integrity = (string) $this->pdo->query('PRAGMA integrity_check')->fetchColumn();
        if ($integrity !== 'ok') {
            $fail('P10', 'integrity_check meldet Fehler');
        }

        $counts = [
            'customers' => (int) $this->pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn(),
            'suppliers' => (int) $this->pdo->query('SELECT COUNT(*) FROM suppliers')->fetchColumn(),
            'contactPersons' => $legacyPersons,
            'contacts' => (int) $this->pdo->query('SELECT COUNT(*) FROM contacts')->fetchColumn(),
            'relations' => $relations,
            'contactLinks' => (int) $this->pdo->query("SELECT COUNT(*) FROM attachment_links WHERE target_type = 'contact'")->fetchColumn(),
            'needsReview' => (int) $this->pdo->query("SELECT COUNT(*) FROM contact_events WHERE event_type = 'needs_review'")->fetchColumn(),
        ];
        return ['passed' => $failures === [], 'failures' => $failures, 'warnings' => $warnings, 'counts' => $counts];
    }

    /** @param array<string,array{0:VCardDocument,1:array<string,mixed>}> $cards */
    private function compareCustomers(array $cards, callable $fail): void
    {
        $statement = $this->pdo->query('SELECT * FROM customers');
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $entry = $cards['customers:' . $row['id']] ?? null;
            if ($entry === null) {
                continue;
            }
            [$card, $contact] = $entry;
            $id = (string) $row['id'];
            $expectedKind = $row['customer_type'] === 'company' ? VCardDocument::KIND_ORG : VCardDocument::KIND_INDIVIDUAL;
            if ($contact['kind'] !== $expectedKind || self::kindOf($card) !== $expectedKind) {
                $fail('P7', "Kunde {$id}: Kontaktart passt nicht zur Kundenart");
            }
            [, $first, $last] = $card->personName();
            $main = $card->mainAddress() ?? ['street' => '', 'house_number' => '', 'postal_code' => '', 'city' => '', 'country' => ''];
            $this->compareFields($fail, "Kunde {$id}", [
                'Firma' => [$row['company_name'], $card->organization()],
                'Vorname' => [$row['first_name'], $first], 'Nachname' => [$row['last_name'], $last],
                'E-Mail' => [$row['email'], $card->email()], 'Telefon' => [$row['phone'], $card->phone()], 'Website' => [$row['website'], $card->website()],
                'Straße' => [$row['street'], $main['street']], 'Hausnummer' => [$row['house_number'], $main['house_number']],
                'PLZ' => [$row['postal_code'], $main['postal_code']], 'Ort' => [$row['city'], $main['city']], 'Land' => [$row['country'], $main['country']],
            ]);
            $expected = $this->legacyAddresses($id);
            $actual = $card->additionalAddresses();
            if (count($expected) !== count($actual)) {
                $fail('P5', "Kunde {$id}: Anzahl weiterer Anschriften");
                continue;
            }
            foreach ($expected as $index => $address) {
                $this->compareFields($fail, "Kunde {$id}, Anschrift " . ($index + 1), [
                    'ID' => [$address['id'], $actual[$index]['id']], 'Zweck' => [$address['address_type'], $actual[$index]['address_type']],
                    'Bezeichnung' => [$address['label'], $actual[$index]['label']], 'Straße' => [$address['street'], $actual[$index]['street']],
                    'Hausnummer' => [$address['house_number'], $actual[$index]['house_number']], 'PLZ' => [$address['postal_code'], $actual[$index]['postal_code']],
                    'Ort' => [$address['city'], $actual[$index]['city']], 'Land' => [$address['country'], $actual[$index]['country']],
                ]);
            }
            $expectedStatus = (int) $row['active'] === 1 ? 'active' : 'archived';
            if ($contact['status'] !== $expectedStatus) {
                $fail('P5', "Kunde {$id}: Kontaktstatus passt nicht zum Aktivstatus");
            }
        }
    }

    /** @param array<string,array{0:VCardDocument,1:array<string,mixed>}> $cards */
    private function compareSuppliers(array $cards, callable $fail): void
    {
        $statement = $this->pdo->query('SELECT * FROM suppliers');
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $entry = $cards['suppliers:' . $row['id']] ?? null;
            if ($entry === null) {
                continue;
            }
            [$card, $contact] = $entry;
            $id = (string) $row['id'];
            if ($contact['kind'] !== VCardDocument::KIND_ORG || self::kindOf($card) !== VCardDocument::KIND_ORG) {
                $fail('P7', "Lieferant {$id}: Kontakt ist keine Organisation");
            }
            $main = $card->mainAddress() ?? ['street' => '', 'house_number' => '', 'postal_code' => '', 'city' => '', 'country' => ''];
            $this->compareFields($fail, "Lieferant {$id}", [
                'Name' => [$row['name'], $card->organization()],
                'Straße' => [$row['street'], $main['street']], 'Hausnummer' => [$row['house_number'], $main['house_number']],
                'PLZ' => [$row['postal_code'], $main['postal_code']], 'Ort' => [$row['city'], $main['city']], 'Land' => [$row['country'], $main['country']],
            ]);
            if (self::normalizeMultiline((string) $row['contact']) !== self::normalizeMultiline($card->note())) {
                $fail('P5', "Lieferant {$id}: Kontaktfreitext (NOTE)");
            }
            if (self::schemaHasOrderRecipientSet($row) && (string) $row['order_recipient'] !== '' && $row['order_recipient'] !== $row['contact']) {
                $fail('P5', "Lieferant {$id}: Bestell-Empfängerzusatz weicht ab");
            }
        }
    }

    /** @param array<string,array{0:VCardDocument,1:array<string,mixed>}> $cards */
    private function comparePersons(array $cards, callable $fail): void
    {
        $statement = $this->pdo->query("SELECT cc.*, r.function AS relation_function, r.sort_order AS relation_sort FROM customer_contacts cc
            LEFT JOIN contact_migration_map m ON m.source_table = 'customer_contacts' AND m.source_id = cc.id
            LEFT JOIN contact_relations r ON r.id = m.relation_id");
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $entry = $cards['customer_contacts:' . $row['id']] ?? null;
            if ($entry === null) {
                continue;
            }
            [$card, $contact] = $entry;
            $id = (string) $row['id'];
            if ($contact['kind'] !== VCardDocument::KIND_INDIVIDUAL) {
                $fail('P7', "Ansprechpartner {$id}: Kontakt ist keine Person");
            }
            [$salutation, $first, $last] = $card->personName();
            $this->compareFields($fail, "Ansprechpartner {$id}", [
                'Anrede' => [$row['salutation'], $salutation], 'Vorname' => [$row['first_name'], $first], 'Nachname' => [$row['last_name'], $last],
                'E-Mail' => [$row['email'], $card->email()], 'Telefon' => [$row['phone'], $card->phone()], 'Mobil' => [$row['mobile'], $card->mobile()],
                'Funktion' => [$row['function'], (string) $row['relation_function']],
                'Reihenfolge' => [(string) $row['sort_order'], (string) $row['relation_sort']],
            ]);
        }
    }

    /** @param array<string,array{0:mixed,1:mixed}> $pairs */
    private function compareFields(callable $fail, string $label, array $pairs): void
    {
        foreach ($pairs as $field => [$expected, $actual]) {
            if (self::clean($expected) !== self::clean($actual)) {
                $fail('P5', "{$label}: {$field} weicht ab");
            }
        }
    }

    private static function kindOf(VCardDocument $card): string
    {
        try {
            return $card->kind();
        } catch (ContactValidationException) {
            return '';
        }
    }

    /** @param array<string,mixed> $row */
    private static function schemaHasOrderRecipientSet(array $row): bool
    {
        return array_key_exists('order_recipient', $row);
    }

    // ---------------------------------------------------------------------

    private function businessHash(): string
    {
        $hash = hash_init('sha256');
        foreach (self::BUSINESS_TABLES as $table => $where) {
            hash_update($hash, "\x1d" . $table);
            $rows = $this->pdo->query("SELECT * FROM {$table}" . ($where !== null ? " WHERE {$where}" : '') . ' ORDER BY rowid');
            while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
                hash_update($hash, json_encode($row, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\x1e");
            }
        }
        return hash_final($hash);
    }

    private function numbersHash(): string
    {
        $rows = $this->pdo->query("SELECT 'customer', id, customer_number FROM customers UNION ALL SELECT 'supplier', id, supplier_number FROM suppliers ORDER BY 1, 2")
            ->fetchAll(PDO::FETCH_NUM);
        return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** @return array{business:string,numbers:string}|null */
    private function lastCopyBaseline(): ?array
    {
        $report = $this->pdo->query("SELECT report_json FROM contact_migration_runs WHERE stage = 'copy' AND status = 'succeeded'
            AND run_no > COALESCE((SELECT MAX(run_no) FROM contact_migration_runs WHERE stage = 'discard' AND status = 'succeeded'), 0)
            ORDER BY run_no DESC LIMIT 1")->fetchColumn();
        if (!is_string($report)) {
            return null;
        }
        $decoded = json_decode($report, true);
        $baseline = is_array($decoded) ? ($decoded['baseline'] ?? null) : null;
        return is_array($baseline) && isset($baseline['business'], $baseline['numbers']) ? ['business' => (string) $baseline['business'], 'numbers' => (string) $baseline['numbers']] : null;
    }

    /** @return list<string> */
    private function ids(string $sql): array
    {
        return array_map('strval', $this->pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    }

    private function defaultBookId(): string
    {
        $id = $this->pdo->query("SELECT id FROM contact_books WHERE is_default = 1 AND kind = 'local'")->fetchColumn();
        if (!is_string($id)) {
            throw new RuntimeException('Das lokale Standardkontaktbuch fehlt (Migration 0056).');
        }
        return $id;
    }

    /** @param array<string,mixed> $details */
    private function event(string $contactId, string $type, array $details, string $now): void
    {
        $this->pdo->prepare('INSERT INTO contact_events (id, contact_id, book_id, event_type, details_json, user_id, created_at)
            VALUES (:id, :contact, NULL, :type, :details, NULL, :now)')->execute([
            'id' => Uuid::v4(), 'contact' => $contactId, 'type' => $type,
            'details' => json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'now' => $now,
        ]);
    }

    /**
     * @param array<string,mixed> $counts
     * @param array<string,mixed> $report
     */
    private function finishRun(string $runId, string $status, array $counts, array $report, string $fingerprint = ''): void
    {
        $this->pdo->prepare('UPDATE contact_migration_runs SET status = :status, finished_at = :now, counts_json = :counts, report_json = :report,
            legacy_fingerprint = :fingerprint WHERE id = :id AND status = \'running\'')->execute([
            'status' => $status, 'now' => Clock::now(),
            'counts' => json_encode($counts === [] ? new \stdClass() : $counts, JSON_THROW_ON_ERROR),
            'report' => json_encode($report === [] ? new \stdClass() : $report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'fingerprint' => $fingerprint, 'id' => $runId,
        ]);
    }

    /** Ein abgebrochener Prozess hinterlässt Läufe im Status „running“; sie gelten als fehlgeschlagen. */
    private function closeStaleRuns(): void
    {
        $this->pdo->prepare("UPDATE contact_migration_runs SET status = 'failed', finished_at = :now,
            report_json = json_object('error', 'Lauf wurde abgebrochen') WHERE status = 'running'")->execute(['now' => Clock::now()]);
    }

    private function assertSchema(): void
    {
        try {
            $this->pdo->query('SELECT 1 FROM contact_migration_runs LIMIT 1');
        } catch (Throwable) {
            throw new RuntimeException('Die Kontakttabellen fehlen. Bitte zuerst „php bin/console migrate“ ausführen (Migration 0056).');
        }
    }

    private function assertCanChange(): void
    {
        $this->assertSchema();
        if (self::isSwitched($this->pdo)) {
            throw new RuntimeException('Die Umschaltung auf das Kontaktmodell ist bereits erfolgt. Übernahme, Prüfung und Verwerfen sind nicht mehr möglich.');
        }
    }

    private function say(string $message): void
    {
        if ($this->output !== null) {
            ($this->output)($message);
        }
    }

    /** Fehlermeldung ohne Kontaktinhalte für das Laufprotokoll. */
    private static function safeMessage(Throwable $exception): string
    {
        return mb_substr($exception::class . ': ' . $exception->getMessage(), 0, 500);
    }

    private static function clean(mixed $value): string
    {
        return trim(str_replace(["\r", "\n"], ' ', (string) $value));
    }

    private static function normalizeMultiline(string $value): string
    {
        return trim(str_replace("\r", '', $value));
    }
}
