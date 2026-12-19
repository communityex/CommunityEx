<?php
declare(strict_types=1);

/** Optional authenticator enrollment. The database and session files only
 * receive authenticated ciphertext. Back up two-step.key separately.
 */
final class TwoStep {
    private const UNAVAILABLE='Authenticator storage is unavailable. Use a recovery code or contact the site owner.';

    private static function key(bool $create): string {
        $root=realpath(dataDir());
        $web=realpath(__DIR__.'/public');
        ensure($root && (!$web || !str_starts_with(strtolower($root.DIRECTORY_SEPARATOR),strtolower($web.DIRECTORY_SEPARATOR))),cxText(self::UNAVAILABLE),503);
        $file=$root.'/two-step.key';
        ensure(!is_link($file),cxText(self::UNAVAILABLE),503);
        // Setup holds the database write lock. Never silently replace a lost
        // key when existing users still have encrypted authenticator secrets.
        if ($create && !file_exists($file) && !value('SELECT 1 FROM two_step LIMIT 1')) {
            $old=umask(0077);
            try {$fp=@fopen($file,'xb');}
            finally {umask($old);}
            ensure($fp,cxText(self::UNAVAILABLE),503);
            try {
                ensure(@fwrite($fp,random_bytes(32))===32 && @fflush($fp),cxText(self::UNAVAILABLE),503);
            } finally {fclose($fp);}
        }
        // Windows inherits the private data folder's NTFS ACL on creation.
        ensure(is_file($file) && (PHP_OS_FAMILY==='Windows' || (@fileperms($file)&0077)===0),cxText(self::UNAVAILABLE),503);
        $key=@file_get_contents($file,false,null,0,33);
        ensure(is_string($key) && strlen($key)===32,cxText(self::UNAVAILABLE),503);
        return $key;
    }
    public static function seal(int $uid,string $purpose,#[SensitiveParameter] string $plain,bool $create=false): string {
        $aad="CommunityEx/two-step/$uid/$purpose";
        if (function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')) {
            $nonce=random_bytes(24);
            $data=sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain,$aad,$nonce,self::key($create));
            return 's1:'.base64_encode($nonce.$data);
        }
        ensure(function_exists('openssl_encrypt') && in_array('aes-256-gcm',openssl_get_cipher_methods(),true),cxText(self::UNAVAILABLE),503);
        $iv=random_bytes(12);
        $data=openssl_encrypt($plain,'aes-256-gcm',self::key($create),OPENSSL_RAW_DATA,$iv,$tag,$aad,16);
        ensure(is_string($data) && strlen($tag)===16,cxText(self::UNAVAILABLE),503);
        return 'g1:'.base64_encode($iv.$tag.$data);
    }
    public static function open(int $uid,string $purpose,#[SensitiveParameter] string $box): string {
        $aad="CommunityEx/two-step/$uid/$purpose";
        $data=base64_decode(substr($box,3),true);
        ensure(is_string($data),cxText(self::UNAVAILABLE),503);
        $plain=match (substr($box,0,3)) {
            's1:'=>strlen($data)>40 && function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_decrypt')
                ?sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($data,24),$aad,substr($data,0,24),self::key(false)):false,
            'g1:'=>strlen($data)>28 && function_exists('openssl_decrypt')
                ?openssl_decrypt(substr($data,28),'aes-256-gcm',self::key(false),OPENSSL_RAW_DATA,substr($data,0,12),substr($data,12,16),$aad):false,
            default=>false
        };
        ensure(is_string($plain),cxText(self::UNAVAILABLE),503);
        return $plain;
    }
    public static function base32(#[SensitiveParameter] string $seed): string {
        $alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $out='';$bits=0;$buffer=0;
        foreach (str_split($seed) as $byte) {
            $buffer=($buffer<<8)|ord($byte);
            $bits+=8;
            while ($bits>=5) {
                $bits-=5;
                $out.=$alphabet[($buffer>>$bits)&31];
            }
            $buffer&=(1<<$bits)-1;
        }
        if ($bits) $out.=$alphabet[$buffer<<(5-$bits)];
        return $out;
    }
    // RFC 6238 with the interoperable SHA-1, six-digit, 30-second profile.
    public static function code(#[SensitiveParameter] string $seed,int $step): string {
        $mac=hash_hmac('sha1',pack('J',$step),$seed,true);
        $offset=ord($mac[19])&15;
        $part=unpack('N',$mac,$offset)[1]&0x7fffffff;
        return str_pad((string)($part%1000000),6,'0',STR_PAD_LEFT);
    }
    public static function matchStep(#[SensitiveParameter] string $seed,#[SensitiveParameter] string $code): int {
        if (strlen($seed)!==20 || !preg_match('/^[0-9]{6}$/D',$code)) return -1;
        $now=intdiv(time(),30);
        $found=-1;
        foreach ([$now-1,$now,$now+1] as $step)
            if (hash_equals(self::code($seed,$step),$code)) $found=$step;
        return $found;
    }
    public static function recoveryDigest(int $uid,#[SensitiveParameter] string $code): string {
        // Each lookup code has 128 independently random bits.
        $normalized=strtoupper(str_replace(['-',' '],'',$code));
        return hash('sha256',"CommunityEx/recovery/$uid/".$normalized);
    }
    public static function pending(string $key,int $uid,int $version): ?string {
        $entry=$_SESSION[$key]??null;
        if (!$entry || $entry['user']!==$uid || $entry['version']!==$version || $entry['expires']<=time()) {
            unset($_SESSION[$key]);
            return null;
        }
        return self::open($uid,$key.'/'.$version,$entry['box']);
    }
    public static function remember(string $key,int $uid,int $version,#[SensitiveParameter] string $text,int $seconds): void {
        $_SESSION[$key]=['user'=>$uid,'version'=>$version,'expires'=>time()+$seconds,
            'box'=>self::seal($uid,$key.'/'.$version,$text,$key==='two_step_setup')];
    }
}

