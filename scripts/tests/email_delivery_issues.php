<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__,2).'/helpers.php';
require dirname(__DIR__,2).'/email_delivery_issues.php';
require dirname(__DIR__,2).'/email_campaigns.php';
require dirname(__DIR__,2).'/admin_menu.php';
function issueCheck(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
class IssueTestPDO extends PDO {
    public bool $failAudit=false;
    public function exec(string $statement):int|false {
        if(str_contains($statement,'CREATE TABLE IF NOT EXISTS admin_audit_log')) {
            if($this->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')return 0;
            $statement=str_replace('CREATE TABLE IF NOT EXISTS','CREATE TEMPORARY TABLE IF NOT EXISTS',$statement);
        }
        return parent::exec($statement);
    }
    public function prepare(string $query,array $options=[]):PDOStatement|false {
        if($this->failAudit&&str_starts_with($query,'INSERT INTO admin_audit_log'))throw new PDOException('Synthetic audit write failure');
        return parent::prepare($query,$options);
    }
}
$mysql=in_array('--mysql',$argv,true);
if($mysql){require dirname(__DIR__,2).'/app_config.php';$db=loadAppConfig()['db'];$pdo=new IssueTestPDO('mysql:host='.$db['host'].';port='.($db['port']??3306).';dbname='.$db['name'].';charset=utf8mb4',$db['user'],$db['pass']);}
else $pdo=new IssueTestPDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
$temp=$mysql?'TEMPORARY ':'';
$pdo->exec("CREATE {$temp}TABLE users(id INT PRIMARY KEY,email VARCHAR(255),first_name VARCHAR(100),last_name VARCHAR(100),is_archived INT DEFAULT 0,general_email_opt_in INT DEFAULT 1,ride_notice_opt_in INT DEFAULT 1,renewal_reminder_opt_in INT DEFAULT 1,updated_at DATETIME NULL)");
$pdo->exec("CREATE {$temp}TABLE people(id INT PRIMARY KEY,email VARCHAR(255),first_name VARCHAR(100),last_name VARCHAR(100),is_archived INT DEFAULT 0,general_email_opt_in INT DEFAULT 1,ride_notice_opt_in INT DEFAULT 1,renewal_reminder_opt_in INT DEFAULT 1,updated_at DATETIME NULL)");
$pdo->exec("CREATE {$temp}TABLE email_log(id INT PRIMARY KEY,status VARCHAR(30),to_email VARCHAR(255),cc VARCHAR(255),bcc VARCHAR(255),subject VARCHAR(255),error_message TEXT,meta_json TEXT,created_at DATETIME)");
$pdo->exec("CREATE {$temp}TABLE email_delivery_events(id INT PRIMARY KEY,email_log_id INT,provider_message_id VARCHAR(190),recipient VARCHAR(255),event_type VARCHAR(30),detail TEXT,occurred_at DATETIME)");
$pdo->exec("CREATE {$temp}TABLE admin_audit_log(id INTEGER PRIMARY KEY ".($mysql?'AUTO_INCREMENT':'AUTOINCREMENT').",actor_user_id INT,action_key VARCHAR(100),target_type VARCHAR(64),target_id VARCHAR(100),detail_json TEXT,ip_address VARCHAR(64),created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
if($mysql)foreach(['users','people','email_log','email_delivery_events','admin_audit_log']as$table)issueCheck(str_contains(strtoupper($pdo->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1]),'CREATE TEMPORARY TABLE'),'Unsafe non-temporary fixture');
$pdo->exec("INSERT INTO users(id,email,first_name,last_name) VALUES(1,' BAD@example.test ','Alex','Account'),(2,'good@example.test','Other','Account')");
$pdo->exec("INSERT INTO people(id,email,first_name,last_name,is_archived) VALUES(11,'bad@EXAMPLE.test','Alex','Account',0),(12,'bad@example.test','Archived','Person',1),(13,'other@example.test','Other','Person',0)");
$pdo->exec("UPDATE people SET ride_notice_opt_in=0 WHERE id=12");
$insert=$pdo->prepare('INSERT INTO email_log(id,status,to_email,cc,bcc,subject,error_message,meta_json,created_at) VALUES(?,?,?,?,?,?,?,?,?)');
$insert->execute([1,'sent','BAD@example.test','copy@example.test','blind@example.test','Migration invitation','','{}','2026-12-01 09:00:00']);
$insert->execute([2,'failed','bad@example.test','','','Ride notice','SMTP 550 5.1.1 no such mailbox','{}','2026-12-02 09:00:00']);
$insert->execute([3,'sent','good@example.test','','','No feedback','','{}','2026-12-03 09:00:00']);
$insert->execute([4,'failed','multi@example.test','cc@example.test','','Transport problem','SMTP 550 5.1.1 no such mailbox','{}','2026-12-04 09:00:00']);
$insert->execute([5,'failed','redirect@example.test','','','Redirected invitation','Connection failed',json_encode(['original_to'=>'bad-original@example.test']),'2026-12-04 09:00:00']);
$insert->execute([6,'bounced','mailbox@example.test','','','Mailbox notification','4.2.2 Mailbox full',json_encode(['bounce'=>['processed_at'=>'2026-12-08 10:00:00']]),'2026-12-01 09:00:00']);
foreach([[7,'full@example.test','Full mailbox'],[8,'policy@example.test','Policy rejection'],[9,'unknown@example.test','Unknown bounce'],[10,'transient@example.test','Transient bounce']] as [$id,$email,$subject]) {
 $insert->execute([$id,'sent',$email,'','',''.$subject,'','{}','2026-12-01 09:00:00']);
}
$ev=$pdo->prepare('INSERT INTO email_delivery_events VALUES(?,?,?,?,?,?,?)');
$ev->execute([1,1,'provider1','bad@example.test','invalid','status: 5.1.1','2026-12-01 10:00:00']);
$ev->execute([2,7,'full','full@example.test','bounced','bounceType: Transient · bounceSubType: MailboxFull','2026-12-05 10:00:00']);
$ev->execute([3,8,'permanent','policy@example.test','bounced','bounceType: Permanent · status: 5.7.1','2026-12-06 10:00:00']);
$ev->execute([4,9,'unknown','unknown@example.test','bounced','No useful diagnostic','2026-12-07 10:00:00']);
$ev->execute([5,2,'provider2','bad@example.test','invalid','status: 5.1.1','2026-12-02 09:00:00']);
$ev->execute([6,3,'provider3','good@example.test','delivered','','2026-12-03 10:00:00']);
$ev->execute([7,1,'provider1','copy@example.test','invalid','status: 5.1.1','2026-12-01 10:00:00']);
$ev->execute([8,1,'provider1','blind@example.test','invalid','status: 5.1.1','2026-12-01 10:00:00']);
$ev->execute([9,null,'unmatched','unmatched@example.test','invalid','status: 5.1.1','2026-12-01 10:00:00']);
$ev->execute([10,99999,'missing-log','missing-log@example.test','invalid','status: 5.1.1','2026-12-01 10:00:00']);
$ev->execute([11,10,'transient','transient@example.test','bounced','bounceType: Transient · bounceSubType: General','2026-12-05 11:00:00']);
$actor=['id'=>99,'role'=>'admin','email'=>'operator@example.test','first_name'=>'Fixture','last_name'=>'Operator'];
$all=emailIssuesList($pdo,[]);$by=array_column($all['rows'],null,'email');
issueCheck(!isset($by['good@example.test']),'Inferred failure from missing feedback or delivery');
issueCheck(!isset($by['bad-original@example.test'])&&isset($by['redirect@example.test']),'Redirect attributed to original recipient');
issueCheck($by['bad@example.test']['count']===2,'Repeated feedback/submission counted twice for same mailing');
issueCheck(count($by['bad@example.test']['records'])===3,'Exact normalized matching account/People missing');
foreach(['multi@example.test','cc@example.test','copy@example.test','blind@example.test','unmatched@example.test','missing-log@example.test'] as $excluded)issueCheck(!isset($by[$excluded]),'Non-To or ambiguous evidence included: '.$excluded);
issueCheck(count($by['bad@example.test']['names'])===2,'Duplicate Account/Person name displayed');
issueCheck($by['bad@example.test']['names'][0]['name']==='Alex Account','Account/Person display name incorrect');
issueCheck(emailIssuesList($pdo,['reason'=>'mailbox_full'])['total']===2,'Mailbox full reason filter');
issueCheck(emailIssuesList($pdo,['reason'=>'temporary'])['total']===1,'Transient reason filter');
issueCheck(emailIssuesList($pdo,['reason'=>'permanent'])['total']===1,'Permanent reason filter');
issueCheck(emailIssuesList($pdo,['reason'=>'connection'])['total']===1,'Connection reason filter');
issueCheck(emailIssuesList($pdo,['q'=>'*Alex*Account*'])['total']===1,'Wildcard name search');
issueCheck(emailIssuesList($pdo,['q'=>'*mailbox*full*'])['total']===2,'Wildcard diagnostic search');
issueCheck(!emailIssuesSearchMatches('mailbox full','*full*mailbox*'),'Wildcard ignored word order');
issueCheck(emailIssuesReasonCode('failed','Failed to establish connection')==='connection','Connection diagnostic keyword');
issueCheck(emailIssuesReasonCode('bounced','status: 5.2.2')==='mailbox_full','Mailbox status keyword');
issueCheck(emailIssuesList($pdo,['type'=>'nonexistent'])['total']===1,'Nonexistent filter');
issueCheck(emailIssuesList($pdo,['type'=>'permanent'])['total']===1,'Permanent filter');
issueCheck(emailIssuesList($pdo,['type'=>'temporary'])['total']===3,'Temporary filter or mailbox bounce missing');
issueCheck(emailIssuesList($pdo,['q'=>'Alex Account'])['total']===1,'Linked name search');
issueCheck(emailIssuesList($pdo,['mailing'=>'Migration invitation'])['rows'][0]['count']===1,'Mailing filter/count');
issueCheck(emailIssuesList($pdo,['date_from'=>'2026-12-02','date_to'=>'2026-12-02'])['rows'][0]['count']===1,'Date range boundaries');
issueCheck(emailIssuesList($pdo,['q'=>'bad@example.test'])['total']===1,'Address search');
issueCheck(emailIssuesList($pdo,['q'=>'nothing'])['total']===0,'Empty result');
$page=emailIssuesList($pdo,[],2,2);issueCheck(count($page['rows'])===2&&$page['page']===2,'Pagination');
$last=emailIssuesList($pdo,[],999,2);issueCheck($last['page']===$last['pages'],'Page clamping');
function issueReview(PDO $pdo,array $actor,array &$session,array $rows,array $addresses):array {
 $token=emailIssuesPageToken($session,$rows,$actor['id']);
 return emailIssuesPost($pdo,$actor,['action'=>'review','page_token'=>$token,'addresses'=>$addresses],$session,true)['review'];
}
function issueReject(callable $call,string $why):void {try{$call();}catch(RuntimeException $e){return;}throw new RuntimeException($why);}
issueCheck(emailIssuesClassify('bounced','SMTP 550 rejected')==='unclear','Bare SMTP 550 inferred missing mailbox');
issueCheck(emailIssuesClassify('failed','Recipient email is not valid.')==='permanent','Invalid syntax classification');
$expiredSession=[];$expiredToken=emailIssuesPageToken($expiredSession,$all['rows'],$actor['id']);
$expiredSession['email_issue_pages'][$expiredToken]['expires']=time()-1;
issueReject(fn()=>emailIssuesPost($pdo,$actor,['action'=>'review','page_token'=>$expiredToken,'addresses'=>['bad@example.test']],$expiredSession,true),'Expired page accepted');
$session=[];$token=emailIssuesPageToken($session,$all['rows'],$actor['id']);
$post=['action'=>'review','page_token'=>$token,'addresses'=>['bad@example.test']];
issueReject(fn()=>emailIssuesPost($pdo,$actor,$post,$session,false),'Missing CSRF allowed');
foreach(['organiser','user',''] as $role)issueReject(fn()=>emailIssuesPost($pdo,['id'=>99,'role'=>$role],$post,$session,true),'Role allowed: '.$role);
$impersonation=['act_as_original_user'=>['id'=>98]];
issueReject(fn()=>emailIssuesPost($pdo,$actor,$post,$impersonation,true),'Impersonation allowed');
issueReject(fn()=>emailIssuesPost($pdo,$actor,array_replace($post,['addresses'=>['good@example.test']]),$session,true),'Off-page selection allowed');
issueReject(fn()=>emailIssuesPost($pdo,$actor,array_replace($post,['addresses'=>[]]),$session,true),'Empty selection allowed');
foreach(['developer','superadmin','admin','manager'] as $role)issueCheck(emailIssuesAllowed(['role'=>$role]),'Expected role denied');
$review=issueReview($pdo,$actor,$session,$all['rows'],['bad@example.test']);
issueCheck((int)$pdo->query('SELECT ride_notice_opt_in FROM users WHERE id=1')->fetchColumn()===1,'Review mutated consent');
$confirm=['action'=>'confirm','review_token'=>$review['token'],'reason'=>'Explicit 5.1.1 reviewed during migration'];
$expired=$session;$expired['email_issue_review']['expires']=time()-1;
issueReject(fn()=>emailIssuesPost($pdo,$actor,$confirm,$expired,true),'Expired confirmation accepted');
issueReject(fn()=>emailIssuesPost($pdo,array_replace($actor,['id'=>98]),$confirm,$session,true),'Another operator used confirmation');

issueReject(fn()=>emailIssuesPost($pdo,$actor,array_replace($confirm,['review_token'=>'tampered']),$session,true),'Forged confirmation allowed');
issueReject(fn()=>emailIssuesPost($pdo,$actor,array_replace($confirm,['reason'=>'']),$session,true),'Blank reason allowed');
$pdo->exec("UPDATE people SET email='changed@example.test' WHERE id=11");
issueReject(fn()=>emailIssuesPost($pdo,$actor,$confirm,$session,true),'Stale match allowed');
$pdo->exec("UPDATE people SET email='bad@EXAMPLE.test' WHERE id=11");
$pdo->failAudit=true;
issueReject(fn()=>emailIssuesPost($pdo,$actor,$confirm,$session,true),'Audit failure allowed');
issueCheck((int)$pdo->query('SELECT ride_notice_opt_in FROM users WHERE id=1')->fetchColumn()===1,'Audit failure left changes');
issueCheck((int)$pdo->query('SELECT COUNT(*) FROM admin_audit_log')->fetchColumn()===0,'Failed action left audit');
$pdo->failAudit=false;
$result=emailIssuesPost($pdo,$actor,$confirm,$session,true);issueCheck($result['changed']===3,'Wrong updated record count');
issueCheck((int)$pdo->query('SELECT general_email_opt_in+ride_notice_opt_in+renewal_reminder_opt_in FROM users WHERE id=1')->fetchColumn()===0,'Account flags not all off');
issueCheck((int)$pdo->query('SELECT SUM(general_email_opt_in+ride_notice_opt_in+renewal_reminder_opt_in) FROM people WHERE id IN (11,12)')->fetchColumn()===0,'Person flags not all off');
issueCheck((int)$pdo->query('SELECT ride_notice_opt_in FROM users WHERE id=2')->fetchColumn()===1,'Unselected account changed');
issueCheck((int)$pdo->query('SELECT ride_notice_opt_in FROM people WHERE id=13')->fetchColumn()===1,'Unrelated Person changed');
issueCheck((int)$pdo->query('SELECT is_archived FROM people WHERE id=12')->fetchColumn()===1,'Archive state changed');
$audit=$pdo->query('SELECT * FROM admin_audit_log')->fetchAll();issueCheck(count($audit)===3,'Missing per-record audits');
foreach($audit as $entry){$d=json_decode($entry['detail_json'],true);issueCheck((int)$entry['actor_user_id']===99&&$entry['created_at']&&$d['reason']===$confirm['reason']&&$d['actor_email']===$actor['email']&&$d['before']&&$d['after']&&$d['affected_record']['id'],'Incomplete audit');}
issueReject(fn()=>emailIssuesPost($pdo,$actor,$confirm,$session,true),'Confirmation replay allowed');
$review=issueReview($pdo,$actor,$session,$all['rows'],['bad@example.test']);
$r=emailIssuesPost($pdo,$actor,['action'=>'confirm','review_token'=>$review['token'],'reason'=>'Already off reviewed'],$session,true);
issueCheck($r['changed']===0&&count($pdo->query('SELECT * FROM admin_audit_log')->fetchAll())===3,'No-op creates misleading audit');
issueCheck(emailCampaignRecipientStillConsented($pdo,['category'=>'operational'],['user_id'=>1]),'Operational mail blocked by flags');
foreach(['general','ride_notice','renewal_reminder']as $category)issueCheck(!emailCampaignRecipientStillConsented($pdo,['category'=>$category],['user_id'=>1]),'Campaign consent remains enabled');
issueCheck(emailIssuesList($pdo,['type'=>'temporary'])['total']===3,'Temporary issues disappeared after manual action');
$defaults=array_column(defaultAdminMenuItems(),null,'menu_key');issueCheck(isset($defaults['email_delivery_issues']),'Missing menu');
issueCheck(adminMenuRoleAllowed($defaults['email_delivery_issues'],'admin')&&!adminMenuRoleAllowed($defaults['email_delivery_issues'],'organiser'),'Menu roles');
// Render actual view for browser checks, without live bootstrap or database writes.
$filters=['q'=>'','type'=>'','reason'=>'','date_from'=>'','date_to'=>'','mailing'=>''];$list=$all;$pageToken='fixture-page';$feedbackConfigured=true;$listUrl='email_delivery_issues.php';$review=null;$reasonError=null;$reason='Fixture reviewed';$_SESSION=[];
ob_start();require dirname(__DIR__,2).'/views/admin_email_delivery_issues.php';$html=ob_get_clean();
issueCheck(substr_count($html,'>Alex Account</a>')===1,'Name repeated in rendered list');
issueCheck(!str_contains($html,'failed mailing attempt(s)')&&!str_contains($html,'Linked records'),'Old verbose list wording retained');
issueCheck(str_contains($html,'<th>Name</th><th>Email address</th>')&&str_contains($html,'<th>Related mailings</th>'),'Simplified columns missing');
$fixtureDir='/tmp/ildra-email-issues';if(!is_dir($fixtureDir))mkdir($fixtureDir,0700,true);file_put_contents($fixtureDir.'/list.html',$html);
$review=['token'=>'fixture-review','addresses'=>['bad@example.test'],'records'=>emailIssuesRecords($pdo,['bad@example.test'])];
ob_start();require dirname(__DIR__,2).'/views/admin_email_delivery_issues.php';file_put_contents($fixtureDir.'/confirm.html',ob_get_clean());
echo 'PASS: Email Delivery Issues classification, logs/feedback, grouping, search/filters/paging, exact selection, confirmation/replay, role/CSRF, account/People flags, stale matches, atomic audits/rollback, menu and operational-mail consent. '.($mysql?'Temporary MariaDB tables':'In-memory SQLite').' only; no emails sent.'.PHP_EOL;
