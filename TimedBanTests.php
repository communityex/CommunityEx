<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function timedBanTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/timed-bans-'.bin2hex(random_bytes(7));
    ensure(mkdir($site.'/private',0700,true),'Cannot initialize timed ban fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off',
              'CX_UPLOADS'=>null,'CX_DOWNLOADS'=>null,'CX_SCREENSHOTS'=>null,'CX_ATTACHMENT_DIR'=>null,
              'CX_SECURITY_PROFILE'=>'standard','CX_CHALLENGE_LOGIN'=>null,'CX_AUDIT_KEY'=>bin2hex(random_bytes(32))] as $key=>$val) {
        $restore[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        configure('title','Timed ban fixture');
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Writer'=>'member','Helper'=>'moderator','Backup'=>'admin','Locked'=>'member','Other'=>'member'] as $name=>$role) {
            add('users',['name'=>$name,'role'=>$role,'email'=>strtolower($name).'@example.test','password'=>$hash,
                'joined'=>1,'blocked'=>(int)($name==='Locked')]);
        }
        add('teams',['name'=>'Editors']);
        add('activation_requests',['ticket'=>'fixture','user'=>2,'version'=>1,'address_hash'=>'fixture','expires'=>time()+600]);

        withServer($site,static function(string $origin) use ($password,$hash): void {
            $login=static function(string $name,int $status=303) use ($origin,$password): TestClient {
                $client=new TestClient($origin);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password],$status);
                if ($status===303) $client->request();
                return $client;
            };
            $owner=$login('owner');
            $writer=$login('writer');
            $helper=$login('helper');
            $guest=new TestClient($origin);
            $guest->request('?p=login');
            $duration=['duration'=>'2','unit'=>'hours'];
            $act=static function(string $action,int $id,array $fields=[],int $status=303) use ($owner): void {
                $owner->action('manage-member-'.$action,$fields+['id'=>$id,'member_version'=>value('SELECT version FROM users WHERE id=?',[$id])],$status);
            };
            $timer=static fn(int $id):?array=>one('SELECT * FROM timed_bans WHERE user=?',[$id]);
            $blocked=static fn(int $id):bool=>(bool)value('SELECT blocked FROM users WHERE id=?',[$id]);
            // Advance only the selected synthetic timer, never the system clock.
            $makeDue=static function(int $id): void {
                $now=time();
                check(query('UPDATE timed_bans SET issued=?,expires=? WHERE user=?',[$now-120,$now-60,$id])->rowCount()===1,'Fixture timer ready');
            };
            foreach ([$guest,$helper,$writer] as $visitor) {
                $visitor->action('manage-member-ban',['id'=>2,'member_version'=>1]+$duration,403);
            }
            $owner->request('',['action'=>'manage-member-ban','id'=>2,'member_version'=>1,'csrf'=>'expired']+$duration,403);
            foreach ([1,4] as $id) $act('ban',$id,$duration,403);
            $act('ban',5,$duration,409);
            check(!str_contains($owner->request('?p=admin-members&id=5'),'value="manage-member-ban"'),'No timer on a permanent block');
            foreach (['0','-2','1.5','2h','525601'] as $invalid) $act('ban',2,['duration'=>$invalid,'unit'=>'minutes'],422);
            $act('ban',2,['duration'=>'366','unit'=>'days'],422);
            $act('ban',2,['duration'=>'12','unit'=>'months'],422);
            check(!$blocked(2) && !$timer(2) && $blocked(5) && !$timer(5) && !value('SELECT COUNT(*) FROM audit'),
                'Invalid, permanent or protected accounts remain unchanged');
            check(str_contains($owner->request('?p=admin-members&id=2'),'Apply timed ban'),'Timed ban control available');
            $act('ban',2,$duration);
            $ban=$timer(2);
            check($ban && $blocked(2) && $ban['expires']-$ban['issued']===7200 && $ban['expires']>time() &&
                !value('SELECT 1 FROM activation_requests WHERE user=2'),'Two-hour ban invalidates pending activation');
            $writer->request('?p=settings',null,403);
            $login('writer',403);
            $detail=$owner->request('?p=admin-members&id=2');
            check(str_contains($detail,'Timed ban ends') && str_contains($detail,gmdate('c',$ban['expires'])) &&
                str_contains($detail,'Make block permanent'),'Administrator sees the precise end time and permanent option');
            $owner->action('manage-member-search',['status'=>'timed']);
            $results=$owner->request($owner->location);
            check(str_contains($results,'writer@example.test') && !str_contains($results,'locked@example.test'),'Separate temporary ban filter');
            $act('ban',2,['member_version'=>1]+$duration,409);
            $act('block',2,['member_version'=>1,'blocked'=>0],409);
            $owner->action('account',['id'=>2,'role'=>'member'],409);
            $act('grant',2,['team'=>1]);
            $act('sessions',2);
            $act('role',2,['role'=>'moderator']);
            check($timer(2)===$ban && $blocked(2),'Membership, session and role changes preserve the timer');
            $act('ban',2,['duration'=>'1','unit'=>'weeks']);
            $changed=$timer(2);
            check($changed['expires']-$changed['issued']===604800 && value('SELECT COUNT(*) FROM timed_bans')===1,
                'Replacement has one new seven-day timer');
            $act('ban',6,['duration'=>'365','unit'=>'days']);
            $act('ban',3,['duration'=>'1','unit'=>'minutes']);
            $helper->request('?p=settings',null,403);
            $makeDue(2);
            $makeDue(3);
            $version=value('SELECT version FROM users WHERE id=2');
            $guest->request();
            check(!$blocked(2) && !$blocked(3) && !$timer(2) && !$timer(3) && $blocked(6) && $timer(6) && $blocked(5),
                'A normal request releases only due accounts');
            check(value('SELECT version FROM users WHERE id=2')===$version+1 &&
                value('SELECT password FROM users WHERE id=2')===$hash,'Expiry revokes sessions and keeps credentials');
            $writer->request('?p=settings',null,403);
            $login('writer')->request('?p=settings');
            $login('helper')->request('?p=settings');
            check(value("SELECT COUNT(*) FROM audit WHERE actor IS NULL AND event LIKE 'Timed ban expired%'")===2,
                'System logs each automatic expiry once');
            $act('block',6,['blocked'=>'1']);
            check($blocked(6) && !$timer(6),'Permanent block supersedes the timer');
            $login('other',403);
            $act('ban',3,$duration);
            $act('block',3,['blocked'=>'0']);
            check(!$timer(3) && !$blocked(3),'Early unblock cancels the timer');
            $login('helper')->request('?p=settings');
            // A second writer may impose a permanent block after a timer is
            // already due. The explicit write wins even when the bit stays 1.
            $act('ban',2,$duration);
            $makeDue(2);
            query('UPDATE users SET blocked=1 WHERE id=2');
            $guest->request();
            check(!$timer(2) && $blocked(2) && $blocked(5) && $blocked(6),'Permanent manual writes cannot be lifted by expiry');
            $login('writer',403);
            $login('locked',403);
            check(value('SELECT COUNT(*) FROM users WHERE role=\'admin\' AND blocked=0 AND version=1')===2,
                'Owner and administrator unchanged');
            check(Assurance::verify()['verified_events']>0,'Signed history includes automatic expiry');
        });
        verifyDatabase();
        echo "Timed bans, extensions, permanent blocks, expiry and sign-in passed.\n";
    } finally {
        $db=$old;
        foreach ($restore as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-timed-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create a temporary timed ban fixture.');
    try {
        timedBanTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
