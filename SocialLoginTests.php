<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||realpath($_SERVER['SCRIPT_FILENAME']??'')!==__FILE__) {http_response_code(404);exit;}

// Run php SocialLoginTests.php beside the release sources. Only the disposable
// copy has a simulated provider. All HTTP requests go to a random loopback port.
umask(0077);
ini_set('zend.exception_ignore_args','1');
foreach (getenv() as $key=>$value) if (str_starts_with(strtoupper($key),'CX_')) putenv($key);
$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-social-'.bin2hex(random_bytes(12));
if (!mkdir($root,0700)) throw new RuntimeException('Temporary folder unavailable.');

function socialPrep(bool $ok,string $step): void {
    if (!$ok) throw new RuntimeException('Social fixture unavailable. '.$step);
}

function socialFixture(string $dir): void {
    // Use the release inventory so the offline fixture follows new runtime
    // dependencies without copying local installation data or provider code.
    $files=json_decode(file_get_contents(__DIR__.'/ReleaseFiles.json'),true,4,JSON_THROW_ON_ERROR);
    foreach (array_keys($files) as $name) {
        if (!preg_match('/^[A-Za-z0-9_-]+\.(?:php|sql|css|js|svg)$/D',$name)
            || str_ends_with($name,'Tests.php') || strcasecmp($name,'ProviderClient.php')===0) continue;
        $file=__DIR__.'/'.$name;
        socialPrep(is_file($file) && !is_link($file) && copy($file,$dir.'/'.$name),'copy fixture source '.$name);
    }
    // Exercise real configuration and account binding. Replace everything
    // from browser authorization onward so no provider request is possible.
    $source=file_get_contents(__DIR__.'/ProviderClient.php');
    $start=strpos($source,'    public static function authorize(');
    socialPrep($start!==false,'find authorization boundary');
    $standIn=substr($source,0,$start).<<<'PROVIDER'
    public static function authorize(string $provider,string $redirect,string $state,string $verifier,string $client): string {
        self::checkFlow($provider,$redirect,$verifier,$client);
        ensure($redirect==='https://forum.example.test/?p=oauth-return&provider='.$provider,'Unexpected callback.',403);
        ensure(preg_match('/^[a-f0-9]{64}$/D',$state) && preg_match('/^[a-f0-9]{64}$/D',$verifier) && $state!==$verifier,
            'Missing request binding.',403);
        // An opaque receipt lets the test verify that the same verifier and
        // callback are used at both steps, without sending anything externally.
        return 'https://provider.example.test/authorize?state='.$state.'&ticket='.hash('sha256',$redirect.$verifier);
    }
    public static function identity(string $provider,string $redirect,string $code,string $verifier,string $client): array {
        self::checkFlow($provider,$redirect,$verifier,$client);
        $parts=explode('-',$code);
        ensure(count($parts)===2 && ctype_digit($parts[0]) && hash_equals(hash('sha256',$redirect.$verifier),$parts[1]),
            'Unexpected provider code.',403);
        // A changed subject may present the same email. It must not inherit a login.
        return ['subject'=>$parts[0],'email'=>match($provider) {
            'google'=>'writer@example.test','facebook'=>'applicant@example.test','github'=>''
        }];
    }
}
PROVIDER;
    socialPrep(!str_contains($standIn,'curl_exec('),'exclude provider transport');
    socialPrep(file_put_contents($dir.'/ProviderClient.php',$standIn)===strlen($standIn),'install offline fixture');
    socialPrep(mkdir($dir.'/private',0700),'create private fixture');
    putenv('CX_DATA='.$dir.'/private');
    putenv('CX_DB_DRIVER=sqlite');
    putenv('CX_HTTPS=1');
    putenv('CX_CAPTCHA_MODE=off');
    $process=proc_open([PHP_BINARY,$dir.'/console.php','build'],[1=>['pipe','w'],2=>['redirect',1]],$pipes,$dir,null,['bypass_shell'=>true]);
    socialPrep(is_resource($process),'start asset build');
    $log=stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    socialPrep(proc_close($process)===0 && !preg_match('/PHP (?:Warning|Fatal|Notice|Deprecated)/',$log),'fixture asset build');
}

