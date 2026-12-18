<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function clubTests(string $dir): void {
    global $db;
    $previous=$db??null;
    $root=$dir.'/club-routes';
    ensure(mkdir($root,0700),'Cannot create club fixture.');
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
        foreach (['Owner'=>'admin','Reader'=>'member','Visitor'=>'member','Helper'=>'moderator'] as $name=>$role) {
            add('users',['name'=>$name,'role'=>$role,'joined'=>time(),'email'=>strtolower($name).'@example.test','password'=>$hash]);
        }
        add('boards',['name'=>'General','access'=>'public']);
        add('boards',['name'=>'Restricted annex','access'=>'admin']);
        add('boards',['name'=>'Restricted child','access'=>'public','parent'=>2]);
        withServer($dir,function(string $base) use($password) {
            $login=static function(string $name) use($base,$password): TestClient {
                $client=new TestClient($base);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request();
                return $client;
            };
            $owner=$login('owner');
            $reader=$login('reader');
            $visitor=$login('visitor');
            $helper=$login('helper');
            $guest=new TestClient($base);
            $club=['name'=>'Workshop','description'=>'Meet & build','mode'=>'approval','archived'=>'on'];
            $owner->request('?p=club-edit');
            $reader->request('?p=club-edit',null,403);
            $reader->action('club-save',$club,403);
            $helper->action('club-save',$club,403);
            $owner->action('club-save',['mode'=>'public']+$club,422);
            $owner->action('club-save',$club);
            $url='?p=club&id=1';
            $thread='?p=club-topic&id=1';
            $members='?p=club-members&id=1';
            check(str_contains($owner->request($url),'Archived') && !str_contains($guest->request('?p=clubs'),'Workshop'),
                'archived club limited to administrators');
            $guest->request($url,null,404);
            $reader->request($url,null,404);
            $reader->action('club-join',['id'=>1,'revision'=>1,'member_revision'=>0],404);
            unset($club['archived']);
            $owner->action('club-save',['id'=>1,'revision'=>1]+$club);
            $owner->action('club-save',['id'=>1,'revision'=>1]+$club,409);
            check(str_contains($guest->request('?p=clubs'),'Workshop') && str_contains($guest->request($url),'Meet &amp; build'),
                'public listing and escaped description');
            $reader->request($members,null,403);
            $access=['id'=>1,'revision'=>2,'member_revision'=>0];
            $reader->action('club-join',$access);
            check(str_contains($owner->request($members),'Applied') && str_contains($reader->request($url),'Withdraw application'),
                'application is visible to staff and applicant');
            $create=['id'=>1,'revision'=>2,'title'=>'Restricted conversation','body'=>'Members only in this room'];
            $reader->action('club-create',$create,404);
            $decision=['member_id'=>2,'member_revision'=>1,'decision'=>'approve']+$access;
            $reader->action('club-member',$decision,403);
            $helper->action('club-member',$decision,403);
            $owner->action('club-member',['member_revision'=>0]+$decision,409);
            $owner->action('club-member',$decision);
            $owner->action('club-member',$decision,403);
            foreach ([2,3] as $board) add('club_forums',['club'=>1,'board'=>$board]);
            check(!str_contains($reader->request($url),'Restricted annex') && !str_contains($reader->request($url),'Restricted child')
                && str_contains($owner->request($url),'Restricted child'),'associated board links obey parent and child permissions');
            $reader->request('?p=board&id=3',null,404);
            $reader->action('club-create',$create);
            check($reader->location===$thread.'&page=1#club-post-1','new discussion redirects to its post');
            $reader->action('club-reply',$create,422);
            check(str_contains($reader->request($thread),'Members only in this room'),'approved member reads thread');
            foreach ([$guest,$visitor,$helper] as $outsider) {
                $outsider->request($thread,null,404);
                check(!str_contains($outsider->request($url),'Restricted conversation'),'club titles hidden from outsiders');
            }
            foreach (['?p=activity','?p=search&q=Restricted','?p=member&id=2'] as $route)
                check(!str_contains($reader->request($route),'Restricted conversation'),'club discussions stay out of forum routes');
            check(!value('SELECT count(*) FROM topics') && !value('SELECT count(*) FROM posts') &&
                !value('SELECT count(*) FROM grants') && !value('SELECT count(*) FROM alerts'),'no implicit grants or cross-posting');
            $visitor->action('club-reply',$create,404);
            $lock=['id'=>1,'revision'=>1,'decision'=>'lock'];
            $reader->action('club-topic-change',$lock,403);
            $helper->action('club-topic-change',$lock,404);
            $owner->action('club-member',['member_id'=>4,'decision'=>'add']+$access);
            $helper->action('club-topic-change',$lock);
            $reader->action('club-reply',['body'=>'Locked']+$create,403);
            $helper->action('club-topic-change',['revision'=>2,'decision'=>'unlock']+$lock);
            $helper->action('club-topic-change',['revision'=>3,'decision'=>'hide']+$lock);
            $reader->request($thread,null,404);
            $helper->action('club-topic-change',['revision'=>4,'decision'=>'restore']+$lock);
            $helper->action('club-post-change',['decision'=>'hide']+$lock);
            check(!str_contains($reader->request($thread),'Members only in this room') && str_contains($helper->request($thread),'Restore post'),
                'moderated post hidden from ordinary readers');
            $helper->action('club-post-change',['revision'=>2,'decision'=>'restore']+$lock);
            $now=time();
            for ($n=1;$n<PAGE;$n++) add('club_posts',['topic'=>1,'author'=>4,'created'=>$now,'body'=>'Earlier reply '.$n]);
            $reader->action('club-reply',['body'=>'See the last page']+$create);
            check($reader->location===$thread.'&page=2#club-post-'.(PAGE+1) &&
                str_contains($reader->request($reader->location),'See the last page'),'club reply reaches correct page and anchor');
            configure('daily_new_topics','1');
            configure('daily_new_posts','2');
            $reader->action('club-create',['body'=>'Over quota']+$create,429);
            $reader->action('reply',['id'=>999,'body'=>'Forum reply'],429);
            check(value('SELECT COUNT(*) FROM club_posts')===PAGE+1,'posting limits shared across forum and clubs');
            $owner->action('club-member',['member_revision'=>2,'decision'=>'block']+$decision);
            $reader->request($thread,null,404);
            $reader->action('club-join',['member_revision'=>3]+$access,403);
            $owner->action('club-member',['member_revision'=>3,'decision'=>'unblock']+$decision);
            $reader->request($thread,null,404);
            $reader->action('club-join',['member_revision'=>4]+$access);
            $reader->action('club-leave',['member_revision'=>5]+$access);
            $owner->action('club-member',['member_revision'=>5]+$decision,403);
            $owner->action('club-save',['id'=>1,'revision'=>2,'mode'=>'open']+$club);
            $visitor->action('club-join',['revision'=>3]+$access);
            $visitor->request($thread);
            $owner->action('club-save',['id'=>1,'revision'=>3,'mode'=>'private']+$club);
            $visitor->request($thread);
            $reader->request($url,null,404);
            check(!str_contains($guest->request('?p=clubs'),'Workshop') && str_contains($visitor->request('?p=clubs'),'Workshop'),
                'private directory membership check');
            $visitor->action('club-leave',['revision'=>4,'member_revision'=>1]+$access);
            $visitor->request($thread,null,404);
            $visitor->action('club-join',['revision'=>4,'member_revision'=>2]+$access,404);
            $owner->action('club-save',['id'=>1,'revision'=>4,'archived'=>'on']+$club);
            $helper->request($thread,null,404);
            $owner->request($thread);
            $owner->action('club-reply',['revision'=>5]+$create,403);
            check(value("SELECT count(*) FROM audit WHERE event LIKE 'Club #1 %'")>=10,'club decisions recorded');
        });
        verifyDatabase();
        echo "Club directory, memberships, moderation, discussion privacy and paging checks passed.\n";
    } finally {
        $db=$previous;
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-clubs-'.bin2hex(random_bytes(12));
    ensure(mkdir($dir,0700),'Cannot create isolated club fixture.');
    try {clubTests($dir);echo "PASS $checks assertions.\n";}
    finally {clearTestDir($dir);}
}
