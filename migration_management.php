<?php
declare(strict_types=1);

function migrationManagementAllowed(array $actor): bool
{
    return in_array(strtolower((string)($actor['role']??'')),['developer','superadmin','admin','manager'],true);
}

function migrationManagementProgressOptions(): array
{
    return ['no_record'=>'No migration record','not_started'=>'Not started','in_progress'=>'In progress','completed'=>'Completed','closed'=>'Closed / declined','restart'=>'Restart on next login'];
}

function migrationManagementInvitationOptions(): array
{
    return ['sent'=>'Invitation sent (at least once)','not_sent'=>'No successful send recorded','never'=>'No invitation prepared','failed'=>'Latest send failed','pending'=>'Latest send pending','uncertain'=>'Latest send uncertain','cancelled'=>'Invitation cancelled','expired'=>'Invitation expired'];
}

/** Read stored progress without calling onboarding helpers that advance or normalise the journey. */
function migrationManagementRows(PDO $pdo, string $population='candidates', ?DateTimeImmutable $now=null): array
{
    $now??=new DateTimeImmutable('now',new DateTimeZone('Europe/London'));
    $users=$pdo->query('SELECT u.id,u.first_name,u.last_name,u.email,u.is_archived,e.user_id AS enrolled_user_id,e.current_step,e.started_at,e.completed_at
        FROM users u LEFT JOIN migration_enrolments e ON e.user_id=u.id ORDER BY u.last_name,u.first_name,u.id')->fetchAll(PDO::FETCH_ASSOC);
    $invitations=$pdo->query('SELECT id,user_id,email,delivery_status,sent_at,expires_at,used_at,revoked_at FROM migration_invitations ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $history=[];
    foreach($invitations as $invitation) {
        $uid=(int)$invitation['user_id'];
        $history[$uid]['latest']=$invitation;
        if(!empty($invitation['sent_at'])){
            $history[$uid]['sent']=true;
            if($invitation['sent_at']>($history[$uid]['last_sent']??''))$history[$uid]['last_sent']=$invitation['sent_at'];
        }
    }
    $rows=[];$progressOptions=migrationManagementProgressOptions();
    foreach($users as $user) {
        $uid=(int)$user['id'];$state=$history[$uid]??[];$latest=$state['latest']??null;
        $hasHistory=$user['enrolled_user_id']!==null||$latest!==null;
        // Same active-account pool as the existing migration campaign, plus archived history.
        if($population==='history' && !$hasHistory)continue;
        if(!empty($user['is_archived']) && !$hasHistory)continue;
        $progress=!empty($user['completed_at'])?'completed':match(true){
            $user['current_step']==='declined'=>'closed',
            $user['current_step']==='restart'=>'restart',
            !empty($user['started_at'])=>'in_progress',
            $hasHistory=>'not_started',
            default=>'no_record',
        };
        $delivery=(string)($latest['delivery_status']??'');
        $sent=!empty($state['sent']);
        $cancelled=$delivery==='cancelled';
        $expired=false;
        if($latest && empty($latest['used_at']) && empty($latest['revoked_at']) && !empty($latest['expires_at'])) {
            try{$expired=new DateTimeImmutable($latest['expires_at'],new DateTimeZone('Europe/London'))<$now;}catch(Exception $e){/* Invalid stored dates remain visible for review, not guessed expired. */}
        }
        $invitationLabel=match($delivery){
            'sent'=>'Invitation sent','failed'=>'Latest send failed','pending'=>'Send pending','uncertain'=>'Send uncertain','cancelled'=>'Invitation cancelled',
            ''=>'No invitation prepared',default=>'Delivery status: '.$delivery,
        };
        if($latest && $delivery==='sent') {
            if($progress==='completed')$invitationLabel.=' · setup completed';
            elseif(!empty($latest['used_at']))$invitationLabel.=' · link used';
            elseif($expired)$invitationLabel.=' · link expired';
            elseif(!empty($latest['revoked_at']))$invitationLabel.=' · link revoked';
        }
        // A failed/uncertain reminder can coexist with a previously successful invitation.
        if($sent && $delivery!=='sent')$invitationLabel.=' · previously sent';
        $rows[]=[
            'id'=>$uid,'first_name'=>(string)$user['first_name'],'last_name'=>(string)$user['last_name'],'email'=>(string)$user['email'],
            'progress'=>$progress,'progress_label'=>$progressOptions[$progress],
            'invitation'=>$invitationLabel,'sent'=>$sent,'delivery'=>$delivery,'has_invitation'=>$latest!==null,
            'cancelled'=>$cancelled,'expired'=>$expired,'started_at'=>$user['started_at'],'completed_at'=>$user['completed_at'],
            'last_sent'=>$state['last_sent']??null,'is_archived'=>(int)$user['is_archived'],
            'account_status'=>!empty($user['is_archived'])?'Archived':'Active',
            'invited_email'=>(string)($latest['email']??''),
        ];
    }
    return $rows;
}

function migrationManagementInvitationMatches(array $row,string $filter): bool
{
    return match($filter){
        'sent'=>$row['sent'],'not_sent'=>!$row['sent'],'never'=>!$row['has_invitation'],
        'failed','pending','uncertain'=>$row['delivery']===$filter,
        'cancelled'=>$row['cancelled'],'expired'=>$row['expired'],default=>true,
    };
}

function migrationManagementColumns(): array
{
    $columns=[
        'first_name'=>['label'=>'First name','sortable'=>true,'filter'=>'text'],
        'last_name'=>['label'=>'Surname','sortable'=>true,'filter'=>'text'],
        'email'=>['label'=>'Email address','sortable'=>true,'filter'=>'text'],
        'progress'=>['label'=>'Migration status','sortable'=>true,'filter'=>'select','options'=>migrationManagementProgressOptions(),'sort_value'=>static fn($r)=>$r['progress_label'],
            'filter_match'=>static fn($row,$filter)=>$filter==='not_started'?in_array($row['progress'],['not_started','no_record'],true):$row['progress']===$filter],
        'invitation'=>['label'=>'Invitation email','sortable'=>true,'filter'=>'select','options'=>migrationManagementInvitationOptions(),
            'filter_match'=>static fn($row,$filter)=>migrationManagementInvitationMatches($row,$filter)],
        'last_sent'=>['label'=>'Last emailed','sortable'=>true,'filter'=>'date','filter_match'=>static fn($row,$filter)=>substr((string)$row['last_sent'],0,10)===$filter],
        'completed_at'=>['label'=>'Completed','sortable'=>true,'filter'=>'date','filter_match'=>static fn($row,$filter)=>substr((string)$row['completed_at'],0,10)===$filter],
        'account_status'=>['label'=>'Account','sortable'=>true,'filter'=>'select','options'=>['Active'=>'Active','Archived'=>'Archived']],
    ];
    foreach($columns as &$column)$column['form']='migration-management-filters';unset($column);
    return $columns;
}
