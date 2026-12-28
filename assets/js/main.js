/* KNZ Quotations · Start-up: prepare the loaded records, wire the sidebar and open the first page. Loaded last. */
data.orders=Array.isArray(data.orders)?data.orders:[];
data.quotes.forEach(normalizeQuote);
synced=structuredClone(data);
{let u=document.querySelector('.user'),menu=$('#userMenu');let nm=String(BOOT.user.name||'').trim(),roleLabel=me().roleName||BOOT.user.role,ini=(nm.split(/\s+/).map(w=>w[0]).join('').slice(0,2)||'KN').toUpperCase();u.title='Signed in as '+nm+' ('+roleLabel+')';u.querySelector('span').innerHTML=`<b>${esc(nm)}</b><small>${esc(roleLabel)}</small>`;u.querySelector('.avatar').textContent=ini;{let su=document.querySelector('.side-user');if(su){su.querySelector('.side-avatar').textContent=ini;su.querySelector('.side-who').innerHTML=`<b>${esc(nm)}</b><small>${esc(roleLabel)}</small>`;su.querySelector('.side-out').onclick=signOut}}if(menu){menu.innerHTML=`<div class="user-menu-head"><b>${esc(nm)}</b><small>${esc(BOOT.user.email||roleLabel)}</small></div><a role="menuitem" href="login.php?change=1">Change password</a><button type="button" role="menuitem" class="danger" id="userMenuSignOut">Sign out</button>`;$('#userMenuSignOut').onclick=()=>{closeUserMenu();signOut()};u.onclick=()=>{let open=menu.hidden;menu.hidden=!open;u.setAttribute('aria-expanded',String(open));if(open)menu.querySelector('a,button')?.focus()}}else u.onclick=signOut}
function closeUserMenu(){let m=$('#userMenu'),u=$('#userTrigger');if(m)m.hidden=true;if(u)u.setAttribute('aria-expanded','false')}
document.addEventListener('mousedown',e=>{if(!e.target.closest('#userWrap'))closeUserMenu()});
document.addEventListener('keydown',e=>{if(e.key==='Escape'&&$('#userMenu')&&!$('#userMenu').hidden){closeUserMenu();$('#userTrigger')?.focus()}});
document.querySelectorAll('.nav').forEach(b=>b.onclick=()=>{if(typeof editorHasChanges==='function'&&editorHasChanges()&&!confirm('Discard the changes to this quotation?'))return;b.dataset.page==='quotations'?showOpenQuotes():nav(b.dataset.page)});
/* Open the page in the address (#customers, #quote/<id>…), otherwise the first page this account may use. */
if(location.hash)followRoute(location.hash);
else if(pageAllowed('dashboard')){routing=true;try{render()}finally{routing=false}history.replaceState(null,'',routeUrl(routeFor(page)))}
else followRoute('');
