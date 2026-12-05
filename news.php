<?php
declare(strict_types=1);require __DIR__.'/bootstrap.php';
$basePath=rtrim(dirname($_SERVER['SCRIPT_NAME']??''),'/');$basePath=$basePath===''?'':$basePath;$siteSettings=getSiteSettings($pdo);$pages=fetchPages($pdo,true);$navTree=buildNavTree($pages);$advertising=array_slice(fetchAdvertising($pdo,true),0,2);$id=max(0,(int)($_GET['id']??0));if(!$id){$newsListPage=null;foreach($pages as$candidate){if((string)($candidate['slug']??'')==='news-updates'){$newsListPage=$candidate;break;}}if($newsListPage){header('Location:'.$basePath.'/pages/'.rawurlencode(page_destination_slug($newsListPage)),true,302);exit;}}$article=$id?fetchNewsArticle($pdo,$id):null;if($article&&(!empty($article['is_archived']) || empty($article['is_published']) || eventIsArchived($pdo, (int)($article['event_id'] ?? 0))))$article=null;$articles=$id?[]:fetchNewsArticles($pdo,true);$isLoggedIn=!empty($currentUser);$canViewAdmin=in_array(strtolower((string)($currentUser['role']??'')),['superadmin','admin','manager','organiser'],true);
$isRideReport = ($article['article_type'] ?? 'news') === 'ride_report';
$rideEvent = $isRideReport && !empty($article['event_id'])
    ? fetchEventById($pdo, (int)$article['event_id']) : null;
$rideVenue = trim((string)($rideEvent['venue_name'] ?? ''))
    ?: (trim((string)($rideEvent['venue'] ?? '')) ?: 'Venue TBC');
$fullReportUrl = $rideEvent
    ? $basePath . '/ride-reports/' . (int)$rideEvent['id'] . '-' . rawurlencode((string)$article['slug']) : '';
