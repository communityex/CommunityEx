<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404); exit;}
require_once __DIR__.'/Database.php';
require_once __DIR__.'/TurnRelay.php';

function turnRelayTests(bool $browser=false): int {
    $count=0;
    $saved=[];
    foreach (['CX_TURN_URL','CX_TURN_SECRET','CX_TURN_RELAY_IPS'] as $key) {
        $saved[$key]=getenv($key);
        putenv($key);
    }
    $ok=static function(bool $test) use (&$count):void {
        if (!$test) throw new RuntimeException('Failed voice check '.($count+1).'.');
        ++$count;
    };
    $reject=static function(Closure $callback) use ($ok):void {
        try {$callback();}
        catch (Problem) {$ok(true);return;}
        $ok(false);
    };
    try {
        $fingerprint=implode(':',array_fill(0,32,'ED'));
        $ip='93.184.216.34';
        $candidate='a=candidate:1234 1 udp 16777215 '.$ip.' 56430 typ relay raddr 0.0.0.0 rport 0 generation 0 ufrag abcd network-id 1';
        $sdp=implode("\r\n",['v=0','o=- 1234 2 IN IP4 127.0.0.1','s=-','t=0 0','a=group:BUNDLE 0',
            'a=extmap-allow-mixed','a=msid-semantic: WMS synthetic','m=audio 56430 UDP/TLS/RTP/SAVPF 111 0 8',
            'c=IN IP4 '.$ip,'a=rtcp:9 IN IP4 0.0.0.0',$candidate,'a=ice-ufrag:abcd','a=ice-pwd:abcdefghijklmnopqrstuv',
            'a=ice-options:trickle','a=fingerprint:sha-256 '.$fingerprint,'a=setup:actpass','a=mid:0',
            'a=sendrecv','a=rtcp-mux','a=rtpmap:111 opus/48000/2','a=ssrc:1234 cname:another','a=end-of-candidates','']);
        $local='a=candidate:1 1 UDP 123456 test-peer.local 56430 typ host generation 0 ufrag abcd';
        $direct=str_replace([$candidate,$ip,'m=audio 56430'],[$local,'0.0.0.0','m=audio 9'],$sdp);
        $ok(!turnReady());
        $reject(fn()=>turnOptions(1));
        $reject(fn()=>turnValidate($sdp));
        $ok(turnValidate($direct,true)===$direct);
        $reject(fn()=>turnValidate($sdp,true));
        foreach (['127.0.0.1','::1','192.168.0.1','fd00:1::1'] as $address) {
            $d=str_replace('test-peer.local',$address,$direct);
            $ok(turnValidate($d,true)===$d);
        }
        $reject(fn()=>turnValidate(str_replace('test-peer.local','outside.example.test',$direct),true));
        $url='turns:relay.example.test:5349?transport=tcp';
        putenv('CX_TURN_URL='.$url);
        putenv('CX_TURN_RELAY_IPS='.$ip);
        putenv('CX_TURN_SECRET=short');
        $ok(!turnReady());
        $secret=bin2hex(random_bytes(32));
        putenv('CX_TURN_SECRET='.$secret);
        $ok(turnReady());
        $reject(fn()=>turnOptions(0));
        $opts=turnOptions(4);
        $record=$opts['iceServers'][0];
        $ok($opts['iceTransportPolicy']==='relay' && $record['urls']===$url && count($opts['iceServers'])===1);
        $ok(!str_contains(json_encode($opts),$secret));
        $ok($opts['expires']>=time()+1498 && $opts['expires']<=time()+1500);
        $ok(str_starts_with($record['username'],$opts['expires'].':cx-'));
        $ok($record['credential']===base64_encode(hash_hmac('sha1',$record['username'],$secret,true)));
        $ok($record['username']!==turnOptions(4)['iceServers'][0]['username']);
        foreach (['','stun:relay.example.test','https://relay.example.test','turn:localhost',
            'turn:127.0.0.1','turn:relay.local','turn:user:secret@relay.example.test',
            'turns:relay.example.test?transport=udp','turn:relay.example.test:0','turn:relay.example.test:65536',
            'turn:relay.example.test/path','turn:relay.example.test?transport=tcp&redirect=example.test'] as $invalid) {
            putenv('CX_TURN_URL='.$invalid);
            $ok(!turnReady());
        }
        putenv('CX_TURN_URL='.$url);
        foreach (['','0.0.0.0','127.0.0.1','224.0.0.1','169.254.3.4','10.0.0.1','192.0.2.1','::1',$ip.',127.0.0.1'] as $bad) {
            putenv('CX_TURN_RELAY_IPS='.$bad);
            $ok(!turnReady());
        }
        putenv('CX_TURN_URL=turn:'.$ip);
        putenv('CX_TURN_RELAY_IPS');
        $ok(turnOptions(1)['iceServers'][0]['urls']==='turn:'.$ip.':3478?transport=udp');
        $ok(turnValidate($sdp)===$sdp);
        $ok(turnValidate(str_replace("\r\n","\n",trim($sdp)))===$sdp);
        $ok(turnValidate(str_replace('actpass','active',$sdp))!==$sdp);
        $reject(fn()=>turnValidate($direct));
        foreach (['m=video 9 UDP/TLS/RTP/SAVPF 111','m=application 9 UDP/DTLS/SCTP webrtc-datachannel',
            'a=remote-candidates:1 127.0.0.1 22','a=inactive','a=setup:active','a=rtcp:5 IN IP4 127.0.0.1',
            'a=ice-ufrag:other','a=candidate:2 1 udp 15 10.1.1.1 50 typ srflx','a=fingerprint:sha-256 '.$fingerprint,
            'a=msid:bad'."\0",'a=sctp-port:5000',str_repeat('a',24576)] as $bad) {
            $reject(fn()=>turnValidate($sdp.$bad));
            $reject(fn()=>turnValidate($direct.$bad,true));
        }
        foreach ([[$candidate,'a=end-of-candidates'],['typ relay','typ host'],['typ relay','typ srflx'],
            ['typ relay','typ relay typ host'],[$ip,'1.1.1.1'],['raddr 0.0.0.0','raddr 10.1.2.3'],
            ['rport 0','rport 32000'],['m=audio 56430','m=audio 56431'],['sha-256','sha-1'],
            ['m=audio','m=video'],['a=rtcp-mux','a=sendrecv'],['UDP/TLS/RTP/SAVPF','RTP/AVP'],
            ['a=ice-pwd:','a=msid:'],['a=setup:actpass','a=setup:invalid'],['m=audio 56430','m=audio 0'],
            ['c=IN IP4 '.$ip,'c=IN IP4 127.0.0.1'],['a=mid:0',"a=mid:0\ra=candidate:abc"]] as [$from,$to])
            $reject(fn()=>turnValidate(str_replace($from,$to,$sdp)));
        if ($browser) $count+=turnClientSimulation($sdp,$direct,$opts);
    } finally {
        foreach ($saved as $key=>$old) putenv($old===false?$key:$key.'='.$old);
    }
    return $count;
}

