/**
 * KNZ Quotations - end-to-end browser tests.
 *
 * Do not run this file directly: use tests/run.sh, which serves a temporary copy of the
 * app and points it at a disposable database. The suite installs the app through the
 * real installer, then exercises every workflow and the security controls.
 */
const {chromium}=require('playwright');
const fs=require('fs'),os=require('os'),path=require('path');
const {execFileSync}=require('child_process');
const NEW=process.env.KNZ_URL,WORK=process.env.KNZ_WORK;
if(!NEW||!WORK){console.error('Run tests/run.sh instead of this file.');process.exit(2)}
const DB={host:process.env.KNZ_TEST_DB_HOST||'127.0.0.1',name:process.env.KNZ_TEST_DB_NAME||'knz_test',user:process.env.KNZ_TEST_DB_USER||'root',pass:process.env.KNZ_TEST_DB_PASS||''};
const ADMIN={name:'Test Admin',email:'owner@knz.test',pass:'Str0ng-Pass!word'};
const db=(mode,sql)=>{let out=execFileSync('php',[path.join(__dirname,'db.php'),mode,sql||''],{encoding:'utf8'});return out?JSON.parse(out):null};
const tmpDir=fs.mkdtempSync(path.join(os.tmpdir(),'knz-e2e-'));
let fails=0,passes=0;const ok=(c,m)=>{console.log((c?'PASS ':'FAIL ')+m);c?passes++:fails++};
/* Messages ("toasts") of the action just taken. Waits for a new (not yet read) message: up to 5 s for one containing the expected text, else up to 3 s for any.
   Server round trips are slower on CI than locally. Returns every message on screen and marks them read. */
