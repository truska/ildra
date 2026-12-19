<?php
declare(strict_types=1);

/** Shared reporting; claims are separate from recipient delivery and never reopen a run. */
function ensureCampaignReporting(PDO $pdo): void
{
    if($pdo->inTransaction())throw new RuntimeException('Prepare campaign reporting outside transactions.');
    foreach(['campaign_completions','campaign_delivery_reviews'] as $table){
        try{$pdo->query("SELECT id FROM `$table` LIMIT 0");}
        catch(PDOException $e){
            if($e->getCode()!=='42S02')throw $e;
            foreach(explode(';',file_get_contents(__DIR__.'/migrations/2026-12-19-campaign-completion.sql')) as $sql)if(trim($sql)!=='')$pdo->exec($sql);
            break;
        }
    }
}

function campaignSource(string $kind): array
{
    return match($kind){
        'campaign'=>['email_campaigns','email_campaign_recipients','campaign_id','error_message'],
        'onboarding'=>['migration_mail_runs','migration_mail_items','run_id','result'],
        default=>throw new RuntimeException('Unknown campaign type.'),
    };
}

function campaignDeliveryReport(PDO $pdo,string $kind,int $id): array
{
    [$table,$items,$foreign,$reason]=campaignSource($kind);
    $q=$pdo->prepare("SELECT * FROM `$table` WHERE id=?");$q->execute([$id]);$source=$q->fetch(PDO::FETCH_ASSOC);
    if(!$source)throw new RuntimeException('Campaign not found.');
    $q=$pdo->prepare("SELECT * FROM `$items` WHERE `$foreign`=? ORDER BY id");$q->execute([$id]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    $counts=['sent'=>0,'skipped'=>0,'failed'=>0,'uncertain'=>0,'review'=>0,'pending'=>0];$errors=[];
    foreach($rows as $row){
        $status=(string)$row['status'];
        $bucket=match($status){'sent'=>'sent','skipped','unsubscribed'=>'skipped','failed'=>'failed','uncertain','sending'=>'uncertain','needs_review'=>'review',default=>'pending'};
        $counts[$bucket]++;
        if(in_array($bucket,['failed','uncertain','review'],true) || ($bucket==='skipped' && !empty($row[$reason])))$errors[]=['id'=>(int)$row['id'],'email'=>$row['email'],'status'=>$status,'reason'=>$row[$reason]??'','email_log_id'=>(int)($row['email_log_id']??0)];
    }
    return ['source'=>$source,'rows'=>$rows,'counts'=>$counts,'errors'=>$errors];
}

function campaignReportPath(string $kind,int $id): string
{
    return '/admin/campaign_delivery_report.php?kind='.rawurlencode($kind).'&id='.$id;
}

/** Must follow the last recipient update; snapshot and terminal state commit together. */
function campaignComplete(PDO $pdo,string $kind,int $id): array
{
    [$table]=campaignSource($kind);$report=campaignDeliveryReport($pdo,$kind,$id);$c=$report['counts'];
    if($c['pending']>0)return $c;
    $status=$c['failed']+$c['uncertain']+$c['review']>0?'completed_with_errors':($kind==='campaign'?'sent':'completed');
    $payload=['kind'=>$kind,'source_id'=>$id,'name'=>$report['source']['name']??'Onboarding run #'.$id,'counts'=>$c,'errors'=>$report['errors'],'report_path'=>campaignReportPath($kind,$id)];
    $pdo->beginTransaction();
    try{
        if($kind==='campaign')$pdo->prepare("UPDATE email_campaigns SET status=?,sent_count=?,failed_count=?,completed_at=COALESCE(completed_at,NOW()) WHERE id=?")->execute([$status,$c['sent'],$c['failed'],$id]);
        else $pdo->prepare('UPDATE migration_mail_runs SET status=?,completed_at=COALESCE(completed_at,NOW()),last_message=? WHERE id=?')->execute([$status,'All recipients processed. Review the completion report for individual problems.',$id]);
        $pdo->prepare('INSERT IGNORE INTO campaign_completions(source_kind,source_id,payload_json) VALUES(?,?,?)')->execute([$kind,$id,json_encode($payload,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE)]);
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    return $c;
}

function campaignSendingProblem(PDO $pdo,string $kind): string
{
    try{emailCampaignBaseUrl(getSiteSettings($pdo));}catch(RuntimeException $e){return 'Campaign public URL is invalid: '.$e->getMessage();}
    $settings=getEmailSettings($pdo);$system=emailDeliverySystem($settings,['kind'=>$kind==='onboarding'?'account_migration':($kind==='summary'?'campaign_completion':'campaign')]);
    if(($settings['email_enabled']??'0')!=='1')return 'Email sending is disabled.';
    if(!in_array($system,['truska','ses'],true))return 'The sending system is invalid.';
    if($system==='ses'){
        $settings=emailSesSettings($settings);
        if(!emailSesReady($settings))return 'Amazon SES sending configuration is incomplete.';
    }
    if(!filter_var($settings['email_from_email']??'',FILTER_VALIDATE_EMAIL))return 'The sending address is not configured.';
    if(($settings['email_provider']??'smtp')==='smtp' && (empty($settings['email_smtp_host']) || (int)($settings['email_smtp_port']??0)<1))return 'SMTP configuration is incomplete.';
    if(($settings['email_test_redirect_enabled']??'0')==='1' && !filter_var($settings['email_test_redirect_to']??'',FILTER_VALIDATE_EMAIL))return 'The testing redirect is invalid.';
    return '';
}

function campaignEmailOutcome(?array $log,bool $ok): array
{
    if(!$log)return ['status'=>$ok?'sent':'uncertain','reason'=>$ok?'Accepted by transport.':'No definite transport result was recorded.'];
    $meta=json_decode((string)($log['meta_json']??''),true)?:[];
    if($ok || in_array($log['status'],['sent','bounced'],true))return ['status'=>'sent','reason'=>'Accepted by transport.'];
    return ['status'=>!empty($meta['submission_uncertain']) || $log['status']==='queued'?'uncertain':'failed','reason'=>(string)($log['error_message']??'Rejected before acceptance.')];
}

function campaignHasAcceptance(PDO $pdo,?array $log): bool
{
    if(!$log)return false;
    $meta=json_decode((string)($log['meta_json']??''),true)?:[];
    if(in_array($log['status'],['sent','bounced'],true) || !empty($meta['provider_message_id']) || preg_match('/^250[ -]/',(string)($meta['smtp_response']??'')))return true;
    $q=$pdo->prepare("SELECT email_log_id FROM email_delivery_transport WHERE email_log_id=? AND (provider_message_id IS NOT NULL OR smtp_response LIKE '250%') LIMIT 1");$q->execute([(int)$log['id']]);if($q->fetchColumn())return true;
    $q=$pdo->prepare("SELECT id FROM email_delivery_events WHERE email_log_id=? AND event_type IN ('accepted','delivered','delayed','bounced','invalid','complaint') LIMIT 1");$q->execute([(int)$log['id']]);return (bool)$q->fetchColumn();
}

function campaignFindEmailLog(PDO $pdo,string $key,int $value): ?array
{
    if(!in_array($key,['campaign_recipient_id','migration_invitation_id','campaign_completion_id'],true))throw new RuntimeException('Invalid mail reference.');
    $q=$pdo->prepare("SELECT * FROM email_log WHERE CASE WHEN JSON_VALID(meta_json) THEN JSON_UNQUOTE(JSON_EXTRACT(meta_json,'$.{$key}')) ELSE NULL END=? ORDER BY id DESC LIMIT 1");$q->execute([(string)$value]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

/** Independent dispatcher, called by cron only. Admin GET/report views never send. */
function processCampaignCompletionNotifications(PDO $pdo,?callable $sender=null): void
{
    ensureCampaignReporting($pdo);$lock=emailCampaignLock($pdo,'campaign_completion_notifications');if(!$lock)return;
    try{
        foreach($pdo->query("SELECT id FROM campaign_completions WHERE notification_status='sending'")->fetchAll(PDO::FETCH_COLUMN) as $interrupted){
            $log=campaignFindEmailLog($pdo,'campaign_completion_id',(int)$interrupted);$out=campaignEmailOutcome($log,false);
            $pdo->prepare('UPDATE campaign_completions SET notification_status=?,notification_error=?,email_log_id=? WHERE id=?')->execute([$out['status'],$out['status']==='sent'?null:'Notification worker interrupted. '.$out['reason'],$log['id']??null,(int)$interrupted]);
        }
        $rows=$pdo->query("SELECT * FROM campaign_completions WHERE notification_status='pending' ORDER BY id LIMIT 20")->fetchAll();
        foreach($rows as $row){
            $id=(int)$row['id'];
            if((int)$row['notification_attempts']>0){
                $prior=campaignFindEmailLog($pdo,'campaign_completion_id',$id);
                if(campaignHasAcceptance($pdo,$prior)){
                    $pdo->prepare("UPDATE campaign_completions SET notification_status='sent',notification_error=NULL,email_log_id=?,notified_at=COALESCE(notified_at,NOW()) WHERE id=? AND notification_status='pending'")->execute([$prior['id'],$id]);continue;
                }
            }
            $claim=$pdo->prepare("UPDATE campaign_completions SET notification_status='sending',notification_attempts=notification_attempts+1 WHERE id=? AND notification_status='pending'");$claim->execute([$id]);if($claim->rowCount()!==1)continue;
            $entered=false;
            try{
                $settings=getEmailSettings($pdo);$manager=trim((string)($settings['email_manager_email']??''));
                if($manager==='')$manager=trim((string)($settings['email_cc_default']??'')); // Legacy Manager email mapping.
                if(!filter_var($manager,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Configure a single Manager email in Email settings.');
                $problem=$sender===null?campaignSendingProblem($pdo,'summary'):'';if($problem!=='')throw new RuntimeException($problem);
                $p=json_decode($row['payload_json'],true,512,JSON_THROW_ON_ERROR);$base=emailCampaignBaseUrl(getSiteSettings($pdo));$url=$base.$p['report_path'];
                $lines=[$p['name'], 'Sent: '.$p['counts']['sent'].'; Skipped: '.$p['counts']['skipped'].'; Failed: '.$p['counts']['failed'].'; Uncertain: '.$p['counts']['uncertain'].'; Needs review: '.$p['counts']['review']];
                foreach($p['errors'] as $error)$lines[]=$error['email'].' — '.$error['status'].': '.$error['reason'].($error['email_log_id']?' ('.$base.'/admin/email_view.php?id='.$error['email_log_id'].')':'');
                $lines[]='Campaign report: '.$url;$text=implode("\n",$lines);$subject='Campaign completed'.($p['counts']['failed']+$p['counts']['uncertain']+$p['counts']['review']?' with errors':'').': '.$p['name'];
                $entered=true;$outcome=null;
                if($sender!==null){$mock=$sender($manager,$subject,nl2br(h($text)),$text,['kind'=>'campaign_completion','campaign_completion_id'=>$id]);$outcome=is_array($mock)?$mock:['status'=>$mock?'sent':'failed','reason'=>$mock?'Accepted.':'Rejected before acceptance.'];$ok=$outcome['status']==='sent';}
                else $ok=send_logged_email($pdo,$manager,$subject,wrap_user_email_html(getSiteSettings($pdo),$settings,nl2br(h($text)).'<p><a href="'.h($url).'">Open campaign report</a></p>'),$text,['kind'=>'campaign_completion','campaign_completion_id'=>$id,'suppress_default_copies'=>true],[],[],$outcome);
                $log=campaignFindEmailLog($pdo,'campaign_completion_id',$id);$result=$outcome??campaignEmailOutcome($log,$ok);
                $status=$result['status']==='sent'?'sent':($result['status']==='uncertain'?'uncertain':'failed');
                $pdo->prepare('UPDATE campaign_completions SET notification_status=?,notification_error=?,email_log_id=?,notified_at=IF(?=1,NOW(),NULL) WHERE id=?')->execute([$status,$status==='sent'?null:($result['reason']??'Notification failed.'),$log['id']??null,$status==='sent'?1:0,$id]);
            }catch(Throwable $e){
                $pdo->prepare('UPDATE campaign_completions SET notification_status=?,notification_error=? WHERE id=?')->execute([$entered?'uncertain':'failed',$e instanceof PDOException?'Notification result needs review after a database failure.':$e->getMessage(),$id]);
            }
        }
    }finally{emailCampaignUnlock($pdo,$lock);}
}

function ensureCampaignOutcomeSchema(PDO $pdo,string $kind): void
{
    ensureCampaignReporting($pdo);
    if($kind==='campaign'){
        if(!$pdo->query("SHOW COLUMNS FROM email_campaigns LIKE 'last_error'")->fetch())$pdo->exec('ALTER TABLE email_campaigns ADD COLUMN last_error TEXT NULL');
        $c=$pdo->query("SHOW COLUMNS FROM email_campaigns LIKE 'status'")->fetch();
        if(!str_contains($c['Type'],'completed_with_errors'))$pdo->exec("ALTER TABLE email_campaigns MODIFY status ENUM('draft','scheduled','sending','sent','paused','cancelled','failed','completed_with_errors') NOT NULL DEFAULT 'draft'");
        $c=$pdo->query("SHOW COLUMNS FROM email_campaign_recipients LIKE 'status'")->fetch();
        if(!str_contains($c['Type'],'uncertain'))$pdo->exec("ALTER TABLE email_campaign_recipients MODIFY status ENUM('pending','sending','sent','failed','skipped','unsubscribed','uncertain','needs_review') NOT NULL DEFAULT 'pending'");
    }else{
        $c=$pdo->query("SHOW COLUMNS FROM migration_mail_runs LIKE 'status'")->fetch();
        if($c['Type']==='varchar(20)')$pdo->exec("ALTER TABLE migration_mail_runs MODIFY status VARCHAR(32) NOT NULL DEFAULT 'queued'");
        foreach(['email_log_id'=>'INT UNSIGNED NULL','invitation_id'=>'BIGINT UNSIGNED NULL'] as $col=>$type){
            if(!$pdo->query("SHOW COLUMNS FROM migration_mail_items LIKE '$col'")->fetch())$pdo->exec("ALTER TABLE migration_mail_items ADD COLUMN $col $type");
        }
    }
    [$source,$items]=campaignSource($kind);
    foreach([$source,$items,'campaign_completions','campaign_delivery_reviews'] as $table){
        $schema=$pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];
        if(!preg_match('/ENGINE=InnoDB\b/i',$schema))throw new RuntimeException('Campaign reporting requires InnoDB: '.$table);
    }
}

function campaignReportAllowed(array $actor,string $kind): bool
{
    return (int)($actor['id']??0)>0 && in_array(strtolower((string)($actor['role']??'')),$kind==='onboarding'?['developer','superadmin']:['developer','superadmin','admin','manager'],true);
}

function campaignReviewLog(PDO $pdo,string $kind,int $id,?int $recipient,array $actor,string $action,string $reason,array $detail=[]): void
{
    $pdo->prepare('INSERT INTO campaign_delivery_reviews(source_kind,source_id,recipient_id,actor_user_id,action,reason,detail_json) VALUES(?,?,?,?,?,?,?)')->execute([$kind,$id,$recipient,(int)$actor['id'],$action,$reason,json_encode($detail,JSON_THROW_ON_ERROR)]);
}

function campaignResolveDelivery(PDO $pdo,string $kind,int $id,int $recipient,array $actor,bool $accepted,string $reason): void
{
    if(!campaignReportAllowed($actor,$kind) || strlen(trim($reason))<10)throw new RuntimeException('Record the delivery evidence reviewed (at least 10 characters).');
    [$table,$items,$foreign,$reasonColumn]=campaignSource($kind);$lock=emailCampaignLock($pdo,$kind==='onboarding'?'migration_mail':'campaign:'.$id);if(!$lock)throw new RuntimeException('The campaign worker is running; try again later.');
    try{
        $pdo->beginTransaction();$q=$pdo->prepare("SELECT * FROM `$items` WHERE id=? AND `$foreign`=? FOR UPDATE");$q->execute([$recipient,$id]);$row=$q->fetch();
        if(!$row || !in_array($row['status'],['uncertain','failed','needs_review'],true))throw new RuntimeException('Only unresolved recipients can be reviewed.');
        $log=null;if(!empty($row['email_log_id'])){$q=$pdo->prepare('SELECT * FROM email_log WHERE id=?');$q->execute([$row['email_log_id']]);$log=$q->fetch()?:null;}
        if(!$accepted && campaignHasAcceptance($pdo,$log))throw new RuntimeException('Email history records transport acceptance. Do not retry this delivery.');
        if($kind==='onboarding' && !empty($row['invitation_id'])){
            $q=$pdo->prepare('SELECT * FROM migration_invitations WHERE id=? AND user_id=? FOR UPDATE');$q->execute([$row['invitation_id'],$row['user_id']]);$inv=$q->fetch();
            if(!$inv || $inv['email']!==$row['email'])throw new RuntimeException('The linked invitation needs manual review.');
            if(!$accepted && ($inv['sent_at'] || $inv['used_at']))throw new RuntimeException('This invitation was accepted or used; it cannot be retried.');
            if($accepted)$pdo->prepare("UPDATE migration_invitations SET delivery_status='sent',sent_at=COALESCE(sent_at,NOW()) WHERE id=?")->execute([$inv['id']]);
            else $pdo->prepare("UPDATE migration_invitations SET delivery_status='failed',revoked_at=COALESCE(revoked_at,NOW()) WHERE id=?")->execute([$inv['id']]);
        }
        $sql="UPDATE `$items` SET status=?,`$reasonColumn`=?".($kind==='campaign'?',sent_at=IF(?=1,COALESCE(sent_at,NOW()),sent_at)':'')." WHERE id=?";
        $args=[$accepted?'sent':'failed',($accepted?'Reviewed: accepted. ':'Reviewed: definitely not accepted. ').trim($reason)];if($kind==='campaign')$args[]=$accepted?1:0;$args[]=$recipient;$pdo->prepare($sql)->execute($args);
        campaignReviewLog($pdo,$kind,$id,$recipient,$actor,$accepted?'confirm_accepted':'confirm_not_accepted',$reason,['previous_status'=>$row['status'],'email_log_id'=>$row['email_log_id']??null]);
        $updated=campaignDeliveryReport($pdo,$kind,$id);$totals=$updated['counts'];
        if($kind==='campaign')$pdo->prepare('UPDATE email_campaigns SET sent_count=?,failed_count=? WHERE id=?')->execute([$totals['sent'],$totals['failed'],$id]);
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}finally{emailCampaignUnlock($pdo,$lock);}
}

/** Preview current recipients, never trust posted email addresses or reuse onboarding payloads. */
function campaignRetryPreview(PDO $pdo,string $kind,int $id,array $ids,array $actor): array
{
    if(!campaignReportAllowed($actor,$kind))throw new RuntimeException('Permission denied.');
    $report=campaignDeliveryReport($pdo,$kind,$id);
    if(!in_array($report['source']['status'],['sent','completed','completed_with_errors'],true))throw new RuntimeException('Finish or resume the original campaign before preparing a retry.');
    $selected=array_fill_keys(array_map('intval',$ids),true);if(!$selected)throw new RuntimeException('Select unresolved recipients to review.');$rows=[];$expected=[];$users=[];
    foreach($report['rows'] as $row){
        if(!isset($selected[(int)$row['id']]))continue;unset($selected[(int)$row['id']]);
        if(!in_array($row['status'],['failed','needs_review'],true))throw new RuntimeException('Successful, skipped and uncertain deliveries cannot be retried. Resolve uncertainty using evidence first.');
        $log=null;if(!empty($row['email_log_id'])){$q=$pdo->prepare('SELECT * FROM email_log WHERE id=?');$q->execute([$row['email_log_id']]);$log=$q->fetch()?:null;}
        if(campaignHasAcceptance($pdo,$log))throw new RuntimeException('Transport/provider acceptance is recorded. Resolve this row as accepted; do not retry it.');
        $expected[(int)$row['id']]=hash('sha256',json_encode($row,JSON_THROW_ON_ERROR));
        if($kind==='onboarding'){$users[]=(int)$row['user_id'];continue;}
        $merge=json_decode($row['merge_json'],true,512,JSON_THROW_ON_ERROR);$source=($merge['_address_source']??'account')==='person'?'people':'users';$subject=$source==='people'?(int)$row['person_id']:(int)$row['user_id'];
        $q=$pdo->prepare("SELECT * FROM `$source` WHERE id=? AND is_archived=0");$q->execute([$subject]);$current=$q->fetch();
        if(!$current || ($source==='people' && (int)$current['owner_user_id']!==(int)$row['user_id']))throw new RuntimeException('A recipient account or Person needs manual review.');
        $email=strtolower(trim((string)$current['email']));if(!filter_var($email,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Fix the recipient email before preparing a retry.');
        $merge=array_replace($merge,['email'=>$email,'first_name'=>$current['first_name'],'last_name'=>$current['last_name'],'full_name'=>trim($current['first_name'].' '.$current['last_name'])]);
        $row['previous_email']=$row['email'];$row['email']=$email;$row['email_normalized']=$email;$row['first_name']=$current['first_name'];$row['last_name']=$current['last_name'];$row['merge_json']=json_encode($merge,JSON_THROW_ON_ERROR);$rows[]=$row;
    }
    if($selected)throw new RuntimeException('Some selected recipients no longer exist.');
    if($kind==='onboarding'){
        migrationAuthorizeAdmin($pdo,$actor);$rows=migrationPreviewRecipients($pdo,'selected',$users,false,0,true);
    }
    return ['kind'=>$kind,'source_id'=>$id,'source'=>$report['source'],'source_stamp'=>hash('sha256',json_encode($report['source'],JSON_THROW_ON_ERROR)),'expected'=>$expected,'rows'=>$rows,'actor_id'=>(int)$actor['id'],'time'=>time(),'token'=>bin2hex(random_bytes(24)),'revision'=>$kind==='onboarding'?(int)migrationCampaign($pdo)['revision']:null,'redirect'=>$kind==='onboarding'?migrationRequiredRedirect($pdo):null];
}

function campaignQueueReviewedRetry(PDO $pdo,array $preview,array $actor,string $token,string $reason): array
{
    $kind=$preview['kind']??'';$id=(int)($preview['source_id']??0);
    if(!campaignReportAllowed($actor,$kind) || (int)($preview['actor_id']??0)!==(int)$actor['id'] || time()-(int)($preview['time']??0)>900 || !hash_equals((string)($preview['token']??''),$token) || strlen(trim($reason))<10)throw new RuntimeException('Preview expired or review evidence missing. Preview again.');
    $lock=emailCampaignLock($pdo,'retry:'.$kind.':'.$id);if(!$lock)throw new RuntimeException('Another retry is being prepared.');
    $sourceLock=emailCampaignLock($pdo,$kind==='onboarding'?'migration_mail':'campaign:'.$id);
    if(!$sourceLock){emailCampaignUnlock($pdo,$lock);throw new RuntimeException('The source campaign is busy.');}
    try{
        $fresh=campaignRetryPreview($pdo,$kind,$id,array_keys($preview['expected']),$actor);
        foreach(['source_stamp','expected','rows','revision','redirect'] as $key)if($fresh[$key]!==$preview[$key])throw new RuntimeException('Campaign or recipient details changed. Preview the retry again.');
        // One committed review per original recipient prevents duplicate retry batches across tabs/restarts.
        foreach(array_keys($preview['expected']) as $recipient){$q=$pdo->prepare("SELECT id FROM campaign_delivery_reviews WHERE source_kind=? AND source_id=? AND recipient_id=? AND action='queue_retry' LIMIT 1");$q->execute([$kind,$id,$recipient]);if($q->fetchColumn())throw new RuntimeException('A retry was already queued for a selected recipient. Review that retry campaign instead.');}
        if($kind==='onboarding'){
            $migration=['actor_id'=>(int)$actor['id'],'time'=>time(),'recipients'=>$fresh['rows'],'revision'=>$fresh['revision'],'redirect'=>$fresh['redirect'],'token'=>$token,'retry_origin'=>['id'=>$id,'recipients'=>array_keys($preview['expected']),'reason'=>$reason]];
            // Queue creation writes the retry audit links in the same transaction.
            $newId=migrationMailEnqueue($pdo,$actor,$migration,$token);
            return ['kind'=>$kind,'id'=>$newId];
        }
        $c=$preview['source'];
        $pdo->beginTransaction();
        try{
            $cols=['name','campaign_type','category','template_id','audience_preset','event_id','membership_year','renderer_key','intro_html','outro_html','address_strategy','subject_template','html_template','text_template','batch_size'];$values=[];
            foreach($cols as $col)$values[]=$col==='name'?mb_substr($c['name'].' — reviewed retry',0,180):($col==='campaign_type'?'reviewed_retry':$c[$col]);
            $q=$pdo->prepare('INSERT INTO email_campaigns('.implode(',',$cols).",status,live_send_approved,created_by_user_id,approved_by_user_id,approved_at,recipient_count) VALUES(".implode(',',array_fill(0,count($cols),'?')).",'scheduled',1,?,?,NOW(),?)");$q->execute(array_merge($values,[(int)$actor['id'],(int)$actor['id'],count($fresh['rows'])]));$newId=(int)$pdo->lastInsertId();
            $insert=$pdo->prepare('INSERT INTO email_campaign_recipients(campaign_id,user_id,person_id,email,email_normalized,first_name,last_name,merge_json,tracking_token,unsubscribe_token) VALUES(?,?,?,?,?,?,?,?,?,?)');
            foreach($fresh['rows'] as $row)$insert->execute([$newId,$row['user_id'],$row['person_id'],$row['email'],$row['email_normalized'],$row['first_name'],$row['last_name'],$row['merge_json'],bin2hex(random_bytes(20)),bin2hex(random_bytes(20))]);
            foreach(array_keys($preview['expected']) as $recipient)campaignReviewLog($pdo,$kind,$id,$recipient,$actor,'queue_retry',$reason,['retry_id'=>$newId]);
            $pdo->commit();return ['kind'=>$kind,'id'=>$newId];
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }finally{emailCampaignUnlock($pdo,$sourceLock);emailCampaignUnlock($pdo,$lock);}
}

function campaignRetryNotification(PDO $pdo,int $completion,array $actor,string $reason,bool $confirmedNotAccepted): void
{
    $q=$pdo->prepare('SELECT * FROM campaign_completions WHERE id=?');$q->execute([$completion]);$row=$q->fetch();
    if(!$row || !campaignReportAllowed($actor,$row['source_kind']) || strlen(trim($reason))<10)throw new RuntimeException('Review permission and evidence are required.');
    $lock=emailCampaignLock($pdo,'campaign_completion_notifications');if(!$lock)throw new RuntimeException('Notification worker busy.');
    try{
        $pdo->beginTransaction();$q=$pdo->prepare('SELECT * FROM campaign_completions WHERE id=? FOR UPDATE');$q->execute([$completion]);$row=$q->fetch();
        if(!in_array($row['notification_status'],['failed','uncertain'],true) || ($row['notification_status']==='uncertain' && !$confirmedNotAccepted))throw new RuntimeException('Resolve uncertain notification acceptance before retrying. Sent notifications cannot be resent.');
        $log=campaignFindEmailLog($pdo,'campaign_completion_id',$completion);
        if(campaignHasAcceptance($pdo,$log))throw new RuntimeException('Transport acceptance is recorded. This notification must not be retried.');
        $pdo->prepare("UPDATE campaign_completions SET notification_status='pending',notification_error=NULL WHERE id=?")->execute([$completion]);
        campaignReviewLog($pdo,$row['source_kind'],(int)$row['source_id'],null,$actor,'retry_notification',$reason);$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}finally{emailCampaignUnlock($pdo,$lock);}
}

function campaignStatusLabel(string $status): string
{
    return match($status){'completed_with_errors'=>'Completed with errors','sent','completed'=>'Completed','needs_review'=>'Needs review',default=>ucfirst(str_replace('_',' ',$status))};
}

function campaignResumeRemaining(PDO $pdo,int $id,array $actor,string $stamp): void
{
    if(!campaignReportAllowed($actor,'campaign'))throw new RuntimeException('Permission denied.');
    $lock=emailCampaignLock($pdo,'campaign:'.$id);if(!$lock)throw new RuntimeException('Campaign worker busy.');
    try{
        $report=campaignDeliveryReport($pdo,'campaign',$id);$c=$report['source'];
        if($c['status']!=='paused' || !$report['counts']['pending'] || !hash_equals(hash('sha256',json_encode($c,JSON_THROW_ON_ERROR)),$stamp))throw new RuntimeException('The paused campaign changed; refresh and review it again.');
        if(($c['campaign_type']??'')==='weekly_ride_notice' && !in_array($actor['role'],['developer','superadmin','admin'],true))throw new RuntimeException('Administrator approval is required for weekly notices.');
        if((getSiteSettings($pdo)['campaign_live_sending_enabled']??'0')!=='1')throw new RuntimeException('Enable global campaign sending before resuming.');
        $problem=campaignSendingProblem($pdo,'campaign');if($problem!=='')throw new RuntimeException($problem);
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE email_campaigns SET status=IF(started_at IS NULL,'scheduled','sending'),live_send_approved=1,approved_by_user_id=?,approved_at=NOW(),last_error=NULL WHERE id=? AND status='paused'")->execute([(int)$actor['id'],$id]);
        campaignReviewLog($pdo,'campaign',$id,null,$actor,'resume_remaining','Reviewed campaign-wide sending problem and reapproved only pending recipients.');$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}finally{emailCampaignUnlock($pdo,$lock);}
}

/** Recheck parent evidence immediately before attempting an explicitly reviewed retry. */
function campaignOriginalAccepted(PDO $pdo,string $kind,int $retryId,array $recipient): bool
{
    [, $items,$foreign]=campaignSource($kind);
    $sql="SELECT original.* FROM campaign_delivery_reviews review JOIN `$items` original ON original.id=review.recipient_id AND original.`$foreign`=review.source_id
        WHERE review.source_kind=? AND review.action='queue_retry' AND JSON_VALID(review.detail_json)
        AND JSON_UNQUOTE(JSON_EXTRACT(review.detail_json,'$.retry_id'))=? AND original.user_id=?";
    $args=[$kind,(string)$retryId,(int)($recipient['user_id']??0)];
    if($kind==='campaign'){$sql.=' AND COALESCE(original.person_id,0)=?';$args[]=(int)($recipient['person_id']??0);}
    $q=$pdo->prepare($sql);$q->execute($args);
    foreach($q->fetchAll() as $original){
        if($original['status']==='sent')return true;
        if(!empty($original['email_log_id'])){$s=$pdo->prepare('SELECT * FROM email_log WHERE id=?');$s->execute([$original['email_log_id']]);if(campaignHasAcceptance($pdo,$s->fetch()?:null))return true;}
    }
    return false;
}

function campaignConfirmNotification(PDO $pdo,int $completion,array $actor,string $reason): void
{
    if(strlen(trim($reason))<10)throw new RuntimeException('Record the provider evidence for acceptance.');
    $lock=emailCampaignLock($pdo,'campaign_completion_notifications');if(!$lock)throw new RuntimeException('Notification worker busy.');
    try{
        $pdo->beginTransaction();$q=$pdo->prepare('SELECT * FROM campaign_completions WHERE id=? FOR UPDATE');$q->execute([$completion]);$row=$q->fetch();
        if(!$row || !campaignReportAllowed($actor,$row['source_kind']) || !in_array($row['notification_status'],['failed','uncertain'],true))throw new RuntimeException('Only unresolved notifications can be reviewed.');
        $log=campaignFindEmailLog($pdo,'campaign_completion_id',$completion);
        $pdo->prepare("UPDATE campaign_completions SET notification_status='sent',notification_error=NULL,email_log_id=COALESCE(email_log_id,?),notified_at=COALESCE(notified_at,NOW()) WHERE id=?")->execute([$log['id']??null,$completion]);
        campaignReviewLog($pdo,$row['source_kind'],(int)$row['source_id'],null,$actor,'confirm_notification_accepted',$reason);$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}finally{emailCampaignUnlock($pdo,$lock);}
}
