<?php

declare(strict_types=1);

namespace App\Application;

use App\Infrastructure\Pdf\PdfNumberFormatter;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use Brick\Math\BigDecimal;
use DateTimeImmutable;

/**
 * Kundenfähiges PDF des eingereichten Leistungsnachweises eines Rapports.
 *
 * Enthält ausschließlich den Leistungsnachweis (Arbeiten, Stunden, Material,
 * Bemerkungen) und die Kundenbestätigung – niemals kaufmännische Positionen,
 * Verkaufspreise oder interne Kosten. Eingereichte Stände werden archiviert:
 * Für denselben Nachweis- und Bestätigungsstand wird stets dieselbe Datei
 * ausgeliefert. Entwürfe werden nur als Vorschau mit Wasserzeichen erzeugt.
 */
final readonly class WorkReportPdfService
{
    private const KIND_NOTES = [
        'signature' => 'Digital vor Ort unterschrieben',
        'returned_document' => 'Unterschriebenes Dokument zurückerhalten',
        'manual' => 'Bestätigung manuell dokumentiert (ohne gespeicherten Unterschriftsnachweis)',
    ];

    public function __construct(
        private WorkReportService $reports,
        private DocumentSettingsRepository $settings,
        private DocumentArchive $archive,
        private bool $markLateOriginals = false,
    ) {
    }

    /**
     * @param array<string,mixed> $actor
     * @return array{pdf:string,fileName:string}
     */
    public function pdf(string $id, array $actor, ?string $layout = null): array
    {
        $report = $this->reports->detail($id, $actor);
        if ($report['status'] === 'draft') {
            return ['pdf' => $this->render($report, null, 'ENTWURF', $layout), 'fileName' => 'Rapport_Entwurf.pdf'];
        }
        $signature = $report['confirmationKind'] === 'signature' ? $this->reports->confirmationEvidence($id, $actor)['contents'] : null;
        $state = self::state($report, $signature);
        $fileName = self::fileName($report);
        if ($layout !== null) {
            // Einmalige Ausgabe in abweichender Vorlage: nicht archiviert, das Original bleibt unverändert.
            return ['pdf' => $this->render($report, $signature, null, $layout), 'fileName' => PdfTemplates::variantFileName($fileName, $layout)];
        }
        $document = $this->archive->fetchOrCreate('work_report', $id, $state, $fileName, fn (): string => $this->render($report, $signature, $this->markLateOriginals ? FinalizationArchive::LATE_MARK : null), (string) $actor['id']);
        return ['pdf' => $document['pdf'], 'fileName' => $document['fileName']];
    }

    /**
     * Original des eingereichten bzw. bestätigten Stands für die Archivierung beim Festschreiben (PDF-001):
     * gleicher Stand und Dateiname wie beim Abruf. Entwürfe haben kein Original.
     *
     * @param array<string,mixed> $actor
     * @return list<array{state:string,fileName:string,render:callable():string}>
     */
    public function originals(string $id, array $actor): array
    {
        $report = $this->reports->detail($id, $actor);
        if ($report['status'] === 'draft') {
            return [];
        }
        $signature = $report['confirmationKind'] === 'signature' ? $this->reports->confirmationEvidence($id, $actor)['contents'] : null;
        return [['state' => self::state($report, $signature), 'fileName' => self::fileName($report), 'render' => fn (): string => $this->render($report, $signature, null)]];
    }

    /** Ausgegebener Stand = eingereichter Nachweis + Bestätigungsstand. @param array<string,mixed> $report */
    private static function state(array $report, ?string $signature): string
    {
        return hash('sha256', json_encode([
            $report['submittedSha256'], $report['confirmationStatus'], $report['confirmationKind'],
            $report['confirmedByName'], $report['confirmedAt'], $signature !== null ? hash('sha256', $signature) : null,
        ], JSON_THROW_ON_ERROR));
    }

    /** @param array<string,mixed> $report */
    private static function fileName(array $report): string
    {
        return 'Rapport_' . preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) $report['reportNumber']) . ($report['confirmationStatus'] === 'confirmed' ? '_bestaetigt' : '') . '.pdf';
    }

    /** @param array<string,mixed> $report */
    public function render(array $report, ?string $signature, ?string $watermark, ?string $layout = null): string
    {
        $numbers = new PdfNumberFormatter();
        $pdf = new LetterheadPdf($this->settings->get(), $watermark, 'work_report', $layout);
        $pdf->sectionTopSpacing(8);
        // Phase 5.7.4: Im Informationsblock nur Nummern und Daten; die Auftragsbezeichnung steht als Projektüberschrift
        // unter der Dokumentart, Objekt, Einsatzort und Ansprechpartner kompakt im Inhalt. Die Rapportnummer steht
        // nur einmal (im Informationsblock).
        $location = trim((string) ($report['workLocation'] ?? ''));
        // Historische Rapporte (Positionen ohne eigenes Datum) behalten ihr Leistungsdatum im Kopf;
        // neue Rapporte zeigen das Einreichungsdatum und das Leistungsdatum je Stundenposition.
        $dated = $report['labor'] !== [] && array_filter($report['labor'], static fn (array $row): bool => ($row['workDate'] ?? null) === null) === [];
        $period = $dated ? '' : self::date((string) $report['workDate']) . ($report['workDateTo'] ? ' – ' . self::date((string) $report['workDateTo']) : '');
        $pdf->begin(
            'Rapport – Leistungsnachweis',
            $report['orderId'] ? (string) $report['orderTitle'] : ($report['reportNumber'] ? '' : 'Entwurf, noch nicht eingereicht'),
            [(string) $report['customerName'], ...array_map('trim', explode(',', (string) ($report['customerAddress'] ?? '')))],
            [
                ['Rapport-Nr.', (string) ($report['reportNumber'] ?? '')],
                ['Eingereicht am', $report['submittedAt'] ? self::localDate((string) $report['submittedAt']) : ''],
                ['Leistungsdatum', $period],
                ['Kunden-Nr.', (string) ($report['customerNumber'] ?? '')],
                ['Auftrag', $report['orderId'] ? (string) $report['orderNumber'] : ''],
                ['Objekt', (string) ($report['objectNumber'] ?? '')],
            ],
        );
        $pdf->facts([
            ['Objekt', trim((string) ($report['objectName'] ?? ''))],
            ['Einsatzort', $location],
            ['Ansprechpartner', (string) ($report['contactPerson'] ?? '')],
        ]);
        $pdf->section('Ausgeführte Arbeiten');
        $pdf->paragraph(trim((string) $report['description']) !== '' ? (string) $report['description'] : '–');

        if ($report['labor'] !== []) {
            $pdf->section('Arbeitsstunden');
            $total = BigDecimal::zero();
            $rows = [];
            // Die Spalte „Tätigkeit“ erscheint nur, wenn mindestens eine Zeile eine Tätigkeit enthält.
            $withActivity = array_filter($report['labor'], static fn (array $row): bool => trim((string) ($row['activity'] ?? '')) !== '') !== [];
            $text = static fn (mixed $value): string => trim((string) ($value ?? '')) !== '' ? (string) $value : '–';
            // Nach Leistungsdatum ordnen; innerhalb eines Tages bleibt die erfasste Reihenfolge (stabile Sortierung).
            $labor = $report['labor'];
            if ($dated) {
                usort($labor, static fn (array $a, array $b): int => strcmp((string) $a['workDate'], (string) $b['workDate']));
            }
            foreach ($labor as $row) {
                $total = $total->plus((string) $row['hours']);
                $cells = $dated ? [self::date((string) $row['workDate'])] : [];
                $cells = [...$cells, (string) $row['workerName'], $text($row['laborItemName'] ?? '')];
                if ($withActivity) {
                    $cells[] = $text($row['activity'] ?? '');
                }
                $cells[] = $numbers->quantity((string) $row['hours']) . ' h';
                $rows[] = ['cells' => $cells];
            }
            // RC-056: Namen einzeilig in passender Breite (die Textspalten geben Platz ab); eine durchgehend leere
            // Tätigkeitsart entfällt, ihre Breite erhält die Tätigkeit.
            $columns = $withActivity ? [
                ['label' => 'Mitarbeiter', 'width' => 120],
                ['label' => 'Tätigkeitsart', 'width' => 110, 'wrap' => 24, 'optional' => true],
                ['label' => 'Tätigkeit', 'width' => 205, 'wrap' => 44],
                ['label' => 'Stunden', 'width' => 70, 'align' => 'right'],
            ] : [
                ['label' => 'Mitarbeiter', 'width' => 180],
                ['label' => 'Tätigkeitsart', 'width' => 255, 'wrap' => 55],
                ['label' => 'Stunden', 'width' => 70, 'align' => 'right'],
            ];
            if ($dated) {
                // Datumsspalte vorn; die Breite wird der ersten Textspalte entnommen (Gesamtbreite unverändert).
                $textIndex = $withActivity ? 2 : 1;
                $columns[$textIndex]['width'] -= 65;
                array_unshift($columns, ['label' => 'Datum', 'width' => 65]);
            }
            $sum = array_fill(0, count($columns), '');
            $sum[0] = 'Summe';
            $sum[count($columns) - 1] = $numbers->quantity((string) $total) . ' h';
            $rows[] = ['cells' => $sum, 'bold' => true];
            $pdf->table($columns, $rows);
        }

        if ($report['materials'] !== []) {
            $pdf->section('Material und sonstige Leistungen');
            $pdf->table([
                ['label' => 'Menge', 'width' => 70, 'align' => 'right', 'pad' => 14],
                ['label' => 'Einheit', 'width' => 60],
                ['label' => 'Bezeichnung', 'width' => 375, 'wrap' => 85],
            ], array_map(static fn (array $row): array => ['cells' => [$numbers->quantity((string) $row['quantity']), (string) $row['unit'], (string) $row['description']]], $report['materials']));
        }

        if (trim((string) $report['notes']) !== '') {
            $pdf->section('Bemerkungen');
            $pdf->paragraph((string) $report['notes']);
        }

        $statement = self::confirmationStatement($report['reportNumber'] ? (string) $report['reportNumber'] : null);
        $confirmed = $report['confirmationStatus'] === 'confirmed';
        $note = '';
        if ($confirmed) {
            // Name und Zeitpunkt stehen im Unterschriftsfeld; der Hinweis nennt nur die Art der Bestätigung.
            $note = (self::KIND_NOTES[(string) $report['confirmationKind']] ?? 'Bestätigt') . '.';
        }
        $pdf->confirmationBlock($statement, [
            // Die Prüfsumme bildet die eingereichten Nachweisdaten ab (fachlicher Stand), nicht die PDF-Datei.
            'checksum' => (string) ($report['submittedSha256'] ?? ''),
            'checksumLabel' => 'Prüfsumme der eingereichten Nachweisdaten' . ($report['reportNumber'] ? ' zu Rapport ' . $report['reportNumber'] : '') . ' (SHA-256)',
            'signature' => $signature,
            'signatureExpected' => $confirmed && $report['confirmationKind'] === 'signature',
            'name' => $confirmed ? (string) $report['confirmedByName'] : '',
            'date' => $confirmed ? self::dateTime((string) $report['confirmedAt']) : '',
            'note' => $note,
        ]);
        return $pdf->output();
    }

    /**
     * Bestätigungstext – identisch auf der Unterschriftsseite und im PDF.
     *
     * @return list<string>
     */
    public static function confirmationStatement(?string $reportNumber): array
    {
        return [
            'Mit der Unterschrift wird bestätigt, dass die in diesem Leistungsnachweis beschriebenen Arbeiten ausgeführt'
            . ' und die aufgeführten Arbeitsstunden sowie Materialien und sonstigen Leistungen erbracht wurden.',
            'Die Bestätigung bezieht sich ausschließlich auf den eingereichten Leistungsnachweis' . ($reportNumber !== null ? ' Nr. ' . $reportNumber : '')
            . '. Verkaufspreise und Abrechnungsbeträge sind nicht Gegenstand dieser Bestätigung.',
        ];
    }

    private static function date(string $value): string
    {
        return $value !== '' ? (new DateTimeImmutable($value))->format('d.m.Y') : '';
    }

    /** Datum eines UTC-Zeitpunkts in lokaler Zeitzone. */
    private static function localDate(string $value): string
    {
        return (new DateTimeImmutable($value))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('d.m.Y');
    }

    private static function dateTime(string $value): string
    {
        return $value !== '' ? (new DateTimeImmutable($value))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('d.m.Y H:i') . ' Uhr' : '';
    }
}
