<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Billing\InvoiceDocument;
use App\Domain\Billing\ServiceStatement;
use App\Support\Uuid;
use Brick\Math\BigDecimal;

/**
 * Musterdokumente für die Vorschau der PDF-Vorlagen (Einstellungen) und die Prüfausgabe auf dem Server.
 *
 * Jede Dokumentart entspricht im Aufbau dem echten Dokument (Angebot mit Anrede, Positionen, Titelsummen,
 * Summenblock und Bedingungen; Aufmaße mit Mengenspalten ohne Anrede und ohne Zahlungsbedingungen;
 * Rapport mit Stunden, Material und Bestätigung). Dieselben Beispieldaten erscheinen in beiden Vorlagen,
 * damit sich „Klassisch“ und „Kompakt“ direkt vergleichen lassen. Alle Empfänger-, Objekt- und
 * Positionsdaten sind erfunden; verwendet werden nur die gespeicherten Unternehmensangaben. Es wird
 * nichts gespeichert. Die Prüfausgabe mit den echten Dokumentdiensten erzeugt bin/pdf-samples.php.
 */
final class PdfSampleDocument
{
    /** Verfügbare Musterdokumente. */
    public const KINDS = [
        'offer' => 'Angebot',
        'offer_long' => 'Angebot (mehrseitig)',
        'measurement_proof' => 'Aufmaßnachweis (ohne Preise)',
        'measurement_priced' => 'Aufmaß (bewertet)',
        'measurement_summary' => 'Gesamtaufmaß (bewertet)',
        'work_report' => 'Rapport',
        'service_statement' => 'Leistungsaufstellung (Teilrechnung)',
        'service_statement_final' => 'Leistungsaufstellung (Schlussrechnung)',
        'invoice' => 'Rechnung (Teilrechnung)',
        'invoice_final' => 'Schlussrechnung mit Abschlag',
        'invoice_correction' => 'Rechnungskorrektur',
    ];

    private const RECIPIENT = ['Musterbau Projektgesellschaft mbH', 'z. Hd. Frau Erika Mustermann', 'Beispielstraße 12', '12345 Musterstadt'];
    private const LONG_RECIPIENT = [
        'Musterkunde Gebäudetechnik und Facility-Management Gesellschaft mit beschränkter Haftung & Co. KG',
        'Abteilung Technischer Einkauf, Gebäude C, 3. Obergeschoss', 'z. Hd. Frau Dr. Maximiliane Musterfrau-Beispielmann',
        'Musterstraße 123a, Hinterhaus', '12345 Musterstadt-Beispieldorf', 'Deutschland',
    ];
    private const ORDER_TITLE = 'Neubau Kindertagesstätte Sonnenwiese, Elektroinstallation';
    private const OBJECT = 'Kindertagesstätte Sonnenwiese';
    private const OBJECT_NUMBER = 'OBJ-0042';
    private const SITE = 'Am Beispielpark 3, 12345 Musterstadt';
    private const MUTED_TEXT = '.33 .37 .42';

    /**
     * Fiktive Leistungen: Titel mit Positionen [Kurztext, Langtext, Einheit, Menge vereinbart, Einzelpreis,
     * bisher aufgemessen, in diesem Aufmaß]. Die Titel 4 bis 6 erscheinen nur im mehrseitigen Angebot.
     *
     * @var list<array{0:string,1:list<array{0:string,1:string,2:string,3:float|int,4:float,5:float|int,6:float|int}>}>
     */
    private const TITLES = [
        ['Baustelleneinrichtung', [
            ['Baustromverteiler aufstellen, vorhalten und abbauen', '', 'psch', 1, 450.00, 1, 0],
            ['Bauzeitbeleuchtung Treppenhaus und Flure', 'Leuchten mit Schutzkorb, einschließlich Zuleitung und Rückbau nach Fertigstellung.', 'psch', 1, 285.00, 0, 1],
        ]],
        ['Leitungsverlegung', [
            ['Mantelleitung NYM-J 3 × 1,5 mm²', 'Verlegung unter Putz in vorbereiteten Schlitzen bzw. auf vorhandenen Kabelwegen, einschließlich Befestigungs- und Kleinmaterial.', 'm', 420, 2.85, 180, 160],
            ['Mantelleitung NYM-J 5 × 2,5 mm²', '', 'm', 180, 4.60, 60, 75],
            ['Kabelrinne 200 × 60 mm mit Deckel', 'Feuerverzinkt, an Decke und Wand mit Abhängern und Auslegern montiert; Formteile werden nicht gesondert vergütet.', 'm', 36, 38.50, 0, 36],
        ]],
        ['Unterverteilung', [
            ['Unterverteilung UV-EG, 4-reihig, bestücken und anschließen', 'Aufputzverteiler 4 × 12 TE mit Hauptschalter, Überspannungsschutz Typ 2, Reihenklemmen und Beschriftung nach Stromlaufplan.', 'Stk', 1, 1840.00, 0, 1],
            ['FI/LS-Schalter B16, 30 mA', '', 'Stk', 18, 64.20, 0, 18],
        ]],
        ['Gebäudeautomation', [
            ['KNX-Schaltaktor 8-fach, 16 A', 'Reiheneinbaugerät mit Handbedienung und Statusanzeige, einschließlich Parametrierung.', 'Stk', 4, 312.00, 0, 0],
            ['KNX-Präsenzmelder Decke', 'Mit Konstantlichtregelung, Unterputzmontage in Gruppen- und Bewegungsräumen.', 'Stk', 14, 189.50, 0, 0],
            ['Inbetriebnahme und Programmierung', 'Projektierung mit ETS, Inbetriebnahme, Funktionsprüfung und Einweisung des Betreibers.', 'h', 16, 78.00, 0, 0],
        ]],
        ['Beleuchtung', [
            ['LED-Einbauleuchte 4000 K, DALI', 'Rasterdecke 625 × 625 mm, UGR < 19, einschließlich Anschluss und Funktionsprüfung.', 'Stk', 38, 124.00, 0, 0],
            ['Sicherheitsleuchte Rettungsweg, Einzelbatterie', '', 'Stk', 9, 168.00, 0, 0],
        ]],
        ['Prüfung und Dokumentation', [
            ['Erstprüfung nach DIN VDE 0100-600 mit Prüfprotokollen', '', 'psch', 1, 690.00, 0, 0],
            ['Bestandsunterlagen und Stromlaufpläne', 'Revisionspläne als PDF und zweifach in Papierform.', 'psch', 1, 420.00, 0, 0],
        ]],
    ];

