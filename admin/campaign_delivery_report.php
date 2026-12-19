<?php
declare(strict_types=1);
require __DIR__.'/_bootstrap.php';
require_once __DIR__.'/campaign_navigation.php';
require_once __DIR__.'/../migration_mail_queue.php';
$kind=(string)($_GET['kind']??'campaign');$id=max(0,(int)($_GET['id']??0));
if(!in_array($kind,['campaign','onboarding'],true) || !campaignReportAllowed($currentUser,$kind)){http_response_code(403);exit('You do not have access to this campaign report.');}
if($kind==='onboarding'){migrationAuthorizeAdmin($pdo,$currentUser);ensureMigrationMailQueueTables($pdo);}else ensureEmailCampaignTables($pdo);
header('Cache-Control: no-store, private');
$url='campaign_delivery_report.php?kind='.$kind.'&id='.$id;
$reviewKey=$kind.':'.$id;
foreach(($_SESSION['campaign_retry_previews']??[]) as $key=>$stored)if(time()-(int)($stored['time']??0)>900)unset($_SESSION['campaign_retry_previews'][$key]);
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
    try{
        if(!csrf_is_valid($_POST['csrf']??null))throw new RuntimeException('Your form has expired.');
        $action=(string)($_POST['action']??'');
        if($action==='resume_remaining'){
            if($kind!=='campaign')throw new RuntimeException('Use onboarding run controls to resume this run.');
            if(($_POST['reviewed']??'')!=='1')throw new RuntimeException('Review and approve the remaining delivery.');
            campaignResumeRemaining($pdo,$id,$currentUser,(string)($_POST['source_stamp']??''));
        }elseif($action==='resolve'){
            if(($_POST['reviewed']??'')!=='1' || !in_array($_POST['decision']??'',['accepted','not_accepted'],true))throw new RuntimeException('Confirm that Email history and provider evidence have been reviewed.');
            campaignResolveDelivery($pdo,$kind,$id,(int)($_POST['recipient_id']??0),$currentUser,$_POST['decision']==='accepted',(string)($_POST['reason']??''));
        }elseif($action==='preview_retry'){
            $_SESSION['campaign_retry_previews'][$reviewKey]=campaignRetryPreview($pdo,$kind,$id,(array)($_POST['recipient_ids']??[]),$currentUser);
            header('Location: '.$url.'&review=1');exit;
        }elseif($action==='queue_retry'){
            if(($_POST['reviewed']??'')!=='1')throw new RuntimeException('Confirm the reviewed retry list.');
            $preview=$_SESSION['campaign_retry_previews'][$reviewKey]??[];
            $new=campaignQueueReviewedRetry($pdo,$preview,$currentUser,(string)($_POST['preview_token']??''),(string)($_POST['reason']??''));unset($_SESSION['campaign_retry_previews'][$reviewKey]);
            header('Location: campaign_delivery_report.php?kind='.$new['kind'].'&id='.$new['id']);exit;
        }elseif(in_array($action,['retry_notification','confirm_notification'],true)){
            $q=$pdo->prepare('SELECT id FROM campaign_completions WHERE source_kind=? AND source_id=?');$q->execute([$kind,$id]);$completion=(int)$q->fetchColumn();
            if($action==='confirm_notification'){
                if(($_POST['reviewed']??'')!=='1')throw new RuntimeException('Confirm that provider evidence was reviewed.');
                campaignConfirmNotification($pdo,$completion,$currentUser,(string)($_POST['reason']??''));
            }else campaignRetryNotification($pdo,$completion,$currentUser,(string)($_POST['reason']??''),($_POST['confirmed_not_accepted']??'')==='1');
        }else throw new RuntimeException('Unknown report action.');
        header('Location: '.$url);exit;
    }catch(Throwable $e){$alerts[]=['type'=>'danger','message'=>$e instanceof PDOException?'Could not save this review. No delivery was started.':$e->getMessage()];}
}
try{$report=campaignDeliveryReport($pdo,$kind,$id);}catch(RuntimeException $e){http_response_code(404);exit(h($e->getMessage()));}
$source=$report['source'];$counts=$report['counts'];
$q=$pdo->prepare('SELECT * FROM campaign_completions WHERE source_kind=? AND source_id=?');$q->execute([$kind,$id]);$completion=$q->fetch();
$retryLinks=[];$q=$pdo->prepare("SELECT recipient_id,detail_json FROM campaign_delivery_reviews WHERE source_kind=? AND source_id=? AND action='queue_retry' ORDER BY id");$q->execute([$kind,$id]);
foreach($q->fetchAll() as $review){$detail=json_decode($review['detail_json'],true);if(!empty($detail['retry_id']))$retryLinks[(int)$review['recipient_id']]=(int)$detail['retry_id'];}
$preview=isset($_GET['review'])?($_SESSION['campaign_retry_previews'][$reviewKey]??null):null;
$showAll=($_GET['show']??'')==='all';$display=array_values(array_filter($report['rows'],static fn($r)=>$showAll || in_array($r['status'],['failed','uncertain','sending','needs_review','skipped','unsubscribed'],true)));
$page=max(1,min(max(1,(int)ceil(count($display)/50)),(int)($_GET['page']??1)));$total=count($display);$display=array_slice($display,($page-1)*50,50);
$back=$kind==='campaign'?'campaigns.php?view=edit&id='.$id:'migration_campaign.php?view=run&run_id='.$id;
admin_layout_start('Campaign delivery report','email_campaigns');
echo render_back_navigation($back,'Back to Campaign','Campaign navigation');
?>
<h5><?= h($source['name']??'Onboarding run #'.$id) ?></h5>
<p><strong><?= h(campaignStatusLabel($source['status'])) ?></strong></p>
<div class="card-soft p-3 mb-3"><strong>Sent: <?= $counts['sent'] ?> · Skipped: <?= $counts['skipped'] ?> · Failed: <?= $counts['failed'] ?> · Uncertain: <?= $counts['uncertain'] ?> · Needs review: <?= $counts['review'] ?> · Pending: <?= $counts['pending'] ?></strong></div>
<?php if(!empty($source['last_error']) || !empty($source['last_message'])): ?><div class="alert alert-warning"><?= h($source['last_error']??$source['last_message']) ?></div><?php endif; ?>
<?php if($kind==='campaign' && $source['status']==='paused' && $counts['pending']>0): ?>
<form method="post" class="card-soft p-3 mb-3"><?= csrf_input() ?><input type="hidden" name="action" value="resume_remaining"><input type="hidden" name="source_stamp" value="<?= h(hash('sha256',json_encode($source,JSON_THROW_ON_ERROR))) ?>"><label><input type="checkbox" name="reviewed" value="1" required> I reviewed the campaign-wide issue and approve delivery to remaining pending recipients only.</label> <button class="btn btn-warning">Reapprove and resume remaining delivery</button></form>
<?php endif; ?>
<p class="small text-muted">Sent means accepted by the sending transport, not confirmed inbox delivery. An uncertain result is never retried automatically. Successful recipients cannot be included in retries.</p>
<?php if($preview): ?>
<section class="card-soft p-3 mb-3"><h6>Review a separate retry batch</h6><p>Only these unresolved recipients will be queued. Addresses and eligibility are checked again on confirmation. Onboarding retries create a fresh invitation for the current email; old links are not reused.</p>
<table class="table"><thead><tr><th>Previous address</th><th>Retry address</th></tr></thead><tbody><?php foreach($preview['rows'] as $row): ?><tr><td><?= h($row['previous_email']??$row['email']) ?></td><td><?= h($row['email']) ?></td></tr><?php endforeach; ?></tbody></table>
<form method="post"><?= csrf_input() ?><input type="hidden" name="action" value="queue_retry"><input type="hidden" name="preview_token" value="<?= h($preview['token']) ?>"><label class="form-label">Review evidence / reason<textarea class="form-control" name="reason" minlength="10" required></textarea></label><label class="d-block my-2"><input type="checkbox" name="reviewed" value="1" required> I reviewed the unresolved recipients, current addresses and transport history and approve this retry batch.</label><button class="btn btn-warning">Approve and queue only these recipients</button> <a href="<?= h($url) ?>" class="btn btn-outline-secondary">Cancel</a></form></section>
<?php endif; ?>
<section class="card-soft p-3 mb-3"><h6>Manager completion notification</h6>
<?php if(!$completion): ?><p>The completion summary will be recorded after all recipients have been processed.</p><?php else: ?>
<p>Status: <strong><?= h(campaignStatusLabel($completion['notification_status'])) ?></strong> · Attempts: <?= (int)$completion['notification_attempts'] ?><?php if($completion['email_log_id']): ?> · <a href="email_view.php?id=<?= (int)$completion['email_log_id'] ?>&amp;return=<?= rawurlencode($url) ?>">Email history #<?= (int)$completion['email_log_id'] ?></a><?php endif; ?></p>
<?php if($completion['notification_error']): ?><p class="text-danger"><?= h($completion['notification_error']) ?></p><?php endif; ?>
<?php if(in_array($completion['notification_status'],['failed','uncertain'],true)): ?><form method="post"><?= csrf_input() ?><input type="hidden" name="action" value="retry_notification"><label class="form-label">Evidence / correction made<input class="form-control" name="reason" minlength="10" required></label><?php if($completion['notification_status']==='uncertain'): ?><label class="d-block"><input type="checkbox" name="confirmed_not_accepted" value="1" required> Provider/email evidence confirms the notification was not accepted. I approve retrying it.</label><?php endif; ?><button class="btn btn-outline-warning">Queue notification retry only</button></form><?php endif; ?>
<?php if(in_array($completion['notification_status'],['failed','uncertain'],true)): ?><details class="mt-2"><summary>Record verified notification acceptance without resending</summary><form method="post"><?= csrf_input() ?><input type="hidden" name="action" value="confirm_notification"><label class="form-label">Provider evidence<input class="form-control" name="reason" minlength="10" required></label><label class="d-block"><input type="checkbox" name="reviewed" value="1" required> I verified that the manager notification was accepted.</label><button class="btn btn-outline-secondary">Record acceptance only</button></form></details><?php endif; ?>
<?php endif; ?></section>
<section class="card-soft p-3"><div class="d-flex justify-content-between gap-2"><h6>Affected recipients</h6><a href="<?= h($url.($showAll?'':'&show=all')) ?>"><?= $showAll?'Show affected only':'Show all recipients' ?></a></div>
<p><?= $total ?> records · Page <?= $page ?></p>
<form method="post" id="retry-selection"><?= csrf_input() ?><input type="hidden" name="action" value="preview_retry"><button class="btn btn-outline-warning mb-3">Review selected unresolved recipients for retry</button></form>
<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Retry</th><th>Recipient</th><th>Status / reason</th><th>Email history</th><th>Evidence review</th></tr></thead><tbody>
<?php foreach($display as $row): $reason=$row[$kind==='campaign'?'error_message':'result']??''; ?>
<tr><td><?php if(isset($retryLinks[(int)$row['id']])): ?><a href="campaign_delivery_report.php?kind=<?= h($kind) ?>&amp;id=<?= $retryLinks[(int)$row['id']] ?>">Retry #<?= $retryLinks[(int)$row['id']] ?></a><?php elseif(in_array($row['status'],['failed','needs_review'],true)): ?><input type="checkbox" name="recipient_ids[]" value="<?= (int)$row['id'] ?>" form="retry-selection" aria-label="Retry <?= h($row['email']) ?>"><?php endif; ?></td><td><?= h($row['email']) ?></td><td><?= h(ucfirst(str_replace('_',' ',$row['status']))) ?><div class="small"><?= h($reason) ?></div></td><td><?php if(!empty($row['email_log_id'])): ?><a href="email_view.php?id=<?= (int)$row['email_log_id'] ?>&amp;return=<?= rawurlencode($url) ?>">#<?= (int)$row['email_log_id'] ?></a><?php else: ?><a href="email.php?view=log&amp;filter_to=<?= rawurlencode($row['email']) ?>">Email history</a><?php endif; ?></td>
<td><?php if(in_array($row['status'],['failed','uncertain','needs_review'],true)): ?><details><summary>Record reviewed result</summary><form method="post"><?= csrf_input() ?><input type="hidden" name="action" value="resolve"><input type="hidden" name="recipient_id" value="<?= (int)$row['id'] ?>"><select class="form-select form-select-sm" name="decision" required><option value="">Choose verified outcome</option><option value="accepted">Accepted — do not resend</option><option value="not_accepted">Definitely not accepted</option></select><textarea class="form-control form-control-sm my-1" name="reason" minlength="10" required aria-label="Evidence reviewed"></textarea><label class="small"><input type="checkbox" name="reviewed" value="1" required> I checked Email history/provider evidence.</label><button class="btn btn-sm btn-outline-secondary">Save reviewed result</button></form></details><?php endif; ?></td></tr>
<?php endforeach; ?>
<?php if(!$display): ?><tr><td colspan="5">No affected recipients.</td></tr><?php endif; ?></tbody></table></div>
<?php if($page>1): ?><a href="<?= h($url.'&show='.($showAll?'all':'affected').'&page='.($page-1)) ?>">Previous</a><?php endif; ?>
<?php if($page*50<$total): ?><a href="<?= h($url.'&show='.($showAll?'all':'affected').'&page='.($page+1)) ?>">Next</a><?php endif; ?></section>
<?php admin_layout_end(); ?>
