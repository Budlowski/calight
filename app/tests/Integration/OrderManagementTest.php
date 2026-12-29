<?php
declare(strict_types=1);
namespace App\Tests\Integration;
use App\Application\OfferPdfService;use App\Application\OfferService;use App\Application\OrderService;use App\Domain\Calculation\PriceCalculator;use App\Domain\Offer\OfferCalculator;use App\Domain\Offer\OfferValidator;use App\Domain\Order\OrderValidationException;use App\Infrastructure\Database\ConnectionFactory;use App\Infrastructure\Database\Migrator;use App\Infrastructure\Persistence\DocumentSettingsRepository;use App\Infrastructure\Persistence\NumberRangeRepository;use App\Infrastructure\Persistence\OfferJsonStore;use App\Infrastructure\Persistence\OfferRepository;use App\Infrastructure\Persistence\OrderRepository;use App\Infrastructure\Persistence\ObjectLookupRepository;use App\Support\Clock;use App\Support\Uuid;use App\Tests\TestCase;use PDO;
final class OrderManagementTest extends TestCase
{
 public function testOfferAndDirectOrdersOptionalObjectsAndStatusHistory():void
 {
  $root=dirname(__DIR__,2);$tmp=sys_get_temp_dir().'/calight-orders-'.bin2hex(random_bytes(6));mkdir($tmp,0770,true);
  try{
   $pdo=ConnectionFactory::create($tmp.'/db.sqlite');(new Migrator($pdo,$root.'/migrations'))->migrate();$now=Clock::now();$user=Uuid::v4();$customer=Uuid::v4();$foreignCustomer=Uuid::v4();
   $pdo->prepare("INSERT INTO users(id,username,password_hash,display_name,role,created_at,updated_at) VALUES(:id,'office','x','Büro','office',:now,:now)")->execute(['id'=>$user,'now'=>$now]);
   self::insertCustomer($pdo,['id'=>$customer,'customer_number'=>'10003','company_name'=>'Kunde']);self::insertCustomer($pdo,['id'=>$foreignCustomer,'customer_number'=>'10004','company_name'=>'Fremdkunde']);
   // Objekte sind kundenunabhängig (Migration 0055).
   $objectA=$this->object($pdo,'PR-A','Objekt A',$now);$objectB=$this->object($pdo,'PR-B','Objekt B',$now);$archivedObject=$this->object($pdo,'PR-X','Archiviertes Objekt',$now,'archived');
   $offers=new OfferRepository($pdo);$objects=new ObjectLookupRepository($pdo);$validator=new OfferValidator();$calculator=new OfferCalculator(new PriceCalculator());$numbers=new NumberRangeRepository($pdo);
   $offerService=new OfferService($pdo,$objects,$offers,new OfferJsonStore($tmp.'/offers',$validator),$calculator,$numbers,new OfferPdfService($pdo,new DocumentSettingsRepository($pdo),$validator,$calculator));
   $offerId=$offerService->createDraft($objectA,'Projektangebot',$customer);$loaded=$offerService->loadDraft($offerId);$document=$loaded['offer'];$document['nodes']=[['id'=>Uuid::v4(),'type'=>'position','positionType'=>'normal','workStatus'=>'done','shortText'=>'Leistung','longText'=>'','quantity'=>'1.000','unit'=>'Stk.','manualUnitPrice'=>'100.00','components'=>[]]];
   $etag=$offerService->saveDraft($offerId,$document,$loaded['etag']);$offerService->submitOffer($offerId,$etag,null,'2026-11-09',true);$offerService->changeStatus($offerId,'submitted','commissioned');
   $orders=new OrderService($pdo,new OrderRepository($pdo),$offers,$offerService,$numbers);$offerOrder=$orders->createFromOffer($offerId);$basisBefore=$offerOrder['basis'];$offerBefore=$offerService->loadDraft($offerId)['offer'];
   $dailyReport=Uuid::v4();$workReport=Uuid::v4();
   $pdo->prepare("INSERT INTO daily_reports(id,customer_id,object_id,order_id,report_date,activities,created_by_user_id,created_at,updated_at) VALUES(:id,:customer,:object,:order,'2026-11-09','Bestand',:user,:now,:now)")->execute(['id'=>$dailyReport,'customer'=>$customer,'object'=>$objectA,'order'=>$offerOrder['id'],'user'=>$user,'now'=>$now]);
   $pdo->prepare("INSERT INTO work_reports(id,customer_id,object_id,order_id,work_date,description,created_by_user_id,created_at,updated_at) VALUES(:id,:customer,:object,:order,'2026-11-09','Bestand',:user,:now,:now)")->execute(['id'=>$workReport,'customer'=>$customer,'object'=>$objectA,'order'=>$offerOrder['id'],'user'=>$user,'now'=>$now]);
   $updated=$orders->updateDetails($offerOrder['id'],['title'=>'Geänderte Bezeichnung','description'=>'Interne Auftragsbeschreibung','objectId'=>$objectB,'expectedUpdatedAt'=>$offerOrder['updatedAt']],['id'=>$user]);
   $this->assertSame($objectB,$updated['objectId']);$this->assertSame($basisBefore,$updated['basis']);$this->assertSame($offerBefore,$offerService->loadDraft($offerId)['offer']);
   $this->assertSame($objectA,$pdo->query("SELECT object_id FROM daily_reports WHERE id=".$pdo->quote($dailyReport))->fetchColumn());$this->assertSame($objectA,$pdo->query("SELECT object_id FROM work_reports WHERE id=".$pdo->quote($workReport))->fetchColumn());
   $removed=$orders->updateDetails($offerOrder['id'],['title'=>$updated['title'],'description'=>$updated['description'],'objectId'=>'','expectedUpdatedAt'=>$updated['updatedAt']],['id'=>$user]);
   $this->assertSame(null,$removed['objectId']);$this->assertSame(2,count($removed['objectHistory']));$this->assertSame([$objectB,null,$user],[$removed['objectHistory'][0]['previous_object_id'],$removed['objectHistory'][0]['new_object_id'],$removed['objectHistory'][0]['changed_by_user_id']]);
   // Neue Zuordnung nur zu aktiven, vorhandenen Objekten.
   $this->assertThrows(OrderValidationException::class,fn()=>$orders->updateDetails($offerOrder['id'],['title'=>$removed['title'],'objectId'=>$archivedObject,'expectedUpdatedAt'=>$removed['updatedAt']],['id'=>$user]));
   $this->assertThrows(OrderValidationException::class,fn()=>$orders->updateDetails($offerOrder['id'],['title'=>$removed['title'],'objectId'=>Uuid::v4(),'expectedUpdatedAt'=>$removed['updatedAt']],['id'=>$user]));
   $this->assertThrows(OrderValidationException::class,fn()=>$orders->createRegie(['customerId'=>$customer,'objectId'=>$archivedObject,'title'=>'Archiviert','orderDate'=>'2026-11-09']));
   $this->assertThrows(OrderValidationException::class,fn()=>$orders->updateDetails($offerOrder['id'],['title'=>'Veraltet','objectId'=>'','expectedUpdatedAt'=>$offerOrder['updatedAt']],['id'=>$user]));
   $regie=$orders->createRegie(['customerId'=>$customer,'objectId'=>'','title'=>'Störung','orderDate'=>'2026-11-09']);$regie=$orders->updateDetails($regie['id'],['title'=>$regie['title'],'objectId'=>$objectA,'expectedUpdatedAt'=>$regie['updatedAt']],['id'=>$user]);$this->assertSame($objectA,$regie['objectId']);
   $changed=$orders->changeStatus($regie['id'],'open','in_progress');$this->assertSame('in_progress',$changed['status']);$this->assertTrue(count($changed['history'])>=2);
   // Aufträge und Angebote verschiedener Kunden am selben Objekt; jeder Vorgang behält seinen Kunden.
   $foreignRegie=$orders->createRegie(['customerId'=>$foreignCustomer,'objectId'=>$objectA,'title'=>'Wartung Fremdkunde','orderDate'=>'2026-11-10']);
   $this->assertSame([$objectA,$foreignCustomer],[$foreignRegie['objectId'],$foreignRegie['customerId']]);
   $foreignOffer=$offerService->createDraft($objectA,'Angebot Fremdkunde',$foreignCustomer);
   $this->assertSame([$objectA,$foreignCustomer],[$offerService->loadDraft($foreignOffer)['offer']['objectId'],$offerService->loadDraft($foreignOffer)['offer']['customerId']]);
   $onObject=$orders->forObject($objectA,['id'=>$user,'role'=>'office']);
   $this->assertSame([$customer,$foreignCustomer],[array_values(array_filter($onObject,fn($o)=>$o['id']===$regie['id']))[0]['customerId'],array_values(array_filter($onObject,fn($o)=>$o['id']===$foreignRegie['id']))[0]['customerId']]);
   $this->assertTrue(!array_key_exists('contractNetTotal',$onObject[0])&&!array_key_exists('originalNetTotal',$onObject[0]),'Objektübersicht ohne verkaufsseitige Werte.');
   $this->assertSame(2,count(array_filter($offerService->overview($objectA),fn($o)=>in_array($o['customerId'],[$customer,$foreignCustomer],true))));
   // Ein archiviertes aktuelles Objekt bleibt bei unveränderter Zuordnung erhalten (keine erzwungene Änderung).
   $pdo->prepare("UPDATE objects SET status='archived' WHERE id=:id")->execute(['id'=>$objectA]);
   $kept=$orders->updateDetails($regie['id'],['title'=>'Störung behoben','objectId'=>$objectA,'expectedUpdatedAt'=>$changed['updatedAt']],['id'=>$user]);
   $this->assertSame($objectA,$kept['objectId']);
   $this->assertSame(1,count($kept['objectHistory']),'Unveränderte Zuordnung erzeugt keinen Verlaufseintrag.');
   // Neue Angebote nur für aktive Objekte.
   $this->assertThrows(\App\Domain\Offer\OfferValidationException::class,fn()=>$offerService->createDraft($objectA,'Archiviertes Objekt',$customer));
   // Angebotsaufträge übernehmen das Objekt des Angebots auch dann, wenn es inzwischen archiviert ist;
   // ein späterer Objektwechsel am Auftrag verändert das Angebot nicht.
   $secondOffer=$offerService->createDraft($objectB,'Zweites Angebot',$foreignCustomer);$loaded=$offerService->loadDraft($secondOffer);$document=$loaded['offer'];$document['nodes']=[['id'=>Uuid::v4(),'type'=>'position','positionType'=>'normal','workStatus'=>'done','shortText'=>'Leistung','longText'=>'','quantity'=>'1.000','unit'=>'Stk.','manualUnitPrice'=>'50.00','components'=>[]]];
   $etag=$offerService->saveDraft($secondOffer,$document,$loaded['etag']);$offerService->submitOffer($secondOffer,$etag,null,'2026-11-10',true);$offerService->changeStatus($secondOffer,'submitted','commissioned');
   $pdo->prepare("UPDATE objects SET status='archived' WHERE id=:id")->execute(['id'=>$objectB]);
   $secondOrder=$orders->createFromOffer($secondOffer);
   $this->assertSame([$objectB,$foreignCustomer],[$secondOrder['objectId'],$secondOrder['customerId']]);
   $pdo->prepare("UPDATE objects SET status='active' WHERE id=:id")->execute(['id'=>$objectA]);
   $offerSnapshot=$offerService->loadDraft($secondOffer);
   $moved=$orders->updateDetails($secondOrder['id'],['title'=>$secondOrder['title'],'objectId'=>$objectA,'expectedUpdatedAt'=>$secondOrder['updatedAt']],['id'=>$user]);
   $this->assertSame([$objectA,$secondOrder['basis']],[$moved['objectId'],$moved['basis']]);
   $this->assertSame([$objectB,$offerSnapshot['offer']],[$offerService->loadDraft($secondOffer)['metadata']['object_id'],$offerService->loadDraft($secondOffer)['offer']],'Angebot und Snapshot bleiben unverändert.');
  }finally{$this->remove($tmp);}
 }
 private function object(PDO $pdo,string $number,string $name,string $now,string $status='active'):string{$id=Uuid::v4();$pdo->prepare("INSERT INTO objects(id,object_number,name,status,created_at,updated_at) VALUES(:id,:number,:name,:status,:now,:now)")->execute(['id'=>$id,'number'=>$number,'name'=>$name,'status'=>$status,'now'=>$now]);return$id;}
 private function remove(string $path):void{if(!is_dir($path))return;foreach(scandir($path)?:[] as $item){if($item==='.'||$item==='..')continue;$child=$path.'/'.$item;is_dir($child)?$this->remove($child):unlink($child);}rmdir($path);}
}
