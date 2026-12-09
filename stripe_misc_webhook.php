<?php
declare(strict_types=1);
// Signed server callback: no browser session, login, basket restoration or purchasing gate.
require_once __DIR__.'/app_config.php';
require_once __DIR__.'/db.php';
require_once __DIR__.'/cms.php';
require_once __DIR__.'/finance.php';
require_once __DIR__.'/coupons.php';
require_once __DIR__.'/misc_payments.php';
require_once __DIR__.'/stripe.php';
require_once __DIR__.'/email.php';
require_once __DIR__.'/checkout_fulfilment.php';
date_default_timezone_set('Europe/London');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD']??'')!=='POST') { http_response_code(405);header('Allow: POST');exit('POST required'); }
$config=stripe_private_overrides(loadAppConfig());$stripe=stripe_config($config);
$payload=(string)file_get_contents('php://input');
$signature=(string)($_SERVER['HTTP_STRIPE_SIGNATURE']??'');
if (!stripe_verify_webhook_signature($stripe,$payload,$signature)) { http_response_code(400);exit('Invalid signature'); }
try {
    $event=json_decode($payload,true,512,JSON_THROW_ON_ERROR);
    if (!is_array($event)) throw new JsonException('Invalid event.');
} catch (JsonException $e) { http_response_code(400);exit('Invalid payload'); }
try {
    $alerts=[];$pdo=createPdo($config,$alerts);
    if (!$pdo) throw new RuntimeException('Database unavailable.');
    stripeCheckoutHandleEvent($pdo,$stripe,$event);
} catch (Throwable $e) {
    error_log('Stripe checkout webhook requires retry/review: '.get_class($e).($e instanceof PDOException ? ' (database operation failed)' : ': '.$e->getMessage()));
    http_response_code(500);exit('Payment could not be recorded');
}
http_response_code(200);echo 'ok';
