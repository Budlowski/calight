<?php

declare(strict_types=1);

namespace App\Application;

use App\Http\AccessDeniedException;
use App\Infrastructure\Pdf\PdfNumberFormatter;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use App\Infrastructure\Persistence\MeasurementRepository;
use App\Security\RolePermissions;
use Brick\Math\BigDecimal;
use DateTimeImmutable;

/**
 * PDFs zu Aufmaßen (Phase 3.3, überarbeitet in Phase 5.4.1).
 *
 * - Aufmaßnachweis: Mengen ohne Preise (auch für Monteure).
 * - Bewertetes Aufmaß: zusätzlich Einzelpreise, Beträge, Titelsummen, anteiliger Nachlass/Aufschlag
 *   und Nettosumme (nur mit commercial.read).
 * - Gesamtaufmaß eines Auftrags: kumuliert aus abgeschlossenen Aufmaßen (optional bis zu einem
 *   Aufmaß oder Stichtag), mit nachvollziehbaren Teilaufmaßen; als Nachweis oder bewertet.
 *
 * Verwendet ausschließlich die Werte aus MeasurementService (Snapshots, festgeschriebene Summen,
 * zentrale Leistungsstandsberechnung OrderProgress); es wird nichts neu kalkuliert.
 * Abgeschlossene Einzelaufmaße werden je Stand archiviert; Entwürfe nur als Vorschau mit
 * Wasserzeichen. Das Gesamtaufmaß ist eine Auswertung mit Stand und wird nicht archiviert.
 */