// Call in the same transaction that checks the pending login's user version.
function verifySecondFactor(int $uid,#[SensitiveParameter] string $code): bool {
    if ($uid<1 || strlen($code)>80) return false;
    $code=str_replace([' ','-'],'',$code);
    if (preg_match('/^[a-f0-9]{32}$/iD',$code)) {
        return query('DELETE FROM recovery_codes WHERE user=? AND digest=? AND EXISTS(SELECT 1 FROM two_step WHERE user=?)',
            [$uid,TwoStep::recoveryDigest($uid,$code),$uid])->rowCount()===1;
    }
    if (!preg_match('/^[0-9]{6}$/D',$code)) return false;
    $box=value('SELECT secret FROM two_step WHERE user=?',[$uid]);
    if (!$box) return false;
    $step=TwoStep::matchStep(TwoStep::open($uid,'seed',$box),$code);
    // The conditional update rejects a repeated code even across two sessions.
    return $step>=0 && query('UPDATE two_step SET last_step=? WHERE user=? AND secret=? AND last_step<?',
        [$step,$uid,$box,$step])->rowCount()===1;
}

function twoStepChange(string $action): string {
    global $me;
    $uid=$me['id'];
    $version=$me['version'];
    ensure(($_SESSION['uid']??null)===$uid && ($_SESSION['version']??null)===$version,cxText('Sign in again.'),403);
    $return='?p=settings#two-step';
    if ($action==='two-step-finish') {
        unset($_SESSION['two_step_setup'],$_SESSION['two_step_codes']);
        return $return;
    }
    ensure(in_array($action,['two-step-start','two-step-enable','two-step-disable'],true),cxText('Invalid action.'));
    $active=(bool)value('SELECT 1 FROM two_step WHERE user=?',[$uid]);
    ensure($active===($action==='two-step-disable'),cxText('Two-step settings changed. Please reload the page.'),409);
    if ($action!=='two-step-enable') {
        ensure(!empty($me['password']) && password_verify(secretField('current'),$me['password']),cxText('Current password incorrect.'),403);
    }
    if ($action==='two-step-start') {
        TwoStep::remember('two_step_setup',$uid,$version,random_bytes(20),600);
        return $return;
    }
    $code=$_POST['code']??null;
    ensure(is_string($code) && strlen($code)<=80,cxText('Enter a verification code.'));
    if ($active) {
        ensure(verifySecondFactor($uid,$code),cxText('Enter a fresh authenticator code or unused recovery code.'),403);
        query('DELETE FROM recovery_codes WHERE user=?',[$uid]);
        query('DELETE FROM two_step WHERE user=?',[$uid]);
    } else {
        // Enrollment proof comes from the current-password step. It is bound
        // to this session and account version and expires after ten minutes.
        $seed=TwoStep::pending('two_step_setup',$uid,$version);
        ensure($seed!==null,cxText('Setup expired. Start again with your current password.'),403);
        $step=TwoStep::matchStep($seed,str_replace(' ','',$code));
        ensure($step>=0,cxText('Enter a current six-digit authenticator code.'),403);
        add('two_step',['user'=>$uid,'secret'=>TwoStep::seal($uid,'seed',$seed),'last_step'=>$step]);
        $backup=[];
        for ($n=0;$n<10;$n++) {
            $item=implode('-',str_split(strtoupper(bin2hex(random_bytes(16))),8));
            add('recovery_codes',['user'=>$uid,'digest'=>TwoStep::recoveryDigest($uid,$item)]);
            $backup[]=$item;
        }
    }
    ensure(query('UPDATE users SET version=version+1 WHERE id=? AND version=?',[$uid,$version])->rowCount()===1,cxText('Sign in again.'),403);
    audit($uid,$active?'Disabled two-step sign-in':'Enabled two-step sign-in');
    $me['version']++;
    sessionFor($me);
    if (!$active) TwoStep::remember('two_step_codes',$uid,$me['version'],implode("\n",$backup),300);
    $_SESSION['notice']=$active?cxText('Two-step sign-in is off.'):cxText('Two-step sign-in is on. Save your recovery codes now.');
    return $return;
}

