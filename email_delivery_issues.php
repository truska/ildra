<?php
declare(strict_types=1);
require_once __DIR__.'/admin_actions.php';
require_once __DIR__.'/email_delivery_status.php';

function emailIssuesAllowed(array $actor): bool
{
    return in_array(strtolower((string)($actor['role'] ?? '')), ['developer','superadmin','admin','manager'], true);
}

function emailIssuesTypes(): array
{
    return ['nonexistent'=>'Nonexistent address','permanent'=>'Other permanent failure','temporary'=>'Temporary failure','unclear'=>'Unclear failure'];
}

/** Require explicit evidence; a bare 550 or missing delivery receipt proves no missing mailbox. */
function emailIssuesClassify(string $event, string $reason, bool $ambiguous = false): string
{
    if ($ambiguous) return 'unclear';
    if ($event === 'invalid' || preg_match('/\b5\.1\.1\b|bounceSubType:\s*NoEmail\b/i', $reason)) return 'nonexistent';
    if ($event === 'delayed' || preg_match('/\b4\.\d{1,3}\.\d{1,3}\b|bounceType:\s*Transient\b|mailbox\s+(?:is\s+)?full|MailboxFull|temporar(?:y|ily)/i', $reason)) return 'temporary';
    if ($reason === 'Recipient email is not valid.') return 'permanent';
    if (preg_match('/\b5\.\d{1,3}\.\d{1,3}\b|bounceType:\s*Permanent\b/i', $reason) || in_array($event,['complaint','rejected','rendering_failed'],true)) return 'permanent';
    return 'unclear';
}

function emailIssuesReasons(): array
{
    return ['mailbox_full'=>'Mailbox full','nonexistent'=>'Nonexistent address','permanent'=>'Permanent bounce / failure',
        'temporary'=>'Temporary / transient bounce','connection'=>'Connection failed','invalid_syntax'=>'Invalid email format',
        'complaint'=>'Spam complaint','rejected'=>'Message rejected','rendering'=>'Message rendering failed','unclear'=>'Unclear failure'];
}

/** Display the useful part of a diagnostic, keeping the complete evidence available in Details. */
function emailIssuesReasonCode(string $event,string $reason,bool $ambiguous=false): string
{
    if($ambiguous)return 'unclear';
    if(emailIssuesClassify($event,$reason)==='nonexistent')return 'nonexistent';
    if(preg_match('/mailbox\s+(?:is\s+)?full|MailboxFull|\b[45]\.2\.2\b|quota\s+(?:exceeded|full)/i',$reason))return 'mailbox_full';
    if(preg_match('/connection\s+(?:failed|refused|timed\s*out)|failed\s+to\s+(?:establish|connect)|could\s+not\s+(?:connect|establish)|unable\s+to\s+connect|network\s+is\s+unreachable|php_network_getaddresses|name\s+or\s+service\s+not\s+known/i',$reason))return 'connection';
    if($reason==='Recipient email is not valid.')return 'invalid_syntax';
    if($event==='complaint')return 'complaint';
    if($event==='rejected')return 'rejected';
    if($event==='rendering_failed')return 'rendering';
    return emailIssuesClassify($event,$reason);
}

/** Asterisks separate ordered substrings, without accepting arbitrary regular expressions. */
function emailIssuesSearchMatches(string $text,string $query): bool
{
    $offset=0;
    foreach(explode('*',$query) as $part){
        if($part==='')continue;
        $found=mb_stripos($text,$part,$offset,'UTF-8');
        if($found===false)return false;
        $offset=$found+mb_strlen($part,'UTF-8');
    }
    return true;
}

/** Show a shared Account/Person name once, while retaining every record for confirmation/audit. */
function emailIssuesNames(array $records): array
{
    $names=[];
    foreach($records as $record){
        $name=trim((string)preg_replace('/\s+/u',' ',$record['name']));
        if($name==='')continue;
        $key=mb_strtolower($name,'UTF-8');
        $priority=(empty($record['archived'])?4:0)+($record['table']==='people'?2:0);
        if(!isset($names[$key])||$priority>$names[$key]['priority'])$names[$key]=['name'=>$name,'record'=>$record,'priority'=>$priority];
    }
    return array_values($names);
}

