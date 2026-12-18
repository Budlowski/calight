<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Document\DocumentValidationException;
use App\Security\RolePermissions;
use Brick\Math\BigDecimal;
use DateTimeImmutable;
use PDO;
use Throwable;

/**
 * Startseite „Übersicht“ (Büro-Oberfläche): Kennzahlen, Handlungsbedarf, offene Vorgänge, eigene
 * Arbeitswoche und zuletzt geänderte Vorgänge.
 *
 * Grundsätze:
 * - Keine eigene Statuslogik: Zähler und Listen stammen aus den page()-Methoden der Fachdienste
 *   (gleiche Filter, gleiche Sichtbarkeit wie die Modulübersichten, z. B. OrderVisibility für
 *   Monteure). Stunden aus TimeTrackingService::range(), Prüfhinweise aus TimeApprovalService.
 * - Jeder Bereich nur mit Recht und aktivem Modul; Beträge nur mit commercial.read bzw. costs.read.
 * - Keine erfundenen Werte: fehlende Summen (Regie ohne vereinbarte Summe) werden ausgewiesen,
 *   nicht geschätzt. Angebotsgültigkeiten stehen nur im Angebotsdokument und werden hier bewusst
 *   nicht geladen; angezeigt wird stattdessen, seit wann ein Angebot auf Entscheidung wartet.
 */
final class DashboardService
{
    /** Höchstzahl der Zeilen je Gruppe „Offene Vorgänge“ (Rest über „Alle anzeigen“). */
    public const PREVIEW_ROWS = 6;
    /** Zeitraumprüfungen, die auf der Startseite nicht als Handlungsbedarf zählen (wie mobil). */
    private const IGNORED_PERIOD_CODES = ['rhythm', 'unfinished', 'nothing_open'];
    private const ORDER_STATUS = ['open' => 'Offen', 'in_progress' => 'In Bearbeitung', 'completed' => 'Abgeschlossen', 'invoiced' => 'Abgerechnet'];
    private const OFFER_STATUS = ['draft' => 'Entwurf', 'submitted' => 'Abgegeben', 'commissioned' => 'Beauftragt', 'rejected' => 'Abgelehnt'];
    private const WORK_REPORT_STATUS = ['draft' => 'Entwurf', 'submitted' => 'Eingereicht', 'processed' => 'Bearbeitet'];

    public function __construct(
        private PDO $pdo,
        private ModuleService $modules,
        private OfferService $offers,
        private OrderService $orders,
        private MeasurementService $measurements,
        private CustomerProjectService $projects,
        private ?PurchaseOrderService $purchases = null,
        private ?MaterialRequestService $materialRequests = null,
        private ?WorkReportService $workReports = null,
        private ?DailyReportService $dailyReports = null,
        private ?TimeTrackingService $timeTracking = null,
        private ?TimeApprovalService $timeApprovals = null,
    ) {
    }

    /**
     * @param array<string,mixed> $actor angemeldeter Benutzer (id, role, displayName)
     * @return array<string,mixed>
     */
    public function overview(array $actor, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable();
        $today = $now->format('Y-m-d');
        $features = $this->features($actor);
        $commercial = $this->can($actor, 'commercial.read');

        $offers = $features['offers'] ? $this->offerData($commercial, $now) : null;
        $orders = $features['orders'] ? $this->orderData($actor, $commercial) : null;
        $purchases = $features['purchases'] ? $this->purchaseData($actor, $today) : null;
        $materials = $features['materials'] ? $this->materialData($actor) : null;
        $workReports = $features['workReports'] ? $this->workReportData($actor) : null;
        $daily = $features['dailyReports'] ? $this->dailyReportData($actor) : null;
        $measurements = $features['measurements'] ? $this->measurementData($actor) : null;
        $week = $features['time'] ? $this->week($actor, $now) : null;

        return [
            'features' => $features,
            'commercial' => $commercial,
            'today' => $today,
            'isoWeek' => (int) $now->format('W'),
            'summary' => $this->summary($orders, $offers, $materials, $daily, $workReports),
            'quickActions' => $this->quickActions($actor, $features),
            'kpis' => $this->kpis($actor, $offers, $orders, $purchases, $materials, $daily, $workReports, $measurements),
            'attention' => $this->attention($actor, $offers, $orders, $purchases, $materials, $workReports, $daily, $measurements, $week),
            'open' => array_values(array_filter([
                $orders['group'] ?? null, $offers['group'] ?? null, $workReports['group'] ?? null, $daily['group'] ?? null,
                $measurements['group'] ?? null, $purchases['group'] ?? null, $materials['group'] ?? null,
            ])),
            'week' => $week,
            'recent' => $this->recent($actor, $features),
        ];
    }

