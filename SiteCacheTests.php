<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/SiteCache.php';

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
    } finally {
        [$db,$me,$_SERVER]=$previous;
        foreach ($env as $key=>$old) putenv($old===false?$key:$key.'='.$old);
        clearTestDir($site);
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    siteCacheTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
