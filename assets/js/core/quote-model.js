/* KNZ Quotations · Quotation rules shared by every page: item groups and options, validation, VAT and totals, numbering and default terms. */
function normalizeQuote(q){
 if(q.status==='Negotiation')q.status='Follow-up';/* The former Negotiation stage is part of Follow-up. */
 q.items=(q.items||[]).map((i,n)=>{let legacy=String(i.label||i.displayItemNo||'').match(/^(\d+)([A-Za-z]*)\.?$/),rawNum=i.itemNumber??legacy?.[1];i.id=i.id||uid();i.category=['service','documentation','material_novat'].includes(i.category)?i.category:'material';i.itemNumber=(rawNum!==''&&rawNum!=null&&Number.isFinite(Number(rawNum)))?Number(rawNum):n+1;i.optionCode=String(i.optionCode??legacy?.[2]??'').trim().toUpperCase()||null;i.quantity=Number(i.quantity??i.qty??0);let blankPrice=i.price==='';i.unitPrice=Number(i.unitPrice??i.price??0);i.qty=i.quantity;i.price=blankPrice?'':i.unitPrice;i.label=String(i.itemNumber)+(i.optionCode||'');i.displayItemNo=i.label+'.';i.isSelectedOption=!!i.isSelectedOption;return i});
 if(!q.optionSchemaVersion){if(q.pricingMode==='options'&&q.quoteNote){q.optionNoteOverride=q.quoteNote.trim().replace(/^Note:\s*/i,'')===generatedOptionNote(q)?'':q.quoteNote;q.quoteNote=''}q.optionSchemaVersion=1}
 q.pricingMode=multiGroups(q).length>0?'options':'standard';q.number=q.number||q.quoteRef;q.currency=(m=>Object.keys(m).find(k=>m[k]===q.currency))(currencyMap())||Object.keys(CURRENCIES).find(k=>CURRENCIES[k]===q.currency)||q.currency||'AED';return q;
}
function itemGroups(q){let groups=new Map();for(const i of (q.items||[]).filter(isMaterial)){let key=Number(i.itemNumber??String(i.label||'').match(/^\d+/)?.[0]);if(!groups.has(key))groups.set(key,[]);groups.get(key).push(i)}return [...groups.entries()]}
function multiGroups(q){return itemGroups(q).filter(([n,rows])=>rows.length>1)}
function optionQuote(q){return multiGroups(q).length>0}
/* Alternative sets: when a quote has option groups AND other items (or several option groups), each set is
   one option from every group plus all standard items and all additional expenses, priced on its own.
   Set k takes the k-th option of each group (the last option when a group has fewer). Returns null when the
   quote is a plain standard quote, or only one item group with options and nothing else (one shared table).
   A common (non-alternative) product listed in q.optionExclude[k] is left out of set k only. The rows of a set are
   copies numbered 1, 2, 3, … in order (the option letter is kept); sourceLabel keeps the number used in the editor. */
