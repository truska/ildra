<?php
declare(strict_types=1);
require_once __DIR__.'/stripe.php';

/** Durable basket payments. All mutation helpers below require the caller's transaction. */
function basketCheckoutSchema(PDO $pdo): void
{
    if ($pdo->inTransaction()) throw new RuntimeException('Checkout schema must be prepared outside transactions.');
    foreach (explode(';', (string)file_get_contents(__DIR__.'/migrations/2026-12-09-durable-basket-checkouts.sql')) as $sql) {
        if (trim($sql) !== '') $pdo->exec($sql);
    }
}

function basketCheckoutPrepare(PDO $pdo): void
{
    static $ready;
    $ready ??= new WeakMap();
    if (isset($ready[$pdo])) return;
    if ($pdo->inTransaction()) throw new RuntimeException('Checkout setup requires no active transaction.');
    $alerts=[];
    ensureMembershipTables($pdo);
    ensureHorsesTables($pdo);
    ensureHorseLogbookTables($pdo);
    ensureCouponTables($pdo);
    if (!ensure_bookings_tables($pdo,$alerts) || !ensure_finance_tables($pdo,$alerts)) throw new RuntimeException('Checkout tables unavailable.');
    basketCheckoutSchema($pdo);
    foreach (['basket_checkouts','basket_checkout_mail','baskets','bookings','booking_items','people','membership_purchases','horses','horse_logbook_purchases','site_settings','users','user_credits','finance_transactions','coupons','coupon_redemptions','coupon_audit'] as $table) {
        $schema=(string)$pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];
        if (!preg_match('/ENGINE=InnoDB\b/i',$schema)) throw new RuntimeException('Transactional checkout table required: '.$table);
    }
    $ready[$pdo]=true;
}

function basketCheckoutPence(mixed $amount): int
{
    $number=price_to_number($amount);
    if (!is_finite($number) || abs($number)>1000000) throw new RuntimeException('Invalid checkout amount.');
    return (int)round($number*100);
}

function basketCheckoutMode(array $stripe): bool
{
    return stripe_key_livemode($stripe);
}

function basketCheckoutRow(PDO $pdo, string $sql, array $params=[]): ?array
{
    $s=$pdo->prepare($sql);$s->execute($params);return $s->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** The user row is the serialization point for credit reservations across their checkouts. */
function basketCheckoutLockUser(PDO $pdo,int $user): int
{
    if (!basketCheckoutRow($pdo,'SELECT id FROM users WHERE id=? FOR UPDATE',[$user])) throw new RuntimeException('Checkout account unavailable.');
    $pdo->prepare('INSERT INTO user_credits(user_id,balance) VALUES(?,0) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id)')->execute([$user]);
    $row=basketCheckoutRow($pdo,'SELECT balance FROM user_credits WHERE user_id=? FOR UPDATE',[$user]);
    return basketCheckoutPence($row['balance']);
}

/** Validate and freeze product rights and ownership before any payment can be taken. */
function basketCheckoutProducts(PDO $pdo,array $items,int $user,array $settings): array
{
    $products=[];$seen=[];
    foreach ($items as $index=>$item) {
        $kind=(string)($item['booking_type']??'ride');
        if ($kind==='membership') {
            $person=(int)($item['member_id']??0);$type=(int)($item['membership_type_id']??0);$year=(int)($item['membership_year']??0);
            $owner=basketCheckoutRow($pdo,'SELECT id FROM people WHERE id=? AND owner_user_id=? AND is_archived=0 FOR UPDATE',[$person,$user]);
            $category=basketCheckoutRow($pdo,"SELECT * FROM membership_types WHERE id=? AND status='published'",[$type]);
            if (!$owner || !$category || !empty($category['admin_allocation_only']) || $year!==membership_purchase_year($settings)) throw new RuntimeException('A membership in your basket is no longer available.');
            $exists=basketCheckoutRow($pdo,'SELECT id FROM membership_purchases WHERE member_id=? AND membership_year=?',[$person,$year]);
            $key='member:'.$person.':'.$year;
            $products[$index]=['kind'=>$kind,'subject'=>$person,'type'=>$type,'year'=>$year,'rights'=>array_intersect_key($category,array_flip(['allows_ride_entries','allows_competitive_rides','has_voting_rights']))];
        } elseif ($kind==='horse_logbook') {
            $horse=(int)($item['horse_id']??0);$type=(int)($item['logbook_type_id']??0);$year=(int)($item['logbook_year']??0);
            $owner=basketCheckoutRow($pdo,'SELECT id FROM horses WHERE id=? AND id<>1 AND owner_user_id=? AND is_archived=0 FOR UPDATE',[$horse,$user]);
            $category=basketCheckoutRow($pdo,"SELECT * FROM horse_logbook_types WHERE status='published' ORDER BY id LIMIT 1");
            if (!$owner || !$category || (int)$category['id']!==$type || $year!==horse_logbook_purchase_year($settings)) throw new RuntimeException('A horse logbook in your basket is no longer available.');
            $exists=basketCheckoutRow($pdo,'SELECT id FROM horse_logbook_purchases WHERE horse_id=? AND valid_year=?',[$horse,$year]);
            $key='horse:'.$horse.':'.$year;
            $products[$index]=['kind'=>$kind,'subject'=>$horse,'type'=>$type,'year'=>$year];
        } else continue;
        if ($exists || isset($seen[$key])) throw new RuntimeException('A membership or logbook has already been bought or is duplicated in this basket.');
        // Another pending payment for this subject/year must not take a second payment.
        $pending=$pdo->prepare("SELECT payload FROM basket_checkouts WHERE user_id=? AND state IN ('creating','ready') FOR UPDATE");$pending->execute([$user]);
        foreach ($pending as $row) foreach ((json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR)['products']??[]) as $product) {
            if ($product['kind']===$kind && (int)$product['subject']===(int)$products[$index]['subject'] && (int)$product['year']===$year) throw new RuntimeException('This membership or logbook already has a payment in progress.');
        }
        $seen[$key]=true;
    }
    return $products;
}