final class SocialBrowser {
    public string $cookie='';
    public string $token='';
    public string $next='';
    public function __construct(private string $origin) {}
    public function get(string $path,int $expect=200): string {return $this->request($path,null,$expect);}
    public function post(string $action,#[SensitiveParameter] array $data=[],int $expect=303): string {
        check($this->token!=='','form token issued');
        return $this->request('',['action'=>$action]+$data+['csrf'=>$this->token],$expect);
    }
    private function request(#[SensitiveParameter] string $path,#[SensitiveParameter] ?array $data,int $expect): string {
        check($path==='' || str_starts_with($path,'?p='),'only local forum routes');
        $ch=curl_init($this->origin.'/'.$path);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true,CURLOPT_COOKIE=>$this->cookie,
            CURLOPT_HTTPHEADER=>['Host: forum.example.test','Expect:'],CURLOPT_PROXY=>'',CURLOPT_CONNECTTIMEOUT=>4,
            CURLOPT_TIMEOUT=>15,CURLOPT_FOLLOWLOCATION=>false]);
        if ($data!==null) curl_setopt($ch,CURLOPT_POSTFIELDS,$data);
        $response=curl_exec($ch);
        check(is_string($response),'HTTP connection');
        $length=curl_getinfo($ch,CURLINFO_HEADER_SIZE);
        $headers=substr($response,0,$length);
        $body=substr($response,$length);
        $code=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
        $step=$data['action']??explode('&',$path)[0];
        check($code===$expect,"$step expected HTTP $expect, received $code");
        if (preg_match('/^Set-Cookie: (__Host-communityex=[^;]+);/mi',$headers,$m)) {
            check((bool)preg_match('/^Set-Cookie: __Host-communityex=.*; secure; HttpOnly; SameSite=Lax/mi',$headers),'protected session cookie');
            $this->cookie=$m[1];
        }
        if (preg_match('/name="csrf" value="([a-f0-9]{64})"/',$body,$m)) $this->token=$m[1];
        $this->next=preg_match('~^Location: \./([^\r\n]*)~mi',$headers,$m)?$m[1]:'';
        if ($code===303) check(str_contains($headers,'Location: ./'),'local redirect only');
        return $body;
    }
    public function start(string $provider,string $purpose='login',#[SensitiveParameter] string $password='',string $download=''): array {
        if ($purpose==='login' || $purpose==='register') {
            $register=$purpose==='register';
            $page=$this->get('?p='.$purpose.($download!==''?'&next=download&id='.rawurlencode($download):''));
            $data=[$register?'provider':'identity_login'=>$provider];
            if ($download!=='') {
                // Registration has two forms. Either choice must preserve a valid listing.
                $fields=substr_count($page,'name="return_download" value="'.$download.'"');
                check($fields===(ctype_digit($download)?($register?2:1):0),'local listing on provider forms');
                $data['return_download']=$download;
            }
            $this->post($register?'social-register':'login',$data);
        } else {
            $this->get('?p=settings');
            $this->post('social-link',['provider'=>$provider,'password'=>$password]);
        }
        check($this->next==='?p=oauth-continue','continue on local site');
        $page=$this->get($this->next);
        check((bool)preg_match('~href="(https://provider\.example\.test/authorize\?[^"]+)"~',$page,$m),'continue with synthetic provider');
        parse_str(parse_url(html_entity_decode($m[1],ENT_QUOTES|ENT_HTML5,'UTF-8'),PHP_URL_QUERY),$params);
        check(isset($params['state'],$params['ticket']),'authorization round trip');
        return $params+['provider'=>$provider];
    }
    public function finish(array $flow,int $subject,int $expect=303): void {
        $this->get('?'.http_build_query(['p'=>'oauth-return','provider'=>$flow['provider'],
            'state'=>$flow['state'],'code'=>$subject.'-'.$flow['ticket']]),$expect);
    }
    public function expectListing(): void {
        check($this->next==='?p=downloads&id=73','return to the local listing after authentication');
        check(str_contains($this->get($this->next),'Member handbook'),'signed-in member can read the listing');
    }
    public function localSession(callable $run): void {
        // This process owns its isolated test data. Open just this test client's
        // session to simulate time passing or supply an in-memory mail adapter.
        $id=explode('=',$this->cookie,2)[1]??'';
        check(preg_match('/^[a-z0-9,-]+$/iD',$id)===1,'fixture session identifier');
        session_id($id);
        check(session_start(['cache_limiter'=>'','save_path'=>dataDir().'/sessions']),'read local session');
        try {$run();}
        finally {session_write_close();}
    }
}

