<?php
declare(strict_types=1);

// A browser must never be sent the coturn REST secret. DNS names need a
// separately pinned set of public relay IPs because TURN pools can differ
// from the address that accepts the initial allocation request.
function turnPublicAddress(string $ip): bool {
    return filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_GLOBAL_RANGE)!==false && (int)explode('.',$ip)[0]<224;
}
function turnConfiguration(): ?array {
    $url=(string)getenv('CX_TURN_URL');
    $secret=(string)getenv('CX_TURN_SECRET');
    $ips=(string)getenv('CX_TURN_RELAY_IPS');
    if (!preg_match('/^[!-~]{32,512}$/D',$secret) || strlen($ips)>512 ||
        !preg_match('/^(turns?):([a-z0-9.-]{1,253})(?::([1-9][0-9]{0,4}))?(?:\?transport=(udp|tcp))?$/iD',$url,$match)) return null;
    $tls=strtolower($match[1])==='turns';
    $port=(int)(($match[3]??'')?:($tls?5349:3478));
    $transport=strtolower($match[4]??($tls?'tcp':'udp'));
    $host=strtolower($match[2]);
    if ($port>65535 || ($tls && $transport!=='tcp')) return null;
    if (!turnPublicAddress($host) && (!filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
        || !preg_match('/\.[a-z][a-z0-9-]*$/D',$host) || str_ends_with($host,'.local') || str_ends_with($host,'.localhost'))) return null;
    $addresses=$ips===''?[$host]:array_map('trim',explode(',',$ips));
    if (count($addresses)>16) return null;
    foreach ($addresses as $ip) if (!turnPublicAddress($ip)) return null;
    return ['url'=>($tls?'turns:':'turn:').$host.':'.$port.'?transport='.$transport,
        'relayAddresses'=>array_values(array_unique($addresses))];
}
function turnReady(): bool {
    return turnConfiguration()!==null;
}
function turnOptions(int $uid): array {
    ensure($uid>0,'Sign in to use voice.',403);
    $config=turnConfiguration();
    ensure($config!==null,'Voice relay unavailable.',503);
    $secret=(string)getenv('CX_TURN_SECRET');
    $expires=time()+1500;
    $tag=substr(hash_hmac('sha256','cx-turn-'.$uid.'-'.bin2hex(random_bytes(16)),$secret),0,32);
    $username=$expires.':cx-'.$tag;
    // This is the credential format required by the coturn REST mechanism.
    $password=base64_encode(hash_hmac('sha1',$username,$secret,true));
    return ['iceServers'=>[['urls'=>$config['url'],'username'=>$username,'credential'=>$password]],
        'iceTransportPolicy'=>'relay','relayAddresses'=>$config['relayAddresses'],'expires'=>$expires];
}

