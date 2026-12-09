<?php
declare(strict_types=1);
if (!isset($activeTab, $pdo, $currentUser) || $activeTab !== 'dev_tasks' || !function_exists('devTaskCanManageArchives') || !devTaskCanManageArchives($currentUser)) { http_response_code(404); exit; }
$columns = [
    'id'=>['label'=>'Task ID','filter'=>'text','sortable'=>true,'compare'=>'number'],
    'title'=>['label'=>'Task','filter'=>'text','sortable'=>true],
    'archived_from_status'=>['label'=>'Previous status','filter'=>'select','options'=>['open'=>'Open','completed'=>'Completed','on_hold'=>'On Hold','future'=>'Future','closed'=>'Closed'],'sortable'=>true],
    'updated_at'=>['label'=>'Updated','filter'=>'date','sortable'=>true],
];
foreach ($columns as &$column) $column['form']='dev-task-archive-filters';
unset($column);
$table = admin_table_prepare(fetchArchivedDevTasks($pdo), $columns, 'updated_at');
?>
<div class="d-flex flex-wrap justify-content-between gap-2 mb-3"><h3 class="h5">Archived dev tasks</h3><a class="btn btn-sm btn-outline-secondary" href="dev_tasks.php">Back to Dev Tasks</a></div>
<p class="text-muted">Restore returns a task to its previous status, keeping its notes, assignment and conversation. Permanently Delete removes the task, conversation and all uploaded screenshots and attachments. This cannot be undone.</p>
<div class="card-soft p-3">
<form method="get" id="dev-task-archive-filters" class="text-end mb-2"><input type="hidden" name="tab" value="dev_tasks"><button class="btn btn-sm btn-outline-secondary">Filter</button> <a href="archives.php?tab=dev_tasks" class="btn btn-sm btn-link">Clear</a></form>
<?php echo admin_table_record_count($table, 'archived task', 'archived tasks'); ?>
<div class="table-responsive"><table class="table align-middle"><thead><tr>
<?php foreach ($columns as $key=>$column): ?><th><?php echo admin_table_heading($key,$column,$table['sort_key'],$table['sort_dir']); ?></th><?php endforeach; ?><th>Actions</th></tr>
<tr class="admin-table-filter-row"><?php foreach ($columns as $key=>$column): ?><th><?php echo admin_table_filter($key,$column,$table['filters']); ?></th><?php endforeach; ?><th></th></tr></thead><tbody>
<?php foreach ($table['rows'] as $task): ?><tr><td><?php echo (int)$task['id']; ?></td><td><?php echo h($task['title']); ?></td><td><?php echo h(ucwords(str_replace('_',' ',(string)$task['archived_from_status']))); ?></td><td><?php echo h(admin_display_datetime($task['updated_at'])); ?></td><td>
<form method="post" class="d-inline" data-confirm-title="Restore task?" data-confirm-message="Restore this task to its previous status?" data-confirm-button="Restore"><?php echo csrf_input(); ?><input type="hidden" name="tab" value="dev_tasks"><input type="hidden" name="id" value="<?php echo (int)$task['id']; ?>"><input type="hidden" name="action" value="restore"><button class="btn btn-sm btn-outline-success">Restore</button></form>
<form method="post" class="d-inline" data-confirm-title="Permanently delete task?" data-confirm-message="<?php echo h('Permanently delete “'.$task['title'].'” and its conversation, screenshots and attachments? This cannot be undone.'); ?>" data-confirm-style="danger" data-confirm-button="Permanently Delete" data-confirm-require-text="DELETE"><?php echo csrf_input(); ?><input type="hidden" name="tab" value="dev_tasks"><input type="hidden" name="id" value="<?php echo (int)$task['id']; ?>"><input type="hidden" name="action" value="purge"><button class="btn btn-sm btn-outline-danger">Permanently Delete</button></form>
</td></tr><?php endforeach; ?>
<?php if (!$table['rows']): ?><tr><td colspan="5" class="text-muted">No archived tasks match the current filters.</td></tr><?php endif; ?>
</tbody></table></div><?php echo admin_table_pagination($table); ?></div>
