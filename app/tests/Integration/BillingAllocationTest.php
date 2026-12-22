<?php

declare(strict_types=1);

namespace App\Tests\Integration;

require_once __DIR__ . '/MeasurementPractice.php';

use App\Domain\Billing\BillingConflictException;
use App\Domain\Order\OrderValidationException;
use App\Http\AccessDeniedException;
use App\Tests\TestCase;
use PDOException;

/**
 * Phase 5.5.4: nachträgliche Leistungszuordnung (Aufmaße, Rapporte, gemischt) zu erfassten Rechnungen,
 * bewusster Abschluss der Zuordnung und Zusammenspiel mit Korrekturen, Freigaben und Prognose
 * (Praxisfall „Elektro-Rohinstallation“, ausschließlich Testdaten). Szenarien A–Z der Phasenbeschreibung.
 */
final class BillingAllocationTest extends TestCase
{
    use MeasurementPractice;

    /** A, Q, T: Rechnung ohne Zuordnung; vorbereitete Rechnungen, Abschläge und Monteure können nicht zuordnen. */
    public function testUnassignedInvoiceAndRejectedTargets(): void
    {
        $this->withPractice(function (array $env): void {
            $invoice = $this->recordInvoice($env, 'RE-A', '2300.00');
            $this->assertSame('none', $env['billing']->detail($invoice, $env['office'])['assignment']['key']);
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $am2 = $this->rootOf($view, '2026-12-17');
            // Ohne Mengenentscheidung: AM2 ohne die ungeklärte Mehrmenge 1.03 (1.964,94 − 302,76 = 1.662,18 €).
            $available = $this->measurementState($view, $am2)['availableValue'];
            $this->assertSame('1662.18', $available);

            // T: Monteure dürfen nicht zuordnen.
            $this->assertThrows(AccessDeniedException::class, fn () => $env['billing']->allocate($invoice, ['positions' => $this->items($view, $am2), 'confirm' => true], $env['technician']));
            // Vorbereitete Rechnung: trägt ihre Leistungen selbst.
            $am1 = $this->rootOf($view, '2026-12-10');
            $prepared = $this->bookPositions($env, $this->items($view, $am1), 'RE-A1', null);
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->allocate($prepared, ['positions' => $this->items($view, $am2), 'confirm' => true], $env['office']));
            // Q: Abschläge werden nicht mit Leistungen belegt (D11 bleibt kumulativ, kein automatischer Verbrauch).
            $progress = $env['billing']->record(['orderId' => $env['orderId'], 'kind' => 'progress', 'externalNumber' => 'AB-1', 'externalDate' => '2026-12-21',
                'externalNetTotal' => '1000.00', 'confirm' => true], null, $env['office']);
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->allocate((string) $progress['id'], ['positions' => $this->items($view, $am2), 'confirm' => true], $env['office']));
            $this->assertSame($available, $this->measurementState($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am2)['availableValue']);
        });
    }

    /**
     * B–G, Y: AM2 (1.964,94 €) und Rapport (350 €) einer Rechnung über 2.300 € zuordnen; Abweichung −14,94 € als
     * Nachlass bestätigen. Prognose 5.753,34 → 5.738,40 €; offene Zuordnung ändert die Prognose nicht dauerhaft.
     */
    public function testMixedAllocationWithConfirmedDifference(): void
    {
        $this->withPractice(function (array $env): void {
            $this->recognize($env, ['1.03', '2.01']);
            $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
            $report = $this->evaluatedReport($env, '2026-12-21', [['Arbeitszeit Monteur', '5', 'h', '60.00'], ['Zusätzliche Schalterdosen', '10', 'Stk', '5.00']]);
            $this->assertSame('5753.34', $this->forecast($env));
            $invoice = $this->recordInvoice($env, 'RE202612005', '2300.00');
            $this->assertSame('5753.34', $this->forecast($env), 'Rechnung ohne Zuordnung ändert die Prognose nicht.');

            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $am2 = $this->rootOf($view, '2026-12-17');
            $detail = $env['billing']->allocate($invoice, ['positions' => $this->items($view, $am2), 'reportIds' => [$report['id']], 'confirm' => true], $env['office']);
            $this->assertSame('2314.94', $detail['assignmentSummary']['assignedNetTotal']);
            $this->assertSame('-14.94', $detail['assignment']['differenceNetTotal']);
            $this->assertSame(false, $detail['assignment']['completed']);
            $this->assertSame('5753.34', $this->forecast($env), 'Unbestätigte Abweichung ist nicht eingeordnet und mindert nichts.');

            // C: Mengen sind sofort verbraucht – Aufmaß und Rapport nicht mehr verfügbar.
            $after = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $this->assertSame('0.00', $this->measurementState($after, $am2)['availableValue']);
            $this->assertSame('0.00', $env['billing']->orderWorkReports($env['orderId'], $env['office'])['totals']['availableAmount']);
            $evidence = $detail['measurementEvidence'];
            $this->assertSame(['allocation'], array_values(array_unique(array_column($evidence, 'assignment'))));
            $this->assertSame('1964.94', $evidence[0]['amount']);

            // G: Abschluss mit Einordnung „Preisnachlass“.
            $this->assertThrows(OrderValidationException::class, fn () => $this->completeAssignment($env, $invoice, []));
            $done = $this->completeAssignment($env, $invoice, ['differenceKind' => 'discount', 'differenceReason' => 'Rundung auf Pauschalbetrag']);
            $this->assertSame('full', $done['assignment']['key']);
            $this->assertSame(true, $done['assignment']['completed']);
            $this->assertSame('5738.40', $this->forecast($env));
            $this->assertSame('14.94', (string) $env['billing']->orderOverview($env['orderId'], $env['office'])['forecast']['deductionValue']);
            // Abgeschlossen: keine weitere Zuordnung ohne Wiederöffnen.
            $am3 = $this->rootOf($after, '2026-12-20');
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->allocate($invoice, ['positions' => $this->items($after, $am3), 'confirm' => true], $env['office']));

            // Wieder öffnen: Einordnung entfällt, Prognose wie vorher; der Verlauf bleibt erhalten.
            $reopened = $env['billing']->completeAssignment($invoice, ['complete' => false, 'reason' => 'Nachtrag prüfen', 'version' => $done['version']], $env['office']);
            $this->assertSame(false, $reopened['assignment']['completed']);
            $this->assertSame('5753.34', $this->forecast($env));
            $this->assertSame(2, (int) $env['pdo']->query("SELECT COUNT(*) FROM billing_events WHERE billing_id = '" . $invoice . "' AND action = 'reference_corrected'")->fetchColumn());
        });
    }

    /** H, Z: unvollständige Zuordnung, später ergänzt und abgeschlossen; Teilmengen mit Rundung. */
    public function testIncompleteAllocationCompletedLater(): void
    {
        $this->withPractice(function (array $env): void {
            $invoice = $this->recordInvoice($env, 'RE-H', '1000.00');
            $before = $this->forecast($env);
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $key = $env['keys']['1.02'];
            $segment = $this->segmentOf($view, $this->rootOf($view, '2026-12-10'), $key);
            // Z: 33,333 m × 9,65 € = 321,66 € (kaufmännisch gerundet).
            $detail = $env['billing']->allocate($invoice, ['positions' => [['segment' => $segment, 'quantity' => '33.333']], 'confirm' => true], $env['office']);
            $this->assertSame('partial', $detail['assignment']['key']);
            $this->assertSame('321.66', $detail['assignmentSummary']['assignedNetTotal']);
            $this->assertSame($before, $this->forecast($env), 'Teilweise Zuordnung ändert die Prognose nicht.');
            // Ergänzen: Rest des Segments (16,667 m = 160,84 €).
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $detail = $env['billing']->allocate($invoice, ['positions' => [['segment' => $segment, 'quantity' => '16.667']], 'confirm' => true], $env['office']);
            $this->assertSame('482.50', $detail['assignmentSummary']['assignedNetTotal'], 'Mehrere Teilzuordnungen ergeben exakt den Positionswert.');
            $this->assertSame('0.000', $this->segmentAvailable($env, $segment));
            // Bewusster Abschluss mit Mehrbetrag: der Rechnungsbetrag übersteigt die Leistung (517,50 € zusätzlicher Erlös).
            $done = $this->completeAssignment($env, $invoice, []);
            $this->assertSame('full', $done['assignment']['key']);
            $this->assertSame(self::plus($before, '517.50'), $this->forecast($env));
        });
    }

    /** A2: Abschluss ohne zugeordnete Leistung = „keine Leistungszuordnung erforderlich“. */
    public function testCompletionWithoutServicesIsNotRequired(): void
    {
        $this->withPractice(function (array $env): void {
            $invoice = $this->recordInvoice($env, 'RE-NR', '250.00');
            $done = $this->completeAssignment($env, $invoice, []);
            $this->assertSame('not_required', $done['assignment']['key']);
            $this->assertSame(0, (int) $env['billing']->orderOverview($env['orderId'], $env['office'])['summary']['counts']['unassigned']);
        });
    }

    /** I, J, K, L: aufheben und erneut abrechnen; keine Doppelnutzung zwischen Abrechnung, Entwürfen und Zuordnung. */
    public function testReverseAndNoDoubleUse(): void
    {
        $this->withPractice(function (array $env): void {
            $invoice = $this->recordInvoice($env, 'RE-I', '2000.00');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $am2 = $this->rootOf($view, '2026-12-17');
            $items = $this->items($view, $am2);
            $env['billing']->allocate($invoice, ['positions' => $items, 'confirm' => true], $env['office']);

            // J: dieselben Mengen weder erneut zuordnen noch regulär abrechnen.
            $other = $this->recordInvoice($env, 'RE-J', '500.00');
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->allocate($other, ['positions' => $items, 'confirm' => true], $env['office']));
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $items], $env['office']));

            // L: reservierte Mengen (vorbereitete Abrechnung) sind nicht zuordenbar; Entwürfe reservieren nichts.
            $am1 = $this->rootOf($view, '2026-12-10');
            $reserved = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $this->items($view, $am1)], $env['office']);
            $env['billing']->prepare($reserved['id'], ['version' => $reserved['version'], 'confirm' => true], $env['office']);
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->allocate($other, ['positions' => $this->items($view, $am1), 'confirm' => true], $env['office']));

            // I: eine Zuordnung begründet aufheben – die Menge wird wieder abrechenbar; zweimal aufheben ist unmöglich.
            $allocation = (string) $env['pdo']->query("SELECT id FROM billing_position_allocations WHERE billing_id = '" . $invoice . "' AND direction = 'allocate' ORDER BY amount DESC LIMIT 1")->fetchColumn();
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->reverseAllocation($invoice, $allocation, ['reason' => ''], $env['office']));
            $env['billing']->reverseAllocation($invoice, $allocation, ['reason' => 'Falsche Rechnung'], $env['office']);
            // Zweites Aufheben ist ein veralteter Stand (Konflikt), wie bei Rapportzuordnungen (WorkReportBillingTest).
            $this->assertThrows(BillingConflictException::class, fn () => $env['billing']->reverseAllocation($invoice, $allocation, ['reason' => 'Nochmals'], $env['office']));
            $free = $this->items($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am2);
            $this->assertSame(1, count($free));
            // Erneut zuordnen (auf eine andere Rechnung) und damit wieder gebunden.
            $env['billing']->allocate($other, ['positions' => $free, 'confirm' => true], $env['office']);
            $this->assertSame([], $this->items($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am2));
            // Datenbankgrenze: direkte Doppelzuordnung scheitert auch ohne Anwendungslogik.
            $this->assertThrows(PDOException::class, fn () => $env['pdo']->exec("INSERT INTO billing_position_allocations (id, billing_id, order_id, target_source_type, target_source_id, target_node_id,
                pricing_basis, measurement_id, direction, quantity, unit_price, amount, user_id, created_at)
                SELECT 'dup', billing_id, order_id, target_source_type, target_source_id, target_node_id, pricing_basis, measurement_id, 'allocate', quantity, unit_price, amount, user_id, created_at
                FROM billing_position_allocations WHERE billing_id = '" . $other . "' AND direction = 'allocate' LIMIT 1"));
        });
    }

    /** M, N, O, P: Korrekturen an einer nachträglich zugeordneten Rechnung sehen die zugeordneten Mengen. */
    public function testCorrectionsSeeAllocatedQuantities(): void
    {
        $this->withPractice(function (array $env): void {
            $report = $this->evaluatedReport($env, '2026-12-21', [['Arbeitszeit Monteur', '5', 'h', '60.00'], ['Zusätzliche Schalterdosen', '10', 'Stk', '5.00']]);
            $invoice = $this->recordInvoice($env, 'RE-M', '2300.00');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $am2 = $this->rootOf($view, '2026-12-17');
            $env['billing']->allocate($invoice, ['positions' => $this->items($view, $am2), 'reportIds' => [$report['id']], 'confirm' => true], $env['office']);

            // M + O: 20 m von 1.02 gezielt aus AM2 freigeben (13.3), Gutschrift 193,00 €; danach erneut abrechnen.
            $group = $this->group($env, $invoice, $env['keys']['1.02']);
            $this->assertSame('50.000', $group['releasableQuantity']);
            $this->assertSame(1, count($group['shares']));
            $credit = $this->correct($env, $invoice, ['mode' => 'correct', 'reasonCode' => 'quantity_error', 'releaseMode' => 'partial', 'externalNetTotal' => '193.00',
                'releases' => [['itemId' => $group['itemId'], 'quantity' => '20', 'measurementId' => $am2]]]);
            $this->assertSame('193.00', $credit['impact']['releasedValue']);
            $this->assertSame('30.000', $this->group($env, $invoice, $env['keys']['1.02'])['releasableQuantity']);
            // Gezielte Freigabe aus einem nicht beteiligten Aufmaß wird abgelehnt.
            $am1 = $this->rootOf($view, '2026-12-10');
            $this->assertThrows(OrderValidationException::class, fn () => $this->correct($env, $invoice, ['mode' => 'correct', 'reasonCode' => 'quantity_error', 'releaseMode' => 'partial',
                'externalNetTotal' => '9.65', 'releases' => [['itemId' => $group['itemId'], 'quantity' => '1', 'measurementId' => $am1]]]));
            $rebill = $env['billing']->draftFromReleases($credit['createdIds'][0], $env['office']);
            $this->assertSame('193.00', $rebill['draftNetTotal']);

            // P: Storno der Gutschrift ist nicht möglich, solange die Freigabe erneut reserviert (vorbereitet) ist.
            $prepared = $env['billing']->prepare($rebill['id'], ['version' => $rebill['version'], 'confirm' => true], $env['office']);
            $this->assertThrows(OrderValidationException::class, fn () => $this->correct($env, $credit['createdIds'][0], ['mode' => 'cancel', 'reasonCode' => 'other', 'reasonText' => 'Irrtum', 'externalNetTotal' => '193.00']));
            $env['billing']->discard($rebill['id'], ['version' => $prepared['version'], 'reason' => 'Test'], $env['office']);
            $this->correct($env, $credit['createdIds'][0], ['mode' => 'cancel', 'reasonCode' => 'other', 'reasonText' => 'Irrtum', 'externalNetTotal' => '193.00']);
            $this->assertSame('50.000', $this->group($env, $invoice, $env['keys']['1.02'])['releasableQuantity'], 'Storno der Korrektur bindet die Freigabe wieder.');

            // N: Vollstorno der gemischt zugeordneten Rechnung gibt Aufmaß- und Rapportleistungen frei.
            $storno = $this->correct($env, $invoice, ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'full', 'externalNetTotal' => '2300.00']);
            $this->assertSame('2012.18', $storno['impact']['releasedValue'], 'AM2 ohne ungeklärte Mehrmenge 1.662,18 € + Rapport 350,00 €.');
            $this->assertSame('1662.18', $this->measurementState($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am2)['availableValue']);
            $this->assertSame('350.00', $env['billing']->orderWorkReports($env['orderId'], $env['office'])['totals']['availableAmount']);
        });
    }

    /** 13.2: Stornieren und Ersetzen überträgt Aufmaß- und Rapportzuordnungen ohne Zwischenfreigabe auf die Ersatzrechnung. */
    public function testCancelReplaceTransfersAllocations(): void
    {
        $this->withPractice(function (array $env): void {
            $report = $this->evaluatedReport($env, '2026-12-21', [['Arbeitszeit Monteur', '5', 'h', '60.00'], ['Zusätzliche Schalterdosen', '10', 'Stk', '5.00']]);
            $invoice = $this->recordInvoice($env, 'RE-R', '2300.00');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $am2 = $this->rootOf($view, '2026-12-17');
            $assigned = $env['billing']->allocate($invoice, ['positions' => $this->items($view, $am2), 'reportIds' => [$report['id']], 'confirm' => true], $env['office'])['assignmentSummary']['assignedNetTotal'];
            $this->assertSame('2012.18', $assigned);
            $forecast = $this->forecast($env);
            $result = $this->correct($env, $invoice, ['mode' => 'cancel_replace', 'reasonCode' => 'reissue', 'externalNetTotal' => '2300.00',
                'replacement' => ['externalNumber' => 'RE-R2', 'externalDate' => '2026-12-22', 'externalNetTotal' => '2314.94']]);
            $replacement = (string) end($result['createdIds']);
            $detail = $env['billing']->detail($replacement, $env['office']);
            $this->assertSame($assigned, $detail['assignmentSummary']['assignedNetTotal']);
            $this->assertSame('0.00', $this->measurementState($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am2)['availableValue']);
            $this->assertSame('0.00', $env['billing']->orderWorkReports($env['orderId'], $env['office'])['totals']['availableAmount']);
            $this->assertSame($forecast, $this->forecast($env));
        });
    }

    /** U, V, W: abgeschlossener Auftrag, veraltete Version, anerkannte Mehrmengen und Vertragsleistungen. */
    public function testClosedOrderConcurrencyAndOverruns(): void
    {
        $this->withPractice(function (array $env): void {
            $this->recognize($env, ['1.03', '2.01']);
            $invoice = $this->recordInvoice($env, 'RE-W', '3000.00');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $am1 = $this->rootOf($view, '2026-12-10');
            // W: AM1 inkl. anerkannter Mehrmenge 2.01 (50 m) zuordnen.
            $detail = $env['billing']->allocate($invoice, ['positions' => $this->items($view, $am1), 'confirm' => true], $env['office']);
            $this->assertSame('2984.20', $detail['assignmentSummary']['assignedNetTotal']);
            // V: veraltete Version beim Abschluss.
            $this->assertThrows(BillingConflictException::class, fn () => $env['billing']->completeAssignment($invoice, ['complete' => true, 'version' => $detail['version'] - 1], $env['office']));
            // U: kaufmännisch abgeschlossener Auftrag – keine Aufhebung von Zuordnungen.
            if ($env['orders']->detail($env['orderId'])['status'] === 'open') {
                $env['orders']->changeStatus($env['orderId'], 'open', 'in_progress');
            }
            $env['orders']->changeStatus($env['orderId'], 'in_progress', 'completed', true, $env['office']);
            // Phase 5.5.5: offene Zuordnung und noch abrechenbare Aufmaße sperren den kaufmännischen Abschluss.
            $check = $env['orders']->closureCheck($env['orderId'], $env['office']);
            $this->assertSame(['billable', 'unassigned'], array_column($check['blockers'], 'key'));
            $this->assertThrows(OrderValidationException::class, fn () => $env['orders']->closeBilling($env['orderId'], 'complete', 'Abgerechnet', true, $env['office']));
            $this->completeAssignment($env, $invoice, ['reason' => 'Rest als Mehrerlös']);
            $rest = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $this->bookPositions($env, $this->allAvailable($rest), 'RE-W2', null);
            $this->assertSame([], $env['orders']->closureCheck($env['orderId'], $env['office'])['blockers']);
            $env['orders']->closeBilling($env['orderId'], 'complete', 'Abgerechnet', true, $env['office']);
            $allocation = (string) $env['pdo']->query("SELECT id FROM billing_position_allocations WHERE billing_id = '" . $invoice . "' LIMIT 1")->fetchColumn();
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->reverseAllocation($invoice, $allocation, ['reason' => 'Test'], $env['office']));
        });
    }

    /** S, X: fremde Segmente werden abgewiesen; Purge-Schutz und Unveränderlichkeit der Zuordnungen. */
    public function testScopeAndImmutability(): void
    {
        $this->withPractice(function (array $env): void {
            $invoice = $this->recordInvoice($env, 'RE-S', '1000.00');
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->allocate($invoice, ['positions' => [['segment' => 'fremd|order:x:y|order:x:y#contract', 'quantity' => '1']], 'confirm' => true], $env['office']));
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $env['billing']->allocate($invoice, ['positions' => $this->items($view, $this->rootOf($view, '2026-12-17')), 'confirm' => true], $env['office']);
            $this->assertThrows(PDOException::class, fn () => $env['pdo']->exec("UPDATE billing_position_allocations SET quantity = '1.000'"));
            $this->assertThrows(PDOException::class, fn () => $env['pdo']->exec('DELETE FROM billing_position_allocations'));
        });
    }

    /** Zwei Aufträge desselben Kunden: Leistungen werden nie auftragsübergreifend zugeordnet (Dienst und Datenbank). */
    public function testCrossOrderAllocationRejected(): void
    {
        $this->withPractice(function (array $env): void {
            $second = ($env['newOrder'])();
            $foreign = (string) $env['billing']->record(['orderId' => $second, 'kind' => 'invoice', 'externalNumber' => 'RE-X2', 'externalDate' => '2026-12-21',
                'externalNetTotal' => '1000.00', 'confirm' => true], null, $env['office'])['id'];
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $am2 = $this->rootOf($view, '2026-12-17');
            $available = $this->measurementState($view, $am2)['availableValue'];
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->allocate($foreign, ['positions' => $this->items($view, $am2), 'confirm' => true], $env['office']));
            $this->assertSame($available, $this->measurementState($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am2)['availableValue']);
            $this->assertSame([], $env['billing']->positionSelection($second, null, $env['office'])['measurements'], 'Der zweite Auftrag sieht keine fremden Aufmaße.');

            // Datenbank: Rechnung des einen, Auftrag bzw. Aufmaß des anderen Auftrags.
            $invoice = $this->recordInvoice($env, 'RE-X1', '1000.00');
            $env['billing']->allocate($invoice, ['positions' => $this->items($view, $am2), 'confirm' => true], $env['office']);
            $row = $this->allocationId($env, $invoice);
            $this->assertThrows(PDOException::class, fn () => $this->copyAllocation($env, $row, ['order_id' => "'" . $second . "'"]));
            $this->assertThrows(PDOException::class, fn () => $this->copyAllocation($env, $row, ['billing_id' => "'" . $foreign . "'"]));
        });
    }

    /** Tiefe Korrekturkette eines Aufmaßes: Zuordnung rechnet beim Ursprungsaufmaß mit dem korrigierten Stand. */
    public function testDeepCorrectionChainAllocatedAtRoot(): void
    {
        $this->withPractice(function (array $env): void {
            $am3 = $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
            $first = $this->complete($env, [['2.04', '-5']], '2026-12-21', $am3);
            $second = $this->complete($env, [['2.04', '3']], '2026-12-22', $first);
            $this->complete($env, [['1.04', '-10']], '2026-12-23', $second);
            $invoice = $this->recordInvoice($env, 'RE-K', '385.06');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $this->assertSame('385.06', $this->measurementState($view, $am3)['availableValue']);
            $detail = $env['billing']->allocate($invoice, ['positions' => $this->items($view, $am3), 'confirm' => true], $env['office']);
            $this->assertSame('385.06', $detail['assignmentSummary']['assignedNetTotal']);
            $this->assertSame('0.00', $detail['assignment']['differenceNetTotal']);
            $this->assertSame([$am3], array_values(array_unique(array_column($detail['measurementEvidence'], 'id'))), 'Ein Nachweis beim Ursprung.');
            $this->assertSame([$am3], $env['pdo']->query("SELECT DISTINCT measurement_id FROM billing_position_allocations WHERE billing_id = '" . $invoice . "'")->fetchAll(\PDO::FETCH_COLUMN));
            $this->assertSame('0.00', $this->measurementState($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am3)['availableValue']);
            // Eine weitere Korrektur nach der Zuordnung macht nur die Differenz verfügbar.
            $this->complete($env, [['1.04', '2']], '2026-12-24', $am3);
            $this->assertSame('11.86', $this->measurementState($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am3)['availableValue']);
        });
    }

    /** Teilfreigabe nach Zuordnung und erneute Abrechnung der freigegebenen Menge; Zuordnung bleibt in der Kette sichtbar. */
    public function testPartialReleaseAndRebillAfterAllocation(): void
    {
        $this->withPractice(function (array $env): void {
            $invoice = $this->recordInvoice($env, 'RE-PR', '1662.18');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $am2 = $this->rootOf($view, '2026-12-17');
            $env['billing']->allocate($invoice, ['positions' => $this->items($view, $am2), 'confirm' => true], $env['office']);
            $group = $this->group($env, $invoice, $env['keys']['2.03']);
            $credit = $this->correct($env, $invoice, ['mode' => 'correct', 'reasonCode' => 'quantity_error', 'releaseMode' => 'partial', 'externalNetTotal' => '155.20',
                'releases' => [['itemId' => $group['itemId'], 'quantity' => '40', 'measurementId' => $am2]]]);
            $this->assertSame('155.20', $credit['impact']['releasedValue']);
            $this->assertSame('155.20', $this->measurementState($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am2)['availableValue']);
            $rebill = $env['billing']->draftFromReleases($credit['createdIds'][0], $env['office']);
            $this->assertSame('155.20', $rebill['draftNetTotal']);
            $prepared = $env['billing']->prepare($rebill['id'], ['version' => $rebill['version'], 'confirm' => true], $env['office']);
            $env['billing']->book($rebill['id'], ['version' => $prepared['version'], 'externalNumber' => 'RE-PR2', 'externalDate' => '2026-12-22', 'externalNetTotal' => '155.20', 'confirm' => true], null, $env['office']);
            $this->assertSame('0.00', $this->measurementState($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am2)['availableValue']);
            // Die freigegebene Teilmenge kann nicht mehr über die ursprüngliche Zuordnung aufgehoben werden.
            $allocation = (string) $env['pdo']->query("SELECT id FROM billing_position_allocations WHERE billing_id = '" . $invoice . "' AND target_node_id = '"
                . substr($env['keys']['2.03'], strrpos($env['keys']['2.03'], ':') + 1) . "'")->fetchColumn();
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->reverseAllocation($invoice, $allocation, ['reason' => 'Test'], $env['office']));
            $this->assertThrows(PDOException::class, fn () => $this->copyAllocation($env, $allocation, ['direction' => "'reverse'", 'reverses_allocation_id' => 'id', 'reason' => "'Direkt'"]));
        });
    }

    /** Verfügbarkeit im bestehenden Entwurf: vollständig und teilweise enthaltene Nachweise; global unverändert. */
    public function testDraftContainedAvailability(): void
    {
        $this->withPractice(function (array $env): void {
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $am1 = $this->rootOf($view, '2026-12-10');
            $am2 = $this->rootOf($view, '2026-12-17');
            $segment = $this->segmentOf($view, $am1, $env['keys']['1.02']);
            $items = array_merge($this->items($view, $am2), [['segment' => $segment, 'quantity' => '20']]);
            $draft = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $items], $env['office']);
            $this->assertSame(self::plus('1662.18', '193.00'), $draft['draftNetTotal']);

            $global = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $this->assertSame($this->measurementState($view, $am2)['availableValue'], $this->measurementState($global, $am2)['availableValue'], 'Entwürfe reservieren nichts.');
            $inDraft = $env['billing']->positionSelection($env['orderId'], (string) $draft['id'], $env['office']);
            $sum = static function (array $view, string $root): array {
                $draft = 0.0;
                $free = 0.0;
                foreach ($view['segments'] as $row) {
                    if ($row['rootId'] === $root && $row['pot'] !== null) {
                        $draft += (float) $row['inDraft'];
                        $free += (float) $row['available'] - (float) $row['inDraft'];
                    }
                }
                return [round($draft, 3), round($free, 3)];
            };
            [$draftAm2, $freeAm2] = $sum($inDraft, $am2);
            $this->assertSame(0.0, $freeAm2, 'AM2 ist vollständig im Entwurf.');
            $this->assertSame(true, $draftAm2 > 0);
            [$draftAm1] = $sum($inDraft, $am1);
            $this->assertSame(20.0, $draftAm1, 'AM1 ist nur teilweise im Entwurf.');
            foreach ($inDraft['segments'] as $row) {
                if ($row['id'] === $segment) {
                    $this->assertSame('20.000', $row['inDraft']);
                    $this->assertSame('30.000', number_format((float) $row['available'] - (float) $row['inDraft'], 3, '.', ''));
                }
            }
            // Ein zweiter Entwurf sieht die Mengen des ersten weiterhin als verfügbar.
            $other = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $this->items($view, $am1)], $env['office']);
            $this->assertSame('2819.70', $other['draftNetTotal'], 'AM1 ohne ungeklärte Mehrmenge 2.01 (50 m × 3,29 €).');
        });
    }

    /** Datenbankregeln direkt: erlaubte und verbotene Einfügungen ohne Anwendungslogik. */
    public function testAllocationTriggersDirectly(): void
    {
        $this->withPractice(function (array $env): void {
            $invoice = $this->recordInvoice($env, 'RE-DB', '1662.18');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $am2 = $this->rootOf($view, '2026-12-17');
            $env['billing']->allocate($invoice, ['positions' => $this->items($view, $am2), 'confirm' => true], $env['office']);
            $row = $this->allocationId($env, $invoice);
            $reverse = ['direction' => "'reverse'", 'reverses_allocation_id' => 'id', 'reason' => "'Direkt'"];

            // Verboten: Gegenbuchung ohne Begründung, mit abweichender Menge, zu fremder Rechnung.
            $this->assertThrows(PDOException::class, fn () => $this->copyAllocation($env, $row, ['reason' => "''"] + $reverse));
            $this->assertThrows(PDOException::class, fn () => $this->copyAllocation($env, $row, ['quantity' => "'0.001'"] + $reverse));
            $other = $this->recordInvoice($env, 'RE-DB2', '100.00');
            $this->assertThrows(PDOException::class, fn () => $this->copyAllocation($env, $row, ['billing_id' => "'" . $other . "'"] + $reverse));
            // Verboten: Entwurf als Ziel, Abschlag als Ziel, „nach Vertrag“ trotz abgeschlossenem Aufmaß, Doppelzuordnung.
            $draft = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $this->items($view, $this->rootOf($view, '2026-12-10'))], $env['office']);
            $this->assertThrows(PDOException::class, fn () => $this->copyAllocation($env, $row, ['billing_id' => "'" . $draft['id'] . "'"]));
            $progress = (string) $env['billing']->record(['orderId' => $env['orderId'], 'kind' => 'progress', 'externalNumber' => 'AB-DB', 'externalDate' => '2026-12-21',
                'externalNetTotal' => '100.00', 'confirm' => true], null, $env['office'])['id'];
            $this->assertThrows(PDOException::class, fn () => $this->copyAllocation($env, $row, ['billing_id' => "'" . $progress . "'"]));
            $this->assertThrows(PDOException::class, fn () => $this->copyAllocation($env, $row, ['pricing_basis' => "'contract'", 'measurement_id' => 'NULL']));
            $this->assertThrows(PDOException::class, fn () => $this->copyAllocation($env, $row, ['billing_id' => "'" . $other . "'"]));

            // Erlaubt: begründete Gegenbuchung mit gleichen Werten – genau einmal.
            $this->copyAllocation($env, $row, $reverse);
            $this->assertThrows(PDOException::class, fn () => $this->copyAllocation($env, $row, $reverse));
            // Erlaubt danach: erneute Zuordnung derselben Menge zu einer anderen erfassten Rechnung.
            $this->copyAllocation($env, $row, ['billing_id' => "'" . $other . "'"]);
            $this->assertThrows(PDOException::class, fn () => $env['pdo']->exec("UPDATE billings SET assignment_completed_at = '2026-12-22T00:00:00Z' WHERE id = '" . $draft['id'] . "'"));
        });
    }

    /** Aufheben einer Zuordnung mit abhängiger Korrektur wird verständlich abgelehnt; nach Storno der Korrektur möglich. */
    public function testReverseWithDependentCorrection(): void
    {
        $this->withPractice(function (array $env): void {
            $invoice = $this->recordInvoice($env, 'RE-DC', '1662.18');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $am2 = $this->rootOf($view, '2026-12-17');
            $env['billing']->allocate($invoice, ['positions' => $this->items($view, $am2), 'confirm' => true], $env['office']);
            $group = $this->group($env, $invoice, $env['keys']['1.02']);
            $credit = $this->correct($env, $invoice, ['mode' => 'correct', 'reasonCode' => 'quantity_error', 'releaseMode' => 'partial', 'externalNetTotal' => '96.50',
                'releases' => [['itemId' => $group['itemId'], 'quantity' => '10', 'measurementId' => $am2]]]);
            $node = substr($env['keys']['1.02'], strrpos($env['keys']['1.02'], ':') + 1);
            $allocation = (string) $env['pdo']->query("SELECT id FROM billing_position_allocations WHERE billing_id = '" . $invoice . "' AND target_node_id = '" . $node . "'")->fetchColumn();
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->reverseAllocation($invoice, $allocation, ['reason' => 'Falsch zugeordnet'], $env['office']));
            $this->assertSame(0, (int) $env['pdo']->query("SELECT COUNT(*) FROM billing_position_allocations WHERE direction = 'reverse'")->fetchColumn());
            // Storno der Korrektur bindet die Menge wieder; danach ist das Aufheben möglich.
            $this->correct($env, $credit['createdIds'][0], ['mode' => 'cancel', 'reasonCode' => 'other', 'reasonText' => 'Irrtum', 'externalNetTotal' => '96.50']);
            $env['billing']->reverseAllocation($invoice, $allocation, ['reason' => 'Falsch zugeordnet'], $env['office']);
            $this->assertSame('482.50', $this->measurementState($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am2)['availableValue']);
        });
    }

    // --- Hilfen ----------------------------------------------------------------------------------------

    /** @param array<string,mixed> $env */
    private function recordInvoice(array $env, string $number, string $net): string
    {
        return (string) $env['billing']->record(['orderId' => $env['orderId'], 'kind' => 'invoice', 'externalNumber' => $number, 'externalDate' => '2026-12-21',
            'externalNetTotal' => $net, 'confirm' => true], null, $env['office'])['id'];
    }

    /** @param array<string,mixed> $env @param array<string,mixed> $input @return array<string,mixed> */
    private function completeAssignment(array $env, string $invoice, array $input): array
    {
        $version = $env['billing']->detail($invoice, $env['office'])['version'];
        return $env['billing']->completeAssignment($invoice, $input + ['complete' => true, 'version' => $version], $env['office']);
    }

    /** @param array<string,mixed> $env @param array<string,mixed> $input @return array<string,mixed> */
    private function correct(array $env, string $id, array $input): array
    {
        static $number = 0;
        $number++;
        return $env['billing']->correct($id, $input + ['externalNumber' => 'GZ-' . $number, 'externalDate' => '2026-12-22', 'confirm' => true], null, $env['office']);
    }

    /** @param array<string,mixed> $env @param list<array<string,string>> $items */
    private function bookPositions(array $env, array $items, string $number, ?string $net): string
    {
        $draft = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $items], $env['office']);
        $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
        $env['billing']->book($draft['id'], ['version' => $prepared['version'], 'externalNumber' => $number, 'externalDate' => '2026-12-21',
            'externalNetTotal' => $net ?? $draft['draftNetTotal'], 'confirm' => true], null, $env['office']);
        return (string) $draft['id'];
    }

    /** @param array<string,mixed> $env */
    private function allocationId(array $env, string $invoice): string
    {
        return (string) $env['pdo']->query("SELECT id FROM billing_position_allocations WHERE billing_id = '" . $invoice . "' AND direction = 'allocate' ORDER BY amount DESC LIMIT 1")->fetchColumn();
    }

    /**
     * Kopiert eine Zuordnung per SQL mit geänderten Spalten (SQL-Ausdrücke, bezogen auf die Quellzeile).
     *
     * @param array<string,mixed> $env @param array<string,string> $overrides
     */
    private function copyAllocation(array $env, string $id, array $overrides): void
    {
        $columns = ['billing_id', 'order_id', 'target_source_type', 'target_source_id', 'target_node_id', 'quantity_decision_id', 'pricing_basis', 'measurement_id',
            'direction', 'reverses_allocation_id', 'quantity', 'unit_price', 'amount', 'discount_amount', 'description', 'unit', 'reason', 'user_id', 'created_at'];
        $select = array_map(static fn (string $column): string => $overrides[$column] ?? $column, $columns);
        $env['pdo']->exec('INSERT INTO billing_position_allocations (id, ' . implode(', ', $columns) . ") SELECT '" . bin2hex(random_bytes(8)) . "', "
            . implode(', ', $select) . " FROM billing_position_allocations WHERE id = '" . $id . "'");
    }

    /** @param array<string,mixed> $env */
    private function forecast(array $env): string
    {
        return (string) $env['billing']->orderOverview($env['orderId'], $env['office'])['forecast']['total'];
    }

    /** @param array<string,mixed> $env @return array<string,mixed> */
    private function group(array $env, string $invoice, string $key): array
    {
        foreach ($env['billing']->detail($invoice, $env['office'])['correction']['items'] as $item) {
            if ($item['kind'] === 'position' && str_starts_with((string) $item['itemId'], 'p:' . $key . '|')) {
                return $item;
            }
        }
        throw new \RuntimeException('Position nicht gebunden.');
    }

    /** @param array<string,mixed> $view */
    private function rootOf(array $view, string $date): string
    {
        foreach ($view['measurements'] as $measurement) {
            if (($measurement['date'] ?? '') === $date) {
                return (string) $measurement['id'];
            }
        }
        throw new \RuntimeException('Aufmaß nicht gefunden.');
    }

    /** @param array<string,mixed> $view */
    private function segmentOf(array $view, string $root, string $key): string
    {
        foreach ($view['segments'] as $segment) {
            if ($segment['rootId'] === $root && $segment['key'] === $key && $segment['pot'] !== null) {
                return (string) $segment['id'];
            }
        }
        throw new \RuntimeException('Segment nicht gefunden.');
    }

    /** @param array<string,mixed> $env */
    private function segmentAvailable(array $env, string $segment): string
    {
        foreach ($env['billing']->positionSelection($env['orderId'], null, $env['office'])['segments'] as $row) {
            if ($row['id'] === $segment) {
                return (string) $row['available'];
            }
        }
        return '';
    }

    private static function plus(string $a, string $b): string
    {
        return number_format(round((float) $a + (float) $b, 2), 2, '.', '');
    }
}
