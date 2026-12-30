<?php
$title='Auftrag '.$order['orderNumber'];
$contentClass='content-wide';
$canWriteOrders=\App\Http\Session::can('orders.write');
$canWriteReports=\App\Http\Session::can('reports.write');
// Operativer Status und kaufmännischer Abschluss getrennt (Phase 5.1); „invoiced“ nur noch historisch im Verlauf.
$labels=\App\Application\OrderWorkRules::STATUS_LABELS+\App\Application\OrderWorkRules::HISTORICAL_STATUS_LABELS;
$canSeeBilling=\App\Http\Session::can('commercial.read');
$canCloseBilling=$canSeeBilling&&\App\Http\Session::can('billing.close')&&(bool)($order['canCloseBilling']??false);
$billingClosure=$canSeeBilling?($order['billingClosure']??null):null;
$billingClosed=$billingClosure!==null;
$billingHistory=$canSeeBilling?($order['billingHistory']??[]):[];
$acceptsChanges=(bool)($order['acceptsChanges']??true);
$offerLabels=['draft'=>'Entwurf','submitted'=>'Abgegeben','commissioned'=>'Angenommen','rejected'=>'Abgelehnt','discarded'=>'Verworfen'];
// Statusregeln zentral (OrderWorkRules): neue Leistungen nur bei offen/in Bearbeitung, Rücknahme nur Administratoren.
$next=\App\Application\OrderWorkRules::FORWARD;
$forwardTargets=\App\Application\OrderWorkRules::forwardTargets($order);
$revert=\App\Application\OrderWorkRules::REVERT;
$acceptsNewWork=(bool)($order['acceptsNewWork']??true);
$isAdmin=(\App\Http\Session::user()['role']??'')==='admin';
$money=static function(?string $value):string{
    if($value===null)return '–';
    $negative=str_starts_with($value,'-');$unsigned=ltrim($value,'+-');[$whole,$fraction]=array_pad(explode('.',$unsigned,2),2,'');
    $whole=preg_replace('/(?<=\d)(?=(?:\d{3})+$)/','.',$whole)??$whole;
    return($negative?'-':'').$whole.','.str_pad(substr($fraction,0,2),2,'0').' €';
};
?>
<div id="order-detail" class="order-detail-page" data-id="<?= $escape($order['id']) ?>" data-status="<?= $escape($order['status']) ?>" data-updated-at="<?= $escape($order['updatedAt']) ?>" data-csrf="<?= $escape($csrfToken) ?>">
    <nav class="breadcrumb" aria-label="Brotkrümelnavigation"><ol><li><a href="/orders">Aufträge</a></li><?php if($order['objectId']!==null): ?><li><a href="/objects/<?= $escape(rawurlencode((string)$order['objectId'])) ?>"><?= $escape((string)$order['objectName']) ?></a></li><?php endif; ?><li aria-current="page"><?= $escape($order['orderNumber']) ?></li></ol></nav>

    <section class="card order-header-card">
        <div class="page-heading order-detail-heading">
            <div class="order-heading-main">
                <h1><span class="order-heading-number"><?= $escape($order['orderNumber']) ?></span><span aria-hidden="true"> · </span><span data-order-title><?= $escape($order['title']) ?></span></h1>
                <div class="document-status-line"><span class="status-badge status-<?= $escape($order['status']) ?>" title="Operativer Status"><?= $escape($labels[$order['status']]) ?></span><?php if($canSeeBilling): ?><?php if($billingClosed): ?><span class="status-badge status-billing-closed" title="Kaufmännischer Status<?= $billingClosure['closedAt']?' · seit '.$escape((new DateTimeImmutable($billingClosure['closedAt']))->format('d.m.Y')):'' ?>"><?= $escape($billingClosure['label']) ?></span><?php else: ?><span class="status-badge status-billing-open" title="Kaufmännischer Status"><?= $escape(\App\Application\OrderWorkRules::BILLING_OPEN_LABEL) ?></span><?php endif; ?><?php endif; ?><span><?= $escape($order['orderType']==='offer'?'Angebotsauftrag':'Regieauftrag') ?></span></div>
                <?php // Phase 5.4.2: Stammdaten dauerhaft im Kopf (auch beim Wechsel der Bereiche sichtbar). ?>
                <dl class="order-head-facts">
                    <div><dt>Kunde</dt><dd><?php if(\App\Http\Session::can('contacts.read')): ?><a href="/customers/<?= $escape(rawurlencode((string)$order['customerId'])) ?>"><?= $escape($order['customerName']) ?></a><?php else: ?><?= $escape($order['customerName']) ?><?php endif; ?></dd></div>
                    <div><dt>Objekt</dt><dd data-order-object><?php if($order['objectId']!==null): ?><a href="/objects/<?= $escape(rawurlencode((string)$order['objectId'])) ?>"><?= $escape(trim((string)($order['objectNumber']??'').' · '.(string)($order['objectName']??''),' ·')) ?></a><?php else: ?><span class="muted">–</span><?php endif; ?></dd></div>
                    <div><dt>Auftragsdatum</dt><dd><?= $escape((new DateTimeImmutable($order['orderDate']))->format('d.m.Y')) ?></dd></div>
                    <?php if($order['orderType']==='offer'&&($order['sourceOfferId']??null)!==null): ?><div><dt>Angebot</dt><dd><a href="/offers/<?= $escape(rawurlencode((string)$order['sourceOfferId'])) ?>"><?= $escape((string)$order['sourceOfferNumber']) ?><?= $order['sourceRevision']>0?' · Rev. '.$escape((string)$order['sourceRevision']):'' ?></a></dd></div><?php endif; ?>
                </dl>
            </div>
            <div class="order-detail-actions">
                <?php if($canWriteOrders): ?><button class="button button-light" type="button" data-edit-order data-icon="square-pen">Bearbeiten</button><?php endif; ?>
                <?php // RC-009: offene Regieaufträge zusätzlich direkt abschließen (Hauptaktion), „In Bearbeitung“ bleibt wählbar.
                if($canWriteOrders): foreach($forwardTargets as $target): $direct=$target==='completed'&&$order['status']==='open'; ?><button class="button<?= $direct||count($forwardTargets)===1?'':' button-light' ?>" type="button" data-next-status="<?= $escape($target) ?>" data-next-status-label="<?= $escape($labels[$target]) ?>"<?= $target==='completed'?' data-complete-order':'' ?> data-icon="<?= $target==='completed'?'clipboard-check':'refresh-cw' ?>"><?= $escape($target==='completed'?'Auftrag abschließen':$labels[$target].' setzen') ?></button><?php endforeach; endif; ?>
                <?php if($canCloseBilling): ?><button class="button" type="button" data-billing-close data-icon="clipboard-check">Kaufmännisch abschließen</button><?php endif; ?>
                <?php if($billingClosed&&$isAdmin&&$billingClosure['kind']!==null): ?><button class="button button-light" type="button" data-billing-reopen="<?= $escape($billingClosure['kind']) ?>" data-icon="undo-2">Abrechnung wieder öffnen</button><?php endif; ?>
                <?php if($canWriteOrders&&$isAdmin&&!$billingClosed&&$acceptsChanges&&isset($revert[$order['status']])): ?><button class="button button-light" type="button" data-revert-status="<?= $escape($revert[$order['status']]) ?>" data-revert-status-label="<?= $escape($labels[$revert[$order['status']]]) ?>" data-icon="undo-2">Zurück auf „<?= $escape($labels[$revert[$order['status']]]) ?>“</button><?php endif; ?>
                <?php // RC-009: Löschen nur anbieten, wenn keine Folgedaten bestehen (Prüfung OrderService::deletionCheck; der Server prüft erneut).
                if($canWriteOrders&&$order['status']==='open'&&!$billingClosed&&($orderDeletable??true)): ?><button class="button button-danger-light" type="button" data-delete-order data-order-number="<?= $escape((string)$order['orderNumber']) ?>" data-icon="trash">Auftrag löschen</button><?php endif; ?>
            </div>
        </div>
        <?php if(!$acceptsNewWork): ?><details class="notice notice-warning order-status-notice notice-compact"><summary>Auftrag <?= $escape(mb_strtolower($labels[$order['status']])) ?>: keine neuen Erfassungen</summary><p>Dieser Auftrag ist <?= $escape(mb_strtolower($labels[$order['status']])) ?>. Neue Zeitbuchungen, Tagesberichte, Rapporte, Aufmaße und Materialanforderungen sind nicht mehr möglich. <?= $acceptsChanges?'Bestehende Entwürfe und Korrekturen bleiben möglich':'Der Auftrag ist kaufmännisch abgeschlossen: Rapportbewertungen, Korrekturen, Aufmaßabschlüsse und Nachträge sind gesperrt' ?>; Lieferantenrechnungen, Gutschriften, Lieferungen und Kostenkorrekturen bleiben zulässig.</p></details><?php endif; ?>
        <p class="order-description" data-order-description<?= $order['description']===''?' hidden':'' ?>><?= $escape($order['description']) ?></p>
        <form class="order-edit-form" data-order-edit hidden novalidate>
            <div class="form-grid order-edit-fields">
                <label>Auftragsbezeichnung<input name="title" maxlength="200" required value="<?= $escape($order['title']) ?>"></label>
                <label>Objekt (optional)<select name="objectId"><option value="">Kein Objekt</option><?php foreach($orderObjects as $object): ?><option value="<?= $escape($object['id']) ?>"<?= $object['id']===$order['objectId']?' selected':'' ?>><?= $escape(trim((string)($object['object_number']??'').' · '.$object['name'],' ·').($object['status']==='archived'?' (archiviert)':'')) ?></option><?php endforeach; ?></select></label>
                <label>Auftragsbeschreibung (optional)<textarea name="description" maxlength="5000" rows="3"><?= $escape($order['description']) ?></textarea></label>
            </div>
            <p class="field-error" data-order-edit-error hidden></p>
            <div class="form-actions form-actions-end"><button class="button button-light" type="button" data-cancel-order-edit>Abbrechen</button><button class="button" type="submit" data-icon="save">Speichern</button></div>
        </form>
    </section>


