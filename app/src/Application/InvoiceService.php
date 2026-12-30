<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Billing\InvoiceDocument;
use App\Domain\Billing\ServiceStatement;
use App\Domain\Calculation\Decimal;
use App\Domain\Order\OrderValidationException;
use App\Http\AccessDeniedException;
use App\Infrastructure\Persistence\BillingRepository;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Security\RolePermissions;
use App\Support\Clock;
use App\Support\Uuid;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use PDO;
use Throwable;

/**
 * Optionale eigene Rechnungserstellung (Phase 5.7.3, Modul „invoicing“).
 *
 * Keine zweite Abrechnungslogik: Eine eigene Rechnung ist die vorbereitete Abrechnung, die mit einer
 * eigenen Rechnungsnummer über BillingService::book() gebucht wird (externe Felder = eigene Angaben,
 * Aussteller = eigener Betrieb). Beträge stammen ausschließlich aus der vorbereiteten Abrechnung bzw. der
 * festgeschriebenen Datengrundlage der Leistungsaufstellung; ergänzt wird nur die Umsatzsteuer
 * (InvoiceDocument). Alle Rechnungsangaben werden in billing_invoices festgeschrieben, das PDF wird im
 * selben Schritt archiviert. Nummernvergabe, Buchung, Festschreibung und Ablage bilden eine Transaktion:
 * Schlägt etwas fehl, wird nichts gespeichert und keine Nummer verbraucht.
 *
 * Korrekturen und Stornos eigener Rechnungen laufen über BillingService::correct() (Phase 5.5) mit eigener
 * Nummer (Nummernkreis „invoice_correction“) und eigenem PDF. Sie bleiben auch bei deaktiviertem Modul
 * möglich, ebenso der Abruf archivierter Originale.
 */
