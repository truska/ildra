const {chromium}=require('playwright');
const fs=require('node:fs');
const assert=require('node:assert/strict');
(async()=>{
 const directory=fs.realpathSync(process.argv[2]);
 assert.ok(directory.startsWith('/tmp/'));
 const browser=await chromium.launch({headless:true});
 try {
  for(const width of [1440,390]) {
   const page=await browser.newPage({viewport:{width,height:1000}});
   await page.route('**/*',r=>r.request().url().includes('bootstrap@5.3.2/dist/css')?r.fulfill({contentType:'text/css',body:fs.readFileSync('/tmp/ildra-bootstrap-5.3.2.min.css')}):r.abort());
   await page.setContent(fs.readFileSync(`${directory}/weekly-admin.html`,'utf8'));
   assert.ok(await page.getByText('Recipients prepared at send time.',{exact:true}).isVisible());
   assert.ok(await page.getByText('Needs attention',{exact:true}).isVisible());
   const recover=page.getByRole('button',{name:'Recover future occurrence',exact:true});
   const form=recover.locator('..');
   await form.evaluate(f=>f.addEventListener('submit',e=>{e.preventDefault();window.submission=Object.fromEntries(new FormData(f));}));
   await recover.click();
   assert.equal(await page.evaluate(()=>window.submission),undefined,'Recovery confirmation must be required');
   await form.locator('[name=confirm_occurrence]').check();await recover.click();
   const submitted=await page.evaluate(()=>window.submission);
   assert.equal(submitted.action,'recover_weekly');assert.equal(submitted.scheduled_at,'2026-12-14 09:30:00');assert.equal(submitted.csrf,'fixture-csrf');assert.equal(submitted.confirm_occurrence,'1');
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth),'Horizontal overflow');
   await page.setContent(fs.readFileSync(`${directory}/weekly-manager.html`,'utf8'));
   assert.equal(await page.getByRole('button',{name:'Recover future occurrence',exact:true}).count(),0);
   await page.close();
  }
  console.log('PASS: desktop/mobile weekly status, required recovery confirmation, date/CSRF form, restricted action visibility and responsive layout. Submissions intercepted; no network delivery.');
 } finally {await browser.close();}
})().catch(e=>{console.error(e);process.exit(1)});
