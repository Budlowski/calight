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
 * Phase 5.5.3: Rechnungskorrekturen und Mengenfreigaben an Rechnungen mit Aufmaß- und Rapportleistungen
 * (Praxisfall „Elektro-Rohinstallation“, ausschließlich Testdaten). Szenarien A–R der Phasenbeschreibung.
 */
final class BillingPositionCorrectionTest extends TestCase
{
    use MeasurementPractice;

    /** A: Vollstorno der AM3-Rechnung (454,20 €) gibt alle Leistungen frei; Aufmaß unverändert; erneut abrechenbar (H). */
    public function testFullCancellationReleasesMeasurement(): void
    {
        $this->withPractice(function (array $env): void {
            $am3 = $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $invoice = $this->bookPositions($env, $this->items($view, $am3), 'RE-A', '454.20');
            $forecast = $this->forecast($env);

            $detail = $env['billing']->detail($invoice, $env['office'])['correction'];
            // Phase 5.5.4 (13.2): Stornieren und Ersetzen ist auch mit Aufmaßleistungen möglich (Übertrag auf die Ersatzrechnung).
            $this->assertSame(true, $detail['permissions']['replace']);
            $this->assertSame(2, count(array_filter($detail['items'], static fn (array $item): bool => $item['kind'] === 'position')));

            $preview = $this->correct($env, $invoice, ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'full', 'externalNetTotal' => '454.20', 'dryRun' => true]);
            $this->assertSame(true, $preview['dryRun']);
            $this->assertSame('454.20', $preview['impact']['releasedValue']);
            $this->assertSame('0.00', $this->measurementState($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am3)['availableValue'], 'Vorschau ändert nichts.');

            $result = $this->correct($env, $invoice, ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'full', 'externalNetTotal' => '454.20']);
            $after = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $this->assertSame('454.20', $this->measurementState($after, $am3)['availableValue']);
            $this->assertSame('not_billed', $this->measurementState($after, $am3)['billingState']);
            $this->assertSame('60.000', (string) $env['pdo']->query("SELECT quantity FROM measurement_items WHERE measurement_id = '" . $am3 . "' AND quantity = '60.000'")->fetchColumn(), 'Aufmaß unverändert.');
            $this->assertSame($forecast, $this->forecast($env), 'Storno mit vollständiger Freigabe lässt die Prognose unverändert.');
            $this->assertSame('cancelled', $env['billing']->detail($invoice, $env['office'])['correction']['state']['key']);

            // H: Freigegebene Leistungen erneut abrechnen; die Mengen sind danach wieder gebunden, ein zweites Mal nicht.
            $storno = $env['billing']->detail($result['createdIds'][0], $env['office']);
            $this->assertSame(true, $storno['correction']['permissions']['rebillReleased']);
            $draft = $env['billing']->draftFromReleases($result['createdIds'][0], $env['office']);
            $this->assertSame('454.20', $draft['draftNetTotal']);
            $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
            $env['billing']->book($draft['id'], ['version' => $prepared['version'], 'externalNumber' => 'RE-A3', 'externalDate' => '2026-12-22', 'externalNetTotal' => '454.20', 'confirm' => true], null, $env['office']);
            $this->assertSame('0.00', $this->measurementState($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am3)['availableValue']);
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->draftFromReleases($result['createdIds'][0], $env['office']));

