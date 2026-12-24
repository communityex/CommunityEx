<?php
declare(strict_types=1);
require_once __DIR__.'/ProviderClient.php';

// External identities supplement a local account. Email is only a form hint.
// A verified provider subject is scoped to its application, never its name.
final class SocialLogin {
    private const DENIED='This sign-in could not be completed. Start again or use your community password.';
    public static function install(): void {
        global $db;
        ensure(PHP_SAPI==='cli' && !$db->inTransaction(),'Use the installation command.',403);
        $num=isServerDb($db)?'BIGINT':'INTEGER';
        // Both foreign keys are required. An expired application or deleted
        // account can never attach its identity to a reused numeric ID.
        $db->exec("CREATE TABLE IF NOT EXISTS social_accounts (
            identity_key CHAR(64) PRIMARY KEY, provider VARCHAR(16) NOT NULL,
            owner_id $num, request_id $num, linked_at BIGINT NOT NULL,
            UNIQUE (owner_id,provider), UNIQUE (request_id),
            FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (request_id) REFERENCES registration_requests(id) ON DELETE CASCADE,
            CHECK ((owner_id IS NULL AND request_id IS NOT NULL) OR (owner_id IS NOT NULL AND request_id IS NULL))
        )");
        query('SELECT identity_key,provider,owner_id,request_id,linked_at FROM social_accounts WHERE 1=0');
        configure('social_schema','1');
    }

    private static function installed(): bool {return setting('social_schema')==='1';}
    private static function enabled(): array {
        return array_intersect_key(ProviderClient::NAMES,array_flip(explode(',',setting('social_providers'))));
    }
    private static function address(string $key): string {
        return seoSiteUrl().'?p=oauth-return&provider='.$key;
    }
    private static function limited(): bool {
        return defined('HOSTED_GAME') || getenv('CX_LOCAL_ONLY')==='1' || Assurance::restricted()
            || !empty($_SERVER['PHP_AUTH_USER']) || !empty($_SERVER['REMOTE_USER']);
    }
    private static function available(): array {
        global $secure;
        if (!$secure || self::limited() || maintenanceActive() || !self::installed()) return [];
        $base=seoSiteUrl();
        if (!$base) return [];
        $host=parse_url($base,PHP_URL_HOST);
        $port=parse_url($base,PHP_URL_PORT);
        $expected=$host.($port?':'.$port:'');
        $actual=strtolower($_SERVER['HTTP_HOST']??'');
        if ($actual!==$expected && ($port || $actual!==$host.':443')) return [];
        $out=[];
        foreach (self::enabled() as $key=>$name) if (ProviderClient::ready($key)) $out[$key]=$name;
        return $out;
    }
    private static function configured(string $key): void {
        ensure(isset(self::available()[$key]),self::DENIED,403);
    }

    private static function linked(string $key): bool {
        // Pending registrations reserve their identities until removed too.
        return (bool)value('SELECT 1 FROM social_accounts WHERE provider=? LIMIT 1',[$key]);
    }

