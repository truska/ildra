<?php
declare(strict_types=1);require __DIR__.'/bootstrap.php';
$basePath=rtrim(dirname($_SERVER['SCRIPT_NAME']??''),'/');$basePath=$basePath===''?'':$basePath;$siteSettings=getSiteSettings($pdo);$pages=fetchPages($pdo,true);$navTree=buildNavTree($pages);$advertising=array_slice(fetchAdvertising($pdo,true),0,2);$id=max(0,(int)($_GET['id']??0));if(!$id){$newsListPage=null;foreach($pages as$candidate){if((string)($candidate['slug']??'')==='news-updates'){$newsListPage=$candidate;break;}}if($newsListPage){header('Location:'.$basePath.'/pages/'.rawurlencode(page_destination_slug($newsListPage)),true,302);exit;}}$article=$id?fetchNewsArticle($pdo,$id):null;if($article&&(empty($article['is_published']) || eventIsArchived($pdo, (int)($article['event_id'] ?? 0))))$article=null;$articles=$id?[]:fetchNewsArticles($pdo,true);$isLoggedIn=!empty($currentUser);$canViewAdmin=in_array(strtolower((string)($currentUser['role']??'')),['superadmin','admin','manager','organiser'],true);
$isRideReport = ($article['article_type'] ?? 'news') === 'ride_report';
$rideEvent = $isRideReport && !empty($article['event_id'])
    ? fetchEventById($pdo, (int)$article['event_id']) : null;
$rideVenue = trim((string)($rideEvent['venue_name'] ?? ''))
    ?: (trim((string)($rideEvent['venue'] ?? '')) ?: 'Venue TBC');
$fullReportUrl = $rideEvent
    ? $basePath . '/ride-reports/' . (int)$rideEvent['id'] . '-' . rawurlencode((string)$article['slug']) : '';
function news_gallery(?PDO $pdo,string $kind,string $ownerType,int $ownerId,string $title):string{$batch=mediaBatchFind($pdo,$kind,$ownerType,$ownerId);$images=$batch?mediaBatchImages($pdo,(int)$batch['id']):[];if(!$batch||!$images)return'';ob_start();?><div class="news-gallery card-soft p-3"><img class="news-main-image" src="<?php echo h(mediaBatchImageUrl($batch,$images[0],'md')); ?>" alt="<?php echo h($images[0]['alt_text']?:$title); ?>"><?php if(count($images)>1): ?><div class="news-thumbs"><?php foreach($images as$image): ?><img src="<?php echo h(mediaBatchImageUrl($batch,$image,'xs')); ?>" alt="<?php echo h($image['alt_text']??''); ?>"><?php endforeach; ?></div><?php endif; ?><?php if(!empty($images[0]['caption'])): ?><div class="small text-muted mt-2"><?php echo h($images[0]['caption']); ?></div><?php endif; ?></div><?php return(string)ob_get_clean();}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?php echo h($article['headline']??'News'); ?> | <?php echo h($siteSettings['hero_title']); ?></title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"><style>:root{--green:#146118;--cream:#f7f8f1;--text-main:#0c2a12;--muted:#476146}body{background:var(--cream);color:var(--text-main);font-family:Manrope,system-ui,sans-serif}.card-soft{border-radius:18px;border:1px solid rgba(0,0,0,.04);box-shadow:0 18px 48px rgba(0,0,0,.08);background:#fff}.news-main-image{display:block;width:100%;max-height:520px;object-fit:contain;border-radius:12px}.news-thumbs{display:grid;grid-template-columns:repeat(3,1fr);gap:.45rem;margin-top:.65rem}.news-thumbs img{width:100%;aspect-ratio:1;object-fit:cover;border-radius:8px}.news-adverts{display:grid;gap:.8rem}.news-adverts img{width:100%;height:auto;max-height:110px;object-fit:contain}.news-section{margin-top:1.5rem}.ride-article-overview{border-bottom:1px solid #ccc;padding-bottom:1rem;margin-bottom:1.5rem}.ride-article-overview-label{font-size:.76rem;color:#6c757d;text-transform:uppercase;font-weight:700}.ride-article-overview strong{display:block;overflow-wrap:anywhere}</style><?php include __DIR__.'/views/header_styles.php'; ?></head><body><?php include __DIR__.'/views/header.php'; ?><header class="py-3 bg-light border-bottom"><div class="container">
<div class="row align-items-center g-3">
<div class="col-12 col-lg-9"><div class="small fw-bold text-uppercase text-muted"><?php echo ($article['article_type']??'news')==='ride_report'?'Ride Report':'News'; ?></div><h1 class="fw-bold mb-1"><?php echo h($article['headline']??'Latest News'); ?></h1><?php if($article&&!empty($article['subheading'])): ?><div class="text-muted"><?php echo h($article['subheading']); ?></div><?php endif; ?>
</div>
<?php include __DIR__ . '/views/page_heading_actions.php'; ?>
</div>
</div></header><main class="py-4"><div class="container">
<?php if(!$id): ?><div class="row g-4"><?php foreach($articles as$item): ?><div class="col-md-6"><a class="card-soft d-block h-100 p-4 text-decoration-none text-reset" href="<?php echo h($basePath); ?>/news/<?php echo (int)$item['id']; ?>-<?php echo h($item['slug']); ?>"><div class="small text-muted"><?php echo h(format_display_date($item['published_at']??$item['created_at'],'Date TBC')); ?></div><h2 class="h4 mt-1"><?php echo h($item['headline']); ?></h2><p class="text-muted mb-0"><?php echo h($item['subheading']??''); ?></p></a></div><?php endforeach; ?><?php if(!$articles): ?><div class="text-muted">No news has been published yet.</div><?php endif; ?></div>
<?php elseif(!$article): ?><div class="alert alert-info">This news item could not be found.</div>
<?php else: $leadGallery=news_gallery($pdo,'news_images','news_article',(int)$article['id'],$article['headline']); if($leadGallery==='')$leadGallery=mediaPlaceholderHtml($basePath); ?><div class="row g-4"><div class="<?php echo $leadGallery?'col-lg-4':'d-none'; ?>"><?php echo $leadGallery; ?></div><div class="<?php echo $leadGallery?'col-lg-6':'col-lg-10'; ?>"><article class="card-soft p-4">
<?php if ($isRideReport): ?>
    <div class="ride-article-overview" aria-label="Ride summary">
        <div class="row g-3">
            <div class="col-6"><div class="ride-article-overview-label">Date</div><strong><?php echo h(format_display_date($rideEvent['event_date'] ?? null, 'Date TBC')); ?></strong></div>
            <div class="col-6"><div class="ride-article-overview-label">Venue</div><strong><?php echo h($rideVenue); ?></strong></div>
        </div>
    </div>
