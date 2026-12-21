<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/SiteCache.php';
require_once __DIR__.'/GeneralSettings.php';

function siteCacheTests(string $dir): void {
    global $db,$me;
    $previous=[$db??null,$me??null,$_SERVER];
    $site=$dir.'/statistics-'.bin2hex(random_bytes(7));
    ensure(mkdir($site,0700),'Cannot create cache fixture.');
    $env=[];
    foreach (['CX_DATA'=>$site,'CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_SECURITY_PROFILE'=>'standard',
        'CX_AUDIT_KEY'=>null,'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null] as $key=>$new) {
        $env[$key]=getenv($key);
        putenv($new===null?$key:$key.'='.$new);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        countRefreshTests($site.'/test-counts.json');
        $password=bin2hex(random_bytes(20));
        $hash=passwordFor($password);
        foreach (['owner'=>'admin','reader'=>'member','helper'=>'moderator'] as $name=>$role)
            add('users',['name'=>$name,'role'=>$role,'email'=>$name.'@example.test','password'=>$hash,'joined'=>1,'seen'=>time()]);
        add('users',['name'=>'Visible profile','joined'=>100,'seen'=>1]);
        add('users',['name'=>'Unlisted profile','joined'=>110,'seen'=>time(),'listed'=>0]);
        add('users',['name'=>'Opted out','joined'=>120,'seen'=>time(),'public_stats'=>0]);
        add('users',['name'=>'Blocked profile','joined'=>130,'seen'=>time(),'blocked'=>1]);
        $file=$site.'/guest-member-stats.json';
        withServer($site,static function(string $base) use ($password,$file) {
            $login=static function(string $name) use ($base,$password): TestClient {
                $c=new TestClient($base);
                $c->request('?p=login');
                $c->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $c->request('?p=settings');
                return $c;
            };
            $owner=$login('owner');$reader=$login('reader');$helper=$login('helper');
            $guest=new TestClient($base);
            $stats=static function(TestClient $c,int $total,int $active): string {
                $html=$c->request();
                check(str_contains($html,'<b>'.$total.'</b><span class="muted">Total members') &&
                    str_contains($html,'<b>'.$active.'</b><span class="muted">Active in 24h'),'public totals');
                check((bool)preg_match('/^Cache-Control:[^\r\n]*\bno-store\b/im',$c->headers),'responses stay private');
                return $html;
            };
            $stats($guest,4,3);
            check(!file_exists($file) && GuestMemberStats::policy()===['off',0],'no cache by default');
            $page='?p=site-cache';
            foreach ([$guest,$reader,$helper] as $client) {
                $client->request($page,null,403);
                $client->action('site-cache-purge',[],403);
                $client->action('site-cache-save',['seconds'=>'60','revision'=>'off'],403);
            }
            $revision=static function() use ($owner,$page):string {
                $html=$owner->request($page);
                check((bool)preg_match('/name="revision" value="(off|[a-f0-9]{32})"/',$html,$m),'cache revision in form');
                return $m[1];
            };
            $original=$revision();
            $owner->request('',['csrf'=>'stale','action'=>'site-cache-purge'],403);
            $owner->action('site-cache-save',['revision'=>$original,'seconds'=>'20'],422);
            $owner->action('site-cache-save',['revision'=>$original,'seconds'=>'60']);
            check($owner->location===$page,'return to cache controls');
            $owner->action('site-cache-save',['revision'=>$original,'seconds'=>'900'],409);
            $stats($reader,4,3);
            check(!file_exists($file),'authenticated request does not populate cache');
            $html=$stats($guest,4,3);
            check(str_contains($html,'Visible profile') && !str_contains($html,'Unlisted profile') &&
                !str_contains($html,'Blocked profile') && !str_contains($html,'Opted out'),'newest eligible profile only');
            $record=json_decode(file_get_contents($file),true,4,JSON_THROW_ON_ERROR);
            check(array_keys($record)===['revision','saved','total','active'] && $record['revision']===$revision()
                && $record['total']===4 && $record['active']===3 && is_int($record['saved']),'file stores integer counts and metadata only');
            $now=$record['saved'];
            check(GuestMemberStats::read($record['revision'],60,$now+59)!==null &&
                GuestMemberStats::read($record['revision'],60,$now+60)===null &&
                GuestMemberStats::read($record['revision'],60,$now-1)===null,'exact expiration and future timestamps');
            query("UPDATE users SET public_stats=0 WHERE name='Visible profile'");
            add('users',['name'=>'Fresh profile','joined'=>150,'seen'=>time()]);
            add('users',['name'=>'Earlier profile','joined'=>140,'seen'=>time()]);
            $html=$stats($guest,4,3);
            check(!str_contains($html,'Visible profile') && str_contains($html,'Fresh profile'),'member names update immediately');
            $stats($reader,5,5);
            $stats($helper,5,5);
            $stats($owner,5,5);
            check(str_contains($owner->request($page),'Last calculated'),'owner sees active cache state');
            $owner->action('site-cache-purge');
            clearstatcache(true,$file);
            check(!file_exists($file) && GuestMemberStats::policy()[1]===60,'purge retains lifetime');
            // A concurrent writer may finish publishing under the old revision.
            file_put_contents($file,json_encode($record));
            $stats($guest,5,5);
            $current=$revision();
            check($current!==$record['revision'] && GuestMemberStats::read($current,60,time())['total']===5,'old generation ignored');
            foreach (['broken',str_repeat('a',300),json_encode(['revision'=>$current,'saved'=>time(),'total'=>1,'active'=>3]),
                json_encode(['revision'=>$current,'saved'=>time(),'total'=>'stale','active'=>0])] as $invalid) {
                file_put_contents($file,$invalid);
                $stats($guest,5,5);
                check(GuestMemberStats::read($current,60,time())!==null,'invalid cache is repaired');
            }
            $owner->action('site-cache-purge');
            file_put_contents($file.'.pending','busy');
            $stats($guest,5,5);
            clearstatcache(true,$file);
            check(!is_file($file) && file_get_contents($file.'.pending')==='busy','busy cache falls back to database');
            touch($file.'.pending',time()-180);
            $owner->action('site-cache-purge');
            clearstatcache(true,$file.'.pending');
            check(!is_file($file.'.pending'),'purge recovers abandoned temporary file');
            $stats($guest,5,5);
            $owner->action('site-cache-save',['revision'=>$revision(),'seconds'=>'0']);
            $stats($guest,5,5);
            clearstatcache(true,$file);
            check(!is_file($file) && GuestMemberStats::policy()[1]===0,'disabling clears cached counts');
            check(value("SELECT count(*) FROM audit WHERE actor=1 AND event LIKE '%guest statistics cache%'")===5,'settings and purges audited');
        });
        $me=null;
        $_SERVER['REQUEST_METHOD']='GET';
        GuestMemberStats::reset(60);
        putenv('CX_SECURITY_PROFILE=restricted');
        check(GuestMemberStats::counts()['total']===5 && !is_file($file),'restricted mode bypass');
        putenv('CX_SECURITY_PROFILE=standard');
        configure('maintenance','1');
        check(GuestMemberStats::counts()['total']===5 && !is_file($file),'maintenance mode bypass');
        configure('maintenance','0');
        $_SERVER['REQUEST_METHOD']='POST';
        check(GuestMemberStats::counts()['total']===5 && !is_file($file),'form response bypass');
        verifyDatabase();
        echo "Guest member counters, private response handling, expiry and cache controls passed.\n";
        forumCountCacheTests($site.'/forum-cache');
    } finally {
        [$db,$me,$_SERVER]=$previous;
        foreach ($env as $key=>$old) putenv($old===false?$key:$key.'='.$old);
        clearTestDir($site);
    }
}
function countRefreshTests(string $file): void {
    $hit=['total'=>4];
    $never=static fn()=>throw new RuntimeException('unexpected cache operation');
    $miss=static fn()=>null;
    $available=static function() use ($file): bool {
        $probe=fopen($file.'.refresh','c+b');
        try {return flock($probe,LOCK_EX|LOCK_NB);}
        finally {fclose($probe);}
    };
    check(CountRefresh::get($file,static fn()=>$hit,$never,$never)===$hit && !file_exists($file.'.refresh'),
        'Cache hit needs neither a lock nor a database query');
    $reads=0;
    $recheck=static function() use (&$reads,$hit) {return ++$reads===1?null:$hit;};
    check(CountRefresh::get($file,$recheck,$never,$never)===$hit && $available(),
        'Publication before lock acquisition is reused');

    // An independent handle keeps the writer lock held. Publish on the second
    // read so this exercises contention without racing a wall-clock deadline.
    $winner=fopen($file.'.refresh','c+b');
    try {
        check(flock($winner,LOCK_EX|LOCK_NB),'Competing cache writer acquired lock');
        $reads=0;
        check(CountRefresh::get($file,$recheck,$never,$never)===$hit && $reads===2,
            'Concurrent miss reuses the first publication');
    } finally {fclose($winner);}

    $published=[];
    $publish=static function(array $result) use (&$published,$available) {
        check(!$available(),'Exclusive lock held through publication');
        $published[]=$result;
    };
    $compute=static fn()=>$hit;
    check(CountRefresh::get($file,$miss,$compute,$publish)===$hit && $published===[$hit] && $available(),
        'Cold miss publishes once and releases the lock');
    rejects(static fn()=>CountRefresh::get($file,$miss,$never,$publish),'unexpected cache operation');
    check($available(),'Failed computation releases the lock');
    rejects(static fn()=>CountRefresh::get($file,$miss,$compute,$never),'unexpected cache operation');
    check($available(),'Failed publication releases the lock');
    atomic(static function() use ($file,$never,$compute,$hit) {
        check(CountRefresh::get($file,$never,$compute,$never)===$hit,'Transactions skip shared reads and publication');
    },true);
}
function forumCountCacheTests(string $site): void {
    global $db,$boards,$me,$staff,$admin;
    $previous=[$db,$boards??[],$me,$staff??false,$admin??false,$_SERVER,getenv('CX_DATA')];
    ensure(mkdir($site,0700),'Cannot create forum counts fixture.');
    try {
        putenv('CX_DATA='.$site);
        $_SERVER['REQUEST_METHOD']='GET';
        $db=connect(true);
        $password=bin2hex(random_bytes(20));
        $hash=passwordFor($password);
        foreach (['owner'=>'admin','reader'=>'member','helper'=>'moderator'] as $name=>$role)
            add('users',['name'=>$name,'role'=>$role,'email'=>$name.'@example.test','password'=>$hash,'joined'=>1]);
        $public=add('boards',['name'=>'Public forum','access'=>'public']);
        $members=add('boards',['name'=>'Member section','kind'=>'category','access'=>'members']);
        // The child itself is public. Only checking its own access would cache private counts.
        $private=add('boards',['name'=>'Members forum','access'=>'public','parent'=>$members]);
        $topics=[];
        foreach ([$public,$private] as $board) {
            $topics[$board]=add('topics',['title'=>'Original topic '.$board,'board'=>$board,'created'=>1,'updated'=>1]);
            add('posts',['topic'=>$topics[$board],'body'=>'Original post','created'=>1]);
            add('posts',['topic'=>$topics[$board],'body'=>'Concealed reply','created'=>2,'hidden'=>1]);
            $hidden=add('topics',['title'=>'Hidden topic','board'=>$board,'created'=>2,'updated'=>2,'hidden'=>1]);
            add('posts',['topic'=>$hidden,'body'=>'Concealed topic post','created'=>2]);
        }
        $file=$site.'/forum-counts.json';
        $load=static fn()=>json_decode(file_get_contents($file),true,8,JSON_THROW_ON_ERROR);
        withServer($site,static function(string $base) use ($password,$public,$private,$members,$topics,$file,$load,$site) {
            $login=static function(string $name) use ($base,$password): TestClient {
                $client=new TestClient($base);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                return $client;
            };
            $guest=new TestClient($base);
            $owner=$login('owner');$reader=$login('reader');$helper=$login('helper');
            $counts=static function(string $html,string $name,int $posts): void {
                $start=strpos($html,'>'.$name.'</a>');
                $match='<span class="count">1</span><span class="count">'.$posts.'</span>';
                $row=$start===false?'':explode('class="row last"',substr($html,$start),2)[0];
                check(str_contains($row,$match),'Scoped post count for '.$name.' is '.$posts);
            };
            $counts($guest->request(),'Public forum',1);
            check(ForumCounts::policy()===['off',0] && !file_exists($file),'Forum cache starts disabled');
            $save=['revision'=>'off','seconds'=>'60'];
            foreach ([$guest,$reader,$helper] as $client) $client->action('forum-cache-save',$save,403);
            $owner->request('',['action'=>'forum-cache-save','csrf'=>'wrong']+$save,403);
            $owner->action('forum-cache-save',['seconds'=>'999']+$save,422);
            $owner->action('forum-cache-save',$save);
            check($owner->location==='?p=site-cache' && ForumCounts::policy()[1]===60,'Cache controls save and return');
            $owner->action('forum-cache-save',$save,409);
            $counts($helper->request(),'Members forum',1);
            $counts($owner->request(),'Members forum',1);
            clearstatcache(true,$file);
            check(!file_exists($file),'Staff cannot populate shared counters');
            $html=$guest->request();
            $counts($html,'Public forum',1);
            check(!str_contains($html,'Members forum') && !str_contains($html,'Concealed') &&
                preg_match('/^Cache-Control:[^\r\n]*\bno-store\b/im',$guest->headers),'Guest page remains private');
            $record=$load();
            check(count($record)===3 && $record['revision']===ForumCounts::policy()[0] && is_int($record['time'])
                && $record['counts']===[$public=>['topics'=>1,'posts'=>1]],'Only public board counters and metadata persisted');
            foreach ($topics as $topic) {
                add('posts',['topic'=>$topic,'body'=>'New reply','created'=>3]);
                query('UPDATE topics SET title=? WHERE id=?',['Renamed topic '.$topic,$topic]);
            }
            $html=$guest->request();
            $counts($html,'Public forum',1);
            check(str_contains($html,'Renamed topic '.$topics[$public]),'Only counts can be stale');
            $counts($reader->request(),'Members forum',2);
            $counts($helper->request(),'Public forum',2);
            $counts($owner->request(),'Public forum',2);
            check($load()===$record,'Staff and private counts never enter the public snapshot');
            foreach (['broken',str_repeat('x',262145),json_encode(['time'=>time()-60]+$record),
                json_encode(['time'=>time()+3600]+$record),json_encode(['counts'=>[$private=>['topics'=>1,'posts'=>9]]]+$record),
                json_encode(['counts'=>[$public=>['topics'=>1,'posts'=>'stale']]]+$record)] as $bad) {
                file_put_contents($file,$bad);
                $counts($guest->request(),'Public forum',2);
                check($load()['counts'][$public]['posts']===2,'Bad or expired forum counts rebuilt');
            }
            query('UPDATE boards SET parent=? WHERE id=?',[$members,$public]);
            add('posts',['topic'=>$topics[$public],'body'=>'Private reply','created'=>4]);
            check(!str_contains($guest->request(),'Public forum'),'Moving forum under a restricted parent hides it immediately');
            $counts($reader->request(),'Public forum',3);
            query('UPDATE boards SET parent=NULL WHERE id=?',[$public]);
            $owner->action('site-cache-save',['revision'=>GuestMemberStats::policy()[0],'seconds'=>'60']);
            $guest->request();
            $stats=$site.'/guest-member-stats.json';
            check(is_file($stats) && is_file($file),'Both caches populated');
            file_put_contents($file.'.pending','abandoned');
            touch($file.'.pending',time()-180);
            $owner->action('site-cache-purge');
            clearstatcache();
            check(!file_exists($file) && !file_exists($file.'.pending') && !file_exists($stats) && ForumCounts::policy()[1]===60 &&
                ForumCounts::policy()[0]!==$record['revision'],'Purge rotates both caches without changing lifetime');
            file_put_contents($file,json_encode($record));
            $counts($guest->request(),'Public forum',3);
        });
        $me=null;$staff=$admin=false;
        $boards=accessible(null);
        add('posts',['topic'=>$topics[$public],'body'=>'After refresh','created'=>5]);
        check(ForumCounts::forRows([$public],false)[$public]['posts']===4,'Subforum directory bypasses the index cache');
        configure('maintenance','1');
        check(ForumCounts::forRows([$public],true)[$public]['posts']===4,'Maintenance bypasses forum cache');
        configure('maintenance','0');
        putenv('CX_SECURITY_PROFILE=restricted');
        check(ForumCounts::forRows([$public],true)[$public]['posts']===4,'Restricted mode bypasses forum cache');
        putenv('CX_SECURITY_PROFILE=standard');
        $_SERVER['REQUEST_METHOD']='POST';
        check(ForumCounts::forRows([$public],true)[$public]['posts']===4 && $load()['counts'][$public]['posts']===3,
            'POST and bypasses leave the stored result unchanged');
        $_SERVER['REQUEST_METHOD']='GET';
        ForumCounts::invalidate();
        check(ForumCounts::forRows([$public],true)[$public]['posts']===4 && $load()['counts'][$public]['posts']===4,
            'Explicit invalidation publishes fresh counts');
        $snapshot=$load();
        atomic(static function() use ($public,$topics,$load,$snapshot) {
            add('posts',['topic'=>$topics[$public],'body'=>'Uncommitted post','created'=>6]);
            check(ForumCounts::forRows([$public],true)[$public]['posts']===5 && $load()===$snapshot,
                'Uncommitted totals visible inside transaction only');
        },true);
        check(ForumCounts::forRows([$public],true)[$public]['posts']===4 && $load()===$snapshot,
            'Rolled-back activity never published');
        ForumCounts::reset(0);
        clearstatcache(true,$file);
        check(ForumCounts::forRows([$public],true)[$public]['posts']===4 && !file_exists($file),
            'Disabled forum cache remains empty');
        // Compare broad and narrow scans with a hidden reply and a hidden topic.
        $scope=[];
        for ($i=0;$i<14;$i++) {
            $b=add('boards',['name'=>'Workshop '.$i,'access'=>'public']);
            $scope[]=$b;
            $visible=add('topics',['board'=>$b,'title'=>'One','created'=>1,'updated'=>1]);
            $hidden=add('topics',['board'=>$b,'title'=>'Two','created'=>2,'updated'=>2,'hidden'=>1]);
            add('posts',['topic'=>$visible,'body'=>'Public','created'=>1]);
            add('posts',['topic'=>$visible,'body'=>'Hidden','created'=>2,'hidden'=>1]);
            add('posts',['topic'=>$hidden,'body'=>'Hidden by topic','created'=>2]);
        }
        check(ForumCounts::wideSqliteScope(count($scope)) && !ForumCounts::wideSqliteScope(1),'both count plans active');
        $wide=ForumCounts::forRows($scope,false);
        check(array_keys($wide)===$scope && !isset($wide[$public]),'unrequested boards excluded from wide counts');
        foreach ($scope as $b)
            check($wide[$b]===['topics'=>1,'posts'=>1] && $wide[$b]===ForumCounts::forRows([$b],false)[$b],
                'identical board visibility with wide and narrow counts');
        verifyDatabase();
        echo "Forum counters, private ancestors, revocation, corruption and shared purge passed.\n";
    } finally {
        [$db,$boards,$me,$staff,$admin,$_SERVER,$data]=$previous;
        putenv('CX_DATA='.$data);
        putenv('CX_SECURITY_PROFILE=standard');
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    siteCacheTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
