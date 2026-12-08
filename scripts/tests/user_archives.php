<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
ob_start();require __DIR__.'/onboarding_opt_out.php';ob_end_clean();
require_once dirname(__DIR__,2).'/user_archives.php';
require_once dirname(__DIR__,2).'/admin/table_sort.php';
$actor=['id'=>2,'role'=>'developer'];
$apply=static function(int $id,string $action='purge',string $confirmation='DELETE',?array $who=null)use($pdo,$actor){$errors=[];$ok=manageArchivedUser($pdo,$id,$action,$who??$actor,$confirmation,$errors);return [$ok,$errors];};
$plan=archivedUserPurgePlan($pdo,13001);reminderCheck(!$plan['blockers'],'Clean opt-out purge blocked: '.implode(' ',$plan['blockers']));
reminderCheck(!$apply(13001,'purge','delete')[0],'Lowercase consent accepted');
reminderCheck(!$apply(13001,'purge','DELETE',['id'=>2,'role'=>'manager'])[0],'Manager could purge');
reminderCheck(!$apply(2)[0],'Own protected account could purge');
$pdo->exec("INSERT INTO people(id,owner_user_id,first_name,last_name,email,is_archived) VALUES(14001,13001,'Other','Person','other@example.invalid',1)");
reminderCheck(!$apply(13001)[0],'Additional archived Person ignored');$pdo->exec('DELETE FROM people WHERE id=14001');
$pdo->exec("INSERT INTO horses(id,owner_user_id,name,is_archived) VALUES(14001,13001,'Archived horse fixture',1)");
reminderCheck(!$apply(13001)[0],'Archived horse ignored');$pdo->exec('DELETE FROM horses WHERE id=14001');
$pdo->exec("UPDATE people SET email='different@example.invalid' WHERE id=13001");reminderCheck(!$apply(13001)[0],'Different email accepted');
$pdo->exec("UPDATE people SET email='leave13001@example.invalid',is_archived=0 WHERE id=13001");reminderCheck(!$apply(13001)[0],'Active Person silently deleted');$pdo->exec('UPDATE people SET is_archived=1 WHERE id=13001');
$pdo->exec('UPDATE users SET is_archived=0 WHERE id=13001');reminderCheck(!$apply(13001)[0],'Active user deleted');$pdo->exec('UPDATE users SET is_archived=1 WHERE id=13001');
$pdo->exec('UPDATE users SET is_protected=1 WHERE id=13001');reminderCheck(!$apply(13001)[0],'Protected user deleted');$pdo->exec('UPDATE users SET is_protected=0 WHERE id=13001');
$pdo->exec('INSERT INTO membership_purchases(member_id,membership_type_id,membership_year) VALUES(13001,1,2027)');reminderCheck(!$apply(13001)[0],'Membership history ignored');$pdo->exec('DELETE FROM membership_purchases WHERE member_id=13001');
$pdo->prepare('INSERT INTO baskets(session_id,user_id,basket_json) VALUES(?,2,?)')->execute(['archive-user-fixture',json_encode(['user_id'=>13001])]);reminderCheck(!$apply(13001)[0],'Nested user reference ignored');$pdo->exec("DELETE FROM baskets WHERE session_id='archive-user-fixture'");
// A late reference must be checked again when the administrator submits.
$pdo->exec("INSERT INTO booking_items(booking_id,metadata) VALUES(1,'{\"person_id\":13001}')");reminderCheck(!$apply(13001)[0],'Late Person booking reference ignored');$pdo->exec("DELETE FROM booking_items WHERE metadata='{\"person_id\":13001}'");
$currentUser=$actor;$activeTab='users';$_GET=[];
ob_start();require dirname(__DIR__,2).'/admin/archive_users.php';$html=ob_get_clean();
reminderCheck(str_contains($html,'Archived users') && str_contains($html,'data-confirm-require-text="DELETE"') && str_contains($html,'leave13001@example.invalid'),'Users archive controls missing');
$notes=(int)$pdo->query("SELECT COUNT(*) FROM record_notes WHERE record_id=13001")->fetchColumn();
[$ok,$errors]=$apply(13001);reminderCheck($ok,'Clean combined purge failed: '.json_encode($errors));
foreach(['users','people'] as $table)reminderCheck(!(int)$pdo->query("SELECT COUNT(*) FROM $table WHERE id=13001")->fetchColumn(),'Combined purge retained '.$table);
foreach(['migration_enrolments','migration_invitations'] as $table)reminderCheck(!(int)$pdo->query("SELECT COUNT(*) FROM $table WHERE user_id=13001")->fetchColumn(),'Onboarding cleanup retained '.$table);
reminderCheck((int)$pdo->query('SELECT COUNT(*) FROM record_notes WHERE record_id=13001')->fetchColumn()===$notes,'Historical notes deleted');
reminderCheck(!$apply(13001)[0],'Repeated purge accepted');
reminderCheck($apply(13002,'restore','')[0],'Archived login failed to restore');reminderCheck(!migrationInspectInvitation($pdo,$tokens[13002],false,true),'Restored login reactivated onboarding');
// Deleted email can be registered again: the unique users.email key is released.
$pdo->prepare('INSERT INTO users(email,password_hash,role_id,first_name,last_name) VALUES(?,?,?,?,?)')->execute(['leave13001@example.invalid',$hash,$role,'New','Account']);
echo "PASS: Users archive controls, matching sole Person combined purge, other People/horses/email mismatch/history and late-reference blockers, active/protected/role/typed consent guards, onboarding cleanup, preserved notes, restore without reopening invitations, email reusable. Temporary tables only; no real deletions or emails.\n";
