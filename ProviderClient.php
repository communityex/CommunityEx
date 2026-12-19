<?php
declare(strict_types=1);

// Only the browser authorization URL and a stable remote ID cross this boundary.
// A returned email is an optional form hint. Never match existing accounts by it.
final class ProviderClient {
    public const NAMES=['google'=>'Google','facebook'=>'Facebook','github'=>'GitHub'];
    private const GRAPH='https://graph.facebook.com/v27.0';
    private const AUTH=[
        'google'=>'https://accounts.google.com/o/oauth2/v2/auth',
        'facebook'=>'https://www.facebook.com/v27.0/dialog/oauth',
        'github'=>'https://github.com/login/oauth/authorize'
    ];
    private const TOKEN=[
        'google'=>'https://oauth2.googleapis.com/token',
        'facebook'=>self::GRAPH.'/oauth/access_token',
        'github'=>'https://github.com/login/oauth/access_token'
    ];
    private const USER=[
        'google'=>'https://openidconnect.googleapis.com/v1/userinfo',
        'facebook'=>self::GRAPH.'/me',
        'github'=>'https://api.github.com/user'
    ];
    private const UNAVAILABLE='This sign-in service is unavailable. Try again or use your forum password.';
    private const FAILED='Could not complete sign-in. Start again or use your forum password.';

