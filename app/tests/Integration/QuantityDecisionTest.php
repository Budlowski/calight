<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\BillingService;
use App\Application\MeasurementService;
use App\Application\ModuleService;
use App\Application\OfferPdfService;
use App\Application\OfferService;
use App\Application\OrderService;
use App\Application\QuantityDecisionService;
use App\Domain\Billing\BillingConflictException;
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
use App\Infrastructure\Persistence\MeasurementRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Infrastructure\Persistence\OfferJsonStore;
use App\Infrastructure\Persistence\OfferRepository;
use App\Infrastructure\Persistence\OrderRepository;
use App\Infrastructure\Persistence\ObjectLookupRepository;
use App\Infrastructure\Persistence\QuantityDecisionRepository;
use App\Security\AuthorizationPolicy;
use App\Support\Uuid;
use App\Tests\TestCase;
use PDO;
use PDOException;

/**
 * Phase 5.5.1: kaufmännische Mengenentscheidungen am Praxisfall „Elektro-Rohinstallation“
 * (docs/BILLING_MEASUREMENT_CONCEPT.md, Abschnitt 12). Ausschließlich Testdaten.
 *
 * Ausgangslage nach AM1 und AM2: Auftragswert 4.936,08 €, aufgemessen 4.949,14 €, innerhalb des
 * Vertrags 4.481,88 € (90,80 %), Mehrmengen 1.03 +18 Stk. (302,76 €) und 2.01 +50 m (164,50 €),
 * offen 1.04 60 m (355,80 €) und 2.04 20 m (98,40 €).
 */
final class QuantityDecisionTest extends TestCase
{
    private const POSITIONS = [
        '1.01' => ['Baustelleneinrichtung und Einmessen', '1.000', 'psch', '375.00', '1', ''],
        '1.02' => ['Installationsschlitze im Mauerwerk', '100.000', 'm', '9.65', '50', '50'],
        '1.03' => ['Unterputzdosen bohren und setzen', '54.000', 'Stk', '16.82', '30', '42'],
        '1.04' => ['Schutzrohr für Bodenstrecken', '80.000', 'm', '5.93', '20', ''],
        '2.01' => ['NYM-J 3×1,5 mm²', '300.000', 'm', '3.29', '350', ''],
        '2.02' => ['NYM-J 5×1,5 mm²', '60.000', 'm', '3.88', '', '60'],
        '2.03' => ['NYM-J 3×2,5 mm²', '140.000', 'm', '3.88', '', '140'],
        '2.04' => ['NYM-J 5×2,5 mm²', '20.000', 'm', '4.92', '', ''],
        '2.05' => ['Leitungen kennzeichnen und Rohinstallation dokumentieren', '1.000', 'psch', '352.00', '1', ''],
    ];

    /** Test 1: ohne Entscheidungen sind alle Mehrmengen ungeklärt; Prognose ohne Mehrmengen. */
    public function testNoDecisionsLeaveOverrunsUnclarified(): void
    {
        $this->withPractice(function (array $env): void {
            $totals = $this->totals($env);
            $this->assertSame('4936.08', $totals['contractValue']);
            $this->assertSame('4949.14', $totals['measuredValue']);
            $this->assertSame('0.00', $totals['recognizedOverrunValue']);
            $this->assertSame('467.26', $totals['unclarifiedOverrunValue']);
            $this->assertSame('4936.08', $totals['forecastValue']);
            $this->assertSame('467.26', $totals['possibleAdditionalValue']);
            $this->assertSame('90.80', $totals['valueProgress']);
            $this->assertSame('5403.34', $totals['technicalForecastValue']);
            $this->assertSame(2, $totals['commercialCounts']['overrun_unclarified']);
            $this->assertSame(2, $totals['commercialCounts']['open_undecided'], '1.04 und 2.04 mit offenem Rest ohne Entscheidung.');
        });
    }

    /** Test 2: beide Mehrmengen zum Vertragspreis anerkannt (Sammelaktion). */
    public function testBothOverrunsRecognized(): void
    {
        $this->withPractice(function (array $env): void {
            $view = $env['quantities']->overview($env['orderId'], $env['office']);
            $items = [];
            foreach (['1.03', '2.01'] as $number) {
                $items[] = ['key' => $env['keys'][$number], 'token' => $view['positions'][$env['keys'][$number]]['token']];
            }
            $preview = $env['quantities']->recognizeAll($env['orderId'], ['items' => $items, 'dryRun' => true], $env['office']);
            $this->assertSame('5403.34', $preview['impact']['after']['forecastValue']);
            $this->assertSame('4936.08', $this->totals($env)['forecastValue'], 'Probelauf speichert nichts.');
            $env['quantities']->recognizeAll($env['orderId'], ['items' => $items], $env['office']);
            $totals = $this->totals($env);
            $this->assertSame('467.26', $totals['recognizedOverrunValue']);
            $this->assertSame('0.00', $totals['unclarifiedOverrunValue']);
            $this->assertSame('5403.34', $totals['forecastValue']);
        });
    }

