<?php

declare(strict_types=1);

namespace App\Application;

use App\Infrastructure\Persistence\PositionBillingRepository;

use App\Domain\Calculation\Decimal;
use App\Domain\Order\OrderBasisPositions;
use App\Domain\Order\OrderProgress;
use App\Domain\Order\OrderValidationException;
use App\Domain\Order\QuantityLedger;
use App\Http\AccessDeniedException;
use App\Infrastructure\Persistence\MeasurementRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Infrastructure\Persistence\OrderRepository;
use App\Infrastructure\Persistence\QuantityDecisionRepository;
use App\Security\RolePermissions;
use App\Support\Clock;
use App\Support\ListQuery;
use App\Support\Uuid;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use PDO;
use Throwable;

/**
 * Aufmaße: zusätzliche ausgeführte Mengen verbindlicher Auftragspositionen.
 *
 * Bewertet wird ausschließlich mit den verbindlichen Einzelpreisen der
 * Auftragsgrundlage bzw. angenommener Nachträge; es findet keine erneute
 * Kalkulation statt. Mengen eines Aufmaßes sind Zusatzmengen, der Fortschritt
 * ergibt sich aus der Summe abgeschlossener Aufmaße.
 */
final readonly class MeasurementService
{
    private const SOURCE_ORDER = 'order';
    private const SOURCE_ADDENDUM = 'addendum';

    public function __construct(
        private PDO $pdo,
        private MeasurementRepository $measurements,
        private OrderRepository $orders,
        private NumberRangeRepository $numbers,
        private OrderBasisPositions $basis = new OrderBasisPositions(),
        private ?QuantityDecisionRepository $decisions = null,
        private ?FinalizationArchive $finalization = null,
    ) {
    }

    /**
     * @param array<string,mixed> $parameters URL-Parameter (q, status, order, sort, dir, page, per_page)
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function page(array $parameters, array $actor, ?array $rootIds = null): array
    {
        $query = ListQuery::fromArray($parameters, MeasurementRepository::LIST_SORTS, 'updated', MeasurementRepository::LIST_FILTERS);
        $page = $this->measurements->page($query, $this->isTechnician($actor) ? (string) $actor['id'] : null, $rootIds);
        $page['items'] = array_map(fn (array $row): array => $this->summary($row, $actor), $page['items']);
        return $page;
    }

    /** @return list<string> */
    public function orderIdsWithCompleted(): array
    {
        return $this->measurements->orderIdsWithCompleted();
    }

    /**
     * Aufmaße eines Auftrags mit Gesamtfortschritt (für die Auftragsdetailseite).
     *
     * @param array<string,mixed> $actor
     * @return array{measurements:list<array<string,mixed>>,measurable:bool,completedNetTotal:string,progress:array{positions:int,started:int,complete:int,overrun:int}}
     */
    public function forOrder(string $orderId, array $actor): array
    {
        $order = $this->accessibleOrder($orderId, $actor);
        $sources = $this->sources($order);
        $completed = $this->sumByKey($this->measurements->completedQuantities($orderId));
        // Positionszählung wie bisher über alle verbindlichen Positionen (einschließlich Bedarf/Alternative);
        // Werte und Fortschritt aus der zentralen Leistungsstandsberechnung (summary).
        $calculation = (new OrderProgress())->calculate($sources, $completed);
        $progress = ['positions' => 0, 'started' => 0, 'complete' => 0, 'overrun' => 0];
        foreach ($calculation['positions'] as $position) {
            $progress['positions']++;
            $progress['started'] += $position['status'] !== 'not_started' ? 1 : 0;
            $progress['complete'] += in_array($position['status'], ['complete', 'overrun'], true) && BigDecimal::of($position['agreedQuantity'])->isPositive() ? 1 : 0;
            $progress['overrun'] += $position['status'] === 'overrun' ? 1 : 0;
        }
        $rows = $this->measurements->forOrder($orderId);
        $net = BigDecimal::zero();
        foreach ($rows as $row) {
            if ($row['status'] === 'completed') {
                $net = $net->plus((string) $row['net_total']);
            }
        }
        return [
            'measurements' => array_map(fn (array $row): array => $this->summary($row, $actor), $rows),
            'measurable' => $this->positionMap($sources) !== [],
            'completedNetTotal' => Decimal::money($net),
            'progress' => $progress,
            'summary' => $calculation['totals'],
        ];
    }

    /**
     * Leistungsverzeichnis bzw. Gesamtaufmaß eines Auftrags: verbindliche Positionen mit
     * aufgemessenen Gesamtmengen, Rest, Mehrmenge und Beiträgen je abgeschlossenem Aufmaß.
     * Optional bis einschließlich eines bestimmten Aufmaßes oder Stichtags (Aufmaßdatum).
     * Erzeugt keine Mengen; alle Werte stammen aus abgeschlossenen Aufmaßen.
     *
     * @param array<string,mixed> $actor
     * @param array{until?:?string,date?:?string,commercial?:bool} $options until: Aufmaß-ID (Stand nach diesem Aufmaß), date: Stichtag Y-m-d,
     *        commercial: kaufmännische Mengenentscheidungen einrechnen (nur mit billing.read und commercial.read)
     * @return array<string,mixed>
     */
    public function orderProgress(string $orderId, array $actor, array $options = []): array
    {
        $order = $this->accessibleOrder($orderId, $actor);
        return $this->progress($order, $this->sources($order), $this->measurements->completedItems($orderId), $actor, $options, null);
    }

    /**
     * Kaufmännischer Leistungsstand (orderProgress mit commercial, ohne Stichtag) aus einer bereits geladenen
     * Abrechnungsgrundlage (billingBasis ohne Zusatzzeilen, gleicher Aufrufer): dieselbe Berechnung ohne erneutes
     * Laden von Auftrag, Quellen, Aufmaßzeilen und Mengenentscheidungen (PERF-001, Abrechnungsübersicht).
     *
     * @param array<string,mixed> $basis Ergebnis von billingBasis($orderId, $actor)
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function commercialProgress(array $basis, array $actor): array
    {
        if (!isset($basis['completedRows']) || ($basis['extra'] ?? true)) {
            return $this->orderProgress((string) $basis['order']['id'], $actor, ['commercial' => true]);
        }
        return $this->progress($basis['order'], $basis['sources'], $basis['completedRows'], $actor, ['commercial' => true], $basis['ledger']);
    }

    /**
     * @param array<string,mixed> $order @param list<array<string,mixed>> $sources @param list<array<string,mixed>> $rows abgeschlossene Aufmaßzeilen
     * @param array<string,mixed> $actor @param array{until?:?string,date?:?string,commercial?:bool} $options
     * @param array<string,array<string,mixed>>|null $completeLedger bereits berechneter Ledger über alle $rows (nur ohne Stichtag verwendet)
     * @return array<string,mixed>
     */
    private function progress(array $order, array $sources, array $rows, array $actor, array $options, ?array $completeLedger): array
    {
        $until = trim((string) ($options['until'] ?? ''));
        $date = trim((string) ($options['date'] ?? ''));
        if ($date !== '') {
            $date = $this->validDate($date);
        }
        $all = [];
        foreach ($rows as $row) {
            $all[$row['measurement_id']] ??= $row;
        }
        if ($until !== '' && !isset($all[$until])) {
            throw new OrderValidationException(['Das gewählte Aufmaß ist kein abgeschlossenes Aufmaß dieses Auftrags.']);
        }
        // Stand „nach Aufmaß X“: alle bis einschließlich X abgeschlossenen Aufmaße (Abschlussreihenfolge).
        $included = [];
        foreach ($all as $id => $row) {
            if ($date === '' || (string) $row['measurement_date'] <= $date) {
                $included[$id] = true;
            }
            if ($id === $until) {
                break;
            }
        }
        $measured = [];
        $contributions = [];
        foreach ($rows as $row) {
            if (!isset($included[$row['measurement_id']])) {
                continue;
            }
            $key = $this->itemKey($row);
            $measured[$key] = ($measured[$key] ?? BigDecimal::zero())->plus($row['quantity']);
            $contributions[$key][] = [
                'measurementId' => $row['measurement_id'], 'measurementNumber' => $row['measurement_number'], 'title' => $row['title'],
                'measurementDate' => $row['measurement_date'], 'quantity' => (string) $row['quantity'], 'lineTotal' => (string) $row['line_total'],
                'correction' => $row['correction_of_id'] !== null, 'correctedNumber' => $row['corrected_number'],
                'overrunConfirmed' => (int) $row['overrun_confirmed'] === 1,
            ];
        }
        $ledger = null;
        if (($options['commercial'] ?? false) && $this->commercialView($actor)) {
            $ledger = $completeLedger !== null && $until === '' && $date === '' ? $completeLedger
                : $this->ledger((string) $order['id'], $sources, array_values(array_filter($rows, static fn (array $row): bool => isset($included[$row['measurement_id']]))));
        }
        $calculation = (new OrderProgress())->calculate($sources, $measured, $ledger);
        $calculation['sources'] = array_map(fn (array $source): array => [...$source, 'nodes' => $this->withContributions($source['nodes'], $contributions)], $calculation['sources']);
        $measurements = [];
        $from = null;
        $to = null;
        foreach ($all as $id => $row) {
            if (!isset($included[$id])) {
                continue;
            }
            $measurements[] = ['id' => $id, 'measurementNumber' => $row['measurement_number'], 'title' => $row['title'], 'measurementDate' => $row['measurement_date'],
                'serviceFrom' => $row['service_from'], 'serviceTo' => $row['service_to'], 'correction' => $row['correction_of_id'] !== null, 'correctedNumber' => $row['corrected_number']];
            // Leistungszeitraum nur aus belegten Angaben (Phase 5.3.1): Das Aufmaßdatum ist kein Leistungszeitraum.
            if ($row['service_from'] === null && $row['service_to'] === null) {
                continue;
            }
            $start = (string) ($row['service_from'] ?? $row['service_to']);
            $end = (string) ($row['service_to'] ?? $row['service_from']);
            $from = $from === null || $start < $from ? $start : $from;
            $to = $to === null || $end > $to ? $end : $to;
        }
        return [
            'orderId' => (string) $order['id'],
            'orderNumber' => (string) $order['order_number'],
            'orderTitle' => (string) $order['title'],
            'orderType' => (string) $order['order_type'],
            'customerName' => (string) ($order['customer_name'] ?? ''),
            'sourceOfferNumber' => $order['source_offer_number'] ?? null,
            'measurable' => $this->positionMap($sources) !== [],
            'measurements' => $measurements,
            'availableMeasurements' => array_values(array_map(static fn (array $row): array => ['id' => $row['measurement_id'],
                'measurementNumber' => $row['measurement_number'], 'title' => $row['title'], 'measurementDate' => $row['measurement_date']], $all)),
            'until' => $until !== '' ? $until : null,
            'date' => $date !== '' ? $date : null,
            'period' => ['from' => $from, 'to' => $to],
            'sources' => $calculation['sources'],
            'totals' => $calculation['totals'],
            // Kaufmännische Mengenkennzeichen (nur mit kaufmännischer Sicht und vollständigem Stand), Zählregel der Abschlussprüfung.
            'quantityFlags' => $ledger !== null && $until === '' && $date === '' ? OrderClosureCheck::quantityFlags($calculation['positions'] ?? []) : null,
        ];
    }

    /**
     * Kaufmännischer Mengenstand eines Auftrags für Mengenentscheidungen (QuantityDecisionService):
     * Quellen, Positionen, Ledger je Position und Leistungsstand mit kaufmännischer Sicht.
     * Liest im Kontext des Aufrufers (auch innerhalb seiner Transaktion).
     *
     * @param array<string,mixed> $actor
     * @return array{order:array<string,mixed>,positions:array<string,array<string,mixed>>,ledger:array<string,array<string,mixed>>,progress:array<string,mixed>,lastMeasurementId:?string}
     */
    public function quantityState(string $orderId, array $actor): array
    {
        $order = $this->accessibleOrder($orderId, $actor);
        $sources = $this->sources($order);
        $rows = $this->measurements->completedItems($orderId);
        $ledger = $this->ledger($orderId, $sources, $rows);
        $last = $rows === [] ? null : (string) $rows[array_key_last($rows)]['measurement_id'];
        return ['order' => $order, 'positions' => $this->positionMap($sources), 'ledger' => $ledger,
            'progress' => (new OrderProgress())->calculate($sources, $this->sumByKey($rows), $ledger), 'lastMeasurementId' => $last];
    }

    /**
     * Grundlage der Abrechnung aus Aufmaßen (Phase 5.5.2, PositionBillingService): Quellen, Positionen,
     * kaufmännischer Mengenstand (Ledger) und die Aufmaßbeiträge in Abschlussreihenfolge, jeweils mit
     * ihrem Ursprungsaufmaß (Korrekturaufmaße werden ihrem Ursprung zugerechnet). Mit $extra werden
     * zusätzliche, noch nicht abgeschlossene Aufmaßzeilen eingerechnet (Prüfung beim Abschluss).
     *
     * @param array<string,mixed> $actor
     * @param list<array<string,mixed>> $extra
     * @return array{order:array<string,mixed>,sources:list<array<string,mixed>>,positions:array<string,array<string,mixed>>,ledger:array<string,array<string,mixed>>,contributions:list<array<string,mixed>>}
     */
    public function billingBasis(string $orderId, ?array $actor, array $extra = []): array
    {
        // Ohne Benutzer: interne Kennzahlenberechnung (BillingService::summary), keine Ausgabe an Dritte.
        $order = $actor === null ? ($this->orders->find($orderId) ?? throw new OrderValidationException(['Auftrag wurde nicht gefunden.']))
            : $this->accessibleOrder($orderId, $actor);
        $sources = $this->sources($order);
        $completed = $this->measurements->completedItems($orderId);
        $rows = [...$completed, ...$extra];
        $parents = [];
        foreach ($rows as $row) {
            $parents[(string) $row['measurement_id']] = $row['correction_of_id'] ?? null;
        }
        $contributions = [];
        foreach ($rows as $row) {
            $root = (string) $row['measurement_id'];
            $guard = 0;
            while (($parents[$root] ?? null) !== null && $guard++ < 50) {
                $root = (string) $parents[$root];
            }
            $contributions[] = ['key' => $this->itemKey($row), 'measurement_id' => (string) $row['measurement_id'], 'root_id' => $root,
                'quantity' => (string) $row['quantity'], 'correction' => ($row['correction_of_id'] ?? null) !== null];
        }
        return ['order' => $order, 'sources' => $sources, 'positions' => $this->positionMap($sources),
            'ledger' => $this->ledger($orderId, $sources, $rows), 'contributions' => $contributions,
            // Für commercialProgress: abgeschlossene Zeilen und ob Zusatzzeilen eingerechnet sind.
            'completedRows' => $completed, 'extra' => $extra !== []];
    }

    /**
     * @param list<array<string,mixed>> $sources
     * @param list<array<string,mixed>> $rows abgeschlossene Aufmaßzeilen (Abschlussreihenfolge)
     * @return array<string,array<string,mixed>>
     */
    private function ledger(string $orderId, array $sources, array $rows): array
    {
        if ($this->decisions === null) {
            return [];
        }
        $included = array_flip(array_map(static fn (array $row): string => (string) $row['measurement_id'], $rows));
        // Stichtag: Entscheidungen nach einem nicht enthaltenen Aufmaß gehören nicht zum Stand.
        $decisions = array_values(array_filter($this->decisions->forOrder($orderId),
            static fn (array $row): bool => $row['after_measurement_id'] === null || isset($included[(string) $row['after_measurement_id']])));
        $contributions = array_map(fn (array $row): array => ['key' => $this->itemKey($row), 'measurement_id' => (string) $row['measurement_id'],
            'quantity' => (string) $row['quantity'], 'correction_of_id' => $row['correction_of_id'] ?? null], $rows);
        return (new QuantityLedger())->calculate($this->positionMap($sources), $contributions, $decisions, $this->decisions->changeOrderStates($orderId));
    }

    /** @param array<string,mixed> $actor */
    private function commercialView(array $actor): bool
    {
        return $this->decisions !== null && $this->can($actor, 'billing.read') && $this->can($actor, 'commercial.read');
    }

    /**
     * Wiederaufnahme (Konzept 4.5): Positionen, deren als entfallen entschiedene Menge durch dieses
     * Aufmaß ausgeführt würde.
     *
     * @param array<string,mixed> $measurement
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    private function resumptions(array $measurement, array $items): array
    {
        if ($this->decisions === null) {
            return [];
        }
        $orderId = (string) $measurement['order_id'];
        $sources = $this->sources((array) $this->orders->find($orderId));
        $rows = $this->measurements->completedItems($orderId);
        $before = $this->ledger($orderId, $sources, $rows);
        foreach ($items as $item) {
            $rows[] = [...$item, 'measurement_id' => (string) $measurement['id'], 'correction_of_id' => $measurement['correction_of_id'] ?? null];
        }
        $after = $this->ledger($orderId, $sources, $rows);
        $result = [];
        foreach ($items as $item) {
            $key = $this->itemKey($item);
            $entry = $after[$key] ?? null;
            if ($entry === null || !BigDecimal::of((string) $item['quantity'])->isPositive() || !in_array('resumption', $entry['conflicts'], true)
                || in_array('resumption', $before[$key]['conflicts'] ?? [], true)) {
                continue;
            }
            $remaining = BigDecimal::of($entry['openQuantity']);
            $result[] = ['key' => $key, 'number' => $item['position_number'], 'shortText' => $item['short_text'], 'unit' => $item['unit'],
                'decisionId' => $entry['shortfall']['id'], 'decision' => $entry['shortfall']['decision'], 'label' => $entry['shortfall']['label'],
                'omittedQuantity' => $entry['shortfall']['quantity'], 'remainingQuantity' => $this->quantity($remaining)];
        }
        return $result;
    }

    /**
     * Verbindliche Leistungsstruktur eines Auftrags (Auftragsgrundlage und angenommene Nachträge)
     * mit denselben Freigaberegeln wie die Aufmaße. Enthält verkaufsseitige Einzelpreise; Aufrufer
     * ohne kaufmännische Sicht (mobile Auftragsansicht) entfernen diese selbst.
     *
     * @param array<string,mixed> $actor
     * @return list<array<string,mixed>>
     */
    public function basisPositions(string $orderId, array $actor): array
    {
        return $this->sources($this->accessibleOrder($orderId, $actor));
    }

    /** @param array<string,mixed> $input @param array<string,mixed> $actor @return array<string,mixed> */
    public function create(array $input, array $actor): array
    {
        $this->requireWrite($actor);
        $correctionOf = trim((string) ($input['correctionOf'] ?? ''));
        $orderId = trim((string) ($input['orderId'] ?? ''));
        $corrected = null;
        if ($correctionOf !== '') {
            // Korrekturen abgeschlossener Aufmaße sind dem Abschlussrecht vorbehalten.
            if (!$this->can($actor, 'measurements.complete')) {
                throw new AccessDeniedException('measurements.complete');
            }
            $corrected = $this->measurements->find($correctionOf);
            if ($corrected === null || $corrected['status'] !== 'completed') {
                throw new OrderValidationException(['Korrigiert werden können nur abgeschlossene Aufmaße.']);
            }
            // Korrekturketten (Phase 5.5.2.3): jede Korrektur hängt am Ursprungsaufmaß, auch wenn eine Korrektur
            // korrigiert wird. Abrechnung, Kapazitätstrigger und Leistungsnachweise rechnen stets beim Ursprung
            // (eine Stufe); so bleibt der Überabrechnungsschutz auch bei mehrfachen Korrekturen vollständig.
            $guard = 0;
            while ($corrected['correction_of_id'] !== null && $guard++ < 50) {
                $parent = $this->measurements->find((string) $corrected['correction_of_id']);
                if ($parent === null) {
                    break;
                }
                $corrected = $parent;
            }
            $orderId = (string) $corrected['order_id'];
        }
        $order = $this->accessibleOrder($orderId, $actor);
        // Neues Aufmaß nur bei Aufträgen, die neue Leistungen annehmen; Korrekturen abgeschlossener
        // Aufmaße auch bei abgeschlossenen, nie bei abgerechneten Aufträgen (OrderWorkRules).
        if ($corrected === null ? !OrderWorkRules::acceptsNewWork((string) $order['status']) : !OrderWorkRules::acceptsChanges($order)) {
            throw new OrderValidationException([$corrected === null ? OrderWorkRules::newWorkMessage($order) : OrderWorkRules::changesMessage($order)]);
        }
        if ($this->positionMap($this->sources($order)) === []) {
            throw new OrderValidationException(['Für diesen Auftrag gibt es keine verbindlichen Leistungspositionen. Direkte Regieaufträge werden über Rapporte abgerechnet; Aufmaße sind erst mit angenommenen Nachträgen möglich.']);
        }
        $date = trim((string) ($input['measurementDate'] ?? '')) ?: date('Y-m-d');
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            $title = $corrected !== null ? 'Korrektur zu ' . $corrected['measurement_number'] : 'Aufmaß vom ' . (new DateTimeImmutable($this->validDate($date)))->format('d.m.Y');
        }
        $this->validateHeader($title, $date, (string) ($input['notes'] ?? ''));
        $id = Uuid::v4();
        $now = Clock::now();
        $this->measurements->insert([
            'id' => $id,
            'order_id' => $orderId,
            'title' => $title,
            'measurement_date' => $date,
            'notes' => trim((string) ($input['notes'] ?? '')),
            'correction_of_id' => $corrected['id'] ?? null,
            'created_by_user_id' => (string) $actor['id'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return $this->detail($id, $actor);
    }

    /**
     * Vollständige Ansicht: Positionsbaum je Quelle mit Mengenfortschritt und Summen.
     *
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function detail(string $id, array $actor): array
    {
        $measurement = $this->accessibleMeasurement($id, $actor);
        $order = $this->orders->find((string) $measurement['order_id']);
        $sources = $this->sources((array) $order);
        $completed = $measurement['status'] === 'completed';
        $items = $this->measurements->items($id);
        $current = [];
        foreach ($items as $item) {
            $current[$this->itemKey($item)] = $item;
        }
        $before = $completed ? (int) $measurement['completion_sequence'] : null;
        $previous = $this->sumByKey($this->measurements->completedQuantities((string) $measurement['order_id'], $id, $before));

        $resultSources = [];
        foreach ($sources as $source) {
            $resultSources[] = [
                'type' => $source['type'],
                'id' => $source['id'],
                'label' => $source['label'],
                'adjustment' => $source['adjustment'],
                'nodes' => $this->progressTree($source['nodes'], $current, $previous),
            ];
        }
        // Positionen, die in der aktuellen Grundlage nicht mehr vorkommen, bleiben über den Snapshot sichtbar.
        $known = $this->positionMap($sources);
        $orphans = array_values(array_filter($items, fn (array $item): bool => !isset($known[$this->itemKey($item)])));

        $result = $this->summary($measurement, $actor);
        $result['notes'] = $measurement['notes'];
        $result['sources'] = $resultSources;
        $result['orphanItems'] = array_map(fn (array $item): array => $this->mapItem($item), $orphans);
        $result['totals'] = $completed
            ? array_map(static fn (array $row): array => [
                'sourceType' => $row['source_type'], 'sourceId' => $row['source_id'], 'label' => $row['label'],
                'itemsTotal' => $row['items_total'], 'adjustableTotal' => $row['adjustable_total'],
                'adjustmentAmount' => $row['adjustment_amount'], 'netTotal' => $row['net_total'],
            ], $this->measurements->sourceTotals($id))
            : $this->sourceTotals($sources, $items);
        $result['overruns'] = $completed ? [] : $this->overruns($items, $previous);
        // Kumulierter Aufmaßstand zum Zeitpunkt dieses Aufmaßes (Phase 5.4.2): nur vorher abgeschlossene
        // Aufmaße zählen als „bisher“; spätere Aufmaße verändern die Darstellung nicht.
        $previousNet = BigDecimal::zero();
        foreach ($this->measurements->completedNetTotals((string) $measurement['order_id'], $id, $before) as $value) {
            $previousNet = $previousNet->plus($value);
        }
        $currentNet = BigDecimal::zero();
        foreach ($result['totals'] as $total) {
            $currentNet = $currentNet->plus((string) $total['netTotal']);
        }
        $state = $previous;
        foreach ($items as $item) {
            $key = $this->itemKey($item);
            $state[$key] = ($state[$key] ?? BigDecimal::zero())->plus($item['quantity']);
        }
        $result['cumulative'] = [
            'previousNetTotal' => Decimal::money($previousNet),
            'currentNetTotal' => Decimal::money($currentNet),
            'cumulativeNetTotal' => Decimal::money($previousNet->plus($currentNet)),
            'overrunValue' => (new OrderProgress())->calculate($sources, $state)['totals']['overrunValue'],
        ];
        // Ausgeführte, als entfallen entschiedene Leistung im Entwurf: Hinweis für alle (ohne Werte); die
        // Wiederaufnahme klärt beim Abschluss ein Benutzer mit Abrechnungsrecht (Konzept 4.5).
        $result['resumptionHints'] = !$completed ? array_map(static fn (array $hint): array => ['key' => $hint['key'], 'number' => $hint['number'],
            'shortText' => $hint['shortText'], 'label' => $hint['label']], $this->resumptions($measurement, $items)) : [];
        return $result;
    }

    /**
     * Aufmaßentwürfe eines Auftrags, die als entfallen entschiedene Leistung wieder ausführen
     * (Handlungsbedarf im Auftrag: Übergabe vom Monteur an das Büro).
     *
     * @return list<array{id:string,title:string,positions:list<string>}>
     */
    public function pendingResumptions(string $orderId): array
    {
        if ($this->decisions === null) {
            return [];
        }
        $result = [];
        foreach ($this->measurements->forOrder($orderId) as $row) {
            if ($row['status'] !== 'draft') {
                continue;
            }
            $hints = $this->resumptions($row, $this->measurements->items((string) $row['id']));
            if ($hints !== []) {
                $result[] = ['id' => (string) $row['id'], 'title' => (string) $row['title'], 'positions' => array_map(static fn (array $hint): string => 'Pos. ' . $hint['number'], $hints)];
            }
        }
        return $result;
    }

    /**
     * Speichert Kopfdaten und Mengen eines Entwurfs. Leere Mengen und 0 entfernen die Position.
     *
     * @param array<string,mixed> $input version, title, measurementDate, notes, items: list<{key,quantity}>
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function update(string $id, array $input, array $actor): array
    {
        $measurement = $this->editableDraft($id, $actor);
        $title = trim((string) ($input['title'] ?? ''));
        $date = trim((string) ($input['measurementDate'] ?? ''));
        $notes = trim((string) ($input['notes'] ?? ''));
        $this->validateHeader($title, $date, $notes);
        [$serviceFrom, $serviceTo] = $this->servicePeriod($input);
        $order = $this->orders->find((string) $measurement['order_id']);
        $positions = $this->positionMap($this->sources((array) $order));
        $items = $this->validateItems($input['items'] ?? [], $positions, $id, $measurement['correction_of_id'] !== null);

        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            if (!$this->measurements->updateDraft($id, $this->version($input), $title, $date, $notes, Clock::now(), $serviceFrom, $serviceTo)) {
                throw new OrderValidationException(['Das Aufmaß wurde zwischenzeitlich geändert oder abgeschlossen. Bitte neu laden.']);
            }
            $this->measurements->replaceItems($id, $items);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
        return $this->detail($id, $actor);
    }

    /**
     * Schließt ein Aufmaß verbindlich ab. Überschreitungen der vereinbarten Menge
     * erfordern eine ausdrückliche Bestätigung (confirmOverrun).
     *
     * @param array<string,mixed> $input version, confirmOverrun
     * @param array<string,mixed> $actor
     * @return array{completed:bool,overruns?:list<array<string,mixed>>,measurement?:array<string,mixed>}
     */
    public function complete(string $id, array $input, array $actor): array
    {
        if (!$this->can($actor, 'measurements.complete')) {
            throw new AccessDeniedException('measurements.complete');
        }
        $version = $this->version($input);
        $confirmed = filter_var($input['confirmOverrun'] ?? false, FILTER_VALIDATE_BOOL);
        $confirmedResumption = filter_var($input['confirmResumption'] ?? false, FILTER_VALIDATE_BOOL);
        $confirmedOverbilling = filter_var($input['confirmOverbilling'] ?? false, FILTER_VALIDATE_BOOL);

        // Die Prüfung gegen bereits abgeschlossene Mengen und der Abschluss laufen in
        // derselben Schreibtransaktion: Ein gleichzeitig abgeschlossenes Aufmaß desselben
        // Auftrags wird damit zwingend berücksichtigt.
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $measurement = $this->accessibleMeasurement($id, $actor);
            if ($measurement['status'] !== 'draft' || (int) $measurement['version'] !== $version) {
                throw new OrderValidationException(['Das Aufmaß wurde zwischenzeitlich geändert oder abgeschlossen. Bitte neu laden.']);
            }
            $items = $this->measurements->items($id);
            if ($items === []) {
                throw new OrderValidationException(['Ein Aufmaß ohne Mengen kann nicht abgeschlossen werden.']);
            }
            $previous = $this->sumByKey($this->measurements->completedQuantities((string) $measurement['order_id'], $id));
            $this->assertNotBelowZero($items, $previous);
            $overruns = $this->overruns($items, $previous);
            if ($overruns !== [] && !$confirmed) {
                $this->pdo->rollBack();
                return ['completed' => false, 'overruns' => $overruns];
            }
            // Wiederaufnahme entfallener Leistung bestätigen lassen (D-Regel 3.2) und als neues Ereignis festhalten.
            $resumptions = $this->resumptions($measurement, $items);
            if ($resumptions !== [] && !$confirmedResumption) {
                $this->pdo->rollBack();
                return ['completed' => false, 'resumptions' => $resumptions, 'canDecide' => $this->can($actor, 'billing.write')];
            }
            if ($resumptions !== [] && !$this->can($actor, 'billing.write')) {
                throw new OrderValidationException(['Das Aufmaß führt als entfallen entschiedene Leistung wieder aus. Die Wiederaufnahme bestätigt ein Benutzer mit Abrechnungsrechten; bitte das Büro informieren.']);
            }
            // Schutz bereits reservierter bzw. abgerechneter Mengen (Phase 5.5.2, Konzept 8.1).
            $overbilling = $this->billingImpact($measurement, $items, $actor);
            if ($overbilling['reserved'] !== []) {
                throw new OrderValidationException(['Das Aufmaß senkt Mengen, die bereits zur Abrechnung vorbereitet sind: ' . implode('; ', $overbilling['reserved'])
                    . '. Bitte die vorbereitete Abrechnung zuerst verwerfen oder anpassen und danach das Aufmaß abschließen.']);
            }
            if ($overbilling['billed'] !== [] && !$confirmedOverbilling) {
                $this->pdo->rollBack();
                return ['completed' => false, 'overbilling' => $overbilling['billed']];
            }
            $this->measurements->markOverrunsConfirmed($id, array_column($overruns, 'key'));

            $order = $this->orders->find((string) $measurement['order_id']);
            $totals = $this->sourceTotals($this->sources((array) $order), $items);
            $net = BigDecimal::zero();
            foreach ($totals as $total) {
                $net = $net->plus($total['netTotal']);
            }
            $now = Clock::now();
            $number = $this->numbers->allocate('measurement', 'measurement', $id, Uuid::v4(), new DateTimeImmutable());
            $stored = array_map(static fn (array $total): array => [
                'source_type' => $total['sourceType'], 'source_id' => $total['sourceId'], 'label' => $total['label'],
                'items_total' => $total['itemsTotal'], 'adjustable_total' => $total['adjustableTotal'],
                'adjustment_amount' => $total['adjustmentAmount'], 'net_total' => $total['netTotal'],
            ], $totals);
            if (!$this->measurements->complete($id, $version, $number, Decimal::money($net), (string) $actor['id'], $now, $stored)) {
                throw new OrderValidationException(['Das Aufmaß wurde zwischenzeitlich geändert oder abgeschlossen. Bitte neu laden.']);
            }
            // Erster verbindlicher Leistungsnachweis: Auftrag „Offen“ → „In Bearbeitung“ (mit Verlaufseintrag).
            OrderWorkRules::startExecution($this->pdo, (string) $measurement['order_id'], (string) $actor['id'], 'Automatisch: Aufmaß ' . $number . ' abgeschlossen');
            foreach ($resumptions as $resumption) {
                $this->recordResumption($resumption, $id, $number, $actor, $now);
            }
            // PDF-001: Aufmaßnachweis und bewertetes Aufmaß mit dem jetzt gültigen Stand archivieren (gleiche Transaktion).
            $this->finalization?->archive('measurement', $id, $actor);
            $this->pdo->commit();
            $this->finalization?->settle(true);
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->finalization?->settle(false);
            throw $exception;
        }
        return ['completed' => true, 'measurement' => $this->detail($id, $actor)];
    }

    /**
     * Wirkung eines Aufmaßes auf bereits verbrauchte Mengen: Positionen, deren abrechenbare Menge unter
     * die reservierte (Sperre) bzw. abgerechnete Menge (Bestätigung, danach Überabrechnung mit
     * Handlungsbedarf; historische Rechnungen bleiben unverändert) sinken würde. Ohne Beträge.
     *
     * @param array<string,mixed> $measurement
     * @param list<array<string,mixed>> $items
     * @param array<string,mixed> $actor
     * @return array{reserved:list<string>,billed:list<array<string,string>>}
     */
    private function billingImpact(array $measurement, array $items, array $actor): array
    {
        $result = ['reserved' => [], 'billed' => []];
        $lowers = array_filter($items, static fn (array $item): bool => BigDecimal::of((string) $item['quantity'])->isNegative());
        if ($this->decisions === null || $lowers === []) {
            return $result;
        }
        $orderId = (string) $measurement['order_id'];
        $repository = new PositionBillingRepository($this->pdo);
        if ($repository->lines($orderId) === []) {
            return $result;
        }
        $service = new PositionBillingService($this, $repository);
        $extra = array_map(static fn (array $item): array => $item + ['measurement_id' => (string) $measurement['id'], 'correction_of_id' => $measurement['correction_of_id'] ?? null], $items);
        $before = $service->context($orderId, null)['state']->positions();
        $after = $service->context($orderId, null, $extra)['state']->positions();
        $positions = $this->positionMap($this->sources((array) $this->orders->find($orderId)));
        foreach ($after as $key => $entry) {
            $previous = $before[$key]['overbilled'] ?? BigDecimal::zero();
            if (!$entry['overbilled']->isGreaterThan($previous)) {
                continue;
            }
            $label = 'Pos. ' . ($positions[$key]['number'] ?? '') . ' ' . ($positions[$key]['shortText'] ?? '');
            $settled = $entry['billed']->plus($entry['waived']);
            if ($entry['capacity']->isLessThan($settled->plus($entry['reserved'])) && $entry['reserved']->isPositive() && !$entry['capacity']->isLessThan($settled)) {
                $result['reserved'][] = $label;
                continue;
            }
            if ($entry['reserved']->isPositive()) {
                $result['reserved'][] = $label;
                continue;
            }
            $result['billed'][] = ['key' => $key, 'number' => (string) ($positions[$key]['number'] ?? ''), 'shortText' => (string) ($positions[$key]['shortText'] ?? ''),
                'unit' => (string) ($positions[$key]['unit'] ?? ''), 'billedQuantity' => $this->quantity($settled),
                'executedQuantity' => $this->quantity($entry['capacity']), 'overbilledQuantity' => $this->quantity($entry['overbilled'])];
        }
        return $result;
    }

    /**
     * Wiederaufnahme festhalten: neue Entscheidung ersetzt die Entfallsentscheidung; verbleibender
     * Entfall = noch offene Menge nach diesem Aufmaß, sonst „Noch auszuführen“.
     *
     * @param array<string,mixed> $resumption
     * @param array<string,mixed> $actor
     */
    private function recordResumption(array $resumption, string $measurementId, string $number, array $actor, string $now): void
    {
        $previous = (array) $this->decisions?->find((string) $resumption['decisionId']);
        $remaining = BigDecimal::of((string) $resumption['remainingQuantity']);
        $keep = $remaining->isPositive();
        $this->decisions?->insert([
            'id' => Uuid::v4(), 'order_id' => $previous['order_id'], 'target_source_type' => $previous['target_source_type'],
            'target_source_id' => $previous['target_source_id'], 'target_node_id' => $previous['target_node_id'],
            'position_number' => $previous['position_number'], 'short_text' => $previous['short_text'], 'unit' => $previous['unit'],
            'contract_unit_price' => $previous['contract_unit_price'], 'kind' => 'shortfall',
            'decision' => $keep ? ($previous['decision'] === 'position_omitted' ? 'omitted' : (string) $previous['decision']) : 'execute', 'quantity' => $keep ? $this->quantity($remaining) : null,
            'unit_price' => null, 'basis_quantity' => $this->quantity($remaining), 'after_measurement_id' => $measurementId,
            'measurement_id' => $measurementId, 'agreement_reference' => (string) ($previous['agreement_reference'] ?? ''),
            'reason' => 'Wiederaufnahme bestätigt mit Aufmaß ' . $number, 'supersedes_id' => $previous['id'],
            'user_id' => (string) $actor['id'], 'created_at' => $now,
        ]);
    }

    /** @param array<string,mixed> $actor */
    public function delete(string $id, int $version, array $actor): void
    {
        $this->editableDraft($id, $actor);
        if (!$this->measurements->deleteDraft($id, $version)) {
            throw new OrderValidationException(['Das Aufmaß wurde zwischenzeitlich geändert oder abgeschlossen. Bitte neu laden.']);
        }
    }

    // -------------------------------------------------------------------------
    // Grundlage und Berechnung
    // -------------------------------------------------------------------------

    /**
     * Verbindliche Quellen: ursprüngliche Auftragsgrundlage und angenommene Nachträge.
     * Offene oder abgelehnte Nachträge stehen nie in order_addenda und erscheinen daher nicht.
     *
     * @param array<string,mixed> $order
     * @return list<array<string,mixed>>
     */
    private function sources(array $order): array
    {
        $sources = [];
        if (($order['basis_json'] ?? null) !== null) {
            $label = 'Auftragsgrundlage' . (($order['source_offer_number'] ?? null) ? ' · Angebot ' . $order['source_offer_number'] : '');
            $sources[] = ['type' => self::SOURCE_ORDER, 'id' => (string) $order['id'], 'label' => $label, 'json' => (string) $order['basis_json']];
        }
        foreach ($this->measurements->acceptedAddenda((string) ($order['id'] ?? '')) as $addendum) {
            $label = 'Nachtrag ' . ($addendum['offer_number'] ?? '') . ((int) $addendum['revision_number'] > 0 ? ' · Revision ' . (int) $addendum['revision_number'] : '');
            $sources[] = ['type' => self::SOURCE_ADDENDUM, 'id' => (string) $addendum['id'], 'label' => trim($label), 'json' => (string) $addendum['basis_json']];
        }
        return $this->basis->read($sources);
    }

    /** @param list<array<string,mixed>> $sources @return array<string,array<string,mixed>> */
    private function positionMap(array $sources): array
    {
        $map = [];
        foreach ($sources as $source) {
            foreach ($source['positions'] as $key => $position) {
                $map[$key] = $position;
            }
        }
        return $map;
    }

    /**
     * @param mixed $raw
     * @param array<string,array<string,mixed>> $positions
     * @return list<array<string,mixed>>
     */
    private function validateItems(mixed $raw, array $positions, string $measurementId, bool $correction): array
    {
        if (!is_array($raw)) {
            throw new OrderValidationException(['Aufmaßmengen müssen als Liste übergeben werden.']);
        }
        $items = [];
        $seen = [];
        $order = array_flip(array_keys($positions));
        foreach (array_values($raw) as $entry) {
            $key = is_array($entry) ? (string) ($entry['key'] ?? '') : '';
            $position = $positions[$key] ?? null;
            if ($position === null) {
                throw new OrderValidationException(['Eine Aufmaßposition gehört nicht zu den verbindlichen Leistungen dieses Auftrags.']);
            }
            if (isset($seen[$key])) {
                throw new OrderValidationException(['Position ' . $position['number'] . ' wurde mehrfach übermittelt.']);
            }
            $seen[$key] = true;
            $text = trim(str_replace(',', '.', (string) ($entry['quantity'] ?? '')));
            if ($text === '') {
                continue;
            }
            try {
                $quantity = Decimal::parse($text, Decimal::QUANTITY_SCALE, 'Menge');
            } catch (\InvalidArgumentException $exception) {
                throw new OrderValidationException(['Position ' . $position['number'] . ': ' . $exception->getMessage()]);
            }
            if ($quantity->isZero()) {
                continue;
            }
            if ($quantity->isNegative() && !$correction) {
                throw new OrderValidationException(['Position ' . $position['number'] . ': Negative Mengen sind nur in Korrekturaufmaßen zulässig.']);
            }
            $items[] = [
                'id' => Uuid::v4(),
                'measurement_id' => $measurementId,
                'source_type' => $position['sourceType'],
                'source_id' => $position['sourceId'],
                'node_id' => $position['nodeId'],
                'position_number' => $position['number'],
                'short_text' => $position['shortText'],
                'unit' => $position['unit'],
                'effective_type' => $position['effectiveType'],
                'agreed_quantity' => $position['agreedQuantity'],
                'unit_price' => $position['unitPrice'],
                'quantity' => (string) $quantity->toScale(Decimal::QUANTITY_SCALE, RoundingMode::HalfUp),
                'line_total' => $this->lineTotal($quantity, $position['unitPrice']),
                'overrun_confirmed' => 0,
                'sort_order' => $order[$key],
            ];
        }
        return $items;
    }

    /** Gleiche Rundung wie in der Angebotskalkulation: Menge × Einzelpreis, kaufmännisch auf Cent. */
    private function lineTotal(BigDecimal $quantity, string $unitPrice): string
    {
        return Decimal::money($quantity->multipliedBy($unitPrice));
    }

    /**
     * Summen je Quelldokument. Nachlass/Aufschlag des Angebots bzw. Nachtrags gilt nur für
     * Normalpositionen und wird im Verhältnis zur vereinbarten Normalsumme anteilig angewendet,
     * damit ein vollständig aufgemessener Auftrag (bis auf Rundung) seiner Auftragssumme entspricht.
     *
     * @param list<array<string,mixed>> $sources
     * @param list<array<string,mixed>> $items
     * @return list<array{sourceType:string,sourceId:string,label:string,itemsTotal:string,adjustableTotal:string,adjustmentAmount:string,netTotal:string}>
     */
    private function sourceTotals(array $sources, array $items): array
    {
        $labels = [];
        $adjustments = [];
        foreach ($sources as $source) {
            $sourceKey = $source['type'] . ':' . $source['id'];
            $labels[$sourceKey] = $source['label'];
            $adjustments[$sourceKey] = $source['adjustment'];
        }
        $groups = [];
        foreach ($items as $item) {
            $sourceKey = $item['source_type'] . ':' . $item['source_id'];
            $groups[$sourceKey] ??= ['type' => $item['source_type'], 'id' => $item['source_id'], 'items' => BigDecimal::zero(), 'adjustable' => BigDecimal::zero()];
            $groups[$sourceKey]['items'] = $groups[$sourceKey]['items']->plus($item['line_total']);
            if ($item['effective_type'] === 'normal') {
                $groups[$sourceKey]['adjustable'] = $groups[$sourceKey]['adjustable']->plus($item['line_total']);
            }
        }
        $result = [];
        foreach ($groups as $sourceKey => $group) {
            $adjustment = BigDecimal::zero();
            $base = $adjustments[$sourceKey] ?? null;
            if ($base !== null && !BigDecimal::of($base['subtotal'])->isZero() && !BigDecimal::of($base['signed'])->isZero()) {
                $adjustment = $group['adjustable']->multipliedBy($base['signed'])->dividedBy($base['subtotal'], Decimal::MONEY_SCALE, RoundingMode::HalfUp);
            }
            $result[] = [
                'sourceType' => $group['type'],
                'sourceId' => $group['id'],
                'label' => $labels[$sourceKey] ?? 'Nicht mehr in der Auftragsgrundlage',
                'itemsTotal' => Decimal::money($group['items']),
                'adjustableTotal' => Decimal::money($group['adjustable']),
                'adjustmentAmount' => Decimal::money($adjustment),
                'netTotal' => Decimal::money($group['items']->plus($adjustment)),
            ];
        }
        return $result;
    }

    /**
     * Positionen, deren Gesamtmenge nach diesem Aufmaß die vereinbarte Menge übersteigt.
     *
     * @param list<array<string,mixed>> $items
     * @param array<string,BigDecimal> $previous
     * @return list<array{key:string,number:string,shortText:string,unit:string,agreed:string,total:string,excess:string}>
     */
    private function overruns(array $items, array $previous): array
    {
        $result = [];
        foreach ($items as $item) {
            $key = $this->itemKey($item);
            $quantity = BigDecimal::of($item['quantity']);
            $total = ($previous[$key] ?? BigDecimal::zero())->plus($quantity);
            $agreed = BigDecimal::of($item['agreed_quantity']);
            if ($quantity->isPositive() && $total->isGreaterThan($agreed)) {
                // Nur neue bzw. erhöhte Mehrmengen sind zu bestätigen; bereits bestätigte bleiben sichtbar.
                $before = $previous[$key] ?? BigDecimal::zero();
                $previousExcess = $before->isGreaterThan($agreed) ? $before->minus($agreed) : BigDecimal::zero();
                $result[] = [
                    'previousExcess' => $this->quantity($previousExcess),
                    'newExcess' => $this->quantity($total->minus($agreed)->minus($previousExcess)),
                    'key' => $key,
                    'number' => $item['position_number'],
                    'shortText' => $item['short_text'],
                    'unit' => $item['unit'],
                    'agreed' => $this->quantity($agreed),
                    'total' => $this->quantity($total),
                    'excess' => $this->quantity($total->minus($agreed)),
                ];
            }
        }
        return $result;
    }

    /** @param list<array<string,mixed>> $items @param array<string,BigDecimal> $previous */
    private function assertNotBelowZero(array $items, array $previous): void
    {
        foreach ($items as $item) {
            $total = ($previous[$this->itemKey($item)] ?? BigDecimal::zero())->plus($item['quantity']);
            if ($total->isNegative()) {
                throw new OrderValidationException(['Position ' . $item['position_number'] . ': Die Korrektur würde die insgesamt aufgemessene Menge unter null senken.']);
            }
        }
    }

    /**
     * @param list<array<string,mixed>> $nodes
     * @param array<string,array<string,mixed>> $current
     * @param array<string,BigDecimal> $previous
     * @return list<array<string,mixed>>
     */
    private function progressTree(array $nodes, array $current, array $previous): array
    {
        $result = [];
        foreach ($nodes as $node) {
            if ($node['kind'] === 'title') {
                $node['children'] = $this->progressTree($node['children'], $current, $previous);
                $result[] = $node;
                continue;
            }
            $key = $node['key'];
            $item = $current[$key] ?? null;
            // Abgeschlossene Aufmaße zeigen ihren Snapshot, Entwürfe die aktuelle Grundlage.
            $unitPrice = $item['unit_price'] ?? $node['unitPrice'];
            $agreed = BigDecimal::of($item['agreed_quantity'] ?? $node['agreedQuantity']);
            $before = $previous[$key] ?? BigDecimal::zero();
            $quantity = $item !== null ? BigDecimal::of($item['quantity']) : BigDecimal::zero();
            $total = $before->plus($quantity);
            $result[] = [
                ...$node,
                'unitPrice' => $unitPrice,
                'agreedQuantity' => $this->quantity($agreed),
                'agreedTotal' => $this->lineTotal($agreed, $unitPrice),
                'previousQuantity' => $this->quantity($before),
                'quantity' => $item !== null ? $this->quantity($quantity) : '',
                'lineTotal' => $item['line_total'] ?? '0.00',
                'totalQuantity' => $this->quantity($total),
                'totalValue' => $this->lineTotal($total, $unitPrice),
                'openQuantity' => $this->quantity($agreed->minus($total)),
                'overrun' => $total->isGreaterThan($agreed),
                'overrunConfirmed' => (int) ($item['overrun_confirmed'] ?? 0) === 1,
                // Mehrmenge aus früheren, bereits bestätigten Aufmaßen (ohne erneute Bestätigung sichtbar).
                'previousExcess' => $before->isGreaterThan($agreed) ? $this->quantity($before->minus($agreed)) : '0.000',
            ];
        }
        return $result;
    }

    /**
     * @param list<array<string,mixed>> $nodes
     * @param array<string,list<array<string,mixed>>> $contributions
     * @return list<array<string,mixed>>
     */
    private function withContributions(array $nodes, array $contributions): array
    {
        return array_map(fn (array $node): array => $node['kind'] === 'title'
            ? [...$node, 'children' => $this->withContributions($node['children'], $contributions)]
            : [...$node, 'contributions' => $contributions[$node['key']] ?? []], $nodes);
    }

    /** @param list<array{source_type:string,source_id:string,node_id:string,quantity:string}> $rows @return array<string,BigDecimal> */
    private function sumByKey(array $rows): array
    {
        $sums = [];
        foreach ($rows as $row) {
            $key = $this->itemKey($row);
            $sums[$key] = ($sums[$key] ?? BigDecimal::zero())->plus($row['quantity']);
        }
        return $sums;
    }

    /** @param array<string,mixed> $item */
    private function itemKey(array $item): string
    {
        return $item['source_type'] . ':' . $item['source_id'] . ':' . $item['node_id'];
    }

    private function quantity(BigDecimal $value): string
    {
        return (string) $value->toScale(Decimal::QUANTITY_SCALE, RoundingMode::HalfUp);
    }

    // -------------------------------------------------------------------------
    // Rechte, Zugriff und Validierung
    // -------------------------------------------------------------------------

    /** @param array<string,mixed> $actor @return array<string,mixed> */
    private function accessibleOrder(string $orderId, array $actor): array
    {
        $order = $this->orders->find($orderId);
        if ($order === null) {
            throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
        }
        if (!$this->orders->visibleTo($orderId, $actor)) {
            throw new AccessDeniedException('orders.released.read');
        }
        return $order;
    }

    /** @param array<string,mixed> $actor @return array<string,mixed> */
    private function accessibleMeasurement(string $id, array $actor): array
    {
        $measurement = $this->measurements->find($id);
        if ($measurement === null) {
            throw new OrderValidationException(['Aufmaß wurde nicht gefunden.']);
        }
        // Eigene Aufmaße bleiben erreichbar (auch nach Entzug der Zuordnung), fremde nur an sichtbaren Aufträgen.
        if ($this->isTechnician($actor) && (string) $measurement['created_by_user_id'] !== (string) ($actor['id'] ?? '')
            && !$this->orders->visibleTo((string) $measurement['order_id'], $actor)) {
            throw new AccessDeniedException('orders.released.read');
        }
        return $measurement;
    }

    /** @param array<string,mixed> $actor @return array<string,mixed> */
    private function editableDraft(string $id, array $actor): array
    {
        $this->requireWrite($actor);
        $measurement = $this->accessibleMeasurement($id, $actor);
        if ($measurement['status'] !== 'draft') {
            throw new OrderValidationException(['Abgeschlossene Aufmaße sind unveränderlich. Änderungen bitte über ein Korrekturaufmaß erfassen.']);
        }
        if (!$this->canEditDraft($measurement, $actor)) {
            throw new AccessDeniedException('measurements.write.own');
        }
        return $measurement;
    }

    /** @param array<string,mixed> $measurement @param array<string,mixed> $actor */
    private function canEditDraft(array $measurement, array $actor): bool
    {
        // Monteure bearbeiten eigene Entwürfe; Büro/Admin (Abschlussrecht) alle.
        return $measurement['status'] === 'draft' && $this->can($actor, 'measurements.write')
            && ($this->can($actor, 'measurements.complete') || (string) $measurement['created_by_user_id'] === (string) ($actor['id'] ?? ''));
    }

    private function validateHeader(string $title, string $date, string $notes): void
    {
        $errors = [];
        if ($title === '' || mb_strlen($title) > 200) {
            $errors[] = 'Die Bezeichnung ist erforderlich und darf höchstens 200 Zeichen lang sein.';
        }
        if (mb_strlen($notes) > 5000) {
            $errors[] = 'Bemerkungen dürfen höchstens 5.000 Zeichen lang sein.';
        }
        try {
            $this->validDate($date);
        } catch (OrderValidationException $exception) {
            $errors = [...$errors, ...$exception->errors];
        }
        if ($errors !== []) {
            throw new OrderValidationException($errors);
        }
    }

    /**
     * Optionaler Leistungszeitraum (von/bis) getrennt vom Aufmaßdatum.
     *
     * @param array<string,mixed> $input
     * @return array{0:?string,1:?string}
     */
    private function servicePeriod(array $input): array
    {
        $from = trim((string) ($input['serviceFrom'] ?? ''));
        $to = trim((string) ($input['serviceTo'] ?? ''));
        $errors = [];
        foreach (['von' => $from, 'bis' => $to] as $label => $value) {
            $parsed = $value === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if ($value !== '' && ($parsed === false || $parsed->format('Y-m-d') !== $value)) {
                $errors[] = 'Leistungszeitraum ' . $label . ': Das Datum ist ungültig.';
            }
        }
        if ($errors === [] && $from !== '' && $to !== '' && $to < $from) {
            $errors[] = 'Der Leistungszeitraum endet vor seinem Beginn.';
        }
        if ($errors !== []) {
            throw new OrderValidationException($errors);
        }
        return [$from !== '' ? $from : null, $to !== '' ? $to : null];
    }

    private function validDate(string $date): string
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new OrderValidationException(['Das Aufmaßdatum ist ungültig.']);
        }
        return $date;
    }

    /** @param array<string,mixed> $input */
    private function version(array $input): int
    {
        $version = (int) ($input['version'] ?? 0);
        if ($version < 1) {
            throw new OrderValidationException(['Versionsangabe fehlt.']);
        }
        return $version;
    }

    /** @param array<string,mixed> $actor */
    private function requireWrite(array $actor): void
    {
        if (!$this->can($actor, 'measurements.write')) {
            throw new AccessDeniedException('measurements.write');
        }
    }

    /** @param array<string,mixed> $actor */
    private function can(array $actor, string $permission): bool
    {
        return RolePermissions::allows((string) ($actor['role'] ?? ''), $permission);
    }

    /** @param array<string,mixed> $actor */
    private function isTechnician(array $actor): bool
    {
        return ($actor['role'] ?? '') === 'technician';
    }

    /** @param array<string,mixed> $row @param array<string,mixed> $actor @return array<string,mixed> */
    private function summary(array $row, array $actor): array
    {
        return [
            'id' => $row['id'],
            'orderId' => $row['order_id'],
            'orderNumber' => $row['order_number'],
            'orderTitle' => $row['order_title'],
            'customerId' => $row['customer_id'] ?? null,
            'customerName' => $row['customer_name'],
            'measurementNumber' => $row['measurement_number'],
            'title' => $row['title'],
            'measurementDate' => $row['measurement_date'],
            'serviceFrom' => $row['service_from'] ?? null,
            'serviceTo' => $row['service_to'] ?? null,
            'status' => $row['status'],
            'netTotal' => $row['net_total'],
            'itemCount' => (int) $row['item_count'],
            'correctionOfId' => $row['correction_of_id'],
            'correctedNumber' => $row['corrected_number'],
            'creatorName' => $row['creator_name'],
            'createdByUserId' => $row['created_by_user_id'],
            'completedByName' => $row['completed_by_name'],
            'completedAt' => $row['completed_at'],
            'createdAt' => $row['created_at'],
            'updatedAt' => $row['updated_at'],
            'version' => (int) $row['version'],
            'canEdit' => $this->canEditDraft($row, $actor),
            'canComplete' => $row['status'] === 'draft' && $this->can($actor, 'measurements.complete'),
            'canCorrect' => $row['status'] === 'completed' && $this->can($actor, 'measurements.complete'),
        ];
    }

    /** @param array<string,mixed> $item @return array<string,mixed> */
    private function mapItem(array $item): array
    {
        return [
            'key' => $this->itemKey($item),
            'number' => $item['position_number'],
            'shortText' => $item['short_text'],
            'unit' => $item['unit'],
            'effectiveType' => $item['effective_type'],
            'unitPrice' => $item['unit_price'],
            'agreedQuantity' => $item['agreed_quantity'],
            'quantity' => $item['quantity'],
            'lineTotal' => $item['line_total'],
        ];
    }
}