    /**
     * Sichtbare Bereiche: Recht und aktives Modul (deaktivierte Module erscheinen nicht).
     *
     * @param array<string,mixed> $actor
     * @return array<string,bool>
     */
    public function features(array $actor): array
    {
        $work = $this->modules->isEnabled('work_tracking');
        $procurement = $this->modules->isEnabled('procurement');
        return [
            'offers' => $this->can($actor, 'offers.read'),
            'orders' => $this->can($actor, 'orders.read'),
            'projects' => $this->can($actor, 'projects.read'),
            'measurements' => $this->can($actor, 'measurements.read'),
            'purchases' => $procurement && $this->purchases !== null && $this->can($actor, 'purchases.read'),
            'materials' => $procurement && $this->materialRequests !== null && $this->can($actor, 'reports.read'),
            'workReports' => $work && $this->workReports !== null && $this->can($actor, 'workreports.read'),
            'dailyReports' => $work && $this->dailyReports !== null && $this->can($actor, 'reports.read'),
            'time' => $work && $this->timeTracking !== null && $this->can($actor, 'timesheet.own'),
            'timeApprovals' => $work && $this->can($actor, 'timesheet.manage'),
        ];
    }

    // -------------------------------------------------------------------------
    // Datenquellen je Modul (nur page()-Methoden der Fachdienste)
    // -------------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function offerData(bool $commercial, DateTimeImmutable $now): array
    {
        $drafts = $this->offers->page(['status' => 'draft', 'sort' => 'updated', 'per_page' => '10']);
        // Entscheidung ausstehend: neueste abgegebene Revision normaler Angebote; Nachträge getrennt.
        $submitted = $this->allPages(fn (array $parameters): array => $this->offers->page($parameters), ['status' => 'submitted', 'type' => 'offer', 'sort' => 'updated']);
        $changeOrders = $this->offers->page(['status' => 'submitted', 'type' => 'change_order', 'per_page' => '10']);
        $volume = BigDecimal::zero();
        $oldest = null;
        foreach ($submitted['items'] as $offer) {
            $volume = $volume->plus((string) ($offer['netTotal'] ?? '0'));
            $since = $offer['submittedAt'] ?? null;
            if ($since !== null && ($oldest === null || $since < $oldest)) {
                $oldest = (string) $since;
            }
        }
        $rows = [];
        foreach ([...$submitted['items'], ...$changeOrders['items'], ...$drafts['items']] as $offer) {
            $isChange = ($offer['documentType'] ?? 'offer') === 'change_order';
            $rows[] = $this->row(
                $isChange ? 'Nachtrag' : 'Angebot', (string) ($offer['offerNumber'] ?: 'Entwurf'), (string) $offer['title'], (string) $offer['customerName'],
                (string) ($offer['projectName'] ?? ''), self::OFFER_STATUS[$offer['status']] ?? (string) $offer['status'], 'status-' . $offer['status'],
                $offer['status'] === 'submitted' ? ($offer['submittedAt'] ?? null) : $offer['updatedAt'],
                $offer['status'] === 'submitted' ? 'abgegeben' : 'geändert',
                $commercial ? (string) $offer['netTotal'] : null, '/offers/' . rawurlencode((string) $offer['id']),
            );
        }
        $waitingDays = $oldest !== null ? max(0, (int) (new DateTimeImmutable(substr($oldest, 0, 10)))->diff($now)->days) : null;
        return [
            'drafts' => $drafts['total'], 'submitted' => $submitted['total'], 'changeOrders' => $changeOrders['total'],
            'volume' => $commercial ? (string) $volume->toScale(2) : null, 'oldestWaitingDays' => $waitingDays,
            'group' => $this->group('offers', 'Angebote', 'file-text', $submitted['total'] + $changeOrders['total'] + $drafts['total'], $rows, '/offers'),
        ];
    }

    /** @param array<string,mixed> $actor @return array<string,mixed> */
    private function orderData(array $actor, bool $commercial): array
    {
        $open = $this->orders->page(['status' => 'open', 'sort' => 'updated', 'per_page' => '10'], $actor);
        $progress = $this->orders->page(['status' => 'in_progress', 'sort' => 'updated', 'per_page' => '10'], $actor);
        // Abgeschlossen, noch nicht abgerechnet: Summe nur aus vereinbarten Auftragssummen
        // (Angebotsgrundlage + angenommene Nachträge); Regieaufträge ohne Summe werden gezählt.
        $completed = $this->allPages(fn (array $parameters): array => $this->orders->page($parameters, $actor), ['status' => 'completed', 'sort' => 'updated']);
        $sum = BigDecimal::zero();
        $withoutSum = 0;
        foreach ($completed['items'] as $order) {
            if ($order['contractNetTotal'] === null) {
                $withoutSum++;
            } else {
                $sum = $sum->plus((string) $order['contractNetTotal']);
            }
        }
        $rows = [];
        foreach ([...$progress['items'], ...$open['items'], ...array_slice($completed['items'], 0, self::PREVIEW_ROWS)] as $order) {
            $rows[] = $this->row(
                $order['orderType'] === 'regie' ? 'Regieauftrag' : 'Auftrag', (string) $order['orderNumber'], (string) $order['title'], (string) $order['customerName'],
                (string) ($order['projectName'] ?? ''), self::ORDER_STATUS[$order['status']] ?? (string) $order['status'], 'status-' . $order['status'],
                $order['updatedAt'], 'geändert', $commercial ? $order['contractNetTotal'] : null, '/orders/' . rawurlencode((string) $order['id']),
            );
        }
        return [
            'open' => $open['total'], 'inProgress' => $progress['total'], 'completed' => $completed['total'],
            'completedSum' => $commercial && $completed['total'] > $withoutSum ? (string) $sum->toScale(2) : null, 'completedWithoutSum' => $withoutSum,
            'group' => $this->group('orders', 'Aufträge', 'clipboard-list', $open['total'] + $progress['total'] + $completed['total'], $rows, '/orders'),
        ];
    }