    /** Test 3: nur die Dosen (1.03) anerkannt. */
    public function testOnlyBoxesRecognized(): void
    {
        $this->withPractice(function (array $env): void {
            $this->decide($env, '1.03', 'contract_price', '18');
            $totals = $this->totals($env);
            $this->assertSame('302.76', $totals['recognizedOverrunValue']);
            $this->assertSame('164.50', $totals['unclarifiedOverrunValue']);
            $this->assertSame('5238.84', $totals['forecastValue']);
        });
    }

    /** Test 4: 2.01 zu 3,00 €/m (abweichender Preis mit Begründung). */
    public function testDeviatingPrice(): void
    {
        $this->withPractice(function (array $env): void {
            $this->assertThrows(OrderValidationException::class, fn () => $this->decide($env, '2.01', 'deviating_price', '50', ['unitPrice' => '3.00', 'reasonText' => '']));
            $this->decide($env, '1.03', 'contract_price', '18');
            $this->decide($env, '2.01', 'deviating_price', '50', ['unitPrice' => '3,00', 'reasonText' => 'Preisnachlass für Mehrlänge vereinbart']);
            $totals = $this->totals($env);
            $this->assertSame('452.76', $totals['recognizedOverrunValue']);
            $this->assertSame('5388.84', $totals['forecastValue']);
            $this->assertSame('150.00', $totals['recognizedDeviatingValue']);
        });
    }

    /** Test 5: Teilmengen mit unterschiedlichen Preisen; Summe nie über der Mehrmenge. */
    public function testPartialQuantitiesWithDifferentPrices(): void
    {
        $this->withPractice(function (array $env): void {
            $this->decide($env, '2.01', 'contract_price', '20');
            $this->decide($env, '2.01', 'deviating_price', '25', ['unitPrice' => '3.00', 'reasonText' => 'Teilmenge vereinbart']);
            $this->assertThrows(OrderValidationException::class, fn () => $this->decide($env, '2.01', 'contract_price', '5.001'));
            $this->decide($env, '2.01', 'pending', '5', ['reasonText' => 'Länge wird nachgemessen']);
            $entry = $this->entry($env, '2.01');
            $this->assertSame('0.000', $entry['unclarifiedQuantity']);
            $this->assertSame('5.000', $entry['deferredQuantity']);
            $totals = $this->totals($env);
            $this->assertSame('140.80', $totals['recognizedOverrunValue'], '20 × 3,29 + 25 × 3,00');
            $this->assertSame('16.45', $totals['deferredOverrunValue']);
            $this->assertSame(1, $totals['commercialCounts']['overrun_deferred']);
        });
    }

    /** Test 6: Anerkennung → Korrektur −20 → neue Leistung +20 ist wieder ungeklärt. */
    public function testCorrectionCutsDecisionAndNewPerformanceIsUnclarified(): void
    {
        $this->withPractice(function (array $env): void {
            $this->decide($env, '2.01', 'contract_price', '50');
            $this->complete($env, [['2.01', '-20']], $env['am1']);
            $entry = $this->entry($env, '2.01');
            $this->assertSame('30.000', $entry['recognizedContractQuantity'], 'Jüngste Entscheidung wird gekürzt.');
            $this->assertSame('20.000', $entry['decisions'][0]['cutQuantity']);
            $this->assertSame('0.000', $entry['unclarifiedQuantity']);
            $this->complete($env, [['2.01', '20']]);
            $entry = $this->entry($env, '2.01');
            $this->assertSame('30.000', $entry['recognizedContractQuantity']);
            $this->assertSame('20.000', $entry['unclarifiedQuantity'], 'Neue Leistung nach der Korrektur ist ungeklärt.');
            $this->assertSame('368.56', $this->totals($env)['unclarifiedOverrunValue'], '20 m × 3,29 (2.01) + 18 Stk. × 16,82 (1.03, unentschieden)');
        });
    }

