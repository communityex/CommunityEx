<?php
declare(strict_types=1);
require_once __DIR__.'/Traffic.php';

function trafficTests(string $dir): void {
    $site=$dir.'/traffic';
    mkdir($site,0700);
    $limits=[4,2,1,5,3,2];
    $take=static fn($ip,$post=false,$fresh=false,$when=120)=>Traffic::take($site,$ip,$post,$fresh,$limits,$when);
    $a='192.0.2.23';$b='198.51.100.1';
    check(Traffic::address('::ffff:192.0.2.23')===$a,'mapped IPv4 shares the client limit');
    check(Traffic::address('2001:db8::cafe')===Traffic::address('2001:db8::3'),'rotate IPv6 interface within one budget');
    check($take($a,false,true)===200 && $take($a,false,true)===429,'new session quota');
    check($take($a,true)===200 && $take($a,true)===200 && $take($a,true)===429,'POST quota');
    check($take($a)===200 && $take($a)===429,'other requests remain usable until shared IP cap');
    // A hash collision can merge budgets. Use an independent slot for the global check.
    $salt=file_get_contents($site.'/request-window.bin',false,null,0,32);
    $slot=static fn($ip)=>hexdec(substr(hash_hmac('sha256',$ip,$salt),0,6))%8192;
    for ($i=2;$i<254 && $slot($a)===$slot($b);$i++) $b='198.51.100.'.$i;
    check($take($b,true,true)===200 && $take($b)===429,'site throughput budget');
    check($take($a,true,true,180)===200,'fixed minute rollover');
    $token=str_repeat('Z',32);
    check(!Traffic::existingSession($site,$token) && !Traffic::existingSession($site,[]),'no session based only on a cookie');
    touch($site.'/sess_'.$token);
    check(Traffic::existingSession($site,$token),'stored session known');
    $file=file_get_contents($site.'/request-window.bin');
    check(strlen($file)<=32+8193*16 && !str_contains($file,$a),'bounded pseudonymous traffic storage');
    file_put_contents($site.'/request-window.bin','bad');
    check($take($a)===503,'unusable throttle fails closed');
    check(Traffic::take($site,$a,true,true,array_fill(0,6,0),120)===200,'operator may delegate limits to a front end');
    echo "Request and session budget checks passed.\n";
}