    /** @param array<string,mixed> $actor @return array<string,mixed> */
    private function purchaseData(array $actor, string $today): array
    {
        $drafts = $this->purchases->page(['status' => 'draft', 'sort' => 'updated', 'per_page' => '10'], $actor);
        $ordered = [];
        foreach (['pending', 'partial'] as $delivery) {
            $ordered[] = $this->allPages(fn (array $parameters): array => $this->purchases->page($parameters, $actor), ['status' => 'ordered', 'delivery' => $delivery, 'sort' => 'updated']);
        }
        $waiting = [...$ordered[0]['items'], ...$ordered[1]['items']];
        $isLate = static fn (array $order): bool => ($order['expectedDeliveryDate'] ?? null) !== null && $order['expectedDeliveryDate'] < $today;
        $overdue = array_values(array_filter($waiting, $isLate));
        // Überfällige zuerst, dann nach Liefertermin; Entwürfe am Ende.
        usort($waiting, static fn (array $a, array $b): int => [!$isLate($a), $a['expectedDeliveryDate'] ?? '9999'] <=> [!$isLate($b), $b['expectedDeliveryDate'] ?? '9999']);
        $rows = [];
        foreach ([...$waiting, ...$drafts['items']] as $order) {
            $late = $order['status'] === 'ordered' && $isLate($order);
            $rows[] = $this->row(
                'Bestellung', (string) ($order['orderNumber'] ?: 'Entwurf'), (string) ($order['title'] ?: $order['supplierName']), (string) $order['supplierName'],
                (string) ($order['jobNumber'] ?? ''), $late ? 'Lieferung überfällig' : ($order['status'] === 'draft' ? 'Entwurf' : (string) $order['deliveryLabel']),
                $late ? 'status-overdue' : 'status-' . $order['status'], $order['expectedDeliveryDate'] ?? $order['orderDate'] ?? null,
                ($order['expectedDeliveryDate'] ?? null) !== null ? 'Liefertermin' : 'bestellt', null, '/purchase-orders/' . rawurlencode((string) $order['id']),
            );
        }
        $waitingTotal = $ordered[0]['total'] + $ordered[1]['total'];
        return [
            'drafts' => $drafts['total'], 'waiting' => $waitingTotal, 'overdue' => count($overdue),
            'group' => $this->group('purchases', 'Bestellungen', 'shopping-cart', $waitingTotal + $drafts['total'], $rows, '/purchase-orders'),
        ];
    }

    /** @param array<string,mixed> $actor @return array<string,mixed> */
    private function materialData(array $actor): array
    {
        $open = $this->allPages(fn (array $parameters): array => $this->materialRequests->page($parameters, $actor), ['status' => 'open', 'sort' => 'created']);
        $own = count(array_filter($open['items'], static fn (array $request): bool => (string) $request['createdByUserId'] === (string) ($actor['id'] ?? '')));
        $rows = array_map(fn (array $request): array => $this->row(
            'Materialbedarf', (string) ($request['orderNumber'] ?? $request['costCenterNumber'] ?? ''), self::shorten((string) $request['description']), (string) ($request['customerName'] ?? ''),
            '', $request['neededBy'] ? 'Bis ' . self::germanDate((string) $request['neededBy']) : 'Offen', 'status-open', $request['createdAt'], 'angefordert', null,
            '/material-requests' . ($request['orderId'] ? '?order=' . rawurlencode((string) $request['orderId']) : ''),
        ), $open['items']);
        return [
            'open' => $open['total'], 'own' => $own,
            'group' => $this->group('materials', 'Materialbedarf', 'package', $open['total'], $rows, '/material-requests'),
        ];
    }

