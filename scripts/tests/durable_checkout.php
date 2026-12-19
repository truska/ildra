<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404);exit; }
require dirname(__DIR__,2).'/app_config.php';
require dirname(__DIR__,2).'/db.php';
require dirname(__DIR__,2).'/cms.php';
require dirname(__DIR__,2).'/finance.php';
require dirname(__DIR__,2).'/coupons.php';
require dirname(__DIR__,2).'/stripe.php';
require dirname(__DIR__,2).'/checkout_fulfilment.php';
require __DIR__.'/durable_checkout_modes.php';
require __DIR__.'/checkout_description.php';
date_default_timezone_set('Europe/London');
function durableCheck(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
function durableReject(callable $operation,string $message): void {try{$operation();}catch(Throwable $e){return;}throw new RuntimeException($message);}
class DurableCheckoutPDO extends PDO {
    public bool $failFulfil=false;
    public function exec(string $statement): int|false {
        if ($this->inTransaction() && preg_match('/^\s*(?:CREATE|ALTER|DROP|RENAME|TRUNCATE)\b/i',$statement)) throw new RuntimeException('DDL inside checkout transaction');
        $statement=preg_replace('/CREATE TABLE IF NOT EXISTS (basket_checkouts|basket_checkout_mail)\b/','CREATE TEMPORARY TABLE IF NOT EXISTS $1',$statement);
        return parent::exec($statement);
    }
    public function prepare(string $query,array $options=[]): PDOStatement|false {
        if ($this->failFulfil && str_contains($query,"SET state='fulfilled'")) throw new PDOException('Injected final save failure');
        return parent::prepare($query,$options);
    }
}
$config=loadAppConfig();$db=$config['db'];
$pdo=new DurableCheckoutPDO('mysql:host='.$db['host'].';port='.($db['port']??3306).';dbname='.$db['name'].';charset=utf8mb4',$db['user'],$db['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$tables=['users','people','membership_types','membership_purchases','horses','horse_qualifications','horse_logbook_types','horse_logbook_purchases','site_settings','user_credits','finance_transactions','coupons','coupon_redemptions','coupon_audit','bookings','booking_items','baskets'];
foreach ($tables as $table) {
    $pdo->exec("CREATE TEMPORARY TABLE durable_seed LIKE `$table`");$pdo->exec("CREATE TEMPORARY TABLE `$table` LIKE durable_seed");$pdo->exec('DROP TEMPORARY TABLE durable_seed');
    durableCheck(str_contains($pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1],'CREATE TEMPORARY TABLE'),'Not a temporary fixture: '.$table);
}
basketCheckoutPrepare($pdo);
foreach (['basket_checkouts','basket_checkout_mail'] as $table) durableCheck(str_contains($pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1],'CREATE TEMPORARY TABLE'),'New fixture is temporary');
$pdo->exec("INSERT INTO users(id,email,first_name,last_name,password_hash,role_id) VALUES(900001,'fixture@example.invalid','Fixture','Buyer','not-a-password',1),(900002,'other@example.invalid','Other','Buyer','not-a-password',1)");
$pdo->exec("INSERT INTO people(id,owner_user_id,first_name,last_name) VALUES(900001,900001,'Fixture','Rider'),(900002,900002,'Other','Rider')");
$pdo->exec("INSERT INTO horses(id,owner_user_id,name) VALUES(900001,900001,'Fixture Horse'),(900002,900002,'Other Horse')");
$pdo->exec("INSERT INTO membership_types(id,name,cost,membership_year,status,allows_ride_entries,allows_competitive_rides,has_voting_rights) VALUES(900001,'Fixture membership',20,2027,'published',1,1,1)");
$logbook=(int)$pdo->query('SELECT id FROM horse_logbook_types ORDER BY id LIMIT 1')->fetchColumn();
$pdo->exec("UPDATE site_settings SET setting_value='1001' WHERE setting_key IN ('next_member_number','next_horse_logbook_number')");
$year=membership_purchase_year(getSiteSettings($pdo));
$stripe=['secret_key'=>'rk_test_mock','publishable_key'=>'pk_test_mock','currency'=>'gbp','webhook_secret'=>'whsec_mock'];
$sessions=[];$created=0;$calls=[];
$api=function(string $method,string $path,array $params=[],array $headers=[]) use (&$sessions,&$created,&$calls,$pdo): array {
    $calls[]=[$method,$path];
    if ($method==='POST') {
        durableCheck(str_starts_with($headers[0]??'','Idempotency-Key: basket-checkout-'),'Stable Stripe creation idempotency key');
        $saved=basketCheckoutRow($pdo,'SELECT payload FROM basket_checkouts WHERE id=?',[$params['client_reference_id']]);
        durableCheck($saved!==null,'Purchase saved before Stripe create');
        $purchase=json_decode($saved['payload'],true,512,JSON_THROW_ON_ERROR);
        durableCheck(($params['payment_intent_data']['description']??'')===basketCheckoutDescription($purchase),'PaymentIntent description uses saved purchase');
        durableCheck(($params['payment_intent_data']['metadata']['fixture']??'')==='keep','Other PaymentIntent parameters retained');
        parse_str(http_build_query($params),$encoded);
        durableCheck($encoded['payment_intent_data']['description']===$params['payment_intent_data']['description'],'Stripe form encodes payment_intent_data[description]');
        $id='cs_test_fixture'.(++$created);
        $amount=array_sum(array_map(static fn($i)=>(int)$i['price_data']['unit_amount']*(int)($i['quantity']??1),$params['line_items']));
        $sessions[$id]=['id'=>$id,'status'=>'open','payment_status'=>'unpaid','mode'=>'payment','livemode'=>false,'amount_total'=>$amount,'currency'=>'gbp','client_reference_id'=>$params['client_reference_id'],'metadata'=>$params['metadata'],'payment_intent'=>'pi_fixture'.$created,'url'=>'https://checkout.stripe.com/fixture','fixture_description'=>$params['payment_intent_data']['description']];
        return ['ok'=>true,'data'=>$sessions[$id]];
    }
    if (str_starts_with($path,'/v1/checkout/sessions/')) return ['ok'=>true,'data'=>$sessions[basename($path)]];
    return ['ok'=>true,'data'=>['id'=>basename($path),'livemode'=>false,'latest_charge'=>['id'=>'ch_fixture','balance_transaction'=>['amount'=>6500,'currency'=>'gbp','fee'=>120,'net'=>6380]]]];
};
function durableData(array $items,int $credit=0,string $coupon='',int $discount=0): array {
    $total=array_sum(array_map(static fn($i)=>basketCheckoutPence($i['price']),$items))-$discount;
    return ['booking_ref'=>'BK-'.strtoupper(bin2hex(random_bytes(6))),'user_id'=>900001,'contact_name'=>'Fixture Buyer','contact_email'=>'fixture@example.invalid','contact_phone'=>'','basket'=>$items,'total'=>$total/100,'coupon_code'=>$coupon,'coupon_discount'=>$discount/100,'credit_to_use'=>$credit/100,'payment_due'=>($total-$credit)/100];
}
function durableStart(PDO $pdo,array $stripe,array $data,callable $api): array {
    return basketCheckoutStart($pdo,$stripe,$data,['payment_intent_data'=>['description'=>'Caller text must be replaced','metadata'=>['fixture'=>'keep']],'line_items'=>[['price_data'=>['unit_amount'=>basketCheckoutPence($data['payment_due']),'currency'=>'gbp','product_data'=>['name'=>'Fixture']],'quantity'=>1]]],$api);
}
$items=[['booking_type'=>'ride','event_id'=>999999,'event_title'=>'Fixture Ride','price'=>50,'metadata'=>['rider_name'=>'Fixture Rider','horse_name'=>'Fixture Horse','is_late_entry'=>true]],['booking_type'=>'membership','member_id'=>900001,'membership_type_id'=>900001,'membership_year'=>$year,'price'=>20],['booking_type'=>'horse_logbook','horse_id'=>900001,'logbook_type_id'=>$logbook,'logbook_year'=>$year,'price'=>10]];
$pdo->exec("INSERT INTO user_credits(user_id,balance) VALUES(900001,10)");
$pdo->exec("INSERT INTO coupons(id,code,title,amount,valid_from,valid_until,usage_limit,per_person_limit,status,created_at,updated_at) VALUES(900001,'FIXTURE','Fixture coupon',5,'2020-01-01','2099-01-01',1,1,'active',NOW(),NOW())");
$descriptionMember=['booking_type'=>'membership','member_id'=>900001,'membership_type_id'=>900001,'membership_year'=>$year,'price'=>20,'member_name'=>'Jane Example','membership_name'=>'Adult Annual'];
$descriptionHorse=['booking_type'=>'horse_logbook','horse_id'=>900001,'logbook_type_id'=>$logbook,'logbook_year'=>$year,'price'=>10,'horse_name'=>'Starlight'];
$descriptionEvent=['booking_type'=>'ride','price'=>5,'event_title'=>'Autumn Ride','metadata'=>['rider_name'=>'Jane Example','horse_name'=>'Starlight']];
foreach ([
    [[$descriptionMember],'Membership '.$year],
    [[$descriptionHorse],'Logbook '.$year],
    [[$descriptionEvent],'Event: Autumn Ride (Jane Example / Starlight)'],
    [[$descriptionEvent,$descriptionEvent],'Event: Autumn Ride (Jane Example / Starlight)'],
    [[$descriptionMember,$descriptionHorse,$descriptionEvent],'Membership '.$year.'; Logbook '.$year.'; Event: Autumn Ride (Jane Example / Starlight)'],
] as [$caseItems,$expected]) {
    $caseData=durableData($caseItems);$case=durableStart($pdo,$stripe,$caseData,$api);
    durableCheck($case['session']['fixture_description']===$caseData['booking_ref'].' | '.$expected,'Mocked Stripe receives correct purchase description');
    $caseId=$case['session']['id'];$sessions[$caseId]['status']='expired';basketCheckoutExpire($pdo,$stripe,$caseId,$api);
}
$data=durableData($items,1000,'FIXTURE',500);$started=durableStart($pdo,$stripe,$data,$api);$id=$started['checkout_id'];$sid=$started['session']['id'];
durableCheck(basketCheckoutRow($pdo,'SELECT state FROM basket_checkouts WHERE id=?',[$id])['state']==='ready','Durable snapshot before redirect');
durableCheck((int)$pdo->query('SELECT COUNT(*) FROM bookings')->fetchColumn()===0,'No booking before payment');
durableReject(fn()=>durableStart($pdo,$stripe,$data,$api),'Pending membership/credit must not be charged again');
// No browser session or login exists in this test. Completed alone is insufficient.
$sessions[$sid]['status']='complete';
durableReject(fn()=>basketCheckoutFulfil($pdo,$stripe,$sid,$api),'Unpaid complete session accepted');
$sessions[$sid]['payment_status']='paid';
foreach (['amount_total'=>6400,'currency'=>'usd','livemode'=>true,'client_reference_id'=>str_repeat('f',32),'mode'=>'subscription','id'=>'cs_wrong','payment_intent'=>''] as $key=>$bad) {
    $saved=$sessions[$sid][$key];$sessions[$sid][$key]=$bad;
    durableReject(fn()=>basketCheckoutFulfil($pdo,$stripe,$sid,$api),'Mismatch accepted: '.$key);$sessions[$sid][$key]=$saved;
}
foreach (['basket_checkout_sha'=>'wrong','user_id'=>'900002','booking_ref'=>'BK-WRONG'] as $key=>$bad) {
    $saved=$sessions[$sid]['metadata'][$key];$sessions[$sid]['metadata'][$key]=$bad;
    durableReject(fn()=>basketCheckoutFulfil($pdo,$stripe,$sid,$api),'Metadata mismatch accepted');$sessions[$sid]['metadata'][$key]=$saved;
}
$savedPayload=basketCheckoutRow($pdo,'SELECT payload FROM basket_checkouts WHERE id=?',[$id])['payload'];
$pdo->prepare('UPDATE basket_checkouts SET payload=? WHERE id=?')->execute([$savedPayload.' ',$id]);
durableReject(fn()=>basketCheckoutFulfil($pdo,$stripe,$sid,$api),'Mutated snapshot accepted');
$pdo->prepare('UPDATE basket_checkouts SET payload=? WHERE id=?')->execute([$savedPayload,$id]);
$pdo->failFulfil=true;
durableReject(fn()=>basketCheckoutFulfil($pdo,$stripe,$sid,$api),'Forced failure did not fail');
$pdo->failFulfil=false;
foreach (['bookings','booking_items','membership_purchases','horse_logbook_purchases','finance_transactions','coupon_redemptions','basket_checkout_mail'] as $table) durableCheck((int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn()===0,'Rollback leaked '.$table);
durableCheck((int)$pdo->query("SELECT setting_value FROM site_settings WHERE setting_key='next_member_number'")->fetchColumn()===1001,'Membership number rolled back');
durableCheck((int)$pdo->query("SELECT setting_value FROM site_settings WHERE setting_key='next_horse_logbook_number'")->fetchColumn()===1001,'Logbook number rolled back');
durableCheck((float)$pdo->query('SELECT balance FROM user_credits WHERE user_id=900001')->fetchColumn()===10.0,'Balance rolled back');
durableCheck((int)$pdo->query('SELECT use_count FROM coupons WHERE id=900001')->fetchColumn()===0,'Coupon rolled back');
$pdo->prepare('INSERT INTO baskets(session_id,user_id,basket_json) VALUES(?,?,?),(?,?,?)')->execute(['fixture-old',900001,json_encode($items),'fixture-new',900001,json_encode([['price'=>1,'event_title'=>'New basket']])]);
$result=basketCheckoutFulfil($pdo,$stripe,$sid,$api);
durableCheck(!$result['already_fulfilled'],'First completion');
durableCheck($pdo->query('SELECT session_id FROM baskets')->fetchColumn()==='fixture-new','Clear matching saved basket while preserving changed basket');
durableCheck(basketCheckoutFulfil($pdo,$stripe,$sid,$api)['already_fulfilled'],'Duplicate callback is a no-op');
durableCheck((int)$pdo->query('SELECT COUNT(*) FROM bookings')->fetchColumn()===1 && (int)$pdo->query('SELECT COUNT(*) FROM booking_items')->fetchColumn()===3,'Exactly one mixed booking');
durableCheck((int)$pdo->query('SELECT member_number FROM people WHERE id=900001')->fetchColumn()===1001,'Member numbered once');
durableCheck((int)$pdo->query('SELECT logbook_number FROM horses WHERE id=900001')->fetchColumn()===1001,'Horse numbered once');
durableCheck($pdo->query('SELECT purchase_kind FROM horse_logbook_purchases WHERE horse_id=900001')->fetchColumn()==='new','Card checkout records first logbook as new');
durableCheck((float)$pdo->query('SELECT balance FROM user_credits WHERE user_id=900001')->fetchColumn()===0.0,'Stripe plus credit balance');
durableCheck((int)$pdo->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn()===3,'Coupon discount, card receipt and checkout recorded once');
$payment=basketCheckoutRow($pdo,"SELECT * FROM finance_transactions WHERE type='payment_stripe'");
$meta=json_decode($payment['metadata'],true,512,JSON_THROW_ON_ERROR);durableCheck($meta['stripe_fee']===1.2,'Known fee retained');
$sent=[];$send=function(string $key,array $order)use(&$sent,$pdo):bool{durableCheck(!$pdo->inTransaction(),'Email after commit');$sent[]=$key;return true;};
basketCheckoutDispatch($pdo,$id,$send);basketCheckoutDispatch($pdo,$id,$send);
durableCheck($sent===['receipt','late:0'],'Receipt and late notification claimed once');
// Credit-only purchases use the same atomic completion path, with no external request.
$pdo->exec('UPDATE user_credits SET balance=20 WHERE user_id=900001');
$credit=basketCheckoutCredit($pdo,$stripe,durableData([['price'=>5,'event_title'=>'Credit fixture']],500));
durableCheck((float)$pdo->query('SELECT balance FROM user_credits WHERE user_id=900001')->fetchColumn()===15.0,'Credit-only debit');
basketCheckoutDispatch($pdo,$credit['id'],static fn()=>false);
basketCheckoutDispatch($pdo,$credit['id'],function(){throw new RuntimeException('Must not resend failed mail');});
durableCheck(basketCheckoutRow($pdo,'SELECT state FROM basket_checkout_mail WHERE checkout_id=?',[$credit['id']])['state']==='failed','Failed send requires explicit review');
// Missing fees do not discard a valid payment; reconciliation can retrieve them later.
$plain=durableStart($pdo,$stripe,durableData([['price'=>3,'event_title'=>'No fee fixture']]),$api);$plainId=$plain['session']['id'];$sessions[$plainId]['status']='complete';$sessions[$plainId]['payment_status']='paid';
basketCheckoutFulfil($pdo,$stripe,$plainId,$api);
$receipt=basketCheckoutRow($pdo,"SELECT metadata FROM finance_transactions WHERE type='payment_stripe' AND reference=?",[$plain['session']['metadata']['booking_ref']]);
durableCheck(json_decode($receipt['metadata'],true)['stripe_fee']===null,'Mismatched fee amount stays unknown');
// Expiry releases reservations only after authenticated Stripe retrieval confirms it.
$exp=durableStart($pdo,$stripe,durableData([['price'=>5,'event_title'=>'Expire fixture']],500-100),$api);$expId=$exp['session']['id'];
durableReject(fn()=>basketCheckoutExpire($pdo,$stripe,$expId,$api),'Open session cannot release credit');
$sessions[$expId]['status']='expired';basketCheckoutExpire($pdo,$stripe,$expId,$api);
durableCheck(basketCheckoutRow($pdo,'SELECT state FROM basket_checkouts WHERE id=?',[$exp['checkout_id']])['state']==='cancelled','Expired reservation released');
// Frozen snapshot and captured product rights cannot be changed by browser variables.
durableReject(fn()=>basketCheckoutCreate($pdo,$stripe,durableData([['booking_type'=>'membership','member_id'=>900002,'membership_type_id'=>900001,'membership_year'=>$year,'price'=>20]])),'Other account person accepted');
$old=$sessions[$sid]['metadata']['basket_checkout_id'];unset($sessions[$sid]['metadata']['basket_checkout_id']);
durableReject(fn()=>basketCheckoutFulfil($pdo,$stripe,$sid,$api),'Legacy session without snapshot silently imported');$sessions[$sid]['metadata']['basket_checkout_id']=$old;
// Coupon remainder, captured membership rights, and signed-event routing.
$pdo->exec("INSERT INTO people(id,owner_user_id,first_name,last_name) VALUES(900003,900001,'Second','Rider')");
$pdo->exec("INSERT INTO coupons(id,code,title,amount,valid_from,valid_until,usage_limit,status,created_at,updated_at) VALUES(900003,'REMAINDER','Fixture',10,'2020-01-01','2099-01-01',1,'active',NOW(),NOW())");
$partialItems=[['price'=>5,'event_title'=>'Small ride'],['booking_type'=>'membership','member_id'=>900003,'membership_type_id'=>900001,'membership_year'=>$year,'price'=>20]];
$partial=durableStart($pdo,$stripe,durableData($partialItems,0,'REMAINDER',500),$api);$psid=$partial['session']['id'];
$sessions[$psid]['status']='complete';$sessions[$psid]['payment_status']='paid';
$pdo->exec("UPDATE membership_types SET has_voting_rights=0,status='draft' WHERE id=900001");
$event=['type'=>'checkout.session.completed','livemode'=>false,'data'=>['object'=>$sessions[$psid]]];
$body=json_encode($event,JSON_THROW_ON_ERROR);$time=time();$sig='t='.$time.',v1='.hash_hmac('sha256',$time.'.'.$body,$stripe['webhook_secret']);
durableCheck(stripe_verify_webhook_signature($stripe,$body,$sig),'Valid event signature');
durableCheck(!stripe_verify_webhook_signature($stripe,$body.' ',$sig),'Forged event rejected');
$wrong=$event;$wrong['livemode']=true;
durableReject(fn()=>stripeCheckoutHandleEvent($pdo,$stripe,$wrong,$api,$send),'Wrong event mode accepted');
stripeCheckoutHandleEvent($pdo,$stripe,$event,$api,$send);
stripeCheckoutHandleEvent($pdo,$stripe,$event,$api,$send);
$purchase=basketCheckoutRow($pdo,'SELECT has_voting_rights_snapshot FROM membership_purchases WHERE member_id=900003');
durableCheck((int)$purchase['has_voting_rights_snapshot']===1,'Captured rights survive later catalogue changes');
$redemption=basketCheckoutRow($pdo,'SELECT credit_amount FROM coupon_redemptions WHERE coupon_id=900003');
durableCheck((float)$redemption['credit_amount']===5.0,'Coupon unused value recorded as account credit');
// An ambiguous SMTP exception must not be sent again on another callback.
$failed=durableStart($pdo,$stripe,durableData([['price'=>2,'event_title'=>'Mail exception']]),$api);$fsid=$failed['session']['id'];
$sessions[$fsid]['status']='complete';$sessions[$fsid]['payment_status']='paid';$f=basketCheckoutFulfil($pdo,$stripe,$fsid,$api);
$attempts=0;$throwSend=function()use(&$attempts){$attempts++;throw new RuntimeException('Ambiguous mocked SMTP error');};
basketCheckoutDispatch($pdo,$f['id'],$throwSend);basketCheckoutDispatch($pdo,$f['id'],$throwSend);
durableCheck($attempts===1,'Ambiguous delivery cannot automatically duplicate');
// Definitive Stripe request rejection releases only its own unused reservation.
$rejected=durableData([['price'=>2,'event_title'=>'Rejected Stripe create']],100);
$ref=$rejected['booking_ref'];
durableReject(fn()=>durableStart($pdo,$stripe,$rejected,static fn()=>['ok'=>false,'status'=>400]),'Rejected Stripe create accepted');
durableCheck(basketCheckoutRow($pdo,'SELECT state FROM basket_checkouts WHERE booking_ref=?',[$ref])['state']==='cancelled','Definitive rejection releases reservation');
// Renew the same horse after a gap using credit-only fulfilment.
$pdo->exec('UPDATE horse_logbook_purchases SET valid_year=valid_year-3 WHERE horse_id=900001');
$pdo->exec('UPDATE user_credits SET balance=20 WHERE user_id=900001');
$renewal=basketCheckoutCredit($pdo,$stripe,durableData([['booking_type'=>'horse_logbook','horse_id'=>900001,'logbook_type_id'=>$logbook,'logbook_year'=>$year,'price'=>10]],1000));
durableCheck($pdo->query('SELECT purchase_kind FROM horse_logbook_purchases WHERE horse_id=900001 ORDER BY valid_year DESC LIMIT 1')->fetchColumn()==='renewal','Credit-only checkout records renewal after gap');
// History changes after purchase do not relabel the saved classification.
$pdo->exec('DELETE FROM horse_logbook_purchases WHERE horse_id=900001 AND valid_year<'.$year);
durableCheck($pdo->query('SELECT purchase_kind FROM horse_logbook_purchases WHERE horse_id=900001')->fetchColumn()==='renewal','Saved classification changed with history');
echo "Durable checkout passed: immutable snapshot, paid/amount/currency/mode/identity checks, sessionless mixed fulfilment, numbering, coupons/credit, rollback/retry, duplicates, fees, credit-only, outbox claims and expiry. Temporary tables; mocked Stripe/mail only.\n";
