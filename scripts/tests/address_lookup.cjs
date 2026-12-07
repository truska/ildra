const {chromium}=require('playwright'),fs=require('node:fs'),assert=require('node:assert/strict');
(async()=>{
 const browser=await chromium.launch({headless:true});
 try {for(const width of [1440,390]) {
  const page=await browser.newPage({viewport:{width,height:800}});let finds=0,resolves=0,fail=false;
  const errors=[];page.on('pageerror',error=>errors.push(error.message));
  await page.route('**/*',route=>{
   if(route.request().url().endsWith('/lookup')) {
    const data=new URLSearchParams(route.request().postData());assert.equal(data.get('csrf'),'fixture-csrf');
    let reply;
    if(data.get('action')==='find') {finds++;reply=fail?{status:'error',message:'Enter manually.'}:{status:'ready',hits:[{id:'paf_fixture',suggestion:'1 Test Street, Belfast'},{id:'paf_other',suggestion:'2 Test Street, Belfast'}]};}
    else {resolves++;assert.equal(data.get('id'),'paf_fixture');reply={status:'ready',address:'1 Test Street\nBelfast',postcode:'BT1 1AA'};}
    return route.fulfill({contentType:'application/json',body:JSON.stringify(reply)});
   }
   return route.fulfill({contentType:'text/html',body:'<html><body><form data-address-lookup><input name="csrf" value="fixture-csrf" type="hidden"><input name="postcode" value="BT1 1AA"><textarea name="address">Saved Street</textarea></form></body></html>'});
  });
  await page.goto('http://address.test/');
  await page.addScriptTag({content:'Object.defineProperty(document.currentScript,"dataset",{value:{endpoint:"http://address.test/lookup"}});'+fs.readFileSync('assets/address_lookup.js','utf8')});
  const postcode=page.locator('[name=postcode]'),address=page.locator('[name=address]'),change=page.getByRole('button',{name:'Change address'}),search=page.getByRole('searchbox'),first=page.getByRole('button',{name:'1 Test Street, Belfast',exact:true});
  assert.equal(finds,0);assert.equal(resolves,0);assert.equal(await search.isVisible(),false);
  await address.focus();await postcode.focus();assert.equal(finds,0);assert.equal(resolves,0);
  await change.click();assert.equal(finds,0);assert.equal(resolves,0);
  await search.fill('12');await page.waitForTimeout(450);assert.equal(finds,0);
  await search.fill('1 Test');await first.waitFor({state:'visible'});assert.equal(finds,1);assert.equal(resolves,0);
  await search.press('ArrowDown');assert.equal(await first.evaluate(el=>el===document.activeElement),true);
  await first.press('ArrowDown');assert.equal(resolves,0);
  await page.getByRole('button',{name:'2 Test Street, Belfast',exact:true}).press('ArrowUp');
  await first.press('Enter');await search.waitFor({state:'hidden'});assert.equal(await address.inputValue(),'1 Test Street\nBelfast');assert.equal(await postcode.inputValue(),'BT1 1AA');assert.equal(resolves,1);
  await change.click();await search.fill('1 Test');await first.waitFor({state:'visible'});assert.equal(finds,1);
  await first.click();await search.waitFor({state:'hidden'});assert.equal(resolves,1);
  await change.click();fail=true;await search.fill('Unmatched');await page.waitForFunction(()=>document.querySelector('[role=status]').textContent==='Enter manually.');await address.fill('Manual address');assert.equal(await address.inputValue(),'Manual address');
  await page.evaluate(()=>{const f=document.querySelector('form');f.querySelector('[name=postcode]').value='D02 X285';f.querySelector('[name=address]').value='Saved Dublin';f.dispatchEvent(new Event('address-person-changed'));});
  assert.equal(await search.isVisible(),false);assert.equal(finds,2);assert.equal(resolves,1);
  await change.click();assert.equal(await page.getByLabel('Address search country').inputValue(),'IRL');assert.equal(finds,2);
  assert.deepEqual(errors,[]);await page.close();
 }console.log('PASS: desktop/mobile saved addresses/focus/change use zero requests; debounced suggestions, keyboard browsing spends no credit, deliberate selection resolves once, repeat selection cached, manual fallback and rider switch.');}finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
