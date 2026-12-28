/* KNZ Quotations · Follow-up reminders: the bell and count in the top bar, its list, and the pop-up that stays until it is closed or finished. */
/* Pending = the follow-up date is today or earlier and the quotation is not Won or Lost. Super Admin: whole team. Everyone else: the quotations they created. */
function pendingFollowUps(){return followUpsUpTo(today())}
function missedFollowUps(){let t=today();return pendingFollowUps().filter(q=>q.followUpDate<t)}
/* The bell counts and lists these: missed, today and tomorrow. Tomorrow's are not pending yet, so they neither blink nor pop up. */
function tomorrow(){let d=new Date(today()+'T00:00:00Z');d.setUTCDate(d.getUTCDate()+1);return d.toISOString().slice(0,10)}
function bellFollowUps(){return followUpsUpTo(tomorrow())}
function followContactLinks(c){if(!c||(!c.phone&&!c.email&&!c.contact))return '';let tel=String(c.phone||'').trim(),telHref=tel.replace(/[^\d+]/g,''),wa=typeof whatsappNumber==='function'?whatsappNumber(tel):tel.replace(/\D/g,''),em=String(c.email||'').trim();let links=[telHref?`<a class="fu-link" href="tel:${esc(telHref)}" title="Call ${esc(tel)}" onclick="event.stopPropagation()">Call</a>`:'',wa?`<a class="fu-link fu-wa" href="https://wa.me/${esc(wa)}" target="_blank" rel="noopener" title="WhatsApp ${esc(tel)}" onclick="event.stopPropagation()">WhatsApp</a>`:'',em?`<a class="fu-link" href="mailto:${esc(em)}" title="Email ${esc(em)}" onclick="event.stopPropagation()">Email</a>`:''].filter(Boolean).join('');return `<div class="fu-contact">${c.contact?`<span>${esc(c.contact)}</span>`:''}${links?`<span class="fu-links">${links}</span>`:''}</div>`}
function followUpsUpTo(last){
  if(!canDo('quotes','view'))return [];
  return ownedBy(data.quotes,isSuper()?'':myId())
    .filter(q=>q.followUpDate&&q.followUpDate<=last&&!['Won','Lost'].includes(q.status)&&customer(q.customerId).active!==false)
    .sort((a,b)=>a.followUpDate.localeCompare(b.followUpDate)||String(a.number).localeCompare(String(b.number)));
}
function canFinishFollowUp(){return canDo('quotes','edit')&&allowed('edit')}
function addDaysIso(days,base){let d=new Date((base||today())+'T12:00:00Z');d.setUTCDate(d.getUTCDate()+days);return d.toISOString().slice(0,10)}
function snoozeChipsHtml(id,useFinish){if(!canFinishFollowUp())return '';let fn=useFinish?'finishFollowUp':'setFollowUpDate';return `<div class="fu-chips" role="group" aria-label="Quick reschedule">${[[1,'+1d','Tomorrow'],[3,'+3d','In 3 days'],[7,'+1w','Next week']].map(([d,lbl,title])=>`<button type="button" class="fu-chip" title="Set follow-up to ${title} (${esc(dmy(addDaysIso(d)))})" onclick="${fn}('${esc(id)}','${addDaysIso(d)}')">${lbl}</button>`).join('')}</div>`}
function followUpDue(q){
  let days=Math.round((Date.parse(today())-Date.parse(q.followUpDate))/864e5);
  return days>0?`Overdue by ${days} day${days===1?'':'s'}`:days<0?'Due tomorrow':'Due today';
}

/* Closed pop-ups are remembered in this browser until the next day. They stay in the bell count, because the follow-up itself is not finished. */
let followClosedMemory=null;
function followClosedKey(){return 'knz-followups-closed-'+myId()}
function followKey(q){return q.id+'|'+q.followUpDate}
function closedFollowUps(){
  let saved=followClosedMemory;
  try{saved=JSON.parse(localStorage.getItem(followClosedKey()))||saved}catch{}
  return saved?.day===today()&&Array.isArray(saved.keys)?saved.keys:[];
}
function closeFollowPopups(quotes){
  followClosedMemory={day:today(),keys:[...new Set([...closedFollowUps(),...quotes.map(followKey)])]};
  try{localStorage.setItem(followClosedKey(),JSON.stringify(followClosedMemory))}catch{}
  refreshFollowUps();
}
function closeFollowPopup(id){closeFollowPopups(pendingFollowUps().filter(q=>q.id===id))}
function closeAllFollowPopups(){closeFollowPopups(pendingFollowUps())}

