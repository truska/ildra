<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/app_config.php';
require dirname(__DIR__).'/db.php';
require dirname(__DIR__).'/onboarding_recovery.php';
date_default_timezone_set('Europe/London');
$opt=getopt('',['apply','expect-root:','expect-db:','preview-hash:','confirm:','ids:']);$errors=[];$pdo=createPdo(loadAppConfig(),$errors);
if(!$pdo)throw new RuntimeException('Database unavailable.');
$root=realpath(dirname(__DIR__));$database=(string)$pdo->query('SELECT DATABASE()')->fetchColumn();
echo "Root: $root\nDatabase: $database\n";
$ids=null;
if(isset($opt['ids'])){
    if(!preg_match('/^[1-9][0-9]*(?:,[1-9][0-9]*)*$/D',$opt['ids']))throw new RuntimeException('Use comma-separated positive user IDs.');
    $ids=array_fill_keys(array_map('intval',explode(',',$opt['ids'])),true);
}
$selection=static function()use($pdo,$ids):array{return array_values(array_filter(onboardingRecoveryCandidates($pdo),static fn($r)=>$ids===null || isset($ids[(int)$r['user_id']])));};
$eligible=static fn(array $rows):array=>array_values(array_filter($rows,static fn($r)=>$r['eligible']));
$rows=$selection();$candidates=$eligible($rows);$hash=hash('sha256',json_encode($candidates,JSON_THROW_ON_ERROR));
foreach($rows as $row)echo ($row['eligible']?'ELIGIBLE':'REVIEW / SKIP').' user #'.$row['user_id'].' '.$row['email'].' | recovery/setup: '.($row['recovery_evidence_at']??'none').' | login: '.($row['last_login_at']??'none').' | '.$row['reason']."\n";
echo 'Eligible: '.count($candidates)."\nPreview hash: $hash\n";
if(!isset($opt['apply'])){echo "Preview only. No data changed or emails sent.\n";exit;}
if(($opt['expect-root']??'')!==$root || ($opt['expect-db']??'')!==$database || ($opt['confirm']??'')!=='COMPLETE RECOVERED ONBOARDING')throw new RuntimeException('Destination pins and confirmation must match the preview.');
if(!hash_equals($hash,(string)($opt['preview-hash']??'')))throw new RuntimeException('Preview changed. Review the current candidates and rerun with its hash.');
if(!$candidates){echo "No eligible accounts to change.\n";exit;}
ensureOnboardingRecoveryColumns($pdo);
$lock='onboarding-recovery-'.substr(hash('sha256',$database),0,32);$q=$pdo->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);if((int)$q->fetchColumn()!==1)throw new RuntimeException('Another reconciliation is running.');
$backup=null;
try{
    $pdo->beginTransaction();
    foreach($candidates as $row){$q=$pdo->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');$q->execute([$row['user_id']]);$q->fetch();$q=$pdo->prepare('SELECT user_id FROM migration_enrolments WHERE user_id=? FOR UPDATE');$q->execute([$row['user_id']]);$q->fetch();}
    $fresh=$eligible($selection());if(!hash_equals($hash,hash('sha256',json_encode($fresh,JSON_THROW_ON_ERROR))))throw new RuntimeException('Candidates changed while locking. Preview again.');
    $before=['root'=>$root,'database'=>$database,'preview_hash'=>$hash,'saved_at'=>date(DATE_ATOM),'accounts'=>$fresh,'enrolments'=>[],'invitations'=>[],'pending_mail_items'=>[]];
    foreach($fresh as $row){
        $q=$pdo->prepare('SELECT * FROM migration_enrolments WHERE user_id=?');$q->execute([$row['user_id']]);$before['enrolments'][]=$q->fetch(PDO::FETCH_ASSOC);
        $q=$pdo->prepare('SELECT * FROM migration_invitations WHERE user_id=? AND used_at IS NULL FOR UPDATE');$q->execute([$row['user_id']]);$before['invitations']=array_merge($before['invitations'],$q->fetchAll(PDO::FETCH_ASSOC));
        try{$q=$pdo->prepare("SELECT * FROM migration_mail_items WHERE user_id=? AND status='pending' FOR UPDATE");$q->execute([$row['user_id']]);$before['pending_mail_items']=array_merge($before['pending_mail_items'],$q->fetchAll(PDO::FETCH_ASSOC));}catch(PDOException $e){if($e->getCode()!=='42S02')throw $e;}
    }
    $directory=dirname($root).'/private/onboarding-reconciliation-backups';
    if(!is_dir($directory) && !mkdir($directory,0700,true))throw new RuntimeException('Cannot create private backup directory.');
    $backup=$directory.'/recovered-'.date('Ymd-His').'-'.bin2hex(random_bytes(6)).'.json';
    $mask=umask(0077);try{$fp=fopen($backup,'x');}finally{umask($mask);}if(!$fp)throw new RuntimeException('Cannot create before-image.');
    try{if(!chmod($backup,0600))throw new RuntimeException('Cannot protect before-image.');$json=json_encode($before,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);if(fwrite($fp,$json)!==strlen($json)||!fflush($fp))throw new RuntimeException('Before-image write failed.');if(function_exists('fsync')&&!fsync($fp))throw new RuntimeException('Before-image sync failed.');}finally{fclose($fp);}
    foreach($fresh as $row)onboardingRecoveryWriteCompletion($pdo,(int)$row['user_id'],$row['last_login_at'],empty($row['password_recovered_at'])?'legacy_recovery_login':'password_recovery_login');
    $pdo->commit();
    echo 'Completed '.count($fresh).' recovered accounts. Before-image: '.$backup."\nNo emails sent.\n";
}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
finally{$q=$pdo->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);}
