<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404);exit; }
require_once dirname(__DIR__,2).'/checkout_fulfilment.php';
foreach (['sk','rk'] as $kind) {
    foreach (['live','test'] as $mode) {
        $keys=['secret_key'=>$kind.'_'.$mode.'_fixture123','publishable_key'=>'pk_'.$mode.'_fixture123'];
        if (basketCheckoutMode($keys)!==($mode==='live')) throw new RuntimeException('Valid key mode rejected: '.$kind.'_'.$mode);
        $keys['publishable_key']='pk_'.($mode==='live'?'test':'live').'_fixture123';
        $rejected=false;
        try { basketCheckoutMode($keys); } catch (RuntimeException $e) { $rejected=true; }
        if (!$rejected) throw new RuntimeException('Mismatched key modes accepted.');
    }
}
$invalid=['','invalid','sk_live_','rk_test_','pk_live_fixture','sk_production_fixture','rk_sandbox_fixture',' sk_live_fixture','rk_live_fixture ','sk_live_fixture!','sk_live_fixture'."\n"];
foreach ($invalid as $key) {
    $rejected=false;
    try { basketCheckoutMode(['secret_key'=>$key,'publishable_key'=>'pk_live_fixture']); } catch (RuntimeException $e) { $rejected=true; }
    if (!$rejected) throw new RuntimeException('Invalid secret/restricted key accepted.');
}
foreach (['','pk_live_','sk_live_fixture','rk_live_fixture','pk_prod_fixture','pk_live_fixture!','pk_live_fixture'."\n"] as $key) {
    $rejected=false;
    try { basketCheckoutMode(['secret_key'=>'rk_live_fixture','publishable_key'=>$key]); } catch (RuntimeException $e) { $rejected=true; }
    if (!$rejected) throw new RuntimeException('Invalid publishable key accepted.');
}
foreach ([[],['secret_key'=>'rk_live_fixture'],['publishable_key'=>'pk_live_fixture']] as $keys) {
    $rejected=false;
    try { basketCheckoutMode($keys); } catch (RuntimeException $e) { $rejected=true; }
    if (!$rejected) throw new RuntimeException('Missing key accepted.');
}
echo "Checkout key modes passed: sk/rk live/test, matching publishable keys, mismatches, malformed and missing keys. No database or provider calls.\n";