    /** Test 7: ausdrückliche Gegenkorrektur stellt die gekürzte Anerkennung wieder her; „In Klärung“ wird zuerst gekürzt. */
    public function testCounterCorrectionRestoresCutDecision(): void
    {
        $this->withPractice(function (array $env): void {
            $this->decide($env, '2.01', 'contract_price', '40');
            $this->decide($env, '2.01', 'pending', '10', ['reasonText' => 'Rückfrage Bauleitung']);
            $this->complete($env, [['2.01', '-20']], $env['am1']);
            $entry = $this->entry($env, '2.01');
            $this->assertSame('0.000', $entry['deferredQuantity'], 'In Klärung wird zuerst gekürzt.');
            $this->assertSame('30.000', $entry['recognizedContractQuantity']);
            $this->complete($env, [['2.01', '20']], $env['am1']);
            $entry = $this->entry($env, '2.01');
            $this->assertSame('40.000', $entry['recognizedContractQuantity'], 'Gegenkorrektur: jüngste Kürzung zuerst wiederhergestellt.');
            $this->assertSame('10.000', $entry['deferredQuantity']);
            $this->assertSame('0.000', $entry['unclarifiedQuantity']);
        });
    }

    /** Test 8: Entfall von 1.04 (Rest) und 2.04 (ganz) bereinigt den Auftragswert. */
    public function testOmissionsAdjustContractValue(): void
    {
        $this->withPractice(function (array $env): void {
            $this->assertThrows(OrderValidationException::class, fn () => $this->decide($env, '1.04', 'position_omitted', null, ['kind' => 'shortfall', 'reasonText' => 'x']));
            $this->decide($env, '1.04', 'omitted', '60', ['kind' => 'shortfall', 'reasonText' => 'Bodenstrecken entfallen']);
            $this->decide($env, '2.04', 'position_omitted', null, ['kind' => 'shortfall', 'reasonText' => 'Herd entfällt']);
            $this->decide($env, '1.03', 'contract_price', '18');
            $this->decide($env, '2.01', 'contract_price', '50');
            $totals = $this->totals($env);
            $this->assertSame('454.20', $totals['omittedValue']);
            $this->assertSame('4481.88', $totals['adjustedContractValue']);
            $this->assertSame('4949.14', $totals['forecastValue']);
            $this->assertSame('100.00', $totals['adjustedValueProgress']);
            $this->assertSame('90.80', $totals['valueProgress'], 'Vertragsfortschritt bleibt auf den Vertragswert bezogen.');
            // Ändern der Mindermengenentscheidung löst die bisherige ab.
            $this->decide($env, '1.04', 'execute', null, ['kind' => 'shortfall']);
            $this->assertSame('98.40', $this->totals($env)['omittedValue']);
        });
    }

    /** Test 9: Wiederaufnahme entfallener Leistung verlangt Bestätigung und wird als neues Ereignis festgehalten. */
    public function testResumptionRequiresConfirmation(): void
    {
        $this->withPractice(function (array $env): void {
            $this->decide($env, '1.04', 'omitted', '60', ['kind' => 'shortfall', 'reasonText' => 'Bodenstrecken entfallen']);
            $draft = $this->draft($env, [['1.04', '10']]);
            $refused = $env['service']->complete($draft['id'], ['version' => $draft['version'], 'confirmOverrun' => true], $env['office']);
            $this->assertSame(false, $refused['completed']);
            $this->assertSame(['1.04'], array_column($refused['resumptions'], 'number'));
            $this->assertSame('50.000', $refused['resumptions'][0]['remainingQuantity']);
            $this->assertSame(true, $env['service']->complete($draft['id'], ['version' => $draft['version'], 'confirmOverrun' => true, 'confirmResumption' => true], $env['office'])['completed']);
            $entry = $this->entry($env, '1.04');
            $this->assertSame('50.000', $entry['shortfall']['quantity']);
            $this->assertSame([], $entry['conflicts']);
            $this->assertTrue(str_starts_with($entry['history'][count($entry['history']) - 1]['reason'], 'Wiederaufnahme bestätigt mit Aufmaß'));
            $this->assertSame('296.50', $this->totals($env)['omittedValue']);
        });
    }

