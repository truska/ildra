<?php
declare(strict_types=1);
require_once __DIR__.'/finance.php';
require_once __DIR__.'/admin_actions.php';

function entryCreditAllowed(PDO $pdo, array $actor): bool
{
    $role = strtolower((string)($actor['role'] ?? ''));
    return in_array($role, ['developer','superadmin','admin'], true)
        && adminActionAllowed($pdo, 'finance.adjust_balance', $role);
}

function entryCreditRecord(PDO $pdo, int $eventId, int $itemId): ?array
{
    $q = $pdo->prepare('SELECT bi.id,bi.event_id,bi.price,bi.booking_id,bi.metadata,
        b.booking_ref,b.user_id,u.first_name,u.last_name,u.email,e.title AS event_title
        FROM booking_items bi JOIN bookings b ON b.new_id=bi.booking_id
        JOIN users u ON u.id=b.user_id AND u.is_archived=0
        JOIN events e ON e.id=bi.event_id
        WHERE bi.id=? AND bi.event_id=? AND COALESCE(bi.is_withdrawn,0)=0');
    $q->execute([$itemId,$eventId]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

function applyEntryCredit(PDO $pdo, array $actor, int $eventId, int $itemId, string $amountRaw, string $reason, string $token, array &$alerts): ?array
{
    if (!entryCreditAllowed($pdo,$actor)) {
        $alerts[]=['type'=>'danger','message'=>'You do not have permission to adjust account balances.'];
        return null;
    }
    $expected=(string)($_SESSION['entry_credit_tokens'][$itemId]??'');
    if ($expected==='' || !hash_equals($expected,$token)) {
        $alerts[]=['type'=>'danger','message'=>'This credit form has already been used or has expired. Please refresh the entry list.'];
        return null;
    }
    // Use the booking account and identifiers from storage, never posted account IDs.
    $record=entryCreditRecord($pdo,$eventId,$itemId);
    if (!$record) {
        $alerts[]=['type'=>'danger','message'=>'This entry has no available booking account to credit.'];
        return null;
    }
    $reason=trim($reason);
    if (!preg_match('/^\d+(?:\.\d{1,2})?$/D',trim($amountRaw)) || (float)$amountRaw<=0 || (float)$amountRaw>9999999999.99) {
        $alerts[]=['type'=>'danger','message'=>'Enter a credit amount greater than zero, with at most two decimal places.'];
    }
    if ($reason==='' || strlen($reason)>255) $alerts[]=['type'=>'danger','message'=>'Enter a reason of no more than 255 characters.'];
    if ($alerts) return null;
    $amount=round((float)$amountRaw,2);
    $rider=json_decode((string)($record['metadata']??''),true);
    $metadata=[
        'event_id'=>$eventId,'event_title'=>$record['event_title'],
        'booking_item_id'=>$itemId,'booking_id'=>(int)$record['booking_id'],
        'booking_ref'=>$record['booking_ref'],'user_id'=>(int)$record['user_id'],
        'rider_name'=>(string)($rider['rider_name']??''),
        'actor'=>$actor['email']??'', 'actor_user_id'=>(int)($actor['id']??0),
        'actor_name'=>trim(($actor['first_name']??'').' '.($actor['last_name']??'')),
        'source'=>'event_entry_credit',
    ];
    if (!record_finance_transaction($pdo,[
        'user_id'=>(int)$record['user_id'],'type'=>'manual_credit','amount'=>$amount,
        'reference'=>$record['booking_ref'],'notes'=>$reason,'metadata'=>$metadata,
        'submission_key'=>'entry-credit:'.hash('sha256',$token),
    ],$alerts)) return null;
    unset($_SESSION['entry_credit_tokens'][$itemId]);
    adminAuditLog($pdo,'finance.entry_credit',$actor,'booking_item',$itemId,[
        'amount'=>$amount,'reason'=>$reason,'event_id'=>$eventId,'booking_ref'=>$record['booking_ref'],
        'credited_user_id'=>(int)$record['user_id'],
    ]);
    return $record+['credit_amount'=>$amount];
}
