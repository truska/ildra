<?php
declare(strict_types=1);
require __DIR__.'/_bootstrap.php';
require_once __DIR__.'/../logbook_requests.php';
if (!logbookRequestsAllowed($currentUser)) { http_response_code(403); exit('You do not have access to logbook requests.'); }
ensureHorsesTables($pdo);
ensureHorseLogbookTables($pdo);
ensureLogbookRequestTables($pdo);
foreach (($_SESSION['logbook_request_previews']??[]) as $oldKey=>$offer) {
    if ($offer['expires']<time()) unset($_SESSION['logbook_request_previews'][$oldKey]);
}
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    try {
        if (!csrf_is_valid($_POST['csrf']??null)) throw new RuntimeException('Your form has expired. Refresh the page.');
        $action=(string)($_POST['action']??'');
        if ($action==='prepare_report') {
            $ids=$_POST['purchase_ids']??[];
            if (!is_array($ids) || !$ids) throw new RuntimeException('Select at least one logbook.');
            $ids=array_values(array_unique(array_map('intval',$ids)));sort($ids,SORT_NUMERIC);$available=[];
            foreach (pendingLogbookRequests($pdo) as $row) $available[(int)$row['purchase_id']]=$row;
            $rows=[];$expected=[];
            foreach ($ids as $id) {
                if (!isset($available[$id])) throw new RuntimeException('The list has changed. Review the remaining logbooks.');
                $rows[]=$available[$id];$expected[$id]=logbookRequestFingerprint($available[$id]);
            }
            // Retain several previews for screenshots/printing; creating one marks nothing.
            while (count($_SESSION['logbook_request_previews']??[])>=10) array_shift($_SESSION['logbook_request_previews']);
            $key=bin2hex(random_bytes(24));
            $_SESSION['logbook_request_previews'][$key]=['user_id'=>(int)$currentUser['id'],'expires'=>time()+7200,'rows'=>$rows,'expected'=>$expected];
            header('Location: logbook_requests.php?preview='.$key);exit;
        } elseif ($action==='confirm_requested') {
            $key=(string)($_POST['preview_key']??'');$offer=$_SESSION['logbook_request_previews'][$key]??null;
            if (!$offer || (int)$offer['user_id']!==(int)$currentUser['id']) throw new RuntimeException('This report has expired. Return to the list and prepare it again.');
            $id=createLogbookRequest($pdo,$currentUser,array_keys($offer['expected']),$key,$offer['expected']);
            header('Location: logbook_requests.php?request_id='.$id);exit;
        } else throw new RuntimeException('Unknown request action.');
    } catch (Throwable $e) {
        $message=$e instanceof PDOException ? 'Could not save this request. Please refresh and try again.' : $e->getMessage();
        $alerts[]=['type'=>'danger','message'=>$message];
    }
}
$requestId=max(0,(int)($_GET['request_id']??0));
$batch=$requestId>0?fetchLogbookRequest($pdo,$requestId):null;
if ($requestId>0 && !$batch) { http_response_code(404); exit('Logbook request not found.'); }
$key=(string)($_GET['preview']??'');$offer=$_SESSION['logbook_request_previews'][$key]??null;
if ($key!=='' && (!$offer || (int)$offer['user_id']!==(int)$currentUser['id'])) {
    $alerts[]=['type'=>'warning','message'=>'This report has expired. Prepare it again from the unrequested list.'];$key='';$offer=null;
}
$isPreview=!$batch && $offer!==null;
$isReport=$batch || $isPreview;
$items=$batch?$batch['items']:($isPreview?$offer['rows']:pendingLogbookRequests($pdo));
$historyPage=max(1,min(100000,(int)($_GET['history_page']??1)));$offset=($historyPage-1)*25;
$history=$pdo->query('SELECT r.id,r.requested_at,r.requested_by_name,COUNT(i.id) AS total FROM horse_logbook_requests r JOIN horse_logbook_request_items i ON i.request_id=r.id GROUP BY r.id ORDER BY r.id DESC LIMIT 26 OFFSET '.$offset)->fetchAll();
$more=count($history)>25;$history=array_slice($history,0,25);
admin_layout_start('Request Logbooks','horses');
?>
<style>
#logbook-request-report { width:190mm; max-width:100%; box-sizing:border-box; background:#fff; }
#logbook-request-report h4 { font-size:1.15rem; }
#logbook-request-report p { margin-bottom:.5rem; }
.logbook-request-table { width:auto; max-width:100%; table-layout:auto; font-size:.75rem; line-height:1.3; }
.logbook-request-table th { white-space:normal; }
.logbook-request-table .request-short { white-space:nowrap; }
.logbook-request-table > :not(caption) > * > * { padding:.25rem .3rem; }
.logbook-request-table td { vertical-align:top; overflow-wrap:anywhere; }
.logbook-request-table .request-user-name { display:block; margin-top:.15rem; font-size:.92em; }
<?php if ($isReport): ?>
.admin-shell { display:block !important; }
.admin-sidebar, .admin-mobilebar, .admin-sidebar-overlay { display:none !important; }
.admin-content { padding:1rem !important; }
<?php endif; ?>
@media print {
    @page { size:A4 portrait; margin:10mm; }
    body > :not(.admin-shell) { display:none !important; }
    .admin-shell { display:block !important; }
    .admin-shell > :not(.admin-content) { display:none !important; }
    .admin-content { padding:0 !important; margin:0 !important; }
    .admin-content > :not(.logbook-request-form) { display:none !important; }
    .logbook-request-form > :not(#logbook-request-report) { display:none !important; }
    #logbook-request-report { width:100%; max-width:none; color:#000; background:#fff; }
    #logbook-request-report .table-responsive { overflow:visible; }
    #logbook-request-report .request-selection { display:none; }
    #logbook-request-report tr { break-inside:avoid; }
    .logbook-request-table { font-size:8pt; min-width:0; }
    .logbook-request-table td { overflow-wrap:anywhere; }
}
</style>
<?php echo render_back_navigation('horses.php','Back to Horses','Horse navigation'); ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h5 class="mb-0">Request Logbooks</h5>
    <?php if ($isReport): ?><div class="d-flex flex-wrap gap-2">
        <a class="btn btn-outline-secondary" href="logbook_requests.php">Unrequested Logbooks</a>
        <button type="button" class="btn btn-outline-secondary" onclick="window.print()">Print / Save PDF</button>
        <?php if ($isPreview): ?><button type="button" class="btn btn-success" data-bs-toggle="modal" data-bs-target="#confirmLogbookRequest">Confirm Requested</button><?php endif; ?>
    </div><?php endif; ?>
</div>
<?php if ($batch): ?>
<div class="alert alert-success">Request #<?php echo (int)$batch['id']; ?> is confirmed. These logbooks will not appear in the next request. You can print or share this saved report again. No email has been sent by the website.</div>
<?php elseif ($isPreview): ?>
<div class="alert alert-info">Nothing is marked Requested yet. Screenshot this report, or use Print / Save PDF. Once you have the copy you need, choose <strong>Confirm Requested</strong>. If printing fails or you cancel, leave it unconfirmed.</div>
<?php else: ?>
<p>Select the logbooks to include, then choose <strong>Display Report</strong>. Nothing is marked Requested until you confirm from that report.</p>
<p class="small text-muted">The first list may include earlier purchases already handled outside this tool. Review the years before confirming. Imported history without a purchase date and archived horses are excluded. “Not recorded” means New/Renewal was not saved with that purchase.</p>
<?php endif; ?>
<form method="post" class="logbook-request-form">
    <?php if (!$isReport): echo csrf_input(); ?><input type="hidden" name="action" value="prepare_report"><?php endif; ?>
    <section class="card-soft p-3" id="logbook-request-report">
        <h4>Logbook request<?php echo $batch?' #'.(int)$batch['id']:($isPreview?'':' — Unrequested'); ?></h4>
        <?php if ($batch): ?><p>Requested <?php echo h(admin_display_datetime($batch['requested_at'])); ?> by <?php echo h($batch['requested_by_name']); ?> · <?php echo count($items); ?> logbooks</p><?php else: ?><p><?php echo count($items); ?> logbook<?php echo count($items)===1?'':'s'; ?></p><?php endif; ?>
        <p class="small text-muted">A dash means the detail is not recorded. Sex: M = Mare · S = Stallion · G = Gelding.</p>
        <div class="table-responsive"><table class="table table-sm logbook-request-table" data-admin-table-static>
            <thead><tr><?php if (!$isReport): ?><th class="request-selection">Include</th><?php endif; ?><th>Year</th><th>Type</th><th>Horse name</th><th>Qualification</th><th>Birth<br>Year</th><th>Sex</th><th>Height</th><th>Colour</th><th>Passport<br>Number</th><th>Owner name</th><th>Email</th></tr></thead>
            <tbody><?php foreach ($items as $item):
                $userName=trim((string)($item['owner_first_name']??'').' '.(string)($item['owner_last_name']??''));
                $owner=trim((string)($item['recorded_owner_name']??''));
                $normaliseName=static fn(string $name):string=>mb_strtolower(trim((string)preg_replace('/\s+/u',' ',$name)));
                $showUserName=$owner!=='' && $userName!=='' && $normaliseName($owner)!==$normaliseName($userName);
                if ($owner==='') $owner=$userName;
            ?>
            <tr><?php if (!$isReport): ?><td class="request-selection"><input class="form-check-input" type="checkbox" name="purchase_ids[]" value="<?php echo (int)$item['purchase_id']; ?>" checked aria-label="Include <?php echo h($item['horse_name'].' '.$item['valid_year']); ?>"></td><?php endif; ?>
                <td class="request-short"><?php echo (int)$item['valid_year']; ?></td><td><?php echo h(['new'=>'New','renewal'=>'Renewal'][$item['purchase_kind']??'']??'Not recorded'); ?></td><td><?php echo h($item['horse_name']); ?></td>
                <td><?php echo h((string)($item['qualification']??'')?:'—'); ?></td><td class="request-short"><?php echo h((string)($item['year_of_birth']??'')?:'—'); ?></td>
                <td class="request-short"><?php echo h(['mare'=>'M','stallion'=>'S','gelding'=>'G','m'=>'M','s'=>'S','g'=>'G'][strtolower(trim((string)($item['sex']??'')))]??((string)($item['sex']??'')?:'—')); ?></td><td class="request-short"><?php echo !empty($item['height_cm'])?h((string)$item['height_cm']).' cm':'—'; ?></td><td><?php echo h((string)($item['colour']??'')?:'—'); ?></td><td><?php echo h((string)($item['passport_number']??'')?:'—'); ?></td>
                <td class="request-owner"><?php echo h($owner!==''?$owner:(!empty($item['owner_user_id'])?'User #'.(int)$item['owner_user_id']:'—')); ?><?php if ($showUserName): ?><span class="request-user-name text-muted">User: <?php echo h($userName); ?></span><?php endif; ?></td><td><?php echo h((string)($item['owner_email']??'')?:'—'); ?></td>
            </tr><?php endforeach; ?>
            <?php if (!$items): ?><tr><td colspan="<?php echo $isReport?11:12; ?>">No unrequested logbooks.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </section>
    <?php if (!$isReport && $items): ?><div class="mt-3 text-end"><button class="btn btn-success" type="submit">Display Report</button></div><?php endif; ?>
</form>
<?php if ($isPreview): ?>
<div class="modal fade" id="confirmLogbookRequest" tabindex="-1" aria-labelledby="confirmLogbookRequestTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><form method="post" class="modal-content">
    <?php echo csrf_input(); ?><input type="hidden" name="action" value="confirm_requested"><input type="hidden" name="preview_key" value="<?php echo h($key); ?>">
    <div class="modal-header"><h5 class="modal-title" id="confirmLogbookRequestTitle">Confirm Requested</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body"><p>Have you successfully captured, printed or sent this report?</p><p>Confirming marks these <?php echo count($items); ?> logbooks Requested and removes them from the next request. A saved copy stays available under Previous requests.</p><p class="mb-0">If printing failed or you cancelled, choose Not yet.</p></div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Not yet</button><button type="submit" class="btn btn-success">Yes, mark Requested</button></div>
</form></div></div>
<script>
window.addEventListener('afterprint', () => {
    const modal=document.getElementById('confirmLogbookRequest');
    if (modal && window.bootstrap) setTimeout(()=>bootstrap.Modal.getOrCreateInstance(modal).show(),0);
});
</script>
<?php endif; ?>
<section class="card-soft p-3 mt-4">
    <h6>Previous requests</h6><p class="small text-muted">Open a saved request to print or share it again. This keeps the original request number and does not request those logbooks twice.</p>
    <div class="table-responsive"><table class="table table-sm" data-admin-table-static><thead><tr><th>Request</th><th>Requested</th><th>By</th><th>Logbooks</th><th></th></tr></thead><tbody>
        <?php foreach ($history as $entry): ?><tr><td>#<?php echo (int)$entry['id']; ?></td><td><?php echo h(admin_display_datetime($entry['requested_at'])); ?></td><td><?php echo h($entry['requested_by_name']); ?></td><td><?php echo (int)$entry['total']; ?></td><td><a class="btn btn-sm btn-outline-secondary" href="logbook_requests.php?request_id=<?php echo (int)$entry['id']; ?>">View / Reprint</a></td></tr><?php endforeach; ?>
        <?php if (!$history): ?><tr><td colspan="5">No requests yet.</td></tr><?php endif; ?>
    </tbody></table></div>
    <?php if ($historyPage>1): ?><a class="btn btn-sm btn-outline-secondary" href="?history_page=<?php echo $historyPage-1; ?>">Newer requests</a><?php endif; ?>
    <?php if ($more): ?><a class="btn btn-sm btn-outline-secondary" href="?history_page=<?php echo $historyPage+1; ?>">Older requests</a><?php endif; ?>
</section>
<?php admin_layout_end(); ?>