function alternativeSets(q){let groups=multiGroups(q);if(!groups.length)return null;let multi=new Set(groups.map(g=>g[0])),mats=(q.items||[]).filter(isMaterial);if(groups.length===1&&!mats.some(i=>!multi.has(i.itemNumber)))return null;let n=Math.max(...groups.map(g=>g[1].length)),sets=[];for(let k=0;k<n;k++){let pick=new Set(groups.map(([,rows])=>rows[Math.min(k,rows.length-1)])),ex=optionExcludedAt(q,k),rows=mats.filter(i=>multi.has(i.itemNumber)?pick.has(i):!ex.has(i.id)).map((i,s)=>{let label=String(s+1)+(i.optionCode||'');return {...i,sourceLabel:i.label,itemNumber:s+1,label,displayItemNo:label+'.'}});sets.push({...q,items:[...rows,...q.items.filter(i=>!isMaterial(i))]})}return sets}
/* Common products of an option quote: material items that have no alternatives (one row in their item group). */
function commonProducts(q){let multi=new Set(multiGroups(q).map(g=>g[0]));return (q.items||[]).filter(i=>isMaterial(i)&&!multi.has(i.itemNumber))}
function optionExcludedAt(q,k){return new Set((q.optionExclude||[])[k]||[])}
function countWord(n){const small=['ZERO','ONE','TWO','THREE','FOUR','FIVE','SIX','SEVEN','EIGHT','NINE','TEN','ELEVEN','TWELVE','THIRTEEN','FOURTEEN','FIFTEEN','SIXTEEN','SEVENTEEN','EIGHTEEN','NINETEEN'];if(n<20)return small[n];if(n<100)return ['','','TWENTY','THIRTY','FORTY','FIFTY','SIXTY','SEVENTY','EIGHTY','NINETY'][Math.floor(n/10)]+(n%10?'-'+small[n%10]:'');return String(n)}
function generatedOptionNote(q){return multiGroups(q).map(([n,rows])=>`${countWord(rows.length)} options offered for item no. ${n}, please let us know which option do you prefer.`).join('\n')}
function displayedNote(q){if(optionQuote(q))return (q.optionNoteOverride||'').trim();return (q.quoteNote||'').trim()}
function validateGroupedQuote(q){normalizeQuote(q);if(!q.customerId)return 'Select a customer first.';if(!q.items.length)return 'Add at least one item.';for(const i of q.items){if(!isMaterial(i)){let d=plainText(i.description);if(!d)return 'Enter a description for each additional expense.';if(i.price===''&&!draftSave)return `Enter the amount for the additional expense "${d}".`;if(!Number.isFinite(i.unitPrice)||i.unitPrice<0)return 'Additional expense amounts must be 0 or more.';continue}if(!Number.isInteger(i.itemNumber)||i.itemNumber<1)return 'Base item numbers must be positive whole numbers.';if(i.optionCode&&!/^[A-Z]+$/.test(i.optionCode))return 'Option codes must contain letters only.';if(!Number.isFinite(Number(i.discount||0))||Number(i.discount||0)<0||Number(i.discount||0)>100)return 'Discount must be between 0 and 100%.';if(i.price===''&&!draftSave)return `Enter the unit price for item ${i.displayItemNo}`;if(i.nonStock&&!draftSave&&!plainText(i.description))return `Type the description for non-stock item ${i.displayItemNo}`;if(!Number.isFinite(i.quantity)||i.quantity<=0||!Number.isFinite(i.unitPrice)||i.unitPrice<0)return 'Every row needs a positive quantity and a valid unit price.'}for(const[n,rows]of multiGroups(q)){if(rows.some(i=>!i.optionCode))return `Give each option for item ${n} a letter, such as A or B.`;if(new Set(rows.map(i=>i.optionCode)).size!==rows.length)return `Option codes for item ${n} must be unique.`}return ''}
/* A quotation cannot become Lost without a reason. Quotations marked Lost before this rule stay editable until a reason is entered.
   The server applies the same rule in Repository::saveQuote. */
