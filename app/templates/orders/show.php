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
$offerLabels=['draft'=>'Entwurf','submitted'=>'Abgegeben','commissioned'=>'Angenommen','rejected'=>'Abgelehnt'];
// Statusregeln zentral (OrderWorkRules): neue Leistungen nur bei offen/in Bearbeitung, Rücknahme nur Administratoren.
$next=\App\Application\OrderWorkRules::FORWARD;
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
    <nav class="breadcrumb" aria-label="Brotkrümelnavigation"><ol><li><a href="/orders">Aufträge</a></li><?php if($order['projectId']!==null): ?><li><a href="/projects/<?= $escape(rawurlencode((string)$order['projectId'])) ?>"><?= $escape((string)$order['projectName']) ?></a></li><?php endif; ?><li aria-current="page"><?= $escape($order['orderNumber']) ?></li></ol></nav>

    <section class="card order-header-card">
        <div class="page-heading order-detail-heading">
            <div class="order-heading-main">
                <h1><span class="order-heading-number"><?= $escape($order['orderNumber']) ?></span><span aria-hidden="true"> · </span><span data-order-title><?= $escape($order['title']) ?></span></h1>
                <div class="document-status-line"><span class="status-badge status-<?= $escape($order['status']) ?>" title="Operativer Status"><?= $escape($labels[$order['status']]) ?></span><?php if($canSeeBilling&&$order['status']==='completed'): ?><?php if($billingClosed): ?><span class="status-badge status-billing-closed" title="Kaufmännischer Status<?= $billingClosure['closedAt']?' · seit '.$escape((new DateTimeImmutable($billingClosure['closedAt']))->format('d.m.Y')):'' ?>"><?= $escape($billingClosure['label']) ?></span><?php else: ?><span class="status-badge status-billing-open" title="Kaufmännischer Status"><?= $escape(\App\Application\OrderWorkRules::BILLING_OPEN_LABEL) ?></span><?php endif; ?><?php endif; ?><span><?= $escape($order['orderType']==='offer'?'Angebotsauftrag':'Regieauftrag') ?></span></div>
            </div>
            <div class="order-detail-actions">
                <?php if($canWriteOrders): ?><button class="button button-light" type="button" data-edit-order data-icon="square-pen">Bearbeiten</button><?php endif; ?>
                <?php if($canWriteOrders&&isset($next[$order['status']])): ?><button class="button" type="button" data-next-status="<?= $escape($next[$order['status']]) ?>" data-next-status-label="<?= $escape($labels[$next[$order['status']]]) ?>" data-icon="refresh-cw"><?= $escape($labels[$next[$order['status']]]) ?> setzen</button><?php endif; ?>
                <?php if($canCloseBilling): ?><button class="button" type="button" data-billing-close data-icon="clipboard-check">Kaufmännisch abschließen</button><?php endif; ?>
                <?php if($billingClosed&&$isAdmin&&$billingClosure['kind']!==null): ?><button class="button button-light" type="button" data-billing-reopen="<?= $escape($billingClosure['kind']) ?>" data-icon="undo-2">Abrechnung wieder öffnen</button><?php endif; ?>
                <?php if($canWriteOrders&&$isAdmin&&!$billingClosed&&$acceptsChanges&&isset($revert[$order['status']])): ?><button class="button button-light" type="button" data-revert-status="<?= $escape($revert[$order['status']]) ?>" data-revert-status-label="<?= $escape($labels[$revert[$order['status']]]) ?>" data-icon="undo-2">Zurück auf „<?= $escape($labels[$revert[$order['status']]]) ?>“</button><?php endif; ?>
            </div>
        </div>
        <?php if(!$acceptsNewWork): ?><details class="notice notice-warning order-status-notice notice-compact"><summary>Auftrag <?= $escape(mb_strtolower($labels[$order['status']])) ?>: keine neuen Erfassungen</summary><p>Dieser Auftrag ist <?= $escape(mb_strtolower($labels[$order['status']])) ?>. Neue Zeitbuchungen, Tagesberichte, Rapporte, Aufmaße und Materialanforderungen sind nicht mehr möglich. <?= $acceptsChanges?'Bestehende Entwürfe und Korrekturen bleiben möglich':'Der Auftrag ist kaufmännisch abgeschlossen: Rapportbewertungen, Korrekturen, Aufmaßabschlüsse und Nachträge sind gesperrt' ?>; Lieferantenrechnungen, Gutschriften, Lieferungen und Kostenkorrekturen bleiben zulässig.</p></details><?php endif; ?>
        <p class="order-description" data-order-description<?= $order['description']===''?' hidden':'' ?>><?= $escape($order['description']) ?></p>
        <form class="order-edit-form" data-order-edit hidden novalidate>
            <div class="form-grid order-edit-fields">
                <label>Auftragsbezeichnung<input name="title" maxlength="200" required value="<?= $escape($order['title']) ?>"></label>
                <label>Objekt (optional)<select name="projectId"><option value="">Kein Objekt</option><?php foreach($orderProjects as $project): ?><option value="<?= $escape($project['id']) ?>"<?= $project['id']===$order['projectId']?' selected':'' ?>><?= $escape(trim((string)($project['project_number']??'').' · '.$project['name'],' ·').($project['status']==='archived'?' (archiviert)':'')) ?></option><?php endforeach; ?></select></label>
                <label>Auftragsbeschreibung (optional)<textarea name="description" maxlength="5000" rows="3"><?= $escape($order['description']) ?></textarea></label>
            </div>
            <p class="field-error" data-order-edit-error hidden></p>
            <div class="form-actions form-actions-end"><button class="button button-light" type="button" data-cancel-order-edit>Abbrechen</button><button class="button" type="submit" data-icon="save">Speichern</button></div>
        </form>
    </section>


