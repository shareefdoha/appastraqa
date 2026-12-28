/* KNZ Quotations · Follow-ups page: every open quotation by follow-up date. The bell and pop-ups are in core/followups.js. */
let fuView='',fuDate='',fuQ='',fuOwner=null;
const FU_VIEWS=[['pending','Pending','All missed and due today'],['overdue','Missed / Overdue','Before today'],['today','Due today','Call or write today'],['upcoming','Upcoming','After today'],['none','No date','Not scheduled yet']];
/* Calendar filters: the day, week or month around fuDate (empty = today). */
const FU_PERIODS=[['day','Day'],['week','Week'],['month','Month']];
/* What the page can open with, and the first day of its week. Chosen in Settings; the server keeps the same lists (Repository::FOLLOW_*). */
const FU_DEFAULTS=[['day','Day (today)'],['week','This week'],['month','This month'],['pending','All missed and today'],['overdue','Overdue only'],['upcoming','Upcoming'],['none','No date']];
const FU_WEEK_STARTS=[['1','Monday'],['0','Sunday'],['6','Saturday']];
function fuDefault(){let v=data.settings.followDefault;if(v==='today')v='day';return FU_DEFAULTS.some(([k])=>k===v)?v:'day'}
function fuWeekStart(){let v=String(data.settings.followWeekStart??'');return FU_WEEK_STARTS.some(([k])=>k===v)?v:'1'}
function fuCurrent(){return fuView||fuDefault()}
function fuIsPeriod(view){return FU_PERIODS.some(([k])=>k===view)}
/* First and last date (YYYY-MM-DD) of the period around a date. Worked out in UTC, so time zones and clock changes cannot move a day. */
function fuRange(view,date=fuDate||today()){
  let d=new Date(date+'T00:00:00Z'),y=d.getUTCFullYear(),m=d.getUTCMonth(),n=d.getUTCDate(),iso=(...a)=>new Date(Date.UTC(...a)).toISOString().slice(0,10);
  if(view==='month')return [iso(y,m,1),iso(y,m+1,0)];
  if(view==='week'){let first=n-(d.getUTCDay()-Number(fuWeekStart())+7)%7;return [iso(y,m,first),iso(y,m,first+6)]}
  return [date,date];
}
/* Same quotations as the bell: not Won or Lost, customer active. Super Admin defaults to whole team; non-Super-Admin with seeAll defaults to their own (matching Bell & Overview) and can switch to everyone. */
function fuCanSeeAll(){return isSuper()||allowed('seeAll')}
function activeFuOwner(){if(!fuCanSeeAll())return myId();if(fuOwner!==null)return fuOwner;return isSuper()?'':myId()}
function fuQuotes(){return ownedBy(data.quotes,activeFuOwner()).filter(q=>!['Won','Lost'].includes(q.status)&&customer(q.customerId).active!==false)}
function fuMatch(q,view){
  let d=q.followUpDate||'',t=today();
  if(fuIsPeriod(view)){let [from,to]=fuRange(view);return d>=from&&d<=to}
  return {pending:d&&d<=t,overdue:d&&d<t,today:d===t,upcoming:d>t,none:!d}[view];
}
function setFuView(v){fuView=v;fuDate='';render()}
function setFuDate(v){if(!v){fuDate='';render();return}if(!/^[1-9]\d{3}-\d{2}-\d{2}$/.test(v))return;let d=new Date(v+'T00:00:00Z');if(isNaN(d)||d.toISOString().slice(0,10)!==v)return;fuView=fuCurrent();fuDate=v===today()?'':v;render()}
/* Previous / next period: the day just before it starts or just after it ends. */
function stepFuPeriod(by){
  let view=fuCurrent(),d=new Date(fuRange(view)[by<0?0:1]+'T00:00:00Z');
  d.setUTCDate(d.getUTCDate()+by);
  let next=d.toISOString().slice(0,10),[from,to]=fuRange(view,next),t=today();
  setFuDate(t>=from&&t<=to?t:next);
}
function fuPeriodBar(view){
  let on=fuIsPeriod(view),[from,to]=on?fuRange(view):[],name=on?FU_PERIODS.find(([k])=>k===view)[1].toLowerCase():'',now=on&&from<=today()&&to>=today();
  return `<div class="fu-periods"><div class="fu-period-tabs" role="group" aria-label="Follow-ups by day, week or month">${FU_PERIODS.map(([v,label])=>`<button type="button" class="${view===v?'on':''}" aria-pressed="${view===v}" onclick="setFuView('${v}')">${label}</button>`).join('')}</div>${on?`<div class="fu-step"><button type="button" class="btn small" onclick="stepFuPeriod(-1)" aria-label="Previous ${name}">‹</button><b id="fuRange">${now?(view==='day'?'Today':'This '+name)+' · ':''}${esc(dmy(from))}${from===to?'':' – '+esc(dmy(to))}</b><button type="button" class="btn small" onclick="stepFuPeriod(1)" aria-label="Next ${name}">›</button><input type="date" id="fuDate" value="${esc(fuDate||today())}" aria-label="Go to date" onchange="setFuDate(this.value)">${now?'':`<button type="button" class="btn small" onclick="setFuDate(today())">Today</button>`}</div>`:''}</div>`;
}
function setFuSearch(el){fuQ=el.value;let pos=el.selectionStart;render();let e=$('#fuSearch');if(e){e.focus();if(pos!=null)e.setSelectionRange(pos,pos)}}
function fuRow(q){
  let id=esc(q.id),c=customer(q.customerId),t=today(),missed=q.followUpDate&&q.followUpDate<t,due=q.followUpDate&&q.followUpDate<=t,draft=(q.status||'Draft')==='Draft';
  return `<tr class="${missed?'fu-row-missed':''}"><td><span class="link" onclick="openQuote('${id}','followups')">${esc(c.company||'—')}</span>${followContactLinks(c)}</td><td style="white-space:nowrap"><span class="link" onclick="openQuote('${id}','followups')">${esc(baseRef(q.number))}</span> <span class="rev-tag">R${esc(Number(q.revision)||1)}</span>${draft?'<div><span class="fu-draft-tag">Not sent</span></div>':''}</td><td>${esc(fuCanSeeAll()?personName(ownerOf(q)):preparedOf(q)||'—')}</td><td>${esc(quoteAmount(q))}</td><td>${stageControl(q)}</td><td>${followDateInput(q,missed?'overdue':due?'due-today':'')}${due?`<span class="due-label ${missed?'missed':'today'}">${followUpDue(q)}</span>`:''}${snoozeChipsHtml(q.id,false)}</td><td>${q.followUpDate&&canFinishFollowUp()?`<button type="button" class="btn small" onclick="finishFollowUp('${id}')" title="Clear this follow-up reminder (quotation stays open)" aria-label="Completed: follow-up for ${esc(q.number)}">✓ Completed</button>`:''}</td></tr>`;
}
function resetFuFilters(){fuQ='';fuOwner=null;render()}
function followUpsPage(){
  let people=fuCanSeeAll()?salesPeople():[],curOwner=activeFuOwner();if(curOwner&&!people.includes(curOwner)){fuOwner=isSuper()?'':myId();curOwner=activeFuOwner()}
  let view=fuCurrent(),all=fuQuotes(),find=fuQ.trim().toLowerCase(),noneSent=all.filter(q=>!q.followUpDate&&(q.status||'Draft')!=='Draft').length;
  let rows=all.filter(q=>fuMatch(q,view)&&((q.number||'')+' '+(customer(q.customerId).company||'')+' '+(customer(q.customerId).contact||'')+' '+(q.enquiry||'')).toLowerCase().includes(find))
    .sort((a,b)=>String(a.followUpDate||'').localeCompare(String(b.followUpDate||''))||String(b.date||'').localeCompare(String(a.date||'')));
  let tiles=FU_VIEWS.map(([v,label,hint])=>{let cnt=all.filter(q=>fuMatch(q,v)).length,extra=v==='overdue'&&cnt>0?' has-alert':v==='none'&&noneSent>0?' has-warn':'';return `<button type="button" class="stage-tile fu-${v}${extra} ${view===v?'on':''}" aria-pressed="${view===v}" onclick="setFuView('${v}')"><b>${cnt}</b><span>${label}</span><small>${v==='none'&&noneSent?`${noneSent} sent without reminder`:hint}</small></button>`}).join('');
  let owner=fuCanSeeAll()?`<select class="quote-filter" id="fuOwner" aria-label="Filter by salesperson" onchange="fuOwner=this.value;render()"><option value="" ${curOwner===''?'selected':''}>All salespeople</option>${people.map(id=>`<option value="${esc(id)}" ${curOwner===id?'selected':''}>${esc(id===myId()&&!isSuper()?'My follow-ups':personName(id))}</option>`).join('')}</select>`:'';
  let defaultOwner=isSuper()?'':myId(),hasFilter=!!find||(fuCanSeeAll()&&curOwner!==defaultOwner);
  return header('Follow-ups','Open quotations by follow-up date. Reschedule after calling/writing, mark Won/Lost to close, or clear the reminder.')
    +`<div class="card section"><div class="stage-strip fu-strip" role="group" aria-label="Follow-ups by date">${tiles}</div>${fuPeriodBar(view)}<div class="toolbar fu-toolbar"><input class="search" id="fuSearch" value="${esc(fuQ)}" placeholder="Search reference, customer, contact or enquiry…" aria-label="Search follow-ups" oninput="setFuSearch(this)">${owner}${hasFilter?'<button type="button" class="btn small" onclick="resetFuFilters()">Reset</button>':''}</div>
<div class="table-wrap"><table class="list" id="fuTable"><thead><tr><th>Customer &amp; contact</th><th>Quote reference</th><th>${fuCanSeeAll()?'Salesperson':'Prepared by'}</th><th>Value</th><th>Stage</th><th>Next follow-up</th><th></th></tr></thead><tbody>${rows.map(fuRow).join('')||`<tr><td colspan="7" class="empty">${find?'No follow-ups match your search.':'No follow-ups here.'}</td></tr>`}</tbody></table></div></div>`;
}
