const {chromium}=require('playwright'),fs=require('node:fs'),assert=require('node:assert/strict');
(async()=>{
 const dir=process.argv[2];assert.ok(fs.realpathSync(dir).startsWith('/tmp/'));const browser=await chromium.launch({headless:true});
 try{for(const width of [1440,390]){
  const page=await browser.newPage({viewport:{width,height:1000}}),errors=[];page.on('pageerror',error=>errors.push(error.message));
  await page.route('**/*',route=>{
   const url=route.request().url();
   if(url.includes('bootstrap@5.3.2/dist/css'))return route.fulfill({contentType:'text/css',body:fs.readFileSync('/tmp/ildra-bootstrap-5.3.2.min.css')});
   if(url.split('?')[0].endsWith('/assets/attendee_booking.js'))return route.fulfill({contentType:'application/javascript',body:fs.readFileSync('assets/attendee_booking.js')});
   if(url.includes('/event.php'))return route.fulfill({contentType:'text/html',body:fs.readFileSync(dir+'/attendee.html')});return route.abort();
  });
  await page.goto('http://attendee.test/event.php?id=990001');
  const cards=page.locator('.attendee'),first=cards.nth(0),menu=(card,id)=>card.locator(`input[name*="[choices][${id}]"]`).locator('..').locator('..');
  assert.equal(await first.locator('[data-attendee-component]:visible').count(),0);
  await first.locator('select').selectOption('11');
  assert.equal(await first.locator('[data-attendee-component]:visible').count(),3);
  assert.equal(await menu(first,3).isVisible(),false);
  assert.equal(await first.locator('input[value="201"]').evaluate(el=>el.checkValidity()),false);
  await first.locator('input[value="101"]').check();await first.locator('input[value="201"]').check();
  await page.locator('input[value="501"]').check();assert.equal(await page.locator('#entry-total').textContent(),'£30.00');
  await page.locator('#add-attendee').click();const child=cards.nth(1);
  await child.locator('[name$="[first_name]"]').fill('Child');await child.locator('[name$="[last_name]"]').fill('Fixture');await child.locator('select').selectOption('12');
  assert.equal(await menu(child,1).isVisible(),false);assert.equal(await menu(child,3).isVisible(),true);
  await child.locator('input[value="301"]').check();assert.equal(await page.locator('#entry-total').textContent(),'£40.00');
  await page.locator('#add-attendee').click();await cards.nth(2).locator('select').selectOption('12');await cards.nth(2).locator('[name$="[first_name]"]').fill('Second Child');await cards.nth(2).locator('[name$="[last_name]"]').fill('Fixture');await cards.nth(2).locator('input[value="301"]').check();
  await cards.nth(1).locator('.remove-attendee').click();assert.equal(await page.locator('[name="attendees[1][ticket]"]').count(),1);assert.equal(await page.locator('[name="attendees[2][ticket]"]').count(),0);
  await first.locator('select').selectOption('12');assert.equal(await first.locator('input[value="201"]').isChecked(),false);assert.equal(await first.locator('input[value="201"]').isDisabled(),true);
  await first.locator('input[value="301"]').check();assert.equal(await page.locator('#entry-total').textContent(),'£22.00');
  const fields=await page.locator('#attendee-form').evaluate(form=>[...new FormData(form).keys()]);assert.ok(!fields.includes('attendees[0][choices][2]'));
  await first.locator('select').selectOption('11');assert.equal(await first.locator('input[value="201"]').isChecked(),false);
  await first.locator('input[value="101"]').check();await first.locator('input[value="202"]').check();assert.equal(await page.locator('#entry-total').textContent(),'£37.00');
  await page.evaluate(()=>document.getElementById('attendee-form').addEventListener('submit',event=>{event.preventDefault();window.submitted=[...new FormData(event.target).entries()];}));
  await page.getByRole('button',{name:'Add to basket',exact:true}).click();assert.ok(await page.evaluate(()=>Array.isArray(window.submitted)));
  assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth),true);
  await page.screenshot({path:dir+'/menus-'+width+'.png',fullPage:true});assert.deepEqual(errors,[]);await page.close();
 }
 const admin=await browser.newPage();await admin.setContent('<table><tbody id="pricingRowsTbody"><tr><td><input name="event_row_class_name[0]" value="Adult Awards Dinner"><input name="event_row_class_code[0]" value="ADULT"><input type="hidden" name="event_row_enabled[0]" value="0"><input type="checkbox" name="event_row_enabled[0]" checked></td></tr><tr><td><input name="event_row_class_name[1]" value="Child fixture ticket"><input name="event_row_class_code[1]" value="CHILD"><input type="checkbox" name="event_row_enabled[1]" checked></td></tr></tbody></table><div id="rules"></div>');
 await admin.addScriptTag({content:fs.readFileSync('assets/attendee_ticket_admin.js','utf8')});
 await admin.evaluate(()=>{window.block={type:'component',component_id:1,enabled:true};window.renderAttendeeTicketRules(document.getElementById('rules'),window.block,()=>{});});
 await admin.getByLabel('Show this menu for all ticket types').uncheck();await admin.getByLabel('Child fixture ticket',{exact:true}).check();assert.deepEqual(await admin.evaluate(()=>window.block.ticket_keys),['CHILD']);
 await admin.getByLabel('Adult Awards Dinner',{exact:true}).check();assert.deepEqual(await admin.evaluate(()=>window.block.ticket_keys),['ADULT','CHILD']);
 await admin.getByLabel('Show this menu for all ticket types').check();assert.equal(await admin.evaluate(()=>window.block.ticket_keys),null);
 await admin.close();console.log('PASS: desktop/mobile mixed tickets/menu visibility, required applicable choices, cleared/disabled hidden choices, penny totals, add/remove unique attendee indices, valid submission and admin ticket configuration.');
 }finally{await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