    /** Test 10: Übertrag von 18 Stk. in einen angenommenen Nachtrag; keine Doppelzählung. */
    public function testTransferToAcceptedAddendum(): void
    {
        $this->withPractice(function (array $env): void {
            [$changeOrder, $node] = $this->changeOrder($env, 'Zusätzliche Unterputzdosen');
            $this->decide($env, '1.03', 'addendum', '18', ['changeOrderId' => $changeOrder, 'reasonText' => 'Zusätzliche Dosen im Gäste-WC']);
            $totals = $this->totals($env);
            $this->assertSame('302.76', $totals['pendingTransferValue']);
            $this->assertSame('4936.08', $totals['forecastValue'], 'Geplanter Übertrag zählt nicht in die Prognose.');
            $this->assertSame('draft', $this->entry($env, '1.03')['decisions'][0]['transferStatus']);

            $this->accept($env, $changeOrder);
            $this->assertSame('accepted_unlinked', $this->entry($env, '1.03')['decisions'][0]['transferStatus']);
            $addendumId = (string) $env['pdo']->query('SELECT id FROM order_addenda WHERE order_id = ' . $env['pdo']->quote($env['orderId']))->fetchColumn();
            $target = 'addendum:' . $addendumId . ':' . $node;
            $active = $this->entry($env, '1.03')['decisions'][0]['id'];
            $this->decide($env, '1.03', 'addendum', '18', ['supersedesId' => $active, 'addendumKey' => $target, 'reasonText' => 'Mit Nachtragsposition verknüpft']);

            $totals = $this->totals($env);
            $this->assertSame('5238.84', $totals['contractValue']);
            $this->assertSame('4784.64', $totals['withinValue']);
            $this->assertSame('91.33', $totals['valueProgress']);
            $this->assertSame('0.00', $totals['pendingTransferValue']);
            $this->assertSame('5238.84', $totals['forecastValue']);
            $this->assertSame('164.50', $totals['possibleAdditionalValue']);
            $this->assertSame('0.000', $this->entry($env, '1.03')['overrunQuantity']);
            $this->assertSame('72.000', $this->entry($env, '1.03')['measuredQuantity'], 'Physische Ausführung bleibt sichtbar.');
            $this->assertSame('18.000', $this->entry($env, $target, true)['effectiveQuantity']);
        });
    }

    /** Test 11: abgelehnter Nachtrag → Konflikt und erneute Entscheidung. */
    public function testRejectedAddendumRequiresNewDecision(): void
    {
        $this->withPractice(function (array $env): void {
            [$changeOrder] = $this->changeOrder($env, 'Zusätzliche Dosen', true);
            $this->decide($env, '1.03', 'addendum', '18', ['changeOrderId' => $changeOrder, 'reasonText' => 'Nachtrag eingereicht']);
            $env['offers']->changeStatus($changeOrder, 'submitted', 'rejected');
            $entry = $this->entry($env, '1.03');
            $this->assertSame(['transfer_rejected'], $entry['conflicts']);
            $this->assertSame('18.000', $entry['unclarifiedQuantity']);
            $this->assertSame(1, $this->totals($env)['commercialCounts']['conflict']);
            $this->decide($env, '1.03', 'contract_price', '18', ['supersedesId' => $entry['decisions'][0]['id']]);
            $entry = $this->entry($env, '1.03');
            $this->assertSame([], $entry['conflicts']);
            $this->assertSame('18.000', $entry['recognizedContractQuantity']);
            $this->assertSame('0.000', $entry['unclarifiedQuantity']);
        });
    }

    /** Test 12: „Nicht berechnen“ nutzt die Ausbuchung; Aufheben macht die Mehrmenge wieder ungeklärt. */
    public function testNotChargedAndReversal(): void
    {
        $this->withPractice(function (array $env): void {
            $this->decide($env, '2.01', 'not_charged', '50', ['reasonText' => 'Kulanz']);
            $entry = $this->entry($env, '2.01');
            $writeOff = (string) $entry['decisions'][0]['writeOffBillingId'];
            $this->assertSame('50.000', $entry['notChargedQuantity']);
            $this->assertSame('164.50', $this->totals($env)['notChargedOverrunValue']);
            $summary = $env['billing']->orderOverview($env['orderId'], $env['office'])['summary'];
            $this->assertSame('164.50', $summary['waivedNetTotal']);
            $this->assertSame('164.50', $summary['overrunWaivedNetTotal']);
            if ($summary['remainingContractNetTotal'] !== null) {
                $this->assertSame('4936.08', $summary['remainingContractNetTotal'], 'Nicht berechnete Mehrmenge mindert den Vertragswert nicht.');
            }
            $line = $env['pdo']->query('SELECT * FROM billing_lines WHERE billing_id = ' . $env['pdo']->quote($writeOff))->fetch();
            $this->assertSame(['position', 'not_charged', '50.000', $entry['decisions'][0]['id']], [$line['line_kind'], $line['effect'], $line['quantity'], $line['quantity_decision_id']]);
            $this->assertThrows(OrderValidationException::class, fn () => $this->decide($env, '2.01', 'contract_price', '50', ['supersedesId' => $entry['decisions'][0]['id']]));

            $env['billing']->reverseWriteOff($writeOff, ['reasonText' => 'Doch berechnen'], $env['office']);
            $entry = $this->entry($env, '2.01');
            $this->assertSame('0.000', $entry['notChargedQuantity']);
            $this->assertSame('50.000', $entry['unclarifiedQuantity']);
            $this->assertSame('withdrawn', $entry['history'][1]['decision']);
            $summary = $env['billing']->orderOverview($env['orderId'], $env['office'])['summary'];
            $this->assertSame('0.00', $summary['waivedNetTotal']);
        });
    }

