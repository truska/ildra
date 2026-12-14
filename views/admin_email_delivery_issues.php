<?php
// Render only; all reads/changes occur in the controller/service.
$recordLink=static function(array $record):string {
    if ($record['table']==='users' && $record['archived']) return 'archives.php?'.http_build_query(['tab'=>'users','email'=>$record['email'],'_table_filter'=>1]);
    return $record['table']==='users'
        ? 'users.php?'.http_build_query(['email'=>$record['email'],'per_page'=>100,'_table_filter'=>1]).'#editUserModal'.$record['id']
        : 'person_edit.php?id='.$record['id'];
};
?>
<div class="card-soft p-3">
<h1 class="h4">Email Delivery Issues</h1>
<p>Recorded failures only. No delivery confirmation does not mean an email failed. Counts and latest reasons reflect the filters below.</p>
<?php if (!$feedbackConfigured): ?><div class="alert alert-warning">Amazon SES feedback is not configured for this website. SMTP acceptance cannot report later mailbox failures. Connect the SES/SNS feedback service to see those outcomes here.</div><?php endif; ?>
<?php if ($review): ?>
<h2 class="h5">Confirm preference changes</h2>
<p>Turn off <strong>Ride Reminders and Updates</strong> on the records below? This clears all three linked campaign preferences. Receipts, membership confirmations, password resets and other operational emails continue normally.</p>
<ul>
<?php foreach ($review['addresses'] as $email): ?>
<li><strong><?php echo h($email); ?></strong>
<ul><?php foreach ($review['records'][$email]??[] as $record): ?>
<li><a href="<?php echo h($recordLink($record)); ?>"><?php echo h($record['kind'].' #'.$record['id'].' · '.$record['name']); ?></a><?php echo $record['archived']?' (archived)':''; ?> — Ride Reminders and Updates: <?php echo $record['flags']['ride_notice_opt_in']?'On':'Off'; ?><?php echo array_sum($record['flags'])?' · will turn off linked preferences':' · already off'; ?></li>
<?php endforeach; ?><?php if (empty($review['records'][$email])): ?><li>No matching records; no changes for this address.</li><?php endif; ?></ul></li>
<?php endforeach; ?>
</ul>
<form method="post" id="issue-confirm" novalidate>
<?php echo csrf_input(); ?>
<input type="hidden" name="action" value="confirm"><input type="hidden" name="review_token" value="<?php echo h($review['token']); ?>">
<div class="mb-3"><label for="issue-reason" class="form-label">Reason recorded in the audit log</label>
<?php if($reasonError): ?><div class="text-danger" id="reason-error"><?php echo h($reasonError); ?></div><?php endif; ?>
<textarea id="issue-reason" name="reason" maxlength="1000" required class="form-control<?php echo $reasonError?' is-invalid':''; ?>" <?php echo $reasonError?'aria-invalid="true" aria-describedby="reason-error"':''; ?>><?php echo h($reason); ?></textarea></div>
<button class="btn btn-danger" type="submit">Confirm: Turn off Ride Reminders and Updates</button>
<a class="btn btn-outline-secondary" href="<?php echo h($listUrl); ?>">Cancel</a>
</form>
<?php else: ?>
<form method="get" class="row g-3 mb-3" id="issue-filters">
<div class="col-md-4"><label for="issue-search" class="form-label">Search address, name, mailing or reason</label><input id="issue-search" name="q" class="form-control" value="<?php echo h($filters['q']); ?>"></div>
<div class="col-md-3"><label for="issue-type" class="form-label">Failure type</label><select id="issue-type" name="type" class="form-select"><option value="">All recorded failures</option><?php foreach(emailIssuesTypes() as $key=>$label): ?><option value="<?php echo h($key); ?>" <?php echo $filters['type']===$key?'selected':''; ?>><?php echo h($label); ?></option><?php endforeach; ?></select></div>
<div class="col-md-2"><label for="issue-from" class="form-label">From date</label><input type="date" id="issue-from" name="date_from" class="form-control" value="<?php echo h($filters['date_from']); ?>"></div>
<div class="col-md-2"><label for="issue-to" class="form-label">To date</label><input type="date" id="issue-to" name="date_to" class="form-control" value="<?php echo h($filters['date_to']); ?>"></div>
<div class="col-md-6"><label for="issue-mailing" class="form-label">Mailing subject</label><select id="issue-mailing" name="mailing" class="form-select"><option value="">All mailings (including unmatched feedback)</option><?php foreach($list['mailings'] as $subject): ?><option <?php echo $filters['mailing']===$subject?'selected':''; ?> value="<?php echo h($subject); ?>"><?php echo h($subject); ?></option><?php endforeach; ?></select></div>
<div class="col-12"><button class="btn btn-outline-secondary">Filter</button> <a href="email_delivery_issues.php?_table_clear=1" class="btn btn-link">Clear</a></div>
</form>
<p class="small text-muted">Nonexistent requires explicit missing-mailbox evidence. Other permanent failures include rejection and complaints; temporary includes mailbox full and delays. Unclear includes ambiguous transport errors. Review the reason before changing preferences.</p>
<p><?php echo (int)$list['total']; ?> email address(es) · Page <?php echo (int)$list['page']; ?> of <?php echo (int)$list['pages']; ?></p>
<form method="post" id="issue-selection">
<?php echo csrf_input(); ?>
<input type="hidden" name="action" value="review"><input type="hidden" name="page_token" value="<?php echo h($pageToken); ?>">
<div class="table-responsive"><table class="table table-sm align-middle">
<thead><tr><th><input type="checkbox" id="issue-select-all" aria-label="Select all addresses on this page"></th><th>Email address</th><th>Linked records · Ride Reminders and Updates</th><th>Latest failure</th><th>Failure count / related mailing</th></tr></thead>
<tbody>
<?php foreach($list['rows'] as $row): ?>
<tr>
<td><input type="checkbox" name="addresses[]" value="<?php echo h($row['email']); ?>" aria-label="<?php echo h('Select '.$row['email']); ?>"></td>
<td class="text-break"><?php echo h($row['email']); ?></td>
<td><?php foreach($row['records'] as $record): ?><div><a href="<?php echo h($recordLink($record)); ?>"><?php echo h($record['kind'].' #'.$record['id'].' · '.$record['name']); ?></a><?php echo $record['archived']?' (archived)':''; ?> · <strong><?php echo $record['flags']['ride_notice_opt_in']?'On':'Off'; ?></strong><?php if(count(array_unique($record['flags']))>1): ?> <span class="small text-muted">(linked flags differ)</span><?php endif; ?></div><?php endforeach; ?><?php if(!$row['records']): ?>No matching account or Person<?php endif; ?></td>
<td><strong><?php echo h(emailIssuesTypes()[$row['latest']['type']]); ?></strong><div><?php echo h(admin_display_datetime($row['latest']['at'])); ?></div><div class="text-break"><?php echo h($row['latest']['reason']); ?></div><div class="small text-muted"><?php echo h($row['latest']['source']); ?><?php echo !empty($row['latest']['ambiguous'])?' · Recipient outcome unclear':''; ?></div></td>
<td><?php echo (int)$row['count']; ?> failed mailing attempt(s)<details><summary>Related mailing(s)</summary><?php foreach($row['mailings'] as $id=>$subject): ?><div><a href="email_view.php?id=<?php echo (int)$id; ?>"><?php echo h('#'.$id.' · '.$subject); ?></a></div><?php endforeach; ?><?php if(!$row['mailings']): ?>SES feedback not yet matched to email history.<?php endif; ?></details></td>
</tr>
<?php endforeach; ?>
<?php if(!$list['rows']): ?><tr><td colspan="5">No recorded failures match these filters.</td></tr><?php endif; ?>
</tbody></table></div>
<button type="submit" class="btn btn-outline-danger" <?php echo !$list['rows']?'disabled':''; ?>>Turn off Ride Reminders and Updates</button>
<p class="small text-muted mt-2">You will review the selected addresses and affected records before confirming. Selection applies to this page only.</p>
</form>
<nav aria-label="Failure list pages" class="d-flex gap-2 mt-3">
<?php if($list['page']>1): ?><a class="btn btn-sm btn-outline-secondary" href="?<?php echo h(http_build_query($filters+['page'=>$list['page']-1])); ?>">Previous</a><?php endif; ?>
<?php if($list['page']<$list['pages']): ?><a class="btn btn-sm btn-outline-secondary" href="?<?php echo h(http_build_query($filters+['page'=>$list['page']+1])); ?>">Next</a><?php endif; ?>
</nav>
<script>
(()=>{
 const all=document.getElementById('issue-select-all');
 const boxes=[...document.querySelectorAll('#issue-selection input[name="addresses[]"]')];
 all.addEventListener('change',()=>{boxes.forEach(box=>box.checked=all.checked);all.indeterminate=false;});
 boxes.forEach(box=>box.addEventListener('change',()=>{const count=boxes.filter(b=>b.checked).length;all.checked=boxes.length>0&&count===boxes.length;all.indeterminate=count>0&&count<boxes.length;}));
})();
</script>
<?php endif; ?>
</div>
