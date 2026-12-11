<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
ob_start();require __DIR__.'/account_migration.php';ob_end_clean();
$operator=migrationPilotUser($pdo);$actor=['id'=>2,'role'=>'developer'];$_SESSION['user']=$actor;authBindCredentialSession(2,$operator['password_hash']);$_SERVER['HTTP_HOST']='dev-ildra.witecanvas.com';
function queueCheck(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function queueReject(callable $fn,string $why):void{try{$fn();}catch(RuntimeException $e){return;}throw new RuntimeException($why);}
function queueSetting(PDO $pdo,string $key,string $value):void{$pdo->prepare('INSERT INTO site_settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)')->execute([$key,$value]);}
function queuePreview(PDO $pdo,array $actor,array $ids,bool $resend=false):array{return ['revision'=>(int)migrationCampaign($pdo)['revision'],'actor_id'=>$actor['id'],'recipients'=>migrationPreviewRecipients($pdo,'selected',$ids,$resend,0,true),'redirect'=>migrationRequiredRedirect($pdo),'time'=>time(),'token'=>'synthetic-queue-preview'];}
function queueRun(PDO $pdo,int $id):array{return $pdo->query('SELECT * FROM migration_mail_runs WHERE id='.$id)->fetch();}
function queueDue(PDO $pdo,int $id):void{$pdo->prepare("UPDATE migration_mail_runs SET next_batch_at='2000-01-01 00:00:00' WHERE id=?")->execute([$id]);}
queueSetting($pdo,'campaign_default_batch_size','25');queueSetting($pdo,'campaign_live_sending_enabled','1');
$userRole=(int)$pdo->query("SELECT id FROM roles WHERE name='user'")->fetchColumn();$hash=password_hash('synthetic queue credential',PASSWORD_DEFAULT);
for($uid=20001;$uid<=20070;$uid++){
 $address='queue'.$uid.'@example.invalid';$pdo->prepare('INSERT INTO users(id,email,password_hash,role_id,first_name,last_name) VALUES(?,?,?,?,?,?)')->execute([$uid,$address,$hash,$userRole,'Queue','Fixture']);$pdo->prepare('INSERT INTO people(id,owner_user_id,email,first_name,last_name) VALUES(?,?,?,?,?)')->execute([$uid,$uid,$address,'Queue','Fixture']);
}
queueCheck(migrationBatchSize($pdo)===25,'Site batch default not used');
$single=migrationPreviewRecipients($pdo,'not_sent',[],false);queueCheck(count($single)===25,'Initial batch not site-sized');
queueReject(fn()=>migrationPreviewRecipients($pdo,'selected',range(20001,20026),false),'Oversized single batch accepted');
$deliveries=[];$payloads=[];$mode='ok';
$transport=static function(array $u,array $payload,int $iid,string $redirect)use($pdo,&$deliveries,&$payloads,&$mode):bool{
 queueCheck(str_starts_with($u['email'],'queue')&&str_ends_with($u['email'],'@example.invalid'),'Non-fixture recipient');
 $deliveries[]=(int)$u['id'];$payloads[(int)$u['id']][]=$payload;
 if($mode==='uncertain')throw new RuntimeException('Simulated SMTP timeout');
 if($mode==='failed')return false;
 $pdo->prepare("INSERT INTO email_log(status,to_email,subject,body_html,body_text,meta_json,sent_at) VALUES('sent',?,?,?,?,?,NOW())")->execute([$u['email'],$payload['subject'],$payload['html'],$payload['text'],json_encode(['kind'=>'account_migration','migration_invitation_id'=>$iid])]);return true;
};
$preview=queuePreview($pdo,$actor,range(20001,20053));
queueReject(fn()=>migrationMailEnqueue($pdo,$actor,$preview,'bad-token'),'Bad review token accepted');
$id=migrationMailEnqueue($pdo,$actor,$preview,$preview['token']);queueCheck(!$deliveries&&queueRun($pdo,$id)['status']==='queued','Enqueue sent emails');
queueReject(fn()=>migrationMailEnqueue($pdo,$actor,$preview,$preview['token']),'Concurrent active runs allowed');
queueSetting($pdo,'campaign_live_sending_enabled','0');$result=processMigrationMailQueue($pdo,$transport);queueCheck(!$deliveries&&$result['blocked']!=='','Global no-sending switch ignored');
queueSetting($pdo,'campaign_live_sending_enabled','1');$result=processMigrationMailQueue($pdo,$transport);queueCheck($result['sent']===25&&count($deliveries)===25,'First automatic batch not 25');
processMigrationMailQueue($pdo,$transport);queueCheck(count($deliveries)===25,'Pause between batches ignored');
migrationMailRunAction($pdo,$actor,$id,'pause');queueDue($pdo,$id);processMigrationMailQueue($pdo,$transport);queueCheck(count($deliveries)===25,'Paused run continued');
migrationMailRunAction($pdo,$actor,$id,'resume');queueSetting($pdo,'campaign_default_batch_size','10');
$result=processMigrationMailQueue($pdo,$transport);queueCheck($result['sent']===10&&count($deliveries)===35,'Changed site batch size not used');
queueDue($pdo,$id);processMigrationMailQueue($pdo,$transport);queueDue($pdo,$id);processMigrationMailQueue($pdo,$transport);
queueCheck(count($deliveries)===53&&queueRun($pdo,$id)['status']==='completed','Full reviewed run did not finish');
processMigrationMailQueue($pdo,$transport);queueCheck(count($deliveries)===53&&count(array_unique($deliveries))===53,'Completed run duplicated recipients');
queueCheck(!in_array(20054,$deliveries,true),'Unreviewed account swept into run');
// Reminder queue retains original content, token, expiry and invitation identity.
$original=migrationLatestInvitation($pdo,20001);$reminder=queuePreview($pdo,$actor,[20001],true);$id=migrationMailEnqueue($pdo,$actor,$reminder,$reminder['token']);processMigrationMailQueue($pdo,$transport);
$after=migrationLatestInvitation($pdo,20001);foreach(['id','token_hash','expires_at'] as $key)queueCheck($after[$key]===$original[$key],'Reminder changed '.$key);
foreach(['subject','html','text'] as $key)queueCheck($payloads[20001][0][$key]===$payloads[20001][1][$key],'Queued reminder altered original '.$key);
// Changed audience rows are skipped, without losing the remaining reviewed population.
$preview=queuePreview($pdo,$actor,[20054,20055]);$id=migrationMailEnqueue($pdo,$actor,$preview,$preview['token']);$pdo->exec("UPDATE users SET first_name='Changed' WHERE id=20054");
$before=count($deliveries);$result=processMigrationMailQueue($pdo,$transport);queueCheck($result['skipped']===1&&count($deliveries)===$before+1&&end($deliveries)===20055,'Changed account not skipped');
// Template/redirect changes require another review, never a silent different message/destination.
$preview=queuePreview($pdo,$actor,[20056]);$id=migrationMailEnqueue($pdo,$actor,$preview,$preview['token']);$pdo->exec('UPDATE migration_campaigns SET revision=revision+1 WHERE id=1');
$before=count($deliveries);processMigrationMailQueue($pdo,$transport);queueCheck(queueRun($pdo,$id)['status']==='needs_review'&&count($deliveries)===$before,'Changed campaign sent');queueReject(fn()=>migrationMailRunAction($pdo,$actor,$id,'resume'),'Needs-review run resumed without fresh review');migrationMailRunAction($pdo,$actor,$id,'cancel');
$preview=queuePreview($pdo,$actor,[20056]);$id=migrationMailEnqueue($pdo,$actor,$preview,$preview['token']);queueSetting($pdo,'email_test_redirect_to','changed@example.invalid');processMigrationMailQueue($pdo,$transport);queueCheck(queueRun($pdo,$id)['status']==='needs_review'&&count($deliveries)===$before,'Changed redirect used');queueSetting($pdo,'email_test_redirect_to',$preview['redirect']);migrationMailRunAction($pdo,$actor,$id,'cancel');
foreach(['failed'=>20056,'uncertain'=>20057] as $failure=>$uid){
 $preview=queuePreview($pdo,$actor,[$uid]);$id=migrationMailEnqueue($pdo,$actor,$preview,$preview['token']);$mode=$failure;processMigrationMailQueue($pdo,$transport);$mode='ok';$before=count($deliveries);processMigrationMailQueue($pdo,$transport);
 queueCheck(count($deliveries)===$before&&queueRun($pdo,$id)['status']==='needs_review','Failed/uncertain delivery retried');
 queueCheck($pdo->query('SELECT status FROM migration_mail_items WHERE run_id='.$id)->fetchColumn()===$failure,'Delivery result lost');migrationMailRunAction($pdo,$actor,$id,'cancel');
}
// A worker interrupted after a durable claim must never retry it.
$preview=queuePreview($pdo,$actor,[20058]);$id=migrationMailEnqueue($pdo,$actor,$preview,$preview['token']);$pdo->exec("UPDATE migration_mail_runs SET status='running' WHERE id=$id");$pdo->exec("UPDATE migration_mail_items SET status='sending' WHERE run_id=$id");$before=count($deliveries);processMigrationMailQueue($pdo,$transport);queueCheck(queueRun($pdo,$id)['status']==='needs_review'&&count($deliveries)===$before,'Interrupted run retried');migrationMailRunAction($pdo,$actor,$id,'cancel');
// Actual cross-connection database lock prevents a second cron invocation entering delivery.
$preview=queuePreview($pdo,$actor,[20059]);$id=migrationMailEnqueue($pdo,$actor,$preview,$preview['token']);$dbAlerts=[];$other=createPdo(loadAppConfig(),$dbAlerts);queueCheck($other instanceof PDO,'No second lock fixture connection');$lock=emailCampaignLock($other,'migration_mail');queueCheck($lock!==null,'No fixture queue lock');$before=count($deliveries);processMigrationMailQueue($pdo,$transport);queueCheck(count($deliveries)===$before,'Overlapping scheduler sent');emailCampaignUnlock($other,$lock);processMigrationMailQueue($pdo,$transport);queueCheck(count($deliveries)===$before+1,'Unlocked scheduler did not continue');
queueReject(fn()=>migrationMailRunAction($pdo,['id'=>20060,'role'=>'user'],$id,'cancel'),'Unauthorised queue control accepted');
queueSetting($pdo,'campaign_default_batch_size','25');
$unfinished=migrationPreviewRecipients($pdo,'unfinished',[],false,0);queueCheck(count($unfinished)===25,'Reminder batch not site-sized');$all=migrationPreviewRecipients($pdo,'unfinished',[],false,0,true);queueCheck(count($all)>25,'All reminders truncated to one batch');
// Cancellation can leave delivery counters unchanged; still never invite that account.
$preview=queuePreview($pdo,$actor,[20062]);$id=migrationMailEnqueue($pdo,$actor,$preview,$preview['token']);
$pdo->prepare("INSERT INTO migration_invitations(user_id,token_hash,email,credential_stamp,expires_at,campaign_revision,delivery_status,revoked_at) VALUES(?,?,?,?,?,?,'cancelled',NOW())")->execute([20062,hash('sha256','cancelled-queue-fixture'),'queue20062@example.invalid',hash('sha256',$hash),auth_future_string(86400),$preview['revision']]);
$before=count($deliveries);$result=processMigrationMailQueue($pdo,$transport);queueCheck($result['skipped']===1&&count($deliveries)===$before,'Cancelled invitation was queued again');
$preview=queuePreview($pdo,$actor,[20063]);$id=migrationMailEnqueue($pdo,$actor,$preview,$preview['token']);
$operatorRole=(int)$pdo->query('SELECT role_id FROM users WHERE id=2')->fetchColumn();$pdo->prepare('UPDATE users SET role_id=? WHERE id=2')->execute([$userRole]);
processMigrationMailQueue($pdo,$transport);queueCheck(queueRun($pdo,$id)['status']==='needs_review'&&count($deliveries)===$before,'Revoked operator authority ignored');
$pdo->prepare('UPDATE users SET role_id=? WHERE id=2')->execute([$operatorRole]);migrationMailRunAction($pdo,$actor,$id,'cancel');
$preview=queuePreview($pdo,$actor,[20064,20065]);$id=migrationMailEnqueue($pdo,$actor,$preview,$preview['token']);
$stopAfterOne=static function(...$args)use($transport,$pdo):bool{$sent=$transport(...$args);queueSetting($pdo,'campaign_live_sending_enabled','0');return $sent;};
$result=processMigrationMailQueue($pdo,$stopAfterOne);queueCheck($result['sent']===1&&queueRun($pdo,$id)['status']==='queued','Global stop during a batch ignored');
queueSetting($pdo,'campaign_live_sending_enabled','1');queueDue($pdo,$id);processMigrationMailQueue($pdo,$transport);queueCheck(queueRun($pdo,$id)['status']==='completed','Globally stopped run did not continue safely');
// Render actual Admin selection, automatic review and run controls with synthetic rows.
require_once dirname(__DIR__,2).'/views/migration_fields.php';
$adminSource=file_get_contents(dirname(__DIR__,2).'/admin/migration_campaign.php');
$adminSource=str_replace("require __DIR__.'/_bootstrap.php';",'',$adminSource);
$adminSource=str_replace('__DIR__',var_export(dirname(__DIR__,2).'/admin',true),$adminSource);
$adminSource=preg_replace('/^<\?php\s*declare\(strict_types=1\);/','',$adminSource);
function admin_layout_start($title,$key):void{echo '<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"></head><body><main class="container py-4">';}
function admin_layout_end():void{echo '</main></body></html>';}
$currentUser=$actor;$currentRole='developer';$alerts=[];$successMessage='';$_SERVER['REQUEST_METHOD']='GET';$_POST=[];$_GET=[];
ob_start();try{eval($adminSource);$selectionHtml=ob_get_contents();}finally{ob_end_clean();}
queueCheck(str_contains($selectionHtml,'value="all_not_sent"')&&str_contains($selectionHtml,'up to 25')&&str_contains($selectionHtml,'name="continue_batches"'),'Migration selection controls missing');
$preview=queuePreview($pdo,$actor,[20060,20061]);$preview['automatic']=true;$_SESSION['migration_campaign_preview']=$preview;$_GET=['view'=>'review'];
ob_start();try{eval($adminSource);$reviewHtml=ob_get_contents();}finally{ob_end_clean();}
queueCheck(str_contains($reviewHtml,'Start automatic delivery of')&&str_contains($reviewHtml,'batches of 25'),'Automatic review missing batching details');
$id=migrationMailEnqueue($pdo,$actor,$preview,$preview['token']);$_GET=['view'=>'run','run_id'=>$id];
ob_start();try{eval($adminSource);$runHtml=ob_get_contents();}finally{ob_end_clean();}
queueCheck(str_contains($runHtml,'Pause remaining delivery')&&str_contains($runHtml,'Cancel remaining delivery')&&str_contains($runHtml,'name="csrf"')&&!str_contains($runHtml,'name="user_ids[]"'),'Run controls or standalone layout wrong');
if(isset($argv[1])){
 $fixtureDir=realpath($argv[1]);queueCheck($fixtureDir!==false&&str_starts_with($fixtureDir,'/tmp/'),'Fixture output must be under /tmp');
 foreach(['migration-queue-selection'=>$selectionHtml,'migration-queue-review'=>$reviewHtml,'migration-queue-run'=>$runHtml] as $name=>$html)file_put_contents($fixtureDir.'/'.$name.'.html',$html);
}
echo "PASS: migration-only site-sized batches, reviewed full population, automatic continuation/pause, changed batch size, pause/resume/cancel, unchanged reminder links/content, recipient changes, revision/redirect checks, global no-sending switch, failed/uncertain/crashed delivery, actor permissions and cross-connection duplicate protection. Temporary tables and simulated mail only.\n";
