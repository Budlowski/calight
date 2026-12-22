<?php

declare(strict_types=1);

namespace App\Tests\Integration;

require_once __DIR__ . '/MeasurementPractice.php';

use App\Application\ModuleService;
use App\Domain\Order\OrderValidationException;
use App\Http\AccessDeniedException;
use App\Tests\TestCase;

/**
 * Phase 5.5.5/5.5.6: Auftragsabschluss und durchgängige Abläufe am Praxisfall „Elektro-Rohinstallation“
 * (ausschließlich Testdaten). Sperren, bestätigbare Vorgänge und Hinweise der Abschlussprüfung
 * (BILLING_MEASUREMENT_CONCEPT 25), „Nicht berechnen“ gemessener Positionen (Migration 0077).
 */
final class BillingClosureTest extends TestCase
{
    use MeasurementPractice;

    private int $counter = 0;

    /**
     * 10.1/10.3 + Praxiswerte: Vertrag 4.936,08 + anerkannte Mehrmengen 467,26 + Rapport 350,00 = 5.753,34 €;
     * zwei Teilabrechnungen (gemeinsam mit Rapport), vollständig abgerechnet, operativ und kaufmännisch
     * abgeschlossen; Kulanz 100 € danach ohne Wiedereröffnung und ohne Mengenfreigabe → 5.653,34 €.
     */
    public function testPracticeFullyBilledAndClosed(): void
    {
        $this->withPractice(function (array $env): void {
            $this->recognize($env, ['1.03', '2.01']);
            $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
            $report = $this->evaluatedReport($env, '2026-12-21', [['Arbeitszeit Monteur', '5', 'h', '60.00'], ['Zusätzliche Schalterdosen', '10', 'Stk', '5.00']]);
            $this->assertSame('5753.34', $this->forecast($env));

            // Offene Leistungen sperren den kaufmännischen Abschluss, nicht den operativen.
            $this->operativelyComplete($env);
            $this->assertSame(['billable'], $this->keys($env, 'blockers'));

            // Teilabrechnung AM1, danach Rest gemeinsam mit dem Rapport.
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $am1 = $this->rootOf($view, '2026-12-10');
            $first = $this->book($env, $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $this->items($view, $am1)], $env['office']), 'RE-1');
            $this->assertSame(['billable'], $this->keys($env, 'blockers'), 'Teilabrechnung: weiterhin offen.');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $draft = $env['billing']->fromSelection(['orderId' => $env['orderId'], 'items' => $this->allAvailable($view), 'reportIds' => [$report['id']]], $env['office']);
            $this->assertSame(['billable', 'billing_drafts'], $this->sorted($this->keys($env, 'blockers')), 'Entwurf reserviert nichts und sperrt.');
            $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
            $this->assertSame(['billing_prepared'], $this->keys($env, 'blockers'), 'Vorbereitet: Leistungen reserviert, Abschluss gesperrt.');
            $this->assertThrows(OrderValidationException::class, fn () => $env['orders']->closeBilling($env['orderId'], 'complete', 'Abgerechnet', true, $env['office']));
            $env['billing']->book($draft['id'], ['version' => $prepared['version'], 'externalNumber' => 'RE-2', 'externalDate' => '2026-12-22',
                'externalNetTotal' => $prepared['draftNetTotal'] ?? $draft['draftNetTotal'], 'confirm' => true], null, $env['office']);

            $facts = $env['billing']->closureFacts($env['orderId'], $env['office']);
            $summary = $env['billing']->orderOverview($env['orderId'], $env['office'])['summary'];
            $this->assertSame(['0.00', '0.00', '0.00', '5753.34'], [$facts['measurementAvailable'], $facts['reportAvailable'], $summary['preparedNetTotal'], $summary['invoicedNetTotal']]);
            $this->assertSame('5753.34', $this->forecast($env));
            $check = $env['orders']->closureCheck($env['orderId'], $env['office']);
            $this->assertSame(['commercial', [], []], [$check['stage'], $check['blockers'], $check['confirm']]);
            $this->assertSame(['missing_file'], array_column($check['hints'], 'key'), 'Fehlendes PDF ist nur ein Hinweis.');
            $env['orders']->closeBilling($env['orderId'], 'complete', '', false, $env['office']);
            $this->assertSame(true, $this->closedAt($env) !== null, 'Kurzer Abschluss ohne Begründung, wenn nichts offen ist.');

            // Reine Betragskorrektur: kein Wiedereröffnen, keine Mengenfreigabe.
            $result = $env['billing']->correct($first, ['mode' => 'correct', 'reasonCode' => 'goodwill', 'releaseMode' => 'none', 'externalNetTotal' => '100.00',
                'externalNumber' => 'GS-1', 'externalDate' => '2026-12-23', 'confirm' => true], null, $env['office']);
            $this->assertSame([], $result['impact']['releasedItems']);
            $this->assertSame('5653.34', $this->forecast($env));
            $this->assertSame('5653.34', $env['billing']->orderOverview($env['orderId'], $env['office'])['summary']['invoicedNetTotal']);
            $this->assertSame(true, $this->closedAt($env) !== null);
            $this->assertSame(0, (int) $env['pdo']->query("SELECT COUNT(*) FROM order_billing_history WHERE action = 'reopen'")->fetchColumn());
        });
    }

    /** Praxiswert: bestätigte Rechnungsdifferenz −14,94 € → Prognose 5.738,40 €; Abschluss mit akzeptierter Abweichung möglich. */
    public function testAcceptedDifferenceAllowsClosure(): void
    {
        $this->withPractice(function (array $env): void {
            $this->recognize($env, ['1.03', '2.01']);
            $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
            $report = $this->evaluatedReport($env, '2026-12-21', [['Arbeitszeit Monteur', '5', 'h', '60.00'], ['Zusätzliche Schalterdosen', '10', 'Stk', '5.00']]);
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $draft = $env['billing']->fromSelection(['orderId' => $env['orderId'], 'items' => $this->allAvailable($view), 'reportIds' => [$report['id']]], $env['office']);
            $this->assertSame('5753.34', $draft['draftNetTotal']);
            $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
            $env['billing']->book($draft['id'], ['version' => $prepared['version'], 'externalNumber' => 'RE-D', 'externalDate' => '2026-12-22', 'externalNetTotal' => '5738.40',
                'differenceKind' => 'discount', 'differenceReason' => 'Rundung laut Rechnung', 'confirm' => true], null, $env['office']);
            $this->assertSame('5738.40', $this->forecast($env));
            $this->operativelyComplete($env);
            $this->assertSame([], $this->keys($env, 'blockers'));
            $env['orders']->closeBilling($env['orderId'], 'complete', '', false, $env['office']);
            $this->assertSame(true, $this->closedAt($env) !== null);
        });
    }

    /** 10.4: externe Rechnung ohne, dann teilweise und vollständige Zuordnung; „keine Zuordnung erforderlich“ sperrt nicht; ungeklärte Mengen sperren. */
    public function testExternalInvoiceAndQuantityBlockers(): void
    {
        $this->withPractice(function (array $env): void {
            // AM3 vor dem operativen Abschluss (danach sind keine Aufmaßabschlüsse mehr möglich): gemessen 5.403,34 € nach Anerkennung.
            $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
            $this->operativelyComplete($env, true);
            $this->assertSame(true, in_array('quantities_undecided', $this->keys($env, 'blockers'), true), 'Ungeklärte Mehrmengen 1.03/2.01.');
            $this->assertThrows(OrderValidationException::class, fn () => $env['orders']->closeBilling($env['orderId'], 'complete', 'Test', true, $env['office']));
            $this->recognize($env, ['1.03', '2.01']);

            $invoice = (string) $env['billing']->record(['orderId' => $env['orderId'], 'kind' => 'invoice', 'externalNumber' => 'RE-X', 'externalDate' => '2026-12-21',
                'externalNetTotal' => '5403.34', 'confirm' => true], null, $env['office'])['id'];
            $this->assertSame(['billable', 'unassigned'], $this->sorted($this->keys($env, 'blockers')));
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $am1 = $this->rootOf($view, '2026-12-10');
            $env['billing']->allocate($invoice, ['positions' => $this->items($view, $am1), 'confirm' => true], $env['office']);
            $this->assertSame(true, in_array('unassigned', $this->keys($env, 'blockers'), true), 'Teilweise zugeordnet bleibt offen.');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $env['billing']->allocate($invoice, ['positions' => $this->allAvailable($view), 'confirm' => true], $env['office']);
            $this->assertSame('full', $env['billing']->detail($invoice, $env['office'])['assignment']['key'], '4.936,08 + 467,26 = 5.403,34 vollständig zugeordnet.');
            $this->assertSame([], $this->keys($env, 'blockers'));

            // Bewusst ohne Leistungsbezug erfasste Rechnung: not_required ≠ offen.
            $plain = (string) $env['billing']->record(['orderId' => $env['orderId'], 'kind' => 'invoice', 'externalNumber' => 'RE-Y', 'externalDate' => '2026-12-22',
                'externalNetTotal' => '80.00', 'confirm' => true], null, $env['office'])['id'];
            $this->assertSame(['unassigned'], $this->keys($env, 'blockers'));
            $env['billing']->completeAssignment($plain, ['version' => $env['billing']->detail($plain, $env['office'])['version'], 'complete' => true], $env['office']);
            $this->assertSame([], $this->keys($env, 'blockers'));
        });
    }

    /** Verzichtete Leistungen: „Nicht berechnen“ gemessener Vertragspositionen statt 0-€-Rechnung; Aufheben gibt sie frei (0077). */
    public function testWaivedPositionsAndReversal(): void
    {
        $this->withPractice(function (array $env): void {
            $this->recognize($env, ['1.03', '2.01']);
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $am2 = $this->rootOf($view, '2026-12-17');
            $before = $this->forecast($env);
            $value = $this->measurementState($view, $am2)['availableValue'];
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->writeOff(['orderId' => $env['orderId'], 'positions' => $this->items($view, $am2)], $env['office']), 'Begründung nötig.');
            $waived = $env['billing']->writeOff(['orderId' => $env['orderId'], 'positions' => $this->items($view, $am2), 'reasonText' => 'Kulanz für Nacharbeit'], $env['office']);
            $after = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $this->assertSame('0.00', $this->measurementState($after, $am2)['availableValue']);
            // Status: vollständig nicht berechnet ist erledigt, aber nicht „Abgerechnet“ und kein Umsatz.
            $this->assertSame(['waived', 'Nicht berechnet', '0.00', $value], [$this->measurementState($after, $am2)['billingState'], $this->measurementState($after, $am2)['billingStateLabel'],
                $this->measurementState($after, $am2)['billedValue'], $this->measurementState($after, $am2)['waivedValue']]);
            $this->assertSame('0.00', $env['billing']->orderOverview($env['orderId'], $env['office'])['summary']['invoicedNetTotal']);
            $this->assertSame((string) round((float) $before - (float) $value, 2), (string) round((float) $this->forecast($env), 2), 'Verzicht mindert die Prognose.');
            $this->assertSame(false, in_array('billing_drafts', $this->keys($env, 'blockers'), true));

            $env['billing']->reverseWriteOff($waived['createdIds'][0], ['reasonText' => 'Doch berechnen'], $env['office']);
            $this->assertSame($value, $this->measurementState($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am2)['availableValue']);
            $this->assertSame('not_billed', $this->measurementState($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am2)['billingState'], 'Nach dem Aufheben wieder abrechenbar.');
            $this->assertSame($before, $this->forecast($env));
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->reverseWriteOff($waived['createdIds'][0], ['reasonText' => 'Doppelt'], $env['office']));
        });
    }

    /** Gemischter Stand je Aufmaß: teilweise abgerechnet und Rest nicht berechnet = „Erledigt“; Umsatz nur aus dem abgerechneten Teil. */
    public function testMixedBilledAndWaivedIsSettled(): void
    {
        $this->withPractice(function (array $env): void {
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $am1 = $this->rootOf($view, '2026-12-10');
            $items = $this->items($view, $am1);
            $this->book($env, $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => [$items[0]]], $env['office']), 'RE-M');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $this->assertSame('partial', $this->measurementState($view, $am1)['billingState']);
            $billed = $this->measurementState($view, $am1)['billedValue'];
            $env['billing']->writeOff(['orderId' => $env['orderId'], 'positions' => $this->items($view, $am1), 'reasonText' => 'Rest entfällt kulanzhalber'], $env['office']);
            $state = $this->measurementState($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am1);
            $this->assertSame(['settled', 'Erledigt', $billed, '0.00'], [$state['billingState'], $state['billingStateLabel'], $state['billedValue'], $state['availableValue']]);
            $this->assertSame($billed, $env['billing']->orderOverview($env['orderId'], $env['office'])['summary']['invoicedNetTotal'], 'Nicht berechnet erzeugt keinen Umsatz.');
        });
    }

    /** Abgeschlossen und wieder geöffnet: „Nicht berechnen“ nur bei offener Abrechnung; nach Wiedereröffnung gilt die Abschlussprüfung erneut. */
    public function testClosedAndReopenedOrder(): void
    {
        $this->withPractice(function (array $env): void {
            $this->recognize($env, ['1.03', '2.01']);
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $this->book($env, $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $this->allAvailable($view)], $env['office']), 'RE-R');
            $this->operativelyComplete($env);
            // Nicht gemessene Positionen (1.04, 2.04) haben offene Restmengen: bestätigbar, mit Begründung.
            $this->assertSame(['open_remaining'], $this->keys($env, 'confirm'));
            $env['orders']->closeBilling($env['orderId'], 'complete', 'Restmengen entfallen', true, $env['office']);
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->writeOff(['orderId' => $env['orderId'], 'amount' => '10.00', 'reasonText' => 'Test'], $env['office']));
            // Wiedereröffnen nur Administratoren (Büro und Monteur nicht).
            $this->assertThrows(AccessDeniedException::class, fn () => $env['orders']->reopenBilling($env['orderId'], 'complete', 'Nachtrag', $env['technician']));
            $this->assertThrows(AccessDeniedException::class, fn () => $env['orders']->reopenBilling($env['orderId'], 'complete', 'Nachtrag', $env['office']));
            $env['orders']->reopenBilling($env['orderId'], 'complete', 'Nachtrag prüfen', $this->user($env['pdo'], 'admin', '2026-12-01T08:00:00Z'));
            $this->assertSame(null, $this->closedAt($env));
            $this->assertSame('completed', $env['orders']->detail($env['orderId'])['status'], 'Operativer Abschluss bleibt bestehen.');
            $draft = $env['billing']->createDraft(['orderId' => $env['orderId'], 'kind' => 'invoice', 'title' => 'Nachtrag'], $env['office']);
            $this->assertSame(['billing_drafts'], $this->keys($env, 'blockers'));
            $env['billing']->deleteDraft($draft['id'], ['version' => $draft['version']], $env['office']);
            $this->assertThrows(\App\Domain\Order\OrderOpenItemsException::class, fn () => $env['orders']->closeBilling($env['orderId'], 'complete', '', false, $env['office']));
            $env['orders']->closeBilling($env['orderId'], 'complete', 'Restmengen entfallen', true, $env['office']);
            $this->assertSame(true, $this->closedAt($env) !== null);
        });
    }

    /** Deaktiviertes Abrechnungsmodul: offene Leistungen nur Hinweis. Monteure sehen keine Abschlussprüfung. */
    public function testModuleDisabledAndTechnician(): void
    {
        $this->withPractice(function (array $env): void {
            $this->recognize($env, ['1.03', '2.01']);
            $this->operativelyComplete($env);
            $this->assertThrows(AccessDeniedException::class, fn () => $env['orders']->closureCheck($env['orderId'], $env['technician']));
            $admin = $this->user($env['pdo'], 'admin', '2026-12-01T08:00:00Z');
            // Dieselbe Modulinstanz wie die Abrechnung (sie hält den Modulstand im Speicher).
            $modules = \Closure::bind(fn (): ModuleService => $this->modules, $env['billing'], $env['billing']::class)();
            $modules->setEnabled('billing', false, true, $admin);
            $check = $env['orders']->closureCheck($env['orderId'], $env['office']);
            $this->assertSame([], array_column($check['blockers'], 'key'));
            $this->assertSame(true, in_array('billable', array_column($check['hints'], 'key'), true));
        });
    }

    /** @param array<string,mixed> $env */
    private function operativelyComplete(array $env, bool $confirm = true): void
    {
        if ($env['orders']->detail($env['orderId'])['status'] === 'open') {
            $env['orders']->changeStatus($env['orderId'], 'open', 'in_progress');
        }
        $env['orders']->changeStatus($env['orderId'], 'in_progress', 'completed', $confirm, $env['office']);
    }

    /** @param array<string,mixed> $env @return list<string> */
    private function keys(array $env, string $group): array
    {
        return array_column($env['orders']->closureCheck($env['orderId'], $env['office'])[$group], 'key');
    }

    /** @param list<string> $keys @return list<string> */
    private function sorted(array $keys): array
    {
        sort($keys);
        return $keys;
    }

    /** @param array<string,mixed> $env @param array<string,mixed> $draft */
    private function book(array $env, array $draft, string $number): string
    {
        $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
        $env['billing']->book($draft['id'], ['version' => $prepared['version'], 'externalNumber' => $number . '-' . (++$this->counter), 'externalDate' => '2026-12-21',
            'externalNetTotal' => $draft['draftNetTotal'], 'confirm' => true], null, $env['office']);
        return (string) $draft['id'];
    }

    /** @param array<string,mixed> $env */
    private function forecast(array $env): string
    {
        return (string) $env['billing']->orderOverview($env['orderId'], $env['office'])['forecast']['total'];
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

    /** @param array<string,mixed> $env */
    private function closedAt(array $env): ?string
    {
        $value = $env['pdo']->query("SELECT billing_closed_at FROM orders WHERE id = '" . $env['orderId'] . "'")->fetchColumn();
        return $value === null || $value === false ? null : (string) $value;
    }
}
