/** Isolated production-origin tests. No mail or analytics request leaves Chrome. */
import assert from 'node:assert/strict';
import { promises as fs } from 'node:fs';
import path from 'node:path';
import puppeteer from 'puppeteer-core';
import * as cheerio from 'cheerio';

const ROOT = path.resolve(import.meta.dirname, '..');
const DIST = path.join(ROOT, 'dist');
const ORIGIN = 'https://harmonpim.pl';
const KEY = 'harmon-form-success';
const browser = await puppeteer.launch({executablePath:'/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',headless:true});
const mime = {'.html':'text/html','.js':'application/javascript','.css':'text/css','.svg':'image/svg+xml','.webp':'image/webp','.woff2':'font/woff2','.png':'image/png'};

async function scenario({consent='tak', blockedStorage=false, reply='success', legacy=null}={}) {
  const context = await browser.createBrowserContext();
  const page = await context.newPage();
  await page.setViewport({width:1440,height:900});
  const state = {page, context, reply, posts:0, googleLoads:0, errors:[]};
  page.on('pageerror', e=>state.errors.push(e.message));
  await page.evaluateOnNewDocument(({consent,blockedStorage,key,legacy})=>{
    if(consent!==null && localStorage.getItem('harmon-zgody-v2')===null) localStorage.setItem('harmon-zgody-v2',JSON.stringify({version:2,analytics:consent==='tak',ads:consent==='tak',updatedAt:Date.now()}));
    if(legacy!==null) localStorage.setItem('harmon-zgoda-analityka',legacy);
    if(blockedStorage) {
      const original=Storage.prototype.setItem;
      Storage.prototype.setItem=function(k,v){if(k===key) throw new DOMException('Blocked','SecurityError');return original.call(this,k,v);};
    }
  },{consent,blockedStorage,key:KEY,legacy});
  await page.setRequestInterception(true);
  page.on('request', async req=>{
    const url=new URL(req.url());
    if(url.hostname==='www.googletagmanager.com') {state.googleLoads++;return req.respond({status:200,contentType:'application/javascript',body:'/* isolated Google transport */'});}
    if(url.hostname==='bzrcdn.openai.com') return req.respond({status:200,contentType:'application/javascript',body:'/* keep the pixel bootstrap queue for assertions */'});
    if(url.origin!==ORIGIN) {state.errors.push('Unexpected external request: '+url.origin);return req.abort();}
    if(url.pathname==='/mail.php') {
      assert.equal(req.method(),'POST');state.posts++;
      if(state.reply==='network') return req.abort();
      const status=state.reply==='http'?500:200;
      const body=state.reply==='json'?'invalid json':JSON.stringify({ok:state.reply==='success'});
      return req.respond({status,contentType:'application/json',body});
    }
    const file=path.join(DIST,url.pathname.endsWith('/')?url.pathname+'index.html':url.pathname);
    try {return req.respond({status:200,contentType:mime[path.extname(file)]||'application/octet-stream',body:await fs.readFile(file)});}
    catch {return req.respond({status:404,body:'Not found'});}
  });
  return state;
}
const leads=async p=>{
  const result=await p.evaluate(()=>({
    leads:window.dataLayer.filter(e=>e[0]==='event'&&e[1]==='generate_lead').map(e=>e[2]),
    pixel:(window.oaiq?.q||[]).filter(e=>e[0]==='measure').map(e=>Array.from(e))
  }));
  assert.deepEqual(result.pixel,result.leads.map(()=>['measure','appointment_scheduled',{type:'customer_action'}]));
  return result.leads;
};
const configs=p=>p.evaluate(()=>window.dataLayer.filter(e=>e[0]==='config').map(e=>e[2]||{}));
const receipt=p=>p.evaluate(key=>sessionStorage.getItem(key),KEY);
async function prepare(s,type='conversation') {
  const p=s.page;await p.goto(ORIGIN+(type==='contact'?'/kontakt/':'/poradnik/'),{waitUntil:'networkidle0'});
  if(type!=='contact') await p.click('header [data-click="openModal"]');
  const selector=type==='contact'?'[data-submit="submitDemo"]':'[data-submit="modalSubmit"]';
  await p.$eval(selector,form=>{
    form.querySelectorAll('input,textarea').forEach(el=>{
      if(el.type==='checkbox') el.checked=true;
      else if(el.name==='email') el.value='conversion-test@example.test';
      else if(el.required) el.value='TEST ONLY';
    });
  });
  return selector;
}
async function submit(s,selector) {await s.page.$eval(selector,form=>{form.requestSubmit();form.requestSubmit();});}
async function choose(p,label) {await p.evaluate(label=>[...document.querySelectorAll('button')].find(b=>b.textContent.trim()===label).click(),label);}
async function close(s) {assert.deepEqual(s.errors,[]);await s.context.close();}

