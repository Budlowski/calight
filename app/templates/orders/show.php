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
        <dl class="project-facts">
            <div><dt>Kunde</dt><dd><?php if (\App\Http\Session::can('contacts.read')): ?><a href="/customers/<?= $escape(rawurlencode((string)$order['customerId'])) ?>"><?= $escape($order['customerName']) ?></a><?php else: ?><?= $escape($order['customerName']) ?><?php endif; ?></dd></div>
            <div><dt>Objekt</dt><dd data-order-project><?= $escape(trim((string)($order['projectNumber']??'').' · '.(string)($order['projectName']??''),' ·')?:'Ohne Objekt') ?></dd></div>
            <div><dt>Auftragsdatum</dt><dd><?= $escape((new DateTimeImmutable($order['orderDate']))->format('d.m.Y')) ?></dd></div>
        </dl>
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
// Reiter der Auftragsdetailseite: nur Bereiche aktiver Module bzw. mit vorhandenen Daten
// (abgeschaltete Module lesend, ohne Anlegeaktionen). Inhalte aus den bestehenden Diensten.
$workTracking=$modulesActive['work_tracking']??true;
$procurement=$modulesActive['procurement']??true;
$hasExecutionData=($dailyReportTotal??0)>0||($workReports??[])!==[];
$purchaseItems=$purchaseOrders['items']??[];
$purchaseTotal=(int)($purchaseOrders['total']??0);
$showExecution=($workTracking&&(\App\Http\Session::can('reports.read')||\App\Http\Session::can('workreports.read')))||$hasExecutionData;
$showMaterial=($procurement&&(\App\Http\Session::can('reports.read')||$purchaseOrders!==null))||($materialRequests??[])!==[]||$purchaseTotal>0;
$hours=static fn(string $value):string=>rtrim(rtrim(number_format((float)$value,2,',','.'),'0'),',').' h'; // Anzeige ohne nachgestellte Nullen
$showBilling=\App\Http\Session::can('billing.read')&&\App\Http\Session::can('commercial.read');
$tabs=array_filter([
    'overview'=>'Übersicht',
    'services'=>'Leistungen',
    'execution'=>$showExecution?'Ausführung':null,
    'material'=>$showMaterial?'Material':null,
    'measurements'=>($measurementOverview??null)!==null?'Aufmaße':null,
    // Abrechnung (Phase 5.2): nur mit Abrechnungs- und Verkaufsrecht; bei deaktiviertem Modul lesend.
    'billing'=>$showBilling?'Abrechnung':null,
    'documents'=>'Dokumente',
]);
$openMaterial=count($materialRequests??[]);
?>
    <nav class="tabs order-tabs" aria-label="Auftragsbereiche" role="tablist">
        <?php foreach($tabs as $key=>$label): ?><button class="tab-button<?= $key==='overview'?' active':'' ?>" type="button" role="tab" aria-selected="<?= $key==='overview'?'true':'false' ?>" aria-controls="order-panel-<?= $escape($key) ?>" data-order-tab="<?= $escape($key) ?>"><?= $escape($label) ?></button><?php endforeach; ?>
    </nav>

    <div class="tab-panel order-panel" id="order-panel-overview" role="tabpanel" data-order-panel="overview">
    <?php if($commercial??true): ?>
    <section class="order-value-summary" aria-label="Auftragssummen">
        <div><span>Ursprüngliche Auftragssumme netto</span><strong><?= $escape($order['originalNetTotal']===null?'Keine vereinbarte Summe':$money($order['originalNetTotal'])) ?></strong></div>
        <div><span>Angenommene Nachträge netto</span><strong><?= $escape($money($order['acceptedAddendaNetTotal'])) ?></strong></div>
        <div class="total"><span>Aktuelle Gesamtauftragssumme netto</span><strong><?= $escape($order['currentContractNetTotal']===null?'Keine vereinbarte Summe':$money($order['currentContractNetTotal'])) ?></strong></div>
    </section>
    <?php endif; ?>
    <section class="order-kpis" aria-labelledby="order-kpis-title">
        <h2 class="eyebrow" id="order-kpis-title">Kennzahlen</h2>
        <dl class="order-kpi-grid">
            <?php if($showExecution): ?>
            <div><dt>Erfasste Arbeitsstunden</dt><dd><?= $escape($hours($orderHours['hours'])) ?></dd><small><?= $escape($hours($orderHours['approvedHours'])) ?> festgeschrieben · <?= $escape($hours($orderHours['provisionalHours'])) ?> vorläufig</small></div>
            <div><dt>Tagesberichte</dt><dd><button class="link-button" type="button" data-order-tab-link="execution"><?= $escape((string)($dailyReportTotal??0)) ?></button></dd></div>
            <?php if(($workReports??null)!==null): ?><div><dt>Rapporte</dt><dd><button class="link-button" type="button" data-order-tab-link="execution"><?= $escape((string)count($workReports)) ?></button></dd></div><?php endif; ?>
            <?php endif; ?>
            <?php if(($measurementOverview??null)!==null): ?><div><dt>Aufmaße</dt><dd><button class="link-button" type="button" data-order-tab-link="measurements"><?= $escape((string)count($measurementOverview['measurements'])) ?></button></dd></div><?php endif; ?>
            <?php if($showMaterial): ?>
            <div><dt>Offene Materialanforderungen</dt><dd><button class="link-button" type="button" data-order-tab-link="material"><?= $escape((string)$openMaterial) ?></button></dd></div>
            <?php if($purchaseOrders!==null): ?><div><dt>Bestellungen</dt><dd><button class="link-button" type="button" data-order-tab-link="material"><?= $escape((string)$purchaseTotal) ?></button></dd></div><?php endif; ?>
            <?php if($purchaseCosts!==null): $unknownCosts=count(array_filter($purchaseCosts['items'],static fn(array $item):bool=>$item['amount']===null)); ?><div><dt>Bekannte Bestell-Ist-Kosten</dt><dd><?= $escape($money($purchaseCosts['total'])) ?></dd><?php if($unknownCosts>0): ?><small><?= $escape((string)$unknownCosts) ?> Bestellung<?= $unknownCosts===1?'':'en' ?> ohne bekannte Ist-Kosten (nicht als 0 gewertet)</small><?php endif; ?></div><?php endif; ?>
            <?php endif; ?>
        </dl>
    </section>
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
    <?php if($order['orderType']==='offer'): ?>
    <section class="card order-basis-card">
        <div class="section-heading"><div><h2><span class="section-icon" data-icon="file-text" aria-hidden="true"></span>Auftragsgrundlage</h2><span class="muted">Der bei Auftragserstellung archivierte Angebotsstand bleibt unverändert.</span></div></div>
        <p>Angebot <?= $escape($order['sourceOfferNumber']) ?><?= $order['sourceRevision']>0?' · Revision '.$escape((string)$order['sourceRevision']):'' ?></p>
        <a class="button button-light" data-icon="eye" href="/offers/<?= $escape(rawurlencode($order['sourceOfferId'])) ?>">Angebotsstand anzeigen</a>
        <p class="muted order-basis-note"><?= $escape((string)count($order['basis']['nodes']??[])) ?> Hauptelemente wurden als Auftragsgrundlage archiviert.</p>
    </section>
    <?php else: ?><section class="notice">Direkter Regieauftrag ohne ursprüngliche Auftragssumme. Spätere Rapporte und Ist-Erfassungen erzeugen hier keinen fiktiven Vertragsumsatz.</section><?php endif; ?>

    <section class="card order-change-orders">
        <div class="section-heading"><div><h2><span class="section-icon" data-icon="file-plus" aria-hidden="true"></span>Nachträge</h2><span class="muted">Zusätzliche Leistungen werden erst nach Annahme Bestandteil des Auftrags.</span></div><?php if($canWriteOrders&&$acceptsChanges): ?><button class="button" type="button" data-create-change-order data-icon="plus">Nachtrag anlegen</button><?php endif; ?></div>
        <?php if($order['changeOrders']===[]): ?><p class="empty-state">Noch keine Nachträge vorhanden.</p><?php else: ?><div class="offer-detail-list"><?php foreach($order['changeOrders'] as $changeOrder): ?><div class="offer-detail-row order-change-order-row"><a class="offer-detail-main" href="/offers/<?= $escape(rawurlencode((string)$changeOrder['id'])) ?>"><strong><?= $escape($changeOrder['title']) ?></strong><small><?= $escape($changeOrder['offerNumber']?:'Nachtragsentwurf ohne Nummer') ?><?= $changeOrder['revision']>0?' · Revision '.$escape((string)$changeOrder['revision']):'' ?></small></a><span class="status-badge status-<?= $escape($changeOrder['status']) ?>"><?= $escape($offerLabels[$changeOrder['status']]??$changeOrder['status']) ?></span><strong class="order-change-order-total"><?= $escape($money($changeOrder['netTotal'])) ?></strong><span class="order-change-order-scope"><?php if($changeOrder['accepted']): ?>Im Auftragsumfang<?= $changeOrder['acceptedRevision']>0?' · Revision '.$escape((string)$changeOrder['acceptedRevision']):'' ?><?php elseif($changeOrder['status']==='submitted'): ?>Annahme ausstehend<?php elseif($changeOrder['status']==='rejected'): ?>Nicht übernommen<?php else: ?>Noch nicht abgegeben<?php endif; ?></span><a class="table-action" data-icon="eye" href="/offers/<?= $escape(rawurlencode((string)$changeOrder['id'])) ?>">Ansehen</a></div><?php endforeach; ?></div><?php endif; ?>
    </section>
    </div>
