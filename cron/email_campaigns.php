<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only.');}
// ISPConfig's CLI jail has no system PHP session directory.
session_save_path(sys_get_temp_dir());
require dirname(__DIR__).'/bootstrap.php';
if(!$pdo){fwrite(STDERR,"Database unavailable.\n");exit(1);}
$lock=fopen(sys_get_temp_dir().'/ildra-email-campaigns.lock','c');
if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){fwrite(STDOUT,"Campaign processor already running.\n");exit(0);}
$results=processDueEmailCampaigns($pdo);
if(!$results){fwrite(STDOUT,"No due campaign batches.\n");}
foreach($results as $id=>$result)fwrite(STDOUT,sprintf("Campaign %d: sent=%d skipped=%d failed=%d uncertain=%d review=%d%s\n",$id,(int)$result['sent'],(int)($result['skipped']??0),(int)$result['failed'],(int)($result['uncertain']??0),(int)($result['review']??0),!empty($result['blocked'])?' blocked='.$result['blocked']:''));
require_once dirname(__DIR__).'/migration_mail_queue.php';
$migrationResult=processMigrationMailQueue($pdo);
if($migrationResult['sent'] || $migrationResult['skipped'] || $migrationResult['failed'] || $migrationResult['uncertain'] || $migrationResult['review'] || $migrationResult['blocked']!=='') {
    fwrite(STDOUT,sprintf("Migration invitations: sent=%d skipped=%d failed=%d uncertain=%d review=%d%s\n",$migrationResult['sent'],$migrationResult['skipped'],$migrationResult['failed'],$migrationResult['uncertain'],$migrationResult['review'],$migrationResult['blocked']!==''?' blocked='.$migrationResult['blocked']:''));
}
processCampaignCompletionNotifications($pdo);
flock($lock,LOCK_UN);fclose($lock);
