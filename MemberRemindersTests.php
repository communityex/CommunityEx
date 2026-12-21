<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) require_once __DIR__.'/tests.php';
require_once __DIR__.'/Addons.php';

// Real loopback forms, disposable accounts and an in-memory transport only.
function memberRemindersTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/reminder-test-'.bin2hex(random_bytes(8));
    ensure(mkdir($site,0700),'Cannot create reminder fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site,'CX_LOCAL_ONLY'=>'1','CX_DB_DRIVER'=>'sqlite','CX_CAPTCHA_MODE'=>'off',
        'CX_SECURITY_PROFILE'=>'standard','CX_HTTPS'=>null,'CX_ADDONS_OFF'=>null,'CX_CHALLENGE_LOGIN'=>null,
        'CX_AUDIT_KEY'=>null,'CX_NOTIFICATION_MAIL'=>'1','CX_MAIL_FROM'=>'fixture@example.test'] as $name=>$arg) {
        $restore[$name]=getenv($name);
        putenv($arg===null?$name:$name.'='.$arg);
    }
    try {
        $db=connect(true);
        $secret=bin2hex(random_bytes(24));
        $hash=passwordFor($secret);
        $past=time()-200*86400;
        configure('seo_url','https://forum.example.test/community/');
        foreach (['owner'=>'admin','writer'=>'member','reader'=>'member','newbie'=>'member',
            'imported'=>'member','moderator'=>'moderator','silent'=>'member'] as $name=>$role) {
            $uid=add('users',['name'=>$name,'email'=>$name.'@example.test','role'=>$role,'password'=>$hash,'joined'=>$past]);
            add('notification_mail',['user'=>$uid,'state'=>'active','topics'=>1,'boards'=>0,'downloads'=>0,'staff'=>0,'due'=>time()]);
        }
        add('legacy',['kind'=>'members','source_id'=>'1','local_id'=>5,'original'=>'{}']);
        add('boards',['name'=>'Chatter','access'=>'public']);
        add('topics',['board'=>1,'title'=>'A past conversation','author'=>2,'created'=>$past,'updated'=>$past]);
        add('posts',['topic'=>1,'body'=>'Hello','author'=>2,'created'=>$past]);
        withServer($site,static function(string $origin) use ($secret,$past): void {
            $login=static function(string $name) use ($secret,$origin): TestClient {
                $client=new TestClient($origin,false);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$secret]);
                $client->request();
                return $client;
            };
            $slug='member-reminders';
            $page='?p=addon&slug='.$slug;
            $owner=$login('owner');
            $locked=$login('owner');
            $guest=new TestClient($origin,false);
            $guest->request($page,null,404);
            $owner->unlockAdmin($secret);
            $manage=static function(string $op) use ($owner,$slug): void {
                preg_match_all('~<form\b[^>]*>.*?</form>~s',$owner->request('?p=addons'),$forms);
                foreach ($forms[0] as $form) {
                    if (!str_contains($form,'name="action" value="addon-'.$op.'"') ||
                        !str_contains($form,'name="addon" value="'.$slug.'"')) continue;
                    check(preg_match('/name="revision" value="([a-f0-9]+)"/',$form,$matches)===1,'management revision');
                    $owner->action('addon-'.$op,['addon'=>$slug,'revision'=>$matches[1],'confirm'=>$slug]);
                    return;
                }
                throw new RuntimeException('Missing management form '.$op);
            };
            $manage('install');
            $manage('enable');
            $pack=static fn()=>AddonCatalog::active(true,true)[$slug];
            $base=['addon'=>$slug,'revision'=>$pack()['state']['revision']];
            $subscribe=$base+['operation'=>'subscribe'];
            foreach ([$guest,$locked,$login('moderator'),$login('imported')] as $other) {
                check(!str_contains($other->request($page),'Email preview'),'private cohort counts');
                $other->action('addon-run',$subscribe,403);
            }
            $writer=$login('writer');
            $reader=$login('reader');
            $newbie=$login('newbie');
            $key='am:member-reminders:';
            $reader->action('addon-run',$subscribe+['id'=>2],403);
            query("UPDATE notification_mail SET state='pending' WHERE user=3");
            $reader->action('addon-run',$subscribe,403);
            query("UPDATE notification_mail SET state='active' WHERE user=3");
            foreach ([2=>$writer,3=>$reader,4=>$newbie] as $uid=>$client) {
                check(str_contains($client->request('?p=settings'),'Email me a reminder'),'separate email consent');
                $client->action('addon-run',$subscribe);
                check(str_contains($client->request($page),'Stop reminders'),'member has a stop control');
                $pref=json_decode(setting($key.$uid),true,8,JSON_THROW_ON_ERROR);
                check(!str_contains(setting($key.$uid),'@'),'no address stored in opt-in');
                $pref['since']=$past;
                configure($key.$uid,json_encode($pref,JSON_THROW_ON_ERROR));
            }
            $writer->action('addon-run',$subscribe,409);
            query('UPDATE users SET seen=?,last_login=? WHERE id IN (2,3,7)',[$past+172800,$past+172800]);
            query('UPDATE users SET seen=?,last_login=? WHERE id=4',[$past,$past]);
            $batch=static function(int $group) use ($owner,$page,$base): array {
                $html=$owner->request($page);
                check(str_contains($html,'Email preview') && !str_contains($html,'reader@example.test'),'anonymous preview');
                preg_match_all('~<form\b[^>]*>.*?</form>~s',$html,$forms);
                foreach ($forms[0] as $form)
                    if (str_contains($form,'name="id" value="'.$group.'"') && preg_match('/name="batch" value="([a-f0-9]+)"/',$form,$m))
                        return $base+['operation'=>'queue','id'=>$group,'batch'=>$m[1]];
                throw new RuntimeException('Missing cohort '.$group);
            };
            check(substr_count($owner->request($page),'1 eligible')===3,'exclusive cohorts and no implicit opt-in');
            $first=$batch(1);
            $locked->action('addon-run',$first,403);
            $owner->action('addon-run',['batch'=>str_repeat('0',64)]+$first,409);
            $owner->action('addon-run',$first);
            $owner->action('addon-run',$first,409);
            $owner->action('addon-run',$batch(2));
            $owner->action('addon-run',$batch(3));
            $mail=[];
            $deliver=static function(string $to,string $subject,string $body) use (&$mail): bool {
                $mail[]=[$to,$subject,$body];
                return true;
            };
            $work=static fn(bool $send)=>AddonCatalog::run($pack(),'dispatch',['send'=>$send,'deliver'=>$deliver]);
            child(['member-reminders']);
            check(json_decode($work(false),true)['ready']===3 && !$mail,'preview has no delivery side effects');
            configure('notification_mail_paused','1');
            check($work(true)==='Reminders paused.' && !$mail,'global pause');
            configure('notification_mail_paused','0');
            query('UPDATE users SET seen=? WHERE id=3',[time()]);
            $newbie->action('notification-stop');
            check(setting($key.'4')==='','email opt-out removes pending invitations');
            $sent=json_decode($work(true),true);
            check($sent['sent']===1 && $sent['skipped']===1 && count($mail)===1 &&
                $mail[0][0]==='writer@example.test' && str_contains($mail[0][2],'https://forum.example.test/community/?p=settings#member-reminders'),
                'only consenting inactive recipient with safe settings link');
            check(json_decode($work(true),true)['ready']===0 && count($mail)===1 &&
                substr_count($owner->request($page),'0 eligible')===3,'repeat worker and cooldown');
            query('UPDATE users SET seen=? WHERE id=3',[$past+172800]);
            $owner->action('addon-run',$batch(2));
            $expired=json_decode(setting($key.'3'),true,8,JSON_THROW_ON_ERROR);
            $expired['pending']['at']=time()-86401;
            configure($key.'3',json_encode($expired,JSON_THROW_ON_ERROR));
            check(json_decode($work(true),true)['skipped']===1 && count($mail)===1,'expired batch cannot send');
            $owner->action('addon-run',$batch(2));
            $objection=add('privacy_cases',['user'=>3,'kind'=>'objection','created'=>time(),'updated'=>time()]);
            check(json_decode($work(true),true)['skipped']===1 && count($mail)===1,'privacy request after queue');
            query("UPDATE privacy_cases SET status='declined',closed=? WHERE id=?",[time(),$objection]);
            $owner->action('addon-run',$batch(2));
            query('UPDATE users SET blocked=1 WHERE id=3');
            check(json_decode($work(true),true)['skipped']===1 && count($mail)===1,'blocked after queue');
            $eligible=json_decode(setting($key.'2'),true,8,JSON_THROW_ON_ERROR);
            $eligible['last']=$past;
            configure($key.'2',json_encode($eligible,JSON_THROW_ON_ERROR));
            $owner->action('addon-run',$batch(1));
            $failure=AddonCatalog::run($pack(),'dispatch',['send'=>true,'deliver'=>static fn()=>false]);
            check(json_decode($failure,true)['failed']===1 && json_decode($work(true),true)['ready']===0 && count($mail)===1,
                'ambiguous delivery failure never resends');
            $writer->action('addon-run',$base+['operation'=>'stop']);
            check(setting($key.'2')==='' && value('SELECT 1 FROM notification_mail WHERE user=2')==1,'stop only reminders');
            $manage('disable');
            $manage('uninstall');
            check(!(int)value("SELECT COUNT(*) FROM settings WHERE name LIKE 'am:member-reminders:%'"),'uninstall cleanup');
        });
        echo "Member reminder consent, review and offline delivery passed.\n";
    } finally {
        AddonCatalog::reset();
        $db=$old;
        foreach ($restore as $key=>$arg) putenv($arg===false?$key:$key.'='.$arg);
        clearTestDir($site);
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    memberRemindersTests(sys_get_temp_dir());
    echo "PASS $checks member reminder checks.\n";
}