<?php if($showExecution): ?>
    <div class="tab-panel order-panel" id="order-panel-execution" role="tabpanel" data-order-panel="execution" hidden>
    <section class="card order-hours">
        <div class="section-heading"><div><h2><span class="section-icon" data-icon="clock-3" aria-hidden="true"></span>Arbeitsstunden</h2><span class="muted">Zentrale Stundenbasis: jede Buchung genau einmal. Vorläufig = noch nicht festgeschrieben (einschließlich Entwürfen).</span></div></div>
        <dl class="order-kpi-grid">
            <div><dt>Gesamt</dt><dd><?= $escape($hours($orderHours['hours'])) ?></dd><small><?= $escape($hours($orderHours['approvedHours'])) ?> festgeschrieben · <?= $escape($hours($orderHours['provisionalHours'])) ?> vorläufig</small></div>
            <div><dt>davon aus Rapporten</dt><dd><?= $escape($hours($orderHours['bySource']['work_report']??'0')) ?></dd></div>
            <div><dt>davon aus Tagesberichten</dt><dd><?= $escape($hours($orderHours['bySource']['daily_report']??'0')) ?></dd></div>
            <div><dt>davon manuell erfasst</dt><dd><?= $escape($hours($orderHours['bySource']['manual']??'0')) ?></dd></div>
            <?php if(isset($orderHours['costs'])): ?><div><dt>Ist-Lohnkosten</dt><dd><?= $escape($money($orderHours['costs'])) ?></dd><?php if(!$orderHours['costsComplete']): ?><small>Buchungen ohne Kostensatz nicht enthalten</small><?php endif; ?></div><?php endif; ?>
        </dl>
    </section>
    <section class="card order-daily-reports">
        <div class="section-heading"><div><h2><span class="section-icon" data-icon="calendar-days" aria-hidden="true"></span>Tagesberichte</h2><span class="muted"><?= $escape((string)($dailyReportTotal??count($dailyReports??[]))) ?> Berichte · <?= $escape($hours($orderHours['bySource']['daily_report']??'0')) ?> Tagesberichtstunden</span></div><?php if($workTracking&&$canWriteReports&&$acceptsNewWork): ?><a class="button" data-icon="plus" href="/daily-reports?create_for=<?= $escape(rawurlencode((string)$order['id'])) ?>">Bericht anlegen</a><?php endif; ?></div>
        <?php if(($dailyReports??[])===[]): ?><p class="empty-state">Noch keine Tagesberichte vorhanden.</p><?php else: ?><div class="offer-detail-list"><?php foreach($dailyReports as $report): ?><div class="offer-detail-row order-report-row"><a class="offer-detail-main" href="/daily-reports/<?= $escape(rawurlencode((string)$report['id'])) ?>"><strong><?= $escape($report['title']?:'Tagesbericht vom '.(new DateTimeImmutable($report['report_date']))->format('d.m.Y')) ?></strong><small><?= $escape($report['employee_names']?:'Keine Arbeitszeiten') ?></small></a><span><?= $escape(number_format((float)$report['total_hours'],3,',','.')) ?> h</span><time datetime="<?= $escape($report['report_date']) ?>"><?= $escape((new DateTimeImmutable($report['report_date']))->format('d.m.Y')) ?></time><a class="table-action" data-icon="eye" href="/daily-reports/<?= $escape(rawurlencode((string)$report['id'])) ?>">Ansehen</a></div><?php endforeach; ?></div><?php if(($dailyReportTotal??0)>count($dailyReports)): ?><p class="order-report-more"><a href="/daily-reports?order=<?= $escape(rawurlencode((string)$order['id'])) ?>">Alle <?= $escape((string)$dailyReportTotal) ?> Tagesberichte anzeigen</a></p><?php endif; ?><?php endif; ?>
    </section>

    <?php if (($workReports ?? null) !== null): $workReportLabels = ['draft' => 'Entwurf', 'submitted' => 'Eingereicht', 'processed' => 'Bewertet']; ?>
    <section class="card order-work-reports">
        <div class="section-heading">
            <div><h2><span class="section-icon" data-icon="clipboard-check" aria-hidden="true"></span>Rapporte</h2><span class="muted">Leistungsnachweise für Regiearbeiten · <?= $escape($countLabel(count($workReports), 'Rapport', 'Rapporte')) ?></span></div>
            <?php if ($workTracking && $acceptsNewWork && \App\Http\Session::can('workreports.write')): ?><button class="button" type="button" data-create-work-report="<?= $escape($order['id']) ?>" data-icon="plus">Rapport anlegen</button><?php endif; ?>
        </div>
        <div class="notice" data-work-report-message role="status" hidden></div>
        <?php if ($workReports === []): ?><p class="empty-state">Noch keine Rapporte vorhanden.</p><?php else: ?>
        <div class="offer-detail-list"><?php foreach ($workReports as $workReport): ?>
            <div class="offer-detail-row order-measurement-row">
                <a class="offer-detail-main" href="/work-reports/<?= $escape(rawurlencode((string) $workReport['id'])) ?>"><strong><?= $escape($workReport['reportNumber'] ?: 'Entwurf ohne Nummer') ?></strong><small><?= $escape($workReport['creatorName']) ?> · <?= $escape(number_format((float) $workReport['totalHours'], 2, ',', '.')) ?> h<?= $workReport['confirmationStatus'] === 'confirmed' ? ' · vom Kunden bestätigt' : '' ?><?= $workReport['correctedNumber'] ? ' · Korrektur zu ' . $escape((string) $workReport['correctedNumber']) : '' ?></small></a>
                <span class="status-badge status-work-<?= $escape($workReport['status']) ?>"><?= $escape($workReportLabels[$workReport['status']] ?? $workReport['status']) ?></span>
                <strong class="order-change-order-total"><?= array_key_exists('netTotal', $workReport) && $workReport['netTotal'] !== null ? $escape($money($workReport['netTotal'])) : '' ?></strong>
                <time datetime="<?= $escape($workReport['workDate']) ?>"><?= $escape((new DateTimeImmutable($workReport['workDate']))->format('d.m.Y')) ?></time>
                <a class="table-action" data-icon="eye" href="/work-reports/<?= $escape(rawurlencode((string) $workReport['id'])) ?>">Öffnen</a>
            </div>
        <?php endforeach; ?></div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    </div>