function twoStepSettings(): void {
    global $me;
    $uid=$me['id'];
    $active=(bool)value('SELECT 1 FROM two_step WHERE user=?',[$uid]);
    $password=input('current',cxText('Current password'),'','password',512);
    echo '<section class="card pad" id="two-step"><h2>'.cxHtml('Two-step sign-in').'</h2>';
    if ($active && ($codes=TwoStep::pending('two_step_codes',$uid,$me['version']))!==null) {
        unset($_SESSION['two_step_codes']);
        echo '<p>'.cxHtml('Save these recovery codes in a secure place. Each works once. This is the only time they will appear.').'</p>';
        echo '<pre class="body"><code>'.esc($codes).'</code></pre>'.form('two-step-finish').'<button class="primary">'.cxHtml('I saved my recovery codes').'</button></form>';
    } elseif ($active) {
        $left=value('SELECT count(*) FROM recovery_codes WHERE user=?',[$uid]);
        echo '<p>'.cxHtml('Enabled. You have {count} unused recovery codes.',['count'=>(int)$left]).'</p><details><summary>'.cxHtml('Turn off two-step sign-in').'</summary>';
        echo '<p>'.cxHtml('This also invalidates any unused recovery codes.').'</p>'.form('two-step-disable').$password;
        echo '<label>'.cxHtml('Authenticator or recovery code').'<input name="code" type="text" autocomplete="one-time-code" maxlength="80" required></label>';
        echo '<button class="soft">'.cxHtml('Turn off two-step sign-in').'</button></form></details>';
    } elseif (($seed=TwoStep::pending('two_step_setup',$uid,$me['version']))!==null) {
        echo '<p>'.cxHtml('In your authenticator app, add a time-based account manually. Enter this setup key and select SHA-1, six digits and a 30-second interval. Keep the key private.').'</p>';
        echo '<p><code>'.esc(TwoStep::base32($seed)).'</code></p><p>'.cxHtml('Complete setup within ten minutes.').'</p>';
        echo form('two-step-enable').'<label>'.cxHtml('Six-digit code').'<input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></label>';
        echo '<button class="primary">'.cxHtml('Enable two-step sign-in').'</button></form>'.form('two-step-finish').'<button class="plain">'.cxHtml('Cancel setup').'</button></form>';
    } else {
        echo '<p>'.cxHtml('Optional. Use a code from an authenticator app after entering your password.').'</p>';
        echo form('two-step-start').$password.'<button class="soft">'.cxHtml('Set up authenticator').'</button></form>';
    }
    echo '</section>';
}
