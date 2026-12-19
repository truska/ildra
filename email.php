<?php
declare(strict_types=1);

/**
 * Email subsystem (authenticated SMTP preferred, PHP mail retained only as a fallback).
 *
 * Goals:
 * - Centralised sending + logging (HTML + plain-text)
 * - Configurable via site_settings (key/value)
 * - Do not block checkout if sending fails (always log)
 */

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/cms.php';
require_once __DIR__ . '/email_delivery_status.php';

function email_private_config(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $cache = [];
    foreach ([__DIR__ . '/../private/email.php', __DIR__ . '/private/email.php'] as $path) {
        if (!file_exists($path)) {
            continue;
        }
        $cfg = require $path;
        if (is_array($cfg)) {
            $cache = $cfg;
        }
        break;
    }
    return $cache;
}

function email_current_environment(array $privateConfig): string
{
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
    if (PHP_SAPI === 'cli') {
        $host = strtolower((string)($privateConfig['cli_host'] ?? $host));
    }
    $host = preg_replace('/:\d+$/', '', $host) ?: '';
    $liveHosts = array_map('strtolower', (array)($privateConfig['live_hosts'] ?? []));
    if ($host !== '' && in_array($host, $liveHosts, true)) {
        return 'live';
    }
    return (string)($privateConfig['default_environment'] ?? 'dev');
}

function email_environment_config(): array
{
    $private = email_private_config();
    if (!$private) {
        return [];
    }
    $env = email_current_environment($private);
    $envs = is_array($private['environments'] ?? null) ? $private['environments'] : [];
    $base = $private;
    unset($base['environments']);
    $selected = is_array($envs[$env] ?? null) ? $envs[$env] : [];
    $selected['environment'] = $env;
    return array_replace_recursive($base, $selected);
}

function email_site_code(array $settings = []): string
{
    $code = strtolower(trim((string)($settings['site_code'] ?? '')));
    if ($code === '') {
        $code = strtolower(trim((string)(email_environment_config()['site_code'] ?? 'ildra')));
    }
    $code = preg_replace('/[^a-z0-9]+/', '', $code) ?: 'site';
    return substr($code, 0, 24);
}

function email_generate_bounce_token(string $siteCode): string
{
    return $siteCode . '-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(8));
}

function email_message_id(string $siteCode, string $domain): string
{
    $domain = strtolower(trim($domain));
    if ($domain === '' || !str_contains($domain, '.')) {
        $domain = 'witecanvas.com';
    }
    return sprintf('<%s.%s.%s@%s>', $siteCode, gmdate('YmdHis'), bin2hex(random_bytes(8)), $domain);
}

function email_bounce_sender(string $siteCode, string $token, array $settings): string
{
    $domain = strtolower(trim((string)($settings['bounce_domain'] ?? 'witecanvas.com')));
    return 'bounces+' . $siteCode . '-' . $token . '@' . $domain;
}

function email_safe_debug_error(?Throwable $e): string
{
    return $e ? $e->getMessage() : '';
}

