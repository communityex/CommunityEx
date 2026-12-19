<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/AdminSession.php';

function adminSessionTests(string $dir): void {
    global $db;
    $saved=[$db??null,$_SESSION??[]];
    $site=$dir.'/reauth-'.bin2hex(random_bytes(8));
    ensure(mkdir($site,0700),'Cannot create administrator session fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site,'CX_HTTPS'=>'1','CX_LOCAL_ONLY'=>'1','CX_CAPTCHA_MODE'=>'off',
        'CX_CHALLENGE_LOGIN'=>null,'CX_AUDIT_KEY'=>bin2hex(random_bytes(32)),'CX_SECURITY_PROFILE'=>'standard'] as $key=>$v) {
        $restore[$key]=getenv($key);
        putenv($v===null?$key:$key.'='.$v);
    }
    try {
        // Deterministic lifetime and revocation boundaries without sleeping
        // or modifying session files underneath a running web server.
        $account=['id'=>1,'version'=>1,'role'=>'admin'];
        $grant=['id'=>1,'version'=>1,'at'=>time()];
        foreach ([[],['id'=>2],['version'=>2],['at'=>time()+120],['at'=>time()-AdminSession::LIFETIME]] as $change) {
            $user=$account;
            $_SESSION=['admin_grant'=>$change+$grant];
            check(AdminSession::resolve($user)===!$change,'time, identity and account version restrict the grant');
            check($change?($user['role']==='member' && !isset($_SESSION['admin_grant'])):$user['role']==='admin',
                'stale privilege removed immediately');
        }
        foreach (['member','moderator'] as $role) {
            $user=['role'=>$role]+$account;
            $_SESSION=['admin_grant'=>$grant];
            check(!AdminSession::resolve($user) && !AdminSession::eligible() && $user['role']===$role &&
                !isset($_SESSION['admin_grant']),'a role change discards administration without changing the new role');
        }

        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Reader'=>'member','Helper'=>'moderator'] as $name=>$role)
            add('users',['name'=>$name,'role'=>$role,'joined'=>1,'email'=>strtolower($name).'@example.test','password'=>$hash]);
        add('boards',['name'=>'Public forum','access'=>'public']);
        add('boards',['name'=>'Restricted fixture board','access'=>'admin']);
        $collection=add('collections',['name'=>'Public files','access'=>'public']);
        $listing=add('downloads',['collection'=>$collection,'title'=>'Example file','description'=>'Test','created'=>1,'updated'=>1]);
        add('download_receipts',['listing'=>$listing,'reader_id'=>2,'recorded'=>time(),'handoff'=>0]);
        configure('title','Administration tests');
        withServer($site,static function(string $base) use($password) {
            $login=static function(string $name) use($base,$password): TestClient {
                $c=new TestClient($base,false);
                $c->request('?p=login');
                $c->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $c->request('?p=settings');
                return $c;
            };
            $locked=static function(TestClient $c,string $route='admin'): void {
                $page=$c->request('?p='.$route);
                check(str_contains($page,'name="action" value="admin-unlock"') &&
                    str_contains($page,'autocomplete="current-password"') && !str_contains($page,'value="admin-lock"')
                    && !str_contains($page,'Restricted fixture board'),'locked screen omits administrator and private content');
            };
            $guest=new TestClient($base,false);
            $guest->request('?p=login');
            foreach ([$guest,$login('reader'),$login('helper')] as $other) {
                check(!str_contains($other->request('?p=downloads&id=1&readers=1'),'file-readers'),
                    'Requesting history cannot reveal downloader names to non-administrators');
                $other->request('?p=admin',null,403);
                $other->action('admin-unlock',compact('password'),403);
                $other->action('admin-lock',[],403);
            }

            $owner=$login('owner');
            $file=$owner->request('?p=downloads&id=1');
            check(str_contains($file,'file-readers') && str_contains($file,'Reader')
                && !str_contains($file,'Unlock download history'),'Owner sees file history before opening administration');
            foreach (['admin','general','admin-members','blocks','commerce-admin','imports'] as $route) $locked($owner,$route);
            $home=$owner->request();
            check(str_contains($home,'?p=admin') && !str_contains($home,'Restricted fixture board'),
                'ordinary forum session offers sign-in without administrative visibility');
            $owner->action('settings',['title'=>'Blocked change'],403);
            $owner->action('commerce-settings',['access'=>'public'],403);
            check(setting('title')==='Administration tests' && setting('commerce_access','hidden')==='hidden',
                'locked administrator cannot submit administrative forms');
            $owner->request('',['action'=>'admin-unlock','password'=>$password],403);
            $bad=$owner->action('admin-unlock',['password'=>'incorrect synthetic input'],403);
            check(!str_contains($bad,'incorrect synthetic input'),'rejected password never echoed');
            $owner->request('?p=settings');
            $locked($owner);
            $stale=clone $owner;
            $another=$login('owner');
            $owner->unlockAdmin($password);
            $locked($another);
            $stale->request('?p=admin',null,403);
            $owner->request('',['action'=>'settings','title'=>'Stale form','csrf'=>$stale->csrf],403);
            check(str_contains($owner->request(),'Restricted fixture board'),'elevation grants authorized forum visibility');
            $owner->action('settings',['title'=>'Approved change']);
            check(setting('title')==='Approved change','unlocked administrative action succeeded');
            $owner->request('?p=admin');
            $elevated=clone $owner;
            $owner->action('admin-lock');
            $owner->request('?p=settings');
            check($owner->cookie!==$elevated->cookie && $owner->csrf!==$elevated->csrf,'locking rotates both session and form token');
            $locked($owner);
            $owner->action('settings',['title'=>'Rejected after lock'],403);
            $elevated->request('?p=admin',null,403);
            check(!str_contains($owner->request(),'Restricted fixture board') && setting('title')==='Approved change',
                'locking retains ordinary forum access and removes elevated rights');

            // Populate only this disposable database's limit counters. No
            // repeated password submissions are needed to test either quota.
            foreach (['admin-reauth-user:1'=>8,'admin-reauth-ip:127.0.0.1'=>24] as $name=>$limit) {
                $bucket=hash('sha256',$name);
                query('INSERT OR REPLACE INTO limits(bucket,hits,expires) VALUES(?,?,?)',[$bucket,$limit,time()+300]);
                $owner->action('admin-unlock',compact('password'),429);
                check(stripos($owner->headers,'Retry-After:')!==false,'unlock rate limit provides a retry interval');
                $locked($owner);
                query('UPDATE limits SET expires=? WHERE bucket=?',[time()-1,$bucket]);
            }
            $owner->unlockAdmin($password);
            $owner->action('logout');
            $owner->request('?p=login');
            $owner->action('login',['email'=>'owner@example.test','password'=>$password]);
            $locked($owner);
            $owner->unlockAdmin($password);
            query('UPDATE users SET version=version+1 WHERE id=1');
            $owner->request('?p=admin',null,403);
            $owner->request('?p=settings',null,403);
            check((int)value("SELECT count(*) FROM users WHERE role='admin'")===1,'authentication does not rewrite account roles');

            // Fail only the grant's audit entry, leaving denial reporting
            // available. An unrecorded grant must never survive this request.
            $owner=$login('owner');
            $locked($owner);
            query("CREATE TRIGGER admin_audit_failure BEFORE INSERT ON security_events
                WHEN NEW.event='admin-unlock' AND NEW.result='ok'
                BEGIN SELECT raise(ABORT,'Synthetic unavailable storage'); END");
            try {
                $owner->action('admin-unlock',compact('password'),503);
                $owner->request('?p=admin',null,403);
            } finally {query('DROP TRIGGER admin_audit_failure');}
            foreach (['admin-unlock'=>['ok','denied','error'],'admin-lock'=>['ok','denied']] as $event=>$results)
                foreach ($results as $result)
                    check((bool)value('SELECT 1 FROM security_events WHERE event=? AND result=?',[$event,$result]),
                        'audit recorded '.$event.' '.$result);
            $log=json_encode(rows('SELECT * FROM security_events'),JSON_THROW_ON_ERROR);
            check(!str_contains($log,$password) && !str_contains($log,'incorrect synthetic input'),
                'security events never contain administrator passwords');
        });
        verifyDatabase();
        echo "Administrator authentication, expiry, rotation, role boundaries and locking passed.\n";
    } finally {
        [$db,$_SESSION]=$saved;
        foreach ($restore as $key=>$v) putenv($v===false?$key:$key.'='.$v);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-admin-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create a temporary fixture.');
    try {
        adminSessionTests($dir);
        echo "PASS $checks administrator session assertions.\n";
    } finally {clearTestDir($dir);}
}
