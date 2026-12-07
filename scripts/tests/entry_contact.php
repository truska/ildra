<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404);exit; }
ob_start();require __DIR__.'/entry_horses.php';ob_end_clean();
$pdo->exec("UPDATE people SET address=NULL,postcode=NULL WHERE id IN (123,700002)");
$pdo->exec("UPDATE people SET phone='existing-phone',emergency_contact_name='Existing Name',emergency_contact_phone=NULL WHERE id IN (123,700002)");
$fields=['address'=>'New Street, Belfast','postcode'=>'bt1 1aa','phone'=>'new-phone','emergency_contact_name'=>'New Name','emergency_contact_phone'=>'new-emergency-phone'];
foreach ([123,700002] as $personId) {
    $person=fetchPersonForUserById($pdo,2,$personId);$enriched=entryPeopleWithContactGaps($pdo,[$person])[0];
    migrationCheck($enriched['contact_missing']===['phone'=>false,'address'=>true,'postcode'=>true,'emergency_contact_name'=>false,'emergency_contact_phone'=>true],'Missing flags do not reflect canonical record');
    if($personId===700002) migrationCheck(empty($enriched['phone']) && empty($enriched['emergency_contact_name']),'Linked private details disclosed');
    migrationCheck(!entryUpdateRiderContact($pdo,2,$personId,$fields,false),'No consent updated profile');
    migrationCheck(entryUpdateRiderContact($pdo,2,$personId,$fields,true),'Missing contact field not saved');
    $s=$pdo->prepare('SELECT phone,address,postcode,emergency_contact_name,emergency_contact_phone FROM people WHERE id=?');$s->execute([$personId]);$row=$s->fetch();
    migrationCheck($row===['phone'=>'existing-phone','address'=>'New Street, Belfast','postcode'=>'BT1 1AA','emergency_contact_name'=>'Existing Name','emergency_contact_phone'=>'new-emergency-phone'],'Existing field overwritten or missing field not saved');
    migrationCheck(!entryUpdateRiderContact($pdo,2,$personId,$fields,true),'Complete record was updated');
}
// Address and postcode must be saved as one pair, including replacing an old address.
$pdo->exec("UPDATE people SET address='Old Street',postcode=NULL WHERE id=123");
migrationCheck(!entryUpdateRiderContact($pdo,2,123,$fields,false),'No consent replaced address');
migrationCheck(entryUpdateRiderContact($pdo,2,123,$fields,true),'Postcode gap did not save address pair');
$row=$pdo->query('SELECT address,postcode FROM people WHERE id=123')->fetch();
migrationCheck($row===['address'=>'New Street, Belfast','postcode'=>'BT1 1AA'],'Existing address retained beside new postcode');
$changed=$fields;$changed['address']='Changed Street';$changed['postcode']='BT2 2BB';
migrationCheck(entryUpdateRiderContact($pdo,2,123,$changed,true),'Changed owned address pair not updated');
$row=$pdo->query('SELECT address,postcode,phone,emergency_contact_name FROM people WHERE id=123')->fetch();
migrationCheck($row===['address'=>'Changed Street','postcode'=>'BT2 2BB','phone'=>'existing-phone','emergency_contact_name'=>'Existing Name'],'Address change altered other saved contacts');
migrationCheck(!entryUpdateRiderContact($pdo,2,700002,$changed,true),'Complete private linked address overwritten');
$pdo->exec('UPDATE people SET address=NULL,postcode=NULL,emergency_contact_phone=NULL WHERE id=700002');
$pdo->exec('UPDATE user_person_links SET revoked_at=NOW() WHERE user_id=2 AND person_id=700002');
migrationCheck(!entryUpdateRiderContact($pdo,2,700002,$fields,true),'Revoked link updated record');
migrationCheck(!entryUpdateRiderContact($pdo,700001,700002,$fields,true),'Unrelated user updated record');
$pdo->exec('UPDATE user_person_links SET revoked_at=NULL WHERE user_id=2 AND person_id=700002');
$pdo->exec('UPDATE people SET is_archived=1 WHERE id=700002');
migrationCheck(!entryUpdateRiderContact($pdo,2,700002,$fields,true),'Archived person updated');
$pdo->exec('UPDATE people SET is_archived=0 WHERE id=700002');
$html=$render();file_put_contents($argv[1].'/entry-contact.html',$html);chmod($argv[1].'/entry-contact.html',0600);
echo "PASS: canonical missing flags, masked linked details, explicit consent, paired address/postcode changes, contact gap-only updates, protected linked addresses and revoked/unrelated/archived guards. Temporary tables only.\n";
