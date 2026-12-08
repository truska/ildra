<?php
declare(strict_types=1);
if(!isset($activeTab,$pdo,$currentUser) || $activeTab!=='users' || !canManageArchives((string)($currentUser['role']??''))){http_response_code(404);exit;}
$columns=['archive_name'=>['label'=>'Name','filter'=>'text','sortable'=>true],'email'=>['label'=>'Email','filter'=>'text','sortable'=>true],'updated_at'=>['label'=>'Last updated','filter'=>'date','sortable'=>true]];
foreach($columns as &$column)$column['form']='user-archive-filters';unset($column);
$rows=$pdo->query("SELECT *,TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) AS archive_name FROM users WHERE is_archived=1 ORDER BY updated_at DESC,id DESC")->fetchAll();
$table=admin_table_prepare($rows,$columns,'updated_at');
?>
<h3 class="h5">Archived users</h3>
<p class="text-muted">Permanently Delete removes the login and its sole archived Person when their email addresses match. Other People and all horses must be cleared first. Linked memberships, financial records, bookings and other history block deletion. Authentication tokens and onboarding invitations are removed; historical notes and audit records are retained.</p>
<p class="text-muted small">Deleting the login releases its email address for a new registration. Restore reactivates only the login; restore People separately. Old onboarding links stay cancelled.</p>
<div class="card-soft p-3">
<form method="get" id="user-archive-filters" class="text-end mb-2"><input type="hidden" name="tab" value="users"><button class="btn btn-sm btn-outline-secondary">Filter</button> <a class="btn btn-sm btn-link" href="archives.php?tab=users">Clear</a></form>
<?= admin_table_record_count($table,'archived user','archived users') ?>
<div class="table-responsive"><table class="table align-middle"><thead><tr>
<?php foreach($columns as $key=>$column): ?><th><?= admin_table_heading($key,$column,$table['sort_key'],$table['sort_dir']) ?></th><?php endforeach; ?><th>Actions</th></tr><tr class="admin-table-filter-row">
<?php foreach($columns as $key=>$column): ?><th><?= admin_table_filter($key,$column,$table['filters']) ?></th><?php endforeach; ?><th></th></tr></thead><tbody>
<?php foreach($table['rows'] as $row): $plan=archivedUserPurgePlan($pdo,(int)$row['id']);$protected=!empty($row['is_protected']) || $plan['user']['role']!=='user'; ?>
<tr><td><?= h($row['archive_name']) ?><div class="small text-muted">ID: <?= (int)$row['id'] ?></div></td><td><?= h($row['email']) ?><?php if($plan['person']): ?><div class="small text-muted">Person: <?= h(trim($plan['person']['first_name'].' '.$plan['person']['last_name'])) ?> (<?= (int)$plan['person']['id'] ?>)</div><?php endif; ?></td><td><?= h(admin_display_datetime($row['updated_at'])) ?></td><td>
<form method="post" class="d-inline" data-confirm-title="Restore user?" data-confirm-message="Restore this login? People remain archived and old onboarding links remain cancelled." data-confirm-button="Restore"><?= csrf_input() ?><input type="hidden" name="tab" value="users"><input type="hidden" name="id" value="<?= (int)$row['id'] ?>"><input type="hidden" name="action" value="restore"><button class="btn btn-sm btn-outline-success" <?= $protected?'disabled':'' ?>>Restore</button></form>
<form method="post" class="d-inline" data-confirm-title="Permanently delete user?" data-confirm-message="Permanently delete this login and its matching archived Person, if present? This cannot be undone. The email address will be available for a new account." data-confirm-style="danger" data-confirm-button="Permanently Delete" data-confirm-require-text="DELETE"><?= csrf_input() ?><input type="hidden" name="tab" value="users"><input type="hidden" name="id" value="<?= (int)$row['id'] ?>"><input type="hidden" name="action" value="purge"><button class="btn btn-sm btn-outline-danger" <?= $plan['blockers']?'disabled':'' ?>>Permanently Delete</button></form>
<?php if($plan['blockers']): ?><div class="small text-muted mt-2"><?= h(implode(' ',$plan['blockers'])) ?></div><?php endif; ?></td></tr>
<?php endforeach; ?>
<?php if(!$table['rows']): ?><tr><td colspan="4" class="text-muted">No archived users match the current filters.</td></tr><?php endif; ?>
</tbody></table></div><?= admin_table_pagination($table) ?></div>
