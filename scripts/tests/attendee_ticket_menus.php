<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__,2).'/cms.php';
require dirname(__DIR__,2).'/email.php';
function menuCheck(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$tickets=[['value'=>'11','pricing_row_id'=>11,'code'=>'ADULT','label'=>'Adult Awards Dinner','price'=>25],['value'=>'12','pricing_row_id'=>12,'code'=>'CHILD','label'=>'Child fixture ticket','price'=>10]]; // Synthetic child price only.
$components=[
 ['id'=>1,'name'=>'Adult starter','input_kind'=>'choice_single','component_scope'=>'attendee','is_required'=>1,'options'=>[['id'=>101,'label'=>'Soup','note'=>'Vegetarian','price_adjustment'=>0]]],
 ['id'=>2,'name'=>'Adult main','input_kind'=>'choice_single','component_scope'=>'attendee','is_required'=>1,'options'=>[['id'=>201,'label'=>'Chicken','note'=>'','price_adjustment'=>3],['id'=>202,'label'=>'Vegetarian main','price_adjustment'=>0]]],
 ['id'=>3,'name'=>'Child main','input_kind'=>'choice_single','component_scope'=>'attendee','is_required'=>1,'options'=>[['id'=>301,'label'=>'Child meal fixture','price_adjustment'=>0]]],
 ['id'=>4,'name'=>'Shared dessert','input_kind'=>'choice_multiple','component_scope'=>'attendee','is_required'=>0,'options'=>[['id'=>401,'label'=>'Ice cream','price_adjustment'=>0]]],
 ['id'=>5,'name'=>'Parking','input_kind'=>'choice_multiple','component_scope'=>'booking','is_required'=>0,'options'=>[['id'=>501,'label'=>'Parking space','price_adjustment'=>2]]],
];
$form=[['type'=>'attendee_list','enabled'=>true],['type'=>'component','component_id'=>1,'enabled'=>true,'ticket_keys'=>['ADULT']],['type'=>'component','component_id'=>2,'enabled'=>true,'ticket_keys'=>['ADULT']],['type'=>'component','component_id'=>3,'enabled'=>true,'ticket_keys'=>['CHILD']],['type'=>'component','component_id'=>4,'enabled'=>true],['type'=>'component','component_id'=>5,'enabled'=>true]];
$per=attendee_components_for_form($components,$form);$perPerson=array_values(array_filter($per,static fn($c)=>$c['component_scope']==='attendee'));$perBooking=array_values(array_filter($per,static fn($c)=>$c['component_scope']==='booking'));
$posted=['contact_email'=>'fixture@example.invalid','contact_phone'=>'123','booking_choices'=>[5=>[501]],'attendees'=>[
 ['first_name'=>'Adult','last_name'=>'Fixture','ticket'=>'11','choices'=>[1=>101,2=>201,3=>['tampered-hidden-choice'],4=>[401]]],
 ['first_name'=>'Child','last_name'=>'Fixture','ticket'=>'12','choices'=>[1=>101,2=>201,3=>301]],
]];
$posted['attendees'][0]['dietary_requirements']='No nuts & please avoid <sesame>';
$posted['attendees'][1]['dietary_requirements']='Gluten free';
$alerts=[];$built=attendee_build_booking($posted,$tickets,$perPerson,$perBooking,$alerts);
menuCheck(!$alerts&&$built['price']==40,'Mixed tickets/menu adjustments/booking extras total incorrect: '.json_encode($alerts));
$meta=$built['metadata'];menuCheck(count($meta['attendees'])===2,'Mixed attendees missing');
menuCheck($meta['attendees'][0]['dietary_requirements']==='No nuts & please avoid <sesame>' && $meta['attendees'][1]['dietary_requirements']==='Gluten free','Dietary notes lost or mixed between attendees');
$withoutNotes=$posted;foreach($withoutNotes['attendees'] as &$person)unset($person['dietary_requirements']);unset($person);$errors=[];$plain=attendee_build_booking($withoutNotes,$tickets,$perPerson,$perBooking,$errors);menuCheck(!$errors&&$plain['price']===$built['price'],'Optional notes changed pricing');
foreach([str_repeat('x',1001),['bad'=>'array']] as $invalidNotes){$bad=$posted;$bad['attendees'][0]['dietary_requirements']=$invalidNotes;$errors=[];attendee_build_booking($bad,$tickets,$perPerson,$perBooking,$errors);menuCheck((bool)array_filter($errors,static fn($e)=>($e['field']??'')==='dietary_requirements'),'Malformed/long dietary notes accepted');}
menuCheck(str_contains(render_attendee_booking_summary($meta),'&lt;sesame&gt;')&&!str_contains(render_attendee_booking_summary($meta),'<sesame>'),'Dietary notes not escaped in saved summaries');
$maxNotes=$posted;$maxNotes['attendees'][0]['dietary_requirements']=str_repeat('é',1000);$errors=[];attendee_build_booking($maxNotes,$tickets,$perPerson,$perBooking,$errors);menuCheck(!$errors,'Valid 1000-character notes rejected');

menuCheck($meta['attendees'][0]['total']==28&&$meta['attendees'][1]['total']==10,'Per-attendee totals wrong');
menuCheck(array_column($meta['attendees'][1]['components'],'id')===[3],'Hidden adult choices leaked into child snapshot/price');
menuCheck($meta['attendees'][0]['ticket']['price']==25&&$meta['attendees'][1]['ticket']['price']==10,'Ticket price snapshots missing');
foreach(['missing','unknown','multiple','ticket'] as $case){$bad=$posted;
 if($case==='missing')unset($bad['attendees'][1]['choices'][3]);
 if($case==='unknown')$bad['attendees'][0]['choices'][1]=301;
 if($case==='multiple')$bad['attendees'][0]['choices'][2]=[201,202];
 if($case==='ticket')$bad['attendees'][1]['ticket']='999';
 $alerts=[];attendee_build_booking($bad,$tickets,$perPerson,$perBooking,$alerts);menuCheck((bool)$alerts,'Invalid applicable selection accepted: '.$case);
}
$legacyForm=[['type'=>'attendee_list','enabled'=>true]];$legacyComponents=attendee_components_for_form($components,$legacyForm);menuCheck(attendee_component_applies($legacyComponents[0],$tickets[1]),'Unrestricted legacy component behaviour changed');
$disabled=$form;$disabled[1]['enabled']=false;menuCheck(!in_array(1,array_column(attendee_components_for_form($components,$disabled),'id')),'Disabled component returned');
$none=$form;$none[1]['ticket_keys']=[];menuCheck(!attendee_component_applies(attendee_components_for_form($components,$none)[0],$tickets[0]),'Explicitly unassigned component visible');
$normalized=normalize_entry_form($form,$components,false);menuCheck($normalized[1]['ticket_keys']===['ADULT'],'Form normalization lost ticket mapping');
menuCheck(json_decode(json_encode($normalized),true)[3]['ticket_keys']===['CHILD'],'Copied form JSON lost ticket mapping');
$rideNormalized=normalize_entry_form($form,$components,true);menuCheck(!array_key_exists('ticket_keys',$rideNormalized[2]??[]),'Attendee rules leaked into ride form normalization');
$pricing=[['class_code'=>'ADULT','class_name'=>'Adult Awards Dinner','enabled'=>1],['class_code'=>'CHILD','class_name'=>'Child fixture ticket','enabled'=>1]];
$alerts=[];attendee_validate_ticket_rules($form,$pricing,$alerts);menuCheck(!$alerts,'Valid admin mappings rejected');
$badForm=$form;$badForm[1]['ticket_keys']=['MISSING'];$alerts=[];attendee_validate_ticket_rules($badForm,$pricing,$alerts);menuCheck((bool)$alerts,'Missing ticket mapping accepted');
$alerts=[];attendee_validate_ticket_rules($form,[...$pricing,$pricing[0]],$alerts);menuCheck((bool)$alerts,'Ambiguous ticket code accepted');
menuCheck(attendee_ticket_key(['class_code'=>'ADULT','id'=>999])===attendee_ticket_key($tickets[0]),'Replacing pricing row ID breaks mapping');
$lines=attendee_booking_summary_lines($meta);menuCheck(str_contains($lines[0],'Adult Awards Dinner (£25.00)')&&str_contains($lines[0],'Adult main: Chicken')&&str_contains($lines[1],'Child main: Child meal fixture'),'Saved ticket/menu display missing');
$historical=['attendees'=>[['name'=>'Legacy Attendee','ticket'=>['label'=>'Old ticket'],'components'=>[['label'=>'Old menu','value'=>[['label'=>'Original meal']]]]]]];
$old=attendee_booking_details($historical)[0];menuCheck($old['ticket']==='Old ticket'&&$old['choices']===['Old menu: Original meal']&&$old['ticket_price']===null,'Historical metadata changed');
$order=['booking_ref'=>'FIXTURE','created_at'=>'2026-12-07 12:00:00','contact_name'=>'Fixture','total'=>40,'items'=>[['event_title'=>'Fixture Dinner','booking_type'=>'dinner','price'=>40,'metadata'=>$meta]]];
$email=render_booking_confirmation_email($order,defaultSiteSettings(),[]);
foreach(['Adult Awards Dinner','Child fixture ticket','Chicken','Child meal fixture','£25.00','£10.00','No nuts & please avoid <sesame>','Gluten free'] as $expected)menuCheck(str_contains($email['text'],$expected),'Confirmation missing saved detail: '.$expected);
$dir=$argv[1]??'';
if($dir&&is_dir($dir)&&str_starts_with(realpath($dir),'/tmp/')){
    $root=dirname(__DIR__,2);$source=file_get_contents($root.'/event_attendees.php');
    foreach(['header','header_styles','alerts'] as $view)$source=str_replace("include __DIR__.'/views/$view.php';",'',$source);
    $source=str_replace('__DIR__',var_export($root,true),$source);
    $render=static function(?array $fixtureComponents=null)use($source,$components,$form,$tickets):string{$entryComponents=$fixtureComponents??$components;$entryForm=$form;$classOptions=$tickets;$event=['id'=>990001,'title'=>'Fixture Dinner','event_type_name'=>'Dinner'];$currentUser=['id'=>2,'first_name'=>'Adult','last_name'=>'Fixture','email'=>'fixture@example.invalid'];$basePath='';$navItemEventsUrl='/events';$isLoggedIn=true;$alerts=[];$eventImage=null;$eventImageBatch=null;$_SERVER['REQUEST_METHOD']='GET';$_POST=[];ob_start();eval(substr($source,5));return ob_get_clean();};
    file_put_contents($dir.'/attendee.html',$render());
    file_put_contents($dir.'/attendee-two-courses.html',$render(array_values(array_filter($components,static fn($c)=>$c['id']!==1))));
    // Exercise the actual POST controller with the same fixture catalogue and a session-only basket.
    $postSource=str_replace("header('Location: '.\$basePath.'/basket');exit;",'$redirected=true;return;',$source);
    $postController=static function(array $input,bool $open=true)use($postSource,$components,$form,$tickets):array{
        $entryComponents=$components;$entryForm=$form;$classOptions=$tickets;$event=['id'=>990001,'title'=>'Fixture Dinner','event_type_name'=>'Dinner'];$currentUser=['id'=>2,'first_name'=>'Adult','last_name'=>'Fixture'];
        $pdo=null;$basePath='';$navItemEventsUrl='/events';$isLoggedIn=true;$entriesAvailable=$open;$alerts=[];$basket=[];$redirected=false;$eventImage=null;$eventImageBatch=null;
        $_SERVER['REQUEST_METHOD']='POST';$_POST=['action'=>'add_attendee_booking']+$input;$_SESSION=[];
        ob_start();try{eval(substr($postSource,5));$html=ob_get_contents();}finally{ob_end_clean();}
        return ['redirected'=>$redirected,'basket'=>$basket,'alerts'=>$alerts,'html'=>$html];
    };
    $controllerResult=$postController($posted);menuCheck($controllerResult['redirected']&&$controllerResult['basket'][0]['price']==40,'Actual controller failed mixed booking');
    menuCheck($controllerResult['basket'][0]['metadata']['attendees'][1]['components'][0]['id']===3 && $controllerResult['basket'][0]['metadata']['attendees'][1]['dietary_requirements']==='Gluten free','Actual controller retained hidden menu');
    $badDietary=$posted;$badDietary['attendees'][0]['dietary_requirements']=str_repeat('x',1001);$invalid=$postController($badDietary);
    menuCheck(!$invalid['redirected']&&!$invalid['basket']&&str_contains($invalid['html'],'aria-invalid="true"')&&str_contains($invalid['html'],str_repeat('x',1001)),'Invalid notes not retained/highlighted or basket created');
    $closed=$postController($posted,false);menuCheck(!$closed['redirected']&&!$closed['basket'],'Closed event accepted attendees');
    menuCheck(render_attendee_booking_summary(['rider_name'=>'Ride fixture','class_label'=>'PR'])==='','Ride card gained attendee content');

    // Render the actual organiser report against saved synthetic snapshots, without touching live tables.
    $pdo=new PDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
    $pdo->exec('CREATE TABLE booking_items(id INTEGER,booking_id INTEGER,event_id INTEGER,is_withdrawn INTEGER,metadata TEXT)');
    $pdo->exec('CREATE TABLE bookings(new_id INTEGER,booking_ref TEXT,created_at TEXT,contact_name TEXT,contact_email TEXT,contact_phone TEXT)');
    $pdo->exec("INSERT INTO bookings VALUES(1,'FIXTURE','2026-12-07 12:00:00','Fixture','fixture@example.invalid','123')");$pdo->prepare('INSERT INTO booking_items VALUES(1,1,990001,0,?)')->execute([json_encode($meta)]);
    $report=file_get_contents($root.'/admin/attendee_report.php');$report=str_replace("require __DIR__ . '/_bootstrap.php';",'',$report);$report=str_replace('$event = $eventId ? fetchEventById($pdo, $eventId) : null;',"\$event=['id'=>990001,'title'=>'Fixture Dinner','form_profile'=>'attendees','event_date'=>'2027-01-01'];",$report);
    $report=str_replace('__DIR__',var_export($root.'/admin',true),$report);
    $currentUser=['role'=>'admin'];$_GET=['event_id'=>990001];
    function admin_layout_start($title,$key){echo '<html><body>';}
    function admin_layout_end(){echo '</body></html>';}
    ob_start();eval(substr($report,5));$reportHtml=ob_get_clean();file_put_contents($dir.'/report.html',$reportHtml);
    foreach(['Adult Fixture','Child Fixture','Chicken','Child meal fixture','£25.00','£10.00','£28.00','Dietary requirements','Gluten free','No nuts &amp; please avoid &lt;sesame&gt;'] as $expected)menuCheck(str_contains($reportHtml,$expected),'Attendee report missing saved detail: '.$expected);
    file_put_contents($dir.'/metadata.json',json_encode($meta,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
}
echo "PASS: mixed tickets/prices, applicable required/invalid choices, forged hidden choices ignored, snapshots, legacy/ride isolation, stable ticket keys, admin validation, saved confirmation and organiser report. No database writes or emails.\n";
