<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\DailyReportPdfService;
use App\Application\DailyReportService;
use App\Application\MaterialRequestService;
use App\Application\EmployeeService;
use App\Domain\DailyReportValidationException;
use App\Http\AccessDeniedException;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\AttachmentStore;
use App\Infrastructure\Persistence\DailyReportRepository;
use App\Infrastructure\Persistence\DocumentRepository;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use App\Infrastructure\Persistence\MaterialRequestRepository;
use App\Infrastructure\Persistence\EmployeeRepository;
use App\Infrastructure\Persistence\OrderRepository;
use App\Infrastructure\Persistence\UserRepository;
use App\Support\Clock;
use App\Support\Uuid;
use App\Tests\TestCase;

final class DailyReportTest extends TestCase
{
    public function testEmployeeLinkTimeSnapshotStableTargetsAndExactTotals():void
    {
        [$pdo,$tmp,$ids]=$this->fixture();
        try{
            $employees=new EmployeeRepository($pdo);$employeeService=new EmployeeService($employees,new UserRepository($pdo));
            $employee=$employeeService->save(null,['displayName'=>'Monteur Max','personnelNumber'=>'M-7','userId'=>$ids['technician'],'hourlyCostRate'=>'42.3333','active'=>true]);
            $service=new DailyReportService($pdo,new DailyReportRepository($pdo),$employees,new OrderRepository($pdo));$office=['id'=>$ids['office'],'role'=>'office'];
            // Keine Positionszuordnung je Zeile mehr: alle Stunden folgen dem Kostenziel des Berichts.
            $report=$service->create(['orderId'=>$ids['order'],'reportDate'=>'2026-11-10','title'=>'Montage','activities'=>'Verteiler montiert','entries'=>[['employeeId'=>$employee['id'],'durationHours'=>'1.500','targetKey'=>'order:'.$ids['order'].':position-1']]],$office);
            $this->assertSame('order',(string)$pdo->query('SELECT target_kind FROM daily_report_time_entries')->fetchColumn(),'Positionsangabe wird ignoriert.');
            $this->assertTrue(!array_key_exists('targets',$report)&&!array_key_exists('targetKey',$report['entries'][0]));
            $this->assertSame('42.3333',$report['entries'][0]['hourly_cost_rate_snapshot']);$this->assertSame('63.50',$report['entries'][0]['labor_cost']);
            $employeeService->save($employee['id'],['displayName'=>'Monteur Max','personnelNumber'=>'M-7','userId'=>$ids['technician'],'hourlyCostRate'=>'50.0000','active'=>true]);
            $entry=$report['entries'][0];$updated=$service->update($report['id'],['version'=>$report['version'],'reportDate'=>'2026-11-10','title'=>'Montage','activities'=>'Verteiler fertig','entries'=>[['id'=>$entry['id'],'employeeId'=>$employee['id'],'workDate'=>'2026-11-10','durationHours'=>'2.000','targetKey'=>'order']]],$office);
            $this->assertSame('42.3333',$updated['entries'][0]['hourly_cost_rate_snapshot']);$this->assertSame('84.67',$updated['entries'][0]['labor_cost']);$this->assertSame(['hours'=>'2.000','costs'=>'84.67','costsComplete'=>true],$service->orderTotals($ids['order']));
            $officeOverview=$service->overview($office);$this->assertSame('84.67',$officeOverview[0]['total_labor_cost']);
            $technicianOverview=$service->overview(['id'=>$ids['technician'],'role'=>'technician']);$this->assertTrue(!isset($technicianOverview[0]['total_labor_cost']));
            $duplicateEntry=$updated['entries'][0];$this->assertThrows(DailyReportValidationException::class,fn()=>$service->update($report['id'],['version'=>$updated['version'],'reportDate'=>'2026-11-10','title'=>'Montage','activities'=>'Doppelte Zeile','entries'=>[['id'=>$duplicateEntry['id'],'employeeId'=>$employee['id'],'durationHours'=>'1.000','targetKey'=>'order'],['id'=>$duplicateEntry['id'],'employeeId'=>$employee['id'],'durationHours'=>'1.000','targetKey'=>'order']]],$office));
            $this->assertThrows(DailyReportValidationException::class,fn()=>$service->update($report['id'],['version'=>$report['version'],'reportDate'=>'2026-11-10','title'=>'Veraltet','activities'=>'Veralteter Stand','entries'=>[]],$office));
            $shell=$service->create(['orderId'=>$ids['order'],'reportDate'=>'2026-11-10','title'=>'Grunddaten','activities'=>'','entries'=>[]],$office);$this->assertSame('',$shell['activities']);
            $this->assertThrows(DailyReportValidationException::class,fn()=>$service->update($shell['id'],['version'=>$shell['version'],'reportDate'=>'2026-11-10','title'=>'Grunddaten','activities'=>'','entries'=>[]],$office));
        }finally{$this->remove($tmp);}
    }

