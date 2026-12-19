const {chromium}=require('playwright');
const fs=require('node:fs');
const assert=require('node:assert/strict');
(async()=>{
 const fixture=process.argv[2];if(!fixture||!fs.realpathSync(fixture).startsWith('/tmp/'))throw Error('Pass /tmp campaign report fixture');
 const browser=await chromium.launch({headless:true});
 try{for(const width of [390,1440]){
  const page=await browser.newPage({viewport:{width,height:1000}});await page.route('**/*',r=>r.abort());
  await page.setContent(fs.readFileSync(fixture,'utf8'));await page.addStyleTag({path:'/tmp/ildra-bootstrap-5.3.2.min.css'});
  await page.evaluate(()=>{window.submissions=[];document.querySelectorAll('form').forEach(form=>form.addEventListener('submit',e=>{e.preventDefault();window.submissions.push(Object.fromEntries(new FormData(form)));}));});
  assert((await page.locator('body').textContent()).includes('Completed with errors'));assert((await page.locator('body').textContent()).includes('Sent: 2 · Skipped: 1 · Failed: 1 · Uncertain: 1'));
  const uncertain=page.locator('tbody tr').filter({hasText:'Uncertain'});assert.equal(await uncertain.count(),1);assert.equal(await uncertain.locator('input[name="recipient_ids[]"]').count(),0);
  assert.equal(await page.locator('tbody tr').filter({hasText:'Accepted.'}).locator('input[name="recipient_ids[]"]').count(),0);
  await page.locator('input[name="recipient_ids[]"]').first().check();await page.getByRole('button',{name:'Review selected unresolved recipients for retry'}).click();
  assert.equal((await page.evaluate(()=>window.submissions))[0].action,'preview_retry');
  await uncertain.locator('summary').click();await uncertain.locator('select[name="decision"]').selectOption('not_accepted');await uncertain.locator('textarea[name="reason"]').fill('Provider evidence confirms no acceptance.');
  await uncertain.getByRole('button',{name:'Save reviewed result'}).click();assert.equal((await page.evaluate(()=>window.submissions)).length,1,'Evidence checkbox not required');
  await uncertain.locator('input[name="reviewed"]').check();await uncertain.getByRole('button',{name:'Save reviewed result'}).click();
  const reviewed=(await page.evaluate(()=>window.submissions))[1];assert.equal(reviewed.action,'resolve');assert.equal(reviewed.decision,'not_accepted');assert(reviewed.csrf);
  assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'Report overflows viewport');await page.close();
 }}finally{await browser.close();}
 console.log('PASS: desktop/mobile completion totals, history/review controls, no successful/uncertain retry selection, explicit evidence confirmation and overflow. Network/form submissions intercepted.');
})().catch(e=>{console.error(e);process.exit(1)});