function emailIssuesAddress(string $email): string { return mb_strtolower(trim($email), 'UTF-8'); }

/** Read recorded adverse events and explicit submission/bounce errors only; never infer from silence. */
function emailIssuesEvidence(PDO $pdo): array
{
    $events = $pdo->query("SELECT e.id,e.email_log_id,e.provider_message_id,e.recipient,e.event_type,e.detail,e.occurred_at,l.subject,l.to_email
        FROM email_delivery_events e JOIN email_log l ON l.id=e.email_log_id
        WHERE e.event_type IN ('invalid','bounced','delayed','complaint','rejected','rendering_failed')
        ORDER BY e.occurred_at,e.id")->fetchAll(PDO::FETCH_ASSOC);
    $rows=[];
    foreach ($events as $e) {
        $to=array_map('emailIssuesAddress',explode(',',(string)$e['to_email']));
        if(!in_array(emailIssuesAddress((string)$e['recipient']),$to,true))continue;
        $rows[]=['email'=>emailIssuesAddress((string)$e['recipient']), 'type'=>emailIssuesClassify($e['event_type'],(string)$e['detail']),
            'reason_code'=>emailIssuesReasonCode($e['event_type'],(string)$e['detail']),
            'reason'=>trim((string)$e['detail']) ?: emailDeliveryEventLabel($e['event_type']), 'at'=>$e['occurred_at'],
            'log_id'=>(int)$e['email_log_id'], 'mailing'=>(string)($e['subject'] ?? ''),
            'attempt'=>!empty($e['email_log_id'])?'log:'.$e['email_log_id']:'ses:'.$e['provider_message_id'], 'source'=>'SES feedback'];
    }
    $submissions=$pdo->query("SELECT id,status,to_email,cc,bcc,subject,error_message,meta_json,created_at FROM email_log WHERE status IN ('failed','bounced')")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($submissions as $log) {
        $meta=json_decode((string)$log['meta_json'],true) ?: [];
        $addresses=[];$envelope=[];
        foreach (['to_email','cc','bcc'] as $field) foreach (explode(',',(string)($log[$field]??'')) as $email) {
            $email=emailIssuesAddress($email);if($email==='')continue;
            $envelope[$email]=true;
            if($field==='to_email')$addresses[$email]=true;
        }
        // A message-level error with several recipients cannot tell us whether To or CC/BCC failed.
        // Wait for recipient-specific feedback rather than blaming the To address for a CC bounce.
        if(count($envelope)!==1 || count($addresses)!==1)continue;
        $reason=trim((string)$log['error_message']) ?: 'Submission failed; no diagnostic recorded.';
        $ambiguous=!empty($meta['submission_uncertain']);
        foreach ($addresses as $email=>$_) {
            $rows[]=['email'=>$email,'type'=>emailIssuesClassify($log['status'],$reason,$ambiguous),'reason_code'=>emailIssuesReasonCode($log['status'],$reason,$ambiguous),'reason'=>$reason,
                'at'=>$meta['bounce']['processed_at']??$log['created_at'], 'log_id'=>(int)$log['id'],'mailing'=>(string)$log['subject'],
                'attempt'=>'log:'.$log['id'],'source'=>$log['status']==='bounced'?'Mailbox bounce log':'Submission log',
                'ambiguous'=>$ambiguous];
        }
    }
    return $rows;
}

/** Exact address matches only, including archived records (labelled in the UI). Ownership is not consent. */
function emailIssuesRecords(PDO $pdo, array $addresses, bool $lock=false): array
{
    if (!$addresses) return [];
    $records=[];$in=implode(',',array_fill(0,count($addresses),'?'));
    $suffix=$lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    foreach (['users'=>'Account','people'=>'Person'] as $table=>$label) {
        $s=$pdo->prepare("SELECT id,email,first_name,last_name,is_archived,general_email_opt_in,ride_notice_opt_in,renewal_reminder_opt_in FROM $table WHERE LOWER(TRIM(email)) IN ($in) ORDER BY id".$suffix);
        $s->execute(array_values($addresses));
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $email=emailIssuesAddress($row['email']);
            $records[$email][]=['table'=>$table,'kind'=>$label,'id'=>(int)$row['id'],'email'=>$row['email'],
                'name'=>trim($row['first_name'].' '.$row['last_name']),'archived'=>(int)$row['is_archived'],
                'flags'=>array_map('intval',array_intersect_key($row,array_flip(['general_email_opt_in','ride_notice_opt_in','renewal_reminder_opt_in'])))];
        }
    }
    return $records;
}

