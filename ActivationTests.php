<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }

// Isolate session rotation and disable PHP's real mail function before loading
// the application. All mail in this fixture stays in memory.
function activationTests(string $dir): void {
    global $checks;
    $proc=proc_open([PHP_BINARY,'-d','disable_functions=mail','-d','error_reporting=-1',__FILE__,'--fixture',$dir],
        [1=>['pipe','w'],2=>['redirect',1]],$pipes,__DIR__,null,['bypass_shell'=>true]);
    ensure(is_resource($proc),'Cannot start activation checks.');
    $result=stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    check(proc_close($proc)===0 && preg_match('/^PASS (\d+) activation checks\.$/D',trim($result),$match)===1,
        'Activation subprocess failed. '.$result);
    $checks+=(int)$match[1];
    echo "Imported account activation checks passed.\n";
}

function importedEmailRecoveryTests(): void {
    $fixture=static function(string $name,array $properties=[],bool $imported=true): int {
        $id=add('users',$properties+['name'=>$name,'listed'=>0,'joined'=>1]);
        if ($imported) add('legacy',['kind'=>'members','local_id'=>$id,'source_id'=>$id,'original'=>'{}']);
        return $id;
    };
    $password=bin2hex(random_bytes(16));
    $missing=$fixture('No address',['password'=>passwordFor($password)]);
    $unassigned=$fixture('Unassigned address');
    $address='updated@example.test';
    foreach ([
        $fixture('Local user',[],false),$fixture('Moderator without address',['role'=>'moderator']),
        $fixture('Blocked user',['blocked'=>1]),$fixture('Has address',['email'=>'existing@example.test'])
    ] as $id) rejects(fn()=>recoverImportedEmail($id,$address),'unblocked imported member');
    $protected=$fixture('Two-step member');
    add('two_step',['user'=>$protected,'secret'=>'placeholder']);
    rejects(fn()=>recoverImportedEmail($protected,$address),'unblocked imported member');
    rejects(fn()=>operatorPassword($unassigned,$password),'usable login email');
    check(value('SELECT password FROM users WHERE id=?',[$unassigned])===null,'no password-only activation when email is missing');
    rejects(fn()=>recoverImportedEmail($missing,'"Two, addresses"@example.test'),'verified email');
    rejects(fn()=>recoverImportedEmail($missing,'EXISTING@example.test'),'another account');
    add('registration_requests',['name'=>'Pending','email'=>'pending@example.test','password'=>passwordFor($password),
        'method'=>'review','created'=>time(),'expires'=>time()+300]);
    rejects(fn()=>recoverImportedEmail($missing,'pending@example.test'),'another account');
    query("UPDATE legacy SET original=? WHERE kind='members' AND local_id=?",[json_encode(['email'=>'retained@example.test']),$unassigned]);
    rejects(fn()=>recoverImportedEmail($missing,'retained@example.test'),'another account');
    add('activation_requests',['ticket'=>'old','user'=>$missing,'version'=>1,'address_hash'=>'old','expires'=>time()+60]);
    recoverImportedEmail($missing,strtoupper($address));
    $m=one('SELECT * FROM users WHERE id=?',[$missing]);
    check($m['password']===null && $m['email']===$address && $m['version']===2 && !$m['listed'] && $m['role']==='member','verified correction invalidates old sessions and password without other changes');
    check(!value('SELECT 1 FROM activation_requests WHERE user=?',[$missing]),'stale requests revoked');
    check(value("SELECT original FROM legacy WHERE kind='members' AND local_id=?",[$missing])==='{}','original source preserved');
    rejects(fn()=>recoverImportedEmail($missing,'replaced@example.test'),'unblocked imported member');
    operatorPassword($missing,$password);
    $m=one('SELECT * FROM users WHERE id=?',[$missing]);
    check($m['version']===3 && password_verify($password,$m['password']),'verified account can receive a new password');
    $events=rows('SELECT event FROM audit WHERE actor IS NULL');
    check(count($events)===2 && !str_contains(json_encode($events),'@') && !str_contains(json_encode($events),$password),'operator audit omits private inputs');
}

