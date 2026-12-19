<?php
declare(strict_types=1);

// Included by Settings only after the mail-settings permission check.
if (empty($canManageMailSettings)) { http_response_code(404); return; }
    ensureEmailTables($pdo);
    $emailSettings = getEmailSettings($pdo);
    $siteSettings = getSiteSettings($pdo);
    $testResult = null;

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['action'] ?? '') === 'save_settings') {
        $data = [
            'email_enabled' => isset($_POST['email_enabled']) ? '1' : '0',
            'email_test_redirect_enabled' => isset($_POST['email_test_redirect_enabled']) ? '1' : '0',
            'email_test_redirect_to' => trim((string)($_POST['email_test_redirect_to'] ?? '')),
            'email_subject_prefix' => trim((string)($_POST['email_subject_prefix'] ?? '')),
            'email_subject_suffix' => trim((string)($_POST['email_subject_suffix'] ?? '')),
            'email_from_name' => trim((string)($_POST['email_from_name'] ?? '')),
            'email_from_email' => trim((string)($_POST['email_from_email'] ?? '')),
            'email_reply_to' => trim((string)($_POST['email_reply_to'] ?? '')),
            'email_return_path' => trim((string)($_POST['email_return_path'] ?? '')),
            'email_manager_email' => trim((string)($_POST['email_manager_email'] ?? $emailSettings['email_manager_email'] ?? '')),
            'email_cc_default' => trim((string)($_POST['email_cc_default'] ?? '')),
            'email_bcc_default' => trim((string)($_POST['email_bcc_default'] ?? '')),
            'email_smtp_host' => trim((string)($_POST['email_smtp_host'] ?? '')),
            'email_smtp_port' => (string)((int)($_POST['email_smtp_port'] ?? 587)),
            'email_smtp_secure' => trim((string)($_POST['email_smtp_secure'] ?? 'tls')),
        ];
        $data['email_delivery_default'] = (string)($_POST['email_delivery_default'] ?? 'truska');
        $postedRoutes = $_POST['email_routes'] ?? [];
        $routes = [];
        if (is_array($postedRoutes)) {
            foreach ($postedRoutes as $kind => $system) {
                if ($system !== '') {
                    $routes[$kind] = $system;
                }
            }
        }
        $data['email_delivery_routes'] = json_encode((object)$routes);
        foreach (['email_ses_region', 'email_ses_from_email', 'email_ses_from_name'] as $key) {
            $data[$key] = trim((string)($_POST[$key] ?? ''));
        }
        if (adminAuditSettingsOperation($pdo, $currentUser, 'live_email', static fn() => array_intersect_key(getSiteSettings($pdo), $data), function () use ($pdo, $data, &$alerts) { return saveEmailSettings($pdo, $data, $alerts); })) {
            $_SESSION['flash_success'] = 'Email settings saved.';
            header('Location: '.campaign_navigation_with_return('settings.php?tab=email'));
            exit;
        }

        $emailSettings = array_merge($emailSettings, $data);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['action'] ?? '') === 'send_test') {
        $to = trim((string)($_POST['test_to'] ?? ''));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $alerts[] = ['type' => 'danger', 'fields' => ['test_to'], 'message' => 'Enter a valid test recipient email address.'];
        } else {
            $siteSettings = getSiteSettings($pdo);
            $testSettings = getEmailSettings($pdo);
            $testSystem = (string)($_POST['test_system'] ?? $testSettings['email_delivery_default'] ?? 'truska');
            if ($testSystem === 'ses') {
                $testSettings = emailSesSettings($testSettings);
            }

            $token = strtoupper(bin2hex(random_bytes(3)));
            $subject = subject_with_prefix($testSettings, 'Email test ' . $token);
            $now = date('d M Y H:i:s');

            $smtpHost = (string)($testSettings['email_smtp_host'] ?? '');
            $smtpPort = (string)($testSettings['email_smtp_port'] ?? '');
            $smtpSecure = (string)($testSettings['email_smtp_secure'] ?? '');
            $fromEmail = (string)($testSettings['email_from_email'] ?? '');
            $fromName = (string)($testSettings['email_from_name'] ?? '');
            $provider = strtolower((string)($testSettings['email_provider'] ?? 'php_mail'));
            $delivery = $provider === 'smtp'
                ? 'SMTP via ' . $smtpHost . ':' . $smtpPort . ' (' . $smtpSecure . ')'
                : 'PHP mail()';

            $htmlInner = '<h2 style="margin:0 0 8px;">ILDRA email test</h2>'
                . '<div style="color:#555;margin-bottom:14px;">Sent at ' . h($now) . '</div>'
                . '<div style="padding:12px;border:1px solid rgba(0,0,0,0.08);border-radius:12px;background:#fff;">'
                . '<div><strong>From:</strong> ' . h($fromName) . ' &lt;' . h($fromEmail) . '&gt;</div>'
                . '<div><strong>To:</strong> ' . h($to) . '</div>'
                . '<div><strong>Delivery:</strong> ' . h($delivery) . '</div>'
                . '</div>'
                . '<p style="color:#476146;margin-top:14px;">This test uses the site\'s current outbound email configuration and logs the result.</p>';
            $html = wrap_user_email_html($siteSettings, $testSettings, $htmlInner);

            $textInner = "ILDRA email test\n"
                . "Sent at {$now}\n"
                . "From: {$fromName} <{$fromEmail}>\n"
                . "To: {$to}\n"
                . "Delivery: {$delivery}"
                . "\n\n"
                . "This test uses the site's current outbound email configuration and logs the result.\n";
            $text = wrap_user_email_text($siteSettings, $testSettings, $textInner);

            $ok = send_logged_email($pdo, $to, $subject, $html, $text, [
                'type' => 'test',
                'delivery_system' => $testSystem,
                'token' => $token,
                'admin_user_id' => (int)($currentUser['id'] ?? 0),
                'admin_email' => (string)($currentUser['email'] ?? ''),
                'smtp_host' => $smtpHost,
                'smtp_port' => $smtpPort,
                'smtp_secure' => $smtpSecure,
            ]);

            $stmt = $pdo->prepare("SELECT id, status, error_message FROM email_log WHERE subject = :subject ORDER BY id DESC LIMIT 1");
            $stmt->execute([':subject' => $subject]);
            $row = $stmt->fetch() ?: null;

            $testResult = [
                'ok' => $ok,
                'subject' => $subject,
                'to' => $to,
                'log_id' => $row ? (int)($row['id'] ?? 0) : 0,
                'status' => $row ? (string)($row['status'] ?? '') : ($ok ? 'sent' : 'failed'),
                'error' => $row ? (string)($row['error_message'] ?? '') : '',
            ];
        }
    }

    // Keep field validation beside its control; general failures remain in the page alerts.
    $fieldErrors = [];
    foreach ($alerts as $index => $alert) {
        if (empty($alert['fields'])) continue;
        foreach ($alert['fields'] as $field) $fieldErrors[$field][] = $alert['message'];
        unset($alerts[$index]);
    }
    $fieldWarning = static function (string $field) use ($fieldErrors): string {
        if (empty($fieldErrors[$field])) return '';
        return '<div class="text-danger small fw-semibold mb-1" id="' . h($field) . '_error" role="alert">'
            . h(implode(' ', array_unique($fieldErrors[$field]))) . '</div>';
    };
    $fieldAttributes = static function (string $field) use ($fieldErrors): string {
        return empty($fieldErrors[$field]) ? '' : ' aria-invalid="true" aria-describedby="' . h($field) . '_error"';
    };

