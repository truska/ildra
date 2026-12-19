<?php
declare(strict_types=1);

function onboardingRecoveryTableMissing(PDOException $e): bool
{
    return in_array((string)$e->getCode(),['42S02','42P01'],true) || str_contains($e->getMessage(),'no such table: migration_enrolments');
}

/** Additive schema only; never enroll an account or run DDL inside authentication transactions. */
function ensureOnboardingRecoveryColumns(PDO $pdo): bool
{
    if($pdo->inTransaction())throw new RuntimeException('Prepare onboarding recovery before a transaction.');
    try{$pdo->query('SELECT user_id FROM migration_enrolments LIMIT 0');}catch(PDOException $e){if(onboardingRecoveryTableMissing($e))return false;throw $e;}
    foreach(['password_recovered_at'=>'DATETIME NULL','completion_method'=>'VARCHAR(40) NULL'] as $column=>$type){
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
            $columns=array_column($pdo->query('PRAGMA table_info(migration_enrolments)')->fetchAll(PDO::FETCH_ASSOC),'name');$exists=in_array($column,$columns,true);
        }else $exists=(bool)$pdo->query("SHOW COLUMNS FROM migration_enrolments LIKE '$column'")->fetch();
        if(!$exists)$pdo->exec("ALTER TABLE migration_enrolments ADD COLUMN $column $type");
    }
    return true;
}

/** Only progress is completed: names/preferences/horse details are not falsely marked confirmed. */
function onboardingRecoveryWriteCompletion(PDO $pdo,int $uid,string $loginAt,string $method): void
{
    if(!$pdo->inTransaction())throw new RuntimeException('Onboarding completion requires a transaction.');
    $pdo->prepare("UPDATE migration_enrolments SET current_step='complete',password_setup_required=0,completed_at=?,completion_method=?,horses_status=CASE WHEN horses_status IN ('pending','deferred') THEN 'skipped' ELSE horses_status END,shares_status=CASE WHEN shares_status IN ('pending','deferred') THEN 'skipped' ELSE shares_status END WHERE user_id=? AND completed_at IS NULL AND current_step NOT IN ('declined','restart')")->execute([$loginAt,$method,$uid]);
    $pdo->prepare('UPDATE migration_invitations SET revoked_at=COALESCE(revoked_at,NOW()) WHERE user_id=? AND used_at IS NULL')->execute([$uid]);
    try{$pdo->prepare("UPDATE migration_mail_items SET status='skipped',result='Already onboarded through verified password recovery and login.',completed_at=NOW() WHERE user_id=? AND status='pending'")->execute([$uid]);}
    catch(PDOException $e){if((string)$e->getCode()!=='42S02' && !str_contains($e->getMessage(),'no such table: migration_mail_items'))throw $e;}
}

/** Called only after a verified sign-in has recorded last_login_at, in its transaction. */
function onboardingRecoveryFinishLogin(PDO $pdo,int $uid): bool
{
    if(!empty($_SESSION['act_as_original_user']))return false;
    $lock=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' FOR UPDATE';
    try{$q=$pdo->prepare('SELECT e.*,u.last_login_at,u.is_archived FROM migration_enrolments e JOIN users u ON u.id=e.user_id WHERE e.user_id=?'.$lock);$q->execute([$uid]);$row=$q->fetch(PDO::FETCH_ASSOC);}
    catch(PDOException $e){if(onboardingRecoveryTableMissing($e))return false;throw $e;}
    if(!$row || !empty($row['is_archived']) || $row['completed_at'] || in_array($row['current_step'],['declined','restart'],true) || empty($row['password_recovered_at']) || empty($row['last_login_at']) || $row['last_login_at']<$row['password_recovered_at'])return false;
    onboardingRecoveryWriteCompletion($pdo,$uid,$row['last_login_at'],'password_recovery_login');return true;
}

/** Retrospective proof: explicit recovery marker, or the old recovery-only progress signature. */
function onboardingRecoveryCandidates(PDO $pdo): array
{
    $rows=$pdo->query("SELECT e.*,u.email,u.first_name,u.last_name,u.last_login_at,u.is_archived,
        (SELECT COUNT(*) FROM migration_invitations i WHERE i.user_id=e.user_id AND i.used_at IS NOT NULL AND (e.started_at IS NULL OR i.used_at>=e.started_at)) AS used_setup_links
        FROM migration_enrolments e JOIN users u ON u.id=e.user_id
        WHERE e.completed_at IS NULL ORDER BY e.user_id")->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as &$row){
        $row=array_replace(['password_recovered_at'=>null,'completion_method'=>null],$row);
        $explicit=!empty($row['password_recovered_at']);$at=$explicit?$row['password_recovered_at']:$row['password_set_at'];$eligible=false;
        if($row['is_archived'])$reason='Archived account.';
        elseif(in_array($row['current_step'],['declined','restart'],true))$reason='Closed or deliberately restarted onboarding.';
        elseif(!$at)$reason='No completed password recovery evidence.';
        elseif(!$row['last_login_at'] || $row['last_login_at']<$at)$reason='No successful sign-in on or after password setup/recovery.';
        elseif(!$explicit && (empty($row['started_at']) || $row['started_at']>$at))$reason='Progress timestamps do not identify a completed recovery.';
        elseif(!$explicit && ($row['current_step']!=='user' || $row['password_setup_required'] || $row['user_confirmed_at'] || $row['person_confirmed_at'] || (int)$row['used_setup_links']>0))$reason='Ambiguous history: could be unfinished invitation-based setup; review manually.';
        else{$eligible=true;$reason=$explicit?'Recorded password recovery followed by sign-in.':'Legacy recovery progress and sign-in, with no invitation setup usage.';}
        $row['eligible']=$eligible;$row['reason']=$reason;$row['recovery_evidence_at']=$at;
    }unset($row);return $rows;
}
