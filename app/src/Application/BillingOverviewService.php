<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Calculation\Decimal;
use App\Domain\Order\OrderValidationException;
use App\Http\AccessDeniedException;
use App\Infrastructure\Persistence\BillingRepository;
use App\Infrastructure\Persistence\OrderVisibility;
use App\Security\RolePermissions;
use App\Support\ListQuery;
use Brick\Math\BigDecimal;
use PDO;

/**
 * Globale Abrechnungsübersicht (Phase 5.8.1, BILLING_MEASUREMENT_CONCEPT 30): eine Zeile je Auftrag mit den
 * kaufmännischen Kennzahlen des Reiters „Abrechnung“.
 *
 * Keine eigene Berechnung: je Auftrag liefert BillingService::orderFigures() genau die Werte von orderOverview()
 * (Prognose, Abgerechnet, Vorbereitet, Jetzt abrechenbar), der Handlungsbedarf kommt aus der kaufmännischen
 * Abschlussprüfung (OrderClosureCheck::commercial) mit denselben, bereits berechneten Abrechnungsdaten.
 *
 * Ablauf: SQL wählt die Kandidaten (Sichtbarkeit, Suche, Kunde, Art, Status, kaufmännisch offen/abgeschlossen),
 * danach werden die Kennzahlen je Kandidat einmal berechnet, kennzahlbezogen gefiltert, global sortiert, über die
 * ganze gefilterte Menge summiert (Kennzahlenleiste) und erst zuletzt in Seiten geteilt. Nur lesend; keine
 * Archivprüfung, kein Schreibzugriff.
 */
