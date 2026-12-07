<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/ideal_postcodes.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex');
if (!$currentUser || ($_SERVER['REQUEST_METHOD']??'GET')!=='POST') {
    http_response_code($currentUser?405:401);
    echo json_encode(['status'=>'error','message'=>'Sign in to find an address.']);exit;
}
$action=(string)($_POST['action']??'');
$value=(string)($_POST[$action==='resolve'?'id':'query']??'');
$country=(string)($_POST['country']??'GBR');
$userKey=(int)$currentUser['id'];
$state=$_SESSION['ideal_postcodes'][$userKey]??[];
try {
    $result=idealPostcodesAutocomplete($state,$action,$value,$country,idealPostcodesKey(),null,authEmailOrigin($_SERVER)??'');
} catch (Throwable $e) {
    $result=['status'=>'error','message'=>'Address lookup is unavailable. Please enter the address manually.'];
}
$_SESSION['ideal_postcodes'][$userKey]=$state;
echo json_encode($result,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT);
