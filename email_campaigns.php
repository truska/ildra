<?php
declare(strict_types=1);
require_once __DIR__.'/campaign_reporting.php';

function ensureEmailCampaignTables(?PDO $pdo): void
{
    if (!$pdo) return;
    ensureSiteSettingsTable($pdo);
    foreach ([
        'users' => [
            'general_email_opt_in' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'ride_notice_opt_in' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'renewal_reminder_opt_in' => 'TINYINT(1) NOT NULL DEFAULT 1',
        ],
        'people' => [
            'general_email_opt_in' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'ride_notice_opt_in' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'renewal_reminder_opt_in' => 'TINYINT(1) NOT NULL DEFAULT 1',
        ],
    ] as $table => $columns) {
        foreach ($columns as $column => $definition) {
            if (table_column_exists($pdo, $table, $column)) continue;
            $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
        }
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS email_campaign_templates (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, template_key VARCHAR(80) NOT NULL UNIQUE,
        name VARCHAR(160) NOT NULL, category ENUM('operational','general','ride_notice','renewal_reminder') NOT NULL DEFAULT 'general',
        renderer_key VARCHAR(80) NOT NULL DEFAULT 'freeform', audience_preset VARCHAR(80) NOT NULL DEFAULT 'all_users',
        intro_html LONGTEXT NULL, outro_html LONGTEXT NULL,
        subject_template VARCHAR(255) NOT NULL, html_template LONGTEXT NOT NULL, text_template LONGTEXT NULL,
        is_system TINYINT(1) NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS email_campaigns (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(180) NOT NULL, campaign_type VARCHAR(80) NOT NULL DEFAULT 'announcement',
        category ENUM('operational','general','ride_notice','renewal_reminder') NOT NULL DEFAULT 'general', template_id INT UNSIGNED NULL,
        audience_preset VARCHAR(80) NOT NULL DEFAULT 'all_users', event_id INT UNSIGNED NULL, membership_year SMALLINT UNSIGNED NULL,
        renderer_key VARCHAR(80) NOT NULL DEFAULT 'freeform', intro_html LONGTEXT NULL, outro_html LONGTEXT NULL,
        address_strategy ENUM('person_first','account_only','person_only') NOT NULL DEFAULT 'person_first', subject_template VARCHAR(255) NOT NULL,
        html_template LONGTEXT NOT NULL, text_template LONGTEXT NULL,
        status ENUM('draft','scheduled','sending','sent','paused','cancelled','failed') NOT NULL DEFAULT 'draft',
        scheduled_at DATETIME NULL, batch_size SMALLINT UNSIGNED NOT NULL DEFAULT 25, live_send_approved TINYINT(1) NOT NULL DEFAULT 0,
        recipient_count INT UNSIGNED NOT NULL DEFAULT 0, sent_count INT UNSIGNED NOT NULL DEFAULT 0,
        failed_count INT UNSIGNED NOT NULL DEFAULT 0, opened_count INT UNSIGNED NOT NULL DEFAULT 0,
        created_by_user_id INT UNSIGNED NULL, approved_by_user_id INT UNSIGNED NULL, approved_at DATETIME NULL,
        started_at DATETIME NULL, completed_at DATETIME NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_campaign_due (status, scheduled_at), INDEX idx_campaign_event (event_id), INDEX idx_campaign_template (template_id)
    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS email_campaign_recipients (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, campaign_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NULL, person_id INT UNSIGNED NULL,
        email VARCHAR(255) NOT NULL, email_normalized VARCHAR(255) NOT NULL, first_name VARCHAR(120) NULL, last_name VARCHAR(120) NULL,
        merge_json LONGTEXT NULL, tracking_token CHAR(40) NOT NULL, unsubscribe_token CHAR(40) NOT NULL,
        status ENUM('pending','sending','sent','failed','skipped','unsubscribed') NOT NULL DEFAULT 'pending', attempt_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        error_message TEXT NULL, email_log_id INT UNSIGNED NULL, sent_at DATETIME NULL, first_opened_at DATETIME NULL,
        last_opened_at DATETIME NULL, open_count INT UNSIGNED NOT NULL DEFAULT 0, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_campaign_email (campaign_id,email_normalized), UNIQUE KEY uniq_campaign_tracking (tracking_token),
        UNIQUE KEY uniq_campaign_unsubscribe (unsubscribe_token), INDEX idx_campaign_recipient_status (campaign_id,status)
    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS email_campaign_limited_tests (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, campaign_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL,
        person_id INT UNSIGNED NULL, email VARCHAR(255) NOT NULL, category ENUM('operational','general','ride_notice','renewal_reminder') NOT NULL,
        merge_json LONGTEXT NOT NULL, tracking_token CHAR(40) NOT NULL, unsubscribe_token CHAR(40) NOT NULL,
        status ENUM('sent','failed') NOT NULL DEFAULT 'failed', email_log_id INT UNSIGNED NULL, sent_at DATETIME NULL,
        first_opened_at DATETIME NULL, last_opened_at DATETIME NULL, open_count INT UNSIGNED NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_limited_tracking (tracking_token), UNIQUE KEY uniq_limited_unsubscribe (unsubscribe_token),
        INDEX idx_limited_campaign (campaign_id), INDEX idx_limited_user (user_id)
    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    foreach (['email_campaign_templates','email_campaigns','email_campaign_limited_tests'] as $categoryTable) {
        $column=$pdo->query("SHOW COLUMNS FROM {$categoryTable} LIKE 'category'")->fetch();
        if($column&&strpos((string)$column['Type'],'renewal_reminder')===false){
            $pdo->exec("ALTER TABLE {$categoryTable} MODIFY category ENUM('operational','general','ride_notice','renewal_reminder') NOT NULL DEFAULT 'general'");
        }
    }
    foreach (['email_campaign_templates'=>['renderer_key'=>'VARCHAR(80) NOT NULL DEFAULT \'freeform\'','audience_preset'=>'VARCHAR(80) NOT NULL DEFAULT \'all_users\'','intro_html'=>'LONGTEXT NULL','outro_html'=>'LONGTEXT NULL'],'email_campaigns'=>['renderer_key'=>'VARCHAR(80) NOT NULL DEFAULT \'freeform\'','intro_html'=>'LONGTEXT NULL','outro_html'=>'LONGTEXT NULL']] as $table=>$columns) {
        foreach($columns as $column=>$definition){if(!table_column_exists($pdo,$table,$column))$pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");}
    }
    $pdo->exec("UPDATE email_campaign_templates SET category='renewal_reminder' WHERE template_key IN ('membership_renewal','logbook_renewal')");
    $pdo->exec("INSERT IGNORE INTO email_campaign_templates (template_key,name,category,renderer_key,audience_preset,subject_template,html_template,text_template,is_system,is_active) VALUES
        ('entries_open_members','Ride Entries Open - Members','ride_notice','freeform','all_members','Member entries open: {{event_title}}','<h2>Member entries are open</h2><p>Hello {{first_name}},</p><p>Member entries are now open for <strong>{{event_title}}</strong> on {{event_date}}.</p><p><a href=\"{{event_url}}\">View ride and enter</a></p>','Hello {{first_name}},\\n\\nMember entries are now open for {{event_title}} on {{event_date}}.\\n\\n{{event_url}}',1,1),
        ('entries_open_non_members','Ride Entries Open - Non-Members','ride_notice','freeform','non_members','Entries open: {{event_title}}','<h2>Entries are open</h2><p>Hello {{first_name}},</p><p>Entries are now open for <strong>{{event_title}}</strong> on {{event_date}}.</p><p><a href=\"{{event_url}}\">View ride and enter</a></p>','Hello {{first_name}},\\n\\nEntries are now open for {{event_title}} on {{event_date}}.\\n\\n{{event_url}}',1,1),
        ('entries_closing','Ride Entries Closing Soon','ride_notice','freeform','all_users','Entries closing soon: {{event_title}}','<h2>Entries close soon</h2><p>Hello {{first_name}},</p><p>Entries for <strong>{{event_title}}</strong> close on {{entry_close_date}}.</p><p><a href=\"{{event_url}}\">View ride and enter</a></p>','Hello {{first_name}},\\n\\nEntries for {{event_title}} close on {{entry_close_date}}.\\n\\n{{event_url}}',1,1)");
    $pdo->exec("UPDATE email_campaign_templates SET category='ride_notice', audience_preset=CASE template_key WHEN 'entries_open_members' THEN 'all_members' WHEN 'entries_open_non_members' THEN 'non_members' ELSE 'all_users' END WHERE template_key IN ('entries_open_members','entries_open_non_members','entries_closing')");
    $pdo->exec("INSERT IGNORE INTO email_campaign_templates (template_key,name,category,renderer_key,audience_preset,intro_html,outro_html,subject_template,html_template,text_template,is_system,is_active) VALUES ('weekly_ride_notice','Weekly Ride Notice','ride_notice','weekly_ride_notice','all_users','<p>Hello {{first_name}},</p><p>Here are the next rides and events. Dates and details can change, so please check the website for the latest information.</p>','','Ride Notice - {{current_date}}','{{weekly_intro}}','{{weekly_intro_text}}',1,1)");
    $pdo->exec("UPDATE email_campaign_templates SET renderer_key='weekly_ride_notice', intro_html=CASE WHEN intro_html IS NULL OR intro_html='' OR intro_html LIKE '%Here are the next rides and events. Dates and details can change, so please check the website for the latest information.%Forthcoming Rides and Events%' OR intro_html LIKE '%Forthcoming Rides and Events%Here are the next rides and events. Dates and details can change, so please check the website for the latest information.%' THEN '<p>Hello {{first_name}},</p><p>Here are the next rides and events. Dates and details can change, so please check the website for the latest information.</p>' ELSE intro_html END, outro_html=COALESCE(outro_html,'') WHERE template_key='weekly_ride_notice'");
    $pdo->exec("UPDATE email_campaign_templates SET renderer_key='membership_renewal',audience_preset='expired_members',intro_html=COALESCE(NULLIF(intro_html,''),'<p>Your membership is ready to renew.</p>'),outro_html=COALESCE(outro_html,'') WHERE template_key='membership_renewal'");
    $setting=$pdo->prepare("INSERT IGNORE INTO site_settings (setting_key,setting_value,updated_at) VALUES (:key,:value,NOW())");
    foreach(['campaign_live_sending_enabled'=>'0','campaign_default_batch_size'=>'25','campaign_public_base_url'=>''] as $key=>$value)$setting->execute([':key'=>$key,':value'=>$value]);
    ensureCampaignOutcomeSchema($pdo,'campaign');
}

function emailCampaignPresets(): array
{
    return [
        'all_members' => 'All current members',
        'expired_members' => 'Expired members not renewed',
        'non_members' => 'Registered non-members',
        'all_users' => 'All registered users',
        'event_entrants' => 'Entrants for a specific event',
    ];
}

function weeklyRideNoticeContent(PDO $pdo, string $baseUrl): array
{
    $rows=$pdo->query("SELECT id,title,event_date,venue FROM events WHERE status='published' AND event_date>=CURDATE() ORDER BY event_date,id LIMIT 5")->fetchAll()?:[];
    if(!$rows)return ['html'=>'{{weekly_intro}}<h1 style="margin:24px 0 16px;color:#0c2a12;font-size:26px;line-height:1.2;">Next Ride or Event</h1><p>There are no upcoming events to include this week.</p>{{weekly_outro}}','text'=>"{{weekly_intro_text}}\n\nNext Ride or Event\n\nThere are no upcoming events to include this week.\n\n{{weekly_outro_text}}"];
    $card=static function(array $event,bool $featured) use($baseUrl): string {$url=$baseUrl.'/event.php?id='.(int)$event['id'];return '<div style="margin:18px 0;padding:16px;border:1px solid #d7e3d6;background:'.($featured?'#f2f8f1':'#fff').';"><h2 style="margin:0 0 8px;color:#0c2a12;">'.h((string)$event['title']).'</h2><h3 style="margin:0 0 6px;font-size:18px;">'.h(format_display_date($event['event_date']??null,'')).'</h3><h4 style="margin:0 0 12px;font-size:15px;font-weight:500;">'.h((string)($event['venue']??'')).'</h4>'.email_cta_button_html($url,'View event').'</div>';};
    $calendarUrl=$baseUrl.'/events';
    $html='{{weekly_intro}}<h1 style="margin:24px 0 16px;color:#0c2a12;font-size:26px;line-height:1.2;">Next Ride or Event</h1>'.$card($rows[0],true).(count($rows)>1?'<h2 style="color:#0c2a12;">More upcoming events</h2>':'');foreach(array_slice($rows,1) as $event)$html.=$card($event,false);$html.='<p style="margin-top:20px;">'.email_cta_button_html($calendarUrl,'View full calendar').'</p><div style="margin-top:12px;color:#476146;font-size:13px;line-height:1.5;">If the button does not work, copy and paste this link into your browser:<br><a href="'.h($calendarUrl).'" style="color:#146118;word-break:break-all;">'.h($calendarUrl).'</a></div>{{weekly_outro}}';
    $text="{{weekly_intro_text}}\n\nNext Ride or Event\n\n";foreach($rows as $event)$text.=(string)$event['title']."\n".format_display_date($event['event_date']??null,'')." · ".(string)($event['venue']??'')."\n".$baseUrl.'/event.php?id='.(int)$event['id']."\n\n";$text.="Full calendar: {$calendarUrl}\n\nIf the button does not work, copy and paste this link into your browser:\n{$calendarUrl}\n\n{{weekly_outro_text}}";return ['html'=>$html,'text'=>$text];
}

/** Database-scoped locks cover CLI and Admin callers, including separate hosts. */
function emailCampaignLock(PDO $pdo, string $scope): ?string
{
    $database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $name = 'ildra_campaign_' . sha1($database . ':' . $scope);
    $stmt = $pdo->prepare('SELECT GET_LOCK(:name, 0)');
    $stmt->execute([':name'=>$name]);
    return (int)$stmt->fetchColumn() === 1 ? $name : null;
}

function emailCampaignUnlock(PDO $pdo, string $name): void
{
    $stmt = $pdo->prepare('SELECT RELEASE_LOCK(:name)');
    $stmt->execute([':name'=>$name]);
}

function weeklyRideNoticeNextOccurrence(DateTimeImmutable $now): DateTimeImmutable
{
    $now = $now->setTimezone(new DateTimeZone('Europe/London'));
    $next = $now->setTime(9, 30);
    while ((int)$next->format('N') !== 1 || $next <= $now) {
        $next = $next->modify('+1 day')->setTime(9, 30);
    }
    return $next;
}

function weeklyRideNoticeScheduledAt(array $campaign): ?DateTimeImmutable
{
    $value = (string)($campaign['scheduled_at'] ?? '');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('Europe/London'));
    return $date && $date->format('Y-m-d H:i:s') === $value && $date->format('N H:i:s') === '1 09:30:00' ? $date : null;
}

/** Preserve every recipient row and every linked production mail log as evidence. */
function weeklyRideNoticeEvidence(PDO $pdo, array $campaign): array
{
    $stmt = $pdo->prepare("SELECT COUNT(*) rows_count, COALESCE(SUM(status='sending' OR (status='pending' AND (attempt_count>0 OR email_log_id IS NOT NULL OR sent_at IS NOT NULL))),0) uncertain, COALESCE(SUM(status='failed'),0) failed FROM email_campaign_recipients WHERE campaign_id=:id");
    $stmt->execute([':id'=>(int)$campaign['id']]);
    $evidence = $stmt->fetch() ?: [];
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM email_log WHERE CASE WHEN JSON_VALID(meta_json) THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(meta_json,'$.campaign_id')) AS UNSIGNED)=:id AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(meta_json,'$.kind')),'') NOT IN ('campaign_test','campaign_limited_test') ELSE 0 END");
    $stmt->execute([':id'=>(int)$campaign['id']]);
    $evidence['logs'] = (int)$stmt->fetchColumn();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM email_campaigns WHERE campaign_type='weekly_ride_notice' AND scheduled_at=:scheduled");
    $stmt->execute([':scheduled'=>$campaign['scheduled_at']]);
    $evidence['occurrences'] = (int)$stmt->fetchColumn();
    $evidence['activity'] = (int)($evidence['rows_count']??0) > 0 || $evidence['logs'] > 0;
    foreach (['recipient_count','sent_count','failed_count','opened_count'] as $key) {
        if ((int)($campaign[$key]??0) > 0) $evidence['activity'] = true;
    }
    if (!empty($campaign['started_at']) || !empty($campaign['completed_at'])) $evidence['activity'] = true;
    return $evidence;
}

function weeklyRideNoticeState(PDO $pdo, array $campaign, ?DateTimeImmutable $now = null): array
{
    $now = ($now ?? emailCampaignLocalNow())->setTimezone(new DateTimeZone('Europe/London'));
    $date = weeklyRideNoticeScheduledAt($campaign);
    $stmt = $pdo->prepare("SELECT is_active FROM email_campaign_templates WHERE id=:id AND template_key='weekly_ride_notice'");
    $stmt->execute([':id'=>(int)($campaign['template_id']??0)]);
    $active = (bool)$stmt->fetchColumn();
    $enabled = (string)(getSiteSettings($pdo)['campaign_live_sending_enabled']??'0') === '1';
    $evidence = weeklyRideNoticeEvidence($pdo, $campaign);
    $status = (string)($campaign['status']??'draft');
    $reasons = [];
    if (!$active) $reasons[] = 'Template inactive or unavailable; the scheduler will not send this occurrence.';
    if (!$enabled) $reasons[] = 'Global automatic sending is disabled.';
    if (!$date) $reasons[] = 'The occurrence must be scheduled for Monday 09:30 Europe/London.';
    elseif ($status!=='sending' && $date->format('Y-m-d') < $now->format('Y-m-d')) $reasons[] = 'Historical occurrence: automatic catch-up is blocked.';
    if ($evidence['occurrences'] !== 1) $reasons[] = 'Duplicate occurrences exist for this time; review them without deleting delivery evidence.';
    if ($status!=='sending' && (int)($evidence['uncertain']??0) > 0) $reasons[] = 'Delivery is uncertain. Review Email history before any further delivery.';
    if ($status!=='sending' && ((int)($evidence['failed']??0) > 0 || (int)($campaign['failed_count']??0) > 0 || $status === 'failed')) $reasons[] = 'Delivery failed; automatic retry is blocked. Review Email history.';
    if ($status === 'paused') $reasons[] = 'This occurrence was deliberately paused; it will not be automatically approved.';
    elseif ($status === 'cancelled') $reasons[] = 'This occurrence was cancelled; it will not be recreated.';
    elseif ($status === 'draft') $reasons[] = 'Draft occurrence: an administrator must explicitly recover it; the original intent cannot be inferred.';
    elseif ($status !== 'sent' && empty($campaign['live_send_approved'])) $reasons[] = 'This occurrence is not approved; explicit recovery is required.';
    // A scheduled row with evidence may have had its state reset. Never snapshot it again.
    if ($status === 'scheduled' && $evidence['activity']) $reasons[] = 'Scheduled occurrence has prior recipient or delivery activity; review is required.';
    if ($status === 'sending' && (empty($campaign['started_at']) || (int)($evidence['rows_count']??0) === 0)) $reasons[] = 'Sending state has incomplete delivery evidence; review is required.';
    $recoverable = $active && $date && $date > $now && $evidence['occurrences'] === 1 && !$evidence['activity']
        && ($status === 'draft' || ($status === 'scheduled' && empty($campaign['live_send_approved'])));
    $label = match ($status) {
        'sent'=>'Completed', 'completed_with_errors'=>'Completed with errors', 'paused'=>'Paused', 'cancelled'=>'Cancelled',
        default=>$reasons ? 'Needs attention' : ($status === 'sending' ? 'Sending' : 'Scheduled'),
    };
    return ['label'=>$label,'reasons'=>$reasons,'recoverable'=>$recoverable,'template_active'=>$active,'global_enabled'=>$enabled,'evidence'=>$evidence,'date'=>$date];
}

function weeklyRideNoticeAdminAction(PDO $pdo, int $id, string $scheduled, string $action, array $actor, string $csrf, string $expectedCsrf, bool $confirmed): void
{
    if (!in_array(strtolower((string)($actor['role']??'')), ['developer','superadmin','admin'], true)) throw new RuntimeException('Only Admin, Superadmin or Developer may manage a weekly occurrence.');
    if ($expectedCsrf === '' || !hash_equals($expectedCsrf, $csrf)) throw new RuntimeException('Your session token expired. Please try again.');
    if (!$confirmed) throw new RuntimeException('Confirm the occurrence action first.');
    if (!in_array($action, ['recover_weekly','pause_weekly','cancel_weekly'], true)) throw new RuntimeException('Invalid weekly occurrence action.');
    $lock = emailCampaignLock($pdo, 'weekly_occurrences');
    if (!$lock) throw new RuntimeException('The weekly scheduler is busy. Try again.');
    $campaignLock = null;
    try {
        $campaignLock = emailCampaignLock($pdo, 'campaign:'.$id);
        if (!$campaignLock) throw new RuntimeException('This occurrence is being processed. Try again.');
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT * FROM email_campaigns WHERE id=:id AND campaign_type='weekly_ride_notice' FOR UPDATE");
        $stmt->execute([':id'=>$id]);
        $campaign = $stmt->fetch();
        if (!$campaign || !hash_equals((string)$campaign['scheduled_at'], $scheduled)) throw new RuntimeException('The occurrence changed. Reload and review its date/time.');
        $state = weeklyRideNoticeState($pdo, $campaign);
        if ($action === 'recover_weekly') {
            if (!$state['recoverable']) throw new RuntimeException('Only an untouched future Draft/unapproved occurrence with an active template and no delivery evidence can be recovered.');
            $stmt = $pdo->prepare("UPDATE email_campaigns SET status='scheduled',live_send_approved=1,approved_by_user_id=:actor,approved_at=:now WHERE id=:id");
            $stmt->execute([':actor'=>(int)$actor['id'],':now'=>emailCampaignLocalNow()->format('Y-m-d H:i:s'),':id'=>$id]);
        } else {
            if (!in_array((string)$campaign['status'], ['draft','scheduled','sending','paused'], true)) throw new RuntimeException('This occurrence cannot be paused or cancelled in its current state.');
            $stmt = $pdo->prepare('UPDATE email_campaigns SET status=:status,live_send_approved=0 WHERE id=:id');
            $stmt->execute([':status'=>$action === 'pause_weekly' ? 'paused' : 'cancelled',':id'=>$id]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    } finally {
        if ($campaignLock) emailCampaignUnlock($pdo, $campaignLock);
        emailCampaignUnlock($pdo, $lock);
    }
}

function ensureWeeklyRideNoticeCampaign(PDO $pdo): void
{
    ensureEmailCampaignTables($pdo);
    $lock = emailCampaignLock($pdo, 'weekly_occurrences');
    if (!$lock) return;
    try {
        $next = weeklyRideNoticeNextOccurrence(emailCampaignLocalNow());
        $scheduled=$next->format('Y-m-d H:i:s');$exists=$pdo->prepare("SELECT 1 FROM email_campaigns WHERE campaign_type='weekly_ride_notice' AND scheduled_at=:scheduled LIMIT 1");$exists->execute([':scheduled'=>$scheduled]);if($exists->fetchColumn())return;
        $t=$pdo->prepare("SELECT * FROM email_campaign_templates WHERE template_key='weekly_ride_notice' AND is_active=1 LIMIT 1");$t->execute();$template=$t->fetch();if(!$template)return;$settings=getSiteSettings($pdo);$body=weeklyRideNoticeContent($pdo,emailCampaignBaseUrl($settings));
        $insert=$pdo->prepare("INSERT INTO email_campaigns (name,campaign_type,category,template_id,audience_preset,membership_year,address_strategy,renderer_key,intro_html,outro_html,subject_template,html_template,text_template,status,scheduled_at,batch_size,live_send_approved) VALUES ('Weekly Ride Notice','weekly_ride_notice','ride_notice',:template,'all_users',:year,'person_first','weekly_ride_notice',:intro,:outro,:subject,:html,:text,'scheduled',:scheduled,:batch,1)");$insert->execute([':template'=>(int)$template['id'],':year'=>(int)$next->format('Y'),':intro'=>(string)($template['intro_html']??''),':outro'=>(string)($template['outro_html']??''),':subject'=>(string)$template['subject_template'],':html'=>$body['html'],':text'=>$body['text'],':scheduled'=>$scheduled,':batch'=>max(1,(int)($settings['campaign_default_batch_size']??25))]);
    } finally { emailCampaignUnlock($pdo, $lock); }
}

function syncEventReminderCampaigns(PDO $pdo, int $eventId): void
{
    if ($eventId <= 0) return;
    ensureEmailCampaignTables($pdo);
    $eventStmt = $pdo->prepare("SELECT id,title,status,send_reminder_emails,entry_open_at,non_member_entry_open_at,entry_close_at FROM events WHERE id=:id LIMIT 1");
    $eventStmt->execute([':id' => $eventId]);
    $event = $eventStmt->fetch();
    $types = ['event_entries_open_members', 'event_entries_open_non_members', 'event_entries_closing'];
    $placeholders = implode(',', array_fill(0, count($types), '?'));
    $delete = $pdo->prepare("DELETE FROM email_campaigns WHERE event_id=? AND campaign_type IN ({$placeholders}) AND status IN ('draft','scheduled','paused')");
    if (!$event || empty($event['send_reminder_emails']) || (string)$event['status'] !== 'published') {
        $delete->execute(array_merge([$eventId], $types));
        return;
    }
    $delete->execute(array_merge([$eventId], $types));
    $templateStmt = $pdo->prepare("SELECT * FROM email_campaign_templates WHERE template_key=:key AND is_active=1 LIMIT 1");
    $existingStmt = $pdo->prepare("SELECT id FROM email_campaigns WHERE event_id=:event_id AND campaign_type=:type LIMIT 1");
    $insert = $pdo->prepare("INSERT INTO email_campaigns (name,campaign_type,category,template_id,audience_preset,event_id,membership_year,address_strategy,renderer_key,intro_html,outro_html,subject_template,html_template,text_template,status,scheduled_at,batch_size,live_send_approved) VALUES (:name,:type,'ride_notice',:template_id,:audience,:event_id,:year,'person_first',:renderer,:intro,:outro,:subject,:html,:text,'scheduled',:scheduled,:batch,1)");
    $now = emailCampaignLocalNow();
    $definitions = [
        ['type' => 'event_entries_open_members', 'template' => 'entries_open_members', 'audience' => 'all_members', 'at' => $event['entry_open_at'], 'name' => 'Member entries open'],
        ['type' => 'event_entries_open_non_members', 'template' => 'entries_open_non_members', 'audience' => 'non_members', 'at' => $event['non_member_entry_open_at'], 'name' => 'Non-member entries open'],
        ['type' => 'event_entries_closing', 'template' => 'entries_closing', 'audience' => 'all_users', 'at' => !empty($event['entry_close_at']) ? (new DateTimeImmutable((string)$event['entry_close_at'], new DateTimeZone('Europe/London')))->modify('-48 hours')->format('Y-m-d H:i:s') : null, 'name' => 'Entries closing soon'],
    ];
    $settings = getSiteSettings($pdo);
    foreach ($definitions as $definition) {
        if (empty($definition['at'])) continue;
        $scheduled = new DateTimeImmutable((string)$definition['at'], new DateTimeZone('Europe/London'));
        if ($scheduled <= $now) continue;
        $existingStmt->execute([':event_id' => $eventId, ':type' => $definition['type']]);
        if ($existingStmt->fetchColumn()) continue;
        $templateStmt->execute([':key' => $definition['template']]); $template = $templateStmt->fetch();
        if (!$template) continue;
        $audienceYear = $definition['audience'] === 'all_members'
            ? membership_purchase_year($settings, $scheduled)
            : (int)$scheduled->format('Y');
        $insert->execute([':name' => $definition['name'] . ' - ' . (string)$event['title'], ':type' => $definition['type'], ':template_id' => (int)$template['id'], ':audience' => $definition['audience'], ':event_id' => $eventId, ':year' => $audienceYear, ':renderer' => (string)$template['renderer_key'], ':intro' => $template['intro_html'], ':outro' => $template['outro_html'], ':subject' => (string)$template['subject_template'], ':html' => (string)$template['html_template'], ':text' => $template['text_template'], ':scheduled' => $scheduled->format('Y-m-d H:i:s'), ':batch' => max(1, (int)($settings['campaign_default_batch_size'] ??25))]);
    }
}

function emailCampaignLocalNow(): DateTimeImmutable
{
    return new DateTimeImmutable('now', new DateTimeZone('Europe/London'));
}

function emailCampaignBaseUrl(array $settings): string
{
    $configured = rtrim(trim((string)($settings['campaign_public_base_url'] ?? '')), '/');
    if ($configured !== '') {
        if (!filter_var($configured, FILTER_VALIDATE_URL)
            || !in_array(strtolower((string)parse_url($configured, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            throw new RuntimeException('Campaign public base URL must be an absolute HTTP or HTTPS URL. Check Settings → Email.');
        }
        return $configured;
    }
    $forwardedProto=strtolower(trim(explode(',',(string)($_SERVER['HTTP_X_FORWARDED_PROTO']??''))[0]));
    $scheme=$forwardedProto==='https'||(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')?'https':'http';
    $forwardedHost=trim(explode(',',(string)($_SERVER['HTTP_X_FORWARDED_HOST']??''))[0]);
    $host=preg_replace('/[^a-z0-9.:-]/i','',$forwardedHost!==''?$forwardedHost:(string)($_SERVER['HTTP_HOST']??''));
    if(function_exists('email_environment_config')){
        $emailConfig=email_environment_config();$environment=(string)($emailConfig['environment']??'dev');
        $candidate=$environment==='live'?((array)($emailConfig['live_hosts']??[]))[0]??'':(string)($emailConfig['cli_host']??'');
        $candidate=preg_replace('/[^a-z0-9.-]/i','',(string)$candidate);
        $hostWithoutPort=preg_replace('/:\d+$/','',$host);
        if($candidate!==''&&($host===''||$hostWithoutPort===$candidate)){$host=$candidate;$scheme='https';}
    }
    if ($host === '') {
        throw new RuntimeException('Campaign public base URL is missing. Set it in Settings → Email before sending campaigns from cron.');
    }
    return $scheme . '://' . $host;
}

function emailCampaignMerge(string $template, array $values): string
{
    return preg_replace_callback('/\{\{\s*([a-z0-9_]+)\s*\}\}/i', static function (array $m) use ($values): string {
        return array_key_exists(strtolower($m[1]), $values) ? (string)$values[strtolower($m[1])] : '';
    }, $template) ?? $template;
}

function emailCampaignStructuredBody(array $campaign,array $merge): ?array
{
    if((string)($campaign['renderer_key']??'freeform')!=='membership_renewal')return null;
    $name=trim((string)($merge['first_name']??''));$memberNumber=trim((string)($merge['member_number']??''));
    $year=trim((string)($merge['membership_year']??''));$renewalUrl=trim((string)($merge['membership_url']??''));
    $intro=emailCampaignMerge((string)($campaign['intro_html']??''),$merge);$outro=emailCampaignMerge((string)($campaign['outro_html']??''),$merge);
    $html='<p>Dear '.h($name!==''?$name:'Member').',</p>'.$intro
        .'<div style="margin:20px 0;padding:16px;border:1px solid #d7e3d6;background:#f7faf7;">'
        .'<div style="font-weight:700;color:#0c2a12;">Membership renewal</div>'
        .($memberNumber!==''?'<div style="margin-top:8px;">Membership number: <strong>'.h($memberNumber).'</strong></div>':'')
        .($year!==''?'<div style="margin-top:4px;">Membership year: <strong>'.h($year).'</strong></div>':'')
        .($renewalUrl!==''?'<div style="margin-top:14px;">'.email_cta_button_html($renewalUrl,'Renew Membership').'</div>'
            .'<div style="height:16px;line-height:16px;font-size:1px;">&nbsp;</div>'
            .'<div style="color:#476146;font-size:13px;line-height:1.5;text-align:left;">If the button does not open, copy and paste this address into your browser:<br><a href="'.h($renewalUrl).'" style="color:#146118;word-break:break-all;">'.h($renewalUrl).'</a></div>':'')
        .'</div>'.$outro;
    $text="Dear ".($name!==''?$name:'Member').",\n\n".trim(strip_tags($intro))."\n\nMembership renewal";
    if($memberNumber!=='')$text.="\nMembership number: {$memberNumber}";
    if($year!=='')$text.="\nMembership year: {$year}";
    if($renewalUrl!=='')$text.="\nRenew membership: {$renewalUrl}";
    if(trim(strip_tags($outro))!=='')$text.="\n\n".trim(strip_tags($outro));
    return ['html'=>$html,'text'=>$text];
}

function emailCampaignEventMerge(?PDO $pdo, int $eventId, string $baseUrl): array
{
    if (!$pdo || $eventId <= 0) return [];
    $stmt = $pdo->prepare('SELECT id,title,event_date,venue,entry_close_at FROM events WHERE id=:id LIMIT 1');
    $stmt->execute([':id'=>$eventId]); $event=$stmt->fetch(); if(!$event) return [];
    $eventUrl=$baseUrl.'/event.php?id='.(int)$event['id'];
    $entryClose = !empty($event['entry_close_at']) ? app_local_datetime((string)$event['entry_close_at']) : null;
    return [
        'event_title'=>(string)$event['title'], 'event_date'=>format_display_date($event['event_date']??null,''),
        'event_venue'=>(string)($event['venue']??''), 'entry_close_date'=>$entryClose ? $entryClose->format('j F Y \a\t H:i') : '', 'entry_close_time'=>$entryClose ? $entryClose->format('H:i') : '',
        'event_url'=>$eventUrl, 'ride_notes_url'=>$baseUrl.'/ride_notes.php?event_id='.(int)$event['id'],
    ];
}

function emailCampaignRecipientRows(PDO $pdo, array $campaign): array
{
    ensureMembershipTables($pdo); ensure_bookings_tables($pdo);
    $preset=(string)($campaign['audience_preset']??'all_users'); $year=(int)($campaign['membership_year']??date('Y'));
    $strategy=(string)($campaign['address_strategy']??'person_first'); $params=[];
    if ($preset === 'event_entrants') {
        $sql="SELECT b.user_id, p.id person_id, COALESCE(NULLIF(p.first_name,''),u.first_name,b.contact_name) first_name,
                     COALESCE(NULLIF(p.last_name,''),u.last_name,'') last_name,
                     CASE WHEN :person_only='1' THEN p.email WHEN :account_only='1' THEN COALESCE(u.email,b.contact_email)
                          ELSE COALESCE(NULLIF(p.email,''),NULLIF(u.email,''),b.contact_email) END email,
                     p.member_number
              FROM booking_items bi JOIN bookings b ON b.id=bi.booking_id LEFT JOIN users u ON u.id=b.user_id
              LEFT JOIN people p ON p.id=CAST(JSON_UNQUOTE(JSON_EXTRACT(bi.metadata,'$.person_id')) AS UNSIGNED)
              WHERE bi.event_id=:event_id AND bi.is_withdrawn=0";
        $params=[':event_id'=>(int)($campaign['event_id']??0),':person_only'=>$strategy==='person_only'?'1':'0',':account_only'=>$strategy==='account_only'?'1':'0'];
    } else {
        $membershipJoin="LEFT JOIN membership_purchases mp ON mp.member_id=p.id AND mp.membership_year=:active_year AND mp.status<>'expired'
                         LEFT JOIN membership_types mt ON mt.id=mp.membership_type_id";
        $where=['u.email IS NOT NULL'];
        if ($preset==='all_members') $where[]='mp.id IS NOT NULL AND COALESCE(mp.allows_ride_entries_snapshot, mt.allows_ride_entries, 0)=1';
        if ($preset==='expired_members') $where[]="EXISTS (SELECT 1 FROM membership_purchases oldmp WHERE oldmp.member_id=p.id AND oldmp.membership_year<:expired_before) AND mp.id IS NULL";
        if ($preset==='non_members') $where[]="NOT EXISTS (SELECT 1 FROM membership_purchases anymp JOIN people anyp ON anyp.id=anymp.member_id LEFT JOIN membership_types anymt ON anymt.id=anymp.membership_type_id WHERE anyp.owner_user_id=u.id AND anymp.membership_year=:nonmember_year AND anymp.status<>'expired' AND COALESCE(anymp.allows_ride_entries_snapshot, anymt.allows_ride_entries, 0)=1)";
        $sql="SELECT u.id user_id,p.id person_id,COALESCE(NULLIF(p.first_name,''),u.first_name) first_name,
                    COALESCE(NULLIF(p.last_name,''),u.last_name) last_name,
                    CASE WHEN :person_only='1' THEN p.email WHEN :account_only='1' THEN u.email ELSE COALESCE(NULLIF(p.email,''),u.email) END email,
                    p.email person_email,u.email account_email,p.member_number,u.general_email_opt_in user_general,u.ride_notice_opt_in user_ride,
                    u.renewal_reminder_opt_in user_renewal,p.general_email_opt_in person_general,p.ride_notice_opt_in person_ride,
                    p.renewal_reminder_opt_in person_renewal
              FROM users u LEFT JOIN people p ON p.owner_user_id=u.id AND p.is_archived=0 {$membershipJoin}
              WHERE ".implode(' AND ',$where);
        $params=[':active_year'=>$year,':person_only'=>$strategy==='person_only'?'1':'0',':account_only'=>$strategy==='account_only'?'1':'0'];
        if($preset==='expired_members')$params[':expired_before']=$year;
        if($preset==='non_members')$params[':nonmember_year']=$year;
    }
    $stmt=$pdo->prepare($sql); $stmt->execute($params); return $stmt->fetchAll()?:[];
}

function emailCampaignSnapshotRecipients(PDO $pdo, int $campaignId): array
{
    ensureEmailCampaignTables($pdo); $stmt=$pdo->prepare('SELECT * FROM email_campaigns WHERE id=:id LIMIT 1');
    $stmt->execute([':id'=>$campaignId]); $campaign=$stmt->fetch(); if(!$campaign) return ['count'=>0,'skipped'=>0];
    $settings=getSiteSettings($pdo); $base=emailCampaignBaseUrl($settings); $event=emailCampaignEventMerge($pdo,(int)($campaign['event_id']??0),$base);
    $rows=emailCampaignRecipientRows($pdo,$campaign); $dedup=[]; $skipped=0;$strategy=(string)($campaign['address_strategy']??'person_first');
    foreach($rows as $row){
        $email=strtolower(trim((string)($row['email']??'')));
        $key=filter_var($email,FILTER_VALIDATE_EMAIL)?$email:'invalid:'.(int)($row['user_id']??0).':'.(int)($row['person_id']??0);
        $category=(string)$campaign['category'];
        $usesPerson=$strategy==='person_only'||($strategy==='person_first'&&filter_var(trim((string)($row['person_email']??'')),FILTER_VALIDATE_EMAIL));
        if($category==='general' && empty($row[$usesPerson?'person_general':'user_general'])){ $skipped++; continue; }
        if($category==='ride_notice' && empty($row[$usesPerson?'person_ride':'user_ride'])){ $skipped++; continue; }
        if($category==='renewal_reminder' && empty($row[$usesPerson?'person_renewal':'user_renewal'])){ $skipped++; continue; }
        if(isset($dedup[$key])) continue;
        $first=trim((string)($row['first_name']??'')); $last=trim((string)($row['last_name']??''));
        $dedup[$key]=array_merge($event,[
            'campaign_name'=>(string)$campaign['name'],'first_name'=>$first,'last_name'=>$last,'full_name'=>trim($first.' '.$last),
            'email'=>$email,'member_number'=>(string)($row['member_number']??''),'membership_year'=>(string)($campaign['membership_year']??date('Y')),
            'membership_url'=>$base.'/memberships','logbook_url'=>$base.'/logbooks','current_date'=>emailCampaignLocalNow()->format('j F Y'),
            '_user_id'=>(int)($row['user_id']??0),'_person_id'=>(int)($row['person_id']??0),
            '_address_source'=>$usesPerson?'person':'account',
        ]);
    }
    $pdo->prepare('DELETE FROM email_campaign_recipients WHERE campaign_id=:id AND status IN (\'pending\',\'skipped\')')->execute([':id'=>$campaignId]);
    $ins=$pdo->prepare("INSERT IGNORE INTO email_campaign_recipients (campaign_id,user_id,person_id,email,email_normalized,first_name,last_name,merge_json,tracking_token,unsubscribe_token,status) VALUES (:campaign,:user,:person,:email,:normalized,:first,:last,:merge,:tracking,:unsubscribe,'pending')");
    foreach($dedup as $email=>$merge){ $ins->execute([':campaign'=>$campaignId,':user'=>$merge['_user_id']?:null,':person'=>$merge['_person_id']?:null,':email'=>$merge['email'],':normalized'=>$email,':first'=>$merge['first_name']?:null,':last'=>$merge['last_name']?:null,':merge'=>json_encode($merge,JSON_UNESCAPED_SLASHES),':tracking'=>sha1(random_bytes(32)),':unsubscribe'=>sha1(random_bytes(32))]); }
    $count=(int)$pdo->query('SELECT COUNT(*) FROM email_campaign_recipients WHERE campaign_id='.(int)$campaignId)->fetchColumn();
    $pdo->prepare('UPDATE email_campaigns SET recipient_count=:count WHERE id=:id')->execute([':count'=>$count,':id'=>$campaignId]);
    return ['count'=>$count,'skipped'=>$skipped];
}

function emailCampaignRenderRecipient(array $campaign,array $recipient,array $settings): array
{
    $merge=json_decode((string)($recipient['merge_json']??''),true); if(!is_array($merge))$merge=[];
    $intro=emailCampaignMerge((string)($campaign['intro_html']??''),$merge); $outro=emailCampaignMerge((string)($campaign['outro_html']??''),$merge);
    $toText=static function(string $html): string { return trim(html_entity_decode(strip_tags(preg_replace('/<(?:br\\s*\\/?|\\/p|\\/div|\\/h[1-6])[^>]*>/i', "\n", $html) ?? $html), ENT_QUOTES | ENT_HTML5, 'UTF-8')); };
    $merge['weekly_intro']=$intro; $merge['weekly_outro']=$outro;
    $merge['weekly_intro_text']=$toText($intro); $merge['weekly_outro_text']=$toText($outro);
    $base=emailCampaignBaseUrl($settings);
    $unsubscribeToken=(string)($recipient['unsubscribe_token']??'');
    $merge['unsubscribe_url']=$base.'/email_unsubscribe.php'.($unsubscribeToken==='test'?'?preview=1':'?t='.rawurlencode($unsubscribeToken));
    $subject=emailCampaignMerge((string)$campaign['subject_template'],$merge);
    $structured=emailCampaignStructuredBody($campaign,$merge);
    $html=$structured['html']??emailCampaignMerge((string)$campaign['html_template'],$merge);
    $text=$structured['text']??emailCampaignMerge((string)($campaign['text_template']?:strip_tags((string)$campaign['html_template'])),$merge);
    $afterFooterHtml=''; $afterFooterText='';
    if((string)$campaign['category']!=='operational'){
        $afterFooterHtml='<div style="margin-top:18px;padding-top:14px;border-top:1px solid rgba(20,97,24,0.12);font-size:12px;color:#667;text-align:left;">You can <a href="'.h($merge['unsubscribe_url']).'">manage or unsubscribe from these emails</a>.</div>';
        $afterFooterText='Manage or unsubscribe: '.$merge['unsubscribe_url'];
    }
    $pixel=$base.'/email_open.php?t='.rawurlencode((string)$recipient['tracking_token']);
    if($base!==''&&strtolower((string)parse_url($base,PHP_URL_SCHEME))==='https')$afterFooterHtml.='<img src="'.h($pixel).'" width="1" height="1" alt="" style="display:block;width:1px;height:1px;border:0">';
    return ['subject'=>$subject,'html'=>$html,'text'=>$text,'after_footer_html'=>$afterFooterHtml,'after_footer_text'=>$afterFooterText];
}

function emailCampaignRecipientStillConsented(PDO $pdo,array $campaign,array $recipient): bool
{
    $category=(string)($campaign['category']??'general'); if($category==='operational')return true;
    $column=match($category){'ride_notice'=>'ride_notice_opt_in','renewal_reminder'=>'renewal_reminder_opt_in',default=>'general_email_opt_in'};
    $merge=json_decode((string)($recipient['merge_json']??''),true);$source=is_array($merge)?(string)($merge['_address_source']??'account'):'account';
    if($source==='person'&&!empty($recipient['person_id'])){$stmt=$pdo->prepare("SELECT {$column} FROM people WHERE id=:id AND is_archived=0 LIMIT 1");$stmt->execute([':id'=>(int)$recipient['person_id']]);return (bool)$stmt->fetchColumn();}
    if(!empty($recipient['user_id'])){$stmt=$pdo->prepare("SELECT {$column} FROM users WHERE id=:id LIMIT 1");$stmt->execute([':id'=>(int)$recipient['user_id']]);return (bool)$stmt->fetchColumn();}
    return false;
}

function processEmailCampaignBatch(PDO $pdo,int $campaignId,?callable $transport=null): array
{
    ensureEmailCampaignTables($pdo);
    $lock = emailCampaignLock($pdo, 'campaign:'.$campaignId);
    if (!$lock) return ['sent'=>0,'failed'=>0,'blocked'=>'Campaign processor already running.'];
    try {
        $settings=getSiteSettings($pdo);
        if((string)($settings['campaign_live_sending_enabled']??'0')!=='1') return ['sent'=>0,'failed'=>0,'blocked'=>'Campaign live sending is disabled.'];
        $stmt=$pdo->prepare("SELECT * FROM email_campaigns WHERE id=:id AND status IN ('scheduled','sending') AND live_send_approved=1 LIMIT 1"); $stmt->execute([':id'=>$campaignId]); $campaign=$stmt->fetch();
        if(!$campaign)return ['sent'=>0,'failed'=>0,'blocked'=>'Campaign is not approved for sending.'];
        $now = emailCampaignLocalNow();
        if (!empty($campaign['scheduled_at']) && new DateTimeImmutable((string)$campaign['scheduled_at'], new DateTimeZone('Europe/London')) > $now) {
            return ['sent'=>0,'failed'=>0,'blocked'=>'The scheduled time has not arrived.'];
        }
        if ((string)$campaign['campaign_type'] === 'weekly_ride_notice') {
            $state = weeklyRideNoticeState($pdo, $campaign, $now);
            if ($state['reasons']) return ['sent'=>0,'failed'=>0,'blocked'=>implode(' ', $state['reasons'])];
        }
        $automatedEventTypes=['event_entries_open_members','event_entries_open_non_members','event_entries_closing','weekly_ride_notice'];
        if(in_array((string)$campaign['campaign_type'],$automatedEventTypes,true)){
            if((string)$campaign['campaign_type']==='weekly_ride_notice'){ if((int)($campaign['recipient_count']??0)===0){$body=weeklyRideNoticeContent($pdo,emailCampaignBaseUrl($settings));$pdo->prepare('UPDATE email_campaigns SET html_template=:html,text_template=:text WHERE id=:id')->execute([':html'=>$body['html'],':text'=>$body['text'],':id'=>$campaignId]);emailCampaignSnapshotRecipients($pdo,$campaignId);$stmt->execute([':id'=>$campaignId]);$campaign=$stmt->fetch()?:$campaign;} }
            else { $eventStmt=$pdo->prepare("SELECT status,send_reminder_emails FROM events WHERE id=:id LIMIT 1");$eventStmt->execute([':id'=>(int)$campaign['event_id']]);$event=$eventStmt->fetch()?:[];
            if((string)($event['status']??'')!=='published'||empty($event['send_reminder_emails'])){
                $pdo->prepare("UPDATE email_campaigns SET status='cancelled' WHERE id=:id")->execute([':id'=>$campaignId]);
                return ['sent'=>0,'failed'=>0,'blocked'=>'Automated event reminders are disabled or the event is not published.'];
            }
            if((int)($campaign['recipient_count']??0)===0){
                emailCampaignSnapshotRecipients($pdo,$campaignId);
                $stmt->execute([':id'=>$campaignId]);$campaign=$stmt->fetch()?:$campaign;
            }
            }
        }
        if($transport===null && ($problem=campaignSendingProblem($pdo,'campaign'))!==''){
            $pdo->prepare("UPDATE email_campaigns SET status='paused',last_error=? WHERE id=?")->execute([$problem,$campaignId]);return ['sent'=>0,'failed'=>0,'blocked'=>$problem];
        }
        // Holding the campaign advisory lock means leftover claims belong to an interrupted worker.
        $orphan=$pdo->prepare("SELECT * FROM email_campaign_recipients WHERE campaign_id=? AND (status='sending' OR (status='pending' AND (attempt_count>0 OR sent_at IS NOT NULL OR email_log_id IS NOT NULL)))");$orphan->execute([$campaignId]);
        foreach($orphan->fetchAll() as $oldRecipient){
            $rid=(int)$oldRecipient['id'];$log=campaignFindEmailLog($pdo,'campaign_recipient_id',$rid);
            $meta=$log?json_decode((string)$log['meta_json'],true):[];
            if($oldRecipient['status']==='pending' && (int)$oldRecipient['attempt_count']===0 && !$oldRecipient['sent_at'] && $log && $log['status']==='failed' && ($meta['failure_scope']??'')==='campaign' && empty($meta['submission_uncertain']))continue;
            $out=campaignEmailOutcome($log,false);
            $pdo->prepare('UPDATE email_campaign_recipients SET status=?,error_message=?,email_log_id=?,sent_at=IF(?=1,COALESCE(sent_at,NOW()),sent_at) WHERE id=?')->execute([$out['status'],'Worker interrupted. '.$out['reason'],$log['id']??null,$out['status']==='sent'?1:0,(int)$rid]);
        }
        $limit=max(1,min(500,(int)$campaign['batch_size']));
        $pdo->prepare("UPDATE email_campaigns SET status='sending',started_at=COALESCE(started_at,NOW()),last_error=NULL WHERE id=?")->execute([$campaignId]);
        $rec=$pdo->prepare("SELECT * FROM email_campaign_recipients WHERE campaign_id=? AND status='pending' ORDER BY id LIMIT {$limit}");$rec->execute([$campaignId]);$sent=0;$failed=0;$skipped=0;$uncertain=0;$review=0;$blocked='';
        foreach($rec->fetchAll() as $recipient){
            $check=$pdo->prepare('SELECT status,live_send_approved FROM email_campaigns WHERE id=?');$check->execute([$campaignId]);$current=$check->fetch();
            if((getSiteSettings($pdo)['campaign_live_sending_enabled']??'0')!=='1' || !$current || !$current['live_send_approved'] || !in_array($current['status'],['sending','scheduled'],true)){$blocked='Sending disabled or campaign approval withdrawn.';break;}
            if($transport===null && ($problem=campaignSendingProblem($pdo,'campaign'))!==''){$blocked=$problem;break;}
            $claim=$pdo->prepare("UPDATE email_campaign_recipients SET status='sending',attempt_count=attempt_count+1 WHERE id=? AND status='pending' AND attempt_count=0 AND sent_at IS NULL");$claim->execute([(int)$recipient['id']]);if($claim->rowCount()!==1)continue;
            $entered=false;$outcome=['status'=>'failed','scope'=>'recipient','reason'=>'Recipient could not be prepared.','email_log_id'=>null];
            try{
                if(campaignOriginalAccepted($pdo,'campaign',$campaignId,$recipient))$outcome=['status'=>'skipped','reason'=>'The original delivery has acceptance evidence; retry suppressed.','email_log_id'=>null];
                elseif(!emailCampaignRecipientStillConsented($pdo,$campaign,$recipient))$outcome=['status'=>'unsubscribed','reason'=>'Preference withdrawn before delivery.','email_log_id'=>null];
                else{
                    if(!filter_var($recipient['email'],FILTER_VALIDATE_EMAIL))throw new RuntimeException('Recipient email is invalid; rejected before sending.');
                    $payload=emailCampaignRenderRecipient($campaign,$recipient,getSiteSettings($pdo));$emailSettings=getEmailSettings($pdo);
                    $entered=true;
                    if($transport!==null){$mock=$transport($campaign,$recipient,$payload);$outcome=is_array($mock)?$mock:['status'=>$mock?'sent':'failed','reason'=>$mock?'Accepted by simulated transport.':'Rejected by simulated transport.'];}
                    else send_logged_email($pdo,(string)$recipient['email'],subject_with_prefix($emailSettings,$payload['subject']),wrap_user_email_html($settings,$emailSettings,$payload['html'],$payload['after_footer_html']),wrap_user_email_text($settings,$emailSettings,$payload['text'],$payload['after_footer_text']),['kind'=>'campaign','campaign_id'=>$campaignId,'campaign_recipient_id'=>(int)$recipient['id']],[],[],$outcome);
                }
            }catch(PDOException $e){throw $e;}
            catch(Throwable $e){$outcome=['status'=>$entered?'uncertain':'failed','scope'=>'recipient','reason'=>$e->getMessage(),'email_log_id'=>$outcome['email_log_id']??null];}
            $status=$outcome['status'];$reason=$outcome['reason']??'Delivery needs review.';
            if(($outcome['scope']??'recipient')==='campaign' && $status==='failed'){
                $pdo->prepare("UPDATE email_campaign_recipients SET status='pending',attempt_count=0,error_message=?,email_log_id=? WHERE id=?")->execute([$reason,$outcome['email_log_id']??null,(int)$recipient['id']]);$blocked=$reason;break;
            }
            if(!in_array($status,['sent','failed','uncertain','needs_review','unsubscribed','skipped'],true))$status='uncertain';
            $pdo->prepare('UPDATE email_campaign_recipients SET status=?,email_log_id=?,sent_at=IF(?=1,NOW(),sent_at),error_message=? WHERE id=?')->execute([$status,$outcome['email_log_id']??null,$status==='sent'?1:0,$status==='sent'?null:$reason,(int)$recipient['id']]);
            if($status==='sent')$sent++;elseif($status==='failed')$failed++;elseif($status==='uncertain')$uncertain++;elseif($status==='needs_review')$review++;else $skipped++;
        }
        $counts=campaignDeliveryReport($pdo,'campaign',$campaignId)['counts'];
        $pdo->prepare('UPDATE email_campaigns SET sent_count=?,failed_count=? WHERE id=?')->execute([$counts['sent'],$counts['failed'],$campaignId]);
        if($blocked!=='')$pdo->prepare("UPDATE email_campaigns SET status='paused',last_error=? WHERE id=?")->execute([$blocked,$campaignId]);
        elseif($counts['pending']===0)campaignComplete($pdo,'campaign',$campaignId);
        return ['sent'=>$sent,'skipped'=>$skipped,'failed'=>$failed,'uncertain'=>$uncertain,'review'=>$review,'blocked'=>$blocked];
    }catch(Throwable $e){
        $message=$e instanceof PDOException?'Campaign infrastructure failed. Interrupted attempts require review.':$e->getMessage();
        try{$pdo->prepare("UPDATE email_campaigns SET status='paused',last_error=? WHERE id=?")->execute([$message,$campaignId]);}catch(Throwable $ignored){}
        return ['sent'=>0,'failed'=>0,'blocked'=>$message];
    } finally { emailCampaignUnlock($pdo, $lock); }
}

function processDueEmailCampaigns(PDO $pdo): array
{
    ensureEmailCampaignTables($pdo); ensureWeeklyRideNoticeCampaign($pdo); $now=emailCampaignLocalNow()->format('Y-m-d H:i:s');
    $stmt=$pdo->prepare("SELECT id FROM email_campaigns WHERE status IN ('scheduled','sending') AND live_send_approved=1 AND (scheduled_at IS NULL OR scheduled_at<=:now) AND (campaign_type<>'weekly_ride_notice' OR scheduled_at>=:today OR status='sending') ORDER BY id LIMIT 20");$stmt->execute([':now'=>$now,':today'=>emailCampaignLocalNow()->format('Y-m-d').' 00:00:00']);
    $out=[];foreach($stmt->fetchAll(PDO::FETCH_COLUMN) as $id)$out[(int)$id]=processEmailCampaignBatch($pdo,(int)$id);return $out;
}
