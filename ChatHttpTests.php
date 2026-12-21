<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

// Called only by MysqlTests.php on a newly installed disposable database.
// Keep separate browser sessions to exercise the actual HTTP permission gates.
function chatQaRequest(TestClient $client,string $path,?array $post,array $headers,int $expected): array {
    $curl=curl_init($client->origin.'/'.$path);
    curl_setopt_array($curl,[CURLOPT_PROXY=>'',CURLOPT_COOKIE=>$client->cookie,CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_HEADER=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_TIMEOUT=>15,CURLOPT_FOLLOWLOCATION=>false]);
    if ($post!==null) curl_setopt($curl,CURLOPT_POSTFIELDS,['csrf'=>$client->csrf]+$post);
    $reply=curl_exec($curl);
    check(is_string($reply) && curl_getinfo($curl,CURLINFO_RESPONSE_CODE)===$expected,'chat transport status '.$expected.' '.($post['action']??$path));
    $length=curl_getinfo($curl,CURLINFO_HEADER_SIZE);
    return [substr($reply,0,$length),substr($reply,$length)];
}
function chatQaUser(string $base,string $name,string $role='member'): array {
    $password=bin2hex(random_bytes(24));
    $email=strtolower($name).'@example.test';
    $id=add('users',['name'=>$name,'role'=>$role,'joined'=>time()-864000,'email'=>$email,'password'=>passwordFor($password)]);
    $client=new TestClient($base,false);
    $client->request('?p=login');
    $client->action('login',compact('email','password'));
    $client->request('?p=settings');
    return [$client,$id];
}
function chatQaAddons(TestClient $admin,TestClient $reader,TestClient $guest): void {
    $guest->request('?p=addons',null,403);
    $reader->request('?p=addons',null,403);
    $reader->action('addon-install',['addon'=>'notice-board'],403);
    $revision=static function(string $action,string $name)use($admin):array {
        $page=$admin->request('?p=addons');
        $form='~name="action" value="addon-'.$action.'"[^<]*(?:<input[^>]*>)*?<input type="hidden" name="addon" value="'.$name.'"><input type="hidden" name="revision" value="([a-f0-9]{64})"~';
        check(preg_match($form,$page,$match)===1,"add-on form $name $action");
        return ['addon'=>$name,'revision'=>$match[1]];
    };
    $packages=['notice-board','event-clock','reading-time','open-questions','community-goal','community-pulse'];
    foreach ($packages as $name) {
        $request=$revision('install',$name);
        $admin->action('addon-install',$request);
        $admin->action('addon-install',$request,409);
        $admin->action('addon-enable',$revision('enable',$name));
    }
    $pulse='?p=addon&slug=community-pulse';
    check(str_contains($guest->request($pulse),'Community pulse'),'public extension page');
    child(['addon-tasks']);
    $request=$revision('save','notice-board')+['priority'=>1,'audience'=>'members','opt-headline'=>'Weekly roundup',
        'opt-message'=>'Members only <em>announcement</em>','opt-button'=>'Read','opt-placement'=>'directory'];
    $admin->action('addon-save',['opt-link'=>'http://insecure.example.test']+$request,422);
    $admin->action('addon-save',$request);
    check(!str_contains($guest->request(),'Weekly roundup'),'member notice omitted for guests');
    $home=$reader->request();
    check(str_contains($home,'Weekly roundup') && str_contains($home,'&lt;em&gt;announcement&lt;/em&gt;'),'member notice is escaped');
    foreach ($packages as $name) {
        $admin->action('addon-disable',$revision('disable',$name));
        $request=$revision('uninstall',$name);
        if ($name==='notice-board') $admin->action('addon-uninstall',$request+['confirm'=>'other'],422);
        $admin->action('addon-uninstall',$request+['confirm'=>$name]);
    }
    check(!str_contains($reader->request(),'Weekly roundup'),'uninstalled notice removed');
    $guest->request($pulse,null,404);
}

