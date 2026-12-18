<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function registrationTests(string $dir): void {
    global $checks;
    // Run in a separate process so that actual session rotations have a clean output buffer.
    $process=proc_open([PHP_BINARY,'-d','error_reporting=-1',__FILE__,$dir],[1=>['pipe','w'],2=>['redirect',1]],$pipes,__DIR__,null,['bypass_shell'=>true]);
    $out=stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    check(proc_close($process)===0 && preg_match('/^PASS (\d+) registration checks\.$/D',trim($out),$m)===1,
        'Registration subprocess. Run php RegistrationTests.php for diagnostics.');
    $checks+=(int)$m[1];
    echo "Registration and anti-spam workflows passed.\n";
}

function confirmFixture(): void {
    global $db,$loopback;
    $loopback=false;
    $db=connect(true);
    configure('registration','open');
    check(activationMode()==='review','production defaults to manual approval');
    configure('activation','email');
    $pw=bin2hex(random_bytes(18));
    $email='reader@example.test';
    $_POST=['name'=>'Reader'];
    foreach (['"Reader, Guest"@example.test',"reader@example.test\r\n",'a@example.test,b@example.test'] as $invalid)
        rejects(fn()=>registerMember($invalid,$pw,fn()=>true),'one valid email');
    check(!value('SELECT count(*) FROM registration_requests'),'invalid recipients never enter the queue');
    rejects(fn()=>registerMember($email,$pw,fn()=>false),'Could not send confirmation');
    check(!value('SELECT count(*) FROM registration_requests'),'mail failure rolls back request');
    $received=[];
    $delivery=static function($to,$code) use (&$received) {$received[$to]=$code;return true;};
    $target=registerMember($email,$pw,$delivery);
    check($target==='?p=confirm' && empty($_SESSION['uid']),'code required');
    $code=$received[$email];
    $row=one('SELECT * FROM registration_requests');
    check(password_verify($code,$row['digest']) && $code!==$row['digest'],'mail code hashed');
    check(password_verify($pw,$row['password']) && $pw!==$row['password'],'pending password hashed');
    $original=$_SESSION['activation'];
    $_SESSION['activation']['binding']='mismatch';
    $_POST=['code'=>$code];
    rejects(fn()=>confirmSignup(),'expired');
    $_SESSION['activation']=$original;
    $_POST=['code'=>'wrong'];
    for ($i=0;$i<5;$i++) rejects(fn()=>confirmSignup(),'Code not accepted');
    $_POST=['code'=>$code];
    rejects(fn()=>confirmSignup(),'expired');
    check(!value('SELECT count(*) FROM users'),'attempt limits prevent activation');
    $_POST=['name'=>'Reader'];
    registerMember($email,$pw,$delivery);
    $pending=$_SESSION['activation'];
    $_POST=['code'=>$received[$email]];
    configure('registration','closed');
    rejects(fn()=>confirmSignup(),'expired');
    configure('registration','open');
    confirmSignup();
    check(!empty($_SESSION['uid']) && !value('SELECT count(*) FROM registration_requests'),'confirmed once');
    sessionFor(null);
    $_SESSION['activation']=$pending;
    rejects(fn()=>confirmSignup(),'expired');
    check(value('SELECT count(*) FROM users')===1,'one confirmed account');
    $db=null;
}

