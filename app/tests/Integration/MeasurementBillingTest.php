<?php

declare(strict_types=1);

namespace App\Tests\Integration;

require_once __DIR__ . '/MeasurementPractice.php';

use App\Application\BillingService;
use App\Application\MeasurementService;
use App\Application\ModuleService;
use App\Application\OfferPdfService;
use App\Application\OfferService;
use App\Application\OrderService;
use App\Application\PositionBillingService;
use App\Application\QuantityDecisionService;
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
use App\Infrastructure\Persistence\MeasurementRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Infrastructure\Persistence\OfferJsonStore;
use App\Infrastructure\Persistence\OfferRepository;
use App\Infrastructure\Persistence\OrderRepository;
use App\Infrastructure\Persistence\PositionBillingRepository;
use App\Infrastructure\Persistence\ObjectLookupRepository;
use App\Infrastructure\Persistence\QuantityDecisionRepository;
use App\Infrastructure\Persistence\WorkReportRepository;
use App\Support\Uuid;
use App\Tests\TestCase;
use PDO;
use PDOException;

/**
 * Phase 5.5.2: Abrechnung aus Aufmaßen am Praxisfall „Elektro-Rohinstallation“ (ausschließlich Testdaten,
 * gleiche Ausgangslage wie QuantityDecisionTest). AM3 erfasst die offenen Restmengen 1.04 (+60 m) und
 * 2.04 (+20 m) = 454,20 €.
 */
final class MeasurementBillingTest extends TestCase
{
    use MeasurementPractice;

