<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__,2).'/app_config.php';
require dirname(__DIR__,2).'/logbook_requests.php';
const REQUEST_FIXTURES=['users','horses','horse_logbook_purchases','horse_logbook_requests','horse_logbook_request_items','horse_qualifications'];
class RequestConcurrentPDO extends PDO {
    public function __construct(array $db,private string $prefix){
        if(!preg_match('/^lrtest_[a-f0-9]{12}_$/D',$prefix))throw new RuntimeException('Invalid fixture prefix');
        parent::__construct('mysql:host='.$db['host'].';port='.($db['port']??3306).';dbname='.$db['name'].';charset=utf8mb4',$db['user'],$db['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    }
    private function sql(string $sql):string{return preg_replace_callback('/\b('.implode('|',REQUEST_FIXTURES).')\b/',fn($m)=>$this->prefix.$m[1],$sql);}
    public function exec(string $sql):int|false{return parent::exec($this->sql($sql));}
    public function query(string $sql,?int $mode=null,mixed ...$args):PDOStatement|false{return $mode===null?parent::query($this->sql($sql)):parent::query($this->sql($sql),$mode,...$args);}
    public function prepare(string $sql,array $options=[]):PDOStatement|false{return parent::prepare($this->sql($sql),$options);}
}
$db=loadAppConfig()['db'];$actor=['id'=>99001,'role'=>'admin','first_name'=>'Fixture','last_name'=>'Admin'];
if(($argv[1]??'')==='--worker'){
    [$prefix,$dir,$worker,$sameKey]=array_slice($argv,2);
    if(!str_starts_with($dir,'/tmp/ildra-logbook-concurrent-')||!is_dir($dir))throw new RuntimeException('Invalid fixture directory');
    $pdo=new RequestConcurrentPDO($db,$prefix);$expected=[];
    foreach(pendingLogbookRequests($pdo)as$row)$expected[(int)$row['purchase_id']]=logbookRequestFingerprint($row);
    file_put_contents($dir.'/ready-'.$worker,'ready');
    $until=microtime(true)+15;while(!is_file($dir.'/go')){if(microtime(true)>$until)throw new RuntimeException('Barrier timeout');usleep(10000);}
    try{$id=createLogbookRequest($pdo,$actor,[99001,99002],str_repeat($sameKey==='yes'?'a':($worker==='0'?'b':'c'),48),$expected);echo json_encode(['id'=>$id]);}
    catch(RuntimeException $e){echo json_encode(['rejected'=>true]);}exit;
}
$prefix='lrtest_'.bin2hex(random_bytes(6)).'_';$dir='/tmp/ildra-logbook-concurrent-'.bin2hex(random_bytes(6));mkdir($dir,0700);
$pdo=new RequestConcurrentPDO($db,$prefix);$workers=[];
try{
    // Entirely synthetic schemas and rows: no production tables are read or changed.
    $pdo->exec('CREATE TABLE users(id INT PRIMARY KEY,first_name VARCHAR(255),last_name VARCHAR(255),email VARCHAR(255)) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE horses(id INT PRIMARY KEY,name VARCHAR(255),owner_name VARCHAR(255),logbook_number INT,owner_user_id INT,is_archived INT,qualification_id INT,year_of_birth VARCHAR(10),dob DATE,sex VARCHAR(20),height_cm INT,colour VARCHAR(120),passport_number VARCHAR(32)) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE horse_logbook_purchases(id INT PRIMARY KEY,horse_id INT,valid_year INT,purchase_kind VARCHAR(10),purchased_at DATETIME,status VARCHAR(20)) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE horse_qualifications(id INT PRIMARY KEY,name VARCHAR(120)) ENGINE=InnoDB');
    ensureLogbookRequestTables($pdo);
    $pdo->exec("INSERT INTO users VALUES(99001,'Jane','Owner','owner@example.invalid');");
    $pdo->exec("INSERT INTO horses(id,name,logbook_number,owner_user_id,is_archived) VALUES(99001,'New Horse',1001,99001,0),(99002,'Renewal Horse',1002,99001,0)");
    $pdo->exec("INSERT INTO horse_logbook_purchases VALUES(99001,99001,2027,'new',NOW(),'active'),(99002,99002,2027,'renewal',NOW(),'pending')");
    foreach(['yes','no'] as $sameKey){
        $pdo->exec('DELETE FROM horse_logbook_request_items');$pdo->exec('DELETE FROM horse_logbook_requests');
        foreach(glob($dir.'/*')as$file)unlink($file);
        for($i=0;$i<2;$i++){
            $pipes=[];$process=proc_open([PHP_BINARY,__FILE__,'--worker',$prefix,$dir,(string)$i,$sameKey],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            if(!is_resource($process))throw new RuntimeException('Cannot start worker');fclose($pipes[0]);$workers[]=[$process,$pipes];
        }
        $until=microtime(true)+15;while(!is_file($dir.'/ready-0')||!is_file($dir.'/ready-1')){if(microtime(true)>$until)throw new RuntimeException('Worker readiness timeout');usleep(10000);}
        file_put_contents($dir.'/go','go');$results=[];
        foreach($workers as[$process,$pipes]){$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($process);if($code!==0)throw new RuntimeException('Worker failed: '.$err);$results[]=json_decode($out,true,512,JSON_THROW_ON_ERROR);}
        $workers=[];
        if((int)$pdo->query('SELECT COUNT(*) FROM horse_logbook_requests')->fetchColumn()!==1 || (int)$pdo->query('SELECT COUNT(*) FROM horse_logbook_request_items')->fetchColumn()!==2)throw new RuntimeException('Concurrent request duplicated or partially committed');
        if($sameKey==='yes' && (!isset($results[0]['id'],$results[1]['id'])||$results[0]['id']!==$results[1]['id']))throw new RuntimeException('Double click did not reuse batch');
        if($sameKey==='no' && count(array_filter($results,fn($r)=>isset($r['id'])))!==1)throw new RuntimeException('Overlapping operator preview was not rejected');
    }
    echo "PASS: concurrent identical clicks reuse one batch; competing operator previews create one complete batch with no duplicate purchases. Disposable synthetic tables only.\n";
}finally{
    foreach($workers as[$process,$pipes]){proc_terminate($process);foreach($pipes as$pipe)if(is_resource($pipe))fclose($pipe);proc_close($process);}
    foreach(array_reverse(REQUEST_FIXTURES)as$table)$pdo->exec("DROP TABLE IF EXISTS `$table`");
    foreach(glob($dir.'/*')as$file)unlink($file);rmdir($dir);
}
