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
 * - Jede Kennzahl verlinkt auf eine Liste mit genau demselben Filter (z. B. Angebote „In Entscheidung“).
 * - Jeder Bereich nur mit Recht und aktivem Modul; Beträge nur mit commercial.read.
 * - Keine erfundenen Werte: fehlende Summen (Regie ohne vereinbarte Summe) werden ausgewiesen,
 *   nicht geschätzt. Angebotsgültigkeiten stehen nur im Angebotsdokument und werden hier bewusst
 *   nicht geladen; angezeigt wird stattdessen, seit wann ein Angebot auf Entscheidung wartet.
 * - Handlungsbedarf fasst gleichartige Hinweise zu einer Gruppe zusammen; ein einzelner Vorgang
 *   verlinkt direkt, mehrere auf die gefilterte Liste.
 */
final class DashboardService
{
    /** Höchstzahl der Zeilen je Gruppe „Offene Vorgänge“ (Rest über „Alle anzeigen“). */
    public const PREVIEW_ROWS = 6;
    /** Höchstzahl der Zeilen im Reiter „Alle“. */
    public const ALL_ROWS = 8;
    /** Zeitraumprüfungen, die auf der Startseite nicht als Handlungsbedarf zählen (wie mobil). */
    private const IGNORED_PERIOD_CODES = ['rhythm', 'unfinished', 'nothing_open'];
    /** Prüfhinweise, die bereits als eigener Handlungsbedarf erscheinen (eigene Berichtsentwürfe). */
    private const COVERED_PERIOD_CODES = ['daily_report_draft', 'draft_report'];
    /** Gruppentitel der Zeiterfassungshinweise: Code => [Titel, Zusatz hinter „n Tage“]. */
    private const TIME_CODES = [
        'empty_day' => ['Zeiterfassung unvollständig', 'ohne Arbeitszeiterfassung'],
        'overlap' => ['Zeitblöcke überschneiden sich', 'betroffen'],
        'invalid' => ['Ungültige Zeitangaben', 'betroffen'],
        'travel' => ['Reisezeit größer als Arbeitszeit', 'betroffen'],
        'interval' => ['Uhrzeiten passen nicht zur Nettozeit', 'betroffen'],
        'times_missing' => ['Uhrzeiten fehlen', 'ohne Beginn und Ende'],
        'booking' => ['Zeitbuchung passt nicht zum Bericht', 'betroffen'],
        'max_daily' => ['Höchstarbeitszeit überschritten', 'betroffen'],
        'regular_daily' => ['Mehr als die reguläre Arbeitszeit', 'betroffen'],
        'sunday' => ['Arbeit an Sonn- oder Feiertagen', 'betroffen'],
        'absence_conflict' => ['Abwesenheit und Arbeitszeit am selben Tag', 'betroffen'],
        'no_target' => ['Buchungen ohne Auftrag oder Kostenstelle', 'betroffen'],
        'untimed' => ['Zeiten ohne Uhrzeit', 'betroffen'],
        'breaks' => ['Ruhepausen prüfen', 'betroffen'],
        'continuous' => ['Lange Arbeit ohne Pause', 'betroffen'],
        'rest' => ['Ruhezeit unterschritten', 'betroffen'],
        'travel_incomplete' => ['Reiseangaben unvollständig', 'betroffen'],
        'correction_draft' => ['Offener Korrekturentwurf', 'betroffen'],
    ];
    private const WEEKDAYS = ['', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];
    private const ORDER_STATUS = ['open' => 'Offen', 'in_progress' => 'In Bearbeitung', 'completed' => 'Abgeschlossen'];
    private const OFFER_STATUS = ['draft' => 'Entwurf', 'submitted' => 'Abgegeben', 'commissioned' => 'Beauftragt', 'rejected' => 'Abgelehnt', 'discarded' => 'Verworfen'];
    private const WORK_REPORT_STATUS = ['draft' => 'Entwurf', 'submitted' => 'Eingereicht', 'processed' => 'Bewertet'];

    public function __construct(
        private PDO $pdo,
        private ModuleService $modules,
        private OfferService $offers,
        private OrderService $orders,
        private MeasurementService $measurements,
        private ObjectService $objects,
        private ?PurchaseOrderService $purchases = null,
        private ?MaterialRequestService $materialRequests = null,
        private ?WorkReportService $workReports = null,
        private ?DailyReportService $dailyReports = null,
        private ?TimeTrackingService $timeTracking = null,
        private ?TimeApprovalService $timeApprovals = null,
        private ?BillingService $billing = null,
        private ?BillingOverviewService $billingOverview = null,
    ) {
    }

    /**
     * @param array<string,mixed> $actor angemeldeter Benutzer (id, role, displayName)
     * @param string|null $week beliebiger Tag der anzuzeigenden Arbeitswoche (Y-m-d), sonst aktuelle Woche
     * @return array<string,mixed>
     */
    public function overview(array $actor, ?DateTimeImmutable $now = null, ?string $week = null): array
    {
        $now ??= new DateTimeImmutable();
        $today = $now->format('Y-m-d');
        $features = $this->features($actor);
        $commercial = $this->can($actor, 'commercial.read');

        $offers = $features['offers'] ? $this->offerData($commercial, $now) : null;
        $orders = $features['orders'] ? $this->orderData($actor, $commercial, $features['billing']) : null;
        $purchases = $features['purchases'] ? $this->purchaseData($actor, $today) : null;
        $materials = $features['materials'] ? $this->materialData($actor) : null;
        $workReports = $features['workReports'] ? $this->workReportData($actor) : null;
        $daily = $features['dailyReports'] ? $this->dailyReportData($actor) : null;
        $measurements = $features['measurements'] ? $this->measurementData($actor) : null;
        $billing = $features['billing'] ? $this->billingData($actor) : null;

        // Handlungsbedarf bezieht sich immer auf die aktuelle Woche; angezeigt wird die gewählte.
        $currentWeek = $features['time'] ? $this->week($actor, $now, $now) : null;
        $selected = self::weekDay($week);
        $shownWeek = $currentWeek;
        if ($currentWeek !== null && $selected !== null && $selected->modify('monday this week')->format('Y-m-d') !== $now->modify('monday this week')->format('Y-m-d')) {
            $shownWeek = $this->week($actor, $selected, $now);
        }

        $attention = $this->attention($actor, $commercial, $offers, $orders, $purchases, $materials, $workReports, $daily, $measurements, $currentWeek, $now, $billing);
        $groups = array_values(array_filter([
            $orders['group'] ?? null, $billing['group'] ?? null, $offers['group'] ?? null, $workReports['group'] ?? null, $daily['group'] ?? null,
            $measurements['group'] ?? null, $purchases['group'] ?? null, $materials['group'] ?? null,
        ]));

        return [
            'features' => $features,
            'commercial' => $commercial,
            'today' => $today,
            'isoWeek' => (int) $now->format('W'),
            'summary' => $this->summary($actor, $offers, $orders, $purchases, $workReports, $daily, $materials, $billing, count($attention)),
            'quickActions' => $this->quickActions($actor, $features, $billing),
            'kpis' => $this->kpis($actor, $offers, $orders, $purchases, $materials, $daily, $workReports, $measurements, $billing),
            'attention' => $attention,
            'attentionLevel' => $attention[0]['level'] ?? null,
            'open' => $this->openGroups($groups),
            'week' => $shownWeek === null ? null : array_diff_key($shownWeek, ['issues' => true]),
            'recent' => $this->recent($actor, $features),
            'isEmpty' => $this->isEmpty($features),
            'setup' => $this->setup($actor),
        ];
    }

    /**
     * RC-001: Kompakte Einrichtungs-Checkliste für Administratoren. Jeder Schritt wird aus dem vorhandenen
     * Datenbestand erkannt (keine eigene Statusverwaltung); Schritte abgeschalteter Module entfallen. Sobald
     * alle Schritte erledigt sind, liefert die Methode null und die Liste beansprucht keinen Platz mehr.
     * Die Oberfläche kann sie außerdem ausblenden (browserlokal).
     *
     * @param array<string,mixed> $actor
     * @return array{steps:list<array{key:string,label:string,hint:string,done:bool,url:string}>,done:int,total:int}|null
     */
    private function setup(array $actor): ?array
    {
        if (!$this->can($actor, 'number_ranges.manage') || !$this->can($actor, 'settings.manage')) {
            return null;
        }
        try {
            $settings = (new \App\Infrastructure\Persistence\DocumentSettingsRepository($this->pdo))->get();
        } catch (Throwable) {
            return null;
        }
        $filled = static fn (string ...$keys): bool => array_filter($keys, static fn (string $key): bool => trim((string) ($settings[$key] ?? '')) === '') === [];
        $exists = fn (string $sql): bool => (bool) $this->pdo->query('SELECT EXISTS(' . $sql . ')')->fetchColumn();
        $work = $this->modules->isEnabled('work_tracking');
        $steps = [
            ['company', 'Unternehmensdaten', 'Firmenname und Anschrift für Briefbogen und Dokumente',
                $filled('companyName', 'street', 'postalCode', 'city'), '/settings#settings-company'],
            ['finance', 'Steuer- und Bankdaten', 'Steuernummer oder USt-ID und Bankverbindung',
                ($filled('taxNumber') || $filled('vatId')) && $filled('iban'), '/settings#settings-finance'],
            ['document', 'Dokumentlayout', 'Logo oder Vorlage für Angebote und weitere Dokumente',
                ($settings['logoData'] ?? null) !== null || is_array($settings['pdfTemplates'] ?? null), '/settings#settings-document'],
            ['numbers', 'Nummernkreise', 'Formate prüfen; gilt als erledigt nach einer Anpassung oder der ersten Vergabe',
                $exists('SELECT 1 FROM number_range_history') || $exists('SELECT 1 FROM assigned_numbers'), '/settings/number-ranges'],
        ];
        if ($work && $this->can($actor, 'employees.manage') && $this->can($actor, 'costs.read')) {
            $steps[] = ['employees', 'Mitarbeiter und Benutzerzuordnung', 'Mindestens ein aktiver Mitarbeiter mit Benutzerkonto',
                $exists('SELECT 1 FROM employees WHERE active = 1 AND user_id IS NOT NULL'), TimeTrackingService::EMPLOYEE_SETUP_URL];
            $steps[] = ['rates', 'Kostensätze', 'Interner Stundenkostensatz je aktivem Mitarbeiter',
                $exists('SELECT 1 FROM employees WHERE active = 1') && !$exists("SELECT 1 FROM employees WHERE active = 1 AND trim(hourly_cost_rate) = ''"), TimeTrackingService::EMPLOYEE_SETUP_URL];
        }
        if ($this->can($actor, 'contact_books.manage')) {
            $steps[] = ['contacts', 'Kontaktbücher', 'Kontakte anlegen oder ein CardDAV-Adressbuch einbinden',
                $exists('SELECT 1 FROM contacts') || $exists('SELECT 1 FROM carddav_connections'), '/settings/contact-books'];
        }
        $done = count(array_filter($steps, static fn (array $step): bool => $step[3]));
        if ($done === count($steps)) {
            return null;
        }
        return [
            'steps' => array_map(static fn (array $step): array => ['key' => $step[0], 'label' => $step[1], 'hint' => $step[2], 'done' => $step[3], 'url' => $step[4]], $steps),
            'done' => $done,
            'total' => count($steps),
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
            'objects' => $this->can($actor, 'objects.read'),
            'measurements' => $this->can($actor, 'measurements.read'),
            'purchases' => $procurement && $this->purchases !== null && $this->can($actor, 'purchases.read'),
            'materials' => $procurement && $this->materialRequests !== null && $this->can($actor, 'reports.read'),
            'workReports' => $work && $this->workReports !== null && $this->can($actor, 'workreports.read'),
            'dailyReports' => $work && $this->dailyReports !== null && $this->can($actor, 'reports.read'),
            'time' => $work && $this->timeTracking !== null && $this->can($actor, 'timesheet.own'),
            'timeApprovals' => $work && $this->can($actor, 'timesheet.manage'),
            // Abrechnungen (Phase 5.8.2): Modul aktiv, Lese- und Preisrecht; Monteure sehen nichts davon.
            'billing' => $this->billing !== null && $this->billingOverview !== null && $this->modules->isEnabled('billing')
                && $this->can($actor, 'billing.read') && $this->can($actor, 'commercial.read'),
        ];
    }

