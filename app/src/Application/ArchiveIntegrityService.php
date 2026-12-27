<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Document\DocumentIntegrity;
use Generator;
use PDO;

/**
 * Übersicht und Prüfung aller dauerhaft archivierten Originale (Phase 5.7.5).
 *
 * Es gibt keine eigene Archivinfrastruktur: Jede Quelle ist eine vorhandene Tabelle mit Speicherpfad und
 * Referenzprüfsumme (SHA-256 der vollständigen Dateibytes, bei der Archivierung berechnet). Die Prüfung ist
 * ausschließlich lesend, arbeitet Eintrag für Eintrag (Datenbankcursor, blockweises Hashing) und gibt weder
 * Inhalte noch Speicherpfade aus.
 *
 * Nicht Gegenstand: Entwürfe, Vorschauen, Muster, einmalige Ausgaben in abweichender Vorlage (nie archiviert)
 * sowie Fotos und allgemeine Anhänge (keine verbindlichen Originale).
 */
final readonly class ArchiveIntegrityService
{
    /** Dokumentarten der Archivprüfung (Filter des CLI-Befehls). */
    public const TYPES = [
        'offer' => 'Angebot',
        'change_order' => 'Nachtrag',
        'measurement' => 'Aufmaß',
        'work_report' => 'Rapport',
        'work_report_evidence' => 'Rapport-Bestätigungsnachweis',
        'daily_report' => 'Tagesbericht',
        'time_statement' => 'Stundennachweis',
        'purchase_order' => 'Bestellung',
        'purchase_document' => 'Bestellbeleg (hochgeladen)',
        'service_statement' => 'Leistungsaufstellung',
        'invoice' => 'Rechnung bzw. Korrekturbeleg',
        'external_invoice' => 'Rechnungs-PDF (hochgeladen)',
    ];

    public function __construct(private PDO $pdo, private string $documentsPath, private string $offersPath)
    {
    }

    /**
     * Alle archivierten Originale, optional einer Dokumentart.
     *
     * @return Generator<array{type:string,archiveId:string,number:string,createdAt:string,createdBy:?string,path:?string,sha256:?string}>
     */
    public function entries(?string $type = null): Generator
    {
        $wanted = static fn (string $candidate): bool => $type === null || $type === $candidate;
        if ($wanted('offer') || $wanted('change_order')) {
            $rows = $this->pdo->query("SELECT id, document_type, offer_number AS number, revision_number, submitted_pdf_relative_path,
                submitted_pdf_sha256, submitted_at FROM offers WHERE submitted_pdf_relative_path IS NOT NULL OR submitted_pdf_sha256 IS NOT NULL ORDER BY submitted_at, id");
            foreach ($rows as $row) {
                $kind = $row['document_type'] === 'change_order' ? 'change_order' : 'offer';
                if ($wanted($kind)) {
                    yield $this->entry($kind, 'offers:' . $row['id'], (string) $row['number'] . ((int) $row['revision_number'] > 0 ? ' Rev. ' . $row['revision_number'] : ''),
                        (string) $row['submitted_at'], null, $this->offerPath($row['submitted_pdf_relative_path']), $row['submitted_pdf_sha256']);
                }
            }
        }
        if ($wanted('measurement') || $wanted('work_report') || $wanted('service_statement') || $wanted('invoice')) {
            $rows = $this->pdo->query("SELECT g.id, g.document_type, g.file_name, g.storage_path, g.sha256, g.created_at, g.created_by_user_id,
                    i.invoice_number, m.measurement_number, w.report_number, b.billing_number
                FROM generated_documents g
                LEFT JOIN billing_invoices i ON i.document_id = g.id
                LEFT JOIN measurements m ON g.document_type = 'measurement' AND m.id = g.entity_id
                LEFT JOIN work_reports w ON g.document_type = 'work_report' AND w.id = g.entity_id
                LEFT JOIN billings b ON g.document_type = 'billing' AND b.id = g.entity_id
                ORDER BY g.created_at, g.id");
            foreach ($rows as $row) {
                [$kind, $number] = match ((string) $row['document_type']) {
                    'measurement' => ['measurement', (string) $row['measurement_number']],
                    'work_report' => ['work_report', (string) $row['report_number']],
                    default => $row['invoice_number'] !== null ? ['invoice', (string) $row['invoice_number']] : ['service_statement', (string) $row['billing_number']],
                };
                if ($wanted($kind)) {
                    yield $this->entry($kind, 'generated_documents:' . $row['id'], $number . ' · ' . $row['file_name'], (string) $row['created_at'],
                        $row['created_by_user_id'], $this->documentPath($row['storage_path']), $row['sha256']);
                }
            }
        }
        if ($wanted('work_report_evidence')) {
            $rows = $this->pdo->query('SELECT id, report_number, confirmation_evidence_path, confirmation_evidence_sha256, confirmed_at, confirmation_recorded_by_user_id
                FROM work_reports WHERE confirmation_evidence_path IS NOT NULL ORDER BY confirmed_at, id');
            foreach ($rows as $row) {
                yield $this->entry('work_report_evidence', 'work_reports.confirmation_evidence:' . $row['id'], (string) $row['report_number'], (string) $row['confirmed_at'],
                    $row['confirmation_recorded_by_user_id'], $this->documentPath($row['confirmation_evidence_path']), $row['confirmation_evidence_sha256']);
            }
        }
        if ($wanted('daily_report')) {
            $rows = $this->pdo->query('SELECT s.id, s.revision, s.storage_path, s.sha256, s.created_at, s.created_by_user_id, r.report_date
                FROM daily_report_statements s JOIN daily_reports r ON r.id = s.report_id ORDER BY s.created_at, s.id');
            foreach ($rows as $row) {
                yield $this->entry('daily_report', 'daily_report_statements:' . $row['id'], (string) $row['report_date'] . ' Rev. ' . $row['revision'], (string) $row['created_at'],
                    $row['created_by_user_id'], $this->documentPath($row['storage_path']), $row['sha256']);
            }
        }
        if ($wanted('time_statement')) {
            // Bewusst ohne Mitarbeitername: Zeitraum, Revision und Archiv-ID genügen zur Zuordnung.
            $rows = $this->pdo->query('SELECT id, period_type, period_key, revision, storage_path, sha256, created_at, created_by_user_id FROM time_statements ORDER BY created_at, id');
            foreach ($rows as $row) {
                yield $this->entry('time_statement', 'time_statements:' . $row['id'], ($row['period_type'] === 'week' ? 'Woche ' : 'Monat ') . $row['period_key'] . ' Rev. ' . $row['revision'],
                    (string) $row['created_at'], $row['created_by_user_id'], $this->documentPath($row['storage_path']), $row['sha256']);
            }
        }
        if ($wanted('purchase_order') || $wanted('purchase_document')) {
            $rows = $this->pdo->query('SELECT d.id, d.kind, d.revision, d.storage_path, d.sha256, d.created_at, d.uploaded_by_user_id, p.order_number
                FROM purchase_order_documents d JOIN purchase_orders p ON p.id = d.purchase_order_id ORDER BY d.created_at, d.id');
            foreach ($rows as $row) {
                $kind = $row['kind'] === 'own_order' ? 'purchase_order' : 'purchase_document';
                if ($wanted($kind)) {
                    yield $this->entry($kind, 'purchase_order_documents:' . $row['id'], (string) $row['order_number'] . ($row['revision'] !== null ? ' Fassung ' . $row['revision'] : ''),
                        (string) $row['created_at'], $row['uploaded_by_user_id'], $this->documentPath($row['storage_path']), $row['sha256']);
                }
            }
        }
        if ($wanted('external_invoice')) {
            $rows = $this->pdo->query('SELECT f.id, f.storage_path, f.sha256, f.created_at, f.uploaded_by_user_id, f.status, b.billing_number, b.external_number
                FROM billing_files f JOIN billings b ON b.id = f.billing_id ORDER BY f.created_at, f.id');
            foreach ($rows as $row) {
                yield $this->entry('external_invoice', 'billing_files:' . $row['id'], trim((string) ($row['external_number'] ?? '') . ' · ' . $row['billing_number'], ' ·')
                    . ($row['status'] === 'replaced' ? ' (ersetzt)' : ''), (string) $row['created_at'], $row['uploaded_by_user_id'], $this->documentPath($row['storage_path']), $row['sha256']);
            }
        }
    }

    /**
     * Gesamtprüfung (nur lesend). Auffälligkeiten werden je Eintrag gemeldet.
     *
     * @param callable(array<string,mixed>,string):void|null $onIssue
     * @return array<string,int> Anzahl je Status und „checked“
     */
    public function verifyAll(?string $type = null, ?callable $onIssue = null): array
    {
        $counts = ['checked' => 0] + array_fill_keys(array_keys(DocumentIntegrity::LABELS), 0);
        foreach ($this->entries($type) as $entry) {
            $status = $this->status($entry);
            $counts['checked']++;
            $counts[$status]++;
            if ($status !== DocumentIntegrity::VERIFIED && $onIssue !== null) {
                $onIssue($entry, $status);
            }
        }
        return $counts;
    }

    /** @param array{path:?string,sha256:?string} $entry */
    public function status(array $entry): string
    {
        if ($entry['path'] === null) {
            return DocumentIntegrity::ERROR;
        }
        return DocumentIntegrity::check($entry['path'], $entry['sha256']);
    }

    /**
     * Archivierte Originale zu einem Eintrag der Dokumentenübersicht (gezielt, ohne Gesamtdurchlauf).
     * Die Berechtigung prüft der Aufrufer über die Übersicht; $priced=false blendet das bewertete Aufmaß aus.
     *
     * @return list<array{type:string,archiveId:string,number:string,createdAt:string,createdBy:?string,path:?string,sha256:?string}>
     */
    public function entriesFor(string $overviewId, bool $priced = true): array
    {
        [$kind, $id] = explode(':', $overviewId, 2) + [1 => ''];
        $one = function (string $sql, callable $map) use ($id): array {
            $statement = $this->pdo->prepare($sql);
            $statement->execute(['id' => $id]);
            return array_map($map, $statement->fetchAll(PDO::FETCH_ASSOC));
        };
        return match ($kind) {
            'offer' => $one('SELECT id, document_type, offer_number, submitted_pdf_relative_path, submitted_pdf_sha256, submitted_at FROM offers WHERE id = :id AND submitted_pdf_relative_path IS NOT NULL',
                fn (array $r): array => $this->entry($r['document_type'] === 'change_order' ? 'change_order' : 'offer', 'offers:' . $r['id'], (string) $r['offer_number'], (string) $r['submitted_at'],
                    null, $this->offerPath($r['submitted_pdf_relative_path']), $r['submitted_pdf_sha256'])),
            'purchase' => $one('SELECT id, kind, storage_path, sha256, created_at, uploaded_by_user_id FROM purchase_order_documents WHERE id = :id',
                fn (array $r): array => $this->entry($r['kind'] === 'own_order' ? 'purchase_order' : 'purchase_document', 'purchase_order_documents:' . $r['id'], '', (string) $r['created_at'],
                    $r['uploaded_by_user_id'], $this->documentPath($r['storage_path']), $r['sha256'])),
            'billing' => $one('SELECT id, storage_path, sha256, created_at, uploaded_by_user_id FROM billing_files WHERE id = :id',
                fn (array $r): array => $this->entry('external_invoice', 'billing_files:' . $r['id'], '', (string) $r['created_at'], $r['uploaded_by_user_id'], $this->documentPath($r['storage_path']), $r['sha256'])),
            'work-report', 'measurement' => array_values(array_filter($one("SELECT id, file_name, storage_path, sha256, created_at, created_by_user_id FROM generated_documents
                    WHERE document_type = '" . ($kind === 'measurement' ? 'measurement' : 'work_report') . "' AND entity_id = :id ORDER BY created_at, id",
                fn (array $r): array => $this->entry($kind === 'measurement' ? 'measurement' : 'work_report', 'generated_documents:' . $r['id'], (string) $r['file_name'], (string) $r['created_at'],
                    $r['created_by_user_id'], $this->documentPath($r['storage_path']), $r['sha256'])),
                // Ohne kaufmännisches Recht nur der Aufmaßnachweis ohne Preise.
                static fn (array $e): bool => $priced || $kind !== 'measurement' || str_starts_with($e['number'], 'Aufmassnachweis_'))),
            'work-report-evidence' => $one('SELECT id, confirmation_evidence_path, confirmation_evidence_sha256, confirmed_at, confirmation_recorded_by_user_id FROM work_reports WHERE id = :id AND confirmation_evidence_path IS NOT NULL',
                fn (array $r): array => $this->entry('work_report_evidence', 'work_reports.confirmation_evidence:' . $r['id'], '', (string) $r['confirmed_at'],
                    $r['confirmation_recorded_by_user_id'], $this->documentPath($r['confirmation_evidence_path']), $r['confirmation_evidence_sha256'])),
            'daily-report-statement' => $one('SELECT id, storage_path, sha256, created_at, created_by_user_id FROM daily_report_statements WHERE id = :id',
                fn (array $r): array => $this->entry('daily_report', 'daily_report_statements:' . $r['id'], '', (string) $r['created_at'], $r['created_by_user_id'], $this->documentPath($r['storage_path']), $r['sha256'])),
            'time-statement' => $one('SELECT id, storage_path, sha256, created_at, created_by_user_id FROM time_statements WHERE id = :id',
                fn (array $r): array => $this->entry('time_statement', 'time_statements:' . $r['id'], '', (string) $r['created_at'], $r['created_by_user_id'], $this->documentPath($r['storage_path']), $r['sha256'])),
            default => [],
        };
    }

    /** Ein Eintrag über seine Archiv-ID (z. B. „generated_documents:<id>“). @return array<string,mixed>|null */
    public function find(string $archiveId, string $type): ?array
    {
        foreach ($this->entries($type) as $entry) {
            if ($entry['archiveId'] === $archiveId) {
                return $entry;
            }
        }
        return null;
    }

    /** @return array{type:string,archiveId:string,number:string,createdAt:string,createdBy:?string,path:?string,sha256:?string} */
    private function entry(string $type, string $archiveId, string $number, string $createdAt, mixed $createdBy, ?string $path, mixed $sha256): array
    {
        return ['type' => $type, 'archiveId' => $archiveId, 'number' => trim($number), 'createdAt' => $createdAt,
            'createdBy' => $createdBy !== null ? (string) $createdBy : null, 'path' => $path, 'sha256' => $sha256 !== null && $sha256 !== '' ? (string) $sha256 : null];
    }

    /** Absoluter Pfad einer Datei der Dokumentenablage; ungültige Pfade gelten als technischer Prüffehler. */
    private function documentPath(mixed $relative): ?string
    {
        if (!is_string($relative) || $relative === '') {
            return null;
        }
        try {
            return (new \App\Infrastructure\Persistence\AttachmentStore($this->documentsPath))->absolute($relative);
        } catch (\RuntimeException) {
            return null;
        }
    }

    private function offerPath(mixed $relative): ?string
    {
        if (!is_string($relative) || $relative === '' || str_contains($relative, '..') || str_starts_with($relative, '/') || str_contains($relative, "\0")) {
            return null;
        }
        return rtrim($this->offersPath, '/') . '/' . $relative;
    }
}
