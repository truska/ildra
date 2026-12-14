<div class="card-soft p-3">
<h1 class="h4">Migration Management</h1>
<p class="text-muted">Read-only overview. Filter <strong>Migration status</strong> to Not started, In progress or Completed; combine it with <strong>Invitation email</strong> to find invitations sent but setup not yet started. “Sent” is recorded submission, not confirmation of inbox delivery.</p>
<p class="small text-muted">The campaign account list includes active accounts and archived accounts with migration history. No migration record can also mean a new website signup; it does not prove an account was imported. Not started includes those accounts. Names and email addresses are the current account details.</p>
<form method="get" id="migration-management-filters" class="d-flex flex-wrap align-items-end gap-2 mb-3">
<div><label for="migration-population" class="form-label">Show</label><select class="form-select form-select-sm" id="migration-population" name="population"><option value="candidates" <?php echo $population==='candidates'?'selected':''; ?>>Campaign account list and migration history</option><option value="history" <?php echo $population==='history'?'selected':''; ?>>Accounts with migration history only</option></select></div>
<input type="hidden" name="sort" value="<?php echo h($table['sort_key']); ?>"><input type="hidden" name="dir" value="<?php echo h($table['sort_dir']); ?>">
<button class="btn btn-sm btn-outline-secondary">Filter</button><a class="btn btn-sm btn-link" href="migration_management.php?_table_clear=1">Clear</a>
</form>
<?php echo admin_table_record_count($table,'account','accounts'); ?>
<div class="table-responsive"><table class="table table-sm align-middle">
<thead class="table-light">
<tr><?php foreach($columns as $key=>$column): ?><th scope="col"><?php echo admin_table_heading($key,$column,$table['sort_key'],$table['sort_dir']); ?></th><?php endforeach; ?></tr>
<tr class="admin-table-filter-row"><?php foreach($columns as $key=>$column): ?><th><?php echo admin_table_filter($key,$column,$table['filters']); ?></th><?php endforeach; ?></tr>
</thead><tbody>
<?php foreach($table['rows'] as $row): ?>
<tr>
<td><?php echo h($row['first_name']); ?></td><td><?php echo h($row['last_name']); ?></td>
<td class="text-break"><?php echo h($row['email']); ?><?php if($row['invited_email']!==''&&strcasecmp(trim($row['invited_email']),trim($row['email']))!==0): ?><div class="small text-muted">Last invitation address: <?php echo h($row['invited_email']); ?></div><?php endif; ?></td>
<td><?php echo h($row['progress_label']); ?><?php if($row['started_at']): ?><div class="small text-muted">Started: <?php echo h(admin_display_datetime($row['started_at'])); ?></div><?php endif; ?></td>
<td><?php echo h($row['invitation']); ?></td>
<td class="small"><?php echo h(admin_display_datetime($row['last_sent'],'—')); ?></td>
<td class="small"><?php echo h(admin_display_datetime($row['completed_at'],'—')); ?></td>
<td><?php echo h($row['account_status']); ?></td>
</tr>
<?php endforeach; ?>
<?php if(!$table['rows']): ?><tr><td colspan="8"><?php echo $loadFailed?'Migration records are unavailable.':'No accounts match these filters.'; ?></td></tr><?php endif; ?>
</tbody></table></div>
<?php echo admin_table_pagination($table); ?>
</div>
