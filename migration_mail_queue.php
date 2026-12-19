<?php
declare(strict_types=1);
require_once __DIR__.'/campaign_reporting.php';

/** Migration invitations share the existing campaign scheduler and its five-minute cadence. */
function ensureMigrationMailQueueTables(PDO $pdo): void
{
    if ($pdo->inTransaction()) throw new RuntimeException('Prepare mail queue schema outside a transaction.');
    // Honour existing temporary fixtures as well as installed tables. CREATE TABLE
    // may otherwise create a persistent table beside a same-named temporary one.
    $installed=true;
    foreach(['migration_mail_runs','migration_mail_items'] as $table) {
        try {$pdo->query('SELECT id FROM '.$table.' LIMIT 0');}
        catch(PDOException $e){if($e->getCode()!=='42S02')throw $e;$installed=false;}
    }
    if($installed){ensureCampaignOutcomeSchema($pdo,'onboarding');return;}
    $sql=file_get_contents(__DIR__.'/migrations/2026-12-11-migration-mail-queue.sql');
    foreach(explode(';',$sql) as $statement) if(trim($statement)!=='') $pdo->exec($statement);
    ensureCampaignOutcomeSchema($pdo,'onboarding');
}

function migrationMailQueueInstalled(PDO $pdo): bool
{
    try { $pdo->query('SELECT id FROM migration_mail_runs LIMIT 1'); return true; }
    catch (PDOException $e) { if ($e->getCode()==='42S02') return false; throw $e; }
}

function migrationMailActiveRun(PDO $pdo): ?array
{
    return $pdo->query("SELECT * FROM migration_mail_runs WHERE status IN ('queued','running','paused','needs_review') ORDER BY id LIMIT 1")->fetch()?:null;
}

function migrationMailTransport(PDO $pdo, array $user, array $payload, int $iid, string $redirect, ?array &$outcome=null): bool
{
    $settings=getSiteSettings($pdo);$emailSettings=getEmailSettings($pdo);
    $original=!empty($payload['original_email']);
    return send_logged_email($pdo,$user['email'],$original?$payload['subject']:subject_with_prefix($emailSettings,$payload['subject']),$original?$payload['html']:wrap_user_email_html($settings,$emailSettings,$payload['html']),$original?$payload['text']:wrap_user_email_text($settings,$emailSettings,$payload['text']),['kind'=>'account_migration','migration_invitation_id'=>$iid,'required_migration_redirect'=>$redirect],[],[],$outcome);
}

/** Freeze only the reviewed population, never sweep in newly-created accounts later. */
function migrationMailEnqueue(PDO $pdo, array $actor, array $preview, string $token): int
{
    $environment=migrationAuthorizeAdmin($pdo,$actor);
    if((int)($preview['actor_id']??0)!==(int)$actor['id'] || time()-(int)($preview['time']??0)>900 || empty($preview['recipients']) || empty($preview['token']) || !hash_equals((string)$preview['token'],$token)) throw new RuntimeException('Preview expired. Preview the recipients again.');
    $campaign=migrationCampaign($pdo);
    if((int)$campaign['revision']!==(int)$preview['revision'] || migrationCampaignErrors($campaign)) throw new RuntimeException('Campaign changed. Preview it again.');
    if(migrationRequiredRedirect($pdo)!==$preview['redirect']) throw new RuntimeException('Delivery settings changed. Preview again.');
    $lock=emailCampaignLock($pdo,'migration_mail');
    if(!$lock) throw new RuntimeException('Migration delivery is busy. Try again.');
    try {
        if(migrationMailActiveRun($pdo)) throw new RuntimeException('A migration run is already active. Finish or cancel it first.');
        $pdo->beginTransaction();
        $now=emailCampaignLocalNow()->format('Y-m-d H:i:s');
        $stmt=$pdo->prepare("INSERT INTO migration_mail_runs(actor_user_id,actor_role,campaign_revision,environment_host,environment_origin,redirect_to,next_batch_at,created_at) VALUES(?,?,?,?,?,?,?,?)");
        $stmt->execute([(int)$actor['id'],(string)$actor['role'],(int)$preview['revision'],strtolower((string)($_SERVER['HTTP_HOST']??'')),$environment['origin'],(string)$preview['redirect'],$now,$now]);
        $id=(int)$pdo->lastInsertId();
        $stmt=$pdo->prepare('INSERT INTO migration_mail_items(run_id,user_id,email,operation,recipient_snapshot) VALUES(?,?,?,?,?)');
        foreach($preview['recipients'] as $recipient) $stmt->execute([$id,(int)$recipient['id'],(string)$recipient['email'],(string)$recipient['operation'],(string)$recipient['snapshot']]);
        if(isset($preview['retry_origin'])){
            $origin=$preview['retry_origin'];
            foreach($origin['recipients'] as $recipient)campaignReviewLog($pdo,'onboarding',(int)$origin['id'],(int)$recipient,$actor,'queue_retry',$origin['reason'],['retry_id'=>$id]);
        }
        $pdo->commit();return $id;
    } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack();throw $e; }
    finally { emailCampaignUnlock($pdo,$lock); }
}

