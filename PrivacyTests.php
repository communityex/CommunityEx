<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function privacyTests(string $dir): void {
    global $db;
    require_once __DIR__.'/Privacy.php';
    $previous=$db??null;
    $root=$dir.'/privacy-site';
    ensure(mkdir($root,0700),'Cannot create isolated privacy fixture.');
    $env=[];
    foreach (['CX_DATA'=>$root,'CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null,
        'CX_PRIVACY_CONTACT'=>null] as $key=>$val) {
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
        configure('registration','open');
        configure('mail_from','private-sender@example.test');
        check(privacyNoSaleOrSharing() && privacyShowDirectory(2) && privacyShowStats(2),'protective baseline and visibility helper');
        check(value('SELECT count(*) FROM users u WHERE '.privacyStatsSql('u'))===4,'statistics SQL alias');
        putenv('CX_PRIVACY_CONTACT=https://example.test/contact');
        check(privacyContact()==='https://example.test/contact','explicit public operator contact fallback');
        putenv('CX_PRIVACY_CONTACT');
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
            $public='?p=privacy';
            $admin='?p=privacy-admin';
            $notice=$guest->request($public);
            check(str_contains($notice,'public privacy contact has not been configured') && !str_contains($notice,'owner@example.test')
                && !str_contains($notice,'private-sender@example.test'),'guest fallback never discloses private addresses');
            check(str_contains($guest->request('?p=login'),'Privacy notice at collection') &&
                str_contains($guest->request('?p=register'),'Privacy notice at collection'),'public notice before sign-in and registration');
            foreach (['1','0'] as $signal) {
                $curl=curl_init($base.'/'.$public);
                curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['Sec-GPC: '.$signal],
                    CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_PROXY=>'']);
                $body=curl_exec($curl);
                check(is_string($body) && str_contains($body,'Sale and advertising sharing are off for everyone') &&
                    str_contains($body,'Global Privacy Control detected and honored')===($signal==='1'),
                    'anonymous GPC signal and baseline protection');
            }
            check(!value("SELECT 1 FROM settings WHERE name LIKE '%gpc%'"),'no signal tracking');
            $editor=['revision'=>'0','controller'=>'Example operator','contact'=>'privacy@example.test',
                'categories'=>'Registration records','purposes'=>'Discussion & moderation','retention'=>'Archive schedule',
                'recipients'=>'Service staff','disclosures'=>'Public <text>'];
            foreach ([$guest,$reader,$helper] as $actor) $actor->request($admin,null,403);
            $helper->action('privacy-notice',$editor,403);
            foreach (['owner@test.invalid?x','http://example.test/help','https://person@example.test/','https://example.test/?secret=1','missing'] as $invalid)
                $owner->action('privacy-notice',['contact'=>$invalid]+$editor,422);
            check(setting('privacy_controller')==='','rejected notice leaves prior publication intact');
            $owner->action('privacy-notice',$editor);
            $owner->action('privacy-notice',$editor,409);
            $notice=$guest->request($public);
            check(str_contains($notice,'mailto:privacy@example.test') && str_contains($notice,'Discussion &amp; moderation') &&
                str_contains($notice,'Public &lt;text&gt;') && str_contains($guest->request('?p=login'),'Archive schedule'),
                'escaped contact and disclosures appear before authentication');
            $reader->action('privacy-preferences',['previous'=>'11','listed'=>'on','id'=>3,'sale'=>'1']);
            check(privacyShowDirectory(2) && !privacyShowStats(2) && privacyShowStats(3) && privacyNoSaleOrSharing(),
                'statistics choice independent of directory and scoped to actor');
            $reader->action('privacy-preferences',['previous'=>'11'],409);
            check(!str_contains($guest->request('?p=members&filter=online&q=Reader'),'Reader</b>') &&
                !str_contains($guest->request('?p=member&id=2'),' · Joined '),'private statistics omitted from online and profile views');
            $reader->action('privacy-preferences',['previous'=>'10','public_stats'=>'on']);
            check(!privacyShowDirectory(2) && !privacyShowStats(2) && value('SELECT public_stats FROM users WHERE id=2')===1,
                'unlisted membership overrides public stats while preserving choice');
            $guest->request('?p=member&id=2',null,404);
            $reader->action('privacy-preferences',['previous'=>'01','listed'=>'on','public_stats'=>'on']);
            check(privacyShowDirectory(2) && privacyShowStats(2),'member may restore both choices');

            $reader->action('privacy-request',['kind'=>'unknown'],422);
            foreach (PRIVACY_KINDS as $kind=>$label)
                $reader->action('privacy-request',['kind'=>$kind,'details'=>'Private detail <'.$kind.'>','id'=>3]);
            $reader->action('privacy-request',['kind'=>'access'],409);
            check(value('SELECT count(*) FROM privacy_cases WHERE user=2')===count(PRIVACY_KINDS) &&
                !value('SELECT count(*) FROM privacy_cases WHERE user=3'),'all request categories scoped to current user');
            $case=(int)value("SELECT id FROM privacy_cases WHERE kind='access'");
            $deletion=(int)value("SELECT id FROM privacy_cases WHERE kind='deletion'");
            $casePage=$admin.'&id='.$case;
            check(str_contains($reader->request($public),'Private detail &lt;access&gt;') &&
                !str_contains($visitor->request($public.'&id='.$case),'Private detail'),'case details visible to subject only');
            $review=['id'=>$case,'revision'=>1,'decision'=>'save','due'=>'2001-01-01','notes'=>'Internal-only note','response'=>'Draft result'];
            $reader->request($casePage,null,403);
            $reader->action('privacy-case',$review,403);
            $helper->action('privacy-case',$review,403);
            $owner->action('privacy-case',['due'=>'2025-02-29']+$review,422);
            $owner->action('privacy-case',['decision'=>'complete']+$review,409);
            $owner->action('privacy-case',$review);
            $owner->action('privacy-case',$review,409);
            check(str_contains($owner->request($admin.'&filter=overdue'),'Access my information') &&
                str_contains($owner->request($casePage),'Internal-only note'),'operator review and target date filter');
            $verify=['decision'=>'verify','confirmed'=>'on','revision'=>2,'account_version'=>1]+$review;
            $owner->action('privacy-case',['confirmed'=>'0']+$verify,422);
            $owner->action('privacy-case',$verify);
            check(privacyVerified(privacyFixtureCase($case)) && value('SELECT verified_by FROM privacy_cases WHERE id=?',[$case])===1,
                'verification binds to current account version');
            query('UPDATE users SET version=version+1 WHERE id=2');
            check(!privacyVerified(privacyFixtureCase($case)),'account changes invalidate verification');
            $owner->action('privacy-case',['decision'=>'complete','revision'=>3]+$review,409);
            $owner->action('privacy-case',['revision'=>3]+$verify,409);
            $verify['account_version']=2;
            $owner->action('privacy-case',['revision'=>3]+$verify);
            $hold=['id'=>$case,'decision'=>'hold','revision'=>4,'hold_reason'=>'Internal preservation reason'];
            $owner->action('privacy-case',['hold_reason'=>'']+$hold,422);
            $owner->action('privacy-case',$hold);
            $reader=$login('reader');
            $history=$reader->request($public);
            check(!str_contains($history,'Internal-only') && !str_contains($history,'Draft result') &&
                !str_contains($history,'Internal preservation'),'draft responses, internal notes and hold history stay private');
            check(str_contains($owner->request($admin.'&filter=held'),'Legal hold'),'held queue');
            $owner->action('privacy-case',['id'=>$deletion,'revision'=>1]+$verify);
            $complete=['id'=>$deletion,'revision'=>2,'decision'=>'complete','response'=>'Operator completion record'];
            $owner->action('privacy-case',$complete,409);
            $owner->action('privacy-case',['decision'=>'release','revision'=>5,'current'=>'incorrect']+$hold,403);
            $owner->action('privacy-case',['decision'=>'release','revision'=>5,'current'=>$password]+$hold);
            $owner->action('privacy-case',['response'=>'']+$complete,422);
            $owner->action('privacy-case',$complete);
            check(value('SELECT count(*) FROM privacy_case_holds')===2 &&
                value('SELECT count(*) FROM users')===4 && value("SELECT count(*) FROM privacy_cases WHERE status='completed'")===1,
                'cross-case hold and completion without automatic account deletion');
            check(str_contains($reader->request($public),'Operator completion record') &&
                !str_contains($visitor->request($public),'Operator completion record'),'completion visible only to subject');
            $owner->action('privacy-case',['revision'=>3]+$complete,409);
            $owner->action('privacy-case',['decision'=>'unverify','revision'=>6]+$review);
            check(!privacyVerified(privacyFixtureCase($case)),'administrator may clear verification');
            $owner->action('privacy-case',['decision'=>'decline','revision'=>7,'response'=>'More information required']+$review);
            check(str_contains($owner->request($admin.'&filter=closed'),'Declined') &&
                !value("SELECT count(*) FROM audit WHERE event LIKE '%Internal%' OR event LIKE '%Private detail%'"),
                'closed queue and minimal audit events');
            configure('maintenance','1');
            check(str_contains($guest->request('?p=login'),'mailto:privacy@example.test') &&
                str_contains($guest->request($public),'Archive schedule'),'privacy notice available when other guest pages are closed');
            configure('maintenance','0');
        });
        verifyDatabase();
        echo "Privacy notice, anonymous signals, member choices, rights, verification and hold checks passed.\n";
    } finally {
        $db=$previous;
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

function privacyFixtureCase(int $id): array {
    return one('SELECT c.*,u.version,u.blocked FROM privacy_cases c JOIN users u ON u.id=c.user WHERE c.id=?',[$id]);
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-privacy-'.bin2hex(random_bytes(12));
    ensure(mkdir($dir,0700),'Cannot create isolated privacy fixture.');
    try {privacyTests($dir);echo "PASS $checks assertions.\n";}
    finally {clearTestDir($dir);}
}
