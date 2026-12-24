<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/LoginIdentity.php';
require_once __DIR__.'/TwoStep.php';

function signInReturnTests(string $site,string $pass,int $reader,int $factor): void {
    $board=add('boards',['name'=>'Open board','access'=>'public']);
    $private=add('boards',['name'=>'Staff board','access'=>'admin']);
    $topic=add('topics',['title'=>'Test topic','board'=>$board,'author'=>$reader,'created'=>1,'updated'=>1]);
    for ($n=1;$n<=PAGE+1;$n++) add('posts',['topic'=>$topic,'author'=>$reader,'created'=>$n,'body'=>'Reply '.$n]);
    $category=add('collections',['name'=>'Samples','access'=>'public']);
    $file=add('downloads',['title'=>'A & B','description'=>'Public listing','collection'=>$category,'created'=>1,'updated'=>1]);
    $code=bin2hex(random_bytes(16));
    add('recovery_codes',['user'=>$factor,'digest'=>TwoStep::recoveryDigest($factor,$code)]);
    configure('flood_login-email_hits','100');
    withServer($site,static function(string $base) use($pass,$board,$private,$topic,$category,$file,$code): void {
        $login=['email'=>'reader@example.test','password'=>$pass];
        $link=static function(string $html):string {
            check((bool)preg_match('~ href="/?\?p=login&amp;return_page=([a-f0-9]{24})"~',$html,$m),'A local sign-in link remembers its page');
            return $m[1];
        };
        $open=static function(TestClient $client,string $key):array {
            $form=$client->request('?p=login&return_page='.$key);
            check(str_contains($form,'name="return_page" value="'.$key.'"'),'Login form accepts this session’s page');
            return ['return_page'=>$key];
        };
        $client=new TestClient($base);
        $url='?p=topic&id='.$topic.'&page=2';
        $topicPage=$client->request($url.'&code=do-not-copy&next=https%3A%2F%2Foutside.test');
        $key=$link($topicPage);
        check(str_contains($topicPage,'?p=login&amp;next=reply&amp;id='.$topic.'&amp;page=2') &&
            stripos($client->headers,'no-store')!==false,'Reply still has its own destination and links are never shared by caches');
        $other=new TestClient($base);
        check(!str_contains($other->request('?p=login&return_page='.$key),'name="return_page"'),'A different session cannot use this link');
        $other->action('login',$login+['return_page'=>'//outside.test/?p=file&id=1']);
        check(str_contains($other->headers,"Location: ./\r"),'An arbitrary return address falls back to the site root');
        $client->request('?p=downloads&id='.$file);
        $fields=$open($client,$key);
        $retry=$client->action('login',['password'=>'incorrect']+$login+$fields,403);
        check(str_contains($retry,'name="return_page" value="'.$key.'"'),'Failed sign-in retains this tab’s destination');
        $client->action('login',$login+$fields);
        check($client->location===$url,'Return to the original topic and page without extra arguments');

        $listing=new TestClient($base);
        $url='?p=downloads&id='.$file.'&filter=review';
        $html=$listing->request($url);
        $key=$link($html);
        check(substr_count($html,'?p=login&amp;return_page='.$key)>=2,'Download navigation and feedback sign-in both return to the listing');
        $listing->action('login',['email'=>'factor@example.test','password'=>$pass]+$open($listing,$key));
        check($listing->location==='?p=second','The return page does not skip two-step verification');
        $listing->request('?p=second');
        $listing->action('second',['code'=>$code]);
        check($listing->location===$url && (int)value('SELECT hits FROM downloads WHERE id=?',[$file])===0,
            'Two-step verification returns to the listing and never transfers the file');
        $list=new TestClient($base);
        $url='?p=downloads&category='.$category.'&q=A%20%26%20B&filter=featured&period=month';
        $fields=$open($list,$link($list->request($url.'&token=drop-me')));
        $list->action('login',$login+$fields);
        check($list->location===$url,'Category, search terms and filters survive without unknown query parameters');
        $denied=new TestClient($base);
        $url='?p=board&id='.$private;
        $key=$link($denied->request($url,null,404));
        $denied->action('login',$login+$open($denied,$key));
        check($denied->location===$url && !str_contains($denied->request($url,null,404),'Staff board'),
            'Access is checked again for a restricted page after sign-in');
        check(!str_contains((new TestClient($base))->request('?p=file&id=1',null,404),'return_page='),
            'A file request cannot become a sign-in destination');

        foreach (['settings','compose&id=2','new&id='.$board,'edit&id=1','inbox&id=4&from=2&page=3'] as $view) {
            $guest=new TestClient($base);
            $url='?p='.$view;
            $key=$link($guest->request($url.'&action=delete&code=discard',null,403));
            $guest->action('login',$login+$open($guest,$key));
            check($guest->location===$url,'Sign-in restores only the member view and permitted fields');
        }
        $chat=new TestClient($base);
        $url='?p=chat&id=7&before=32&filter=help';
        $prompt=$chat->request($url.'&next=discard',null,403);
        check((bool)preg_match('~name="return_page" value="([a-f0-9]{24})"~',$prompt,$match),'Chat keeps the requested room');
        $chat->action('login',$login+['return_page'=>$match[1]]);
        check($chat->location===$url,'Chat sign-in restores the room and search');

        configure('friendly_urls','1');
        $friendly=new TestClient($base);
        $key=$link($friendly->request('topic/'.$topic.'-old-name/page/2/'));
        $friendly->action('login',$login+$open($friendly,$key));
        check(str_contains($friendly->headers,'Location: /topic/'.$topic.'-test-topic/page/2/'),
            'A friendly URL returns to the same page with its current public slug');
    },__DIR__.'/router.php');
}