function news_gallery(?PDO $pdo, string $kind, string $ownerType, int $ownerId, string $title): string
{
    $batch = mediaBatchFind($pdo, $kind, $ownerType, $ownerId);
    $images = $batch ? mediaBatchImages($pdo, (int)$batch['id']) : [];
    if (!$batch || !$images) return '';
    $items = array_map(static function (array $image) use ($batch, $title): array {
        return [
            'src' => mediaBatchImageUrl($batch, $image, 'original'),
            'alt' => (string)($image['alt_text'] ?: $image['title'] ?: $title),
            'caption' => (string)($image['caption'] ?: $image['title'] ?: $title),
        ];
    }, $images);
    ob_start(); ?>
    <div class="news-gallery card-soft p-3">
        <button type="button" class="news-image-button news-main-button" data-news-image="0" aria-label="Expand main image"><img class="news-main-image" src="<?php echo h(mediaBatchImageUrl($batch, $images[0], 'md')); ?>" alt="<?php echo h($items[0]['alt']); ?>"></button>
        <?php if (count($images) > 1): ?>
        <div class="news-thumbs">
            <?php foreach ($images as $index => $image): ?>
            <button type="button" class="news-image-button" data-news-image="<?php echo (int)$index; ?>" aria-label="Expand image <?php echo (int)$index + 1; ?>"><img src="<?php echo h(mediaBatchImageUrl($batch, $image, 'xs')); ?>" alt="<?php echo h($items[$index]['alt']); ?>" loading="lazy"></button>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <script type="application/json" class="news-gallery-data"><?php echo json_encode($items, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?></script>
    </div>
    <?php return (string)ob_get_clean();
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?php echo h($article['headline']??'News'); ?> | <?php echo h($siteSettings['hero_title']); ?></title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"><style>:root{--green:#146118;--cream:#f7f8f1;--text-main:#0c2a12;--muted:#476146}body{background:var(--cream);color:var(--text-main);font-family:Manrope,system-ui,sans-serif}.card-soft{border-radius:18px;border:1px solid rgba(0,0,0,.04);box-shadow:0 18px 48px rgba(0,0,0,.08);background:#fff}.news-image-button{display:block;padding:0;border:0;background:transparent;border-radius:12px;cursor:zoom-in}.news-image-button:focus-visible{outline:3px solid var(--green);outline-offset:3px}.news-main-button{width:100%}.news-main-image{display:block;width:100%;max-height:520px;object-fit:contain;border-radius:12px}.news-thumbs{display:grid;grid-template-columns:repeat(3,1fr);gap:.45rem;margin-top:.65rem}.news-thumbs img{width:100%;aspect-ratio:1;object-fit:cover;border-radius:8px}.news-adverts{display:grid;gap:.8rem}.news-adverts img{width:100%;height:auto;max-height:110px;object-fit:contain}.news-section{margin-top:1.5rem}.ride-article-overview{border-bottom:1px solid #ccc;padding-bottom:1rem;margin-bottom:1.5rem}.ride-article-overview-label{font-size:.76rem;color:#6c757d;text-transform:uppercase;font-weight:700}.ride-article-overview strong{display:block;overflow-wrap:anywhere}.news-lightbox{box-sizing:border-box;position:fixed;inset:0;width:100vw;max-width:none;height:100dvh;max-height:none;margin:0;border:0;padding:4rem 5rem;background:rgba(2,12,4,.96);color:#fff;overflow:hidden}.news-lightbox[open]{display:flex;align-items:center;justify-content:center}.news-lightbox::backdrop{background:rgba(2,12,4,.96)}.news-lightbox figure{margin:0;display:flex;flex-direction:column;align-items:center;max-width:100%;max-height:100%;gap:1rem}.news-lightbox-image{min-height:0;max-width:100%;max-height:calc(100dvh - 12rem);object-fit:contain}.news-lightbox-caption{max-width:850px;text-align:center;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere}.news-lightbox button{position:absolute;border:0;background:rgba(255,255,255,.15);color:#fff;border-radius:50%;width:3rem;height:3rem;font-size:2rem}.news-lightbox-close{right:1rem;top:1rem}.news-lightbox-prev{left:1rem;top:50%}.news-lightbox-next{right:1rem;top:50%}@media(max-width:767.98px){.news-lightbox{padding:4.5rem .75rem 5rem}.news-lightbox-image{max-height:calc(100dvh - 15rem)}.news-lightbox-prev,.news-lightbox-next{top:auto;bottom:1rem}.news-lightbox-prev{left:calc(50% - 4rem)}.news-lightbox-next{right:calc(50% - 4rem)}}</style><?php include __DIR__.'/views/header_styles.php'; ?></head><body><?php include __DIR__.'/views/header.php'; ?><header class="py-3 bg-light border-bottom"><div class="container">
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
    <div class="fw-bold mb-3"><?php echo h(format_display_date($article['published_at']??$article['created_at'],'Date TBC', 'jS F Y')); ?></div>
<?php endif; ?>
<div class="page-body">
<?php if ($isRideReport): ?>
    <?php $reportPreview = rich_html_excerpt((string)($article['body_html'] ?? ''), 1000); ?>
    <?php echo $reportPreview; ?>
<?php else: ?>
    <?php echo render_wysiwyg((string)($article['body_html'] ?? '')); ?>
<?php endif; ?>
</div>
<?php if ($isRideReport && $fullReportUrl !== ''): ?>
    <div class="d-flex justify-content-end mt-3"><a class="btn btn-outline-success" href="<?php echo h($fullReportUrl); ?>">Read Full Report</a></div>
<?php endif; ?>
</article></div><aside class="col-lg-2"><div class="news-adverts"><?php foreach($advertising as$advert): if(empty($advert['image']))continue; ?><a class="card-soft d-block" href="<?php echo h($advert['url']??'#'); ?>"><img src="<?php echo h(image_upload_public_path('advertising','sm',$advert['image'])); ?>" alt="<?php echo h($advert['name']); ?>"></a><?php endforeach; ?></div></aside></div>
<?php foreach(fetchNewsSections($pdo,(int)$article['id'],true) as$section): $gallery=news_gallery($pdo,'news_section_images','news_content_section',(int)$section['id'],$section['subheading']??$article['headline']);$right=$section['layout']==='image_right'; ?><section class="news-section card-soft overflow-hidden"><div class="row g-0 align-items-start justify-content-center"><?php if($gallery&&$section['layout']!=='text_only'): ?><div class="col-lg-4 <?php echo $right?'order-lg-2':''; ?>"><?php echo $gallery; ?></div><?php endif; ?><div class="<?php echo $gallery&&$section['layout']!=='text_only'?'col-lg-6':'col-lg-10'; ?> <?php echo $right?'order-lg-1':''; ?> p-4"><?php if($section['subheading']): ?><h2 class="h3 mb-3"><?php echo h($section['subheading']); ?></h2><?php endif; ?><div class="page-body"><?php echo render_wysiwyg((string)($section['body_html']??'')); ?></div></div></div></section><?php endforeach; ?><?php endif; ?></div></main><?php include __DIR__.'/views/footer.php'; ?><link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;600;700;800&display=swap" rel="stylesheet"><script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<dialog class="news-lightbox" aria-label="Gallery image viewer">
    <button type="button" class="news-lightbox-close" aria-label="Close">&times;</button>
    <button type="button" class="news-lightbox-prev" aria-label="Previous image">&#8249;</button>
    <figure><img class="news-lightbox-image" alt=""><figcaption class="news-lightbox-caption"></figcaption></figure>
    <button type="button" class="news-lightbox-next" aria-label="Next image">&#8250;</button>
</dialog>
<script>
(function () {
    const box = document.querySelector('.news-lightbox');
    const image = box.querySelector('img'), caption = box.querySelector('figcaption');
    const previous = box.querySelector('.news-lightbox-prev'), next = box.querySelector('.news-lightbox-next');
    let items = [], current = 0, opener = null, oldOverflow = '', touchStart = 0;
    function show(index) {
        current = (index + items.length) % items.length;
        const item = items[current];
        image.src = item.src;
        image.alt = item.alt;
        caption.textContent = item.caption;
        caption.hidden = !item.caption;
        previous.hidden = next.hidden = items.length < 2;
    }
    document.querySelectorAll('.news-gallery').forEach(gallery => {
        const data = JSON.parse(gallery.querySelector('.news-gallery-data').textContent);
        gallery.addEventListener('click', event => {
            const button = event.target.closest('[data-news-image]');
            if (!button) return;
            opener = button;
            items = data;
            show(Number(button.dataset.newsImage));
            oldOverflow = document.body.style.overflow;
            document.body.style.overflow = 'hidden';
            box.showModal();
            box.querySelector('.news-lightbox-close').focus();
        });
    });
    box.querySelector('.news-lightbox-close').addEventListener('click', () => box.close());
    previous.addEventListener('click', () => show(current - 1));
    next.addEventListener('click', () => show(current + 1));
    box.addEventListener('click', event => { if (event.target === box) box.close(); });
    box.addEventListener('close', () => {
        document.body.style.overflow = oldOverflow;
        image.removeAttribute('src');
        if (opener) opener.focus();
    });
    box.addEventListener('keydown', event => {
        if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
            event.preventDefault();
            show(current + (event.key === 'ArrowLeft' ? -1 : 1));
        }
    });
    box.addEventListener('touchstart', event => { touchStart = event.changedTouches[0].clientX; }, {passive:true});
    box.addEventListener('touchend', event => {
        const delta = event.changedTouches[0].clientX - touchStart;
        if (Math.abs(delta) > 45 && items.length > 1) show(current + (delta < 0 ? 1 : -1));
    }, {passive:true});
})();
</script>
</body></html>