final readonly class InvoiceService
{
    /** Aussteller-Angaben, die mit der Rechnung festgeschrieben werden. */
    private const ISSUER_KEYS = ['companyName', 'legalForm', 'owner', 'street', 'houseNumber', 'postalCode', 'city', 'phone', 'email', 'website',
        'commercialRegister', 'taxNumber', 'vatId', 'bankName', 'iban', 'bic', 'footerText'];
    private const MAX_TEXT = 4000;

    public function __construct(
        private PDO $pdo,
        private BillingService $billing,
        private BillingRepository $billings,
        private NumberRangeRepository $ranges,
        private DocumentSettingsRepository $settings,
        private DocumentArchive $archive,
        private ModuleService $modules,
    ) {
    }

    /**
     * Vorbelegung des Dialogs „Rechnung erstellen“.
     *
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function form(string $id, array $actor): array
    {
        $this->requireIssue($actor);
        $row = $this->preparedRow($id);
        $source = $this->billing->statementSource($id, $actor);
        $settings = $this->settings();
        $today = self::today();
        $recipient = $source['recipient'] ?? [];
        $kind = (string) $row['kind'];
        $deductions = [];
        foreach ($this->deductionRows($id) as $deduction) {
            $deductions[] = [
                'lineId' => $deduction['lineId'], 'document' => $deduction['document'], 'net' => $deduction['net'],
                'invoiceGross' => $deduction['invoiceGross'],
            ];
        }
        $period = $this->servicePeriod($row, $source);
        $taxMode = ($settings['taxMode'] ?? 'standard') === 'exempt' ? 'small_business' : 'standard';
        $vatRate = (string) ($settings['vatRate'] ?? '19');
        return [
            'billingId' => $id,
            'billingNumber' => (string) $row['billing_number'],
            'kind' => $kind,
            'label' => InvoiceDocument::LABELS[$kind],
            'numberPreview' => $this->ranges->preview($this->ranges->range('invoice'), new DateTimeImmutable())['number'],
            'invoiceDate' => $today,
            'serviceFrom' => $period['from'],
            'serviceTo' => $period['to'],
            'periodSources' => $period['sources'],
            'periodHints' => $period['hints'],
            'title' => (string) $row['title'],
            'recipient' => [
                'name' => (string) ($recipient['name'] ?? ''), 'number' => (string) ($recipient['number'] ?? ''),
                'addressLines' => array_values(array_map('strval', $recipient['addressLines'] ?? [])),
            ],
            'taxModes' => InvoiceDocument::TAX_MODES,
            'taxMode' => $taxMode,
            'vatRate' => $vatRate,
            'showLongTexts' => self::flag($settings['invoiceShowLongTexts'] ?? true),
            'totals' => $this->summaryView($row, $source, $taxMode, $vatRate, []),
            'recipientTypes' => InvoiceDocument::RECIPIENT_TYPES,
            'paymentDays' => (int) ($settings['invoicePaymentDays'] ?? 14),
            'paymentTerms' => (string) ($settings['invoicePaymentTerms'] ?? ''),
            'introText' => (string) ($settings['invoiceIntroText'] ?? ''),
            'closingText' => (string) ($settings['invoiceClosingText'] ?? ''),
            'notes' => (string) ($settings['invoiceNotes'] ?? ''),
            'layouts' => PdfTemplates::LABELS,
            'layout' => PdfTemplates::resolve($settings, 'invoice'),
            'netTotal' => (string) $row['prepared_net_total'],
            'deductions' => $deductions,
            'issuerMissing' => self::issuerMissing($settings),
            'eInvoiceNote' => ModuleService::E_INVOICE_NOTE,
        ];
    }

    /**
     * Rechnungsbetrag für die Summenübersicht im Dialog (Phase 5.7.3.1): dieselbe Berechnung wie bei der
     * Erstellung (InvoiceDocument::closing über finalEntries), ohne Pflichtfeldprüfung. Probleme bei
     * Zahlungseingängen bzw. Steuerangaben früherer Belege werden als Hinweise je Abschlag zurückgegeben;
     * die verbindliche Erstellung prüft sie unverändert serverseitig.
     *
     * @param array<string,mixed> $input taxMode, vatRate, deductionReceipts
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function totals(string $id, array $input, array $actor): array
    {
        $this->requireIssue($actor);
        $row = $this->preparedRow($id);
        $source = $this->billing->statementSource($id, $actor);
        $mode = (string) ($input['taxMode'] ?? 'standard');
        if (!isset(InvoiceDocument::TAX_MODES[$mode])) {
            throw new OrderValidationException(['Bitte die steuerliche Behandlung wählen.']);
        }
        $rate = '0';
        if ($mode === 'standard') {
            $rate = str_replace(',', '.', trim((string) ($input['vatRate'] ?? '')));
            if (!preg_match('/^(0|[1-9]\d?)(\.\d{1,2})?$/', $rate) || BigDecimal::of($rate)->isZero()) {
                return ['valid' => false, 'error' => 'Bitte einen Umsatzsteuersatz über 0 % angeben.', 'field' => 'vatRate'];
            }
        }
        return $this->summaryView($row, $source, $mode, $rate, $input);
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $source
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function summaryView(array $row, array $source, string $mode, string $rate, array $input): array
    {
        $issues = [];
        if ((string) $row['kind'] === 'final') {
            [$previous, $deductions, $totalNet, $issues] = $this->finalEntries($source, $row, $mode, $rate, $input, false);
        } else {
            [$previous, $deductions, $totalNet] = [[], [], Decimal::money(BigDecimal::of((string) $row['prepared_net_total']))];
        }
        $totals = InvoiceDocument::closing((string) $row['kind'], $mode, $rate, $totalNet, $previous, $deductions);
        return ['valid' => true, 'taxMode' => $mode, 'vatRate' => $rate, 'taxLabel' => InvoiceDocument::taxLabel($mode, $rate), 'taxNote' => InvoiceDocument::taxNote($mode),
            'settlement' => InvoiceDocument::hasSettlement($totals), 'rows' => $totals['rows'], 'net' => $totals['net'], 'tax' => $totals['tax'], 'gross' => $totals['gross'],
            'issues' => $issues];
    }

    /**
     * Vorschau mit Wasserzeichen „ENTWURF“: keine Nummer, keine Buchung, keine Ablage.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed> $actor
     * @return array{pdf:string,fileName:string}
     */
    public function preview(string $id, array $input, array $actor): array
    {
        $this->requireIssue($actor);
        $row = $this->preparedRow($id);
        $settings = $this->settings();
        $data = $this->invoiceData($row, $input, $actor, $settings, 'Entwurf');
        return ['pdf' => InvoicePdf::document($data, $settings, 'ENTWURF'), 'fileName' => $this->fileName($settings, $data, 'Rechnung', 'Entwurf')];
    }

    /**
     * Rechnung verbindlich erstellen. Wiederholte oder parallele Anfragen liefern die bereits erstellte
     * Rechnung (je Abrechnung höchstens eine eigene Rechnung, Datenbank-Eindeutigkeit als zweite Sicherung).
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed> $actor
     * @return array<string,mixed> Abrechnungsdetail
     */
    public function issue(string $id, array $input, array $actor): array
    {
        $this->requireIssue($actor);
        if (($input['confirmIssue'] ?? false) !== true) {
            throw new OrderValidationException(['Bitte die verbindliche Erstellung der Rechnung bestätigen.']);
        }
        $settings = $this->settings();
        $stored = null;
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            if ($this->billings->ownInvoice($id) !== null) {
                // Doppelklick bzw. paralleles Fenster: Die Rechnung existiert bereits; nichts Neues anlegen.
                $this->pdo->rollBack();
                return $this->billing->detail($id, $actor);
            }
            $row = $this->preparedRow($id);
            $now = Clock::now();
            $number = $this->ranges->allocate('invoice', 'invoice', $id, Uuid::v4(), new DateTimeImmutable());
            $similar = $this->billings->bookedWithSimilarNumber(BillingService::compactNumberKey($number), $id);
            if ($similar !== []) {
                throw new OrderValidationException(['Die nächste Rechnungsnummer „' . $number . '“ ähnelt einer bereits erfassten Rechnungsnummer („' . $similar[0]['external_number']
                    . '“). Bitte unter Einstellungen → Nummernkreise für eigene Rechnungen ein eigenes Präfix bzw. einen eigenen Zählerbereich festlegen, der sich von der externen Rechnungssoftware unterscheidet.']);
            }
            $data = $this->invoiceData($row, $input, $actor, $settings, $number);
            $pdf = InvoicePdf::document($data, $settings);
            $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $fileName = $this->fileName($settings, $data, $data['label'], $number);
            $stored = $this->archive->storeWithin('billing', $id, hash('sha256', 'invoice|' . $id . '|' . $number), $fileName, $pdf, (string) $actor['id'], 'invoices');
            // Buchung über den bestehenden Weg (Doppelschutz, Kennzahlen, Ketten): eigene Nummer, eigener Aussteller.
            $this->billing->book($id, [
                'version' => (int) $row['version'],
                'externalNumber' => $number, 'externalDate' => $data['date'],
                'externalNetTotal' => $data['totals']['net'], 'externalGrossTotal' => $data['totals']['gross'],
                'externalKindLabel' => $data['label'], 'externalSystem' => 'Calight',
                'confirm' => ($input['confirm'] ?? false) === true,
            ], null, $actor);
            $this->billings->insertOwnInvoice([
                'id' => Uuid::v4(), 'billing_id' => $id, 'document_kind' => 'invoice', 'invoice_number' => $number, 'invoice_date' => $data['date'],
                'tax_mode' => $data['taxMode'], 'vat_rate' => $data['vatRate'], 'net_total' => $data['totals']['net'], 'tax_total' => $data['totals']['tax'],
                'gross_total' => $data['totals']['gross'], 'data_json' => $json, 'data_sha256' => hash('sha256', $json), 'document_id' => $stored['id'],
                'created_by_user_id' => (string) $actor['id'], 'created_at' => $now,
            ]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($stored !== null) {
                $this->archive->discardStored($stored['path']);
            }
            throw $exception;
        }
        return $this->billing->detail($id, $actor);
    }

    /**
     * Archiviertes Original einer eigenen Rechnung bzw. eines Korrekturbelegs (unverändert, auch bei
     * deaktiviertem Modul).
     *
     * @param array<string,mixed> $actor
     * @return array{pdf:string,fileName:string}
     */
    public function pdf(string $id, array $actor): array
    {
        $role = (string) ($actor['role'] ?? '');
        if (!RolePermissions::allows($role, 'billing.read') || !RolePermissions::allows($role, 'commercial.read')) {
            throw new AccessDeniedException('billing.read');
        }
        $own = $this->billings->ownInvoice($id) ?? throw new OrderValidationException(['Zu dieser Abrechnung gibt es keine in Calight erstellte Rechnung.']);
        $document = $this->archive->byId((string) $own['document_id']) ?? throw new OrderValidationException(['Das archivierte Original wurde nicht gefunden.']);
        if (!hash_equals((string) $document['sha256'], hash('sha256', $document['pdf']))) {
            throw new OrderValidationException(['Das archivierte Original ist beschädigt (Prüfsumme stimmt nicht). Bitte die Datensicherung prüfen.']);
        }
        return ['pdf' => $document['pdf'], 'fileName' => $document['fileName']];
    }

    /**
     * Rechnungskorrektur bzw. Storno einer eigenen Rechnung: eigener Beleg mit eigener Nummer, eigenem
     * PDF und Bezug auf das Original. Steuerbehandlung und Satz stammen aus dem Original.
     *
     * @param array<string,mixed> $input mode (correct|cancel), reasonCode, reasonText, externalNetTotal, releaseMode, releases, expectedRemaining, confirm, dryRun
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function correct(string $id, array $input, array $actor): array
    {
        $origin = $this->billings->ownInvoice($id) ?? throw new OrderValidationException(['Ein eigener Korrekturbeleg ist nur für in Calight erstellte Rechnungen vorgesehen.']);
        $originData = json_decode((string) $origin['data_json'], true, flags: JSON_THROW_ON_ERROR);
        $today = self::today();
        $base = ['externalDate' => $today, 'externalKindLabel' => '', 'externalSystem' => 'Calight', 'externalReference' => (string) $origin['invoice_number']];
        if (($input['dryRun'] ?? false) === true) {
            $preview = $this->ranges->preview($this->ranges->range('invoice_correction'), new DateTimeImmutable())['number'];
            $result = $this->billing->correct($id, ['externalNumber' => $preview, 'externalGrossTotal' => null] + $base + $input, null, $actor, true);
            $amounts = self::correctionAmounts($origin, (string) ($input['externalNetTotal'] ?? '0'), (string) ($input['mode'] ?? 'correct'));
            return $result + ['numberPreview' => $preview, 'amounts' => $amounts, 'taxMode' => $origin['tax_mode']];
        }
        $mode = (string) ($input['mode'] ?? 'correct');
        $amount = (string) ($input['externalNetTotal'] ?? '');
        if (!preg_match('/^\d+([.,]\d{1,2})?$/', $amount)) {
            throw new OrderValidationException(['Bitte den Korrekturbetrag netto angeben.']);
        }
        $amount = Decimal::money(BigDecimal::of(str_replace(',', '.', $amount)));
        $amounts = self::correctionAmounts($origin, $amount, $mode);
        $settings = $this->settings();
        $createdId = Uuid::v4();
        $stored = null;
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $number = $this->ranges->allocate('invoice_correction', 'invoice_correction', $createdId, Uuid::v4(), new DateTimeImmutable());
            $similar = $this->billings->bookedWithSimilarNumber(BillingService::compactNumberKey($number), null);
            if ($similar !== []) {
                throw new OrderValidationException(['Die nächste Nummer für Rechnungskorrekturen „' . $number . '“ ähnelt einer bereits erfassten Rechnungsnummer. Bitte unter Einstellungen → Nummernkreise ein eigenes Präfix festlegen.']);
            }
            $this->billing->correct($id, ['externalNumber' => $number, 'externalNetTotal' => $amount, 'externalGrossTotal' => (string) BigDecimal::of($amounts['gross'])->abs(), 'dryRun' => false]
                + $base + $input, null, $actor, true, $createdId);
            $created = $this->billings->find($createdId) ?? throw new OrderValidationException(['Der Korrekturbeleg konnte nicht angelegt werden.']);
            $data = $this->correctionData($created, $origin, $originData, $amounts, $number, $today, $input, $settings);
            $pdf = InvoicePdf::document($data, $settings);
            $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $stored = $this->archive->storeWithin('billing', $createdId, hash('sha256', 'invoice|' . $createdId . '|' . $number),
                $this->fileName($settings, $data, $data['label'], $number), $pdf, (string) $actor['id'], 'invoices');
            $this->billings->insertOwnInvoice([
                'id' => Uuid::v4(), 'billing_id' => $createdId, 'document_kind' => 'correction', 'invoice_number' => $number, 'invoice_date' => $today,
                'tax_mode' => $origin['tax_mode'], 'vat_rate' => $origin['vat_rate'], 'net_total' => $amounts['net'], 'tax_total' => $origin['tax_mode'] === 'standard' ? $amounts['tax'] : '0.00',
                'gross_total' => $amounts['gross'], 'data_json' => $json, 'data_sha256' => hash('sha256', $json), 'document_id' => $stored['id'],
                'created_by_user_id' => (string) $actor['id'], 'created_at' => Clock::now(),
            ]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($stored !== null) {
                $this->archive->discardStored($stored['path']);
            }
            throw $exception;
        }
        return ['dryRun' => false, 'createdIds' => [$createdId], 'number' => $number, 'billing' => $this->billing->detail($id, $actor)];
    }

    // -------------------------------------------------------------------------
    // Rechnungsangaben
    // -------------------------------------------------------------------------

    /**
     * Vollständige, festzuschreibende Rechnungsangaben aus der vorbereiteten Abrechnung und der Eingabe.
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed> $input
     * @param array<string,mixed> $actor
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    private function invoiceData(array $row, array $input, array $actor, array $settings, string $number): array
    {
        $errors = [];
        $missing = self::issuerMissing($settings);
        if ($missing !== []) {
            $errors[] = 'Für eine Rechnung fehlen Angaben zum eigenen Unternehmen: ' . implode(', ', $missing) . '. Bitte unter Einstellungen → Unternehmen ergänzen.';
        }
        $kind = (string) $row['kind'];
        $source = $this->billing->statementSource((string) $row['id'], $actor);
        $recipient = $source['recipient'] ?? [];
        $recipientLines = array_values(array_filter([(string) ($recipient['name'] ?? ''), ...array_map('strval', $recipient['addressLines'] ?? [])], static fn (string $line): bool => trim($line) !== ''));
        if (trim((string) ($recipient['name'] ?? '')) === '' || count($recipientLines) < 2) {
            $errors[] = 'Name und vollständige Anschrift des Rechnungsempfängers fehlen. Bitte die Abrechnung verwerfen, im Entwurf eine Anschrift wählen und erneut vorbereiten.';
        }
        $date = self::dateInput($input['invoiceDate'] ?? '', 'Rechnungsdatum', $errors) ?? self::today();
        if ($date > self::today()) {
            $errors[] = 'Das Rechnungsdatum darf nicht in der Zukunft liegen.';
        }
        if ($row['prepared_at'] !== null && $date < \App\Support\Clock::localDate((string) $row['prepared_at'])) {
            $errors[] = 'Das Rechnungsdatum darf nicht vor dem Vorbereiten der Abrechnung liegen.';
        }
        $from = self::dateInput($input['serviceFrom'] ?? '', 'Leistungsdatum', $errors);
        $to = self::dateInput($input['serviceTo'] ?? '', 'Ende des Leistungszeitraums', $errors);
        if ($from === null && $to !== null) {
            [$from, $to] = [$to, null];
        }
        if ($from === null) {
            $errors[] = $kind === 'progress'
                ? 'Bitte den Zeitpunkt bzw. Zeitraum der Leistung angeben, für die der Abschlag verlangt wird (Pflichtangabe).'
                : 'Bitte das Leistungsdatum bzw. den Leistungszeitraum angeben (Pflichtangabe).';
        }
        if ($from !== null && $to !== null && $to < $from) {
            $errors[] = 'Das Ende des Leistungszeitraums liegt vor dessen Beginn.';
        }
        $title = self::text($input['title'] ?? $row['title'], 200);
        if ($title === '') {
            $errors[] = 'Bitte eine Bezeichnung der Rechnung angeben.';
        }
        $mode = (string) ($input['taxMode'] ?? '');
        if (!isset(InvoiceDocument::TAX_MODES[$mode])) {
            $errors[] = 'Bitte die steuerliche Behandlung wählen.';
            $mode = 'standard';
        }
        $rate = '0';
        if ($mode === 'standard') {
            $rateInput = str_replace(',', '.', trim((string) ($input['vatRate'] ?? '')));
            if (!preg_match('/^(0|[1-9]\d?)(\.\d{1,2})?$/', $rateInput) || BigDecimal::of($rateInput)->isZero()) {
                $errors[] = 'Bitte einen Umsatzsteuersatz über 0 % angeben. Steuerschuldnerschaft des Leistungsempfängers und Kleinunternehmerregelung sind eigene Behandlungen.';
            } else {
                $rate = $rateInput;
            }
        }
        $recipientType = (string) ($input['recipientType'] ?? '');
        if (!isset(InvoiceDocument::RECIPIENT_TYPES[$recipientType])) {
            $errors[] = 'Bitte angeben, ob der Rechnungsempfänger Unternehmer bzw. juristische Person oder Privatperson ist (keine automatische Einordnung).';
        }
        if ($mode === 'reverse_charge' && $recipientType === 'consumer') {
            $errors[] = 'Die Steuerschuldnerschaft des Leistungsempfängers setzt einen Unternehmer als Leistungsempfänger voraus. Für Privatpersonen bitte „Umsatzsteuer ausweisen“ wählen.';
        }
        $recipientVatId = self::text($input['recipientVatId'] ?? '', 40);
        $days = filter_var($input['paymentDays'] ?? null, FILTER_VALIDATE_INT);
        if ($days === false || $days < 0 || $days > InvoiceDocument::MAX_PAYMENT_DAYS) {
            $errors[] = 'Das Zahlungsziel muss zwischen 0 und ' . InvoiceDocument::MAX_PAYMENT_DAYS . ' Tagen liegen.';
            $days = 0;
        }
        $layout = PdfTemplates::requested($input['layout'] ?? null) ?? PdfTemplates::resolve($settings, 'invoice');
        $texts = [];
        foreach (['introText' => 'Einleitungstext', 'closingText' => 'Schlusstext', 'notes' => 'Hinweise', 'paymentTerms' => 'Zahlungsbedingungen'] as $key => $label) {
            $value = trim(str_replace("\r\n", "\n", (string) ($input[$key] ?? '')));
            if (mb_strlen($value) > self::MAX_TEXT) {
                $errors[] = $label . ' ist zu lang (höchstens ' . self::MAX_TEXT . ' Zeichen).';
            }
            $texts[$key] = $value;
        }
        if ($errors !== []) {
            throw new OrderValidationException($errors);
        }

        // Positionen und Beträge aus der festgeschriebenen Datengrundlage der Leistungsaufstellung.
        $final = $kind === 'final';
        $model = ServiceStatement::build($source, $final ? ServiceStatement::TOTAL : null, false);
        $showLongTexts = array_key_exists('showLongTexts', $input) ? self::flag($input['showLongTexts']) : self::flag($settings['invoiceShowLongTexts'] ?? true);
        if (!$showLongTexts) {
            $model = self::withoutLongTexts($model);
        }
        $prepared = BigDecimal::of((string) $row['prepared_net_total']);
        if (!BigDecimal::of((string) $model['amount'])->isEqualTo($prepared)) {
            throw new OrderValidationException(['Die Positionen ergeben ' . ServiceStatement::money((string) $model['amount']) . ' netto, vorbereitet sind ' . ServiceStatement::money($prepared)
                . '. Die Angaben sind nicht eindeutig; bitte die Abrechnung verwerfen und erneut vorbereiten oder die Rechnung extern erstellen.']);
        }
        $previous = [];
        $deductions = [];
        $lead = [];
        if ($final) {
            [$previous, $deductions, $totalNet] = $this->finalEntries($source, $row, $mode, $rate, $input, true);
            foreach ($model['summary'] as $summaryRow) {
                if ($summaryRow[0] === 'Gesamtleistung netto') {
                    break;
                }
                $lead[] = $summaryRow;
            }
        } else {
            $totalNet = Decimal::money($prepared);
            $lead = array_slice($model['summary'], 0, -1);
            if (count($lead) === 0 || $lead === [$model['summary'][0]] && $lead[0][2] === 'total') {
                $lead = [];
            }
        }
        $totals = InvoiceDocument::closing($kind, $mode, $rate, $totalNet, $previous, $deductions);
        if (!BigDecimal::of($totals['net'])->isEqualTo($prepared)) {
            throw new OrderValidationException(['Der Rechnungsabschluss (' . ServiceStatement::money($totals['net']) . ' netto) entspricht nicht der vorbereiteten Abrechnung ('
                . ServiceStatement::money($prepared) . '). Bitte die Abrechnung verwerfen und erneut vorbereiten.']);
        }
        if (BigDecimal::of($totals['net'])->isNegative()) {
            throw new OrderValidationException(['Der Rechnungsbetrag wäre negativ. Bitte die Abschlagsverrechnung im Entwurf prüfen.']);
        }

        $issuer = [];
        foreach (self::ISSUER_KEYS as $key) {
            $issuer[$key] = trim((string) ($settings[$key] ?? ''));
        }
        $period = $to !== null && $to !== $from ? ServiceStatement::period($from, $to) : ServiceStatement::date((string) $from);
        $order = $source['order'];
        $meta = [
            ['Rechnungsnummer', $number],
            ['Rechnungsdatum', ServiceStatement::date($date)],
            [$to !== null && $to !== $from ? 'Leistungszeitraum' : 'Leistungsdatum', $period],
            ['Kundennummer', (string) (($recipient['number'] ?? '') !== '' ? $recipient['number'] : $order['customerNumber'])],
            ['Auftrag', (string) $order['number']],
            ['Objekt', trim((string) ($order['objectNumber'] ?? ''))],
            ['Abrechnung', (string) $row['billing_number']],
        ];
        if ($recipientVatId !== '') {
            $meta[] = ['USt-IdNr. Empfänger', $recipientVatId];
        }
        // Nummern im Informationsblock, Bezeichnungen im Angabenblock (Phase 5.7.4); festgeschrieben mit der Rechnung.
        $object = trim((string) $order['objectName']);
        $taxNotes = array_values(array_filter([InvoiceDocument::taxNote($mode), $recipientType === 'consumer' ? InvoiceDocument::retentionNote() : '']));
        $due = InvoiceDocument::dueDate($date, (int) $days);
        $paymentLines = [];
        if (BigDecimal::of($totals['gross'])->isPositive()) {
            $paymentLines[] = $days === 0
                ? 'Bitte zahlen Sie den Betrag von ' . ServiceStatement::money($totals['gross']) . ' sofort ohne Abzug.'
                : 'Bitte zahlen Sie den Betrag von ' . ServiceStatement::money($totals['gross']) . ' bis zum ' . ServiceStatement::date($due) . ' (' . $days . ' Tage) ohne Abzug.';
        } else {
            $paymentLines[] = 'Mit den bereits geleisteten Zahlungen ist die Leistung vollständig bezahlt; es ist kein Betrag mehr zu zahlen.';
        }
        if ($texts['paymentTerms'] !== '') {
            $paymentLines[] = $texts['paymentTerms'];
        }
        return [
            'version' => 1,
            'documentKind' => 'invoice',
            'kind' => $kind,
            'label' => InvoiceDocument::LABELS[$kind],
            'number' => $number,
            'date' => $date,
            'title' => $title,
            'layout' => $layout,
            'issuer' => $issuer,
            'recipient' => ['type' => $recipientType, 'name' => (string) ($recipient['name'] ?? ''), 'number' => (string) ($recipient['number'] ?? ''),
                'lines' => $recipientLines, 'vatId' => $recipientVatId],
            'service' => ['from' => $from, 'to' => $to],
            'meta' => $meta,
            'facts' => [['Bezeichnung', $title], ['Auftrag', (string) $order['title']], ['Objekt', $object], ['Ausführungsort', (string) ($order['site'] ?? '')]],
            'intro' => $texts['introText'],
            'statement' => $model,
            'showLongTexts' => $showLongTexts,
            'leadSummary' => $lead,
            'taxMode' => $mode,
            'vatRate' => $rate,
            'totals' => $totals,
            'deductions' => $deductions,
            'previous' => $previous,
            'taxNotes' => $taxNotes,
            'payment' => ['days' => $days, 'dueDate' => $due, 'lines' => $paymentLines,
                'bank' => [['Bank', $issuer['bankName']], ['IBAN', $issuer['iban']], ['BIC', $issuer['bic']], ['Verwendungszweck', $number]]],
            'notes' => $texts['notes'],
            'closingText' => $texts['closingText'],
            'evidence' => $model['evidence'],
            'billingNumber' => (string) $row['billing_number'],
        ];
    }

    /**
     * Schlussrechnung: frühere Rechnungen und verrechnete Abschläge mit gleicher Steuerbehandlung, vom
     * Anwender bestätigte Zahlungseingänge der Abschläge. Unklare Angaben sperren mit Begründung.
     *
     * Abgesetzt wird je früherem Beleg die festgeschriebene Umsatzsteuer, wenn sie eindeutig ist (eigene
     * Rechnung samt eigener Korrekturbelege bzw. erfasster Bruttobetrag ohne spätere Korrektur); sonst
     * Netto × Satz (Phase 5.7.3.1).
     *
     * Mit $strict = false (Summenübersicht im Dialog) wird nichts abgewiesen: Probleme kommen als Hinweise
     * zurück (je Abschlagszeile bzw. unter „general“), die Beträge entsprechen der vorbereiteten Abrechnung.
     *
     * @param array<string,mixed> $source
     * @param array<string,mixed> $row
     * @param array<string,mixed> $input
     * @return array{0:list<array<string,mixed>>,1:list<array<string,mixed>>,2:string,3:array<string,string>}
     */
    private function finalEntries(array $source, array $row, string $mode, string $rate, array $input, bool $strict = true): array
    {
        $summary = $source['final']['summary'] ?? [];
        $previousPerformance = BigDecimal::of((string) ($summary['previousPerformance'] ?? '0'));
        $current = BigDecimal::of((string) ($summary['currentServices'] ?? '0'));
        $totalNet = Decimal::money($previousPerformance->plus($current));
        $errors = [];
        $issues = [];
        $previous = [];
        $listed = BigDecimal::zero();
        foreach ($source['previous'] ?? [] as $document) {
            $amount = BigDecimal::of((string) ($document['amount'] ?? '0'));
            $listed = $listed->plus($amount);
            if ($amount->isZero()) {
                continue;
            }
            $other = $this->billings->find((string) $document['id']);
            if ($other !== null && ($problem = $this->taxMismatch($other, $mode, $rate)) !== null) {
                $errors[] = $problem;
                $issues['general'] = trim(($issues['general'] ?? '') . ' ' . $problem);
            }
            $previous[] = ['label' => self::documentLabel($document['document'] ?? null, (string) ($document['label'] ?? 'Rechnung')), 'net' => Decimal::money($amount),
                'tax' => $other !== null && $mode === 'standard' ? $this->frozenTax($other, $amount) : null, 'billingId' => (string) $document['id']];
        }
        $rest = $previousPerformance->minus($listed);
        if (!$rest->isZero()) {
            $previous[] = ['label' => 'Weitere Korrekturen früherer Rechnungen', 'net' => Decimal::money($rest), 'billingId' => null];
        }

        $receipts = is_array($input['deductionReceipts'] ?? null) ? $input['deductionReceipts'] : [];
        $deductions = [];
        foreach ($this->deductionRows((string) $row['id']) as $deduction) {
            $progress = $deduction['progressBilling'];
            $lineId = $deduction['lineId'];
            $label = 'Abschlag ' . $deduction['document'];
            $net = BigDecimal::of($deduction['net']);
            $fixed = $progress !== null && $mode === 'standard' ? $this->frozenTax($progress, $net) : null;
            $entry = ['label' => $label, 'net' => Decimal::money($net), 'tax' => $fixed, 'billingId' => $progress !== null ? (string) $progress['id'] : null, 'lineId' => $lineId];
            if ($progress === null) {
                $errors[] = $issues[$lineId] = 'Ein verrechneter Abschlag ist keiner Abschlagsrechnung zugeordnet. Bitte die Abrechnung verwerfen und die Abschlagsverrechnung im Entwurf prüfen.';
                $deductions[] = $entry;
                continue;
            }
            if (($problem = $this->taxMismatch($progress, $mode, $rate)) !== null) {
                $errors[] = $issues[$lineId] = $problem;
            }
            $gross = $net->plus($fixed !== null ? BigDecimal::of($fixed) : InvoiceDocument::tax($net, $mode, $rate));
            $receipt = is_array($receipts[$lineId] ?? null) ? $receipts[$lineId] : [];
            $status = (string) ($receipt['status'] ?? '');
            $received = null;
            if ($status === 'full') {
                $received = $gross;
            } elseif ($status === 'partial') {
                $value = str_replace(',', '.', trim((string) ($receipt['amount'] ?? '')));
                if (!preg_match('/^\d+(\.\d{1,2})?$/', $value)) {
                    $errors[] = $label . ': Bitte den tatsächlich eingegangenen Betrag (brutto) angeben.';
                    $issues[$lineId] = 'Bitte den eingegangenen Betrag (brutto) angeben.';
                } else {
                    $received = BigDecimal::of($value)->toScale(2);
                    if (!$received->isEqualTo($gross)) {
                        $divisor = BigDecimal::one()->plus(BigDecimal::of($rate)->dividedBy('100', 6, RoundingMode::HalfUp));
                        $needed = $mode === 'standard' ? $received->dividedBy($divisor, 2, RoundingMode::HalfUp) : $received;
                        $issues[$lineId] = 'Eingegangen ' . ServiceStatement::money($received) . ' brutto, verrechnet ' . ServiceStatement::money($gross)
                            . ' brutto. Abgezogen werden darf nur der vereinnahmte Betrag (rund ' . ServiceStatement::money($needed)
                            . ' netto): Abrechnung verwerfen, im Entwurf den Abschlag auf diesen Betrag ändern und erneut vorbereiten – oder die Schlussrechnung extern erstellen.';
                        $errors[] = $label . ': ' . $issues[$lineId];
                        $received = null;
                    }
                }
            } elseif ($status === 'none') {
                $issues[$lineId] = 'Ein nicht bezahlter Abschlag darf nicht abgezogen werden: Abrechnung verwerfen, den Abschlag im Entwurf entfernen und erneut vorbereiten. Die Abschlagsrechnung bleibt bestehen; sie kann bei Bedarf storniert werden.';
                $errors[] = $label . ': ' . $issues[$lineId];
            } else {
                $errors[] = $label . ': Bitte bestätigen, ob der Abschlag vollständig, teilweise oder nicht bezahlt wurde.';
            }
            $entry += ['received' => $received !== null ? Decimal::money($received) : null, 'receiptStatus' => $status];
            $deductions[] = $entry;
        }
        if ($strict && $errors !== []) {
            throw new OrderValidationException(array_values(array_unique($errors)));
        }
        return [$previous, $deductions, $totalNet, $issues];
    }

    /**
     * Festgeschriebene Umsatzsteuer eines früheren Belegs für den abgesetzten Nettobetrag, sofern eindeutig:
     * eigene Rechnung samt aller wirksamen eigenen Korrekturbelege (Summe der festgeschriebenen Netto- und
     * Steuerbeträge), oder eine erfasste Rechnung ohne Korrektur mit Bruttobetrag. Stimmt der Nettobetrag nicht
     * exakt überein (z. B. teilweise Verrechnung), wird null geliefert und Netto × Satz gerechnet.
     *
     * @param array<string,mixed> $billing
     */
    private function frozenTax(array $billing, BigDecimal $net): ?string
    {
        $chain = [(string) $billing['id']];
        $statement = $this->pdo->prepare("SELECT id FROM billings WHERE related_billing_id = :id AND status = 'booked'");
        for ($index = 0; $index < count($chain) && $index < 50; $index++) {
            $statement->execute(['id' => $chain[$index]]);
            foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $child) {
                $chain[] = (string) $child;
            }
        }
        $sumNet = BigDecimal::zero();
        $sumTax = BigDecimal::zero();
        foreach ($chain as $index => $id) {
            $own = $this->billings->ownInvoice($id);
            if ($own === null) {
                if ($index > 0 || count($chain) > 1) {
                    return null;
                }
                $external = $this->billings->find($id);
                if ($external === null || $external['external_gross_total'] === null || $external['external_net_total'] === null
                    || !BigDecimal::of((string) $external['external_net_total'])->isEqualTo($net)) {
                    return null;
                }
                return Decimal::money(BigDecimal::of((string) $external['external_gross_total'])->minus((string) $external['external_net_total']));
            }
            if ($own['tax_mode'] !== 'standard') {
                return null;
            }
            $sumNet = $sumNet->plus((string) $own['net_total']);
            $sumTax = $sumTax->plus((string) $own['tax_total']);
        }
        return $sumNet->isEqualTo($net) ? Decimal::money($sumTax) : null;
    }

    /**
     * Steuerbehandlung eines früheren Belegs muss eindeutig zur Schlussrechnung passen, sonst würden
     * Steuerbeträge falsch abgesetzt.
     *
     * @param array<string,mixed> $other
     */
    private function taxMismatch(array $other, string $mode, string $rate): ?string
    {
        $name = trim(((string) ($other['external_number'] ?? '') !== '' ? (string) $other['external_number'] : (string) $other['billing_number']));
        $own = $this->billings->ownInvoice((string) $other['id']);
        if ($own !== null) {
            if ($own['tax_mode'] !== $mode || ($mode === 'standard' && !BigDecimal::of((string) $own['vat_rate'])->isEqualTo($rate))) {
                return 'Rechnung ' . $name . ' wurde mit anderer steuerlicher Behandlung bzw. anderem Steuersatz erstellt. Abweichende Steuersätze in einer Schlussrechnung unterstützt Calight nicht; bitte die Schlussrechnung extern erstellen.';
            }
            return null;
        }
        $net = BigDecimal::of((string) ($other['external_net_total'] ?? '0'));
        $gross = $other['external_gross_total'] !== null ? BigDecimal::of((string) $other['external_gross_total']) : null;
        $expected = $net->plus(InvoiceDocument::tax($net, $mode, $rate));
        if ($gross === null) {
            return 'Für Rechnung ' . $name . ' ist kein Bruttobetrag erfasst; die abzusetzende Umsatzsteuer ist nicht eindeutig. Bitte den Bruttobetrag über „Referenzdaten berichtigen“ ergänzen oder die Schlussrechnung extern erstellen.';
        }
        if (!$gross->isEqualTo($expected)) {
            return 'Rechnung ' . $name . ' passt nicht zur gewählten Steuerbehandlung (erfasst ' . ServiceStatement::money($net) . ' netto / ' . ServiceStatement::money($gross)
                . ' brutto, erwartet ' . ServiceStatement::money($expected) . ' brutto). Bitte die Referenzdaten prüfen oder die Schlussrechnung extern erstellen.';
        }
        return null;
    }

    /**
     * Abschlagsverrechnungen der Abrechnung mit zugehöriger Abschlagsrechnung.
     *
     * @return list<array{lineId:string,net:string,document:string,invoiceGross:?string,progressBilling:?array<string,mixed>}>
     */
    private function deductionRows(string $billingId): array
    {
        $statement = $this->pdo->prepare("SELECT d.id, d.line_total, p.billing_id AS progress_id FROM billing_lines d
            LEFT JOIN billing_lines p ON p.id = d.related_line_id WHERE d.billing_id = :id AND d.line_kind = 'progress_deduction' ORDER BY d.sort_order, d.rowid");
        $statement->execute(['id' => $billingId]);
        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $line) {
            $progress = $line['progress_id'] !== null ? $this->billings->find((string) $line['progress_id']) : null;
            $own = $progress !== null ? $this->billings->ownInvoice((string) $progress['id']) : null;
            $number = $progress === null ? 'ohne Beleg' : trim(((string) ($progress['external_number'] ?? '') !== '' ? (string) $progress['external_number'] : (string) $progress['billing_number'])
                . (($progress['external_date'] ?? null) ? ' vom ' . ServiceStatement::date((string) $progress['external_date']) : ''));
            $result[] = [
                'lineId' => (string) $line['id'],
                'net' => Decimal::money(BigDecimal::of((string) $line['line_total'])->abs()),
                'document' => $number,
                'invoiceGross' => $own !== null ? (string) $own['gross_total'] : ($progress['external_gross_total'] ?? null),
                'progressBilling' => $progress,
            ];
        }
        return $result;
    }

    /**
     * @param array<string,mixed> $created
     * @param array<string,mixed> $origin
     * @param array<string,mixed> $originData
     * @param array{net:string,tax:string,gross:string} $amounts
     * @param array<string,mixed> $input
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    private function correctionData(array $created, array $origin, array $originData, array $amounts, string $number, string $date, array $input, array $settings): array
    {
        $kind = (string) $created['kind'];
        $label = InvoiceDocument::CORRECTION_LABELS[$kind] ?? 'Rechnungskorrektur';
        $originLabel = (string) ($originData['label'] ?? 'Rechnung');
        $reason = BillingService::REASONS[(string) ($input['reasonCode'] ?? '')][0] ?? '';
        $reasonText = trim((string) ($input['reasonText'] ?? ''));
        $reference = $originLabel . ' ' . $origin['invoice_number'] . ' vom ' . ServiceStatement::date((string) $origin['invoice_date']);
        $mode = (string) $origin['tax_mode'];
        $lines = [
            ($kind === 'cancellation' ? 'Hiermit stornieren wir ' : 'Hiermit korrigieren wir ') . 'die ' . $reference . '.',
            'Grund: ' . trim($reason . ($reasonText !== '' ? ' – ' . $reasonText : '')),
            'Ursprünglicher Betrag: ' . ServiceStatement::money((string) $origin['net_total']) . ' netto' . ($mode === 'standard' ? ', ' . ServiceStatement::money((string) $origin['gross_total']) . ' brutto' : '') . '.',
        ];
        $service = $originData['service'] ?? [];
        $period = ($service['to'] ?? null) !== null && $service['to'] !== $service['from']
            ? ServiceStatement::period($service['from'] ?? null, $service['to']) : ServiceStatement::date((string) ($service['from'] ?? ''));
        $issuer = [];
        foreach (self::ISSUER_KEYS as $key) {
            $issuer[$key] = trim((string) ($settings[$key] ?? ''));
        }
        $recipient = $originData['recipient'] ?? ['lines' => []];
        $positive = BigDecimal::of($amounts['gross'])->isPositive();
        return [
            'version' => 1,
            'documentKind' => 'correction',
            'kind' => $kind,
            'label' => $label,
            'number' => $number,
            'date' => $date,
            'title' => $label . ' zur ' . $reference,
            'layout' => PdfTemplates::resolve($settings, 'invoice_correction'),
            'issuer' => $issuer,
            'recipient' => $recipient,
            'service' => $service,
            'meta' => array_values(array_filter([
                ['Nummer', $number], ['Datum', ServiceStatement::date($date)], ['Bezug', $originLabel . ' ' . $origin['invoice_number']],
                ['Rechnungsdatum', ServiceStatement::date((string) $origin['invoice_date'])], ['Leistungszeitraum', $period],
                ['Kundennummer', (string) ($recipient['number'] ?? '')],
            ], static fn (array $pair): bool => trim((string) $pair[1]) !== '')),
            'facts' => [],
            'intro' => '',
            'correction' => ['lines' => $lines, 'originNumber' => $origin['invoice_number'], 'originBillingId' => $origin['billing_id'], 'reasonCode' => (string) ($input['reasonCode'] ?? ''), 'reasonText' => $reasonText],
            'taxMode' => $mode,
            'vatRate' => (string) $origin['vat_rate'],
            'totals' => ['rows' => [], 'net' => $amounts['net'], 'tax' => $amounts['tax'], 'gross' => $amounts['gross']],
            'taxNotes' => array_values(array_filter([InvoiceDocument::taxNote($mode)])),
            'payment' => $positive ? ['lines' => ['Bitte zahlen Sie den Betrag von ' . ServiceStatement::money($amounts['gross']) . ' ohne Abzug.'],
                'bank' => [['Bank', $issuer['bankName']], ['IBAN', $issuer['iban']], ['BIC', $issuer['bic']], ['Verwendungszweck', $number]]]
                : ['lines' => ['Der Betrag von ' . ServiceStatement::money(BigDecimal::of($amounts['gross'])->abs()) . ' wird mit offenen Beträgen verrechnet bzw. erstattet.'], 'bank' => []],
            'notes' => '',
            'closingText' => '',
            'evidence' => [],
            'billingNumber' => (string) $created['billing_number'],
        ];
    }

    /**
     * Betrag eines Korrekturbelegs mit Vorzeichen: Korrektur bzw. Storno einer Rechnung mindert (negativ),
     * Storno einer Korrektur hebt sie auf (positiv). Ein vollständiges Storno übernimmt den Steuerbetrag des
     * Belegs exakt.
     *
     * @param array<string,mixed> $origin
     * @return array{net:string,tax:string,gross:string}
     */
    private static function correctionAmounts(array $origin, string $amount, string $mode): array
    {
        $value = str_replace(',', '.', trim($amount));
        if (!preg_match('/^\d+(\.\d{1,2})?$/', $value)) {
            $value = '0';
        }
        $sign = $origin['document_kind'] === 'invoice' ? -1 : 1;
        $mirror = $mode === 'cancel' ? ['net' => (string) BigDecimal::of((string) $origin['net_total'])->abs(), 'tax' => (string) BigDecimal::of((string) $origin['tax_total'])->abs()] : null;
        return InvoiceDocument::correctionAmounts(Decimal::money(BigDecimal::of($value)), (string) $origin['tax_mode'], (string) $origin['vat_rate'], $sign, $mirror);
    }

    // -------------------------------------------------------------------------
    // Hilfen
    // -------------------------------------------------------------------------

    /** Dokumenteinstellungen samt Vorgaben der Rechnungsbedingungen (auch wenn sie nie gespeichert wurden). */
    private function settings(): array
    {
        return $this->settings->get() + DocumentSettingsService::INVOICE_DEFAULTS;
    }

    private static function flag(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true' || $value === 'on';
    }

    /**
     * Rechnung ohne Positionslangtexte: Nummer, Kurztext, Menge, Einheit, Preise und ergänzende Leistungs-
     * angaben (z. B. „Anerkannte Mehrmenge“) bleiben; fehlt der Kurztext, bleibt der Langtext als Beschreibung.
     *
     * @param array<string,mixed> $model
     * @return array<string,mixed>
     */
    private static function withoutLongTexts(array $model): array
    {
        foreach ($model['sections'] as $sectionIndex => $section) {
            foreach ($section['rows'] as $rowIndex => $row) {
                if (($row['type'] ?? '') !== 'position' || trim((string) ($row['detail'] ?? '')) === '') {
                    continue;
                }
                if (trim((string) ($row['text'] ?? '')) === '') {
                    $row['text'] = (string) $row['detail'];
                }
                $row['detail'] = '';
                $model['sections'][$sectionIndex]['rows'][$rowIndex] = $row;
            }
        }
        return $model;
    }

    /**
     * Leistungszeitraum für den Dialog (Phase 5.7.3.1) aus den Quellen der Abrechnung: erfasste Leistungs-
     * zeiträume der enthaltenen Aufmaße und Leistungstage der Rapporte. Das Aufmaßdatum ist kein Leistungs-
     * datum; fehlt der Leistungszeitraum eines Aufmaßes, wird das kenntlich gemacht und nichts ergänzt. Ohne
     * auswertbare Quelle (z. B. Pauschalen, Abschläge, Schlussrechnung über den Gesamtauftrag) gilt der
     * Zeitraum der vorbereiteten Abrechnung.
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed> $source
     * @return array{from:?string,to:?string,sources:list<string>,hints:list<string>}
     */
    private function servicePeriod(array $row, array $source): array
    {
        $statement = $this->pdo->prepare("SELECT DISTINCT m.measurement_number, m.measurement_date, m.service_from, m.service_to FROM billing_measurement_shares s
            JOIN billing_lines l ON l.id = s.billing_line_id JOIN measurements m ON m.id = s.measurement_id WHERE l.billing_id = :id ORDER BY m.measurement_number");
        $statement->execute(['id' => (string) $row['id']]);
        $measurements = $statement->fetchAll(PDO::FETCH_ASSOC);
        $reports = $this->pdo->prepare("SELECT DISTINCT work_report_id FROM billing_lines WHERE billing_id = :id AND work_report_id IS NOT NULL");
        $reports->execute(['id' => (string) $row['id']]);
        $reportInfo = [];
        foreach ($reports->fetchAll(PDO::FETCH_COLUMN) as $reportId) {
            if (is_array($source['reports'][(string) $reportId] ?? null)) {
                $reportInfo[] = $source['reports'][(string) $reportId];
            }
        }
        return self::derivePeriod($row, $measurements, $reportInfo);
    }

    /**
     * Herleitung des Leistungszeitraums ohne Datenbank (testbar).
     *
     * @param array<string,mixed> $row kind, period_from, period_to der Abrechnung
     * @param list<array<string,mixed>> $measurements measurement_number, measurement_date, service_from, service_to
     * @param list<array<string,mixed>> $reports number, from, to
     * @return array{from:?string,to:?string,sources:list<string>,hints:list<string>}
     */
    public static function derivePeriod(array $row, array $measurements, array $reports): array
    {
        $dates = [];
        $sources = [];
        $hints = [];
        foreach ($measurements as $measurement) {
            $number = (string) $measurement['measurement_number'];
            if (($measurement['service_from'] ?? null) === null && ($measurement['service_to'] ?? null) === null) {
                // Das Aufmaßdatum ist kein Leistungsdatum: nur als Hinweis nennen, nichts ableiten.
                $hints[] = 'Aufmaß ' . $number . (($measurement['measurement_date'] ?? null) ? ' (Aufmaßdatum ' . ServiceStatement::date((string) $measurement['measurement_date']) . ')' : '')
                    . ': kein Leistungszeitraum erfasst – bitte den Leistungszeitraum prüfen.';
                continue;
            }
            $from = substr((string) ($measurement['service_from'] ?? $measurement['service_to']), 0, 10);
            $to = substr((string) ($measurement['service_to'] ?? $measurement['service_from']), 0, 10);
            array_push($dates, $from, $to);
            $sources[] = 'Aufmaß ' . $number . ': ' . ($from === $to ? ServiceStatement::date($from) : ServiceStatement::period($from, $to));
        }
        foreach ($reports as $info) {
            $from = is_string($info['from'] ?? null) && $info['from'] !== '' ? substr($info['from'], 0, 10) : null;
            $to = is_string($info['to'] ?? null) && $info['to'] !== '' ? substr($info['to'], 0, 10) : $from;
            if ($from === null) {
                $hints[] = 'Rapport ' . ($info['number'] ?? '') . ': kein Leistungsdatum erfasst.';
                continue;
            }
            array_push($dates, $from, (string) $to);
            $sources[] = 'Rapport ' . ($info['number'] ?? '') . ': ' . ($from === $to ? ServiceStatement::date($from) : ServiceStatement::period($from, $to));
        }
        $rowFrom = is_string($row['period_from'] ?? null) && $row['period_from'] !== '' ? substr($row['period_from'], 0, 10) : null;
        $rowTo = is_string($row['period_to'] ?? null) && $row['period_to'] !== '' ? substr($row['period_to'], 0, 10) : null;
        if ((string) ($row['kind'] ?? '') === 'final' || $dates === []) {
            // Schlussrechnung: Zeitraum des Gesamtauftrags (Phase 5.6.1); sonst der Zeitraum der Abrechnung.
            if ((string) ($row['kind'] ?? '') === 'final' && ($rowFrom ?? $rowTo) !== null) {
                $start = $rowFrom ?? $rowTo;
                $sources = ['Gesamtauftrag: ' . ($rowTo === null || $rowTo === $start ? ServiceStatement::date((string) $start) : ServiceStatement::period($start, $rowTo))];
            }
            if ($rowFrom === null && $rowTo === null) {
                $hints[] = 'Aus den Quellen ist kein Leistungszeitraum ableitbar. Bitte das Leistungsdatum angeben.';
            }
            return ['from' => $rowFrom ?? $rowTo, 'to' => $rowFrom !== null ? $rowTo : null, 'sources' => $sources, 'hints' => $hints];
        }
        // Ein im Entwurf festgelegter Zeitraum bleibt enthalten (er wird nur um die Quellen erweitert).
        foreach ([$rowFrom, $rowTo] as $value) {
            if ($value !== null) {
                $dates[] = $value;
            }
        }
        sort($dates);
        return ['from' => $dates[0], 'to' => (string) end($dates), 'sources' => $sources, 'hints' => $hints];
    }

    /** @param array<string,mixed> $actor */
    private function requireIssue(array $actor): void
    {
        $role = (string) ($actor['role'] ?? '');
        if (!RolePermissions::allows($role, 'billing.write') || !RolePermissions::allows($role, 'commercial.read')) {
            throw new AccessDeniedException('billing.write');
        }
        if (!$this->modules->isEnabled('invoicing')) {
            throw new OrderValidationException([ModuleService::disabledMessage('invoicing')]);
        }
    }

    /** @return array<string,mixed> */
    private function preparedRow(string $id): array
    {
        $row = $this->billings->find($id) ?? throw new OrderValidationException(['Abrechnung wurde nicht gefunden.']);
        if ($row['status'] !== 'prepared') {
            throw new OrderValidationException(['Eine Rechnung kann nur zu einer vorbereiteten Abrechnung erstellt werden.']);
        }
        if ($row['origin'] !== 'prepared' || !in_array($row['kind'], InvoiceDocument::KINDS, true)) {
            throw new OrderValidationException(['Für diese Belegart erstellt Calight keine Rechnung. Bitte die Rechnung extern erstellen und erfassen.']);
        }
        return $row;
    }

    /** @param array<string,mixed> $settings @return list<string> */
    public static function issuerMissing(array $settings): array
    {
        $missing = [];
        foreach (['companyName' => 'Firmenname', 'street' => 'Straße', 'postalCode' => 'Postleitzahl', 'city' => 'Ort'] as $key => $label) {
            if (trim((string) ($settings[$key] ?? '')) === '') {
                $missing[] = $label;
            }
        }
        if (trim((string) ($settings['taxNumber'] ?? '')) === '' && trim((string) ($settings['vatId'] ?? '')) === '') {
            $missing[] = 'Steuernummer oder USt-IdNr.';
        }
        return $missing;
    }

    /** @param array{kindLabel?:string,number?:string,date?:?string}|null $document */
    private static function documentLabel(?array $document, string $fallback): string
    {
        if ($document === null || trim((string) ($document['number'] ?? '')) === '') {
            return $fallback;
        }
        $date = $document['date'] ?? null;
        return trim((string) ($document['kindLabel'] ?? 'Rechnung') . ' ' . $document['number'] . (is_string($date) && $date !== '' ? ' vom ' . ServiceStatement::date($date) : ''));
    }

    /** @param list<string> $errors */
    private static function dateInput(mixed $value, string $label, array &$errors): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            $errors[] = $label . ' ist kein gültiges Datum.';
            return null;
        }
        return $value;
    }

    private static function text(mixed $value, int $max): string
    {
        return mb_substr(trim((string) $value), 0, $max);
    }

    private static function today(): string
    {
        return (new DateTimeImmutable('now'))->format('Y-m-d');
    }

    /** @param array<string,mixed> $settings @param array<string,mixed> $data */
    private function fileName(array $settings, array $data, string $type, string $number): string
    {
        $pattern = (string) ($settings['fileNamePattern'] ?? '{JJJJ}-{MM}-{TT}_{DOKUMENTTYP}_{DOKUMENTNUMMER}');
        $date = new DateTimeImmutable((string) $data['date']);
        $name = strtr($pattern, ['{JJJJ}' => $date->format('Y'), '{MM}' => $date->format('m'), '{TT}' => $date->format('d'), '{DOKUMENTTYP}' => $type, '{DOKUMENTNUMMER}' => $number]);
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
        if (is_string($ascii) && $ascii !== '') {
            $name = $ascii;
        }
        $name = preg_replace('/[^A-Za-z0-9._ -]+/', '_', $name) ?? 'Rechnung';
        $name = trim(preg_replace('/\s+/', '_', $name) ?? $name, ' ._-');
        return ($name !== '' ? $name : 'Rechnung') . '.pdf';
    }
}
