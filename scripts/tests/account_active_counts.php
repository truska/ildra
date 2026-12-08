<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__,2).'/cms.php';
function activeCountCheck(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
$source=file_get_contents(dirname(__DIR__,2).'/account.php');$start=strpos($source,'// Count covered people/horses');$end=strpos($source,'$previousMembershipCount =',$start);$fragment=substr($source,$start,$end-$start);
$year=(int)date('Y');$siteSettings=['membership_next_year_from'=>'01-01'];
$activeMembershipPurchases=[['member_id'=>1,'membership_year'=>$year,'status'=>'active'],['member_id'=>1,'membership_year'=>$year+1,'status'=>'active']];
$userHorseLogbooks=[['horse_id'=>11,'status'=>'active'],['horse_id'=>11,'status'=>'active'],['horse_id'=>12,'status'=>'active'],['horse_id'=>12,'status'=>'expired']];
eval($fragment);activeCountCheck($activeMembershipCount===1&&$activeHorseLogbookCount===2,'Overlapping years double counted');
$activeMembershipPurchases[]=['member_id'=>2,'membership_year'=>$year,'status'=>'active'];$activeMembershipPurchases[]=['member_id'=>3,'membership_year'=>$year+2,'status'=>'pending'];
$userHorseLogbooks[]=['horse_id'=>13,'status'=>'pending'];eval($fragment);activeCountCheck($activeMembershipCount===2&&$activeHorseLogbookCount===2,'Additional person or pending coverage count wrong');
// January: expired prior-year rows drop out; only subjects with renewed coverage count.
$siteSettings=['membership_next_year_from'=>'11-01'];$january=new DateTimeImmutable(($year+1).'-01-01');
$members=[['member_id'=>1,'membership_year'=>$year,'status'=>'active'],['member_id'=>1,'membership_year'=>$year+1,'status'=>'active']];
$covered=array_filter($members,static fn($r)=>membership_purchase_is_current($r,$siteSettings,$january));activeCountCheck(count(array_unique(array_column($covered,'member_id')))===1,'January membership count wrong');
$horses=[['horse_id'=>11,'valid_year'=>$year,'status'=>'active'],['horse_id'=>11,'valid_year'=>$year+1,'status'=>'active'],['horse_id'=>12,'valid_year'=>$year,'status'=>'active']];
$covered=array_filter($horses,static fn($r)=>calc_logbook_status($r,$siteSettings,$january)==='active');activeCountCheck(count(array_unique(array_column($covered,'horse_id')))===1,'Unrenewed horse incorrectly counted in January');
$activeMembershipPurchases=[];$userHorseLogbooks=[];eval($fragment);activeCountCheck($activeMembershipCount===0&&$activeHorseLogbookCount===0,'Empty summary wrong');
echo "Account counts: unique covered people/horses, overlapping annual records, extra people, future pending coverage, January expiry and empty state passed.\n";
