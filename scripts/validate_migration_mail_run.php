<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Deliberately no bootstrap, schema helpers, sessions, transports or queue processor.
require_once dirname(__DIR__).'/app_config.php';
require_once dirname(__DIR__).'/db.php';
require_once dirname(__DIR__).'/auth.php';
require_once dirname(__DIR__).'/email.php';
require_once dirname(__DIR__).'/account_migration.php';
require_once dirname(__DIR__).'/migration_mail_queue.php';

$pdo = null;
$exitCode = 0;
try {
    if (count($argv)!==2 || !preg_match('/^--run-id=([1-9][0-9]*)$/D', $argv[1], $match)
        || filter_var($match[1], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]])===false) {
        throw new RuntimeException('Usage: php scripts/validate_migration_mail_run.php --run-id=<existing run ID>');
    }
    $alerts=[];
    $pdo=createPdo(loadAppConfig(),$alerts);
    if (!$pdo) throw new RuntimeException('Database unavailable.');
    $pdo->exec('SET TRANSACTION READ ONLY');
    $pdo->beginTransaction();
    $stmt=$pdo->prepare('SELECT * FROM migration_mail_runs WHERE id=?');
    $stmt->execute([(int)$match[1]]);
    $run=$stmt->fetch();
    if (!$run) throw new RuntimeException('Migration mail run not found.');
    $config=migrationRolloutConfig();
    $root=(string)realpath(dirname(__DIR__));
    echo 'Execution root: '.$root.PHP_EOL;
    echo 'Pinned host root: '.(string)($config['web_root']??'').PHP_EOL;
    echo 'Root match: '.($root===($config['web_root']??null)?'exact':'explicit CLI mapping required').PHP_EOL;
    $actor=migrationMailValidateRun($pdo,$run);
    echo 'PASS: environment, database, installation, approved host/origin, operator, campaign revision and delivery settings match.'.PHP_EOL;
    echo 'Run #'.(int)$run['id'].' status: '.(string)$run['status'].'; operator #'.(int)$actor['id'].'.'.PHP_EOL;
    echo 'Validation only. No queue processed, status changed or email sent.'.PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'Validation failed: '.($e instanceof PDOException?'Database validation query failed.':$e->getMessage()).PHP_EOL);
    $exitCode = 1;
} finally {
    if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
}

exit($exitCode);
