<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

// Documentation address ranges and an injected transport keep these tests
// offline. No operator lists, visitor data or provider downloads are used.
function signupNetworkFixture(string $cidr,?int $timestamp=null,int $records=1): string {
    return json_encode(['cidr'=>$cidr,'sblid'=>'SBL12345','rir'=>'arin'],JSON_THROW_ON_ERROR)."\n".
        json_encode(['type'=>'metadata','timestamp'=>$timestamp??time(),'records'=>$records,
            'copyright'=>'Test','terms'=>'https://www.spamhaus.org/drop/terms/'],JSON_THROW_ON_ERROR)."\n";
}

function signupNetworkRejection(callable $operation,string $label): Problem {
    try {$operation();}
    catch (Problem $e) {check($e->getMessage()!=='',$label);return $e;}
    throw new RuntimeException('FAIL: '.$label);
}

function signupNetworkRefusal(string $peer): void {
    $_SERVER['REMOTE_ADDR']=$peer;
    $_SERVER['HTTP_X_FORWARDED_FOR']='198.51.100.40';
    $_SERVER['HTTP_CF_CONNECTING_IP']='198.51.100.40';
    $address='network-test@example.test';
    $secret=bin2hex(random_bytes(16));
    $_POST=['name'=>'Test Applicant'];
    $before=value('SELECT count(*) FROM guard_events');
    $problem=signupNetworkRejection(static fn()=>registerMember($address,$secret),'listed peer cannot register');
    check($problem->getCode()===422 && $problem->getMessage()===cxText('Registration declined by the site’s sign-up rules.'),
        'refusal message does not identify the network rule');
    // Read from a new connection to distinguish a committed event from one
    // visible only to the transaction rejecting the registration.
    $reader=connect(false,dataDir().'/community.sqlite');
    $events=$reader->query('SELECT * FROM guard_events ORDER BY id')->fetchAll();
    check(count($events)===$before+1 && end($events)['area']==='Registration','one persistent registration event');
    $record=json_encode(end($events),JSON_THROW_ON_ERROR);
    foreach ([$peer,$_POST['name'],$address,$secret,'SBL12345'] as $sensitive)
        check(!str_contains($record,$sensitive),'refusal event omits private input and provider IDs');
    check(!$reader->query('SELECT count(*) FROM registration_requests')->fetchColumn()
        && !$reader->query('SELECT count(*) FROM users')->fetchColumn(),'rejected signup leaves no user or application');
}

