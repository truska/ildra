<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__,2).'/helpers.php';
require dirname(__DIR__,2).'/migration_management.php';
require dirname(__DIR__,2).'/admin/table_sort.php';
require dirname(__DIR__,2).'/admin_menu.php';
function managementCheck(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE users(id INT PRIMARY KEY,first_name TEXT,last_name TEXT,email TEXT,is_archived INT DEFAULT 0)');
$pdo->exec('CREATE TABLE migration_enrolments(user_id INT PRIMARY KEY,current_step TEXT,started_at TEXT,completed_at TEXT)');
$pdo->exec('CREATE TABLE migration_invitations(id INT PRIMARY KEY,user_id INT,email TEXT,delivery_status TEXT,sent_at TEXT,expires_at TEXT,used_at TEXT,revoked_at TEXT)');
$u=$pdo->prepare('INSERT INTO users VALUES(?,?,?,?,?)');
for($id=1;$id<=32;$id++)$u->execute([$id,'First '.$id,sprintf('Surname %02d',33-$id),'person'.$id.'@example.test',$id===8||$id===9?1:0]);
$pdo->exec("UPDATE users SET first_name='<script>Bad</script>',last_name='O’Example' WHERE id=1");
$e=$pdo->prepare('INSERT INTO migration_enrolments VALUES(?,?,?,?)');
foreach([
 [2,'password',null,null], [3,'password','2026-12-02 12:00:00',null], [4,'complete','2026-12-01 12:00:00','2026-12-03 13:00:00'],
 [5,'password',null,null], [6,'password',null,null], [7,'password',null,null], [8,'declined',null,null], [10,'restart',null,null],
 [11,'password',null,null], [12,'password',null,null], [13,'password',null,null], [14,'password',null,null]
]as$row)$e->execute($row);
$i=$pdo->prepare('INSERT INTO migration_invitations VALUES(?,?,?,?,?,?,?,?)');
$invite=static function(int $id,int $uid,string $status,?string $sent,?string $expiry='2027-03-01 12:00:00',?string $used=null,?string $revoked=null)use($i):void{
 $i->execute([$id,$uid,'person'.$uid.'@example.test',$status,$sent,$expiry,$used,$revoked]);
};
$invite(1,2,'sent','2026-12-01 10:00:00');
$invite(2,3,'sent','2026-12-01 10:00:00','2027-03-01 12:00:00','2026-12-02 12:00:00');
$invite(3,4,'sent','2026-12-01 10:00:00','2027-03-01 12:00:00','2026-12-01 12:00:00','2026-12-03 13:00:00');
$invite(4,5,'failed',null,null,null,'2026-12-01 10:00:00');
$invite(5,6,'sent','2026-10-01 10:00:00','2026-12-01 10:00:00');
$invite(6,7,'cancelled','2026-12-01 10:00:00','2027-03-01 12:00:00',null,'2026-12-02 10:00:00');
$invite(7,8,'cancelled','2026-12-01 10:00:00','2027-03-01 12:00:00',null,'2026-12-02 10:00:00');
$invite(8,11,'uncertain',null,null,null,'2026-12-02 10:00:00');
$invite(9,12,'pending',null);
$invite(10,13,'failed','2026-12-01 10:00:00'); // Failed reminder retains original successful send.
$invite(11,14,'failed',null);
$invite(12,14,'sent','2026-12-10 09:00:00');
$invite(13,14,'failed',null); // Latest invitation status need not be the last successful send.
$now=new DateTimeImmutable('2026-12-14 12:00:00',new DateTimeZone('Europe/London'));
$before=[];foreach(['users','migration_enrolments','migration_invitations']as$t)$before[$t]=$pdo->query('SELECT * FROM '.$t.' ORDER BY 1')->fetchAll();
$rows=migrationManagementRows($pdo,'candidates',$now);$by=array_column($rows,null,'id');
managementCheck(count($rows)===31&&!isset($by[9])&&isset($by[8]),'Archived history scope');
managementCheck($by[1]['progress']==='no_record'&&$by[2]['progress']==='not_started','No-record versus invited not-started');
managementCheck($by[3]['progress']==='in_progress'&&$by[4]['progress']==='completed'&&$by[8]['progress']==='closed'&&$by[10]['progress']==='restart','Progress status');
managementCheck($by[5]['delivery']==='failed'&&!$by[5]['sent'],'Failed invitation confused with sent');
managementCheck($by[6]['expired']&&$by[7]['cancelled'],'Expired/cancelled state');
managementCheck(!$by[4]['expired']&&str_contains($by[4]['invitation'],'completed'),'Completed link wrongly shown expired');
managementCheck($by[13]['sent']&&$by[13]['delivery']==='failed','Failed reminder lost sent history');
managementCheck($by[14]['last_sent']==='2026-12-10 09:00:00'&&$by[14]['delivery']==='failed','Latest invitation and successful send not independent');
managementCheck(count(migrationManagementRows($pdo,'history',$now))===12,'History-only population');
$columns=migrationManagementColumns();
$_GET=['progress'=>'not_started','invitation'=>'sent'];$table=admin_table_prepare($rows,$columns,'last_name');
managementCheck(array_column($table['rows'],'id')===[14,13,7,6,2],'Invited/not-started combined filter or alphabetical order');
$_GET=['progress'=>'completed'];managementCheck(array_column(admin_table_prepare($rows,$columns,'last_name')['rows'],'id')===[4],'Completed filter');
$_GET=['invitation'=>'not_sent'];managementCheck(!in_array(2,array_column(admin_table_prepare($rows,$columns,'last_name')['rows'],'id'),true),'No successful send filter');
foreach(['failed'=>[14,13,5],'uncertain'=>[11],'pending'=>[12],'expired'=>[6],'cancelled'=>[8,7]]as$filter=>$ids){
 $_GET=['invitation'=>$filter];managementCheck(array_column(admin_table_prepare($rows,$columns,'last_name')['rows'],'id')===$ids,'Invitation filter '.$filter);
}
$_GET=['first_name'=>'First 3','sort'=>'first_name','dir'=>'asc'];managementCheck(count(admin_table_prepare($rows,$columns,'last_name')['rows'])===4,'First-name search');
$_GET=['email'=>'person2@example.test'];managementCheck(array_column(admin_table_prepare($rows,$columns,'last_name')['rows'],'id')===[2],'Email search');
$_GET=['completed_at'=>'2026-12-03'];managementCheck(array_column(admin_table_prepare($rows,$columns,'last_name')['rows'],'id')===[4],'Completion date filter');
$_GET=['last_sent'=>'2026-12-10'];managementCheck(array_column(admin_table_prepare($rows,$columns,'last_name')['rows'],'id')===[14],'Last sent filter');
$_GET=['sort'=>'last_name','dir'=>'desc','per_page'=>10,'p'=>2];$table=admin_table_prepare($rows,$columns,'last_name');
managementCheck(count($table['rows'])===10&&$table['pagination']['page']===2,'Pagination');
$html=admin_table_pagination($table);managementCheck(str_contains($html,'sort=last_name')&&str_contains($html,'dir=desc'),'Pagination loses sorting');
foreach(['developer','superadmin','admin','manager']as$role)managementCheck(migrationManagementAllowed(['role'=>$role]),'Allowed role denied');
foreach(['user','organiser','']as$role)managementCheck(!migrationManagementAllowed(['role'=>$role]),'Forbidden role allowed');
$defaults=array_column(defaultAdminMenuItems(),null,'menu_key');managementCheck(isset($defaults['migration_management'])&&adminMenuRoleAllowed($defaults['migration_management'],'admin')&&!adminMenuRoleAllowed($defaults['migration_management'],'organiser'),'Menu roles');
$_GET=[];$table=admin_table_prepare($rows,$columns,'last_name');$population='candidates';$loadFailed=false;
ob_start();require dirname(__DIR__,2).'/views/admin_migration_management.php';$html=ob_get_clean();
managementCheck(!str_contains($html,'<script>Bad</script>')&&str_contains($html,'&lt;script&gt;Bad&lt;/script&gt;'),'Name escaping');
managementCheck(str_contains($html,'admin-table-filter-row')&&!preg_match('/method="post"/i',$html),'Header filters/read-only');
foreach(['users','migration_enrolments','migration_invitations']as$t)managementCheck($before[$t]===$pdo->query('SELECT * FROM '.$t.' ORDER BY 1')->fetchAll(),'Read modified '.$t);
file_put_contents('/tmp/ildra-migration-management.html',$html);
echo "PASS: Migration Management progress/invitation states, sent history, populations, names/email/date/status filters, combined filters, sort/paging, role/menu visibility, escaping and unchanged records. In-memory fixtures only; no email or account changes.\n";