    /** Test 13: ungültige Mengen, Doppelungen, veraltete Dialoge und Unveränderlichkeit. */
    public function testInvalidInputsDuplicatesAndStaleState(): void
    {
        $this->withPractice(function (array $env): void {
            foreach (['0', '-1', '1.0001', 'abc', '18.001'] as $quantity) {
                $this->assertThrows(OrderValidationException::class, fn () => $this->decide($env, '1.03', 'contract_price', $quantity));
            }
            $this->assertThrows(OrderValidationException::class, fn () => $this->decide($env, '1.03', 'pending', '1', ['reasonText' => '']));
            $this->assertThrows(OrderValidationException::class, fn () => $this->decide($env, '1.03', 'unknown', '1'));
            $this->assertThrows(OrderValidationException::class, fn () => $this->decide($env, '1.03', 'contract_price', '1', ['kind' => 'other']));
            $this->assertThrows(OrderValidationException::class, fn () => $env['quantities']->decide($env['orderId'], ['key' => 'order:x:y', 'kind' => 'overrun', 'decision' => 'contract_price', 'quantity' => '1'], $env['office']));
            $this->assertThrows(OrderValidationException::class, fn () => $this->decide($env, '1.04', 'contract_price', '1'), 'Ohne Mehrmenge keine Anerkennung.');

            $token = $env['quantities']->overview($env['orderId'], $env['office'])['positions'][$env['keys']['1.03']]['token'];
            $this->assertThrows(OrderValidationException::class, fn () => $env['quantities']->recognizeAll($env['orderId'], ['items' => [['key' => $env['keys']['1.03']], ['key' => $env['keys']['1.03']]]], $env['office']), 'Doppelte Auswahl.');
            $this->complete($env, [['1.03', '2']]);
            $this->assertThrows(BillingConflictException::class, fn () => $this->decide($env, '1.03', 'contract_price', '18', ['token' => $token]), 'Veralteter Dialog nach neuem Aufmaß.');

            $this->decide($env, '1.03', 'contract_price', '20');
            $first = $this->entry($env, '1.03')['decisions'][0]['id'];
            $this->decide($env, '1.03', 'pending', '20', ['supersedesId' => $first, 'reasonText' => 'Rückfrage']);
            $this->assertThrows(BillingConflictException::class, fn () => $this->decide($env, '1.03', 'contract_price', '20', ['supersedesId' => $first]), 'Bereits abgelöste Entscheidung.');
            $this->assertSame(2, (int) $env['pdo']->query("SELECT COUNT(*) FROM order_quantity_decisions")->fetchColumn());

            $message = '';
            try {
                $env['pdo']->exec("UPDATE order_quantity_decisions SET quantity = '1.000'");
            } catch (PDOException $exception) {
                $message = $exception->getMessage();
            }
            $this->assertTrue(str_contains($message, 'calight_quantity_decision_immutable'), 'Entscheidungen sind unveränderlich.');
        });
    }

