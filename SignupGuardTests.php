<?php
declare(strict_types=1);
require_once __DIR__.'/SignupGuard.php';

// Exercise policy and the provider protocols with a fake transport.
// Do not connect to a provider or reuse the operator's credentials.
function signupGuardTests(): void {
    global $db;
    $saved=$db??null;
    $db=null;
    $vars=['CX_CAPTCHA_MODE','CX_CHALLENGE_SITE_KEY','CX_CHALLENGE_SECRET','CX_CHALLENGE_HOSTNAME','CX_CHALLENGE_LOGIN','CX_CHALLENGE_SEND_IP',
        'CX_TURNSTILE_SITE_KEY','CX_TURNSTILE_SECRET','CX_RECAPTCHA_SITE_KEY','CX_RECAPTCHA_SECRET',
        'CX_HCAPTCHA_SITE_KEY','CX_HCAPTCHA_SECRET','CX_DATA','CX_DB_DRIVER','CX_HTTPS','CX_SECURITY_PROFILE','CX_AUDIT_KEY'];
    $prior=[];
    foreach ($vars as $key) {
        $prior[$key]=getenv($key);
        putenv($key);
    }
    $server=$_SERVER;
    try {
        $_SERVER['HTTP_HOST']='localhost';
        $_SERVER['REMOTE_ADDR']='127.0.0.1';
        $sent=0;
        $session=static function(string $url,string $body) use (&$sent): array {
            ++$sent;
            return [403,''];
        };
        // A CLI test is outside PHP's local HTTP preview. Forging a local Host
        // header alone should never turn the production requirement off.
        rejects(fn()=>SignupGuard::verify('register',[],$session),'unavailable');
        check(challengeCsp('register')==='' && !str_contains(challengeMarkup('register'),'<script'),'unconfigured guard has no third-party dependency');
        check(challengeMarkup('login')==='' && challengeCsp('login')==='','sign-in optional');
        SignupGuard::verify('login',[],$session);
        foreach (['unknown','0','false','Off'] as $invalid) {
            putenv('CX_CAPTCHA_MODE='.$invalid);
            rejects(fn()=>SignupGuard::verify('register',[],$session),'unavailable');
        }
        putenv('CX_CAPTCHA_MODE=off');
        putenv('CX_CHALLENGE_LOGIN=1');
        check(str_contains(challengeStatus(),'explicitly disabled'),'explicit operator opt-out');
        SignupGuard::verify('register',[],$session);
        SignupGuard::verify('login',[],$session);
        check(!$sent && challengeMarkup('register')==='' && challengeCsp('register')==='','disabled mode sends no requests');
        putenv('CX_CHALLENGE_LOGIN');
        putenv('CX_CAPTCHA_MODE=turnstile');
        rejects(fn()=>SignupGuard::verify('register',[],$session),'unavailable');
        putenv('CX_CHALLENGE_SITE_KEY=fixture-key');
        putenv('CX_CHALLENGE_SECRET=fixture-private');
        rejects(fn()=>SignupGuard::verify('register',[],$session),'unavailable');
        putenv('CX_CHALLENGE_HOSTNAME=https://example.test/path');
        rejects(fn()=>SignupGuard::verify('register',[],$session),'unavailable');
        putenv('CX_CHALLENGE_HOSTNAME=forum.example.test');
        $markup=challengeMarkup('register');
        check(str_contains($markup,'class="cf-turnstile"') && str_contains($markup,'data-action="register"') && str_contains($markup,'data-sitekey="fixture-key"'),'Turnstile markup');
        check(!str_contains($markup.challengeStatus(),'fixture-private'),'operator and widget outputs exclude the private key');
        $csp=challengeCsp('register');
        check(str_starts_with($csp,' https://challenges.cloudflare.com;') && str_contains($csp,'frame-src') && !str_contains($csp,'unsafe-'),'Turnstile CSP');
        check(challengeCsp('home')==='' && challengeMarkup('login')==='' && challengeCsp('login')==='','only challenge pages load scripts');
        foreach ([null,'',' ','abc abc',[],str_repeat('x',2049)] as $v) {
            rejects(fn()=>SignupGuard::verify('register',['cf-turnstile-response'=>$v],$session),'Complete');
        }
        check(!$sent,'reject malformed tokens before transport');
        $form=['cf-turnstile-response'=>'token+&=','name'=>'excluded','email'=>'excluded','password'=>'excluded'];
        $success=['success'=>true,'action'=>'register','hostname'=>'forum.example.test','error-codes'=>[]];
        $request=[];
        $respond=static function(string $url,string $body) use (&$request,$success): array {
            $request=['url'=>$url,'body'=>$body];
            return [200,json_encode($success)];
        };
        SignupGuard::verify('register',$form,$respond);
        check($request['url']==='https://challenges.cloudflare.com/turnstile/v0/siteverify','fixed Cloudflare endpoint');
        check($request['body']==='secret=fixture-private&response=token%2B%26%3D','only URL-encoded verification fields sent');
        foreach ([
            [503,json_encode($success)],[302,json_encode($success)],[200,'not JSON'],[200,'null'],
            [200,'{"success":"true"}'],[200,'[]']
        ] as $response) {
            rejects(fn()=>SignupGuard::verify('register',$form,fn()=>$response),'unavailable');
        }
        rejects(fn()=>SignupGuard::verify('register',$form,fn()=>throw new RuntimeException('fixture-private')),'unavailable');
        foreach ([
            ['success'=>false],['success'=>true],['hostname'=>'wrong.example.test']+$success,
            ['hostname'=>['forum.example.test']]+$success,['action'=>'login']+$success,
            ['error-codes'=>['timeout-or-duplicate']]+$success
        ] as $bad) rejects(fn()=>SignupGuard::verify('register',$form,fn()=>[200,json_encode($bad)]),'failed');
        putenv('CX_CHALLENGE_LOGIN=1');
        check(str_contains(challengeMarkup('login'),'data-action="login"'),'optional login activated');
        rejects(fn()=>SignupGuard::verify('login',$form,$respond),'failed');
        SignupGuard::verify('login',$form,fn()=>[200,json_encode(['action'=>'login']+$success)]);
        putenv('CX_CHALLENGE_SITE_KEY=untrusted" attribute="value');
        check(!str_contains(challengeMarkup('register'),'<script'),'reject invalid site keys');
        putenv('CX_CAPTCHA_MODE=hcaptcha');
        putenv('CX_CHALLENGE_SITE_KEY=fixture-key');
        putenv('CX_CHALLENGE_HOSTNAME');
        $markup=challengeMarkup('register');
        $csp=challengeCsp('register');
        check(str_contains($markup,'class="h-captcha"') && str_contains($markup,'https://js.hcaptcha.com/1/api.js') && !str_contains($markup,'fixture-private'),'hCaptcha widget');
        check(substr_count($csp,'https://hcaptcha.com https://*.hcaptcha.com')===4 && str_contains($csp,'style-src') && !str_contains($csp,'unsafe-'),'hCaptcha scoped CSP');
        rejects(fn()=>SignupGuard::verify('register',$form,$session),'Complete');
        $form['h-captcha-response']='synthetic-token';
        SignupGuard::verify('register',$form,$respond);
        check($request['url']==='https://api.hcaptcha.com/siteverify','fixed hCaptcha endpoint');
        check($request['body']==='secret=fixture-private&response=synthetic-token&sitekey=fixture-key','hCaptcha enforces the expected sitekey');
        SignupGuard::verify('register',$form,fn()=>[200,'{"success":true,"hostname":"not-provided"}']);
        rejects(fn()=>SignupGuard::verify('register',$form,fn()=>[200,'{"success":false}']),'failed');
        putenv('CX_CHALLENGE_SEND_IP=1');
        $_SERVER['REMOTE_ADDR']='192.0.2.1';
        $_SERVER['HTTP_X_FORWARDED_FOR']='198.51.100.1';
        SignupGuard::verify('login',$form,$respond);
        check(str_ends_with($request['body'],'&remoteip=192.0.2.1') && !str_contains($request['body'],'198.51.100.1'),'optional IP uses the actual peer');
        putenv('CX_CHALLENGE_SECRET=0x'.str_repeat('0',40));
        rejects(fn()=>SignupGuard::verify('register',$form,$session),'unavailable');
        putenv('CX_CHALLENGE_SECRET=legacy-secret');
        putenv('CX_CHALLENGE_SEND_IP');
        putenv('CX_CHALLENGE_LOGIN');
        putenv('CX_CAPTCHA_MODE=recaptcha');
        putenv('CX_RECAPTCHA_SITE_KEY=google-public');
        putenv('CX_RECAPTCHA_SECRET=google-private');
        rejects(fn()=>SignupGuard::verify('register',$form,$session),'unavailable');
        putenv('CX_CHALLENGE_HOSTNAME=forum.example.test');
        $markup=challengeMarkup('register');
        $csp=challengeCsp('register');
        check(str_contains($markup,'class="g-recaptcha" data-sitekey="google-public"')
            && str_contains($markup,'https://www.google.com/recaptcha/api.js') && !str_contains($markup,'google-private'),
            'Google checkbox uses only its own public key');
        check(str_contains($csp,'https://www.gstatic.com/recaptcha/') && str_contains($csp,'https://recaptcha.google.com/recaptcha/')
            && str_contains($csp,'connect-src') && !str_contains($csp,'unsafe-') && !str_contains($csp,'cloudflare'),
            'Google script, frame and connection policy');
        rejects(fn()=>SignupGuard::verify('register',$form,$session),'Complete');
        foreach (['',[],str_repeat('x',65537),"line\nbreak"] as $badToken)
            rejects(fn()=>SignupGuard::verify('register',['g-recaptcha-response'=>$badToken],$session),'Complete');
        $form['g-recaptcha-response']='test+&=';
        SignupGuard::verify('register',$form,$respond);
        check($request===['url'=>'https://www.google.com/recaptcha/api/siteverify','body'=>'secret=google-private&response=test%2B%26%3D'],
            'Google receives only its own credentials and checkbox token');
        foreach ([['success'=>true],['hostname'=>'example.test']+$success,['hostname'=>'forum.example.test.']+$success,
            ['hostname'=>'forum.example.test.other']+$success,['hostname'=>null]+$success,['score'=>0.99]+$success,
            ['error-codes'=>['timeout-or-duplicate']]+$success,['error-codes'=>'']+$success] as $bad) {
            rejects(fn()=>SignupGuard::verify('register',$form,fn()=>[200,json_encode($bad)]),'failed');
        }
        SignupGuard::verify('register',$form,fn()=>[200,'{"success":true,"hostname":"FORUM.EXAMPLE.TEST"}']);
        foreach ([[200,'{"success":1}'],[502,'{}'],[200,'invalid']] as $response)
            rejects(fn()=>SignupGuard::verify('register',$form,fn()=>$response),'unavailable');
        putenv('CX_RECAPTCHA_SECRET');
        rejects(fn()=>SignupGuard::verify('register',$form,$session),'unavailable');
        putenv('CX_RECAPTCHA_SECRET=google-private');
        foreach (['6LeIxAcTAAAAAJcZVRqyHh71UMIEGNQ_MXjiZKhI','1x'.str_repeat('0',20).'AA','10000000-ffff-ffff-ffff-000000000001'] as $testKey) {
            putenv('CX_RECAPTCHA_SITE_KEY='.$testKey);
            rejects(fn()=>SignupGuard::verify('register',$form,$session),'unavailable');
        }
        check(!$sent,'no accidental network verification');
        putenv('CX_RECAPTCHA_SITE_KEY=google-public');
        putenv('CX_CAPTCHA_MODE');
        signupGuardHttpTests();
        echo "Signup verification checks passed.\n";
    } finally {
        $db=$saved;
        $_SERVER=$server;
        foreach ($prior as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}

function signupGuardHttpTests(): void {
    global $db;
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-guard-'.bin2hex(random_bytes(12));
    ensure(mkdir($dir,0700),'Cannot create signup guard test directory.');
    try {
        putenv('CX_DATA='.$dir);
        putenv('CX_DB_DRIVER=sqlite');
        putenv('CX_TURNSTILE_SITE_KEY=cloud-public');
        putenv('CX_TURNSTILE_SECRET=cloud-private');
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $login=['email'=>'owner@example.test','password'=>bin2hex(random_bytes(18))];
        add('users',['name'=>'Owner','email'=>$login['email'],'password'=>passwordFor($login['password']),'role'=>'admin','joined'=>1]);
        configure('registration','open');
        $guard=['activation'=>'direct','first_links'=>2,'spam'=>'on'];
        $select=$guard+['challenge_settings'=>'1','captcha_mode'=>'recaptcha'];
        withServer($dir,static function(string $base) use($login,$guard,$select): void {
            $owner=new TestClient($base);
            $guest=new TestClient($base);
            $owner->request('?p=login');
            $owner->action('login',$login);
            $panel=$owner->request('?p=guard');
            check(str_contains($panel,'name="captcha_mode"') && str_contains($panel,'name="challenge_login"')
                && !str_contains($panel,'google-private') && !str_contains($panel,'legacy-secret'),'admin panel contains controls without credentials');
            $owner->action('guard',['captcha_mode'=>'unknown']+$select,422);
            $owner->action('guard',['captcha_mode'=>'hcaptcha']+$select,422);
            $owner->action('guard',['captcha_mode'=>'off','challenge_login'=>1]+$select,422);
            $owner->action('guard',$select);
            $owner->action('guard',$guard);
            check(setting('captcha_mode')==='recaptcha' && setting('challenge_login')==='0','partial forms preserve the saved provider');
            $registration=$guest->request('?p=register');
            check(str_contains($registration,'google-public') && str_contains($guest->headers,'https://www.gstatic.com/recaptcha/'),
                'database-selected Google checkbox and CSP');
            $guest->action('register',['email'=>'blocked@example.test','name'=>'Needs checkbox','password'=>bin2hex(random_bytes(18)),
                'captcha_mode'=>'off'],422);
            check(value('SELECT COUNT(*) FROM users')===1,'missing checkbox cannot create an account');
            check(!str_contains($guest->request('?p=login'),'google-public') && !str_contains($guest->headers,'google.com'),
                'sign-in remains independent by default');
            $owner->action('guard',['captcha_mode'=>'turnstile','challenge_login'=>1]+$select);
            check(str_contains($guest->request('?p=login'),'data-action="login"')
                && str_contains($guest->headers,'challenges.cloudflare.com'),'optional sign-in uses the newly selected provider');
            $retry=$guest->action('login',$login,422);
            check(str_contains($retry,'id="login-error"') && str_contains($retry,'data-action="login"')
                && str_contains($guest->headers,'challenges.cloudflare.com') && !str_contains($retry,$login['password']),
                'A failed sign-in refreshes the verification widget with its own policy and an empty password');
            $guest->request('?p=admin',null,403);
            check(!str_contains($guest->request(),'cloud-public') && !str_contains($guest->headers,'challenges.cloudflare.com'),
                'unrelated pages have no provider script or CSP');
            $owner->action('guard',$select);
            check(!str_contains(json_encode(rows('SELECT * FROM settings')),'private'),'no verification secrets stored in settings');
        });
        // A server override applies on every request, including a forged admin
        // POST that tries to replace disabled fields. Leave saved choices intact.
        putenv('CX_CAPTCHA_MODE=off');
        putenv('CX_CHALLENGE_LOGIN=0');
        withServer($dir,static function(string $base) use($login,$select): void {
            $owner=new TestClient($base);
            $owner->request('?p=login');
            $owner->action('login',$login);
            $panel=$owner->request('?p=guard');
            check(str_contains($panel,'name="captcha_mode" disabled') && str_contains($panel,'CX_CHALLENGE_LOGIN'),
                'administrator sees operator overrides');
            $owner->action('guard',['captcha_mode'=>'turnstile','challenge_login'=>1]+$select);
            check(setting('captcha_mode')==='recaptcha' && setting('challenge_login')==='0','server locks cannot be overridden by form fields');
        });
        putenv('CX_CAPTCHA_MODE');
        putenv('CX_CHALLENGE_LOGIN');
        putenv('CX_RECAPTCHA_SECRET');
        putenv('CX_RECAPTCHA_SITE_KEY');
        check(SignupGuard::mode('register')==='unavailable','an admin-selected provider cannot borrow a shared secret');
        withServer($dir,static function(string $base) use($login,$select): void {
            $owner=new TestClient($base);
            $owner->request('?p=login');
            $owner->action('login',$login);
            $owner->action('guard',['first_links'=>1]+$select);
            check(setting('first_links')==='1','other safeguards remain editable after credential loss');
            $owner->action('guard',['challenge_login'=>1]+$select,422);
            $guest=new TestClient($base);
            check(str_contains($guest->request('?p=register'),'Verification is unavailable'),'missing provider credentials are explained');
            $guest->action('register',['name'=>'No key','email'=>'no-key@example.test','password'=>bin2hex(random_bytes(18))],503);
            check(value('SELECT count(*) FROM users')===1,'losing credentials closes registration');
        });
        signupPublicKeysTests($dir,$login,$select);
    } finally {
        $db=null;
        clearTestDir($dir);
    }
}

// The administrative form can store public widget IDs and the exact
// hostname. Only the web service supplies the secret used for verification.
function signupPublicKeysTests(string $dir,array $login,array $select): void {
    putenv('CX_CHALLENGE_HOSTNAME');
    putenv('CX_TURNSTILE_SITE_KEY');
    putenv('CX_RECAPTCHA_SECRET=google-private');
    putenv('CX_HCAPTCHA_SECRET=human-private');
    $fields=['captcha_hostname'=>'Forum.Example.Test','captcha_turnstile_site_key'=>'cloud-public',
        'captcha_recaptcha_site_key'=>'google-public','captcha_hcaptcha_site_key'=>'human-public'];
    withServer($dir,static function(string $base) use($login,$select,$fields): void {
        $owner=new TestClient($base);
        $owner->request('?p=login');
        $owner->action('login',$login);
        $panel=$owner->request('?p=guard');
        foreach (array_keys($fields) as $name) check(str_contains($panel,'name="'.$name.'"'),'public challenge field '.$name);
        foreach (['CX_TURNSTILE_SECRET','CX_RECAPTCHA_SECRET','CX_HCAPTCHA_SECRET','How to connect and test a provider'] as $name)
            check(str_contains($panel,$name),'challenge setup help '.$name);
        foreach (['https://forum.example.test','forum.example.test:443','forum.example.test.','*.example.test','forum.example.test/path',
            'forum.example.test'.chr(0)] as $bad)
            $owner->action('guard',['captcha_hostname'=>$bad]+$fields+$select,422);
        foreach (['<script>','with space',str_repeat('x',257),'1x'.str_repeat('0',20).'AA','google-private'] as $bad)
            $owner->action('guard',['captcha_hcaptcha_site_key'=>$bad]+$fields+$select,422);
        check(setting('captcha_hostname')==='' && setting('captcha_turnstile_site_key')==='','invalid public settings roll back together');
        $guest=new TestClient($base);
        $guest->request('?p=login');
        $guest->action('guard',$fields+$select,403);
        $owner->action('guard',['captcha_mode'=>'turnstile','captcha_turnstile_secret'=>'forged-secret']+$fields+$select);
        check(setting('captcha_hostname')==='forum.example.test','normalized and saved public challenge hostname');
        $panel=$owner->request('?p=guard');
        check(str_contains($panel,'value="cloud-public"') && str_contains($panel,'value="forum.example.test"'),'saved public settings visible');
        $registration=$guest->request('?p=register');
        check(str_contains($registration,'data-sitekey="cloud-public"') && str_contains($guest->headers,'challenges.cloudflare.com'),'admin site key activates Turnstile');
        $owner->action('guard',['captcha_mode'=>'turnstile','captcha_hostname'=>'']+$select,422);
        check(setting('captcha_hostname')==='forum.example.test','cannot clear a required active field');
        $owner->action('guard',['captcha_mode'=>'hcaptcha']+$select);
        check(str_contains($guest->request('?p=register'),'data-sitekey="human-public"'),'admin hCaptcha site key');
        $owner->action('guard',$select);
        check(str_contains($guest->request('?p=register'),'data-sitekey="google-public"'),'admin Google site key');
        $stored=json_encode(rows('SELECT * FROM settings'));
        foreach (['google-private','cloud-private','human-private','forged-secret'] as $secret)
            check(!str_contains($panel.$registration.$stored,$secret),'no CAPTCHA secrets in forms or settings');
    });
    $token=['g-recaptcha-response'=>'synthetic-token'];
    SignupGuard::verify('register',$token,static function(string $url,string $body): array {
        check($url==='https://www.google.com/recaptcha/api/siteverify' && $body==='secret=google-private&response=synthetic-token',
            'the server controls endpoint and secret');
        return [200,'{"success":true,"hostname":"forum.example.test"}'];
    });
    rejects(fn()=>SignupGuard::verify('register',$token,fn()=>[200,'{"success":true,"hostname":"wrong.example.test"}']),'failed');
    putenv('CX_CHALLENGE_HOSTNAME=server.example.test');
    putenv('CX_RECAPTCHA_SITE_KEY=server-public');
    withServer($dir,static function(string $base) use($login,$select): void {
        $owner=new TestClient($base);
        $owner->request('?p=login');
        $owner->action('login',$login);
        $panel=$owner->request('?p=guard');
        check(!str_contains($panel,'name="captcha_hostname"') && !str_contains($panel,'name="captcha_recaptcha_site_key"')
            && str_contains($panel,'CX_CHALLENGE_HOSTNAME') && str_contains($panel,'CX_RECAPTCHA_SITE_KEY'),'server-overridden public values are read only');
        $owner->action('guard',['captcha_hostname'=>'changed.example.test','captcha_recaptcha_site_key'=>'changed-public']+$select);
        check(setting('captcha_hostname')==='forum.example.test' && setting('captcha_recaptcha_site_key')==='google-public','forged field cannot replace server settings');
        $guest=new TestClient($base);
        check(str_contains($guest->request('?p=register'),'data-sitekey="server-public"'),'server public key takes precedence');
    });
    rejects(fn()=>SignupGuard::verify('register',$token,fn()=>[200,'{"success":true,"hostname":"forum.example.test"}']),'failed');
    putenv('CX_RECAPTCHA_SITE_KEY');
    putenv('CX_RECAPTCHA_SECRET');
    putenv('CX_CAPTCHA_MODE=recaptcha');
    putenv('CX_CHALLENGE_SITE_KEY');
    putenv('CX_CHALLENGE_SECRET=legacy-secret');
    check(SignupGuard::mode('register')==='unavailable','a partial pinned legacy pair cannot borrow a stored public key');
    putenv('CX_CHALLENGE_SITE_KEY=legacy-public');
    check(str_contains(challengeMarkup('register'),'data-sitekey="legacy-public"'),'complete pinned legacy pair still works');
}
