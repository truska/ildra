<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/app_config.php';
require dirname(__DIR__).'/db.php';
require dirname(__DIR__).'/campaign_reporting.php';
$opt=getopt('',['apply','expect-root:','expect-db:','confirm:']);$errors=[];$pdo=createPdo(loadAppConfig(),$errors);
if(!$pdo)throw new RuntimeException('Database unavailable.');
$root=realpath(dirname(__DIR__));$database=(string)$pdo->query('SELECT DATABASE()')->fetchColumn();
echo "Root: $root\nDatabase: $database\n";
if(isset($opt['apply'])){
    if(($opt['expect-root']??'')!==$root || ($opt['expect-db']??'')!==$database || ($opt['confirm']??'')!=='PREPARE CAMPAIGN REPORTING')throw new RuntimeException('Destination pins/confirmation do not match. Run check-only first and take a backup.');
    foreach(['email_campaigns','email_campaign_recipients','migration_mail_runs','migration_mail_items'] as $table)$pdo->query("SELECT id FROM `$table` LIMIT 0");
    ensureCampaignOutcomeSchema($pdo,'campaign');ensureCampaignOutcomeSchema($pdo,'onboarding');
    echo "Additive campaign reporting schema prepared. No worker, messages, invitations or campaign runs started.\n";
}
$ready=true;
foreach(['campaign_completions','campaign_delivery_reviews'] as $table){
    try{$schema=$pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];$ok=(bool)preg_match('/ENGINE=InnoDB\b/i',$schema);}
    catch(PDOException $e){if($e->getCode()!=='42S02')throw $e;$ok=false;}
    echo $table.': '.($ok?'ready':'needs preparation')."\n";$ready=$ready&&$ok;
}
foreach(['email_campaigns'=>['status'=>'completed_with_errors','last_error'=>'text'],'email_campaign_recipients'=>['status'=>'uncertain'],'migration_mail_runs'=>['status'=>'varchar(32)'],'migration_mail_items'=>['email_log_id'=>'int','invitation_id'=>'bigint']] as $table=>$columns){
    foreach($columns as $column=>$type){$q=$pdo->query("SHOW COLUMNS FROM `$table` LIKE '$column'");$row=$q->fetch();$ok=$row&&str_contains(strtolower($row['Type']),$type);$ready=$ready&&$ok;echo "$table.$column: ".($ok?'ready':'needs preparation')."\n";}
}
echo $ready?"Reporting schema ready. No email sent.\n":"Reporting schema needs preparation. No email sent.\n";
exit($ready?0:2);