function basketCheckoutCreate(PDO $pdo,array $stripe,array $data): array
{
    basketCheckoutPrepare($pdo);
    $settings=getSiteSettings($pdo);
    $items=array_values($data['basket']??[]);$user=(int)($data['user_id']??0);
    if (!$items || $user<=0 || !filter_var($data['contact_email']??'',FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Checkout items, account and contact email are required.');
    $itemsTotal=0;foreach ($items as $item) { $price=basketCheckoutPence($item['price']??0);if ($price<0) throw new RuntimeException('Negative item price.');$itemsTotal+=$price; }
    $credit=basketCheckoutPence($data['credit_to_use']??0);$due=basketCheckoutPence($data['payment_due']??0);
    if ($due<0 || $credit<0) throw new RuntimeException('Invalid payment amount.');
    $live=$due>0 || stripe_is_enabled($stripe) ? basketCheckoutMode($stripe) : false;
    $id=bin2hex(random_bytes(16));$ref=(string)($data['booking_ref']??'');
    if (!preg_match('/^BK-[A-Z0-9]{8,32}$/D',$ref)) throw new RuntimeException('Invalid checkout reference.');
    try {
        $pdo->beginTransaction();
        $balance=basketCheckoutLockUser($pdo,$user);
        $reserved=basketCheckoutRow($pdo,"SELECT COALESCE(SUM(credit_pence),0) reserved FROM basket_checkouts WHERE user_id=? AND state IN ('creating','ready')",[$user]);
        if ($credit>max(0,$balance-(int)$reserved['reserved'])) throw new RuntimeException('Account credit is already in use or has changed. Review your basket.');
        $products=basketCheckoutProducts($pdo,$items,$user,$settings);
        $coupon=null;$discount=0;$couponId=null;$code=trim((string)($data['coupon_code']??''));
        if ($code!=='') {
            $coupon=basketCheckoutRow($pdo,'SELECT * FROM coupons WHERE code=? FOR UPDATE',[strtoupper($code)]);
            $now=date('Y-m-d H:i:s');
            if (!$coupon || $coupon['status']!=='active' || $now<$coupon['valid_from'] || $now>$coupon['valid_until']) throw new RuntimeException('Coupon is no longer valid.');
            $couponId=(int)$coupon['id'];
            $reservations=basketCheckoutRow($pdo,"SELECT COUNT(*) qty,COALESCE(SUM(user_id=?),0) own_qty FROM basket_checkouts WHERE coupon_id=? AND state IN ('creating','ready')",[$user,$couponId]);
            if ((int)$coupon['use_count']+(int)$reservations['qty']>=(int)$coupon['usage_limit']) throw new RuntimeException('Coupon is already used or reserved for a payment.');
            $used=basketCheckoutRow($pdo,"SELECT COUNT(*) qty FROM coupon_redemptions WHERE coupon_id=? AND user_id=? AND status IN ('reserved','redeemed')",[$couponId,$user]);
            if ((int)$coupon['per_person_limit']>0 && (int)$used['qty']+(int)$reservations['own_qty']>=(int)$coupon['per_person_limit']) throw new RuntimeException('Coupon has already been used by this account.');
            $eligible=basketCheckoutPence(coupon_eligible_basket_total($items,!empty($coupon['event_id'])?(int)$coupon['event_id']:null));
            if ($eligible<=0) throw new RuntimeException('Coupon does not apply to this basket.');
            $discount=min(basketCheckoutPence($coupon['amount']),$eligible);
        }
        $total=$itemsTotal-$discount;
        if ($total<0 || $due+$credit!==$total || basketCheckoutPence($data['total']??-1)!==$total || basketCheckoutPence($data['coupon_discount']??0)!==$discount) throw new RuntimeException('Checkout amounts changed. Review your basket before payment.');
        $payload=['version'=>1,'channel'=>$due>0?'stripe':'account_credit','id'=>$id,'booking_ref'=>$ref,'user_id'=>$user,'contact_name'=>(string)$data['contact_name'],'contact_email'=>(string)$data['contact_email'],'contact_phone'=>(string)($data['contact_phone']??''),'items'=>$items,'products'=>$products,'items_pence'=>$itemsTotal,'total_pence'=>$total,'credit_pence'=>$credit,'due_pence'=>$due,'balance_pence'=>$balance,'coupon'=>$coupon,'discount_pence'=>$discount,'currency'=>strtolower((string)$stripe['currency']),'livemode'=>$live,'created_at'=>date('Y-m-d H:i:s')];
        $json=json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);$hash=hash('sha256',$json);
        $pdo->prepare("INSERT INTO basket_checkouts(id,booking_ref,user_id,payload,payload_sha,currency,livemode,due_pence,credit_pence,coupon_id,state) VALUES(?,?,?,?,?,?,?,?,?,?,'creating')")->execute([$id,$ref,$user,$json,$hash,$payload['currency'],(int)$live,$due,$credit,$couponId]);
        $pdo->commit();
        return ['id'=>$id,'hash'=>$hash,'payload'=>$payload];
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack();throw $e; }
}

/** Both callers supply only a session id. Stripe is retrieved server-side, never from browser data. */
function basketCheckoutRequest(array $stripe,string $method,string $path,array $params=[],?callable $api=null,array $headers=[]): array
{
    $response=$api ? $api($method,$path,$params,$headers) : stripe_api_request($stripe,$method,$path,$params,$headers);
    if (empty($response['ok']) || !is_array($response['data']??null)) throw new RuntimeException('Stripe verification is unavailable. Please retry.');
    return $response['data'];
}

function basketCheckoutBind(PDO $pdo,string $id,array $session): void
{
    $sessionId=(string)($session['id']??'');
    if (!preg_match('/^cs_[A-Za-z0-9_]+$/D',$sessionId)) throw new RuntimeException('Invalid Stripe Checkout identity.');
    $pdo->prepare("UPDATE basket_checkouts SET stripe_session_id=?,state=IF(state='creating','ready',state) WHERE id=? AND (stripe_session_id IS NULL OR stripe_session_id=?)")->execute([$sessionId,$id,$sessionId]);
    $row=basketCheckoutRow($pdo,'SELECT stripe_session_id FROM basket_checkouts WHERE id=?',[$id]);
    if (!$row || $row['stripe_session_id']!==$sessionId) throw new RuntimeException('Stripe Checkout identity conflict.');
}

function basketCheckoutVerify(array $row,array $session,array $stripe,bool $paid=true): array
{
    $p=json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR);
    $metadata=$session['metadata']??[];
    foreach (['id','booking_ref','user_id','currency','due_pence','credit_pence'] as $key) if ((string)($p[$key]??'')!==(string)($row[$key]??'')) throw new RuntimeException('Checkout snapshot identity or amounts changed.');
    if ((bool)$p['livemode']!==(bool)$row['livemode']) throw new RuntimeException('Checkout snapshot mode changed.');
    if (!hash_equals($row['payload_sha'],hash('sha256',$row['payload'])) || ($metadata['basket_checkout_id']??'')!==$row['id'] || ($metadata['basket_checkout_sha']??'')!==$row['payload_sha'] || ($metadata['booking_ref']??'')!==$row['booking_ref'] || (string)($metadata['user_id']??'')!==(string)$row['user_id'] || ($session['client_reference_id']??'')!==$row['id'] || (!empty($row['stripe_session_id']) && ($session['id']??'')!==$row['stripe_session_id'])) throw new RuntimeException('Stripe payment identity does not match the saved checkout.');
    if (($session['mode']??'')!=='payment' || !is_bool($session['livemode']??null) || $session['livemode']!==(bool)$row['livemode'] || $session['livemode']!==basketCheckoutMode($stripe) || strtolower((string)($session['currency']??''))!==$row['currency'] || $row['currency']!==strtolower((string)$stripe['currency']) || !is_int($session['amount_total']??null) || $session['amount_total']!==(int)$row['due_pence']) throw new RuntimeException('Stripe amount, currency or payment mode does not match the saved checkout.');
    if ($paid && (($session['payment_status']??'')!=='paid' || ($session['status']??'')!=='complete')) throw new RuntimeException('Stripe has not confirmed a completed paid checkout.');
    if ($paid && !preg_match('/^pi_[A-Za-z0-9_]+$/D',is_array($session['payment_intent']??null)?(string)($session['payment_intent']['id']??''):(string)($session['payment_intent']??''))) throw new RuntimeException('Stripe payment identity is missing.');
    return $p;
}

