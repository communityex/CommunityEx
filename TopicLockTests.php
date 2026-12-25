<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function topicLockTests(string $dir): void {
    global $db;
    $previous=$db??null;
    $site=$dir.'/topic-locks-'.bin2hex(random_bytes(6));
    ensure(mkdir($site.'/data',0700,true),'Cannot create topic lock fixture.');
    $env=[];
    foreach (['CX_DATA'=>$site.'/data','CX_DB_DRIVER'=>'sqlite','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,
        'CX_SECURITY_PROFILE'=>null,'CX_AUDIT_KEY'=>null,'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null] as $key=>$v) {
        $env[$key]=getenv($key);
        putenv($v===null?$key:$key.'='.$v);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Writer'=>'member','Helper'=>'moderator'] as $name=>$role)
            add('users',['name'=>$name,'role'=>$role,'email'=>strtolower($name).'@example.test','password'=>$hash,'joined'=>1]);
        add('boards',['name'=>'General','access'=>'public']);
        $old=time()-40*86400;
        foreach (['Dormant','Manually locked','Still active'] as $i=>$title) {
            $topic=add('topics',['board'=>1,'author'=>2,'title'=>$title,'created'=>$old,'updated'=>$old,'locked'=>(int)($i===1)]);
            add('posts',['topic'=>$topic,'author'=>2,'body'=>'Original post','created'=>$old]);
        }
        add('posts',['topic'=>3,'author'=>2,'body'=>'Recent reply','created'=>time()-60]);
        updateTopic(3);
        $questions=[['title'=>'Choose','multi'=>false,'choices'=>[['text'=>'Yes'],['text'=>'No']]]];
        add('topic_polls',['topic'=>1,'state'=>'open','questions'=>json_encode($questions,JSON_THROW_ON_ERROR)]);
        withServer($site,static function(string $origin) use($password): void {
            $login=static function(string $name,bool $unlock=true) use($origin,$password): TestClient {
                $client=new TestClient($origin,$unlock);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request();
                return $client;
            };
            $guest=new TestClient($origin);
            $owner=$login('owner');
            $writer=$login('writer');
            $helper=$login('helper');
            $locked=$login('owner',false);
            $path='?p=topic&id=1';
            $schedule='topic-lock-schedule';
            $after=['id'=>1,'lock_mode'=>'after','lock_amount'=>'2','lock_unit'=>'hour'];
            $general=['zone'=>'America/Los_Angeles','posts_per_page'=>'20','online_minutes'=>'15'];
            $deadline=static fn(): int=>(int)value('SELECT lock_at FROM topics WHERE id=1');
            $canReply=static fn(int $id): bool=>str_contains($writer->request('?p=topic&id='.$id),'name="action" value="reply"');
            check($canReply(1) && !$canReply(2),'inactivity limit defaults to off and preserves manual locks');
            check(str_contains($owner->request('?p=general'),'name="topic_lock_days"'),'administrator can set a default');
            $form=$owner->request($path);
            foreach (['lock_mode','lock_amount','lock_unit','lock_date'] as $field)
                check(str_contains($form,'name="'.$field.'"'),'topic expiry form includes '.$field);
            foreach ([$guest,$writer,$helper,$locked] as $visitor) {
                check(!str_contains($visitor->request($path),'value="'.$schedule.'"'),'no schedule form without administration');
                $visitor->action($schedule,$after,403);
            }
            check(str_contains($locked->request($path),'&amp;schedule=1#topic-lock'),'eligible admin can unlock directly from a topic');
            check(str_contains($locked->request($path.'&schedule=1'),'name="lock_topic" value="1"'),'unlock form preserves topic ID');
            $locked->action('admin-unlock',['password'=>$password,'lock_topic'=>1]);
            check($locked->location===$path.'&schedule=1#topic-lock' &&
                str_contains($locked->request($path.'&schedule=1'),'id="topic-lock" open'),'return to expanded topic scheduler');
            $owner->request('',['csrf'=>'expired','action'=>$schedule]+$after,403);
            check($deadline()===0,'unauthorized schedules never persist');
            $owner->action('general-settings',['topic_lock_days'=>'30']+$general);
            $owner->action('general-settings',$general);
            foreach (['-1','1.2','3651'] as $invalid)
                $owner->action('general-settings',['topic_lock_days'=>$invalid]+$general,422);
            check(setting('topic_lock_days')==='30','older and invalid forms preserve inactivity policy');
            check(!$canReply(1) && $canReply(3),'default considers the latest visible post, not the topic age');
            $writer->action('reply',['id'=>1,'body'=>'Attempt after inactivity'],403);
            $owner->action($schedule,['id'=>1,'lock_mode'=>'never']);
            check($deadline()===-1 && $canReply(1),'exemption reopens a dormant discussion');
            $owner->action($schedule,['id'=>1,'lock_mode'=>'default']);
            check($deadline()===0 && !$canReply(1),'return to the site policy');
            $start=time();
            $owner->action($schedule,$after);
            $fixed=$deadline();
            check($owner->location===$path && $fixed>=$start+7200 && $fixed<=time()+7200 && $canReply(1),
                'relative schedule overrides inactivity and returns to this topic');
            $writer->action('reply',['id'=>1,'body'=>'Before the fixed deadline']);
            check($deadline()===$fixed,'replies do not extend a fixed schedule');
            $zone=new DateTimeZone($general['zone']);
            $when=(new DateTimeImmutable('tomorrow',$zone))->setTime(14,15);
            $owner->action($schedule,['id'=>1,'lock_mode'=>'at','lock_date'=>$when->format('Y-m-d\TH:i')]);
            check($deadline()===$when->getTimestamp(),'exact expiry interprets the community time zone');
            foreach ([['lock_mode'=>'unknown'],['lock_amount'=>'0'],['lock_amount'=>'2.5'],['lock_unit'=>'century'],
                ['lock_unit'=>'day','lock_amount'=>'3651'],['lock_mode'=>'at','lock_date'=>'2001-01-01T00:00'],
                ['lock_mode'=>'at','lock_date'=>$when->format('Y').'-02-31T12:00']] as $bad)
                $owner->action($schedule,$bad+$after,422);
            check($deadline()===$when->getTimestamp(),'invalid schedules cannot replace the deadline');
            $owner->action($schedule,['id'=>1,'lock_mode'=>'default']);
            check($deadline()===0 && $canReply(1),'cancel expiry and inherit the refreshed activity time');

            // Let the deadline pass after a member opened the form. No sleep or cron is required.
            query('UPDATE topics SET lock_at=? WHERE id=1',[time()]);
            $writer->action('reply',['id'=>1,'body'=>'Stale open form'],403);
            $writer->action('edit',['id'=>1,'body'=>'Stale edit'],403);
            foreach ([$writer,$owner] as $client) $client->action('poll-vote',['id'=>1,'choices[]'=>'0'],403);
            check(!value('SELECT count(*) FROM poll_ballots') && value('SELECT body FROM posts WHERE id=1')==='Original post'
                && value('SELECT count(*) FROM posts WHERE topic=1')===2,'expired writes leave replies, edits and votes untouched');
            $html=$writer->request($path);
            check(!$canReply(1) && !str_contains($html,'data-quote=') && !str_contains($html,'value="poll-vote"')
                && !str_contains($guest->request($path),'next=reply'),'closed controls for members and guests');
            $helper->action('reply',['id'=>1,'body'=>'Moderator follow-up']);
            check(!str_contains($writer->request('?p=new&id=1'),'name="lock_mode"'),'members cannot schedule a new topic');
            $create=['title'=>'Deadline at creation','board'=>1,'body'=>'The discussion will close on a fixed schedule.'];
            $writer->action('create',$create+$after,403);
            $owner->action('create',$create+$after);
            check((int)value('SELECT lock_at FROM topics WHERE id=4')>=time()+7190,'creator can schedule a topic as an administrator');
            check(!$canReply(1),'staff reply does not reopen a fixed expiry');
            $helper->action('locked',['id'=>1]);
            check($canReply(1) && $deadline()<=0,'manual unlock cancels an expired timer');
            $owner->action($schedule,$after);
            $owner->action('locked',['id'=>1]);
            check(!$canReply(1) && $deadline()>time(),'a manual lock preserves a future admin deadline');
            $owner->action($schedule,$after,409);
            $helper->action('locked',['id'=>1]);
            check($canReply(1) && $deadline()>time(),'moderators cannot clear an upcoming deadline by toggling the lock');
            $owner->action('locked',['id'=>1]);
            $owner->action('general-settings',['topic_lock_days'=>'0']+$general);
            check(!$canReply(1) && !$canReply(2) && $canReply(3),'disabling inactivity preserves individual manual locks');
            configure('friendly_urls','1');
            $locked->action('admin-lock');
            $prompt=$locked->request('topic/3/?schedule=1');
            check(str_contains($prompt,'action="/"') && str_contains($prompt,'href="/theme.css"') &&
                str_contains($prompt,'name="lock_topic" value="3"'),'friendly topic uses site-root admin unlock instead of POST to a topic URL');
        },__DIR__.'/router.php');
        verifyDatabase();
        echo "Topic lock schedules and inactivity checks passed.\n";
    } finally {
        $db=$previous;
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-topic-locks-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create temporary topic lock fixture.');
    try {topicLockTests($dir);echo "PASS $checks assertions.\n";}
    finally {clearTestDir($dir);}
}