    // -------------------------------------------------------------------------
    // Datenquellen je Modul (nur page()-Methoden der Fachdienste)
    // -------------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function offerData(bool $commercial, DateTimeImmutable $now): array
    {
        $drafts = $this->offers->page(['status' => 'draft', 'sort' => 'updated', 'per_page' => '10']);
        // In Entscheidung: je Angebotskette der zuletzt abgegebene Stand, solange ihm kein späterer
        // abgegebener, angenommener oder abgelehnter Stand folgt. Eine Revision im Entwurf ersetzt ihn
        // erst mit ihrer Abgabe; sie zählt bis dahin separat als Entwurf (keine Doppelzählung).
        $awaiting = $this->allPages(fn (array $parameters): array => $this->offers->page($parameters), ['status' => 'awaiting', 'type' => 'offer', 'sort' => 'updated']);
        $changeOrders = $this->offers->page(['status' => 'awaiting', 'type' => 'change_order', 'sort' => 'updated', 'per_page' => '10']);
        $volume = BigDecimal::zero();
        $oldest = null;
        foreach ($awaiting['items'] as $offer) {
            $volume = $volume->plus((string) ($offer['netTotal'] ?? '0'));
            $since = $offer['handedOverOn'] ?? null;
            if ($since !== null && ($oldest === null || $since < $oldest)) {
                $oldest = (string) $since;
            }
        }
        $rows = [];
        foreach ([...$awaiting['items'], ...$changeOrders['items'], ...$drafts['items']] as $offer) {
            $isChange = ($offer['documentType'] ?? 'offer') === 'change_order';
            $submitted = $offer['status'] === 'submitted';
            $rows[] = $this->row(
                $isChange ? 'Nachtrag' : 'Angebot', (string) ($offer['offerNumber'] ?: 'Entwurf'), (string) $offer['title'], (string) $offer['customerName'],
                (string) ($offer['objectName'] ?? ''), $submitted ? 'In Entscheidung' : (self::OFFER_STATUS[$offer['status']] ?? (string) $offer['status']), 'status-' . $offer['status'],
                $submitted ? ($offer['handedOverOn'] ?? null) : $offer['updatedAt'], $submitted ? 'abgegeben' : 'geändert',
                $commercial ? (string) $offer['netTotal'] : null, '/offers/' . rawurlencode((string) $offer['id']), (string) $offer['updatedAt'],
            );
        }
        return [
            'drafts' => $drafts['total'], 'submitted' => $awaiting['total'], 'changeOrders' => $changeOrders['total'],
            'awaitingItems' => $awaiting['items'], 'changeOrderItems' => $changeOrders['items'],
            'volume' => $commercial ? (string) $volume->toScale(2) : null,
            'oldestWaitingDays' => $oldest !== null ? self::daysSince($oldest, $now) : null,
            'group' => $this->group('offers', 'Angebote', 'file-text', $awaiting['total'] + $changeOrders['total'] + $drafts['total'], $rows, '/offers'),
        ];
    }

    /** @param array<string,mixed> $actor @return array<string,mixed> */
    private function orderData(array $actor, bool $commercial, bool $billingActive = false): array
    {
        $open = $this->orders->page(['status' => 'open', 'sort' => 'updated', 'per_page' => '10'], $actor);
        $progress = $this->orders->page(['status' => 'in_progress', 'sort' => 'updated', 'per_page' => '10'], $actor);
        // Abschluss ausstehend (Phase 5.1, vormals „Abrechnung offen“): operativ abgeschlossen UND kaufmännisch offen. Ohne Preisrecht
        // wird der Abrechnungsfilter serverseitig entfernt; dann zählen alle abgeschlossenen Aufträge
        // und die Zeile heißt neutral „Abgeschlossen“. Summe nur aus vereinbarten Auftragssummen
        // (Angebotsgrundlage + angenommene Nachträge); Regie ohne Summe wird gezählt.
        // PERF-002/CODE-003: Mit Abrechnungsmodul stammen Anzahl, Summe und Handlungsbedarf ausschließlich aus der
        // Abrechnungsübersicht – hier genügt die Trefferzahl (keine vollständige Liste). Ohne Modul bleibt die
        // Auftragsliste die einzige Quelle und wird vollständig summiert.
        $completed = $billingActive
            ? ['items' => [], 'total' => (int) $this->orders->page(['status' => 'completed', 'billing' => 'open', 'sort' => 'updated', 'per_page' => '1'], $actor)['total']]
            : $this->allPages(fn (array $parameters): array => $this->orders->page($parameters, $actor), ['status' => 'completed', 'billing' => 'open', 'sort' => 'updated']);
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
        // UI-003: operativ abgeschlossene Aufträge stehen in der Kennzahl „Abschluss ausstehend“ und im
        // Handlungsbedarf, nicht zusätzlich unter „Offene Vorgänge“.
        foreach ([...$progress['items'], ...$open['items']] as $order) {
            $rows[] = $this->row(
                $order['orderType'] === 'regie' ? 'Regieauftrag' : 'Auftrag', (string) $order['orderNumber'], (string) $order['title'], (string) $order['customerName'],
                (string) ($order['objectName'] ?? ''), $order['status'] === 'completed' && $commercial ? 'Abschluss ausstehend' : (self::ORDER_STATUS[$order['status']] ?? (string) $order['status']), 'status-' . $order['status'],
                $order['updatedAt'], 'geändert', $commercial ? $order['contractNetTotal'] : null, '/orders/' . rawurlencode((string) $order['id']), (string) $order['updatedAt'],
            );
        }
        return [
            'open' => $open['total'], 'inProgress' => $progress['total'], 'completed' => $completed['total'], 'completedItems' => $completed['items'],
            'completedSum' => $commercial && $completed['total'] > $withoutSum ? (string) $sum->toScale(2) : null, 'completedWithoutSum' => $withoutSum,
            'group' => $this->group('orders', 'Aufträge', 'clipboard-list', $open['total'] + $progress['total'], $rows, '/orders?status=active'),
        ];
    }

    /** @param array<string,mixed> $actor @return array<string,mixed> */
    private function purchaseData(array $actor, string $today): array
    {
        $drafts = $this->purchases->page(['status' => 'draft', 'sort' => 'updated', 'per_page' => '10'], $actor);
        // Offene Bestellungen: bestellt und noch nicht vollständig geliefert (gleicher Filter wie die Liste).
        $waiting = $this->allPages(fn (array $parameters): array => $this->purchases->page($parameters, $actor), ['status' => 'ordered', 'delivery' => 'open', 'sort' => 'updated']);
        $isLate = static fn (array $order): bool => ($order['expectedDeliveryDate'] ?? null) !== null && $order['expectedDeliveryDate'] < $today;
        $overdue = array_values(array_filter($waiting['items'], $isLate));
        usort($overdue, static fn (array $a, array $b): int => strcmp((string) $a['expectedDeliveryDate'], (string) $b['expectedDeliveryDate']));
        $rows = [];
        foreach ([...$waiting['items'], ...$drafts['items']] as $order) {
            $late = $order['status'] === 'ordered' && $isLate($order);
            $rows[] = $this->row(
                'Bestellung', (string) ($order['orderNumber'] ?: 'Entwurf'), (string) ($order['title'] ?: $order['supplierName']), (string) $order['supplierName'],
                (string) ($order['jobNumber'] ?? ''), $late ? 'Lieferung überfällig' : ($order['status'] === 'draft' ? 'Entwurf' : (string) $order['deliveryLabel']),
                $late ? 'status-overdue' : 'status-' . $order['status'], $order['expectedDeliveryDate'] ?? $order['orderDate'] ?? null,
                ($order['expectedDeliveryDate'] ?? null) !== null ? 'Liefertermin' : 'bestellt', null, '/purchase-orders/' . rawurlencode((string) $order['id']), (string) $order['updatedAt'],
            );
        }
        // Vorschau der Gruppe: überfällige zuerst, dann nach letzter Änderung.
        usort($rows, static fn (array $a, array $b): int => [$b['statusClass'] === 'status-overdue', $b['updatedAt']] <=> [$a['statusClass'] === 'status-overdue', $a['updatedAt']]);
        return [
            'drafts' => $drafts['total'], 'draftItems' => $drafts['items'], 'waiting' => $waiting['total'], 'overdue' => count($overdue), 'overdueItems' => $overdue,
            'group' => $this->group('purchases', 'Bestellungen', 'shopping-cart', $waiting['total'] + $drafts['total'], $rows, '/purchase-orders'),
        ];
    }