    /**
     * @param array<string,mixed> $settings Dokumenteinstellungen
     * @param array{kind?:string,long?:bool,longAddress?:bool} $options `long` entspricht kind=offer_long
     * @param OfferPdfService|null $offers echter Angebotsrenderer (für die Angebotsmuster erforderlich)
     */
    public static function render(array $settings, string $template, array $options = [], ?OfferPdfService $offers = null): string
    {
        $kind = self::kind($options['kind'] ?? null) ?? (($options['long'] ?? false) ? 'offer_long' : 'offer');
        $recipient = ($options['longAddress'] ?? false) ? self::LONG_RECIPIENT : self::RECIPIENT;
        return match ($kind) {
            'offer_long' => self::offer(self::offers($offers), $template, $recipient, true),
            'measurement_proof' => self::measurement($settings, $template, $recipient, false),
            'measurement_priced' => self::measurement($settings, $template, $recipient, true),
            'measurement_summary' => self::summary($settings, $template, $recipient),
            'work_report' => self::workReport($settings, $template, $recipient),
            'service_statement' => ServiceStatementPdfService::document(ServiceStatement::build(self::statementSource($recipient, false)), $settings, 'MUSTER', $template),
            'service_statement_final' => ServiceStatementPdfService::document(ServiceStatement::build(self::statementSource($recipient, true)), $settings, 'MUSTER', $template),
            'invoice' => InvoicePdf::document(self::invoiceData($settings, $template, $recipient, false), $settings, 'MUSTER'),
            'invoice_final' => InvoicePdf::document(self::invoiceData($settings, $template, $recipient, true), $settings, 'MUSTER'),
            'invoice_correction' => InvoicePdf::document(self::correctionData($settings, $template, $recipient), $settings, 'MUSTER'),
            default => self::offer(self::offers($offers), $template, $recipient, false),
        };
    }