function migrationMailRunAction(PDO $pdo,array $actor,int $id,string $action): void
{
    migrationAuthorizeAdmin($pdo,$actor);
    if(!in_array($action,['pause','resume','cancel'],true)) throw new RuntimeException('Unknown mail run action.');
    $lock=emailCampaignLock($pdo,'migration_mail');if(!$lock)throw new RuntimeException('A batch is running. Try again when it finishes.');
    try {
        $stmt=$pdo->prepare('SELECT * FROM migration_mail_runs WHERE id=?');$stmt->execute([$id]);$run=$stmt->fetch();
        if(!$run || !in_array($run['status'],['queued','paused','needs_review'],true))throw new RuntimeException('This run cannot be changed in its current state.');
        if($action==='pause' && $run['status']!=='queued')throw new RuntimeException('Only a queued run can be paused.');
        if($action==='resume') {
            if(!in_array($run['status'],['paused','needs_review'],true))throw new RuntimeException('Only a paused or reviewed run can resume.');
            migrationMailValidateRun($pdo,$run);
            $pdo->prepare("UPDATE migration_mail_items SET status='uncertain',result=COALESCE(result,'Earlier attempt interrupted; review before retrying.') WHERE run_id=? AND status='sending'")->execute([$id]);
        }
        $status=match($action){'pause'=>'paused','resume'=>'queued',default=>'cancelled'};
        $pdo->prepare('UPDATE migration_mail_runs SET status=?,last_message=? WHERE id=?')->execute([$status,ucfirst($action).' requested by administrator.',$id]);
    } finally {emailCampaignUnlock($pdo,$lock);}
}

function migrationMailValidateRun(PDO $pdo,array $run): array
{
    $actor=['id'=>(int)$run['actor_user_id'],'role'=>(string)$run['actor_role']];
    $environment=migrationAuthorizeAdmin($pdo,$actor,(string)$run['environment_host']);
    if($environment['origin']!==$run['environment_origin'])throw new RuntimeException('Migration environment changed. Review this run.');
    $campaign=migrationCampaign($pdo);
    if((int)$campaign['revision']!==(int)$run['campaign_revision'] || migrationCampaignErrors($campaign))throw new RuntimeException('Campaign text changed. Cancel this run and preview it again.');
    if(migrationRequiredRedirect($pdo,(string)$run['environment_host'])!==$run['redirect_to'])throw new RuntimeException('Delivery redirect changed. Cancel this run and preview it again.');
    return $actor;
}

