<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__,2).'/helpers.php';require_once dirname(__DIR__,2).'/cms.php';require_once dirname(__DIR__,2).'/bookings_store.php';require_once dirname(__DIR__,2).'/attendee_reports.php';
function reportCheck(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function reportComponent(string $label,array $values):array{return ['label'=>$label,'value'=>array_map(static fn($v)=>['label'=>$v],$values)];}
$people=[
 ['name'=>'Alex','ticket'=>['label'=>'Adult','price'=>30],'total'=>30,'dietary_requirements'=>'No nuts <please>','components'=>[reportComponent('Main',['Beef']),reportComponent('Dessert',['Apple']),reportComponent('Sessions',['Saturday','Sunday'])]],
 ['name'=>'Beth','ticket'=>['label'=>'Adult','price'=>30],'total'=>30,'components'=>[reportComponent('Main',['Beef']),reportComponent('Dessert',['Ice cream']),reportComponent('Sessions',['Sunday'])]],
 ['name'=>'Cara','ticket'=>['label'=>'Child','price'=>12],'total'=>12,'dietary_requirements'=>'Gluten free','components'=>[reportComponent('Main',['Cod']),reportComponent('Dessert',['Ice cream'])]],
 ['name'=>'Old attendee','ticket'=>['label'=>'Adult'],'components'=>[]],
];
$metadata=['attendees'=>$people];$entries=[['booking_ref'=>'TEST-1','contact_name'=>'Contact','contact_email'=>'private@example.invalid','metadata'=>$metadata]];$report=attendee_report_data($entries);
reportCheck($report['attendee_count']===4&&$report['tickets']===['Adult'=>3,'Child'=>1],'Attendee/ticket totals wrong');
reportCheck($report['totals']['Main']===['Beef'=>2,'Cod'=>1]&&$report['totals']['Dessert']===['Apple'=>1,'Ice cream'=>2],'Course quantities wrong');
reportCheck($report['totals']['Sessions']===['Saturday'=>1,'Sunday'=>2],'Multiple choices counted as a combined value');
reportCheck(count($report['dietary'])===2&&!isset($report['totals']['Dietary requirements']),'Dietary prose counted as option quantities');
$pdo=new PDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
$pdo->exec('CREATE TABLE booking_items(id INTEGER,booking_id INTEGER,event_id INTEGER,is_withdrawn INTEGER,metadata TEXT); CREATE TABLE bookings(new_id INTEGER,booking_ref TEXT,created_at TEXT,contact_name TEXT,contact_email TEXT,contact_phone TEXT)');
$pdo->exec("INSERT INTO bookings VALUES(1,'TEST-1','2026-12-08 12:00:00','Contact','private@example.invalid','123')");$s=$pdo->prepare('INSERT INTO booking_items VALUES(?,?,?, ?,?)');$s->execute([1,1,990001,0,json_encode($metadata)]);$s->execute([2,1,990001,1,json_encode(['attendees'=>[['name'=>'Withdrawn fixture','ticket'=>['label'=>'Adult']]]])]);$s->execute([3,1,990002,0,json_encode(['attendees'=>[['name'=>'Other event fixture']]])]);
$root=dirname(__DIR__,2);$source=file_get_contents($root.'/admin/attendee_report.php');$source=str_replace("require __DIR__ . '/_bootstrap.php';",'',$source);$source=str_replace('$event = $eventId ? fetchEventById($pdo, $eventId) : null;',"\$event=['id'=>990001,'title'=>'Fixture Choices Event','form_profile'=>'attendees','event_date'=>'2027-01-30'];",$source);$source=str_replace('__DIR__',var_export($root.'/admin',true),$source);$source=str_replace('<?php exit; endif;','<?php return; endif;',$source);$source=preg_replace('/^<\?php\s*declare\(strict_types=1\);/','',$source);
function admin_layout_start($title,$key):void{echo '<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"></head><body><main class="container py-4">';}
function admin_layout_end():void{echo '</main></body></html>';}
$render=static function(array $query)use($pdo,$source):string{$_GET=['event_id'=>990001]+$query;$currentUser=['role'=>'admin'];ob_start();try{eval($source);return ob_get_contents();}finally{ob_end_clean();}};
$dir=$argv[1]??'';if($dir!==''&&(!is_dir($dir)||!str_starts_with(realpath($dir),'/tmp/')))throw new RuntimeException('Fixture directory must exist under /tmp');
foreach(['names'=>['view'=>'names'],'totals'=>['view'=>'totals'],'print-names'=>['view'=>'names','print'=>1],'print-totals'=>['view'=>'totals','print'=>1],'print-both'=>['view'=>'both','print'=>1]] as $name=>$query){
 $html=$render($query);reportCheck(!str_contains($html,'Withdrawn fixture')&&!str_contains($html,'Other event fixture'),'Wrong event/withdrawn entry included');
 reportCheck(str_contains($html,'4 attendees'),'Wrong saved attendee total');
 if(str_contains($name,'names')||$name==='print-both')foreach(['Alex','Beth','Cara','Old attendee','No nuts &lt;please&gt;','Gluten free'] as $value)reportCheck(str_contains($html,$value),'Named list lost '.$value);
 if(str_contains($name,'totals')||$name==='print-both'){reportCheck(str_contains($html,'Choice totals')&&str_contains($html,'Saturday')&&str_contains($html,'Sunday'),'Missing selection totals');preg_match('/aria-labelledby="choice-totals-heading"(.*?)<\/section>/s',$html,$totalsSection);reportCheck(!str_contains($totalsSection[1]??'','Saturday, Sunday'),'Combined choice counted instead of individual options');}
 if(isset($query['print']))reportCheck(!str_contains($html,'private@example.invalid')&&!str_contains($html,'£30.00'),'Venue print contains internal contact/price columns');
 if($name==='print-both')reportCheck(substr_count($html,'class="report-page"')===2,'Combined reports missing page separation');
 if($dir!=='')file_put_contents($dir.'/'.$name.'.html',$html);
}
$pdo->exec('UPDATE booking_items SET is_withdrawn=1');$empty=$render(['view'=>'names']);reportCheck(str_contains($empty,'No current attendee bookings'),'Empty report missing');
echo "Attendee reports passed: saved individual-option quantities, mixed/legacy attendees, separate dietary notes, named/venue/combined print outputs, withdrawn and other-event exclusion, privacy of venue prints and empty state. SQLite fixtures only.\n";