    public function testMissingCostRateIsShownAsUnknownNeverAsZero():void
    {
        [$pdo,$tmp,$ids]=$this->fixture();
        try{
            $employees=new EmployeeRepository($pdo);$employeeService=new EmployeeService($employees,new UserRepository($pdo));
            // DATA-008: Kostensatz darf leer bleiben (= nicht hinterlegt) – kein Pflichtfeld, kein stilles 0,00.
            $without=$employeeService->save(null,['displayName'=>'Neu ohne Satz','personnelNumber'=>'M-8','hourlyCostRate'=>'','active'=>true]);
            $with=$employeeService->save(null,['displayName'=>'Mit Satz','personnelNumber'=>'M-9','hourlyCostRate'=>'40.0000','active'=>true]);
            $service=new DailyReportService($pdo,new DailyReportRepository($pdo),$employees,new OrderRepository($pdo));$office=['id'=>$ids['office'],'role'=>'office'];
            $report=$service->create(['orderId'=>$ids['order'],'reportDate'=>'2026-11-10','title'=>'Montage','activities'=>'Kabel gezogen','entries'=>[
                ['employeeId'=>$without['id'],'durationHours'=>'2.000'],['employeeId'=>$with['id'],'durationHours'=>'1.000']]],$office);
            $rows=array_column($report['entries'],null,'employee_id');
            $this->assertSame(['',''],[$rows[$without['id']]['hourly_cost_rate_snapshot'],$rows[$without['id']]['labor_cost']],'Unbekannt statt 0,00.');
            $this->assertSame('40.00',$rows[$with['id']]['labor_cost']);
            $this->assertSame(['hours'=>'3.000','costs'=>'40.00','costsComplete'=>false],$service->orderTotals($ids['order']),'Summe nur aus bekannten Sätzen, als unvollständig markiert.');
            $overview=$service->overview($office)[0];
            $this->assertSame(['40.00',false],[$overview['total_labor_cost'],$overview['labor_costs_complete']]);
            $tech=$service->overview(['id'=>$ids['technician'],'role'=>'technician']);
            $this->assertTrue($tech===[]||!array_key_exists('labor_costs_complete',$tech[0]),'Monteure sehen keine Kosteninformationen.');
            // Nachträglich hinterlegter Satz ändert den Snapshot bestehender Zeilen nicht.
            $employeeService->save($without['id'],['displayName'=>'Neu ohne Satz','personnelNumber'=>'M-8','hourlyCostRate'=>'45.0000','active'=>true]);
            $this->assertSame(false,$service->orderTotals($ids['order'])['costsComplete']);
        }finally{$this->remove($tmp);}
    }

