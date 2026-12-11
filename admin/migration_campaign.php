<?php
declare(strict_types=1);
require __DIR__.'/_bootstrap.php';
require_once __DIR__.'/campaign_navigation.php';
require_once __DIR__.'/../migration_mail_queue.php';
require_once __DIR__.'/../import_workspace.php';
require_once __DIR__.'/../views/migration_fields.php';
header('Cache-Control: no-store, private');
try {
    if (!$pdo) throw new RuntimeException('Database unavailable.');
    $migrationEnvironment=migrationAuthorizeAdmin($pdo,$currentUser);
    $canResetOnboarding=$migrationEnvironment['mode']==='development';
    ensureMigrationTables($pdo);
    ensureMigrationMailQueueTables($pdo);

} catch (RuntimeException $e) { http_response_code(403);exit(h($e->getMessage())); }
$errors=[];$campaign=migrationCampaign($pdo);$pageCopy=migrationPageCopy($pdo);
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    try {
        $action=(string)($_POST['action']??'');
        if (in_array($action,['pause_run','resume_run','cancel_run'],true)) {
            $runId=max(0,(int)($_POST['run_id']??0));
            migrationMailRunAction($pdo,$currentUser,$runId,str_replace('_run','',$action));
            header('Location: migration_campaign.php?view=run&run_id='.$runId,true,303);exit;
        } elseif ($action==='reset_onboarding') {
            if(!$canResetOnboarding)throw new RuntimeException('Testing resets are available only on development.');
            if (($_POST['delete_confirmation']??'')!=='RESET ONBOARDING') throw new RuntimeException('Type RESET ONBOARDING to confirm.');
            if (($_POST['restart_now']??'')==='1' && (int)($_POST['user_id']??0)!==(int)$currentUser['id']) throw new RuntimeException('Only your own onboarding can be restarted in this browser.');
            migrationResetOnboarding($pdo,$currentUser,(int)($_POST['user_id']??0),(int)($_POST['person_id']??0));
            unset($_SESSION['migration_campaign_preview']);
            if (($_POST['restart_now']??'')==='1') {
                migrationActivateScheduledRestart($pdo,(int)$currentUser['id']);
                header('Location: /migrate.php',true,303);exit;
            }
            $_SESSION['migration_reset_selected_user_id']=(int)$_POST['user_id'];
            $_SESSION['flash_success']='Onboarding reset. This account will restart at its next login, or through a fresh invitation. Data has been retained. The account is selected below with Allow resends enabled; preview the invitation before sending.';
            header('Location: migration_campaign.php',true,303);exit;
        } elseif ($action==='cancel_invitation') {
            migrationCancelInvitation($pdo,$currentUser,(int)($_POST['user_id']??0));
            unset($_SESSION['migration_campaign_preview']);
            $_SESSION['flash_success']='Invitation cancelled. The account and its saved data have been retained.';
            header('Location: migration_campaign.php',true,303);exit;
        } elseif ($action==='save_page_copy') {
            $pdo->prepare('UPDATE migration_page_copy SET introduction=?,closure_explanation=?,revision=revision+1 WHERE id=1')->execute([trim((string)($_POST['introduction']??'')),trim((string)($_POST['closure_explanation']??''))]);
            $_SESSION['flash_success']='Welcome and account closure wording saved.';
            header('Location: migration_campaign.php',true,303);exit;
        } elseif ($action==='save') {
            $errors=migrationCampaignErrors($_POST);
            // Empty copy can be saved as a draft; sending still requires both fields.
            if (trim((string)($_POST['subject']??''))==='' && trim(strip_tags((string)($_POST['body_html']??'')))==='') $errors=[];
            if (!$errors) {
                $pdo->prepare('UPDATE migration_campaigns SET subject=?,body_html=?,revision=revision+1 WHERE id=1')->execute([trim((string)($_POST['subject']??'')),(string)($_POST['body_html']??'')]);
                unset($_SESSION['migration_campaign_preview']);
                $_SESSION['flash_success']='Migration campaign draft saved. No email sent.';
                header('Location: migration_campaign.php',true,303);exit;
            }
        } elseif ($action==='preview') {
            unset($_SESSION['migration_campaign_preview']);
            $errors=migrationCampaignErrors($campaign);
            if(!$errors){
                $redirect=migrationRequiredRedirect($pdo);
                $mode=(string)($_POST['recipient_mode']??'selected');
                $automatic=$mode==='all_not_sent' || !empty($_POST['continue_batches']);
                $recipients=migrationPreviewRecipients($pdo,$mode==='all_not_sent'?'not_sent':$mode,(array)($_POST['user_ids']??[]),!empty($_POST['allow_resend']),max(0,min(90,(int)($_POST['minimum_days']??0))),$automatic);
                $_SESSION['migration_campaign_preview']=['revision'=>(int)$campaign['revision'],'actor_id'=>(int)$currentUser['id'],'recipients'=>$recipients,'automatic'=>$automatic,'redirect'=>$redirect,'time'=>time(),'token'=>bin2hex(random_bytes(24))];
                header('Location: migration_campaign.php?view=review',true,303);exit;
            }
        } elseif ($action==='send') {
            $preview=$_SESSION['migration_campaign_preview']??[];unset($_SESSION['migration_campaign_preview']);
            if(!$preview || (int)$preview['actor_id']!==(int)$currentUser['id'] || time()-(int)$preview['time']>900 || !hash_equals((string)$preview['token'],(string)($_POST['preview_token']??'')) || !isset($preview['recipients'],$preview['redirect']))throw new RuntimeException('Preview expired. Preview the recipients again before sending.');
            if(migrationRequiredRedirect($pdo)!==$preview['redirect'])throw new RuntimeException('The redirect changed. Preview again.');
            if(!empty($preview['automatic'])) {
                $runId=migrationMailEnqueue($pdo,$currentUser,$preview,(string)($_POST['preview_token']??''));
                $_SESSION['flash_success']='Reviewed migration invitations queued. The scheduler will continue automatically in batches; no emails were sent by this page.';
                header('Location: migration_campaign.php?view=run&run_id='.$runId,true,303);exit;
            }
            if(count($preview['recipients'])>migrationBatchSize($pdo))throw new RuntimeException('The batch size changed. Preview the recipients again.');
            $deliveryLock=emailCampaignLock($pdo,'migration_mail');
            if(!$deliveryLock)throw new RuntimeException('Migration delivery is busy. Try again.');
            try {
                if(migrationMailActiveRun($pdo))throw new RuntimeException('An automatic migration run is active. Finish or cancel it before sending another batch.');
                $report=[];
                foreach($preview['recipients'] as $recipient){
                    try{
                        $sent=migrationSendRecipient($pdo,(int)$preview['revision'],(int)$recipient['id'],static fn(array $user,array $payload,int $iid,string $redirect):bool=>migrationMailTransport($pdo,$user,$payload,$iid,$redirect),$recipient['operation']==='Resend',$recipient['snapshot'],$preview['redirect']);
                        $report[]=['email'=>$recipient['email'],'result'=>$sent?($preview['redirect']!==''?'Sent (redirected)':'Sent'):'Delivery blocked or failed; check redirect and Email history'];
                    }catch(Throwable $e){$report[]=['email'=>$recipient['email'],'result'=>$e instanceof PDOException?'Delivery uncertain; database failure. Review Email history before retrying.':$e->getMessage()];}
                }
            } finally {emailCampaignUnlock($pdo,$deliveryLock);}
            $_SESSION['migration_send_report']=$report;
            $_SESSION['flash_success']='Reviewed migration batch processed. All accepted deliveries used '.$preview['redirect'].'. See the per-account results below.';
            header('Location: migration_campaign.php',true,303);exit;
        }

    } catch (Throwable $e) {
        error_log('Migration campaign: '.$e->getMessage());
        $alerts[]=['type'=>'danger','message'=>$e instanceof PDOException?'The campaign could not be saved or sent. Check the server log.':$e->getMessage()];
    }
}
$preview=$_SESSION['migration_campaign_preview']??null;
if ($preview && ((int)($preview['actor_id']??0)!==(int)$currentUser['id'] || !isset($preview['recipients']) || time()-(int)$preview['time']>900 || (int)$preview['revision']!==(int)$campaign['revision'])) $preview=null;
$reviewScreen=($_GET['view']??'')==='review';
$runScreen=($_GET['view']??'')==='run';
$migrationBatchSize=migrationBatchSize($pdo);
$recentRuns=$pdo->query('SELECT * FROM migration_mail_runs ORDER BY id DESC LIMIT 10')->fetchAll()?:[];

