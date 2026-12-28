/* KNZ Quotations · Page addresses. Every page has its own #address, so refresh, Back / Forward and bookmarks open the same page.
   #dashboard #quotations #customers #products #prodhistory #followups #reports #users #settings
   #quote/<id> (editor) · #quote/new · #preview/<id> (quotation PDF preview) · #order/<id> (order preview)
   render() calls syncRoute() after drawing a page; the address never reaches the server. */
const ROUTE_PAGES=['dashboard','quotations','customers','products','prodhistory','followups','reports','users','settings'];
let routing=false,routedPage=null;
function routeFor(p){let id=x=>encodeURIComponent(x);if(p==='editor')return editId?'quote/'+id(editId):'quote/new';if(p==='preview')return editId?'preview/'+id(editId):'quotations';if(p==='orderpreview')return working?.id?'order/'+id(working.id):'quotations';return ROUTE_PAGES.includes(p)?p:''}
function routeUrl(h){return h?'#'+h:location.pathname+location.search}
/* Keep the address and tab title in step with the page on screen. A new page adds a history entry; a change within the same page (a new quotation that gets saved, a duplicate) replaces it. */
function syncRoute(){let h=routeFor(page),same=page===routedPage;routedPage=page;let doc=['editor','preview','orderpreview'].includes(page)&&working?.number;document.title=(doc?working.number:$('#crumb').textContent||'Workspace')+' · KNZ Quotations';if(routing||location.hash.replace(/^#/,'')===h)return;(same?history.replaceState:history.pushState).call(history,null,'',routeUrl(h))}
/* Open the page an address names. Returns false when the address names nothing (then the caller opens the home page). */
function openRoute(hash){let [name,raw]=String(hash||'').replace(/^#\/?/,'').split('/'),id='',bad=false;try{id=decodeURIComponent(raw||'')}catch{bad=true}
 if(name==='quote'){if(bad){notify('This quotation no longer exists.');nav('quotations');return true}if(!id||id==='new'){newQuote();return 'later'}if(!data.quotes.some(q=>q.id===id)){notify('This quotation no longer exists.');nav('quotations');return true}openQuote(id);return true}
 if(name==='preview'){if(!data.quotes.some(q=>q.id===id)){notify('This quotation no longer exists.');nav('quotations');return true}openPreview(id);return true}
 if(name==='order'){if(!(data.orders||[]).some(o=>o.id===id)){notify('This order no longer exists.');nav('orders');return true}openOrder(id);return true}
 if(ROUTE_PAGES.includes(name)){nav(name);return true}
 return false}
/* After following an address, show the address of the page that actually opened (for example the home page when access was refused). */
function followRoute(hash){routing=true;let r;try{r=openRoute(hash);if(!r)nav(homePage())}finally{routing=false}if(r==='later')return;routedPage=page;let h=routeFor(page);if(location.hash.replace(/^#/,'')!==h)history.replaceState(null,'',routeUrl(h))}
/* Unsaved work in the quotation editor: a saved quotation that differs from the stored copy, or a new one with a customer or item details filled in. */
/* The editor reformats older text as soon as it opens (capitals, cleaned descriptions). editorOpened remembers that opening state, so only what the user changes counts as unsaved work.
   Follow-up date, version and log are left out because they can change on the stored copy while the editor is open. */
let editorOpened=null;
function editorSig(q){let {_v,log,followUpDate,...rest}=q;return JSON.stringify(rest)}
function markEditorOpened(){let saved=data.quotes.find(x=>x.id===editId);if(page!=='editor'||!working||!saved)return;syncEditor();editorOpened={id:editId,saved:editorSig(saved),working:editorSig(working)}}
function sameAsOpened(saved){let o=editorOpened;return !!o&&o.id===saved.id&&o.saved===editorSig(saved)&&o.working===editorSig(working)&&(saved.followUpDate||'')===(working.followUpDate||'')}
function editorHasChanges(){if(page!=='editor'||!working||quoteViewOnly)return false;syncEditor();let saved=editId&&data.quotes.find(x=>x.id===editId);if(!saved)return !!(working.customerId||String(working.enquiry||'').trim()||String(working.remarks||'').trim()||String(working.quoteNote||'').trim()||working.items.some(i=>i.productId||String(i.description||'').trim()||Number(i.unitPrice||i.price)));return JSON.stringify(saved)!==JSON.stringify(working)&&!sameAsOpened(saved)}
window.addEventListener('popstate',()=>{if(editorHasChanges()&&!confirm('Discard the changes to this quotation?')){history.pushState(null,'',routeUrl(routeFor('editor')));return}followRoute(location.hash)});
window.addEventListener('beforeunload',e=>{if(editorHasChanges()){e.preventDefault();e.returnValue=''}});