    public function testTechnicianCanOnlyBookOwnTimeOnReleasedOrderAndCannotEditForeignReport():void
    {
        [$pdo,$tmp,$ids]=$this->fixture();
        try{
            $employees=new EmployeeRepository($pdo);$employeeService=new EmployeeService($employees,new UserRepository($pdo));$own=$employeeService->save(null,['displayName'=>'Techniker','userId'=>$ids['technician'],'hourlyCostRate'=>'30','active'=>true]);$other=$employeeService->save(null,['displayName'=>'Kollege','hourlyCostRate'=>'35','active'=>true]);
            $service=new DailyReportService($pdo,new DailyReportRepository($pdo),$employees,new OrderRepository($pdo));$office=['id'=>$ids['office'],'role'=>'office'];$tech=['id'=>$ids['technician'],'role'=>'technician'];
            $foreign=$service->create(['orderId'=>$ids['order'],'reportDate'=>'2026-11-10','activities'=>'Bürobericht','entries'=>[['employeeId'=>$other['id'],'durationHours'=>'1','targetKey'=>'order']]],$office);
            $this->assertThrows(AccessDeniedException::class,fn()=>$service->update($foreign['id'],['version'=>$foreign['version'],'reportDate'=>'2026-11-10','activities'=>'Manipuliert','entries'=>[]],$tech));
            $this->assertThrows(AccessDeniedException::class,fn()=>$service->create(['orderId'=>$ids['order'],'reportDate'=>'2026-11-10','activities'=>'Falsche Person','entries'=>[['employeeId'=>$other['id'],'durationHours'=>'1','targetKey'=>'order']]],$tech));
            $ownReport=$service->create(['orderId'=>$ids['order'],'reportDate'=>'2026-11-10','activities'=>'Eigene Zeit','entries'=>[['employeeId'=>$own['id'],'durationHours'=>'1','targetKey'=>'order']]],$tech);$this->assertTrue($ownReport['canEdit']);$this->assertTrue(!isset($ownReport['entries'][0]['labor_cost']));
            $pdo->prepare("UPDATE orders SET status='open' WHERE id=:id")->execute(['id'=>$ids['order']]);$this->assertThrows(AccessDeniedException::class,fn()=>$service->assertOrderReadable($ids['order'],$tech));
        }finally{$this->remove($tmp);}
    }