$values=$errors && ($_POST['action']??'')==='save'?$_POST:$campaign;
$resetSelectedUid=(int)($_SESSION['migration_reset_selected_user_id']??0);unset($_SESSION['migration_reset_selected_user_id']);
$recipientRows=(!$reviewScreen && !$runScreen)?migrationRecipients($pdo):[];$redirectTo='';$redirectError='';
try{$redirectTo=migrationRequiredRedirect($pdo);}catch(RuntimeException $e){$redirectError=$e->getMessage();}
$report=$_SESSION['migration_send_report']??[];unset($_SESSION['migration_send_report']);
$history=(!$reviewScreen && !$runScreen)?$pdo->query('SELECT email,user_id,delivery_status,sent_at,expires_at,used_at,revoked_at FROM migration_invitations ORDER BY id DESC LIMIT 100'):[];
admin_layout_start('Account migration','email_campaigns');
render_campaign_navigation('migration',$currentRole,($reviewScreen||$runScreen)?['migration_campaign.php','Back to recipient selection']:null);
?>
<?php if (!$reviewScreen && !$runScreen): ?>
<div class="card-soft p-4 mb-4"><h1 class="h4">Account migration campaign</h1><p>Choose the accounts to invite below, then review the recipients and send the batch. Each email has a personal link for its intended account.</p><p>Password &amp; user settings → Account dashboard.</p><p class="small text-muted">Ordinary users open their personal link and choose Continue to set a password. Protected accounts sign in normally first. Preparing or sending an invitation does not change the password, role, protection or authenticator. Progress becomes mandatory after Continue is selected.</p>
<form method="post" novalidate><?= csrf_input() ?><input type="hidden" name="action" value="save"><div class="row">
<?php migrationField('subject','Email subject',$values,$errors); ?>
<div class="col-12 mb-3">
    <label class="form-label" for="migration_body_html">Campaign text <span aria-hidden="true">*</span></label>
    <?php if(isset($errors['body_html'])): ?><div class="text-danger small mb-1" id="migration_body_html_error"><?= h($errors['body_html']) ?></div><?php endif; ?>
    <textarea class="form-control wysiwyg-field <?= isset($errors['body_html'])?'is-invalid':'' ?>" id="migration_body_html" name="body_html" rows="12" required <?= isset($errors['body_html'])?'aria-invalid="true" aria-describedby="migration_body_html_error"':'' ?>><?= h($values['body_html']??'') ?></textarea>
