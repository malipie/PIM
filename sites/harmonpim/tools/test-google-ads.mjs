/** Actual Google tag config, isolated transport: no mail or measurement hit is sent. */
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import puppeteer from 'puppeteer-core';

const ROOT=path.resolve(import.meta.dirname,'..');
const ORIGIN='https://harmonpim.pl';
const OUT=process.env.HARMON_TEST_OUTPUT;
const LIVE=process.env.HARMON_TEST_LIVE==='1';
const source=await fs.readFile(path.join(ROOT,'serwer/Caddyfile'),'utf8');
const csp=source.match(/header Content-Security-Policy "([^"]+)"/)[1];
const mime={'.html':'text/html','.js':'application/javascript','.css':'text/css','.svg':'image/svg+xml','.png':'image/png','.webp':'image/webp','.woff2':'font/woff2'};
const browser=await puppeteer.launch({executablePath:'/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',headless:true});
const results=[];
try {
  for(const [type,choice] of [['contact','Akceptuję wszystkie'],['conversation','Akceptuję wszystkie'],['contact','Tylko niezbędne'],['contact',null]]) {
    const context=await browser.createBrowserContext();
    const page=await context.newPage();await page.setViewport({width:1440,height:1000});
    const hits=[],errors=[];let posts=0;
    page.on('pageerror',e=>errors.push(e.message));
    await page.evaluateOnNewDocument(()=>{
      window.cspViolations=[];
      document.addEventListener('securitypolicyviolation',e=>window.cspViolations.push({uri:e.blockedURI,directive:e.effectiveDirective}));
    });
    await page.setRequestInterception(true);
    page.on('request',async req=>{
      const u=new URL(req.url());
      if(u.origin===ORIGIN){
        if(u.pathname==='/mail.php'){posts++;return req.respond({status:200,contentType:'application/json',body:'{"ok":true}'});}
        if(LIVE)return req.continue();
        const file=path.join(ROOT,'dist',u.pathname.endsWith('/')?u.pathname+'index.html':u.pathname);
        try{return req.respond({status:200,contentType:mime[path.extname(file)]||'application/octet-stream',headers:{'Content-Security-Policy':csp},body:await fs.readFile(file)});}
        catch{return req.respond({status:404,body:'Not found'});}
      }
      // Only Google's static libraries may reach the network. All measurement,
      // conversion, frame and auxiliary traffic is intercepted below.
      if(req.resourceType()==='script'&&(
        (u.hostname==='www.googletagmanager.com'&&['/gtag/js','/gtag/destination'].includes(u.pathname))||
        (u.hostname==='www.googleadservices.com'&&u.pathname==='/pagead/conversion_async.js')
      ))return req.continue();
      for(const line of (req.postData()||'').split('\n')){
        const data=new URLSearchParams(u.search);for(const [k,v] of new URLSearchParams(line))data.set(k,v);
        hits.push({host:u.hostname,path:u.pathname,...Object.fromEntries(data)});
      }
      return req.respond({status:req.resourceType()==='document'?200:204,contentType:'text/html',headers:{'access-control-allow-origin':ORIGIN},body:''});
    });
    const ads=()=>hits.filter(h=>/\/(?:1p-|viewthrough)?conversion\/18502202233\//.test(h.path)&&h.label);
    await page.goto(ORIGIN+(type==='contact'?'/kontakt/':'/poradnik/'),{waitUntil:'networkidle0'});
    // Advanced Consent Mode sends cookieless measurements before a choice.
    await page.waitForFunction(()=>dataLayer.some(e=>e[0]==='config'));
    const defaults=await page.evaluate(()=>dataLayer.find(e=>e[0]==='consent'&&e[1]==='default')[2]);
    for(const key of ['analytics_storage','ad_storage','ad_user_data','ad_personalization'])assert.equal(defaults[key],'denied');
    assert(!(await page.cookies()).some(c=>/^(_ga|_gcl|_gid)/.test(c.name)),'Measurement cookies before consent');
    if(OUT&&type==='contact'&&choice==='Akceptuję wszystkie')for(const width of [1440,390,320]){
      await page.setViewport({width,height:1000});await page.screenshot({path:path.join(OUT,'consent-'+width+'.png')});
      assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
      assert(await page.$$eval('[role=dialog] button',buttons=>buttons.every(b=>b.getBoundingClientRect().right<=innerWidth&&b.getBoundingClientRect().left>=0)));
    }
    await page.setViewport({width:1440,height:1000});
    if(choice)await page.evaluate(label=>[...document.querySelectorAll('button')].find(e=>e.textContent===label).click(),choice);
    if(type==='conversation')await page.click('header [data-click="openModal"]');
    const selector=type==='contact'?'[data-submit="submitDemo"]':'[data-submit="modalSubmit"]';
    await page.$eval(selector,form=>{
      form.querySelectorAll('input,textarea').forEach(e=>{
        if(e.type==='checkbox')e.checked=true;
        else if(e.name==='email')e.value='isolated-test@example.test';
        else if(e.required)e.value='ISOLATED TEST';
      });
      form.requestSubmit();form.requestSubmit();
    });
    await page.waitForFunction(()=>location.pathname==='/dziekujemy/');
    for(let i=0;i<60&&!ads().length;i++)await new Promise(r=>setTimeout(r,250));
    await new Promise(r=>setTimeout(r,1000));
    if(OUT)await fs.writeFile(path.join(OUT,type+'-'+(choice==='Akceptuję wszystkie'?'accepted':choice?'denied':'no-choice')+'-transport.json'),JSON.stringify({hits,csp:await page.evaluate(()=>window.cspViolations),errors},null,2));
    assert.equal(posts,1);
    const expectedGcs=choice==='Akceptuję wszystkie'?'G111':'G100';
    if(choice!=='Akceptuję wszystkie')assert(!(await page.cookies()).some(c=>/^(_ga|_gcl|_gid)/.test(c.name)),'Measurement cookies without consent');
    const leads=hits.filter(h=>h.en==='generate_lead'&&h.tid==='G-ZP9WLBSRGT');
    assert.equal(leads.length,1,'GA4 lead missing or duplicated');
    assert.equal(leads[0]['ep.form_name'],type);
    assert.equal(leads[0].dl,ORIGIN+'/dziekujemy/');
    assert(ads().length>0,'No Google Ads URL conversion constructed by the live tag configuration');
    const labels=[...new Set(ads().map(h=>h.label))];assert.equal(labels.length,1,'Multiple Ads conversion actions');
    assert.equal(new Set(ads().map(h=>h.random)).size,1,'Ads conversion emitted more than once');
    for(const h of ads()){assert.equal(h.url,ORIGIN+'/dziekujemy/');assert.equal(h.gcs,expectedGcs);}
    assert.equal(leads[0].gcs,expectedGcs);
    assert.deepEqual(await page.evaluate(()=>window.cspViolations),[],'Blocked Google measurement resource');
    // Previous documents may flush delayed page views on navigation. Count
    // only the thank-you page view and conversion hits as new conversions.
    const isConversion=h=>h.en==='generate_lead'||(h.en==='page_view'&&(h.dl||h.url)===ORIGIN+'/dziekujemy/')||(/\/(?:1p-|viewthrough)?conversion\/18502202233\//.test(h.path)&&h.label);
    const before=hits.length;await page.reload({waitUntil:'networkidle0'});await new Promise(r=>setTimeout(r,1000));
    assert(!hits.slice(before).some(isConversion),'Refresh sends a conversion or page_view');
    assert.equal(await page.$('script[src*="googletagmanager"]'),null);
    await page.goto(ORIGIN+'/',{waitUntil:'networkidle0'});
    const beforeDirect=hits.length;await page.goto(ORIGIN+'/dziekujemy/',{waitUntil:'networkidle0'});
    assert(!hits.slice(beforeDirect).some(isConversion),'Direct thank-you visit sends a conversion or page_view');
    assert.equal(await page.$('script[src*="googletagmanager"]'),null);
    assert(!JSON.stringify(hits).includes('isolated-test'));assert(!JSON.stringify(hits).includes('ISOLATED TEST'));
    assert.deepEqual(errors,[]);
    results.push({form:type,consent:choice||'no choice',posts,ga4Leads:leads.length,adsConversionLabels:labels,refresh:'no conversion or page_view',directVisit:'no conversion or page_view',csp:'no violations'});
    await context.close();
  }
  if(OUT)await fs.writeFile(path.join(OUT,(LIVE?'live-':'')+'google-ads-verification.json'),JSON.stringify({results,transport:'All Google measurement and mail requests intercepted'},null,2));
  console.log('PASS: both forms trigger GA4 and the actual Ads URL conversion; no CSP violations, refresh/direct visits, duplicates or form values. No mail or Google measurement sent.');
} finally {await browser.close();}