            // Storno des Stornos: Freigaben sind erneut abgerechnet, eine erneute Bindung wäre doppelt.
            $this->assertThrows(OrderValidationException::class, fn () => $this->correct($env, $result['createdIds'][0], ['mode' => 'cancel', 'reasonCode' => 'other', 'reasonText' => 'Irrtum', 'externalNetTotal' => '454.20']));
        });
    }

    /** B: gemischter Storno (Aufmaße 1.964,94 € + Rapport 350 €). */
    public function testMixedCancellationReleasesMeasurementsAndReport(): void
    {
        $this->withPractice(function (array $env): void {
            $report = $this->evaluatedReport($env, '2026-12-21', [['Arbeitszeit Monteur', '5', 'h', '60.00'], ['Zusätzliche Schalterdosen', '10', 'Stk', '5.00']]);
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $am2 = $this->rootOf($view, '2026-12-17');
            $draft = $env['billing']->fromSelection(['orderId' => $env['orderId'], 'items' => $this->items($view, $am2), 'reportIds' => [$report['id']]], $env['office']);
            $invoice = $this->bookDraft($env, $draft, 'RE-B');
            $total = $draft['draftNetTotal'];
            $result = $this->correct($env, $invoice, ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'full', 'externalNetTotal' => $total]);
            $this->assertSame($total, $result['impact']['releasedValue']);
            $this->assertSame('350.00', $env['billing']->orderWorkReports($env['orderId'], $env['office'])['totals']['availableAmount']);
            $this->assertSame('not_billed', $this->measurementState($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am2)['billingState']);
            $kinds = array_count_values(array_column($env['billing']->detail($result['createdIds'][0], $env['office'])['correction']['releases'], 'kind'));
            $this->assertSame(true, ($kinds['position'] ?? 0) > 0 && ($kinds['work_report_item'] ?? 0) === 2);
        });
    }

    /** C, R: Kulanz 100 € ohne Freigabe ist endgültiger Nachlass; Prognose 5.753,34 → 5.653,34 €. */
    public function testGoodwillWithoutReleaseReducesForecast(): void
    {
        $this->withPractice(function (array $env): void {
            $this->recognize($env, ['1.03', '2.01']);
            $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
            $this->evaluatedReport($env, '2026-12-21', [['Arbeitszeit Monteur', '5', 'h', '60.00'], ['Zusätzliche Schalterdosen', '10', 'Stk', '5.00']]);
            $this->assertSame('5753.34', $this->forecast($env), '4.936,08 + 467,26 + 350,00.');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $invoice = $this->bookPositions($env, $this->allAvailable($view), 'RE-C', '5403.34');
            $this->assertSame('5753.34', $this->forecast($env));
            $result = $this->correct($env, $invoice, ['mode' => 'correct', 'reasonCode' => 'goodwill', 'releaseMode' => 'none', 'externalNetTotal' => '100.00']);
            $this->assertSame([], $result['impact']['releasedItems']);
            $this->assertSame('5653.34', $this->forecast($env));
            $this->assertSame([], array_filter($env['billing']->positionSelection($env['orderId'], null, $env['office'])['segments'], static fn (array $s): bool => (float) $s['available'] > 0 && $s['reason'] === null));
        });
    }

    /** D, E, F, G: 100 m × 9,65 €; 20 m freigeben, mit 50 € Kulanz; mehrere Teilkorrekturen; Storno danach. */
    public function testPartialReleasesAndLaterCancellation(): void
    {
        $this->withPractice(function (array $env): void {
            $key = $env['keys']['1.02'];
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $items = array_values(array_filter($this->allAvailable($view), static fn (array $item): bool => self::segmentKey($view, $item['segment']) === $key));
            $invoice = $this->bookPositions($env, $items, 'RE-D', '965.00');
            $group = $this->group($env, $invoice, $key);
            $this->assertSame('100.000', $group['releasableQuantity']);

            // D: 20 m freigeben, Gutschrift 193,00 € – der jüngste Aufmaßanteil (AM2) wird zuerst frei.
            $d = $this->correct($env, $invoice, ['mode' => 'correct', 'reasonCode' => 'quantity_error', 'releaseMode' => 'partial', 'externalNetTotal' => '193.00',
                'releases' => [['itemId' => $group['itemId'], 'quantity' => '20']]]);
            $this->assertSame('193.00', $d['impact']['releasedValue']);
            $release = $env['billing']->detail($d['createdIds'][0], $env['office'])['correction']['releases'][0];
            $this->assertSame(['20.000', '193.00'], [$release['quantity'], $release['amount']]);
            $this->assertSame('2026-12-17', (string) $env['pdo']->query("SELECT m.measurement_date FROM billing_measurement_shares s JOIN measurements m ON m.id = s.measurement_id WHERE s.release_id IS NOT NULL")->fetchColumn());
            $this->assertSame('80.000', $this->group($env, $invoice, $key)['releasableQuantity']);
            $forecast = $this->forecast($env);

            // E: 20 m freigeben + 50 € Kulanz in einer Korrektur (243,00 €): nur die Differenz mindert die Prognose.
            $e = $this->correct($env, $invoice, ['mode' => 'correct', 'reasonCode' => 'quantity_error', 'releaseMode' => 'partial', 'externalNetTotal' => '243.00',
                'releases' => [['itemId' => $group['itemId'], 'quantity' => '20']]]);
            $this->assertSame('193.00', $e['impact']['releasedValue']);
            $this->assertSame(self::minus($forecast, '50.00'), $this->forecast($env));

            // F: Mehr freigeben als noch gebunden ist unzulässig; Korrekturbetrag höchstens Restbetrag.
            $this->assertThrows(OrderValidationException::class, fn () => $this->correct($env, $invoice, ['mode' => 'correct', 'reasonCode' => 'quantity_error', 'releaseMode' => 'partial',
                'externalNetTotal' => '10.00', 'releases' => [['itemId' => $group['itemId'], 'quantity' => '61']]]));
            $this->assertThrows(OrderValidationException::class, fn () => $this->correct($env, $invoice, ['mode' => 'correct', 'reasonCode' => 'goodwill', 'releaseMode' => 'none', 'externalNetTotal' => '600.00']));
            $this->assertSame('60.000', $this->group($env, $invoice, $key)['releasableQuantity']);

            // G: Storno nach Teilkorrekturen umfasst nur den Rest (529,00 €) und gibt nur die restlichen 60 m frei.
            $this->assertThrows(OrderValidationException::class, fn () => $this->correct($env, $invoice, ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'full', 'externalNetTotal' => '965.00']));
            $g = $this->correct($env, $invoice, ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'full', 'externalNetTotal' => '529.00']);
            $this->assertSame('579.00', $g['impact']['releasedValue']);
            // Vollständig freigegeben: die Position ist mit dem Beleg nicht mehr gebunden und wird nicht mehr angeboten.
            $this->assertThrows(\RuntimeException::class, fn () => $this->group($env, $invoice, $key));
            $segments = array_filter($env['billing']->positionSelection($env['orderId'], null, $env['office'])['segments'], static fn (array $s): bool => $s['key'] === $key);
            $this->assertSame('100.000', number_format(array_sum(array_map(static fn (array $s): float => (float) $s['available'], $segments)), 3, '.', ''), 'Keine doppelte Freigabe.');
        });
    }

    /** I: abweichender externer Betrag; Mengen gebunden, Differenz sichtbar, Prognose nach Ist. J: Rechnung ohne Zuordnung. */
    public function testDeviatingAmountAndUnassignedInvoice(): void
    {
        $this->withPractice(function (array $env): void {
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $am1 = $this->rootOf($view, '2026-12-10');
            $draft = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $this->items($view, $am1)], $env['office']);
            $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
            $booked = $env['billing']->book($draft['id'], ['version' => $prepared['version'], 'externalNumber' => 'RE-I', 'externalDate' => '2026-12-22',
                'externalNetTotal' => self::minus($draft['draftNetTotal'], '14.94'), 'differenceKind' => 'discount', 'differenceReason' => 'Nachlass laut Rechnung', 'confirm' => true], null, $env['office']);
            $this->assertSame('booked', $booked['status']);
            $this->assertSame('0.00', $this->measurementState($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am1)['availableValue']);
            $this->assertSame('14.94', $env['billing']->orderOverview($env['orderId'], $env['office'])['forecast']['deductionValue']);

            $recorded = $env['billing']->record(['orderId' => $env['orderId'], 'kind' => 'invoice', 'externalNumber' => 'RE-J', 'externalDate' => '2026-12-22', 'externalNetTotal' => '300.00', 'confirm' => true], null, $env['office']);
            $detail = $env['billing']->detail($recorded['id'], $env['office'])['correction'];
            $this->assertSame([], $detail['items']);
            $this->correct($env, $recorded['id'], ['mode' => 'correct', 'reasonCode' => 'goodwill', 'releaseMode' => 'none', 'externalNetTotal' => '50.00']);
            $this->assertThrows(OrderValidationException::class, fn () => $this->correct($env, $recorded['id'], ['mode' => 'correct', 'reasonCode' => 'quantity_error', 'releaseMode' => 'partial',
                'externalNetTotal' => '50.00', 'releases' => [['itemId' => 'p:unbekannt|', 'quantity' => '1']]]), 'Keine erfundenen Mengen.');
        });
    }

    /** L: abgeschlossener Auftrag – Betragskorrektur ohne Wiedereröffnung, Freigabe nur Admin und mit Wiedereröffnung. */
    public function testClosedOrderReopensOnRelease(): void
    {
        $this->withPractice(function (array $env): void {
            $this->recognize($env, ['1.03', '2.01']);
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $invoice = $this->bookPositions($env, $this->allAvailable($view), 'RE-L', null);
            $orderStatus = $env['orders']->detail($env['orderId'])['status'];
            if ($orderStatus === 'open') {
                $env['orders']->changeStatus($env['orderId'], 'open', 'in_progress');
            }
            $env['orders']->changeStatus($env['orderId'], 'in_progress', 'completed', true, $env['office']);
            $env['orders']->closeBilling($env['orderId'], 'complete', 'Abgerechnet', true, $env['office']);

            $this->correct($env, $invoice, ['mode' => 'correct', 'reasonCode' => 'goodwill', 'releaseMode' => 'none', 'externalNetTotal' => '10.00']);
            $this->assertSame(true, $this->closedAt($env) !== null, 'Betragskorrektur ohne Wiedereröffnung.');
            $this->assertThrows(OrderValidationException::class, fn () => $this->correct($env, $invoice, ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'full', 'externalNetTotal' => self::remaining($env, $invoice)]));
            $this->assertSame(true, $this->closedAt($env) !== null);

            $admin = $this->user($env['pdo'], 'admin', '2026-12-01T08:00:00Z');
            $preview = $this->correct($env, $invoice, ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'full', 'externalNetTotal' => self::remaining($env, $invoice), 'dryRun' => true], $admin);
            $this->assertSame(true, $preview['impact']['reopensBilling']);
            $this->assertSame(true, $this->closedAt($env) !== null);
            $this->correct($env, $invoice, ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'full', 'externalNetTotal' => self::remaining($env, $invoice)], $admin);
            $this->assertSame(null, $this->closedAt($env));
            $this->assertSame(1, (int) $env['pdo']->query("SELECT COUNT(*) FROM order_billing_history WHERE action = 'reopen' AND order_id = '" . $env['orderId'] . "'")->fetchColumn());
        });
    }

    /** M, N, O: Berichtigung ohne Korrekturbeleg; veralteter Stand und Doppelabsendung; Berechtigungen; DB-Grenze. */
    public function testReferenceConflictsPermissionsAndTriggers(): void
    {
        $this->withPractice(function (array $env): void {
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $am2 = $this->rootOf($view, '2026-12-17');
            $invoice = $this->bookPositions($env, $this->items($view, $am2), 'RE-M', null);
            $count = (int) $env['pdo']->query('SELECT COUNT(*) FROM billings')->fetchColumn();
            $current = $env['billing']->detail($invoice, $env['office']);
            $env['billing']->correctReference($invoice, ['version' => $current['version'], 'externalNumber' => 'RE-M-KORR', 'externalDate' => '2026-12-20',
                'externalNetTotal' => $current['externalNetTotal'], 'reason' => 'Tippfehler in der Rechnungsnummer'], null, $env['office']);
            $this->assertSame('RE-M-KORR', $env['billing']->detail($invoice, $env['office'])['externalNumber']);
            $this->assertSame($count, (int) $env['pdo']->query('SELECT COUNT(*) FROM billings')->fetchColumn(), 'Berichtigung erzeugt keinen Korrekturbeleg.');

            $remaining = self::remaining($env, $invoice);
            $group = $env['billing']->detail($invoice, $env['office'])['correction']['items'][0];
            $input = ['mode' => 'correct', 'reasonCode' => 'quantity_error', 'releaseMode' => 'partial', 'externalNetTotal' => '1.00', 'expectedRemaining' => $remaining,
                'releases' => [['itemId' => $group['itemId'], 'quantity' => '1']]];
            $this->correct($env, $invoice, $input);
            $this->assertThrows(BillingConflictException::class, fn () => $this->correct($env, $invoice, ['externalNumber' => 'GS-2'] + $input), 'Doppelte Absendung mit altem Stand.');

            $this->assertThrows(AccessDeniedException::class, fn () => $this->correct($env, $invoice, ['mode' => 'correct', 'reasonCode' => 'goodwill', 'releaseMode' => 'none', 'externalNetTotal' => '1.00'], $env['technician']));
            $this->assertThrows(AccessDeniedException::class, fn () => $env['billing']->detail($invoice, $env['technician']));

            // Datenbankgrenze: Freigabe über die abgerechnete Menge hinaus wird auch ohne Dienst abgewiesen.
            $release = $env['pdo']->query("SELECT * FROM billing_releases WHERE target_kind = 'position' LIMIT 1")->fetch();
            $copy = array_filter($release, static fn ($key): bool => is_string($key), ARRAY_FILTER_USE_KEY);
            $copy['id'] = 'x-' . $copy['id'];
            $copy['quantity'] = '999.000';
            $columns = array_keys($copy);
            $this->assertThrows(PDOException::class, fn () => $env['pdo']->prepare('INSERT INTO billing_releases(' . implode(',', $columns) . ') VALUES(:' . implode(',:', $columns) . ')')->execute($copy));
        });
    }

    /** K: kumulative Rechnung (D11) bleibt unverändert korrigierbar; P: anerkannte Mehrmengen; Q: Altbestand ohne Positionen. */
    public function testCumulativeOverrunsAndLegacy(): void
    {
        $this->withPractice(function (array $env): void {
            $this->recognize($env, ['1.03', '2.01']);
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $overrun = array_values(array_filter($this->allAvailable($view), fn (array $item): bool => self::segmentKey($view, $item['segment']) === $env['keys']['1.03']));
            $draft = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $overrun], $env['office']);
            $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
            $env['billing']->book($draft['id'], ['version' => $prepared['version'], 'externalNumber' => 'RE-K', 'externalDate' => '2026-12-22', 'externalNetTotal' => $draft['draftNetTotal'],
                'cumulativeNetTotal' => $draft['draftNetTotal'], 'cumulativePreviousNetTotal' => '0.00', 'confirm' => true], null, $env['office']);
            $groups = array_values(array_filter($env['billing']->detail($draft['id'], $env['office'])['correction']['items'], static fn (array $item): bool => $item['kind'] === 'position'));
            $this->assertSame(true, $groups !== []);
            $this->assertSame($draft['draftNetTotal'], number_format(array_sum(array_map(static fn (array $g): float => (float) $g['releasableAmount'], $groups)), 2, '.', ''));
            $result = $this->correct($env, $draft['id'], ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'full', 'externalNetTotal' => $draft['draftNetTotal']]);
            $this->assertSame($draft['draftNetTotal'], $result['impact']['releasedValue']);
            $again = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            // P: Zum Vertragspreis anerkannte Mehrmengen liegen in der Vertragspreisgrundlage (D10, PositionBillingState); der Storno gibt
            // genau die abgerechnete Menge frei, die anerkannte Mehrmenge (18 Stk.) bleibt über withinQuantity getrennt nachvollziehbar.
            $segments = array_values(array_filter($again['segments'], fn (array $s): bool => $s['key'] === $env['keys']['1.03'] && $s['pot'] === $env['keys']['1.03'] . '#contract'));
            $sum = static fn (callable $field): string => number_format(array_sum(array_map($field, $segments)), 3, '.', '');
            $this->assertSame(number_format(array_sum(array_map(static fn (array $item): float => (float) $item['quantity'], $overrun)), 3, '.', ''),
                $sum(static fn (array $s): float => (float) $s['available']), 'Vollständige Freigabe der abgerechneten Menge.');
            $this->assertSame('18.000', $sum(static fn (array $s): float => (float) $s['quantity'] - (float) $s['withinQuantity']), 'Vertragsmenge und anerkannte Mehrmenge getrennt.');

            $legacy = $env['billing']->record(['orderId' => $env['orderId'], 'kind' => 'invoice', 'externalNumber' => 'ALT-1', 'externalDate' => '2026-01-15', 'externalNetTotal' => '120.00', 'confirm' => true], null, $env['office']);
            // Ohne Leistungszuordnung: vollständige Freigabe gibt nichts frei, der Storno bleibt reine Betragsbuchung.
            $storno = $this->correct($env, $legacy['id'], ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'full', 'externalNetTotal' => '120.00']);
            $this->assertSame('0.00', $storno['impact']['releasedValue']);
        });
    }

    /** @param array<string,mixed> $env @param array<string,mixed> $input @param array<string,mixed>|null $actor @return array<string,mixed> */
    private function correct(array $env, string $id, array $input, ?array $actor = null): array
    {
        static $number = 0;
        $number++;
        return $env['billing']->correct($id, $input + ['externalNumber' => 'GS-' . $number, 'externalDate' => '2026-12-22', 'confirm' => true], null, $actor ?? $env['office']);
    }

    /** @param array<string,mixed> $env @param list<array<string,string>> $items */
    private function bookPositions(array $env, array $items, string $number, ?string $net): string
    {
        return $this->bookDraft($env, $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $items], $env['office']), $number, $net);
    }

    /** @param array<string,mixed> $env @param array<string,mixed> $draft */
    private function bookDraft(array $env, array $draft, string $number, ?string $net = null): string
    {
        $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
        $env['billing']->book($draft['id'], ['version' => $prepared['version'], 'externalNumber' => $number, 'externalDate' => '2026-12-21',
            'externalNetTotal' => $net ?? $draft['draftNetTotal'], 'confirm' => true], null, $env['office']);
        return (string) $draft['id'];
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
    private static function segmentKey(array $view, string $segment): string
    {
        foreach ($view['segments'] as $row) {
            if ($row['id'] === $segment) {
                return (string) $row['key'];
            }
        }
        return '';
    }

    /** @param array<string,mixed> $env */
    private function closedAt(array $env): ?string
    {
        $value = $env['pdo']->query("SELECT billing_closed_at FROM orders WHERE id = '" . $env['orderId'] . "'")->fetchColumn();
        return $value === null || $value === false ? null : (string) $value;
    }

    /** @param array<string,mixed> $env */
    private static function remaining(array $env, string $invoice): string
    {
        return (string) $env['billing']->detail($invoice, $env['office'])['correction']['state']['remainingNetTotal'];
    }

    private static function minus(string $a, string $b): string
    {
        return number_format(round((float) $a - (float) $b, 2), 2, '.', '');
    }
}