<?php
// Informationsarchitektur des Auftrags (Phase 5.4.1, überarbeitet in 5.4.2). Es gibt fünf Hauptbereiche
// ohne verschachtelte Reiter: Übersicht · Leistungen · Ausführung · Abrechnung · Dokumente.
// Alle Werte stammen aus den Fachdiensten (OrderProgress, BillingCalculator, PlannedEffort);
// das Template formatiert nur und berechnet höchstens Balkenbreiten aus diesen Werten.
// Ohne commercial.read sind alle Wertangaben bereits serverseitig entfernt (ConfidentialDataFilter);
// Balken nach Wert werden dann nicht ausgegeben, auch nicht als Breite oder Attribut.
$workTracking=$modulesActive['work_tracking']??true;
$procurement=$modulesActive['procurement']??true;
$hasExecutionData=($dailyReportTotal??0)>0||($workReports??[])!==[];
$purchaseItems=$purchaseOrders['items']??[];
$purchaseTotal=(int)($purchaseOrders['total']??0);
$showWork=($workTracking&&(\App\Http\Session::can('reports.read')||\App\Http\Session::can('workreports.read')))||$hasExecutionData;
$showMaterial=($procurement&&(\App\Http\Session::can('reports.read')||$purchaseOrders!==null))||($materialRequests??[])!==[]||$purchaseTotal>0;
$showExecution=$showWork||$showMaterial;
$showBilling=\App\Http\Session::can('billing.read')&&\App\Http\Session::can('commercial.read');
$commercial=$commercial??true;
$tabs=array_filter([
    'overview'=>'Übersicht',
    'services'=>'Leistungen',
    'execution'=>$showExecution?'Ausführung':null,
    'billing'=>$showBilling?'Abrechnung':null,
    'documents'=>'Dokumente',
]);
$openMaterial=count($materialRequests??[]);
// Anzeigeformate: Mengen und Stunden ohne überflüssige Nachkommastellen (50 m statt 50,000 m).
$number=static function(?string $value,int $scale=3):string{
    if($value===null||$value==='')return '–';
    $text=number_format((float)$value,$scale,',','.');
    return str_contains($text,',')?rtrim(rtrim($text,'0'),','):$text;
};
$hours=static fn(string $value):string=>$number($value,2).' h';
$percent=static fn(?string $value):string=>$value===null?'–':number_format((float)$value,2,',','.').' %';
// CSP-sichere Balkenbreiten (bar-pct-0 … bar-pct-100) wie in der Kalkulationsübersicht des Angebotseditors.
$bar=static function(float $part,float $whole):string{if($whole<=0||$part<=0)return 'bar-pct-0';return 'bar-pct-'.max(1,min(100,(int)round($part/$whole*100)));};
$progress=$orderProgress??null;
$totals=$progress['totals']??null;
$mo=$measurementOverview??null;
$billingSummary=$billingOverview['summary']??null;
// Abrechnung aus Aufmaßen (Phase 5.5.2): jetzt abrechenbar, Überabrechnung, Abrechnungsstand je Aufmaß.
$positionBilling=$billingOverview['positionBilling']??null;
$canBillServices=$positionBilling!==null&&($billingOverview['permissions']['create']??false)===true&&!($billingOverview['review']['pending']??false);
$measurementBilling=[];
foreach($positionBilling['measurements']??[] as $entry)$measurementBilling[$entry['id']]=$entry;
$reportBilling=$billingOverview['workReportBilling']['totals']??null;
$reportBillingStates=array_column($billingOverview['workReportBilling']['reports']??[],null,'id');
$hasReportBilling=($billingOverview['workReportBilling']['reports']??[])!==[];
// „Jetzt abrechenbar“ (Phase 5.5.2.2): überall dieselbe Summe wie im Abrechnungsreiter – Aufmaße plus Rapporte.
$measurementAvailable=(string)($positionBilling['availableValue']??'0.00');
$reportAvailable=$hasReportBilling?(string)($reportBilling['availableAmount']??'0.00'):'0.00';
$nowAvailable=(string)\Brick\Math\BigDecimal::of($measurementAvailable)->plus($reportAvailable)->toScale(2);
$nowParts=[];
// RC-010: Herleitung der bewerteten Rapportleistung (abrechenbar, nicht abrechenbar, ausgebucht) – Werte aus WorkReportBillingState.
$reportValueHint=static function(array $t)use($money):string{
    $parts=['davon abrechenbar '.$money($t['billableAmount'])];
    $notBillable=(float)$t['evaluatedAmount']-(float)$t['billableAmount'];
    if($notBillable>0.004)$parts[]='nicht abrechenbar '.$money((string)\Brick\Math\BigDecimal::of($t['evaluatedAmount'])->minus($t['billableAmount'])->toScale(2));
    if((float)$t['waivedAmount']>0)$parts[]='ausgebucht '.$money($t['waivedAmount']);
    return implode(' · ',$parts);
};
if((float)$measurementAvailable>0)$nowParts[]='Aufmaße '.$money($measurementAvailable);
if((float)$reportAvailable>0)$nowParts[]='Rapporte '.$money($reportAvailable);
// Auftragsprognose (Phase 5.5.2.3): Vertrags-/Mengenprognose plus erwarteter Erlös aus zusätzlich abrechenbaren
// Rapportleistungen; unabhängig von Entwurf, Vorbereitung und Rechnungserfassung (siehe BILLING_MEASUREMENT_CONCEPT 21.2).
$reportForecast=$hasReportBilling?(string)($reportBilling['forecastAmount']??'0.00'):'0.00';
// Phase 5.5.3: zentrale Erlösprognose (BillingService::forecast) – zusätzlich abzüglich endgültiger Nachlässe aus Korrekturen.
$forecastData=$billingOverview['forecast']??null;
$forecastDeduction=$forecastData!==null?(string)$forecastData['deductionValue']:'0.00';
$orderForecast=$forecastData!==null?(string)$forecastData['total']:($totals!==null&&$commercial?(string)\Brick\Math\BigDecimal::of((string)$totals['forecastValue'])->plus($reportForecast)->toScale(2):null);
$forecastLabel=static function(bool $overrun,bool $reports,bool $omitted)use($forecastDeduction):string{$parts=array_filter([$overrun?'Mehrmengen':'',$reports?'Rapporten':'']);$text=$parts!==[]?'Inkl. '.implode(' und ',$parts):'Entspricht dem Auftragswert';$minus=array_filter([$omitted?'Entfall':'',(float)$forecastDeduction>0?'Nachlässe':'']);return $minus!==[]?($parts!==[]?$text.', abzgl. ':'Abzgl. ').implode(' und ',$minus):$text;};
$canBillNow=($billingOverview['permissions']['create']??false)===true&&!($billingOverview['review']['pending']??false);
$invoiceCount=(int)($billingSummary['counts']['invoices']??$billingSummary['counts']['booked']??0);
$invoicedHint=$billingSummary===null?'':(!$billingSummary['invoicedComplete']?'bekannte Teilsumme':($invoiceCount>0?$countLabel($invoiceCount,'erfasste Rechnung','erfasste Rechnungen'):'noch keine Rechnung'));
$billingDrafts=array_values(array_filter($billingOverview['billings']??[],static fn(array $b):bool=>($b['status']??'')==='draft'));
$planned=$plannedEffort??null;
$measurementLabels=['draft'=>'Entwurf','completed'=>'Abgeschlossen'];
$workReportLabels=['draft'=>'Entwurf','submitted'=>'Eingereicht','processed'=>'Bewertet'];
$draftMeasurements=$mo!==null?count(array_filter($mo['measurements'],static fn(array $m):bool=>$m['status']==='draft')):0;
$submittedReports=count(array_filter($workReports??[],static fn(array $r):bool=>$r['status']==='submitted'));
$pendingAddenda=count(array_filter($order['changeOrders'],static fn(array $c):bool=>!$c['accepted']&&$c['status']==='submitted'));
$isOffer=$order['orderType']==='offer';
$determinable=$totals!==null&&$commercial&&$totals['determinable'];
// Auftragsgrundlage: Anzahl Titel und Positionen.
$basisCounts=['titles'=>0,'positions'=>0];
$countNodes=static function(array $nodes)use(&$countNodes,&$basisCounts):void{foreach($nodes as $node){if(!is_array($node))continue;if(($node['type']??'')==='title'){$basisCounts['titles']++;$countNodes(is_array($node['children']??null)?$node['children']:[]);}elseif(($node['type']??'')==='position')$basisCounts['positions']++;}};
if(is_array($order['basis']['nodes']??null))$countNodes($order['basis']['nodes']);
elseif($progress!==null)foreach($progress['sources'] as $source)if(!$source['addendum']){$walkCount=static function(array $nodes)use(&$walkCount,&$basisCounts):void{foreach($nodes as $node){if($node['kind']==='title'){$basisCounts['titles']++;$walkCount($node['children']);}else $basisCounts['positions']++;}};$walkCount($source['nodes']);}

// Handlungsbedarf (Gestaltung wie im Dashboard): nur handlungsrelevante Hinweise mit Ziel; normale
// Zwischenstände erzeugen keine Warnung. Stufen: warning (zu klären) bzw. info (dezenter Hinweis).
// Ziele: „bereich:abschnitt[:filter]“ (order-detail.js) oder „#selector“ für Kopfaktionen.
$attention=[];
$add=static function(string $level,string $icon,string $title,string $detail,string $target,string $action)use(&$attention):void{$attention[]=compact('level','icon','title','detail','target','action');};
if($order['status']==='open'&&$canWriteOrders&&count(array_filter($workReports??[],static fn(array $r):bool=>$r['status']!=='draft'))>0){
    // RC-009: Bereits vollständig abgerechnete Regiearbeiten brauchen keine Freigabe mehr, sondern den Abschluss.
    $regieBilled=$order['orderType']==='regie'&&$reportBilling!==null&&$hasReportBilling&&(float)$reportAvailable===0.0&&(float)($reportBilling['reservedAmount']??0)===0.0
        &&(float)($reportBilling['billedAmount']??0)>0&&count(array_filter($workReports??[],static fn(array $r):bool=>$r['status']==='submitted'))===0;
    if($regieBilled)$add('info','clipboard-check','Regiearbeiten vollständig abgerechnet','Der Auftrag kann direkt abgeschlossen werden; eine Freigabe für Monteure ist dafür nicht nötig.','#complete-order','Abschließen');
    else $add('warning','user-check','Auftrag noch nicht freigegeben','Es liegen eingereichte Rapporte vor; Monteure sehen den Auftrag erst ab „In Bearbeitung“.'.($order['orderType']==='regie'?' Erledigte Regiearbeiten können auch direkt abgeschlossen werden.':''),'#next-status','Status prüfen');
}
// Kaufmännische Mengensicht (Phase 5.5.1): Handlungsbedarf aus Mengenentscheidungen statt bloßer Überschreitung.
$qc=($totals['commercial']??false)===true;
$qcc=$qc?$totals['commercialCounts']:[];
if($qc){
    if($qcc['overrun_unclarified']>0)$add('warning','triangle-alert','Ungeklärte Mehrmengen',$countLabel((int)$qcc['overrun_unclarified'],'Position','Positionen').' · möglich '.$money($totals['unclarifiedOverrunValue']).' netto','services:lv:overrun_unclarified','Entscheiden');
    if($qcc['overrun_deferred']+$qcc['shortfall_pending']>0)$add('warning','info','Mengen in Klärung',$countLabel((int)($qcc['overrun_deferred']+$qcc['shortfall_pending']),'Position','Positionen').((float)$totals['deferredOverrunValue']>0?' · '.$money($totals['deferredOverrunValue']).' netto zurückgestellt':''),'services:lv:in_clarification','Klären');
    if($qcc['conflict']>0)$add('warning','triangle-alert','Mengenkonflikte',$countLabel((int)$qcc['conflict'],'Position','Positionen').': Entscheidung nach Aufmaßkorrektur oder Nachtragsablehnung anpassen','services:lv:conflict','Prüfen');
    if($qcc['transfer_pending']>0)$add('info','file-plus','Ausstehende Überträge in Nachträge',$countLabel((int)$qcc['transfer_pending'],'Position','Positionen').' · '.$money($totals['pendingTransferValue']).' netto','services:lv:transfer_pending','Öffnen');
    if($qcc['alternative_unconfirmed']>0)$add('info','clipboard-check','Alternativpositionen ausgeführt',$countLabel((int)$qcc['alternative_unconfirmed'],'Position','Positionen').' ohne bestätigte Beauftragung','services:lv:alternative_unconfirmed','Bestätigen');
}elseif($totals!==null&&$totals['counts']['overrun']>0)
    $add('warning','triangle-alert','Mengenüberschreitungen',$countLabel((int)$totals['counts']['overrun'],'Position','Positionen').($commercial?' · '.$money($totals['overrunValue']).' netto':''),'services:lv:overrun','Prüfen');
if($positionBilling!==null){
    if((int)$positionBilling['overbilledCount']>0)$add('warning','triangle-alert','Überabrechnung nach Korrektur',$countLabel((int)$positionBilling['overbilledCount'],'Position','Positionen').' · '.$money($positionBilling['overbilledValue']).' netto mehr abgerechnet als ausgeführt; per Rechnungskorrektur klären','billing','Prüfen');
}
if((float)$nowAvailable>0)$add('info','badge-euro','Leistungen abrechenbar',$money($nowAvailable).' netto'.($nowParts!==[]?' · '.implode(' · ',$nowParts):'').((float)($billingSummary['openProgressNetTotal']??0)>0?' · offene Abschläge '.$money($billingSummary['openProgressNetTotal']).' beachten':''),'billing',$canBillNow?'Abrechnen':'Öffnen');
foreach($pendingResumptions??[] as $draft)$add('warning','ruler','Entfallene Leistung erfasst',$draft['title'].': '.implode(', ',$draft['positions']).' – Wiederaufnahme beim Abschluss klären','services:measurements','Prüfen');
if($submittedReports>0)$add('warning','clipboard-check','Rapporte zur Bewertung',$countLabel($submittedReports,'Rapport eingereicht','Rapporte eingereicht'),'execution:work-reports','Bewerten');
if($draftMeasurements>0)$add('info','ruler','Aufmaßentwürfe',$countLabel($draftMeasurements,'Entwurf noch nicht abgeschlossen','Entwürfe noch nicht abgeschlossen'),'services:measurements','Öffnen');
if($pendingAddenda>0)$add('info','file-plus','Nachträge offen',$countLabel($pendingAddenda,'Nachtrag wartet','Nachträge warten').' auf Annahme','services:addenda','Öffnen');
if($billingSummary!==null){
    $counts=$billingSummary['counts'];
    if(($counts['prepared']??0)>0)$add('warning','badge-euro','Vorbereitete Abrechnungen',$countLabel((int)$counts['prepared'],'Abrechnung wartet','Abrechnungen warten').' auf die erfasste Rechnung','billing','Erfassen');
    // Entwürfe einzeln mit Umfang, damit erkennbar ist, was fertigzustellen ist.
    foreach($billingDrafts as $billingDraft)$add('info','badge-euro','Abrechnungsentwurf fertigstellen',$billingDraft['title'].' · '.$countLabel((int)($billingDraft['lineCount']??0),'Position','Positionen').' · '.$money($billingDraft['draftNetTotal']??'0.00').' netto'.(($billingOverview['effectiveRecipient']??null)===null?' · Rechnungsanschrift fehlt':''),'billing','Öffnen');
    if($billingDrafts===[]&&($counts['draft']??0)>0)$add('info','badge-euro','Abrechnungsentwürfe',$countLabel((int)$counts['draft'],'Entwurf','Entwürfe').' in Bearbeitung','billing','Öffnen');
    if((float)$billingSummary['unassignedNetTotal']>0)$add('info','badge-euro','Leistungszuordnung abschließen',$countLabel((int)($counts['unassigned']??0),'Rechnung','Rechnungen').' · '.$money($billingSummary['unassignedNetTotal']).' netto ohne Leistungszuordnung','billing','Zuordnen');
    if(($billingOverview['review']['pending']??false)===true)$add('warning','history','Abrechnungsstand ungeprüft','Übernommener Altbestand: bestehende Rechnungen erfassen und Stand prüfen','billing','Prüfen');
}
// Phase 5.5.5: nach dem operativen Abschluss ergänzt die Abschlussprüfung, was oben noch nicht steht – eingeordnete
// Differenzen und Restleistungen – und meldet „Kaufmännischen Abschluss prüfen“, sobald nichts mehr sperrt.
if(($closureCheck??null)!==null){
    foreach($closureCheck['blockers'] as $entry)if($entry['key']==='difference')$add('warning','badge-euro','Rechnungsdifferenz einordnen',$entry['label'],$entry['target'],$entry['action']);
    foreach($closureCheck['confirm'] as $entry)if($entry['key']==='open_remaining')$add('info','ruler','Restleistungen klären',$countLabel((int)$entry['count'],'Position','Positionen').' mit offener Restmenge ohne Mindermengenentscheidung',$entry['target'],$entry['action']);
    if($closureCheck['blockers']===[])$add('info','clipboard-check','Kaufmännischen Abschluss prüfen','Keine offenen Abrechnungsvorgänge mehr','#billing-close','Abschließen');
}
if($totals!==null&&$totals['determinable']&&$totals['counts']['notStarted']===0&&$totals['counts']['partial']===0&&$order['status']==='in_progress')
    $add('info','clipboard-check','Alle Positionen aufgemessen','Operativen Abschluss des Auftrags prüfen','services:lv','Ansehen');