    /** AM3 einzeln abrechnen: 454,20 €, eine Zeile je Position, Leistungszeitraum aus dem Aufmaß. */
    public function testPracticeCaseBillsThirdMeasurement(): void
    {
        $this->withPractice(function (array $env): void {
            $am3 = $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $state = $this->measurementState($view, $am3);
            $this->assertSame('not_billed', $state['billingState']);
            $this->assertSame('454.20', $state['availableValue']);
            $this->assertSame(0, count(array_filter($view['segments'], fn (array $segment): bool => $segment['rootId'] === $am3 && $segment['reason'] === 'unclarified')));

            $draft = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $this->items($view, $am3)], $env['office']);
            $this->assertSame('454.20', $draft['draftNetTotal']);
            $this->assertSame(2, count(array_filter($draft['lines'], static fn (array $line): bool => $line['kind'] === 'position')));
            $this->assertSame('2026-12-20', $draft['periodFrom']);
            $this->assertSame('2026-12-20', $draft['periodTo']);
            $this->assertSame(true, $draft['permissions']['addPositions']);

            // Entwürfe reservieren nichts; vorbereitet ist AM3 reserviert, erneute Auswahl leer.
            $this->assertSame('454.20', $this->measurementState($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am3)['availableValue']);
            $env['billing']->prepare($draft['id'], ['version' => $draft['version']], $env['office']);
            $after = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $this->assertSame('0.00', $this->measurementState($after, $am3)['availableValue']);
            $this->assertSame('454.20', $this->measurementState($after, $am3)['reservedValue']);
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $this->items($view, $am3)], $env['office']));
        });
    }

    /** Zwei Entwürfe mit denselben Anteilen: der zweite scheitert beim Vorbereiten mit Konflikt (409). */
    public function testConcurrentDraftsConflictOnPrepare(): void
    {
        $this->withPractice(function (array $env): void {
            $am3 = $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $first = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $this->items($view, $am3)], $env['office']);
            $second = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $this->items($view, $am3)], $env['office']);
            $env['billing']->prepare($first['id'], ['version' => $first['version']], $env['office']);
            $this->assertThrows(BillingConflictException::class, fn () => $env['billing']->prepare($second['id'], ['version' => $second['version']], $env['office']));
            $detail = $env['billing']->detail($second['id'], $env['office']);
            $this->assertSame(true, count($detail['positionConflicts']) > 0, 'Konflikt wird im Editor angezeigt.');
        });
    }

    /** Ungeklärte Mehrmengen sind nicht abrechenbar; nach Anerkennung zum Vertragspreis schon (eine Zeile je Preisgrundlage). */
    public function testUnclarifiedOverrunsBlockedUntilRecognized(): void
    {
        $this->withPractice(function (array $env): void {
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $key = $env['keys']['1.03'];
            $this->assertSame('18.000', $view['positions'][array_search($key, array_column($view['positions'], 'key'), true)]['unclarifiedQuantity']);
            $overview = $env['quantities']->overview($env['orderId'], $env['office']);
            $items = [];
            foreach (['1.03', '2.01'] as $number) {
                $items[] = ['key' => $env['keys'][$number], 'token' => $overview['positions'][$env['keys'][$number]]['token']];
            }
            $env['quantities']->recognizeAll($env['orderId'], ['items' => $items], $env['office']);
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $all = array_values(array_map(static fn (array $segment): array => ['segment' => $segment['id'], 'quantity' => $segment['available']],
                array_filter($view['segments'], static fn (array $segment): bool => $segment['pot'] !== null && (float) $segment['available'] > 0 && $segment['reason'] === null)));
            $draft = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $all], $env['office']);
            $this->assertSame('4949.14', $draft['draftNetTotal'], 'Innerhalb des Vertrags 4.481,88 € + anerkannte Mehrmengen 467,26 €.');
            $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
            $booked = $env['billing']->book($draft['id'], ['version' => $prepared['version'], 'externalNumber' => 'RE-TEST-1', 'externalDate' => '2026-12-21', 'externalNetTotal' => '4949.14'], null, $env['office']);
            $this->assertSame('booked', $booked['status']);
            $summary = $env['billing']->positionSelection($env['orderId'], null, $env['office'])['summary'];
            $this->assertSame('467.26', $summary['billedOverrunNetTotal']);
        });
    }

    /** D10: Teilmengen derselben Preisgrundlage ergeben in Summe genau round(Gesamtmenge × Preis). */
    public function testRoundingPerPriceBasis(): void
    {
        $this->withPractice(function (array $env): void {
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $segment = array_values(array_filter($view['segments'], fn (array $entry): bool => $entry['key'] === $env['keys']['2.01'] && $entry['reason'] === null && (float) $entry['available'] > 0))[0];
            $totals = [];
            foreach (['0.333', '0.333', '0.334'] as $quantity) {
                $draft = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => [['segment' => $segment['id'], 'quantity' => $quantity]]], $env['office']);
                $env['billing']->prepare($draft['id'], ['version' => $draft['version']], $env['office']);
                $totals[] = $draft['draftNetTotal'];
            }
            $this->assertSame('3.29', number_format(array_sum(array_map('floatval', $totals)), 2, '.', ''), 'Summe der Teilrechnungen = round(1 × 3,29).');
        });
    }

    /** Datenbankschutz: Anteile über die Kapazität hinaus scheitern auch ohne Service (Trigger). */
    public function testCapacityTriggerRejectsOverbilling(): void
    {
        $this->withPractice(function (array $env): void {
            $am3 = $this->complete($env, [['1.04', '60']], '2026-12-20');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $draft = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $this->items($view, $am3)], $env['office']);
            $line = array_values(array_filter($draft['lines'], static fn (array $entry): bool => $entry['kind'] === 'position'))[0];
            $env['pdo']->prepare('UPDATE billing_lines SET quantity = :quantity WHERE id = :id')->execute(['quantity' => '61.000', 'id' => $line['id']]);
            $failed = false;
            try {
                $env['pdo']->prepare("UPDATE billings SET status = 'prepared' WHERE id = :id")->execute(['id' => $draft['id']]);
            } catch (PDOException) {
                $failed = true;
            }
            $this->assertSame(true, $failed, 'Menge ungleich Anteilen bzw. über Kapazität wird abgewiesen.');
        });
    }

    /** Monteure erhalten keine Abrechnungsdaten; abgeschlossene Aufmaße behalten eine feste Reihenfolge. */
    public function testPermissionsAndCompletionSequence(): void
    {
        $this->withPractice(function (array $env): void {
            $this->assertThrows(AccessDeniedException::class, fn () => $env['billing']->positionSelection($env['orderId'], null, $env['technician']));
            $this->assertThrows(AccessDeniedException::class, fn () => $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => [['segment' => 'x', 'quantity' => '1']]], $env['technician']));
            $sequences = $env['pdo']->query("SELECT completion_sequence FROM measurements WHERE status = 'completed' ORDER BY completion_sequence")->fetchAll(PDO::FETCH_COLUMN);
            $this->assertSame(['1', '2'], array_map('strval', $sequences));
            $failed = false;
            try {
                $env['pdo']->exec("UPDATE measurements SET completion_sequence = 9 WHERE completion_sequence = 1");
            } catch (PDOException) {
                $failed = true;
            }
            $this->assertSame(true, $failed, 'Abschlussreihenfolge ist unveränderlich.');
        });
    }

    /**
     * Phase 5.5.2.1, Praxisfall 1: alle drei Aufmaße mit anerkannten Mehrmengen ergeben 9 Zeilen und 5.403,34 €;
     * „Nach Vertrag“ bietet nichts an, weil alle Vertragspositionen aufgemessen sind (D6); drei Leistungsnachweise.
     */
    public function testPracticeCaseAllMeasurementsAndNoContractBasis(): void
    {
        $this->withPractice(function (array $env): void {
            $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
            $this->recognize($env, ['1.03', '2.01']);
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $this->assertSame([], array_values(array_filter($view['pots'], static fn (array $pot): bool => $pot['byContract'])), 'D6: keine Vertragsabrechnung für aufgemessene Positionen.');
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->fromPositions(['orderId' => $env['orderId'],
                'confirmContract' => true, 'items' => [['pot' => $env['keys']['2.01'] . '#contract', 'basis' => 'contract', 'quantity' => '1']]], $env['office']));
            $draft = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $this->allAvailable($view)], $env['office']);
            $this->assertSame('5403.34', $draft['draftNetTotal']);
            $this->assertSame(9, count(array_filter($draft['lines'], static fn (array $line): bool => $line['kind'] === 'position')));
            $this->assertSame(3, count($draft['measurementEvidence']), 'Leistungsnachweise: drei Aufmaße.');
            // Entwurf reserviert nichts; die Auswahl erkennt ihn als bestehenden Entwurf (Überschneidung).
            $again = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $this->assertSame(1, count($again['drafts']));
            $this->assertSame('5403.34', $again['drafts'][0]['netTotal']);
            $this->assertSame(true, count($again['drafts'][0]['segments']) > 0, 'Entwurf nennt seine Leistungsanteile (Überschneidungserkennung).');
            // Doppelübernahme in denselben Entwurf wird abgewiesen.
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->fromPositions(['orderId' => $env['orderId'], 'billingId' => $draft['id'],
                'version' => $draft['version'], 'items' => $this->allAvailable($view)], $env['office']));
        });
    }

    /** D6 teilweise: nur unaufgemessene Positionen sind „nach Vertrag“ abrechenbar; Nullzeilen zählen nicht als aufgemessen. */
    public function testContractBasisOnlyForUnmeasuredPositions(): void
    {
        $this->withPractice(function (array $env): void {
            // 2.04 wurde bisher nie aufgemessen; eine Nullzeile in einem Aufmaß ändert daran nichts.
            $this->complete($env, [['2.04', '0'], ['1.04', '5']], '2026-12-20');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $contract = array_values(array_filter($view['pots'], static fn (array $pot): bool => $pot['byContract']));
            $this->assertSame([$env['keys']['2.04']], array_values(array_unique(array_column($contract, 'key'))));
            $draft = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'confirmContract' => true, 'items' => [['pot' => $env['keys']['2.04'] . '#contract', 'basis' => 'contract', 'quantity' => '20']]], $env['office']);
            $this->assertSame('98.40', $draft['draftNetTotal']);
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->fromPositions(['orderId' => $env['orderId'],
                'confirmContract' => true, 'items' => [['pot' => $env['keys']['2.04'] . '#contract', 'basis' => 'contract', 'quantity' => '21']]], $env['office']), 'Keine Überschreitung über „Nach Vertrag“.');
        });
    }

    /** Erstes Aufmaß nach Vertragsabrechnung: die nach Vertrag berechnete Menge wird angerechnet, nichts doppelt. */
    public function testMeasurementAfterContractBillingCountsConsumedQuantity(): void
    {
        $this->withPractice(function (array $env): void {
            $draft = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'confirmContract' => true, 'items' => [['pot' => $env['keys']['2.04'] . '#contract', 'basis' => 'contract', 'quantity' => '20']]], $env['office']);
            $env['billing']->prepare($draft['id'], ['version' => $draft['version']], $env['office']);
            $am3 = $this->complete($env, [['2.04', '20']], '2026-12-20');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $this->assertSame('0.00', $this->measurementState($view, $am3)['availableValue'], 'Vertraglich berechnete Menge verbraucht das spätere Aufmaß.');
        });
    }

    /** D11: kumulierte Fremdrechnung – nur die Differenz zählt; falsche Angaben werden verständlich abgewiesen. */
    public function testCumulativeExternalInvoice(): void
    {
        $this->withPractice(function (array $env): void {
            $am3 = $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $draft = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $this->items($view, $am3)], $env['office']);
            $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version']], $env['office']);
            $base = ['version' => $prepared['version'], 'externalNumber' => 'RE-KUM-3', 'externalDate' => '2026-12-22', 'externalNetTotal' => '454.20', 'cumulative' => true];
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->book($draft['id'], $base + ['cumulativeNetTotal' => '5000.00', 'cumulativePreviousNetTotal' => '4500.00'], null, $env['office']));
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->book($draft['id'], $base + ['cumulativeNetTotal' => '100.00', 'cumulativePreviousNetTotal' => '200.00'], null, $env['office']));
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->book($draft['id'], $base + ['cumulativePreviousNetTotal' => '200.00'], null, $env['office']));
            $booked = $env['billing']->book($draft['id'], $base + ['cumulativeNetTotal' => '5403.34', 'cumulativePreviousNetTotal' => '4949.14'], null, $env['office']);
            $this->assertSame('booked', $booked['status']);
            $this->assertSame('5403.34', $booked['cumulativeNetTotal']);
            $this->assertSame('4949.14', $booked['cumulativePreviousNetTotal']);
            $this->assertSame('454.20', $booked['externalNetTotal'], 'Als Umsatz zählt nur der neu berechnete Betrag.');
        });
    }

    /** Regieaufträge und Aufträge ohne Angebot öffnen dieselbe Auswahl ohne Fehler (leere Leistungsübersicht). */
    public function testSelectionAndOrderChoices(): void
    {
        $this->withPractice(function (array $env): void {
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $this->assertSame(true, isset($view['order']['type']));
            $this->assertSame([], $view['drafts']);
            $choices = $env['billing']->orderChoices('Elektro', $env['office']);
            $this->assertSame([$env['orderId']], array_column($choices, 'id'));
            $this->assertSame([], $env['billing']->orderChoices('gibt-es-nicht-xyz', $env['office']));
            $this->assertThrows(AccessDeniedException::class, fn () => $env['billing']->orderChoices('', $env['technician']));
        });
    }

    /**
     * Phase 5.5.2.2: gemeinsame Auswahl aus Aufmaßen und Rapporten in einem Schritt (POST /api/billings/from-selection).
     * Praxisfall gemischt: RP = 5 h × 60 + 10 Stk × 5 = 350,00; AM3 + Rapport = 804,20; alles = 5.753,34.
     */
    public function testMixedSelectionMeasurementsAndReport(): void
    {
        $this->withPractice(function (array $env): void {
            $am3 = $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
            $report = $this->evaluatedReport($env, '2026-12-21', [['Arbeitszeit Monteur', '5', 'h', '60.00'], ['Zusätzliche Schalterdosen', '10', 'Stk', '5.00']]);
            $overview = $env['billing']->orderWorkReports($env['orderId'], $env['office']);
            $this->assertSame('350.00', $overview['totals']['availableAmount']);
            $items = array_column($overview['reports'][0]['items'], 'id');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);

            $onlyReport = $env['billing']->fromSelection(['orderId' => $env['orderId'], 'reportIds' => [$report['id']]], $env['office']);
            $this->assertSame('350.00', $onlyReport['draftNetTotal']);
            $mixed = $env['billing']->fromSelection(['orderId' => $env['orderId'], 'items' => $this->items($view, $am3), 'reportIds' => [$report['id']]], $env['office']);
            $this->assertSame('804.20', $mixed['draftNetTotal']);
            $this->assertSame([2, 2], [count(array_filter($mixed['lines'], static fn (array $line): bool => $line['kind'] === 'position')),
                count(array_filter($mixed['lines'], static fn (array $line): bool => $line['kind'] === 'work_report_item'))]);
            $this->assertSame(['2026-12-20', '2026-12-21'], [$mixed['periodFrom'], $mixed['periodTo']], 'Zeitraum über alle Nachweise.');
            $this->assertSame(true, str_contains((string) ($mixed['periodHint'] ?? ''), 'zusammengefasst aus 1 Aufmaß und 1 Rapport'));

            // Teilmengen je Rapportleistung; mehr als verfügbar und leere Auswahl werden abgewiesen.
            $partial = $env['billing']->fromSelection(['orderId' => $env['orderId'], 'reportIds' => [$report['id']], 'reportItems' => [['itemId' => $items[0], 'quantity' => '2.000']]], $env['office']);
            $this->assertSame('120.00', $partial['draftNetTotal']);
            $this->assertSame('2.000', $partial['lines'][0]['quantity']);
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->fromSelection(['orderId' => $env['orderId'], 'reportIds' => [$report['id']],
                'reportItems' => [['itemId' => $items[0], 'quantity' => '6.000']]], $env['office']), 'Mehr als verfügbar.');
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->fromSelection(['orderId' => $env['orderId'], 'reportIds' => [$report['id']],
                'reportItems' => [['itemId' => $items[0], 'quantity' => '1,5']]], $env['office']), 'Nur kanonisches API-Format.');
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->fromSelection(['orderId' => $env['orderId']], $env['office']));
            $this->assertThrows(AccessDeniedException::class, fn () => $env['billing']->fromSelection(['orderId' => $env['orderId'], 'reportIds' => [$report['id']]], $env['technician']));

            // Alles: neun Aufmaßzeilen plus zwei Rapportzeilen = 5.753,34; Vorbereiten reserviert beides.
            // Die Rapportleistungen übersteigen den Auftragswert: Vorbereiten braucht die übliche Bestätigung.
            $this->recognize($env, ['1.03', '2.01']);
            $all = $env['billing']->fromSelection(['orderId' => $env['orderId'], 'items' => $this->allAvailable($env['billing']->positionSelection($env['orderId'], null, $env['office'])),
                'reportIds' => [$report['id']]], $env['office']);
            $this->assertSame('5753.34', $all['draftNetTotal']);
            $this->assertSame(11, count($all['lines']));
            $env['billing']->prepare($all['id'], ['version' => $all['version'], 'confirm' => true], $env['office']);
            $after = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $this->assertSame('0.00', $after['totals']['availableValue']);
            $this->assertSame('0.00', $env['billing']->orderWorkReports($env['orderId'], $env['office'])['totals']['availableAmount']);
            $this->assertThrows(BillingConflictException::class, fn () => $env['billing']->prepare($mixed['id'], ['version' => $mixed['version'], 'confirm' => true], $env['office']), 'Paralleler Entwurf: Konflikt beim Vorbereiten.');
        });
    }

    /** Faktor-1000-Regression serverseitig: „1.000“ ist im API-Format genau 1; „1000“ übersteigt die Verfügbarkeit. */
    public function testQuantityApiFormatIsNeverThousandsSeparated(): void
    {
        $this->withPractice(function (array $env): void {
            $am3 = $this->complete($env, [['2.04', '20']], '2026-12-20');
            $segment = $this->items($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am3)[0]['segment'];
            $draft = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => [['segment' => $segment, 'quantity' => '1.000']]], $env['office']);
            $this->assertSame(['1.000', '4.92'], [$draft['lines'][0]['quantity'], $draft['draftNetTotal']]);
            foreach (['1000', '1.000,000', '20.0001', '-1'] as $invalid) {
                $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => [['segment' => $segment, 'quantity' => $invalid]]], $env['office']), $invalid);
            }
        });
    }

    /**
     * Phase 5.5.2.3 (Fehlerbehebung): Rapporte in einen Entwurf mit Aufmaßzeilen übernehmen darf die Aufmaßanteile
     * nicht löschen. Gemischt: ein Aufmaß- und ein Rapportnachweis – nach Laden, Vorbereiten und Rechnungserfassung.
     */
    public function testMixedDraftShowsMeasurementAndReportEvidence(): void
    {
        $this->withPractice(function (array $env): void {
            $am3 = $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
            $report = $this->evaluatedReport($env, '2026-12-21', [['Arbeitszeit Monteur', '5', 'h', '60.00'], ['Zusätzliche Schalterdosen', '10', 'Stk', '5.00']]);
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $draft = $env['billing']->fromSelection(['orderId' => $env['orderId'], 'items' => $this->items($view, $am3), 'reportIds' => [$report['id']]], $env['office']);
            $check = function (array $detail, string $stage) use ($am3, $report): void {
                $this->assertSame([$am3], array_column($detail['measurementEvidence'], 'id'), $stage . ': Aufmaßnachweis');
                $this->assertSame('454.20', $detail['measurementEvidence'][0]['amount'], $stage . ': Betrag des Aufmaßnachweises');
                $this->assertSame([$report['id']], array_column($detail['evidence'], 'id'), $stage . ': Rapportnachweis');
            };
            $check($draft, 'Übernahme');
            $check($env['billing']->detail($draft['id'], $env['office']), 'Neu geladen');
            $this->assertSame([], $env['billing']->detail($draft['id'], $env['office'])['positionConflicts'], 'Keine fehlenden Aufmaßzuordnungen.');
            // Auch der Weg „zuerst Aufmaß, dann Rapport in denselben Entwurf“ behält die Anteile.
            $second = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $this->items($view, $am3)], $env['office']);
            $second = $env['billing']->fromWorkReports(['billingId' => $second['id'], 'version' => $second['version'], 'reportIds' => [$report['id']]], $env['office']);
            $check($second, 'Nachträglich ergänzt');
            $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version']], $env['office']);
            $check($env['billing']->detail($draft['id'], $env['office']), 'Vorbereitet');
            $this->assertSame('0.00', $this->measurementState($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am3)['availableValue'], 'Vorbereiten reserviert die Aufmaßanteile.');
            $env['billing']->book($draft['id'], ['version' => $prepared['version'], 'externalNumber' => 'RE-MIX-1', 'externalDate' => '2026-12-22', 'externalNetTotal' => '804.20'], null, $env['office']);
            $check($env['billing']->detail($draft['id'], $env['office']), 'Rechnung erfasst');
        });
    }

    /** Alle drei Aufmaße und ein Rapport ergeben vier Nachweise; reine Aufmaß- bzw. Rapportabrechnungen nur ihre eigenen. */
    public function testEvidenceCountsPerSource(): void
    {
        $this->withPractice(function (array $env): void {
            $am3 = $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
            $report = $this->evaluatedReport($env, '2026-12-21', [['Arbeitszeit Monteur', '5', 'h', '60.00'], ['Zusätzliche Schalterdosen', '10', 'Stk', '5.00']]);
            $this->recognize($env, ['1.03', '2.01']);
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $all = $env['billing']->fromSelection(['orderId' => $env['orderId'], 'items' => $this->allAvailable($view), 'reportIds' => [$report['id']]], $env['office']);
            $this->assertSame(3, count($all['measurementEvidence']));
            $this->assertSame(1, count($all['evidence']));
            $this->assertSame('5403.34', array_reduce($all['measurementEvidence'], static fn (string $sum, array $entry): string => (string) \Brick\Math\BigDecimal::of($sum)->plus($entry['amount'])->toScale(2), '0.00'), 'Keine doppelte Anrechnung.');
            $onlyMeasurement = $env['billing']->fromSelection(['orderId' => $env['orderId'], 'items' => $this->items($view, $am3)], $env['office']);
            $this->assertSame([[$am3], []], [array_column($onlyMeasurement['measurementEvidence'], 'id'), $onlyMeasurement['evidence']]);
            $onlyReport = $env['billing']->fromSelection(['orderId' => $env['orderId'], 'reportIds' => [$report['id']]], $env['office']);
            $this->assertSame([[], [$report['id']]], [$onlyReport['measurementEvidence'], array_column($onlyReport['evidence'], 'id')]);
        });
    }

    /**
     * Auftragsprognose (Phase 5.5.2.3): Vertrag 4.936,08 + anerkannte Mehrmengen 467,26 + Rapporte 350,00 = 5.753,34.
     * Unverändert bei Entwurf, Vorbereitung und Rechnungserfassung; vertraglich enthaltene Rapportleistungen zählen nicht.
     */
    public function testOrderForecastIncludesAdditionalReports(): void
    {
        $this->withPractice(function (array $env): void {
            $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
            $this->recognize($env, ['1.03', '2.01']);
            $report = $this->evaluatedReport($env, '2026-12-21', [['Arbeitszeit Monteur', '5', 'h', '60.00'], ['Zusätzliche Schalterdosen', '10', 'Stk', '5.00']]);
            $this->evaluatedReport($env, '2026-12-22', [['Im Vertrag enthaltene Leistung', '2', 'h', '60.00', 'included']]);
            $forecast = function () use ($env): string {
                $base = $env['service']->orderProgress($env['orderId'], $env['office'], ['commercial' => true])['totals']['forecastValue'];
                $reports = $env['billing']->orderWorkReports($env['orderId'], $env['office'])['totals']['forecastAmount'];
                return (string) \Brick\Math\BigDecimal::of($base)->plus($reports)->toScale(2);
            };
            $this->assertSame('5403.34', $env['service']->orderProgress($env['orderId'], $env['office'], ['commercial' => true])['totals']['forecastValue']);
            $this->assertSame('350.00', $env['billing']->orderWorkReports($env['orderId'], $env['office'])['totals']['forecastAmount'], 'Enthaltene Leistungen zählen nicht.');
            $this->assertSame('5753.34', $forecast());
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $draft = $env['billing']->fromSelection(['orderId' => $env['orderId'], 'items' => $this->allAvailable($view), 'reportIds' => [$report['id']]], $env['office']);
            $this->assertSame('5753.34', $forecast(), 'Entwurf');
            $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
            $this->assertSame('5753.34', $forecast(), 'Vorbereitet');
            $env['billing']->book($draft['id'], ['version' => $prepared['version'], 'externalNumber' => 'RE-PROG-1', 'externalDate' => '2026-12-22', 'externalNetTotal' => '5753.34'], null, $env['office']);
            $this->assertSame('5753.34', $forecast(), 'Rechnung erfasst');
        });
    }

    /**
     * 13.3 Tiefe Korrekturkette: Ursprung → Korrektur → Korrektur der Korrektur. Alle Stufen hängen am Ursprung;
     * Verfügbarkeit, Reservierung, Überabrechnungsschutz und Leistungsnachweis rechnen beim Ursprungsaufmaß.
     */
    public function testDeepCorrectionChainBillsAtRoot(): void
    {
        $this->withPractice(function (array $env): void {
            $am3 = $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
            $first = $this->complete($env, [['2.04', '-5']], '2026-12-21', $am3);
            $second = $this->complete($env, [['2.04', '3']], '2026-12-22', $first);
            $third = $this->complete($env, [['1.04', '-10']], '2026-12-23', $second);
            foreach ([$first, $second, $third] as $correction) {
                $this->assertSame($am3, $env['service']->detail($correction, $env['office'])['correctionOfId'], 'Jede Korrektur hängt am Ursprung.');
            }
            // 1.04: 60 − 10 = 50 m × 5,93 = 296,50; 2.04: 20 − 5 + 3 = 18 m × 4,92 = 88,56.
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $this->assertSame('385.06', $this->measurementState($view, $am3)['availableValue']);
            $draft = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $this->items($view, $am3)], $env['office']);
            $stale = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $this->items($view, $am3)], $env['office']);
            $this->assertSame('385.06', $draft['draftNetTotal']);
            $this->assertSame([$am3], array_column($draft['measurementEvidence'], 'id'), 'Ein Nachweis beim Ursprung.');
            $env['billing']->prepare($draft['id'], ['version' => $draft['version']], $env['office']);
            $this->assertSame('0.00', $this->measurementState($env['billing']->positionSelection($env['orderId'], null, $env['office']), $am3)['availableValue']);
            $this->assertThrows(OrderValidationException::class, fn () => $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $this->items($view, $am3)], $env['office']));
            $this->assertThrows(BillingConflictException::class, fn () => $env['billing']->prepare($stale['id'], ['version' => $stale['version']], $env['office']), 'Überabrechnungsschutz.');
        });
    }
}