try {
  const html=cheerio.load(await fs.readFile(path.join(DIST,'dziekujemy/index.html'),'utf8'));
  assert.equal(html('meta[name=robots]').attr('content'),'noindex, follow');
  assert.equal(html('link[rel=canonical]').attr('href'),ORIGIN+'/dziekujemy/');
  assert(!(await fs.readFile(path.join(DIST,'sitemap.xml'),'utf8')).includes('/dziekujemy/'));

  for(const type of ['conversation','contact']) {
    const s=await scenario({consent:type==='contact'?'nie':'tak'});const selector=await prepare(s,type);await submit(s,selector);
    await s.page.waitForFunction(()=>location.pathname==='/dziekujemy/');
    assert.equal(s.posts,1);assert.deepEqual(await leads(s.page),[{form_name:type,method:'website_form'}]);
    assert.deepEqual(await configs(s.page),[{send_page_view:true}]);assert.equal(await receipt(s.page),null);
    assert((await s.page.$eval('[data-confirmation-message]',e=>e.textContent)).includes('Zgłoszenie zostało wysłane'));
    for(const width of [1440,390,320]) {await s.page.setViewport({width,height:900});assert(await s.page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));}
    await s.page.reload({waitUntil:'networkidle0'});assert.deepEqual(await leads(s.page),[]);assert.deepEqual(await configs(s.page),[]);
    await close(s);
  }

  for(const reply of ['http','mail','json','network']) {
    const s=await scenario({reply});const selector=await prepare(s);await submit(s,selector);
    await s.page.waitForSelector('.form-blad');assert.equal(new URL(s.page.url()).pathname,'/poradnik/');
    assert.deepEqual(await leads(s.page),[]);assert.equal(await receipt(s.page),null);assert.equal(s.posts,1);
    assert.equal(await s.page.$eval(selector+' button[type=submit]',e=>e.disabled),false);
    s.reply='success';await submit(s,selector);await s.page.waitForFunction(()=>location.pathname==='/dziekujemy/');
    assert.equal(s.posts,2);assert.equal((await leads(s.page)).length,1);await close(s);
  }
  {
    const s=await scenario();const sel=await prepare(s);await s.page.$eval(sel+' input[name=email]',e=>e.value='bad');
    await submit(s,sel);assert.equal(s.posts,0);assert.deepEqual(await leads(s.page),[]);await close(s);
  }
  for(const value of [null,'invalid json',JSON.stringify({form_name:'contact',created_at:Date.now()-11*60*1000}),JSON.stringify({form_name:'unknown',created_at:Date.now()}),JSON.stringify({form_name:'contact',created_at:Date.now()+60000})]) {
    const s=await scenario();await s.page.goto(ORIGIN+'/',{waitUntil:'networkidle0'});
    if(value!==null) await s.page.evaluate(({key,value})=>sessionStorage.setItem(key,value),{key:KEY,value});
    await s.page.goto(ORIGIN+'/dziekujemy/',{waitUntil:'networkidle0'});
    assert.deepEqual(await leads(s.page),[]);assert.deepEqual(await configs(s.page),[]);assert.equal(await receipt(s.page),null);await close(s);
  }
  for(const label of ['Akceptuję wszystkie','Tylko niezbędne']) {
    const s=await scenario({consent:null});const sel=await prepare(s);await submit(s,sel);await s.page.waitForFunction(()=>location.pathname==='/dziekujemy/');
    assert.equal((await leads(s.page)).length,1);assert.equal(await receipt(s.page),null);
    await choose(s.page,label);assert.equal((await leads(s.page)).length,1);
    await choose(s.page,'Ustawienia cookies');await choose(s.page,label);assert.equal((await leads(s.page)).length,1);
    await s.page.reload({waitUntil:'networkidle0'});assert.deepEqual(await leads(s.page),[]);await close(s);
  }
  for(const consent of ['tak',null]) {
    const s=await scenario({consent,blockedStorage:true});const sel=await prepare(s);await submit(s,sel);
    await s.page.waitForFunction(()=>!document.querySelector('[data-if="modalSent"]').hidden);
    assert.equal(new URL(s.page.url()).pathname,'/poradnik/');assert.equal(s.posts,1);
    if(consent===null){assert.equal((await leads(s.page)).length,1);await choose(s.page,'Akceptuję wszystkie');}
    assert.equal((await leads(s.page)).length,1);await submit(s,sel);assert.equal(s.posts,1);await close(s);
  }
  for(const legacy of ['tak','nie']) {
    const s=await scenario({consent:null,legacy});await prepare(s);
    assert.equal(s.googleLoads,1);assert.deepEqual(await configs(s.page),[{}]);
    const defaults=await s.page.evaluate(()=>dataLayer.find(e=>e[0]==='consent'&&e[1]==='default')[2]);
    for(const key of ['analytics_storage','ad_storage','ad_user_data','ad_personalization'])assert.equal(defaults[key],'denied');
    assert.deepEqual(await s.page.$$eval('[aria-label="Zgoda na pliki cookies"] button',buttons=>buttons.map(b=>b.textContent)),['Tylko niezbędne','Akceptuję wszystkie']);
    assert.equal(await s.page.$('[aria-label="Zgoda na pliki cookies"] input'),null);
    await choose(s.page,'Akceptuję wszystkie');await s.page.waitForNetworkIdle();assert.equal(s.googleLoads,1);await close(s);
  }
  for(const [label,analytics,ads] of [['Akceptuję wszystkie',true,true],['Tylko niezbędne',false,false]]) {
    const s=await scenario({consent:null});await prepare(s);
    await choose(s.page,label);
    const expected={analytics_storage:analytics?'granted':'denied',ad_storage:ads?'granted':'denied',ad_user_data:ads?'granted':'denied',ad_personalization:'denied'};
    assert.deepEqual(await s.page.evaluate(()=>dataLayer.filter(e=>e[0]==='consent'&&e[1]==='update').at(-1)[2]),expected);
    await s.page.reload({waitUntil:'networkidle0'});
    const defaults=await s.page.evaluate(()=>dataLayer.find(e=>e[0]==='consent'&&e[1]==='default')[2]);
    for(const [k,v] of Object.entries(expected))assert.equal(defaults[k],v);
    await choose(s.page,'Ustawienia cookies');await choose(s.page,'Tylko niezbędne');
    const revoked=await s.page.evaluate(()=>dataLayer.filter(e=>e[0]==='consent'&&e[1]==='update').at(-1)[2]);
    for(const v of Object.values(revoked))assert.equal(v,'denied');
    await close(s);
  }
  console.log('PASS: both forms, confirmed-only conversion and redirect, duplicate suppression, errors/retry, validation, direct visits/refresh, expired/invalid receipt, late consent, blocked storage, noindex and mobile layout. No mail or Google event sent.');
} finally {await browser.close();}
