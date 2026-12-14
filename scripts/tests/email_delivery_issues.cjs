const {chromium}=require('playwright');
const fs=require('node:fs');
const assert=require('node:assert/strict');
(async()=>{
 const browser=await chromium.launch({headless:true});
 try {
  for(const viewport of [{width:1400,height:900},{width:390,height:844}]) {
   const page=await browser.newPage({viewport});
   const load=async(name)=>{
    await page.setContent(fs.readFileSync('/tmp/ildra-email-issues/'+name+'.html','utf8'));
    await page.evaluate(()=>{window.posts=[];document.addEventListener('submit',e=>{e.preventDefault();posts.push([...new FormData(e.target,e.submitter)])})});
   };
   await load('list');
   const boxes=page.locator('[name="addresses[]"]');const count=await boxes.count();assert(count>1);
   await page.getByLabel('Select all addresses on this page',{exact:true}).check();
   assert.equal(await boxes.evaluateAll(bs=>bs.filter(b=>b.checked).length),count);
   await boxes.first().uncheck();
   assert(await page.locator('#issue-select-all').evaluate(el=>el.indeterminate));
   await page.getByRole('button',{name:'Turn off Ride Reminders and Updates',exact:true}).click();
   let posted=await page.evaluate(()=>posts.at(-1));
   assert.equal(posted.filter(([key])=>key==='addresses[]').length,count-1);
   assert(posted.some(([k,v])=>k==='csrf'&&v));assert(posted.some(([k,v])=>k==='action'&&v==='review'));
   await page.getByLabel('Select all addresses on this page',{exact:true}).check();
   await page.getByLabel('Select all addresses on this page',{exact:true}).uncheck();
   assert.equal(await boxes.evaluateAll(bs=>bs.filter(b=>b.checked).length),0);
   const headers=await page.locator('thead th').allTextContents();
   assert.deepEqual(headers.slice(1),['Name','Email address','Reason','Last failure','Failures','Related mailings']);
   assert.equal(await page.getByRole('link',{name:'Alex Account',exact:true}).count(),1);
   const detail=page.locator('.issue-diagnostic').first();
   assert.equal(await detail.getAttribute('open'),null);
   await detail.locator('summary').click();assert.notEqual(await detail.getAttribute('open'),null);
   await page.locator('#issue-reason-filter').selectOption('mailbox_full');
   await page.getByText('More filters',{exact:true}).click();
   await page.locator('#issue-type').selectOption('temporary');
   await page.locator('#issue-from').fill('2026-12-01');await page.locator('#issue-to').fill('2026-12-08');
   await page.getByRole('button',{name:'Filter',exact:true}).click();
   posted=await page.evaluate(()=>posts.at(-1));assert(posted.some(([k,v])=>k==='type'&&v==='temporary'));
   assert(posted.some(([k,v])=>k==='reason'&&v==='mailbox_full'));
   assert(!posted.some(([k])=>k==='addresses[]'));
   await load('confirm');
   assert.equal(await page.locator('[name="addresses[]"]').count(),0);
   assert((await page.textContent('body')).includes('bad@example.test'));
   assert((await page.textContent('body')).includes('Account #1'));
   assert((await page.textContent('body')).includes('Person #11'));
   assert((await page.textContent('body')).includes('operational emails continue normally'));
   await page.locator('#issue-reason').fill('Reviewed explicit nonexistent mailbox feedback');
   await page.getByRole('button',{name:'Confirm: Turn off Ride Reminders and Updates',exact:true}).click();
   posted=await page.evaluate(()=>posts.at(-1));
   assert(posted.some(([k,v])=>k==='action'&&v==='confirm'));
   assert(posted.some(([k,v])=>k==='review_token'&&v==='fixture-review'));
   assert(posted.some(([k,v])=>k==='reason'&&v.includes('Reviewed explicit')));
   assert.equal(await page.getByRole('link',{name:'Cancel',exact:true}).count(),1);
   await page.close();
  }
  console.log('PASS: desktop/mobile current-page selection, mixed checkbox state, filter payloads and exact confirmation controls. Browser submissions intercepted; no real changes or emails.');
 } finally {await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1});
