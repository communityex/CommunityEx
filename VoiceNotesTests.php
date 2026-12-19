<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/tests.php';
require_once __DIR__.'/Chat.php';
require_once __DIR__.'/VoiceNotes.php';

// The fixture creates a quiet synthetic tone. These tests never open a
// microphone or touch an operator's existing installation.
function voiceTestWav(int $samples): string {
    $tone='';
    for ($n=0;$n<160;$n++) $tone.=pack('v',(int)(2500*sin(2*pi()*400*$n/16000)));
    $pcm=substr(str_repeat($tone,intdiv($samples+159,160)),0,$samples*2);
    return pack('a4Va8VvvVVvva4V','RIFF',36+strlen($pcm),'WAVEfmt ',16,1,1,16000,32000,2,16,'data',strlen($pcm)).$pcm;
}

function voiceFormatChecks(): void {
    $minimum=voiceTestWav(4000);
    $maximum=voiceTestWav(480000);
    foreach ([$minimum,$maximum] as $wave)
        check(voiceDecode(base64_encode($wave))===$wave,'allowed voice duration');
    foreach ([null,[],42,'','abc',str_repeat('A',1280061),base64_encode(voiceTestWav(3999)),
        base64_encode(voiceTestWav(480001)),base64_encode($minimum)."\n",base64_encode($minimum."1234"),
        base64_encode(substr($maximum,0,-1)),base64_encode(str_repeat('x',16000))] as $bad)
        rejects(fn()=>voiceDecode($bad),'recorded voice note');
    for ($i=0;$i<44;$i++) {
        $invalid=$minimum;
        $invalid[$i]=chr(ord($invalid[$i])^1);
        rejects(fn()=>voiceDecode(base64_encode($invalid)),'recorded voice note');
    }
}

