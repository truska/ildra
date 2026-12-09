<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404);exit; }
// Reuse the existing isolated SQLite/temporary-MariaDB finance fixtures and regressions.
require __DIR__.'/test_stripe_fulfilment.php';
function seedCollectionMode(PDO $pdo,string $scope,bool $live): void {
    foreach(['finance_transactions','booking_items','bookings'] as $table)$pdo->exec('DELETE FROM '.$table);
    $meta=['livemode'=>$live,'stripe_fee'=>2,'stripe_payment_intent'=>'pi_fixture','stripe_session_id'=>'cs_'.($live?'live':'test').'_fixture'];
    $type=$scope==='miscellaneous'?'payment_stripe_misc':'payment_stripe';
    if($scope==='events')$meta['event_id']=36;
    $pdo->prepare("INSERT INTO finance_transactions(id,user_id,type,amount,reference,metadata,created_at) VALUES(9001,1,?,100,'MODE-FIXTURE',?,'2026-10-15 12:00:00')")->execute([$type,json_encode($meta)]);
    $pdo->exec("INSERT INTO bookings VALUES(1,'MODE-FIXTURE')");
    $pdo->prepare('INSERT INTO booking_items VALUES(1,1,?,100,?)')->execute([$scope==='memberships_logbooks'?'membership':'ride',$scope==='events'?36:null]);
}
foreach(['sk','rk'] as $kind)foreach(['test','live'] as $mode)foreach(['memberships_logbooks','events','miscellaneous'] as $scope){
    $live=$mode==='live';$cfg=['secret_key'=>$kind.'_'.$mode.'_fixture','publishable_key'=>'pk_'.$mode.'_fixture','currency'=>'gbp'];
    $bucket=$scope==='events'?'36':'2026-10';seedCollectionMode($pdo,$scope,$live);
    $posts=0;$creates=0;$modeCalls=[];$remote=[];$idempotency=[];$timeoutNext=false;
    $mock=function($method,$path,$params,$key)use($pdo,$live,&$posts,&$creates,&$modeCalls,&$remote,&$idempotency,&$timeoutNext){
        $modeCalls[]=[$method,$path,$params,$key];
        if($path==='/v1/balance')return ['ok'=>true,'data'=>['livemode'=>$live,'available'=>[['currency'=>'gbp','amount'=>100000,'source_types'=>['card'=>100000]]]]];
        if($method==='GET')return ['ok'=>true,'data'=>$remote[basename($path)]];
        $posts++;
        $s=$pdo->prepare("SELECT metadata FROM finance_transactions WHERE type='stripe_payout' AND JSON_UNQUOTE(JSON_EXTRACT(metadata,'$.stripe_idempotency_key'))=?");$s->execute([$key]);$saved=json_decode((string)$s->fetchColumn(),true);
        check(is_array($saved)&&$saved['livemode']===$live&&$saved['stripe_params']===$params,'Reservation must be durable and mode-pinned before Stripe POST');
        if(!isset($idempotency[$key])){
            $creates++;$id='po_fixture'.$creates;$idempotency[$key]=$id;
            $remote[$id]=['id'=>$id,'amount'=>$params['amount'],'currency'=>'gbp','livemode'=>$live,'status'=>'pending','arrival_date'=>time()+86400];
        }
        if($timeoutNext){$timeoutNext=false;return ['ok'=>false,'error'=>'Mock timeout after provider accepted request'];}
        return ['ok'=>true,'data'=>$remote[$idempotency[$key]]];
    };
    $key=bin2hex(random_bytes(16));
    if($live){$before=count($modeCalls);rejected(fn()=>finance_month_collect($pdo,$cfg,$bucket,2000,$key,'','fixture',$mock,$scope),'Live collection without money confirmation');check(count($modeCalls)===$before,'Unconfirmed live collection contacted provider');}
    $r=finance_month_collect($pdo,$cfg,$bucket,2000,$key,'First','fixture',$mock,$scope,$live);
    check($r['metadata']['livemode']===$live && $r['metadata']['stripe_status']==='pending','Correct live/test reservation and payout');
    finance_month_collect($pdo,$cfg,$bucket,9999,$key,'Changed','fixture',$mock,$scope,$live);
    check($creates===1&&$posts===1,'Duplicate collection must retrieve existing payout, never POST twice');
    $unknownKey=bin2hex(random_bytes(16));$timeoutNext=true;
    $u=finance_month_collect($pdo,$cfg,$bucket,500,$unknownKey,'Original retry notes','fixture',$mock,$scope,$live);
    check($u['metadata']['stripe_status']==='unknown','Uncertain payout remains reserved');
    $before=count($modeCalls);
    rejected(fn()=>finance_month_collect($pdo,$cfg,$bucket,100,bin2hex(random_bytes(16)),'','fixture',$mock,$scope,$live),'Uncertain payout did not block another request');
    check(count($modeCalls)===$before,'Blocked duplicate contacted Stripe');
    $other=$cfg;$other['secret_key']=$kind.'_'.($live?'test':'live').'_fixture';$other['publishable_key']='pk_'.($live?'test':'live').'_fixture';
    rejected(fn()=>finance_month_collect($pdo,$other,$bucket,500,$unknownKey,'','fixture',$mock,$scope,true),'Retry accepted a different payment mode');
    $other=$cfg;$other['currency']='usd';
    rejected(fn()=>finance_month_collect($pdo,$other,$bucket,500,$unknownKey,'','fixture',$mock,$scope,$live),'Retry accepted a different currency');
    check(count($modeCalls)===$before,'Mode/currency switch contacted Stripe');
    if($live)rejected(fn()=>finance_month_collect($pdo,$cfg,$bucket,500,$unknownKey,'','fixture',$mock,$scope),'Uncertain live retry without money confirmation');
    $retry=finance_month_collect($pdo,$cfg,$bucket,9900,$unknownKey,'Different retry notes','fixture',$mock,$scope,$live);
    $last=end($modeCalls);check($last[2]['amount']===500 && $last[2]['metadata[admin_notes]']==='Original retry notes' && $last[3]===$u['metadata']['stripe_idempotency_key'],'Retry parameters/idempotency changed');
    check($creates===2 && $posts===3,'Timeout retry duplicated provider payout');
    // Keep the 23-hour uncertain-payout stop, even with live restricted keys.
    $oldKey=bin2hex(random_bytes(16));$timeoutNext=true;
    $old=finance_month_collect($pdo,$cfg,$bucket,100,$oldKey,'','fixture',$mock,$scope,$live);
    $pdo->prepare("UPDATE finance_transactions SET created_at='2020-01-01 00:00:00' WHERE id=?")->execute([$old['id']]);$before=count($modeCalls);
    rejected(fn()=>finance_month_collect($pdo,$cfg,$bucket,100,$oldKey,'','fixture',$mock,$scope,$live),'Old uncertain payout was resent');
    check(count($modeCalls)===$before,'Old uncertain payout contacted provider');
}
// Block wrong/missing balance mode, mismatched keys and other-mode/unknown receipts before any payout.
$cfg=['secret_key'=>'rk_live_fixture','publishable_key'=>'pk_live_fixture','currency'=>'gbp'];
seedCollectionMode($pdo,'memberships_logbooks',true);
foreach([false,null] as $mode){$api=static fn()=>['ok'=>true,'data'=>['livemode'=>$mode,'available'=>[['currency'=>'gbp','source_types'=>['card'=>100000]]]]];rejected(fn()=>finance_month_collect($pdo,$cfg,'2026-10',100,bin2hex(random_bytes(16)),'','fixture',$api,'memberships_logbooks',true),'Wrong/unknown balance mode accepted');}
$invalid=$cfg;$invalid['publishable_key']='pk_test_fixture';$callsBefore=0;$noCall=function()use(&$callsBefore){$callsBefore++;throw new RuntimeException('Should not call');};
rejected(fn()=>finance_month_collect($pdo,$invalid,'2026-10',100,bin2hex(random_bytes(16)),'','fixture',$noCall,'memberships_logbooks',true),'Mismatched key pair accepted');check($callsBefore===0,'Invalid keys contacted provider');
foreach([['livemode'=>false],[]] as $meta){$pdo->prepare('UPDATE finance_transactions SET metadata=? WHERE id=9001')->execute([json_encode($meta+['stripe_fee'=>2,'stripe_payment_intent'=>'pi_fixture'])]);rejected(fn()=>finance_month_collect($pdo,$cfg,'2026-10',100,bin2hex(random_bytes(16)),'','fixture',$noCall,'memberships_logbooks',true),'Unverified/other-mode receipts accepted');}
check($callsBefore===0,'Unverified receipts contacted provider');
// A verified fee lookup can establish mode for older unmarked receipts in either key family.
foreach(['sk','rk'] as $kind)foreach(['test','live'] as $mode){
    $live=$mode==='live';$keys=['secret_key'=>$kind.'_'.$mode.'_fixture','publishable_key'=>'pk_'.$mode.'_fixture','currency'=>'gbp'];
    $fee=static fn()=>['ok'=>true,'data'=>['livemode'=>$live,'latest_charge'=>['id'=>'ch_fixture','balance_transaction'=>['id'=>'txn_fixture','amount'=>10000,'currency'=>'gbp','fee'=>200,'net'=>9800]]]];
    $verified=finance_receipt_fee($keys,['amount'=>100,'metadata'=>['stripe_payment_intent'=>'pi_fixture']],$fee);
    check($verified['livemode']===$live && $verified['stripe_fee']===2 && $verified['stripe_net']===98,'Fee reconciliation mode/amount');
}
// Contradictory payout response must retain the reservation and require review.
foreach(['livemode','amount','currency','status'] as $badField){
    seedCollectionMode($pdo,'memberships_logbooks',true);
    $bad=function($method,$path,$params,$key)use($badField){if($path==='/v1/balance')return ['ok'=>true,'data'=>['livemode'=>true,'available'=>[['currency'=>'gbp','source_types'=>['card'=>100000]]]]];$p=['id'=>'po_bad','amount'=>$params['amount'],'currency'=>'gbp','livemode'=>true,'status'=>'pending'];$p[$badField]=match($badField){'livemode'=>false,'amount'=>999,'currency'=>'usd',default=>'unrecognised'};return ['ok'=>true,'data'=>$p];};
    rejected(fn()=>finance_month_collect($pdo,$cfg,'2026-10',100,bin2hex(random_bytes(16)),'','fixture',$bad,'memberships_logbooks',true),'Contradictory payout accepted: '.$badField);
    check(finance_month_reports($pdo)['2026-10']['reserved']===100,'Mismatched payout must retain reserved funds');
}
// A thrown transport exception also leaves a durable reservation for the same-key retry.
seedCollectionMode($pdo,'memberships_logbooks',true);$throwKey=bin2hex(random_bytes(16));$seenKeys=[];
$throwing=function($method,$path,$params,$key)use(&$seenKeys){if($path==='/v1/balance')return ['ok'=>true,'data'=>['livemode'=>true,'available'=>[['currency'=>'gbp','source_types'=>['card'=>100000]]]]];$seenKeys[]=$key;throw new RuntimeException('Mock interrupted transport');};
rejected(fn()=>finance_month_collect($pdo,$cfg,'2026-10',100,$throwKey,'Original','fixture',$throwing,'memberships_logbooks',true),'Transport exception ignored');
check(finance_month_reports($pdo)['2026-10']['reserved']===100,'Transport exception released money');
$recover=function($method,$path,$params,$key)use(&$seenKeys){$seenKeys[]=$key;return ['ok'=>true,'data'=>['id'=>'po_recovered','amount'=>100,'currency'=>'gbp','livemode'=>true,'status'=>'pending']];};
finance_month_collect($pdo,$cfg,'2026-10',999,$throwKey,'Changed','fixture',$recover,'memberships_logbooks',true);
check($seenKeys===['ildra-month-'.$throwKey,'ildra-month-'.$throwKey],'Interrupted transport retry changed idempotency');
check((int)$pdo->query('SELECT COUNT(*) FROM finance_transactions WHERE balance_after IS NOT NULL')->fetchColumn()===0,'Collections touched customer account credit');
echo "Live/test collections passed: sk/rk matching keys, all groups, mode-pinned reservations, real-money confirmation, balance/fee/limit checks, duplicate requests, timeout/idempotent retry and old uncertain recovery. Only isolated fixtures and mocked Stripe; no real payouts.\n";
