<?php
declare(strict_types=1);

/** Rendering and verification use the same server-side policy. A submitted
 * signup form can supply a token, never a provider or a verification URL. */
final class SignupGuard {
    private const VERIFY=[
        'turnstile'=>'https://challenges.cloudflare.com/turnstile/v0/siteverify',
        'hcaptcha'=>'https://api.hcaptcha.com/siteverify',
        'recaptcha'=>'https://www.google.com/recaptcha/api/siteverify'
    ];
    private const LABELS=[
        'automatic'=>'Automatic',
        'turnstile'=>'Cloudflare Turnstile',
        'hcaptcha'=>'hCaptcha',
        'recaptcha'=>'Google reCAPTCHA v2 Checkbox',
        'off'=>'Off'
    ];
    private static function preview(): bool {
        return PHP_SAPI==='cli-server'
            && in_array($_SERVER['REMOTE_ADDR']??'', ['127.0.0.1','::1'],true)
            && preg_match('/^(?:127\.0\.0\.1|localhost|\[::1\])(?::[0-9]+)?$/iD',$_SERVER['HTTP_HOST']??'');
    }
    private static function preference(string $name,string $fallback): string {
        global $db;
        // The installer and standalone CLI tools can run before a connection exists.
        return $db instanceof PDO?setting($name,$fallback):$fallback;
    }
    private static function provider(): string {
        $forced=(string)getenv('CX_CAPTCHA_MODE');
        return $forced!==''?$forced:self::preference('captcha_mode','automatic');
    }
    public static function loginEnabled(): bool {
        $forced=(string)getenv('CX_CHALLENGE_LOGIN');
        return ($forced!==''?$forced:self::preference('challenge_login','0'))==='1';
    }
    // A missing public setting can come from the administrator. The secret
    // always comes from the web service, never from the browser or database.
    private static function serverKeys(string $mode): array {
        $prefix='CX_'.strtoupper($mode);
        $key=getenv($prefix.'_SITE_KEY');
        $secret=getenv($prefix.'_SECRET');
        // The original shared pair is safe only for an operator-pinned provider.
        // Never let an admin selection send provider A's secret to provider B.
        if ($key===false && $secret===false && getenv('CX_CAPTCHA_MODE')===$mode &&
            (getenv('CX_CHALLENGE_SITE_KEY')!==false || getenv('CX_CHALLENGE_SECRET')!==false)) {
            return [(string)getenv('CX_CHALLENGE_SITE_KEY'),(string)getenv('CX_CHALLENGE_SECRET'),'CX_CHALLENGE'];
        }
        return [$key,(string)$secret,$prefix];
    }
    private static function credentials(string $mode): array {
        [$key,$secret]=self::serverKeys($mode);
        return [$key===false?self::preference('captcha_'.$mode.'_site_key',''):$key,$secret];
    }
    private static function hostname(): string {
        $host=getenv('CX_CHALLENGE_HOSTNAME');
        return $host===false?self::preference('captcha_hostname',''):$host;
    }
    // Catch a private key pasted into a public field. These values could
    // otherwise appear in a database backup or the public widget markup.
    private static function knownSecret(#[SensitiveParameter] string $value): bool {
        foreach (['CHALLENGE','TURNSTILE','HCAPTCHA','RECAPTCHA'] as $key) {
            $secret=getenv('CX_'.$key.'_SECRET');
            if ($secret!==false && $secret!=='' && hash_equals($secret,$value)) return true;
        }
        return false;
    }
    private static function validHostname(string $host): bool {
        return $host!=='' && strlen($host)<=253 && !str_ends_with($host,'.')
            && filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)!==false && !self::knownSecret($host);
    }
    private static function validKey(string $key): bool {
        // Published test keys must never open registration.
        return preg_match('/^[A-Za-z0-9_-]{1,256}$/D',$key) && !self::knownSecret($key)
            && !preg_match('/^(?:[123]x0{20}[A-Z]{2}|[123]0000000-ffff-ffff-ffff-0{11}[123]|6LeIxAcTAAAAA[A-Za-z0-9_-]+)$/iD',$key);
    }
    public static function siteKey(string $mode): string {
        return isset(self::VERIFY[$mode])?self::credentials($mode)[0]:'';
    }
    private static function serverIssue(string $mode): string {
        if (!function_exists('curl_init') || !function_exists('curl_exec')) return 'Enable PHP cURL on the web server.';
        [, $secret,$prefix]=self::serverKeys($mode);
        if (!preg_match('/^[!-~]{1,4096}$/D',$secret) ||
            preg_match('/^(?:[123]x0{31}AA|0x0{40}|6LeIxAcTAAAAA[!-~]+)$/iD',$secret))
            return 'Set a production secret in '.$prefix.'_SECRET.';
        return '';
    }
    private static function ready(string $mode): bool {
        return isset(self::VERIFY[$mode]) && self::serverIssue($mode)===''
            && self::validKey(self::siteKey($mode))
            && ($mode==='hcaptcha' || self::validHostname(self::hostname()));
    }
    public static function mode(string $action): string {
        if ($action!=='register' && !($action==='login' && self::loginEnabled())) return 'off';
        $mode=self::provider();
        if ($mode==='off') return 'off';
        if ($mode==='automatic' && (string)getenv('CX_CAPTCHA_MODE')==='' && self::preview()) return 'preview';
        return self::ready($mode)?$mode:'unavailable';
    }

    public static function adminFields(): void {
        global $admin;
        ensure($admin,'Administrator access required.',403);
        $mode=self::provider();
        $providerLocked=(string)getenv('CX_CAPTCHA_MODE')!=='';
        $loginLocked=(string)getenv('CX_CHALLENGE_LOGIN')!=='';
        echo '<fieldset class="stack"><legend>Verification challenge</legend><input type="hidden" name="challenge_settings" value="1">';
        echo '<label>Registration challenge<select name="captcha_mode"'.($providerLocked?' disabled':'').'>';
        if (!isset(self::LABELS[$mode])) echo '<option selected disabled>Unknown provider</option>';
        foreach (self::LABELS as $value=>$name) {
            $ready=!isset(self::VERIFY[$value]) || self::ready($value);
            $blocked=!$ready && self::serverIssue($value)!=='';
            echo '<option value="'.$value.'"'.($value===$mode?' selected':'').($blocked && $value!==$mode?' disabled':'').'>'.$name.
                ($ready?'':' (see setup below)').'</option>';
        }
        echo '</select></label>';
        if ($providerLocked) echo '<small>The server sets the registration challenge through CX_CAPTCHA_MODE.</small>';
        echo '<label><input type="checkbox" name="challenge_login" value="1"'.(self::loginEnabled()?' checked':'').
            ($loginLocked?' disabled':'').'> Also require a challenge at sign-in</label>';
        if ($loginLocked) echo '<small>The server sets sign-in verification through CX_CHALLENGE_LOGIN.</small>';
        echo '<small>Automatic allows a local preview in the built-in PHP server. On other sites, select a configured provider to accept sign-ups or choose Off.</small>';
        echo '<h3>Set up a verification provider</h3>'.
            '<small>Enter public site keys only. Keep private secrets in the web service environment. Server values override saved settings.</small>';
        if (getenv('CX_CHALLENGE_HOSTNAME')===false) {
            $host=self::hostname();
            echo '<label>Forum hostname for Turnstile and reCAPTCHA<input name="captcha_hostname" autocomplete="off" spellcheck="false" maxlength="253" placeholder="forum.example.org" value="'.esc(self::validHostname($host)?$host:'').'"></label>'.
                '<small>Use the exact public hostname without a protocol, port, path or wildcard.</small>';
        } else {
            echo '<small>The server sets the forum hostname through <code>CX_CHALLENGE_HOSTNAME</code>. '.
                (self::validHostname(self::hostname())?'':'Enter a valid hostname there.').'</small>';
        }
        foreach (self::VERIFY as $value=>$_) {
            [$serverKey,,$prefix]=self::serverKeys($value);
            $issue=self::serverIssue($value);
            $key=self::siteKey($value);
            $ready=self::ready($value);
            echo '<details class="stack"'.($value===$mode && !$ready?' open':'').'><summary>'.self::LABELS[$value].
                ' · '.($ready?'Local checks passed':'Setup needed').'</summary>';
            if ($serverKey===false) {
                echo '<label>Public site key for '.self::LABELS[$value].'<input name="captcha_'.$value.'_site_key" autocomplete="off" spellcheck="false" maxlength="256" value="'.esc(self::validKey($key)?$key:'').'"></label>';
            } else echo '<small>The server sets the public key through <code>'.$prefix.'_SITE_KEY</code>.</small>';
            if (!self::validKey($key)) echo '<small>Supply a valid production site key.</small>';
            if ($value!=='hcaptcha' && !self::validHostname(self::hostname())) echo '<small>The forum hostname is missing or invalid.</small>';
            echo '<small>Private key · <code>'.$prefix.'_SECRET</code> · '.($issue!==''?$issue:'Present on server').'</small></details>';
        }
        echo '<details class="stack"><summary>How to connect and test a provider</summary><ol>'.
            '<li>Create a widget for your forum domain with the chosen provider. For Google, select a v2 website checkbox and its matching SiteVerify secret.</li>'.
            '<li>In your hosting panel, set the secret variable shown above in the PHP web service environment. Keep it out of public files and this form. Enable PHP cURL and HTTPS, then reload the PHP workers. Ask your host for help if these controls are unavailable.</li>'.
            '<li>Enter the public key and any required hostname, select the provider above and choose Save safeguards. The local checks verify format only.</li>'.
            '<li>Keep this session open. Test a new registration in a private browser window before requiring a challenge at sign-in. If sign-in fails, clear the sign-in checkbox here, save and retest.</li>'.
            '</ol><small>The browser contacts the selected provider. Review your privacy notice. See Verification challenges in SECURITY.md for deployment and recovery instructions.</small></details></fieldset>';
    }
    public static function adminSave(): void {
        global $admin;
        if (!isset($_POST['challenge_settings'])) return; // Existing partial settings forms.
        ensure($admin,'Administrator access required.',403);
        $providerLocked=(string)getenv('CX_CAPTCHA_MODE')!=='';
        $loginLocked=(string)getenv('CX_CHALLENGE_LOGIN')!=='';
        $current=self::provider();
        $mode=$providerLocked?$current:($_POST['captcha_mode']??null);
        ensure($providerLocked || (is_string($mode) && isset(self::LABELS[$mode])),'Choose a verification provider.');
        $login=$loginLocked?self::loginEnabled():isset($_POST['challenge_login']);
        // registrationAdmin runs inside the normal settings transaction.
        // Ignore missing fields on older forms and reject any invalid new
        // values before persisting the selected provider.
        $wasReady=self::ready($current);
        $fields=[];
        if (getenv('CX_CHALLENGE_HOSTNAME')===false) $fields['captcha_hostname']='';
        foreach (self::VERIFY as $value=>$_) {
            if (self::serverKeys($value)[0]===false) $fields['captcha_'.$value.'_site_key']=$value;
        }
        foreach ($fields as $name=>$value) {
            if (!array_key_exists($name,$_POST)) continue;
            $input=$_POST[$name];
            ensure(is_string($input) && !preg_match('/[\x00-\x1f\x7f]/',$input),'Enter plain text for verification settings.');
            $input=trim($input);
            if ($value==='') {
                ensure($input==='' || self::validHostname($input),'Enter a hostname without a protocol, port, path or wildcard.');
                $input=strtolower($input);
            } else ensure($input==='' || self::validKey($input),'Enter a valid production site key for '.self::LABELS[$value].'.');
            if ($input!==self::preference($name,'')) configure($name,$input);
        }
        // A missing key must not prevent saving other safeguards or turning
        // off login challenges. The unavailable challenge still fails closed.
        $ready=self::ready($mode);
        ensure(($mode===$current && !$wasReady) || !isset(self::VERIFY[$mode]) || $ready,
            'Complete the selected provider’s setup under Verification challenge or switch providers first.');
        ensure(!$login || $ready || ($loginLocked && $mode===$current),
            'Choose a configured provider for sign-in verification.');
        if (!$providerLocked) configure('captcha_mode',$mode);
        if (!$loginLocked) configure('challenge_login',$login?'1':'0');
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
        $field=match ($mode) {
            'turnstile'=>'cf-turnstile-response','hcaptcha'=>'h-captcha-response','recaptcha'=>'g-recaptcha-response'
        };
        $token=$form[$field]??null;
        ensure(is_string($token) && $token!=='' && strlen($token)<=($mode==='turnstile'?2048:65536)
            && !preg_match('/[\x00-\x20\x7f]/',$token),cxText('Complete the verification challenge.'));
        [$key,$secret]=self::credentials($mode);
        $fields=['secret'=>$secret,'response'=>$token];
        // hCaptcha verifies the expected sitekey on the server. Its hostname
        // field is informational and may be omitted during heavy traffic.
        if ($mode==='hcaptcha') $fields['sitekey']=$key;
        $ip=$_SERVER['REMOTE_ADDR']??'';
        if (getenv('CX_CHALLENGE_SEND_IP')==='1' && filter_var($ip,FILTER_VALIDATE_IP)) $fields['remoteip']=$ip;
        try {
            [$status,$json]=$send(self::VERIFY[$mode],http_build_query($fields,'','&',PHP_QUERY_RFC3986));
            $result=json_decode($json,true,16,JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new Problem($unavailable,503);
        }
        ensure($status===200 && is_array($result) && is_bool($result['success']??null),$unavailable,503);
        $ok=$result['success'] && (!array_key_exists('error-codes',$result) || $result['error-codes']===[]);
        if ($mode!=='hcaptcha') {
            $ok=$ok && is_string($result['hostname']??null)
                && strcasecmp($result['hostname'],self::hostname())===0;
        }
        if ($mode==='turnstile') $ok=$ok && ($result['action']??null)===$action;
        // A score from a v3 key is not proof that a v2 checkbox was solved.
        if ($mode==='recaptcha') $ok=$ok && !array_key_exists('score',$result) && !isset($result['apk_package_name']);
        ensure($ok,cxText('Verification failed or expired. Please try again.'),422);
    }
}