if($showWork&&$totals!==null&&$totals['counts']['started']>0&&(float)$orderHours['hours']===0.0)
    $add('info','clock-3','Noch keine Arbeitszeiten erfasst','Leistungen sind bereits aufgemessen','execution','Ansehen');
$attentionLevel=in_array('warning',array_column($attention,'level'),true)?'warning':'info';
?>
    <nav class="tabs order-tabs" aria-label="Auftragsbereiche" role="tablist">
        <?php foreach($tabs as $key=>$label): ?><button class="tab-button<?= $key==='overview'?' active':'' ?>" type="button" role="tab" aria-selected="<?= $key==='overview'?'true':'false' ?>" aria-controls="order-panel-<?= $escape($key) ?>" data-order-tab="<?= $escape($key) ?>"><?= $escape($label) ?></button><?php endforeach; ?>
    </nav>

    <div class="tab-panel order-panel" id="order-panel-overview" role="tabpanel" data-order-panel="overview">
    <?php
    // Zentrale Kennzahlenzeile: Auswahl nach Auftragsart, Datenlage und Berechtigung (höchstens fünf Werte).
    $kpis=[];
    if($commercial&&$isOffer){
        $addendaText=(float)$order['acceptedAddendaNetTotal']!==0.0?'Ursprünglich '.$money($order['originalNetTotal']).' + Nachträge '.$money($order['acceptedAddendaNetTotal']):'ohne Nachträge';
        $kpis[]=['Auftragswert netto',$order['currentContractNetTotal']===null?'–':$money($order['currentContractNetTotal']),$addendaText,'services:addenda'];
        if($totals!==null){
            $kpis[]=['Aufgemessen',$money($totals['measuredValue']),$determinable?$percent($totals['measuredShare']).' des Vertragswerts':'Aus abgeschlossenen Aufmaßen','services:lv'];
            $kpis[]=['Leistungsfortschritt',$determinable?$percent($totals['valueProgress']):'–',$determinable?($qc&&(float)$totals['omittedValue']>0&&$totals['adjustedValueProgress']!==null?'Bereinigt um Entfall '.$percent($totals['adjustedValueProgress']):'Ohne Mehrmengen'):'Nicht bestimmbar','services:lv','Anteil der innerhalb des Vertrags ausgeführten Leistung am Vertragswert, ohne Mehrmengen'];
        }
        if($positionBilling!==null){
            // „Jetzt abrechenbar“ öffnet die Auswahl; offene Abschläge und Rechnungen ohne Zuordnung werden genannt (nicht verrechnet).
            $nowHint=[];
            if((float)($billingSummary['openProgressNetTotal']??0)>0)$nowHint[]='offene Abschläge '.$money($billingSummary['openProgressNetTotal']);
            if((float)($billingSummary['unassignedNetTotal']??0)>0)$nowHint[]='ohne Zuordnung '.$money($billingSummary['unassignedNetTotal']);
            if((float)$totals['unclarifiedOverrunValue']>0)$nowHint[]='ungeklärt '.$money($totals['unclarifiedOverrunValue']);
            $nowLabel=(float)$measurementAvailable>0&&(float)$reportAvailable>0?'Aufmaße und Rapporte':((float)$measurementAvailable>0?'Aus Aufmaßen':((float)$reportAvailable>0?'Aus Rapporten':'Keine offenen Leistungen'));
            $kpis[]=['Noch abrechenbar',$money($nowAvailable),implode(' · ',[$nowLabel,...$nowHint]),'billing',implode(' · ',[...$nowParts,...$nowHint])?:$nowLabel];
        }
        if($billingSummary!==null)$kpis[]=['Bereits abgerechnet',$money($billingSummary['invoicedNetTotal']),$invoicedHint,'billing'];
        if($determinable&&$qc){
            $hint=[];
            if((float)$totals['recognizedOverrunValue']>0)$hint[]='Anerkannte Mehrmengen +'.$money($totals['recognizedOverrunValue']);
            if((float)$totals['omittedValue']>0)$hint[]='Entfall −'.$money($totals['omittedValue']);
            if((float)$totals['possibleAdditionalValue']>0)$hint[]='möglich +'.$money($totals['possibleAdditionalValue']);
            if((float)$reportForecast>0)$hint[]='Rapporte +'.$money($reportForecast);
            if((float)$forecastDeduction>0)$hint[]='Nachlässe −'.$money($forecastDeduction);
            $kpis[]=['Prognostizierter Auftragswert',$money($orderForecast),$forecastLabel((float)$totals['recognizedOverrunValue']>0,(float)$reportForecast>0,(float)$totals['omittedValue']>0),'services:lv:overrun',$hint!==[]?implode(' · ',$hint):'Entspricht dem Auftragswert'];
        }elseif($determinable)$kpis[]=['Prognostizierter Auftragswert',$money($orderForecast),$forecastLabel((float)$totals['overrunValue']>0,(float)$reportForecast>0,false),'services:lv:overrun',implode(' · ',array_filter([(float)$totals['overrunValue']>0?'Mehrmengen +'.$money($totals['overrunValue']):'',(float)$reportForecast>0?'Rapporte +'.$money($reportForecast):'']))?:'Entspricht dem Auftragswert'];
    }elseif($commercial){
        if($reportBilling!==null&&$hasReportBilling){
            $kpis[]=['Bewertete Rapporte',$money($reportBilling['evaluatedAmount']),$reportValueHint($reportBilling),'execution:work-reports'];
            $kpis[]=['Noch abrechenbar',$money($nowAvailable),'aus bewerteten Rapporten','billing'];
        }
        if($billingSummary!==null)$kpis[]=['Bereits abgerechnet',$money($billingSummary['invoicedNetTotal']),$invoicedHint,'billing'];
    }
    if($showWork&&count($kpis)<5)$kpis[]=['Arbeitsstunden',$hours($orderHours['hours']),$planned!==null&&$planned['hours']!==null?'kalkuliert '.$hours($planned['hours']):$hours($orderHours['approvedHours']).' festgeschrieben','execution'];
    if(!$commercial&&$totals!==null)array_unshift($kpis,['Positionen begonnen',$totals['counts']['started'].' / '.$totals['counts']['positions'],($totals['counts']['complete']+$totals['counts']['overrun']).' vollständig','services:lv']);
    ?>
    <?php if($kpis!==[]): ?>
    <section class="order-ledger kpis-<?= count($kpis) ?>" aria-label="Kennzahlen">
        <?php foreach($kpis as $kpi): [$label,$value,$hint,$target]=$kpi; $kpiTip=$kpi[4]??$hint; ?>
        <button class="order-kpi" type="button" <?= $target==='!services'?'data-services-open':'data-order-tab-link="'.$escape($target).'"' ?>><span class="order-kpi-label"><?= $escape($label) ?></span><strong class="order-kpi-value"><?= $escape($value) ?></strong><span class="order-kpi-hint" title="<?= $escape($kpiTip) ?>"><?= $escape($hint) ?></span></button>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <?php if($attention!==[]): ?>
    <section class="card dash-panel dash-attention order-attention" aria-labelledby="order-attention-title">
        <div class="section-heading"><div><h2 id="order-attention-title"><span class="section-icon" data-icon="circle-alert" aria-hidden="true"></span>Handlungsbedarf</h2></div><span class="dash-count is-<?= $escape($attentionLevel) ?>"><?= count($attention) ?></span></div>
        <ul class="dash-todo">
            <?php foreach($attention as $item): ?>
            <li class="dash-todo-item level-<?= $escape($item['level']) ?>"><span class="dash-icon dash-todo-mark" data-icon="<?= $escape($item['icon']) ?>" aria-hidden="true"></span><div class="dash-todo-text"><strong><?= $escape($item['title']) ?></strong><span><?= $escape($item['detail']) ?></span></div><button class="dash-link" type="button" <?= $item['target']==='!services'?'data-services-open':(str_starts_with($item['target'],'#')?'data-order-focus="'.$escape(substr($item['target'],1)).'"':'data-order-tab-link="'.$escape($item['target']).'"') ?>><?= $escape($item['action']) ?><span class="dash-icon" data-icon="chevron-right" aria-hidden="true"></span></button></li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>

    <div class="order-analysis">
        <?php if($totals!==null): $c=$totals['counts']; ?>
        <section class="order-analysis-panel" aria-labelledby="order-progress-title">
            <h3 id="order-progress-title">Leistungsstand <small>aus abgeschlossenen Aufmaßen</small></h3>
            <?php if($determinable): $contract=(float)$totals['contractValue']; ?>
            <?php // Bezugsgröße ist immer der Vertragsumfang: grün innerhalb, grau offen; Mehrmengen in eigener Zeile. ?>
            <div class="offer-analysis-bar-row"><span>Vertrag</span><span class="offer-analysis-bar order-bar" role="img" aria-label="Vertragsfortschritt <?= $escape($percent($totals['valueProgress'])) ?>"><i class="done <?= $bar((float)$totals['withinValue'],$contract) ?>"></i><i class="open <?= $bar((float)$totals['openValue'],$contract) ?>"></i></span><strong><?= $escape($percent($totals['valueProgress'])) ?></strong></div>
            <?php if((float)$totals['overrunValue']>0): ?><div class="offer-analysis-bar-row"><span>Mehrmengen</span><span class="offer-analysis-bar order-bar" role="img" aria-label="Mehrmengen im Verhältnis zum Vertragswert"><i class="overrun <?= $bar((float)$totals['overrunValue'],$contract) ?>"></i></span><strong>+<?= $escape($percent((string)round((float)$totals['overrunValue']/$contract*100,2))) ?></strong></div><?php endif; ?>
            <div class="offer-analysis-legend"><span><i class="done"></i>Innerhalb des Vertrags</span><span><i class="open"></i>Offen</span><?php if((float)$totals['overrunValue']>0): ?><span><i class="overrun"></i>Mehrmengen (zusätzlich)</span><?php endif; ?></div>
            <?php elseif($totals['determinable']===false): ?><p class="muted order-analysis-note"><?= $escape((string)$totals['undeterminableReason']) ?></p><?php endif; ?>
            <div class="order-analysis-metrics">
                <?php if($commercial): ?>
                <div class="offer-analysis-metric"><span>Vertragswert</span><strong><?= $escape($money($totals['contractValue'])) ?></strong></div>
                <div class="offer-analysis-metric"><span>Innerhalb des Vertrags ausgeführt</span><strong><?= $escape($money($totals['withinValue'])) ?></strong></div>
                <div class="offer-analysis-metric"><span>Offener Vertragsumfang</span><strong><?= $escape($money($totals['openValue'])) ?></strong></div>
                <div class="offer-analysis-metric<?= (float)$totals['overrunValue']>0?' is-warning':'' ?>"><span>Mehrmengen</span><strong><?= (float)$totals['overrunValue']>0?'+':'' ?><?= $escape($money($totals['overrunValue'])) ?></strong></div>
                <?php if($qc): ?>
                <div class="offer-analysis-metric"><span>Davon anerkannt</span><strong><?= $escape($money($totals['recognizedOverrunValue'])) ?></strong></div>
                <?php if((float)$totals['possibleAdditionalValue']>0): ?><div class="offer-analysis-metric is-warning"><span>Ungeklärt / in Klärung (möglich)</span><strong>+<?= $escape($money($totals['possibleAdditionalValue'])) ?></strong></div><?php endif; ?>
                <?php if((float)$totals['notChargedOverrunValue']>0): ?><div class="offer-analysis-metric"><span>Mehrmengen nicht berechnet</span><strong><?= $escape($money($totals['notChargedOverrunValue'])) ?></strong></div><?php endif; ?>
                <?php if((float)$totals['omittedValue']>0): ?><div class="offer-analysis-metric"><span>Entfallen / Mindermengen</span><strong>−<?= $escape($money($totals['omittedValue'])) ?></strong></div><div class="offer-analysis-metric"><span>Bereinigter Auftragswert</span><strong><?= $escape($money($totals['adjustedContractValue'])) ?></strong></div><?php endif; ?>
                <?php if((float)$reportForecast>0): ?><div class="offer-analysis-metric"><span>Zusätzliche Rapportleistungen</span><strong>+<?= $escape($money($reportForecast)) ?></strong></div><?php endif; ?>
                <div class="offer-analysis-metric"><span>Prognostizierter Auftragswert<?= (float)$reportForecast>0?' (inkl. Rapporte)':'' ?></span><strong><?= $escape($money($orderForecast)) ?></strong></div>
                <?php endif; ?>
                <?php if((float)$totals['optionalValue']!==0.0): ?><div class="offer-analysis-metric"><span>Bedarfs-/Alternativpositionen</span><strong><?= $escape($money($totals['optionalValue'])) ?></strong></div><?php endif; ?>
                <div class="offer-analysis-metric is-total"><span>Aufgemessen gesamt</span><strong><?= $escape($money($totals['measuredValue'])) ?></strong></div>
                <?php endif; ?>
                <div class="offer-analysis-metric"><span>Positionen (<?= $escape((string)$c['positions']) ?>)</span><strong><?= $escape(($c['complete']+$c['overrun']).' vollständig · '.$c['partial'].' teilweise · '.$c['notStarted'].' offen') ?></strong></div>
                <?php if($c['overrun']>0): ?><div class="offer-analysis-metric"><span>Davon mit Mehrmenge</span><strong><?= $escape((string)$c['overrun']) ?></strong></div><?php endif; ?>
            </div>
        </section>
        <?php elseif(!$isOffer&&$commercial&&$reportBilling!==null&&$hasReportBilling): ?>
        <section class="order-analysis-panel" aria-labelledby="order-progress-title">
            <h3 id="order-progress-title">Leistungsstand <small>Regieauftrag, aus Rapporten</small></h3>
            <div class="order-analysis-metrics">
                <div class="offer-analysis-metric"><span>Bewertete Rapporte</span><strong><?= $escape($money($reportBilling['evaluatedAmount'])) ?></strong></div>
                <div class="offer-analysis-metric"><span>Davon abrechenbar</span><strong><?= $escape($money($reportBilling['billableAmount'])) ?></strong></div>
                <?php if(($reportBilling['pendingCount']??0)>0): ?><div class="offer-analysis-metric is-warning"><span>Noch nicht bewertet</span><strong><?= $escape($countLabel((int)$reportBilling['pendingCount'],'Rapport','Rapporte')) ?></strong></div><?php endif; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if($billingSummary!==null): $current=$billingSummary['currentContractNetTotal'];$invoiced=(float)$billingSummary['invoicedNetTotal'];$prepared=(float)$billingSummary['preparedNetTotal']; ?>
        <section class="order-analysis-panel" aria-labelledby="order-billing-title">
            <h3 id="order-billing-title">Abrechnungsstand <small>netto</small></h3>
            <?php if($current!==null&&(float)$current>0): $base=max((float)$current,$invoiced+$prepared); ?>
            <?php // Bezugsgröße: aktueller Auftragswert (bei Überschreitung die berechnete Summe). ?>
            <div class="offer-analysis-bar-row"><span>Auftragswert</span><span class="offer-analysis-bar order-bar" role="img" aria-label="Abgerechnet und vorbereitet im Verhältnis zum Auftragswert"><i class="done <?= $bar($invoiced,$base) ?>"></i><i class="prepared <?= $bar($prepared,$base) ?>"></i></span><strong><?= $escape($percent((string)round($invoiced/(float)$current*100,2))) ?></strong></div>
            <div class="offer-analysis-legend"><span><i class="done"></i>Abgerechnet</span><?php if($prepared>0): ?><span><i class="prepared"></i>Vorbereitet</span><?php endif; ?><span><i class="open"></i>Restlicher Auftragswert</span></div>
            <?php elseif($current===null&&$reportBilling!==null&&$hasReportBilling&&(float)$reportBilling['billableAmount']>0): $base=(float)$reportBilling['billableAmount']; ?>
            <div class="offer-analysis-bar-row"><span>Rapporte</span><span class="offer-analysis-bar order-bar" role="img" aria-label="Abrechnungsstand der abrechenbaren Rapportleistungen"><i class="done <?= $bar((float)$reportBilling['billedAmount'],$base) ?>"></i><i class="prepared <?= $bar((float)$reportBilling['reservedAmount'],$base) ?>"></i></span><strong><?= $escape($percent((string)round((float)$reportBilling['billedAmount']/$base*100,2))) ?></strong></div>
            <div class="offer-analysis-legend"><span><i class="done"></i>Abgerechnet</span><span><i class="prepared"></i>Vorbereitet</span><span><i class="open"></i>Noch abrechenbar</span></div>
            <?php endif; ?>
            <div class="order-analysis-metrics">
                <?php if($current!==null): ?><div class="offer-analysis-metric"><span>Auftragswert</span><strong><?= $escape($money($current)) ?></strong></div><?php endif; ?>
                <div class="offer-analysis-metric"><span>Bereits abgerechnet<?= $billingSummary['invoicedComplete']?'':' (bekannte Teilsumme)' ?></span><strong><?= $escape($money($billingSummary['invoicedNetTotal'])) ?></strong></div>
                <?php if((float)$billingSummary['progressNetTotal']>0): ?><div class="offer-analysis-metric"><span>davon Abschläge (offen <?= $escape($money($billingSummary['openProgressNetTotal'])) ?>)</span><strong><?= $escape($money($billingSummary['progressNetTotal'])) ?></strong></div><?php endif; ?>
                <div class="offer-analysis-metric"><span>Zur Abrechnung vorbereitet</span><strong><?= $escape($money($billingSummary['preparedNetTotal'])) ?></strong></div>
                <?php if($current!==null): ?><div class="offer-analysis-metric is-total"><span>Restlicher Auftragswert</span><strong><?= $escape($billingSummary['remainingContractNetTotal']!==null?$money($billingSummary['remainingContractNetTotal']):'nicht bestimmbar') ?></strong></div><?php endif; ?>
                <?php if(($billingSummary['contractOverrunNetTotal']??null)!==null&&(float)$billingSummary['contractOverrunNetTotal']>0): ?><div class="offer-analysis-metric is-warning"><span>Über dem Auftragswert berechnet</span><strong><?= $escape($money($billingSummary['contractOverrunNetTotal'])) ?></strong></div><?php endif; ?>
                <?php if($reportBilling!==null&&$hasReportBilling): ?><div class="offer-analysis-metric<?= $current===null?' is-total':'' ?>"><span>Rapportleistungen noch abrechenbar</span><strong><?= $escape($money($reportBilling['availableAmount'])) ?></strong></div><?php endif; ?>
                <?php if((float)$billingSummary['unassignedNetTotal']>0): ?><div class="offer-analysis-metric is-warning"><span>Ohne Leistungszuordnung</span><strong><?= $escape($money($billingSummary['unassignedNetTotal'])) ?></strong></div><?php endif; ?>
            </div>
            <?php if($isOffer&&$totals!==null): ?><p class="muted order-analysis-note">Der restliche Auftragswert ist kein abrechenbarer Betrag; abrechenbar ist der ausgeführte, noch nicht reservierte Leistungsanteil.</p><?php endif; ?>
        </section>
        <?php endif; ?>

        <?php if($showExecution): $actual=(float)$orderHours['hours'];$budget=$planned!==null&&$planned['hours']!==null&&(float)$planned['hours']>0?(float)$planned['hours']:null; ?>
        <section class="order-analysis-panel" aria-labelledby="order-execution-title">
            <h3 id="order-execution-title">Ausführung und Kosten</h3>
            <?php if($budget!==null): $consumption=(float)$planned['consumption'];$progressValue=$determinable?(float)$totals['valueProgress']:null;$scale=max(100.0,$consumption,$progressValue??0.0); ?>
            <?php // Zwei gleich skalierte Balken: Leistungsfortschritt und Stundenverbrauch; Überschreitung des Budgets orange. ?>
            <?php if($progressValue!==null): ?><div class="offer-analysis-bar-row"><span>Leistung</span><span class="offer-analysis-bar order-bar"><i class="done <?= $bar($progressValue,$scale) ?>"></i></span><strong><?= $escape($percent($totals['valueProgress'])) ?></strong></div><?php endif; ?>
            <div class="offer-analysis-bar-row"><span>Stunden</span><span class="offer-analysis-bar order-bar" role="img" aria-label="Stundenverbrauch <?= $escape($percent($planned['consumption'])) ?>"><i class="hours <?= $bar(min($consumption,100.0),$scale) ?>"></i><?php if($consumption>100): ?><i class="overrun <?= $bar($consumption-100,$scale) ?>"></i><?php endif; ?></span><strong<?= $consumption>100?' class="is-over"':'' ?>><?= $escape($percent($planned['consumption'])) ?></strong></div>
            <?php if($scale>100): ?><p class="muted order-analysis-note">Skala bis <?= $escape(number_format($scale,0,',','.')) ?> %; der Anteil über 100 % ist orange.</p><?php endif; ?>
            <?php endif; ?>
            <div class="order-analysis-metrics">
                <?php if($planned!==null): ?>
                <div class="offer-analysis-metric"><span>Kalkulierte Stunden<?= $planned['complete']?'':' (unvollständig)' ?></span><strong><?= $escape($planned['hours']!==null?$hours($planned['hours']):'unbekannt') ?></strong></div>
                <?php endif; ?>
                <div class="offer-analysis-metric"><span>Erfasste Stunden</span><strong><?= $escape($hours($orderHours['hours'])) ?></strong></div>
                <div class="offer-analysis-metric"><span>davon festgeschrieben</span><strong><?= $escape($hours($orderHours['approvedHours'])) ?></strong></div>
                <?php if($budget!==null): $remaining=$budget-$actual; ?><div class="offer-analysis-metric<?= $remaining<0?' is-negative':'' ?>"><span><?= $remaining<0?'Budget überschritten um':'Verbleibendes Stundenbudget' ?></span><strong><?= $escape($hours((string)abs($remaining))) ?></strong></div><?php elseif($planned===null&&!$isOffer): ?><div class="offer-analysis-metric"><span>Stundenbudget</span><strong class="muted">keines (Regieauftrag)</strong></div><?php endif; ?>
                <?php if($planned!==null&&$planned['costs']!==null): ?><div class="offer-analysis-metric"><span>Kalkulierte Kosten<?= $planned['costBasisComplete']?'':' (Kostenbasis unvollständig)' ?></span><strong><?= $escape($money($planned['costs'])) ?></strong></div><?php endif; ?>
                <?php if(isset($orderHours['costs'])): ?><div class="offer-analysis-metric"><span>Bekannte Lohnkosten<?= $orderHours['costsComplete']?'':' (ohne Buchungen ohne Kostensatz)' ?></span><strong><?= $escape($money($orderHours['costs'])) ?></strong></div><?php endif; ?>
                <?php if(($purchaseCosts??null)!==null): $unknownCosts=count(array_filter($purchaseCosts['items'],static fn(array $item):bool=>$item['amount']===null)); ?><div class="offer-analysis-metric"><span>Bekannte Bestellkosten<?= $unknownCosts>0?' ('.$countLabel($unknownCosts,'Bestellung','Bestellungen').' ohne Kosten)':'' ?></span><strong><?= $escape($money($purchaseCosts['total'])) ?></strong></div><?php endif; ?>
            </div>
            <?php if($planned!==null&&$planned['missing']!==[]): ?><p class="muted order-analysis-note">Ohne Kalkulationsauswertung: <?= $escape(implode(', ',$planned['missing'])) ?>.</p><?php endif; ?>
            <p class="order-counts">
                <?php if(($workReports??null)!==null): ?><button class="text-link" type="button" data-order-tab-link="execution:work-reports"><?= $escape($countLabel(count($workReports),'Rapport','Rapporte')) ?></button><?php endif; ?>
                <?php if($showWork): ?><button class="text-link" type="button" data-order-tab-link="execution:daily-reports"><?= $escape($countLabel((int)($dailyReportTotal??0),'Tagesbericht','Tagesberichte')) ?></button><?php endif; ?>
                <?php if($mo!==null): ?><button class="text-link" type="button" data-order-tab-link="services:measurements"><?= $escape($countLabel(count($mo['measurements']),'Aufmaß','Aufmaße')) ?></button><?php endif; ?>
                <?php if($showMaterial): ?><button class="text-link" type="button" data-order-tab-link="execution:material"><?= $escape((string)$openMaterial) ?> Material offen</button><?php endif; ?>
                <?php if($purchaseOrders!==null&&$showMaterial): ?><button class="text-link" type="button" data-order-tab-link="execution:material"><?= $escape($countLabel($purchaseTotal,'Bestellung','Bestellungen')) ?></button><?php endif; ?>
            </p>
        </section>
        <?php endif; ?>
    </div>
    <div class="order-overview-grid">
    <?php // Phase 4.3: Ansprechpartner des Auftrags (mehrere, höchstens ein Hauptansprechpartner). Bearbeitung mit orders.write. ?>
    <section class="card order-contacts-card" data-order-contacts data-order-id="<?= $escape($order['id']) ?>" data-customer-id="<?= $escape((string)$order['customerId']) ?>"
        data-contacts="<?= $escape(json_encode($order['contacts'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>"
        data-object-contacts="<?= $escape(json_encode(array_values(array_filter($order['objectContacts'] ?? [], static fn (array $c): bool => $c['assignable'])), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>"<?= $canWriteOrders ? ' data-editable="1"' : '' ?>>
        <div class="section-heading"><div><h2><span class="section-icon" data-icon="users" aria-hidden="true"></span><span data-contacts-title>Ansprechpartner (<?= count($order['contacts']) ?>)</span></h2></div><?php if ($canWriteOrders): ?><button class="button button-light button-small" type="button" data-contacts-open data-icon="plus" aria-expanded="false">Zuordnen</button><?php endif; ?></div>
        <div class="notice" data-contacts-message role="status" hidden></div>
        <?php $contactCard = require dirname(__DIR__) . '/partials/contact-card.php'; $canOpenContacts = \App\Http\Session::can('contacts.read'); ?>
        <ul class="object-person-grid order-contact-cards" data-contacts-list>
            <?php foreach ($order['contacts'] as $contact): ?>
                <?= $contactCard(['contactId' => $contact['id'], 'name' => $contact['name'], 'canOpen' => $canOpenContacts, 'primary' => $contact['primary'],
                    'badges' => [...($contact['primary'] ? [['Hauptansprechpartner', 'status-active']] : []), ...($contact['function'] !== '' ? [[$contact['function'], 'object-role-badge']] : []),
                        ...($contact['inactive'] ? [['nicht mehr zugeordnet', 'status-archived']] : [])],
                    'phones' => [$contact['mobile'], $contact['phone']], 'email' => $contact['email']], $escape) ?>
            <?php endforeach; ?>
        </ul>
        <?php if ($order['contacts'] === []): ?><p class="empty-state" data-contacts-empty>Keine Ansprechpartner zugeordnet.</p><?php endif; ?>
        <?php if ($canWriteOrders): ?>
            <form class="order-contact-add" data-contacts-add novalidate hidden>
                <label><span class="visually-hidden">Ansprechpartner hinzufügen</span><select name="personId"><option value="">Ansprechpartner hinzufügen …</option></select></label>
                <button class="button button-small" type="submit" data-icon="plus">Zuordnen</button>
                <button class="button button-light button-small" type="button" data-contacts-close>Abbrechen</button>
            </form>
        <?php endif; ?>
        <?php if (($order['objectContacts'] ?? []) !== []): ?>
            <h3 class="order-object-contacts-heading">Ansprechpartner am Objekt</h3>
            <ul class="object-person-grid order-contact-cards">
                <?php foreach ($order['objectContacts'] as $contact): ?>
                    <?= $contactCard(['contactId' => $contact['id'], 'name' => $contact['name'], 'organization' => $contact['organization'], 'canOpen' => $canOpenContacts,
                        'primary' => $contact['primary'], 'badges' => [...($contact['primary'] ? [['Hauptansprechpartner', 'status-active']] : []), [$contact['function'], 'object-role-badge']],
                        'phones' => [$contact['mobile'], $contact['phone']], 'email' => $contact['email'], 'notes' => $contact['note'] !== '' ? [$contact['note']] : []], $escape) ?>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <?php if ($canWriteOrders): // Sichtbarkeit für Monteure: Zuordnung nur über die Mitarbeiter-ID (Büro, orders.write). ?>
    <section class="card order-employees-card" data-order-employees data-order-id="<?= $escape($order['id']) ?>">
        <div class="section-heading"><div><h2><span class="section-icon" data-icon="user-check" aria-hidden="true"></span><span data-employees-title>Zugeordnete Mitarbeiter</span></h2></div><button class="button button-light button-small" type="button" data-employees-open data-icon="plus" hidden>Zuordnen</button></div>
        <div class="notice" data-employees-message role="status" hidden></div>
        <ul class="order-employee-list" data-employees-list><li class="muted">Wird geladen …</li></ul>
    </section>
    <?php endif; ?>
    </div>
    <details class="card order-history-card"><summary class="section-heading"><h2><span class="section-icon" data-icon="history" aria-hidden="true"></span>Auftragsverlauf (<?= count($order['history']) + count($order['objectHistory']) + count($billingHistory) ?>)</h2></summary><div class="order-status-history">
        <?php foreach($order['objectHistory'] as $history): $oldObject=trim((string)($history['previous_object_number']??'').' · '.(string)($history['previous_object_name']??''),' ·')?:'Kein Objekt';$newObject=trim((string)($history['new_object_number']??'').' · '.(string)($history['new_object_name']??''),' ·')?:'Kein Objekt'; ?><div class="order-status-entry"><span class="status-badge">Objekt</span><span><?= $escape($oldObject.' → '.$newObject) ?> · <?= $escape((string)$history['changed_by_name']) ?></span><time datetime="<?= $escape($history['changed_at']) ?>"><?= $escape((new DateTimeImmutable($history['changed_at']))->format('d.m.Y H:i')) ?></time></div><?php endforeach; ?>
        <?php foreach($billingHistory as $entry): $kindLabel=\App\Application\OrderWorkRules::CLOSURE_KINDS[$entry['closure_kind']]??''; ?><div class="order-status-entry"><span class="status-badge <?= $entry['action']==='reopen'?'status-billing-open':'status-billing-closed' ?>"><?= $escape($entry['action']==='reopen'?'Abrechnung wieder geöffnet':($entry['action']==='migrate'?'Übernahme Altbestand':'Kaufmännisch abgeschlossen')) ?></span><span><?= $escape($kindLabel) ?><?= ($entry['changed_by_name']??null)!==null?' · '.$escape((string)$entry['changed_by_name']):'' ?><?php if(($entry['reason']??'')!==''): ?><br><small class="muted">Begründung: <?= $escape((string)$entry['reason']) ?></small><?php endif; ?><?php $items=json_decode((string)($entry['open_items_json']??'[]'),true); if(is_array($items)&&$items!==[]): ?><br><small class="muted">Bestätigt trotz offener Vorgänge: <?= $escape(implode(', ',array_map(static fn(array $i):string=>$i['count'].' × '.$i['label'],$items))) ?></small><?php endif; ?><?php if((int)($entry['changed_at_estimated']??0)===1): ?><br><small class="muted">Zeitpunkt ersatzweise aus der letzten Auftragsänderung übernommen (kein Statusverlauf vorhanden).</small><?php endif; ?></span><time datetime="<?= $escape($entry['changed_at']) ?>"><?= $escape((new DateTimeImmutable($entry['changed_at']))->format('d.m.Y H:i')) ?><?= (int)($entry['changed_at_estimated']??0)===1?' (ca.)':'' ?></time></div><?php endforeach; ?>
        <?php foreach($order['history'] as $history): ?><div class="order-status-entry"><span class="status-badge status-<?= $escape($history['new_status']) ?>"><?= $escape($labels[$history['new_status']]??$history['new_status']) ?></span><span><?= $history['previous_status']===null?'Auftrag angelegt':$escape(($labels[$history['previous_status']]??$history['previous_status']).' → '.($labels[$history['new_status']]??$history['new_status'])) ?><?= ($history['change_kind']??'')==='revert'?' <strong>(Rücknahme)</strong>':'' ?><?= ($history['changed_by_name']??null)!==null?' · '.$escape((string)$history['changed_by_name']):'' ?><?php if(($history['reason']??'')!==''): ?><br><small class="muted">Begründung: <?= $escape((string)$history['reason']) ?></small><?php endif; ?><?php $confirmed=json_decode((string)($history['open_items_json']??'[]'),true); if(is_array($confirmed)&&$confirmed!==[]): ?><br><small class="muted">Bestätigt trotz offener Vorgänge: <?= $escape(implode(', ',array_map(static fn(array $i):string=>$i['count'].' × '.$i['label'],$confirmed))) ?></small><?php endif; ?></span><time datetime="<?= $escape($history['changed_at']) ?>"><?= $escape((new DateTimeImmutable($history['changed_at']))->format('d.m.Y H:i')) ?></time></div><?php endforeach; ?>
    </div></details>
    </div>

    <div class="tab-panel order-panel" id="order-panel-services" role="tabpanel" data-order-panel="services" hidden>
    <?php if($progress!==null): ?>
    <?php
    // Leistungsverzeichnis des Auftrags: abgeleitet aus Auftragsgrundlage und angenommenen Nachträgen
    // (keine zweite bearbeitbare Kopie), Werte aus der zentralen Leistungsstandsberechnung.
    $lvColumns=$commercial?12:8;
    $canDecideQuantities=$canDecideQuantities??false;
    $lvBilling=$positionBilling['positions']??[];
    $renderLv=static function(array $nodes,array $parents)use(&$renderLv,$lvBilling,$canBillServices,$escape,$number,$money,$percent,$bar,$commercial,$lvColumns,$qc,$canDecideQuantities,$billingClosed):string{
            $html='';
        // Mengenentscheidungen je Position: Stand, Aktionen und Verlauf (Detailzeile).
        $renderQuantity=static function(array $node,array $q)use($escape,$number,$money,$canDecideQuantities,$billingClosed):string{
            $rows='';
            foreach($q['decisions'] as $d){
                $rows.='<li><strong>'.$escape($number($d['effectiveQuantity']).' '.$node['unit']).'</strong> · '.$escape($d['label'])
                    .($d['unitPrice']!==null?' zu '.$escape($money($d['unitPrice'])).' / '.$escape($node['unit']):'')
                    .($d['transferLabel']!==null?' · '.$escape($d['transferLabel']).($d['changeOrderNumber']?' ('.$escape((string)$d['changeOrderNumber']).')':''):'')
                    .($d['writeOffNumber']?' · Ausbuchung '.$escape((string)$d['writeOffNumber']):'')
                    .((float)$d['cutQuantity']>0?' <span class="quantity-chip is-conflict">gekürzt um '.$escape($number($d['cutQuantity'])).'</span>':'')
                    .($canDecideQuantities&&!$billingClosed&&$d['decision']!=='not_charged'?' <button class="text-link" type="button" data-quantity-change="'.$escape($d['id']).'" data-quantity-key="'.$escape($node['key']).'">Ändern</button>':'')
                    .'</li>';
            }
            $history='';
            foreach(array_reverse($q['history']) as $h){
                $history.='<li'.($h['superseded']?' class="is-superseded"':'').'><time datetime="'.$escape($h['createdAt']).'">'.$escape((new DateTimeImmutable($h['createdAt']))->format('d.m.Y H:i')).'</time> · '
                    .$escape(($h['kind']==='overrun'?'Mehrmenge':($h['kind']==='shortfall'?'Mindermenge':'Alternative')).': '.$h['label'])
                    .($h['quantity']!==null?' · '.$escape($number($h['quantity']).' '.$node['unit']):'')
                    .($h['unitPrice']!==null?' · EP '.$escape($money($h['unitPrice'])).' (Vertrag '.$escape($money($h['contractUnitPrice'])).')':'')
                    .($h['changeOrderNumber']?' · Nachtrag '.$escape((string)$h['changeOrderNumber']):'')
                    .($h['writeOffNumber']?' · '.$escape((string)$h['writeOffNumber']):'')
                    .' · ausgeführt damals '.$escape($number($h['basisQuantity']))
                    .($h['userName']!==''?' · '.$escape($h['userName']):'')
                    .($h['reason']!==''?'<br><small class="muted">'.$escape($h['reason']).($h['agreementReference']!==''?' · Vereinbarung: '.$escape($h['agreementReference']):'').'</small>':'')
                    .($h['superseded']?' <small class="muted">(abgelöst)</small>':'').'</li>';
            }
            $conflicts='';
            foreach($q['conflicts'] as $conflict)$conflicts.='<li>'.$escape(\App\Domain\Order\QuantityLedger::CONFLICT_LABELS[$conflict]??$conflict).'</li>';
            $actions='';
            if($canDecideQuantities&&!$billingClosed){
                $key=$escape($node['key']);
                if(!$node['optional']&&(float)$q['unclarifiedQuantity']>0)$actions.='<button class="button button-small" type="button" data-quantity-decide="overrun" data-quantity-key="'.$key.'" data-icon="circle-alert">Mehrmenge entscheiden</button>';
                if(!$node['optional']&&((float)$node['openQuantity']>0||($q['shortfall']??null)!==null))$actions.='<button class="button button-light button-small" type="button" data-quantity-decide="shortfall" data-quantity-key="'.$key.'" data-icon="circle-stop">Mindermenge/Entfall</button>';
                if(($node['effectiveType']??'')==='alternative')$actions.='<button class="button button-light button-small" type="button" data-quantity-decide="alternative" data-quantity-key="'.$key.'" data-icon="clipboard-check">'.(($q['alternativeCommissioned']??false)?'Beauftragung aufheben':'Beauftragung bestätigen').'</button>';
            }
            if($rows===''&&$history===''&&$actions===''&&$conflicts==='')return'';
            return '<div class="quantity-detail">'
                .($conflicts!==''?'<ul class="quantity-conflicts notice notice-warning">'.$conflicts.'</ul>':'')
                .($rows!==''?'<h4>Entscheidungen zur Mehrmenge</h4><ul class="quantity-decisions">'.$rows.'</ul>':'')
                .($actions!==''?'<div class="quantity-actions">'.$actions.'</div>':'')
                .($history!==''?'<details class="quantity-history"><summary>Verlauf der Mengenentscheidungen</summary><ul>'.$history.'</ul></details>':'')
                .'</div>';
        };
        foreach($nodes as $node){
            if($node['kind']==='title'){
                $id='t'.substr(hash('sha1',implode('/',$parents).'/'.$node['number'].$node['name']),0,10);
                $html.='<tr class="order-lv-title depth-'.min(count($parents),4).'" data-lv-title="'.$escape($id).'" data-lv-parents="'.$escape(implode(' ',$parents)).'"><th colspan="'.($commercial?8:$lvColumns).'" scope="rowgroup"><button class="order-lv-toggle" type="button" aria-expanded="true" data-lv-toggle="'.$escape($id).'"><span class="order-lv-caret" aria-hidden="true"></span>'.$escape(trim($node['number'].' '.$node['name'])).'</button></th>'
                    // Wertgewichteter Fortschritt je Titel (innerhalb des Vertrags / vereinbarter Titelwert), auch eingeklappt sichtbar.
                    .($commercial?'<td class="m-num">'.$escape($money($node['agreedValue'])).'</td><td class="m-num">'.$escape($money($node['measuredValue'])).'</td><td class="m-num order-lv-progress" colspan="2">'
                        .($node['valueProgress']!==null?'<span class="order-lv-meter"><span class="offer-analysis-bar"><i class="done '.$bar(min((float)$node['valueProgress'],100.0),100).'"></i></span><small>'.$escape($percent($node['valueProgress'])).'</small></span>':'<span class="muted">–</span>').'</td>':'').'</tr>';
                $html.=$renderLv($node['children'],[...$parents,$id]);
                continue;
            }
            $status=$node['status'];
            $flags=[$status];
            if(!$node['optional']&&(float)$node['openQuantity']>0)$flags[]='open';
            if(($node['sourceType']??'')==='addendum')$flags[]='addendum';
            if($node['optional'])$flags[]='optional';
            $q=$qc?($node['commercial']??null):null;
            $chips='';
            if($q!==null){
                // Kaufmännischer Mengenstand als kompakte Chips; Einzelheiten in der Detailzeile.
                foreach($q['flags'] as $flag)$flags[]=$flag;
                if(array_intersect(['overrun_deferred','shortfall_pending'],$q['flags'])!==[])$flags[]='in_clarification';
                if(array_intersect(['shortfall','overrun_not_charged'],$q['flags'])!==[]||(float)($q['omittedQuantity']??0)>0)$flags[]='reduced';
                $chip=static fn(string $cls,string $text):string=>'<span class="quantity-chip is-'.$cls.'">'.$escape($text).'</span>';
                if((float)$q['unclarifiedQuantity']>0)$chips.=$canDecideQuantities&&!$billingClosed
                    // Mit Entscheidungsrecht öffnet der Chip direkt den Mehrmengendialog.
                    ?'<button class="quantity-chip is-unclarified is-action" type="button" data-quantity-decide="overrun" data-quantity-key="'.$escape($node['key']).'" title="Mehrmenge entscheiden">'.$escape($number($q['unclarifiedQuantity']).' ungeklärt').'</button>'
                    :$chip('unclarified',$number($q['unclarifiedQuantity']).' ungeklärt');
                if((float)$q['deferredQuantity']>0)$chips.=$chip('pending',$number($q['deferredQuantity']).' in Klärung');
                $recognized=(float)$q['recognizedContractQuantity'];
                foreach($q['recognizedDeviating'] as $part)$recognized+=(float)$part['quantity'];
                if($recognized>0){$label=$number((string)$recognized).' anerkannt';$chips.='<span class="quantity-chip is-recognized is-icon" title="'.$escape($label).'" aria-label="'.$escape($label).'" role="img"><span class="ui-icon icon-check" aria-hidden="true"></span></span>';}
                if((float)$q['notChargedQuantity']>0)$chips.=$chip('waived',$number($q['notChargedQuantity']).' nicht berechnet');
                if((float)$q['transferPendingQuantity']>0)$chips.=$chip('transfer',$number($q['transferPendingQuantity']).' Übertrag offen');
                if((float)$q['transferredOutQuantity']>0)$chips.=$chip('transfer',$number($q['transferredOutQuantity']).' im Nachtrag');
                if((float)$q['transferredInQuantity']>0)$chips.=$chip('transfer',$number($q['transferredInQuantity']).' übertragen');
                if(($q['shortfall']??null)!==null)$chips.=$chip($q['shortfall']['decision']==='pending'?'pending':'omitted',$q['shortfall']['label']);
                if($q['conflicts']!==[])$chips.=$chip('conflict','Konflikt');
                if(in_array('alternative_unconfirmed',$q['flags'],true))$chips.=$chip('pending','Beauftragung offen');
                if(($q['alternativeCommissioned']??false)===true)$chips.=$chip('recognized','beauftragt');
            }
            $detailId='lv-'.substr(hash('sha1',$node['key']),0,12);
            $type=$node['optional']?' <span class="status-badge measurement-type-badge">'.($node['effectiveType']==='bedarf'?'Bedarf':'Alternative').'</span>':'';
            $overrun=(float)$node['overrunQuantity']>0&&!$node['optional']?'<span class="measurement-overrun">+'.$escape($number($node['overrunQuantity'])).' '.$escape($node['unit']).'</span>':'<span class="muted">–</span>';
            if($chips!=='')$overrun.='<span class="quantity-chips">'.$chips.'</span>';
            $progressCell=$node['quantityProgress']!==null&&!$node['optional']?'<span class="order-lv-meter"><span class="offer-analysis-bar"><i class="'.($status==='overrun'?'overrun':'done').' '.$bar(min((float)$node['quantityProgress'],100.0),100).'"></i></span><small>'.$escape($percent($node['quantityProgress'])).'</small></span>':'<span class="muted">–</span>';
            $html.='<tr class="order-lv-row status-lv-'.$escape($status).'" data-lv-row data-lv-flags="'.$escape(implode(' ',$flags)).'" data-lv-parents="'.$escape(implode(' ',$parents)).'" data-lv-text="'.$escape(mb_strtolower($node['number'].' '.$node['shortText'])).'">'
                .'<td class="m-number"><button class="order-lv-detail-toggle" type="button" aria-expanded="false" aria-controls="'.$escape($detailId).'" aria-label="Beiträge der Aufmaße zu Position '.$escape($node['number']).' anzeigen"><span class="order-lv-chevron" aria-hidden="true"></span>'.$escape($node['number']).'</button></td>'
                .'<td class="m-text"><span class="m-short" title="'.$escape($node['shortText']).'">'.$escape($node['shortText']).'</span>'.$type.(($node['sourceType']??'')==='addendum'?' <span class="status-badge order-lv-addendum">Nachtrag</span>':'').'</td>'
                .'<td class="m-num">'.$escape($number($node['agreedQuantity'])).'</td><td class="m-unit">'.$escape($node['unit']).'</td>'
                .'<td class="m-num">'.$escape($number($node['measuredQuantity'])).'</td>'
                .'<td class="m-num">'.($node['optional']?'<span class="muted">–</span>':$escape($number($node['openQuantity']))).'</td>'
                .'<td class="m-num">'.$overrun.'</td>'
                .($commercial?'<td class="m-num">'.$escape($money($node['unitPrice'])).'</td><td class="m-num">'.($node['optional']?'<span class="muted" title="Nicht in der Auftragssumme">('.$escape($money($node['agreedValue'])).')</span>':$escape($money($node['agreedValue']))).'</td><td class="m-num">'.$escape($money($node['measuredValue'])).'</td>':'')
                .'<td class="m-num order-lv-progress" colspan="'.($commercial?2:1).'">'.$progressCell.'</td></tr>';
            $contributions='';
            foreach($node['contributions'] as $entry){
                $contributions.='<li><a href="/measurements/'.$escape(rawurlencode($entry['measurementId'])).'">'.$escape($entry['measurementNumber']).'</a> · '.$escape((new DateTimeImmutable($entry['measurementDate']))->format('d.m.Y')).' · '.$escape($entry['title'])
                    .($entry['correction']?' <span class="status-badge">Korrektur zu '.$escape((string)$entry['correctedNumber']).'</span>':'')
                    .': <strong>'.(str_starts_with($entry['quantity'],'-')?'':'+').$escape($number($entry['quantity'])).' '.$escape($node['unit']).'</strong>'
                    .($commercial&&$entry['lineTotal']!==null?' · '.$escape($money($entry['lineTotal'])):'')
                    .($entry['overrunConfirmed']?' <small class="muted">(Mehrmenge bestätigt)</small>':'').'</li>';
            }
            $html.='<tr class="order-lv-detail" id="'.$escape($detailId).'" data-lv-detail hidden><td></td><td colspan="'.($lvColumns-1).'">'
                .($contributions!==''?'<ul class="order-lv-contributions">'.$contributions.'</ul>':'<span class="muted">Noch in keinem abgeschlossenen Aufmaß enthalten.</span>')
                .($q!==null?$renderQuantity($node,$q):'')
                // Abrechnungsstand der Position (Phase 5.5.2); Einstieg in die Auswahl mit dieser Position.
                .(isset($lvBilling[$node['key']])?'<p class="order-lv-billing"><span>Abgerechnet '.$escape($number($lvBilling[$node['key']]['billed'])).'</span> · <span>reserviert '.$escape($number($lvBilling[$node['key']]['reserved'])).'</span> · <span>verfügbar '.$escape($number($lvBilling[$node['key']]['available'])).' '.$escape($node['unit']).'</span>'
                    .((float)$lvBilling[$node['key']]['overbilled']>0?' · <span class="quantity-chip is-conflict">Überabrechnung '.$escape($number($lvBilling[$node['key']]['overbilled'])).'</span>':'')
                    .($canBillServices&&(float)$lvBilling[$node['key']]['available']>0?' <button class="text-link" type="button" data-services-open data-services-position="'.$escape($node['key']).'">Abrechnen</button>':'').'</p>':'')
                .'</td></tr>';
        }
        return $html;
    };
    $c=$totals['counts'];
    ?>
    <details class="card order-section" id="order-section-lv" open>
        <summary class="section-heading"><h2><span class="section-icon" data-icon="table" aria-hidden="true"></span>Leistungsverzeichnis</h2><span class="muted"><?= $escape($countLabel((int)$c['positions'],'Position','Positionen')) ?> · <?= $escape((string)$c['started']) ?> begonnen · <?= $escape((string)($c['complete']+$c['overrun'])) ?> vollständig<?= $commercial&&$totals['determinable']?' · Fortschritt '.$escape($percent($totals['valueProgress'])):'' ?></span></summary>
        <div class="order-lv" data-order-lv data-lv-state="<?= $escape('calight-order-lv-'.$order['id']) ?>">
            <div class="order-lv-toolbar">
                <label class="order-lv-search"><span class="visually-hidden">Positionen durchsuchen</span><input type="search" placeholder="Position oder Text suchen …" data-lv-search></label>
                <label><span class="visually-hidden">Filter</span><select data-lv-filter>
                    <option value="">Alle Positionen</option>
                    <option value="not_started">Nicht begonnen (<?= $escape((string)$c['notStarted']) ?>)</option>
                    <option value="partial">Teilweise ausgeführt (<?= $escape((string)$c['partial']) ?>)</option>
                    <option value="complete">Vollständig (<?= $escape((string)$c['complete']) ?>)</option>
                    <option value="overrun">Mit Mehrmenge (<?= $escape((string)$c['overrun']) ?>)</option>
                    <option value="open">Mit offenem Rest</option>
                    <option value="addendum">Nachtragspositionen</option>
                    <?php if($c['optional']>0): ?><option value="optional">Bedarf/Alternative (<?= $escape((string)$c['optional']) ?>)</option><?php endif; ?>
                    <?php if($qc): ?><optgroup label="Mengenentscheidungen">
                    <option value="overrun_unclarified">Ungeklärte Mehrmengen (<?= $escape((string)$qcc['overrun_unclarified']) ?>)</option>
                    <option value="in_clarification">In Klärung (<?= $escape((string)($qcc['overrun_deferred']+$qcc['shortfall_pending'])) ?>)</option>
                    <option value="overrun_recognized">Anerkannte Mehrmengen (<?= $escape((string)$qcc['overrun_recognized']) ?>)</option>
                    <option value="reduced">Mindermengen/Entfall (<?= $escape((string)$qcc['shortfall']) ?>)</option>
                    <option value="overrun_not_charged">Nicht zu berechnen (<?= $escape((string)$qcc['overrun_not_charged']) ?>)</option>
                    <option value="transfer_pending">Ausstehende Überträge (<?= $escape((string)$qcc['transfer_pending']) ?>)</option>
                    <option value="conflict">Mengenkonflikte (<?= $escape((string)$qcc['conflict']) ?>)</option>
                    <?php if($qcc['alternative_unconfirmed']>0): ?><option value="alternative_unconfirmed">Alternativen ohne Beauftragung (<?= $escape((string)$qcc['alternative_unconfirmed']) ?>)</option><?php endif; ?>
                    </optgroup><?php endif; ?>
                </select></label>
                <?php if($qc&&$canDecideQuantities&&!$billingClosed&&$qcc['overrun_unclarified']>0): ?><button class="button button-small" type="button" data-quantity-bulk data-icon="clipboard-check" title="Ungeklärte Mehrmengen auswählen und zum Vertragspreis anerkennen">Mehrmengen prüfen (<?= $escape((string)$qcc['overrun_unclarified']) ?>)</button><?php endif; ?>
                <?php if($canBillServices): ?><button class="button button-light button-small" type="button" data-order-tab-link="billing" data-icon="badge-euro">Zur Abrechnung</button><?php endif; ?>
                <button class="button button-light button-small" type="button" data-lv-collapse-all data-icon="chevrons-up">Titel einklappen</button>
                <button class="button button-light button-small" type="button" data-lv-expand-all data-icon="chevrons-down">Alle ausklappen</button>
                <span class="order-lv-filter-note" data-lv-filter-note role="status" hidden>Filter aktiv · Summen gelten für den gesamten Auftrag <button class="button button-light button-small" type="button" data-lv-reset data-icon="x">Zurücksetzen</button></span>
            </div>
            <?php foreach($progress['sources'] as $source): ?>
            <section class="order-lv-source">
                <h3><?= $escape($source['label']) ?><?php if($source['addendum']): ?> <span class="status-badge order-lv-addendum">Nachtrag</span><?php endif; ?></h3>
                <div class="measurement-table-wrap"><table class="measurement-table order-lv-table">
                    <thead><tr><th>Pos.</th><th>Leistung</th><th class="m-num">Vereinbart</th><th class="m-unit">Einh.</th><th class="m-num">Ausgeführt</th><th class="m-num">Rest</th><th class="m-num">Mehrmenge</th><?php if($commercial): ?><th class="m-num">EP</th><th class="m-num">Vertrag</th><th class="m-num">Aufgemessen</th><?php endif; ?><th class="m-num" colspan="<?= $commercial?2:1 ?>">Fortschritt</th></tr></thead>
                    <tbody><?= $renderLv($source['nodes'],[]) ?></tbody>
                    <?php if($commercial): ?><tfoot>
                        <?php if((float)$source['adjustmentValue']!==0.0): ?><tr><th colspan="8" scope="row">Nachlass/Aufschlag anteilig<?= $source['adjustmentLabel']!==''?' ('.$escape($source['adjustmentLabel']).')':'' ?></th><td class="m-num"><?= $escape($money($source['adjustmentValue'])) ?></td><td colspan="3"></td></tr><?php endif; ?>
                        <tr><th colspan="8" scope="row">Summe <?= $escape($source['label']) ?></th><td class="m-num"><strong><?= $escape($money($source['contractValue'])) ?></strong></td><td class="m-num"><strong><?= $escape($money($source['measuredValue'])) ?></strong></td><td colspan="2" class="m-num muted">offen <?= $escape($money($source['openValue'])) ?><?= (float)$source['overrunValue']>0?' · Mehr '.$escape($money($source['overrunValue'])):'' ?></td></tr>
                    </tfoot><?php endif; ?>
                </table></div>
            </section>
            <?php endforeach; ?>
            <p class="empty-state" data-lv-empty hidden>Keine Positionen entsprechen dem Filter.</p>
            <details class="order-lv-help"><summary>Erläuterung</summary><p class="muted">Ausgeführt = abgeschlossene Aufmaße inkl. Korrekturen. Mehrmengen gleichen offene Mengen anderer Positionen nicht aus. Pfeil vor der Positionsnummer zeigt die Beiträge der einzelnen Aufmaße.</p></details>
        </div>
    </details>
    <?php elseif($order['orderType']!=='offer'): ?>
    <p class="notice">Direkter Regieauftrag ohne vereinbartes Leistungsverzeichnis. Leistungen werden über Rapporte nachgewiesen (Bereich „Ausführung“); Aufmaße sind erst mit angenommenen Nachträgen möglich.</p>
    <?php endif; ?>

    <?php if($mo!==null&&($mo['measurable']||$mo['measurements']!==[])): $completedMeasurements=array_values(array_filter($mo['measurements'],static fn(array $m):bool=>$m['status']==='completed')); ?>
    <details class="card order-section order-measurements" id="order-section-measurements" open>
        <summary class="section-heading"><h2><span class="section-icon" data-icon="ruler" aria-hidden="true"></span>Aufmaße (<?= count($mo['measurements']) ?>)</h2><span class="muted"><?= $escape($countLabel(count($completedMeasurements),'abgeschlossen','abgeschlossen')) ?><?= $draftMeasurements>0?' · '.$escape($countLabel($draftMeasurements,'Entwurf','Entwürfe')):'' ?><?= $commercial&&$mo['completedNetTotal']!==null?' · '.$escape($money($mo['completedNetTotal'])).' netto':'' ?></span>
            <span class="order-summary-actions">
                <?php if($completedMeasurements!==[]): ?><button class="button button-light button-small" type="button" data-summary-dialog="<?= $escape($order['id']) ?>" data-summary-priced="<?= $commercial?'1':'0' ?>" data-summary-measurements="<?= $escape(json_encode(array_map(static fn(array $m):array=>['id'=>$m['id'],'label'=>$m['measurementNumber'].' · '.(new DateTimeImmutable($m['measurementDate']))->format('d.m.Y')],$completedMeasurements),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)) ?>" data-icon="file-down">Gesamtaufmaß</button><?php endif; ?>
                <?php if($canBillServices&&$completedMeasurements!==[]): ?><button class="button button-light button-small" type="button" data-order-tab-link="billing" data-icon="badge-euro">Zur Abrechnung</button><?php endif; ?>
                <?php if($mo['measurable']&&$acceptsNewWork&&\App\Http\Session::can('measurements.write')): ?><button class="button button-small" type="button" data-create-measurement="<?= $escape($order['id']) ?>" data-icon="plus">Aufmaß anlegen</button><?php endif; ?>
            </span></summary>
        <div class="notice" data-measurement-message role="status" hidden></div>
        <?php if($mo['measurements']===[]): ?><p class="empty-state">Noch keine Aufmaße vorhanden.</p><?php else: ?>
        <div class="offer-detail-list order-grid-list"><?php foreach($mo['measurements'] as $measurement): ?>
            <?php $mb=$measurementBilling[$measurement['id']]??null; $stage=$mb!==null?\App\Domain\Billing\BillingStage::of(true,(string)$mb['billableValue'],(string)$mb['billedValue'],(string)$mb['reservedValue'],(string)$mb['availableValue'],(string)($mb['waivedValue']??'0')):null; ?>
            <div class="order-grid-row order-measurement-row">
                <a class="offer-detail-main" href="/measurements/<?= $escape(rawurlencode((string)$measurement['id'])) ?>"><strong><?= $escape($measurement['measurementNumber']?:'Entwurf') ?> · <?= $escape($measurement['title']) ?></strong><small><?= $measurement['correctedNumber']?'Korrektur zu '.$escape((string)$measurement['correctedNumber']).' · ':'' ?><?= $escape($countLabel((int)$measurement['itemCount'],'Position','Positionen')) ?><?= $measurement['serviceFrom']??null?' · Leistung '.$escape((new DateTimeImmutable($measurement['serviceFrom']))->format('d.m.Y')).(($measurement['serviceTo']??null)&&$measurement['serviceTo']!==$measurement['serviceFrom']?' – '.$escape((new DateTimeImmutable($measurement['serviceTo']))->format('d.m.Y')):''):'' ?></small></a>
                <span class="order-grid-cell"><span class="status-badge status-measurement-<?= $escape($measurement['status']) ?>"><?= $escape($measurementLabels[$measurement['status']]??$measurement['status']) ?></span></span>
                <span class="order-grid-cell measurement-billing-state"><?php if($stage!==null): // Abrechnungsstand, getrennt vom operativen Status ?><span class="status-badge status-stage-<?= $escape($stage['key']) ?>"<?= $stage['detail']!==''?' title="'.$escape($stage['detail']).'"':'' ?>><?= $escape($stage['label']) ?></span><?php foreach($mb['hints'] as $hint): ?><small class="measurement-billing-hint is-<?= $escape($hint['key']) ?>"><?= $escape($hint['label']) ?></small><?php endforeach; ?>
                <?php elseif($positionBilling!==null&&$measurement['status']==='completed'&&$measurement['correctedNumber']): ?><small class="muted">Abrechnung beim Ursprung <?= $escape((string)$measurement['correctedNumber']) ?></small><?php endif; ?></span>
                <strong class="order-grid-cell m-num"><?= $commercial&&$measurement['netTotal']!==null?$escape($money($measurement['netTotal'])):'' ?></strong>
                <time class="order-grid-cell" datetime="<?= $escape($measurement['measurementDate']) ?>"><?= $escape((new DateTimeImmutable($measurement['measurementDate']))->format('d.m.Y')) ?></time>
                <span class="order-grid-actions">
                    <?php if($mb!==null&&$canBillServices): ?><button class="button button-light button-compact" type="button" data-services-open data-services-measurement="<?= $escape($measurement['id']) ?>" data-icon="badge-euro"<?= $mb['hasAvailable']?'':' disabled title="'.$escape((float)$mb['unclarifiedValue']>0?'Nichts verfügbar: Mehrmengen zuerst klären.':'Nichts verfügbar: bereits abgerechnet oder zur Abrechnung vorbereitet.').'"' ?>>Abrechnen</button><?php endif; ?>
                    <a class="table-action" data-icon="eye" href="/measurements/<?= $escape(rawurlencode((string)$measurement['id'])) ?>">Öffnen</a>
                </span>
            </div>
        <?php endforeach; ?></div>
        <?php endif; ?>
    </details>
    <?php endif; ?>

    <details class="card order-section order-change-orders" id="order-section-addenda"<?= $order['changeOrders']!==[]?' open':'' ?>>
        <summary class="section-heading"><h2><span class="section-icon" data-icon="file-plus" aria-hidden="true"></span>Nachträge (<?= count($order['changeOrders']) ?>)</h2><span class="muted">Erst nach Annahme Teil des Auftrags</span><?php if($canWriteOrders&&$acceptsChanges): ?><span class="order-summary-actions"><button class="button button-small" type="button" data-create-change-order data-icon="plus">Nachtrag anlegen</button></span><?php endif; ?></summary>
        <?php if($order['changeOrders']===[]): ?><p class="empty-state">Noch keine Nachträge vorhanden.</p><?php else: ?><div class="offer-detail-list"><?php foreach($order['changeOrders'] as $changeOrder): ?><div class="offer-detail-row order-list-row"><a class="offer-detail-main" href="/offers/<?= $escape(rawurlencode((string)$changeOrder['id'])) ?>"><strong><?= $escape($changeOrder['title']) ?></strong><small><?= $escape($changeOrder['offerNumber']?:'Nachtragsentwurf ohne Nummer') ?><?= $changeOrder['revision']>0?' · Revision '.$escape((string)$changeOrder['revision']):'' ?> · <?php if($changeOrder['accepted']): ?>Im Auftragsumfang<?= $changeOrder['acceptedRevision']>0?' (Revision '.$escape((string)$changeOrder['acceptedRevision']).')':'' ?><?php elseif($changeOrder['status']==='submitted'): ?>Annahme ausstehend<?php elseif($changeOrder['status']==='rejected'): ?>Nicht übernommen<?php else: ?>Noch nicht abgegeben<?php endif; ?></small></a><span class="status-badge status-<?= $escape($changeOrder['status']) ?>"><?= $escape($offerLabels[$changeOrder['status']]??$changeOrder['status']) ?></span><strong class="order-list-amount"><?= $commercial?$escape($money($changeOrder['netTotal'])):'' ?></strong><span></span><a class="table-action" data-icon="eye" href="/offers/<?= $escape(rawurlencode((string)$changeOrder['id'])) ?>">Öffnen</a></div><?php endforeach; ?></div><?php endif; ?>
    </details>

    <?php if($order['orderType']==='offer'): ?>
    <details class="card order-section order-basis-card" id="order-section-basis">
        <summary class="section-heading"><h2><span class="section-icon" data-icon="file-text" aria-hidden="true"></span>Ursprüngliche Auftragsgrundlage</h2><span class="muted">Angebot <?= $escape((string)$order['sourceOfferNumber']) ?><?= $order['sourceRevision']>0?' · Revision '.$escape((string)$order['sourceRevision']):'' ?> · <?= $escape($countLabel($basisCounts['titles'],'Titel','Titel')) ?> · <?= $escape($countLabel($basisCounts['positions'],'Position','Positionen')) ?></span></summary>
        <p>Der bei Auftragserteilung archivierte Angebotsstand bleibt unverändert und ist die Grundlage des Leistungsverzeichnisses; angenommene Nachträge ergänzen ihn als eigene Quellen.</p>
        <a class="button button-light" data-icon="eye" href="/offers/<?= $escape(rawurlencode($order['sourceOfferId'])) ?>">Archivierten Angebotsstand anzeigen</a>
    </details>
    <?php endif; ?>
    </div>