function activationTestFixture(): void {
    global $db,$me,$mailbox;
    $me=null;
    $mailbox=[];
    putenv('CX_IMPORT_ACTIVATION');
    putenv('CX_MAIL_FROM');
    putenv('CX_ACTIVATION_REVIEW_GROUPS');
    $_SESSION['csrf']=bin2hex(random_bytes(32));
    $request=static function(string $email): string {
        static $address=0;
        $_SERVER['REMOTE_ADDR']='192.0.2.'.(++$address);
        $_POST=['email'=>$email];
        return activationAction('activate');
    };
    $confirm=static function(string $code,string $password): string {
        $_POST=['code'=>$code,'password'=>$password];
        return activationAction('activate-confirm');
    };
    $page=static function(string $route): string {
        ob_start();
        try {activationPage($route);return ob_get_contents();}
        finally {ob_end_clean();}
    };
    $seed=static function(string $name,array $user=[],array $source=[],bool $imported=true): int {
        $email=$name.'@example.test';
        $id=add('users',$user+['name'=>$name,'email'=>$email,'listed'=>0,'joined'=>1]);
        if ($imported) add('legacy',['kind'=>'members','local_id'=>$id,'source_id'=>$id,
            'original'=>json_encode($source+['email'=>$email],JSON_THROW_ON_ERROR)]);
        return $id;
    };
    $password=bin2hex(random_bytes(16));
    $hash=passwordFor($password);
    $owner=$seed('original',[],['email'=>' Original@Example.Test ']);
    $seed('blocked',['blocked'=>1]);
    $seed('admin',['role'=>'admin']);
    $seed('moderator',['role'=>'moderator']);
    $seed('source-admin',[],['isAdmin'=>true]);
    $seed('source-blocked',[],['banned'=>true]);
    $seed('active',['password'=>$hash]);
    $seed('local',[],[],false);
    $seed('duplicate');
    $seed('duplicate-copy',['email'=>null],['email'=>"\tDuplicate@example.test "]);
    $seed('changed',[],['email'=>'old@example.test']);
    $team=add('teams',['name'=>'Super Moderators']);
    add('membership',['user'=>$seed('staff-group'),'team'=>$team]);
    $custom=add('teams',['name'=>'Private committee']);
    add('membership',['user'=>$seed('manual-review'),'team'=>$custom]);
    $privileged=add('teams',['name'=>'Local committee']);
    add('legacy',['kind'=>'groups','source_id'=>'450','local_id'=>$privileged,
        'original'=>json_encode(['id'=>450,'original'=>['g_access_cp'=>'1']])]);
    add('membership',['user'=>$seed('privileged-group'),'team'=>$privileged]);
    $seed('former-group',[],['secondaryGroups'=>[450]]);
    $seed('api-group',[],['primaryGroup'=>['id'=>321,'isAdmin'=>true]]);
    $ordinary=add('teams',['name'=>'Community members']);
    add('legacy',['kind'=>'groups','source_id'=>'451','local_id'=>$ordinary,
        'original'=>json_encode(['id'=>451,'original'=>['g_access_cp'=>'0']])]);
    add('membership',['user'=>$owner,'team'=>$ordinary]);
    add('two_step',['user'=>$seed('protected'),'secret'=>'fixture']);
    $db=connect();
    check(value('PRAGMA user_version')>=5 && value('SELECT COUNT(*) FROM activation_requests')===0,'activation schema is reusable');
    check(!importedActivationEnabled(),'import activation disabled by default');
    rejects(fn()=>$request('original@example.test'),'unavailable');
    rejects(fn()=>$page('activate'),'unavailable');
    rejects(fn()=>processActivationMail(),'disabled');
    putenv('CX_IMPORT_ACTIVATION=1');
    check(!importedActivationEnabled(),'mail sender required');
    putenv('CX_MAIL_FROM=invalid');
    check(!importedActivationEnabled(),'bad sender disables mail');
    putenv('CX_MAIL_FROM="Two, names"@example.test');
    rejects(fn()=>siteSender(),'unavailable');
    putenv('CX_MAIL_FROM=sender@example.test');
    rejects(fn()=>sendSignupCode('"Two, names"@example.test','unused'),'one valid email');
    check(siteSender()==='sender@example.test' && !$mailbox,'signup sender and recipient use single mailboxes');
    putenv('CX_IMPORT_ACTIVATION=true');
    check(!importedActivationEnabled(),'only explicit opt-in enables activation');
    putenv('CX_IMPORT_ACTIVATION=1');
    foreach (['not-a-group','999999','0'] as $invalid) {
        putenv('CX_ACTIVATION_REVIEW_GROUPS='.$invalid);
        check(!importedActivationEnabled(),'invalid manual review group configuration fails closed');
    }
    putenv('CX_ACTIVATION_REVIEW_GROUPS='.$custom);
    check(importedActivationEnabled(),'configured activation available');
    $previousProfile=getenv('CX_SECURITY_PROFILE');
    try {
        foreach (['restricted','unknown'] as $profile) {
            putenv('CX_SECURITY_PROFILE='.$profile);
            check(!importedActivationEnabled(),'activation stops under a restricted or unknown profile');
            rejects(fn()=>processActivationMail(),'disabled');
        }
    } finally {
        putenv($previousProfile===false?'CX_SECURITY_PROFILE':'CX_SECURITY_PROFILE='.$previousProfile);
    }
    $me=['id'=>1];
    rejects(fn()=>$request('original@example.test'),'unavailable');
    rejects(fn()=>$page('activate'),'unavailable');
    $me=null;
    rejects(fn()=>$page('activate-confirm'),'Request an activation code first');
    $form=$page('activate');
    check(str_contains($form,'name="csrf"') && str_contains($form,'name="email"') && !str_contains($form,'name="password"'),'request uses CSRF and email only');

    $next=$request('ORIGINAL@example.test');
    $ticket=$_SESSION['import_activation'];
    $ui=$page('activate-confirm');
    check($next==='?p=activate-confirm' && strlen($ticket)===64,'opaque browser-bound request');
    check(str_contains($ui,'one-time-code') && str_contains($ui,'new-password') && !str_contains($ui,$ticket),'code form excludes ticket');
    foreach (['blocked','admin','moderator','source-admin','source-blocked','active','local','duplicate','changed','staff-group',
        'manual-review','privileged-group','former-group','api-group','protected','absent'] as $name) {
        check($request($name.'@example.test')===$next && $page('activate-confirm')===$ui,'same response for '.$name);
    }
    check($request('invalid')===$next && $request("one@example.test\r\ntwo@example.test")===$next,'invalid addresses share the generic response');
    check(!$mailbox,'HTTP logic only queues delivery');
    $queued=json_encode(rows('SELECT * FROM activation_requests'));
    check(!str_contains($queued,'@example.test') && !str_contains($queued,$ticket),'no submitted address or raw ticket stored in queue');
    check(processActivationMail()===1 && count($mailbox)===1,'only one unique eligible imported member mailed');
    [$recipient,$subject,$message,$headers]=$mailbox[0];
    check($recipient==='original@example.test' && $headers===['From'=>'sender@example.test'],'recipient and sender come from trusted records');
    check((bool)preg_match('/\b(\d{10})\b/',$message,$matches),'activation email contains a ten-digit code');
    $code=$matches[1];
    $job=one('SELECT * FROM activation_requests');
    check($job['user']===$owner && password_verify($code,$job['digest']) && $job['expires']<=time()+900,'one-way digest and time limit');
    check(processActivationMail()===0 && count($mailbox)===1,'worker retries cannot resend a code');
    rejects(fn()=>$confirm($code,$password),'Invalid or expired');
    check(value('SELECT attempts FROM activation_requests')===0,'another browser cannot guess against this ticket');
    $_SESSION['import_activation']=$ticket;
    rejects(fn()=>$confirm($code,'too short'),'at least 15');
    check(value('SELECT password FROM users WHERE id=?',[$owner])===null,'password policy enforced before assignment');
    $wrong=$code==='0000000000'?'0000000001':'0000000000';
    rejects(fn()=>$confirm($wrong,$password),'Invalid or expired');
    $session=session_id();
    $csrf=$_SESSION['csrf'];
    check($confirm($code,$password)==='?p=login','activation requires ordinary sign-in');
    check(session_id()!==$session && $_SESSION['csrf']!==$csrf && !isset($_SESSION['uid'],$_SESSION['import_activation']),'activation rotates the guest session');
    $member=one('SELECT * FROM users WHERE id=?',[$owner]);
    check(password_verify($password,$member['password']) && $member['version']===2 && !$member['listed'] && $member['role']==='member','password assigned without changing listing or role');
    check(!value('SELECT COUNT(*) FROM activation_requests'),'all live tickets removed on success');
    $audit=value('SELECT event FROM audit WHERE actor=?',[$owner]);
    check($audit && !str_contains($audit,$code) && !str_contains($audit,$password) && !str_contains($audit,'@'),'audit excludes secrets and address');
    $_SESSION['import_activation']=$ticket;
    rejects(fn()=>$confirm($code,$password),'Invalid or expired');
    $request('original@example.test');
    check(processActivationMail()===0,'activation cannot replace an existing password');

    $issue=static function(string $name) use ($request): string {
        $request($name.'@example.test');
        $out='';
        $count=processActivationMail(static function(string $to,string $code) use (&$out) {
            $out=$code;return true;
        });
        check($count===1 && strlen($out)===10,'fixture code issued for '.$name);
        return $out;
    };
    $seed('attempts');
    $code=$issue('attempts');
    $wrong=$code==='0000000000'?'0000000001':'0000000000';
    for ($i=0;$i<5;$i++) rejects(fn()=>$confirm($wrong,$password),'Invalid or expired');
    rejects(fn()=>$confirm($code,$password),'Invalid or expired');
    check(value('SELECT attempts FROM activation_requests')===5,'failed attempts committed and capped');
    $seed('expiry');
    $code=$issue('expiry');
    query('UPDATE activation_requests SET expires=?',[time()-1]);
    rejects(fn()=>$confirm($code,$password),'Invalid or expired');
    check(processActivationMail()===0 && !value('SELECT COUNT(*) FROM activation_requests'),'expired requests purged');

    foreach (['blocked=1',"role='moderator'","email='replacement@example.test'",'version=version+1'] as $n=>$assignment) {
        $id=$seed('modified'.$n);
        $code=$issue('modified'.$n);
        query('UPDATE users SET '.$assignment.' WHERE id=?',[$id]);
        rejects(fn()=>$confirm($code,$password),'Invalid or expired');
        check(value('SELECT password FROM users WHERE id=?',[$id])===null,'eligibility checked again after account change '.$n);
    }
    $id=$seed('review');
    $request('review@example.test');
    query('UPDATE users SET blocked=1 WHERE id=?',[$id]);
    check(processActivationMail()===0,'eligibility checked after queueing');
    $later=$seed('moved');
    $pending=$issue('moved');
    add('membership',['user'=>$later,'team'=>$custom]);
    rejects(fn()=>$confirm($pending,$password),'Invalid or expired');
    check(value('SELECT password FROM users WHERE id=?',[$later])===null,'adding a protected group invalidates the pending claim');
    $seed('delivery');
    $request('delivery@example.test');
    rejects(fn()=>processActivationMail(fn()=>throw new RuntimeException('transport internals')),'mail delivery failed');
    check(!value("SELECT 1 FROM activation_requests JOIN users ON users.id=activation_requests.user WHERE name='delivery'"),'failure leaves no usable code');

    $seed('limited');
    for ($n=0;$n<4;$n++) check($request('limited@example.test')===$next,'unchanged response at email rate limit');
    check(processActivationMail(fn()=>true)===3,'three deliveries per address per hour');
    $_SERVER['REMOTE_ADDR']='192.0.2.250';
    $_POST=['email'=>'unknown@example.test'];
    for ($n=0;$n<8;$n++) activationAction('activate');
    rejects(fn()=>activationAction('activate'),'Too many attempts');
    putenv('CX_IMPORT_ACTIVATION');
    rejects(fn()=>$confirm($code,$password),'unavailable');
    rejects(fn()=>processActivationMail(),'disabled');
    check(count($mailbox)===1,'no unintended mail deliveries');
    importedEmailRecoveryTests();
    verifyDatabase();
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    if (($argv[1]??'')!=='--fixture') {
        activationTests(sys_get_temp_dir());
        echo "PASS $checks assertions.\n";
        exit;
    }
    ensure(!function_exists('mail'),'The fixture must run with PHP mail disabled.');
    putenv('CX_MAIL_TRANSPORT=php');
    if (!function_exists('mail')) {
        function mail(...$args): bool {
            $GLOBALS['mailbox'][]=$args;
            return true;
        }
    }
    require_once __DIR__.'/Actions.php';
    require_once __DIR__.'/Views.php';
    require_once __DIR__.'/Accounts.php';
    require_once __DIR__.'/AccountActivation.php';
    $folder=$argv[2].'/cx-activation-'.bin2hex(random_bytes(10));
    ensure(mkdir($folder,0700),'Cannot create activation fixture.');
    try {
        putenv('CX_DATA='.$folder);
        $db=connect(true);
        session_save_path($folder);
        ensure(session_start(),'Cannot open activation test session.');
        activationTestFixture();
        echo "PASS $checks activation checks.\n";
    } finally {
        if (session_status()===PHP_SESSION_ACTIVE) session_destroy();
        $db=null;
        clearTestDir($folder);
    }
}
