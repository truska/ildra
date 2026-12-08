<section class="attendee-report-section" aria-labelledby="attendee-report-heading">
<h2 id="attendee-report-heading" class="h5">Attendee choices</h2>
<p><?php echo (int)$report['attendee_count']; ?> attendees · Saved ticket and choices for each person.</p>
<div class="table-responsive"><table class="table table-sm align-middle" data-admin-table-static>
<thead><tr><th>Attendee</th><th>Ticket</th><th>Booking</th><?php if(!$print): ?><th>Booking contact</th><th>Attendee total</th><?php endif; ?><?php foreach($report['labels'] as $label): ?><th><?php echo h($label); ?></th><?php endforeach; ?><th>Dietary requirements</th></tr></thead>
<tbody><?php foreach($report['rows'] as $row): ?><tr>
<td><?php echo h($row['name']); ?></td><td><?php echo h($row['ticket']); ?><?php if(!$print&&$row['ticket_price']!==null): ?> — <?php echo h(format_price($row['ticket_price'])); ?><?php endif; ?></td><td><?php echo h($row['booking_ref']?:'—'); ?></td>
<?php if(!$print): ?><td><?php echo h($row['contact_name']); ?><br><?php echo h($row['contact_email']); ?></td><td><?php echo $row['total']!==null?h(format_price($row['total'])):'—'; ?></td><?php endif; ?>
<?php foreach($report['labels'] as $label): ?><td><?php echo h(implode(', ',$row['selections'][$label]??[])?:'—'); ?></td><?php endforeach; ?><td class="dietary-note"><?php echo h($row['dietary_requirements']?:'—'); ?></td></tr><?php endforeach; ?>
<?php if(!$report['rows']): ?><tr><td colspan="<?php echo count($report['labels'])+($print?4:6); ?>">No current attendee bookings for this event.</td></tr><?php endif; ?></tbody></table></div>
</section>
