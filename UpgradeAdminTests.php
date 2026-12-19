<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

// Use a disposable site, actual sessions and a local release cache. No valid
// package is provided, even to the server with a matching operator pin.
function upgradeAdminTests(string $dir): void {
    global $db;
    $previous=$db??null;
    $site=$dir.'/updates-'.bin2hex(random_bytes(10));
    ensure(mkdir($site,0700),'Create a private site for update checks.');
    $env=[];
    foreach (['CX_DATA'=>$site,'CX_DB_DRIVER'=>'sqlite','CX_SECURITY_PROFILE'=>'standard','CX_LOCAL_ONLY'=>'1',
        'CX_UPDATE_OFFLINE'=>'1','CX_UPGRADE_PIN'=>null,'CX_HTTPS'=>null,'CX_AUDIT_KEY'=>null,
        'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null] as $key=>$value) {
        $env[$key]=getenv($key);
        putenv($value===null?$key:$key.'='.$value);
    }
    try {
        ensure(is_file(__DIR__.'/public/index.php'),'Build the application before testing updates.');
        $db=connect(true);
        $secret=bin2hex(random_bytes(24));
        $hash=passwordFor($secret);
        foreach (['first'=>'admin','second'=>'admin','reader'=>'member'] as $name=>$role)
            add('users',['name'=>$name,'role'=>$role,'joined'=>1,'email'=>$name.'@example.test','password'=>$hash]);
        $login=static function(string $base,string $name) use($secret): TestClient {
            $user=new TestClient($base,false);
            $user->request('?p=login');
            $user->action('login',['email'=>$name.'@example.test','password'=>$secret]);
            return $user;
        };
        $version='0.3.20';
        $notice="CommunityEx $version is available";
        $release=static fn(string $v)=>configure('update_release',json_encode(['checked'=>time(),'version'=>$v],JSON_THROW_ON_ERROR));
        $bytes="This is not a valid archive.\n";
        $upload=static fn()=>['version'=>$version,'backup'=>'on','password'=>$secret,
            'package'=>new CURLStringFile($bytes,"CommunityEx-$version.zip",'application/zip')];
        $source=hash_file('sha256',__DIR__.'/Database.php');
        withServer($site,static function(string $base) use($secret,$login,$version,$notice,$release,$upload) {
            $guest=new TestClient($base);
            $guest->request();
            $member=$login($base,'reader');
            $owner=$login($base,'first');
            $other=$login($base,'second');
            $release($version);
            foreach ([$guest,$member] as $user) {
                $denied=$user->request('?p=updates',null,403);
                check(!str_contains($denied,$notice) && !str_contains($denied,'update-upload'),'no update details for visitors');
            }
            $challenge=$owner->request('?p=updates');
            check(str_contains($challenge,'admin-unlock') && !str_contains($challenge,'update-upload'),'separate administrator sign-in');
            $actions=['update-check','update-hide','update-show','update-settings','update-upload','update-github'];
            foreach ([$guest,$member,$owner] as $user) foreach ($actions as $action)
                $user->action($action,['version'=>$version],403);
            check(setting('update_checks','1')==='1' && !setting('update_hidden_1') && !setting('update_failure'),'denied requests make no changes');
            $owner->unlockAdmin($secret);
            $other->unlockAdmin($secret);
            check(str_contains($owner->request('?p=admin'),$notice),'new release on dashboard');
            check(str_contains($other->request('?p=admin'),$notice),'second administrator sees notice');
            $html=$owner->request('?p=updates');
            foreach (['Software updates','Installed version '.VERSION,$notice,'Back up and test a restore first.',
                'name="backup" required','name="password"','name="package"','enctype="multipart/form-data"',
                'name="checks"','value="update-hide"','value="update-upload"','Online checks are disabled'] as $item)
                check(str_contains($html,$item),'update screen includes '.$item);
            check(!str_contains($html,'value="update-check"') && !str_contains($html,'value="update-github"'),'offline actions hidden');
            foreach ($actions as $action)
                $owner->request('',['action'=>$action,'csrf'=>'invalid','version'=>$version],403);
            check(!setting('update_attempt') && !setting('update_failure') && setting('update_checks','1')==='1','offline dashboard and failed CSRF checks leave update state untouched');
            $owner->action('update-settings');
            check(setting('update_checks')==='0' && $owner->location==='?p=updates','daily checks paused');
            $owner->action('update-settings',['checks'=>'on']);
            check(setting('update_checks')==='1','daily checks restored');
            $owner->action('update-hide',['version'=>'0.3.21'],409);
            check(str_contains($owner->request('?p=admin'),$notice),'stale dismissal rejected');
            $owner->action('update-hide',['version'=>$version]);
            check(!str_contains($owner->request('?p=admin'),$notice) && str_contains($other->request('?p=admin'),$notice),'dismissal scoped to current administrator');
            check(str_contains($owner->request('?p=updates'),'value="update-show"'),'restore notice control');
            $owner->action('update-show');
            check(str_contains($owner->request('?p=admin'),$notice),'restore notice');
            $owner->action('update-hide',['version'=>$version]);
            $release('0.3.21');
            check(str_contains($owner->request('?p=admin'),'CommunityEx 0.3.21 is available'),'a later release resurfaces');
            foreach ([VERSION,'0.2.0','bad-version'] as $v) {
                $release($v);
                check(!str_contains($owner->request('?p=admin'),'value="update-hide"'),'only a valid newer version is offered');
            }
            $release($version);
            $owner->action('update-show');
            $owner->action('update-check',[],403);
            foreach (['update-upload','update-github'] as $action) {
                $missing=$owner->action($action,['version'=>$version,'password'=>$secret],422);
                check(str_contains($missing,'Verify your backups'),'backup confirmation required');
                $owner->action($action,['version'=>$version,'password'=>'invalid','backup'=>'on'],403);
            }
            $owner->action('update-github',['version'=>$version,'password'=>$secret,'backup'=>'on'],403);
            $result=$owner->action('update-upload',$upload(),422);
            check(str_contains($result,'release pin') && !str_contains($result,$secret),'offline uploads require a trusted pin');
            $owner->action('admin-lock');
            $owner->action('update-settings',[],403);
            check(setting('update_checks')==='1','locked session cannot change settings');
        });
        putenv('CX_UPGRADE_PIN='.$version.':'.hash('sha256',$bytes));
        withServer($site,static function(string $base) use($login,$secret,$upload) {
            $owner=$login($base,'second');
            $owner->unlockAdmin($secret);
            $owner->action('update-upload',$upload(),422);
            $owner->request('?p=admin');
        });
        check(hash_file('sha256',__DIR__.'/Database.php')===$source,'no source replacement');
        check(!str_contains(file_get_contents($site.'/server.log'),$secret),'administrator secret excluded from logs');
        check(value('SELECT count(*) FROM users')===3 && value('SELECT count(*) FROM users WHERE role=\'admin\'')===2,'original accounts preserved');
        verifyDatabase();
    } finally {
        $db=$previous;
        foreach ($env as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().'/cx-updates-'.bin2hex(random_bytes(12));
    ensure(mkdir($dir,0700),'Cannot prepare temporary installation.');
    try {upgradeAdminTests($dir);echo "PASS $checks administrator update checks.\n";}
    finally {clearTestDir($dir);}
}
