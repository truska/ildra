<?php
declare(strict_types=1);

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
    if($installed)return;
    $sql=file_get_contents(__DIR__.'/migrations/2026-12-11-migration-mail-queue.sql');
    foreach(explode(';',$sql) as $statement) if(trim($statement)!=='') $pdo->exec($statement);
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

function migrationMailTransport(PDO $pdo, array $user, array $payload, int $iid, string $redirect): bool
{
    $settings=getSiteSettings($pdo);$emailSettings=getEmailSettings($pdo);
    $original=!empty($payload['original_email']);
    return send_logged_email($pdo,$user['email'],$original?$payload['subject']:subject_with_prefix($emailSettings,$payload['subject']),$original?$payload['html']:wrap_user_email_html($settings,$emailSettings,$payload['html']),$original?$payload['text']:wrap_user_email_text($settings,$emailSettings,$payload['text']),['kind'=>'account_migration','migration_invitation_id'=>$iid,'required_migration_redirect'=>$redirect]);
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
            if($run['status']!=='paused')throw new RuntimeException('Only a deliberately paused run can resume. Runs needing review must be cancelled and freshly previewed.');
            migrationMailValidateRun($pdo,$run);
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
    $result=['sent'=>0,'skipped'=>0,'blocked'=>''];
    if(!migrationMailQueueInstalled($pdo))return $result;
    $lock=emailCampaignLock($pdo,'migration_mail');if(!$lock)return $result+['busy'=>true];
    try {
        $run=migrationMailActiveRun($pdo);
        if(!$run || in_array($run['status'],['paused','needs_review'],true))return $result;
        $now=emailCampaignLocalNow();
        if($run['status']==='running') {
            $pdo->prepare("UPDATE migration_mail_runs SET status='needs_review',last_message='An earlier batch was interrupted. Review item results and Email history; attempted items are never automatically retried.' WHERE id=?")->execute([(int)$run['id']]);
            $result['blocked']='An earlier migration batch was interrupted.';return $result;
        }
        if($run['next_batch_at']>$now->format('Y-m-d H:i:s'))return $result;
        if((string)(getSiteSettings($pdo)['campaign_live_sending_enabled']??'0')!=='1') {
            $pdo->prepare("UPDATE migration_mail_runs SET last_message='Waiting: global automatic sending is disabled.' WHERE id=?")->execute([(int)$run['id']]);
            $result['blocked']='Global automatic sending is disabled.';return $result;
        }
        try {$actor=migrationMailValidateRun($pdo,$run);}catch(Throwable $e){
            $pdo->prepare("UPDATE migration_mail_runs SET status='needs_review',last_message=? WHERE id=?")->execute([$e instanceof PDOException?'Database check failed; review before continuing.':$e->getMessage(),(int)$run['id']]);
            $result['blocked']='Migration run needs review.';return $result;
        }
        $outstanding=$pdo->prepare("SELECT COUNT(*) FROM migration_mail_items WHERE run_id=? AND status IN ('sending','uncertain','failed')");$outstanding->execute([(int)$run['id']]);
        if((int)$outstanding->fetchColumn()>0) {
            $pdo->prepare("UPDATE migration_mail_runs SET status='needs_review',last_message='Previous attempted delivery needs review. No automatic retries.' WHERE id=?")->execute([(int)$run['id']]);
            $result['blocked']='Previous migration delivery needs review.';return $result;
        }
        $pdo->prepare("UPDATE migration_mail_runs SET status='running',last_message=NULL WHERE id=?")->execute([(int)$run['id']]);
        $limit=migrationBatchSize($pdo);
        $stmt=$pdo->prepare("SELECT * FROM migration_mail_items WHERE run_id=? AND status='pending' ORDER BY id LIMIT {$limit}");$stmt->execute([(int)$run['id']]);
        foreach($stmt->fetchAll() as $item) {
            if((string)(getSiteSettings($pdo)['campaign_live_sending_enabled']??'0')!=='1')break;
            // Revalidate each snapshot before reserving an attempt; changed records are skipped.
            try {
                migrationMailValidateRun($pdo,$run);
                $latest=migrationLatestInvitation($pdo,(int)$item['user_id']);
                if($latest && $latest['delivery_status']==='cancelled')throw new RuntimeException('Invitation cancelled since preview.');
                if($item['operation']==='Resend' && (!$latest || $latest['revoked_at'] || auth_is_expired($latest['expires_at'])))throw new RuntimeException('Invitation expired or revoked since preview.');
                if(!hash_equals($item['recipient_snapshot'],migrationRecipientSnapshot($pdo,(int)$item['user_id'])))throw new RuntimeException('Recipient changed since preview. Preview this account again if still needed.');
            } catch(PDOException $e) { throw $e; }
            catch(RuntimeException $e) {
                // Campaign/redirect changes must stop the whole run, not discard its remaining audience.
                migrationMailValidateRun($pdo,$run);
                $pdo->prepare("UPDATE migration_mail_items SET status='skipped',result=?,completed_at=? WHERE id=? AND status='pending'")->execute([$e->getMessage(),$now->format('Y-m-d H:i:s'),(int)$item['id']]);$result['skipped']++;continue;
            }
            $claim=$pdo->prepare("UPDATE migration_mail_items SET status='sending',attempted_at=? WHERE id=? AND status='pending'");$claim->execute([$now->format('Y-m-d H:i:s'),(int)$item['id']]);if($claim->rowCount()!==1)continue;
            try {
                $sent=migrationSendRecipient($pdo,(int)$run['campaign_revision'],(int)$item['user_id'],$transport??static fn(array $u,array $p,int $iid,string $r):bool=>migrationMailTransport($pdo,$u,$p,$iid,$r),$item['operation']==='Resend',$item['recipient_snapshot'],(string)$run['redirect_to'],$actor,(string)$run['environment_host']);
                $pdo->prepare('UPDATE migration_mail_items SET status=?,result=?,completed_at=? WHERE id=?')->execute([$sent?'sent':'failed',$sent?'Sent':'Delivery failed; review Email history.',$now->format('Y-m-d H:i:s'),(int)$item['id']]);
                if(!$sent) throw new RuntimeException('Delivery failed. Review Email history before preparing another run.');
                $result['sent']++;
            } catch(Throwable $e) {
                $pdo->prepare("UPDATE migration_mail_items SET status=IF(status='sending','uncertain',status),result=? WHERE id=?")->execute([$e instanceof PDOException?'Database error: delivery may be uncertain.':$e->getMessage(),(int)$item['id']]);
                throw $e;
            }
        }
        $stmt=$pdo->prepare("SELECT COUNT(*) FROM migration_mail_items WHERE run_id=? AND status='pending'");$stmt->execute([(int)$run['id']]);$remaining=(int)$stmt->fetchColumn();
        // The pause starts after the batch finishes; overlapping ticks cannot shorten it.
        $finished=emailCampaignLocalNow();
        $pdo->prepare('UPDATE migration_mail_runs SET status=?,next_batch_at=?,completed_at=?,last_message=? WHERE id=?')->execute([$remaining?'queued':'completed',$finished->modify('+1 minute')->format('Y-m-d H:i:s'),$remaining?null:$finished->format('Y-m-d H:i:s'),$remaining?'Waiting for the next scheduler pass (at least one minute between batches).':'All reviewed recipients processed.',(int)$run['id']]);
        return $result;
    } catch(Throwable $e) {
        if(isset($run['id']))$pdo->prepare("UPDATE migration_mail_runs SET status='needs_review',last_message=? WHERE id=?")->execute([$e instanceof PDOException?'Database failure. Review Email history and item results.':$e->getMessage(),(int)$run['id']]);
        $result['blocked']='Migration run needs review.';return $result;
    } finally {emailCampaignUnlock($pdo,$lock);}
}
