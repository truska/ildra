<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__, 2) . '/app_config.php';
function configCheck(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$dir = sys_get_temp_dir() . '/ildra-config-' . bin2hex(random_bytes(8));
mkdir($dir . '/web', 0700, true);
mkdir($dir . '/private', 0700);
$root = $dir . '/web';
$private = $dir . '/private/config.php';
try {
    file_put_contents($root . '/config.php', '<?php $GLOBALS["rootConfigReads"]++; return ["db"=>["name"=>"fallback-fixture"]];');
    $GLOBALS['rootConfigReads'] = 0;
    $failed = false;
    try { loadAppConfig($root); } catch (RuntimeException $e) { $failed = true; }
    configCheck($failed && $GLOBALS['rootConfigReads'] === 0, 'Missing private config stops without loading public root config');
    file_put_contents($private, '<?php return ["db"=>["name"=>"private-fixture"]];');
    configCheck(loadAppConfig($root)['db']['name'] === 'private-fixture', 'Private config wins');
    $reads = $GLOBALS['rootConfigReads'];
    foreach (['<?php throw new RuntimeException("fixture failure");', '<?php return false;', '<?php invalid syntax'] as $source) {
        file_put_contents($private, $source);
        $failed = false;
        try { loadAppConfig($root); } catch (Throwable $e) { $failed = true; }
        configCheck($failed && $GLOBALS['rootConfigReads'] === $reads, 'Broken private config fails without fallback');
    }
    file_put_contents($private, '<?php return ["db"=>["name"=>"private-fixture"]];');
    // Execute each real CLI connection expression with a failing connector double.
    foreach (['launch_cleanup', 'import_user_people', 'import_horses', 'prepare_account_migration'] as $name) {
        $source = file_get_contents(dirname(__DIR__) . '/' . $name . '.php');
        configCheck((bool)preg_match('/\$pdo\s*=\s*createPdo\(loadAppConfig\(\),\s*\$alerts\);\s*if\s*\(!\$pdo\)\s*throw new RuntimeException\([^;]+;/', $source, $match), $name . ' uses loader and fails closed');
        $fixture = $dir . '/connection.php';
        file_put_contents($fixture, '<?php require ' . var_export(dirname(__DIR__, 2) . '/app_config.php', true) . '; function createPdo($config, &$alerts) { if (!is_array($config)) exit(3); return null; } $alerts=[]; try {' . str_replace('loadAppConfig()', 'loadAppConfig(' . var_export($root, true) . ')', $match[0]) . '} catch (RuntimeException $e) { exit(42); } exit(4);');
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture), $output, $status);
        configCheck($status === 42, $name . ' stops on connection failure');
    }
    // All repository entry points must use the shared loader, including test tools.
    $web = dirname(__DIR__, 2);
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web . '/scripts'));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php' || $file->getPathname() === __FILE__) continue;
        $text = file_get_contents($file->getPathname());
        configCheck(!preg_match("~(?:require|include)(?:_once)?\\s+[^;\\n]*config[.]php~", str_replace('app_config.php', 'shared_loader', $text)), 'Direct configuration load: ' . $file->getFilename());
    }
    $bootstrap = file_get_contents(dirname(__DIR__, 2) . '/bootstrap.php');
    configCheck(str_contains($bootstrap, '$config = loadAppConfig();'), 'Website shares loader');
    echo "Configuration selection and CLI failure fixtures passed. No database connections made.\n";
} finally {
    foreach ([$private, $root . '/config.php', $dir . '/connection.php'] as $path) if (is_file($path)) unlink($path);
    rmdir($dir . '/private'); rmdir($root); rmdir($dir);
}
