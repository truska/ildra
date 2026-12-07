<?php
$eventLightboxEnabled = !array_key_exists('lightbox_enabled', $eventImage) || !empty($eventImage['lightbox_enabled']);
?>
<?php if ($eventLightboxEnabled): ?>
<button type="button" class="event-image" id="attendee-image-open" aria-label="Enlarge event image" style="border:0;padding:0;background:none;cursor:zoom-in">
<?php else: ?>
<div class="event-image">
<?php endif; ?>
    <img src="<?php echo h(mediaBatchImageUrl($eventImageBatch, $eventImage, 'lg')); ?>" alt="<?php echo h((string)($eventImage['alt_text'] ?: $eventImage['title'] ?: $event['title'])); ?>">
<?php if ($eventLightboxEnabled): ?></button><?php else: ?></div><?php endif; ?>
<?php if (!empty($eventImage['caption'])): ?><div class="text-muted small mb-3"><?php echo h((string)$eventImage['caption']); ?></div><?php endif; ?>
<?php if ($eventLightboxEnabled): ?>
<style>
.attendee-image-lightbox{position:fixed;inset:0;width:100vw;max-width:none;height:100dvh;max-height:none;margin:0;border:0;padding:4rem 1rem;background:rgba(0,0,0,.94);color:#fff}
.attendee-image-lightbox[open]{display:flex;align-items:center;justify-content:center}
.attendee-image-lightbox::backdrop{background:rgba(0,0,0,.94)}
.attendee-image-lightbox figure{margin:0;max-width:100%;max-height:100%;text-align:center;overflow:auto}
.attendee-image-lightbox img{display:block;max-width:100%;max-height:calc(100dvh - 12rem);width:auto;height:auto;object-fit:contain;margin:auto}
.attendee-image-lightbox figcaption{margin-top:.75rem;white-space:pre-wrap}
.attendee-image-lightbox-close{position:absolute;right:1rem;top:.5rem;border:0;background:none;color:#fff;font-size:2.5rem}
</style>
<dialog class="attendee-image-lightbox" id="attendee-image-lightbox" aria-label="Event image preview">
    <button type="button" class="attendee-image-lightbox-close" aria-label="Close">&times;</button>
    <figure><img data-src="<?php echo h(mediaBatchImageUrl($eventImageBatch, $eventImage, 'original')); ?>" alt="<?php echo h((string)($eventImage['alt_text'] ?: $eventImage['title'] ?: $event['title'])); ?>"><?php if (!empty($eventImage['caption'])): ?><figcaption><?php echo h((string)$eventImage['caption']); ?></figcaption><?php endif; ?></figure>
</dialog>
<script>
(function(){
    const trigger=document.getElementById('attendee-image-open'),box=document.getElementById('attendee-image-lightbox');
    let previousOverflow='';
    trigger.addEventListener('click',()=>{
        const image=box.querySelector('img');image.src=image.dataset.src;
        previousOverflow=document.body.style.overflow;
        box.showModal();document.body.style.overflow='hidden';
    });
    box.querySelector('button').addEventListener('click',()=>box.close());
    box.addEventListener('click',event=>{if(event.target===box)box.close();});
    box.addEventListener('close',()=>{document.body.style.overflow=previousOverflow;trigger.focus();});
})();
</script>
<?php endif; ?>