function socialSetupReview(string $origin,string $pass): void {
    $form=['zone'=>'UTC','posts_per_page'=>'20','online_minutes'=>'15','oauth_form'=>'1'];
    $google='1234-fixture.apps.googleusercontent.com';
    $github='Ov23FixtureClient123';
    $admin=new SocialBrowser($origin);
    $admin->get('?p=login');
    $admin->post('login',['email'=>'admin@example.test','password'=>$pass]);
    $admin->get('?p=admin');
    $admin->post('general-settings',$form+['oauth_google_id'=>$google],403);
    $admin->post('admin-unlock',['password'=>$pass]);
    $panel=$admin->get('?p=general');
    check(str_contains($panel,'name="oauth_google_id"') && str_contains($panel,'name="oauth_github_id"')
        && str_contains($panel,'CX_OAUTH_GITHUB_SECRET</code> · missing'),'editable IDs and specific missing credential');
    check(!str_contains($panel,'name="oauth_facebook_id"') && str_contains($panel,'CX_OAUTH_FACEBOOK_ID')
        && !str_contains($panel,getenv('CX_OAUTH_FACEBOOK_ID')) && !str_contains($panel,'fixture-secret-'),'server values hidden');
    $admin->post('general-settings',$form+['oauth_facebook_id'=>'99999'],403);
    foreach (['<bad>',str_repeat('a',257),'private-string'] as $bad)
        $admin->post('general-settings',$form+['oauth_google_id'=>$bad],422);
    foreach (['ghp_secret',str_repeat('a',40)] as $bad)
        $admin->post('general-settings',$form+['oauth_github_id'=>$bad],422);
    $admin->post('general-settings',$form+['oauth_google'=>'on'],422);
    $admin->post('general-settings',$form+['oauth_google'=>'on','oauth_google_id'=>$google,'seo_url'=>''],422);
    $admin->post('general-settings',$form+['oauth_google_id'=>$google,'oauth_github_id'=>$github,'oauth_github'=>'on'],422);
    check(!setting('social_google_id') && !setting('social_github_id') && !setting('social_facebook_id')
        && !setting('social_providers'),'failed setup cannot save partial configuration');
    $admin->post('general-settings',$form+['oauth_google_id'=>$google,'oauth_google'=>'on','oauth_github_id'=>$github]);
    check(setting('social_google_id')===$google && setting('social_github_id')===$github && setting('social_providers')==='google',
        'can enable a new ID and stage another before its secret is set');
    check(!value("SELECT 1 FROM settings WHERE value LIKE '%fixture-secret-%'") &&
        !value("SELECT 1 FROM audit WHERE event LIKE '%fixture-secret-%' OR event LIKE '%fixture.apps.googleusercontent.com%'"),
        'logs and settings do not record secrets and audits omit ID values');
    $panel=$admin->get('?p=general');
    check(!str_contains($panel,'name="oauth_google_id"') && str_contains($panel,'name="oauth_github_id" value="'.$github.'"'),
        'active IDs locked and staged IDs editable');
    $admin->post('general-settings',$form+['oauth_google_id'=>''],403);
    check(setting('social_providers')==='google','a stale submission cannot disable or change an active provider');
    $visitor=new SocialBrowser($origin);
    $oldFlow=$visitor->start('google');
    $admin->post('general-settings',$form);
    $admin->post('general-settings',$form+['oauth_google_id'=>'5678-other.apps.googleusercontent.com','oauth_google'=>'on']);
    $visitor->finish($oldFlow,100,403);
    $admin->post('general-settings',$form);
    query('DELETE FROM limits');
}

