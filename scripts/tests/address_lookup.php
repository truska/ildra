<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require dirname(__DIR__,2).'/ideal_postcodes.php';
function checkAddress(bool $ok,string $message):void {if (!$ok) throw new RuntimeException($message);}
$finds=0;$resolves=0;
$transport=static function(string $url,string $key) use (&$finds,&$resolves):string {
    checkAddress(str_starts_with($url,'https://api.ideal-postcodes.co.uk/v1/autocomplete/addresses'),'Unexpected upstream');
    if (str_contains($url,'?')) {
        $finds++;return json_encode(['code'=>2000,'result'=>['hits'=>[['id'=>'paf_fixture','suggestion'=>'1 Test Street, Belfast'],['id'=>'../../unsafe','suggestion'=>'Rejected ID']]]]);
    }
    $resolves++;return json_encode(['code'=>2000,'result'=>['line_1'=>'1 Test Street','line_2'=>'','line_3'=>'Test Village','post_town'=>'Belfast','postcode'=>'BT1 1AA']]);
};
$state=[];
$first=idealPostcodesAutocomplete($state,'find','1 Test','GBR','fixture',$transport);
checkAddress($first['status']==='ready'&&count($first['hits'])===1&&$finds===1&&$resolves===0,'Suggestions incurred a resolve or unsafe ID accepted');
checkAddress(idealPostcodesAutocomplete($state,'find','1 test','GBR','fixture',$transport)===$first&&$finds===1,'Repeated suggestion search not cached');
idealPostcodesAutocomplete($state,'find','1 Test','IRL','fixture',$transport);checkAddress($finds===2,'Irish search context not distinct');
idealPostcodesAutocomplete($state,'find','12','GBR','fixture',$transport);checkAddress($finds===2,'Short query reached provider');
idealPostcodesAutocomplete($state,'find','1 Test','OTHER','fixture',$transport);checkAddress($finds===2,'Unsupported country reached provider');
idealPostcodesAutocomplete($state,'resolve','paf_not_offered','GBR','fixture',$transport);checkAddress($resolves===0,'Unoffered address spent a credit');
$resolved=idealPostcodesAutocomplete($state,'resolve','paf_fixture','GBR','fixture',$transport);
checkAddress($resolved['address']==="1 Test Street\nTest Village\nBelfast"&&$resolved['postcode']==='BT1 1AA'&&$resolves===1,'Address resolution failed');
checkAddress(idealPostcodesAutocomplete($state,'resolve','paf_fixture','GBR','fixture',$transport)===$resolved&&$resolves===1,'Repeated selection spent another credit');
$limited=['offered'=>['paf_fixture'=>['expires'=>time()+100]],'window_resolve'=>time(),'count_resolve'=>20];
idealPostcodesAutocomplete($limited,'resolve','paf_fixture','GBR','fixture',$transport);checkAddress($resolves===1,'Paid request rate limit failed');
foreach ([static fn()=>false,static fn()=>'{bad json',static fn()=>'{"code":4011,"message":"private provider detail"}'] as $badTransport) {
    $empty=[];$failure=idealPostcodesAutocomplete($empty,'find','1 Test','GBR','fixture',$badTransport);
    checkAddress($failure['status']==='error'&&!str_contains($failure['message'],'private provider detail'),'Failure leaked or not handled');
}
$empty=[];checkAddress(idealPostcodesAutocomplete($empty,'find','1 Test','GBR','')['status']==='error','Missing credentials accepted');
$state['resolved']['paf_fixture']['expires']=time()-1;idealPostcodesAutocomplete($state,'resolve','paf_fixture','GBR','fixture',$transport);checkAddress($resolves===2,'Expired resolve cache not refreshed');
echo "PASS: free suggestions vs paid resolve, UK/Irish contexts, repeated-query/resolve caching, validation, offered-ID guard, paid limit, cache expiry and provider failures. No external requests.\n";