const LOST_REASON_ERROR='Enter the reason this quotation was lost.';
function lostReasonMissing(q,stored){return q.status==='Lost'&&!String(q.lostReason||'').trim()&&!(stored?.status==='Lost'&&!String(stored.lostReason||'').trim())}
function snapshotEntry(q){const snapshot=structuredClone(q);delete snapshot.history;return {revision:q.revision,savedAt:new Date().toISOString(),total:optionQuote(q)?null:totals(q).total,currency:currency(q),pricingMode:optionQuote(q)?'options':'standard',snapshot}}
function showVat(q){return q.showVat!==false&&q.showVat!=='no'}
function lineAmount(i){return Number(i.quantity??i.qty??0)*Number(i.unitPrice??i.price??0)}
function quoteAmount(q){return optionQuote(q)?currency(q)+' · Options only':currency(q)+' '+money(totals(q).total)}
function amountSummary(quotes){let amounts={},options=0;for(const q of quotes){if(optionQuote(q)){options++;continue}let code=currency(q);amounts[code]=(amounts[code]||0)+totals(q).total}let parts=Object.entries(amounts).map(([code,n])=>code+' '+money(n));if(options)parts.push(options+' option quote'+(options===1?'':'s'));return parts.join(' · ')||'—'}
function printDate(value){if(!/^\d{4}-\d{2}-\d{2}$/.test(value||''))return value||'';return new Intl.DateTimeFormat('en-GB',{day:'numeric',month:'long',year:'numeric',timeZone:'UTC'}).format(new Date(value+'T12:00:00Z')).replace(/^([0-9]+)/,d=>d+((+d%100>=11&&+d%100<=13)?'th':({1:'st',2:'nd',3:'rd'}[+d%10]||'th')))}
function isMaterial(i){return !['service','documentation'].includes(i.category)}
function isTaxable(i){return isMaterial(i)&&i.category!=='material_novat'}
function netLineAmount(i){return Math.round(lineAmount(i)*(1-(Number(i.discount)||0)/100)*100)/100}
function roundMoney(v){return Math.round((v+Number.EPSILON)*100)/100}
function effectiveRemarks(q){return String(q.remarks||'').trim()}
function extraChargeRows(q){return q.items.filter(i=>!isMaterial(i)).map(i=>`<tr class="service-charge-row"><td colspan="4" class="num">${esc((plainText(i.description)||'Additional expense').toUpperCase())}</td><td class="num">${money(netLineAmount(i))}</td></tr>`).join('')}
function totals(q){if(optionQuote(q))return {subtotal:null,discount:null,materialSubtotal:null,serviceSubtotal:null,taxableSubtotal:null,vat:null,total:null};let subtotal=roundMoney(q.items.reduce((a,i)=>a+lineAmount(i),0)),materialSubtotal=roundMoney(q.items.filter(isMaterial).reduce((a,i)=>a+netLineAmount(i),0)),serviceSubtotal=roundMoney(q.items.filter(i=>!isMaterial(i)).reduce((a,i)=>a+netLineAmount(i),0)),discount=roundMoney(subtotal-materialSubtotal-serviceSubtotal),taxableSubtotal=roundMoney(q.items.filter(isTaxable).reduce((a,i)=>a+netLineAmount(i),0)),vat=showVat(q)?roundMoney(taxableSubtotal*(Number(q.vat)||0)/100):0;return {subtotal,discount,materialSubtotal,serviceSubtotal,taxableSubtotal,vat,total:roundMoney(materialSubtotal+serviceSubtotal+vat)}}
function quoteNumber(){return `${String(data.settings.prefix||'').replace(/\s+/g,'')}/${data.settings.next}/${String(new Date().getFullYear()).slice(-2)}`}
/* True for a number made by quoteNumber() (this prefix / sequence / year), false for one typed by hand. */
function isAutoNumber(n){let p=String(data.settings.prefix||'').replace(/\s+/g,'')+'/';return String(n||'').startsWith(p)&&/^\d+\/\d{2}$/.test(String(n).slice(p.length))}
function baseRef(n){return String(n||'').replace(/\s*\/\s*R\d+\s*$/i,'')}
const DEFAULT_INCOTERMS='EXW, AJMAN, U.A.E.';
function applyTermDefaults(q){if(!q)return q;if(!String(q.delivery||'').trim())q.delivery=DEFAULT_INCOTERMS;let d=String(q.destination||'').trim();if(!d||d.toUpperCase()==='UAE')q.destination=DEFAULT_INCOTERMS;return q}
function preparedName(q){let o=q&&q.createdBy;if(o&&o!==myId()){let n=personName(o);if(n&&n!=='Unassigned'&&n!=='Former user')return n}return BOOT.user?.name||''}
function renumberItems(q){let map=new Map();(q.items||[]).filter(isMaterial).forEach(i=>{let k=String(i.itemNumber??'');if(!map.has(k))map.set(k,map.size+1);i.itemNumber=map.get(k)});return q}

/* Currency master from Settings ("CODE|Name" per line); falls back to the built-in list. */
function currencyMap(){let m={};String(data?.settings?.currencies??"").split(/\r?\n/).forEach(l=>{let p=l.split("|"),c=String(p[0]||"").trim().toUpperCase();if(c&&!m[c])m[c]=p.slice(1).join("|").trim()||c});return Object.keys(m).length?m:{...CURRENCIES}}

/* Per-option terms & remarks: q.optionTerms[k] holds the remarks and terms of alternative k (Option 1, 2, … when the
   quote prints one table per alternative; Option 1A, 1B, … when it prints one shared table). A blank field means the
   option uses the general term of the quotation. */
const OPTION_TERM_FIELDS=[['remarks','Notes'],['delivery','Incoterms'],['availability','Availability'],['validity','Quote Validity'],['payment','Payment Terms']];
function optionAlternatives(q){let sets=alternativeSets(q);if(sets)return sets.map((s,k)=>({label:'Option '+(k+1),items:s.items.filter(isMaterial).map(i=>i.sourceLabel||i.label).join(', '),rows:s.items.filter(isMaterial)}));let g=multiGroups(q);if(g.length===1)return g[0][1].map(i=>({label:'Option '+i.label,items:i.label,rows:[i]}));return []}
function optionTermsAt(q,k){let t=(q.optionTerms||[])[k]||{},out={};for(const[key]of OPTION_TERM_FIELDS){let v=String(t[key]||'').trim();if(v)out[key]=v}return out}
/* Which alternative the selected options of a finalized quote/order correspond to (-1 when the selection mixes alternatives). */
function selectedAlternative(q){let groups=multiGroups(q);if(!groups.length)return -1;let idx=groups.map(([,rows])=>rows.findIndex(i=>i.isSelectedOption));if(idx.some(i=>i<0))return -1;if(!alternativeSets(q))return groups.length===1?idx[0]:-1;let n=Math.max(...groups.map(g=>g[1].length));for(let k=0;k<n;k++)if(groups.every(([,rows],g)=>idx[g]===Math.min(k,rows.length-1)))return k;return -1}