function socialBoundaries(string $origin): void {
    $visitor=new SocialBrowser($origin);
    $html=$visitor->get('?p=login');
    check(!str_contains($html,'identity_login'),'providers disabled initially');
    $visitor->post('login',['identity_login'=>'google'],403);
    configure('social_providers','google,facebook,github');
    $html=$visitor->get('?p=login');
    foreach (['google','facebook','github'] as $p)
        check(str_contains($html,'value="'.$p.'"'),'enabled option '.$p);
    $visitor->post('login',['identity_login'=>'google','csrf'=>'expired'],403);
    $visitor->post('social-register',['provider'=>'google'],403);
    $flow=$visitor->start('google');
    $other=new SocialBrowser($origin);
    $other->get('?p=login');
    $other->finish($flow,100,403);
    $visitor->finish(['state'=>str_repeat('0',64)]+$flow,100,403);
    $flow=$visitor->start('github');
    $visitor->localSession(static function() {
        check(isset($_SESSION['oauth']['until']),'authorization expiry recorded');
        $_SESSION['oauth']['until']=time()-1;
    });
    $visitor->finish($flow,100,403);
    $flow=$visitor->start('google');
    $visitor->finish(['provider'=>'facebook']+$flow,100,403);
    $flow=$visitor->start('facebook');
    configure('social_providers','google,github');
    $visitor->finish($flow,100,403);
    configure('social_providers','google,facebook,github');
    $flow=$visitor->start('github');
    configure('seo_url','https://forum.example.test/moved/');
    $visitor->finish($flow,100,403);
    configure('seo_url','https://forum.example.test/');
    $visitor->get('?p=settings',403);
    check((int)value('SELECT count(*) FROM social_accounts')===0,'failed authorizations wrote no identities');
}

function socialRegistration(string $origin,string $pass): int {
    configure('registration','open');
    configure('activation','direct');
    configure('privacy_required','1');
    $new=new SocialBrowser($origin);
    $new->get('?p=downloads&id=73',404);
    $flow=$new->start('google','register',download:'73');
    $new->finish($flow,100);
    check($new->next==='?p=register&next=download&id=73','complete registration through normal form');
    $html=$new->get($new->next);
    check(str_contains($html,'name="return_download" value="73"'),'provider callback retains the listing on the completion form');
    check(str_contains($html,'name="social_finish"') && str_contains($html,'writer@example.test'),'provider email offered and proof required');
    check((bool)preg_match('/name="policy_stamp" value="([^"]+)"/',$html,$stamp),'notice revision');
    $registration=['name'=>'Writer','email'=>'writer@example.test','password'=>$pass,'social_finish'=>'1','policy_stamp'=>$stamp[1],
        'return_download'=>'73'];
    $new->post('register',$registration,422);
    check(!value("SELECT 1 FROM users WHERE name='Writer'"),'notice acceptance is mandatory');
    $registration['accept_privacy']='1';
    $new->post('register',['contact_site'=>'robot']+$registration,422);
    check(!value('SELECT 1 FROM social_accounts'),'spam screening precedes account creation');
    $before=$new->cookie;
    $new->post('register',$registration);
    check($new->cookie!==$before,'registration rotates the session');
    $new->expectListing();
    $uid=(int)value("SELECT id FROM users WHERE name='Writer'");
    check($uid>0 && (int)value("SELECT owner_id FROM social_accounts WHERE provider='google'")===$uid,'provider bound to the new user');
    check(str_contains($new->get('?p=settings'),'Disconnect Google'),'new member controls its connection');
    $new->finish($flow,100,403);
    configure('privacy_required','0');
    return $uid;
}