function basketCheckoutOrder(array $p): array
{
    return ['booking_ref'=>$p['booking_ref'],'user_id'=>(int)$p['user_id'],'contact_name'=>$p['contact_name'],'contact_email'=>$p['contact_email'],'contact_phone'=>$p['contact_phone'],'items'=>$p['items'],'total'=>$p['total_pence']/100,'payment_breakdown'=>['items_total'=>$p['items_pence']/100,'coupon_discount'=>$p['discount_pence']/100,'account_credit'=>$p['credit_pence']/100,'account_debit'=>max(0,-$p['balance_pence'])/100,'card_payment'=>$p['due_pence']/100],'created_at'=>$p['created_at']];
}

/** Avoid transaction-owning/DDL helpers: these writes are part of one checkout transaction. */
function basketCheckoutLedger(PDO $pdo,array $p,string $type,int $amount,int &$balance,array $metadata,bool $credit=true): void
{
    if (!$pdo->inTransaction()) throw new RuntimeException('Checkout ledger requires a transaction.');
    if ($credit) {
        $balance+=$amount;
        $pdo->prepare('UPDATE user_credits SET balance=?,updated_at=NOW() WHERE user_id=?')->execute([$balance/100,$p['user_id']]);
    }
    $pdo->prepare('INSERT INTO finance_transactions(user_id,type,direction,amount,balance_after,reference,notes,metadata) VALUES(?,?,?,?,?,?,?,?)')->execute([$p['user_id'],$type,$amount>=0?'credit':'debit',$amount/100,$credit?$balance/100:null,$p['booking_ref'],'Checkout '.$p['booking_ref'],json_encode($metadata,JSON_THROW_ON_ERROR)]);
}

