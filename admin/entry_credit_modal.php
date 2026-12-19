<?php if ($canCreditEntry): ?>
<div class="modal fade" id="entryCreditModal" tabindex="-1" aria-labelledby="entryCreditTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><form method="post" class="modal-content">
        <?php echo csrf_input(); ?>
        <input type="hidden" name="action" value="credit_entry">
        <input type="hidden" name="item_id" id="entry-credit-id">
        <input type="hidden" name="credit_token" id="entry-credit-token">
        <div class="modal-header"><h5 class="modal-title" id="entryCreditTitle">Apply account credit</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body">
            <?php if ($entryCreditErrorId): foreach ($alerts as $creditAlert): ?>
                <div class="alert alert-danger" role="alert"><?php echo h((string)$creditAlert['message']); ?></div>
            <?php endforeach; endif; ?>
            <dl class="row">
                <dt class="col-sm-4">Ride</dt><dd class="col-sm-8"><?php echo h((string)$event['title']); ?></dd>
                <dt class="col-sm-4">Booking</dt><dd class="col-sm-8" id="entry-credit-booking"></dd>
                <dt class="col-sm-4">Credit account</dt><dd class="col-sm-8" id="entry-credit-account"></dd>
                <dt class="col-sm-4">Rider</dt><dd class="col-sm-8" id="entry-credit-rider"></dd>
                <dt class="col-sm-4">Entry price</dt><dd class="col-sm-8" id="entry-credit-price"></dd>
            </dl>
            <p class="small text-muted">This adds credit to the booking account for future purchases. The ride and booking reference are recorded with it. The entry stays active.</p>
            <div class="mb-3"><label class="form-label" for="entry-credit-amount">Credit amount (£) <span class="text-danger">*</span></label><input type="number" class="form-control" id="entry-credit-amount" name="credit_amount" min="0.01" step="0.01" required value="<?php echo $entryCreditErrorId ? h((string)($_POST['credit_amount']??'')) : ''; ?>"></div>
            <div><label class="form-label" for="entry-credit-reason">Reason / comment <span class="text-danger">*</span></label><textarea class="form-control" id="entry-credit-reason" name="credit_reason" rows="3" maxlength="255" required placeholder="e.g. £5 member-rate adjustment"><?php echo $entryCreditErrorId ? h((string)($_POST['credit_reason']??'')) : ''; ?></textarea></div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success">Apply Credit</button></div>
    </form></div>
</div>
<script>
(() => {
    const modal = document.getElementById('entryCreditModal');
    function fill(button) {
        document.getElementById('entry-credit-id').value = button.dataset.entryId;
        document.getElementById('entry-credit-token').value = button.dataset.creditToken;
        for (const [field,key] of [['booking','bookingRef'],['account','account'],['rider','rider'],['price','price']]) {
            document.getElementById('entry-credit-'+field).textContent = button.dataset[key] || '—';
        }
    }
    modal.addEventListener('show.bs.modal', event => {
        if (!event.relatedTarget) return;
        fill(event.relatedTarget);
        document.getElementById('entry-credit-amount').value = '';
        document.getElementById('entry-credit-reason').value = '';
    });
    <?php if ($entryCreditErrorId): ?>
    window.addEventListener('load', () => {
        const button = document.querySelector('[data-entry-credit][data-entry-id="<?php echo (int)$entryCreditErrorId; ?>"]');
        if (button) { fill(button); bootstrap.Modal.getOrCreateInstance(modal).show(); }
    });
    <?php endif; ?>
})();
</script>
<?php endif; ?>