/** One batch per invocation; all claims persist before SMTP, with no automatic retries. */
function processMigrationMailQueue(PDO $pdo, ?callable $transport=null): array
{
    $result=['sent'=>0,'skipped'=>0,'failed'=>0,'uncertain'=>0,'review'=>0,'blocked'=>''];
    if(!migrationMailQueueInstalled($pdo))return $result;
    ensureMigrationMailQueueTables($pdo);
    $lock=emailCampaignLock($pdo,'migration_mail');if(!$lock)return $result+['busy'=>true];
    try{
        $run=migrationMailActiveRun($pdo);
        if(!$run || in_array($run['status'],['paused','needs_review'],true))return $result;
        $now=emailCampaignLocalNow();$id=(int)$run['id'];
        if($run['status']==='running'){
            $orphan=$pdo->prepare("SELECT * FROM migration_mail_items WHERE run_id=? AND status='sending'");$orphan->execute([$id]);
            foreach($orphan->fetchAll() as $item){
                $log=!empty($item['invitation_id'])?campaignFindEmailLog($pdo,'migration_invitation_id',(int)$item['invitation_id']):null;$out=campaignEmailOutcome($log,false);
                $pdo->prepare('UPDATE migration_mail_items SET status=?,result=?,email_log_id=?,completed_at=NOW() WHERE id=?')->execute([$out['status'],'Worker interrupted. '.$out['reason'],$log['id']??null,(int)$item['id']]);
                if($out['status']==='sent' && !empty($item['invitation_id']))$pdo->prepare("UPDATE migration_invitations SET delivery_status=IF(delivery_status='cancelled','cancelled','sent'),sent_at=COALESCE(sent_at,NOW()) WHERE id=?")->execute([(int)$item['invitation_id']]);
            }
        }
        if($run['next_batch_at']>$now->format('Y-m-d H:i:s'))return $result;
        if((getSiteSettings($pdo)['campaign_live_sending_enabled']??'0')!=='1'){$result['blocked']='Global automatic sending is disabled.';return $result;}
        $actor=migrationMailValidateRun($pdo,$run);
        if($transport===null && ($problem=campaignSendingProblem($pdo,'onboarding'))!==''){
            $pdo->prepare("UPDATE migration_mail_runs SET status='paused',last_message=? WHERE id=?")->execute([$problem,$id]);$result['blocked']=$problem;return $result;
        }
        $pdo->prepare("UPDATE migration_mail_items SET status='uncertain',result='An earlier attempted row was reset to pending. Review history; no automatic retry.',completed_at=NOW() WHERE run_id=? AND status='pending' AND attempted_at IS NOT NULL")->execute([$id]);
        $pdo->prepare("UPDATE migration_mail_runs SET status='running',last_message=NULL WHERE id=?")->execute([$id]);
        $limit=migrationBatchSize($pdo);$stmt=$pdo->prepare("SELECT * FROM migration_mail_items WHERE run_id=? AND status='pending' ORDER BY id LIMIT {$limit}");$stmt->execute([$id]);
        foreach($stmt->fetchAll() as $item){
            if((getSiteSettings($pdo)['campaign_live_sending_enabled']??'0')!=='1')break;
            migrationMailValidateRun($pdo,$run); // Campaign-wide failure must escape the per-recipient handler.
            if($transport===null && ($problem=campaignSendingProblem($pdo,'onboarding'))!==''){$result['blocked']=$problem;break;}
            try{
                if(campaignOriginalAccepted($pdo,'onboarding',$id,$item)){
                    $pdo->prepare("UPDATE migration_mail_items SET status='skipped',result='The original delivery has acceptance evidence; retry suppressed.',completed_at=NOW() WHERE id=? AND status='pending'")->execute([(int)$item['id']]);$result['skipped']++;continue;
                }
                $state=migrationState($pdo,(int)$item['user_id']);
                if(!empty($state['completed_at']) || ($state['current_step']??'')==='declined'){
                    $pdo->prepare("UPDATE migration_mail_items SET status='skipped',result='Account already completed or declined onboarding.',completed_at=NOW() WHERE id=? AND status='pending'")->execute([(int)$item['id']]);$result['skipped']++;continue;
                }
                $latest=migrationLatestInvitation($pdo,(int)$item['user_id']);
                if($latest && $latest['delivery_status']==='cancelled')throw new RuntimeException('Invitation cancelled since preview.');
                if($item['operation']==='Resend' && (!$latest || $latest['revoked_at'] || auth_is_expired($latest['expires_at'])))throw new RuntimeException('Invitation expired or revoked since preview.');
                if(!hash_equals($item['recipient_snapshot'],migrationRecipientSnapshot($pdo,(int)$item['user_id'])))throw new RuntimeException('Recipient changed since preview. Review this account and its current email again.');
            }catch(PDOException $e){throw $e;}
            catch(RuntimeException $e){
                $pdo->prepare("UPDATE migration_mail_items SET status='needs_review',result=?,completed_at=NOW() WHERE id=? AND status='pending'")->execute([$e->getMessage(),(int)$item['id']]);$result['review']++;continue;
            }
            $claim=$pdo->prepare("UPDATE migration_mail_items SET status='sending',attempted_at=NOW() WHERE id=? AND status='pending' AND attempted_at IS NULL");$claim->execute([(int)$item['id']]);if($claim->rowCount()!==1)continue;
            $outcome=['status'=>'needs_review','scope'=>'recipient','reason'=>'Rejected before transport.'];
            try{
                $send=static function(array $u,array $p,int $iid,string $r)use($pdo,&$outcome,$transport,$item):bool{
                    return $transport!==null?(bool)$transport($u,$p,$iid,$r):migrationMailTransport($pdo,$u,$p,$iid,$r,$outcome);
                };
                migrationSendRecipient($pdo,(int)$run['campaign_revision'],(int)$item['user_id'],$send,$item['operation']==='Resend',$item['recipient_snapshot'],(string)$run['redirect_to'],$actor,(string)$run['environment_host'],$outcome,(int)$item['id']);
            }catch(PDOException $e){throw $e;}
            catch(Throwable $e){$outcome['reason']=$e->getMessage();}
            $status=$outcome['status'];if(!in_array($status,['sent','failed','uncertain','needs_review'],true))$status='uncertain';
            $pdo->prepare('UPDATE migration_mail_items SET status=?,result=?,email_log_id=?,invitation_id=?,completed_at=NOW() WHERE id=?')->execute([$status,$outcome['reason']??'Review delivery evidence.',$outcome['email_log_id']??null,$outcome['invitation_id']??null,(int)$item['id']]);
            $bucket=$status==='needs_review'?'review':$status;$result[$bucket]++;
            if(($outcome['scope']??'recipient')==='campaign' && $status==='failed'){$result['blocked']=$outcome['reason'];break;}
        }
        $counts=campaignDeliveryReport($pdo,'onboarding',$id)['counts'];
        if($result['blocked']!=='')$pdo->prepare("UPDATE migration_mail_runs SET status='paused',last_message=? WHERE id=?")->execute([$result['blocked'],$id]);
        elseif($counts['pending']===0)campaignComplete($pdo,'onboarding',$id);
        else $pdo->prepare("UPDATE migration_mail_runs SET status='queued',next_batch_at=?,last_message='Waiting for the next scheduler pass (at least one minute between batches).' WHERE id=?")->execute([emailCampaignLocalNow()->modify('+1 minute')->format('Y-m-d H:i:s'),$id]);
        return $result;
    }catch(Throwable $e){
        if(isset($run['id']))try{$pdo->prepare("UPDATE migration_mail_runs SET status='needs_review',last_message=? WHERE id=?")->execute([$e instanceof PDOException?'Campaign infrastructure failed. Review interrupted attempts before resuming.':$e->getMessage(),(int)$run['id']]);}catch(Throwable $ignored){}
        $result['blocked']='Migration campaign needs review.';return $result;
    }finally{emailCampaignUnlock($pdo,$lock);}
}