    private static function config(string $provider): array {
        if (!isset(self::NAMES[$provider])) return [];
        $key='CX_OAUTH_'.strtoupper($provider).'_';
        $id=getenv($key.'ID');
        $secret=getenv($key.'SECRET');
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9_.-]{1,256}$/D',$id)
            || !is_string($secret) || !preg_match('/^[!-~]{1,512}$/D',$secret)) return [];
        return ['client_id'=>$id,'client_secret'=>$secret];
    }

    public static function ready(string $provider): bool {
        return self::config($provider) && function_exists('curl_init') && function_exists('curl_exec')
            && function_exists('curl_setopt_array') && function_exists('curl_getinfo');
    }

    public static function clientKey(string $provider): string {
        $config=self::config($provider);
        if (!$config) throw new Problem(self::UNAVAILABLE,503);
        // An app change requires fresh links. Secret rotation on the same app does not.
        return hash('sha256',$provider."\0".$config['client_id']);
    }

    private static function valid(bool $ok): void {
        if (!$ok) throw new Problem(self::FAILED,403);
    }

    private static function checkFlow(string $provider,string $redirect,#[SensitiveParameter] string $verifier): void {
        if (!self::ready($provider)) throw new Problem(self::UNAVAILABLE,503);
        $suffix='?p=oauth-return&provider='.$provider;
        self::valid(str_ends_with($redirect,$suffix) && strlen($redirect)<=560
            && (bool)preg_match('~^https://([a-z0-9.-]+)(?::([1-9][0-9]{0,4}))?/(?:[a-z0-9_-][a-z0-9_.-]*/)*$~iD',
                substr($redirect,0,-strlen($suffix)),$base)
            && filter_var($base[1],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
            && (bool)preg_match('/\.[a-z][a-z0-9-]+$/iD',$base[1])
            && !preg_match('/\.(localhost|local|internal)$/iD',$base[1])
            && (int)($base[2]??0)<=65535 && (bool)preg_match('/^[a-f0-9]{64}$/D',$verifier));
    }

    private static function params(#[SensitiveParameter] array $data): string {
        return http_build_query($data,'','&',PHP_QUERY_RFC3986);
    }

    public static function authorize(string $provider,string $redirect,#[SensitiveParameter] string $state,
        #[SensitiveParameter] string $verifier): string {
        self::checkFlow($provider,$redirect,$verifier);
        self::valid((bool)preg_match('/^[a-f0-9]{64}$/D',$state) && $state!==$verifier);
        $data=['client_id'=>self::config($provider)['client_id'],'redirect_uri'=>$redirect,
            'response_type'=>'code','state'=>$state];
        if ($provider==='google') $data['scope']='openid email';
        if ($provider==='facebook') $data['scope']='email';
        // GitHub's authenticated user endpoint serves the public profile without
        // additional scopes. No repository or private email scope is requested.
        if ($provider!=='facebook') {
            $data['code_challenge']=rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'=');
            $data['code_challenge_method']='S256';
        }
        return self::AUTH[$provider].'?'.self::params($data);
    }

    // No redirects, arbitrary remote URLs or credential-bearing browser calls.
    // Keep strict time and response byte limits even without Content-Length.
    private static function request(#[SensitiveParameter] string $url,#[SensitiveParameter] array $form=[],
        #[SensitiveParameter] string $bearer=''): array {
        $handle=curl_init($url);
        if (!$handle) throw new Problem(self::UNAVAILABLE,503);
        $body='';
        $headers=['Accept: application/json'];
        if ($bearer!=='') $headers[]='Authorization: Bearer '.$bearer;
        $options=[
            CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>7,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXREDIRS=>0,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROXY=>'',
            CURLOPT_USERAGENT=>'CommunityEx-Login',CURLOPT_HTTPHEADER=>$headers,
            CURLOPT_WRITEFUNCTION=>static function($handle,#[SensitiveParameter] string $chunk) use (&$body): int {
                if (strlen($body)+strlen($chunk)>65536) return 0;
                $body.=$chunk;
                return strlen($chunk);
            }
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) $options[CURLOPT_PROTOCOLS_STR]='https';
        else $options[CURLOPT_PROTOCOLS]=CURLPROTO_HTTPS;
        if ($form) {
            $options[CURLOPT_POST]=true;
            $options[CURLOPT_POSTFIELDS]=self::params($form);
            $options[CURLOPT_HTTPHEADER][]='Content-Type: application/x-www-form-urlencoded';
        }
        if (!curl_setopt_array($handle,$options) || !curl_exec($handle) || curl_getinfo($handle,CURLINFO_RESPONSE_CODE)!==200)
            throw new Problem(self::UNAVAILABLE,502);
        return self::decode($body);
    }

    private static function decode(#[SensitiveParameter] string $body): array {
        $reply=json_decode($body,true,24,JSON_BIGINT_AS_STRING);
        self::valid(is_array($reply) && !array_is_list($reply) && !array_key_exists('error',$reply));
        return $reply;
    }

    private static function numericId(mixed $id): string {
        self::valid((is_int($id) || is_string($id)) && (bool)preg_match('/^[1-9][0-9]{0,31}$/D',(string)$id));
        return (string)$id;
    }

    // All service endpoints are fixed. Only the token obtained from exchanging
    // this code is accepted, never a browser-supplied access token or ID token.
    private static function exchange(string $provider,string $redirect,#[SensitiveParameter] string $code,
        #[SensitiveParameter] string $verifier,Closure $request): array {
        self::checkFlow($provider,$redirect,$verifier);
        self::valid((bool)preg_match('/^[!-~]{1,4096}$/D',$code));
        $config=self::config($provider);
        $form=$config+['code'=>$code,'redirect_uri'=>$redirect];
        if ($provider!=='facebook') $form['code_verifier']=$verifier;
        if ($provider==='google') $form['grant_type']='authorization_code';
        $grant=$request(self::TOKEN[$provider],$form);
        $token=$grant['access_token']??null;
        self::valid(is_string($token) && (bool)preg_match('~^[a-zA-Z0-9._+\x7e/-]{1,8192}={0,2}$~D',$token)
            && is_string($grant['token_type']??null) && strtolower($grant['token_type'])==='bearer');
        $url=self::USER[$provider];
        if ($provider==='facebook') {
            $app=$config['client_id'].'|'.$config['client_secret'];
            $check=$request(self::GRAPH.'/debug_token?'.self::params(['input_token'=>$token]),[],$app)['data']??[];
            self::valid(($check['is_valid']??null)===true && ($check['type']??null)==='USER'
                && self::numericId($check['app_id']??null)===$config['client_id']
                && is_int($check['expires_at']??null) && $check['expires_at']>time());
            $expected=self::numericId($check['user_id']??null);
            $now=time();
            $url.='?'.self::params(['fields'=>'id,email','appsecret_time'=>$now,
                'appsecret_proof'=>hash_hmac('sha256',$token.'|'.$now,$config['client_secret'])]);
        }
        $user=$request($url,[],$token);
        if ($provider==='google') {
            $subject=$user['sub']??null;
            self::valid(is_string($subject) && (bool)preg_match('/^[!-~]{1,255}$/D',$subject));
        } else {
            $subject=self::numericId($user['id']??null);
            if ($provider==='facebook') self::valid($expected===$subject);
        }
        $email=$user['email']??null;
        if (!is_string($email) || strlen($email)>254 || !filter_var($email,FILTER_VALIDATE_EMAIL)
            || ($provider==='google' && ($user['email_verified']??null)!==true)) $email='';
        return compact('subject','email');
    }

    public static function identity(string $provider,string $redirect,#[SensitiveParameter] string $code,
        #[SensitiveParameter] string $verifier): array {
        try {
            return self::exchange($provider,$redirect,$code,$verifier,self::request(...));
        } catch (Problem $error) {
            throw $error;
        } catch (Throwable) {
            // Exclude transport details and provider error messages from client errors.
            throw new Problem(self::UNAVAILABLE,502);
        }
    }
}