final readonly class BillingOverviewService
{
    public const SORTS = ['action' => 'desc', 'number' => 'desc', 'customer' => 'asc', 'title' => 'asc', 'forecast' => 'desc',
        'invoiced' => 'desc', 'prepared' => 'desc', 'billable' => 'desc', 'updated' => 'desc'];
    public const FILTERS = ['state', 'customer', 'type', 'status'];

    /** Ansichten (Filter „state“); Standard: kaufmännisch offene Aufträge. */
    public const STATES = [
        'open' => 'Kaufmännisch offen',
        'all' => 'Alle Aufträge',
        'billable' => 'Jetzt abrechenbar',
        'prepared' => 'Vorbereitet',
        'drafts' => 'Mit Entwürfen',
        'attention' => 'Handlungsbedarf',
        'completed_open' => 'Operativ abgeschlossen, kaufmännisch offen',
        'unassigned' => 'Offene Leistungszuordnung',
        'undecided' => 'Ungeklärte Mengen',
        'open_progress' => 'Nicht verrechnete Abschläge',
        'closed' => 'Kaufmännisch abgeschlossen',
    ];

    /**
     * Gewichtung des Handlungsbedarfs: Klärungen vor Aktionen; ein Entwurf ist kein Fehler, sondern Arbeitsstand.
     * attention = zu klären, action = kaufmännisch zu erledigen, info = Hinweis.
     */
    private const LEVELS = [
        'billing_review' => 'attention', 'overbilled' => 'attention', 'quantities_undecided' => 'attention',
        'unassigned' => 'attention', 'difference' => 'attention',
        'billing_prepared' => 'action', 'billable' => 'action',
        'billing_drafts' => 'info', 'missing_file' => 'info', 'open_progress' => 'info',
    ];
    private const RANK = ['attention' => 3, 'action' => 2, 'info' => 1];

    public function __construct(private PDO $pdo, private BillingService $billing, private BillingRepository $billings, private OrderClosureCheck $closure, private ModuleService $modules)
    {
    }

    /**
     * @param array<string,mixed> $parameters Anfrageparameter (q, state, customer, type, status, sort, dir, page, per_page)
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function orders(array $parameters, array $actor): array
    {
        $this->requireRead($actor);
        $query = ListQuery::fromArray($parameters, self::SORTS, 'action', self::FILTERS);
        $state = array_key_exists((string) $query->filter('state'), self::STATES) ? (string) $query->filter('state') : 'open';
        $rows = [];
        foreach ($this->candidates($query, $state, $actor) as $order) {
            $rows[] = $this->row($order, $actor);
        }
        $rows = array_values(array_filter($rows, static fn (array $row): bool => self::matches($row, $state)));
        $totals = self::totals($rows);
        usort($rows, self::comparator($query->sort, $query->direction));
        $total = count($rows);
        $pageCount = max(1, (int) ceil($total / $query->perPage));
        $page = min($query->page, $pageCount);
        return [
            'items' => array_slice($rows, ($page - 1) * $query->perPage, $query->perPage),
            'total' => $total, 'page' => $page, 'perPage' => $query->perPage, 'pageCount' => $pageCount,
            'sort' => $query->sort, 'dir' => $query->direction, 'state' => $state,
            'totals' => $totals,
            'moduleEnabled' => $this->moduleEnabled(),
        ];
    }

    /**
     * Ausklappbare Detailzeile (lazy): Herleitung der Kennzahlen und vollständiger Handlungsbedarf eines Auftrags.
     *
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function orderDetail(string $orderId, array $actor): array
    {
        $this->requireRead($actor);
        if (!OrderVisibility::visible($this->pdo, $orderId, $actor)) {
            throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
        }
        $order = $this->billings->orderState($orderId) ?? throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
        return $this->row($order, $actor, true) + ['moduleEnabled' => $this->moduleEnabled()];
    }

    /**
     * Kandidaten per SQL: sichtbare Aufträge, Suche (Auftrag, Bezeichnung, Kunde, Objekt, Angebotsnummer) und
     * die Filter, die ohne Kennzahlen entscheidbar sind.
     *
     * @param array<string,mixed> $actor
     * @return list<array<string,mixed>>
     */
    private function candidates(ListQuery $query, string $state, array $actor): array
    {
        $conditions = [];
        $parameters = [];
        if (OrderVisibility::restricted($actor)) {
            $conditions[] = OrderVisibility::condition('o', 'visibility_user');
            $parameters['visibility_user'] = (string) ($actor['id'] ?? '');
        }
        $index = 0;
        foreach ($query->searchTerms() as $term) {
            $pattern = '%' . addcslashes(mb_strtolower($term, 'UTF-8'), '%_\\') . '%';
            $matches = [];
            foreach (['o.order_number', 'o.title', '(SELECT k.display_name FROM contacts k WHERE k.id = c.contact_id)', 'c.customer_number',
                'p.name', 'p.project_number', '(SELECT so.offer_number FROM offers so WHERE so.id = o.source_offer_id)'] as $column) {
                $name = 'search_' . $index++;
                $matches[] = "calight_fold({$column}) LIKE :{$name} ESCAPE '\\'";
                $parameters[$name] = $pattern;
            }
            $conditions[] = '(' . implode(' OR ', $matches) . ')';
        }
        if ($query->filter('customer') !== null) {
            $conditions[] = 'o.customer_id = :customer';
            $parameters['customer'] = (string) $query->filter('customer');
        }
        if (in_array($query->filter('type'), ['offer', 'regie'], true)) {
            $conditions[] = 'o.order_type = :type';
            $parameters['type'] = (string) $query->filter('type');
        }
        if (in_array($query->filter('status'), ['open', 'in_progress', 'completed'], true)) {
            $conditions[] = 'o.status = :status';
            $parameters['status'] = (string) $query->filter('status');
        }
        if ($state === 'closed') {
            $conditions[] = 'o.billing_closed_at IS NOT NULL';
        } elseif ($state !== 'all') {
            // Alle kennzahlbezogenen Ansichten betreffen kaufmännisch offene Aufträge.
            $conditions[] = 'o.billing_closed_at IS NULL';
        }
        if ($state === 'completed_open') {
            $conditions[] = "o.status = 'completed'";
        }
        $where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
        $statement = $this->pdo->prepare('SELECT o.id FROM orders o LEFT JOIN customers c ON c.id = o.customer_id LEFT JOIN projects p ON p.id = o.project_id' . $where);
        $statement->execute($parameters);
        // Auftragsstände gebündelt laden (eine Abfrage statt einer je Auftrag).
        return $this->billings->orderStates(array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Zeile eines Auftrags aus den zentralen Kennzahlen.
     *
     * @param array<string,mixed> $order @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    private function row(array $order, array $actor, bool $detail = false): array
    {
        $figures = $this->billing->orderFigures($order, $actor);
        $closed = $order['billing_closed_at'] !== null;
        // Handlungsbedarf nur für kaufmännisch offene Aufträge (abgeschlossene haben keinen Abschlussbedarf).
        $check = $closed ? ['blockers' => [], 'confirm' => [], 'hints' => []] : $this->closure->commercial((string) $order['id'], $actor, $figures['facts']);
        $items = [];
        foreach (['blockers' => false, 'hints' => true] as $group => $hint) {
            foreach ($check[$group] as $entry) {
                $key = (string) ($entry['key'] ?? '');
                if (!isset(self::LEVELS[$key])) {
                    continue;
                }
                // Hinweise der Abschlussprüfung (z. B. Abrechenbares bei deaktiviertem Modul) bleiben Hinweise.
                $items[] = ['key' => $key, 'label' => (string) $entry['label'], 'count' => (int) ($entry['count'] ?? 0), 'level' => $hint ? 'info' : self::LEVELS[$key],
                    'target' => (string) ($entry['target'] ?? 'billing')];
            }
        }
        usort($items, static fn (array $a, array $b): int => self::RANK[$b['level']] <=> self::RANK[$a['level']]);
        $keys = array_column($items, 'key');
        $status = (string) $order['status'];
        $row = [
            'id' => (string) $order['id'],
            'number' => (string) $order['order_number'],
            'title' => (string) $order['title'],
            'type' => (string) $order['order_type'],
            'typeLabel' => $order['order_type'] === 'offer' ? 'Angebotsauftrag' : 'Regieauftrag',
            'status' => $status,
            'statusLabel' => OrderWorkRules::STATUS_LABELS[$status] ?? (OrderWorkRules::HISTORICAL_STATUS_LABELS[$status] ?? $status),
            'customerId' => (string) $order['customer_id'],
            'customerName' => (string) ($order['customer_name'] ?? ''),
            'customerNumber' => $order['customer_number'] ?? null,
            'projectName' => $order['project_name'] ?? null,
            'projectNumber' => $order['project_number'] ?? null,
            // Kaufmännischer Stand getrennt vom operativen Auftragsstatus.
            'commercial' => [
                'closed' => $closed,
                'closedAt' => $order['billing_closed_at'],
                'label' => $closed ? (OrderWorkRules::CLOSURE_KINDS[(string) $order['billing_closure_kind']] ?? 'Kaufmännisch abgeschlossen') : 'Kaufmännisch offen',
            ],
            'forecast' => $figures['forecast'],
            // „reports“: vorläufige Prognose eines Regieauftrags aus bewerteten Rapporten (Tooltip in der Oberfläche).
            'forecastBasis' => $figures['forecastBasis'],
            'invoiced' => $figures['invoiced'],
            'invoicedComplete' => $figures['invoicedComplete'],
            'prepared' => $figures['prepared'],
            'billable' => $figures['billable'],
            'openProgress' => $figures['openProgress'],
            'counts' => $figures['counts'],
            'lastChange' => $figures['lastChange'],
            'attention' => [
                'level' => $items[0]['level'] ?? null,
                'primary' => $items[0] ?? null,
                'more' => max(0, count($items) - 1),
                // Weitere Punkte für das „+n“-Badge (Tooltip); vollständig in der Detailansicht.
                'others' => array_map(static fn (array $item): array => ['key' => $item['key'], 'label' => $item['label'], 'level' => $item['level'], 'count' => $item['count']], array_slice($items, 1)),
            ],
            'flags' => [
                'attention' => array_intersect($keys, array_keys(array_filter(self::LEVELS, static fn (string $level): bool => $level === 'attention'))) !== [],
                'unassigned' => in_array('unassigned', $keys, true) || BigDecimal::of($figures['unassigned'])->isPositive(),
                'undecided' => in_array('quantities_undecided', $keys, true),
            ],
        ];
        if ($detail) {
            $row['attention']['items'] = $items;
            $row['breakdown'] = [
                'billableMeasurements' => $figures['billableMeasurements'],
                'billableReports' => $figures['billableReports'],
                'unassigned' => $figures['unassigned'],
            ];
            $row['contract'] = $figures['contract'];
        }
        return $row;
    }

    /** Kennzahlbezogene Ansichten. @param array<string,mixed> $row */
    private static function matches(array $row, string $state): bool
    {
        return match ($state) {
            'billable' => BigDecimal::of($row['billable'])->isPositive(),
            'prepared' => BigDecimal::of($row['prepared'])->isPositive() || $row['counts']['prepared'] > 0,
            'drafts' => $row['counts']['drafts'] > 0,
            'attention' => $row['flags']['attention'],
            'unassigned' => $row['flags']['unassigned'],
            'undecided' => $row['flags']['undecided'],
            'open_progress' => BigDecimal::of($row['openProgress'])->isPositive(),
            default => true,
        };
    }

    /**
     * Kennzahlenleiste über die gesamte gefilterte Menge (nicht nur die Seite). Prognose nur über Aufträge mit
     * Prognose; die Anzahl ohne Prognose wird ausgewiesen statt als 0 gezählt.
     *
     * @param list<array<string,mixed>> $rows
     * @return array<string,mixed>
     */
    public static function totals(array $rows): array
    {
        $zero = BigDecimal::zero();
        $sums = ['forecast' => $zero, 'invoiced' => $zero, 'prepared' => $zero, 'billable' => $zero];
        $counts = ['orders' => count($rows), 'forecast' => 0, 'withoutForecast' => 0, 'invoiced' => 0, 'prepared' => 0, 'billable' => 0, 'attention' => 0,
            'incompleteInvoiced' => 0, 'provisional' => 0];
        foreach ($rows as $row) {
            if ($row['forecast'] === null) {
                $counts['withoutForecast']++;
            } else {
                $counts['forecast']++;
                if (($row['forecastBasis'] ?? null) === 'reports') {
                    $counts['provisional']++;
                }
                $sums['forecast'] = $sums['forecast']->plus($row['forecast']);
            }
            foreach (['invoiced', 'prepared', 'billable'] as $key) {
                $value = BigDecimal::of($row[$key]);
                $sums[$key] = $sums[$key]->plus($value);
                if (!$value->isZero()) {
                    $counts[$key]++;
                }
            }
            if (!$row['invoicedComplete']) {
                $counts['incompleteInvoiced']++;
            }
            if ($row['flags']['attention']) {
                $counts['attention']++;
            }
        }
        return [
            'forecast' => $counts['forecast'] > 0 ? Decimal::money($sums['forecast']) : null,
            'invoiced' => Decimal::money($sums['invoiced']),
            'prepared' => Decimal::money($sums['prepared']),
            'billable' => Decimal::money($sums['billable']),
            'counts' => $counts,
        ];
    }

    /** @return callable(array<string,mixed>,array<string,mixed>):int */
    private static function comparator(string $sort, string $direction): callable
    {
        $factor = $direction === 'asc' ? 1 : -1;
        $money = static fn (?string $value): ?BigDecimal => $value === null ? null : BigDecimal::of($value);
        return static function (array $a, array $b) use ($sort, $factor, $money): int {
            $value = static fn (array $row): mixed => match ($sort) {
                // Standard: zuerst Klärungsbedarf, dann kaufmännisch zu Erledigendes, dann nach abrechenbarem Betrag.
                'action' => [self::RANK[$row['attention']['level'] ?? ''] ?? 0, (float) $row['billable']],
                'number' => $row['number'],
                'customer' => mb_strtolower($row['customerName'], 'UTF-8'),
                'title' => mb_strtolower($row['title'], 'UTF-8'),
                'updated' => $row['lastChange'],
                default => $money($row[$sort]),
            };
            [$left, $right] = [$value($a), $value($b)];
            // Fehlende Werte (Regieauftrag ohne Prognose) stehen unabhängig von der Richtung am Ende.
            if ($left === null || $right === null) {
                $result = ($left === null) <=> ($right === null);
            } else {
                $result = ($left instanceof BigDecimal ? $left->compareTo($right) : $left <=> $right) * $factor;
            }
            return $result !== 0 ? $result : strcmp($b['number'], $a['number']);
        };
    }

    private function moduleEnabled(): bool
    {
        return $this->modules->isEnabled('billing');
    }

    /** @param array<string,mixed> $actor */
    private function requireRead(array $actor): void
    {
        $role = (string) ($actor['role'] ?? '');
        if (!RolePermissions::allows($role, 'billing.read') || !RolePermissions::allows($role, 'commercial.read')) {
            throw new AccessDeniedException('billing.read');
        }
    }
}
