<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../admin_settings_audit.php';
require_once __DIR__ . '/campaign_navigation.php';
require_once __DIR__ . '/../views/email_delivery_panel.php';
require_once __DIR__ . '/table_sort.php';

// Email admin is admin+ only (nav hides it, but enforce here too).
$roleKey = strtolower((string)($currentUser['role'] ?? ''));
if (!in_array($roleKey, ['developer', 'superadmin', 'admin', 'manager'], true)) {
    header('Location: ' . $adminBase . '/index.php');
    exit;
}

$view = (string)($_GET['view'] ?? 'log');
if ($view === 'settings') {
    // Keep existing menu links/bookmarks and already-open form submissions working.
    header('Location: '.campaign_navigation_with_return('settings.php?tab=email'), true, ($_SERVER['REQUEST_METHOD']??'GET')==='POST'?307:302);
    exit;
}

admin_layout_start('Email', 'email');
render_campaign_navigation('history',$roleKey);
ensureEmailTables($pdo);

// Log view (default)
$pageSize = 25;
$page = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $pageSize;

$sortKey = (string)($_GET['sort'] ?? 'id');
$sortDir = strtolower((string)($_GET['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

$sortMap = [
    'id' => 'el.id',
    'sent_at' => 'COALESCE(el.sent_at, el.created_at)',
    'to' => 'el.to_email',
    'subject' => 'el.subject',
    'status' => 'el.status',
];
$sortSql = $sortMap[$sortKey] ?? $sortMap['id'];

$filters = [
    'id' => trim((string)($_GET['filter_id'] ?? '')),
    'to' => trim((string)($_GET['filter_to'] ?? '')),
    'subject' => trim((string)($_GET['filter_subject'] ?? '')),
    'status' => trim((string)($_GET['filter_status'] ?? '')),
    'sent' => trim((string)($_GET['filter_sent'] ?? '')),
    'delivery' => trim((string)($_GET['filter_delivery'] ?? '')),
];
$hasFilters = implode('', $filters) !== '';

$emailOptions = $pdo->query("SELECT DISTINCT to_email FROM email_log WHERE to_email <> '' ORDER BY to_email ASC")->fetchAll(PDO::FETCH_COLUMN) ?: [];
$statusOptions = $pdo->query("SELECT DISTINCT status FROM email_log WHERE status <> '' ORDER BY status ASC")->fetchAll(PDO::FETCH_COLUMN) ?: [];

$where = [];
$params = [];
if ($filters['id'] !== '') {
    $where[] = 'CAST(el.id AS CHAR) LIKE :filter_id';
    $params[':filter_id'] = '%' . $filters['id'] . '%';
}
if ($filters['to'] !== '') {
    $where[] = 'el.to_email = :filter_to';
    $params[':filter_to'] = $filters['to'];
}
if ($filters['subject'] !== '') {
    $where[] = 'el.subject LIKE :filter_subject';
    $params[':filter_subject'] = '%' . $filters['subject'] . '%';
}
if ($filters['status'] !== '') {
    $where[] = 'el.status = :filter_status';
    $params[':filter_status'] = $filters['status'];
}
if ($filters['sent'] !== '') {
    $where[] = "COALESCE(DATE_FORMAT(el.sent_at, '%Y-%m-%d %H:%i:%s'), DATE_FORMAT(el.created_at, '%Y-%m-%d %H:%i:%s')) LIKE :filter_sent";
    $params[':filter_sent'] = '%' . $filters['sent'] . '%';
}
$deliveryEventTypes=['delivered','delayed','bounced','invalid','complaint','rejected','rendering_failed'];
if(in_array($filters['delivery'],$deliveryEventTypes,true)){
    $where[]='EXISTS (SELECT 1 FROM email_delivery_events de WHERE de.email_log_id=el.id AND de.event_type=:filter_delivery)';
    $params[':filter_delivery']=$filters['delivery'];
}
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$totalAll = (int)$pdo->query("SELECT COUNT(*) FROM email_log")->fetchColumn();
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM email_log el {$whereSql}");
foreach ($params as $k => $v) {
    $countStmt->bindValue($k, $v);
}
$countStmt->execute();
$total = (int)$countStmt->fetchColumn();
$pages = max(1, (int)ceil($total / $pageSize));
$page = min($page, $pages);
$offset = ($page - 1) * $pageSize;

$stmt = $pdo->prepare("
    SELECT el.id, el.status, el.provider, el.to_email, el.subject, el.body_text, el.body_html, el.error_message, el.sent_at, el.created_at, el.cc, el.bcc, el.meta_json
    FROM email_log el
    {$whereSql}
    ORDER BY {$sortSql} {$sortDir}
    LIMIT :limit OFFSET :offset
");
foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v);
}
$stmt->bindValue(':limit', $pageSize, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$rows = $stmt->fetchAll() ?: [];
$deliveryData=emailDeliveryData($pdo,array_column($rows,'id'));

?>
<div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-3 mb-3">
    <div>
        <div class="text-muted">Email log</div>
        <div class="small text-muted">Showing <?php echo (int)$total; ?><?php echo $hasFilters ? ' of ' . (int)$totalAll : ''; ?></div>
    </div>
    <div class="d-flex gap-2">
        <a class="btn btn-outline-secondary" href="<?php echo h($adminBase); ?>/settings.php?tab=email&amp;return=<?= rawurlencode(campaign_navigation_return('email.php?'.http_build_query($_GET))??'email.php') ?>">Email Settings</a>
    </div>
</div>

<?php $feedbackTopics=email_environment_config()['ses_feedback']['topic_arns']??[]; if(!$feedbackTopics): ?>
<div class="alert alert-info">Amazon delivery feedback is not configured yet. Send acceptance and errors are recorded; delivered, bounce and complaint updates require the SES/SNS connection.</div>
<?php endif; ?>
<p class="small text-muted">“Accepted” confirms submission to the sending system. Delivery feedback appears separately when received from Amazon SES. Use View for recipient details and the event history.</p>
<div class="card-soft p-4">
    <div class="table-responsive">
        <form method="get" class="m-0">
            <input type="hidden" name="sort" value="<?php echo h($sortKey); ?>">
            <input type="hidden" name="dir" value="<?php echo h($sortDir); ?>">
            <table class="table table-sm align-middle mb-0 admin-data-table">
                <thead>
                <tr>
                    <th style="width: 72px;"><?php echo admin_sort_link('id', '#', $sortKey, $sortDir); ?></th>
                    <th><?php echo admin_sort_link('to', 'To', $sortKey, $sortDir); ?></th>
                    <th><?php echo admin_sort_link('subject', 'Subject', $sortKey, $sortDir); ?></th>
                    <th>Sending system</th>
                    <th style="width: 130px;"><?php echo admin_sort_link('status', 'Status', $sortKey, $sortDir); ?></th>
                    <th style="width: 170px;"><?php echo admin_sort_link('sent_at', 'Sent', $sortKey, $sortDir); ?></th>
                    <th style="width: 110px;"></th>
                </tr>
                <tr class="admin-table-filter-row">
                    <th>
                        <div class="admin-table-filter">
                            <input class="form-control" type="search" name="filter_id" value="<?php echo h($filters['id']); ?>" placeholder="ID">
                        </div>
                    </th>
                    <th>
                        <div class="admin-table-filter">
                            <select class="form-select" name="filter_to">
                                <option value="">All emails</option>
                                <?php foreach ($emailOptions as $emailOption): ?>
                                    <?php $emailOption = (string)$emailOption; ?>
                                    <option value="<?php echo h($emailOption); ?>" <?php echo $filters['to'] === $emailOption ? 'selected' : ''; ?>><?php echo h($emailOption); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </th>
                    <th>
                        <div class="admin-table-filter">
                            <input class="form-control" type="search" name="filter_subject" value="<?php echo h($filters['subject']); ?>" placeholder="Subject">
                        </div>
                    </th>
                    <th></th>
                    <th>
                        <div class="admin-table-filter">
                            <select class="form-select" name="filter_status" aria-label="Submission status">
                                <option value="">All</option>
                                <?php foreach ($statusOptions as $statusOption): ?>
                                    <?php $statusOption = (string)$statusOption; ?>
                                    <option value="<?php echo h($statusOption); ?>" <?php echo $filters['status'] === $statusOption ? 'selected' : ''; ?>><?php echo h($statusOption==='sent'?'Accepted by sending system':ucfirst($statusOption)); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <select class="form-select mt-1" name="filter_delivery" aria-label="Delivery event">
                                <option value="">Any delivery event</option>
                                <?php foreach($deliveryEventTypes as $eventType): ?><option value="<?= h($eventType) ?>" <?= $filters['delivery']===$eventType?'selected':'' ?>><?= h(emailDeliveryEventLabel($eventType)) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                    </th>
                    <th>
                        <div class="admin-table-filter">
                            <input class="form-control" type="search" name="filter_sent" value="<?php echo h($filters['sent']); ?>" placeholder="YYYY-MM-DD">
                        </div>
                    </th>
                    <th>
                        <div class="admin-table-filter-actions">
                            <button class="btn btn-sm btn-success" type="submit">Filter</button>
                            <?php if ($hasFilters): ?>
                                <a class="btn btn-sm btn-outline-secondary" href="<?php echo h($adminBase); ?>/email.php?sort=<?php echo h($sortKey); ?>&dir=<?php echo h($sortDir); ?>">Clear</a>
                            <?php endif; ?>
                        </div>
                    </th>
                </tr>
                </thead>
            <tbody>
            <?php if (!$rows): ?>
                <tr><td colspan="7" class="text-muted">No emails yet.</td></tr>
            <?php else: ?>
                <?php foreach ($rows as $r): ?>
                    <?php
                    $id = (int)($r['id'] ?? 0);
                    $status = (string)($r['status'] ?? '');
                    $to = (string)($r['to_email'] ?? '');
                    $subject = (string)($r['subject'] ?? '');
                    $sent = $r['sent_at'] ?? $r['created_at'] ?? null;
                    $snippetSource = (string)($r['body_text'] ?? '');
                    if ($snippetSource === '') {
                        $snippetSource = strip_tags((string)($r['body_html'] ?? ''));
                    }
                    $snippetSource = preg_replace('/\\s+/', ' ', trim($snippetSource)) ?: '';
                    $snippet = function_exists('mb_substr') ? mb_substr($snippetSource, 0, 120) : substr($snippetSource, 0, 120);
                    ?>
                    <tr>
                        <td class="text-muted fw-semibold">#<?php echo (int)$id; ?></td>
                        <td>
                            <div class="fw-semibold"><?php echo h($to); ?></div>
                        </td>
                        <td>
                            <div class="fw-semibold"><?php echo h($subject); ?></div>
                            <?php if ($snippet !== ''): ?>
                                <div class="small text-muted"><?php echo h($snippet); ?></div>
                            <?php endif; ?>
                        </td>
                        <td><?php echo h(($r['provider'] ?? '') === 'ses_smtp' ? 'Amazon SES' : (($r['provider'] ?? '') === 'smtp' ? 'Truska / SMTP' : (string)($r['provider'] ?? ''))); ?></td>
                        <td><?php emailDeliveryRenderSummary($r,$deliveryData[$id]??[]); ?></td>
                        <td class="text-muted"><?php echo h(admin_display_datetime($sent, '')); ?></td>
                        <td class="text-end">
                            <a class="btn btn-sm btn-outline-secondary" href="<?php echo h($adminBase); ?>/email_view.php?id=<?php echo (int)$id; ?>&amp;return=<?= rawurlencode(campaign_navigation_return('email.php?'.http_build_query($_GET))??'email.php') ?>">View</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
            </table>
        </form>
    </div>

    <?php if ($pages > 1): ?>
        <div class="d-flex justify-content-between align-items-center mt-3">
            <div class="small text-muted">Page <?php echo (int)$page; ?> of <?php echo (int)$pages; ?></div>
            <div class="btn-group">
                <?php
                $baseQuery = $_GET;
                $baseQuery['page'] = max(1, $page - 1);
                $prevUrl = '?' . http_build_query($baseQuery);
                $baseQuery['page'] = min($pages, $page + 1);
                $nextUrl = '?' . http_build_query($baseQuery);
                ?>
                <a class="btn btn-sm btn-outline-secondary <?php echo $page <= 1 ? 'disabled' : ''; ?>" href="<?php echo h($prevUrl); ?>">Prev</a>
                <a class="btn btn-sm btn-outline-secondary <?php echo $page >= $pages ? 'disabled' : ''; ?>" href="<?php echo h($nextUrl); ?>">Next</a>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php admin_layout_end(); ?>