    /** @param array<string,mixed> $actor @return array<string,mixed> */
    private function materialData(array $actor): array
    {
        $open = $this->allPages(fn (array $parameters): array => $this->materialRequests->page($parameters, $actor), ['status' => 'open', 'sort' => 'updated']);
        $own = count(array_filter($open['items'], fn (array $request): bool => $this->own($request['createdByUserId'] ?? null, $actor)));
        $rows = array_map(fn (array $request): array => $this->row(
            'Materialbedarf', (string) ($request['orderNumber'] ?? $request['costCenterNumber'] ?? ''), self::shorten((string) $request['description']), (string) ($request['customerName'] ?? ''),
            '', $request['neededBy'] ? 'Bis ' . self::germanDate((string) $request['neededBy']) : 'Offen', 'status-open', $request['createdAt'], 'angefordert', null,
            self::materialUrl($request), (string) $request['updatedAt'],
        ), $open['items']);
        return [
            'open' => $open['total'], 'own' => $own, 'items' => $open['items'],
            'group' => $this->group('materials', 'Materialbedarf', 'package', $open['total'], $rows, '/material-requests'),
        ];
    }

    /** @param array<string,mixed> $actor @return array<string,mixed> */
    private function workReportData(array $actor): array
    {
        $drafts = $this->allPages(fn (array $parameters): array => $this->workReports->page($parameters, $actor), ['status' => 'draft', 'sort' => 'updated']);
        $submitted = $this->workReports->page(['status' => 'submitted', 'sort' => 'updated', 'per_page' => '10'], $actor);
        $unconfirmed = $this->workReports->page(['status' => 'submitted', 'confirmation' => 'none', 'per_page' => '10'], $actor)['total'];
        $ownDrafts = array_values(array_filter($drafts['items'], fn (array $report): bool => $this->own($report['createdByUserId'] ?? null, $actor)));
        $rows = array_map(fn (array $report): array => $this->row(
            'Rapport', (string) ($report['reportNumber'] ?: 'Entwurf'), self::workReportTitle($report),
            (string) $report['customerName'], (string) ($report['orderNumber'] ?? ''),
            self::WORK_REPORT_STATUS[$report['status']] ?? (string) $report['status'],
            'status-' . $report['status'], $report['workDate'], 'Leistungstag', null, '/work-reports/' . rawurlencode((string) $report['id']), (string) $report['updatedAt'],
        ), [...$submitted['items'], ...$drafts['items']]);
        return [
            'drafts' => $drafts['total'], 'ownDrafts' => count($ownDrafts), 'ownDraftItems' => $ownDrafts,
            'submitted' => $submitted['total'], 'submittedItems' => $submitted['items'], 'unconfirmed' => $unconfirmed,
            'group' => $this->group('workReports', 'Rapporte', 'clipboard-check', $drafts['total'] + $submitted['total'], $rows, '/work-reports'),
        ];
    }

    /** @param array<string,mixed> $actor @return array<string,mixed> */
    private function dailyReportData(array $actor): array
    {
        $open = $this->allPages(fn (array $parameters): array => $this->dailyReports->page($parameters, $actor), ['status' => 'open', 'sort' => 'updated']);
        $submitted = $this->dailyReports->page(['status' => 'submitted', 'sort' => 'updated', 'per_page' => '10'], $actor);
        $ownOpen = array_values(array_filter($open['items'], fn (array $report): bool => $this->own($report['created_by_user_id'] ?? null, $actor)));
        $rows = array_map(fn (array $report): array => $this->row(
            'Tagesbericht', self::germanDate((string) $report['report_date']), (string) ($report['title'] ?: 'Tagesbericht'), (string) ($report['customer_name'] ?? ''),
            (string) ($report['order_number'] ?? $report['cost_center_number'] ?? ''), (string) $report['status_label'], 'status-' . $report['status'],
            $report['report_date'], 'Berichtstag', null, '/daily-reports/' . rawurlencode((string) $report['id']), (string) $report['updated_at'],
        ), [...$submitted['items'], ...$open['items']]);
        return [
            'open' => $open['total'], 'ownOpen' => count($ownOpen), 'ownOpenItems' => $ownOpen, 'submitted' => $submitted['total'], 'submittedItems' => $submitted['items'],
            'group' => $this->group('dailyReports', 'Tagesberichte', 'calendar-days', $open['total'] + $submitted['total'], $rows, '/daily-reports'),
        ];
    }

    /** @param array<string,mixed> $actor @return array<string,mixed> */
    private function measurementData(array $actor): array
    {
        $drafts = $this->allPages(fn (array $parameters): array => $this->measurements->page($parameters, $actor), ['status' => 'draft', 'sort' => 'updated']);
        $ownDrafts = array_values(array_filter($drafts['items'], fn (array $measurement): bool => $this->own($measurement['createdByUserId'] ?? null, $actor)));
        $rows = array_map(fn (array $measurement): array => $this->row(
            'Aufmaß', (string) ($measurement['measurementNumber'] ?: 'Entwurf'), (string) $measurement['title'], (string) $measurement['customerName'],
            (string) $measurement['orderNumber'], 'Entwurf', 'status-draft', $measurement['measurementDate'], 'Aufmaßtag', null,
            '/measurements/' . rawurlencode((string) $measurement['id']), (string) $measurement['updatedAt'],
        ), $drafts['items']);
        return [
            'drafts' => $drafts['total'], 'ownDrafts' => count($ownDrafts), 'ownDraftItems' => $ownDrafts,
            'group' => $this->group('measurements', 'Aufmaße', 'ruler', $drafts['total'], $rows, '/measurements'),
        ];
    }

    /**
     * Abrechnungen (Phase 5.8.2): Kennzahlen und Handlungsbedarf ausschließlich aus BillingOverviewService::dashboard()
     * (dieselben Zeilen, Filter und Summen wie /billings), offene Belege aus BillingService::page() wie /billings/documents.
     * Verworfene Belege zählen nie als offen.
     *
     * @param array<string,mixed> $actor @return array<string,mixed>
     */
    private function billingData(array $actor): array
    {
        $figures = $this->billingOverview->dashboard($actor);
        $drafts = $this->billing->page(['status' => 'draft', 'sort' => 'updated', 'per_page' => '10'], $actor);
        $prepared = $this->billing->page(['status' => 'prepared', 'sort' => 'updated', 'per_page' => '10'], $actor);
        $rows = array_map(fn (array $billing): array => $this->row(
            (string) $billing['kindLabel'], (string) (($billing['number'] ?? '') ?: 'Entwurf'), (string) $billing['title'], (string) $billing['customerName'],
            (string) ($billing['orderNumber'] ?? ''), (string) $billing['statusLabel'], 'status-billing-' . $billing['status'],
            $billing['status'] === 'prepared' ? ($billing['preparedAt'] ?? null) : $billing['updatedAt'], $billing['status'] === 'prepared' ? 'vorbereitet' : 'geändert',
            $billing['status'] === 'prepared' ? $billing['preparedNetTotal'] : $billing['draftNetTotal'], '/billings/' . rawurlencode((string) $billing['id']), (string) $billing['updatedAt'],
        ), [...$prepared['items'], ...$drafts['items']]);
        return $figures + [
            'draftDocuments' => $drafts['total'], 'draftItems' => $drafts['items'],
            'preparedDocuments' => $prepared['total'], 'preparedItems' => $prepared['items'],
            'group' => $this->group('billing', 'Abrechnungen', 'badge-euro', $drafts['total'] + $prepared['total'], $rows, '/billings/documents?status=open'),
        ];
    }

    /**
     * Reiter „Offene Vorgänge“: zuerst „Alle“ (modulübergreifend nach letzter Änderung, begrenzt),
     * dann je Modul. Gesamtzahl = Summe der Modulzahlen; jede Modulliste bleibt über ihren Reiter
     * bzw. die Links unter „Alle“ vollständig erreichbar.
     *
     * @param list<array<string,mixed>> $groups
     * @return list<array<string,mixed>>
     */
    private function openGroups(array $groups): array
    {
        if ($groups === []) {
            return [];
        }
        $clean = array_map(static fn (array $group): array => array_diff_key($group, ['candidates' => true]), $groups);
        if (count($groups) === 1) {
            return $clean;
        }
        $candidates = array_merge(...array_map(static fn (array $group): array => $group['candidates'], $groups));
        usort($candidates, static fn (array $a, array $b): int => strcmp((string) $b['updatedAt'], (string) $a['updatedAt']));
        $total = array_sum(array_column($groups, 'total'));
        $rows = array_slice($candidates, 0, self::ALL_ROWS);
        return [['key' => 'all', 'label' => 'Alle', 'icon' => 'layout-grid', 'total' => $total, 'rows' => $rows, 'more' => max(0, $total - count($rows)), 'url' => null,
            'links' => array_map(static fn (array $group): array => ['label' => $group['label'], 'total' => $group['total'], 'url' => $group['url']], $groups)], ...$clean];
    }

    // -------------------------------------------------------------------------
    // Arbeitswoche (eigene Zeiten)
    // -------------------------------------------------------------------------