function ensureEmailTables(PDO $pdo): void
{
    ensureSiteSettingsTable($pdo);

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS email_log (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            status VARCHAR(20) NOT NULL,
            provider VARCHAR(40) DEFAULT NULL,
            to_email TEXT NOT NULL,
            cc TEXT DEFAULT NULL,
            bcc TEXT DEFAULT NULL,
            subject TEXT NOT NULL,
            body_html LONGTEXT DEFAULT NULL,
            body_text LONGTEXT DEFAULT NULL,
            error_message TEXT DEFAULT NULL,
            meta_json LONGTEXT DEFAULT NULL,
            sent_at DATETIME DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX (status),
            INDEX (sent_at)
        ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
    ");

    ensureEmailDeliveryTables($pdo);

    // Seed default email settings (kept minimal; admin can override).
    $defaults = defaultEmailSettings();
    $stmt = $pdo->prepare("SELECT setting_value FROM site_settings WHERE setting_key = :k LIMIT 1");
    $ins = $pdo->prepare("REPLACE INTO site_settings (setting_key, setting_value, updated_at) VALUES (:k, :v, NOW())");
    foreach ($defaults as $k => $v) {
        $stmt->execute([':k' => $k]);
        $exists = $stmt->fetchColumn();
        if ($exists === false) {
            $ins->execute([':k' => $k, ':v' => (string)$v]);
        }
    }

    importLegacyEmailSettingsFromCsv($pdo);
}

function defaultEmailSettings(): array
{
    return [
        'email_enabled' => '0',
        'email_provider' => 'smtp', // smtp|php_mail
        'email_test_redirect_enabled' => '0',
        'email_test_redirect_to' => 'clients@truska.com',
        'email_subject_prefix' => 'TEST',
        'email_subject_suffix' => '',
        'email_from_name' => '',
        'email_from_email' => '',
        'email_reply_to' => '',
        'email_return_path' => '',
        'email_cc_default' => '',
        'email_manager_email' => '',
        'email_bcc_default' => '',
        'email_smtp_host' => '',
        'email_smtp_port' => '587',
        'email_smtp_secure' => 'tls', // tls|ssl|none
        'email_smtp_username' => '',
        'email_smtp_password' => '',
        'email_site_code' => 'ildra',
        'email_delivery_default' => 'truska',
        'email_delivery_routes' => '{}',
        'email_ses_region' => 'eu-north-1',
        'email_ses_from_email' => '',
        'email_ses_from_name' => '',
    ];
}

function legacyEmailCsvSettings(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $cache = [];
    $paths = [__DIR__ . '/../private/preferences.csv', __DIR__ . '/private/preferences.csv'];
    $file = null;
    foreach ($paths as $p) {
        if (file_exists($p)) {
            $file = $p;
            break;
        }
    }
    if (!$file) {
        return $cache;
    }

    if (($handle = fopen($file, 'r')) === false) {
        return $cache;
    }

    $header = fgetcsv($handle);
    if (!$header || !is_array($header)) {
        fclose($handle);
        return $cache;
    }
    $idx = array_flip($header);

    $map = [
        'prefEmailSendFrom' => 'email_from_email',
        'prefCompanyName' => 'email_from_name',
        'prefEmailSMTP' => 'email_smtp_host',
        'prefEmailSendPort' => 'email_smtp_port',
        'prefEmailSendSecurity' => 'email_smtp_secure',
        'prefEmailSendPassword' => 'email_smtp_password',
        'prefEmailBCC' => 'email_bcc_default',
        'prefManagerEmail' => 'email_cc_default',
        'prefEmail' => 'email_reply_to',
    ];

    while (($row = fgetcsv($handle)) !== false) {
        $name = isset($idx['name']) ? (string)$row[$idx['name']] : '';
        $value = isset($idx['value']) ? (string)$row[$idx['value']] : '';
        if ($name === '' || $value === '') {
            continue;
        }
        if (!isset($map[$name])) {
            continue;
        }
        $key = $map[$name];
        if ($key === 'email_smtp_secure') {
            $val = strtolower($value);
            if ($val === 'starttls') {
                $value = 'tls';
            } elseif ($val === 'ssl') {
                $value = 'ssl';
            } elseif ($val === 'tls') {
                $value = 'tls';
            } else {
                $value = 'tls';
            }
        }
        $cache[$key] = $value;
        if ($name === 'prefEmailSendFrom') {
            $cache['email_smtp_username'] = $value;
        }
    }
    fclose($handle);
    return $cache;
}

function legacyEmailCsvPath(): ?string
{
    foreach ([__DIR__ . '/../private/preferences.csv', __DIR__ . '/private/preferences.csv'] as $path) {
        if (file_exists($path)) {
            return $path;
        }
    }
    return null;
}
function importLegacyEmailSettingsFromCsv(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $csv = legacyEmailCsvSettings();
    if (!$csv) {
        return;
    }

    $existing = [];
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM site_settings WHERE setting_key LIKE 'email_%'");
    foreach (($stmt ? $stmt->fetchAll() : []) as $row) {
        $existing[(string)($row['setting_key'] ?? '')] = (string)($row['setting_value'] ?? '');
    }

    $updatableKeys = [
        'email_from_name',
        'email_from_email',
        'email_reply_to',
        'email_cc_default',
        'email_bcc_default',
        'email_smtp_host',
        'email_smtp_port',
        'email_smtp_secure',
    ];

    $save = $pdo->prepare("REPLACE INTO site_settings (setting_key, setting_value, updated_at) VALUES (:k, :v, NOW())");
    foreach ($updatableKeys as $key) {
        $current = trim((string)($existing[$key] ?? ''));
        $incoming = trim((string)($csv[$key] ?? ''));
        if ($incoming === '' || $current !== '') {
            continue;
        }
        $save->execute([':k' => $key, ':v' => $incoming]);
    }
}

function getEmailSettings(?PDO $pdo): array
{
    $settings = defaultEmailSettings();
    if (!$pdo) {
        return $settings;
    }

    ensureEmailTables($pdo);
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM site_settings WHERE setting_key LIKE 'email_%'");
    foreach (($stmt ? $stmt->fetchAll() : []) as $row) {
        $key = (string)($row['setting_key'] ?? '');
        if ($key === '') {
            continue;
        }
        $settings[$key] = (string)($row['setting_value'] ?? '');
    }

    $csv = legacyEmailCsvSettings();
    foreach (['email_from_name', 'email_from_email', 'email_reply_to', 'email_smtp_host', 'email_smtp_port', 'email_smtp_secure'] as $k) {
        if (
            trim((string)($settings[$k] ?? '')) === ''
            && isset($csv[$k])
            && trim((string)$csv[$k]) !== ''
        ) {
            $settings[$k] = (string)$csv[$k];
        }
    }

    $privateEmail = email_environment_config();
    $privateOutbound = is_array($privateEmail['outbound'] ?? null) ? $privateEmail['outbound'] : [];
    if ($privateOutbound) {
        $settings['email_enabled'] = '1';
        $settings['email_provider'] = 'smtp';
        $settings['email_from_name'] = trim((string)($privateOutbound['from_name'] ?? $settings['email_from_name'] ?? ''));
        $settings['email_from_email'] = trim((string)($privateOutbound['from_email'] ?? $privateOutbound['username'] ?? $settings['email_from_email'] ?? ''));
        // Reply-to is a public, site-managed contact address. Keep it separate
        // from private SMTP transport credentials and the no-reply From address.
        $settings['email_return_path'] = '';
        $settings['email_smtp_host'] = trim((string)($privateOutbound['host'] ?? ''));
        $settings['email_smtp_port'] = (string)((int)($privateOutbound['port'] ?? 587));
        $settings['email_smtp_secure'] = strtolower(trim((string)($privateOutbound['secure'] ?? 'tls')));
        $settings['email_smtp_username'] = trim((string)($privateOutbound['username'] ?? $settings['email_from_email'] ?? ''));
        $settings['email_smtp_password'] = (string)($privateOutbound['password'] ?? '');
        $settings['email_site_code'] = email_site_code($privateEmail);
        $settings['bounce_domain'] = trim((string)($privateEmail['bounce_domain'] ?? 'witecanvas.com'));
        $settings['email_config_environment'] = (string)($privateEmail['environment'] ?? 'dev');
    }

    $settings['email_enabled'] = ((string)($settings['email_enabled'] ?? '0')) === '1' ? '1' : '0';
    $settings['email_smtp_port'] = (string)((int)($settings['email_smtp_port'] ?? 587));

    $secure = strtolower((string)($settings['email_smtp_secure'] ?? 'tls'));
    if (!in_array($secure, ['tls', 'ssl', 'none'], true)) {
        $secure = 'tls';
    }
    $settings['email_smtp_secure'] = $secure;

    $provider = strtolower((string)($settings['email_provider'] ?? 'php_mail'));
    if (!in_array($provider, ['php_mail', 'smtp'], true)) {
        $provider = 'php_mail';
    }
    $settings['email_provider'] = $provider;

    $settings['email_test_redirect_enabled'] = ((string)($settings['email_test_redirect_enabled'] ?? '0')) === '1' ? '1' : '0';
    $settings['email_test_redirect_to'] = trim((string)($settings['email_test_redirect_to'] ?? ''));

    // Keep "From name" aligned with site hero title unless explicitly set.
    if (trim((string)($settings['email_from_name'] ?? '')) === '') {
        $siteSettings = getSiteSettings($pdo);
        $settings['email_from_name'] = trim((string)($siteSettings['hero_title'] ?? defaultSiteSettings()['hero_title']));
    }
    if (trim((string)($settings['email_reply_to'] ?? '')) === '' && !empty($settings['email_from_email'])) {
        $settings['email_reply_to'] = $settings['email_from_email'];
    }

    // SMTP credentials are resolved from private config first, then legacy constants/CSV.
    // They are never persisted back into the database, and DB-stored stale secrets are ignored.
    if (!$privateOutbound) {
        $constUser = defined('ILDRA_EMAIL_SMTP_USERNAME') ? trim((string)constant('ILDRA_EMAIL_SMTP_USERNAME')) : '';
        $constPass = defined('ILDRA_EMAIL_SMTP_PASSWORD') ? (string)constant('ILDRA_EMAIL_SMTP_PASSWORD') : '';
        $csvUser = trim((string)($csv['email_smtp_username'] ?? ($settings['email_from_email'] ?? '')));
        $csvPass = (string)($csv['email_smtp_password'] ?? '');
        $settings['email_smtp_username'] = $constUser !== '' ? $constUser : $csvUser;
        $settings['email_smtp_password'] = $constPass !== '' ? $constPass : $csvPass;
    }

    if ($csv && !$privateOutbound) {
        $hasCsvSmtp = trim((string)($settings['email_smtp_host'] ?? '')) !== ''
            && trim((string)($settings['email_smtp_username'] ?? '')) !== ''
            && (string)($settings['email_smtp_password'] ?? '') !== '';
        $settings['email_provider'] = $hasCsvSmtp ? 'smtp' : 'php_mail';
    }

    // Auto-enable if we have enough to attempt sending.
    if ($settings['email_enabled'] === '0'
        && $settings['email_provider'] === 'php_mail'
        && !empty($settings['email_from_email'])) {
        $settings['email_enabled'] = '1';
    }
    if ($settings['email_enabled'] === '0'
        && $settings['email_provider'] === 'smtp'
        && !empty($settings['email_from_email'])
        && !empty($settings['email_smtp_host'])
        && $settings['email_smtp_username'] !== ''
        && $settings['email_smtp_password'] !== '') {
        $settings['email_enabled'] = '1';
    }

    return $settings;
}

/** Stable message kinds used by transactional and campaign senders. */
function emailDeliveryTypes(): array
{
    return [
        'campaign_completion'=>'Campaign completion summaries',
        'password_reset' => 'Password resets',
        'magic_login' => 'Sign-in links',
        'booking_confirmation' => 'Purchase / booking confirmations',
        'entry_cancellation' => 'Entry cancellations',
        'late_entry_alert' => 'Late-entry alerts',
        'misc_payment_request' => 'Payment requests',
        'misc_payment_request_reminder' => 'Payment reminders',
        'coupon' => 'Coupons',
        'share_request' => 'Rider / horse sharing invitations',
        'external_recognition_verification' => 'External recognition verification',
        'legacy_balance_confirmation' => 'Opening balance confirmations',
        'campaign' => 'Campaign emails and event reminders',
        'campaign_test' => 'Campaign tests',
        'campaign_limited_test' => 'Campaign limited tests',
        'campaign_template_test' => 'Campaign template tests',
        'test' => 'Settings test emails',
    ];
}

function emailDeliveryRoutes(array $settings): array
{
    $routes = json_decode((string)($settings['email_delivery_routes'] ?? '{}'), true);
    return is_array($routes) ? $routes : [];
}

function emailDeliverySystem(array $settings, array $meta): string
{
    // Only the settings test can explicitly select a transport.
    if (($meta['type'] ?? '') === 'test' && isset($meta['delivery_system'])) {
        return (string)$meta['delivery_system'];
    }
    $kind = (string)($meta['kind'] ?? $meta['type'] ?? '');
    $routes = emailDeliveryRoutes($settings);
    return (string)($routes[$kind] ?? $settings['email_delivery_default'] ?? 'truska');
}

function emailSesSettings(array $settings): array
{
    $private = email_environment_config();
    $ses = is_array($private['ses'] ?? null) ? $private['ses'] : [];
    $region = trim((string)($ses['region'] ?? $settings['email_ses_region'] ?? 'eu-north-1'));
    $settings['email_provider'] = 'smtp';
    $settings['email_smtp_host'] = preg_match('/^[a-z]{2}(?:-[a-z]+)+-[0-9]+$/D', $region)
        ? 'email-smtp.' . $region . '.amazonaws.com' : '';
    $settings['email_smtp_port'] = '587';
    $settings['email_smtp_secure'] = 'tls';
    // Never borrow Truska/legacy credentials or sender identity for SES.
    $settings['email_smtp_username'] = trim((string)($ses['username'] ?? ''));
    $settings['email_smtp_password'] = (string)($ses['password'] ?? '');
    $settings['email_from_email'] = trim((string)($ses['from_email'] ?? $settings['email_ses_from_email'] ?? ''));
    $settings['email_from_name'] = trim((string)($ses['from_name'] ?? $settings['email_ses_from_name'] ?? ''));
    $settings['email_ses_configuration_set'] = trim((string)($ses['configuration_set'] ?? ''));
    return $settings;
}

function emailSesReady(array $settings): bool
{
    $ses = emailSesSettings($settings);
    return $ses['email_smtp_host'] !== ''
        && $ses['email_smtp_username'] !== '' && $ses['email_smtp_password'] !== ''
        && (bool)filter_var($ses['email_from_email'], FILTER_VALIDATE_EMAIL);
}

function emailDebugSnapshot(array $settings, array $meta = []): array
{
    $csv = legacyEmailCsvSettings();
    $csvPath = legacyEmailCsvPath();
    $constUser = defined('ILDRA_EMAIL_SMTP_USERNAME') ? trim((string) constant('ILDRA_EMAIL_SMTP_USERNAME')) : '';
    $constPass = defined('ILDRA_EMAIL_SMTP_PASSWORD') ? (string) constant('ILDRA_EMAIL_SMTP_PASSWORD') : '';
    $csvUser = trim((string) ($csv['email_smtp_username'] ?? ($settings['email_from_email'] ?? '')));
    $csvPass = (string) ($csv['email_smtp_password'] ?? '');

    $deliverySystem = (string)($meta['delivery_system'] ?? 'truska');
    $private = email_environment_config();
    $privateTransport = $deliverySystem === 'ses'
        ? (array)($private['ses'] ?? []) : (array)($private['outbound'] ?? []);
    $privateUser = trim((string)($privateTransport['username'] ?? ''));
    $privatePass = (string)($privateTransport['password'] ?? '');

    return [
        'delivery_system' => $deliverySystem,
        'resolved' => [
            'email_enabled' => (string) ($settings['email_enabled'] ?? '0'),
            'email_provider' => (string) ($settings['email_provider'] ?? ''),
            'email_from_name' => (string) ($settings['email_from_name'] ?? ''),
            'email_from_email' => (string) ($settings['email_from_email'] ?? ''),
            'email_reply_to' => (string) ($settings['email_reply_to'] ?? ''),
            'email_return_path' => (string) ($settings['email_return_path'] ?? ''),
            'email_site_code' => (string) ($settings['email_site_code'] ?? ''),
            'email_config_environment' => (string) ($settings['email_config_environment'] ?? ''),
            'email_cc_default' => (string) ($settings['email_cc_default'] ?? ''),
            'email_bcc_default' => (string) ($settings['email_bcc_default'] ?? ''),
            'email_smtp_host' => (string) ($settings['email_smtp_host'] ?? ''),
            'email_smtp_port' => (string) ($settings['email_smtp_port'] ?? ''),
            'email_smtp_secure' => (string) ($settings['email_smtp_secure'] ?? ''),
            'email_smtp_username' => (string) ($settings['email_smtp_username'] ?? ''),
            'email_smtp_password_present' => ((string) ($settings['email_smtp_password'] ?? '')) !== '',
            'email_test_redirect_enabled' => (string) ($settings['email_test_redirect_enabled'] ?? '0'),
            'email_test_redirect_to' => (string) ($settings['email_test_redirect_to'] ?? ''),
        ],
        'sources' => [
            'private_config_present' => (bool) email_environment_config(),
            'config_username_present' => $constUser !== '',
            'config_password_present' => $constPass !== '',
            'csv_path' => $csvPath,
            'csv_username_present' => $csvUser !== '',
            'csv_password_present' => $csvPass !== '',
            'csv_host_present' => trim((string) ($csv['email_smtp_host'] ?? '')) !== '',
            'resolved_username_source' => $privateUser !== '' ? 'private/email.php' : ($deliverySystem === 'ses' ? 'missing' : ($constUser !== '' ? 'config.php' : ($csvUser !== '' ? 'preferences.csv/email_from_email' : 'missing'))),
            'resolved_password_source' => $privatePass !== '' ? 'private/email.php' : ($deliverySystem === 'ses' ? 'missing' : ($constPass !== '' ? 'config.php' : ($csvPass !== '' ? 'preferences.csv' : 'missing'))),
            'resolved_host_source' => $deliverySystem === 'ses' ? 'SES region' : (!empty($privateTransport['host']) ? 'private/email.php' : (trim((string) ($settings['email_smtp_host'] ?? '')) !== ''
                ? (trim((string) ($csv['email_smtp_host'] ?? '')) !== '' ? 'site_settings_or_preferences.csv' : 'site_settings')
                : 'missing')),
        ],
        'message' => [
            'kind' => (string) ($meta['kind'] ?? $meta['type'] ?? ''),
        ],
    ];
}

function saveEmailSettings(?PDO $pdo, array $data, array &$alerts): bool
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return false;
    }

    ensureEmailTables($pdo);

    $merged = array_merge(getEmailSettings($pdo), $data);

    $enabled = isset($merged['email_enabled']) && (string)$merged['email_enabled'] === '1' ? '1' : '0';
    $provider = strtolower(trim((string)($merged['email_provider'] ?? 'php_mail')));
    $provider = in_array($provider, ['php_mail', 'smtp'], true) ? $provider : 'php_mail';

    $redirectEnabled = isset($merged['email_test_redirect_enabled']) && (string)$merged['email_test_redirect_enabled'] === '1' ? '1' : '0';
    $redirectTo = trim((string)($merged['email_test_redirect_to'] ?? ''));

    $smtpPort = (string)((int)($merged['email_smtp_port'] ?? 587));
    $smtpSecure = strtolower(trim((string)($merged['email_smtp_secure'] ?? 'tls')));
    $smtpSecure = in_array($smtpSecure, ['tls', 'ssl', 'none'], true) ? $smtpSecure : 'tls';

    $fromName = trim((string)($merged['email_from_name'] ?? ''));
    $fromEmail = trim((string)($merged['email_from_email'] ?? ''));
    $replyTo = trim((string)($merged['email_reply_to'] ?? ''));
    $returnPath = trim((string)($merged['email_return_path'] ?? ''));
    $cc = trim((string)($merged['email_cc_default'] ?? ''));
    $bcc = trim((string)($merged['email_bcc_default'] ?? ''));
    $prefix = trim((string)($merged['email_subject_prefix'] ?? ''));
    $suffix = trim((string)($merged['email_subject_suffix'] ?? ''));
    if (mb_strlen($suffix)>120 || preg_match('/[\r\n]/',$suffix)) {
        $alerts[] = ['type'=>'danger','fields'=>['email_subject_suffix'],'message'=>'Enter a subject suffix of up to 120 characters on one line.'];
    }

    $smtpHost = trim((string)($merged['email_smtp_host'] ?? ''));
    $smtpUser = trim((string)($merged['email_smtp_username'] ?? ''));
    $smtpPass = (string)($merged['email_smtp_password'] ?? '');

    // If enabled, enforce minimum viable config.
    if ($enabled === '1') {
        if ($fromEmail === '' || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            $alerts[] = ['type' => 'danger', 'fields' => ['email_from_email'], 'message' => 'From email is required and must be valid.'];
        }
        if ($redirectEnabled === '1' && ($redirectTo === '' || !filter_var($redirectTo, FILTER_VALIDATE_EMAIL))) {
            $alerts[] = ['type' => 'danger', 'fields' => ['email_test_redirect_to'], 'message' => 'Test redirect email must be a valid email address.'];
        }
        if ($provider === 'smtp' && $smtpHost === '') {
            $alerts[] = ['type' => 'danger', 'fields' => ['email_smtp_host'], 'message' => 'SMTP host is required when SMTP email is enabled.'];
        }
        if ($provider === 'smtp' && ($smtpUser === '' || $smtpPass === '')) {
            $alerts[] = ['type' => 'danger', 'fields' => ['email_smtp_username', 'email_smtp_password'], 'message' => 'SMTP credentials must be available from config.php or preferences.csv when SMTP email is enabled.'];
        }
        if ($replyTo !== '' && !filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
            $alerts[] = ['type' => 'danger', 'fields' => ['email_reply_to'], 'message' => 'Reply-to must be a valid email address.'];
        }
        if ($returnPath !== '' && !filter_var($returnPath, FILTER_VALIDATE_EMAIL)) {
            $alerts[] = ['type' => 'danger', 'fields' => ['email_return_path'], 'message' => 'Return-path must be a valid email address.'];
        }
    }

    $deliveryDefault = (string)($merged['email_delivery_default'] ?? 'truska');
    $routes = json_decode((string)($merged['email_delivery_routes'] ?? '{}'), true);
    if (!in_array($deliveryDefault, ['truska', 'ses'], true) || !is_array($routes)) {
        $alerts[] = ['type' => 'danger', 'fields' => ['email_delivery_default'], 'message' => 'Choose valid email delivery settings.'];
    } else {
        foreach ($routes as $kind => $system) {
            if (!array_key_exists($kind, emailDeliveryTypes()) || !in_array($system, ['truska', 'ses'], true)) {
                $alerts[] = ['type' => 'danger', 'fields' => ['route_' . $kind], 'message' => 'Choose a valid delivery system for each email type.'];
                break;
            }
        }
        if (($deliveryDefault === 'ses' || in_array('ses', $routes, true)) && !emailSesReady($merged)) {
            $alerts[] = ['type' => 'danger', 'fields' => ['email_ses_region', 'email_ses_from_email', 'email_ses_credentials'], 'message' => 'Configure the SES region, verified From address and private SMTP credentials before routing emails through Amazon SES.'];
        }
    }
    $sesRegion = trim((string)($merged['email_ses_region'] ?? 'eu-north-1'));
    $sesFrom = trim((string)($merged['email_ses_from_email'] ?? ''));
    if (!preg_match('/^[a-z]{2}(?:-[a-z]+)+-[0-9]+$/D', $sesRegion)) {
        $alerts[] = ['type' => 'danger', 'fields' => ['email_ses_region'], 'message' => 'Enter a valid SES region.'];
    }
    if ($sesFrom !== '' && !filter_var($sesFrom, FILTER_VALIDATE_EMAIL)) {
        $alerts[] = ['type' => 'danger', 'fields' => ['email_ses_from_email'], 'message' => 'Enter a valid SES From email address.'];
    }
    $manager=trim((string)($merged['email_manager_email']??''));
    if($manager!=='' && !filter_var($manager,FILTER_VALIDATE_EMAIL))$alerts[]=['type'=>'danger','fields'=>['email_manager_email'],'message'=>'Enter one valid Manager email address.'];
    if ($alerts) {
        return false;
    }

    $toSave = [
        'email_delivery_default' => $deliveryDefault,
        'email_delivery_routes' => json_encode((object)$routes),
        'email_ses_region' => $sesRegion,
        'email_ses_from_email' => $sesFrom,
        'email_ses_from_name' => trim((string)($merged['email_ses_from_name'] ?? '')),

        'email_enabled' => $enabled,
        'email_provider' => $provider,
        'email_test_redirect_enabled' => $redirectEnabled,
        'email_test_redirect_to' => $redirectTo,
        'email_subject_prefix' => $prefix,
        'email_subject_suffix' => $suffix,
        'email_from_name' => $fromName,
        'email_from_email' => $fromEmail,
        'email_reply_to' => $replyTo,
        'email_return_path' => $returnPath,
        'email_cc_default' => $cc,
        'email_manager_email' => $manager,
        'email_bcc_default' => $bcc,
        'email_smtp_host' => $smtpHost,
        'email_smtp_port' => $smtpPort,
        'email_smtp_secure' => $smtpSecure,
        // Never persist SMTP secrets in the DB.
        'email_smtp_username' => '',
        'email_smtp_password' => '',
        'email_site_code' => 'ildra',
    ];

    $stmt = $pdo->prepare("REPLACE INTO site_settings (setting_key, setting_value, updated_at) VALUES (:k, :v, NOW())");
    foreach ($toSave as $k => $v) {
        $stmt->execute([':k' => $k, ':v' => (string)$v]);
    }

    return true;
}

