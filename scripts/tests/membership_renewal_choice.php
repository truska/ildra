<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__, 2) . '/cms.php';
function choiceCheck(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$types = [
    ['id'=>1,'name'=>'Adult Membership','type'=>'senior','status'=>'published'],
    ['id'=>2,'name'=>'Child Membership','type'=>'junior','status'=>'published'],
];
$source = file_get_contents(dirname(__DIR__, 2) . '/account.php');
$start = strpos($source, '$renewalState = membership_renewal_state($purchaseYear');
$end = strpos($source, '$membershipDetails = [', $start);
choiceCheck($start !== false && $end !== false, 'Actual renewal fragment missing');
$fragment = substr($source, $start, $end-$start);
$checks=0;
foreach ([false,true] as $isPrevious) {
    foreach ([null,0,999,1] as $typeId) {
        $purchase=['membership_type_id'=>$typeId,'membership_name'=>'Adult Membership','membership_type_key'=>'senior'];
        $purchaseYear=(int)date('Y')-1;
        $hasRenewed=false;$memberId=17;$basePath='';$siteSettings=[];$renewalMembershipTypes=$types;
        eval($fragment);
        choiceCheck(!$renewDisabled, 'Renewal wrongly disabled for missing/deleted category');
        $expected='/memberships?member_id=17'.($typeId===1?'&membership_type_id=1#membership-type-1':'');
        choiceCheck($renewUrl===$expected,'Incorrect choice route or guessed category');
        $checks++;
    }
}
foreach ([2027,2028,2029,2030] as $year) {
    $state=membership_renewal_state($year-1,['membership_next_year_from'=>'11-01'],new DateTimeImmutable(($year-1).'-11-01'));
    choiceCheck($state['action_enabled'] && $state['action_label']==='Renew','Future-year renewal failed');
    choiceCheck(membership_renewal_type(['membership_type_id'=>null],$types)===null,'Missing type guessed');
    choiceCheck(membership_renewal_type(['membership_type_id'=>999,'membership_type_key'=>'senior','membership_name'=>'Adult Membership'],$types)===null,'Deleted type guessed from category/name');
    $checks++;
}
choiceCheck(membership_renewal_type(['membership_type_id'=>1],[array_replace($types[0],['status'=>'draft'])])===null,'Draft preselected');
choiceCheck(membership_renewal_type(['membership_type_id'=>1],[array_replace($types[0],['admin_allocation_only'=>1])])===null,'Admin-only type preselected');
$isPrevious=false;$purchaseYear=(int)date('Y')-1;$purchase=['membership_type_id'=>null];$hasRenewed=false;$memberId=17;$basePath='';$siteSettings=[];$renewalMembershipTypes=[];
eval($fragment);choiceCheck(!$renewDisabled && $renewUrl==='/memberships?member_id=17','No categories should open availability page');
$isPrevious=true;$hasRenewed=true;eval($fragment);choiceCheck($renewDisabled,'Renewed history incorrectly enabled');
foreach ([['2026-10-31',2026],['2026-11-01',2027],['2026-12-08',2027],['2027-10-31',2027],['2027-11-01',2028]] as [$date,$year]) {
    $state=membership_renewal_state($year,['membership_next_year_from'=>'11-01'],new DateTimeImmutable($date));
    choiceCheck($state['label']==='['.$year.']' && !$state['action_enabled'],'Visible validity year or renewal eligibility wrong');
}
$accountSource=file_get_contents(dirname(__DIR__,2).'/account.php');
foreach(['membershipState','archivedMembershipState'] as $variable) {
    choiceCheck(str_contains($accountSource,'class="small ms-1"><?php echo h($'.$variable."['label']);"),'Membership year is hidden in Account table');
}
echo "Membership renewal choice: $checks missing/existing/deleted-category and future-year cases, actual Account link rendering, draft/admin-only exclusion and renewed-history protection passed.\n";