    /** RC-002: Link zur Mitarbeiterzuordnung nur für Benutzer, die Mitarbeiter verwalten dürfen. @param array<string,mixed> $actor */
    private function setupUrl(array $actor): ?string
    {
        return $this->can($actor, 'employees.manage') && $this->can($actor, 'costs.read') ? TimeTrackingService::EMPLOYEE_SETUP_URL : null;
    }

    /** @param array<string,mixed> $actor @return array<string,mixed> */
    private function week(array $actor, DateTimeImmutable $day, DateTimeImmutable $now): array
    {
        $monday = $day->modify('monday this week');
        $sunday = $monday->modify('+6 days');
        $today = $now->format('Y-m-d');
        $currentMonday = $now->modify('monday this week');
        $navigation = [
            'isoWeek' => (int) $monday->format('W'), 'isoYear' => (int) $monday->format('o'),
            'rangeLabel' => self::rangeLabel($monday, $sunday),
            'isCurrent' => $monday->format('Y-m-d') === $currentMonday->format('Y-m-d'),
            'previous' => $monday->modify('-7 days')->format('Y-m-d'), 'next' => $monday->modify('+7 days')->format('Y-m-d'),
            'weekUrl' => '/time-tracking?view=week&date=' . $monday->format('Y-m-d'),
        ];
        try {
            $range = $this->timeTracking->range(null, $monday->format('Y-m-d'), $sunday->format('Y-m-d'), $actor);
        } catch (DocumentValidationException $exception) {
            // Benutzerkonto ohne zugeordneten Mitarbeiter: Hinweis statt Diagramm.
            return ['available' => false, 'message' => implode(' ', $exception->errors), 'setupUrl' => $this->setupUrl($actor)] + $navigation;
        }
        $labels = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
        $days = [];
        foreach ($range['days'] as $index => $entry) {
            $days[] = [
                'date' => $entry['date'], 'label' => $labels[$index] ?? '', 'minutes' => (int) $entry['netMinutes'], 'travelMinutes' => (int) $entry['travelMinutes'],
                'isToday' => $entry['date'] === $today, 'isFuture' => $entry['date'] > $today, 'lockStatus' => (string) $entry['lockStatus'],
                'absences' => array_values(array_map(static fn (array $absence): string => (string) ($absence['label'] ?? ''), $entry['absences'] ?? [])),
                'url' => '/time-tracking?view=day&date=' . $entry['date'],
            ];
        }
        $booked = array_filter($days, static fn (array $entry): bool => $entry['minutes'] > 0);
        $locks = array_count_values(array_map(static fn (array $entry): string => $entry['lockStatus'], $booked));
        $status = match (true) {
            ($locks['reopened'] ?? 0) > 0 => ['Zur Korrektur geöffnet', 'status-in_progress'],
            $locks === [] => ['Keine Buchungen', 'status-archived'],
            count($locks) === 1 && isset($locks['approved']) => ['Festgeschrieben', 'status-active'],
            !isset($locks['open']) => ['Eingereicht', 'status-submitted'],
            default => ['Offen', 'status-draft'],
        };
        $issues = [];
        if ($navigation['isCurrent'] && $this->timeApprovals !== null) {
            try {
                $period = $this->timeApprovals->period(null, 'week', $today, $actor);
                foreach (['error' => $period['errors'], 'warning' => $period['warnings']] as $level => $list) {
                    foreach ($list as $issue) {
                        $code = (string) ($issue['code'] ?? '');
                        if (in_array($code, [...self::IGNORED_PERIOD_CODES, ...self::COVERED_PERIOD_CODES], true) || (($issue['date'] ?? null) !== null && $issue['date'] > $today)) {
                            continue;
                        }
                        $issues[] = ['level' => $level, 'code' => $code, 'date' => $issue['date'] ?? null, 'message' => (string) $issue['message']];
                    }
                }
            } catch (Throwable) {
                $issues = [];
            }
        }
        return [
            'available' => true, 'from' => $range['from'], 'to' => $range['to'], 'days' => $days,
            'totalMinutes' => (int) $range['totals']['netMinutes'], 'travelMinutes' => (int) $range['totals']['travelMinutes'],
            'todayMinutes' => $navigation['isCurrent'] ? (int) (array_values(array_filter($days, static fn (array $entry): bool => $entry['isToday']))[0]['minutes'] ?? 0) : null,
            'bookedDays' => count($booked),
            'maxMinutes' => max(60, ...array_column($days, 'minutes')),
            'status' => $status[0], 'statusClass' => $status[1], 'issues' => $issues,
            'reopenedDates' => array_values(array_column(array_filter($days, static fn (array $entry): bool => $entry['lockStatus'] === 'reopened'), 'date')),
        ] + $navigation;
    }

    // -------------------------------------------------------------------------
    // Kopf, Kennzahlen, Handlungsbedarf
    // -------------------------------------------------------------------------

    /**
     * Ein Satz aus den wichtigsten aktuellen Vorgängen (höchstens drei Teile, dringliche zuerst).
     * Aufeinanderfolgende „wartet auf …“-Teile teilen sich das Verb nur bei gleichem Numerus
     * („1 Angebot wartet auf Entscheidung, 1 Rapport auf Bearbeitung …“).
     *
     * @param array<string,mixed> $actor
     */
    private function summary(array $actor, ?array $offers, ?array $orders, ?array $purchases, ?array $workReports, ?array $daily, ?array $materials, ?array $billing = null, int $attention = 0): string
    {
        $parts = [];
        $part = static function (int $count, string $one, string $many, string $verbOne, string $verbMany, string $rest, bool $waits = false) use (&$parts): void {
            if ($count > 0) $parts[] = ['subject' => self::count($count, $one, $many), 'verb' => $count === 1 ? $verbOne : $verbMany, 'rest' => $rest, 'waits' => $waits];
        };
        if ($purchases !== null) $part($purchases['overdue'], 'Lieferung', 'Lieferungen', 'ist', 'sind', 'überfällig');
        if ($offers !== null) $part($offers['submitted'], 'Angebot', 'Angebote', 'wartet', 'warten', 'auf Entscheidung', true);
        if ($workReports !== null && $this->can($actor, 'workreports.process')) $part($workReports['submitted'], 'Rapport', 'Rapporte', 'wartet', 'warten', 'auf Bearbeitung', true);
        if ($daily !== null && $this->can($actor, 'orders.write')) $part($daily['submitted'], 'Tagesbericht', 'Tagesberichte', 'wartet', 'warten', 'auf Festschreibung', true);
        if ($billing !== null) {
            $part($billing['preparedDocuments'], 'vorbereitete Abrechnung', 'vorbereitete Abrechnungen', 'wartet', 'warten', 'auf die Rechnung', true);
            $part($billing['billable']['orders'], 'Auftrag', 'Aufträge', 'hat', 'haben', 'abrechenbare Leistungen');
            $part($billing['closable']['orders'], 'Auftrag', 'Aufträge', 'ist', 'sind', 'kaufmännisch abzuschließen');
        } elseif ($orders !== null && $this->can($actor, 'orders.write')) {
            $part($orders['completed'], 'Auftrag', 'Aufträge', 'ist', 'sind', 'kaufmännisch abzuschließen');
        }
        if ($daily !== null) $part($daily['ownOpen'], 'eigener Tagesbericht', 'eigene Tagesberichte', 'ist', 'sind', 'noch offen');
        if ($workReports !== null) $part($workReports['ownDrafts'], 'Rapportentwurf', 'Rapportentwürfe', 'ist', 'sind', 'noch einzureichen');
        if ($materials !== null && $this->can($actor, 'materials.manage')) $part($materials['open'], 'Materialanforderung', 'Materialanforderungen', 'ist', 'sind', 'offen');
        // RC-003: Keine Entwarnung, solange darunter Handlungsbedarf angezeigt wird (z. B. Zeiterfassung, Kostensätze).
        if ($parts === [] && $attention > 0) {
            return $attention === 1 ? 'Ein Hinweis erfordert Ihre Aufmerksamkeit.' : $attention . ' Hinweise erfordern Ihre Aufmerksamkeit.';
        }
        if ($parts === [] && $orders !== null) $part($orders['inProgress'], 'Auftrag', 'Aufträge', 'ist', 'sind', 'in Bearbeitung');
        if ($parts === []) {
            return $orders !== null || $offers !== null || $daily !== null ? 'Derzeit wartet nichts auf Sie.' : '';
        }
        $parts = array_slice($parts, 0, 3);
        $texts = [];
        foreach ($parts as $index => $entry) {
            // Verb nur weglassen, wenn es identisch ist (gleicher Numerus) – UI-006.
            $shareVerb = $index > 0 && $entry['waits'] && $parts[$index - 1]['waits'] && $entry['verb'] === $parts[$index - 1]['verb'];
            $texts[] = $entry['subject'] . ' ' . ($shareVerb ? '' : $entry['verb'] . ' ') . $entry['rest'];
        }
        $last = array_pop($texts);
        return ($texts === [] ? $last : implode(', ', $texts) . ' und ' . $last) . '.';
    }

    /** Höchstens so viele Schnellaktionen sichtbar; weitere stehen unter „Weitere“. */
    public const VISIBLE_ACTIONS = 5;

