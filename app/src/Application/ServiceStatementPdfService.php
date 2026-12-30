<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Billing\ServiceStatement;
use App\Infrastructure\Pdf\PdfNumberFormatter;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use DateTimeImmutable;

/**
 * Leistungsaufstellung als PDF-Anlage zur externen Rechnung (Phase 5.7.2).
 *
 * - Entwurf: Vorschau mit Wasserzeichen „ENTWURF“, nie archiviert.
 * - Vorbereitet bzw. Rechnung erfasst: beim ersten Abruf in der Standardvorlage erzeugt und archiviert
 *   (DocumentArchive, je Abrechnung, Variante und Vorbereitungsstand); jeder weitere Abruf liefert genau
 *   diese Datei – spätere Änderungen an Stammdaten, Texten, Logo, Vorlagen oder Auftrag wirken nicht.
 * - Einmalige Vorlagenwahl und die Ausgabe „mit Rechnungsangaben“ sind zusätzliche, nicht archivierte
 *   Ausgaben desselben Stands; das Original bleibt unverändert.
 * - Verworfen bzw. storniert: das archivierte Original bleibt abrufbar; ohne Original nur eine
 *   gekennzeichnete, nicht archivierte Ausgabe.
 */
final readonly class ServiceStatementPdfService
{
    /** Gestaltungsstand der archivierten Ausgabe (neuer Stand = neue Datei, ältere bleiben erhalten). */
    private const LAYOUT = 'v1';

    public function __construct(private BillingService $billing, private DocumentSettingsRepository $settings, private DocumentArchive $archive,
        private bool $markLateOriginals = false)
    {
    }

    /**
     * @param array<string,mixed> $actor
     * @return array{pdf:string,fileName:string}
     */
    public function pdf(string $id, array $actor, ?string $variant = null, ?string $layout = null, bool $withInvoice = false): array
    {
        $source = $this->billing->statementSource($id, $actor);
        $billing = $source['billing'];
        $variant = ServiceStatement::variant((string) $billing['kind'], $variant);
        $fileName = $this->fileName($source, $variant);
        if ($billing['status'] === 'draft') {
            return ['pdf' => $this->render(ServiceStatement::build($source, $variant, false), 'ENTWURF', $layout), 'fileName' => $fileName];
        }
        $marker = match (true) {
            $billing['status'] === 'discarded' => 'VERWORFEN',
            (bool) $billing['cancelled'] => 'STORNIERT',
            default => null,
        };
        if ($layout !== null || $withInvoice) {
            $name = $withInvoice ? substr($fileName, 0, -4) . '_mit-Rechnungsangaben.pdf' : $fileName;
            return ['pdf' => $this->render(ServiceStatement::build($source, $variant, $withInvoice), $marker, $layout),
                'fileName' => $layout !== null ? PdfTemplates::variantFileName($name, $layout) : $name];
        }
        // Ein Stand je Abrechnung und Variante: vorbereitete Zeilen sind unveränderlich, der Prüfwert enthält
        // bewusst keine Vorlage und keinen Status (Erfassen der Rechnung erzeugt keine neue Datei).
        $state = self::state($id, $billing, $variant);
        if ($marker !== null) {
            $existing = $this->archive->find('billing', $id, $state);
            return $existing !== null ? ['pdf' => $existing['pdf'], 'fileName' => $existing['fileName']]
                : ['pdf' => $this->render(ServiceStatement::build($source, $variant), $marker), 'fileName' => $fileName];
        }
        $document = $this->archive->fetchOrCreate('billing', $id, $state, $fileName, fn (): string => $this->render(ServiceStatement::build($source, $variant), $this->markLateOriginals ? FinalizationArchive::LATE_MARK : null), (string) $actor['id']);
        return ['pdf' => $document['pdf'], 'fileName' => $document['fileName']];
    }

    /**
     * Originale einer vorbereiteten Abrechnung für die Archivierung beim Vorbereiten (PDF-001): die
     * Leistungsaufstellung, bei Schlussrechnungen beide Varianten – gleicher Stand und Dateiname wie beim Abruf.
     * Belegarten ohne Leistungsaufstellung (nacherfasst, ohne Auftrag) haben kein Original.
     *
     * @param array<string,mixed> $actor
     * @return list<array{state:string,fileName:string,render:callable():string}>
     */
    public function originals(string $id, array $actor): array
    {
        try {
            $source = $this->billing->statementSource($id, $actor);
        } catch (\App\Domain\Order\OrderValidationException) {
            // Keine Leistungsaufstellung für diese Belegart (statementBlocker).
            return [];
        }
        $billing = $source['billing'];
        if ($billing['status'] !== 'prepared') {
            return [];
        }
        $variants = ServiceStatement::variant((string) $billing['kind'], null) === null ? [null] : array_keys(ServiceStatement::VARIANT_LABELS);
        return array_map(fn (?string $variant): array => ['state' => self::state($id, $billing, $variant), 'fileName' => $this->fileName($source, $variant),
            'render' => fn (): string => $this->render(ServiceStatement::build($source, $variant))], $variants);
    }

    /**
     * Ein Stand je Abrechnung und Variante (ohne Vorlage und Status).
     *
     * @param array<string,mixed> $billing
     */
    private static function state(string $id, array $billing, ?string $variant): string
    {
        return hash('sha256', 'statement|' . self::LAYOUT . '|' . $id . '|' . $billing['number'] . '|' . $billing['preparedAt'] . '|' . ($variant ?? ''));
    }

    /**
     * Vorschlag für den Rechnungstext der externen Rechnung (Bezeichnung, Beschreibung, Nettobetrag).
     *
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function text(string $id, array $actor, ?string $variant = null): array
    {
        $source = $this->billing->statementSource($id, $actor);
        $variant = ServiceStatement::variant((string) $source['billing']['kind'], $variant);
        $model = ServiceStatement::build($source, $variant, false);
        return $model['text'] + ['variant' => $variant, 'variants' => $variant !== null ? ServiceStatement::VARIANT_LABELS : []];
    }

    /**
     * Dokument aus dem Modell (auch für die Mustervorschau mit erfundenen Daten).
     *
     * @param array<string,mixed> $model ServiceStatement::build
     * @param array<string,mixed>|null $settings Dokumenteinstellungen (Standard: gespeicherte)
     */
    public function render(array $model, ?string $watermark = null, ?string $layout = null, ?array $settings = null): string
    {
        return self::document($model, $settings ?? $this->settings->get(), $watermark, $layout);
    }

    /**
     * @param array<string,mixed> $model
     * @param array<string,mixed> $settings
     */
    public static function document(array $model, array $settings, ?string $watermark = null, ?string $layout = null): string
    {
        $pdf = new LetterheadPdf($settings, $watermark, 'service_statement', $layout);
        $subtitle = (string) $model['subtitle'] . ($model['variantLabel'] !== null ? ' · ' . $model['variantLabel'] : '');
        $pdf->begin((string) $model['label'], $subtitle, $model['recipient'], $model['meta']);
        // Phase 5.7.4: Angaben, die die Projektüberschrift bereits vollständig enthält (z. B. die Auftragsbezeichnung), entfallen.
        $pdf->facts(array_values(array_filter($model['facts'], static fn (array $pair): bool => trim((string) $pair[1]) !== '' && trim((string) $pair[1]) !== trim($subtitle))), true);
        foreach ($model['warnings'] as $warning) {
            $pdf->paragraph((string) $warning, $pdf->fontSize(), true, $pdf->accent());
        }
        foreach ($model['notes'] as $note) {
            $pdf->paragraph((string) $note, $pdf->fontSize() - .5, false, $pdf->mutedColor());
        }

        $summary = array_map(static fn (array $row): array => [(string) $row[0], ServiceStatement::money((string) $row[1]), (string) $row[2]], $model['summary']);
        // Phase 5.7.4: Nur eine abschließende Nettosumme → Summenzeile direkt unter der letzten Tabelle;
        // mit Nachlässen, früheren Rechnungen oder Abschlägen bleibt die ausführliche Zusammenfassung.
        $simple = $model['sections'] !== [] && count($summary) === 1 && $summary[0][2] === 'total';
        // RC-069: Passen die Nachweise nicht mehr hinter die Summe, wandern Summe und letzte Zeile mit ihnen auf die
        // Folgeseite (keine Überschrift mit einer einzelnen Referenz allein auf einer sonst leeren Seite).
        $evidenceKeep = $model['evidence'] !== [] ? $pdf->sectionHeight() + min(count($model['evidence']), 3) * $pdf->fontSize() * 1.36 : 0.0;
        self::renderSections($pdf, $model, $simple ? $pdf->sumLineHeight() + $evidenceKeep : 0.0);
        if ($simple) {
            $pdf->sumLine($summary[0][0], $summary[0][1]);
        } else {
            $pdf->section('Zusammenfassung', $pdf->totalsHeight($summary, 140) + 20);
            $pdf->totals($summary, 140);
        }

        if ($model['evidence'] !== []) {
            // RC-046/060: Überschrift nur mit der ersten Nachweiszeile zusammenhalten (keine pauschale Reserve).
            $pdf->section('Nachweise', $pdf->fontSize() * 1.36 + 2);
            $pdf->facts(array_map(static fn (array $pair): array => [(string) $pair[0], (string) $pair[1]], $model['evidence']));
        }
        return $pdf->output();
    }

    /**
     * Leistungsabschnitte (LV-Struktur, Titel, Positionen, Rapporte, Abschnittssummen). Gemeinsam für die
     * Leistungsaufstellung und die eigene Rechnung (Phase 5.7.3).
     *
     * @param array<string,mixed> $model ServiceStatement::build
     */
    public static function renderSections(LetterheadPdf $pdf, array $model, float $keepLastWith = 0.0): void
    {
        $numbers = new PdfNumberFormatter();
        $progress = $model['kind'] === 'progress';
        $columns = $progress
            ? [['label' => 'Pos.', 'width' => 40], ['label' => 'Beschreibung', 'width' => 390, 'wrap' => 80], ['label' => 'Betrag', 'width' => 75, 'align' => 'right']]
            : [['label' => 'Pos.', 'width' => 46], ['label' => 'Leistung', 'width' => 205, 'wrap' => 44], ['label' => 'Menge', 'width' => 58, 'align' => 'right'],
                ['label' => 'Einh.', 'width' => 36], ['label' => 'EP netto', 'width' => 72, 'align' => 'right'], ['label' => 'Gesamt netto', 'width' => 78, 'align' => 'right']];
        $sections = $model['sections'];
        foreach ($sections as $sectionIndex => $section) {
            $rows = [];
            foreach ($section['rows'] as $row) {
                $depth = min((int) $row['depth'], 3);
                $rows[] = match ($row['type']) {
                    'title' => ['cells' => [(string) $row['number'] !== '' ? (string) $row['number'] : '–', (string) $row['text']], 'bold' => true, 'indent' => $depth],
                    'subtotal' => ['cells' => $progress ? ['', (string) $row['text'], $numbers->money((string) $row['total'])]
                        : ['', (string) $row['text'], '', '', '', $numbers->money((string) $row['total'])], 'bold' => true, 'muted' => true, 'indent' => $depth],
                    default => $progress
                        ? ['cells' => [(string) $row['number'], (string) $row['text'], $numbers->money((string) $row['total'])]]
                        : ['cells' => [(string) $row['number'], (string) $row['text'], $row['quantity'] !== '' ? $numbers->quantity((string) $row['quantity']) : '',
                            (string) $row['unit'], $row['unitPrice'] !== '' ? $numbers->money((string) $row['unitPrice']) : '', $numbers->money((string) $row['total'])],
                            // Mehrmenge bzw. abweichende Preisgrundlage: Folgezeile der Position, eingerückt und nicht hervorgehoben.
                            'strong' => !($row['continuation'] ?? false), 'indent' => $depth + (($row['continuation'] ?? false) ? 1 : 0),
                            'detail' => trim(implode("\n", array_filter([(string) $row['detail'], (string) $row['note']], static fn (string $text): bool => trim($text) !== '')))],
                };
            }
            // Abschnittssumme, sofern mehrere Abschnitte (sonst steht sie in der Zusammenfassung).
            if (count($sections) > 1) {
                $sumLabel = (string) ($section['sumLabel'] ?? 'Summe ' . $section['label']);
                $rows[] = ['cells' => $progress ? ['', $sumLabel, $numbers->money((string) $section['total'])]
                    : ['', $sumLabel, '', '', '', $numbers->money((string) $section['total'])], 'bold' => true];
            }
            $pdf->section((string) $section['label'], $pdf->tableKeep($columns, $rows) + (trim((string) $section['intro']) !== '' ? 14 : 0));
            if (trim((string) $section['intro']) !== '') {
                $pdf->paragraph((string) $section['intro'], $pdf->fontSize() - .5, false, $pdf->mutedColor());
            }
            $pdf->table($columns, $rows, $sectionIndex === array_key_last($sections) ? $keepLastWith : 0.0);
        }
        if ($sections === []) {
            $pdf->paragraph('Keine Leistungen enthalten.', $pdf->fontSize(), false, $pdf->mutedColor());
        }
    }

    /** @param array<string,mixed> $source */
    private function fileName(array $source, ?string $variant): string
    {
        $billing = $source['billing'];
        $settings = $this->settings->get();
        $pattern = (string) ($settings['fileNamePattern'] ?? '{JJJJ}-{MM}-{TT}_{DOKUMENTTYP}_{DOKUMENTNUMMER}');
        $date = new DateTimeImmutable($billing['preparedAt'] !== null ? \App\Support\Clock::localDate((string) $billing['preparedAt']) : 'now');
        $type = 'Leistungsaufstellung' . match ($variant) {
            ServiceStatement::TOTAL => '_Gesamtleistung',
            ServiceStatement::REMAINING => '_Restleistung',
            default => '',
        };
        $name = strtr($pattern, ['{JJJJ}' => $date->format('Y'), '{MM}' => $date->format('m'), '{TT}' => $date->format('d'), '{DOKUMENTTYP}' => $type,
            '{DOKUMENTNUMMER}' => trim((string) ($billing['number'] ?? '')) !== '' ? (string) $billing['number'] : 'Entwurf']);
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
        if (is_string($ascii) && $ascii !== '') {
            $name = $ascii;
        }
        $name = preg_replace('/[^A-Za-z0-9._ -]+/', '_', $name) ?? 'Leistungsaufstellung';
        $name = trim(preg_replace('/\s+/', '_', $name) ?? $name, ' ._-');
        return ($name !== '' ? $name : 'Leistungsaufstellung') . '.pdf';
    }
}
