<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Billing\BillingCalculator;
use App\Domain\Billing\BillingConfirmationException;
use App\Domain\Billing\BillingConflictException;
use App\Domain\Calculation\Decimal;
use App\Domain\Order\OrderValidationException;
use App\Http\AccessDeniedException;
use App\Infrastructure\Persistence\AttachmentStore;
use App\Infrastructure\Persistence\BillingRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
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
    /** In Phase 5.2 anlegbare Belegarten. */
    public const KINDS = ['invoice', 'partial', 'progress'];
    public const STATUS_LABELS = ['draft' => 'Entwurf', 'prepared' => 'Vorbereitet', 'booked' => 'Rechnung erfasst', 'discarded' => 'Verworfen'];
    public const ORIGIN_LABELS = ['prepared' => 'In Calight vorbereitet', 'recorded' => 'Nacherfasst', 'legacy' => 'Altbestand'];
    public const LINE_LABELS = [
        'manual' => 'Leistung', 'flat' => 'Pauschale', 'progress_amount' => 'Abschlagsbetrag', 'unassigned_amount' => 'Betrag ohne Leistungszuordnung',
        'position' => 'Vertragsposition', 'work_report_item' => 'Rapportleistung', 'progress_deduction' => 'Verrechneter Abschlag',
        'release' => 'Freigabe', 'amount_correction' => 'Betragskorrektur',
    ];
    public const EVENT_LABELS = [
        'created' => 'Angelegt', 'updated' => 'Entwurf geändert', 'prepared' => 'Vorbereitet', 'discarded' => 'Verworfen', 'booked' => 'Rechnung erfasst',
        'recorded' => 'Bestehende Rechnung nacherfasst', 'reference_corrected' => 'Referenzdaten berichtigt', 'file_added' => 'Rechnungs-PDF hinterlegt',
        'file_replaced' => 'Rechnungs-PDF ersetzt',
    ];
    /** Zulässige Zeilenarten je Belegart im Abrechnungseditor (Phase 5.2). */
    private const EDITOR_LINES = ['invoice' => ['manual', 'flat'], 'partial' => ['manual', 'flat'], 'progress' => ['progress_amount']];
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
    ) {
    }

    // -------------------------------------------------------------------------
    // Lesen
    // -------------------------------------------------------------------------

    /** @param array<string,mixed> $parameters @param array<string,mixed> $actor @return array<string,mixed> */
    public function page(array $parameters, array $actor): array
    {
        $this->requireRead($actor);
        $page = $this->billings->page(ListQuery::fromArray($parameters, BillingRepository::LIST_SORTS, 'updated', BillingRepository::LIST_FILTERS));
        $page['items'] = array_map($this->listItem(...), $page['items']);
        return $page;
    }

    /** @param array<string,mixed> $actor @return array<string,mixed> */
    public function referenceData(array $actor): array
    {
        $this->requireRead($actor);
        return [
            'kinds' => array_intersect_key(self::KIND_LABELS, array_flip(self::KINDS)),
            'statuses' => self::STATUS_LABELS,
            'moduleEnabled' => $this->modules->isEnabled('billing'),
            'canWrite' => $this->canWrite($actor),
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
        return $item + [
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
            'differenceReason' => (string) $row['difference_reason'],
            'discardReason' => (string) $row['discard_reason'],
            'preparedAt' => $row['prepared_at'], 'bookedAt' => $row['booked_at'], 'discardedAt' => $row['discarded_at'], 'createdAt' => $row['created_at'],
            'lines' => array_map(static fn (array $line): array => [
                'id' => $line['id'], 'kind' => $line['line_kind'], 'kindLabel' => self::LINE_LABELS[$line['line_kind']] ?? $line['line_kind'],
                'description' => $line['description'], 'quantity' => $line['quantity'], 'unit' => $line['unit'], 'unitPrice' => $line['unit_price'],
                'lineTotal' => $line['line_total'],
            ], $lines),
            'lineKinds' => array_intersect_key(self::LINE_LABELS, array_flip(self::EDITOR_LINES[$row['kind']] ?? [])),
            'events' => array_map(static fn (array $event): array => [
                'action' => $event['action'], 'label' => self::EVENT_LABELS[$event['action']] ?? $event['action'], 'note' => $event['note'],
                'before' => $event['before_json'] !== null ? json_decode((string) $event['before_json'], true) : null,
                'after' => $event['after_json'] !== null ? json_decode((string) $event['after_json'], true) : null,
                'userName' => $event['user_name'], 'at' => $event['created_at'],
            ], $this->billings->events($id)),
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
                'discard' => $completable,
                'correct' => $writable && $row['status'] === 'booked',
                'upload' => $writable && in_array($row['status'], ['prepared', 'booked'], true),
            ],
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
        $rows = $this->billings->forOrder($orderId);
        $summary = BillingCalculator::orderSummary(self::contract($order), $rows, $this->billings->linesForOrder($orderId), self::orderState($order));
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
        return [
            'orderId' => $orderId,
            'orderType' => $order['order_type'],
            // Kompakter Auftragskontext für die Dialoge „Abrechnung vorbereiten“ und „Bestehende Rechnung erfassen“.
            'order' => [
                'id' => $orderId, 'number' => $order['order_number'], 'title' => (string) $order['title'],
                'type' => $order['order_type'], 'typeLabel' => $order['order_type'] === 'offer' ? 'Angebotsauftrag' : 'Regieauftrag',
                'status' => $order['status'],
                'statusLabel' => OrderWorkRules::STATUS_LABELS[$order['status']] ?? (OrderWorkRules::HISTORICAL_STATUS_LABELS[$order['status']] ?? (string) $order['status']),
                'customerName' => (string) ($order['customer_name'] ?? ''), 'customerNumber' => $order['customer_number'] ?? null,
                'projectName' => $order['project_name'] ?? null, 'projectNumber' => $order['project_number'] ?? null,
            ],
            'summary' => $summary,
            'workReports' => $this->workReportEvaluation($orderId, $actor),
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
                'review' => $writable && $reviewPending,
                'recipient' => $writable,
            ],
            'kinds' => array_intersect_key(self::KIND_LABELS, array_flip(self::KINDS)),
            'roundingTolerance' => self::ROUNDING_TOLERANCE,
        ];
    }

    /** Datei herunterladen (nur mit Abrechnungsrecht). @param array<string,mixed> $actor @return array{contents:string,name:string,mimeType:string} */
    public function file(string $billingId, string $fileId, array $actor): array
    {
        $this->requireRead($actor);
        $file = $this->billings->file($billingId, $fileId) ?? throw new OrderValidationException(['Datei wurde nicht gefunden.']);
        return ['contents' => $this->store->read((string) $file['storage_path']), 'name' => (string) $file['original_name'], 'mimeType' => (string) $file['mime_type']];
    }

    // -------------------------------------------------------------------------
    // Ablauf A: Entwurf, Vorbereiten, Verwerfen, Rechnung erfassen
    // -------------------------------------------------------------------------

    /** @param array<string,mixed> $input @param array<string,mixed> $actor @return array<string,mixed> */
    public function createDraft(array $input, array $actor): array
    {
        $this->requireWrite($actor);
        $kind = $this->kind($input['kind'] ?? 'invoice');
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
            $title = $this->text($input['title'] ?? '', 200, 'Bezeichnung');
            if ($title === '') {
                throw new OrderValidationException(['Bitte eine Bezeichnung angeben.']);
            }
            [$from, $to] = $this->period($input);
            [$recipientId, $addressKey] = $this->recipientInput($input, $row);
            $lines = $this->editorLines($id, (string) $order['id'], $kind, $input['lines'] ?? [], $now);
            if (!$this->billings->update($id, $this->version($input), [
                'kind' => $kind, 'title' => $title, 'period_from' => $from, 'period_to' => $to,
                'recipient_customer_id' => $recipientId, 'recipient_address_key' => $addressKey,
                'notes' => $this->text($input['notes'] ?? '', 2000, 'Interne Bemerkung'), 'updated_at' => $now,
            ])) {
                throw new BillingConflictException();
            }
            $this->billings->replaceLines($id, $lines);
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
            if (!$total->isPositive()) {
                throw new OrderValidationException(['Die Nettosumme muss größer als 0 € sein.']);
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
            $this->confirmContractLimits($order, (string) $row['kind'], $total, ($input['confirm'] ?? false) === true);
            $number = $this->numberRanges->allocate('billing', 'billing', $id, Uuid::v4(), new DateTimeImmutable($now));
            if (!$this->billings->update($id, (int) $row['version'], [
                'status' => 'prepared', 'billing_number' => $number, 'prepared_net_total' => Decimal::money($total),
                'recipient_customer_id' => $snapshot['customerId'], 'recipient_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'prepared_by_user_id' => (string) $actor['id'], 'prepared_at' => $now, 'updated_at' => $now,
            ])) {
                throw new BillingConflictException();
            }
            $this->billings->addEvent($id, 'prepared', (string) $actor['id'], $now);
        });
        return $this->detail($id, $actor);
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
                $difference = $this->differenceReason((string) $row['prepared_net_total'], $external['external_net_total'], $input['differenceReason'] ?? '');
                $this->confirmWarnings($this->externalWarnings($external, $id, (string) $row['order_id']), ($input['confirm'] ?? false) === true);
                if (!$this->billings->update($id, $this->version($input), $external + [
                    'status' => 'booked', 'difference_reason' => $difference, 'booked_by_user_id' => (string) $actor['id'], 'booked_at' => $now, 'updated_at' => $now,
                ])) {
                    throw new BillingConflictException();
                }
                $this->billings->addEvent($id, 'booked', (string) $actor['id'], $now, '', null, self::referenceValues($external + ['difference_reason' => $difference]));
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
        $kind = $this->kind($input['kind'] ?? 'invoice');
        $external = $this->externalInput($input);
        $id = Uuid::v4();
        $file = $upload !== null ? $this->acceptFile($id, $upload, $actor) : null;
        $now = Clock::now();
        try {
            $this->transaction(function () use ($id, $input, $actor, $kind, $external, $file, $now): void {
                $order = $this->billings->orderState((string) ($input['orderId'] ?? '')) ?? throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
                $afterClosure = $order['billing_closed_at'] !== null;
                if ($afterClosure && $external['external_date'] > substr((string) $order['billing_closed_at'], 0, 10)) {
                    throw new OrderValidationException(['Der Auftrag ist kaufmännisch abgeschlossen. Nachträglich erfasst werden können nur Rechnungen, die bis zum Abschluss ('
                        . (new DateTimeImmutable((string) $order['billing_closed_at']))->format('d.m.Y') . ') entstanden sind. Für spätere Rechnungen die Abrechnung wieder öffnen lassen.']);
                }
                [$from, $to] = $this->period($input);
                [$recipientId, $addressKey] = $this->recipientInput($input, $this->defaultRecipientRow($order));
                // Bestehende Belege dürfen auf inzwischen beendete Kundenrollen verweisen (historischer Empfänger).
                $snapshot = $this->recipientSnapshot($recipientId ?? (string) $order['customer_id'], $addressKey, false);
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
                    'id' => $id, 'kind' => $kind, 'status' => 'draft', 'origin' => 'recorded',
                    'title' => $title !== '' ? $title : (string) $order['title'],
                    'customer_id' => $order['customer_id'], 'order_id' => $order['id'],
                    'recipient_customer_id' => $snapshot['customerId'], 'recipient_address_key' => $addressKey,
                    'period_from' => $from, 'period_to' => $to, 'notes' => $this->text($input['notes'] ?? '', 2000, 'Bemerkung'),
                    'created_by_user_id' => (string) $actor['id'], 'created_at' => $now, 'updated_at' => $now,
                ]);
                $lineKind = $kind === 'progress' ? 'progress_amount' : 'unassigned_amount';
                $this->billings->replaceLines($id, [$this->line($id, (string) $order['id'], 1, $lineKind, self::LINE_LABELS[$lineKind], null, '', null, $external['external_net_total'], $now)]);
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
                if ($row['status'] !== 'booked') {
                    throw new OrderValidationException(['Berichtigt werden können nur erfasste Rechnungen.']);
                }
                $difference = $row['prepared_net_total'] !== null
                    ? $this->differenceReason((string) $row['prepared_net_total'], $external['external_net_total'], $input['differenceReason'] ?? $row['difference_reason'])
                    : '';
                $after = $external + ['difference_reason' => $difference];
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
        $kinds = array_filter(explode(',', (string) ($row['line_kinds'] ?? '')));
        return [
            'id' => $row['id'],
            'version' => (int) $row['version'],
            'number' => $row['billing_number'],
            'title' => $row['title'],
            'periodFrom' => $row['period_from'], 'periodTo' => $row['period_to'],
            'kind' => $row['kind'], 'kindLabel' => self::KIND_LABELS[$row['kind']] ?? $row['kind'],
            'status' => $row['status'], 'statusLabel' => self::STATUS_LABELS[$row['status']] ?? $row['status'],
            'origin' => $row['origin'], 'originLabel' => self::ORIGIN_LABELS[$row['origin']] ?? $row['origin'],
            'customerId' => $row['customer_id'], 'customerName' => $row['customer_name'] ?? '', 'customerNumber' => $row['customer_number'] ?? null,
            'orderId' => $row['order_id'], 'orderNumber' => $row['order_number'] ?? null, 'orderTitle' => $row['order_title'] ?? null,
            'projectName' => $row['project_name'] ?? null,
            'externalNumber' => $row['external_number'], 'externalDate' => $row['external_date'], 'externalNetTotal' => $row['external_net_total'],
            'preparedNetTotal' => $row['prepared_net_total'],
            'draftNetTotal' => $lineTotal !== null ? Decimal::money($lineTotal) : null,
            'lineCount' => $lineCount,
            'difference' => BillingCalculator::difference($row['prepared_net_total'], $row['external_net_total']),
            'hasDifference' => $row['status'] === 'booked' && BillingCalculator::differs($row),
            'hasFile' => (int) ($row['file_count'] ?? 0) > 0,
            'unassigned' => in_array('unassigned_amount', $kinds, true),
            'recordedAfterClosure' => (int) $row['recorded_after_closure'] === 1,
            // Datumsangaben getrennt: externes Rechnungsdatum (nur erfasste Rechnungen), Vorbereitung, Anlage, Änderung.
            'date' => $row['external_date'] ?? substr((string) ($row['prepared_at'] ?? $row['created_at']), 0, 10),
            'preparedAt' => $row['prepared_at'],
            'createdAt' => $row['created_at'],
            'updatedAt' => $row['updated_at'],
        ];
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
    private function editorLines(string $billingId, string $orderId, string $kind, mixed $input, string $now): array
    {
        if (!is_array($input) || !array_is_list($input)) {
            throw new OrderValidationException(['Ungültige Positionen.']);
        }
        if (count($input) > self::MAX_LINES) {
            throw new OrderValidationException(['Eine Abrechnung kann höchstens ' . self::MAX_LINES . ' Positionen enthalten.']);
        }
        $allowed = self::EDITOR_LINES[$kind];
        $lines = [];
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
            if (!in_array($lineKind, $allowed, true)) {
                throw new OrderValidationException(["Position {$position}: Diese Positionsart ist für " . self::KIND_LABELS[$kind] . 'en nicht vorgesehen.']);
            }
            $description = $this->text($row['description'] ?? '', 500, "Position {$position}: Beschreibung");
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
        return $lines;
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
        ];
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
     * Doppelschutz: dieselbe Rechnungsnummer desselben Ausstellers (bisher stets der eigene Betrieb,
     * external_issuer leer; später z. B. Gutschriften des Auftraggebers) und derselben
     * Buchhaltungssoftware nie zweimal – harte Sperre. Hinweise mit Bestätigung: ähnliche Nummer (ohne
     * Trennzeichen gleich, auch aus anderer Software) sowie gleicher Betrag und gleiches Datum am Auftrag.
     *
     * @param array<string,mixed> $external
     * @return list<array{key:string,message:string}>
     */
    private function externalWarnings(array $external, ?string $excludeId, string $orderId): array
    {
        $existing = $this->billings->bookedWithExternalNumber((string) $external['external_system'], (string) $external['external_issuer'], (string) $external['external_number_key'], $excludeId);
        if ($existing !== null) {
            throw new OrderValidationException(['Die Rechnungsnummer „' . $external['external_number'] . '“ ist bereits erfasst (' . $existing['billing_number']
                . ($existing['order_number'] !== null ? ', Auftrag ' . $existing['order_number'] : '') . '). Eine Rechnung kann nur einmal erfasst werden.']);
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

    /** Differenzbegründung [E5]: Pflicht bei Abweichung. */
    private function differenceReason(string $prepared, string $external, mixed $input): string
    {
        $reason = $this->text($input, 500, 'Begründung der Differenz');
        if (BigDecimal::of($prepared)->isEqualTo($external)) {
            return '';
        }
        if ($reason === '') {
            $difference = BigDecimal::of($external)->minus($prepared)->abs();
            throw new OrderValidationException([$difference->isLessThanOrEqualTo(self::ROUNDING_TOLERANCE)
                ? 'Der Rechnungsbetrag weicht geringfügig vom vorbereiteten Betrag ab. Bitte die Differenz begründen (z. B. „Rundungsdifferenz“).'
                : 'Der Rechnungsbetrag weicht vom vorbereiteten Betrag ab. Bitte die Differenz begründen.']);
        }
        return $reason;
    }

    /**
     * Warnungen ohne Sperre (8.6): Abschläge bzw. Rechnungen über dem aktuellen Auftragswert.
     *
     * @param array<string,mixed> $order
     */
    private function confirmContractLimits(array $order, string $kind, BigDecimal $total, bool $confirmed): void
    {
        if ($confirmed) {
            return;
        }
        $state = $this->billings->orderState((string) $order['id']) ?? $order;
        $summary = BillingCalculator::orderSummary(self::contract($state), $this->billings->forOrder((string) $order['id']), $this->billings->linesForOrder((string) $order['id']), self::orderState($state));
        if ($summary['currentContractNetTotal'] === null) {
            return;
        }
        $current = BigDecimal::of($summary['currentContractNetTotal']);
        $warnings = [];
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
            'external_system' => 'Buchhaltungssoftware', 'difference_reason' => 'Begründung der Differenz'];
        $result = [];
        foreach ($labels as $key => $label) {
            if (array_key_exists($key, $values)) {
                $result[$label] = $values[$key];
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

    private function kind(mixed $value): string
    {
        $kind = (string) $value;
        if (!in_array($kind, self::KINDS, true)) {
            throw new OrderValidationException(['Bitte eine gültige Belegart wählen (Rechnung, Teilrechnung oder Abschlagsrechnung).']);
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

    /** @param callable():void $operation */
    private function transaction(callable $operation): void
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $operation();
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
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
