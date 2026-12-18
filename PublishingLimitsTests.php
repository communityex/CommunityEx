<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function publishingLimitsTests(string $dir): void {
    global $db;
    require_once __DIR__.'/PublishingLimits.php';
    $previous=$db??null;
    $root=$dir.'/daily-publishing';
    ensure(mkdir($root,0700),'Cannot create isolated publishing fixture.');
    $env=[];
    foreach (['CX_DATA'=>$root,'CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null] as $key=>$val) {
        $env[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Writer'=>'member','Regular'=>'member','Helper'=>'moderator','Other'=>'member'] as $name=>$role) {
            add('users',['name'=>$name,'role'=>$role,'joined'=>$name==='Regular'?time()-30*86400:time(),
                'email'=>strtolower($name).'@example.test','password'=>$hash]);
        }
        add('boards',['name'=>'Discussion','access'=>'public']);
        withServer($dir,function(string $base) use($password) {
            $login=static function(string $name) use($base,$password): TestClient {
                $client=new TestClient($base);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request();
                return $client;
            };
            $counter=static fn(int $uid,string $kind)=>hash('sha256','daily-publish:'.$uid.':'.$kind);
            $hits=static fn(int $uid,string $kind)=>(int)value('SELECT hits FROM limits WHERE bucket=?',[$counter($uid,$kind)]);
            $owner=$login('owner');
            $new=$login('writer');
            $second=$login('writer');
            $regular=$login('regular');
            $helper=$login('helper');
            $other=$login('other');
            $form=$owner->request('?p=guard');
            $legacy=['activation'=>'direct','first_links'=>'2','blocked_links'=>'','blocked_domains'=>''];
            $config=$legacy+['publishing_limits'=>'1'];
            foreach (PUBLISHING_LIMITS as $kind=>[$label,$young,$established]) {
                check($young>0 && $young<$established && str_contains($form,'name="daily_new_'.$kind.'" value="'.$young.'"')
                    && str_contains($form,'name="daily_'.$kind.'" value="'.$established.'"'),'daily defaults for '.$kind);
                $config['daily_new_'.$kind]=$kind==='reports'?'1':'2';
                $config['daily_'.$kind]='3';
            }
            $new->action('guard',$config,403);
            $helper->action('guard',$config,403);
            $owner->action('guard',$config);
            check(setting('daily_new_posts')==='2' && setting('daily_posts')==='3' && setting('spam')==='off',
                'daily caps independent of content filter');
            $owner->action('guard',$legacy);
            check(setting('daily_new_posts')==='2','older settings submissions preserve quotas');
            foreach (['-1','0.1','+5','99999','1e2',''] as $bad) {
                $owner->action('guard',['daily_topics'=>'32','daily_reports'=>$bad,'first_links'=>'4']+$config,422);
            }
            $partial=$config;
            unset($partial['daily_reports']);
            $owner->action('guard',$partial,422);
            check(setting('daily_topics')==='3' && setting('first_links')==='2','invalid fields roll back the whole settings action');
            $topic=['board'=>1,'title'=>'An opening question','body'=>'First post'];
            $new->action('create',['body'=>'']+$topic,422);
            check(!$hits(2,'topics') && !$hits(2,'posts') && !value('SELECT COUNT(*) FROM topics'),'failed writes cost no quota');
            $new->action('create',$topic);
            $second->action('reply',['id'=>1,'body'=>'Second post']);
            $failed=$new->action('create',$topic,429);
            check(str_contains($failed,'midnight UTC') && $hits(2,'topics')===1 && $hits(2,'posts')===2 &&
                value('SELECT COUNT(*) FROM posts')===2,'post quota includes topic openers and applies across sessions');
            $config['daily_new_posts']='4';
            $owner->action('guard',$config);
            $new->action('create',$topic);
            $second->action('create',$topic,429);
            check($hits(2,'topics')===2 && $hits(2,'posts')===3,'topic cap survives settings changes');
            $second->action('edit',['id'=>1,'body'=>'Revised opening']);
            check($hits(2,'posts')===3,'edits do not count as new posts');

            $send=['recipient'=>1,'title'=>'Invitation','body'=>'Hello'];
            $new->action('send',['recipient'=>999]+$send,422);
            check(!$hits(2,'messages') && !$hits(2,'conversations'),'invalid recipients do not consume counters');
            $new->action('send',$send);
            $second->action('send',['id'=>1,'body'=>'Follow-up']);
            $new->action('send',$send,429);
            check($hits(2,'conversations')===1 && $hits(2,'messages')===2 && value('SELECT count(*) FROM threads')===1,
                'conversation starter and reply count together, rejected starter rolls back');
            $config['daily_new_messages']='4';
            $owner->action('guard',$config);
            $new->action('send',$send);
            $new->action('send',$send,429);
            check($hits(2,'conversations')===2 && $hits(2,'messages')===3,'separate new conversation ceiling');

            $report=['id'=>1,'reason'=>'Review this'];
            $new->action('report',$report);
            $second->action('report',['reason'=>'Replacement']+$report,429);
            check($hits(2,'reports')===1 && value('SELECT reason FROM flags WHERE user=2')==='Review this','repeated reports count');
            $expires=(int)value('SELECT expires FROM limits WHERE bucket=?',[$counter(2,'reports')]);
            check($expires%86400===0 && $expires>time() && $expires<=time()+86400,'UTC reset boundary');
            query('UPDATE limits SET expires=0 WHERE bucket=?',[$counter(2,'reports')]);
            $new->action('report',$report);
            check($hits(2,'reports')===1,'expired quota starts a new day');

            $owner->action('guard',['daily_new_pm_off'=>'on']+$config);
            $other->action('send',$send,403);
            $new->action('send',['id'=>1,'body'=>'Must be refused'],403);
            check(!$hits(5,'messages') && $hits(2,'messages')===3,'new account PM pause blocks replies and new conversations');
            $regular->action('send',$send);
            for ($i=0;$i<3;$i++) $regular->action('create',$topic);
            $regular->action('create',$topic,429);
            check($hits(3,'topics')===3 && $hits(3,'messages')===1,'established member tier independent of new limits');
            foreach ([$owner,$helper] as $staff) {
                for ($i=0;$i<3;$i++) $staff->action('create',$topic);
                $staff->action('send',['recipient'=>2]+$send);
                $staff->action('report',$report);
            }
            check(!$hits(1,'topics') && !$hits(4,'topics') && !$hits(4,'messages') && !$hits(4,'reports'),'staff exempt');
            $config['daily_new_reports']='0';
            $owner->action('guard',$config);
            $other->action('send',$send);
            $new->action('report',$report);
            check($hits(5,'messages')===1 && $hits(2,'reports')===1,'clearing PM pause and disabling an individual counter');
        });
        verifyDatabase();
        echo "Daily publishing, rollback, staff and private messaging checks passed.\n";
    } finally {
        $db=$previous;
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-publishing-'.bin2hex(random_bytes(12));
    ensure(mkdir($dir,0700),'Cannot create isolated publishing fixture.');
    try {publishingLimitsTests($dir);echo "PASS $checks assertions.\n";}
    finally {clearTestDir($dir);}
}