</div>
</div><p class="small text-muted">This is the email body. Personalisation tags: {{first_name}}, {{last_name}}, {{email}}, {{leave_ildra}}. The {{leave_ildra}} tag renders “If you do not want to stay on the ILDRA system click here.” with a personal confirmation link on “click here”. Put {{setup_button}} on its own line wherever you want the personal setup button, with your text before and after it. Each recipient gets their own secure link. If you omit the tag, the button is added at the end as before. The 90-day expiry and password-recovery guidance are always added at the end. Reminders resend the original saved email and keep its original expiry.</p><button class="btn btn-success">Save draft</button></form>
</div>
<div class="card-soft p-4 mb-4"><h2 class="h5">Welcome and closure wording</h2><p>These optional text blocks appear above the first-page choices and in the closure confirmation. The system always explains that closure archives the records and stops migration.</p><form method="post"><?= csrf_input() ?><input type="hidden" name="action" value="save_page_copy"><div class="row"><?php migrationField('introduction','Welcome explanation',$pageCopy,[],'textarea',false);migrationField('closure_explanation','Account closure explanation',$pageCopy,[],'textarea',false); ?></div><button class="btn btn-success">Save page wording</button></form><a class="btn btn-link mt-2" href="record_notes.php?return=migration_campaign.php">View internal record notes</a></div>
<div class="card-soft p-4 mb-4"><h2 class="h5">Choose recipients</h2>
<?php if($redirectError): ?><div class="alert alert-warning"><?= h($redirectError) ?></div><?php elseif($redirectTo===''): ?><div class="alert alert-warning">Direct delivery is enabled. Invitations will go to each intended recipient shown in the preview.</div><?php else: ?><div class="alert alert-info">All outgoing invitations will be delivered to <strong><?= h($redirectTo) ?></strong>. The original recipient is shown in each redirected email, so you can forward it with their personal link.</div><?php endif; ?>
<form method="post" class="border rounded p-3 mb-3"><?= csrf_input() ?><input type="hidden" name="action" value="preview"><input type="hidden" name="recipient_mode" value="unfinished"><label class="form-label" for="reminder-minimum-days">Last emailed at least this many days ago</label><input class="form-control mb-2" style="max-width:8rem" type="number" id="reminder-minimum-days" name="minimum_days" min="0" max="90" value="5"><p class="small text-muted">Previously invited accounts only. Completed, closed, cancelled and expired invitations are excluded. Up to <?= $migrationBatchSize ?> eligible reminders per batch, oldest email first. Use 0 to include all eligible dates.</p><label class="d-block mb-2"><input type="checkbox" name="continue_batches" value="1"> Continue automatically through all eligible reminders in batches</label><button class="btn btn-success" <?= $redirectError?'disabled':'' ?>>Resend emails to anyone who has not onboarded</button><div class="small text-muted mt-2">Opens a recipient preview. Nothing is sent until you confirm Send. Each reminder uses the same email/link and does not restart the 90 days.</div></form>
<form method="post"><?= csrf_input() ?><input type="hidden" name="action" value="preview">
<div class="form-check"><input class="form-check-input" type="radio" id="migration-selected" name="recipient_mode" value="selected" checked><label class="form-check-label" for="migration-selected">Selected accounts</label></div>
<div class="form-check mb-3"><input class="form-check-input" type="radio" id="migration-unsent" name="recipient_mode" value="not_sent"><label class="form-check-label" for="migration-unsent">Next batch of accounts not yet emailed (up to <?= $migrationBatchSize ?>)</label></div>
<div class="form-check mb-3"><input class="form-check-input" type="radio" id="migration-all-unsent" name="recipient_mode" value="all_not_sent"><label class="form-check-label" for="migration-all-unsent">All accounts not yet emailed — continue automatically in batches of <?= $migrationBatchSize ?></label></div>
<p class="small text-muted">Batch size follows Admin → Settings → Email → Default batch size (currently <?= $migrationBatchSize ?>). Automatic runs use the existing five-minute scheduler, with at least a one-minute pause between batches. You can close this page after starting a run.</p>