// Decode the key printed by the enrollment form, as an authenticator would.
function setupSeed(string $key): string {
    $bits='';
    foreach (str_split($key) as $char) $bits.=sprintf('%05b',strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567',$char));
    return implode('',array_map(static fn($part)=>chr(bindec($part)),str_split($bits,8)));
}

function registrationWeb(string $dir): void {
    global $db;
    $pw=bin2hex(random_bytes(18));
    putenv('CX_PASSWORD='.$pw);
    putenv('CX_DATA='.$dir.'/site');
    putenv('CX_CAPTCHA_MODE=off');
    putenv('CX_HTTPS');
    if (!is_file(__DIR__.'/public/index.php')) child(['build']);
    ensure(mkdir($dir.'/site',0700),'Cannot initialize the isolated registration database.');
    $db=connect(true);
    add('users',['name'=>'Admin','email'=>'admin@example.test','password'=>passwordFor($pw),'role'=>'admin','joined'=>1]);
    configure('registration','open');
    $missing=add('users',['name'=>'Missing address','joined'=>1,'listed'=>0]);
    add('legacy',['kind'=>'members','local_id'=>$missing,'source_id'=>500,'original'=>'{}']);
    putenv('CX_VERIFIED_EMAIL=recovered@example.test');
    child(['recover-email',(string)$missing]);
    putenv('CX_VERIFIED_EMAIL');
    child(['password',(string)$missing]);
    withServer($dir,function($base) use ($pw) {
        $restored=new TestClient($base);
        $restored->request('?p=login');
        $restored->action('login',['email'=>'recovered@example.test','password'=>$pw]);
        $restored->request('?p=settings');
        $owner=new TestClient($base);
        $owner->request('?p=login');
        $owner->action('login',['email'=>'admin@example.test','password'=>$pw]);
        $owner->request('?p=guard');
        $config=['activation'=>'review','spam'=>'on','blocked_domains'=>'mail.example.test','blocked_links'=>'ads.example.test','first_links'=>1];
        $owner->action('guard',$config);
        check(setting('activation')==='review','admin enabled review');
        $owner->action('board',['name'=>'General','kind'=>'discussions','icon'=>'help','access'=>'public']);
        $reader=new TestClient($base);
        $data=['name'=>'Reader','email'=>'reader@example.test','password'=>$pw];
        check(str_contains($reader->request('?p=register'),'contact_site'),'trap field present');
        $reader->action('register',['contact_site'=>'autofill']+$data,422);
        $reader->action('register',['email'=>'a@sub.mail.example.test']+$data,422);
        $reader->action('register',['password'=>'123456789012345']+$data,422);
        $reader->action('register',['name'=>'example.com']+$data,422);
        $reader->action('register',$data);
        $reader->request('?p=settings',null,403);
        $reader->request('?p=login');
        $reader->action('login',$data,403);
        $reader->request('?p=guard',null,403);
        $application=value('SELECT id FROM registration_requests');
        $page=$owner->request('?p=guard');
        check($application && str_contains($page,'reader@example.test'),'application is pending');
        check(preg_match('/name="review_key" value="([0-9a-f]{64})"/',$page,$matches)===1,'application-specific review key');
        $decision=['id'=>$application,'review_key'=>$matches[1]];
        $owner->action('approve-signup',['id'=>$application],409);
        $owner->action('approve-signup',$decision);
        $owner->action('approve-signup',$decision,404);
        $reader->action('register',['name'=>'Next reader','email'=>'next@example.test']+$data);
        $next=one('SELECT id,digest FROM registration_requests');
        $overview=$owner->request('?p=guard');
        check(preg_match('/name="review_key" value="([0-9a-f]{64})"/',$overview,$latest)===1 && !str_contains($overview,$next['digest']),'raw decision nonce remains private');
        check($next['id']===$application && $latest[1]!==$decision['review_key'],'new applicant with a reused numeric ID');
        $owner->action('approve-signup',$decision,409);
        $owner->action('reject-signup',$decision,409);
        check(value('SELECT count(*) FROM registration_requests')===1 && !value("SELECT 1 FROM users WHERE name='Next reader'"),'stale decisions leave new application pending');
        $owner->action('reject-signup',['id'=>$next['id'],'review_key'=>$latest[1]]);
        check(!value('SELECT count(*) FROM registration_requests'),'current decline succeeds');
        // An application queued before per-request keys were introduced still works.
        $legacy=add('registration_requests',['name'=>'Older applicant','email'=>'pending@example.test','password'=>passwordFor($pw),
            'method'=>'review','created'=>time(),'expires'=>time()+1000]);
        check(preg_match('/name="review_key" value="([0-9a-f]{64})"/',$owner->request('?p=guard'),$old)===1,'legacy decision binding');
        $owner->action('reject-signup',['id'=>$legacy,'review_key'=>$old[1]]);
        $reader->action('login',$data);
        $reader->request('?p=settings');
        $reader->action('guard',$config,403);
        $reader->action('approve-signup',['id'=>1],403);
        $post=['title'=>'Welcome','board'=>1];
        foreach (['https://one.test https://two.test','https://sale.ads.example.test','https://one.test '.str_repeat('x',42)] as $junk)
            $reader->action('create',['body'=>$junk]+$post,422);
        $reader->action('profile',['bio'=>'www.ads.example.test'],422);
        check(!value('SELECT count(*) FROM posts'),'refusals save no posts');
        $text='This is an original message from a new member.';
        $reader->action('create',['body'=>$text]+$post);
        $reader->action('reply',['id'=>1,'body'=>strtoupper($text)],422);
        check(value('SELECT count(*) FROM posts')===1 && value('SELECT count(*) FROM guard_events')===8,'rate and content checks');
        check(!str_contains(json_encode(rows('SELECT * FROM guard_events')),'example.test'),'minimal refusal log');
        $reader->action('two-step-start',['current'=>$pw]);
        check(preg_match('~<code>([A-Z2-7]{32})</code>~',$reader->request('?p=settings'),$m)===1,'enrollment form');
        $reader->action('two-step-enable',['code'=>TwoStep::code(setupSeed($m[1]),intdiv(time(),30))]);
        $html=$reader->request('?p=settings');
        check(preg_match_all('/[A-F0-9]{8}(?:-[A-F0-9]{8}){3}/',$html,$codes)===10,'recovery codes');
        check(!str_contains($reader->request('?p=settings'),$codes[0][0]),'codes only shown once');
        $reader->action('logout');
        $reader->request('?p=login');
        $reader->action('login',$data+['reply'=>1,'page'=>2]);
        check($reader->location==='?p=second','sign-in challenge');
        $reader->request('?p=settings',null,403);
        $reader->request('?p=second');
        $reader->action('second',['code'=>'wrong'],403);
        $reader->action('second',['code'=>$codes[0][0]]);
        check($reader->location==='?p=topic&id=1&page=2#reply','challenge keeps reply destination');
        $reader->request('?p=settings');
        $reader->action('two-step-disable',['current'=>$pw,'code'=>$codes[0][0]],403);
        $reader->action('two-step-disable',['current'=>$pw,'code'=>$codes[0][1]]);
        check(!value('SELECT count(*) FROM two_step'),'two-step can be disabled');
        $reader->request('?p=settings');
        $reader->action('logout');
        $reader->request('?p=login');
        $reader->action('login',$data);
        check($reader->location==='','regular sign-in after disable');
        $reader->request('?p=settings');
    });
    $db=null;
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    require_once __DIR__.'/Actions.php';
    require_once __DIR__.'/Accounts.php';
    $folder=($argv[1]??sys_get_temp_dir()).'/cx-guard-'.bin2hex(random_bytes(10));
    ensure(mkdir($folder,0700),'Cannot create test site.');
    try {
        putenv('CX_DATA='.$folder);
        session_save_path($folder);
        session_start();
        confirmFixture();
        session_destroy();
        registrationWeb($folder);
        echo "PASS $checks registration checks.\n";
    } finally {
        if (session_status()===PHP_SESSION_ACTIVE) session_destroy();
        $db=null;
        clearTestDir($folder);
    }
}