function challengeMarkup(string $action): string {
    $mode=SignupGuard::mode($action);
    if ($mode==='unavailable') return '<p role="alert">'.cxHtml('Verification is unavailable. Please try again later.').'</p>';
    $key=htmlspecialchars(SignupGuard::siteKey($mode),ENT_QUOTES,'UTF-8');
    if ($key==='') return '';
    $widget=match ($mode) {
        'turnstile'=>'<div class="cf-turnstile" data-sitekey="'.$key.'" data-action="'.$action.'" data-size="flexible"></div>'
            .'<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>',
        'hcaptcha'=>'<div class="h-captcha" data-sitekey="'.$key.'" data-size="compact"></div>'
            .'<script src="https://js.hcaptcha.com/1/api.js" async defer></script>',
        'recaptcha'=>'<div class="g-recaptcha" data-sitekey="'.$key.'" data-size="compact"></div>'
            .'<script src="https://www.google.com/recaptcha/api.js" async defer></script>'
    };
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
        'recaptcha'=>" https://www.google.com/recaptcha/ https://www.gstatic.com/recaptcha/;".
            " frame-src 'self' https://www.google.com/recaptcha/ https://recaptcha.google.com/recaptcha/;".
            " connect-src 'self' https://www.google.com/recaptcha/",
        default=>''
    };
}
function challengeStatus(): string {
    $where=SignupGuard::loginEnabled()?'registration and sign-in':'registration';
    return match (SignupGuard::mode('register')) {
        'turnstile'=>"Cloudflare Turnstile configured for $where.",
        'hcaptcha'=>"hCaptcha configured for $where.",
        'recaptcha'=>"Google reCAPTCHA v2 Checkbox configured for $where.",
        'preview'=>'Local preview. CAPTCHA is inactive.',
        'off'=>'CAPTCHA is explicitly disabled. Registration settings still apply.',
        default=>"CAPTCHA unavailable. Check the provider, keys, hostname and PHP cURL before enabling $where."
    };
}
