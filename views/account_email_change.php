<?php
$emailChangePrompt = $_SESSION['account_email_change'] ?? null;
if ($emailChangePrompt && (($emailChangePrompt['user_id'] ?? 0) !== $userId || ($emailChangePrompt['expires'] ?? 0) < time())) {
    unset($_SESSION['account_email_change']);
    $emailChangePrompt = null;
}
?>
<?php if ($emailChangePrompt): ?>
<div class="modal fade" id="accountEmailChangeModal" tabindex="-1" aria-labelledby="accountEmailChangeTitle" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
        <form method="post">
            <?php echo csrf_input(); ?>
            <input type="hidden" name="action" value="email_change_followup">
            <input type="hidden" name="email_change_token" value="<?php echo h($emailChangePrompt['token']); ?>">
            <div class="modal-header"><h2 class="modal-title fs-5" id="accountEmailChangeTitle">Confirm email change</h2></div>
            <div class="modal-body">
                <?php if (($action ?? '') === 'email_change_followup'): ?>
                    <?php foreach (($alerts ?? []) as $emailChangeAlert): ?>
                        <div class="alert alert-danger" role="alert"><?php echo h((string)$emailChangeAlert['message']); ?></div>
                    <?php endforeach; ?>
                <?php endif; ?>
                <p>Change your <?php echo $emailChangePrompt['direction'] === 'people' ? 'login' : 'Person’s contact'; ?> email from <strong><?php echo h($emailChangePrompt['old']); ?></strong> to <strong><?php echo h($emailChangePrompt['new']); ?></strong>?</p>
                <p>No changes have been saved yet.</p>
                <?php if ($emailChangePrompt['rows']): ?>
                    <p>These <?php echo $emailChangePrompt['direction'] === 'people' ? 'People owned by your account also use' : 'login details also use'; ?> the old address. Select any you also want to update.</p>
                    <?php foreach ($emailChangePrompt['rows'] as $row): ?>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="email_change_ids[]" value="<?php echo (int)$row['id']; ?>" id="email-change-<?php echo (int)$row['id']; ?>" <?php echo in_array((string)$row['id'], (array)($_POST['email_change_ids'] ?? []), true) ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="email-change-<?php echo (int)$row['id']; ?>"><?php echo h(trim($row['first_name'].' '.$row['last_name'])); ?><?php echo $emailChangePrompt['direction'] === 'login' ? ' (website login)' : ''; ?></label>
                        </div>
                    <?php endforeach; ?>
                    <p class="small text-muted">Additional updates change only the email address. Notification preferences stay as they are.</p>
                <?php else: ?>
                    <p>No other matching <?php echo $emailChangePrompt['direction'] === 'people' ? 'People were found in your account' : 'editable login was found for your account'; ?>.</p>
                <?php endif; ?>
                <?php if ($emailChangePrompt['direction'] === 'people' || $emailChangePrompt['rows']): ?>
                    <label class="form-label" for="email-change-password">Current login password <span class="text-danger" aria-hidden="true">*</span></label>
                    <input class="form-control border-danger" type="password" id="email-change-password" name="current_password" autocomplete="current-password" aria-describedby="email-change-password-help">
                    <div class="form-text text-danger" id="email-change-password-help">Required when changing the login email.</div>
                <?php endif; ?>
            </div>
            <div class="modal-footer flex-wrap">
                <button class="btn btn-outline-secondary" name="email_change_choice" value="cancel" formnovalidate>Cancel — save nothing</button>
                <button class="btn btn-outline-success" name="email_change_choice" value="original"><?php echo $emailChangePrompt['direction'] === 'people' ? 'Save username change only' : 'Save person email change only'; ?></button>
                <?php if ($emailChangePrompt['rows']): ?>
                    <button class="btn btn-success" name="email_change_choice" value="selected"><?php echo $emailChangePrompt['direction'] === 'people' ? 'Save selected people only' : 'Save selected login update'; ?></button>
                    <button class="btn btn-success" name="email_change_choice" value="all">Update all</button>
                <?php endif; ?>
            </div>
        </form>
    </div></div>
</div>
<?php endif; ?>
