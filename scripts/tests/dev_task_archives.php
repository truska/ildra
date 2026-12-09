<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__, 2).'/dev_tasks.php';
function taskArchiveCheck(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec('CREATE TABLE dev_tasks(id INTEGER PRIMARY KEY,title TEXT,status TEXT,archived_from_status TEXT,priority INTEGER,task_notes TEXT,next_action_by INTEGER,next_action_group TEXT,closed_by INTEGER,closed_at TEXT,updated_by INTEGER,updated_at TEXT)');
$pdo->exec('CREATE TABLE dev_task_messages(id INTEGER PRIMARY KEY,task_id INTEGER,user_id INTEGER,author_name TEXT,message TEXT,image_filename TEXT)');
$pdo->exec("INSERT INTO dev_tasks VALUES(1,'Fixture','closed',NULL,6,'Keep notes',2,'test_group',3,'2026-12-08 10:00:00',3,'2026-12-08 10:00:00'),(2,'Other','open',NULL,3,'',NULL,NULL,NULL,NULL,3,'2026-12-08 10:00:00')");
$pdo->exec("INSERT INTO dev_task_messages VALUES(1,1,3,'Fixture','Keep conversation','retained.jpg'),(2,2,3,'Other','Keep other conversation',NULL)");
$user=['id'=>7,'role'=>'developer'];
$fixtureRoot=sys_get_temp_dir().'/ildra-task-files-'.bin2hex(random_bytes(8));
foreach (['original','lg','sm'] as $size) {
    mkdir($fixtureRoot.'/filestore/images/dev-tasks/'.$size,0700,true);
    file_put_contents($fixtureRoot.'/filestore/images/dev-tasks/'.$size.'/retained.jpg','fixture');
    file_put_contents($fixtureRoot.'/filestore/images/dev-tasks/'.$size.'/other.jpg','other fixture');
}
function taskFilesExist(): bool {
    global $fixtureRoot;
    foreach (['original','lg','sm'] as $size) if (!is_file($fixtureRoot.'/filestore/images/dev-tasks/'.$size.'/retained.jpg')) return false;
    return true;
}
function taskAction(PDO $pdo, string $action, string $confirmation='DELETE', ?array $user=null): bool {
    global $fixtureRoot;
    $alerts=[];
    return devTaskArchiveAction($pdo,1,$action,$user ?? ['id'=>7,'role'=>'developer'],$confirmation,$alerts,$fixtureRoot);
}
$before=$pdo->query('SELECT * FROM dev_tasks WHERE id=1')->fetch();
taskArchiveCheck(!taskAction($pdo,'purge'), 'Cannot purge an active task');
taskArchiveCheck(!taskAction($pdo,'purge','delete'), 'Exact purge confirmation required');
foreach (['manager','organiser','user',''] as $role) taskArchiveCheck(!taskAction($pdo,'archive','DELETE',['id'=>7,'role'=>$role]), 'Unauthorized role rejected: '.$role);
taskArchiveCheck(taskAction($pdo,'archive',''), 'Archive succeeds without typed text');
$archived=$pdo->query('SELECT * FROM dev_tasks WHERE id=1')->fetch();
taskArchiveCheck($archived['status']==='archived' && $archived['archived_from_status']==='closed','Previous status retained');
foreach (['priority','task_notes','next_action_by','next_action_group','closed_by','closed_at'] as $key) taskArchiveCheck($before[$key]===$archived[$key], 'Retained '.$key);
taskArchiveCheck(count(fetchArchivedDevTasks($pdo))===1, 'Archive list includes only archived tasks');
taskArchiveCheck((int)$pdo->query('SELECT COUNT(*) FROM dev_task_messages WHERE task_id=1')->fetchColumn()===1, 'Conversation kept');
taskArchiveCheck(taskFilesExist(), 'Archive retains all image sizes');
$pdo->exec("UPDATE dev_task_messages SET image_filename='../unsafe.jpg' WHERE id=1");
taskArchiveCheck(!taskAction($pdo,'purge'), 'Traversal filename blocks purge');
$pdo->exec("UPDATE dev_task_messages SET image_filename='retained.jpg' WHERE id=1 OR id=2");
taskArchiveCheck(!taskAction($pdo,'purge'), 'Shared attachment blocks purge');
$pdo->exec("UPDATE dev_task_messages SET image_filename='other.jpg' WHERE id=2");
taskArchiveCheck(!taskAction($pdo,'archive'), 'Repeated archive rejected');
taskArchiveCheck(!taskAction($pdo,'purge',''), 'Missing purge confirmation rejected');
$alerts=[];taskArchiveCheck(!devTaskAddMessage($pdo,1,'Stale reply',[], $user,$alerts), 'Archived tasks reject replies');
devTaskSaveNotes($pdo,1,'Stale notes',$user);
taskArchiveCheck($pdo->query('SELECT task_notes FROM dev_tasks WHERE id=1')->fetchColumn()==='Keep notes', 'Archived notes cannot be changed');
taskArchiveCheck(taskAction($pdo,'restore',''), 'Restore succeeds');
taskArchiveCheck($pdo->query('SELECT status FROM dev_tasks WHERE id=1')->fetchColumn()==='closed', 'Restore previous status');
taskArchiveCheck(!taskAction($pdo,'restore',''), 'Repeated restore rejected');
taskArchiveCheck(taskAction($pdo,'archive'), 'Archive again');
// Force a child-delete failure: transaction must retain both task and conversation.
$pdo->exec("CREATE TRIGGER fail_task_delete BEFORE DELETE ON dev_tasks BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
taskArchiveCheck(!taskAction($pdo,'purge'), 'Purge failure reported');
taskArchiveCheck(count(fetchArchivedDevTasks($pdo))===1 && (int)$pdo->query('SELECT COUNT(*) FROM dev_task_messages WHERE task_id=1')->fetchColumn()===1, 'Atomic rollback retains task and messages');
taskArchiveCheck(taskFilesExist(), 'Failed purge restores staged screenshot files');
$pdo->exec('DROP TRIGGER fail_task_delete');
taskArchiveCheck(taskAction($pdo,'purge'), 'Confirmed purge succeeds');
foreach (['original','lg','sm'] as $size) {
    $dir=$fixtureRoot.'/filestore/images/dev-tasks/'.$size;
    taskArchiveCheck(!file_exists($dir.'/retained.jpg'), 'Purge removes '.$size.' screenshot');
    taskArchiveCheck(is_file($dir.'/other.jpg'), 'Other task screenshot retained');
    unlink($dir.'/other.jpg');rmdir($dir);
}
rmdir($fixtureRoot.'/filestore/images/dev-tasks');rmdir($fixtureRoot.'/filestore/images');rmdir($fixtureRoot.'/filestore');rmdir($fixtureRoot);
taskArchiveCheck(!$pdo->query('SELECT id FROM dev_tasks WHERE id=1')->fetchColumn() && !$pdo->query('SELECT id FROM dev_task_messages WHERE task_id=1')->fetchColumn(), 'Task and children deleted');
taskArchiveCheck((int)$pdo->query('SELECT COUNT(*) FROM dev_tasks')->fetchColumn()===1 && (int)$pdo->query('SELECT COUNT(*) FROM dev_task_messages')->fetchColumn()===1, 'Other tasks unaffected');
taskArchiveCheck(!taskAction($pdo,'purge'), 'Missing/already deleted task rejected');
// Execute the actual controller filter logic for every view, including All.
$source=file_get_contents(dirname(__DIR__,2).'/admin/dev_tasks.php');
$start=strpos($source,'$requestedStatus =');$end=strpos($source,'$stmt =',$start);
foreach (['default','open','completed','on_hold','future','closed','all','archived'] as $view) {
    $_GET=['status'=>$view]; eval(substr($source,$start,$end-$start));
    $pdo->exec("INSERT INTO dev_tasks(id,title,status) VALUES(3,'Archived fixture','archived')");
    $stmt=$pdo->prepare('SELECT t.id FROM dev_tasks t '.$where);$stmt->execute($params);
    taskArchiveCheck(!in_array(3,array_map('intval',$stmt->fetchAll(PDO::FETCH_COLUMN)),true), 'Archived excluded from '.$view);
    $pdo->exec('DELETE FROM dev_tasks WHERE id=3');
}
$view=file_get_contents(dirname(__DIR__,2).'/admin/archive_dev_tasks.php');
taskArchiveCheck(str_contains($view,'data-confirm-require-text="DELETE"') && str_contains($view,'csrf_input()'), 'Archive controls use typed confirmation and CSRF');
echo "Dev task archive tests passed: roles, confirmation, retention, restore, list exclusion, stale edits, atomic purge and rollback. In-memory fixtures only.\n";

if (in_array('--mysql', $argv, true)) {
    require_once dirname(__DIR__,2).'/app_config.php';
    require_once dirname(__DIR__,2).'/db.php';
    $alerts=[];$mysql=createPdo(loadAppConfig(),$alerts);
    taskArchiveCheck($mysql instanceof PDO,'Development database unavailable');
    foreach (['users','dev_tasks','dev_task_messages'] as $name) {
        $mysql->exec("CREATE TEMPORARY TABLE task_seed LIKE `$name`");
        $mysql->exec("CREATE TEMPORARY TABLE `$name` LIKE task_seed");
        $mysql->exec('DROP TEMPORARY TABLE task_seed');
        taskArchiveCheck(str_contains($mysql->query("SHOW CREATE TABLE `$name`")->fetch(PDO::FETCH_NUM)[1],'CREATE TEMPORARY TABLE'),'Temporary schema required');
    }
    $mysql->exec("ALTER TABLE dev_tasks MODIFY COLUMN status ENUM('open','completed','future','closed','on_hold') NOT NULL DEFAULT 'open'");
    ensureDevTaskTables($mysql);ensureDevTaskTables($mysql);
    $mysql->exec("INSERT INTO dev_tasks(id,title,status,created_by,task_notes) VALUES(1,'Schema fixture','on_hold',7,'Keep notes')");
    $mysql->exec("INSERT INTO dev_task_messages(task_id,user_id,author_name,message) VALUES(1,7,'Fixture','Keep message')");
    foreach (['archive','restore','archive','purge'] as $action) {
        $alerts=[];taskArchiveCheck(devTaskArchiveAction($mysql,1,$action,$user,'DELETE',$alerts),'MySQL '.$action);
    }
    taskArchiveCheck((int)$mysql->query('SELECT COUNT(*) FROM dev_tasks')->fetchColumn()===0 && (int)$mysql->query('SELECT COUNT(*) FROM dev_task_messages')->fetchColumn()===0,'Temporary task purge complete');
    echo "MySQL additive schema, repeat setup, enum upgrade and transactional archive/restore/purge passed. Temporary tables only.\n";
}
