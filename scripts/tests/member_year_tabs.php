<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__,2).'/helpers.php';
function ensureMembershipTables($pdo):void{}
function fetchMemberships($pdo):array{return $GLOBALS['fixtureMemberships'];}
function fetchMembershipTypes($pdo,$published):array{return [];}
function admin_layout_start($title,$key):void{}
function admin_layout_end():void{}
function yearTabCheck(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
$source=file_get_contents(dirname(__DIR__,2).'/admin/members.php');
$source=str_replace("require __DIR__ . '/_bootstrap.php';",'',$source);
$source=str_replace('__DIR__',var_export(dirname(__DIR__,2).'/admin',true),$source);
$source=preg_replace('/^<\?php\s*declare\(strict_types=1\);/','',$source);
$fixtureMemberships=[];
foreach([[1,2026,'active','Current fixture'],[2,2027,'pending','Next fixture'],[3,2025,'expired','Old fixture'],[4,2026,'expired','Expired current fixture']] as [$id,$year,$status,$name])$fixtureMemberships[]=['id'=>$id,'member_id'=>$id,'member_name'=>$name,'membership_year'=>$year,'status'=>$status,'membership_type_id'=>0,'amount'=>0];
function renderMemberTabs(string $source,array $query):array{
    $pdo=null;$currentUser=['role'=>'manager'];$_SESSION=['membership_purchase_csrf'=>'fixture'];$_GET=$query;$_POST=[];$_SERVER['REQUEST_METHOD']='GET';
    ob_start();try{eval($source);$html=ob_get_contents();}finally{ob_end_clean();}
    return [$html,$activeMembershipTab,$membershipTabs];
}
[$html,$tab,$tabs]=renderMemberTabs($source,[]);
yearTabCheck($tab==='2027' && array_keys($tabs)===[2027,2026,'expired'],'Newest-first dynamic tabs wrong');
yearTabCheck(str_contains($html,'Next fixture')&&!str_contains($html,'Current fixture')&&!str_contains($html,'Old fixture'),'Default tab contains wrong rows');
[$html,$tab,$tabs]=renderMemberTabs($source,['tab'=>'2026']);
yearTabCheck(str_contains($html,'Current fixture')&&!str_contains($html,'Expired current fixture')&&!str_contains($html,'Next fixture'),'Expired/future rows leaked into year tab');
yearTabCheck(str_contains($html,'name="tab" value="2026"') && str_contains($html,'members.php?tab=2026">Clear Filters'),'Filter context lost');
[$html,$tab]=renderMemberTabs($source,['tab'=>'expired']);
yearTabCheck(str_contains($html,'Old fixture')&&str_contains($html,'Expired current fixture')&&!str_contains($html,'Next fixture')&&!str_contains($html,'>Current fixture<'),'Expired view incorrect');
[$html,$tab,$tabs]=renderMemberTabs($source,['tab'=>'2025']);yearTabCheck($tab==='2027','Unavailable year should fall back');
$fixtureMemberships=[$fixtureMemberships[0]];
[$html,$tab,$tabs]=renderMemberTabs($source,[]);yearTabCheck(array_keys($tabs)===[2026,'expired'] && $tabs['expired']['count']===0,'Empty historical year tabs created');
$fixtureMemberships[]=['id'=>10,'member_id'=>10,'member_name'=>'New 2028 fixture','membership_year'=>2028,'status'=>'pending','amount'=>0];
[$html,$tab,$tabs]=renderMemberTabs($source,[]);yearTabCheck($tab==='2028','New year tab not automatic');
$fixtureMemberships=[];[$html,$tab,$tabs]=renderMemberTabs($source,[]);yearTabCheck($tab==='expired'&&str_contains($html,'No memberships match these filters.'),'Empty state broken');
echo "Member year tabs: newest-first automatic years, expired exclusion, Expired-only view, counts, filter context, missing-year fallback and empty state passed.\n";
