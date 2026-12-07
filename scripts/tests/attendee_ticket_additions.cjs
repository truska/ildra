const {chromium}=require('playwright'),fs=require('node:fs'),assert=require('node:assert/strict');
(async()=>{
 const dir=process.argv[2];assert.ok(fs.realpathSync(dir).startsWith('/tmp/'));const browser=await chromium.launch({headless:true});
 try{for(const width of [1440,390]){
  const page=await browser.newPage({viewport:{width,height:800}});
  await page.setContent(fs.readFileSync(dir+'/add-ticket.html','utf8'));
  assert.equal(await page.locator('[name="event_row_price[id701]"]').isDisabled(),true);
  assert.equal(await page.locator('[name=ticket_price]').isEnabled(),true);
  await page.locator('[name=ticket_code]').fill('CHILD');await page.locator('[name=ticket_name]').fill("Child's Dinner");await page.locator('[name=ticket_price]').fill('11.90');
  const posted=await page.locator('#add-attendee-ticket-form').evaluate(form=>Object.fromEntries(new FormData(form)));
  assert.equal(posted.action,'add_attendee_ticket');assert.equal(posted.ticket_price,'11.90');assert.equal(posted.event_id,'9001');assert.ok(posted.csrf);assert.equal(Object.keys(posted).some(key=>key.startsWith('event_row_')),false);
  await page.locator('[name=ticket_price]').fill('-1');assert.equal(await page.locator('[name=ticket_price]').evaluate(input=>input.checkValidity()),false);
  await page.close();
 }console.log('PASS: desktop/mobile independent add-ticket form, locked existing prices, £11.90 submission, event/CSRF binding and negative-price validation.');}finally{await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