/* Every change of a follow-up date needs a remark. It travels to the server as q.followUpRemark={date,text}, is written to the
   quotation's activity log there, and is removed again once saved. Dates the app fills in itself (new quotation, stage change) need none.
   askFollowRemark resolves with the remark, or null when cancelled. */
let followRemarkDone=null;
function closeFollowRemark(text=null){let done=followRemarkDone;followRemarkDone=null;$('#followRemark')?.remove();if(done)done(text)}
function askFollowRemark(q,next){
  closeFollowRemark();
  let from=data.quotes.find(x=>x.id===q.id)?.followUpDate||'',m=document.createElement('div');
  m.id='followRemark';m.className='modal-shade';m.style.zIndex='40';
  m.innerHTML=`<form class="modal follow-remark" role="dialog" aria-modal="true" aria-labelledby="followRemarkTitle"><h2 id="followRemarkTitle">${next?'Change follow-up date':'Complete follow-up'}</h2><p class="sub"><b>${esc(customer(q.customerId).company||'No customer')}</b> · ${esc(q.number)}</p><p class="follow-remark-dates">${esc(dmy(from)||'No date')} → <b>${esc(dmy(next)||'No follow-up')}</b></p><div class="field"><label for="followRemarkText">Remarks *</label><textarea id="followRemarkText" rows="3" maxlength="500" required placeholder="What was discussed, or why the date is changing"></textarea></div><div class="modal-actions"><button class="btn" type="button" onclick="closeFollowRemark()">Cancel</button><button class="btn primary" type="submit">Save</button></div></form>`;
  document.body.append(m);
  let box=$('#followRemarkText');
  m.onkeydown=e=>{e.stopPropagation();if(e.key==='Escape')closeFollowRemark();else if((e.ctrlKey||e.metaKey)&&['s','enter'].includes(e.key.toLowerCase())){e.preventDefault();m.firstChild.requestSubmit()}};
  m.firstChild.onsubmit=e=>{e.preventDefault();let text=box.value.trim();if(!text){box.value='';box.reportValidity();return}closeFollowRemark(text)};
  return new Promise(done=>{followRemarkDone=done;box.focus()});
}
window.addEventListener('popstate',()=>closeFollowRemark());
/* Quotation editor: a changed date is asked about as soon as it is entered, and again when saving if that was missed. */
function followRemarkMissing(){
  let saved=editId&&data.quotes.find(x=>x.id===editId),date=working?.followUpDate||'',r=working?.followUpRemark;
  return !!saved&&(saved._v||0)===(working._v||0)&&(saved.followUpDate||'')!==date&&!(r&&r.date===date&&r.text);
}
function setEditorFollowDate(date){
  working.followUpDate=date;
  if(page!=='editor')return;
  let iso=$('#content [data-q="followUpDate"]'),vis=$('#followUpDate');
  if(iso)iso.value=date;
  if(vis){vis.value=isoToDmy(date);vis.classList.remove('invalid')}
}
async function ensureFollowRemark(){
  if(!followRemarkMissing())return true;
  let w=working,date=w.followUpDate||'',text=await askFollowRemark(w,date);
  if(working!==w)return false;
  if(text===null){setEditorFollowDate(w.followUpRemark?.date??(data.quotes.find(x=>x.id===w.id)?.followUpDate||''));return false}
  w.followUpRemark={date,text};
  return true;
}
document.addEventListener('change',e=>{
  if(page!=='editor'||quoteViewOnly||!['followUpDate','followUpDate-iso'].includes(e.target.id))return;
  syncEditor();
  if((data.quotes.find(x=>x.id===editId)?.followUpDate||'')===(working.followUpDate||''))delete working.followUpRemark;
  ensureFollowRemark();
});
/* Date boxes in the lists: a date typed on the keyboard changes with every key, so it is taken when the box is left or Enter is pressed. */
function followDateInput(q,cls){return `<input class="follow-date ${cls}" type="date" value="${esc(q.followUpDate||'')}" aria-label="Next follow-up date for ${esc(q.number)}" onkeydown="if(event.key==='Enter')takeFollowDate(this,'${esc(q.id)}');else if(event.key!=='Tab')this.dataset.typing='1'" onblur="if(this.dataset.typing)takeFollowDate(this,'${esc(q.id)}')" onchange="if(!this.dataset.typing)takeFollowDate(this,'${esc(q.id)}')">`}
function takeFollowDate(el,id){
  delete el.dataset.typing;
  let old=data.quotes.find(x=>x.id===id)?.followUpDate||'';
  if(el.validity.badInput){el.value=old;return}
  if(el.value!==old)setFollowUpDate(id,el.value);
}

