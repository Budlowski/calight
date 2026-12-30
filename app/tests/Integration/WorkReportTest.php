<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\OfferPdfService;
use App\Application\OfferService;
use App\Application\OrderService;
use App\Application\WorkReportService;
use App\Domain\Calculation\PriceCalculator;
use App\Domain\Offer\OfferCalculator;
use App\Domain\Offer\OfferValidator;
use App\Domain\Order\OrderValidationException;
use App\Http\AccessDeniedException;
use App\Http\Request;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Infrastructure\Persistence\OfferJsonStore;
use App\Infrastructure\Persistence\OfferRepository;
use App\Infrastructure\Persistence\OrderRepository;
use App\Infrastructure\Persistence\ObjectLookupRepository;
use App\Infrastructure\Persistence\WorkReportRepository;
use App\Security\AuthorizationPolicy;
use App\Security\RolePermissions;
use App\Support\Uuid;
use App\Tests\TestCase;
use PDO;

/** Phase 3.4: Rapporte mit Leistungsnachweis, kaufmännischer Bearbeitung und Kundenbestätigung. */
final class WorkReportTest extends TestCase
{
    public function testPermissionsKeepPricesWithTheOffice(): void
    {
        $this->assertTrue(RolePermissions::allows('technician', 'workreports.write'));
        $this->assertTrue(!RolePermissions::allows('technician', 'workreports.process'));
        $this->assertTrue(RolePermissions::allows('office', 'workreports.process'));
        $policy = static fn (string $method, string $path): array => AuthorizationPolicy::required(new Request($method, $path, [], [], [], ''));
        $this->assertSame(['workreports.read', 'workreports.process'], $policy('PUT', '/api/work-reports/x/billing'));
        $this->assertSame(['workreports.read', 'workreports.process'], $policy('POST', '/api/work-reports/x/process'));
        $this->assertSame(['workreports.read', 'workreports.process'], $policy('GET', '/api/work-reports/catalog'));
        $this->assertSame(['workreports.write'], $policy('POST', '/api/work-reports/x/submit'));
        $this->assertSame(['workreports.read'], $policy('GET', '/work-reports'));
    }

