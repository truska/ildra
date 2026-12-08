<?php
declare(strict_types=1);
require __DIR__ . '/_bootstrap.php';

$isAdmin = roleCanAccessAdmin((string)($currentUser['role'] ?? ''));
if (!$isAdmin) { header('Location: index.php'); exit; }
$eventId = max(0, (int)($_GET['event_id'] ?? 0));
$event = $eventId ? fetchEventById($pdo, $eventId) : null;
if ($event && !canAccessRideOrganiserEvent($currentUser, $event)) {
    http_response_code(403);
    exit('You do not have access to this event.');
}
if (!$event || ($event['form_profile'] ?? 'ride') !== 'attendees') { admin_layout_start('Attendee organiser list', 'events'); echo '<div class="alert alert-warning">Choose an attendee-profile event.</div>'; admin_layout_end(); exit; }

$stmt = $pdo->prepare("SELECT bi.*, b.booking_ref, b.created_at AS booking_created_at, b.contact_name, b.contact_email, b.contact_phone FROM booking_items bi LEFT JOIN bookings b ON b.new_id=bi.booking_id WHERE bi.event_id=:event_id AND COALESCE(bi.is_withdrawn,0)=0 ORDER BY b.created_at ASC, bi.id ASC");
$stmt->execute([':event_id'=>$eventId]);
$entries = array_map('hydrate_booking_item', $stmt->fetchAll() ?: []);
require_once __DIR__.'/../attendee_reports.php';
$report=attendee_report_data($entries);
$view=($_GET['view']??'names')==='totals'?'totals':'names';
$print=!empty($_GET['print']);
$both=$print&&($_GET['view']??'')==='both';
$baseReportUrl='attendee_report.php?event_id='.$eventId;
if($print): ?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><title><?php echo h($event['title']); ?> — attendee reports</title>
<style>@page{size:A4 landscape;margin:10mm}body{font:12px Arial,sans-serif;color:#111}h1{font-size:20px}h2{font-size:17px}table{width:100%;border-collapse:collapse;margin-bottom:18px}th,td{border:1px solid #777;padding:7px;vertical-align:top;text-align:left;overflow-wrap:anywhere}th{background:#eee}thead{display:table-header-group}tr{break-inside:avoid}.text-end{text-align:right}.dietary-note{white-space:pre-wrap}.actions{margin-bottom:18px}.report-page+.report-page{break-before:page}@media print{.actions{display:none}}</style></head><body>
<div class="actions"><button type="button" onclick="window.print()">Print / Save PDF</button> <button type="button" onclick="window.close()">Close</button></div>
<?php foreach($both?['totals','names']:[$view] as $printView): ?><div class="report-page"><h1><?php echo h($event['title']); ?></h1><p><?php echo h(admin_display_date($event['event_date']??null,'Date TBC')); ?></p><?php include __DIR__.'/../views/attendee_report_'.$printView.'.php'; ?></div><?php endforeach; ?>
</body></html><?php exit; endif;
admin_layout_start('Attendee reports','events');
?>
<style>.dietary-note{white-space:pre-wrap}.attendee-report-section td{overflow-wrap:anywhere}</style>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3"><div><div class="small text-muted"><?php echo h(admin_display_date($event['event_date']??null,'Date TBC')); ?></div><h5 class="mb-0"><?php echo h($event['title']); ?> — attendee reports</h5></div><div class="d-flex flex-wrap gap-2"><a class="btn btn-outline-primary" target="_blank" rel="noopener" href="<?php echo h($baseReportUrl); ?>&amp;view=<?php echo h($view); ?>&amp;print=1">Print this report</a><a class="btn btn-outline-primary" target="_blank" rel="noopener" href="<?php echo h($baseReportUrl); ?>&amp;view=both&amp;print=1">Print both reports</a><a class="btn btn-outline-secondary" href="event_entries.php?event_id=<?php echo $eventId; ?>">Back To Entries</a></div></div>
<nav aria-label="Attendee reports" data-table-navigation><ul class="nav nav-tabs mb-3"><?php foreach(['names'=>'Attendee choices','totals'=>'Choice totals'] as $key=>$label): ?><li class="nav-item"><a class="nav-link<?php echo $view===$key?' active':''; ?>" href="<?php echo h($baseReportUrl); ?>&amp;view=<?php echo h($key); ?>"<?php if($view===$key): ?> aria-current="page"<?php endif; ?>><?php echo h($label); ?></a></li><?php endforeach; ?></ul></nav>
<div class="card-soft p-3"><?php include __DIR__.'/../views/attendee_report_'.$view.'.php'; ?></div>
<?php admin_layout_end();
