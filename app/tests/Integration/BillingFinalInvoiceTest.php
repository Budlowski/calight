<?php

declare(strict_types=1);

namespace App\Tests\Integration;

require_once __DIR__ . '/MeasurementPractice.php';

use App\Domain\Billing\BillingConflictException;
use App\Domain\Order\OrderValidationException;
use App\Tests\TestCase;

/**
 * Phase 5.6: Abschlags- und Schlussrechnungen am Praxisfall „Elektro-Rohinstallation“ (ausschließlich Testdaten).
 * Ausgangswerte: Vertrag 4.936,08 € + anerkannte Mehrmengen 467,26 € = 5.403,34 € + Rapport 350,00 € = 5.753,34 €.
 */
final class BillingFinalInvoiceTest extends TestCase
{
    use MeasurementPractice;

    private int $counter = 0;

    /** Praxis 1: Abschläge 1.000 + 1.500 → Schlussrechnung 3.253,34; abgerechnet und Prognose 5.753,34; nichts mehr verfügbar. */
    public function testPracticeTwoProgressInvoicesAndFinal(): void
    {
        $this->withPractice(function (array $env): void {
            $this->fullPractice($env);
            $forecast = $this->forecast($env);
            $this->recordProgress($env, '1000.00', 'AB-1', '2026-12-05');
            $this->recordProgress($env, '1500.00', 'AB-2', '2026-12-12');
            // Abschläge ändern weder Mengen noch verfügbare Leistungen noch die Prognose.
            $this->assertSame([$forecast, '5753.34'], [$this->forecast($env), $this->available($env)]);
            $this->assertSame(['2500.00', '2500.00', '0.00'], $this->progress($env));

            $draft = $this->finalDraft($env);
            $this->assertSame(['final', 'remaining', '3253.34'], [$draft['kind'], $draft['final']['mode'], $draft['draftNetTotal']]);
            $this->assertSame(['5753.34', '2500.00', '3253.34', '0.00'], [$draft['final']['summary']['currentServices'], $draft['final']['summary']['deductions'],
                $draft['final']['summary']['remaining'], $draft['final']['summary']['overage']]);
            $this->assertSame(['1000.00', '1500.00'], array_column($draft['final']['offsets'], 'inDraft'));
            $this->assertSame('5753.34', $this->available($env), 'Entwürfe reservieren nichts.');

            $this->bookBilling($env, $draft, 'SR-1');
            $summary = $this->summary($env);
            $this->assertSame(['5753.34', '5753.34', '0.00', '0.00'], [$summary['invoicedNetTotal'], $summary['billedPerformanceNetTotal'], $summary['openProgressNetTotal'], $summary['reductionNetTotal']]);
            $this->assertSame(['5753.34', '0.00'], [$this->forecast($env), $this->available($env)]);
            $this->assertSame(false, in_array('open_progress', $this->hintKeys($env), true), 'Vollständig verrechnet: kein Hinweis.');
            // Höchstens eine wirksame Schlussrechnung [E9]; spätere Leistungen werden als Rechnung abgerechnet.
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->createDraft(['orderId' => $env['orderId'], 'kind' => 'final'], $env['office']));
        });
    }

    /** Praxis 2: AM3 (454,20) zuerst als Teilrechnung, danach Abschlag 1.000 → noch abzurechnen 5.299,14 → Schlussrechnung 4.299,14. */
    public function testPracticePartialInvoiceThenProgressAndFinal(): void
    {
        $this->withPractice(function (array $env): void {
            $this->fullPractice($env);
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $partial = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'kind' => 'partial', 'items' => $this->items($view, $this->rootOf($view, '2026-12-20'))], $env['office']);
            $this->assertSame('454.20', $partial['draftNetTotal']);
            $this->bookBilling($env, $partial, 'TR-1');
            $this->recordProgress($env, '1000.00', 'AB-1', '2026-12-21');
            $this->assertSame('5299.14', $this->available($env), 'Der Abschlag verbraucht keine Leistungen.');

            $draft = $this->finalDraft($env);
            $summary = $draft['final']['summary'];
            $this->assertSame(['454.20', '5299.14', '5753.34', '1000.00', '4299.14'], [$summary['previousPerformance'], $summary['currentServices'], $summary['totalPerformance'],
                $summary['deductions'], $summary['remaining']], 'Teilrechnung nicht erneut abgezogen.');
            $this->bookBilling($env, $draft, 'SR-2');
            $this->assertSame(['5753.34', '5753.34', '0.00'], [$this->summary($env)['invoicedNetTotal'], $this->forecast($env), $this->available($env)]);
        });
    }

    /**
     * Abschlagsverrechnung: Vorschlag, Teilverrechnung, Ausschluss, Grenzen (zu viel, doppelt, fremder Auftrag, Teilrechnung),
     * Schutz beim Vorbereiten, Korrekturgrenze des Abschlags, Storno der Schlussrechnung gibt frei.
     */
    public function testDeductionRulesAndProtection(): void
    {
        $this->withPractice(function (array $env): void {
            $this->fullPractice($env);
            $progress = $this->recordProgress($env, '1000.00', 'AB-1', '2026-12-05');
            $draft = $this->finalDraft($env);
            $line = $draft['final']['offsets'][0]['lineId'];
            $again = $env['billing']->createDraft(['orderId' => $env['orderId'], 'kind' => 'final'], $env['office']);
            $this->assertSame([$draft['id'], true], [$again['id'], $again['reused']], 'Wiederholte Anfrage öffnet den vorhandenen Entwurf.');

            // Teilverrechnung 600 €, dann zu viel (1.200 €) und doppelt abgewiesen; Ausschluss = keine Zeile.
            $draft = $this->saveDeductions($env, $draft, [[$line, '600.00']]);
            $this->assertSame(['5153.34', '1000.00', '600.00'], [$draft['draftNetTotal'], $draft['final']['offsets'][0]['open'], $draft['final']['offsets'][0]['inDraft']],
                'Im Entwurf: verrechenbar 1.000 €, davon in diesem Entwurf 600 € (Entwürfe reservieren nichts).');
            $this->assertThrows(BillingConflictException::class, fn () => $this->saveDeductions($env, $draft, [[$line, '1200.00']]));
            $this->assertThrows(OrderValidationException::class, fn () => $this->saveDeductions($env, $draft, [[$line, '300.00'], [$line, '300.00']]));
            $excluded = $this->saveDeductions($env, $draft, []);
            $this->assertSame('5753.34', $excluded['draftNetTotal']);
            $draft = $this->saveDeductions($env, $excluded, [[$line, '600.00']]);

            // Teilrechnungen verrechnen keine Abschläge; ein fremder Auftrag auch nicht.
            $other = $env['billing']->createDraft(['orderId' => $env['orderId'], 'kind' => 'partial'], $env['office']);
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->updateDraft($other['id'], ['version' => $other['version'], 'kind' => 'partial', 'title' => 'T',
                'lines' => [['kind' => 'manual', 'description' => 'X', 'quantity' => '1', 'unitPrice' => '10'], ['kind' => 'progress_deduction', 'relatedLineId' => $line, 'lineTotal' => '10.00']]], $env['office']));
            $env['billing']->deleteDraft($other['id'], ['version' => $other['version']], $env['office']);
            $foreign = $env['newOrder']();
            $foreignDraft = $env['billing']->createDraft(['orderId' => $foreign, 'kind' => 'final'], $env['office']);
            $this->assertSame([], $foreignDraft['final']['offsets']);
            $this->assertThrows(OrderValidationException::class, fn () => $this->saveDeductions($env, $foreignDraft, [[$line, '10.00']]));

            // Vorbereiten schützt 600 €: der Abschlag kann höchstens um 400 € korrigiert werden.
            $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->correct($progress, ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'none',
                'externalNetTotal' => '1000.00', 'externalNumber' => 'ST-AB', 'externalDate' => '2026-12-22', 'confirm' => true], null, $env['office']));
            $this->assertSame(['600.00', '400.00'], [$this->offsets($env, $draft['id'])[0]['reserved'], $this->offsets($env, $draft['id'])[0]['open']]);
            $env['billing']->book($draft['id'], ['version' => $prepared['version'], 'externalNumber' => 'SR-1', 'externalDate' => '2026-12-22', 'externalNetTotal' => '5153.34', 'confirm' => true], null, $env['office']);
            $this->assertSame(['1000.00', '400.00'], array_slice($this->progress($env), 0, 2));
            // Die Abschlussprüfung (mit Hinweisen) gibt es erst nach dem operativen Abschluss.
            if ($env['orders']->detail($env['orderId'])['status'] === 'open') {
                $env['orders']->changeStatus($env['orderId'], 'open', 'in_progress');
            }
            $env['orders']->changeStatus($env['orderId'], 'in_progress', 'completed', true, $env['office']);
            $this->assertSame(true, in_array('open_progress', $this->hintKeys($env), true), 'Nicht verrechneter Rest bleibt sichtbar (Hinweis, keine Sperre).');

            // Storno der Schlussrechnung mit Leistungsfreigabe: Abschlag wieder vollständig verrechenbar, neue Schlussrechnung möglich.
            $env['billing']->correct($draft['id'], ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'full', 'externalNetTotal' => '5153.34',
                'externalNumber' => 'ST-SR', 'externalDate' => '2026-12-23', 'confirm' => true], null, $env['office']);
            $this->assertSame('1000.00', $this->progress($env)[1]);
            $next = $this->finalDraft($env);
            $this->assertSame(['5753.34', '1000.00', '4753.34'], [$next['final']['summary']['currentServices'], $next['final']['summary']['deductions'], $next['draftNetTotal']]);
        });
    }

    /**
     * RC-040: Hinweis auf nicht vollständig verrechnete Abschläge (Anzeige, keine Sperre, keine Änderung von Beträgen):
     * nicht verrechnet und teilweise verrechnet getrennt; vollständig verrechnete Abschläge erscheinen nicht; im Entwurf
     * nur bei Rechnung und Teilrechnung (die Schlussrechnung zeigt die Abschlagsverrechnung selbst).
     */
    public function testOpenProgressNoticeDistinguishesSettlementState(): void
    {
        $this->withPractice(function (array $env): void {
            $this->fullPractice($env);
            $this->assertSame([], $env['billing']->orderOverview($env['orderId'], $env['office'])['openProgress'], 'Ohne Abschläge kein Hinweis.');
            $this->recordProgress($env, '1000.00', 'AB-1', '2026-12-05');
            $this->recordProgress($env, '1500.00', 'AB-2', '2026-12-12');
            $open = $env['billing']->positionSelection($env['orderId'], null, $env['office'])['openProgress'];
            $this->assertSame([['AB-1', '1000.00', '0.00', '1000.00', 'unsettled'], ['AB-2', '1500.00', '0.00', '1500.00', 'unsettled']],
                array_map(static fn (array $row): array => [$row['number'], $row['effective'], $row['deducted'], $row['open'], $row['state']], $open));
            $this->assertSame(false, array_key_exists('paid', $open[0]), 'Kein erfundener Zahlungsstatus.');

            $partial = $env['billing']->createDraft(['orderId' => $env['orderId'], 'kind' => 'partial'], $env['office']);
            $this->assertSame(2, count($partial['openProgress']));
            $env['billing']->deleteDraft($partial['id'], ['version' => $partial['version']], $env['office']);
            $available = $this->available($env);

            // Schlussrechnung verrechnet AB-1 vollständig und AB-2 mit 600 € → AB-1 entfällt, AB-2 teilweise (900 € offen).
            $draft = $this->finalDraft($env);
            $this->assertSame([], $draft['openProgress'], 'Schlussrechnung: kein zusätzlicher Hinweis.');
            $lines = array_column($draft['final']['offsets'], 'lineId');
            $draft = $this->saveDeductions($env, $draft, [[$lines[0], '1000.00'], [$lines[1], '600.00']]);
            $this->bookBilling($env, $draft, 'SR');
            $open = $env['billing']->orderOverview($env['orderId'], $env['office'])['openProgress'];
            $this->assertSame([['AB-2', '1500.00', '600.00', '900.00', 'partial']],
                array_map(static fn (array $row): array => [$row['number'], $row['effective'], $row['deducted'], $row['open'], $row['state']], $open));
            $this->assertSame('0.00', $this->available($env));
            $this->assertSame(true, $available !== '0.00', 'Der Hinweis ändert keine Berechnung.');
        });
    }

    /** Überdeckung: Abschläge über der Leistung werden sichtbar, nicht gekappt; Vorbereiten erst nach Kürzung, 0,00 € zulässig. */
    public function testOverageAndZeroFinal(): void
    {
        $this->withPractice(function (array $env): void {
            $this->fullPractice($env);
            $this->recordProgress($env, '6000.00', 'AB-1', '2026-12-05');
            $draft = $this->finalDraft($env);
            $this->assertSame(['-246.66', '246.66'], [$draft['draftNetTotal'], $draft['final']['summary']['overage']]);
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']));
            $draft = $this->saveDeductions($env, $draft, [[$draft['final']['offsets'][0]['lineId'], '5753.34']]);
            $this->assertSame('0.00', $draft['draftNetTotal']);
            $this->bookBilling($env, $draft, 'SR-0');
            $summary = $this->summary($env);
            $this->assertSame(['6000.00', '246.66', '5753.34'], [$summary['invoicedNetTotal'], $summary['openProgressNetTotal'], $summary['billedPerformanceNetTotal']],
                'Kein automatischer Ausgleich: 246,66 € bleiben als nicht verrechneter Abschlag offen.');
            $this->assertSame('5753.34', $this->forecast($env));
        });
    }

    /**
     * Mindermengen: Die Schlussrechnung enthält nur Ausgeführtes; offene Restmengen werden zusammengefasst und erst auf
     * ausdrückliche Bestätigung (mit Begründung) als entfallen entschieden – Entwurf und dessen Löschung legen nichts fest.
     */
    public function testRemaindersAreOnlyOmittedExplicitly(): void
    {
        $this->withPractice(function (array $env): void {
            $this->recognize($env, ['1.03', '2.01']);
            $forecast = $this->forecast($env);
            $draft = $this->finalDraft($env);
            $remainders = $draft['final']['remainders'];
            // 1.04 (60 m) und 2.04 (20 m) sind nicht aufgemessen: 355,80 + 98,40 = 454,20 € nicht ausgeführt.
            $this->assertSame(['2', '454.20'], [(string) $remainders['count'], $remainders['value']]);
            $this->assertSame('4949.14', $draft['final']['summary']['currentServices'], 'Keine Vertragsmengen ohne Aufmaß („Nach Vertrag“) im Vorschlag.');
            $this->assertSame($forecast, $this->forecast($env));
            $env['billing']->deleteDraft($draft['id'], ['version' => $draft['version']], $env['office']);
            $this->assertSame($forecast, $this->forecast($env), 'Löschen des Entwurfs ändert nichts.');

            $draft = $this->finalDraft($env);
            $items = array_map(static fn (array $position): array => ['key' => $position['key'], 'token' => $position['token']], $draft['final']['remainders']['positions']);
            $this->assertThrows(OrderValidationException::class, fn () => $env['quantities']->omitRemaining($env['orderId'], ['items' => $items], $env['office']));
            $env['quantities']->omitRemaining($env['orderId'], ['items' => $items, 'reasonText' => 'Laut Abnahme nicht erforderlich'], $env['office']);
            $after = $env['billing']->detail($draft['id'], $env['office']);
            $this->assertSame([0, '4949.14'], [$after['final']['remainders']['count'], $after['final']['summary']['currentServices']]);
            $this->assertSame(number_format((float) $forecast - 454.20, 2, '.', ''), $this->forecast($env), 'Nur „entfallen“ mindert die Prognose.');
            $this->assertThrows(OrderValidationException::class, fn () => $env['quantities']->omitRemaining($env['orderId'], ['items' => $items, 'reasonText' => 'erneut'], $env['office']));
        });
    }

    /** Reiner Regieauftrag: Schlussrechnung aus Rapportleistungen mit Abschlagsverrechnung. */
    public function testRegieOrderFinal(): void
    {
        $this->withPractice(function (array $env): void {
            $customer = (string) $env['pdo']->query("SELECT customer_id FROM orders WHERE id = '" . $env['orderId'] . "'")->fetchColumn();
            $regie = (string) $env['orders']->createRegie(['customerId' => $customer, 'title' => 'Regiearbeiten Test', 'orderDate' => '2026-12-01'])['id'];
            $regieEnv = ['orderId' => $regie] + $env;
            $this->evaluatedReport($regieEnv, '2026-12-15', [['Arbeitszeit Monteur', '8', 'h', '60.00']]);
            $this->recordProgress($regieEnv, '200.00', 'AB-R', '2026-12-16');
            $draft = $this->finalDraft($regieEnv);
            $this->assertSame(['480.00', '200.00', '280.00'], [$draft['final']['summary']['currentServices'], $draft['final']['summary']['deductions'], $draft['draftNetTotal']]);
            $this->assertSame(null, $draft['final']['remainders']);
            $this->bookBilling($regieEnv, $draft, 'SR-R');
            $this->assertSame(['480.00', '0.00'], [$this->summary($regieEnv)['invoicedNetTotal'], $this->summary($regieEnv)['openProgressNetTotal']]);
        });
    }

    // -------------------------------------------------------------------------

    /** @param array<string,mixed> $env */
    private function fullPractice(array $env): void
    {
        $this->recognize($env, ['1.03', '2.01']);
        $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
        $this->evaluatedReport($env, '2026-12-21', [['Arbeitszeit Monteur', '5', 'h', '60.00'], ['Zusätzliche Schalterdosen', '10', 'Stk', '5.00']]);
        $this->assertSame('5753.34', $this->forecast($env));
    }

    /** @param array<string,mixed> $env */
    private function recordProgress(array $env, string $amount, string $number, string $date): string
    {
        return (string) $env['billing']->record(['orderId' => $env['orderId'], 'kind' => 'progress', 'externalNumber' => $number, 'externalDate' => $date,
            'externalNetTotal' => $amount, 'confirm' => true], null, $env['office'])['id'];
    }

    /** @param array<string,mixed> $env @return array<string,mixed> */
    private function finalDraft(array $env): array
    {
        return $env['billing']->createDraft(['orderId' => $env['orderId'], 'kind' => 'final'], $env['office']);
    }

    /** @param array<string,mixed> $env @param array<string,mixed> $draft @param list<array{0:string,1:string}> $deductions @return array<string,mixed> */
    private function saveDeductions(array $env, array $draft, array $deductions): array
    {
        $lines = [];
        foreach ($draft['lines'] as $line) {
            if ($line['kind'] === 'position') {
                $lines[] = ['kind' => 'position', 'lineId' => $line['id'], 'quantity' => $line['quantity'], 'description' => $line['description']];
            } elseif ($line['kind'] === 'work_report_item') {
                $lines[] = ['kind' => 'work_report_item', 'workReportItemId' => $line['workReportItemId'], 'quantity' => $line['quantity'], 'description' => $line['description'],
                    'unit' => $line['unit'], 'unitPrice' => $line['unitPrice']];
            } elseif ($line['kind'] === 'amount_correction') {
                $lines[] = ['kind' => 'amount_correction', 'system' => true];
            }
        }
        foreach ($deductions as [$lineId, $amount]) {
            $lines[] = ['kind' => 'progress_deduction', 'relatedLineId' => $lineId, 'lineTotal' => $amount];
        }
        return $env['billing']->updateDraft($draft['id'], ['version' => $draft['version'], 'kind' => 'final', 'title' => $draft['title'], 'lines' => $lines], $env['office']);
    }

    /** @param array<string,mixed> $env @param array<string,mixed> $draft */
    private function bookBilling(array $env, array $draft, string $number): void
    {
        $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
        $env['billing']->book($draft['id'], ['version' => $prepared['version'], 'externalNumber' => $number . '-' . (++$this->counter), 'externalDate' => '2026-12-22',
            'externalNetTotal' => $prepared['preparedNetTotal'], 'confirm' => true], null, $env['office']);
    }

    /** @param array<string,mixed> $env @return array<string,mixed> */
    private function summary(array $env): array
    {
        return $env['billing']->orderOverview($env['orderId'], $env['office'])['summary'];
    }

    /** @param array<string,mixed> $env @return array{0:string,1:string,2:string} wirksame Abschläge, davon noch nicht verrechnet, abgerechnete Leistung */
    private function progress(array $env): array
    {
        $summary = $this->summary($env);
        return [$summary['progressNetTotal'], $summary['openProgressNetTotal'], $summary['billedPerformanceNetTotal']];
    }

    /** @param array<string,mixed> $env @return list<array<string,mixed>> */
    private function offsets(array $env, string $billingId): array
    {
        return $env['billing']->detail($billingId, $env['office'])['final']['offsets'];
    }

    /** @param array<string,mixed> $env */
    private function forecast(array $env): string
    {
        return (string) $env['billing']->orderOverview($env['orderId'], $env['office'])['forecast']['total'];
    }

    /** @param array<string,mixed> $env */
    private function available(array $env): string
    {
        $facts = $env['billing']->closureFacts($env['orderId'], $env['office']);
        return number_format((float) $facts['measurementAvailable'] + (float) $facts['reportAvailable'], 2, '.', '');
    }

    /** @param array<string,mixed> $env @return list<string> */
    private function hintKeys(array $env): array
    {
        return array_column($env['orders']->closureCheck($env['orderId'], $env['office'])['hints'], 'key');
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
}
