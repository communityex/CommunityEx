<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/Database.php';
require_once __DIR__.'/Actions.php';
require_once __DIR__.'/Chat.php';

if (!function_exists('member')) {
    function member(): int {
        global $me;
        ensure($me,'Sign in to continue.',403);
        return $me['id'];
    }
}

// Start with an empty disposable installation. These checks exercise the actual
// store, policy and mutations. HTTP tests cover the session and token checks.
function chatBackendChecks(): int {
    global $db;
    ensure(!value('SELECT count(*) FROM users'),'Use an empty disposable installation.');
    $checks=0;
    $assert=static function(bool $ok,string $label) use(&$checks):void {
        ensure($ok,'Chat test failed: '.$label);
        $checks++;
    };
    $deny=static function(int $code,callable $fn) use($assert):void {
        try {$fn();}
        catch (Problem $e) {
            $assert($e->getCode()===$code,'expected status '.$code.', got '.$e->getCode().' '.$e->getMessage());
            return;
        }
        throw new RuntimeException('Expected rejection with status '.$code);
    };
    $as=static function(int $id,bool $unlocked=true):void {
        global $me,$admin,$staff;
        $me=one('SELECT * FROM users WHERE id=?',[$id]);
        $admin=$unlocked && ($me['role']??'')==='admin';
        if (!$unlocked && $me) $me['role']='member';
        $staff=$admin || ($me['role']??'')==='moderator';
    };
    $post=static function(string $key,int $id=0,array $fields=[]):string {
        $_POST=array_map(static fn($v)=>is_int($v)?(string)$v:$v,$fields);
        return atomic(static fn()=>chatChange('chat-'.$key,$id));
    };
    $body=['body'=>'Good morning 👋'];
    $policy=['enabled'=>'on','direct'=>'on','slow'=>0,'retention'=>30];
    $latest=static fn()=>(int)value('SELECT MAX(id) FROM chat_messages');
    chatInstall($db);
    chatInstall($db);
    $assert(!chatEnabled() && chatInstalled() && (int)value('SELECT COUNT(*) FROM chat_rooms')===1,
        'idempotent installation, disabled until configured');
    $lobby=(int)value('SELECT id FROM chat_rooms');
    foreach (['Owner'=>'admin','Ann'=>'member','Ben'=>'member','Mod'=>'moderator','Cat'=>'member'] as $name=>$role)
        $users[$name]=add('users',['name'=>$name,'role'=>$role,'password'=>'test-only','joined'=>time()-864000]);
    ['Owner'=>$owner,'Ann'=>$ann,'Ben'=>$ben,'Mod'=>$mod,'Cat'=>$cat]=$users;
    $team=add('teams',['name'=>'Writers']);
    query('INSERT INTO membership(user,team) VALUES(?,?)',[$ann,$team]);
    $as($owner,false);
    $deny(403,fn()=>chatAdminState());
    $deny(403,fn()=>$post('settings',0,$policy));
    $as($owner);
    $deny(404,fn()=>chatState());
    $deny(404,fn()=>$post('send',$lobby,$body));
    foreach ([['enabled'=>['evil']],['slow'=>301],['retention'=>-1],['retention'=>3651],['slow'=>'2e2']] as $bad)
        $deny(422,fn()=>$post('settings',0,$bad+$policy));
    $post('settings',0,$policy);
    $assert(chatEnabled() && chatSettings()['direct'],'chat activated');
    query("UPDATE chat_rooms SET kind='staff' WHERE id=?",[$lobby]);
    $as($ben);
    $empty=chatState(allowEmpty:true);
    $assert(!$empty['rooms'] && !$empty['room'] && !$empty['messages'] && !$empty['canSend'],'empty chat directory');
    $deny(404,fn()=>chatState($lobby,allowEmpty:true));
    $deny(404,fn()=>chatState());
    $as($owner);
    query("UPDATE chat_rooms SET kind='members' WHERE id=?",[$lobby]);
    $post('room',0,['kind'=>'staff','name'=>'Staff only']);
    $staffId=(int)value("SELECT id FROM chat_rooms WHERE kind='staff'");
    $post('room',0,['kind'=>'group','name'=>'Test writers','team'=>$team]);
    $writers=(int)value("SELECT id FROM chat_rooms WHERE kind='group'");
    $post('room',$writers,['kind'=>'group','team'=>$team,'name'=>'Writers','description'=>'Group room']);
    $assert(count(chatAdminState()['rooms'])===3 && chatState($writers)['room']['name']==='Writers','admin edits');
    $deny(422,fn()=>$post('room',$writers,['kind'=>'members','name'=>'Leak']));
    $deny(422,fn()=>$post('room',0,['kind'=>'direct','name'=>'Invalid']));
    $deny(422,fn()=>$post('room',0,['kind'=>'group','name'=>'Invalid','team'=>999999]));
    $post('send',$staffId,['body'=>'Private staff memo']);
    $secret=$latest();
    $as(0);
    $deny(403,fn()=>chatState($lobby));
    $assert(chatUnreadCount()===0,'guest counter');
    $as($ann);
    $assert(count(chatState()['rooms'])===2 && chatUnreadCount()===0,'shared and group only');
    $deny(404,fn()=>chatState($staffId));
    $deny(404,fn()=>$post('send',$writers,['reply'=>$secret]+$body));
    $deny(403,fn()=>$post('room',0,['kind'=>'members','name'=>'Leak']));
    $deny(403,fn()=>$post('mute',$ben,['minutes'=>10]));
    foreach (['',"\u{200B}",'  ',"\x00",str_repeat('z',2001),['text'],"\xFF"] as $bad)
        $deny(422,fn()=>$post('send',$writers,['body'=>$bad]));
    $post('send',$writers,$body);
    $groupMessage=$latest();
    $post('typing',$writers);
    $as($ben);
    $assert(count(chatState()['rooms'])===1 && !chatUnreadCount(),'group privacy');
    foreach (['send','read','typing','lock'] as $action)
        $deny(404,fn()=>$post($action,$writers,$body));
    foreach (['edit','delete','react','report','pin'] as $action)
        $deny(404,fn()=>$post($action,$groupMessage,$body));
    $as($mod);
    $deny(404,fn()=>chatState($writers));
    $assert(chatState($staffId)['messages'][0]['id']===$secret,'moderator staff access');
    $as($owner);
    $assert(chatState($writers)['people'][0]['typing'],'typing visible in allowed room');
    query('DELETE FROM membership WHERE user=?',[$ann]);
    $assert(chatState($writers)['people']===[],'removing membership also hides presence');
    $as($ann);
    $deny(404,fn()=>chatState($writers));
    $deny(404,fn()=>$post('edit',$groupMessage,$body));
    $post('send',$lobby,$body);
    $msg=$latest();
    $post('edit',$msg,['body'=>'First <script> & ©']);
    $as($ben);
    $assert(chatUnreadCount()===1 && chatState()['messages'][0]['edited']>0,'edited unread');
    $deny(403,fn()=>$post('edit',$msg,$body));
    $deny(403,fn()=>$post('delete',$msg));
    $deny(403,fn()=>$post('pin',$msg));
    $deny(404,fn()=>$post('read',$lobby,['message'=>$secret]));
    $post('send',$lobby,['reply'=>$msg]+$body);
    $reply=$latest();
    $state=chatState();
    $assert($state['messages'][1]['quote']==='First <script> & ©','reply quotes stored plain text');
    $post('read',$lobby,['message'=>$reply]);
    $post('read',$lobby,['message'=>$msg]);
    $post('read',$lobby,['message'=>0]);
    $assert(chatUnreadCount()===0 && (int)value('SELECT seen_id FROM chat_presence WHERE uid=? AND room=?',[$ben,$lobby])===$reply,
        'monotonic read cursor');
    $deny(422,fn()=>$post('react',$msg,['emoji'=>'other']));
    foreach (['😂','👍','👍'] as $i=>$emoji) {
        $post('react',$msg,['emoji'=>$emoji]);
        $item=chatState()['messages'][0];
        $assert($item['reaction']===($i===2?'':$emoji) && $item['reactions']===($i===2?[]:[$emoji=>1]),'reaction toggle');
    }
    $post('report',$msg,['reason'=>'Please review']);
    $deny(409,fn()=>$post('report',$msg,['reason'=>'Duplicate']));
    $assert(chatState()['reports']===[],'reports private');
    $as($mod);
    $report=chatState()['reports'][0];
    $assert($report['message']===$msg && $report['name']==='Ben' && $report['username']==='Ann','report review');
    $post('resolve',$report['id']);
    $assert(!chatState()['reports'],'report resolved');
    $post('pin',$msg);
    $post('lock',$lobby);
    $as($ann);
    $assert(!chatState()['canSend'] && chatState()['pin']['id']===$msg,'pin and lock');
    $deny(403,fn()=>$post('send',$lobby,$body));
    $deny(403,fn()=>$post('edit',$msg,$body));
    $as($mod);
    $post('lock',$lobby);
    $post('mute',$ann,['minutes'=>5,'room'=>$lobby]);
    $deny(403,fn()=>$post('mute',$owner,['minutes'=>5]));
    $deny(422,fn()=>$post('mute',$ann,['minutes'=>10081]));
    $as($ann);
    $assert(!chatState()['canSend'] && chatState()['muted']>time(),'muted state');
    $deny(403,fn()=>$post('send',$lobby,$body));
    $deny(403,fn()=>$post('typing',$lobby));
    $deny(403,fn()=>$post('direct',0,['name'=>'Ben']));
    $as($owner);
    $assert(chatAdminState()['mutes'][0]['uid']===$ann,'admin active mutes');
    $post('mute',$ann,['minutes'=>0]);
    $post('delete',$msg);
    $assert(!chatState()['pin'] && chatState()['messages'][0]['quote']==='','deletion removes pin and reply text');

    // Direct chats share the inbox limits and immediately respect changes
    // to group membership, account status, directory privacy and DM blocks.
    $as($ann);
    foreach (['Owner X','Ann'] as $name) $deny(404,fn()=>$post('direct',0,['name'=>$name]));
    configure('daily_conversations','1');
    configure('daily_messages','1');
    $post('direct',0,['name'=>'Ben']);
    $dm=(int)value("SELECT id FROM chat_rooms WHERE kind='direct'");
    $assert($dm && $post('direct',0,['name'=>'Ben'])===chatUrl($dm),'idempotent direct chat');
    $deny(429,fn()=>$post('direct',0,['name'=>'Cat']));
    $post('send',$dm,['body'=>'Confidential note']);
    $private=$latest();
    $deny(429,fn()=>$post('send',$dm,$body));
    $deny(429,fn()=>atomic(fn()=>enforcePublishingLimits('send',1)));
    configure('daily_messages','60');
    configure('daily_conversations','20');
    query('INSERT INTO membership(user,team) VALUES(?,?)',[$ann,$team]);
    query('INSERT INTO group_limits(team,messages) VALUES(?,0)',[$team]);
    $deny(403,fn()=>$post('send',$dm,$body));
    $deny(403,fn()=>$post('direct',0,['name'=>'Cat']));
    query('DELETE FROM group_limits WHERE team=?',[$team]);
    query('UPDATE users SET listed=0 WHERE id=?',[$ben]);
    $deny(404,fn()=>chatState($dm));
    $deny(404,fn()=>$post('direct',0,['name'=>'Ben']));
    query('UPDATE users SET listed=1,blocked=1 WHERE id=?',[$ben]);
    $deny(404,fn()=>$post('send',$dm,$body));
    query('UPDATE users SET blocked=0 WHERE id=?',[$ben]);
    $as($ben);
    $assert(chatState($dm)['room']['name']==='Ann' && chatState($dm)['room']['unread']===1,'recipient inbox');
    $assert($post('direct',0,['name'=>'Ann'])===chatUrl($dm),'canonical participant pair');
    $deny(403,fn()=>$post('report',$private,['reason'=>'No leak']));
    $post('block',$ann);
    $deny(404,fn()=>chatState($dm));
    $assert(chatState()['blocks'][0]['uid']===$ann,'block list');
    $as($ann);
    $deny(404,fn()=>$post('send',$dm,$body));
    $deny(404,fn()=>$post('direct',0,['name'=>'Ben']));
    $as($ben);
    $post('block',$ann);
    $assert(chatState($dm)['messages'][0]['id']===$private,'unblock restores access');
    foreach ([$cat,$mod,$owner] as $viewer) {
        $as($viewer);
        $deny(404,fn()=>chatState($dm));
        $deny(404,fn()=>$post('delete',$private));
        $deny(404,fn()=>$post('pin',$private));
        $deny(404,fn()=>$post('send',$lobby,['reply'=>$private]+$body));
    }
    $assert(count(chatAdminState()['rooms'])===3,'staff never see other direct chats');
    $deny(404,fn()=>$post('room',$dm,['name'=>'Change audience']));
    $post('settings',0,['direct'=>'0']+$policy);
    $as($ben);
    $deny(404,fn()=>chatState($dm));
    $as($owner);
    $post('settings',0,['slow'=>60]+$policy);
    $as($cat);
    $post('send',$lobby,$body);
    $deny(429,fn()=>$post('send',$lobby,$body));
    $as($owner);
    $post('settings',0,$policy);
    for ($i=0;$i<46;$i++) {
        query('INSERT INTO chat_messages(room,author,body,created) VALUES(?,?,?,?)',
            [$lobby,$ben,'History '.$i,time()]);
    }
    $first=chatState($lobby,0,'history');
    $second=chatState($lobby,$first['older'],'History');
    $assert(count($first['messages'])===40 && count($second['messages'])===6 && !$second['older']
        && $second['messages'][5]['body']==='History 5' && $first['messages'][0]['body']==='History 6',
        'cursor search pagination');
    $assert(!chatState($lobby,0,"' OR 1=1 --")['messages'] && !chatState($lobby,0,'%')['messages'],'literal search');
    $deny(400,fn()=>chatState($lobby,0,str_repeat('z',101)));
    $deny(400,fn()=>chatState($lobby,-1));
    $as($ben);
    $assert(count(rows(chatExportQueries()['chat_messages'],['uid'=>$ben]))===47,'own messages export only');
    $as($ann);
    $post('react',$reply,['emoji'=>'❤️']);
    $post('report',$reply,['reason'=>'Review']);
    $assert(count(rows(chatExportQueries()['chat_reactions'],['uid'=>$ann]))===1
        && count(rows(chatExportQueries()['chat_reports'],['uid'=>$ann]))===1,'reaction and report export');
    query('INSERT INTO privacy_cases(user,kind,created,updated,legal_hold) VALUES(?,?,?,?,1)',[$ann,'access',time(),time()]);
    $deny(409,fn()=>$post('delete',$private));
    $deny(409,fn()=>$post('edit',$private,$body));
    $deny(409,fn()=>atomic(fn()=>chatForget($ann)));
    query('UPDATE chat_messages SET created=? WHERE id IN (?,?)',[time()-86400*31,$private,$reply]);
    $assert(!chatState($dm)['messages'] && !chatState($dm)['room']['unread'],'expired chat hidden before pruning');
    $deny(404,fn()=>$post('edit',$private,$body));
    $siteHold=getenv('CX_ERASURE_HOLD');
    try {
        putenv('CX_ERASURE_HOLD=1');
        $assert(atomic(fn()=>chatPrune())===0,'site hold prevents retention cleanup');
        $deny(409,fn()=>atomic(fn()=>chatForget($ben)));
    } finally {
        putenv($siteHold===false?'CX_ERASURE_HOLD':'CX_ERASURE_HOLD='.$siteHold);
    }
    $assert(atomic(fn()=>chatPrune())===1 && (int)value('SELECT count(*) FROM chat_messages WHERE id=?',[$private])===1,
        'expiry excludes preservation hold');
    query('UPDATE privacy_cases SET legal_hold=0 WHERE user=?',[$ann]);
    $assert(atomic(fn()=>chatPrune())===1,'release hold');
    $post('send',$lobby,$body);
    $summary=chatErasureSummary($ann);
    $assert($summary['counts']['messages']===2 && $summary['counts']['presence']===1,'review affected rows');
    $post('edit',$latest(),['body'=>'Revised']);
    $assert($summary['digest']!==chatErasureSummary($ann)['digest'],'edit invalidates erasure preview');
    atomic(fn()=>chatForget($ann));
    foreach (chatExportQueries() as $sql) $assert(!rows($sql,['uid'=>$ann]),'privacy cleanup');
    $assert(!value('SELECT count(*) FROM chat_presence WHERE uid=?',[$ann]),'presence removed');
    $as($owner);
    $post('settings',0,['enabled'=>'0']+$policy);
    $deny(404,fn()=>chatState());
    $assert(!chatUnreadCount() && !chatEnabled(),'disabled chat cannot reveal counts');
    return $checks;
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    if (($argv[1]??'')==='--server') {
        // Only an explicitly selected empty loopback test database qualifies.
        // No existing database is dropped. The installer rejects non-empty targets.
        $temp=sys_get_temp_dir().'/cx-chat-'.bin2hex(random_bytes(10));
        ensure(mkdir($temp,0700),'Cannot create a private test directory.');
        putenv('CX_DATA='.$temp);
        try {
            $cfg=DatabaseConfig::defaults();
            ensure(in_array($cfg['host'],['localhost','127.0.0.1','::1'],true)
                && in_array($cfg['driver'],['mysql','mariadb','pgsql'],true)
                && preg_match('/^cx_[a-zA-Z0-9_]{1,52}$/D',$cfg['name']),'Use a blank local cx_ test database.');
            DatabaseConfig::install($cfg,static function(PDO $db):void {});
            $db=connect();
            echo 'PASS '.$cfg['driver'].' '.chatBackendChecks()." chat checks.\n";
        } finally {
            $db=null;
            if (is_file($temp.'/'.DatabaseConfig::FILE)) unlink($temp.'/'.DatabaseConfig::FILE);
            rmdir($temp);
        }
    } else {
        $db=connect(true,':memory:');
        echo 'PASS sqlite '.chatBackendChecks()." chat checks.\n";
    }
}