const freshToasts=p=>p.evaluate(()=>document.querySelectorAll('.toast').forEach(x=>x.dataset.read='1'));
const toast=async(p,expect)=>{if(expect)await p.waitForFunction(x=>[...document.querySelectorAll('.toast:not([data-read])')].some(t=>t.textContent.includes(x)),expect,{timeout:5000}).catch(()=>{});else await p.waitForSelector('.toast:not([data-read])',{timeout:3000}).catch(()=>{});await p.waitForTimeout(80);return p.evaluate(()=>{let t=[...document.querySelectorAll('.toast')];t.forEach(x=>x.dataset.read='1');return t.map(x=>x.textContent).join(' | ')})};
const install=async(p,over={})=>{let v={db_host:DB.host,db_name:DB.name,db_user:DB.user,db_pass:DB.pass,admin_name:ADMIN.name,admin_email:ADMIN.email,admin_pass:ADMIN.pass,admin_confirm:ADMIN.pass,...over};await p.evaluate(()=>document.querySelectorAll('input').forEach(i=>i.removeAttribute('minlength')));for(const[k,val]of Object.entries(v))await p.fill('#'+k,val);await p.click('button.primary');await p.waitForLoadState()};
const installError=async p=>(await p.locator('.auth-error').allTextContents()).join(' | ');
(async()=>{
 const b=await chromium.launch();
 const ctx=await b.newContext({viewport:{width:1440,height:900},acceptDownloads:true});
 const p=await ctx.newPage();const errs=[];p.on('pageerror',e=>errs.push(e.message));
 let dialogs=[];p.on('dialog',d=>{dialogs.push(d.message());d.accept()});
 // ---- one-time installer
 await p.goto(NEW);ok(p.url().endsWith('/install/'),'fresh site opens the installer');
 ok((await ctx.request.get(NEW+'api/data.php')).status()===503,'API unavailable before installation');
 await install(p,{db_pass:DB.pass+'-wrong'});ok((await installError(p)).includes('MySQL rejected'),'installer rejects wrong database password');
 await install(p,{admin_pass:'short',admin_confirm:'short'});ok((await installError(p)).includes('at least'),'installer rejects weak admin password');
 await install(p,{admin_confirm:'Different-Pass-99'});ok((await installError(p)).includes('do not match'),'installer rejects mismatched passwords');
 ok(!fs.existsSync(path.join(WORK,'storage/config.php')),'failed attempts write no configuration');
 await install(p);ok(p.url().endsWith('login.php'),'installer completes and opens sign-in');
 ok(fs.existsSync(path.join(WORK,'storage/config.php'))&&fs.existsSync(path.join(WORK,'storage/installed.lock')),'configuration and lock written');
 await p.goto(NEW+'install/');ok(!p.url().includes('/install'),'installer is locked after installation');
 ok((await ctx.request.post(NEW+'install/',{form:{db_host:DB.host,db_name:DB.name,db_user:DB.user,db_pass:DB.pass,admin_name:'X',admin_email:'evil@knz.test',admin_pass:'Evil-Pass-12345',admin_confirm:'Evil-Pass-12345'},maxRedirects:0})).status()===302&&db('query',"SELECT COUNT(*) n FROM knz_users")[0].n==1,'posting to the locked installer changes nothing');
 // ---- sign-in
 await p.goto(NEW);ok(p.url().endsWith('login.php'),'unauthenticated -> login');
 
 await p.fill('#email',ADMIN.email);await p.fill('#password','wrong-password1');await p.click('button[type=submit]');
 ok((await p.locator('.auth-error').textContent()).includes('incorrect'),'wrong password rejected');
 await p.fill('#password',ADMIN.pass);await p.click('button[type=submit]');await p.waitForSelector('.overview-hero');
 ok(true,'admin login');
 // ---- every page renders
 for(const[pg,title] of [['dashboard','Quotation overview'],['quotations','Quotations'],['customers','Customers'],['products','Product catalogue'],['users','User management'],['settings','Settings']]){await p.evaluate(x=>nav(x),pg);ok((await p.locator('#content h1').first().textContent())===title,'page renders: '+pg)}
 await p.evaluate(()=>openQuote('q1'));ok(await p.locator('.item').count()===4,'editor opens the seeded quotation with 4 items');
 await p.evaluate(()=>showAllQuotes());await p.waitForTimeout(400);await p.evaluate(()=>{let q=structuredClone(data.quotes[0]);q.id='rev-e2e';q.number='RT / 04 / REV / 26 / R2';q.revision=2;q.history=[{revision:1,savedAt:new Date().toISOString(),total:0}];data.quotes.push(q);render()});{let t=await p.evaluate(()=>{let r=[...document.querySelectorAll('table.list tbody tr')].find(r=>r.textContent.includes('RT / 04 / REV / 26'));return r?r.children[2].textContent.replace(/\s+/g,' '):'(row not found; page='+page+'; rows='+document.querySelectorAll('table.list tbody tr').length+')'});ok(t.includes('RT / 04 / REV / 26')&&!t.includes('/ R2')&&/R2/.test(t)&&!t.includes('earlier'),'list shows the plain reference with R2 and no earlier link: '+t)}await p.evaluate(()=>{data.quotes=data.quotes.filter(q=>q.id!=='rev-e2e');render()});await p.evaluate(()=>{showAllQuotes();nav('quotations')});{{let labels=await p.locator('table.list tbody [title^="Revision "]').allTextContents();ok(labels.length>0&&labels.every(t=>/^R\d+/.test(t.trim())),"quotation list shows revisions as R1, R2…")}let row=p.locator('table.list tbody tr').filter({has:p.locator('.link')}).first();await row.locator('td').nth(1).locator('.link').click();await p.waitForTimeout(200);ok(await p.locator('#openQYes').count()===0&&await p.locator('.item').count()>0,'clicking a customer opens the quotation directly, without a question')}
 await p.evaluate(()=>openPreview('q1'));{let paper=await p.locator('.paper-wrap .paper').textContent();ok(paper.includes('4,874.00')&&paper.includes('102,354.00'),'PDF preview totals: 97,480.00 + 5% VAT 4,874.00 = 102,354.00')}
 // ---- customers
 await p.evaluate(()=>nav('customers'));await p.click('text=＋ Add customer');await p.fill('#customerCompany','Test & <b>Co</b> LLC');await p.fill('#customerContact','Ms. Tester');await p.fill('#customerEmail','t@example.com');await p.click('text=Save customer');
 {let miss,missing=()=>p.evaluate(()=>[...document.querySelectorAll('#customerForm :invalid')].map(e=>e.id).join());
 miss=await missing();ok(miss==='customerAddress,customerPhone,customerTrn,customerPaymentTerms','new customer: every field is mandatory: '+miss);
 await p.click('text=＋ Add secondary contact');miss=await missing();ok(miss.includes('customerContact2,customerEmail2,customerPhone2'),'an added secondary contact must be complete');
 await p.click('[aria-label="Remove secondary contact"]');miss=await missing();ok(!miss.includes('2'),'a removed secondary contact is not required');}
 await p.fill('#customerPhone','+971500000000');await p.fill('#customerTrn','100123456700003');await p.selectOption('#customerPaymentTerms',{index:1});
 await p.fill('#customerAddress','   ');await p.click('text=Save customer');ok(await p.evaluate(()=>!!document.querySelector('#customerAddress:invalid')&&!data.customers.some(c=>c.company.startsWith('Test &'))),'new customer: spaces do not count as filled in');
 await p.fill('#customerAddress','Dubai, UAE');await p.click('text=Save customer');
 ok((await toast(p,'Customer added')).includes('Customer added'),'customer added');
 {let req=await p.evaluate(()=>{let ids=()=>[...document.querySelectorAll('#customerForm [required]')].map(e=>e.id).join(),c=data.customers.find(c=>c.company.startsWith('Test &'));editCustomer(c.id);let plain=ids();closeUserForm();c.contact2='Second';editCustomer(c.id);let second=ids();closeUserForm();c.contact2='';return {plain,second}});
 ok(req.plain==='customerCompany,customerAddress,customerContact,customerEmail,customerPhone,customerTrn,customerPaymentTerms','editing a customer: every field is mandatory: '+req.plain);
 ok(req.second.includes('customerContact2,customerEmail2,customerPhone2'),'editing a customer: an existing secondary contact must be complete')}
 // ---- products
 await p.evaluate(()=>nav('products'));await p.click('text=＋ Add product');await p.fill('#productCode','TST-001');await p.fill('#productName','Test Product');await p.click('text=Save product');
 ok((await toast(p,'Product added')).includes('TST-001')&&await p.locator('.success-modal').count()===0,'product added shows toast without blocking popup');
 await p.click('text=＋ Add product');await p.fill('#productCode','tst-001');await p.fill('#productName','Dup');await p.click('text=Save product');
 ok((await p.locator('#productError').textContent()).includes('already exists'),'duplicate product code blocked');await p.evaluate(()=>closeUserForm());
 // ---- the PDF library: a real A4 PDF, long quotations over several pages, new versions reach the browser
 await p.evaluate(()=>openPreview('q1'));{const before=await p.evaluate(()=>JSON.stringify(working)),outside=[],seen=r=>{if(!r.url().startsWith(NEW)&&!/^(data|blob):/.test(r.url()))outside.push(r.url())};p.on('request',seen);
  const make=n=>p.evaluate(async n=>{let q=working,base=q.items.find(isMaterial);if(n)q.items=Array.from({length:n},(_,k)=>({...base,id:'pdf'+k,itemNumber:k+1}));let f=await makeQuotePdf(q),t=new TextDecoder('latin1').decode(await f.arrayBuffer());return {name:f.name,type:f.type,size:f.size,head:t.slice(0,5),pages:(t.match(/\/Type\s*\/Page\b/g)||[]).length,box:(t.match(/\/MediaBox\s*\[([^\]]+)\]/)||[])[1]}},n);
  const one=await make(0),many=await make(45);p.off('request',seen);await p.evaluate(b=>{working=JSON.parse(b)},before);
  ok(one.head==='%PDF-'&&one.type==='application/pdf'&&one.name.endsWith('.pdf')&&one.size>20000&&one.pages>=1&&/^0 0 595\.\d+ 841\.\d+/.test(one.box.trim()),'quotation PDF is a real A4 PDF: '+JSON.stringify(one));
  ok(many.pages>one.pages&&many.pages>=3,'a 45-item quotation runs over several PDF pages: '+many.pages);ok(!outside.length,'making a PDF contacts no other site '+outside.join(' '));
  const lib=await p.evaluate(()=>[BOOT.pdfLib,!!document.querySelector('script[src="'+BOOT.pdfLib+'"]')]);ok(/html2pdf\.bundle\.min\.js\?v=\d+$/.test(lib[0])&&lib[1],'the PDF library address changes with the file: '+lib[0])}
 // ---- product data sheets (PDF): upload, stream, validation, attach to a quotation, remove
 {const sheetDir=path.join(WORK,'storage','datasheets'),sheets=()=>fs.existsSync(sheetDir)?fs.readdirSync(sheetDir).filter(f=>f.endsWith('.pdf')):[];
  const goodPdf=path.join(tmpDir,'TST-001 datasheet.pdf'),fakePdf=path.join(tmpDir,'fake.pdf');fs.writeFileSync(goodPdf,'%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n');fs.writeFileSync(fakePdf,'this is not a pdf');
  const tst=await p.evaluate(()=>data.products.find(x=>x.code==='TST-001').id);
  const editTst=async()=>{await p.evaluate(()=>nav('products'));await p.evaluate(id=>editProduct(id),tst);await p.waitForSelector('#productSheet')};
  await editTst();ok(await p.locator('#productSheet >> text=Upload data sheet').count()===1,'product form offers a data sheet upload');
  await p.setInputFiles('#productSheetFile',goodPdf);ok((await p.locator('#productSheet').textContent()).includes('uploads when you save'),'chosen data sheet waits for Save product');
  await p.click('text=Save product');await p.waitForFunction(id=>!!data.products.find(x=>x.id===id).datasheet,tst,{timeout:5000}).catch(()=>{});
  let meta=await p.evaluate(id=>data.products.find(x=>x.id===id).datasheet,tst),row=db('query',`SELECT datasheet_file f,datasheet_name n,datasheet_size s FROM knz_products WHERE id='${tst}'`)[0];
  ok(meta&&meta.name==='TST-001 datasheet.pdf'&&row.n==='TST-001 datasheet.pdf'&&Number(row.s)===fs.statSync(goodPdf).size&&/^[a-f0-9]{32}\.pdf$/.test(row.f)&&sheets().length===1,'data sheet stored with the product: '+JSON.stringify(row));
  ok(await p.locator('#productsBody tr',{hasText:'TST-001'}).locator('.sheet-badge').getAttribute('href')===`api/datasheet.php?id=${encodeURIComponent(tst)}`,'product list PDF badge opens the data sheet');ok(/Material status\s*Data sheet\s*Video link/i.test(await p.locator('#productsTable thead').textContent()),'product list has Data sheet and Video link columns after Material status');
  await p.locator('#productsBody tr',{hasText:'TST-001'}).locator('text=Share').click();await p.waitForSelector('.share-modal');ok((await p.locator('.share-modal').textContent()).includes('TST-001 datasheet.pdf')&&await p.locator('.share-modal a[href$="download=1"]').count()===1,'catalogue Share offers the data sheet');
  ok(await p.evaluate(async id=>{let f=await shareSheetFile(data.products.find(x=>x.id===id));return f.type==='application/pdf'&&f.size>0},tst),'Share loads the data sheet as a PDF file');await p.evaluate(()=>closeUserForm());
  let got=await ctx.request.get(NEW+'api/datasheet.php?id='+tst);ok(got.status()===200&&got.headers()['content-type']==='application/pdf'&&(await got.text()).startsWith('%PDF-'),'signed-in user downloads the data sheet');
  ok((await ctx.request.get(NEW+'api/datasheet.php?id=nosuchproduct')).status()===404,'unknown product has no data sheet (404)');
  ok(!JSON.stringify(await (await ctx.request.get(NEW+'api/data.php')).json()).includes(row.f),'stored file name is never sent to the browser');
  let up=(file,extra={})=>p.evaluate(async([id,name,body,extra])=>{let fd=new FormData();fd.append('id',id);if(body!==null)fd.append('file',new File([body],name,{type:'application/pdf'}));for(const k in extra)fd.append(k,extra[k]);let h={'X-CSRF-Token':extra.noCsrf?'':BOOT.csrf};let r=await fetch('api/datasheet.php',{method:'POST',headers:h,body:fd});return {s:r.status,b:await r.json().catch(()=>({}))}},[tst,file?path.basename(file):'',file?fs.readFileSync(file,'utf8'):null,extra]);
  let r=await up(fakePdf);ok(r.s===422&&r.b.error.includes('PDF')&&sheets().length===1,'a file that is not a PDF is refused: '+r.b.error);
  r=await up(goodPdf,{noCsrf:1});ok(r.s===403&&r.b.code==='csrf','upload without the security token is refused');
  r=await p.evaluate(async()=>{let fd=new FormData();fd.append('id','not-saved-yet');fd.append('file',new File(['%PDF-1.4 x'],'x.pdf'));let r=await fetch('api/datasheet.php',{method:'POST',headers:{'X-CSRF-Token':BOOT.csrf},body:fd});return {s:r.status,b:await r.json()}});ok(r.s===422&&r.b.error.includes('Save the product'),'upload for an unsaved product is refused');
  // attach on a quotation line
  await p.evaluate(async()=>{await newQuote()});await p.fill('[data-pick]','tst-001');await p.locator('[data-pick]').press('Tab');await p.waitForTimeout(150);
  ok(await p.locator('.item-datasheet').count()===1&&(await p.locator('.item-datasheet').textContent()).includes('TST-001 datasheet.pdf'),'quotation line offers Attach data sheet for the product');
  ok(await p.evaluate(()=>quoteDatasheets(working).length)===1&&await p.isChecked('.item-datasheet input'),'data sheet is attached by default');
  await p.uncheck('.item-datasheet input');ok(await p.evaluate(()=>quoteDatasheets(working).length)===0,'unticking Attach data sheet leaves it out');
  await p.check('.item-datasheet input');ok(await p.evaluate(()=>working.items[0].attachDatasheet===true&&quoteDatasheets(working).length===1),'ticking Attach data sheet marks the line');
  let files=await p.evaluate(async()=>(await loadDatasheetFiles(working)).map(f=>[f.name,f.type,f.size]));ok(files.length===1&&files[0][0]==='TST-001 datasheet.pdf'&&files[0][1]==='application/pdf','send flow loads the attached data sheet: '+JSON.stringify(files));
  await p.evaluate(()=>{let i=working.items[0];addItem();let j=working.items.at(-1);j.productId=i.productId;j.attachDatasheet=true;render()});ok(await p.evaluate(()=>quoteDatasheets(working).length)===1,'the same data sheet is attached once per quotation');
  await p.evaluate(()=>{working=null;editId=null;nav('products')});
  // replace, then remove
  await editTst();await p.setInputFiles('#productSheetFile',goodPdf);await p.click('text=Save product');await p.waitForTimeout(800);
  let row2=db('query',`SELECT datasheet_file f FROM knz_products WHERE id='${tst}'`)[0];ok(row2.f!==row.f&&sheets().length===1&&sheets()[0]===row2.f,'replacing a data sheet deletes the old file');
  await editTst();await p.click('#productSheet >> text=Remove');await p.click('text=Save product');await p.waitForTimeout(800);
  ok(await p.evaluate(id=>!data.products.find(x=>x.id===id).datasheet,tst)&&db('query',`SELECT datasheet_file f FROM knz_products WHERE id='${tst}'`)[0].f===''&&sheets().length===0&&(await ctx.request.get(NEW+'api/datasheet.php?id='+tst)).status()===404,'removing the data sheet deletes the file');
  // a new product with a data sheet, then deleting the product deletes the file
  await p.click('text=＋ Add product');await p.fill('#productCode','DS-DEL');await p.fill('#productName','Data sheet delete test');await p.setInputFiles('#productSheetFile',goodPdf);await p.click('text=Save product');await toast(p,'Product added');
  let del=await p.evaluate(()=>data.products.find(x=>x.code==='DS-DEL'));ok(del&&del.datasheet&&sheets().length===1,'a new product saves its data sheet on the first save');
  await p.evaluate(id=>editProduct(id),del.id);await p.click('text=Delete product');await p.click('#delConfirmYes');await p.waitForTimeout(800);
  ok(Number(db('query',"SELECT COUNT(*) n FROM knz_products WHERE code='DS-DEL'")[0].n)===0&&sheets().length===0,'deleting a product deletes its data sheet file')}
 // ---- product video (YouTube link): validated in the form and on the server, shown in the list and on quotation lines
 {const tst=await p.evaluate(()=>data.products.find(x=>x.code==='TST-001').id),vid=()=>db('query',`SELECT video_url v FROM knz_products WHERE id='${tst}'`)[0].v;
  const editTst=async()=>{await p.evaluate(()=>nav('products'));await p.evaluate(id=>editProduct(id),tst);await p.waitForSelector('#productVideo')};
  await editTst();ok(await p.evaluate(()=>$('#productVideo').closest('.field').previousElementSibling.contains($('#productSheet'))),'product form has a YouTube link field below the data sheet');
  await p.fill('#productVideo','https://vimeo.com/123456');await p.click('text=Save product');await p.waitForTimeout(300);
  ok(await p.locator('#productVideo').count()===1&&vid()==='','a link that is not YouTube is refused in the form');await p.evaluate(()=>closeUserForm());
  await editTst();await p.fill('#productVideo','youtu.be/dQw4w9WgXcQ');ok(await p.locator('#productVideoOpen').isVisible(),'a valid link shows Open');await p.click('text=Save product');await p.waitForTimeout(800);
  ok(vid()==='https://youtu.be/dQw4w9WgXcQ'&&await p.evaluate(id=>data.products.find(x=>x.id===id).video,tst)==='https://youtu.be/dQw4w9WgXcQ','YouTube link saved with the product (https added): '+vid());
  ok(await p.locator('#productsBody tr',{hasText:'TST-001'}).locator('.video-badge').getAttribute('href')==='https://youtu.be/dQw4w9WgXcQ','product list links to the product video');
  let bad=await p.evaluate(async id=>{let x=data.products.find(p=>p.id===id),keep=x.video;x.video='https://evil.example/watch?v=dQw4w9WgXcQ';try{await save();return 'saved'}catch(e){x.video=keep;return 'refused'}},tst);await p.waitForTimeout(300);
  ok(bad==='refused'&&vid()==='https://youtu.be/dQw4w9WgXcQ','the server refuses a link that is not YouTube');
  await p.evaluate(async()=>{await newQuote()});await p.fill('[data-pick]','tst-001');await p.locator('[data-pick]').press('Tab');await p.waitForTimeout(150);
  ok(await p.locator('.item-video').getAttribute('href')==='https://youtu.be/dQw4w9WgXcQ','quotation line links to the product video');
  await p.evaluate(()=>{working=null;editId=null;nav('products')});
  {let r=p.locator('#productsBody tr',{hasText:'TST-001'});await r.locator('text=Share').click();await p.waitForSelector('.share-modal');
   ok((await p.locator('.share-modal').textContent()).includes('youtu.be/dQw4w9WgXcQ')&&decodeURIComponent(await p.locator('.share-modal a.whatsapp').getAttribute('href')).includes('https://youtu.be/dQw4w9WgXcQ'),'catalogue Share shows the video link with a WhatsApp share');
   await p.context().grantPermissions(['clipboard-read','clipboard-write']).catch(()=>{});await p.click('.share-modal >> text=Copy link');await p.waitForTimeout(200);
   ok((await p.locator('.toast').last().textContent()).includes('Video link copied'),'Copy link copies the video link');
   await p.evaluate(()=>closeUserForm())}
  await editTst();await p.fill('#productVideo','');await p.click('text=Save product');await p.waitForTimeout(800);
  ok(vid()===''&&await p.locator('#productsBody tr',{hasText:'TST-001'}).locator('.video-badge').count()===0,'clearing the field removes the video link')}
 // ---- new quotation
 await p.evaluate(()=>newQuote());const num=await p.inputValue('#number');ok(num==='RT/04/7144/26','new quote number '+num);
 await p.fill('#quoteCustomerSearch','Test & <b>Co</b> LLC');await p.locator('#custComboList .cust-combo-item').first().click();
 await p.fill('[data-pick]','zzz-no-such');await p.locator('[data-pick]').press('Tab');ok((await toast(p,'No single catalogue product')).includes('No single catalogue product')&&await p.inputValue('[data-key=productId]')==='','an unknown product code is rejected'); await p.fill('[data-pick]','tst-001');await p.locator('[data-pick]').press('Tab');await p.waitForTimeout(150);{let pid=await p.inputValue('[data-key=productId]');ok(pid!==''&&await p.inputValue('[data-pick]')==='TST-001 · Test Product','typing a product code picks the catalogue product')}ok(await p.evaluate(()=>document.activeElement?.dataset?.key)==='qty','Tab from the product box moves on to Quantity, not the top of the page');ok(await p.locator('[data-key=itemNumber]').count()===0&&await p.inputValue('[data-code]')==='TST-001','the line shows a Product code box instead of Item no.');await p.locator('[data-pick]').press('Shift+Tab');await p.waitForTimeout(100);ok(await p.evaluate(()=>document.activeElement?.dataset?.code)==='0','Shift+Tab from the product box goes back to Product code');await p.fill('[data-pick]','');await p.locator('[data-pick]').press('Tab');await p.waitForTimeout(150);ok(await p.inputValue('[data-key=productId]')===''&&await p.inputValue('[data-code]')==='','clearing the product box makes a custom line');await p.fill('[data-code]','tst-001');await p.locator('[data-code]').press('Tab');await p.waitForTimeout(150);ok(await p.inputValue('[data-pick]')==='TST-001 · Test Product'&&await p.evaluate(()=>document.activeElement?.dataset?.pick)==='0','typing a code in Product code picks the product and Tab moves on');ok(await p.inputValue('[data-key=price]')==='','choosing a catalogue product leaves the unit price empty');await p.fill('[data-key=price]','123.45');await p.locator('[data-key=price]').dispatchEvent('input');await p.fill('[data-key=qty]','3');await p.locator('[data-key=qty]').dispatchEvent('input');
 await p.fill('#enquiry','E2E enquiry');
 ok((await p.locator('#quoteTotals').textContent()).includes('388.87'),'totals 3 x 123.45 + 5% VAT = 388.87');
 await p.click('.heading >> text=Save draft');ok((await toast(p,'Draft saved')).includes('Draft saved'),'quotation saved as draft');
 await p.click('text=Save new revision');ok((await toast(p,'New revision saved')).includes('New revision saved'),'revision saved');
 await p.click('text=Print preview →');ok(await p.locator('.paper-wrap .paper').textContent().then(t=>t.includes('Test & <b>Co</b> LLC')&&t.includes('388.87')),'preview shows escaped customer + total');
 // ---- persistence across reload (MySQL)
 await p.goto(NEW);await p.waitForSelector('.overview-hero');
 let st=await p.evaluate(()=>({q:data.quotes.length,c:data.customers.length,p:data.products.length,next:data.settings.next,rev:data.quotes.at(-1).revision,hist:data.quotes.at(-1).history.length}));
 ok(st.q===7&&st.c===6&&st.p===10&&st.next===7145&&st.rev===2&&st.hist===1,'records persist after reload '+JSON.stringify(st));
 // ---- stage + follow-up
 const remark=async t=>{await p.fill('#followRemarkText',t);await p.click('#followRemark button[type=submit]')},lastLog=id=>JSON.parse(db('query',"SELECT payload v FROM knz_quotations WHERE id='"+id+"'")[0].v).log.at(-1);
 await p.evaluate(()=>showAllQuotes());await p.locator('.stage-select').first().selectOption('Won');ok((await toast(p,'Stage changed to Won')).includes('Stage changed to Won'),'stage change');
 // ---- Negotiation was merged into Follow-up
 {const nq=await p.evaluate(()=>data.quotes[0].id),was=await p.evaluate(()=>data.quotes[0].status);db('exec',`UPDATE knz_quotations SET status='Negotiation',payload=JSON_SET(payload,'$.status','Negotiation') WHERE id='${nq}'`);
  await p.evaluate(()=>refreshData());ok(await p.evaluate(id=>data.quotes.find(q=>q.id===id).status==='Follow-up'&&!pendingChanges(),nq),'an older Negotiation quotation opens as Follow-up');
  await p.evaluate(()=>nav('dashboard'));ok(await p.locator('.stage-strip .stage-tile').count()===5&&!(await p.locator('#content').textContent()).includes('Negotiation'),'the pipeline shows five stages without Negotiation');
  await p.evaluate(async id=>{data.quotes.find(q=>q.id===id).status='Negotiation';await saveToServer(true);await refreshData()},nq);ok(db('query',`SELECT status FROM knz_quotations WHERE id='${nq}'`)[0].status==='Follow-up','the server stores Negotiation as Follow-up');
  await p.evaluate(async([id,s])=>{data.quotes.find(q=>q.id===id).status=s;await saveToServer(true);showAllQuotes()},[nq,was]);}
 // ---- Lost needs a reason
 {const lq=await p.evaluate(()=>data.quotes.find(q=>!['Won','Lost'].includes(q.status)).id),was=await p.evaluate(id=>data.quotes.find(q=>q.id===id).status,lq),row=p.locator(`.stage-select[onchange*="'${lq}'"]`),stored=()=>JSON.parse(db('query',`SELECT payload FROM knz_quotations WHERE id='${lq}'`)[0].payload);
  await row.selectOption('Lost');await p.click('#lostCancel');ok(await row.inputValue()===was&&stored().status===was,'cancelling the Lost dialog keeps the stage');
  await row.selectOption('Lost');await p.fill('#lostReasonInput','   ');await p.click('#lostSave');ok((await p.locator('#lostError').textContent()).includes('Enter the reason')&&stored().status===was,'Lost without a reason is refused in the list');
  await p.fill('#lostReasonInput','Price <b>too</b> high');await p.click('#lostSave');await toast(p,'Stage changed to Lost');await p.evaluate(()=>serverQueue);let d=stored();ok(d.status==='Lost'&&d.lostReason==='Price <b>too</b> high'&&d.log.at(-1).detail.includes('lost reason: Price')&&await p.locator('.lost-reason').first().textContent()==='Price <b>too</b> high','Lost reason is saved, logged and shown in the list');
  await p.evaluate(([id,s])=>setQuoteStage(id,s),[lq,was]);await p.evaluate(()=>serverQueue);ok(stored().lostReason===undefined,'leaving Lost removes the reason');
  await freshToasts(p);let err=await p.evaluate(async id=>{data.quotes.find(q=>q.id===id).status='Lost';try{await saveToServer(true);return ''}catch(e){return e.message}},lq);ok(err.includes('Enter the reason')&&stored().status===was,'server refuses Lost without a reason');await p.waitForTimeout(100);
  await p.evaluate(id=>openQuote(id),lq);ok(!await p.locator('#lostReason').count(),'editor hides the reason for open stages');await p.selectOption('[data-q="status"]','Lost');await p.click('.quote-actions >> text="Save"');ok((await p.locator('.save-notice.error').textContent()).includes('Enter the reason')&&stored().status===was,'editor refuses Lost without a reason');
  await p.fill('#lostReason','Late delivery');await p.click('.quote-actions >> text="Save"');await p.waitForSelector('.saved-toast');ok(stored().status==='Lost'&&stored().lostReason==='Late delivery'&&!await p.evaluate(()=>editorHasChanges()),'editor saves Lost with a reason');
  db('exec',`UPDATE knz_quotations SET payload=JSON_REMOVE(payload,'$.lostReason') WHERE id='${lq}'`);await p.evaluate(async id=>{await refreshData();openQuote(id)},lq);ok(!await p.evaluate(()=>editorHasChanges()),'opening an older Lost quotation is not a change');await p.fill('#enquiry','Older lost');await p.click('.quote-actions >> text="Save"');await p.waitForFunction(()=>!savesRunning);await p.evaluate(()=>serverQueue);ok(stored().enquiry==='Older lost','an older Lost quotation without a reason can still be edited');
  await p.evaluate(([id,s])=>{showAllQuotes();setQuoteStage(id,s)},[lq,was]);await p.evaluate(()=>serverQueue);}
 await p.locator('.follow-date').first().fill('2027-01-15');await p.locator('.follow-date').first().dispatchEvent('change');
 {let id=await p.evaluate(()=>data.quotes.find(q=>q.number===document.querySelector('.follow-date').getAttribute('aria-label').replace('Next follow-up date for ','')).id),saved=()=>p.evaluate(i=>data.quotes.find(q=>q.id===i).followUpDate||'',id),before=await saved();
  await p.click('#followRemark button[type=submit]');await p.fill('#followRemarkText','   ');await p.click('#followRemark button[type=submit]');ok(await p.locator('#followRemark').isVisible()&&await saved()===before,'a follow-up date change is not saved without a remark');
  await p.click('#followRemark >> text=Cancel');ok(await saved()===before&&await p.locator('.follow-date').first().inputValue()===before,'cancelling the remark puts the date back');
  await p.locator('.follow-date').first().fill('2027-01-15');await p.locator('.follow-date').first().dispatchEvent('change');await remark('Asked to call <b>later</b>');await p.evaluate(()=>serverQueue);
  let e=lastLog(id);ok(e.action==='followup'&&e.remark==='Asked to call <b>later</b>'&&e.detail.includes('15/01/2027'),'the remark is stored in the activity log: '+JSON.stringify(e));
  ok(await p.evaluate(i=>!pendingChanges()&&!('followUpRemark' in data.quotes.find(q=>q.id===i)),id),'the remark is not kept on the quotation itself');
  await p.evaluate(i=>{activityOpen=true;openQuote(i)},id);ok(await p.locator('#activityLog .act-remark').first().textContent()==='RemarksAsked to call <b>later</b>'&&await p.locator('#activityLog .act-remark').first().evaluate(x=>getComputedStyle(x).backgroundColor)==='rgb(255, 244, 204)','the remark is highlighted in the activity log');
  await p.fill('#followUpDate','20-01-2027');await p.locator('#followUpDate').blur();ok(await p.locator('#followRemark').isVisible(),'the editor asks for a remark when the date changes');
  await p.evaluate(()=>autosaveQuote());ok(await saved()==='2027-01-15','autosave waits for the remark');
  await p.click('#followRemark >> text=Cancel');ok(await p.inputValue('#followUpDate')==='15-01-2027'&&!await p.evaluate(()=>editorHasChanges()),'cancelling in the editor puts the date back');
  await p.fill('#followUpDate','20-01-2027');await p.locator('#followUpDate').blur();await remark('Editor remark');await p.evaluate(()=>saveQuote(false));let log=JSON.parse(db('query',"SELECT payload v FROM knz_quotations WHERE id='"+id+"'")[0].v).log;
  ok(await saved()==='2027-01-20'&&log.some(x=>x.remark==='Editor remark')&&!await p.evaluate(()=>editorHasChanges()),'the editor saves the date with its remark');
  if(process.env.KNZ_SHOT){await p.locator('#activityLog').screenshot({path:process.env.KNZ_SHOT+'/log.png'});await p.evaluate(i=>{setFollowUpDate(i,'2027-02-01')},id);await p.screenshot({path:process.env.KNZ_SHOT+'/ask.png'});await p.click('#followRemark >> text=Cancel')}
  await p.evaluate(()=>{activityOpen=false;showAllQuotes()})}
 // ---- follow-up bell and reminder pop-ups
 const fu=await p.evaluate(async()=>{data.quotes.forEach(q=>{q.followUpDate='';if(q.status==='Won')q.status='Sent'});let [a,b,c,d]=data.quotes;a.followUpDate='2020-01-01';b.followUpDate='2020-01-02';c.followUpDate=today();d.followUpDate='2020-01-01';d.status='Won';await save();render();return [a.id,b.id,c.id]});
 const bell=()=>p.locator('#followCount').textContent(),fdate=id=>db('query',"SELECT follow_up_date f FROM knz_quotations WHERE id='"+id+"'")[0].f;
 ok(await bell()==='3','bell counts due and overdue follow-ups, not Won ones');
 ok(!await p.locator('#followPopup').isVisible(),'floating follow-up popup is removed');
 await p.click('#followBell');ok(await p.locator('#followPanel li').count()===3,'bell lists all 3 pending follow-ups');
 await p.locator('#followPanel li').nth(1).locator('text=Completed').click();await remark('Called');await p.evaluate(()=>serverQueue);ok(await bell()==='2'&&fdate(fu[1])==='','finishing a follow-up from the bell lowers the count and is saved');
 await p.evaluate(id=>finishFollowUp(id,'2099-01-15','Moved'),fu[2]);await p.evaluate(()=>serverQueue);ok(await bell()==='1'&&fdate(fu[2])==='2099-01-15','a follow-up can be moved to a later date');
 await p.evaluate(()=>toggleFollowPanel(true));ok(await p.locator('#followPanel li').count()===1,'bell lists the remaining pending follow-up');
 await p.click('#followPanel .follow-name');ok(await p.evaluate(()=>page==='editor')&&!await p.locator('#followPanel').isVisible(),'a listed follow-up opens its quotation');
 await p.fill('[data-q="enquiry"]','Unsaved text');await p.click('#followBell');await p.click('#followPanel >> text=Completed');await remark('Done');await p.evaluate(()=>serverQueue);
 ok(await p.inputValue('[data-q="enquiry"]')==='Unsaved text'&&await p.inputValue('[data-q="followUpDate"]')===''&&!await p.locator('#followCount').isVisible(),'finishing from the editor keeps unsaved text and clears the count');
 // the bell also lists tomorrow's follow-ups, but nothing later; they do not blink or pop up
 {const day=n=>new Date(Date.now()+n*864e5).toISOString().slice(0,10);
  await p.evaluate(async([x,y,t,l])=>{data.quotes.find(q=>q.id===x).followUpDate=t;data.quotes.find(q=>q.id===y).followUpDate=l;await save();refreshFollowUps()},[fu[0],fu[1],day(1),day(2)]);
  ok(await bell()==='1'&&!await p.locator('.follow-bell.has-pending').count()&&!await p.locator('#followPopup').isVisible(),'bell counts tomorrow but not later, without a pop-up');
  await p.evaluate(()=>toggleFollowPanel(true));ok(await p.locator('#followPanel li').count()===1&&(await p.locator('#followPanel li').textContent()).includes('Due tomorrow'),'bell lists what is due tomorrow');
  await p.evaluate(async([x,y])=>{toggleFollowPanel(false);for(const i of [x,y])data.quotes.find(q=>q.id===i).followUpDate='';await save();refreshFollowUps()},[fu[0],fu[1]]);}
 // the "Discard the changes" question appears for real edits only
 ok(await p.evaluate(()=>editorHasChanges()),'unsaved text counts as a change');
 {let r=await p.evaluate(async()=>{let keep=editId,o=[];for(const q of data.quotes.slice()){openQuote(q.id);if(editorHasChanges())o.push(q.id)}openQuote(keep);finishFollowUp(keep,'2099-05-05','Moved');await serverQueue;if(editorHasChanges())o.push('moved');finishFollowUp(keep,'','Done');await serverQueue;if(editorHasChanges())o.push('finished');return o.join()});ok(r==='','opening a quotation or finishing its follow-up is not a change '+r);}
 {await p.fill('#enquiry','Edited');let a=await p.evaluate(()=>editorHasChanges());await p.evaluate(()=>openQuote(editId));let was=await p.inputValue('#enquiry');await p.fill('#enquiry','Saved edit');await p.click('.heading >> text=Save draft');await toast(p,'Draft saved');let s1=await p.evaluate(()=>editorHasChanges());await p.fill('#enquiry',was);let s2=await p.evaluate(()=>editorHasChanges());ok(a&&!s1&&s2,'edits count until saved, and changing back after a save counts again '+[a,s1,s2]);
  await p.click('.heading >> text=Save draft');await toast(p,'Draft saved');await p.evaluate(()=>openQuote(editId));
  let n=dialogs.length;await p.click('.nav[data-page=dashboard]');ok(await p.evaluate(()=>page==='dashboard')&&dialogs.length===n,'leaving an unchanged quotation by the sidebar asks nothing');}
 // Follow-ups page, under Overview in the menu
 await p.evaluate(async x=>{data.quotes.find(q=>q.id===x).followUpDate='2020-01-01';await save()},fu[0]);
 ok(await p.evaluate(()=>document.querySelector('.nav[data-page=followups]').previousElementSibling.dataset.page)==='dashboard','Follow-ups sits under Overview in the menu');
 await p.click('.nav[data-page=followups]');ok(p.url().endsWith('#followups')&&await p.locator('.fu-period-tabs button.on').textContent()==='Day'&&await p.locator('.fu-pending b').textContent()==='1'&&!await p.locator('#followPopup').isVisible(),'Follow-ups page opens on Day and counts pending');
 await p.click('.fu-pending');ok(await p.locator('#fuTable tbody .follow-date').count()===1,'Pending lists overdue follow-ups');
 await p.click('.fu-upcoming');ok(await p.locator('#fuTable tbody .follow-date').first().inputValue()==='2099-01-15','Upcoming shows later follow-ups');
 await p.click('.fu-pending');await p.fill('#fuSearch','zzz');ok((await p.locator('#fuTable').textContent()).includes('No follow-ups match')&&await p.inputValue('#fuSearch')==='zzz','Follow-ups search');await p.fill('#fuSearch','');
 // Day / Week / Month filters and their defaults in Settings
 {const list=()=>p.evaluate(()=>data.quotes.filter(q=>fuMatch(q,fuCurrent())).length),range=(v,d)=>p.evaluate(([v,d])=>fuRange(v,d).join(' '),[v,d]),sset=n=>db('query',`SELECT value v FROM knz_settings WHERE name='app.${n}'`)[0]?.v;
  ok(await range('week','2026-03-01')==='2026-02-23 2026-03-01'&&await range('month','2028-02-10')==='2028-02-01 2028-02-29'&&await range('day','2026-12-31')==='2026-12-31 2026-12-31','day, week and month ranges');
  await p.click('.fu-period-tabs >> text=Week');ok((await p.locator('#fuRange').textContent()).startsWith('This week')&&await list()===0,'Week leaves out older follow-ups');
  await p.fill('#fuDate','2099-01-20');ok(await list()===0,'another week is empty');await p.click('.fu-period-tabs >> text=Month');await p.fill('#fuDate','2099-01-31');ok(await p.locator('#fuTable tbody .follow-date').count()===1&&await p.locator('#fuTable tbody .follow-date').inputValue()==='2099-01-15','Month lists the follow-ups of the chosen month');
  await p.click('[aria-label="Next month"]');ok((await p.locator('#fuRange').textContent()).includes('2099')&&await p.inputValue('#fuDate')==='2099-02-01'&&await list()===0,'next month after a 31st');await p.click('[aria-label="Previous month"]');ok(await list()===1,'previous month');
  await p.evaluate(()=>nav('settings'));ok(await p.inputValue('#followDefault')==='day'&&await p.inputValue('#followWeekStart')==='1','follow-ups default to Day (today)');
  await p.selectOption('#followDefault','month');await p.selectOption('#followWeekStart','0');await p.click('text=Save settings');await p.evaluate(()=>serverQueue);ok(sset('followDefault')==='month'&&sset('followWeekStart')==='0','follow-up settings are saved');
  await p.reload();await p.evaluate(()=>nav('followups'));ok((await p.locator('#fuRange').textContent()).startsWith('This month')&&await range('week','2026-03-01')==='2026-03-01 2026-03-07','the page opens with the default filter from Settings');
  await p.evaluate(async()=>{data.settings.followDefault='bogus';data.settings.followWeekStart='9';await save()});ok(sset('followDefault')==='day'&&sset('followWeekStart')==='1','unknown follow-up settings fall back to the defaults');
  await p.evaluate(()=>{fuView='';nav('followups')});ok(await p.locator('.fu-period-tabs button.on').textContent()==='Day','default filter is Day');}
 await p.click('.fu-pending');await p.click('#fuTable .link');ok(await p.evaluate(()=>page==='editor'&&quoteReturn==='followups'),'a follow-up opens its quotation and returns to Follow-ups');
 await p.click('.heading >> text=← Follow-ups');await p.click('#fuTable >> text=Completed');await remark('Done');await p.evaluate(()=>serverQueue);ok(await p.locator('.fu-pending b').textContent()==='0'&&fdate(fu[0])==='','finishing on the Follow-ups page is saved');
 await p.evaluate(()=>showAllQuotes());
 await p.fill('#quoteSearch','E2E');ok(await p.locator('table.list tbody tr').count()===1,'search filters');
 // ---- examples, options, finalize, order
 await freshToasts(p);await p.evaluate(()=>{search='';loadVatExample()});ok((await toast(p,'Material-only VAT example loaded')).includes('Material-only VAT example loaded'),'VAT example');
 ok((await p.locator('#quoteTotals').textContent()).includes('3,852.50'),'VAT example total: 3050 materials + 152.50 VAT + 650 cert = 3,852.50');
 await p.evaluate(()=>loadReferenceExample());ok(await p.locator('.option-group').count()===0&&await p.locator('text=Customer Option Selection').count()===0,'options example: no Customer Option Selection panel');
 ok(await p.locator('text=Create Order / PO').count()===0,'the quotation editor has no Create Order / PO button');await p.evaluate(()=>openOrderDialog());await p.locator('.order-modal .option-choice input').nth(1).check();await freshToasts(p);await p.click('#createOrderBtn');ok((await toast(p,'Draft order created')).includes('Draft order created'),'order created');
 ok((await p.locator('.paper-wrap .paper h2').textContent())==='DRAFT SALES ORDER','order preview');
 await p.evaluate(()=>openQuote('reference-q10928-26'));ok(await p.locator('text=Create Final Quotation from Selection').count()===0,'final quotation from selection is no longer offered');
 // ---- stored script injection must not run anywhere
 await p.evaluate(async()=>{let c=data.customers[0];c.contact='<img src=x onerror="window.__pwned=1">';c.company='<img src=x onerror="window.__pwned=1">'+c.company;let pr=data.products[0];pr.name='<img src=x onerror="window.__pwned=1">';pr.specs='<svg onload="window.__pwned=1">';await save()});
 for(const pg of ['dashboard','quotations','customers','products','prodhistory','followups','reports','users','settings']){await p.evaluate(x=>nav(x),pg)}
 await p.evaluate(()=>openQuote('q1'));await p.evaluate(()=>openPreview('q1'));
 ok(!(await p.evaluate(()=>window.__pwned)),'stored script payloads never execute (all pages)');
 await p.evaluate(async()=>{let c=data.customers[0];c.contact='Mr. Sunil Kumar';c.company=c.company.replace(/^<img[^>]*>/,'');let pr=data.products[0];pr.name='ENPAC 2 Drum Low Profile Spill Pallet';pr.specs='x';await save()});
 // ---- settings
 await p.evaluate(()=>nav('settings'));await p.fill('#footer','P. O. Box: 51142, Sharjah, UAE');await p.click('text=Save settings');ok((await toast(p,'Settings saved')).includes('Settings saved'),'settings saved');
 ok(await p.locator('#importFile').count()===0&&!/Data export|Export JSON|Import JSON/.test(await p.locator('#content').textContent()),'Settings has no JSON export or import');
 const exp=await p.evaluate(()=>structuredClone(data));ok(exp.quotes.length===9&&!/password_hash|"password"/.test(JSON.stringify(exp)),'workspace data has no secrets ('+exp.quotes.length+' quotes)');
 // ---- users
 /* A new user's temporary password is shown in the page (not a browser alert); reset password uses the in-app dialog. */
 const newUserPw=async()=>{await p.waitForSelector('#serverMessages pre',{timeout:8000}).catch(()=>{});let t=await p.locator('#serverMessages pre').first().textContent().catch(()=>'');await p.evaluate(()=>closeServerMessages());return (t.match(/Temporary password: (\S+)/)||[])[1]};
 const resetPw=async(email,o={})=>{await p.evaluate(()=>nav('users'));await p.locator('tr',{hasText:email}).locator('button',{hasText:'Reset password'}).click();if(o.pw!==undefined)await p.fill('#pwNew',o.pw);if(o.must)await p.check('#pwMust');await p.click('#pwSave');await p.waitForSelector('#pwResult',{timeout:8000}).catch(()=>{});let r=await p.locator('#pwResult').textContent().catch(()=>null);await p.evaluate(()=>closeUserForm());return r};
 await p.evaluate(()=>nav('users'));await p.click('text=＋ Add user');await p.fill('#userName','Sam Sales');await p.fill('#userEmail','sales@knz.test');await p.click('text=Save user');
 let tmp=await newUserPw();ok(!!tmp&&dialogs.length===0,'new user gets a temporary password shown in the page');
 dialogs=[];await p.click('text=＋ Add user');await p.fill('#userName','Vic Viewer');await p.fill('#userEmail','viewer@knz.test');await p.selectOption('#userRole','Viewer');await p.click('text=Save user');
 let tmpV=await newUserPw();
 // admin cannot demote self
 await p.locator('tr',{hasText:ADMIN.email}).locator('text=Edit').click();await p.selectOption('#userRole','Sales');await p.click('text=Save user');ok((await toast(p,'Keep at least one active Admin')).includes('Keep at least one active Admin'),'last admin protected (client)');await p.evaluate(()=>closeUserForm());
 let r=await p.evaluate(async()=>{let me=data.users.find(u=>u.email==='owner@knz.test');me.role='Viewer';try{await save();return 'saved'}catch(e){return e.message}});ok(/demote|Admin/.test(r),'last admin protected (server): '+r);
 // ---- Sales user
 const sctx=await b.newContext();const s=await sctx.newPage();let sd=[];s.on('dialog',d=>{sd.push(d.message());d.accept()});
 await s.goto(NEW+'login.php');await s.fill('#email','sales@knz.test');await s.fill('#password',tmp);await s.click('button[type=submit]');
 ok(await s.locator('h1').textContent()==='Choose your password','temp password forces password change');
 ok((await sctx.request.get(NEW+'api/data.php')).status()===401,'API closed until password is changed');
 await s.fill('#password','short');await s.fill('#confirm','short');await s.evaluate(()=>document.querySelectorAll('input').forEach(i=>i.removeAttribute('minlength')));await s.click('button.primary');ok((await s.locator('.auth-error').textContent()).includes('at least'),'weak password rejected server-side');
 await s.fill('#password','Quote-Team-2026!');await s.fill('#confirm','Quote-Team-2026!');await s.click('button.primary');await s.waitForSelector('.overview-hero');ok(true,'sales user signed in');
 await s.evaluate(()=>nav('settings'));ok(await s.locator('#footer').isDisabled()&&await s.locator('#followDefault').isDisabled()&&!(await s.locator('text=Save settings').count()),'settings are read-only without Change settings');
 {let r=await s.evaluate(async ()=>{data.settings.footer='hacked';try{await save();return 'saved'}catch(e){return e.message}});ok(r.includes('cannot change settings'),'sales cannot change settings (server): '+r)}
 ok(await s.evaluate(()=>data.settings.footer)!=='hacked','settings rolled back in UI');
 ok(await s.evaluate(()=>data.users.length===1&&data.users[0].email==='sales@knz.test'),'non-admin sees only their own account');
 let um=await s.evaluate(async ()=>{data.users.push({id:'zz9',name:'Z',email:'z@knz.test',role:'Admin',active:true});try{await save();return 'saved'}catch(e){return e.message}});ok(um.includes('cannot manage users'),'sales cannot manage users: '+um);
 await s.evaluate(()=>newQuote());const n2=await s.inputValue('#number');await s.click('#quoteCustomerSearch');await s.locator('#custComboList .cust-combo-item').first().click();await s.fill('[data-pick]','tst-001');await s.locator('[data-pick]').press('Tab');await s.waitForTimeout(150);await s.fill('[data-key=price]','50');await s.locator('[data-key=price]').dispatchEvent('input');await s.click('.heading >> text=Save draft');ok((await toast(s,'Draft saved')).includes('Draft saved')&&n2==='RT/04/10929/26','sales can create quotation '+n2);
 let nocsrf=await sctx.request.post(NEW+'api/save.php',{data:{settings:{next:1}}});ok(nocsrf.status()===403&&(await nocsrf.json()).code==='csrf','POST without CSRF token rejected');
 let stale=await s.evaluate(async ()=>{BOOT.csrf='stale';data.quotes[0].enquiry='token refresh ok';try{await save();return 'saved'}catch(e){return e.message}});ok(stale==='saved','stale CSRF token is refreshed transparently');
 // ---- concurrent edit
 await p.evaluate(()=>showAllQuotes());await p.evaluate(()=>openQuote('q1'));
 await s.evaluate(async()=>{await refreshData();let q=data.quotes.find(x=>x.id==='q1');q.enquiry='changed by sales';await save()});
 dialogs=[];await p.fill('#enquiry','changed by admin');await p.locator('#enquiry').dispatchEvent('input');await p.click('.heading >> text=Save draft');await p.waitForTimeout(400);
 ok(dialogs.some(d=>d.includes('was changed by someone else')),'stale save refused with conflict message');
 ok(await p.evaluate(()=>data.quotes.find(x=>x.id==='q1').enquiry)==='changed by sales','other user\'s change preserved');
 await p.evaluate(()=>showAllQuotes());await p.evaluate(()=>openQuote('q1'));await p.fill('#enquiry','second try');await p.locator('#enquiry').dispatchEvent('input');await p.click('.heading >> text=Save draft');ok((await toast(p,'Draft saved')).includes('Draft saved'),'save works after reopening');
 await p.click('.heading >> text=Save draft');await p.click('.heading >> text=Save draft');ok(await p.evaluate(()=>data.quotes.find(x=>x.id==='q1')._v)>=4,'repeated saves by one user never conflict');
 // ---- Viewer
 const vctx=await b.newContext();const v=await vctx.newPage();v.on('dialog',d=>d.accept());
 await v.goto(NEW+'login.php');await v.fill('#email','viewer@knz.test');await v.fill('#password',tmpV);await v.click('button[type=submit]');await v.fill('#password','Read-Only-2026!');await v.fill('#confirm','Read-Only-2026!');await v.click('button.primary');await v.waitForSelector('.overview-hero');
 await v.evaluate(()=>showAllQuotes());ok(await v.locator('.stage-select').first().isDisabled()&&!(await v.locator('text=＋ Add customer').count()),'viewer controls are disabled');
 const before=await v.evaluate(()=>data.quotes[0].status);await v.evaluate(()=>{try{setQuoteStage(data.quotes[0].id,'Lost')}catch{}});await v.waitForTimeout(200);
 ok((await toast(v,'can view records but cannot change')).includes('can view records but cannot change'),'viewer is read-only');ok(await v.evaluate(()=>data.quotes[0].status)===before,'viewer UI rolled back');ok(!(await v.locator('button:has-text("Create Order / PO")').count()),'viewer cannot create orders');await v.evaluate(()=>openPreview(data.quotes[0].id));ok(!(await v.locator('text=✎ Edit PDF').count()),'viewer has no Edit PDF button');
 // ---- roles: a custom role narrows the Sales account
 await p.evaluate(()=>nav('users'));ok((await p.locator('.role-cards').textContent()).includes('Super Admin')&&(await p.locator('.role-cards').textContent()).includes('all rights'),'roles panel lists Super Admin with all rights');
 await p.locator('button:has-text("＋ New role")').first().click();await p.fill('#roleName','Limited sales');
 await p.click('#roleForm >> text=none');ok(await p.locator('#roleForm [data-module]:checked').count()===0,'modules "none" clears every module');await p.click('#roleForm >> text=all');
 await p.uncheck('[data-module=orders]');await p.check('[data-view-only=customers]');await p.click('text=Save role');ok((await toast(p,'Role created')).includes('Role created'),'role created in the role editor');
 const rr=db('query',"SELECT id,modules,actions FROM knz_roles WHERE name='Limited sales'")[0];{let rm=JSON.parse(rr.modules);ok(!rm.open.includes('orders')&&rm.viewOnly.includes('customers')&&JSON.parse(rr.actions).includes('seeAll'),'role stored on the server')}
 await p.fill('#roleName','sales');await p.click('text=Save role');ok((await p.locator('#roleError').textContent()).includes('already exists'),'duplicate role names refused');
 await p.evaluate(()=>closeUserForm());await p.evaluate(()=>render());await p.locator('tr',{hasText:'sales@knz.test'}).locator('[onclick^="openUserForm"]').click();await p.selectOption('#userRole',{label:'Limited sales'});await p.click('text=Save user');await p.waitForTimeout(300);
 ok(db('query',"SELECT role_id FROM knz_users WHERE email='sales@knz.test'")[0].role_id===rr.id&&(await p.locator('tr',{hasText:'sales@knz.test'}).textContent()).includes('Limited sales'),'user assigned to the role; list shows the role name');
 await s.goto(NEW);await s.waitForSelector('.overview-hero');
 ok(await s.locator('.nav[data-page=orders]').isHidden()&&await s.locator('.nav[data-page=quotations]').isVisible()&&await s.locator('.nav[data-page=users]').isHidden(),'modules without access are hidden');
 ok(await s.evaluate(()=>data.orders.length===0&&data.customers.length>0),'server withholds orders, keeps customers for quotations');
 await s.evaluate(()=>nav('customers'));ok(!(await s.locator('text=＋ Add customer').count()),'view-only customers: add button hidden');
 let cu=await s.evaluate(async ()=>{data.customers[0].phone='000';try{await save();return 'saved'}catch(e){return e.message}});ok(cu.includes('cannot change them'),'server blocks customer edit for view-only access');
 await s.evaluate(()=>showAllQuotes());let canEditQ=await s.locator('[onclick^="newQuote"]').count()>0&&!(await s.locator('.stage-select').first().isDisabled());await s.locator('.action-btn').first().scrollIntoViewIfNeeded();await s.waitForTimeout(150);await s.evaluate(()=>closeActionMenu());await s.locator('.action-btn').first().click();await s.waitForSelector('#actionMenu');let noDel=!(await s.locator('#actionMenu button:has-text("Delete")').count())&&await s.locator('#actionMenu button:has-text("Edit")').count()===1;await s.evaluate(()=>closeActionMenu());ok(canEditQ&&noDel,'quotation editing allowed, no Delete without the Delete right');
 // actions: Add without Edit, then without "See everyone's records"
 const setRole=async(fn)=>{await p.evaluate(x=>openRoleEditor(x),rr.id);await fn();await freshToasts(p);await p.click('text=Save role');await toast(p,'Role saved');await p.evaluate(()=>closeUserForm());await s.goto(NEW);await s.waitForSelector('.overview-hero')};
 await setRole(()=>p.uncheck('[data-action=edit]'));
 r=await s.evaluate(async ()=>{let q=data.quotes.find(x=>x.id==='q1');q.enquiry='no edit right';try{await save();return 'saved'}catch(e){return e.message}});ok(r.includes('cannot edit existing'),'Add without Edit: changing an existing quotation is refused: '+r);
 await s.evaluate(()=>showAllQuotes());ok(await s.locator('.stage-select').first().isDisabled()&&await s.locator('[onclick^="newQuote"]').count()>0,'Add without Edit: stages locked, New quotation still offered');
 await setRole(async()=>{await p.check('[data-action=edit]');await p.uncheck('[data-action=seeAll]')});
 ok(await s.evaluate(()=>data.quotes.length===1&&data.quotes[0].number==='RT/04/10929/26'),"without See everyone's records only the user's own quotation is sent");
 r=await s.evaluate(async ()=>{data.quotes.push({...structuredClone(data.quotes[0]),id:'q1',number:'hijack'});try{await save();return 'saved'}catch(e){return e.message}});ok(r.includes('you created'),"another user's quotation cannot be overwritten: "+r);
 await setRole(()=>p.check('[data-action=delete]'));await s.evaluate(()=>showAllQuotes());await s.locator('.action-btn').first().scrollIntoViewIfNeeded();await s.waitForTimeout(150);await s.evaluate(()=>closeActionMenu());await s.locator('.action-btn').first().click();await s.waitForSelector('#actionMenu');ok(await s.locator('#actionMenu button:has-text("Delete")').count()===0,'Delete right does not offer Delete on quotations (Super Admin only)');await s.evaluate(()=>closeActionMenu());
 r=await s.evaluate(async ()=>{data.quotes=data.quotes.slice(1);try{await save();return 'saved'}catch(e){return e.message}});ok(r.includes('Only a Super Admin can delete quotations'),'server refuses quotation deletion by a non-Super Admin: '+r);
 // manage users: a non-Super Admin cannot grant more than their own rights
 await setRole(()=>p.check('[data-action=manageUsers]'));
 ok(await s.locator('.nav[data-page=users]').isVisible()&&await s.evaluate(()=>data.users.length>1&&data.roles.length>=3),'Manage users opens User management');
 r=await s.evaluate(async ()=>{data.roles.push({id:'rx'+uid(),name:'Too strong',modules:['quotes'],viewOnly:[],actions:['import']});try{await save();return 'saved'}catch(e){return e.message}});ok(r.includes('rights that your own role has'),'cannot create a role stronger than your own: '+r);
 r=await s.evaluate(async ()=>{let u=data.users.find(x=>x.email==='viewer@knz.test');u.role='Admin';try{await save();return 'saved'}catch(e){return e.message}});ok(r.includes('Super Admin'),'cannot make someone Super Admin: '+r);
 r=await s.evaluate(async ()=>{let u=data.users.find(x=>x.email==='sales@knz.test');u.roleId='role-sales';try{await save();return 'saved'}catch(e){return e.message}});ok(r.includes('your own role'),'cannot change your own role: '+r);
 r=await s.evaluate(async()=>{let o=data.users.find(u=>u.email==='owner@knz.test'),x=await request('POST','api/user-password.php',{id:o.id,password:'Takeover-Pass-1'});return x.status+' '+(x.body.error||'')});ok(r.startsWith('403'),'a non-Super Admin cannot reset a Super Admin password: '+r);
 r=await p.evaluate(async x=>{data.roles=data.roles.filter(r=>r.id!==x);try{await save();return 'saved'}catch(e){return e.message}},rr.id);ok(r.includes('assigned to 1 user'),'role in use cannot be deleted: '+r);
 r=await p.evaluate(async ()=>{data.roles=data.roles.filter(r=>r.id!=='role-viewer');try{await save();return 'saved'}catch(e){return e.message}});ok(r.includes('not deleted'),'built-in roles cannot be deleted: '+r);
 // Super Admin deletes records; a customer in use is protected
 r=await p.evaluate(async ()=>{await refreshData();let used=data.quotes[0].customerId;data.customers=data.customers.filter(c=>c.id!==used);try{await save();return 'saved'}catch(e){return e.message}});ok(r.includes('used by'),'customer used by quotations cannot be deleted: '+r);
 await p.evaluate(()=>nav('products'));let pc=await p.locator('#content tbody tr').count();await p.locator('#content tbody tr').last().locator('text=Edit').click();await p.click('text=Delete product');await p.click('#delConfirmYes');await p.waitForTimeout(300);
 ok(await p.locator('#content tbody tr').count()===pc-1&&Number(db('query','SELECT COUNT(*) n FROM knz_products')[0].n)===pc-1,'Super Admin deletes a product');
 // ---- admin sees the sales quote after navigating (multi-user refresh)
 await p.evaluate(()=>showAllQuotes());ok(await p.evaluate(()=>data.quotes.some(q=>q.number==='RT/04/10929/26')),'admin sees other user\'s new quotation on navigation');
 // ---- reset password + disable invalidates sessions
 dialogs=[];await p.evaluate(()=>nav('users'));await p.locator('tr',{hasText:'sales@knz.test'}).locator('text=Reset password').click();ok((await p.locator('#pwNew').inputValue()).length>=10,'reset dialog suggests a generated password');
 await p.fill('#pwNew','short');await p.click('#pwSave');ok((await p.locator('#pwError').textContent()).includes('at least'),'reset dialog rejects a weak password');await p.evaluate(()=>closeUserForm());
 let tmp2=await resetPw('sales@knz.test',{must:true});ok(!!tmp2&&tmp2!==tmp&&dialogs.length===0,'reset dialog sets a new password, no browser dialogs');
 ok(db('query',"SELECT must_change_password m,temp_password_at t FROM knz_users WHERE email='sales@knz.test'").every(u=>u.m==1&&u.t),'"choose their own password" makes it a temporary password');

 ok((await sctx.request.get(NEW+'api/data.php')).status()===401,'reset signs the user out everywhere');
 await p.locator('tr',{hasText:'viewer@knz.test'}).locator('button',{hasText:/^Disable$/}).click();await p.click('#delConfirmYes');await toast(p,'disabled');
 ok((await vctx.request.get(NEW+'api/data.php')).status()===401&&(await p.locator('tr',{hasText:'viewer@knz.test'}).textContent()).includes('Disabled'),'disabled user loses access immediately');
 await p.locator('tr',{hasText:'viewer@knz.test'}).locator('button',{hasText:/^Enable$/}).click();await toast(p,'enabled');ok(db('query',"SELECT active FROM knz_users WHERE email='viewer@knz.test'")[0].active==1,'Enable turns the account back on');
 ok(await resetPw('viewer@knz.test',{pw:'Team-Pass-2026'})==='Team-Pass-2026'&&db('query',"SELECT must_change_password m FROM knz_users WHERE email='viewer@knz.test'")[0].m==0,'Admin sets a typed password');
 {const yctx=await b.newContext();const y=await yctx.newPage();await y.goto(NEW+'login.php');await y.fill('#email','viewer@knz.test');await y.fill('#password','Team-Pass-2026');await y.click('button[type=submit]');ok(await y.waitForSelector('.overview-hero',{timeout:8000}).then(()=>true,()=>false),'a password set by the Admin works directly, without a forced change');await yctx.close()}
 r=await p.evaluate(async()=>{let a=await request('POST','api/user-password.php',{id:BOOT.user.id,password:'Self-Reset-2026'}),v=data.users.find(u=>u.email==='viewer@knz.test'),w=await request('POST','api/user-password.php',{id:v.id,password:'short'});return a.status+' '+w.status});ok(r==='403 422','server refuses resetting your own password and weak passwords: '+r);
 // ---- stored XSS attempts through the API
 r=await p.evaluate(async ()=>{data.customers.push({id:"x');alert(1);//",company:'Bad'});try{await save();return 'saved'}catch(e){return e.message}});ok(r.includes('invalid identifier'),'unsafe record id rejected: '+r);
 r=await p.evaluate(async()=>{let q=structuredClone(data.quotes[0]);q.id='xss1';q.number='XSS / 1';q.revision='<img src=x onerror=alert(1)>';q.documentType='<script>alert(1)</script>';q.items[0].description='<p onclick="alert(1)">ok<script>alert(2)</script><img src=x onerror=alert(3)></p>';data.quotes.push(q);await save();await refreshData();let s=data.quotes.find(x=>x.id==='xss1');return JSON.stringify([s.revision,s.documentType,s.items[0].description])});
 ok(r==='[1,null,"<p>ok</p>"]','server sanitises quotation payload: '+r);
 // ---- several people at once: numbers stay unique, stale tabs do not undo settings
 {const dctx=await b.newContext();const d=await dctx.newPage();await d.goto(NEW+'login.php');await d.fill('#email',ADMIN.email);await d.fill('#password',ADMIN.pass);await d.click('button[type=submit]');await d.waitForSelector('.overview-hero');
  const open=x=>x.evaluate(async()=>{await newQuote(data.customers[0].id);let pr=data.products[0];Object.assign(working.items[0],{productId:pr.id,description:'x',price:10,unitPrice:10,unit:'NO.'});working.payment=paymentTermsList()[0];render();return working.number});
  const put=x=>x.evaluate(async()=>{let e=await persistWorkingQuote(false),r=[e,working.number,editId];working=null;editId=null;nav('dashboard');return r});
  const keep=await p.evaluate(()=>data.settings.footer),n1=await open(p),n2=await open(d);const s2=await put(d);await d.evaluate(async()=>{data.settings.footer='Changed meanwhile';await saveToServer(true)});await open(d);const s3=await put(d);const s1=await put(p);
  ok(n1===n2&&!s1[0]&&!s2[0]&&!s3[0]&&new Set([s1[1],s2[1],s3[1]]).size===3,'quotations opened at the same time get different numbers '+[s1[1],s2[1],s3[1]]);
  let fin=await d.evaluate(async()=>{await refreshData();return {next:Number(data.settings.next),footer:data.settings.footer}});const seqs=[s1,s2,s3].map(x=>Number(x[1].split('/').slice(-2)[0]));
  ok(fin.next>Math.max(...seqs)&&fin.footer==='Changed meanwhile','a save from an older tab keeps the sequence and settings '+JSON.stringify(fin));
  r=await d.evaluate(async([id,num])=>{let q=structuredClone(data.quotes.find(x=>x.id===id));q.id=uid();q.number=num;delete q._v;let a=await request('POST','api/save.php',{quotes:{upsert:[q]}});return a.status},[s2[2],s2[1]]);ok(r===409,'server refuses a second quotation with the same number: '+r);
  r=await d.evaluate(async id=>{let q=structuredClone(data.quotes.find(x=>x.id===id));q.items[0].optionCode='<img src=x onerror=alert(1)>';let a=await request('POST','api/save.php',{quotes:{upsert:[q]}});await refreshData();return a.status+' '+data.quotes.find(x=>x.id===id).items[0].optionCode},s2[2]);ok(r==='200 null','option letters accept letters only: '+r);
  ok(!(await d.evaluate(()=>optionCodeChoices('<IMG SRC=X>'))).includes('<IMG'),'option letter list is escaped');
  await d.evaluate(async([ids,keep])=>{data.quotes=data.quotes.filter(q=>!ids.includes(q.id));data.settings.footer=keep;await saveToServer(true)},[[s1[2],s2[2],s3[2]],keep]);await p.evaluate(()=>refreshData());await dctx.close()}
 // ---- bulk replace through the API (Admin) keeps accounts
 r=await p.evaluate(async exp=>{let next=structuredClone(exp);next.customers=next.customers.slice(0,2);next.users=data.users;next.roles=data.roles;data=next;let changes=pendingChanges();changes.force=true;let a=await request('POST','api/save.php',changes);return a.status+' '+(a.body.error||'')},exp);ok(r.startsWith('200'),'bulk replace accepted from an Admin: '+r);
 await p.goto(NEW);await p.waitForSelector('.overview-hero');st=await p.evaluate(()=>({c:data.customers.length,q:data.quotes.length,u:data.users.map(u=>u.email).join(',')}));ok(st.c===2&&st.q===9&&st.u.includes(ADMIN.email),'bulk replace changed records, kept real accounts '+JSON.stringify(st));
 // ---- self-service change password
 const cctx=await b.newContext();const c=await cctx.newPage();await c.goto(NEW+'login.php');await c.click('text=Change password');
 await c.fill('#email',ADMIN.email);await c.fill('#current','wrong-current-1');await c.fill('#password','Brand-New-Pass-77');await c.fill('#confirm','Brand-New-Pass-77');await c.click('button.primary');ok((await c.locator('.auth-error').textContent()).includes('incorrect'),'change password needs the current password');
 await c.fill('#email',ADMIN.email);await c.fill('#current',ADMIN.pass);await c.fill('#password','Brand-New-Pass-77');await c.fill('#confirm','Brand-New-Pass-77');await c.click('button.primary');await c.waitForSelector('.overview-hero');ok(true,'password changed and signed in');
 ok((await ctx.request.get(NEW+'api/data.php')).status()===401,'changing password signs out other sessions');
 await p.goto(NEW+'login.php');await p.fill('#email',ADMIN.email);await p.fill('#password',ADMIN.pass);await p.click('button[type=submit]');ok((await p.locator('.auth-error').textContent()).includes('incorrect'),'old password no longer works');
 await p.goto(NEW+'login.php?change=1');await p.fill('#email',ADMIN.email);await p.fill('#current','Brand-New-Pass-77');await p.fill('#password',ADMIN.pass);await p.fill('#confirm',ADMIN.pass);await p.click('button.primary');await p.waitForSelector('.overview-hero');
 // ---- temporary password expiry (age the reset issued to sales above)
 db('exec',"UPDATE knz_users SET temp_password_at = NOW() - INTERVAL 100 HOUR WHERE email='sales@knz.test'");
 const xctx=await b.newContext();const x=await xctx.newPage();await x.goto(NEW+'login.php');await x.fill('#email','sales@knz.test');await x.fill('#password',tmp2);await x.click('button[type=submit]');ok((await x.locator('.auth-error').textContent()).includes('expired'),'temporary password expires after 72 hours');
 // ---- Quotation → Order / PO workflow
 const orderCount=()=>Number(db('query','SELECT COUNT(*) n FROM knz_orders')[0].n),quoteCount=()=>Number(db('query','SELECT COUNT(*) n FROM knz_quotations')[0].n);
 const createOrder=async kind=>{if(kind)await p.selectOption('#orderDocType',kind);await p.evaluate(()=>document.querySelectorAll('.toast').forEach(t=>t.dataset.read='1'));await p.click('#createOrderBtn');return toast(p)};
 /* The Create Order / PO buttons were removed from the pages; the dialog is opened directly. */
 const editorOrder=()=>p.evaluate(()=>openOrderDialog());
 await p.evaluate(()=>showAllQuotes());{let rows=await p.locator('#content table.list tbody tr').count(),btns=await p.locator('#content table.list tbody .action-btn').count();await p.locator('#content table.list tbody .action-btn').first().scrollIntoViewIfNeeded();await p.waitForTimeout(150);await p.evaluate(()=>closeActionMenu());await p.locator('#content table.list tbody .action-btn').first().click();await p.waitForSelector('#actionMenu');let conv=await p.locator('#actionMenu button:has-text("Convert to order")').count();await p.evaluate(()=>closeActionMenu());ok(rows>0&&rows===btns&&conv===0,'every quotation row has an Action menu, without Convert to order')}
 // Save draft saves the quotation only
 await p.evaluate(async()=>{await newQuote();working.items=[{itemNumber:5444,optionCode:'A',quantity:1,unitPrice:1,description:''},{itemNumber:5444,optionCode:'B',quantity:1,unitPrice:1,description:''},{itemNumber:9,quantity:1,unitPrice:1,description:''}];render()});ok(JSON.stringify(await p.evaluate(()=>working.items.map(i=>i.displayItemNo)))==='["5444A.","5444B.","9."]','alternatives share one item number and typed numbers are kept');
 { // per-option terms & remarks: one collapsible block per alternative; PDF prints them under that option; the order takes the chosen option's terms
  ok(await p.locator('.option-terms-card').count()===2,'each alternative has its own terms & remarks block');
  let r=await p.evaluate(()=>{let cust=working.customerId;working.customerId=data.customers[0].id;working.payment='';working.validity='30 days';working.optionTerms=[{remarks:'Opt one remark',validity:'7 days'},{remarks:''}];let html=pdfTables(working,'');working.items.forEach(i=>i.isSelectedOption=i.optionCode==='A');let f=selectedFinal(working);working.optionTerms=[];working.items.forEach(i=>i.isSelectedOption=false);working.customerId=cust;return {html,validity:f.validity,left:f.optionTerms}});
  ok(r.html.includes('Opt one remark')&&r.html.includes('7 days')&&(r.html.match(/option-terms-print/g)||[]).length===2&&r.html.includes('30 days'),'PDF prints each option its own terms, blanks taken from the general terms');
  ok(r.validity==='7 days'&&r.left===undefined,'finalizing to an option applies that option terms')}
 await p.evaluate(()=>newQuote());await p.click('#quoteCustomerSearch');await p.locator('#custComboList .cust-combo-item').first().click();await p.fill('[data-pick]',await p.evaluate(()=>productLabel(data.products[0].id)));await p.waitForTimeout(150);await p.fill('[data-key=price]','725');await p.locator('[data-key=price]').dispatchEvent('input');await p.fill('[data-key=qty]','2');await p.locator('[data-key=qty]').dispatchEvent('input');
 let o0=orderCount();await p.click('.heading >> text=Save draft');ok((await toast(p,'Draft saved')).includes('Draft saved')&&orderCount()===o0,'Save draft saves the quotation only (no order created)');
 // (the discount box takes an amount by default: 10 off 2 x 725, stored as a percentage)
 // standard quotation with unsaved edits: discount + separate charge are saved first, then carried over
 await p.click('text=＋ Additional expenses');await p.fill('[data-i="1"][data-key=description]','Delivery charges');await p.fill('[data-i="1"][data-key=price]','100');await p.locator('[data-i="1"][data-key=price]').dispatchEvent('input');await p.fill('[data-i="0"][data-key=discount]','10');await p.locator('[data-i="0"][data-key=discount]').dispatchEvent('input');
 const qid=await p.evaluate(()=>working.id),qTotal=await p.evaluate(()=>money(totals(working).total)),qVat=await p.evaluate(()=>money(totals(working).vat));
 await editorOrder();ok((await p.locator('.order-modal').textContent()).includes('Standard quotation'),'order dialog handles a standard quotation');
 ok((await createOrder()).includes('Draft order created'),'standard quotation converted to an order');
 {let paper=await p.locator('.paper-wrap .paper').textContent();ok((await p.locator('.paper-wrap .paper h2').textContent())==='DRAFT SALES ORDER'&&paper.includes(qTotal)&&paper.includes(qVat)&&paper.includes('Source quote'),'order keeps all items, discount, separate charge and material-only VAT: '+qTotal)}
 {let sq=JSON.parse(db('query',`SELECT payload FROM knz_quotations WHERE id='${qid}'`)[0].payload),so=db('query',`SELECT document_type,source_quote_id,payload FROM knz_orders WHERE source_quote_id='${qid}'`);let op=JSON.parse(so[0].payload);
  ok(sq.items.length===2&&Math.abs(Number(sq.items[0].discount)-1000/1450)<1e-6&&so.length===1&&so[0].document_type==='Sales Order'&&op.sourceQuoteRef===sq.number&&op.items.length===2&&op.items.some(i=>i.category==='service'),'source quotation saved before the order; order linked by id and reference')}
 // duplicates
 await p.evaluate(x=>openQuote(x),qid);await editorOrder();let o1=orderCount();ok((await createOrder()).includes('Existing draft order')&&orderCount()===o1,'repeated Create Order / PO opens the existing order (no duplicate)');
 await p.evaluate(x=>openQuote(x),qid);await editorOrder();await p.selectOption('#orderDocType','Customer Purchase Order');await p.dblclick('#createOrderBtn');await p.waitForTimeout(300);
 ok(orderCount()===o1+1&&(await p.locator('.paper-wrap .paper h2').textContent())==='DRAFT CUSTOMER PURCHASE ORDER','double click creates exactly one Customer Purchase Order');
 r=await p.evaluate(async ()=>{let o=structuredClone(data.orders.at(-1));o.id='dup'+uid();data.orders.push(o);try{await save();return 'saved'}catch(e){return e.message}});ok(r.includes('already exists')&&orderCount()===o1+1,'server refuses a duplicate order for the same selection: '+r);
 r=await p.evaluate(async ()=>{let o=structuredClone(data.orders.at(-1));o.id=uid();o.sourceQuoteId='nosuchquote';o.selectionKey='other'+uid();data.orders.push(o);try{await save();return 'saved'}catch(e){return e.message}});ok(r.includes('Save the source quotation'),'server requires a saved source quotation: '+r);
 // a quotation that cannot be saved never becomes an order
 await p.evaluate(()=>newQuote());await editorOrder();let q0=quoteCount();o1=orderCount();
 ok((await createOrder()).includes('Select a customer first')&&(await p.locator('#orderDialogError').textContent()).includes('Select a customer')&&orderCount()===o1&&quoteCount()===q0,'invalid quotation: error shown, no order');
 await p.evaluate(()=>closeUserForm());await p.click('#quoteCustomerSearch');await p.locator('#custComboList .cust-combo-item').first().click();await p.fill('[data-key=price]','50');await p.locator('[data-key=price]').dispatchEvent('input');await p.route('**/api/save.php',rt=>rt.fulfill({status:500,contentType:'application/json',body:'{"ok":false,"error":"Simulated server failure."}'}));
 await editorOrder();ok((await createOrder()).includes('was not saved')&&orderCount()===o1&&quoteCount()===q0,'server save failure stops the conversion with an error');
 await p.unroute('**/api/save.php');await p.evaluate(()=>closeUserForm());
 // multi-option draft quotation, converted from the quote editor (the Orders / POs page was removed)
 await p.evaluate(()=>{let q={id:'opt-e2e',number:'RT / 04 / OPT / E2E',date:today(),customerId:data.customers[0].id,enquiry:'',prepared:'',currency:'AED',showVat:'yes',vat:5,status:'Draft',revision:1,history:[],items:[{itemNumber:1,optionCode:'A',quantity:2,unit:'NO.',unitPrice:100,discount:0,description:'<p>Option 1A</p>'},{itemNumber:1,optionCode:'B',quantity:2,unit:'NO.',unitPrice:80,discount:0,description:'<p>Option 1B</p>'},{itemNumber:2,quantity:1,unit:'NO.',unitPrice:50,discount:10,description:'<p>Standard item 2</p>'},{itemNumber:3,optionCode:'A',quantity:1,unit:'NO.',unitPrice:300,discount:0,description:'<p>Option 3A</p>'},{itemNumber:3,optionCode:'B',quantity:1,unit:'NO.',unitPrice:200,discount:0,description:'<p>Option 3B</p>'},{itemNumber:4,category:'documentation',quantity:1,unit:'SERVICE',unitPrice:40,discount:0,description:'Certificate charge'}]};normalizeQuote(q);data.quotes.push(q);save()});
 await p.evaluate(()=>openQuote('opt-e2e'));
 await editorOrder();ok(await p.locator('.order-modal .option-group').count()===2,'dialog asks for one option per alternative group');
 o1=orderCount();ok((await createOrder()).includes('Select exactly one option for item 1')&&orderCount()===o1,'order blocked until every group has a selection');
 await p.locator('.order-modal .option-choice',{hasText:'1B.'}).locator('input').check();ok((await createOrder()).includes('Select exactly one option for item 3')&&orderCount()===o1,'each alternative group needs a selection');
 await p.locator('.order-modal .option-choice',{hasText:'3A.'}).locator('input').check();ok((await createOrder()).includes('Draft order created')&&orderCount()===o1+1,'multi-option quotation converted after selection');
 {let paper=await p.locator('.paper-wrap .paper').textContent();ok(['Option 1B','Standard item 2','Option 3A','CERTIFICATE CHARGE','25.25','570.25'].every(t=>paper.includes(t))&&!paper.includes('Option 1A')&&!paper.includes('Option 3B'),'order holds selected options, standard item and separate charge; 505 + 5% VAT 25.25 + 40 = 570.25')}
 ok(JSON.parse(db('query',"SELECT payload FROM knz_quotations WHERE id='opt-e2e'")[0].payload).items.filter(i=>i.isSelectedOption).map(i=>i.label).join()==='1B,3A','selection saved on the source quotation');
 // persistence after refresh
 await p.goto(NEW);await p.waitForSelector('.overview-hero');
 ok(await p.evaluate(n=>data.orders.length===n&&data.orders.some(o=>o.sourceQuoteId==='opt-e2e'&&String(o.number).startsWith('SO / ')),orderCount()),'orders and their quotation links persist after refresh');
 await p.evaluate(()=>openQuote('opt-e2e'));await editorOrder();o1=orderCount();ok((await createOrder()).includes('Existing draft order')&&orderCount()===o1,'saved selection is preselected; reconverting opens the existing order');
 // ---- Edit PDF: change the document in place on the preview
 await p.evaluate(x=>openPreview(x),qid);ok(!(await p.locator('text=✎ Edit PDF').count()),'quotation PDF preview has no Edit PDF button');await p.evaluate(x=>openQuote(x),qid);await p.click('.heading >> text=✎ Edit PDF');ok(await p.locator('.paper .pdf-field').count()>10,'Edit PDF in the quotation editor opens the PDF in edit mode');
 await p.locator('[data-pdf=enquiry]').fill('Edited enquiry on the PDF.');await p.locator('[data-pdf=payment]').fill('Within 30 days.');
 const firstItem=await p.evaluate(()=>working.items.find(isMaterial).id);await p.locator(`[data-pdf-item="${firstItem}"][data-pdf-key=qty]`).fill('0');await p.click('text=Save PDF changes');
 ok((await toast(p,'quantity greater than zero')).includes('quantity greater than zero')&&await p.locator('.pdf-editing').count()===1,'invalid quantity on the PDF is refused, editing continues');
 await p.locator(`[data-pdf-item="${firstItem}"][data-pdf-key=qty]`).fill('5');await p.click('text=Save PDF changes');ok((await toast(p,'PDF changes saved')).includes('PDF changes saved')&&await p.locator('.pdf-field').count()===0,'PDF edits saved');
 {let sq=JSON.parse(db('query',`SELECT payload FROM knz_quotations WHERE id='${qid}'`)[0].payload),it=sq.items.find(i=>i.id===firstItem),tot=await p.evaluate(x=>money(totals(data.quotes.find(q=>q.id===x)).total),qid),paper=await p.locator('.paper-wrap .paper').textContent();
  ok(sq.enquiry==='Edited enquiry on the PDF.'&&sq.payment==='Within 30 days.'&&Number(it.quantity)===5&&paper.includes('Edited enquiry on the PDF.')&&paper.includes(tot),'PDF edits stored on the quotation and totals recalculated ('+tot+')')}
 await p.evaluate(x=>openQuote(x),qid);await p.click('.heading >> text=✎ Edit PDF');await p.locator('[data-pdf=enquiry]').fill('discard me');await p.click('text=Cancel');ok(!(await p.locator('.paper-wrap .paper').textContent()).includes('discard me'),'Cancel discards PDF edits');
 await p.evaluate(()=>openOrder(data.orders.at(-1).id));await p.click('text=✎ Edit PDF');await p.locator('[data-pdf=number]').fill('CPO / CUSTOMER / 778');await p.click('text=Save PDF changes');
 ok((await toast(p,'PDF changes saved')).includes('PDF changes saved')&&db('query',"SELECT COUNT(*) n FROM knz_orders WHERE number='CPO / CUSTOMER / 778'")[0].n==1,'order PDF edits saved to the order');
 await p.goto(NEW);await p.waitForSelector('.overview-hero');ok(await p.evaluate(()=>data.orders.some(o=>o.number==='CPO / CUSTOMER / 778')),'PDF edits persist after refresh');
 // ---- automatic database upgrade from the first release
 db('exec','ALTER TABLE knz_orders DROP INDEX uq_orders_selection');db('exec','ALTER TABLE knz_orders DROP COLUMN selection_hash');
 db('exec','DROP TABLE knz_roles');db('exec','ALTER TABLE knz_users DROP COLUMN role_id');db('exec',`UPDATE knz_users SET permissions='{"quotes":"edit","orders":"none","customers":"view","products":"edit","settings":"view"}' WHERE email='sales@knz.test'`);
 db('exec','ALTER TABLE knz_users DROP COLUMN temp_password_at');fs.rmSync(path.join(WORK,'storage/schema.version'),{force:true});
 await p.goto(NEW);await p.waitForSelector('.overview-hero');
 ok(db('query',"SHOW COLUMNS FROM knz_users LIKE 'temp_password_at'").length===1&&fs.existsSync(path.join(WORK,'storage/schema.version')),'older database is upgraded on first use');
 ok(db('query',"SHOW INDEX FROM knz_orders WHERE Key_name='uq_orders_selection'").length===1&&Number(db('query','SELECT COUNT(*) n FROM knz_orders WHERE selection_hash IS NOT NULL')[0].n)===orderCount(),'order duplicate guard added and backfilled on upgrade');
 {let u=db('query',"SELECT role_id,permissions FROM knz_users WHERE email='sales@knz.test'")[0],ro=db('query',`SELECT name,modules FROM knz_roles WHERE id='${u.role_id}'`)[0],m=ro?JSON.parse(ro.modules):{open:[],viewOnly:[]};
  ok(u.permissions===null&&ro&&ro.name.startsWith('Custom:')&&!m.open.includes('orders')&&m.viewOnly.includes('customers')&&m.open.includes('quotes'),'older per-user access becomes a named role on upgrade')}
 // ---- KNZ team accounts (v3 upgrade): only where info@knz.ae exists; no password until an Admin resets it
 db('exec',"INSERT INTO knz_users (id,name,email,role,active) VALUES ('kinfo','Kabeer','info@knz.ae','Admin',1)");fs.rmSync(path.join(WORK,'storage/schema.version'),{force:true});
 await p.goto(NEW);await p.waitForSelector('.overview-hero');
 const team=db('query',"SELECT name,email,role,password_hash FROM knz_users WHERE email LIKE '%@knz.ae' ORDER BY email");
 ok(team.length===4&&team.find(u=>u.email==='info@knz.ae').name==='Rahul Isaac','info@ account renamed to Rahul Isaac');
 ok(team.find(u=>u.email==='finance@knz.ae').role==='Admin'&&team.find(u=>u.email==='sales@knz.ae').role==='Sales'&&team.find(u=>u.email==='marketing@knz.ae').role==='Sales','team accounts created with the right roles');
 ok(team.filter(u=>u.email!=='info@knz.ae').every(u=>u.password_hash===null),'new team accounts cannot sign in before a reset');
 const tmp3=await resetPw('finance@knz.ae',{must:true});
 const fctx=await b.newContext();const f=await fctx.newPage();await f.goto(NEW+'login.php');await f.fill('#email','finance@knz.ae');await f.fill('#password',tmp3||'x');await f.click('button[type=submit]');
 ok(!!tmp3&&await f.locator('h1').textContent()==='Choose your password','Admin reset gives a team account a working temporary password');await fctx.close();
 // ---- logout
 await p.click('.user');await p.click('#userMenuSignOut');await p.waitForURL(/login\.php/);ok(dialogs.some(d=>d.includes('Sign out')),'sign out');
 await p.goto(NEW);ok(p.url().endsWith('login.php'),'signed out -> login required');
 // ---- rate limit
 for(let i=0;i<6;i++){await p.fill('#email',ADMIN.email);await p.fill('#password','nope-nope-'+i);await p.click('button[type=submit]')}
 ok((await p.locator('.auth-error').textContent()).includes('Too many failed'),'login rate limit after 5 failures');
 await p.fill('#email',ADMIN.email);await p.fill('#password',ADMIN.pass);await p.click('button[type=submit]');ok((await p.locator('.auth-error').textContent()).includes('Too many failed'),'correct password also blocked while locked out');
 // ---- a lost configuration must not allow a takeover or a reset
 fs.rmSync(path.join(WORK,'storage/config.php'),{force:true});fs.rmSync(path.join(WORK,'storage/installed.lock'),{force:true});
 const countsBefore=db('query','SELECT (SELECT COUNT(*) FROM knz_users) u,(SELECT COUNT(*) FROM knz_quotations) q')[0];
 await p.goto(NEW);ok(p.url().endsWith('/install/'),'installer reappears only when the configuration is gone');
 await install(p,{admin_email:'evil@knz.test',admin_pass:'Other-Pass-12345',admin_confirm:'Other-Pass-12345'});ok((await installError(p)).includes('already contains'),'installer refuses an unknown admin on an installed database');
 await install(p,{admin_pass:'Wrong-Pass-12345',admin_confirm:'Wrong-Pass-12345'});ok((await installError(p)).includes('already contains'),'installer refuses a wrong admin password');
 await install(p);ok(p.url().endsWith('login.php'),'an existing Admin can reconnect the installation');
 const countsAfter=db('query','SELECT (SELECT COUNT(*) FROM knz_users) u,(SELECT COUNT(*) FROM knz_quotations) q')[0];
 ok(countsBefore.u==countsAfter.u&&countsBefore.q==countsAfter.q&&db('query',"SELECT COUNT(*) n FROM knz_users WHERE email='evil@knz.test'")[0].n==0,'reconnecting keeps every user and quotation');
 db('exec','DELETE FROM knz_login_attempts');await p.fill('#email',ADMIN.email);await p.fill('#password',ADMIN.pass);await p.click('button[type=submit]');await p.waitForSelector('.overview-hero');ok(true,'sign-in works after reconnecting');
 ok(errs.length===0,'no uncaught JavaScript errors in the admin session'+(errs.length?': '+errs.slice(0,3).join(' | '):''));
 await b.close();fs.rmSync(tmpDir,{recursive:true,force:true});
 console.log(`\n${passes} passed, ${fails} failed`);process.exit(fails?1:0);
})().catch(e=>{console.error('CRASH',e);fs.rmSync(tmpDir,{recursive:true,force:true});process.exit(1)});