<?php if($canResetOnboarding): ?><p class="small text-muted">To repeat setup, use Reset Onboarding beside the account first. It retains existing data and makes the account available for a new invitation. Developers and Superadmins have a restart button beside their account: your own opens setup immediately; another account restarts at its next login. No email is sent.</p><?php endif; ?>
<p class="small text-muted">Completed or closed accounts and uncertain deliveries are excluded. Failed deliveries with no successful send can be retried. Up to <?= $migrationBatchSize ?> recipients per single batch; automatic delivery processes the full reviewed list in batches.</p>
<div class="table-responsive"><table class="table align-middle"><thead><tr><th>Select</th><th>Account</th><th>Person ID</th><th>Setup status</th><th>Last emailed</th><th>Onboarding</th></tr></thead><tbody>
<?php foreach($recipientRows as $row): ?><tr><td><input class="form-check-input" type="checkbox" name="user_ids[]" value="<?= (int)$row['id'] ?>" aria-label="Select <?= h($row['email']) ?>" <?= $row['reason']!==''?'disabled':((int)$row['id']===$resetSelectedUid?'checked':'') ?>></td><td><?= h($row['name']) ?><div class="small text-muted"><?= h($row['email']) ?></div></td><td><?= (int)$row['person_id'] ?></td><td><?= h($row['status']) ?><?php if($row['reason']!==''): ?><div class="small text-muted"><?= h($row['reason']) ?></div><?php endif; ?></td><td><?= h(admin_display_datetime($row['last_sent']??null,'—')) ?></td><td><?php if($row['sent']>0 && !in_array($row['status'],['Complete','Closed','Cancelled'],true)): ?><button class="btn btn-sm btn-outline-danger mb-1" type="submit" form="cancel-invitation-<?= (int)$row['id'] ?>">Cancel invitation</button> <?php endif; ?><?php if($canResetOnboarding): ?><button class="btn btn-sm btn-outline-warning" type="submit" form="reset-onboarding-<?= (int)$row['id'] ?>" <?= empty($row['person_id'])?'disabled title="Review the Person match first"':'' ?>>Reset Onboarding</button><?php if(in_array($row['role'],['developer','superadmin'],true) && !empty($row['person_id'])): $restartOwn=(int)$row['id']===(int)$currentUser['id']; ?> <button class="btn btn-sm btn-outline-success mt-1" type="submit" form="reset-onboarding-<?= (int)$row['id'] ?>" name="restart_now" value="<?= $restartOwn?'1':'0' ?>" data-confirm-title="<?= $restartOwn?'Restart my onboarding now?':'Restart onboarding at next login?' ?>" data-confirm-message="<?= h($restartOwn?'Your onboarding progress will be reset and setup will open immediately. Your existing account data is retained. No email is sent.':'Onboarding for '.$row['email'].' will restart at their next login. Existing account data is retained. No email is sent.') ?>" data-confirm-button="Restart onboarding" data-confirm-require-text="RESET ONBOARDING"><?= $restartOwn?'Restart my onboarding now':'Restart onboarding at next login' ?></button><?php endif; ?><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<label class="d-block mb-3"><input type="checkbox" name="allow_resend" value="1" <?= $resetSelectedUid>0?'checked':'' ?>> Allow reminders for selected accounts already emailed (same original email, link and expiry).</label>
<button class="btn btn-outline-success" <?= $redirectError?'disabled':'' ?>>Preview recipients and saved campaign</button></form>
<?php foreach($recipientRows as $cancelRow): if($cancelRow['sent']<=0)continue; ?><form method="post" id="cancel-invitation-<?= (int)$cancelRow['id'] ?>" data-confirm-title="Cancel invitation?" data-confirm-message="Cancel the onboarding link and reminders for this account? Account details and purchases will be retained." data-confirm-button="Cancel invitation" data-confirm-style="danger"><?= csrf_input() ?><input type="hidden" name="action" value="cancel_invitation"><input type="hidden" name="user_id" value="<?= (int)$cancelRow['id'] ?>"></form><?php endforeach; ?>
<?php foreach($recipientRows as $resetRow): if(!$canResetOnboarding || empty($resetRow['person_id']))continue; ?>
<form method="post" id="reset-onboarding-<?= (int)$resetRow['id'] ?>" data-confirm-title="Reset Onboarding?" data-confirm-message="<?= h('Restart onboarding for '.$resetRow['email'].' at their next login or via a fresh invitation? People, horses, shares and financial history are retained. Old onboarding links and progress are reset. No email is sent now.') ?>" data-confirm-style="danger" data-confirm-button="Reset Onboarding" data-confirm-require-text="RESET ONBOARDING">
    <?= csrf_input() ?><input type="hidden" name="action" value="reset_onboarding"><input type="hidden" name="user_id" value="<?= (int)$resetRow['id'] ?>"><input type="hidden" name="person_id" value="<?= (int)$resetRow['person_id'] ?>">