function basketCheckoutEntitlements(PDO $pdo,array $p): void
{
    // Fixed lock order: membership counter, horse counter, then subjects sorted by id.
    $products=$p['products'];
    usort($products,static fn($a,$b)=>[$a['kind']==='membership'?0:1,$a['subject']]<=>[$b['kind']==='membership'?0:1,$b['subject']]);
    foreach ($products as $product) {
        $member=$product['kind']==='membership';$table=$member?'people':'horses';$column=$member?'member_number':'logbook_number';$counter=$member?'next_member_number':'next_horse_logbook_number';
        $numberRow=basketCheckoutRow($pdo,'SELECT setting_value FROM site_settings WHERE setting_key=? FOR UPDATE',[$counter]);
        if (!$numberRow) throw new RuntimeException('Product number counter unavailable.');
        $subject=basketCheckoutRow($pdo,"SELECT * FROM `$table` WHERE id=? AND owner_user_id=? AND is_archived=0 FOR UPDATE",[$product['subject'],$p['user_id']]);
        if (!$subject) throw new RuntimeException('Paid product owner changed; administrator review is required.');
        $history=$member?'membership_purchases':'horse_logbook_purchases';$subjectColumn=$member?'member_id':'horse_id';$yearColumn=$member?'membership_year':'valid_year';
        if (basketCheckoutRow($pdo,"SELECT id FROM `$history` WHERE `$subjectColumn`=? AND `$yearColumn`=? FOR UPDATE",[$product['subject'],$product['year']])) throw new RuntimeException('Paid product already exists; administrator review is required.');
        if (empty($subject[$column])) {
            $next=max(1001,(int)$numberRow['setting_value']);
            if (!$member) $next=max($next,1+(int)$pdo->query('SELECT COALESCE(MAX(logbook_number),1000) FROM horses')->fetchColumn());
            while (basketCheckoutRow($pdo,"SELECT id FROM `$table` WHERE `$column`=?",[$next])) $next++;
            if ($member && $next>3000) throw new RuntimeException('Membership number range exhausted.');
            $pdo->prepare("UPDATE `$table` SET `$column`=?,updated_at=NOW() WHERE id=?")->execute([$next,$product['subject']]);
            $pdo->prepare('UPDATE site_settings SET setting_value=?,updated_at=NOW() WHERE setting_key=?')->execute([$next+1,$counter]);
        }
        // Product identity and rights are frozen at checkout, independent of later catalogue/year changes.
        $item=null;foreach ($p['items'] as $i=>$candidate) if (isset($p['products'][$i]) && $p['products'][$i]===$product) {$item=$candidate;break;}
        if ($member) {
            $rights=$product['rights'];
            $pdo->prepare("INSERT INTO membership_purchases(purchased_by_user_id,member_id,membership_type_id,membership_year,amount,status,allows_ride_entries_snapshot,allows_competitive_rides_snapshot,has_voting_rights_snapshot,purchased_at) VALUES(?,?,?,?,?,'active',?,?,?,NOW())")->execute([$p['user_id'],$product['subject'],$product['type'],$product['year'],basketCheckoutPence($item['price'])/100,(int)!empty($rights['allows_ride_entries']),(int)!empty($rights['allows_competitive_rides']),(int)!empty($rights['has_voting_rights'])]);
        } else $pdo->prepare("INSERT INTO horse_logbook_purchases(purchased_by_user_id,horse_id,logbook_type_id,valid_year,amount,status,purchased_at) VALUES(?,?,?,?,?,'active',NOW())")->execute([$p['user_id'],$product['subject'],$product['type'],$product['year'],basketCheckoutPence($item['price'])/100]);
    }
}

