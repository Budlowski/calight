<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\BillingService;
use App\Application\DocumentArchive;
use App\Application\DocumentSettingsService;
use App\Application\InvoiceService;
use App\Application\ModuleService;
use App\Application\NumberRangeService;
use App\Application\OfferPdfService;
use App\Application\OfferService;
use App\Application\OrderService;
use App\Application\SystemPurgePlanner;
use App\Domain\Billing\BillingConfirmationException;
use App\Domain\Calculation\PriceCalculator;
use App\Domain\Offer\OfferCalculator;
use App\Domain\Offer\OfferValidator;
use App\Domain\Order\OrderValidationException;
use App\Http\AccessDeniedException;
use App\Http\Request;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\AttachmentStore;
use App\Infrastructure\Persistence\BillingRepository;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use App\Infrastructure\Persistence\GeneratedDocumentRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Infrastructure\Persistence\OfferJsonStore;
use App\Infrastructure\Persistence\OfferRepository;
use App\Infrastructure\Persistence\OrderRepository;
use App\Infrastructure\Persistence\ObjectLookupRepository;
use App\Security\AuthorizationPolicy;
use App\Support\Uuid;
use App\Tests\TestCase;
use PDO;
use PDOException;

/**
 * Phase 5.7.3: optionale eigene Rechnungserstellung. Ausschließlich temporäre Datenbanken und Testdaten
 * (Regieauftrag, erfundene Unternehmens- und Kundendaten).
 */
final class InvoiceTest extends TestCase
{
    private const COMPANY = ['companyName' => 'Test Elektro GmbH', 'street' => 'Werkstraße', 'houseNumber' => '1', 'postalCode' => '12345', 'city' => 'Teststadt',
        'taxNumber' => '12/345/67890', 'vatId' => 'DE123456789', 'bankName' => 'Testbank', 'iban' => 'DE02120300000000202051', 'bic' => 'BYLADEM1001'];
    private const INPUT = ['recipientType' => 'business', 'taxMode' => 'standard', 'vatRate' => '19', 'paymentDays' => '14', 'serviceFrom' => '2026-11-01', 'serviceTo' => '2026-11-30'];

    public function testModuleOffKeepsExternalWorkflowUnchanged(): void
    {
        $this->withEnvironment(function (array $env): void {
            $env['modules']->setEnabled('invoicing', false, false, $env['admin']);
            $prepared = $this->prepared($env, '700.00');
            $this->assertSame(false, $prepared['permissions']['issueInvoice'], 'Ohne Modul kein „Rechnung erstellen“.');
            $this->assertSame([true, null], [$prepared['permissions']['book'], $prepared['ownInvoice']]);
            $this->assertThrows(OrderValidationException::class, fn () => $env['invoices']->form($prepared['id'], $env['office']));
            $this->assertThrows(OrderValidationException::class, fn () => $env['invoices']->issue($prepared['id'], self::INPUT + ['confirmIssue' => true], $env['office']));
            // Externer Weg unverändert.
            $booked = $env['billing']->book($prepared['id'], ['version' => $prepared['version'], 'externalNumber' => 'EXT-1', 'externalDate' => '2026-12-01', 'externalNetTotal' => '700.00'], null, $env['office']);
            $this->assertSame(['booked', 'EXT-1', null, true], [$booked['status'], $booked['externalNumber'], $booked['ownInvoice'], $booked['permissions']['correct']]);
            $this->assertSame(0, $this->count($env, 'billing_invoices'));
            // Nummernkreise der Rechnungen erscheinen nur bei aktivem Modul.
            $ranges = new NumberRangeService($env['pdo'], new NumberRangeRepository($env['pdo']), $env['modules']);
            $codes = static fn (): array => array_column(array_merge(...array_column($ranges->overview($env['admin']), 'items')), 'code');
            $this->assertTrue(!in_array('invoice', $codes(), true));
            $env['modules']->setEnabled('invoicing', true, false, $env['admin']);
            $this->assertTrue(in_array('invoice', $codes(), true) && in_array('invoice_correction', $codes(), true));
        });
    }

    public function testModuleRequiresBilling(): void
    {
        $this->withEnvironment(function (array $env): void {
            $env['modules']->setEnabled('invoicing', false, false, $env['admin']);
            $env['modules']->setEnabled('billing', false, true, $env['admin']);
            $this->assertThrows(\Throwable::class, fn () => $env['modules']->setEnabled('invoicing', true, false, $env['admin']), 'Nur mit Abrechnungsmodul.');
            $this->assertSame(false, $env['modules']->isEnabled('invoicing'));
        });
    }