    /**
     * Schnellaktionen nach Rechten und Modulen, Schema „<Objekt> anlegen“ (UI-005). Die erste ist die
     * Primäraktion (`primary`); die Reihenfolge ist fachlich festgelegt, nicht zufällig.
     *
     * @param array<string,mixed> $actor @param array<string,bool> $features
     * @return list<array{label:string,icon:string,url:string,primary:bool}>
     */
    private function quickActions(array $actor, array $features, ?array $billing = null): array
    {
        $actions = [];
        $add = static function (string $label, string $icon, string $url) use (&$actions): void {
            $actions[] = ['label' => $label, 'icon' => $icon, 'url' => $url, 'primary' => $actions === []];
        };
        $work = $this->modules->isEnabled('work_tracking');
        if ($features['billing'] && $this->can($actor, 'billing.write') && ($billing['billable']['orders'] ?? 0) > 0) $add('Abrechnen', 'badge-euro', '/billings?state=billable');
        if ($features['offers'] && $this->can($actor, 'offers.write')) $add('Angebot anlegen', 'file-plus', '/offers?new=1');
        if ($features['orders'] && $this->can($actor, 'orders.write')) $add('Regieauftrag anlegen', 'clipboard-list', '/orders?new=1');
        if ($features['time']) $add('Zeit erfassen', 'clock-3', '/time-tracking');
        if ($features['dailyReports'] && $this->can($actor, 'reports.write')) $add('Tagesbericht anlegen', 'calendar-days', '/daily-reports?new=1');
        if ($work && $this->workReports !== null && $this->can($actor, 'workreports.write')) $add('Rapport anlegen', 'clipboard-check', '/work-reports?new=1');
        if ($this->can($actor, 'contacts.write')) $add('Kontakt anlegen', 'user-plus', '/contacts/new');
        if ($features['purchases'] && $this->can($actor, 'purchases.write')) $add('Bestellung anlegen', 'truck', '/purchase-orders?new=1');
        return $actions;
    }

    /**
     * Höchstens sechs Kennzahlen, je nach Rolle. Büro: Angebote in Entscheidung, aktive Aufträge,
     * Abschluss ausstehend, noch abrechenbar, vorbereitet, offene Bestellungen. Monteure: eigene offene
     * Erfassungen. Jede Kennzahl verlinkt auf eine Liste mit identischem Filter und trägt eine
     * Satzdefinition (`definition`, als Tooltip). Beträge sind netto.
     *
     * @param array<string,mixed> $actor
     * @return list<array<string,mixed>>
     */
    private function kpis(array $actor, ?array $offers, ?array $orders, ?array $purchases, ?array $materials, ?array $daily, ?array $workReports, ?array $measurements, ?array $billing = null): array
    {
        $kpis = [];
        if ($offers !== null) {
            $kpis[] = ['label' => 'Angebote in Entscheidung', 'value' => $offers['submitted'], 'money' => $offers['submitted'] > 0 ? $offers['volume'] : null, 'moneyLabel' => 'netto',
                'hint' => $offers['oldestWaitingDays'] !== null && $offers['submitted'] > 0 ? 'ältestes seit ' . self::count($offers['oldestWaitingDays'], 'Tag', 'Tagen') : 'keine abgegebenen Angebote offen',
                'url' => '/offers?status=awaiting&type=offer', 'icon' => 'file-text',
                'definition' => 'Abgegebene Angebote ohne Entscheidung, je Angebotskette die neueste abgegebene Revision; Summe netto.'];
        }
        if ($orders !== null) {
            $kpis[] = ['label' => 'Aktive Aufträge', 'value' => $orders['open'] + $orders['inProgress'], 'money' => null, 'moneyLabel' => '',
                'hint' => self::join([$orders['inProgress'] > 0 ? $orders['inProgress'] . ' in Bearbeitung' : '', $orders['open'] > 0 ? $orders['open'] . ' offen' : '']) ?: 'keine aktiven Aufträge', 'url' => '/orders?status=active', 'icon' => 'clipboard-list',
                'definition' => 'Aufträge mit Status „Offen“ oder „In Bearbeitung“.'];
            if ($billing !== null) {
                // Kaufmännische Kennzahlen ausschließlich aus der Abrechnungsübersicht (UI-002/CODE-003: eine
                // Quelle, gleiche Treffer wie die verlinkte Ansicht). „Noch abrechenbar“ (bis rc.1 „Jetzt abrechenbar“) bleibt eigene Kennzahl.
                $kpis[] = ['label' => 'Abschluss ausstehend', 'value' => $billing['completedOpen']['orders'], 'money' => null, 'moneyLabel' => '',
                    'hint' => $billing['closable']['orders'] > 0 ? 'davon ' . $billing['closable']['orders'] . ' abschließbar' : 'operativ abgeschlossen',
                    'url' => '/billings?state=completed_open', 'icon' => 'clipboard-check',
                    'definition' => 'Operativ abgeschlossene Aufträge, die kaufmännisch noch nicht abgeschlossen sind.'];
                $kpis[] = ['label' => 'Noch abrechenbar', 'value' => self::money($billing['billable']['net']), 'isMoney' => true, 'money' => null, 'moneyLabel' => '',
                    'hint' => $billing['billable']['orders'] > 0 ? self::count($billing['billable']['orders'], 'Auftrag', 'Aufträge') . ' · netto' : 'keine offenen Leistungen',
                    'url' => '/billings?state=billable', 'icon' => 'badge-euro', 'accent' => $billing['billable']['orders'] > 0,
                    'definition' => 'Erbrachte, noch nicht abgerechnete Leistungen aller Aufträge; Summe netto.'];
                $kpis[] = ['label' => 'Vorbereitet', 'value' => self::money($billing['prepared']['net']), 'isMoney' => true, 'money' => null, 'moneyLabel' => '',
                    'hint' => $billing['preparedDocuments'] > 0 ? self::count($billing['preparedDocuments'], 'Abrechnung', 'Abrechnungen') . ' · noch keine Rechnung erfasst' : 'keine Abrechnung vorbereitet',
                    'url' => '/billings?state=prepared', 'icon' => 'file-text',
                    'definition' => 'Vorbereitete Abrechnungen, zu denen noch keine Rechnung erfasst ist; Summe netto.'];
            } elseif ($this->can($actor, 'orders.write')) {
                // Ohne Abrechnungsmodul: dieselbe Definition aus der Auftragsliste (Status „Abgeschlossen“).
                $kpis[] = ['label' => 'Abschluss ausstehend', 'value' => $orders['completed'], 'money' => $orders['completedSum'], 'moneyLabel' => 'netto vereinbart',
                    'hint' => $orders['completedWithoutSum'] > 0 ? self::count($orders['completedWithoutSum'], 'Regieauftrag', 'Regieaufträge') . ' ohne vereinbarte Summe' : 'operativ abgeschlossen',
                    'url' => '/orders?status=completed&billing=open', 'icon' => 'clipboard-check',
                    'definition' => 'Operativ abgeschlossene Aufträge, die kaufmännisch noch nicht abgeschlossen sind.'];
            }
        }
        if ($purchases !== null) {
            $kpis[] = ['label' => 'Offene Bestellungen', 'value' => $purchases['waiting'], 'money' => null, 'moneyLabel' => '',
                'hint' => $purchases['overdue'] > 0 ? self::count($purchases['overdue'], 'Liefertermin', 'Liefertermine') . ' überschritten' : 'bestellt, nicht vollständig geliefert',
                'url' => '/purchase-orders?status=ordered&delivery=open', 'icon' => 'truck', 'alert' => $purchases['overdue'] > 0,
                'definition' => 'Bestellte, noch nicht vollständig gelieferte Bestellungen.'];
        } elseif ($materials !== null && $this->can($actor, 'materials.manage')) {
            $kpis[] = ['label' => 'Materialbedarf offen', 'value' => $materials['open'], 'money' => null, 'moneyLabel' => '', 'hint' => 'Anforderungen aus der Ausführung', 'url' => '/material-requests', 'icon' => 'package',
                'definition' => 'Gemeldeter, noch nicht erledigter Materialbedarf.'];
        }
        if ($offers === null && !$this->can($actor, 'orders.write')) {
            // Monteure: eigene offene Erfassungen statt kaufmännischer Werte.
            if ($daily !== null) $kpis[] = ['label' => 'Eigene Tagesberichte offen', 'value' => $daily['ownOpen'], 'money' => null, 'moneyLabel' => '', 'hint' => 'Entwurf oder zur Korrektur', 'url' => '/daily-reports?status=open', 'icon' => 'calendar-days', 'definition' => 'Eigene Tagesberichte im Entwurf oder zur Korrektur.'];
            if ($workReports !== null) $kpis[] = ['label' => 'Rapportentwürfe', 'value' => $workReports['ownDrafts'], 'money' => null, 'moneyLabel' => '', 'hint' => 'noch einzureichen', 'url' => '/work-reports?status=draft', 'icon' => 'clipboard-check', 'definition' => 'Eigene Rapporte im Entwurf.'];
            if ($measurements !== null) $kpis[] = ['label' => 'Aufmaßentwürfe', 'value' => $measurements['ownDrafts'], 'money' => null, 'moneyLabel' => '', 'hint' => 'noch abzuschließen', 'url' => '/measurements?status=draft', 'icon' => 'ruler', 'definition' => 'Eigene Aufmaße im Entwurf.'];
        }
        return array_slice($kpis, 0, 6);
    }

