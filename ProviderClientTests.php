<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/ProviderClient.php';

function providerClientTests(): int {
    $count=0;
    $check=static function(bool $ok,string $what) use (&$count): void {
        if (!$ok) throw new RuntimeException('FAIL: '.$what);
        $count++;
    };
    $refuse=static function(Closure $test,string $what) use ($check): void {
        try {$test();}
        catch (Problem $error) {
            $check(in_array($error->getCode(),[403,503],true) && !str_contains($error->getMessage(),'fixture'),$what);
            return;
        }
        throw new RuntimeException('Expected refusal: '.$what);
    };
    // The public interface always uses cURL. Exercise the private exchange with
    // synthetic replies, without a provider account, network or runtime override.
    $exchange=new ReflectionMethod(ProviderClient::class,'exchange');
    $decode=new ReflectionMethod(ProviderClient::class,'decode');
    $callback='https://board.example.test/sub/forum/?p=oauth-return&provider=';
    $state=bin2hex(random_bytes(32));
    $verifier=bin2hex(random_bytes(32));
    $secret='fixture-'.bin2hex(random_bytes(16));
    $old=[];
    try {
        $check(!ProviderClient::ready('unknown'),'unknown service disabled');
        foreach (ProviderClient::NAMES as $p=>$label) {
            $prefix='CX_OAUTH_'.strtoupper($p).'_';
            foreach (['ID','SECRET'] as $key) {
                $old[$prefix.$key]=getenv($prefix.$key);
                putenv($prefix.$key);
            }
            $cb=$callback.$p;
            $check(!ProviderClient::ready($p),'unconfigured '.$label);
            $refuse(fn()=>ProviderClient::authorize($p,$cb,$state,$verifier),'disabled '.$label);
            putenv($prefix.'ID=40102');
            $check(!ProviderClient::ready($p),'ID alone insufficient');
            putenv($prefix.'SECRET='.$secret);
            if (!function_exists('curl_init') || !function_exists('curl_exec') ||
                !function_exists('curl_setopt_array') || !function_exists('curl_getinfo')) {
                $check(!ProviderClient::ready($p),'transport missing');
                continue;
            }
            $check(ProviderClient::ready($p),'configured '.$label);
            $fingerprint=ProviderClient::clientKey($p);
            $check($fingerprint===hash('sha256',$p."\0".'40102'),'key scoped to service and app');
            putenv($prefix.'SECRET='.$secret.'-rotated');
            $check(ProviderClient::clientKey($p)===$fingerprint,'rotation preserves binding');
            putenv($prefix.'ID=40103');
            $check(ProviderClient::clientKey($p)!==$fingerprint,'different app does not inherit binding');
            putenv($prefix.'ID=40102');
            putenv($prefix.'SECRET='.$secret);
            foreach (['http://board.example.test/?p=oauth-return&provider='.$p,
                $cb.'&next=other',$cb.'#fragment',$callback.'other',
                str_replace('board.','user@board.',$cb),str_replace('/sub/','/../',$cb)] as $bad)
                $refuse(fn()=>ProviderClient::authorize($p,$bad,$state,$verifier),'invalid callback');
            $refuse(fn()=>ProviderClient::authorize($p,$cb,$verifier,$verifier),'verifier must remain private');
            $refuse(fn()=>ProviderClient::authorize($p,$cb,$state,'short'),'short verifier');
            $refuse(fn()=>ProviderClient::authorize($p,$cb,'bad',$verifier),'invalid state');
            // Invalid codes must fail before making a network request.
            $refuse(fn()=>ProviderClient::identity($p,$cb,"fixture\ncode",$verifier),'line breaks');
            $url=ProviderClient::authorize($p,$cb,$state,$verifier);
            $host=['google'=>'accounts.google.com','facebook'=>'www.facebook.com','github'=>'github.com'][$p];
            $check(str_starts_with($url,'https://'.$host.'/') && !str_contains($url,$secret) &&
                !str_contains($url,$verifier),'fixed provider URL without secrets');
            parse_str(parse_url($url,PHP_URL_QUERY),$query);
            $check($query['state']===$state && $query['client_id']==='40102' && $query['response_type']==='code'
                && $query['redirect_uri']===$cb,'authorization parameters');
            $check(($query['scope']??'')===['google'=>'openid email','facebook'=>'email','github'=>''][$p],'minimal scopes');
            if ($p!=='facebook') {
                $check($query['code_challenge_method']==='S256' && preg_match('/^[A-Za-z0-9_-]{43}$/D',$query['code_challenge'])
                    && base64_decode(strtr($query['code_challenge'],'-_','+/').'=',true)===hash('sha256',$verifier,true),
                    'PKCE challenge');
            }
            $subject=$p==='google'?'user-01971':'711199999999999999990';
            $token='fixture.'.bin2hex(random_bytes(16));
            $run=static function(array $change=[]) use ($exchange,$decode,$cb,$p,$secret,$subject,$token,$verifier,$check): array {
                $calls=0;
                $transport=static function(string $url,array $form=[],string $bearer='') use (
                    &$calls,$p,$cb,$secret,$subject,$token,$verifier,$change,$check,$decode): array {
                    $calls++;
                    if ($calls===1) {
                        $expected=['google'=>'https://oauth2.googleapis.com/token','github'=>'https://github.com/login/oauth/access_token',
                            'facebook'=>'https://graph.facebook.com/v27.0/oauth/access_token'][$p];
                        $check($url===$expected && $bearer==='' && $form['code']==='fixture/code'
                            && $form['redirect_uri']===$cb && $form['client_secret']===$secret
                            && $form['client_id']==='40102','confidential exchange');
                        $check(($form['code_verifier']??'')===($p==='facebook'?'':$verifier),'correct verifier');
                        $payload=($change['grant']??[])+['access_token'=>$token,'token_type'=>'bearer','id_token'=>'unused'];
                    } elseif ($p==='facebook' && $calls===2) {
                        $check($url==='https://graph.facebook.com/v27.0/debug_token?input_token='.$token
                            && $bearer==='40102|'.$secret && !$form,'Facebook app inspection');
                        $payload=['data'=>($change['data']??[])+['user_id'=>$subject,'app_id'=>40102,
                            'is_valid'=>true,'expires_at'=>time()+1800,'type'=>'USER']];
                    } else {
                        $target=match($p) {
                            'github'=>'https://api.github.com/user',
                            'google'=>'https://openidconnect.googleapis.com/v1/userinfo',
                            'facebook'=>'https://graph.facebook.com/v27.0/me'
                        };
                        $check(explode('?',$url)[0]===$target && $bearer===$token && !$form,'authenticated user endpoint');
                        if ($p==='facebook') {
                            parse_str(parse_url($url,PHP_URL_QUERY),$args);
                            $check($args['fields']==='id,email' && $args['appsecret_proof']===
                                hash_hmac('sha256',$token.'|'.$args['appsecret_time'],$secret),'Facebook app proof');
                        }
                        $payload=($change['profile']??[])+[($p==='google'?'sub':'id')=>$subject,'name'=>'Display name',
                            'email'=>'fixture@example.test','email_verified'=>true];
                    }
                    return $decode->invoke(null,json_encode($payload,JSON_THROW_ON_ERROR));
                };
                $result=$exchange->invoke(null,$p,$cb,'fixture/code',$verifier,$transport);
                $check($calls===($p==='facebook'?3:2),'only intended calls made');
                return $result;
            };
            $check($run()===['subject'=>$subject,'email'=>'fixture@example.test'],'no extra fields escape');
            $check($run(['profile'=>['email'=>null]])===['subject'=>$subject,'email'=>''],'email is optional');
            $check($run(['profile'=>['email'=>"bad\nfixture@example.test"]])['email']==='','malformed hint ignored');
            if ($p==='google') $check($run(['profile'=>['email_verified'=>false]])['email']==='','unverified hint ignored');
            foreach ([['error'=>'fixture'],['access_token'=>"fixture\r\n"],['token_type'=>'other'],['access_token'=>[]]] as $grant)
                $refuse(fn()=>$run(['grant'=>$grant]),'invalid token response');
            $id=$p==='google'?'sub':'id';
            foreach (['',null,true,1.5,['value'],str_repeat('a',256)] as $value)
                $refuse(fn()=>$run(['profile'=>[$id=>$value]]),'invalid remote identifier');
            if ($p==='facebook') {
                foreach ([['type'=>'PAGE'],['expires_at'=>time()-5],['is_valid'=>false],['app_id'=>402],['user_id'=>230]] as $case)
                    $refuse(fn()=>$run(['data'=>$case]),'invalid app, user or token status');
            }
        }
        foreach (['null','false','{}','[]','{"error":"fixture rejected"}','{"subject":'] as $body)
            $refuse(fn()=>$decode->invoke(null,$body),'invalid remote JSON');
        $check($decode->invoke(null,'{"id":811119999999999999990}')['id']==='811119999999999999990','large IDs preserved');
    } finally {
        foreach ($old as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
    return $count;
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/Database.php';
    echo 'PASS '.providerClientTests()." provider client checks.\n";
}
