<?php
declare(strict_types=1);
require_once __DIR__.'/ChatSchema.php';
require_once __DIR__.'/VoiceCalls.php';
require_once __DIR__.'/TurnRelay.php';
require_once __DIR__.'/VoiceNotes.php';
require_once __DIR__.'/PostValidation.php';
require_once __DIR__.'/PublishingLimits.php';
require_once __DIR__.'/Flood.php';

const CHAT_REACTIONS=['👍','❤️','😂','🎉','😮','🙏'];
const CHAT_DEFAULTS=['enabled'=>false,'direct'=>false,'slow'=>2,'retention'=>30];
const CHAT_PAGE_SIZE=40;

function chatInstalled(): bool {return setting('chat_schema')==='1';}
function chatSettings(): array {
    $s=json_decode(setting('chat_policy'),true,3);
    if (!is_array($s) || !is_bool($s['enabled']??null) || !is_bool($s['direct']??null)
        || !is_int($s['slow']??null) || $s['slow']<0 || $s['slow']>300
        || !is_int($s['retention']??null) || $s['retention']<0 || $s['retention']>3650)
        return CHAT_DEFAULTS;
    if (!chatInstalled()) return CHAT_DEFAULTS;
    return array_intersect_key($s,CHAT_DEFAULTS);
}
function chatEnabled(): bool {return chatSettings()['enabled'];}
function chatVoiceNotes(): bool {return setting('chat_voice')==='1' && setting('chat_audio_schema')==='1' && chatEnabled();}
function chatCalls(): bool {return setting('chat_calls')==='1' && chatEnabled() && chatSettings()['direct'];}
function chatCutoff(array $settings): int {
    return $settings['retention']?time()-86400*$settings['retention']:0;
}
function chatMuted(int $uid): int {
    return (int)value('SELECT muted_until FROM chat_mutes WHERE uid=? AND muted_until>?',[$uid,time()]);
}

