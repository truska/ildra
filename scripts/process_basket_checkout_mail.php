<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404);exit; }
require dirname(__DIR__).'/app_config.php';
require dirname(__DIR__).'/db.php';
require dirname(__DIR__).'/cms.php';
require dirname(__DIR__).'/finance.php';
require dirname(__DIR__).'/coupons.php';
require dirname(__DIR__).'/stripe.php';
require dirname(__DIR__).'/email.php';
require dirname(__DIR__).'/checkout_fulfilment.php';
date_default_timezone_set('Europe/London');
try {
    $options=getopt('',['check','send-pending','expect-root:','expect-db:','confirm:','limit:']);
    $config=loadAppConfig();$alerts=[];$pdo=createPdo($config,$alerts);
    if (!$pdo) throw new RuntimeException('Database unavailable.');
    $root=realpath(dirname(__DIR__));$database=(string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    echo json_encode(['root'=>$root,'database'=>$database,'mail_states'=>$pdo->query('SELECT state,COUNT(*) quantity FROM basket_checkout_mail GROUP BY state')->fetchAll()],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
    if (!isset($options['send-pending'])) exit;
    if (($options['expect-root']??'')!==$root || ($options['expect-db']??'')!==$database || ($options['confirm']??'')!=='SEND PENDING CHECKOUT MAIL') throw new RuntimeException('Sending requires exact destination root/database and --confirm="SEND PENDING CHECKOUT MAIL".');
    $limit=max(1,min(100,(int)($options['limit']??25)));
    $ids=$pdo->query("SELECT DISTINCT checkout_id FROM basket_checkout_mail WHERE state='pending' ORDER BY checkout_id LIMIT $limit")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) basketCheckoutDispatch($pdo,(string)$id);
    echo "Pending checkout mail processed. Failed/sending rows are never automatically resent; review their email logs first.\n";
} catch (Throwable $e) {
    fwrite(STDERR,$e instanceof PDOException?"Checkout mail tables unavailable; verify destination deployment.\n":$e->getMessage()."\n");exit(1);
}
