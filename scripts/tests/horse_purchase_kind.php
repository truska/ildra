<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__,2).'/helpers.php';
function ensureHorsesTables($pdo):void{}
function ensureHorseLogbookTables($pdo):void{}
function getSiteSettings($pdo):array{return [];}
function calc_logbook_status($row,$settings):string{return 'active';}
function admin_layout_start($title,$key):void{}
function admin_layout_end():void{}
$source=file_get_contents(dirname(__DIR__,2).'/admin/horses.php');
$source=str_replace("require __DIR__ . '/_bootstrap.php';",'', $source);
$source=str_replace('__DIR__',var_export(dirname(__DIR__,2).'/admin',true),$source);
$source=preg_replace('/^<\?php\s*declare\(strict_types=1\);/','',$source);
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE users(id INTEGER,email TEXT); CREATE TABLE horses(id INTEGER,owner_user_id INTEGER,name TEXT,year_of_birth TEXT,breed TEXT,colour TEXT,logbook_number INTEGER,is_archived INTEGER,updated_at TEXT); CREATE TABLE horse_logbook_purchases(id INTEGER,horse_id INTEGER,valid_year INTEGER,status TEXT,purchase_kind TEXT)');
$pdo->exec("INSERT INTO users VALUES(7,'fixture@example.invalid'); INSERT INTO horses(id,owner_user_id,name,is_archived) VALUES(1,0,'System',0),(2,7,'First Horse',0),(3,7,'Renewed Horse',0),(4,7,'Imported Horse',0),(5,7,'Unpurchased Horse',0); INSERT INTO horse_logbook_purchases VALUES(1,2,2027,'active','new'),(2,3,2025,'expired','new'),(3,3,2027,'active','renewal'),(4,4,2026,'expired',NULL)");
$currentUser=['role'=>'developer'];$_POST=[];$_SESSION=[];$_SERVER['REQUEST_METHOD']='GET';
$render=static function(array $get)use($source,$pdo,$currentUser):string{$_GET=$get;ob_start();try{eval($source);return ob_get_contents();}finally{ob_end_clean();}};
$html=$render([]);
if (!preg_match('/Logbook year.*New \/ Renewal.*Owner \(user\)/s',$html)) throw new RuntimeException('Column order wrong');
foreach ([2=>'New',3=>'Renewal',4=>'Not recorded',5=>'—'] as $id=>$label) {
 if (!preg_match('/<tr id="horse-'.$id.'">(.*?)<\/tr>/s',$html,$match) || !str_contains($match[1],'>'.$label.'</td>')) throw new RuntimeException('Wrong classification for horse '.$id);
}
foreach (['new'=>2,'renewal'=>3,'unknown'=>4,'none'=>5] as $filter=>$id) {
 $filtered=$render(['purchase_kind'=>$filter]);
 if (substr_count($filtered,'<tr id="horse-')!==1 || !str_contains($filtered,'<tr id="horse-'.$id.'">')) throw new RuntimeException('Filter failed: '.$filter);
}
$empty=$render(['name'=>'missing']);
if (!str_contains($empty,'colspan="10"')) throw new RuntimeException('Empty column span incorrect');
echo "PASS: actual Horses controller shows latest purchase kind after year, historical/absent states, filters and empty table. SQLite fixtures only.\n";
