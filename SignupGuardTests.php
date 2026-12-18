<?php
declare(strict_types=1);
require_once __DIR__.'/SignupGuard.php';

// Exercise policy and both verification protocols with a fake transport.
// Do not connect to a provider or reuse the operator's credentials.
function signupGuardTests(): void {
    $vars=['CX_CAPTCHA_MODE','CX_CHALLENGE_SITE_KEY','CX_CHALLENGE_SECRET','CX_CHALLENGE_HOSTNAME','CX_CHALLENGE_LOGIN','CX_CHALLENGE_SEND_IP'];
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
        check(!$sent,'no accidental network verification');
        echo "Signup verification checks passed.\n";
    } finally {
        $_SERVER=$server;
        foreach ($prior as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}