</form>
<?php endforeach; ?>
</div>
<?php endif; ?>
<?php if ($reviewScreen): ?>
<div class="card-soft p-4 mb-4"><h1 class="h4">Review and send invitations</h1>
<?php if (!$preview): ?><div class="alert alert-warning">This preview has expired or the campaign has changed. Return to recipient selection and preview your batch again.</div><?php endif; ?>
<?php if($preview): $example=migrationRecipient($pdo,(int)$preview['recipients'][0]['id']);$payload=$preview['recipients'][0]['operation']==='Resend'?migrationReminderEmail($pdo,migrationLatestInvitation($pdo,(int)$example['id'])):migrationEmailPayload($campaign,$example,$migrationEnvironment['origin'].'/migrate.php?preview=1'); ?>
<?php $payload['html']=preg_replace('/([?&]invite=)[a-f0-9]{64}/','$1preview',$payload['html']); ?>
<h2 class="h5">Review <?= count($preview['recipients']) ?> invitations</h2>
<?php if(!empty($preview['automatic'])): ?><div class="alert alert-info">Automatic delivery of this reviewed list in batches of <?= $migrationBatchSize ?>, using the existing five-minute scheduler with at least a one-minute pause. The batch size is read from site settings for each batch. New accounts are not added to this run. You can pause or cancel the remaining delivery.</div><?php endif; ?><p>Delivery address for all: <strong><?= h($preview['redirect']!==''?$preview['redirect']:'each intended recipient') ?></strong></p>
<table class="table"><thead><tr><th>Intended recipient</th><th>Action</th></tr></thead><tbody><?php foreach($preview['recipients'] as $recipient): ?><tr><td><?= h($recipient['email']) ?></td><td><?= h($recipient['operation']) ?></td></tr><?php endforeach; ?></tbody></table>
<h3 class="h6"><?= h($payload['subject']) ?></h3><p class="small text-muted">Example for <?= h($example['email']) ?>. Preview button is inactive. Each sent email will contain its recipient's unique personal link.</p><iframe title="Migration email preview" sandbox="" style="width:100%;min-height:320px;border:1px solid #ddd" srcdoc="<?= h($payload['html']) ?>"></iframe>
<form method="post" class="mt-3"><?= csrf_input() ?><input type="hidden" name="action" value="send"><input type="hidden" name="preview_token" value="<?= h($preview['token']) ?>"><button class="btn btn-success"><?= !empty($preview['automatic'])?'Start automatic delivery of':'Send' ?> <?= count($preview['recipients']) ?> reviewed invitations to <?= h($preview['redirect']!==''?$preview['redirect']:'each intended recipient') ?></button></form>
<?php endif; ?></div>
<?php endif; ?>
<?php if($runScreen): require __DIR__.'/../views/admin_migration_mail_run.php'; endif; ?>
<?php if(!$reviewScreen && !$runScreen && $recentRuns): ?>
<div class="card-soft p-4 mb-4"><h2 class="h5">Automatic migration delivery</h2><div class="table-responsive"><table class="table"><thead><tr><th>Run</th><th>Status</th><th>Created</th><th></th></tr></thead><tbody><?php foreach($recentRuns as $recentRun): ?><tr><td>#<?= (int)$recentRun['id'] ?></td><td><?= h(ucwords(str_replace('_',' ',$recentRun['status']))) ?></td><td><?= h(admin_display_datetime($recentRun['created_at'])) ?></td><td><a class="btn btn-sm btn-outline-secondary" href="migration_campaign.php?view=run&amp;run_id=<?= (int)$recentRun['id'] ?>">Progress / controls</a></td></tr><?php endforeach; ?></tbody></table></div></div>
<?php endif; ?>
<?php if($report): ?><div class="card-soft p-4 mb-4"><h2 class="h5">Batch results</h2><table class="table"><thead><tr><th>Intended recipient</th><th>Result</th></tr></thead><tbody><?php foreach($report as $row): ?><tr><td><?= h($row['email']) ?></td><td><?= h($row['result']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
<?php if (!$reviewScreen && !$runScreen): ?>
<div class="card-soft p-4"><h2 class="h5">Invitation history</h2><table class="table"><thead><tr><th>Intended recipient</th><th>Delivery</th><th>Last sent</th><th>Expires</th><th>Link state</th></tr></thead><tbody><?php foreach($history as $row): ?><tr><td><?= h($row['email']) ?></td><td><?= h($row['delivery_status']) ?></td><td><?= h(admin_display_datetime($row['sent_at'])) ?></td><td><?= h(admin_display_datetime($row['expires_at'])) ?></td><td><?= $row['used_at']?'Used':($row['revoked_at']?'Revoked':(auth_is_expired($row['expires_at'])?'Expired':'Available until expiry')) ?></td></tr><?php endforeach; ?></tbody></table></div>
<?php endif; ?>
<?php render_tinymce_bootstrap(); ?><script>if(window.tinymce)tinymce.init(window.ildraTinyMceConfig({selector:'#migration_body_html'}));</script><?php admin_layout_end(); ?>
