<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\BillingService;
use App\Application\ModuleService;
use App\Application\OfferPdfService;
use App\Application\OfferService;
use App\Application\OrderService;
use App\Application\WorkReportService;
use App\Domain\Billing\BillingConflictException;
use App\Domain\Calculation\PriceCalculator;
use App\Domain\Offer\OfferCalculator;
use App\Domain\Offer\OfferValidator;
use App\Domain\Order\OrderValidationException;
use App\Http\AccessDeniedException;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\AttachmentStore;
use App\Infrastructure\Persistence\BillingRepository;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Infrastructure\Persistence\OfferJsonStore;
use App\Infrastructure\Persistence\OfferRepository;
use App\Infrastructure\Persistence\OrderRepository;
use App\Infrastructure\Persistence\ObjectLookupRepository;
use App\Infrastructure\Persistence\WorkReportRepository;
use App\Support\Uuid;
use App\Tests\TestCase;
use PDO;
use PDOException;

/**
 * Phase 5.3: Rechnungskorrekturen, Gutschriften, Stornos, Ersatzrechnungen und Ausbuchungen.
 * Praxisbeispiele A–D (Rapport 6 h × 60,00 €), Nachlass (Beispiel 7), Abschläge (Beispiel 8) sowie
 * Grenzen, Aussteller, abgeschlossene Aufträge, Rechte und Konkurrenzschutz. Nur Testdaten.
 */
final class BillingCorrectionTest extends TestCase
{
    private int $counter = 0;

    /** Beispiel A: Nachlass 60 € ohne Freigabe – Erlös 300 €, 6 h bleiben abgerechnet, 0 h erneut abrechenbar. */
    public function testExampleADiscountWithoutRelease(): void
    {
        $this->withEnvironment(function (array $env): void {
            [$invoice, $report] = $this->reportInvoice($env);
            $result = $this->correct($env, $invoice['id'], ['mode' => 'correct', 'reasonCode' => 'discount', 'releaseMode' => 'none', 'externalNetTotal' => '60.00']);
            $this->assertSame('-60.00', $result['impact']['revenueEffect']);
            $summary = $this->summary($env);
            $this->assertSame(['300.00', '360.00', '60.00', '0.00'], [$summary['invoicedNetTotal'], $summary['billedPerformanceNetTotal'], $summary['reductionNetTotal'], $summary['releasedNetTotal']]);
            $item = $this->item($env, $report);
            $this->assertSame(['6.000', '0.000'], [$item['billedQuantity'], $item['availableQuantity']]);
            $detail = $env['billing']->detail($invoice['id'], $env['office']);
            $this->assertSame(['corrected', '60.00', '300.00'], [$detail['correction']['state']['key'], $detail['correction']['state']['correctedNetTotal'], $detail['correction']['state']['remainingNetTotal']]);
            $this->assertTrue(in_array('related', array_column($detail['events'], 'action'), true), 'Verlauf des Ursprungs zeigt die Korrektur.');
        });
    }

    /** Beispiel B: Mengenkorrektur 2 h = 120 € mit ausdrücklicher Freigabe – Erlös 240 €, 4 h abgerechnet, 2 h erneut abrechenbar. */
    public function testExampleBQuantityCorrectionWithPartialRelease(): void
    {
        $this->withEnvironment(function (array $env): void {
            [$invoice, $report] = $this->reportInvoice($env);
            $item = $this->item($env, $report);
            $this->correct($env, $invoice['id'], ['mode' => 'correct', 'reasonCode' => 'quantity_error', 'releaseMode' => 'partial',
                'releases' => [['itemId' => $item['id'], 'quantity' => '2']], 'externalNetTotal' => '120.00']);
            $summary = $this->summary($env);
            $this->assertSame(['240.00', '240.00', '0.00', '120.00'], [$summary['invoicedNetTotal'], $summary['billedPerformanceNetTotal'], $summary['reductionNetTotal'], $summary['releasedNetTotal']]);
            $item = $this->item($env, $report);
            $this->assertSame(['4.000', '2.000', '120.00'], [$item['billedQuantity'], $item['availableQuantity'], $item['availableAmount']]);
            // Doppelte Freigabe ausgeschlossen: höchstens die verbleibenden 4 h.
            $this->assertThrows(OrderValidationException::class, fn () => $this->correct($env, $invoice['id'], ['mode' => 'correct', 'reasonCode' => 'quantity_error', 'releaseMode' => 'partial',
                'releases' => [['itemId' => $item['id'], 'quantity' => '5']], 'externalNetTotal' => '10.00']));
            // Die freigegebenen 2 h lassen sich erneut abrechnen – genau einmal.
            $again = $env['billing']->fromWorkReports(['orderId' => $env['order'], 'reportIds' => [$report['id']]], $env['office']);
            $this->assertSame('2.000', $again['lines'][0]['quantity']);
        });
    }