/* Finish a follow-up (empty date) or move it to a later date. An open quotation editor is not redrawn, so nothing typed there is lost. */
async function finishFollowUp(id,next='',remark){
  if(next&&(!/^\d{4}-\d{2}-\d{2}$/.test(next)||next<=today())){notify('Choose a date after today for the next follow-up.');return}
  let q=data.quotes.find(x=>x.id===id);
  if(!q||!canFinishFollowUp())return;
  let text=remark||await askFollowRemark(q,next);
  /* The list may have been reloaded while the remark was typed. */
  q=data.quotes.find(x=>x.id===id);
  if(!text||!q)return;
  q.followUpDate=next;
  q.followUpRemark={date:next,text};
  if(working?.id===id){delete working.followUpRemark;setEditorFollowDate(next)}
  save();
  if(['dashboard','quotations','followups'].includes(page))render();else refreshFollowUps();
  notify(next?'Next follow-up set for '+dmy(next):'Follow-up completed');
}
function openFollowUp(id){toggleFollowPanel(false);openQuote(id)}

let followPanelOpen=false;
function toggleFollowPanel(open=!followPanelOpen){if(open===followPanelOpen)return;followPanelOpen=open;refreshFollowUps()}
function followRow(q){
  let c=customer(q.customerId),t=today(),cls=q.followUpDate<t?'missed':q.followUpDate===t?'today':'later',draft=(q.status||'Draft')==='Draft';
  return `<li class="follow-item-${cls}"><div class="follow-info"><button type="button" class="follow-name" data-fu-act="open" data-fu-id="${esc(q.id)}">${esc(c.company||'No customer')}</button><small>${esc(q.number)} · ${esc(q.status||'Draft')}${draft?' <span class="fu-draft-tag">Not sent</span>':''}${c.contact?' · '+esc(c.contact):''}</small><small class="follow-due ${cls}">${followUpDue(q)} · ${esc(dmy(q.followUpDate))}</small></div>${canFinishFollowUp()?`<button type="button" class="btn small" data-fu-act="finish" data-fu-id="${esc(q.id)}" title="Clear this follow-up reminder (quotation stays open)" aria-label="Completed: follow-up for ${esc(q.number)}">✓ Completed</button>`:''}</li>`;
}
function followGroupHtml(title,cls,items){if(!items.length)return '';return `<div class="follow-group-head ${cls}">${esc(title)} <span>${items.length}</span></div><ul>${items.map(followRow).join('')}</ul>`}
function followPopupHtml(q,left){
  let c=customer(q.customerId),who=isSuper()?personName(ownerOf(q)):'',missed=q.followUpDate<today(),draft=(q.status||'Draft')==='Draft';
  return `<div class="follow-pop-head ${missed?'is-missed':'is-today'}"><span>${missed?'⚠ Missed follow-up':'Follow-up due today'}</span><button type="button" class="saved-x" data-fu-act="close" data-fu-id="${esc(q.id)}" aria-label="Close this reminder" title="Close until tomorrow">×</button></div>
<b>${esc(c.company||'No customer')}</b>${followContactLinks(c)}<small>${esc([q.number,q.status||'Draft',who].filter(Boolean).join(' · '))}${draft?' <span class="fu-draft-tag">Not sent</span>':''}</small><small>${esc(quoteAmount(q))}</small><small class="follow-due ${missed?'missed':'today'}">${followUpDue(q)} · ${esc(dmy(q.followUpDate))}</small>
<div class="follow-pop-actions">${canFinishFollowUp()?`<button type="button" class="btn small primary" data-fu-act="finish" data-fu-id="${esc(q.id)}" title="Clear this follow-up reminder (quotation stays open)">✓ Completed</button>`:''}<button type="button" class="btn small" data-fu-act="open" data-fu-id="${esc(q.id)}">Open quotation</button></div>
${canFinishFollowUp()?`${snoozeChipsHtml(q.id,true)}<label class="follow-next">Follow up again on<input type="date" min="${esc(tomorrow())}" data-fu-next="${esc(q.id)}"></label>`:''}
${left>1?`<div class="follow-pop-foot"><span>${left-1} more after this</span><button type="button" onclick="closeAllFollowPopups()">Close all</button></div>`:''}`;
}
/* Redraws only a part whose content changed, so a half-typed date or the keyboard focus survives the timer. */
function setFollowHtml(el,html){if(el.followHtml!==html){el.followHtml=html;el.innerHTML=html}el.hidden=!html}
function refreshFollowUps(){
  let bell=$('#followBell');
  if(!bell)return;
  let t=today(),list=bellFollowUps(),n=list.length,pending=pendingFollowUps(),missed=pending.filter(q=>q.followUpDate<t),dueToday=pending.filter(q=>q.followUpDate===t),dueTom=list.filter(q=>q.followUpDate>t),closed=closedFollowUps(),waiting=pending.filter(q=>!closed.includes(followKey(q)));
  $('#followWrap').hidden=!canDo('quotes','view');
  bell.classList.toggle('has-pending',pending.length>0);
  bell.classList.toggle('has-missed',missed.length>0);
  bell.classList.toggle('only-tomorrow',!pending.length&&n>0);
  bell.setAttribute('aria-expanded',String(followPanelOpen));
  let parts=[];if(missed.length)parts.push(`${missed.length} missed`);if(dueToday.length)parts.push(`${dueToday.length} due today`);if(dueTom.length)parts.push(`${dueTom.length} tomorrow`);
  bell.setAttribute('aria-label',n?`${n} follow-up${n===1?'':'s'}: ${parts.join(', ')}`:'No follow-ups missed, today or tomorrow');
  bell.title=bell.getAttribute('aria-label');
  $('#followCount').hidden=!n;
  $('#followCount').textContent=n>99?'99+':n;
  let pill=$('#missedFollowPill');
  if(pill){pill.hidden=!missed.length;if(missed.length){pill.textContent=`⚠ ${missed.length} missed`;pill.title=`${missed.length} missed follow-up${missed.length===1?'':'s'} — click to review`}}
  let sb=$('#sideFollowBadge');
  if(sb){let showSb=canDo('quotes','view')&&pending.length>0;sb.hidden=!showSb;if(showSb){sb.textContent=missed.length?String(missed.length):String(pending.length);sb.classList.toggle('is-missed',missed.length>0);sb.title=missed.length?`${missed.length} missed follow-up${missed.length===1?'':'s'}`:`${pending.length} due today`}}
  setFollowHtml($('#followPanel'),followPanelOpen?`<h2>Follow-up alerts <span>${n}</span></h2>${n?(followGroupHtml('Missed / Overdue','is-missed',missed)+followGroupHtml('Due today','is-today',dueToday)+followGroupHtml('Tomorrow','is-later',dueTom)):'<p class="empty">No follow-ups missed, today or tomorrow.</p>'}<button type="button" class="follow-all" onclick="toggleFollowPanel(false);nav('followups')">View all follow-ups →</button>`:'');
  let pop=$('#followPopup');if(pop)setFollowHtml(pop,'');
  document.body.classList.remove('follow-popup-open');
}
document.addEventListener('click',e=>{let b=e.target.closest('[data-fu-act]');if(!b)return;let id=b.dataset.fuId,act=b.dataset.fuAct;if(act==='open')openFollowUp(id);else if(act==='finish')finishFollowUp(id);else if(act==='close')closeFollowPopup(id)});
document.addEventListener('change',e=>{let el=e.target.closest('[data-fu-next]');if(!el||!el.value)return;finishFollowUp(el.dataset.fuNext,el.value)});
document.addEventListener('mousedown',e=>{if(followPanelOpen&&!e.target.closest('#followWrap'))toggleFollowPanel(false)});
document.addEventListener('keydown',e=>{if(e.key==='Escape'&&followPanelOpen){toggleFollowPanel(false);$('#followBell').focus()}});
window.addEventListener('storage',e=>{if(e.key===followClosedKey())refreshFollowUps()});
setInterval(refreshFollowUps,60000);
