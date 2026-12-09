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
date_default_timezone_set('Europe/London');
const DURABLE_FIXTURE_TABLES=['basket_checkouts','basket_checkout_mail','users','people','membership_types','membership_purchases','horses','horse_qualifications','horse_logbook_types','horse_logbook_purchases','site_settings','user_credits','finance_transactions','coupons','coupon_redemptions','coupon_audit','bookings','booking_items','baskets'];
function concurrentCheck(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}
class ConcurrentCheckoutPDO extends PDO {
    public function __construct(array $db,private string $prefix) {
        if(!preg_match('/^ctest_[a-f0-9]{12}_$/D',$prefix))throw new RuntimeException('Invalid fixture prefix');
        parent::__construct('mysql:host='.$db['host'].';port='.($db['port']??3306).';dbname='.$db['name'].';charset=utf8mb4',$db['user'],$db['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    }
    private function sql(string $sql):string {
        $pattern='/\b('.implode('|',DURABLE_FIXTURE_TABLES).')\b/';
        return preg_replace_callback($pattern,fn($m)=>$this->prefix.$m[1],$sql);
    }
    public function exec(string $statement):int|false {
        if($this->inTransaction()&&preg_match('/^\s*(?:CREATE|ALTER|DROP|RENAME|TRUNCATE)\b/i',$statement))throw new RuntimeException('DDL inside checkout');
        return parent::exec($this->sql($statement));
    }
    public function query(string $query,?int $fetchMode=null,mixed ...$args):PDOStatement|false {
        return $fetchMode===null?parent::query($this->sql($query)):parent::query($this->sql($query),$fetchMode,...$args);
    }
    public function prepare(string $query,array $options=[]):PDOStatement|false{return parent::prepare($this->sql($query),$options);}
}
$config=loadAppConfig();$db=$config['db'];
$stripe=['secret_key'=>'sk_test_mock','publishable_key'=>'pk_test_mock','currency'=>'gbp'];
if(($argv[1]??'')==='--worker') {
    $prefix=$argv[2];$dir=$argv[3];$worker=$argv[4];
    if(!str_starts_with($dir,'/tmp/ildra-checkout-concurrent-')||!is_dir($dir))throw new RuntimeException('Invalid worker fixture');
    $pdo=new ConcurrentCheckoutPDO($db,$prefix);basketCheckoutPrepare($pdo);
    file_put_contents($dir.'/ready-'.$worker,'ready');
    $until=microtime(true)+20;while(!is_file($dir.'/go')){if(microtime(true)>$until)throw new RuntimeException('Worker barrier timeout');usleep(10000);}
    $session=json_decode(file_get_contents($dir.'/session.json'),true,512,JSON_THROW_ON_ERROR);
    $api=static fn($method,$path,$params=[],$headers=[])=>str_contains($path,'/checkout/sessions/')?['ok'=>true,'data'=>$session]:['ok'=>false];
    $result=basketCheckoutFulfil($pdo,$stripe,$session['id'],$api);
    basketCheckoutDispatch($pdo,$result['id'],function($key,$order)use($pdo,$dir){concurrentCheck(!$pdo->inTransaction(),'Mail before commit');file_put_contents($dir.'/sent.log',$key."\n",FILE_APPEND|LOCK_EX);usleep(50000);return true;});
    echo json_encode(['already'=>$result['already_fulfilled']]);exit;
}
$prefix='ctest_'.bin2hex(random_bytes(6)).'_';
$dir='/tmp/ildra-checkout-concurrent-'.bin2hex(random_bytes(8));mkdir($dir,0700);
$raw=new PDO('mysql:host='.$db['host'].';port='.($db['port']??3306).';dbname='.$db['name'].';charset=utf8mb4',$db['user'],$db['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$workers=[];
try {
    foreach(DURABLE_FIXTURE_TABLES as $table)if(!in_array($table,['basket_checkouts','basket_checkout_mail'],true))$raw->exec("CREATE TABLE `$prefix$table` LIKE `$table`");
    $pdo=new ConcurrentCheckoutPDO($db,$prefix);basketCheckoutPrepare($pdo);
    $pdo->exec("INSERT INTO users(id,email,password_hash,role_id) VALUES(900001,'concurrent@example.invalid','not-a-password',1)");
    $pdo->exec("INSERT INTO people(id,owner_user_id,first_name,last_name) VALUES(900001,900001,'Concurrent','Rider')");
    $pdo->exec("INSERT INTO horses(id,owner_user_id,name) VALUES(900001,900001,'Concurrent Horse')");
    $pdo->exec("INSERT INTO membership_types(id,name,cost,membership_year,status,allows_ride_entries) VALUES(900001,'Fixture',20,2027,'published',1)");
    $pdo->exec("UPDATE site_settings SET setting_value='1001' WHERE setting_key IN ('next_member_number','next_horse_logbook_number')");
    $pdo->exec("INSERT INTO user_credits(user_id,balance) VALUES(900001,10)");
    $pdo->exec("INSERT INTO coupons(id,code,title,amount,valid_from,valid_until,usage_limit,status,created_at,updated_at) VALUES(900001,'CONCURRENT','Fixture',5,'2020-01-01','2099-01-01',1,'active',NOW(),NOW())");
    $year=membership_purchase_year(getSiteSettings($pdo));$logbook=(int)$pdo->query('SELECT id FROM horse_logbook_types LIMIT 1')->fetchColumn();
    $items=[['price'=>50,'event_title'=>'Concurrent ride','metadata'=>['is_late_entry'=>true]],['booking_type'=>'membership','member_id'=>900001,'membership_type_id'=>900001,'membership_year'=>$year,'price'=>20],['booking_type'=>'horse_logbook','horse_id'=>900001,'logbook_type_id'=>$logbook,'logbook_year'=>$year,'price'=>10]];
    $snapshot=basketCheckoutCreate($pdo,$stripe,['booking_ref'=>'BK-CONCURRENT123','user_id'=>900001,'contact_name'=>'Fixture','contact_email'=>'concurrent@example.invalid','basket'=>$items,'total'=>75,'coupon_code'=>'CONCURRENT','coupon_discount'=>5,'credit_to_use'=>10,'payment_due'=>65]);
    $session=['id'=>'cs_test_concurrent','mode'=>'payment','status'=>'complete','payment_status'=>'paid','livemode'=>false,'amount_total'=>6500,'currency'=>'gbp','payment_intent'=>'pi_concurrent','client_reference_id'=>$snapshot['id'],'metadata'=>['basket_checkout_id'=>$snapshot['id'],'basket_checkout_sha'=>$snapshot['hash'],'booking_ref'=>'BK-CONCURRENT123','user_id'=>'900001']];
    file_put_contents($dir.'/session.json',json_encode($session,JSON_THROW_ON_ERROR));chmod($dir.'/session.json',0600);
    for($i=0;$i<2;$i++) {
        $pipes=[];$process=proc_open([PHP_BINARY,__FILE__,'--worker',$prefix,$dir,(string)$i],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($process))throw new RuntimeException('Cannot start fixture worker');fclose($pipes[0]);$workers[]=[$process,$pipes];
    }
    $until=microtime(true)+20;while(!is_file($dir.'/ready-0')||!is_file($dir.'/ready-1')){if(microtime(true)>$until)throw new RuntimeException('Concurrent fixtures did not reach barrier');usleep(10000);}
    file_put_contents($dir.'/go','go');$outcomes=[];
    foreach($workers as [$process,$pipes]) {
        $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($process);
        concurrentCheck($code===0,'Worker failed: '.$err);$outcomes[]=json_decode($out,true,512,JSON_THROW_ON_ERROR)['already'];
    }
    $workers=[];sort($outcomes);concurrentCheck($outcomes===[false,true],'One writer and one idempotent duplicate');
    foreach(['bookings'=>1,'booking_items'=>3,'membership_purchases'=>1,'horse_logbook_purchases'=>1,'finance_transactions'=>3,'coupon_redemptions'=>1,'basket_checkout_mail'=>2] as $table=>$count)concurrentCheck((int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn()===$count,'Concurrent duplicate in '.$table);
    concurrentCheck((float)$pdo->query('SELECT balance FROM user_credits WHERE user_id=900001')->fetchColumn()===0.0,'Concurrent credit deducted once');
    concurrentCheck((int)$pdo->query("SELECT setting_value FROM site_settings WHERE setting_key='next_member_number'")->fetchColumn()===1002,'Member number allocated once');
    concurrentCheck((int)$pdo->query("SELECT setting_value FROM site_settings WHERE setting_key='next_horse_logbook_number'")->fetchColumn()===1002,'Horse number allocated once');
    $sent=file($dir.'/sent.log',FILE_IGNORE_NEW_LINES);sort($sent);concurrentCheck($sent===['late:0','receipt'],'Concurrent receipt claims deduplicated');
    echo "Concurrent callbacks passed: two independent processes, one mixed booking, atomic entitlements/numbering/coupon/credit/ledger, receipt and late alert sent once. Only uniquely prefixed fixture tables; mocked Stripe/email.\n";
} finally {
    foreach($workers as [$process,$pipes]){proc_terminate($process);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($process);}
    foreach(array_reverse(DURABLE_FIXTURE_TABLES) as $table)$raw->exec("DROP TABLE IF EXISTS `$prefix$table`");
    foreach(glob($dir.'/*') as $path)unlink($path);rmdir($dir);
}
