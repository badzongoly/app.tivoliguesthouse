// Offline browser checks. Set NODE_PATH for playwright-core and optionally CHROME_PATH.
const {chromium} = require('playwright-core');
const fs=require('node:fs'), {execFileSync}=require('node:child_process'), assert=require('node:assert/strict');
const root=require('node:path').resolve(__dirname, '../..');
const html=(view,variant)=>execFileSync('php',['-n',__dirname+'/ai_coo_fixture.php',view,variant],{encoding:'utf8'});
(async()=>{
 const browser=await chromium.launch({executablePath:process.env.CHROME_PATH,headless:true,args:['--disable-background-networking','--disable-sync','--no-first-run']});
 try{
 const p=await browser.newPage({viewport:{width:1370,height:950}});
 p.setDefaultTimeout(12000);
 let variant='basic',reply='changed',checks=0,warnings=[],calls=[];
 p.on('pageerror',e=>warnings.push(e.message.slice(0,120)));
 await p.route('**/*',async r=>{
    let u=new URL(r.request().url());calls.push(u.href);
    if(u.host!=='fixture.invalid'){warnings.push('external request');return r.abort();}
    if(/^\/assets\/(js|css|images)\/[a-z.-]+$/.test(u.pathname) && fs.existsSync(root+'/public'+u.pathname))return r.fulfill({path:root+'/public'+u.pathname});
    if(u.pathname==='/ai-coo.php'){
       let view=u.searchParams.get('view')||'briefing';
       let v=u.searchParams.get('case')?'linked':variant;
       if(u.searchParams.has('check')){
           checks++;assert.equal(r.request().headers()['x-tivoli-briefing'],'demo');
           if(Number.isInteger(reply))return r.fulfill({status:reply,body:'Unavailable'});
           const next=html(view,reply).split('<div id="coo-content"')[1].split('</main>')[0];
           return r.fulfill({contentType:'text/html; charset=utf-8',body:'<div id="coo-content"'+next});
       }
       return r.fulfill({contentType:'text/html; charset=utf-8',body:html(view,v)});
    }
    return r.fulfill({status:204});
 });
 const open=async v=>{await p.goto('http://fixture.invalid/ai-coo.php?view='+v);await p.locator('#coo-content').waitFor()};

 const fits=async()=>{for(const width of [1440,1024,768,390,320]){await p.setViewportSize({width,height:920});const overflow=await p.evaluate(()=>document.documentElement.scrollWidth-innerWidth);assert(overflow<2,'overflow '+width+' by '+overflow);}};
 await open('briefing');
 assert.equal(await p.locator('.coo-hero h1').evaluate(e=>getComputedStyle(e).color),'rgb(255, 255, 255)');
 assert.match(await p.locator('.coo-metrics').innerText(),/3,600.00/);
 await fits();await p.setViewportSize({width:390,height:825});
 await p.locator('summary').first().click();await fits();
 await p.locator('details[open] a[href*="view=ask"]').click();
 await p.locator('[data-topic=case]').waitFor();
 assert.match(await p.locator('[data-topic=case]').innerText(),/Demo staff/);
 await open('ask');await fits();await p.setViewportSize({width:390,height:825});
 const before=calls.length;
 for(let [q,t] of [['what did we spend yesterday?','expenses'],['How much came in by cash and MoMo?','payments'],['Which deposits are pending?','deposit'],['How much profit?','profit'],['how many rooms were occupied?','stays'],['What needs my approval?','approval'],['compare payments with last week','compare'],['can you approve this request','readonly'],['<img src=x onerror=alert(1)>','other'],['today’s payments','other']]){
    await p.fill('#coo-question',q);await p.press('#coo-question','Enter');assert.equal(await p.locator('[data-topic]:visible').getAttribute('data-topic'),t);
 }
 await p.locator('[data-ask=overdue]').click();assert.equal(await p.locator('[data-topic]:visible').getAttribute('data-topic'),'overdue');
 assert.equal(calls.length,before);
 await p.locator('[data-check]').click();await p.locator('#coo-notice').waitFor();
 assert.equal(checks,1);assert.equal(await p.locator('[data-topic]:visible').getAttribute('data-topic'),'overdue');
 await p.fill('#coo-question','What changed at the last check?');await p.press('#coo-question','Enter');
 assert.match(await p.locator('[data-topic]:visible').innerText(),/briefing changed/);
 await open('exceptions');await fits();await p.locator('summary').first().click();
 await p.locator('[data-check]').click();await p.locator('#coo-notice').waitFor();
 assert.match(await p.locator('.coo-sheet').innerText(),/Deposit Awaiting Wallet/);
 assert.match(await p.locator('#coo-notice').innerText(),/Deposit Awaiting Wallet/);
 assert.equal(await p.locator('details[open]').count(),0);
 await p.locator('[data-check]').click();await p.getByText('No change in the available records.',{exact:false}).waitFor();
 reply=503;await p.locator('[data-check]').click();await p.getByText('Check failed.',{exact:false}).waitFor();
 reply=403;await p.locator('[data-check]').click();await p.getByText('Reopen AI COO').waitFor();assert.equal(await p.locator('#coo-content').count(),0);
 variant='unsafe';await open('exceptions');assert.equal(await p.locator('.coo-sheet img').count(),0);
 variant='partial';await open('briefing');await p.locator('.coo-warning').waitFor();assert.match(await p.locator('.coo-empty').innerText(),/incomplete/);
 variant='empty';await open('exceptions');assert.match(await p.locator('.coo-empty').innerText(),/No open cases/);
 await p.clock.install();variant='basic';reply='changed';await open('briefing');const count=checks;
 await p.clock.fastForward(1201000);await p.getByText('The briefing changed.',{exact:false}).waitFor();assert.equal(checks,count+1);
 assert.deepEqual(warnings,[]);
 console.log('PASS 3 tabs x 5 widths, source case, questions without network requests, escaping, manual + timed checks, unavailable, empty, changed, revoked and failed states');
 } finally {await browser.close();}
})().catch(err=>{console.error(err.message.slice(0,400),err.stack.split('\n').filter(l=>l.includes('.cjs:')).slice(-2));process.exitCode=1;});