function voiceHttpChecks(string $dir): void {
    global $db;
    $db=connect(true);
    chatInstall($db);
    voiceInstall($db);
    $password=bin2hex(random_bytes(20));
    $hash=passwordFor($password);
    foreach (['Owner'=>'admin','Writer'=>'member','Reader'=>'member','Peer'=>'member'] as $name=>$role)
        $ids[$name]=add('users',['name'=>$name,'role'=>$role,'password'=>$hash,
            'email'=>strtolower($name).'@example.test','joined'=>time()-864000]);
    $room=(int)value('SELECT id FROM chat_rooms');
    $team=add('teams',['name'=>'Listeners']);
    query('INSERT INTO membership(user,team) VALUES(?,?)',[$ids['Writer'],$team]);
    query('INSERT INTO group_limits(team,upload_mib) VALUES(?,0)',[$team]);
    withServer($dir,static function(string $origin) use($password,$room,$team,$ids):void {
        $login=static function(string $name) use($password,$origin): TestClient {
            $client=new TestClient($origin);
            $client->request('?p=login');
            $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
            $client->request('?p=settings');
            return $client;
        };
        $admin=$login('owner');
        $writer=$login('writer');
        $reader=$login('reader');
        $guest=new TestClient($origin);
        $cfg=['slow'=>0,'retention'=>1,'enabled'=>'on','direct'=>'on'];
        $wave=voiceTestWav(16001);
        $data=['audio'=>base64_encode($wave)];
        $note=['id'=>$room]+$data;
        $page='?p=chat&id='.$room;
        $admin->action('chat-settings',$cfg);
        check(!str_contains($writer->request($page),'voice-notes.js') && str_contains($writer->headers,'microphone=()'),
            'chat microphone disabled by default');
        $writer->action('chat-voice',$note,404);
        $admin->action('chat-settings',$cfg+['voice'=>'on']);
        check(!str_contains($writer->request('?p=settings'),'voice-notes.js') && str_contains($writer->headers,'microphone=()'),
            'unrelated member pages keep the default microphone restriction');
        $chat=$writer->request($page);
        check(str_contains($chat,'data-voice') && str_contains($chat,'voice-notes.js'),'recorder available to members');
        check(str_contains($writer->headers,'microphone=(self)') && str_contains($writer->headers,"media-src 'self' blob:"),
            'same origin microphone and local media preview');
        $guest->request($page,null,403);
        check(str_contains($guest->headers,'microphone=()'),'guest microphone disabled');
        $writer->request('',['csrf'=>'invalid','action'=>'chat-voice']+$note,403);
        $writer->action('chat-voice',$note,403);
        query('UPDATE group_limits SET upload_mib=1 WHERE team=?',[$team]);
        $writer->action('chat-voice',['audio'=>'bad']+$note,422);
        $admin->action('chat-lock',['id'=>$room]);
        $writer->action('chat-voice',$note,403);
        $admin->action('chat-lock',['id'=>$room]);
        $admin->action('chat-mute',['id'=>$ids['Writer'],'minutes'=>5,'room'=>$room]);
        $writer->action('chat-voice',$note,403);
        $admin->action('chat-mute',['id'=>$ids['Writer'],'minutes'=>0,'room'=>$room]);
        check(!value('SELECT count(*) FROM chat_messages') && !storageBudget()['used'],'failed sends leave no rows');
        $writer->action('chat-voice',['body'=>'forged','reply'=>1234]+$note);
        $id=(int)value('SELECT message_id FROM chat_audio');
        $path='?p=chat-audio&id='.$id;
        check(value('SELECT body FROM chat_messages WHERE id=?',[$id])==='Voice message','fixed initial body');
        check((int)value('SELECT duration FROM chat_audio WHERE message_id=?',[$id])===2,'seconds round up');
        check(storageBudget()['used']===strlen($data['audio']),'encoded community storage usage');
        check((int)value('SELECT bytes FROM member_upload_usage WHERE member=?',[$ids['Writer']])===strlen($wave),'decoded member charge');
        $chat=$reader->request($page);
        check(str_contains($chat,'chat-audio') && !str_contains($chat,$data['audio']),'payload never embedded in chat');
        $guest->request($path,null,403);
        check($reader->request($path)===$wave,'exact playback');
        foreach (['Content-Type: audio/wav','private, no-store','Cross-Origin-Resource-Policy: same-origin','nosniff'] as $h)
            check(stripos($reader->headers,$h)!==false,'protected audio response');
        check($reader->request($path,null,206,'0-43')===substr($wave,0,44),'header byte range');
        check($reader->request($path,null,206,'-8')===substr($wave,-8),'suffix range');
        check($reader->request($path,null,416,'999999-')==='','invalid range');
        $head=curl_init($origin.'/'.$path);
        curl_setopt_array($head,[CURLOPT_PROXY=>'',CURLOPT_COOKIE=>$reader->cookie,CURLOPT_NOBODY=>true,
            CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10]);
        check(curl_exec($head)==='' && curl_getinfo($head,CURLINFO_RESPONSE_CODE)===200 &&
            curl_getinfo($head,CURLINFO_CONTENT_LENGTH_DOWNLOAD_T)===strlen($wave),'HEAD response');
        $admin->action('chat-settings',$cfg);
        $reader->request($path,null,404);
        $admin->action('chat-settings',$cfg+['voice'=>'on']);
        $writer->action('chat-direct',['name'=>'Reader']);
        $dm=(int)value("SELECT id FROM chat_rooms WHERE kind='direct'");
        $writer->action('chat-voice',['id'=>$dm]+$data);
        $private=(int)value('SELECT MAX(message_id) FROM chat_audio');
        $direct='?p=chat-audio&id='.$private;
        $admin->request($direct,null,404);
        $login('peer')->request($direct,null,404);
        check($reader->request($direct)===$wave,'eligible private participant');
        $reader->action('chat-block',['id'=>$ids['Writer']]);
        $writer->request($direct,null,404);
        $reader->action('chat-block',['id'=>$ids['Writer']]);
        $writer->action('chat-delete',['id'=>$private]);
        $reader->request($direct,null,404);
        check(storageBudget()['used']===strlen($data['audio']),'delete releases retained bytes');
        $long=['id'=>$room,'audio'=>base64_encode(voiceTestWav(480000))];
        query('UPDATE storage_budget SET total_mib=1 WHERE id=1');
        $writer->action('chat-voice',$long,422);
        query('UPDATE storage_budget SET total_mib=50 WHERE id=1');
        $writer->action('chat-voice',$long);
        $writer->action('chat-voice',$note,429);
        query('UPDATE group_limits SET upload_mib=5 WHERE team=?',[$team]);
        configure('group_attachment_'.$team,'{"attachment_storage_mib":1}');
        $writer->action('chat-voice',$long,422);
        check((int)value('SELECT count(*) FROM chat_messages')===2 &&
            (int)value('SELECT count(*) FROM chat_audio')===2,'quota failure rolls back message and media');
        $summary=chatErasureSummary($ids['Writer']);
        check($summary['counts']['audio']===2,'privacy review counts recordings');
        query('UPDATE chat_messages SET created=? WHERE id=?',[time()-90000,$id]);
        $reader->request($path,null,404);
        check(atomic(fn()=>chatPrune())===1 && (int)value('SELECT count(*) FROM chat_audio')===1,'retention removes audio');
        atomic(fn()=>chatForget($ids['Writer']));
        check(!storageBudget()['used'] && !value('SELECT count(*) FROM chat_audio'),'erasure clears remaining audio');
    });
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    voiceFormatChecks();
    $dir=sys_get_temp_dir().'/cx-voice-'.bin2hex(random_bytes(12));
    ensure(mkdir($dir,0700),'Cannot prepare voice fixture.');
    try {
        foreach (getenv() as $key=>$unused) if (str_starts_with($key,'CX_')) putenv($key);
        putenv('CX_DATA='.$dir);
        putenv('CX_LOCAL_ONLY=1');
        putenv('CX_CAPTCHA_MODE=off');
        voiceHttpChecks($dir);
        echo "PASS $checks voice note checks.\n";
    } finally {
        $db=null;
        clearTestDir($dir);
    }
}
