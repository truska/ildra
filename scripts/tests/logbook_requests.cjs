const {chromium}=require('playwright');
const fs=require('node:fs');
const assert=require('node:assert/strict');
(async()=>{
 const dir=process.argv[2];if(!dir||!fs.realpathSync(dir).startsWith('/tmp/'))throw new Error('Pass /tmp fixture directory');
 const browser=await chromium.launch({headless:true});
 try{
  for(const width of [390,1440]){
   const page=await browser.newPage({viewport:{width,height:950}});await page.route('**/*',r=>r.abort());
   const load=async name=>{await page.setContent(fs.readFileSync(`${dir}/${name}.html`,'utf8'));await page.addStyleTag({path:'/tmp/ildra-bootstrap-5.3.2.min.css'});await page.addScriptTag({path:'/tmp/ildra-bootstrap-5.3.2.bundle.min.js'});await page.evaluate(()=>{window.submissions=[];document.querySelectorAll('form').forEach(form=>form.addEventListener('submit',e=>{e.preventDefault();window.submissions.push([...new FormData(e.target).entries()]);}));});};
   await load('pending');
   assert.equal(await page.locator('input[name="purchase_ids[]"]:checked').count(),1);
   assert.equal(await page.getByRole('button',{name:'Confirm Requested',exact:true}).count(),0);
   await page.getByRole('button',{name:'Display Report',exact:true}).click();
   const data=await page.evaluate(()=>window.submissions[0]);assert(data.some(([k,v])=>k==='purchase_ids[]'&&v==='99006'));assert(data.some(([k,v])=>k==='action'&&v==='prepare_report'));assert(data.some(([k,v])=>k==='csrf'&&v));
   assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'Pending list overflows');
   await load('report');
   assert.equal(await page.locator('input[name="purchase_ids[]"]').count(),0);
   const headers=await page.locator('#logbook-request-report th').evaluateAll(nodes=>nodes.map(node=>node.innerText.replace(/\s+/g,' ').trim()));assert.deepEqual(headers,['Year','Type','Horse name','Qualification','Birth Year','Sex','Height','Colour','Passport Number','Owner name','Email']);
   assert((await page.locator('#logbook-request-report').textContent()).includes('2015'));assert.equal(await page.locator('#logbook-request-report tbody tr').first().locator('td').nth(5).textContent(),'M');
   // Cancelling print still opens a question, never a state-changing submission.
   await page.evaluate(()=>{window.print=()=>window.dispatchEvent(new Event('afterprint'));});
   await page.getByRole('button',{name:'Print / Save PDF'}).click();await page.locator('#confirmLogbookRequest').waitFor({state:'visible'});
   assert.equal(await page.evaluate(()=>window.submissions.length),0);
   await page.getByRole('button',{name:'Not yet',exact:true}).click();await page.locator('#confirmLogbookRequest').waitFor({state:'hidden'});
   assert.equal(await page.evaluate(()=>window.submissions.length),0);
   // Screenshot users can confirm directly; only the final explicit button submits.
   await page.getByRole('button',{name:'Confirm Requested',exact:true}).click();await page.locator('#confirmLogbookRequest').waitFor({state:'visible'});
   await page.getByRole('button',{name:'Yes, mark Requested',exact:true}).click();
   const confirmed=await page.evaluate(()=>window.submissions);assert.equal(confirmed.length,1);assert(confirmed[0].some(([k,v])=>k==='action'&&v==='confirm_requested'));assert(confirmed[0].some(([k,v])=>k==='preview_key'&&v.length===48));
   if(width===1440){await page.getByRole('button',{name:'Not yet',exact:true}).click();await page.locator('#confirmLogbookRequest').waitFor({state:'hidden'});await page.locator('.modal-backdrop').waitFor({state:'detached'});await page.locator('#logbook-request-report').screenshot({path:`${dir}/report.png`});}
   assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'Report overflows');
   await load('saved');assert.equal(await page.locator('.request-user-name').count(),1);assert.equal(await page.locator('.request-user-name').textContent(),'User: Jane Owner');assert((await page.locator('.request-owner').first().textContent()).includes('Horse Owner'));if(width===1440)assert((await page.locator('#logbook-request-report').boundingBox()).width<=719);assert.equal(await page.getByRole('button',{name:'Confirm Requested',exact:true}).count(),0);
   await page.evaluate(()=>{window.printCalls=0;window.print=()=>{window.printCalls++;};});
   await page.getByRole('button',{name:'Print / Save PDF'}).click();await page.getByRole('button',{name:'Print / Save PDF'}).click();assert.equal(await page.evaluate(()=>window.printCalls),2);assert.equal(await page.evaluate(()=>window.submissions.length),0);
   await page.emulateMedia({media:'print'});
   assert(await page.locator('#logbook-request-report').isVisible());assert(!(await page.locator('aside').isVisible()));assert(!(await page.getByRole('button',{name:'Print / Save PDF'}).isVisible()));
   assert.equal(await page.locator('#logbook-request-report tbody tr').count(),2);
   if(width===1440)await page.pdf({path:`${dir}/saved-request.pdf`,preferCSSPageSize:true});
   await page.emulateMedia({media:'screen'});
   assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'Saved report overflows');
   // Long values must grow/wrap naturally, without clipping or stretching the whole page.
   await load('saved');
   const shortWidth=(await page.locator('.logbook-request-table').boundingBox()).width;
   await page.evaluate(()=>{const cells=document.querySelector('#logbook-request-report tbody tr').cells;cells[2].textContent='A Horse With A Very Long Registered Name And Additional Breeding Details';cells[9].textContent='A Very Long Recorded Owner Name With Several Additional Family Names';cells[10].textContent='an.extremely.long.registered.owner.email.address@example-with-a-very-long-domain.invalid';});
   const longWidth=(await page.locator('.logbook-request-table').boundingBox()).width;
   assert(longWidth>=shortWidth-1,'Long details did not receive available width');
   assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'Long details overflow the page');
   assert(await page.locator('#logbook-request-report tbody tr').first().locator('td').evaluateAll(cells=>cells.every(cell=>cell.scrollWidth<=cell.clientWidth+1)),'Long details clipped inside cells');
   if(width===1440)await page.locator('#logbook-request-report').screenshot({path:`${dir}/long-report.png`});
   await load('empty');assert.equal(await page.getByRole('button',{name:'Display Report',exact:true}).count(),0);
   await page.close();
  }
 }finally{await browser.close();}
 console.log('PASS: desktop/mobile display-first flow, required report columns, print cancellation without submission, screenshot confirmation, saved reprints, print/PDF layout and empty state. All network requests blocked.');
})().catch(e=>{console.error(e);process.exit(1);});
