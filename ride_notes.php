<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$siteSettings = getSiteSettings($pdo);
$eventId = max(0, (int)($_GET['event_id'] ?? 0));
if (!$currentUser) { header('Location: /account'); exit; }
$event = fetchEventById($pdo, $eventId);
if ($event && ($event['archive_state'] ?? 'active') !== 'active') $event = null;
$notes = fetchRideNotes($pdo, $eventId);
$role = strtolower((string)($currentUser['role'] ?? ''));
$preview = !empty($_GET['preview']) && $event && canAccessRideOrganiserEvent($currentUser, $event);
// The setup form starts with an unsaved draft when no notes row exists yet.
// Allow the same draft in authorised previews without publishing or saving it.
if ($event && $preview && !$notes) {
    $notes = ['status' => 'draft', 'intro_html' => '', 'ride_notes_html' => '', 'ctr_notes_html' => ''];
}
if (!$event || !$notes || (($notes['status'] ?? 'draft') !== 'published' && !$preview)) { http_response_code(404); $event = null; }
$rideBatch = $event ? mediaBatchFind($pdo, 'ride_notes_images', 'event', $eventId) : null;
$rideImages = $rideBatch ? mediaBatchImages($pdo, (int)$rideBatch['id']) : [];
$venue = $event && !empty($event['venue_id']) ? fetchVenueById($pdo,(int)$event['venue_id']) : null;
$venueBatch = $venue ? mediaBatchFind($pdo,'venue_images','venue',(int)$venue['id']) : null;
$venueImages = $venueBatch ? mediaBatchImages($pdo,(int)$venueBatch['id']) : [];
$emergencyPhone = $event ? rideEmergencyPhone($pdo, $event) : '';
$pageTitle = $event ? (string)$event['title'] . ' Ride Notes' : 'Rider Notes unavailable';
if ($event && !empty($event['event_date'])) {
    $pageTitle .= ' ' . (new DateTimeImmutable((string)$event['event_date']))->format('d-m-y');
}
// Preview editing shortcuts follow the same content-manager access as the editors.
$canEditPreview = $preview && $event
    && empty($_SESSION['act_as_original_user'])
    && in_array($role, ['developer', 'superadmin', 'admin', 'manager'], true);