function basketCheckoutFulfil(PDO $pdo,array $stripe,string $sessionId,?callable $api=null): array
{
    basketCheckoutPrepare($pdo);
    if (!preg_match('/^cs_[A-Za-z0-9_]{1,240}$/D',$sessionId)) throw new RuntimeException('Invalid checkout session.');
    $session=basketCheckoutRequest($stripe,'GET','/v1/checkout/sessions/'.rawurlencode($sessionId),[],$api);
    if (($session['id']??'')!==$sessionId) throw new RuntimeException('Stripe returned another session.');
    $id=(string)($session['metadata']['basket_checkout_id']??'');
    if (!preg_match('/^[a-f0-9]{32}$/D',$id)) throw new RuntimeException('No durable basket checkout was found. Contact an administrator.');
    // Fee lookup is outside the transaction and is optional, as in the existing reconciliation flow.
    $intent=is_array($session['payment_intent']??null)?(string)($session['payment_intent']['id']??''):(string)($session['payment_intent']??'');
    $fee=['livemode'=>$session['livemode']??null,'stripe_session_id'=>$sessionId,'stripe_payment_intent'=>$intent,'stripe_charge_id'=>'','stripe_fee'=>null,'stripe_net'=>null];
    $pre=basketCheckoutRow($pdo,'SELECT * FROM basket_checkouts WHERE id=?',[$id]);
    if (!$pre) throw new RuntimeException('Saved checkout unavailable.');
    basketCheckoutVerify($pre,$session,$stripe);
    try {
        $pi=basketCheckoutRequest($stripe,'GET','/v1/payment_intents/'.rawurlencode($intent),['expand'=>['latest_charge.balance_transaction']],$api);
        $charge=$pi['latest_charge']??null;$tx=is_array($charge)?($charge['balance_transaction']??null):null;
        if (($pi['id']??'')===$intent && ($pi['livemode']??null)===$session['livemode'] && is_array($tx) && (int)($tx['amount']??-1)===(int)$pre['due_pence'] && strtolower((string)($tx['currency']??''))===$pre['currency'] && isset($tx['fee'],$tx['net'])) $fee=array_replace($fee,['stripe_charge_id'=>(string)$charge['id'],'stripe_fee'=>$tx['fee']/100,'stripe_net'=>$tx['net']/100]);
    } catch (Throwable $e) { /* Leave unknown fee for existing reconciliation. */ }
    return basketCheckoutCommit($pdo,$stripe,$id,$session,$fee);
}

