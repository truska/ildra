<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__ . '/../../app_config.php';
require dirname(__DIR__,2).'/db.php';
require dirname(__DIR__).'/launch_cleanup.php';
function cleanupCheck(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$a=[];$pdo=createPdo(loadAppConfig(),$a);cleanupCheck($pdo instanceof PDO,'Database unavailable');
$tables=launchCleanupTables($pdo);
// Every table is shadowed before any mutation. Real application data is read only.
foreach($tables as $t){$q=launchCleanupQuote($t);$pdo->exec('CREATE TEMPORARY TABLE cleanup_fixture_seed LIKE '.$q);$pdo->exec('INSERT INTO cleanup_fixture_seed SELECT * FROM '.$q);$pdo->exec('CREATE TEMPORARY TABLE '.$q.' LIKE cleanup_fixture_seed');$pdo->exec('INSERT INTO '.$q.' SELECT * FROM cleanup_fixture_seed');$pdo->exec('DROP TEMPORARY TABLE cleanup_fixture_seed');}
foreach($tables as $t)cleanupCheck(str_contains($pdo->query('SHOW CREATE TABLE '.launchCleanupQuote($t))->fetch(PDO::FETCH_NUM)[1],'CREATE TEMPORARY TABLE'),'Refusing to mutate real table');
// Synthetic organiser must retain their login and matching contact person, not unrelated household members.
$pdo->exec("INSERT INTO users(id,email,password_hash,first_name,last_name,role_id,is_protected) VALUES (1999001,'cleanup-organiser@example.invalid','fixture','Cleanup','Organiser',1,0),(1999002,'cleanup-remove@example.invalid','fixture','Remove','Me',1,0)");
$pdo->exec("INSERT INTO people(id,owner_user_id,first_name,last_name,phone,member_number) VALUES (1999001,1999001,'Cleanup','Organiser','0123456789',2222),(1999002,1999001,'Other','Person',NULL,NULL),(1999003,1999002,'Remove','Me',NULL,NULL)");
$event=(int)$pdo->query('SELECT id FROM events ORDER BY id LIMIT 1')->fetchColumn();cleanupCheck($event>0,'Event fixture required');
$pdo->exec('UPDATE events SET organiser_user_id=1999001 WHERE id='.$event);
$preview=launchCleanupPreview($pdo);cleanupCheck(in_array(1999001,$preview['plan']['keep_users'],true),'Organiser not retained');cleanupCheck(!in_array(1999002,$preview['plan']['keep_users'],true),'Unlinked account retained');cleanupCheck(in_array(1999001,$preview['plan']['keep_people'],true),'Organiser contact missing');cleanupCheck(!in_array(1999002,$preview['plan']['keep_people'],true),'Unrelated household person retained');
$settings=$pdo->query("SELECT * FROM site_settings WHERE setting_key<>'next_member_number' ORDER BY setting_key")->fetchAll(PDO::FETCH_ASSOC);
$users=$pdo->query('SELECT * FROM users WHERE id IN ('.implode(',',$preview['plan']['keep_users']).') ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$pdo->beginTransaction();launchCleanupApply($pdo,$preview);
cleanupCheck($pdo->query('SELECT * FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$users,'Retained accounts changed');
cleanupCheck($pdo->query("SELECT * FROM site_settings WHERE setting_key<>'next_member_number' ORDER BY setting_key")->fetchAll(PDO::FETCH_ASSOC)===$settings,'Other settings changed');
cleanupCheck((int)$pdo->query("SELECT setting_value FROM site_settings WHERE setting_key='next_member_number'")->fetchColumn()===1001,'Counter wrong');
cleanupCheck((int)$pdo->query('SELECT COUNT(*) FROM people WHERE member_number IS NOT NULL')->fetchColumn()===0,'Member numbers remain');
cleanupCheck($pdo->query('SELECT phone FROM people WHERE id=1999001')->fetchColumn()==='0123456789','Organiser phone changed');
foreach($preview['plan']['delete'] as $t=>$where)cleanupCheck((int)$pdo->query('SELECT COUNT(*) FROM '.launchCleanupQuote($t).' WHERE '.$where)->fetchColumn()===0,'Operational rows remain: '.$t);
$second=launchCleanupPreview($pdo);launchCleanupApply($pdo,$second);$pdo->rollBack();cleanupCheck(launchCleanupPreview($pdo)===$preview,'Rollback failed');
$pdo->beginTransaction();$pdo->exec('UPDATE people SET phone=\'changed\' WHERE id=1999001');$rejected=false;try{launchCleanupApply($pdo,$preview);}catch(RuntimeException $e){$rejected=true;}$pdo->rollBack();cleanupCheck($rejected,'Stale preview accepted');
$pdo->exec('CREATE TEMPORARY TABLE cleanup_unknown_reference (horse_id INT)');$pdo->exec('INSERT INTO cleanup_unknown_reference VALUES(1999001)');$rejected=false;try{launchCleanupPlan($pdo);}catch(RuntimeException $e){$rejected=true;}cleanupCheck($rejected,'Unknown preserved horse reference accepted');
echo "Launch cleanup: scoped deletion, retained protected/organiser identities, contact details, unchanged content/settings, 1001 counter, repeat run, rollback, stale preview and unknown-reference refusal passed.\n";