<?php endif; ?>
<?php if($showMaterial): ?>
    <div class="tab-panel order-panel" id="order-panel-material" role="tabpanel" data-order-panel="material" hidden>
    <section class="card order-material-requests" data-order-material data-order-id="<?= $escape($order['id']) ?>" data-order-label="<?= $escape($order['orderNumber'].' · '.$order['title']) ?>">
        <div class="section-heading"><div><h2><span class="section-icon" data-icon="package" aria-hidden="true"></span>Materialanforderungen</h2><span class="muted">Offener Materialbedarf zu diesem Auftrag</span></div><div class="order-detail-actions"><a class="button button-light" href="/material-requests?order=<?= $escape(rawurlencode((string)$order['id'])) ?>&amp;status=all">Alle anzeigen</a><?php if($procurement&&$acceptsNewWork&&\App\Http\Session::can('reports.write')): ?><button class="button" type="button" data-add-material data-icon="plus">Material anfordern</button><?php endif; ?></div></div>
        <div class="notice" data-material-message role="status" hidden></div>
        <div data-material-requests></div>
        <script type="application/json" data-material-json><?= json_encode($materialRequests ?? [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
    </section>

    <?php if($purchaseOrders!==null&&($procurement||$purchaseTotal>0)): ?>
    <section class="card order-purchase-orders">
        <div class="section-heading"><div><h2><span class="section-icon" data-icon="shopping-cart" aria-hidden="true"></span>Bestellungen</h2><span class="muted"><?= $escape((string)$purchaseTotal) ?> Bestellungen zu diesem Auftrag</span></div><a class="button button-light" href="/purchase-orders?order=<?= $escape(rawurlencode((string)$order['id'])) ?>">Alle anzeigen</a></div>
        <?php if($purchaseItems===[]): ?><p class="empty-state">Noch keine Bestellungen vorhanden.</p><?php else: ?><div class="offer-detail-list"><?php foreach($purchaseItems as $purchase): ?>
            <div class="offer-detail-row order-measurement-row">
                <a class="offer-detail-main" href="/purchase-orders/<?= $escape(rawurlencode((string)$purchase['id'])) ?>"><strong><?= $escape($purchase['orderNumber']?:'Entwurf ohne Nummer') ?></strong><small><?= $escape($purchase['supplierName']) ?><?= ($purchase['title']??'')!==''?' · '.$escape($purchase['title']):'' ?></small></a>
                <span class="status-badge status-po-status-<?= $escape($purchase['status']) ?>"><?= $escape($purchase['statusLabel']) ?></span>
                <span><?= $escape($purchase['placed']?$purchase['deliveryLabel']:'') ?></span>
                <time datetime="<?= $escape((string)$purchase['orderDate']) ?>"><?= $purchase['orderDate']?$escape((new DateTimeImmutable($purchase['orderDate']))->format('d.m.Y')):'' ?></time>
                <a class="table-action" data-icon="eye" href="/purchase-orders/<?= $escape(rawurlencode((string)$purchase['id'])) ?>">Öffnen</a>
            </div>
        <?php endforeach; ?></div><?php endif; ?>
    </section>
    <?php endif; ?>
    </div>
<?php endif; ?>
<?php if(($measurementOverview??null)!==null): ?>
    <div class="tab-panel order-panel" id="order-panel-measurements" role="tabpanel" data-order-panel="measurements" hidden>
    <?php if (($measurementOverview ?? null) !== null): $mo = $measurementOverview; $measurementLabels = ['draft' => 'Entwurf', 'completed' => 'Abgeschlossen']; ?>
    <section class="card order-measurements">
        <div class="section-heading">
            <div><h2><span class="section-icon" data-icon="ruler" aria-hidden="true"></span>Aufmaße</h2><span class="muted"><?php if ($mo['measurable']): ?><?= $escape((string) $mo['progress']['started']) ?> von <?= $escape($countLabel((int) $mo['progress']['positions'], 'Position', 'Positionen')) ?> begonnen · <?= $escape((string) $mo['progress']['complete']) ?> vollständig<?= $mo['progress']['overrun'] > 0 ? ' · ' . $escape((string) $mo['progress']['overrun']) . ' über der vereinbarten Menge' : '' ?><?= ($commercial??true) ? ' · ' . $escape($money($mo['completedNetTotal'])) . ' netto abgeschlossen' : '' ?><?php else: ?>Keine verbindlichen Leistungspositionen (direkter Regieauftrag ohne angenommenen Nachtrag)<?php endif; ?></span></div>
            <?php if ($mo['measurable'] && $acceptsNewWork && \App\Http\Session::can('measurements.write')): ?><button class="button" type="button" data-create-measurement="<?= $escape($order['id']) ?>" data-icon="plus">Aufmaß anlegen</button><?php endif; ?>
        </div>
        <div class="notice" data-measurement-message role="status" hidden></div>
        <?php if ($mo['measurements'] === []): ?><p class="empty-state">Noch keine Aufmaße vorhanden.</p><?php else: ?>
        <div class="offer-detail-list"><?php foreach ($mo['measurements'] as $measurement): ?>
            <div class="offer-detail-row order-measurement-row">
                <a class="offer-detail-main" href="/measurements/<?= $escape(rawurlencode((string) $measurement['id'])) ?>"><strong><?= $escape($measurement['title']) ?></strong><small><?= $escape($measurement['measurementNumber'] ?: 'Entwurf ohne Nummer') ?><?= $measurement['correctedNumber'] ? ' · Korrektur zu ' . $escape((string) $measurement['correctedNumber']) : '' ?> · <?= $escape((string) $measurement['itemCount']) ?> Positionen</small></a>
                <span class="status-badge status-measurement-<?= $escape($measurement['status']) ?>"><?= $escape($measurementLabels[$measurement['status']] ?? $measurement['status']) ?></span>
                <strong class="order-change-order-total"><?= $escape($measurement['netTotal'] !== null ? $money($measurement['netTotal']) : '–') ?></strong>
                <time datetime="<?= $escape($measurement['measurementDate']) ?>"><?= $escape((new DateTimeImmutable($measurement['measurementDate']))->format('d.m.Y')) ?></time>
                <a class="table-action" data-icon="eye" href="/measurements/<?= $escape(rawurlencode((string) $measurement['id'])) ?>">Öffnen</a>
            </div>
        <?php endforeach; ?></div>
        <?php endif; ?>
    </section>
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
