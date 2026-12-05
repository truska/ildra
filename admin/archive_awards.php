<?php
declare(strict_types=1);
if (!isset($activeTab, $pdo) || $activeTab !== 'awards' || !function_exists('canManageArchives') || !canManageArchives((string)($currentUser['role'] ?? ''))) { http_response_code(404); exit; }
$awards = array_values(array_filter(fetchAwards($pdo), static fn(array $award): bool => !empty($award['is_archived'])));
$columns = [
    'name'=>['label'=>'Award','filter'=>'text','sortable'=>true],
    'display_order'=>['label'=>'Order','filter'=>'text','sortable'=>true,'compare'=>'number'],
];
foreach ($columns as &$column) $column['form']='award-archive-filters';
unset($column);
$table = admin_table_prepare($awards, $columns, 'display_order');
?>
<h3 class="h5">Archived awards</h3>
<p class="text-muted">Restore returns an award to Awards as an unpublished draft, keeping its images and winner history. Review it before publishing.</p>
<p class="text-muted">Permanently Delete removes the award and all its winner history. This cannot be undone. Library images and uploaded image files are retained.</p>
<div class="card-soft p-3">
<form method="get" id="award-archive-filters" class="text-end mb-2"><input type="hidden" name="tab" value="awards"><button class="btn btn-sm btn-outline-secondary">Filter</button> <a href="archives.php?tab=awards" class="btn btn-sm btn-link">Clear</a></form>
<?php echo admin_table_record_count($table, 'archived award', 'archived awards'); ?>
<div class="table-responsive"><table class="table align-middle"><thead><tr>
<?php foreach ($columns as $key=>$column): ?><th><?php echo admin_table_heading($key,$column,$table['sort_key'],$table['sort_dir']); ?></th><?php endforeach; ?><th>Actions</th></tr>
<tr class="admin-table-filter-row"><?php foreach ($columns as $key=>$column): ?><th><?php echo admin_table_filter($key,$column,$table['filters']); ?></th><?php endforeach; ?><th></th></tr></thead><tbody>
<?php foreach ($table['rows'] as $award): ?><tr><td><?php echo h($award['name']); ?></td><td><?php echo (int)$award['display_order']; ?></td><td>
<form method="post" class="d-inline" data-confirm-title="Restore award?" data-confirm-message="<?php echo h('Restore “'.$award['name'].'” as an unpublished draft?'); ?>" data-confirm-button="Restore as Draft"><?php echo csrf_input(); ?><input type="hidden" name="tab" value="awards"><input type="hidden" name="award_id" value="<?php echo (int)$award['id']; ?>"><input type="hidden" name="action" value="restore_award"><button class="btn btn-sm btn-outline-success">Restore as Draft</button></form>
<form method="post" class="d-inline" data-confirm-title="Permanently delete award?" data-confirm-message="<?php echo h('Permanently delete “'.$award['name'].'” and all its winner history? This cannot be undone. Library images and uploaded image files will be kept.'); ?>" data-confirm-style="danger" data-confirm-button="Permanently Delete" data-confirm-require-text="DELETE"><?php echo csrf_input(); ?><input type="hidden" name="tab" value="awards"><input type="hidden" name="award_id" value="<?php echo (int)$award['id']; ?>"><input type="hidden" name="action" value="purge_award"><button class="btn btn-sm btn-outline-danger">Permanently Delete</button></form>
</td></tr><?php endforeach; ?>
<?php if (!$table['rows']): ?><tr><td colspan="3" class="text-muted">No archived awards match the current filters.</td></tr><?php endif; ?>
</tbody></table></div><?php echo admin_table_pagination($table); ?></div>
