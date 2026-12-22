<?php

declare(strict_types=1);

namespace App\Tests\Integration;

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
use App\Infrastructure\Persistence\ProjectRepository;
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

    /** @param array<string,mixed> $env @param list<array{0:string,1:string,2:string,3:string}> $items @return array<string,mixed> */
    private function evaluatedReport(array $env, string $date, array $items): array
    {
        $employee = Uuid::v4();
        $env['pdo']->prepare("INSERT INTO employees(id,display_name,hourly_cost_rate,active,created_at,updated_at) VALUES(:id,'Monteur Test','40.0000',1,'2026-12-01T00:00:00Z','2026-12-01T00:00:00Z')")
            ->execute(['id' => $employee]);
        $order = $env['orders']->detail($env['orderId']);
        if (($order['status'] ?? '') === 'open') {
            $env['orders']->changeStatus($env['orderId'], 'open', 'in_progress');
        }
        $service = $env['reports'];
        $draft = $service->create(['orderId' => $env['orderId'], 'workDate' => $date], $env['office']);
        $saved = $service->update($draft['id'], ['version' => $draft['version'], 'workDate' => $date, 'workDateTo' => '', 'contactPerson' => '', 'notes' => '',
            'description' => 'Zusätzliche Schalterdosen', 'materials' => [], 'labor' => [['employeeId' => $employee, 'hours' => '5', 'workDate' => $date, 'activity' => 'Montage']]], $env['office']);
        $submitted = $service->submit($saved['id'], ['version' => $saved['version']], $env['office']);
        $billed = $service->saveBilling($submitted['id'], ['version' => $submitted['version'], 'items' => array_map(static fn (array $item): array => [
            'type' => $item[2] === 'h' ? 'labor' : 'material', 'description' => $item[0], 'quantity' => $item[1], 'unit' => $item[2], 'unitPrice' => $item[3],
        ] + (isset($item[4]) ? ['billingMode' => $item[4]] : []), $items)], $env['office']);
        return $service->process($submitted['id'], ['version' => $billed['version']], $env['office']);
    }

    /** @param array<string,mixed> $env @param list<string> $numbers */
    private function recognize(array $env, array $numbers): void
    {
        $overview = $env['quantities']->overview($env['orderId'], $env['office']);
        $items = array_map(static fn (string $number): array => ['key' => $env['keys'][$number], 'token' => $overview['positions'][$env['keys'][$number]]['token']], $numbers);
        $env['quantities']->recognizeAll($env['orderId'], ['items' => $items], $env['office']);
    }

    /** @param array<string,mixed> $view @return list<array{segment:string,quantity:string}> */
    private function allAvailable(array $view): array
    {
        return array_values(array_map(static fn (array $segment): array => ['segment' => $segment['id'], 'quantity' => $segment['available']],
            array_filter($view['segments'], static fn (array $segment): bool => $segment['pot'] !== null && (float) $segment['available'] > 0 && $segment['reason'] === null)));
    }

    /** @param array<string,mixed> $view @return array<string,mixed> */
    private function measurementState(array $view, string $id): array
    {
        foreach ($view['measurements'] as $measurement) {
            if ($measurement['id'] === $id) {
                return $measurement;
            }
        }
        throw new \RuntimeException('Aufmaß fehlt in der Auswahl.');
    }

    /** @param array<string,mixed> $view @return list<array{segment:string,quantity:string}> */
    private function items(array $view, string $root): array
    {
        return array_values(array_map(static fn (array $segment): array => ['segment' => $segment['id'], 'quantity' => $segment['available']],
            array_filter($view['segments'], static fn (array $segment): bool => $segment['rootId'] === $root && $segment['pot'] !== null && (float) $segment['available'] > 0)));
    }

    /** @param array<string,mixed> $env @param list<array{0:string,1:string}> $items */
    private function complete(array $env, array $items, string $date, ?string $correctionOf = null): string
    {
        $draft = $env['service']->create($correctionOf !== null ? ['correctionOf' => $correctionOf, 'measurementDate' => $date]
            : ['orderId' => $env['orderId'], 'title' => 'Teilaufmaß', 'measurementDate' => $date], $env['office']);
        $draft = $env['service']->update($draft['id'], ['version' => $draft['version'], 'title' => $draft['title'], 'measurementDate' => $date, 'serviceFrom' => $date, 'serviceTo' => $date, 'notes' => '',
            'items' => array_map(fn (array $item): array => ['key' => $env['keys'][$item[0]], 'quantity' => $item[1]], $items)], $env['office']);
        $result = $env['service']->complete($draft['id'], ['version' => $draft['version'], 'confirmOverrun' => true], $env['office']);
        $this->assertSame(true, $result['completed']);
        return (string) $result['measurement']['id'];
    }

    /** @param callable(array<string,mixed>):void $test */
    private function withPractice(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-measurement-billing-' . bin2hex(random_bytes(6));
        mkdir($tmp, 0770, true);
        try {
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            self::useReleasedOrderVisibility($pdo);
            $now = '2026-12-01T08:00:00Z';
            $customer = Uuid::v4();
            self::insertCustomer($pdo, ['id' => $customer, 'customer_number' => 'K-TEST', 'customer_type' => 'company', 'company_name' => 'Testkunde Abrechnung']);
            $office = $this->user($pdo, 'office', $now);
            $technician = $this->user($pdo, 'technician', $now);

            $offers = new OfferRepository($pdo);
            $validator = new OfferValidator();
            $calculator = new OfferCalculator(new PriceCalculator());
            $numbers = new NumberRangeRepository($pdo);
            $offerService = new OfferService($pdo, new ProjectRepository($pdo), $offers, new OfferJsonStore($tmp . '/offers', $validator), $calculator, $numbers,
                new OfferPdfService($pdo, new DocumentSettingsRepository($pdo), $validator, $calculator));
            $decisions = new QuantityDecisionRepository($pdo);
            $measurements = new MeasurementService($pdo, new MeasurementRepository($pdo), new OrderRepository($pdo), $numbers, new \App\Domain\Order\OrderBasisPositions(), $decisions);
            $orders = new OrderService($pdo, new OrderRepository($pdo), $offers, $offerService, $numbers, $measurements);
            $modules = new ModuleService($pdo);
            $positions = new PositionBillingService($measurements, new PositionBillingRepository($pdo));
            $billing = new BillingService($pdo, new BillingRepository($pdo), $numbers, new AttachmentStore($tmp . '/documents'), $modules, $positions);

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

            $env = ['pdo' => $pdo, 'service' => $measurements, 'billing' => $billing, 'positions' => $positions, 'orders' => $orders,
                'reports' => new WorkReportService($pdo, new WorkReportRepository($pdo), new OrderRepository($pdo), $numbers, new PriceCalculator(), null, $orders),
                'quantities' => new QuantityDecisionService($pdo, $decisions, $measurements, $billing, $modules, $positions),
                'orderId' => (string) $order['id'], 'office' => $office, 'technician' => $technician, 'keys' => $keys];
            foreach ([4 => '2026-12-10', 5 => '2026-12-17'] as $column => $date) {
                $items = [];
                foreach (self::POSITIONS as $number => $row) {
                    if ($row[$column] !== '') {
                        $items[] = [$number, $row[$column]];
                    }
                }
                $this->complete($env, $items, $date);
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
