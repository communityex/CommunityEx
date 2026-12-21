<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/PhpSafety.php';
require_once __DIR__.'/AdminNotices.php';

function phpSafetyTests(string $dir): void {
    global $db,$admin;
    $priorDb=$db??null;
    $priorAdmin=$admin??false;
    $site=$dir.'/php-safety-'.bin2hex(random_bytes(8));
    ensure(mkdir($site.'/private',0700,true) && mkdir($site.'/scan',0700),'Cannot initialize PHP capability tests.');
    $restore=['PHP_INI_SCAN_DIR'=>getenv('PHP_INI_SCAN_DIR')];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off',
        'CX_DB_DRIVER'=>'sqlite','CX_SECURITY_PROFILE'=>'standard','CX_CHALLENGE_LOGIN'=>null,'CX_AUDIT_KEY'=>null] as $key=>$val) {
        $restore[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        $admin=false;
        check(PhpSafety::badge()==='','no PHP alert outside administration');
        rejects(fn()=>PhpSafety::panel(),'Administrator access required');
        $native=new ReflectionMethod(PhpSafety::class,'native');
        check($native->invoke(null,'phpSafetyTests')===false && $native->invoke(null,'cx_missing_function')===false,
            'user-defined names and missing functions are not native exposures');
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Helper'=>'moderator','Reader'=>'member'] as $name=>$role)
            add('users',['name'=>$name,'role'=>$role,'email'=>strtolower($name).'@example.test','password'=>$hash,'joined'=>1]);

        $owner=static function(string $base) use($password): TestClient {
            $client=new TestClient($base,false);
            $client->request('?p=login');
            $client->action('login',['email'=>'owner@example.test','password'=>$password]);
            $locked=$client->request('?p=admin');
            check(str_contains($locked,'admin-unlock') && !str_contains($locked,'php-safety'),'owner must unlock before seeing capabilities');
            $client->unlockAdmin($password);
            return $client;
        };
        $panel=static function(string $page): string {
            check(preg_match('~<section id="php-safety"[^>]*>.*?</section>~s',$page,$match)===1,'PHP diagnostics section exists');
            return $match[0];
        };
        $queues=adminNoticeQueues();
        withServer($site,static function(string $base) use($password,$owner,$panel): void {
            foreach (['','helper','reader'] as $user) {
                $client=new TestClient($base,false);
                if ($user!=='') {
                    $client->request('?p=login');
                    $client->action('login',['email'=>$user.'@example.test','password'=>$password]);
                }
                foreach ([$client->request(),$client->request('?p=admin',null,403),$client->request('?p=security-review',null,403)] as $page)
                    check(!str_contains($page,'php-safety') && !str_contains($page,'PHP capabilities'),'no diagnostic information for guests, members or moderators');
            }
            $adminClient=$owner($base);
            $overview=$adminClient->request('?p=admin');
            $info=$panel($overview);
            check(str_contains($info,'All capability checks (11)') && str_contains($info,'cli-server') &&
                substr_count($info,'<dt class="grow">')===11,'all capabilities have a result in the serving worker');
            check($panel($adminClient->request('?p=security-review'))===$info,'overview and security review use the same findings');
            check(str_contains($info,'PHP-SAFETY.md') && !str_contains($info,PHP_BINARY) && !str_contains($info,__DIR__)
                && !str_contains($info,'phpinfo()'),'operator guidance without configuration dump or file paths');
            $review=!str_contains($info,'None of the checked capabilities');
            check(str_contains($adminClient->request(),'?p=admin#php-safety')===$review,'header review links only to active findings');
            check(str_contains($overview,'No outstanding items.') && !str_contains($overview,'?p=admin#admin-notices'),
                'the live alert leaves review counts untouched');
            $adminClient->action('admin-lock');
            check(!str_contains($adminClient->request(),'php-safety'),'locking removes the PHP badge');
        });
        check(adminNoticeQueues()===$queues,'viewing a warning never creates a digest entry');

        // Only the disposable loopback server reads this extra ini. Preserve the
        // original scan path and existing restrictions. The parent CLI still
        // needs proc_open for the test runner and has no settings changed.
        $deny=['exec','system','shell_exec','passthru','popen','proc_open','pcntl_exec','pcntl_fork','expect_popen','dl','cx_private_marker'];
        $previous=preg_split('/[,\s]+/',(string)ini_get('disable_functions'),-1,PREG_SPLIT_NO_EMPTY);
        foreach ($previous as $name) if (preg_match('/^[a-z0-9_]+$/iD',$name)) $deny[]=$name;
        $ini="disable_functions=".implode(',',array_unique($deny))."\nenable_dl=0\nffi.enable=0\n";
        ensure(file_put_contents($site.'/scan/zz-cx-review.ini',$ini)===strlen($ini),'Cannot write temporary PHP test policy.');
        putenv('PHP_INI_SCAN_DIR='.(string)$restore['PHP_INI_SCAN_DIR'].PATH_SEPARATOR.$site.'/scan');
        withServer($site,static function(string $base) use($owner,$panel): void {
            $client=$owner($base);
            $overview=$client->request('?p=admin');
            $info=$panel($overview);
            check(str_contains($info,'None of the checked capabilities') && !str_contains($overview,'?p=admin#php-safety'),
                'disabled web functions remove the badge independently of the running CLI settings');
            check(!str_contains($info,'cx_private_marker') && !str_contains($info,'<code>proc_open</code>'),
                'no ini values or disabled process capabilities exposed');
            check(str_contains($info,'<dt class="grow">proc_open</dt><dd>Disabled by PHP</dd>') &&
                substr_count($info,'<dd>Disabled by PHP</dd>')>=10,'explicitly disabled functions remain visible with their status');
            check(str_contains($info,'does not establish compromise, security or compliance'),'empty results make no security assurance');
        });
    } finally {
        $db=$priorDb;
        $admin=$priorAdmin;
        foreach ($restore as $key=>$value) putenv($value===false?$key:$key.'='.$value);
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    phpSafetyTests(sys_get_temp_dir());
    echo "PASS $checks PHP capability checks.\n";
}
