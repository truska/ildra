<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
// The existing suite shadows every installed table before any mutation.
ob_start();require __DIR__.'/account_migration.php';ob_end_clean();
function reminderCheck(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
$_SESSION['user']=['id'=>2,'role'=>'developer'];$actorHash=$pdo->query('SELECT password_hash FROM users WHERE id=2')->fetchColumn();authBindCredentialSession(2,$actorHash);
$role=(int)$pdo->query("SELECT id FROM roles WHERE name='user'")->fetchColumn();$hash=password_hash('fixture unknown password',PASSWORD_DEFAULT);$uid=9001;$email='reminder@example.invalid';
$pdo->prepare('INSERT INTO users(id,email,password_hash,role_id,first_name,last_name) VALUES(?,?,?,?,?,?)')->execute([$uid,$email,$hash,$role,'Reminder','Fixture']);$pdo->prepare('INSERT INTO people(id,owner_user_id,email,first_name,last_name) VALUES(?,?,?,?,?)')->execute([$uid,$uid,$email,'Reminder','Fixture']);
$sent=[];$transport=static function($user,$payload,$iid,$redirect)use($pdo,&$sent){$sent[]=$payload;$s=$pdo->prepare("INSERT INTO email_log(status,to_email,subject,body_html,body_text,meta_json,sent_at) VALUES('sent',?,?,?,?,?,NOW())");$s->execute([$user['email'],$payload['subject'],$payload['html'],$payload['text'],json_encode(['kind'=>'account_migration','migration_invitation_id'=>$iid])]);return true;};
$revision=(int)migrationCampaign($pdo)['revision'];migrationSendRecipient($pdo,$revision,$uid,$transport);$original=migrationLatestInvitation($pdo,$uid);migrationSendRecipient($pdo,$revision,$uid,$transport,true);
foreach(['subject','html','text'] as $key)reminderCheck($sent[0][$key]===$sent[1][$key],'Reminder email changed: '.$key);$after=migrationLatestInvitation($pdo,$uid);foreach(['id','token_hash','expires_at','credential_stamp'] as $key)reminderCheck($after[$key]===$original[$key],'Reminder changed invitation '.$key);
reminderCheck(loginMethodState($pdo,$email,[])['email_link']===false,'Unfinished invited account offers Email Sign In');
$magic=createMagicLoginToken($pdo,$uid);$magicAlerts=[];reminderCheck(consumeMagicLoginToken($pdo,$magic,$magicAlerts)===null && (int)$_SESSION['user']['id']===2,'Previously issued email login bypassed unfinished setup');
$renderLogin=static function()use($pdo,$email){$_POST=[];$_GET=[];rememberLoginEmail($email);$authView='choose';$basePath='';$siteSettings=[];$loginMethods=null;ob_start();include dirname(__DIR__,2).'/views/auth_forms.php';return ob_get_clean();};
$pendingLogin=$renderLogin();reminderCheck(str_contains($pendingLogin,'Reset password')&&!str_contains($pendingLogin,'Email Sign In'),'Pending login recovery control missing or email option still rendered');
$pdo->prepare('UPDATE migration_invitations SET sent_at=? WHERE id=?')->execute([date('Y-m-d H:i:s',time()-6*86400),$original['id']]);$selected=migrationPreviewRecipients($pdo,'unfinished',[],false,5);reminderCheck(in_array($uid,array_column($selected,'id'),true),'Aged unfinished invitation missing');
migrationCancelInvitation($pdo,['id'=>2,'role'=>'developer'],$uid);reminderCheck(migrationLatestInvitation($pdo,$uid)['delivery_status']==='cancelled','Cancel action failed');migrationReject(fn()=>migrationSendRecipient($pdo,$revision,$uid,$transport,true),'Cancelled invitation sent again');
// Exercise actual password recovery without sending an email, then names-only completion.
$reset=createPasswordResetToken($pdo,$uid);$_POST=['token'=>$reset,'password'=>'recovered fixture password','confirm_password'=>'recovered fixture password'];$alerts=[];$successMessage=null;$recovered=handlePasswordReset($pdo,$alerts,$successMessage);reminderCheck((bool)$recovered&&!$alerts,'Password recovery failed');$state=migrationState($pdo,$uid);reminderCheck($state['current_step']==='user'&&!$state['password_setup_required']&&!$state['user_confirmed_at'],'Recovery did not preserve name confirmation');
require_once dirname(__DIR__,2).'/views/migration_fields.php';
$siteSettings=[];$basePath='';$general='';$invitation=null;$token='';$currentUser=$_SESSION['user'];$step='user';$values=migrationRecipient($pdo,$uid);$errors=[];$closureComplete=false;$closureProtected=false;$invitationSetup=false;$pageCopy=migrationPageCopy($pdo);ob_start();require dirname(__DIR__,2).'/views/migration_setup.php';$recoveryPage=ob_get_clean();reminderCheck(str_contains($recoveryPage,'Confirm your login details')&&!str_contains($recoveryPage,'name="new_password"'),'Recovery asks for another password');
$errors=migrationSaveAccount($pdo,$uid,['first_name'=>'Recovered','last_name'=>'Fixture','email'=>$email]);reminderCheck(!$errors&&!empty(migrationState($pdo,$uid)['completed_at']),'Recovered account did not complete setup');reminderCheck(loginMethodState($pdo,$email,[])['email_link']===true,'Completed account lost normal sign-in methods');$normalLogin=$renderLogin();reminderCheck(str_contains($normalLogin,'Email Sign In'),'Normal login email option missing');
$state=null;$step=null;$token=str_repeat('f',64);$currentUser=null;ob_start();require dirname(__DIR__,2).'/views/migration_setup.php';$expiredPage=ob_get_clean();reminderCheck(str_contains($expiredPage,'This setup link is no longer available')&&str_contains($expiredPage,'Go to Login')&&str_contains($expiredPage,'Reset password'),'Expired/used link has no recovery path');
// Simulate a larger sent population; no real email delivery is used.
$_SESSION['user']=['id'=>2,'role'=>'developer'];authBindCredentialSession(2,$actorHash);
for($id=9101;$id<=9201;$id++){
 $address='batch'.$id.'@example.invalid';$pdo->prepare('INSERT INTO users(id,email,password_hash,role_id,first_name,last_name) VALUES(?,?,?,?,?,?)')->execute([$id,$address,$hash,$role,'Batch','Fixture']);$pdo->prepare('INSERT INTO people(id,owner_user_id,email,first_name,last_name) VALUES(?,?,?,?,?)')->execute([$id,$id,$address,'Batch','Fixture']);$pdo->prepare('INSERT INTO migration_enrolments(user_id,person_id) VALUES(?,?)')->execute([$id,$id]);$plain=hash('sha256','synthetic-batch-'.$id);$lastSent=date('Y-m-d H:i:s',time()-7*86400+$id);
 $pdo->prepare("INSERT INTO migration_invitations(user_id,token_hash,email,credential_stamp,expires_at,campaign_revision,delivery_status,sent_at) VALUES(?,?,?,?,?,1,'sent',?)")->execute([$id,hash('sha256',$plain),$address,hash('sha256',$hash),auth_future_string(90*86400),$lastSent]);$iid=(int)$pdo->lastInsertId();$pdo->prepare("INSERT INTO email_log(status,to_email,subject,body_html,body_text,meta_json,sent_at) VALUES('sent',?,'Fixture','',?,?,?)")->execute([$address,'https://example.invalid/migrate.php?invite='.$plain,json_encode(['kind'=>'account_migration','migration_invitation_id'=>$iid]),$lastSent]);
}
$batch=migrationPreviewRecipients($pdo,'unfinished',[],false,5);reminderCheck(count($batch)===25,'Reminder batch limit not applied');for($i=1;$i<count($batch);$i++)reminderCheck($batch[$i-1]['last_sent']<=$batch[$i]['last_sent'],'Reminder batch not oldest-first');reminderCheck(!in_array($uid,array_column($batch,'id'),true),'Completed account received reminder');
for($id=12101;$id<=12201;$id++){
 $address='newbatch'.$id.'@example.invalid';$pdo->prepare('INSERT INTO users(id,email,password_hash,role_id,first_name,last_name) VALUES(?,?,?,?,?,?)')->execute([$id,$address,$hash,$role,'New batch','Fixture']);$pdo->prepare('INSERT INTO people(id,owner_user_id,email,first_name,last_name) VALUES(?,?,?,?,?)')->execute([$id,$id,$address,'New batch','Fixture']);
}
$initialBatch=migrationPreviewRecipients($pdo,'not_sent',[],false);reminderCheck(count($initialBatch)===25,'Initial automatic batch did not use site batch size');foreach($initialBatch as $row)reminderCheck($row['sent']===0,'Initial batch includes previously invited account');
migrationReject(fn()=>migrationPreviewRecipients($pdo,'selected',range(12101,12201),false),'Oversized manual selection accepted');
if(isset($argv[1])&&is_dir($argv[1])&&str_starts_with(realpath($argv[1]),'/tmp/'))foreach(['pending-login'=>$pendingLogin,'normal-login'=>$normalLogin,'recovered-setup'=>$recoveryPage,'expired-invitation'=>$expiredPage] as $name=>$html)file_put_contents($argv[1].'/'.$name.'.html',$html);
// Render the real admin controller with its bootstrap replaced by fixture layout only.
$adminSource=file_get_contents(dirname(__DIR__,2).'/admin/migration_campaign.php');
$adminSource=str_replace("require __DIR__.'/_bootstrap.php';",'', $adminSource);
$adminSource=str_replace('__DIR__',var_export(dirname(__DIR__,2).'/admin',true),$adminSource);
$adminSource=preg_replace('/^<\?php\s*declare\(strict_types=1\);/','',$adminSource);
function admin_layout_start($title,$key):void{echo '<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"></head><body><main class="container">';}
function admin_layout_end():void{echo '</main></body></html>';}
$_POST=[];$_GET=[];$_SERVER['REQUEST_METHOD']='GET';$currentUser=['id'=>2,'role'=>'developer'];$currentRole='developer';$alerts=[];$successMessage='';
ob_start();try{eval($adminSource);$adminPage=ob_get_contents();}finally{ob_end_clean();}
reminderCheck(str_contains($adminPage,'Resend emails to anyone who has not onboarded')&&str_contains($adminPage,'Cancel invitation')&&str_contains($adminPage,'90-day'),'Admin reminder/cancel controls missing');
if(isset($argv[1])&&is_dir($argv[1])&&str_starts_with(realpath($argv[1]),'/tmp/'))file_put_contents($argv[1].'/reminder-admin.html',$adminPage);
// Review is a separate screen, including clear recovery for expired previews.
$_GET=['view'=>'review'];
$_SESSION['migration_campaign_preview']=null;
ob_start();try{eval($adminSource);$expiredReview=ob_get_contents();}finally{ob_end_clean();}
reminderCheck(str_contains($expiredReview,'This preview has expired')&&!str_contains($expiredReview,'<h2 class="h5">Choose recipients</h2>'),'Expired review mixed with recipient selection');
$eligible=array_values(array_filter(migrationRecipients($pdo),static fn(array $row):bool=>$row['reason']===''));
reminderCheck((bool)$eligible,'No eligible fixture recipient for review');
$reviewRecipient=$eligible[0];
$_SESSION['migration_campaign_preview']=['revision'=>(int)$campaign['revision'],'actor_id'=>2,'recipients'=>[['id'=>$reviewRecipient['id'],'email'=>$reviewRecipient['email'],'operation'=>'Invite']],'redirect'=>'','time'=>time(),'token'=>'fixture-preview-token'];
ob_start();try{eval($adminSource);$reviewPage=ob_get_contents();}finally{ob_end_clean();}
reminderCheck(str_contains($reviewPage,'Queue 1 reviewed invitations')&&str_contains($reviewPage,h($reviewRecipient['email']))&&str_contains($reviewPage,'Back to recipient selection'),'Review missing selected recipient/send/back');
reminderCheck(!str_contains($reviewPage,'name="user_ids[]"')&&!str_contains($reviewPage,'name="body_html"')&&!str_contains($reviewPage,'Invitation history'),'Review must stand alone');
reminderCheck(str_contains($adminSource,"header('Location: migration_campaign.php?view=review',true,303)"),'Preview must redirect to review');
echo "PASS: identical original-email reminders, unchanged 90-day link/expiry, timing filter, cancellation, unfinished-only site-sized oldest-first batches, pending-login recovery UI, actual password reset and names-only completion, normal login restored, expired-link guidance. All database writes used temporary tables; no emails sent.\n";
