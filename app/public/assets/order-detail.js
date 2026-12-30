(()=>{
  'use strict';
  const root=document.querySelector('#order-detail');
  if(!root)return;
  const editForm=root.querySelector('[data-order-edit]'),editButton=root.querySelector('[data-edit-order]'),description=root.querySelector('[data-order-description]'),editError=root.querySelector('[data-order-edit-error]');
  let editDirty=false;
  // Reiter: Auswahl steht im URL-Hash (#execution), damit Direktlinks und Zurück funktionieren.
  const tabs=[...root.querySelectorAll('[data-order-tab]')];
  const showTab=(key,focus=false)=>{
    const tab=tabs.find(item=>item.dataset.orderTab===key)||tabs[0];if(!tab)return;
    tabs.forEach(item=>{const active=item===tab;item.classList.toggle('active',active);item.setAttribute('aria-selected',active?'true':'false');});
    root.querySelectorAll('[data-order-panel]').forEach(panel=>{panel.hidden=panel.dataset.orderPanel!==tab.dataset.orderTab;});
    if(focus)tab.focus();
  };
  tabs.forEach(tab=>tab.addEventListener('click',()=>{history.replaceState(null,'',tab.dataset.orderTab==='overview'?location.pathname+location.search:`#${tab.dataset.orderTab}`);showTab(tab.dataset.orderTab);}));
  // Phase 5.4.1: Ziele „bereich:abschnitt[:filter]“ (z. B. services:lv:overrun). Frühere Reiter-Direktlinks
  // (#measurements, #material) führen auf den Abschnitt im neuen Hauptbereich.
  const LEGACY={measurements:'services:measurements',material:'execution:material'};
  const lvFilter=root.querySelector('[data-lv-filter]');
  const openTarget=(target,focus=false)=>{
    const [tab,section,filter]=(LEGACY[target]||target).split(':');
    showTab(tab,focus&&!section);
    if(!section)return;
    const element=root.querySelector(`#order-section-${CSS.escape(section)}`);
    if(!element)return;
    if(element.tagName==='DETAILS')element.open=true;
    if(filter!==undefined&&lvFilter){lvFilter.value=filter;lvFilter.dispatchEvent(new Event('change'));}
    element.scrollIntoView({block:'start',behavior:'smooth'});
    if(focus)element.querySelector('summary')?.focus({preventScroll:true});
  };
  // Delegiert, damit auch nachgeladene Bereiche (z. B. Abrechnungsreiter) Reiterlinks verwenden können.
  root.addEventListener('click',event=>{const link=event.target.closest('[data-order-tab-link]');if(!link)return;const target=link.dataset.orderTabLink;history.replaceState(null,'',`#${target.split(':')[0]}`);openTarget(target,true);});
  // Handlungsbedarf mit Ziel in der Kopfzeile (z. B. Statuswechsel): nur fokussieren, nichts auslösen.
  root.querySelectorAll('[data-order-focus]').forEach(link=>link.addEventListener('click',()=>{const target=root.querySelector(`[data-${CSS.escape(link.dataset.orderFocus)}]`);if(target){target.scrollIntoView({block:'center',behavior:'smooth'});target.focus({preventScroll:true});}}));
  openTarget(decodeURIComponent(location.hash.slice(1))||'overview');

  // Leistungsverzeichnis: Suche, Filter und einklappbare Titel (rein clientseitig, Daten vom Server).
  const lv=root.querySelector('[data-order-lv]');
  if(lv){
    const search=lv.querySelector('[data-lv-search]'),collapsed=new Set();
    const rows=[...lv.querySelectorAll('[data-lv-row]')],titles=[...lv.querySelectorAll('[data-lv-title]')];
    const parents=row=>(row.dataset.lvParents||'').split(' ').filter(Boolean);
    const applyLv=()=>{
      const query=search.value.trim().toLocaleLowerCase('de-DE'),filter=lvFilter.value;
      const visibleTitles=new Set();
      let shown=0;
      for(const row of rows){
        const match=(!query||row.dataset.lvText.includes(query))&&(!filter||row.dataset.lvFlags.split(' ').includes(filter));
        const hiddenByTitle=parents(row).some(id=>collapsed.has(id));
        row.hidden=!match||hiddenByTitle;
        const detail=row.nextElementSibling;
        if(detail?.matches('[data-lv-detail]'))detail.hidden=row.hidden||row.querySelector('.order-lv-detail-toggle').getAttribute('aria-expanded')!=='true';
        if(match){parents(row).forEach(id=>visibleTitles.add(id));shown++;}
      }
      for(const title of titles){
        const id=title.dataset.lvTitle;
        title.hidden=!visibleTitles.has(id)||parents(title).some(parent=>collapsed.has(parent));
        title.querySelector('[data-lv-toggle]').setAttribute('aria-expanded',collapsed.has(id)?'false':'true');
      }
      lv.querySelectorAll('.order-lv-source').forEach(source=>{source.hidden=![...source.querySelectorAll('[data-lv-row],[data-lv-title]')].some(row=>!row.hidden);});
      lv.querySelector('[data-lv-empty]').hidden=shown>0;
    };
    // Zustand (Suche, Filter, eingeklappte Titel) je Auftrag in der Sitzung merken, damit er nach dem Öffnen
    // eines Aufmaßes und „Zurück“ erhalten bleibt. Ein Filter-Direktlink (#services:lv:overrun) hat Vorrang.
    const stateKey=lv.dataset.lvState;
    const saveLv=()=>{try{sessionStorage.setItem(stateKey,JSON.stringify({q:search.value,f:lvFilter.value,c:[...collapsed]}));}catch{}};
    const noteLv=()=>{lv.querySelector('[data-lv-filter-note]').hidden=!search.value.trim()&&!lvFilter.value;};
    try{const saved=JSON.parse(sessionStorage.getItem(stateKey)||'null');if(saved){search.value=saved.q||'';if(!lvFilter.value&&[...lvFilter.options].some(option=>option.value===saved.f))lvFilter.value=saved.f||'';(saved.c||[]).forEach(id=>collapsed.add(id));}}catch{}
    const updateLv=()=>{applyLv();noteLv();saveLv();};
    search.addEventListener('input',updateLv);
    lvFilter.addEventListener('change',updateLv);
    updateLv();
    // Tatsächliche Höhe der fixierten Werkzeugleiste (Umbruch, Zoom) für den fixierten Tabellenkopf.
    const toolbar=lv.querySelector('.order-lv-toolbar');
    const syncToolbar=()=>lv.style.setProperty('--order-lv-toolbar-height',`${Math.ceil(toolbar.getBoundingClientRect().height)}px`);
    if(toolbar){syncToolbar();if('ResizeObserver' in window)new ResizeObserver(syncToolbar).observe(toolbar);else addEventListener('resize',syncToolbar);}
    lv.addEventListener('click',event=>{
      const toggle=event.target.closest('[data-lv-toggle]');
      if(toggle){const id=toggle.dataset.lvToggle;collapsed.has(id)?collapsed.delete(id):collapsed.add(id);updateLv();return;}
      const detail=event.target.closest('.order-lv-detail-toggle');
      if(detail){const open=detail.getAttribute('aria-expanded')!=='true';detail.setAttribute('aria-expanded',String(open));document.getElementById(detail.getAttribute('aria-controls')).hidden=!open;return;}
      if(event.target.closest('[data-lv-collapse-all]')){titles.forEach(title=>collapsed.add(title.dataset.lvTitle));updateLv();}
      if(event.target.closest('[data-lv-expand-all]')){collapsed.clear();updateLv();}
      if(event.target.closest('[data-lv-reset]')){search.value='';lvFilter.value='';updateLv();search.focus();}
    });
  }

  // Gesamtaufmaß: kumuliert aus abgeschlossenen Aufmaßen; Stand eindeutig wählbar (alle, bis Aufmaß, bis Stichtag).
  const summaryButton=root.querySelector('[data-summary-dialog]');
  summaryButton?.addEventListener('click',async()=>{
    const measurements=JSON.parse(summaryButton.dataset.summaryMeasurements||'[]'),priced=summaryButton.dataset.summaryPriced==='1';
    const content=document.createElement('form');content.className='form-stack order-summary-dialog';
    const option=(value,label,extra='')=>`<label class="check-inline"><input type="radio" name="scope" value="${value}"${value==='all'?' checked':''}> ${label}</label>${extra}`;
    const select=document.createElement('select');select.name='until';measurements.forEach(item=>select.add(new Option(`bis einschließlich ${item.label}`,item.id)));
    content.innerHTML=`<fieldset class="form-stack"><legend>Stand</legend>${option('all','Alle abgeschlossenen Aufmaße')}${option('until','Bis Aufmaß','<span data-until></span>')}${option('date','Bis Stichtag (Aufmaßdatum)','<input type="date" name="date" aria-label="Stichtag" required>')}</fieldset><label class="check-inline"><input type="checkbox" name="signatures" value="1"> Unterschriftsfelder</label><label>Vorlage<select name="layout"><option value="">Standard aus den Einstellungen</option><option value="classic">Klassisch</option><option value="compact">Kompakt</option></select></label>`;
    content.querySelector('[data-until]').replaceWith(select);
    const sync=()=>{const scope=content.elements.scope.value;select.disabled=scope!=='until';content.elements.date.disabled=scope!=='date';};
    content.addEventListener('change',sync);sync();
    const validate=true; // deaktivierte Felder sind von der Pflichtprüfung ausgenommen
    const actions=[{label:'Abbrechen',value:false},{label:'Nachweis ohne Preise',value:'proof',primary:!priced,validate}];
    if(priced)actions.push({label:'Bewertet',value:'priced',primary:true,validate});
    const choice=await CalightModal.open({title:'Gesamtaufmaß',content:Object.assign(document.createElement('div'),{}).appendChild(content).parentNode,actions,initialFocus:'[name=scope]'});
    if(!choice)return;
    const params=new URLSearchParams(),scope=content.elements.scope.value;
    if(scope==='until')params.set('until',select.value);
    if(scope==='date')params.set('date',content.elements.date.value);
    if(content.elements.signatures.checked)params.set('signatures','1');
    if(content.elements.layout.value)params.set('layout',content.elements.layout.value);
    window.open(`/api/measurements/order/${encodeURIComponent(summaryButton.dataset.summaryDialog)}/${choice==='priced'?'summary-pdf':'summary-proof-pdf'}${params.size?`?${params}`:''}`,'_blank','noopener');
  });
  // Aktionen im Abschnittskopf (summary): sollen den Abschnitt nicht auf-/zuklappen. Links werden daher selbst geöffnet.
  root.addEventListener('click',event=>{
    const action=event.target.closest('.order-summary-actions a, .order-summary-actions button');
    if(!action||!action.closest('summary'))return;
    event.preventDefault();
    if(action.tagName==='A')location.assign(action.href);
  });
  // Geöffnete Abschnitte je Auftrag merken (Gerät), ohne Direktlinks zu übersteuern.
  const openKey=`calight-order-sections-${root.dataset.id||location.pathname}`;
  let openState={};try{openState=JSON.parse(localStorage.getItem(openKey)||'{}');}catch{}
  const targetSection=(decodeURIComponent(location.hash.slice(1)).split(':')[1])||'';
  root.querySelectorAll('details.order-section[id]').forEach(section=>{
    const key=section.id.replace('order-section-','');
    if(key in openState&&key!==targetSection)section.open=openState[key];
    section.addEventListener('toggle',()=>{openState[key]=section.open;try{localStorage.setItem(openKey,JSON.stringify(openState));}catch{}});
  });
  const request=async(url,options)=>{
    const response=await fetch(url,options),result=await response.json();
    if(!response.ok){const error=new Error((result.details||[result.error]).filter(Boolean).join(' ')||'Aktion fehlgeschlagen.');error.status=response.status;error.result=result;throw error;}
    return result.data??result;
  };
  const setEditOpen=(open)=>{
    editForm.hidden=!open;if(editButton)editButton.disabled=open;
    if(open){editForm.elements.title.focus();editForm.elements.title.select();}
    else{editError.hidden=true;editError.textContent='';}
  };
  const resetEditForm=()=>{
    editForm.reset();
    editDirty=false;setEditOpen(false);
  };
  editButton?.addEventListener('click',()=>setEditOpen(true));
  editForm.addEventListener('input',()=>{editDirty=true;editError.hidden=true;});
  root.querySelector('[data-cancel-order-edit]').addEventListener('click',async()=>{
    if(editDirty&&!await CalightModal.confirm({title:'Ungespeicherte Änderungen',content:'Die Änderungen an Bezeichnung und Beschreibung verwerfen?',confirmLabel:'Verwerfen',danger:true}))return;
    resetEditForm();
  });
  editForm.addEventListener('submit',async event=>{
    event.preventDefault();
    const title=editForm.elements.title.value.trim(),objectId=editForm.elements.objectId.value,newDescription=editForm.elements.description.value.trim(),submit=editForm.querySelector('[type="submit"]');
    if(title===''){editError.textContent='Die Auftragsbezeichnung ist erforderlich.';editError.hidden=false;editForm.elements.title.focus();return;}
    if(title.length>200||newDescription.length>5000){editError.textContent=title.length>200?'Die Auftragsbezeichnung darf höchstens 200 Zeichen lang sein.':'Die Auftragsbeschreibung darf höchstens 5.000 Zeichen lang sein.';editError.hidden=false;return;}
    submit.disabled=true;editError.hidden=true;
    try{
      await request(`/api/orders/${encodeURIComponent(root.dataset.id)}`,{method:'PATCH',headers:{'Content-Type':'application/json','X-CSRF-Token':root.dataset.csrf},body:JSON.stringify({title,objectId,description:newDescription,expectedUpdatedAt:root.dataset.updatedAt})});
      editDirty=false;location.reload();
    }catch(error){editError.textContent=error.message;editError.hidden=false;}
    finally{submit.disabled=false;}
  });
  const statusUrl=`/api/orders/${encodeURIComponent(root.dataset.id)}/status`;
  const jsonHeaders={'Content-Type':'application/json','X-CSRF-Token':root.dataset.csrf};
  const showError=async message=>{await CalightModal.open({title:'Statuswechsel fehlgeschlagen',content:message,actions:[{label:'Schließen',primary:true}]});};
  // Statuswechsel vorwärts: offene Vorgänge (409) werden angezeigt und nur nach ausdrücklicher Bestätigung übergangen.
  root.querySelectorAll('[data-next-status]').forEach(statusButton=>statusButton.addEventListener('click',async event=>{
    const button=event.currentTarget,next=button.dataset.nextStatus,nextLabel=button.dataset.nextStatusLabel;
    if(!await CalightModal.confirm({title:'Auftragsstatus ändern',content:`Den Auftrag auf „${nextLabel}“ setzen? Der Wechsel wird dauerhaft im Statusverlauf gespeichert.`,confirmLabel:`${nextLabel} setzen`}))return;
    button.disabled=true;
    const send=confirmOpen=>request(statusUrl,{method:'PATCH',headers:jsonHeaders,body:JSON.stringify({expectedStatus:root.dataset.status,status:next,confirmOpen})});
    try{
      await send(false);
      location.reload();
    }catch(error){
      if(error.status===409&&error.result?.requiresConfirmation){
        const content=document.createElement('div');
        content.innerHTML=`<p>Zu diesem Auftrag gibt es noch offene Vorgänge. Sie werden <strong>nicht</strong> automatisch abgeschlossen oder storniert.</p><ul>${error.result.openItems.map(item=>`<li>${Calight.esc(item.count)} × ${Calight.esc(item.label)}</li>`).join('')}</ul><p>Nach dem Wechsel sind keine neuen Leistungen mehr möglich.</p>`;
        if(await CalightModal.confirm({title:`Trotzdem auf „${nextLabel}“ setzen?`,content,confirmLabel:'Trotzdem setzen',danger:true})){
          try{await send(true);location.reload();return;}catch(retry){await showError(retry.message);}
        }
      }else{
        await showError(error.message);
      }
      button.disabled=false;
    }
  }));
  // Rücknahme um einen Schritt: nur Administratoren (Server prüft), Begründung Pflicht.
  root.querySelector('[data-revert-status]')?.addEventListener('click',async event=>{
    const button=event.currentTarget,label=button.dataset.revertStatusLabel;
    const form=document.createElement('form');
    form.className='form-stack';
    form.innerHTML=`<p>Der Auftrag wird auf „${Calight.esc(label)}“ zurückgesetzt. Die Rücknahme wird mit Begründung im Statusverlauf dokumentiert; bestehende Vorgänge bleiben unverändert.</p><label><span class="field-label">Begründung <span aria-hidden="true">*</span></span><textarea name="reason" rows="3" maxlength="500" required></textarea></label>`;
    let done=false;
    await CalightModal.open({title:'Status zurücknehmen',content:form,initialFocus:'[name="reason"]',actions:[{label:'Abbrechen',value:false},{label:'Zurücknehmen',value:true,primary:true,validate:true,onClick:async()=>{
      try{await request(`${statusUrl}/revert`,{method:'POST',headers:jsonHeaders,body:JSON.stringify({expectedStatus:root.dataset.status,reason:form.elements.reason.value.trim()})});done=true;return undefined;}
      catch(error){Calight.notify(form.querySelector('[data-error]')||(()=>{const n=document.createElement('div');n.dataset.error='';form.append(n);return n;})(),error.message);return false;}
    }}]});
    if(done)location.reload();
  });
  // Versehentlich angelegten Auftrag löschen (Phase 5.9.1): Prüfung auf Folgedaten, Bestätigung durch Eingabe der Auftragsnummer.
  root.querySelector('[data-delete-order]')?.addEventListener('click',async event=>{
    const number=event.currentTarget.dataset.orderNumber,base=`/api/orders/${encodeURIComponent(root.dataset.id)}`;
    let check;
    try{check=await request(`${base}/deletion-check`,{headers:{Accept:'application/json'}});}catch(error){await showError(error.message);return;}
    if(!check.deletable){
      const list=document.createElement('div');
      list.innerHTML=`<p>Auftrag ${Calight.esc(number)} kann nicht gelöscht werden, weil bereits Folgedaten bestehen. Abhängige Daten werden nie automatisch gelöscht.</p><ul>${check.blockers.map(b=>`<li>${Calight.esc(b)}</li>`).join('')}</ul>`;
      await CalightModal.open({title:'Löschen nicht möglich',content:list,actions:[{label:'Schließen',primary:true}]});return;
    }
    const form=document.createElement('form');form.className='form-stack';
    const offer=check.sourceOffer;
    form.innerHTML=`<p>Auftrag <strong>${Calight.esc(number)}</strong> wird endgültig gelöscht. Die Nummer bleibt vergeben und wird nicht erneut verwendet; die Löschung wird protokolliert.</p>${offer&&offer.status==='commissioned'?`<p>Das Ursprungsangebot ${Calight.esc(offer.number||'')} (Revision ${offer.revision}) wird wieder auf „Abgegeben“ gesetzt.</p>`:''}<label><span class="field-label">Begründung (optional)</span><textarea name="reason" rows="2" maxlength="500"></textarea></label><label><span class="field-label">Zur Bestätigung Auftragsnummer eingeben <span aria-hidden="true">*</span></span><input name="confirm" required autocomplete="off"></label>`;
    let done=false,offerId=null;
    await CalightModal.open({title:'Auftrag löschen',content:form,initialFocus:'[name="confirm"]',actions:[{label:'Abbrechen',value:false},{label:'Endgültig löschen',value:true,primary:true,danger:true,validate:true,onClick:async()=>{
      try{const result=await request(base,{method:'DELETE',headers:jsonHeaders,body:JSON.stringify({confirmNumber:form.elements.confirm.value.trim(),reason:form.elements.reason.value.trim()})});offerId=result.sourceOfferId;done=true;return undefined;}
      catch(error){formError(form,error.message);return false;}
    }}]});
    if(done)location.href=offerId?`/offers/${encodeURIComponent(offerId)}`:'/orders';
  });
  // Kaufmännischer Abschluss (Phase 5.5.5): der Dialog zeigt die Abschlussprüfung sofort – Sperren mit Weg zur Lösung,
  // bestätigbare Vorgänge (dann mit Begründung) und Hinweise. Ohne offene Vorgänge genügt eine kurze Bestätigung.
  const billingUrl=`/api/orders/${encodeURIComponent(root.dataset.id)}/billing`;
  const formError=(form,message)=>{let n=form.querySelector('[data-error]');if(!n){n=document.createElement('div');n.dataset.error='';n.className='notice notice-error';n.setAttribute('role','alert');form.append(n);}n.textContent=message;n.hidden=false;};
  const closureList=(entries,links)=>`<ul class="closure-list">${entries.map(entry=>`<li><span>${Calight.esc(entry.label)}</span>${links&&entry.target?`<button class="text-link" type="button" data-closure-target="${Calight.esc(entry.target)}">${Calight.esc(entry.action||'Öffnen')}</button>`:''}</li>`).join('')}</ul>`;
  root.querySelector('[data-billing-close]')?.addEventListener('click',async event=>{
    const button=event.currentTarget;
    button.disabled=true;
    let check;
    try{check=await request(`/api/orders/${encodeURIComponent(root.dataset.id)}/closure-check`,{headers:{"X-CSRF-Token":root.dataset.csrf}});}
    catch(error){button.disabled=false;await CalightModal.open({title:'Kaufmännisch abschließen',content:error.message,actions:[{label:'Schließen',primary:true}]});return;}
    button.disabled=false;
    const blocked=check.blockers.length>0,confirmOpen=check.confirm.length>0;
    const form=document.createElement('form');
    form.className='form-stack closure-check';
    form.innerHTML=`${blocked?`<section class="closure-group is-blocking"><h3>Noch zu erledigen</h3>${closureList(check.blockers,true)}</section>`:''}
      ${confirmOpen?`<section class="closure-group is-confirm"><h3>Offene Vorgänge</h3>${closureList(check.confirm,true)}${blocked?'':'<p class="muted">Sie werden nicht automatisch erledigt. Zum Abschließen bitte begründen.</p>'}</section>`:''}
      ${check.hints.length?`<section class="closure-group is-hint"><h3>Hinweise</h3>${closureList(check.hints,false)}</section>`:''}
      ${blocked?'':`${!confirmOpen&&!check.hints.length?'<p>Alle Abrechnungsvorgänge sind erledigt.</p>':''}
      <fieldset class="form-stack"><legend class="field-label">Art des Abschlusses</legend>
        <label class="check-inline"><input type="radio" name="kind" value="complete" checked> Vollständig abgerechnet</label>
        <label class="check-inline"><input type="radio" name="kind" value="no_billing"> Keine Abrechnung erforderlich</label>
      </fieldset>
      <label><span class="field-label">Begründung <span data-reason-required hidden aria-hidden="true">*</span></span><textarea name="reason" rows="2" maxlength="500"></textarea></label>
      <p class="muted">Danach sind Bewertungen, Aufmaßabschlüsse, Nachträge und neue Abrechnungen gesperrt; Rechnungen können weiter erfasst werden.</p>`}`;
    const reasonRequired=()=>!blocked&&(confirmOpen||form.elements.kind.value==='no_billing');
    const sync=()=>{if(blocked)return;form.querySelector('[data-reason-required]').hidden=!reasonRequired();form.elements.reason.required=reasonRequired();};
    form.addEventListener('change',sync);sync();
    form.addEventListener('click',event=>{const link=event.target.closest('[data-closure-target]');if(link)CalightModal.close(`goto:${link.dataset.closureTarget}`);});
    let done=false;
    const result=await CalightModal.open({title:'Kaufmännisch abschließen',content:form,actions:blocked?[{label:'Schließen',value:false,primary:true}]:[{label:'Abbrechen',value:false},{label:'Abschließen',value:true,primary:true,validate:true,onClick:async()=>{
      const reason=form.elements.reason.value.trim();
      if(reasonRequired()&&reason===''){formError(form,'Bitte eine Begründung angeben.');form.elements.reason.focus();return false;}
      try{await request(`${billingUrl}/close`,{method:'POST',headers:jsonHeaders,body:JSON.stringify({kind:form.elements.kind.value,reason,confirmOpen})});done=true;return undefined;}
      catch(error){formError(form,error.message);return false;}
    }}]});
    if(typeof result==='string'&&result.startsWith('goto:')){const target=result.slice(5);history.replaceState(null,'',`#${target.split(':')[0]}`);openTarget(target,true);return;}
    if(done)location.reload();
  });
  // Wiederöffnen: nur Administratoren (Server prüft), Begründung Pflicht, protokolliert.
  root.querySelector('[data-billing-reopen]')?.addEventListener('click',async event=>{
    const expectedKind=event.currentTarget.dataset.billingReopen;
    const form=document.createElement('form');
    form.className='form-stack';
    form.innerHTML=`<p>Die Abrechnung wird wieder geöffnet. Danach sind Bewertungen, Korrekturen und Nachträge wieder möglich; der bisherige Abschluss bleibt im Verlauf dokumentiert.</p><label><span class="field-label">Begründung <span aria-hidden="true">*</span></span><textarea name="reason" rows="3" maxlength="500" required></textarea></label>`;
    let done=false;
    await CalightModal.open({title:'Abrechnung wieder öffnen',content:form,initialFocus:'[name="reason"]',actions:[{label:'Abbrechen',value:false},{label:'Wieder öffnen',value:true,primary:true,validate:true,onClick:async()=>{
      try{await request(`${billingUrl}/reopen`,{method:'POST',headers:jsonHeaders,body:JSON.stringify({expectedKind,reason:form.elements.reason.value.trim()})});done=true;return undefined;}
      catch(error){formError(form,error.message);return false;}
    }}]});
    if(done)location.reload();
  });
  root.querySelector('[data-create-change-order]')?.addEventListener('click',async event=>{
    const button=event.currentTarget;
    const form=document.createElement('form');
    form.innerHTML='<label>Bezeichnung des Nachtrags<input name="title" maxlength="200" required placeholder="z. B. Zusätzliche Leitungswege"></label><p class="notice">Der neue Nachtrag wird als bearbeitbarer Entwurf mit eigener Nachtragsnummer und Revisionshistorie angelegt.</p>';
    const confirmed=await CalightModal.open({title:'Nachtrag anlegen',content:form,actions:[{label:'Abbrechen',value:false},{label:'Nachtrag erstellen',value:true,primary:true,validate:true}],initialFocus:'[name="title"]'});
    if(!confirmed)return;
    button.disabled=true;
    try{
      const result=await request(`/api/orders/${encodeURIComponent(root.dataset.id)}/change-orders`,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':root.dataset.csrf},body:JSON.stringify({title:form.elements.title.value.trim()})});
      location.assign(result.url);
    }catch(error){
      button.disabled=false;
      await CalightModal.open({title:'Nachtrag konnte nicht erstellt werden',content:error.message,actions:[{label:'Schließen',primary:true}]});
    }
  });
  window.addEventListener('beforeunload',event=>{if(editDirty){event.preventDefault();event.returnValue='';}});
})();
