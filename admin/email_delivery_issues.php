<?php
declare(strict_types=1);
require __DIR__.'/_bootstrap.php';
require_once __DIR__.'/../email_delivery_issues.php';
if (!emailIssuesAllowed($currentUser)) { http_response_code(403); exit('Access denied.'); }
header('Cache-Control: no-store');
$filters=[];
foreach (['q','type','reason','date_from','date_to','mailing'] as $key) $filters[$key]=is_string($_GET[$key]??null)?trim($_GET[$key]):'';
foreach (['date_from','date_to'] as $key) {
    if ($filters[$key]!=='' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$filters[$key]) || !($date=DateTimeImmutable::createFromFormat('!Y-m-d',$filters[$key])) || $date->format('Y-m-d')!==$filters[$key])) {
        $alerts[]=['type'=>'warning','message'=>'Use a valid date for the date filter.'];$filters[$key]='';
    }
}
if (!isset(emailIssuesTypes()[$filters['type']])) $filters['type']='';
if (!isset(emailIssuesReasons()[$filters['reason']])) $filters['reason']='';
$review=null;$reasonError=null;
$reason=is_string($_POST['reason']??null)?$_POST['reason']:'Recorded email delivery failure reviewed during migration.';
try {
    if (!$pdo) throw new RuntimeException('Database unavailable.');
    if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
        try {
            $result=emailIssuesPost($pdo,$currentUser,$_POST,$_SESSION,csrf_is_valid($_POST['csrf']??null));
            if (isset($result['changed'])) {
                $_SESSION['flash_success']=$result['changed'].' matching record(s) updated. Ride Reminders and Updates are off. Operational emails continue normally.';
                header('Location: email_delivery_issues.php?'.http_build_query($filters+['page'=>max(1,(int)($_GET['page']??1))]));exit;
            }
            $review=$result['review'];
        } catch (RuntimeException $e) {
            $alerts[]=['type'=>'danger','message'=>$e instanceof PDOException?'The update could not be completed. No preference changes were saved.':$e->getMessage()];
            if (($_POST['action']??'')==='confirm' && (trim($reason)==='' || mb_strlen(trim($reason))>1000)) {
                $review=$_SESSION['email_issue_review']??null;$reasonError='Enter a reason of 1–1,000 characters.';
            }
        }
    }
    $list=emailIssuesList($pdo,$filters,max(1,(int)($_GET['page']??1)));
    $pageToken=emailIssuesPageToken($_SESSION,$list['rows'],(int)$currentUser['id']);
} catch (Throwable $e) {
    error_log('Email Delivery Issues unavailable: '.get_class($e));
    $alerts[]=['type'=>'warning','message'=>'Email failure records could not be loaded. Check that the existing email delivery tables are installed.'];
    $list=['rows'=>[],'total'=>0,'pages'=>1,'page'=>1,'mailings'=>[]];$pageToken='';
}
$private=email_environment_config();$feedbackConfigured=!empty($private['ses_feedback']['topic_arns']);
$listUrl='email_delivery_issues.php?'.http_build_query($filters+['page'=>$list['page']]);
admin_layout_start('Email Delivery Issues','email_delivery_issues');
require __DIR__.'/../views/admin_email_delivery_issues.php';
admin_layout_end();