    /**
     * Handlungsbedarf: je Art höchstens ein Eintrag (Gruppe). Ein einzelner Vorgang zeigt Nummer,
     * Bezeichnung, Kunde bzw. Lieferant und Datum und verlinkt direkt; mehrere verlinken auf die
     * gefilterte Liste. Reihenfolge: Stufe (kritisch, wichtig, Hinweis), dann fachliche Dringlichkeit.
     *
     * @param array<string,mixed> $actor
     * @return list<array{level:string,icon:string,title:string,detail:string,meta:string,url:string,action:string,rank:int}>
     */
    private function attention(array $actor, bool $commercial, ?array $offers, ?array $orders, ?array $purchases, ?array $materials, ?array $workReports, ?array $daily, ?array $measurements, ?array $week, DateTimeImmutable $now, ?array $billing = null): array
    {
        $items = [];
        $add = static function (int $rank, string $level, string $icon, string $title, string $detail, string $meta, string $url, string $action) use (&$items): void {
            $items[] = compact('rank', 'level', 'icon', 'title', 'detail', 'meta', 'url', 'action');
        };
        $kw = 'KW ' . $now->format('W');

        // Kritisch: überschrittene Liefertermine, zur Korrektur geöffnete Arbeitszeit.
        if ($purchases !== null && $purchases['overdue'] > 0) {
            $first = $purchases['overdueItems'][0];
            $days = self::daysSince((string) $first['expectedDeliveryDate'], $now);
            if ($purchases['overdue'] === 1) {
                $add(10, 'critical', 'truck', 'Lieferung überfällig', self::join([$first['orderNumber'], $first['title'] ?: null, $first['supplierName']]),
                    'Liefertermin ' . self::germanDate((string) $first['expectedDeliveryDate']) . ' · seit ' . self::count($days, 'Tag', 'Tagen') . ' überschritten',
                    '/purchase-orders/' . rawurlencode((string) $first['id']), 'Bestellung öffnen');
            } else {
                $suppliers = array_map(static fn (array $order): string => (string) $order['supplierName'], $purchases['overdueItems']);
                $add(10, 'critical', 'truck', self::count($purchases['overdue'], 'Lieferung', 'Lieferungen') . ' überfällig', self::names($suppliers, 3),
                    'Ältester Liefertermin ' . self::germanDate((string) $first['expectedDeliveryDate']) . ' · seit ' . self::count($days, 'Tag', 'Tagen'),
                    '/purchase-orders?status=ordered&delivery=open', 'Bestellungen prüfen');
            }
        }
        if ($week !== null && ($week['available'] ?? false) && $week['reopenedDates'] !== []) {
            $dates = $week['reopenedDates'];
            $add(20, 'critical', 'clock-3', 'Arbeitszeit zur Korrektur geöffnet',
                self::count(count($dates), 'Tag', 'Tage') . ' zurückgegeben · ' . $kw, self::weekdayList($dates),
                count($dates) === 1 ? '/time-tracking?view=day&date=' . $dates[0] : $week['weekUrl'], 'Korrigieren');
        }

        // Wichtig: Freigaben, Abrechnung, Bearbeitung; Prüfhinweise mit Sperrwirkung.
        foreach ($this->timeIssueItems($week, $kw) as $item) {
            $blocking = $item['level'] === 'error';
            $add($blocking ? 30 : 90, $blocking ? 'warning' : 'info', 'clock-3', $item['title'], $item['detail'], $item['meta'], $item['url'], 'Zur Zeiterfassung');
        }
        $pendingApprovals = $this->features($actor)['timeApprovals'] && ($this->timeApprovals?->remindsSubmissions() ?? true) ? $this->pendingTimeSubmissions() : 0;
        if ($pendingApprovals > 0) {
            $add(40, 'warning', 'user-check', self::count($pendingApprovals, 'Zeitraum wartet', 'Zeiträume warten') . ' auf Festschreibung',
                'Von Mitarbeitern eingereichte Arbeitszeiten', '', '/time-tracking?view=approvals', 'Festschreiben');
        }
        if ($billing !== null) {
            foreach ($this->billingAttention($billing) as $item) {
                $add(...$item);
            }
        } elseif ($orders !== null && $orders['completed'] > 0 && $this->can($actor, 'orders.write')) {
            $first = $orders['completedItems'][0];
            if ($orders['completed'] === 1) {
                $add(50, 'warning', 'badge-euro', 'Auftrag kaufmännisch abschließen', self::join([$first['orderNumber'], $first['title'], $first['customerName']]),
                    'Operativ abgeschlossen, kaufmännisch offen' . ($commercial && $first['contractNetTotal'] !== null ? ' · ' . self::money((string) $first['contractNetTotal']) . ' netto' : ''),
                    '/orders/' . rawurlencode((string) $first['id']), 'Auftrag öffnen');
            } else {
                $meta = $commercial && $orders['completedSum'] !== null ? self::money($orders['completedSum']) . ' netto vereinbart' : '';
                if ($orders['completedWithoutSum'] > 0) $meta = self::join([$meta, self::count($orders['completedWithoutSum'], 'Regieauftrag', 'Regieaufträge') . ' ohne Summe']);
                $add(50, 'warning', 'badge-euro', self::count($orders['completed'], 'Auftrag', 'Aufträge') . ' kaufmännisch abschließen',
                    self::names(array_map(static fn (array $order): string => (string) $order['customerName'], $orders['completedItems']), 3), $meta, '/orders?status=completed&billing=open', 'Aufträge öffnen');
            }
        }
        if ($workReports !== null && $workReports['submitted'] > 0 && $this->can($actor, 'workreports.process')) {
            $first = $workReports['submittedItems'][0];
            $unconfirmed = $workReports['unconfirmed'] > 0 ? ($workReports['submitted'] === 1 ? 'ohne Bestätigung des Kunden' : 'davon ' . $workReports['unconfirmed'] . ' ohne Bestätigung des Kunden') : '';
            if ($workReports['submitted'] === 1) {
                $add(60, 'warning', 'clipboard-check', 'Rapport wartet auf Bearbeitung', self::join([$first['reportNumber'], $first['customerName'], $first['orderNumber'] ?? null]),
                    self::join(['Leistungstag ' . self::germanDate((string) $first['workDate']), $unconfirmed]), '/work-reports/' . rawurlencode((string) $first['id']), 'Bearbeiten');
            } else {
                $add(60, 'warning', 'clipboard-check', self::count($workReports['submitted'], 'Rapport', 'Rapporte') . ' warten auf Bearbeitung',
                    self::names(array_map(static fn (array $report): string => (string) $report['customerName'], $workReports['submittedItems']), 3), $unconfirmed, '/work-reports?status=submitted', 'Bearbeiten');
            }
        }
        if ($daily !== null && $daily['submitted'] > 0 && $this->can($actor, 'orders.write')) {
            $first = $daily['submittedItems'][0];
            if ($daily['submitted'] === 1) {
                $add(70, 'warning', 'calendar-days', 'Tagesbericht wartet auf Festschreibung', self::join([$first['title'] ?: 'Tagesbericht', $first['customer_name'] ?? null]),
                    'Berichtstag ' . self::germanDate((string) $first['report_date']), '/daily-reports/' . rawurlencode((string) $first['id']), 'Prüfen');
            } else {
                $add(70, 'warning', 'calendar-days', self::count($daily['submitted'], 'Tagesbericht', 'Tagesberichte') . ' warten auf Festschreibung',
                    self::names(array_map(static fn (array $report): string => (string) ($report['customer_name'] ?? ''), $daily['submittedItems']), 3), '', '/daily-reports?status=submitted', 'Prüfen');
            }
        }
        if ($materials !== null && $materials['open'] > 0 && $this->can($actor, 'materials.manage')) {
            $first = $materials['items'][0];
            if ($materials['open'] === 1) {
                $add(80, 'warning', 'package', 'Materialanforderung offen', self::join([self::shorten((string) $first['description'], 60), $first['orderNumber'] ?? null]),
                    $first['neededBy'] ? 'Benötigt bis ' . self::germanDate((string) $first['neededBy']) : 'Bestellen oder als erledigt markieren', self::materialUrl($first), 'Anzeigen');
            } else {
                $needed = array_values(array_filter(array_map(static fn (array $request): string => (string) ($request['neededBy'] ?? ''), $materials['items'])));
                $add(80, 'warning', 'package', self::count($materials['open'], 'Materialanforderung', 'Materialanforderungen') . ' offen',
                    self::names(array_map(static fn (array $request): string => (string) ($request['customerName'] ?? ''), $materials['items']), 3),
                    $needed !== [] ? 'Frühester Bedarf ' . self::germanDate(min($needed)) : 'Bestellen oder als erledigt markieren', '/material-requests', 'Anzeigen');
            }
        }

        // Hinweise: eigene Entwürfe, Entscheidungen der Kunden, Bestellentwürfe.
        if ($daily !== null && $daily['ownOpen'] > 0) {
            $first = $daily['ownOpenItems'][0];
            $single = $daily['ownOpen'] === 1;
            $add(100, 'info', 'calendar-days', $single ? 'Eigener Tagesbericht noch offen' : self::count($daily['ownOpen'], 'eigener Tagesbericht', 'eigene Tagesberichte') . ' noch offen',
                $single ? self::join([$first['title'] ?: 'Tagesbericht', $first['customer_name'] ?? null]) : self::dateList(array_map(static fn (array $report): string => (string) $report['report_date'], $daily['ownOpenItems'])),
                $single ? 'Berichtstag ' . self::germanDate((string) $first['report_date']) : 'Entwurf oder zur Korrektur geöffnet',
                $single ? '/daily-reports/' . rawurlencode((string) $first['id']) : '/daily-reports?status=open', 'Fortsetzen');
        }
        if ($workReports !== null && $workReports['ownDrafts'] > 0) {
            $first = $workReports['ownDraftItems'][0];
            $single = $workReports['ownDrafts'] === 1;
            $add(110, 'info', 'clipboard-check', $single ? 'Eigener Rapportentwurf' : self::count($workReports['ownDrafts'], 'eigener Rapportentwurf', 'eigene Rapportentwürfe'),
                $single ? self::join([self::workReportTitle($first), $first['customerName']]) : self::names(array_map(static fn (array $report): string => (string) $report['customerName'], $workReports['ownDraftItems']), 3),
                'Vervollständigen und einreichen', $single ? '/work-reports/' . rawurlencode((string) $first['id']) : '/work-reports?status=draft', 'Fortsetzen');
        }
        if ($measurements !== null && $measurements['ownDrafts'] > 0) {
            $first = $measurements['ownDraftItems'][0];
            $single = $measurements['ownDrafts'] === 1;
            $add(120, 'info', 'ruler', $single ? 'Eigener Aufmaßentwurf' : self::count($measurements['ownDrafts'], 'eigener Aufmaßentwurf', 'eigene Aufmaßentwürfe'),
                $single ? self::join([$first['title'], $first['orderNumber'], $first['customerName']]) : self::names(array_map(static fn (array $measurement): string => (string) $measurement['customerName'], $measurements['ownDraftItems']), 3),
                'Mengen vervollständigen und abschließen', $single ? '/measurements/' . rawurlencode((string) $first['id']) : '/measurements?status=draft', 'Fortsetzen');
        }
        // FUNC-011 (Phase 5.9.1): Gültigkeit abgegebener Angebote in den bestehenden Nachfass-Hinweis einbeziehen –
        // abgelaufen oder in den nächsten 7 Tagen ablaufend. Kein automatischer Statuswechsel; ohne Gültigkeit kein Hinweis.
        $validity = null;
        if ($offers !== null && $offers['submitted'] > 0) {
            $today = $now->format('Y-m-d');
            $soon = $now->modify('+7 days')->format('Y-m-d');
            $expired = array_values(array_filter($offers['awaitingItems'], static fn (array $offer): bool => ($offer['validUntil'] ?? null) !== null && $offer['validUntil'] < $today));
            $expiring = array_values(array_filter($offers['awaitingItems'], static fn (array $offer): bool => ($offer['validUntil'] ?? null) !== null && $offer['validUntil'] >= $today && $offer['validUntil'] <= $soon));
            if ($expired !== [] || $expiring !== []) $validity = ['expired' => $expired, 'expiring' => $expiring];
        }
        if ($validity !== null) {
            $offerItems = [...$validity['expired'], ...$validity['expiring']];
            $first = $offerItems[0];
            $single = count($offerItems) === 1;
            $detail = self::join([$validity['expired'] !== [] ? self::count(count($validity['expired']), 'abgelaufen', 'abgelaufen') : '', $validity['expiring'] !== [] ? self::count(count($validity['expiring']), 'läuft', 'laufen') . ' in den nächsten 7 Tagen ab' : '']);
            $add(125, 'info', 'file-text', $single ? 'Angebot nachfassen' : self::count(count($offerItems), 'Angebot', 'Angebote') . ' nachfassen',
                $single ? self::join([$first['offerNumber'], $first['title'], $first['customerName']]) : self::names(array_map(static fn (array $offer): string => (string) $offer['customerName'], $offerItems), 3),
                $single ? ((string) $first['validUntil'] < $now->format('Y-m-d') ? 'Gültigkeit abgelaufen am ' : 'Gültig bis ') . self::germanDate((string) $first['validUntil']) : $detail,
                $single ? '/offers/' . rawurlencode((string) $first['id']) : '/offers?status=awaiting&type=offer', 'Nachfassen');
        } elseif ($offers !== null && $offers['submitted'] > 0) {
            $first = $offers['awaitingItems'][0];
            if ($offers['submitted'] === 1) {
                $since = ($first['handedOverOn'] ?? null) !== null ? 'Abgegeben am ' . self::germanDate((string) $first['handedOverOn']) . ' (vor ' . self::count(self::daysSince((string) $first['handedOverOn'], $now), 'Tag', 'Tagen') . ')' : '';
                $add(130, 'info', 'file-text', 'Angebot wartet auf Entscheidung', self::join([$first['offerNumber'], $first['title'], $first['customerName']]),
                    self::join([$since, $commercial && $first['netTotal'] !== null ? self::money((string) $first['netTotal']) . ' netto' : '']), '/offers/' . rawurlencode((string) $first['id']), 'Nachfassen');
            } else {
                $add(130, 'info', 'file-text', self::count($offers['submitted'], 'Angebot wartet', 'Angebote warten') . ' auf Entscheidung',
                    self::names(array_map(static fn (array $offer): string => (string) $offer['customerName'], $offers['awaitingItems']), 3),
                    self::join([$offers['oldestWaitingDays'] !== null ? 'Ältestes seit ' . self::count($offers['oldestWaitingDays'], 'Tag', 'Tagen') : '', $commercial && $offers['volume'] !== null ? self::money($offers['volume']) . ' netto' : '']),
                    '/offers?status=awaiting&type=offer', 'Nachfassen');
            }
        }
        if ($offers !== null && $offers['changeOrders'] > 0) {
            $first = $offers['changeOrderItems'][0];
            $single = $offers['changeOrders'] === 1;
            $add(140, 'info', 'file-plus', $single ? 'Nachtrag wartet auf Annahme' : self::count($offers['changeOrders'], 'Nachtrag wartet', 'Nachträge warten') . ' auf Annahme',
                $single ? self::join([$first['offerNumber'], $first['title'], $first['customerName']]) : self::names(array_map(static fn (array $offer): string => (string) $offer['customerName'], $offers['changeOrderItems']), 3),
                $single && ($first['orderNumber'] ?? null) ? 'Zu Auftrag ' . $first['orderNumber'] : '', $single ? '/offers/' . rawurlencode((string) $first['id']) : '/offers?status=awaiting&type=change_order', 'Anzeigen');
        }
        if ($purchases !== null && $purchases['drafts'] > 0 && $this->can($actor, 'purchases.write')) {
            $first = $purchases['draftItems'][0];
            $single = $purchases['drafts'] === 1;
            $add(150, 'info', 'shopping-cart', $single ? 'Bestellentwurf noch nicht ausgelöst' : self::count($purchases['drafts'], 'Bestellentwurf', 'Bestellentwürfe') . ' noch nicht ausgelöst',
                $single ? self::join([$first['title'] ?: null, $first['supplierName'], $first['jobNumber'] ?? null]) : self::names(array_map(static fn (array $order): string => (string) $order['supplierName'], $purchases['draftItems']), 3),
                'Prüfen und beim Lieferanten bestellen', $single ? '/purchase-orders/' . rawurlencode((string) $first['id']) : '/purchase-orders?status=draft', 'Anzeigen');
        }
        // SMALL-012 (Phase 5.9.1): aktive Mitarbeiter ohne Kostensatz – nur für Nutzer mit Kosteneinsicht. Zeiten bleiben
        // erfassbar; Lohnkosten werden bis zur Pflege als unvollständig ausgewiesen (nie als 0,00 €).
        if ($this->can($actor, 'costs.read')) {
            $missing = $this->pdo->query("SELECT display_name FROM employees WHERE active = 1 AND trim(hourly_cost_rate) = '' ORDER BY display_name COLLATE NOCASE")->fetchAll(PDO::FETCH_COLUMN);
            if ($missing !== []) {
                $add(160, 'info', 'users', count($missing) === 1 ? 'Kostensatz fehlt' : self::count(count($missing), 'Mitarbeiter', 'Mitarbeiter') . ' ohne Kostensatz',
                    self::names(array_map('strval', $missing), 3), 'Zeiten werden ohne Lohnkosten gespeichert, bis ein Satz hinterlegt ist', '/master-data/employees', 'Pflegen');
            }
        }
        $levels = ['critical' => 0, 'warning' => 1, 'info' => 2];
        usort($items, static fn (array $a, array $b): int => [$levels[$a['level']], $a['rank']] <=> [$levels[$b['level']], $b['rank']]);
        return $items;
    }