    /**
     * Erfundene eigene Rechnung im Format der festgeschriebenen Rechnungsangaben (InvoiceService); Beträge
     * und Steuer entstehen wie im Betrieb über ServiceStatement und InvoiceDocument. Optionen der
     * Rechnungsbedingungen (Einleitung, Schluss, Zahlungsziel) stammen aus den Einstellungen.
     *
     * @param array<string,mixed> $settings
     * @param list<string> $recipient
     * @return array<string,mixed>
     */
    public static function invoiceData(array $settings, string $template, array $recipient, bool $final, string $mode = 'standard', string $rate = '19'): array
    {
        $source = self::statementSource($recipient, $final);
        $model = ServiceStatement::build($source, $final ? ServiceStatement::TOTAL : null, false);
        $lead = [];
        $previous = [];
        $deductions = [];
        if ($final) {
            foreach ($model['summary'] as $row) {
                if ($row[0] === 'Gesamtleistung netto') {
                    break;
                }
                $lead[] = $row;
            }
            $previous[] = ['label' => 'Teilrechnung RE202612001 vom 11.12.2026', 'net' => (string) $source['final']['summary']['previousPerformance']];
            $deductions[] = ['label' => 'Abschlag RE202612002 vom 12.12.2026', 'net' => '1000.00'];
            $total = (string) BigDecimal::of($source['final']['summary']['previousPerformance'])->plus($source['final']['summary']['currentServices'])->toScale(2);
        } else {
            $lead = array_slice($model['summary'], 0, -1);
            $total = (string) $model['amount'];
        }
        $kind = $final ? 'final' : 'partial';
        $number = $final ? 'RE202612003' : 'RE202612001';
        $date = $final ? '2026-12-22' : '2026-12-11';
        $totals = InvoiceDocument::closing($kind, $mode, $rate, $total, $previous, $deductions);
        $days = (int) ($settings['invoicePaymentDays'] ?? 14);
        $terms = trim((string) ($settings['invoicePaymentTerms'] ?? ''));
        return [
            'documentKind' => 'invoice', 'kind' => $kind, 'label' => InvoiceDocument::LABELS[$kind], 'number' => $number, 'date' => $date,
            'title' => 'Elektro-Rohinstallation Kindertagesstätte', 'layout' => $template,
            'recipient' => ['type' => 'business', 'lines' => $recipient],
            'meta' => [['Rechnungs-Nr.', $number], ['Rechnungsdatum', ServiceStatement::date($date)],
                ['Leistungszeitraum', $final ? '11.12.2026 – 21.12.2026' : '01.12.2026 – 10.12.2026'], ['Kunden-Nr.', 'K-1042'], ['Auftrag', 'AU202612001'], ['Objekt', self::OBJECT_NUMBER]],
            'facts' => [['Bezeichnung', 'Elektro-Rohinstallation Kindertagesstätte'], ['Auftrag', self::ORDER_TITLE], ['Objekt', self::OBJECT], ['Ausführungsort', self::SITE]],
            'intro' => (string) ($settings['invoiceIntroText'] ?? ''),
            'statement' => $model, 'leadSummary' => $lead, 'taxMode' => $mode, 'vatRate' => $rate, 'totals' => $totals,
            'taxNotes' => array_values(array_filter([InvoiceDocument::taxNote($mode)])),
            'payment' => ['lines' => array_values(array_filter(['Bitte zahlen Sie den Betrag von ' . ServiceStatement::money($totals['gross']) . ' bis zum '
                . ServiceStatement::date(InvoiceDocument::dueDate($date, $days)) . ' (' . $days . ' Tage) ohne Abzug.', $terms])),
                'bank' => [['Bank', (string) ($settings['bankName'] ?? '')], ['IBAN', (string) ($settings['iban'] ?? '')], ['BIC', (string) ($settings['bic'] ?? '')], ['Verwendungszweck', $number]]],
            'notes' => (string) ($settings['invoiceNotes'] ?? ''),
            'closingText' => (string) ($settings['invoiceClosingText'] ?? ''),
            'evidence' => $model['evidence'],
        ];
    }

    /**
     * Erfundene Rechnungskorrektur (Teilbetrag) zur Musterrechnung.
     *
     * @param array<string,mixed> $settings
     * @param list<string> $recipient
     * @return array<string,mixed>
     */
    public static function correctionData(array $settings, string $template, array $recipient, string $kind = 'credit'): array
    {
        $cancel = $kind === 'cancellation';
        $amounts = InvoiceDocument::correctionAmounts($cancel ? '2146.47' : '250.00', 'standard', '19', -1, $cancel ? ['net' => '2146.47', 'tax' => '407.83'] : null);
        $label = InvoiceDocument::CORRECTION_LABELS[$kind];
        return [
            'documentKind' => 'correction', 'kind' => $kind, 'label' => $label, 'number' => 'RK202612001', 'date' => '2026-12-18',
            'title' => $label . ' zur Teilrechnung RE202612001 vom 11.12.2026', 'layout' => $template,
            'recipient' => ['type' => 'business', 'lines' => $recipient],
            'meta' => [['Nummer', 'RK202612001'], ['Datum', '18.12.2026'], ['Bezug', 'Teilrechnung RE202612001'], ['Rechnungsdatum', '11.12.2026'],
                ['Leistungszeitraum', '01.12.2026 – 10.12.2026'], ['Kunden-Nr.', 'K-1042']],
            'facts' => [], 'intro' => '',
            'correction' => ['lines' => [($cancel ? 'Hiermit stornieren wir' : 'Hiermit korrigieren wir') . ' die Teilrechnung RE202612001 vom 11.12.2026.', 'Grund: ' . ($cancel ? 'Falscher Rechnungsempfänger' : 'Mängelabzug – Nacharbeiten Unterverteilung'),
                'Ursprünglicher Betrag: 2.146,47 € netto, 2.554,30 € brutto.']],
            'taxMode' => 'standard', 'vatRate' => '19', 'totals' => ['rows' => []] + $amounts,
            'taxNotes' => [],
            'payment' => ['lines' => ['Der Betrag von ' . ServiceStatement::money(BigDecimal::of($amounts['gross'])->abs()) . ' wird mit offenen Beträgen verrechnet bzw. erstattet.'], 'bank' => []],
            'notes' => '', 'closingText' => '', 'evidence' => [],
        ];
    }