    /** @param array<string,mixed> $actor @return array<string,mixed> */
    private function workReportData(array $actor): array
    {
        $drafts = $this->allPages(fn (array $parameters): array => $this->workReports->page($parameters, $actor), ['status' => 'draft', 'sort' => 'updated']);
        $submitted = $this->workReports->page(['status' => 'submitted', 'sort' => 'updated', 'per_page' => '10'], $actor);
        $unconfirmed = $this->workReports->page(['status' => 'submitted', 'confirmation' => 'none', 'per_page' => '10'], $actor)['total'];
        $ownDrafts = count(array_filter($drafts['items'], fn (array $report): bool => $this->own($report['createdByUserId'] ?? null, $actor)));
        $rows = array_map(fn (array $report): array => $this->row(
            'Rapport', (string) ($report['reportNumber'] ?: 'Entwurf'), (string) ($report['orderTitle'] ?: 'Rapport vom ' . self::germanDate((string) $report['workDate'])),
            (string) $report['customerName'], (string) ($report['orderNumber'] ?? ''),
            self::WORK_REPORT_STATUS[$report['status']] ?? (string) $report['status'],
            'status-' . $report['status'], $report['workDate'], 'Leistungstag', null, '/work-reports/' . rawurlencode((string) $report['id']),
        ), [...$submitted['items'], ...$drafts['items']]);
        return [
            'drafts' => $drafts['total'], 'ownDrafts' => $ownDrafts, 'submitted' => $submitted['total'], 'unconfirmed' => $unconfirmed,
            'group' => $this->group('workReports', 'Rapporte', 'clipboard-check', $drafts['total'] + $submitted['total'], $rows, '/work-reports'),
        ];
    }

    /** @param array<string,mixed> $actor @return array<string,mixed> */
    private function dailyReportData(array $actor): array
    {
        $open = $this->allPages(fn (array $parameters): array => $this->dailyReports->page($parameters, $actor), ['status' => 'open']);
        $submitted = $this->dailyReports->page(['status' => 'submitted', 'per_page' => '10'], $actor);
        $ownOpen = count(array_filter($open['items'], fn (array $report): bool => $this->own($report['created_by_user_id'] ?? null, $actor)));
        $rows = array_map(fn (array $report): array => $this->row(
            'Tagesbericht', self::germanDate((string) $report['report_date']), (string) ($report['title'] ?: 'Tagesbericht'), (string) ($report['customer_name'] ?? ''),
            (string) ($report['order_number'] ?? $report['cost_center_number'] ?? ''), (string) $report['status_label'], 'status-' . $report['status'],
            $report['report_date'], 'Berichtstag', null, '/daily-reports/' . rawurlencode((string) $report['id']),
        ), [...$submitted['items'], ...$open['items']]);
        return [
            'open' => $open['total'], 'ownOpen' => $ownOpen, 'submitted' => $submitted['total'],
            'group' => $this->group('dailyReports', 'Tagesberichte', 'calendar-days', $open['total'] + $submitted['total'], $rows, '/daily-reports'),
        ];
    }

    /** @param array<string,mixed> $actor @return array<string,mixed> */
    private function measurementData(array $actor): array
    {
        $drafts = $this->allPages(fn (array $parameters): array => $this->measurements->page($parameters, $actor), ['status' => 'draft', 'sort' => 'updated']);
        $ownDrafts = count(array_filter($drafts['items'], fn (array $measurement): bool => $this->own($measurement['createdByUserId'] ?? null, $actor)));
        $rows = array_map(fn (array $measurement): array => $this->row(
            'Aufmaß', (string) ($measurement['measurementNumber'] ?: 'Entwurf'), (string) $measurement['title'], (string) $measurement['customerName'],
            (string) $measurement['orderNumber'], 'Entwurf', 'status-draft', $measurement['measurementDate'], 'Aufmaßtag', null,
            '/measurements/' . rawurlencode((string) $measurement['id']),
        ), $drafts['items']);
        return [
            'drafts' => $drafts['total'], 'ownDrafts' => $ownDrafts,
            'group' => $this->group('measurements', 'Aufmaße', 'ruler', $drafts['total'], $rows, '/measurements'),
        ];
    }

    // -------------------------------------------------------------------------
    // Arbeitswoche (eigene Zeiten)
    // -------------------------------------------------------------------------

