<?php
if (!isset($migrationEnvironment)) { http_response_code(404); return; }
$runId=max(0,(int)($_GET['run_id']??0));
$runStmt=$pdo->prepare('SELECT * FROM migration_mail_runs WHERE id=?');$runStmt->execute([$runId]);$run=$runStmt->fetch();
?>
<div class="card-soft p-4 mb-4">
<h1 class="h4">Automatic migration delivery</h1>
<?php if(!$run): ?><div class="alert alert-warning">This run was not found.</div><?php else:
$runItemsStmt=$pdo->prepare('SELECT status,COUNT(*) amount FROM migration_mail_items WHERE run_id=? GROUP BY status');$runItemsStmt->execute([$runId]);$runCounts=array_column($runItemsStmt->fetchAll(),'amount','status');
$runItemsStmt=$pdo->prepare('SELECT email,status,result,email_log_id FROM migration_mail_items WHERE run_id=? ORDER BY id DESC LIMIT 100');$runItemsStmt->execute([$runId]);
?>
<?php if((string)(getSiteSettings($pdo)['campaign_live_sending_enabled']??'0')!=='1'): ?><div class="alert alert-warning">Global automatic sending is disabled. This run will wait until it is enabled in Admin → Settings → Email.</div><?php endif; ?>
<p>Run #<?= $runId ?> · <strong><?= h(campaignStatusLabel($run['status'])) ?></strong> · <?= array_sum($runCounts) ?> reviewed recipients</p>
<p>Sent: <?= (int)($runCounts['sent']??0) ?> · Pending: <?= (int)($runCounts['pending']??0) ?> · Skipped: <?= (int)($runCounts['skipped']??0) ?> · Failed: <?= (int)($runCounts['failed']??0) ?> · Uncertain/in progress: <?= (int)($runCounts['uncertain']??0)+(int)($runCounts['sending']??0) ?></p>
<p>Needs review: <?= (int)($runCounts['needs_review']??0) ?> · <a class="btn btn-outline-secondary" href="campaign_delivery_report.php?kind=onboarding&amp;id=<?= $runId ?>">Completion report / reviewed retries</a></p>
<p>Batch size: <?= $migrationBatchSize ?> (site default, read before each batch). The scheduler checks every five minutes; there is at least a one-minute pause between batches. You can close this page.</p>
<p>Delivery: <strong><?= h($run['redirect_to']!==''?$run['redirect_to']:'each intended recipient') ?></strong><?php if($run['status']==='queued'): ?> · Next eligible batch: <?= h(admin_display_datetime($run['next_batch_at'])) ?><?php endif; ?></p>
<?php if($run['last_message']): ?><div class="alert alert-info"><?= h($run['last_message']) ?></div><?php endif; ?>
<?php if(in_array($run['status'],['queued','paused','needs_review'],true)): ?>
<form method="post" class="d-flex flex-wrap gap-2 mb-3"><?= csrf_input() ?><input type="hidden" name="run_id" value="<?= $runId ?>">
<?php if($run['status']==='queued'): ?><button class="btn btn-outline-secondary" name="action" value="pause_run">Pause remaining delivery</button><?php endif; ?>
<?php if(in_array($run['status'],['paused','needs_review'],true)): ?><button class="btn btn-success" name="action" value="resume_run" data-confirm-title="Resume pending recipients only?" data-confirm-message="The campaign, approval and delivery settings will be rechecked. Failed and uncertain recipients are not retried." data-confirm-button="Revalidate and resume">Revalidate and resume pending delivery</button><?php endif; ?>
<button class="btn btn-outline-danger" name="action" value="cancel_run">Cancel remaining delivery</button>
</form>
<?php endif; ?>
<p class="small text-muted">Changed or completed accounts are skipped. Failed or uncertain deliveries are not automatically retried. Review Email history before preparing a fresh run. Cancelling keeps all invitation and delivery history.</p>
<h2 class="h6">Latest 100 recipient results</h2><div class="table-responsive"><table class="table"><thead><tr><th>Recipient</th><th>Status</th><th>Result</th><th>Email history</th></tr></thead><tbody><?php foreach($runItemsStmt as $runItem): ?><tr><td><?= h($runItem['email']) ?></td><td><?= h(ucfirst($runItem['status'])) ?></td><td><?= h($runItem['result']??'') ?></td><td><?php if($runItem['email_log_id']): ?><a href="email_view.php?id=<?= (int)$runItem['email_log_id'] ?>">#<?= (int)$runItem['email_log_id'] ?></a><?php else: ?><a href="email.php?view=log&amp;filter_to=<?= rawurlencode($runItem['email']) ?>">History</a><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div>
<?php if(in_array($run['status'],['queued','running'],true)): ?><p class="small text-muted">Progress refreshes every 30 seconds.</p><script>setTimeout(()=>window.location.reload(),30000);</script><?php endif; ?>
<?php endif; ?>
</div>
