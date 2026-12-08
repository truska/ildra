<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
// Inherit the full suite's temporary-table isolation and fake email transport.
ob_start();require __DIR__.'/onboarding_reminders.php';ob_end_clean();
require_once dirname(__DIR__,2).'/admin_actions.php';
$pdo->exec("UPDATE migration_campaigns SET body_html='<p>Hello {{first_name}}</p><p>{{leave_ildra}}</p><p>{{setup_button}}</p>',revision=revision+1 WHERE id=1");
$revision=(int)migrationCampaign($pdo)['revision'];
$tokens=[];
foreach([13001,13002] as $id){
 $_SESSION['user']=['id'=>2,'role'=>'developer'];authBindCredentialSession(2,$actorHash);
 $address='leave'.$id.'@example.invalid';
 $pdo->prepare('INSERT INTO users(id,email,password_hash,role_id,first_name,last_name) VALUES(?,?,?,?,?,?)')->execute([$id,$address,$hash,$role,'Leave','Fixture']);
 $pdo->prepare('INSERT INTO people(id,owner_user_id,email,first_name,last_name) VALUES(?,?,?,?,?)')->execute([$id,$id,$address,'Leave','Fixture']);
 migrationSendRecipient($pdo,$revision,$id,$transport);
 $payload=end($sent);preg_match('/invite=([a-f0-9]{64})/',$payload['html'],$match);$tokens[$id]=$match[1]??'';
 reminderCheck(str_contains($payload['html'],'If you do not want to stay on the ILDRA system <a href=')&&str_contains($payload['html'],'decline=1">click here</a>.'),'Whole-sentence opt-out tag did not expand');
 reminderCheck(str_contains($payload['text'],'decline=1')&&!str_contains($payload['text'],'{{leave_ildra}}'),'Plain-text opt-out missing');
}
reminderCheck($tokens[13001]!==$tokens[13002],'Recipients share an opt-out token');
unset($_SESSION['user'],$_SESSION['auth_credential']);
$token=$tokens[13001];$before=migrationLatestInvitation($pdo,13001);
reminderCheck((bool)migrationInspectInvitation($pdo,$token,false,true),'Fresh opt-out link unavailable');
reminderCheck(migrationLatestInvitation($pdo,13001)===$before,'Inspecting opt-out changed invitation');
$copyRevision=(int)migrationPageCopy($pdo)['revision'];
migrationReject(fn()=>migrationDecline($pdo,13001,$token,false,$copyRevision),'Unchecked confirmation archived account');
reminderCheck(!(int)$pdo->query('SELECT is_archived FROM users WHERE id=13001')->fetchColumn(),'Rejected confirmation changed account');
// An invitation already opened for setup can still opt out while unfinished.
$pdo->exec("UPDATE migration_invitations SET used_at=NOW() WHERE user_id=13001");
$pdo->exec("UPDATE migration_enrolments SET started_at=NOW() WHERE user_id=13001");
reminderCheck(migrationInspectInvitation($pdo,$token)===null && (bool)migrationInspectInvitation($pdo,$token,false,true),'Used invitation was not restricted to unfinished opt-out');
$invitation=migrationInspectInvitation($pdo,$token,false,true);$showDeclineConfirmation=true;$closureComplete=false;$closureProtected=false;$pageCopy=migrationPageCopy($pdo);$currentUser=null;$invitationSetup=false;$step=null;$general='';$siteSettings=[];$basePath='';
ob_start();require dirname(__DIR__,2).'/views/migration_setup.php';$confirmation=ob_get_clean();
reminderCheck(str_contains($confirmation,'Confirm and delete my record')&&!str_contains($confirmation,'name="closure_confirmed"')&&!str_contains($confirmation,'name="new_password"'),'Opt-out confirmation needs password or lacks explicit confirmation');
migrationDecline($pdo,13001,$token,true,$copyRevision);
foreach(['users','people'] as $table)reminderCheck((int)$pdo->query("SELECT is_archived FROM $table WHERE id=13001")->fetchColumn()===1,'Opt-out failed to archive '.$table);
reminderCheck(migrationState($pdo,13001)['current_step']==='declined' && migrationInspectInvitation($pdo,$token,false,true)===null,'Opt-out left setup active');
reminderCheck((int)$pdo->query("SELECT COUNT(*) FROM record_notes WHERE action='migration_declined' AND note LIKE 'Rejected at onboarding:%'")->fetchColumn()>=2,'Opt-out audit notes missing');
$_SESSION['user']=['id'=>2,'role'=>'developer'];authBindCredentialSession(2,$actorHash);
migrationReject(fn()=>migrationSendRecipient($pdo,$revision,13001,$transport,true),'Declined account received reminder');
reminderCheck(deleteOrArchiveUser($pdo,13002,['id'=>2,'role'=>'developer'])==='archived','Manual archive did not archive');
reminderCheck(migrationState($pdo,13002)['current_step']==='declined' && migrationInspectInvitation($pdo,$tokens[13002],false,true)===null,'Manual archive left onboarding active');
migrationReject(fn()=>migrationSendRecipient($pdo,$revision,13002,$transport,true),'Manually archived account received reminder');
echo "PASS: personalised opt-out sentence and unique link, read-only inspection, explicit confirmation, unfinished used links, account/Person archive and notes, reminder exclusion and manual-archive revocation. Temporary tables only; no emails sent.\n";
