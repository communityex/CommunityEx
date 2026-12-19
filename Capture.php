<?php
declare(strict_types=1);

// Only the CLI operator supplies the API origin. Never follow a URL inside an API response.
function apiRequest(string $url,string $key): array {
    $ch=curl_init($url);
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT=>15, CURLOPT_TIMEOUT=>120,
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_HTTPAUTH=>CURLAUTH_BASIC, CURLOPT_USERPWD=>$key.':',
        CURLOPT_HTTPHEADER=>['Accept: application/json'], CURLOPT_USERAGENT=>'CommunityEx/'.VERSION
    ]);
    $response=curl_exec($ch);
    $status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    ensure($status===200 && is_string($response),'Invision REST request failed (HTTP '.$status.', cURL '.curl_errno($ch).'). Check your URL, TLS and GET permissions.');
    $data=json_decode($response,true,128,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);
    ensure(is_array($data) && !isset($data['errorCode']),'Unexpected REST response.');
    return $data;
}
function apiRows(string $endpoint,callable $fetch): Generator {
    $total=null;
    $count=0;
    $last=null;
    for ($page=1;;$page++) {
        $payload=$fetch($endpoint.'?page='.$page.'&perPage=50');
        $list=$payload['results']??$payload;
        ensure(is_array($list) && array_is_list($list),"Expected results at $endpoint.");
        $pages=(int)($payload['totalPages']??1);
        if (isset($payload['totalResults'])) {
            $total??=(int)$payload['totalResults'];
            ensure((int)$payload['totalResults']===$total,"Source changed during $endpoint. Capture a frozen snapshot.");
            if (!isset($payload['totalPages'])) $pages=(int)ceil($total/max(1,(int)($payload['perPage']??50)));
        }
        ensure((int)($payload['page']??$page)===$page && $page<=max(1,$pages),'Inconsistent page count.');
        $fingerprint=hash('sha256',json_encode($list,JSON_THROW_ON_ERROR));
        ensure($last!==$fingerprint && ($list || $page===1 && $pages<=1),"Repeated or empty page at $endpoint.");
        $last=$fingerprint;
        foreach ($list as $item) {
            ensure(is_array($item),'Bad record in '.$endpoint);
            // REST extensions may use their own units and unlimited sentinels.
            // Only our SQL adapter can supply normalized Invision group quotas.
            if ($endpoint==='/core/groups' && (array_key_exists('limits',$item) || array_key_exists('limitsReview',$item))) {
                unset($item['limits']);
                $item['limitsReview']=['unsupported-scope'];
            }
            yield $item;
            $count++;
        }
        if ($page>=$pages) break;
    }
    ensure($total===null || $total===$count,"Count mismatch at $endpoint.");
}
function snapshotFile(string $dir,string $type,iterable $items): array {
    $path=$dir.'/'.$type.'.jsonl';
    $fp=fopen($path,'xb');
    ensure($fp!==false,'Cannot create snapshot file.');
    $count=0;
    try {
        foreach ($items as $row) {
            $line=json_encode($row,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
            ensure(fwrite($fp,$line)===strlen($line),'Short write during capture.');
            $count++;
        }
    } finally {fclose($fp);}
    return ['rows'=>$count,'sha256'=>hash_file('sha256',$path)];
}
function capture(string $version,string $origin,string $dir,bool $messages,?callable $fetch=null): void {
    ensure(in_array($version,['4','5'],true),'Choose source version 4 or 5.');
    $u=parse_url($origin);
    ensure(($u['scheme']??'')==='https' && !empty($u['host']) && !array_intersect(['pass','user','query','fragment'],array_keys($u)),'Supply an HTTPS API root without credentials or query.');
    $origin=rtrim($origin,'/');
    if (!$fetch) {
        $key=getenv('CX_API_KEY');
        ensure(extension_loaded('curl') && $key && !str_contains($key,':'),'Enable cURL and set CX_API_KEY.');
        $fetch=fn($path)=>apiRequest($origin.$path,$key);
    }
    ensure($dir!=='' && !file_exists($dir),'Supply a new directory outside the web root.');
    ensure(mkdir($dir,0700,true),'Cannot create snapshot directory.');
    $real=realpath($dir);
    ensure($real && !str_starts_with(strtolower($real.DIRECTORY_SEPARATOR),strtolower(__DIR__.DIRECTORY_SEPARATOR.'public'.DIRECTORY_SEPARATOR)),'Cannot store a snapshot under public.');
    $manifest=['format'=>1,'source'=>$origin,'version'=>(int)$version,'files'=>[]];
    $paths=['groups'=>'/core/groups','members'=>'/core/members','forums'=>'/forums/forums','topics'=>'/forums/topics','posts'=>'/forums/posts'];
    if ($messages) $paths['conversations']='/core/messages';
    foreach ($paths as $kind=>$endpoint) {
        $manifest['files'][$kind]=snapshotFile($dir,$kind,apiRows($endpoint,$fetch));
        echo $kind.': '.$manifest['files'][$kind]['rows']."\n";
    }
    if ($messages) {
        $replies=(function() use ($dir,$fetch){
            foreach (readLines($dir.'/conversations.jsonl') as $thread) {
                $id=(int)$thread['id'];
                foreach (apiRows('/core/messages/'.$id.'/replies',$fetch) as $reply) {
                    $reply['conversation']=$id;
                    yield $reply;
                }
            }
        })();
        $manifest['files']['messages']=snapshotFile($dir,'messages',$replies);
    }
    $json=json_encode($manifest,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
    ensure(file_put_contents($dir.'/manifest.json',$json)===strlen($json),'Cannot save manifest.');
}
