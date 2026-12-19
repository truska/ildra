<?php
if (empty($canManageMailSettings)) { http_response_code(404); return; }
    $emailSettingsBackUrl=campaign_navigation_request_return()??'settings.php?tab=email';
    if(campaign_navigation_request_return()) echo render_back_navigation($emailSettingsBackUrl,campaign_navigation_back_label($emailSettingsBackUrl),'Email settings navigation');
?>
    <style>
        .panel-soft {
            background: rgba(255, 255, 255, 0.72);
            border: 1px solid rgba(0,0,0,0.06);
            border-radius: 14px;
        }
        .panel-title {
            font-weight: 800;
            letter-spacing: 0.01em;
            margin: 0;
        }
        .panel-subtitle {
            color: var(--text-muted);
            font-size: 0.92rem;
            margin: 0.25rem 0 0;
        }
        .help-row {
            color: var(--text-muted);
            font-size: 0.85rem;
            margin-top: 0.35rem;
        }
        .debug-kv {
            display: grid;
            grid-template-columns: 140px 1fr;
            gap: 8px 14px;
            font-size: 0.92rem;
        }
        .debug-kv .k { color: var(--text-muted); font-weight: 700; }
        .debug-kv .v { font-weight: 600; color: var(--text-main); }
    </style>
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h3 class="h5 fw-bold mb-0">Mail settings</h3>
        </div>

    </div>

    <div class="card-soft p-4">
        <form method="post" action="<?php echo h(campaign_navigation_with_return('settings.php?tab=email')); ?>" class="needs-validation" novalidate>
            <?php echo csrf_input(); ?>
            <input type="hidden" name="settings_section" value="email">
            <?php echo render_admin_settings_warning(); ?>
            <input type="hidden" name="action" value="save_settings">

            <div class="panel-soft p-3 p-lg-4 mb-3">
                <p class="panel-title">Testing redirect</p>
                <p class="panel-subtitle">Temporarily redirects all outgoing email to a single address.</p>

                <div class="row g-3 align-items-end mt-1">
                    <div class="col-12 col-lg-6">
                        <div class="form-check">
                            <input class="form-check-input<?php echo isset($fieldErrors['email_test_redirect_enabled']) ? ' is-invalid' : ''; ?>" type="checkbox" id="email_test_redirect_enabled"<?php echo $fieldAttributes('email_test_redirect_enabled'); ?> name="email_test_redirect_enabled" value="1" <?php echo ((string)($emailSettings['email_test_redirect_enabled'] ?? '0') === '1') ? 'checked' : ''; ?>>
                            <?php echo $fieldWarning('email_test_redirect_enabled'); ?>
                            <label class="form-check-label fw-semibold" for="email_test_redirect_enabled">Redirect all outgoing emails</label>
                        </div>
                        <div class="help-row">When enabled, CC/BCC are ignored and every message is delivered only to the address below.</div>
                    </div>
                    <div class="col-12 col-lg-6">
                        <?php echo $fieldWarning('email_test_redirect_to'); ?>
                        <label class="form-label fw-semibold" for="email_test_redirect_to">Redirect to</label>
                        <input class="form-control<?php echo isset($fieldErrors['email_test_redirect_to']) ? ' is-invalid' : ''; ?>" id="email_test_redirect_to"<?php echo $fieldAttributes('email_test_redirect_to'); ?> name="email_test_redirect_to" value="<?php echo h((string)($emailSettings['email_test_redirect_to'] ?? 'clients@truska.com')); ?>" placeholder="clients@truska.com">
                        <div class="help-row">Default: <code>clients@truska.com</code></div>
                    </div>
                </div>
            </div>

            <div class="panel-soft p-3 p-lg-4 mb-3">
                <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-2 mb-3">
                    <div>
                        <p class="panel-title">General</p>
                        <p class="panel-subtitle">Identity and subject formatting.</p>
                    </div>
                    <div class="form-check form-switch m-0">
                        <input class="form-check-input<?php echo isset($fieldErrors['email_enabled']) ? ' is-invalid' : ''; ?>" type="checkbox" role="switch" id="email_enabled"<?php echo $fieldAttributes('email_enabled'); ?> name="email_enabled" value="1" <?php echo ((string)($emailSettings['email_enabled'] ?? '0') === '1') ? 'checked' : ''; ?>>
                        <?php echo $fieldWarning('email_enabled'); ?>
                        <label class="form-check-label fw-semibold" for="email_enabled">Enable outbound email</label>
                    </div>
                </div>

                <div class="help-row">Choose Truska or Amazon SES below for each email type. Every send is logged.</div>

                <div class="row g-3 mt-2 align-items-end">
                    <div class="col-12 col-lg-3">
                        <?php echo $fieldWarning('email_subject_prefix'); ?>
                        <label class="form-label fw-semibold" for="email_subject_prefix">Subject prefix</label>
                        <input class="form-control<?php echo isset($fieldErrors['email_subject_prefix']) ? ' is-invalid' : ''; ?>" id="email_subject_prefix"<?php echo $fieldAttributes('email_subject_prefix'); ?> name="email_subject_prefix" value="<?php echo h((string)($emailSettings['email_subject_prefix'] ?? '')); ?>" placeholder="TEST">
                    </div>
                    <div class="col-12 col-lg-3">
                        <?php echo $fieldWarning('email_subject_suffix'); ?>
                        <label class="form-label fw-semibold" for="email_subject_suffix">Subject suffix</label>
                        <input class="form-control<?php echo isset($fieldErrors['email_subject_suffix']) ? ' is-invalid' : ''; ?>" id="email_subject_suffix"<?php echo $fieldAttributes('email_subject_suffix'); ?> name="email_subject_suffix" maxlength="120" value="<?php echo h((string)($emailSettings['email_subject_suffix'] ?? '')); ?>" placeholder="Optional">
                    </div>
                    <div class="col-12 col-lg-3">
                        <?php echo $fieldWarning('email_from_name'); ?>
                        <label class="form-label fw-semibold" for="email_from_name">From name</label>
                        <input class="form-control<?php echo isset($fieldErrors['email_from_name']) ? ' is-invalid' : ''; ?>" id="email_from_name"<?php echo $fieldAttributes('email_from_name'); ?> name="email_from_name" value="<?php echo h((string)($emailSettings['email_from_name'] ?? '')); ?>" placeholder="<?php echo h((string)($siteSettings['hero_title'] ?? defaultSiteSettings()['hero_title'])); ?>">
                    </div>
                    <div class="col-12 col-lg-3">
                        <?php echo $fieldWarning('email_from_email'); ?>
                        <label class="form-label fw-semibold" for="email_from_email">From email</label>
                        <input class="form-control<?php echo isset($fieldErrors['email_from_email']) ? ' is-invalid' : ''; ?>" id="email_from_email"<?php echo $fieldAttributes('email_from_email'); ?> name="email_from_email" value="<?php echo h((string)($emailSettings['email_from_email'] ?? '')); ?>" placeholder="no-reply@example.com">
                        <div class="help-row">Delivery identity used in the From header. This may be a no-reply SMTP address and is not shown in the email signature.</div>
                    </div>
                    <div class="col-12">
                        <div class="help-row">Example suffix: <code>- ILDRA</code> produces <code>Subject - ILDRA</code>. Prefix and suffix use your text without added brackets. Include any separator you want; leave either field blank to omit it.</div>
                    </div>
                </div>
            </div>

            <div class="panel-soft p-3 p-lg-4 mb-3">
                <p class="panel-title">Reply & routing</p>
                <p class="panel-subtitle">Optional reply handling and default CC/BCC.</p>

                <div class="row g-3 mt-1 align-items-end">
                    <div class="col-12 col-lg-6">
                        <?php echo $fieldWarning('email_reply_to'); ?>
                        <label class="form-label fw-semibold" for="email_reply_to">Reply-to / public contact email</label>
                        <input class="form-control<?php echo isset($fieldErrors['email_reply_to']) ? ' is-invalid' : ''; ?>" id="email_reply_to"<?php echo $fieldAttributes('email_reply_to'); ?> name="email_reply_to" value="<?php echo h((string)($emailSettings['email_reply_to'] ?? '')); ?>" placeholder="support@example.com">
                        <div class="help-row">Stored in <code>site_settings.email_reply_to</code>, used in the Reply-To header, and displayed in customer email signatures.</div>
                    </div>

                    <div class="col-12 col-lg-6">
                        <?php echo $fieldWarning('email_return_path'); ?>
                        <label class="form-label fw-semibold" for="email_return_path">Return-path (optional)</label>
                        <input class="form-control<?php echo isset($fieldErrors['email_return_path']) ? ' is-invalid' : ''; ?>" id="email_return_path"<?php echo $fieldAttributes('email_return_path'); ?> name="email_return_path" value="<?php echo h((string)($emailSettings['email_return_path'] ?? '')); ?>" placeholder="bounces@example.com">
                    </div>

                    <div class="col-12 col-lg-6">
                        <?php echo $fieldWarning('email_manager_email'); ?>
                        <label class="form-label fw-semibold" for="email_manager_email">Manager email (campaign completion)</label>
                        <input type="email" class="form-control<?php echo isset($fieldErrors['email_manager_email']) ? ' is-invalid' : ''; ?>" id="email_manager_email"<?php echo $fieldAttributes('email_manager_email'); ?> name="email_manager_email" value="<?php echo h((string)($emailSettings['email_manager_email']??'')); ?>">
                        <div class="form-text">One completion report per campaign, including onboarding. If blank, the legacy single Default CC address is used.</div>
                    </div>

                    <div class="col-12 col-lg-6">
                        <?php echo $fieldWarning('email_cc_default'); ?>
                        <label class="form-label fw-semibold" for="email_cc_default">Default CC (optional)</label>
                        <input class="form-control<?php echo isset($fieldErrors['email_cc_default']) ? ' is-invalid' : ''; ?>" id="email_cc_default"<?php echo $fieldAttributes('email_cc_default'); ?> name="email_cc_default" value="<?php echo h((string)($emailSettings['email_cc_default'] ?? '')); ?>" placeholder="cc1@example.com, cc2@example.com">
                    </div>

                    <div class="col-12 col-lg-6">
                        <?php echo $fieldWarning('email_bcc_default'); ?>
                        <label class="form-label fw-semibold" for="email_bcc_default">Default BCC (optional)</label>
                        <input class="form-control<?php echo isset($fieldErrors['email_bcc_default']) ? ' is-invalid' : ''; ?>" id="email_bcc_default"<?php echo $fieldAttributes('email_bcc_default'); ?> name="email_bcc_default" value="<?php echo h((string)($emailSettings['email_bcc_default'] ?? '')); ?>" placeholder="audit@example.com">
                    </div>
                </div>
            </div>

            <div class="panel-soft p-3 p-lg-4">
                <p class="panel-title">Truska SMTP delivery</p>
                <p class="panel-subtitle">Resolved SMTP settings used for outbound email when credentials are available.</p>

                <?php
                $smtpUserResolved = trim((string)($emailSettings['email_smtp_username'] ?? ''));
                $smtpPassResolved = (string)($emailSettings['email_smtp_password'] ?? '');
                $smtpCredsConfigured = $smtpUserResolved !== '' && $smtpPassResolved !== '';
                ?>

                <div class="row g-3 mt-1 align-items-end">
                    <div class="col-12 col-lg-6">
                        <?php echo $fieldWarning('email_smtp_host'); ?>
                        <label class="form-label fw-semibold" for="email_smtp_host">Host</label>
                        <input class="form-control<?php echo isset($fieldErrors['email_smtp_host']) ? ' is-invalid' : ''; ?>" id="email_smtp_host"<?php echo $fieldAttributes('email_smtp_host'); ?> name="email_smtp_host" value="<?php echo h((string)($emailSettings['email_smtp_host'] ?? '')); ?>" placeholder="smtp.truska.net">
                    </div>
                    <div class="col-6 col-lg-2">
                        <?php echo $fieldWarning('email_smtp_port'); ?>
                        <label class="form-label fw-semibold" for="email_smtp_port">Port</label>
                        <input class="form-control<?php echo isset($fieldErrors['email_smtp_port']) ? ' is-invalid' : ''; ?>" id="email_smtp_port"<?php echo $fieldAttributes('email_smtp_port'); ?> name="email_smtp_port" inputmode="numeric" value="<?php echo h((string)($emailSettings['email_smtp_port'] ?? '587')); ?>">
                    </div>
                    <div class="col-6 col-lg-4">
                        <?php echo $fieldWarning('email_smtp_secure'); ?>
                        <label class="form-label fw-semibold" for="email_smtp_secure">Security</label>
                        <select class="form-select<?php echo isset($fieldErrors['email_smtp_secure']) ? ' is-invalid' : ''; ?>" id="email_smtp_secure"<?php echo $fieldAttributes('email_smtp_secure'); ?> name="email_smtp_secure">
                            <?php
                            $secure = (string)($emailSettings['email_smtp_secure'] ?? 'tls');
                            foreach (['tls' => 'TLS (STARTTLS)', 'ssl' => 'SSL', 'none' => 'None'] as $val => $label) {
                                $sel = $secure === $val ? 'selected' : '';
                                echo '<option value="' . h($val) . '" ' . $sel . '>' . h($label) . '</option>';
                            }
                            ?>
                        </select>
                    </div>

                    <div class="col-12 col-lg-6">
                        <?php echo $fieldWarning('email_smtp_username'); ?>
                        <label class="form-label fw-semibold" for="email_smtp_username">Username</label>
                        <input class="form-control<?php echo isset($fieldErrors['email_smtp_username']) ? ' is-invalid' : ''; ?>" id="email_smtp_username"<?php echo $fieldAttributes('email_smtp_username'); ?> value="<?php echo h($smtpUserResolved); ?>" autocomplete="username" disabled>
                    </div>
                    <div class="col-12 col-lg-6">
                        <?php echo $fieldWarning('email_smtp_password'); ?>
                        <label class="form-label fw-semibold" for="email_smtp_password">Password</label>
                        <input class="form-control<?php echo isset($fieldErrors['email_smtp_password']) ? ' is-invalid' : ''; ?>" id="email_smtp_password"<?php echo $fieldAttributes('email_smtp_password'); ?> type="password" value="" placeholder="<?php echo $smtpCredsConfigured ? '(resolved from config or preferences.csv)' : '(not configured)'; ?>" autocomplete="current-password" disabled>
                    </div>
                    <div class="col-12">
                        <div class="help-row">SMTP host, port, security and credentials resolve from private server config when present. Database-stored SMTP secrets are ignored and are not written back.</div>
                    </div>
                </div>
            </div>

            <div class="panel-soft p-3 p-lg-4 mt-3">
                <p class="panel-title">Amazon SES delivery</p>
                <?php $sesSettings = emailSesSettings($emailSettings); ?>
                <p class="panel-subtitle">A second sending system with its own verified sender and SMTP credentials.</p>
                <div class="row g-3 mt-1">
                    <div class="col-12 col-lg-4">
                        <?php echo $fieldWarning('email_ses_region'); ?>
                        <label class="form-label fw-semibold" for="email_ses_region">AWS region</label>
                        <input class="form-control<?php echo isset($fieldErrors['email_ses_region']) ? ' is-invalid' : ''; ?>" id="email_ses_region"<?php echo $fieldAttributes('email_ses_region'); ?> name="email_ses_region" value="<?php echo h((string)$emailSettings['email_ses_region']); ?>" placeholder="eu-north-1">
                    </div>
                    <div class="col-12 col-lg-4">
                        <?php echo $fieldWarning('email_ses_from_email'); ?>
                        <label class="form-label fw-semibold" for="email_ses_from_email">Verified From email</label>
                        <input class="form-control<?php echo isset($fieldErrors['email_ses_from_email']) ? ' is-invalid' : ''; ?>" type="email" id="email_ses_from_email"<?php echo $fieldAttributes('email_ses_from_email'); ?> name="email_ses_from_email" value="<?php echo h((string)$emailSettings['email_ses_from_email']); ?>">
                    </div>
                    <div class="col-12 col-lg-4">
                        <?php echo $fieldWarning('email_ses_from_name'); ?>
                        <label class="form-label fw-semibold" for="email_ses_from_name">From name</label>
                        <input class="form-control<?php echo isset($fieldErrors['email_ses_from_name']) ? ' is-invalid' : ''; ?>" id="email_ses_from_name"<?php echo $fieldAttributes('email_ses_from_name'); ?> name="email_ses_from_name" value="<?php echo h((string)$emailSettings['email_ses_from_name']); ?>">
                    </div>
                </div>
                <div class="help-row mt-3">SMTP endpoint: <?php echo h($sesSettings['email_smtp_host']); ?>, port 587, STARTTLS.</div>
                <?php echo $fieldWarning('email_ses_credentials'); ?>
                <div id="email_ses_credentials" class="help-row<?php echo isset($fieldErrors['email_ses_credentials']) ? ' border border-danger rounded p-2' : ''; ?>">Private SMTP credentials: <strong><?php echo $sesSettings['email_smtp_username'] !== '' && $sesSettings['email_smtp_password'] !== '' ? 'Configured' : 'Not configured'; ?></strong>. Store SES SMTP username/password in the private server email configuration. These are SES SMTP credentials, separate from your AWS sign-in.</div>
                <div class="help-row">Verify the sender in this AWS region before sending. SES handles its own return path and bounces; the Truska bounce mailbox does not collect SES bounces.</div>
            </div>

            <div class="panel-soft p-3 p-lg-4 mt-3">
                <p class="panel-title">Delivery by email type</p>
                <p class="panel-subtitle">Save settings before testing. Types set to Default use the default system below. Existing emails continue through Truska until you change this.</p>
                <div class="row g-3 mt-1">
                    <div class="col-12 col-lg-6">
                        <?php echo $fieldWarning('email_delivery_default'); ?>
                        <label class="form-label fw-semibold" for="email_delivery_default">Default sending system</label>
                        <select class="form-select<?php echo isset($fieldErrors['email_delivery_default']) ? ' is-invalid' : ''; ?>" id="email_delivery_default"<?php echo $fieldAttributes('email_delivery_default'); ?> name="email_delivery_default">
                            <?php foreach (['truska' => 'Truska', 'ses' => 'Amazon SES'] as $value => $label): ?>
                                <option value="<?php echo h($value); ?>" <?php echo $emailSettings['email_delivery_default'] === $value ? 'selected' : ''; ?>><?php echo h($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php $deliveryRoutes = emailDeliveryRoutes($emailSettings); ?>
                    <?php foreach (emailDeliveryTypes() as $kind => $label): ?>
                        <div class="col-12 col-lg-6">
                            <?php echo $fieldWarning('route_' . $kind); ?>
                            <label class="form-label" for="route_<?php echo h($kind); ?>"><?php echo h($label); ?></label>
                            <select class="form-select<?php echo isset($fieldErrors['route_' . $kind]) ? ' is-invalid' : ''; ?>" id="route_<?php echo h($kind); ?>"<?php echo $fieldAttributes('route_' . $kind); ?> name="email_routes[<?php echo h($kind); ?>]">
                                <?php foreach (['' => 'Default', 'truska' => 'Truska', 'ses' => 'Amazon SES'] as $value => $systemLabel): ?>
                                    <option value="<?php echo h($value); ?>" <?php echo ($deliveryRoutes[$kind] ?? '') === $value ? 'selected' : ''; ?>><?php echo h($systemLabel); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="help-row mt-3">The testing redirect applies to both systems. Failed sends are logged against the selected system.</div>
            </div>

            <div class="panel-soft p-3 p-lg-4 mt-3">
                <p class="panel-title">Test email</p>
                <p class="panel-subtitle">Sends a test message through the selected system using saved settings and logs the result.</p>

                <div class="row g-3 align-items-end mt-1">
                    <div class="col-12 col-lg-6">
                        <?php echo $fieldWarning('test_to'); ?>
                        <label class="form-label fw-semibold" for="test_to">Send test to</label>
                        <input class="form-control<?php echo isset($fieldErrors['test_to']) ? ' is-invalid' : ''; ?>" id="test_to"<?php echo $fieldAttributes('test_to'); ?> name="test_to" value="<?php echo h((string)($_POST['test_to'] ?? 'clients@truska.com')); ?>" placeholder="you@example.com">
                        <div class="help-row">If SES is in sandbox mode, the recipient must be verified in SES.</div>
                    </div>
                    <div class="col-12 col-lg-3">
                        <?php echo $fieldWarning('test_system'); ?>
                        <label class="form-label fw-semibold" for="test_system">Sending system</label>
                        <select class="form-select<?php echo isset($fieldErrors['test_system']) ? ' is-invalid' : ''; ?>" id="test_system"<?php echo $fieldAttributes('test_system'); ?> name="test_system">
                            <?php $selectedTestSystem = (string)($_POST['test_system'] ?? $emailSettings['email_delivery_default'] ?? 'truska'); ?>
                            <?php foreach (['truska' => 'Truska', 'ses' => 'Amazon SES'] as $value => $label): ?>
                                <option value="<?php echo h($value); ?>" <?php echo $selectedTestSystem === $value ? 'selected' : ''; ?>><?php echo h($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 col-lg-3 d-flex justify-content-lg-end">
                        <button class="btn btn-outline-secondary" type="submit" name="action" value="send_test">Send Test Email</button>
                    </div>
                </div>

                <?php if ($testResult): ?>
                    <?php
                    $badgeClass = $testResult['status'] === 'sent' ? 'bg-secondary-subtle text-secondary' : 'bg-danger-subtle text-danger';
                    ?>
                    <div class="mt-3">
                        <div class="d-flex align-items-center gap-2 mb-2">
                            <span class="badge rounded-pill <?php echo h($badgeClass); ?>"><?php echo h($testResult['status']==='sent'?'Accepted by sending system':ucfirst($testResult['status'])); ?></span>
                            <div class="fw-semibold">Test result</div>
                            <?php if (!empty($testResult['log_id'])): ?>
                                <a class="small text-decoration-none" href="<?php echo h($adminBase); ?>/email_view.php?id=<?php echo (int)$testResult['log_id']; ?>&amp;return=settings.php%3Ftab%3Demail">View log</a>
                            <?php endif; ?>
                        </div>
                        <div class="debug-kv">
                            <div class="k">To</div><div class="v"><?php echo h((string)$testResult['to']); ?></div>
                            <div class="k">Subject</div><div class="v"><?php echo h((string)$testResult['subject']); ?></div>
                            <?php if (!empty($testResult['error'])): ?>
                                <div class="k">Error</div><div class="v"><?php echo h((string)$testResult['error']); ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>

            <div class="d-flex gap-2 mt-4">
                <button class="btn btn-success" type="submit" name="action" value="save_settings">Save Mail Settings</button>
                <a class="btn btn-outline-secondary" href="<?php echo h($emailSettingsBackUrl); ?>">Cancel</a>
            </div>
        </form>
    </div>
