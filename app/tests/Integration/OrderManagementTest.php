<?php
declare(strict_types=1);
namespace App\Tests\Integration;
use App\Application\OfferPdfService;use App\Application\OfferService;use App\Application\OrderService;use App\Domain\Calculation\PriceCalculator;use App\Domain\Offer\OfferCalculator;use App\Domain\Offer\OfferValidator;use App\Domain\Order\OrderValidationException;use App\Infrastructure\Database\ConnectionFactory;use App\Infrastructure\Database\Migrator;use App\Infrastructure\Persistence\DocumentSettingsRepository;use App\Infrastructure\Persistence\NumberRangeRepository;use App\Infrastructure\Persistence\OfferJsonStore;use App\Infrastructure\Persistence\OfferRepository;use App\Infrastructure\Persistence\OrderRepository;use App\Infrastructure\Persistence\ProjectRepository;use App\Support\Clock;use App\Support\Uuid;use App\Tests\TestCase;use PDO;
final class OrderManagementTest extends TestCase
{
 public function testOfferAndDirectOrdersOptionalProjectsAndStatusHistory():void
 {
  $root=dirname(__DIR__,2);$tmp=sys_get_temp_dir().'/calight-orders-'.bin2hex(random_bytes(6));mkdir($tmp,0770,true);
  try{
   $pdo=ConnectionFactory::create($tmp.'/db.sqlite');(new Migrator($pdo,$root.'/migrations'))->migrate();$now=Clock::now();$user=Uuid::v4();$customer=Uuid::v4();$foreignCustomer=Uuid::v4();
   $pdo->prepare("INSERT INTO users(id,username,password_hash,display_name,role,created_at,updated_at) VALUES(:id,'office','x','Büro','office',:now,:now)")->execute(['id'=>$user,'now'=>$now]);
   $customers=$pdo->prepare("INSERT INTO customers(id,customer_number,customer_type,company_name,created_at,updated_at) VALUES(:id,:number,'company',:name,:now,:now)");
   $customers->execute(['id'=>$customer,'number'=>'10003','name'=>'Kunde','now'=>$now]);$customers->execute(['id'=>$foreignCustomer,'number'=>'10004','name'=>'Fremdkunde','now'=>$now]);
   // Objekte sind kundenunabhängig (Migration 0055).
   $projectA=$this->project($pdo,'PR-A','Objekt A',$now);$projectB=$this->project($pdo,'PR-B','Objekt B',$now);$archivedProject=$this->project($pdo,'PR-X','Archiviertes Objekt',$now,'archived');
   $offers=new OfferRepository($pdo);$projects=new ProjectRepository($pdo);$validator=new OfferValidator();$calculator=new OfferCalculator(new PriceCalculator());$numbers=new NumberRangeRepository($pdo);
   $offerService=new OfferService($pdo,$projects,$offers,new OfferJsonStore($tmp.'/offers',$validator),$calculator,$numbers,new OfferPdfService($pdo,new DocumentSettingsRepository($pdo),$validator,$calculator));
   $offerId=$offerService->createDraft($projectA,'Projektangebot',$customer);$loaded=$offerService->loadDraft($offerId);$document=$loaded['offer'];$document['nodes']=[['id'=>Uuid::v4(),'type'=>'position','positionType'=>'normal','workStatus'=>'done','shortText'=>'Leistung','longText'=>'','quantity'=>'1.000','unit'=>'Stk.','manualUnitPrice'=>'100.00','components'=>[]]];
   $etag=$offerService->saveDraft($offerId,$document,$loaded['etag']);$offerService->submitOffer($offerId,$etag,null,'2026-11-09',true);$offerService->changeStatus($offerId,'submitted','commissioned');
   $orders=new OrderService($pdo,new OrderRepository($pdo),$offers,$offerService,$numbers);$offerOrder=$orders->createFromOffer($offerId);$basisBefore=$offerOrder['basis'];$offerBefore=$offerService->loadDraft($offerId)['offer'];
   $dailyReport=Uuid::v4();$workReport=Uuid::v4();
   $pdo->prepare("INSERT INTO daily_reports(id,customer_id,project_id,order_id,report_date,activities,created_by_user_id,created_at,updated_at) VALUES(:id,:customer,:project,:order,'2026-11-09','Bestand',:user,:now,:now)")->execute(['id'=>$dailyReport,'customer'=>$customer,'project'=>$projectA,'order'=>$offerOrder['id'],'user'=>$user,'now'=>$now]);
   $pdo->prepare("INSERT INTO work_reports(id,customer_id,project_id,order_id,work_date,description,created_by_user_id,created_at,updated_at) VALUES(:id,:customer,:project,:order,'2026-11-09','Bestand',:user,:now,:now)")->execute(['id'=>$workReport,'customer'=>$customer,'project'=>$projectA,'order'=>$offerOrder['id'],'user'=>$user,'now'=>$now]);
   $updated=$orders->updateDetails($offerOrder['id'],['title'=>'Geänderte Bezeichnung','description'=>'Interne Auftragsbeschreibung','projectId'=>$projectB,'expectedUpdatedAt'=>$offerOrder['updatedAt']],['id'=>$user]);
   $this->assertSame($projectB,$updated['projectId']);$this->assertSame($basisBefore,$updated['basis']);$this->assertSame($offerBefore,$offerService->loadDraft($offerId)['offer']);
   $this->assertSame($projectA,$pdo->query("SELECT project_id FROM daily_reports WHERE id=".$pdo->quote($dailyReport))->fetchColumn());$this->assertSame($projectA,$pdo->query("SELECT project_id FROM work_reports WHERE id=".$pdo->quote($workReport))->fetchColumn());
   $removed=$orders->updateDetails($offerOrder['id'],['title'=>$updated['title'],'description'=>$updated['description'],'projectId'=>'','expectedUpdatedAt'=>$updated['updatedAt']],['id'=>$user]);
   $this->assertSame(null,$removed['projectId']);$this->assertSame(2,count($removed['projectHistory']));$this->assertSame([$projectB,null,$user],[$removed['projectHistory'][0]['previous_project_id'],$removed['projectHistory'][0]['new_project_id'],$removed['projectHistory'][0]['changed_by_user_id']]);
   // Neue Zuordnung nur zu aktiven, vorhandenen Objekten.
   $this->assertThrows(OrderValidationException::class,fn()=>$orders->updateDetails($offerOrder['id'],['title'=>$removed['title'],'projectId'=>$archivedProject,'expectedUpdatedAt'=>$removed['updatedAt']],['id'=>$user]));
   $this->assertThrows(OrderValidationException::class,fn()=>$orders->updateDetails($offerOrder['id'],['title'=>$removed['title'],'projectId'=>Uuid::v4(),'expectedUpdatedAt'=>$removed['updatedAt']],['id'=>$user]));
   $this->assertThrows(OrderValidationException::class,fn()=>$orders->createRegie(['customerId'=>$customer,'projectId'=>$archivedProject,'title'=>'Archiviert','orderDate'=>'2026-11-09']));
   $this->assertThrows(OrderValidationException::class,fn()=>$orders->updateDetails($offerOrder['id'],['title'=>'Veraltet','projectId'=>'','expectedUpdatedAt'=>$offerOrder['updatedAt']],['id'=>$user]));
   $regie=$orders->createRegie(['customerId'=>$customer,'projectId'=>'','title'=>'Störung','orderDate'=>'2026-11-09']);$regie=$orders->updateDetails($regie['id'],['title'=>$regie['title'],'projectId'=>$projectA,'expectedUpdatedAt'=>$regie['updatedAt']],['id'=>$user]);$this->assertSame($projectA,$regie['projectId']);
   $changed=$orders->changeStatus($regie['id'],'open','in_progress');$this->assertSame('in_progress',$changed['status']);$this->assertTrue(count($changed['history'])>=2);
   // Aufträge und Angebote verschiedener Kunden am selben Objekt; jeder Vorgang behält seinen Kunden.
   $foreignRegie=$orders->createRegie(['customerId'=>$foreignCustomer,'projectId'=>$projectA,'title'=>'Wartung Fremdkunde','orderDate'=>'2026-11-10']);
   $this->assertSame([$projectA,$foreignCustomer],[$foreignRegie['projectId'],$foreignRegie['customerId']]);
   $foreignOffer=$offerService->createDraft($projectA,'Angebot Fremdkunde',$foreignCustomer);
   $this->assertSame([$projectA,$foreignCustomer],[$offerService->loadDraft($foreignOffer)['offer']['projectId'],$offerService->loadDraft($foreignOffer)['offer']['customerId']]);
   $onObject=$orders->forProject($projectA,['id'=>$user,'role'=>'office']);
   $this->assertSame([$customer,$foreignCustomer],[array_values(array_filter($onObject,fn($o)=>$o['id']===$regie['id']))[0]['customerId'],array_values(array_filter($onObject,fn($o)=>$o['id']===$foreignRegie['id']))[0]['customerId']]);
   $this->assertTrue(!array_key_exists('contractNetTotal',$onObject[0])&&!array_key_exists('originalNetTotal',$onObject[0]),'Objektübersicht ohne verkaufsseitige Werte.');
   $this->assertSame(2,count(array_filter($offerService->overview($projectA),fn($o)=>in_array($o['customerId'],[$customer,$foreignCustomer],true))));
   // Ein archiviertes aktuelles Objekt bleibt bei unveränderter Zuordnung erhalten (keine erzwungene Änderung).
   $pdo->prepare("UPDATE projects SET status='archived' WHERE id=:id")->execute(['id'=>$projectA]);
   $kept=$orders->updateDetails($regie['id'],['title'=>'Störung behoben','projectId'=>$projectA,'expectedUpdatedAt'=>$changed['updatedAt']],['id'=>$user]);
   $this->assertSame($projectA,$kept['projectId']);
   $this->assertSame(1,count($kept['projectHistory']),'Unveränderte Zuordnung erzeugt keinen Verlaufseintrag.');
   // Neue Angebote nur für aktive Objekte.
   $this->assertThrows(\App\Domain\Offer\OfferValidationException::class,fn()=>$offerService->createDraft($projectA,'Archiviertes Objekt',$customer));
   // Angebotsaufträge übernehmen das Objekt des Angebots auch dann, wenn es inzwischen archiviert ist;
   // ein späterer Objektwechsel am Auftrag verändert das Angebot nicht.
   $secondOffer=$offerService->createDraft($projectB,'Zweites Angebot',$foreignCustomer);$loaded=$offerService->loadDraft($secondOffer);$document=$loaded['offer'];$document['nodes']=[['id'=>Uuid::v4(),'type'=>'position','positionType'=>'normal','workStatus'=>'done','shortText'=>'Leistung','longText'=>'','quantity'=>'1.000','unit'=>'Stk.','manualUnitPrice'=>'50.00','components'=>[]]];
   $etag=$offerService->saveDraft($secondOffer,$document,$loaded['etag']);$offerService->submitOffer($secondOffer,$etag,null,'2026-11-10',true);$offerService->changeStatus($secondOffer,'submitted','commissioned');
   $pdo->prepare("UPDATE projects SET status='archived' WHERE id=:id")->execute(['id'=>$projectB]);
   $secondOrder=$orders->createFromOffer($secondOffer);
   $this->assertSame([$projectB,$foreignCustomer],[$secondOrder['projectId'],$secondOrder['customerId']]);
   $pdo->prepare("UPDATE projects SET status='active' WHERE id=:id")->execute(['id'=>$projectA]);
   $offerSnapshot=$offerService->loadDraft($secondOffer);
   $moved=$orders->updateDetails($secondOrder['id'],['title'=>$secondOrder['title'],'projectId'=>$projectA,'expectedUpdatedAt'=>$secondOrder['updatedAt']],['id'=>$user]);
   $this->assertSame([$projectA,$secondOrder['basis']],[$moved['projectId'],$moved['basis']]);
   $this->assertSame([$projectB,$offerSnapshot['offer']],[$offerService->loadDraft($secondOffer)['metadata']['project_id'],$offerService->loadDraft($secondOffer)['offer']],'Angebot und Snapshot bleiben unverändert.');
  }finally{$this->remove($tmp);}
 }
 private function project(PDO $pdo,string $number,string $name,string $now,string $status='active'):string{$id=Uuid::v4();$pdo->prepare("INSERT INTO projects(id,project_number,name,status,created_at,updated_at) VALUES(:id,:number,:name,:status,:now,:now)")->execute(['id'=>$id,'number'=>$number,'name'=>$name,'status'=>$status,'now'=>$now]);return$id;}
 private function remove(string $path):void{if(!is_dir($path))return;foreach(scandir($path)?:[] as $item){if($item==='.'||$item==='..')continue;$child=$path.'/'.$item;is_dir($child)?$this->remove($child):unlink($child);}rmdir($path);}
}