final readonly class MeasurementPdfService
{
    /** Layoutstand der archivierten Einzelaufmaße; frühere Archivstände bleiben unverändert abrufbar. */
    private const LAYOUT = 'v2';

    public function __construct(
        private MeasurementService $measurements,
        private MeasurementRepository $repository,
        private DocumentSettingsRepository $settings,
        private DocumentArchive $archive,
        private bool $markLateOriginals = false,
    ) {
    }

    /**
     * Bewertetes Aufmaß. Abgeschlossen: archiviertes Original (bzw. einmalig in der Standardvorlage erzeugt
     * und archiviert). Mit einmaliger Vorlagenwahl wird eine nicht archivierte Ausgabe desselben Stands
     * erzeugt; das Original bleibt unverändert.
     *
     * @param array<string,mixed> $actor
     * @return array{pdf:string,fileName:string}
     */
    public function pdf(string $id, array $actor, ?string $layout = null): array
    {
        $measurement = $this->measurements->detail($id, $actor);
        if ($measurement['status'] !== 'completed') {
            return ['pdf' => $this->render($measurement, 'ENTWURF', true, $layout), 'fileName' => 'Aufmass_Entwurf.pdf'];
        }
        $fileName = 'Aufmass_' . $this->safe((string) $measurement['measurementNumber']) . '.pdf';
        if ($layout !== null) {
            return ['pdf' => $this->render($measurement, null, true, $layout), 'fileName' => PdfTemplates::variantFileName($fileName, $layout)];
        }
        // Abgeschlossene Aufmaße sind unveränderlich: ein Stand je Aufmaß. Der Prüfwert enthält bewusst
        // keine Vorlage – ein späterer Wechsel der Standardvorlage liefert weiterhin das Original.
        $state = self::pricedState($measurement);
        $document = $this->archive->fetchOrCreate('measurement', $id, $state, $fileName, fn (): string => $this->render($measurement, $this->lateMark()), (string) $actor['id']);
        return ['pdf' => $document['pdf'], 'fileName' => $document['fileName']];
    }

    /**
     * Aufmaßnachweis ohne Preise (auch für Monteure). Abgeschlossene Aufmaße werden je Stand
     * archiviert (eigener Prüfwert, unabhängig vom bewerteten PDF); Entwürfe nur mit Wasserzeichen.
     *
     * @param array<string,mixed> $actor
     * @return array{pdf:string,fileName:string}
     */
    public function proof(string $id, array $actor, ?string $layout = null): array
    {
        $measurement = $this->measurements->detail($id, $actor);
        if ($measurement['status'] !== 'completed') {
            return ['pdf' => $this->render($measurement, 'ENTWURF', false, $layout), 'fileName' => 'Aufmassnachweis_Entwurf.pdf'];
        }
        $fileName = 'Aufmassnachweis_' . $this->safe((string) $measurement['measurementNumber']) . '.pdf';
        if ($layout !== null) {
            return ['pdf' => $this->render($measurement, null, false, $layout), 'fileName' => PdfTemplates::variantFileName($fileName, $layout)];
        }
        $state = self::proofState($measurement);
        $document = $this->archive->fetchOrCreate('measurement', $id, $state, $fileName, fn (): string => $this->render($measurement, $this->lateMark(), false), (string) $actor['id']);
        return ['pdf' => $document['pdf'], 'fileName' => $document['fileName']];
    }

    /**
     * Originale eines abgeschlossenen Aufmaßes für die Archivierung beim Abschluss (PDF-001): Aufmaßnachweis und,
     * mit kaufmännischer Sicht, das bewertete Aufmaß – gleicher Stand und Dateiname wie beim Abruf.
     *
     * @param array<string,mixed> $actor
     * @return list<array{state:string,fileName:string,render:callable():string}>
     */
    public function originals(string $id, array $actor): array
    {
        $measurement = $this->measurements->detail($id, $actor);
        if ($measurement['status'] !== 'completed') {
            return [];
        }
        $number = $this->safe((string) $measurement['measurementNumber']);
        $documents = [['state' => self::proofState($measurement), 'fileName' => 'Aufmassnachweis_' . $number . '.pdf',
            'render' => fn (): string => $this->render($measurement, null, false)]];
        if (RolePermissions::allows((string) ($actor['role'] ?? ''), 'commercial.read')) {
            $documents[] = ['state' => self::pricedState($measurement), 'fileName' => 'Aufmass_' . $number . '.pdf',
                'render' => fn (): string => $this->render($measurement, null)];
        }
        return $documents;
    }

    private function lateMark(): ?string
    {
        return $this->markLateOriginals ? FinalizationArchive::LATE_MARK : null;
    }

    /** @param array<string,mixed> $measurement */
    private static function pricedState(array $measurement): string
    {
        return hash('sha256', self::LAYOUT . '|' . $measurement['id'] . '|' . $measurement['measurementNumber'] . '|' . $measurement['completedAt'] . '|' . $measurement['netTotal']);
    }

    /** @param array<string,mixed> $measurement */
    private static function proofState(array $measurement): string
    {
        return hash('sha256', 'proof|' . self::LAYOUT . '|' . $measurement['id'] . '|' . $measurement['measurementNumber'] . '|' . $measurement['completedAt']);
    }

    /**
     * Gesamtaufmaß eines Auftrags (kumuliert, nicht archiviert).
     *
     * @param array<string,mixed> $actor
     * @param array{until?:string,date?:string,signatures?:bool,layout?:?string} $options
     * @return array{pdf:string,fileName:string}
     */
    public function orderSummary(string $orderId, array $actor, bool $priced, array $options = []): array
    {
        if ($priced && !RolePermissions::allows((string) ($actor['role'] ?? ''), 'commercial.read')) {
            throw new AccessDeniedException('commercial.read');
        }
        $progress = $this->measurements->orderProgress($orderId, $actor, $options);
        $fileName = ($priced ? 'Gesamtaufmass_bewertet_' : 'Gesamtaufmass_') . $this->safe($progress['orderNumber']) . '.pdf';
        $layout = PdfTemplates::requested($options['layout'] ?? null);
        return ['pdf' => $this->renderSummary($progress, $priced, (bool) ($options['signatures'] ?? false), $layout), 'fileName' => $fileName];
    }

    /** Erläuterung der Mengenspalten (gemeinsam mit der Mustervorlage, RC-062). */
    public const TABLE_NOTE = 'Nur Positionen mit Menge in diesem Aufmaß. „Bisher“: frühere abgeschlossene Aufmaße, „Dieses Aufmaß“: in diesem Aufmaß festgestellt, „Gesamt“: einschließlich dieses Aufmaßes.';

    /**
     * Spalten des Aufmaßes bzw. Aufmaßnachweises (gemeinsam mit der Mustervorlage, RC-062).
     *
     * @return list<array<string,mixed>>
     */
    public static function columns(bool $priced): array
    {
        return $priced
            ? [
                // RC-055: feste Spalten so schmal wie ihr Inhalt (scaleColumns verbreitert bei Bedarf), Rest für die Leistung.
                ['label' => 'Pos.', 'width' => 30], ['label' => 'Leistung', 'width' => 183, 'wrap' => 30], ['label' => 'Einh.', 'width' => 26],
                ['label' => 'Vereinbart', 'width' => 44, 'align' => 'right'], ['label' => 'Bisher', 'width' => 36, 'align' => 'right'],
                ['label' => 'Dieses Aufmaß', 'width' => 42, 'align' => 'right', 'strong' => true], ['label' => 'Gesamt', 'width' => 38, 'align' => 'right'],
                ['label' => 'EP netto', 'width' => 50, 'align' => 'right'], ['label' => 'Betrag netto', 'width' => 52, 'align' => 'right'],
            ]
            : [
                ['label' => 'Pos.', 'width' => 32], ['label' => 'Leistung', 'width' => 263, 'wrap' => 40], ['label' => 'Einh.', 'width' => 30],
                ['label' => 'Vereinbart', 'width' => 46, 'align' => 'right'], ['label' => 'Bisher', 'width' => 42, 'align' => 'right'],
                ['label' => 'Dieses Aufmaß', 'width' => 46, 'align' => 'right', 'strong' => true], ['label' => 'Gesamt', 'width' => 46, 'align' => 'right'],
            ];
    }

    /** @param array<string,mixed> $measurement @param bool $priced false: Aufmaßnachweis ohne Beträge */
    public function render(array $measurement, ?string $watermark, bool $priced = true, ?string $layout = null): string
    {
        $numbers = new PdfNumberFormatter();
        $context = $this->repository->documentContext((string) $measurement['id']);
        $pdf = new LetterheadPdf($this->settings->get(), $watermark, $priced ? 'measurement_priced' : 'measurement_proof', $layout);
        // RC-055: „Bewertetes Aufmaß“ bzw. „Aufmaßnachweis“ (ohne Preise) bleiben eindeutig unterscheidbar.
        $label = $priced ? ($measurement['correctionOfId'] ? 'Bewertetes Korrekturaufmaß' : 'Bewertetes Aufmaß') : ($measurement['correctionOfId'] ? 'Korrekturaufmaßnachweis' : 'Aufmaßnachweis');
        $pdf->begin($label, (string) $measurement['title'], $this->recipient((string) $measurement['customerName'], $context), [
            ['Aufmaß-Nr.', (string) ($measurement['measurementNumber'] ?? 'Entwurf')],
            ['Aufmaßdatum', $this->date((string) $measurement['measurementDate'])],
            ['Leistungszeitraum', $this->period($measurement['serviceFrom'] ?? null, $measurement['serviceTo'] ?? null)],
            ['Kunden-Nr.', (string) ($context['customer_number'] ?? '')],
            ['Auftrag', (string) $measurement['orderNumber']],
            ['Objekt', (string) ($context['object_number'] ?? '')],
            ['Angebot', (string) ($context['source_offer_number'] ?? '')],
            ['Korrektur zu', (string) ($measurement['correctedNumber'] ?? '')],
        ]);
        $pdf->facts([
            ['Auftrag', (string) $measurement['orderTitle']],
            ['Objekt', $this->objectText($context)],
            ['Einsatzort', $this->siteText($context)],
        ], true);
        // Individuelle Bemerkung zuerst (normaler Text), danach der einheitliche Hinweis zur Tabelle (gedämpft, lesbar).
        if (trim((string) ($measurement['notes'] ?? '')) !== '') {
            $pdf->paragraph((string) $measurement['notes']);
        }
        $pdf->paragraph(self::TABLE_NOTE, $pdf->fontSize(), false, $pdf->mutedColor());

        // Phase 5.7.4: gleiche Bezeichnungen und Reihenfolge in beiden Fassungen; „Dieses Aufmaß“ ist die wesentliche
        // Angabe (fett, Überschrift bei Bedarf zweizeilig statt gekürzt); Preis- und Betragsspalten wie in der Leistungsaufstellung.
        $columns = self::columns($priced);
        $tables = [];
        foreach ($measurement['sources'] as $source) {
            [$rows] = $this->rows($source['nodes'], 0, $numbers, $priced);
            if ($rows !== []) {
                $tables[] = [(string) $source['label'], $rows];
            }
        }
        // Eine Grundlage ohne Nachlass/Aufschlag: keine eigene Summenübersicht, die Nettosumme steht direkt unter der
        // Tabelle (wie in der Leistungsaufstellung). Mehrere Grundlagen bzw. Nachträge behalten die Übersicht.
        $single = $priced && count($measurement['totals']) === 1 && count($tables) <= 1
            && BigDecimal::of((string) $measurement['totals'][0]['adjustmentAmount'])->isZero();
        foreach ($tables as $index => [$label, $rows]) {
            $keep = $single && $index === count($tables) - 1 ? $pdf->sumLineHeight() : 0.0;
            // Kurze Abschnitte vollständig zusammenhalten, lange mit Kopf und ersten Zeilen.
            $pdf->section($label, $pdf->tableKeep($columns, $rows));
            $pdf->table($columns, $rows, $keep);
        }

        if ($single) {
            $net = $measurement['netTotal'] ?? $measurement['totals'][0]['netTotal'];
            $pdf->sumLine('Nettosumme dieses Aufmaßes', $numbers->money((string) $net));
            $pdf->paragraph('Bewertet zu den Einzelpreisen der Auftragsgrundlage; zuzüglich gesetzlicher Umsatzsteuer.', $pdf->fontSize() - .5, false, $pdf->mutedColor());
        } elseif ($priced && $measurement['totals'] !== []) {
            $pdf->section('Summen', 60);
            $rows = [];
            foreach ($measurement['totals'] as $total) {
                $rows[] = ['cells' => [(string) $total['label'], $numbers->money((string) $total['itemsTotal'])]];
                if (!BigDecimal::of((string) $total['adjustmentAmount'])->isZero()) {
                    $rows[] = ['cells' => ['Nachlass/Aufschlag anteilig auf Normalpositionen', $numbers->money((string) $total['adjustmentAmount'])], 'muted' => true];
                }
            }
            $net = $measurement['netTotal'] ?? $this->sum(array_column($measurement['totals'], 'netTotal'));
            $rows[] = ['cells' => ['Nettosumme dieses Aufmaßes', $numbers->money((string) $net)], 'bold' => true];
            $pdf->table([['label' => 'Grundlage', 'width' => 400, 'wrap' => 85], ['label' => 'Betrag netto', 'width' => 105, 'align' => 'right']], $rows);
            $pdf->paragraph('Bewertet zu den Einzelpreisen der Auftragsgrundlage bzw. der angenommenen Nachträge; zuzüglich gesetzlicher Umsatzsteuer.', $pdf->fontSize() - .5, false, $pdf->mutedColor());
        }
        return $pdf->output();
    }

    /** @param array<string,mixed> $progress */
    private function renderSummary(array $progress, bool $priced, bool $signatures, ?string $layout = null): string
    {
        $numbers = new PdfNumberFormatter();
        $context = $this->repository->orderDocumentContext((string) $progress['orderId']);
        $pdf = new LetterheadPdf($this->settings->get(), null, 'measurement_summary', $layout);
        // Beschriftung und Wert getrennt (kein doppeltes „Stand“).
        $standLabel = $progress['date'] !== null ? 'Stichtag' : 'Stand';
        $stand = $progress['date'] !== null ? $this->date((string) $progress['date']) : (new DateTimeImmutable())->format('d.m.Y');
        $last = $progress['measurements'] !== [] ? end($progress['measurements']) : null;
        $pdf->begin($priced ? 'Bewertetes Gesamtaufmaß' : 'Gesamtaufmaß', (string) $progress['orderTitle'], $this->recipient((string) $progress['customerName'], $context), [
            ['Auftrag', (string) $progress['orderNumber']],
            ['Objekt', (string) ($context['object_number'] ?? '')],
            ['Angebot', (string) ($progress['sourceOfferNumber'] ?? '')],
            ['Kunden-Nr.', (string) ($context['customer_number'] ?? '')],
            [$progress['until'] !== null && $last !== null ? 'Stand' : $standLabel, $progress['until'] !== null && $last !== null ? 'nach ' . $last['measurementNumber'] : $stand],
            ['Leistungszeitraum', $this->period($progress['period']['from'], $progress['period']['to'])],
        ]);
        $pdf->facts([['Objekt', $this->objectText($context)], ['Einsatzort', $this->siteText($context)]]);
        $pdf->paragraph('Kumulierte Mengen aller einbezogenen abgeschlossenen Aufmaße einschließlich Korrekturaufmaßen. Das Gesamtaufmaß erzeugt keine eigenen Mengen. „Rest“ ist die noch nicht aufgemessene vereinbarte Menge, „Mehr“ die über die vereinbarte Menge hinaus aufgemessene Menge.', null, false, '.35 .4 .45');

        $pdf->section('Einbezogene Teilaufmaße', 50);
        if ($progress['measurements'] === []) {
            $pdf->paragraph('Keine abgeschlossenen Aufmaße im gewählten Stand.');
        } else {
            $pdf->table([
                ['label' => 'Nummer', 'width' => 80], ['label' => 'Bezeichnung', 'width' => 230, 'wrap' => 48],
                ['label' => 'Aufmaßdatum', 'width' => 75], ['label' => 'Leistungszeitraum', 'width' => 120],
            ], array_map(fn (array $m): array => ['cells' => [
                (string) $m['measurementNumber'], (string) $m['title'] . ($m['correction'] ? ' (Korrektur zu ' . $m['correctedNumber'] . ')' : ''),
                $this->date((string) $m['measurementDate']), $this->period($m['serviceFrom'], $m['serviceTo']),
            ]], $progress['measurements']));
        }

        $columns = $priced
            ? [
                // RC-073: knappe Grundbreiten für Mengen und Beträge (wachsen automatisch mit dem Inhalt), Leistung breiter.
                ['label' => 'Pos.', 'width' => 32], ['label' => 'Leistung', 'width' => 184, 'wrap' => 38], ['label' => 'Einh.', 'width' => 28],
                ['label' => 'Vereinbart', 'width' => 46, 'align' => 'right'], ['label' => 'Aufgem.', 'width' => 44, 'align' => 'right'],
                ['label' => 'Rest', 'width' => 36, 'align' => 'right'], ['label' => 'Mehr', 'width' => 34, 'align' => 'right'],
                ['label' => 'EP netto', 'width' => 50, 'align' => 'right'], ['label' => 'Betrag netto', 'width' => 51, 'align' => 'right'],
            ]
            : [
                ['label' => 'Pos.', 'width' => 45], ['label' => 'Leistung', 'width' => 200, 'wrap' => 42], ['label' => 'Einh.', 'width' => 40],
                ['label' => 'Vereinbart', 'width' => 60, 'align' => 'right'], ['label' => 'Aufgemessen', 'width' => 60, 'align' => 'right'],
                ['label' => 'Rest', 'width' => 50, 'align' => 'right'], ['label' => 'Mehr', 'width' => 50, 'align' => 'right'],
            ];
        foreach ($progress['sources'] as $source) {
            $rows = $this->summaryRows($source['nodes'], 0, $numbers, $priced);
            if ($rows === []) {
                continue;
            }
            // Kurze Abschnitte vollständig zusammenhalten, lange mit Kopf und ersten Zeilen.
            $pdf->section((string) $source['label'], $pdf->tableKeep($columns, $rows));
            $pdf->table($columns, $rows);
        }

        if ($priced) {
            $totals = $progress['totals'];
            $pdf->section('Zusammenfassung', 80);
            $rows = [['cells' => ['Vertragswert (Normalpositionen' . (BigDecimal::of($totals['adjustmentValue'])->isZero() ? '' : ', nach anteiligem Nachlass/Aufschlag') . ')', $numbers->money($totals['contractValue'])]]];
            $rows[] = ['cells' => ['davon ausgeführt (innerhalb der vereinbarten Mengen)', $numbers->money($totals['withinValue'])]];
            $rows[] = ['cells' => ['davon noch offen', $numbers->money($totals['openValue'])], 'muted' => true];
            $rows[] = ['cells' => ['Mehrmengen über die vereinbarten Mengen', $numbers->money($totals['overrunValue'])]];
            if (!BigDecimal::of($totals['optionalValue'])->isZero()) {
                $rows[] = ['cells' => ['Ausgeführte Bedarfs-/Alternativpositionen', $numbers->money($totals['optionalValue'])]];
            }
            $rows[] = ['cells' => ['Aufgemessener Wert gesamt (netto)', $numbers->money($totals['measuredValue'])], 'bold' => true];
            $pdf->table([['label' => 'Wert', 'width' => 400, 'wrap' => 85], ['label' => 'Betrag netto', 'width' => 105, 'align' => 'right']], $rows);
            $pdf->paragraph('Bewertung zu den verbindlichen Einzelpreisen der Auftragsgrundlage bzw. der angenommenen Nachträge. Die Zusammenfassung ist keine Rechnung; Beträge zuzüglich gesetzlicher Umsatzsteuer.', null, false, '.35 .4 .45');
        }
        if ($signatures) {
            $pdf->confirmationBlock(['Die aufgeführten Mengen wurden gemeinsam festgestellt.'], []);
        }
        return $pdf->output();
    }

    /**
     * Positionen mit Menge in diesem Aufmaß; Titel nur, wenn sie solche Positionen enthalten.
     * Bewertet zusätzlich mit Einzelpreis, Betrag und Titelsumme.
     *
     * @param list<array<string,mixed>> $nodes
     * @return array{0:list<array{cells:list<string>,bold?:bool,muted?:bool,indent?:int}>,1:BigDecimal}
     */
    private function rows(array $nodes, int $depth, PdfNumberFormatter $numbers, bool $priced): array
    {
        $rows = [];
        $sum = BigDecimal::zero();
        foreach ($nodes as $node) {
            if ($node['kind'] === 'title') {
                [$children, $titleSum] = $this->rows($node['children'], $depth + 1, $numbers, $priced);
                if ($children !== []) {
                    $rows[] = ['cells' => [(string) $node['number'], (string) $node['name']], 'bold' => true, 'indent' => $depth];
                    array_push($rows, ...$children);
                    if ($priced) {
                        $rows[] = ['cells' => ['', 'Summe Titel ' . $node['number'] . ': ' . $node['name'], '', '', '', '', '', '', $numbers->money((string) $titleSum)], 'bold' => true, 'indent' => $depth];
                    }
                    $sum = $sum->plus($titleSum);
                }
                continue;
            }
            if (($node['quantity'] ?? '') === '') {
                continue;
            }
            $text = $this->positionText($node);
            $excess = str_starts_with((string) $node['openQuantity'], '-') ? ltrim((string) $node['openQuantity'], '-') : null;
            if ($excess !== null) {
                $text .= "\nMehrmenge +" . $numbers->quantity($excess) . ' ' . $node['unit'] . ($node['overrunConfirmed'] || !BigDecimal::of((string) ($node['previousExcess'] ?? '0'))->isZero() ? ' (bestätigt)' : '');
            }
            $cells = [
                (string) $node['number'], $text, (string) $node['unit'], $numbers->quantity((string) $node['agreedQuantity']),
                $numbers->quantity((string) $node['previousQuantity']), $numbers->quantity((string) $node['quantity']), $numbers->quantity((string) $node['totalQuantity']),
            ];
            if ($priced) {
                $cells[] = $numbers->money((string) $node['unitPrice']);
                $cells[] = $numbers->money((string) $node['lineTotal']);
                $sum = $sum->plus((string) $node['lineTotal']);
            }
            $rows[] = ['cells' => $cells, 'indent' => $depth];
        }
        return [$rows, $sum];
    }

    /**
     * Gesamtaufmaß: alle Positionen mit aufgemessener Menge oder offenem Rest; Titel mit Summen (bewertet).
     *
     * @param list<array<string,mixed>> $nodes
     * @return list<array{cells:list<string>,bold?:bool,muted?:bool,indent?:int}>
     */
    private function summaryRows(array $nodes, int $depth, PdfNumberFormatter $numbers, bool $priced): array
    {
        $rows = [];
        foreach ($nodes as $node) {
            if ($node['kind'] === 'title') {
                $children = $this->summaryRows($node['children'], $depth + 1, $numbers, $priced);
                if ($children !== []) {
                    $rows[] = ['cells' => [(string) $node['number'], (string) $node['name']], 'bold' => true, 'indent' => $depth];
                    array_push($rows, ...$children);
                    if ($priced) {
                        $rows[] = ['cells' => ['', 'Summe Titel ' . $node['number'] . ': ' . $node['name'], '', '', '', '', '', '', $numbers->money((string) $node['measuredValue'])], 'bold' => true, 'indent' => $depth];
                    }
                }
                continue;
            }
            $measured = BigDecimal::of((string) $node['measuredQuantity']);
            if ($node['optional'] && $measured->isZero()) {
                continue; // nicht beauftragte Bedarfs-/Alternativpositionen ohne Ausführung
            }
            $text = $this->positionText($node);
            foreach ($node['contributions'] ?? [] as $contribution) {
                $text .= "\n" . $contribution['measurementNumber'] . ': ' . ($contribution['correction'] && !str_starts_with((string) $contribution['quantity'], '-') ? '+' : '') . $numbers->quantity((string) $contribution['quantity']);
            }
            $overrun = BigDecimal::of((string) $node['overrunQuantity']);
            $cells = [
                (string) $node['number'], $text, (string) $node['unit'], $numbers->quantity((string) $node['agreedQuantity']),
                $numbers->quantity((string) $node['measuredQuantity']), $node['optional'] ? '–' : $numbers->quantity((string) $node['openQuantity']),
                $overrun->isZero() || $node['optional'] ? '–' : '+' . $numbers->quantity((string) $overrun),
            ];
            if ($priced) {
                $cells[] = $numbers->money((string) $node['unitPrice']);
                $cells[] = $numbers->money((string) $node['measuredValue']);
            }
            $rows[] = ['cells' => $cells, 'indent' => $depth, 'muted' => $measured->isZero()];
        }
        return $rows;
    }

    /** @param array<string,mixed> $node */
    private function positionText(array $node): string
    {
        $text = (string) $node['shortText'];
        if (($node['effectiveType'] ?? 'normal') !== 'normal') {
            $text = '[' . ($node['effectiveType'] === 'bedarf' ? 'Bedarf' : 'Alternative') . '] ' . $text;
        }
        return $text;
    }

    /** @param array<string,mixed> $context @return list<string> */
    private function recipient(string $customerName, array $context): array
    {
        return [
            $customerName,
            trim(($context['street'] ?? '') . ' ' . ($context['house_number'] ?? '')),
            trim(($context['postal_code'] ?? '') . ' ' . ($context['city'] ?? '')),
        ];
    }

    /** Objektbezeichnung für den Angabenblock; die Objektnummer steht im Informationsblock (Phase 5.7.4). @param array<string,mixed> $context */
    private function objectText(array $context): string
    {
        return trim((string) ($context['object_name'] ?? ''));
    }

    /** @param array<string,mixed> $context */
    private function siteText(array $context): string
    {
        $street = trim((string) ($context['site_street'] ?? '') . ' ' . (string) ($context['site_house_number'] ?? ''));
        $city = trim((string) ($context['site_postal_code'] ?? '') . ' ' . (string) ($context['site_city'] ?? ''));
        $text = implode(', ', array_filter([$street, $city], static fn (string $part): bool => $part !== ''));
        return $text !== '' ? $text : trim((string) ($context['site_address'] ?? ''));
    }

    private function period(?string $from, ?string $to): string
    {
        if ($from === null && $to === null) {
            return '';
        }
        if ($from === null || $to === null || $from === $to) {
            return $this->date((string) ($from ?? $to));
        }
        return $this->date($from) . ' – ' . $this->date($to);
    }

    private function date(string $date): string
    {
        return (new DateTimeImmutable($date))->format('d.m.Y');
    }

    /** @param list<string> $values */
    private function sum(array $values): string
    {
        $sum = BigDecimal::zero();
        foreach ($values as $value) {
            $sum = $sum->plus($value);
        }
        return (string) $sum->toScale(2);
    }

    private function safe(string $value): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_-]+/', '_', $value);
    }
}