function socialSignIn(string $origin,string $pass,int $uid): void {
    // Each set of cases starts with an independent rate-limit budget.
    query('DELETE FROM limits');
    $guest=new SocialBrowser($origin);
    $guest->finish($guest->start('google'),999,403);
    $guest->finish($guest->start('facebook'),100,403);
    $guest->get('?p=settings',403);
    $guest->finish($guest->start('google','register'),100,403);
    check((int)value('SELECT count(*) FROM social_accounts')===1,'email, provider or subject mismatch cannot attach accounts');
    query('UPDATE users SET blocked=1 WHERE id=?',[$uid]);
    $guest->finish($guest->start('google'),100,403);
    query('UPDATE users SET blocked=0 WHERE id=?',[$uid]);
    $flow=$guest->start('google',download:'73&extra=1');
    $before=$guest->cookie;
    $guest->finish($flow,100);
    check($guest->next==='','ignore malformed return destinations even if submitted directly');
    check($guest->cookie!==$before,'provider sign-in rotates the session');
    $settings=$guest->get('?p=settings');
    check(str_contains($settings,'Connect GitHub'),'connection controls');
    $guest->get('?p=admin',403);
    $guest->post('social-link',['provider'=>'github','password'=>'wrong'],403);
    $guest->post('social-link',['provider'=>'github','password'=>$pass,'csrf'=>'expired'],403);
    $guest->finish($guest->start('github','link',$pass),100);
    check($guest->next==='?p=settings#connected','linked account redirect');
    check(str_contains($guest->get('?p=settings'),'Disconnect GitHub'),'link succeeds without provider email');
    $other=new SocialBrowser($origin);
    $access=$other->start('github',download:'74');
    $other->finish($access,100);
    check($other->next==='?p=downloads&id=74','provider cannot select the destination');
    $other->get($other->next,404);
    $other->get('?p=settings');
    $other->finish($access,100,403);
    $other->post('social-unlink',['provider'=>'github','password'=>'wrong'],403);
    check((int)value('SELECT count(*) FROM social_accounts')===2,'password required before unlinking');
    $before=$other->cookie;
    $other->post('social-unlink',['provider'=>'github','password'=>$pass]);
    check($other->cookie!==$before && $other->next==='?p=settings#connected','disconnect rotates current session');
    $other->get('?p=settings');
    $guest->get('?p=settings',403);
    $fresh=new SocialBrowser($origin);
    $fresh->finish($fresh->start('github'),100,403);
    check((int)value('SELECT count(*) FROM social_accounts')===1,'disconnect revokes access');

    $seed=random_bytes(20);
    add('two_step',['user'=>$uid,'secret'=>TwoStep::seal($uid,'seed',$seed,true)]);
    $fresh->finish($fresh->start('google',download:'73'),100);
    check($fresh->next==='?p=second','provider sign-in preserves two-step verification');
    $fresh->get('?p=settings',403);
    $fresh->get('?p=second');
    $fresh->post('second',['code'=>'invalid'],403);
    $fresh->post('second',['code'=>TwoStep::code($seed,intdiv(time(),30))]);
    $fresh->expectListing();
    $fresh->get('?p=settings');
}

function socialReview(string $origin,string $pass): void {
    query('DELETE FROM limits');
    configure('activation','review');
    $admin=new SocialBrowser($origin);
    $admin->get('?p=login');
    $admin->post('login',['email'=>'admin@example.test','password'=>$pass]);
    $admin->get('?p=admin');
    $admin->post('admin-unlock',['password'=>$pass]);
    $panel=$admin->get('?p=general');
    check(str_contains($panel,'name="oauth_form"') && str_contains($panel,'name="oauth_google" checked')
        && str_contains($panel,'oauth-return&amp;provider=facebook'),'administrator can see explicit callback and enabled providers');
    $form=['zone'=>'UTC','posts_per_page'=>'20','online_minutes'=>'15','oauth_form'=>'1'];
    $admin->post('general-settings',$form+['oauth_google'=>'on']);
    check(setting('social_providers')==='google','administrator can restrict providers');
    $visitor=new SocialBrowser($origin);
    $page=$visitor->get('?p=login');
    check(str_contains($page,'Sign in with Google') && !str_contains($page,'Sign in with Facebook'),'login reflects chosen providers');
    $visitor->post('general-settings',$form,403);
    $admin->post('general-settings',$form);
    check(!str_contains($visitor->get('?p=register'),'social-register'),'disabled provider registration hidden');
    $admin->post('general-settings',$form+['oauth_google_id'=>'replacement.apps.googleusercontent.com'],403);
    check(setting('social_google_id')==='5678-other.apps.googleusercontent.com' &&
        !str_contains($admin->get('?p=general'),'name="oauth_google_id"'),'member links protect the ID even while disabled');
    $admin->post('general-settings',$form+['oauth_google'=>'on','oauth_facebook'=>'on','oauth_github'=>'on']);
    check(setting('social_providers')==='google,facebook,github','provider controls restored');
    $pending=new SocialBrowser($origin);
    foreach (['reject-signup','approve-signup'] as $i=>$action) {
        $subject=200+$i;
        $pending->finish($pending->start('facebook','register'),$subject);
        $pending->get('?p=register');
        $pending->post('register',['social_finish'=>'1','name'=>'Applicant','email'=>'applicant@example.test','password'=>$pass]);
        $request=value("SELECT id FROM registration_requests WHERE name='Applicant'");
        check($request && value("SELECT 1 FROM social_accounts WHERE request_id=? AND owner_id IS NULL",[$request]),
            'pending registration holds a reserved identity');
        if (!$i) {
            $admin->post('general-settings',$form+['oauth_google'=>'on']);
            $admin->post('general-settings',$form+['oauth_facebook_id'=>'90210'],403);
            check(!str_contains($admin->get('?p=general'),'name="oauth_facebook_id"'),'pending registrations lock the app ID');
            $admin->post('general-settings',$form+['oauth_google'=>'on','oauth_facebook'=>'on','oauth_github'=>'on']);
        }
        $pending->finish($pending->start('facebook'),$subject,403);
        $page=$admin->get('?p=guard');
        check((bool)preg_match('/name="review_key" value="([0-9a-f]{64})"/',$page,$review),'administrator approval form');
        $admin->post($action,['id'=>$request,'review_key'=>$review[1]]);
        check(!value("SELECT 1 FROM social_accounts WHERE request_id IS NOT NULL"),'no pending mapping after review');
        if (!$i) {
            check(!value("SELECT 1 FROM social_accounts WHERE provider='facebook'"),'rejection releases the reserved identity');
            $admin->post('general-settings',$form+['oauth_google'=>'on']);
            check(str_contains($admin->get('?p=general'),'name="oauth_facebook_id"'),'ID unlocked after last reservation is removed');
            $admin->post('general-settings',$form+['oauth_facebook_id'=>'90210','oauth_google'=>'on','oauth_facebook'=>'on','oauth_github'=>'on']);
        }
    }
    $pending->finish($pending->start('facebook'),200,403);
    $pending->finish($pending->start('facebook',download:'73'),201);
    $pending->expectListing();
    check(str_contains($pending->get('?p=settings'),'Disconnect Facebook'),'only the approved profile grants access');
}

