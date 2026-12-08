<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__,2).'/helpers.php';
// Render the actual controller with only authentication/layout/schema setup stubbed.
// Do not preload table_sort.php: the page must load its own rendering dependency.
function ensureHorsesTables($pdo):void{}
function ensureHorseLogbookTables($pdo):void{}
function fetchHorseLogbookTypes($pdo,$published):array{return [];}
function admin_layout_start($title,$key):void{}
function admin_layout_end():void{}
$source=file_get_contents(dirname(__DIR__,2).'/admin/horse_logbooks.php');
$source=str_replace("require __DIR__ . '/_bootstrap.php';",'', $source);
$source=str_replace('__DIR__',var_export(dirname(__DIR__,2).'/admin',true),$source);
$source=preg_replace('/^<\?php\s*declare\(strict_types=1\);/','',$source);
$pdo=new PDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
$pdo->exec('CREATE TABLE users(id INTEGER,email TEXT); CREATE TABLE horses(id INTEGER,name TEXT,owner_user_id INTEGER); CREATE TABLE horse_logbook_types(id INTEGER,name TEXT); CREATE TABLE horse_logbook_purchases(id INTEGER,horse_id INTEGER,logbook_type_id INTEGER,purchased_by_user_id INTEGER,valid_year INTEGER,status TEXT,amount TEXT,purchased_at TEXT)');
$pdo->exec("INSERT INTO users VALUES(7,'fixture@example.invalid');INSERT INTO horses VALUES(27,'Sam',7);INSERT INTO horse_logbook_purchases VALUES(1,27,0,7,2025,'active','0.00',NULL),(2,27,0,7,2026,'active','0.00',NULL)");
$_GET=['horse_id'=>27];$_POST=[];$_SESSION=['admin_horse_logbook_csrf'=>'fixture'];$_SERVER['REQUEST_METHOD']='GET';
foreach(['developer','manager'] as $role){
    $currentUser=['role'=>$role];$alerts=[];
    ob_start();try{eval($source);$html=ob_get_contents();}finally{ob_end_clean();}
    foreach(['2 logbook records','All years shown','data-admin-table-static','>2026</td>','>2025</td>','mailto:fixture@example.invalid','</tbody></table>'] as $expected)if(!str_contains($html,$expected))throw new RuntimeException('Missing complete page output: '.$expected);
    if(substr_count($html,'class="fw-semibold"')!==2)throw new RuntimeException('Incorrect history row count');
}
echo "Horse logbook page: full controller renders both years and purchaser cells for Developer/Manager without preloading its table helper. Passed.\n";