function basketCheckoutCommit(PDO $pdo,array $stripe,string $id,?array $session,array $fee=[]): array
{
    $sessionId=(string)($session['id']??'');
    $intent=is_array($session['payment_intent']??null)?(string)($session['payment_intent']['id']??''):(string)($session['payment_intent']??'');
    try {
        $pdo->beginTransaction();
        $row=basketCheckoutRow($pdo,'SELECT * FROM basket_checkouts WHERE id=? FOR UPDATE',[$id]);
        if (!$row) throw new RuntimeException('Saved checkout unavailable.');
        if ($session !== null) $p=basketCheckoutVerify($row,$session,$stripe);
        else {
            $p=json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR);
            if (!hash_equals($row['payload_sha'],hash('sha256',$row['payload'])) || ($p['channel']??'')!=='account_credit' || (int)$row['due_pence']!==0) throw new RuntimeException('Invalid credit-only checkout.');
        }
        if ($row['state']==='fulfilled') { $pdo->commit();return ['id'=>$id,'order'=>basketCheckoutOrder($p),'already_fulfilled'=>true]; }
        if (!in_array($row['state'],['creating','ready'],true)) throw new RuntimeException('Checkout is not available for fulfilment.');
        if ($session !== null) basketCheckoutBind($pdo,$id,$session);
        $balance=basketCheckoutLockUser($pdo,(int)$p['user_id']);
        if ($p['credit_pence']>max(0,$balance)) throw new RuntimeException('Reserved account credit changed; administrator review is required.');
        if (basketCheckoutRow($pdo,'SELECT id FROM bookings WHERE booking_ref=? FOR UPDATE',[$p['booking_ref']])) throw new RuntimeException('Booking reference already exists; administrator review is required.');
        if ($p['coupon']) {
            $coupon=$p['coupon'];$locked=basketCheckoutRow($pdo,'SELECT id FROM coupons WHERE id=? FOR UPDATE',[$coupon['id']]);
            if (!$locked) throw new RuntimeException('Reserved coupon unavailable.');
            $remaining=max(0,basketCheckoutPence($coupon['amount'])-$p['discount_pence']);
            $pdo->prepare('UPDATE coupons SET use_count=use_count+1,updated_at=NOW() WHERE id=?')->execute([$coupon['id']]);
            $pdo->prepare("INSERT INTO coupon_redemptions(coupon_id,user_id,booking_ref,applied_amount,credit_amount,status,created_at,redeemed_at) VALUES(?,?,?,?,?,'redeemed',NOW(),NOW())")->execute([$coupon['id'],$p['user_id'],$p['booking_ref'],$p['discount_pence']/100,$remaining/100]);
            $pdo->prepare("INSERT INTO coupon_audit(coupon_id,actor_user_id,action,notes,created_at) VALUES(?,?,'redeemed',?,NOW())")->execute([$coupon['id'],$p['user_id'],'Applied to '.$p['booking_ref']]);
            $couponMeta=['coupon_id'=>$coupon['id'],'coupon_code'=>$coupon['code']];
            basketCheckoutLedger($pdo,$p,'coupon_discount',$p['discount_pence'],$balance,$couponMeta,false);
            if ($remaining) basketCheckoutLedger($pdo,$p,'coupon_partial_credit',$remaining,$balance,$couponMeta);
        }
        basketCheckoutEntitlements($pdo,$p);
        $order=basketCheckoutOrder($p);
        // This helper's schema setup is explicitly skipped while in our transaction.
        $alerts=[];if (!append_booking_record($order,$alerts,$pdo,false)) throw new RuntimeException('Could not record paid booking.');
        $metadata=$fee+['contact_email'=>$p['contact_email'],'contact_name'=>$p['contact_name'],'items'=>count($p['items']),'payment_method'=>$p['channel'],'payment_due'=>$p['due_pence']/100,'credit_before'=>$p['balance_pence']/100,'basket_checkout_id'=>$id];
        $metadata['event_ids']=implode(',',array_unique(array_filter(array_map(static fn($item)=>(int)($item['event_id']??0),$p['items']))));
        $metadata['membership_years']=implode(',',array_unique(array_column($p['products'],'year')));
        if ($p['due_pence']>0) basketCheckoutLedger($pdo,$p,'payment_stripe',$p['due_pence'],$balance,$metadata);
        basketCheckoutLedger($pdo,$p,'checkout',-$p['total_pence'],$balance,$metadata);
        $pdo->prepare("UPDATE basket_checkouts SET state='fulfilled',stripe_payment_intent=?,fulfilled_at=NOW() WHERE id=?")->execute([$intent!==''?$intent:null,$id]);
        $saved=$pdo->prepare('SELECT session_id,basket_json FROM baskets WHERE user_id=? FOR UPDATE');$saved->execute([$p['user_id']]);
        foreach ($saved->fetchAll() as $basket) {
            $items=json_decode((string)$basket['basket_json'],true);
            if (is_array($items) && array_values($items)===$p['items']) $pdo->prepare('DELETE FROM baskets WHERE session_id=? AND user_id=?')->execute([$basket['session_id'],$p['user_id']]);
        }
        $keys=['receipt'];foreach ($p['items'] as $index=>$item) if (!empty($item['metadata']['is_late_entry'])) $keys[]='late:'.$index;
        foreach ($keys as $key) $pdo->prepare("INSERT INTO basket_checkout_mail(checkout_id,delivery_key,state) VALUES(?,?,'pending')")->execute([$id,$key]);
        $pdo->commit();
        return ['id'=>$id,'order'=>$order,'already_fulfilled'=>false];
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack();throw $e; }
}

