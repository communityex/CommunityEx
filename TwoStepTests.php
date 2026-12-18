<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }

// Run in a fresh process so PHP can rotate real sessions before headers are
// sent, even when the main test runner has already printed its other results.
function twoStepTests(string $dir): void {
    global $checks;
    $child=proc_open([PHP_BINARY,'-d','error_reporting=-1',__FILE__,$dir],
        [1=>['pipe','w'],2=>['redirect',1]],$pipes,__DIR__,null,['bypass_shell'=>true]);
    ensure(is_resource($child),'Cannot run authenticator tests.');
    $out=stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    check(proc_close($child)===0 && preg_match('/^PASS ([0-9]+) two-step checks\.$/D',trim($out),$m)===1,
        'Two-step subprocess. Run php TwoStepTests.php for diagnostics.');
    $checks+=(int)$m[1];
    echo "Two-step checks passed.\n";
}

function runTwoStepFixture(): void {
    global $me;
    // RFC 6238 Appendix B. Use the low six digits of the SHA-1 examples.
    $sample='12345678901234567890';
    check(TwoStep::base32($sample)==='GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ','manual setup encoding');
    foreach ([59=>'287082',1111111109=>'081804',1111111111=>'050471',1234567890=>'005924',2000000000=>'279037',20000000000=>'353130'] as $time=>$expected)
        check(TwoStep::code($sample,intdiv($time,30))===$expected,"RFC 6238 at $time");

    $password=bin2hex(random_bytes(18));
    $hash=passwordFor($password);
    foreach (['member','admin'] as $role) add('users',['name'=>ucfirst($role),'password'=>$hash,'role'=>$role,'joined'=>time()]);
    $post=static function(string $action,array $fields=[]): string {
        $_POST=$fields;
        return atomic(fn()=>twoStepChange('two-step-'.$action));
    };
    $render=static function(): string {
        ob_start();
        try {twoStepSettings();return ob_get_contents();}
        finally {ob_end_clean();}
    };
    $verify=static fn(int $id,string $code)=>atomic(fn()=>verifySecondFactor($id,$code));
    $key=dataDir().'/two-step.key';
    $me=one('SELECT * FROM users WHERE id=1');
    sessionFor($me);
    check(str_contains($render(),'two-step-start') && !file_exists($key),'two-step inactive by default');
    rejects(fn()=>$post('start',['current'=>'incorrect']),'Current password');
    check(!file_exists($key) && !isset($_SESSION['two_step_setup']),'setup requires password');
    $post('start',['current'=>$password]);
    check(filesize($key)===32,'independent private key');
    if (PHP_OS_FAMILY!=='Windows') check((fileperms($key)&0077)===0,'owner-only key file');
    $post('finish');
    rejects(fn()=>$post('enable',['code'=>'123456']),'expired');
    $post('start',['current'=>$password]);
    $_SESSION['two_step_setup']['expires']=time()-1;
    rejects(fn()=>$post('enable',['code'=>'123456']),'expired');
    check(!value('SELECT count(*) FROM two_step'),'expired enrollment creates no factor');

    foreach ([1,2] as $uid) {
        $me=one('SELECT * FROM users WHERE id=?',[$uid]);
        sessionFor($me);
        $sid=session_id();
        $result=$post('start',['current'=>$password]);
        $seed=TwoStep::pending('two_step_setup',$uid,1);
        check(strlen($seed)===20 && str_contains($render(),TwoStep::base32($seed)),'manual 160-bit key visible during setup');
        check(!str_contains(serialize($_SESSION),$seed) && $result==='?p=settings#two-step','encrypted pending setup and safe redirect');
        rejects(fn()=>$post('enable',['code'=>'invalid']),'six-digit');
        $code=TwoStep::code($seed,intdiv(time(),30));
        $result=$post('enable',['code'=>$code]);
        check($result==='?p=settings#two-step' && !isset($_SESSION['two_step_setup']),'enrollment consumed');
        check(session_id()!==$sid && $_SESSION['version']===2 && value('SELECT version FROM users WHERE id=?',[$uid])===2,'enable rotates sign-ins');
        check(!$verify($uid,$code) && !$verify($uid,'12345'),'reject enrollment code replay and malformed codes');
        $box=value('SELECT secret FROM two_step WHERE user=?',[$uid]);
        check(TwoStep::open($uid,'seed',$box)===$seed && !str_contains($box,TwoStep::base32($seed)),'encrypted seed roundtrip');
        rejects(fn()=>TwoStep::open(3-$uid,'seed',$box),'storage');
        rejects(fn()=>TwoStep::open($uid,'other',$box),'storage');
        $tampered=$box;
        $tampered[6]=$tampered[6]==='A'?'B':'A';
        rejects(fn()=>TwoStep::open($uid,'seed',$tampered),'storage');
        rejects(fn()=>TwoStep::open($uid,'seed',substr($box,0,12)),'storage');

        $before=serialize($_SESSION);
        $settings=$render();
        preg_match_all('/(?:[0-9A-F]{8}-){3}[0-9A-F]{8}/',$settings,$m);
        $codes=$m[0];
        check(count(array_unique($codes))===10 && !str_contains($before,$codes[0]),'one-time recovery bundle');
        check(!str_contains($render(),$codes[0]) && !isset($_SESSION['two_step_codes']),'recovery codes displayed once');
        check(!str_contains($settings,TwoStep::base32($seed)),'seed hidden after enable');
        $post('finish');
        $digests=array_column(rows('SELECT digest FROM recovery_codes WHERE user=?',[$uid]),'digest');
        check(count($digests)===10 && in_array(TwoStep::recoveryDigest($uid,$codes[0]),$digests,true) && !in_array($codes[0],$digests,true),'only recovery digests stored');
        check(!$verify(3-$uid,$codes[0]) && $verify($uid,strtolower(str_replace('-','',$codes[0]))) && !$verify($uid,$codes[0]),'recovery scoped and single use');
        check(!$verify($uid,'') && !$verify($uid,str_repeat('0',81)),'invalid recovery codes');
        rejects(fn()=>$post('disable',['current'=>'wrong','code'=>$codes[1]]),'Current password');
        rejects(fn()=>$post('disable',['current'=>$password,'code'=>$codes[0]]),'fresh authenticator');
        check(value('SELECT count(*) FROM recovery_codes WHERE user=?',[$uid])===9,'denied changes preserve remaining recovery codes');
        // Simulate a later sign-in without sleeping for a wall-clock rollover.
        query('UPDATE two_step SET last_step=-1 WHERE user=?',[$uid]);
        $fresh=TwoStep::code($seed,intdiv(time(),30));
        check($verify($uid,$fresh) && !$verify($uid,$fresh),'authenticator single use');
        $sid=session_id();
        if ($uid===1) {
            $post('disable',['current'=>$password,'code'=>$codes[1]]);
        } else {
            query('UPDATE two_step SET last_step=-1 WHERE user=?',[$uid]);
            $post('disable',['current'=>$password,'code'=>TwoStep::code($seed,intdiv(time(),30))]);
        }
        check(session_id()!==$sid && $_SESSION['version']===3,'disable rotates sign-ins');
        check(!value('SELECT count(*) FROM two_step') && !value('SELECT count(*) FROM recovery_codes'),'disable revokes app and recovery codes');
        check(!$verify($uid,$codes[2]) && !$verify($uid,$fresh),'revoked codes fail');
        $events=implode(' ',array_column(rows('SELECT event FROM audit WHERE actor=?',[$uid]),'event'));
        check(!str_contains($events,$codes[1]) && !str_contains($events,$code) && !str_contains($events,TwoStep::base32($seed)),'no secrets in audit events');
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    require_once __DIR__.'/Actions.php';
    require_once __DIR__.'/Views.php';
    require_once __DIR__.'/TwoStep.php';
    $folder=($argv[1]??sys_get_temp_dir()).'/cx-two-step-'.bin2hex(random_bytes(10));
    ensure(mkdir($folder,0700),'Cannot create isolated test data.');
    try {
        putenv('CX_DATA='.$folder);
        $db=connect(true);
        session_save_path($folder);
        ensure(session_start(),'Unable to open test session.');
        runTwoStepFixture();
        echo "PASS $checks two-step checks.\n";
    } finally {
        if (session_status()===PHP_SESSION_ACTIVE) session_destroy();
        $db=null;
        clearTestDir($folder);
    }
}
