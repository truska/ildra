const {chromium}=require('playwright');
const fs=require('node:fs');
const assert=require('node:assert/strict');
(async()=>{
 const browser=await chromium.launch({headless:true});
 try{
  for(const viewport of [{width:1440,height:900},{width:390,height:844}]){
   const page=await browser.newPage({viewport});
   await page.setContent(fs.readFileSync('/tmp/ildra-migration-management.html','utf8'));
   await page.evaluate(()=>{window.submissions=[];document.addEventListener('submit',e=>{e.preventDefault();submissions.push({method:e.target.method,fields:[...new FormData(e.target)]})})});
   assert.equal(await page.locator('form[method=post]').count(),0);
   assert.equal(await page.locator('thead tr').count(),2);
   await page.locator('[name=progress]').selectOption('not_started');
   await page.locator('[name=invitation]').selectOption('sent');
   await page.locator('[name=first_name]').fill('Alex');
   await page.locator('[name=last_name]').fill('Smith');
   await page.locator('[name=email]').fill('example.test');
   await page.getByRole('button',{name:'Filter',exact:true}).click();
   let post=await page.evaluate(()=>submissions.at(-1));assert.equal(post.method,'get');
   for(const [key,value] of [['progress','not_started'],['invitation','sent'],['first_name','Alex'],['last_name','Smith'],['email','example.test']])assert(post.fields.some(([k,v])=>k===key&&v===value));
   await page.locator('#migration-population').selectOption('history');
   await page.getByRole('button',{name:'Filter',exact:true}).click();
   post=await page.evaluate(()=>submissions.at(-1));assert(post.fields.some(([k,v])=>k==='population'&&v==='history'));
   const sort=await page.locator('thead tr').first().getByRole('link',{name:/Surname/}).getAttribute('href');
   assert(sort.includes('sort=last_name')&&sort.includes('dir=desc'));
   await page.close();
  }
  console.log('PASS: desktop/mobile header filters submit together by GET, population control and surname sort link. Read-only offline fixture; no emails or account changes.');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1});
