<?php
declare(strict_types=1);

/** One private configuration per installation, shared by HTTP, CLI and workers. */
function loadAppConfig(?string $webRoot = null): array
{
    $webRoot = $webRoot ?? __DIR__;
    $privatePath = dirname($webRoot) . '/private/config.php';
    if (!is_file($privatePath) || !is_readable($privatePath)) {
        throw new RuntimeException('Private application configuration is missing or unreadable.');
    }
    $config = require $privatePath;
    if (!is_array($config)) {
        throw new RuntimeException('Application configuration must return an array.');
    }
    return $config;
}
