const {chromium} = require('playwright');
const fs = require('node:fs');
const assert = require('node:assert/strict');
(async () => {
  const detail = fs.readFileSync('admin/dev_task.php','utf8');
  const statusScript = detail.match(/<script>([\s\S]*?syncArchiveConfirmation[\s\S]*?)<\/script>/)[1];
  const bootstrap = fs.readFileSync('admin/_bootstrap.php','utf8');
  const modalStart=bootstrap.indexOf('<div class="modal fade" id="sharedConfirmModal"');
  const scriptStart=bootstrap.indexOf('<script>',modalStart);
  const modal=bootstrap.slice(modalStart,scriptStart);
  const sharedScript=bootstrap.slice(scriptStart+8,bootstrap.indexOf('</script>',scriptStart));
  const archiveSource=fs.readFileSync('admin/archive_dev_tasks.php','utf8');
  const forms=[...archiveSource.matchAll(/<form method="post"[\s\S]*?<\/form>/g)].map(m=>m[0].replace(/<\?php[\s\S]*?\?>/g,p=>p.includes('csrf_input')?'<input name="csrf" value="fixture-token">':'Fixture task'));
  const statusForm='<form method="post" id="status-form"><input name="csrf" value="fixture-token"><select name="status" id="task-status"><option value="open">Open</option><option value="archived">Archived</option></select><button id="update-dev-task" name="action" value="save_task">Update Task</button></form>';
  const stub=`window.bootstrap={Modal:{getOrCreateInstance(el){return{show(){el.hidden=false},hide(){el.hidden=true;el.dispatchEvent(new Event('hidden.bs.modal'))}}}}};document.addEventListener('click',e=>{if(e.target.matches('[data-bs-dismiss="modal"]'))bootstrap.Modal.getOrCreateInstance(document.getElementById('sharedConfirmModal')).hide()});`;
  const browser=await chromium.launch({headless:true});
  try {
    for (const viewport of [{width:1280,height:900},{width:390,height:844}]) {
      const page=await browser.newPage({viewport});
      const errors=[];page.on('pageerror',e=>errors.push(e.message));
      await page.setContent(statusForm+forms.join('')+modal+`<script>${stub}</script><script>${statusScript}</script><script>${sharedScript}</script><script>window.submissions=[];document.addEventListener('DOMContentLoaded',()=>document.addEventListener('submit',e=>{if(!e.defaultPrevented){e.preventDefault();submissions.push(Object.fromEntries(new FormData(e.target)))}}));</script>`);
      await page.locator('#sharedConfirmModal').evaluate(el=>el.hidden=true);
      for (const selector of ['#update-dev-task','form:has(input[value="purge"]) button']) {
        if(selector.startsWith('#'))await page.selectOption('#task-status','archived');
        const before=await page.evaluate(()=>submissions.length);
        await page.locator(selector).click();
        const confirm=page.locator('#sharedConfirmButton');
        await page.locator('#sharedConfirmModal').waitFor({state:'visible'});
        assert.equal(await page.evaluate(()=>submissions.length),before);
        const text=page.locator('#sharedConfirmModal input[type="text"]');
        if (selector.startsWith('#')) {
          assert.equal(await confirm.isDisabled(),false);
          assert.equal(await text.isVisible(),false,'Archive needs a confirmation button only');
        } else {
          assert.equal(await confirm.isDisabled(),true);
          await text.fill('delete');assert.equal(await confirm.isDisabled(),true);
          await text.fill('DELETE');assert.equal(await confirm.isDisabled(),false);
        }
        await confirm.click();
        assert.equal(await page.evaluate(()=>submissions.length),before+1);
        if (!selector.startsWith('#')) assert.equal(await page.evaluate(()=>submissions.at(-1).delete_confirmation),'DELETE');
      }
      await page.selectOption('#task-status','open');
      assert.equal(await page.locator('#update-dev-task').getAttribute('data-confirm-message'),null);
      await page.locator('#update-dev-task').click();
      assert.equal(await page.evaluate(()=>submissions.at(-1).status),'open');
      assert.deepEqual(errors,[]);
      await page.close();
    }
    console.log('Desktop/mobile task archive and purge confirmations passed; submissions intercepted.');
  } finally { await browser.close(); }
})().catch(e=>{console.error(e);process.exit(1);});
