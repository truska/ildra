<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
ob_start();require __DIR__.'/account_migration.php';ob_end_clean();
function recoveryCheck(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function recoveryReject(callable $f,string $why):void{try{$f();}catch(Throwable $e){return;}throw new RuntimeException($why);}
ensureOnboardingRecoveryColumns($pdo);
$role=(int)$pdo->query("SELECT id FROM roles WHERE name='user'")->fetchColumn();$hash=password_hash('recovery test password',PASSWORD_DEFAULT);
foreach(range(41001,41012) as $uid){$email='recovery'.$uid.'@example.invalid';$pdo->prepare('INSERT INTO users(id,email,password_hash,role_id,first_name,last_name) VALUES(?,?,?,?,?,?)')->execute([$uid,$email,$hash,$role,'Recovery',(string)$uid]);$pdo->prepare('INSERT INTO people(id,owner_user_id,email,first_name,last_name) VALUES(?,?,?,?,?)')->execute([$uid,$uid,$email,'Recovery',(string)$uid]);$pdo->prepare('INSERT INTO migration_enrolments(user_id,person_id) VALUES(?,?)')->execute([$uid,$uid]);}
foreach(['users','people','migration_enrolments','migration_invitations','migration_mail_items','auth_password_resets'] as $table)recoveryCheck(str_contains($pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1],'CREATE TEMPORARY TABLE'),'Non-isolated fixture: '.$table);
$uid=41001;$token=createPasswordResetToken($pdo,$uid);$invitationToken=bin2hex(random_bytes(32));
$pdo->prepare("INSERT INTO migration_invitations(user_id,token_hash,email,credential_stamp,expires_at,campaign_revision,delivery_status,sent_at) VALUES(?,?,?,?,?,1,'sent',NOW())")->execute([$uid,hash('sha256',$invitationToken),'recovery41001@example.invalid',hash('sha256',$hash),auth_future_string(86400)]);
$pdo->prepare("INSERT INTO migration_mail_items(run_id,user_id,email,operation,recipient_snapshot) VALUES(999,?,?,'New invitation',?)")->execute([$uid,'recovery41001@example.invalid',str_repeat('a',64)]);
$_POST=['token'=>$token,'password'=>'new recovered test password','confirm_password'=>'new recovered test password'];$alerts=[];$success=null;$result=handlePasswordReset($pdo,$alerts,$success);
$state=migrationState($pdo,$uid);
recoveryCheck($result && !$alerts && $state['completed_at'] && $state['password_recovered_at'] && $state['completion_method']==='password_recovery_login','Verified recovery login did not complete onboarding');
recoveryCheck(!$state['user_confirmed_at']&&!$state['person_confirmed_at'],'Recovery invented detail confirmation');
recoveryCheck(!migrationPending($state)&&!authOnboardingNeedsPassword($pdo,'recovery41001@example.invalid'),'Recovered user still treated as pending');
recoveryCheck((bool)migrationLatestInvitation($pdo,$uid)['revoked_at'],'Old onboarding link remained active');
recoveryCheck($pdo->query("SELECT status FROM migration_mail_items WHERE user_id=41001")->fetchColumn()==='skipped','Pending reminder not cancelled');
$before=$state['completed_at'];$_POST=['email'=>'recovery41001@example.invalid','password'=>'new recovered test password'];$alerts=[];handleLogin($pdo,[],$alerts,$success);recoveryCheck(migrationState($pdo,$uid)['completed_at']===$before,'Subsequent login rewrote completion');
// Ordinary login/request-only/failed reset cannot count as completed recovery.
$_POST=['email'=>'recovery41002@example.invalid','password'=>'recovery test password'];$alerts=[];recoveryCheck((bool)handleLogin($pdo,[],$alerts,$success),'Normal fixture login failed');recoveryCheck(!migrationState($pdo,41002)['completed_at'],'Ordinary login completed unproven recovery');
$token=createPasswordResetToken($pdo,41003);recoveryCheck(!migrationState($pdo,41003)['completed_at'],'Issuing reset request completed onboarding');
$_POST=['token'=>$token,'password'=>'short','confirm_password'=>'short'];$alerts=[];recoveryCheck(handlePasswordReset($pdo,$alerts,$success)===null&&!migrationState($pdo,41003)['password_recovered_at'],'Invalid password recorded recovery');
$_POST=['token'=>'invalid:invalid','password'=>'valid fixture password','confirm_password'=>'valid fixture password'];$alerts=[];recoveryCheck(handlePasswordReset($pdo,$alerts,$success)===null&&!migrationState($pdo,41003)['completed_at'],'Invalid token completed onboarding');
// A recovery committed before an interrupted sign-in completes at the next verified login.
$pdo->exec("UPDATE migration_enrolments SET password_recovered_at='2026-01-01 10:00:00',password_set_at='2026-01-01 10:00:00',password_setup_required=0,current_step='user',started_at='2026-01-01 10:00:00' WHERE user_id=41004");
$_POST=['email'=>'recovery41004@example.invalid','password'=>'recovery test password'];$alerts=[];handleLogin($pdo,[],$alerts,$success);recoveryCheck((bool)migrationState($pdo,41004)['completed_at'],'Later verified login did not finish recovered account');
// Retrospective proof distinguishes the old recovery signature from invitation setup and old logins.
$pdo->exec("UPDATE migration_enrolments SET current_step='user',password_setup_required=0,started_at='2026-01-01 09:00:00',password_set_at='2026-01-01 10:00:00' WHERE user_id BETWEEN 41005 AND 41010");
$pdo->exec("UPDATE users SET last_login_at='2026-01-01 11:00:00' WHERE id BETWEEN 41005 AND 41010");
$pdo->exec("UPDATE users SET last_login_at='2025-12-31 11:00:00' WHERE id=41006; UPDATE users SET is_archived=1 WHERE id=41007; UPDATE migration_enrolments SET current_step='declined' WHERE user_id=41008; UPDATE migration_enrolments SET current_step='restart' WHERE user_id=41009");
$pdo->prepare("INSERT INTO migration_invitations(user_id,token_hash,email,credential_stamp,expires_at,campaign_revision,used_at) VALUES(41010,?,?,?,?,1,'2026-01-01 09:00:00')")->execute([hash('sha256','legacy-used-link'),'recovery41010@example.invalid',hash('sha256',$hash),auth_future_string(86400)]);
$candidates=array_column(onboardingRecoveryCandidates($pdo),null,'user_id');
recoveryCheck($candidates[41005]['eligible'],'Clear retrospective recovery not eligible');foreach([41002,41003,41006,41007,41008,41009,41010] as $id)recoveryCheck(!$candidates[$id]['eligible'],'Unsafe retrospective candidate: '.$id);
// Simulate live's old schema: preview remains read-only and apply adds nullable columns.
$pdo->exec('ALTER TABLE migration_enrolments DROP COLUMN password_recovered_at, DROP COLUMN completion_method');
// Run the actual CLI preview/apply logic against these same temporary tables and /tmp backups.
$cli=file_get_contents(dirname(__DIR__).'/reconcile_recovered_onboarding.php');$cli=substr($cli,strpos($cli,'$root=realpath'));
$cli=str_replace('$root=realpath(dirname(__DIR__));','$root=$testRoot;',$cli);$cli=str_replace('exit;','return;',$cli);
$testRoot='/tmp/ildra-recovery-reconcile-'.bin2hex(random_bytes(5)).'/web';mkdir($testRoot,0700,true);
$run=static function(array $testOptions)use($pdo,$cli,$testRoot):string{$opt=$testOptions;ob_start();try{eval($cli);return ob_get_contents();}finally{ob_end_clean();}};
$preview=$run(['ids'=>'41005,41006,41010']);preg_match('/Preview hash: ([a-f0-9]{64})/',$preview,$match);recoveryCheck(isset($match[1])&&!migrationState($pdo,41005)['completed_at'],'CLI preview changed records');
$options=['apply'=>false,'ids'=>'41005,41006,41010','expect-root'=>$testRoot,'expect-db'=>$pdo->query('SELECT DATABASE()')->fetchColumn(),'preview-hash'=>$match[1],'confirm'=>'COMPLETE RECOVERED ONBOARDING'];
recoveryReject(fn()=>$run(array_replace($options,['preview-hash'=>'wrong'])),'Wrong preview hash applied data');
$applied=$run($options);recoveryCheck(migrationState($pdo,41005)['completion_method']==='legacy_recovery_login'&&!migrationState($pdo,41006)['completed_at']&&!migrationState($pdo,41010)['completed_at'],'Retrospective apply touched unsupported accounts');
$files=glob(dirname($testRoot).'/private/onboarding-reconciliation-backups/*.json');recoveryCheck(count($files)===1 && (fileperms($files[0])&0777)===0600,'Private before-image missing/unprotected');$backup=json_decode(file_get_contents($files[0]),true,512,JSON_THROW_ON_ERROR);recoveryCheck(count($backup['accounts'])===1&&!$backup['accounts'][0]['completed_at']&&count($backup['enrolments'])===1&&(int)$backup['enrolments'][0]['user_id']===41005,'Backup not a before-image');
$again=$run(['ids'=>'41005']);recoveryCheck(str_contains($again,'Eligible: 0'),'Reconciliation not idempotent');
foreach($files as $file)unlink($file);rmdir(dirname($files[0]));rmdir(dirname($testRoot).'/private');rmdir($testRoot);rmdir(dirname($testRoot));
echo "PASS: verified recovery login, no ordinary/request-only/failed-reset completion, later sign-in, truthful stage flags, revoked old links, stopped pending reminders, retrospective evidence/ambiguity, pinned CLI preview/apply/hash and private before-image. Temporary tables; no emails sent.\n";