    public static function admin(): void {
        $installed=self::installed();
        $active=self::enabled();
        $url=seoSiteUrl();
        echo '<section class="card pad stack" id="social-sign-in"><h2>Social sign-in</h2>';
        echo '<p>Members can register with a provider or connect one from Account settings. The community password remains available for recovery and administration.</p>';
        if (self::limited()) {
            echo '<p>Social sign-in is unavailable on local-only, restricted or password-protected installations. Configure providers on the public HTTPS installation. See SOCIAL-LOGIN.md.</p></section>';
            return;
        }
        if (!$installed) echo '<p>Back up your database, then run <code>php console.php social-setup</code> from the installation folder and refresh this page to unlock the settings.</p>';
        if (!$url) echo '<p>Save the public HTTPS site address above to see the exact callback addresses.</p>';
        if (maintenanceActive()) echo '<p>Sign-in through providers is paused during maintenance.</p>';
        echo '<p>Enter only public client IDs here. Keep secrets in the PHP service environment. Server IDs override saved IDs.</p>';
        if ($installed) echo '<input type="hidden" name="oauth_form" value="1">';
        foreach (ProviderClient::NAMES as $key=>$label) {
            $status=ProviderClient::status($key);
            $prefix='CX_OAUTH_'.strtoupper($key).'_';
            $on=isset($active[$key]);
            $linked=$installed && self::linked($key);
            $editable=$installed && !$status['locked'] && !$linked && !$on;
            $ready=$url && $status['transport'] && $status['secret']==='ready';
            $disabled=!$installed || (!$on && (!$ready || (!$editable && $status['id']!=='ready')));
            echo '<fieldset class="stack"><legend>'.esc($label).'</legend>'.
                '<label class="check"><input type="checkbox" name="oauth_'.$key.'"'.($on?' checked':'').($disabled?' disabled':'').'>Enable '.esc($label).' sign-in</label>';
            if ($url) echo '<small>Callback URL</small><code>'.esc(self::address($key)).'</code>';
            if ($editable) {
                $id=$status['id']==='ready'?setting('social_'.$key.'_id'):'';
                echo '<label>'.esc($label).($key==='facebook'?' public app ID':' public client ID').
                    '<input name="oauth_'.$key.'_id" value="'.esc($id).'" maxlength="256" autocomplete="off" spellcheck="false"></label>';
            }
            echo '<small>Public ID · '.($status['locked']?'Server setting <code>'.$prefix.'ID</code> · ':'').$status['id'].'</small>'.
                '<small>Private secret · <code>'.$prefix.'SECRET</code> · '.$status['secret'].'</small>';
            if (!$status['transport']) echo '<small>Enable the PHP cURL extension in the web service.</small>';
            if ($linked) echo '<small>The ID is locked while members or pending signups are linked. Keep the original ID when rotating the secret. Restore missing IDs through <code>'.$prefix.'ID</code>.</small>';
            elseif ($on && !$status['locked']) echo '<small>To change the ID, disable this provider and save first.</small>';
            echo '</fieldset>';
        }
        echo '<details class="stack"><summary>How to connect and test a provider</summary><ol>'.
            '<li>Create a Google web client, Facebook Login app or GitHub OAuth app for this installation. Register the matching callback URL above, including the query string.</li>'.
            '<li>Ask your host to set the private secret variable shown above in the PHP web service environment and reload PHP. Ensure PHP cURL can reach the provider over HTTPS.</li>'.
            '<li>Refresh this page, enter the public ID, enable the provider and save. These checks verify local settings only.</li>'.
            '<li>Keep your admin session open. In a private window, sign in with a community password, connect a test account in Account settings, sign out and try the provider. Disable the provider here if needed.</li>'.
            '</ol><small>Matching emails never grant access automatically. See SOCIAL-LOGIN.md and PROVIDERS.md in the installation folder.</small></details></section>';
    }
    public static function settings(string $url): array {
        global $admin;
        ensure($admin && !self::limited(),'Social sign-in settings are unavailable.',403);
        ensure(self::installed(),'Run social-setup before enabling provider sign-in.',403);
        $active=self::enabled();
        $values=$selected=[];
        foreach (ProviderClient::NAMES as $key=>$name) {
            $input='oauth_'.$key.'_id';
            $id=isset($_POST[$input])?field($input,256,false):null;
            $status=ProviderClient::status($key,$id);
            if ($id!==null) {
                ensure(!$status['locked'] && !isset($active[$key]) && !self::linked($key),
                    $name.' client ID is locked. Refresh General settings to see why.',403);
                ensure($status['id']!=='invalid','Enter a valid public '.$name.' application ID.');
                $values['social_'.$key.'_id']=$id;
            }
            if (!isset($_POST['oauth_'.$key])) continue;
            // An outage should not disable an active provider or prevent saving unrelated settings.
            if (!isset($active[$key]) || $url!==seoSiteUrl()) {
                ensure($url!=='','Set the public HTTPS site address before enabling '.$name.'.');
                ensure($status['id']==='ready','Enter the public '.$name.' application ID.');
                ensure($status['secret']==='ready','Set CX_OAUTH_'.strtoupper($key).'_SECRET in the PHP web service environment for '.$name.'.');
                ensure($status['transport'],'Enable PHP cURL before enabling '.$name.'.');
            }
            $selected[]=$key;
        }
        $values['social_providers']=implode(',',$selected);
        return $values;
    }