<?php if($showExecution): ?>
    <div class="tab-panel order-panel" id="order-panel-execution" role="tabpanel" data-order-panel="execution" hidden>
    <?php
    // Ausführung: tägliche Arbeit am Auftrag. Direktaktionen nutzen die vorhandenen Dialoge bzw. Seiten
    // (keine neuen Erfassungswege); Rechte und Auftragsstatus wie in den jeweiligen Abschnitten.
    $canCreateReport=($workReports??null)!==null&&$workTracking&&$acceptsNewWork&&\App\Http\Session::can('workreports.write');
    $canCreateDaily=$showWork&&$workTracking&&$canWriteReports&&$acceptsNewWork;
    $canRequestMaterial=$procurement&&$acceptsNewWork&&\App\Http\Session::can('reports.write');
    $orderParam=$escape(rawurlencode((string)$order['id']));
    ?>
    <section class="order-execution-strip" aria-label="Ausführung im Überblick">
        <dl class="order-execution-facts">
            <?php if($showWork): ?><div><dt>Arbeitszeit</dt><dd><strong><?= $escape($hours($orderHours['hours'])) ?></strong><?php if($budget??null): ?> <small class="muted">von <?= $escape($hours($planned['hours'])) ?> kalkuliert</small><?php endif; ?></dd></div><?php endif; ?>
            <?php if(($workReports??null)!==null): ?><div><dt>Rapporte</dt><dd><strong><?= count($workReports) ?></strong><?= $submittedReports>0?' <small class="muted">'.$escape((string)$submittedReports).' zur Bewertung</small>':'' ?></dd></div><?php endif; ?>
            <?php if($showWork): ?><div><dt>Tagesberichte</dt><dd><strong><?= $escape((string)($dailyReportTotal??0)) ?></strong></dd></div><?php endif; ?>
            <?php if($showMaterial): ?><div><dt>Material offen</dt><dd><strong><?= $escape((string)$openMaterial) ?></strong><?= $purchaseOrders!==null?' <small class="muted">'.$escape($countLabel($purchaseTotal,'Bestellung','Bestellungen')).'</small>':'' ?></dd></div><?php endif; ?>
        </dl>
    </section>

    <?php if(($workReports??null)!==null): ?>
    <details class="card order-section order-work-reports" id="order-section-work-reports"<?= $workReports!==[]?' open':'' ?>>
        <summary class="section-heading"><h2><span class="section-icon" data-icon="clipboard-check" aria-hidden="true"></span>Rapporte (<?= count($workReports) ?>)</h2><span class="muted"><?= $submittedReports>0?$escape((string)$submittedReports).' zur Bewertung':'Leistungsnachweise' ?></span><?php if($canCreateReport): ?><span class="order-summary-actions"><button class="button button-small" type="button" data-create-work-report="<?= $escape($order['id']) ?>" data-icon="plus">Rapport anlegen</button></span><?php endif; ?></summary>
        <div class="notice" data-work-report-message role="status" hidden></div>
        <?php if($workReports===[]): ?><p class="empty-state">Noch keine Rapporte vorhanden.</p><?php else: ?>
        <div class="offer-detail-list"><?php foreach($workReports as $workReport): ?>
            <div class="offer-detail-row order-list-row">
                <a class="offer-detail-main" href="/work-reports/<?= $escape(rawurlencode((string)$workReport['id'])) ?>"><strong><?= $escape($workReport['reportNumber']?:'Entwurf ohne Nummer') ?></strong><small><?= $escape($workReport['creatorName']) ?> · <?= $escape($hours((string)$workReport['totalHours'])) ?><?= $workReport['confirmationStatus']==='confirmed'?' · vom Kunden bestätigt':'' ?><?= $workReport['correctedNumber']?' · Korrektur zu '.$escape((string)$workReport['correctedNumber']):'' ?></small></a>
                <span class="order-list-badges"><span class="status-badge status-work-<?= $escape($workReport['status']) ?>"><?= $escape($workReportLabels[$workReport['status']]??$workReport['status']) ?></span><?php
                // RC-011: Abrechnungsstatus aus WorkReportBillingState (nur mit Abrechnungs- und Preisrecht, kein eigener Status).
                $reportBillingState=$reportBillingStates[(string)$workReport['id']]??null;
                if($reportBillingState!==null&&$workReport['status']==='processed'): ?><button class="status-badge status-report-billing-<?= $escape($reportBillingState['billingStatus']) ?> status-badge-link" type="button" data-order-tab-link="billing" title="Abrechnungsstand im Reiter „Abrechnung“"><?= $escape($reportBillingState['billingStatus']==='billable'?'Noch nicht abgerechnet':$reportBillingState['billingStatusLabel']) ?></button><?php endif; ?></span>
                <strong class="order-list-amount"><?= array_key_exists('netTotal',$workReport)&&$workReport['netTotal']!==null?$escape($money($workReport['netTotal'])):'' ?></strong>
                <time datetime="<?= $escape($workReport['workDate']) ?>"><?= $escape((new DateTimeImmutable($workReport['workDate']))->format('d.m.Y')) ?></time>
                <a class="table-action" data-icon="eye" href="/work-reports/<?= $escape(rawurlencode((string)$workReport['id'])) ?>">Öffnen</a>
            </div>
        <?php endforeach; ?></div>
        <?php endif; ?>
    </details>
    <?php endif; ?>

    <?php if($showWork): ?>
    <details class="card order-section order-daily-reports" id="order-section-daily-reports"<?= ($dailyReports??[])!==[]?' open':'' ?>>
        <summary class="section-heading"><h2><span class="section-icon" data-icon="calendar-days" aria-hidden="true"></span>Tagesberichte (<?= $escape((string)($dailyReportTotal??count($dailyReports??[]))) ?>)</h2><span class="muted"><?= $escape($hours($orderHours['bySource']['daily_report']??'0')) ?></span><?php if($canCreateDaily): ?><span class="order-summary-actions"><a class="button button-small" data-icon="plus" href="/daily-reports?create_for=<?= $orderParam ?>">Bericht anlegen</a></span><?php endif; ?></summary>
        <?php if(($dailyReports??[])===[]): ?><p class="empty-state">Noch keine Tagesberichte vorhanden.</p><?php else: ?><div class="offer-detail-list"><?php foreach($dailyReports as $report): ?><div class="offer-detail-row order-list-row"><a class="offer-detail-main" href="/daily-reports/<?= $escape(rawurlencode((string)$report['id'])) ?>"><strong><?= $escape($report['title']?:'Tagesbericht vom '.(new DateTimeImmutable($report['report_date']))->format('d.m.Y')) ?></strong><small><?= $escape($report['employee_names']?:'Keine Arbeitszeiten') ?></small></a><span></span><span class="order-list-amount"><?= $escape($hours((string)$report['total_hours'])) ?></span><time datetime="<?= $escape($report['report_date']) ?>"><?= $escape((new DateTimeImmutable($report['report_date']))->format('d.m.Y')) ?></time><a class="table-action" data-icon="eye" href="/daily-reports/<?= $escape(rawurlencode((string)$report['id'])) ?>">Öffnen</a></div><?php endforeach; ?></div><?php if(($dailyReportTotal??0)>count($dailyReports)): ?><p class="order-report-more"><a class="text-link" href="/daily-reports?order=<?= $orderParam ?>">Alle <?= $escape((string)$dailyReportTotal) ?> Tagesberichte anzeigen</a></p><?php endif; ?><?php endif; ?>
    </details>

    <details class="card order-section order-hours" id="order-section-hours">
        <summary class="section-heading"><h2><span class="section-icon" data-icon="clock-3" aria-hidden="true"></span>Arbeitszeiten</h2><span class="muted"><?= $escape($hours($orderHours['hours'])) ?> gesamt · <?= $escape($hours($orderHours['provisionalHours'])) ?> vorläufig</span><?php if($workTracking): ?><span class="order-summary-actions"><a class="button button-light button-small" data-icon="clock-3" href="/time-tracking?view=report&amp;order=<?= $orderParam ?>">Zeitauswertung</a></span><?php endif; ?></summary>
        <dl class="order-figures order-figures-inline">
            <div><dt>Aus Rapporten</dt><dd><?= $escape($hours($orderHours['bySource']['work_report']??'0')) ?></dd></div>
            <div><dt>Aus Tagesberichten</dt><dd><?= $escape($hours($orderHours['bySource']['daily_report']??'0')) ?></dd></div>
            <div><dt>Manuell erfasst</dt><dd><?= $escape($hours($orderHours['bySource']['manual']??'0')) ?></dd></div>
            <div><dt>Festgeschrieben</dt><dd><?= $escape($hours($orderHours['approvedHours'])) ?></dd></div>
            <?php if($planned!==null): ?><div><dt>Kalkuliert<?= $planned['complete']?'':' (unvollständig)' ?></dt><dd><?= $escape($planned['hours']!==null?$hours($planned['hours']):'unbekannt') ?><?= $planned['consumption']!==null?' <small class="muted">'.$escape($percent($planned['consumption'])).' verbraucht</small>':'' ?></dd></div><?php endif; ?>
            <?php if(isset($orderHours['costs'])): ?><div><dt>Ist-Lohnkosten</dt><dd><?= $escape($money($orderHours['costs'])) ?><?= $orderHours['costsComplete']?'':' <small class="muted">ohne Buchungen ohne Kostensatz</small>' ?></dd></div><?php endif; ?>
        </dl>
        <p class="muted">Jede Buchung zählt genau einmal. Vorläufig = noch nicht festgeschrieben.</p>
    </details>
    <?php endif; ?>

    <?php if($showMaterial): ?>
    <?php // Material und Bestellungen als ein Abschnitt; der Wurzelknoten trägt data-order-material für material-requests.js. ?>
    <details class="card order-section order-material-requests" id="order-section-material" data-order-material data-order-id="<?= $escape($order['id']) ?>" data-order-label="<?= $escape($order['orderNumber'].' · '.$order['title']) ?>"<?= $openMaterial>0||$purchaseItems!==[]?' open':'' ?>>
        <summary class="section-heading"><h2><span class="section-icon" data-icon="package" aria-hidden="true"></span>Material und Bestellungen</h2><span class="muted"><?= $escape((string)$openMaterial) ?> Anforderungen offen<?= $purchaseOrders!==null?' · '.$escape($countLabel($purchaseTotal,'Bestellung','Bestellungen')):'' ?></span><?php if($canRequestMaterial): ?><span class="order-summary-actions"><button class="button button-small" type="button" data-add-material data-icon="plus">Material anfordern</button></span><?php endif; ?></summary>
        <div class="order-subsection">
            <div class="order-subsection-head"><h3>Materialanforderungen</h3><a class="text-link" href="/material-requests?order=<?= $orderParam ?>&amp;status=all">Alle anzeigen</a></div>
            <div class="notice" data-material-message role="status" hidden></div>
            <div data-material-requests></div>
            <script type="application/json" data-material-json><?= json_encode($materialRequests ?? [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
        </div>
        <?php if($purchaseOrders!==null&&($procurement||$purchaseTotal>0)): ?>
        <div class="order-subsection" id="order-section-purchase-orders">
            <div class="order-subsection-head"><h3>Bestellungen (<?= $escape((string)$purchaseTotal) ?>)</h3><a class="text-link" href="/purchase-orders?order=<?= $orderParam ?>">Alle anzeigen</a></div>
            <?php if($purchaseItems===[]): ?><p class="empty-state">Noch keine Bestellungen vorhanden.</p><?php else: ?><div class="offer-detail-list"><?php foreach($purchaseItems as $purchase): ?>
                <div class="offer-detail-row order-list-row">
                    <a class="offer-detail-main" href="/purchase-orders/<?= $escape(rawurlencode((string)$purchase['id'])) ?>"><strong><?= $escape($purchase['orderNumber']?:'Entwurf ohne Nummer') ?></strong><small><?= $escape($purchase['supplierName']) ?><?= ($purchase['title']??'')!==''?' · '.$escape($purchase['title']):'' ?></small></a>
                    <span class="status-badge status-po-status-<?= $escape($purchase['status']) ?>"><?= $escape($purchase['statusLabel']) ?></span>
                    <span class="order-list-amount"><?= $escape($purchase['placed']?$purchase['deliveryLabel']:'') ?></span>
                    <time datetime="<?= $escape((string)$purchase['orderDate']) ?>"><?= $purchase['orderDate']?$escape((new DateTimeImmutable($purchase['orderDate']))->format('d.m.Y')):'' ?></time>
                    <a class="table-action" data-icon="eye" href="/purchase-orders/<?= $escape(rawurlencode((string)$purchase['id'])) ?>">Öffnen</a>
                </div>
            <?php endforeach; ?></div><?php endif; ?>
        </div>
        <?php endif; ?>
    </details>
    <?php endif; ?>
    </div>
<?php endif; ?>
<?php if($showBilling): ?>
    <div class="tab-panel order-panel" id="order-panel-billing" role="tabpanel" data-order-panel="billing" hidden>
        <div class="form-stack" data-order-billing data-order-id="<?= $escape($order['id']) ?>" data-billing-order-number="<?= $escape((string)$order['orderNumber']) ?>" data-billing-order-title="<?= $escape((string)$order['title']) ?>"><p class="muted">Abrechnungsstand wird geladen …</p></div>
    </div>
<?php endif; ?>
    <div class="tab-panel order-panel" id="order-panel-documents" role="tabpanel" data-order-panel="documents" hidden>
<?php $documentTarget = ['order', (string) $order['id']]; $documentWritePermission = 'orders.write'; require dirname(__DIR__) . '/partials/document-section.php'; ?>
    </div>
</div>
<script src="/assets/material-requests.js?v=<?= $escape((string)filemtime(dirname(__DIR__,2).'/public/assets/material-requests.js')) ?>" defer></script>
<script src="/assets/measurements.js?v=<?= $escape((string)filemtime(dirname(__DIR__,2).'/public/assets/measurements.js')) ?>" defer></script>
<script src="/assets/work-reports.js?v=<?= $escape((string)filemtime(dirname(__DIR__,2).'/public/assets/work-reports.js')) ?>" defer></script>
<script src="/assets/order-employees.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/order-employees.js')) ?>" defer></script>
<script src="/assets/order-contacts.js?v=<?= $escape((string)filemtime(dirname(__DIR__,2).'/public/assets/order-contacts.js')) ?>" defer></script>
<?php if($showBilling): ?><script src="/assets/billing-ui.js?v=<?= $escape((string)filemtime(dirname(__DIR__,2).'/public/assets/billing-ui.js')) ?>" defer></script>
<script src="/assets/billing-corrections.js?v=<?= $escape((string)filemtime(dirname(__DIR__,2).'/public/assets/billing-corrections.js')) ?>" defer></script>
<script src="/assets/services-model.js?v=<?= $escape((string)filemtime(dirname(__DIR__,2).'/public/assets/services-model.js')) ?>" defer></script><script src="/assets/order-services.js?v=<?= $escape((string)filemtime(dirname(__DIR__,2).'/public/assets/order-services.js')) ?>" defer></script>
<script src="/assets/order-billing.js?v=<?= $escape((string)filemtime(dirname(__DIR__,2).'/public/assets/order-billing.js')) ?>" defer></script><?php endif; ?>
<?php if($qc): ?><script src="/assets/order-quantities.js?v=<?= $escape((string)filemtime(dirname(__DIR__,2).'/public/assets/order-quantities.js')) ?>" defer></script><?php endif; ?>
<script src="/assets/order-detail.js?v=<?= $escape((string)filemtime(dirname(__DIR__,2).'/public/assets/order-detail.js')) ?>" defer></script>
