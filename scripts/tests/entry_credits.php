<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404);exit; }
require dirname(__DIR__,2).'/app_config.php';
require dirname(__DIR__,2).'/db.php';
require dirname(__DIR__,2).'/helpers.php';
require dirname(__DIR__,2).'/entry_credits.php';
function creditCheck(bool $ok,string $why):void { if (!$ok) throw new RuntimeException($why); }
$alerts=[];$pdo=createPdo(loadAppConfig(),$alerts);if (!$pdo) throw new RuntimeException('Database unavailable');
// Shadow every installed table before any application helper can mutate data.
foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
 $quoted=str_replace('`','``',$table);
 $pdo->exec("CREATE TEMPORARY TABLE credit_seed LIKE `$quoted`");
 $pdo->exec("CREATE TEMPORARY TABLE `$quoted` LIKE credit_seed");
 $pdo->exec('DROP TEMPORARY TABLE credit_seed');
 creditCheck(str_contains($pdo->query("SHOW CREATE TABLE `$quoted`")->fetch(PDO::FETCH_NUM)[1],'CREATE TEMPORARY TABLE'),'Isolation failed');
}
// Also isolate the additive claim table when it is not installed yet.
$pdo->exec("CREATE TEMPORARY TABLE IF NOT EXISTS finance_submission_claims (
 submission_key VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB");
$pdo->exec("INSERT INTO users(id,email,password_hash,first_name,last_name) VALUES(99001,'payer@example.invalid','fixture','Paying','Account'),(99002,'rider@example.invalid','fixture','Different','Rider')");
$pdo->exec("INSERT INTO events(id,title,event_date,status,event_type_id) VALUES(99001,'Credit fixture ride','2027-01-10','published',1),(99002,'Other ride','2027-01-11','published',1)");
$pdo->exec("INSERT INTO bookings(id,new_id,booking_ref,user_id,contact_email,total) VALUES(99001,99001,'CREDIT-BOOKING',99001,'rider@example.invalid',20)");
$pdo->exec("INSERT INTO booking_items(id,booking_id,event_id,event_title,price,metadata,is_withdrawn) VALUES(99001,99001,99001,'Credit fixture ride',20,'{\"rider_name\":\"Different Rider\",\"person_id\":99002}',0)");
$actor=['id'=>99,'role'=>'developer','email'=>'admin@example.invalid','first_name'=>'Test','last_name'=>'Admin'];
$apply=static function(string $amount='5.00',string $reason='Member rate adjustment',int $eventId=99001,?array $who=null,string $token='fixture-token')use($pdo,$actor){$errors=[];$result=applyEntryCredit($pdo,$who??$actor,$eventId,99001,$amount,$reason,$token,$errors);return [$result,$errors];};
$_SESSION['entry_credit_tokens'][99001]='fixture-token';
foreach (['organiser','manager','user'] as $role) creditCheck(!$apply('5','Reason',99001,['role'=>$role])[0],'Unauthorised role credited');
creditCheck(!$apply('5','Reason',99002)[0],'Wrong ride credited');
creditCheck(!$apply('5','Reason',99001,null,'wrong-token')[0],'Wrong token accepted');
foreach (['0','-5','0.001','5.555','invalid','1e10'] as $amount) creditCheck(!$apply($amount)[0],'Invalid amount accepted');
creditCheck(!$apply('5','')[0],'Missing reason accepted');
creditCheck((int)$pdo->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn()===0,'Rejected action wrote finance');
[$result,$errors]=$apply();creditCheck((bool)$result && !$errors,'Partial credit failed');
creditCheck((float)$pdo->query('SELECT balance FROM user_credits WHERE user_id=99001')->fetchColumn()===5.0,'Payer not credited');
creditCheck(!$pdo->query('SELECT balance FROM user_credits WHERE user_id=99002')->fetchColumn(),'Rider account wrongly credited');
$txn=$pdo->query('SELECT * FROM finance_transactions')->fetch();$meta=json_decode($txn['metadata'],true);
creditCheck($txn['type']==='manual_credit' && $txn['reference']==='CREDIT-BOOKING' && $txn['notes']==='Member rate adjustment','Ledger context missing');
foreach (['event_id'=>99001,'booking_id'=>99001,'booking_item_id'=>99001,'user_id'=>99001,'actor_user_id'=>99] as $key=>$value) creditCheck((int)$meta[$key]===$value,'Missing identifier '.$key);
creditCheck($meta['booking_ref']==='CREDIT-BOOKING' && $meta['rider_name']==='Different Rider','Reference/rider missing');
creditCheck(finance_event_adjustment_amount($txn)===5.0,'Ride adjustment not counted correctly');
creditCheck((int)$pdo->query('SELECT is_withdrawn FROM booking_items WHERE id=99001')->fetchColumn()===0,'Entry withdrawn');
creditCheck((float)$pdo->query('SELECT price FROM booking_items WHERE id=99001')->fetchColumn()===20.0,'Original entry changed');
creditCheck(!$apply()[0] && (int)$pdo->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn()===1,'Repeated submission credited twice');
creditCheck($pdo->query('SELECT action_key FROM admin_audit_log')->fetchColumn()==='finance.entry_credit','Admin audit absent');
// Simulate a committed credit whose session-token removal was lost on interruption.
$_SESSION['entry_credit_tokens'][99001]='fixture-token';
creditCheck(!$apply()[0],'Restored session token credited twice');
creditCheck((int)$pdo->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn()===1,'Replay added ledger row');
creditCheck((float)$pdo->query('SELECT balance FROM user_credits WHERE user_id=99001')->fetchColumn()===5.0,'Replay changed balance');
// A failed ledger write must roll back its claim, allowing a corrected retry.
$rollbackKey='fixture-rollback';$errors=[];
creditCheck(!record_finance_transaction($pdo,['user_id'=>99001,'amount'=>1,'submission_key'=>$rollbackKey,'type'=>str_repeat('x',100)],$errors),'Expected ledger failure');
creditCheck((int)$pdo->query("SELECT COUNT(*) FROM finance_submission_claims WHERE submission_key='fixture-rollback'")->fetchColumn()===0,'Failed write retained claim');
$errors=[];
creditCheck(record_finance_transaction($pdo,['user_id'=>99001,'amount'=>1,'submission_key'=>$rollbackKey,'type'=>'manual_credit'],$errors),'Retry after rollback failed');
$_SESSION['entry_credit_tokens'][99001]='fixture-token';$pdo->exec('UPDATE users SET is_archived=1 WHERE id=99001');creditCheck(!$apply()[0],'Archived payer credited');
$pdo->exec('UPDATE users SET is_archived=0 WHERE id=99001');
$pdo->exec('UPDATE booking_items SET is_withdrawn=1 WHERE id=99001');creditCheck(!$apply()[0],'Withdrawn entry credited');
$pdo->exec('UPDATE booking_items SET is_withdrawn=0 WHERE id=99001');
// Existing finance callers without a submission key retain their normal behaviour.
$errors=[];
creditCheck(record_finance_transaction($pdo,['user_id'=>99002,'amount'=>2,'type'=>'manual_credit'],$errors),'Unkeyed finance write failed');
creditCheck((float)$pdo->query('SELECT balance FROM user_credits WHERE user_id=99002')->fetchColumn()===2.0,'Unkeyed balance incorrect');
// Exercise the actual request creation branch with fake Stripe/email transports.
function stripe_is_enabled(array $config):bool{return true;}
function stripe_create_checkout_session(array $config,array $params):array{static $number=0;return ['ok'=>true,'data'=>['id'=>'cs_fixture_'.(++$number),'url'=>'https://example.invalid/pay']];}
function auth_cookie_secure():bool{return false;}
function fetchEventById(PDO $pdo,int $id):?array{$q=$pdo->prepare('SELECT * FROM events WHERE id=?');$q->execute([$id]);return $q->fetch()?:null;}
function email_public_asset_url(string $path,array $settings):string{return 'https://example.invalid/';}
function getSiteSettings(PDO $pdo):array{return [];}
function getEmailSettings(PDO $pdo):array{return [];}
function wrap_user_email_html(...$args):string{return 'Fixture email';}
function email_cta_button_html(...$args):string{return 'Fixture button';}
function send_logged_email(...$args):bool{return true;}
class CreditTestRedirect extends RuntimeException{}
function creditTestHeader(string $header):void{$GLOBALS['creditTestLocation']=$header;}
$financeSource=file_get_contents(dirname(__DIR__,2).'/admin/finance.php');
$start=strpos($financeSource,"    if ($"."action === 'create_misc_payment') {");
$end=strpos($financeSource,"    } elseif ($"."action === 'resend_misc_payment_request')",$start);
$branch=substr($financeSource,$start,$end-$start).'    }';
$branch=str_replace('header(', 'creditTestHeader(', $branch);
$branch=str_replace('exit;', 'throw new CreditTestRedirect();', $branch);
$action='create_misc_payment';$canCreateMiscPayment=true;$stripeConfig=['currency'=>'gbp'];$miscPaymentCsrf='csrf-fixture';$siteBase='';$currentUser=$actor;$_SERVER['HTTP_HOST']='example.invalid';
foreach ([99001,0] as $entryId) {
 $alerts=[];$successMessage=null;$paymentReturnEventId=0;
 $_POST=['recipient_email'=>'rider@example.invalid','description'=>'Fixture additional charge','amount'=>'5.00','event_id'=>99001,'booking_item_id'=>$entryId,'csrf'=>'csrf-fixture'];
 try{eval($branch);}catch(CreditTestRedirect $e){}
 creditCheck(!$alerts,'Payment request fixture failed');
 creditCheck($GLOBALS['creditTestLocation']===($entryId?'Location: event_entries.php?event_id=99001':'Location: finance.php?tab=requests'),'Request returned to wrong page');
 if($entryId){$stored=$pdo->query('SELECT event_id,booking_item_id,created_by_user_id FROM misc_payment_requests ORDER BY id DESC LIMIT 1')->fetch();creditCheck((int)$stored['event_id']===99001 && (int)$stored['booking_item_id']===99001 && (int)$stored['created_by_user_id']===99,'Payment request links missing');}
}
// Render the actual popup for isolated browser verification.
if (!function_exists('csrf_input')) {function csrf_input():string{return '<input type="hidden" name="csrf" value="fixture">';}}
$canCreditEntry=true;$entryCreditErrorId=0;$event=['title'=>'Credit fixture ride'];
ob_start();require dirname(__DIR__,2).'/admin/entry_credit_modal.php';$modal=ob_get_clean();
if (!empty($argv[1]) && str_starts_with($argv[1],'/tmp/')) file_put_contents($argv[1],$modal);
echo "PASS: partial credit to booking payer, ride/booking linkage, ledger/audit, permissions, validation, duplicate submission including restored sessions, claim rollback/retry, unkeyed finance writes, active entry, archived-account and payment-request return checks. Temporary tables only.\n";
