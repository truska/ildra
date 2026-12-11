<?php
declare(strict_types=1);
namespace {
    if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
    require_once dirname(__DIR__,2).'/auth.php';
    require_once dirname(__DIR__,2).'/email.php';
}
namespace CronEnvironmentFixture {
    use PDO;
    use PDOStatement;
    use RuntimeException;
    use Throwable;
    use PDOException;
    final class State {
        public static string $root='/var/www/clients/client1/web4/web';
        public static array $config=[];
        public static FixturePDO $pdo;
    }
    function check(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
    function reject(callable $fn,string $why):void{try{$fn();}catch(RuntimeException $e){return;}throw new RuntimeException($why);}
    function realpath(string $path):string{return State::$root;}
    function migrationRolloutConfig():array{return State::$config;}
    function importWorkspaceConfig():array{return [];}
    function importWorkspaceEnvironmentAllowed(...$args):bool{return false;}
    function loadAppConfig():array{return [];}
    function createPdo(array $config,array &$alerts):PDO{return State::$pdo;}
    function getEmailSettings(...$args):array{throw new RuntimeException('Validation attempted schema-preparing email settings loader');}
    final class FixturePDO extends PDO {
        public string $database='fixture_db';
        public string|false $role='superadmin';
        public array $settings=[['setting_key'=>'email_test_redirect_enabled','setting_value'=>'0']];
        public array $campaign=['revision'=>1,'subject'=>'Fixture','body_html'=>'<p>Fixture invitation</p>'];
        public array $run=[];
        public array $queries=[];
        public bool $transaction=false;
        public bool $readOnly=false;
        public function __construct(){}
        public function query(string $sql,?int $fetchMode=null,mixed ...$args):PDOStatement|false{return $this->prepare($sql);}
        public function prepare(string $sql,array $options=[]):PDOStatement|false {
            if(!str_starts_with(ltrim($sql),'SELECT '))throw new RuntimeException('Validation attempted non-SELECT SQL');
            $this->queries[]=$sql;return new FixtureStatement($this,$sql);
        }
        public function exec(string $sql):int|false{check($sql==='SET TRANSACTION READ ONLY','Command attempted SQL write');$this->readOnly=true;return 0;}
        public function beginTransaction():bool{check($this->readOnly,'Command transaction is not read-only');return $this->transaction=true;}
        public function inTransaction():bool{return $this->transaction;}
        public function rollBack():bool{$this->transaction=false;return true;}
    }
    final class FixtureStatement extends PDOStatement {
        public function __construct(private FixturePDO $pdo,private string $sql){}
        public function execute(?array $params=null):bool{return true;}
        public function fetchColumn(int $column=0):mixed{return str_contains($this->sql,'DATABASE()')?$this->pdo->database:$this->pdo->role;}
        public function fetch(int $mode=PDO::FETCH_DEFAULT,int $orientation=PDO::FETCH_ORI_NEXT,int $offset=0):mixed {
            return str_contains($this->sql,'migration_mail_runs')?$this->pdo->run:$this->pdo->campaign;
        }
        public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args):array{return $this->pdo->settings;}
    }
    function loadFunctions(string $file,array $names):void {
        $source=file_get_contents(dirname(__DIR__,2).'/'.$file);
        foreach($names as $name){
            $start=strpos($source,'function '.$name.'(');check($start!==false,'Missing function '.$name);
            $end=strpos($source,"\nfunction ",$start+1);if($end===false)$end=strlen($source);
            eval('namespace CronEnvironmentFixture; use \\PDO; use \\RuntimeException; use \\PDOException; '.substr($source,$start,$end-$start));
        }
    }
    loadFunctions('migration_rollout.php',['migrationInstallationRootAllowed','migrationProductionEnvironmentAllowed','migrationEnvironment','migrationAuthorizeAdmin','migrationRequireProductionOperator','migrationDeliverySettings','migrationDeliveryRedirect']);
    loadFunctions('account_migration.php',['migrationCampaign','migrationCampaignErrors','migrationRequiredRedirect']);
    loadFunctions('migration_mail_queue.php',['migrationMailValidateRun']);
    $base=['enabled'=>true,'web_root'=>State::$root,'database'=>'fixture_db','host'=>'enduranceridingireland.com','public_origin'=>'https://enduranceridingireland.com','delivery_mode'=>'direct'];
    $mapped=$base+['cli_root_mappings'=>['/web'=>State::$root]];
    check(migrationProductionEnvironmentAllowed($base,State::$root,'fixture_db',$base['host']),'Host root rejected');
    check(migrationProductionEnvironmentAllowed($mapped,'/web','fixture_db',$base['host'],true),'Explicit CLI mapping rejected');
    check(!migrationProductionEnvironmentAllowed($mapped,'/web','fixture_db',$base['host']),'Web/default context accepted CLI alias');
    check(!migrationProductionEnvironmentAllowed($base,'/web','fixture_db',$base['host'],true),'Universal /web exemption');
    foreach([
        ['cli_root_mappings'=>['/web'=>'/another/installation/web']],
        ['cli_root_mappings'=>['/other/web'=>$base['web_root']]],
        ['cli_root_mappings'=>['/web'=>true]],
        ['cli_root_mappings'=>'/web'],
        ['web_root'=>'/another/installation/web'],
        ['web_root'=>'/var/www/../web'],
        ['web_root'=>''],['web_root'=>'/'],['enabled'=>false],
        ['database'=>'wrong_db'],['host'=>'evil.test'],['public_origin'=>'http://enduranceridingireland.com'],['delivery_mode'=>'unknown'],
    ] as $change)check(!migrationProductionEnvironmentAllowed(array_replace($mapped,$change),'/web','fixture_db',$base['host'],true),'Mismatched mapping/config accepted: '.json_encode($change));
    foreach(['/web2','/web/','/web/../web','/another/web'] as $root)check(!migrationProductionEnvironmentAllowed($mapped,$root,'fixture_db',$base['host'],true),'Non-exact jail path accepted');
    $pdo=State::$pdo=new FixturePDO();State::$config=$mapped;$_SESSION=[];
    $run=['id'=>77,'actor_user_id'=>82,'actor_role'=>'superadmin','environment_host'=>$base['host'],'environment_origin'=>$base['public_origin'],'campaign_revision'=>1,'redirect_to'=>'','status'=>'needs_review'];$pdo->run=$run;
    foreach([$base['web_root'],'/web'] as $root){State::$root=$root;check(migrationMailValidateRun($pdo,$run)===['id'=>82,'role'=>'superadmin'],'Full validator rejected host/jail context');}
    State::$config=$base;reject(fn()=>migrationMailValidateRun($pdo,$run),'Full validator accepted unmapped jail');State::$config=$mapped;
    $pdo->database='wrong_db';reject(fn()=>migrationMailValidateRun($pdo,$run),'Wrong database accepted');$pdo->database='fixture_db';
    $pdo->role='user';reject(fn()=>migrationMailValidateRun($pdo,$run),'Revoked operator accepted');$pdo->role='superadmin';
    $_SESSION['act_as_original_user']=['id'=>1];reject(fn()=>migrationMailValidateRun($pdo,$run),'Impersonation accepted');$_SESSION=[];
    reject(fn()=>migrationMailValidateRun($pdo,array_replace($run,['environment_origin'=>'https://evil.test'])),'Changed queue origin accepted');
    $pdo->campaign['revision']=2;reject(fn()=>migrationMailValidateRun($pdo,$run),'Changed campaign accepted');$pdo->campaign['revision']=1;
    $pdo->settings=[['setting_key'=>'email_test_redirect_enabled','setting_value'=>'1'],['setting_key'=>'email_test_redirect_to','setting_value'=>'redirect@example.invalid']];
    reject(fn()=>migrationMailValidateRun($pdo,$run),'Direct delivery silently redirected');
    State::$config=array_replace($mapped,['delivery_mode'=>'redirect']);
    $redirectRun=array_replace($run,['redirect_to'=>'redirect@example.invalid']);migrationMailValidateRun($pdo,$redirectRun);
    reject(fn()=>migrationMailValidateRun($pdo,$run),'Changed redirect target accepted');
    $pdo->settings=[['setting_key'=>'email_test_redirect_enabled','setting_value'=>'01']];reject(fn()=>migrationMailValidateRun($pdo,$redirectRun),'Non-normalised redirect enabled');
    // Exercise the real validation-only entry point with read-only fixture dependencies.
    State::$config=$mapped;$pdo->settings=[];$pdo->run=$run;
    $command=file_get_contents(dirname(__DIR__,2).'/scripts/validate_migration_mail_run.php');
    $command=preg_replace('/^<\?php\s*declare\(strict_types=1\);/','',$command);
    $command=preg_replace('/^require_once .*;$/m','',$command);
    $command=str_replace('exit($exitCode);','return $exitCode;',$command);
    $argv=['validate_migration_mail_run.php','--run-id=77'];
    ob_start();try{$code=eval('namespace CronEnvironmentFixture; use \\PDO; use \\Throwable; use \\PDOException; use \\RuntimeException; '.$command);$output=ob_get_contents();}finally{ob_end_clean();}
    check($code===0&&str_contains($output,'PASS: environment')&&str_contains($output,'No queue processed'),'Validation-only entry point failed');
    check(!$pdo->inTransaction()&&$pdo->readOnly,'Read-only transaction not rolled back');
    check($pdo->run===$run,'Command changed run state');
    echo "PASS: exact host path and explicit CLI jail mapping, no universal /web or web/import alias, rejected root/database/host/origin/mode mappings, full run/operator/revision/redirect checks, read-only settings and validation-only command with SELECT-only fixtures. No database access, queue processing or emails.\n";
}
