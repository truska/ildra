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
$pdo->exec('CREATE TABLE users(id INTEGER,email TEXT,first_name TEXT,last_name TEXT); CREATE TABLE horses(id INTEGER,owner_user_id INTEGER,owner_name TEXT,name TEXT,year_of_birth TEXT,breed TEXT,colour TEXT,sex TEXT,logbook_number INTEGER,is_archived INTEGER,updated_at TEXT); CREATE TABLE horse_logbook_purchases(id INTEGER,horse_id INTEGER,valid_year INTEGER,status TEXT,purchase_kind TEXT)');
$pdo->exec("INSERT INTO users VALUES(7,'fixture@example.invalid','Jane','Example'); INSERT INTO horses(id,owner_user_id,name,is_archived) VALUES(1,0,'System',0),(2,7,'First Horse',0),(3,7,'Renewed Horse',0),(4,7,'Imported Horse',0),(5,7,'Unpurchased Horse',0); INSERT INTO horse_logbook_purchases VALUES(1,2,2027,'active','new'),(2,3,2025,'expired','new'),(3,3,2027,'active','renewal'),(4,4,2026,'expired',NULL)");
$pdo->exec("UPDATE horses SET sex='Mare' WHERE id=2; UPDATE horses SET sex='Gelding' WHERE id=3; UPDATE horses SET sex='Stallion' WHERE id=4");
$currentUser=['role'=>'developer'];$_POST=[];$_SESSION=[];$_SERVER['REQUEST_METHOD']='GET';
$render=static function(array $get)use($source,$pdo,$currentUser):string{$_GET=$get;ob_start();try{eval($source);return ob_get_contents();}finally{ob_end_clean();}};
$html=$render([]);
if (!preg_match('/Colour.*Sex.*Actions/s',$html)) throw new RuntimeException('Sex column must follow Colour');
foreach (['Mare'=>2,'Gelding'=>3,'Stallion'=>4] as $sex=>$id) {
 $sexRows=$render(['sex'=>$sex]);
 if (substr_count($sexRows,'<tr id="horse-')!==1 || !str_contains($sexRows,'horse-'.$id) || !str_contains($sexRows,'>'.$sex.'</td>')) throw new RuntimeException('Sex display/filter failed: '.$sex);
}

if (!str_contains($html,'>Jane Example</td>') || str_contains($html,'fixture@example.invalid')) throw new RuntimeException('Owner must display registered user name');
$ownerFiltered=$render(['owner'=>'7']);
if (substr_count($ownerFiltered,'<tr id="horse-')!==4) throw new RuntimeException('Owner ID filtering failed');
$yearFiltered=$render(['logbook_year'=>'2027']);
if (substr_count($yearFiltered,'<tr id="horse-')!==2) throw new RuntimeException('Year lookup failed');
if (!preg_match('/Logbook year.*Type.*Owner \(user\)/s',$html)) throw new RuntimeException('Column order wrong');
foreach ([2=>'New',3=>'Renewal',4=>'Not recorded',5=>'—'] as $id=>$label) {
 if (!preg_match('/<tr id="horse-'.$id.'">(.*?)<\/tr>/s',$html,$match) || !str_contains($match[1],'>'.$label.'</td>')) throw new RuntimeException('Wrong classification for horse '.$id);
}
foreach (['new'=>2,'renewal'=>3,'unknown'=>4,'none'=>5] as $filter=>$id) {
 $filtered=$render(['purchase_kind'=>$filter]);
 if (substr_count($filtered,'<tr id="horse-')!==1 || !str_contains($filtered,'<tr id="horse-'.$id.'">')) throw new RuntimeException('Filter failed: '.$filter);
}
// Owner sorting must use names, while filtering keeps accounts with identical names separate.
$pdo->exec("INSERT INTO users VALUES(3,'zed@example.invalid','Zed','Owner'),(9,'alex@example.invalid','Alex','Owner'),(8,'same@example.invalid','Jane','Example'); INSERT INTO horses(id,owner_user_id,name,is_archived) VALUES(6,9,'Alex Horse',0),(7,3,'Zed Horse',0),(8,8,'Same Name Horse',0)");
$sorted=$render(['sort'=>'owner','dir'=>'asc']);
if (!preg_match('/horse-6.*horse-2.*horse-7/s',$sorted)) throw new RuntimeException('Owner sorted by IDs instead of names');
$distinct=$render(['owner'=>'8']);
if (substr_count($distinct,'<tr id="horse-')!==1 || !str_contains($distinct,'horse-8')) throw new RuntimeException('Identical owner names combined');
$pdo->exec("UPDATE horses SET owner_name='Recorded Owner' WHERE id=2; UPDATE horses SET owner_name=' JANE  EXAMPLE ' WHERE id=3");
$ownerNames=$render([]);
if (!preg_match('/<tr id="horse-2">(.*?)<\/tr>/s',$ownerNames,$different) || !str_contains($different[1],'Recorded Owner') || !str_contains($different[1],'User: Jane Example')) throw new RuntimeException('Different owner and registered user not both displayed');
if (!preg_match('/<tr id="horse-3">(.*?)<\/tr>/s',$ownerNames,$same) || str_contains($same[1],'User:')) throw new RuntimeException('Matching owner/user duplicated');
$empty=$render(['name'=>'missing']);
if (!str_contains($empty,'colspan="11"')) throw new RuntimeException('Empty column span incorrect');
echo "PASS: actual Horses controller shows latest purchase kind after year, historical/absent states, filters and empty table. SQLite fixtures only.\n";