    /** Test 14: kaufmännischer Abschluss – Sperre durch ungeklärte Mengen, danach keine Entscheidungen. */
    public function testClosureBlockedByUndecidedQuantitiesAndLockedAfterwards(): void
    {
        $this->withPractice(function (array $env): void {
            $env['orders']->changeStatus($env['orderId'], 'in_progress', 'completed', true, $env['office']);
            $this->assertThrows(OrderValidationException::class, fn () => $env['orders']->closeBilling($env['orderId'], 'complete', 'Abgerechnet', true, $env['office']));
            $this->decide($env, '1.03', 'pending', '18', ['reasonText' => 'Rückfrage']);
            $this->decide($env, '2.01', 'contract_price', '50');
            $this->assertThrows(OrderValidationException::class, fn () => $env['orders']->closeBilling($env['orderId'], 'complete', 'Abgerechnet', true, $env['office']), 'In Klärung sperrt.');
            $pending = $this->entry($env, '1.03')['decisions'][0]['id'];
            $this->decide($env, '1.03', 'contract_price', '18', ['supersedesId' => $pending]);
            $env['orders']->closeBilling($env['orderId'], 'complete', 'Abgerechnet', true, $env['office']);
            $this->assertThrows(OrderValidationException::class, fn () => $this->decide($env, '1.04', 'omitted', '60', ['kind' => 'shortfall', 'reasonText' => 'x']));
            $this->assertSame(false, $env['quantities']->overview($env['orderId'], $env['office'])['canDecide']);
        });
    }

    /** Test 15: Monteure sehen keine Werte und entscheiden nicht; deaktiviertes Modul sperrt Entscheidungen. */
    public function testTechnicianAndDisabledModule(): void
    {
        $this->withPractice(function (array $env): void {
            $this->assertThrows(AccessDeniedException::class, fn () => $env['quantities']->overview($env['orderId'], $env['technician']));
            $this->assertThrows(AccessDeniedException::class, fn () => $env['quantities']->decide($env['orderId'], ['key' => $env['keys']['1.03'], 'kind' => 'overrun', 'decision' => 'contract_price', 'quantity' => '18'], $env['technician']));
            $this->assertSame(['billing.write', 'commercial.read'], AuthorizationPolicy::required(new Request('POST', '/api/billings/order/x/quantity-decisions', [], [], [], '')));
            $this->assertSame(['billing.read', 'commercial.read'], AuthorizationPolicy::required(new Request('GET', '/api/billings/order/x/quantities', [], [], [], '')));

            $env['modules']->setEnabled('billing', false, true, $env['admin']);
            $this->assertThrows(OrderValidationException::class, fn () => $this->decide($env, '1.03', 'contract_price', '18'));
            $view = $env['quantities']->overview($env['orderId'], $env['office']);
            $this->assertSame(false, $view['canDecide']);
            $this->assertSame('467.26', $view['totals']['unclarifiedOverrunValue'], 'Lesen bleibt möglich.');
        });
    }

    /** Test 16: Altbestand – technisch bestätigte Mehrmengen gelten als ungeklärt; die Migration legt nichts an. */
    public function testLegacyOrdersStayUnclarified(): void
    {
        $this->withPractice(function (array $env): void {
            $this->assertSame(0, (int) $env['pdo']->query('SELECT COUNT(*) FROM order_quantity_decisions')->fetchColumn());
            $this->assertSame(2, (int) $env['pdo']->query('SELECT COUNT(*) FROM measurement_items WHERE overrun_confirmed = 1')->fetchColumn());
            $this->assertSame('467.26', $this->totals($env)['unclarifiedOverrunValue'], 'Technische Bestätigung ist keine kaufmännische Anerkennung.');
            $this->assertSame(0, (int) $env['pdo']->query('SELECT COUNT(*) FROM billing_lines WHERE quantity_decision_id IS NOT NULL')->fetchColumn());
        });
    }

    /** Test 17: Regression – technische Sicht, PDFs und gewöhnliche Ausbuchung unverändert. */
    public function testTechnicalViewAndOrdinaryWriteOffUnchanged(): void
    {
        $this->withPractice(function (array $env): void {
            $this->decide($env, '1.03', 'contract_price', '18');
            $technical = $env['service']->orderProgress($env['orderId'], $env['office'])['totals'];
            $this->assertSame('5403.34', $technical['forecastValue'], 'Ohne kaufmännische Sicht bleibt die bisherige Prognose.');
            $this->assertTrue(!isset($technical['commercial']));
            $env['billing']->writeOff(['orderId' => $env['orderId'], 'reasonText' => 'Kulanz', 'amount' => '100.00'], $env['office']);
            $summary = $env['billing']->orderOverview($env['orderId'], $env['office'])['summary'];
            $this->assertSame('100.00', $summary['waivedNetTotal']);
            $this->assertSame('0.00', $summary['overrunWaivedNetTotal']);
            if ($summary['remainingContractNetTotal'] !== null) {
                $this->assertSame('4836.08', $summary['remainingContractNetTotal']);
            }
        });
    }

    // -------------------------------------------------------------------------

