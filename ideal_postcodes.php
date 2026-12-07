<?php
declare(strict_types=1);

function idealPostcodesKey(?string $path = null): string
{
    // This private configuration is labelled text, not executable PHP.
    $path ??= __DIR__.'/../private/infox/infox.php';
    $contents = is_readable($path) ? (string)file_get_contents($path) : '';
    return preg_match('/\bak_[A-Za-z0-9_-]+\b/', $contents, $match) ? $match[0] : '';
}

function idealPostcodesRequest(string $path, string $key, ?callable $transport = null, string $origin = ''): ?array
{
    if ($key === '') return null;
    $url='https://api.ideal-postcodes.co.uk/v1/'.$path;
    if ($transport) $body=$transport($url,$key);
    else {
        $ch=curl_init($url);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>10,
            CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'Accept: application/json',...($origin!==''?['Origin: '.$origin,'Referer: '.$origin.'/']:[])],
            CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS]);
        $body=curl_exec($ch);curl_close($ch);
    }
    $data=is_string($body)?json_decode($body,true):null;
    return is_array($data)&&($data['code']??null)===2000&&is_array($data['result']??null)?$data['result']:null;
}

function idealPostcodesFailure(string $message = 'Address search is unavailable. Please enter the address manually.'): array
{
    return ['status'=>'error','message'=>$message];
}

/** Suggestions are free; only resolving a user-selected suggestion can spend a credit. */
function idealPostcodesAutocomplete(array &$state, string $action, string $value, string $country, string $key, ?callable $transport = null, string $origin = ''): array
{
    $now=time();$value=trim($value);
    foreach (['queries','resolved','offered'] as $bucket) {
        foreach (($state[$bucket]??[]) as $id=>$row) if (($row['expires']??0)<$now) unset($state[$bucket][$id]);
    }
    if (!in_array($action,['find','resolve'],true)) return idealPostcodesFailure();
    if ($action==='find') {
        if (!in_array($country,['GBR','IRL'],true)||mb_strlen($value)<3||mb_strlen($value)>200) return idealPostcodesFailure('Type at least three characters of an address or postcode.');
        $cacheKey=$country.':'.mb_strtolower(preg_replace('/\s+/u',' ',$value)??$value);
        if (isset($state['queries'][$cacheKey])) {
            $cached=$state['queries'][$cacheKey];
            foreach ($cached['result']['hits'] as $hit) $state['offered'][$hit['id']]=['expires'=>$cached['expires']];
            if (count($state['offered']??[])>1000) $state['offered']=array_slice($state['offered'],-1000,null,true);
            return $cached['result'];
        }
    } else {
        if (!preg_match('/^[A-Za-z0-9_-]{1,200}$/D',$value)) return idealPostcodesFailure();
        if (isset($state['resolved'][$value])) return $state['resolved'][$value]['result'];
        // Only IDs actually offered in this signed-in session can be resolved.
        if (!isset($state['offered'][$value])) return idealPostcodesFailure('Search again and select an address from the list.');
    }
    $limit=$action==='find'?300:20;
    if ($now-($state['window_'.$action]??0)>=600) {$state['window_'.$action]=$now;$state['count_'.$action]=0;}
    if (($state['count_'.$action]??0)>=$limit) return idealPostcodesFailure('Please wait before searching for more addresses, or enter it manually.');
    $state['count_'.$action]=($state['count_'.$action]??0)+1;
    $path=$action==='find'?'autocomplete/addresses?'.http_build_query(['query'=>$value,'context'=>$country,'limit'=>10])
        :'autocomplete/addresses/'.rawurlencode($value).'/gbr';
    $result=idealPostcodesRequest($path,$key,$transport,$origin);
    if ($result===null) return idealPostcodesFailure();
    if ($action==='find') {
        $hits=[];
        foreach (($result['hits']??[]) as $hit) {
            if (!is_array($hit)||!is_string($hit['id']??null)||!is_string($hit['suggestion']??null)||!preg_match('/^[A-Za-z0-9_-]{1,200}$/D',$hit['id'])) continue;
            $hits[]=['id'=>$hit['id'],'suggestion'=>$hit['suggestion']];
            $state['offered'][$hit['id']]=['expires'=>$now+1800];
            if (count($hits)>=100) break;
        }
        if (count($state['offered']??[])>1000) $state['offered']=array_slice($state['offered'],-1000,null,true);
        $response=['status'=>'ready','hits'=>$hits];
        if (count($state['queries']??[])>=100) array_shift($state['queries']);
        $state['queries'][$cacheKey]=['expires'=>$now+1800,'result'=>$response];
        return $response;
    }
    $lines=[];
    foreach (['line_1','line_2','line_3','post_town'] as $field) {
        $line=trim((string)($result[$field]??''));if ($line!=='') $lines[]=$line;
    }
    $postcode=trim((string)($result['postcode']??''));
    if (!$lines||$postcode==='') return idealPostcodesFailure();
    $response=['status'=>'ready','address'=>implode("\n",$lines),'postcode'=>$postcode];
    if (count($state['resolved']??[])>=100) array_shift($state['resolved']);
    $state['resolved'][$value]=['expires'=>$now+1800,'result'=>$response];
    return $response;
}
