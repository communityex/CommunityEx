<?php
declare(strict_types=1);

// Calls are short-lived. Keep only the last two packets per endpoint in a
// bounded, private queue. The site database, audit log and chat transcript
// never receive the audio or session descriptions.
const CALL_MODES=['host'=>'Forum HTTPS relay','turn'=>'TURN relay only','direct'=>'Direct connection'];
function callMode(): string {
    $mode=setting('chat_transport','host');
    return isset(CALL_MODES[$mode])?$mode:'off';
}
function callFolder(): string {
    $root=realpath(dataDir());
    ensure($root && !is_link(dataDir()),'Private call storage unavailable.',503);
    $dir=$root.DIRECTORY_SEPARATOR.'voice-relay';
    if (!is_dir($dir)) @mkdir($dir,0700);
    ensure(is_dir($dir) && !is_link($dir) && realpath($dir)===$dir,'Private call storage unavailable.',503);
    return $dir;
}
// All callers acquire this one lock only for short file operations. Never
// wait for a peer, access the database or contact a provider while holding it.
function callStore(callable $operation,?callable $revoke=null): array {
    $dir=callFolder();
    $lock=@fopen($dir.'/lock','c+b');
    ensure($lock && flock($lock,LOCK_EX),'Call queue busy.',503);
    try {
        $live=[];$now=time();
        foreach (glob($dir.'/*.call')?:[] as $file) {
            $raw=is_link($file)?false:@file_get_contents($file,false,null,0,400000);
            $row=$raw?json_decode($raw,true,8):null;
            if (!is_array($row) || !is_int($row['room']??null) || basename($file)!==$row['room'].'.call' ||
                !is_array($row['users']??null) || !isset($row['users'][0],$row['users'][1]) ||
                !is_array($row['versions']??null) || !is_bool($row['active']??null) ||
                !is_int($row['heartbeat'][0]??null) || !is_int($row['heartbeat'][1]??null) ||
                ($row['expires']??0)<=$now || ($row['deadline']??0)<=$now ||
                ($row['active'] && min($row['heartbeat'])<=$now-18) ||
                ($revoke && $revoke($row))) {
                ensure(@unlink($file) || (!is_file($file) && !is_link($file)),'Unable to clear call.',503);
                continue;
            }
            $live[(int)$row['room']]=$row;
        }
        [$output,$room,$record]=$operation($live);
        if ($room) {
            $path=$dir.'/'.$room.'.call';
            if ($record===null) {
                if (is_file($path)) ensure(unlink($path),'Unable to clear call.',503);
            } else {
                $bytes=json_encode($record,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
                ensure(strlen($bytes)<400000 && file_put_contents($path,$bytes,LOCK_EX)===strlen($bytes),'Call queue full.',503);
                @chmod($path,0600);
            }
        }
        return $output;
    } finally {flock($lock,LOCK_UN);fclose($lock);}
}
function callCleanup(): void {
    if (is_dir(dataDir().'/voice-relay')) callStore(static fn($live)=>[[],0,null]);
}
// End affected calls before a later unblock or policy change could resume
// playback. Passing both filters requires a matching user AND room. A forum
// where nobody has used calls has no queue and needs no filesystem changes.
function callRevoke(?int $uid=null,?int $room=null): void {
    if (!is_dir(dataDir().'/voice-relay')) return;
    callStore(static fn($live)=>[[],0,null],static fn(array $row): bool=>
        ($room===null || $row['room']===$room) && ($uid===null || in_array($uid,$row['users'],true)));
}
function callCheckPacket(mixed $packet): string {
    ensure(is_string($packet) && strlen($packet)<=64000,'Invalid call audio.');
    if ($packet==='') return '';
    $bytes=base64_decode($packet,true);
    ensure($bytes!==false && strlen($bytes)%2===0 && base64_encode($bytes)===$packet,'Invalid call audio.');
    return $packet;
}
function callSignal(int $rid): array {
    global $me;
    $uid=member();
    ensure(chatCalls() && $rid>0 && !chatMuted($uid),'Call unavailable.',403);
    try {$room=chatRoom(chatSettings(),$rid);}
    catch (Problem $error) {
        // A now-ineligible peer invalidates the call. A visitor who merely
        // guesses another room cannot terminate either participant's call.
        if ($error->getCode()===404) callRevoke($uid,$rid);
        throw $error;
    }
    $peer=(int)$room['peer'];
    ensure($room['kind']==='direct' && !$room['locked'] && !chatMuted($peer),'Call unavailable.',403);
    // Bind the invitation to both accounts' security versions in addition
    // to the per-browser keys. Read the pair before taking the file lock.
    $versions=array_column(rows('SELECT id,version FROM users WHERE id IN (?,?) AND blocked=0 AND listed=1 AND password IS NOT NULL',
        [$uid,$peer]),'version','id');
    if (!isset($versions[$peer]) || ($versions[$uid]??null)!==$me['version']) {
        callRevoke($uid,$rid);
        throw new Problem('Call unavailable.',403);
    }
    $cmd=field('command',10);
    $mode=callMode();
    ensure($mode!=='off' && ($mode!=='turn' || turnReady()),'Relay unavailable.',503);
    ensure(in_array($cmd,['status','invite','accept','decline','end','media','sdp'],true),'Unknown call operation.',400);
    $key=field('key',64);
    ensure(preg_match('/^[a-f0-9]{48}$/D',$key),'Invalid call key.',403);
    $binding=hash_hmac('sha256',$key,$_SESSION['csrf']);
    $tag=field('tag',32,false);
    $packet=$cmd==='media'?callCheckPacket($_POST['packet']??''):'';
    $sdp='';
    if ($cmd==='sdp' && ($_POST['sdp']??'')!=='') {
        ensure($mode!=='host' && is_string($_POST['sdp']) && strlen($_POST['sdp'])<=24576,'Invalid call description.');
        $sdp=turnValidate($_POST['sdp'],$mode==='direct');
    }
    if ($cmd==='invite') {
        throttle('voice-ring:'.$uid,4,180);
        throttle('voice-peer:'.$peer,12,180);
    }
    if ($cmd==='invite' || $cmd==='accept') {
        ensure(field('mode',10)===$mode,'Call settings changed. Reload chat.',409);
        ensure($mode!=='direct' || field('consent',8,false)==='yes','Confirm address sharing first.',403);
        ensure($me['role']!=='member' || (memberGroupLimits($uid)['messages']!==0 &&
            !(setting('daily_new_pm_off')==='1' && $me['joined']>time()-604800)),'Direct communication is unavailable.',403);
    }
    $result=callStore(static function($live)use($uid,$peer,$mode,$cmd,$rid,$tag,$binding,$packet,$sdp,$versions){
        $now=time();
        $r=$live[$rid]??null;
        if ($r && ($mode!==$r['mode'] || ($r['versions'][$uid]??null)!==$versions[$uid] ||
            ($r['versions'][$peer]??null)!==$versions[$peer])) return [['state'=>'idle'], $rid, null];
        if ($cmd==='invite') {
            ensure(count($live)<8,'All call slots are busy.',429);
            foreach ($live as $c) ensure(!array_intersect([$uid,$peer],$c['users']),'Call unavailable.',409);
            $r=['room'=>$rid,'users'=>[$uid,$peer],'versions'=>$versions,'mode'=>$mode,'tag'=>bin2hex(random_bytes(16)),
                'bindings'=>[$binding,''],'active'=>false,'deadline'=>$now+1200,'expires'=>$now+40,
                'heartbeat'=>[$now,$now],'audio'=>[[],[]],'sdp'=>['','']];
        }
        if (!$r) return [['state'=>'idle'],0,null];
        $side=array_search($uid,$r['users'],true);
        ensure($side!==false && $r['users'][1-$side]===$peer,'Call unavailable.',403);
        if ($cmd!=='status' && $cmd!=='invite') ensure(hash_equals($r['tag'],$tag),'Call changed.',409);
        $incoming=$side===1 && !$r['active'];
        if ($incoming && $cmd==='status') return [['state'=>'incoming','tag'=>$r['tag'],'mode'=>$mode],0,null];
        if ($incoming && $cmd==='decline') return [['state'=>'idle'],$rid,null];
        if ($incoming && $cmd==='accept') {
            $r['bindings'][1]=$binding;
            $r['active']=true;
            $r['expires']=$r['deadline'];
            $r['heartbeat']=[$now,$now];
        }
        if (!hash_equals($r['bindings'][$side],$binding)) {
            ensure($cmd==='status','Call belongs to another session.',403);
            return [['state'=>'busy'],0,null];
        }
        if ($cmd==='end') return [['state'=>'idle'],$rid,null];
        $r['heartbeat'][$side]=$now;
        $out=['state'=>$r['active']?'active':'ringing','tag'=>$r['tag'],'mode'=>$mode,'caller'=>$side===0];
        if ($cmd==='media') {
            ensure($mode==='host' && $r['active'],'Call is no longer available.',409);
            if ($packet!=='') {
                $r['audio'][$side][]=$packet;
                $r['audio'][$side]=array_slice($r['audio'][$side],-2);
            }
            $out['audio']=$r['audio'][1-$side];
            $r['audio'][1-$side]=[];
        } elseif ($cmd==='sdp') {
            ensure($mode!=='host' && $r['active'],'Call is no longer available.',409);
            if ($sdp!=='') {
                ensure($r['sdp'][$side]==='' || $r['sdp'][$side]===$sdp,'Call description changed.',409);
                $r['sdp'][$side]=$sdp;
            }
            $out['sdp']=$r['sdp'][1-$side];
        }
        return [$out,$rid,$r];
    });
    if ($result['state']==='active' && in_array($cmd,['accept','status'],true) && $mode!=='host')
        $result['configuration']=$mode==='turn'?turnOptions($uid):['direct'=>true,'iceTransportPolicy'=>'all','iceServers'=>[]];
    return $result;
}
function callEndpoint(int $room): never {
    header('Cache-Control: private, no-store');
    header('Content-Type: application/json; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    $output=callSignal($room);
    echo json_encode($output,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
    exit;
}
function callControls(int $room): void {
    $mode=callMode();
    if ($mode==='off' || ($mode==='turn' && !turnReady())) return;
    $notice=match ($mode) {
        'direct'=>'Direct calls can reveal your network address to the other participant.',
        'turn'=>'TURN relays the call. The other member receives relay addresses only.',
        default=>'Audio goes through this site. The server can hear it. Expect a short delay.'
    };
    echo '<div class="cx-call" data-call data-mode="'.$mode.'" data-id="'.$room.'" hidden>'.
        '<button type="button" class="soft" data-invite>Voice call</button>'.
        '<button type="button" class="primary" data-accept hidden>Answer</button>'.
        '<button type="button" class="soft" data-mute hidden>Mute</button>'.
        '<button type="button" class="soft" data-end hidden>End call</button>'.
        '<span role="status" data-state></span><small>'.esc($notice).'</small><audio autoplay hidden></audio></div>';
}