function signupNetworkRefreshTests(string $site): void {
    $path=$site.'/signup-drop.json';
    $lock=$site.'/signup-drop.lock';
    $v4=signupNetworkFixture('203.0.113.0/24');
    $v6=signupNetworkFixture('2001:db8:5000::/48');
    $calls=[];
    $fetch=static function(int $family) use(&$calls,$v4,$v6): string {
        check(func_num_args()===1,'refresh only supplies the IP family to its transport');
        $calls[]=$family;
        return match($family) {4=>$v4,6=>$v6};
    };
    $report=SignupNetworks::refresh($fetch);
    check($report['status']==='updated' && $report['networks']===2,'refresh reports the accepted networks');
    sort($calls);
    check($calls===[4,6] && is_file($path),'refresh obtains and stores both families');
    $pair=json_decode(file_get_contents($path),true,8,JSON_THROW_ON_ERROR);
    check($pair['ipv4']===$v4 && $pair['ipv6']===$v6,'cached feeds retain their attribution and metadata');
    $report=SignupNetworks::refresh($fetch);
    check($report['status']==='recent' && $report['retry_after']>0 && $calls===[4,6],
        'an immediate repeat refresh makes no requests');
    $busy=fopen($lock,'r+b');
    try {
        ensure(flock($busy,LOCK_EX|LOCK_NB),'Cannot lock refresh fixture.');
        signupNetworkRejection(static fn()=>SignupNetworks::refresh($fetch),'concurrent workers cannot both refresh');
        check($calls===[4,6],'a busy worker makes no requests');
    } finally {fclose($busy);}
    foreach (['203.0.113.0','203.0.113.255','::ffff:203.0.113.7','2001:db8:5000::a'] as $peer)
        check(SignupNetworks::reason($peer)!==null,'cached IPv4, mapped IPv4 and IPv6 ranges match');
    foreach (['203.0.112.255','203.0.114.0','2001:db8:5001::a'] as $peer)
        check(SignupNetworks::reason($peer)===null,'adjacent ranges are unaffected');
    signupNetworkRefusal('203.0.113.27');

    // A bad second family must never partially replace the first one.
    $pair['fetched']=time()-7200;
    $prior=json_encode($pair,JSON_THROW_ON_ERROR);
    foreach ([
        ['not json',$v6],
        [signupNetworkFixture('198.0.0.0/11'),$v6],
        [$v4,signupNetworkFixture('2001::/16')],
        [$v4,signupNetworkFixture('192.0.2.0/24')],
        [signupNetworkFixture('198.51.100.1/24'),$v6],
        [signupNetworkFixture('198.51.100.0/24'),'{'],
        [signupNetworkFixture('198.51.100.0/24',null,2),$v6],
        [signupNetworkFixture('198.51.100.0/24',time()-864000),$v6],
        [$v4,signupNetworkFixture('2001:db8:5000::/48',time()+86400)],
        [$v4,str_replace('Test','',$v6)],
        [$v4,str_replace('spamhaus.org','example.test',$v6)],
    ] as [$four,$six]) {
        file_put_contents($path,$prior);
        if (is_file($lock)) unlink($lock);
        $bad=static fn(int $family): string=>$family===4?$four:$six;
        signupNetworkRejection(static fn()=>SignupNetworks::refresh($bad),'invalid feed rejected');
        check(file_get_contents($path)===$prior,'failed refresh preserves the last good pair');
        SignupNetworks::refresh($fetch);
        check($calls===[4,6],'unsuccessful refresh is also rate limited');
    }
    foreach (['{','{}',json_encode(['fetched'=>time()-4*86400]+$pair,JSON_THROW_ON_ERROR),
        json_encode(['fetched'=>time()+86400]+$pair,JSON_THROW_ON_ERROR)] as $bad) {
        file_put_contents($path,$bad);
        check(SignupNetworks::reason('203.0.113.27')===null,'unreadable or stale data cannot deny signup');
        check(SignupNetworks::reason('192.0.2.141')!==null,'local rules continue during a feed outage');
    }
    file_put_contents($lock,(string)(time()-3601));
    check(SignupNetworks::refresh($fetch)['status']==='updated' && count($calls)===4
        && SignupNetworks::reason('203.0.113.27')!==null,'a later good refresh replaces the unusable cache');
}