    /**
     * Erfundene Datengrundlage einer Leistungsaufstellung im Format von BillingService::statementSource;
     * Gliederung, Summen und Rechnungstext entstehen wie im Betrieb über ServiceStatement.
     *
     * @param list<string> $recipient
     * @return array<string,mixed>
     */
    private static function statementSource(array $recipient, bool $final): array
    {
        $order = 'AU202612001';
        $long = 'Leitung im Rohbau in vorhandenen Schlitzen und auf Putz verlegen, einschließlich Befestigungsmaterial. Abrechnung nach Aufmaß.';
        $position = static fn (string $number, string $text, string $title, int $order, string $quantity, string $unit, string $price, array $measurements, string $longText = '', ?string $decision = null): array => [
            'kind' => 'position', 'description' => $text, 'quantity' => $quantity, 'unit' => $unit, 'unitPrice' => $price,
            'total' => (string) BigDecimal::of($quantity)->multipliedBy($price)->toScale(2, \Brick\Math\RoundingMode::HalfUp), 'reportId' => null,
            'sourceKey' => 'order:muster', 'sourceLabel' => 'Auftragsgrundlage · Angebot AG202611004',
            'position' => ['key' => 'order:muster:' . $number, 'number' => $number, 'shortText' => $text, 'longText' => $longText, 'titles' => [$title], 'lvOrder' => $order,
                'basis' => 'measured', 'decision' => $decision, 'decisionId' => $decision !== null ? 'd-' . $number : null, 'measurements' => $measurements],
        ];
        // Fiktiver, in sich stimmiger Ablauf: Teilrechnung (Aufmaß AM202612001) als RE-2026-0398 erfasst, Abschlag
        // RE-2026-0412, Schlussrechnung mit Aufmaß AM202612002 und Rapport RP202612002. Jede Menge genau einmal.
        $first = [
            $position('1.02', 'Installationsschlitze im Mauerwerk', '1 Vorarbeiten und Schlitze', 2, '50.000', 'm', '9.65', ['AM202612001']),
            $position('1.03', 'Unterputzdosen bohren und setzen', '1 Vorarbeiten und Schlitze', 3, '36.000', 'Stk', '16.82', ['AM202612001']),
            $position('2.01', 'NYM-J 3×1,5 mm²', '2 Leitungen', 5, '300.000', 'm', '3.29', ['AM202612001'], $long),
            $position('2.03', 'NYM-J 3×2,5 mm²', '2 Leitungen', 7, '60.000', 'm', '3.88', ['AM202612001'], $long),
        ];
        $lines = $final ? [
            $position('1.02', 'Installationsschlitze im Mauerwerk', '1 Vorarbeiten und Schlitze', 2, '50.000', 'm', '9.65', ['AM202612002']),
            $position('1.03', 'Unterputzdosen bohren und setzen', '1 Vorarbeiten und Schlitze', 3, '18.000', 'Stk', '16.82', ['AM202612002']),
            $position('1.03', 'Unterputzdosen bohren und setzen', '1 Vorarbeiten und Schlitze', 3, '18.000', 'Stk', '16.82', ['AM202612002'], '', 'Mehrmenge (anerkannt)'),
            $position('2.01', 'NYM-J 3×1,5 mm²', '2 Leitungen', 5, '50.000', 'm', '3.29', ['AM202612002'], $long, 'Mehrmenge (anerkannt)'),
            $position('2.03', 'NYM-J 3×2,5 mm²', '2 Leitungen', 7, '80.000', 'm', '3.88', ['AM202612002'], $long),
            ['kind' => 'work_report_item', 'description' => 'Arbeitszeit Monteur', 'quantity' => '5.000', 'unit' => 'h', 'unitPrice' => '60.00', 'total' => '300.00', 'reportId' => 'rp', 'sourceKey' => null, 'sourceLabel' => '', 'position' => null],
            ['kind' => 'work_report_item', 'description' => 'Zusätzliche Schalterdosen', 'quantity' => '10.000', 'unit' => 'Stk', 'unitPrice' => '5.00', 'total' => '50.00', 'reportId' => 'rp', 'sourceKey' => null, 'sourceLabel' => '', 'position' => null],
        ] : $first;
        $sum = static fn (array $rows): BigDecimal => array_reduce($rows, static fn (BigDecimal $carry, array $line): BigDecimal => $carry->plus($line['total']), BigDecimal::zero());
        $services = $sum($lines);
        $previous = $sum($first);
        if ($final) {
            $lines[] = ['kind' => 'progress_deduction', 'description' => 'Abschlagsrechnung RE-2026-0412', 'quantity' => null, 'unit' => '', 'unitPrice' => null,
                'total' => '-1000.00', 'reportId' => null, 'sourceKey' => null, 'sourceLabel' => '', 'position' => null,
                'document' => ['kindLabel' => 'Abschlagsrechnung', 'number' => 'RE-2026-0412', 'date' => '2026-12-12']];
        }
        return [
            'billing' => ['id' => 'muster', 'number' => $final ? 'ABR202612004' : 'ABR202612002', 'kind' => $final ? 'final' : 'partial', 'kindLabel' => $final ? 'Schlussrechnung' : 'Teilrechnung',
                'status' => 'prepared', 'cancelled' => false, 'title' => 'Elektro-Rohinstallation Kindertagesstätte', 'periodFrom' => $final ? '2026-12-11' : '2026-12-01', 'periodTo' => $final ? '2026-12-21' : '2026-12-10',
                'preparedAt' => ($final ? '2026-12-22' : '2026-12-11') . 'T08:00:00Z', 'createdAt' => null, 'externalNumber' => null, 'externalDate' => null, 'externalNetTotal' => null,
                'preparedNetTotal' => null, 'hasDifference' => false, 'difference' => '0.00', 'differenceKindLabel' => null],
            'recipient' => ['name' => $recipient[0], 'number' => 'K-1042', 'addressLines' => array_slice($recipient, 1)],
            'order' => ['number' => $order, 'title' => self::ORDER_TITLE, 'customerNumber' => 'K-1042', 'objectNumber' => 'OBJ-0042', 'objectName' => 'Kindertagesstätte Sonnenwiese', 'site' => self::SITE],
            'lines' => $lines,
            'previous' => $final ? [['id' => 'tr', 'label' => 'Teilrechnung RE-2026-0398', 'number' => 'ABR202612002', 'date' => '2026-12-11',
                'document' => ['kindLabel' => 'Teilrechnung', 'number' => 'RE-2026-0398', 'date' => '2026-12-11'], 'amount' => (string) $previous->toScale(2), 'lines' => $first]] : [],
            'reports' => ['rp' => ['number' => 'RP202612002', 'from' => '2026-12-21', 'to' => '2026-12-21', 'description' => 'Zusätzliche Schalterdosen im Gruppenraum']],
            'measurements' => [
                ['number' => 'AM202612001', 'date' => '2026-12-10', 'title' => 'Teilaufmaß Erdgeschoss'],
                ['number' => 'AM202612002', 'date' => '2026-12-17', 'title' => 'Teilaufmaß Obergeschoss'],
            ],
            'final' => $final ? ['summary' => ['previousPerformance' => (string) $previous->toScale(2), 'currentServices' => (string) $services->toScale(2),
                'remaining' => (string) $services->minus('1000')->toScale(2), 'preparedPerformance' => '0.00']] : null,
            'conflicts' => 0,
        ];
    }