// Optional Node checks use a fake browser peer. No network, microphone,
// real ICE server or browser profile is opened by these tests.
function turnClientSimulation(string $sdp,string $direct,array $opts): int {
    $js=<<<'JS'
global.window = {};
global.MediaStream = class {};
require('./turn-relay.js');
const {sdp,direct,opts} = JSON.parse(require('fs').readFileSync(0,'utf8'));
const host = {direct:true,iceTransportPolicy:'all',iceServers:[]};
let count=0, local, peer, broken=0;
const check = value => { if (!value) throw new Error('Voice client check '+(count+1)); count++; };
global.RTCPeerConnection = class {
    constructor(config) { this.config=config; peer=this; this.iceGatheringState='complete'; }
    getConfiguration() { return this.config; }
    addTrack() {}
    async createOffer() { return {type:'offer',sdp:local}; }
    async createAnswer() { return {type:'answer',sdp:local}; }
    async setLocalDescription(desc) { this.localDescription=desc; }
    async setRemoteDescription(desc) {
        this.remote=desc;
        this.ontrack({track:{kind:'audio'}});
        this.connectionState='connected';
    }
    close() {this.closed=true;}
};
async function attempt(config, outgoing, incoming, caller=true, reject=false) {
    local=outgoing;
    const messages=[];
    const abort=new AbortController();
    const audio={play:async()=>{}};
    const params={stream:{getTracks:()=>[{}],getAudioTracks:()=>[{}]},initiator:caller,
        configuration:config,audio,failed:()=>{broken++;},signal:abort.signal,
        exchange:async value=>{ messages.push(value); return incoming; }};
    let close;
    try {close=await window.cxTurnConnect(params);}
    catch { check(reject); return; }
    check(!reject);
    check(peer.config.iceTransportPolicy===config.iceTransportPolicy);
    check(messages.length===(caller?1:2));
    check(messages.at(-1)===(config.direct?direct:sdp));
    check(peer.remote.type===(caller?'answer':'offer'));
    check(audio.srcObject instanceof MediaStream);
    if (caller) abort.abort();
    else { peer.connectionState='failed'; peer.onconnectionstatechange(); }
    close();
    check(peer.closed && audio.srcObject===null);
}
(async()=>{
    await attempt(opts,sdp.replace('raddr 0.0.0.0 rport 0','raddr 10.0.0.1 rport 5012'),sdp);
    await attempt(opts,sdp,sdp,false);
    await attempt(host,direct,direct);
    await attempt(host,direct,direct,false);
    check(broken===2);
    await attempt(opts,direct,sdp,true,true);
    await attempt(opts,sdp,direct,true,true);
    await attempt(host,direct,sdp,false,true);
    await attempt({...opts,iceTransportPolicy:'all'},sdp,sdp,true,true);
    await attempt({...opts,expires:0},sdp,sdp,true,true);
    await attempt({...host,iceServers:opts.iceServers},direct,direct,true,true);
    await attempt(opts,sdp,sdp.replaceAll('93.184.216.34','1.1.1.1'),true,true);
    await attempt(opts,sdp,sdp+'m=video 9 UDP/TLS/RTP/SAVPF 111',false,true);
    console.log(count);
})().catch(error=>{console.error(error);process.exitCode=1;});
JS;
    $proc=proc_open(['node','-e',$js],[0=>['pipe','r'],1=>['pipe','w']],$pipes,__DIR__);
    ensure(is_resource($proc),'Install Node.js to run the optional client simulations.');
    fwrite($pipes[0],json_encode(compact('sdp','direct','opts'),JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $result=trim(stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    ensure(proc_close($proc)===0 && ctype_digit($result) && (int)$result>=35,'Voice client simulation failed.');
    return (int)$result;
}

if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__)
    echo 'PASS '.turnRelayTests(in_array('--browser',$argv,true))." voice transport checks.\n";