$previewEditLinks = static function (array $links) use ($canEditPreview): string {
    if (!$canEditPreview) return '';
    $html = '<div class="preview-edit-tools d-flex flex-wrap gap-2 mb-3" aria-label="Admin editing">';
    foreach ($links as $url => $label) {
        $html .= '<a class="btn btn-sm btn-outline-primary" href="'.h($url).'" target="_blank" rel="noopener">'
            .'<i class="fa-solid fa-pen-to-square" aria-hidden="true"></i> '.h($label).'</a>';
    }
    return $html.'</div>';
};
$brand = trim((string)($siteSettings['company_name']??'')) ?: 'ILDRA';
$logo = trim((string)($siteSettings['ride_notes_email_header_image_url']??$siteSettings['sponsor_image_url']??''));
?>
<!doctype html><html><head><meta charset="utf-8"><title><?php echo h($pageTitle); ?></title><meta name="viewport" content="width=device-width,initial-scale=1"><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"><link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css"><style>body{background:#f7f8f1}.head,.actions{background:#fff;border-bottom:1px solid #dbe5d8}.head .in{min-height:76px;display:flex;justify-content:center;align-items:center;gap:1rem}.brand{font-size:1.65rem;font-weight:800;color:#146118}.logo{max-height:76px;max-width:150px;object-fit:contain}.actions .in{padding:.6rem 0;display:flex;flex-wrap:wrap;justify-content:flex-end;gap:.5rem}.card{border-radius:12px}.label{font-size:.76rem;color:#6c757d;text-transform:uppercase;font-weight:700}.main-img{width:100%;max-height:380px;object-fit:contain}.thumb{width:76px;height:58px;object-fit:cover}.print{background:#146118;color:#fff}@media print{.actions,.alert,.preview-edit-tools{display:none!important}.container{max-width:none!important;width:100%!important}}.rider-copy{overflow-wrap:anywhere}.rider-copy img{max-width:100%;height:auto}.ride-image-button{display:block;width:100%;border:0;padding:0;background:none;cursor:zoom-in}.main-img,.thumb{border-radius:8px}.rider-notes-footer h2{font-size:1.5rem}.rider-notes-footer h4{font-size:1.15rem}#ride-image-dialog{box-sizing:border-box;position:fixed;inset:0;width:100vw;height:100dvh;max-width:none;max-height:none;margin:0;border:0;border-radius:0;padding:5rem 5rem 2rem;background:rgba(2,12,4,.96);color:#fff;overflow:hidden}#ride-image-dialog[open]{display:flex;align-items:center;justify-content:center}#ride-image-dialog::backdrop{background:rgba(2,12,4,.96)}#ride-image-dialog figure{display:flex;flex-direction:column;align-items:center;gap:1rem;max-width:100%;max-height:100%;margin:0}#ride-image-dialog img{display:block;min-height:0;max-width:100%;max-height:calc(100dvh - 12rem);width:auto;height:auto;object-fit:contain;margin:auto}#ride-image-dialog figcaption{color:rgba(255,255,255,.82)!important;max-width:850px;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere}.image-dialog-actions{position:absolute;top:1rem;right:1rem;display:flex;gap:.5rem}.image-dialog-arrow{position:absolute;top:50%;transform:translateY(-50%);width:3.25rem;height:3.25rem;padding:0;border:0;border-radius:50%;background:rgba(255,255,255,.15);color:#fff;font-size:2rem;cursor:pointer}.image-dialog-arrow:focus-visible{outline:3px solid #fff;outline-offset:3px}#previous-ride-image{left:1rem}#next-ride-image{right:1rem}@media(max-width:767.98px){#ride-image-dialog{padding:5rem .75rem 5rem}#ride-image-dialog img{max-height:calc(100dvh - 15rem)}.image-dialog-arrow{top:auto;bottom:1rem;transform:none}#previous-ride-image{left:calc(50% - 4rem)}#next-ride-image{right:calc(50% - 4rem)}}@media print{body.printing-ride-image{margin:0!important;padding:0!important;background:#fff!important}body.printing-ride-image>*:not(#ride-image-dialog){display:none!important}body.printing-ride-image #ride-image-dialog{position:fixed;inset:0;display:block;box-sizing:border-box;width:100%;height:100%;max-width:none;max-height:none;margin:0;padding:0;border:0;border-radius:0;overflow:hidden;background:#fff}body.printing-ride-image .image-dialog-actions,body.printing-ride-image .image-dialog-navigation,body.printing-ride-image #ride-image-dialog figcaption{display:none!important}body.printing-ride-image #ride-image-dialog figure{position:absolute;inset:0;width:100%;height:100%;margin:0!important;padding:0}body.printing-ride-image #ride-image-dialog img{display:block;width:100%;height:100%;max-width:100%;max-height:100%;margin:0;object-fit:contain}#ride-image-dialog::backdrop{background:transparent}}
</style></head><body>
<header class="head"><div class="container in"><?php if($logo): ?><img class="logo" src="<?php echo h($logo); ?>"><?php endif; ?><div class="brand"><?php echo h($brand); ?></div></div></header><div class="actions"><div class="container in"><a class="btn btn-sm btn-outline-secondary" href="/" target="_blank">Website Home</a><button class="btn btn-sm print" onclick="window.print()">Print</button></div></div>
<main class="container py-4"><?php if(!$event): ?><h1 class="h3">Rider Notes unavailable</h1><?php else: ?><?php if($preview && ($notes['status'] ?? 'draft') !== 'published'): ?><div class="alert alert-warning">Admin preview — these Rider Notes are <?php echo h((string)($notes['status'] ?? 'draft')); ?>.</div><?php endif; ?><section class="card bg-white p-4 mb-4"><?php echo $previewEditLinks(['/admin/event_edit.php?id='.$eventId => 'Edit ride name, date, times & emergency number']); ?><div class="d-flex flex-column flex-md-row justify-content-between align-items-start gap-3 mb-4"><h1 class="h3 mb-0">Welcome to <?php echo h($event['title']); ?></h1><?php if($emergencyPhone !== ''): ?><div class="text-danger text-center text-md-end align-self-center align-self-md-start fw-bold flex-shrink-0"><div>Ride Emergency Number</div><a class="btn btn-danger fs-3 fw-bold mt-1 px-3 py-2" href="tel:<?php echo h(preg_replace('/[^0-9+]/', '', $emergencyPhone)); ?>"><?php echo h($emergencyPhone); ?></a></div><?php endif; ?></div><div class="row g-3"><div class="col-md-3"><div class="label">Ride Name</div><strong><?php echo h($event['title']); ?></strong></div><div class="col-md-3"><div class="label">Venue</div><strong><?php echo h($venue['name']??$event['venue']??'—'); ?><?php echo !empty($venue['postcode'])?' · '.h($venue['postcode']):''; ?></strong></div><div class="col-md-3"><div class="label">Date</div><strong><?php echo !empty($event['event_date']) ? h((new DateTimeImmutable((string)$event['event_date']))->format('jS M Y')) : '—'; ?></strong></div><div class="col-md-3"><div class="label">Start Times Between</div><strong><?php echo !empty($event['start_time']) ? h(date('g:i A', strtotime((string)$event['start_time']))) : 'TBC'; ?> - <?php echo !empty($event['end_time']) ? h(date('g:i A', strtotime((string)$event['end_time']))) : 'TBC'; ?></strong></div></div><hr><h2 class="h4 mb-3">Rider Information</h2><?php echo $previewEditLinks(['/admin/ride_notes.php?event_id='.$eventId.'#rider-information-editor' => 'Edit rider information text', '/admin/ride_notes.php?event_id='.$eventId.'#ride-images-editor' => 'Edit Rider Notes images']); ?><div class="row g-4 align-items-start"><div class="<?php echo $rideImages ? 'col-12 col-md-8' : 'col-12'; ?> rider-copy"><?php echo render_wysiwyg((string)($notes['ride_notes_html']??'')); ?></div><?php if($rideImages): ?><div class="col-12 col-md-4"><button type="button" class="ride-image-button" data-enlarge-image="<?php echo h(mediaBatchImageUrl($rideBatch,$rideImages[0],'original')); ?>" data-image-group="ride-map" data-image-caption="<?php echo h((string)($rideImages[0]['caption'] ?? '')); ?>" aria-label="Expand Rider Notes image"><img class="main-img" src="<?php echo h(mediaBatchImageUrl($rideBatch,$rideImages[0],'md')); ?>" alt="<?php echo h($rideImages[0]['alt_text'] ?: 'Rider Notes image'); ?>"></button><?php if(trim((string)($rideImages[0]['caption']??''))!==''): ?><div class="small text-muted mt-2"><?php echo h((string)$rideImages[0]['caption']); ?></div><?php endif; ?><div class="small text-muted mt-2">Click image to enlarge and print.</div></div><?php endif; ?></div><?php if(rideNotesPdfAttachment($notes)): ?><div class="mt-4"><a class="btn btn-outline-success" target="_blank" rel="noopener" href="<?php echo h(rideNotesPdfUrl((string)$notes['pdf_filename'])); ?>"><i class="fa-solid fa-file-pdf"></i> Download Rider Notes PDF</a></div><?php endif; ?></section>
<?php if($venue): ?><section class="card bg-white p-4 mb-4"><h2 class="h4">Venue</h2><?php echo $previewEditLinks(['/admin/venues.php?edit='.(int)$venue['id'] => 'Edit venue name, address, notes & directions', '/admin/venue_images.php?venue_id='.(int)$venue['id'] => 'Edit venue images']); ?><div class="row g-4"><?php if($venueImages): ?><div class="col-md-5"><button type="button" class="ride-image-button" data-enlarge-image="<?php echo h(mediaBatchImageUrl($venueBatch,$venueImages[0],'original')); ?>" data-image-group="venue" data-image-caption="<?php echo h((string)($venueImages[0]['caption'] ?? '')); ?>" aria-label="Expand venue image"><img class="main-img" src="<?php echo h(mediaBatchImageUrl($venueBatch,$venueImages[0],'md')); ?>" alt="<?php echo h($venueImages[0]['alt_text'] ?: 'Venue image'); ?>"></button><div class="small text-muted mt-2">Click image to enlarge and print.</div><?php if(count($venueImages)===1 && trim((string)($venueImages[0]['caption']??''))!==''): ?><div class="small text-muted mt-2"><?php echo h((string)$venueImages[0]['caption']); ?></div><?php endif; ?><?php foreach(array_slice($venueImages,1)as$image): ?><button type="button" class="border-0 bg-transparent p-0" data-enlarge-image="<?php echo h(mediaBatchImageUrl($venueBatch,$image,'original')); ?>" data-image-group="venue" data-image-caption="<?php echo h((string)($image['caption'] ?? '')); ?>" aria-label="Expand venue image"><img class="thumb m-1" src="<?php echo h(mediaBatchImageUrl($venueBatch,$image,'xs')); ?>" alt="<?php echo h($image['alt_text'] ?: 'Venue image'); ?>"></button><?php endforeach; ?></div><?php endif; ?><div class="<?php echo $venueImages?'col-md-7':'col-12'; ?>"><?php if(trim((string)($venue['address']??''))!=='' || trim((string)($venue['postcode']??''))!==''): ?><div class="mb-3"><div class="label">Address</div><?php echo nl2br(h(trim((string)($venue['address']??'')))); ?><?php if(trim((string)($venue['postcode']??''))!==''): ?><?php echo trim((string)($venue['address']??'')) !== '' ? ', ' : ''; ?><?php echo h(trim((string)$venue['postcode'])); ?><?php endif; ?></div><?php endif; ?><?php if(trim((string)($venue['notes']??''))!==''): ?><h3 class="h5">Venue Notes</h3><?php echo render_wysiwyg((string)$venue['notes']); ?><?php endif; ?><?php if(trim((string)($venue['directions']??''))!==''): ?><div class="mt-3"><h3 class="h5">Directions</h3><?php echo render_wysiwyg((string)$venue['directions']); ?></div><?php endif; ?></div></div><?php if(!empty($venue['what3words'])): ?><div class="mt-3"><span class="label">What3Words</span> <a href="https://what3words.com/<?php echo h(rawurlencode($venue['what3words'])); ?>" target="_blank" rel="noopener noreferrer"><?php echo h('///'.$venue['what3words']); ?></a></div><?php endif; ?><?php if(!empty($venue['google_url'])): ?><a class="btn btn-sm btn-outline-secondary mt-3" href="<?php echo h($venue['google_url']); ?>" target="_blank"><i class="fa-solid fa-map-location-dot"></i> View on Google Maps</a><?php endif; ?></section><?php endif; ?><?php if(trim((string)($siteSettings['ride_notes_footer_html']??''))!=='' || trim((string)($siteSettings['cancellation_policy_html']??''))!==''): ?><section class="card bg-white p-4 mb-4 rider-notes-footer"><?php echo $previewEditLinks(['/admin/settings.php?tab=ride_notes_email#ride_notes_footer_html' => 'Edit shared footer text (all rides)']); ?><?php echo render_wysiwyg((string)($siteSettings['ride_notes_footer_html']??'')); ?><?php if(trim((string)($siteSettings['cancellation_policy_html']??''))!==''): ?><?php echo $previewEditLinks(['/admin/settings.php?tab=events#cancellation_policy_html' => 'Edit shared Cancellation Policy']); ?><h4>Cancellation Policy</h4><?php echo render_wysiwyg((string)$siteSettings['cancellation_policy_html']); ?><?php endif; ?></section><?php endif; ?><?php if(trim((string)($notes['ctr_notes_html']??''))!==''): ?><section class="card bg-white p-4"><h2 class="h4">Competitive Riders</h2><?php echo $previewEditLinks(['/admin/ride_notes.php?event_id='.$eventId.'#competitive-riders-editor' => 'Edit competitive rider text']); ?><?php echo render_wysiwyg((string)$notes['ctr_notes_html']); ?></section><?php endif; ?><div class="card bg-white p-4 mt-4 text-center"><h2 class="h2 fw-bold text-success mb-0">Enjoy your ride</h2></div><?php endif; ?></main>
<?php if($event && ($rideImages || $venueImages)): ?>
<dialog id="ride-image-dialog" aria-label="Enlarged image"><div class="image-dialog-actions"><button type="button" id="print-ride-image" class="btn btn-success">Print Image</button> <button type="button" id="close-ride-image" class="btn btn-outline-light">Close</button></div><div class="image-dialog-navigation"><button type="button" id="previous-ride-image" class="image-dialog-arrow" aria-label="Previous image">&#8249;</button><button type="button" id="next-ride-image" class="image-dialog-arrow" aria-label="Next image">&#8250;</button></div><figure class="mb-0"><img alt="Enlarged image"><figcaption class="small text-center" hidden></figcaption></figure></dialog>
<script>
(() => {
    const dialog = document.getElementById('ride-image-dialog');
    const buttons = Array.from(document.querySelectorAll('[data-enlarge-image]'));
    const previous = document.getElementById('previous-ride-image');
    const next = document.getElementById('next-ride-image');
    const caption = dialog.querySelector('figcaption');
    let group = [], current = 0, opener = null, oldOverflow = '', touchStart = 0;
    function show(index) {
        current = (index + group.length) % group.length;
        const button = group[current];
        const image = dialog.querySelector('img');
        image.src = button.dataset.enlargeImage;
        image.alt = button.querySelector('img')?.alt || 'Enlarged image';
        caption.textContent = button.dataset.imageCaption || '';
        caption.hidden = !caption.textContent.trim();
        previous.parentElement.hidden = group.length < 2;
    }
    buttons.forEach(button => {
        button.addEventListener('click', () => {
            group = buttons.filter(candidate => candidate.dataset.imageGroup === button.dataset.imageGroup);
            opener = button;
            show(group.indexOf(button));
            oldOverflow = document.body.style.overflow;
            document.body.style.overflow = 'hidden';
            dialog.showModal();
            document.getElementById('close-ride-image').focus();
        });
    });
    previous.addEventListener('click', () => show(current - 1));
    next.addEventListener('click', () => show(current + 1));
    dialog.addEventListener('keydown', event => {
        if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
            event.preventDefault();
            show(current + (event.key === 'ArrowLeft' ? -1 : 1));
        }
    });
    dialog.addEventListener('touchstart', event => { touchStart = event.changedTouches[0].clientX; }, {passive:true});
    dialog.addEventListener('touchend', event => {
        const delta = event.changedTouches[0].clientX - touchStart;
        if (Math.abs(delta) > 45 && group.length > 1) show(current + (delta < 0 ? 1 : -1));
    }, {passive:true});
    dialog.addEventListener('close', () => {
        document.body.style.overflow = oldOverflow;
        dialog.querySelector('img').removeAttribute('src');
        if (opener) opener.focus();
    });
    document.getElementById('close-ride-image').addEventListener('click', () => dialog.close());
    let printPageStyle = null;
    const clearImagePrint = () => {
        document.body.classList.remove('printing-ride-image');
        if (printPageStyle) printPageStyle.remove();
        printPageStyle = null;
    };
    document.getElementById('print-ride-image').addEventListener('click', async () => {
        const image = dialog.querySelector('img');
        try { await image.decode(); } catch { return; }
        clearImagePrint();
        printPageStyle = document.createElement('style');
        const orientation = image.naturalWidth > image.naturalHeight ? 'landscape' : 'portrait';
        printPageStyle.textContent = '@page { size: ' + orientation + '; margin: 10mm; }';
        document.head.appendChild(printPageStyle);
        document.body.classList.add('printing-ride-image');
        window.print();
    });
    window.addEventListener('afterprint', clearImagePrint);
})();
</script>
<?php endif; ?>
<?php if ($preview && $event && riderNotesNeedsEmergencyWarning($pdo, $event)) require __DIR__.'/views/ride_notes_emergency_warning.php'; ?>
</body></html>
