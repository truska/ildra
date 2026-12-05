<?php
declare(strict_types=1);
if (!isset($activeTab, $pdo) || !isset(contentArchiveTypes()[$activeTab]) || !canManageArchives((string)($currentUser['role']??''))) { http_response_code(404); exit; }
$definition = contentArchiveType($activeTab);
$columns = [
    'archive_name'=>['label'=>'Title / name','filter'=>'text','sortable'=>true,'form'=>'content-archive-filters'],
    'updated_at'=>['label'=>'Last updated','filter'=>'date','sortable'=>true,'form'=>'content-archive-filters'],
];
$table = admin_table_prepare(fetchArchivedContent($pdo, $activeTab), $columns, 'updated_at', 'desc');
$restoreLabel = 'Restore as Draft';
?>
<h3 class="h5">Archived <?php echo h($definition['label']); ?></h3>
<p class="text-muted">Restore returns an item to its main list as unpublished or unavailable. Review it before publishing or enabling. Content, images and related records are retained.</p>
<div class="card-soft p-3">
<form method="get" id="content-archive-filters" class="text-end mb-2"><input type="hidden" name="tab" value="<?php echo h($activeTab); ?>"><button class="btn btn-sm btn-outline-secondary">Filter</button> <a class="btn btn-sm btn-link" href="archives.php?tab=<?php echo h($activeTab); ?>">Clear</a></form>
<?php echo admin_table_record_count($table,'archived item','archived items'); ?>
<div class="table-responsive"><table class="table align-middle"><thead><tr><?php foreach($columns as $key=>$column): ?><th><?php echo admin_table_heading($key,$column,$table['sort_key'],$table['sort_dir']); ?></th><?php endforeach; ?><th>Actions</th></tr><tr class="admin-table-filter-row"><?php foreach($columns as $key=>$column): ?><th><?php echo admin_table_filter($key,$column,$table['filters']); ?></th><?php endforeach; ?><th></th></tr></thead><tbody>
<?php foreach($table['rows'] as $item): ?><tr><td><?php echo h($item['archive_name']); ?></td><td><?php echo h(admin_display_datetime($item['updated_at']??null)); ?></td><td><form method="post" data-confirm-title="Restore archived item?" data-confirm-message="<?php echo h('Restore “'.$item['archive_name'].'”? '.'It will remain unpublished or unavailable until reviewed.'); ?>" data-confirm-button="<?php echo h($restoreLabel); ?>"><?php echo csrf_input(); ?><input type="hidden" name="tab" value="<?php echo h($activeTab); ?>"><input type="hidden" name="action" value="restore_content"><input type="hidden" name="id" value="<?php echo (int)$item['id']; ?>"><button class="btn btn-sm btn-outline-success"><?php echo h($restoreLabel); ?></button></form></td></tr><?php endforeach; ?>
<?php if(!$table['rows']): ?><tr><td colspan="3" class="text-muted">No archived items match the current filters.</td></tr><?php endif; ?>
</tbody></table></div><?php echo admin_table_pagination($table); ?></div>
