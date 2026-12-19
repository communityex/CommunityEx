<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

// Exercise the actual admin form and the same redirects used by forum members.
// This fixture only operates on its own newly created database and sessions.
function adminSettingsTests(string $dir): void {
    global $db;
    require_once __DIR__.'/TwoStep.php';
    $previous=$db??null;
    $site=$dir.'/general-settings-'.bin2hex(random_bytes(6));
    ensure(mkdir($site.'/private',0700,true),'Cannot initialize general settings fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off',
              'CX_UPLOADS'=>null,'CX_DOWNLOADS'=>null,'CX_SCREENSHOTS'=>null,'CX_ATTACHMENT_DIR'=>null] as $key=>$val) {
        $restore[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        configure('title','Settings fixture');
        configure('registration','open');
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        $stamp=gmmktime(2,15,0,1,1,2024);
        foreach (['Owner'=>'admin','Writer'=>'member','Helper'=>'moderator','Backup'=>'admin','Earlier'=>'member'] as $name=>$role) {
            add('users',['name'=>$name,'role'=>$role,'email'=>strtolower($name).'@example.test','password'=>$hash,
                'joined'=>$stamp,'seen'=>$name==='Earlier'?time()-600:0]);
        }
        $seed=random_bytes(20);
        add('two_step',['user'=>4,'secret'=>TwoStep::seal(4,'seed',$seed,true)]);
        add('boards',['name'=>'General','access'=>'public']);
        add('topics',['board'=>1,'author'=>2,'title'=>'Page boundary','created'=>$stamp,'updated'=>$stamp+11]);

        // The fourth record is hidden, so the eleventh record is the tenth
        // visible post. Its timestamp crosses New Year's Day in Los Angeles.
        for ($i=1;$i<=11;$i++) {
            add('posts',['topic'=>1,'author'=>2,'body'=>'Fixture note '.$i,'created'=>$stamp+$i,'hidden'=>(int)($i===4)]);
        }
        withServer($site,function(string $origin) use ($password,$seed,$stamp): void {
            $login=static function(string $name) use ($origin,$password): TestClient {
                $client=new TestClient($origin);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request();
                return $client;
            };
            $posts=static function(string $html): array {
                preg_match_all('/<article\b[^>]*\bid="post-(\d+)"[^>]*>/',$html,$matches);
                return array_map('intval',$matches[1]);
            };
            $escaped=static fn(string $text): string=>htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            $settings=static fn(): array=>rows('SELECT name,value FROM settings ORDER BY name');
            $guest=new TestClient($origin);
            $guest->request();
            $owner=$login('owner');
            $member=$login('writer');
            $moderator=$login('helper');
            $announcement='Read "Spring news" & <b>club notes</b>.';
            $notice='Back at 9:00 & <strong>thanks</strong> for waiting.';
            $values=['zone'=>'America/Los_Angeles','posts_per_page'=>'10','online_minutes'=>'5',
                'maintenance_text'=>$notice,'announcement'=>$announcement];
            $form=$owner->request('?p=general');
            foreach ([...array_keys($values),'maintenance','friendly_urls','login_identity','csrf'] as $field) {
                check(str_contains($form,'name="'.$field.'"'),'general settings field '.$field);
            }
            $checkIdentity=static function(string $html,string $selected): void {
                check((bool)preg_match('~Sign in with<select name="login_identity"[^>]*>(.*?)</select>~s',$html,$matches),
                    'labelled sign-in method selector');
                check(substr_count($matches[1],' selected')===1,'one selected sign-in method');
                foreach (['email'=>'Email address','username'=>'Username','either'=>'Email address or username'] as $key=>$label) {
                    check(str_contains($matches[1],'<option value="'.$key.'"'.($selected===$key?' selected':'').'>'.$label.'</option>'),
                        "sign-in method $key with $selected selected");
                }
            };
            $checkIdentity($form,'email');
            $original=$settings();
            foreach ([$guest,$member,$moderator] as $visitor) {
                $visitor->request('?p=general',null,403);
                $visitor->action('general-settings',$values+['login_identity'=>'username'],403);
            }
            $owner->request('',['action'=>'general-settings','csrf'=>'stale','login_identity'=>'username']+$values,403);
            check($settings()===$original,'denied general settings requests leave the site unchanged');

            $owner->action('general-settings',$values+['friendly_urls'=>'1']);
            check($owner->location==='?p=general','general settings return to their own page');
            foreach ($values as $key=>$val) check(setting($key)===$val,'persisted '.$key);
            check(setting('friendly_urls')==='1' && setting('maintenance')==='0','checkboxes save explicit values');
            $otherSettings=static fn(): array=>rows("SELECT name,value FROM settings WHERE name!='login_identity' ORDER BY name");
            $unchanged=$otherSettings();
            foreach (['username','either','email'] as $mode) {
                $owner->action('general-settings',$values+['friendly_urls'=>'1','login_identity'=>$mode]);
                check(setting('login_identity')===$mode && $otherSettings()===$unchanged,
                    "changing to $mode preserves unrelated settings");
                check(value('SELECT event FROM audit ORDER BY id DESC LIMIT 1')==='Updated community settings · login identity',
                    'only the sign-in setting is audited');
                $checkIdentity($owner->request('?p=general'),$mode);
                $owner->action('general-settings',$values+['friendly_urls'=>'1']);
                check(setting('login_identity')===$mode,"older settings form preserves $mode");
            }
            $owner->action('general-settings',$values);
            check(setting('friendly_urls')==='0','omitted friendly URL checkbox disables it');
            check(setting('title')==='Settings fixture' && setting('registration')==='open','general changes preserve existing site settings');

            // Change multiple valid fields as well so a partial commit is detectable.
            $baseline=$settings();
            $audit=value('SELECT count(*) FROM audit');
            $altered=['zone'=>'UTC','posts_per_page'=>'30','online_minutes'=>'60','maintenance'=>'1',
                'friendly_urls'=>'1','announcement'=>'Another message','maintenance_text'=>'Paused'];
            foreach ([['login_identity'=>'unknown'],['login_identity'=>''],['login_identity'=>' email '],
                      ['login_identity[]'=>'username'],['zone'=>'Not/A_Zone'],['posts_per_page'=>'11'],['posts_per_page'=>'10.5'],
                      ['online_minutes'=>'14'],['maintenance_text'=>str_repeat('x',241)],
                      ['announcement'=>str_repeat('é',241)]] as $invalid) {
                $owner->action('general-settings',$invalid+$altered,422);
                check($settings()===$baseline && value('SELECT count(*) FROM audit')===$audit,
                    'invalid '.array_key_first($invalid).' rolls back all changes');
            }
            // A legacy display name can match another member's email. A mode
            // change must protect the second administrator as well as the actor.
            query("UPDATE users SET name='writer@example.test' WHERE id=4");
            try {
                $error=$owner->action('general-settings',['login_identity'=>'username']+$altered,422);
                check(str_contains($error,'Keep a working sign-in method for every active administrator.'),
                    'ambiguous administrator username explains the rejected change');
                check($settings()===$baseline && value('SELECT count(*) FROM audit')===$audit,
                    'administrator lockout prevention rolls back the entire form');
            } finally {query("UPDATE users SET name='Backup' WHERE id=4");}
            foreach ([$guest,$member] as $visitor) {
                $home=$visitor->request();
                check(str_contains($home,$escaped($announcement)) && !str_contains($home,'<b>club notes</b>'),'announcement is escaped plain text');
            }
            check(!str_contains($member->request('?p=members&filter=online'),'Earlier'),'five-minute online window');
            $first=$member->request('?p=topic&id=1');
            $ten=[1,2,3,5,6,7,8,9,10,11];
            check($posts($first)===$ten,'ten visible posts after excluding hidden replies');
            check(str_contains($first,'Dec 31, 2023') && !str_contains($first,'Jan 1, 2024'),'site zone moves the date across midnight');
            check(value('SELECT created FROM topics WHERE id=1')===$stamp,'display zone does not change stored timestamps');
            $member->request('?p=jump&id=4',null,404);
            $guest->request('?p=jump&id=11',null,303);
            check($guest->location==='?p=topic&id=1&page=1#post-11','jump skips the hidden reply');
            $member->action('reply',['id'=>1,'body'=>'A fresh note on page two.']);
            $anchor='?p=topic&id=1&page=2#post-12';
            check($member->location===$anchor,'reply opens the correct page and post anchor');
            $last=$member->request($anchor);
            check($posts($last)===[12] && str_contains($last,'A fresh note on page two.'),'reply is visible at its anchor');
            $guest->request('?p=jump&id=12',null,303);
            check($guest->location===$anchor,'guest jump uses the same topic page size');
            check($posts($owner->request('?p=topic&id=1&page=2'))===[11,12],'administrator pagination includes hidden posts');
            $owner->action('general-settings',['posts_per_page'=>'20','online_minutes'=>'15','zone'=>'UTC']+$values);
            $member->request('?p=jump&id=12',null,303);
            check($member->location==='?p=topic&id=1&page=1#post-12','jump recalculated after increasing page size');
            $merged=$member->request('?p=topic&id=1&page=2');
            check($posts($merged)===[...$ten,12] && str_contains($merged,'Jan 1, 2024'),'stale bookmark clamps and UTC date returns');
            check(str_contains($member->request('?p=members&filter=online'),'Earlier'),'fifteen-minute online window');

            $owner->action('general-settings',['maintenance'=>'1','posts_per_page'=>'50','online_minutes'=>'60']+$values);
            check(setting('maintenance')==='1','maintenance is enabled');
            foreach ([$guest,$member,$moderator] as $visitor) {
                $paused=$visitor->request('',null,503);
                check(str_contains($paused,$escaped($notice)) && !str_contains($paused,'<strong>thanks</strong>'),'maintenance message is escaped');
                foreach (['topic&id=1','jump&id=12','register','general','file&id=1','preview&id=1'] as $route) {
                    $visitor->request('?p='.$route,null,503);
                }
                $visitor->request('?p=login');
            }
            $member->action('reply',['id'=>1,'body'=>'This should remain unsent.'],503);
            $guest->action('register',['name'=>'Sample','email'=>'sample@example.test','password'=>$password],503);
            check(value('SELECT count(*) FROM posts')===12 && value('SELECT count(*) FROM users')===5,'maintenance prevents publishing and registration');
            $member->action('logout');
            $owner->request('?p=admin');
            $owner->request('?p=general');
            $owner->request('?p=topic&id=1');

            // The operator must be able to get back in even after a session
            // expires while the site is offline. Exercise real two-step login.
            $backup=new TestClient($origin);
            $backup->request('?p=login');
            $backup->action('login',['email'=>'backup@example.test','password'=>$password]);
            check($backup->location==='?p=second','second-factor challenge reachable during maintenance');
            $backup->request('?p=second');
            $backup->action('second',['code'=>TwoStep::code($seed,intdiv(time(),30))]);
            $backup->unlockAdmin($password);
            $backup->request('?p=general');
            $backup->action('general-settings',['posts_per_page'=>'30','online_minutes'=>'30','announcement'=>'']+$values);
            check(setting('maintenance')==='0' && setting('announcement')==='' && setting('posts_per_page')==='30'
                && setting('online_minutes')==='30','second administrator can restore service');
            $home=$guest->request();
            check(!str_contains($home,$escaped($announcement)) && !str_contains($home,$escaped($notice)),'cleared notices disappear');
            $member->request('?p=settings',null,403);
            $guest->request('?p=topic&id=1');
            $moderator->request('?p=general',null,403);
        });
        verifyDatabase();
        echo "General settings, maintenance and topic paging passed.\n";
    } finally {
        $db=$previous;
        foreach ($restore as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-general-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create a temporary settings fixture.');
    try {
        adminSettingsTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
