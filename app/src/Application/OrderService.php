<?php
declare(strict_types=1);
namespace App\Application;
use App\Domain\Order\OrderOpenItemsException;
use App\Domain\Order\OrderValidationException;
use App\Http\AccessDeniedException;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Infrastructure\Persistence\OfferRepository;
use App\Infrastructure\Persistence\OrderRepository;
use App\Infrastructure\Persistence\OrderVisibility;
use App\Security\RolePermissions;
use App\Support\Clock;
use App\Support\ListQuery;
use App\Support\Uuid;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use PDO;
use PDOException;
use Throwable;
final readonly class OrderService
{
 private OrderClosureCheck $closure;
 public function __construct(private PDO $pdo,private OrderRepository $orders,private OfferRepository $offers,private OfferService $offerService,private NumberRangeRepository $numbers,private ?MeasurementService $measurements=null,?OrderClosureCheck $closure=null){
  // Abschlussprüfung (Phase 5.5.5): eine Stelle für Statuswechsel, kaufmännischen Abschluss, Dialog und Handlungsbedarf.
  $this->closure=$closure??new OrderClosureCheck($pdo,$measurements);
 }
 /** @return list<array<string,mixed>> */ public function overview(bool $releasedOnly=false):array{$items=array_map($this->map(...),$this->orders->all());return$releasedOnly?array_values(array_filter($items,static fn(array $order):bool=>$order['status']!=='open')):$items;}
 /** @return array<string,list<array<string,mixed>>> */ public function referenceData():array{return['customers'=>$this->pdo->query("SELECT cu.id,cu.customer_number,k.display_name name FROM customers cu JOIN contacts k ON k.id=cu.contact_id WHERE ".BusinessPartnerInfo::activeRole('cu','k')." ORDER BY name")->fetchAll(),'objects'=>$this->pdo->query("SELECT id,object_number,name FROM objects WHERE status='active' ORDER BY name COLLATE NOCASE,id")->fetchAll()];}
 /**
  * Objektauswahl der Auftragsbearbeitung: alle aktiven Objekte (kundenunabhängig) und das aktuelle
  * Objekt, auch wenn es inzwischen archiviert ist.
  *
  * @return list<array<string,mixed>>
  */
 public function objectsForOrderEdit(?string $currentObjectId):array{$s=$this->pdo->prepare("SELECT id,object_number,name,status FROM objects WHERE status='active' OR id=:current ORDER BY name COLLATE NOCASE,id");$s->execute(['current'=>$currentObjectId??'']);return$s->fetchAll();}
 /**
  * Auftragsdetail mit der zentralen Sichtbarkeitsregel (OrderVisibility): Monteure sehen nur
  * freigegebene und – je nach Einstellung – ihnen zugeordnete Aufträge. Gemeinsam von Büro- und
  * mobiler Oberfläche genutzt.
  *
  * @param array<string,mixed> $actor
  * @return array<string,mixed>
  */
 /**
  * Kalkulierte Stunden und Kosten aus Auftragsgrundlage und angenommenen Nachträgen (Phase 5.4.2).
  * Interne Kalkulation: Aufrufer zeigen das Ergebnis nur mit costs.read.
  *
  * @return array<string,mixed>|null null bei Aufträgen ohne Kalkulationsgrundlage (Regie ohne Nachtrag)
  */
 public function plannedEffort(string $id):?array
 {
  $order=$this->orders->find($id);
  if($order===null)return null;
  $sources=[];
  if($order['basis_json']!==null)$sources[]=['label'=>'Auftragsgrundlage','basis'=>json_decode((string)$order['basis_json'],true)];
  foreach($this->orders->acceptedAddenda($id) as $index=>$addendum)$sources[]=['label'=>'Nachtrag '.($index+1),'basis'=>json_decode((string)$addendum['basis_json'],true)];
  return $sources===[]?null:\App\Domain\Order\PlannedEffort::from($sources);
 }

 public function readableDetail(string $id,array $actor):array
 {
  // Ohne allgemeinen Kontaktzugriff (Monteur) nur geschäftliche Kommunikationsdaten, nie private oder Fax.
  $order=$this->detail($id,!RolePermissions::allows((string)($actor['role']??''),'contacts.read'));
  if(!$this->orders->visibleTo($id,$actor))throw new AccessDeniedException('orders.released.read');
  return$order;
 }
 /**
  * Zugeordnete Mitarbeiter eines Auftrags; mit orders.write zusätzlich die zuordenbaren aktiven
  * Mitarbeiter. Zuordnung nur über die Mitarbeiter-ID.
  *
  * @param array<string,mixed> $actor
  * @return array{assigned:list<array<string,mixed>>,available:list<array<string,mixed>>,canEdit:bool}
  */
 public function employees(string $id,array $actor):array
 {
  $this->readableDetail($id,$actor);
  $canEdit=RolePermissions::allows((string)($actor['role']??''),'orders.write');
  $map=static fn(array $row):array=>['id'=>$row['id'],'name'=>$row['display_name'],'personnelNumber'=>$row['personnel_number'],'active'=>(bool)$row['active'],
   'hasLogin'=>$row['user_id']!==null,'assignedAt'=>$row['assigned_at']??null,'assignedByName'=>$row['assigned_by_name']??null];
  $assigned=array_map($map,$this->orders->assignedEmployees($id));
  $ids=array_column($assigned,'id');
  $available=$canEdit?array_values(array_filter(array_map($map,$this->pdo->query('SELECT id,display_name,personnel_number,active,user_id FROM employees WHERE active=1 ORDER BY display_name COLLATE NOCASE,id')->fetchAll()),
   static fn(array $employee):bool=>!in_array($employee['id'],$ids,true))):[];
  return['assigned'=>$assigned,'available'=>$available,'canEdit'=>$canEdit];
 }
 /**
  * Mitarbeiter zuordnen bzw. Zuordnung entfernen (orders.write). Entfernen löscht keine Zeiten,
  * Berichte oder Entwürfe; eigene Vorgänge bleiben für den Mitarbeiter erreichbar.
  *
  * @param array<string,mixed> $actor
  * @return array{assigned:list<array<string,mixed>>,available:list<array<string,mixed>>,canEdit:bool}
  */
 public function assignEmployee(string $id,string $employeeId,bool $assigned,array $actor):array
 {
  if(!RolePermissions::allows((string)($actor['role']??''),'orders.write'))throw new AccessDeniedException('orders.write');
  if($this->orders->find($id)===null)throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
  $employee=$this->row('employees',$employeeId)??throw new OrderValidationException(['Der Mitarbeiter wurde nicht gefunden.']);
  if($assigned){
   if(!(int)$employee['active'])throw new OrderValidationException(['Inaktive Mitarbeiter können nicht neu zugeordnet werden.']);
   $this->orders->assignEmployee($id,$employeeId,(string)($actor['id']??'')?:null,Clock::now());
  }else{
   $this->orders->removeEmployee($id,$employeeId);
  }
  return$this->employees($id,$actor);
 }
 /** Einsatzort und Ansprechpartner eines Auftrags (ohne kaufmännische Werte). @return array<string,mixed> */
 public function executionContext(string $id,bool $businessOnly=false):array{return$this->orders->executionContext($id,$businessOnly);}
 /** @return array<string,mixed> */ public function detail(string $id,bool $businessOnly=false):array{$r=$this->orders->find($id);if(!$r)throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);$result=$this->map($r);$result['contacts']=$this->contactList($id,(string)$r['customer_id'],$r['object_id']!==null?(string)$r['object_id']:null,$businessOnly);$result['objectContacts']=$this->objectContacts($r['object_id']!==null?(string)$r['object_id']:null,$businessOnly);$result['history']=$this->orders->history($id);$result['objectHistory']=$this->orders->objectHistory($id);$result['acceptsNewWork']=OrderWorkRules::acceptsNewWork((string)$r['status']);$result['acceptsChanges']=OrderWorkRules::acceptsChanges($r);$result['canCloseBilling']=OrderWorkRules::canCloseBilling($r);$result['billingHistory']=$this->orders->billingHistory($id);$result['basis']=$r['basis_json']!==null?json_decode((string)$r['basis_json'],true):null;$result['changeOrders']=$this->changeOrders($id);$accepted=$this->orders->acceptedAddenda($id);$addendaTotal=BigDecimal::zero();foreach($accepted as $item)$addendaTotal=$addendaTotal->plus((string)$item['net_total']);$result['originalNetTotal']=$result['basis']['calculation']['netTotal']??null;$result['acceptedAddendaNetTotal']=(string)$addendaTotal->toScale(2);$result['currentContractNetTotal']=$result['originalNetTotal']!==null?(string)BigDecimal::of((string)$result['originalNetTotal'])->plus($addendaTotal)->toScale(2):($accepted!==[]?(string)$addendaTotal->toScale(2):null);return$result;}
 /** @param array<string,mixed> $input */ public function createRegie(array $input):array{return$this->create('regie',$input,null,null);}
 /**
  * Aufträge eines Objekts für die Objektübersicht: je Auftrag Kunde, Status und Basisdaten, ohne
  * verkaufsseitige Werte. Die Sichtbarkeit folgt OrderVisibility (Monteure nur freigegebene).
  *
  * @param array<string,mixed> $actor
  * @return list<array<string,mixed>>
  */
 public function forObject(string $objectId,array $actor):array{return$this->visibleOrders($objectId,null,$actor);}
 /**
  * Aufträge eines Kunden für die Kundendetailansicht: ausschließlich über orders.customer_id
  * (nie über gemeinsam genutzte Objekte), mit OrderVisibility und ohne verkaufsseitige Werte.
  *
  * @param array<string,mixed> $actor
  * @return list<array<string,mixed>>
  */
 public function forCustomer(string $customerId,array $actor):array{return$this->visibleOrders(null,$customerId,$actor);}
 /** @param array<string,mixed> $actor @return list<array<string,mixed>> */
 private function visibleOrders(?string $objectId,?string $customerId,array $actor):array
 {
  $items=[];$pageNumber=1;$technician=OrderVisibility::restricted($actor)?(string)($actor['id']??''):null;
  do{
   $page=$this->orders->page(new ListQuery('',[],'date','desc',$pageNumber,100),$technician,$objectId,$customerId);
   foreach($page['items'] as $row){$items[]=['id'=>$row['id'],'orderNumber'=>$row['order_number'],'title'=>$row['title'],'orderType'=>$row['order_type'],'orderDate'=>$row['order_date'],'status'=>$row['status'],'customerId'=>$row['customer_id'],'customerNumber'=>$row['customer_number'],'customerName'=>$row['customer_name'],'objectId'=>$row['object_id'],'objectNumber'=>$row['object_number'],'objectName'=>$row['object_name']];}
   $pageNumber++;
  }while($pageNumber<=$page['pageCount']);
  return$items;
 }

 /** @param array<string,mixed> $input @param array<string,mixed> $actor @return array<string,mixed> */ public function updateDetails(string $id,array $input,array $actor):array
 {
  $current=$this->orders->find($id);if($current===null)throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
  $title=trim((string)($input['title']??''));$description=trim((string)($input['description']??''));$objectId=array_key_exists('objectId',$input)?(trim((string)$input['objectId'])?:null):($current['object_id']!==null?(string)$current['object_id']:null);$expectedUpdatedAt=trim((string)($input['expectedUpdatedAt']??''));
  $expectedTimestamp=$expectedUpdatedAt!==''?DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$expectedUpdatedAt):false;
  $errors=[];if($title==='')$errors[]='Die Auftragsbezeichnung ist erforderlich.';if(mb_strlen($title)>200)$errors[]='Die Auftragsbezeichnung darf höchstens 200 Zeichen lang sein.';if(mb_strlen($description)>5000)$errors[]='Die Auftragsbeschreibung darf höchstens 5.000 Zeichen lang sein.';if($expectedTimestamp===false||$expectedTimestamp->format('Y-m-d\TH:i:s\Z')!==$expectedUpdatedAt)$errors[]='Der Bearbeitungsstand des Auftrags ist ungültig.';
  // Beliebiges Objekt ohne Kundenfilter; ein neu zugeordnetes Objekt muss aktiv sein.
  if($objectId!==null&&$objectId!==$current['object_id']){$object=$this->row('objects',$objectId);if($object===null)$errors[]='Das Objekt wurde nicht gefunden.';elseif((string)$object['status']==='archived')$errors[]='Das Objekt ist archiviert. Bitte ein aktives Objekt auswählen.';}
  $userId=trim((string)($actor['id']??''));if($userId==='')$errors[]='Der ändernde Benutzer konnte nicht ermittelt werden.';if($errors!==[])throw new OrderValidationException($errors);
  $now=Clock::now();if($now<=$expectedUpdatedAt)$now=(new DateTimeImmutable($expectedUpdatedAt))->modify('+1 second')->format('Y-m-d\TH:i:s\Z');
  $previousObjectId=$current['object_id']!==null?(string)$current['object_id']:null;
  $this->pdo->exec('BEGIN IMMEDIATE');try{if(!$this->orders->updateDetails($id,$expectedUpdatedAt,$title,$description,$objectId,$now))throw new OrderValidationException(['Der Auftrag wurde zwischenzeitlich geändert. Bitte laden Sie die Seite neu.']);if($previousObjectId!==$objectId)$this->orders->addObjectHistory($id,$previousObjectId,$objectId,$userId,$now);$this->pdo->commit();}catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw$e;}
  return$this->detail($id);
 }
 public function createFromOffer(string $offerId):array{$offer=$this->offers->find($offerId);if(!$offer||$offer['status']!=='commissioned'||($offer['document_type']??'offer')!=='offer')throw new OrderValidationException(['Nur eine angenommene normale Angebotsrevision kann beauftragt werden.']);$loaded=$this->offerService->loadDraft($offerId);$basis=json_encode($loaded['offer'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);return$this->create('offer',['customerId'=>$offer['customer_id'],'objectId'=>$offer['object_id'],'title'=>$loaded['offer']['title'],'description'=>'','orderDate'=>date('Y-m-d')],$offerId,$basis);}
 public function createChangeOrder(string $orderId,string $title):array{$order=$this->orders->find($orderId);if($order===null)throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);if(!OrderWorkRules::acceptsChanges($order))throw new OrderValidationException(['Der Auftrag ist kaufmännisch abgeschlossen. Nachträge können nicht mehr angelegt werden.']);$id=$this->offerService->createChangeOrder($orderId,$title);return['id'=>$id,'url'=>'/offers/'.rawurlencode($id)];}
 /** @return array<string,mixed> */ public function acceptChangeOrder(string $offerId,string $expectedStatus):array
 {
  $metadata=$this->offers->find($offerId);if($metadata===null||($metadata['document_type']??'offer')!=='change_order'||$metadata['order_id']===null)throw new OrderValidationException(['Nachtragsangebot wurde nicht gefunden.']);
  if(!in_array($expectedStatus,['submitted','rejected'],true)||$metadata['status']!==$expectedStatus)throw new OrderValidationException(['Der Nachtragsstatus wurde zwischenzeitlich geändert oder ist nicht annehmbar.']);
  if(($metadata['snapshot_etag']??null)===null)throw new OrderValidationException(['Der Nachtrag besitzt keinen unveränderlichen Angebotsstand.']);
  $loaded=$this->offerService->loadDraft($offerId);$basis=json_encode($loaded['offer'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);$net=(string)($loaded['offer']['calculation']['netTotal']??'');if($net==='')throw new OrderValidationException(['Die Nachtragssumme ist nicht verfügbar.']);
  $this->pdo->exec('BEGIN IMMEDIATE');try{$order=$this->orders->find((string)$metadata['order_id']);if($order===null||!OrderWorkRules::acceptsChanges($order))throw new OrderValidationException([$order===null?'Auftrag wurde nicht gefunden.':'Der Auftrag ist kaufmännisch abgeschlossen. Nachträge können nicht mehr angenommen werden.']);$current=$this->offers->find($offerId);if($current===null||$current['status']!==$expectedStatus)throw new OrderValidationException(['Der Nachtragsstatus wurde zwischenzeitlich geändert.']);if(!$this->offers->changeStatus($offerId,$expectedStatus,'commissioned'))throw new OrderValidationException(['Der Nachtrag konnte nicht angenommen werden.']);$this->orders->addAcceptedAddendum(['id'=>Uuid::v4(),'order_id'=>$metadata['order_id'],'offer_revision_id'=>$offerId,'revision_root_id'=>$metadata['revision_root_id']??$offerId,'basis_json'=>$basis,'basis_sha256'=>hash('sha256',$basis),'net_total'=>$net,'accepted_at'=>Clock::now()]);$this->pdo->commit();return$this->detail((string)$metadata['order_id']);}catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();if($e instanceof PDOException&&str_starts_with((string)$e->getCode(),'23'))throw new OrderValidationException(['Dieser Nachtrag oder eine andere Revision derselben Nachtragskette wurde bereits übernommen.']);throw$e;}
 }
 /**
  * Seite der Auftragsübersicht; Monteure sehen nur für sie sichtbare Aufträge (OrderVisibility).
  *
  * @param array<string,mixed> $parameters URL-Parameter (q, status, type, sort, dir, page, per_page)
  * @param array<string,mixed> $actor
  * @return array<string,mixed>
  */
 public function page(array $parameters, array $actor): array
 {
  // Kaufmännische Filter (Abschluss) nur mit Preisrecht; Monteure erfahren den Abrechnungsstand auch nicht indirekt.
  // Auch Sortierungen verraten nichts: ohne Preisrecht weder nach Auftragssumme noch nach Abschluss.
  $commercial = RolePermissions::allows((string) ($actor['role'] ?? ''), 'commercial.read');
  if (!$commercial) {
   unset($parameters['billing']);
   if (($parameters['status'] ?? null) === 'invoiced') {
    unset($parameters['status']);
   }
  }
  $sorts = $commercial ? OrderRepository::LIST_SORTS : array_diff_key(OrderRepository::LIST_SORTS, ['total' => true]);
  $query = ListQuery::fromArray($parameters, $sorts, 'updated', OrderRepository::LIST_FILTERS);
  $page = $this->orders->page($query, OrderVisibility::restricted($actor) ? (string) ($actor['id'] ?? '') : null, null, null, $commercial);
  $page['items'] = array_map(function (array $row): array {
   $item = $this->map($row);
   $item['contractNetTotal'] = $this->contractNetTotal($row['original_net_total'], (string) ($row['addenda_net_totals'] ?? ''));
   // Einsatzort aus der Adresse des Objekts (ohne Objekt: keiner).
   $item['siteCity'] = trim(trim((string) ($row['site_postal_code'] ?? '')) . ' ' . trim((string) ($row['site_city'] ?? '')));
   $item['siteStreet'] = trim(trim((string) ($row['site_street'] ?? '')) . ' ' . trim((string) ($row['site_house_number'] ?? '')));
   $item['siteText'] = trim((string) ($row['site_address'] ?? ''));
   return $item;
  }, $page['items']);
  return $page;
 }

 /** Ursprüngliche Summe plus angenommene Nachträge; null bei Regieaufträgen ohne vereinbarte Summe. */
 private function contractNetTotal(?string $original, string $addenda): ?string
 {
  $values = array_filter(explode('|', $addenda), static fn (string $value): bool => $value !== '');
  if ($original === null && $values === []) {
   return null;
  }
  $total = BigDecimal::of($original ?? '0');
  foreach ($values as $value) {
   $total = $total->plus($value);
  }
  return (string) $total->toScale(2, RoundingMode::HalfUp);
 }

 private function basisNetTotal(?string $basis): ?string
 {
  if ($basis === null) {
   return null;
  }
  $netTotal = json_decode($basis, true)['calculation']['netTotal'] ?? null;
  return $netTotal !== null ? (string) $netTotal : null;
 }

 /** @param array<string,mixed> $input */
 private function create(string $type,array $input,?string $source,?string $basis):array
 {
  $customer=trim((string)($input['customerId']??''));$object=trim((string)($input['objectId']??''))?:null;
  $title=trim((string)($input['title']??''));$date=(string)($input['orderDate']??date('Y-m-d'));
  if($customer===''||!$this->exists('customers',$customer))throw new OrderValidationException(['Ein gültiger Kunde ist erforderlich.']);
  // Phase 4.3: neue Regieaufträge nur für aktive Kunden; Aufträge aus Angeboten übernehmen deren Kunden
  // und Ansprechpartner (danach im Auftrag unabhängig änderbar).
  $partners=new BusinessPartnerInfo($this->pdo);
  if($type!=='offer'&&($error=$partners->selectionError('customer',$customer))!==null)throw new OrderValidationException([$error]);
  $contactRows=[];
  if($source!==null){$s=$this->pdo->prepare('SELECT contact_person_id FROM offers WHERE id=:id');$s->execute(['id'=>$source]);$person=$s->fetchColumn();if(is_string($person)&&$person!=='')$contactRows[]=['id'=>$person,'primary'=>true];}
  else $contactRows=$this->contactInput($input['contacts']??[],$customer,[],$object);
  // Objekte sind kundenunabhängig. Aus einem Angebot wird dessen Objekt unverändert übernommen;
  // neue Zuordnungen (Regieaufträge) nur zu aktiven Objekten.
  if($object!==null){$p=$this->row('objects',$object);if(!$p)throw new OrderValidationException(['Das Objekt wurde nicht gefunden.']);if($type!=='offer'&&(string)$p['status']==='archived')throw new OrderValidationException(['Das Objekt ist archiviert. Bitte ein aktives Objekt auswählen.']);}
  if($title==='')throw new OrderValidationException(['Die Auftragsbezeichnung ist erforderlich.']);
  $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);if($parsed===false||$parsed->format('Y-m-d')!==$date)throw new OrderValidationException(['Das Auftragsdatum ist ungültig.']);
  $id=Uuid::v4();$now=Clock::now();
  // Innerhalb einer laufenden Transaktion (z. B. Rapport-Einreichung) nicht selbst beginnen/abschließen: alles oder nichts.
  $own=!$this->pdo->inTransaction();if($own)$this->pdo->exec('BEGIN IMMEDIATE');
  try{
   $number=$this->numbers->allocate('order','order',$id,Uuid::v4(),new DateTimeImmutable());
   $this->orders->insert(['id'=>$id,'order_number'=>$number,'customer_id'=>$customer,'object_id'=>$object,'source_offer_id'=>$source,'order_type'=>$type,'title'=>$title,'description'=>trim((string)($input['description']??'')),'order_date'=>$date,'status'=>'open','basis_json'=>$basis,'basis_sha256'=>$basis!==null?hash('sha256',$basis):null,'original_net_total'=>$this->basisNetTotal($basis),'created_at'=>$now,'updated_at'=>$now]);
   $this->orders->replaceContacts($id,$contactRows,$now);
   $this->orders->addHistory($id,null,'open',Uuid::v4(),$now);if($own)$this->pdo->commit();return$this->detail($id);
  }catch(Throwable $e){if($own&&$this->pdo->inTransaction())$this->pdo->rollBack();if(str_contains(strtolower($e->getMessage()),'unique'))throw new OrderValidationException(['Aus dieser Angebotsrevision wurde bereits ein Auftrag erstellt.']);throw$e;}
 }
 /**
  * Operativer Statuswechsel vorwärts (Offen → In Bearbeitung → Abgeschlossen). Vor „Abgeschlossen“
  * werden offene Vorgänge geprüft; ohne $confirmOpen bricht der Wechsel mit
  * OrderOpenItemsException ab (Controller: HTTP 409). Abhängige Vorgänge werden nie automatisch
  * abgeschlossen oder storniert.
  *
  * @param array<string,mixed> $actor
  */
 public function changeStatus(string $id,string $expected,string $next,bool $confirmOpen=false,array $actor=[]):array{
  $this->pdo->exec('BEGIN IMMEDIATE');
  try{
   // Zulässige Wechsel zentral aus OrderWorkRules (RC-009: offene Regieaufträge auch direkt abschließen).
   $current=$this->orders->find($id);
   if($current===null||!in_array($next,OrderWorkRules::forwardTargets(['status'=>$expected,'order_type'=>$current['order_type']]),true))throw new OrderValidationException(['Dieser Statuswechsel ist nicht zulässig.']);
   // Operativer Abschluss: nur bestätigbare Vorgänge (Erfassung, Mengen, Restleistungen); kaufmännisch Offenes hindert nie.
   $items=in_array($next,OrderWorkRules::CHECK_OPEN_ITEMS,true)?$this->closure->operative($id,$actor):[];
   if($items!==[]&&!$confirmOpen)throw new OrderOpenItemsException($items);
   if(!$this->orders->changeStatus($id,$expected,$next,Uuid::v4(),Clock::now(),isset($actor['id'])?(string)$actor['id']:null,'advance','',json_encode($items,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)))throw new OrderValidationException(['Der Auftragsstatus wurde zwischenzeitlich geändert.']);
   $this->pdo->commit();return$this->detail($id);
  }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw$e;}
 }

 /**
  * Rücknahme um genau einen Schritt (Abgeschlossen → In Bearbeitung, erst nach Wiederöffnen der Abrechnung), nur durch
  * Administratoren und mit Begründung; Eintrag im Statusverlauf (change_kind = revert).
  *
  * @param array<string,mixed> $actor
  */
 public function revertStatus(string $id,string $expected,string $reason,array $actor):array{
  if(($actor['role']??'')!=='admin')throw new AccessDeniedException('orders.status.revert');
  $previous=OrderWorkRules::REVERT[$expected]??null;
  if($previous===null)throw new OrderValidationException(['Dieser Status kann nicht zurückgenommen werden.']);
  $reason=trim($reason);
  if($reason===''||mb_strlen($reason)>500)throw new OrderValidationException(['Bitte eine Begründung (höchstens 500 Zeichen) angeben.']);
  $this->pdo->exec('BEGIN IMMEDIATE');
  try{
   // Operative Wiedereröffnung erst nach Rücknahme des kaufmännischen Abschlusses (Phase 5.1).
   $current=$this->orders->find($id);
   if($current!==null&&OrderWorkRules::isBillingClosed($current))throw new OrderValidationException(['Der Auftrag ist kaufmännisch abgeschlossen. Bitte zuerst die Abrechnung wieder öffnen (Administrator).']);
   if(!$this->orders->changeStatus($id,$expected,$previous,Uuid::v4(),Clock::now(),(string)$actor['id'],'revert',$reason))throw new OrderValidationException(['Der Auftragsstatus wurde zwischenzeitlich geändert.']);
   $this->pdo->commit();return$this->detail($id);
  }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw$e;}
 }
 /**
  * Folgedaten, die das Löschen eines versehentlich angelegten Auftrags verhindern (Phase 5.9.1, FUNC-003).
  * Abhängige Geschäftsdaten werden nie automatisch gelöscht; nur reine Verwaltungsdaten
  * (Statusverlauf der Anlage, Ansprechpartner, Mitarbeiterzuordnung, Objektverlauf) entfallen mit dem Auftrag.
  */
 private const DELETION_BLOCKERS=[
  ["SELECT COUNT(*) FROM offers WHERE order_id=:id",'Nachträge'],
  ["SELECT COUNT(*) FROM order_addenda WHERE order_id=:id",'angenommene Nachträge'],
  ["SELECT COUNT(*) FROM order_quantity_decisions WHERE order_id=:id",'Mengenentscheidungen'],
  ["SELECT COUNT(*) FROM measurements WHERE order_id=:id",'Aufmaße'],
  ["SELECT COUNT(*) FROM work_reports WHERE order_id=:id",'Rapporte'],
  ["SELECT COUNT(*) FROM daily_reports WHERE order_id=:id",'Tagesberichte'],
  ["SELECT COUNT(*) FROM daily_report_order_events WHERE order_id=:id OR previous_order_id=:id",'Tagesbericht-Auftragswechsel'],
  ["SELECT COUNT(*) FROM time_entries WHERE order_id=:id",'Zeitbuchungen'],
  ["SELECT COUNT(*) FROM time_private_trips WHERE order_id=:id",'Fahrten'],
  ["SELECT COUNT(*) FROM time_expenses WHERE order_id=:id",'Auslagen'],
  ["SELECT COUNT(*) FROM material_requests WHERE order_id=:id",'Materialanforderungen'],
  ["SELECT COUNT(*) FROM purchase_orders WHERE order_id=:id",'Bestellungen'],
  ["SELECT COUNT(*) FROM purchase_order_allocations WHERE order_id=:id",'Kostenverteilungen von Lieferantenbelegen'],
  ["SELECT COUNT(*) FROM billings WHERE order_id=:id",'Abrechnungen'],
  ["SELECT COUNT(*) FROM billing_lines WHERE order_id=:id",'Abrechnungspositionen'],
  ["SELECT COUNT(*) FROM billing_allocations WHERE order_id=:id",'Abrechnungszuordnungen'],
  ["SELECT COUNT(*) FROM billing_releases WHERE order_id=:id",'Abrechnungsfreigaben'],
  ["SELECT COUNT(*) FROM billing_measurement_shares WHERE order_id=:id",'Aufmaßanteile in Abrechnungen'],
  ["SELECT COUNT(*) FROM billing_position_allocations WHERE order_id=:id",'Positionszuordnungen in Abrechnungen'],
  ["SELECT COUNT(*) FROM order_billing_history WHERE order_id=:id",'Verlauf des kaufmännischen Abschlusses'],
  ["SELECT COUNT(*) FROM attachment_links WHERE target_type='order' AND target_id=:id",'Dokumente/Anhänge'],
 ];
 /**
  * Prüft, ob ein Auftrag gelöscht werden darf. Nur offene Aufträge ohne Folgedaten und ohne kaufmännischen Abschluss.
  * @return array{deletable:bool,orderNumber:string,blockers:list<string>,sourceOffer:?array<string,mixed>}
  */
 public function deletionCheck(string $id):array{
  $order=$this->orders->find($id);if($order===null)throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
  $blockers=[];
  if((string)$order['status']!=='open')$blockers[]='Der Auftrag ist nicht mehr offen (Status „'.(string)$order['status'].'“). Bereits bearbeitete Aufträge können nicht gelöscht werden.';
  if(OrderWorkRules::isBillingClosed($order))$blockers[]='Der Auftrag ist kaufmännisch abgeschlossen.';
  foreach(self::DELETION_BLOCKERS as [$sql,$label]){$s=$this->pdo->prepare($sql);$s->execute(['id'=>$id]);$count=(int)$s->fetchColumn();if($count>0)$blockers[]=$label.' vorhanden ('.$count.').';}
  $s=$this->pdo->prepare("SELECT COUNT(*) FROM order_status_history WHERE order_id=:id");$s->execute(['id'=>$id]);if((int)$s->fetchColumn()>1)$blockers[]='Der Auftrag hat bereits Statuswechsel.';
  $source=null;
  if($order['source_offer_id']!==null){$offer=$this->offers->find((string)$order['source_offer_id']);if($offer!==null)$source=['id'=>$offer['id'],'number'=>$offer['offer_number'],'revision'=>(int)$offer['revision_number'],'status'=>$offer['status'],'restoredStatus'=>$offer['status']==='commissioned'?'submitted':$offer['status']];}
  return['deletable'=>$blockers===[],'orderNumber'=>(string)$order['order_number'],'blockers'=>$blockers,'sourceOffer'=>$source];
 }
 /**
  * Löscht einen versehentlich angelegten Auftrag ohne Folgedaten (FUNC-003). Die Auftragsnummer bleibt vergeben
  * (assigned_numbers) und wird in order_deletions protokolliert; eine Wiederverwendung verhindert ein Trigger.
  * Ein Ursprungsangebot wird von „Angenommen“ auf „Abgegeben“ zurückgesetzt (protokolliert).
  * @param array<string,mixed> $actor
  * @return array{deleted:bool,orderNumber:string,sourceOfferId:?string}
  */
 public function deleteOrder(string $id,string $confirmNumber,string $reason,array $actor):array{
  $userId=(string)($actor['id']??'');if($userId==='')throw new AccessDeniedException('orders.write');
  $reason=trim($reason);if(mb_strlen($reason)>500)throw new OrderValidationException(['Die Begründung darf höchstens 500 Zeichen lang sein.']);
  $this->pdo->exec('BEGIN IMMEDIATE');
  try{
   $order=$this->orders->find($id);if($order===null)throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
   if(trim($confirmNumber)!==(string)$order['order_number'])throw new OrderValidationException(['Bitte zur Bestätigung die Auftragsnummer '.(string)$order['order_number'].' eingeben.']);
   $check=$this->deletionCheck($id);
   if(!$check['deletable'])throw new OrderValidationException(array_merge(['Der Auftrag kann nicht gelöscht werden:'],$check['blockers']));
   $now=Clock::now();$source=$check['sourceOffer'];
   $snapshot=json_encode(['order'=>array_diff_key($order,['basis_json'=>true]),'contacts'=>$this->rows('SELECT * FROM order_contacts WHERE order_id=:id',$id),'employees'=>$this->rows('SELECT * FROM order_employees WHERE order_id=:id',$id),'statusHistory'=>$this->rows('SELECT * FROM order_status_history WHERE order_id=:id',$id),'objectHistory'=>$this->rows('SELECT * FROM order_object_history WHERE order_id=:id',$id)],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
   $this->pdo->prepare('INSERT INTO order_deletions (id,order_id,order_number,order_type,title,customer_id,source_offer_id,source_offer_status,reason,snapshot_json,deleted_by_user_id,deleted_at) VALUES (:id,:order,:number,:type,:title,:customer,:offer,:offer_status,:reason,:snapshot,:user,:now)')
    ->execute(['id'=>Uuid::v4(),'order'=>$id,'number'=>$order['order_number'],'type'=>$order['order_type'],'title'=>$order['title'],'customer'=>$order['customer_id'],'offer'=>$order['source_offer_id'],'offer_status'=>$source['status']??null,'reason'=>$reason,'snapshot'=>$snapshot,'user'=>$userId,'now'=>$now]);
   foreach(['order_contacts','order_employees','order_object_history','order_status_history'] as $table)$this->pdo->prepare("DELETE FROM {$table} WHERE order_id=:id")->execute(['id'=>$id]);
   $delete=$this->pdo->prepare('DELETE FROM orders WHERE id=:id');$delete->execute(['id'=>$id]);if($delete->rowCount()!==1)throw new OrderValidationException(['Der Auftrag wurde zwischenzeitlich geändert.']);
   if($source!==null&&$source['status']==='commissioned'){
    if(!$this->offers->changeStatus((string)$source['id'],'commissioned','submitted'))throw new OrderValidationException(['Das Ursprungsangebot wurde zwischenzeitlich geändert.']);
    $this->offers->addEvent((string)$source['id'],'status_changed','commissioned','submitted','Auftrag '.(string)$order['order_number'].' gelöscht'.($reason!==''?': '.$reason:''),$userId,$now);
   }
   $this->pdo->commit();
   return['deleted'=>true,'orderNumber'=>(string)$order['order_number'],'sourceOfferId'=>$source['id']??null];
  }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw$e;}
 }
 /** @return list<array<string,mixed>> */ private function rows(string $sql,string $id):array{$s=$this->pdo->prepare($sql);$s->execute(['id'=>$id]);return$s->fetchAll();}
 /**
  * Abschlussprüfung für Dialog und Handlungsbedarf (Phase 5.5.5): bei operativ abgeschlossenen, kaufmännisch offenen
  * Aufträgen die kaufmännische Prüfung, sonst die Vorgänge vor dem operativen Abschluss (nur bestätigbar).
  *
  * @param array<string,mixed> $actor
  * @return array{stage:string,blockers:list<array<string,mixed>>,confirm:list<array<string,mixed>>,hints:list<array<string,mixed>>}
  */
 public function closureCheck(string $id, array $actor): array
 {
  $order = $this->orders->find($id) ?? throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
  if (OrderWorkRules::canCloseBilling($order)) {
   $this->requireBillingClose($actor);
   return ['stage' => 'commercial'] + $this->closure->commercial($id, $actor);
  }
  return ['stage' => 'operative', 'blockers' => [], 'confirm' => $this->closure->operative($id, $actor), 'hints' => []];
 }

 /**
  * Kaufmännischer Abschluss (Phase 5.1, Basissystem, Recht billing.close): nur operativ
  * abgeschlossene, kaufmännisch offene Aufträge. Offene Vorgänge werden angezeigt (409 mit
  * openItems) und müssen ausdrücklich bestätigt und begründet werden; nichts wird automatisch
  * abgeschlossen, bewertet oder ausgebucht. „Keine Abrechnung erforderlich“ verlangt immer eine
  * Begründung. Verlauf in order_billing_history (gleiche Transaktion).
  *
  * @param array<string,mixed> $actor
  */
 public function closeBilling(string $id, string $kind, string $reason, bool $confirmOpen, array $actor): array
 {
  $this->requireBillingClose($actor);
  if (!in_array($kind, OrderWorkRules::CLOSABLE_KINDS, true)) {
   throw new OrderValidationException(['Bitte eine gültige Abschlussart wählen.']);
  }
  $reason = trim($reason);
  if (mb_strlen($reason) > 500) {
   throw new OrderValidationException(['Die Begründung darf höchstens 500 Zeichen lang sein.']);
  }
  $this->pdo->exec('BEGIN IMMEDIATE');
  try {
   $order = $this->orders->find($id) ?? throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
   if (OrderWorkRules::isBillingClosed($order)) {
    throw new OrderValidationException(['Der Auftrag ist bereits kaufmännisch abgeschlossen.']);
   }
   if (!OrderWorkRules::canCloseBilling($order)) {
    throw new OrderValidationException(['Der kaufmännische Abschluss setzt einen operativ abgeschlossenen Auftrag voraus.']);
   }
   if (OrderWorkRules::preparedBillings($this->pdo, $id) > 0) {
    throw new OrderValidationException([OrderWorkRules::PREPARED_BILLINGS_MESSAGE]);
   }
   $this->assertQuantitiesDecided($id, $actor);
   // Phase 5.5.5: echte Abschlusshemmnisse sind nicht bestätigbar; bestätigbare Vorgänge verlangen eine Begründung,
   // Hinweise (z. B. fehlendes Rechnungs-PDF) hindern nie.
   $check = $this->closure->commercial($id, $actor);
   if ($check['blockers'] !== []) {
    throw new OrderValidationException(['Der Auftrag kann noch nicht kaufmännisch abgeschlossen werden. Bitte zuerst erledigen:', ...array_column($check['blockers'], 'label')]);
   }
   $items = array_map(static fn (array $item): array => ['key' => $item['key'], 'label' => $item['label'], 'count' => $item['count']], $check['confirm']);
   if ($items !== [] && !$confirmOpen) {
    throw new OrderOpenItemsException($items);
   }
   if ($items !== [] && $reason === '') {
    throw new OrderValidationException(['Bitte begründen, warum der Auftrag trotz offener Vorgänge kaufmännisch abgeschlossen wird.']);
   }
   if ($kind === 'no_billing' && $reason === '') {
    throw new OrderValidationException(['Bitte begründen, warum keine Abrechnung erforderlich ist.']);
   }
   $now = Clock::now();
   if (!$this->orders->closeBilling($id, $kind, $reason, (string) $actor['id'], $now)) {
    throw new OrderValidationException(['Der Auftrag wurde zwischenzeitlich geändert. Bitte neu laden.']);
   }
   $this->orders->addBillingHistory($id, 'close', $kind, $reason, json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), (string) $actor['id'], $now);
   $this->pdo->commit();
  } catch (Throwable $e) {
   if ($this->pdo->inTransaction()) {
    $this->pdo->rollBack();
   }
   throw $e;
  }
  return $this->detail($id);
 }

 /**
  * Abschlusssperre (Phase 5.5.1, Konzept 9.1): ungeklärte, in Klärung befindliche und noch nicht
  * wirksam übertragene Mehrmengen, offene Mindermengenklärungen und Mengenkonflikte. Eine pauschale
  * Bestätigung darf ungeklärte Mengen nicht verschwinden lassen; die Sperre ist daher nicht bestätigbar.
  *
  * @param array<string,mixed> $actor
  */
 private function assertQuantitiesDecided(string $id, array $actor): void
 {
  if ($this->measurements === null) {
   return;
  }
  $positions = $this->measurements->quantityState($id, $actor)['progress']['positions'];
  $blocked = [];
  $labels = ['overrun_unclarified' => 'ungeklärte Mehrmenge', 'overrun_deferred' => 'Mehrmenge in Klärung', 'transfer_pending' => 'Übertrag in Nachtrag nicht abgeschlossen',
   'shortfall_pending' => 'Mindermenge in Klärung', 'conflict' => 'Mengenkonflikt nach Aufmaßkorrektur oder Nachtragsablehnung'];
  foreach ($positions as $position) {
   $found = array_values(array_intersect_key($labels, array_flip($position['commercial']['flags'] ?? [])));
   if ($found !== []) {
    $blocked[] = 'Pos. ' . $position['number'] . ' ' . $position['shortText'] . ': ' . implode(', ', $found);
   }
  }
  if ($blocked !== []) {
   throw new OrderValidationException(['Der Auftrag kann noch nicht kaufmännisch abgeschlossen werden: Mengen sind nicht entschieden. Bitte im Leistungsverzeichnis über den Filter „Handlungsbedarf Mengen“ entscheiden.', ...array_slice($blocked, 0, 20)]);
  }
 }

 /**
  * Wiedereröffnung der Abrechnung: nur Administratoren, Begründung Pflicht, erwartete
  * Abschlussart schützt vor konkurrierenden Änderungen. Der operative Status bleibt „Abgeschlossen“.
  *
  * @param array<string,mixed> $actor
  */
 public function reopenBilling(string $id, string $expectedKind, string $reason, array $actor): array
 {
  if (($actor['role'] ?? '') !== 'admin') {
   throw new AccessDeniedException('orders.billing.reopen');
  }
  $reason = trim($reason);
  if ($reason === '' || mb_strlen($reason) > 500) {
   throw new OrderValidationException(['Bitte eine Begründung (höchstens 500 Zeichen) angeben.']);
  }
  if (!array_key_exists($expectedKind, OrderWorkRules::CLOSURE_KINDS)) {
   throw new OrderValidationException(['Der Abschluss wurde zwischenzeitlich geändert. Bitte neu laden.']);
  }
  $this->pdo->exec('BEGIN IMMEDIATE');
  try {
   $now = Clock::now();
   if (!$this->orders->reopenBilling($id, $expectedKind, $now)) {
    throw new OrderValidationException(['Der Abschluss wurde zwischenzeitlich geändert oder ist nicht vorhanden. Bitte neu laden.']);
   }
   $this->orders->addBillingHistory($id, 'reopen', $expectedKind, $reason, '[]', (string) $actor['id'], $now);
   $this->pdo->commit();
  } catch (Throwable $e) {
   if ($this->pdo->inTransaction()) {
    $this->pdo->rollBack();
   }
   throw $e;
  }
  return $this->detail($id);
 }

 /**
  * Kaufmännischer Abschluss eines Auftrags für Anzeige und API (null = kaufmännisch offen).
  *
  * @param array<string,mixed> $r
  * @return array{kind:string,label:string,closedAt:?string,reason:string}|null
  */
 public static function billingClosure(array $r): ?array
 {
  $kind = $r['billing_closure_kind'] ?? null;
  if ($kind === null || $kind === '') {
   return null;
  }
  return [
   'kind' => (string) $kind,
   'label' => OrderWorkRules::CLOSURE_KINDS[(string) $kind] ?? (string) $kind,
   'closedAt' => $r['billing_closed_at'] ?? null,
   'reason' => (string) ($r['billing_closure_reason'] ?? ''),
  ];
 }

 /** @param array<string,mixed> $actor */
 private function requireBillingClose(array $actor): void
 {
  if (!RolePermissions::allows((string) ($actor['role'] ?? ''), 'billing.close')) {
   throw new AccessDeniedException('billing.close');
  }
 }

 /** @return list<array<string,mixed>> */ private function changeOrders(string $orderId):array{$items=[];foreach($this->orders->changeOrders($orderId) as $row){$loaded=$this->offerService->loadDraft((string)$row['id']);$items[]=['id'=>$row['id'],'title'=>$loaded['offer']['title'],'offerNumber'=>$row['effective_offer_number'],'revision'=>(int)$row['revision_number'],'status'=>$row['status'],'netTotal'=>$loaded['offer']['calculation']['netTotal']??'0.00','accepted'=>$row['accepted_revision_id']!==null,'acceptedRevision'=>$row['accepted_revision_number']!==null?(int)$row['accepted_revision_number']:null,'acceptedNetTotal'=>$row['accepted_net_total'],'acceptedAt'=>$row['accepted_at']];}return$items;}
 /**
  * Ansprechpartner eines Auftrags festlegen (Phase 4.3): mehrere Personen, höchstens ein
  * Hauptansprechpartner. Neue Personen müssen aktive Ansprechpartner des Auftragskunden sein;
  * bereits zugeordnete bleiben auch nach Ende der Beziehung erhalten.
  *
  * @param array<string,mixed> $input contacts: list<{id, primary}>
  * @return array<string,mixed>
  */
 public function setContacts(string $id,array $input):array
 {
  $order=$this->orders->find($id)??throw new OrderValidationException(['Auftrag wurde nicht gefunden.']);
  $existing=array_column($this->orders->contacts($id),'contact_id');
  $rows=$this->contactInput($input['contacts']??[],(string)$order['customer_id'],$existing,$order['object_id']!==null?(string)$order['object_id']:null);
  $this->pdo->exec('BEGIN IMMEDIATE');try{$this->orders->replaceContacts($id,$rows,Clock::now());$this->pdo->commit();}catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw$e;}
  return$this->detail($id);
 }
 /**
  * Neue Personen: aktive Ansprechpartner des Auftragskunden oder Personen unter den objektbezogenen
  * Ansprechpartnern des Auftragsobjekts (Migration 0063). Eine Person wird dadurch weder Kunde noch
  * Auftraggeber oder Rechnungsempfänger.
  *
  * @param list<string> $existing bereits zugeordnete Kontakt-IDs (ohne erneute Beziehungsprüfung)
  * @return list<array{id:string,primary:bool}>
  */
 private function contactInput(mixed $contacts,string $customerId,array $existing,?string $objectId=null):array
 {
  $objectPersons=array_column((new ObjectContacts($this->pdo))->assignablePersons($objectId),'id');
  if(!is_array($contacts)||count($contacts)>20)throw new OrderValidationException(['Ungültige Ansprechpartner (höchstens 20).']);
  $partners=new BusinessPartnerInfo($this->pdo);$rows=[];$primary=0;
  foreach($contacts as $entry){
   $person=trim((string)(is_array($entry)?($entry['id']??''):$entry));if($person===''||isset($rows[$person]))continue;
   if(!in_array($person,$existing,true)&&!in_array($person,$objectPersons,true)&&($error=$partners->selectionError('customer',$customerId,$person,null,false))!==null)throw new OrderValidationException([$error]);
   $isPrimary=is_array($entry)&&(bool)($entry['primary']??false);$primary+=$isPrimary?1:0;
   $rows[$person]=['id'=>$person,'primary'=>$isPrimary];
  }
  if($primary>1)throw new OrderValidationException(['Höchstens ein Hauptansprechpartner je Auftrag.']);
  return array_values($rows);
 }
 /**
  * Zugeordnete Ansprechpartner mit Funktion (aus der Beziehung zum Auftragskunden) und
  * Kommunikationsdaten (Geschäftspartnerinformation des Auftrags, Konzept 7.3).
  *
  * Personen aus den objektbezogenen Ansprechpartnern tragen ihre Objektrolle als Funktion.
  *
  * @return list<array<string,mixed>>
  */
 private function contactList(string $orderId,string $customerId,?string $objectId=null,bool $businessOnly=false):array
 {
  $partners=new BusinessPartnerInfo($this->pdo);$customer=$partners->role('customer',$customerId);$objects=new ObjectContacts($this->pdo);$result=[];
  foreach($this->orders->contacts($orderId) as $row){
   $person=$partners->person((string)$row['contact_id'],$customer['contact_id']??null,$businessOnly);if($person===null)continue;
   $objectRole=$person['related']?'':$objects->rolesOf($objectId,$person['id']);
   $result[]=['id'=>$person['id'],'name'=>$person['name'],'function'=>$objectRole!==''?$objectRole.' (Objekt)':$person['function'],'primary'=>(int)$row['is_primary']===1,
    'phone'=>$person['phone'],'mobile'=>$person['mobile'],'email'=>$person['email'],'inactive'=>$person['archived']||(!$person['related']&&$objectRole==='')];
  }
  return$result;
 }
 /**
  * Objektbezogene Ansprechpartner des Auftragsobjekts (Ausführungsinformation, auch für Monteure im
  * Rahmen ihrer sichtbaren Aufträge): ohne archivierte Kontakte, ohne Buchlink.
  *
  * @return list<array<string,mixed>>
  */
 public function objectContacts(?string $objectId,bool $businessOnly=false):array
 {
  if($objectId===null)return[];
  $rows=array_filter((new ObjectContacts($this->pdo))->forObject($objectId,null,null,$businessOnly),static fn(array $c):bool=>$c['contactStatus']!=='archived');
  return array_values(array_map(static fn(array $c):array=>['id'=>$c['contactId'],'name'=>$c['name'],'organization'=>$c['organization'],'kind'=>$c['kind'],
   'function'=>$c['roleName'],'note'=>$c['note'],'primary'=>$c['primary'],'phone'=>$c['phone'],'mobile'=>$c['mobile'],'email'=>$c['email'],
   'assignable'=>$c['kind']==='individual'&&$c['contactStatus']==='active'],$rows));
 }
 private function exists(string $table,string $id):bool{return$this->row($table,$id)!==null;} private function row(string $table,string $id):?array{$s=$this->pdo->prepare("SELECT * FROM {$table} WHERE id=:id");$s->execute(['id'=>$id]);$r=$s->fetch();return is_array($r)?$r:null;}
 /** @param array<string,mixed> $r @return array<string,mixed> */ private function map(array $r):array{return['id'=>$r['id'],'orderNumber'=>$r['order_number'],'customerId'=>$r['customer_id'],'customerName'=>$r['customer_name']??'','customerNumber'=>$r['customer_number']??null,'objectId'=>$r['object_id'],'objectName'=>$r['object_name']??null,'objectNumber'=>$r['object_number']??null,'sourceOfferId'=>$r['source_offer_id'],'sourceOfferNumber'=>$r['source_offer_number']??null,'sourceRevision'=>(int)($r['source_revision']??0),'orderType'=>$r['order_type'],'title'=>$r['title'],'description'=>$r['description'],'orderDate'=>$r['order_date'],'status'=>$r['status'],'updatedAt'=>$r['updated_at'],'billingClosure'=>self::billingClosure($r)];}
}
