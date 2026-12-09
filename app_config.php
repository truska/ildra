<?php
declare(strict_types=1);

/** Select once, exactly as the website does. A broken private config must fail closed. */
function loadAppConfig(?string $webRoot = null): array
{
    $webRoot = $webRoot ?? __DIR__;
    $privatePath = dirname($webRoot) . '/private/config.php';
    $path = is_file($privatePath) ? $privatePath : $webRoot . '/config.php';
    $config = require $path;
    if (!is_array($config)) {
        throw new RuntimeException('Application configuration must return an array.');
    }
    return $config;
}
