<?php
declare(strict_types=1);
require __DIR__.'/_bootstrap.php'; require_once __DIR__.'/table_sort.php';
if(!roleCanAccessAdmin((string)($currentUser['role']??''))){header('Location:index.php');exit;}
ensureNewsTables($pdo);
$activeView = ($_GET['view'] ?? $_POST['view'] ?? 'news') === 'ride_reports' ? 'ride_reports' : 'news';
$isReports = $activeView === 'ride_reports';
$listUrl = 'news.php?view=' . $activeView;
$listLabel = $isReports ? 'Ride Reports' : 'News';
if($_SERVER['REQUEST_METHOD']==='POST'&&in_array(($_POST['action']??''),['archive','delete'],true)){
    if (archiveContentItem($pdo, 'news', (int)($_POST['id']??0), (string)($_POST['delete_confirmation']??''), $alerts)) $_SESSION['flash_success']='Item archived.';
    else $_SESSION['flash_alerts']=$alerts;
    header('Location:'.$listUrl);exit;
}
$allNewsRows=fetchNewsArticles($pdo);
$tabCounts=['news'=>0,'ride_reports'=>0];
foreach($allNewsRows as $row) $tabCounts[($row['article_type']??'news')==='ride_report'?'ride_reports':'news']++;
$newsRows=array_values(array_filter($allNewsRows,static fn(array $row):bool => (($row['article_type']??'news')==='ride_report')===$isReports));$creatorOptions=[];foreach($newsRows as $newsRow){$creator=(string)($newsRow['creator_name']?:($newsRow['creator_email']??''));if($creator!=='')$creatorOptions[$creator]=$creator;}natcasesort($creatorOptions);
$columns=['headline'=>['label'=>$isReports?'Report headline':'Headline','sortable'=>true,'filter'=>'text','placeholder'=>'Search headline','value'=>static fn(array $r):string=>(string)$r['headline']],'creator'=>['label'=>'Creator','sortable'=>true,'filter'=>'select','options'=>$creatorOptions,'value'=>static fn(array $r):string=>(string)($r['creator_name']?:($r['creator_email']??''))],'published'=>['label'=>'Published','sortable'=>true,'filter'=>'select','options'=>['1'=>'Yes','0'=>'No'],'value'=>static fn(array $r):string=>!empty($r['is_published'])?'1':'0'],'date'=>['label'=>'Publication date','sortable'=>true,'filter'=>'date','value'=>static fn(array $r):string=>(string)($r['published_at']??''),'sort_value'=>static fn(array $r):string=>(string)($r['published_at']??$r['created_at']??'')]];
$table=admin_table_prepare($newsRows,$columns,'date','desc');$articles=$table['rows'];$filters=$table['filters'];$sortKey=$table['sort_key'];$sortDir=$table['sort_dir'];
admin_layout_start('News','news'); ?>
<div class="d-flex justify-content-between align-items-center mb-3"><div><div class="small text-muted">News content</div><h5 class="mb-0"><?php echo h($listLabel); ?></h5></div><?php if(!$isReports): ?><a class="btn btn-success" href="news_edit.php">Add News</a><?php endif; ?></div>
<ul class="nav nav-tabs mb-3">
<?php foreach(['news'=>'News','ride_reports'=>'Ride Reports'] as $view=>$label): ?>
<li class="nav-item"><a class="nav-link <?php echo $activeView===$view?'active':''; ?>" <?php if($activeView===$view): ?>aria-current="page"<?php endif; ?> href="news.php?view=<?php echo h($view); ?>"><?php echo h($label); ?> <span class="badge text-bg-light ms-1"><?php echo (int)$tabCounts[$view]; ?></span></a></li>
<?php endforeach; ?>
</ul>
<?php if($isReports): ?><p class="text-muted">Edit existing ride reports here. Add a new report from its past event.</p><?php endif; ?>
<div class="card-soft p-3"><form method="get" id="news-filter-form" class="text-end mb-2"><input type="hidden" name="view" value="<?php echo h($activeView); ?>"><button class="btn btn-sm btn-outline-secondary">Filter</button> <a class="btn btn-sm btn-link" href="<?php echo h($listUrl); ?>">Clear</a></form><?php echo admin_table_record_count($table,$isReports?'ride report':'news item',$isReports?'ride reports':'news items'); ?><div class="table-responsive"><table class="table align-middle"><thead><tr><?php foreach($columns as $key=>$column): ?><th><?php echo admin_table_heading($key,$column,$sortKey,$sortDir); ?></th><?php endforeach; ?><th class="text-end">Actions</th></tr><tr class="admin-table-filter-row"><?php foreach($columns as $key=>$column): ?><th><?php echo admin_table_filter($key,$column,$filters); ?></th><?php endforeach; ?><th></th></tr></thead><tbody><?php foreach($articles as $article): ?><tr><td><strong><?php echo h($article['headline']); ?></strong><div class="small text-muted"><?php echo h($article['subheading']??''); ?></div></td><td><?php echo h((string)($article['creator_name']?:($article['creator_email']??'—'))); ?></td><td><?php echo $article['is_published']?'Yes':'No'; ?></td><td><?php echo h(admin_display_datetime($article['published_at']??null,'—')); ?></td><td class="text-end"><a class="btn btn-sm btn-outline-success" href="news_edit.php?id=<?php echo (int)$article['id']; ?><?php echo $isReports?'&amp;news_view=ride_reports':''; ?>">Edit</a> <a class="btn btn-sm btn-outline-primary" target="_blank" href="<?php echo h($siteBase); ?>/news/<?php echo (int)$article['id']; ?>-<?php echo h($article['slug']); ?>">View</a> <form method="post" class="d-inline" data-confirm-message="Archive this item? It will leave the main list and public display." data-confirm-style="danger" data-confirm-button="Archive" data-confirm-require-text="DELETE"><?php echo csrf_input(); ?><input type="hidden" name="view" value="<?php echo h($activeView); ?>"><input type="hidden" name="action" value="archive"><input type="hidden" name="id" value="<?php echo (int)$article['id']; ?>"><button class="btn btn-sm btn-outline-danger">Archive</button></form></td></tr><?php endforeach; ?><?php if(!$articles): ?><tr><td colspan="5" class="text-muted">No <?php echo $isReports?'ride reports':'news items'; ?> match the current filters.</td></tr><?php endif; ?></tbody></table></div><?php echo admin_table_pagination($table); ?></div>
<?php admin_layout_end();