function logEmail(PDO $pdo, array $row): int
{
    ensureEmailTables($pdo);
    $stmt = $pdo->prepare("
        INSERT INTO email_log (status, provider, to_email, cc, bcc, subject, body_html, body_text, error_message, meta_json, sent_at)
        VALUES (:status, :provider, :to_email, :cc, :bcc, :subject, :body_html, :body_text, :error_message, :meta_json, :sent_at)
    ");
    $stmt->execute([
        ':status' => (string)($row['status'] ?? 'failed'),
        ':provider' => $row['provider'] ?? null,
        ':to_email' => (string)($row['to_email'] ?? ''),
        ':cc' => $row['cc'] ?? null,
        ':bcc' => $row['bcc'] ?? null,
        ':subject' => (string)($row['subject'] ?? ''),
        ':body_html' => $row['body_html'] ?? null,
        ':body_text' => $row['body_text'] ?? null,
        ':error_message' => $row['error_message'] ?? null,
        ':meta_json' => $row['meta_json'] ?? null,
        ':sent_at' => $row['sent_at'] ?? null,
    ]);
    return (int)$pdo->lastInsertId();
}

function updateEmailLog(PDO $pdo, int $id, array $row): void
{
    if ($id <= 0) {
        return;
    }
    ensureEmailTables($pdo);
    $sets = [];
    $params = [':id' => $id];
    foreach (['status', 'provider', 'to_email', 'cc', 'bcc', 'subject', 'body_html', 'body_text', 'error_message', 'meta_json', 'sent_at'] as $col) {
        if (!array_key_exists($col, $row)) {
            continue;
        }
        $sets[] = $col . ' = :' . $col;
        $params[':' . $col] = $row[$col];
    }
    if (!$sets) {
        return;
    }
    $stmt = $pdo->prepare('UPDATE email_log SET ' . implode(', ', $sets) . ' WHERE id = :id');
    $stmt->execute($params);
}

function markEmailLogBounced(PDO $pdo, int $id, array $bounceMeta, string $reason): void
{
    if ($id <= 0) {
        return;
    }
    ensureEmailTables($pdo);
    $stmt = $pdo->prepare('SELECT meta_json FROM email_log WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $existing = $stmt->fetchColumn();
    $meta = [];
    if (is_string($existing) && $existing !== '') {
        $decoded = json_decode($existing, true);
        if (is_array($decoded)) {
            $meta = $decoded;
        }
    }
    $meta['bounce'] = $bounceMeta;
    updateEmailLog($pdo, $id, [
        'status' => 'bounced',
        'error_message' => $reason,
        'meta_json' => json_encode($meta, JSON_UNESCAPED_SLASHES),
    ]);
}

function findEmailLogByBounceToken(PDO $pdo, string $siteCode, string $token): ?array
{
    ensureEmailTables($pdo);
    $like = '%' . $token . '%';
    $stmt = $pdo->prepare("SELECT * FROM email_log WHERE meta_json LIKE :token ORDER BY id DESC LIMIT 1");
    $stmt->execute([':token' => $like]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }
    $meta = json_decode((string)($row['meta_json'] ?? ''), true);
    if (!is_array($meta)) {
        return null;
    }
    $metaSite = strtolower((string)($meta['site_code'] ?? ''));
    $metaToken = (string)($meta['bounce_token'] ?? '');
    if ($metaToken !== $token || ($siteCode !== '' && $metaSite !== strtolower($siteCode))) {
        return null;
    }
    return $row;
}

function parseEmailList(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '') {
        return [];
    }
    $parts = preg_split('/[;,\\n]+/', $raw) ?: [];
    $out = [];
    foreach ($parts as $p) {
        $e = trim($p);
        if ($e === '') {
            continue;
        }
        $out[] = $e;
    }
    return array_values(array_unique($out));
}

function buildMimeMessage(string $subject, string $fromName, string $fromEmail, string $toEmail, array $ccEmails, array $replyToEmails, string $htmlBody, string $textBody, string $returnPath = '', array $extraHeaders = [], array $attachments = []): array
{
    $boundary = 'b_' . bin2hex(random_bytes(12));
    $mixedBoundary = 'm_' . bin2hex(random_bytes(12));
    $validAttachments = [];
    foreach ($attachments as $attachment) {
        $path = (string)($attachment['path'] ?? '');
        if ($path !== '' && is_file($path) && is_readable($path)) $validAttachments[] = $attachment;
    }
    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';

    $fromHeader = $fromName !== ''
        ? '=?UTF-8?B?' . base64_encode($fromName) . "?= <{$fromEmail}>"
        : $fromEmail;

    $headers = [];
    $headers[] = "From: {$fromHeader}";
    $headers[] = "To: {$toEmail}";
    if ($ccEmails) {
        $headers[] = 'Cc: ' . implode(', ', $ccEmails);
    }
    if ($replyToEmails) {
        $headers[] = 'Reply-To: ' . implode(', ', $replyToEmails);
    }
    // Return-Path is typically set by the SMTP envelope sender; keep header for debugging only.
    if ($returnPath !== '') {
        $headers[] = "Return-Path: {$returnPath}";
    }
    foreach ($extraHeaders as $name => $value) {
        $name = trim((string)$name);
        $value = trim((string)$value);
        if ($name === '' || $value === '' || preg_match('/[\r\n:]/', $name) || preg_match('/[\r\n]/', $value)) {
            continue;
        }
        $headers[] = $name . ': ' . $value;
    }
    $headers[] = 'MIME-Version: 1.0';
    $headers[] = $validAttachments ? "Content-Type: multipart/mixed; boundary=\"{$mixedBoundary}\"" : "Content-Type: multipart/alternative; boundary=\"{$boundary}\"";

    $bodyLines = [];
    $bodyLines[] = "This is a multi-part message in MIME format.";
    $bodyLines[] = "";
    if ($validAttachments) {
        $bodyLines[] = "--{$mixedBoundary}";
        $bodyLines[] = "Content-Type: multipart/alternative; boundary=\"{$boundary}\"";
        $bodyLines[] = "";
    }

    // text/plain
    $bodyLines[] = "--{$boundary}";
    $bodyLines[] = "Content-Type: text/plain; charset=UTF-8";
    $bodyLines[] = "Content-Transfer-Encoding: 8bit";
    $bodyLines[] = "";
    $bodyLines[] = $textBody;
    $bodyLines[] = "";

    // text/html
    $bodyLines[] = "--{$boundary}";
    $bodyLines[] = "Content-Type: text/html; charset=UTF-8";
    $bodyLines[] = "Content-Transfer-Encoding: base64";
    $bodyLines[] = "";
    $bodyLines[] = rtrim(chunk_split(base64_encode($htmlBody), 76, "\r\n"));
    $bodyLines[] = "";

    $bodyLines[] = "--{$boundary}--";
    $bodyLines[] = "";
    if ($validAttachments) {
        foreach ($validAttachments as $attachment) {
            $filename = basename((string)($attachment['filename'] ?? 'attachment.pdf'));
            $filename = preg_replace('/[\r\n\"]/','', $filename) ?: 'attachment.pdf';
            $mime = trim((string)($attachment['mime_type'] ?? 'application/octet-stream')) ?: 'application/octet-stream';
            $contents = @file_get_contents((string)$attachment['path']);
            if ($contents === false) continue;
            $bodyLines[] = "--{$mixedBoundary}";
            $bodyLines[] = "Content-Type: {$mime}; name=\"{$filename}\"";
            $bodyLines[] = 'Content-Transfer-Encoding: base64';
            $contentId = trim((string)($attachment['content_id'] ?? ''));
            if ($contentId !== '') {
                $contentId = preg_replace('/[^a-zA-Z0-9._-]/', '', $contentId);
                $bodyLines[] = "Content-ID: <{$contentId}>";
                $bodyLines[] = "Content-Disposition: inline; filename=\"{$filename}\"";
            } else {
                $bodyLines[] = "Content-Disposition: attachment; filename=\"{$filename}\"";
            }
            $bodyLines[] = '';
            $bodyLines[] = chunk_split(base64_encode($contents), 76, "\r\n");
        }
        $bodyLines[] = "--{$mixedBoundary}--";
        $bodyLines[] = '';
    }

    return [
        'subject' => $encodedSubject,
        'headers' => implode("\r\n", $headers),
        'body' => implode("\r\n", $bodyLines),
    ];
}

function smtp_read_line($fp): string
{
    $line = '';
    while (!feof($fp)) {
        $chunk = fgets($fp, 515);
        if ($chunk === false) {
            break;
        }
        $line .= $chunk;
        // multi-line responses have hyphen after status code
        if (preg_match('/^\\d{3} /', $chunk)) {
            break;
        }
    }
    return $line;
}

function smtp_expect_ok(string $response, array $okCodes, string $context): void
{
    $code = (int)substr($response, 0, 3);
    if (!in_array($code, $okCodes, true)) {
        throw new \EmailTransportRejected("SMTP error during {$context}: {$response}",in_array($context,['RCPT TO','DATA end'],true)?'recipient':'campaign');
    }
}

function smtp_send_command($fp, string $cmd, array $okCodes, string $context): string
{
    fwrite($fp, $cmd . "\r\n");
    $resp = smtp_read_line($fp);
    smtp_expect_ok($resp, $okCodes, $context);
    return $resp;
}

function smtp_send_mail(array $settings, string $fromEmail, string $fromName, string $toEmail, array $ccEmails, array $bccEmails, string $subject, string $htmlBody, string $textBody, string $envelopeFrom, array $extraHeaders = [], array $attachments = []): array
{
    $host = (string)($settings['email_smtp_host'] ?? '');
    $port = (int)($settings['email_smtp_port'] ?? 587);
    $secure = (string)($settings['email_smtp_secure'] ?? 'tls'); // tls|ssl|none
    $username = (string)($settings['email_smtp_username'] ?? '');
    $password = (string)($settings['email_smtp_password'] ?? '');

    $transport = $secure === 'ssl' ? 'ssl' : 'tcp';
    $fp = @stream_socket_client("{$transport}://{$host}:{$port}", $errno, $errstr, 15, STREAM_CLIENT_CONNECT);
    if (!$fp) {
        throw new \EmailTransportRejected("SMTP connection failed: {$errstr} ({$errno})",'campaign');
    }
    stream_set_timeout($fp, 15);

    try {
    $greeting = smtp_read_line($fp);
    smtp_expect_ok($greeting, [220], 'connect');

    $clientHost = 'localhost';
    $ehlo = smtp_send_command($fp, "EHLO {$clientHost}", [250], 'EHLO');

    if ($secure === 'tls' && stripos($ehlo, 'STARTTLS') === false) {
        throw new \EmailTransportRejected('SMTP server does not offer required STARTTLS.','campaign');
    }
    if ($secure === 'tls') {
        smtp_send_command($fp, "STARTTLS", [220], 'STARTTLS');
        $ok = @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        if ($ok !== true) {
            throw new \EmailTransportRejected('SMTP STARTTLS failed.','campaign');
        }
        smtp_send_command($fp, "EHLO {$clientHost}", [250], 'EHLO (post-STARTTLS)');
    }

    if ($username !== '' && $password !== '') {
        smtp_send_command($fp, "AUTH LOGIN", [334], 'AUTH LOGIN');
        smtp_send_command($fp, base64_encode($username), [334], 'AUTH USER');
        smtp_send_command($fp, base64_encode($password), [235], 'AUTH PASS');
    }

    $returnPath = $envelopeFrom;

    smtp_send_command($fp, "MAIL FROM:<{$envelopeFrom}>", [250], 'MAIL FROM');

    $recipients = array_merge([$toEmail], $ccEmails, $bccEmails);
    $recipients = array_values(array_unique(array_filter(array_map('trim', $recipients), static fn($v) => $v !== '')));
    foreach ($recipients as $rcpt) {
        try { smtp_send_command($fp, "RCPT TO:<{$rcpt}>", [250, 251], 'RCPT TO'); }
        catch (\EmailTransportRejected $e) { if($rcpt!==$toEmail)$e->scope='campaign'; throw $e; }
    }

    smtp_send_command($fp, "DATA", [354], 'DATA');

    $replyTo = trim((string)($settings['email_reply_to'] ?? ''));
    $replyToEmails = $replyTo !== '' ? parseEmailList($replyTo) : [];
    $mime = buildMimeMessage($subject, $fromName, $fromEmail, $toEmail, $ccEmails, $replyToEmails, $htmlBody, $textBody, $returnPath, $extraHeaders, $attachments);

    $data = $mime['headers'] . "\r\n" .
        "Subject: " . $mime['subject'] . "\r\n" .
        "\r\n" .
        $mime['body'];

    // Dot-stuff lines beginning with a dot.
    $data = preg_replace('/\\r\\n\\./', "\r\n..", $data);
    fwrite($fp, $data . "\r\n.\r\n");
    $resp = smtp_read_line($fp);
    if(!str_ends_with($resp,"\n") || !preg_match('/^(?:250|[45][0-9]{2})(?:[ -]|$)/',trim($resp)))throw new EmailSubmissionUnconfirmed('The connection ended before the final SMTP acceptance response. The message may have been accepted; check delivery feedback before resending.');
    smtp_expect_ok($resp, [250], 'DATA end');

    // DATA was accepted. A later QUIT disconnect must not falsely report a failed send.
    stream_set_timeout($fp, 2);
    try { smtp_send_command($fp, "QUIT", [221], 'QUIT'); } catch (Throwable $ignored) {}
    return emailDeliverySmtpReceipt($resp);
    } finally { if (is_resource($fp)) fclose($fp); }
}

function php_mail_send(array $settings, string $fromEmail, string $fromName, string $toEmail, array $ccEmails, array $bccEmails, string $subject, string $htmlBody, string $textBody, string $envelopeFrom, array $extraHeaders = [], array $attachments = []): void
{
    $replyTo = trim((string)($settings['email_reply_to'] ?? ''));
    $returnPath = $envelopeFrom;
    $replyToEmails = $replyTo !== '' ? parseEmailList($replyTo) : [];
    $mime = buildMimeMessage($subject, $fromName, $fromEmail, $toEmail, $ccEmails, $replyToEmails, $htmlBody, $textBody, $returnPath, $extraHeaders, $attachments);

    $params = '';
    if ($envelopeFrom !== '' && filter_var($envelopeFrom, FILTER_VALIDATE_EMAIL)) {
        $params = '-f ' . $envelopeFrom;
    }

    $ok = $params !== ''
        ? @mail($toEmail, $mime['subject'], $mime['body'], $mime['headers'], $params)
        : @mail($toEmail, $mime['subject'], $mime['body'], $mime['headers']);

    if (!$ok) {
        throw new \EmailTransportRejected('PHP mail() failed.','campaign');
    }
}

/**
 * Sends and logs an email. Never throws.
 */
function send_logged_email(?PDO $pdo, string $toEmail, string $subject, string $htmlBody, string $textBody, array $meta = [], array $attachments = [], array $additionalCc = [], ?array &$deliveryResult = null): bool
{
    $deliveryResult=['status'=>'failed','scope'=>'campaign','reason'=>'Delivery configuration changed or is unavailable.','email_log_id'=>null];
    if (!$pdo) {
        return false;
    }
    ensureEmailTables($pdo);
    $settings = getEmailSettings($pdo);
    $subject = email_subject_suffix($settings, $subject);
    // Migration test batches pin the reviewed redirect to this exact delivery settings snapshot.
    if (isset($meta['required_test_redirect']) && (($settings['email_test_redirect_enabled']??'0')!=='1'
        || trim((string)($settings['email_test_redirect_to']??''))!==(string)$meta['required_test_redirect'])) return false;
    // Pin both redirected rehearsals and direct rollout sends to the reviewed mode.
    if (array_key_exists('required_migration_redirect',$meta)) {
        $redirectEnabled=($settings['email_test_redirect_enabled']??'0')==='1';
        $required=(string)$meta['required_migration_redirect'];
        if ($required==='' ? $redirectEnabled : (!$redirectEnabled || trim((string)($settings['email_test_redirect_to']??''))!==$required)) return false;
    }
    $deliverySystem = emailDeliverySystem($settings, $meta);
    if ($deliverySystem === 'ses') {
        $settings = emailSesSettings($settings);
    }
    $meta['delivery_system'] = $deliverySystem;
    if (str_contains($htmlBody, 'cid:ildra-email-footer')) {
        $footerPath = __DIR__ . '/filestore/images/logos/ildra-email-footer.png';
        $alreadyAttached = false;
        foreach ($attachments as $attachment) {
            if (($attachment['content_id'] ?? '') === 'ildra-email-footer') {
                $alreadyAttached = true;
                break;
            }
        }
        if (!$alreadyAttached && is_readable($footerPath)) {
            $attachments[] = [
                'path' => $footerPath,
                'filename' => 'ildra-email-footer.png',
                'mime_type' => 'image/png',
                'content_id' => 'ildra-email-footer',
            ];
        }
    }
    $enabled = ((string)($settings['email_enabled'] ?? '0')) === '1';
    $provider = (string)($settings['email_provider'] ?? 'smtp');

    $ccEmails = array_values(array_unique(array_merge(parseEmailList((string)($settings['email_cc_default'] ?? '')), $additionalCc)));
    $bccEmails = parseEmailList((string)($settings['email_bcc_default'] ?? ''));
    if (!empty($meta['suppress_default_copies'])) { $ccEmails=[]; $bccEmails=[]; }
    $fromName = (string)($settings['email_from_name'] ?? '');
    $fromEmail = (string)($settings['email_from_email'] ?? '');

    // Optional: redirect all outgoing mail to a single address (testing).
    // This is designed to prevent accidental delivery to real recipients in staging/sandbox.
    $redirectEnabled = ((string)($settings['email_test_redirect_enabled'] ?? '0')) === '1';
    $redirectTo = trim((string)($settings['email_test_redirect_to'] ?? ''));
    if ($redirectEnabled && $redirectTo !== '' && filter_var($redirectTo, FILTER_VALIDATE_EMAIL)) {
        $originalTo = $toEmail;
        $originalCc = $ccEmails;
        $originalBcc = $bccEmails;

        $toEmail = $redirectTo;
        $ccEmails = [];
        $bccEmails = [];

        $meta['email_test_redirect'] = [
            'enabled' => true,
            'to' => $redirectTo,
            'original_to' => $originalTo,
            'original_cc' => $originalCc,
            'original_bcc' => $originalBcc,
        ];

        $bannerHtml = '<div style="margin:0 0 14px;padding:10px 12px;border-radius:10px;background:#fff7e6;border:1px solid rgba(0,0,0,0.06);">'
            . '<div style="font-weight:700;color:#7a4a00;">Testing redirect enabled</div>'
            . '<div style="color:#7a4a00;font-size:13px;line-height:1.4;">Original recipient: ' . h($originalTo) . '</div>'
            . '</div>';
        $htmlBody = $bannerHtml . $htmlBody;

        $textBody = "TESTING REDIRECT ENABLED\n"
            . "Original recipient: {$originalTo}\n\n"
            . $textBody;
    }

    $siteCode = email_site_code(['site_code' => (string)($settings['email_site_code'] ?? '')]);
    $bounceToken = substr(email_generate_bounce_token($siteCode), strlen($siteCode) + 1);
    $envelopeFrom = $deliverySystem === 'ses'
        ? $fromEmail : email_bounce_sender($siteCode, $bounceToken, $settings);
    $messageId = email_message_id($siteCode, (string)($settings['bounce_domain'] ?? 'witecanvas.com'));

    $meta['provider'] = $provider;
    $meta['smtp_host'] = (string)($settings['email_smtp_host'] ?? '');
    $meta['smtp_port'] = (string)($settings['email_smtp_port'] ?? '');
    $meta['smtp_secure'] = (string)($settings['email_smtp_secure'] ?? '');
    $meta['message_id'] = $messageId;
    $meta['site_code'] = $siteCode;
    $meta['bounce_token'] = $bounceToken;
    $meta['envelope_sender'] = $envelopeFrom;
    $meta['attachments'] = array_values(array_filter(array_map(static fn($a) => basename((string)($a['filename'] ?? '')), $attachments)));
    $meta['delivery_debug'] = emailDebugSnapshot($settings, $meta);

    $logRow = [
        'status' => 'queued',
        'provider' => $deliverySystem === 'ses' ? 'ses_smtp' : $provider,
        'to_email' => $toEmail,
        'cc' => $ccEmails ? implode(', ', $ccEmails) : null,
        'bcc' => $bccEmails ? implode(', ', $bccEmails) : null,
        'subject' => $subject,
        'body_html' => $htmlBody,
        'body_text' => $textBody,
        'error_message' => null,
        'meta_json' => $meta ? json_encode($meta) : null,
        'sent_at' => null,
    ];

    $logId = logEmail($pdo, $logRow);
    $meta['log_id'] = $logId;
    $deliveryResult['email_log_id']=$logId;
    $logRow['meta_json'] = json_encode($meta, JSON_UNESCAPED_SLASHES);
    updateEmailLog($pdo, $logId, ['meta_json' => $logRow['meta_json']]);

    if (!$enabled) {
        $deliveryResult['reason']='Email sending is disabled.';
        $logRow['status'] = 'failed';
        $logRow['error_message'] = 'Email disabled.';
        updateEmailLog($pdo, $logId, $logRow);
        return false;
    }

    $deliveryStarted=hrtime(true);$transportEntered=false;
    try {
        if (!in_array($deliverySystem, ['truska', 'ses'], true)) {
            throw new RuntimeException('Unknown email delivery system.');
        }
        if ($deliverySystem === 'ses' && !emailSesReady($settings)) {
            throw new RuntimeException('Amazon SES is not configured: verified sender and private SMTP credentials are required.');
        }
        if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            throw new \EmailTransportRejected('Recipient email is not valid.');
        }
        if ($fromEmail === '' || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('From email is not configured.');
        }

        $extraHeaders = [
            'Message-ID' => $messageId,
            'X-CMS-Bounce-Token' => $bounceToken,
            'X-CMS-Site' => $siteCode,
            'X-CMS-Log-ID' => (string)$logId,
        ];

        if ($deliverySystem === 'ses') {
            $configurationSet=(string)($settings['email_ses_configuration_set']??'');
            if($configurationSet!=='' && !preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$configurationSet))throw new RuntimeException('Invalid SES configuration set name.');
            if($configurationSet!=='')$extraHeaders['X-SES-CONFIGURATION-SET']=$configurationSet;
            $extraHeaders['X-SES-MESSAGE-TAGS']='cms_log_id='.$logId.', cms_site='.$siteCode.', cms_token='.$bounceToken;
        }
        $receipt=[];$transportEntered=true;
        if ($provider === 'smtp') {
            $receipt=smtp_send_mail($settings, $fromEmail, $fromName, $toEmail, $ccEmails, $bccEmails, $subject, $htmlBody, $textBody, $envelopeFrom, $extraHeaders, $attachments);
        } else {
            php_mail_send($settings, $fromEmail, $fromName, $toEmail, $ccEmails, $bccEmails, $subject, $htmlBody, $textBody, $envelopeFrom, $extraHeaders, $attachments);
        }

        $meta['delivery_duration_ms']=(int)round((hrtime(true)-$deliveryStarted)/1e6);
        $meta['provider_message_id']=$receipt['message_id']??null;
        $meta['smtp_response']=$receipt['response']??null;
        $logRow['meta_json']=json_encode($meta,JSON_UNESCAPED_SLASHES);
        try { emailDeliveryRecordTransport($pdo,$logId,is_array($receipt)?$receipt:[],$meta['delivery_duration_ms']); }
        catch(Throwable $trackingError){error_log('Email delivery transport receipt could not be recorded for log #'.$logId);}
        $logRow['status'] = 'sent';
        $logRow['sent_at'] = date('Y-m-d H:i:s');
        updateEmailLog($pdo, $logId, $logRow);
        $deliveryResult=['status'=>'sent','scope'=>'recipient','reason'=>'Accepted by transport.','email_log_id'=>$logId];
        return true;
    } catch (Throwable $e) {
        $meta['delivery_duration_ms']=(int)round((hrtime(true)-$deliveryStarted)/1e6);
        $meta['submission_uncertain']=$e instanceof \EmailSubmissionUnconfirmed || ($transportEntered && !$e instanceof \EmailTransportRejected);
        $meta['failure_scope']=$e instanceof \EmailTransportRejected ? $e->scope : ($transportEntered?'recipient':'campaign');
        $deliveryResult=['status'=>$meta['submission_uncertain']?'uncertain':'failed','scope'=>$meta['failure_scope'],'reason'=>$e->getMessage(),'email_log_id'=>$logId];
        $meta['smtp_error'] = email_safe_debug_error($e);
        $logRow['status'] = 'failed';
        $logRow['error_message'] = $e->getMessage();
        $logRow['meta_json'] = json_encode($meta, JSON_UNESCAPED_SLASHES);
        updateEmailLog($pdo, $logId, $logRow);
        return false;
    }
}