    /**
     * Kaufmännischer Handlungsbedarf (Phase 5.8.2): je Art eine Gruppe aus BillingOverviewService::dashboard().
     * Ein einzelner Auftrag bzw. Beleg verlinkt direkt auf die Bearbeitungsstelle, mehrere auf die gefilterte
     * Ansicht mit genau dieser Trefferzahl. Reihenfolge: klären vor abrechnen vor abschließen; Beträge nur einmal.
     * Ohne aktives Abrechnungsmodul ist das Feature aus (keine Hinweise).
     *
     * @param array<string,mixed> $billing
     * @return list<array{0:int,1:string,2:string,3:string,4:string,5:string,6:string,7:string}>
     */
    private function billingAttention(array $billing): array
    {
        $items = [];
        $order = static fn (array $row, string $tab = 'billing'): string => '/orders/' . rawurlencode((string) $row['id']) . '#' . $tab;
        $label = static fn (array $row): string => self::join([$row['number'], $row['title'], $row['customerName']]);
        $names = static fn (array $group): string => $group['first'] !== null ? 'u. a. ' . $group['first']['customerName'] : '';
        $group = function (int $rank, string $level, string $icon, array $group, string $one, string $many, string $meta, string $tab, string $action) use (&$items, $order, $label, $names): void {
            if ($group['orders'] === 0) {
                return;
            }
            $single = $group['orders'] === 1;
            $items[] = [$rank, $level, $icon, $single ? $one : sprintf($many, $group['orders']), $single ? $label($group['first']) : $names($group), $meta,
                $single ? $order($group['first'], $tab) : '/billings?' . $group['query'], $action];
        };
        $group(44, 'warning', 'ruler', $billing['undecided'], 'Mengen klären', 'Mengen klären in %d Aufträgen', 'Mehrmengen, Klärungen oder Konflikte ohne Entscheidung', 'services:lv:overrun_unclarified', 'Klären');
        $group(45, 'warning', 'circle-alert', $billing['clarify'], 'Abrechnungsstand klären', 'Abrechnungsstand klären in %d Aufträgen', 'Rechnungsdifferenz, Überabrechnung oder ungeprüfter Altbestand', 'billing', 'Prüfen');
        $group(46, 'warning', 'link', $billing['unassigned'], 'Leistungszuordnung offen', 'Leistungszuordnung offen in %d Aufträgen', 'Erfasste Rechnungsbeträge noch keiner Leistung zugeordnet', 'billing', 'Zuordnen');
        // Vorbereitete Abrechnungen und Entwürfe: Belege (wie /billings/documents), ein einzelner Beleg direkt.
        foreach ([[47, 'warning', 'preparedDocuments', 'preparedItems', 'prepared', 'Abrechnung vorbereitet – Rechnung erfassen', '%d Abrechnungen vorbereitet – Rechnung erfassen', 'Rechnung erfassen'],
            [92, 'info', 'draftDocuments', 'draftItems', 'draft', 'Abrechnungsentwurf offen', '%d Abrechnungsentwürfe offen', 'Fortsetzen']] as [$rank, $level, $countKey, $itemsKey, $status, $one, $many, $action]) {
            $count = (int) $billing[$countKey];
            if ($count === 0) {
                continue;
            }
            $first = $billing[$itemsKey][0];
            $meta = $status === 'prepared' ? self::money((string) $billing['prepared']['net']) . ' netto vorbereitet' : 'Entwürfe reservieren keine Leistungen';
            $items[] = [$rank, $level, 'file-text', $count === 1 ? $one : sprintf($many, $count),
                $count === 1 ? self::join([$first['number'] ?? null, $first['title'], $first['customerName']]) : self::names(array_map(static fn (array $row): string => (string) $row['customerName'], $billing[$itemsKey]), 3),
                $meta, $count === 1 ? '/billings/' . rawurlencode((string) $first['id']) : '/billings/documents?status=' . $status, $action];
        }
        if ($billing['moduleEnabled'] && $billing['billable']['orders'] > 0) {
            $group(50, 'warning', 'badge-euro', $billing['billable'], 'Leistungen abrechenbar', 'Leistungen in %d Aufträgen abrechenbar', self::money((string) $billing['billable']['net']) . ' netto aus Aufmaßen und Rapporten', 'billing', 'Abrechnen');
        }
        $group(94, 'info', 'clipboard-check', $billing['closable'], 'Auftrag kaufmännisch abschließbar', '%d Aufträge kaufmännisch abschließbar', 'Operativ abgeschlossen, keine offenen Abrechnungspunkte', 'billing', 'Abschließen');
        $group(96, 'info', 'badge-euro', $billing['openProgress'], 'Abschläge noch nicht verrechnet', 'Abschläge in %d Aufträgen nicht verrechnet', 'Auftrag abgeschlossen – mit der Schlussrechnung verrechnen', 'billing', 'Ansehen');
        return $items;
    }

