const {chromium}=require('playwright');const fs=require('node:fs');const assert=require('node:assert/strict');
(async()=>{
 const fixture=process.argv[2];if(!fixture||!fs.realpathSync(fixture).startsWith('/tmp/'))throw new Error('Pass private /tmp popup fixture');
 const browser=await chromium.launch({headless:true});
 try{for(const width of [390,1440]){
  const page=await browser.newPage({viewport:{width,height:950}});await page.route('**/*',r=>r.abort());
  const button='<button type="button" data-entry-credit data-bs-toggle="modal" data-bs-target="#entryCreditModal" data-entry-id="99001" data-booking-ref="CREDIT-BOOKING" data-account="Paying Account (payer@example.invalid)" data-rider="Different Rider" data-price="£20.00" data-credit-token="fixture-token">Credit</button>';
  await page.setContent('<style>'+fs.readFileSync('/tmp/ildra-bootstrap-5.3.2.min.css','utf8')+'</style>'+button+fs.readFileSync(fixture,'utf8'));
  await page.addScriptTag({path:'/tmp/ildra-bootstrap-5.3.2.bundle.min.js'});
  await page.evaluate(()=>{document.querySelector('#entryCreditModal form').addEventListener('submit',e=>{e.preventDefault();window.creditSubmission=Object.fromEntries(new FormData(e.target));});});
  await page.locator('[data-entry-credit]').click();await page.locator('#entryCreditModal').waitFor({state:'visible'});
  assert.equal(await page.locator('#entry-credit-account').textContent(),'Paying Account (payer@example.invalid)');assert.equal(await page.locator('#entry-credit-rider').textContent(),'Different Rider');assert.equal(await page.locator('#entry-credit-booking').textContent(),'CREDIT-BOOKING');
  await page.getByRole('button',{name:'Cancel',exact:true}).click();await page.locator('#entryCreditModal').waitFor({state:'hidden'});assert.equal(await page.evaluate(()=>window.creditSubmission),undefined);
  await page.locator('[data-entry-credit]').click();await page.locator('#entry-credit-amount').fill('5.00');await page.locator('#entry-credit-reason').fill('Member rate adjustment');await page.getByRole('button',{name:'Apply Credit',exact:true}).click();
  const data=await page.evaluate(()=>window.creditSubmission);assert.equal(data.item_id,'99001');assert.equal(data.credit_amount,'5.00');assert.equal(data.credit_reason,'Member rate adjustment');assert.equal(data.credit_token,'fixture-token');
  assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));await page.close();
 }}finally{await browser.close();}
 console.log('PASS: credit popup context, partial amount, cancellation, submission and mobile/desktop layout.');
})().catch(e=>{console.error(e);process.exit(1)});