function signupNetworksTests(string $dir): void {
    global $db,$admin,$loopback;
    require_once __DIR__.'/Actions.php';
    require_once __DIR__.'/Accounts.php';
    require_once __DIR__.'/SiteControls.php';
    require_once __DIR__.'/SignupNetworks.php';
    $site=$dir.'/signup-networks-'.bin2hex(random_bytes(10));
    ensure(mkdir($site,0700),'Cannot prepare network screening fixture.');
    $prior=[$db??null,$admin??null,$loopback??null,$_SERVER,$_POST,$_SESSION??[]];
    $previous=getenv('CX_DATA');
    putenv('CX_DATA='.$site);
    try {
        $db=connect(true);
        $admin=true;
        $loopback=false;
        configure('registration','open');
        configure('activation','review');
        configure('spam','off');
        $local=$site.'/signup-deny.txt';
        $list="# Example networks\r\n\r\n192.0.2.128/25\r\n198.51.100.9\r\n2001:db8:abcd:8000::/65\r\n";
        $save=static function(string $allow=''): void {
            $_POST=['abuse_form'=>'1','abuse_drop'=>'on','abuse_local'=>'on','abuse_allow'=>$allow];
            SignupNetworks::save();
        };
        file_put_contents($local,$list);
        check(SignupNetworks::reason('192.0.2.141')===null,'network screening is opt-in');
        $unused=static fn(int $family): string=>throw new RuntimeException('Disabled refresh used the transport.');
        check(SignupNetworks::refresh($unused)['status']==='disabled','disabled list makes no requests');
        unlink($local);
        $admin=false;
        signupNetworkRejection($save,'only an administrator may change signup network settings');
        $admin=true;
        $save();
        check(setting('abuse_drop')==='on' && setting('abuse_local')==='on','both controls saved');
        check(SignupNetworks::reason('192.0.2.141')===null,'missing lists allow registration');
        file_put_contents($local,$list);
        foreach (['192.0.2.128','192.0.2.255','::ffff:192.0.2.141','198.51.100.9','2001:db8:abcd:8000:7fff::f'] as $address)
            check(SignupNetworks::reason($address)!==null,'local host and partial-byte subnet boundaries');
        foreach (['192.0.2.127','198.51.100.10','2001:db8:abcd:8000:8000::'] as $address)
            check(SignupNetworks::reason($address)===null,'local list excludes adjacent addresses');
        signupNetworkRefusal('192.0.2.141');
        foreach ([$list."invalid\n",$list."0.0.0.0/0\n",$list.'#'.str_repeat('x',1048576)] as $malformed) {
            file_put_contents($local,$malformed);
            check(SignupNetworks::reason('192.0.2.141')===null,'invalid or oversized local list ignored in full');
        }
        $entries=$list;
        for ($n=0;$n<25000;$n++) $entries.='198.18.'.intdiv($n,256).'.'.($n%256)."\n";
        file_put_contents($local,$entries);
        check(SignupNetworks::reason('192.0.2.141')===null,'local entry limit enforced separately from byte size');
        file_put_contents($local,$list);
        signupNetworkRefreshTests($site);

        $save("192.0.2.141\n203.0.113.27\n2001:db8:5000::/64");
        foreach (['192.0.2.141','::ffff:192.0.2.141','203.0.113.27','2001:db8:5000::5'] as $address)
            check(SignupNetworks::reason($address)===null,'specific exceptions override local and cached rules');
        check(SignupNetworks::reason('192.0.2.142')!==null && SignupNetworks::reason('203.0.113.28')!==null
            && SignupNetworks::reason('2001:db8:5000:1::5')!==null,
            'an exception never clears the rest of a subnet');
        $_SERVER['REMOTE_ADDR']='192.0.2.141';
        configure('spam','on');
        $_POST=['contact_site'=>'fixture'];
        signupNetworkRejection(static fn()=>screenSignup('example@example.test','Example'),'spam rules still apply to exceptions');
        check(value('SELECT reason FROM guard_events ORDER BY id DESC LIMIT 1')==='Automated form submission',
            'a network exception does not bypass the signup honeypot');
        add('ip_blocks',['network'=>'192.0.2.141','created'=>time()]);
        $denied=signupNetworkRejection(checkClientNetwork(...),'site-wide block still applies to a signup exception');
        check($denied->getCode()===403,'site-wide access rules remain independent');
        $stored=setting('abuse_allow');
        $many=implode("\n",array_map(static fn(int $n): string=>'198.51.100.'.$n,range(1,65)));
        foreach (['not-an-address','0.0.0.0/0',$many] as $bad) {
            signupNetworkRejection(static fn()=>$save($bad),'invalid exception form rejected');
            check(setting('abuse_allow')===$stored,'invalid submission leaves existing exceptions intact');
        }
        $_SERVER['REMOTE_ADDR']='198.51.100.40';
        $_SERVER['HTTP_X_FORWARDED_FOR']='192.0.2.142';
        $_SERVER['HTTP_CF_CONNECTING_IP']='203.0.113.28';
        $_POST=['name'=>'Allowed Applicant'];
        check(registerMember('allowed@example.test',bin2hex(random_bytes(16)))==='?p=login'
            && value('SELECT count(*) FROM registration_requests')===1,'forwarded headers cannot force a refusal');
        $_POST=['abuse_form'=>'1','abuse_allow'=>''];
        SignupNetworks::save();
        check(SignupNetworks::reason('192.0.2.142')===null && SignupNetworks::reason('203.0.113.28')===null,
            'turning screening off ignores both lists');
        echo "Signup network screening checks passed.\n";
    } finally {
        [$db,$admin,$loopback,$_SERVER,$_POST,$_SESSION]=$prior;
        putenv($previous===false?'CX_DATA':'CX_DATA='.$previous);
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    signupNetworksTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
