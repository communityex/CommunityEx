<?php
declare(strict_types=1);

/** A single policy decides whether to render and require a challenge.
 * Only operator configuration selects the provider, never a submitted field.
 */
final class SignupGuard {
    private const VERIFY=[
        'turnstile'=>'https://challenges.cloudflare.com/turnstile/v0/siteverify',
        'hcaptcha'=>'https://api.hcaptcha.com/siteverify'
    ];
    private static function preview(): bool {
        return PHP_SAPI==='cli-server'
            && in_array($_SERVER['REMOTE_ADDR']??'', ['127.0.0.1','::1'],true)
            && preg_match('/^(?:127\.0\.0\.1|localhost|\[::1\])(?::[0-9]+)?$/iD',$_SERVER['HTTP_HOST']??'');
    }
    public static function mode(string $action): string {
        if ($action!=='register' && !($action==='login' && getenv('CX_CHALLENGE_LOGIN')==='1')) return 'off';
        $mode=getenv('CX_CAPTCHA_MODE');
        if ($mode==='off') return 'off';
        if (($mode===false || $mode==='') && self::preview()) return 'preview';
        if (!isset(self::VERIFY[$mode]) || !extension_loaded('curl')) return 'unavailable';
        $key=(string)getenv('CX_CHALLENGE_SITE_KEY');
        $secret=(string)getenv('CX_CHALLENGE_SECRET');
        if (!preg_match('/^[A-Za-z0-9_-]{1,256}$/D',$key) || !preg_match('/^[!-~]{1,4096}$/D',$secret)) return 'unavailable';
        // Published integration-test credentials must never open registration.
        if (preg_match('/^(?:[123]x0{20}[A-Z]{2}|[123]0000000-ffff-ffff-ffff-0{11}[123])$/iD',$key)
            || preg_match('/^(?:[123]x0{31}AA|0x0{40})$/iD',$secret)) return 'unavailable';
        if ($mode==='turnstile' && !filter_var(getenv('CX_CHALLENGE_HOSTNAME'),FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)) return 'unavailable';
        return $mode;
    }
    public static function post(string $url,#[SensitiveParameter] string $body): array {
        ensure(in_array($url,self::VERIFY,true),cxText('Invalid verification provider.'),503);
        $request=curl_init($url);
        $response='';
        $options=[
            CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,
            CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded','Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>8,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk) use (&$response): int {
                if (strlen($response)+strlen($chunk)>65536) return 0;
                $response.=$chunk;
                return strlen($chunk);
            }
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) $options[CURLOPT_PROTOCOLS_STR]='https';
        else $options[CURLOPT_PROTOCOLS]=CURLPROTO_HTTPS;
        if (!$request || !curl_setopt_array($request,$options) || !curl_exec($request)) return [0,''];
        return [curl_getinfo($request,CURLINFO_RESPONSE_CODE),$response];
    }
    public static function verify(string $action,#[SensitiveParameter] array $form,callable $send): void {
        ensure(in_array($action,['register','login'],true),cxText('Unknown verification action.'),400);
        $mode=self::mode($action);
        if ($mode==='off' || $mode==='preview') return;
        $unavailable=cxText('Verification is unavailable. Please try again later.');
        ensure(isset(self::VERIFY[$mode]),$unavailable,503);
        $turnstile=$mode==='turnstile';
        $token=$form[$turnstile?'cf-turnstile-response':'h-captcha-response']??null;
        ensure(is_string($token) && $token!=='' && strlen($token)<=($turnstile?2048:65536)
            && !preg_match('/[\x00-\x20\x7f]/',$token),cxText('Complete the verification challenge.'));
        $fields=['secret'=>getenv('CX_CHALLENGE_SECRET'),'response'=>$token];
        // hCaptcha verifies the expected sitekey on the server. Its hostname
        // field is informational and may be omitted during heavy traffic.
        if (!$turnstile) $fields['sitekey']=getenv('CX_CHALLENGE_SITE_KEY');
        $ip=$_SERVER['REMOTE_ADDR']??'';
        if (getenv('CX_CHALLENGE_SEND_IP')==='1' && filter_var($ip,FILTER_VALIDATE_IP)) $fields['remoteip']=$ip;
        try {
            [$status,$json]=$send(self::VERIFY[$mode],http_build_query($fields,'','&',PHP_QUERY_RFC3986));
            $result=json_decode($json,true,16,JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new Problem($unavailable,503);
        }
        ensure($status===200 && is_array($result) && is_bool($result['success']??null),$unavailable,503);
        $ok=$result['success'] && empty($result['error-codes']);
        if ($turnstile) {
            $ok=$ok && ($result['action']??null)===$action && is_string($result['hostname']??null)
                && strcasecmp($result['hostname'],getenv('CX_CHALLENGE_HOSTNAME'))===0;
        }
        ensure($ok,cxText('Verification failed or expired. Please try again.'),422);
    }
}

function challengeMarkup(string $action): string {
    $mode=SignupGuard::mode($action);
    if ($mode==='unavailable') return '<p role="alert">'.cxHtml('Verification is unavailable. Please try again later.').'</p>';
    if ($mode!=='turnstile' && $mode!=='hcaptcha') return '';
    $key=htmlspecialchars(getenv('CX_CHALLENGE_SITE_KEY'),ENT_QUOTES,'UTF-8');
    $widget=$mode==='turnstile'
        ?'<div class="cf-turnstile" data-sitekey="'.$key.'" data-action="'.$action.'" data-size="flexible"></div>'
            .'<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>'
        :'<div class="h-captcha" data-sitekey="'.$key.'" data-size="compact"></div>'
            .'<script src="https://js.hcaptcha.com/1/api.js" async defer></script>';
    return $widget.'<noscript>'.cxHtml('Enable JavaScript to complete verification.').'</noscript>';
}
function requireChallenge(string $action): void {
    SignupGuard::verify($action,$_POST,SignupGuard::post(...));
}
// Append immediately after script-src 'self'. The default-src 'self' policy
// covers styles unless the selected widget explicitly needs additional origins.
function challengeCsp(string $action): string {
    $hc='https://hcaptcha.com https://*.hcaptcha.com';
    return match (SignupGuard::mode($action)) {
        'turnstile'=>" https://challenges.cloudflare.com; frame-src 'self' https://challenges.cloudflare.com; connect-src 'self'",
        'hcaptcha'=>" $hc; frame-src 'self' $hc; connect-src 'self' $hc; style-src 'self' $hc",
        default=>''
    };
}
function challengeStatus(): string {
    $where=getenv('CX_CHALLENGE_LOGIN')==='1'?'registration and sign-in':'registration';
    return match (SignupGuard::mode('register')) {
        'turnstile'=>"Cloudflare Turnstile configured for $where.",
        'hcaptcha'=>"hCaptcha configured for $where.",
        'preview'=>'Local preview. CAPTCHA is inactive.',
        'off'=>'CAPTCHA is explicitly disabled. Registration settings still apply.',
        default=>"CAPTCHA unavailable. Check the provider, keys, hostname and PHP cURL before enabling $where."
    };
}
