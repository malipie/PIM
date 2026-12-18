/** Local integration checks for navigation, SEO, responsive layouts and lead measurement. */
import assert from 'node:assert/strict';
import { promises as fs } from 'node:fs';
import path from 'node:path';
import * as cheerio from 'cheerio';
import puppeteer from 'puppeteer-core';

const BASE = 'http://localhost:8642';
const ROOT = path.resolve(import.meta.dirname, '..');
const DIST = path.join(ROOT, 'dist');
const artifacts = '/tmp/harmon-site-preview';
await fs.mkdir(artifacts, {recursive:true});
const sitemap = cheerio.load(await fs.readFile(path.join(DIST,'sitemap.xml'),'utf8'), {xmlMode:true});
const routes = sitemap('loc').toArray().map((el) => new URL(sitemap(el).text()).pathname);
const failures = [];
const check = (condition, message) => { if (!condition) failures.push(message); };
const docs = new Map();
for (const route of routes) {
  const res = await fetch(BASE + route);
  check(res.status === 200, `HTTP ${res.status}: ${route}`);
  const $ = cheerio.load(await res.text()); docs.set(route,$);
  check($('h1').length===1, 'H1: '+route);
  check($('link[rel=canonical]').attr('href')==='https://harmonpim.pl'+route,'Canonical: '+route);
  check($('meta[name=description]').attr('content')?.length > 50, 'Description: '+route);
  check($('header a[aria-label="Harmon PIM - strona główna"]').attr('href')==='/', 'Logo home: '+route);
  for (const target of ['/poradnik/','/pim-dla-dystrybutorow/']) {
    check($(`header [data-if="menuOpen"] a[href="${target}"]`).length===1,'Mobile nav '+target+' on '+route);
    check($(`header nav a[href="${target}"]`).length===1,'Desktop nav '+target+' on '+route);
    check($(`footer a[href="${target}"]`).length===1,'Footer '+target+' on '+route);
  }
  check(!/30[- ]minut/.test($('body').text()), 'Old CTA: '+route);
  for (const el of $('script[type="application/ld+json"]').toArray()) JSON.parse($(el).text());
  const og = new URL($('meta[property="og:image"]').attr('content')).pathname;
  check((await fetch(BASE+og)).ok,'OG image: '+og);
}
for (const [route,$] of docs) {
  for (const el of $('a[href]').toArray()) {
    const href=$(el).attr('href');
    if (!href.startsWith('/') && !href.startsWith('#')) continue;
    const url=new URL(href,BASE+route);
    const target=docs.get(url.pathname);
    if(url.origin===BASE && url.pathname.startsWith('/assets/')) {
      const response=await fetch(url);
      check(response.ok && !response.headers.get('content-type')?.includes('text/html'),'Missing downloadable asset '+href+' on '+route);
      continue;
    }
    check(!!target,'Unknown local route '+href+' on '+route);
    if(target && url.hash) check(target('[id]').toArray().some((node)=>target(node).attr('id')===decodeURIComponent(url.hash.slice(1))),'Missing anchor '+href+' on '+route);
  }
}
const guides=JSON.parse(await fs.readFile(path.join(ROOT,'content/poradnik.json'),'utf8'));
for(const guide of guides){
  const route='/poradnik/'+guide.slug+'/';
  const published=guide.status==='published';
  check(routes.includes(route)===published,'Article sitemap status: '+route);
  check((await fetch(BASE+route)).status===(published?200:404),'Article HTTP status: '+route);
  check(!!docs.get('/poradnik/')(`.blog-post a[href="${route}"]`).length===published,'Article index link: '+route);
  if(published){
    const $=docs.get(route);
    check($('h1').text()===guide.title,'Article headline: '+route);
    check($('[data-article-toc] a').length===$('.article-body h2').length,'Article table of contents: '+route);
    check($('.article-cover img').attr('alt')===guide.imageAlt,'Article cover alt: '+route);
    const data=$('script[type="application/ld+json"]').toArray().map(el=>JSON.parse($(el).text())).find(ld=>ld['@type']==='Article');
    check(data?.author?.name===guide.author&&data?.headline===guide.title&&data?.datePublished===guide.datePublished,'Article schema matches visible content: '+route);
    check(!/[\u2013\u2014]/.test($('main').text()),'Forbidden punctuation: '+route);
  }
}

