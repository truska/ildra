<?php
declare(strict_types=1);
require_once __DIR__.'/archives.php';

function archivedUserCleanupTables(): array
{
    return ['auth_remember_tokens','auth_magic_tokens','auth_password_resets','migration_invitations','migration_enrolments'];
}

/** Preview and transactional deletion use the same reference checks. */
function archivedUserPurgePlan(PDO $pdo,int $id): array
{
    $lock=$pdo->inTransaction()?' FOR UPDATE':'';
    $s=$pdo->prepare('SELECT u.*,r.name AS role FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?'.$lock);$s->execute([$id]);$user=$s->fetch();
    $blockers=[];$person=null;
    if(!$user || empty($user['is_archived']))$blockers[]='This user is no longer archived.';
    if($user && (!empty($user['is_protected']) || $user['role']!=='user'))$blockers[]='Protected and administrative accounts cannot be permanently deleted here.';
    $s=$pdo->prepare('SELECT * FROM people WHERE owner_user_id=?'.$lock);$s->execute([$id]);$people=$s->fetchAll();
    if(count($people)>1)$blockers[]='Other People belong to this user. Clear those records first.';
    elseif($people){
        $person=$people[0];
        if(!$user || trim((string)$person['email'])==='' || strcasecmp(trim((string)$person['email']),trim((string)$user['email']))!==0)$blockers[]='The Person email does not match the user email. Clear the Person first.';
        if(empty($person['is_archived']))$blockers[]='Archive the matching Person before deleting both records.';
        $blockers=array_merge($blockers,archivedSubjectPurgeBlockers($pdo,'people',(int)$person['id'],$id));
    }
    $catalog=[];
    foreach($pdo->query('SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()') as $row)$catalog[$row['TABLE_NAME']][]=$row['COLUMN_NAME'];
    $refs=[];
    foreach($catalog as $table=>$columns)foreach($columns as $column)if(preg_match('/(?:^|_)user_id$/',$column))$refs[$table][$column]=true;
    $s=$pdo->query("SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='users' AND REFERENCED_COLUMN_NAME='id'");
    foreach($s as $row)$refs[$row['TABLE_NAME']][$row['COLUMN_NAME']]=true;
    foreach($refs as $table=>$columns)foreach(array_keys($columns) as $column){
        if(in_array($table,archivedUserCleanupTables(),true) && $column==='user_id')continue;
        if(in_array($table,['record_notes','admin_audit_log'],true) && $column==='actor_user_id')continue;
        if($table==='people' && $column==='owner_user_id')continue; // Checked individually above.
        $qt=str_replace('`','``',$table);$qc=str_replace('`','``',$column);
        $s=$pdo->prepare("SELECT `$qc` FROM `$qt` WHERE `$qc`=? LIMIT 1".$lock);$s->execute([$id]);
        if($s->fetchColumn()!==false){$blockers[]=$table==='horses'?'Horses still belong to this user. Clear all horses first.':'Linked records remain in '.str_replace('_',' ',$table).'.';break;}
    }
    foreach(['baskets'=>'basket_json','booking_items'=>'metadata','finance_transactions'=>'metadata','coupon_audit'=>'metadata','email_campaign_recipients'=>'merge_json'] as $table=>$column){
        if(!in_array($column,$catalog[$table]??[],true))continue;
        foreach($pdo->query("SELECT `$column` FROM `$table` WHERE `$column` IS NOT NULL".$lock) as $row){
            if(trim((string)$row[$column])==='')continue;
            try{$value=json_decode($row[$column],true,512,JSON_THROW_ON_ERROR);}catch(JsonException $e){$blockers[]='A record in '.str_replace('_',' ',$table).' needs review before references can be checked.';break;}
            if(archivedSubjectJsonReferences($value,['user_id','owner_user_id','purchased_by_user_id','organiser_user_id'],$id)){$blockers[]='Linked records remain in '.str_replace('_',' ',$table).'.';break;}
        }
    }
    return ['user'=>$user,'person'=>$person,'blockers'=>array_values(array_unique($blockers)),'catalog'=>$catalog];
}

function manageArchivedUser(PDO $pdo,int $id,string $action,array $actor,string $confirmation,array &$alerts): bool
{
    try{
        if(!canManageArchives((string)($actor['role']??'')) || (int)($actor['id']??0)<=0)throw new RuntimeException('You do not have permission to manage user archives.');
        if($id<=0 || $id===(int)$actor['id'] || !in_array($action,['restore','purge'],true))throw new RuntimeException('Invalid archive action.');
        if($action==='purge' && $confirmation!=='DELETE')throw new RuntimeException('Type DELETE in capital letters to confirm permanent deletion.');
        $pdo->beginTransaction();
        $plan=archivedUserPurgePlan($pdo,$id);$user=$plan['user'];
        if(!$user || empty($user['is_archived']) || !empty($user['is_protected']) || $user['role']!=='user')throw new RuntimeException('Only archived standard user accounts can be changed here.');
        if($action==='restore'){
            $pdo->prepare('UPDATE users SET is_archived=0,updated_at=NOW() WHERE id=?')->execute([$id]);
            // Old onboarding invitations remain revoked. People remain in their archive.
        }else{
            if($plan['blockers'])throw new RuntimeException(implode(' ',$plan['blockers']));
            foreach(archivedUserCleanupTables() as $table)if(isset($plan['catalog'][$table]))$pdo->prepare("DELETE FROM `$table` WHERE user_id=?")->execute([$id]);
            if($plan['person'])$pdo->prepare('DELETE FROM people WHERE id=? AND owner_user_id=? AND is_archived=1')->execute([(int)$plan['person']['id'],$id]);
            $pdo->prepare('DELETE FROM users WHERE id=? AND is_archived=1')->execute([$id]);
        }
        $pdo->commit();
        if(function_exists('adminAuditLog'))adminAuditLog($pdo,'archives.'.$action,$actor,'user',$id,['email'=>$user['email'],'person_id'=>$action==='purge'?($plan['person']['id']??null):null]);
        return true;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$alerts[]=['type'=>'danger','message'=>$e instanceof PDOException?'The user could not be changed. Linked records may remain. Nothing was changed.':$e->getMessage()];return false;}
}
