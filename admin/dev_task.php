<?php
declare(strict_types=1);
require __DIR__ . '/_bootstrap.php';
require_once __DIR__.'/media_image_actions.php';
ensureDevTaskTables($pdo);
$assignableUsers = devTaskAssignableUsers($pdo);
$testerUserIds = array_map('intval', array_column(devTaskTesterUsers($pdo), 'id'));

$taskId = max(0, (int)($_GET['id'] ?? $_POST['task_id'] ?? 0));
if (empty($_SESSION['dev_task_csrf'])) $_SESSION['dev_task_csrf'] = bin2hex(random_bytes(24));
$csrf = (string)$_SESSION['dev_task_csrf'];
$canEditTaskTitle = strtolower((string)($currentUser['role'] ?? '')) === 'developer';

// Archived tasks can only be restored or purged from Archives, including stale forms.
if ($taskId > 0) {
    $state = $pdo->prepare('SELECT status FROM dev_tasks WHERE id=?');
    $state->execute([$taskId]);
    if ($state->fetchColumn() === 'archived') {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            http_response_code(409); exit('This task is archived. Restore it from Archives before editing.');
        }
        header('Location: '.(devTaskCanManageArchives($currentUser) ? 'archives.php?tab=dev_tasks' : 'dev_tasks.php')); exit;
    }
}

