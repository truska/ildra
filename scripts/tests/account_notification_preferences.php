<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__, 2).'/account_email_changes.php';
function ensureMembershipTables(PDO $pdo): void {}
function ensureEmailCampaignTables(PDO $pdo): void {}
function updateOwnUserDetails(PDO $pdo, int $id, array $data, array &$alerts, bool $prepared): array {
    $pdo->prepare('UPDATE users SET ride_notice_opt_in=? WHERE id=?')->execute([(int)!empty($data['ride_notice_opt_in']),$id]);
    return ['ride_notice_opt_in'=>(int)!empty($data['ride_notice_opt_in'])];
}
function checkPreference(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
foreach (['users','people'] as $table) $pdo->exec("CREATE TABLE $table (id INTEGER PRIMARY KEY,owner_user_id INTEGER,email TEXT,is_archived INTEGER DEFAULT 0,general_email_opt_in INTEGER DEFAULT 0,ride_notice_opt_in INTEGER DEFAULT 0,renewal_reminder_opt_in INTEGER DEFAULT 0,updated_at TEXT)");
$pdo->exec("INSERT INTO users(id,email) VALUES(1,'owner@example.invalid'),(2,'other@example.invalid')");
$pdo->exec("INSERT INTO people(id,owner_user_id,email,is_archived) VALUES(1,1,' OWNER@example.invalid ',0),(2,1,'owner@example.invalid',0),(3,1,'different@example.invalid',0),(4,2,'owner@example.invalid',0),(5,1,'owner@example.invalid',1),(6,1,'',0)");
$flags = static fn(string $table, int $id): array => array_map('intval', $pdo->query("SELECT general_email_opt_in,ride_notice_opt_in,renewal_reminder_opt_in FROM $table WHERE id=$id")->fetch(PDO::FETCH_NUM));
accountSyncNotificationPreferences($pdo,1,null,true);
foreach ([1,2] as $id) checkPreference($flags('people',$id)===[1,1,1],'Matching Person not enabled');
foreach ([3,4,5,6] as $id) checkPreference($flags('people',$id)===[0,0,0],'Unrelated Person changed');
accountSyncNotificationPreferences($pdo,1,1,false);
checkPreference($flags('users',1)===[0,0,0] && $flags('people',2)===[0,0,0],'Person opt-out did not synchronize');
foreach ([3,4,5,6,999] as $id) accountSyncNotificationPreferences($pdo,1,$id,true);
checkPreference($flags('users',1)===[0,0,0],'Nonmatching Person affected User');
$alerts=[];
checkPreference(accountSaveNotificationDetails($pdo,1,['ride_notice_opt_in'=>1],$alerts)!==null,'Account save failed');
checkPreference($flags('people',1)===[1,1,1],'Account save did not synchronize');
$pdo->exec("CREATE TRIGGER reject_sync BEFORE UPDATE ON people BEGIN SELECT RAISE(ABORT,'synthetic failure'); END");
$alerts=[];
checkPreference(accountSaveNotificationDetails($pdo,1,[],$alerts)===null,'Failure not reported');
checkPreference($flags('users',1)===[1,1,1] && $flags('people',1)===[1,1,1],'Partial save escaped rollback');
echo "Account notification preference checks passed.\n";
