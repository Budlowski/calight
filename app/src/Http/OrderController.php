<?php
declare(strict_types=1);
namespace App\Http;
use App\Application\OrderService;
use App\Application\DailyReportService;
use App\Application\MaterialRequestService;
use App\Application\MeasurementService;
use App\Application\WorkReportService;
use App\Application\PurchaseOrderService;
use App\Application\ModuleService;
use App\Application\BillingService;
use App\Domain\Order\OrderOpenItemsException;
use App\Domain\Order\OrderValidationException;
use App\Security\ConfidentialDataFilter;
use App\View\View;
use JsonException;
final readonly class OrderController
{
 public function __construct(private View $view,private OrderService $service,private ?DailyReportService $dailyReports=null,private ?MaterialRequestService $materialRequests=null,private ?MeasurementService $measurements=null,private ?WorkReportService $workReports=null,private ?PurchaseOrderService $purchaseOrders=null,private ?ModuleService $modules=null,private ?BillingService $billing=null){}
 public function register(Router $r):void{
  $r->add('GET','/orders',fn():Response=>$this->page(fn()=> $this->view->render('orders/index',$this->service->referenceData())));
  $r->add('GET','/orders/{id}',fn(Request $q,array $p):Response=>$this->page(fn()=>$this->show((string)$p['id'])));
  $r->add('GET','/api/orders',fn(Request $q):Response=>$this->api(fn()=>Response::json(['data'=>$this->visible($this->service->page($this->listQuery($q->query),Session::user()??[]))])));
  $r->add('POST','/api/orders',fn(Request $q):Response=>$this->mutation($q,fn($d)=>$this->service->createRegie($d),201));
  $r->add('POST','/api/offers/{id}/order',fn(Request $q,array $p):Response=>$this->mutation($q,fn()=> $this->service->createFromOffer($p['id']),201));
  $r->add('POST','/api/orders/{id}/change-orders',fn(Request $q,array $p):Response=>$this->mutation($q,fn($d)=>$this->service->createChangeOrder($p['id'],(string)($d['title']??'')),201));
  $r->add('POST','/api/change-orders/{id}/accept',fn(Request $q,array $p):Response=>$this->mutation($q,fn($d)=>$this->service->acceptChangeOrder($p['id'],(string)($d['expectedStatus']??''))));
  // Ansprechpartner des Auftrags (Phase 4.3): mehrere, höchstens ein Hauptansprechpartner.
  $r->add('PUT','/api/orders/{id}/contacts',fn(Request $q,array $p):Response=>$this->mutation($q,fn($d)=>$this->service->setContacts($p['id'],$d)));
  $r->add('PATCH','/api/orders/{id}',fn(Request $q,array $p):Response=>$this->mutation($q,fn($d)=>$this->service->updateDetails($p['id'],$d,Session::user()??[])));
  // Mitarbeiterzuordnung (Sichtbarkeit für Monteure): lesen mit orders.read, ändern mit orders.write.
  $r->add('GET','/api/orders/{id}/employees',fn(Request $q,array $p):Response=>$this->api(fn()=>Response::json(['data'=>$this->service->employees($p['id'],Session::user()??[])])));
  $r->add('POST','/api/orders/{id}/employees',fn(Request $q,array $p):Response=>$this->mutation($q,fn($d)=>$this->service->assignEmployee($p['id'],(string)($d['employeeId']??''),true,Session::user()??[])));
  $r->add('DELETE','/api/orders/{id}/employees/{employee}',fn(Request $q,array $p):Response=>$this->mutation($q,fn()=>$this->service->assignEmployee($p['id'],(string)$p['employee'],false,Session::user()??[])));
  // Statuswechsel: offene Vorgänge → 409 mit openItems, erneuter Aufruf mit confirmOpen=true (Systemaudit F-02).
  $r->add('PATCH','/api/orders/{id}/status',function(Request $q,array $p):Response{try{return$this->mutation($q,fn($d)=>$this->service->changeStatus($p['id'],(string)($d['expectedStatus']??''),(string)($d['status']??''),($d['confirmOpen']??false)===true,Session::user()??[]));}catch(OrderOpenItemsException $e){return Response::json(['error'=>$e->getMessage(),'openItems'=>$e->items,'requiresConfirmation'=>true],409);}});
  // Abschlussprüfung (Phase 5.5.5): Sperren, bestätigbare Vorgänge und Hinweise für den Abschlussdialog.
  $r->add('GET','/api/orders/{id}/closure-check',fn(Request $q,array $p):Response=>$this->api(fn()=>Response::json(['data'=>$this->service->closureCheck($p['id'],Session::user()??[])])));
  // Kaufmännischer Abschluss (Phase 5.1): offene Vorgänge → 409 mit openItems, erneuter Aufruf mit confirmOpen=true und Begründung.
  $r->add('POST','/api/orders/{id}/billing/close',function(Request $q,array $p):Response{try{return$this->mutation($q,fn($d)=>$this->service->closeBilling($p['id'],(string)($d['kind']??''),(string)($d['reason']??''),($d['confirmOpen']??false)===true,Session::user()??[]));}catch(OrderOpenItemsException $e){return Response::json(['error'=>$e->getMessage(),'openItems'=>$e->items,'requiresConfirmation'=>true],409);}});
  // Wiedereröffnung der Abrechnung: nur Administratoren (Prüfung im Service), Begründung Pflicht.
  $r->add('POST','/api/orders/{id}/billing/reopen',fn(Request $q,array $p):Response=>$this->mutation($q,fn($d)=>$this->service->reopenBilling($p['id'],(string)($d['expectedKind']??''),(string)($d['reason']??''),Session::user()??[])));
  // Löschen versehentlich angelegter Aufträge ohne Folgedaten (Phase 5.9.1, FUNC-003): Prüfung und Löschung mit Nummernbestätigung.
  $r->add('GET','/api/orders/{id}/deletion-check',fn(Request $q,array $p):Response=>$this->api(fn()=>Response::json(['data'=>$this->service->deletionCheck($p['id'])])));
  $r->add('DELETE','/api/orders/{id}',fn(Request $q,array $p):Response=>$this->mutation($q,fn($d)=>$this->service->deleteOrder($p['id'],(string)($d['confirmNumber']??''),(string)($d['reason']??''),Session::user()??[])));
  // Rücknahme um einen Schritt: nur Administratoren (Prüfung im Service), Begründung Pflicht.
  $r->add('POST','/api/orders/{id}/status/revert',fn(Request $q,array $p):Response=>$this->mutation($q,fn($d)=>$this->service->revertStatus($p['id'],(string)($d['expectedStatus']??''),(string)($d['reason']??''),Session::user()??[])));
 }
 /**
  * Auftragsdetail als zentrale Arbeitsoberfläche. Bereiche abgeschalteter Module erscheinen nur,
  * wenn bereits Daten vorhanden sind (lesend, ohne Anlegeaktionen). Alle Werte stammen aus den
  * bestehenden Diensten; keine eigene Auftragsfachlogik.
  */
 private function show(string $id):Response
 {
  $actor=Session::user()??[];
  $order=$this->service->readableDetail($id,$actor);
  $orderObjects=$this->service->objectsForOrderEdit($order['objectId']!==null?(string)$order['objectId']:null);
  $workTracking=$this->modules===null||$this->modules->isEnabled('work_tracking');
  $procurement=$this->modules===null||$this->modules->isEnabled('procurement');
  $reportPage=$this->dailyReports!==null&&Session::can('reports.read')?$this->dailyReports->page(['order'=>$id,'per_page'=>'10'],$actor):['items'=>[],'total'=>0];
  // Eine Stundenaggregation aus time_entries für Übersicht und Ausführung; Kosten nur mit costs.read.
  $hours=$this->dailyReports?->orderHours($id)??['hours'=>'0.000','approvedHours'=>'0.000','provisionalHours'=>'0.000','bySource'=>[],'costs'=>'0.00','costsComplete'=>true];
  if(!Session::can('costs.read'))unset($hours['costs'],$hours['costsComplete']);
  $purchasePage=$this->purchaseOrders!==null&&Session::can('purchases.read')?$this->purchaseOrders->page(['order'=>$id,'per_page'=>'25'],$actor):null;
  $purchaseCosts=$purchasePage!==null&&Session::can('costs.read')?$this->purchaseOrders?->costsByOrder($id,$actor):null;
  $measurementOverview=$this->measurements!==null&&Session::can('measurements.read')?$this->measurements->forOrder($id,$actor):null;
  // Phase 5.4.1: Leistungsverzeichnis und Leistungsstand aus der zentralen Berechnung (OrderProgress).
  $orderProgress=$measurementOverview!==null&&$measurementOverview['measurable']?$this->measurements?->orderProgress($id,$actor,["commercial"=>true]):null;
  // Abrechnungskennzahlen für die Übersicht aus demselben Dienst wie der Reiter „Abrechnung“.
  $billingOverview=null;
  if($this->billing!==null&&Session::can('billing.read')&&Session::can('commercial.read')){try{$billingOverview=$this->billing->orderOverview($id,$actor);}catch(OrderValidationException|AccessDeniedException){$billingOverview=null;}}
  // Abschlussprüfung (Phase 5.5.5) für den Handlungsbedarf: nur bei operativ abgeschlossenen, kaufmännisch offenen Aufträgen.
  $closureCheck=null;
  if($billingOverview!==null&&($order['canCloseBilling']??false)===true&&Session::can('billing.close')){try{$closureCheck=$this->service->closureCheck($id,$actor);}catch(OrderValidationException|AccessDeniedException){$closureCheck=null;}}
  // Kalkulierte Stunden und Kosten aus Grundlage und angenommenen Nachträgen (interne Kalkulation): nur mit costs.read.
  $planned=Session::can('costs.read')?$this->service->plannedEffort($id):null;
  if($planned!==null)$planned['consumption']=\App\Domain\Order\PlannedEffort::consumption($planned['hours'],(string)$hours['hours']);
  // Ohne commercial.read (Monteure) keine Preise, Auftrags-, Nachtrags- und Aufmaßsummen – auch nicht im HTML.
  if(!Session::can('commercial.read')){$order=ConfidentialDataFilter::salesValues($order);if($measurementOverview!==null)$measurementOverview=ConfidentialDataFilter::salesValues($measurementOverview);if($orderProgress!==null)$orderProgress=ConfidentialDataFilter::salesValues($orderProgress);}
  return$this->view->render('orders/show',[
   'order'=>$order,
   'orderObjects'=>$orderObjects,
   'commercial'=>Session::can('commercial.read'),
   'closureCheck'=>$closureCheck,
   // RC-009: „Auftrag löschen“ nur, wenn keine Folgedaten bestehen (Server prüft beim Löschen erneut).
   'orderDeletable'=>Session::can('orders.write')&&$order['status']==='open'?$this->service->deletionCheck($id)['deletable']:false,
   'modulesActive'=>['work_tracking'=>$workTracking,'procurement'=>$procurement],
   // Mengenentscheidungen (Phase 5.5.1): nur mit Abrechnungsrecht und aktivem Modul; Sperre bei Abschluss prüft der Dienst.
   'canDecideQuantities'=>Session::can('billing.write')&&Session::can('commercial.read')&&($this->modules===null||$this->modules->isEnabled('billing'))&&($orderProgress['totals']['commercial']??false)===true,
   'dailyReports'=>$reportPage['items'],'dailyReportTotal'=>(int)$reportPage['total'],
   'materialRequests'=>$this->materialRequests?->openForOrder($id,$actor)??[],
   'workReports'=>$this->workReports!==null&&Session::can('workreports.read')?$this->workReports->forOrder($id,$actor):null,
   'measurementOverview'=>$measurementOverview,
   // Entfallene Leistung in Aufmaßentwürfen (Übergabe an das Büro, ohne Werte).
   'pendingResumptions'=>$measurementOverview!==null?$this->measurements?->pendingResumptions($id)??[]:[],
   'orderProgress'=>$orderProgress,
   'billingOverview'=>$billingOverview,
   'plannedEffort'=>$planned,
   'orderHours'=>$hours,
   'purchaseOrders'=>$purchasePage,
   'purchaseCosts'=>$purchaseCosts,
  ]);
 }
 private function page(callable $h):Response{return Session::user()===null?Response::redirect('/login'):$h();}
 private function api(callable $h):Response{return Session::user()===null?Response::json(['error'=>'Anmeldung erforderlich.'],401):$h();}
 private function mutation(Request $q,callable $op,int $status=200):Response{return$this->api(function()use($q,$op,$status){if(!Session::verifyCsrf($q->headers['x-csrf-token']??null))throw new CsrfException('Sicherheitsprüfung fehlgeschlagen.');try{$d=$q->body===''?[]:json_decode($q->body,true,flags:JSON_THROW_ON_ERROR);}catch(JsonException){throw new OrderValidationException(['Ungültiger JSON-Anfrageinhalt.']);}if(!is_array($d))throw new OrderValidationException(['Der Anfrageinhalt muss ein Objekt sein.']);return Response::json(['data'=>$this->visible($op($d))],$status);});}
 /** Sortierung nach Summe würde die Größenordnung verraten: ohne commercial.read nicht zulässig. @param array<string,mixed> $query @return array<string,mixed> */
 private function listQuery(array $query):array{if(!Session::can('commercial.read')&&($query['sort']??'')==='total')unset($query['sort'],$query['dir']);return$query;}
 /** @param array<string,mixed> $data @return array<string,mixed> */
 private function visible(array $data):array{return Session::can('commercial.read')?$data:ConfidentialDataFilter::salesValues($data);}

}