/** Atomic claim committed before SMTP. Ambiguous/failed attempts require review, never automatic resend. */
function basketCheckoutDispatch(PDO $pdo,string $id,?callable $send=null): void
{
    if ($pdo->inTransaction()) throw new RuntimeException('Mail must be sent after commit.');
    $row=basketCheckoutRow($pdo,"SELECT * FROM basket_checkouts WHERE id=? AND state='fulfilled'",[$id]);
    if (!$row) return;
    $p=json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR);$order=basketCheckoutOrder($p);
    $rows=$pdo->prepare("SELECT id,delivery_key FROM basket_checkout_mail WHERE checkout_id=? AND state='pending' ORDER BY id");$rows->execute([$id]);
    foreach ($rows->fetchAll() as $delivery) {
        $claim=$pdo->prepare("UPDATE basket_checkout_mail SET state='sending',attempted_at=NOW() WHERE id=? AND state='pending'");$claim->execute([$delivery['id']]);
        if (!$claim->rowCount()) continue;
        try {
            if ($send) $ok=$send($delivery['delivery_key'],$order);
            else {
                $settings=getSiteSettings($pdo);$email=getEmailSettings($pdo);
                if ($delivery['delivery_key']==='receipt') {
                    $payload=render_booking_confirmation_email($order,$settings,$email);
                    $ok=send_logged_email($pdo,$p['contact_email'],$payload['subject'],$payload['html'],$payload['text'],['type'=>'booking_confirmation','booking_ref'=>$p['booking_ref'],'user_id'=>$p['user_id'],'source'=>'durable_basket_checkout']);
                } else {
                    $index=(int)substr($delivery['delivery_key'],5);$late=$order;$late['items']=[$p['items'][$index]];
                    send_late_entry_alerts($pdo,$late,$settings,$email);$ok=true;
                }
            }
            $pdo->prepare('UPDATE basket_checkout_mail SET state=?,finished_at=NOW() WHERE id=?')->execute([$ok?'sent':'failed',$delivery['id']]);
        } catch (Throwable $e) {
            // Keep the claim if status recording itself fails; another callback must not resend.
            $pdo->prepare("UPDATE basket_checkout_mail SET state='failed',finished_at=NOW() WHERE id=?")->execute([$delivery['id']]);
            error_log('Basket checkout mail requires review: '.$id.' / '.$delivery['delivery_key']);
        }
    }
}

/** Plain-text PaymentIntent description built only from the immutable purchase snapshot. */
function basketCheckoutDescription(array $snapshot): string
{
    $text=static function(mixed ...$values): string {
        foreach ($values as $value) {
            if (!is_scalar($value)) continue;
            $value=trim(preg_replace('/[\x00-\x1F\x7F\s]+/u',' ',(string)$value) ?? '');
            if ($value!=='') return $value;
        }
        return '';
    };
    $details=[];
    foreach ($snapshot['items']??[] as $index=>$item) {
        $meta=is_array($item['metadata']??null)?$item['metadata']:[];
        $product=$snapshot['products'][$index]??[];
        $kind=$product['kind']??$item['booking_type']??'ride';
        if ($kind==='membership') {
            $year=$text($product['year']??null,$item['membership_year']??null,$meta['membership_year']??null);
            $person=$text($item['member_name']??null,$meta['member_name']??null,$item['rider_name']??null,$meta['rider_name']??null);
            $category=$text($item['membership_name']??null,$meta['membership_name']??null);
            $label='Membership'.($year!==''?' '.$year:'');
            if ($person!=='') $label.=': '.$person.($category!==''?' ('.$category.')':'');
            elseif ($category!=='') $label.=': '.$category;
        } elseif ($kind==='horse_logbook') {
            $year=$text($product['year']??null,$item['logbook_year']??null,$meta['logbook_year']??null);
            $horse=$text($item['horse_name']??null,$meta['horse_name']??null);
            $label='Logbook'.($year!==''?' '.$year:'').($horse!==''?': '.$horse:'');
        } else {
            $title=$text($item['event_title']??null,$meta['event_title']??null,'Event entry');
            $rider=$text($item['rider_name']??null,$meta['rider_name']??null);
            $horse=$text($item['horse_name']??null,$meta['horse_name']??null);
            $names=array_filter([$rider,$horse],static fn($name)=>$name!=='');
            $label='Event: '.$title.($names?' ('.implode(' / ',$names).')':'');
        }
        $details[]=$label;
    }
    $description=$text($snapshot['booking_ref']??'').($details?' | '.implode('; ',$details):' | Purchase');
    return mb_strlen($description,'UTF-8')>500 ? mb_substr($description,0,497,'UTF-8').'...' : $description;
}

