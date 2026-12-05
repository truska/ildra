<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__, 2).'/cms.php';
require dirname(__DIR__, 2).'/archives.php';
class AwardArchiveTestPDO extends PDO {
    public function exec(string $statement): int|false {
        if (str_starts_with($statement, 'CREATE TABLE IF NOT EXISTS award_')) return 0;
        return parent::exec($statement);
    }
}
function awardCheck(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$pdo = new AwardArchiveTestPDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec('CREATE TABLE award_catalog(id INTEGER PRIMARY KEY, name TEXT, display_order INTEGER, is_published INTEGER, is_archived INTEGER, legacy_image_filename TEXT)');
$pdo->exec('CREATE TABLE award_winners(id INTEGER PRIMARY KEY, award_id INTEGER, winner_name TEXT)');
$pdo->exec("INSERT INTO award_catalog VALUES(1,'Current',10,1,0,'current.jpg'),(2,'Hidden',20,0,0,NULL),(3,'Archived',90,1,1,'retained.jpg')");
$pdo->exec("INSERT INTO award_winners VALUES(1,3,'Retained winner')");
awardCheck(array_column(fetchAwards($pdo, false, false), 'id') === [1,2], 'CMS list and reorder must exclude archived awards but retain hidden awards');
awardCheck(array_column(fetchAwards($pdo, true), 'id') === [1], 'Public list excludes hidden and archived awards');
awardCheck(count(fetchAwards($pdo)) === 3, 'Archive and editor lookup retain all awards');
$alerts = [];
awardCheck(!restoreArchivedAward($pdo, 3, 'purge', $alerts), 'Unsupported action rejected');
awardCheck(!restoreArchivedAward($pdo, 1, 'restore_award', $alerts), 'Active award cannot be restored');
awardCheck(restoreArchivedAward($pdo, 3, 'restore_award', $alerts), 'Archived award restores');
$row = $pdo->query('SELECT * FROM award_catalog WHERE id=3')->fetch();
awardCheck((int)$row['is_archived'] === 0 && (int)$row['is_published'] === 0, 'Restored award is unpublished');
awardCheck($row['legacy_image_filename'] === 'retained.jpg' && (int)$row['display_order'] === 90, 'Image and manual order retained');
awardCheck((int)$pdo->query('SELECT COUNT(*) FROM award_winners WHERE award_id=3')->fetchColumn() === 1, 'Winner history retained');
awardCheck(!restoreArchivedAward($pdo, 3, 'restore_award', $alerts), 'Repeat restore rejected');
echo "PASS: award list separation, public visibility, safe restoration and retained image/order/winners.\n";
$pdo->exec('UPDATE award_catalog SET is_archived=1 WHERE id=3');
foreach (['', 'delete', 'DELETE '] as $confirmation) awardCheck(!purgeArchivedAward($pdo, 3, $confirmation, $alerts), 'Exact destructive confirmation required');
awardCheck(!purgeArchivedAward($pdo, 1, 'DELETE', $alerts), 'Active awards cannot be purged');
awardCheck((int)$pdo->query('SELECT COUNT(*) FROM award_winners WHERE award_id=3')->fetchColumn() === 1, 'Rejected purge preserves winners');
awardCheck(purgeArchivedAward($pdo, 3, 'DELETE', $alerts), 'Confirmed archived award purged');
awardCheck((int)$pdo->query('SELECT COUNT(*) FROM award_catalog WHERE id=3')->fetchColumn() === 0, 'Award removed');
awardCheck((int)$pdo->query('SELECT COUNT(*) FROM award_winners WHERE award_id=3')->fetchColumn() === 0, 'Winner history removed');
awardCheck(count(fetchAwards($pdo)) === 2, 'Other awards retained');
awardCheck(!purgeArchivedAward($pdo, 3, 'DELETE', $alerts), 'Repeated purge rejected');
// A dependent delete failure must roll back deletion of the winner history.
$pdo->exec("INSERT INTO award_catalog VALUES(4,'Rollback',100,0,1,NULL)");
$pdo->exec("INSERT INTO award_winners VALUES(2,4,'Preserved winner')");
$pdo->exec("CREATE TRIGGER block_award_delete BEFORE DELETE ON award_catalog BEGIN SELECT RAISE(ABORT, 'fixture'); END");
awardCheck(!purgeArchivedAward($pdo, 4, 'DELETE', $alerts), 'Database failure rejects purge');
awardCheck((int)$pdo->query('SELECT COUNT(*) FROM award_winners WHERE award_id=4')->fetchColumn() === 1, 'Failed purge rolls back winner deletion');
echo "PASS: exact DELETE confirmation, archived-only purge, related winner removal and transactional rollback.\n";