/** Filters apply to recorded failures before grouping: counts/latest refer to the matching evidence. */
function emailIssuesList(PDO $pdo, array $filters, int $page=1, int $perPage=25): array
{
    $evidence=emailIssuesEvidence($pdo);$mailings=[];$groups=[];
    foreach ($evidence as $row) if ($row['mailing']!=='') $mailings[$row['mailing']]=$row['mailing'];
    natcasesort($mailings);
    foreach ($evidence as $row) {
        if (!empty($filters['reason']) && $row['reason_code']!==$filters['reason']) continue;
        if (!empty($filters['type']) && $row['type']!==$filters['type']) continue;
        if (!empty($filters['mailing']) && $row['mailing']!==$filters['mailing']) continue;
        $day=substr($row['at'],0,10);
        if (!empty($filters['date_from']) && $day<$filters['date_from']) continue;
        if (!empty($filters['date_to']) && $day>$filters['date_to']) continue;
        $email=$row['email'];
        if (!isset($groups[$email])) $groups[$email]=['email'=>$email,'latest'=>$row,'attempts'=>[],'mailings'=>[]];
        $groups[$email]['attempts'][$row['attempt']]=true;
        if ($row['log_id']) $groups[$email]['mailings'][$row['log_id']]=$row['mailing'];
        // Prefer recipient feedback over a submission error for an identical timestamp.
        if ($row['at']>$groups[$email]['latest']['at']) $groups[$email]['latest']=$row;
    }
    // Chunk exact-match queries to keep parameter counts bounded for larger migration logs.
    $records=[];
    foreach (array_chunk(array_keys($groups),200) as $chunk) $records+=emailIssuesRecords($pdo,$chunk);
    foreach ($groups as $email=>&$group) {
        $group['records']=$records[$email]??[];$group['count']=count($group['attempts']);
        $group['names']=emailIssuesNames($group['records']);
        $choices=array_unique(array_map(static fn($r)=>$r['flags']['ride_notice_opt_in'],$group['records']));
        $group['preference']=!$choices?'':(count($choices)>1?'Mixed':(reset($choices)?'On':'Off'));
    }
    unset($group);
    $q=trim((string)($filters['q']??''));
    if ($q!=='') $groups=array_filter($groups,static function(array $group) use($q):bool {
        $haystack=$group['email'].' '.emailIssuesReasons()[$group['latest']['reason_code']].' '.$group['latest']['reason'].' '.implode(' ',$group['mailings']);
        foreach($group['records'] as $record) $haystack.=' '.$record['name'].' '.$record['kind'].' #'.$record['id'];
        return emailIssuesSearchMatches($haystack,$q);
    });
    $groups=array_values($groups);
    usort($groups,static fn($a,$b)=>strcmp($b['latest']['at'],$a['latest']['at']) ?: strcmp($a['email'],$b['email']));
    $total=count($groups);$perPage=max(1,min(100,$perPage));$pages=max(1,(int)ceil($total/$perPage));$page=max(1,min($page,$pages));
    return ['rows'=>array_slice($groups,($page-1)*$perPage,$perPage),'total'=>$total,'pages'=>$pages,'page'=>$page,'mailings'=>$mailings];
}

function emailIssuesPageToken(array &$session, array $rows, int $actorId): string
{
    $now=time();
    $session['email_issue_pages']=array_filter($session['email_issue_pages']??[],static fn($p)=>$p['expires']>$now);
    $session['email_issue_pages']=array_slice($session['email_issue_pages'],-9,null,true);
    $token=bin2hex(random_bytes(16));
    $session['email_issue_pages'][$token]=['scope'=>'to_only','actor'=>$actorId,'expires'=>$now+1800,'addresses'=>array_column($rows,'email')];
    return $token;
}

