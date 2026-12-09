<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__).'/app_config.php';

function launchCleanupQuote(string $name): string { return '`'.str_replace('`','``',$name).'`'; }
function launchCleanupTables(PDO $pdo): array { return $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN); }
function launchCleanupPlan(PDO $pdo): array
{
    $tables=launchCleanupTables($pdo);
    // Operational history only. Product definitions, events, content and settings are preserved.
    $clear=['basket_checkout_mail','basket_checkouts','legacy_balance_verifications','legacy_balances','legacy_balance_imports','coupon_redemptions','coupon_audit',
        'ride_results','booking_items','bookings','membership_purchases','horse_logbook_purchases',
        'external_recognition_applications','award_applications','misc_payment_requests','finance_transactions',
        'user_credits','loyalty_cards','stripe_customers','email_delivery_events','email_delivery_transport','email_log',
        'baskets','share_requests','user_horse_links','user_person_links','migration_horse_choices','migration_horse_reviews',
        'migration_invitations','migration_enrolments','record_notes'];
    $delete=[];foreach($clear as $t) if(in_array($t,$tables,true)) $delete[$t]='1=1';
    $delete['horses']='id<>1';
    $keep=[];$reasons=[];
    $retain=static function(int $id,string $reason) use (&$keep,&$reasons): void {
        if($id>0){$keep[$id]=$id;$reasons[$id][]=$reason;}
    };
    foreach($pdo->query('SELECT id FROM users WHERE is_protected=1') as $r)$retain((int)$r['id'],'protected');
    // Preserve all identity links in tables outside the explicitly cleared operational set.
    // Historical audits/snapshots keep their original IDs as evidence, not active account links.
    $historical=['admin_audit_log','auth_throttle'];
    $personRefs=[];
    foreach($tables as $t){
        if(isset($delete[$t])||in_array($t,array_merge(['users','people','auth_magic_tokens','auth_password_resets','auth_remember_tokens'],$historical),true)
            ||str_contains($t,'_backup_')||str_starts_with($t,'x-source-'))continue;
        foreach($pdo->query('SHOW COLUMNS FROM '.launchCleanupQuote($t)) as $c){
            $f=$c['Field'];
            if(preg_match('/(?:^|_)(?:user)_id$/D',$f)||in_array($t.'.'.$f,['dev_tasks.created_by','dev_tasks.updated_by','dev_tasks.next_action_by','dev_tasks.closed_by','legacy_balance_imports.imported_by'],true)){
                foreach($pdo->query('SELECT DISTINCT '.launchCleanupQuote($f).' FROM '.launchCleanupQuote($t).' WHERE '.launchCleanupQuote($f).'>0') as $r)$retain((int)$r[$f],$t.'.'.$f);
            } elseif(preg_match('/(?:^|_)(?:person|member)_id$/D',$f)) {
                foreach($pdo->query('SELECT DISTINCT '.launchCleanupQuote($f).' FROM '.launchCleanupQuote($t).' WHERE '.launchCleanupQuote($f).'>0') as $r)$personRefs[(int)$r[$f]]=(int)$r[$f];
            } elseif(preg_match('/(?:^|_)(?:horse|booking|booking_item|finance_transaction|membership_purchase|horse_logbook_purchase)_id$/D',$f)) {
                if((int)$pdo->query('SELECT COUNT(*) FROM '.launchCleanupQuote($t).' WHERE '.launchCleanupQuote($f).'>0')->fetchColumn())throw new RuntimeException('Review preserved reference '.$t.'.'.$f);
            }
        }
    }
    foreach($personRefs as $id){$r=$pdo->query('SELECT owner_user_id FROM people WHERE id='.$id)->fetchColumn();if($r!==false)$retain((int)$r,'owner of preserved linked person '.$id);}
    // The system horse and its owner are configuration.
    $owner=$pdo->query('SELECT owner_user_id FROM horses WHERE id=1')->fetchColumn();if($owner!==false)$retain((int)$owner,'system horse owner');
    $ids=array_values($keep);sort($ids,SORT_NUMERIC);
    if(!$ids)throw new RuntimeException('No protected/retained account; refusing cleanup');
    $list=implode(',',$ids);
    $people=[];
    foreach($ids as $uid){
        $matching=$pdo->query('SELECT p.id FROM people p JOIN users u ON u.id=p.owner_user_id WHERE u.id='.$uid.' AND LOWER(TRIM(p.first_name))=LOWER(TRIM(u.first_name)) AND LOWER(TRIM(p.last_name))=LOWER(TRIM(u.last_name))')->fetchAll(PDO::FETCH_COLUMN);
        if(count($matching)>1)throw new RuntimeException('Ambiguous personal record for retained user '.$uid);
        $people=array_merge($people,$matching);
    }
    $people=array_unique(array_merge(array_map('intval',$people),array_values($personRefs)));sort($people,SORT_NUMERIC);
    $delete['people']=$people?'id NOT IN ('.implode(',',$people).')':'1=1';
    foreach(['auth_magic_tokens','auth_password_resets','auth_remember_tokens'] as $t)if(in_array($t,$tables,true))$delete[$t]='user_id NOT IN ('.$list.')';
    $delete['users']='id NOT IN ('.$list.')';
    // Future foreign keys must be reviewed rather than disabled or silently detached.
    foreach($pdo->query('SELECT TABLE_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL') as $fk){
        $t=$fk['TABLE_NAME'];$target=$fk['REFERENCED_TABLE_NAME'];
        if(isset($delete[$target])&&!isset($delete[$t])&&!in_array($target,['users','people'],true))throw new RuntimeException('Review preserved foreign key '.$t.'.'.$fk['COLUMN_NAME']);
    }
    $retained=$pdo->query('SELECT id,first_name,last_name,is_protected FROM users WHERE id IN ('.$list.') ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    foreach($retained as &$r)$r['reasons']=array_values(array_unique($reasons[(int)$r['id']]??[]));unset($r);
    return ['delete'=>$delete,'keep_users'=>$ids,'keep_people'=>$people,'retained_users'=>$retained,'next_member_number'=>1001];
}
function launchCleanupHashes(PDO $pdo,array $tables): array
{
    $hashes=[];sort($tables,SORT_STRING);
    foreach($tables as $t){$rows=[];foreach($pdo->query('SELECT * FROM '.launchCleanupQuote($t)) as $r)$rows[]=hash('sha256',json_encode($r,JSON_THROW_ON_ERROR));sort($rows,SORT_STRING);$hashes[$t]=hash('sha256',implode('',$rows));}
    return $hashes;
}
function launchCleanupPreview(PDO $pdo): array
{
    $plan=launchCleanupPlan($pdo);$counts=[];
    foreach($plan['delete'] as $t=>$where)$counts[$t]=(int)$pdo->query('SELECT COUNT(*) FROM '.launchCleanupQuote($t).' WHERE '.$where)->fetchColumn();
    return ['plan'=>$plan,'counts'=>$counts,'hashes'=>launchCleanupHashes($pdo,launchCleanupTables($pdo))];
}
function launchCleanupApply(PDO $pdo,array $preview): void
{
    if(!$pdo->inTransaction())throw new RuntimeException('Transaction required');
    if(launchCleanupPreview($pdo)!==$preview)throw new RuntimeException('Data changed since preview');
    $plan=$preview['plan'];
    foreach($plan['delete'] as $t=>$where)$pdo->exec('DELETE FROM '.launchCleanupQuote($t).' WHERE '.$where);
    // Membership numbers are entitlements, even on retained operator/organiser People.
    $pdo->exec('UPDATE people SET member_number=NULL, updated_at=updated_at WHERE member_number IS NOT NULL');
    $pdo->exec("INSERT INTO site_settings (setting_key,setting_value,updated_at) VALUES ('next_member_number','1001',NOW()) ON DUPLICATE KEY UPDATE setting_value='1001',updated_at=NOW()");
    foreach($plan['delete'] as $t=>$where)if((int)$pdo->query('SELECT COUNT(*) FROM '.launchCleanupQuote($t).' WHERE '.$where)->fetchColumn())throw new RuntimeException('Rows remain: '.$t);
    $preserve=array_diff(launchCleanupTables($pdo),array_keys($plan['delete']),['site_settings']);
    foreach(launchCleanupHashes($pdo,$preserve) as $t=>$hash)if($hash!==$preview['hashes'][$t])throw new RuntimeException('Preserved table changed: '.$t);
}
function launchCleanupMain(): void
{
    require_once dirname(__DIR__).'/db.php';
    $options=getopt('',['apply','expect-root:','expect-db:','preview-sha:','quiet-confirmed','confirm:']);
    $alerts=[];$pdo=createPdo(loadAppConfig(),$alerts);if(!$pdo)throw new RuntimeException('Database unavailable');
    $root=realpath(dirname(__DIR__));$db=(string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $preview=launchCleanupPreview($pdo);$sha=hash('sha256',json_encode([$root,$db,$preview],JSON_THROW_ON_ERROR));
    echo json_encode(['root'=>$root,'database'=>$db,'retained_users'=>$preview['plan']['retained_users'],'retained_people'=>$preview['plan']['keep_people'],'delete_counts'=>$preview['counts'],'next_member_number'=>1001,'preview_sha'=>$sha],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
    if(!isset($options['apply']))return;
    if(($options['expect-root']??'')!==$root||($options['expect-db']??'')!==$db||($options['preview-sha']??'')!==$sha||!isset($options['quiet-confirmed'])||($options['confirm']??'')!=='CLEAR PRELAUNCH DATA')throw new RuntimeException('Apply requires matching root/database/preview SHA, --quiet-confirmed and --confirm="CLEAR PRELAUNCH DATA"');
    if((int)$pdo->query("SELECT GET_LOCK('ildra-import-reset',0)")->fetchColumn()!==1)throw new RuntimeException('Another import/reset is running');
    $directory=dirname($root).'/private/launch-cleanup-backups';$file=null;
    try{
        if(!is_dir($directory)&&!mkdir($directory,0700,true))throw new RuntimeException('Cannot create private backup directory');
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$pdo->beginTransaction();
        $tables=$pdo->query('SHOW TABLE STATUS')->fetchAll(PDO::FETCH_ASSOC);
        foreach($tables as $t){if($t['Engine']!=='InnoDB')throw new RuntimeException('Non-InnoDB table: '.$t['Name']);$s=$pdo->query('SELECT * FROM '.launchCleanupQuote($t['Name']).' FOR UPDATE');while($s->fetch()){} }
        if(launchCleanupPreview($pdo)!==$preview)throw new RuntimeException('Data changed; preview again');
        $path=$directory.'/cleanup-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(6)).'.jsonl';$file=fopen($path,'x');if(!$file||!chmod($path,0600))throw new RuntimeException('Cannot create private backup');
        $write=static function(array $r)use($file):void{$line=json_encode($r,JSON_THROW_ON_ERROR)."\n";if(fwrite($file,$line)!==strlen($line))throw new RuntimeException('Backup write failed');};
        $write(['format'=>'ildra-launch-cleanup-v1','root'=>$root,'database'=>$db,'preview'=>$preview,'created_at'=>date(DATE_ATOM)]);
        foreach($tables as $t){$name=$t['Name'];$q=launchCleanupQuote($name);$write(['table'=>$name,'schema'=>$pdo->query('SHOW CREATE TABLE '.$q)->fetch(PDO::FETCH_NUM)[1]]);foreach($pdo->query('SELECT * FROM '.$q) as $r)$write(['table'=>$name,'row'=>$r]);}
        $write(['backup_complete'=>true]);if(!fflush($file)||!fsync($file))throw new RuntimeException('Backup flush failed');fclose($file);$file=null;
        $settingsBefore=$pdo->query("SELECT * FROM site_settings WHERE setting_key<>'next_member_number' ORDER BY setting_key")->fetchAll(PDO::FETCH_ASSOC);
        $usersBefore=$pdo->query('SELECT * FROM users WHERE id IN ('.implode(',',$preview['plan']['keep_users']).') ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $peopleBefore=$pdo->query('SELECT * FROM people WHERE '.($preview['plan']['keep_people']?'id IN ('.implode(',',$preview['plan']['keep_people']).')':'0=1').' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        launchCleanupApply($pdo,$preview);
        if($pdo->query("SELECT * FROM site_settings WHERE setting_key<>'next_member_number' ORDER BY setting_key")->fetchAll(PDO::FETCH_ASSOC)!==$settingsBefore)throw new RuntimeException('Other settings changed');
        if($pdo->query('SELECT * FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)!==$usersBefore)throw new RuntimeException('Retained users changed');
        foreach($peopleBefore as &$person)$person['member_number']=null;unset($person);
        if($pdo->query('SELECT * FROM people ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)!==$peopleBefore)throw new RuntimeException('Retained People changed unexpectedly');
        $pdo->commit();echo "COMMITTED. Backup: $path\nSTOP: inspect the site before any import.\n";
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();if(is_resource($file))fclose($file);throw $e;}
    finally{$pdo->query("SELECT RELEASE_LOCK('ildra-import-reset')");}
}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){try{launchCleanupMain();}catch(Throwable $e){fwrite(STDERR,$e->getMessage()."\n");exit(1);}}
