<?php
if(!$pricingLocked||($event['form_profile']??'ride')!=='attendees')return;
$ticketErrors=[];foreach($alerts as $alert)if(isset($alert['field']))$ticketErrors[$alert['field']]=$alert['message'];
$ticketValue=static fn($field)=>is_scalar($_POST[$field]??null)?(string)$_POST[$field]:'';
$ticketError=static function($field)use($ticketErrors){if(isset($ticketErrors[$field]))echo '<div class="text-danger small mb-1" id="'.$field.'-error">'.h($ticketErrors[$field]).'</div>';};
$ticketAttrs=static fn($field)=>isset($ticketErrors[$field])?' aria-invalid="true" aria-describedby="'.$field.'-error"':'';
?>
<div class="section-card mt-4" id="add-attendee-ticket">
    <div class="section-title">Add a new ticket</div>
    <p class="small text-muted">Existing ticket IDs, prices and availability remain locked. This adds a new ticket only. Save it first, then assign its attendee menu in Entry Form above.</p>
    <form method="post" class="row g-3" id="add-attendee-ticket-form">
        <?php echo csrf_input(); ?><input type="hidden" name="action" value="add_attendee_ticket"><input type="hidden" name="event_id" value="<?php echo (int)$eventId; ?>"><input type="hidden" name="ticket_enabled" value="1">
        <div class="col-md-3"><label class="form-label" for="new-ticket-code">Ticket code</label><?php $ticketError('ticket_code'); ?><input class="form-control<?php echo isset($ticketErrors['ticket_code'])?' is-invalid':''; ?>"<?php echo $ticketAttrs('ticket_code'); ?> id="new-ticket-code" name="ticket_code" maxlength="32" required value="<?php echo h($ticketValue('ticket_code')); ?>" placeholder="CHILD"></div>
        <div class="col-md-6"><label class="form-label" for="new-ticket-name">Ticket name</label><?php $ticketError('ticket_name'); ?><input class="form-control<?php echo isset($ticketErrors['ticket_name'])?' is-invalid':''; ?>"<?php echo $ticketAttrs('ticket_name'); ?> id="new-ticket-name" name="ticket_name" maxlength="190" required value="<?php echo h($ticketValue('ticket_name')); ?>" placeholder="Child's Dinner"></div>
        <div class="col-md-3"><label class="form-label" for="new-ticket-price">Price (£)</label><?php $ticketError('ticket_price'); ?><input type="number" class="form-control<?php echo isset($ticketErrors['ticket_price'])?' is-invalid':''; ?>"<?php echo $ticketAttrs('ticket_price'); ?> id="new-ticket-price" name="ticket_price" min="0" max="99999999.99" step="0.01" required value="<?php echo h($ticketValue('ticket_price')); ?>"></div>
        <div><button class="btn btn-success" type="submit">Add ticket</button></div>
    </form>
</div>
