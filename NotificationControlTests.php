<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) require_once __DIR__.'/tests.php';

function notificationControlTests(string $dir): void {
    global $db,$me,$admin,$staff;
    require_once __DIR__.'/Addons.php';
    require_once __DIR__.'/NotificationMail.php';
    require_once __DIR__.'/DownloadFollows.php';
    require_once __DIR__.'/Actions.php';
    require_once __DIR__.'/Views.php';
    $prior=[$db??null,$me??null,$admin??null,$staff??null];
    $site=$dir.'/notify-control-'.bin2hex(random_bytes(9));
    ensure(mkdir($site,0700),'Cannot create notification test site.');
    $env=[];
    foreach (['CX_DATA'=>$site,'CX_LOCAL_ONLY'=>'1','CX_DB_DRIVER'=>'sqlite','CX_CAPTCHA_MODE'=>'off',
        'CX_SECURITY_PROFILE'=>'standard','CX_HTTPS'=>null,'CX_ADDONS_OFF'=>null,'CX_CHALLENGE_LOGIN'=>null,
        'CX_AUDIT_KEY'=>null,'CX_NOTIFICATION_MAIL'=>'1','CX_MAIL_TRANSPORT'=>'php','CX_MAIL_FROM'=>'sender@example.test'] as $k=>$v) {
        $env[$k]=getenv($k);
        putenv($v===null?$k:$k.'='.$v);
    }
    try {
        ensure(is_file(__DIR__.'/public/index.php'),'Run php console.php build first.');
        $me=null;$admin=$staff=false;
        $db=connect(true);
        configure('seo_url','https://forum.example.test/');
        $secret=bin2hex(random_bytes(24));
        $hash=passwordFor($secret);
        foreach (['owner'=>'admin','reader'=>'member','peer'=>'member'] as $name=>$role)
            add('users',['name'=>$name,'role'=>$role,'joined'=>1,'email'=>$name.'@example.test','password'=>$hash]);
        add('teams',['name'=>'Writers']);
        add('membership',['user'=>2,'team'=>1]);
        add('boards',['name'=>'Stories','access'=>'public']);
        add('boards',['name'=>'New titles','access'=>'public']);
        add('boards',['name'=>'Staff','access'=>'admin','kind'=>'category']);
        add('boards',['name'=>'Staff notes','access'=>'public','parent'=>3]);
        // Only the first two notifications are visible to these members.
        $topics=[[1,'Revised ending',0,0],[2,'Spring launch',0,0],[4,'Private schedule',0,0],
            [2,'Withdrawn draft',1,0],[2,'Unpublished article',0,1]];
        foreach ($topics as [$board,$title,$hidden,$hiddenPost]) {
            $topic=add('topics',['board'=>$board,'title'=>$title,'author'=>1,'created'=>1,'updated'=>2,'hidden'=>$hidden]);
            if ($board===1) add('posts',['topic'=>$topic,'author'=>1,'body'=>'Introduction','created'=>1]);
            $post=add('posts',['topic'=>$topic,'author'=>1,'body'=>'Update','created'=>2,'hidden'=>$hiddenPost]);
            foreach ([2,3] as $reader) add('alerts',['user'=>$reader,'post'=>$post]);
        }
        foreach ([2,3] as $reader) {
            add('follows',['user'=>$reader,'topic'=>1]);
            add('board_follows',['user'=>$reader,'board'=>2]);
        }
        add('threads',['title'=>'Private correspondence','updated'=>3]);
        add('participants',['thread'=>1,'user'=>1,'seen'=>1]);
        add('participants',['thread'=>1,'user'=>2,'seen'=>0]);
        add('messages',['thread'=>1,'author'=>1,'body'=>'Only for the reader','created'=>3]);
        withServer($site,static function(string $origin) use($secret): void {
            $login=static function(string $name) use($origin,$secret): TestClient {
                $client=new TestClient($origin,false);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$secret]);
                $client->request();
                return $client;
            };
            $owner=$login('owner');
            $reader=$login('reader');
            $peer=$login('peer');
            $guest=new TestClient($origin,false);
            $guest->request();
            $owner->unlockAdmin($secret);
            $slug='notification-control';
            $ticket=static function(string $html,string $operation) use($slug): array {
                preg_match_all('~<form\b[^>]*>.*?</form>~s',$html,$forms);
                foreach ($forms[0] as $form) {
                    if (!str_contains($form,'name="action" value="addon-'.$operation.'"') ||
                        !str_contains($form,'name="addon" value="'.$slug.'"')) continue;
                    check(preg_match('/name="revision" value="([a-f0-9]+)"/',$form,$m)===1,'notification form revision');
                    return ['addon'=>$slug,'revision'=>$m[1]];
                }
                throw new RuntimeException('Missing notification form for '.$operation);
            };
            $manage=static function(string $op,array $fields=[],int $status=303) use($ticket,$owner): void {
                $owner->action('addon-'.$op,$ticket($owner->request('?p=addons'),$op)+$fields,$status);
            };
            $policy=static function(array $settings,string $audience='members',int $status=303) use($manage): void {
                $fields=['audience'=>$audience,'priority'=>'10'];
                foreach (['topics','boards','messages','mail-topics','mail-boards','mail-downloads','mail-staff'] as $key)
                    $fields['opt-'.$key]=$settings[$key]??'choice';
                $manage('save',$fields,$status);
            };
            $form=static fn(TestClient $who)=>$ticket($who->request('?p=settings'),'run')+['operation'=>'save','id'=>0];
            $saved=static fn()=>json_decode(setting('am:notification-control:2'),true);
            $alerts=static function(TestClient $who,bool $reply,bool $board,bool $dm,int $unread): void {
                $html=$who->request('?p=alerts');
                check(str_contains($html,'Revised ending')===$reply && str_contains($html,'Spring launch')===$board,
                    'alert types filtered independently');
                check(str_contains($html,'>New topic</div>')===$board && str_contains($html,'>New reply</div>')===$reply,
                    'opening posts and replies have separate labels');
                check(!str_contains($html,'Private schedule') && !str_contains($html,'Withdrawn draft') &&
                    !str_contains($html,'Unpublished article') && !str_contains($html,'Only for the reader'),
                    'alert filtering never discloses private content');
                check(str_contains($html,'Notifications ('.$unread.' unread)'),'header follows unread visible rows');
                check(str_contains($html,'Inbox (1 unread)')===$dm && str_contains($html,'href="?p=inbox"'),
                    'inbox link remains accessible when its indicator is muted');
            };
            $alerts($reader,true,true,true,2);
            $manage('install');
            $manage('enable');
            check(str_contains($reader->request('?p=alerts'),'href="?p=settings#addon-notification-control"'),
                'shortcut to alert settings');
            $settings=$reader->request('?p=settings');
            foreach (['topics','boards','messages'] as $key)
                check(str_contains($settings,'name="notify_'.$key.'" value="1" checked'),'default enabled '.$key);
            $save=$form($reader);
            $guest->action('addon-run',$save,403);
            $reader->request('',['action'=>'addon-run','csrf'=>'missing']+$save,403);
            $reader->action('addon-run',['id'=>3]+$save,403);
            $reader->action('addon-run',$save+['notify_topics'=>'yes'],422);
            check(!value("SELECT 1 FROM settings WHERE name LIKE 'am:notification-control:%'"),'invalid requests write no preferences');
            $reader->action('addon-run',$save+['notify_boards'=>'1']);
            check($saved()===['topics'=>false,'boards'=>true,'messages'=>false] && !setting('am:notification-control:3'),
                'preferences are booleans for the current member only');
            $alerts($reader,false,true,false,1);
            $alerts($peer,true,true,false,2);
            check(str_contains($reader->request('?p=inbox'),'Private correspondence') &&
                !str_contains($peer->request('?p=inbox'),'Private correspondence'),'muting the badge does not hide or share the inbox');
            $reader->action('read');
            $alerts($reader,false,true,false,0);
            check(value('SELECT COUNT(*) FROM alerts WHERE user=2 AND post IN (4,5,6) AND seen=0')===3,
                'mark all read excludes restricted boards, hidden topics and hidden posts');
            check(value('SELECT seen FROM alerts WHERE user=2 AND post=2')===0 &&
                value('SELECT seen FROM participants WHERE user=2')===0 && value('SELECT COUNT(*) FROM messages')===1 &&
                value('SELECT COUNT(*) FROM follows')===2 && value('SELECT COUNT(*) FROM board_follows')===2,
                'mark all read preserves muted replies, messages and subscriptions');

            $policy(['topics'=>'on','boards'=>'off'],'group-1');
            $reader->action('addon-run',$save,409);
            $locked=$form($reader);
            $peer->action('addon-run',$locked,403);
            check(!str_contains($peer->request('?p=settings'),'id="addon-notification-control"'),'group audience isolates settings');
            foreach (['topics','boards'] as $key) $reader->action('addon-run',$locked+['notify_'.$key=>'1'],403);
            $reader->action('addon-run',$locked+['notify_messages'=>'1']);
            check($saved()===['topics'=>false,'boards'=>true,'messages'=>true],'locked preferences preserved during a partial save');
            $alerts($reader,true,false,true,1);
            $alerts($peer,true,true,false,2);
            $policy(['topics'=>'off','boards'=>'off','messages'=>'off']);
            $fixed=$reader->request('?p=settings');
            check(!str_contains($fixed,'name="notify_') && !str_contains($fixed,'class="ax-notify-form"'),'no editable form for locked choices');
            $alerts($reader,false,false,false,0);
            $policy([]);
            $alerts($reader,false,true,true,0);
            $policy(['mail-topics'=>'on'],'members',422);
            check(!value('SELECT 1 FROM notification_mail'),'forum choices and policy changes cannot enroll anyone in mail');

            // Simulate opt-ins made before the policy was set. All worker deliveries stay in memory.
            $pending=add('users',['name'=>'pending','role'=>'member','joined'=>1,'email'=>'pending@example.test']);
            add('notification_mail',['user'=>$pending,'state'=>'pending','expires'=>time()+3600,'topics'=>1,'boards'=>0,
                'downloads'=>0,'staff'=>0,'due'=>0]);
            foreach ([1,2,3] as $uid) {
                $member=(int)($uid!==1);
                add('notification_mail',['user'=>$uid,'state'=>'active','topics'=>$member,'boards'=>$member,
                    'downloads'=>$member,'staff'=>1-$member,'due'=>0]);
            }
            add('collections',['name'=>'Manuals','access'=>'public']);
            add('downloads',['title'=>'Guide','description'=>'Notes','collection'=>1,'created'=>1,'updated'=>1]);
            add('download_follows',['user'=>2,'download'=>1,'seen'=>0,'followed'=>1]);
            recordDownloadEdit(1,true,false,false);
            add('privacy_cases',['user'=>2,'kind'=>'deletion','created'=>time(),'updated'=>time()]);
            $dispatch=static function(): array {
                AddonCatalog::reset();
                $mail=[];
                $result=processNotificationMail(static function($to,$subject,$body) use(&$mail): bool {
                    $mail[$to]=$body;
                    return true;
                });
                check($result['failed']===0 && $result['sent']===count($mail),'worker successfully evaluates each recipient');
                return $mail;
            };
            $off=['mail-topics'=>'off','mail-boards'=>'off','mail-downloads'=>'off','mail-staff'=>'off'];
            $policy($off);
            $disabled=$reader->request('?p=settings');
            check(!str_contains($disabled,'value="notification-save"') && str_contains($disabled,'value="notification-stop"'),
                'administrator restrictions keep the unsubscribe action');
            foreach (['topics','boards','downloads'] as $key) $reader->action('notification-save',[$key=>'1'],403);
            $owner->action('notification-save',['staff'=>'1'],403);
            check($dispatch()===[] && value("SELECT COUNT(*) FROM notification_mail WHERE state='active'")===3,
                'previously verified mail choices suppressed without deleting consent');
            check(!value('SELECT 1 FROM notification_mail WHERE user=?',[$pending]),
                'cancel verification when all requested mail categories have been disabled');
            $policy($off,'group-1');
            query('UPDATE notification_mail SET due=0,post_cursor=0,download_cursor=0 WHERE user IN (2,3)');
            $mail=$dispatch();
            check(array_keys($mail)===['peer@example.test'] && str_contains($mail['peer@example.test'],'?p=alerts') &&
                !str_contains($mail['peer@example.test'],'Revised ending'),'worker applies group policy per recipient and sends no post content');
            $policy(['mail-topics'=>'off','mail-boards'=>'off']);
            query('UPDATE notification_mail SET due=0,post_cursor=0,download_cursor=0 WHERE user=2');
            $mail=$dispatch();
            check(isset($mail['reader@example.test']) && str_contains($mail['reader@example.test'],'?p=following-downloads') &&
                !str_contains($mail['reader@example.test'],'?p=alerts'),'download updates can be allowed independently');
            $policy(['mail-boards'=>'off','mail-downloads'=>'off']);
            query('UPDATE notification_mail SET due=0,post_cursor=0,download_cursor=0 WHERE user=2');
            $mail=$dispatch();
            check(str_contains($mail['reader@example.test']??'','?p=following') &&
                !str_contains($mail['reader@example.test'],'?p=alerts') &&
                !str_contains($mail['reader@example.test'],'?p=following-downloads'),
                'a muted reply can still send a chosen email linking to followed content');
            $following=$reader->request('?p=following');
            check(str_contains($following,'Revised ending') && !str_contains($following,'Private schedule'),
                'the digest destination shows followed topics with permissions applied');
            $policy(['mail-topics'=>'off','mail-downloads'=>'off']);
            query('UPDATE notification_mail SET due=0,post_cursor=0,download_cursor=0 WHERE user=2');
            check($dispatch()===[],'read board alerts and suppressed replies do not generate a digest');
            $manage('disable');
            $alerts($reader,true,true,true,1);
            $reader->action('addon-run',$save,403);
            check(!str_contains($reader->request('?p=settings'),'id="addon-notification-control"') && $saved()!==null,
                'disabling hides controls but retains settings');
            query("UPDATE notification_mail SET due=0,post_cursor=0,download_cursor=0,counts='{}' WHERE user IN (1,2)");
            $mail=$dispatch();
            check(str_contains($mail['owner@example.test']??'','?p=admin#admin-notices') &&
                str_contains($mail['reader@example.test']??'','?p=alerts'),'normal staff and forum updates after disabling');
            configure('am:other:2','keep');
            $manage('uninstall',['confirm'=>$slug]);
            check(!$saved() && setting('am:other:2')==='keep' && value('SELECT COUNT(*) FROM notification_mail')===3 &&
                value('SELECT COUNT(*) FROM alerts')===10,'uninstall scoped to add-on preferences');
        });
        echo "Notification choices, policy locks, access, email consent and cleanup passed.\n";
    } finally {
        AddonCatalog::reset();
        [$db,$me,$admin,$staff]=$prior;
        foreach ($env as $key=>$value) putenv($value===false?$key:$key.'='.$value);
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    notificationControlTests(sys_get_temp_dir());
    echo "PASS $checks notification control checks.\n";
}