    public static function choices(bool $new,int $download=0): void {
        global $me;
        if ($me || ($new && self::signupHint()!==null)) return;
        $available=self::available();
        if (!$available) return;
        if ($new) echo form('social-register');
        if ($new && $download) echo '<input type="hidden" name="return_download" value="'.$download.'">';
        echo '<div class="stack"><small>'.($new?'Register with a provider':'Or use a connected account').'</small>';
        foreach ($available as $key=>$name) {
            echo '<button class="soft" formnovalidate name="'.($new?'provider':'identity_login').'" value="'.$key.'">'.
                ($new?'Register with ':'Sign in with ').esc($name).'</button>';
        }
        echo '</div>';
        if ($new) echo '</form>';
    }
    public static function memberPanel(): void {
        global $me;
        if (!self::installed() || !$me || !$me['password'] || Assurance::restricted()) return;
        $options=self::available();
        $linked=array_column(rows('SELECT provider FROM social_accounts WHERE owner_id=?',[$me['id']]),'provider');
        if (!$options && !$linked) return;
        echo '<section class="card pad stack" id="connected"><h2>Connected accounts</h2><p>Confirm your community password to connect or disconnect a provider. Keep your password for recovery.</p>';
        foreach (ProviderClient::NAMES as $key=>$name) {
            $active=in_array($key,$linked,true);
            if (!$active && !isset($options[$key])) continue;
            echo form($active?'social-unlink':'social-link').'<input type="hidden" name="provider" value="'.$key.'">'.
                '<label>Community password for '.esc($name).'<input name="password" type="password" autocomplete="current-password" maxlength="512" required></label>'.
                '<button class="soft">'.($active?'Disconnect ':'Connect ').esc($name).'</button></form>';
        }
        echo '</section>';
    }
    public static function manage(string $action,string $remote): string {
        global $me;
        $uid=member();
        $key=field('provider',16);
        ensure(self::installed() && isset(ProviderClient::NAMES[$key]) && !Assurance::restricted(),self::DENIED,403);
        applyFloodRule('login-ip',$remote);
        applyFloodRule('login-email',strtolower($me['email']));
        ensure($me['password'] && password_verify(secretField('password'),$me['password']),self::DENIED,403);
        if ($action==='social-link') return self::begin($key,'link');
        unset($_SESSION['oauth']);
        return atomic(static function()use($uid,$key) {
            refreshViewer();
            ensure(member()===$uid,self::DENIED,403);
            ensure(query('DELETE FROM social_accounts WHERE owner_id=? AND provider=?',[$uid,$key])->rowCount()===1,'Connection not found.',404);
            query('UPDATE users SET version=version+1 WHERE id=?',[$uid]);
            audit($uid,'Disconnected sign-in provider '.$key);
            sessionFor(one('SELECT * FROM users WHERE id=?',[$uid]));
            $_SESSION['notice']='Disconnected. Other sessions have been signed out.';
            return '?p=settings#connected';
        });
    }

    public static function begin(string $key,string $purpose): string {
        global $me;
        self::configured($key);
        ensure(($purpose==='link')===(bool)$me && empty($_SESSION['second']),self::DENIED,403);
        if ($purpose==='register') ensure(setting('registration')==='open','Registration is closed.',403);
        unset($_SESSION['social_signup']);
        $_SESSION['oauth']=['provider'=>$key,'purpose'=>$purpose,'state'=>bin2hex(random_bytes(32)),
            'download'=>returnDownloadId($_POST['return_download']??null),
            'next'=>$purpose==='login'?loginDestination():'',
            'verifier'=>bin2hex(random_bytes(32)),'redirect'=>self::address($key),'client'=>ProviderClient::clientKey($key),
            'uid'=>$me['id']??0,'version'=>$me['version']??0,'until'=>time()+600];
        return '?p=oauth-continue';
    }

    private static function checkFlow(array $flow): void {
        global $me;
        $key=$flow['provider']??'';
        self::configured($key);
        ensure($flow['until']>time() && ($me['id']??0)===$flow['uid'] && ($me['version']??0)===$flow['version']
            && $flow['redirect']===self::address($key) && hash_equals(ProviderClient::clientKey($key),$flow['client']),
            self::DENIED,403);
    }

    public static function proceed(): never {
        $flow=$_SESSION['oauth']??[];
        self::checkFlow($flow);
        $key=$flow['provider'];
        $url=ProviderClient::authorize($key,$flow['redirect'],$flow['state'],$flow['verifier'],$flow['client']);
        // Navigate from a fresh GET so the site's form-action policy stays
        // same-origin. The authorization address never comes from the browser.
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'.
            '<title>Connect account</title><link rel="stylesheet" href="theme.css"><main class="wrap narrow"><section class="card pad stack">'.
            '<h1>Continue to '.esc(ProviderClient::NAMES[$key]).'</h1><p>Choose your account on the provider’s website. Only enter your community password here.</p>'.
            '<a class="btn primary" rel="noreferrer noopener" href="'.esc($url).'">Continue to '.esc(ProviderClient::NAMES[$key]).'</a>'.
            '<a href="./">Cancel</a></section></main></html>';
        exit;
    }

