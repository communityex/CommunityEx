<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/SmfEligibility.php';

function smfEligibilityTests(string $dir): void {
    $base=<<<'SQL'
        INSERT INTO old_settings (variable,value) VALUES ('smfVersion','2.0.19');
        INSERT INTO old_membergroups (id_group,min_posts) VALUES (1,-1),(2,-1),(3,-1),(4,0),(7,-1);
        INSERT INTO old_permissions (id_group,permission,add_deny) VALUES
            (2,'moderate_forum',1),(7,'moderate_forum',0),(-1,'moderate_forum',0);
        INSERT INTO old_ban_groups (id_ban_group,expire_time,cannot_access,cannot_login,cannot_post,cannot_register)
            VALUES (1,NULL,1,0,0,0),(2,50,0,1,0,0),(3,0,0,0,0,1),(4,0,0,0,1,0),(5,4102444800,0,1,0,0);
        INSERT INTO old_ban_items (id_ban_group,id_member,email_address,hostname,ip_low1,ip_high1) VALUES
            (1,8,'','',0,0),(5,0,'ITEM9@example.test','',0,0),(1,0,'%@blocked.test','',0,0),
            (1,0,'user_@restricted.test','',0,0),(1,0,'den?ed@*.test','',0,0),
            (2,13,'','',0,0),(3,14,'','',0,0),(4,15,'','',0,0),
            (1,0,'','host.example.test',0,0),(1,0,'','',192,192);
        SQL;
    $now=time();
    // Each case replaces only its exceptional fields. A role is expected only
    // for eligible IDs, and excluded staff must always lose the staff role.
    $cases=[
        1=>[[],'member'],
        2=>[['id_group'=>1],'admin'],
        3=>[['additional_groups'=>'1,7'],'admin'],
        4=>[['id_group'=>2],'moderator'],
        5=>[['additional_groups'=>'2'],'moderator'],
        6=>[['id_group'=>3],'member'],
        7=>[['id_group'=>7],'member'],
        8=>[['id_group'=>1],'ban member'],
        9=>[[],'ban email'],
        10=>[['email_address'=>'name@blocked.test'],'ban pattern'],
        11=>[['email_address'=>'userA@restricted.test'],'ban pattern'],
        12=>[['email_address'=>'denied@other.test'],'ban pattern'],
        13=>[[],'member'],
        14=>[[],'member'],
        15=>[[],'ban member'],
        16=>[['is_activated'=>11,'additional_groups'=>'1'],'blocked'],
        17=>[['is_activated'=>0,'validation_code'=>'0123456789'],'inactive'],
        18=>[['passwd_flood'=>($now-172800).'|2','validation_code'=>'0123456789'],'member'],
        19=>[['passwd_flood'=>$now.'|1'],'login hold'],
        20=>[['passwd_flood'=>($now+90).'|4'],'login hold'],
        21=>[['passwd_flood'=>'bad'],'login hold'],
        22=>[['locked'=>1],'unsupported'],
        23=>[['two_factor'=>1],'unsupported'],
        24=>[['validation_code'=>'unknown'],'validation'],
        25=>[['id_post_group'=>1],'group'],
        26=>[['id_group'=>2,'additional_groups'=>'7'],'group'],
        27=>[['id_group'=>1,'additional_groups'=>'1'],'group'],
        28=>[['id_group'=>1234],'group'],
        29=>[['additional_groups'=>'2,unknown'],'group'],
        30=>[['email_address'=>'invalid'],'identity'],
        31=>[['email_address'=>'ITEM32@EXAMPLE.TEST'],'duplicate'],
        32=>[[],'duplicate'],
        33=>[['member_name'=>'LOGIN34'],'duplicate'],
        34=>[['is_activated'=>11],'blocked'],
        35=>[['member_name'=>'Display36'],'duplicate'],
        36=>[['id_group'=>1],'duplicate'],
        37=>[['email_address'=>'userXX@restricted.test'],'member'],
        38=>[['real_name'=>''],'member'],
        39=>[['member_name'=>' Untrimmed '],'identity'],
        40=>[['is_activated'=>12],'inactive'],
        41=>[['blocked'=>1],'unsupported'],
        42=>[['email_address'=>'ANOTHER@BLOCKED.TEST','is_activated'=>0],'inactive']
    ];
    $rows=[];
    foreach ($cases as $id=>[$patch]) {
        $row=['id_member'=>$id,'member_name'=>"login$id",'real_name'=>"Display$id",'email_address'=>"item$id@example.test",
            'is_activated'=>1,'id_group'=>0,'additional_groups'=>'','id_post_group'=>4,'passwd_flood'=>'','validation_code'=>'',
            'two_factor'=>0,'locked'=>0,'blocked'=>0];
        $rows[$id]="('".implode("','",array_replace($row,$patch))."')";
    }
    $insert='INSERT INTO old_members ('.implode(',',array_keys($row)).') VALUES ';
    $sql=$base."\n".$insert.implode(',',$rows).';';
    $file=$dir.'/eligibility.sql';
    file_put_contents($file,$sql);
    $review=SmfEligibility::scan($file,'old_');
    $entries=$review->entries();
    foreach ($cases as $id=>[, $expected]) {
        $entry=$entries[$id];
        $role=in_array($expected,['member','moderator','admin'],true);
        check($entry['id']===$id && $entry['reason']===($role?'':$expected)
            && $entry['sourceRole']===($role?$expected:'member'),"SMF eligibility case $id");
    }
    check($entries[38]['name']==='login38' && $entries[31]['email']==='item32@example.test','SMF identity fallback and email case');
    check(array_diff(array_keys($entries[18]),['id','name','username','email','sourceRole','reason'])===[],'private fields omitted');
    $stats=$review->report();
    check($stats['total']===count($cases) && $stats['networkRules']===2 && $stats['historicalFailures']===1
        && $stats['expiredRules']===1 && $stats['roles']['admin']===2 && $stats['roles']['moderator']===2
        && $stats['eligible']+array_sum($stats['excluded'])===$stats['total'],'aggregate source report');
    check(!preg_match('/@|Display|0123456789|login18/',json_encode($stats)) && $review->__debugInfo()===$stats,'aggregate-only diagnostics');
    rejects(fn()=>serialize($review),'stay in memory');
    check($review->digest()===hash('sha256',$sql),'SMF SQL fingerprint');
    file_put_contents($file.'.gz',gzencode($sql));
    $gzip=SmfEligibility::scan($file.'.gz','old_');
    check($gzip->digest()===$review->digest() && $gzip->entries()===$entries,'identical compressed source');
    file_put_contents($file.'.gz',substr(gzencode($sql),0,-3));
    rejects(fn()=>SmfEligibility::scan($file.'.gz','old_'),'gzip');
    rejects(fn()=>SmfEligibility::scan($file,'bad-prefix'),'original SQL prefix');
    rejects(fn()=>SmfEligibility::scan($file,'another_'),'unsupported source');
    $probes=[
        [str_replace('2.0.19','2.1.8',$sql),'version marker'],
        [str_replace('old_ban_items','other_ban_items',$sql),'ban tables'],
        [str_replace('passwd_flood','removed',$sql),'Incomplete SMF'],
        [$sql.$insert.$rows[1].';','Duplicate source member'],
        [$sql."INSERT INTO old_settings (variable,value) VALUES ('integrate_validate_login','external');",'unsupported source'],
        [str_replace("(2,13,'','',0,0)","(9,13,'','',0,0)",$sql),'Unknown SMF ban group'],
        [str_replace("(2,13,'','',0,0)","(2,0,'','',0,0)",$sql),'Unmapped SMF ban item']
    ];
    foreach ($probes as [$probe,$why]) {
        file_put_contents($file,$probe);
        rejects(fn()=>SmfEligibility::scan($file,'old_'),$why);
    }
    file_put_contents($file,str_replace("(2,'moderate_forum',1)","(2,'moderate_forum',0)",$sql));
    $denied=SmfEligibility::scan($file,'old_');
    check($denied->entries()[4]['reason']==='group' && $denied->report()['roles']['moderator']===0,'verified global permission required');
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-smf-eligibility-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create isolated test folder.');
    try {
        smfEligibilityTests($dir);
        echo "PASS $checks SMF eligibility checks.\n";
    } finally {clearTestDir($dir);}
}
