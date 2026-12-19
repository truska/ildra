<?php
if(!isset($campaign,$id,$pdo)){http_response_code(404);return;}
$deliveryCounts=campaignDeliveryReport($pdo,'campaign',(int)$id)['counts'];
?>
<div class="card-soft p-3 mt-3"><strong><?= h(campaignStatusLabel($campaign['status'])) ?></strong><p class="mb-2">Sent: <?= $deliveryCounts['sent'] ?> · Skipped: <?= $deliveryCounts['skipped'] ?> · Failed: <?= $deliveryCounts['failed'] ?> · Uncertain: <?= $deliveryCounts['uncertain'] ?> · Needs review: <?= $deliveryCounts['review'] ?></p><a class="btn btn-outline-secondary" href="campaign_delivery_report.php?kind=campaign&amp;id=<?= (int)$id ?>">Completion report / reviewed retries</a><?php if(!empty($campaign['last_error'])): ?><p class="text-danger mt-2 mb-0"><?= h($campaign['last_error']) ?></p><?php endif; ?></div>
