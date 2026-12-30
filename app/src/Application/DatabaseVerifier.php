<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Billing\BillingChain;
use App\Domain\Billing\WorkReportBillingState;
use App\Infrastructure\Persistence\WorkReportBillingRepository;
use Brick\Math\BigDecimal;
use PDO;
use Throwable;

/**
 * Lesende Konsistenzprüfung des Datenbestands (DATA-004 / FUNC-007, Phase 5.9.4; Konsolenbefehl db:verify).
 *
 * Prüft technische Integrität (SQLite, Fremdschlüssel, Migrationsstand) und fachliche Widersprüche, die das
 * Schema nicht verhindern kann. Ändert nichts: Der Aufrufer schaltet die Verbindung vorher mit
 * PRAGMA query_only in den Nur-Lese-Modus; jede versehentliche Schreibanweisung schlüge fehl.
 *
 * Schweregrade:
 * - error:   tatsächlicher Datenfehler (Widerspruch, der nach den Regeln nicht entstehen darf)
 * - warning: prüfen (möglicher Fehler oder fachlicher Handlungsbedarf, z. B. Überabrechnung)
 * - info:    zulässiger Zustand oder bekannte Einschränkung historischer Daten (z. B. fehlender Kostensatz,
 *            Altbestand ohne beim Festschreiben archiviertes Original)
 * Offene Geschäftsvorgänge (offene Abrechnung, Entwürfe) sind kein Befund.
 */