function loginIdentityTests(string $dir): void {
    global $db;
    $prior=$db??null;
    $site=$dir.'/login-identity-'.bin2hex(random_bytes(8));
    ensure(mkdir($site.'/private',0700,true),'Cannot prepare sign-in fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off',
        'CX_SECURITY_PROFILE'=>'standard','CX_CHALLENGE_LOGIN'=>null,'CX_AUDIT_KEY'=>null,'CX_PASSWORD_IMPORT_KEY'=>null,
        'CX_NOTIFICATION_MAIL'=>null,'CX_IMPORT_ACTIVATION'=>null,'CX_UPLOADS'=>null,'CX_DOWNLOADS'=>null,
        'CX_SCREENSHOTS'=>null,'CX_ATTACHMENT_DIR'=>null] as $key=>$val) {
        $restore[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        configure('registration','open');
        configure('activation','review');
        configure('flood_login-ip_hits','100');
        $pass=bin2hex(random_bytes(18));
        $hash=passwordFor($pass);
        $seed=static fn(string $name,?string $email,array $extra=[]):int=>
            add('users',$extra+['name'=>$name,'email'=>$email,'password'=>$hash,'joined'=>1]);
        $owner=$seed('Owner','owner@example.test',['role'=>'admin']);
        $reader=$seed('Forum Reader','reader@example.test');
        $seed('Inactive','inactive@example.test',['password'=>null]);
        $seed('Blocked','blocked@example.test',['blocked'=>1]);
        $seed('Unassigned',null);
        $seed('Malformed','invalid');
        $seed('Shared','shared@example.test');
        $seed('Other','other@example.test');
        $seed('OTHER@example.test','second@example.test');
        $seed('same@example.test','same@example.test');
        $seed('Limited','quota@example.test');
        $factor=$seed('Two Steps','factor@example.test');
        $recovery=bin2hex(random_bytes(16));
        add('two_step',['user'=>$factor,'secret'=>'fixture']);
        add('recovery_codes',['user'=>$factor,'digest'=>TwoStep::recoveryDigest($factor,$recovery)]);
        add('registration_requests',['name'=>'Awaiting','email'=>'pending@example.test','password'=>$hash,
            'method'=>'review','created'=>time(),'expires'=>time()+600]);

        check(loginIdentityMode()==='email' && array_keys(loginIdentityChoices())===['email','username','either'],'Default and available sign-in modes');
        configure('login_identity','unknown');
        check(loginIdentityMode()==='email','Unknown saved mode falls back to email');
        rejects(fn()=>validateLoginIdentityMode('unknown'),'supported sign-in method');
        foreach (loginIdentityChoices() as $mode=>$_)
            check(validateLoginIdentityMode($mode)===$mode,'Valid administrator sign-in for '.$mode);
        query("UPDATE users SET name='shared@example.test' WHERE id=?",[$owner]);
        rejects(fn()=>validateLoginIdentityMode('username'),'every active administrator');
        check(validateLoginIdentityMode('either')==='either','An unambiguous admin email still works in either mode');
        $seed('owner@example.test','different@example.test');
        rejects(fn()=>validateLoginIdentityMode('either'),'every active administrator');
        query("UPDATE users SET name='Owner' WHERE id=?",[$owner]);
        putenv('CX_SECURITY_PROFILE=restricted');
        rejects(fn()=>validateLoginIdentityMode('username'),'every active administrator');
        add('two_step',['user'=>$owner,'secret'=>'fixture']);
        check(validateLoginIdentityMode('username')==='username','Restricted mode retains the administrator second factor');
        putenv('CX_SECURITY_PROFILE=standard');
        query('DELETE FROM two_step WHERE user=?',[$owner]);

        // NOCASE matches ASCII case within names. Non-ASCII characters must
        // keep distinguishing accounts that SQLite allowed to coexist.
        $upper=$seed('Éva','upper@example.test');
        $lower=$seed('éva','lower@example.test');
        check(loginIdentityUser('ÉVA','username')['id']===$upper && loginIdentityUser('éVA','username')['id']===$lower,
            'Non-ASCII usernames stay distinct');
        check(loginIdentityUser('  FORUM reader  ','either')['id']===$reader,'Whitespace and ASCII case handled consistently');
        check(loginIdentityUser('same@example.test','either')['name']==='same@example.test','Two fields on one row are unambiguous');
        check(loginIdentityUser('other@example.test','username')===null && loginIdentityUser('other@example.test','either')===null,
            'A name matching another mailbox never selects a row in username-enabled modes');
        check(loginIdentityUser('other@example.test','email')['name']==='Other','Email-only mode preserves existing mailbox lookup');

        configure('login_identity','email');
        withServer($site,static function(string $base) use ($pass,$recovery): void {
            $attempt=static function(string $identifier,int $status=303,?string $password=null) use($base,$pass):TestClient {
                $client=new TestClient($base);
                $client->request('?p=login');
                $before=$client->cookie;
                $result=$client->action('login',['email'=>$identifier,'password'=>$password??$pass],$status);
                if ($status===303) check($client->cookie!==$before,'Login rotates the session');
                if ($status===403 || $status===429) {
                    check(str_contains($result,'id="login-error" role="alert"') && str_contains($result,'name="action" value="login"')
                        && str_contains($result,'name="email" value="'.htmlspecialchars(trim($identifier),ENT_QUOTES,'UTF-8').'"')
                        && !str_contains($result,$password??$pass),'Failed sign-in preserves the identifier only, including during throttling');
                }
                if ($status===403) {
                    check(str_contains($result,'Sign-in details were not accepted.'),'All unavailable accounts use the same refusal');
                    $client->request('?p=settings',null,403);
                }
                return $client;
            };
            $form=new TestClient($base);
            check(str_contains($form->request('?p=login'),'type="email" name="email"'),'Original email input retained');
            check(str_contains($form->request('?p=login&next=new&id=0'),'name="new" value="0"'),'A new topic can start at the board chooser');
            check(!str_contains($form->request('?p=login'),'Moved here from another forum?'),'No migration banner on a new site');
            $invalid=['email'=>'sample@example.test','password'=>bin2hex(random_bytes(20))];
            $html=$form->request('',['action'=>'login','csrf'=>'stale']+$invalid,403);
            check(!str_contains($html,'login-error') && !str_contains($html,$invalid['email']) && !str_contains($html,$invalid['password']),
                'CSRF failures never reflect submitted form values');
            $html=$form->action('login',['email'=>str_repeat('z',255),'password'=>$invalid['password']],422);
            check(str_contains($html,'id="login-error"') && !str_contains($html,str_repeat('z',255)) && !str_contains($html,$invalid['password']),
                'Oversized identifiers are discarded on the retry form');
            foreach ([
                [['reply'=>'23','page'=>'4'],'?p=topic&id=23&page=4#reply'],
                [['new'=>'15'],'?p=new&id=15'],
                [['new'=>'0'],'?p=new&id=0'],
                [['return_download'=>'36'],'?p=downloads&id=36']
            ] as [$destination,$expected]) {
                $retry=new TestClient($base);
                $retry->request('?p=login');
                $token=$retry->csrf;
                $html=$retry->action('login',['email'=>'reader@example.test','password'=>$invalid['password']]+$destination,403);
                check(str_contains($html,'name="csrf" value="'.$token.'"') && $retry->location===''
                    && str_contains($html,'aria-describedby="login-error"') && !str_contains($html,$invalid['password'])
                    && stripos($retry->headers,'no-store')!==false,'The retry is rendered immediately with the existing CSRF token');
                preg_match_all('~name="(reply|new|page|return_download)" value="([0-9]+)"~',$html,$hidden);
                $fields=array_combine($hidden[1],$hidden[2]);
                check($fields===$destination,'Only the requested local destination is kept');
                $retry->action('login',['email'=>'reader@example.test','password'=>$pass]+$fields);
                check($retry->location===$expected,'A successful retry returns to the intended destination');
            }
            add('imports',['source'=>'mysql-backup','version'=>5,'digest'=>str_repeat('a',64),'completed'=>time()]);
            $report=static fn(array $counts)=>json_encode(['Sign-ins'=>['status'=>'included','counts'=>$counts]],JSON_THROW_ON_ERROR);
            configure('invision_report',$report(['held'=>7,'installer'=>1,'members'=>0]));
            check(str_contains($form->request('?p=login'),'Moved here from another forum?'),'Held accounts alone do not imply a direct transfer');
            foreach (['members','administrators','moderators'] as $role) {
                configure('invision_report',$report([$role=>1,'held'=>7]));
                $normal=$form->request('?p=login');
                check(!str_contains($normal,'Moved here from another forum?') && !str_contains($normal,'did not transfer')
                    && str_contains($normal,'type="password"') && str_contains($normal,'type="email" name="email"'),'Normal sign-in after direct transfer');
            }
            query("DELETE FROM imports WHERE source='mysql-backup'");
            query("DELETE FROM settings WHERE name='invision_report'");
            $attempt('READER@example.test')->request('?p=settings');
            $attempt('Forum Reader',403);
            configure('login_identity','username');
            $page=$form->request('?p=login');
            check(str_contains($page,'Username<input type="text" name="email"') && str_contains($page,'autocomplete="username"'),
                'Username login uses a text input with password-manager hints');
            $unsafe='Reader "<demo> & test';
            $html=$form->action('login',['email'=>$unsafe,'password'=>$invalid['password'],'new'=>'//bad.test',
                'reply'=>'-5','return_download'=>'3x','next'=>'https://bad.test/'],403);
            check(str_contains($html,'name="email" value="Reader &quot;&lt;demo&gt; &amp; test"') && !str_contains($html,$unsafe)
                && !str_contains($html,'bad.test') && !preg_match('~name="(?:reply|new|return_download)"~',$html),
                'Escaped username and invalid destinations cannot alter form markup');
            $fresh=$form->request('?p=login');
            check(!str_contains($fresh,'login-error') && !str_contains($fresh,'&lt;demo&gt;'),'Retry state is request-local');
            check(str_contains($form->request('?p=register'),'type="email" name="email"'),'Registration still requires email');
            $form->action('register',['email'=>'More Readers','name'=>'New User','password'=>$pass],422);
            $attempt('  FORUM READER  ')->request('?p=settings');
            $attempt('reader@example.test',403);
            foreach (['No account','Unassigned','Malformed','Blocked','Awaiting','Inactive','other@example.test'] as $input)
                $attempt($input,403);
            check(!value("SELECT 1 FROM users WHERE name='Awaiting'") &&
                value("SELECT password FROM users WHERE name='Inactive'")===null,'Sign-in never approves or activates pending accounts');
            configure('login_identity','either');
            check(str_contains($form->request('?p=login'),'Email address or username<input type="text"'),'Either choice displayed');
            $attempt('OTHER@example.test',403);
            $attempt('Other')->request('?p=settings');
            $attempt('second@example.test')->request('?p=settings');
            $mfa=$attempt('Two Steps');
            check($mfa->location==='?p=second','Username sign-in still requires a second factor');
            $mfa->request('?p=settings',null,403);
            $mfa->request('?p=second');
            $mfa->action('second',['code'=>$recovery]);
            $mfa->request('?p=settings');
            check(!value('SELECT 1 FROM recovery_codes'),'Recovery codes are consumed once');

            configure('flood_login-email_hits','2');
            $attempt('Limited',403,'invalid synthetic passphrase');
            $attempt('QUOTA@example.test',403,'invalid synthetic passphrase');
            $throttled=$attempt(' LIMITED ',429);
            check(stripos($throttled->headers,'Retry-After:')!==false && (int)value('SELECT hits FROM limits WHERE bucket=?',
                [hash('sha256','login-email:quota@example.test')])===3,'Aliases share the existing mailbox quota across sessions');
        });
        signInReturnTests($site,$pass,$reader,$factor);
        verifyDatabase();
        echo "Sign-in modes, collision handling, administrator protection, two-step access and shared limits passed.\n";
    } finally {
        $db=$prior;
        foreach ($restore as $key=>$value) putenv($value===false?$key:$key.'='.$value);
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    loginIdentityTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