<?php
// Phase 5.4.1: Informationsarchitektur des Auftrags. Fünf Hauptbereiche ohne verschachtelte Reiter:
// Übersicht · Leistungen (Leistungsverzeichnis, Aufmaße, Nachträge, Grundlage) · Ausführung (Rapporte,
// Tagesberichte, Zeiten, Material, Bestellungen) · Abrechnung · Dokumente. Unterbereiche sind einklappbar;
// frühere Direktlinks (#measurements, #material) führen auf den passenden Bereich (order-detail.js).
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
    // Abrechnung (Phase 5.2): nur mit Abrechnungs- und Verkaufsrecht; bei deaktiviertem Modul lesend.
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
$percent=static fn(?string $value):string=>$value===null?'–':$number($value,2).' %';
// CSP-sichere Balkenbreiten (bar-pct-0 … bar-pct-100, wie in der Kalkulationsübersicht des Angebotseditors).
$bar=static function(float $part,float $whole):string{if($whole<=0)return 'bar-pct-0';return 'bar-pct-'.max(0,min(100,(int)round($part/$whole*100)));};
$progress=$orderProgress??null;
$totals=$progress['totals']??null;
$mo=$measurementOverview??null;
$billingSummary=$billingOverview['summary']??null;
$reportBilling=$billingOverview['workReportBilling']['totals']??null;
$measurementLabels=['draft'=>'Entwurf','completed'=>'Abgeschlossen'];
$workReportLabels=['draft'=>'Entwurf','submitted'=>'Eingereicht','processed'=>'Bewertet'];
$draftMeasurements=$mo!==null?count(array_filter($mo['measurements'],static fn(array $m):bool=>$m['status']==='draft')):0;
$submittedReports=count(array_filter($workReports??[],static fn(array $r):bool=>$r['status']==='submitted'));
$pendingAddenda=count(array_filter($order['changeOrders'],static fn(array $c):bool=>!$c['accepted']&&$c['status']==='submitted'));
// Auftragsgrundlage: Anzahl Titel und Positionen statt „Hauptelemente“.
$basisCounts=['titles'=>0,'positions'=>0];
$countNodes=static function(array $nodes)use(&$countNodes,&$basisCounts):void{foreach($nodes as $node){if(!is_array($node))continue;if(($node['type']??'')==='title'){$basisCounts['titles']++;$countNodes(is_array($node['children']??null)?$node['children']:[]);}elseif(($node['type']??'')==='position')$basisCounts['positions']++;}};
if(is_array($order['basis']['nodes']??null))$countNodes($order['basis']['nodes']);
elseif($progress!==null)foreach($progress['sources'] as $source)if(!$source['addendum']){$walkCount=static function(array $nodes)use(&$walkCount,&$basisCounts):void{foreach($nodes as $node){if($node['kind']==='title'){$basisCounts['titles']++;$walkCount($node['children']);}else $basisCounts['positions']++;}};$walkCount($source['nodes']);}

