<?php
/** Weekly occurrence detail; schedule and audience remain scheduler-managed. */
$weeklyState = weeklyRideNoticeState($pdo, $campaign);
$weeklyCanManage = in_array($roleKey, ['developer','superadmin','admin'], true);
?>
<div class="card-soft p-4 mb-4">
    <dl class="row mb-2">
        <dt class="col-sm-4">Template active</dt><dd class="col-sm-8"><?php echo $weeklyState['template_active']?'Yes — content available to the scheduler':'No — automatic delivery blocked'; ?></dd>
        <dt class="col-sm-4">Occurrence status</dt><dd class="col-sm-8"><strong><?php echo h($weeklyState['label']); ?></strong></dd>
        <dt class="col-sm-4">Scheduled for</dt><dd class="col-sm-8"><?php echo h(admin_display_datetime($campaign['scheduled_at']??null)); ?> (Europe/London)</dd>
        <dt class="col-sm-4">Global automatic sending</dt><dd class="col-sm-8"><?php echo $weeklyState['global_enabled']?'Enabled':'Disabled'; ?></dd>
        <dt class="col-sm-4">Occurrence approval</dt><dd class="col-sm-8"><?php echo !empty($campaign['live_send_approved'])?'Approved':'Not approved'; ?></dd>
        <dt class="col-sm-4">Delivery</dt><dd class="col-sm-8"><?php if ((int)$campaign['recipient_count']>0): ?><?php echo (int)$campaign['sent_count']; ?>/<?php echo (int)$campaign['recipient_count']; ?> sent · <?php echo (int)$campaign['failed_count']; ?> failed<?php else: ?><?php echo $weeklyState['date'] && $weeklyState['date']>emailCampaignLocalNow() && empty($campaign['started_at'])?'Recipients prepared at send time.':'No recipient totals recorded.'; ?><?php endif; ?></dd>
    </dl>
    <?php foreach ($weeklyState['reasons'] as $reason): ?><p class="text-danger mb-2"><?php echo h($reason); ?></p><?php endforeach; ?>
    <p class="small text-muted">The scheduler manages the audience and prepares consent-checked recipients at send time. Scheduling does not send immediately. Historical missed occurrences are not sent automatically. Cleared historical counters do not prove that no email was sent; check verified backups and Email history. Delivery totals are not reconstructed here.</p>
    <?php if ($weeklyCanManage && $weeklyState['recoverable']): ?>
        <form method="post" class="border rounded p-3 mt-3">
            <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
            <input type="hidden" name="id" value="<?php echo (int)$campaign['id']; ?>">
            <input type="hidden" name="scheduled_at" value="<?php echo h((string)$campaign['scheduled_at']); ?>">
            <input type="hidden" name="action" value="recover_weekly">
            <p>Recover only this occurrence for <strong><?php echo h(admin_display_datetime($campaign['scheduled_at'])); ?></strong>. It will become Scheduled and approved; it will not send now. Other occurrences and historical records are unchanged.</p>
            <label class="d-block mb-3"><input type="checkbox" name="confirm_occurrence" value="1" required> I have reviewed this future occurrence and confirmed it has no previous recipient or delivery activity. I want it scheduled.</label>
            <button class="btn btn-success">Recover future occurrence</button>
        </form>
    <?php endif; ?>
    <?php if ($weeklyCanManage && in_array((string)$campaign['status'], ['draft','scheduled','sending','paused'], true)): ?>
        <form method="post" class="mt-3">
            <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
            <input type="hidden" name="id" value="<?php echo (int)$campaign['id']; ?>">
            <input type="hidden" name="scheduled_at" value="<?php echo h((string)$campaign['scheduled_at']); ?>">
            <label class="d-block mb-2"><input type="checkbox" name="confirm_occurrence" value="1" required> Stop this occurrence only; preserve its recipients and delivery evidence. Future weeks remain automatic.</label>
            <button class="btn btn-outline-secondary" name="action" value="pause_weekly">Pause occurrence</button>
            <button class="btn btn-outline-danger" name="action" value="cancel_weekly">Cancel occurrence</button>
        </form>
    <?php endif; ?>
</div>