    /** @param array<string,mixed> $actor @return array<string,mixed>|null */
    private function week(array $actor, DateTimeImmutable $now): ?array
    {
        $monday = $now->modify('monday this week');
        $sunday = $monday->modify('+6 days');
        try {
            $range = $this->timeTracking->range(null, $monday->format('Y-m-d'), $sunday->format('Y-m-d'), $actor);
        } catch (DocumentValidationException $exception) {
            // Benutzerkonto ohne zugeordneten Mitarbeiter: Hinweis statt Diagramm.
            return ['available' => false, 'message' => implode(' ', $exception->errors)];
        }
        $today = $now->format('Y-m-d');
        $labels = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
        $days = [];
        foreach ($range['days'] as $index => $day) {
            $days[] = [
                'date' => $day['date'], 'label' => $labels[$index] ?? '', 'minutes' => (int) $day['netMinutes'], 'travelMinutes' => (int) $day['travelMinutes'],
                'isToday' => $day['date'] === $today, 'isFuture' => $day['date'] > $today, 'lockStatus' => (string) $day['lockStatus'],
                'absences' => array_values(array_map(static fn (array $absence): string => (string) ($absence['label'] ?? ''), $day['absences'] ?? [])),
            ];
        }
        $locks = array_count_values(array_map(static fn (array $day): string => $day['lockStatus'], array_filter($days, static fn (array $day): bool => $day['minutes'] > 0)));
        $status = match (true) {
            ($locks['reopened'] ?? 0) > 0 => ['Zur Korrektur geöffnet', 'status-in_progress'],
            $locks === [] => ['Noch keine Buchungen', 'status-archived'],
            count($locks) === 1 && isset($locks['approved']) => ['Festgeschrieben', 'status-active'],
            !isset($locks['open']) => ['Eingereicht', 'status-submitted'],
            default => ['Offen', 'status-draft'],
        };
        $hints = [];
        if ($this->timeApprovals !== null) {
            try {
                $period = $this->timeApprovals->period(null, 'week', $today, $actor);
                foreach (['error' => $period['errors'], 'warning' => $period['warnings']] as $level => $issues) {
                    foreach ($issues as $issue) {
                        if (in_array($issue['code'] ?? '', self::IGNORED_PERIOD_CODES, true) || (($issue['date'] ?? null) !== null && $issue['date'] > $today)) {
                            continue;
                        }
                        $hints[] = ['level' => $level, 'message' => (string) $issue['message']];
                    }
                }
            } catch (Throwable) {
                $hints = [];
            }
        }
        return [
            'available' => true,
            'from' => $range['from'], 'to' => $range['to'], 'days' => $days,
            'totalMinutes' => (int) $range['totals']['netMinutes'], 'travelMinutes' => (int) $range['totals']['travelMinutes'],
            'todayMinutes' => (int) (array_values(array_filter($days, static fn (array $day): bool => $day['isToday']))[0]['minutes'] ?? 0),
            'maxMinutes' => max(60, ...array_column($days, 'minutes')),
            'status' => $status[0], 'statusClass' => $status[1], 'hints' => array_slice($hints, 0, 3),
            'reopenedDays' => $locks['reopened'] ?? 0,
        ];
    }

    // -------------------------------------------------------------------------
    // Kopf, Kennzahlen, Handlungsbedarf
    // -------------------------------------------------------------------------

    /** Kurze Zusammenfassung ausschließlich aus vorhandenen Zählern. */
    private function summary(?array $orders, ?array $offers, ?array $materials, ?array $daily, ?array $workReports): string
    {
        $parts = [];
        if ($orders !== null && $orders['inProgress'] > 0) $parts[] = self::count($orders['inProgress'], 'Auftrag', 'Aufträge') . ' in Bearbeitung';
        if ($offers !== null && $offers['submitted'] > 0) $parts[] = self::count($offers['submitted'], 'Angebot wartet', 'Angebote warten') . ' auf Entscheidung';
        if ($materials !== null && $materials['open'] > 0) $parts[] = self::count($materials['open'], 'offene Materialanforderung', 'offene Materialanforderungen');
        if ($parts === [] && $daily !== null && $daily['ownOpen'] > 0) $parts[] = self::count($daily['ownOpen'], 'eigener Tagesbericht', 'eigene Tagesberichte') . ' noch offen';
        if ($parts === [] && $workReports !== null && $workReports['ownDrafts'] > 0) $parts[] = self::count($workReports['ownDrafts'], 'Rapportentwurf', 'Rapportentwürfe');
        if ($parts === []) return '';
        $last = array_pop($parts);
        return 'Aktuell: ' . ($parts === [] ? $last : implode(', ', $parts) . ' und ' . $last) . '.';
    }

    /** @param array<string,mixed> $actor @param array<string,bool> $features @return list<array{label:string,icon:string,url:string}> */
    private function quickActions(array $actor, array $features): array
    {
        $actions = [];
        if ($features['offers'] && $this->can($actor, 'offers.write')) $actions[] = ['label' => 'Angebot anlegen', 'icon' => 'file-plus', 'url' => '/offers?new=1'];
        if ($features['orders'] && $this->can($actor, 'orders.write')) $actions[] = ['label' => 'Regieauftrag anlegen', 'icon' => 'clipboard-list', 'url' => '/orders?new=1'];
        if ($features['time']) $actions[] = ['label' => 'Zeit erfassen', 'icon' => 'clock-3', 'url' => '/time-tracking'];
        if ($features['dailyReports'] && $this->can($actor, 'reports.write')) $actions[] = ['label' => 'Tagesbericht', 'icon' => 'calendar-days', 'url' => '/daily-reports'];
        return array_slice($actions, 0, 4);
    }