/** Server-held selection and record snapshots make the confirmation exact and one-use. */
function emailIssuesPost(PDO $pdo, array $actor, array $post, array &$session, bool $csrfValid): array
{
    if (!emailIssuesAllowed($actor) || !empty($session['act_as_original_user'])) throw new RuntimeException('You do not have permission to change these preferences.');
    if (!$csrfValid) throw new RuntimeException('Invalid or missing CSRF token.');
    $action=$post['action']??'';
    if ($action==='review') {
        $page=$session['email_issue_pages'][(string)($post['page_token']??'')]??null;
        if (!$page || ($page['scope']??'')!=='to_only' || $page['expires']<time() || $page['actor']!==(int)$actor['id']) throw new RuntimeException('The list has expired. Refresh and select the addresses again.');
        $selected=$post['addresses']??[];
        if (!is_array($selected) || !$selected || count($selected)>100) throw new RuntimeException('Select at least one address on this page.');
        foreach($selected as $email) if (!is_string($email) || !in_array($email,$page['addresses'],true)) throw new RuntimeException('Selection must come from the current page.');
        $selected=array_values(array_unique($selected));sort($selected);
        $records=emailIssuesRecords($pdo,$selected);
        if (!$records) throw new RuntimeException('No matching account or Person records.');
        $token=bin2hex(random_bytes(16));
        $review=['scope'=>'to_only','token'=>$token,'actor'=>(int)$actor['id'],'expires'=>time()+1800,'addresses'=>$selected,'records'=>$records];
        // Keep one outstanding review per session, replacing any abandoned review.
        $session['email_issue_review']=$review;
        return ['review'=>$review];
    }
    if ($action!=='confirm') throw new RuntimeException('Unknown action.');
    $review=$session['email_issue_review']??null;
    if (!$review || ($review['scope']??'')!=='to_only' || $review['expires']<time() || $review['actor']!==(int)$actor['id'] || !hash_equals($review['token'],(string)($post['review_token']??''))) throw new RuntimeException('The confirmation has expired or was already used. Select the addresses again.');
    $reason=trim((string)($post['reason']??''));
    if ($reason==='' || mb_strlen($reason)>1000) throw new RuntimeException('Enter a reason of 1–1,000 characters.');
    // Prepare outside the transaction; the required audit write must commit with preferences.
    ensureAdminAuditLogTable($pdo);
    $pdo->beginTransaction();
    try {
        $records=emailIssuesRecords($pdo,$review['addresses'],true);
        if ($records!==$review['records']) throw new RuntimeException('Matching records or preferences have changed. Refresh and review the selection again.');
        $changed=0;
        foreach ($records as $email=>$matches) foreach ($matches as $record) {
            if (!array_sum($record['flags'])) continue;
            $table=$record['table'];
            // Same three linked flags as account/Person saving and existing unsubscribe behaviour.
            $s=$pdo->prepare("UPDATE $table SET general_email_opt_in=0,ride_notice_opt_in=0,renewal_reminder_opt_in=0,updated_at=CURRENT_TIMESTAMP WHERE id=? AND LOWER(TRIM(email))=?");
            $s->execute([$record['id'],$email]);
            adminAuditLog($pdo,'email_delivery_issues.preferences_off',$actor,$table==='users'?'user':'person',$record['id'],[
                'section'=>'email_delivery_issues','actor_name'=>trim(($actor['first_name']??'').' '.($actor['last_name']??'')),
                'actor_email'=>$actor['email']??'','actor_role'=>$actor['role']??'','email'=>$email,'reason'=>$reason,
                'affected_record'=>['type'=>$record['kind'],'id'=>$record['id'],'name'=>$record['name']],
                'before'=>$record['flags'],'after'=>array_fill_keys(array_keys($record['flags']),0),
            ],true);
            $changed++;
        }
        $pdo->commit();unset($session['email_issue_review']);
        return ['changed'=>$changed];
    } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack();throw $e; }
}