// Room names, unread counts, live polls and every mutation share this filter.
// An unlocked administrator may moderate shared rooms. Only the two actual
// participants can open a direct chat, regardless of either observer's role.
function chatRooms(array $settings,?int $room=null,bool $counts=true): array {
    global $me,$admin,$staff;
    $uid=member();
    ensure($settings['enabled'] && !$me['blocked'],'Chat unavailable.',404);
    $access=["r.kind='members'"];
    $bind=[];
    if ($staff) $access[]="r.kind='staff'";
    if ($admin) $access[]="r.kind='group'";
    else {
        $access[]="(r.kind='group' AND r.team IN (SELECT team FROM membership WHERE user=?))";
        $bind[]=$uid;
    }
    $peer='0 AS peer';
    $join='';
    $title='r.name';
    if ($settings['direct'] && $me['listed'] && $me['password']!==null) {
        $join=' LEFT JOIN users u ON u.id=CASE WHEN r.first_uid=? THEN r.second_uid ELSE r.first_uid END';
        $peer='COALESCE(u.id,0) AS peer';
        $title='COALESCE(u.name,r.name)';
        array_unshift($bind,$uid);
        $access[]="(r.kind='direct' AND (r.first_uid=? OR r.second_uid=?)
            AND u.listed=1 AND u.blocked=0 AND u.password IS NOT NULL
            AND NOT EXISTS (SELECT 1 FROM chat_blocks b WHERE (b.uid=? AND b.peer=u.id) OR (b.uid=u.id AND b.peer=?)))";
        array_push($bind,$uid,$uid,$uid,$uid);
    }
    $unread='0';
    if ($counts) {
        $unread='(SELECT count(*) FROM chat_messages m WHERE m.room=r.id AND m.id>COALESCE(p.seen_id,0)
            AND m.author<>? AND m.created>=?)';
        array_unshift($bind,$uid,chatCutoff($settings));
        $join=' LEFT JOIN chat_presence p ON p.room=r.id AND p.uid=?'.$join;
        array_splice($bind,2,0,[$uid]);
    }
    $filter='('.implode(' OR ',$access).')';
    if ($room!==null) {$filter.=' AND r.id=?'; $bind[]=$room;}
    return rows("SELECT r.id,$title AS name,r.description,r.kind,COALESCE(r.team,0) AS team,
        r.locked,r.pinned,$peer,$unread AS unread FROM chat_rooms r $join WHERE $filter
        ORDER BY CASE WHEN r.kind='direct' THEN 1 ELSE 0 END,r.id",$bind);
}
function chatRoom(array $settings,int $room): array {
    $visible=chatRooms($settings,$room,false);
    ensure($visible,'Chat not found.',404);
    return $visible[0];
}
function chatUnreadCount(?array $settings=null): int {
    global $me;
    if (!$me || $me['blocked']) return 0;
    $settings??=chatSettings();
    return $settings['enabled']?array_sum(array_column(chatRooms($settings),'unread')):0;
}
function chatAdminState(): array {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $settings=chatSettings();
    $rooms=$mutes=[];
    if (chatInstalled()) {
        $rooms=rows("SELECT id,name,description,kind,COALESCE(team,0) AS team,locked,pinned,
            0 AS peer,0 AS unread FROM chat_rooms WHERE kind<>'direct' ORDER BY id");
        $mutes=rows('SELECT m.uid,u.name,m.muted_until FROM chat_mutes m JOIN users u ON u.id=m.uid
            WHERE m.muted_until>? ORDER BY m.muted_until',[time()]);
        foreach ($mutes as &$mute) $mute['until']=$mute['muted_until'];
        unset($mute);
    }
    $teams=array_column(rows('SELECT id,name FROM teams ORDER BY name,id'),'name','id');
    return compact('settings','rooms','teams','mutes');
}

function chatRights(array $room,array $message,bool $canSend): array {
    global $staff;
    $mine=(int)$message['author']===member();
    $moderate=$staff && $room['kind']!=='direct';
    return [
        'canEdit'=>$mine && $canSend && $message['created']>=time()-900,
        'canDelete'=>$mine || $moderate,
        'canMute'=>$moderate && !$mine && $message['role']==='member'
    ];
}

// Read a page in descending ID order, then reverse it for display. IDs avoid
// offset drift if a message arrives or gets removed while reading old pages.
function chatHistory(array $room,int $cutoff,bool $canSend,int $before,string $q,bool $pinned=false): array {
    $where='m.room=? AND m.created>=?';
    $args=[$cutoff,$room['id'],$cutoff];
    if ($pinned) {$where.=' AND m.id=?'; $args[]=$room['pinned'];}
    if ($before) {$where.=' AND m.id<?'; $args[]=$before;}
    if ($q!=='') {$where.=' AND instr(lower(m.body),lower(?))>0'; $args[]=$q;}
    $batch=rows("SELECT m.id,m.room,m.author,m.body,m.created,m.edited,m.reply,u.name AS username,u.role,
        original.body AS quoted_body FROM chat_messages m JOIN users u ON u.id=m.author
        LEFT JOIN chat_messages original ON original.id=m.reply AND original.room=m.room AND original.created>=?
        WHERE $where ORDER BY m.id DESC LIMIT ".(CHAT_PAGE_SIZE+1),$args);
    if (!$batch) return [[],0];
    $older=0;
    if (count($batch)>CHAT_PAGE_SIZE) {array_pop($batch); $older=(int)end($batch)['id'];}
    $batch=array_column(array_reverse($batch),null,'id');
    foreach ($batch as &$m) {
        $m+=chatRights($room,$m,$canSend)+['reactions'=>[],'reaction'=>''];
        $m['quote']=mb_substr((string)$m['quoted_body'],0,140);
        if (!$m['quote'] && $m['quoted_body']===null) $m['reply']=0;
        unset($m['role'],$m['quoted_body']);
    }
    unset($m);
    $marks=implode(',',array_fill(0,count($batch),'?'));
    if (chatVoiceNotes()) {
        foreach (rows("SELECT message_id,duration FROM chat_audio WHERE message_id IN ($marks)",array_keys($batch)) as $audio)
            $batch[$audio['message_id']]['audio']=(int)$audio['duration'];
    }
    $votes=rows("SELECT message_id,emoji,COUNT(*) AS n,MAX(CASE WHEN uid=? THEN 1 ELSE 0 END) AS mine
        FROM chat_reactions WHERE message_id IN ($marks) GROUP BY message_id,emoji ORDER BY emoji",
        [member(),...array_keys($batch)]);
    foreach ($votes as $entry) {
        $mid=$entry['message_id'];
        $batch[$mid]['reactions'][$entry['emoji']]=(int)$entry['n'];
        if ($entry['mine']) $batch[$mid]['reaction']=$entry['emoji'];
    }
    return [array_values($batch),$older];
}

function chatActivePeople(array $room): array {
    if (onlinePolicy()==='off') return [];
    $filter='';
    $args=[$room['id'],time()-90];
    if ($room['kind']==='group') {
        $filter=" AND (u.role='admin' OR u.id IN (SELECT user FROM membership WHERE team=?))";
        $args[]=$room['team'];
    }
    if ($room['kind']==='staff') $filter=" AND u.role IN ('admin','moderator')";
    $people=rows("SELECT u.id,u.name,p.typing_at FROM chat_presence p JOIN users u ON u.id=p.uid
        WHERE p.room=? AND p.active_at>? AND u.listed=1 AND u.public_stats=1 AND u.blocked=0 $filter
        ORDER BY p.active_at DESC,u.id LIMIT 100",$args);
    foreach ($people as &$person) {
        $person['typing']=$person['typing_at']>time()-6 && $person['id']!==member();
        unset($person['typing_at']);
    }
    return $people;
}

function chatState(int $id=0,int $before=0,string $q='',bool $allowEmpty=false): array {
    global $staff;
    $uid=member();
    $settings=chatSettings();
    ensure($id>=0 && $before>=0 && mb_check_encoding($q,'UTF-8') && mb_strlen($q)<=100
        && !preg_match('/\p{Cc}/u',$q),'Invalid chat query.',400);
    if ($q!=='' && ($_SERVER['REQUEST_METHOD']??'GET')==='GET') searchFloodCheck();
    $rooms=chatRooms($settings);
    // Only the directory may be empty. Never substitute a room on a stale
    // link, a history request, a search or a background poll.
    if (!$rooms && $allowEmpty && !$id && !$before && $q==='') {
        return ['rooms'=>[],'room'=>null,'messages'=>[],'older'=>false,'people'=>[],
            'pin'=>null,'reports'=>[],'muted'=>chatMuted($uid),'canSend'=>false,
            'settings'=>$settings,'blocks'=>chatBlockedMembers($uid)];
    }
    $room=$id?(array_column($rooms,null,'id')[$id]??null):($rooms[0]??null);
    ensure($room,'Chat not found.',404);
    $muted=chatMuted($uid);
    $canSend=!$muted && !$room['locked'];
    $cutoff=chatCutoff($settings);
    [$messages,$older]=chatHistory($room,$cutoff,$canSend,$before,$q);
    $pin=$room['pinned']?(chatHistory($room,$cutoff,$canSend,0,'',true)[0][0]??null):null;
    $people=chatActivePeople($room);
    $reports=[];
    if ($staff && $room['kind']!=='direct')
        $reports=rows('SELECT r.id,r.message_id AS message,r.reason,r.uid,u.name,m.author,a.name AS username,m.body
            FROM chat_reports r JOIN chat_messages m ON m.id=r.message_id
            JOIN users u ON u.id=r.uid JOIN users a ON a.id=m.author
            WHERE m.room=? AND m.created>=? ORDER BY r.id LIMIT 50',[$room['id'],$cutoff]);
    $blocks=chatBlockedMembers($uid);
    return compact('rooms','room','messages','older','people','pin','reports','muted','canSend','settings','blocks');
}

function chatBlockedMembers(int $uid): array {
    return rows('SELECT b.peer AS uid,u.name FROM chat_blocks b JOIN users u ON u.id=b.peer
        WHERE b.uid=? AND u.listed=1 AND u.blocked=0 ORDER BY u.name',[$uid]);
}

function chatNumber(string $key,int $max,bool $required=true): int {
    $raw=field($key,16,$required);
    if (!$required && $raw==='') return 0;
    ensure(preg_match('/^(0|[1-9][0-9]{0,15})$/D',$raw) && (int)$raw<=$max,'Invalid chat number.');
    return (int)$raw;
}
function chatChecked(string $key): bool {
    if (!isset($_POST[$key])) return false;
    ensure(in_array($_POST[$key],['on','1','0'],true),'Invalid chat setting.');
    return $_POST[$key]!=='0';
}
function chatText(string $key,int $max,int $minimum=1): string {
    $text=postInputText($key,$key,$max,$key==='body');
    if ($minimum || $text!=='') postVisibleText($text,$key,max(1,$minimum));
    return $text;
}
function chatUrl(int $room=0): string {
    return '?p=chat'.($room?'&id='.$room:'');
}

function chatAdminChange(string $action,int $id): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    if ($action==='chat-settings') {
        $policy=['enabled'=>chatChecked('enabled'),'direct'=>chatChecked('direct'),
            'slow'=>chatNumber('slow',300),'retention'=>chatNumber('retention',3650)];
        $transport=field('transport',8,false)?:'host';
        ensure(in_array($transport,['host','turn','direct'],true),'Select a supported call transport.');
        ensure(!chatChecked('calls') || $transport!=='turn' || turnReady(),'Configure a TURN relay before enabling this mode.');
        // A saved change must not let a previous call resume with stale consent.
        if (!$policy['enabled'] || !$policy['direct'] || !chatChecked('calls') || $transport!==callMode())
            callRevoke();
        configure('chat_transport',$transport);
        configure('chat_policy',json_encode($policy,JSON_THROW_ON_ERROR));
        configure('chat_voice',chatChecked('voice')?'1':'0');
        configure('chat_calls',chatChecked('calls')?'1':'0');
        audit(member(),'Updated chat settings');
    } else {
        $name=chatText('name',60,2);
        $description=chatText('description',240,0);
        $locked=(int)chatChecked('locked');
        if ($id) {
            $room=one("SELECT * FROM chat_rooms WHERE id=? AND kind<>'direct'",[$id]);
            ensure($room,'Chat not found.',404);
            ensure((!isset($_POST['kind']) || field('kind',12)===$room['kind']) &&
                (!isset($_POST['team']) || $room['kind']!=='group' || chatNumber('team',PHP_INT_MAX)===$room['team']),
                'Create a separate room for a different audience.');
            query('UPDATE chat_rooms SET name=?,description=?,locked=? WHERE id=?',[$name,$description,$locked,$id]);
        } else {
            $kind=field('kind',12);
            ensure(in_array($kind,['members','group','staff'],true),'Choose a chat audience.');
            $team=null;
            if ($kind==='group') {
                $team=chatNumber('team',PHP_INT_MAX);
                ensure(value('SELECT 1 FROM teams WHERE id=?',[$team]),'Select an existing member group.');
            }
            query('INSERT INTO chat_rooms(name,description,kind,team,locked) VALUES(?,?,?,?,?)',
                [$name,$description,$kind,$team,$locked]);
        }
        audit(member(),$id?'Updated chat room #'.$id:'Created a shared chat room');
    }
    return '?p=chat-admin';
}

function chatDirect(array $settings,int $uid): string {
    global $me;
    ensure($settings['direct'] && $me['listed'] && $me['password']!==null,'Direct chat unavailable.',403);
    throttle('chat-direct:'.$uid,10,60);
    $peer=(int)value('SELECT id FROM users WHERE name=? COLLATE NOCASE AND listed=1 AND blocked=0 AND password IS NOT NULL',
        [field('name',180)]);
    ensure($peer && $peer!==$uid && !value('SELECT 1 FROM chat_blocks WHERE (uid=? AND peer=?) OR (uid=? AND peer=?)',
        [$uid,$peer,$peer,$uid]),'Recipient unavailable.',404);
    $pair=[min($uid,$peer),max($uid,$peer)];
    $find='SELECT id FROM chat_rooms WHERE first_uid=? AND second_uid=?';
    $existing=(int)value($find,$pair);
    if ($existing) return chatUrl($existing);
    // Reserving a new direct conversation consumes the shared daily budget.
    // Count only the conversation here. Each actual send uses the message budget.
    if ($me['role']==='member')
        ensure(memberGroupLimits($uid)['messages']!==0,'Direct messaging is not available to your group.',403);
    enforcePublishingKinds(['conversations'],true);
    query("INSERT INTO chat_rooms(name,description,kind,first_uid,second_uid) VALUES('','','direct',?,?)",$pair);
    return chatUrl((int)value($find,$pair));
}

function chatBlock(int $uid,int $peer): string {
    ensure($uid!==$peer && $peer>0,'Chat not found.',404);
    if (!query('DELETE FROM chat_blocks WHERE uid=? AND peer=?',[$uid,$peer])->rowCount()) {
        // Blocking is only offered for an existing visible conversation. Do
        // not let guessed member IDs reveal hidden account names.
        $id=(int)value('SELECT id FROM chat_rooms WHERE first_uid=? AND second_uid=?',[min($uid,$peer),max($uid,$peer)]);
        chatRoom(chatSettings(),$id);
        query('INSERT INTO chat_blocks(uid,peer) VALUES(?,?)',[$uid,$peer]);
        callRevoke(null,$id);
    }
    return chatUrl();
}

function chatMute(int $target): string {
    global $staff,$admin;
    ensure($staff,'Staff access required.',403);
    $room=chatNumber('room',PHP_INT_MAX,false);
    if ($room) ensure(chatRoom(chatSettings(),$room)['kind']!=='direct','Choose a shared room.',403);
    $minutes=chatNumber('minutes',10080);
    ensure($target!==member() && value("SELECT 1 FROM users WHERE id=? AND role='member'",[$target]),
        'Choose a member account.',403);
    query('DELETE FROM chat_mutes WHERE uid=?',[$target]);
    if ($minutes) {
        callRevoke($target);
        query('INSERT INTO chat_mutes(uid,muted_until) VALUES(?,?)',[$target,time()+60*$minutes]);
        query('UPDATE chat_presence SET typing_at=0 WHERE uid=?',[$target]);
    }
    audit(member(),'Chat mute for member #'.$target.' set to '.$minutes.' minutes');
    return $admin && field('from',8,false)==='admin'?'?p=chat-admin':chatUrl($room);
}

function chatPresence(int $room,int $uid,int $seen,bool $typing=false): void {
    $now=time();
    $current=one('SELECT seen_id,typing_at FROM chat_presence WHERE room=? AND uid=?',[$room,$uid]);
    if (!$current) {
        query('INSERT INTO chat_presence(room,uid,seen_id,active_at,typing_at) VALUES(?,?,?,?,?)',
            [$room,$uid,$seen,$now,$typing?$now:0]);
        return;
    }
    // Multiple tabs can acknowledge old pages after a newer page. Never
    // rewind the shared read cursor or mark a message from another room.
    query('UPDATE chat_presence SET active_at=?,typing_at=?,seen_id=? WHERE room=? AND uid=?',
        [$now,$typing?$now:$current['typing_at'],max($seen,$current['seen_id']),$room,$uid]);
}

function chatMessageChange(string $action,int $id,array $settings,int $uid): string {
    global $staff;
    $report=0;
    if ($action==='chat-resolve') {
        ensure($staff,'Staff access required.',403);
        $report=$id;
        $id=(int)value('SELECT message_id FROM chat_reports WHERE id=?',[$report]);
    }
    $item=one('SELECT m.room,m.author,m.created,u.role FROM chat_messages m JOIN users u ON u.id=m.author
        WHERE m.id=? AND m.created>=?',[$id,chatCutoff($settings)]);
    ensure($item,'Chat not found.',404);
    $room=chatRoom($settings,$item['room']);
    $direct=$room['kind']==='direct';
    $canSend=!$room['locked'] && !chatMuted($uid);
    $rights=chatRights($room,$item,$canSend);
    switch ($action) {
        case 'chat-delete':
            ensure($rights['canDelete'],'You cannot remove this message.',403);
            ensure(!chatHeld($item['author']),'The message is subject to a preservation hold.',409);
            query('DELETE FROM chat_messages WHERE id=?',[$id]);
            query('UPDATE chat_rooms SET pinned=0 WHERE id=? AND pinned=?',[$room['id'],$id]);
            if ($item['author']!==$uid) audit($uid,'Removed chat message #'.$id);
            break;
        case 'chat-edit':
            ensure($rights['canEdit'],'You cannot edit this message.',403);
            ensure(!chatHeld($uid),'The message is subject to a preservation hold.',409);
            throttle('chat-edits:'.$uid,15,60);
            query('UPDATE chat_messages SET body=?,edited=? WHERE id=?',[chatText('body',2000),time(),$id]);
            break;
        case 'chat-react':
            ensure($canSend,'You cannot react in this chat.',403);
            $emoji=field('emoji',16);
            ensure(in_array($emoji,CHAT_REACTIONS,true),'Choose a reaction.');
            $existing=value('SELECT emoji FROM chat_reactions WHERE message_id=? AND uid=?',[$id,$uid]);
            if ($existing) query('DELETE FROM chat_reactions WHERE message_id=? AND uid=?',[$id,$uid]);
            if ($existing!==$emoji)
                query('INSERT INTO chat_reactions(message_id,uid,emoji) VALUES(?,?,?)',[$id,$uid,$emoji]);
            break;
        case 'chat-pin':
            ensure(!$direct && $staff,'Staff access required.',403);
            query('UPDATE chat_rooms SET pinned=? WHERE id=?',[$room['pinned']===$id?0:$id,$room['id']]);
            audit($uid,'Changed chat pin in room #'.$room['id']);
            break;
        case 'chat-report':
            ensure(!$direct && $item['author']!==$uid,'Choose another member’s message in a shared room.',403);
            ensure(!value('SELECT 1 FROM chat_reports WHERE message_id=? AND uid=?',[$id,$uid]),
                'Your report is already awaiting review.',409);
            enforcePublishingLimits('report',$id);
            query('INSERT INTO chat_reports(message_id,uid,reason,created) VALUES(?,?,?,?)',
                [$id,$uid,chatText('reason',240),time()]);
            break;
        case 'chat-resolve':
            ensure(!$direct,'Choose a shared room.',403);
            query('DELETE FROM chat_reports WHERE id=?',[$report]);
            audit($uid,'Resolved chat report #'.$report);
            break;
        default: throw new Problem('Unknown chat action.',400);
    }
    return chatUrl($room['id']);
}

function chatChange(string $action,int $id): string {
    global $db,$me,$staff;
    $uid=member();
    ensure($db->inTransaction(),'Chat changes require the forum write transaction.',500);
    ensure(!$me['blocked'] && chatInstalled(),'Chat unavailable.',404);
    if ($action==='chat-settings' || $action==='chat-room') return chatAdminChange($action,$id);
    if ($action==='chat-mute') return chatMute($id);
    $settings=chatSettings();
    ensure($settings['enabled'],'Chat unavailable.',404);
    if ($action==='chat-block') return chatBlock($uid,$id);
    if ($action==='chat-voice') return voiceSend($id);
    if ($action==='chat-direct') {
        ensure(!chatMuted($uid),'You are muted in chat.',403);
        return chatDirect($settings,$uid);
    }
    if (!in_array($action,['chat-send','chat-read','chat-typing','chat-lock'],true))
        return chatMessageChange($action,$id,$settings,$uid);
    $room=chatRoom($settings,$id);
    if ($action==='chat-lock') {
        ensure($staff && $room['kind']!=='direct','Staff access required.',403);
        query('UPDATE chat_rooms SET locked=? WHERE id=?',[(int)!$room['locked'],$id]);
        audit($uid,'Changed lock on chat room #'.$id);
    } elseif ($action==='chat-read') {
        $message=chatNumber('message',PHP_INT_MAX,false);
        if ($message) ensure(value('SELECT 1 FROM chat_messages WHERE room=? AND id=? AND created>=?',
            [$id,$message,chatCutoff($settings)]),'Message unavailable.',404);
        chatPresence($id,$uid,$message);
    } else {
        ensure(!$room['locked'] && !chatMuted($uid),'You cannot send messages in this chat.',403);
        if ($action==='chat-typing') {
            chatPresence($id,$uid,0,true);
        } else {
            throttle('chat-send:'.$uid,30,60);
            if ($settings['slow'] && !$staff) throttle('chat-slow:'.$uid.':'.$settings['slow'],1,$settings['slow']);
            $reply=chatNumber('reply',PHP_INT_MAX,false);
            if ($reply) ensure(value('SELECT 1 FROM chat_messages WHERE id=? AND room=? AND created>=?',
                [$reply,$id,chatCutoff($settings)]),'The quoted message is unavailable.',404);
            if ($room['kind']==='direct') enforcePublishingLimits('send',$id);
            query('INSERT INTO chat_messages(room,author,body,created,reply) VALUES(?,?,?,?,?)',
                [$id,$uid,chatText('body',2000),time(),$reply]);
            query('UPDATE chat_presence SET typing_at=0 WHERE room=? AND uid=?',[$id,$uid]);
        }
    }
    return chatUrl($id);
}

// Apply the retention window during reads too, so a delayed cleanup job does
// not prolong access. A preservation hold keeps the underlying record intact.
function chatSiteHeld(): bool {
    return !in_array(getenv('CX_ERASURE_HOLD'),[false,'','0'],true);
}
function chatHeld(int $uid): bool {
    return chatSiteHeld() || (bool)value('SELECT 1 FROM privacy_cases WHERE user=? AND legal_hold=1',[$uid]);
}
function chatPrune(): int {
    global $db;
    if (!chatInstalled()) return 0;
    ensure($db->inTransaction(),'Prune chat in a write transaction.',500);
    $cutoff=chatCutoff(chatSettings());
    $removed=0;
    if ($cutoff && !chatSiteHeld()) {
        $removed=query('DELETE FROM chat_messages WHERE created<? AND NOT EXISTS
            (SELECT 1 FROM privacy_cases c WHERE c.user=chat_messages.author AND c.legal_hold=1)',[$cutoff])->rowCount();
        query('UPDATE chat_rooms SET pinned=0 WHERE pinned>0 AND NOT EXISTS
            (SELECT 1 FROM chat_messages m WHERE m.id=chat_rooms.pinned AND m.room=chat_rooms.id)');
    }
    query('DELETE FROM chat_mutes WHERE muted_until<=?',[time()]);
    query('UPDATE chat_presence SET typing_at=0,active_at=0 WHERE active_at>0 AND active_at<=?',[time()-90]);
    return $removed;
}

// Include the rows affected by cascades in the operator's confirmation
// fingerprint. Keep the digest and raw records out of the displayed report.
function chatErasureSummary(int $uid): array {
    ensure(PHP_SAPI==='cli' && $uid>0,'Use the private account erasure command.',403);
    $context=hash_init('sha256');
    $counts=[];
    if (chatInstalled()) {
        $queries=[
            'messages'=>'SELECT * FROM chat_messages WHERE author=:uid ORDER BY id',
            'reactions'=>'SELECT * FROM chat_reactions WHERE uid=:uid OR message_id IN
                (SELECT id FROM chat_messages WHERE author=:uid) ORDER BY message_id,uid',
            'reports'=>'SELECT * FROM chat_reports WHERE uid=:uid OR message_id IN
                (SELECT id FROM chat_messages WHERE author=:uid) ORDER BY id',
            'presence'=>'SELECT * FROM chat_presence WHERE uid=:uid ORDER BY room',
            'mutes'=>'SELECT * FROM chat_mutes WHERE uid=:uid',
            'blocks'=>'SELECT * FROM chat_blocks WHERE uid=:uid OR peer=:uid ORDER BY uid,peer',
            'pins'=>'SELECT id,pinned FROM chat_rooms WHERE pinned IN
                (SELECT id FROM chat_messages WHERE author=:uid) ORDER BY id'
        ];
        if (setting('chat_audio_schema')==='1') $queries['audio']='SELECT a.message_id,a.duration,a.bytes,a.stored_bytes
            FROM chat_audio a JOIN chat_messages m ON m.id=a.message_id WHERE m.author=:uid ORDER BY a.message_id';
        foreach ($queries as $kind=>$sql) {
            $counts[$kind]=0;
            hash_update($context,$kind);
            foreach (query($sql,['uid'=>$uid]) as $row) {
                hash_update($context,serialize($row));
                $counts[$kind]++;
            }
        }
    }
    return ['counts'=>$counts,'digest'=>hash_final($context)];
}
function chatForget(int $uid): void {
    global $db;
    if (!chatInstalled()) return;
    ensure($db->inTransaction() && $uid>0,'Account cleanup requires the write transaction.',500);
    ensure(!chatHeld($uid),'This account is subject to a preservation hold.',409);
    callRevoke($uid);
    query('UPDATE chat_rooms SET pinned=0 WHERE pinned IN (SELECT id FROM chat_messages WHERE author=?)',[$uid]);
    query('DELETE FROM chat_messages WHERE author=?',[$uid]);
    query('DELETE FROM chat_blocks WHERE uid=? OR peer=?',[$uid,$uid]);
    foreach (['chat_mutes','chat_presence','chat_reports','chat_reactions'] as $table)
        query("DELETE FROM $table WHERE uid=?",[$uid]);
}

// Only the requesting member's own text and actions belong in this export.
// Do not include private room names, peers, quotes, other people's messages
// or moderation decisions, even when the requester is a moderator.
function chatExportQueries(): array {
    if (!chatInstalled()) return [];
    $cutoff=chatCutoff(chatSettings());
    return [
        'chat_messages'=>"SELECT id,room,body,created,edited,reply FROM chat_messages
            WHERE author=:uid AND created>=$cutoff ORDER BY id",
        'chat_reactions'=>"SELECT r.message_id,r.emoji FROM chat_reactions r JOIN chat_messages m ON m.id=r.message_id
            WHERE r.uid=:uid AND m.created>=$cutoff ORDER BY r.message_id",
        'chat_reports'=>"SELECT r.message_id,r.reason,r.created FROM chat_reports r JOIN chat_messages m ON m.id=r.message_id
            WHERE r.uid=:uid AND m.created>=$cutoff ORDER BY r.id"
    ];
}
