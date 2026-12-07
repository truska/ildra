<?php
// Shared by the page's main gallery and additional content sections.
$mainImage = $galleryImages[0];
$hasThumbnails = count($galleryImages) > 1;
$lightboxEnabled = !array_key_exists('lightbox_enabled', $mainImage) || !empty($mainImage['lightbox_enabled']);
$mainTag = $hasThumbnails || $lightboxEnabled ? 'button' : 'div';
?>
<<?php echo $mainTag; ?>
    <?php if ($mainTag === 'button'): ?>type="button"<?php if (!$lightboxEnabled): ?> disabled<?php endif; ?> aria-label="<?php echo $lightboxEnabled ? 'Enlarge image' : 'Page image'; ?>"<?php endif; ?>
    class="page-gallery-main<?php echo $lightboxEnabled ? '' : ' no-lightbox'; ?>"
    data-lightbox-enabled="<?php echo $lightboxEnabled ? '1' : '0'; ?>"
    data-lightbox-src="<?php echo h(mediaBatchImageUrl($galleryBatch, $mainImage, 'original')); ?>">
    <img src="<?php echo h(mediaBatchImageUrl($galleryBatch, $mainImage, 'md')); ?>" alt="<?php echo h($mainImage['alt_text'] ?: $mainImage['title'] ?: $galleryTitle); ?>" title="<?php echo h($mainImage['title'] ?: ''); ?>">
</<?php echo $mainTag; ?>>
<div class="page-gallery-caption"><?php echo h($mainImage['caption'] ?: ''); ?></div>
<?php if ($hasThumbnails): ?>
<div class="page-gallery-thumbs">
    <?php foreach ($galleryImages as $index => $image): ?>
    <button type="button" class="page-gallery-thumb <?php echo $index === 0 ? 'active' : ''; ?>"
        data-md="<?php echo h(mediaBatchImageUrl($galleryBatch, $image, 'md')); ?>"
        data-full="<?php echo h(mediaBatchImageUrl($galleryBatch, $image, 'original')); ?>"
        data-lightbox-enabled="<?php echo !array_key_exists('lightbox_enabled', $image) || !empty($image['lightbox_enabled']) ? '1' : '0'; ?>"
        data-alt="<?php echo h($image['alt_text'] ?: $image['title'] ?: $galleryTitle); ?>"
        data-title="<?php echo h($image['title'] ?: ''); ?>"
        data-caption="<?php echo h($image['caption'] ?: ''); ?>"
        aria-label="Select image <?php echo $index + 1; ?>">
        <img src="<?php echo h(mediaBatchImageUrl($galleryBatch, $image, 'xs')); ?>" alt="">
    </button>
    <?php endforeach; ?>
</div>
<?php endif; ?>
