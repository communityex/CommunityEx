<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function postApprovalsTests(string $dir): void {
    global $db;
    require_once __DIR__.'/NotificationMail.php';
    $prior=$db??null;
    $site=$dir.'/post-approval-'.bin2hex(random_bytes(8));
    ensure(mkdir($site.'/data',0700,true),'Cannot create post review fixture.');
    $env=[];
    foreach (['CX_DATA'=>$site.'/data','CX_DB_DRIVER'=>'sqlite','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,
        'CX_SECURITY_PROFILE'=>null,'CX_AUDIT_KEY'=>null,'CX_ERASURE_HOLD'=>null,'CX_POST_HISTORY'=>null,
        'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null] as $name=>$value) {
        $env[$name]=getenv($name);
        putenv($value===null?$name:$name.'='.$value);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $secret=bin2hex(random_bytes(20));
        $hash=passwordFor($secret);
        foreach (['Owner'=>'admin','Writer'=>'member','Helper'=>'moderator','Reader'=>'member'] as $name=>$role)
            add('users',['name'=>$name,'role'=>$role,'email'=>strtolower($name).'@example.test','password'=>$hash,'joined'=>1]);
        add('boards',['name'=>'Example forum','access'=>'public']);
        add('boards',['name'=>'Another forum','access'=>'public']);
        add('board_follows',['board'=>1,'user'=>4]);
        configure('title','Post approval tests');
        configure('seo_url','https://community.example.test/');
        file_put_contents($site.'/note.txt',"Attachment under review.\n");
        withServer($site,static function(string $origin) use($secret,$site): void {
            $login=static function(string $name,bool $unlock=true) use($origin,$secret): TestClient {
                $client=new TestClient($origin,$unlock);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$secret]);
                $client->request();
                return $client;
            };
            $review=static function(string $page,int $id): array {
                check((bool)preg_match('~name="action" value="approve-post"><input type="hidden" name="id" value="'.$id.
                    '"><input type="hidden" name="revision" value="([a-f0-9]{64})"~',$page,$m),'approval form for post '.$id);
                return ['id'=>$id,'revision'=>$m[1]];
            };
            $remove=static function(string $page,string $kind,int $id)use($secret):array {
                check((bool)preg_match('~name="action" value="delete-'.$kind.'"><input type="hidden" name="id" value="'.$id.
                    '"><input type="hidden" name="revision" value="([^"]+)"~',$page,$m),'declined '.$kind.' has deletion review');
                return ['id'=>$id,'revision'=>$m[1],'reason'=>'duplicate','current'=>$secret,'confirm'=>'DELETE '.strtoupper($kind).' '.$id];
            };
            $guest=new TestClient($origin);
            $owner=$login('owner');$writer=$login('writer');$helper=$login('helper');$locked=$login('owner',false);
            $queue='?p=approvals';
            foreach ([$guest,$writer,$helper] as $client) $client->request($queue,null,403);
            check(!str_contains($writer->request('?p=new'),'Submit topic for approval'),'optional review defaults to off');
            foreach (['topics','replies','edits'] as $kind) configure('review_'.$kind,'1');
            check(str_contains($writer->request('?p=new'),'Submit topic for approval')
                && !str_contains($owner->request('?p=new'),'Submit topic for approval'),'member notice and unlocked administrator exemption');
            $writer->action('create',['board'=>1,'title'=>'Quiet astronomy','tags'=>'evening','body'=>'Pending constellation <strong>test</strong>',
                'poll_question'=>'Which constellation?', 'poll_choices'=>"Orion\nLyra",
                'attachment'=>new CURLFile($site.'/note.txt','text/plain','note.txt')]);
            check($writer->location==='?p=board&id=1' && str_contains($writer->request($writer->location),'awaiting administrator approval'),
                'pending topic redirects to an accessible page with feedback');
            check(value('SELECT hidden FROM topics WHERE id=1')===2 && value('SELECT hidden FROM posts WHERE id=1')===2
                && !value('SELECT count(*) FROM alerts'),'topic and first post held without notifying followers');
            $path='?p=topic&id=1';
            foreach ([$writer,$guest] as $client) {
                $client->request($path,null,404);
                $client->request('?p=file&id=1',null,404);
                $client->request('?p=preview&id=1',null,404);
                $client->request('?p=jump&id=1',null,404);
                foreach (['?p=board&id=1','?p=activity','?p=search&q=constellation','?p=rss'] as $address)
                    check(!str_contains($client->request($address),'Quiet astronomy'),'pending topic private on '.$address);
            }
            $pending=$owner->request($queue);
            check(str_contains($pending,'Quiet astronomy') && str_contains($pending,'&lt;strong&gt;test&lt;/strong&gt;')
                && str_contains($pending,'Which constellation?') && str_contains($pending,'Lyra') && str_contains($pending,'note.txt'),
                'administrator sees escaped text, poll and attachment');
            $ticket=$review($pending,1);
            foreach ([$writer,$helper,$locked] as $client) {
                $client->action('approve-post',$ticket,403);
                $client->action('decline-post',$ticket,403);
            }
            $owner->request('',['csrf'=>'invalid','action'=>'approve-post']+$ticket,403);
            $second=$login('owner');
            $second->request($queue);
            $second->action('approve-post',$ticket,409);
            foreach ([$owner,$helper] as $staff) {
                $html=$staff->request($path);
                check(!str_contains($html,'value="moderate"') && !str_contains($html,'value="reply"')
                    && !str_contains($html,'value="hidden"') && !str_contains($html,'value="delete-topic"'),'pending topic controls unavailable');
                $staff->request('?p=edit&id=1',null,409);
                foreach (['hidden','locked','pinned','move','moderate','answer','reply','edit','poll-state','poll-vote'] as $action)
                    $staff->action($action,['id'=>1,'body'=>'Attempt '.$action,'board'=>2],409);
            }
            $owner->action('delete-topic',['id'=>1],409);
            query("UPDATE topics SET title='Evening astronomy' WHERE id=1");
            $owner->action('approve-post',$ticket,409);
            $ticket=$review($owner->request($queue),1);
            query("UPDATE posts SET body='Revised constellation' WHERE id=1");
            $owner->action('approve-post',$ticket,409);
            check(!value('SELECT count(*) FROM alerts'),'no effects after stale decisions');
            foreach ([1,2,3,4] as $uid) add('notification_mail',[
                'user'=>$uid,'topics'=>(int)($uid!==4),'boards'=>(int)($uid===4),'downloads'=>0,'staff'=>0,
                'state'=>$uid===1?'sent':'active','due'=>123,'post_cursor'=>1
            ]);
            $digest=static fn(int $uid):array=>one('SELECT n.*,u.id,u.role FROM notification_mail n JOIN users u ON u.id=n.user WHERE n.user=?',[$uid]);
            $ticket=$review($owner->request($queue),1);
            $owner->action('approve-post',$ticket);
            $owner->action('approve-post',$ticket,409);
            $owner->action('decline-post',$ticket,409);
            check($guest->request('?p=file&id=1')==="Attachment under review.\n" &&
                str_contains($guest->request($path),'Revised constellation') && str_contains($guest->request($path),'Orion'),
                'approval releases the post, attachment and poll');
            check(value('SELECT count(*) FROM alerts WHERE user=4 AND post=1')===1,'one board alert on approval');
            check($digest(4)['post_cursor']===0 && notificationForumActivity($digest(4),1)
                && $digest(2)['post_cursor']===1,'board digest includes delayed topic without rewinding the author');

            query('UPDATE topics SET updated=1 WHERE id=1');
            check(str_contains($helper->request($path),'Submit reply for approval'),'moderator posts subject to review');
            $helper->action('reply',['id'=>1,'body'=>'Pending helper response']);
            $reply=(int)value('SELECT max(id) FROM posts');
            check(value('SELECT hidden FROM posts WHERE id=?',[$reply])===2 && value('SELECT updated FROM topics WHERE id=1')===1 &&
                !value('SELECT count(*) FROM alerts WHERE post=?',[$reply]),'held reply does not bump the topic or notify');
            check(!str_contains($guest->request($path),'Pending helper response'),'pending reply private');
            $owner->action('move',['id'=>1,'board'=>2],409);
            $owner->action('delete-reply',['id'=>$reply],409);
            $helper->action('moderate',['id'=>$reply],409);
            $helper->action('answer',['id'=>$reply],409);
            $helper->action('edit',['id'=>$reply,'body'=>'Unapproved replacement'],409);
            $owner->action('create',['board'=>2,'title'=>'Unrelated topic','body'=>'A newer public topic']);
            [$last]=notificationCursors();
            query('UPDATE notification_mail SET post_cursor=?',[$last]);
            $owner->action('approve-post',$review($owner->request($queue),$reply));
            check($last>$reply && $digest(2)['post_cursor']===$reply-1 && notificationForumActivity($digest(2),$last)
                && $digest(2)['due']===123 && $digest(4)['post_cursor']===$last,'delayed reply reopens only a subscribed digest, without sending');
            query('UPDATE notification_mail SET post_cursor=?',[$last]);
            check(value('SELECT count(*) FROM alerts WHERE post=? AND user=2',[$reply])===1 &&
                value('SELECT updated FROM topics WHERE id=1')===value('SELECT created FROM posts WHERE id=?',[$reply]),
                'reply approval updates activity and sends one follow alert');
            check(str_contains($helper->request('?p=edit&id='.$reply),'Submit edit for approval'),'edit form tells author about review');
            $helper->action('edit',['id'=>$reply,'body'=>'Changed telescope observations']);
            $html=$guest->request($path);
            check(!str_contains($html,'Changed telescope observations') && !str_contains($html,'Pending helper response'),
                'edited post is hidden while awaiting review');
            $owner->action('approve-post',$review($owner->request($queue),$reply));
            check(str_contains($guest->request($path),'Changed telescope observations') && value('SELECT count(*) FROM alerts WHERE post=?',[$reply])===1,
                'edited post published without duplicating alerts');
            check($digest(2)['post_cursor']===$last,'approved edit does not replay a digest');
            $writer->action('edit',['id'=>1,'body'=>'Held opening post revision']);
            foreach ([$path,'?p=rss','?p=search&q=revision'] as $route)
                check(!str_contains($guest->request($route),'Held opening post revision'),'pending opening edit private on '.$route);
            $guest->request('?p=file&id=1',null,404);
            $owner->action('approve-post',$review($owner->request($queue),1));
            check(str_contains($guest->request($path),'Held opening post revision') && value('SELECT count(*) FROM alerts WHERE post=1')===1,
                'opening edit approval preserves board follow alert');

            $writer->action('reply',['id'=>1,'body'=>'A declined reply']);
            $declined=(int)value('SELECT max(id) FROM posts');
            $ticket=$review($owner->request($queue),$declined);
            $owner->action('decline-post',$ticket);
            $owner->action('approve-post',$ticket,409);
            $owner->action('moderate',['id'=>$declined],409);
            check(value('SELECT hidden FROM posts WHERE id=?',[$declined])===3 && !str_contains($guest->request($path),'A declined reply')
                && !value('SELECT count(*) FROM alerts WHERE post=?',[$declined]),'decline keeps reply hidden without alerts');
            $owner->action('delete-reply',$remove($owner->request($path),'reply',$declined));
            check(!value('SELECT count(*) FROM posts WHERE id=?',[$declined]),'declined reply uses confirmation');
            $writer->action('create',['board'=>1,'title'=>'Duplicate question','body'=>'Duplicate topic for removal']);
            $tid=(int)value('SELECT max(id) FROM topics');
            $pid=(int)value('SELECT max(id) FROM posts');
            $owner->action('decline-post',$review($owner->request($queue),$pid));
            check(value('SELECT hidden FROM topics WHERE id=?',[$tid])===3 && value('SELECT hidden FROM posts WHERE id=?',[$pid])===3,
                'decline updates both sides of an opening submission');
            $owner->action('hidden',['id'=>$tid],409);
            $owner->action('delete-topic',$remove($owner->request('?p=topic&id='.$tid),'topic',$tid));
            check(!value('SELECT count(*) FROM topics WHERE id=?',[$tid]),'declined topic uses confirmation');
            $owner->action('reply',['id'=>1,'body'=>'Direct owner reply']);
            $locked->action('reply',['id'=>1,'body'=>'Locked owner reply']);
            check(str_contains($guest->request($path),'Direct owner reply') && !str_contains($guest->request($path),'Locked owner reply'),
                'only an unlocked administrator is exempt');
            configure('review_replies_member_2','0');
            $writer->action('reply',['id'=>1,'body'=>'Explicit member exception']);
            check(str_contains($guest->request($path),'Explicit member exception'),'individual direct publishing override');
            configure('review_replies','0');
            configure('review_replies_member_2','1');
            $writer->action('reply',['id'=>1,'body'=>'Explicit member review']);
            check(!str_contains($guest->request($path),'Explicit member review') && str_contains($owner->request($queue),'Explicit member review'),
                'individual review override when default is immediate');
            foreach ([1,3,4] as $uid) if (!value('SELECT 1 FROM follows WHERE topic=1 AND user=?',[$uid]))
                add('follows',['topic'=>1,'user'=>$uid]);
            [$last]=notificationCursors();
            query('UPDATE notification_mail SET post_cursor=?',[$last]);
            query("UPDATE boards SET access='admin' WHERE id=1");
            $owner->action('approve-post',$review($owner->request($queue),$last));
            check(value('SELECT count(*) FROM alerts WHERE post=?',[$last])===3 &&
                value('SELECT count(*) FROM notification_mail WHERE post_cursor<>?',[$last])===0,
                'pending mail confirmation and loss of forum access prevent digest rewinds');
            query("UPDATE boards SET access='public' WHERE id=1");
        },__DIR__.'/router.php');
        verifyDatabase();
        echo "Forum posting review and publication checks passed.\n";
    } finally {
        $db=$prior;
        foreach ($env as $name=>$value) putenv($value===false?$name:$name.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-post-approval-'.bin2hex(random_bytes(10));
    ensure(mkdir($root,0700),'Cannot create test directory.');
    try {
        postApprovalsTests($root);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($root);}
}