    private static function offers(?OfferPdfService $offers): OfferPdfService
    {
        return $offers ?? throw new \LogicException('Für Musterangebote wird der Angebotsrenderer benötigt.');
    }

    /** Gültige Musterart oder null. */
    public static function kind(mixed $value): ?string
    {
        return is_string($value) && isset(self::KINDS[$value]) ? $value : null;
    }

    /**
     * Musterangebot über den echten Angebotsrenderer: gespeicherte Einleitung, Schlusstext, Zahlungs- und
     * Angebotsbedingungen, Gültigkeit und Dokumentoptionen gelten wie im echten Angebot; nur Empfänger,
     * Objekt und Positionen sind erfunden.
     *
     * @param list<string> $recipient
     */
    private static function offer(OfferPdfService $offers, string $template, array $recipient, bool $long): string
    {
        $titles = $long ? self::TITLES : array_slice(self::TITLES, 0, 3);
        $nodes = [];
        foreach ($titles as [$name, $positions]) {
            $children = [];
            foreach ($positions as [$short, $longText, $unit, $quantity, $price]) {
                if ($long && $longText !== '') {
                    $longText .= ' Ausführung gemäß Leistungsbeschreibung, den anerkannten Regeln der Technik und den Vorgaben des Netzbetreibers; Abrechnung nach tatsächlichem Aufmaß.';
                }
                $children[] = ['id' => Uuid::v4(), 'type' => 'position', 'positionType' => 'normal', 'shortText' => $short, 'longText' => $longText,
                    'quantity' => number_format((float) $quantity, 3, '.', ''), 'unit' => $unit, 'manualUnitPrice' => number_format($price, 2, '.', ''), 'components' => []];
            }
            $nodes[] = ['id' => Uuid::v4(), 'type' => 'title', 'name' => $name, 'description' => '', 'children' => $children];
        }
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $offer = [
            'schemaVersion' => 1, 'id' => Uuid::v4(), 'objectId' => null, 'customerId' => null, 'offerNumber' => 'AG-2026-0815', 'revision' => 0,
            'status' => 'submitted', 'title' => self::ORDER_TITLE, 'createdAt' => $now, 'updatedAt' => $now, 'documentDate' => date('Y-m-d'), 'nodes' => $nodes,
        ];
        $party = ['customer_display' => $recipient[0], 'recipient_lines' => array_slice($recipient, 1), 'object_number' => 'OBJ-0042', 'name' => 'Kindertagesstätte Sonnenwiese'];
        return $offers->preview($offer, $party, $template);
    }