    /** Beispiel C: vollständiges Storno mit Freigabe – Erlös 0 €, 6 h wieder verfügbar; kein Mehrfachstorno. */
    public function testExampleCFullCancellationWithRelease(): void
    {
        $this->withEnvironment(function (array $env): void {
            [$invoice, $report] = $this->reportInvoice($env);
            $this->assertThrows(OrderValidationException::class, fn () => $this->correct($env, $invoice['id'], ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'full', 'externalNetTotal' => '300.00']));
            $this->correct($env, $invoice['id'], ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'full', 'externalNetTotal' => '360.00']);
            $summary = $this->summary($env);
            $this->assertSame(['0.00', '0.00', 1], [$summary['invoicedNetTotal'], $summary['billedPerformanceNetTotal'], $summary['counts']['cancelled']]);
            $this->assertSame('6.000', $this->item($env, $report)['availableQuantity']);
            $detail = $env['billing']->detail($invoice['id'], $env['office']);
            $this->assertSame('cancelled', $detail['correction']['state']['key']);
            $this->assertTrue(!$detail['correction']['permissions']['cancel'] && !$detail['permissions']['allocate'] && $detail['correction']['permissions']['recordReplacement']);
            $this->assertThrows(OrderValidationException::class, fn () => $this->correct($env, $invoice['id'], ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'none', 'externalNetTotal' => '360.00']));
        });
    }

    /** Beispiel D: Storno 360 € und Ersatzrechnung 390 € atomar – Erlös 390 €, 6 h genau einmal abgerechnet. */
    public function testExampleDCancellationWithReplacement(): void
    {
        $this->withEnvironment(function (array $env): void {
            [$invoice, $report] = $this->reportInvoice($env);
            $fields = ['mode' => 'cancel_replace', 'reasonCode' => 'wrong_recipient', 'externalNetTotal' => '360.00',
                'replacement' => ['externalNumber' => 'ER-' . (++$this->counter), 'externalDate' => '2026-11-12', 'externalNetTotal' => '390.00']];
            $preview = $this->correct($env, $invoice['id'], $fields + ['dryRun' => true]);
            $this->assertSame(['390.00', '30.00'], [$preview['impact']['after']['invoicedNetTotal'], $preview['impact']['revenueEffect']]);
            $this->assertSame('360.00', $this->summary($env)['invoicedNetTotal'], 'Probelauf speichert nichts.');
            $result = $this->correct($env, $invoice['id'], $fields);
            $this->assertSame(2, count($result['createdIds']));
            $summary = $this->summary($env);
            $this->assertSame(['390.00', '360.00'], [$summary['invoicedNetTotal'], $summary['billedPerformanceNetTotal']]);
            $item = $this->item($env, $report);
            $this->assertSame(['6.000', '0.000'], [$item['billedQuantity'], $item['availableQuantity']]);
            $replacement = $env['billing']->detail($result['createdIds'][1], $env['office']);
            $this->assertSame(['replacement', '360.00'], [$replacement['kind'], $replacement['allocatedNetTotal']]);
            // Eine zweite Ersatzrechnung zum selben Original ist ausgeschlossen.
            $this->assertThrows(OrderValidationException::class, fn () => $this->record($env, 'replacement', '390.00', ['relatedBillingId' => $invoice['id']]));
        });
    }

    /** Ersatzrechnung nachträglich: nur zu einem stornierten Beleg; Storno ohne Freigabe lässt die Leistung abgerechnet. */
    public function testReplacementRecordedLaterRequiresCancellation(): void
    {
        $this->withEnvironment(function (array $env): void {
            $invoice = $this->record($env, 'invoice', '500.00');
            $this->assertThrows(OrderValidationException::class, fn () => $this->record($env, 'replacement', '500.00', ['relatedBillingId' => $invoice['id']]));
            $this->correct($env, $invoice['id'], ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'none', 'externalNetTotal' => '500.00']);
            $replacement = $this->record($env, 'replacement', '480.00', ['relatedBillingId' => $invoice['id']]);
            $this->assertSame($invoice['id'], $replacement['relatedId']);
            $this->assertSame('480.00', $this->summary($env)['invoicedNetTotal']);
        });
    }

    /** Mehrere Teilkorrekturen, Überkorrektur, Storno einer Gutschrift (Wirkung kehrt sich um). */
    public function testPartialCorrectionsOvercorrectionAndCancelledCredit(): void
    {
        $this->withEnvironment(function (array $env): void {
            $invoice = $this->record($env, 'invoice', '360.00');
            $first = $this->correct($env, $invoice['id'], ['mode' => 'correct', 'reasonCode' => 'goodwill', 'releaseMode' => 'none', 'externalNetTotal' => '100.00']);
            $this->correct($env, $invoice['id'], ['mode' => 'correct', 'reasonCode' => 'goodwill', 'releaseMode' => 'none', 'externalNetTotal' => '100.00']);
            $this->assertThrows(OrderValidationException::class, fn () => $this->correct($env, $invoice['id'], ['mode' => 'correct', 'reasonCode' => 'goodwill', 'releaseMode' => 'none', 'externalNetTotal' => '160.01']));
            $this->assertSame('160.00', $this->summary($env)['invoicedNetTotal']);
            // Storno der ersten Gutschrift: Wirkung +100 €, Restbetrag des Originals wieder 260 €.
            $credit = $first['createdIds'][0];
            $this->assertThrows(OrderValidationException::class, fn () => $this->correct($env, $credit, ['mode' => 'correct', 'reasonCode' => 'other', 'reasonText' => 'x', 'releaseMode' => 'none', 'externalNetTotal' => '50.00']));
            $result = $this->correct($env, $credit, ['mode' => 'cancel', 'reasonCode' => 'other', 'reasonText' => 'Gutschrift irrtümlich', 'releaseMode' => 'none', 'externalNetTotal' => '100.00']);
            $this->assertSame('100.00', $result['impact']['revenueEffect']);
            $summary = $this->summary($env);
            $this->assertSame(['260.00', '100.00'], [$summary['invoicedNetTotal'], $summary['reductionNetTotal']]);
            $this->assertSame('260.00', $env['billing']->detail($invoice['id'], $env['office'])['correction']['state']['remainingNetTotal']);
            // Konkurrenzschutz: veralteter Restbetrag wird abgewiesen.
            $this->assertThrows(BillingConflictException::class, fn () => $this->correct($env, $invoice['id'], ['mode' => 'correct', 'reasonCode' => 'goodwill', 'releaseMode' => 'none', 'externalNetTotal' => '10.00', 'expectedRemaining' => '160.00']));
            // Berichtigung: Stornobetrag nicht berichtigbar.
            $cancellation = $env['billing']->detail($credit, $env['office'])['correction']['children'][0];
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->correctReference($cancellation['id'], ['version' => 1, 'externalNumber' => $cancellation['externalNumber'],
                'externalDate' => '2026-11-10', 'externalNetTotal' => '90.00', 'reason' => 'Tippfehler'], null, $env['office']));
        });
    }

    /** Gutschrift des Auftraggebers: Erlös +, eigener Aussteller; gleiche Nummer verschiedener Aussteller zulässig, Dubletten software-übergreifend gesperrt. */
    public function testClientCreditIssuerAndDuplicates(): void
    {
        $this->withEnvironment(function (array $env): void {
            $credit = $this->record($env, 'client_credit', '1000.00', ['externalNumber' => 'GS-4711']);
            $this->assertSame('customer', $credit['issuer']);
            $own = $this->record($env, 'invoice', '200.00', ['externalNumber' => 'GS-4711', 'externalSystem' => 'A']);
            $this->assertSame('own', $own['issuer']);
            $this->assertThrows(OrderValidationException::class, fn () => $this->record($env, 'client_credit', '5.00', ['externalNumber' => 'gs-4711']));
            $this->assertThrows(OrderValidationException::class, fn () => $this->record($env, 'invoice', '5.00', ['externalNumber' => 'GS-4711', 'externalSystem' => 'B']));
            // Kürzung der Auftraggebergutschrift mindert den Erlös; Aussteller bleibt der Auftraggeber.
            $result = $this->correct($env, $credit['id'], ['mode' => 'correct', 'reasonCode' => 'defect_deduction', 'releaseMode' => 'none', 'externalNumber' => 'GS-4711-K', 'externalNetTotal' => '150.00']);
            $this->assertSame('-150.00', $result['impact']['revenueEffect']);
            $this->assertSame('customer', $env['billing']->detail($result['createdIds'][0], $env['office'])['issuer']);
            $this->assertSame('1050.00', $this->summary($env)['invoicedNetTotal']);
        });
    }

    /** Beispiel 7: Auftrag 10.000 €, Nachlass 500 €, berechnet 9.500 € – nichts bleibt offen (Gutschrift bzw. Abweichung bzw. Verzicht). */
    public function testExample7DiscountIsNotOpen(): void
    {
        $this->withEnvironment(function (array $env): void {
            $this->contract($env, '10000.00');
            $invoice = $this->record($env, 'invoice', '10000.00');
            $this->correct($env, $invoice['id'], ['mode' => 'correct', 'reasonCode' => 'discount', 'releaseMode' => 'none', 'externalNetTotal' => '500.00']);
            $summary = $this->summary($env);
            $this->assertSame(['10000.00', '9500.00', '500.00', '0.00'], [$summary['currentContractNetTotal'], $summary['invoicedNetTotal'], $summary['reductionNetTotal'], $summary['remainingContractNetTotal']]);
        });
        $this->withEnvironment(function (array $env): void {
            $this->contract($env, '10000.00');
            $this->record($env, 'invoice', '9500.00');
            $this->assertSame('500.00', $this->summary($env)['remainingContractNetTotal']);
            $env['billing']->writeOff(['orderId' => $env['order'], 'amount' => '500.00', 'reasonText' => 'Verzicht auf Restbetrag'], $env['office']);
            $summary = $this->summary($env);
            $this->assertSame(['9500.00', '500.00', '0.00'], [$summary['invoicedNetTotal'], $summary['waivedNetTotal'], $summary['remainingContractNetTotal']]);
        });
    }

    /** Beispiel 8: Abschläge unabhängig von Mengen – Storno AR1 und Teilkorrektur AR2. */
    public function testExample8ProgressCorrections(): void
    {
        $this->withEnvironment(function (array $env): void {
            $this->contract($env, '25000.00');
            $first = $this->record($env, 'progress', '5000.00');
            $second = $this->record($env, 'progress', '7500.00');
            $this->correct($env, $first['id'], ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'none', 'externalNetTotal' => '5000.00']);
            $summary = $this->summary($env);
            $this->assertSame(['7500.00', '7500.00', '17500.00', '0.00'], [$summary['progressNetTotal'], $summary['invoicedNetTotal'], $summary['remainingContractNetTotal'], $summary['billedPerformanceNetTotal']]);
            $this->correct($env, $second['id'], ['mode' => 'correct', 'reasonCode' => 'price_error', 'releaseMode' => 'none', 'externalNetTotal' => '1500.00']);
            $summary = $this->summary($env);
            $this->assertSame(['6000.00', '19000.00', '0.00'], [$summary['progressNetTotal'], $summary['remainingContractNetTotal'], $summary['reductionNetTotal']]);
            $this->assertThrows(OrderValidationException::class, fn () => $this->correct($env, $second['id'], ['mode' => 'cancel_replace', 'reasonCode' => 'reissue', 'externalNetTotal' => '6000.00',
                'replacement' => ['externalNumber' => 'X-1', 'externalDate' => '2026-11-12', 'externalNetTotal' => '6000.00']]));
        });
    }

    /** Ausbuchung (Abrechnungsverzicht) und Aufhebung; finale Nicht-Abrechnung erzeugt keinen Erlös. */
    public function testWriteOffAndReversal(): void
    {
        $this->withEnvironment(function (array $env): void {
            $report = $this->evaluatedReport($env);
            $item = $this->item($env, $report);
            $writeOff = $env['billing']->writeOff(['orderId' => $env['order'], 'items' => [['itemId' => $item['id'], 'quantity' => '6']], 'reasonText' => 'Kulanz, nicht berechnen'], $env['office']);
            $summary = $this->summary($env);
            $this->assertSame(['0.00', '360.00', '0.00'], [$summary['invoicedNetTotal'], $summary['waivedNetTotal'], $summary['billedPerformanceNetTotal']]);
            $state = $env['billing']->workReportBilling($report['id'], $env['office']);
            $this->assertSame(['waived', '0.000', '6.000'], [$state['billingStatus'], $state['items'][0]['availableQuantity'], $state['items'][0]['waivedQuantity']]);
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->fromWorkReports(['orderId' => $env['order'], 'reportIds' => [$report['id']]], $env['office']));
            $id = $writeOff['createdIds'][0];
            $env['billing']->reverseWriteOff($id, ['reasonText' => 'Doch berechnen'], $env['office']);
            $this->assertSame(['0.00', '6.000'], [$this->summary($env)['waivedNetTotal'], $this->item($env, $report)['availableQuantity']]);
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->reverseWriteOff($id, ['reasonText' => 'nochmals'], $env['office']));
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->correctReference($id, ['version' => 1, 'externalNumber' => 'X', 'externalDate' => '2026-11-10', 'externalNetTotal' => '1.00', 'reason' => 'x'], null, $env['office']));
        });
    }

    /** Korrektur einer Rechnung mit nachträglicher Zuordnung; Zuordnung lässt sich nach Freigabe nicht mehr aufheben. */
    public function testCorrectionOfAllocatedInvoice(): void
    {
        $this->withEnvironment(function (array $env): void {
            $report = $this->evaluatedReport($env);
            $item = $this->item($env, $report);
            $invoice = $this->record($env, 'invoice', '360.00');
            $allocated = $env['billing']->allocate($invoice['id'], ['items' => [['itemId' => $item['id'], 'quantity' => '6']], 'reason' => 'Rapport gehört zur Rechnung'], $env['office']);
            $this->correct($env, $invoice['id'], ['mode' => 'correct', 'reasonCode' => 'quantity_error', 'releaseMode' => 'partial', 'releases' => [['itemId' => $item['id'], 'quantity' => '1.5']], 'externalNetTotal' => '90.00']);
            $this->assertSame('1.500', $this->item($env, $report)['availableQuantity']);
            $this->assertThrows(PDOException::class, fn () => $env['billing']->reverseAllocation($invoice['id'], $allocated['allocations'][0]['id'], ['reason' => 'falsch'], $env['office']));
            // Rechnung ohne Leistungszuordnung: Freigabe nicht möglich, Korrektur ohne Freigabe schon.
            $plain = $this->record($env, 'invoice', '100.00');
            $this->assertThrows(OrderValidationException::class, fn () => $this->correct($env, $plain['id'], ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'partial', 'releases' => [['itemId' => $item['id'], 'quantity' => '1']], 'externalNetTotal' => '100.00']));
            $this->correct($env, $plain['id'], ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'full', 'externalNetTotal' => '100.00']);
            $this->assertSame('1.500', $this->item($env, $report)['availableQuantity']);
        });
    }

    /** Storno einer freigebenden Korrektur belastet die Leistung erneut – nicht, wenn sie inzwischen neu abgerechnet wurde. */
    public function testCancellingReleasingCorrectionRebills(): void
    {
        $this->withEnvironment(function (array $env): void {
            [$invoice, $report] = $this->reportInvoice($env);
            $item = $this->item($env, $report);
            $credit = $this->correct($env, $invoice['id'], ['mode' => 'correct', 'reasonCode' => 'quantity_error', 'releaseMode' => 'partial', 'releases' => [['itemId' => $item['id'], 'quantity' => '2']], 'externalNetTotal' => '120.00']);
            $this->correct($env, $credit['createdIds'][0], ['mode' => 'cancel', 'reasonCode' => 'other', 'reasonText' => 'Korrektur falsch', 'releaseMode' => 'none', 'externalNetTotal' => '120.00']);
            $this->assertSame(['0.000', '360.00', '360.00'], [$this->item($env, $report)['availableQuantity'], $this->summary($env)['invoicedNetTotal'], $this->summary($env)['billedPerformanceNetTotal']]);
        });
    }

    /** Abgeschlossene Aufträge [E14]: Korrektur ohne Freigabe zulässig, Freigabe nur mit atomarem Ersatz; Status unverändert. */
    public function testClosedOrderRules(): void
    {
        $this->withEnvironment(function (array $env): void {
            [$invoice] = $this->reportInvoice($env);
            $env['orders']->changeStatus($env['order'], 'in_progress', 'completed', true, $env['office']);
            $env['orders']->closeBilling($env['order'], 'complete', 'Abgerechnet', true, $env['office']);
            $status = $env['pdo']->query("SELECT status FROM orders WHERE id = '" . $env['order'] . "'")->fetchColumn();
            $this->assertThrows(OrderValidationException::class, fn () => $this->correct($env, $invoice['id'], ['mode' => 'correct', 'reasonCode' => 'quantity_error', 'releaseMode' => 'full', 'externalNetTotal' => '60.00']));
            $credit = $this->correct($env, $invoice['id'], ['mode' => 'correct', 'reasonCode' => 'goodwill', 'releaseMode' => 'none', 'externalNetTotal' => '60.00']);
            $this->assertTrue($env['billing']->detail($credit['createdIds'][0], $env['office'])['recordedAfterClosure']);
            $this->correct($env, $invoice['id'], ['mode' => 'cancel_replace', 'reasonCode' => 'wrong_recipient', 'externalNetTotal' => '300.00',
                'replacement' => ['externalNumber' => 'ER-C', 'externalDate' => '2026-11-12', 'externalNetTotal' => '300.00']]);
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->writeOff(['orderId' => $env['order'], 'amount' => '10.00', 'reasonText' => 'x'], $env['office']));
            $overview = $env['billing']->orderOverview($env['order'], $env['office']);
            $this->assertTrue($overview['closed'] && !$overview['permissions']['writeOff']);
            $this->assertSame($status, $env['pdo']->query("SELECT status FROM orders WHERE id = '" . $env['order'] . "'")->fetchColumn(), 'Kein automatischer Statuswechsel.');
        });
    }

    /** Altbestand (ungeprüft, als Altbestand abgeschlossen): nacherfasste Rechnung bleibt korrigierbar ohne Freigabe. */
    public function testLegacyOrder(): void
    {
        $this->withEnvironment(function (array $env): void {
            // Altbestand entsteht nur durch Migration 0065: deren Ergebnis hier nachstellen (Trigger kurz aussetzen).
            $pdo = $env['pdo'];
            $trigger = (string) $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'trigger' AND name = 'orders_billing_closure_update'")->fetchColumn();
            $pdo->exec('DROP TRIGGER orders_billing_closure_update');
            $pdo->prepare("UPDATE orders SET status = 'completed', billing_review_required = 1, billing_closed_at = '2026-12-31T00:00:00Z', billing_closure_kind = 'legacy' WHERE id = :id")->execute(['id' => $env['order']]);
            $pdo->exec($trigger);
            $invoice = $this->record($env, 'invoice', '800.00');
            $this->correct($env, $invoice['id'], ['mode' => 'cancel', 'reasonCode' => 'duplicate', 'releaseMode' => 'none', 'externalNetTotal' => '800.00']);
            $summary = $this->summary($env);
            $this->assertSame(['0.00', false], [$summary['invoicedNetTotal'], $summary['invoicedComplete']]);
        });
    }

    /** Rechte, deaktiviertes Modul, Beleg-PDF der Korrektur. */
    public function testPermissionsModuleAndFile(): void
    {
        $this->withEnvironment(function (array $env): void {
            $invoice = $this->record($env, 'invoice', '360.00');
            $this->assertThrows(AccessDeniedException::class, fn () => $env['billing']->correct($invoice['id'], ['mode' => 'cancel'], null, $env['max']));
            $this->assertThrows(AccessDeniedException::class, fn () => $env['billing']->detail($invoice['id'], $env['max']));
            $pdf = tempnam(sys_get_temp_dir(), 'calight-pdf');
            file_put_contents($pdf, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
            try {
                $result = $env['billing']->correct($invoice['id'], $this->defaults(['mode' => 'correct', 'reasonCode' => 'goodwill', 'releaseMode' => 'none', 'externalNetTotal' => '10.00']), ['path' => $pdf, 'name' => 'Gutschrift.pdf'], $env['office']);
            } finally {
                @unlink($pdf);
            }
            $credit = $env['billing']->detail($result['createdIds'][0], $env['office']);
            $this->assertSame(1, count($credit['files']));
            $this->assertSame('application/pdf', $env['billing']->file($credit['id'], $credit['files'][0]['id'], $env['office'])['mimeType']);
            $env['modules']->setEnabled('billing', false, true, $env['admin']);
            $this->assertThrows(OrderValidationException::class, fn () => $this->correct($env, $invoice['id'], ['mode' => 'correct', 'reasonCode' => 'goodwill', 'releaseMode' => 'none', 'externalNetTotal' => '10.00']));
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->writeOff(['orderId' => $env['order'], 'amount' => '1.00', 'reasonText' => 'x'], $env['office']));
            $this->assertSame('350.00', $this->summary($env)['invoicedNetTotal'], 'Bestehende Belege bleiben lesbar.');
        });
    }

    // -------------------------------------------------------------------------

    /**
     * Phase 5.3.1, Praxisfall ABR/RE 360 €: nachträglich vollständig zugeordnet → keine Warnung mehr –
     * einheitlich in Liste, Filter, Detail und Auftrag; teilweise mit offenem Betrag; Geldkorrektur ohne
     * Freigabe erzeugt keine fehlende Zuordnung; Leistungsnachweise je Rapport genau einmal.
     */
    public function testAssignmentStateIsEvaluatedCentrally(): void
    {
        $this->withEnvironment(function (array $env): void {
            $invoice = $this->record($env, 'invoice', '360.00');
            $report = $this->evaluatedReport($env);
            $item = $this->item($env, $report);
            $filtered = fn (): array => array_column($env['billing']->page(['issue' => 'unassigned'], $env['office'])['items'], 'id');
            $detail = $env['billing']->detail($invoice['id'], $env['office']);
            $this->assertSame(['none', '360.00', true], [$detail['assignment']['key'], $detail['assignment']['unassignedNetTotal'], $detail['allocation']['available']]);
            $this->assertSame([$invoice['id']], $filtered());

            $env['billing']->allocate($invoice['id'], ['items' => [['itemId' => $item['id'], 'quantity' => '2']], 'reason' => 'Teil 1'], $env['office']);
            $detail = $env['billing']->detail($invoice['id'], $env['office']);
            $this->assertSame(['partial', '240.00', '120.00', true], [$detail['assignment']['key'], $detail['assignment']['unassignedNetTotal'], $detail['assignment']['assignedNetTotal'], $detail['unassigned']]);
            $this->assertSame([$invoice['id']], $filtered(), 'Teilweise zugeordnet bleibt im Filter.');

            $env['billing']->allocate($invoice['id'], ['items' => [['itemId' => $item['id'], 'quantity' => '4']], 'reason' => 'Teil 2'], $env['office']);
            $detail = $env['billing']->detail($invoice['id'], $env['office']);
            $this->assertSame(['full', false, '0.00'], [$detail['assignment']['key'], $detail['unassigned'], $this->summary($env)['unassignedNetTotal']]);
            $this->assertSame([], $filtered(), 'Vollständig zugeordnet: kein Hinweis in der Liste.');
            $listed = $env['billing']->page([], $env['office'])['items'];
            $this->assertSame('full', $listed[array_search($invoice['id'], array_column($listed, 'id'), true)]['assignment']['key']);
            $this->assertSame(['360.00', '360.00', '0.00'], array_values($detail['assignmentSummary']));
            $this->assertSame([1, 2], [count($detail['evidence']), count($detail['evidence'][0]['entries'])], 'Rapport genau einmal mit beiden Zuordnungen.');
            $this->assertSame('360.00', $detail['evidence'][0]['total']);
            $this->assertSame([false, true], [$detail['allocation']['available'], $detail['allocation']['hint'] !== ''], 'Nichts mehr zuordenbar: Hinweis statt Fehler.');
            $this->assertTrue(!in_array('unassigned', array_column($this->summary($env)['state']['flags'], 'key'), true));

            // Geldkorrektur ohne Mengenfreigabe: Zuordnung bleibt vollständig.
            $this->correct($env, $invoice['id'], ['mode' => 'correct', 'reasonCode' => 'goodwill', 'releaseMode' => 'none', 'externalNetTotal' => '60.00']);
            $this->assertSame('full', $env['billing']->detail($invoice['id'], $env['office'])['assignment']['key']);
            $this->assertSame([], $filtered());

            // Aufheben einer Zuordnung: wieder teilweise.
            $entries = $env['billing']->detail($invoice['id'], $env['office'])['evidence'][0]['entries'];
            $index = array_search('4', array_map(static fn (array $e): string => rtrim(rtrim((string) $e['quantity'], '0'), '.'), $entries), true);
            $after = $env['billing']->reverseAllocation($invoice['id'], $entries[$index]['allocationId'], ['reason' => 'Falsch zugeordnet'], $env['office']);
            $this->assertSame(['partial', '240.00'], [$after['assignment']['key'], $after['assignment']['unassignedNetTotal']]);
            $reversed = array_values(array_filter($after['evidence'][0]['entries'], static fn (array $e): bool => !empty($e['reversed'])));
            $this->assertSame([$entries[$index]['allocationId']], array_column($reversed, 'allocationId'));

            // Abschläge benötigen keine Leistungszuordnung.
            $this->contract($env, '10000.00');
            $progress = $this->record($env, 'progress', '500.00');
            $this->assertSame('not_applicable', $env['billing']->detail($progress['id'], $env['office'])['assignment']['key']);
        });
    }

    /** Ersatzrechnung übernimmt die Zuordnung; ein Mehrbetrag erscheint als teilweise zugeordnet mit offenem Betrag. */
    public function testReplacementTakesOverAssignment(): void
    {
        $this->withEnvironment(function (array $env): void {
            $invoice = $this->record($env, 'invoice', '360.00');
            $report = $this->evaluatedReport($env);
            $item = $this->item($env, $report);
            $env['billing']->allocate($invoice['id'], ['items' => [['itemId' => $item['id'], 'quantity' => '6']], 'reason' => ''], $env['office']);
            $result = $this->correct($env, $invoice['id'], ['mode' => 'cancel_replace', 'reasonCode' => 'wrong_recipient', 'externalNetTotal' => '360.00',
                'replacement' => ['externalNumber' => 'ER-1', 'externalDate' => '2026-11-12', 'externalNetTotal' => '390.00']]);
            $replacement = $env['billing']->detail($result['createdIds'][1], $env['office']);
            $this->assertSame(['partial', '30.00'], [$replacement['assignment']['key'], $replacement['assignment']['unassignedNetTotal']]);
            $this->assertSame('not_applicable', $env['billing']->detail($invoice['id'], $env['office'])['assignment']['key'], 'Stornierter Beleg ohne Zuordnungshinweis.');
            $this->assertSame('0.000', $this->item($env, $report)['availableQuantity'], 'Keine zwischenzeitliche Verfügbarkeit, keine Doppelzuordnung.');
        });
    }

    /**
     * Phase 5.3.1: Rechnungsdifferenzen werden ausdrücklich eingeordnet. Nachlass → nicht offen;
     * Teilabrechnung → Rest bleibt offen, keine Mengenfreigabe; Rundung nur innerhalb der Toleranz;
     * Bestandsdifferenzen ohne Einordnung sind ungeklärt (nie pauschal Nachlass) und nachträglich einordenbar.
     */
    public function testDifferenceKindsDecideTheEffect(): void
    {
        // Eine vorbereitete Abrechnung (Rapport 6 h × 60 € = 360 €); Fehlversuche ändern nichts.
        $prepare = function (array $env): array {
            $report = $this->evaluatedReport($env);
            $draft = $env['billing']->fromWorkReports(['orderId' => $env['order'], 'reportIds' => [$report['id']]], $env['office']);
            $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
            $book = fn (array $extra): array => $env['billing']->book($prepared['id'], ['version' => $prepared['version'], 'externalNumber' => 'RE-D' . $this->counter,
                'externalDate' => '2026-11-02', 'externalNetTotal' => '300.00', 'confirm' => true] + $extra, null, $env['office']);
            return [$book, $report];
        };
        $this->withEnvironment(function (array $env) use ($prepare): void {
            $this->contract($env, '1000.00');
            [$book, $report] = $prepare($env);
            $this->assertThrows(OrderValidationException::class, fn () => $book([]), 'Unterschreitung ohne Einordnung.');
            $this->assertThrows(OrderValidationException::class, fn () => $book(['differenceKind' => 'rounding']), 'Rundung nur innerhalb der Toleranz.');
            $this->assertThrows(OrderValidationException::class, fn () => $book(['differenceKind' => 'other']), 'Sonstiges nur mit Begründung.');
            $this->assertThrows(OrderValidationException::class, fn () => $book(['differenceKind' => 'nachlass']), 'Unbekannte Einordnung.');
            $booked = $book(['differenceKind' => 'partial']);
            $summary = $this->summary($env);
            $this->assertSame(['300.00', '0.00', '60.00', '700.00'], [$summary['invoicedNetTotal'], $summary['reductionNetTotal'], $summary['openDifferenceNetTotal'], $summary['remainingContractNetTotal']]);
            $this->assertSame(['partial', false], [$booked['differenceKind'], $booked['unclassifiedDifference']]);
            $this->assertSame('0.000', $this->item($env, $report)['availableQuantity'], 'Keine automatische Mengenfreigabe.');
        });
        $this->withEnvironment(function (array $env) use ($prepare): void {
            $this->contract($env, '1000.00');
            [$book] = $prepare($env);
            $booked = $book(['differenceKind' => 'discount']);
            $summary = $this->summary($env);
            $this->assertSame(['300.00', '60.00', '640.00'], [$summary['invoicedNetTotal'], $summary['reductionNetTotal'], $summary['remainingContractNetTotal']], 'Nachlass nicht offen.');

            // Bestand: Unterschreitung ohne Einordnung bleibt offen und ist ungeklärt.
            $env['pdo']->prepare('UPDATE billings SET difference_kind = NULL WHERE id = :id')->execute(['id' => $booked['id']]);
            $summary = $this->summary($env);
            $this->assertSame(['0.00', '60.00', '700.00'], [$summary['reductionNetTotal'], $summary['unclassifiedDifferenceNetTotal'], $summary['remainingContractNetTotal']]);
            $this->assertTrue(in_array('unclassified', array_column($summary['state']['flags'], 'key'), true));
            $this->assertSame([$booked['id']], array_column($env['billing']->page(['issue' => 'unclassified'], $env['office'])['items'], 'id'));
            $detail = $env['billing']->detail($booked['id'], $env['office']);
            $this->assertTrue($detail['unclassifiedDifference'] && $detail['permissions']['classifyDifference']);
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->classifyDifference($booked['id'], ['version' => $detail['version'], 'differenceKind' => 'goodwill', 'reason' => ''], $env['office']));
            $this->assertThrows(BillingConflictException::class, fn () => $env['billing']->classifyDifference($booked['id'], ['version' => $detail['version'] - 1, 'differenceKind' => 'goodwill', 'reason' => 'Kulanz vereinbart'], $env['office']));
            $classified = $env['billing']->classifyDifference($booked['id'], ['version' => $detail['version'], 'differenceKind' => 'goodwill', 'reason' => 'Kulanz vereinbart'], $env['office']);
            $this->assertSame(['goodwill', 'Kulanz'], [$classified['differenceKind'], $classified['differenceKindLabel']]);
            $this->assertSame('Differenz eingeordnet', $classified['events'][0]['label']);
            $this->assertSame(['Einordnung der Differenz' => 'Nicht eingeordnet', 'Begründung der Differenz' => 'Preisnachlass'], $classified['events'][0]['before']);
            $this->assertSame(['60.00', '0.00', '640.00'], [$this->summary($env)['reductionNetTotal'], $this->summary($env)['unclassifiedDifferenceNetTotal'], $this->summary($env)['remainingContractNetTotal']]);
            $this->assertSame([], $env['billing']->page(['issue' => 'unclassified'], $env['office'])['items']);
        });
    }

    /**
     * Phase 5.3.1, Korrekturkette: 6 h × 60 € → Korrektur 120 € mit Freigabe 2 h → 2 h erneut abgerechnet →
     * Storno der Korrektur abgewiesen (sonst 8 h belastet). Ebenso bei Reservierung und Ausbuchung.
     */
    public function testCancellingReleasingCorrectionNeverOverbills(): void
    {
        foreach (['rebilled', 'reserved', 'waived'] as $variant) {
            $this->withEnvironment(function (array $env) use ($variant): void {
                [$invoice, $report] = $this->reportInvoice($env);
                $item = $this->item($env, $report);
                $credit = $this->correct($env, $invoice['id'], ['mode' => 'correct', 'reasonCode' => 'quantity_error', 'releaseMode' => 'partial',
                    'releases' => [['itemId' => $item['id'], 'quantity' => '2']], 'externalNetTotal' => '120.00']);
                $this->assertSame(['240.00', '2.000'], [$this->summary($env)['invoicedNetTotal'], $this->item($env, $report)['availableQuantity']]);
                if ($variant === 'waived') {
                    $env['billing']->writeOff(['orderId' => $env['order'], 'items' => [['itemId' => $item['id'], 'quantity' => '2']], 'reasonText' => 'Nicht berechnen'], $env['office']);
                } else {
                    $draft = $env['billing']->fromWorkReports(['orderId' => $env['order'], 'reportIds' => [$report['id']]], $env['office']);
                    $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
                    if ($variant === 'rebilled') {
                        $env['billing']->book($prepared['id'], ['version' => $prepared['version'], 'externalNumber' => 'RE-N' . (++$this->counter), 'externalDate' => '2026-11-20',
                            'externalNetTotal' => '120.00', 'confirm' => true], null, $env['office']);
                        $this->assertSame(['360.00', '0.000'], [$this->summary($env)['invoicedNetTotal'], $this->item($env, $report)['availableQuantity']]);
                    }
                }
                $cancel = ['mode' => 'cancel', 'reasonCode' => 'other', 'reasonText' => 'Korrektur falsch', 'releaseMode' => 'none', 'externalNetTotal' => '120.00'];
                $this->assertThrows(OrderValidationException::class, fn () => $this->correct($env, $credit['createdIds'][0], $cancel + ['dryRun' => true]), $variant . ': Vorschau weist ab.');
                $this->assertThrows(OrderValidationException::class, fn () => $this->correct($env, $credit['createdIds'][0], $cancel), $variant . ': Storno weist ab.');
                $this->assertSame(0, (int) $env['pdo']->query("SELECT COUNT(*) FROM billing_releases WHERE direction = 'rebill'")->fetchColumn());
            });
        }
        // Mehrstufige Kette, veraltete Vorschau.
        $this->withEnvironment(function (array $env): void {
            [$invoice] = $this->reportInvoice($env);
            $first = $this->correct($env, $invoice['id'], ['mode' => 'correct', 'reasonCode' => 'goodwill', 'releaseMode' => 'none', 'externalNetTotal' => '60.00', 'expectedRemaining' => '360.00']);
            $this->assertThrows(BillingConflictException::class, fn () => $this->correct($env, $invoice['id'], ['mode' => 'correct', 'reasonCode' => 'goodwill', 'releaseMode' => 'none',
                'externalNetTotal' => '10.00', 'expectedRemaining' => '360.00']), 'Veralteter Stand.');
            $this->correct($env, $first['createdIds'][0], ['mode' => 'cancel', 'reasonCode' => 'other', 'reasonText' => 'Irrtum', 'releaseMode' => 'none', 'externalNetTotal' => '60.00']);
            $this->correct($env, $invoice['id'], ['mode' => 'correct', 'reasonCode' => 'goodwill', 'releaseMode' => 'none', 'externalNetTotal' => '360.00', 'expectedRemaining' => '360.00']);
            $this->assertSame(['0.00', '360.00'], [$this->summary($env)['invoicedNetTotal'], $this->summary($env)['reductionNetTotal']]);
        });
    }

    /** Aufheben einer nachträglichen Zuordnung umgeht bei abgeschlossenem Auftrag nicht die Freigabesperre (Dienst und Datenbank). */
    public function testReversingAllocationIsBlockedWhenBillingIsClosed(): void
    {
        $this->withEnvironment(function (array $env): void {
            $invoice = $this->record($env, 'invoice', '360.00');
            $report = $this->evaluatedReport($env);
            $item = $this->item($env, $report);
            $allocated = $env['billing']->allocate($invoice['id'], ['items' => [['itemId' => $item['id'], 'quantity' => '6']], 'reason' => ''], $env['office']);
            $env['orders']->changeStatus($env['order'], 'in_progress', 'completed', true, $env['office']);
            $env['orders']->closeBilling($env['order'], 'complete', 'Abgerechnet', true, $env['office']);
            $detail = $env['billing']->detail($invoice['id'], $env['office']);
            $this->assertSame([false, false], [$detail['permissions']['reverseAllocation'], $detail['evidence'][0]['entries'][0]['canReverse']]);
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->reverseAllocation($invoice['id'], $allocated['allocations'][0]['id'], ['reason' => 'Falsch'], $env['office']));
            $this->assertThrows(PDOException::class, fn () => $env['pdo']->prepare("INSERT INTO billing_allocations (id, billing_id, order_id, work_report_id, work_report_billing_item_id, direction, reverses_allocation_id,
                quantity, unit_price, amount, reason, user_id, created_at) SELECT :id, billing_id, order_id, work_report_id, work_report_billing_item_id, 'reverse', id, quantity, unit_price, amount, 'x', user_id, created_at
                FROM billing_allocations WHERE id = :a")->execute(['id' => Uuid::v4(), 'a' => $allocated['allocations'][0]['id']]));
            $this->assertSame('0.000', $this->item($env, $report)['availableQuantity']);
        });
    }

    /** Ausbuchung: Begründung Pflicht, keine wirkungslose Ausbuchung (0 € ohne Leistung). */
    public function testWriteOffValidation(): void
    {
        $this->withEnvironment(function (array $env): void {
            $write = fn (array $input) => $env['billing']->writeOff($input + ['orderId' => $env['order']], $env['office']);
            $this->assertThrows(OrderValidationException::class, fn () => $write(['amount' => '10.00', 'reasonText' => '']));
            $this->assertThrows(OrderValidationException::class, fn () => $write(['reasonText' => 'Verzicht']));
            $this->assertThrows(OrderValidationException::class, fn () => $write(['amount' => '0.00', 'reasonText' => 'Verzicht']));
            $this->assertSame(0, (int) $env['pdo']->query("SELECT COUNT(*) FROM billings WHERE kind = 'write_off'")->fetchColumn());
        });
    }

    /** @param array<string,mixed> $fields @return array<string,mixed> */
    private function defaults(array $fields): array
    {
        return $fields + ['externalNumber' => 'K-' . (++$this->counter), 'externalDate' => '2026-11-10', 'confirm' => true];
    }

    /** @param array<string,mixed> $env @param array<string,mixed> $fields @return array<string,mixed> */
    private function correct(array $env, string $id, array $fields): array
    {
        return $env['billing']->correct($id, $this->defaults($fields), null, $env['office']);
    }

    /** @param array<string,mixed> $env @param array<string,mixed> $extra @return array<string,mixed> */
    private function record(array $env, string $kind, string $net, array $extra = []): array
    {
        return $env['billing']->record($extra + ['orderId' => $env['order'], 'kind' => $kind, 'externalNumber' => 'RE-' . (++$this->counter),
            'externalDate' => '2026-11-02', 'externalNetTotal' => $net, 'confirm' => true], null, $env['office']);
    }

    /** @param array<string,mixed> $env */
    private function contract(array $env, string $total): void
    {
        $env['pdo']->prepare('UPDATE orders SET original_net_total = :total WHERE id = :id')->execute(['total' => $total, 'id' => $env['order']]);
    }

    /** @param array<string,mixed> $env @return array<string,mixed> */
    private function summary(array $env): array
    {
        return $env['billing']->orderOverview($env['order'], $env['office'])['summary'];
    }

    /** @param array<string,mixed> $env @param array<string,mixed> $report @return array<string,mixed> */
    private function item(array $env, array $report): array
    {
        return $env['billing']->workReportBilling($report['id'], $env['office'])['items'][0];
    }

    /** Rapport 6 h × 60,00 € als vorbereitete und erfasste Rechnung (360,00 €). @param array<string,mixed> $env @return array{0:array<string,mixed>,1:array<string,mixed>} */
    private function reportInvoice(array $env): array
    {
        $report = $this->evaluatedReport($env);
        $draft = $env['billing']->fromWorkReports(['orderId' => $env['order'], 'reportIds' => [$report['id']]], $env['office']);
        $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
        $booked = $env['billing']->book($prepared['id'], ['version' => $prepared['version'], 'externalNumber' => 'RE-' . (++$this->counter), 'externalDate' => '2026-11-02',
            'externalNetTotal' => '360.00', 'confirm' => true], null, $env['office']);
        return [$booked, $report];
    }

    /** @param array<string,mixed> $env @return array<string,mixed> */
    private function evaluatedReport(array $env): array
    {
        $service = $env['reports'];
        $draft = $service->create(['orderId' => $env['order'], 'workDate' => '2026-10-30'], $env['office']);
        $saved = $service->update($draft['id'], [
            'version' => $draft['version'], 'workDate' => '2026-10-30', 'workDateTo' => '', 'contactPerson' => '', 'notes' => '',
            'description' => 'Messung', 'materials' => [],
            'labor' => [['employeeId' => $env['employee'], 'hours' => '6', 'workDate' => '2026-10-30', 'activity' => 'Messung']],
        ], $env['office']);
        $report = $service->submit($saved['id'], ['version' => $saved['version']], $env['office']);
        $billed = $service->saveBilling($report['id'], ['version' => $report['version'], 'items' => [
            ['type' => 'labor', 'description' => 'Arbeitszeit Monteur', 'quantity' => '6', 'unit' => 'h', 'unitPrice' => '60.00'],
        ]], $env['office']);
        return $service->process($report['id'], ['version' => $billed['version']], $env['office']);
    }

    /** @param callable(array<string,mixed>):void $test */
    private function withEnvironment(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-billing-correction-' . bin2hex(random_bytes(6));
        mkdir($tmp . '/documents', 0770, true);
        mkdir($tmp . '/offers', 0770, true);
        try {
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            self::useReleasedOrderVisibility($pdo);
            [$object, $customer] = self::objectAndCustomer($pdo, 'Testobjekt Korrektur', 'Testkunde Korrektur');
            $employee = Uuid::v4();
            $pdo->prepare("INSERT INTO employees(id,display_name,hourly_cost_rate,active,created_at,updated_at) VALUES(:id,'Monteur Test','40.0000',1,'2026-10-01T00:00:00Z','2026-10-01T00:00:00Z')")
                ->execute(['id' => $employee]);
            $offers = new OfferRepository($pdo);
            $validator = new OfferValidator();
            $calculator = new OfferCalculator(new PriceCalculator());
            $numbers = new NumberRangeRepository($pdo);
            $offerService = new OfferService($pdo, new ObjectLookupRepository($pdo), $offers, new OfferJsonStore($tmp . '/offers', $validator), $calculator, $numbers,
                new OfferPdfService($pdo, new DocumentSettingsRepository($pdo), $validator, $calculator));
            $orders = new OrderService($pdo, new OrderRepository($pdo), $offers, $offerService, $numbers);
            $order = (string) $orders->createRegie(['customerId' => $customer, 'objectId' => $object, 'title' => 'Korrekturtest', 'orderDate' => '2026-10-28'])['id'];
            $orders->changeStatus($order, 'open', 'in_progress');
            $modules = new ModuleService($pdo);
            $test([
                'pdo' => $pdo, 'orders' => $orders, 'order' => $order, 'customer' => $customer, 'employee' => $employee, 'modules' => $modules,
                'office' => $this->user($pdo, 'office'), 'max' => $this->user($pdo, 'technician'), 'admin' => $this->user($pdo, 'admin'),
                'reports' => new WorkReportService($pdo, new WorkReportRepository($pdo), new OrderRepository($pdo), $numbers, new PriceCalculator(), null, $orders),
                'billing' => new BillingService($pdo, new BillingRepository($pdo), $numbers, new AttachmentStore($tmp . '/documents'), $modules),
            ]);
        } finally {
            $pdo = null;
            $this->remove($tmp);
        }
    }

    /** @return array{id:string,role:string} */
    private function user(PDO $pdo, string $role): array
    {
        $id = Uuid::v4();
        $pdo->prepare("INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES(:id,:username,'hash',:name,:role,1,'2026-10-01T08:00:00Z','2026-10-01T08:00:00Z')")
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