$canRemoveTaskImages = in_array(strtolower((string)($currentUser['role'] ?? '')), ['developer','superadmin','admin','manager'], true);
$removeTaskImageHandled = false;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'remove_record_image') {
    if (!$canRemoveTaskImages) {
        http_response_code(403);
        $alerts[]=['type'=>'danger','message'=>'You cannot remove task screenshots.'];
        $removeTaskImageHandled = true;
    } else {
        $removeTaskImageHandled = admin_handle_record_image_delete($pdo, 'task_screenshot', (int)($_POST['message_id'] ?? 0), 'dev_task.php?id='.$taskId, $alerts, (string)$taskId);
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$removeTaskImageHandled) {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $alerts[] = ['type'=>'danger','message'=>'Your session token expired. Please try again.'];
    } else {
        $action = (string)($_POST['action'] ?? '');
        if (($action === 'archive_task' || (in_array($action, ['save_task','status'], true) && ($_POST['status'] ?? '') === 'archived')) && $taskId > 0) {
            if (devTaskArchiveAction($pdo, $taskId, 'archive', $currentUser, (string)($_POST['delete_confirmation'] ?? ''), $alerts)) {
                $_SESSION['flash_success']='Task archived. Its conversation and screenshots have been retained.';
                header('Location: dev_tasks.php'); exit;
            }
        } elseif ($action === 'create') {
            $newId = devTaskCreate($pdo, $_POST, $_FILES['image'] ?? [], $currentUser, $alerts);
            if ($newId) { $_SESSION['flash_success']='Dev task created.'; header('Location: dev_task.php?id='.$newId); exit; }
        } elseif ($action === 'save_title' && $taskId > 0) {
            if (!$canEditTaskTitle) {
                http_response_code(403);
                $alerts[] = ['type'=>'danger','message'=>'Only Developers can edit task titles.'];
            } else {
                $title = trim((string)($_POST['title'] ?? ''));
                if ($title === '' || mb_strlen($title) > 255) {
                    $alerts[] = ['type'=>'danger','message'=>'Enter a task title between 1 and 255 characters.'];
                } else {
                    $stmt = $pdo->prepare("UPDATE dev_tasks SET title=:title,updated_by=:user WHERE id=:id AND status<>'archived'");
                    $stmt->execute([':title'=>$title, ':user'=>(int)$currentUser['id'], ':id'=>$taskId]);
                    $_SESSION['flash_success']='Task title updated.';
                    header('Location: dev_task.php?id='.$taskId); exit;
                }
            }
        } elseif ($action === 'reply' && $taskId > 0) {
            if (devTaskAddMessage($pdo, $taskId, (string)($_POST['message'] ?? ''), $_FILES['image'] ?? [], $currentUser, $alerts)) {
                // Return to the task header after adding a reply so the assignment controls
                // and Back to tasks button remain in view.
                $_SESSION['flash_success']='Reply added.'; header('Location: dev_task.php?id='.$taskId); exit;
            }
        } elseif ($action === 'save_notes' && $taskId > 0) {
            if (devTaskSaveNotes($pdo, $taskId, (string)($_POST['task_notes'] ?? ''), $currentUser)) {
                $_SESSION['flash_success']='Task notes updated.'; header('Location: dev_task.php?id='.$taskId.'#task-notes'); exit;
            }
        } elseif ($action === 'close_task' && $taskId > 0) {
            $stmt = $pdo->prepare("UPDATE dev_tasks SET status='closed',priority=6,next_action_by=NULL,next_action_group=NULL,closed_by=:closed_by,closed_at=:closed_at,updated_by=:updated_by WHERE id=:id AND status<>'archived'");
            $stmt->execute([':closed_by'=>(int)$currentUser['id'], ':closed_at'=>date('Y-m-d H:i:s'), ':updated_by'=>(int)$currentUser['id'], ':id'=>$taskId]);
            $_SESSION['flash_success']='Task closed, next action unassigned and priority set to 6 — N/A-Done.';
            header('Location: dev_task.php?id='.$taskId); exit;
        } elseif ($action === 'save_task' && $taskId > 0) {
            $priority = (int)($_POST['priority'] ?? 3);
            $requestedStatus = (string)($_POST['status'] ?? 'open');
            $status = in_array($requestedStatus, ['open','completed','future','closed','on_hold'], true) ? $requestedStatus : '';
            $allocation = devTaskAllocation($pdo, $_POST['next_action_by'] ?? 0, $alerts);
            if ($priority < 1 || $priority > 6) $alerts[] = ['type'=>'danger','message'=>'Priority must be between 1 and 6.'];
            if ($status === '') $alerts[] = ['type'=>'danger','message'=>'Please select a valid status.'];
            if (!$alerts) {
                $stmt = $pdo->prepare("UPDATE dev_tasks SET priority=:priority,next_action_by=:next_action_by,next_action_group=:next_action_group,status=:status,closed_by=:closed_by,closed_at=:closed_at,updated_by=:updated_by WHERE id=:id AND status<>'archived'");
                $stmt->execute([
                    ':priority'=>$priority,
                    ':next_action_by'=>$allocation['user_id'],
                    ':next_action_group'=>$allocation['group'],
                    ':status'=>$status,
                    ':closed_by'=>$status==='closed'?(int)$currentUser['id']:null,
                    ':closed_at'=>$status==='closed'?date('Y-m-d H:i:s'):null,
                    ':updated_by'=>(int)$currentUser['id'],
                    ':id'=>$taskId,
                ]);
                $_SESSION['flash_success']='Task updated.'; header('Location: dev_task.php?id='.$taskId); exit;
            }
        } elseif ($action === 'status' && $taskId > 0) {
            $requestedStatus = (string)($_POST['status'] ?? 'open');
            $status = in_array($requestedStatus, ['open','completed','future','closed','on_hold'], true) ? $requestedStatus : 'open';
            $stmt=$pdo->prepare("UPDATE dev_tasks SET status=:status,closed_by=:by,closed_at=:at,updated_by=:updated_by WHERE id=:id AND status<>'archived'");
            $stmt->execute([':status'=>$status, ':by'=>$status==='closed'?(int)$currentUser['id']:null, ':at'=>$status==='closed'?date('Y-m-d H:i:s'):null, ':updated_by'=>(int)$currentUser['id'], ':id'=>$taskId]);
            $_SESSION['flash_success']=$status==='closed'?'Task closed.':($status==='completed'?'Task marked completed and ready for review.':($status==='future'?'Task moved to Future.':($status==='on_hold'?'Task placed On Hold.':'Task reopened.'))); header('Location: dev_task.php?id='.$taskId); exit;
        } elseif ($action === 'priority' && $taskId > 0) {
            $priority=(int)($_POST['priority']??3);
            if ($priority >= 1 && $priority <= 6) { $pdo->prepare("UPDATE dev_tasks SET priority=:p,updated_by=:user WHERE id=:id AND status<>'archived'")->execute([':p'=>$priority, ':user'=>(int)$currentUser['id'], ':id'=>$taskId]); $_SESSION['flash_success']='Priority updated.'; header('Location: dev_task.php?id='.$taskId); exit; }
        } elseif ($action === 'assignee' && $taskId > 0) {
            $allocation = devTaskAllocation($pdo, $_POST['next_action_by'] ?? 0, $alerts);
            if (!$alerts) { $pdo->prepare("UPDATE dev_tasks SET next_action_by=:user,next_action_group=:group_name,updated_by=:updated_by WHERE id=:id AND status<>'archived'")->execute([':user'=>$allocation['user_id'], ':group_name'=>$allocation['group'], ':updated_by'=>(int)$currentUser['id'], ':id'=>$taskId]); $_SESSION['flash_success']='Next action updated.'; header('Location: dev_task.php?id='.$taskId); exit; }
        }
    }
}

