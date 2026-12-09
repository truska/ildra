<?php
declare(strict_types=1);

/**
 * Copy this file to ../private/config.php and set environment-specific values.
 * Never place the active configuration in the public web root.
 *
 * Optional: SMTP credentials for outgoing email.
 *
 * These are read by `email.php` and take precedence over any database values.
 * Keep this file private (do not commit secrets to git).
 */
if (!defined('ILDRA_EMAIL_SMTP_USERNAME')) {
    define('ILDRA_EMAIL_SMTP_USERNAME', '');
}
if (!defined('ILDRA_EMAIL_SMTP_PASSWORD')) {
    define('ILDRA_EMAIL_SMTP_PASSWORD', '');
}

// Set these once for this installation. Do not branch on HTTP host or PHP SAPI.
$dbConfig = [
    'host' => '127.0.0.1',
    'port' => '3306',
    'name' => '',
    'user' => '',
    'pass' => '',
    'charset' => 'utf8mb4',
];

return [
    'db' => $dbConfig,
    'stripe' => [
        'publishable_key' => '',
        'secret_key' => '',
        'webhook_secret' => '',
        'currency' => 'gbp',
    ],
];
