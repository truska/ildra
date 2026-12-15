<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__,2).'/app_config.php';
require dirname(__DIR__,2).'/db.php';
require dirname(__DIR__,2).'/auth.php';
require dirname(__DIR__,2).'/account_email_changes.php';
function checkEmail(bool $ok, string $why): void { if (!$ok) throw new RuntimeException($why); }
function rejectEmail(callable $call): void { try { $call(); } catch (RuntimeException $e) { return; } throw new RuntimeException('Expected rejection'); }
$alerts=[];$pdo=createPdo(loadAppConfig(),$alerts);
if (!$pdo) throw new RuntimeException('Database unavailable');
// Only these two tables are used; both are empty connection-local temporary tables.
foreach (['users','people'] as $table) {
    $pdo->exec("CREATE TEMPORARY TABLE email_change_seed LIKE `$table`");
    $pdo->exec("CREATE TEMPORARY TABLE `$table` LIKE email_change_seed");
    $pdo->exec("DROP TEMPORARY TABLE email_change_seed");
    checkEmail(str_contains($pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1], 'CREATE TEMPORARY TABLE'), 'Isolation failed');
}
$hash=password_hash('test-password', PASSWORD_DEFAULT);
$pdo->prepare("INSERT INTO users(id,email,password_hash,first_name,last_name) VALUES(99001,'old@example.invalid',?,'Account','Holder')")->execute([$hash]);
$pdo->exec("INSERT INTO people(id,owner_user_id,email,first_name,last_name,is_archived) VALUES
(99001,99001,' OLD@example.invalid ','One','Person',0),
(99002,99001,'old@example.invalid','Two','Person',0),
(99003,99002,'old@example.invalid','Other','Owner',0),
(99004,99001,'old@example.invalid','Archived','Person',1)");
$pending=accountEmailChangePrompt($pdo,99001,'old@example.invalid','new@example.invalid','people');
checkEmail(count($pending['rows'])===2,'Owner/archive matching failed');
checkEmail($pdo->query('SELECT email FROM users WHERE id=99001')->fetchColumn()==='old@example.invalid','Preview saved primary');
checkEmail(trim($pdo->query('SELECT email FROM people WHERE id=99001')->fetchColumn())==='OLD@example.invalid','Preview saved match');
$data=['email_change_token'=>$pending['token'],'email_change_ids'=>[99001],'email_change_choice'=>'selected'];
rejectEmail(fn()=>accountEmailChangeApply($pdo,99002,$pending,$data));
rejectEmail(fn()=>accountEmailChangeApply($pdo,99001,$pending,array_replace($data,['email_change_ids'=>[99003]])));
rejectEmail(fn()=>accountEmailChangeApply($pdo,99001,array_replace($pending,['expires'=>0]),$data));
rejectEmail(fn()=>accountEmailChangeApply($pdo,99001,$pending,array_replace($data,['email_change_token'=>'bad'])));
// Original and selected changes share one transaction and roll back together.
$pdo->beginTransaction();$errors=[];
$updated=updateOwnUserDetails($pdo,99001,['first_name'=>'Account','last_name'=>'Holder','email'=>'new@example.invalid','current_password'=>'test-password'],$errors,true);
checkEmail((bool)$updated,'Primary save failed');
checkEmail(accountEmailChangeApply($pdo,99001,$pending,$data)===1,'Selected update failed');
$pdo->rollBack();
checkEmail($pdo->query('SELECT email FROM users WHERE id=99001')->fetchColumn()==='old@example.invalid','Primary rollback failed');
checkEmail(trim($pdo->query('SELECT email FROM people WHERE id=99001')->fetchColumn())==='OLD@example.invalid','Additional rollback failed');
// A changed candidate prevents a partial Update all.
$pdo->exec("UPDATE people SET email='changed@example.invalid' WHERE id=99002");
rejectEmail(fn()=>accountEmailChangeApply($pdo,99001,$pending,['email_change_token'=>$pending['token'],'email_change_choice'=>'all']));
checkEmail(trim($pdo->query('SELECT email FROM people WHERE id=99001')->fetchColumn())==='OLD@example.invalid','Partial all update committed');
$pdo->exec("UPDATE people SET email='old@example.invalid' WHERE id=99002");
checkEmail(accountEmailChangeApply($pdo,99001,$pending,['email_change_token'=>$pending['token'],'email_change_choice'=>'all'])===2,'Update all failed');
checkEmail($pdo->query('SELECT email FROM people WHERE id=99003')->fetchColumn()==='old@example.invalid','Other owner changed');
$reverse=accountEmailChangePrompt($pdo,99001,'old@example.invalid','new@example.invalid','login');
$reverseData=['email_change_token'=>$reverse['token'],'email_change_choice'=>'all','current_password'=>'wrong'];
rejectEmail(fn()=>accountEmailChangeApply($pdo,99001,$reverse,$reverseData));
$pdo->prepare("INSERT INTO users(id,email,password_hash,first_name,last_name) VALUES(99002,'new@example.invalid',?,'Other','Login')")->execute([$hash]);
$reverseData['current_password']='test-password';
rejectEmail(fn()=>accountEmailChangeApply($pdo,99001,$reverse,$reverseData));
$pdo->exec('DELETE FROM users WHERE id=99002');
checkEmail(accountEmailChangeApply($pdo,99001,$reverse,$reverseData)===1,'Reverse failed');
$pdo->exec('UPDATE users SET is_protected=1 WHERE id=99001');
checkEmail(!accountEmailChangePrompt($pdo,99001,'new@example.invalid','other@example.invalid','login')['rows'],'Protected login offered');
// Render the actual modal for isolated browser checks.
if (!function_exists('h')) { function h(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); } }
if (!function_exists('csrf_input')) { function csrf_input(): string { return '<input type="hidden" name="csrf" value="fixture">'; } }
$userId=99001;$_SESSION['account_email_change']=$pending;
ob_start();require dirname(__DIR__,2).'/views/account_email_change.php';$modal=ob_get_clean();
checkEmail(str_contains($modal, 'Cancel — save nothing') && substr_count($modal, 'name="email_change_ids[]"')===2, 'Modal options missing');
if (isset($argv[1]) && str_starts_with($argv[1], '/tmp/')) file_put_contents($argv[1], $modal);
echo "Account email changes: preview, ownership, selection, all, expiry, rollback, stale records, password, duplicate and protected login checks passed.\n";