$task = null; $messages=[];
if ($taskId > 0) {
    $stmt=$pdo->prepare('SELECT *,UNIX_TIMESTAMP(created_at) AS created_at_ts FROM dev_tasks WHERE id=:id'); $stmt->execute([':id'=>$taskId]); $task=$stmt->fetch() ?: null;
    if ($task) { $stmt=$pdo->prepare('SELECT *,UNIX_TIMESTAMP(created_at) AS created_at_ts FROM dev_task_messages WHERE task_id=:id ORDER BY created_at,id'); $stmt->execute([':id'=>$taskId]); $messages=$stmt->fetchAll() ?: []; }
    if (!$task) { http_response_code(404); $alerts[]=['type'=>'danger','message'=>'Dev task not found.']; }
}
admin_layout_start($task ? 'Dev Task #'.$taskId : 'New Dev Task', 'dev_tasks');
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
<div><div class="small text-muted"><?php echo $task?'Dev Task #'.$taskId:'Create a question, fault or suggestion'; ?></div><h5 class="mb-0"><?php echo $task?h($task['title']):'New Dev Task'; ?></h5></div>
<div class="d-flex flex-wrap gap-2">
<?php if ($task && $canEditTaskTitle): ?><button class="btn btn-outline-primary" type="button" data-bs-toggle="collapse" data-bs-target="#edit-task-title" aria-expanded="<?php echo ($_POST['action'] ?? '') === 'save_title' ? 'true' : 'false'; ?>" aria-controls="edit-task-title">Edit Title</button><?php endif; ?>
<a class="btn btn-outline-secondary" href="dev_tasks.php">Back To Tasks</a></div></div>
<?php if ($task && $canEditTaskTitle): ?>
<div class="collapse <?php echo ($_POST['action'] ?? '') === 'save_title' ? 'show' : ''; ?>" id="edit-task-title"><form method="post" class="card-soft p-3 mb-3">
<input type="hidden" name="csrf" value="<?php echo h($csrf); ?>"><input type="hidden" name="action" value="save_title"><input type="hidden" name="task_id" value="<?php echo $taskId; ?>">
<label class="form-label" for="edit-title">Task title</label><input class="form-control mb-2" id="edit-title" name="title" maxlength="255" required value="<?php echo h(($_POST['action'] ?? '') === 'save_title' ? (string)($_POST['title'] ?? '') : $task['title']); ?>">
<button class="btn btn-sm btn-success">Save Title</button>
</form></div>
<?php endif; ?>

<?php if (!$task && $taskId===0): ?>
<div class="card-soft p-4"><form method="post" enctype="multipart/form-data">
<input type="hidden" name="csrf" value="<?php echo h($csrf); ?>"><input type="hidden" name="action" value="create">
<div class="mb-3"><label class="form-label" for="title">Short title</label><input class="form-control" id="title" name="title" maxlength="255" required value="<?php echo h($_POST['title']??''); ?>"></div>
<div class="mb-3"><label class="form-label" for="message">Question, fault or suggestion</label><textarea class="form-control" id="message" name="message" rows="7" required><?php echo h($_POST['message']??''); ?></textarea></div>
<div class="row g-3"><div class="col-md-3"><label class="form-label" for="priority">Priority</label><select class="form-select" id="priority" name="priority"><?php for($p=1;$p<=6;$p++): ?><option value="<?php echo $p; ?>" <?php echo (int)($_POST['priority']??3)===$p?'selected':''; ?>><?php echo $p; ?> — <?php echo ['','Urgent','High','Normal','Low','When possible','N/A-Done'][$p]; ?></option><?php endfor; ?></select></div>
<div class="col-md-4"><label class="form-label" for="next-action-by">Next action by</label><select class="form-select" id="next-action-by" name="next_action_by"><option value="">Unassigned</option><option value="group:testers" <?php echo ($_POST['next_action_by']??'')==='group:testers'?'selected':''; ?>>Test Group</option><?php foreach($assignableUsers as $assignableUser): $assignableName=devTaskAuthorName($assignableUser); ?><option value="<?php echo (int)$assignableUser['id']; ?>" <?php echo (int)($_POST['next_action_by']??0)===(int)$assignableUser['id']?'selected':''; ?>><?php echo h($assignableName); ?></option><?php endforeach; ?></select><div class="form-text">Test Group includes every user marked as a tester.</div></div>
<div class="col-md-5"><label class="form-label" for="image">Screenshot (optional)</label><input class="form-control" id="image" type="file" name="image" accept="image/jpeg,image/png,image/gif,image/webp"><div class="form-text">JPG, PNG, GIF or WebP, up to 10 MB.</div></div></div>
<button class="btn btn-success mt-4">Create Task</button></form></div>
<?php elseif ($task): ?>
<style>
    .dev-task-notes { min-height:320px; }
    .dev-task-notes textarea { min-height:220px; }
