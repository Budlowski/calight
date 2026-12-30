<?php

declare(strict_types=1);

namespace App\Application;

use App\Infrastructure\Pdf\PdfNumberFormatter;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use Brick\Math\BigDecimal;
use DateTimeImmutable;
use Throwable;

/**
 * PDF eines Tagesberichts zur internen Dokumentation.
 *
 * Enthält Tätigkeiten, Arbeitszeiten (ohne Kostensätze und Lohnkosten),
 * Bemerkungen und JPEG-Fotos in verkleinerter Darstellung; die Originaldateien
 * bleiben unverändert. Materialanforderungen sind interne Vorgänge und nicht
 * Bestandteil des Dokuments. Festgeschriebene Berichte liefern ihr archiviertes PDF
 * (DailyReportService::approve); andere Stände werden als Vorschau mit Wasserzeichen erzeugt.
 */
final readonly class DailyReportPdfService
{
    public function __construct(private DailyReportService $reports, private DocumentSettingsRepository $settings)
    {
    }

    /**
     * Festgeschrieben: archiviertes PDF der aktuellen Revision (unverändert). Sonst Vorschau des
     * gespeicherten Stands mit Wasserzeichen.
     *
     * @param array<string,mixed> $actor
     * @return array{pdf:string,fileName:string}
     */
    public function pdf(string $id, array $actor, ?string $layout = null): array
    {
        $report = $this->reports->detail($id, $actor);
        if ($report['status'] === 'approved' && ($report['currentStatementId'] ?? null) !== null) {
            return $this->reports->statementPdf($id, (string) $report['currentStatementId'], $actor);
        }
        $watermark = ['draft' => 'ENTWURF', 'submitted' => 'EINGEREICHT', 'reopened' => 'IN KORREKTUR', 'cancelled' => 'STORNIERT'][$report['status']] ?? null;
        return self::render($report, $this->settings->get(), fn (string $attachmentId): ?string => $this->contents($id, $attachmentId, $actor), $watermark, null, $layout);
    }

    /** Platzhalter für fehlende oder nicht lesbare Bilddateien. */
    public const MISSING_IMAGE = 'Bilddatei nicht verfügbar';

    /**
     * Gemeinsamer Renderer für Vorschau und Archiv (ohne Kostensätze).
     *
     * @param array<string,mixed> $report Berichtsdetail bzw. gespeicherter Datenstand
     * @param array<string,mixed> $settings Dokumenteinstellungen
     * @param callable(string):?string $photo JPEG-Inhalt eines Anhangs
     * @return array{pdf:string,fileName:string}
     */
    public static function render(array $report, array $settings, callable $photo, ?string $watermark, ?int $revision, ?string $layout = null): array
    {
        $numbers = new PdfNumberFormatter();
        $date = (new DateTimeImmutable((string) $report['report_date']))->format('d.m.Y');
        $pdf = new LetterheadPdf($settings, $watermark, 'daily_report', $layout);
        $title = trim((string) $report['title']);
        $orderTitle = $report['order_id'] !== null ? trim((string) ($report['order_title'] ?? '')) : '';
        // Wie beim Rapport (Phase 5.7.4): Der Informationsblock nennt nur Nummern, Titel und Bezeichnungen
        // stehen als Projektüberschrift bzw. im Angabenblock. Fehlende Angaben entfallen (keine künstlichen Nummern).
        $pdf->begin(
            'Tagesbericht',
            $title !== '' ? $title : ($orderTitle !== '' ? $orderTitle : 'Interne Dokumentation vom ' . $date),
            // Ohne Kunde kein Empfängerblock (leere Zeilen entfallen im Briefbogen).
            $report['customer_id'] !== null ? [(string) $report['customer_name'], ...array_map('strval', (array) ($report['customer_address_lines'] ?? []))] : [],
            array_values(array_filter([
                ['Berichtsdatum', $date],
                $revision !== null ? ['Revision', (string) $revision] : null,
                ['Kunden-Nr.', (string) ($report['customer_number'] ?? '')],
                // Primär das Kostenziel (Auftrag ODER Kostenstelle), dann das Objekt.
                $report['order_id'] !== null ? ['Auftrag', (string) $report['order_number']] : null,
                ($report['cost_center_id'] ?? null) !== null ? ['Kostenstelle', (string) $report['cost_center_number']] : null,
                $report['object_id'] !== null && trim((string) ($report['object_number'] ?? '')) !== '' ? ['Objekt', (string) $report['object_number']] : null,
            ])),
        );
        $pdf->facts([
            ['Auftrag', $orderTitle],
            ['Kostenstelle', ($report['cost_center_id'] ?? null) !== null ? trim((string) ($report['cost_center_name'] ?? '')) : ''],
            ['Objekt', $report['object_id'] !== null ? trim((string) ($report['object_name'] ?? '')) : ''],
            ['Erstellt von', (string) ($report['creator_name'] ?? '')],
        ], true);

        $pdf->section('Tätigkeiten');
        $pdf->paragraph(trim((string) $report['activities']) !== '' ? (string) $report['activities'] : '–');

        if ($report['entries'] !== []) {
            $total = BigDecimal::zero();
            $rows = [];
            foreach ($report['entries'] as $entry) {
                $total = $total->plus((string) $entry['duration_hours']);
                $rows[] = ['cells' => [
                    (string) $entry['employee_name'],
                    (new DateTimeImmutable((string) $entry['work_date']))->format('d.m.Y'),
                    (string) ($entry['description'] ?? ''),
                    $numbers->quantity((string) $entry['duration_hours']) . ' h',
                ]];
            }
            $rows[] = ['cells' => ['Summe', '', '', $numbers->quantity((string) $total) . ' h'], 'bold' => true];
            $pdf->section('Arbeitszeiten');
            $pdf->table([
                // RC-057: Mitarbeiter einzeilig; eine durchgehend leere Tätigkeitsspalte entfällt.
                ['label' => 'Mitarbeiter', 'width' => 150],
                ['label' => 'Datum', 'width' => 65],
                ['label' => 'Tätigkeit', 'width' => 220, 'wrap' => 50, 'optional' => true],
                ['label' => 'Stunden', 'width' => 70, 'align' => 'right'],
            ], $rows);
        }

        if (trim((string) $report['notes']) !== '') {
            $pdf->section('Bemerkungen');
            $pdf->paragraph((string) $report['notes']);
        }

        // Fotos (JPEG und PNG) als zweispaltiges Raster mit Rahmen und Titel; übrige Anhänge nur namentlich.
        $others = [];
        $photos = [];
        foreach ($report['attachments'] as $attachment) {
            if (!in_array($attachment['mimeType'], ['image/jpeg', 'image/png'], true)) {
                $others[] = (string) $attachment['name'];
                continue;
            }
            $photos[] = ['data' => $photo((string) $attachment['id']), 'caption' => (string) $attachment['name'],
                'note' => isset($attachment['createdAt']) ? 'Hochgeladen am ' . (new DateTimeImmutable((string) $attachment['createdAt']))->format('d.m.Y') : ''];
        }
        if ($photos !== []) {
            $pdf->section('Fotos', $pdf->photoGridKeep($photos));
            foreach ($pdf->photoGrid($photos) as $failed) {
                // Fehlende oder nicht lesbare Bilddatei: sichtbarer Platzhalter statt stillem Weglassen (Systemaudit F-13).
                error_log(sprintf('Calight: Bilddatei für Tagesbericht %s, Anhang %s nicht verfügbar oder nicht lesbar.', (string) ($report['id'] ?? ''), $failed));
            }
        }
        if ($others !== []) {
            $pdf->section('Weitere Anhänge');
            $pdf->paragraph(implode("\n", $others) . "\n\nDiese Anhänge sind in Calight beim Bericht hinterlegt und nicht im PDF eingebettet.", null, false, '.35 .4 .45');
        }

        $fileName = 'Tagesbericht_' . str_replace('-', '', (string) $report['report_date']) . '_' . preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) ($report['order_number'] ?? $report['cost_center_number'] ?? 'intern')) . ($revision !== null ? '_Rev' . $revision : '') . '.pdf';
        return ['pdf' => $pdf->output(), 'fileName' => $fileName];
    }

    /** @param array<string,mixed> $actor */
    private function contents(string $reportId, string $attachmentId, array $actor): ?string
    {
        try {
            $file = $this->reports->attachmentFile($reportId, $attachmentId, $actor);
            $contents = file_get_contents($file['path']);
            return $contents === false ? null : $contents;
        } catch (Throwable) {
            return null;
        }
    }
}