    /**
     * Neue Installation ohne Geschäftsdaten: keine Angebote, Aufträge und Objekte (für einen einladenden Einstieg).
     *
     * @param array<string,bool> $features
     */
    private function isEmpty(array $features): bool
    {
        foreach (['offers' => 'offers', 'orders' => 'orders', 'objects' => 'objects'] as $feature => $table) {
            if ($features[$feature] && (int) $this->pdo->query("SELECT EXISTS (SELECT 1 FROM {$table})")->fetchColumn() === 1) {
                return false;
            }
        }
        return $features['offers'] || $features['orders'];
    }

    /**
     * Prüfhinweise der aktuellen Woche je Art zusammengefasst: „3 Tage ohne Arbeitszeiterfassung ·
     * KW 51“ mit den Wochentagen; ein einzelner Hinweis behält seinen Text und führt zum Tag.
     *
     * @return list<array{level:string,title:string,detail:string,meta:string,url:string}>
     */
    private function timeIssueItems(?array $week, string $kw): array
    {
        if ($week === null || !($week['available'] ?? false) || $week['issues'] === []) {
            return [];
        }
        $groups = [];
        foreach ($week['issues'] as $issue) {
            $groups[$issue['level'] . '|' . $issue['code']][] = $issue;
        }
        $items = [];
        foreach ($groups as $issues) {
            [$title, $phrase] = self::TIME_CODES[$issues[0]['code']] ?? ['Hinweis zur Zeiterfassung', 'betroffen'];
            $dates = array_values(array_unique(array_filter(array_column($issues, 'date'))));
            sort($dates);
            if (count($dates) <= 1) {
                $items[] = ['level' => $issues[0]['level'], 'title' => $title, 'detail' => $issues[0]['message'] . (count($issues) > 1 ? ' (' . count($issues) . ' Hinweise)' : ''), 'meta' => '',
                    'url' => $dates !== [] ? '/time-tracking?view=day&date=' . $dates[0] : $week['weekUrl']];
                continue;
            }
            $items[] = ['level' => $issues[0]['level'], 'title' => $title, 'detail' => self::count(count($dates), 'Tag', 'Tage') . ' ' . $phrase . ' · ' . $kw,
                'meta' => self::weekdayList($dates), 'url' => $week['weekUrl']];
        }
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
        if ($features['billing']) {
            // Abrechnungen und Rechnungen (ohne verworfene), wie /billings/documents nach letzter Änderung.
            foreach ($this->billing->page(['sort' => 'updated', 'per_page' => '10'], $actor)['items'] as $billing) {
                $items[] = ['type' => (string) $billing['kindLabel'], 'icon' => 'badge-euro', 'label' => (string) $billing['title'],
                    'detail' => self::join([$billing['number'] ?? null, $billing['statusLabel'], $billing['customerName'] ?? null]), 'updatedAt' => (string) $billing['updatedAt'],
                    'url' => '/billings/' . rawurlencode((string) $billing['id'])];
            }
        }
        if ($features['objects']) {
            foreach ($this->objects->objectPage(['sort' => 'updated', 'per_page' => '10'])['items'] as $object) {
                $items[] = ['type' => 'Objekt', 'icon' => 'building', 'label' => (string) $object['name'],
                    'detail' => self::join([$object['objectNumber'] ?? null, $object['siteCity'] ?? null]), 'updatedAt' => (string) $object['updatedAt'], 'url' => '/objects/' . rawurlencode((string) $object['id'])];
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
     * Alle Seiten einer Liste (Summen über alle Einträge), seitenweise zu 100 ohne Obergrenze.
     *
     * @param callable(array<string,string>):array<string,mixed> $page
     * @param array<string,string> $parameters
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    private function allPages(callable $page, array $parameters): array
    {
        // PERF-002: keine stille Obergrenze (früher 20 Seiten = 2.000 Einträge) – sonst wären Summen unvollständig.
        $items = [];
        $number = 1;
        do {
            $result = $page($parameters + ['per_page' => '100', 'page' => (string) $number]);
            array_push($items, ...$result['items']);
            $total = (int) $result['total'];
            $pages = max(1, (int) ($result['pageCount'] ?? 1));
        } while (++$number <= $pages && $result['items'] !== []);
        return ['items' => $items, 'total' => $total];
    }

    /** @return array<string,mixed> */
    private function row(string $type, string $number, string $title, string $partner, string $object, string $status, string $statusClass, ?string $date, string $dateLabel, ?string $amount, string $url, string $updatedAt): array
    {
        return compact('type', 'number', 'title', 'partner', 'object', 'status', 'statusClass', 'date', 'dateLabel', 'amount', 'url', 'updatedAt');
    }

    /** @param list<array<string,mixed>> $rows @return array<string,mixed>|null */
    private function group(string $key, string $label, string $icon, int $total, array $rows, string $url): ?array
    {
        return $total === 0 ? null : ['key' => $key, 'label' => $label, 'icon' => $icon, 'total' => $total,
            'rows' => array_slice($rows, 0, self::PREVIEW_ROWS), 'more' => max(0, $total - min(count($rows), self::PREVIEW_ROWS)), 'url' => $url, 'candidates' => $rows];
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

    /** Tag der gewählten Woche aus dem Parameter; ungültige Angaben zeigen die aktuelle Woche. */
    private static function weekDay(?string $value): ?DateTimeImmutable
    {
        if ($value === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }

    private static function rangeLabel(DateTimeImmutable $from, DateTimeImmutable $to): string
    {
        if ($from->format('Y-m') === $to->format('Y-m')) return $from->format('j.') . '–' . $to->format('j.n.Y');
        if ($from->format('Y') === $to->format('Y')) return $from->format('j.n.') . '–' . $to->format('j.n.Y');
        return $from->format('j.n.Y') . '–' . $to->format('j.n.Y');
    }

    private static function daysSince(string $date, DateTimeImmutable $now): int
    {
        try {
            $from = new DateTimeImmutable(substr($date, 0, 10));
        } catch (Throwable) {
            return 0;
        }
        $today = new DateTimeImmutable($now->format('Y-m-d'));
        return $from > $today ? 0 : (int) $from->diff($today)->days;
    }

    /** „Montag, Dienstag und Donnerstag“ @param list<string> $dates */
    private static function weekdayList(array $dates): string
    {
        return self::names(array_map(static fn (string $date): string => self::WEEKDAYS[(int) (new DateTimeImmutable($date))->format('N')], $dates), 7);
    }

    /** „14.12., 15.12. und 17.12.“ (höchstens drei, sonst „… und 2 weitere“) @param list<string> $dates */
    private static function dateList(array $dates): string
    {
        sort($dates);
        return self::names(array_map(static fn (string $date): string => substr(self::germanDate($date), 0, 6), $dates), 3);
    }

    /** Eindeutige Namen als Aufzählung; mehr als $limit: „A, B, C und 2 weitere“. @param list<mixed> $names */
    private static function names(array $names, int $limit): string
    {
        $names = array_values(array_unique(array_filter(array_map(static fn (mixed $name): string => trim((string) $name), $names), static fn (string $name): bool => $name !== '')));
        if ($names === []) return '';
        if (count($names) > $limit) {
            $rest = count($names) - $limit;
            return implode(', ', array_slice($names, 0, $limit)) . ' und ' . $rest . ' ' . ($rest === 1 ? 'weiterer' : 'weitere');
        }
        $last = array_pop($names);
        return $names === [] ? $last : implode(', ', $names) . ' und ' . $last;
    }

    /** Zentraler Geldformatierer der Übersicht (UI-008): rundet kaufmännisch auf Cent, „1.234,50 €“. */
    public static function money(?string $value): string
    {
        if ($value === null || trim($value) === '') return '';
        $value = (string) \Brick\Math\BigDecimal::of(trim($value))->toScale(2, \Brick\Math\RoundingMode::HalfUp);
        $negative = str_starts_with($value, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($value, '+-'), 2), 2, '');
        $whole = preg_replace('/(?<=\d)(?=(?:\d{3})+$)/', '.', $whole) ?? $whole;
        return ($negative ? '−' : '') . $whole . ',' . str_pad(substr($fraction, 0, 2), 2, '0') . ' €';
    }

    /** @param array<string,mixed> $report */
    private static function workReportTitle(array $report): string
    {
        return (string) (($report['orderTitle'] ?? '') ?: 'Rapport vom ' . self::germanDate((string) $report['workDate']));
    }

    /** @param array<string,mixed> $request */
    private static function materialUrl(array $request): string
    {
        return '/material-requests' . (($request['orderId'] ?? null) ? '?order=' . rawurlencode((string) $request['orderId']) : '');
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
