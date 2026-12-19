<?php
declare(strict_types=1);
namespace {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
    require_once dirname(__DIR__,2).'/app_config.php';
    require_once dirname(__DIR__,2).'/db.php';
    require_once dirname(__DIR__,2).'/helpers.php';
}
namespace WeeklyFixture {
    use PDO;
    use DateTimeImmutable;
    use DateTimeZone;
    use RuntimeException;
    use Throwable;
    final class State {
        public static array $settings = ['campaign_live_sending_enabled'=>'1','campaign_default_batch_size'=>'25','campaign_public_base_url'=>'https://example.invalid'];
        public static string $now = '2026-12-11 12:00:00';
        public static int $deliveries = 0;
        public static bool $fail = false;
        public static bool $crash = false;
    }
    function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
    function reject(callable $fn, string $message): void { try { $fn(); } catch (RuntimeException $e) { return; } throw new RuntimeException($message); }
    function ensureEmailCampaignTables(?PDO $pdo): void {}
    function ensureMembershipTables(?PDO $pdo): void {}
    function ensure_bookings_tables(?PDO $pdo): void {}
    function getSiteSettings(?PDO $pdo): array { return State::$settings; }
    function getEmailSettings(?PDO $pdo): array { return ['email_enabled'=>'1','email_provider'=>'php_mail','email_delivery_default'=>'truska','email_from_email'=>'sender@example.invalid']; }
    function emailDeliverySystem($settings,$meta):string{return 'truska';}
    function emailCampaignLocalNow(): DateTimeImmutable { return new DateTimeImmutable(State::$now, new DateTimeZone('Europe/London')); }
    function subject_with_prefix(array $settings, string $subject): string { return $subject; }
    function wrap_user_email_html(array $site, array $settings, string $html, string $footer): string { return $html.$footer; }
    function wrap_user_email_text(array $site, array $settings, string $text, string $footer): string { return $text.$footer; }
    function send_logged_email(PDO $pdo, string $email, string $subject, string $html, string $text, array $meta,array $attachments=[],array $cc=[],?array &$outcome=null): bool {
        check(str_ends_with($email,'@example.invalid'), 'Non-fixture recipient');
        check(str_contains($html,'email_unsubscribe.php?t='), 'Unsubscribe link missing');
        check((int)$pdo->query("SELECT COUNT(*) FROM email_campaign_recipients WHERE id=".(int)$meta['campaign_recipient_id']." AND status='sending' AND attempt_count=1")->fetchColumn()===1,'Transport ran without durable claim');
        State::$deliveries++;
        if (State::$crash) throw new RuntimeException('Simulated ambiguous SMTP outcome');
        $stmt=$pdo->prepare("INSERT INTO email_log(status,to_email,subject,body_html,body_text,meta_json) VALUES(?,?,?,?,?,?)");
        $stmt->execute([State::$fail?'failed':'sent',$email,$subject,$html,$text,json_encode($meta)]);
        $outcome=['status'=>State::$fail?'failed':'sent','scope'=>'recipient','reason'=>State::$fail?'Simulated rejection.':'Accepted.','email_log_id'=>(int)$pdo->lastInsertId()];
        return !State::$fail;
    }
    $reporting=file_get_contents(dirname(__DIR__,2).'/campaign_reporting.php');
    preg_match_all('/^function (\w+)\(/m',$reporting,$functions,PREG_OFFSET_CAPTURE);
    foreach($functions[1] as $i=>$name){$start=$functions[0][$i][1];$end=$functions[0][$i+1][1]??strlen($reporting);eval('namespace WeeklyFixture; use \\PDO; use \\PDOException; use \\RuntimeException; use \\Throwable; '.str_replace('__DIR__',var_export(dirname(__DIR__,2),true),substr($reporting,$start,$end-$start)));}
    $source=file_get_contents(dirname(__DIR__,2).'/email_campaigns.php');
    preg_match_all('/^function (\w+)\(/m',$source,$matches,PREG_OFFSET_CAPTURE);
    foreach ($matches[1] as $i=>$match) {
        if (in_array($match[0],['ensureEmailCampaignTables','emailCampaignLocalNow'],true)) continue;
        $start=$matches[0][$i][1];
        $end=$matches[0][$i+1][1]??strlen($source);
        eval('namespace WeeklyFixture; use \\PDO; use \\DateTimeImmutable; use \\DateTimeZone; use \\RuntimeException; use \\Throwable; '.substr($source,$start,$end-$start));
    }
    $alerts=[];$pdo=\createPdo(\loadAppConfig(),$alerts);check($pdo instanceof PDO,'Database unavailable');
    $tables=['email_campaigns','email_campaign_templates','email_campaign_recipients','email_log','users','people','membership_purchases','membership_types','events'];
    foreach ($tables as $table) {
        $pdo->exec("CREATE TEMPORARY TABLE weekly_fixture_schema LIKE `$table`");
        $pdo->exec("CREATE TEMPORARY TABLE `$table` LIKE weekly_fixture_schema");
        $pdo->exec('DROP TEMPORARY TABLE weekly_fixture_schema');
        check(str_contains($pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1],'CREATE TEMPORARY TABLE'),'Fixture isolation failed');
    }
    foreach(explode(';',file_get_contents(dirname(__DIR__,2).'/migrations/2026-12-19-campaign-completion.sql')) as $sql)if(trim($sql)!=='')$pdo->exec(str_replace('CREATE TABLE IF NOT EXISTS','CREATE TEMPORARY TABLE IF NOT EXISTS',$sql));
    ensureCampaignOutcomeSchema($pdo,'campaign');
    $pdo->exec("INSERT INTO email_campaign_templates(id,template_key,name,category,renderer_key,audience_preset,subject_template,html_template,text_template,is_active) VALUES(1,'weekly_ride_notice','Weekly Ride Notice','ride_notice','weekly_ride_notice','all_users','Weekly {{current_date}}','{{weekly_intro}}','{{weekly_intro_text}}',1)");
    $pdo->exec("INSERT INTO users(id,email,password_hash,role_id,first_name,last_name,ride_notice_opt_in) VALUES(1,'one@example.invalid','fixture',1,'First','Rider',1),(2,'two@example.invalid','fixture',1,'Second','Rider',1),(3,'no-consent@example.invalid','fixture',1,'No','Consent',0)");
    function campaign(PDO $pdo, int $id): array { return $pdo->query('SELECT * FROM email_campaigns WHERE id='.$id)->fetch()?:[]; }
    function firstId(PDO $pdo): int { return (int)$pdo->query('SELECT MIN(id) FROM email_campaigns')->fetchColumn(); }
    function resetOccurrence(PDO $pdo): int {
        $pdo->exec('DELETE FROM email_campaign_recipients');$pdo->exec('DELETE FROM email_log');$pdo->exec('DELETE FROM email_campaigns');
        $pdo->exec('UPDATE email_campaign_templates SET is_active=1');
        State::$settings['campaign_live_sending_enabled']='1'; State::$now='2026-12-11 12:00:00';State::$fail=false;State::$crash=false;
        ensureWeeklyRideNoticeCampaign($pdo);return firstId($pdo);
    }
    $id=resetOccurrence($pdo);$c=campaign($pdo,$id);
    check($c['status']==='scheduled'&&(int)$c['live_send_approved']===1&&$c['scheduled_at']==='2026-12-14 09:30:00','Automatic creation not approved/scheduled');
    ensureWeeklyRideNoticeCampaign($pdo);
    check((int)$pdo->query('SELECT COUNT(*) FROM email_campaigns')->fetchColumn()===1,'Repeated scheduler duplicated occurrence');
    $early=processEmailCampaignBatch($pdo,$id);check(State::$deliveries===0&&$early['blocked']!=='','Future occurrence sent early');
    State::$now='2026-12-14 09:30:00';$result=processDueEmailCampaigns($pdo);
    check($result[$id]['sent']===2&&State::$deliveries===2,'Normal scheduler did not send consented recipients');
    check(campaign($pdo,$id)['status']==='sent','Normal occurrence not completed');
    check((int)$pdo->query('SELECT COUNT(*) FROM email_campaign_recipients WHERE campaign_id='.$id)->fetchColumn()===2,'Nonconsenting recipient prepared');
    processDueEmailCampaigns($pdo);check(State::$deliveries===2,'Completed occurrence sent twice');

    // A Draft may be intentional. The scheduler must leave it alone until explicit recovery.
    $id=resetOccurrence($pdo);$pdo->exec("UPDATE email_campaigns SET status='draft',live_send_approved=0 WHERE id=$id");
    ensureWeeklyRideNoticeCampaign($pdo);check(campaign($pdo,$id)['status']==='draft','Ambiguous Draft silently approved');
    $state=weeklyRideNoticeState($pdo,campaign($pdo,$id));check($state['recoverable']&&$state['label']==='Needs attention','Draft recovery/explanation missing');
    $actor=['id'=>123,'role'=>'admin'];$at='2026-12-14 09:30:00';$token='fixture-csrf';
    foreach (['user','organiser','manager'] as $role) reject(fn()=>weeklyRideNoticeAdminAction($pdo,$id,$at,'recover_weekly',['id'=>123,'role'=>$role],$token,$token,true),'Unauthorised recovery');
    reject(fn()=>weeklyRideNoticeAdminAction($pdo,$id,$at,'recover_weekly',$actor,'bad',$token,true),'Bad CSRF accepted');
    reject(fn()=>weeklyRideNoticeAdminAction($pdo,$id,$at,'recover_weekly',$actor,$token,$token,false),'Unconfirmed recovery');
    reject(fn()=>weeklyRideNoticeAdminAction($pdo,$id,'2026-12-21 09:30:00','recover_weekly',$actor,$token,$token,true),'Changed occurrence accepted');
    $before=State::$deliveries;
    weeklyRideNoticeAdminAction($pdo,$id,$at,'recover_weekly',$actor,$token,$token,true);
    check(campaign($pdo,$id)['status']==='scheduled'&&(int)campaign($pdo,$id)['live_send_approved']===1&&State::$deliveries===$before,'Recovery sent early or did not schedule');
    check((int)campaign($pdo,$id)['approved_by_user_id']===123,'Recovery approval actor missing');
    reject(fn()=>weeklyRideNoticeAdminAction($pdo,$id,$at,'recover_weekly',$actor,$token,$token,true),'Repeated recovery accepted');

    $id=resetOccurrence($pdo);$pdo->exec("UPDATE email_campaigns SET live_send_approved=0 WHERE id=$id");
    weeklyRideNoticeAdminAction($pdo,$id,$at,'recover_weekly',$actor,$token,$token,true);
    check((int)campaign($pdo,$id)['live_send_approved']===1,'Untouched unapproved Scheduled occurrence not recovered');
    foreach (['pause_weekly'=>'paused','cancel_weekly'=>'cancelled'] as $action=>$expected) {
        $id=resetOccurrence($pdo);weeklyRideNoticeAdminAction($pdo,$id,$at,$action,$actor,$token,$token,true);
        ensureWeeklyRideNoticeCampaign($pdo);
        check(campaign($pdo,$id)['status']===$expected&&(int)campaign($pdo,$id)['live_send_approved']===0,'Deliberate occurrence action not preserved');
    }
    foreach (['paused','cancelled','sent','failed'] as $status) {
        $id=resetOccurrence($pdo);$pdo->exec("UPDATE email_campaigns SET status='$status',live_send_approved=0 WHERE id=$id");
        ensureWeeklyRideNoticeCampaign($pdo);check(campaign($pdo,$id)['status']===$status,'Existing state overwritten');
        reject(fn()=>weeklyRideNoticeAdminAction($pdo,$id,$at,'recover_weekly',$actor,$token,$token,true),'Protected occurrence recovered');
        State::$now='2026-12-14 09:30:00';$before=State::$deliveries;processDueEmailCampaigns($pdo);check(State::$deliveries===$before,'Protected state sent');
    }
    $id=resetOccurrence($pdo);$pdo->exec('UPDATE email_campaign_templates SET is_active=0');
    $pdo->exec("UPDATE email_campaigns SET status='draft',live_send_approved=0 WHERE id=$id");
    reject(fn()=>weeklyRideNoticeAdminAction($pdo,$id,$at,'recover_weekly',$actor,$token,$token,true),'Inactive template recovery allowed');
    $pdo->exec("UPDATE email_campaigns SET status='scheduled',live_send_approved=1 WHERE id=$id");
    check(!weeklyRideNoticeState($pdo,campaign($pdo,$id))['template_active'],'Inactive template explanation missing');
    State::$now='2026-12-14 09:30:00';$before=State::$deliveries;processDueEmailCampaigns($pdo);check(State::$deliveries===$before,'Inactive template sent');
    $pdo->exec('DELETE FROM email_campaigns');ensureWeeklyRideNoticeCampaign($pdo);check(firstId($pdo)===0,'Inactive template created occurrence');
    $id=resetOccurrence($pdo);State::$settings['campaign_live_sending_enabled']='0';
    check(!weeklyRideNoticeState($pdo,campaign($pdo,$id))['global_enabled'],'Global switch explanation missing');
    State::$now='2026-12-14 09:30:00';$before=State::$deliveries;processDueEmailCampaigns($pdo);check(State::$deliveries===$before,'Global switch bypassed');

    // Recovery requires zero surviving activity, even if campaign counters were cleared.
    foreach (['recipient_count=1','sent_count=1','failed_count=1','opened_count=1',"started_at='2026-12-01 09:30:00'","completed_at='2026-12-01 09:30:00'"] as $activity) {
        $id=resetOccurrence($pdo);$pdo->exec("UPDATE email_campaigns SET status='draft',live_send_approved=0,$activity WHERE id=$id");
        reject(fn()=>weeklyRideNoticeAdminAction($pdo,$id,$at,'recover_weekly',$actor,$token,$token,true),'Activity counters/timestamps ignored');
    }
    $id=resetOccurrence($pdo);emailCampaignSnapshotRecipients($pdo,$id);$pdo->exec("UPDATE email_campaigns SET status='draft',live_send_approved=0,recipient_count=0 WHERE id=$id");
    reject(fn()=>weeklyRideNoticeAdminAction($pdo,$id,$at,'recover_weekly',$actor,$token,$token,true),'Surviving recipient rows ignored');
    $id=resetOccurrence($pdo);$pdo->exec("INSERT INTO email_log(status,to_email,subject,meta_json) VALUES('sent','one@example.invalid','Fixture','{\"kind\":\"campaign\",\"campaign_id\":$id}')");
    $pdo->exec("UPDATE email_campaigns SET status='draft',live_send_approved=0 WHERE id=$id");
    reject(fn()=>weeklyRideNoticeAdminAction($pdo,$id,$at,'recover_weekly',$actor,$token,$token,true),'Surviving mail log ignored');
    check((int)$pdo->query('SELECT COUNT(*) FROM email_log')->fetchColumn()===1,'Delivery evidence deleted');

    // Normal batching sends only pending recipients; consent withdrawn between batches is honoured.
    $id=resetOccurrence($pdo);$pdo->exec("UPDATE email_campaigns SET batch_size=1 WHERE id=$id");
    State::$now='2026-12-14 09:30:00';$before=State::$deliveries;processEmailCampaignBatch($pdo,$id);
    check(campaign($pdo,$id)['status']==='sending'&&State::$deliveries===$before+1,'Partial batch state wrong');
    $pdo->exec('UPDATE users SET ride_notice_opt_in=0 WHERE id=2');processEmailCampaignBatch($pdo,$id);
    check(State::$deliveries===$before+1&&campaign($pdo,$id)['status']==='sent','Withdrawn consent or partial send protection failed');
    $pdo->exec('UPDATE users SET ride_notice_opt_in=1 WHERE id=2');
    foreach (['fail','crash'] as $mode) {
        $id=resetOccurrence($pdo);$pdo->exec("UPDATE email_campaigns SET batch_size=1 WHERE id=$id");State::$now='2026-12-14 09:30:00';State::${$mode}=true;
        try { processEmailCampaignBatch($pdo,$id); } catch (RuntimeException $e) { check($mode==='crash','Unexpected delivery exception'); }
        State::${$mode}=false;$before=State::$deliveries;processDueEmailCampaigns($pdo);
        check(State::$deliveries===$before+1,'Remaining valid recipient did not continue after an individual problem');
        $state=weeklyRideNoticeState($pdo,campaign($pdo,$id));check($state['label']==='Completed with errors'&&!$state['recoverable'],'Failure/uncertain state not explained');
    }

    $id=resetOccurrence($pdo);State::$now='2026-12-14 09:30:00';State::$crash=true;
    try { processEmailCampaignBatch($pdo,$id); } catch (RuntimeException $e) {}
    State::$crash=false;
    $pdo->exec("UPDATE email_campaign_recipients SET status='pending' WHERE campaign_id=$id AND status='sending'");
    $before=State::$deliveries;processEmailCampaignBatch($pdo,$id);
    check(State::$deliveries===$before,'Previously attempted pending recipient resent');

    $id=resetOccurrence($pdo);State::$now='2026-12-15 09:30:00';$before=State::$deliveries;processDueEmailCampaigns($pdo);
    check(State::$deliveries===$before&&str_contains(implode(' ',weeklyRideNoticeState($pdo,campaign($pdo,$id))['reasons']),'catch-up'),'Historical catch-up not blocked');
    $pdo->exec("UPDATE email_campaigns SET status='draft',live_send_approved=0 WHERE id=$id");
    reject(fn()=>weeklyRideNoticeAdminAction($pdo,$id,$at,'recover_weekly',$actor,$token,$token,true),'Historical recovery allowed');

    // A second database connection cannot enter occurrence creation or delivery while locked.
    $id=resetOccurrence($pdo);$other=\createPdo(\loadAppConfig(),$alerts);check($other instanceof PDO,'Second database connection unavailable');
    $lock=emailCampaignLock($other,'weekly_occurrences');check($lock!==null,'Could not acquire fixture creation lock');
    $pdo->exec('DELETE FROM email_campaigns');ensureWeeklyRideNoticeCampaign($pdo);check(firstId($pdo)===0,'Overlapping scheduler entered creation');emailCampaignUnlock($other,$lock);
    ensureWeeklyRideNoticeCampaign($pdo);$id=firstId($pdo);
    $lock=emailCampaignLock($other,'campaign:'.$id);State::$now='2026-12-14 09:30:00';$before=State::$deliveries;
    $result=processEmailCampaignBatch($pdo,$id);check(State::$deliveries===$before&&str_contains($result['blocked'],'already running'),'Overlapping worker entered delivery');emailCampaignUnlock($other,$lock);
    processEmailCampaignBatch($pdo,$id);processEmailCampaignBatch($pdo,$id);check(State::$deliveries===$before+2,'Repeated worker duplicated sends');
    // Pre-existing duplicates are blocked, never guessed/deleted.
    $id=resetOccurrence($pdo);$copy=campaign($pdo,$id);unset($copy['id']);$columns=array_keys($copy);
    $stmt=$pdo->prepare('INSERT INTO email_campaigns (`'.implode('`,`',$columns).'`) VALUES ('.implode(',',array_fill(0,count($columns),'?')).')');$stmt->execute(array_values($copy));
    State::$now='2026-12-14 09:30:00';$before=State::$deliveries;processDueEmailCampaigns($pdo);check(State::$deliveries===$before,'Duplicate occurrences sent');

    foreach ([['2027-03-27 12:00:00','2027-03-29 09:30:00','+01:00'],['2027-10-30 12:00:00','2027-11-01 09:30:00','+00:00'],['2026-12-14 09:30:00','2026-12-21 09:30:00','+00:00']] as [$now,$expected,$offset]) {
        $next=weeklyRideNoticeNextOccurrence(new DateTimeImmutable($now,new DateTimeZone('Europe/London')));
        check($next->format('Y-m-d H:i:s')===$expected&&$next->format('P')===$offset,'UK schedule/DST changed');
    }
    // Render the actual detail partial with synthetic data, including role-controlled action.
    $id=resetOccurrence($pdo);$pdo->exec("UPDATE email_campaigns SET status='draft',live_send_approved=0 WHERE id=$id");$campaign=campaign($pdo,$id);$csrf=$token;
    foreach (['admin','manager'] as $roleKey) {
        // Namespace resolution for included templates uses global functions, so render via eval.
        $partial=file_get_contents(dirname(__DIR__,2).'/views/admin_weekly_ride_notice_status.php');
        ob_start();eval('namespace WeeklyFixture; ?>'.$partial);$html=ob_get_clean();
        check(str_contains($html,'Template active')&&str_contains($html,'Occurrence status')&&str_contains($html,'Global automatic sending')&&str_contains($html,'Recipients prepared at send time.')&&str_contains($html,'Cleared historical counters'),'Admin status explanations missing');
        check(str_contains($html,'Recover future occurrence')===($roleKey==='admin'),'Recovery action role visibility incorrect');
        if (isset($argv[1])) {
            $fixtureDir=realpath($argv[1]);
            check($fixtureDir!==false && str_starts_with($fixtureDir,'/tmp/'),'Fixture output must be an existing /tmp directory');
            file_put_contents($fixtureDir.'/weekly-'.$roleKey.'.html','<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css"></head><body><main class="container py-4">'.$html.'</main></body></html>');
        }
        if ($roleKey==='admin') check(str_contains($html,'name="csrf"')&&str_contains($html,'2026-12-14 09:30:00')&&str_contains($html,'will not send now'),'Recovery confirmation missing date/CSRF');
    }
    echo "PASS: automatic creation/send, explicit future Draft recovery, permissions/CSRF, inactive/global switches, pauses/cancellations, delivery evidence, partial batches, failed/uncertain delivery, no historical catch-up, cross-connection locks, duplicate occurrences, UK DST, Admin explanations and consent/unsubscribe links. Temporary tables and simulated mail only.\n";
}