function turnValidate(string $sdp,bool $direct=false): string {
    $cfg=$direct?null:turnConfiguration();
    ensure($direct || $cfg!==null,'Voice relay unavailable.',503);
    $why=$direct?'A direct audio description is required.':'A relay-only audio description is required.';
    ensure(strlen($sdp)<=24576 && !preg_match('/[^\x20-\x7e\r\n]/',$sdp),$why);
    $lines=explode("\n",str_replace("\r\n","\n",$sdp));
    if (end($lines)==='') array_pop($lines);
    ensure(count($lines)<=256 && ($lines[0]??'')==='v=0',$why);
    $seen=$candidates=[];
    $address=$port=$rtcp=null;
    foreach ($lines as $line) {
        ensure($line!=='' && strlen($line)<=2048 && !str_contains($line,"\r"),$why);
        $key=substr($line,0,2);
        if ($key==='a=') $key=explode(':',$line,2)[0];
        if (in_array($key,['v=','o=','s=','t=','m=','c=','a=setup','a=fingerprint','a=ice-pwd',
            'a=ice-ufrag','a=rtcp','a=mid','a=rtcp-mux'],true)) {
            ensure(!isset($seen[$key]),$why);
            $seen[$key]=true;
        }
        if ($line==='v=0' || $line==='s=-' || $line==='t=0 0' || $line==='a=rtcp-mux') continue;
        if (preg_match('~^o=[a-zA-Z0-9_./-]+ [0-9]+ [0-9]+ IN IP4 (?:127\.0\.0\.1|0\.0\.0\.0)$~D',$line)) continue;
        if (preg_match('~^m=audio ([1-9][0-9]{0,4}) UDP/TLS/RTP/SAVPF(?: [0-9]{1,3})+$~D',$line,$m)) {
            $port=(int)$m[1];
            continue;
        }
        if (preg_match('~^c=IN IP([46]) ([a-zA-Z0-9.:-]+)$~D',$line,$m)) {
            ensure($direct || $m[1]==='4',$why);
            $address=$m[2];
            continue;
        }
        if (preg_match('~^a=rtcp:([0-9]{1,5}) IN IP[46] ([a-zA-Z0-9.:-]+)$~D',$line,$m)) {
            $rtcp=$m[2].':'.$m[1];
            continue;
        }
        if ($direct && preg_match('~^a=candidate:[a-zA-Z0-9+/]{1,32} 1 (?:UDP|udp|TCP|tcp) [0-9]{1,10} ([a-zA-Z0-9.:-]{1,253}) ([1-9][0-9]{0,4}) typ host(?: tcptype (?:active|passive|so))?(?: (?:generation|network-id|network-cost) [0-9]{1,10}| ufrag [a-zA-Z0-9+/]{1,256})*$~D',$line,$m)) {
            ensure($port!==null && (int)$m[2]<=65535 && count($candidates)<32 &&
                (filter_var($m[1],FILTER_VALIDATE_IP) || preg_match('/^[a-zA-Z0-9-]{1,63}\.local$/D',$m[1])),$why);
            $candidates[$m[1].':'.$m[2]]=true;
            continue;
        }
        if (!$direct && preg_match('~^a=candidate:[a-zA-Z0-9+/]{1,32} 1 (?:UDP|udp) [0-9]{1,10} ([0-9.]+) ([1-9][0-9]{0,4}) typ relay(?: raddr 0\.0\.0\.0 rport 0)?(?: (?:generation|network-id|network-cost) [0-9]{1,10}| ufrag [a-zA-Z0-9+/]{1,256})*$~D',$line,$m)) {
            ensure($port!==null && in_array($m[1],$cfg['relayAddresses'],true) && (int)$m[2]<=65535 && count($candidates)<32,$why);
            $candidates[$m[1].':'.$m[2]]=true;
            continue;
        }
        if (preg_match('~^a=(?:setup:(?:actpass|active|passive)|fingerprint:sha-256 (?:[0-9a-fA-F]{2}:){31}[0-9a-fA-F]{2}|ice-ufrag:[a-zA-Z0-9+/]{4,256}|ice-pwd:[a-zA-Z0-9+/]{22,256})$~D',$line)) continue;
        // Permit browser audio SDP metadata only. Unknown transport attributes,
        // remote-candidates and secondary media fail closed.
        ensure(preg_match('~^(?:a=(?:rtcp-rsize|extmap-allow-mixed|end-of-candidates|sendrecv|ice-options:trickle(?: renomination)?|group:BUNDLE [a-zA-Z0-9_-]+)|a=(?:msid-semantic|mid|msid|ssrc|ssrc-group|extmap|rtpmap|fmtp|rtcp-fb|rtcp-xr|ptime|maxptime):[\x20-\x7e]+|b=(?:AS|TIAS):[0-9]+)$~D',$line),$why);
    }
    foreach (['o=','s=','t=','a=setup','a=fingerprint','a=ice-ufrag','a=ice-pwd','a=rtcp-mux'] as $key) ensure(isset($seen[$key]),$why);
    ensure($candidates && (($address==='0.0.0.0' && $port===9) || isset($candidates[$address.':'.$port]))
        && ($rtcp===null || $rtcp==='0.0.0.0:9' || isset($candidates[$rtcp])),$why);
    return implode("\r\n",$lines)."\r\n";
}