<?php else: ?>
    <div class="small text-muted mb-3"><?php echo h(format_display_date($article['published_at']??$article['created_at'],'Date TBC')); ?></div>
<?php endif; ?>
<div class="page-body">
<?php if ($isRideReport): ?>
    <?php $reportPreview = rich_html_text_excerpt((string)($article['body_html'] ?? ''), 1000); ?>
    <?php if ($reportPreview !== ''): ?><p><?php echo h($reportPreview); ?></p><?php endif; ?>
<?php else: ?>
    <?php echo render_wysiwyg((string)($article['body_html'] ?? '')); ?>
<?php endif; ?>
</div>
<?php if ($isRideReport && $fullReportUrl !== ''): ?>
    <div class="d-flex justify-content-end mt-3"><a class="btn btn-outline-success" href="<?php echo h($fullReportUrl); ?>">Read Full Report</a></div>
<?php endif; ?>
</article></div><aside class="col-lg-2"><div class="news-adverts"><?php foreach($advertising as$advert): if(empty($advert['image']))continue; ?><a class="card-soft d-block" href="<?php echo h($advert['url']??'#'); ?>"><img src="<?php echo h(image_upload_public_path('advertising','sm',$advert['image'])); ?>" alt="<?php echo h($advert['name']); ?>"></a><?php endforeach; ?></div></aside></div>
<?php foreach(fetchNewsSections($pdo,(int)$article['id'],true) as$section): $gallery=news_gallery($pdo,'news_section_images','news_content_section',(int)$section['id'],$section['subheading']??$article['headline']);$right=$section['layout']==='image_right'; ?><section class="news-section card-soft overflow-hidden"><div class="row g-0 align-items-start justify-content-center"><?php if($gallery&&$section['layout']!=='text_only'): ?><div class="col-lg-4 <?php echo $right?'order-lg-2':''; ?>"><?php echo $gallery; ?></div><?php endif; ?><div class="<?php echo $gallery&&$section['layout']!=='text_only'?'col-lg-6':'col-lg-10'; ?> <?php echo $right?'order-lg-1':''; ?> p-4"><?php if($section['subheading']): ?><h2 class="h3 mb-3"><?php echo h($section['subheading']); ?></h2><?php endif; ?><div class="page-body"><?php echo render_wysiwyg((string)($section['body_html']??'')); ?></div></div></div></section><?php endforeach; ?><?php endif; ?></div></main><?php include __DIR__.'/views/footer.php'; ?><link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;600;700;800&display=swap" rel="stylesheet"><script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script></body></html>
