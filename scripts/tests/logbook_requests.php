<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404);exit; }
require dirname(__DIR__,2).'/app_config.php';
require dirname(__DIR__,2).'/db.php';
require dirname(__DIR__,2).'/helpers.php';
require dirname(__DIR__,2).'/logbook_requests.php';
function requestCheck(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
function requestReject(callable $f,string $why):void {try{$f();}catch(Throwable $e){return;}throw new RuntimeException($why);}
class LogbookRequestTestPDO extends PDO {
    public bool $failItem=false;
    public function exec(string $sql):int|false {
        if ($this->inTransaction() && preg_match('/^\s*(CREATE|ALTER|DROP)\b/i',$sql)) throw new RuntimeException('DDL inside request transaction');
        $sql=preg_replace('/CREATE TABLE IF NOT EXISTS (horse_logbook_requests|horse_logbook_request_items)\b/','CREATE TEMPORARY TABLE IF NOT EXISTS $1',$sql);
        return parent::exec($sql);
    }
    public function prepare(string $sql,array $options=[]):PDOStatement|false {
        if ($this->failItem && str_starts_with($sql,'INSERT INTO horse_logbook_request_items')) throw new PDOException('Injected item save failure');
        return parent::prepare($sql,$options);
    }
}
$db=loadAppConfig()['db'];
$pdo=new LogbookRequestTestPDO('mysql:host='.$db['host'].';port='.($db['port']??3306).';dbname='.$db['name'].';charset=utf8mb4',$db['user'],$db['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
foreach (['users','horses','horse_logbook_purchases','horse_qualifications'] as $table) {
    $pdo->exec("CREATE TEMPORARY TABLE request_seed LIKE `$table`");$pdo->exec("CREATE TEMPORARY TABLE `$table` LIKE request_seed");$pdo->exec('DROP TEMPORARY TABLE request_seed');
}
// Support running this fixture before the purchase-kind migration is installed.
if (!$pdo->query("SHOW COLUMNS FROM horse_logbook_purchases LIKE 'purchase_kind'")->fetch()) $pdo->exec('ALTER TABLE horse_logbook_purchases ADD COLUMN purchase_kind VARCHAR(10) DEFAULT NULL');
ensureLogbookRequestTables($pdo);
foreach(['users','horses','horse_logbook_purchases','horse_logbook_requests','horse_logbook_request_items','horse_qualifications'] as $table) requestCheck(str_contains($pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1],'CREATE TEMPORARY TABLE'),'Fixture not isolated: '.$table);
$pdo->exec("INSERT INTO users(id,email,password_hash,first_name,last_name) VALUES(99001,'owner@example.invalid','fixture','Jane','Owner')");
$pdo->exec("INSERT INTO horse_qualifications(id,name) VALUES(99001,'Silver')");
$pdo->exec("INSERT INTO horses(id,owner_user_id,name,logbook_number,is_archived) VALUES(99001,99001,'New Horse',1001,0),(99002,99001,'Renewal Horse',1002,0),(99003,99001,'Archived Horse',1003,1),(99004,99001,'Imported Horse',1004,0)");
$pdo->exec("UPDATE horses SET owner_name='Horse Owner',qualification_id=99001,year_of_birth='2015',sex='Mare',height_cm=152,colour='Bay',passport_number='PASS-123' WHERE id=99001");
$pdo->exec("UPDATE horses SET owner_name=' JANE  OWNER ' WHERE id=99002");
$pdo->exec("INSERT INTO horse_logbook_purchases(id,horse_id,logbook_type_id,valid_year,amount,status,purchase_kind,purchased_at) VALUES(99001,99001,1,2027,10,'active','new','2026-12-19 10:00:00'),(99002,99002,1,2027,10,'pending','renewal','2026-12-19 10:00:00'),(99003,99003,1,2027,10,'active','new',NOW()),(99004,99004,0,2026,0,'active',NULL,NULL),(99005,99002,1,2025,10,'expired',NULL,'2025-01-01 10:00:00')");
$actor=['id'=>99001,'role'=>'admin','first_name'=>'Test','last_name'=>'Admin'];
foreach(['developer','superadmin','admin','manager'] as $role) requestCheck(logbookRequestsAllowed(array_replace($actor,['role'=>$role])),'Authorised role denied');
foreach(['user','organiser',''] as $role) requestCheck(!logbookRequestsAllowed(array_replace($actor,['role'=>$role])),'Unauthorised role allowed');
$preview=static function()use($pdo):array{$expected=[];foreach(pendingLogbookRequests($pdo)as$row)$expected[(int)$row['purchase_id']]=logbookRequestFingerprint($row);return $expected;};
$expected=$preview();requestCheck(count($expected)===3,'Pending eligibility: purchases including old years; exclude archives/import-only history');
requestCheck((int)$pdo->query('SELECT COUNT(*) FROM horse_logbook_request_items')->fetchColumn()===0,'Preview marked records');
$key=str_repeat('a',48);
requestReject(fn()=>createLogbookRequest($pdo,array_replace($actor,['role'=>'user']),[99001],$key,$expected),'Unauthorised creation');
requestReject(fn()=>createLogbookRequest($pdo,$actor,[],$key,$expected),'Empty selection accepted');
requestReject(fn()=>createLogbookRequest($pdo,$actor,[99003],$key,$expected),'Archived/tampered selection accepted');
requestReject(fn()=>createLogbookRequest($pdo,$actor,[99004],$key,$expected),'Undated imported entitlement accepted');
$pdo->failItem=true;requestReject(fn()=>createLogbookRequest($pdo,$actor,[99001,99002],$key,$expected),'Injected failure did not fail');$pdo->failItem=false;
requestCheck((int)$pdo->query('SELECT COUNT(*) FROM horse_logbook_requests')->fetchColumn()===0 && (int)$pdo->query('SELECT COUNT(*) FROM horse_logbook_request_items')->fetchColumn()===0,'Failed save left partial batch/claims');
$id=createLogbookRequest($pdo,$actor,[99001,99002],$key,$expected);
requestCheck(count(pendingLogbookRequests($pdo))===1,'Selected rows not removed from pending');
requestCheck(createLogbookRequest($pdo,$actor,[99001,99002],$key,$expected)===$id,'Repeated submission created another request');
requestReject(fn()=>createLogbookRequest($pdo,$actor,[99001,99005],str_repeat('b',48),$expected),'Overlapping stale preview accepted');
requestCheck((int)$pdo->query('SELECT COUNT(*) FROM horse_logbook_requests')->fetchColumn()===1,'Stale preview left batch');
$batch=fetchLogbookRequest($pdo,$id);requestCheck(count($batch['items'])===2 && $batch['items'][0]['horse_name']==='New Horse','Saved request missing details');
requestCheck($batch['items'][0]['qualification']==='Silver' && $batch['items'][0]['year_of_birth']==='2015' && $batch['items'][0]['passport_number']==='PASS-123','Horse details/birth year missing');
$pdo->exec("UPDATE horses SET name='Renamed Horse' WHERE id=99001");$pdo->exec("UPDATE users SET email='changed@example.invalid' WHERE id=99001");
$batch2=fetchLogbookRequest($pdo,$id);requestCheck($batch2['items']===$batch['items'],'Saved report changed with account/horse edits');
$last=$preview();$pdo->exec('UPDATE horse_logbook_purchases SET valid_year=2024 WHERE id=99005');
requestReject(fn()=>createLogbookRequest($pdo,$actor,[99005],str_repeat('c',48),$last),'Changed preview accepted');
requestCheck(count(pendingLogbookRequests($pdo))===1,'Stale failure marked remaining row');
$second=createLogbookRequest($pdo,$actor,[99005],str_repeat('d',48),$preview());
requestCheck($second!==$id && !pendingLogbookRequests($pdo),'Next request or empty queue wrong');
requestCheck((int)$pdo->query('SELECT COUNT(*) FROM horse_logbook_purchases')->fetchColumn()===5,'Request changed purchase history');
// Render the actual preview/saved page without external bootstrap/auth or real requests.
function ensureHorsesTables($pdo):void{}
function ensureHorseLogbookTables($pdo):void{}
function admin_layout_start($title,$key):void {echo '<!doctype html><html><head><meta name="viewport" content="width=device-width, initial-scale=1"></head><body><div class="admin-shell"><aside>Fixture navigation</aside><main class="admin-content">';}
function admin_layout_end():void {echo '</main></div></body></html>';}
$source=file_get_contents(dirname(__DIR__,2).'/admin/logbook_requests.php');
$source=str_replace("require __DIR__.'/_bootstrap.php';",'', $source);
$source=str_replace('__DIR__',var_export(dirname(__DIR__,2).'/admin',true),$source);
$source=preg_replace('/^<\?php\s*declare\(strict_types=1\);/','',$source);
// Intercept only the actual redirects/exits so POST actions can run in-process.
$source=str_replace("header('Location: logbook_requests.php?preview='.$"."key);exit;",'$GLOBALS["requestTestRedirect"]="preview=".$key;return;',$source);
$source=str_replace("header('Location: logbook_requests.php?request_id='.$"."id);exit;",'$GLOBALS["requestTestRedirect"]="request_id=".$id;return;',$source);
$_SESSION=[];$_POST=[];$_SERVER['REQUEST_METHOD']='GET';$currentUser=$actor;
$render=static function(array $get,array $post=[])use($source,$pdo,$currentUser):string{$_GET=$get;$_POST=$post;$_SERVER['REQUEST_METHOD']=$post?'POST':'GET';$alerts=[];ob_start();try{eval($source);return ob_get_contents();}finally{ob_end_clean();}};
$saved=$render(['request_id'=>$id]);requestCheck(str_contains($saved,'New Horse')&&!str_contains($saved,'name="purchase_ids[]"'),'Saved view not immutable/read-only');
requestCheck(substr_count($saved,'class="request-user-name text-muted"')===1 && str_contains($saved,'Horse Owner') && str_contains($saved,'User: Jane Owner'),'Owner/user names missing or duplicated');
$empty=$render([]);requestCheck(str_contains($empty,'No unrequested logbooks.')&&!str_contains($empty,'>Display Report</button>'),'Empty view permits report generation');
$pdo->exec("INSERT INTO horse_logbook_purchases(id,horse_id,logbook_type_id,valid_year,amount,status,purchase_kind,purchased_at) VALUES(99006,99001,1,2028,10,'pending','renewal',NOW())");
$pending=$render([]);requestCheck(str_contains($pending,'name="purchase_ids[]"')&&str_contains($pending,'Display Report'),'Pending list missing selection');
$before=(int)$pdo->query('SELECT COUNT(*) FROM horse_logbook_request_items')->fetchColumn();
$render([],['action'=>'prepare_report','purchase_ids'=>[99006],'csrf'=>csrf_token()]);
requestCheck(str_starts_with($GLOBALS['requestTestRedirect']??'','preview='),'Report POST did not redirect to clean report');
$previewKey=substr($GLOBALS['requestTestRedirect'],8);
$report=$render(['preview'=>$previewKey]);
requestCheck(!str_contains($report,'name="purchase_ids[]"')&&str_contains($report,'Confirm Requested'),'Clean report missing confirmation');
requestCheck(str_contains($report,'Silver')&&str_contains($report,'PASS-123')&&str_contains($report,'152 cm'),'Required report details absent');
$render(['request_id'=>$id]);$render([]);
requestCheck((int)$pdo->query('SELECT COUNT(*) FROM horse_logbook_request_items')->fetchColumn()===$before,'Displaying/reprinting marked records');
$render([],['action'=>'confirm_requested','preview_key'=>$previewKey,'csrf'=>'wrong']);
requestCheck((int)$pdo->query('SELECT COUNT(*) FROM horse_logbook_request_items')->fetchColumn()===$before,'Invalid CSRF confirmed request');
$render([],['action'=>'confirm_requested','preview_key'=>$previewKey,'csrf'=>csrf_token()]);
requestCheck(str_starts_with($GLOBALS['requestTestRedirect']??'','request_id=') && (int)$pdo->query('SELECT COUNT(*) FROM horse_logbook_request_items')->fetchColumn()===$before+1,'Explicit confirmation did not mark exact report');
$render([],['action'=>'confirm_requested','preview_key'=>$previewKey,'csrf'=>csrf_token()]);
requestCheck((int)$pdo->query('SELECT COUNT(*) FROM horse_logbook_request_items')->fetchColumn()===$before+1,'Confirmation replay duplicated records');
$_SESSION['logbook_request_previews'][$previewKey]['expires']=time()-1;
$render(['preview'=>$previewKey]);requestCheck(!isset($_SESSION['logbook_request_previews'][$previewKey]),'Expired preview retained');
if (!empty($argv[1]) && str_starts_with($argv[1],'/tmp/')) {
    if(!is_dir($argv[1]))mkdir($argv[1],0700,true);
    file_put_contents($argv[1].'/pending.html',$pending);file_put_contents($argv[1].'/saved.html',$saved);file_put_contents($argv[1].'/empty.html',$empty);file_put_contents($argv[1].'/report.html',$report);
}
echo "PASS: role guards, pending eligibility, read-only previews, atomic mark/rollback, duplicate/replayed/overlapping requests, stale edits, immutable reprints, remaining queue and actual page states. Temporary tables; no email or real purchases.\n";
