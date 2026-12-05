<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__,2).'/cms.php';
require dirname(__DIR__,2).'/archives.php';
require dirname(__DIR__,2).'/admin/table_sort.php';
class ContentArchivesTestPDO extends PDO {
    public function exec(string $statement): int|false {
        if (preg_match('/^\s*(CREATE TABLE IF NOT EXISTS|ALTER TABLE)/', $statement)) return 0;
        return parent::exec($statement);
    }
    public function prepare(string $query, array $options=[]): PDOStatement|false {
        if (str_starts_with($query,'SHOW COLUMNS') || str_starts_with($query,'SHOW INDEX')) $query = str_contains($query, ':idx') ? 'SELECT :idx' : 'SELECT :col';
        return parent::prepare($query,$options);
    }
}
function contentCheck(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
$pdo = new ContentArchivesTestPDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
$pdo->sqliteCreateFunction('NOW',static fn()=>'2026-12-05 12:00:00');
$pdo->sqliteCreateFunction('CURDATE',static fn()=>'2026-12-05');
foreach(contentArchiveTypes() as $type=>$d) {
    $visibility = $d['visible'] ? ", `{$d['visible']}` INTEGER" : '';
    $extras = $type==='news' ? ', article_type TEXT, event_id INTEGER, created_by_user_id INTEGER, published_at TEXT, created_at TEXT' : '';
    if ($type==='advertising') $extras=', start_date TEXT, finish_date TEXT';
    $pdo->exec("CREATE TABLE `{$d['table']}` (id INTEGER PRIMARY KEY, `{$d['name']}` TEXT, `{$d['flag']}` INTEGER DEFAULT 0, display_order INTEGER, updated_at TEXT $visibility $extras)");
    foreach([1=>0,2=>1,3=>0] as $id=>$archived) {
        $pdo->exec("INSERT INTO `{$d['table']}` (id,`{$d['name']}`,`{$d['flag']}`,display_order,updated_at) VALUES ($id,'Item $id',$archived,$id,'2026-12-05')");
    }
    $alerts=[];
    contentCheck(array_column(fetchArchivedContent($pdo,$type),'id')===[2], "$type archive excludes active records");
    contentCheck(!archiveContentItem($pdo,$type,1,'delete',$alerts), "$type exact confirmation required");
    contentCheck(archiveContentItem($pdo,$type,1,'DELETE',$alerts), "$type archives active record");
    contentCheck(!archiveContentItem($pdo,$type,1,'DELETE',$alerts), "$type repeat archive rejected");
    contentCheck(changeContentArchiveState($pdo,$type,1,false,$alerts), "$type restores archived record");
    if ($d['visible']) contentCheck((int)$pdo->query("SELECT `{$d['visible']}` FROM `{$d['table']}` WHERE id=1")->fetchColumn()===0, "$type restores unpublished/unavailable");
    contentCheck(!changeContentArchiveState($pdo,$type,3,false,$alerts), "$type active record restore rejected");
}
$pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT, email TEXT)');
$pdo->exec('CREATE TABLE events(id INTEGER PRIMARY KEY, event_date TEXT, archive_state TEXT)');
$pdo->exec("UPDATE news_articles SET article_type='news', published_at='2026-12-04', created_at='2026-12-04', is_published=1");
$pdo->exec('UPDATE advertising SET show_on_web=1');
$pdo->exec('UPDATE asset_library SET show_in_selectors=1');
contentCheck(array_column(fetchNewsArticles($pdo),'id')===[3,1], 'News CMS excludes archived');
contentCheck(array_column(fetchNewsArticles($pdo,true),'id')===[3,1], 'Public news excludes archived even when published');
contentCheck(count(fetchNewsArticles($pdo,false,false,true))===3, 'Explicit archive-inclusive query preserved');
contentCheck(count(fetchAdvertising($pdo,false,false))===2, 'Advertising CMS excludes archived');
contentCheck(count(fetchAdvertising($pdo,true))===2, 'Public advertising excludes archived');
contentCheck(count(fetchAssetLibrary($pdo,false,false))===2, 'Library CMS excludes archived');
contentCheck(count(fetchAssetLibrary($pdo,true))===2, 'Library selectors exclude archived');
contentCheck(count(fetchFaqs($pdo))===2, 'CMS FAQs exclude archived');
$pdo->exec('UPDATE faqs SET is_published=1 WHERE id IN (2,3)');
contentCheck(array_column(fetchFaqs($pdo,true),'id')===[3], 'Public FAQs exclude drafts and archived published records');
$pdo->prepare('ALTER TABLE faqs ADD COLUMN answer TEXT')->execute();
$pdo->prepare('ALTER TABLE faqs ADD COLUMN created_at TEXT')->execute();
$alerts=[];
contentCheck(saveFaq($pdo, ['question'=>'Draft FAQ','answer'=>'Answer','display_order'=>40], $alerts), 'Save new draft FAQ');
$id=(int)$pdo->lastInsertId();
contentCheck(!in_array($id,array_column(fetchFaqs($pdo,true),'id'),true), 'Saved draft FAQ stays off public page');
contentCheck(saveFaq($pdo, ['faq_id'=>$id,'question'=>'Draft FAQ','answer'=>'Answer','display_order'=>40,'is_published'=>1], $alerts), 'Publish FAQ');
contentCheck(in_array($id,array_column(fetchFaqs($pdo,true),'id'),true), 'Published FAQ appears publicly');
contentCheck(saveFaq($pdo, ['faq_id'=>$id,'question'=>'Draft FAQ','answer'=>'Answer','display_order'=>40], $alerts), 'Unpublish FAQ');
contentCheck(!in_array($id,array_column(fetchFaqs($pdo,true),'id'),true), 'Unpublished FAQ disappears publicly');
$pdo->exec("UPDATE news_articles SET article_type='ride_report',event_id=7 WHERE id=2");
contentCheck(fetchRideReportByEvent($pdo,7,true)===null, 'Archived ride report excluded from public event lookup');
// Render the real new archive template for every type, including escaped titles.
$pdo->exec("UPDATE asset_library SET name='<script>unsafe</script>' WHERE id=2");
$currentUser=['role'=>'admin']; $_GET=[];
foreach(array_keys(contentArchiveTypes()) as $activeTab) {
    ob_start(); require dirname(__DIR__,2).'/admin/archive_content.php'; $html=ob_get_clean();
    contentCheck(str_contains($html,'name="tab" value="'.$activeTab.'"'), "$activeTab keeps form context");
    contentCheck(str_contains($html,'name="action" value="restore_content"'), "$activeTab restore form rendered");
    if ($activeTab==='library') contentCheck(!str_contains($html,'<script>unsafe</script>') && str_contains($html,'&lt;script&gt;unsafe'), 'Archive titles escaped');
}
echo "PASS: all four content archive types, typed confirmation, restoration, CMS/public filters and actual archive templates.\n";