// Handlungsbedarf: nur tatsächlich vorhandene Hinweise, jeweils mit Ziel.
$actions=[];
if($pendingAddenda>0)$actions[]=['services:addenda',$countLabel($pendingAddenda,'Nachtrag wartet','Nachträge warten').' auf Annahme'];
if($draftMeasurements>0)$actions[]=['services:measurements',$countLabel($draftMeasurements,'Aufmaßentwurf','Aufmaßentwürfe').' noch nicht abgeschlossen'];
if($submittedReports>0)$actions[]=['execution:work-reports',$countLabel($submittedReports,'Rapport','Rapporte').' eingereicht, noch nicht bewertet'];
if($openMaterial>0&&$showMaterial)$actions[]=['execution:material',$countLabel($openMaterial,'offene Materialanforderung','offene Materialanforderungen')];
if($commercial&&$totals!==null&&(float)$totals['overrunValue']>0)$actions[]=['services:lv:overrun','Mehrmengen von '.$money($totals['overrunValue']).' netto – kaufmännische Behandlung prüfen (Vertragspreis, Nachtrag oder Klärung)'];
if($billingSummary!==null&&($billingSummary['counts']['prepared']??0)>0)$actions[]=['billing',$countLabel((int)$billingSummary['counts']['prepared'],'vorbereitete Abrechnung','vorbereitete Abrechnungen').' noch nicht als Rechnung erfasst'];
if($billingSummary!==null&&(float)$billingSummary['unassignedNetTotal']>0)$actions[]=['billing','Nicht zugeordnete Rechnungsbeträge: '.$money($billingSummary['unassignedNetTotal'])];
if($reportBilling!==null&&(float)$reportBilling['availableAmount']>0)$actions[]=['billing','Bewertete Rapportleistungen noch nicht abgerechnet: '.$money($reportBilling['availableAmount'])];
if(($billingOverview['review']['pending']??false)===true)$actions[]=['billing','Abrechnungsstand ungeprüft (übernommener Altbestand)'];
if($totals!==null&&$totals['determinable']&&$totals['counts']['notStarted']===0&&$totals['counts']['partial']===0&&$order['status']==='in_progress')$actions[]=['services:lv','Alle vereinbarten Positionen sind aufgemessen – operativen Abschluss des Auftrags prüfen'];
?>
    <nav class="tabs order-tabs" aria-label="Auftragsbereiche" role="tablist">
        <?php foreach($tabs as $key=>$label): ?><button class="tab-button<?= $key==='overview'?' active':'' ?>" type="button" role="tab" aria-selected="<?= $key==='overview'?'true':'false' ?>" aria-controls="order-panel-<?= $escape($key) ?>" data-order-tab="<?= $escape($key) ?>"><?= $escape($label) ?></button><?php endforeach; ?>
    </nav>

    <div class="tab-panel order-panel" id="order-panel-overview" role="tabpanel" data-order-panel="overview">
    <?php if($actions!==[]): ?>
    <section class="order-actions-needed" aria-labelledby="order-actions-title">
        <h2 id="order-actions-title"><span class="section-icon" data-icon="alert-triangle" aria-hidden="true"></span>Handlungsbedarf</h2>
        <ul><?php foreach($actions as [$target,$text]): ?><li><button class="link-button" type="button" data-order-tab-link="<?= $escape($target) ?>"><?= $escape($text) ?></button></li><?php endforeach; ?></ul>
    </section>
    <?php endif; ?>

    <div class="order-overview-sheet">
        <section class="order-figure-block" aria-labelledby="order-data-title">
            <h2 id="order-data-title">Auftragsdaten</h2>
            <dl class="order-figures">
                <div><dt>Kunde</dt><dd><?php if(\App\Http\Session::can('contacts.read')): ?><a href="/customers/<?= $escape(rawurlencode((string)$order['customerId'])) ?>"><?= $escape($order['customerName']) ?></a><?php else: ?><?= $escape($order['customerName']) ?><?php endif; ?></dd></div>
                <div><dt>Objekt</dt><dd><?php if($order['projectId']!==null): ?><a href="/projects/<?= $escape(rawurlencode((string)$order['projectId'])) ?>"><?= $escape(trim((string)($order['projectNumber']??'').' · '.(string)($order['projectName']??''),' ·')) ?></a><?php else: ?>Ohne Objekt<?php endif; ?></dd></div>
                <div><dt>Auftragsart</dt><dd><?= $escape($order['orderType']==='offer'?'Angebotsauftrag':'Regieauftrag') ?></dd></div>
                <div><dt>Auftragsdatum</dt><dd><?= $escape((new DateTimeImmutable($order['orderDate']))->format('d.m.Y')) ?></dd></div>
                <?php if($order['orderType']==='offer'&&($order['sourceOfferId']??null)!==null): ?><div><dt>Angebot</dt><dd><a href="/offers/<?= $escape(rawurlencode((string)$order['sourceOfferId'])) ?>"><?= $escape((string)$order['sourceOfferNumber']) ?><?= $order['sourceRevision']>0?' · Revision '.$escape((string)$order['sourceRevision']):'' ?></a></dd></div><?php endif; ?>
                <div><dt>Operativer Status</dt><dd><?= $escape($labels[$order['status']]) ?></dd></div>
                <?php if($canSeeBilling): ?><div><dt>Kaufmännisch</dt><dd><?= $escape($billingClosed?$billingClosure['label']:\App\Application\OrderWorkRules::BILLING_OPEN_LABEL) ?></dd></div><?php endif; ?>
            </dl>
        </section>

        <?php if($commercial): ?>
        <section class="order-figure-block" aria-labelledby="order-contract-title">
            <h2 id="order-contract-title">Vertragswerte <small>netto</small></h2>
            <dl class="order-figures order-figures-money">
                <div><dt>Ursprüngliche Auftragssumme</dt><dd><?= $escape($order['originalNetTotal']===null?'Keine vereinbarte Summe':$money($order['originalNetTotal'])) ?></dd></div>
                <div><dt>Angenommene Nachträge</dt><dd><button class="link-button" type="button" data-order-tab-link="services:addenda"><?= $escape($money($order['acceptedAddendaNetTotal'])) ?></button></dd></div>
                <div class="is-total"><dt>Aktuelle Auftragssumme</dt><dd><?= $escape($order['currentContractNetTotal']===null?'Keine vereinbarte Summe':$money($order['currentContractNetTotal'])) ?></dd></div>
                <?php if($totals!==null&&$totals['determinable']): ?><div><dt title="Aktuelle Auftragssumme zuzüglich bekannter Mehrmengen und ausgeführter Bedarfspositionen">Prognose Endwert</dt><dd><?= $escape($money($totals['forecastValue'])) ?></dd></div><?php endif; ?>
            </dl>
        </section>
        <?php endif; ?>

        <?php if($totals!==null): $c=$totals['counts']; ?>
        <section class="order-figure-block" aria-labelledby="order-progress-title">
            <h2 id="order-progress-title">Leistungsstand <small>aus abgeschlossenen Aufmaßen</small></h2>
            <?php if($commercial&&$totals['determinable']): $contract=(float)$totals['contractValue'];$scale=$contract+(float)$totals['overrunValue']; ?>
            <div class="offer-economy-bar order-progress-bar" role="img" aria-label="Ausgeführt <?= $escape($percent($totals['valueProgress'])) ?>, offen <?= $escape($money($totals['openValue'])) ?>, Mehrmengen <?= $escape($money($totals['overrunValue'])) ?>"><i class="done <?= $bar((float)$totals['withinValue'],$scale) ?>"></i><i class="open <?= $bar((float)$totals['openValue'],$scale) ?>"></i><i class="overrun <?= $bar((float)$totals['overrunValue'],$scale) ?>"></i></div>
            <div class="offer-analysis-legend"><span><i class="done"></i>Ausgeführt <?= $escape($percent($totals['valueProgress'])) ?></span><span><i class="open"></i>Offen</span><?php if((float)$totals['overrunValue']>0): ?><span><i class="overrun"></i>Mehrmengen</span><?php endif; ?></div>
            <?php endif; ?>
            <dl class="order-figures order-figures-money">
                <?php if($commercial): ?>
                <?php if($totals['determinable']): ?><div class="is-total"><dt title="Wert innerhalb der vereinbarten Mengen / Vertragswert; Mehrmengen gleichen Mindermengen nicht aus">Fortschritt (wertgewichtet)</dt><dd><?= $escape($percent($totals['valueProgress'])) ?></dd></div><?php else: ?><div><dt>Fortschritt</dt><dd class="muted"><?= $escape((string)$totals['undeterminableReason']) ?></dd></div><?php endif; ?>
                <div><dt>Aufgemessener Wert</dt><dd><?= $escape($money($totals['measuredValue'])) ?><?php if($totals['determinable']): ?> <small class="muted"><?= $escape($percent($totals['measuredShare'])) ?> der Vertragssumme</small><?php endif; ?></dd></div>
                <div><dt>Davon innerhalb des Vertrags</dt><dd><?= $escape($money($totals['withinValue'])) ?></dd></div>
                <div><dt>Offener Vertragsumfang</dt><dd><button class="link-button" type="button" data-order-tab-link="services:lv:open"><?= $escape($money($totals['openValue'])) ?></button></dd></div>
                <div><dt>Mehrmengen</dt><dd><?php if((float)$totals['overrunValue']>0): ?><button class="link-button" type="button" data-order-tab-link="services:lv:overrun"><?= $escape($money($totals['overrunValue'])) ?></button><?php else: ?><?= $escape($money($totals['overrunValue'])) ?><?php endif; ?></dd></div>
                <?php if((float)$totals['optionalValue']!==0.0): ?><div><dt>Bedarfs-/Alternativpositionen ausgeführt</dt><dd><?= $escape($money($totals['optionalValue'])) ?></dd></div><?php endif; ?>
                <?php if($reportBilling!==null&&(float)$reportBilling['evaluatedAmount']>0): ?><div><dt>Bewertete Rapporte</dt><dd><button class="link-button" type="button" data-order-tab-link="execution:work-reports"><?= $escape($money($reportBilling['evaluatedAmount'])) ?></button></dd></div><?php endif; ?>
                <?php endif; ?>
                <div><dt>Positionen</dt><dd><button class="link-button" type="button" data-order-tab-link="services:lv"><?= $escape((string)$c['started']) ?> von <?= $escape((string)$c['positions']) ?> begonnen · <?= $escape((string)($c['complete']+$c['overrun'])) ?> vollständig</button><?php if($c['overrun']>0): ?> <small class="muted">davon <?= $escape((string)$c['overrun']) ?> mit Mehrmenge</small><?php endif; ?></dd></div>
            </dl>
        </section>
        <?php elseif($order['orderType']!=='offer'&&$reportBilling!==null): ?>
        <section class="order-figure-block" aria-labelledby="order-progress-title">
            <h2 id="order-progress-title">Leistungsstand <small>Regieauftrag</small></h2>
            <dl class="order-figures order-figures-money">
                <div><dt>Bewertete Rapporte</dt><dd><button class="link-button" type="button" data-order-tab-link="execution:work-reports"><?= $escape($money($reportBilling['evaluatedAmount'])) ?></button></dd></div>
                <div><dt>Davon abrechenbar</dt><dd><?= $escape($money($reportBilling['billableAmount'])) ?></dd></div>
                <?php if(($reportBilling['pendingCount']??0)>0): ?><div><dt>Noch nicht bewertet</dt><dd><?= $escape($countLabel((int)$reportBilling['pendingCount'],'Rapport','Rapporte')) ?></dd></div><?php endif; ?>
            </dl>
        </section>
        <?php endif; ?>

        <?php if($billingSummary!==null): $current=$billingSummary['currentContractNetTotal']; ?>
        <section class="order-figure-block" aria-labelledby="order-billing-title">
            <h2 id="order-billing-title">Abrechnung <small>netto</small></h2>
            <?php if($current!==null&&(float)$current>0): $base=max((float)$current,(float)$billingSummary['invoicedNetTotal']+(float)$billingSummary['preparedNetTotal']); ?>
            <div class="offer-economy-bar order-progress-bar" role="img" aria-label="Abgerechnet <?= $escape($money($billingSummary['invoicedNetTotal'])) ?>, vorbereitet <?= $escape($money($billingSummary['preparedNetTotal'])) ?>"><i class="done <?= $bar((float)$billingSummary['invoicedNetTotal'],$base) ?>"></i><i class="prepared <?= $bar((float)$billingSummary['preparedNetTotal'],$base) ?>"></i></div>
            <div class="offer-analysis-legend"><span><i class="done"></i>Abgerechnet</span><span><i class="prepared"></i>Vorbereitet</span><span><i class="open"></i>Noch abrechenbar</span></div>
            <?php endif; ?>
            <dl class="order-figures order-figures-money">
                <div class="is-total"><dt>Abgerechnet<?= $billingSummary['invoicedComplete']?'':' (bekannte Teilsumme)' ?></dt><dd><button class="link-button" type="button" data-order-tab-link="billing"><?= $escape($money($billingSummary['invoicedNetTotal'])) ?></button></dd></div>
                <div><dt>Vorbereitet</dt><dd><?= $escape($money($billingSummary['preparedNetTotal'])) ?></dd></div>
                <div><dt>Noch abrechenbar (Vertrag)</dt><dd><?= $escape($billingSummary['remainingContractNetTotal']!==null?$money($billingSummary['remainingContractNetTotal']):($billingSummary['remainingReason']==='no_contract'?'Keine vereinbarte Summe':'Nicht bestimmbar')) ?></dd></div>
                <?php if((float)$billingSummary['unassignedNetTotal']>0): ?><div><dt>Nicht zugeordnet</dt><dd><?= $escape($money($billingSummary['unassignedNetTotal'])) ?></dd></div><?php endif; ?>
                <?php if((float)$billingSummary['progressNetTotal']>0): ?><div><dt>Abschläge</dt><dd><?= $escape($money($billingSummary['progressNetTotal'])) ?> <small class="muted">davon offen <?= $escape($money($billingSummary['openProgressNetTotal'])) ?></small></dd></div><?php endif; ?>
            </dl>
        </section>
        <?php endif; ?>

        <?php if($showExecution): $actual=(float)$orderHours['hours']; ?>
        <section class="order-figure-block" aria-labelledby="order-execution-title">
            <h2 id="order-execution-title">Ausführung und Kosten</h2>
            <?php if(($plannedEffort??null)!==null&&(float)$plannedEffort['hours']>0): $plannedHours=(float)$plannedEffort['hours'];$scale=max($plannedHours,$actual); ?>
            <div class="order-hours-compare" role="img" aria-label="Kalkuliert <?= $escape($hours($plannedEffort['hours'])) ?>, erfasst <?= $escape($hours($orderHours['hours'])) ?>">
                <div class="offer-analysis-bar-row"><span>Kalkuliert</span><span class="offer-analysis-bar"><i class="planned <?= $bar($plannedHours,$scale) ?>"></i></span><strong><?= $escape($hours($plannedEffort['hours'])) ?></strong></div>
                <div class="offer-analysis-bar-row"><span>Erfasst</span><span class="offer-analysis-bar"><i class="<?= $actual>$plannedHours?'over':'actual' ?> <?= $bar($actual,$scale) ?>"></i></span><strong><?= $escape($hours($orderHours['hours'])) ?></strong></div>
            </div>
            <?php endif; ?>
            <dl class="order-figures">
                <?php if($showWork): ?><div><dt>Erfasste Arbeitsstunden</dt><dd><button class="link-button" type="button" data-order-tab-link="execution:hours"><?= $escape($hours($orderHours['hours'])) ?></button> <small class="muted"><?= $escape($hours($orderHours['approvedHours'])) ?> festgeschrieben</small></dd></div><?php endif; ?>
                <?php if(($plannedEffort??null)!==null): ?><div><dt>Kalkulierte Kosten (Grundlage)</dt><dd><?= $escape($money($plannedEffort['costs'])) ?><?= $plannedEffort['complete']?'':' <small class="muted">Kostenbasis unvollständig</small>' ?></dd></div><?php endif; ?>
                <?php if(isset($orderHours['costs'])): ?><div><dt>Bekannte Lohnkosten</dt><dd><?= $escape($money($orderHours['costs'])) ?><?= $orderHours['costsComplete']?'':' <small class="muted">ohne Buchungen ohne Kostensatz</small>' ?></dd></div><?php endif; ?>
                <?php if(($purchaseCosts??null)!==null): $unknownCosts=count(array_filter($purchaseCosts['items'],static fn(array $item):bool=>$item['amount']===null)); ?><div><dt>Bekannte Bestellkosten</dt><dd><?= $escape($money($purchaseCosts['total'])) ?><?php if($unknownCosts>0): ?> <small class="muted"><?= $escape($countLabel($unknownCosts,'Bestellung','Bestellungen')) ?> ohne bekannte Kosten</small><?php endif; ?></dd></div><?php endif; ?>
                <?php if(($workReports??null)!==null): ?><div><dt>Rapporte</dt><dd><button class="link-button" type="button" data-order-tab-link="execution:work-reports"><?= $escape((string)count($workReports)) ?></button></dd></div><?php endif; ?>
                <?php if($showWork): ?><div><dt>Tagesberichte</dt><dd><button class="link-button" type="button" data-order-tab-link="execution:daily-reports"><?= $escape((string)($dailyReportTotal??0)) ?></button></dd></div><?php endif; ?>
                <?php if($mo!==null): ?><div><dt>Aufmaße</dt><dd><button class="link-button" type="button" data-order-tab-link="services:measurements"><?= $escape((string)count($mo['measurements'])) ?></button></dd></div><?php endif; ?>
                <?php if($showMaterial): ?><div><dt>Offene Materialanforderungen</dt><dd><button class="link-button" type="button" data-order-tab-link="execution:material"><?= $escape((string)$openMaterial) ?></button></dd></div><?php endif; ?>
                <?php if($purchaseOrders!==null&&$showMaterial): ?><div><dt>Bestellungen</dt><dd><button class="link-button" type="button" data-order-tab-link="execution:purchase-orders"><?= $escape((string)$purchaseTotal) ?></button></dd></div><?php endif; ?>
            </dl>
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
        <ul class="project-person-grid order-contact-cards" data-contacts-list>
            <?php foreach ($order['contacts'] as $contact): ?>
                <?= $contactCard(['contactId' => $contact['id'], 'name' => $contact['name'], 'canOpen' => $canOpenContacts, 'primary' => $contact['primary'],
                    'badges' => [...($contact['primary'] ? [['Hauptansprechpartner', 'status-active']] : []), ...($contact['function'] !== '' ? [[$contact['function'], 'project-role-badge']] : []),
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
            <ul class="project-person-grid order-contact-cards">
                <?php foreach ($order['objectContacts'] as $contact): ?>
                    <?= $contactCard(['contactId' => $contact['id'], 'name' => $contact['name'], 'organization' => $contact['organization'], 'canOpen' => $canOpenContacts,
                        'primary' => $contact['primary'], 'badges' => [...($contact['primary'] ? [['Hauptansprechpartner', 'status-active']] : []), [$contact['function'], 'project-role-badge']],
                        'phones' => [$contact['mobile'], $contact['phone']], 'email' => $contact['email'], 'notes' => $contact['note'] !== '' ? [$contact['note']] : []], $escape) ?>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <?php if ($canWriteOrders): // Sichtbarkeit für Monteure: Zuordnung nur über die Mitarbeiter-ID (Büro, orders.write). ?>
    <section class="card order-employees-card" data-order-employees data-order-id="<?= $escape($order['id']) ?>">
        <div class="section-heading"><div><h2><span class="section-icon" data-icon="user-check" aria-hidden="true"></span>Zugeordnete Mitarbeiter</h2><span class="muted">Steuert, welche Monteure den Auftrag sehen (ab „In Bearbeitung“).</span></div></div>
        <div class="notice" data-employees-message role="status" hidden></div>
        <ul class="order-employee-list" data-employees-list><li class="muted">Wird geladen …</li></ul>
        <form class="order-employee-add" data-employees-add hidden>
            <label class="order-employee-select"><span class="visually-hidden">Mitarbeiter hinzufügen</span><select name="employeeId" required></select></label>
            <button class="button button-light" type="submit" data-icon="plus">Zuordnen</button>
        </form>
    </section>
    <?php endif; ?>
    </div>
    <details class="card order-history-card"><summary class="section-heading"><h2><span class="section-icon" data-icon="history" aria-hidden="true"></span>Auftragsverlauf (<?= count($order['history']) + count($order['projectHistory']) + count($billingHistory) ?>)</h2></summary><div class="order-status-history">
        <?php foreach($order['projectHistory'] as $history): $oldProject=trim((string)($history['previous_project_number']??'').' · '.(string)($history['previous_project_name']??''),' ·')?:'Kein Objekt';$newProject=trim((string)($history['new_project_number']??'').' · '.(string)($history['new_project_name']??''),' ·')?:'Kein Objekt'; ?><div class="order-status-entry"><span class="status-badge">Objekt</span><span><?= $escape($oldProject.' → '.$newProject) ?> · <?= $escape((string)$history['changed_by_name']) ?></span><time datetime="<?= $escape($history['changed_at']) ?>"><?= $escape((new DateTimeImmutable($history['changed_at']))->format('d.m.Y H:i')) ?></time></div><?php endforeach; ?>
        <?php foreach($billingHistory as $entry): $kindLabel=\App\Application\OrderWorkRules::CLOSURE_KINDS[$entry['closure_kind']]??''; ?><div class="order-status-entry"><span class="status-badge <?= $entry['action']==='reopen'?'status-billing-open':'status-billing-closed' ?>"><?= $escape($entry['action']==='reopen'?'Abrechnung wieder geöffnet':($entry['action']==='migrate'?'Übernahme Altbestand':'Kaufmännisch abgeschlossen')) ?></span><span><?= $escape($kindLabel) ?><?= ($entry['changed_by_name']??null)!==null?' · '.$escape((string)$entry['changed_by_name']):'' ?><?php if(($entry['reason']??'')!==''): ?><br><small class="muted">Begründung: <?= $escape((string)$entry['reason']) ?></small><?php endif; ?><?php $items=json_decode((string)($entry['open_items_json']??'[]'),true); if(is_array($items)&&$items!==[]): ?><br><small class="muted">Bestätigt trotz offener Vorgänge: <?= $escape(implode(', ',array_map(static fn(array $i):string=>$i['count'].' × '.$i['label'],$items))) ?></small><?php endif; ?><?php if((int)($entry['changed_at_estimated']??0)===1): ?><br><small class="muted">Zeitpunkt ersatzweise aus der letzten Auftragsänderung übernommen (kein Statusverlauf vorhanden).</small><?php endif; ?></span><time datetime="<?= $escape($entry['changed_at']) ?>"><?= $escape((new DateTimeImmutable($entry['changed_at']))->format('d.m.Y H:i')) ?><?= (int)($entry['changed_at_estimated']??0)===1?' (ca.)':'' ?></time></div><?php endforeach; ?>
        <?php foreach($order['history'] as $history): ?><div class="order-status-entry"><span class="status-badge status-<?= $escape($history['new_status']) ?>"><?= $escape($labels[$history['new_status']]??$history['new_status']) ?></span><span><?= $history['previous_status']===null?'Auftrag angelegt':$escape(($labels[$history['previous_status']]??$history['previous_status']).' → '.($labels[$history['new_status']]??$history['new_status'])) ?><?= ($history['change_kind']??'')==='revert'?' <strong>(Rücknahme)</strong>':'' ?><?= ($history['changed_by_name']??null)!==null?' · '.$escape((string)$history['changed_by_name']):'' ?><?php if(($history['reason']??'')!==''): ?><br><small class="muted">Begründung: <?= $escape((string)$history['reason']) ?></small><?php endif; ?><?php $confirmed=json_decode((string)($history['open_items_json']??'[]'),true); if(is_array($confirmed)&&$confirmed!==[]): ?><br><small class="muted">Bestätigt trotz offener Vorgänge: <?= $escape(implode(', ',array_map(static fn(array $i):string=>$i['count'].' × '.$i['label'],$confirmed))) ?></small><?php endif; ?></span><time datetime="<?= $escape($history['changed_at']) ?>"><?= $escape((new DateTimeImmutable($history['changed_at']))->format('d.m.Y H:i')) ?></time></div><?php endforeach; ?>
    </div></details>
    </div>

    <div class="tab-panel order-panel" id="order-panel-services" role="tabpanel" data-order-panel="services" hidden>
    <?php if($progress!==null): ?>
    <?php
    // Leistungsverzeichnis des Auftrags: abgeleitet aus Auftragsgrundlage und angenommenen Nachträgen
    // (keine zweite bearbeitbare Kopie), Werte aus der zentralen Leistungsstandsberechnung.
    $lvColumns=$commercial?11:7;
    $renderLv=static function(array $nodes,array $parents)use(&$renderLv,$escape,$number,$money,$percent,$bar,$commercial,$lvColumns):string{
        $html='';
        foreach($nodes as $node){
            if($node['kind']==='title'){
                $id='t'.substr(hash('sha1',implode('/',$parents).'/'.$node['number'].$node['name']),0,10);
                $html.='<tr class="order-lv-title depth-'.min(count($parents),4).'" data-lv-title="'.$escape($id).'" data-lv-parents="'.$escape(implode(' ',$parents)).'"><th colspan="'.($commercial?7:$lvColumns).'" scope="rowgroup"><button class="order-lv-toggle" type="button" aria-expanded="true" data-lv-toggle="'.$escape($id).'"><span class="order-lv-caret" aria-hidden="true"></span>'.$escape(trim($node['number'].' '.$node['name'])).'</button></th>'
                    .($commercial?'<td class="m-num">'.$escape($money($node['agreedValue'])).'</td><td class="m-num">'.$escape($money($node['measuredValue'])).'</td><td></td><td></td>':'').'</tr>';
                $html.=$renderLv($node['children'],[...$parents,$id]);
                continue;
            }
            $status=$node['status'];
            $flags=[$status];
            if(!$node['optional']&&(float)$node['openQuantity']>0)$flags[]='open';
            if(($node['sourceType']??'')==='addendum')$flags[]='addendum';
            if($node['optional'])$flags[]='optional';
            $detailId='lv-'.substr(hash('sha1',$node['key']),0,12);
            $type=$node['optional']?' <span class="status-badge measurement-type-badge">'.($node['effectiveType']==='bedarf'?'Bedarf':'Alternative').'</span>':'';
            $overrun=(float)$node['overrunQuantity']>0&&!$node['optional']?'<span class="measurement-overrun">+'.$escape($number($node['overrunQuantity'])).' '.$escape($node['unit']).'</span>':'<span class="muted">–</span>';
            $progressCell=$node['quantityProgress']!==null&&!$node['optional']?'<span class="order-lv-meter"><span class="offer-analysis-bar"><i class="'.($status==='overrun'?'overrun':'done').' '.$bar(min((float)$node['quantityProgress'],100.0),100).'"></i></span><small>'.$escape($percent($node['quantityProgress'])).'</small></span>':'<span class="muted">–</span>';
            $html.='<tr class="order-lv-row status-lv-'.$escape($status).'" data-lv-row data-lv-flags="'.$escape(implode(' ',$flags)).'" data-lv-parents="'.$escape(implode(' ',$parents)).'" data-lv-text="'.$escape(mb_strtolower($node['number'].' '.$node['shortText'])).'">'
                .'<td class="m-number"><button class="order-lv-detail-toggle" type="button" aria-expanded="false" aria-controls="'.$escape($detailId).'" title="Beiträge je Aufmaß anzeigen">'.$escape($node['number']).'</button></td>'
                .'<td class="m-text"><span class="m-short" title="'.$escape($node['shortText']).'">'.$escape($node['shortText']).'</span>'.$type.(($node['sourceType']??'')==='addendum'?' <span class="status-badge order-lv-addendum">Nachtrag</span>':'').'</td>'
                .'<td class="m-num">'.$escape($number($node['agreedQuantity'])).' '.$escape($node['unit']).'</td>'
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
                .($contributions!==''?'<ul class="order-lv-contributions">'.$contributions.'</ul>':'<span class="muted">Noch in keinem abgeschlossenen Aufmaß enthalten.</span>').'</td></tr>';
        }
        return $html;
    };
    $c=$totals['counts'];
    ?>
    <details class="card order-section" id="order-section-lv" open>
        <summary class="section-heading"><h2><span class="section-icon" data-icon="list-checks" aria-hidden="true"></span>Leistungsverzeichnis</h2><span class="muted"><?= $escape($countLabel((int)$c['positions'],'Position','Positionen')) ?> · <?= $escape((string)$c['started']) ?> begonnen · <?= $escape((string)($c['complete']+$c['overrun'])) ?> vollständig<?= $commercial&&$totals['determinable']?' · Fortschritt '.$escape($percent($totals['valueProgress'])):'' ?></span></summary>
        <div class="order-lv" data-order-lv>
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
                </select></label>
                <button class="button button-light button-small" type="button" data-lv-collapse-all data-icon="chevrons-up">Titel einklappen</button>
                <button class="button button-light button-small" type="button" data-lv-expand-all data-icon="chevrons-down">Alle ausklappen</button>
            </div>
            <?php foreach($progress['sources'] as $source): ?>
            <section class="order-lv-source">
                <h3><?= $escape($source['label']) ?><?php if($source['addendum']): ?> <span class="status-badge order-lv-addendum">Nachtrag</span><?php endif; ?></h3>
                <div class="measurement-table-wrap"><table class="measurement-table order-lv-table">
                    <thead><tr><th>Pos.</th><th>Leistung</th><th class="m-num">Vereinbart</th><th class="m-num">Ausgeführt</th><th class="m-num">Rest</th><th class="m-num">Mehrmenge</th><?php if($commercial): ?><th class="m-num">EP</th><th class="m-num">Vertrag</th><th class="m-num">Aufgemessen</th><?php endif; ?><th class="m-num" colspan="<?= $commercial?2:1 ?>">Fortschritt</th></tr></thead>
                    <tbody><?= $renderLv($source['nodes'],[]) ?></tbody>
                    <?php if($commercial): ?><tfoot>
                        <?php if((float)$source['adjustmentValue']!==0.0): ?><tr><th colspan="7" scope="row">Nachlass/Aufschlag anteilig<?= $source['adjustmentLabel']!==''?' ('.$escape($source['adjustmentLabel']).')':'' ?></th><td class="m-num"><?= $escape($money($source['adjustmentValue'])) ?></td><td colspan="3"></td></tr><?php endif; ?>
                        <tr><th colspan="7" scope="row">Summe <?= $escape($source['label']) ?></th><td class="m-num"><strong><?= $escape($money($source['contractValue'])) ?></strong></td><td class="m-num"><strong><?= $escape($money($source['measuredValue'])) ?></strong></td><td colspan="2" class="m-num muted">offen <?= $escape($money($source['openValue'])) ?><?= (float)$source['overrunValue']>0?' · Mehr '.$escape($money($source['overrunValue'])):'' ?></td></tr>
                    </tfoot><?php endif; ?>
                </table></div>
            </section>
            <?php endforeach; ?>
            <p class="empty-state" data-lv-empty hidden>Keine Positionen entsprechen dem Filter.</p>
            <p class="muted order-lv-note">Ausgeführt = Summe abgeschlossener Aufmaße einschließlich Korrekturen. Rest und Mehrmenge je Position; Mehrmengen gleichen offene Mengen anderer Positionen nicht aus. Positionsnummer anklicken, um die Beiträge der einzelnen Aufmaße zu sehen.</p>
        </div>
    </details>
    <?php elseif($order['orderType']!=='offer'): ?>
    <p class="notice">Direkter Regieauftrag ohne vereinbartes Leistungsverzeichnis. Leistungen werden über Rapporte nachgewiesen (Bereich „Ausführung“); Aufmaße sind erst mit angenommenen Nachträgen möglich.</p>
    <?php endif; ?>

    <?php if($mo!==null&&($mo['measurable']||$mo['measurements']!==[])): $completedMeasurements=array_values(array_filter($mo['measurements'],static fn(array $m):bool=>$m['status']==='completed')); ?>
    <details class="card order-section order-measurements" id="order-section-measurements" open>
        <summary class="section-heading"><h2><span class="section-icon" data-icon="ruler" aria-hidden="true"></span>Aufmaße (<?= count($mo['measurements']) ?>)</h2><span class="muted"><?= $escape($countLabel(count($completedMeasurements),'abgeschlossen','abgeschlossen')) ?><?= $draftMeasurements>0?' · '.$escape($countLabel($draftMeasurements,'Entwurf','Entwürfe')):'' ?><?= $commercial&&$mo['completedNetTotal']!==null?' · '.$escape($money($mo['completedNetTotal'])).' netto':'' ?></span></summary>
        <div class="order-section-actions">
            <?php if($mo['measurable']&&$acceptsNewWork&&\App\Http\Session::can('measurements.write')): ?><button class="button" type="button" data-create-measurement="<?= $escape($order['id']) ?>" data-icon="plus">Aufmaß anlegen</button><?php endif; ?>
        </div>
        <div class="notice" data-measurement-message role="status" hidden></div>
        <?php if($mo['measurements']===[]): ?><p class="empty-state">Noch keine Aufmaße vorhanden.</p><?php else: ?>
        <div class="offer-detail-list"><?php foreach($mo['measurements'] as $measurement): ?>
            <div class="offer-detail-row order-list-row">
                <a class="offer-detail-main" href="/measurements/<?= $escape(rawurlencode((string)$measurement['id'])) ?>"><strong><?= $escape($measurement['measurementNumber']?:'Entwurf ohne Nummer') ?> · <?= $escape($measurement['title']) ?></strong><small><?= $measurement['correctedNumber']?'Korrektur zu '.$escape((string)$measurement['correctedNumber']).' · ':'' ?><?= $escape($countLabel((int)$measurement['itemCount'],'Position','Positionen')) ?><?= $measurement['serviceFrom']??null?' · Leistung '.$escape((new DateTimeImmutable($measurement['serviceFrom']))->format('d.m.Y')).(($measurement['serviceTo']??null)&&$measurement['serviceTo']!==$measurement['serviceFrom']?' – '.$escape((new DateTimeImmutable($measurement['serviceTo']))->format('d.m.Y')):''):'' ?></small></a>
                <span class="status-badge status-measurement-<?= $escape($measurement['status']) ?>"><?= $escape($measurementLabels[$measurement['status']]??$measurement['status']) ?></span>
                <strong class="order-list-amount"><?= $commercial&&$measurement['netTotal']!==null?$escape($money($measurement['netTotal'])):'' ?></strong>
                <time datetime="<?= $escape($measurement['measurementDate']) ?>"><?= $escape((new DateTimeImmutable($measurement['measurementDate']))->format('d.m.Y')) ?></time>
                <a class="table-action" data-icon="eye" href="/measurements/<?= $escape(rawurlencode((string)$measurement['id'])) ?>">Öffnen</a>
            </div>
        <?php endforeach; ?></div>
        <?php endif; ?>
        <?php if($completedMeasurements!==[]): ?>
        <form class="order-summary-pdf" data-measurement-summary="<?= $escape($order['id']) ?>">
            <strong>Gesamtaufmaß</strong>
            <label>Stand<select name="until"><option value="">Alle abgeschlossenen Aufmaße</option><?php foreach($completedMeasurements as $measurement): ?><option value="<?= $escape($measurement['id']) ?>">bis einschließlich <?= $escape((string)$measurement['measurementNumber']) ?></option><?php endforeach; ?></select></label>
            <label>Stichtag (optional)<input type="date" name="date"></label>
            <label class="check-inline"><input type="checkbox" name="signatures" value="1"> Unterschriftsfelder</label>
            <button class="button button-light button-small" type="button" data-summary-pdf="proof" data-icon="file-down">Nachweis ohne Preise</button>
            <?php if($commercial): ?><button class="button button-light button-small" type="button" data-summary-pdf="priced" data-icon="file-down">Bewertet</button><?php endif; ?>
        </form>
        <?php endif; ?>
    </details>
    <?php endif; ?>

    <details class="card order-section order-change-orders" id="order-section-addenda"<?= $order['changeOrders']!==[]?' open':'' ?>>
        <summary class="section-heading"><h2><span class="section-icon" data-icon="file-plus" aria-hidden="true"></span>Nachträge (<?= count($order['changeOrders']) ?>)</h2><span class="muted">Zusätzliche Leistungen werden erst nach Annahme Bestandteil des Auftrags.</span></summary>
        <?php if($canWriteOrders&&$acceptsChanges): ?><div class="order-section-actions"><button class="button" type="button" data-create-change-order data-icon="plus">Nachtrag anlegen</button></div><?php endif; ?>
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
    <?php if(($workReports??null)!==null): ?>
    <details class="card order-section order-work-reports" id="order-section-work-reports"<?= $workReports!==[]?' open':'' ?>>
        <summary class="section-heading"><h2><span class="section-icon" data-icon="clipboard-check" aria-hidden="true"></span>Rapporte (<?= count($workReports) ?>)</h2><span class="muted">Leistungsnachweise für Regiearbeiten<?= $submittedReports>0?' · '.$escape((string)$submittedReports).' zur Bewertung':'' ?></span></summary>
        <?php if($workTracking&&$acceptsNewWork&&\App\Http\Session::can('workreports.write')): ?><div class="order-section-actions"><button class="button" type="button" data-create-work-report="<?= $escape($order['id']) ?>" data-icon="plus">Rapport anlegen</button></div><?php endif; ?>
        <div class="notice" data-work-report-message role="status" hidden></div>
        <?php if($workReports===[]): ?><p class="empty-state">Noch keine Rapporte vorhanden.</p><?php else: ?>
        <div class="offer-detail-list"><?php foreach($workReports as $workReport): ?>
            <div class="offer-detail-row order-list-row">
                <a class="offer-detail-main" href="/work-reports/<?= $escape(rawurlencode((string)$workReport['id'])) ?>"><strong><?= $escape($workReport['reportNumber']?:'Entwurf ohne Nummer') ?></strong><small><?= $escape($workReport['creatorName']) ?> · <?= $escape($hours((string)$workReport['totalHours'])) ?><?= $workReport['confirmationStatus']==='confirmed'?' · vom Kunden bestätigt':'' ?><?= $workReport['correctedNumber']?' · Korrektur zu '.$escape((string)$workReport['correctedNumber']):'' ?></small></a>
                <span class="status-badge status-work-<?= $escape($workReport['status']) ?>"><?= $escape($workReportLabels[$workReport['status']]??$workReport['status']) ?></span>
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
        <summary class="section-heading"><h2><span class="section-icon" data-icon="calendar-days" aria-hidden="true"></span>Tagesberichte (<?= $escape((string)($dailyReportTotal??count($dailyReports??[]))) ?>)</h2><span class="muted"><?= $escape($hours($orderHours['bySource']['daily_report']??'0')) ?> aus Tagesberichten</span></summary>
        <?php if($workTracking&&$canWriteReports&&$acceptsNewWork): ?><div class="order-section-actions"><a class="button" data-icon="plus" href="/daily-reports?create_for=<?= $escape(rawurlencode((string)$order['id'])) ?>">Bericht anlegen</a></div><?php endif; ?>
        <?php if(($dailyReports??[])===[]): ?><p class="empty-state">Noch keine Tagesberichte vorhanden.</p><?php else: ?><div class="offer-detail-list"><?php foreach($dailyReports as $report): ?><div class="offer-detail-row order-list-row"><a class="offer-detail-main" href="/daily-reports/<?= $escape(rawurlencode((string)$report['id'])) ?>"><strong><?= $escape($report['title']?:'Tagesbericht vom '.(new DateTimeImmutable($report['report_date']))->format('d.m.Y')) ?></strong><small><?= $escape($report['employee_names']?:'Keine Arbeitszeiten') ?></small></a><span></span><span class="order-list-amount"><?= $escape($hours((string)$report['total_hours'])) ?></span><time datetime="<?= $escape($report['report_date']) ?>"><?= $escape((new DateTimeImmutable($report['report_date']))->format('d.m.Y')) ?></time><a class="table-action" data-icon="eye" href="/daily-reports/<?= $escape(rawurlencode((string)$report['id'])) ?>">Öffnen</a></div><?php endforeach; ?></div><?php if(($dailyReportTotal??0)>count($dailyReports)): ?><p class="order-report-more"><a href="/daily-reports?order=<?= $escape(rawurlencode((string)$order['id'])) ?>">Alle <?= $escape((string)$dailyReportTotal) ?> Tagesberichte anzeigen</a></p><?php endif; ?><?php endif; ?>
    </details>

    <details class="card order-section order-hours" id="order-section-hours">
        <summary class="section-heading"><h2><span class="section-icon" data-icon="clock-3" aria-hidden="true"></span>Arbeitszeiten</h2><span class="muted"><?= $escape($hours($orderHours['hours'])) ?> gesamt · <?= $escape($hours($orderHours['approvedHours'])) ?> festgeschrieben · <?= $escape($hours($orderHours['provisionalHours'])) ?> vorläufig</span></summary>
        <dl class="order-figures order-figures-inline">
            <div><dt>Aus Rapporten</dt><dd><?= $escape($hours($orderHours['bySource']['work_report']??'0')) ?></dd></div>
            <div><dt>Aus Tagesberichten</dt><dd><?= $escape($hours($orderHours['bySource']['daily_report']??'0')) ?></dd></div>
            <div><dt>Manuell erfasst</dt><dd><?= $escape($hours($orderHours['bySource']['manual']??'0')) ?></dd></div>
            <?php if(($plannedEffort??null)!==null): ?><div><dt>Kalkuliert (Grundlage)</dt><dd><?= $escape($hours($plannedEffort['hours'])) ?></dd></div><?php endif; ?>
            <?php if(isset($orderHours['costs'])): ?><div><dt>Ist-Lohnkosten</dt><dd><?= $escape($money($orderHours['costs'])) ?><?= $orderHours['costsComplete']?'':' <small class="muted">ohne Buchungen ohne Kostensatz</small>' ?></dd></div><?php endif; ?>
        </dl>
        <p class="muted">Zentrale Stundenbasis: jede Buchung genau einmal. Vorläufig = noch nicht festgeschrieben (einschließlich Entwürfen).</p>
    </details>
    <?php endif; ?>

    <?php if($showMaterial): ?>
    <details class="card order-section order-material-requests" id="order-section-material" data-order-material data-order-id="<?= $escape($order['id']) ?>" data-order-label="<?= $escape($order['orderNumber'].' · '.$order['title']) ?>"<?= $openMaterial>0?' open':'' ?>>
        <summary class="section-heading"><h2><span class="section-icon" data-icon="package" aria-hidden="true"></span>Materialanforderungen (<?= $escape((string)$openMaterial) ?> offen)</h2><span class="muted">Offener Materialbedarf zu diesem Auftrag</span></summary>
        <div class="order-section-actions"><a class="button button-light" href="/material-requests?order=<?= $escape(rawurlencode((string)$order['id'])) ?>&amp;status=all">Alle anzeigen</a><?php if($procurement&&$acceptsNewWork&&\App\Http\Session::can('reports.write')): ?><button class="button" type="button" data-add-material data-icon="plus">Material anfordern</button><?php endif; ?></div>
        <div class="notice" data-material-message role="status" hidden></div>
        <div data-material-requests></div>
        <script type="application/json" data-material-json><?= json_encode($materialRequests ?? [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
    </details>

    <?php if($purchaseOrders!==null&&($procurement||$purchaseTotal>0)): ?>
    <details class="card order-section order-purchase-orders" id="order-section-purchase-orders"<?= $purchaseItems!==[]?' open':'' ?>>
        <summary class="section-heading"><h2><span class="section-icon" data-icon="shopping-cart" aria-hidden="true"></span>Bestellungen (<?= $escape((string)$purchaseTotal) ?>)</h2><span class="muted">Bestellungen zu diesem Auftrag</span></summary>
        <div class="order-section-actions"><a class="button button-light" href="/purchase-orders?order=<?= $escape(rawurlencode((string)$order['id'])) ?>">Alle anzeigen</a></div>
        <?php if($purchaseItems===[]): ?><p class="empty-state">Noch keine Bestellungen vorhanden.</p><?php else: ?><div class="offer-detail-list"><?php foreach($purchaseItems as $purchase): ?>
            <div class="offer-detail-row order-list-row">
                <a class="offer-detail-main" href="/purchase-orders/<?= $escape(rawurlencode((string)$purchase['id'])) ?>"><strong><?= $escape($purchase['orderNumber']?:'Entwurf ohne Nummer') ?></strong><small><?= $escape($purchase['supplierName']) ?><?= ($purchase['title']??'')!==''?' · '.$escape($purchase['title']):'' ?></small></a>
                <span class="status-badge status-po-status-<?= $escape($purchase['status']) ?>"><?= $escape($purchase['statusLabel']) ?></span>
                <span class="order-list-amount"><?= $escape($purchase['placed']?$purchase['deliveryLabel']:'') ?></span>
                <time datetime="<?= $escape((string)$purchase['orderDate']) ?>"><?= $purchase['orderDate']?$escape((new DateTimeImmutable($purchase['orderDate']))->format('d.m.Y')):'' ?></time>
                <a class="table-action" data-icon="eye" href="/purchase-orders/<?= $escape(rawurlencode((string)$purchase['id'])) ?>">Öffnen</a>
            </div>
        <?php endforeach; ?></div><?php endif; ?>
    </details>
    <?php endif; ?>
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
<script src="/assets/order-billing.js?v=<?= $escape((string)filemtime(dirname(__DIR__,2).'/public/assets/order-billing.js')) ?>" defer></script><?php endif; ?>
<script src="/assets/order-detail.js?v=<?= $escape((string)filemtime(dirname(__DIR__,2).'/public/assets/order-detail.js')) ?>" defer></script>
