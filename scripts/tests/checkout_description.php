<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404);exit; }
require_once dirname(__DIR__,2).'/checkout_fulfilment.php';
function checkoutDescriptionCheck(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}
$member=['booking_type'=>'membership','member_name'=>'Jane Example','membership_name'=>'Adult Annual','membership_year'=>2030];
$horse=['booking_type'=>'horse_logbook','horse_name'=>'Starlight','logbook_year'=>2030];
$event=['booking_type'=>'ride','event_title'=>'Autumn Ride','metadata'=>['rider_name'=>'Jane Example','horse_name'=>'Starlight']];
foreach ([
    [[$member],'Membership 2030'],
    [[$horse],'Logbook 2030'],
    [[$event],'Event: Autumn Ride (Jane Example / Starlight)'],
    [[$member,$horse,$event],'Membership 2030; Logbook 2030; Event: Autumn Ride (Jane Example / Starlight)'],
    [[['booking_type'=>'membership','metadata'=>['member_name'=>'Zoë Ó Néill','membership_year'=>2031]]],'Membership 2031'],
    [[['booking_type'=>'horse_logbook','metadata'=>['horse_name'=>'Étoile','logbook_year'=>2031]]],'Logbook 2031'],
    [[['booking_type'=>'membership'],['booking_type'=>'horse_logbook'],[]],'Membership; Logbook; Event: Event entry'],
] as [$items,$expected]) checkoutDescriptionCheck(basketCheckoutDescription(['booking_ref'=>'BK-FIXTURE123','items'=>$items])==='BK-FIXTURE123 | '.$expected,'Unexpected saved purchase summary');
checkoutDescriptionCheck(basketCheckoutDescription(['booking_ref'=>'BK-MULTI123','items'=>[$event,$event]])==='BK-MULTI123 | Event: Autumn Ride (Jane Example / Starlight)','Ride names retained in multi-item baskets');
checkoutDescriptionCheck(basketCheckoutDescription(['booking_ref'=>'BK-MULTI123','items'=>[$member,$member,$horse,$horse]])==='BK-MULTI123 | Membership 2030; Logbook 2030','Repeated annual product labels summarised once');
$secondRide=$event;$secondRide['event_title']='Winter Ride';
checkoutDescriptionCheck(basketCheckoutDescription(['booking_ref'=>'BK-MULTI123','items'=>[$event,$secondRide]])==='BK-MULTI123 | Event: Autumn Ride (Jane Example / Starlight); Event: Winter Ride (Jane Example / Starlight)','Different ride names retained');
$otherRider=$event;$otherRider['metadata']['rider_name']='Other Rider';
checkoutDescriptionCheck(basketCheckoutDescription(['booking_ref'=>'BK-MULTI123','items'=>[$event,$otherRider]])==='BK-MULTI123 | Event: Autumn Ride (Jane Example / Starlight); Event: Autumn Ride (Other Rider / Starlight)','Distinct rider entries remain distinct');
$unicode=$event;$unicode['event_title']='Été Ride';$unicode['metadata']=['rider_name'=>'Zoë Ó Néill','horse_name'=>'Étoile'];
checkoutDescriptionCheck(basketCheckoutDescription(['booking_ref'=>'BK-UNICODE1','items'=>[$unicode]])==='BK-UNICODE1 | Event: Été Ride (Zoë Ó Néill / Étoile)','Single-ride Unicode names retained');
$long=basketCheckoutDescription(['booking_ref'=>'BK-LONG1234','items'=>[['event_title'=>str_repeat('É',600)]]]);
checkoutDescriptionCheck(mb_strlen($long,'UTF-8')===500 && mb_check_encoding($long,'UTF-8') && str_starts_with($long,'BK-LONG1234 | ') && str_ends_with($long,'...'),'Bounded UTF-8 description retains booking reference');
$clean=basketCheckoutDescription(['booking_ref'=>'BK-CLEAN123','items'=>[['event_title'=>"Autumn\r\nRide\tFixture"]]]);
checkoutDescriptionCheck($clean==='BK-CLEAN123 | Event: Autumn Ride Fixture','Whitespace/control characters cleaned');
checkoutDescriptionCheck(substr_count(basketCheckoutDescription(['booking_ref'=>'BK-TWO12345','items'=>[$event,$event]]),'Autumn Ride')===1,'Repeated ride names are summarised once');
echo "Checkout descriptions passed: memberships, logbooks, events/mixed baskets, metadata fallbacks, Unicode, whitespace and length limits. No database or provider calls.\n";
