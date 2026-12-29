<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\DailyReportService;
use App\Application\MaterialRequestService;
use App\Application\MeasurementService;
use App\Application\MobileWorkspace;
use App\Application\ModuleService;
use App\Application\OfferPdfService;
use App\Application\OfferService;
use App\Application\OrderService;
use App\Application\OrderWorkRules;
use App\Application\PurchaseOrderPdfService;
use App\Application\PurchaseOrderService;
use App\Application\TimeTrackingService;
use App\Application\WorkReportService;
use App\Domain\Calculation\PriceCalculator;
use App\Domain\DailyReportValidationException;
use App\Domain\Document\DocumentValidationException;
use App\Domain\Offer\OfferCalculator;
use App\Domain\Offer\OfferValidationException;
use App\Domain\Offer\OfferValidator;
use App\Domain\Order\OrderOpenItemsException;
use App\Domain\Order\OrderValidationException;
use App\Http\AccessDeniedException;
use App\Http\Request;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\AttachmentStore;
use App\Infrastructure\Persistence\DailyReportRepository;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use App\Infrastructure\Persistence\EmployeeRepository;
use App\Infrastructure\Persistence\MaterialRequestRepository;
use App\Infrastructure\Persistence\MeasurementRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Infrastructure\Persistence\OfferJsonStore;
use App\Infrastructure\Persistence\OfferRepository;
use App\Infrastructure\Persistence\OrderRepository;
use App\Infrastructure\Persistence\ObjectLookupRepository;
use App\Infrastructure\Persistence\PurchaseOrderRepository;
use App\Infrastructure\Persistence\TimeTrackingRepository;
use App\Infrastructure\Persistence\WorkReportRepository;
use App\Security\AuthorizationPolicy;
use App\Support\Uuid;
use App\Tests\TestCase;
use PDO;
use PDOException;

/**
 * Einheitliche Auftragsstatus-Regeln (Systemaudit F-01/F-02): neue Leistungen nur bei offenen und
 * laufenden Aufträgen, Entwürfe/Korrekturen auch bei abgeschlossenen, kaufmännische Nachbearbeitung
 * immer; Statuswechsel mit Bestätigung offener Vorgänge, Rücknahme nur Administratoren mit Begründung.
 * Nur temporäre Datenbanken.
 */
final class OrderStatusRulesTest extends TestCase
{
    public function testCentralRuleTable(): void
    {
        $this->assertSame([true, true, false, false], array_map([OrderWorkRules::class, 'acceptsNewWork'], ['open', 'in_progress', 'completed', 'invoiced']));
        $row = static fn (string $status, ?string $closed = null): array => ['status' => $status, 'billing_closed_at' => $closed];
        $this->assertSame([true, true, true, false, false], array_map([OrderWorkRules::class, 'acceptsChanges'],
            [$row('open'), $row('in_progress'), $row('completed'), $row('completed', '2026-12-01T00:00:00Z'), $row('invoiced')]), 'Änderungen bis zum kaufmännischen Abschluss.');
        $this->assertSame([false, true, false], array_map([OrderWorkRules::class, 'canCloseBilling'], [$row('in_progress'), $row('completed'), $row('completed', 'x')]), 'Abschluss nur operativ abgeschlossen und offen.');
        $this->assertSame(true, OrderWorkRules::acceptsChanges(['status' => 'completed', 'billingClosedAt' => null]), 'Auch API-Daten (camelCase).');
        $this->assertThrows(\LogicException::class, fn () => OrderWorkRules::isBillingClosed(['status' => 'completed']), 'Fehlender Abschlussstand ist ein Programmierfehler, keine stille Freigabe.');
        $this->assertSame(OrderWorkRules::NEW_WORK_STATUSES, WorkReportService::ASSIGNABLE_ORDER_STATUSES, 'Rapporte nutzen die zentrale Regel.');
        $this->assertSame(['open' => 'in_progress', 'in_progress' => 'completed'], OrderWorkRules::FORWARD, '„Abgerechnet“ wird nicht mehr gesetzt.');
        $this->assertSame(['completed' => 'in_progress'], OrderWorkRules::REVERT, 'Rücknahme genau einen Schritt.');
        $this->assertTrue(!isset(OrderWorkRules::STATUS_LABELS['invoiced']) && isset(OrderWorkRules::HISTORICAL_STATUS_LABELS['invoiced']), 'Historische Bezeichnung bleibt erhalten.');
        $this->assertTrue(!isset(OrderWorkRules::REVERT['in_progress']), 'Keine Rücknahme auf „Offen“.');
    }