function basketCheckoutStart(PDO $pdo,array $stripe,array $data,array $params,?callable $api=null): array
{
    $snapshot=basketCheckoutCreate($pdo,$stripe,$data);
    $id=$snapshot['id'];
    $params['payment_intent_data']['description']=basketCheckoutDescription($snapshot['payload']);
    $params['client_reference_id']=$id;
    $params['metadata']=array_replace($params['metadata']??[],['basket_checkout_id'=>$id,'basket_checkout_sha'=>$snapshot['hash'],'booking_ref'=>$snapshot['payload']['booking_ref'],'user_id'=>(string)$snapshot['payload']['user_id']]);
    $amount=0;foreach ($params['line_items']??[] as $item) $amount+=(int)$item['price_data']['unit_amount']*(int)($item['quantity']??1);
    if ($amount!==$snapshot['payload']['due_pence']) {
        $pdo->prepare("UPDATE basket_checkouts SET state='cancelled' WHERE id=? AND state='creating'")->execute([$id]);
        throw new RuntimeException('Stripe line amounts do not match the saved checkout.');
    }
    $headers=['Idempotency-Key: basket-checkout-'.$id];
    $response=$api ? $api('POST','/v1/checkout/sessions',$params,$headers) : stripe_api_request($stripe,'POST','/v1/checkout/sessions',$params,$headers);
    if (empty($response['ok']) || !is_array($response['data']??null)) {
        // An HTTP rejection is definitive; transport/5xx/409 outcomes can be ambiguous.
        $status=(int)($response['status']??0);
        if ($status>=400 && $status<500 && $status!==409) $pdo->prepare("UPDATE basket_checkouts SET state='cancelled' WHERE id=? AND state='creating'")->execute([$id]);
        throw new RuntimeException('Could not prepare Stripe payment. Checkout reference '.$snapshot['payload']['booking_ref'].'. Contact us before retrying if payment preparation remains in progress.');
    }
    $session=$response['data'];
    $row=basketCheckoutRow($pdo,'SELECT * FROM basket_checkouts WHERE id=?',[$id]);
    basketCheckoutVerify($row,$session,$stripe,false);
    if (empty($session['url'])) throw new RuntimeException('Stripe Checkout URL unavailable.');
    basketCheckoutBind($pdo,$id,$session);
    return ['checkout_id'=>$id,'session'=>$session];
}

/** Only a verified expired Stripe session releases a pending credit/coupon reservation. */
function basketCheckoutExpire(PDO $pdo,array $stripe,string $sessionId,?callable $api=null): bool
{
    basketCheckoutPrepare($pdo);
    $session=basketCheckoutRequest($stripe,'GET','/v1/checkout/sessions/'.rawurlencode($sessionId),[],$api);
    if (($session['id']??'')!==$sessionId || ($session['status']??'')!=='expired' || ($session['payment_status']??'')==='paid') throw new RuntimeException('Stripe has not confirmed an unpaid expired checkout.');
    $id=(string)($session['metadata']['basket_checkout_id']??'');
    try {
        $pdo->beginTransaction();
        $row=basketCheckoutRow($pdo,'SELECT * FROM basket_checkouts WHERE id=? FOR UPDATE',[$id]);
        if (!$row) throw new RuntimeException('Saved checkout unavailable.');
        basketCheckoutVerify($row,$session,$stripe,false);
        if ($row['state']==='fulfilled') throw new RuntimeException('A fulfilled checkout cannot be released.');
        $pdo->prepare("UPDATE basket_checkouts SET state='cancelled' WHERE id=? AND state IN ('creating','ready')")->execute([$id]);
        $pdo->commit();return true;
    } catch (Throwable $e) {if ($pdo->inTransaction()) $pdo->rollBack();throw $e;}
}

function basketCheckoutCredit(PDO $pdo,array $stripe,array $data): array
{
    if (basketCheckoutPence($data['payment_due']??-1)!==0) throw new RuntimeException('Card payment required.');
    $snapshot=basketCheckoutCreate($pdo,$stripe,$data);
    return basketCheckoutCommit($pdo,$stripe,$snapshot['id'],null);
}

/** Signature verification belongs at the HTTP boundary; tests inject only a mocked Stripe API/mail. */
function stripeCheckoutHandleEvent(PDO $pdo,array $stripe,array $event,?callable $api=null,?callable $send=null): void
{
    $type=(string)($event['type']??'');
    if (!in_array($type,['checkout.session.completed','checkout.session.expired'],true)) return;
    $session=(array)($event['data']['object']??[]);
    $metadata=$session['metadata']??[];
    if (empty($metadata['misc_payment_request_id']) && empty($metadata['basket_checkout_id']) && empty($metadata['booking_ref'])) return;
    if (!is_bool($event['livemode']??null) || $event['livemode']!==basketCheckoutMode($stripe) || ($session['livemode']??null)!==$event['livemode']) throw new RuntimeException('Stripe event payment mode mismatch.');
    if ($type==='checkout.session.expired') {
        if (!empty($metadata['basket_checkout_id'])) basketCheckoutExpire($pdo,$stripe,(string)($session['id']??''),$api);
    } elseif (!empty($metadata['misc_payment_request_id'])) {
        $alerts=[];
        if (($session['payment_status']??'')==='paid' && !miscPaymentComplete($pdo,$session,$alerts,$stripe)) throw new RuntimeException('Payment request could not be recorded.');
    } elseif (!empty($metadata['basket_checkout_id'])) {
        $completed=basketCheckoutFulfil($pdo,$stripe,(string)($session['id']??''),$api);
        try { basketCheckoutDispatch($pdo,$completed['id'],$send); }
        catch (Throwable $e) { error_log('Basket receipt dispatch requires review: '.$completed['id']); }
    } else throw new RuntimeException('Legacy basket checkout requires manual reconciliation.');
}