    /**
     * Höchstens vier Kennzahlen, je nach Rolle. Büro: Angebote in Entscheidung, laufende und
     * abzurechnende Aufträge, offene Bestellungen. Monteure: eigene offene Erfassungen.
     *
     * @param array<string,mixed> $actor
     * @return list<array<string,mixed>>
     */
    private function kpis(array $actor, ?array $offers, ?array $orders, ?array $purchases, ?array $materials, ?array $daily, ?array $workReports, ?array $measurements): array
    {
        $kpis = [];
        if ($offers !== null) {
            $kpis[] = ['label' => 'Angebote in Entscheidung', 'value' => $offers['submitted'], 'money' => $offers['volume'], 'moneyLabel' => 'netto Angebotsvolumen',
                'hint' => $offers['drafts'] > 0 ? self::count($offers['drafts'], 'Entwurf', 'Entwürfe') . ' in Arbeit' : 'keine Entwürfe offen', 'url' => '/offers?status=submitted', 'icon' => 'file-text'];
        }
        if ($orders !== null) {
            $kpis[] = ['label' => 'Laufende Aufträge', 'value' => $orders['open'] + $orders['inProgress'], 'money' => null, 'moneyLabel' => '',
                'hint' => $orders['inProgress'] . ' in Bearbeitung · ' . $orders['open'] . ' offen', 'url' => '/orders?status=in_progress', 'icon' => 'clipboard-list'];
            if ($this->can($actor, 'orders.write')) {
                $kpis[] = ['label' => 'Abzurechnen', 'value' => $orders['completed'], 'money' => $orders['completedSum'], 'moneyLabel' => 'netto vereinbart',
                    'hint' => $orders['completedWithoutSum'] > 0 ? self::count($orders['completedWithoutSum'], 'Regieauftrag', 'Regieaufträge') . ' ohne vereinbarte Summe' : 'abgeschlossen, nicht abgerechnet',
                    'url' => '/orders?status=completed', 'icon' => 'badge-euro'];
            }
        }
        if ($purchases !== null) {
            $kpis[] = ['label' => 'Bestellungen unterwegs', 'value' => $purchases['waiting'], 'money' => null, 'moneyLabel' => '',
                'hint' => $purchases['overdue'] > 0 ? self::count($purchases['overdue'], 'Lieferung', 'Lieferungen') . ' überfällig' : 'bestellt, nicht vollständig geliefert',
                'url' => '/purchase-orders?status=ordered', 'icon' => 'truck', 'alert' => $purchases['overdue'] > 0];
        } elseif ($materials !== null && $this->can($actor, 'materials.manage')) {
            $kpis[] = ['label' => 'Materialbedarf offen', 'value' => $materials['open'], 'money' => null, 'moneyLabel' => '', 'hint' => 'Anforderungen aus der Ausführung', 'url' => '/material-requests', 'icon' => 'package'];
        }
        if ($offers === null && !$this->can($actor, 'orders.write')) {
            // Monteure: eigene offene Erfassungen statt kaufmännischer Werte.
            if ($daily !== null) $kpis[] = ['label' => 'Eigene Tagesberichte offen', 'value' => $daily['ownOpen'], 'money' => null, 'moneyLabel' => '', 'hint' => 'Entwurf oder zur Korrektur', 'url' => '/daily-reports?status=open', 'icon' => 'calendar-days'];
            if ($workReports !== null) $kpis[] = ['label' => 'Rapportentwürfe', 'value' => $workReports['ownDrafts'], 'money' => null, 'moneyLabel' => '', 'hint' => 'noch einzureichen', 'url' => '/work-reports?status=draft', 'icon' => 'clipboard-check'];
            if ($measurements !== null) $kpis[] = ['label' => 'Aufmaßentwürfe', 'value' => $measurements['ownDrafts'], 'money' => null, 'moneyLabel' => '', 'hint' => 'noch abzuschließen', 'url' => '/measurements?status=draft', 'icon' => 'ruler'];
        }
        return array_slice($kpis, 0, 4);
    }