    public function testNoNewWorkOnCompletedOrBillingClosedOrdersInAllModules(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['orders' => $orders, 'order' => $order, 'office' => $office, 'max' => $max, 'pdo' => $pdo] = $env;
            $orders->changeStatus($order, 'in_progress', 'completed', false, $office);
            foreach (['completed', 'closed'] as $status) {
                if ($status === 'closed') {
                    $orders->closeBilling($order, 'complete', '', false, $office);
                }
                $this->assertThrows(DocumentValidationException::class, fn () => $env['times']->createEntry(['date' => '2026-11-18', 'start' => '08:00', 'end' => '09:00', 'orderId' => $order], $max), 'Zeitbuchung ' . $status);
                $this->assertThrows(DailyReportValidationException::class, fn () => $env['daily']->create(['orderId' => $order, 'reportDate' => '2026-11-18', 'activities' => 'Montage', 'entries' => []], $max), 'Tagesbericht ' . $status);
                $this->assertThrows(OrderValidationException::class, fn () => $env['work']->create(['orderId' => $order, 'workDate' => '2026-11-18'], $max), 'Rapport ' . $status);
                $this->assertThrows(OrderValidationException::class, fn () => $env['measurements']->create(['orderId' => $order], $office), 'Aufmaß ' . $status);
                $this->assertThrows(DailyReportValidationException::class, fn () => $env['materials']->create(['orderId' => $order, 'description' => 'Kabel'], $office), 'Material ' . $status);
                $detail = $env['workspace']->order($order, $office);
                $this->assertSame([false, []], [$detail['order']['acceptsNewWork'], $detail['actions']], 'Mobil ohne Erfassungseinstiege: ' . $status);
                $this->assertSame(false, $orders->detail($order)['acceptsNewWork']);
                $this->assertTrue(!in_array($order, array_column($env['times']->referenceData($max)['orders'], 'id'), true), 'Nicht in der Auswahl der Zeiterfassung.');
                $this->assertTrue(!in_array($order, array_column($env['daily']->referenceData($office)['costTargets'], 'id'), true), 'Nicht in der Auswahl der Tagesberichte.');
            }
            // Fehlermeldung nennt den Grund.
            try {
                $env['daily']->create(['orderId' => $order, 'reportDate' => '2026-11-18', 'activities' => 'Montage', 'entries' => []], $office);
            } catch (DailyReportValidationException $exception) {
                $this->assertTrue(str_contains($exception->getMessage(), 'nimmt keine neuen Leistungen auf'));
            }

            // Kaufmännische Nachbearbeitung bleibt zulässig (Bestellung/Beleg zu kaufmännisch abgeschlossenem Auftrag).
            self::insertSupplier($pdo, ['id' => 's1', 'supplier_number' => 'L-1', 'name' => 'Großhandel']);
            $purchase = $env['purchases']->createInternal(['supplierId' => 's1', 'orderId' => $order], $env['admin']);
            $this->assertSame($order, $purchase['orderId'] ?? $purchase['order']['id'] ?? null, 'Bestellung zu kaufmännisch abgeschlossenem Auftrag möglich.');
        });
    }

    public function testExistingDraftsAndCorrectionsFollowTheChangeRule(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['orders' => $orders, 'order' => $order, 'office' => $office, 'max' => $max, 'admin' => $admin] = $env;
            // Entwurf vor dem Abschluss angelegt: bleibt bearbeit- und einreichbar, solange kaufmännisch offen.
            $draft = $env['daily']->create(['orderId' => $order, 'reportDate' => '2026-11-18', 'activities' => 'Montage', 'entries' => []], $max);
            $second = $env['daily']->create(['orderId' => $order, 'reportDate' => '2026-11-19', 'activities' => 'Montage', 'entries' => []], $max);
            $orders->changeStatus($order, 'in_progress', 'completed', true, $office);
            $draft = $env['daily']->update($draft['id'], ['version' => $draft['version'], 'reportDate' => '2026-11-18', 'activities' => 'Montage ergänzt', 'entries' => []], $max);
            $this->assertSame('submitted', $env['daily']->submit($draft['id'], ['version' => $draft['version']], $max)['status'], 'Bestehender Entwurf eines abgeschlossenen Auftrags.');
            $orders->closeBilling($order, 'complete', 'Restentwurf wird verworfen', true, $office);
            $this->assertThrows(DailyReportValidationException::class, fn () => $env['daily']->submit($second['id'], ['version' => $second['version']], $max), 'Nie bei kaufmännisch abgeschlossenen Aufträgen.');
            // Datenbanksperre greift auch ohne Dienstprüfung.
            $this->assertThrows(PDOException::class, fn () => $env['pdo']->exec("UPDATE daily_reports SET status = 'submitted' WHERE id = " . $env['pdo']->quote($second['id'])));
            // Wiedereröffnung öffnet den Weg wieder; Bestehendes bleibt unverändert.
            $orders->reopenBilling($order, 'complete', 'Rechnung storniert', $admin);
            $this->assertSame('submitted', $env['daily']->submit($second['id'], ['version' => $second['version']], $max)['status']);
            $this->assertSame('submitted', $env['daily']->detail($draft['id'], $office)['status']);
        });
    }

    public function testStatusChangesWithOpenItemsNeedConfirmationAndRevertsNeedAdminAndReason(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['orders' => $orders, 'order' => $order, 'office' => $office, 'max' => $max, 'admin' => $admin, 'pdo' => $pdo] = $env;
            $this->assertThrows(OrderValidationException::class, fn () => $orders->changeStatus($order, 'in_progress', 'invoiced', true, $office), 'Kein Status „Abgerechnet“ mehr.');
            $env['daily']->create(['orderId' => $order, 'reportDate' => '2026-11-18', 'activities' => 'Montage', 'entries' => []], $max);
            $env['materials']->create(['orderId' => $order, 'description' => 'Kabel'], $office);
            try {
                $orders->changeStatus($order, 'in_progress', 'completed', false, $office);
                $this->assertTrue(false, 'Offene Vorgänge müssen bestätigt werden.');
            } catch (OrderOpenItemsException $exception) {
                $this->assertSame(['daily_reports', 'material_requests'], array_column($exception->items, 'key'));
            }
            $this->assertSame('in_progress', $orders->detail($order)['status'], 'Ohne Bestätigung kein Wechsel.');
            $completed = $orders->changeStatus($order, 'in_progress', 'completed', true, $office);
            $this->assertSame('completed', $completed['status']);
            $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM daily_reports WHERE status = 'draft'")->fetchColumn(), 'Vorgänge werden nicht automatisch abgeschlossen.');
            $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM material_requests WHERE status = 'open'")->fetchColumn());
            $entry = $completed['history'][0];
            $this->assertSame(['advance', $office['id'], 2], [$entry['change_kind'], $entry['changed_by_user_id'], count(json_decode($entry['open_items_json'], true))]);

            // Rücknahme: nur Administratoren, mit Begründung, genau ein Schritt.
            $this->assertThrows(AccessDeniedException::class, fn () => $orders->revertStatus($order, 'completed', 'Versehen', $office));
            $this->assertThrows(OrderValidationException::class, fn () => $orders->revertStatus($order, 'completed', '  ', $admin));
            $this->assertThrows(OrderValidationException::class, fn () => $orders->revertStatus($order, 'invoiced', 'Falscher Ausgangsstatus', $admin), 'Erwarteter Status passt nicht.');
            $reverted = $orders->revertStatus($order, 'completed', 'Abschluss versehentlich', $admin);
            $this->assertSame(['in_progress', 'revert', 'Abschluss versehentlich', $admin['id']], [$reverted['status'], $reverted['history'][0]['change_kind'],
                $reverted['history'][0]['reason'], $reverted['history'][0]['changed_by_user_id']]);
            $this->assertThrows(OrderValidationException::class, fn () => $orders->revertStatus($order, 'in_progress', 'Zurück auf offen', $admin), 'Nicht auf „Offen“.');
            $this->assertSame(true, $reverted['acceptsNewWork'], 'Nach Rücknahme wieder Leistungen möglich.');
            $env['times']->createEntry(['date' => '2026-11-20', 'start' => '08:00', 'end' => '09:00', 'orderId' => $order], $max);
            // Die Datenbank verlangt für Rücknahmen Begründung und Benutzer.
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("INSERT INTO order_status_history (id, order_id, previous_status, new_status, changed_at, change_kind) VALUES ('h1', " . $pdo->quote($order) . ", 'completed', 'in_progress', 'x', 'revert')"));
            // API: Rücknahme-Route unter dem Auftragsschreibrecht; Administratorprüfung im Dienst.
            $this->assertSame(['orders.write'], AuthorizationPolicy::required(new Request('POST', '/api/orders/x/status/revert', [], [], [], '')));
            $this->assertSame(['orders.write'], AuthorizationPolicy::required(new Request('PATCH', '/api/orders/x/status', [], [], [], '')));
        });
    }

    public function testBillingClosureLifecycleRightsHistoryAndConcurrency(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['orders' => $orders, 'order' => $order, 'office' => $office, 'max' => $max, 'admin' => $admin, 'pdo' => $pdo] = $env;
            $this->assertThrows(OrderValidationException::class, fn () => $orders->closeBilling($order, 'complete', '', true, $office), 'Nur operativ abgeschlossene Aufträge.');
            $draft = $env['daily']->create(['orderId' => $order, 'reportDate' => '2026-11-18', 'activities' => 'Montage', 'entries' => []], $max);
            $orders->changeStatus($order, 'in_progress', 'completed', true, $office);
            $this->assertSame([true, null], [$orders->detail($order)['canCloseBilling'], $orders->detail($order)['billingClosure']]);

            // Rechte: Büro und Administration schließen ab, Monteure nicht; Wiederöffnen nur Administratoren.
            $this->assertThrows(AccessDeniedException::class, fn () => $orders->closeBilling($order, 'complete', '', true, $max));
            $this->assertTrue(\App\Security\RolePermissions::allows('office', 'billing.close') && \App\Security\RolePermissions::allows('admin', 'billing.close') && !\App\Security\RolePermissions::allows('technician', 'billing.close'));
            $this->assertSame(['orders.read', 'billing.close'], AuthorizationPolicy::required(new Request('POST', '/api/orders/x/billing/close', [], [], [], '')));
            $this->assertSame(['orders.read', 'billing.close'], AuthorizationPolicy::required(new Request('POST', '/api/orders/x/billing/reopen', [], [], [], '')));

            // Ungültige Kombinationen.
            $this->assertThrows(OrderValidationException::class, fn () => $orders->closeBilling($order, 'legacy', 'x', true, $office), 'Altbestand entsteht nur durch Migration.');
            $this->assertThrows(OrderValidationException::class, fn () => $orders->closeBilling($order, 'invoiced', 'x', true, $office));
            // Offene Vorgänge: Anzeige, Bestätigung und Begründung; nichts wird automatisch erledigt.
            try {
                $orders->closeBilling($order, 'complete', '', false, $office);
                $this->assertTrue(false, 'Offene Vorgänge müssen bestätigt werden.');
            } catch (OrderOpenItemsException $exception) {
                $this->assertSame(['daily_reports'], array_column($exception->items, 'key'));
            }
            $this->assertThrows(OrderValidationException::class, fn () => $orders->closeBilling($order, 'complete', ' ', true, $office), 'Begründung bei offenen Vorgängen.');
            $closed = $orders->closeBilling($order, 'no_billing', 'Kulanz, Entwurf entfällt', true, $office);
            $this->assertSame(['completed', 'no_billing', 'Keine Abrechnung erforderlich', 'Kulanz, Entwurf entfällt'],
                [$closed['status'], $closed['billingClosure']['kind'], $closed['billingClosure']['label'], $closed['billingClosure']['reason']]);
            $this->assertSame([false, false, false], [$closed['acceptsChanges'], $closed['acceptsNewWork'], $closed['canCloseBilling']]);
            $this->assertSame('draft', $env['daily']->detail($draft['id'], $office)['status'], 'Offene Vorgänge bleiben unverändert.');
            $entry = $closed['billingHistory'][0];
            $this->assertSame(['close', 'no_billing', $office['id'], 0, 1], [$entry['action'], $entry['closure_kind'], $entry['changed_by_user_id'], (int) $entry['changed_at_estimated'], count(json_decode($entry['open_items_json'], true))]);
            $this->assertThrows(OrderValidationException::class, fn () => $orders->closeBilling($order, 'complete', 'x', true, $office), 'Kein doppelter Abschluss.');

            // Operative Rücknahme erst nach Wiedereröffnung; kein Status „Abgerechnet“.
            $this->assertThrows(OrderValidationException::class, fn () => $orders->revertStatus($order, 'completed', 'Versehen', $admin));
            $this->assertThrows(OrderValidationException::class, fn () => $orders->changeStatus($order, 'completed', 'invoiced', true, $office));
            $this->assertThrows(AccessDeniedException::class, fn () => $orders->reopenBilling($order, 'no_billing', 'Versehen', $office));
            $this->assertThrows(OrderValidationException::class, fn () => $orders->reopenBilling($order, 'no_billing', ' ', $admin), 'Begründung Pflicht.');
            $this->assertThrows(OrderValidationException::class, fn () => $orders->reopenBilling($order, 'complete', 'Versehen', $admin), 'Konkurrenzschutz: erwartete Abschlussart.');
            $reopened = $orders->reopenBilling($order, 'no_billing', 'Doch abrechnen', $admin);
            $this->assertSame([null, true, true, 'completed'], [$reopened['billingClosure'], $reopened['acceptsChanges'], $reopened['canCloseBilling'], $reopened['status']]);
            $this->assertSame(['reopen', 'close'], array_column($reopened['billingHistory'], 'action'), 'Verlauf vollständig, neueste zuerst.');
            $this->assertThrows(OrderValidationException::class, fn () => $orders->reopenBilling($order, 'no_billing', 'Nochmal', $admin), 'Zweite Wiedereröffnung scheitert.');
            $this->assertSame('in_progress', $orders->revertStatus($order, 'completed', 'Nacharbeit', $admin)['status']);
            $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM order_status_history WHERE new_status = 'invoiced'")->fetchColumn(), 'Kein Verlaufseintrag „Abgerechnet“.');

            // Verlauf ist unveränderlich.
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE order_billing_history SET reason = 'x'"));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec('DELETE FROM order_billing_history'));
        });
    }

    public function testListFiltersDashboardAndTechnicianSeeNoCommercialState(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['orders' => $orders, 'order' => $order, 'office' => $office, 'max' => $max] = $env;
            $orders->changeStatus($order, 'in_progress', 'completed', true, $office);
            $this->assertSame([1, 0], [$orders->page(['billing' => 'open'], $office)['total'], $orders->page(['billing' => 'closed'], $office)['total']]);
            $orders->closeBilling($order, 'complete', '', true, $office);
            $this->assertSame([0, 1, 1], [$orders->page(['billing' => 'open'], $office)['total'], $orders->page(['billing' => 'closed'], $office)['total'],
                $orders->page(['status' => 'invoiced'], $office)['total']], 'Alte Links „status=invoiced“ zeigen abgeschlossene Aufträge.');
            $this->assertSame(1, $orders->page(['status' => 'completed'], $office)['total'], 'Operativer Status bleibt „Abgeschlossen“.');
            $this->assertSame('Vollständig abgerechnet', $orders->page(['billing' => 'closed'], $office)['items'][0]['billingClosure']['label']);
            // Monteure: der Abrechnungsfilter wird ignoriert, Abschlussdaten werden gefiltert.
            $technicianPage = $orders->page(['billing' => 'open', 'status' => 'completed'], $max);
            $this->assertSame($orders->page(['status' => 'completed'], $max)['total'], $technicianPage['total'], 'Kein Rückschluss über den Filter.');
            $filtered = \App\Security\ConfidentialDataFilter::salesValues(['order' => $orders->detail($order)]);
            $this->assertSame([null, null, null], [$filtered['order']['billingClosure'] ?? null, $filtered['order']['billingHistory'] ?? null, $filtered['order']['canCloseBilling'] ?? null]);
            $this->assertSame(false, $filtered['order']['acceptsChanges'], 'Sperrwirkung bleibt sichtbar.');
            // Mobil: keine Erfassungseinstiege.
            $this->assertSame([], $env['workspace']->order($order, $office)['actions']);
        });
    }

    public function testClosedOrderLocksEvaluationCorrectionsMeasurementsAndChangeOrdersButNotProcurement(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['orders' => $orders, 'order' => $order, 'office' => $office, 'max' => $max, 'admin' => $admin, 'pdo' => $pdo, 'work' => $work] = $env;
            $report = $this->submittedReport($env);
            $orders->changeStatus($order, 'in_progress', 'completed', true, $office);
            $item = [['type' => 'other', 'description' => 'Pauschale', 'quantity' => '1', 'unit' => 'psch', 'unitPrice' => '10']];
            $billed = $work->saveBilling($report['id'], ['version' => $report['version'], 'items' => $item], $office);
            $orders->closeBilling($order, 'complete', 'Rapport wird separat geklärt', true, $office);

            $this->assertThrows(OrderValidationException::class, fn () => $work->saveBilling($report['id'], ['version' => $billed['version'], 'items' => $item], $office), 'Keine Bewertung nach Abschluss.');
            $this->assertThrows(OrderValidationException::class, fn () => $work->process($report['id'], ['version' => $billed['version']], $office));
            $this->assertThrows(OrderValidationException::class, fn () => $work->create(['correctionOf' => $report['id']], $max), 'Keine Korrektur nach Abschluss.');
            $this->assertThrows(OrderValidationException::class, fn () => $orders->createChangeOrder($order, 'Zusatz'), 'Keine Nachträge nach Abschluss.');
            $this->assertThrows(OrderValidationException::class, fn () => $env['measurements']->create(['orderId' => $order], $office));
            $this->assertThrows(DocumentValidationException::class, fn () => $env['times']->createEntry(['date' => '2026-11-18', 'start' => '08:00', 'end' => '09:00', 'orderId' => $order], $max));
            // Datenbank-Trigger: auch direkte Schreibzugriffe sind gesperrt.
            $id = $pdo->quote($report['id']);
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE work_reports SET status = 'processed', net_total = '10.00' WHERE id = $id"));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("DELETE FROM work_report_billing_items WHERE work_report_id = $id"));
            $this->assertSame('submitted', $work->detail($report['id'], $office)['status'], 'Bestehendes bleibt unverändert.');
            // Einkauf und Stammdaten bleiben möglich.
            self::insertSupplier($pdo, ['id' => 's1', 'supplier_number' => 'L-1', 'name' => 'Großhandel']);
            $env['purchases']->createInternal(['supplierId' => 's1', 'orderId' => $order], $admin);
            $orders->updateDetails($order, ['title' => 'Montage neu', 'description' => 'Stammdaten bleiben pflegbar', 'expectedUpdatedAt' => $orders->detail($order)['updatedAt']], $office);
            $this->assertSame('Montage neu', $orders->detail($order)['title'], 'Erlaubte Stammdatenänderung.');

            $orders->reopenBilling($order, 'complete', 'Bewertung nachholen', $admin);
            $this->assertSame('processed', $work->process($report['id'], ['version' => $billed['version']], $office)['status'], 'Nach Wiederöffnen wieder bewertbar.');
        });
    }

    public function testEvaluatedRapportIsOnlyReplacedAfterExplicitConfirmation(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['office' => $office, 'max' => $max, 'pdo' => $pdo, 'work' => $work] = $env;
            $item = [['type' => 'other', 'description' => 'Pauschale', 'quantity' => '1', 'unit' => 'psch', 'unitPrice' => '10']];
            $evaluate = function (array $report) use ($work, $office, $item): array {
                $billed = $work->saveBilling($report['id'], ['version' => $report['version'], 'items' => $item], $office);
                return $work->process($report['id'], ['version' => $billed['version']], $office);
            };
            // Fall 1: Korrektur eines bereits bewerteten Rapports.
            $processed = $evaluate($this->submittedReport($env));
            $this->assertThrows(OrderValidationException::class, fn () => $work->create(['correctionOf' => $processed['id']], $max), 'Ohne Bestätigung keine Korrektur.');
            $correction = $work->create(['correctionOf' => $processed['id'], 'confirmEvaluated' => true], $max);
            $this->assertSame(true, $correction['correctionOfEvaluated'], 'Bewerteter Vorgänger ist gekennzeichnet.');
            $this->assertTrue($correction['evaluatedReplacementConfirmedAt'] !== null, 'Bestätigung gespeichert.');
            $submitted = $work->submit($correction['id'], ['version' => $correction['version']], $max);
            $this->assertSame([], $work->detail($submitted['id'], $office)['billing'], 'Bewertung wird nicht übertragen.');
            $original = $work->detail($processed['id'], $office);
            $this->assertSame(['processed', '10.00'], [$original['status'], $original['netTotal']], 'Original bleibt mit Bewertung erhalten.');
            $this->assertThrows(OrderValidationException::class, fn () => $work->reopen($processed['id'], ['version' => $original['version']], $office), 'Ersetzte Fassung nicht mehr bewertbar.');

            // Fall 2: Original wird erst nach Anlage der Korrektur bewertet – Bestätigung beim Einreichen.
            $second = $this->submittedReport($env);
            $draft = $work->create(['correctionOf' => $second['id']], $max);
            $this->assertSame(false, $draft['correctionOfEvaluated']);
            $evaluate($second);
            $this->assertSame(true, $work->detail($draft['id'], $max)['correctionOfEvaluated']);
            $this->assertThrows(OrderValidationException::class, fn () => $work->submit($draft['id'], ['version' => $draft['version']], $max), 'Ohne Bestätigung kein unbemerkter Ersatz.');
            $this->assertSame(null, $work->detail($second['id'], $office)['supersededById'] ?? null, 'Original unverändert gültig.');
            $work->submit($draft['id'], ['version' => $draft['version'], 'confirmEvaluated' => true], $max);
            $this->assertSame($draft['id'], $pdo->query('SELECT superseded_by_id FROM work_reports WHERE id = ' . $pdo->quote($second['id']))->fetchColumn());

            // Datenbank: Ersetzen ohne Bestätigung ist auch direkt gesperrt.
            $third = $evaluate($this->submittedReport($env));
            $fourth = $this->submittedReport($env);
            $this->assertThrows(PDOException::class, fn () => $pdo->exec('UPDATE work_reports SET superseded_by_id = ' . $pdo->quote($fourth['id']) . ' WHERE id = ' . $pdo->quote($third['id'])));
        });
    }

    public function testChangeOrderDraftsOfClosedOrdersAreFullyWriteProtected(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['orders' => $orders, 'order' => $order, 'office' => $office, 'admin' => $admin, 'pdo' => $pdo, 'offerService' => $offers] = $env;
            $draftId = $orders->createChangeOrder($order, 'Zusatzleistung')['id'];
            $orders->changeStatus($order, 'in_progress', 'completed', true, $office);
            $loaded = $offers->loadDraft($draftId);
            $orders->closeBilling($order, 'complete', 'Nachtrag entfällt', true, $office);

            $offer = $loaded['offer'];
            $offer['title'] = 'Geändert';
            $this->assertThrows(OfferValidationException::class, fn () => $offers->saveDraft($draftId, $offer, (string) $loaded['etag']), 'Entwurfsinhalt (Dateispeicher) gesperrt.');
            $this->assertSame('Zusatzleistung', $offers->loadDraft($draftId)['offer']['title'], 'Datei unverändert.');
            $this->assertThrows(OfferValidationException::class, fn () => $offers->setPartnerDetails($draftId, null, ''));
            $this->assertThrows(OfferValidationException::class, fn () => $offers->deleteDraft($draftId));
            $this->assertThrows(OfferValidationException::class, fn () => $offers->submitOffer($draftId, (string) $loaded['etag'], null, '2026-12-01', true));
            // Datenbank: auch direkte Änderungen und Löschungen scheitern.
            $id = $pdo->quote($draftId);
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE offers SET draft_etag = 'x' WHERE id = $id"));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE offers SET status = 'rejected' WHERE id = $id"));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("DELETE FROM offers WHERE id = $id"));

            // Nach Wiederöffnen wieder bearbeitbar.
            $orders->reopenBilling($order, 'complete', 'Nachtrag doch beauftragt', $admin);
            $this->assertTrue($offers->saveDraft($draftId, $offer, (string) $loaded['etag']) !== '', 'Nach Wiederöffnen speicherbar.');
        });
    }

    public function testTechniciansCannotInferCommercialStateThroughSortingOrFilters(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['orders' => $orders, 'office' => $office, 'max' => $max] = $env;
            $this->assertSame('updated', $orders->page(['sort' => 'total'], $max)['sort'], 'Keine Sortierung nach Auftragssumme ohne Preisrecht.');
            $this->assertSame('total', $orders->page(['sort' => 'total'], $office)['sort']);
            $this->assertSame('status', $orders->page(['sort' => 'status'], $max)['sort'], 'Statussortierung bleibt, aber nur operativ.');
        });
    }

    /** Eingereichter Rapport mit einer Arbeitszeile zum Testauftrag. @param array<string,mixed> $env @return array<string,mixed> */
    private function submittedReport(array $env): array
    {
        $employee = (string) $env['pdo']->query('SELECT id FROM employees WHERE user_id = ' . $env['pdo']->quote($env['max']['id']))->fetchColumn();
        $draft = $env['work']->create(['orderId' => $env['order'], 'workDate' => '2026-11-12'], $env['max']);
        $saved = $env['work']->update($draft['id'], ['version' => $draft['version'], 'workDate' => $draft['workDate'], 'workDateTo' => '', 'contactPerson' => '',
            'description' => 'Regiearbeiten', 'notes' => '', 'labor' => [['employeeId' => $employee, 'hours' => '2']], 'materials' => []], $env['max']);
        return $env['work']->submit($saved['id'], ['version' => $saved['version']], $env['max']);
    }

    private function withEnvironment(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-order-status-' . bin2hex(random_bytes(6));
        mkdir($tmp . '/documents', 0770, true);
        try {
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            self::useReleasedOrderVisibility($pdo);
            $customer = Uuid::v4();
            self::insertCustomer($pdo, ['id' => $customer, 'customer_number' => 'K1', 'customer_type' => 'company', 'company_name' => 'Kunde']);
            $offers = new OfferRepository($pdo);
            $validator = new OfferValidator();
            $calculator = new OfferCalculator(new PriceCalculator());
            $numbers = new NumberRangeRepository($pdo);
            $offerService = new OfferService($pdo, new ObjectLookupRepository($pdo), $offers, new OfferJsonStore($tmp . '/offers', $validator), $calculator, $numbers,
                new OfferPdfService($pdo, new DocumentSettingsRepository($pdo), $validator, $calculator));
            $orders = new OrderService($pdo, new OrderRepository($pdo), $offers, $offerService, $numbers);
            $order = (string) $orders->createRegie(['customerId' => $customer, 'title' => 'Montage', 'orderDate' => '2026-11-01'])['id'];
            $orders->changeStatus($order, 'open', 'in_progress');

            $max = $this->user($pdo, 'technician');
            $office = $this->user($pdo, 'office');
            $admin = $this->user($pdo, 'admin');
            $pdo->prepare("INSERT INTO employees (id, user_id, display_name, hourly_cost_rate, active, created_at, updated_at) VALUES (:id, :user, 'Max', '42.0000', 1, '2026-11-01T08:00:00Z', '2026-11-01T08:00:00Z')")
                ->execute(['id' => Uuid::v4(), 'user' => $max['id']]);

            $store = new AttachmentStore($tmp . '/documents');
            $modules = new ModuleService($pdo);
            $daily = new DailyReportService($pdo, new DailyReportRepository($pdo), new EmployeeRepository($pdo), new OrderRepository($pdo), $store, new DocumentSettingsRepository($pdo));
            $work = new WorkReportService($pdo, new WorkReportRepository($pdo), new OrderRepository($pdo), $numbers, new PriceCalculator(), $store, $orders);
            $measurements = new MeasurementService($pdo, new MeasurementRepository($pdo), new OrderRepository($pdo), $numbers);
            $times = new TimeTrackingService(new TimeTrackingRepository($pdo), $store);
            $test([
                'pdo' => $pdo, 'orders' => $orders, 'order' => $order, 'offerService' => $offerService, 'max' => $max, 'office' => $office, 'admin' => $admin,
                'daily' => $daily, 'work' => $work, 'measurements' => $measurements, 'times' => $times,
                'materials' => new MaterialRequestService(new MaterialRequestRepository($pdo), new OrderRepository($pdo), new DailyReportRepository($pdo), $modules),
                'purchases' => new PurchaseOrderService($pdo, new PurchaseOrderRepository($pdo), $numbers, $store, new PurchaseOrderPdfService(new DocumentSettingsRepository($pdo))),
                'workspace' => new MobileWorkspace($modules, $orders, $measurements, $daily, $work, null, null, $times),
            ]);
        } finally {
            $pdo = null;
            $this->remove($tmp);
        }
    }

    /** @return array{id:string,role:string} */
    private function user(PDO $pdo, string $role): array
    {
        $id = Uuid::v4();
        $pdo->prepare("INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES(:id,:username,'hash',:name,:role,1,'2026-11-01T08:00:00Z','2026-11-01T08:00:00Z')")
            ->execute(['id' => $id, 'username' => $role . '-' . substr($id, 0, 8), 'name' => ucfirst($role), 'role' => $role]);
        return ['id' => $id, 'role' => $role];
    }

    private function remove(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