    /**
     * @param array<string,mixed> $settings
     * @param list<string> $recipient
     */
    private static function measurement(array $settings, string $template, array $recipient, bool $priced): string
    {
        $pdf = new LetterheadPdf($settings, 'MUSTER', $priced ? 'measurement_priced' : 'measurement_proof', $template);
        $pdf->begin($priced ? 'Bewertetes Aufmaß' : 'Aufmaßnachweis', '2. Teilaufmaß Erdgeschoss', $recipient, [
            ['Aufmaß-Nr.', 'AM-2026-0107'], ['Aufmaßdatum', date('d.m.Y')], ['Leistungszeitraum', '02.11.2026 – 27.11.2026'],
            ['Kunden-Nr.', 'K-10042'], ['Auftrag', 'AU-2026-0031'], ['Objekt', self::OBJECT_NUMBER], ['Angebot', 'AG-2026-0815'],
        ]);
        $pdf->facts([['Auftrag', self::ORDER_TITLE], ['Objekt', self::OBJECT], ['Einsatzort', self::SITE]]);
        $pdf->paragraph(MeasurementPdfService::TABLE_NOTE, $pdf->fontSize(), false, self::MUTED_TEXT);
        // RC-062: dieselben Spalten wie das tatsächliche Aufmaß.
        $columns = MeasurementPdfService::columns($priced);
        $rows = [];
        $net = 0.0;
        foreach (array_slice(self::TITLES, 0, 3) as $titleIndex => [$name, $positions]) {
            $number = (string) ($titleIndex + 1);
            $titleRows = [];
            $sum = 0.0;
            foreach ($positions as $positionIndex => [$short, , $unit, $agreed, $price, $previous, $current]) {
                if ($current <= 0) {
                    continue;
                }
                $cells = [sprintf('%s.%02d', $number, $positionIndex + 1), $short, $unit, self::quantity($agreed), self::quantity($previous), self::quantity($current), self::quantity($previous + $current)];
                if ($priced) {
                    $cells[] = self::money($price);
                    $cells[] = self::money($current * $price);
                    $sum += $current * $price;
                }
                $titleRows[] = ['cells' => $cells, 'indent' => 1];
            }
            if ($titleRows === []) {
                continue;
            }
            $rows[] = ['cells' => [$number, $name], 'bold' => true];
            array_push($rows, ...$titleRows);
            if ($priced) {
                $rows[] = ['cells' => ['', 'Summe Titel ' . $number . ': ' . $name, '', '', '', '', '', '', self::money($sum)], 'bold' => true, 'indent' => 1];
            }
            $net += $sum;
        }
        // Eine Auftragsgrundlage: Nettosumme direkt unter der Tabelle (wie im echten Aufmaß, Phase 5.7.4).
        $pdf->section('Auftrag AU-2026-0031', $pdf->tableKeep($columns, $rows));
        $pdf->table($columns, $rows, $priced ? $pdf->sumLineHeight() : 0.0);
        if ($priced) {
            $pdf->sumLine('Nettosumme dieses Aufmaßes', self::money($net));
            $pdf->paragraph('Bewertet zu den Einzelpreisen der Auftragsgrundlage; zuzüglich gesetzlicher Umsatzsteuer.', $pdf->fontSize() - .5, false, self::MUTED_TEXT);
        }
        return $pdf->output();
    }