    /**
     * Handlungsbedarf aus dem aktuellen Systemzustand, nach Dringlichkeit sortiert (critical,
     * warning, info). Jeder Eintrag verschwindet, sobald die Ursache erledigt ist.
     *
     * @param array<string,mixed> $actor
     * @return list<array{level:string,icon:string,title:string,detail:string,url:string,action:string}>
     */
    private function attention(array $actor, ?array $offers, ?array $orders, ?array $purchases, ?array $materials, ?array $workReports, ?array $daily, ?array $measurements, ?array $week): array
    {
        $items = [];
        $add = static function (string $level, string $icon, string $title, string $detail, string $url, string $action) use (&$items): void {
            $items[] = compact('level', 'icon', 'title', 'detail', 'url', 'action');
        };
        if ($purchases !== null && $purchases['overdue'] > 0) {
            $add('critical', 'truck', self::count($purchases['overdue'], 'Lieferung ist', 'Lieferungen sind') . ' überfällig', 'Liefertermin überschritten, Bestellung noch nicht vollständig geliefert.', '/purchase-orders?status=ordered', 'Bestellungen prüfen');
        }
        if ($week !== null && ($week['available'] ?? false) && $week['reopenedDays'] > 0) {
            $add('critical', 'clock-3', 'Arbeitszeit zur Korrektur geöffnet', self::count($week['reopenedDays'], 'Tag', 'Tage') . ' dieser Woche wurden zur Korrektur zurückgegeben.', '/time-tracking', 'Korrigieren');
        }
        $pendingApprovals = $this->features($actor)['timeApprovals'] ? $this->pendingTimeSubmissions() : 0;
        if ($pendingApprovals > 0) {
            $add('warning', 'user-check', self::count($pendingApprovals, 'Zeitraum wartet', 'Zeiträume warten') . ' auf Festschreibung', 'Von Mitarbeitern eingereichte Arbeitszeiten.', '/time-tracking?view=approvals', 'Freigeben');
        }
        if ($orders !== null && $orders['completed'] > 0 && $this->can($actor, 'orders.write')) {
            $add('warning', 'badge-euro', self::count($orders['completed'], 'Auftrag ist', 'Aufträge sind') . ' abgeschlossen, aber nicht abgerechnet', 'Nach der Rechnungsstellung den Status auf „Abgerechnet“ setzen.', '/orders?status=completed', 'Aufträge öffnen');
        }
        if ($daily !== null && $daily['submitted'] > 0 && $this->can($actor, 'orders.write')) {
            $add('warning', 'calendar-days', self::count($daily['submitted'], 'Tagesbericht wartet', 'Tagesberichte warten') . ' auf Festschreibung', 'Eingereichte Berichte prüfen und festschreiben.', '/daily-reports?status=submitted', 'Prüfen');
        }
        if ($workReports !== null && $workReports['submitted'] > 0 && $this->can($actor, 'workreports.process')) {
            $add('warning', 'clipboard-check', self::count($workReports['submitted'], 'Rapport ist', 'Rapporte sind') . ' eingereicht und unbearbeitet',
                $workReports['unconfirmed'] > 0 ? 'Davon ' . self::count($workReports['unconfirmed'], 'Rapport', 'Rapporte') . ' ohne Bestätigung des Kunden.' : 'Kaufmännisch bearbeiten.', '/work-reports?status=submitted', 'Bearbeiten');
        }
        if ($materials !== null && $materials['open'] > 0 && $this->can($actor, 'materials.manage')) {
            $add('warning', 'package', self::count($materials['open'], 'Materialanforderung ist', 'Materialanforderungen sind') . ' offen', 'Bestellen oder als erledigt markieren.', '/material-requests', 'Anzeigen');
        }
        foreach ($week['hints'] ?? [] as $hint) {
            $add($hint['level'] === 'error' ? 'warning' : 'info', 'clock-3', 'Zeiterfassung dieser Woche', $hint['message'], '/time-tracking', 'Zur Zeiterfassung');
        }
        if ($daily !== null && $daily['ownOpen'] > 0) {
            $add('info', 'calendar-days', self::count($daily['ownOpen'], 'eigener Tagesbericht ist', 'eigene Tagesberichte sind') . ' noch nicht eingereicht', 'Entwurf oder zur Korrektur geöffnet.', '/daily-reports?status=open', 'Fortsetzen');
        }
        if ($workReports !== null && $workReports['ownDrafts'] > 0) {
            $add('info', 'clipboard-check', self::count($workReports['ownDrafts'], 'eigener Rapportentwurf', 'eigene Rapportentwürfe'), 'Leistungsnachweis vervollständigen und einreichen.', '/work-reports?status=draft', 'Fortsetzen');
        }
        if ($measurements !== null && $measurements['ownDrafts'] > 0) {
            $add('info', 'ruler', self::count($measurements['ownDrafts'], 'eigener Aufmaßentwurf', 'eigene Aufmaßentwürfe'), 'Mengen vervollständigen und abschließen.', '/measurements?status=draft', 'Fortsetzen');
        }
        if ($offers !== null && $offers['submitted'] > 0) {
            $add('info', 'file-text', self::count($offers['submitted'], 'Angebot wartet', 'Angebote warten') . ' auf Entscheidung',
                $offers['oldestWaitingDays'] !== null ? 'Das älteste wurde vor ' . self::count($offers['oldestWaitingDays'], 'Tag', 'Tagen') . ' abgegeben.' : 'Beauftragung oder Ablehnung erfassen.', '/offers?status=submitted', 'Nachfassen');
        }
        if ($offers !== null && $offers['changeOrders'] > 0) {
            $add('info', 'file-plus', self::count($offers['changeOrders'], 'Nachtrag wartet', 'Nachträge warten') . ' auf Annahme', 'Abgegebene Nachträge zu laufenden Aufträgen.', '/offers?status=submitted&type=change_order', 'Anzeigen');
        }
        if ($purchases !== null && $purchases['drafts'] > 0 && $this->can($actor, 'purchases.write')) {
            $add('info', 'shopping-cart', self::count($purchases['drafts'], 'Bestellentwurf', 'Bestellentwürfe') . ' noch nicht ausgelöst', 'Prüfen und beim Lieferanten bestellen.', '/purchase-orders?status=draft', 'Anzeigen');
        }
        $rank = ['critical' => 0, 'warning' => 1, 'info' => 2];
        usort($items, static fn (array $a, array $b): int => $rank[$a['level']] <=> $rank[$b['level']]);
        return $items;
    }