    public function testPreviewConsumesNoNumberAndIssueIsBindingAndIdempotent(): void
    {
        $this->withEnvironment(function (array $env): void {
            $prepared = $this->prepared($env, '700.00');
            $this->assertSame(true, $prepared['permissions']['issueInvoice']);
            $form = $env['invoices']->form($prepared['id'], $env['office']);
            $this->assertSame(['standard', '700.00', []], [$form['taxMode'], $form['netTotal'], $form['issuerMissing']]);
            $this->assertTrue(str_starts_with($form['numberPreview'], 'RE'), 'Vorschau der Nummer: ' . $form['numberPreview']);

            $preview = $env['invoices']->preview($prepared['id'], self::INPUT, $env['office']);
            $this->assertTrue(str_starts_with($preview['pdf'], '%PDF-') && str_contains($preview['pdf'], '(ENTWURF) Tj'), 'Vorschau mit Wasserzeichen.');
            $this->assertSame([0, 0, 'prepared'], [$this->numbers($env, 'invoice'), $this->count($env, 'generated_documents'), $env['billing']->detail($prepared['id'], $env['office'])['status']],
                'Vorschau: keine Nummer, kein Archiv, keine Buchung.');

            $this->assertThrows(OrderValidationException::class, fn () => $env['invoices']->issue($prepared['id'], self::INPUT, $env['office']), 'Ausdrückliche Bestätigung.');
            $this->assertThrows(OrderValidationException::class, fn () => $env['invoices']->issue($prepared['id'], ['recipientType' => ''] + self::INPUT + ['confirmIssue' => true], $env['office']), 'Pflichtfeld Empfängerart.');
            $this->assertThrows(OrderValidationException::class, fn () => $env['invoices']->issue($prepared['id'], ['serviceFrom' => '', 'serviceTo' => ''] + self::INPUT + ['confirmIssue' => true], $env['office']), 'Pflichtfeld Leistungszeitpunkt.');
            $this->assertThrows(OrderValidationException::class, fn () => $env['invoices']->issue($prepared['id'], ['invoiceDate' => '2099-01-01'] + self::INPUT + ['confirmIssue' => true], $env['office']), 'Kein Datum in der Zukunft.');
            $this->assertSame(0, $this->numbers($env, 'invoice'), 'Abgewiesene Versuche verbrauchen keine Nummer.');

            $booked = $env['invoices']->issue($prepared['id'], self::INPUT + ['confirmIssue' => true], $env['office']);
            $number = (string) $booked['externalNumber'];
            $this->assertSame([$form['numberPreview'], 'booked', '700.00', '833.00'], [$number, $booked['status'], $booked['externalNetTotal'], $booked['externalGrossTotal']]);
            $this->assertSame(['133.00', 'standard', 'invoice'], [$booked['ownInvoice']['taxTotal'], $booked['ownInvoice']['taxMode'], $booked['ownInvoice']['documentKind']]);
            // Regression 5.8.1.1/5.8.1.2: das Listenkennzeichen isOwnInvoice überschreibt nicht das Detailobjekt ownInvoice.
            $listed = array_values(array_filter($env['billing']->page(['status' => 'all'], $env['office'])['items'], static fn (array $item): bool => $item['id'] === $prepared['id']));
            $this->assertSame([1, true, true], [count($listed), $listed[0]['isOwnInvoice'], $listed[0]['hasFile']], 'Liste: eigene Rechnung mit PDF.');
            $detail = $env['billing']->detail($prepared['id'], $env['office']);
            $this->assertTrue(is_array($detail['ownInvoice']) && str_ends_with((string) $detail['ownInvoice']['pdfUrl'], '/invoice-pdf'), 'Detail: ownInvoice bleibt Objekt mit PDF.');
            $this->assertSame(['133.00', 'standard'], [$detail['ownInvoice']['taxTotal'], $detail['ownInvoice']['taxMode']]);
            $this->assertSame([false, false, false], [$booked['permissions']['correct'], $booked['permissions']['upload'], $booked['permissions']['issueInvoice']]);
            // Doppelklick bzw. paralleles Fenster: dieselbe Rechnung, keine zweite Nummer und kein zweites PDF.
            $again = $env['invoices']->issue($prepared['id'], self::INPUT + ['confirmIssue' => true], $env['office']);
            $this->assertSame([$number, 1, 1, 1], [$again['externalNumber'], $this->numbers($env, 'invoice'), $this->count($env, 'billing_invoices'), $this->count($env, 'generated_documents')]);

            // Archiviertes Original: spätere Änderungen der Firmendaten wirken nicht.
            $original = $env['invoices']->pdf($prepared['id'], $env['office']);
            $this->assertTrue(str_contains($original['pdf'], '(' . $number . ')') || str_contains($original['pdf'], $number), 'Nummer im PDF.');
            $this->assertTrue(!str_contains($original['pdf'], '(ENTWURF) Tj'));
            (new DocumentSettingsService(new DocumentSettingsRepository($env['pdo'])))->save(['companyName' => 'Geänderte Firma GmbH']);
            $this->assertSame(hash('sha256', $original['pdf']), hash('sha256', $env['invoices']->pdf($prepared['id'], $env['office'])['pdf']));
            $data = json_decode((string) $env['pdo']->query('SELECT data_json FROM billing_invoices')->fetchColumn(), true);
            $this->assertSame(['Test Elektro GmbH', 'business', '2026-11-01', '2026-11-30'], [$data['issuer']['companyName'], $data['recipient']['type'], $data['service']['from'], $data['service']['to']]);

            // Unveränderlichkeit: keine Berichtigung über Referenzdaten, keine Änderung in der Datenbank.
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->correctReference($prepared['id'], ['version' => $booked['version'], 'externalNumber' => 'X-1',
                'externalDate' => '2026-12-01', 'externalNetTotal' => '700.00', 'reason' => 'Test'], null, $env['office']));
            $this->assertThrows(PDOException::class, fn () => $env['pdo']->exec("UPDATE billings SET external_number = 'X-2' WHERE id = " . $env['pdo']->quote($prepared['id'])));
            $this->assertThrows(PDOException::class, fn () => $env['pdo']->exec("UPDATE billing_invoices SET gross_total = '1.00'"));
            $this->assertThrows(PDOException::class, fn () => $env['pdo']->exec('DELETE FROM billing_invoices'));

            // Bei deaktiviertem Modul bleibt das Original abrufbar.
            $env['modules']->setEnabled('invoicing', false, false, $env['admin']);
            $this->assertSame(hash('sha256', $original['pdf']), hash('sha256', $env['invoices']->pdf($prepared['id'], $env['office'])['pdf']));
        });
    }

    public function testFailedArchiveOrMissingCompanyDataKeepsEverythingUnchanged(): void
    {
        $this->withEnvironment(function (array $env): void {
            $prepared = $this->prepared($env, '250.00');
            file_put_contents($env['tmp'] . '/blocked', 'keine Ablage');
            $broken = $this->invoiceService($env, $env['tmp'] . '/blocked/archiv');
            $this->assertThrows(\Throwable::class, fn () => $broken->issue($prepared['id'], self::INPUT + ['confirmIssue' => true], $env['office']), 'Ablage schlägt fehl.');
            $this->assertSame([0, 0, 0, 'prepared'], [$this->numbers($env, 'invoice'), $this->count($env, 'billing_invoices'), $this->count($env, 'generated_documents'),
                $env['billing']->detail($prepared['id'], $env['office'])['status']], 'Rückabwicklung ohne Nummernverbrauch.');

            (new DocumentSettingsService(new DocumentSettingsRepository($env['pdo'])))->save(['taxNumber' => '', 'vatId' => '']);
            $this->assertThrows(OrderValidationException::class, fn () => $env['invoices']->issue($prepared['id'], self::INPUT + ['confirmIssue' => true], $env['office']), 'Ohne Steuernummer bzw. USt-IdNr. keine Rechnung.');
            $this->assertSame(['Steuernummer oder USt-IdNr.'], $env['invoices']->form($prepared['id'], $env['office'])['issuerMissing']);
            $this->assertSame(0, $this->numbers($env, 'invoice'));
        });
    }

    public function testTaxTreatments(): void
    {
        $this->withEnvironment(function (array $env): void {
            $reverse = $this->prepared($env, '1000.00');
            $this->assertThrows(OrderValidationException::class, fn () => $env['invoices']->issue($reverse['id'], ['taxMode' => 'reverse_charge', 'recipientType' => 'consumer'] + self::INPUT + ['confirmIssue' => true], $env['office']),
                '§ 13b nur für Unternehmer als Empfänger.');
            $this->assertThrows(OrderValidationException::class, fn () => $env['invoices']->issue($reverse['id'], ['vatRate' => '0'] + self::INPUT + ['confirmIssue' => true], $env['office']), 'Kein 0-%-Satz.');
            $booked = $env['invoices']->issue($reverse['id'], ['taxMode' => 'reverse_charge'] + self::INPUT + ['confirmIssue' => true], $env['office']);
            $this->assertSame(['1000.00', '1000.00', '0.00'], [$booked['externalNetTotal'], $booked['externalGrossTotal'], $booked['ownInvoice']['taxTotal']]);
            $pdf = $env['invoices']->pdf($reverse['id'], $env['office'])['pdf'];
            $this->assertTrue(str_contains($pdf, 'Steuerschuldnerschaft des Leistungsempf'), 'Pflichthinweis § 13b.');

            $small = $this->prepared($env, '480.00', 'Kleinunternehmer');
            $booked = $env['invoices']->issue($small['id'], ['taxMode' => 'small_business', 'recipientType' => 'consumer'] + self::INPUT + ['confirmIssue' => true], $env['office']);
            $this->assertSame(['480.00', '0.00'], [$booked['externalGrossTotal'], $booked['ownInvoice']['taxTotal']]);
            $pdf = $env['invoices']->pdf($small['id'], $env['office'])['pdf'];
            $this->assertTrue(str_contains($pdf, '19 UStG') && str_contains($pdf, '14b'), 'Hinweis § 19 und Aufbewahrungshinweis für Privatpersonen.');
        });
    }

    public function testNumberRangeSkipsRecordedExternalNumbers(): void
    {
        $this->withEnvironment(function (array $env): void {
            $next = $env['invoices']->form($this->prepared($env, '10.00', 'Erste')['id'], $env['office'])['numberPreview'];
            // Eine extern erfasste Rechnung mit genau dieser Nummer (gemeinsamer Nummernraum mit Fremdsoftware).
            $env['billing']->record(['orderId' => $env['order'], 'kind' => 'invoice', 'externalNumber' => $next, 'externalDate' => '2026-12-01', 'externalNetTotal' => '99.00', 'confirm' => true], null, $env['office']);
            $prepared = $this->prepared($env, '20.00', 'Zweite');
            $booked = $env['invoices']->issue($prepared['id'], self::INPUT + ['confirmIssue' => true], $env['office']);
            $this->assertTrue($booked['externalNumber'] !== $next, 'Erfasste Nummer wird übersprungen: ' . $booked['externalNumber']);
        });
    }

    public function testFinalInvoiceWithReceivedProgressPayments(): void
    {
        $this->withEnvironment(function (array $env): void {
            // Abschlag 1: eigene Abschlagsrechnung (1.000 netto); Abschlag 2: extern erfasst mit Brutto (1.500 / 1.785).
            $first = $this->progress($env, '1000.00');
            $env['invoices']->issue($first, self::INPUT + ['confirmIssue' => true], $env['office']);
            $second = (string) $env['billing']->record(['orderId' => $env['order'], 'kind' => 'progress', 'externalNumber' => 'AB-EXT-2', 'externalDate' => '2026-11-20',
                'externalNetTotal' => '1500.00', 'externalGrossTotal' => '1785.00', 'confirm' => true], null, $env['office'])['id'];

            $final = $env['billing']->createDraft(['orderId' => $env['order'], 'kind' => 'final'], $env['office']);
            $final = $env['billing']->updateDraft($final['id'], ['version' => $final['version'], 'kind' => 'final', 'title' => 'Schlussrechnung Montage', 'periodFrom' => '2026-11-01', 'periodTo' => '2026-12-15', 'lines' => [
                ['kind' => 'manual', 'description' => 'Montageleistungen gesamt', 'quantity' => '1', 'unit' => 'psch', 'unitPrice' => '5753.34'],
                ['kind' => 'progress_deduction', 'relatedLineId' => $this->lineOf($env, $first), 'lineTotal' => '1000.00'],
                ['kind' => 'progress_deduction', 'relatedLineId' => $this->lineOf($env, $second), 'lineTotal' => '1500.00'],
            ]], $env['office']);
            $prepared = $env['billing']->prepare($final['id'], ['version' => $final['version'], 'confirm' => true], $env['office']);
            $this->assertSame('3253.34', $prepared['preparedNetTotal']);
            $form = $env['invoices']->form($final['id'], $env['office']);
            $this->assertSame(['1190.00', '1785.00'], array_column($form['deductions'], 'invoiceGross'));
            $lines = array_column($form['deductions'], 'lineId');

            $issue = fn (array $receipts) => $env['invoices']->issue($final['id'], self::INPUT + ['confirmIssue' => true, 'deductionReceipts' => $receipts], $env['office']);
            $this->assertThrows(OrderValidationException::class, fn () => $issue([]), 'Zahlungseingang muss bestätigt werden.');
            $this->assertThrows(OrderValidationException::class, fn () => $issue([$lines[0] => ['status' => 'full'], $lines[1] => ['status' => 'none']]), 'Nicht bezahlter Abschlag wird nicht abgezogen.');
            $this->assertThrows(OrderValidationException::class, fn () => $issue([$lines[0] => ['status' => 'full'], $lines[1] => ['status' => 'partial', 'amount' => '1000.00']]), 'Teilzahlung: Verrechnung anpassen.');
            $this->assertSame(0, $this->numbers($env, 'invoice') - 1, 'Nur die Abschlagsrechnung hat eine Nummer.');

            $booked = $issue([$lines[0] => ['status' => 'full'], $lines[1] => ['status' => 'partial', 'amount' => '1785,00']]);
            $this->assertSame(['3253.34', '618.13', '3871.47'], [$booked['externalNetTotal'], $booked['ownInvoice']['taxTotal'], $booked['externalGrossTotal']], 'Praxisbeispiel.');
            $data = json_decode((string) $env['pdo']->query("SELECT data_json FROM billing_invoices WHERE billing_id = " . $env['pdo']->quote($final['id']))->fetchColumn(), true);
            $rows = array_column($data['totals']['rows'], null, 'label');
            $this->assertSame(['5753.34', '1093.13', '6846.47'], [$rows['Gesamtleistung']['net'], $rows['Gesamtleistung']['tax'], $rows['Gesamtleistung']['gross']]);
            $this->assertSame(['full', 'partial'], array_column($data['deductions'], 'receiptStatus'), 'Bestätigung festgeschrieben.');
            $this->assertSame(2, count(array_filter($data['totals']['rows'], static fn (array $row): bool => str_starts_with($row['label'], 'Abschlag '))), 'Jeder Abschlag einzeln mit Nummer.');
        });
    }

    public function testFinalBlockedForUnclearExternalTax(): void
    {
        $this->withEnvironment(function (array $env): void {
            $progress = (string) $env['billing']->record(['orderId' => $env['order'], 'kind' => 'progress', 'externalNumber' => 'AB-OHNE-BRUTTO', 'externalDate' => '2026-11-20',
                'externalNetTotal' => '500.00', 'confirm' => true], null, $env['office'])['id'];
            $final = $env['billing']->createDraft(['orderId' => $env['order'], 'kind' => 'final'], $env['office']);
            $final = $env['billing']->updateDraft($final['id'], ['version' => $final['version'], 'kind' => 'final', 'title' => 'Schluss', 'lines' => [
                ['kind' => 'manual', 'description' => 'Leistung', 'quantity' => '1', 'unit' => 'psch', 'unitPrice' => '500.00'],
                ['kind' => 'progress_deduction', 'relatedLineId' => $this->lineOf($env, $progress), 'lineTotal' => '500.00'],
            ]], $env['office']);
            $prepared = $env['billing']->prepare($final['id'], ['version' => $final['version'], 'confirm' => true], $env['office']);
            $this->assertSame('0.00', $prepared['preparedNetTotal'], 'Schlussrechnung über 0,00 €.');
            $line = $env['invoices']->form($final['id'], $env['office'])['deductions'][0]['lineId'];
            $this->assertThrows(OrderValidationException::class, fn () => $env['invoices']->issue($final['id'], self::INPUT + ['confirmIssue' => true, 'deductionReceipts' => [$line => ['status' => 'full']]], $env['office']),
                'Ohne Bruttobetrag ist die abzusetzende Steuer unklar.');
            $this->assertSame(0, $this->numbers($env, 'invoice'));
        });
    }

    public function testCorrectionAndCancellationOfOwnInvoice(): void
    {
        $this->withEnvironment(function (array $env): void {
            $prepared = $this->prepared($env, '700.00');
            $env['invoices']->issue($prepared['id'], self::INPUT + ['confirmIssue' => true], $env['office']);
            $reason = ['reasonCode' => 'goodwill', 'reasonText' => 'Kulanz', 'releaseMode' => 'none', 'releases' => '[]'];
            // Der externe Korrekturweg ist für eigene Rechnungen gesperrt (und umgekehrt).
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->correct($prepared['id'], $reason + ['mode' => 'correct', 'externalNumber' => 'GS-1',
                'externalDate' => '2026-12-01', 'externalNetTotal' => '100.00'], null, $env['office']));
            $this->assertThrows(OrderValidationException::class, fn () => $env['invoices']->correct($prepared['id'], $reason + ['mode' => 'cancel_replace', 'externalNetTotal' => '700.00'], $env['office']),
                'Storno mit Ersatzrechnung: stattdessen stornieren und neu abrechnen.');

            $dry = $env['invoices']->correct($prepared['id'], $reason + ['mode' => 'correct', 'externalNetTotal' => '100.00', 'dryRun' => true], $env['office']);
            $this->assertSame([true, ['net' => '-100.00', 'tax' => '-19.00', 'gross' => '-119.00'], 0], [$dry['dryRun'], $dry['amounts'], $this->numbers($env, 'invoice_correction')], 'Probelauf ohne Nummer.');
            $result = $env['invoices']->correct($prepared['id'], $reason + ['mode' => 'correct', 'externalNetTotal' => '100.00'], $env['office']);
            $this->assertTrue(str_starts_with($result['number'], 'RK'), 'Eigene Nummer: ' . $result['number']);
            $correction = $result['createdIds'][0];
            $row = $env['pdo']->query('SELECT * FROM billing_invoices WHERE billing_id = ' . $env['pdo']->quote($correction))->fetch(PDO::FETCH_ASSOC);
            $this->assertSame(['correction', '-100.00', '-19.00', '-119.00'], [$row['document_kind'], $row['net_total'], $row['tax_total'], $row['gross_total']]);
            $pdf = $env['invoices']->pdf($correction, $env['office'])['pdf'];
            $this->assertTrue(str_contains($pdf, 'Rechnungskorrektur') && !str_contains($pdf, 'Gutschrift'), 'Korrekturbeleg ohne „Gutschrift“.');

            // Storno des verbleibenden Betrags (600,00): Steuer 114,00.
            $cancel = $env['invoices']->correct($prepared['id'], ['reasonCode' => 'reissue', 'reasonText' => '', 'releaseMode' => 'none', 'releases' => '[]', 'mode' => 'cancel', 'externalNetTotal' => '600.00'], $env['office']);
            $row = $env['pdo']->query('SELECT * FROM billing_invoices WHERE billing_id = ' . $env['pdo']->quote($cancel['createdIds'][0]))->fetch(PDO::FETCH_ASSOC);
            $this->assertSame(['-600.00', '-114.00', '-714.00'], [$row['net_total'], $row['tax_total'], $row['gross_total']]);
            $this->assertSame(2, $this->numbers($env, 'invoice_correction'));
            $this->assertSame(3, $this->count($env, 'generated_documents'), 'Je Beleg ein archiviertes PDF.');
        });
    }

    public function testFullCancellationMirrorsOriginalTax(): void
    {
        $this->withEnvironment(function (array $env): void {
            $prepared = $this->prepared($env, '100.03');
            $env['invoices']->issue($prepared['id'], self::INPUT + ['confirmIssue' => true], $env['office']);
            $cancel = $env['invoices']->correct($prepared['id'], ['reasonCode' => 'wrong_recipient', 'reasonText' => '', 'releaseMode' => 'none', 'releases' => '[]', 'mode' => 'cancel', 'externalNetTotal' => '100.03'], $env['office']);
            $row = $env['pdo']->query('SELECT * FROM billing_invoices WHERE billing_id = ' . $env['pdo']->quote($cancel['createdIds'][0]))->fetch(PDO::FETCH_ASSOC);
            $this->assertSame(['-100.03', '-19.01', '-119.04'], [$row['net_total'], $row['tax_total'], $row['gross_total']], 'Steuer exakt gespiegelt.');
            $this->assertSame('Stornorechnung', json_decode((string) $row['data_json'], true)['label']);
            // Bei deaktiviertem Modul bleibt die Korrektur möglich (hier: Storno des Stornos).
            $env['modules']->setEnabled('invoicing', false, false, $env['admin']);
            $again = $env['invoices']->correct($cancel['createdIds'][0], ['reasonCode' => 'other', 'reasonText' => 'Storno irrtümlich', 'releaseMode' => 'none', 'releases' => '[]', 'mode' => 'cancel', 'externalNetTotal' => '100.03', 'confirm' => true], $env['office']);
            $row = $env['pdo']->query('SELECT * FROM billing_invoices WHERE billing_id = ' . $env['pdo']->quote($again['createdIds'][0]))->fetch(PDO::FETCH_ASSOC);
            $this->assertSame(['100.03', '19.01', '119.04'], [$row['net_total'], $row['tax_total'], $row['gross_total']]);
        });
    }

    public function testPermissionsAndPurgeRegistration(): void
    {
        $this->withEnvironment(function (array $env): void {
            $prepared = $this->prepared($env, '50.00');
            foreach (['form', 'pdf'] as $method) {
                $this->assertThrows(AccessDeniedException::class, fn () => $env['invoices']->{$method}($prepared['id'], $env['max']), 'Monteure: keine kaufmännischen Daten (' . $method . ').');
            }
            $this->assertThrows(AccessDeniedException::class, fn () => $env['invoices']->issue($prepared['id'], self::INPUT + ['confirmIssue' => true], $env['max']));
            $this->assertSame(['billing.write', 'commercial.read'], AuthorizationPolicy::required(new Request('POST', '/api/billings/x/invoice', [], [], [], '')));
            $this->assertSame(['billing.write', 'commercial.read'], AuthorizationPolicy::required(new Request('POST', '/api/billings/x/invoice-preview', [], [], [], '')));
            $this->assertSame(['billing.read', 'commercial.read'], AuthorizationPolicy::required(new Request('GET', '/api/billings/x/invoice-pdf', [], [], [], '')));
            $env['invoices']->issue($prepared['id'], self::INPUT + ['confirmIssue' => true], $env['office']);
            // Datenbereinigung: eigene Rechnungen gehören zum Bereich „Abrechnungen“ (samt archiviertem PDF).
            $planner = new SystemPurgePlanner($env['pdo'], $env['tmp'] . '/documents', $env['tmp'] . '/offers');
            $complete = $planner->analyze(['areas' => ['customers', 'objects', 'orders', 'offers', 'billings'], 'mode' => 'all', 'from' => null, 'to' => null, 'resetNumbers' => false]);
            $this->assertSame([1, 1], [$complete['counts']['billing_invoices'] ?? 0, $complete['counts']['generated_documents'] ?? 0], json_encode($complete['blockers'], JSON_UNESCAPED_UNICODE) ?: '');
            // Phase 5.7.3.1: Ausgestellte Rechnungen sperren die Bereinigung, bis sie ausdrücklich eingeschlossen werden.
            $this->assertTrue(str_contains(implode(' ', $complete['blockers']), 'ausgestellte Rechnung'), 'Sperre ohne ausdrückliche Auswahl.');
            $this->assertSame(false, SystemPurgePlanner::selection(['areas' => ['billings']])['issuedInvoices']);
            $included = $planner->analyze(['areas' => ['customers', 'objects', 'orders', 'offers', 'billings'], 'mode' => 'all', 'from' => null, 'to' => null, 'resetNumbers' => false, 'issuedInvoices' => true]);
            $this->assertTrue(!str_contains(implode(' ', $included['blockers']), 'ausgestellte Rechnung'), 'Ausdrücklich eingeschlossene Testrechnungen sperren nicht.');
            $env['pdo']->exec('BEGIN');
            $env['pdo']->exec("INSERT INTO system_purge_guard (run_id) VALUES ('test')");
            $env['pdo']->exec('DELETE FROM billing_invoices');
            $env['pdo']->exec('ROLLBACK');
            $this->assertSame(1, $this->count($env, 'billing_invoices'));
        });
    }

    /** Phase 5.7.3.1: Summenübersicht im Dialog = Beträge der erstellten Rechnung (eine Berechnung). */
    public function testDialogTotalsMatchIssuedInvoice(): void
    {
        $this->withEnvironment(function (array $env): void {
            $prepared = $this->prepared($env, '100.03');
            $form = $env['invoices']->form($prepared['id'], $env['office']);
            $this->assertSame(['100.03', '19.01', '119.04', false], [$form['totals']['net'], $form['totals']['tax'], $form['totals']['gross'], $form['totals']['settlement']]);
            $reverse = $env['invoices']->totals($prepared['id'], ['taxMode' => 'reverse_charge'], $env['office']);
            $this->assertSame(['100.03', '0.00', '100.03'], [$reverse['net'], $reverse['tax'], $reverse['gross']], '§ 13b ohne Steuer.');
            $this->assertTrue(str_contains($reverse['taxNote'], '13b'));
            $this->assertSame(false, $env['invoices']->totals($prepared['id'], ['taxMode' => 'standard', 'vatRate' => '0'], $env['office'])['valid'], 'Kein 0-%-Satz.');
            $seven = $env['invoices']->totals($prepared['id'], ['taxMode' => 'standard', 'vatRate' => '7'], $env['office']);
            $this->assertSame(['7.00', '107.03'], [$seven['tax'], $seven['gross']]);
            $this->assertSame(0, $this->numbers($env, 'invoice'), 'Summenübersicht vergibt keine Nummer.');
            $this->assertThrows(AccessDeniedException::class, fn () => $env['invoices']->totals($prepared['id'], ['taxMode' => 'standard', 'vatRate' => '19'], $env['max']));
            $this->assertSame(['billing.write', 'commercial.read'], AuthorizationPolicy::required(new Request('POST', '/api/billings/x/invoice-totals', [], [], [], '')));
            $booked = $env['invoices']->issue($prepared['id'], self::INPUT + ['confirmIssue' => true], $env['office']);
            $this->assertSame([$form['totals']['net'], $form['totals']['tax'], $form['totals']['gross']],
                [$booked['externalNetTotal'], $booked['ownInvoice']['taxTotal'], $booked['externalGrossTotal']], 'Dialog und Rechnung identisch.');
        });
    }

    /** Phase 5.7.3.1: Zahlungseingänge in der Summenübersicht als Hinweis je Abschlag, ohne Abbruch. */
    public function testDialogTotalsReportReceiptIssuesPerDeduction(): void
    {
        $this->withEnvironment(function (array $env): void {
            $first = $this->progress($env, '1000.00');
            $env['invoices']->issue($first, self::INPUT + ['confirmIssue' => true], $env['office']);
            $final = $env['billing']->createDraft(['orderId' => $env['order'], 'kind' => 'final'], $env['office']);
            $final = $env['billing']->updateDraft($final['id'], ['version' => $final['version'], 'kind' => 'final', 'title' => 'Schluss', 'periodFrom' => '2026-11-01', 'periodTo' => '2026-12-15', 'lines' => [
                ['kind' => 'manual', 'description' => 'Leistung', 'quantity' => '1', 'unit' => 'psch', 'unitPrice' => '3000.00'],
                ['kind' => 'progress_deduction', 'relatedLineId' => $this->lineOf($env, $first), 'lineTotal' => '1000.00'],
            ]], $env['office']);
            $env['billing']->prepare($final['id'], ['version' => $final['version'], 'confirm' => true], $env['office']);
            $form = $env['invoices']->form($final['id'], $env['office']);
            $line = $form['deductions'][0]['lineId'];
            $this->assertSame([true, '2000.00', '380.00', '2380.00'], [$form['totals']['settlement'], $form['totals']['net'], $form['totals']['tax'], $form['totals']['gross']]);
            $unpaid = $env['invoices']->totals($final['id'], ['taxMode' => 'standard', 'vatRate' => '19', 'deductionReceipts' => [$line => ['status' => 'none']]], $env['office']);
            $this->assertTrue(str_contains($unpaid['issues'][$line] ?? '', 'nicht bezahlter Abschlag'), 'Lösungsweg je Abschlag.');
            $partial = $env['invoices']->totals($final['id'], ['taxMode' => 'standard', 'vatRate' => '19', 'deductionReceipts' => [$line => ['status' => 'partial', 'amount' => '595.00']]], $env['office']);
            $this->assertTrue(str_contains($partial['issues'][$line] ?? '', '500,00'), 'Teilzahlung: vereinnahmter Nettobetrag genannt.');
            $paid = $env['invoices']->totals($final['id'], ['taxMode' => 'standard', 'vatRate' => '19', 'deductionReceipts' => [$line => ['status' => 'full']]], $env['office']);
            $this->assertSame([], $paid['issues']);
            $this->assertThrows(OrderValidationException::class, fn () => $env['invoices']->issue($final['id'], self::INPUT + ['confirmIssue' => true, 'deductionReceipts' => [$line => ['status' => 'none']]], $env['office']),
                'Die Erstellung prüft unverändert streng.');
        });
    }

    /** Phase 5.7.3.1: Festgeschriebene Steuer eines korrigierten eigenen Abschlags wird centgenau abgesetzt. */
    public function testFinalDeductsFrozenTaxOfCorrectedProgressInvoice(): void
    {
        $this->withEnvironment(function (array $env): void {
            $progress = $this->progress($env, '100.03');
            $env['invoices']->issue($progress, self::INPUT + ['confirmIssue' => true], $env['office']);
            $env['invoices']->correct($progress, ['reasonCode' => 'goodwill', 'reasonText' => 'Kulanz', 'releaseMode' => 'none', 'releases' => '[]', 'mode' => 'correct', 'externalNetTotal' => '50.01'], $env['office']);
            $final = $env['billing']->createDraft(['orderId' => $env['order'], 'kind' => 'final'], $env['office']);
            $final = $env['billing']->updateDraft($final['id'], ['version' => $final['version'], 'kind' => 'final', 'title' => 'Schluss', 'periodFrom' => '2026-11-01', 'periodTo' => '2026-12-15', 'lines' => [
                ['kind' => 'manual', 'description' => 'Leistung', 'quantity' => '1', 'unit' => 'psch', 'unitPrice' => '1000.00'],
                ['kind' => 'progress_deduction', 'relatedLineId' => $this->lineOf($env, $progress), 'lineTotal' => '50.02'],
            ]], $env['office']);
            $env['billing']->prepare($final['id'], ['version' => $final['version'], 'confirm' => true], $env['office']);
            $line = $env['invoices']->form($final['id'], $env['office'])['deductions'][0]['lineId'];
            // 19,01 − 9,50 = 9,51 festgeschrieben (neu gerechnet wären 50,02 × 19 % = 9,50).
            $booked = $env['invoices']->issue($final['id'], self::INPUT + ['confirmIssue' => true, 'deductionReceipts' => [$line => ['status' => 'partial', 'amount' => '59.53']]], $env['office']);
            $this->assertSame(['949.98', '180.49', '1130.47'], [$booked['externalNetTotal'], $booked['ownInvoice']['taxTotal'], $booked['externalGrossTotal']]);
        });
    }

    /** Phase 5.7.3.1: Positionslangtexte per Einstellung (Standard an) und einmalig beim Erstellen. */
    public function testLongTextsSettingAndOneTimeOverride(): void
    {
        $this->withEnvironment(function (array $env): void {
            $settings = new DocumentSettingsService(new DocumentSettingsRepository($env['pdo']));
            $this->assertSame(true, $settings->get()['invoiceShowLongTexts'], 'Standardmäßig aktiviert.');
            $prepared = $this->prepared($env, '10.00');
            $this->assertSame(true, $env['invoices']->form($prepared['id'], $env['office'])['showLongTexts']);
            $settings->save(['invoiceShowLongTexts' => false]);
            $this->assertSame(false, $env['invoices']->form($prepared['id'], $env['office'])['showLongTexts']);
            $env['invoices']->issue($prepared['id'], self::INPUT + ['confirmIssue' => true, 'showLongTexts' => true], $env['office']);
            $data = json_decode((string) $env['pdo']->query('SELECT data_json FROM billing_invoices WHERE billing_id = ' . $env['pdo']->quote($prepared['id']))->fetchColumn(), true);
            $this->assertSame(true, $data['showLongTexts'], 'Einmalige Auswahl beim Erstellen hat Vorrang.');
            $other = $this->prepared($env, '20.00', 'Ohne Langtext');
            $env['invoices']->issue($other['id'], self::INPUT + ['confirmIssue' => true], $env['office']);
            $data = json_decode((string) $env['pdo']->query('SELECT data_json FROM billing_invoices WHERE billing_id = ' . $env['pdo']->quote($other['id']))->fetchColumn(), true);
            $this->assertSame(false, $data['showLongTexts'], 'Sonst gilt die Einstellung.');
            foreach ($data['statement']['sections'] as $section) {
                foreach ($section['rows'] as $row) {
                    $this->assertTrue(($row['type'] ?? '') !== 'position' || (string) ($row['detail'] ?? '') === '', 'Kein Langtext.');
                    $this->assertTrue(($row['type'] ?? '') !== 'position' || trim((string) $row['text']) !== '', 'Kurztext bleibt.');
                }
            }
        });
    }

    /** Phase 5.7.3.1: Migration 0082 bricht bei bereits vorhandenen Nummernkreisen nicht ab. */
    public function testNumberRangeMigrationToleratesExistingRanges(): void
    {
        $this->withEnvironment(function (array $env): void {
            $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/0082_billing_invoices.sql');
            $start = strpos($sql, 'INSERT OR IGNORE INTO number_ranges');
            $this->assertTrue($start !== false, 'Nummernkreise werden nur ergänzt.');
            $statement = substr($sql, (int) $start, strpos($sql, ';', (int) $start) - (int) $start);
            $before = $env['pdo']->query("SELECT code, prefix, next_counter FROM number_ranges WHERE code IN ('invoice', 'invoice_correction') ORDER BY code")->fetchAll(PDO::FETCH_ASSOC);
            $env['pdo']->exec($statement);
            $after = $env['pdo']->query("SELECT code, prefix, next_counter FROM number_ranges WHERE code IN ('invoice', 'invoice_correction') ORDER BY code")->fetchAll(PDO::FETCH_ASSOC);
            $this->assertSame($before, $after, 'Vorhandene Nummernkreise bleiben unverändert.');
        });
    }

    // --- Hilfen ------------------------------------------------------------------------------

    /** @param array<string,mixed> $env @return array<string,mixed> */
    private function prepared(array $env, string $amount, string $title = 'Montage November'): array
    {
        $draft = $env['billing']->createDraft(['orderId' => $env['order'], 'kind' => 'invoice'], $env['office']);
        $draft = $env['billing']->updateDraft($draft['id'], ['version' => $draft['version'], 'title' => $title, 'periodFrom' => '2026-11-01', 'periodTo' => '2026-11-30',
            'lines' => [['kind' => 'flat', 'description' => 'Montage pauschal', 'unitPrice' => $amount]]], $env['office']);
        return $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
    }

    /** @param array<string,mixed> $env */
    private function progress(array $env, string $amount): string
    {
        $draft = $env['billing']->createDraft(['orderId' => $env['order'], 'kind' => 'progress'], $env['office']);
        $draft = $env['billing']->updateDraft($draft['id'], ['version' => $draft['version'], 'title' => 'Abschlag', 'periodFrom' => '2026-11-01', 'periodTo' => '2026-11-15',
            'lines' => [['kind' => 'progress_amount', 'description' => 'Abschlag Montage', 'lineTotal' => $amount]]], $env['office']);
        return (string) $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office'])['id'];
    }

    /** @param array<string,mixed> $env */
    private function lineOf(array $env, string $billingId): string
    {
        return (string) $env['pdo']->query('SELECT id FROM billing_lines WHERE billing_id = ' . $env['pdo']->quote($billingId) . ' ORDER BY sort_order LIMIT 1')->fetchColumn();
    }

    /** @param array<string,mixed> $env */
    private function numbers(array $env, string $type): int
    {
        return (int) $env['pdo']->query('SELECT COUNT(*) FROM assigned_numbers WHERE entity_type = ' . $env['pdo']->quote($type))->fetchColumn();
    }

    /** @param array<string,mixed> $env */
    private function count(array $env, string $table): int
    {
        return (int) $env['pdo']->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }

    /** @param array<string,mixed> $env */
    private function invoiceService(array $env, string $storePath): InvoiceService
    {
        $pdo = $env['pdo'];
        return new InvoiceService($pdo, $env['billing'], new BillingRepository($pdo), new NumberRangeRepository($pdo), new DocumentSettingsRepository($pdo),
            new DocumentArchive(new GeneratedDocumentRepository($pdo), new AttachmentStore($storePath)), $env['modules']);
    }

    private function withEnvironment(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-invoice-' . bin2hex(random_bytes(6));
        mkdir($tmp . '/documents', 0770, true);
        mkdir($tmp . '/offers', 0770, true);
        try {
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            self::useReleasedOrderVisibility($pdo);
            $customer = self::insertCustomer($pdo, ['customer_number' => 'K-RE', 'company_name' => 'Testkunde Rechnung GmbH', 'street' => 'Kundenweg', 'house_number' => '7', 'postal_code' => '54321', 'city' => 'Kundenstadt']);
            $offers = new OfferRepository($pdo);
            $validator = new OfferValidator();
            $calculator = new OfferCalculator(new PriceCalculator());
            $numbers = new NumberRangeRepository($pdo);
            $offerService = new OfferService($pdo, new ObjectLookupRepository($pdo), $offers, new OfferJsonStore($tmp . '/offers', $validator), $calculator, $numbers,
                new OfferPdfService($pdo, new DocumentSettingsRepository($pdo), $validator, $calculator));
            $orders = new OrderService($pdo, new OrderRepository($pdo), $offers, $offerService, $numbers);
            $order = (string) $orders->createRegie(['customerId' => $customer, 'title' => 'Montage', 'orderDate' => '2026-11-01'])['id'];
            $orders->changeStatus($order, 'open', 'in_progress');
            $modules = new ModuleService($pdo);
            $admin = $this->user($pdo, 'admin');
            $modules->setEnabled('invoicing', true, false, $admin);
            (new DocumentSettingsService(new DocumentSettingsRepository($pdo)))->save(self::COMPANY);
            $billing = new BillingService($pdo, new BillingRepository($pdo), $numbers, new AttachmentStore($tmp . '/documents'), $modules);
            $env = ['pdo' => $pdo, 'tmp' => $tmp, 'modules' => $modules, 'order' => $order, 'billing' => $billing,
                'office' => $this->user($pdo, 'office'), 'admin' => $admin, 'max' => $this->user($pdo, 'technician')];
            $env['invoices'] = $this->invoiceService($env, $tmp . '/documents');
            $test($env);
        } finally {
            $pdo = null;
            $this->remove($tmp);
        }
    }

    /** @return array{id:string,role:string} */
    private function user(PDO $pdo, string $role): array
    {
        $id = Uuid::v4();
        $pdo->prepare("INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES(:id,:username,'hash',:name,:role,1,'2026-11-01T08:00:00Z','2026-11-01T08:00:00Z')")
            ->execute(['id' => $id, 'username' => $role . '-' . substr($id, 0, 8), 'name' => ucfirst($role), 'role' => $role]);
        return ['id' => $id, 'role' => $role];
    }

    private function remove(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
