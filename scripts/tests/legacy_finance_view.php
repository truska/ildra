<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404);exit; }
require dirname(__DIR__,2).'/app_config.php';
require dirname(__DIR__,2).'/db.php';
require dirname(__DIR__,2).'/finance.php';
require dirname(__DIR__,2).'/admin_menu.php';
function legacyViewCheck(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}
$a=[];$pdo=createPdo(loadAppConfig(),$a);legacyViewCheck($pdo instanceof PDO,'Development database unavailable');
foreach(['users','finance_transactions','user_credits'] as $table){
    $pdo->exec("CREATE TEMPORARY TABLE legacy_view_seed LIKE `$table`");
    $pdo->exec("CREATE TEMPORARY TABLE `$table` LIKE legacy_view_seed");$pdo->exec('DROP TEMPORARY TABLE legacy_view_seed');
    legacyViewCheck(str_contains($pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1],'CREATE TEMPORARY TABLE'),'Temporary fixture required');
}
$insert=$pdo->prepare("INSERT INTO finance_transactions(id,type,amount,balance_after,reference,metadata,created_at) VALUES(?,'manual_credit',10,10,?,?,?)");
$insert->execute([1,'REGULAR-OLD',null,'2020-01-01']);
$cases=[2=>['legacy-opening-1',null,true],3=>['OTHER-REF','{"opening_balance":true}',true],4=>['PREFIX-LEGACY-OPENING-3-SUFFIX','broken json',true],5=>['REGULAR-FALSE','{"opening_balance":false}',false],6=>['REGULAR-BROKEN','broken json',false],7=>[null,null,false],8=>['REGULAR-NESTED','{"other":{"opening_balance":true}}',false],9=>['NUMERIC-MARKER','{"opening_balance":1}',true]];
foreach($cases as$id=>[$ref,$meta,$legacy])$insert->execute([$id,$ref,$meta,'2026-12-09']);
// A large recent import must not push older ordinary transactions out before filtering.
for($i=100;$i<650;$i++)$insert->execute([$i,'legacy-opening-'.$i,'{"opening_balance":true}','2026-12-09']);
$before=$pdo->query('SELECT * FROM finance_transactions ORDER BY id')->fetchAll();
$current=fetch_finance_transactions($pdo,500,'created_at','DESC','current');$ids=array_map('intval',array_column($current,'id'));sort($ids);
legacyViewCheck($ids===[1,5,6,7,8],'Current view must retain ordinary adjustments, malformed metadata and old rows despite 550 recent legacy rows');
$legacy=fetch_finance_transactions($pdo,0,'created_at','ASC','legacy');
legacyViewCheck(count($legacy)===554,'All legacy marker/reference rows separated');
$all=fetch_finance_transactions($pdo,1000);
legacyViewCheck(count($all)===559,'Default complete ledger remains available to other callers');
legacyViewCheck($pdo->query('SELECT * FROM finance_transactions ORDER BY id')->fetchAll()===$before,'Viewing must not modify financial transactions');
legacyViewCheck((int)$pdo->query('SELECT COUNT(*) FROM user_credits')->fetchColumn()===0,'Viewing must not change balances or allocate credit');
$pdo->exec('CREATE TEMPORARY TABLE legacy_menu_seed LIKE admin_menu_items');
$pdo->exec('CREATE TEMPORARY TABLE admin_menu_items LIKE legacy_menu_seed');$pdo->exec('DROP TEMPORARY TABLE legacy_menu_seed');
$pdo->exec("INSERT INTO admin_menu_items(id,menu_key,label,parent_id,display_order) VALUES(2,'bookings','Bookings',100,50),(3,'legacy_balances','Legacy Opening Balances',200,10)");
placeLegacyCreditImportMenu($pdo);
$mysqlMenu=$pdo->query('SELECT label,parent_id,display_order FROM admin_menu_items WHERE id=3')->fetch();
legacyViewCheck($mysqlMenu['label']==='Legacy Credit Import'&&(int)$mysqlMenu['parent_id']===100&&(int)$mysqlMenu['display_order']===51,'MariaDB menu migration/row locks');
$menu=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$menu->exec('CREATE TABLE admin_menu_items(id INTEGER PRIMARY KEY,menu_key TEXT,label TEXT,parent_id INTEGER,display_order INTEGER,is_deleted INTEGER DEFAULT 0,required_roles TEXT)');
$menu->exec("INSERT INTO admin_menu_items VALUES(2,'bookings','Bookings',100,50,0,'admin,organiser'),(3,'legacy_balances','Legacy Opening Balances',200,10,0,'admin'),(4,'later','Later item',100,51,0,'admin'),(5,'other','Other section',200,55,0,'manager')");
placeLegacyCreditImportMenu($menu);
$row=$menu->query('SELECT * FROM admin_menu_items WHERE id=3')->fetch();
legacyViewCheck($row['label']==='Legacy Credit Import'&&(int)$row['parent_id']===100&&(int)$row['display_order']===51&&$row['required_roles']==='admin','Rename and place immediately after Bookings without changing roles');
legacyViewCheck((int)$menu->query('SELECT display_order FROM admin_menu_items WHERE id=4')->fetchColumn()===52,'Preserve following sibling order on collision');
legacyViewCheck((int)$menu->query('SELECT display_order FROM admin_menu_items WHERE id=5')->fetchColumn()===55,'Other sections untouched');
$before=$menu->query('SELECT * FROM admin_menu_items ORDER BY id')->fetchAll();placeLegacyCreditImportMenu($menu);
legacyViewCheck($menu->query('SELECT * FROM admin_menu_items ORDER BY id')->fetchAll()===$before,'Menu migration runs once');
$menu->exec("UPDATE admin_menu_items SET label='Custom credits',parent_id=200,display_order=99 WHERE id=3");placeLegacyCreditImportMenu($menu);
legacyViewCheck($menu->query('SELECT label FROM admin_menu_items WHERE id=3')->fetchColumn()==='Custom credits','Later menu edits persist');
$main=file_get_contents(dirname(__DIR__,2).'/admin/finance.php');
$standalone=file_get_contents(dirname(__DIR__,2).'/admin/legacy_balances.php');
legacyViewCheck(str_contains($main,"strtoupper(\$sortDir), 'current')")&&str_contains($standalone,"'DESC','legacy')"),'Controllers select complementary views');
legacyViewCheck(!str_contains($main,'data-finance-tab="legacy"')&&str_contains($standalone,"admin_layout_start('Legacy Credit Import','legacy_balances')"),'Standalone destination, no new Finance tab');
echo "Legacy finance views passed: metadata/reference grouping, malformed/null metadata, filtering before limit, unchanged ledger/balances, standalone page and one-time menu placement. Temporary database/in-memory fixtures only.\n";
