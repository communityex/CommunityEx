<?php
declare(strict_types=1);
require_once __DIR__.'/RssImport.php';

// The operator supplies exact source URLs outside the web root. A forum
// account cannot turn the worker into an arbitrary network client.
function rssHost(string $url): string {
    ensure(strlen($url)<=1024 && preg_match('~^https://([a-z0-9.-]+)(?:/[^\x00-\x20\x7F\\\\#]*)?$~D',$url,$m)
        && filter_var($m[1],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
        && preg_match('/\.[a-z]{2,}$/D',$m[1]) && !preg_match('/\.(local|localhost|internal)$/D',$m[1]),'Expected a public HTTPS feed URL.');
    return $m[1];
}
function rssSources(): array {
    $path=dataDir().'/rss-sources.json';
    if (!is_file($path)) return [];
    $raw=@file_get_contents($path,false,null,0,32769);
    ensure(is_string($raw) && strlen($raw)<=32768,'Review the RSS source file.');
    $sources=json_decode($raw,true,3);
    ensure(is_array($sources) && count($sources)<=32,'Review the RSS source list.');
    foreach ($sources as $name=>$url) {
        ensure(is_string($name) && preg_match('/^[a-zA-Z][a-zA-Z0-9 _-]{0,59}$/D',$name) && is_string($url),'Review the RSS source names.');
        rssHost($url);
    }
    return $sources;
}
function rssFetch(string $url): string {
    $host=rssHost($url);
    ensure(extension_loaded('curl'),'Enable PHP cURL.');
    $ip=@gethostbyname($host);
    ensure(filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_GLOBAL_RANGE),'No public IPv4 feed address.');
    // Pin the validated address for the whole transfer while retaining TLS
    // hostname verification. No redirects, ambient proxies or cookies.
    $client=curl_init($url);
    $xml='';
    ensure(curl_setopt_array($client,[
        CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_RESOLVE=>["$host:443:$ip"],CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>12,
        CURLOPT_USERAGENT=>'CommunityEx RSS reader',CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk) use (&$xml): int {
            if (strlen($chunk)+strlen($xml)>524288) return 0;
            $xml.=$chunk;
            return strlen($chunk);
        }
    ]),'Cannot configure feed reader.');
    ensure(curl_exec($client)===true && curl_getinfo($client,CURLINFO_RESPONSE_CODE)===200,'Feed download failed.');
    return $xml;
}
// Tie each option to the source or audience actually shown to the operator.
// A new address under the same label or a changed ancestor requires review.
function rssOption(string $key,string $snapshot): string {
    return $key.':'.hash_hmac('sha256',$key."\0".$snapshot,$_SESSION['csrf']);
}
function rssScheduleAction(string $action,int $id,int $uid): string {
    if ($action==='rss-unsubscribe') {
        ensure(query('DELETE FROM rss_schedules WHERE id=?',[$id])->rowCount()===1,'Unknown subscription.');
        audit($uid,"Removed RSS subscription #$id");
    } else {
        ensure(!Assurance::restricted() && isset($_POST['consent']),'Confirm automatic publication first.');
        $sources=rssSources();
        $source=field('source',125);
        $destination=field('destination',84);
        $name=explode(':',$source,2)[0];
        $board=(int)explode(':',$destination,2)[0];
        $hours=field('hours',2);
        ensure(isset($sources[$name]) && in_array($hours,['1','6','24'],true),'Review source and interval.');
        $dest=rssDestination($board);
        ensure(hash_equals(rssOption($name,$sources[$name]),$source)
            && hash_equals(rssOption((string)$board,$dest['hash']),$destination),
            'The feed or destination changed. Reload and review the subscription.',409);
        $actor=one("SELECT version FROM users WHERE id=? AND blocked=0 AND role='admin'",[$uid]);
        ensure($actor && (int)value('SELECT count(*) FROM rss_schedules')<32,'Review accounts and active subscriptions.');
        ensure(!value('SELECT 1 FROM rss_schedules WHERE source=? AND board=?',[$name,$board]),'This feed is already subscribed.');
        $id=add('rss_schedules',['actor'=>$uid,'version'=>$actor['version'],'board'=>$board,'source'=>$name,
            'hours'=>(int)$hours,'fingerprint'=>hash('sha256',$sources[$name]."\0".$dest['hash'])]);
        audit($uid,"Enabled RSS subscription #$id for board #$board");
    }
    $_SESSION['notice']='RSS subscriptions updated.';
    return '?p=rss-import';
}
function rssSchedulesPage(): void {
    echo '<section class="card pad stack"><h2>Automatic updates</h2>';
    echo '<p>Choose how to check approved feeds on the <a href="?p=tasks">Scheduled tasks</a> page.</p>';
    foreach (rows('SELECT * FROM rss_schedules ORDER BY id') as $r) {
        echo '<div class="stat row"><span class="grow"><b>'.esc($r['source']).'</b> → Forum #'.$r['board'].' · every '.$r['hours'].' h<br>'.
            esc($r['result']).($r['checked']?' · '.gmdate('Y-m-d H:i',$r['checked']).' UTC':'').'</span>'.
            actionBtn('rss-unsubscribe',$r['id'],'Stop updates').'</div>';
    }
    try {$sources=rssSources();} catch(Problem) {$sources=[];}
    if (!$sources || Assurance::restricted()) {
        echo '<p>Automatic publishing is off. In standard mode an operator can register trusted feeds in the private rss-sources.json file.</p></section>';
        return;
    }
    $choices=[];
    foreach (boardTree() as $id=>$b) {
        if (in_array($b['kind'],['category','redirect'],true)) continue;
        try {$dest=rssDestination($id);} catch(Problem) {continue;}
        $choices[rssOption((string)$id,$dest['hash'])]=$dest['label'].' #'.$id.($dest['public']?' · Public':' · Limited audience');
    }
    $names=[];
    foreach ($sources as $key=>$url) $names[rssOption($key,$url)]=$key.' · '.rssHost($url);
    echo form('rss-subscribe').'<label>Approved feed<select required name="source"><option value="">Choose a feed</option>'.options($names,'').'</select></label>'.
        '<label>Destination<select required name="destination"><option value="">Choose a forum</option>'.options($choices,'').'</select></label>'.
        '<label>Refresh<select name="hours">'.options([1=>'Hourly',6=>'Every six hours',24=>'Daily'],24).'</select></label>'.
        box('consent','I have permission to repost this feed. Publish current and future entries as topics under my name without individual review.',false).
        '<button class="primary">Start automatic updates</button></form></section>';
}
function rssSubscriptionUrl(array $r): string {
    $url=rssSources()[$r['source']]??'';
    ensure($url!=='' && !Assurance::restricted() && setting('maintenance')!=='1' &&
        value("SELECT 1 FROM users WHERE id=? AND version=? AND blocked=0 AND role='admin'",[$r['actor'],$r['version']]) &&
        hash_equals($r['fingerprint'],hash('sha256',$url."\0".rssDestination($r['board'])['hash'])),'Review the subscription.');
    return $url;
}
function rssRefresh(?callable $reader=null): array {
    ensure(PHP_SAPI==='cli' || ($reader===null && class_exists(ScheduledTasks::class,false) && ScheduledTasks::executing('rss')),'Use the command line.');
    $result=['checked'=>0,'published'=>0,'failed'=>0];
    if (Assurance::restricted() || setting('maintenance')==='1') return $result;
    foreach (rows('SELECT * FROM rss_schedules WHERE due<=? ORDER BY due,id LIMIT '.(PHP_SAPI==='cli'?10:1),[time()]) as $r) {
        $id=$r['id'];
        $now=time();
        if (!query('UPDATE rss_schedules SET due=?,checked=?,result=? WHERE id=? AND due<=?',
            [$now+3600*$r['hours'],$now,'Checking',$id,$now])->rowCount()) continue;
        $result['checked']++;
        try {
            $url=rssSubscriptionUrl($r);
            $items=rssParse(($reader??'rssFetch')($url));
            // The subscription, operator file, actor and audience can change
            // while the request is in flight. Validate again under a write lock.
            $result['published']+=atomic(static function() use ($id,$items,$r) {
                ensure(value('SELECT 1 FROM rss_schedules WHERE id=?',[$id]),'Subscription removed.');
                rssSubscriptionUrl($r);
                [$limit]=function_exists('floodRule')?floodRule('publish'):[RSS_BATCH_SIZE];
                $pending=array_slice(rssPending($r['board'],$items),0,min(RSS_BATCH_SIZE,$limit?:RSS_BATCH_SIZE));
                $count=$pending?rssPublish($r['board'],$r['actor'],$pending):0;
                query('UPDATE rss_schedules SET result=? WHERE id=?',["Published $count",$id]);
                if ($count) audit($r['actor'],"RSS subscription #$id created $count topics");
                return $count;
            });
        } catch (Throwable $error) {
            // Several subscriptions may share an administrator's publishing
            // allowance. Retry the rolled-back batch after the rate window
            // instead of starving a later feed for an entire day.
            if ($error instanceof Problem && $error->getCode()===429) {
                $window=function_exists('floodRule')?floodRule('publish')[1]:60;
                query('UPDATE rss_schedules SET due=?,result=? WHERE id=?',
                    [time()+max(1,$window),'Waiting for publishing allowance',$id]);
                continue;
            }
            // Raw feed content and provider errors never enter staff logs.
            query('UPDATE rss_schedules SET result=? WHERE id=?',['Review feed, account and forum permissions',$id]);
            $result['failed']++;
        }
    }
    return $result;
}