    public function testTechnicianRecordsAndSubmitsImmutableProofWithoutPrices(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['service' => $service, 'office' => $office, 'technician' => $technician, 'regie' => $regie, 'offerOrder' => $offerOrder, 'orders' => $orders, 'labor' => $laborItem, 'anna' => $anna] = $env;

            $this->assertThrows(AccessDeniedException::class, fn () => $service->create(['orderId' => $regie['id']], $technician));
            $orders->changeStatus($regie['id'], 'open', 'in_progress');

            $draft = $service->create(['orderId' => $regie['id'], 'workDate' => '2026-11-12'], $technician);
            $this->assertSame('draft', $draft['status']);
            $this->assertSame(null, $draft['reportNumber'], 'Entwürfe verbrauchen keine Rapportnummer.');
            $this->assertTrue(!array_key_exists('billing', $draft) && !array_key_exists('netTotal', $draft), 'Monteure erhalten keine Preisfelder.');

            $this->assertThrows(OrderValidationException::class, fn () => $this->saveProof($service, $draft, ['labor' => [['employeeId' => $anna, 'hours' => '0']]], $technician));
            $this->assertThrows(OrderValidationException::class, fn () => $this->saveProof($service, $draft, ['materials' => [['quantity' => '1', 'unit' => 'Stk.', 'description' => ' ']]], $technician));
            $this->assertThrows(OrderValidationException::class, fn () => $this->saveProof($service, $draft, ['labor' => [['employeeId' => $anna, 'hours' => '1', 'workDate' => '2026-02-30']]], $technician), 'Ungültiges Leistungsdatum je Position.');
            $this->assertThrows(OrderValidationException::class, fn () => $service->submit($draft['id'], ['version' => $draft['version']], $technician), 'Ohne Beschreibung und Leistungen nicht einreichbar.');

            $saved = $this->saveProof($service, $draft, [
                'description' => 'Heizungsregelung geprüft, Fühler getauscht',
                'contactPerson' => 'Herr Mack',
                'workLocation' => '  Gebäude B, Technikzentrale  ',
                'labor' => [
                    ['employeeId' => $anna, 'hours' => '3,5', 'laborItemId' => $laborItem, 'activity' => 'Fehlersuche'],
                    ['workerName' => 'Aushilfe Ben', 'hours' => '1'],
                ],
                'materials' => [
                    ['quantity' => '1', 'unit' => 'Stk.', 'description' => 'Temperaturfühler PT1000'],
                    ['quantity' => '5', 'unit' => 'm', 'description' => 'Steuerleitung'],
                    ['quantity' => '1', 'unit' => 'psch', 'description' => 'Anfahrt'],
                ],
            ], $technician);
            $this->assertSame('3.500', $saved['labor'][0]['hours']);
            $this->assertSame('Anna Monteur', $saved['labor'][0]['workerName'], 'Mitarbeitername kommt aus dem Stamm.');
            $this->assertSame('Monteurstunde', $saved['labor'][0]['laborItemName']);
            $this->assertSame('4.500', $saved['totalHours']);
            $this->assertSame('Gebäude B, Technikzentrale', $saved['workLocation'], 'Einsatzort wird getrimmt gespeichert.');
            $this->assertThrows(OrderValidationException::class, fn () => $this->saveProof($service, $saved, ['workLocation' => str_repeat('x', 201)], $technician));
            $json = json_encode($saved, JSON_THROW_ON_ERROR);
            $this->assertTrue(!str_contains($json, 'Price') && !str_contains($json, 'cost'), 'Keine Preise oder Kosten in der Monteuransicht.');

            $submitted = $service->submit($saved['id'], ['version' => $saved['version']], $technician);
            $this->assertSame('submitted', $submitted['status']);
            $this->assertTrue(str_starts_with((string) $submitted['reportNumber'], 'RP'));
            $this->assertSame(1, preg_match('/^[a-f0-9]{64}$/', (string) $submitted['submittedSha256']));
            $this->assertThrows(OrderValidationException::class, fn () => $this->saveProof($service, $submitted, ['description' => 'überschrieben'], $technician));
            $this->assertSame('Gebäude B, Technikzentrale', $submitted['workLocation'], 'Einsatzort ist Teil des eingereichten Nachweises.');
            $this->assertThrows(OrderValidationException::class, fn () => $this->saveProof($service, $submitted, ['workLocation' => 'Anderes Werk'], $technician), 'Einsatzort nach dem Einreichen unveränderlich.');
            $this->assertSame('Gebäude B, Technikzentrale', $service->detail($submitted['id'], $office)['workLocation']);
            $this->assertThrows(OrderValidationException::class, fn () => $service->delete($submitted['id'], $submitted['version'], $office));

            // Rapporte sind auch zu Angebotsaufträgen möglich; mehrere je Auftrag.
            $orders->changeStatus($offerOrder['id'], 'open', 'in_progress');
            $second = $service->create(['orderId' => $regie['id']], $office);
            $service->create(['orderId' => $offerOrder['id']], $technician);
            $this->assertSame(2, count($service->forOrder($regie['id'], $office)));
            $this->assertSame(3, $service->page([], $office)['total']);
            $this->assertSame(1, $service->page(['status' => 'submitted'], $technician)['total']);
            $this->assertThrows(AccessDeniedException::class, fn () => $this->saveProof($service, $second, ['description' => 'fremd'], $technician), 'Fremde Entwürfe sind für Monteure gesperrt.');
            $this->assertSame(3, $service->page(['sort' => 'total'], $technician)['total'], 'Sortierung nach Beträgen fällt für Monteure ohne Fehler zurück.');
        });
    }

    public function testOfficeBillingIsSeparateFromProofAndUsesSalesPrices(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['service' => $service, 'office' => $office, 'technician' => $technician, 'regie' => $regie, 'orders' => $orders, 'labor' => $laborItem, 'material' => $materialItem, 'anna' => $anna, 'pdo' => $pdo] = $env;
            $orders->changeStatus($regie['id'], 'open', 'in_progress');
            $report = $this->submittedReport($service, $regie['id'], $technician, $anna, $laborItem);

            $this->assertThrows(AccessDeniedException::class, fn () => $service->catalog('Monteur', $technician));
            $catalog = $service->catalog('monteur', $office);
            $this->assertSame('85.00', $catalog[0]['salesPrice'], 'Verkaufspreis aus Einkaufspreis und Zuschlag.');
            $this->assertTrue(!array_key_exists('cost_price', $catalog[0]) && !array_key_exists('costPrice', $catalog[0]), 'Keine Einkaufspreise im Katalog.');

            $this->assertThrows(AccessDeniedException::class, fn () => $service->saveBilling($report['id'], ['version' => $report['version'], 'items' => []], $technician));
            $billed = $service->saveBilling($report['id'], ['version' => $report['version'], 'items' => [
                ['type' => 'labor', 'description' => 'Monteurstunden', 'quantity' => '3,5', 'unit' => 'h', 'unitPrice' => '85.00', 'costItemId' => $laborItem],
                ['type' => 'material', 'description' => 'Temperaturfühler PT1000', 'quantity' => '1', 'unit' => 'Stk.', 'unitPrice' => '42.00', 'costItemId' => $materialItem],
                ['type' => 'material', 'description' => 'Steuerleitung', 'quantity' => '5', 'unit' => 'm', 'unitPrice' => '2,50'],
                ['type' => 'travel', 'description' => 'Anfahrt', 'quantity' => '1', 'unit' => 'psch', 'unitPrice' => '35.00'],
                ['type' => 'other', 'description' => 'Kleinmaterial', 'quantity' => '0,333', 'unit' => 'psch', 'unitPrice' => '2.50'],
            ]], $office);
            $this->assertSame('297.50', $billed['billing'][0]['lineTotal']);
            $this->assertSame('0.83', $billed['billing'][4]['lineTotal'], '0,333 × 2,50 € = 0,8325 € → 0,83 €.');
            $this->assertSame('387.83', $billed['billingTotal']);
            $this->assertSame('3.500', $billed['labor'][0]['hours'], 'Der Leistungsnachweis bleibt unverändert.');
            $this->assertSame($report['submittedSha256'], $billed['submittedSha256']);
            $this->assertThrows(OrderValidationException::class, fn () => $service->saveBilling($report['id'], ['version' => $report['version'], 'items' => []], $office), 'Veraltete Version wird abgelehnt.');
            $this->assertThrows(OrderValidationException::class, fn () => $service->saveBilling($report['id'], ['version' => $billed['version'], 'items' => [['type' => 'unbekannt', 'description' => 'x', 'quantity' => '1', 'unit' => '', 'unitPrice' => '1']]], $office));

            $technicianView = $service->detail($report['id'], $technician);
            $this->assertTrue(!array_key_exists('billing', $technicianView) && !array_key_exists('netTotal', $technicianView), 'Auch die API liefert Monteuren keine Preise.');

            $processed = $service->process($report['id'], ['version' => $billed['version']], $office);
            $this->assertSame('processed', $processed['status']);
            $this->assertSame('387.83', $processed['netTotal']);
            $this->assertThrows(OrderValidationException::class, fn () => $service->saveBilling($report['id'], ['version' => $processed['version'], 'items' => []], $office));
            $reopened = $service->reopen($report['id'], ['version' => $processed['version']], $office);
            $this->assertSame('submitted', $reopened['status']);
            $this->assertSame(null, $reopened['netTotal']);
            $this->assertSame(5, count($reopened['billing']), 'Wiederöffnen behält die Positionen.');

            // Spätere Stammdatenänderungen ändern bestehende Positionen nicht.
            $pdo->exec("UPDATE cost_items SET cost_price = '99.0000' WHERE id = " . $pdo->quote($laborItem));
            $this->assertSame('85.00', $service->detail($report['id'], $office)['billing'][0]['unitPrice']);

            $empty = $this->submittedReport($service, $regie['id'], $technician, $anna, $laborItem);
            $this->assertThrows(OrderValidationException::class, fn () => $service->process($empty['id'], ['version' => $empty['version']], $office), 'Ohne Positionen kein Abschluss.');
        });
    }

    public function testConfirmationIsBoundToSubmittedProofAndCorrectionsKeepOriginal(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['service' => $service, 'office' => $office, 'technician' => $technician, 'colleague' => $colleague, 'regie' => $regie, 'orders' => $orders, 'labor' => $laborItem, 'anna' => $anna, 'pdo' => $pdo] = $env;
            $orders->changeStatus($regie['id'], 'open', 'in_progress');

            $draft = $service->create(['orderId' => $regie['id']], $technician);
            $this->assertThrows(OrderValidationException::class, fn () => $service->confirm($draft['id'], ['version' => $draft['version'], 'confirmedByName' => 'Herr Mack'], $technician));

            $report = $this->submittedReport($service, $regie['id'], $technician, $anna, $laborItem);
            $this->assertThrows(AccessDeniedException::class, fn () => $service->confirm($report['id'], ['version' => $report['version'], 'confirmedByName' => 'Herr Mack'], $colleague));
            $this->assertThrows(OrderValidationException::class, fn () => $service->confirm($report['id'], ['version' => $report['version'], 'confirmedByName' => ' '], $technician));

            $confirmed = $service->confirm($report['id'], ['version' => $report['version'], 'confirmedByName' => 'Herr Mack', 'method' => 'on_site'], $technician);
            $this->assertSame('confirmed', $confirmed['confirmationStatus']);
            $this->assertSame('Herr Mack', $confirmed['confirmedByName']);
            $this->assertSame('submitted', $confirmed['status'], 'Die Bestätigung ändert den Bearbeitungsstatus nicht.');
            $hashes = $pdo->query('SELECT submitted_sha256, confirmation_sha256 FROM work_reports WHERE id = ' . $pdo->quote($report['id']))->fetch();
            $this->assertSame($hashes['submitted_sha256'], $hashes['confirmation_sha256'], 'Bestätigung gilt genau für den eingereichten Stand.');
            $this->assertThrows(OrderValidationException::class, fn () => $service->confirm($report['id'], ['version' => $confirmed['version'], 'confirmedByName' => 'Frau Mack'], $office));

            $this->assertThrows(AccessDeniedException::class, fn () => $service->create(['correctionOf' => $report['id']], $colleague));
            $correction = $service->create(['correctionOf' => $report['id']], $technician);
            $this->assertSame('draft', $correction['status']);
            $this->assertSame($report['id'], $correction['correctionOfId']);
            $this->assertSame($confirmed['reportNumber'], $correction['correctedNumber']);
            $this->assertSame('none', $correction['confirmationStatus'], 'Die Bestätigung wird nicht auf die Korrektur übertragen.');
            // Inhaltlich gleich; die Positionen erhalten in der Korrektur eigene IDs.
            $withoutIds = static fn (array $rows): array => array_map(static fn (array $row): array => array_diff_key($row, ['id' => true]), $rows);
            $this->assertSame($withoutIds($report['labor']), $withoutIds($correction['labor']), 'Die Korrektur startet mit dem eingereichten Stand.');

            $this->saveProof($service, $correction, ['description' => 'Korrigiert', 'labor' => [['employeeId' => $anna, 'hours' => '2']]], $technician);
            $original = $service->detail($report['id'], $office);
            $this->assertSame('3.500', $original['labor'][0]['hours'], 'Das Original bleibt unverändert.');
            $this->assertSame('confirmed', $original['confirmationStatus']);
            $this->assertSame(1, $original['correctionCount']);
            $this->assertSame($report['submittedSha256'], $original['submittedSha256']);
        });
    }

    /** @param array<string,mixed> $actor @return array<string,mixed> */
    public function testStandaloneReportsNeedOnlyACustomerAndCanBeAssignedLater(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['pdo' => $pdo, 'service' => $service, 'office' => $office, 'technician' => $technician, 'colleague' => $colleague,
                'regie' => $regie, 'offerOrder' => $offerOrder, 'orders' => $orders, 'labor' => $laborItem, 'anna' => $anna, 'customer' => $customer] = $env;
            $now = '2026-11-12T08:00:00Z';
            $other = Uuid::v4();
            self::insertCustomer($pdo, ['id' => $other, 'customer_number' => 'K2', 'customer_type' => 'company', 'company_name' => 'Fremdkunde']);
            $archived = Uuid::v4();
            self::insertCustomer($pdo, ['id' => $archived, 'customer_number' => 'K3', 'customer_type' => 'company', 'company_name' => 'Archiviert', 'active' => 0]);

            // Kunde ist Pflicht, Auftrag optional; ein Auftrag muss zum Kunden gehören.
            $this->assertThrows(OrderValidationException::class, fn () => $service->create([], $technician));
            $this->assertThrows(OrderValidationException::class, fn () => $service->create(['customerId' => $archived], $office));
            $this->assertThrows(OrderValidationException::class, fn () => $service->create(['customerId' => $other, 'orderId' => $regie['id']], $office));
            $reference = $service->referenceData($technician);
            $this->assertSame(['id', 'customerNumber', 'name'], array_keys($reference['customers'][0]), 'Monteure erhalten nur Nummer und Name der Kunden.');
            $this->assertSame(2, count($reference['customers']), 'Archivierte Kunden stehen nicht zur Auswahl.');

            // Eigenständiger Rapport ohne Angebot, Projekt und Auftrag – auch wenn alle Aufträge noch offen sind.
            $standalone = $service->create(['customerId' => $customer, 'workDate' => '2026-11-12'], $technician);
            $this->assertSame(null, $standalone['orderId']);
            $this->assertSame($customer, $standalone['customerId']);
            $this->assertSame('Matzko-Mack', $standalone['customerName']);
            $this->assertTrue(!$standalone['canAssignOrder'], 'Monteure ordnen keine Aufträge zu.');
            $this->assertSame('', $standalone['workLocation'], 'Ohne Angabe bleibt der Einsatzort leer.');
            $standalone = $this->saveProof($service, $standalone, [
                'workLocation' => 'Werk 2, Produktionshalle 4',
                'description' => 'Spontane Reparatur Außenbeleuchtung',
                'labor' => [['employeeId' => $anna, 'hours' => '1,5', 'laborItemId' => $laborItem]],
                'materials' => [['quantity' => '2', 'unit' => 'Stk.', 'description' => 'Leuchtmittel']],
            ], $technician);
            // Historischer Rapport: vor der Auftragspflicht ohne Auftrag eingereicht – bleibt gültig.
            $submitted = $this->legacySubmit($pdo, $service, $standalone, $technician, 'RP2026-0901');
            $this->assertTrue(str_starts_with((string) $submitted['reportNumber'], 'RP'));
            $hash = $submitted['submittedSha256'];

            // Mit Auftrag: Kunde wird aus dem Auftrag übernommen (projektfreier Regie- bzw. Angebotsauftrag).
            $withOrder = $service->create(['orderId' => $offerOrder['id']], $office);
            $this->assertSame($customer, $withOrder['customerId']);
            $this->assertSame($offerOrder['id'], $withOrder['orderId']);

            // Fremde eigenständige Rapporte bleiben für andere Monteure verborgen.
            $this->assertThrows(AccessDeniedException::class, fn () => $service->detail($standalone['id'], $colleague));
            $this->assertSame(0, $service->page([], $colleague)['total']);
            $this->assertSame(1, $service->page([], $technician)['total']);
            $this->assertSame(1, $service->page(['assignment' => 'without_order'], $office)['total']);
            $this->assertSame(1, $service->page(['assignment' => 'with_order'], $office)['total']);
            $this->assertSame(2, $service->page(['customer' => $customer], $office)['total']);
            $this->assertSame(0, $service->page(['customer' => $other], $office)['total']);
            $this->assertSame(1, $service->page(['q' => 'außenbeleuchtung'], $office)['total'], 'Suche funktioniert ohne Auftragsbezug.');
            $this->assertSame(1, $service->page(['q' => 'produktionshalle'], $office)['total'], 'Suche nach Einsatzort.');
            $this->assertSame(2, $service->page(['q' => 'K1'], $office)['total'], 'Suche nach Kundennummer.');
            $this->assertSame(1, $service->page(['q' => (string) $submitted['reportNumber']], $office)['total']);

            // Kaufmännische Bearbeitung und Bestätigung ohne Auftrag.
            $billed = $service->saveBilling($submitted['id'], ['version' => $submitted['version'], 'items' => [
                ['type' => 'labor', 'description' => 'Monteurstunden', 'quantity' => '1,5', 'unit' => 'h', 'unitPrice' => '85.00', 'costItemId' => $laborItem],
            ]], $office);
            $confirmed = $service->confirm($billed['id'], ['version' => $billed['version'], 'confirmedByName' => 'Frau Mack', 'method' => 'on_site'], $technician);
            $processed = $service->process($confirmed['id'], ['version' => $confirmed['version']], $office);
            $this->assertSame('processed', $processed['status']);
            $this->assertSame('127.50', $processed['netTotal']);

            // Nachträgliche Zuordnung: nur Büro, nur Aufträge desselben Kunden, Nachweis unverändert.
            $this->assertThrows(AccessDeniedException::class, fn () => $service->assignOrder($processed['id'], ['version' => $processed['version'], 'orderId' => $regie['id']], $technician));
            $foreignOrder = $orders->createRegie(['customerId' => $other, 'title' => 'Fremd', 'orderDate' => '2026-11-12']);
            $this->assertThrows(OrderValidationException::class, fn () => $service->assignOrder($processed['id'], ['version' => $processed['version'], 'orderId' => $foreignOrder['id']], $office));
            $this->assertThrows(OrderValidationException::class, fn () => $service->assignOrder($processed['id'], ['version' => $processed['version'] - 1, 'orderId' => $regie['id']], $office));
            $assigned = $service->assignOrder($processed['id'], ['version' => $processed['version'], 'orderId' => $regie['id']], $office);
            $this->assertSame($regie['id'], $assigned['orderId']);
            $this->assertTrue($assigned['orderAssignedAt'] !== null && $assigned['orderAssignedByName'] === 'Office');
            $this->assertSame($hash, $assigned['submittedSha256'], 'Die Prüfsumme des Leistungsnachweises bleibt unverändert.');
            $this->assertSame('Werk 2, Produktionshalle 4', $assigned['workLocation'], 'Die Auftragszuordnung überschreibt den Einsatzort nicht.');
            $this->assertSame('confirmed', $assigned['confirmationStatus']);
            $this->assertSame('127.50', $assigned['netTotal']);
            $this->assertSame(1, count($assigned['billing']), 'Abrechnungspositionen bleiben erhalten, nichts wird doppelt übernommen.');
            $this->assertSame(1, count($service->forOrder($regie['id'], $office)));
            $this->assertThrows(OrderValidationException::class, fn () => $service->assignOrder($assigned['id'], ['version' => $assigned['version'], 'orderId' => $regie['id']], $office));

            // Der Ersteller sieht seinen Rapport weiterhin, auch wenn der zugeordnete Auftrag noch offen ist.
            $this->assertSame($assigned['id'], $service->detail($assigned['id'], $technician)['id']);
            $this->assertThrows(AccessDeniedException::class, fn () => $service->detail($assigned['id'], $colleague));
            $orders->changeStatus($regie['id'], 'open', 'in_progress');
            $this->assertSame($assigned['id'], $service->detail($assigned['id'], $colleague)['id'], 'Nach Freigabe des Auftrags wie jeder auftragsbezogene Rapport sichtbar.');

            // Eine Korrektur übernimmt Kunde und (jetzt zugeordneten) Auftrag; das Original bleibt.
            // Das Original ist bereits bewertet: Ersetzen nur mit ausdrücklicher Bestätigung (E13).
            $this->assertThrows(OrderValidationException::class, fn () => $service->create(['correctionOf' => $assigned['id']], $technician));
            $correction = $service->create(['correctionOf' => $assigned['id'], 'confirmEvaluated' => true], $technician);
            $this->assertSame(true, $correction['correctionOfEvaluated']);
            $this->assertSame($customer, $correction['customerId']);
            $this->assertSame($regie['id'], $correction['orderId']);
            $this->assertSame('Werk 2, Produktionshalle 4', $correction['workLocation'], 'Korrekturen übernehmen den Einsatzort.');
            $this->assertSame($hash, $service->detail($assigned['id'], $office)['submittedSha256']);
        });
    }

    public function testReportsWithoutLocationKeepTheirChecksum(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['pdo' => $pdo, 'service' => $service, 'technician' => $technician, 'customer' => $customer, 'anna' => $anna] = $env;
            $draft = $service->create(['customerId' => $customer, 'workDate' => '2026-11-12'], $technician);
            $draft = $this->saveProof($service, $draft, ['description' => 'Bestand', 'labor' => [['employeeId' => $anna, 'hours' => '1']]], $technician);
            $submitted = $service->submit($draft['id'], ['version' => $draft['version'], 'createOrder' => true], $technician);
            $this->assertSame('', $submitted['workLocation']);
            $this->assertTrue($submitted['orderId'] !== null, 'Neue Einreichungen immer mit Auftrag.');

            // Ohne Einsatzort entspricht die Prüfsumme exakt der bisherigen Bildung (ohne das neue Feld).
            $row = $pdo->query("SELECT * FROM work_reports WHERE id = " . $pdo->quote($submitted['id']))->fetch();
            $labor = $pdo->query("SELECT * FROM work_report_labor WHERE report_id = " . $pdo->quote($submitted['id']) . ' ORDER BY sort_order, id')->fetchAll();
            $legacy = [
                'customerId' => $row['customer_id'], 'orderId' => $row['order_id'], 'workDate' => $row['work_date'], 'workDateTo' => $row['work_date_to'],
                'contactPerson' => $row['contact_person'], 'description' => $row['description'], 'notes' => $row['notes'],
                // Neue Rapporte: Leistungsdatum je Position ist Teil der Prüfsumme.
                'labor' => array_map(static fn (array $item): array => [$item['employee_id'], $item['worker_name'], $item['hours'], $item['labor_item_id'], $item['labor_item_name'], $item['activity'], $item['work_date']], $labor),
                'materials' => [],
            ];
            $this->assertSame(hash('sha256', json_encode($legacy, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)), $submitted['submittedSha256']);
        });
    }

    /**
     * Simuliert einen vor der Auftragspflicht eingereichten Rapport ohne Auftrag (Bestandsdaten):
     * gleicher Status, gleiche Prüfsummenbildung wie WorkReportService::submit, aber ohne Auftrag.
     *
     * @param array<string,mixed> $draft @param array<string,mixed> $actor @return array<string,mixed>
     */
    private function legacySubmit(PDO $pdo, WorkReportService $service, array $draft, array $actor, string $number): array
    {
        $repository = new WorkReportRepository($pdo);
        $row = $repository->find($draft['id']);
        $hash = (new \ReflectionMethod(WorkReportService::class, 'proofHash'))->invoke($service, $row, $repository->labor($draft['id']), $repository->materials($draft['id']));
        $pdo->prepare("UPDATE work_reports SET status = 'submitted', report_number = :number, submitted_by_user_id = :user, submitted_at = :at, submitted_sha256 = :hash,
            version = version + 1, updated_at = :at WHERE id = :id AND status = 'draft' AND order_id IS NULL")
            ->execute(['number' => $number, 'user' => $actor['id'], 'at' => '2026-11-01T08:00:00Z', 'hash' => $hash, 'id' => $draft['id']]);
        return $service->detail($draft['id'], $actor);
    }

    public function testSubmissionRequiresAnOrderAndCanCreateARegieOrder(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['pdo' => $pdo, 'service' => $service, 'office' => $office, 'technician' => $technician, 'colleague' => $colleague,
                'regie' => $regie, 'orders' => $orders, 'anna' => $anna, 'customer' => $customer] = $env;
            $count = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();
            $proof = ['workLocation' => 'Werk 2', 'description' => 'Spontane Reparatur', 'labor' => [['employeeId' => $anna, 'hours' => '2']]];

            // Entwurf ohne Auftrag bleibt möglich.
            $draft = $this->saveProof($service, $service->create(['customerId' => $customer, 'workDate' => '2026-11-12'], $technician), $proof, $technician);
            $this->assertSame(null, $draft['orderId']);
            $before = $count();

            // Ohne Auswahl keine Einreichung; nichts wird angelegt.
            $this->assertThrows(OrderValidationException::class, fn () => $service->submit($draft['id'], ['version' => $draft['version']], $technician));
            // Nicht freigegebene Aufträge bleiben für Monteure gesperrt – auch bei der Einreichung.
            $this->assertThrows(AccessDeniedException::class, fn () => $service->submit($draft['id'], ['version' => $draft['version'], 'orderId' => $regie['id']], $technician));
            // Auftrag eines anderen Kunden und abgeschlossene Aufträge sind unzulässig.
            $other = Uuid::v4();
            self::insertCustomer($pdo, ['id' => $other, 'customer_number' => 'K9', 'customer_type' => 'company', 'company_name' => 'Fremd']);
            $foreign = $orders->createRegie(['customerId' => $other, 'title' => 'Fremd', 'orderDate' => '2026-11-12']);
            $orders->changeStatus($foreign['id'], 'open', 'in_progress');
            $this->assertThrows(OrderValidationException::class, fn () => $service->submit($draft['id'], ['version' => $draft['version'], 'orderId' => $foreign['id']], $technician));
            $closed = $orders->createRegie(['customerId' => $customer, 'title' => 'Erledigt', 'orderDate' => '2026-11-12']);
            $orders->changeStatus($closed['id'], 'open', 'in_progress');
            $orders->changeStatus($closed['id'], 'in_progress', 'completed');
            $this->assertThrows(OrderValidationException::class, fn () => $service->submit($draft['id'], ['version' => $draft['version'], 'orderId' => $closed['id']], $office));
            $this->assertTrue(!in_array($closed['id'], array_column($service->referenceData($office)['orders'], 'id'), true), 'Abgeschlossene Aufträge stehen nicht zur Auswahl.');
            // Fremder Entwurf: kein Regieauftrag über einen fremden Rapport.
            $this->assertThrows(AccessDeniedException::class, fn () => $service->submit($draft['id'], ['version' => $draft['version'], 'createOrder' => true], $colleague));
            $before = $count();
            $this->assertSame('draft', $service->detail($draft['id'], $office)['status']);

            // Monteur lässt einen Regieauftrag anlegen – ohne allgemeines Auftragsrecht.
            $this->assertTrue(!RolePermissions::allows('technician', 'orders.write'));
            $this->assertSame(['orders.write'], AuthorizationPolicy::required(new Request('POST', '/api/orders', [], [], [], '')));
            $submitted = $service->submit($draft['id'], ['version' => $draft['version'], 'createOrder' => true], $technician);
            $this->assertSame($before + 1, $count());
            $this->assertSame('submitted', $submitted['status']);
            $created = $pdo->query('SELECT * FROM orders WHERE id = ' . $pdo->quote((string) $submitted['orderId']))->fetch();
            $this->assertSame(['regie', $customer, 'Regiearbeiten – Werk 2', 'open', null, '2026-11-12'],
                [$created['order_type'], $created['customer_id'], $created['title'], $created['status'], $created['source_offer_id'], $created['order_date']], 'Regieauftrag mit Kunde und Einsatzort, ohne Angebot.');
            $this->assertSame($created['order_number'], $submitted['createdOrderNumber']);
            $this->assertTrue($created['order_number'] !== '' && $created['order_number'] !== $regie['orderNumber'], 'Eigene reguläre Auftragsnummer aus dem Nummernkreis.');
            $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM order_addenda WHERE order_id = " . $pdo->quote((string) $created['id']))->fetchColumn());
            $this->assertSame('Regiearbeiten – 13.11.2026', WorkReportService::regieTitle(['work_location' => '', 'work_date' => '2026-11-13']));

            // Prüfsumme enthält den verbindlich zugeordneten Auftrag; Bestätigung bindet daran.
            $repository = new WorkReportRepository($pdo);
            $expected = (new \ReflectionMethod(WorkReportService::class, 'proofHash'))->invoke($service, $repository->find($submitted['id']), $repository->labor($submitted['id']), $repository->materials($submitted['id']));
            $this->assertSame($expected, $submitted['submittedSha256']);
            $confirmed = $service->confirm($submitted['id'], ['version' => $submitted['version'], 'confirmedByName' => 'Frau Mack', 'method' => 'on_site'], $technician);
            $this->assertSame([$submitted['submittedSha256'], 'confirmed'], [$confirmed['submittedSha256'], $confirmed['confirmationStatus']]);

            // Wiederholte Einreichung (Doppelklick, zweite Anfrage mit altem Stand): kein zweiter Auftrag.
            $this->assertThrows(OrderValidationException::class, fn () => $service->submit($draft['id'], ['version' => $draft['version'], 'createOrder' => true], $technician));
            $this->assertSame($before + 1, $count());

            // Mehrere Rapporte zu einem Regieauftrag; bestehende Zuordnung wird nicht erneut abgefragt.
            $second = $this->saveProof($service, $service->create(['customerId' => $customer, 'workDate' => '2026-11-13'], $office), $proof, $office);
            $second = $service->submit($second['id'], ['version' => $second['version'], 'orderId' => $created['id']], $office);
            $this->assertSame([$created['id'], null], [$second['orderId'], $second['createdOrderNumber']]);
            $orders->changeStatus($regie['id'], 'open', 'in_progress');
            $third = $this->saveProof($service, $service->create(['orderId' => $regie['id'], 'workDate' => '2026-11-13'], $technician), $proof, $technician);
            $third = $service->submit($third['id'], ['version' => $third['version'], 'createOrder' => true], $technician);
            $this->assertSame([$regie['id'], null], [$third['orderId'], $third['createdOrderNumber']], 'Vorhandene Zuordnung bleibt, kein neuer Auftrag.');
            $this->assertSame(2, count($service->forOrder($created['id'], $office)));
            $this->assertSame($before + 1, $count());
        });
    }

    public function testSubmissionWithOrderCreationIsAllOrNothing(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['pdo' => $pdo, 'service' => $service, 'technician' => $technician, 'anna' => $anna, 'customer' => $customer] = $env;
            $count = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();
            $draft = $this->saveProof($service, $service->create(['customerId' => $customer, 'workDate' => '2026-11-12'], $technician),
                ['description' => 'Reparatur', 'labor' => [['employeeId' => $anna, 'hours' => '1']]], $technician);
            $before = $count();
            $state = static fn (): array => $pdo->query('SELECT status, order_id, report_number, submitted_sha256, version FROM work_reports WHERE id = ' . $pdo->quote($draft['id']))->fetch();
            $initial = $state();

            // Auftragsanlage scheitert → Rapport bleibt unverändert Entwurf.
            $pdo->exec("CREATE TRIGGER test_fail_order BEFORE INSERT ON orders BEGIN SELECT RAISE(ABORT, 'Auftrag fehlgeschlagen'); END");
            $this->assertThrows(\Throwable::class, fn () => $service->submit($draft['id'], ['version' => $draft['version'], 'createOrder' => true], $technician));
            $pdo->exec('DROP TRIGGER test_fail_order');
            $this->assertSame([$initial, $before], [$state(), $count()]);

            // Einreichung scheitert nach der Auftragsanlage → kein verwaister Auftrag, keine Zuordnung.
            $pdo->exec("CREATE TRIGGER test_fail_submit BEFORE UPDATE OF status ON work_reports WHEN NEW.status = 'submitted' BEGIN SELECT RAISE(ABORT, 'Einreichung fehlgeschlagen'); END");
            $this->assertThrows(\Throwable::class, fn () => $service->submit($draft['id'], ['version' => $draft['version'], 'createOrder' => true], $technician));
            $pdo->exec('DROP TRIGGER test_fail_submit');
            $this->assertSame([$initial, $before], [$state(), $count()]);
            $this->assertTrue(!$pdo->inTransaction());

            // Danach regulär einreichbar – genau ein Auftrag.
            $submitted = $service->submit($draft['id'], ['version' => $draft['version'], 'createOrder' => true], $technician);
            $this->assertSame([$before + 1, 'submitted'], [$count(), $submitted['status']]);
        });
    }

    public function testCorrectionsReuseTheOrderAndHistoricReportsStayValid(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['pdo' => $pdo, 'service' => $service, 'office' => $office, 'technician' => $technician, 'orders' => $orders, 'anna' => $anna, 'customer' => $customer] = $env;
            $count = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();
            $proof = ['description' => 'Bestand', 'labor' => [['employeeId' => $anna, 'hours' => '1']]];
            $historic = $this->legacySubmit($pdo, $service, $this->saveProof($service, $service->create(['customerId' => $customer, 'workDate' => '2026-10-01'], $technician), $proof, $technician), $technician, 'RP2026-0701');
            $hash = $historic['submittedSha256'];
            $this->assertSame([null, 'submitted'], [$historic['orderId'], $historic['status']], 'Historische Rapporte ohne Auftrag bleiben gültig.');

            // Korrektur eines historischen Rapports: Auftrag spätestens bei Einreichung.
            $correction = $service->create(['correctionOf' => $historic['id']], $technician);
            $this->assertSame(null, $correction['orderId']);
            $this->assertThrows(OrderValidationException::class, fn () => $service->submit($correction['id'], ['version' => $correction['version']], $technician));
            // Wird das Original inzwischen zugeordnet, übernimmt die Korrektur diesen Auftrag – kein zweiter Regieauftrag.
            $regie = $orders->createRegie(['customerId' => $customer, 'title' => 'Bestand', 'orderDate' => '2026-10-01']);
            $orders->changeStatus($regie['id'], 'open', 'in_progress');
            $assigned = $service->assignOrder($historic['id'], ['version' => $historic['version'], 'orderId' => $regie['id']], $office);
            $this->assertSame($hash, $assigned['submittedSha256'], 'Nachträgliche Zuordnung ändert die Prüfsumme nicht.');
            $before = $count();
            $submitted = $service->submit($correction['id'], ['version' => $correction['version'], 'createOrder' => true], $technician);
            $this->assertSame([$regie['id'], null, $before], [$submitted['orderId'], $submitted['createdOrderNumber'], $count()]);

            // Korrektur eines weiterhin unzugeordneten historischen Rapports: Regieauftrag wird angelegt.
            $other = $this->legacySubmit($pdo, $service, $this->saveProof($service, $service->create(['customerId' => $customer, 'workDate' => '2026-10-02'], $technician), $proof, $technician), $technician, 'RP2026-0702');
            $fix = $service->create(['correctionOf' => $other['id']], $technician);
            $fix = $service->submit($fix['id'], ['version' => $fix['version'], 'createOrder' => true], $technician);
            $this->assertSame($before + 1, $count());
            $this->assertTrue($fix['orderId'] !== null && $fix['createdOrderNumber'] !== null);
            $this->assertSame([null, $other['submittedSha256']], [$service->detail($other['id'], $office)['orderId'], $service->detail($other['id'], $office)['submittedSha256']], 'Original bleibt unverändert.');
        });
    }

    public function testLaborRowsCarryTheirOwnDateAndSubmissionDateIsServerSide(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['pdo' => $pdo, 'service' => $service, 'office' => $office, 'technician' => $technician, 'anna' => $anna, 'customer' => $customer, 'labor' => $laborItem] = $env;
            $ben = Uuid::v4();
            $pdo->prepare("INSERT INTO employees(id,display_name,hourly_cost_rate,active,created_at,updated_at) VALUES(:id,'Ben Monteur','40.0000',1,'2026-11-12T08:00:00Z','2026-11-12T08:00:00Z')")->execute(['id' => $ben]);
            $draft = $service->create(['customerId' => $customer, 'workDate' => '2026-11-18'], $technician);
            $this->assertSame(null, $draft['submittedAt'], 'Entwürfe haben kein Einreichungsdatum.');

            // Mehrere Mitarbeiter am selben Tag, ein Mitarbeiter an mehreren Tagen, mehrere Positionen je Tag.
            $saved = $this->saveProof($service, $draft, [
                'description' => 'Montage und Inbetriebnahme',
                'labor' => [
                    ['workDate' => '2026-11-19', 'employeeId' => $anna, 'hours' => '5', 'activity' => 'Inbetriebnahme'],
                    ['workDate' => '2026-11-18', 'employeeId' => $anna, 'hours' => '6', 'laborItemId' => $laborItem, 'activity' => 'Montage'],
                    ['workDate' => '2026-11-18', 'employeeId' => $ben, 'hours' => '6,5', 'activity' => 'Montage'],
                    ['workDate' => '2026-11-18', 'employeeId' => $anna, 'hours' => '2', 'activity' => 'Nacharbeiten'],
                ],
            ], $technician);
            $this->assertSame(['2026-11-19', '2026-11-18', '2026-11-18', '2026-11-18'], array_column($saved['labor'], 'workDate'), 'Erfasste Reihenfolge bleibt.');
            $this->assertSame(['2026-11-18', '2026-11-19'], [$saved['workDate'], $saved['workDateTo']], 'Leistungszeitraum aus den Positionen abgeleitet.');
            $this->assertThrows(OrderValidationException::class, fn () => $this->saveProof($service, $saved, ['description' => 'x', 'labor' => [['workDate' => '18.11.2026', 'employeeId' => $anna, 'hours' => '1']]], $technician));
            $this->assertThrows(OrderValidationException::class, fn () => $this->saveProof($service, $saved, ['description' => 'x', 'labor' => [['workDate' => '2026-11-18', 'employeeId' => $anna, 'hours' => '-1']]], $technician));
            $this->assertThrows(OrderValidationException::class, fn () => $this->saveProof($service, $saved, ['description' => 'x', 'labor' => [['workDate' => '2026-11-18', 'employeeId' => $anna, 'hours' => '0']]], $technician));

            // Einreichen: Zeitpunkt vom Server, Leistungsdaten unabhängig; Auftrag wie bisher Pflicht.
            $this->assertThrows(OrderValidationException::class, fn () => $service->submit($saved['id'], ['version' => $saved['version'], 'submittedAt' => '2020-01-01T00:00:00Z'], $technician));
            $submitted = $service->submit($saved['id'], ['version' => $saved['version'], 'createOrder' => true, 'submittedAt' => '2020-01-01T00:00:00Z'], $technician);
            $this->assertTrue($submitted['submittedAt'] !== null && !str_starts_with((string) $submitted['submittedAt'], '2020'), 'Kein frei wählbares Einreichungsdatum.');
            $this->assertSame('2026-11-18', $submitted['workDate']);
            $repository = new WorkReportRepository($pdo);
            $proofHash = new \ReflectionMethod(WorkReportService::class, 'proofHash');
            $this->assertSame($proofHash->invoke($service, $repository->find($submitted['id']), $repository->labor($submitted['id']), $repository->materials($submitted['id'])), $submitted['submittedSha256']);
            $changed = $repository->labor($submitted['id']);
            $changed[0]['work_date'] = '2026-11-20';
            $this->assertTrue($proofHash->invoke($service, $repository->find($submitted['id']), $changed, []) !== $submitted['submittedSha256'], 'Leistungsdaten sind Teil der Prüfsumme.');

            // Unveränderlich: Bestätigung ändert weder Einreichungsdatum noch Prüfsumme; Entwurfsänderung abgelehnt.
            $confirmed = $service->confirm($submitted['id'], ['version' => $submitted['version'], 'confirmedByName' => 'Frau Mack', 'method' => 'on_site'], $technician);
            $this->assertSame([$submitted['submittedAt'], $submitted['submittedSha256']], [$confirmed['submittedAt'], $confirmed['submittedSha256']]);
            $this->assertThrows(OrderValidationException::class, fn () => $this->saveProof($service, $confirmed, ['labor' => [['workDate' => '2026-11-01', 'employeeId' => $anna, 'hours' => '1']]], $technician));

            // Korrektur übernimmt datierte Positionen; Datum im Entwurf änderbar; Original unverändert.
            $correction = $service->create(['correctionOf' => $submitted['id']], $technician);
            $this->assertSame([null, $submitted['orderId']], [$correction['submittedAt'], $correction['orderId']]);
            $this->assertSame(array_column($submitted['labor'], 'workDate'), array_column($correction['labor'], 'workDate'));
            $rows = array_map(static fn (array $row): array => ['workDate' => $row['workDate'], 'employeeId' => $row['employeeId'], 'hours' => $row['hours'], 'activity' => $row['activity']], $correction['labor']);
            $rows[0]['workDate'] = '2026-11-20';
            $corrected = $this->saveProof($service, $correction, ['description' => 'Korrigiert', 'labor' => $rows], $technician);
            $this->assertSame('2026-11-20', $corrected['labor'][0]['workDate']);
            $this->assertSame('2026-11-19', $service->detail($submitted['id'], $office)['labor'][0]['workDate'], 'Original unverändert.');
            $correctionSubmitted = $service->submit($corrected['id'], ['version' => $corrected['version']], $technician);
            $this->assertTrue($correctionSubmitted['submittedAt'] !== null && $correctionSubmitted['id'] !== $submitted['id']);
            $this->assertSame([$submitted['submittedSha256'], 'confirmed'], [$service->detail($submitted['id'], $office)['submittedSha256'], $service->detail($submitted['id'], $office)['confirmationStatus']]);

            // Rapport ohne Mitarbeiterstunden ist zulässig.
            $materialOnly = $this->saveProof($service, $service->create(['customerId' => $customer, 'workDate' => '2026-11-18'], $technician),
                ['description' => 'Material geliefert', 'materials' => [['quantity' => '1', 'unit' => 'Stk.', 'description' => 'Leuchte']]], $technician);
            $materialOnly = $service->submit($materialOnly['id'], ['version' => $materialOnly['version'], 'orderId' => $submitted['orderId']], $office);
            $this->assertSame(['submitted', []], [$materialOnly['status'], $materialOnly['labor']]);
        });
    }

    public function testHistoricReportsWithoutLaborDatesKeepTheirChecksumAndCorrectionsGetTheReportDate(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['pdo' => $pdo, 'service' => $service, 'office' => $office, 'technician' => $technician, 'anna' => $anna, 'customer' => $customer] = $env;
            $draft = $this->saveProof($service, $service->create(['customerId' => $customer, 'workDate' => '2026-10-05'], $technician),
                ['description' => 'Bestand', 'labor' => [['workDate' => '2026-10-05', 'employeeId' => $anna, 'hours' => '3']]], $technician);
            // Stand vor Migration 0036: eingereichte Positionen ohne eigenes Datum.
            $pdo->prepare('UPDATE work_report_labor SET work_date = NULL WHERE report_id = :id')->execute(['id' => $draft['id']]);
            $pdo->prepare("UPDATE work_reports SET work_date_to = '2026-10-06' WHERE id = :id")->execute(['id' => $draft['id']]);
            $historic = $this->legacySubmit($pdo, $service, $service->detail($draft['id'], $technician), $technician, 'RP2026-0601');
            $row = $pdo->query('SELECT * FROM work_reports WHERE id = ' . $pdo->quote($historic['id']))->fetch();
            $labor = $pdo->query('SELECT * FROM work_report_labor WHERE report_id = ' . $pdo->quote($historic['id']))->fetchAll();
            $legacy = [
                'customerId' => $row['customer_id'], 'orderId' => $row['order_id'], 'workDate' => '2026-10-05', 'workDateTo' => '2026-10-06',
                'contactPerson' => '', 'description' => 'Bestand', 'notes' => '',
                'labor' => array_map(static fn (array $item): array => [$item['employee_id'], $item['worker_name'], $item['hours'], $item['labor_item_id'], $item['labor_item_name'], $item['activity']], $labor),
                'materials' => [],
            ];
            $this->assertSame(hash('sha256', json_encode($legacy, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)), $historic['submittedSha256'], 'Bisherige Prüfsummenbildung ohne Positionsdatum.');
            $this->assertSame([null, '2026-10-05', '2026-10-06'], [$historic['labor'][0]['workDate'], $historic['workDate'], $historic['workDateTo']]);

            // Korrektur eines historischen Rapports: Positionen erhalten das Leistungsdatum des Originals.
            $correction = $service->create(['correctionOf' => $historic['id']], $technician);
            $this->assertSame('2026-10-05', $correction['labor'][0]['workDate']);
            $this->assertSame([null, $historic['submittedSha256']], [$service->detail($historic['id'], $office)['labor'][0]['workDate'], $service->detail($historic['id'], $office)['submittedSha256']]);
        });
    }

    /** RC-014: db:verify akzeptiert Stunden regulärer Rapportentwürfe und beanstandet nur Korrekturentwürfe und ersetzte Fassungen. */
    public function testDatabaseVerifierAcceptsRegularDraftBookings(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['service' => $service, 'technician' => $technician, 'regie' => $regie, 'orders' => $orders, 'labor' => $laborItem, 'anna' => $anna, 'pdo' => $pdo] = $env;
            $orders->changeStatus($regie['id'], 'open', 'in_progress');
            $verify = function () use ($pdo): array {
                $result = (new \App\Application\DatabaseVerifier($pdo, dirname(__DIR__, 2) . '/migrations'))->run();
                $errors = [];
                foreach ($result as $section) {
                    foreach ($section['findings'] as $finding) {
                        if ($finding['severity'] === 'error') {
                            $errors[] = $finding;
                        }
                    }
                }
                return $errors;
            };
            $bookings = static fn (string $reportId): int => (int) $pdo->query('SELECT COUNT(*) FROM time_entries t JOIN work_report_labor l ON l.id = t.work_report_labor_id WHERE l.report_id = ' . $pdo->quote($reportId))->fetchColumn();
            $laborOf = static fn (string $reportId): string => (string) $pdo->query('SELECT id FROM work_report_labor WHERE report_id = ' . $pdo->quote($reportId))->fetchColumn();
            $repoint = static fn (string $from, string $to) => $pdo->prepare('UPDATE time_entries SET work_report_labor_id = :to WHERE work_report_labor_id = :from')->execute(['from' => $from, 'to' => $to]);

            // Regulärer Entwurf mit Stunden: Buchung vorhanden und zulässig.
            $draft = $service->create(['orderId' => $regie['id'], 'workDate' => '2026-11-12'], $technician);
            $this->saveProof($service, $draft, ['labor' => [['employeeId' => $anna, 'hours' => '1.5', 'laborItemId' => $laborItem]]], $technician);
            $this->assertSame(1, $bookings($draft['id']), 'Reguläre Entwürfe buchen ihre Stunden.');
            $this->assertSame([], $verify(), 'Regulärer Rapportentwurf mit Stunden ist kein Fehler.');

            // Korrekturentwurf: keine Buchung, solange die gültige Fassung zählt.
            $report = $this->submittedReport($service, $regie['id'], $technician, $anna, $laborItem);
            $correction = $service->create(['correctionOf' => $report['id']], $technician);
            $saved = $this->saveProof($service, $correction, ['description' => 'Korrigiert', 'labor' => [['employeeId' => $anna, 'hours' => '2', 'laborItemId' => $laborItem]]], $technician);
            $this->assertSame(0, $bookings($correction['id']), 'Korrekturentwürfe buchen nicht.');
            $this->assertSame(1, $bookings($report['id']));
            $this->assertSame([], $verify(), 'Korrekturentwurf ohne Buchung ist konsistent.');

            // Eine Buchung, die auf den Korrekturentwurf zeigt, bleibt ein Fehler.
            $repoint($laborOf($report['id']), $laborOf($correction['id']));
            $errors = $verify();
            $this->assertSame(1, count($errors), 'Buchung aus Korrekturentwurf erkannt.');
            $this->assertSame('Zeitbuchung aus einem Korrekturentwurf oder einer ersetzten Rapportfassung', $errors[0]['message']);
            $this->assertSame(['Korrekturentwurf zu ' . $report['reportNumber']], $errors[0]['references']);
            $repoint($laborOf($correction['id']), $laborOf($report['id']));

            // Nach dem Einreichen ersetzt die Korrektur das Original; dessen Buchung entfällt.
            $service->submit($saved['id'], ['version' => $saved['version']], $technician);
            $this->assertSame(0, $bookings($report['id']));
            $this->assertSame(1, $bookings($correction['id']));
            $this->assertSame([], $verify(), 'Gültige Korrektur und ersetzte Fassung sind konsistent.');

            // Eine Buchung auf der ersetzten Fassung bleibt ein Fehler.
            $repoint($laborOf($correction['id']), $laborOf($report['id']));
            $errors = $verify();
            $this->assertSame(1, count($errors), 'Buchung aus ersetzter Fassung erkannt.');
            $this->assertSame([$report['reportNumber']], $errors[0]['references']);
        });
    }

    private function submittedReport(WorkReportService $service, string $orderId, array $actor, string $employee, string $laborItem): array
    {
        $draft = $service->create(['orderId' => $orderId, 'workDate' => '2026-11-12'], $actor);
        $saved = $this->saveProof($service, $draft, [
            'description' => 'Regiearbeiten',
            'labor' => [['employeeId' => $employee, 'hours' => '3.5', 'laborItemId' => $laborItem]],
            'materials' => [['quantity' => '1', 'unit' => 'Stk.', 'description' => 'Temperaturfühler']],
        ], $actor);
        return $service->submit($saved['id'], ['version' => $saved['version']], $actor);
    }

    /** @param array<string,mixed> $report @param array<string,mixed> $changes @param array<string,mixed> $actor @return array<string,mixed> */
    private function saveProof(WorkReportService $service, array $report, array $changes, array $actor): array
    {
        return $service->update($report['id'], [
            'version' => $report['version'],
            'workDate' => $report['workDate'],
            'workDateTo' => '',
            'contactPerson' => '',
            'description' => '',
            'notes' => '',
            'labor' => [],
            'materials' => [],
            ...$changes,
        ], $actor);
    }

    /** @param callable(array<string,mixed>):void $test */
    private function withEnvironment(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-work-reports-' . bin2hex(random_bytes(6));
        mkdir($tmp, 0770, true);
        try {
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate(); self::useReleasedOrderVisibility($pdo);
            $now = '2026-11-12T08:00:00Z';
            $customer = Uuid::v4();
            self::insertCustomer($pdo, ['id' => $customer, 'customer_number' => 'K1', 'customer_type' => 'company', 'company_name' => 'Matzko-Mack']);
            $laborItem = $this->costItem($pdo, 'Monteurstunde', 'labor', 'h', '50.0000', '70.00', $now);
            $materialItem = $this->costItem($pdo, 'Temperaturfühler PT1000', 'material', 'Stk.', '30.0000', '40.00', $now);
            $anna = Uuid::v4();
            $pdo->prepare("INSERT INTO employees(id,display_name,hourly_cost_rate,active,created_at,updated_at) VALUES(:id,'Anna Monteur','40.0000',1,:now,:now)")
                ->execute(['id' => $anna, 'now' => $now]);

            $offers = new OfferRepository($pdo);
            $validator = new OfferValidator();
            $calculator = new OfferCalculator(new PriceCalculator());
            $numbers = new NumberRangeRepository($pdo);
            $offerService = new OfferService($pdo, new ObjectLookupRepository($pdo), $offers, new OfferJsonStore($tmp . '/offers', $validator), $calculator, $numbers,
                new OfferPdfService($pdo, new DocumentSettingsRepository($pdo), $validator, $calculator));
            $orders = new OrderService($pdo, new OrderRepository($pdo), $offers, $offerService, $numbers);

            $offerId = $offerService->createDraft(null, 'Wartung', $customer);
            $loaded = $offerService->loadDraft($offerId);
            $document = $loaded['offer'];
            $document['nodes'] = [['id' => Uuid::v4(), 'type' => 'position', 'positionType' => 'normal', 'shortText' => 'Wartung', 'longText' => '',
                'quantity' => '1.000', 'unit' => 'psch', 'manualUnitPrice' => '100.00', 'components' => []]];
            $etag = $offerService->saveDraft($offerId, $document, $loaded['etag']);
            $offerService->submitOffer($offerId, $etag, null, '2026-11-10', true);
            $offerService->changeStatus($offerId, 'submitted', 'commissioned');

            $test([
                'pdo' => $pdo,
                'customer' => $customer,
                'service' => new WorkReportService($pdo, new WorkReportRepository($pdo), new OrderRepository($pdo), $numbers, new PriceCalculator(), null, $orders),
                'orders' => $orders,
                'regie' => $orders->createRegie(['customerId' => $customer, 'title' => 'Störung Heizung', 'orderDate' => '2026-11-12']),
                'offerOrder' => $orders->createFromOffer($offerId),
                'office' => $this->user($pdo, 'office', $now),
                'technician' => $this->user($pdo, 'technician', $now),
                'colleague' => $this->user($pdo, 'technician', $now),
                'labor' => $laborItem,
                'material' => $materialItem,
                'anna' => $anna,
            ]);
        } finally {
            $this->remove($tmp);
        }
    }

    private function costItem(PDO $pdo, string $name, string $type, string $unit, string $cost, string $markup, string $now): string
    {
        $id = Uuid::v4();
        $pdo->prepare('INSERT INTO cost_items(id,name,calculation_type,unit,cost_price,markup_percent,created_at,updated_at) VALUES(:id,:name,:type,:unit,:cost,:markup,:now,:now)')
            ->execute(['id' => $id, 'name' => $name, 'type' => $type, 'unit' => $unit, 'cost' => $cost, 'markup' => $markup, 'now' => $now]);
        return $id;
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
