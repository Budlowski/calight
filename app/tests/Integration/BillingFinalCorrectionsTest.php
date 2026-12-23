<?php

declare(strict_types=1);

namespace App\Tests\Integration;

require_once __DIR__ . '/MeasurementPractice.php';

use App\Domain\Billing\BillingConflictException;
use App\Domain\Order\OrderValidationException;
use App\Tests\TestCase;

/** Phase 5.6.1: Abschlusskorrekturen der Schlussrechnung (ausschließlich Testdaten). */
final class BillingFinalCorrectionsTest extends TestCase
{
    use MeasurementPractice;

    private int $counter = 0;

    /**
     * Konkreter Fall: vorbereitete Teilrechnung hält AM3; im Schlussrechnungsentwurf wird AM3 nicht mehr angeboten,
     * die vorbereitete Teilrechnung wird angezeigt und blockiert das Vorbereiten der Schlussrechnung (und umgekehrt).
     */
    public function testPreparedPartialIsNotOfferedAndBlocksFinal(): void
    {
        $this->withPractice(function (array $env): void {
            $this->fullPractice($env);
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $am3 = $this->rootOf($view, '2026-12-20');
            $partial = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'kind' => 'partial', 'items' => $this->items($view, $am3)], $env['office']);
            $partial = $env['billing']->prepare($partial['id'], ['version' => $partial['version'], 'confirm' => true], $env['office']);

            $final = $env['billing']->createDraft(['orderId' => $env['orderId'], 'kind' => 'final'], $env['office']);
            $this->assertSame('5299.14', $final['final']['summary']['currentServices'], 'Reservierte Leistungen nicht im Vorschlag.');
            $this->assertSame(['454.20', '5753.34'], [$final['final']['summary']['preparedPerformance'], $final['final']['summary']['totalPerformance']], 'Keine Doppelzählung.');
            $this->assertSame([$partial['id']], array_column($final['final']['prepared'], 'id'));

            $selection = $env['billing']->positionSelection($env['orderId'], $final['id'], $env['office']);
            $offered = array_filter($selection['segments'], static fn (array $segment): bool => $segment['rootId'] === $am3 && (float) $segment['available'] > 0);
            $this->assertSame([], $offered, 'Reservierte Aufmaße werden nicht angeboten.');

            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->prepare($final['id'], ['version' => $final['version'], 'confirm' => true], $env['office']));

            // Nach dem Verwerfen: AM3 fehlt im Entwurf (Hinweis), Schlussrechnung vorbereitbar; danach keine weitere Teilrechnung.
            $env['billing']->discard($partial['id'], ['version' => $partial['version'], 'reason' => 'Test'], $env['office']);
            $final = $env['billing']->detail($final['id'], $env['office']);
            $this->assertSame([[], true], [$final['final']['prepared'], $final['final']['missing'] !== []]);
            $final = $env['billing']->prepare($final['id'], ['version' => $final['version'], 'confirm' => true], $env['office']);
            $other = $env['billing']->createDraft(['orderId' => $env['orderId'], 'kind' => 'partial'], $env['office']);
            $other = $env['billing']->updateDraft($other['id'], ['version' => $other['version'], 'kind' => 'partial', 'title' => 'T',
                'lines' => [['kind' => 'manual', 'description' => 'X', 'quantity' => '1', 'unitPrice' => '10']]], $env['office']);
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->prepare($other['id'], ['version' => $other['version'], 'confirm' => true], $env['office']));
        });
    }

    /** Extern erstellte Schlussrechnung nacherfassen, inklusive Abschlagsverrechnung; zweite Schlussrechnung abgewiesen. */
    public function testRecordExternalFinalWithDeduction(): void
    {
        $this->withPractice(function (array $env): void {
            $this->fullPractice($env);
            $this->record($env, 'progress', '1000.00', 'AB-1');
            $offset = $env['billing']->orderOverview($env['orderId'], $env['office'])['progressOffsets'][0];
            $this->assertThrows(BillingConflictException::class, fn () => $this->record($env, 'final', '4753.34', 'SR-X', [['relatedLineId' => $offset['lineId'], 'amount' => '1000.01']]));
            $id = $this->record($env, 'final', '4753.34', 'SR-1', [['relatedLineId' => $offset['lineId'], 'amount' => '1000.00']]);
            $this->assertSame('final', $env['billing']->detail($id, $env['office'])['kind']);
            $summary = $env['billing']->orderOverview($env['orderId'], $env['office'])['summary'];
            $this->assertSame(['5753.34', '0.00'], [$summary['invoicedNetTotal'], $summary['openProgressNetTotal']]);
            $this->assertThrows(OrderValidationException::class, fn () => $this->record($env, 'final', '10.00', 'SR-2'));
            // Spätere Zusatzleistungen bleiben als Rechnung abrechenbar.
            $this->assertSame('invoice', $env['billing']->detail($this->record($env, 'invoice', '120.00', 'R-9'), $env['office'])['kind']);
        });
    }

    /** Eine Schlussrechnung über 0,00 € lässt sich stornieren; die Abschlagsverrechnung wird wieder frei. */
    public function testZeroFinalCanBeCancelled(): void
    {
        $this->withPractice(function (array $env): void {
            $this->fullPractice($env);
            $this->record($env, 'progress', '5753.34', 'AB-1');
            $draft = $env['billing']->createDraft(['orderId' => $env['orderId'], 'kind' => 'final'], $env['office']);
            $this->assertSame('0.00', $draft['draftNetTotal']);
            $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
            $env['billing']->book($draft['id'], ['version' => $prepared['version'], 'externalNumber' => 'SR-0', 'externalDate' => '2026-12-22', 'externalNetTotal' => '0.00', 'confirm' => true], null, $env['office']);
            $this->assertSame('0.00', $env['billing']->orderOverview($env['orderId'], $env['office'])['summary']['openProgressNetTotal']);
            $env['billing']->correct($draft['id'], ['mode' => 'cancel', 'reasonCode' => 'reissue', 'releaseMode' => 'full', 'externalNetTotal' => '0.00',
                'externalNumber' => 'ST-0', 'externalDate' => '2026-12-23', 'confirm' => true], null, $env['office']);
            $overview = $env['billing']->orderOverview($env['orderId'], $env['office']);
            $this->assertSame(['5753.34', null], [$overview['summary']['openProgressNetTotal'], $overview['effectiveFinal']]);
            $next = $env['billing']->createDraft(['orderId' => $env['orderId'], 'kind' => 'final'], $env['office']);
            $this->assertSame('5753.34', $next['final']['summary']['currentServices'], 'Leistungen wieder freigegeben.');
        });
    }

    // -------------------------------------------------------------------------

    /** @param array<string,mixed> $env */
    private function fullPractice(array $env): void
    {
        $this->recognize($env, ['1.03', '2.01']);
        $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
        $this->evaluatedReport($env, '2026-12-21', [['Arbeitszeit Monteur', '5', 'h', '60.00'], ['Zusätzliche Schalterdosen', '10', 'Stk', '5.00']]);
    }

    /** @param array<string,mixed> $env @param list<array<string,string>> $deductions */
    private function record(array $env, string $kind, string $amount, string $number, array $deductions = []): string
    {
        return (string) $env['billing']->record(['orderId' => $env['orderId'], 'kind' => $kind, 'externalNumber' => $number . '-' . (++$this->counter), 'externalDate' => '2026-12-22',
            'externalNetTotal' => $amount, 'deductions' => $deductions, 'confirm' => true], null, $env['office'])['id'];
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
