<?php
declare(strict_types=1);
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../admin_settings_audit.php';
require_once __DIR__ . '/table_sort.php';
require_once __DIR__ . '/audit_presentation.php';
if (!roleIsSuperadminOrDeveloper((string)($currentUser['role'] ?? ''))) {
    http_response_code(403);
    exit('Access denied.');
}
header('Cache-Control: no-store, private');
ensureAdminAuditLogTable($pdo);
$records = $pdo->query("SELECT a.*, u.first_name, u.last_name, u.email FROM admin_audit_log a LEFT JOIN users u ON u.id=a.actor_user_id ORDER BY a.created_at DESC,a.id DESC")->fetchAll();
$actions = $areas = $actors = [];
foreach ($records as &$record) {
    $detail = json_decode((string)($record['detail_json'] ?? ''), true);
    $record['detail'] = adminAuditSafeValue(is_array($detail) ? $detail : []);
    $record['actor'] = trim((string)($record['detail']['actor_name'] ?? trim((string)($record['first_name'] ?? '') . ' ' . (string)($record['last_name'] ?? ''))));
    $email = (string)($record['detail']['actor_email'] ?? $record['email'] ?? '');
    $record['actor'] = ($record['actor'] !== '' ? $record['actor'] . ' · ' : '') . $email;
    if ($record['actor'] === '') $record['actor'] = $record['actor_user_id'] ? 'User #' . $record['actor_user_id'] : 'Unknown';
    $record['section'] = (string)($record['detail']['section'] ?? '');
    $record['area'] = auditReadableLabel((string)$record['target_type']);
    $record['reference'] = $record['target_type'] === 'settings' ? auditReadableLabel((string)($record['target_id'] ?: $record['section'])) : (string)$record['target_id'];
    $record['summary'] = auditReadableSummary($record);
    $areas[$record['target_type']] = $record['area'];
    $record['search_details'] = $record['summary'].' '.json_encode($record['detail'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $record['day'] = substr((string)$record['created_at'], 0, 10);
    $actions[$record['action_key']] = auditReadableAction($record['action_key']);
    $actors[$record['actor']] = $record['actor'];
}
unset($record);
asort($actions); asort($areas); asort($actors);
$columns = [
    'day'=>['label'=>'When','field'=>'day','sortable'=>true,'sort_value'=>static fn(array $r)=>$r['created_at'],'filter'=>'date'],
    'actor'=>['label'=>'Who','sortable'=>true,'filter'=>'select','options'=>$actors],
    'action_key'=>['label'=>'Action','sort_value'=>static fn(array $r)=>auditReadableAction($r['action_key']),'sortable'=>true,'filter'=>'select','options'=>$actions],
    'target_type'=>['label'=>'Area','sortable'=>true,'filter'=>'select','options'=>$areas,'sort_value'=>static fn(array $r)=>$r['area']],
    'target_id'=>['label'=>'ID / section','field'=>'reference','sortable'=>true,'filter'=>'text'],
    'ip_address'=>['label'=>'IP address','sortable'=>true,'filter'=>'text'],
    'search_details'=>['label'=>'Changes / details','filter'=>'text','placeholder'=>'Search changed fields or values'],
];
if (!empty($_GET['section'])) $records = array_values(array_filter($records, static fn(array $r) => $r['section'] === (string)$_GET['section']));
$table = admin_table_prepare($records, $columns, 'day', 'desc');
admin_layout_start('Audit Log', 'audit_log');
?>
<?php echo render_back_navigation('tech.php', 'Back To Tech', 'Technical tools'); ?>
<div class="card-soft p-4">
    <h5>Audit Log</h5>
    <p class="text-muted small">Settings changes and existing recorded admin actions. Settings history starts when logging is enabled; earlier changes cannot be reconstructed. Unchanged saves do not add entries. Times are shown in UK time. Area identifies the type of affected record. ID / section shows its record ID, or the settings section that changed. Settings sections do not necessarily represent public page edits. This is a read-only record.</p>
    <?php echo admin_table_record_count($table, 'entry', 'entries'); ?>
    <form method="get" action="audit_log.php">
        <input type="hidden" name="sort" value="<?php echo h($table['sort_key']); ?>">
        <input type="hidden" name="dir" value="<?php echo h($table['sort_dir']); ?>">
        <input type="hidden" name="per_page" value="<?php echo (int)$table['pagination']['per_page']; ?>">
        <div class="d-flex justify-content-end gap-2 mb-2"><button type="submit" class="btn btn-sm btn-outline-secondary">Apply filters</button><a href="audit_log.php" class="btn btn-sm btn-secondary">Clear All</a></div>
        <div class="table-responsive"><table class="table table-sm align-middle">
            <thead><tr><?php foreach ($columns as $key=>$column): ?><th><?php echo admin_table_heading($key,$column,$table['sort_key'],$table['sort_dir']); ?></th><?php endforeach; ?></tr>
            <tr class="admin-table-filter-row"><?php foreach ($columns as $key=>$column): ?><th><?php echo admin_table_filter($key,$column,$table['filters']); ?></th><?php endforeach; ?></tr></thead>
            <tbody><?php foreach ($table['rows'] as $record): ?><tr>
                <td class="text-nowrap"><?php echo h(auditDisplayDatetime($record['created_at'])); ?></td>
                <td><?php echo h($record['actor']); ?><?php if ($record['actor_user_id']): ?><div class="small text-muted">User #<?php echo (int)$record['actor_user_id']; ?></div><?php endif; ?></td>
                <td><?php echo h(auditReadableAction($record['action_key'])); ?></td>
                <td><?php echo h($record['area'] ?: '—'); ?></td>
                <td><?php echo h($record['reference'] ?: '—'); ?></td>
                <td><?php echo h($record['ip_address'] ?: '—'); ?></td>
                <td><div class="mb-1"><?php echo h($record['summary']); ?></div>
                    <?php if ($record['detail']): ?>
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-audit-details aria-expanded="false" aria-controls="audit-details-<?php echo (int)$record['id']; ?>">Show details<?php if (!empty($record['detail']['changes'])): ?> (<?php $changeCount = count($record['detail']['changes']); echo $changeCount . ($changeCount === 1 ? ' field changed' : ' fields changed'); ?>)<?php endif; ?></button>
                        <?php if (($record['detail']['outcome'] ?? '') === 'partial'): ?><span class="badge text-bg-warning">Partial save</span><?php endif; ?>
                    <?php endif; ?>
                </td>
            </tr>
            <?php if ($record['detail']): ?>
                <tr id="audit-details-<?php echo (int)$record['id']; ?>" hidden>
                    <td colspan="<?php echo count($columns); ?>" class="bg-light p-3">
                        <div class="row"><div class="col-12">
                            <h6>Details: <?php echo h(auditReadableAction($record['action_key'])); ?> — <?php echo h($record['area'].' / '.$record['reference']); ?></h6>
                            <?php if (!empty($record['detail']['changes'])): ?>
                                <table class="table table-sm table-bordered bg-white mb-0" data-admin-table-static style="width:100%;table-layout:fixed">
                                    <colgroup><col style="width:24%"><col style="width:38%"><col style="width:38%"></colgroup>
                                    <thead><tr><th scope="col">Setting</th><th scope="col">Before</th><th scope="col">After</th></tr></thead><tbody>
                                    <?php foreach ($record['detail']['changes'] as $field=>$change): ?>
                                        <tr><th scope="row" style="overflow-wrap:anywhere"><?php echo h(auditReadableLabel((string)$field)); ?></th>
                                            <?php foreach (['before','after'] as $side): ?><td><pre class="small mb-0" style="white-space:pre-wrap;overflow-wrap:anywhere"><?php echo h(auditReadableValue($change[$side] ?? null, (string)$field)); ?></pre></td><?php endforeach; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            <?php else: ?>
                                <pre class="small mb-0" style="white-space:pre-wrap;overflow-wrap:anywhere"><?php echo h(auditReadableValue($record['detail'])); ?></pre>
                            <?php endif; ?>
                        </div></div>
                    </td>
                </tr>
            <?php endif; ?>
            <?php endforeach; ?>
            <?php if (!$table['rows']): ?><tr><td colspan="7" class="text-muted">No audit entries match these filters.</td></tr><?php endif; ?></tbody>
        </table></div>
        <?php echo admin_table_pagination($table); ?>
    </form>
</div>
<script>
document.querySelectorAll('[data-audit-details]').forEach(button => {
    const label = button.textContent;
    button.addEventListener('click', () => {
        const row = document.getElementById(button.getAttribute('aria-controls'));
        if (!row) return;
        const expanded = button.getAttribute('aria-expanded') !== 'true';
        row.hidden = !expanded;
        button.setAttribute('aria-expanded', String(expanded));
        button.textContent = expanded ? 'Hide details' : label;
    });
});
</script>
<?php admin_layout_end(); ?>