</style>
<div class="card-soft p-3 mb-4"><div class="d-flex flex-wrap gap-3 align-items-end justify-content-between">
<div><span class="badge <?php echo $task['status']==='open'?'text-bg-success':($task['status']==='completed'?'text-bg-primary':($task['status']==='future'?'text-bg-warning':'text-bg-secondary')); ?> me-2"><?php echo h($task['status'] === 'on_hold' ? 'On Hold' : ucfirst($task['status'])); ?></span><?php if((int)($task['next_action_by']??0)===(int)$currentUser['id'] || (($task['next_action_group']??'')==='test_group' && in_array((int)$currentUser['id'], $testerUserIds, true))): ?><span class="badge text-bg-primary me-2">Your next action</span><?php endif; ?><span class="text-muted small">Created <?php echo h(admin_display_datetime((int)$task['created_at_ts'])); ?></span></div>
<form method="post" class="d-flex flex-wrap gap-2 align-items-end"><input type="hidden" name="csrf" value="<?php echo h($csrf); ?>"><input type="hidden" name="task_id" value="<?php echo $taskId; ?>">
<div><label class="form-label small mb-1" for="task-priority">Priority</label><select class="form-select form-select-sm" id="task-priority" name="priority"><?php for($p=1;$p<=6;$p++): ?><option value="<?php echo $p; ?>" <?php echo (int)$task['priority']===$p?'selected':''; ?>><?php echo $p; ?> — <?php echo ['','Urgent','High','Normal','Low','When possible','N/A-Done'][$p]; ?></option><?php endfor; ?></select></div>
<div><label class="form-label small mb-1" for="task-assignee">Next action by</label><select class="form-select form-select-sm" id="task-assignee" name="next_action_by"><option value="">Unassigned</option><option value="group:testers" <?php echo ($task['next_action_group']??'')==='test_group'?'selected':''; ?>>Test Group</option><?php foreach($assignableUsers as $assignableUser): ?><option value="<?php echo (int)$assignableUser['id']; ?>" <?php echo (($task['next_action_group']??'')!=='test_group' && (int)($task['next_action_by']??0)===(int)$assignableUser['id'])?'selected':''; ?>><?php echo h(devTaskAuthorName($assignableUser)); ?></option><?php endforeach; ?></select></div>
<div><label class="form-label small mb-1" for="task-status">Status</label><select class="form-select form-select-sm" id="task-status" name="status"><option value="open" <?php echo $task['status']==='open'?'selected':''; ?>>Open</option><option value="completed" <?php echo $task['status']==='completed'?'selected':''; ?>>Completed — ready for review</option><option value="on_hold" <?php echo $task['status']==='on_hold'?'selected':''; ?>>On Hold</option><option value="future" <?php echo $task['status']==='future'?'selected':''; ?>>Future</option><option value="closed" <?php echo $task['status']==='closed'?'selected':''; ?>>Closed</option><?php if (devTaskCanManageArchives($currentUser)): ?><option value="archived">Archived</option><?php endif; ?></select></div>
<button id="update-dev-task" class="btn btn-sm btn-success" type="submit" name="action" value="save_task">Update Task</button><button class="btn btn-sm btn-outline-secondary" type="submit" name="action" value="close_task">Close Task</button></form></div></div>
<script>
(() => {
    const status = document.getElementById('task-status');
    const update = document.getElementById('update-dev-task');
    function syncArchiveConfirmation() {
        if (status.value === 'archived') {
            update.dataset.confirmTitle = 'Archive task?';
            update.dataset.confirmMessage = 'Move this task to Archives? Its conversation and screenshots will be kept.';
            update.dataset.confirmButton = 'Archive Task';
            update.dataset.confirmStyle = 'primary';
        } else {
            for (const key of ['confirmTitle','confirmMessage','confirmButton','confirmStyle','confirmRequireText']) delete update.dataset[key];
            const confirmation = update.form.elements.namedItem('delete_confirmation');
            if (confirmation) confirmation.value = '';
        }
    }
    status.addEventListener('change', syncArchiveConfirmation);
    syncArchiveConfirmation();
})();
</script>
<div id="conversation">
<div class="row g-3 mb-3 align-items-start">
<div class="col-md-8">
<?php if ($messages): $message=$messages[0]; ?><article class="card-soft p-3"><div class="d-flex justify-content-between gap-3 mb-2"><strong><?php echo h($message['author_name']); ?></strong><time class="small text-muted text-nowrap"><?php echo h(admin_display_datetime((int)$message['created_at_ts'])); ?></time></div><div style="white-space:pre-wrap"><?php echo h($message['message']); ?></div><?php if(!empty($message['image_filename'])): ?><a href="<?php echo h(image_upload_public_path('dev-tasks','original',$message['image_filename'])); ?>" target="_blank" rel="noopener" class="d-inline-block mt-3"><img class="img-fluid rounded border" style="max-height:420px" src="<?php echo h(image_upload_public_path('dev-tasks','lg',$message['image_filename'])); ?>" alt="Screenshot attached by <?php echo h($message['author_name']); ?>"></a><?php if ($canRemoveTaskImages) echo '<div>'.admin_record_image_delete_button('task_screenshot', (int)$message['id']).'</div>'; ?><?php endif; ?></article><?php endif; ?>
</div>
<div class="col-md-4"><aside class="dev-task-notes card-soft p-3" id="task-notes"><h6 class="mb-2">Task notes</h6><p class="small text-muted mb-2">A shared running list for this task.</p><form method="post"><input type="hidden" name="csrf" value="<?php echo h($csrf); ?>"><input type="hidden" name="action" value="save_notes"><input type="hidden" name="task_id" value="<?php echo $taskId; ?>"><textarea class="form-control" name="task_notes" rows="12" placeholder="Add notes, checklist items or decisions…"><?php echo h((string)($task['task_notes'] ?? '')); ?></textarea><button class="btn btn-sm btn-success mt-2">Save Notes</button></form></aside></div>
</div>
<?php foreach(array_slice($messages,1) as $message): ?><article class="card-soft p-3 mb-3"><div class="d-flex justify-content-between gap-3 mb-2"><strong><?php echo h($message['author_name']); ?></strong><time class="small text-muted text-nowrap"><?php echo h(admin_display_datetime((int)$message['created_at_ts'])); ?></time></div><div style="white-space:pre-wrap"><?php echo h($message['message']); ?></div><?php if(!empty($message['image_filename'])): ?><a href="<?php echo h(image_upload_public_path('dev-tasks','original',$message['image_filename'])); ?>" target="_blank" rel="noopener" class="d-inline-block mt-3"><img class="img-fluid rounded border" style="max-height:420px" src="<?php echo h(image_upload_public_path('dev-tasks','lg',$message['image_filename'])); ?>" alt="Screenshot attached by <?php echo h($message['author_name']); ?>"></a><?php if ($canRemoveTaskImages) echo '<div>'.admin_record_image_delete_button('task_screenshot', (int)$message['id']).'</div>'; ?><?php endif; ?></article><?php endforeach; ?>
</div>
<div class="card-soft p-4 mt-4"><h6>Add to the conversation</h6><form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?php echo h($csrf); ?>"><input type="hidden" name="action" value="reply"><input type="hidden" name="task_id" value="<?php echo $taskId; ?>"><textarea class="form-control mb-3" name="message" rows="5" required placeholder="Write a reply…"><?php echo h($_POST['message']??''); ?></textarea><label class="form-label" for="reply-image">Attach screenshot (optional)</label><input class="form-control" id="reply-image" type="file" name="image" accept="image/jpeg,image/png,image/gif,image/webp"><button class="btn btn-success mt-3">Add Reply</button></form></div>
<?php endif; ?>
<?php if ($canRemoveTaskImages) foreach ($messages as $message) { if (!empty($message['image_filename'])) echo admin_record_image_delete_form('task_screenshot', (int)$message['id'], ['task_id'=>$taskId,'message_id'=>$message['id']]); } ?>
<?php admin_layout_end(); ?>
