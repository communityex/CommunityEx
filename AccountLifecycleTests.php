<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function accountLifecycleTests(string $dir): void {
    global $db;
    require_once __DIR__.'/TwoStep.php';
    $original=$db??null;
    $site=$dir.'/lifecycle-'.bin2hex(random_bytes(8));
    ensure(mkdir($site.'/private',0700,true),'Cannot prepare lifecycle fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off',
        'CX_SECURITY_PROFILE'=>'standard','CX_CHALLENGE_LOGIN'=>null,'CX_AUDIT_KEY'=>bin2hex(random_bytes(32)),
        'CX_UPLOADS'=>null,'CX_DOWNLOADS'=>null,'CX_SCREENSHOTS'=>null,'CX_ATTACHMENT_DIR'=>null] as $key=>$val) {
        $restore[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        foreach ([" ","\t","\u{2003}","\u{200B}","\u{00A0}"] as $space) {
            rejects(fn()=>passwordFor(str_repeat($space,20)),'at least 15');
            rejects(fn()=>passwordFor($space.bin2hex(random_bytes(7)).$space),'at least 15');
        }
        $boundary='  '.bin2hex(random_bytes(3)).' '.bin2hex(random_bytes(4)).'  ';
        $stored=passwordFor($boundary);
        check(password_verify($boundary,$stored) && !password_verify(trim($boundary),$stored),
            'The approved passphrase is stored exactly as entered.');
        $db=connect(true);
        configure('title','Account lifecycle');
        configure('registration','open');
        configure('activation','review');
        $ownerPass=bin2hex(random_bytes(20));
        add('users',['name'=>'Owner','email'=>'owner@example.test','role'=>'admin','password'=>passwordFor($ownerPass),'joined'=>1]);
        $board=add('boards',['name'=>'General','access'=>'public']);
        $team=add('teams',['name'=>'Editorial']);
        $limited=add('boards',['name'=>'Editorial planning','access'=>'groups']);
        add('grants',['board'=>$limited,'team'=>$team]);

        withServer($site,static function(string $base) use ($ownerPass,$board,$limited,$team): void {
            $login=static function(string $password,int $status=303,string $name='reader') use ($base): TestClient {
                $client=new TestClient($base);
                $client->request('?p=login');
                $old=$client->cookie;
                $client->action('login',['email'=>$name.'@example.test','password'=>$password],$status);
                if ($status===303) {
                    check($old!==$client->cookie,'Successful sign-in rotates the session cookie');
                    $client->request($client->location);
                }
                return $client;
            };
            $admin=$login($ownerPass,303,'owner');
            $visitor=new TestClient($base);
            $visitor->request('?p=register');
            $account=['name'=>'Reader','email'=>'reader@example.test'];
            $visitor->action('register',$account+['password'=>str_repeat(' ',18)],422);
            check(!value('SELECT count(*) FROM registration_requests'),'Rejected passphrase creates no application');
            $first=bin2hex(random_bytes(18));
            $visitor->action('register',$account+['password'=>$first]);
            $visitor->request('?p=settings',null,403);
            $login($first,403);
            $review=$admin->request('?p=guard');
            check(preg_match('/name="review_key" value="([a-f0-9]{64})"/',$review,$match)===1,'Application review key');
            $admin->action('approve-signup',['id'=>value('SELECT id FROM registration_requests'),'review_key'=>$match[1]]);
            $uid=value('SELECT id FROM users WHERE name=?',['Reader']);
            check($uid>1 && !value('SELECT count(*) FROM registration_requests'),'Approval retires the application');
            $version=static fn()=>value('SELECT version FROM users WHERE id=?',[$uid]);
            $manage=static function(string $verb,array $data=[]) use ($admin,$uid,$version): void {
                $admin->action('manage-member-'.$verb,['id'=>$uid,'member_version'=>$version()]+$data);
            };
            $browser=$login($first);
            $other=$login($first);
            $v=$version();
            $browser->action('password',['current'=>$first,'password'=>bin2hex(random_bytes(6)).'       '],422);
            check($version()===$v,'Rejected password leaves active sessions unchanged');
            $other->request('?p=settings');
            $second=bin2hex(random_bytes(19));
            $browser->action('password',['current'=>$first,'password'=>$second]);
            check($version()===$v+1 && $browser->location==='?p=login','Changing the password requires a fresh sign-in');
            foreach ([$browser,$other] as $client) $client->request('?p=settings',null,403);
            $login($first,403);
            $reader=$login($second);
            $reader->request('?p=board&id='.$limited,null,404);
            $reader->action('create',['board'=>$board,'title'=>'Public question','body'=>'A public discussion']);
            $topic=value('SELECT id FROM topics');
            $reader->action('locked',['id'=>$topic],403);
            $manage('role',['role'=>'moderator']);
            $reader->request('?p=settings',null,403);
            $helper=$login($second);
            $helper->request('?p=reports');
            $helper->request('?p=post-images');
            foreach (['admin','admin-members','group-access','group-limits','site-controls','rss-import','guard'] as $route) {
                $helper->request('?p='.$route,null,403);
            }
            $helper->request('?p=board&id='.$limited,null,404);
            $helper->action('locked',['id'=>$topic]);
            check(value('SELECT locked FROM topics WHERE id=?',[$topic])===1,'Moderators may lock visible topics');
            $manage('grant',['team'=>$team]);
            $helper->request('?p=reports',null,403);
            $editor=$login($second);
            $editor->request('?p=board&id='.$limited);
            $editor->action('move',['id'=>$topic,'board'=>$limited],403);
            $manage('role',['role'=>'member']);
            $editor->action('locked',['id'=>$topic],403);
            $member=$login($second);
            $member->request('?p=board&id='.$limited);
            $member->request('?p=reports',null,403);
            $manage('revoke',['team'=>$team]);
            $member->request('?p=settings',null,403);
            $member=$login($second);
            $member->request('?p=board&id='.$limited,null,404);
            $manage('ban',['duration'=>'2','unit'=>'hours']);
            $member->request('?p=settings',null,403);
            $login($second,403);
            // Advance only the synthetic ban. No waiting or system clock change.
            query('UPDATE timed_bans SET issued=?,expires=? WHERE user=?',[time()-120,time()-60,$uid]);
            $member->request('?p=settings',null,403);
            $restored=$login($second);
            $restored->request('?p=settings');
            $restored->request('?p=reports',null,403);
            check(!value('SELECT count(*) FROM timed_bans') && value('SELECT locked FROM topics')===1,
                'An expiry restores sign-in without restoring former privileges');

            // The owner revokes sessions while another browser is at step two.
            // A new sign-in must still be able to use its unspent recovery code.
            $seed=random_bytes(20);
            add('two_step',['user'=>$uid,'secret'=>TwoStep::seal($uid,'seed',$seed,true)]);
            $code=bin2hex(random_bytes(16));
            add('recovery_codes',['user'=>$uid,'digest'=>TwoStep::recoveryDigest($uid,$code)]);
            $pending=$login($second);
            $manage('sessions');
            $restored->request('?p=settings',null,403);
            $pending->action('second',['code'=>$code],403);
            check(value('SELECT count(*) FROM recovery_codes')===1,'Revoking pending sign-in leaves the recovery code unused');
            // Twelve attempts for this mailbox share the same ten-minute window.
            $login($second,429);
            query('UPDATE limits SET expires=? WHERE bucket=?',[time()-1,hash('sha256','login-email:reader@example.test')]);
            $fresh=$login($second);
            $fresh->action('second',['code'=>$code]);
            $fresh->request('?p=settings');
            check(!value('SELECT count(*) FROM recovery_codes'),'Fresh sign-in consumes one recovery code');
            check(Assurance::verify()['verified_events']>0,'Account lifecycle audit verifies');
        });
        verifyDatabase();
        echo "Account approval, password policy, role changes and session revocation passed.\n";
    } finally {
        $db=$original;
        foreach ($restore as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-lifecycle-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create lifecycle test fixture.');
    try {
        accountLifecycleTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
