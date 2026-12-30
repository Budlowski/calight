<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Billing\BillingCalculator;
use App\Domain\Billing\BillingChain;
use App\Domain\Billing\BillingConfirmationException;
use App\Domain\Billing\BillingConflictException;
use App\Domain\Billing\WorkReportBillingState;
use App\Domain\Calculation\Decimal;
use App\Domain\Order\OrderValidationException;
use App\Http\AccessDeniedException;
use App\Infrastructure\Persistence\AttachmentStore;
use App\Infrastructure\Persistence\BillingRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Infrastructure\Persistence\PositionBillingRepository;
use App\Infrastructure\Persistence\QuantityDecisionRepository;
use App\Infrastructure\Persistence\WorkReportBillingRepository;
use App\Security\RolePermissions;
use App\Support\Clock;
use App\Support\ListQuery;
use App\Support\Uuid;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Abrechnungsverwaltung (Phase 5.2, docs/BILLING_CONCEPT.md).
 *
 * Calight bereitet Abrechnungen vor, erfasst extern erstellte Rechnungen (beliebige
 * Buchhaltungssoftware oder manuell) und wertet sie je Auftrag aus. Es entstehen keine eigenen
 * externen Rechnungsnummern, keine Steuern und keine Zahlungen.
 *
 * - Ablauf A: Entwurf → Vorbereiten (ABR-Nummer, unveränderlicher Stand, Empfänger-Snapshot) →
 *   Rechnung erfassen (externe Belegnummer, Datum, tatsächlicher Betrag, Differenz begründet [E5]).
 * - Ablauf B: Nacherfassung einer bestehenden Rechnung mit wenigen Angaben als Betragsbeleg ohne
 *   Leistungszuordnung bzw. als Abschlagsrechnung; auch an kaufmännisch abgeschlossenen Aufträgen
 *   (nur Belege von vor dem Abschluss), ohne Wiedereröffnung.
 * - Gebuchte Belege werden nie gelöscht oder überschrieben; Berichtigungen der externen
 *   Referenzdaten sind begründet und mit Vorher-/Nachher-Werten protokolliert, ersetzte PDFs bleiben.
 * - Rechte: billing.read/billing.write jeweils zusätzlich commercial.read. Modul „billing“: bei
 *   Deaktivierung keine neuen Vorgänge, bestehende Belege bleiben lesbar.
 * - Kennzahlen ausschließlich über BillingCalculator.
 */
final readonly class BillingService
{
    public const KIND_LABELS = [
        'invoice' => 'Rechnung', 'partial' => 'Teilrechnung', 'progress' => 'Abschlagsrechnung', 'final' => 'Schlussrechnung',
        'replacement' => 'Ersatzrechnung', 'client_credit' => 'Gutschrift des Auftraggebers', 'credit' => 'Rechnungskorrektur',
        'cancellation' => 'Storno', 'write_off' => 'Ausbuchung',
    ];
    /** Im Abrechnungseditor anlegbare Belegarten (Phase 5.6: Schlussrechnung über den Vorschlag „Schlussrechnung“). */
    public const KINDS = ['invoice', 'partial', 'progress', 'final'];
    /** Belegarten, die Leistungen (Aufmaßpositionen, Rapportleistungen) endgültig abrechnen. */
    public const SERVICE_KINDS = ['invoice', 'partial', 'final'];
    /** Nacherfassbare Belegarten (Phase 5.3: zusätzlich Gutschrift des Auftraggebers und Ersatzrechnung zu einem stornierten Beleg). */
    public const RECORD_KINDS = ['invoice', 'partial', 'progress', 'final', 'client_credit', 'replacement'];
    /**
     * Gründe einer Korrektur bzw. eines Stornos mit vorgeschlagener Leistungswirkung (9.2). Die Vorgabe
     * ist nur Vorbelegung; bei „Sonstiges“ ist die Auswahl Pflicht.
     */
    public const REASONS = [
        'goodwill' => ['Kulanz', 'none'], 'discount' => ['Nachträglicher Nachlass', 'none'], 'defect_deduction' => ['Mängelabzug', 'none'],
        'price_error' => ['Preisfehler', 'none'], 'quantity_error' => ['Mengenfehler', 'partial'], 'wrong_recipient' => ['Falscher Rechnungsempfänger', 'full'],
        'reissue' => ['Neuausstellung', 'full'], 'duplicate' => ['Doppelte Berechnung', 'none'], 'other' => ['Sonstiges', null],
    ];
    public const STATUS_LABELS = ['draft' => 'Entwurf', 'prepared' => 'Vorbereitet', 'booked' => 'Rechnung erfasst', 'discarded' => 'Verworfen'];
    public const ORIGIN_LABELS = ['prepared' => 'In Calight vorbereitet', 'recorded' => 'Nacherfasst', 'legacy' => 'Altbestand'];
    public const LINE_LABELS = [
        'manual' => 'Leistung', 'flat' => 'Pauschale', 'progress_amount' => 'Abschlagsbetrag', 'unassigned_amount' => 'Betrag ohne Leistungszuordnung',
        'position' => 'Vertragsposition', 'work_report_item' => 'Rapportleistung', 'progress_deduction' => 'Verrechneter Abschlag',
        'release' => 'Freigabe', 'amount_correction' => 'Betragskorrektur',
    ];
    /** Anzeige der Zeilenart, wo der gespeicherte Text missverständlich wäre (Phase 5.3.1). */
    private const LINE_DISPLAY_LABELS = ['unassigned_amount' => 'Erfasster Rechnungsbetrag'];
    public const EVENT_LABELS = [
        'created' => 'Angelegt', 'updated' => 'Entwurf geändert', 'prepared' => 'Vorbereitet', 'discarded' => 'Verworfen', 'booked' => 'Rechnung erfasst',
        'recorded' => 'Bestehende Rechnung nacherfasst', 'reference_corrected' => 'Referenzdaten berichtigt', 'file_added' => 'Rechnungs-PDF hinterlegt',
        'file_replaced' => 'Rechnungs-PDF ersetzt',
    ];
    /** Zulässige Zeilenarten je Belegart im Abrechnungseditor (Phase 5.2). */
    private const EDITOR_LINES = ['invoice' => ['manual', 'flat', 'work_report_item'], 'partial' => ['manual', 'flat', 'work_report_item'], 'progress' => ['progress_amount'],
        'final' => ['manual', 'flat', 'work_report_item', 'progress_deduction']];
    /** Vorbelegte Begründung bis einschließlich 0,05 € Abweichung [E5]. */
    public const ROUNDING_TOLERANCE = '0.05';
    private const MAX_LINES = 200;
    private const MAX_BYTES = 15 * 1024 * 1024;
    private const FILE_TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    private const FOLDER = 'billings';

    public function __construct(
        private PDO $pdo,
        private BillingRepository $billings,
        private NumberRangeRepository $numberRanges,
        private AttachmentStore $store,
        private ModuleService $modules,
        private ?PositionBillingService $positions = null,
        private ?FinalizationArchive $finalization = null,
    ) {
        $this->reportBilling = new WorkReportBillingRepository($pdo);
        $this->quantityDecisions = new QuantityDecisionRepository($pdo);
        $this->positionRepository = new PositionBillingRepository($pdo);
    }

    /** Abrechnung aus Aufmaßen (Phase 5.5.2): Anteile, Verbrauch und Altbelege ohne Zuordnung. */
    private PositionBillingRepository $positionRepository;

    /** Mengenentscheidungen (Phase 5.5.1): Aufheben einer Ausbuchung hebt „nicht berechnen“ mit auf. */
    private QuantityDecisionRepository $quantityDecisions;

    /** Rapportabrechnung (Phase 5.4): Verbrauch, Zuordnungen und Leistungszeitraum. */
    private WorkReportBillingRepository $reportBilling;

    // -------------------------------------------------------------------------
    // Lesen
    // -------------------------------------------------------------------------

    /** @param array<string,mixed> $parameters @param array<string,mixed> $actor @return array<string,mixed> */
    public function page(array $parameters, array $actor): array
    {
        $this->requireRead($actor);
        // Zeitraumvorgaben (Phase 5.8.1) bezogen auf heute; „Benutzerdefiniert“ und ohne Vorgabe gelten von/bis.
        $range = self::periodRange((string) ($parameters['period'] ?? ''), new DateTimeImmutable('today'));
        if ($range !== null) {
            [$parameters['from'], $parameters['to']] = $range;
        }
        $query = ListQuery::fromArray($parameters, BillingRepository::LIST_SORTS, 'updated', BillingRepository::LIST_FILTERS);
        $page = $this->billings->page($query);
        $page['items'] = array_map($this->listItem(...), $page['items']);
        $page['totals'] = $this->documentTotals($query);
        return $page;
    }

    /**
     * Zeitraumvorgabe der Belegliste: aktueller Monat, letzter Monat, aktuelles Quartal, aktuelles Jahr, Vorjahr.
     *
     * @return array{0:string,1:string}|null
     */
    public static function periodRange(string $period, DateTimeImmutable $today): ?array
    {
        $year = (int) $today->format('Y');
        $month = (int) $today->format('n');
        $range = static function (int $year, int $month, int $months): array {
            $start = (new DateTimeImmutable('today'))->setDate($year, $month, 1);
            return [$start->format('Y-m-d'), $start->modify('+' . $months . ' months')->modify('-1 day')->format('Y-m-d')];
        };
        return match ($period) {
            'month' => $range($year, $month, 1),
            'last_month' => $month === 1 ? $range($year - 1, 12, 1) : $range($year, $month - 1, 1),
            'quarter' => $range($year, intdiv($month - 1, 3) * 3 + 1, 3),
            'year' => $range($year, 1, 12),
            'last_year' => $range($year - 1, 1, 12),
            default => null,
        };
    }

    /**
     * Summen der gefilterten Belegliste (Phase 5.8.1, über alle Seiten): Belegbewegungen nach Belegdatum, nicht der
     * aktuelle Abrechnungsstand eines Auftrags. Rechnungen (Grundarten) und Korrekturen/Stornos mit ihrer Erlöswirkung
     * (BillingCalculator::effect – Vorzeichen aus der Belegkette, Gesamtschlussrechnung ohne verrechnete Abschläge),
     * daraus die resultierende Nettosumme. Vorbereitete Abrechnungen getrennt (noch kein Erlös); Entwürfe,
     * verworfene Abrechnungen und Ausbuchungen bewegen keinen Erlös. Kein Zahlungsstand.
     *
     * @return array<string,mixed>
     */
    private function documentTotals(ListQuery $query): array
    {
        $rows = $this->billings->totalsBasis($query);
        $byId = $this->billings->chainRows(array_map(static fn (array $row): string => (string) $row['related_billing_id'], $rows));
        foreach ($rows as $row) {
            $byId[(string) $row['id']] = $row;
        }
        $zero = BigDecimal::zero();
        $sums = ['invoices' => $zero, 'corrections' => $zero, 'prepared' => $zero];
        $counts = ['documents' => count($rows), 'invoices' => 0, 'corrections' => 0, 'prepared' => 0, 'drafts' => 0, 'writeOffs' => 0, 'discarded' => 0, 'unknown' => 0];
        foreach ($rows as $row) {
            $status = (string) $row['status'];
            if ($status === 'prepared') {
                $counts['prepared']++;
                $sums['prepared'] = $sums['prepared']->plus((string) $row['prepared_net_total']);
                continue;
            }
            if ($status !== 'booked') {
                $counts[$status === 'draft' ? 'drafts' : 'discarded']++;
                continue;
            }
            if ($row['kind'] === 'write_off') {
                $counts['writeOffs']++;
                continue;
            }
            $lines = array_map(static fn (string $total): array => ['line_kind' => 'progress_deduction', 'line_total' => $total],
                array_values(array_filter(explode('|', (string) ($row['deduction_totals'] ?? '')), static fn (string $value): bool => $value !== '')));
            $effect = BillingCalculator::effect($row, $byId, $lines);
            if ($effect === null) {
                $counts['unknown']++;
                continue;
            }
            $key = in_array($row['kind'], BillingCalculator::CORRECTION_KINDS, true) ? 'corrections' : 'invoices';
            $counts[$key]++;
            $sums[$key] = $sums[$key]->plus($effect);
        }
        return [
            'invoicesNet' => Decimal::money($sums['invoices']),
            'correctionsNet' => Decimal::money($sums['corrections']),
            'resultNet' => Decimal::money($sums['invoices']->plus($sums['corrections'])),
            'preparedNet' => Decimal::money($sums['prepared']),
            'counts' => $counts,
        ];
    }

    /** @param array<string,mixed> $actor @return array<string,mixed> */
    public function referenceData(array $actor): array
    {
        $this->requireRead($actor);
        return [
            'kinds' => array_intersect_key(self::KIND_LABELS, array_flip(self::KINDS)),
            'recordKinds' => array_intersect_key(self::KIND_LABELS, array_flip(['invoice', 'partial', 'progress', 'final', 'client_credit'])),
            // Filter der Abrechnungsliste: alle Belegarten (Phase 5.3).
            'allKinds' => self::KIND_LABELS,
            'statuses' => self::STATUS_LABELS,
            'moduleEnabled' => $this->modules->isEnabled('billing'),
            'canWrite' => $this->canWrite($actor),
            // Phase 5.8.1: Auswahl für Kunden- und Auftragsfilter (nur Kunden bzw. Aufträge mit Aufträgen bzw. Belegen).
            'customers' => array_map(static fn (array $row): array => ['id' => (string) $row['id'], 'name' => (string) $row['name'], 'number' => $row['customer_number']],
                $this->pdo->query("SELECT c.id, c.customer_number, (SELECT k.display_name FROM contacts k WHERE k.id = c.contact_id) AS name FROM customers c
                    WHERE EXISTS (SELECT 1 FROM orders o WHERE o.customer_id = c.id) OR EXISTS (SELECT 1 FROM billings b WHERE b.customer_id = c.id) ORDER BY name COLLATE NOCASE")->fetchAll(PDO::FETCH_ASSOC)),
            'orders' => array_map(static fn (array $row): array => ['id' => (string) $row['id'], 'number' => (string) $row['order_number'], 'title' => (string) $row['title']],
                $this->pdo->query('SELECT o.id, o.order_number, o.title FROM orders o WHERE EXISTS (SELECT 1 FROM billings b WHERE b.order_id = o.id) ORDER BY o.order_number DESC')->fetchAll(PDO::FETCH_ASSOC)),
        ];
    }

    /** @param array<string,mixed> $actor @return array<string,mixed> */
    public function detail(string $id, array $actor): array
    {
        $this->requireRead($actor);
        $row = $this->billings->find($id) ?? throw new OrderValidationException(['Abrechnung wurde nicht gefunden.']);
        $item = $this->listItem($row);
        $lines = $this->billings->lines($id);
        $order = $row['order_id'] !== null ? $this->billings->orderState((string) $row['order_id']) : null;
        $writable = $this->canWrite($actor) && $this->modules->isEnabled('billing');
        // Bereits vorbereitete Abrechnungen dürfen auch bei deaktiviertem Modul abgeschlossen werden.
        $completable = $this->canWrite($actor) && $row['status'] === 'prepared';
        $orderOpen = $order !== null && $order['billing_closed_at'] === null;
        $recipient = $this->recipientView($row);
        $allocations = $this->reportBilling->allocationsForBilling($id);
        $sources = $this->lineSources($lines, $allocations);
        $positionAllocations = $this->positionRepository->allocationsForBilling($id);
        $allocated = $this->allocatedValue($id);
        $reportNumbers = array_column($sources['reports'], 'number', 'id');
        $correction = $this->correctionView($row, $lines, $order, $writable, ($actor['role'] ?? '') === 'admin');
        // Phase 5.5.4: nachträglich zuordnen nur an Rechnungen mit Betrag ohne Leistungszuordnung, solange nicht bestätigt.
        $assignmentApplicable = ($item['assignment']['key'] ?? 'not_applicable') !== 'not_applicable';
        $mayAllocate = $writable && $row['status'] === 'booked' && in_array($row['kind'], BillingCalculator::BASE_KINDS, true) && $row['order_id'] !== null
            && $correction['state']['key'] !== 'cancelled' && $assignmentApplicable && $row['assignment_completed_at'] === null;
        // Phase 5.5.2: Herkunft der Positionszeilen (Vertragsposition, Aufmaße, Preisgrundlage) und Konflikte im Entwurf.
        $origins = [];
        $positionConflicts = [];
        $measurementEvidence = [];
        if ($this->positions !== null && $order !== null && (array_filter($lines, static fn (array $line): bool => $line['line_kind'] === 'position' && $line['effect'] === 'billed') !== []
            || $positionAllocations !== [])) {
            $context = $this->positions->context((string) $order['id'], $actor);
            $shares = $this->positionRepository->sharesForBilling($id);
            foreach ($lines as $line) {
                if ($line['line_kind'] === 'position' && $line['effect'] === 'billed') {
                    $origins[(string) $line['id']] = $this->positions->origin($context, $line, $shares[(string) $line['id']] ?? []);
                }
            }
            $measurementEvidence = self::measurementEvidence($lines, $shares, $origins, $positionAllocations, $writable && $orderOpen);
            if ($row['status'] === 'draft') {
                $positionConflicts = $this->positions->conflicts($context, $this->positions->workingLines($lines, $shares));
                foreach ($lines as $line) {
                    if (($line['pricing_basis'] ?? null) === 'measured' && ($shares[(string) $line['id']] ?? []) === []) {
                        $positionConflicts[] = ['key' => null, 'lineId' => (string) $line['id'], 'available' => null, 'type' => 'missing',
                            'message' => 'Position „' . $line['description'] . '“ hat keine Aufmaßzuordnung; bitte entfernen und neu übernehmen.'];
                    }
                }
            }
        }
        $isOfferOrder = $order !== null && ($order['order_type'] ?? '') === 'offer';
        // Phase 5.7.3: eigene Rechnung bzw. eigener Korrekturbeleg (festgeschrieben) und Erstellung aus der vorbereiteten Abrechnung.
        $ownInvoice = $this->billings->ownInvoice($id);
        $invoicing = $this->modules->isEnabled('invoicing');
        if ($ownInvoice !== null && isset($correction['permissions']['replace'])) {
            $correction['permissions']['replace'] = false;
        }
        return $item + [
            'ownInvoice' => $ownInvoice === null ? null : [
                'number' => $ownInvoice['invoice_number'], 'date' => $ownInvoice['invoice_date'], 'documentKind' => $ownInvoice['document_kind'],
                'taxMode' => $ownInvoice['tax_mode'], 'taxModeLabel' => \App\Domain\Billing\InvoiceDocument::TAX_MODES[$ownInvoice['tax_mode']] ?? '',
                'vatRate' => $ownInvoice['vat_rate'], 'netTotal' => $ownInvoice['net_total'], 'taxTotal' => $ownInvoice['tax_total'], 'grossTotal' => $ownInvoice['gross_total'],
                'createdAt' => $ownInvoice['created_at'], 'userName' => $this->userName($ownInvoice['created_by_user_id']),
                'pdfUrl' => '/api/billings/' . rawurlencode($id) . '/invoice-pdf',
            ],
            // Eigene Rechnungen: Korrekturen erstellt Calight selbst (eigene Nummer und PDF).
            'ownCorrections' => $row['status'] === 'booked' && $ownInvoice !== null,
            'invoicing' => ['enabled' => $invoicing],
            'positionConflicts' => $positionConflicts,
            'measurementEvidence' => $measurementEvidence,
            // Phase 5.6: Abschlagsverrechnung, Zusammenfassung und offene Restmengen einer Schlussrechnung.
            'final' => $row['kind'] === 'final' && $order !== null ? $this->finalView($row, $lines, $order, $actor) : null,
            // RC-040: Hinweis auf nicht vollständig verrechnete Abschläge nur im Entwurf einer Rechnung oder Teilrechnung.
            'openProgress' => $order !== null && $row['status'] === 'draft' && in_array($row['kind'], ['invoice', 'partial'], true) ? $this->openProgress((string) $order['id']) : [],
            'version' => (int) $row['version'],
            'notes' => (string) $row['notes'],
            'periodFrom' => $row['period_from'], 'periodTo' => $row['period_to'],
            'recipient' => $recipient,
            'recipientCustomerId' => $row['recipient_customer_id'],
            'recipientAddressKey' => (string) $row['recipient_address_key'],
            'externalSystem' => (string) $row['external_system'],
            'externalReference' => (string) $row['external_reference'],
            'externalKindLabel' => (string) $row['external_kind_label'],
            'externalGrossTotal' => $row['external_gross_total'],
            // Kumulierte Fremdrechnung (D11): Gesamtstand und bereits berücksichtigte Rechnungen.
            'cumulativeNetTotal' => $row['cumulative_net_total'] ?? null,
            'cumulativePreviousNetTotal' => $row['cumulative_previous_net_total'] ?? null,
            'differenceReason' => (string) $row['difference_reason'],
            'discardReason' => (string) $row['discard_reason'],
            'preparedAt' => $row['prepared_at'], 'bookedAt' => $row['booked_at'], 'discardedAt' => $row['discarded_at'], 'createdAt' => $row['created_at'],
            // Nacherfasste Beträge ohne Einzelpositionen: reduzierte Darstellung ohne leere Spalten (Phase 5.3.1).
            'linesCompact' => $lines !== [] && array_filter($lines, static fn (array $line): bool => $line['quantity'] !== null || $line['unit_price'] !== null) === [],
            'lines' => array_map(static fn (array $line): array => [
                'id' => $line['id'], 'kind' => $line['line_kind'], 'kindLabel' => self::LINE_DISPLAY_LABELS[$line['line_kind']] ?? self::LINE_LABELS[$line['line_kind']] ?? $line['line_kind'],
                // Beschreibung nur, wenn sie mehr sagt als die Art (keine Doppelanzeige).
                'description' => in_array($line['description'], [self::LINE_LABELS[$line['line_kind']] ?? null, self::LINE_DISPLAY_LABELS[$line['line_kind']] ?? null], true) ? '' : $line['description'],
                'quantity' => $line['quantity'], 'unit' => $line['unit'], 'unitPrice' => $line['unit_price'],
                'lineTotal' => $line['line_total'],
                // Rapportleistung: dauerhafte Herkunft und (im Entwurf) noch verfügbare Menge.
                'workReportId' => $line['work_report_id'], 'workReportNumber' => $line['work_report_id'] !== null ? ($reportNumbers[$line['work_report_id']] ?? null) : null,
                'workReportItemId' => $line['work_report_billing_item_id'],
                // Verrechneter Abschlag (Phase 5.6): Bezug auf die Abschlagszeile.
                'relatedLineId' => $line['line_kind'] === 'progress_deduction' ? $line['related_line_id'] : null,
                // Vertragsposition (Phase 5.5.2): Herkunft; Nachlass je Quelle wird automatisch berechnet.
                'origin' => $origins[(string) $line['id']] ?? null,
                'pricingBasis' => $line['pricing_basis'] ?? null,
                'system' => $line['line_kind'] === 'amount_correction' && ($line['target_source_type'] ?? null) !== null,
                'availableQuantity' => $line['work_report_billing_item_id'] !== null ? ($sources['items'][$line['work_report_billing_item_id']]['availableQuantity'] ?? null) : null,
                'stale' => $line['work_report_billing_item_id'] !== null && (($sources['items'][$line['work_report_billing_item_id']]['stale'] ?? true)
                    || !BigDecimal::of((string) ($sources['items'][$line['work_report_billing_item_id']]['unitPrice'] ?? '0'))->isEqualTo((string) $line['unit_price'])),
            ], $lines),
            // Leistungsnachweise (verknüpfte Rapporte) aus Positionen und nachträglichen Zuordnungen.
            'workReports' => $sources['reports'],
            'allocations' => array_map(static fn (array $allocation): array => [
                'id' => $allocation['id'], 'direction' => $allocation['direction'], 'reversesId' => $allocation['reverses_allocation_id'],
                'reversed' => (int) $allocation['reversed'] === 1,
                'workReportId' => $allocation['work_report_id'], 'workReportNumber' => $allocation['report_number'],
                'description' => $allocation['item_description'], 'quantity' => $allocation['quantity'], 'unit' => $allocation['unit'],
                'amount' => $allocation['amount'], 'reason' => $allocation['reason'], 'userName' => $allocation['user_name'], 'at' => $allocation['created_at'],
            ], $allocations),
            'allocatedNetTotal' => Decimal::money($allocated),
            // Phase 5.3.1: Leistungsnachweise je Rapport (Positionen und nachträgliche Zuordnungen zusammengefasst),
            // Gegenüberstellung Rechnungsbetrag/zugeordnet und Verfügbarkeit weiterer zuordenbarer Leistungen.
            'evidence' => $this->evidence($lines, $allocations, $sources['reports'], $writable && $orderOpen),
            'assignmentSummary' => $this->assignmentSummary($row, $lines, $allocated),
            'allocation' => $mayAllocate ? $this->allocationAvailability((string) $row['order_id']) : ['available' => false, 'hint' => ''],
            'assignmentCompleted' => $row['assignment_completed_at'] !== null ? ['at' => $row['assignment_completed_at'], 'userName' => $this->userName($row['assignment_completed_by_user_id'] ?? null)] : null,
            // Phase 5.3: Korrekturstand, Belegbeziehungen, Freigaben und mögliche Korrekturvorgänge.
            'correction' => $correction,
            'reasonCode' => $row['reason_code'],
            'lineKinds' => array_intersect_key(self::LINE_LABELS, array_flip(self::EDITOR_LINES[$row['kind']] ?? [])),
            'events' => $this->eventsView($id, $row, $correction, $allocations, $positionAllocations),
            'files' => array_map(fn (array $file): array => $this->fileView($id, $file), $this->billings->files($id)),
            'order' => $order === null ? null : [
                'id' => $order['id'], 'number' => $order['order_number'], 'title' => $order['title'], 'status' => $order['status'],
                'billingClosed' => $order['billing_closed_at'] !== null,
            ],
            'moduleEnabled' => $this->modules->isEnabled('billing'),
            'roundingTolerance' => self::ROUNDING_TOLERANCE,
            'permissions' => [
                'edit' => $writable && $row['status'] === 'draft' && $orderOpen,
                'prepare' => $writable && $row['status'] === 'draft' && $orderOpen,
                'delete' => $writable && $row['status'] === 'draft',
                'book' => $completable,
                'issueInvoice' => $writable && $invoicing && $row['status'] === 'prepared' && $row['origin'] === 'prepared'
                    && in_array($row['kind'], \App\Domain\Billing\InvoiceDocument::KINDS, true),
                'discard' => $completable,
                // Berichtigung der Referenzdaten (keine Korrektur des Geschäftsvorfalls); Ausbuchungen haben keine.
                'correct' => $writable && $row['status'] === 'booked' && $row['kind'] !== 'write_off' && $ownInvoice === null,
                'upload' => $writable && in_array($row['status'], ['prepared', 'booked'], true) && $ownInvoice === null,
                // Phase 5.4: Rapporte übernehmen (Entwurf) bzw. nachträglich zuordnen (erfasste Rechnung, auch nach dem Abschluss).
                'addWorkReports' => $writable && $row['status'] === 'draft' && $orderOpen && in_array($row['kind'], self::SERVICE_KINDS, true),
                'addPositions' => $writable && $row['status'] === 'draft' && $orderOpen && $isOfferOrder && $this->positions !== null && in_array($row['kind'], self::SERVICE_KINDS, true),
                // Phase 5.6: offene Restmengen aus der Schlussrechnung heraus als entfallen bestätigen (bestehende Mindermengenentscheidung).
                'omitRemaining' => $writable && $row['status'] === 'draft' && $orderOpen && $row['kind'] === 'final' && $isOfferOrder,
                'allocate' => $mayAllocate,
                // Phase 5.5.4: Leistungszuordnung bewusst als vollständig bestätigen bzw. wieder öffnen (auch Einordnung der Abweichung).
                'completeAssignment' => $writable && $assignmentApplicable && $row['assignment_completed_at'] === null && $correction['state']['key'] !== 'cancelled',
                'reopenAssignment' => $writable && $assignmentApplicable && $row['assignment_completed_at'] !== null,
                // Aufheben einer Zuordnung gibt Leistung frei: nur bei offener Abrechnung (Phase 5.3.1).
                'reverseAllocation' => $writable && $orderOpen,
                // Differenz zum vorbereiteten Betrag (nachträglich) einordnen.
                'classifyDifference' => $writable && $row['status'] === 'booked' && BillingCalculator::differs($row),
            ],
            'differenceKinds' => BillingCalculator::DIFFERENCE_KINDS,
            // Phase 5.7.2: Leistungsaufstellung (Vorschau im Entwurf) und Rechnungstext (ab „Vorbereitet“).
            'statement' => self::statementBlocker($row) === null ? [
                'available' => true,
                'preview' => $row['status'] === 'draft',
                'variants' => $row['kind'] === 'final' ? \App\Domain\Billing\ServiceStatement::VARIANT_LABELS : [],
                'defaultVariant' => \App\Domain\Billing\ServiceStatement::variant((string) $row['kind'], null),
                'text' => in_array($row['status'], ['prepared', 'booked'], true) && $correction['state']['key'] !== 'cancelled',
                'withInvoice' => $row['status'] === 'booked',
            ] : ['available' => false, 'reason' => self::statementBlocker($row)],
        ];
    }

    /**
     * Reiter „Abrechnung“ im Auftrag: Kennzahlen (BillingCalculator), Belege, Prüfstand, Empfänger.
     *
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function orderOverview(string $orderId, array $actor): array
    {
        $this->requireRead($actor);
        $order = $this->billings->orderState($orderId) ?? throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
        $base = $this->figureBase($order, $actor);
        $rows = $base['rows'];
        $summary = $base['summary'];
        $writable = $this->canWrite($actor) && $this->modules->isEnabled('billing');
        $closed = $order['billing_closed_at'] !== null;
        $reviewPending = (int) $order['billing_review_required'] === 1 && $order['billing_reviewed_at'] === null;
        $recipientId = $order['billing_recipient_customer_id'] !== null ? (string) $order['billing_recipient_customer_id'] : null;
        $recipientRole = $recipientId !== null ? (new BusinessPartnerInfo($this->pdo))->role('customer', $recipientId) : null;
        [$defaultRecipient, $defaultAddress] = $this->defaultRecipient($order);
        try {
            $effectiveRecipient = $this->recipientSnapshot($defaultRecipient, $defaultAddress, false) + ['source' => $recipientId !== null ? 'order' : 'customer'];
        } catch (OrderValidationException) {
            $effectiveRecipient = null;
        }
        $reportOverview = $base['reports'];
        $positionBilling = $base['positions'] !== null ? $base['positions'] + ['legacyInvoices' => $this->legacyInvoices($orderId)] : null;
        return [
            'orderId' => $orderId,
            'orderType' => $order['order_type'],
            // Phase 5.5.3: einzige Berechnung der Erlösprognose (Auftragsseite und Abrechnungsreiter).
            'forecast' => $base['forecast'],
            // Kompakter Auftragskontext für die Dialoge „Abrechnung vorbereiten“ und „Bestehende Rechnung erfassen“.
            'order' => [
                'id' => $orderId, 'number' => $order['order_number'], 'title' => (string) $order['title'],
                'type' => $order['order_type'], 'typeLabel' => $order['order_type'] === 'offer' ? 'Angebotsauftrag' : 'Regieauftrag',
                'status' => $order['status'],
                'statusLabel' => OrderWorkRules::STATUS_LABELS[$order['status']] ?? (OrderWorkRules::HISTORICAL_STATUS_LABELS[$order['status']] ?? (string) $order['status']),
                'customerName' => (string) ($order['customer_name'] ?? ''), 'customerNumber' => $order['customer_number'] ?? null,
                'objectName' => $order['object_name'] ?? null, 'objectNumber' => $order['object_number'] ?? null,
            ],
            'summary' => $summary,
            'workReports' => $this->workReportEvaluation($orderId, $actor),
            // Phase 5.4: abrechenbare Leistungen aus Rapporten (Stand je Rapport, Kennzahlen).
            'workReportBilling' => $reportOverview,
            // Phase 5.5.2: Abrechnung aus Aufmaßen (nur Angebotsaufträge).
            'positionBilling' => $positionBilling,
            'effectiveRecipient' => $effectiveRecipient,
            'billings' => array_map($this->listItem(...), $rows),
            'review' => [
                'required' => (int) $order['billing_review_required'] === 1,
                'pending' => $reviewPending,
                'reviewedAt' => $order['billing_reviewed_at'],
                'reviewedByName' => $order['billing_reviewed_by_name'],
                'legacyClosed' => $order['billing_closure_kind'] === 'legacy',
            ],
            // Freitext der Auftragsbeschreibung nur zum Abschreiben bei der Nacherfassung; wird nie ausgewertet.
            'description' => (string) $order['description'],
            'recipient' => $recipientRole === null ? null : [
                'customerId' => $recipientRole['id'], 'name' => $recipientRole['name'], 'number' => $recipientRole['number'],
                'addressKey' => (string) $order['billing_recipient_address_key'], 'active' => $recipientRole['active'],
            ],
            'closed' => $closed,
            'closedAt' => $order['billing_closed_at'],
            'moduleEnabled' => $this->modules->isEnabled('billing'),
            'closureLabel' => $order['billing_closure_kind'] !== null ? (OrderWorkRules::CLOSURE_KINDS[(string) $order['billing_closure_kind']] ?? null) : null,
            'permissions' => [
                'create' => $writable && !$closed,
                'record' => $writable,
                // Ausbuchung (Abrechnungsverzicht) nur bei offener Abrechnung.
                'writeOff' => $writable && !$closed,
                'review' => $writable && $reviewPending,
                'recipient' => $writable,
            ],
            'kinds' => array_intersect_key(self::KIND_LABELS, array_flip(self::KINDS)),
            'recordKinds' => array_intersect_key(self::KIND_LABELS, array_flip(['invoice', 'partial', 'progress', 'final', 'client_credit'])),
            'roundingTolerance' => self::ROUNDING_TOLERANCE,
            // Phase 5.6.1: wirksame Schlussrechnung (vorbereitet bzw. erfasst und nicht storniert) – keine zweite [E9];
            // später hinzugekommene Leistungen werden als Rechnung abgerechnet.
            'effectiveFinal' => $this->effectiveFinal($rows),
            // Phase 5.6.1: verrechenbare Abschläge für die Nacherfassung einer extern erstellten Schlussrechnung.
            'progressOffsets' => array_values(array_filter($this->progressOffsetRows($orderId, null), static fn (array $offset): bool => $offset['deductible'])),
            'openProgress' => $this->openProgress($orderId),
        ];
    }

    /**
     * Abrechnungsdaten für die Abschlussprüfung (Phase 5.5.5, OrderClosureCheck): dieselben Berechnungen wie
     * Abrechnungsreiter und Handlungsbedarf, ohne Rechteprüfung des Lesers (der Abschluss prüft billing.close).
     *
     * @param array<string,mixed> $actor
     * @return array{moduleEnabled:bool,reviewPending:bool,overbilledCount:int,measurementCount:int,measurementAvailable:string,
     *     reportCount:int,reportAvailable:string,unassignedCount:int,unclassifiedCount:int,missingFileCount:int,openProgress:?string,quantities:?array{undecided:int,open:int}}
     */
    public function closureFacts(string $orderId, array $actor): array
    {
        $order = $this->billings->orderState($orderId) ?? throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
        return self::factsFrom($order, $this->figureBase($order, $actor), $this->modules->isEnabled('billing'));
    }

    /**
     * Kaufmännische Kennzahlen eines Auftrags (Phase 5.8.1) für die globale Abrechnungsübersicht: exakt dieselben
     * Berechnungen wie der Reiter „Abrechnung“ (orderOverview) und die Abschlussprüfung (closureFacts) – eine
     * Berechnung je Auftrag, keine eigene Logik. Mit Leserecht auf Abrechnungen.
     *
     * Noch abrechenbar = verfügbare Aufmaßleistung (Angebotsauftrag) + verfügbare Rapportleistung; Entwürfe
     * reservieren nichts, Vorbereitetes ist reserviert und nie zugleich abrechenbar. Niemals Prognose − Abgerechnet −
     * Vorbereitet. Prognose null, wenn keine Leistungsprognose besteht (z. B. Regieauftrag): kein erfundener Wert.
     *
     * @param array<string,mixed> $order Zeile aus BillingRepository::orderState()
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function orderFigures(array $order, array $actor): array
    {
        $this->requireRead($actor);
        $base = $this->figureBase($order, $actor);
        $summary = $base['summary'];
        $measurements = $base['positions'] !== null ? Decimal::money(BigDecimal::of((string) ($base['positions']['availableValue'] ?? '0'))) : null;
        $reports = ($base['reports']['reports'] ?? []) !== [] ? Decimal::money(BigDecimal::of((string) ($base['reports']['totals']['availableAmount'] ?? '0'))) : null;
        $billable = BigDecimal::of($measurements ?? '0')->plus($reports ?? '0');
        $drafts = count(array_filter($base['rows'], static fn (array $row): bool => $row['status'] === 'draft'));
        $lastChange = (string) $order['updated_at'];
        foreach ($base['rows'] as $row) {
            $lastChange = max($lastChange, (string) $row['updated_at']);
        }
        $facts = self::factsFrom($order, $base, $this->modules->isEnabled('billing'));
        return [
            'forecast' => $base['forecast']['total'] ?? null,
            'forecastBasis' => $base['forecast']['basis'] ?? null,
            'invoiced' => Decimal::money(BigDecimal::of((string) $summary['invoicedNetTotal'])),
            'invoicedComplete' => (bool) ($summary['invoicedComplete'] ?? true),
            'prepared' => Decimal::money(BigDecimal::of((string) $summary['preparedNetTotal'])),
            'billable' => Decimal::money($billable),
            'billableMeasurements' => $measurements,
            'billableReports' => $reports,
            'openProgress' => Decimal::money(BigDecimal::of((string) ($summary['openProgressNetTotal'] ?? '0'))),
            'unassigned' => Decimal::money(BigDecimal::of((string) $summary['unassignedNetTotal'])),
            // Detailzeile der Übersicht (5.8.1.1): Vertragswert, Nachträge, Restwert – dieselben Werte wie im Reiter.
            'contract' => [
                'current' => $summary['currentContractNetTotal'] ?? null,
                'addenda' => $summary['acceptedAddendaNetTotal'] ?? '0.00',
                'remaining' => $summary['remainingContractNetTotal'] ?? null,
            ],
            'counts' => [
                'invoices' => (int) ($summary['counts']['invoices'] ?? $summary['counts']['booked'] ?? 0),
                'prepared' => (int) ($summary['counts']['prepared'] ?? 0),
                'drafts' => $drafts,
                // Aufmaße bzw. Rapporte mit noch abrechenbarer Leistung (Detailansicht der Übersicht).
                'measurements' => $facts['measurementCount'],
                'reports' => $facts['reportCount'],
            ],
            'lastChange' => $lastChange,
            'facts' => $facts,
        ];
    }

    /**
     * Gemeinsame Berechnungsgrundlage je Auftrag: Belege, Kennzahlen (BillingCalculator), Aufmaßabrechnung,
     * Rapportabrechnung und Erlösprognose – genau einmal berechnet.
     *
     * @param array<string,mixed> $order @param array<string,mixed> $actor
     * @return array{rows:list<array<string,mixed>>,summary:array<string,mixed>,positions:?array<string,mixed>,reports:array<string,mixed>,forecast:?array<string,string>}
     */
    private function figureBase(array $order, array $actor): array
    {
        $orderId = (string) $order['id'];
        $rows = $this->billings->forOrder($orderId);
        // Positionskontext einmal laden: Grundlage für Positionskennzahlen und Mehrmengen der Belegsummen (PERF-001).
        $context = $this->positions !== null && $order['order_type'] === 'offer' ? $this->positions->context($orderId, $actor) : null;
        $summary = $this->summary($order, $rows, $context);
        $positions = $context !== null ? $this->positions->summary($orderId, $actor, $context) : null;
        $reports = $this->reportOverview($order, $actor);
        // Phase 5.8.1.1: Regieaufträge haben keinen Vertragswert. Ihre vorläufige Erlösprognose ist der bisher bewertete,
        // abrechnungsrelevante Leistungswert der Rapporte (gleiche Formel, Leistungsanteil 0) – keine Hochrechnung.
        // Erfasste Rechnungsbeträge ohne Rapportzuordnung sind bekannter Erlös außerhalb der Rapporte und zählen mit;
        // nach einer Zuordnung wandern sie in die Rapportleistung (keine Doppelzählung). Abschläge sind nie Teil davon.
        // Ohne bewertete Rapporte und ohne solche Beträge fehlt die Grundlage: weiterhin keine Prognose („–“).
        $progress = $positions['progress'] ?? null;
        $basis = 'contract';
        $unassigned = BigDecimal::of((string) $summary['unassignedNetTotal']);
        if ($order['order_type'] === 'regie') {
            $basis = 'reports';
            $progress = ($reports['reports'] ?? []) !== [] || $unassigned->isPositive() ? ['forecastValue' => Decimal::money($unassigned)] : null;
        }
        $forecast = self::forecast($progress, $reports, $summary);
        return ['rows' => $rows, 'summary' => $summary, 'positions' => $positions, 'reports' => $reports,
            'forecast' => $forecast !== null ? $forecast + ['basis' => $basis] : null];
    }

    /**
     * @param array<string,mixed> $order @param array<string,mixed> $base
     * @return array{moduleEnabled:bool,reviewPending:bool,overbilledCount:int,measurementCount:int,measurementAvailable:string,
     *     reportCount:int,reportAvailable:string,unassignedCount:int,unclassifiedCount:int,missingFileCount:int,openProgress:?string,quantities:?array{undecided:int,open:int}}
     */
    private static function factsFrom(array $order, array $base, bool $moduleEnabled): array
    {
        [$rows, $summary, $positions, $reports] = [$base['rows'], $base['summary'], $base['positions'], $base['reports']];
        $measurements = array_values(array_filter($positions['measurements'] ?? [], static fn (array $entry): bool => BigDecimal::of((string) $entry['availableValue'])->isPositive()));
        $openReports = array_values(array_filter($reports['reports'] ?? [], static fn (array $report): bool => !$report['superseded'] && BigDecimal::of((string) ($report['availableAmount'] ?? '0'))->isPositive()));
        $missingFiles = count(array_filter($rows, static fn (array $row): bool => $row['status'] === 'booked' && $row['kind'] !== 'write_off' && (int) ($row['file_count'] ?? 0) === 0
            && (int) ($row['own_invoice'] ?? 0) === 0));
        $openProgress = BigDecimal::of((string) ($summary['openProgressNetTotal'] ?? '0'));
        return [
            'moduleEnabled' => $moduleEnabled,
            'reviewPending' => (int) $order['billing_review_required'] === 1 && $order['billing_reviewed_at'] === null,
            'overbilledCount' => (int) ($positions['overbilledCount'] ?? 0),
            'measurementCount' => count($measurements),
            'measurementAvailable' => Decimal::money(array_reduce($measurements, static fn (BigDecimal $sum, array $entry): BigDecimal => $sum->plus((string) $entry['availableValue']), BigDecimal::zero())),
            'reportCount' => count($openReports),
            // Mengenkennzeichen aus demselben Mengenstand (Phase 5.8.2); null = von der Abschlussprüfung zu ermitteln.
            'quantities' => $positions['quantities'] ?? null,
            'reportAvailable' => ($reports['reports'] ?? []) !== [] ? Decimal::money(BigDecimal::of((string) ($reports['totals']['availableAmount'] ?? '0'))) : '0.00',
            'unassignedCount' => (int) ($summary['counts']['unassigned'] ?? 0),
            'unclassifiedCount' => (int) ($summary['counts']['unclassified'] ?? 0),
            'missingFileCount' => $missingFiles,
            'openProgress' => $openProgress->isPositive() ? Decimal::money($openProgress) : null,
        ];
    }

    /**
     * Prognostizierter Gesamterlös (Phase 5.5.3, BILLING_MEASUREMENT_CONCEPT 22.5): erwarteter Leistungswert
     * aus Vertrag und Mengen (inkl. anerkannter Mehrmengen, abzgl. Entfall) plus zusätzlich abrechenbare
     * Rapportleistungen, abzüglich endgültiger kaufmännischer Abzüge (Nachlässe aus Korrekturen und
     * eingeordneten Rechnungsdifferenzen, erledigte Differenzen). Stornos und Freigaben ändern sie nicht:
     * freigegebene Leistungen bleiben Teil des erwarteten Erlöses.
     *
     * @param array<string,mixed>|null $progress @param array<string,mixed> $reports @param array<string,mixed> $summary
     * @return array<string,string>|null
     */
    private static function forecast(?array $progress, array $reports, array $summary): ?array
    {
        if ($progress === null || !isset($progress['forecastValue'])) {
            return null;
        }
        $reportValue = ($reports['reports'] ?? []) !== [] ? (string) ($reports['totals']['forecastAmount'] ?? '0.00') : '0.00';
        // Phase 5.5.4 (13.4): Ausbuchungen sind endgültige Erlösverzichte und mindern die Prognose. Ausgebuchte
        // Rapportleistungen sind in der Rapportprognose bereits abgezogen, nicht berechnete Mehrmengen waren nie
        // Teil der Leistungsprognose – beide werden nicht erneut abgezogen. Aufgehobene Ausbuchungen zählen nicht.
        $reportWaived = ($reports['reports'] ?? []) !== [] ? (string) ($reports['totals']['waivedAmount'] ?? '0.00') : '0.00';
        $waived = BigDecimal::of((string) $summary['waivedNetTotal'])->minus((string) $summary['overrunWaivedNetTotal'])->minus($reportWaived);
        $waived = $waived->isNegative() ? BigDecimal::zero() : $waived;
        $deductions = BigDecimal::of((string) $summary['reductionNetTotal'])->plus((string) $summary['settledDifferenceNetTotal'])->plus($waived);
        $additional = BigDecimal::of((string) ($summary['additionalRevenueNetTotal'] ?? '0.00'));
        return [
            'performanceValue' => Decimal::money(BigDecimal::of((string) $progress['forecastValue'])),
            'reportValue' => Decimal::money(BigDecimal::of($reportValue)),
            'deductionValue' => Decimal::money($deductions),
            'waivedValue' => Decimal::money($waived),
            'additionalValue' => Decimal::money($additional),
            // Unsicherheit: erfasster Rechnungsbetrag ohne (vollständige) Leistungszuordnung – Erlös bekannt, Leistung offen.
            'unassignedValue' => Decimal::money(BigDecimal::of((string) $summary['unassignedNetTotal'])),
            'total' => Decimal::money(BigDecimal::of((string) $progress['forecastValue'])->plus($reportValue)->minus($deductions)->plus($additional)),
        ];
    }

    /**
     * Kennzahlen eines Auftrags (BillingCalculator, mit nachträglichen Zuordnungen).
     *
     * @param array<string,mixed> $order @param list<array<string,mixed>>|null $rows
     * @param array<string,mixed>|null $context bereits geladener Positionskontext des Auftrags (ohne Zusatzzeilen)
     * @return array<string,mixed>
     */
    private function summary(array $order, ?array $rows = null, ?array $context = null): array
    {
        $orderId = (string) $order['id'];
        $billedOverrun = '0.00';
        if ($context !== null) {
            // Bereits geladener Positionskontext desselben Auftrags (figureBase): dieselben Positionszeilen und derselbe Stand.
            $billedOverrun = $context['lines'] !== [] ? (string) $context['state']->totals()['billedOverrunValue'] : '0.00';
        } elseif ($this->positions !== null && ($order['order_type'] ?? '') === 'offer' && $this->positionRepository->lines($orderId) !== []) {
            $billedOverrun = (string) $this->positions->context($orderId, null)['state']->totals()['billedOverrunValue'];
        }
        return BillingCalculator::orderSummary(self::contract($order), $rows ?? $this->billings->forOrder($orderId), $this->billings->linesForOrder($orderId),
            self::orderState($order), $this->allocatedByBilling($orderId), $this->reportBilling->releasesForOrder($orderId), $billedOverrun);
    }

    /** Nachträglich zugeordnete Leistungswerte je Beleg: Rapporte und Vertragspositionen (Phase 5.5.4). @return array<string,string> */
    private function allocatedByBilling(string $orderId): array
    {
        $result = $this->reportBilling->allocatedByBilling($orderId);
        foreach ($this->positionRepository->allocatedByBilling($orderId) as $billingId => $value) {
            $result[$billingId] = (string) BigDecimal::of($result[$billingId] ?? '0')->plus($value);
        }
        return $result;
    }

    /** Datei herunterladen (nur mit Abrechnungsrecht). @param array<string,mixed> $actor @return array{contents:string,name:string,mimeType:string} */
    public function file(string $billingId, string $fileId, array $actor): array
    {
        $this->requireRead($actor);
        $file = $this->billings->file($billingId, $fileId) ?? throw new OrderValidationException(['Datei wurde nicht gefunden.']);
        return ['contents' => $this->store->readVerified((string) $file['storage_path'], (string) $file['sha256'], 'billing_files:' . $file['id']), 'name' => (string) $file['original_name'], 'mimeType' => (string) $file['mime_type']];
    }

    // -------------------------------------------------------------------------
    // Ablauf A: Entwurf, Vorbereiten, Verwerfen, Rechnung erfassen
    // -------------------------------------------------------------------------

    /** @param array<string,mixed> $input @param array<string,mixed> $actor @return array<string,mixed> */
    public function createDraft(array $input, array $actor): array
    {
        $this->requireWrite($actor);
        $kind = $this->kind($input['kind'] ?? 'invoice');
        if ($kind === 'final') {
            return $this->finalDraft($input, $actor);
        }
        $id = Uuid::v4();
        $now = Clock::now();
        $this->transaction(function () use ($input, $actor, $kind, $id, $now): void {
            $order = $this->openOrder((string) ($input['orderId'] ?? ''));
            [$recipientId, $addressKey] = $this->defaultRecipient($order);
            $title = $this->text($input['title'] ?? '', 200, 'Bezeichnung');
            $this->billings->insert([
                'id' => $id, 'kind' => $kind, 'status' => 'draft', 'origin' => 'prepared',
                'title' => $title !== '' ? $title : (string) $order['title'],
                'customer_id' => $order['customer_id'], 'order_id' => $order['id'],
                'recipient_customer_id' => $recipientId, 'recipient_address_key' => $addressKey,
                'created_by_user_id' => (string) $actor['id'], 'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($kind === 'progress') {
                $amount = $this->money($input['amount'] ?? '', 'Abschlagsbetrag');
                if ($amount !== null) {
                    $this->billings->replaceLines($id, [$this->line($id, (string) $order['id'], 1, 'progress_amount', 'Abschlag', null, '', null, $amount, $now)]);
                }
            }
            $this->billings->addEvent($id, 'created', (string) $actor['id'], $now);
        });
        return $this->detail($id, $actor);
    }

    /** @param array<string,mixed> $input @param array<string,mixed> $actor @return array<string,mixed> */
    public function updateDraft(string $id, array $input, array $actor): array
    {
        $this->requireWrite($actor);
        $now = Clock::now();
        $this->transaction(function () use ($id, $input, $actor, $now): void {
            $row = $this->draft($id);
            $order = $this->openOrder((string) $row['order_id']);
            $kind = $this->kind($input['kind'] ?? $row['kind']);
            if (($kind === 'final') !== ($row['kind'] === 'final')) {
                // Schlussrechnung (Phase 5.6): Art und Abrechnungsmodus stehen ab dem Vorschlag fest.
                throw new OrderValidationException([$row['kind'] === 'final'
                    ? 'Die Belegart einer Schlussrechnung kann nicht geändert werden. Für eine andere Belegart den Entwurf löschen und neu anlegen.'
                    : 'Eine Schlussrechnung wird über „Schlussrechnung“ im Abrechnungsreiter des Auftrags angelegt.']);
            }
            $title = $this->text($input['title'] ?? '', 200, 'Bezeichnung');
            if ($title === '') {
                throw new OrderValidationException(['Bitte eine Bezeichnung angeben.']);
            }
            [$from, $to] = $this->period($input);
            [$recipientId, $addressKey] = $this->recipientInput($input, $row);
            $current = $this->billings->lines($id);
            $positionInputs = [];
            $lines = $this->editorLines($id, (string) $order['id'], $kind, $input['lines'] ?? [], $now, $positionInputs);
            ['lines' => $lines, 'shares' => $shares] = $this->withPositions($id, $order, $lines, $positionInputs, $current, null, $actor, $now);
            if (!$this->billings->update($id, $this->version($input), [
                'kind' => $kind, 'title' => $title, 'period_from' => $from, 'period_to' => $to,
                'recipient_customer_id' => $recipientId, 'recipient_address_key' => $addressKey,
                'notes' => $this->text($input['notes'] ?? '', 2000, 'Interne Bemerkung'), 'updated_at' => $now,
            ])) {
                throw new BillingConflictException();
            }
            $this->billings->replaceLines($id, $lines);
            $this->positionRepository->insertShares($shares);
            $this->billings->addEvent($id, 'updated', (string) $actor['id'], $now);
        });
        return $this->detail($id, $actor);
    }

    /** Entwürfe ohne Nummer dürfen gelöscht werden. @param array<string,mixed> $input @param array<string,mixed> $actor */
    public function deleteDraft(string $id, array $input, array $actor): array
    {
        $this->requireWrite($actor);
        $this->transaction(function () use ($id, $input): void {
            $this->draft($id);
            if (!$this->billings->deleteDraft($id, $this->version($input))) {
                throw new BillingConflictException();
            }
        });
        return ['deleted' => true];
    }

    /**
     * Vorbereiten: interne ABR-Nummer, unveränderlicher Stand und Empfänger-Snapshot. Abschläge
     * oder Rechnungen über dem aktuellen Auftragswert verlangen eine Bestätigung (8.6).
     *
     * @param array<string,mixed> $input @param array<string,mixed> $actor @return array<string,mixed>
     */
    public function prepare(string $id, array $input, array $actor): array
    {
        $this->requireWrite($actor);
        $now = Clock::now();
        $this->transaction(function () use ($id, $input, $actor, $now): void {
            $row = $this->draft($id);
            $order = $this->openOrder((string) $row['order_id']);
            if ((int) $row['version'] !== $this->version($input)) {
                throw new BillingConflictException();
            }
            $lines = $this->billings->lines($id);
            if ($lines === []) {
                throw new OrderValidationException(['Bitte mindestens eine Position erfassen.']);
            }
            $total = BigDecimal::zero();
            foreach ($lines as $line) {
                $total = $total->plus((string) $line['line_total']);
            }
            $final = $row['kind'] === 'final';
            self::assertPreparedTotal($final, $total);
            if ($final) {
                // Schlussrechnung (Phase 5.6): höchstens eine wirksame je Auftrag [E9]; Abschlagsverrechnung verbindlich prüfen.
                $this->assertSingleFinal((string) $order['id'], $id);
                $this->assertDeductions((string) $order['id'], $id, self::deductionInputs($lines));
            }
            // Phase 5.6.1: Schlussrechnung erst nach Erfassen/Verwerfen der übrigen vorbereiteten Abrechnungen;
            // umgekehrt keine weitere Abrechnung neben einer vorbereiteten Schlussrechnung.
            $this->assertPrepareSequence((string) $order['id'], $row);
            // Schutz (Phase 5.5.2.3): Aufmaßzeilen ohne Aufmaßanteile würden beim Vorbereiten nichts reservieren.
            if ($this->positions !== null) {
                $shares = $this->positionRepository->sharesForBilling($id);
                foreach ($lines as $line) {
                    if (($line['pricing_basis'] ?? null) === 'measured' && ($shares[(string) $line['id']] ?? []) === []) {
                        throw new OrderValidationException(['Position „' . $line['description'] . '“ hat keine Aufmaßzuordnung mehr. Bitte die Position im Entwurf entfernen und über „Leistungen übernehmen“ erneut übernehmen.']);
                    }
                }
            }
            if (trim((string) $row['title']) === '') {
                throw new OrderValidationException(['Bitte eine Bezeichnung angeben.']);
            }
            $snapshot = $this->recipientSnapshot((string) ($row['recipient_customer_id'] ?? $order['customer_id']), (string) $row['recipient_address_key'], true);
            if ($snapshot['addressStatus'] === 'delivery_only') {
                throw new OrderValidationException(['Für den Rechnungsempfänger ist nur eine Lieferadresse hinterlegt. Bitte im Entwurf bewusst eine Anschrift auswählen.']);
            }
            if ($snapshot['addressStatus'] === 'missing') {
                throw new OrderValidationException(['Die gewählte Anschrift des Rechnungsempfängers ist nicht mehr vorhanden. Bitte im Entwurf eine Anschrift auswählen.']);
            }
            // Vertragspositionen (Phase 5.5.2): Verfügbarkeit verbindlich prüfen, Beträge kumulativ neu
            // berechnen (D10) und Nachlass je Quelle anpassen – alles in derselben Transaktion.
            $positionNote = '';
            $warnings = [];
            if (array_filter($lines, static fn (array $line): bool => $line['line_kind'] === 'position') !== []) {
                [$lines, $warnings, $positionNote] = $this->preparePositions($id, $order, $lines, $actor, $now);
                $total = BigDecimal::zero();
                foreach ($lines as $line) {
                    $total = $total->plus((string) $line['line_total']);
                }
                self::assertPreparedTotal($final, $total);
            }
            // Rapportleistungen: Bewertung unverändert und noch verfügbar (exakt, in derselben Transaktion).
            $warnings = [...$warnings, ...$this->checkWorkReportLines($lines, $order)];
            // Reine Leistungsabrechnungen aus Positionen sind durch die Mengenprüfung begrenzt (auch anerkannte Mehrmengen).
            $positionOnly = array_filter($lines, static fn (array $line): bool => !in_array($line['line_kind'], ['position', 'amount_correction'], true)) === [];
            if ($positionOnly) {
                $this->confirmWarnings($warnings, ($input['confirm'] ?? false) === true);
            } else {
                $this->confirmContractLimits($order, (string) $row['kind'], $total, ($input['confirm'] ?? false) === true, $warnings);
            }
            $number = $this->numberRanges->allocate('billing', 'billing', $id, Uuid::v4(), new DateTimeImmutable($now));
            if (!$this->billings->update($id, (int) $row['version'], [
                'status' => 'prepared', 'billing_number' => $number, 'prepared_net_total' => Decimal::money($total),
                'recipient_customer_id' => $snapshot['customerId'], 'recipient_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'prepared_by_user_id' => (string) $actor['id'], 'prepared_at' => $now, 'updated_at' => $now,
            ])) {
                throw new BillingConflictException();
            }
            $this->billings->addEvent($id, 'prepared', (string) $actor['id'], $now, $positionNote);
            // Phase 5.7.2.1: Datengrundlage der Leistungsaufstellung mit dem Vorbereiten festschreiben – spätere
            // Änderungen an Auftrag, Objekt oder weiteren Rechnungen wirken nicht auf die Anlage.
            if (self::statementBlocker(['status' => 'prepared'] + ($this->billings->find($id) ?? [])) === null) {
                $this->billings->setStatementSnapshot($id, json_encode($this->buildStatementSource($id, $actor), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            }
            // PDF-001: Leistungsaufstellung (bei Schlussrechnungen beide Varianten) mit dem jetzt gültigen Stand archivieren.
            $this->finalization?->archive('billing', $id, $actor);
        });
        return $this->detail($id, $actor);
    }

    /**
     * Positionszeilen beim Vorbereiten: Konflikte (inzwischen reserviert oder abgerechnet) weisen ab,
     * Beträge und Nachlass werden gegen den aktuellen Verbrauch neu berechnet, erfasste Rechnungen
     * ohne Leistungszuordnung verlangen eine Bestätigung (D15), die im Verlauf festgehalten wird.
     *
     * @param array<string,mixed> $order
     * @param list<array<string,mixed>> $lines
     * @param array<string,mixed> $actor
     * @return array{0:list<array<string,mixed>>,1:list<array{key:string,message:string}>,2:string}
     */
    private function preparePositions(string $id, array $order, array $lines, array $actor, string $now): array
    {
        if ($this->positions === null) {
            throw new OrderValidationException(['Die Abrechnung aus Aufmaßen ist nicht verfügbar.']);
        }
        $this->assertReviewed($order);
        $context = $this->positions->context((string) $order['id'], $actor);
        $working = $this->positions->workingLines($lines, $this->positionRepository->sharesForBilling($id));
        $conflicts = $this->positions->conflicts($context, $working);
        if ($conflicts !== []) {
            throw new BillingConflictException(implode(' ', array_column($conflicts, 'message'))
                . ' Es wurde nichts vorbereitet. Bitte im Entwurf „Auf verfügbare Mengen kürzen“ wählen oder die Mengen anpassen.');
        }
        $others = array_values(array_filter($lines, static fn (array $line): bool => $line['line_kind'] !== 'position'
            && !($line['line_kind'] === 'amount_correction' && $line['target_source_type'] !== null)));
        $placeholders = [];
        foreach ($lines as $line) {
            if ($line['line_kind'] === 'position') {
                $placeholders[] = ['__position' => count($placeholders)];
            }
        }
        $inputs = array_map(static fn (array $line, int $index): array => ['lineId' => $line['lineId'], 'quantity' => (string) $line['quantity'],
            'description' => $line['description'], 'position' => $index + 1], $working, array_keys($working));
        ['lines' => $rows, 'shares' => $shares] = $this->withPositions($id, $order, [...$others, ...$placeholders], $inputs, $lines, null, $actor, $now);
        $this->billings->replaceLines($id, $rows);
        $this->positionRepository->insertShares($shares);
        $legacy = $this->legacyInvoices((string) $order['id']);
        $warnings = [];
        $note = '';
        if ($legacy !== []) {
            $list = implode('; ', array_map(static fn (array $invoice): string => ($invoice['kindLabel'] . ' ' . ($invoice['number'] ?? '')
                . ($invoice['date'] !== null ? ' vom ' . (new DateTimeImmutable((string) $invoice['date']))->format('d.m.Y') : '')
                . ': ' . number_format((float) $invoice['amount'], 2, ',', '.') . ' €'), $legacy));
            $warnings[] = ['key' => 'unassigned_invoices', 'message' => 'Für diesen Auftrag gibt es erfasste Rechnungen ohne Leistungszuordnung (' . $list
                . '). Calight kann nicht erkennen, ob diese Rechnungen Leistungen dieser Abrechnung bereits enthalten. Bitte vor dem Vorbereiten prüfen.'];
            $note = 'Vorbereitet trotz Rechnungen ohne Leistungszuordnung: ' . mb_substr($list, 0, 400);
        }
        return [$rows, $warnings, $note];
    }

    /** Vorbereitete Abrechnung ohne Beleg verwerfen; Nummer und Verlauf bleiben. @param array<string,mixed> $input @param array<string,mixed> $actor @return array<string,mixed> */
    public function discard(string $id, array $input, array $actor): array
    {
        $this->requireWrite($actor, true);
        $reason = $this->text($input['reason'] ?? '', 500, 'Begründung');
        if ($reason === '') {
            throw new OrderValidationException(['Bitte begründen, warum die Abrechnung verworfen wird.']);
        }
        $now = Clock::now();
        $this->transaction(function () use ($id, $input, $actor, $reason, $now): void {
            $row = $this->billings->find($id) ?? throw new OrderValidationException(['Abrechnung wurde nicht gefunden.']);
            if ($row['status'] !== 'prepared') {
                throw new OrderValidationException(['Nur vorbereitete Abrechnungen ohne erfasste Rechnung können verworfen werden.']);
            }
            if (!$this->billings->update($id, $this->version($input), [
                'status' => 'discarded', 'discard_reason' => $reason, 'discarded_by_user_id' => (string) $actor['id'], 'discarded_at' => $now, 'updated_at' => $now,
            ])) {
                throw new BillingConflictException();
            }
            $this->billings->addEvent($id, 'discarded', (string) $actor['id'], $now, $reason);
        });
        return $this->detail($id, $actor);
    }

    /**
     * Ablauf A: externe Rechnung zu einer vorbereiteten Abrechnung erfassen. Weicht der tatsächliche
     * Betrag ab, ist eine Begründung Pflicht [E5].
     *
     * @param array<string,mixed> $input
     * @param array{path:string,name:string}|null $upload
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function book(string $id, array $input, ?array $upload, array $actor): array
    {
        $this->requireWrite($actor, true);
        $external = $this->externalInput($input);
        $file = $upload !== null ? $this->acceptFile($id, $upload, $actor) : null;
        $now = Clock::now();
        try {
            $this->transaction(function () use ($id, $input, $actor, $external, $file, $now): void {
                $row = $this->billings->find($id) ?? throw new OrderValidationException(['Abrechnung wurde nicht gefunden.']);
                if ($row['status'] !== 'prepared') {
                    throw new OrderValidationException(['Eine Rechnung kann nur zu einer vorbereiteten Abrechnung erfasst werden.']);
                }
                if ($row['kind'] === 'final') {
                    // Erst mit der erfassten Rechnung wird die Verrechnung wirksam; Stand erneut prüfen (Phase 5.6).
                    $this->assertSingleFinal((string) $row['order_id'], $id);
                    $this->assertDeductions((string) $row['order_id'], $id, self::deductionInputs($this->billings->lines($id)));
                }
                $difference = $this->differenceFields((string) $row['kind'], (string) $row['prepared_net_total'], $external['external_net_total'],
                    $input['differenceKind'] ?? null, $input['differenceReason'] ?? '');
                $this->confirmWarnings($this->externalWarnings($external, $id, (string) $row['order_id']), ($input['confirm'] ?? false) === true);
                if (!$this->billings->update($id, $this->version($input), $external + $difference + [
                    'status' => 'booked', 'booked_by_user_id' => (string) $actor['id'], 'booked_at' => $now, 'updated_at' => $now,
                ])) {
                    throw new BillingConflictException();
                }
                $this->billings->addEvent($id, 'booked', (string) $actor['id'], $now, '', null, self::referenceValues($external + $difference));
                if ($file !== null) {
                    $this->billings->addFile($file);
                    $this->billings->addEvent($id, 'file_added', (string) $actor['id'], $now);
                }
            });
        } catch (Throwable $exception) {
            $this->discardStoredFile($file);
            throw $exception;
        }
        return $this->detail($id, $actor);
    }

    // -------------------------------------------------------------------------
    // Schlussrechnung und Abschlagsverrechnung (Phase 5.6, BILLING_CONCEPT 8.4a und 26)
    // -------------------------------------------------------------------------

    /**
     * Schlussrechnung vorschlagen: neuer Entwurf (Art „final“, Modus „remaining“) mit allen noch verfügbaren
     * Leistungen aus abgeschlossenen Aufmaßen (Vertrags- und Nachtragsmengen, anerkannte Mehrmengen,
     * abweichende Preise, wieder freigegebene Leistungen) und bewerteten Rapporten sowie mit allen noch
     * verrechenbaren Abschlägen als Vorschlag. Vertragsmengen ohne Aufmaß werden nie automatisch übernommen
     * („Nach Vertrag“ bleibt eine bewusste Auswahl mit Bestätigung, D6). Ein vorhandener Schlussrechnungsentwurf
     * wird wiederverwendet (wiederholte Anfragen, parallele Fenster); der Entwurf reserviert nichts.
     *
     * @param array<string,mixed> $input orderId, title
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    private function finalDraft(array $input, array $actor): array
    {
        $id = null;
        $reused = false;
        $now = Clock::now();
        $this->transaction(function () use ($input, $actor, $now, &$id, &$reused): void {
            $order = $this->openOrder((string) ($input['orderId'] ?? ''));
            $orderId = (string) $order['id'];
            foreach ($this->billings->forOrder($orderId) as $row) {
                if ($row['kind'] === 'final' && $row['status'] === 'draft') {
                    $id = (string) $row['id'];
                    $reused = true;
                    return;
                }
            }
            $this->assertReviewed($order);
            $this->assertSingleFinal($orderId, null);
            $id = Uuid::v4();
            $title = $this->text($input['title'] ?? '', 200, 'Bezeichnung');
            [$recipientId, $addressKey] = $this->defaultRecipient($order);
            $this->billings->insert([
                'id' => $id, 'kind' => 'final', 'final_mode' => 'remaining', 'status' => 'draft', 'origin' => 'prepared',
                'title' => $title !== '' ? $title : (string) $order['title'],
                'customer_id' => $order['customer_id'], 'order_id' => $orderId,
                'recipient_customer_id' => $recipientId, 'recipient_address_key' => $addressKey,
                'created_by_user_id' => (string) $actor['id'], 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->billings->addEvent($id, 'created', (string) $actor['id'], $now, 'Schlussrechnung mit allen noch verfügbaren Leistungen und Abschlägen vorgeschlagen.');
            $items = $order['order_type'] === 'offer' && $this->positions !== null ? $this->availableSegments($orderId, $actor) : [];
            $reportIds = [];
            foreach ($this->reportOverview($order, $actor)['reports'] as $report) {
                if ($report['selectable'] && self::availableQuantity($report['items'])->isPositive()) {
                    $reportIds[] = (string) $report['id'];
                }
            }
            if ($items !== [] || $reportIds !== []) {
                $this->fromSelection(['orderId' => $orderId, 'billingId' => $id, 'items' => $items, 'reportIds' => $reportIds, 'kind' => 'final', 'confirm' => true], $actor);
            }
            // Phase 5.6.1: Leistungszeitraum des Gesamtauftrags (nur erfasste Daten, nichts erfunden).
            [$from, $to] = $this->orderServicePeriod($order, $id, $actor);
            if ($from !== null || $to !== null) {
                $current = $this->billings->find($id);
                if ($current !== null) {
                    $this->billings->update($id, (int) $current['version'], ['period_from' => $from, 'period_to' => $to, 'updated_at' => $now]);
                }
            }
            $deductions = [];
            foreach ($this->progressOffsetRows($orderId, $id) as $offset) {
                if ($offset['lineId'] !== null && BigDecimal::of($offset['open'])->isPositive()) {
                    $deductions[] = ['relatedLineId' => $offset['lineId'], 'amount' => $offset['open'], 'position' => count($deductions) + 1];
                }
            }
            if ($deductions !== []) {
                $labels = $this->assertDeductions($orderId, $id, $deductions);
                $sort = count($this->billings->lines($id));
                $lines = [];
                foreach ($deductions as $deduction) {
                    $lines[] = $this->line($id, $orderId, ++$sort, 'progress_deduction', $labels[$deduction['relatedLineId']], null, '', null,
                        Decimal::money(BigDecimal::of($deduction['amount'])->negated()), $now) + ['related_line_id' => $deduction['relatedLineId']];
                }
                // Nur ergänzen: vorhandene Positionszeilen behalten ihre Aufmaßanteile.
                $this->billings->appendLines($lines);
            }
        });
        return $this->detail((string) $id, $actor) + ['reused' => $reused];
    }

    /**
     * Leistungszeitraum einer Schlussrechnung (Phase 5.6.1): frühestes bis spätestes erfasstes Leistungsdatum des
     * gesamten Auftrags – aus Aufmaßen, Rapporten, bisherigen Abrechnungen und dem Entwurf selbst. Fehlt ein Datum,
     * wird es nicht ergänzt; ohne jedes Datum bleibt der Zeitraum leer (Hinweis im Editor).
     *
     * @param array<string,mixed> $order
     * @param array<string,mixed> $actor
     * @return array{0:?string,1:?string}
     */
    private function orderServicePeriod(array $order, string $billingId, array $actor): array
    {
        $dates = [];
        $add = static function (mixed ...$values) use (&$dates): void {
            foreach ($values as $value) {
                if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1) {
                    $dates[] = substr($value, 0, 10);
                }
            }
        };
        foreach ($this->billings->forOrder((string) $order['id']) as $row) {
            if ((string) $row['id'] === $billingId || in_array($row['status'], ['prepared', 'booked'], true)) {
                $add($row['period_from'] ?? null, $row['period_to'] ?? null);
            }
        }
        if ($order['order_type'] === 'offer' && $this->positions !== null) {
            foreach ($this->positions->measurementStates($this->positions->context((string) $order['id'], $actor)) as $measurement) {
                $add($measurement['serviceFrom'] ?? null, $measurement['serviceTo'] ?? null);
            }
        }
        foreach ($this->reportOverview($order, $actor)['reports'] as $report) {
            if (!$report['superseded']) {
                $add($report['workDate'] ?? null, $report['workDateTo'] ?? null);
            }
        }
        if ($dates === []) {
            return [null, null];
        }
        sort($dates);
        return [$dates[0], $dates[count($dates) - 1]];
    }

    /**
     * Alle noch verfügbaren Aufmaßbeiträge mit Preisgrundlage, begrenzt durch die freie Menge der
     * Preisgrundlage (gleiche Regeln wie die Leistungsauswahl; Prüfung erneut in take()).
     *
     * @param array<string,mixed> $actor
     * @return list<array{segment:string,quantity:string}>
     */
    private function availableSegments(string $orderId, array $actor): array
    {
        /** @var PositionBillingState $state */
        $state = $this->positions->context($orderId, $actor)['state'];
        $room = [];
        $items = [];
        foreach ($state->segments() as $segmentId => $segment) {
            $potKey = $segment['pot'];
            if ($potKey === null || ($state->pot($potKey)['byContract'] ?? false)) {
                continue;
            }
            $room[$potKey] ??= $state->potAvailable($potKey);
            $quantity = BigDecimal::min($state->segmentAvailable($segmentId), $room[$potKey]);
            if ($quantity->isPositive()) {
                $room[$potKey] = $room[$potKey]->minus($quantity);
                $items[] = ['segment' => (string) $segmentId, 'quantity' => (string) $quantity->toScale(Decimal::QUANTITY_SCALE)];
            }
        }
        return $items;
    }

    /**
     * RC-040: noch nicht vollständig verrechnete Abschlagsrechnungen eines Auftrags als Hinweis beim Anlegen und
     * Vorbereiten weiterer Rechnungen. Reine Anzeige aus progressOffsetRows (keine eigene Rechenlogik, keine Sperre).
     * Zahlungen zu Ausgangsrechnungen erfasst Calight nicht; ein Zahlungsstatus wird deshalb nicht ausgegeben.
     * „unsettled“: nichts verrechnet oder vorbereitet; „partial“: teilweise verrechnet bzw. in einer
     * vorbereiteten Schlussrechnung vorgesehen. Vollständig verrechnete Abschläge erscheinen nicht.
     *
     * @return list<array{billingId:string,number:?string,date:?string,effective:string,deducted:string,reserved:string,open:string,state:string}>
     */
    private function openProgress(string $orderId): array
    {
        $result = [];
        foreach ($this->progressOffsetRows($orderId, null) as $offset) {
            if (!BigDecimal::of((string) $offset['open'])->isPositive()) {
                continue;
            }
            $used = BigDecimal::of((string) $offset['deducted'])->plus((string) $offset['reserved']);
            $result[] = [
                'billingId' => $offset['billingId'], 'number' => $offset['number'], 'date' => $offset['date'],
                'effective' => $offset['effective'], 'deducted' => $offset['deducted'], 'reserved' => $offset['reserved'],
                'open' => $offset['open'], 'state' => $used->isPositive() ? 'partial' : 'unsettled',
            ];
        }
        return $result;
    }

    /**
     * Abschläge eines Auftrags mit Verrechnungsstand (Anzeige im Entwurf, Prüfung beim Speichern,
     * Vorbereiten und Erfassen). Wirksam ist der Abschlagsbetrag einschließlich Korrekturen und Stornos;
     * verrechnet sind Abzüge erfasster, nicht stornierter Rechnungen; vorbereitete Rechnungen schützen
     * ihre Abzüge; Entwürfe reservieren nichts.
     *
     * @return list<array<string,mixed>>
     */
    private function progressOffsetRows(string $orderId, ?string $billingId): array
    {
        $rows = $this->billings->forOrder($orderId);
        $chain = new BillingChain($rows);
        $byId = $chain->byId();
        $amountLines = [];
        $used = [];
        foreach ($this->billings->linesForOrder($orderId) as $line) {
            $owner = $byId[(string) $line['billing_id']] ?? null;
            if ($owner === null) {
                continue;
            }
            if ($line['line_kind'] === 'progress_amount' && $owner['kind'] === 'progress') {
                $amountLines[(string) $owner['id']] ??= (string) $line['id'];
                continue;
            }
            if ($line['line_kind'] !== 'progress_deduction' || $line['related_line_id'] === null) {
                continue;
            }
            $value = BigDecimal::of((string) $line['line_total'])->abs();
            $target = (string) $line['related_line_id'];
            $bucket = match (true) {
                (string) $owner['id'] === $billingId => 'inDraft',
                $owner['status'] === 'booked' && $chain->state((string) $owner['id'])['key'] !== 'cancelled' => 'deducted',
                $owner['status'] === 'prepared' => 'reserved',
                default => null,
            };
            if ($bucket !== null) {
                $used[$target][$bucket] = ($used[$target][$bucket] ?? BigDecimal::zero())->plus($value);
                if ($bucket !== 'inDraft') {
                    $used[$target]['documents'][] = self::documentName($owner);
                }
            }
        }
        $result = [];
        foreach ($rows as $row) {
            if ($row['kind'] !== 'progress' || $row['status'] !== 'booked') {
                continue;
            }
            $lineId = $amountLines[(string) $row['id']] ?? null;
            $effective = $chain->remaining((string) $row['id']);
            $usage = $lineId !== null ? ($used[$lineId] ?? []) : [];
            $deducted = $usage['deducted'] ?? BigDecimal::zero();
            $reserved = $usage['reserved'] ?? BigDecimal::zero();
            $open = $effective->minus($deducted)->minus($reserved);
            $state = $chain->state((string) $row['id']);
            $result[] = [
                'billingId' => (string) $row['id'], 'lineId' => $lineId,
                'number' => $row['external_number'] ?? null, 'billingNumber' => $row['billing_number'] ?? null, 'date' => $row['external_date'] ?? null,
                'title' => (string) $row['title'], 'label' => self::progressLabel($row),
                'original' => Decimal::money(BigDecimal::of((string) ($row['external_net_total'] ?? '0'))),
                'effective' => Decimal::money($effective),
                'deducted' => Decimal::money($deducted), 'reserved' => Decimal::money($reserved),
                'inDraft' => Decimal::money($usage['inDraft'] ?? BigDecimal::zero()),
                'open' => Decimal::money($open->isNegative() ? BigDecimal::zero() : $open),
                'documents' => array_values(array_unique($usage['documents'] ?? [])),
                'state' => $state['key'], 'stateLabel' => $state['label'] ?? '',
                // Altbestand ohne Abschlagszeile: Betrag bekannt, aber nicht über eine Schlussrechnung verrechenbar.
                'deductible' => $lineId !== null && $open->isPositive(),
            ];
        }
        usort($result, static fn (array $a, array $b): int => [(string) $a['date'], (string) $a['number']] <=> [(string) $b['date'], (string) $b['number']]);
        return $result;
    }

    /**
     * Abschlagsverrechnung prüfen (Speichern, Vorbereiten, Erfassen; immer in der laufenden Transaktion):
     * nur wirksame Abschläge desselben Auftrags, je Abschlag höchstens einmal je Rechnung und höchstens bis
     * zum noch verrechenbaren Betrag (wirksam − verrechnet − anderweitig vorbereitet). Liefert die
     * Bezeichnung je Abschlagszeile.
     *
     * @param list<array{relatedLineId:string,amount:string,position:int}> $deductions
     * @return array<string,string> Abschlagszeile → Bezeichnung
     */
    private function assertDeductions(string $orderId, string $billingId, array $deductions): array
    {
        $offsets = [];
        foreach ($this->progressOffsetRows($orderId, $billingId) as $offset) {
            if ($offset['lineId'] !== null) {
                $offsets[$offset['lineId']] = $offset;
            }
        }
        $labels = [];
        foreach ($deductions as $deduction) {
            $offset = $offsets[$deduction['relatedLineId']] ?? null;
            $label = 'Abschlagsverrechnung ' . $deduction['position'];
            if ($offset === null) {
                throw new OrderValidationException([$label . ': Der Abschlag gehört nicht zu diesem Auftrag oder ist nicht als Rechnung erfasst. Bitte die Seite neu laden.']);
            }
            if (isset($labels[$deduction['relatedLineId']])) {
                throw new OrderValidationException([$offset['label'] . ' ist mehrfach enthalten. Jeder Abschlag wird je Schlussrechnung nur einmal verrechnet.']);
            }
            if (BigDecimal::of($deduction['amount'])->isGreaterThan($offset['open'])) {
                throw new BillingConflictException($offset['label'] . ': noch verrechenbar ' . self::euro(BigDecimal::of($offset['open'])) . ', angegeben ' . self::euro(BigDecimal::of($deduction['amount']))
                    . ($offset['state'] === 'cancelled' ? '. Der Abschlag ist storniert.' : '. Bereits verrechnete, vorbereitete oder durch Korrekturen geminderte Beträge werden nicht erneut verrechnet.')
                    . ' Bitte den Betrag anpassen.');
            }
            $labels[$deduction['relatedLineId']] = $offset['label'];
        }
        return $labels;
    }

    /** Verrechnete bzw. zur Verrechnung vorbereitete Beträge eines Abschlags (Schutz bei Korrekturen). */
    private function deductedFrom(string $orderId, string $progressId): BigDecimal
    {
        foreach ($this->progressOffsetRows($orderId, null) as $offset) {
            if ($offset['billingId'] === $progressId) {
                return BigDecimal::of($offset['deducted'])->plus($offset['reserved']);
            }
        }
        return BigDecimal::zero();
    }

    /**
     * Höchstens eine wirksame Schlussrechnung je Auftrag [E9]: keine weitere vorbereitete oder erfasste,
     * nicht stornierte. Später hinzukommende Leistungen werden als Rechnung abgerechnet.
     */
    private function assertSingleFinal(string $orderId, ?string $exceptId): void
    {
        $rows = $this->billings->forOrder($orderId);
        $chain = new BillingChain($rows);
        foreach ($rows as $row) {
            if ($row['kind'] !== 'final' || (string) $row['id'] === $exceptId) {
                continue;
            }
            if ($row['status'] === 'prepared') {
                throw new OrderValidationException(['Für diesen Auftrag ist bereits eine Schlussrechnung vorbereitet (' . self::documentName($row) . '). Bitte diese erfassen oder verwerfen.']);
            }
            if ($row['status'] === 'booked' && $chain->state((string) $row['id'])['key'] !== 'cancelled') {
                throw new OrderValidationException(['Für diesen Auftrag ist bereits eine Schlussrechnung erfasst (' . self::documentName($row) . '). '
                    . 'Später hinzugekommene Leistungen bitte als Rechnung abrechnen; soll die Schlussrechnung ersetzt werden, sie zuerst stornieren.']);
            }
        }
    }

    /**
     * Andere vorbereitete Abrechnungen desselben Auftrags (Phase 5.6.1): Nummer, Art, Rechnungsbetrag und
     * Leistungswert (Abschläge ohne Leistungswert). Grundlage für Hinweis und Sperre der Schlussrechnung.
     *
     * @return list<array{id:string,number:string,title:string,kind:string,kindLabel:string,netTotal:string,performance:string}>
     */
    private function otherPrepared(string $orderId, ?string $exceptId): array
    {
        $result = [];
        foreach ($this->billings->forOrder($orderId) as $row) {
            if ($row['status'] !== 'prepared' || (string) $row['id'] === $exceptId) {
                continue;
            }
            $performance = BigDecimal::zero();
            foreach ($row['kind'] === 'progress' ? [] : $this->billings->lines((string) $row['id']) as $line) {
                if (in_array($line['line_kind'], BillingCalculator::PERFORMANCE_LINES, true) && ($line['effect'] ?? 'billed') === 'billed') {
                    $performance = $performance->plus((string) $line['line_total']);
                }
            }
            $result[] = [
                'id' => (string) $row['id'], 'number' => (string) $row['billing_number'], 'title' => (string) $row['title'],
                'kind' => (string) $row['kind'], 'kindLabel' => self::KIND_LABELS[$row['kind']] ?? (string) $row['kind'],
                'netTotal' => Decimal::money(BigDecimal::of((string) ($row['prepared_net_total'] ?? '0'))), 'performance' => Decimal::money($performance),
            ];
        }
        return $result;
    }

    /**
     * Reihenfolge beim Vorbereiten (Phase 5.6.1): Eine Schlussrechnung fasst den Stand zusammen und wird erst
     * vorbereitet, wenn keine andere Abrechnung des Auftrags mehr vorbereitet ist. Solange eine Schlussrechnung
     * vorbereitet ist, wird keine weitere Abrechnung vorbereitet (später hinzugekommene Leistungen nach ihrer Erfassung).
     *
     * @param array<string,mixed> $row
     */
    private function assertPrepareSequence(string $orderId, array $row): void
    {
        $others = $this->otherPrepared($orderId, (string) $row['id']);
        if ($row['kind'] === 'final') {
            if ($others !== []) {
                $list = implode(', ', array_map(static fn (array $other): string => $other['kindLabel'] . ' ' . $other['number'] . ' (' . self::euro($other['netTotal']) . ')', $others));
                throw new OrderValidationException(['Die Schlussrechnung kann erst vorbereitet werden, wenn keine weitere Abrechnung dieses Auftrags vorbereitet ist: ' . $list
                    . '. Bitte zuerst die Rechnung erfassen oder die Abrechnung verwerfen und danach die Schlussrechnung prüfen.']);
            }
            return;
        }
        foreach ($others as $other) {
            if ($other['kind'] === 'final') {
                throw new OrderValidationException(['Für diesen Auftrag ist die Schlussrechnung ' . $other['number'] . ' vorbereitet. '
                    . 'Bitte zuerst die Schlussrechnung erfassen oder verwerfen; danach kann diese Abrechnung vorbereitet werden.']);
            }
        }
    }

    /** @param list<array<string,mixed>> $rows Belege eines Auftrags @return array{id:string,number:string,status:string}|null */
    private function effectiveFinal(array $rows): ?array
    {
        $chain = new BillingChain($rows);
        foreach ($rows as $row) {
            if ($row['kind'] === 'final' && ($row['status'] === 'prepared' || ($row['status'] === 'booked' && $chain->state((string) $row['id'])['key'] !== 'cancelled'))) {
                return ['id' => (string) $row['id'], 'number' => (string) ($row['external_number'] ?: $row['billing_number']), 'status' => (string) $row['status']];
            }
        }
        return null;
    }

    /** Nettosumme beim Vorbereiten: Schlussrechnungen dürfen 0,00 € ergeben, nie weniger (Überdeckung sichtbar, keine stille Kappung). */
    private static function assertPreparedTotal(bool $final, BigDecimal $total): void
    {
        if (!$final && !$total->isPositive()) {
            throw new OrderValidationException(['Die Nettosumme muss größer als 0 € sein.']);
        }
        if ($final && $total->isNegative()) {
            throw new OrderValidationException(['Die verrechneten Abschläge übersteigen die abzurechnenden Leistungen um ' . self::euro($total->negated()) . ' (Überdeckung). '
                . 'Bitte die Verrechnung kürzen; der nicht verrechnete Abschlagsrest bleibt offen sichtbar und wird außerhalb von Calight geklärt, z. B. durch eine Rechnungskorrektur des Abschlags. '
                . 'Calight erzeugt keine Gutschrift und bucht nichts automatisch aus.']);
        }
    }

    /** @param list<array<string,mixed>> $lines @return list<array{relatedLineId:string,amount:string,position:int}> */
    private static function deductionInputs(array $lines): array
    {
        $result = [];
        foreach ($lines as $line) {
            if ($line['line_kind'] === 'progress_deduction') {
                $result[] = ['relatedLineId' => (string) $line['related_line_id'], 'amount' => Decimal::money(BigDecimal::of((string) $line['line_total'])->abs()), 'position' => count($result) + 1];
            }
        }
        return $result;
    }

    /** @param array<string,mixed> $row */
    private static function progressLabel(array $row): string
    {
        $number = (string) ($row['external_number'] ?? '') !== '' ? (string) $row['external_number'] : (string) ($row['billing_number'] ?? '');
        $date = $row['external_date'] !== null && $row['external_date'] !== '' ? ' vom ' . self::germanDate((string) $row['external_date']) : '';
        return trim('Abschlagsrechnung ' . $number) . $date;
    }

    /**
     * Schlussrechnung im Detail (Phase 5.6): Abschläge mit Verrechnungsstand, Zusammenfassung und – im Entwurf
     * eines Angebotsauftrags – offene Restmengen ohne Entscheidung.
     *
     * @param array<string,mixed> $row
     * @param list<array<string,mixed>> $lines
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    private function finalView(array $row, array $lines, array $order, array $actor): array
    {
        $orderId = (string) $order['id'];
        // Im Entwurf zählen eigene Zeilen als „diese Rechnung“; ab dem Vorbereiten als vorbereitet bzw. verrechnet.
        $offsets = $this->progressOffsetRows($orderId, $row['status'] === 'draft' ? (string) $row['id'] : null);
        $services = BigDecimal::zero();
        $deductions = BigDecimal::zero();
        foreach ($lines as $line) {
            if ($line['line_kind'] === 'progress_deduction') {
                $deductions = $deductions->plus(BigDecimal::of((string) $line['line_total'])->abs());
            } else {
                $services = $services->plus((string) $line['line_total']);
            }
        }
        $summary = $this->summary($order);
        $previous = BigDecimal::of((string) $summary['billedPerformanceNetTotal']);
        $own = $row['status'] === 'booked' && (new BillingChain($this->billings->forOrder($orderId)))->state((string) $row['id'])['key'] !== 'cancelled';
        if ($own) {
            // Eigene Leistungen nicht doppelt als „bereits abgerechnet“ ausweisen.
            foreach ($lines as $line) {
                if (in_array($line['line_kind'], BillingCalculator::PERFORMANCE_LINES, true) && $line['effect'] === 'billed') {
                    $previous = $previous->minus((string) $line['line_total']);
                }
            }
        }
        $remaining = $services->minus($deductions);
        $draft = $row['status'] === 'draft';
        $remainders = $draft && $order['order_type'] === 'offer' && $this->positions !== null ? $this->positions->remainders($orderId, $actor) : null;
        // Phase 5.6.1: anderweitig vorbereitete Abrechnungen (nur Entwurf: Hinweis mit Direktlink, Vorbereiten gesperrt).
        $prepared = $draft ? $this->otherPrepared($orderId, (string) $row['id']) : [];
        $preparedPerformance = array_reduce($prepared, static fn (BigDecimal $sum, array $other): BigDecimal => $sum->plus($other['performance']), BigDecimal::zero());
        return [
            'mode' => $row['final_mode'],
            'offsets' => $offsets,
            'summary' => [
                // Gesamtleistung = bereits abgerechnet + anderweitig vorbereitet + diese Rechnung (jede Leistung genau einmal);
                // nicht Vertragswert (vereinbart) und nicht Erlösprognose (erwartet), die getrennt ausgewiesen werden.
                'previousPerformance' => Decimal::money($previous),
                'preparedPerformance' => Decimal::money($preparedPerformance),
                'currentServices' => Decimal::money($services),
                'totalPerformance' => Decimal::money($previous->plus($preparedPerformance)->plus($services)),
                'deductions' => Decimal::money($deductions),
                'remaining' => Decimal::money($remaining),
                'overage' => Decimal::money($remaining->isNegative() ? $remaining->negated() : BigDecimal::zero()),
                'unassigned' => (string) $summary['unassignedNetTotal'],
                'preparedOthers' => Decimal::money(array_reduce($prepared, static fn (BigDecimal $sum, array $other): BigDecimal => $sum->plus($other['netTotal']), BigDecimal::zero())),
                'contract' => $summary['currentContractNetTotal'],
            ],
            'prepared' => $prepared,
            'missing' => $draft ? $this->missingInFinal($order, (string) $row['id'], $lines, $actor) : null,
            'remainders' => $remainders,
        ];
    }

    /** Belegarten mit Leistungsaufstellung (Phase 5.7.2): in Calight vorbereitete Rechnungen eines Auftrags. */
    public const STATEMENT_KINDS = ['invoice', 'partial', 'progress', 'final'];

    /**
     * Ob und warum es zu einer Abrechnung eine Leistungsaufstellung gibt (Phase 5.7.2). Nacherfasste Belege
     * haben keine Einzelpositionen; Korrekturen, Storni und Ausbuchungen sind keine Rechnungsanlagen.
     *
     * @param array<string,mixed> $row
     */
    public static function statementBlocker(array $row): ?string
    {
        return match (true) {
            !in_array($row['kind'], self::STATEMENT_KINDS, true) => 'Für diese Belegart gibt es keine Leistungsaufstellung.',
            $row['origin'] !== 'prepared' => 'Nacherfasste Rechnungen enthalten keine Einzelpositionen; eine Leistungsaufstellung gibt es nur für in Calight vorbereitete Abrechnungen.',
            $row['order_id'] === null => 'Die Abrechnung ist keinem Auftrag zugeordnet.',
            default => null,
        };
    }

    /**
     * Datengrundlage der Leistungsaufstellung (Phase 5.7.2): die gespeicherten Abrechnungszeilen mit ihrer
     * Herkunft (Leistungsverzeichnis, Aufmaße, Rapporte), der Empfänger-Snapshot und – bei Schlussrechnungen –
     * die Zusammenfassung aus finalView sowie die Zeilen der früheren wirksamen Rechnungen. Es wird nichts
     * neu berechnet; Summen entstehen ausschließlich aus gespeicherten Zeilenbeträgen bzw. finalView.
     *
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function statementSource(string $id, array $actor): array
    {
        $this->requireRead($actor);
        $row = $this->billings->find($id) ?? throw new OrderValidationException(['Abrechnung wurde nicht gefunden.']);
        $blocker = self::statementBlocker($row);
        if ($blocker !== null) {
            throw new OrderValidationException([$blocker]);
        }
        $snapshot = $row['status'] !== 'draft' && is_string($row['statement_snapshot'] ?? null) ? json_decode($row['statement_snapshot'], true) : null;
        if (!is_array($snapshot)) {
            // Entwurf bzw. vor 5.7.2.1 vorbereitete Abrechnung: Ermittlung aus dem aktuellen Stand.
            return $this->buildStatementSource($id, $actor);
        }
        // Vor Migration 0085 festgeschriebene Stände führen das Objekt als projectNumber/projectName; der
        // Snapshot bleibt unverändert gespeichert und wird nur beim Lesen auf die heutigen Schlüssel abgebildet.
        foreach (['projectNumber' => 'objectNumber', 'projectName' => 'objectName'] as $legacy => $current) {
            if (is_array($snapshot['order'] ?? null) && array_key_exists($legacy, $snapshot['order'])) {
                $snapshot['order'][$current] ??= $snapshot['order'][$legacy];
                unset($snapshot['order'][$legacy]);
            }
        }
        // Festgeschriebener Stand vom Vorbereiten; aktuell sind nur Status, Storno und die erfassten Rechnungsangaben.
        $chain = new BillingChain($this->billings->forOrder((string) $row['order_id']));
        $item = $this->listItem($row);
        $snapshot['billing'] = ['status' => $row['status'], 'cancelled' => $chain->state($id)['key'] === 'cancelled',
            'externalNumber' => $row['external_number'], 'externalDate' => $row['external_date'], 'externalNetTotal' => $row['external_net_total'],
            'hasDifference' => $item['hasDifference'], 'difference' => $item['difference'], 'differenceKindLabel' => $item['differenceKindLabel']] + $snapshot['billing'];
        $snapshot['conflicts'] = 0;
        return $snapshot;
    }

    /**
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    private function buildStatementSource(string $id, array $actor): array
    {
        $row = $this->billings->find($id) ?? throw new OrderValidationException(['Abrechnung wurde nicht gefunden.']);
        $orderId = (string) $row['order_id'];
        $order = $this->billings->orderState($orderId) ?? throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
        $rows = $this->billings->forOrder($orderId);
        $chain = new BillingChain($rows);
        $lines = $this->billings->lines($id);
        $context = null;
        $measurements = [];
        $reports = [];
        $describe = function (array $billingLines, string $billingId) use (&$context, &$measurements, &$reports, $orderId, $actor): array {
            $shares = [];
            if (array_filter($billingLines, static fn (array $line): bool => in_array($line['line_kind'], ['position', 'amount_correction'], true)) !== []) {
                if ($context === null && $this->positions !== null) {
                    $context = $this->positions->context($orderId, $actor);
                }
                $shares = $this->positionRepository->sharesForBilling($billingId);
            }
            $result = [];
            foreach ($billingLines as $line) {
                // Nicht berechnete Mengen (Verzicht) sind keine abgerechnete Leistung.
                if ($line['effect'] !== 'billed') {
                    continue;
                }
                $entry = ['lineId' => (string) $line['id'], 'kind' => (string) $line['line_kind'], 'description' => (string) $line['description'], 'quantity' => $line['quantity'], 'unit' => (string) $line['unit'],
                    'unitPrice' => $line['unit_price'], 'total' => Decimal::money(BigDecimal::of((string) $line['line_total'])), 'position' => null, 'reportId' => null,
                    'sourceKey' => null, 'sourceLabel' => ''];
                if ($line['line_kind'] === 'position' && $context !== null) {
                    $origin = $this->positions->origin($context, $line, $shares[(string) $line['id']] ?? []);
                    foreach ($origin['measurements'] as $measurement) {
                        $measurements[(string) $measurement['id']] = ['number' => (string) $measurement['number'], 'date' => $measurement['date'], 'title' => (string) $measurement['title']];
                    }
                    $entry['position'] = ['key' => $origin['key'], 'number' => $origin['number'], 'shortText' => $origin['shortText'] !== '' ? $origin['shortText'] : (string) $line['description'],
                        'longText' => $origin['longText'], 'titles' => $origin['titles'], 'lvOrder' => $origin['lvOrder'], 'basis' => $origin['basis'],
                        'decision' => $origin['decision']['label'] ?? null, 'decisionId' => $line['quantity_decision_id'],
                        'measurements' => array_values(array_unique(array_column($origin['measurements'], 'number')))];
                    $entry['sourceKey'] = $origin['sourceKey'];
                    $entry['sourceLabel'] = $origin['sourceLabel'];
                } elseif ($line['line_kind'] === 'amount_correction' && ($line['target_source_type'] ?? null) !== null) {
                    $entry['sourceKey'] = $line['target_source_type'] . ':' . $line['target_source_id'];
                    $entry['sourceLabel'] = (string) ($context['sourceLabels'][$entry['sourceKey']] ?? '');
                } elseif ($line['line_kind'] === 'work_report_item') {
                    $entry['reportId'] = (string) $line['work_report_id'];
                    $reports[(string) $line['work_report_id']] = true;
                }
                $result[] = $entry;
            }
            return $result;
        };
        $own = $describe($lines, $id);

        $byBilling = [];
        $ownerOfLine = [];
        $byId = $chain->byId();
        if ($row['kind'] === 'final') {
            foreach ($this->billings->linesForOrder($orderId) as $line) {
                $byBilling[(string) $line['billing_id']][] = $line;
                $ownerOfLine[(string) $line['id']] = $byId[(string) $line['billing_id']] ?? null;
            }
            // Verrechnete Abschläge mit Beleg (Rechnungsnummer und Datum der Abschlagsrechnung).
            foreach ($lines as $index => $line) {
                $owner = $line['line_kind'] === 'progress_deduction' && $line['related_line_id'] !== null ? ($ownerOfLine[(string) $line['related_line_id']] ?? null) : null;
                if ($owner === null) {
                    continue;
                }
                foreach ($own as $entryIndex => $entry) {
                    if ($entry['kind'] === 'progress_deduction' && ($entry['lineId'] ?? null) === (string) $line['id']) {
                        $own[$entryIndex]['document'] = self::statementDocument($owner);
                    }
                }
            }
        }

        // Frühere wirksame Rechnungen desselben Auftrags (für die Gesamtleistungsaufstellung der Schlussrechnung).
        $previous = [];
        if ($row['kind'] === 'final') {
            // Leistungsfreigaben durch gebuchte Korrekturen je ursprünglichem Beleg: freigegebene (und ggf. erneut
            // abgerechnete) Leistung zählt dort nicht mehr – keine Leistung erscheint doppelt.
            $releases = [];
            $statement = $this->pdo->prepare("SELECT r.* FROM billing_releases r JOIN billings c ON c.id = r.billing_id
                WHERE r.order_id = :order AND c.status = 'booked' AND c.kind IN ('credit', 'cancellation') ORDER BY r.created_at, r.rowid");
            $statement->execute(['order' => $orderId]);
            $released = [];
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $release) {
                $releases[(string) $release['source_billing_id']][] = $release;
                $value = BigDecimal::of((string) $release['amount'])->plus((string) ($release['discount_amount'] ?? '0'));
                $released[(string) $release['source_billing_id']] = ($released[(string) $release['source_billing_id']] ?? BigDecimal::zero())
                    ->plus($release['direction'] === 'release' ? $value : $value->negated());
            }
            $allocated = $this->allocatedByBilling($orderId);
            foreach (array_reverse($rows) as $other) {
                if ((string) $other['id'] === $id || $other['status'] !== 'booked' || !in_array($other['kind'], [...self::SERVICE_KINDS, 'replacement'], true)
                    || $chain->state((string) $other['id'])['key'] === 'cancelled') {
                    continue;
                }
                $otherLines = array_values(array_filter($describe($byBilling[(string) $other['id']] ?? [], (string) $other['id']),
                    // Nur Leistungszeilen und Nachlässe; Beträge ohne Leistungszuordnung erscheinen in der Zusammenfassung.
                    static fn (array $line): bool => in_array($line['kind'], [...BillingCalculator::PERFORMANCE_LINES, 'amount_correction'], true)));
                // Phase 5.7.2.1: nachträglich eindeutig zugeordnete Positionen erscheinen als Einzelpositionen.
                array_push($otherLines, ...$this->allocatedStatementLines((string) $other['id'], $context, $orderId, $actor, $measurements));
                array_push($otherLines, ...self::releasedStatementLines($otherLines, $releases[(string) $other['id']] ?? []));
                // Wirksame Leistung des Belegs wie in der Auftragsübersicht (BillingCalculator): eigene Leistungszeilen
                // + nachträgliche Zuordnungen − Freigaben durch Korrekturen. Nicht einzeln aufgeführte Anteile
                // (z. B. zugeordnete Rapportleistungen) weist die Zusammenfassung gesondert aus.
                $amount = BigDecimal::of($allocated[(string) $other['id']] ?? '0')->minus($released[(string) $other['id']] ?? BigDecimal::zero());
                foreach ($byBilling[(string) $other['id']] ?? [] as $line) {
                    if ($line['effect'] === 'billed' && (in_array($line['line_kind'], BillingCalculator::PERFORMANCE_LINES, true)
                        || ($line['line_kind'] === 'amount_correction' && ($line['target_source_type'] ?? null) !== null))) {
                        $amount = $amount->plus((string) $line['line_total']);
                    }
                }
                $previous[] = ['id' => (string) $other['id'], 'label' => self::documentName($other), 'number' => $other['billing_number'], 'date' => $other['external_date'],
                    'document' => self::statementDocument($other), 'amount' => Decimal::money($amount), 'lines' => $otherLines];
            }
        }

        $reportRows = [];
        foreach ($this->reportBilling->reports(array_keys($reports)) as $report) {
            $reportRows[(string) $report['id']] = ['number' => (string) $report['report_number'], 'from' => $report['labor_from'] ?? $report['work_date'],
                'to' => $report['labor_to'] ?? $report['work_date_to'], 'description' => (string) $report['description']];
        }
        $site = $this->pdo->prepare('SELECT site_street, site_house_number, site_postal_code, site_city FROM objects WHERE id = :id');
        $site->execute(['id' => (string) ($order['object_id'] ?? '')]);
        $siteRow = $site->fetch(PDO::FETCH_ASSOC) ?: [];
        $siteLine = trim(trim((string) ($siteRow['site_street'] ?? '') . ' ' . (string) ($siteRow['site_house_number'] ?? '')) . ', '
            . trim((string) ($siteRow['site_postal_code'] ?? '') . ' ' . (string) ($siteRow['site_city'] ?? '')), ', ');
        $conflicts = $row['status'] === 'draft' ? count($this->detail($id, $actor)['positionConflicts']) : 0;
        $item = $this->listItem($row);
        $state = $chain->state($id);
        return [
            'billing' => [
                'id' => $id, 'number' => $row['billing_number'], 'kind' => $row['kind'], 'kindLabel' => self::KIND_LABELS[$row['kind']] ?? $row['kind'],
                'status' => $row['status'], 'cancelled' => $state['key'] === 'cancelled', 'title' => (string) $row['title'],
                'periodFrom' => $row['period_from'], 'periodTo' => $row['period_to'], 'preparedAt' => $row['prepared_at'], 'createdAt' => $row['created_at'],
                'externalNumber' => $row['external_number'], 'externalDate' => $row['external_date'], 'externalNetTotal' => $row['external_net_total'],
                'preparedNetTotal' => $row['prepared_net_total'], 'hasDifference' => $item['hasDifference'], 'difference' => $item['difference'],
                'differenceKindLabel' => $item['differenceKindLabel'],
            ],
            'recipient' => $this->recipientView($row),
            'order' => ['number' => (string) $order['order_number'], 'title' => (string) $order['title'], 'customerNumber' => (string) ($order['customer_number'] ?? ''),
                'objectNumber' => (string) ($order['object_number'] ?? ''), 'objectName' => (string) ($order['object_name'] ?? ''), 'site' => $siteLine],
            'lines' => $own,
            'previous' => $previous,
            'reports' => $reportRows,
            'measurements' => $measurements,
            'final' => $row['kind'] === 'final' ? $this->finalView($row, $lines, $order, $actor) : null,
            'conflicts' => $conflicts,
        ];
    }

    /**
     * Beleg in der Leistungsaufstellung: Art, maßgebliche Nummer (externe Rechnungsnummer, sonst
     * Abrechnungsnummer) und Rechnungsdatum.
     *
     * @param array<string,mixed> $row
     * @return array{kindLabel:string,number:string,date:?string}
     */
    private static function statementDocument(array $row): array
    {
        $external = trim((string) ($row['external_number'] ?? ''));
        return ['kindLabel' => self::KIND_LABELS[$row['kind']] ?? 'Beleg', 'number' => $external !== '' ? $external : (string) $row['billing_number'],
            'date' => $row['external_date'] ?? null];
    }

    /**
     * Gegenzeilen für Leistungsfreigaben (Phase 5.3/5.5.3) einer früheren Rechnung: gleiche Position bzw.
     * gleicher Rapport und Einheitspreis mit negativer Menge; der anteilige Nachlass wird mit zurückgegeben.
     * Nicht eindeutig zuordenbare Freigaben bleiben in der Zusammenfassung als Korrektur sichtbar.
     *
     * @param list<array<string,mixed>> $lines Leistungszeilen der früheren Rechnung
     * @param list<array<string,mixed>> $releases
     * @return list<array<string,mixed>>
     */
    private static function releasedStatementLines(array $lines, array $releases): array
    {
        $result = [];
        foreach ($releases as $release) {
            $sign = $release['direction'] === 'release' ? -1 : 1;
            $price = BigDecimal::of((string) $release['unit_price']);
            $template = null;
            foreach ($lines as $line) {
                $matches = $release['target_kind'] === 'position'
                    ? $line['kind'] === 'position' && ($line['position']['key'] ?? null) === $release['target_source_type'] . ':' . $release['target_source_id'] . ':' . $release['target_node_id']
                        && ($line['position']['decisionId'] ?? null) === ($release['quantity_decision_id'] ?? null)
                    : $line['kind'] === 'work_report_item' && $line['reportId'] === (string) $release['work_report_id'];
                if ($matches && $line['unitPrice'] !== null && BigDecimal::of((string) $line['unitPrice'])->isEqualTo($price)) {
                    $template = $line;
                    break;
                }
            }
            if ($template === null) {
                continue;
            }
            $result[] = ['lineId' => 'release:' . $release['id'], 'quantity' => (string) BigDecimal::of((string) $release['quantity'])->multipliedBy($sign),
                'total' => Decimal::money(BigDecimal::of((string) $release['amount'])->multipliedBy($sign))] + $template;
            $discount = BigDecimal::of((string) ($release['discount_amount'] ?? '0'));
            if (!$discount->isZero() && $template['sourceKey'] !== null) {
                $result[] = ['lineId' => 'release-discount:' . $release['id'], 'kind' => 'amount_correction', 'description' => trim('Nachlass ' . $template['sourceLabel']),
                    'quantity' => null, 'unit' => '', 'unitPrice' => null, 'total' => Decimal::money($discount->multipliedBy($sign)), 'position' => null, 'reportId' => null,
                    'sourceKey' => $template['sourceKey'], 'sourceLabel' => $template['sourceLabel']];
            }
        }
        return $result;
    }

    /**
     * Nachträgliche Positionszuordnungen eines Belegs (Phase 5.4/5.5.4) als Leistungszeilen der
     * Leistungsaufstellung: wirksame Zuordnungen (ohne aufgehobene) mit Herkunft aus dem Leistungsverzeichnis;
     * anteiliger Nachlass je Grundlage als Nachlasszeile.
     *
     * @param array<string,mixed>|null $context
     * @param array<string,mixed> $actor
     * @param array<string,array<string,mixed>> $measurements
     * @return list<array<string,mixed>>
     */
    private function allocatedStatementLines(string $billingId, ?array &$context, string $orderId, array $actor, array &$measurements): array
    {
        if ($this->positions === null) {
            return [];
        }
        $allocations = array_values(array_filter($this->positionRepository->allocationsForBilling($billingId),
            static fn (array $allocation): bool => $allocation['direction'] === 'allocate' && $allocation['reversed_by'] === null));
        if ($allocations === []) {
            return [];
        }
        $context ??= $this->positions->context($orderId, $actor);
        $result = [];
        $discounts = [];
        foreach ($allocations as $allocation) {
            $origin = $this->positions->origin($context, $allocation + ['quantity_decision_id' => null], []);
            $numbers = [];
            if ($allocation['measurement_id'] !== null) {
                $measurements[(string) $allocation['measurement_id']] = ['number' => (string) $allocation['measurement_number'], 'date' => $allocation['measurement_date'],
                    'title' => (string) $allocation['measurement_title']];
                $numbers[] = (string) $allocation['measurement_number'];
            }
            $result[] = ['lineId' => 'allocation:' . $allocation['id'], 'kind' => 'position', 'description' => (string) $allocation['description'], 'quantity' => $allocation['quantity'],
                'unit' => (string) $allocation['unit'], 'unitPrice' => $allocation['unit_price'], 'total' => Decimal::money(BigDecimal::of((string) $allocation['amount'])),
                'position' => ['key' => $origin['key'], 'number' => $origin['number'], 'shortText' => $origin['shortText'] !== '' ? $origin['shortText'] : (string) $allocation['description'],
                    'longText' => $origin['longText'], 'titles' => $origin['titles'], 'lvOrder' => $origin['lvOrder'], 'basis' => $origin['basis'],
                    'decision' => $origin['decision']['label'] ?? null, 'decisionId' => $allocation['quantity_decision_id'], 'measurements' => $numbers],
                'reportId' => null, 'sourceKey' => $origin['sourceKey'], 'sourceLabel' => $origin['sourceLabel']];
            $discount = BigDecimal::of((string) $allocation['discount_amount']);
            if (!$discount->isZero()) {
                $discounts[$origin['sourceKey']] = ['label' => $origin['sourceLabel'], 'total' => ($discounts[$origin['sourceKey']]['total'] ?? BigDecimal::zero())->plus($discount)];
            }
        }
        foreach ($discounts as $sourceKey => $discount) {
            $result[] = ['lineId' => 'allocation-discount:' . $billingId . ':' . $sourceKey, 'kind' => 'amount_correction', 'description' => trim('Nachlass ' . $discount['label']),
                'quantity' => null, 'unit' => '', 'unitPrice' => null, 'total' => Decimal::money($discount['total']), 'position' => null, 'reportId' => null,
                'sourceKey' => $sourceKey, 'sourceLabel' => (string) $discount['label']];
        }
        return $result;
    }

    /**
     * Aktualität eines Schlussrechnungsentwurfs (Phase 5.6.1): Leistungsnachweise mit verfügbaren Leistungen,
     * die nicht im Entwurf enthalten sind (z. B. nach Verwerfen einer anderen Abrechnung). Nur Hinweis; übernommen
     * wird ausdrücklich über „Leistungen übernehmen“.
     *
     * @param array<string,mixed> $order
     * @param list<array<string,mixed>> $lines
     * @param array<string,mixed> $actor
     * @return array{count:int,numbers:list<string>}
     */
    private function missingInFinal(array $order, string $billingId, array $lines, array $actor): array
    {
        $orderId = (string) $order['id'];
        $numbers = [];
        if ($order['order_type'] === 'offer' && $this->positions !== null) {
            $draftLines = $this->positions->workingLines($lines, $this->positionRepository->sharesForBilling($billingId));
            $overview = $this->positions->overview($this->positions->context($orderId, $actor), $draftLines);
            $byContract = array_column(array_filter($overview['pots'], static fn (array $pot): bool => (bool) $pot['byContract']), 'id', 'id');
            $roots = [];
            foreach ($overview['segments'] as $segment) {
                if ($segment['pot'] !== null && $segment['reason'] === null && !isset($byContract[$segment['pot']])
                    && BigDecimal::of($segment['available'])->isGreaterThan($segment['inDraft'])) {
                    $roots[(string) $segment['rootId']] = true;
                }
            }
            foreach ($overview['measurements'] as $measurement) {
                if (isset($roots[(string) $measurement['id']])) {
                    $numbers[] = (string) $measurement['number'];
                }
            }
        }
        $inDraft = [];
        foreach ($lines as $line) {
            if (($line['work_report_billing_item_id'] ?? null) !== null) {
                $inDraft[(string) $line['work_report_billing_item_id']] = true;
            }
        }
        foreach ($this->reportOverview($order, $actor)['reports'] as $report) {
            if (!$report['selectable']) {
                continue;
            }
            foreach ($report['items'] as $item) {
                if (!isset($inDraft[(string) $item['id']]) && BigDecimal::of((string) $item['availableQuantity'])->isPositive()) {
                    $numbers[] = (string) $report['number'];
                    break;
                }
            }
        }
        return ['count' => count($numbers), 'numbers' => $numbers];
    }

    // -------------------------------------------------------------------------
    // Rapportabrechnung (Phase 5.4, docs/BILLING_CONCEPT.md Abschnitt 21)
    // -------------------------------------------------------------------------

    /**
     * Abrechenbare Leistungen eines Auftrags aus Rapporten: Stand je Rapport und Kennzahlen.
     *
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function orderWorkReports(string $orderId, array $actor): array
    {
        $this->requireRead($actor);
        $order = $this->billings->orderState($orderId) ?? throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
        return $this->reportOverview($order, $actor);
    }

    /**
     * Abrechnungsstand eines einzelnen Rapports (Anzeige am Rapport, nur mit Abrechnungsrecht).
     *
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function workReportBilling(string $reportId, array $actor): array
    {
        $this->requireRead($actor);
        $report = $this->reportBilling->reports([$reportId])[$reportId] ?? throw new OrderValidationException(['Rapport wurde nicht gefunden.']);
        $state = $this->reportStates([$report])[$reportId];
        $order = $report['order_id'] !== null ? $this->billings->orderState((string) $report['order_id']) : null;
        $writable = $this->canWrite($actor) && $this->modules->isEnabled('billing');
        $reviewPending = $order !== null && (int) $order['billing_review_required'] === 1 && $order['billing_reviewed_at'] === null;
        $billings = [];
        foreach ($this->reportBilling->billingsForReports([$reportId]) as $row) {
            $amount = BigDecimal::zero();
            foreach (explode('|', (string) $row['amounts']) as $value) {
                $amount = $amount->plus($value);
            }
            $billings[] = [
                'id' => $row['id'], 'number' => $row['billing_number'], 'title' => $row['title'], 'status' => $row['status'],
                'statusLabel' => self::STATUS_LABELS[$row['status']] ?? $row['status'], 'kindLabel' => self::KIND_LABELS[$row['kind']] ?? $row['kind'],
                'externalNumber' => $row['external_number'], 'externalDate' => $row['external_date'],
                'source' => $row['source'],
                'sourceLabel' => match ($row['source']) { 'allocation' => 'Nachträglich zugeordnet', 'release' => 'Leistungsfreigabe', default => $row['kind'] === 'write_off' ? 'Ausgebucht' : 'Abrechnungsposition' },
                'amount' => Decimal::money($amount),
            ];
        }
        return $this->reportEntry($report, $state) + [
            'orderId' => $report['order_id'],
            'orderNumber' => $order['order_number'] ?? null,
            'billings' => $billings,
            'openDrafts' => $order !== null ? $this->draftChoices((string) $order['id']) : [],
            'reviewPending' => $reviewPending,
            'orderClosed' => $order !== null && $order['billing_closed_at'] !== null,
            'permissions' => [
                'create' => $writable && $order !== null && $order['billing_closed_at'] === null && !$reviewPending && $this->reportSelectable($report, $state),
                'allocate' => $writable && $order !== null && $report['status'] === 'processed' && BigDecimal::of($state['summary']['availableAmount'])->isPositive(),
            ],
        ];
    }

    /**
     * Abrechnung aus Rapporten: neuer Entwurf (alles vorbelegt) oder Übernahme in einen bestehenden
     * Entwurf. Übernommen wird je Position die noch verfügbare Menge; bereits reservierte oder
     * abgerechnete Leistungen nie erneut. Entwürfe reservieren nichts – die verbindliche Prüfung
     * erfolgt beim Vorbereiten.
     *
     * @param array<string,mixed> $input orderId, reportIds[], billingId (optional), kind, title, confirm
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function fromWorkReports(array $input, array $actor): array
    {
        $this->requireWrite($actor);
        $reportIds = is_array($input['reportIds'] ?? null) ? array_values(array_unique(array_filter(array_map(static fn (mixed $id): string => is_scalar($id) ? trim((string) $id) : '', $input['reportIds'])))) : [];
        if ($reportIds === [] || count($reportIds) > 50) {
            throw new OrderValidationException(['Bitte mindestens einen (höchstens 50) Rapporte auswählen.']);
        }
        $existingId = trim((string) ($input['billingId'] ?? ''));
        $id = $existingId !== '' ? $existingId : Uuid::v4();
        $now = Clock::now();
        $picked = self::reportItemQuantities($input['items'] ?? null);
        $this->transaction(function () use ($input, $actor, $reportIds, $existingId, $id, $now, $picked): void {
            $existing = $existingId !== '' ? $this->draft($existingId) : null;
            if ($existing !== null && !in_array($existing['kind'], self::SERVICE_KINDS, true)) {
                throw new OrderValidationException(['Rapportleistungen können nur in Rechnungen, Teil- und Schlussrechnungen übernommen werden.']);
            }
            $order = $this->openOrder($existing !== null ? (string) $existing['order_id'] : (string) ($input['orderId'] ?? ''));
            $this->assertReviewed($order);
            $reports = $this->reportBilling->reports($reportIds);
            $warnings = [];
            foreach ($reportIds as $reportId) {
                $report = $reports[$reportId] ?? throw new OrderValidationException(['Ein gewählter Rapport wurde nicht gefunden.']);
                if ((string) $report['order_id'] !== (string) $order['id']) {
                    throw new OrderValidationException(['Rapport ' . $report['report_number'] . ' gehört nicht zu diesem Auftrag.']);
                }
                if ($report['superseded_by_id'] !== null) {
                    throw new OrderValidationException(['Rapport ' . $report['report_number'] . ' wurde durch eine Korrektur ersetzt. Bitte die gültige Fassung abrechnen.']);
                }
                if ($report['status'] !== 'processed') {
                    throw new OrderValidationException(['Rapport ' . $report['report_number'] . ' ist noch nicht bewertet. Bitte zuerst die Leistungsbewertung abschließen.']);
                }
                $warnings = [...$warnings, ...$this->correctionWarnings($report)];
            }
            $this->confirmWarnings($warnings, ($input['confirm'] ?? false) === true);
            uasort($reports, static fn (array $a, array $b): int => [$a['work_date'], $a['report_number']] <=> [$b['work_date'], $b['report_number']]);
            $states = $this->reportStates(array_values($reports));
            $current = $existing !== null ? $this->billings->lines($id) : [];
            $present = array_flip(array_filter(array_map(static fn (array $line): ?string => $line['work_report_billing_item_id'] ?? null, $current)));
            $lines = [];
            $sort = count($current);
            foreach ($reports as $reportId => $report) {
                foreach ($states[$reportId]['items'] as $item) {
                    // Doppelte Übernahme in denselben Entwurf: bereits enthaltene Positionen bleiben unverändert.
                    if (isset($present[$item['id']]) || !BigDecimal::of($item['availableQuantity'])->isPositive()) {
                        continue;
                    }
                    [$quantity, $amount] = [$item['availableQuantity'], $item['availableAmount']];
                    if ($picked !== null) {
                        // Positionsauswahl (Phase 5.5.2.2): nur gewählte Positionen, Teilmengen höchstens bis zur verfügbaren Menge.
                        if (!isset($picked[$item['id']])) {
                            continue;
                        }
                        $wanted = $picked[$item['id']];
                        if ($wanted->isGreaterThan((string) $item['availableQuantity'])) {
                            throw new OrderValidationException(['Rapport ' . $reports[$reportId]['report_number'] . ', „' . $item['description'] . '“: verfügbar ' . self::quantityLabel(BigDecimal::of((string) $item['availableQuantity']))
                                . ', angefordert ' . self::quantityLabel($wanted) . '. Bereits reservierte oder abgerechnete Mengen werden nicht erneut abgerechnet.']);
                        }
                        if ($wanted->isLessThan((string) $item['availableQuantity'])) {
                            if ($item['unitPrice'] === null) {
                                throw new OrderValidationException(['„' . $item['description'] . '“ hat keinen Einzelpreis und kann nur vollständig übernommen werden.']);
                            }
                            [$quantity, $amount] = [(string) $wanted->toScale(Decimal::QUANTITY_SCALE), Decimal::money($wanted->multipliedBy((string) $item['unitPrice'])->toScale(2, RoundingMode::HalfUp))];
                        }
                    }
                    $lines[] = $this->line($id, (string) $order['id'], ++$sort, 'work_report_item', $item['description'], $quantity, $item['unit'], $item['unitPrice'], $amount, $now)
                        + ['work_report_id' => $reportId, 'work_report_billing_item_id' => $item['id']];
                }
            }
            if ($lines === []) {
                throw new OrderValidationException([$existing !== null
                    ? 'Die gewählten Rapportleistungen sind bereits in diesem Entwurf enthalten oder nicht mehr abrechenbar.'
                    : 'Die gewählten Rapporte enthalten keine (weiteren) abrechenbaren Leistungen.']);
            }
            [$from, $to] = $this->reportBilling->period(array_keys($reports));
            if ($existing === null) {
                $kind = in_array($input['kind'] ?? 'invoice', ['invoice', 'partial'], true) ? (string) ($input['kind'] ?? 'invoice') : 'invoice';
                $title = $this->text($input['title'] ?? '', 200, 'Bezeichnung');
                [$recipientId, $addressKey] = $this->defaultRecipient($order);
                $this->billings->insert([
                    'id' => $id, 'kind' => $kind, 'status' => 'draft', 'origin' => 'prepared',
                    'title' => $title !== '' ? $title : self::reportTitle((string) $order['title'], array_column($reports, 'report_number')),
                    'customer_id' => $order['customer_id'], 'order_id' => $order['id'],
                    'recipient_customer_id' => $recipientId, 'recipient_address_key' => $addressKey,
                    'period_from' => $from, 'period_to' => $to,
                    'created_by_user_id' => (string) $actor['id'], 'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->billings->replaceLines($id, $lines);
                $this->billings->addEvent($id, 'created', (string) $actor['id'], $now, 'Aus Rapporten: ' . implode(', ', array_column($reports, 'report_number')));
                return;
            }
            // Bestehender Entwurf: Leistungszeitraum um die übernommenen Leistungstage erweitern.
            $periodFrom = $existing['period_from'] !== null && ($from === null || $existing['period_from'] < $from) ? $existing['period_from'] : $from;
            $periodTo = $existing['period_to'] !== null && ($to === null || $existing['period_to'] > $to) ? $existing['period_to'] : $to;
            if (!$this->billings->update($id, isset($input['version']) ? $this->version($input) : (int) $existing['version'], ['period_from' => $periodFrom, 'period_to' => $periodTo, 'updated_at' => $now])) {
                throw new BillingConflictException();
            }
            // Nur ergänzen: ein Neuschreiben aller Zeilen löschte per Kaskade die Aufmaßanteile vorhandener
            // Positionszeilen (fehlende Aufmaßnachweise und Reservierungen in gemischten Entwürfen).
            $this->billings->appendLines($lines);
            $this->billings->addEvent($id, 'updated', (string) $actor['id'], $now, 'Rapporte übernommen: ' . implode(', ', array_column($reports, 'report_number')));
        });
        return $this->detail($id, $actor);
    }

    /**
     * Optionale Positionsauswahl einer Rapportübernahme: itemId → Menge (kanonische Dezimalzahl, höchstens drei
     * Nachkommastellen; keine lokalisierten Eingaben). null = alle verfügbaren Positionen der gewählten Rapporte.
     *
     * @return array<string,BigDecimal>|null
     */
    /** Menge für Meldungen: deutsches Dezimalkomma, ohne nachgestellte Nullen. */
    private static function quantityLabel(BigDecimal $value): string
    {
        $text = (string) $value->toScale(Decimal::QUANTITY_SCALE, RoundingMode::HalfUp);
        return str_replace('.', ',', rtrim(rtrim($text, '0'), '.'));
    }

    private static function reportItemQuantities(mixed $items): ?array
    {
        if ($items === null) {
            return null;
        }
        if (!is_array($items) || count($items) > 500) {
            throw new OrderValidationException(['Die Positionsauswahl ist ungültig.']);
        }
        $result = [];
        foreach (array_values($items) as $index => $item) {
            $itemId = is_array($item) && is_scalar($item['itemId'] ?? null) ? trim((string) $item['itemId']) : '';
            $quantity = is_array($item) && is_scalar($item['quantity'] ?? null) ? trim((string) $item['quantity']) : '';
            if ($itemId === '' || !preg_match('/^\d{1,12}(\.\d{1,3})?$/', $quantity)) {
                throw new OrderValidationException(['Auswahl ' . ($index + 1) . ': Bitte eine gültige Menge angeben.']);
            }
            if (isset($result[$itemId])) {
                throw new OrderValidationException(['Eine Rapportposition wurde mehrfach ausgewählt.']);
            }
            $value = BigDecimal::of($quantity);
            if ($value->isPositive()) {
                $result[$itemId] = $value;
            }
        }
        if ($result === []) {
            throw new OrderValidationException(['Bitte mindestens eine Rapportposition mit einer Menge größer als null auswählen.']);
        }
        return $result;
    }

    // -------------------------------------------------------------------------
    // Abrechnung aus Aufmaßen (Phase 5.5.2, docs/BILLING_MEASUREMENT_CONCEPT.md 7.2)
    // -------------------------------------------------------------------------

    /**
     * Daten des Dialogs „Leistungen abrechnen“ eines Angebotsauftrags: Aufmaße, Positionen und
     * Preisgrundlagen mit Verfügbarkeit, Quellen mit Nachlass, Kennzahlen, Hinweise und Entwürfe.
     * Mit billingId werden die bereits im Entwurf enthaltenen Mengen ausgewiesen.
     *
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function positionSelection(string $orderId, ?string $billingId, array $actor): array
    {
        $this->requireRead($actor);
        $order = $this->billings->orderState($orderId) ?? throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
        // Gemeinsame Leistungsauswahl (Phase 5.5.2.1): Angebotsaufträge mit Aufmaßen und Rapporten,
        // Regieaufträge nur mit Rapporten; die fachlichen Regeln je Quelle bleiben getrennt.
        $offer = $this->positions !== null && $order['order_type'] === 'offer';
        $draftLines = [];
        if ($billingId !== null && $billingId !== '') {
            $draft = $this->billings->find($billingId);
            if ($draft === null || $draft['status'] !== 'draft' || (string) $draft['order_id'] !== $orderId) {
                throw new OrderValidationException(['Der Entwurf ist nicht mehr bearbeitbar. Bitte neu laden.']);
            }
            $draftLines = $offer ? $this->positions->workingLines($this->billings->lines($billingId), $this->positionRepository->sharesForBilling($billingId)) : [];
            $draftKind = (string) $draft['kind'];
        }
        $summary = $this->summary($order);
        $writable = $this->canWrite($actor) && $this->modules->isEnabled('billing');
        $closed = $order['billing_closed_at'] !== null;
        $reviewPending = (int) $order['billing_review_required'] === 1 && $order['billing_reviewed_at'] === null;
        $overview = $offer ? $this->positions->overview($this->positions->context($orderId, $actor), $draftLines)
            : ['measurements' => [], 'pots' => [], 'segments' => [], 'positions' => [], 'sources' => [], 'totals' => []];
        return $overview + [
            'order' => ['id' => $orderId, 'number' => $order['order_number'], 'title' => (string) $order['title'], 'closed' => $closed,
                'type' => (string) $order['order_type'], 'customerName' => (string) ($order['customer_name'] ?? '')],
            'draftKind' => $draftKind ?? null,
            'billingId' => $billingId ?: null,
            'summary' => $summary,
            'legacyInvoices' => $this->legacyInvoices($orderId),
            'openProgress' => $this->openProgress($orderId),
            'drafts' => $this->draftChoices($orderId),
            'workReports' => $this->reportOverview($order, $actor),
            'reviewPending' => $reviewPending,
            'permissions' => [
                'create' => $writable && !$closed && !$reviewPending,
                'decide' => $writable && !$closed,
            ],
        ];
    }

    /**
     * Gemeinsame Leistungsauswahl (Phase 5.5.2.2): Aufmaßanteile, Vertragsmengen und Rapportpositionen in einem
     * Schritt und in einer Transaktion übernehmen – entweder alles oder nichts. Es gelten unverändert die Regeln
     * von fromPositions (Preisgrundlagen, D6, D10) und fromWorkReports (Bewertung, Verfügbarkeit).
     *
     * @param array<string,mixed> $input orderId, billingId, version, kind, items[], confirmContract, reportIds[], reportItems[]
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function fromSelection(array $input, array $actor): array
    {
        $this->requireWrite($actor);
        $items = is_array($input['items'] ?? null) ? $input['items'] : [];
        $reportIds = is_array($input['reportIds'] ?? null) ? $input['reportIds'] : [];
        if ($items === [] && $reportIds === []) {
            throw new OrderValidationException(['Bitte mindestens eine Leistung auswählen.']);
        }
        $result = null;
        $this->transaction(function () use ($input, $actor, $items, $reportIds, &$result): void {
            $billingId = trim((string) ($input['billingId'] ?? ''));
            $version = $input['version'] ?? null;
            if ($items !== []) {
                $result = $this->fromPositions(['orderId' => $input['orderId'] ?? '', 'billingId' => $billingId, 'version' => $version, 'items' => $items,
                    'confirmContract' => $input['confirmContract'] ?? false, 'kind' => $input['kind'] ?? 'partial'], $actor);
                $billingId = (string) $result['id'];
                $version = $result['version'];
            }
            if ($reportIds !== []) {
                $reportInput = ['orderId' => $input['orderId'] ?? '', 'billingId' => $billingId, 'reportIds' => $reportIds, 'kind' => $input['kind'] ?? 'partial',
                    'confirm' => $input['confirm'] ?? false];
                if ($billingId !== '' && $version !== null) {
                    $reportInput['version'] = $version;
                }
                if (array_key_exists('reportItems', $input)) {
                    $reportInput['items'] = $input['reportItems'];
                }
                $hint = $result['periodHint'] ?? null;
                $result = $this->fromWorkReports($reportInput, $actor) + ($hint !== null ? ['periodHint' => $hint] : []);
            }
        });
        // Zusammengefasster Leistungszeitraum (14.4): ein Hinweis über alle übernommenen Nachweise.
        $sources = [];
        foreach ($items as $item) {
            if (is_array($item) && is_string($item['segment'] ?? null)) {
                $sources['m:' . explode('|', $item['segment'])[0]] = true;
            }
        }
        foreach ($reportIds as $reportId) {
            $sources['r:' . (string) $reportId] = true;
        }
        $measurementCount = count(array_filter(array_keys($sources), static fn (string $key): bool => str_starts_with($key, 'm:')));
        $reportCount = count($sources) - $measurementCount;
        if (count($sources) > 1 && ($result['periodFrom'] ?? null) !== null && ($result['periodTo'] ?? null) !== null) {
            $parts = array_filter([$measurementCount > 0 ? $measurementCount . ' ' . ($measurementCount === 1 ? 'Aufmaß' : 'Aufmaßen') : '',
                $reportCount > 0 ? $reportCount . ' ' . ($reportCount === 1 ? 'Rapport' : 'Rapporten') : '']);
            $summary = 'Leistungszeitraum zusammengefasst aus ' . implode(' und ', $parts) . ': '
                . self::germanDate((string) $result['periodFrom']) . ' – ' . self::germanDate((string) $result['periodTo']) . '.';
            $result['periodHint'] = trim($summary . ' ' . (string) ($result['periodHint'] ?? ''));
        }
        return $result;
    }

    /**
     * „Freigegebene Leistungen abrechnen“ (Phase 5.5.3): neuer Entwurf über den normalen Ablauf mit genau
     * den durch eine Korrektur bzw. ein Storno wieder abrechenbar gewordenen Leistungen, soweit sie noch
     * verfügbar sind. Keine automatische Ersatzrechnung – nur auf ausdrückliche Anwenderaktion.
     *
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function draftFromReleases(string $correctionId, array $actor): array
    {
        $this->requireWrite($actor);
        $row = $this->billings->find($correctionId) ?? throw new OrderValidationException(['Abrechnung wurde nicht gefunden.']);
        if ($row['status'] !== 'booked' || !in_array($row['kind'], BillingCalculator::CORRECTION_KINDS, true) || $row['order_id'] === null) {
            throw new OrderValidationException(['Nur zu einer erfassten Rechnungskorrektur bzw. einem Storno mit freigegebenen Leistungen möglich.']);
        }
        $order = $this->billings->orderState((string) $row['order_id']) ?? throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
        if ($order['billing_closed_at'] !== null) {
            throw new OrderValidationException(['Der Auftrag ist kaufmännisch abgeschlossen. Bitte die Abrechnung zuerst wieder öffnen.']);
        }
        if ((new BillingChain($this->billings->forOrder((string) $order['id'])))->state($correctionId)['key'] === 'cancelled') {
            throw new OrderValidationException(['Diese Korrektur ist storniert; ihre Leistungen gelten wieder als abgerechnet.']);
        }
        $released = $this->rebillRows($correctionId);
        $items = [];
        $reportIds = [];
        $reportItems = [];
        $state = $this->positions !== null && array_filter($released, static fn (array $entry): bool => $entry['target_kind'] === 'position') !== []
            ? $this->positions->context((string) $order['id'], null)['state'] : null;
        foreach ($released as $entry) {
            if ($entry['target_kind'] === 'position' && $state !== null) {
                $key = $entry['target_source_type'] . ':' . $entry['target_source_id'] . ':' . $entry['target_node_id'];
                $pot = $key . ($entry['quantity_decision_id'] === null ? '#contract' : '#d:' . $entry['quantity_decision_id']);
                $shared = BigDecimal::zero();
                foreach ($entry['shares'] as $share) {
                    $segment = $share['measurement_id'] . '|' . $key . '|' . $pot;
                    $quantity = BigDecimal::min(BigDecimal::of((string) $share['quantity']), $state->segmentAvailable($segment));
                    $shared = $shared->plus((string) $share['quantity']);
                    if ($quantity->isPositive()) {
                        $items[] = ['segment' => $segment, 'quantity' => (string) $quantity->toScale(Decimal::QUANTITY_SCALE)];
                    }
                }
                $contract = BigDecimal::min(BigDecimal::of((string) $entry['quantity'])->minus($shared), $state->potAvailable($pot));
                if ($contract->isPositive() && ($state->pot($pot)['byContract'] ?? false)) {
                    $items[] = ['basis' => 'contract', 'pot' => $pot, 'quantity' => (string) $contract->toScale(Decimal::QUANTITY_SCALE)];
                }
                continue;
            }
            if ($entry['target_kind'] === 'work_report_item') {
                $item = $this->reportBilling->item((string) $entry['work_report_billing_item_id']);
                if ($item === null) {
                    continue;
                }
                $usage = $this->reportBilling->usage([(string) $entry['work_report_billing_item_id']]);
                $available = WorkReportBillingState::item($item, (string) $item['report_billing_mode'], $usage[(string) $entry['work_report_billing_item_id']] ?? [])['availableQuantity'];
                $quantity = BigDecimal::min(BigDecimal::of((string) $entry['quantity']), BigDecimal::of((string) $available));
                if ($quantity->isPositive()) {
                    $reportIds[(string) $entry['work_report_id']] = true;
                    $reportItems[] = ['itemId' => (string) $entry['work_report_billing_item_id'], 'quantity' => (string) $quantity->toScale(Decimal::QUANTITY_SCALE)];
                }
            }
        }
        if ($items === [] && $reportItems === []) {
            throw new OrderValidationException(['Die freigegebenen Leistungen sind bereits wieder abgerechnet, reserviert oder ausgebucht. Es gibt nichts mehr abzurechnen.']);
        }
        $origin = $row['related_billing_id'] !== null ? $this->billings->find((string) $row['related_billing_id']) : null;
        $kind = in_array($origin['kind'] ?? '', ['invoice', 'partial'], true) ? (string) $origin['kind'] : 'invoice';
        $input = ['orderId' => (string) $order['id'], 'items' => $items, 'reportIds' => array_keys($reportIds), 'kind' => $kind, 'confirmContract' => true];
        if ($reportItems !== []) {
            $input['reportItems'] = $reportItems;
        }
        return $this->fromSelection($input, $actor);
    }

    private static function germanDate(string $date): string
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $parsed === false ? $date : $parsed->format('d.m.Y');
    }

    /**
     * Leistungen aus Aufmaßen bzw. nach Vertrag übernehmen: neuer Entwurf (erst beim Bestätigen, nie leer)
     * oder Ergänzung eines bestehenden Entwurfs. Gleiche Preisgrundlage = eine Zeile; bereits enthaltene
     * Mengen werden nicht doppelt übernommen. Entwürfe reservieren nichts.
     *
     * @param array<string,mixed> $input orderId, billingId (optional), items[], confirmContract, kind, title, version
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function fromPositions(array $input, array $actor): array
    {
        $this->requireWrite($actor);
        if ($this->positions === null) {
            throw new OrderValidationException(['Die Abrechnung aus Aufmaßen ist nicht verfügbar.']);
        }
        $items = is_array($input['items'] ?? null) && array_is_list($input['items']) ? $input['items'] : [];
        if ($items === [] || count($items) > 2000) {
            throw new OrderValidationException(['Bitte mindestens eine Leistung auswählen.']);
        }
        $existingId = trim((string) ($input['billingId'] ?? ''));
        $id = $existingId !== '' ? $existingId : Uuid::v4();
        $now = Clock::now();
        $hint = null;
        $this->transaction(function () use ($input, $actor, $items, $existingId, $id, $now, &$hint): void {
            $existing = $existingId !== '' ? $this->draft($existingId) : null;
            if ($existing !== null && !in_array($existing['kind'], self::SERVICE_KINDS, true)) {
                throw new OrderValidationException(['Leistungen können nur in Rechnungen, Teil- und Schlussrechnungen übernommen werden.']);
            }
            $order = $this->openOrder($existing !== null ? (string) $existing['order_id'] : (string) ($input['orderId'] ?? ''));
            if ($order['order_type'] !== 'offer') {
                throw new OrderValidationException(['Leistungen aus Aufmaßen werden nur bei Angebotsaufträgen abgerechnet.']);
            }
            $this->assertReviewed($order);
            $context = $this->positions->context((string) $order['id'], $actor);
            $current = $existing !== null ? $this->billings->lines($id) : [];
            $working = $this->positions->workingLines($current, $existing !== null ? $this->positionRepository->sharesForBilling($id) : []);
            $working = $this->positions->take($context, $items, $working, self::flag($input['confirmContract'] ?? false));
            $others = array_values(array_filter($current, static fn (array $line): bool => $line['line_kind'] !== 'position'
                && !($line['line_kind'] === 'amount_correction' && $line['target_source_type'] !== null)));
            ['lines' => $lines, 'shares' => $shares] = $this->withPositions($id, $order, $others, [], $current, $working, $actor, $now);
            [$from, $to, $hint] = $this->measurementPeriod($context, $working);
            if (count($lines) > self::MAX_LINES) {
                throw new OrderValidationException(['Eine Abrechnung kann höchstens ' . self::MAX_LINES . ' Positionen enthalten. Bitte die Auswahl auf mehrere Abrechnungen verteilen.']);
            }
            if ($existing === null) {
                $kind = in_array($input['kind'] ?? 'invoice', ['invoice', 'partial'], true) ? (string) ($input['kind'] ?? 'invoice') : 'invoice';
                $title = $this->text($input['title'] ?? '', 200, 'Bezeichnung');
                [$recipientId, $addressKey] = $this->defaultRecipient($order);
                $this->billings->insert([
                    'id' => $id, 'kind' => $kind, 'status' => 'draft', 'origin' => 'prepared',
                    'title' => $title !== '' ? $title : (string) $order['title'],
                    'customer_id' => $order['customer_id'], 'order_id' => $order['id'],
                    'recipient_customer_id' => $recipientId, 'recipient_address_key' => $addressKey,
                    'period_from' => $from, 'period_to' => $to,
                    'created_by_user_id' => (string) $actor['id'], 'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->billings->replaceLines($id, $lines);
                $this->positionRepository->insertShares($shares);
                $this->billings->addEvent($id, 'created', (string) $actor['id'], $now, 'Aus Leistungen: ' . $this->takeoverNote($context, $working));
                return;
            }
            $periodFrom = $existing['period_from'] !== null && ($from === null || $existing['period_from'] < $from) ? $existing['period_from'] : $from;
            $periodTo = $existing['period_to'] !== null && ($to === null || $existing['period_to'] > $to) ? $existing['period_to'] : $to;
            if (!$this->billings->update($id, isset($input['version']) ? $this->version($input) : (int) $existing['version'], ['period_from' => $periodFrom, 'period_to' => $periodTo, 'updated_at' => $now])) {
                throw new BillingConflictException();
            }
            $this->billings->replaceLines($id, $lines);
            $this->positionRepository->insertShares($shares);
            $this->billings->addEvent($id, 'updated', (string) $actor['id'], $now, 'Leistungen übernommen: ' . $this->takeoverNote($context, $working));
        });
        return $this->detail($id, $actor) + ['periodHint' => $hint];
    }

    /**
     * Leistungszeitraum aus den tatsächlich erfassten Leistungszeiträumen der beteiligten Aufmaße (nie aus
     * Aufmaß- oder Belegdatum). Fehlt er teilweise, entsteht ein Hinweis.
     *
     * @param array<string,mixed> $context
     * @param list<array<string,mixed>> $working
     * @return array{0:?string,1:?string,2:?string}
     */
    private function measurementPeriod(array $context, array $working): array
    {
        $roots = [];
        foreach ($working as $line) {
            foreach (array_keys($line['shares']) as $segmentId) {
                $roots[explode('|', (string) $segmentId)[0]] = true;
            }
        }
        if ($roots === []) {
            return [null, null, null];
        }
        $from = null;
        $to = null;
        $missing = [];
        foreach ($context['measurementRows'] as $row) {
            $isRoot = isset($roots[(string) $row['id']]) || ($row['correction_of_id'] !== null && isset($roots[(string) $row['correction_of_id']]));
            if (!$isRoot) {
                continue;
            }
            if ($row['service_from'] === null || $row['service_to'] === null) {
                $missing[] = (string) $row['measurement_number'];
                continue;
            }
            $from = $from === null || $row['service_from'] < $from ? (string) $row['service_from'] : $from;
            $to = $to === null || $row['service_to'] > $to ? (string) $row['service_to'] : $to;
        }
        $hint = $missing === [] ? null : 'Für ' . (count($missing) === 1 ? 'Aufmaß ' : 'die Aufmaße ') . implode(', ', $missing)
            . ' ist kein Leistungszeitraum erfasst. Bitte den Leistungszeitraum der Abrechnung prüfen.';
        return [$from, $to, $hint];
    }

    /** @param array<string,mixed> $context @param list<array<string,mixed>> $working */
    private function takeoverNote(array $context, array $working): string
    {
        $numbers = [];
        $byContract = false;
        foreach ($working as $line) {
            $byContract = $byContract || $line['basis'] === 'contract';
            foreach (array_keys($line['shares']) as $segmentId) {
                $numbers[explode('|', (string) $segmentId)[0]] = true;
            }
        }
        $labels = [];
        foreach ($context['measurementRows'] as $row) {
            if (isset($numbers[(string) $row['id']])) {
                $labels[] = (string) $row['measurement_number'];
            }
        }
        if ($byContract) {
            $labels[] = 'nach Vertrag (Erbringung bestätigt)';
        }
        return mb_substr(implode(', ', $labels), 0, 400);
    }

    /**
     * Erfasste Rechnungen ohne Leistungszuordnung (D15): Nummer, Datum und Betrag für den Hinweis vor
     * dem Vorbereiten weiterer Positionsabrechnungen.
     *
     * @return list<array<string,mixed>>
     */
    private function legacyInvoices(string $orderId): array
    {
        return array_map(static fn (array $row): array => ['id' => $row['id'], 'number' => $row['external_number'], 'date' => $row['external_date'],
            'amount' => $row['external_net_total'], 'kindLabel' => self::KIND_LABELS[$row['kind']] ?? $row['kind']], $this->positionRepository->unassignedInvoices($orderId));
    }

    /**
     * Nachträgliche Leistungszuordnung zu einer bereits erfassten Rechnung (auch nacherfasst, auch
     * an kaufmännisch abgeschlossenen Aufträgen): keine neue Rechnung, kein zusätzlicher Erlös,
     * Rechnungsbetrag und Belegzeilen unverändert. Jede Zuordnung bleibt mit Benutzer, Zeitpunkt und
     * Begründung erhalten.
     *
     * Phase 5.5.4: dieselbe Auswahl wie „Leistungen abrechnen“ – Aufmaßbeiträge und Teilmengen
     * (positions: [{segment, quantity}] bzw. [{pot, basis: contract, quantity}]), ganze Rapporte
     * (reportIds) bzw. Rapportleistungen mit Teilmengen (reportItems bzw. bisher items: [{itemId, quantity}]).
     * Zugeordnet wird nur an Rechnungen, die mit einem Betrag ohne Leistungszuordnung erfasst wurden; in
     * Calight vorbereitete Rechnungen tragen ihre Leistungen bereits.
     *
     * @param array<string,mixed> $input positions, reportIds, reportItems, items, confirmContract, reason, confirm
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function allocate(string $billingId, array $input, array $actor): array
    {
        $this->requireWrite($actor);
        $reason = $this->text($input['reason'] ?? '', 500, 'Begründung');
        $list = static fn (mixed $value): array => is_array($value) && array_is_list($value) ? $value : [];
        $reportEntries = [];
        $positionItems = $list($input['positions'] ?? null);
        foreach ($list($input['items'] ?? null) as $entry) {
            if (is_array($entry) && array_key_exists('itemId', $entry)) {
                $reportEntries[] = $entry;
            } else {
                $positionItems[] = $entry;
            }
        }
        $reportIds = $list($input['reportIds'] ?? null);
        if ($reportEntries === [] && $positionItems === [] && $reportIds === []) {
            throw new OrderValidationException(['Bitte mindestens eine Leistung zuordnen.']);
        }
        if (count($reportEntries) + count($positionItems) > self::MAX_LINES || count($reportIds) > 50) {
            throw new OrderValidationException(['Es können höchstens ' . self::MAX_LINES . ' Leistungen auf einmal zugeordnet werden.']);
        }
        $now = Clock::now();
        $this->transaction(function () use ($billingId, $reportEntries, $positionItems, $reportIds, $reason, $input, $actor, $now): void {
            $billing = $this->billings->find($billingId) ?? throw new OrderValidationException(['Abrechnung wurde nicht gefunden.']);
            if ($billing['status'] !== 'booked' || !in_array($billing['kind'], BillingCalculator::BASE_KINDS, true) || $billing['kind'] === 'progress' || $billing['order_id'] === null) {
                throw new OrderValidationException(['Leistungen können nur einer erfassten Rechnung zugeordnet werden. Abschläge sind Betragsabrechnungen und werden mit der Schlussrechnung verrechnet.']);
            }
            if ((new BillingChain($this->billings->forOrder((string) $billing['order_id'])))->state($billingId)['key'] === 'cancelled') {
                throw new OrderValidationException(['Die Rechnung ist storniert. Bitte die Leistungen der Ersatzrechnung bzw. einer neuen Rechnung zuordnen.']);
            }
            if (!BigDecimal::of(BillingCalculator::unassignedLineTotal($this->billings->lines($billingId)))->isPositive()) {
                throw new OrderValidationException(['Diese Rechnung wurde mit ihren Leistungen in Calight vorbereitet. Weitere Leistungen bitte über eine eigene Abrechnung abrechnen '
                    . 'oder einer nacherfassten Rechnung zuordnen.']);
            }
            if ($billing['assignment_completed_at'] !== null) {
                throw new OrderValidationException(['Die Leistungszuordnung dieser Rechnung ist als vollständig bestätigt. Bitte die Bestätigung zuerst aufheben („Zuordnung wieder öffnen“).']);
            }
            $orderId = (string) $billing['order_id'];
            $reportEntries = [...$reportEntries, ...$this->reportAllocationEntries($orderId, $reportIds, $input['reportItems'] ?? null)];
            $total = BigDecimal::zero();
            $rows = [];
            if ($reportEntries !== []) {
                foreach ($this->requestedItems($reportEntries, $orderId, true) as $itemId => [$item, $quantity, $state]) {
                    $amount = $quantity->isEqualTo($state['availableQuantity']) ? BigDecimal::of($state['availableAmount']) : WorkReportBillingState::amount($quantity, (string) $item['unit_price']);
                    $total = $total->plus($amount);
                    $rows[] = [
                        'id' => Uuid::v4(), 'billing_id' => $billingId, 'order_id' => $billing['order_id'], 'work_report_id' => $item['report_id'],
                        'work_report_billing_item_id' => $itemId, 'direction' => 'allocate', 'reverses_allocation_id' => null,
                        'quantity' => (string) $quantity->toScale(Decimal::QUANTITY_SCALE), 'unit_price' => (string) $item['unit_price'],
                        'amount' => Decimal::money($amount), 'reason' => $reason, 'user_id' => (string) $actor['id'], 'created_at' => $now,
                    ];
                }
            }
            $positionRows = [];
            if ($positionItems !== []) {
                $order = $this->billings->orderState($orderId);
                if ($this->positions === null || ($order['order_type'] ?? '') !== 'offer') {
                    throw new OrderValidationException(['Vertragspositionen können nur bei Aufträgen aus einem Angebot zugeordnet werden.']);
                }
                $positionRows = $this->positionAllocationRows($billing, $positionItems, self::flag($input['confirmContract'] ?? false), $reason, $actor, $now);
                foreach ($positionRows as $row) {
                    $total = $total->plus($row['amount'])->plus($row['discount_amount']);
                }
            }
            // Zuordnung über den Rechnungsbetrag hinaus nur bewusst (z. B. gewährter Nachlass); die Abweichung wird danach eingeordnet.
            $capacity = BigDecimal::of((string) $billing['external_net_total'])->minus($this->assignedNetTotal($billingId));
            if ($total->isGreaterThan($capacity)) {
                $this->confirmWarnings([['key' => 'allocation_capacity', 'message' => 'Die zugeordneten Leistungen (' . self::euro($total) . ') übersteigen den noch nicht zugeordneten Rechnungsbetrag ('
                    . self::euro($capacity->isNegative() ? BigDecimal::zero() : $capacity) . '). Der Rechnungsbetrag bleibt unverändert; die Leistungen gelten dennoch als abgerechnet. '
                    . 'Die Abweichung bitte anschließend beim Bestätigen der Zuordnung einordnen.']], self::flag($input['confirm'] ?? false));
            }
            foreach ($rows as $row) {
                $this->reportBilling->insertAllocation($row);
            }
            foreach ($positionRows as $row) {
                $this->positionRepository->insertAllocation($row);
            }
        });
        return $this->detail($billingId, $actor);
    }

    /**
     * Ganze Rapporte bzw. gewählte Rapportleistungen eines Auftrags als Zuordnungen (gleiche Auswahl wie
     * beim Abrechnen): ohne Positionsauswahl alle noch verfügbaren Mengen.
     *
     * @param list<mixed> $reportIds
     * @return list<array{itemId:string,quantity:string}>
     */
    private function reportAllocationEntries(string $orderId, array $reportIds, mixed $picked): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (mixed $id): string => is_scalar($id) ? trim((string) $id) : '', $reportIds))));
        if ($ids === []) {
            return [];
        }
        $pickedMap = self::reportItemQuantities($picked);
        $reports = $this->reportBilling->reports($ids);
        $states = $this->reportStates(array_values($reports));
        $entries = [];
        foreach ($ids as $reportId) {
            $report = $reports[$reportId] ?? throw new OrderValidationException(['Ein gewählter Rapport wurde nicht gefunden.']);
            if ((string) $report['order_id'] !== $orderId) {
                throw new OrderValidationException(['Rapport ' . $report['report_number'] . ' gehört nicht zu diesem Auftrag.']);
            }
            foreach ($states[$reportId]['items'] as $item) {
                if ($pickedMap !== null) {
                    if (isset($pickedMap[$item['id']])) {
                        $entries[] = ['itemId' => (string) $item['id'], 'quantity' => (string) $pickedMap[$item['id']]];
                    }
                } elseif (BigDecimal::of((string) $item['availableQuantity'])->isPositive()) {
                    $entries[] = ['itemId' => (string) $item['id'], 'quantity' => (string) $item['availableQuantity']];
                }
            }
        }
        return $entries;
    }

    /**
     * Positionszuordnungen aus der Leistungsauswahl: dieselbe Prüfung, Rundung (kumulativ je Preisgrundlage)
     * und Nachlassberechnung je Quelle wie beim Abrechnen (PositionBillingService), gespeichert je Aufmaßbeitrag
     * bzw. je Position „nach Vertrag“. Betrag und Nachlass werden exakt auf die Beiträge verteilt.
     *
     * @param array<string,mixed> $billing @param list<mixed> $items @param array<string,mixed> $actor
     * @return list<array<string,mixed>>
     */
    private function positionAllocationRows(array $billing, array $items, bool $confirmContract, string $reason, array $actor, string $now): array
    {
        $orderId = (string) $billing['order_id'];
        $context = $this->positions->context($orderId, $actor);
        /** @var PositionBillingState $state */
        $state = $context['state'];
        $working = $this->positions->take($context, $items, [], $confirmContract);
        $built = $this->positions->rows($context, $working, (string) $billing['id'], $orderId, 0, $now);
        $shares = [];
        foreach ($built['shares'] as $share) {
            $shares[(string) $share['billing_line_id']][] = $share;
        }
        $rows = [];
        $discounts = [];
        foreach ($built['lines'] as $line) {
            if ($line['line_kind'] === 'amount_correction') {
                $discounts[$line['target_source_type'] . ':' . $line['target_source_id']] = BigDecimal::of((string) $line['line_total']);
                continue;
            }
            $key = $line['target_source_type'] . ':' . $line['target_source_id'] . ':' . $line['target_node_id'];
            $pot = $state->pot($key . ($line['quantity_decision_id'] !== null ? '#d:' . $line['quantity_decision_id'] : '#contract'));
            $number = (string) ($context['positions'][$key]['number'] ?? '');
            $parts = $line['pricing_basis'] === 'measured'
                ? array_map(static fn (array $share): array => [(string) $share['measurement_id'], BigDecimal::of((string) $share['quantity'])], $shares[(string) $line['id']] ?? [])
                : [[null, BigDecimal::of((string) $line['quantity'])]];
            if ($parts === []) {
                throw new OrderValidationException(['Position ' . $number . ': Die Aufmaßzuordnung ist nicht eindeutig. Bitte die Auswahl neu laden.']);
            }
            $lineTotal = BigDecimal::of((string) $line['line_total']);
            $lineQuantity = BigDecimal::of((string) $line['quantity']);
            $rest = $lineTotal;
            foreach ($parts as $index => [$measurementId, $quantity]) {
                $amount = $index === count($parts) - 1 ? $rest : $lineTotal->multipliedBy($quantity)->dividedBy($lineQuantity, Decimal::MONEY_SCALE, RoundingMode::HalfUp);
                $rest = $rest->minus($amount);
                $rows[] = ['id' => Uuid::v4(), 'billing_id' => (string) $billing['id'], 'order_id' => $orderId, 'target_source_type' => $line['target_source_type'],
                    'target_source_id' => $line['target_source_id'], 'target_node_id' => $line['target_node_id'], 'quantity_decision_id' => $line['quantity_decision_id'],
                    'pricing_basis' => $line['pricing_basis'], 'measurement_id' => $measurementId, 'direction' => 'allocate', 'reverses_allocation_id' => null,
                    'quantity' => (string) $quantity->toScale(Decimal::QUANTITY_SCALE), 'unit_price' => (string) $line['unit_price'], 'amount' => Decimal::money($amount),
                    'discount_amount' => '0.00', 'description' => trim($number . ' ' . $line['description']), 'unit' => (string) $line['unit'], 'reason' => $reason,
                    'user_id' => (string) $actor['id'], 'created_at' => $now,
                    '_source' => ($pot['discountable'] ?? false) ? $line['target_source_type'] . ':' . $line['target_source_id'] : null];
            }
        }
        foreach ($discounts as $sourceKey => $discount) {
            $indexes = array_keys(array_filter($rows, static fn (array $row): bool => $row['_source'] === $sourceKey));
            $value = BigDecimal::zero();
            foreach ($indexes as $index) {
                $value = $value->plus($rows[$index]['amount']);
            }
            if ($indexes === [] || !$value->isPositive()) {
                continue;
            }
            $rest = $discount;
            foreach ($indexes as $position => $index) {
                $part = $position === count($indexes) - 1 ? $rest : $discount->multipliedBy($rows[$index]['amount'])->dividedBy($value, Decimal::MONEY_SCALE, RoundingMode::HalfUp);
                $rows[$index]['discount_amount'] = Decimal::money($part);
                $rest = $rest->minus($part);
            }
        }
        return array_map(static fn (array $row): array => array_diff_key($row, ['_source' => true]), $rows);
    }

    /** Zuordnung aufheben: begründete Gegenbuchung, die ursprüngliche Zuordnung bleibt sichtbar. @param array<string,mixed> $input @param array<string,mixed> $actor @return array<string,mixed> */
    public function reverseAllocation(string $billingId, string $allocationId, array $input, array $actor): array
    {
        $this->requireWrite($actor);
        $reason = $this->text($input['reason'] ?? '', 500, 'Begründung');
        if ($reason === '') {
            throw new OrderValidationException(['Bitte begründen, warum die Zuordnung aufgehoben wird.']);
        }
        $now = Clock::now();
        $this->transaction(function () use ($billingId, $allocationId, $reason, $actor, $now): void {
            $closedMessage = 'Der Auftrag ist kaufmännisch abgeschlossen. Eine Zuordnung kann nicht aufgehoben werden, weil die Leistung dadurch wieder abrechenbar würde. '
                . 'Bitte bei Bedarf die Abrechnung des Auftrags wieder öffnen.';
            // Phase 5.5.4: Positionszuordnung (je Aufmaßbeitrag bzw. Position nach Vertrag).
            $position = $this->positionRepository->allocation($allocationId);
            if ($position !== null) {
                if ((string) $position['billing_id'] !== $billingId || $position['direction'] !== 'allocate') {
                    throw new OrderValidationException(['Zuordnung wurde nicht gefunden.']);
                }
                if ((int) $position['reversed'] === 1) {
                    throw new BillingConflictException();
                }
                $order = $this->billings->orderState((string) $position['order_id']);
                if ($order !== null && $order['billing_closed_at'] !== null) {
                    throw new OrderValidationException([$closedMessage]);
                }
                $this->assertAllocationNotReleased($position);
                $this->positionRepository->insertAllocation(['id' => Uuid::v4(), 'direction' => 'reverse', 'reverses_allocation_id' => $allocationId, 'reason' => $reason,
                    'user_id' => (string) $actor['id'], 'created_at' => $now] + $position);
                return;
            }
            $allocation = $this->reportBilling->allocation($allocationId);
            if ($allocation === null || (string) $allocation['billing_id'] !== $billingId || $allocation['direction'] !== 'allocate') {
                throw new OrderValidationException(['Zuordnung wurde nicht gefunden.']);
            }
            if ((int) $allocation['reversed'] === 1) {
                throw new BillingConflictException();
            }
            // Aufheben macht Leistung wieder abrechenbar (Freigabe): wie jede Freigabe nur bei offener Abrechnung.
            $order = $this->billings->orderState((string) $allocation['order_id']);
            if ($order !== null && $order['billing_closed_at'] !== null) {
                throw new OrderValidationException([$closedMessage]);
            }
            $this->reportBilling->insertAllocation([
                'id' => Uuid::v4(), 'billing_id' => $billingId, 'order_id' => $allocation['order_id'], 'work_report_id' => $allocation['work_report_id'],
                'work_report_billing_item_id' => $allocation['work_report_billing_item_id'], 'direction' => 'reverse', 'reverses_allocation_id' => $allocationId,
                'quantity' => $allocation['quantity'], 'unit_price' => $allocation['unit_price'], 'amount' => $allocation['amount'],
                'reason' => $reason, 'user_id' => (string) $actor['id'], 'created_at' => $now,
            ]);
        });
        return $this->detail($billingId, $actor);
    }

    /**
     * Eine Positionszuordnung kann nicht aufgehoben werden, soweit ihre Menge bereits durch eine Korrektur
     * freigegeben ist (keine doppelte Freigabe). Verständliche Meldung vor der Datenbankregel.
     *
     * @param array<string,mixed> $allocation
     */
    private function assertAllocationNotReleased(array $allocation): void
    {
        $key = $allocation['target_source_type'] . ':' . $allocation['target_source_id'] . ':' . $allocation['target_node_id'];
        $groupId = 'p:' . $key . '|' . (string) ($allocation['quantity_decision_id'] ?? '');
        $group = $this->positionGroups((string) $allocation['billing_id'])[$groupId] ?? null;
        $bound = $group['releasable'] ?? BigDecimal::zero();
        if ($group === null || BigDecimal::of((string) $allocation['quantity'])->isGreaterThan($bound->plus('0.0005'))) {
            throw new OrderValidationException(['Diese Zuordnung ist bereits ganz oder teilweise durch eine Rechnungskorrektur bzw. ein Storno freigegeben. '
                . 'Bitte stattdessen die Korrektur prüfen; bereits freigegebene Mengen werden nicht erneut freigegeben.']);
        }
    }

    /**
     * Leistungszuordnung bewusst als vollständig bestätigen bzw. wieder öffnen (Phase 5.5.4). Eine
     * Unterschreitung des Rechnungsbetrags durch die zugeordneten Leistungen (Leistungswert höher) wird dabei
     * wie jede Rechnungsdifferenz eingeordnet (D14); ein höherer Rechnungsbetrag gilt nach Bestätigung als
     * Mehrerlös (optional begründet). Rechnungsbetrag und Zuordnungen bleiben unverändert; Verlauf am Beleg.
     *
     * @param array<string,mixed> $input complete (true: bestätigen, false: wieder öffnen), differenceKind, differenceReason, version
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function completeAssignment(string $id, array $input, array $actor): array
    {
        $this->requireWrite($actor);
        $complete = !array_key_exists('complete', $input) || self::flag($input['complete']);
        $now = Clock::now();
        $this->transaction(function () use ($id, $input, $actor, $complete, $now): void {
            $row = $this->billings->find($id) ?? throw new OrderValidationException(['Abrechnung wurde nicht gefunden.']);
            $lines = $this->billings->lines($id);
            $cancelled = $row['order_id'] !== null && (new BillingChain($this->billings->forOrder((string) $row['order_id'])))->state($id)['key'] === 'cancelled';
            $assignment = BillingCalculator::assignment($row, BillingCalculator::unassignedLineTotal($lines), Decimal::money($this->allocatedValue($id)), $cancelled);
            if ($assignment['key'] === 'not_applicable') {
                throw new OrderValidationException(['Für diesen Beleg ist keine Leistungszuordnung vorgesehen (z. B. Abschlag, Korrektur, storniert oder in Calight vorbereitet).']);
            }
            $before = ['assignment' => $row['assignment_completed_at'] !== null ? 'Vollständig bestätigt' : 'Offen',
                'difference_kind' => $row['difference_kind'], 'difference_reason' => (string) $row['difference_reason']];
            if ($complete) {
                if ($row['assignment_completed_at'] !== null) {
                    throw new OrderValidationException(['Die Leistungszuordnung ist bereits als vollständig bestätigt.']);
                }
                $difference = BigDecimal::of($assignment['differenceNetTotal']);
                $fields = ['assignment_completed_at' => $now, 'assignment_completed_by_user_id' => (string) $actor['id']];
                if ($difference->isNegative()) {
                    $fields += $this->differenceFields('invoice', $assignment['assignedNetTotal'], Decimal::money(BigDecimal::of($assignment['assignedNetTotal'])->plus($difference)),
                        $input['differenceKind'] ?? null, $input['differenceReason'] ?? '');
                } else {
                    $fields += ['difference_kind' => null, 'difference_reason' => $this->text($input['differenceReason'] ?? '', 500, 'Begründung der Differenz')];
                }
                $note = $difference->isZero() ? 'Leistungszuordnung als vollständig bestätigt.'
                    : 'Leistungszuordnung als vollständig bestätigt; Abweichung zum Rechnungsbetrag ' . self::euro($difference->negated()) . '.';
                $after = ['assignment' => 'Vollständig bestätigt', 'difference_kind' => $fields['difference_kind'], 'difference_reason' => $fields['difference_reason']];
            } else {
                if ($row['assignment_completed_at'] === null) {
                    throw new OrderValidationException(['Die Leistungszuordnung ist nicht als vollständig bestätigt.']);
                }
                $fields = ['assignment_completed_at' => null, 'assignment_completed_by_user_id' => null, 'difference_kind' => null, 'difference_reason' => ''];
                $note = $this->text($input['reason'] ?? '', 500, 'Begründung');
                $note = $note !== '' ? $note : 'Leistungszuordnung wieder geöffnet.';
                $after = ['assignment' => 'Offen', 'difference_kind' => null, 'difference_reason' => ''];
            }
            if (!$this->billings->update($id, $this->version($input), $fields + ['updated_at' => $now])) {
                throw new BillingConflictException();
            }
            $this->billings->addEvent($id, 'reference_corrected', (string) $actor['id'], $now, $note, self::referenceValues($before), self::referenceValues($after));
        });
        return $this->detail($id, $actor);
    }

    private function userName(mixed $userId): ?string
    {
        if (!is_string($userId) || $userId === '') {
            return null;
        }
        $statement = $this->pdo->prepare('SELECT display_name FROM users WHERE id = :id');
        $statement->execute(['id' => $userId]);
        $name = $statement->fetchColumn();
        return $name === false ? null : (string) $name;
    }

    /** Wirksam nachträglich zugeordneter Leistungswert eines Belegs (Rapporte und Positionen, nach Aufhebungen). */
    private function allocatedValue(string $billingId): BigDecimal
    {
        $total = BigDecimal::zero();
        foreach ($this->reportBilling->allocationsForBilling($billingId) as $allocation) {
            $total = $allocation['direction'] === 'reverse' ? $total->minus((string) $allocation['amount']) : $total->plus((string) $allocation['amount']);
        }
        foreach ($this->positionRepository->allocationsForBilling($billingId) as $allocation) {
            $value = BigDecimal::of((string) $allocation['amount'])->plus((string) $allocation['discount_amount']);
            $total = $allocation['direction'] === 'reverse' ? $total->minus($value) : $total->plus($value);
        }
        return $total;
    }

    /** @param array<string,mixed> $order @param array<string,mixed> $actor @return array<string,mixed> */
    private function reportOverview(array $order, array $actor): array
    {
        $reports = $this->reportBilling->reportsForOrder((string) $order['id']);
        $states = $this->reportStates($reports);
        $sums = ['evaluatedAmount' => BigDecimal::zero(), 'billableAmount' => BigDecimal::zero(), 'reservedAmount' => BigDecimal::zero(), 'billedAmount' => BigDecimal::zero(),
            'waivedAmount' => BigDecimal::zero(), 'availableAmount' => BigDecimal::zero()];
        $entries = [];
        $pending = 0;
        $forecast = BigDecimal::zero();
        foreach ($reports as $report) {
            $state = $states[(string) $report['id']];
            $superseded = $report['superseded_by_id'] !== null;
            foreach ($sums as $key => $value) {
                // Ersetzte Fassungen zählen nur mit dem, was bereits reserviert oder abgerechnet ist.
                if (!$superseded || in_array($key, ['reservedAmount', 'billedAmount', 'waivedAmount'], true)) {
                    $sums[$key] = $value->plus($state['summary'][$key]);
                }
            }
            // Prognose (Phase 5.5.2.3): erwarteter Erlös aus Rapporten unabhängig vom Abrechnungsfortschritt –
            // abrechenbarer Anteil der gültigen Fassung, bei ersetzten Fassungen nur bereits Reserviertes/Abgerechnetes,
            // abzüglich Ausbuchungen. Nicht abrechenbare Arten (enthalten, Gewährleistung, Kulanz …) zählen nie.
            $forecast = $forecast->plus($superseded
                ? BigDecimal::of($state['summary']['reservedAmount'])->plus($state['summary']['billedAmount'])
                : BigDecimal::of($state['summary']['billableAmount']))->minus($state['summary']['waivedAmount']);
            if (!$superseded && $report['status'] === 'submitted') {
                $pending++;
            }
            if ($superseded && BigDecimal::of($state['summary']['reservedAmount'])->plus($state['summary']['billedAmount'])->plus($state['summary']['waivedAmount'])->isZero()) {
                continue;
            }
            $entries[] = $this->reportEntry($report, $state);
        }
        $writable = $this->canWrite($actor) && $this->modules->isEnabled('billing');
        $reviewPending = (int) $order['billing_review_required'] === 1 && $order['billing_reviewed_at'] === null;
        return [
            'reports' => $entries,
            'totals' => array_map(static fn (BigDecimal $value): string => Decimal::money($value), $sums)
                + ['pendingCount' => $pending, 'forecastAmount' => Decimal::money(BigDecimal::max($forecast, BigDecimal::zero()))],
            'openDrafts' => $this->draftChoices((string) $order['id']),
            'reviewPending' => $reviewPending,
            'modes' => WorkReportBillingState::MODES,
            'permissions' => [
                'create' => $writable && $order['billing_closed_at'] === null && !$reviewPending,
                'evaluate' => RolePermissions::allows((string) ($actor['role'] ?? ''), 'workreports.process'),
            ],
        ];
    }

    /** @param array<string,mixed> $report @param array<string,mixed> $state @return array<string,mixed> */
    private function reportEntry(array $report, array $state): array
    {
        $description = trim((string) preg_replace('/\s+/u', ' ', (string) ($report['description'] ?? '')));
        $predecessor = $report['correction_of_id'] !== null ? $this->reportBilling->predecessorUsage((string) $report['correction_of_id']) : null;
        return [
            'id' => $report['id'], 'number' => $report['report_number'],
            'workDate' => $report['labor_from'] ?? $report['work_date'], 'workDateTo' => $report['labor_to'] ?? $report['work_date_to'],
            'title' => mb_strlen($description) > 120 ? mb_substr($description, 0, 119) . '…' : $description,
            'status' => $report['status'], 'statusLabel' => $report['status'] === 'processed' ? 'Bewertet' : 'Eingereicht',
            'billingMode' => $report['billing_mode'], 'billingModeLabel' => WorkReportBillingState::MODES[$report['billing_mode']] ?? $report['billing_mode'],
            'superseded' => $report['superseded_by_id'] !== null,
            'correctionOfBilled' => $predecessor,
            'billingStatus' => $state['summary']['status'], 'billingStatusLabel' => $state['summary']['statusLabel'],
            'selectable' => $this->reportSelectable($report, $state),
        ] + $state['summary'] + ['items' => $state['items']];
    }

    /** @param array<string,mixed> $report @param array<string,mixed> $state */
    private function reportSelectable(array $report, array $state): bool
    {
        return $report['status'] === 'processed' && $report['superseded_by_id'] === null && $report['order_id'] !== null
            && BigDecimal::of($state['summary']['availableAmount'])->plus(self::availableQuantity($state['items']))->isPositive();
    }

    /** @param list<array<string,mixed>> $items */
    private static function availableQuantity(array $items): BigDecimal
    {
        $total = BigDecimal::zero();
        foreach ($items as $item) {
            $total = $total->plus((string) $item['availableQuantity']);
        }
        return $total;
    }

    /**
     * Stand je Rapport (Positionen und Summen) über WorkReportBillingState.
     *
     * @param list<array<string,mixed>> $reports
     * @return array<string,array{items:list<array<string,mixed>>,summary:array<string,mixed>}>
     */
    private function reportStates(array $reports): array
    {
        $ids = array_map(static fn (array $report): string => (string) $report['id'], $reports);
        $itemsByReport = $this->reportBilling->items($ids);
        $itemIds = [];
        foreach ($itemsByReport as $items) {
            foreach ($items as $item) {
                $itemIds[] = (string) $item['id'];
            }
        }
        $usage = $this->reportBilling->usage($itemIds);
        $result = [];
        foreach ($reports as $report) {
            $items = array_map(static fn (array $item): array => WorkReportBillingState::item($item, (string) $report['billing_mode'], $usage[(string) $item['id']] ?? []) + ['reportId' => (string) $report['id']],
                $itemsByReport[(string) $report['id']] ?? []);
            $result[(string) $report['id']] = ['items' => $items, 'summary' => WorkReportBillingState::report((string) $report['status'], $items)];
        }
        return $result;
    }

    /**
     * Angeforderte Mengen je Bewertungsposition prüfen: gehört zum Auftrag, ist bewertet und noch
     * verfügbar (exakt, innerhalb der laufenden Transaktion). Mehrfachnennungen werden addiert.
     *
     * @param list<mixed> $entries [{itemId, quantity}]
     * @return array<string,array{0:array<string,mixed>,1:BigDecimal,2:array<string,mixed>}>
     */
    private function requestedItems(array $entries, string $orderId, bool $allowSuperseded): array
    {
        $requested = [];
        foreach ($entries as $index => $entry) {
            $label = 'Position ' . ($index + 1);
            $itemId = is_array($entry) ? trim((string) ($entry['itemId'] ?? '')) : '';
            $item = $itemId !== '' ? $this->reportBilling->item($itemId) : null;
            if ($item === null || (string) $item['report_order_id'] !== $orderId) {
                throw new OrderValidationException([$label . ': Die Rapportleistung gehört nicht zu diesem Auftrag oder wurde zwischenzeitlich neu bewertet. Bitte neu übernehmen.']);
            }
            if ($item['report_status'] !== 'processed' || (!$allowSuperseded && $item['superseded_by_id'] !== null)) {
                throw new OrderValidationException([$label . ': Rapport ' . $item['report_number'] . ' ist nicht (mehr) bewertet oder wurde durch eine Korrektur ersetzt.']);
            }
            $quantity = $this->decimal($entry['quantity'] ?? '', Decimal::QUANTITY_SCALE, $label . ': Menge') ?? throw new OrderValidationException([$label . ': Bitte eine Menge angeben.']);
            if (!BigDecimal::of($quantity)->isPositive()) {
                throw new OrderValidationException([$label . ': Die Menge muss größer als 0 sein.']);
            }
            $requested[$itemId] = [$item, ($requested[$itemId][1] ?? BigDecimal::zero())->plus($quantity), []];
        }
        $usage = $this->reportBilling->usage(array_keys($requested));
        foreach ($requested as $itemId => [$item, $quantity]) {
            $state = WorkReportBillingState::item($item, (string) $item['report_billing_mode'], $usage[$itemId] ?? []);
            if ($quantity->isGreaterThan($state['availableQuantity'])) {
                throw new OrderValidationException(['Rapport ' . $item['report_number'] . ' – „' . $item['description'] . '“: noch abrechenbar ' . self::formatQuantity($state['availableQuantity'])
                    . ' ' . $item['unit'] . ', angefordert ' . self::formatQuantity((string) $quantity) . ' ' . $item['unit'] . '. Bereits reservierte oder abgerechnete Leistungen werden nicht erneut abgerechnet.']);
            }
            $requested[$itemId][2] = $state;
        }
        return $requested;
    }

    private static function formatQuantity(string $value): string
    {
        $text = rtrim(rtrim(number_format((float) $value, 3, ',', '.'), '0'), ',');
        return $text === '' ? '0' : $text;
    }

    /**
     * Rapportzeilen eines Entwurfs beim Vorbereiten erneut prüfen: Bewertung unverändert (Position
     * vorhanden, Preis gleich), Rapport gültig und Menge noch verfügbar.
     *
     * @param list<array<string,mixed>> $lines
     * @return list<array{key:string,message:string}> Hinweise zu Korrekturrapporten (E13)
     */
    private function checkWorkReportLines(array $lines, array $order): array
    {
        $entries = [];
        foreach ($lines as $line) {
            if ($line['line_kind'] !== 'work_report_item') {
                continue;
            }
            $item = $this->reportBilling->item((string) $line['work_report_billing_item_id']);
            if ($item === null || !BigDecimal::of((string) $item['unit_price'])->isEqualTo((string) $line['unit_price'])) {
                throw new OrderValidationException(['Die Bewertung eines übernommenen Rapports wurde zwischenzeitlich geändert („' . $line['description'] . '“). Bitte die Rapportposition entfernen und neu übernehmen.']);
            }
            $entries[] = ['itemId' => $line['work_report_billing_item_id'], 'quantity' => (string) $line['quantity']];
        }
        if ($entries === []) {
            return [];
        }
        $this->assertReviewed($order);
        $requested = $this->requestedItems($entries, (string) $order['id'], false);
        $warnings = [];
        $seen = [];
        foreach ($requested as [$item]) {
            if (isset($seen[(string) $item['report_id']]) || $item['correction_of_id'] === null) {
                continue;
            }
            $seen[(string) $item['report_id']] = true;
            $warnings = [...$warnings, ...$this->correctionWarnings(['report_number' => $item['report_number'], 'correction_of_id' => $item['correction_of_id']])];
        }
        return $warnings;
    }

    /** Korrekturrapport eines bereits abgerechneten Rapports (E13): nur bewusst abrechnen. @param array<string,mixed> $report @return list<array{key:string,message:string}> */
    private function correctionWarnings(array $report): array
    {
        $usage = $report['correction_of_id'] !== null ? $this->reportBilling->predecessorUsage((string) $report['correction_of_id']) : null;
        if ($usage === null) {
            return [];
        }
        return [['key' => 'correction_billed', 'message' => 'Rapport ' . $report['report_number'] . ' korrigiert den bereits reservierten bzw. abgerechneten Rapport '
            . implode(', ', $usage['numbers']) . ' (' . str_replace('.', ',', $usage['amount']) . ' € netto). Bitte nur die Differenz abrechnen und die übernommenen Positionen entsprechend anpassen.']];
    }

    /** Ungeprüfte Altaufträge: bestehende Rechnungen zuerst klären (zuordnen oder Prüfstand bestätigen). @param array<string,mixed> $order */
    private function assertReviewed(array $order): void
    {
        if ((int) $order['billing_review_required'] === 1 && $order['billing_reviewed_at'] === null) {
            throw new OrderValidationException(['Der Abrechnungsstand dieses Auftrags ist noch ungeprüft. Bitte zuerst bestehende Rechnungen erfassen bzw. Rapporten zuordnen und den Abrechnungsstand als geprüft bestätigen.']);
        }
    }

    /** Leistungsbezogener Anteil eines gebuchten Belegs: Leistungszeilen und Zuordnungen. */
    private function assignedNetTotal(string $billingId): BigDecimal
    {
        $total = BigDecimal::zero();
        foreach ($this->billings->lines($billingId) as $line) {
            if (($line['effect'] ?? 'billed') === 'billed' && in_array($line['line_kind'], BillingCalculator::PERFORMANCE_LINES, true)) {
                $total = $total->plus((string) $line['line_total']);
            }
        }
        return $total->plus($this->allocatedValue($billingId));
    }

    /**
     * Leistungsnachweise aus Aufmaßen (Phase 5.5.2.1): je Ursprungsaufmaß nur die in dieser Abrechnung
     * enthaltenen Mengen und Beträge (Menge × Einzelpreis der Zeile, je Aufmaß gerundet), zum Vergleich der
     * Nettowert des vollständigen Aufmaßes.
     *
     * @param list<array<string,mixed>> $lines
     * @param array<string,list<array<string,mixed>>> $shares
     * @param array<string,array<string,mixed>> $origins
     * @return list<array<string,mixed>>
     */
    private static function measurementEvidence(array $lines, array $shares, array $origins, array $allocations = [], bool $canReverse = false): array
    {
        $result = [];
        $open = static function (array &$result, string $root, array $share): void {
            $result[$root] ??= ['id' => $root, 'kind' => 'measurement', 'number' => $share['measurement_number'], 'title' => (string) $share['measurement_title'],
                'date' => $share['measurement_date'], 'serviceFrom' => $share['measurement_service_from'] ?? null, 'serviceTo' => $share['measurement_service_to'] ?? null,
                'fullNetTotal' => $share['measurement_net_total'] ?? null, 'amount' => BigDecimal::zero(), 'positions' => [], 'sources' => []];
        };
        foreach ($lines as $line) {
            foreach ($shares[(string) $line['id']] ?? [] as $share) {
                $root = (string) $share['root_id'];
                $open($result, $root, $share);
                $amount = BigDecimal::of((string) $share['quantity'])->multipliedBy((string) $line['unit_price'])->toScale(2, RoundingMode::HalfUp);
                $result[$root]['amount'] = $result[$root]['amount']->plus($amount);
                $result[$root]['sources']['line'] = true;
                $origin = $origins[(string) $line['id']] ?? [];
                $result[$root]['positions'][] = ['number' => $origin['number'] ?? '', 'shortText' => $origin['shortText'] ?? (string) $line['description'], 'source' => 'line',
                    'quantity' => (string) $share['quantity'], 'unit' => (string) $line['unit'], 'unitPrice' => (string) $line['unit_price'], 'amount' => Decimal::money($amount)];
            }
        }
        // Phase 5.5.4: nachträgliche Positionszuordnungen je Aufmaß bzw. „Nach Vertrag“, mit Aufhebung.
        $reversals = [];
        foreach ($allocations as $allocation) {
            if ($allocation['direction'] === 'reverse') {
                $reversals[(string) $allocation['reverses_allocation_id']] = $allocation;
            }
        }
        foreach ($allocations as $allocation) {
            if ($allocation['direction'] !== 'allocate') {
                continue;
            }
            $root = $allocation['measurement_id'] !== null ? (string) $allocation['measurement_id'] : 'contract';
            if ($root === 'contract') {
                $result[$root] ??= ['id' => null, 'kind' => 'contract', 'number' => 'Nach Vertrag', 'title' => 'Vertragsleistungen ohne Aufmaß', 'date' => null, 'serviceFrom' => null,
                    'serviceTo' => null, 'fullNetTotal' => null, 'amount' => BigDecimal::zero(), 'positions' => [], 'sources' => []];
            } else {
                $open($result, $root, ['measurement_number' => $allocation['measurement_number'], 'measurement_title' => $allocation['measurement_title'],
                    'measurement_date' => $allocation['measurement_date'], 'measurement_service_from' => $allocation['measurement_service_from'],
                    'measurement_service_to' => $allocation['measurement_service_to'], 'measurement_net_total' => $allocation['measurement_net_total']]);
            }
            $reversal = $reversals[(string) $allocation['id']] ?? null;
            [$number, $text] = array_pad(explode(' ', (string) $allocation['description'], 2), 2, '');
            if ($reversal === null) {
                $result[$root]['amount'] = $result[$root]['amount']->plus((string) $allocation['amount']);
                $result[$root]['sources']['allocation'] = true;
            }
            $result[$root]['positions'][] = ['number' => $number, 'shortText' => $text, 'source' => 'allocation', 'allocationId' => $allocation['id'],
                'quantity' => (string) $allocation['quantity'], 'unit' => (string) $allocation['unit'], 'unitPrice' => (string) $allocation['unit_price'],
                'amount' => Decimal::money(BigDecimal::of((string) $allocation['amount'])), 'discountAmount' => (string) $allocation['discount_amount'],
                'userName' => $allocation['user_name'], 'at' => $allocation['created_at'], 'reason' => (string) $allocation['reason'],
                'reversed' => $reversal !== null,
                'reversal' => $reversal === null ? null : ['userName' => $reversal['user_name'], 'at' => $reversal['created_at'], 'reason' => (string) $reversal['reason']],
                'canReverse' => $canReverse && $reversal === null];
        }
        return array_values(array_map(static function (array $entry): array {
            $sources = array_keys($entry['sources']);
            return ['amount' => Decimal::money($entry['amount']),
                'positionCount' => count(array_unique(array_column(array_filter($entry['positions'], static fn (array $p): bool => empty($p['reversed'])), 'number'))),
                // Art der Zuordnung: regulär übernommen, nachträglich zugeordnet oder beides.
                'assignment' => count($sources) > 1 ? 'mixed' : ($sources[0] ?? 'allocation'),
                'partial' => $entry['fullNetTotal'] !== null && BigDecimal::of((string) $entry['fullNetTotal'])->isGreaterThan($entry['amount'])] + array_diff_key($entry, ['sources' => true]);
        }, $result));
    }

    /**
     * Auftragsauswahl für den globalen Einstieg „Abrechnung vorbereiten“: offene (nicht kaufmännisch
     * abgeschlossene) Aufträge, Suche nach Nummer, Bezeichnung, Kunde und Objekt.
     *
     * @param array<string,mixed> $actor
     * @return list<array<string,mixed>>
     */
    public function orderChoices(string $query, array $actor): array
    {
        $this->requireRead($actor);
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower(trim($query))) . '%';
        $statement = $this->pdo->prepare("SELECT o.id, o.order_number, o.title, o.order_type, p.name AS object_name,
                (SELECT k.display_name FROM contacts k WHERE k.id = c.contact_id) AS customer_name
            FROM orders o LEFT JOIN customers c ON c.id = o.customer_id LEFT JOIN objects p ON p.id = o.object_id
            WHERE o.billing_closed_at IS NULL AND (lower(o.order_number) LIKE :q ESCAPE '\\' OR lower(o.title) LIKE :q ESCAPE '\\'
                OR lower(COALESCE(p.name, '')) LIKE :q ESCAPE '\\'
                OR lower(COALESCE((SELECT k.display_name FROM contacts k WHERE k.id = c.contact_id), '')) LIKE :q ESCAPE '\\')
            ORDER BY o.created_at DESC LIMIT 25");
        $statement->execute(['q' => $like]);
        return array_map(static fn (array $row): array => [
            'id' => $row['id'], 'number' => $row['order_number'], 'title' => (string) $row['title'],
            'typeLabel' => $row['order_type'] === 'offer' ? 'Angebotsauftrag' : 'Regieauftrag',
            'customerName' => (string) ($row['customer_name'] ?? ''), 'objectName' => (string) ($row['object_name'] ?? ''),
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return list<array<string,mixed>> */
    private function draftChoices(string $orderId): array
    {
        // Unterscheidbare Entwürfe (Phase 5.5.2.1): Betrag, Bearbeiter und enthaltene Leistungsquellen
        // (Aufmaße, Positionen, Rapportleistungen), damit Überschneidungen vor einer Neuanlage erkannt werden.
        $rows = $this->reportBilling->openDrafts($orderId);
        if ($rows === []) {
            return [];
        }
        $ids = array_column($rows, 'id');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $details = [];
        $statement = $this->pdo->prepare("SELECT b.id, COALESCE(u.display_name, '') AS creator,
                (SELECT COALESCE(SUM(CAST(l.line_total AS REAL)), 0) FROM billing_lines l WHERE l.billing_id = b.id AND l.effect = 'billed') AS net_total,
                (SELECT COALESCE(SUM(CAST(l.line_total AS REAL)), 0) FROM billing_lines l WHERE l.billing_id = b.id AND l.effect = 'billed' AND l.line_kind <> 'progress_deduction') AS services_total
            FROM billings b LEFT JOIN users u ON u.id = b.created_by_user_id WHERE b.id IN ($marks)");
        $statement->execute($ids);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $details[$row['id']] = $row + ['measurements' => [], 'segments' => [], 'reportItems' => []];
        }
        $statement = $this->pdo->prepare("SELECT l.billing_id, s.measurement_id, l.quantity_decision_id, l.target_source_type, l.target_source_id, l.target_node_id,
                s.source_type, s.source_id, s.node_id, s.quantity
            FROM billing_measurement_shares s JOIN billing_lines l ON l.id = s.billing_line_id WHERE l.billing_id IN ($marks)");
        $statement->execute($ids);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = $row['source_type'] . ':' . $row['source_id'] . ':' . $row['node_id'];
            $lineKey = $row['target_source_type'] . ':' . $row['target_source_id'] . ':' . $row['target_node_id'];
            $pot = $lineKey . ($row['quantity_decision_id'] !== null ? '#d:' . $row['quantity_decision_id'] : '#contract');
            $segment = $row['measurement_id'] . '|' . $key . '|' . $pot;
            $details[$row['billing_id']]['measurements'][$row['measurement_id']] = true;
            $details[$row['billing_id']]['segments'][$segment] = PositionBillingService::quantity(BigDecimal::of($details[$row['billing_id']]['segments'][$segment] ?? '0')->plus((string) $row['quantity']));
        }
        $statement = $this->pdo->prepare("SELECT billing_id, work_report_billing_item_id, quantity FROM billing_lines WHERE billing_id IN ($marks) AND work_report_billing_item_id IS NOT NULL");
        $statement->execute($ids);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $details[$row['billing_id']]['reportItems'][$row['work_report_billing_item_id']] = (string) $row['quantity'];
        }
        return array_map(static fn (array $row): array => [
            'id' => $row['id'], 'title' => $row['title'], 'kind' => $row['kind'], 'kindLabel' => self::KIND_LABELS[$row['kind']] ?? $row['kind'],
            'lineCount' => (int) $row['line_count'], 'createdAt' => $row['created_at'], 'updatedAt' => $row['updated_at'],
            'creatorName' => (string) ($details[$row['id']]['creator'] ?? ''),
            'netTotal' => Decimal::money(BigDecimal::of((string) ($details[$row['id']]['net_total'] ?? '0'))->toScale(2, RoundingMode::HalfUp)),
            // Phase 5.6.1: Leistungswert ohne Abschlagsverrechnung (Schlussrechnung: Leistung ≠ Rechnungsbetrag).
            'servicesTotal' => Decimal::money(BigDecimal::of((string) ($details[$row['id']]['services_total'] ?? '0'))->toScale(2, RoundingMode::HalfUp)),
            'measurementIds' => array_keys($details[$row['id']]['measurements'] ?? []),
            'segments' => $details[$row['id']]['segments'] ?? [],
            'reportItems' => $details[$row['id']]['reportItems'] ?? [],
        ], $rows);
    }

    /** @param list<string> $numbers */
    private static function reportTitle(string $orderTitle, array $numbers): string
    {
        $suffix = (count($numbers) === 1 ? 'Rapport ' : 'Rapporte ') . implode(', ', $numbers);
        $title = trim($orderTitle) !== '' ? trim($orderTitle) . ' – ' . $suffix : $suffix;
        return mb_strlen($title) > 200 ? mb_substr($title, 0, 199) . '…' : $title;
    }

    /**
     * Herkunft der Rapportzeilen und Zuordnungen eines Belegs (Editor, Leistungsnachweise).
     *
     * @param list<array<string,mixed>> $lines
     * @return array{items:array<string,array<string,mixed>>,reports:list<array<string,mixed>>}
     */
    private function lineSources(array $lines, array $allocations): array
    {
        $itemIds = [];
        $reportIds = [];
        foreach ($lines as $line) {
            if ($line['line_kind'] === 'work_report_item') {
                $itemIds[] = (string) $line['work_report_billing_item_id'];
                $reportIds[(string) $line['work_report_id']] = true;
            }
        }
        foreach ($allocations as $allocation) {
            $reportIds[(string) $allocation['work_report_id']] = true;
        }
        $usage = $this->reportBilling->usage($itemIds);
        $items = [];
        foreach ($itemIds as $itemId) {
            $item = $this->reportBilling->item($itemId);
            $items[$itemId] = $item === null ? ['stale' => true] : WorkReportBillingState::item($item, (string) $item['report_billing_mode'], $usage[$itemId] ?? [])
                + ['stale' => false, 'reportNumber' => $item['report_number'], 'superseded' => $item['superseded_by_id'] !== null];
        }
        $reports = array_map(static fn (array $report): array => [
            'id' => $report['id'], 'number' => $report['report_number'], 'workDate' => $report['labor_from'] ?? $report['work_date'],
            'workDateTo' => $report['labor_to'] ?? $report['work_date_to'], 'superseded' => $report['superseded_by_id'] !== null,
            'pdfUrl' => '/api/work-reports/' . rawurlencode((string) $report['id']) . '/pdf',
        ], array_values($this->reportBilling->reports(array_keys($reportIds))));
        usort($reports, static fn (array $a, array $b): int => [$a['workDate'], $a['number']] <=> [$b['workDate'], $b['number']]);
        return ['items' => $items, 'reports' => $reports];
    }

    // -------------------------------------------------------------------------
    // Ablauf B: bestehende Rechnung nacherfassen
    // -------------------------------------------------------------------------

    /**
     * Bestehende (z. B. bereits in der Buchhaltungssoftware erstellte) Rechnung nacherfassen:
     * Pflicht sind Belegnummer, Belegdatum, Belegart und Nettobetrag. Ohne Leistungszuordnung
     * (Abschlag: als Abschlagsbetrag). An kaufmännisch abgeschlossenen Aufträgen nur Belege bis zum
     * Abschlussdatum, gekennzeichnet als „nachträglich erfasst“; der Abschluss bleibt bestehen.
     *
     * @param array<string,mixed> $input
     * @param array{path:string,name:string}|null $upload
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function record(array $input, ?array $upload, array $actor): array
    {
        $this->requireWrite($actor);
        $kind = $this->kind($input['kind'] ?? 'invoice', true);
        $external = $this->externalInput($input);
        $id = Uuid::v4();
        $file = $upload !== null ? $this->acceptFile($id, $upload, $actor) : null;
        $now = Clock::now();
        try {
            $this->transaction(function () use ($id, $input, $actor, $kind, $external, $file, $now): void {
                $order = $this->billings->orderState((string) ($input['orderId'] ?? '')) ?? throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
                $afterClosure = $order['billing_closed_at'] !== null;
                if ($afterClosure && $external['external_date'] > \App\Support\Clock::localDate((string) $order['billing_closed_at'])) {
                    throw new OrderValidationException(['Der Auftrag ist kaufmännisch abgeschlossen. Nachträglich erfasst werden können nur Rechnungen, die bis zum Abschluss ('
                        . (new DateTimeImmutable(\App\Support\Clock::localDate((string) $order['billing_closed_at'])))->format('d.m.Y') . ') entstanden sind. Für spätere Rechnungen die Abrechnung wieder öffnen lassen.']);
                }
                [$from, $to] = $this->period($input);
                [$recipientId, $addressKey] = $this->recipientInput($input, $this->defaultRecipientRow($order));
                // Bestehende Belege dürfen auf inzwischen beendete Kundenrollen verweisen (historischer Empfänger).
                $snapshot = $this->recipientSnapshot($recipientId ?? (string) $order['customer_id'], $addressKey, false);
                $relatedId = null;
                if ($kind === 'replacement') {
                    // Ersatzrechnung: nur zu einem stornierten Beleg desselben Auftrags, höchstens einmal (keine doppelten Erlöse).
                    $chain = new BillingChain($this->billings->forOrder((string) $order['id']));
                    $original = $chain->find(trim((string) ($input['relatedBillingId'] ?? '')));
                    if ($original === null || $original['status'] !== 'booked' || !in_array($original['kind'], BillingCalculator::BASE_KINDS, true) || $original['kind'] === 'progress') {
                        throw new OrderValidationException(['Bitte die stornierte Rechnung wählen, die ersetzt wird.']);
                    }
                    if ($chain->state((string) $original['id'])['key'] !== 'cancelled') {
                        throw new OrderValidationException(['Eine Ersatzrechnung setzt voraus, dass die ursprüngliche Rechnung vollständig storniert ist. Bitte zuerst das Storno erfassen oder „Stornieren und ersetzen“ verwenden.']);
                    }
                    foreach ($chain->children((string) $original['id']) as $child) {
                        if ($child['kind'] === 'replacement') {
                            throw new OrderValidationException(['Zu dieser Rechnung ist bereits eine Ersatzrechnung erfasst.']);
                        }
                    }
                    $relatedId = (string) $original['id'];
                    $root = $chain->root($original) ?? $original;
                    $external['external_issuer'] = $root['kind'] === 'client_credit' ? self::customerIssuer($order) : '';
                } elseif ($kind === 'client_credit') {
                    // Gutschriftsverfahren: Aussteller ist der Auftraggeber (eigener Nummernkreis des Auftraggebers).
                    $external['external_issuer'] = self::customerIssuer($order);
                }
                if ($kind === 'final') {
                    // Phase 5.6.1: bereits extern erstellte Schlussrechnung – gleiche Regeln wie in Calight [E9].
                    $this->assertSingleFinal((string) $order['id'], null);
                }
                $deductions = $kind === 'final' ? self::recordDeductions($input['deductions'] ?? []) : [];
                $warnings = $this->externalWarnings($external, null, (string) $order['id']);
                if ($this->billings->preparedCountForOrder((string) $order['id']) > 0) {
                    // Eine vorbereitete Abrechnung wird über „Rechnung erfassen“ abgeschlossen, nicht durch einen weiteren Beleg.
                    $warnings[] = ['key' => 'prepared', 'message' => 'Zu diesem Auftrag gibt es eine vorbereitete Abrechnung ohne erfasste Rechnung. Gehört die Rechnung dazu, bitte die vorbereitete Abrechnung übernehmen. Wirklich als weitere, unabhängige Rechnung erfassen?'];
                }
                if ($order['billing_closure_kind'] === 'no_billing') {
                    $warnings[] = ['key' => 'no_billing', 'message' => 'Der Auftrag wurde als „Keine Abrechnung erforderlich“ abgeschlossen. Trotzdem eine Rechnung erfassen?'];
                }
                $this->confirmWarnings($warnings, ($input['confirm'] ?? false) === true);
                $title = $this->text($input['title'] ?? '', 200, 'Bezeichnung');
                $this->billings->insert([
                    'id' => $id, 'kind' => $kind, 'final_mode' => $kind === 'final' ? 'remaining' : null, 'status' => 'draft', 'origin' => 'recorded',
                    'title' => $title !== '' ? $title : (string) $order['title'],
                    'customer_id' => $order['customer_id'], 'order_id' => $order['id'],
                    'recipient_customer_id' => $snapshot['customerId'], 'recipient_address_key' => $addressKey,
                    'period_from' => $from, 'period_to' => $to, 'notes' => $this->text($input['notes'] ?? '', 2000, 'Bemerkung'),
                    'related_billing_id' => $relatedId,
                    'created_by_user_id' => (string) $actor['id'], 'created_at' => $now, 'updated_at' => $now,
                ]);
                $lineKind = $kind === 'progress' ? 'progress_amount' : 'unassigned_amount';
                // Schlussrechnung mit Abschlagsverrechnung: Leistungswert (Rechnungsbetrag + verrechnete Abschläge) als Betrag
                // ohne Leistungszuordnung – zugeordnet wird wie bei jeder erfassten Rechnung über die Leistungszuordnung.
                $deducted = array_reduce($deductions, static fn (BigDecimal $sum, array $entry): BigDecimal => $sum->plus($entry['amount']), BigDecimal::zero());
                $lines = [$this->line($id, (string) $order['id'], 1, $lineKind, self::LINE_LABELS[$lineKind], null, '', null, Decimal::money($deducted->plus($external['external_net_total'])), $now)];
                if ($deductions !== []) {
                    $labels = $this->assertDeductions((string) $order['id'], $id, $deductions);
                    foreach ($deductions as $deduction) {
                        $lines[] = $this->line($id, (string) $order['id'], count($lines) + 1, 'progress_deduction', $labels[$deduction['relatedLineId']], null, '', null,
                            Decimal::money(BigDecimal::of($deduction['amount'])->negated()), $now) + ['related_line_id' => $deduction['relatedLineId']];
                    }
                }
                $this->billings->replaceLines($id, $lines);
                $number = $this->numberRanges->allocate('billing', 'billing', $id, Uuid::v4(), new DateTimeImmutable($now));
                if (!$this->billings->update($id, 1, $external + [
                    'status' => 'booked', 'billing_number' => $number, 'recipient_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'recorded_after_closure' => $afterClosure ? 1 : 0, 'booked_by_user_id' => (string) $actor['id'], 'booked_at' => $now, 'updated_at' => $now,
                ])) {
                    throw new OrderValidationException(['Die Rechnung konnte nicht erfasst werden. Bitte erneut versuchen.']);
                }
                $this->billings->addEvent($id, 'recorded', (string) $actor['id'], $now, $afterClosure ? 'Nach dem kaufmännischen Abschluss erfasst.' : '', null, self::referenceValues($external));
                if ($file !== null) {
                    $this->billings->addFile($file);
                    $this->billings->addEvent($id, 'file_added', (string) $actor['id'], $now);
                }
            });
        } catch (Throwable $exception) {
            $this->discardStoredFile($file);
            throw $exception;
        }
        return $this->detail($id, $actor);
    }

    // -------------------------------------------------------------------------
    // Rechnungskorrekturen, Stornos, Ersatzrechnungen, Ausbuchungen (Phase 5.3, BILLING_CONCEPT 24)
    // -------------------------------------------------------------------------

    /**
     * Korrektur eines erfassten Belegs: Rechnungskorrektur bzw. Gutschrift (Teilbetrag), Storno
     * (gesamter noch wirksamer Betrag) oder Storno mit Ersatzrechnung (atomar). Beträge positiv; die
     * Wirkung folgt dem Vorzeichen des Ursprungs. Leistungsmengen werden nur ausdrücklich freigegeben.
     * Mit „dryRun“ wird der Vorgang vollständig geprüft und berechnet, aber nicht gespeichert
     * (Wirkungsübersicht vor dem Speichern).
     *
     * @param array<string,mixed> $input mode (correct|cancel|cancel_replace), reasonCode, reasonText, releaseMode,
     *        releases [{itemId, quantity}], externe Belegangaben, replacement {externe Angaben}, expectedRemaining, confirm, dryRun
     * @param array{path:string,name:string}|null $upload Korrekturbeleg als PDF
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function correct(string $id, array $input, ?array $upload, array $actor, bool $ownIssue = false, ?string $presetId = null): array
    {
        $this->requireWrite($actor);
        if ($ownIssue && $upload !== null) {
            throw new OrderValidationException(['Korrekturbelege eigener Rechnungen erstellt Calight selbst; ein hochgeladenes PDF ist nicht vorgesehen.']);
        }
        $mode = (string) ($input['mode'] ?? 'correct');
        if (!in_array($mode, ['correct', 'cancel', 'cancel_replace'], true)) {
            throw new OrderValidationException(['Bitte wählen, ob der Beleg korrigiert oder storniert wird.']);
        }
        $dryRun = self::flag($input['dryRun'] ?? false);
        $reasonCode = (string) ($input['reasonCode'] ?? '');
        if (!isset(self::REASONS[$reasonCode])) {
            throw new OrderValidationException(['Bitte einen Grund wählen.']);
        }
        $reasonText = $this->text($input['reasonText'] ?? '', 500, 'Begründung');
        if ($reasonCode === 'other' && $reasonText === '') {
            throw new OrderValidationException(['Bitte den Grund beschreiben.']);
        }
        $external = $this->externalInput($input);
        $replacement = $mode === 'cancel_replace' ? $this->externalInput(self::nested($input['replacement'] ?? null)) : null;
        if ($replacement !== null && $replacement['external_number_key'] === $external['external_number_key']) {
            throw new OrderValidationException(['Storno und Ersatzrechnung benötigen unterschiedliche Rechnungsnummern.']);
        }
        $createdId = $presetId ?? Uuid::v4();
        $replacementId = $replacement !== null ? Uuid::v4() : null;
        $file = $upload !== null && !$dryRun ? $this->acceptFile($createdId, $upload, $actor) : null;
        $now = Clock::now();
        $impact = [];
        try {
            $this->transaction(function () use ($id, $input, $actor, $mode, $reasonCode, $reasonText, $external, $replacement, $createdId, $replacementId, $file, $now, $ownIssue, &$impact): void {
                $row = $this->billings->find($id) ?? throw new OrderValidationException(['Abrechnung wurde nicht gefunden.']);
                if ($row['status'] !== 'booked' || $row['kind'] === 'write_off' || $row['order_id'] === null) {
                    throw new OrderValidationException(['Korrigiert oder storniert werden können nur erfasste Rechnungen und Gutschriften.']);
                }
                $order = $this->billings->orderState((string) $row['order_id']) ?? throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
                $before = $this->summary($order);
                $chain = new BillingChain($this->billings->forOrder((string) $order['id']));
                $isCorrection = in_array($row['kind'], BillingCalculator::CORRECTION_KINDS, true);
                // Phase 5.7.3: Korrekturen eigener Rechnungen nur als eigener Korrekturbeleg (Nummer, PDF und Steuer
                // aus Calight); externe Belegnummern sind für sie ausgeschlossen, und umgekehrt.
                $own = $this->billings->ownInvoice($id) !== null;
                if ($own !== $ownIssue) {
                    throw new OrderValidationException([$own
                        ? 'Diese Rechnung wurde in Calight erstellt. Korrektur und Storno erstellt Calight als eigenen Beleg mit eigener Nummer; bitte „Rechnungskorrektur“ in der Abrechnung verwenden.'
                        : 'Ein eigener Korrekturbeleg ist nur für in Calight erstellte Rechnungen vorgesehen.']);
                }
                if ($own && $mode === 'cancel_replace') {
                    throw new OrderValidationException(['Eine eigene Rechnung wird storniert (mit Freigabe der Leistungen) und anschließend über eine neue Abrechnung neu erstellt. Bitte „Stornieren“ wählen.']);
                }
                if ($isCorrection && $mode !== 'cancel') {
                    throw new OrderValidationException(['Rechnungskorrekturen und Stornos können nur vollständig storniert werden. Für einen anderen Betrag bitte die Korrektur stornieren und neu erfassen.']);
                }
                if ($mode === 'cancel_replace' && ($row['kind'] === 'progress' || !in_array($row['kind'], BillingCalculator::BASE_KINDS, true))) {
                    throw new OrderValidationException(['Eine Ersatzrechnung ist nur für Rechnungen, Teilrechnungen und Gutschriften des Auftraggebers vorgesehen. Abschlagsrechnungen bitte stornieren und neu erfassen.']);
                }
                $remaining = $chain->remaining($id);
                // Phase 5.6.1: Schlussrechnung über 0,00 € (vollständig mit Abschlägen verrechnet) – Storno über 0,00 €
                // gibt Leistungen und Abschlagsverrechnung wieder frei.
                $zeroFinal = self::zeroFinal($row, $chain) && $mode === 'cancel';
                if (!$remaining->isPositive() && !$zeroFinal) {
                    throw new OrderValidationException(['Dieser Beleg ist bereits vollständig korrigiert bzw. storniert.']);
                }
                $expected = $this->money($input['expectedRemaining'] ?? '', 'Korrigierbarer Betrag');
                if ($expected !== null && !$remaining->isEqualTo($expected)) {
                    throw new BillingConflictException();
                }
                $amount = BigDecimal::of($external['external_net_total']);
                if (!$amount->isPositive() && !($zeroFinal && $amount->isZero())) {
                    throw new OrderValidationException(['Der Betrag muss größer als 0 € sein.']);
                }
                if ($mode === 'correct' && $amount->isGreaterThan($remaining)) {
                    throw new OrderValidationException(['Der Korrekturbetrag übersteigt den noch korrigierbaren Betrag (' . self::euro($remaining) . '). Ein Beleg kann höchstens bis zu seinem Restbetrag korrigiert werden.']);
                }
                if ($mode !== 'correct' && !$amount->isEqualTo($remaining)) {
                    throw new OrderValidationException(['Ein Storno umfasst immer den gesamten noch wirksamen Betrag (' . self::euro($remaining) . '). Für einen Teilbetrag bitte „Korrigieren“ wählen.']);
                }
                if ($row['kind'] === 'progress') {
                    // Phase 5.6: Ein verrechneter bzw. zur Verrechnung vorbereiteter Abschlag darf nicht unter den verrechneten Betrag sinken.
                    $bound = $this->deductedFrom((string) $order['id'], $id);
                    if ($bound->isPositive() && $remaining->minus($amount)->isLessThan($bound)) {
                        throw new OrderValidationException(['Von diesem Abschlag sind ' . self::euro($bound) . ' in einer Schlussrechnung verrechnet oder zur Verrechnung vorbereitet. '
                            . 'Er kann höchstens um ' . self::euro($remaining->minus($bound)) . ' korrigiert werden. Bitte zuerst die Schlussrechnung korrigieren bzw. stornieren oder die vorbereitete Schlussrechnung verwerfen.']);
                    }
                }

                // Leistungsmengen: Storno einer Korrektur belastet deren Freigaben erneut; sonst nur ausdrücklich gewählte Freigaben.
                [$releaseMode, $releases] = $isCorrection
                    ? ['none', $this->rebillRows($id)]
                    : $this->releaseRows($id, $mode === 'cancel_replace' ? 'full' : (string) ($input['releaseMode'] ?? ''), $input['releases'] ?? []);
                if ($isCorrection) {
                    $this->assertRebillCapacity($releases, (string) $order['id']);
                }
                $closed = $order['billing_closed_at'] !== null;
                $releasing = array_filter($releases, static fn (array $release): bool => $release['direction'] === 'release') !== [];
                // Phase 5.5.3: Werden Leistungen wieder abrechenbar, gilt der kaufmännische Abschluss nicht mehr. Er wird im
                // selben Schritt aufgehoben (Verlauf am Auftrag); wie jede Wiedereröffnung nur durch Administratoren.
                $reopen = $closed && $releasing && $mode !== 'cancel_replace';
                if ($reopen && ($actor['role'] ?? '') !== 'admin') {
                    throw new OrderValidationException(['Der Auftrag ist kaufmännisch abgeschlossen. Werden Leistungen wieder abrechenbar, muss der Abschluss aufgehoben werden; das dürfen nur Administratoren. '
                        . 'Alternativ die Korrektur ohne Leistungsfreigabe erfassen.']);
                }

                $root = $chain->root($row) ?? $row;
                $issuer = $root['kind'] === 'client_credit' ? self::customerIssuer($order) : '';
                $external['external_issuer'] = $issuer;
                $warnings = $this->externalWarnings($external, null, (string) $order['id']);
                if ($ownIssue) {
                    // Eigener Korrekturbeleg: Calight vergibt die Nummer selbst, und ein Storno spiegelt naturgemäß Betrag
                    // und (oft) Datum des Ursprungs – der Doppelerfassungshinweis träfe hier immer nur den Ursprung selbst.
                    $warnings = array_values(array_filter($warnings, static fn (array $warning): bool => $warning['key'] !== 'similar'));
                }
                $releaseValue = BigDecimal::zero();
                foreach ($releases as $release) {
                    $releaseValue = $release['direction'] === 'release' ? $releaseValue->plus($release['amount'])->plus((string) ($release['discount_amount'] ?? '0')) : $releaseValue;
                }
                if ($mode === 'correct' && $releaseValue->isGreaterThan($amount)) {
                    $warnings[] = ['key' => 'release_value', 'message' => 'Die wieder abrechenbaren Leistungen (' . self::euro($releaseValue) . ') übersteigen den Korrekturbetrag (' . self::euro($amount)
                        . '). Sie können erneut abgerechnet werden, obwohl nur ein Teil gutgeschrieben wird. Trotzdem so erfassen?'];
                }

                $kind = $mode === 'correct' ? 'credit' : 'cancellation';
                $title = $this->text($input['title'] ?? '', 200, 'Bezeichnung');
                $this->insertBooked($createdId, $kind, $order, $row, $external, $title !== '' ? $title : self::KIND_LABELS[$kind] . ' zu ' . self::documentName($row),
                    ['reason_code' => $reasonCode, 'reason_text' => $reasonText, 'release_mode' => $releaseMode],
                    [$this->line($createdId, (string) $order['id'], 1, 'amount_correction', self::LINE_LABELS['amount_correction'], null, '', null, Decimal::money($amount), $now)],
                    $closed, $actor, $now, self::KIND_LABELS[$kind] . ' zu ' . self::documentName($row) . '. Grund: ' . self::REASONS[$reasonCode][0] . ($reasonText !== '' ? ' – ' . $reasonText : ''));
                if ($file !== null) {
                    $this->billings->addFile($file);
                    $this->billings->addEvent($createdId, 'file_added', (string) $actor['id'], $now);
                }
                $this->insertReleases($releases, $createdId, (string) $order['id'], $actor, $now);
                if ($reopen) {
                    $this->reopenForReleases($order, $createdId, $actor, $now);
                }

                if ($replacement !== null && $replacementId !== null) {
                    $replacement['external_issuer'] = $issuer;
                    $warnings = [...$warnings, ...$this->externalWarnings($replacement, null, (string) $order['id'])];
                    $this->insertBooked($replacementId, 'replacement', $order, $row, $replacement, self::KIND_LABELS['replacement'] . ' zu ' . self::documentName($row),
                        ['reason_code' => $reasonCode, 'reason_text' => $reasonText],
                        [$this->line($replacementId, (string) $order['id'], 1, 'unassigned_amount', self::LINE_LABELS['unassigned_amount'], null, '', null, $replacement['external_net_total'], $now)],
                        $closed, $actor, $now, 'Ersatzrechnung zu ' . self::documentName($row) . ', im selben Schritt mit dem Storno erfasst.');
                    // Die Ersatzrechnung übernimmt alle freigegebenen Leistungen (keine Zwischenphase mit offener Leistung):
                    // Rapportleistungen und – seit Phase 5.5.4 – Vertragspositionen als nachträgliche Zuordnung.
                    foreach ($this->transferAllocations($releases, $replacementId, (string) $order['id'], 'Übernommen aus ' . self::documentName($row) . ' (Storno mit Ersatzrechnung)', $actor, $now) as $transfer) {
                        $this->positionRepository->insertAllocation($transfer);
                    }
                    foreach (array_filter($releases, static fn (array $release): bool => $release['target_kind'] === 'work_report_item') as $release) {
                        $this->reportBilling->insertAllocation([
                            'id' => Uuid::v4(), 'billing_id' => $replacementId, 'order_id' => $order['id'], 'work_report_id' => $release['work_report_id'],
                            'work_report_billing_item_id' => $release['work_report_billing_item_id'], 'direction' => 'allocate', 'reverses_allocation_id' => null,
                            'quantity' => $release['quantity'], 'unit_price' => $release['unit_price'], 'amount' => $release['amount'],
                            'reason' => 'Übernommen aus ' . self::documentName($row) . ' (Storno mit Ersatzrechnung)', 'user_id' => (string) $actor['id'], 'created_at' => $now,
                        ]);
                    }
                }

                $after = $this->summary($this->billings->orderState((string) $order['id']) ?? $order);
                if ($closed && self::remainingIncrease($before, $after)->isPositive()) {
                    $warnings[] = ['key' => 'closed_remaining', 'message' => 'Der Auftrag ist kaufmännisch abgeschlossen. Durch diesen Beleg steigt der rechnerisch noch nicht berechnete Vertragswert um '
                        . self::euro(self::remainingIncrease($before, $after)) . '. Der Abschluss bleibt bestehen. Trotzdem erfassen?'];
                }
                $this->confirmWarnings($warnings, self::flag($input['confirm'] ?? false));
                $impact = $this->impact($before, $after, $releases, $closed && !$reopen) + [
                    'reopensBilling' => $reopen,
                    // Stornieren und ersetzen: Leistungen werden auf die Ersatzrechnung übertragen, nie zwischenzeitlich frei.
                    'transfer' => $replacement !== null,
                    'remainingCorrectable' => Decimal::money((new BillingChain($this->billings->forOrder((string) $order['id'])))->remaining($id)),
                    'documents' => array_values(array_filter([
                        ['kind' => $kind, 'kindLabel' => self::KIND_LABELS[$kind], 'amount' => Decimal::money($amount),
                            'effect' => Decimal::money($amount->multipliedBy(-BillingCalculator::sign($row, $chain->byId())))],
                        $replacement !== null ? ['kind' => 'replacement', 'kindLabel' => self::KIND_LABELS['replacement'], 'amount' => $replacement['external_net_total'], 'effect' => $replacement['external_net_total']] : null,
                    ])),
                ];
            }, $dryRun);
        } catch (Throwable $exception) {
            $this->discardStoredFile($file);
            throw $exception;
        }
        if ($dryRun) {
            return ['dryRun' => true, 'impact' => $impact];
        }
        return ['dryRun' => false, 'impact' => $impact, 'createdIds' => array_values(array_filter([$createdId, $replacementId])), 'billing' => $this->detail($id, $actor)];
    }

    /**
     * Ausbuchung (Abrechnungsverzicht): Rapportleistungen bzw. ein Vertragsbetrag werden bewusst nicht
     * berechnet. Kein Erlös; die Leistungen gelten als erledigt und sind nicht mehr abrechenbar; der
     * Betrag gilt nicht als offen. Nur an kaufmännisch offenen Aufträgen; aufhebbar.
     *
     * @param array<string,mixed> $input orderId, reasonText, title, items [{itemId, quantity}], amount, confirm, dryRun
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function writeOff(array $input, array $actor): array
    {
        $this->requireWrite($actor);
        $dryRun = self::flag($input['dryRun'] ?? false);
        $reason = $this->text($input['reasonText'] ?? '', 500, 'Begründung');
        if ($reason === '') {
            throw new OrderValidationException(['Bitte begründen, warum die Leistungen nicht berechnet werden.']);
        }
        $list = static fn (mixed $value): array => is_array($value) && array_is_list($value) ? $value : [];
        $entries = $list($input['items'] ?? null);
        // Phase 5.5.5: Aufmaß- und Vertragsleistungen (gleiche Auswahl wie „Leistungen abrechnen“) sowie ganze Rapporte.
        $positionItems = $list($input['positions'] ?? null);
        $reportIds = $list($input['reportIds'] ?? null);
        if (count($entries) + count($positionItems) > self::MAX_LINES || count($reportIds) > 50) {
            throw new OrderValidationException(['Es können höchstens ' . self::MAX_LINES . ' Leistungen auf einmal ausgebucht werden.']);
        }
        $amount = $this->money($input['amount'] ?? '', 'Betrag');
        if ($amount !== null && !BigDecimal::of($amount)->isPositive()) {
            throw new OrderValidationException(['Der Betrag muss größer als 0 € sein.']);
        }
        if ($entries === [] && $positionItems === [] && $reportIds === [] && $amount === null) {
            throw new OrderValidationException(['Bitte Leistungen auswählen oder einen Betrag angeben, der nicht berechnet wird.']);
        }
        $id = Uuid::v4();
        $now = Clock::now();
        $impact = [];
        $this->transaction(function () use ($input, $actor, $reason, $entries, $positionItems, $reportIds, $amount, $id, $now, &$impact): void {
            $order = $this->billings->orderState(trim((string) ($input['orderId'] ?? ''))) ?? throw new OrderValidationException(['Bitte einen Auftrag wählen.']);
            $entries = [...$entries, ...$this->reportAllocationEntries((string) $order['id'], $reportIds, $input['reportItems'] ?? null)];
            if ($order['billing_closed_at'] !== null) {
                throw new OrderValidationException(['Der Auftrag ist kaufmännisch abgeschlossen. Ausbuchen ist nur möglich, solange die Abrechnung offen ist. Bitte die Abrechnung bei Bedarf wieder öffnen.']);
            }
            $before = $this->summary($order);
            $lines = [];
            $sort = 0;
            if ($entries !== []) {
                $this->assertReviewed($order);
                foreach ($this->requestedItems($entries, (string) $order['id'], false) as $itemId => [$item, $quantity, $state]) {
                    $total = $quantity->isEqualTo($state['availableQuantity']) ? $state['availableAmount'] : Decimal::money(WorkReportBillingState::amount($quantity, (string) $item['unit_price']));
                    $lines[] = ['effect' => 'not_charged', 'work_report_id' => $item['report_id'], 'work_report_billing_item_id' => $itemId]
                        + $this->line($id, (string) $order['id'], ++$sort, 'work_report_item', (string) $item['description'], (string) $quantity->toScale(Decimal::QUANTITY_SCALE), (string) $item['unit'], (string) $item['unit_price'], $total, $now);
                }
            }
            $shares = [];
            if ($positionItems !== []) {
                [$positionLines, $shares] = $this->waivedPositions($order, $positionItems, $id, $sort, $actor, $now);
                $lines = [...$lines, ...$positionLines];
                $sort += count($positionLines);
            }
            if ($amount !== null) {
                $lines[] = ['effect' => 'not_charged'] + $this->line($id, (string) $order['id'], ++$sort, 'amount_correction', 'Nicht berechneter Betrag', null, '', null, $amount, $now);
            }
            $title = $this->text($input['title'] ?? '', 200, 'Bezeichnung');
            $this->insertWriteOff($id, $order, null, $title !== '' ? $title : 'Ausbuchung – ' . $order['title'], $reason, $lines, $actor, $now, $shares);
            $after = $this->summary($this->billings->orderState((string) $order['id']) ?? $order);
            $impact = $this->impact($before, $after, [], false) + ['documents' => [['kind' => 'write_off', 'kindLabel' => self::KIND_LABELS['write_off'], 'amount' => $after['waivedNetTotal'], 'effect' => '0.00']]];
        }, $dryRun);
        if ($dryRun) {
            return ['dryRun' => true, 'impact' => $impact];
        }
        return ['dryRun' => false, 'impact' => $impact, 'createdIds' => [$id], 'billing' => $this->detail($id, $actor)];
    }

    /**
     * Ausbuchung aufheben: Gegenbeleg, der die ausgebuchten Leistungen wieder abrechenbar macht und den
     * Verzicht aufhebt. Nur einmal, nur an offenen Aufträgen; die Ausbuchung bleibt sichtbar.
     *
     * @param array<string,mixed> $input reasonText, dryRun
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function reverseWriteOff(string $id, array $input, array $actor): array
    {
        $this->requireWrite($actor);
        $dryRun = self::flag($input['dryRun'] ?? false);
        $reason = $this->text($input['reasonText'] ?? '', 500, 'Begründung');
        if ($reason === '') {
            throw new OrderValidationException(['Bitte begründen, warum die Ausbuchung aufgehoben wird.']);
        }
        $reversalId = Uuid::v4();
        $now = Clock::now();
        $impact = [];
        $this->transaction(function () use ($id, $actor, $reason, $reversalId, $now, &$impact): void {
            $row = $this->billings->find($id) ?? throw new OrderValidationException(['Abrechnung wurde nicht gefunden.']);
            if ($row['kind'] !== 'write_off' || $row['status'] !== 'booked' || $row['related_billing_id'] !== null || $row['order_id'] === null) {
                throw new OrderValidationException(['Nur eine erfasste Ausbuchung kann aufgehoben werden.']);
            }
            if ($this->billings->children($id) !== []) {
                throw new OrderValidationException(['Diese Ausbuchung wurde bereits aufgehoben.']);
            }
            $order = $this->billings->orderState((string) $row['order_id']) ?? throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
            if ($order['billing_closed_at'] !== null) {
                throw new OrderValidationException(['Der Auftrag ist kaufmännisch abgeschlossen. Eine Ausbuchung kann nur bei offener Abrechnung aufgehoben werden. Bitte die Abrechnung zuerst wieder öffnen.']);
            }
            $before = $this->summary($order);
            $total = BigDecimal::zero();
            $releases = [];
            $shares = $this->positionRepository->sharesForBilling($id);
            foreach ($this->billings->lines($id) as $line) {
                if ($line['effect'] !== 'not_charged') {
                    continue;
                }
                $total = $total->plus((string) $line['line_total']);
                if ($line['line_kind'] === 'work_report_item') {
                    $releases[] = ['source_billing_id' => $id, 'work_report_id' => $line['work_report_id'], 'work_report_billing_item_id' => $line['work_report_billing_item_id'],
                        'direction' => 'release', 'quantity' => (string) $line['quantity'], 'unit_price' => (string) $line['unit_price'], 'amount' => (string) $line['line_total']];
                }
                // Phase 5.5.5: nicht berechnete Positionen (ohne Mengenentscheidung) werden mit ihren Aufmaßanteilen wieder frei.
                if ($line['line_kind'] === 'position' && ($line['quantity_decision_id'] ?? null) === null) {
                    $releases[] = ['target_kind' => 'position', 'source_billing_id' => $id, 'target_source_type' => $line['target_source_type'],
                        'target_source_id' => $line['target_source_id'], 'target_node_id' => $line['target_node_id'], 'quantity_decision_id' => null,
                        'direction' => 'release', 'quantity' => (string) $line['quantity'], 'unit_price' => (string) $line['unit_price'], 'amount' => (string) $line['line_total'],
                        'discount_amount' => '0.00', 'shares' => array_map(static function (array $share): array {
                            [$type, $source, $node] = explode(':', (string) $share['key'], 3);
                            return ['measurement_id' => $share['root_id'], 'source_type' => $type, 'source_id' => $source, 'node_id' => $node, 'quantity' => (string) $share['quantity']];
                        }, $shares[(string) $line['id']] ?? [])];
                }
            }
            $decisions = $this->quantityDecisions->activeForWriteOff($id);
            $line = ['effect' => 'not_charged', 'quantity_decision_id' => $decisions[0]['id'] ?? null]
                + $this->line($reversalId, (string) $order['id'], 1, 'amount_correction', 'Aufhebung der Ausbuchung', null, '', null, Decimal::money($total->negated()), $now);
            $this->insertWriteOff($reversalId, $order, $id, 'Aufhebung: ' . $row['title'], $reason, [$line], $actor, $now);
            // Mehrmengen, die mit dieser Ausbuchung nicht berechnet wurden, sind danach wieder ungeklärt (neue Entscheidung, Historie bleibt).
            foreach ($decisions as $decision) {
                $this->quantityDecisions->insert($this->quantityDecisions->successor($decision, [
                    'decision' => 'withdrawn', 'quantity' => null, 'reason' => 'Ausbuchung ' . ($row['billing_number'] ?? '') . ' aufgehoben: ' . $reason,
                    'user_id' => (string) $actor['id'], 'created_at' => $now,
                ]));
            }
            $this->insertReleases(array_map(static fn (array $release): array => $release + ['target_kind' => 'work_report_item'], $releases), $reversalId, (string) $order['id'], $actor, $now);
            $after = $this->summary($this->billings->orderState((string) $order['id']) ?? $order);
            $impact = $this->impact($before, $after, $releases, false) + ['documents' => [['kind' => 'write_off', 'kindLabel' => 'Aufhebung der Ausbuchung', 'amount' => Decimal::money($total), 'effect' => '0.00']]];
        }, $dryRun);
        if ($dryRun) {
            return ['dryRun' => true, 'impact' => $impact];
        }
        return ['dryRun' => false, 'impact' => $impact, 'createdIds' => [$reversalId], 'billing' => $this->detail($id, $actor)];
    }

    /**
     * Mehrmenge nicht berechnen (Phase 5.5.1): bucht innerhalb der Transaktion des Aufrufers eine
     * Ausbuchung mit einer Positionszeile (Wirkung „nicht berechnet“, Bezug zur Mengenentscheidung)
     * über die bestehende Ausbuchungslogik (Phase 5.3). Liefert die Beleg-ID.
     *
     * @param array<string,mixed> $position Positionsangaben (sourceType, sourceId, nodeId, number, shortText, unit, unitPrice)
     * @param array<string,mixed> $actor
     */
    public function writeOffOverrun(string $orderId, string $decisionId, array $position, string $quantity, string $amount, string $reason, array $actor, string $now): string
    {
        $this->requireWrite($actor);
        $order = $this->billings->orderState($orderId) ?? throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
        if ($order['billing_closed_at'] !== null) {
            throw new OrderValidationException(['Der Auftrag ist kaufmännisch abgeschlossen. Bitte die Abrechnung bei Bedarf wieder öffnen.']);
        }
        $id = Uuid::v4();
        $line = ['effect' => 'not_charged', 'target_source_type' => $position['sourceType'], 'target_source_id' => $position['sourceId'],
            'target_node_id' => $position['nodeId'], 'quantity_decision_id' => $decisionId]
            + $this->line($id, $orderId, 1, 'position', 'Mehrmenge Pos. ' . $position['number'] . ' ' . $position['shortText'], $quantity, (string) $position['unit'], (string) $position['unitPrice'], $amount, $now);
        $this->insertWriteOff($id, $order, null, 'Mehrmenge nicht berechnet – Pos. ' . $position['number'], $reason, [$line], $actor, $now);
        return $id;
    }

    /**
     * Gebuchten Folgebeleg (Korrektur, Storno, Ersatzrechnung) anlegen: Nacherfassung in derselben
     * Transaktion, Empfänger und Leistungszeitraum wie der Ursprung.
     *
     * @param array<string,mixed> $order @param array<string,mixed> $origin @param array<string,mixed> $external
     * @param array<string,mixed> $extra @param list<array<string,mixed>> $lines @param array<string,mixed> $actor
     */
    private function insertBooked(string $id, string $kind, array $order, array $origin, array $external, string $title, array $extra, array $lines, bool $closed, array $actor, string $now, string $note): void
    {
        $this->billings->insert([
            'id' => $id, 'kind' => $kind, 'status' => 'draft', 'origin' => 'recorded', 'title' => mb_substr($title, 0, 200),
            'customer_id' => $origin['customer_id'], 'order_id' => $order['id'],
            'recipient_customer_id' => $origin['recipient_customer_id'], 'recipient_address_key' => (string) $origin['recipient_address_key'],
            'related_billing_id' => $origin['id'], 'period_from' => $origin['period_from'], 'period_to' => $origin['period_to'],
            'created_by_user_id' => (string) $actor['id'], 'created_at' => $now, 'updated_at' => $now,
        ] + $extra);
        $this->billings->replaceLines($id, $lines);
        $number = $this->numberRanges->allocate('billing', 'billing', $id, Uuid::v4(), new DateTimeImmutable($now));
        $snapshot = $origin['recipient_snapshot'] ?? json_encode($this->recipientSnapshot((string) ($origin['recipient_customer_id'] ?? $origin['customer_id']), (string) $origin['recipient_address_key'], false), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (!$this->billings->update($id, 1, $external + [
            'status' => 'booked', 'billing_number' => $number, 'recipient_snapshot' => $snapshot,
            'recorded_after_closure' => $closed ? 1 : 0, 'booked_by_user_id' => (string) $actor['id'], 'booked_at' => $now, 'updated_at' => $now,
        ])) {
            throw new BillingConflictException();
        }
        $this->billings->addEvent($id, 'recorded', (string) $actor['id'], $now, mb_substr($note, 0, 1000), null, self::referenceValues($external));
    }

    /**
     * Nicht berechnete Aufmaß- bzw. Vertragsleistungen (Phase 5.5.5): dieselbe Auswahl und Mengenprüfung wie beim
     * Abrechnen (take, Aufmaßanteile, Rundung, anteiliger Nachlass), jedoch mit Wirkung „nicht berechnet“. Nur die
     * Vertragspreisgrundlage – anerkannte Mehrmengen werden über ihre Mengenentscheidung „Nicht berechnen“ behandelt.
     *
     * @param array<string,mixed> $order @param list<mixed> $items @param array<string,mixed> $actor
     * @return array{0:list<array<string,mixed>>,1:list<array<string,mixed>>}
     */
    private function waivedPositions(array $order, array $items, string $billingId, int $sort, array $actor, string $now): array
    {
        if ($this->positions === null || ($order['order_type'] ?? '') !== 'offer') {
            throw new OrderValidationException(['Aufmaßleistungen gibt es nur bei Angebotsaufträgen.']);
        }
        $this->assertReviewed($order);
        $context = $this->positions->context((string) $order['id'], $actor);
        $working = $this->positions->take($context, $items, [], false);
        foreach ($working as $line) {
            if (!str_ends_with((string) $line['pot'], '#contract')) {
                throw new OrderValidationException([trim((string) $line['description']) . ': Anerkannte Mehrmengen bitte im Leistungsverzeichnis mit der Mengenentscheidung „Nicht berechnen“ ausbuchen.']);
            }
        }
        ['lines' => $rows, 'shares' => $shares] = $this->positions->rows($context, $working, $billingId, (string) $order['id'], $sort, $now);
        return [array_map(static fn (array $row): array => array_replace($row, ['effect' => 'not_charged']), $rows), $shares];
    }

    /** @param array<string,mixed> $order @param list<array<string,mixed>> $lines @param array<string,mixed> $actor */
    private function insertWriteOff(string $id, array $order, ?string $relatedId, string $title, string $reason, array $lines, array $actor, string $now, array $shares = []): void
    {
        $this->billings->insert([
            'id' => $id, 'kind' => 'write_off', 'status' => 'draft', 'origin' => 'recorded', 'title' => mb_substr($title, 0, 200),
            'customer_id' => $order['customer_id'], 'order_id' => $order['id'], 'related_billing_id' => $relatedId,
            'reason_code' => $relatedId === null ? 'waiver' : 'waiver_reversed', 'reason_text' => $reason,
            'created_by_user_id' => (string) $actor['id'], 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->billings->replaceLines($id, $lines);
        // Aufmaßanteile nicht berechneter Positionen (Phase 5.5.5) – wie bei einer Abrechnung nur am Entwurf zulässig.
        if ($shares !== []) {
            $this->positionRepository->insertShares($shares);
        }
        $number = $this->numberRanges->allocate('billing', 'billing', $id, Uuid::v4(), new DateTimeImmutable($now));
        if (!$this->billings->update($id, 1, ['status' => 'booked', 'billing_number' => $number, 'booked_by_user_id' => (string) $actor['id'], 'booked_at' => $now, 'updated_at' => $now])) {
            throw new BillingConflictException();
        }
        $this->billings->addEvent($id, 'recorded', (string) $actor['id'], $now, mb_substr(($relatedId === null ? 'Ausbuchung (nicht berechnet). Grund: ' : 'Ausbuchung aufgehoben. Grund: ') . $reason, 0, 1000));
    }

    /**
     * Freigaben eines Basisbelegs: keine (none), alle noch gebundenen Leistungen (full) oder ausdrücklich
     * gewählte Mengen (partial). Rapportleistungen je Rapportposition, Vertragspositionen (Phase 5.5.3) je
     * Position und Preisgrundlage (Auswahl-ID „p:…“). Nie mehr als mit dem Beleg abgerechnet und noch
     * nicht freigegeben.
     *
     * @return array{0:string,1:list<array<string,mixed>>}
     */
    private function releaseRows(string $billingId, string $mode, mixed $requested): array
    {
        if (!in_array($mode, ['none', 'partial', 'full'], true)) {
            throw new OrderValidationException(['Bitte wählen, ob und welche Leistungen wieder abrechenbar werden.']);
        }
        if ($mode === 'none') {
            return ['none', []];
        }
        $items = [];
        foreach ($this->reportBilling->consumption($billingId) as $entry) {
            $releasable = BigDecimal::of($entry['consumedQuantity'])->minus($entry['releasedQuantity']);
            if ($releasable->isPositive()) {
                $items[$entry['itemId']] = $entry + ['releasable' => $releasable];
            }
        }
        $groups = $this->positionGroups($billingId);
        $quantities = [];
        $positionQuantities = [];
        $preferred = [];
        if ($mode === 'full') {
            foreach ($items as $itemId => $entry) {
                $quantities[$itemId] = $entry['releasable'];
            }
            foreach ($groups as $groupId => $group) {
                $positionQuantities[$groupId] = $group['releasable'];
            }
        } else {
            $requested = self::nested($requested, true);
            foreach ($requested as $index => $entry) {
                $itemId = is_array($entry) ? trim((string) ($entry['itemId'] ?? '')) : '';
                $quantity = $this->decimal(is_array($entry) ? ($entry['quantity'] ?? '') : '', Decimal::QUANTITY_SCALE, 'Freigabe ' . ($index + 1) . ': Menge');
                if ($quantity === null || BigDecimal::of($quantity)->isZero()) {
                    continue;
                }
                if (isset($groups[$itemId])) {
                    $positionQuantities[$itemId] = ($positionQuantities[$itemId] ?? BigDecimal::zero())->plus($quantity);
                    // Phase 5.5.4 (13.3): optional gezielt aus einem bestimmten Aufmaß freigeben (sonst jüngste zuerst).
                    $measurementId = is_array($entry) && is_scalar($entry['measurementId'] ?? null) ? trim((string) $entry['measurementId']) : '';
                    if ($measurementId !== '') {
                        $preferred[$itemId][$measurementId] = ($preferred[$itemId][$measurementId] ?? BigDecimal::zero())->plus($quantity);
                    }
                    continue;
                }
                if (!isset($items[$itemId])) {
                    throw new OrderValidationException(['Freigabe ' . ($index + 1) . ': Diese Leistung ist mit dem Beleg nicht (mehr) abgerechnet.']);
                }
                $quantities[$itemId] = ($quantities[$itemId] ?? BigDecimal::zero())->plus($quantity);
            }
            if ($quantities === [] && $positionQuantities === []) {
                throw new OrderValidationException(['Bitte mindestens eine Leistung und Menge wählen, die wieder abrechenbar wird.']);
            }
        }
        $rows = [];
        foreach ($quantities as $itemId => $quantity) {
            $entry = $items[$itemId];
            if (!$quantity->isPositive() || $quantity->isGreaterThan($entry['releasable'])) {
                throw new OrderValidationException(['„' . $entry['description'] . '“ (Rapport ' . $entry['reportNumber'] . '): höchstens ' . self::formatQuantity((string) $entry['releasable']) . ' ' . $entry['unit']
                    . ' können freigegeben werden. Bereits freigegebene Leistungen werden nicht erneut freigegeben.']);
            }
            // Wert zum Preis des Verbrauchs; vollständige Freigabe exakt zum verbrauchten Restbetrag (keine Rundungsreste).
            $amount = $quantity->isEqualTo($entry['releasable'])
                ? BigDecimal::of($entry['consumedAmount'])->minus($entry['releasedAmount'])
                : WorkReportBillingState::amount($quantity, $entry['unitPrice']);
            $rows[] = ['target_kind' => 'work_report_item', 'source_billing_id' => $billingId, 'work_report_id' => $entry['reportId'], 'work_report_billing_item_id' => $itemId, 'direction' => 'release',
                'quantity' => (string) $quantity->toScale(Decimal::QUANTITY_SCALE), 'unit_price' => $entry['unitPrice'], 'amount' => Decimal::money($amount->isNegative() ? BigDecimal::zero() : $amount),
                'display' => ['source' => 'Rapport ' . $entry['reportNumber'], 'description' => $entry['description'], 'unit' => $entry['unit']]];
        }
        $rows = [...$rows, ...$this->positionReleaseRows($billingId, $groups, $positionQuantities, $preferred)];
        return [$rows === [] ? 'none' : $mode, $rows];
    }

    /**
     * Noch gebundener Positionsverbrauch eines Belegs je Position und Preisgrundlage (Phase 5.5.3).
     * Auswahl-ID: „p:“ + Positionsschlüssel + „|“ + Mengenentscheidung (leer = Vertragspreis).
     *
     * @return array<string,array<string,mixed>>
     */
    private function positionGroups(string $billingId): array
    {
        $groups = [];
        foreach ($this->positionRepository->positionConsumption($billingId) as $row) {
            $key = $row['source_type'] . ':' . $row['source_id'] . ':' . $row['node_id'];
            $id = 'p:' . $key . '|' . (string) ($row['decision_id'] ?? '');
            $zero = BigDecimal::zero();
            $group = $groups[$id] ?? ['id' => $id, 'key' => $key, 'sourceType' => (string) $row['source_type'], 'sourceId' => (string) $row['source_id'], 'nodeId' => (string) $row['node_id'],
                'decisionId' => $row['decision_id'] !== null ? (string) $row['decision_id'] : null, 'unitPrice' => (string) $row['unit_price'], 'unit' => '', 'description' => '',
                'consumedQuantity' => $zero, 'consumedAmount' => $zero, 'releasedQuantity' => $zero, 'releasedAmount' => $zero, 'releasedDiscount' => $zero];
            if ($row['kind'] === 'consumed') {
                $group['consumedQuantity'] = $group['consumedQuantity']->plus((string) $row['quantity']);
                $group['consumedAmount'] = $group['consumedAmount']->plus((string) $row['amount']);
                $group['unit'] = $group['unit'] !== '' ? $group['unit'] : (string) $row['unit'];
                $group['description'] = $group['description'] !== '' ? $group['description'] : (string) $row['description'];
            } else {
                $group['releasedQuantity'] = $group['releasedQuantity']->plus((string) $row['quantity']);
                $group['releasedAmount'] = $group['releasedAmount']->plus((string) $row['amount']);
                $group['releasedDiscount'] = $group['releasedDiscount']->plus((string) $row['discount_amount']);
            }
            $groups[$id] = $group;
        }
        $shares = [];
        foreach ($this->positionRepository->boundShares($billingId) as $share) {
            $shares['p:' . $share['key'] . '|' . (string) ($share['decision_id'] ?? '')][] = $share;
        }
        $result = [];
        foreach ($groups as $id => $group) {
            $group['releasable'] = $group['consumedQuantity']->minus($group['releasedQuantity']);
            $group['releasableAmount'] = $group['consumedAmount']->minus($group['releasedAmount']);
            $group['shares'] = $shares[$id] ?? [];
            if ($group['releasable']->isGreaterThan('0.0005')) {
                $result[$id] = $group;
            }
        }
        return $result;
    }

    /**
     * Positionsfreigaben mit Aufmaßanteilen (jüngste Aufmaße zuerst) und anteiligem Nachlass der Quelle.
     * Ohne eindeutige Aufmaßanteile wird keine Menge erfunden: Anteile werden nur aus den mit dem Beleg
     * tatsächlich abgerechneten Anteilen genommen; ein Rest ist nur bei Abrechnung „nach Vertrag“ zulässig.
     *
     * @param array<string,array<string,mixed>> $groups @param array<string,BigDecimal> $quantities
     * @return list<array<string,mixed>>
     */
    private function positionReleaseRows(string $billingId, array $groups, array $quantities, array $preferred = []): array
    {
        if ($quantities === []) {
            return [];
        }
        $discounts = $this->positionRepository->boundDiscounts($billingId);
        $left = [];
        foreach ($discounts as $sourceKey => $entry) {
            $left[$sourceKey] = ['discount' => BigDecimal::of($entry['discount']), 'value' => BigDecimal::of($entry['value'])];
        }
        $rows = [];
        foreach ($quantities as $groupId => $quantity) {
            $group = $groups[$groupId];
            $label = trim($group['description']) !== '' ? $group['description'] : 'Position';
            if (!$quantity->isPositive() || $quantity->isGreaterThan($group['releasable']->plus('0.0005'))) {
                throw new OrderValidationException(['„' . $label . '“: höchstens ' . self::formatQuantity((string) $group['releasable']->toScale(Decimal::QUANTITY_SCALE)) . ' ' . $group['unit']
                    . ' können freigegeben werden. Bereits freigegebene Leistungen werden nicht erneut freigegeben.']);
            }
            $full = $quantity->isGreaterThanOrEqualTo($group['releasable']);
            $quantity = $full ? $group['releasable'] : $quantity;
            // Betrag kumulativ zum Preis der Abrechnung (D10); vollständige Freigabe exakt zum gebundenen Restbetrag.
            $amount = $full ? $group['releasableAmount']
                : $group['releasedQuantity']->plus($quantity)->multipliedBy($group['unitPrice'])->toScale(Decimal::MONEY_SCALE, RoundingMode::HalfUp)->minus($group['releasedAmount']);
            $amount = BigDecimal::min(BigDecimal::max($amount, BigDecimal::zero()), $group['releasableAmount']);
            // Anteiliger Nachlass der Quelle, bezogen auf den mit diesem Beleg noch gebundenen Positionswert der Quelle.
            $sourceKey = $group['sourceType'] . ':' . $group['sourceId'];
            $discount = BigDecimal::zero();
            if (isset($left[$sourceKey]) && $left[$sourceKey]['value']->isPositive() && !$left[$sourceKey]['discount']->isZero()) {
                $discount = $amount->isGreaterThanOrEqualTo($left[$sourceKey]['value']) ? $left[$sourceKey]['discount']
                    : $left[$sourceKey]['discount']->multipliedBy($amount)->dividedBy($left[$sourceKey]['value'], Decimal::MONEY_SCALE, RoundingMode::HalfUp);
                $left[$sourceKey]['discount'] = $left[$sourceKey]['discount']->minus($discount);
                $left[$sourceKey]['value'] = $left[$sourceKey]['value']->minus($amount);
            }
            // Aufmaßanteile: jüngste zuerst (dokumentierte Regel, wie beim Kürzen im Editor); gezielt gewählte Aufmaße
            // (13.3) zuerst und höchstens mit der dort gewählten Menge.
            $need = $quantity;
            $shares = [];
            if (isset($preferred[$groupId])) {
                $ordered = [];
                foreach ($preferred[$groupId] as $measurementId => $wanted) {
                    $match = array_values(array_filter($group['shares'], static fn (array $share): bool => (string) $share['measurement_id'] === (string) $measurementId));
                    if ($match === [] || $wanted->isGreaterThan(BigDecimal::of((string) $match[0]['quantity'])->plus('0.0005'))) {
                        throw new OrderValidationException(['„' . $label . '“: Aus dem gewählten Aufmaß ist diese Menge mit dem Beleg nicht (mehr) abgerechnet.']);
                    }
                    $ordered[] = ['quantity' => (string) $wanted] + $match[0];
                }
                $rest = array_values(array_filter($group['shares'], static fn (array $share): bool => !isset($preferred[$groupId][(string) $share['measurement_id']])));
                $group['shares'] = [...$ordered, ...$rest];
            }
            $sharedTotal = BigDecimal::zero();
            foreach ($group['shares'] as $share) {
                $sharedTotal = $sharedTotal->plus(BigDecimal::of((string) $share['quantity'])->toScale(Decimal::QUANTITY_SCALE, RoundingMode::HalfUp));
            }
            foreach ($group['shares'] as $share) {
                if (!$need->isPositive()) {
                    break;
                }
                $bound = BigDecimal::of((string) $share['quantity'])->toScale(Decimal::QUANTITY_SCALE, RoundingMode::HalfUp);
                $take = BigDecimal::min($bound, $need);
                if ($take->isPositive()) {
                    [$type, $sourceId, $node] = explode(':', (string) $share['key'], 3);
                    $shares[] = ['measurement_id' => (string) $share['measurement_id'], 'source_type' => $type, 'source_id' => $sourceId, 'node_id' => $node,
                        'quantity' => (string) $take->toScale(Decimal::QUANTITY_SCALE), 'number' => (string) $share['measurement_number']];
                    $need = $need->minus($take);
                }
            }
            $unshared = $group['releasable']->minus($sharedTotal);
            if ($need->isGreaterThan($unshared->plus('0.0005'))) {
                throw new OrderValidationException(['„' . $label . '“: Die Zuordnung zu den Aufmaßen ist nicht eindeutig nachvollziehbar. Es wird keine Menge freigegeben, die keinem Aufmaß zugeordnet ist.']);
            }
            $rows[] = ['target_kind' => 'position', 'source_billing_id' => $billingId, 'target_source_type' => $group['sourceType'], 'target_source_id' => $group['sourceId'],
                'target_node_id' => $group['nodeId'], 'quantity_decision_id' => $group['decisionId'], 'direction' => 'release',
                'quantity' => (string) $quantity->toScale(Decimal::QUANTITY_SCALE), 'unit_price' => $group['unitPrice'], 'amount' => Decimal::money($amount), 'discount_amount' => Decimal::money($discount),
                'shares' => $shares,
                'display' => ['source' => implode(', ', array_map(static fn (array $share): string => $share['number'], $shares)) ?: 'Nach Vertrag', 'description' => $label, 'unit' => $group['unit']]];
        }
        return $rows;
    }

    /**
     * Storno mit Ersatzrechnung (Phase 5.5.4): freigegebene Positionen als nachträgliche Zuordnung der
     * Ersatzrechnung – je Aufmaßanteil bzw. Rest „nach Vertrag“, Betrag und Nachlass exakt verteilt.
     *
     * @param list<array<string,mixed>> $releases @param array<string,mixed> $actor
     * @return list<array<string,mixed>>
     */
    private function transferAllocations(array $releases, string $billingId, string $orderId, string $reason, array $actor, string $now): array
    {
        $rows = [];
        foreach ($releases as $release) {
            if ($release['target_kind'] !== 'position' || $release['direction'] !== 'release') {
                continue;
            }
            $quantity = BigDecimal::of((string) $release['quantity']);
            $parts = [];
            $shared = BigDecimal::zero();
            foreach ($release['shares'] ?? [] as $share) {
                $parts[] = [(string) $share['measurement_id'], BigDecimal::of((string) $share['quantity'])];
                $shared = $shared->plus((string) $share['quantity']);
            }
            if ($quantity->minus($shared)->isGreaterThan('0.0005')) {
                $parts[] = [null, $quantity->minus($shared)];
            }
            [$amountRest, $discountRest] = [BigDecimal::of((string) $release['amount']), BigDecimal::of((string) $release['discount_amount'])];
            foreach ($parts as $index => [$measurementId, $part]) {
                $last = $index === count($parts) - 1;
                $amount = $last ? $amountRest : BigDecimal::of((string) $release['amount'])->multipliedBy($part)->dividedBy($quantity, Decimal::MONEY_SCALE, RoundingMode::HalfUp);
                $discount = $last ? $discountRest : BigDecimal::of((string) $release['discount_amount'])->multipliedBy($part)->dividedBy($quantity, Decimal::MONEY_SCALE, RoundingMode::HalfUp);
                $amountRest = $amountRest->minus($amount);
                $discountRest = $discountRest->minus($discount);
                $rows[] = ['id' => Uuid::v4(), 'billing_id' => $billingId, 'order_id' => $orderId, 'target_source_type' => $release['target_source_type'],
                    'target_source_id' => $release['target_source_id'], 'target_node_id' => $release['target_node_id'], 'quantity_decision_id' => $release['quantity_decision_id'],
                    'pricing_basis' => $measurementId !== null ? 'measured' : 'contract', 'measurement_id' => $measurementId, 'direction' => 'allocate',
                    'reverses_allocation_id' => null, 'quantity' => (string) $part->toScale(Decimal::QUANTITY_SCALE), 'unit_price' => (string) $release['unit_price'],
                    'amount' => Decimal::money($amount), 'discount_amount' => Decimal::money($discount), 'description' => (string) ($release['display']['description'] ?? ''),
                    'unit' => (string) ($release['display']['unit'] ?? ''), 'reason' => $reason, 'user_id' => (string) $actor['id'], 'created_at' => $now];
            }
        }
        return $rows;
    }

    /**
     * Freigaben bzw. Wiederbelastungen speichern; Positionsfreigaben mit ihren Aufmaßanteilen.
     *
     * @param list<array<string,mixed>> $releases @param array<string,mixed> $actor
     */
    private function insertReleases(array $releases, string $billingId, string $orderId, array $actor, string $now): void
    {
        $columns = ['target_kind', 'source_billing_id', 'work_report_id', 'work_report_billing_item_id', 'target_source_type', 'target_source_id', 'target_node_id',
            'quantity_decision_id', 'direction', 'quantity', 'unit_price', 'amount', 'discount_amount'];
        foreach ($releases as $release) {
            $id = Uuid::v4();
            $this->reportBilling->insertRelease(array_intersect_key($release, array_flip($columns)) + ['id' => $id, 'billing_id' => $billingId, 'order_id' => $orderId,
                'user_id' => (string) $actor['id'], 'created_at' => $now]);
            $shares = [];
            foreach ($release['shares'] ?? [] as $share) {
                $shares[] = ['id' => Uuid::v4(), 'billing_line_id' => null, 'release_id' => $id, 'order_id' => $orderId, 'measurement_id' => $share['measurement_id'],
                    'source_type' => $share['source_type'], 'source_id' => $share['source_id'], 'node_id' => $share['node_id'], 'quantity' => $share['quantity'], 'created_at' => $now];
            }
            if ($shares !== []) {
                $this->positionRepository->insertShares($shares);
            }
        }
    }

    /**
     * Kaufmännischen Abschluss aufheben, weil eine Korrektur Leistungen wieder abrechenbar macht
     * (Phase 5.5.3): im selben Vorgang, mit Verlauf am Auftrag; der operative Status bleibt.
     *
     * @param array<string,mixed> $order @param array<string,mixed> $actor
     */
    private function reopenForReleases(array $order, string $correctionId, array $actor, string $now): void
    {
        $orders = new \App\Infrastructure\Persistence\OrderRepository($this->pdo);
        $kind = (string) $order['billing_closure_kind'];
        if (!$orders->reopenBilling((string) $order['id'], $kind, $now)) {
            throw new BillingConflictException();
        }
        $correction = $this->billings->find($correctionId);
        $orders->addBillingHistory((string) $order['id'], 'reopen', $kind, 'Leistungen durch ' . ($correction !== null ? self::documentName($correction) : 'eine Rechnungskorrektur')
            . ' wieder abrechenbar.', '[]', (string) $actor['id'], $now);
    }

    /** Storno einer freigebenden Korrektur: deren Freigaben erneut belasten (Kapazität prüft die Datenbank). @return list<array<string,mixed>> */
    private function rebillRows(string $correctionId): array
    {
        $net = [];
        $releases = $this->reportBilling->releasesForBilling($correctionId);
        $shares = $this->positionRepository->releaseShares(array_map(static fn (array $release): string => (string) $release['id'], $releases));
        foreach ($releases as $release) {
            $position = $release['target_kind'] === 'position';
            $key = $release['source_billing_id'] . '|' . ($position
                ? 'p:' . $release['target_source_type'] . ':' . $release['target_source_id'] . ':' . $release['target_node_id'] . '|' . (string) ($release['quantity_decision_id'] ?? '')
                : (string) $release['work_report_billing_item_id']);
            $sign = $release['direction'] === 'release' ? 1 : -1;
            $zero = BigDecimal::zero();
            $entry = $net[$key] ?? ['target_kind' => (string) $release['target_kind'], 'source_billing_id' => $release['source_billing_id'], 'work_report_id' => $release['work_report_id'],
                'work_report_billing_item_id' => $release['work_report_billing_item_id'], 'target_source_type' => $release['target_source_type'], 'target_source_id' => $release['target_source_id'],
                'target_node_id' => $release['target_node_id'], 'quantity_decision_id' => $release['quantity_decision_id'], 'direction' => 'rebill', 'quantity' => $zero,
                'unit_price' => (string) $release['unit_price'], 'amount' => $zero, 'discount_amount' => $zero, 'shareNet' => [],
                'display' => ['source' => $position ? '' : 'Rapport ' . $release['report_number'], 'description' => (string) ($release['item_description'] ?? ''), 'unit' => (string) ($release['unit'] ?? '')]];
            $entry['quantity'] = $entry['quantity']->plus(BigDecimal::of((string) $release['quantity'])->multipliedBy($sign));
            $entry['amount'] = $entry['amount']->plus(BigDecimal::of((string) $release['amount'])->multipliedBy($sign));
            $entry['discount_amount'] = $entry['discount_amount']->plus(BigDecimal::of((string) ($release['discount_amount'] ?? '0'))->multipliedBy($sign));
            foreach ($shares[(string) $release['id']] ?? [] as $share) {
                $shareKey = $share['measurement_id'] . '|' . $share['source_type'] . ':' . $share['source_id'] . ':' . $share['node_id'];
                $current = $entry['shareNet'][$shareKey] ?? ['measurement_id' => $share['measurement_id'], 'source_type' => $share['source_type'], 'source_id' => $share['source_id'],
                    'node_id' => $share['node_id'], 'number' => $share['measurement_number'], 'quantity' => $zero];
                $current['quantity'] = $current['quantity']->plus(BigDecimal::of((string) $share['quantity'])->multipliedBy($sign));
                $entry['shareNet'][$shareKey] = $current;
            }
            $net[$key] = $entry;
        }
        $positionLabels = $this->positionLabels($net);
        $rows = [];
        foreach ($net as $entry) {
            if (!$entry['quantity']->isPositive()) {
                continue;
            }
            $entry['shares'] = [];
            foreach ($entry['shareNet'] as $share) {
                if ($share['quantity']->isPositive()) {
                    $entry['shares'][] = ['quantity' => (string) $share['quantity']->toScale(Decimal::QUANTITY_SCALE)] + $share;
                }
            }
            if ($entry['target_kind'] === 'position') {
                $entry['display'] = ['source' => implode(', ', array_map(static fn (array $share): string => (string) $share['number'], $entry['shares'])) ?: 'Nach Vertrag']
                    + ($positionLabels[$entry['source_billing_id'] . '|' . $entry['target_source_type'] . ':' . $entry['target_source_id'] . ':' . $entry['target_node_id']] ?? ['description' => 'Position', 'unit' => '']);
            }
            unset($entry['shareNet']);
            $rows[] = ['quantity' => (string) $entry['quantity']->toScale(Decimal::QUANTITY_SCALE), 'amount' => Decimal::money($entry['amount']),
                'discount_amount' => Decimal::money($entry['discount_amount'])] + $entry;
        }
        return $rows;
    }

    /** Bezeichnung einer freigegebenen Vertragsposition aus der Zeile des Ursprungsbelegs. @param array<string,mixed> $release */
    private function releasePositionLabel(array $release): string
    {
        foreach ($this->positionRepository->positionConsumption((string) $release['source_billing_id']) as $row) {
            if ($row['kind'] === 'consumed' && $row['source_type'] === $release['target_source_type'] && $row['source_id'] === $release['target_source_id'] && $row['node_id'] === $release['target_node_id']) {
                return (string) $row['description'];
            }
        }
        return 'Vertragsposition';
    }

    /** Bezeichnung und Einheit freigegebener Positionen aus den Zeilen ihres Ursprungsbelegs. @param array<string,array<string,mixed>> $entries @return array<string,array{description:string,unit:string}> */
    private function positionLabels(array $entries): array
    {
        $labels = [];
        foreach ($entries as $entry) {
            if ($entry['target_kind'] !== 'position' || isset($labels[(string) $entry['source_billing_id']])) {
                continue;
            }
            foreach ($this->positionRepository->positionConsumption((string) $entry['source_billing_id']) as $row) {
                if ($row['kind'] === 'consumed') {
                    $labels[$entry['source_billing_id'] . '|' . $row['source_type'] . ':' . $row['source_id'] . ':' . $row['node_id']] ??= ['description' => (string) $row['description'], 'unit' => (string) $row['unit']];
                }
            }
            $labels[(string) $entry['source_billing_id']] = ['description' => '', 'unit' => ''];
        }
        return $labels;
    }

    /**
     * Storno einer freigebenden Korrektur (Phase 5.3.1, für Positionen 5.5.3): Die freigegebenen Mengen
     * werden wieder als abgerechnet belastet. Das ist nur möglich, soweit sie noch verfügbar sind – nicht,
     * wenn sie inzwischen erneut abgerechnet, in einer vorbereiteten Abrechnung reserviert oder ausgebucht
     * wurden. Exakt innerhalb der Transaktion; Datenbankregeln sichern zusätzlich ab.
     *
     * @param list<array<string,mixed>> $rows
     */
    private function assertRebillCapacity(array $rows, string $orderId): void
    {
        $needed = [];
        $pots = [];
        $segments = [];
        foreach ($rows as $row) {
            if ($row['direction'] !== 'rebill') {
                continue;
            }
            if ($row['target_kind'] === 'position') {
                $key = $row['target_source_type'] . ':' . $row['target_source_id'] . ':' . $row['target_node_id'];
                $pot = $key . ($row['quantity_decision_id'] === null ? '#contract' : '#d:' . $row['quantity_decision_id']);
                $pots[$pot] = ['quantity' => ($pots[$pot]['quantity'] ?? BigDecimal::zero())->plus((string) $row['quantity']), 'label' => (string) ($row['display']['description'] ?? '')];
                foreach ($row['shares'] ?? [] as $share) {
                    $segment = $share['measurement_id'] . '|' . $key . '|' . $pot;
                    $segments[$segment] = ['quantity' => ($segments[$segment]['quantity'] ?? BigDecimal::zero())->plus((string) $share['quantity']), 'label' => (string) ($row['display']['description'] ?? '')];
                }
                continue;
            }
            $key = (string) $row['work_report_billing_item_id'];
            $needed[$key] = ($needed[$key] ?? BigDecimal::zero())->plus((string) $row['quantity']);
        }
        $message = static fn (string $what): string => 'Die Korrektur kann nicht storniert werden: Die damit freigegebene Leistung (' . $what . ') wurde inzwischen erneut abgerechnet, '
            . 'in einer vorbereiteten Abrechnung reserviert oder ausgebucht. Sie würde sonst mehrfach belastet. Bitte zuerst den späteren Vorgang korrigieren bzw. stornieren oder die Ausbuchung aufheben.';
        if ($pots !== [] && $this->positions !== null) {
            /** @var \App\Domain\Billing\PositionBillingState $state */
            $state = $this->positions->context($orderId, null)['state'];
            foreach ($pots as $pot => $entry) {
                if ($entry['quantity']->isGreaterThan($state->potAvailable($pot)->plus('0.0005'))) {
                    throw new OrderValidationException([$message($entry['label'])]);
                }
            }
            $all = $state->segments();
            foreach ($segments as $segment => $entry) {
                $free = isset($all[$segment]) ? self::max($all[$segment]['quantity']->minus($all[$segment]['reserved'])->minus($all[$segment]['billed'])->minus($all[$segment]['waived']), BigDecimal::zero()) : BigDecimal::zero();
                if ($entry['quantity']->isGreaterThan($free->plus('0.0005'))) {
                    throw new OrderValidationException([$message($entry['label'])]);
                }
            }
        }
        if ($needed === []) {
            return;
        }
        $usage = $this->reportBilling->usage(array_keys($needed));
        foreach ($needed as $itemId => $quantity) {
            $item = $this->reportBilling->item($itemId);
            if ($item === null) {
                continue;
            }
            $state = WorkReportBillingState::item($item, (string) $item['report_billing_mode'], $usage[$itemId] ?? []);
            if ($quantity->isGreaterThan($state['availableQuantity'])) {
                throw new OrderValidationException([$message('Rapport ' . $item['report_number'] . ', ' . $item['description'])]);
            }
        }
    }

    private static function max(BigDecimal $a, BigDecimal $b): BigDecimal
    {
        return $a->isGreaterThan($b) ? $a : $b;
    }

    /**
     * Wirkungsübersicht vor dem Speichern: Erlös, abgerechnete Leistung, Nachlass, Verzicht und
     * verbleibender Vertragswert vorher/nachher sowie freigegebene bzw. erneut belastete Leistungen.
     *
     * @param array<string,mixed> $before @param array<string,mixed> $after @param list<array<string,mixed>> $releases
     * @return array<string,mixed>
     */
    private function impact(array $before, array $after, array $releases, bool $closed): array
    {
        $keys = ['invoicedNetTotal', 'billedPerformanceNetTotal', 'reductionNetTotal', 'settledDifferenceNetTotal', 'waivedNetTotal', 'progressNetTotal', 'unassignedNetTotal',
            'remainingContractNetTotal', 'currentContractNetTotal'];
        $pick = static fn (array $summary): array => array_intersect_key($summary, array_flip($keys));
        $items = [];
        $value = BigDecimal::zero();
        foreach ($releases as $release) {
            $display = $release['display'] ?? null;
            if ($display === null && ($release['work_report_billing_item_id'] ?? null) !== null) {
                $item = $this->reportBilling->item((string) $release['work_report_billing_item_id']);
                $display = ['source' => 'Rapport ' . ($item['report_number'] ?? ''), 'description' => $item['description'] ?? '', 'unit' => $item['unit'] ?? ''];
            }
            // Leistungswert inkl. anteiligem Nachlass der Quelle (Positionen).
            $net = BigDecimal::of((string) $release['amount'])->plus((string) ($release['discount_amount'] ?? '0'));
            $value = $release['direction'] === 'release' ? $value->plus($net) : $value;
            $items[] = [
                'direction' => $release['direction'], 'kind' => ($release['target_kind'] ?? 'work_report_item') === 'position' ? 'position' : 'work_report_item',
                'quantity' => $release['quantity'], 'amount' => Decimal::money($net),
                'description' => (string) ($display['description'] ?? ''), 'unit' => (string) ($display['unit'] ?? ''), 'source' => (string) ($display['source'] ?? ''),
                // Bisheriges Feld (Rapportnummer) für bestehende Oberflächen.
                'reportNumber' => str_starts_with((string) ($display['source'] ?? ''), 'Rapport ') ? substr((string) $display['source'], 8) : '',
            ];
        }
        return [
            'revenueEffect' => Decimal::money(BigDecimal::of($after['invoicedNetTotal'])->minus($before['invoicedNetTotal'])),
            'releasedItems' => $items,
            'releasedValue' => Decimal::money($value),
            'before' => $pick($before),
            'after' => $pick($after),
            'closed' => $closed,
        ];
    }

    /** @param array<string,mixed> $before @param array<string,mixed> $after */
    private static function remainingIncrease(array $before, array $after): BigDecimal
    {
        if ($before['remainingContractNetTotal'] === null || $after['remainingContractNetTotal'] === null) {
            return BigDecimal::zero();
        }
        return BigDecimal::of($after['remainingContractNetTotal'])->minus($before['remainingContractNetTotal']);
    }

    /** Aussteller einer Auftraggebergutschrift: der Auftraggeber (Kundenrolle des Auftrags). @param array<string,mixed> $order */
    private static function customerIssuer(array $order): string
    {
        return 'customer:' . $order['customer_id'];
    }

    /** @param array<string,mixed> $row */
    /**
     * Abschlagsverrechnung einer nacherfassten Schlussrechnung (Phase 5.6.1): [{relatedLineId, amount}] (auch als JSON-Text
     * bei Dateiupload). Betrag 0 bzw. leer = nicht verrechnet. Geprüft wird wie im Entwurf (assertDeductions).
     *
     * @return list<array{relatedLineId:string,amount:string,position:int}>
     */
    private static function recordDeductions(mixed $input): array
    {
        if (is_string($input)) {
            $input = trim($input) === '' ? [] : json_decode($input, true);
        }
        if (!is_array($input)) {
            throw new OrderValidationException(['Die Abschlagsverrechnung ist ungültig.']);
        }
        $result = [];
        foreach ($input as $index => $entry) {
            $label = 'Abschlagsverrechnung ' . ((int) $index + 1);
            $amount = is_array($entry) ? trim((string) ($entry['amount'] ?? '')) : '';
            if (!is_array($entry) || trim((string) ($entry['relatedLineId'] ?? '')) === '') {
                throw new OrderValidationException([$label . ' ist ungültig.']);
            }
            if ($amount === '' || (preg_match('/^\d+(\.\d{1,2})?$/', $amount) === 1 && BigDecimal::of($amount)->isZero())) {
                continue;
            }
            if (preg_match('/^\d+(\.\d{1,2})?$/', $amount) !== 1) {
                throw new OrderValidationException([$label . ': Bitte einen positiven Betrag mit höchstens zwei Nachkommastellen angeben.']);
            }
            $result[] = ['relatedLineId' => trim((string) $entry['relatedLineId']), 'amount' => Decimal::money(BigDecimal::of($amount)), 'position' => count($result) + 1];
        }
        return $result;
    }

    /** Erfasste, nicht stornierte Schlussrechnung über 0,00 € (Phase 5.6.1: stornierbar mit Storno über 0,00 €). @param array<string,mixed> $row */
    private static function zeroFinal(array $row, BillingChain $chain): bool
    {
        return $row['kind'] === 'final' && $row['status'] === 'booked' && BillingChain::amount($row)->isZero() && $chain->cancelledBy((string) $row['id']) === null;
    }

    private static function documentName(array $row): string
    {
        $external = trim((string) ($row['external_number'] ?? ''));
        return (self::KIND_LABELS[$row['kind']] ?? 'Beleg') . ' ' . ($external !== '' ? $external : (string) $row['billing_number']);
    }

    private static function euro(BigDecimal|string $value): string
    {
        return number_format((float) (string) $value, 2, ',', '.') . ' €';
    }

    private static function flag(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'true'], true);
    }

    /** Verschachtelte Angaben (JSON-Objekt bzw. bei Formularen als JSON-Text). @return array<int|string,mixed> */
    private static function nested(mixed $value, bool $list = false): array
    {
        if (is_string($value) && trim($value) !== '') {
            try {
                $value = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new OrderValidationException(['Ungültige Angaben.']);
            }
        }
        if (!is_array($value) || ($list && !array_is_list($value))) {
            return [];
        }
        return $value;
    }

    /**
     * Korrekturstand und Belegbeziehungen für die Abrechnungsseite.
     *
     * @param array<string,mixed> $row @param list<array<string,mixed>> $lines @param array<string,mixed>|null $order
     * @return array<string,mixed>
     */
    private function correctionView(array $row, array $lines, ?array $order, bool $writable, bool $admin = false): array
    {
        $chain = new BillingChain($row['order_id'] !== null ? $this->billings->forOrder((string) $row['order_id']) : [$row]);
        $id = (string) $row['id'];
        $state = $chain->state($id);
        $remaining = $chain->remaining($id);
        $booked = $row['status'] === 'booked';
        $base = in_array($row['kind'], BillingCalculator::BASE_KINDS, true);
        $isCorrection = in_array($row['kind'], BillingCalculator::CORRECTION_KINDS, true);
        $closed = $order !== null && $order['billing_closed_at'] !== null;
        $root = $chain->root($row);
        $link = fn (array $billing): array => [
            'id' => $billing['id'], 'number' => $billing['billing_number'], 'kind' => $billing['kind'], 'kindLabel' => $this->kindLabel($billing),
            'externalNumber' => $billing['external_number'], 'externalDate' => $billing['external_date'], 'amount' => $billing['external_net_total'],
            'reasonLabel' => isset(self::REASONS[(string) $billing['reason_code']]) ? self::REASONS[(string) $billing['reason_code']][0] : null,
            'reasonText' => (string) $billing['reason_text'],
            'effective' => in_array($billing['kind'], BillingCalculator::CORRECTION_KINDS, true) ? Decimal::money($chain->effective((string) $billing['id'])) : null,
            'state' => $chain->state((string) $billing['id']),
            'releaseMode' => $billing['release_mode'],
            'bookedAt' => $billing['booked_at'],
        ];
        $origin = $row['related_billing_id'] !== null ? $chain->find((string) $row['related_billing_id']) : null;
        $children = $chain->children($id);
        $items = [];
        if ($booked && ($base || $row['kind'] === 'write_off')) {
            foreach ($this->reportBilling->consumption($id) as $entry) {
                $releasable = BigDecimal::of($entry['consumedQuantity'])->minus($entry['releasedQuantity']);
                $items[] = $entry + ['kind' => 'work_report_item', 'source' => 'Rapport ' . $entry['reportNumber'],
                    'releasableQuantity' => (string) ($releasable->isNegative() ? BigDecimal::zero() : $releasable)->toScale(Decimal::QUANTITY_SCALE),
                    'releasableAmount' => Decimal::money(BigDecimal::of($entry['consumedAmount'])->minus($entry['releasedAmount']))];
            }
            // Phase 5.5.3: Vertragspositionen (Aufmaße bzw. nach Vertrag) mit noch gebundener Menge, Aufmaßen und Wert.
            if ($base) {
                foreach ($this->positionGroups($id) as $group) {
                    $items[] = ['itemId' => $group['id'], 'kind' => 'position', 'description' => $group['description'], 'unit' => $group['unit'], 'unitPrice' => $group['unitPrice'],
                        'source' => implode(', ', array_map(static fn (array $share): string => (string) $share['measurement_number'], $group['shares'])) ?: 'Nach Vertrag',
                        'reportNumber' => '', 'releasableQuantity' => (string) $group['releasable']->toScale(Decimal::QUANTITY_SCALE),
                        'releasableAmount' => Decimal::money($group['releasableAmount']),
                        // 13.3: Aufmaßanteile für eine optional gezielte Freigabe (Standard: jüngste zuerst).
                        'shares' => array_values(array_map(static fn (array $share): array => ['measurementId' => (string) $share['measurement_id'],
                            'number' => (string) $share['measurement_number'], 'quantity' => (string) $share['quantity']], $group['shares']))];
                }
            }
        }
        $releaseRows = $this->reportBilling->releasesForBilling($id);
        $releaseShares = $this->positionRepository->releaseShares(array_map(static fn (array $release): string => (string) $release['id'], $releaseRows));
        $releases = array_map(fn (array $release): array => [
            // Herkunft: Rapport bzw. Aufmaße der freigegebenen Anteile (Positionen ohne Aufmaß: nach Vertrag).
            'source' => $release['target_kind'] === 'position'
                ? (implode(', ', array_unique(array_map(static fn (array $share): string => (string) $share['measurement_number'], $releaseShares[(string) $release['id']] ?? []))) ?: 'Nach Vertrag')
                : 'Rapport ' . $release['report_number'],
            'direction' => $release['direction'], 'directionLabel' => $release['direction'] === 'release' ? 'Wieder abrechenbar' : 'Erneut abgerechnet',
            'sourceId' => $release['source_billing_id'], 'sourceNumber' => $release['source_number'], 'workReportId' => $release['work_report_id'], 'workReportNumber' => $release['report_number'],
            'description' => $release['item_description'] ?? $this->releasePositionLabel($release), 'quantity' => $release['quantity'], 'unit' => $release['unit'] ?? '',
            'amount' => Decimal::money(BigDecimal::of((string) $release['amount'])->plus((string) ($release['discount_amount'] ?? '0'))), 'kind' => $release['target_kind'],
            'userName' => $release['user_name'], 'at' => $release['created_at'],
        ], $releaseRows);
        $replacements = array_values(array_filter($children, static fn (array $child): bool => $child['kind'] === 'replacement'));
        $hasConsumption = array_filter($items, static fn (array $item): bool => BigDecimal::of($item['releasableQuantity'])->isPositive()) !== [];
        $effect = $booked && $row['kind'] !== 'write_off' && $row['external_net_total'] !== null ? BillingCalculator::effect($row, $chain->byId(), $lines) : null;
        $reversed = $row['kind'] === 'write_off' && $children !== [];
        return [
            'state' => $state,
            'effect' => $effect !== null ? Decimal::money($effect) : null,
            'issuer' => (string) $row['external_issuer'] !== '' ? 'customer' : 'own',
            'issuerLabel' => (string) $row['external_issuer'] !== '' ? 'Auftraggeber (Gutschriftsverfahren)' : 'Eigener Betrieb',
            'rootKind' => $root['kind'] ?? null,
            'origin' => $origin !== null ? $link($origin) : null,
            'children' => array_map($link, $children),
            'items' => $items,
            'releases' => $releases,
            'releaseMode' => $row['release_mode'],
            'reasonLabel' => isset(self::REASONS[(string) $row['reason_code']]) ? self::REASONS[(string) $row['reason_code']][0] : null,
            'reasonText' => (string) $row['reason_text'],
            'reasons' => array_map(static fn (array $reason): array => ['label' => $reason[0], 'releaseMode' => $reason[1]], self::REASONS),
            'closed' => $closed,
            'reversed' => $reversed,
            'hasConsumption' => $hasConsumption,
            'permissions' => [
                'correct' => $writable && $booked && $base && $remaining->isPositive(),
                'cancel' => $writable && $booked && ($base || $isCorrection) && ($remaining->isPositive() || self::zeroFinal($row, $chain)),
                // Phase 5.5.4: Leistungen aus Aufmaßen gehen wie Rapportleistungen als Zuordnung auf die Ersatzrechnung über.
                'replace' => $writable && $booked && $base && $row['kind'] !== 'progress' && $remaining->isPositive(),
                // Ersatzrechnung zu einem bereits stornierten Beleg nachträglich erfassen.
                'recordReplacement' => $writable && $booked && $base && $row['kind'] !== 'progress' && $state['key'] === 'cancelled' && $replacements === [],
                'reverseWriteOff' => $writable && $booked && $row['kind'] === 'write_off' && $row['related_billing_id'] === null && !$reversed && !$closed,
                // Freigebende Korrekturen an abgeschlossenen Aufträgen heben den Abschluss auf (5.5.3) – nur Administratoren.
                'release' => !$closed || $admin,
                'reopensOnRelease' => $closed && $admin,
                // „Freigegebene Leistungen abrechnen“: Korrektur bzw. Storno mit (netto) freigegebenen Leistungen, offener Auftrag.
                'rebillReleased' => $writable && $booked && $isCorrection && !$closed && array_filter($releases, static fn (array $release): bool => $release['direction'] === 'release') !== []
                    && $state['key'] !== 'cancelled',
            ],
        ];
    }

    /**
     * Verlauf eines Belegs: eigene Ereignisse und – aus den Belegbeziehungen abgeleitet – spätere
     * Korrekturen, Stornos, Ersatzrechnungen und Aufhebungen (nachvollziehbar am Ursprung).
     *
     * @param array<string,mixed> $row @param array<string,mixed> $correction
     * @return list<array<string,mixed>>
     */
    private function eventsView(string $id, array $row, array $correction, array $allocations = [], array $positionAllocations = []): array
    {
        $classified = static function (array $event): bool {
            $keys = array_keys(json_decode((string) ($event['after_json'] ?? '{}'), true) ?: []);
            return $event['action'] === 'reference_corrected' && $keys !== [] && array_diff($keys, ['Einordnung der Differenz', 'Begründung der Differenz']) === [];
        };
        $events = array_map(static fn (array $event): array => [
            'action' => $event['action'], 'label' => $classified($event) ? 'Differenz eingeordnet' : (self::EVENT_LABELS[$event['action']] ?? $event['action']), 'note' => $event['note'],
            'before' => $event['before_json'] !== null ? json_decode((string) $event['before_json'], true) : null,
            'after' => $event['after_json'] !== null ? json_decode((string) $event['after_json'], true) : null,
            'userName' => $event['user_name'], 'at' => $event['created_at'],
        ], $this->billings->events($id));
        foreach ($events as $index => $event) {
            // Phase 5.5.4: Bestätigung bzw. Wiedereröffnung der Leistungszuordnung.
            if (is_array($event['after']) && array_key_exists('Leistungszuordnung', $event['after'])) {
                $events[$index]['label'] = $event['after']['Leistungszuordnung'] === 'Offen' ? 'Leistungszuordnung wieder geöffnet' : 'Leistungszuordnung als vollständig bestätigt';
            }
        }
        // Nachträgliche Zuordnungen und Aufhebungen (Rapporte und Positionen) je Vorgang im Verlauf.
        $acts = [];
        foreach ([...$allocations, ...$positionAllocations] as $allocation) {
            $key = $allocation['direction'] . '|' . $allocation['created_at'] . '|' . $allocation['user_id'];
            $value = BigDecimal::of((string) $allocation['amount'])->plus((string) ($allocation['discount_amount'] ?? '0'));
            $acts[$key] ??= ['direction' => $allocation['direction'], 'count' => 0, 'value' => BigDecimal::zero(), 'reason' => (string) $allocation['reason'],
                'userName' => $allocation['user_name'] ?? null, 'at' => $allocation['created_at']];
            $acts[$key]['count']++;
            $acts[$key]['value'] = $acts[$key]['value']->plus($value);
        }
        foreach ($acts as $act) {
            $events[] = ['action' => $act['direction'] === 'reverse' ? 'allocation_reversed' : 'allocated',
                'label' => ($act['direction'] === 'reverse' ? 'Zuordnung aufgehoben' : 'Leistungen nachträglich zugeordnet') . ' (' . $act['count'] . ' ' . ($act['count'] === 1 ? 'Position' : 'Positionen')
                    . ', ' . self::euro($act['value']) . ')',
                'note' => $act['reason'], 'before' => null, 'after' => null, 'userName' => $act['userName'], 'at' => $act['at']];
        }
        $labels = ['credit' => 'Korrigiert durch', 'cancellation' => 'Storniert durch', 'replacement' => 'Ersetzt durch', 'write_off' => 'Aufgehoben durch'];
        foreach ($correction['children'] as $child) {
            $events[] = [
                'action' => 'related', 'label' => ($labels[$child['kind']] ?? 'Folgebeleg') . ' ' . $child['kindLabel'] . ' ' . ($child['externalNumber'] ?? $child['number']),
                'note' => trim(($child['reasonLabel'] ?? '') . ($child['reasonText'] !== '' ? ' – ' . $child['reasonText'] : ''), ' –'),
                'before' => null, 'after' => null, 'userName' => null, 'at' => $child['bookedAt'], 'billingId' => $child['id'],
            ];
        }
        usort($events, static fn (array $a, array $b): int => strcmp((string) $b['at'], (string) $a['at']));
        return $events;
    }

    /** Belegart; Aufhebungen einer Ausbuchung gesondert bezeichnet. @param array<string,mixed> $row */
    private function kindLabel(array $row): string
    {
        if ($row['kind'] === 'write_off' && ($row['related_billing_id'] ?? null) !== null) {
            return 'Aufhebung der Ausbuchung';
        }
        return self::KIND_LABELS[$row['kind']] ?? (string) $row['kind'];
    }

    // -------------------------------------------------------------------------
    // Berichtigung, Dateien, Auftragseinstellungen
    // -------------------------------------------------------------------------

    /**
     * Falsch übertragene Referenzdaten eines erfassten Belegs berichtigen: Begründung Pflicht,
     * Vorher-/Nachher-Werte im Verlauf; ein neues PDF ersetzt das bisherige, das erhalten bleibt.
     *
     * @param array<string,mixed> $input
     * @param array{path:string,name:string}|null $upload
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function correctReference(string $id, array $input, ?array $upload, array $actor): array
    {
        $this->requireWrite($actor);
        $reason = $this->text($input['reason'] ?? '', 500, 'Begründung');
        if ($reason === '') {
            throw new OrderValidationException(['Bitte die Berichtigung begründen.']);
        }
        $external = $this->externalInput($input);
        $file = $upload !== null ? $this->acceptFile($id, $upload, $actor) : null;
        $now = Clock::now();
        try {
            $this->transaction(function () use ($id, $input, $actor, $reason, $external, $file, $now): void {
                $row = $this->billings->find($id) ?? throw new OrderValidationException(['Abrechnung wurde nicht gefunden.']);
                if ($row['status'] !== 'booked' || $row['kind'] === 'write_off') {
                    throw new OrderValidationException(['Berichtigt werden können nur erfasste Rechnungen und Gutschriften.']);
                }
                // Phase 5.7.3: Eine in Calight erstellte Rechnung wird nie überschrieben (auch per Trigger gesichert).
                $this->assertNotOwn($row);
                // Der Aussteller ergibt sich aus der Belegart und bleibt bei der Berichtigung erhalten.
                $external['external_issuer'] = (string) $row['external_issuer'];
                $this->assertCorrectionAmount($row, $external['external_net_total']);
                $unchangedAmount = BigDecimal::of((string) $row['external_net_total'])->isEqualTo($external['external_net_total']);
                $difference = $row['prepared_net_total'] !== null && $unchangedAmount && !array_key_exists('differenceKind', $input)
                    ? ['difference_kind' => $row['difference_kind'], 'difference_reason' => (string) ($input['differenceReason'] ?? $row['difference_reason'])]
                    : ($row['prepared_net_total'] !== null
                    ? $this->differenceFields((string) $row['kind'], (string) $row['prepared_net_total'], $external['external_net_total'],
                        array_key_exists('differenceKind', $input) ? $input['differenceKind'] : $row['difference_kind'], $input['differenceReason'] ?? $row['difference_reason'])
                    : ['difference_kind' => null, 'difference_reason' => '']);
                $after = $external + $difference;
                $before = array_intersect_key($row, $after);
                $changed = array_keys(array_filter($after, static fn ($value, string $key): bool => (string) ($before[$key] ?? '') !== (string) ($value ?? ''), ARRAY_FILTER_USE_BOTH));
                if ($changed === [] && $file === null) {
                    throw new OrderValidationException(['Es wurde nichts geändert.']);
                }
                if (in_array('external_number_key', $changed, true) || in_array('external_system', $changed, true) || in_array('external_issuer', $changed, true)) {
                    // Harte Eindeutigkeit; Hinweise auf ähnliche Nummern sind bei Berichtigungen nicht nötig.
                    $this->externalWarnings($external, $id, (string) $row['order_id']);
                }
                if ($changed !== []) {
                    if (!$this->billings->update($id, $this->version($input), $after + ['updated_at' => $now])) {
                        throw new BillingConflictException();
                    }
                    $keys = array_flip(array_diff($changed, ['external_number_key']));
                    $this->billings->addEvent($id, 'reference_corrected', (string) $actor['id'], $now, $reason,
                        self::referenceValues(array_intersect_key($before, $keys)), self::referenceValues(array_intersect_key($after, $keys)));
                }
                if ($file !== null) {
                    $this->storeFile($row, $file, $reason, $actor, $now);
                }
            });
        } catch (Throwable $exception) {
            $this->discardStoredFile($file);
            throw $exception;
        }
        return $this->detail($id, $actor);
    }

    /**
     * Berichtigung des Betrags innerhalb von Korrekturketten (Phase 5.3): Stornobeträge ergeben sich
     * aus dem Ursprung; Korrekturen bleiben innerhalb des Restbetrags; ein Ursprung nicht unter seine
     * wirksamen Korrekturen (zusätzlich durch Trigger abgesichert). Freigegebene Mengen bleiben unberührt.
     *
     * @param array<string,mixed> $row
     */
    private function assertCorrectionAmount(array $row, string $amount): void
    {
        if (BigDecimal::of((string) $row['external_net_total'])->isEqualTo($amount) || $row['order_id'] === null) {
            return;
        }
        $chain = new BillingChain($this->billings->forOrder((string) $row['order_id']));
        $id = (string) $row['id'];
        if ($row['kind'] === 'cancellation') {
            throw new OrderValidationException(['Der Betrag eines Stornos ergibt sich aus dem stornierten Beleg und kann nicht berichtigt werden. Bei einem falschen Storno bitte das Storno stornieren und neu erfassen.']);
        }
        if ($chain->corrected($id)->isGreaterThan($amount)) {
            throw new OrderValidationException(['Der Betrag kann nicht unter die bereits wirksamen Korrekturen (' . self::euro($chain->corrected($id)) . ') berichtigt werden.']);
        }
        if ($row['kind'] === 'progress') {
            $bound = $this->deductedFrom((string) $row['order_id'], $id);
            if ($chain->corrected($id)->plus($bound)->isGreaterThan($amount)) {
                throw new OrderValidationException(['Von diesem Abschlag sind ' . self::euro($bound) . ' in einer Schlussrechnung verrechnet oder zur Verrechnung vorbereitet. Der Betrag kann nicht darunter berichtigt werden.']);
            }
        }
        if ($row['kind'] === 'credit') {
            $origin = (string) $row['related_billing_id'];
            $limit = $chain->remaining($origin)->plus($chain->effective($id));
            if (BigDecimal::of($amount)->minus($chain->corrected($id))->isGreaterThan($limit)) {
                throw new OrderValidationException(['Der berichtigte Korrekturbetrag übersteigt den noch korrigierbaren Betrag des Ursprungsbelegs (' . self::euro($limit) . ').']);
            }
        }
    }

    /**
     * Rechnungs-PDF hinterlegen (vorbereitete oder erfasste Abrechnung). Ersetzt es ein vorhandenes,
     * ist eine Begründung Pflicht; das bisherige PDF bleibt als ersetzt erhalten.
     *
     * @param array<string,mixed> $input
     * @param array{path:string,name:string} $upload
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function addFile(string $id, array $input, array $upload, array $actor): array
    {
        $this->requireWrite($actor);
        $file = $this->acceptFile($id, $upload, $actor);
        $now = Clock::now();
        try {
            $this->transaction(function () use ($id, $input, $actor, $file, $now): void {
                $row = $this->billings->find($id) ?? throw new OrderValidationException(['Abrechnung wurde nicht gefunden.']);
                if (!in_array($row['status'], ['prepared', 'booked'], true)) {
                    throw new OrderValidationException(['Ein Rechnungs-PDF kann nur zu einer vorbereiteten oder erfassten Abrechnung hinterlegt werden.']);
                }
                $this->assertNotOwn($row);
                $this->storeFile($row, $file, $this->text($input['reason'] ?? '', 500, 'Begründung'), $actor, $now);
            });
        } catch (Throwable $exception) {
            $this->discardStoredFile($file);
            throw $exception;
        }
        return $this->detail($id, $actor);
    }

    /** Abweichender Rechnungsempfänger am Auftrag (leer = Auftragskunde). Wirkt auf neue Abrechnungen. @param array<string,mixed> $input @param array<string,mixed> $actor @return array<string,mixed> */
    public function setOrderRecipient(string $orderId, array $input, array $actor): array
    {
        $this->requireWrite($actor);
        $this->transaction(function () use ($orderId, $input): void {
            $order = $this->billings->orderState($orderId) ?? throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
            $customerId = trim((string) ($input['recipientCustomerId'] ?? ''));
            $addressKey = trim((string) ($input['recipientAddressKey'] ?? ''));
            if ($customerId === '' || $customerId === (string) $order['customer_id']) {
                $this->billings->setOrderRecipient($orderId, $customerId === '' ? null : $customerId, $customerId === '' ? '' : $addressKey);
                return;
            }
            $unchanged = $customerId === (string) ($order['billing_recipient_customer_id'] ?? '') && $addressKey === (string) $order['billing_recipient_address_key'];
            $error = (new BusinessPartnerInfo($this->pdo))->selectionError('customer', $customerId, null, $addressKey !== '' ? $addressKey : null, !$unchanged);
            if ($error !== null) {
                throw new OrderValidationException([$error]);
            }
            $this->billings->setOrderRecipient($orderId, $customerId, $addressKey);
        });
        return $this->orderOverview($orderId, $actor);
    }

    /** E11: Abrechnungsstand eines Bestandsauftrags als geprüft kennzeichnen. @param array<string,mixed> $actor @return array<string,mixed> */
    public function markReviewed(string $orderId, array $actor): array
    {
        $this->requireWrite($actor);
        $this->transaction(function () use ($orderId, $actor): void {
            $order = $this->billings->orderState($orderId) ?? throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
            if ((int) $order['billing_review_required'] !== 1 || !$this->billings->markOrderReviewed($orderId, (string) $actor['id'], Clock::now())) {
                throw new OrderValidationException(['Der Abrechnungsstand dieses Auftrags ist bereits geprüft.']);
            }
        });
        return $this->orderOverview($orderId, $actor);
    }

    // -------------------------------------------------------------------------
    // Hilfsfunktionen
    // -------------------------------------------------------------------------

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function listItem(array $row): array
    {
        $lineTotal = null;
        $lineCount = null;
        if ($row['status'] === 'draft') {
            $lines = $this->billings->lines((string) $row['id']);
            $lineCount = count($lines);
            // Entwurf ohne Positionen: kein Betrag (nicht 0 €), die Oberfläche zeigt „Keine Positionen“.
            if ($lines !== []) {
                $lineTotal = BigDecimal::zero();
                foreach ($lines as $line) {
                    $lineTotal = $lineTotal->plus((string) $line['line_total']);
                }
            }
        }
        $assignment = BillingCalculator::assignment($row, self::sumList($row['unassigned_line_totals'] ?? null), self::sumList($row['allocation_amounts'] ?? null),
            (int) ($row['is_cancelled'] ?? 0) === 1);
        $underrun = $row['status'] === 'booked' && $row['prepared_net_total'] !== null && $row['external_net_total'] !== null
            && BigDecimal::of((string) $row['external_net_total'])->isLessThan((string) $row['prepared_net_total']);
        return [
            'id' => $row['id'],
            'version' => (int) $row['version'],
            'number' => $row['billing_number'],
            'title' => $row['title'],
            'periodFrom' => $row['period_from'], 'periodTo' => $row['period_to'],
            'kind' => $row['kind'], 'kindLabel' => $this->kindLabel($row),
            'status' => $row['status'], 'statusLabel' => self::STATUS_LABELS[$row['status']] ?? $row['status'],
            'origin' => $row['origin'], 'originLabel' => self::ORIGIN_LABELS[$row['origin']] ?? $row['origin'],
            'customerId' => $row['customer_id'], 'customerName' => $row['customer_name'] ?? '', 'customerNumber' => $row['customer_number'] ?? null,
            'orderId' => $row['order_id'], 'orderNumber' => $row['order_number'] ?? null, 'orderTitle' => $row['order_title'] ?? null,
            'objectName' => $row['object_name'] ?? null,
            'externalNumber' => $row['external_number'], 'externalDate' => $row['external_date'], 'externalNetTotal' => $row['external_net_total'],
            'preparedNetTotal' => $row['prepared_net_total'],
            'draftNetTotal' => $lineTotal !== null ? Decimal::money($lineTotal) : null,
            'lineCount' => $lineCount,
            'difference' => BillingCalculator::difference($row['prepared_net_total'], $row['external_net_total']),
            'hasDifference' => $row['status'] === 'booked' && BillingCalculator::differs($row),
            // Eigene Rechnungen (Phase 5.7.3) haben ihr archiviertes Original statt eines hochgeladenen PDFs.
            'hasFile' => (int) ($row['file_count'] ?? 0) > 0 || (int) ($row['own_invoice'] ?? 0) === 1,
            'isOwnInvoice' => (int) ($row['own_invoice'] ?? 0) === 1,
            // Leistungszuordnung (Phase 5.3.1): eine Auswertung für Liste, Karten, Filter, Auftrag und Detail.
            'assignment' => $assignment,
            'unassigned' => in_array($assignment['key'], ['none', 'partial'], true),
            // Einordnung einer Rechnungsdifferenz; ungeklärt = Unterschreitung ohne Einordnung (Bestand).
            'differenceKind' => $row['difference_kind'] ?? null,
            'differenceKindLabel' => isset($row['difference_kind']) ? (BillingCalculator::DIFFERENCE_KINDS[(string) $row['difference_kind']] ?? null) : null,
            'unclassifiedDifference' => $underrun && $row['kind'] !== 'progress' && ($row['difference_kind'] ?? null) === null,
            'recordedAfterClosure' => (int) $row['recorded_after_closure'] === 1,
            // Phase 5.3: Bezug, Aussteller und Korrekturkennzeichen (Liste, Auftrag).
            'relatedId' => $row['related_billing_id'],
            'relatedNumber' => $row['related_number'] ?? null,
            'relatedLabel' => isset($row['related_kind']) ? (self::KIND_LABELS[$row['related_kind']] ?? null) . ' ' . ($row['related_external_number'] ?? $row['related_number']) : null,
            'issuer' => (string) $row['external_issuer'] !== '' ? 'customer' : 'own',
            'isCorrection' => in_array($row['kind'], BillingCalculator::CORRECTION_KINDS, true),
            // Phase 5.8.1: Vorzeichen der Erlöswirkung für die Anzeige (Korrektur mindert, Storno eines Stornos stellt wieder her).
            'negative' => in_array($row['kind'], BillingCalculator::CORRECTION_KINDS, true) && !in_array($row['related_kind'] ?? null, BillingCalculator::CORRECTION_KINDS, true),
            'correctionCount' => (int) ($row['correction_count'] ?? 0),
            'cancellationCount' => (int) ($row['cancellation_count'] ?? 0),
            'followCount' => (int) ($row['follow_count'] ?? 0),
            // Datumsangaben getrennt: externes Rechnungsdatum (nur erfasste Rechnungen), Vorbereitung, Anlage, Änderung.
            'date' => $row['external_date'] ?? \App\Support\Clock::localDate((string) ($row['prepared_at'] ?? $row['created_at'])),
            'preparedAt' => $row['prepared_at'],
            'createdAt' => $row['created_at'],
            'updatedAt' => $row['updated_at'],
        ];
    }

    /**
     * Leistungsnachweise eines Belegs je Rapport: Abrechnungspositionen und nachträgliche Zuordnungen
     * (mit Aufhebung) zusammengefasst; jeder Rapport erscheint genau einmal.
     *
     * @param list<array<string,mixed>> $lines @param list<array<string,mixed>> $allocations @param list<array<string,mixed>> $reports
     * @return list<array<string,mixed>>
     */
    private function evidence(array $lines, array $allocations, array $reports, bool $canReverse): array
    {
        $byReport = [];
        foreach ($reports as $report) {
            $byReport[(string) $report['id']] = $report + ['entries' => [], 'total' => BigDecimal::zero()];
        }
        foreach ($lines as $line) {
            $reportId = (string) ($line['work_report_id'] ?? '');
            if ($line['line_kind'] !== 'work_report_item' || !isset($byReport[$reportId])) {
                continue;
            }
            $byReport[$reportId]['entries'][] = ['source' => 'position', 'sourceLabel' => ($line['effect'] ?? 'billed') === 'not_charged' ? 'Ausgebucht' : 'Abrechnungsposition',
                'description' => $line['description'], 'quantity' => $line['quantity'], 'unit' => $line['unit'], 'unitPrice' => $line['unit_price'], 'amount' => $line['line_total']];
            $byReport[$reportId]['total'] = $byReport[$reportId]['total']->plus((string) $line['line_total']);
        }
        $reversals = [];
        foreach ($allocations as $allocation) {
            if ($allocation['direction'] === 'reverse' && $allocation['reverses_allocation_id'] !== null) {
                $reversals[(string) $allocation['reverses_allocation_id']] = $allocation;
            }
        }
        foreach ($allocations as $allocation) {
            $reportId = (string) $allocation['work_report_id'];
            if ($allocation['direction'] !== 'allocate' || !isset($byReport[$reportId])) {
                continue;
            }
            $reversal = $reversals[(string) $allocation['id']] ?? null;
            $byReport[$reportId]['entries'][] = ['source' => 'allocation', 'sourceLabel' => 'Nachträglich zugeordnet', 'allocationId' => $allocation['id'],
                'description' => $allocation['item_description'], 'quantity' => $allocation['quantity'], 'unit' => $allocation['unit'],
                'unitPrice' => $allocation['unit_price'], 'amount' => $allocation['amount'],
                'userName' => $allocation['user_name'], 'at' => $allocation['created_at'], 'reason' => (string) $allocation['reason'],
                'reversed' => $reversal !== null,
                'reversal' => $reversal === null ? null : ['userName' => $reversal['user_name'], 'at' => $reversal['created_at'], 'reason' => (string) $reversal['reason']],
                'canReverse' => $canReverse && $reversal === null];
            if ($reversal === null) {
                $byReport[$reportId]['total'] = $byReport[$reportId]['total']->plus((string) $allocation['amount']);
            }
        }
        return array_values(array_map(static fn (array $entry): array => ['total' => Decimal::money($entry['total'])] + $entry,
            array_filter($byReport, static fn (array $entry): bool => $entry['entries'] !== [])));
    }

    /**
     * Rechnungsbetrag, zugeordnete Leistung und verbleibende Differenz eines erfassten Belegs (nur Belege,
     * die Leistung abrechnen; Abschläge sind Betragsabrechnungen).
     *
     * @param array<string,mixed> $row @param list<array<string,mixed>> $lines
     * @return array{invoiceNetTotal:string,assignedNetTotal:string,differenceNetTotal:string}|null
     */
    private function assignmentSummary(array $row, array $lines, BigDecimal $allocated): ?array
    {
        if ($row['status'] !== 'booked' || $row['kind'] === 'progress' || !in_array($row['kind'], BillingCalculator::BASE_KINDS, true) || $row['external_net_total'] === null) {
            return null;
        }
        $assigned = $allocated;
        foreach ($lines as $line) {
            if (in_array($line['line_kind'], BillingCalculator::PERFORMANCE_LINES, true) && ($line['effect'] ?? 'billed') === 'billed') {
                $assigned = $assigned->plus((string) $line['line_total']);
            }
        }
        $invoice = BigDecimal::of((string) $row['external_net_total']);
        return ['invoiceNetTotal' => Decimal::money($invoice), 'assignedNetTotal' => Decimal::money($assigned), 'differenceNetTotal' => Decimal::money($invoice->minus($assigned))];
    }

    /** Gibt es zum Auftrag noch bewertete, zuordenbare Rapportleistungen? @return array{available:bool,hint:string} */
    private function allocationAvailability(string $orderId): array
    {
        $reports = $this->reportBilling->reportsForOrder($orderId);
        $states = $this->reportStates($reports);
        foreach ($reports as $report) {
            if ($this->reportSelectable($report, $states[(string) $report['id']])) {
                return ['available' => true, 'hint' => ''];
            }
        }
        // Phase 5.5.4: noch verfügbare Aufmaßbeiträge bzw. Vertragspositionen ohne Aufmaß.
        $order = $this->billings->orderState($orderId);
        if ($this->positions !== null && ($order['order_type'] ?? '') === 'offer') {
            $state = $this->positions->context($orderId, null)['state'];
            foreach ($state->segments() as $segmentId => $segment) {
                if ($segment['pot'] !== null && $segment['reason'] === null && $state->segmentAvailable((string) $segmentId)->isPositive()) {
                    return ['available' => true, 'hint' => ''];
                }
            }
            foreach ($state->pots() as $potKey => $pot) {
                if (($pot['byContract'] ?? false) && $state->potAvailable((string) $potKey)->isPositive()) {
                    return ['available' => true, 'hint' => ''];
                }
            }
        }
        return ['available' => false, 'hint' => 'Keine weiteren zuordenbaren Leistungen. Neue Leistungen werden zuordenbar, sobald ein Aufmaß abgeschlossen bzw. ein Rapport zu diesem Auftrag bewertet ist.'];
    }

    /** Summe einer mit „|“ verketteten Betragsliste (exakt). */
    private static function sumList(mixed $values): string
    {
        $total = BigDecimal::zero();
        foreach (array_filter(explode('|', (string) $values), static fn (string $value): bool => $value !== '') as $value) {
            $total = $total->plus($value);
        }
        return Decimal::money($total);
    }

    /** @param array<string,mixed> $billing @param array<string,mixed> $file @return array<string,mixed> */
    private function fileView(string $billingId, array $file): array
    {
        return [
            'id' => $file['id'], 'kind' => $file['kind'], 'name' => $file['original_name'], 'current' => $file['status'] === 'current',
            'uploadedAt' => $file['created_at'], 'uploadedByName' => $file['uploaded_by_name'] ?? null, 'replacedAt' => $file['replaced_at'],
            'url' => '/api/billings/' . rawurlencode($billingId) . '/files/' . rawurlencode((string) $file['id']),
        ];
    }

    /** Empfängeranzeige: Snapshot, solange vorhanden; im Entwurf der aktuelle Kontaktstand. @param array<string,mixed> $row @return array<string,mixed>|null */
    private function recipientView(array $row): ?array
    {
        if ($row['recipient_snapshot'] !== null) {
            $snapshot = json_decode((string) $row['recipient_snapshot'], true);
            return is_array($snapshot) ? $snapshot + ['historical' => true] : null;
        }
        $customerId = (string) ($row['recipient_customer_id'] ?? $row['customer_id']);
        try {
            return $this->recipientSnapshot($customerId, (string) $row['recipient_address_key'], false) + ['historical' => false];
        } catch (OrderValidationException) {
            return null;
        }
    }

    /**
     * Historischer Empfänger-Snapshot (Name, Nummer, Anschrift). Spätere Kontakt- oder
     * CardDAV-Änderungen verändern bestehende Belege nicht.
     *
     * @return array{customerId:string,number:string,name:string,contactId:string,addressKey:string,addressLines:list<string>,addressPurpose:?string,addressLabel:string,addressStatus:string,capturedAt:string}
     */
    private function recipientSnapshot(string $customerId, string $addressKey, bool $requireActive): array
    {
        $partners = new BusinessPartnerInfo($this->pdo);
        $role = $partners->role('customer', $customerId) ?? throw new OrderValidationException(['Der Rechnungsempfänger wurde nicht gefunden.']);
        if ($requireActive && !$role['active']) {
            throw new OrderValidationException(['Der Rechnungsempfänger ist nicht mehr aktiv. Bitte einen aktiven Empfänger wählen.']);
        }
        $choice = BusinessPartnerInfo::billingAddress($partners->addresses($role['contact_id']), $addressKey);
        $address = $choice['address'];
        return [
            'customerId' => $role['id'], 'number' => $role['number'], 'name' => $role['name'], 'contactId' => $role['contact_id'],
            'addressKey' => (string) ($address['key'] ?? ''), 'addressLines' => $address !== null ? BusinessPartnerInfo::addressLines($address) : [],
            'addressPurpose' => $address['purpose'] ?? null, 'addressLabel' => (string) ($address['label'] ?? ''),
            // selected (ausdrücklich gewählt), suggested (Vorschlag), missing, delivery_only, none.
            'addressStatus' => $choice['status'],
            'capturedAt' => Clock::now(),
        ];
    }

    /** @param array<string,mixed> $order @return array{0:?string,1:string} */
    private function defaultRecipient(array $order): array
    {
        return $order['billing_recipient_customer_id'] !== null
            ? [(string) $order['billing_recipient_customer_id'], (string) $order['billing_recipient_address_key']]
            : [(string) $order['customer_id'], ''];
    }

    /** @param array<string,mixed> $order @return array<string,mixed> */
    private function defaultRecipientRow(array $order): array
    {
        [$customerId, $addressKey] = $this->defaultRecipient($order);
        return ['recipient_customer_id' => $customerId, 'recipient_address_key' => $addressKey];
    }

    /**
     * Empfänger aus der Eingabe; ohne Angabe bleibt der bisherige. Neue Auswahl muss aktiv sein.
     *
     * @param array<string,mixed> $input @param array<string,mixed> $row
     * @return array{0:?string,1:string}
     */
    private function recipientInput(array $input, array $row): array
    {
        $current = $row['recipient_customer_id'] !== null ? (string) $row['recipient_customer_id'] : null;
        if (!array_key_exists('recipientCustomerId', $input)) {
            return [$current, (string) $row['recipient_address_key']];
        }
        $customerId = trim((string) $input['recipientCustomerId']);
        $addressKey = trim((string) ($input['recipientAddressKey'] ?? ''));
        if ($customerId === '') {
            throw new OrderValidationException(['Bitte einen Rechnungsempfänger wählen.']);
        }
        $unchanged = $customerId === $current && $addressKey === (string) $row['recipient_address_key'];
        $error = (new BusinessPartnerInfo($this->pdo))->selectionError('customer', $customerId, null, $addressKey !== '' ? $addressKey : null, !$unchanged && $customerId !== $current);
        if ($error !== null) {
            throw new OrderValidationException([$error]);
        }
        return [$customerId, $addressKey];
    }

    /**
     * Zeilen des Abrechnungseditors (Phase 5.2: Leistung, Pauschale bzw. Abschlagsbetrag).
     *
     * @return list<array<string,mixed>>
     */
    private function editorLines(string $billingId, string $orderId, string $kind, mixed $input, string $now, ?array &$positionInputs = null): array
    {
        $positionInputs = [];
        if (!is_array($input) || !array_is_list($input)) {
            throw new OrderValidationException(['Ungültige Positionen.']);
        }
        if (count($input) > self::MAX_LINES) {
            throw new OrderValidationException(['Eine Abrechnung kann höchstens ' . self::MAX_LINES . ' Positionen enthalten.']);
        }
        $allowed = self::EDITOR_LINES[$kind];
        $lines = [];
        $workItems = [];
        $deductions = [];
        foreach ($input as $index => $row) {
            $position = $index + 1;
            if (!is_array($row)) {
                throw new OrderValidationException(["Position {$position} ist ungültig."]);
            }
            // Vollständig leere Zeilen (z. B. die vorbereitete Eingabezeile) werden ignoriert.
            if (self::blankLine($row)) {
                continue;
            }
            $sort = count($lines) + 1;
            $lineKind = (string) ($row['kind'] ?? $allowed[0]);
            if ($lineKind === 'amount_correction' && ($row['system'] ?? false) === true) {
                // Nachlass/Aufschlag der Quelle: wird aus den Positionszeilen neu berechnet.
                continue;
            }
            if ($lineKind === 'position' && in_array($kind, self::SERVICE_KINDS, true)) {
                // Vertragsposition: Herkunft, Einheit und Preis bleiben; Menge und Beschreibung prüft withPositions().
                $positionInputs[] = ['lineId' => trim((string) ($row['lineId'] ?? '')), 'quantity' => $row['quantity'] ?? '',
                    'description' => $this->text($row['description'] ?? '', 500, "Position {$position}: Beschreibung"), 'position' => $position];
                $lines[] = ['__position' => count($positionInputs) - 1];
                continue;
            }
            if (!in_array($lineKind, $allowed, true)) {
                throw new OrderValidationException(["Position {$position}: Diese Positionsart ist für " . self::KIND_LABELS[$kind] . 'en nicht vorgesehen.']);
            }
            $description = $this->text($row['description'] ?? '', 500, "Position {$position}: Beschreibung");
            if ($lineKind === 'work_report_item') {
                // Rapportleistung: Herkunft bleibt dauerhaft erhalten; Einheit und Preis stammen aus der Leistungsbewertung.
                $itemId = trim((string) ($row['workReportItemId'] ?? ''));
                $item = $itemId !== '' ? $this->reportBilling->item($itemId) : null;
                if ($item === null || (string) $item['report_order_id'] !== $orderId) {
                    throw new OrderValidationException(["Position {$position}: Die Rapportleistung gehört nicht zu diesem Auftrag oder wurde zwischenzeitlich neu bewertet. Bitte neu übernehmen."]);
                }
                $quantity = $this->decimal($row['quantity'] ?? '', Decimal::QUANTITY_SCALE, "Position {$position}: Menge") ?? throw new OrderValidationException(["Position {$position}: Bitte eine Menge angeben."]);
                $workItems[] = ['itemId' => $itemId, 'quantity' => $quantity];
                $total = Decimal::money(WorkReportBillingState::amount(BigDecimal::of($quantity), (string) $item['unit_price']));
                $lines[] = $this->line($billingId, $orderId, $sort, $lineKind, $description !== '' ? $description : (string) $item['description'],
                    (string) BigDecimal::of($quantity)->toScale(Decimal::QUANTITY_SCALE), (string) $item['unit'], (string) $item['unit_price'], $total, $now)
                    + ['work_report_id' => $item['report_id'], 'work_report_billing_item_id' => $itemId];
                continue;
            }
            if ($lineKind === 'progress_deduction') {
                // Abschlagsverrechnung (Phase 5.6): positiver Eingabebetrag, gespeichert als negative Zeile mit Bezug auf den Abschlag.
                $amount = $this->money($row['lineTotal'] ?? '', "Abschlagsverrechnung {$position}: Betrag") ?? '0.00';
                if (BigDecimal::of($amount)->isNegative()) {
                    throw new OrderValidationException(["Abschlagsverrechnung {$position}: Bitte den zu verrechnenden Betrag positiv angeben."]);
                }
                if (BigDecimal::of($amount)->isZero()) {
                    // 0,00 € = in dieser Schlussrechnung nicht verrechnen (keine Nullzeilen).
                    continue;
                }
                $deductions[] = ['relatedLineId' => trim((string) ($row['relatedLineId'] ?? '')), 'amount' => $amount, 'position' => $position];
                $lines[] = $this->line($billingId, $orderId, $sort, $lineKind, '', null, '', null, Decimal::money(BigDecimal::of($amount)->negated()), $now)
                    + ['related_line_id' => trim((string) ($row['relatedLineId'] ?? ''))];
                continue;
            }
            if ($lineKind === 'progress_amount') {
                $amount = $this->money($row['lineTotal'] ?? '', "Position {$position}: Betrag") ?? throw new OrderValidationException(["Position {$position}: Bitte einen Betrag angeben."]);
                if (!BigDecimal::of($amount)->isPositive()) {
                    throw new OrderValidationException(["Position {$position}: Der Abschlagsbetrag muss größer als 0 € sein."]);
                }
                $lines[] = $this->line($billingId, $orderId, $sort, $lineKind, $description !== '' ? $description : 'Abschlag', null, '', null, $amount, $now);
                continue;
            }
            if ($description === '') {
                throw new OrderValidationException(["Position {$position}: Bitte eine Beschreibung angeben."]);
            }
            $quantity = $this->decimal($row['quantity'] ?? '', Decimal::QUANTITY_SCALE, "Position {$position}: Menge")
                ?? ($lineKind === 'flat' ? '1.000' : throw new OrderValidationException(["Position {$position}: Bitte eine Menge angeben."]));
            $unitPrice = $this->money($row['unitPrice'] ?? '', "Position {$position}: Einzelpreis") ?? throw new OrderValidationException(["Position {$position}: Bitte einen Einzelpreis angeben."]);
            $unit = $this->text($row['unit'] ?? ($lineKind === 'flat' ? 'psch' : ''), 20, "Position {$position}: Einheit");
            $total = Decimal::money(BigDecimal::of($quantity)->multipliedBy($unitPrice)->toScale(Decimal::MONEY_SCALE, RoundingMode::HalfUp));
            $lines[] = $this->line($billingId, $orderId, $sort, $lineKind, $description, (string) BigDecimal::of($quantity)->toScale(Decimal::QUANTITY_SCALE), $unit, $unitPrice, $total, $now);
        }
        if ($workItems !== []) {
            // Gleiche Position mehrfach im Entwurf: Mengen zusammen gegen die verfügbare Menge prüfen.
            $this->assertReviewed($this->billings->orderState($orderId) ?? throw new OrderValidationException(['Auftrag wurde nicht gefunden.']));
            $this->requestedItems($workItems, $orderId, false);
        }
        if ($deductions !== []) {
            // Verrechnung gegen den noch verrechenbaren Betrag prüfen; Bezeichnung mit Belegnummer und Datum des Abschlags.
            $labels = $this->assertDeductions($orderId, $billingId, $deductions);
            foreach ($lines as $index => $line) {
                if (($line['line_kind'] ?? null) === 'progress_deduction') {
                    $lines[$index]['description'] = $labels[$line['related_line_id']];
                }
            }
        }
        return $lines;
    }

    /**
     * Positionszeilen eines Entwurfs (Phase 5.5.2) zusammensetzen: übernommene Zeilen mit geänderter
     * Menge bzw. Beschreibung (Anteile werden angepasst, Verfügbarkeit geprüft), neu übernommene
     * Leistungen ($added, Arbeitsform) sowie die Nachlasszeilen je Quelle. Platzhalter aus editorLines()
     * werden in Eingabereihenfolge ersetzt, neue Positionen und Nachlässe folgen am Ende.
     *
     * @param array<string,mixed> $order
     * @param list<array<string,mixed>> $lines Zeilen mit Platzhaltern ['__position' => n]
     * @param list<array<string,mixed>> $inputs Positionsangaben aus dem Editor
     * @param list<array<string,mixed>> $current bisher gespeicherte Zeilen des Entwurfs
     * @param list<array<string,mixed>>|null $added vollständige Arbeitsform nach einer Übernahme (ersetzt $inputs)
     * @param array<string,mixed> $actor
     * @return array{lines:list<array<string,mixed>>,shares:list<array<string,mixed>>,working:list<array<string,mixed>>}
     */
    private function withPositions(string $billingId, array $order, array $lines, array $inputs, array $current, ?array $added, array $actor, string $now): array
    {
        $hasPositions = $added !== null || $inputs !== [];
        if (!$hasPositions) {
            return ['lines' => array_values(array_filter($lines, static fn (array $line): bool => !isset($line['__position']))), 'shares' => [], 'working' => []];
        }
        if ($this->positions === null) {
            throw new OrderValidationException(['Die Abrechnung aus Aufmaßen ist nicht verfügbar.']);
        }
        $context = $this->positions->context((string) $order['id'], $actor);
        if ($added !== null) {
            $working = $added;
        } else {
            $stored = [];
            foreach ($this->positions->workingLines($current, $this->positionRepository->sharesForBilling($billingId)) as $line) {
                $stored[$line['lineId']] = $line;
            }
            $working = [];
            $seen = [];
            foreach ($inputs as $input) {
                $line = $stored[$input['lineId']] ?? null;
                if ($line === null || isset($seen[$input['lineId']])) {
                    throw new OrderValidationException(["Position {$input['position']}: Vertragspositionen werden über „Aufmaßleistungen übernehmen“ hinzugefügt. Bitte die Seite neu laden."]);
                }
                $seen[$input['lineId']] = true;
                $quantity = $this->decimal($input['quantity'], Decimal::QUANTITY_SCALE, "Position {$input['position']}: Menge")
                    ?? throw new OrderValidationException(["Position {$input['position']}: Bitte eine Menge angeben."]);
                if (!BigDecimal::of($quantity)->isPositive()) {
                    throw new OrderValidationException(["Position {$input['position']}: Die Menge muss größer als 0 sein. Zum Entfernen die Zeile löschen."]);
                }
                $line['description'] = $input['description'] !== '' ? $input['description'] : $line['description'];
                $line['position'] = $input['position'];
                $working[] = $line;
            }
            foreach ($working as $index => $line) {
                $quantity = BigDecimal::of($this->decimal($inputs[$index]['quantity'], Decimal::QUANTITY_SCALE, 'Menge') ?? '0');
                if (!$quantity->isEqualTo($line['quantity'])) {
                    $others = array_values(array_filter($working, static fn (array $other, int $otherIndex): bool => $otherIndex !== $index, ARRAY_FILTER_USE_BOTH));
                    $working[$index] = $this->positions->resize($context, $line, $quantity, $others);
                }
            }
        }
        ['lines' => $rows, 'shares' => $shares] = $this->positions->rows($context, $working, $billingId, (string) $order['id'], 0, $now);
        $positionRows = array_slice($rows, 0, count($working));
        $discountRows = array_slice($rows, count($working));
        $result = [];
        $used = [];
        foreach ($lines as $line) {
            if (isset($line['__position'])) {
                if ($added === null) {
                    $result[] = $positionRows[$line['__position']];
                    $used[$line['__position']] = true;
                }
                continue;
            }
            $result[] = $line;
        }
        foreach ($positionRows as $index => $row) {
            if (!isset($used[$index])) {
                $result[] = $row;
            }
        }
        foreach ([...$result, ...$discountRows] as $index => $row) {
            $final[] = ['sort_order' => $index + 1] + $row;
        }
        return ['lines' => array_map(static fn (array $row): array => array_replace($row, ['sort_order' => $row['sort_order']]), $final ?? []), 'shares' => $shares, 'working' => $working];
    }

    /** @param array<string,mixed> $row */
    private static function blankLine(array $row): bool
    {
        foreach (['description', 'quantity', 'unitPrice', 'lineTotal'] as $key) {
            if (is_scalar($row[$key] ?? null) && trim((string) $row[$key]) !== '') {
                return false;
            }
        }
        return true;
    }

    /** @return array<string,mixed> */
    private function line(string $billingId, string $orderId, int $sort, string $kind, string $description, ?string $quantity, string $unit, ?string $unitPrice, string $total, string $now): array
    {
        return ['id' => Uuid::v4(), 'billing_id' => $billingId, 'sort_order' => $sort, 'order_id' => $orderId, 'line_kind' => $kind,
            'description' => $description, 'quantity' => $quantity, 'unit' => $unit, 'unit_price' => $unitPrice, 'line_total' => $total,
            'effect' => 'billed', 'created_at' => $now];
    }

    /**
     * Externe Belegangaben (anbieterunabhängig).
     *
     * @param array<string,mixed> $input
     * @return array{external_number:string,external_number_key:string,external_date:string,external_net_total:string,external_gross_total:?string,external_reference:string,external_kind_label:string,external_system:string,external_issuer:string}
     */
    private function externalInput(array $input): array
    {
        $number = $this->text($input['externalNumber'] ?? '', 100, 'Rechnungsnummer');
        if ($number === '') {
            throw new OrderValidationException(['Bitte die Rechnungsnummer (externe Belegnummer) angeben.']);
        }
        $date = $this->date($input['externalDate'] ?? '', 'Belegdatum') ?? throw new OrderValidationException(['Bitte das Belegdatum angeben.']);
        $net = $this->money($input['externalNetTotal'] ?? '', 'Nettobetrag') ?? throw new OrderValidationException(['Bitte den tatsächlichen Nettobetrag angeben. Ohne bekannten Betrag kann der Beleg nicht erfasst werden.']);
        if (BigDecimal::of($net)->isNegative()) {
            throw new OrderValidationException(['Rechnungsbeträge werden positiv erfasst.']);
        }
        $gross = $this->money($input['externalGrossTotal'] ?? '', 'Bruttobetrag');
        if ($gross !== null && BigDecimal::of($gross)->isLessThan($net)) {
            throw new OrderValidationException(['Der Bruttobetrag darf nicht kleiner als der Nettobetrag sein.']);
        }
        return [
            'external_number' => $number, 'external_number_key' => self::numberKey($number), 'external_date' => $date,
            'external_net_total' => $net, 'external_gross_total' => $gross,
            'external_reference' => $this->text($input['externalReference'] ?? '', 200, 'Externe Referenz'),
            'external_kind_label' => $this->text($input['externalKindLabel'] ?? '', 100, 'Belegart laut Buchhaltung'),
            'external_system' => $this->text($input['externalSystem'] ?? '', 100, 'Buchhaltungssoftware'),
            'external_issuer' => '',
        ] + $this->cumulativeInput($input, $net);
    }

    /**
     * Kumulierte Fremdrechnung (D11): Die Buchhaltung weist den Gesamtleistungsstand und die bereits
     * berücksichtigten Rechnungen aus; erfasst wird als Rechnungsbetrag ausschließlich der neu berechnete
     * Betrag. Gesamtstand − bereits berücksichtigt muss exakt dem Nettobetrag entsprechen.
     *
     * @param array<string,mixed> $input
     * @return array{cumulative_net_total:?string,cumulative_previous_net_total:?string}
     */
    private function cumulativeInput(array $input, string $net): array
    {
        if (!self::flag($input['cumulative'] ?? false)) {
            return ['cumulative_net_total' => null, 'cumulative_previous_net_total' => null];
        }
        $total = $this->money($input['cumulativeNetTotal'] ?? '', 'Kumulierter Leistungsstand')
            ?? throw new OrderValidationException(['Bitte den kumulierten Leistungsstand der Rechnung angeben.']);
        $previous = $this->money($input['cumulativePreviousNetTotal'] ?? '', 'Bereits berücksichtigt')
            ?? throw new OrderValidationException(['Bitte den Betrag der bereits berücksichtigten Rechnungen angeben.']);
        if (BigDecimal::of($previous)->isNegative() || BigDecimal::of($total)->isLessThan($previous)) {
            throw new OrderValidationException(['Der kumulierte Leistungsstand darf nicht kleiner als die bereits berücksichtigten Rechnungen sein.']);
        }
        $expected = BigDecimal::of($total)->minus($previous);
        if (!$expected->isEqualTo($net)) {
            throw new OrderValidationException(['Kumulierter Leistungsstand ' . self::euro($total) . ' abzüglich bereits berücksichtigter ' . self::euro($previous)
                . ' ergibt ' . self::euro(Decimal::money($expected)) . '. Als Nettobetrag ist nur dieser neu berechnete Betrag zu erfassen (erfasst: ' . self::euro($net) . ').']);
        }
        return ['cumulative_net_total' => $total, 'cumulative_previous_net_total' => $previous];
    }

    /**
     * Schlüssel des harten Doppelschutzes: Rechnungsnummer ohne Unterscheidung von Groß- und
     * Kleinschreibung (ASCII, wie SQLite upper()). Trennzeichen bleiben bedeutsam: „RE-2026-1“ und
     * „RE-20261“ sind verschiedene Rechnungen (Phase 5.2.1, keine falsch positiven Sperren).
     */
    public static function numberKey(string $number): string
    {
        return strtoupper(trim($number));
    }

    /** Vergleichswert für den Hinweis auf ähnliche Nummern (ohne Leer-, Binde- und Trennzeichen). */
    public static function compactNumberKey(string $number): string
    {
        return str_replace([' ', '-', '_', '.', '/'], '', strtoupper(trim($number)));
    }

    /**
     * Doppelschutz: dieselbe Belegnummer desselben Ausstellers (eigener Betrieb: external_issuer leer;
     * Gutschriften des Auftraggebers: „customer:<Kundenrolle>“) nie zweimal, unabhängig von der
     * Buchhaltungssoftware (Phase 5.3) – harte Sperre. Gleiche Nummern verschiedener Aussteller sind zulässig. Hinweise mit Bestätigung: ähnliche Nummer (ohne
     * Trennzeichen gleich, auch aus anderer Software) sowie gleicher Betrag und gleiches Datum am Auftrag.
     *
     * @param array<string,mixed> $external
     * @return list<array{key:string,message:string}>
     */
    private function externalWarnings(array $external, ?string $excludeId, string $orderId): array
    {
        $existing = $this->billings->bookedWithExternalNumber((string) $external['external_issuer'], (string) $external['external_number_key'], $excludeId);
        if ($existing !== null) {
            throw new OrderValidationException(['Die Belegnummer „' . $external['external_number'] . '“ ist ' . ((string) $external['external_issuer'] !== '' ? 'von diesem Auftraggeber ' : '') . 'bereits erfasst (' . $existing['billing_number']
                . ($existing['order_number'] !== null ? ', Auftrag ' . $existing['order_number'] : '') . '). Ein Beleg kann nur einmal erfasst werden – auch wenn er aus einer anderen Buchhaltungssoftware stammt.']);
        }
        $warnings = [];
        $similar = $this->billings->bookedWithSimilarNumber(self::compactNumberKey((string) $external['external_number']), $excludeId);
        if ($similar !== []) {
            $names = array_map(static fn (array $row): string => '„' . $row['external_number'] . '“ (' . $row['billing_number']
                . ($row['order_number'] !== null ? ', Auftrag ' . $row['order_number'] : '') . ')', $similar);
            $warnings[] = ['key' => 'similar_number', 'message' => 'Eine ähnliche Rechnungsnummer ist bereits erfasst: ' . implode(', ', $names) . '. Handelt es sich wirklich um eine andere Rechnung?'];
        }
        if ($this->billings->similarBooked($orderId, (string) $external['external_date'], (string) $external['external_net_total'], $excludeId) !== []) {
            $warnings[] = ['key' => 'similar', 'message' => 'Zu diesem Auftrag ist bereits eine Rechnung mit gleichem Rechnungsdatum und gleichem Nettobetrag erfasst. Handelt es sich wirklich um eine weitere Rechnung?'];
        }
        return $warnings;
    }

    /** Hinweise ohne Sperre: ohne ausdrückliche Bestätigung wird nichts gespeichert. @param list<array{key:string,message:string}> $warnings */
    private function confirmWarnings(array $warnings, bool $confirmed): void
    {
        if ($warnings !== [] && !$confirmed) {
            throw new BillingConfirmationException($warnings);
        }
    }

    /**
     * Bewertete Rapporte des Auftrags als gesonderte Information: nur gültige (nicht ersetzte)
     * Fassungen, nur mit dem Recht zur Rapportbewertung. Kein offener oder abrechenbarer Betrag.
     *
     * @param array<string,mixed> $actor
     * @return array<string,mixed>|null
     */
    private function workReportEvaluation(string $orderId, array $actor): ?array
    {
        if (!RolePermissions::allows((string) ($actor['role'] ?? ''), 'workreports.process')) {
            return null;
        }
        $data = $this->billings->workReportEvaluation($orderId);
        $total = BigDecimal::zero();
        foreach ($data['evaluatedNetTotals'] as $value) {
            $total = $total->plus($value);
        }
        return [
            'evaluatedCount' => $data['evaluated'],
            'evaluatedNetTotal' => $data['evaluated'] > 0 ? Decimal::money($total) : null,
            'pendingCount' => $data['pending'],
            'firstWorkDate' => $data['firstWorkDate'], 'lastWorkDate' => $data['lastWorkDate'],
        ];
    }

    /**
     * Differenz zwischen vorbereitetem und erfasstem Betrag [E5], Phase 5.3.1: Eine Unterschreitung muss
     * fachlich eingeordnet werden (Rundung nur innerhalb der Rundungstoleranz, Preisnachlass, Kulanz,
     * Teilabrechnung mit offenem Rest, Sonstiges mit Begründung). Eine Überschreitung braucht weiterhin
     * eine Begründung (bzw. die Einordnung als Rundung). Abschläge sind Betragsabrechnungen: Begründung
     * genügt, eine Einordnung entfällt.
     *
     * @return array{difference_kind:?string,difference_reason:string}
     */
    private function differenceFields(string $billingKind, string $prepared, string $external, mixed $kindInput, mixed $reasonInput): array
    {
        $reason = $this->text($reasonInput, 500, 'Begründung der Differenz');
        $kind = is_string($kindInput) && $kindInput !== '' ? $kindInput : null;
        $difference = BigDecimal::of($external)->minus($prepared);
        if ($difference->isZero()) {
            return ['difference_kind' => null, 'difference_reason' => ''];
        }
        $small = $difference->abs()->isLessThanOrEqualTo(self::ROUNDING_TOLERANCE);
        if ($kind !== null && !isset(BillingCalculator::DIFFERENCE_KINDS[$kind])) {
            throw new OrderValidationException(['Bitte die Art der Differenz wählen.']);
        }
        if ($kind === 'rounding' && !$small) {
            throw new OrderValidationException(['Eine Rundungsdifferenz ist nur bis ' . self::euro(BigDecimal::of(self::ROUNDING_TOLERANCE)) . ' möglich. Bitte die Differenz anders einordnen.']);
        }
        if ($billingKind === 'progress' || $difference->isPositive()) {
            // Überschreitung bzw. Abschlag: nur Rundung oder Sonstiges; Begründung wie bisher Pflicht.
            if ($kind !== null && !in_array($kind, ['rounding', 'other'], true)) {
                throw new OrderValidationException(['Diese Einordnung gilt nur für einen geringeren Rechnungsbetrag.']);
            }
            if ($reason === '' && $kind !== 'rounding') {
                throw new OrderValidationException([$small
                    ? 'Der Rechnungsbetrag weicht geringfügig vom vorbereiteten Betrag ab. Bitte die Differenz begründen (z. B. „Rundungsdifferenz“).'
                    : 'Der Rechnungsbetrag weicht vom vorbereiteten Betrag ab. Bitte die Differenz begründen.']);
            }
            return ['difference_kind' => $kind, 'difference_reason' => $reason !== '' ? $reason : BillingCalculator::DIFFERENCE_KINDS[(string) $kind]];
        }
        if ($kind === null) {
            throw new OrderValidationException(['Der Rechnungsbetrag ist geringer als der vorbereitete Betrag. Bitte die Differenz einordnen: '
                . ($small ? 'Rundungsdifferenz, ' : '') . 'Preisnachlass, Kulanz, Teilabrechnung (Rest bleibt offen) oder Sonstiges.']);
        }
        if ($kind === 'other' && $reason === '') {
            throw new OrderValidationException(['Bitte die sonstige Differenz begründen.']);
        }
        return ['difference_kind' => $kind, 'difference_reason' => $reason !== '' ? $reason : BillingCalculator::DIFFERENCE_KINDS[$kind]];
    }

    /**
     * Differenz eines erfassten Belegs nachträglich einordnen (Phase 5.3.1), z. B. eine ungeklärte
     * Bestandsdifferenz. Betrag und Belegdaten bleiben unverändert; Begründung Pflicht, Vorher/Nachher
     * im Verlauf.
     *
     * @param array<string,mixed> $input version, differenceKind, differenceReason, reason
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function classifyDifference(string $id, array $input, array $actor): array
    {
        $this->requireWrite($actor);
        $note = $this->text($input['reason'] ?? '', 500, 'Begründung');
        if ($note === '') {
            throw new OrderValidationException(['Bitte begründen, warum die Differenz so eingeordnet wird.']);
        }
        $now = Clock::now();
        $this->transaction(function () use ($id, $input, $note, $actor, $now): void {
            $row = $this->billings->find($id) ?? throw new OrderValidationException(['Abrechnung wurde nicht gefunden.']);
            if ($row['status'] !== 'booked' || $row['prepared_net_total'] === null || !BillingCalculator::differs($row)) {
                throw new OrderValidationException(['Für diesen Beleg gibt es keine Differenz zum vorbereiteten Betrag.']);
            }
            $after = $this->differenceFields((string) $row['kind'], (string) $row['prepared_net_total'], (string) $row['external_net_total'],
                $input['differenceKind'] ?? null, $input['differenceReason'] ?? '');
            $before = ['difference_kind' => $row['difference_kind'], 'difference_reason' => (string) $row['difference_reason']];
            if ($before['difference_kind'] === $after['difference_kind'] && $before['difference_reason'] === $after['difference_reason']) {
                throw new OrderValidationException(['Es wurde nichts geändert.']);
            }
            if (!$this->billings->update($id, $this->version($input), $after + ['updated_at' => $now])) {
                throw new BillingConflictException();
            }
            $this->billings->addEvent($id, 'reference_corrected', (string) $actor['id'], $now, $note, self::referenceValues($before), self::referenceValues($after));
        });
        return $this->detail($id, $actor);
    }

    /**
     * Warnungen ohne Sperre (8.6): Abschläge bzw. Rechnungen über dem aktuellen Auftragswert.
     *
     * @param array<string,mixed> $order
     */
    private function confirmContractLimits(array $order, string $kind, BigDecimal $total, bool $confirmed, array $warnings = []): void
    {
        if ($confirmed) {
            return;
        }
        $state = $this->billings->orderState((string) $order['id']) ?? $order;
        $summary = $this->summary($state);
        if ($summary['currentContractNetTotal'] === null) {
            $this->confirmWarnings($warnings, false);
            return;
        }
        $current = BigDecimal::of($summary['currentContractNetTotal']);
        if ($kind === 'progress' && BigDecimal::of($summary['progressNetTotal'])->plus($total)->isGreaterThan($current)) {
            $warnings[] = ['key' => 'progress', 'message' => 'Die Abschläge übersteigen mit dieser Abrechnung den aktuellen Auftragswert.'];
        }
        if (BigDecimal::of($summary['invoicedNetTotal'])->plus($summary['preparedNetTotal'])->plus($total)->isGreaterThan($current)) {
            $warnings[] = ['key' => 'contract', 'message' => 'Bisher berechnet, vorbereitet und diese Abrechnung übersteigen zusammen den aktuellen Auftragswert (z. B. Mehrleistungen ohne Nachtrag).'];
        }
        if ($warnings !== []) {
            throw new BillingConfirmationException($warnings);
        }
    }

    /** @param array<string,mixed> $row @param array<string,mixed> $file @param array<string,mixed> $actor */
    private function storeFile(array $row, array $file, string $reason, array $actor, string $now): void
    {
        $current = $this->billings->currentFile((string) $row['id'], 'external_invoice');
        if ($current !== null) {
            if ($reason === '') {
                throw new OrderValidationException(['Es ist bereits ein Rechnungs-PDF hinterlegt. Bitte begründen, warum es ersetzt wird.']);
            }
            $this->billings->replaceFile((string) $current['id'], (string) $actor['id'], $now);
        }
        $this->billings->addFile($file);
        $this->billings->addEvent((string) $row['id'], $current !== null ? 'file_replaced' : 'file_added', (string) $actor['id'], $now, $current !== null ? $reason : '');
    }

    /**
     * Prüft und speichert eine hochgeladene Datei (Typ am Inhalt erkannt). Der Datensatz wird erst in
     * der Transaktion angelegt; scheitert sie, wird die Datei wieder entfernt.
     *
     * @param array{path:string,name:string} $upload
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    private function acceptFile(string $billingId, array $upload, array $actor): array
    {
        $size = is_file($upload['path']) ? (int) filesize($upload['path']) : 0;
        if ($size <= 0) {
            throw new OrderValidationException(['Die Datei ist leer oder fehlt.']);
        }
        if ($size > self::MAX_BYTES) {
            throw new OrderValidationException(['Dateien dürfen höchstens 15 MB groß sein.']);
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($upload['path']);
        $extension = self::FILE_TYPES[$mime] ?? throw new OrderValidationException(['Bitte die Rechnung als PDF (oder Bild: JPG, PNG, WebP) hochladen.']);
        $fileId = Uuid::v4();
        $sha256 = (string) hash_file('sha256', $upload['path']);
        $path = $this->store->store($upload['path'], self::FOLDER . '/' . $billingId, $fileId, $extension);
        $base = trim((string) preg_replace('/[^\p{L}\p{N}._ -]+/u', '_', pathinfo($upload['name'], PATHINFO_FILENAME)));
        return [
            'id' => $fileId, 'billing_id' => $billingId, 'kind' => 'external_invoice', 'status' => 'current',
            'original_name' => mb_substr($base !== '' ? $base : 'Rechnung', 0, 120) . '.' . $extension, 'mime_type' => $mime, 'size_bytes' => $size,
            'sha256' => $sha256, 'storage_path' => $path, 'uploaded_by_user_id' => (string) $actor['id'], 'created_at' => Clock::now(),
        ];
    }

    /** @param array<string,mixed>|null $file */
    private function discardStoredFile(?array $file): void
    {
        if ($file !== null) {
            try {
                $this->store->delete((string) $file['storage_path']);
            } catch (Throwable) {
                // Verwaiste Datei ohne Datensatz ist unkritisch (nicht erreichbar).
            }
        }
    }

    /** Werte der Berichtigung ohne technische Hilfsspalten. @param array<string,mixed> $values @return array<string,mixed> */
    private static function referenceValues(array $values): array
    {
        $labels = ['external_number' => 'Rechnungsnummer', 'external_date' => 'Belegdatum', 'external_net_total' => 'Nettobetrag',
            'external_gross_total' => 'Bruttobetrag', 'external_reference' => 'Externe Referenz', 'external_kind_label' => 'Belegart laut Buchhaltung',
            'external_system' => 'Buchhaltungssoftware', 'cumulative_net_total' => 'Kumulierter Leistungsstand',
            'cumulative_previous_net_total' => 'Bereits berücksichtigt', 'difference_kind' => 'Einordnung der Differenz', 'difference_reason' => 'Begründung der Differenz',
            'assignment' => 'Leistungszuordnung'];
        $result = [];
        foreach ($labels as $key => $label) {
            if (array_key_exists($key, $values)) {
                $result[$label] = $key === 'difference_kind'
                    ? ($values[$key] !== null ? BillingCalculator::DIFFERENCE_KINDS[(string) $values[$key]] ?? (string) $values[$key] : 'Nicht eingeordnet')
                    : $values[$key];
            }
        }
        return $result;
    }

    /** @param array<string,mixed> $order @return array{original:?string,addenda:list<string>} */
    public static function contract(array $order): array
    {
        return [
            'original' => $order['original_net_total'] !== null ? (string) $order['original_net_total'] : null,
            'addenda' => array_values(array_filter(explode('|', (string) ($order['addenda_net_totals'] ?? '')), static fn (string $value): bool => $value !== '')),
        ];
    }

    /** @param array<string,mixed> $order @return array{reviewRequired:bool,reviewed:bool,closureKind:?string} */
    public static function orderState(array $order): array
    {
        return [
            'reviewRequired' => (int) ($order['billing_review_required'] ?? 0) === 1,
            'reviewed' => ($order['billing_reviewed_at'] ?? null) !== null,
            'closureKind' => $order['billing_closure_kind'] ?? null,
        ];
    }

    /** @return array<string,mixed> */
    private function draft(string $id): array
    {
        $row = $this->billings->find($id) ?? throw new OrderValidationException(['Abrechnung wurde nicht gefunden.']);
        if ($row['status'] !== 'draft') {
            throw new OrderValidationException(['Die Abrechnung ist bereits vorbereitet und kann nicht mehr bearbeitet werden.']);
        }
        return $row;
    }

    /** Auftrag für neue Abrechnungen: vorhanden und kaufmännisch offen (Sperrmatrix 6.4). @return array<string,mixed> */
    private function openOrder(string $orderId): array
    {
        $order = $this->billings->orderState(trim($orderId)) ?? throw new OrderValidationException(['Bitte einen Auftrag wählen.']);
        if ($order['billing_closed_at'] !== null) {
            throw new OrderValidationException(['Der Auftrag ist kaufmännisch abgeschlossen. Neue Abrechnungen sind nicht möglich; bestehende Rechnungen können weiterhin nacherfasst werden.']);
        }
        return $order;
    }

    private function kind(mixed $value, bool $record = false): string
    {
        $kind = (string) $value;
        if (!in_array($kind, $record ? self::RECORD_KINDS : self::KINDS, true)) {
            throw new OrderValidationException([$record
                ? 'Bitte eine gültige Belegart wählen (Rechnung, Teilrechnung, Abschlagsrechnung, Gutschrift des Auftraggebers oder Ersatzrechnung).'
                : 'Bitte eine gültige Belegart wählen (Rechnung, Teilrechnung, Abschlags- oder Schlussrechnung).']);
        }
        return $kind;
    }

    /** @param array<string,mixed> $input @return array{0:?string,1:?string} */
    private function period(array $input): array
    {
        $from = $this->date($input['periodFrom'] ?? '', 'Leistungszeitraum von');
        $to = $this->date($input['periodTo'] ?? '', 'Leistungszeitraum bis');
        if ($from !== null && $to !== null && $to < $from) {
            throw new OrderValidationException(['Das Ende des Leistungszeitraums liegt vor dem Beginn.']);
        }
        return [$from, $to];
    }

    private function text(mixed $value, int $max, string $label): string
    {
        $text = trim((string) $value);
        if (mb_strlen($text) > $max) {
            throw new OrderValidationException(["{$label} darf höchstens {$max} Zeichen lang sein."]);
        }
        return $text;
    }

    private function date(mixed $value, string $label): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new OrderValidationException(["{$label} ist kein gültiges Datum."]);
        }
        return $value;
    }

    private function money(mixed $value, string $label): ?string
    {
        $parsed = $this->decimal($value, Decimal::MONEY_SCALE, $label);
        return $parsed === null ? null : Decimal::money(BigDecimal::of($parsed));
    }

    private function decimal(mixed $value, int $scale, string $label): ?string
    {
        $text = str_replace(',', '.', trim((string) $value));
        if ($text === '') {
            return null;
        }
        try {
            return (string) Decimal::parse($text, $scale, $label);
        } catch (InvalidArgumentException) {
            throw new OrderValidationException(["{$label}: bitte eine gültige Zahl mit höchstens {$scale} Nachkommastellen angeben."]);
        }
    }

    /** @param array<string,mixed> $input */
    private function version(array $input): int
    {
        return (int) ($input['version'] ?? 0);
    }

    /**
     * @param callable():void $operation
     * @param bool $rollback Probelauf: vollständig ausführen und prüfen, danach nichts speichern.
     */
    private function transaction(callable $operation, bool $rollback = false): void
    {
        if (!$rollback && $this->pdo->inTransaction()) {
            // Teil einer umfassenderen Übernahme (fromSelection): Fehler beenden die äußere Transaktion.
            $operation();
            return;
        }
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $operation();
            if ($rollback) {
                $this->pdo->rollBack();
                $this->finalization?->settle(false);
                return;
            }
            $this->pdo->commit();
            $this->finalization?->settle(true);
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            // Im Rollback abgelegte Originale (PDF-001) entfernen.
            $this->finalization?->settle(false);
            throw $exception;
        }
    }

    /** @param array<string,mixed> $row */
    private function assertNotOwn(array $row): void
    {
        if ($this->billings->ownInvoice((string) $row['id']) !== null) {
            throw new OrderValidationException(['Diese Rechnung wurde in Calight erstellt und ist unveränderlich. Fehlerhafte Angaben bitte über „Rechnungskorrektur“ (Storno und neue Rechnung) berichtigen.']);
        }
    }

    /** @param array<string,mixed> $actor */
    private function canRead(array $actor): bool
    {
        $role = (string) ($actor['role'] ?? '');
        return RolePermissions::allows($role, 'billing.read') && RolePermissions::allows($role, 'commercial.read');
    }

    /** @param array<string,mixed> $actor */
    private function canWrite(array $actor): bool
    {
        $role = (string) ($actor['role'] ?? '');
        return RolePermissions::allows($role, 'billing.write') && RolePermissions::allows($role, 'commercial.read');
    }

    /** @param array<string,mixed> $actor */
    private function requireRead(array $actor): void
    {
        if (!$this->canRead($actor)) {
            throw new AccessDeniedException('billing.read');
        }
    }

    /**
     * Schreiben: Recht und aktives Modul (auch bei direktem Dienstaufruf). Das Abschließen bereits
     * vorbereiteter Abrechnungen (Rechnung erfassen, verwerfen) bleibt bei deaktiviertem Modul möglich,
     * damit der kaufmännische Abschluss des Auftrags nicht dauerhaft blockiert ist.
     *
     * @param array<string,mixed> $actor
     */
    private function requireWrite(array $actor, bool $completesPrepared = false): void
    {
        if (!$this->canWrite($actor)) {
            throw new AccessDeniedException('billing.write');
        }
        if (!$completesPrepared && !$this->modules->isEnabled('billing')) {
            throw new OrderValidationException([ModuleService::disabledMessage('billing')]);
        }
    }
}