    /** @param array<string,mixed> $env @return array<string,mixed> */
    private function totals(array $env): array
    {
        return $env['service']->orderProgress($env['orderId'], $env['office'], ['commercial' => true])['totals'];
    }

    /** @param array<string,mixed> $env @return array<string,mixed> */
    private function entry(array $env, string $number, bool $isKey = false): array
    {
        $key = $isKey ? $number : $env['keys'][$number];
        return $env['service']->quantityState($env['orderId'], $env['office'])['ledger'][$key] ?? throw new \RuntimeException('Kein Mengenstand: ' . $number);
    }

    /** @param array<string,mixed> $env @param array<string,mixed> $extra @return array<string,mixed> */
    private function decide(array $env, string $number, string $decision, ?string $quantity, array $extra = []): array
    {
        return $env['quantities']->decide($env['orderId'], $extra + ['key' => $env['keys'][$number], 'kind' => 'overrun', 'decision' => $decision, 'quantity' => $quantity,
            'reasonText' => 'Testentscheidung'], $env['office']);
    }

    /** @param array<string,mixed> $env @param list<array{0:string,1:string}> $items @return array<string,mixed> */
    private function draft(array $env, array $items, ?string $correctionOf = null): array
    {
        $draft = $env['service']->create($correctionOf !== null ? ['correctionOf' => $correctionOf] : ['orderId' => $env['orderId'], 'title' => 'Teilaufmaß', 'measurementDate' => '2026-12-18'], $env['office']);
        return $env['service']->update($draft['id'], ['version' => $draft['version'], 'title' => $draft['title'], 'measurementDate' => $draft['measurementDate'], 'notes' => '',
            'items' => array_map(fn (array $item): array => ['key' => $env['keys'][$item[0]], 'quantity' => $item[1]], $items)], $env['office']);
    }

    /** @param array<string,mixed> $env @param list<array{0:string,1:string}> $items */
    private function complete(array $env, array $items, ?string $correctionOf = null): void
    {
        $draft = $this->draft($env, $items, $correctionOf);
        $result = $env['service']->complete($draft['id'], ['version' => $draft['version'], 'confirmOverrun' => true], $env['office']);
        $this->assertSame(true, $result['completed']);
    }

    /**
     * Nachtrag mit einer Position „18 Stk. Unterputzdosen“ anlegen (Entwurf bzw. eingereicht).
     *
     * @param array<string,mixed> $env
     * @return array{0:string,1:string} Angebots-ID, Knoten-ID der Nachtragsposition
     */
    private function changeOrder(array $env, string $title, bool $submit = false): array
    {
        $created = $env['orders']->createChangeOrder($env['orderId'], $title);
        $loaded = $env['offers']->loadDraft($created['id']);
        $node = Uuid::v4();
        $loaded['offer']['nodes'] = [['id' => $node, 'type' => 'position', 'positionType' => 'normal', 'workStatus' => 'done', 'shortText' => 'Zusätzliche Unterputzdosen', 'longText' => '',
            'quantity' => '18.000', 'unit' => 'Stk', 'manualUnitPrice' => '16.82', 'components' => []]];
        $etag = $env['offers']->saveDraft($created['id'], $loaded['offer'], $loaded['etag']);
        if ($submit) {
            $env['offers']->submitOffer($created['id'], $etag, null, '2026-12-18', true);
        }
        $env['etags'][$created['id']] = $etag;
        return [$created['id'], $node];
    }

    /** @param array<string,mixed> $env */
    private function accept(array $env, string $changeOrder): void
    {
        $loaded = $env['offers']->loadDraft($changeOrder);
        $env['offers']->submitOffer($changeOrder, $loaded['etag'], null, '2026-12-18', true);
        $env['orders']->acceptChangeOrder($changeOrder, 'submitted');
    }