    /**
     * Zuletzt geänderte Vorgänge (kein persönliches Bearbeitungsprotokoll vorhanden): Angebote,
     * Aufträge und Objekte nach Änderungszeitpunkt.
     *
     * @param array<string,mixed> $actor @param array<string,bool> $features
     * @return list<array{type:string,icon:string,label:string,detail:string,updatedAt:string,url:string}>
     */
    private function recent(array $actor, array $features): array
    {
        $items = [];
        if ($features['offers']) {
            foreach ($this->offers->page(['sort' => 'updated', 'per_page' => '10'])['items'] as $offer) {
                $items[] = ['type' => ($offer['documentType'] ?? 'offer') === 'change_order' ? 'Nachtrag' : 'Angebot', 'icon' => 'file-text',
                    'label' => (string) $offer['title'], 'detail' => self::join([$offer['offerNumber'] ?? null, $offer['customerName'] ?? null]),
                    'updatedAt' => (string) $offer['updatedAt'], 'url' => '/offers/' . rawurlencode((string) $offer['id'])];
            }
        }
        if ($features['orders']) {
            foreach ($this->orders->page(['sort' => 'updated', 'per_page' => '10'], $actor)['items'] as $order) {
                $items[] = ['type' => 'Auftrag', 'icon' => 'clipboard-list', 'label' => (string) $order['title'],
                    'detail' => self::join([$order['orderNumber'], $order['customerName']]), 'updatedAt' => (string) $order['updatedAt'], 'url' => '/orders/' . rawurlencode((string) $order['id'])];
            }
        }
        if ($features['projects']) {
            foreach ($this->projects->projectPage(['sort' => 'updated', 'per_page' => '10'])['items'] as $project) {
                $items[] = ['type' => 'Objekt', 'icon' => 'building', 'label' => (string) $project['name'],
                    'detail' => self::join([$project['projectNumber'] ?? null, $project['siteCity'] ?? null]), 'updatedAt' => (string) $project['updatedAt'], 'url' => '/projects/' . rawurlencode((string) $project['id'])];
            }
        }
        usort($items, static fn (array $a, array $b): int => strcmp($b['updatedAt'], $a['updatedAt']));
        return array_slice($items, 0, 7);
    }

    // -------------------------------------------------------------------------
    // Hilfen
    // -------------------------------------------------------------------------

    /** Eingereichte, noch nicht festgeschriebene Zeiträume (nur Zähler, ohne Prüflauf). */
    private function pendingTimeSubmissions(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM time_submissions WHERE status = 'submitted'")->fetchColumn();
    }

    /**
     * Alle Seiten einer Liste (Summen über alle Einträge); höchstens 20 Seiten à 100.
     *
     * @param callable(array<string,string>):array<string,mixed> $page
     * @param array<string,string> $parameters
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    private function allPages(callable $page, array $parameters): array
    {
        $items = [];
        $total = 0;
        for ($number = 1; $number <= 20; $number++) {
            $result = $page($parameters + ['per_page' => '100', 'page' => (string) $number]);
            $items = [...$items, ...$result['items']];
            $total = (int) $result['total'];
            if ($number >= (int) ($result['pageCount'] ?? 1)) {
                break;
            }
        }
        return ['items' => $items, 'total' => $total];
    }

    /** @return array<string,mixed> */
    private function row(string $type, string $number, string $title, string $partner, string $object, string $status, string $statusClass, ?string $date, string $dateLabel, ?string $amount, string $url): array
    {
        return compact('type', 'number', 'title', 'partner', 'object', 'status', 'statusClass', 'date', 'dateLabel', 'amount', 'url');
    }

    /** @param list<array<string,mixed>> $rows @return array<string,mixed>|null */
    private function group(string $key, string $label, string $icon, int $total, array $rows, string $url): ?array
    {
        return $total === 0 ? null : ['key' => $key, 'label' => $label, 'icon' => $icon, 'total' => $total,
            'rows' => array_slice($rows, 0, self::PREVIEW_ROWS), 'more' => max(0, $total - min(count($rows), self::PREVIEW_ROWS)), 'url' => $url];
    }

    /** @param array<string,mixed> $actor */
    private function own(mixed $userId, array $actor): bool
    {
        return (string) $userId !== '' && (string) $userId === (string) ($actor['id'] ?? '');
    }

    /** @param array<string,mixed> $actor */
    private function can(array $actor, string $permission): bool
    {
        return RolePermissions::allows((string) ($actor['role'] ?? ''), $permission);
    }

    public static function count(int $count, string $one, string $many): string
    {
        return $count . ' ' . ($count === 1 ? $one : $many);
    }

    private static function germanDate(string $date): string
    {
        return strlen($date) >= 10 ? substr($date, 8, 2) . '.' . substr($date, 5, 2) . '.' . substr($date, 0, 4) : $date;
    }

    /** @param list<mixed> $parts */
    private static function join(array $parts): string
    {
        return implode(' · ', array_values(array_filter(array_map(static fn (mixed $part): string => trim((string) $part), $parts), static fn (string $part): bool => $part !== '')));
    }

    private static function shorten(string $text, int $length = 90): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        return mb_strlen($text) > $length ? mb_substr($text, 0, $length - 1) . '…' : $text;
    }
}