function chatHttpTests(TestClient $admin,TestClient $guest): void {
    global $db;
    require_once __DIR__.'/Chat.php';
    [$first,$uid]=chatQaUser($admin->origin,'Quinn');
    [$other,$peer]=chatQaUser($admin->origin,'Riley');
    [$mod,$mid]=chatQaUser($admin->origin,'Morgan','moderator');
    check(chatInstalled() && !chatEnabled(),'new installations start with chat off');
    child(['chat-setup']);
    check((int)value('SELECT count(*) FROM chat_rooms')===1,'repeat setup leaves one general room');
    $prompt=$guest->request('?p=chat',null,403);
    check(str_contains($prompt,'data-theme=') && str_contains($prompt,'<footer')
        && str_contains($prompt,'name="action" value="login"') && !str_contains($prompt,'data-chat ')
        && str_contains($prompt,'name="return_chat" value="1"') && !str_contains($prompt,'chat.js')
        && !str_contains($guest->headers,'microphone=(self)'),'themed chat sign-in');
    foreach (['chat-poll','chat-admin','chat-audio'] as $route) {
        $denied=$guest->request('?p='.$route,null,403);
        check(!str_contains($denied,'name="action" value="login"'),'no login form on other chat routes');
    }
    $disabled=$first->request('?p=chat',null,404);
    check(str_contains($disabled,'data-theme=') && str_contains($disabled,'<footer')
        && !str_contains($disabled,'data-chat '),'disabled chat retains the forum theme');
    $first->request('?p=chat-admin',null,403);
    $settings=['enabled'=>'on','direct'=>'on','slow'=>0,'retention'=>30];
    $first->action('chat-settings',$settings,403);
    $mod->action('chat-settings',$settings,403);
    $admin->action('chat-settings',['slow'=>'-1']+$settings,422);
    $admin->action('chat-settings',$settings);
    check(str_contains($admin->request('?p=chat-admin'),'chat-room'),'administrator can manage rooms');
    $id=(int)value("SELECT id FROM chat_rooms WHERE kind='members'");
    $chat='?p=chat&id='.$id;
    $poll='?p=chat-poll&id='.$id;
    $screen=$first->request($chat);
    check(str_contains($screen,'data-chat') && str_contains($screen,'chat.js') && str_contains($screen,'chat.css'),'chat client included');
    check(stripos($first->headers,'no-store')!==false && stripos($first->headers,'no-referrer')!==false,'private chat headers');
    $first->request('',['csrf'=>'expired','action'=>'chat-send','id'=>$id,'body'=>'Never sent'],403);
    foreach (['   ',"\u{200b}",str_repeat('λ',2001)] as $body) $first->action('chat-send',compact('id','body'),422);
    check(!value('SELECT count(*) FROM chat_messages'),'failed sends leave no messages');
    $text='Park meetup <b>Saturday</b> 🌳';
    [$headers,$empty]=chatQaRequest($first,'',['action'=>'chat-send','id'=>$id,'body'=>$text],['X-CommunityEx-Chat: 1'],204);
    check($empty==='' && stripos($headers,'Location:')!==false,'progressive send via fetch');
    $message=(int)value('SELECT id FROM chat_messages WHERE author=?',[$uid]);
    check($message>0,'chat message persisted');
    $payload=json_decode($other->request($poll),true,16,JSON_THROW_ON_ERROR);
    check($payload['room']===$id && str_contains($payload['fragments']['feed'],'&lt;b&gt;Saturday&lt;/b&gt;'),'poll supplies escaped data');
    chatQaRequest($other,$poll,null,['X-Chat-View: expired'],403);
    chatQaRequest($other,$poll,null,['X-Chat-View: '.$payload['view'],'X-Chat-Revision: '.$payload['revision']],204);
    $other->action('chat-read',compact('id','message'));
    $other->action('chat-typing',compact('id'));
    $other->action('chat-edit',['id'=>$message,'body'=>'Wrong author'],403);
    $other->action('chat-delete',['id'=>$message],403);
    $other->action('chat-pin',['id'=>$message],403);
    $other->action('chat-react',['id'=>$message,'emoji'=>'👍']);
    $other->action('chat-send',['id'=>$id,'reply'=>$message,'body'=>'See you there']);
    $first->action('chat-edit',['id'=>$message,'body'=>'Saturday at noon']);
    check(str_contains($other->request($chat.'&filter=Saturday'),'Saturday at noon'),'search sees the edited text');
    $mod->action('chat-pin',['id'=>$message]);
    $other->action('chat-report',['id'=>$message,'reason'=>'Ask staff to check']);
    check(str_contains($mod->request($chat),'Ask staff to check') && !str_contains($first->request($chat),'Ask staff to check'),'reports restricted to staff');
    $report=(int)value('SELECT id FROM chat_reports WHERE message_id=?',[$message]);
    $mod->action('chat-resolve',['id'=>$report]);
    $mod->action('chat-lock',['id'=>$id]);
    $first->action('chat-send',['id'=>$id,'body'=>'room closed'],403);
    $mod->action('chat-lock',['id'=>$id]);
    $mod->action('chat-mute',['id'=>$uid,'room'=>$id,'minutes'=>60]);
    $first->action('chat-send',['id'=>$id,'body'=>'muted'],403);
    $mod->action('chat-mute',['id'=>$uid,'room'=>$id,'minutes'=>0]);
    $admin->action('chat-room',['name'=>'Review room','kind'=>'staff','description'=>'Internal reviews']);
    $staff=(int)value("SELECT id FROM chat_rooms WHERE kind='staff'");
    $mod->action('chat-send',['id'=>$staff,'body'=>'Staff discussion']);
    $first->request('?p=chat-poll&id='.$staff,null,404);
    $first->action('chat-send',['id'=>$staff,'body'=>'no access'],404);
    check(!str_contains($first->request($chat),'Review room'),'staff room name hidden');
    $first->action('chat-direct',['name'=>'Riley']);
    $direct=(int)value("SELECT id FROM chat_rooms WHERE kind='direct'");
    $first->action('chat-send',['id'=>$direct,'body'=>'Only between us']);
    $other->action('chat-send',['id'=>$direct,'reply'=>$message,'body'=>'cross-room quote'],404);
    check(str_contains($other->request('?p=chat&id='.$direct),'Only between us'),'direct recipient');
    foreach ([$mod,$admin] as $observer) {
        $observer->request('?p=chat&id='.$direct,null,404);
        $observer->request('?p=chat-poll&id='.$direct,null,404);
    }
    $first->action('chat-block',['id'=>$peer]);
    $other->request('?p=chat-poll&id='.$direct,null,404);
    $other->action('chat-send',['id'=>$direct,'body'=>'blocked'],404);
    $first->action('chat-block',['id'=>$peer]);
    $other->request('?p=chat&id='.$direct);
    $export=query(chatExportQueries()['chat_messages'],['uid'=>$uid])->fetchAll();
    check(count($export)===2 && !str_contains(json_encode($export),'See you there'),'export contains only own messages');
    $mod->action('chat-delete',['id'=>$message]);
    check(!str_contains($other->request($chat),'Saturday at noon'),'deleted text removed from quotes and pin');
    chatQaAddons($admin,$first,$guest);
    query('UPDATE users SET version=version+1 WHERE id=?',[$uid]);
    $first->request($poll,null,403);
    $first->action('chat-send',['id'=>$id,'body'=>'stale login'],403);
    $admin->action('chat-settings',['slow'=>2,'retention'=>30]);
    $other->request($poll,null,404);
    child(['chat-prune']);
    check(!chatEnabled(),'chat disabled immediately');
}

