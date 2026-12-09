<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../../app_config.php';
require dirname(__DIR__).'/import_user_people.php';
function verifyImport(bool $ok): void { if (!$ok) throw new RuntimeException('Import assertion failed.'); }
$a=[];$p=createPdo(loadAppConfig(),$a);if(!$p)throw new RuntimeException('Database unavailable');
foreach (['users','people','membership_purchases'] as $t) {
    $p->exec("CREATE TEMPORARY TABLE import_test_seed LIKE `$t`");
    $p->exec("CREATE TEMPORARY TABLE `$t` LIKE import_test_seed");
    $p->exec("DROP TEMPORARY TABLE import_test_seed");
    verifyImport(str_contains($p->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1],'CREATE TEMPORARY TABLE'));
}
$r=['email'=>'fixture@example.com','first_name'=>'Test','last_name'=>'Person','row'=>2];
verifyImport(previewAccountCsv($p,[$r])[0]['user']===null);
$p->exec("INSERT INTO users (id,email,first_name,last_name,password_hash,role_id,is_protected) VALUES (123,'fixture@example.com','Test','Person','unchanged',4,1)");
$before=$p->query('SELECT * FROM users')->fetch();
$plan=previewAccountCsv($p,[$r]);verifyImport($plan[0]['user']===$before && $plan[0]['person']===null);
$p->exec("INSERT INTO people (owner_user_id,email,first_name,last_name) VALUES (123,'fixture@example.com','Test','Person')");
verifyImport(previewAccountCsv($p,[$r])[0]['person']!==null);
$p->exec("INSERT INTO people (owner_user_id,email,first_name,last_name) VALUES (123,'other@example.com','Other','Person')");
try { previewAccountCsv($p,[$r]);throw new LogicException('Ambiguous people accepted'); } catch (RuntimeException $e) {}
verifyImport($p->query('SELECT * FROM users')->fetch()===$before);
$path=dirname(__DIR__,3).'/private/import-parser-fixture-'.bin2hex(random_bytes(5)).'.csv';
try {
    file_put_contents($path,"\xEF\xBB\xBF\"Email Address\",\"First Name\",Surname\n FIXTURE@EXAMPLE.COM ,Test,Person\n");chmod($path,0600);
    verifyImport(readAccountCsv($path)[0]['email']==='fixture@example.com');
    file_put_contents($path,"fixture@example.com,Test,Person\n",FILE_APPEND);
    try { readAccountCsv($path);throw new LogicException('Duplicate accepted'); } catch (RuntimeException $e) {}
    file_put_contents($path,"Email Address,First Name,Surname,Membership Year\nnew@example.invalid,New,Member,2026\nmissing@example.invalid,,,\n");
    try { readAccountCsv($path); throw new LogicException('Missing names silently accepted'); } catch (RuntimeException $e) {}
    $rows=readAccountCsv($path,true);
    verifyImport($rows[0]['membership_year']===2026 && $rows[1]['membership_year']===null && $rows[1]['first_name']==='');
    $plan=previewAccountCsv($p,$rows);
    $p->beginTransaction();
    $result=applyAccountCsvPlan($p,$plan);
    verifyImport(count($result)===2 && $result[0]['created_membership'] && !$result[1]['created_membership']);
    foreach($result as $record){
        foreach(['users'=>'user_id','people'=>'person_id'] as $table=>$key){
            $flags=$p->query('SELECT general_email_opt_in,ride_notice_opt_in,renewal_reminder_opt_in FROM '.$table.' WHERE id='.(int)$record[$key])->fetch(PDO::FETCH_NUM);
            verifyImport(array_map('intval',$flags)===[1,1,1]);
        }
    }
    // A repeat must preserve an explicit later opt-out.
    $p->exec('UPDATE users SET general_email_opt_in=0,ride_notice_opt_in=0,renewal_reminder_opt_in=0 WHERE id='.(int)$result[0]['user_id']);
    $p->exec('UPDATE people SET general_email_opt_in=0,ride_notice_opt_in=0,renewal_reminder_opt_in=0 WHERE id='.(int)$result[0]['person_id']);
    $membership=$p->query('SELECT * FROM membership_purchases')->fetch();
    verifyImport((int)$membership['membership_type_id']===0 && (int)$membership['membership_year']===2026 && (float)$membership['amount']===0.0 && $membership['purchased_at']===null);
    verifyImport($p->query('SELECT member_number FROM people WHERE id='.(int)$result[0]['person_id'])->fetchColumn()===null);
    $repeat=applyAccountCsvPlan($p,previewAccountCsv($p,$rows));
    verifyImport(!$repeat[0]['created_user'] && !$repeat[0]['created_person'] && !$repeat[0]['created_membership']);
    verifyImport((int)$p->query('SELECT ride_notice_opt_in FROM users WHERE id='.(int)$result[0]['user_id'])->fetchColumn()===0);
    verifyImport((int)$p->query('SELECT ride_notice_opt_in FROM people WHERE id='.(int)$result[0]['person_id'])->fetchColumn()===0);
    verifyImport((int)$p->query('SELECT COUNT(*) FROM membership_purchases')->fetchColumn()===1);
    $p->rollBack();
    verifyImport((int)$p->query('SELECT COUNT(*) FROM membership_purchases')->fetchColumn()===0);
    file_put_contents($path,"Email Address,First Name,Surname,Membership Year\nbad@example.invalid,Test,Person,not-a-year\n");
    try { readAccountCsv($path); throw new LogicException('Invalid year accepted'); } catch (RuntimeException $e) {}
} finally { unlink($path); }
echo "PASS: CSV/BOM validation, optional year, explicit incomplete-name policy, protected identity preservation, unknown-category entitlements without numbers, idempotent rerun, rollback and ownership conflicts (temporary tables only).\n";
