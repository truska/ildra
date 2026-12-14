<?php
declare(strict_types=1);
require __DIR__.'/_bootstrap.php';
require_once __DIR__.'/../migration_management.php';
require_once __DIR__.'/table_sort.php';
if(!migrationManagementAllowed($currentUser)){http_response_code(403);exit('Access denied.');}
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){http_response_code(405);header('Allow: GET');exit('Read-only page.');}
header('Cache-Control: no-store');
$population=($_GET['population']??'')==='history'?'history':'candidates';
$columns=migrationManagementColumns();$rows=[];$loadFailed=false;
try{
    if(!$pdo)throw new RuntimeException('Database unavailable.');
    $rows=migrationManagementRows($pdo,$population);
}catch(Throwable $e){
    $loadFailed=true;$alerts[]=['type'=>'warning','message'=>'Migration records could not be loaded. Check that the existing migration tables are installed.'];
    error_log('Migration Management unavailable: '.get_class($e));
}
$table=admin_table_prepare($rows,$columns,'last_name');
admin_layout_start('Migration Management','migration_management');
require __DIR__.'/../views/admin_migration_management.php';
admin_layout_end();