const browser=await puppeteer.launch({executablePath:'/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',headless:true});
try {
  const page=await browser.newPage();
  await page.emulateMediaFeatures([{name:'prefers-reduced-motion',value:'reduce'}]);
  await page.evaluateOnNewDocument(()=>localStorage.setItem('harmon-zgody-v2',JSON.stringify({version:2,analytics:false,ads:false,updatedAt:Date.now()})));
  const errors=[];page.on('pageerror',e=>errors.push(e.message));
  for(const width of [1440,1024,390,320]) {
    await page.setViewport({width,height:900});
    for(const route of routes) {
      await page.goto(BASE+route,{waitUntil:'networkidle0'});
      const overflow=await page.evaluate(()=>({width:innerWidth,body:document.documentElement.scrollWidth,offenders:[...document.querySelectorAll('main *')].filter(el=>el.getBoundingClientRect().right>innerWidth+2).slice(0,4).map(el=>el.tagName+':'+(el.className||el.textContent?.trim().slice(0,35)))}));
      check(overflow.body<=width+2, `Overflow ${width}px ${route}: ${JSON.stringify(overflow)}`);
      check(await page.$$eval('img',imgs=>imgs.every(img=>img.complete&&img.naturalWidth>0 || img.loading==='lazy')),'Broken images '+route);
      if (['/poradnik/','/pim-dla-dystrybutorow/','/poradnik/pim-a-erp/'].includes(route) && [1440,390].includes(width)) {
        await page.screenshot({path:path.join(artifacts,route.split('/').filter(Boolean).join('-')+'-'+width+'.png'),fullPage:true});
      }
    }
  }
  await page.setViewport({width:390,height:844});
  await page.goto(BASE+'/poradnik/',{waitUntil:'networkidle0'});
  await page.click('.nav-ham');
  await page.click('[data-if="menuOpen"] a[href="/pim-dla-dystrybutorow/"]');
  await page.waitForFunction(()=>location.pathname==='/pim-dla-dystrybutorow/');
  check(await page.$eval('h1',el=>el.textContent.includes('PIM dla dystrybutorów')),'Mobile navigation to B2B');
  await page.click('.distributor-hero [data-click="openModal"]');
  check(await page.$eval('[role="dialog"][aria-modal="true"]',el=>el.getBoundingClientRect().top>=0),'Mobile modal top is visible');
  await page.keyboard.press('Escape');
  await page.setViewport({width:1440,height:900});
  await page.goto(BASE+'/poradnik/',{waitUntil:'networkidle0'});
  await page.click('header [data-click="openModal"]');
  const fill=()=>page.evaluate(()=>{
    document.querySelectorAll('[data-submit="modalSubmit"] input').forEach(el=>{
      if(el.type==='checkbox') el.checked=true;
      else if(el.name==='email')el.value='local-test@example.test';
      else if(el.required)el.value='LOCAL TEST';
    });
  });
  const leads=()=>page.evaluate(()=>window.dataLayer.filter(e=>e[0]==='event'&&e[1]==='generate_lead').map(e=>e[2]));
  await fill();
  await page.setRequestInterception(true);
  let fail=true,posts=0;
  page.on('request',req=>{
    if(req.url()===BASE+'/mail.php') { posts++; return req.respond({status:fail?500:200,contentType:'application/json',body:JSON.stringify({ok:!fail})}); }
    req.continue();
  });
  await page.click('[data-submit="modalSubmit"] button[type=submit]');
  await page.waitForSelector('.form-blad');
  check((await leads()).length===0,'Failed form must not generate a lead');
  fail=false;
  await page.evaluate(()=>{
    const form=document.querySelector('[data-submit="modalSubmit"]');
    form.requestSubmit();form.requestSubmit();
  });
  await page.waitForFunction(()=>location.pathname==='/dziekujemy/');
  const events=await leads();
  check(events.length===1,'Successful form must generate exactly one lead');
  check(posts===2,'Duplicate pending submission sent an extra request');
  check(JSON.stringify(events[0])===JSON.stringify({form_name:'conversation',method:'website_form'}),'Lead includes unexpected data');
  check(await page.$$eval('script[src]',els=>els.every(el=>!el.src.includes('googletagmanager'))),'Local preview loaded GA');
  check(errors.length===0,'JS errors: '+errors.join('; '));
} finally { await browser.close(); }
if(failures.length) { console.error(failures.join('\n'));process.exitCode=1; }
else console.log(`PASS: ${routes.length} pages, internal links and anchors, metadata, drafts, desktop/mobile navigation, 4 viewport widths, form failure/success/deduplication, local analytics isolation. Screenshots: ${artifacts}`);