/** Apply at rendering and again at the common sender, without duplicating the configured suffix. */
function email_subject_suffix(array $settings, string $subject): string
{
    $suffix = trim((string)($settings['email_subject_suffix'] ?? ''));
    if ($suffix === '') return $subject;
    $suffix = preg_replace('/[\r\n]+/', ' ', $suffix);
    $ending = ' ' . $suffix;
    return str_ends_with($subject, $ending) ? $subject : $subject . $ending;
}

function subject_with_prefix(array $settings, string $subject): string
{
    $prefix = trim((string)($settings['email_subject_prefix'] ?? ''));
    return email_subject_suffix($settings, $prefix === '' ? $subject : $prefix . ' ' . $subject);
}

function email_brand_name(array $siteSettings, array $emailSettings): string
{
    $fromName = trim((string)($emailSettings['email_from_name'] ?? ''));
    if ($fromName !== '') {
        return $fromName;
    }
    return trim((string)($siteSettings['hero_title'] ?? defaultSiteSettings()['hero_title']));
}

function email_brand_logo_url(array $siteSettings): string
{
    return trim((string)($siteSettings['sponsor_image_url'] ?? ''));
}

function email_public_asset_url(string $path, array $siteSettings = []): string
{
    $path = '/' . ltrim($path, '/');
    $config = email_environment_config();
    $host = PHP_SAPI === 'cli'
        ? trim((string)($config['cli_host'] ?? ''))
        : trim((string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
    // Development receives HTTP on :28085 but exposes HTTPS publicly on :28086.
    // Keep the public HTTPS port in emails; live hosts do not carry a port.
    if (preg_match('/^(.*):28085$/', $host, $matches)) {
        $host = $matches[1] . ':28086';
    }

    if ($host === '' || !preg_match('/^[a-z0-9.-]+(?::\d+)?$/i', $host)) {
        $websiteUrl = trim((string)($siteSettings['company_website_url'] ?? ''));
        $host = (string)(parse_url($websiteUrl, PHP_URL_HOST) ?: '');
    }
    if ($host === '') {
        return $path;
    }

    $forwardedProto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    $scheme = in_array($forwardedProto, ['http', 'https'], true)
        ? $forwardedProto
        : 'https';
    return $scheme . '://' . $host . $path;
}

function email_cta_button_html(string $url, string $label): string
{
    return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate;"><tr><td bgcolor="#146118" style="padding:13px 20px;background:#146118;border:0;border-radius:6px;text-align:center;"><a href="' . h($url) . '" target="_blank" style="display:inline-block;color:#ffffff !important;text-decoration:none;font-weight:700;font-size:14px;line-height:20px;text-align:center;">' . h($label) . '</a></td></tr></table>';
}

function email_signature_html(array $siteSettings, array $emailSettings): string
{
    $brandName = trim((string)($siteSettings['hero_title'] ?? defaultSiteSettings()['hero_title']));
    $logoPath = __DIR__ . '/filestore/images/logos/ildra-email-footer.png';
    $websiteUrl = rtrim(email_public_asset_url('/', $siteSettings), '/');
    $contactEmail = trim((string)($siteSettings['company_contact_email'] ?? ''));

    $contactLines = '';
    if ($websiteUrl !== '') {
        $contactLines .= '<div style="margin-top:6px;color:#476146;font-size:13px;">Web: <a href="' . h($websiteUrl) . '" style="color:#146118;">' . h($websiteUrl) . '</a></div>';
    }
    if ($contactEmail !== '') {
        $contactLines .= '<div style="margin-top:4px;color:#476146;font-size:13px;">Email: <a href="mailto:' . h($contactEmail) . '" style="color:#146118;">' . h($contactEmail) . '</a></div>';
    }

    $logoHtml = '';
    if (is_readable($logoPath)) {
        $logoHtml = '<div style="margin-top:18px;"><img src="cid:ildra-email-footer" width="600" height="115" alt="' . h($brandName) . '" style="display:block;width:100%;max-width:600px;height:auto;border:0;"></div>';
    }

    return '<div style="margin-top:24px;padding-top:18px;border-top:1px solid rgba(20,97,24,0.12);background:#ffffff;">'
        . '<div style="font-weight:800;font-size:14px;color:#0c2a12;">' . h($brandName) . '</div>'
        . $contactLines
        . $logoHtml
        . '</div>';
}

function email_signature_text(array $siteSettings, array $emailSettings): string
{
    $brandName = trim((string)($siteSettings['hero_title'] ?? defaultSiteSettings()['hero_title']));
    $websiteUrl = rtrim(email_public_asset_url('/', $siteSettings), '/');
    $contactEmail = trim((string)($siteSettings['company_contact_email'] ?? ''));

    $lines = [$brandName];
    if ($websiteUrl !== '') {
        $lines[] = 'Web: ' . $websiteUrl;
    }
    if ($contactEmail !== '') {
        $lines[] = 'Email: ' . $contactEmail;
    }
    return implode("\n", $lines);
}

function wrap_user_email_html(array $siteSettings, array $emailSettings, string $innerHtml, string $afterSignatureHtml = ''): string
{
    return '<!doctype html><html><body style="margin:0;background:#ffffff;font-family:Arial,Helvetica,sans-serif;color:#0c2a12;">'
        . '<div style="max-width:680px;margin:0 auto;padding:24px;">'
        . '<div style="padding:20px 20px 18px;border-radius:16px;background:#ffffff;border:0;box-shadow:none;">'
        . $innerHtml
        . email_signature_html($siteSettings, $emailSettings)
        . $afterSignatureHtml
        . '</div>'
        . '</div>'
        . '</body></html>';
}

function wrap_user_email_text(array $siteSettings, array $emailSettings, string $innerText, string $afterSignatureText = ''): string
{
    $innerText = rtrim($innerText);
    $wrapped = $innerText . "\n\n" . email_signature_text($siteSettings, $emailSettings);
    if (trim($afterSignatureText) !== '') {
        $wrapped .= "\n\n" . trim($afterSignatureText);
    }
    return $wrapped . "\n";
}

function send_late_entry_alerts(?PDO $pdo, array $order, array $siteSettings, array $emailSettings): void
{
    foreach ((array)($order['items'] ?? []) as $item) {
        $meta = is_array($item['metadata'] ?? null) ? $item['metadata'] : [];
        if (empty($meta['is_late_entry'])) continue;
        $ride = (string)($item['event_title'] ?? 'Ride');
        $rider = (string)($meta['rider_name'] ?? 'Rider not specified');
        $subject = 'LATE ENTRY - ' . $ride . ' - ' . $rider;
        $lines = ['Ride: ' . $ride, 'Rider: ' . $rider, 'Class: ' . (string)($meta['class_label'] ?? '—'), 'Horse: ' . (string)($meta['horse_name'] ?? '—'), 'Contact: ' . (string)($meta['contact_email'] ?? '—'), 'Phone: ' . (string)($meta['contact_phone'] ?? '—'), 'Emergency contact: ' . (string)($meta['emergency_contact_name'] ?? '—'), 'Emergency phone: ' . (string)($meta['emergency_contact_phone'] ?? '—')];
        $text = implode("\n", $lines);
        $html = '<p><strong>Late entry received.</strong></p><p>' . implode('<br>', array_map('h', $lines)) . '</p>';
        send_logged_email($pdo, 'webmaster@enduranceridingireland.com', $subject, wrap_user_email_html($siteSettings, $emailSettings, $html), wrap_user_email_text($siteSettings, $emailSettings, $text), ['type' => 'late_entry_alert', 'booking_ref' => (string)($order['booking_ref'] ?? ''), 'event_id' => (int)($item['event_id'] ?? 0)]);
    }
}

function render_booking_confirmation_email(array $order, array $siteSettings, array $emailSettings): array
{
    $bookingRef = (string)($order['booking_ref'] ?? '');
    $placed = format_display_datetime($order['created_at'] ?? null, '');
    $contactName = (string)($order['contact_name'] ?? '');
    $contactEmail = (string)($order['contact_email'] ?? '');
    $total = format_price($order['total'] ?? 0);
    $items = $order['items'] ?? [];
    $payment = is_array($order['payment_breakdown'] ?? null) ? $order['payment_breakdown'] : [];

    $purchaseKinds = [];
    $subjectLabels = [];
    foreach ($items as $item) {
        $bookingType = strtolower(trim((string)($item['booking_type'] ?? '')));
        $kind = match ($bookingType) {
            'membership' => 'membership',
            'horse_logbook' => 'horse_logbook',
            default => 'entry',
        };
        $purchaseKinds[] = $kind;
        $label = match ($kind) {
            'membership' => 'Member',
            'horse_logbook' => 'Logbook',
            default => trim((string)($item['event_title'] ?? '')),
        };
        // Use saved purchase labels, without rider/horse details or repeated events.
        $label = trim((string)preg_replace('/[\s\x00-\x1f\x7f]+/u', ' ', $label));
        if ($label === '') $label = 'Event';
        $subjectLabels[$kind . ':' . mb_strtolower($label, 'UTF-8')] = $label;
    }
    $purchaseKinds = array_values(array_unique($purchaseKinds));
    $hasEntries = in_array('entry', $purchaseKinds, true);
    $hasPurchases = in_array('membership', $purchaseKinds, true) || in_array('horse_logbook', $purchaseKinds, true);
    $confirmationTitle = $hasEntries
        ? ($hasPurchases ? 'Entry & Purchase Confirmation' : 'Entry Confirmation')
        : 'Purchase Confirmation';
    $subject = subject_with_prefix($emailSettings, $confirmationTitle
        . ($subjectLabels ? ' | ' . implode(' | ', $subjectLabels) : '')
        . ($bookingRef !== '' ? ' [' . $bookingRef . ']' : ''));

    $rowsHtml = '';
    $rowsText = [];
    foreach ($items as $item) {
        $title = (string)($item['event_title'] ?? '');
        $price = format_price($item['price'] ?? 0);
        $type = ucwords(str_replace('_', ' ', (string)($item['booking_type'] ?? 'item')));
        $meta = is_array($item['metadata'] ?? null) ? $item['metadata'] : [];
        $bookingType = strtolower(trim((string)($item['booking_type'] ?? '')));
        if (in_array($bookingType, ['membership', 'horse_logbook'], true)) {
            $yearKey = $bookingType === 'membership' ? 'membership_year' : 'logbook_year';
            $year = (int)($meta[$yearKey] ?? $item[$yearKey] ?? $meta['valid_year'] ?? $item['valid_year'] ?? 0);
            $yearLabel = $year > 0 ? (string)$year : 'Year not recorded';
            if ($bookingType === 'membership') {
                $membershipType = trim((string)($meta['membership_name'] ?? $item['membership_name'] ?? ''));
                if ($membershipType === '') $membershipType = trim((string)preg_replace('/^Membership:\s*/i', '', $title));
                $title = 'Membership: ' . $yearLabel . ' | ' . ($membershipType !== '' ? $membershipType : 'Membership');
                $nameLine = 'Name: ' . (string)($meta['member_name'] ?? $item['member_name'] ?? $meta['rider_name'] ?? $item['rider_name'] ?? '');
            } else {
                $title = 'Horse Logbook: ' . $yearLabel;
                $nameLine = 'Horse Name: ' . (string)($meta['horse_name'] ?? $item['horse_name'] ?? '');
            }
            $rowsHtml .= '<tr><td style="padding:10px 0;">'
                . '<div style="font-weight:700;color:#0c2a12;">' . h($title) . '</div>'
                . '<div style="color:#476146;line-height:1.4;">' . h($nameLine) . '</div></td>'
                . '<td style="padding:10px 0;text-align:right;white-space:nowrap;font-weight:700;color:#0c2a12;">' . h($price) . '</td></tr>';
            $rowsText[] = "{$title} — {$price}\n{$nameLine}";
            continue;
        }
        $details = [];
        if (!empty($meta['class_label'])) {
            $details[] = 'Class: ' . $meta['class_label'];
        }
        if (!empty($meta['rider_name'])) {
            $details[] = 'Rider: ' . $meta['rider_name'];
        }
        if (!empty($meta['horse_name'])) {
            $details[] = 'Horse: ' . $meta['horse_name'];
        }
        if (!empty($item['member_number'])) {
            $details[] = 'Member no: ' . $item['member_number'];
        }
        foreach(attendee_booking_summary_lines($meta) as $attendeeLine)$details[]=$attendeeLine;
        $extras = entry_components_summary($meta, true);
        if ($extras !== '') {
            $details[] = 'Extras: ' . $extras;
        }
        $detailsStr = $details ? implode(' · ', $details) : '';

        $rowsHtml .= '<tr>'
            . '<td style="padding:10px 0;"><div style="font-weight:700;color:#0c2a12;">' . h($title) . '</div>'
            . ($detailsStr !== '' ? '<div style="color:#476146;line-height:1.4;">' . h($detailsStr) . '</div>' : '')
            . '<div style="color:#476146;">Type: ' . h($type) . '</div>'
            . '</td>'
            . '<td style="padding:10px 0;text-align:right;white-space:nowrap;font-weight:700;color:#0c2a12;">' . h($price) . '</td>'
            . '</tr>';

        $rowsText[] = "- {$title} ({$type}) — {$price}" . ($detailsStr !== '' ? " — {$detailsStr}" : '');
    }

    $itemsTotalLabel = count($purchaseKinds) === 1
        ? match ($purchaseKinds[0]) {
            'horse_logbook' => 'Registration Total',
            'membership' => 'Membership Total',
            default => 'Entry total',
        }
        : 'Purchase total';

    $paymentHtml = '<tr><td style="padding-top:12px;border-top:1px solid rgba(0,0,0,0.06);font-weight:800;">Total</td>'
        . '<td style="padding-top:12px;border-top:1px solid rgba(0,0,0,0.06);text-align:right;font-weight:800;">' . h($total) . '</td></tr>';
    $paymentText = "Total: {$total}";
    if ($payment) {
        $itemsTotal = (float)($payment['items_total'] ?? 0);
        $couponDiscount = max(0.0, (float)($payment['coupon_discount'] ?? 0));
        $accountCredit = max(0.0, (float)($payment['account_credit'] ?? 0));
        $accountDebit = max(0.0, (float)($payment['account_debit'] ?? 0));
        $cardPayment = max(0.0, (float)($payment['card_payment'] ?? 0));
        $paymentHtml = '<tr><td style="padding-top:12px;border-top:1px solid rgba(0,0,0,0.06);">' . h($itemsTotalLabel) . '</td><td style="padding-top:12px;border-top:1px solid rgba(0,0,0,0.06);text-align:right;">' . h(format_price($itemsTotal)) . '</td></tr>';
        $paymentText = $itemsTotalLabel . ': ' . format_price($itemsTotal);
        if ($couponDiscount > 0) { $paymentHtml .= '<tr><td style="padding-top:5px;color:#146118;">Less coupon</td><td style="padding-top:5px;text-align:right;color:#146118;">−' . h(format_price($couponDiscount)) . '</td></tr>'; $paymentText .= "\nLess coupon: −" . format_price($couponDiscount); }
        if ($accountCredit > 0) { $paymentHtml .= '<tr><td style="padding-top:5px;color:#146118;">Less account credit</td><td style="padding-top:5px;text-align:right;color:#146118;">−' . h(format_price($accountCredit)) . '</td></tr>'; $paymentText .= "\nLess account credit: −" . format_price($accountCredit); }
        if ($accountDebit > 0) { $paymentHtml .= '<tr><td style="padding-top:5px;">Plus account debit</td><td style="padding-top:5px;text-align:right;">+' . h(format_price($accountDebit)) . '</td></tr>'; $paymentText .= "\nPlus account debit: +" . format_price($accountDebit); }
        $paymentHtml .= '<tr><td style="padding-top:12px;border-top:1px solid rgba(0,0,0,0.06);font-weight:800;">Paid by card</td><td style="padding-top:12px;border-top:1px solid rgba(0,0,0,0.06);text-align:right;font-weight:800;">' . h(format_price($cardPayment)) . '</td></tr>';
        $paymentText .= "\nPaid by card: " . format_price($cardPayment);
    }

    $htmlInner = '<div style="font-size:16px;font-weight:800;color:#0c2a12;">' . h($confirmationTitle) . '</div>'
        . '<div style="margin-top:6px;color:#476146;">Reference: <strong>' . h($bookingRef) . '</strong></div>'
        . '<div style="margin-top:4px;color:#476146;">Placed: ' . h($placed) . '</div>'
        . '<div style="margin-top:4px;color:#476146;">Contact: ' . h($contactName) . ' · ' . h($contactEmail) . '</div>'
        . '<div style="margin-top:16px;border-top:1px solid rgba(0,0,0,0.06);padding-top:14px;">'
        . '<table style="width:100%;border-collapse:collapse;">'
        . $rowsHtml
        . $paymentHtml
        . '</table>'
        . '</div>'
        . '<div style="margin-top:18px;color:#476146;">Thank you for your purchase.</div>';

    $html = wrap_user_email_html($siteSettings, $emailSettings, $htmlInner);

    $text = wrap_user_email_text($siteSettings, $emailSettings, $confirmationTitle . "\n"
        . "Reference: {$bookingRef}\n"
        . "Placed: {$placed}\n"
        . "Contact: {$contactName} · {$contactEmail}\n\n"
        . "Items:\n"
        . implode("\n", $rowsText) . "\n\n"
        . $paymentText);

    return ['subject' => $subject, 'html' => $html, 'text' => $text];
}

function render_entry_cancellation_email(array $entry, array $siteSettings, array $emailSettings, string $method, float $amount): array
{
    $bookingRef = (string)($entry['booking_ref'] ?? '');
    $contactName = (string)($entry['contact_name'] ?? '');
    $contactEmail = (string)($entry['contact_email'] ?? '');
    $title = (string)($entry['live_title'] ?? $entry['event_title'] ?? 'Entry');
    $eventDate = format_display_date($entry['event_date'] ?? null, 'Date TBC');
    $meta = is_array($entry['metadata'] ?? null) ? $entry['metadata'] : [];
    $details = [];
    foreach (['class_label' => 'Class', 'rider_name' => 'Rider', 'horse_name' => 'Horse'] as $key => $label) {
        if (!empty($meta[$key])) {
            $details[] = $label . ': ' . (string)$meta[$key];
        }
    }
    $methodLabel = $method === 'credit' ? 'Account Credit' : 'Stripe Refund';
    $amountText = format_price($amount);
    $subject = subject_with_prefix($emailSettings, 'Entry Cancellation Confirmation ' . $bookingRef);
    $detailsHtml = $details ? '<div style="margin-top:4px;color:#476146;">' . h(implode(' · ', $details)) . '</div>' : '';
    $htmlInner = '<div style="font-size:16px;font-weight:800;color:#0c2a12;">Entry Cancellation Confirmation</div>'
        . '<div style="margin-top:6px;color:#476146;">Reference: <strong>' . h($bookingRef) . '</strong></div>'
        . '<div style="margin-top:4px;color:#476146;">Contact: ' . h($contactName) . ' · ' . h($contactEmail) . '</div>'
        . '<div style="margin-top:16px;border-top:1px solid rgba(0,0,0,0.06);padding-top:14px;">'
        . '<div style="font-weight:700;color:#0c2a12;">' . h($title) . '</div>'
        . '<div style="color:#476146;">Event date: ' . h($eventDate) . '</div>'
        . $detailsHtml
        . '<div style="margin-top:14px;padding:12px;border-radius:8px;background:#f3f7f1;color:#0c2a12;">'
        . 'This entry has been cancelled.<br><strong>' . h($methodLabel) . ' applied: ' . h($amountText) . '</strong>'
        . ($method === 'refund' ? '<div style="margin-top:4px;color:#476146;">Your refund has been initiated and may take up to 5 days to appear on your statement.</div>' : '<div style="margin-top:4px;color:#476146;">Your credit is available for a future purchase on the ILDRA website.</div>')
        . '</div></div>';
    $text = "Entry Cancellation Confirmation\nReference: {$bookingRef}\nContact: {$contactName} · {$contactEmail}\n\n{$title}\nEvent date: {$eventDate}"
        . ($details ? "\n" . implode(' · ', $details) : '')
        . "\n\nThis entry has been cancelled.\n{$methodLabel} applied: {$amountText}"
        . ($method === 'refund' ? "\nYour refund has been initiated and may take up to 5 days to appear on your statement." : "\nYour credit is available for a future purchase on the ILDRA website.");
    return ['subject' => $subject, 'html' => wrap_user_email_html($siteSettings, $emailSettings, $htmlInner), 'text' => wrap_user_email_text($siteSettings, $emailSettings, $text)];
}
