<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__,2).'/helpers.php';
$source=file_get_contents(dirname(__DIR__,2).'/checkout_complete.php');
$start=strpos($source,'<?php foreach (($order[\'items\'] ?? []) as $item): ?>');
if($start===false)throw new RuntimeException('Receipt items template not found');
$end=strpos($source,'<?php endforeach; ?>',$start)+strlen('<?php endforeach; ?>');
$template=substr($source,$start,$end-$start);
function checkReceipt(bool $ok,string $why):void { if(!$ok)throw new RuntimeException($why); }
$items=[
 ['booking_type'=>'membership','event_title'=>'Old heading','price'=>'35.00','member_name'=>'Anne <Example>','membership_name'=>'Adult Membership'],
 ['booking_type'=>'membership','event_title'=>'Old stored heading','price'=>'20.00','metadata'=>['member_name'=>'Young Member','membership_name'=>'Youth Membership']],
 ['booking_type'=>'horse_logbook','event_title'=>'Old horse heading','price'=>'7.50','metadata'=>['horse_name'=>'Silver Horse']],
 ['booking_type'=>'entry','event_title'=>'Trail Ride','price'=>'15.00','metadata'=>['rider_name'=>'Rider Name','horse_name'=>'Entry Horse','class_label'=>'PR','contact_email'=>'rider@example.test']],
 ['booking_type'=>'membership','event_title'=>'Legacy membership heading','price'=>'30.00'],
];
$items[3]['metadata']['components'] = [
 ['label'=>'Insurance and declarations','type'=>'product','input_kind'=>'checkbox','price'=>0,'value'=>'1'],
 ['label'=>'Rosette','type'=>'product','price'=>3],
 ['label'=>'Additional rosettes','type'=>'product','input_kind'=>'quantity','price'=>2,'quantity'=>2,'line_total'=>4],
];
$order=['items'=>$items];ob_start();eval('?>'.$template);$html=ob_get_clean();
foreach(['Membership: Anne &lt;Example&gt;','Type: Adult Membership','Membership: Young Member','Type: Youth Membership','Horse Logbook: Silver Horse','Type: Horse Logbook','Trail Ride (PR','Rider: Rider Name','Horse: Entry Horse','Contact: rider@example.test','Legacy membership heading','£7.50'] as $text)checkReceipt(str_contains($html,$text),'Receipt missing '.$text);
checkReceipt(!str_contains($html,'<Example>'),'Receipt name was not escaped');
checkReceipt(!str_contains($html,'Old stored heading'),'Stored metadata name ignored');
checkReceipt(substr_count($html,'list-group-item')===count($items),'Receipt lost an item');
echo "PASS: receipt names/types from basket and stored metadata, ride details, prices, legacy fallback and escaping. No database or payment calls.\n";

require dirname(__DIR__,2).'/email.php';
$mail=render_booking_confirmation_email($order, [], []);
foreach (['receipt page'=>$html, 'HTML email'=>$mail['html'], 'plain text email'=>$mail['text']] as $surface=>$content) {
 checkReceipt(!str_contains($content,'Insurance and declarations'),$surface.' includes consent');
 checkReceipt(str_contains($content,'Rosette (+£3.00)'),$surface.' lost paid rosette');
 checkReceipt(str_contains($content,'Additional rosettes x2 (+£4.00)'),$surface.' lost quantity extras');
}
checkReceipt(str_contains(entry_components_summary($items[3]['metadata']), 'Insurance and declarations'), 'Consent snapshot was lost');
echo "PASS: receipt page and HTML/plain text email omit consent and retain paid extras. No emails sent.\n";

$ride = ['booking_type'=>'ride','event_title'=>'Shane’s Castle Ride','metadata'=>['rider_name'=>'Private Rider','horse_name'=>'Private Horse']];
$dinner = ['booking_type'=>'event','event_title'=>'AGM Dinner'];
$member = ['booking_type'=>'membership','metadata'=>['membership_year'=>2027]];
$logbook = ['booking_type'=>'horse_logbook','metadata'=>['logbook_year'=>2027]];
$cases = [
 [[$ride,$ride], 'Entry Confirmation | Shane’s Castle Ride'],
 [[$ride,$dinner,$ride], 'Entry Confirmation | Shane’s Castle Ride | AGM Dinner'],
 [[$member,$member], 'Purchase Confirmation | Member'],
 [[$logbook,$logbook], 'Purchase Confirmation | Logbook'],
 [[$member,$logbook], 'Purchase Confirmation | Member | Logbook'],
 [[$ride,$member,$logbook,$ride,$member], 'Entry & Purchase Confirmation | Shane’s Castle Ride | Member | Logbook'],
 [[$dinner], 'Entry Confirmation | AGM Dinner'],
];
foreach ($cases as [$purchaseItems,$expected]) {
 $rendered=render_booking_confirmation_email(['booking_ref'=>'BK-FIXTURE1','items'=>$purchaseItems],[],['email_subject_prefix'=>'ILDRA']);
 checkReceipt($rendered['subject']==='[ILDRA] '.$expected.' [BK-FIXTURE1]', 'Unexpected subject: '.$rendered['subject']);
 $heading=explode(' | ',$expected)[0];
 checkReceipt(str_contains($rendered['html'],h($heading)), 'HTML receipt heading disagrees with subject');
 checkReceipt(str_contains($rendered['text'],$heading), 'Text receipt heading disagrees with subject');
 checkReceipt(!str_contains($rendered['subject'],'Private'), 'Subject includes personal names');
}
echo "PASS: event, membership, logbook and mixed subjects, deduplicated labels, prefix/reference and matching headings. No emails sent.\n";