    /**
     * @param array<string,mixed> $settings
     * @param list<string> $recipient
     */
    private static function summary(array $settings, string $template, array $recipient): string
    {
        $pdf = new LetterheadPdf($settings, 'MUSTER', 'measurement_summary', $template);
        $pdf->begin('Bewertetes Gesamtaufmaß', self::ORDER_TITLE, $recipient, [
            ['Auftrag', 'AU-2026-0031'], ['Objekt', self::OBJECT_NUMBER], ['Angebot', 'AG-2026-0815'], ['Kunden-Nr.', 'K-10042'], ['Stand', date('d.m.Y')], ['Leistungszeitraum', '05.10.2026 – 27.11.2026'],
        ]);
        $pdf->facts([['Objekt', self::OBJECT], ['Einsatzort', self::SITE]]);
        $pdf->paragraph('Kumulierte Mengen aller einbezogenen abgeschlossenen Aufmaße einschließlich Korrekturaufmaßen. „Rest“ ist die noch nicht aufgemessene vereinbarte Menge, „Mehr“ die über die vereinbarte Menge hinaus aufgemessene Menge.', null, false, self::MUTED_TEXT);
        $pdf->section('Einbezogene Teilaufmaße', 50);
        $pdf->table([
            ['label' => 'Nummer', 'width' => 80], ['label' => 'Bezeichnung', 'width' => 230, 'wrap' => 1], ['label' => 'Aufmaßdatum', 'width' => 75], ['label' => 'Leistungszeitraum', 'width' => 120],
        ], [
            ['cells' => ['AM-2026-0098', '1. Teilaufmaß Rohinstallation', '30.10.2026', '05.10.2026 – 30.10.2026']],
            ['cells' => ['AM-2026-0107', '2. Teilaufmaß Erdgeschoss', date('d.m.Y'), '02.11.2026 – 27.11.2026']],
        ]);
        $rows = [];
        $contract = $measured = $overrun = 0.0;
        foreach (array_slice(self::TITLES, 0, 3) as $titleIndex => [$name, $positions]) {
            $number = (string) ($titleIndex + 1);
            $rows[] = ['cells' => [$number, $name], 'bold' => true];
            $sum = 0.0;
            foreach ($positions as $positionIndex => [$short, , $unit, $agreed, $price, $previous, $current]) {
                $total = $previous + $current;
                $rest = max(0, $agreed - $total);
                $more = max(0, $total - $agreed);
                $text = $short . ($previous > 0 ? "\nAM-2026-0098: " . self::quantity($previous) : '') . ($current > 0 ? "\nAM-2026-0107: " . self::quantity($current) : '');
                $rows[] = ['cells' => [
                    sprintf('%s.%02d', $number, $positionIndex + 1), $text, $unit, self::quantity($agreed), self::quantity($total),
                    self::quantity($rest), $more > 0 ? '+' . self::quantity($more) : '–', self::money($price), self::money($total * $price),
                ], 'indent' => 1, 'muted' => $total <= 0];
                $sum += $total * $price;
                $contract += $agreed * $price;
                $overrun += $more * $price;
            }
            $rows[] = ['cells' => ['', 'Summe Titel ' . $number . ': ' . $name, '', '', '', '', '', '', self::money($sum)], 'bold' => true, 'indent' => 1];
            $measured += $sum;
        }
        $pdf->section('Auftrag AU-2026-0031');
        $pdf->table([
            // Wie MeasurementPdfService (RC-073).
            ['label' => 'Pos.', 'width' => 32], ['label' => 'Leistung', 'width' => 184, 'wrap' => 1], ['label' => 'Einh.', 'width' => 28],
            ['label' => 'Vereinbart', 'width' => 46, 'align' => 'right'], ['label' => 'Aufgem.', 'width' => 44, 'align' => 'right'],
            ['label' => 'Rest', 'width' => 36, 'align' => 'right'], ['label' => 'Mehr', 'width' => 34, 'align' => 'right'],
            ['label' => 'EP netto', 'width' => 50, 'align' => 'right'], ['label' => 'Betrag netto', 'width' => 51, 'align' => 'right'],
        ], $rows);
        $within = $measured - $overrun;
        $pdf->section('Zusammenfassung', 80);
        $pdf->table([['label' => 'Wert', 'width' => 400, 'wrap' => 1], ['label' => 'Betrag netto', 'width' => 105, 'align' => 'right']], [
            ['cells' => ['Vertragswert (Normalpositionen)', self::money($contract)]],
            ['cells' => ['davon ausgeführt (innerhalb der vereinbarten Mengen)', self::money($within)]],
            ['cells' => ['davon noch offen', self::money($contract - $within)], 'muted' => true],
            ['cells' => ['Mehrmengen über die vereinbarten Mengen', self::money($overrun)]],
            ['cells' => ['Aufgemessener Wert gesamt (netto)', self::money($measured)], 'bold' => true],
        ]);
        $pdf->paragraph('Bewertung zu den verbindlichen Einzelpreisen der Auftragsgrundlage bzw. der angenommenen Nachträge. Die Zusammenfassung ist keine Rechnung; Beträge zuzüglich gesetzlicher Umsatzsteuer.', null, false, self::MUTED_TEXT);
        $pdf->confirmationBlock(['Die aufgeführten Mengen wurden gemeinsam festgestellt.'], []);
        return $pdf->output();
    }

