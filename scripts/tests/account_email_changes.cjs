const {chromium}=require('playwright');
const fs=require('node:fs');
const assert=require('node:assert/strict');
(async()=>{
 const fixture=process.argv[2];
 if(!fixture || !fs.realpathSync(fixture).startsWith('/tmp/')) throw new Error('Pass private /tmp modal fixture');
 const browser=await chromium.launch({headless:true});
 try {
  for(const width of [390,1440]){
   const page=await browser.newPage({viewport:{width,height:850}});
   await page.route('**/*',r=>r.abort());
   await page.setContent('<style>'+fs.readFileSync('/tmp/ildra-bootstrap-5.3.2.min.css','utf8')+'</style>'+fs.readFileSync(fixture,'utf8'));
   await page.addScriptTag({path:'/tmp/ildra-bootstrap-5.3.2.bundle.min.js'});
   await page.evaluate(()=>{
    document.querySelector('form').addEventListener('submit',e=>{e.preventDefault(); window.submitted=Array.from(new FormData(e.target,e.submitter));});
    bootstrap.Modal.getOrCreateInstance(document.getElementById('accountEmailChangeModal')).show();
   });
   await page.locator('#accountEmailChangeModal').waitFor({state:'visible'});
   await page.locator('[name="email_change_ids[]"]').first().check();
   await page.locator('[value="selected"]').click();
   assert.equal((await page.evaluate(()=>window.submitted)).filter(([k])=>k==='email_change_ids[]').length,1);
   await page.locator('[value="all"]').click();
   assert((await page.evaluate(()=>window.submitted)).some(([k,v])=>k==='email_change_choice'&&v==='all'));
   await page.locator('[value="cancel"]').click();
   assert((await page.evaluate(()=>window.submitted)).some(([k,v])=>k==='email_change_choice'&&v==='cancel'));
   assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
   await page.close();
  }
 } finally {await browser.close();}
 console.log('Email confirmation: mobile/desktop selection, Update all, Cancel and overflow checks passed.');
})().catch(e=>{console.error(e);process.exit(1)});