    public static function callback(): string {
        global $me;
        header('Referrer-Policy: no-referrer');
        $flow=$_SESSION['oauth']??[];
        unset($_SESSION['oauth']);
        self::checkFlow($flow);
        $key=$flow['provider'];
        $code=$_GET['code']??null;
        ensure(($_GET['provider']??null)===$key && !isset($_GET['error']) && is_string($_GET['state']??null)
            && hash_equals($flow['state'],$_GET['state']) && is_string($code) && strlen($code)<=4096
            && preg_match('/^[!-~]+$/D',$code),self::DENIED,403);
        // Network I/O happens before starting any database transaction.
        try {$account=ProviderClient::identity($key,$flow['redirect'],$code,$flow['verifier'],$flow['client']);}
        catch (Throwable) {throw new Problem(self::DENIED,403);}
        ensure(is_string($account['subject']??null) && $account['subject']!=='' && strlen($account['subject'])<=255,self::DENIED,403);
        $hash=hash('sha256',$key."\0".$flow['client']."\0".$account['subject']);
        $proof=['provider'=>$key,'identity'=>$hash,'client'=>$flow['client']];
        $download=(int)($flow['download']??0);
        if ($flow['purpose']==='register') {
            ensure(setting('registration')==='open' && !self::taken($hash),self::DENIED,403);
            $hint=$account['email']??'';
            sessionFor(null);
            $_SESSION['social_signup']=$proof+['until'=>time()+900,'email'=>is_string($hint)&&filter_var($hint,FILTER_VALIDATE_EMAIL)?$hint:''];
            return '?p=register'.($download?'&next=download&id='.$download:'');
        }
        if ($flow['purpose']==='link') {
            return atomic(static function()use($flow,$proof,$key) {
                refreshViewer();self::checkFlow($flow);
                $uid=member();
                self::save($proof,$uid,null);
                audit($uid,'Connected sign-in provider '.$key);
                sessionFor(one('SELECT * FROM users WHERE id=?',[$uid]));
                $_SESSION['notice']='Account connected.';
                return '?p=settings#connected';
            });
        }
        $user=one('SELECT u.* FROM users u JOIN social_accounts s ON u.id=s.owner_id WHERE s.identity_key=? AND s.provider=?',[$hash,$key]);
        ensure($user && !$user['blocked'] && $user['password'] && $user['email'],self::DENIED,403);
        applyFloodRule('login-email',strtolower($user['email']));
        return completeCommunityLogin($user,$flow['next']??($download?'?p=downloads&id='.$download:''));
    }

    private static function taken(string $hash): bool {
        return (bool)value('SELECT 1 FROM social_accounts s LEFT JOIN registration_requests r ON r.id=s.request_id
            WHERE s.identity_key=? AND (s.owner_id IS NOT NULL OR r.expires>?)',[$hash,time()]);
    }

    public static function signupHint(): ?array {
        $data=$_SESSION['social_signup']??null;
        if (!$data) return null;
        $key=$data['provider'];
        if ($data['until']<=time() || !isset(self::available()[$key]) || !hash_equals(ProviderClient::clientKey($key),$data['client'])) {
            unset($_SESSION['social_signup']);
            return null;
        }
        return $data;
    }
    public static function signupProof(): ?array {
        if (!isset($_POST['social_finish'])) return null;
        $data=self::signupHint();
        ensure($data && $_POST['social_finish']==='1',self::DENIED,403);
        return $data;
    }
    public static function save(array $data,?int $uid,?int $request): void {
        global $db;
        $key=$data['provider'];
        self::configured($key);
        ensure($db->inTransaction() && hash_equals(ProviderClient::clientKey($key),$data['client']),self::DENIED,403);
        query('DELETE FROM social_accounts WHERE identity_key=? AND request_id IN (SELECT id FROM registration_requests WHERE expires<=?)',[$data['identity'],time()]);
        ensure(!self::taken($data['identity']) && (!$uid || !value('SELECT 1 FROM social_accounts WHERE owner_id=? AND provider=?',[$uid,$key])),
            self::DENIED,403);
        query('INSERT INTO social_accounts(identity_key,provider,owner_id,request_id,linked_at) VALUES(?,?,?,?,?)',
            [$data['identity'],$key,$uid,$request,time()]);
    }
    public static function activate(int $request,int $uid): void {
        if (self::installed()) query('UPDATE social_accounts SET owner_id=?,request_id=NULL WHERE request_id=?',[$uid,$request]);
    }
    public static function forget(int $uid): void {
        if (self::installed()) query('DELETE FROM social_accounts WHERE owner_id=?',[$uid]);
    }
}