    /** @param callable(array<string,mixed>):void $test */
    private function withPractice(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-quantities-' . bin2hex(random_bytes(6));
        mkdir($tmp, 0770, true);
        try {
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            self::useReleasedOrderVisibility($pdo);
            $now = '2026-12-01T08:00:00Z';
            $customer = Uuid::v4();
            self::insertCustomer($pdo, ['id' => $customer, 'customer_number' => 'K-TEST', 'customer_type' => 'company', 'company_name' => 'Testkunde Mengen']);
            $office = $this->user($pdo, 'office', $now);
            $technician = $this->user($pdo, 'technician', $now);
            $admin = $this->user($pdo, 'admin', $now);

            $offers = new OfferRepository($pdo);
            $validator = new OfferValidator();
            $calculator = new OfferCalculator(new PriceCalculator());
            $numbers = new NumberRangeRepository($pdo);
            $offerService = new OfferService($pdo, new ObjectLookupRepository($pdo), $offers, new OfferJsonStore($tmp . '/offers', $validator), $calculator, $numbers,
                new OfferPdfService($pdo, new DocumentSettingsRepository($pdo), $validator, $calculator));
            $decisions = new QuantityDecisionRepository($pdo);
            $measurements = new MeasurementService($pdo, new MeasurementRepository($pdo), new OrderRepository($pdo), $numbers, new \App\Domain\Order\OrderBasisPositions(), $decisions);
            $orders = new OrderService($pdo, new OrderRepository($pdo), $offers, $offerService, $numbers, $measurements);
            $modules = new ModuleService($pdo);
            $billing = new BillingService($pdo, new BillingRepository($pdo), $numbers, new AttachmentStore($tmp . '/documents'), $modules);

            $ids = [];
            $nodes = [];
            foreach (['1' => 'Vorarbeiten und Schlitze', '2' => 'Leitungen'] as $titleNumber => $titleName) {
                $children = [];
                foreach (self::POSITIONS as $number => [$text, $quantity, $unit, $price]) {
                    if (str_starts_with($number, $titleNumber . '.')) {
                        $ids[$number] = Uuid::v4();
                        $children[] = ['id' => $ids[$number], 'type' => 'position', 'positionType' => 'normal', 'shortText' => $text, 'longText' => '',
                            'quantity' => $quantity, 'unit' => $unit, 'manualUnitPrice' => $price, 'components' => []];
                    }
                }
                $nodes[] = ['id' => Uuid::v4(), 'type' => 'title', 'name' => $titleName, 'description' => '', 'children' => $children];
            }
            $offerId = $offerService->createDraft(null, 'Elektro-Rohinstallation für ein Einfamilienhaus', $customer);
            $loaded = $offerService->loadDraft($offerId);
            $document = $loaded['offer'];
            $document['nodes'] = $nodes;
            $etag = $offerService->saveDraft($offerId, $document, $loaded['etag']);
            $offerService->submitOffer($offerId, $etag, null, '2026-11-30', true);
            $offerService->changeStatus($offerId, 'submitted', 'commissioned');
            $order = $orders->createFromOffer($offerId);
            $keys = array_map(static fn (string $id): string => 'order:' . $order['id'] . ':' . $id, $ids);

            $env = ['pdo' => $pdo, 'service' => $measurements, 'orders' => $orders, 'offers' => $offerService, 'billing' => $billing, 'modules' => $modules,
                'quantities' => new QuantityDecisionService($pdo, $decisions, $measurements, $billing, $modules),
                'orderId' => (string) $order['id'], 'office' => $office, 'technician' => $technician, 'admin' => $admin, 'keys' => $keys, 'etags' => []];
            // AM1 und AM2 des Praxisfalls (technische Mehrmengenbestätigung wie bisher).
            foreach ([4 => '2026-12-10', 5 => '2026-12-17'] as $column => $date) {
                $draft = $measurements->create(['orderId' => $order['id'], 'title' => 'Teilaufmaß', 'measurementDate' => $date], $office);
                $items = [];
                foreach (self::POSITIONS as $number => $row) {
                    if ($row[$column] !== '') {
                        $items[] = ['key' => $keys[$number], 'quantity' => $row[$column]];
                    }
                }
                $draft = $measurements->update($draft['id'], ['version' => $draft['version'], 'title' => $draft['title'], 'measurementDate' => $date, 'notes' => '', 'items' => $items], $office);
                $completed = $measurements->complete($draft['id'], ['version' => $draft['version'], 'confirmOverrun' => true], $office);
                $env[$column === 4 ? 'am1' : 'am2'] = (string) $completed['measurement']['id'];
            }
            $test($env);
        } finally {
            $this->remove($tmp);
        }
    }

    /** @return array{id:string,role:string} */
    private function user(PDO $pdo, string $role, string $now): array
    {
        $id = Uuid::v4();
        $pdo->prepare('INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES(:id,:username,\'hash\',:name,:role,1,:now,:now)')
            ->execute(['id' => $id, 'username' => $role . '-' . substr($id, 0, 8), 'name' => ucfirst($role), 'role' => $role, 'now' => $now]);
        return ['id' => $id, 'role' => $role];
    }

    private function remove(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $child = $path . '/' . $item;
            is_dir($child) ? $this->remove($child) : unlink($child);
        }
        rmdir($path);
    }
}