function socialConfirmation(string $origin,string $pass): void {
    global $secure;
    query('DELETE FROM limits');
    configure('activation','email');
    $secure=true;
    $_SERVER['HTTP_HOST']='forum.example.test';
    $_SERVER['REMOTE_ADDR']='127.0.0.1';
    $signup=new SocialBrowser($origin);
    $signup->finish($signup->start('github','register',download:'73'),300);
    check($signup->next==='?p=register&next=download&id=73','GitHub signup preserves the listing through the callback');
    $signup->get($signup->next);
    $received='';
    $signup->localSession(static function()use($pass,&$received) {
        $_POST=['name'=>'Reader','social_finish'=>'1','return_download'=>'73'];
        $next=registerMember('reader@example.test',$pass,static function($address,$code)use(&$received) {
            $received=$code;
            return $address==='reader@example.test';
        });
        check($next==='?p=confirm' && $received!=='','mailbox confirmation required');
        $_POST=[];
    });
    $reader=new SocialBrowser($origin);
    $reader->finish($reader->start('github'),300,403);
    $signup->get('?p=confirm');
    $signup->post('confirm',['code'=>'wrong'],403);
    $signup->post('confirm',['code'=>$received]);
    $signup->expectListing();
    $reader->finish($reader->start('github'),300);
    check(str_contains($reader->get('?p=settings'),'Disconnect GitHub'),'confirmed member can use provider');
    $reader->finish($reader->start('google','link',$pass),100,403);
    check((int)value("SELECT count(*) FROM social_accounts WHERE provider='google'")===1,'another member cannot claim an existing connection');
}

function socialChallenge(string $origin): void {
    // Unconfigured verification must fail closed before provider requests begin.
    $guest=new SocialBrowser($origin);
    $guest->get('?p=login');
    $guest->post('login',['identity_login'=>'google'],503);
    $guest->get('?p=oauth-continue',403);
}

