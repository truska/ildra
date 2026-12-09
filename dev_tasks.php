<?php
declare(strict_types=1);

function ensureDevTaskTables(?PDO $pdo): void
{
    if (!$pdo) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS dev_tasks (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) NOT NULL,
        priority TINYINT UNSIGNED NOT NULL DEFAULT 3,
        status ENUM('open','completed','future','closed','on_hold','archived') NOT NULL DEFAULT 'open',
        created_by INT UNSIGNED NOT NULL,
        updated_by INT UNSIGNED DEFAULT NULL,
        task_notes MEDIUMTEXT NOT NULL,
        next_action_by INT UNSIGNED DEFAULT NULL,
        next_action_group VARCHAR(32) DEFAULT NULL,
        closed_by INT UNSIGNED DEFAULT NULL,
        closed_at DATETIME DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_dev_tasks_status_priority (status, priority, updated_at),
        INDEX idx_dev_tasks_created_by (created_by),
        INDEX idx_dev_tasks_updated_by (updated_by),
        INDEX idx_dev_tasks_next_action_by (next_action_by)
    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $statusColumn = $pdo->query("SHOW COLUMNS FROM dev_tasks LIKE 'status'")->fetch() ?: [];
    if (!str_contains(strtolower((string)($statusColumn['Type'] ?? '')), 'archived')) {
        $pdo->exec("ALTER TABLE dev_tasks MODIFY COLUMN status ENUM('open','completed','future','closed','on_hold','archived') NOT NULL DEFAULT 'open'");
    }
    $pdo->exec("ALTER TABLE dev_tasks ADD COLUMN IF NOT EXISTS archived_from_status VARCHAR(32) DEFAULT NULL");
    $pdo->exec("ALTER TABLE dev_tasks ADD COLUMN IF NOT EXISTS next_action_by INT UNSIGNED DEFAULT NULL AFTER created_by");
    $pdo->exec("ALTER TABLE dev_tasks ADD COLUMN IF NOT EXISTS next_action_group VARCHAR(32) DEFAULT NULL AFTER next_action_by");
    $pdo->exec("ALTER TABLE dev_tasks ADD COLUMN IF NOT EXISTS updated_by INT UNSIGNED DEFAULT NULL AFTER created_by");
    $pdo->exec("ALTER TABLE dev_tasks ADD COLUMN IF NOT EXISTS task_notes MEDIUMTEXT NOT NULL AFTER updated_by");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_dev_tasks_updated_by ON dev_tasks (updated_by)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_dev_tasks_next_action_group ON dev_tasks (next_action_group)");
    $pdo->exec("ALTER TABLE users ADD COLUMN IF NOT EXISTS is_tester TINYINT(1) NOT NULL DEFAULT 0");
    $pdo->exec("CREATE TABLE IF NOT EXISTS dev_task_messages (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        task_id INT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        author_name VARCHAR(180) NOT NULL,
        message TEXT NOT NULL,
        image_filename VARCHAR(255) DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_dev_task_messages_task (task_id, created_at, id)
    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("UPDATE dev_tasks t
        LEFT JOIN dev_task_messages m ON m.id = (
            SELECT m2.id FROM dev_task_messages m2
            WHERE m2.task_id=t.id
            ORDER BY m2.created_at DESC,m2.id DESC LIMIT 1
        )
        SET t.updated_by=COALESCE(m.user_id,t.created_by)
        WHERE t.updated_by IS NULL");
}

function devTaskAssignableUsers(?PDO $pdo): array
{
    if (!$pdo) return [];
    $stmt = $pdo->query("SELECT u.id,u.first_name,u.last_name,u.email
        FROM users u JOIN roles r ON r.id=u.role_id
        WHERE LOWER(r.name) IN ('developer','superadmin','admin','manager','organiser')
        ORDER BY COALESCE(NULLIF(u.first_name,''),u.email),u.last_name,u.email");
    return $stmt->fetchAll() ?: [];
}

function devTaskTesterUsers(?PDO $pdo): array
{
    if (!$pdo) return [];
    $stmt = $pdo->query("SELECT id,first_name,last_name,email FROM users WHERE is_tester=1
        ORDER BY COALESCE(NULLIF(first_name,''),email),last_name,email");
    return $stmt->fetchAll() ?: [];
}

function devTaskAllocation(PDO $pdo, mixed $value, array &$alerts): array
{
    if ((string)$value === 'group:testers') return ['user_id'=>null, 'group'=>'test_group'];
    return ['user_id'=>devTaskAssigneeId($pdo, $value, $alerts), 'group'=>null];
}

function devTaskAssigneeId(PDO $pdo, mixed $value, array &$alerts): ?int
{
    $id = max(0, (int)$value);
    if ($id === 0) return null;
    $stmt = $pdo->prepare("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id
        WHERE u.id=:id AND LOWER(r.name) IN ('developer','superadmin','admin','manager','organiser') LIMIT 1");
    $stmt->execute([':id'=>$id]);
    if ($stmt->fetchColumn()) return $id;
    $alerts[] = ['type'=>'danger', 'message'=>'Please select a valid Next action by user.'];
    return null;
}

function devTaskAuthorName(array $user): string
{
    $name = trim((string)($user['first_name'] ?? '') . ' ' . (string)($user['last_name'] ?? ''));
    return $name !== '' ? $name : (string)($user['email'] ?? 'Admin user');
}

function devTaskUpload(array $file, array &$alerts): ?string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    $error = null;
    $result = image_upload_one($file, [
        'section' => 'dev-tasks',
        'sizes' => ['original' => null, 'lg' => 1600, 'sm' => 400],
        'max_bytes' => 10 * 1024 * 1024,
    ], $error);
    if (!$result) $alerts[] = ['type' => 'danger', 'message' => $error ?: 'The screenshot could not be uploaded.'];
    return $result['filename'] ?? null;
}

function devTaskCreate(PDO $pdo, array $data, array $file, array $user, array &$alerts): ?int
{
    $title = trim((string)($data['title'] ?? ''));
    $message = trim((string)($data['message'] ?? ''));
    $priority = (int)($data['priority'] ?? 3);
    $allocation = devTaskAllocation($pdo, $data['next_action_by'] ?? 0, $alerts);
    if ($title === '') $alerts[] = ['type' => 'danger', 'message' => 'Please enter a task title.'];
    if ($message === '') $alerts[] = ['type' => 'danger', 'message' => 'Please describe the task, question or fault.'];
    if ($priority < 1 || $priority > 6) $alerts[] = ['type' => 'danger', 'message' => 'Priority must be between 1 and 6.'];
    if ($alerts) return null;
    $image = devTaskUpload($file, $alerts);
    if ($alerts) return null;
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("INSERT INTO dev_tasks (title, priority, status, created_by, updated_by, task_notes, next_action_by, next_action_group) VALUES (:title,:priority,'open',:user,:user,'',:next_action_by,:next_action_group)");
        $stmt->execute([':title'=>$title, ':priority'=>$priority, ':user'=>(int)$user['id'], ':next_action_by'=>$allocation['user_id'], ':next_action_group'=>$allocation['group']]);
        $id = (int)$pdo->lastInsertId();
        $stmt = $pdo->prepare('INSERT INTO dev_task_messages (task_id,user_id,author_name,message,image_filename) VALUES (:task,:user,:author,:message,:image)');
        $stmt->execute([':task'=>$id, ':user'=>(int)$user['id'], ':author'=>devTaskAuthorName($user), ':message'=>$message, ':image'=>$image]);
        $pdo->commit();
        return $id;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $alerts[] = ['type'=>'danger', 'message'=>'The task could not be saved.'];
        return null;
    }
}

function devTaskAddMessage(PDO $pdo, int $taskId, string $message, array $file, array $user, array &$alerts): bool
{
    $message = trim($message);
    if ($message === '') $alerts[] = ['type'=>'danger', 'message'=>'Please enter a reply.'];
    if ($alerts) return false;
    $image = devTaskUpload($file, $alerts);
    if ($alerts) return false;
    $stmt = $pdo->prepare("INSERT INTO dev_task_messages (task_id,user_id,author_name,message,image_filename) SELECT id,:user,:author,:message,:image FROM dev_tasks WHERE id=:task AND status<>'archived'");
    $stmt->execute([':user'=>(int)$user['id'], ':author'=>devTaskAuthorName($user), ':message'=>$message, ':image'=>$image, ':task'=>$taskId]);
    if (!$stmt->rowCount()) { $alerts[]=['type'=>'danger','message'=>'Task not found.']; return false; }
    $pdo->prepare('UPDATE dev_tasks SET updated_at=NOW(),updated_by=:user WHERE id=:id')->execute([':user'=>(int)$user['id'], ':id'=>$taskId]);
    return true;
}

function devTaskSaveNotes(PDO $pdo, int $taskId, string $notes, array $user): bool
{
    $stmt = $pdo->prepare("UPDATE dev_tasks SET task_notes=:notes,updated_by=:user WHERE id=:id AND status<>'archived'");
    $stmt->execute([':notes'=>trim($notes), ':user'=>(int)$user['id'], ':id'=>$taskId]);
    return true;
}

function devTaskCanManageArchives(array $user): bool
{
    return in_array(strtolower((string)($user['role'] ?? '')), ['developer','superadmin','admin'], true);
}

function fetchArchivedDevTasks(PDO $pdo): array
{
    return $pdo->query("SELECT * FROM dev_tasks WHERE status='archived' ORDER BY updated_at DESC,id DESC")->fetchAll() ?: [];
}

/** Keep task metadata/conversation on archive; delete database children only on confirmed purge. */
function devTaskArchiveAction(PDO $pdo, int $id, string $action, array $user, string $confirmation, array &$alerts, ?string $webRoot = null): bool
{
    if (!devTaskCanManageArchives($user)) {
        $alerts[] = ['type'=>'danger','message'=>'You do not have permission to manage task archives.'];
        return false;
    }
    if (!in_array($action, ['archive','restore','purge'], true) || $id < 1) {
        $alerts[] = ['type'=>'danger','message'=>'Invalid task archive action.'];
        return false;
    }
    if ($action === 'purge' && $confirmation !== 'DELETE') {
        $alerts[] = ['type'=>'danger','message'=>'Type DELETE in capital letters to confirm. Nothing was changed.'];
        return false;
    }
    $staged = []; $stagingDirectory = null; $committed = false;
    try {
        $pdo->beginTransaction();
        $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $stmt = $pdo->prepare('SELECT * FROM dev_tasks WHERE id=?'.$lock);
        $stmt->execute([$id]);
        $task = $stmt->fetch();
        if (!$task || (($task['status'] === 'archived') !== ($action !== 'archive'))) {
            throw new RuntimeException('The task is missing or its archive state has changed. Refresh the list.');
        }
        if ($action === 'purge') {
            $stmt = $pdo->prepare('SELECT image_filename FROM dev_task_messages WHERE task_id=?'.$lock);
            $stmt->execute([$id]);
            $filenames = array_unique(array_filter($stmt->fetchAll(PDO::FETCH_COLUMN), static fn($name): bool => is_string($name) && $name !== ''));
            $paths = [];
            $base = ($webRoot ?? __DIR__).'/filestore/images/dev-tasks';
            foreach ($filenames as $filename) {
                if ($filename !== basename($filename) || in_array($filename, ['.','..'], true) || str_contains($filename, '\\')) throw new RuntimeException('Invalid attachment path. No task was deleted.');
                $shared = $pdo->prepare('SELECT id FROM dev_task_messages WHERE image_filename=? AND task_id<>? LIMIT 1'.$lock);
                $shared->execute([$filename, $id]);
                if ($shared->fetchColumn() !== false) throw new RuntimeException('An attachment is also linked to another task. Resolve that link before deleting.');
                foreach (['original','lg','sm'] as $size) {
                    $path = $base.'/'.$size.'/'.$filename;
                    if (!file_exists($path) && !is_link($path)) continue;
                    $realBase = realpath($base);
                    if (!$realBase || is_link($path) || realpath($path) !== $realBase.'/'.$size.'/'.$filename || !is_file($path) || !is_writable(dirname($path))) throw new RuntimeException('A task attachment cannot be safely removed. No task was deleted.');
                    $paths[] = $path;
                }
            }
            if ($paths) {
                $stagingDirectory = sys_get_temp_dir().'/ildra-task-purge-'.bin2hex(random_bytes(16));
                if (!mkdir($stagingDirectory, 0700)) throw new RuntimeException('Cannot prepare attachment deletion.');
                // Keep a private recovery map until database commit and file removal complete.
                if (file_put_contents($stagingDirectory.'/paths.json', json_encode($paths, JSON_THROW_ON_ERROR)) === false) throw new RuntimeException('Cannot record attachment deletion.');
                foreach ($paths as $index=>$path) {
                    $temporary = $stagingDirectory.'/'.$index;
                    if (!rename($path, $temporary)) throw new RuntimeException('Cannot stage attachment deletion.');
                    $staged[$path] = $temporary;
                }
            }
            $pdo->prepare('DELETE FROM dev_task_messages WHERE task_id=?')->execute([$id]);
            $pdo->prepare("DELETE FROM dev_tasks WHERE id=? AND status='archived'")->execute([$id]);
        } elseif ($action === 'archive') {
            $pdo->prepare("UPDATE dev_tasks SET archived_from_status=status,status='archived',updated_by=? WHERE id=?")->execute([(int)$user['id'], $id]);
        } else {
            $status = in_array($task['archived_from_status'], ['open','completed','future','closed','on_hold'], true) ? $task['archived_from_status'] : 'open';
            $pdo->prepare('UPDATE dev_tasks SET status=?,archived_from_status=NULL,updated_by=? WHERE id=?')->execute([$status, (int)$user['id'], $id]);
        }
        $pdo->commit();
        $committed = true;
        foreach ($staged as $temporary) if (!unlink($temporary)) throw new RuntimeException('Temporary attachment cleanup failed.');
        if ($stagingDirectory) { unlink($stagingDirectory.'/paths.json'); rmdir($stagingDirectory); }
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($committed) {
            $alerts[] = ['type'=>'warning','message'=>'Task deleted, but private attachment cleanup needs attention: '.$stagingDirectory];
            return true;
        }
        $restored = true;
        foreach (array_reverse($staged, true) as $path=>$temporary) if (!rename($temporary, $path)) $restored = false;
        if ($stagingDirectory && $restored) { if (is_file($stagingDirectory.'/paths.json')) unlink($stagingDirectory.'/paths.json'); rmdir($stagingDirectory); }
        if (!$restored) $alerts[] = ['type'=>'danger','message'=>'Attachment recovery needs attention: '.$stagingDirectory];
        $alerts[] = ['type'=>'danger','message'=>$e instanceof PDOException ? 'The task archive action could not be saved. Nothing was changed.' : $e->getMessage()];
        return false;
    }
}