    /**
     * @param array<string,mixed> $settings
     * @param list<string> $recipient
     */
    private static function workReport(array $settings, string $template, array $recipient): string
    {
        $pdf = new LetterheadPdf($settings, 'MUSTER', 'work_report', $template);
        $pdf->sectionTopSpacing(8);
        // Wie der echte Rapport (Phase 5.7.4): Nummern im Informationsblock, Auftragsbezeichnung als Projektüberschrift,
        // Objekt, Einsatzort und Ansprechpartner kompakt im Inhalt.
        $pdf->begin('Rapport – Leistungsnachweis', self::ORDER_TITLE, $recipient, [
            ['Rapport-Nr.', 'RP-2026-0233'], ['Eingereicht am', date('d.m.Y')], ['Kunden-Nr.', 'K-10042'], ['Auftrag', 'AU-2026-0031'], ['Objekt', self::OBJECT_NUMBER],
        ]);
        $pdf->facts([['Objekt', self::OBJECT], ['Einsatzort', 'Gruppenraum 1.04'], ['Ansprechpartner', 'Herr Max Beispiel']]);
        $pdf->section('Ausgeführte Arbeiten');
        $pdf->paragraph('Zusätzliche Steckdosenstromkreise im Gruppenraum 1.04 nach Nutzerwunsch hergestellt: Schlitze gestemmt, Leitungen verlegt, Unterputzdosen gesetzt und an die Unterverteilung UV-EG angeschlossen. Anschließend Messung und Funktionsprüfung.');
        $pdf->section('Arbeitsstunden');
        $pdf->table([
            ['label' => 'Datum', 'width' => 65], ['label' => 'Mitarbeiter', 'width' => 85, 'wrap' => 1], ['label' => 'Tätigkeitsart', 'width' => 110, 'wrap' => 1],
            ['label' => 'Tätigkeit', 'width' => 175, 'wrap' => 1], ['label' => 'Stunden', 'width' => 70, 'align' => 'right'],
        ], [
            ['cells' => ['24.11.2026', 'Jonas Beispiel', 'Elektroniker', 'Schlitze, Leitungsverlegung', '6,50 h']],
            ['cells' => ['24.11.2026', 'Lea Muster', 'Auszubildende', 'Leitungsverlegung, Dosen setzen', '6,50 h']],
            ['cells' => ['25.11.2026', 'Jonas Beispiel', 'Elektroniker', 'Anschluss UV-EG, Messung und Prüfung', '3,00 h']],
            ['cells' => ['Summe', '', '', '', '16,00 h'], 'bold' => true],
        ]);
        $pdf->section('Material und sonstige Leistungen');
        $pdf->table([['label' => 'Menge', 'width' => 70, 'align' => 'right'], ['label' => 'Einheit', 'width' => 60], ['label' => 'Bezeichnung', 'width' => 375, 'wrap' => 1]], [
            ['cells' => ['45', 'm', 'Mantelleitung NYM-J 3 × 2,5 mm²']],
            ['cells' => ['6', 'Stk', 'Geräteverbindungsdose, Unterputz']],
            ['cells' => ['6', 'Stk', 'Steckdose 2-fach, reinweiß, mit erhöhtem Berührungsschutz']],
            ['cells' => ['2', 'Stk', 'LS-Schalter B16, 1-polig']],
        ]);
        // Bestätigter Stand mit Name, Zeitpunkt, Art und Prüfsumme der eingereichten Nachweisdaten (Beispielwert).
        $pdf->confirmationBlock(['Die aufgeführten Arbeiten, Stunden und Materialien werden bestätigt.'], [
            'signature' => self::sampleSignature(), 'signatureExpected' => true,
            'name' => 'Max Beispiel', 'date' => date('d.m.Y') . ' 16:40 Uhr', 'note' => 'Digital vor Ort unterschrieben.',
            'checksum' => hash('sha256', 'Musterdokument'), 'checksumLabel' => 'Prüfsumme der eingereichten Nachweisdaten zu Rapport RP-2026-0233 (SHA-256)',
        ]);
        return $pdf->output();
    }

    /**
     * RC-072: Eindeutig fiktive Musterunterschrift (lokal erzeugte Linienzüge, kein echtes Schriftbild) als JPEG wie bei der Erfassung vor Ort.
     */
    public static function sampleSignature(): ?string
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagejpeg')) {
            return null;
        }
        $image = imagecreatetruecolor(600, 200);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        $ink = imagecolorallocate($image, 20, 40, 110);
        imagesetthickness($image, 4);
        $previous = null;
        for ($step = 0; $step <= 400; $step++) {
            $t = $step / 400;
            $point = [(int) round(40 + 520 * $t), (int) round(110 - 45 * sin($t * 19) * (1 - .6 * $t) - 18 * sin($t * 47))];
            if ($previous !== null) {
                imageline($image, $previous[0], $previous[1], $point[0], $point[1], $ink);
            }
            $previous = $point;
        }
        imageline($image, 60, 165, 540, 150, $ink);
        ob_start();
        imagejpeg($image, null, 85);
        return (string) ob_get_clean();
    }

    private static function money(float $value): string
    {
        return number_format($value, 2, ',', '.') . ' €';
    }

    private static function quantity(float|int $value): string
    {
        $value = (float) $value;
        return floor($value) === $value ? number_format($value, 0, ',', '.') : number_format($value, 2, ',', '.');
    }
}
