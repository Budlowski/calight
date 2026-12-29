<?php

declare(strict_types=1);

namespace App\Tests\Integration;

require_once __DIR__ . '/MeasurementPractice.php';

use App\Application\BillingOverviewService;
use App\Application\BillingService;
use App\Http\AccessDeniedException;
use App\Infrastructure\Persistence\BillingRepository;
use App\Tests\TestCase;
use Brick\Math\BigDecimal;
use DateTimeImmutable;

/**
 * Phase 5.8.1: globale Abrechnungsübersicht (BILLING_MEASUREMENT_CONCEPT 30) am Praxisfall AU202612001
 * (ausschließlich Testdaten): Vertrag 4.936,08 + anerkannte Mehrmengen 467,26 + Rapport 350,00 = 5.753,34 €.
 * Jede Zeile der Übersicht muss exakt dem Reiter „Abrechnung“ des Auftrags entsprechen (orderOverview).
 */
final class BillingOverviewTest extends TestCase
{
    use MeasurementPractice;

    private int $counter = 0;

    /** Szenarien A–F der Praxisabnahme, jeweils verglichen mit dem Einzelauftrag. */
    public function testPracticeScenariosMatchOrderTab(): void
    {
        $this->withPractice(function (array $env): void {
            $this->recognize($env, ['1.03', '2.01']);
            $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
            $report = $this->evaluatedReport($env, '2026-12-21', [['Arbeitszeit Monteur', '5', 'h', '60.00'], ['Zusätzliche Schalterdosen', '10', 'Stk', '5.00']]);

            // A: alles ausgeführt, nichts abgerechnet.
            $this->assertScenario($env, 'A', ['5753.34', '0.00', '0.00', '5753.34']);

            // Praxisfall: AM1 2.984,20 + AM2 1.964,94 + AM3 454,20 + Rapport 350,00 = 5.753,34 €.
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $this->assertSame(['2984.20', '1964.94', '454.20'], array_map(fn (string $date): string => $this->measurementValue($view, $date), ['2026-12-10', '2026-12-17', '2026-12-20']));
            // B: Teilrechnung AM2 + AM3 (2.419,14 €) vorbereitet – reserviert, nicht abrechenbar.
            $draft = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => [...$this->items($view, $this->rootOf($view, '2026-12-17')),
                ...$this->items($view, $this->rootOf($view, '2026-12-20'))]], $env['office']);
            $this->assertSame('2419.14', $draft['draftNetTotal']);
            // Ein Entwurf reserviert nichts.
            $this->assertScenario($env, 'Entwurf', ['5753.34', '0.00', '0.00', '5753.34']);
            $this->assertSame(1, $this->row($env)['counts']['drafts']);
            $this->assertSame(false, $this->row($env)['flags']['attention'], 'Ein Entwurf ist kein Fehler.');
            $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
            $this->assertScenario($env, 'B', ['5753.34', '0.00', '2419.14', '3334.20']);

            // C: Teilrechnung erfasst.
            $env['billing']->book($draft['id'], ['version' => $prepared['version'], 'externalNumber' => 'RE-OV-1', 'externalDate' => '2026-12-21',
                'externalNetTotal' => $prepared['preparedNetTotal'] ?? $draft['draftNetTotal'], 'confirm' => true], null, $env['office']);
            $first = (string) $draft['id'];
            $this->assertScenario($env, 'C', ['5753.34', '2419.14', '0.00', '3334.20']);

            // D: Rest AM1 + Rapport (3.334,20 €) vorbereitet.
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $rest = $env['billing']->fromSelection(['orderId' => $env['orderId'], 'items' => $this->allAvailable($view), 'reportIds' => [$report['id']]], $env['office']);
            $restPrepared = $env['billing']->prepare($rest['id'], ['version' => $rest['version'], 'confirm' => true], $env['office']);
            $this->assertScenario($env, 'D', ['5753.34', '2419.14', '3334.20', '0.00']);

            // E: vollständig abgerechnet.
            $env['billing']->book($rest['id'], ['version' => $restPrepared['version'], 'externalNumber' => 'RE-OV-2', 'externalDate' => '2026-12-22',
                'externalNetTotal' => $restPrepared['preparedNetTotal'] ?? $rest['draftNetTotal'], 'confirm' => true], null, $env['office']);
            $this->assertScenario($env, 'E', ['5753.34', '5753.34', '0.00', '0.00']);

            // F: Kulanz 100 € ohne Freigabe – Prognose und Abgerechnet sinken, nichts wird abrechenbar.
            $env['billing']->correct($first, ['mode' => 'correct', 'reasonCode' => 'goodwill', 'releaseMode' => 'none', 'externalNetTotal' => '100.00',
                'externalNumber' => 'GS-OV-1', 'externalDate' => '2027-01-04', 'confirm' => true], null, $env['office']);
            $this->assertScenario($env, 'F', ['5653.34', '5653.34', '0.00', '0.00']);

            // Belegliste: Belegdatum, Korrektur im späteren Zeitraum mindert den früheren nicht.
            $december = $env['billing']->page(['from' => '2026-12-01', 'to' => '2026-12-31'], $env['office'])['totals'];
            $this->assertSame(['5753.34', '0.00', '5753.34', 2, 0], [$december['invoicesNet'], $december['correctionsNet'], $december['resultNet'],
                $december['counts']['invoices'], $december['counts']['corrections']], 'Dezember unverändert.');
            $january = $env['billing']->page(['from' => '2027-01-01', 'to' => '2027-01-31'], $env['office'])['totals'];
            $this->assertSame(['0.00', '-100.00', '-100.00', 1], [$january['invoicesNet'], $january['correctionsNet'], $january['resultNet'], $january['counts']['corrections']],
                'Korrektur zählt im Januar.');
            $all = $env['billing']->page([], $env['office']);
            $this->assertSame('5653.34', $all['totals']['resultNet'], 'Summe aller Belege = Abgerechnet des Auftrags.');
            $correction = array_values(array_filter($all['items'], static fn (array $item): bool => $item['kind'] === 'credit'))[0];
            $this->assertSame([true, true], [$correction['negative'], $correction['relatedId'] === $first], 'Korrektur ist negativ und verweist auf ihr Original.');
            $this->assertSame(3, $env['billing']->page(['order' => $env['orderId']], $env['office'])['total'], 'Originale bleiben in der Historie.');
        });
    }

    /** Vorbereitetes zählt nie zugleich als abrechenbar; verworfene Abrechnungen wirken nicht. */
    public function testDiscardedPreparedHasNoEffect(): void
    {
        $this->withPractice(function (array $env): void {
            $this->recognize($env, ['1.03', '2.01']);
            $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
            $before = $this->row($env);
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $draft = $env['billing']->fromSelection(['orderId' => $env['orderId'], 'items' => $this->allAvailable($view)], $env['office']);
            $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
            $row = $this->row($env);
            $this->assertSame('0.00', $row['billable']);
            $this->assertSame($before['billable'], $row['prepared'], 'Verfügbares wandert vollständig nach „Vorbereitet“.');
            $env['billing']->discard($draft['id'], ['version' => $prepared['version'], 'reason' => 'Testfall verworfen'], $env['office']);
            $after = $this->row($env);
            $this->assertSame([$before['billable'], '0.00', '0.00'], [$after['billable'], $after['prepared'], $after['invoiced']]);
            $this->assertMatchesTab($env, $env['orderId']);
        });
    }

    /** Filter, Suche, Sortierung, Summen über alle Seiten; Kunden mit mehreren Aufträgen; Rechte und Modul. */
    public function testFiltersSumsAndPermissions(): void
    {
        $this->withPractice(function (array $env): void {
            $this->recognize($env, ['1.03', '2.01']);
            $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
            $others = [];
            for ($index = 0; $index < 10; $index++) {
                $others[] = $env['newOrder']();
            }
            $service = $this->overview($env);

            // Elf Aufträge desselben Kunden: Summen über die gesamte gefilterte Menge, nicht nur die Seite.
            $page = $service->orders(['state' => 'all', 'per_page' => '10', 'page' => '2'], $env['office']);
            $this->assertSame([11, 2, 1, 2], [$page['total'], $page['pageCount'], count($page['items']), $page['page']]);
            $first = $service->orders(['state' => 'all', 'per_page' => '10'], $env['office']);
            $this->assertSame($page['totals'], $first['totals']);
            $this->assertSame(11, $first['totals']['counts']['orders']);
            $this->assertSame($env['orderId'], $first['items'][0]['id'], 'Standard: Abrechenbares zuerst.');
            $sum = array_reduce([...$first['items'], ...$page['items']], static fn (float $carry, array $item): float => $carry + (float) $item['forecast'], 0.0);
            $this->assertSame(number_format($sum, 2, '.', ''), $first['totals']['forecast']);

            // Kennzahlfilter „Jetzt abrechenbar“; Suche nach Auftragsnummer.
            $billable = $service->orders(['state' => 'billable'], $env['office']);
            $this->assertSame([$env['orderId']], array_column($billable['items'], 'id'));
            $this->assertSame($billable['items'][0]['billable'], $billable['totals']['billable']);
            $number = (string) $env['pdo']->query("SELECT order_number FROM orders WHERE id = '" . $others[3] . "'")->fetchColumn();
            $this->assertSame([$others[3]], array_column($service->orders(['q' => $number, 'state' => 'all'], $env['office'])['items'], 'id'));
            $this->assertSame(0, $service->orders(['state' => 'closed'], $env['office'])['total']);
            $sorted = $service->orders(['state' => 'all', 'sort' => 'number', 'dir' => 'asc', 'per_page' => '100'], $env['office']);
            $numbers = array_column($sorted['items'], 'number');
            $expected = $numbers;
            sort($expected);
            $this->assertSame($expected, $numbers);

            // Jede Zeile entspricht dem Auftrag; Detailzeile mit Herleitung.
            foreach (array_slice($sorted['items'], 0, 3) as $item) {
                $this->assertMatchesTab($env, $item['id']);
            }
            $detail = $service->orderDetail($env['orderId'], $env['office']);
            $this->assertSame($detail['billable'], $detail['breakdown']['billableMeasurements']);

            // Monteure: keine kaufmännischen Werte, weder Übersicht noch Detail.
            $this->assertThrows(AccessDeniedException::class, fn () => $service->orders([], $env['technician']));
            $this->assertThrows(AccessDeniedException::class, fn () => $service->orderDetail($env['orderId'], $env['technician']));

            // Abrechnungsmodul deaktiviert: Werte bleiben lesbar, Abrechenbares wird zum Hinweis.
            $admin = $this->user($env['pdo'], 'admin', '2026-12-01T08:00:00Z');
            $env['modules']->setEnabled('billing', false, true, $admin);
            $disabled = $service->orders(['state' => 'billable'], $env['office']);
            $this->assertSame([false, 'info'], [$disabled['moduleEnabled'], $disabled['items'][0]['attention']['level']]);
        });
    }

    /**
     * Phase 5.8.1.1: Regieauftrag ohne Vertragswert – vorläufige Erlösprognose aus bewerteten Rapporten.
     * Abschlag, Entwurf, Vorbereitung und Rechnung derselben Leistung erhöhen sie nicht.
     */
    public function testRegieForecastFromEvaluatedReports(): void
    {
        $this->withPractice(function (array $env): void {
            $customer = (string) $env['pdo']->query("SELECT customer_id FROM orders WHERE id = '" . $env['orderId'] . "'")->fetchColumn();
            $regie = (string) $env['orders']->createRegie(['customerId' => $customer, 'title' => 'Regiearbeiten Übersicht', 'orderDate' => '2026-12-01'])['id'];
            $regieEnv = ['orderId' => $regie] + $env;
            $figures = fn (): array => $this->overview($env)->orderDetail($regie, $env['office']);
            $this->assertSame([null, '0.00'], [$figures()['forecast'], $figures()['billable']], 'Ohne Bewertungsgrundlage keine Prognose.');

            $this->evaluatedReport($regieEnv, '2026-12-15', [['Arbeitszeit Monteur', '8', 'h', '60.00']]);
            $this->assertSame(['480.00', 'reports', '480.00'], [$figures()['forecast'], $figures()['forecastBasis'], $figures()['billable']]);
            $this->assertSame([0, 1], [$figures()['counts']['measurements'], $figures()['counts']['reports']], 'Detail: Anzahl abrechenbarer Aufmaße/Rapporte.');
            $this->assertSame(1, BillingOverviewService::totals([$figures()])['counts']['provisional'], 'Kennzahl: davon vorläufig.');
            $env['billing']->record(['orderId' => $regie, 'kind' => 'progress', 'externalNumber' => 'AB-OV-R', 'externalDate' => '2026-12-16',
                'externalNetTotal' => '200.00', 'confirm' => true], null, $env['office']);
            $this->assertSame(['480.00', '200.00'], [$figures()['forecast'], $figures()['invoiced']], 'Abschlag erhöht die Prognose nicht.');
            $draft = $env['billing']->createDraft(['orderId' => $regie, 'kind' => 'final'], $env['office']);
            $this->assertSame('480.00', $figures()['forecast'], 'Entwurf erhöht die Prognose nicht.');
            $prepared = $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
            $this->assertSame(['480.00', '0.00'], [$figures()['forecast'], $figures()['billable']]);
            $env['billing']->book($draft['id'], ['version' => $prepared['version'], 'externalNumber' => 'SR-OV-R', 'externalDate' => '2026-12-20',
                'externalNetTotal' => $prepared['preparedNetTotal'] ?? $draft['draftNetTotal'], 'confirm' => true], null, $env['office']);
            $this->assertSame(['480.00', '480.00', '0.00'], [$figures()['forecast'], $figures()['invoiced'], $figures()['billable']]);
            $this->assertMatchesTab($env, $regie);
        });
    }

    /**
     * Phase 5.8.2: Dashboard-Werte entsprechen den verlinkten Ansichten; die SQL-Vorauswahl ändert keine Treffer;
     * die mitgelieferten Mengenkennzeichen ergeben dieselbe Abschlussprüfung wie die eigene Berechnung.
     */
    public function testDashboardMatchesFilteredViews(): void
    {
        $this->withPractice(function (array $env): void {
            $this->recognize($env, ['1.03', '2.01']);
            $this->complete($env, [['1.04', '60'], ['2.04', '20']], '2026-12-20');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $draft = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $this->items($view, $this->rootOf($view, '2026-12-17'))], $env['office']);
            $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
            // Auftrag ohne abrechnungsrelevante Daten: von der Vorauswahl übergangen, in „Kaufmännisch offen“ enthalten.
            $customer = (string) $env['pdo']->query("SELECT customer_id FROM orders WHERE id = '" . $env['orderId'] . "'")->fetchColumn();
            $empty = (string) $env['orders']->createRegie(['customerId' => $customer, 'title' => 'Ohne Leistungen', 'orderDate' => '2026-12-01'])['id'];

            $overview = $this->overview($env);
            $dashboard = $overview->dashboard($env['office']);
            $list = fn (string $query): array => $overview->orders(['per_page' => '100'] + self::query($query), $env['office']);
            foreach (['billable', 'prepared', 'undecided', 'unassigned', 'completedOpen', 'closable', 'drafts'] as $key) {
                $this->assertSame($list($dashboard[$key]['query'])['total'], $dashboard[$key]['orders'], 'Treffer der verlinkten Ansicht: ' . $key);
            }
            $billable = $list('state=billable');
            $this->assertSame([$billable['totals']['billable'], 1], [$dashboard['billable']['net'], $dashboard['billable']['orders']]);
            $this->assertSame([$list('state=prepared')['totals']['prepared'], 1], [$dashboard['prepared']['net'], $dashboard['prepared']['documents']]);
            $this->assertSame('1964.94', $dashboard['prepared']['net'], 'Vorbereitet AM2, nicht zugleich abrechenbar.');
            $this->assertTrue(BigDecimal::of($dashboard['billable']['net'])->isLessThan('5753.34'), 'Vorbereitetes zählt nicht als abrechenbar.');
            $this->assertTrue(!in_array($empty, array_column($billable['items'], 'id'), true));
            $this->assertTrue(in_array($empty, array_column($list('')['items'], 'id'), true), 'Standardansicht unverändert.');

            // Mengenkennzeichen aus PositionBillingService::summary() = eigene Berechnung der Abschlussprüfung.
            $facts = $env['billing']->closureFacts($env['orderId'], $env['office']);
            $this->assertTrue(is_array($facts['quantities']), 'Mengenkennzeichen werden mitgeliefert.');
            $this->assertSame($env['closure']->commercial($env['orderId'], $env['office'], array_diff_key($facts, ['quantities' => true]) + ['quantities' => null]),
                $env['closure']->commercial($env['orderId'], $env['office'], $facts), 'Gleiche Abschlussprüfung.');
        });
    }

    /** PERF-001: gebündelt geladene Zähler der Abschlussprüfung = Einzelabfragen je Auftrag (gleiche Zeilen, Hinweise, Summen). */
    public function testPreloadedClosureCountsMatchSingleOrderChecks(): void
    {
        $this->withPractice(function (array $env): void {
            $this->complete($env, [['1.04', '60']], '2026-12-20');
            $view = $env['billing']->positionSelection($env['orderId'], null, $env['office']);
            $draft = $env['billing']->fromPositions(['orderId' => $env['orderId'], 'items' => $this->items($view, $this->rootOf($view, '2026-12-17'))], $env['office']);
            $env['billing']->prepare($draft['id'], ['version' => $draft['version'], 'confirm' => true], $env['office']);
            $customer = (string) $env['pdo']->query("SELECT customer_id FROM orders WHERE id = '" . $env['orderId'] . "'")->fetchColumn();
            $env['orders']->createRegie(['customerId' => $customer, 'title' => 'Ohne Leistungen', 'orderDate' => '2026-12-01']);

            $ids = array_map('strval', $env['pdo']->query('SELECT id FROM orders')->fetchAll(\PDO::FETCH_COLUMN));
            $batched = \App\Application\OrderWorkRules::openItemsFor($env['pdo'], $ids);
            $counts = \App\Application\OrderWorkRules::billingCountsFor($env['pdo'], $ids);
            foreach ($ids as $id) {
                $this->assertSame(\App\Application\OrderWorkRules::openItems($env['pdo'], $id), $batched[$id], 'Offene Vorgänge gebündelt = einzeln.');
                $this->assertSame(\App\Application\OrderWorkRules::preparedBillings($env['pdo'], $id), $counts[$id]['prepared']);
            }
            $this->assertSame(1, $counts[$env['orderId']]['prepared'], 'Vorbereitete Abrechnung wird gezählt.');

            // Einmal geladene Grundlage (PERF-001): gleicher Leistungsstand und gleiche Positionskennzahlen wie bei getrenntem Laden.
            $context = $env['positions']->context($env['orderId'], $env['office']);
            // serialize: auch eventuelle Wertobjekte werden nach Inhalt verglichen.
            $this->assertSame(serialize($env['service']->orderProgress($env['orderId'], $env['office'], ['commercial' => true])),
                serialize($env['service']->commercialProgress($context, $env['office'])), 'Leistungsstand aus geladener Grundlage = orderProgress.');
            $this->assertSame(serialize($env['positions']->summary($env['orderId'], $env['office'])),
                serialize($env['positions']->summary($env['orderId'], $env['office'], $context)), 'Positionskennzahlen mit übergebenem Kontext = ohne.');

            $overview = $this->overview($env);
            $list = $overview->orders(['state' => 'all', 'per_page' => '100'], $env['office']);
            $this->assertSame(count($ids), $list['total']);
            foreach ($list['items'] as $row) {
                $single = $overview->orderDetail($row['id'], $env['office']);
                unset($single['attention']['items'], $single['breakdown'], $single['contract'], $single['moduleEnabled']);
                $this->assertSame($single, $row, 'Zeile mit gebündelten Zählern = Einzelberechnung: ' . $row['number']);
            }
        });
    }

    /** @return array<string,string> */
    private static function query(string $query): array
    {
        parse_str($query, $parameters);
        return array_map('strval', $parameters);
    }

    /** Zeitraumvorgaben über Monats- und Jahresgrenzen. */
    public function testPeriodPresets(): void
    {
        $january = new DateTimeImmutable('2027-01-15');
        $this->assertSame(['2026-12-01', '2026-12-31'], BillingService::periodRange('last_month', $january));
        $this->assertSame(['2027-01-01', '2027-03-31'], BillingService::periodRange('quarter', $january));
        $this->assertSame(['2026-01-01', '2026-12-31'], BillingService::periodRange('last_year', $january));
        $november = new DateTimeImmutable('2026-11-30');
        $this->assertSame(['2026-11-01', '2026-11-30'], BillingService::periodRange('month', $november));
        $this->assertSame(['2026-10-01', '2026-12-31'], BillingService::periodRange('quarter', $november));
        $this->assertSame(['2026-01-01', '2026-12-31'], BillingService::periodRange('year', $november));
        $this->assertSame(null, BillingService::periodRange('custom', $november));
    }

    /** @param array<string,mixed> $env @param array{0:string,1:string,2:string,3:string} $expected Prognose, Abgerechnet, Vorbereitet, Jetzt abrechenbar */
    private function assertScenario(array $env, string $name, array $expected): void
    {
        $row = $this->row($env);
        $this->assertSame($expected, [$row['forecast'], $row['invoiced'], $row['prepared'], $row['billable']], "Szenario {$name}");
        $this->assertMatchesTab($env, $env['orderId']);
    }

    /** Übersicht = Reiter „Abrechnung“ (gleiche Serverwerte). @param array<string,mixed> $env */
    private function assertMatchesTab(array $env, string $orderId): void
    {
        $tab = $env['billing']->orderOverview($orderId, $env['office']);
        $services = $env['billing']->positionSelection($orderId, null, $env['office']);
        $reports = ($services['workReports']['reports'] ?? []) !== [] ? (float) $services['workReports']['totals']['availableAmount'] : 0.0;
        $billable = number_format((float) ($services['totals']['availableValue'] ?? 0) + $reports, 2, '.', '');
        $row = $this->overview($env)->orderDetail($orderId, $env['office']);
        $this->assertSame([$tab['forecast']['total'] ?? null, $tab['summary']['invoicedNetTotal'], $tab['summary']['preparedNetTotal'], $billable],
            [$row['forecast'], $row['invoiced'], $row['prepared'], $row['billable']], 'Übersicht entspricht dem Auftrag.');
    }

    /** @param array<string,mixed> $env @return array<string,mixed> */
    private function row(array $env): array
    {
        return $this->overview($env)->orderDetail($env['orderId'], $env['office']);
    }

    /** @param array<string,mixed> $env */
    private function overview(array $env): BillingOverviewService
    {
        return new BillingOverviewService($env['pdo'], $env['billing'], new BillingRepository($env['pdo']), $env['closure'], $env['modules']);
    }

    /** @param array<string,mixed> $view */
    private function measurementValue(array $view, string $date): string
    {
        foreach ($view['measurements'] as $measurement) {
            if (($measurement['date'] ?? '') === $date) {
                return (string) $measurement['availableValue'];
            }
        }
        throw new \RuntimeException('Aufmaß nicht gefunden.');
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
