<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/tests.php';
require_once __DIR__.'/ChatSchema.php';
require_once __DIR__.'/VoiceCalls.php';

// Signalling and transport authorization only. The loopback fixture has no
// external relay, microphone access or real media. Packets contain test bytes.
function signalTest(TestClient $client,int $id,string $key,string $command,array $data=[],int $status=200): array {
    $body=$client->action('chat-call',compact('id','key','command')+$data,$status);
    check((bool)preg_match('/Cache-Control:[^\r\n]*no-store/i',$client->headers),'private call response');
    if ($status!==200) {
        check(!str_contains($body,'"audio":') && !str_contains($body,'"sdp":') && !str_contains($body,'"tag":') &&
            !str_contains($body,'"configuration":'),'refusal omits call data');
        return [];
    }
    check(stripos($client->headers,'Content-Type: application/json')!==false &&
        stripos($client->headers,'X-Robots-Tag: noindex')!==false,'private JSON endpoint');
    $reply=json_decode($body,true,8,JSON_THROW_ON_ERROR);
    check(isset($reply['state']) && !str_contains($body,$key) && !str_contains($body,$client->csrf),'no session bindings in payload');
    return $reply;
}
function syntheticAudioDescription(string $setup): string {
    return implode("\r\n",[
        'v=0','o=- 12345 1 IN IP4 127.0.0.1','s=-','t=0 0','m=audio 9 UDP/TLS/RTP/SAVPF 111',
        'c=IN IP4 0.0.0.0','a=rtcp-mux','a=setup:'.$setup,'a=mid:0','a=sendrecv',
        'a=ice-ufrag:abcd','a=ice-pwd:'.str_repeat('x',24),
        'a=fingerprint:sha-256 '.implode(':',array_fill(0,32,'AA')),
        'a=candidate:1 1 UDP 3000 127.0.0.1 30100 typ host',
        'a=rtpmap:111 opus/48000/2','a=end-of-candidates',''
    ]);
}
ensure(is_file(__DIR__.'/public/index.php'),'Run php console.php build first.');
$site=sys_get_temp_dir().'/communityex-signal-'.bin2hex(random_bytes(10));
ensure(mkdir($site,0700),'Cannot create a private test directory.');
try {
    foreach (['CX_DATA'=>$site,'CX_LOCAL_ONLY'=>'1','CX_DB_DRIVER'=>'sqlite','CX_CAPTCHA_MODE'=>'off',
        'CX_SECURITY_PROFILE'=>'standard','CX_HTTPS'=>null,'CX_CHALLENGE_LOGIN'=>null,'CX_TURN_URL'=>null,
        'CX_TURN_SECRET'=>null,'CX_TURN_RELAY_IPS'=>null,'CX_AUDIT_KEY'=>null] as $k=>$v)
        putenv($v===null?$k:$k.'='.$v);
    $db=connect(true);
    chatInstall($db);
    callRevoke();
    callRevoke(1);
    check(!is_dir($site.'/voice-relay'),'management leaves unused call storage untouched');
    $password=bin2hex(random_bytes(20));
    $hash=passwordFor($password);
    foreach (['owner','helper','alice','ben','cora','dora','evan','frank','grace'] as $index=>$name)
        add('users',['name'=>$name,'email'=>$name.'@example.test','role'=>['admin','moderator'][$index]??'member',
            'password'=>$hash,'joined'=>time()-864000]);
    withServer($site,static function(string $base) use ($password,$site) {
        $login=static function(string $name,bool $unlock=false) use ($base,$password): TestClient {
            $client=new TestClient($base,$unlock);
            $client->request('?p=login');
            $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
            $client->request();
            return $client;
        };
        $guest=new TestClient($base,false);
        $guest->request();
        $owner=$login('owner',true);
        $lockedOwner=$login('owner');
        $mod=$login('helper');
        $alice=$login('alice');
        $ben=$login('ben');
        $otherBen=$login('ben');
        $cora=$login('cora');
        $dora=$login('dora');
        $evan=$login('evan');
        $frank=$login('frank');
        $grace=$login('grace');
        [$a,$b,$c,$d,$e,$f,$g]=array_map(static fn()=>bin2hex(random_bytes(24)),range(1,7));
        $policy=['enabled'=>'on','direct'=>'on','slow'=>'0','retention'=>'30'];
        $host=['calls'=>'on','transport'=>'host']+$policy;
        $settings=static fn(array $options)=>$owner->action('chat-settings',$options);
        $general=(int)value("SELECT id FROM chat_rooms WHERE kind='members'");
        signalTest($guest,$general,$a,'status',[],403);
        signalTest($alice,$general,$a,'status',[],403);
        foreach ([$alice,$mod,$lockedOwner] as $observer) $observer->action('chat-settings',$host,403);
        $owner->action('chat-settings',['transport'=>'invalid']+$host,422);
        $owner->action('chat-settings',['transport'=>'turn']+$host,422);
        $settings($policy);
        $direct=static function(TestClient $client,string $peer): int {
            $client->action('chat-direct',['name'=>$peer]);
            check((bool)preg_match('/[?]p=chat&id=(\d+)$/D',$client->location,$m),'created direct chat');
            return (int)$m[1];
        };
        $ab=$direct($alice,'ben');
        $ac=$direct($alice,'cora');
        $de=$direct($dora,'evan');
        $fg=$direct($frank,'grace');
        $room='?p=chat&id='.$ab;
        check(!str_contains($alice->request($room),'data-call '),'calls off by default');
        signalTest($alice,$ab,$a,'status',[],403);
        $settings($host);
        check(setting('chat_calls')==='1' && setting('chat_transport')==='host','host relay enabled');
        $callSetup=$owner->request('?p=chat-admin');
        check(str_contains($callSetup,'name="transport"') && str_contains($callSetup,'id="call-setup"') &&
            str_contains($callSetup,'Setup needed for TURN only') && str_contains($callSetup,'CX_TURN_RELAY_IPS') &&
            str_contains($callSetup,'CX_TURN_SECRET'),'administrator can identify missing relay settings and use the host instead');
        $roomPage=$alice->request($room);
        check(str_contains($roomPage,'data-call ') && str_contains($roomPage,'data-mode="host"') &&
            str_contains($roomPage,'data-mute') && str_contains($roomPage,'data-end'),'host controls');
        check(stripos($alice->headers,'microphone=(self)')!==false,'chat microphone policy');
        $alice->request();
        check(stripos($alice->headers,'microphone=()')!==false,'ordinary page microphone blocked');
        check(!str_contains($alice->request('?p=chat&id='.$general),'data-call '),'no calls in shared room');
        signalTest($alice,$general,$a,'status',[],403);
        signalTest($alice,0,$a,'status',[],403);
        signalTest($alice,$ab,'bad','status',[],403);
        signalTest($alice,$ab,$a,'bogus',[],400);
        $alice->request('',['csrf'=>'stale','action'=>'chat-call','id'=>$ab,'command'=>'status','key'=>$a],403);
        check(signalTest($alice,$ab,$a,'status')===['state'=>'idle'],'no pending call');
        $hostMode=['mode'=>'host'];
        // A declined invitation cannot be resurrected with its old tag.
        $ring=signalTest($alice,$ab,$a,'invite',$hostMode);
        check($ring['state']==='ringing' && $ring['caller']===true && strlen($ring['tag'])===32,'initial ring');
        $first=['tag'=>$ring['tag']]+$hostMode;
        check(signalTest($ben,$ab,$b,'status')===['state'=>'incoming','tag'=>$ring['tag'],'mode'=>'host'],'incoming');
        signalTest($alice,$ab,$a,'media',$first+['packet'=>base64_encode('AA')],409);
        signalTest($ben,$ab,$b,'accept',['tag'=>str_repeat('z',32)]+$hostMode,409);
        check(signalTest($ben,$ab,$b,'decline',$first)===['state'=>'idle'],'declined');
        check(signalTest($alice,$ab,$a,'status')===['state'=>'idle'],'caller sees decline');
        $ring=signalTest($alice,$ab,$a,'invite',$hostMode);
        $second=['tag'=>$ring['tag']]+$hostMode;
        check($first['tag']!==$second['tag'],'fresh call tags');
        signalTest($ben,$ab,$b,'accept',$first,409);
        signalTest($ben,$ab,$b,'accept',['mode'=>'direct']+$second,409);
        foreach ([$mod,$owner,$lockedOwner,$cora] as $observer) {
            signalTest($observer,$ab,$b,'status',[],404);
            signalTest($observer,$ab,$b,'accept',$second,404);
            signalTest($observer,$ab,$b,'media',$second,404);
            signalTest($observer,$ab,$b,'end',$second,404);
        }
        check(signalTest($cora,$ac,$c,'status')===['state'=>'idle'],'separate room sees no invitation');
        check(signalTest($cora,$ac,$c,'accept',$second)===['state'=>'idle'],'another room cannot accept this invitation');
        signalTest($cora,$ac,$c,'invite',$hostMode,409);
        $active=signalTest($ben,$ab,$b,'accept',$second);
        check($active['state']==='active' && $active['caller']===false && !isset($active['configuration']),'consenting peer connected');
        check(signalTest($otherBen,$ab,$b,'status')===['state'=>'busy'],'another browser sees no tag');
        check(signalTest($ben,$ab,$c,'status')===['state'=>'busy'],'different tab key');
        signalTest($otherBen,$ab,$b,'media',$second,403);
        signalTest($otherBen,$ab,$b,'end',$second,403);
        signalTest($alice,$ab,$a,'sdp',$second+['sdp'=>syntheticAudioDescription('actpass')],422);
        foreach (['!!!',base64_encode('x'),base64_encode('xx')."\n",str_repeat('A',64004)] as $bad)
            signalTest($alice,$ab,$a,'media',$second+['packet'=>$bad],422);
        $packet=base64_encode(random_bytes(48000));
        $earlier=base64_encode(random_bytes(8));
        $latest=base64_encode(random_bytes(80));
        foreach ([$earlier,$packet,$latest] as $chunk) {
            $sender=signalTest($alice,$ab,$a,'media',$second+['packet'=>$chunk]);
            check($sender['audio']===[],'no audio reflected to sender');
        }
        $file=$site.'/voice-relay/'.$ab.'.call';
        $raw=file_get_contents($file);
        check(!str_contains($raw,$earlier) && !str_contains($raw,$a) && !str_contains($raw,$alice->csrf) &&
            strlen($raw)<400000,'queue bound and key privacy');
        check(!str_contains($ben->request($room),$latest) && !str_contains($ben->request('?p=chat-poll&id='.$ab),$latest),
            'media stays off chat pages and polls');
        $state=signalTest($ben,$ab,$b,'status');
        check($state['state']==='active' && !isset($state['audio']),'status does not consume audio');
        $received=signalTest($ben,$ab,$b,'media',$second);
        check($received['audio']===[$packet,$latest],'two latest packets in order');
        check(signalTest($ben,$ab,$b,'media',$second)['audio']===[],'queued audio is consumed once');
        signalTest($ben,$ab,$b,'media',$second+['packet'=>$latest]);
        check(signalTest($alice,$ab,$a,'media',$second)['audio']===[$latest],'reverse audio');
        check(signalTest($ben,$ab,$b,'end',$second)===['state'=>'idle'],'hang up');
        clearstatcache();
        check(!is_file($file) && signalTest($alice,$ab,$a,'status')===['state'=>'idle'],'call storage removed');
        check((int)value('SELECT count(*) FROM chat_messages')===0,'no recording in chat history');
        foreach (rows('SELECT event FROM audit') as $row)
            check(!str_contains($row['event'],$latest) && !str_contains($row['event'],$a),'audit excludes private data');

        // Group restrictions and first-week rules also apply to an existing
        // direct conversation on both sides of invitation and acceptance.
        add('teams',['name'=>'No direct contact']);
        add('membership',['team'=>1,'user'=>8]);
        add('group_limits',['team'=>1,'messages'=>0]);
        signalTest($frank,$fg,$f,'invite',$hostMode,403);
        $pending=signalTest($grace,$fg,$g,'invite',$hostMode);
        $ticket=['tag'=>$pending['tag']]+$hostMode;
        signalTest($frank,$fg,$f,'accept',$ticket,403);
        query('DELETE FROM group_limits WHERE team=1');
        configure('daily_new_pm_off','1');
        query('UPDATE users SET joined=? WHERE id=8',[time()-100]);
        signalTest($frank,$fg,$f,'accept',$ticket,403);
        configure('daily_new_pm_off','0');
        signalTest($frank,$fg,$f,'accept',$ticket);
        signalTest($frank,$fg,$f,'media',$ticket+['packet'=>$latest]);
        callRevoke(4,$fg);
        callRevoke(8,$ab);
        check(signalTest($grace,$fg,$g,'status')['state']==='active','revocation needs both filters when supplied');
        $alice->action('chat-mute',['room'=>$general,'id'=>8,'minutes'=>5],403);
        $mod->action('chat-mute',['room'=>$general,'id'=>8,'minutes'=>5]);
        clearstatcache();
        check(!is_file($site.'/voice-relay/'.$fg.'.call'),'member mute deletes queued audio');
        signalTest($frank,$fg,$f,'status',[],403);
        signalTest($grace,$fg,$g,'media',$ticket,403);
        $mod->action('chat-mute',['room'=>$general,'id'=>8,'minutes'=>0]);
        check(signalTest($grace,$fg,$g,'media',$ticket)===['state'=>'idle'],'unmute cannot resume call');
        $active=signalTest($alice,$ab,$a,'invite',$hostMode);
        $third=['tag'=>$active['tag']]+$hostMode;
        signalTest($ben,$ab,$b,'accept',$third);
        signalTest($alice,$ab,$a,'media',$third+['packet'=>$latest]);
        $ben->action('chat-block',['id'=>3]);
        clearstatcache();
        check(!is_file($file),'block removes queued media');
        signalTest($alice,$ab,$a,'media',$third,404);
        signalTest($ben,$ab,$b,'status',[],404);
        $ben->action('chat-block',['id'=>3]);
        check(signalTest($alice,$ab,$a,'status')===['state'=>'idle'],'quick unblock cannot restore old session');
        $parallel=signalTest($cora,$ac,$c,'invite',$hostMode);

        // Direct signalling has explicit consent on both sides, including
        // when an invitation refers to an existing conversation.
        $settings(['transport'=>'direct']+$host);
        clearstatcache();
        check(!is_file($site.'/voice-relay/'.$ac.'.call'),'switching transport clears invitations');
        $consent=['mode'=>'direct','consent'=>'yes'];
        signalTest($dora,$de,$d,'invite',['mode'=>'direct'],403);
        signalTest($dora,$de,$d,'invite',$hostMode,409);
        check(signalTest($evan,$de,$e,'status')===['state'=>'idle'],'no call without consent');
        $directRing=signalTest($dora,$de,$d,'invite',$consent);
        $offer=['tag'=>$directRing['tag']]+$consent;
        signalTest($evan,$de,$e,'accept',['consent'=>'no']+$offer,403);
        $answer=signalTest($evan,$de,$e,'accept',$offer);
        check($answer['configuration']['direct']===true && $answer['configuration']['iceServers']===[],'direct mode configuration');
        $clientOffer=syntheticAudioDescription('actpass');
        $clientAnswer=syntheticAudioDescription('active');
        signalTest($dora,$de,$d,'media',$offer,409);
        signalTest($dora,$de,$d,'sdp',$offer+['sdp'=>str_repeat('X',24577)],422);
        signalTest($dora,$de,$d,'sdp',$offer+['sdp'=>'bad'],422);
        check(signalTest($dora,$de,$d,'sdp',$offer+['sdp'=>$clientOffer])['sdp']==='','offer waits for answer');
        signalTest($dora,$de,$d,'sdp',$offer+['sdp'=>$clientAnswer],409);
        check(signalTest($evan,$de,$e,'sdp',$offer+['sdp'=>$clientAnswer])['sdp']===$clientOffer,'offer delivered to peer');
        check(signalTest($dora,$de,$d,'sdp',$offer)['sdp']===$clientAnswer,'answer delivered to caller');
        signalTest($owner,$de,$d,'sdp',$offer,404);
        signalTest($cora,$de,$d,'sdp',$offer,404);
        query('UPDATE users SET version=version+1 WHERE id=6');
        signalTest($dora,$de,$d,'sdp',$offer,403);
        check(signalTest($evan,$de,$e,'sdp',$offer)===['state'=>'idle'],'peer version invalidates pending descriptions');
        clearstatcache();
        check(!is_file($site.'/voice-relay/'.$de.'.call'),'old bindings disposed');
        query('UPDATE users SET blocked=1 WHERE id=6');
        signalTest($evan,$de,$e,'sdp',$offer,404);
        query('UPDATE users SET blocked=0 WHERE id=6');
        signalTest($evan,$de,$e,'end',$offer);
        $settings($host);
        $pending=signalTest($grace,$fg,$g,'invite',$hostMode);
        $record=$site.'/voice-relay/'.$fg.'.call';
        $expired=json_decode(file_get_contents($record),true,8,JSON_THROW_ON_ERROR);
        $expired['expires']=time()-1;
        file_put_contents($record,json_encode($expired,JSON_THROW_ON_ERROR));
        check(signalTest($frank,$fg,$f,'status')===['state'=>'idle'],'invitation expires');
        clearstatcache();
        check(!is_file($record),'expired invitation discarded');
        $fresh=signalTest($grace,$fg,$g,'invite',$hostMode);
        signalTest($frank,$fg,$f,'accept',['tag'=>$fresh['tag']]+$hostMode);
        $inactive=json_decode(file_get_contents($record),true,8,JSON_THROW_ON_ERROR);
        $inactive['heartbeat'][0]=time()-19;
        file_put_contents($record,json_encode($inactive,JSON_THROW_ON_ERROR));
        check(signalTest($frank,$fg,$f,'status')===['state'=>'idle'],'silent peer session expires');
        signalTest($frank,$fg,$f,'invite',$hostMode);
        $settings(['direct'=>'0']+$host);
        clearstatcache();
        check(!is_file($record),'disabling direct chats removes invitations');
        signalTest($ben,$ab,$b,'status',[],403);
        $settings($host);
        signalTest($frank,$fg,$f,'invite',$hostMode);
        $settings($policy);
        clearstatcache();
        check(!is_file($record),'disabling calls clears invitations');
        signalTest($ben,$ab,$b,'status',[],403);
        check(!glob($site.'/voice-relay/*.call'),'no relay packets left');
        $logs=file_get_contents($site.'/server.log');
        foreach ([$clientOffer,$latest,$a,$directRing['tag']] as $sensitive)
            check(!str_contains($logs,$sensitive),'server logs omit packet contents and keys');
    });
    echo "PASS $checks voice signalling HTTP checks.\n";
} finally {
    $db=null;
    clearTestDir($site);
}