    public function testReportsWithoutOrderAreValidAndLaterAssignmentDoesNotCreateOrderCosts(): void
    {
        [$pdo, $tmp, $ids] = $this->fixture();
        try {
            $now = Clock::now();
            $employees = new EmployeeRepository($pdo);
            $own = (new EmployeeService($employees, new UserRepository($pdo)))->save(null, ['displayName' => 'Techniker', 'userId' => $ids['technician'], 'hourlyCostRate' => '30', 'active' => true]);
            $repository = new DailyReportRepository($pdo);
            $service = new DailyReportService($pdo, $repository, $employees, new OrderRepository($pdo), new AttachmentStore($tmp . '/documents'));
            $office = ['id' => $ids['office'], 'role' => 'office'];
            $tech = ['id' => $ids['technician'], 'role' => 'technician'];
            $colleagueId = Uuid::v4();
            $pdo->prepare("INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES(:id,'kollege','hash','Kollege','technician',1,:now,:now)")->execute(['id' => $colleagueId, 'now' => $now]);
            $colleague = ['id' => $colleagueId, 'role' => 'technician'];
            $otherCustomer = Uuid::v4();
            self::insertCustomer($pdo, ['id' => $otherCustomer, 'customer_number' => '10004', 'customer_type' => 'company', 'company_name' => 'Fremd', 'active' => 1]);
            $project = Uuid::v4();
            $archivedProject = Uuid::v4();
            // Objekte sind kundenunabhängig (Migration 0055).
            $insertProject = $pdo->prepare("INSERT INTO projects(id,project_number,name,status,created_at,updated_at) VALUES(:id,:number,:name,:status,:now,:now)");
            $insertProject->execute(['id' => $project, 'number' => 'P1', 'name' => 'Neubau Halle', 'status' => 'active', 'now' => $now]);
            $insertProject->execute(['id' => $archivedProject, 'number' => 'P2', 'name' => 'Altobjekt', 'status' => 'archived', 'now' => $now]);
            $entry = ['employeeId' => $own['id'], 'durationHours' => '2', 'targetKey' => 'order', 'description' => 'Besichtigung'];
            $base = ['reportDate' => '2026-11-12', 'title' => 'Besichtigung vor Angebot', 'activities' => 'Bestandsaufnahme Verteilung', 'entries' => [$entry]];

            // Kunde und Objekt optional und voneinander unabhängig; nur aktive Objekte; Auftrag zum Kunden und zum Objekt.
            $this->assertThrows(DailyReportValidationException::class, fn () => $service->create(['projectId' => $archivedProject] + $base, $tech), 'Archiviertes Objekt.');
            $this->assertThrows(DailyReportValidationException::class, fn () => $service->create(['customerId' => $ids['customer'], 'projectId' => Uuid::v4()] + $base, $tech), 'Unbekanntes Objekt.');
            $objectOnly = $service->create(['projectId' => $project] + $base, $tech);
            $this->assertSame([null, $project, null], [$objectOnly['customer_id'], $objectOnly['project_id'], $objectOnly['order_id']], 'Objekt ohne Kunde.');
            $service->delete($objectOnly['id'], (int) $objectOnly['version'], $tech);
            $foreignObject = $service->create(['customerId' => $otherCustomer, 'projectId' => $project] + $base, $office);
            $this->assertSame([$otherCustomer, $project], [$foreignObject['customer_id'], $foreignObject['project_id']], 'Objekt mit beliebigem Kunden.');
            $service->delete($foreignObject['id'], (int) $foreignObject['version'], $office);
            $reference = $service->referenceData($tech);
            $this->assertSame(['id', 'projectNumber', 'name'], array_keys($reference['projects'][0]), 'Monteure erhalten nur Nummer und Name der Objekte.');
            $this->assertSame([$project], array_column($reference['projects'], 'id'), 'Nur aktive Objekte.');
            $this->assertThrows(DailyReportValidationException::class, fn () => $service->create(['customerId' => $otherCustomer, 'orderId' => $ids['order']] + $base, $office));
            $this->assertThrows(DailyReportValidationException::class, fn () => $service->create(['orderId' => $ids['order'], 'projectId' => $project] + $base, $office), 'Projekt passt nicht zum Auftrag.');
            $reference = $service->referenceData($tech);
            $this->assertSame(['id', 'customerNumber', 'name'], array_keys($reference['customers'][0]), 'Monteure erhalten nur Nummer und Name der Kunden.');

            // Ohne Auftrag – ohne künstlichen Auftrag, dauerhaft gültig.
            $ordersBefore = (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();
            $report = $service->create(['customerId' => $ids['customer'], 'projectId' => $project] + $base, $tech);
            $this->assertSame([null, $ids['customer'], $project, false], [$report['order_id'], $report['customer_id'], $report['project_id'], $report['labor_counts_for_order']]);
            $this->assertSame('draft', $report['status']);
            $this->assertSame('2.000', $report['entries'][0]['duration_hours'], 'Mitarbeiterzeiten ohne Auftrag.');
            $this->assertSame($ordersBefore, (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn());
            $this->assertTrue(!$report['canAssignOrder'], 'Monteure ordnen nicht zu.');
            $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM time_entries WHERE source_kind = 'daily_report' AND order_id IS NULL")->fetchColumn(), 'Stunden ohne Auftrag in der Zeiterfassung.');
            $updated = $service->update($report['id'], ['version' => $report['version'], 'reportDate' => '2026-11-12', 'title' => 'Besichtigung', 'activities' => 'Bestandsaufnahme ergänzt', 'entries' => [$entry]], $tech);
            $this->assertSame(null, $updated['order_id']);

            // Mit Auftrag: Kunde (und Objekt) aus dem Auftrag; Stunden zählen wie bisher.
            $withOrder = $service->create(['orderId' => $ids['order']] + $base, $tech);
            $this->assertSame([$ids['customer'], true], [$withOrder['customer_id'], $withOrder['labor_counts_for_order']]);
            $this->assertSame('2.000', $service->orderTotals($ids['order'])['hours'], 'Nur der Bericht mit Auftrag zählt.');

            // Sichtbarkeit: fremde Berichte ohne Auftrag sieht ein Kollege nie.
            $this->assertThrows(AccessDeniedException::class, fn () => $service->detail($report['id'], $colleague));
            $this->assertSame(1, $service->page([], $colleague)['total'], 'Nur der Bericht des freigegebenen Auftrags.');
            $this->assertSame(2, $service->page([], $tech)['total']);
            $this->assertSame(1, $service->page(['assignment' => 'without_order'], $office)['total']);
            $this->assertSame(1, $service->page(['project' => $project], $office)['total']);
            $this->assertSame(2, $service->page(['customer' => $ids['customer']], $office)['total']);
            $this->assertSame(1, $service->page(['q' => 'Neubau'], $office)['total'], 'Suche nach Objekt.');

            // PDF ohne Auftragsnummer, mit Objekt.
            $pdf = (new DailyReportPdfService($service, new DocumentSettingsRepository($pdo)))->pdf($report['id'], $tech)['pdf'];
            $this->assertTrue(!str_contains($pdf, '(Auftrag) Tj') && str_contains($pdf, '(Objekt) Tj') && str_contains($pdf, '(Kundennummer) Tj'));
            $this->assertTrue(str_contains((new DailyReportPdfService($service, new DocumentSettingsRepository($pdo)))->pdf($withOrder['id'], $office)['pdf'], '(Auftrag) Tj'));

            // Materialanforderung ohne Auftrag: Kunde aus dem Bericht, kein Auftrag wird erzeugt.
            $materials = new MaterialRequestService(new MaterialRequestRepository($pdo), new OrderRepository($pdo), $repository);
            $request = $materials->create(['dailyReportId' => $report['id'], 'description' => 'Kabel NYM 3x1,5'], $tech);
            $this->assertSame([null, $ids['customer']], [$request['orderId'], $request['customerId']]);
            $this->assertThrows(AccessDeniedException::class, fn () => $materials->create(['dailyReportId' => $report['id'], 'description' => 'x'], $colleague));
            $this->assertThrows(AccessDeniedException::class, fn () => $materials->detail($request['id'], $colleague));
            $this->assertSame(1, $materials->page(['customer' => $ids['customer']], $office)['total']);
            $this->assertSame($ordersBefore, (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn());

            // Anhänge und Dokumentenzugriff ohne Auftrag.
            $file = $tmp . '/foto.png';
            file_put_contents($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
            $attachment = $service->addAttachment($report['id'], $file, 'foto.png', $tech);
            $this->assertSame('image/png', $service->attachmentFile($report['id'], $attachment['id'], $office)['mimeType']);
            $this->assertThrows(AccessDeniedException::class, fn () => $service->attachmentFile($report['id'], $attachment['id'], $colleague));
            $documents = array_values(array_filter((new DocumentRepository($pdo))->dailyReports(), static fn (array $row): bool => $row['id'] === $report['id']));
            $this->assertSame([$ids['customer'], $project, null], [$documents[0]['customer_id'], $documents[0]['project_id'], $documents[0]['order_id']], 'Bericht erscheint in der Dokumentenübersicht.');

            // Nachträgliche Zuordnung: nur Büro, nur Aufträge desselben Kunden; organisatorisch.
            $foreignOrder = Uuid::v4();
            $pdo->prepare("INSERT INTO orders(id,order_number,customer_id,order_type,title,order_date,status,created_at,updated_at) VALUES(:id,'AU9',:customer,'regie','Fremd','2026-11-10','in_progress',:now,:now)")
                ->execute(['id' => $foreignOrder, 'customer' => $otherCustomer, 'now' => $now]);
            $current = $service->detail($report['id'], $office);
            $this->assertTrue($current['canAssignOrder']);
            $this->assertThrows(AccessDeniedException::class, fn () => $service->assignOrder($report['id'], ['version' => $current['version'], 'orderId' => $ids['order']], $tech));
            $this->assertThrows(DailyReportValidationException::class, fn () => $service->assignOrder($report['id'], ['version' => $current['version'], 'orderId' => $foreignOrder], $office));
            $this->assertThrows(DailyReportValidationException::class, fn () => $service->assignOrder($report['id'], ['version' => $current['version'] - 1, 'orderId' => $ids['order']], $office));
            $entriesBefore = $pdo->query('SELECT id, duration_hours, labor_cost, hourly_cost_rate_snapshot, updated_at FROM daily_report_time_entries WHERE report_id = ' . $pdo->quote($report['id']))->fetchAll();
            $assigned = $service->assignOrder($report['id'], ['version' => $current['version'], 'orderId' => $ids['order']], $office);
            $this->assertSame([$ids['order'], 'Büro', true], [$assigned['order_id'], $assigned['order_assigned_by_name'], $assigned['labor_counts_for_order']], 'Stunden folgen dem Auftrag.');
            $this->assertSame([$report['created_at'], 'Bestandsaufnahme ergänzt', $project], [$assigned['created_at'], $assigned['activities'], $assigned['project_id']], 'Erstellungszeitpunkt, Tätigkeiten und Objekt bleiben.');
            $this->assertSame($entriesBefore, $pdo->query('SELECT id, duration_hours, labor_cost, hourly_cost_rate_snapshot, updated_at FROM daily_report_time_entries WHERE report_id = ' . $pdo->quote($report['id']))->fetchAll(), 'Zeiten unverändert.');
            $this->assertSame('4.000', $service->orderTotals($ids['order'])['hours'], 'Nach der Zuordnung zählen die Stunden zum Auftrag – ohne neue Buchung.');
            $this->assertSame(2, (int) $pdo->query("SELECT COUNT(*) FROM time_entries WHERE source_kind = 'daily_report'")->fetchColumn(), 'Kein Duplikat der Buchung.');
            $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM daily_reports WHERE id = ' . $pdo->quote($report['id']))->fetchColumn(), 'Kein Duplikat.');
            $this->assertThrows(DailyReportValidationException::class, fn () => $service->assignOrder($report['id'], ['version' => $assigned['version'], 'orderId' => $ids['order']], $office));
            $this->assertSame($report['id'], $service->detail($report['id'], $tech)['id'], 'Ersteller sieht seinen Bericht weiterhin.');

            // Falsche Zuordnung korrigieren: wieder ohne Auftrag – Stunden folgen.
            $removed = $service->assignOrder($report['id'], ['version' => $assigned['version'], 'orderId' => ''], $office);
            $this->assertSame([null, '2.000', 2], [$removed['order_id'], $service->orderTotals($ids['order'])['hours'], count($removed['orderEvents'])]);
        } finally {
            $this->remove($tmp);
        }
    }

    /** @return array{0:\PDO,1:string,2:array<string,string>} */
    private function fixture():array
    {
        $root=dirname(__DIR__,2);$tmp=sys_get_temp_dir().'/calight-reports-'.bin2hex(random_bytes(6));mkdir($tmp,0770,true);$pdo=ConnectionFactory::create($tmp.'/db.sqlite');(new Migrator($pdo,$root.'/migrations'))->migrate();self::useReleasedOrderVisibility($pdo);$now=Clock::now();$ids=['office'=>Uuid::v4(),'technician'=>Uuid::v4(),'customer'=>Uuid::v4(),'order'=>Uuid::v4(),'offer'=>Uuid::v4(),'addendum'=>Uuid::v4()];
        $u=$pdo->prepare('INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES(:id,:username,\'hash\',:name,:role,1,:now,:now)');$u->execute(['id'=>$ids['office'],'username'=>'office','name'=>'Büro','role'=>'office','now'=>$now]);$u->execute(['id'=>$ids['technician'],'username'=>'tech','name'=>'Techniker','role'=>'technician','now'=>$now]);
        self::insertCustomer($pdo, ['id' => $ids['customer'], 'customer_number' => '10003', 'customer_type' => 'company', 'company_name' => 'Kunde', 'active' => 1]);
        $basis=json_encode(['nodes'=>[['id'=>'title-1','type'=>'title','name'=>'Elektro','children'=>[['id'=>'position-1','type'=>'position','shortText'=>'Montage']]]]],JSON_THROW_ON_ERROR);$pdo->prepare("INSERT INTO orders(id,order_number,customer_id,order_type,title,order_date,status,basis_json,basis_sha256,created_at,updated_at) VALUES(:id,'AU1',:customer,'regie','Auftrag','2026-11-10','in_progress',:basis,'sha',:now,:now)")->execute(['id'=>$ids['order'],'customer'=>$ids['customer'],'basis'=>$basis,'now'=>$now]);
        $addBasis=json_encode(['nodes'=>[['id'=>'add-position','type'=>'position','shortText'=>'Nachtrag']]],JSON_THROW_ON_ERROR);$pdo->prepare("INSERT INTO offers(id,customer_id,storage_key,status,draft_relative_path,draft_etag,revision_root_id,document_type,order_id,created_at,updated_at) VALUES(:id,:customer,:id,'commissioned',:path,'etag',:id,'change_order',:order,:now,:now)")->execute(['id'=>$ids['offer'],'customer'=>$ids['customer'],'path'=>$ids['offer'].'.json','order'=>$ids['order'],'now'=>$now]);$pdo->prepare("INSERT INTO order_addenda(id,order_id,offer_revision_id,revision_root_id,basis_json,basis_sha256,net_total,accepted_at) VALUES(:id,:order,:offer,:offer,:basis,'sha','10.00',:now)")->execute(['id'=>$ids['addendum'],'order'=>$ids['order'],'offer'=>$ids['offer'],'basis'=>$addBasis,'now'=>$now]);return[$pdo,$tmp,$ids];
    }
    private function remove(string $path):void{if(!is_dir($path))return;foreach(scandir($path)?:[] as $item){if($item==='.'||$item==='..')continue;$child=$path.'/'.$item;is_dir($child)?$this->remove($child):unlink($child);}rmdir($path);}
}
