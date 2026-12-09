<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__ . '/../../app_config.php';
require dirname(__DIR__,2).'/db.php';require dirname(__DIR__,2).'/helpers.php';require dirname(__DIR__,2).'/cms.php';
function renewalDetailsCheck(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
$a=[];$pdo=createPdo(loadAppConfig(),$a);renewalDetailsCheck($pdo instanceof PDO,'Database unavailable');
foreach(['horses','horse_qualifications','site_settings'] as $table){$schema=$pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];$pdo->exec(str_replace('CREATE TABLE','CREATE TEMPORARY TABLE',$schema));renewalDetailsCheck(str_contains($pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1],'CREATE TEMPORARY TABLE'),'Unsafe test table');}
ensureHorsesTables($pdo);$horseQualifications=fetchHorseQualifications($pdo);$qualification=(int)$horseQualifications[0]['id'];
$pdo->exec("INSERT INTO horses (id,owner_user_id,name) VALUES (1999101,2,'Imported horse')");
$preselectedHorse=$pdo->query('SELECT * FROM horses WHERE id=1999101')->fetch();$isHorseRenewal=true;
$source=file_get_contents(dirname(__DIR__,2).'/logbooks.php');$start=strpos($source,'// Historical logbooks');$end=strpos($source,'$isChoiceStep =',$start);$classification=substr($source,$start,$end-$start);eval($classification);
renewalDetailsCheck(!$horseDetailsReadOnly,'Imported renewal fields locked');
$horseDetails=$preselectedHorse;$horseDetailsRequired=true;ob_start();include dirname(__DIR__,2).'/views/horse_details_fields.php';$html=ob_get_clean();
foreach(['name','breed','colour','sex','height_cm','qualification_id','year_of_birth','passport_number','owner_name'] as $field)renewalDetailsCheck((bool)preg_match('/<(?:input|select)[^>]*name="'.preg_quote($field,'/').'"/',$html),'Missing editable field '.$field);
$currentUser=['id'=>2];$horseId=1999101;$alerts=[];
$_POST=['qualification_id'=>$qualification];
$start=strpos($source,'    $horseDetails = $horseDetailsReadOnly');$end=strpos($source,'    $typeId =',$start);$validation=substr($source,$start,$end-$start);eval($validation);renewalDetailsCheck((bool)$alerts,'Incomplete renewal bypassed mandatory validation');
renewalDetailsCheck(isset($horseDetailsErrors['breed'],$horseDetailsErrors['owner_name'],$horseDetailsErrors['year_of_birth']),'Missing per-field required errors');
ob_start();include dirname(__DIR__,2).'/views/horse_details_fields.php';$invalidHtml=ob_get_clean();
foreach($horseDetailsErrors as $field=>$message){
    renewalDetailsCheck(str_contains($invalidHtml,'id="horse-error-'.$field.'"'),'Missing field warning '.$field);
    renewalDetailsCheck((bool)preg_match('/<(?:input|select)[^>]*class="[^"]*is-invalid[^>]*name="'.preg_quote($field,'/').'"[^>]*aria-invalid="true"[^>]*aria-describedby="horse-error-'.preg_quote($field,'/').'"/',$invalidHtml),'Missing invalid border/accessibility '.$field);
    renewalDetailsCheck(strpos($invalidHtml,'id="horse-error-'.$field.'"')<strpos($invalidHtml,'name="'.$field.'"'),'Warning must precede field '.$field);
}
renewalDetailsCheck(str_contains($invalidHtml,'value="Imported horse"'),'Entered horse name lost');
if(isset($argv[1])){
    $scriptStart=strpos($source,"<?php if ($".'horseDetailsErrors): ?>');
    $scriptEnd=strpos($source,'<?php endif; ?>',$scriptStart)+strlen('<?php endif; ?>');
    ob_start();eval('?>'.substr($source,$scriptStart,$scriptEnd-$scriptStart));$focusScript=ob_get_clean();
    file_put_contents($argv[1],'<!doctype html><html><body><form id="horse-logbook-form" novalidate>'.$invalidHtml.'</form>'.$focusScript.'</body></html>');
}

$_POST=['name'=>'Imported horse','owner_name'=>'Fixture Owner','breed'=>'Arab','colour'=>'Bay','sex'=>'Gelding','height_cm'=>'152','qualification_id'=>$qualification,'year_of_birth'=>'2015','passport_number'=>'FIXTURE123'];$alerts=[];eval($validation);renewalDetailsCheck(!$alerts,'Complete detail input rejected');
$start=strpos($source,'        if (!$alerts) {',strpos($source,'// prevent duplicates in DB'));$end=strpos($source,'        if (!$alerts && !empty($savedId))',$start);$saving=substr($source,$start,$end-$start);eval($saving);renewalDetailsCheck(!$alerts && $savedId===1999101,'Imported details not saved');
$preselectedHorse=$pdo->query('SELECT * FROM horses WHERE id=1999101')->fetch();foreach($_POST as $key=>$value)renewalDetailsCheck((string)$preselectedHorse[$key]===(string)$value,'Saved field mismatch '.$key);renewalDetailsCheck($preselectedHorse['logbook_number']===null,'Number allocated before purchase');
eval($classification);renewalDetailsCheck($horseDetailsReadOnly,'Complete renewal should retain existing locked-details policy');
$_POST=['qualification_id'=>$qualification,'name'=>'Tampered name','breed'=>'Tampered breed'];$alerts=[];eval($validation);eval($saving);$after=$pdo->query('SELECT * FROM horses WHERE id=1999101')->fetch();renewalDetailsCheck($after['name']==='Imported horse'&&$after['breed']==='Arab','Locked details accepted tampering');
echo "Renewal detail completion: imported fields editable/required, failed validation preserved, full owned record saved, no number allocated, complete renewals locked and tampering ignored. Temporary tables only.\n";