try {
    socialFixture($root);
    require_once $root.'/tests.php';
    require_once $root.'/SocialLogin.php';
    require_once $root.'/TwoStep.php';
    require_once $root.'/Actions.php';
    require_once $root.'/Accounts.php';
    require_once $root.'/GeneralSettings.php';
    check(dataDir()===$root.'/private','isolated data location');
    $db=connect(true);
    SocialLogin::install();
    SocialLogin::install();
    check(setting('social_schema')==='1','optional schema installation is idempotent');
    configure('seo_url','https://forum.example.test/');
    configure('registration','closed');
    $pass=bin2hex(random_bytes(20));
    add('users',['name'=>'Admin','role'=>'admin','email'=>'admin@example.test','password'=>passwordFor($pass),'joined'=>time()]);
    $category=add('collections',['name'=>'Library','access'=>'members']);
    foreach ([73=>'Member handbook',74=>'Hidden handbook'] as $id=>$title)
        add('downloads',['id'=>$id,'title'=>$title,'collection'=>$category,'description'=>'Offline fixture',
            'created'=>1,'updated'=>1,'hidden'=>(int)($id===74)]);
    putenv('CX_OAUTH_FACEBOOK_ID=309857124012');
    putenv('CX_OAUTH_FACEBOOK_SECRET=fixture-secret-facebook');
    putenv('CX_OAUTH_GOOGLE_SECRET=fixture-secret-google');
    withServer($root,static fn(string $origin)=>socialSetupReview($origin,$pass));
    $bound=ProviderClient::clientKey('google');
    check($bound===hash('sha256',"google\0".setting('social_google_id')),'client fingerprint uses the saved public ID');
    putenv('CX_OAUTH_GOOGLE_ID=invalid id');
    check(!ProviderClient::ready('google'),'invalid server override cannot fall back to a stored client');
    putenv('CX_OAUTH_GOOGLE_ID=other-server.apps.googleusercontent.com');
    check(ProviderClient::clientKey('google')!==$bound,'server ID takes precedence');
    try {
        ProviderClient::authorize('google','https://forum.example.test/?p=oauth-return&provider=google',
            bin2hex(random_bytes(32)),bin2hex(random_bytes(32)),$bound);
        check(false,'an obsolete app cannot be used for a provider request');
    } catch (Problem $error) {
        check($error->getCode()===403,'the credentials used for the request must still match the pending application');
    }
    putenv('CX_OAUTH_GOOGLE_ID');
    putenv('CX_OAUTH_GOOGLE_SECRET=fixture-secret-rotated');
    check(ProviderClient::clientKey('google')===$bound,'secret rotation leaves database-configured bindings intact');
    putenv('CX_OAUTH_GITHUB_SECRET=fixture-secret-github');
    putenv('CX_OAUTH_FACEBOOK_ID');
    configure('social_facebook_id','309857124012');
    $admin=true;
    foreach (['CX_LOCAL_ONLY=1','CX_SECURITY_PROFILE=restricted'] as $mode) {
        putenv($mode);
        ob_start();
        SocialLogin::admin();
        check(!str_contains(ob_get_clean(),'name="oauth_form"'),'limited installations hide provider controls');
        try {
            SocialLogin::settings(seoSiteUrl());
            check(false,'limited mode must reject settings changes');
        } catch (Problem $error) {
            check($error->getCode()===403,'limited mode rejects provider changes');
        }
        putenv(explode('=',$mode)[0]);
    }
    $admin=false;
    withServer($root,static function(string $origin) use ($pass): void {
        socialBoundaries($origin);
        $uid=socialRegistration($origin,$pass);
        socialSignIn($origin,$pass,$uid);
        socialReview($origin,$pass);
        socialConfirmation($origin,$pass);
    });
    putenv('CX_CAPTCHA_MODE=turnstile');
    putenv('CX_CHALLENGE_LOGIN=1');
    withServer($root,socialChallenge(...));
    check((int)value('SELECT SUM(hits) FROM downloads')===0,'social sign-in does not start a transfer');
    check(!rows('PRAGMA foreign_key_check'),'no orphaned identities');
    check(value('PRAGMA integrity_check')==='ok','fixture integrity');
    echo "PASS $checks offline social sign-in checks.\n";
} finally {
    $db=null;
    if (function_exists('clearTestDir')) clearTestDir($root);
    else {
        // Setup failed before tests.php loaded. No subdirectories exist yet
        // beyond the private and build folders made in socialFixture().
        foreach ([$root.'/private',$root.'/public',$root] as $dir) {
            if (!is_dir($dir)) continue;
            foreach (new FilesystemIterator($dir) as $file) if ($file->isFile()) unlink($file->getPathname());
            rmdir($dir);
        }
    }
}