final readonly class DatabaseVerifier
{
    public const SEVERITIES = ['error' => 'Fehler', 'warning' => 'Warnung', 'info' => 'Hinweis'];

    /** Höchstzahl genannter Vorgänge je Befund (die Anzahl wird immer vollständig angegeben). */
    private const MAX_REFERENCES = 20;

    public function __construct(
        private PDO $pdo,
        private string $migrationsPath,
        private ?ArchiveIntegrityService $archive = null,
        private ?PositionBillingService $positions = null,
    ) {
    }

    /**
     * @return list<array{area:string,check:string,checked:int,findings:list<array{severity:string,message:string,count:int,references:list<string>}>}>
     */
    public function run(): array
    {
        $checks = [
            ['Datenbank', 'SQLite-Integrität', $this->integrity(...)],
            ['Datenbank', 'Fremdschlüssel', $this->foreignKeys(...)],
            ['Datenbank', 'Migrationsstand', $this->migrations(...)],
            ['Angebote und Aufträge', 'Eindeutige Nummern', $this->numbers(...)],
            ['Angebote und Aufträge', 'Revisionsketten', $this->revisions(...)],
            ['Angebote und Aufträge', 'Angebotsstatus und Auftrag', $this->offerOrders(...)],
            ['Angebote und Aufträge', 'Kaufmännischer Abschluss', $this->closures(...)],
            ['Abrechnung', 'Festgeschriebene Summen', $this->billingTotals(...)],
            ['Abrechnung', 'Korrekturen und Stornos', $this->corrections(...)],
            ['Abrechnung', 'Schlussrechnungen', $this->finals(...)],
            ['Abrechnung', 'Eigene Rechnungen', $this->invoices(...)],
            ['Abrechnung', 'Rapportleistungen', $this->reportUsage(...)],
            ['Abrechnung', 'Positionsmengen', $this->positionUsage(...)],
            ['Zeiterfassung und Kosten', 'Übernommene Zeitbuchungen', $this->timeSources(...)],
            ['Zeiterfassung und Kosten', 'Kostensätze', $this->costRates(...)],
            ['Zeiterfassung und Kosten', 'Freigaben', $this->approvals(...)],
            ['Dokumente', 'Originale festgeschriebener Vorgänge', $this->originals(...)],
            ['Dokumente', 'Archivdateien', $this->archiveFiles(...)],
        ];
        $result = [];
        foreach ($checks as [$area, $label, $check]) {
            try {
                [$checked, $findings] = $check();
            } catch (Throwable $exception) {
                // Eine nicht ausführbare Prüfung ist selbst ein Befund (z. B. fehlende Tabelle nach unvollständiger Migration).
                [$checked, $findings] = [0, [self::finding('error', 'Prüfung nicht ausführbar: ' . $exception->getMessage(), [])]];
            }
            $result[] = ['area' => $area, 'check' => $label, 'checked' => $checked, 'findings' => $findings];
        }
        return $result;
    }

    /** Exitcode: 0 ohne Befund (Hinweise erlaubt), 1 Warnungen, 2 Datenfehler. @param list<array<string,mixed>> $result */
    public static function exitCode(array $result): int
    {
        $code = 0;
        foreach ($result as $check) {
            foreach ($check['findings'] as $finding) {
                $code = max($code, match ($finding['severity']) { 'error' => 2, 'warning' => 1, default => 0 });
            }
        }
        return $code;
    }

    // ---------------------------------------------------------------- Datenbank

    /** @return array{0:int,1:list<array<string,mixed>>} */
    private function integrity(): array
    {
        $rows = array_map('strval', $this->pdo->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN));
        return [1, $rows === ['ok'] ? [] : [self::finding('error', 'SQLite meldet Beschädigungen: ' . implode('; ', array_slice($rows, 0, 5)), $rows)]];
    }

    /** @return array{0:int,1:list<array<string,mixed>>} */
    private function foreignKeys(): array
    {
        $rows = $this->pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC);
        $byTable = [];
        foreach ($rows as $row) {
            $byTable[$row['table'] . ' → ' . $row['parent']][] = $row['table'] . ' rowid ' . $row['rowid'];
        }
        $findings = [];
        foreach ($byTable as $relation => $references) {
            $findings[] = self::finding('error', 'Verweis ohne Zieldatensatz: ' . $relation, $references);
        }
        return [count($this->tables()), $findings];
    }

    /** @return array{0:int,1:list<array<string,mixed>>} */
    private function migrations(): array
    {
        $files = array_map(static fn (string $path): string => basename($path, '.sql'), glob(rtrim($this->migrationsPath, '/') . '/*.sql') ?: []);
        $applied = in_array('schema_migrations', $this->tables(), true)
            ? array_map('strval', $this->pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN)) : [];
        $findings = [];
        $pending = array_values(array_diff($files, $applied));
        if ($pending !== []) {
            $findings[] = self::finding('error', 'Migrationen nicht ausgeführt (php bin/console migrate)', $pending);
        }
        $unknown = array_values(array_diff($applied, $files));
        if ($unknown !== []) {
            $findings[] = self::finding('warning', 'Ausgeführte Migrationen ohne Datei in dieser Version (älterer Programmstand?)', $unknown);
        }
        return [count($files), $findings];
    }

    // ---------------------------------------------------------------- Angebote und Aufträge

    /** @return array{0:int,1:list<array<string,mixed>>} */
    private function numbers(): array
    {
        $queries = [
            'Auftragsnummer' => 'SELECT order_number FROM orders GROUP BY order_number HAVING COUNT(*) > 1',
            'Aufmaßnummer' => 'SELECT measurement_number FROM measurements WHERE measurement_number IS NOT NULL GROUP BY measurement_number HAVING COUNT(*) > 1',
            'Rapportnummer' => 'SELECT report_number FROM work_reports WHERE report_number IS NOT NULL GROUP BY report_number HAVING COUNT(*) > 1',
            'Abrechnungsnummer' => 'SELECT billing_number FROM billings WHERE billing_number IS NOT NULL GROUP BY billing_number HAVING COUNT(*) > 1',
            'Rechnungsnummer' => 'SELECT invoice_number FROM billing_invoices GROUP BY invoice_number HAVING COUNT(*) > 1',
            // Revisionen behalten ihre Nummer; doppelt ist eine Nummer nur über verschiedene Revisionsketten.
            'Angebotsnummer' => 'SELECT offer_number FROM offers WHERE offer_number IS NOT NULL GROUP BY offer_number HAVING COUNT(DISTINCT COALESCE(revision_root_id, id)) > 1',
        ];
        $findings = [];
        foreach ($queries as $label => $sql) {
            $duplicates = array_map('strval', $this->pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));
            if ($duplicates !== []) {
                $findings[] = self::finding('error', $label . ' mehrfach vergeben', $duplicates);
            }
        }
        return [count($queries), $findings];
    }

    /** @return array{0:int,1:list<array<string,mixed>>} */
    private function revisions(): array
    {
        $checked = (int) $this->pdo->query('SELECT COUNT(*) FROM offers WHERE revision_root_id IS NOT NULL')->fetchColumn();
        $findings = [];
        $same = $this->column("SELECT o.offer_number || ' Rev. ' || o.revision_number FROM offers o
            GROUP BY COALESCE(o.revision_root_id, o.id), o.revision_number HAVING COUNT(*) > 1");
        if ($same !== []) {
            $findings[] = self::finding('error', 'Revisionsnummer innerhalb einer Kette mehrfach', $same);
        }
        $chain = $this->column("SELECT COALESCE(o.offer_number, o.id) FROM offers o JOIN offers p ON p.id = o.previous_revision_id
            WHERE COALESCE(p.revision_root_id, p.id) <> COALESCE(o.revision_root_id, o.id) OR p.revision_number >= o.revision_number");
        if ($chain !== []) {
            $findings[] = self::finding('error', 'Vorgängerrevision gehört nicht zur Kette oder hat keine kleinere Revisionsnummer', $chain);
        }
        $discarded = $this->column("SELECT COALESCE(offer_number, id) FROM offers WHERE status = 'discarded' AND discarded_at IS NULL");
        if ($discarded !== []) {
            $findings[] = self::finding('error', 'Verworfenes Angebot ohne Verwerfungsdaten', $discarded);
        }
        return [$checked, $findings];
    }

    /** @return array{0:int,1:list<array<string,mixed>>} */
    private function offerOrders(): array
    {
        $checked = (int) $this->pdo->query('SELECT COUNT(*) FROM orders WHERE source_offer_id IS NOT NULL')->fetchColumn();
        $findings = [];
        $status = $this->column("SELECT o.order_number || ' (Angebot ' || COALESCE(f.offer_number, '') || ': ' || f.status || ')' FROM orders o
            JOIN offers f ON f.id = o.source_offer_id WHERE f.status <> 'commissioned'");
        if ($status !== []) {
            $findings[] = self::finding('warning', 'Auftrag aus Angebot, dessen Status nicht „beauftragt“ ist', $status);
        }
        $orphans = $this->column("SELECT COALESCE(f.offer_number, f.id) || CASE WHEN d.id IS NOT NULL THEN ' (Auftrag ' || d.order_number || ' gelöscht)' ELSE '' END
            FROM offers f LEFT JOIN orders o ON o.id = f.order_id LEFT JOIN order_deletions d ON d.order_id = f.order_id
            WHERE f.order_id IS NOT NULL AND o.id IS NULL");
        if ($orphans !== []) {
            $findings[] = self::finding('error', 'Nachtrag verweist auf einen nicht vorhandenen Auftrag', $orphans);
        }
        $commissioned = $this->column("SELECT COALESCE(f.offer_number, f.id) FROM offers f
            WHERE f.document_type = 'offer' AND f.status = 'commissioned'
              AND NOT EXISTS (SELECT 1 FROM offers r WHERE COALESCE(r.revision_root_id, r.id) = COALESCE(f.revision_root_id, f.id) AND r.revision_number > f.revision_number)
              AND NOT EXISTS (SELECT 1 FROM orders o JOIN offers s ON s.id = o.source_offer_id WHERE COALESCE(s.revision_root_id, s.id) = COALESCE(f.revision_root_id, f.id))");
        if ($commissioned !== []) {
            $findings[] = self::finding('warning', 'Beauftragtes Angebot ohne Auftrag', $commissioned);
        }
        return [$checked, $findings];
    }

    /** @return array{0:int,1:list<array<string,mixed>>} */
    private function closures(): array
    {
        $checked = (int) $this->pdo->query('SELECT COUNT(*) FROM orders WHERE billing_closed_at IS NOT NULL')->fetchColumn();
        $findings = [];
        $prepared = $this->column("SELECT DISTINCT o.order_number FROM orders o JOIN billings b ON b.order_id = o.id
            WHERE o.billing_closed_at IS NOT NULL AND b.status = 'prepared'");
        if ($prepared !== []) {
            $findings[] = self::finding('error', 'Kaufmännisch abgeschlossener Auftrag mit vorbereiteter Abrechnung', $prepared);
        }
        $open = $this->column("SELECT order_number FROM orders WHERE billing_closed_at IS NOT NULL AND status <> 'completed'");
        if ($open !== []) {
            $findings[] = self::finding('warning', 'Kaufmännisch abgeschlossen, operativ nicht abgeschlossen', $open);
        }
        $drafts = $this->column("SELECT DISTINCT o.order_number FROM orders o JOIN billings b ON b.order_id = o.id
            WHERE o.billing_closed_at IS NOT NULL AND b.status = 'draft'");
        if ($drafts !== []) {
            $findings[] = self::finding('info', 'Abrechnungsentwürfe an kaufmännisch abgeschlossenen Aufträgen (nicht mehr vorbereitbar)', $drafts);
        }
        return [$checked, $findings];
    }

    // ---------------------------------------------------------------- Abrechnung

    /** @return array{0:int,1:list<array<string,mixed>>} */
    private function billingTotals(): array
    {
        $rows = $this->pdo->query("SELECT b.id, b.billing_number, b.prepared_net_total,
                (SELECT group_concat(l.line_total, '|') FROM billing_lines l WHERE l.billing_id = b.id) AS totals
            FROM billings b WHERE b.origin = 'prepared' AND b.status IN ('prepared', 'booked') AND b.prepared_net_total IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
        $wrong = [];
        foreach ($rows as $row) {
            $sum = BigDecimal::zero();
            foreach (array_filter(explode('|', (string) $row['totals']), static fn (string $value): bool => $value !== '') as $value) {
                $sum = $sum->plus($value);
            }
            if ($sum->compareTo((string) $row['prepared_net_total']) !== 0) {
                $wrong[] = $row['billing_number'] . ' (festgeschrieben ' . $row['prepared_net_total'] . ', Zeilen ' . $sum->toScale(2) . ')';
            }
        }
        return [count($rows), $wrong === [] ? [] : [self::finding('error', 'Festgeschriebene Summe weicht von den Abrechnungszeilen ab', $wrong)]];
    }

    /** @return array{0:int,1:list<array<string,mixed>>} */
    private function corrections(): array
    {
        $checked = (int) $this->pdo->query('SELECT COUNT(*) FROM billings WHERE related_billing_id IS NOT NULL')->fetchColumn();
        $findings = [];
        $order = $this->column("SELECT COALESCE(b.billing_number, b.id) FROM billings b JOIN billings r ON r.id = b.related_billing_id
            WHERE COALESCE(b.order_id, '') <> COALESCE(r.order_id, '')");
        if ($order !== []) {
            $findings[] = self::finding('error', 'Korrektur bzw. Storno gehört zu einem anderen Auftrag als der Ursprungsbeleg', $order);
        }
        $base = $this->column("SELECT COALESCE(b.billing_number, b.id) FROM billings b JOIN billings r ON r.id = b.related_billing_id
            WHERE b.kind IN ('credit', 'cancellation') AND b.status = 'booked' AND r.status <> 'booked'");
        if ($base !== []) {
            $findings[] = self::finding('error', 'Erfasste Korrektur bzw. Storno zu einem nicht erfassten Ursprungsbeleg', $base);
        }
        $self = $this->column('SELECT COALESCE(billing_number, id) FROM billings WHERE related_billing_id = id');
        if ($self !== []) {
            $findings[] = self::finding('error', 'Beleg verweist auf sich selbst', $self);
        }
        return [$checked, $findings];
    }

    /** @return array{0:int,1:list<array<string,mixed>>} */
    private function finals(): array
    {
        $orders = $this->column("SELECT DISTINCT order_id FROM billings WHERE kind = 'final' AND status IN ('prepared', 'booked') AND order_id IS NOT NULL");
        $multiple = [];
        foreach ($orders as $orderId) {
            $statement = $this->pdo->prepare('SELECT * FROM billings WHERE order_id = :order');
            $statement->execute(['order' => $orderId]);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            $chain = new BillingChain($rows);
            $effective = array_filter($rows, static fn (array $row): bool => $row['kind'] === 'final' && in_array($row['status'], ['prepared', 'booked'], true)
                && $chain->state((string) $row['id'])['key'] !== 'cancelled');
            if (count($effective) > 1) {
                $multiple[] = implode(', ', array_map(static fn (array $row): string => (string) $row['billing_number'], $effective));
            }
        }
        return [count($orders), $multiple === [] ? [] : [self::finding('error', 'Mehr als eine wirksame Schlussrechnung je Auftrag', $multiple)]];
    }

    /** @return array{0:int,1:list<array<string,mixed>>} */
    private function invoices(): array
    {
        $rows = $this->pdo->query('SELECT i.invoice_number, i.net_total, i.tax_total, i.gross_total, i.data_json, i.data_sha256, i.document_id, d.id AS archived
            FROM billing_invoices i LEFT JOIN generated_documents d ON d.id = i.document_id')->fetchAll(PDO::FETCH_ASSOC);
        $sums = [];
        $data = [];
        $documents = [];
        foreach ($rows as $row) {
            if (!BigDecimal::of((string) $row['net_total'])->plus((string) $row['tax_total'])->isEqualTo((string) $row['gross_total'])) {
                $sums[] = (string) $row['invoice_number'];
            }
            if (!hash_equals((string) $row['data_sha256'], hash('sha256', (string) $row['data_json']))) {
                $data[] = (string) $row['invoice_number'];
            }
            if ($row['document_id'] !== null && $row['archived'] === null) {
                $documents[] = (string) $row['invoice_number'];
            }
        }
        $findings = [];
        if ($sums !== []) {
            $findings[] = self::finding('error', 'Rechnung: Netto plus Steuer ergibt nicht Brutto', $sums);
        }
        if ($data !== []) {
            $findings[] = self::finding('error', 'Rechnungsdaten stimmen nicht mit ihrer Prüfsumme überein', $data);
        }
        if ($documents !== []) {
            $findings[] = self::finding('error', 'Rechnung ohne archiviertes Original', $documents);
        }
        return [count($rows), $findings];
    }

    /** Rapportleistungen: abgerechnet, reserviert und ausgebucht zusammen höchstens die abrechenbare Menge. @return array{0:int,1:list<array<string,mixed>>} */
    private function reportUsage(): array
    {
        $items = $this->pdo->query("SELECT i.*, w.report_number, w.billing_mode FROM work_report_billing_items i JOIN work_reports w ON w.id = i.report_id")
            ->fetchAll(PDO::FETCH_ASSOC);
        $repository = new WorkReportBillingRepository($this->pdo);
        $over = [];
        foreach (array_chunk($items, 300) as $chunk) {
            $usage = $repository->usage(array_map(static fn (array $item): string => (string) $item['id'], $chunk));
            foreach ($chunk as $item) {
                $used = $usage[(string) $item['id']] ?? [];
                $consumed = BigDecimal::of($used['reservedQuantity'] ?? '0')->plus($used['billedQuantity'] ?? '0')->plus($used['waivedQuantity'] ?? '0');
                if ($consumed->isGreaterThan(WorkReportBillingState::billableQuantity($item, (string) ($item['billing_mode'] ?? '')))) {
                    $over[] = $item['report_number'] . ': ' . $item['description'];
                }
            }
        }
        return [count($items), $over === [] ? [] : [self::finding('error', 'Rapportleistung mehrfach bzw. über die abrechenbare Menge hinaus abgerechnet oder reserviert', $over)]];
    }

    /**
     * Positionsmengen je Auftrag über die zentrale Abrechnungslogik (PositionBillingService): Überabrechnung ist
     * fachlicher Handlungsbedarf (nach Mengenkorrektur bestätigt möglich), kein Datenfehler.
     *
     * @return array{0:int,1:list<array<string,mixed>>}
     */
    private function positionUsage(): array
    {
        if ($this->positions === null) {
            return [0, []];
        }
        $orders = $this->pdo->query("SELECT o.id, o.order_number FROM orders o WHERE o.order_type = 'offer'
            AND (EXISTS (SELECT 1 FROM billing_lines l WHERE l.order_id = o.id) OR EXISTS (SELECT 1 FROM billing_position_allocations a WHERE a.order_id = o.id))")
            ->fetchAll(PDO::FETCH_ASSOC);
        $over = [];
        foreach ($orders as $order) {
            foreach ($this->positions->context((string) $order['id'], null)['state']->positions() as $entry) {
                if ($entry['overbilled']->isPositive()) {
                    $over[] = (string) $order['order_number'];
                    break;
                }
            }
        }
        return [count($orders), $over === [] ? [] : [self::finding('warning', 'Überabrechnung von Positionen (Handlungsbedarf in der Abrechnung)', $over)]];
    }

    // ---------------------------------------------------------------- Zeiterfassung und Kosten

    /** @return array{0:int,1:list<array<string,mixed>>} */
    private function timeSources(): array
    {
        $checked = (int) $this->pdo->query("SELECT COUNT(*) FROM time_entries WHERE source_kind <> 'manual'")->fetchColumn();
        $findings = [];
        $daily = (int) $this->pdo->query("SELECT COUNT(*) FROM time_entries t WHERE t.source_kind = 'daily_report'
            AND NOT EXISTS (SELECT 1 FROM daily_report_time_entries e WHERE e.id = t.daily_report_entry_id)")->fetchColumn();
        if ($daily > 0) {
            $findings[] = self::finding('error', 'Zeitbuchung aus Tagesbericht ohne zugehörige Berichtszeile', [], $daily);
        }
        $report = (int) $this->pdo->query("SELECT COUNT(*) FROM time_entries t WHERE t.source_kind = 'work_report'
            AND NOT EXISTS (SELECT 1 FROM work_report_labor l WHERE l.id = t.work_report_labor_id)")->fetchColumn();
        if ($report > 0) {
            $findings[] = self::finding('error', 'Zeitbuchung aus Rapport ohne zugehörige Stundenzeile', [], $report);
        }
        // Maßgeblich sind wie in ReportTimeBookings::syncWorkReport reguläre Entwürfe (ohne Korrekturbezug) und die gültige
        // eingereichte Fassung. Buchungen aus Korrekturentwürfen oder ersetzten Fassungen sind ein Fehler.
        $invalid = $this->column("SELECT DISTINCT COALESCE(w.report_number, 'Korrekturentwurf zu ' || COALESCE(o.report_number, '?'))
            FROM time_entries t JOIN work_report_labor l ON l.id = t.work_report_labor_id
            JOIN work_reports w ON w.id = l.report_id LEFT JOIN work_reports o ON o.id = w.correction_of_id
            WHERE t.source_kind = 'work_report'
              AND ((w.status = 'draft' AND w.correction_of_id IS NOT NULL) OR w.superseded_by_id IS NOT NULL)");
        if ($invalid !== []) {
            $findings[] = self::finding('error', 'Zeitbuchung aus einem Korrekturentwurf oder einer ersetzten Rapportfassung', $invalid);
        }
        return [$checked, $findings];
    }

    /** @return array{0:int,1:list<array<string,mixed>>} */
    private function costRates(): array
    {
        $checked = (int) $this->pdo->query('SELECT COUNT(*) FROM time_entries')->fetchColumn();
        $findings = [];
        $entries = (int) $this->pdo->query("SELECT COUNT(*) FROM time_entries WHERE hourly_cost_rate_snapshot IS NULL OR trim(hourly_cost_rate_snapshot) = ''")->fetchColumn();
        if ($entries > 0) {
            $findings[] = self::finding('info', 'Zeitbuchungen ohne historischen Kostensatz (Lohnkosten unvollständig, nie als 0,00 € gewertet)', [], $entries);
        }
        $employees = $this->column("SELECT display_name FROM employees WHERE active = 1 AND trim(hourly_cost_rate) = ''");
        if ($employees !== []) {
            $findings[] = self::finding('info', 'Aktive Mitarbeiter ohne Kostensatz', $employees);
        }
        return [$checked, $findings];
    }

    /** @return array{0:int,1:list<array<string,mixed>>} */
    private function approvals(): array
    {
        $checked = (int) $this->pdo->query('SELECT COUNT(*) FROM time_submissions')->fetchColumn();
        $overlap = $this->column("SELECT e.display_name || ' ' || a.from_date || '–' || a.to_date FROM time_submissions a JOIN time_submissions b
            ON a.employee_id = b.employee_id AND a.id < b.id AND a.status IN ('submitted', 'approved') AND b.status IN ('submitted', 'approved')
            AND a.period_type = b.period_type AND a.from_date <= b.to_date AND b.from_date <= a.to_date
            JOIN employees e ON e.id = a.employee_id");
        return [$checked, $overlap === [] ? [] : [self::finding('warning', 'Überschneidende eingereichte bzw. freigegebene Zeiträume desselben Mitarbeiters', $overlap)]];
    }

    // ---------------------------------------------------------------- Dokumente

    /**
     * Festgeschriebene Vorgänge ohne archiviertes Original (PDF-001). Seit Phase 5.9.4 entsteht das Original beim
     * Festschreiben; fehlt es, handelt es sich um Altbestand (Original entsteht beim ersten Abruf, gekennzeichnet).
     *
     * @return array{0:int,1:list<array<string,mixed>>}
     */
    private function originals(): array
    {
        $queries = [
            'Aufmaß' => "SELECT measurement_number FROM measurements m WHERE m.status = 'completed'
                AND NOT EXISTS (SELECT 1 FROM generated_documents d WHERE d.document_type = 'measurement' AND d.entity_id = m.id)",
            'Rapport' => "SELECT report_number FROM work_reports w WHERE w.status <> 'draft'
                AND NOT EXISTS (SELECT 1 FROM generated_documents d WHERE d.document_type = 'work_report' AND d.entity_id = w.id)",
            'Leistungsaufstellung' => "SELECT billing_number FROM billings b WHERE b.origin = 'prepared' AND b.status IN ('prepared', 'booked')
                AND b.kind IN ('" . implode("', '", BillingService::STATEMENT_KINDS) . "') AND b.order_id IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM generated_documents d WHERE d.document_type = 'billing' AND d.entity_id = b.id)",
        ];
        $checked = 0;
        $findings = [];
        foreach ($queries as $label => $sql) {
            $missing = $this->column($sql);
            $checked++;
            if ($missing !== []) {
                $findings[] = self::finding('info', $label . ': festgeschrieben ohne archiviertes Original (Altbestand; wird beim ersten Abruf als „nacherzeugt“ gekennzeichnet erzeugt)', $missing);
            }
        }
        $orphans = (int) $this->pdo->query("SELECT COUNT(*) FROM generated_documents d WHERE
            (d.document_type = 'measurement' AND NOT EXISTS (SELECT 1 FROM measurements m WHERE m.id = d.entity_id))
            OR (d.document_type = 'work_report' AND NOT EXISTS (SELECT 1 FROM work_reports w WHERE w.id = d.entity_id))
            OR (d.document_type = 'billing' AND NOT EXISTS (SELECT 1 FROM billings b WHERE b.id = d.entity_id))")->fetchColumn();
        if ($orphans > 0) {
            $findings[] = self::finding('warning', 'Archivierte Originale ohne zugehörigen Vorgang', [], $orphans);
        }
        return [$checked, $findings];
    }

    /** Dateien gegen ihre Referenzprüfsummen (documents:verify). @return array{0:int,1:list<array<string,mixed>>} */
    private function archiveFiles(): array
    {
        if ($this->archive === null) {
            return [0, []];
        }
        $problems = [];
        $counts = $this->archive->verifyAll(null, static function (array $entry, string $status) use (&$problems): void {
            $problems[$status][] = $entry['type'] . ' ' . $entry['number'];
        });
        $findings = [];
        foreach ($problems as $status => $references) {
            // Ohne Referenzprüfsumme: Altbestand vor Phase 5.7.5 (bekannte Einschränkung), nie nachträglich berechnet.
            $findings[] = self::finding($status === \App\Domain\Document\DocumentIntegrity::NO_REFERENCE ? 'info' : 'error',
                'Archivdatei: ' . (\App\Domain\Document\DocumentIntegrity::LABELS[$status] ?? $status) . ' (Details: php bin/console documents:verify)', $references);
        }
        return [(int) $counts['checked'], $findings];
    }

    // ---------------------------------------------------------------- Hilfen

    /** @return list<string> */
    private function column(string $sql): array
    {
        return array_map('strval', $this->pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<string> */
    private function tables(): array
    {
        return $this->column("SELECT name FROM sqlite_master WHERE type = 'table'");
    }

    /** @param list<string> $references @return array{severity:string,message:string,count:int,references:list<string>} */
    private static function finding(string $severity, string $message, array $references, ?int $count = null): array
    {
        return ['severity' => $severity, 'message' => $message, 'count' => $count ?? count($references),
            'references' => array_slice(array_values($references), 0, self::MAX_REFERENCES)];
    }
}
