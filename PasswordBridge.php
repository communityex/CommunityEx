<?php
declare(strict_types=1);
require_once __DIR__.'/AccountActivation.php';

/**
 * Short-lived credentials from the operator's separate, opt-in import.
 * Only a native CommunityEx password can activate a local account.
 */
final class PasswordBridge {
    private const LIFETIME=604800;

    private static function sodium(): bool {
        return function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')
            && function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_decrypt');
    }

    private static function openssl(): bool {
        return function_exists('openssl_encrypt') && function_exists('openssl_decrypt')
            && function_exists('openssl_get_cipher_methods')
            && in_array('aes-256-gcm',openssl_get_cipher_methods(),true);
    }

    private static function key(): ?string {
        if (defined('HOSTED_PATH') || !Assurance::validProfile() || Assurance::restricted()
            || !defined('PASSWORD_ARGON2ID') || (!self::sodium() && !self::openssl())) return null;
        $hex=getenv('CX_PASSWORD_IMPORT_KEY');
        if (!is_string($hex) || !preg_match('/^[0-9a-f]{64}$/D',$hex)) return null;
        $key=hex2bin($hex);
        // Reject obvious placeholders. Operators must generate a separate random key.
        return strlen(count_chars($key,3))>=12?$key:null;
    }

    public static function enabled(): bool {
        return self::key()!==null;
    }

    // Accept only native, bounded encodings before asking PHP to run a verifier.
    public static function supported(#[SensitiveParameter] string $hash,#[SensitiveParameter] string $smfPrefix=''): bool {
        if (strlen($hash)>128) return false;
        // SMF benchmarks its server at installation and can select cost 14.
        // This exception requires the verified SMF login-name prefix.
        if (preg_match('~^\$2y\$1[0-3]\$[./a-zA-Z0-9]{53}$~D',$hash) ||
            (preg_match('/^[\x20-\x7e]{1,56}$/D',$smfPrefix) && trim($smfPrefix)!==''
                && preg_match('~^\$2y\$14\$[./a-zA-Z0-9]{53}$~D',$hash)))
            return password_get_info($hash)['algoName']==='bcrypt';
        if (!preg_match('~^\$(argon2id|argon2i)\$v=19\$m=([1-9][0-9]{4,5}),t=([2-5]),p=[1-4]\$([A-Za-z0-9+/]{22})\$([A-Za-z0-9+/]{43})$~D',$hash,$m)) return false;
        if ((int)$m[2]<19456 || (int)$m[2]>131072 || ($m[1]==='argon2i' && (int)$m[3]<3)) return false;
        foreach ([$m[4],$m[5]] as $part) {
            $raw=base64_decode($part,true);
            if ($raw===false || rtrim(base64_encode($raw),'=')!==$part) return false;
        }
        return password_get_info($hash)['algoName']===$m[1];
    }

    private static function context(int $id,int $version,#[SensitiveParameter] string $email,int $expires): string {
        return json_encode(['CommunityEx/import-password/v1',$id,$version,strtolower($email),$expires],JSON_THROW_ON_ERROR);
    }

    private static function validPrefix(#[SensitiveParameter] string $hash,#[SensitiveParameter] string $prefix): bool {
        return $prefix==='' || (str_starts_with($hash,'$2y$') && preg_match('/^[\x20-\x7e]{1,60}$/D',$prefix));
    }

    private static function validMybbWrapper(#[SensitiveParameter] string $hash,string $prefix,
                                             #[SensitiveParameter] mixed $salt): bool {
        return $prefix==='' && str_starts_with($hash,'$argon2id$') &&
            is_string($salt) && preg_match('/^[a-zA-Z0-9]{8}$/D',$salt);
    }

    private static function seal(#[SensitiveParameter] string $key,#[SensitiveParameter] string $payload,
                                 #[SensitiveParameter] string $context): string {
        if (self::sodium()) {
            $nonce=random_bytes(24);
            $cipher=sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($payload,$context,$nonce,$key);
            return 's1:'.base64_encode($nonce.$cipher);
        }
        $iv=random_bytes(12);
        $cipher=openssl_encrypt($payload,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,$context,16);
        ensure(is_string($cipher) && is_string($tag) && strlen($tag)===16,'Cannot protect the imported credential.',503);
        return 'g1:'.base64_encode($iv.$tag.$cipher);
    }

    private static function open(#[SensitiveParameter] string $key,#[SensitiveParameter] string $sealed,
                                 #[SensitiveParameter] string $context): ?array {
        if (strlen($sealed)>320) return null;
        $raw=base64_decode(substr($sealed,3),true);
        if ($raw===false || base64_encode($raw)!==substr($sealed,3)) return null;
        $payload=match(substr($sealed,0,3)) {
            's1:'=>strlen($raw)>40 && self::sodium()
                ?sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw,24),$context,substr($raw,0,24),$key):false,
            'g1:'=>strlen($raw)>28 && self::openssl()
                ?openssl_decrypt(substr($raw,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),$context):false,
            default=>false
        };
        if (!is_string($payload)) return null;
        $parts=json_decode($payload,true,3);
        if (!is_array($parts) || !array_is_list($parts) || !in_array(count($parts),[2,3],true)
            || !is_string($parts[0]) || !is_string($parts[1])
            || (count($parts)===3 && !self::validMybbWrapper($parts[0],$parts[1],$parts[2]))
            || !self::supported($parts[0],$parts[1]) || !self::validPrefix($parts[0],$parts[1])) return null;
        return $parts;
    }

    // The import command has already checked source identity and eligibility.
    // Recheck the local row on insertion and never replace an outstanding grant.
    public static function stage(int $id,int $version,#[SensitiveParameter] string $email,
                                 #[SensitiveParameter] string $hash,int $expires,#[SensitiveParameter] string $prefix='',
                                 #[SensitiveParameter] ?string $mybbSalt=null): void {
        ensure(PHP_SAPI==='cli','Operator access required.',403);
        $key=self::key();
        ensure($key!==null,'Password import is unavailable.',503);
        $now=time();
        ensure($id>1 && $version>0 && $expires>$now && $expires<=$now+self::LIFETIME
            && activationMailbox($email) && self::supported($hash,$prefix) && self::validPrefix($hash,$prefix),'Invalid imported credential.');
        // SMF's optional account-name prefix must stay confidential and bound
        // to the matching verifier, even if the local display name changes.
        $parts=[$hash,$prefix];
        if ($mybbSalt!==null) {
            ensure(self::validMybbWrapper($hash,$prefix,$mybbSalt),'Invalid MyBB wrapper.');
            $parts[]=$mybbSalt;
        }
        $payload=json_encode($parts,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $sealed=self::seal($key,$payload,self::context($id,$version,$email,$expires));
        $insert=query("INSERT INTO import_credentials(user,version,expires,sealed)
            SELECT id,version,?,? FROM users u WHERE id=? AND version=? AND email=?
                AND blocked=0 AND role='member' AND password IS NULL
                AND NOT EXISTS(SELECT 1 FROM two_step WHERE user=u.id)
                AND EXISTS(SELECT 1 FROM legacy WHERE kind='members' AND local_id=u.id)
            ON CONFLICT(user) DO NOTHING",[$expires,$sealed,$id,$version,$email]);
        ensure($insert->rowCount()===1,'Imported account changed or already staged.',409);
    }

    // Called only after the normal login limits and challenge. No session is
    // established here. The caller retains all ordinary sign-in checks.
    public static function exchange(#[SensitiveParameter] array $user,#[SensitiveParameter] string $password): ?array {
        $key=self::key();
        $id=$user['id']??0;
        $version=$user['version']??0;
        $email=$user['email']??null;
        if ($key===null || !is_int($id) || $id<=1 || !is_int($version) || $version<1
            || ($user['role']??'')!=='member' || ($user['blocked']??1)!==0
            || !array_key_exists('password',$user) || $user['password']!==null
            || !is_string($email) || !activationMailbox($email) || strlen($password)>512
            || str_contains($password,"\0") || !mb_check_encoding($password,'UTF-8')) return null;
        $row=one('SELECT sealed,expires FROM import_credentials WHERE user=? AND version=?',[$id,$version]);
        $expires=$row['expires']??0;
        $now=time();
        if (!is_int($expires) || $expires<=$now || $expires>$now+self::LIFETIME) return null;
        $sealed=$row['sealed'];
        $parts=self::open($key,$sealed,self::context($id,$version,$email,$expires));
        if (!$parts) return null;
        [$hash,$prefix]=$parts;
        if (str_starts_with($hash,'$2y$') && strlen($prefix)+strlen($password)>=72) return null;
        // Reproduce the original MyBB input only for the one-time Argon2id
        // check. Never accept the source digest as a password or save it.
        $input=isset($parts[2])?md5(md5($parts[2]).md5($password)):$prefix.$password;
        if (!password_verify($input,$hash)) return null;

        // Do both costly password operations outside the write transaction.
        // A password below current policy leaves verified recovery available.
        try {$native=passwordFor($password);}
        catch (Problem) {return null;}
        $email=strtolower($email);
        return atomic(static function() use($id,$version,$email,$expires,$sealed,$native): ?array {
            global $db;
            if (!self::enabled() || $expires<=time()) return null;
            // Reuse the same duplicate, staff, group and source-state checks
            // as email activation. The ticket exists only for this comparison.
            $ticket=hash('sha256',$sealed);
            $eligible=activationRecipient(['user'=>$id,'version'=>$version,'expires'=>$expires,
                'ticket'=>$ticket,'address_hash'=>hash_hmac('sha256',$email,$ticket)]);
            if ($eligible!==$email) return null;
            // Lock and recheck exactly the grant we verified. MySQL forbids
            // reading it in the UPDATE whose trigger consumes it. SQLite's
            // The SQLite write reservation already holds the writer lock.
            $current=one('SELECT sealed,expires FROM import_credentials WHERE user=? AND version=?'.
                (isServerDb($db)?' FOR UPDATE':''),[$id,$version]);
            if (!$current || $current['expires']!==$expires || $expires<=time()
                || !hash_equals($sealed,$current['sealed'])) return null;
            $changed=query("UPDATE users SET password=?,version=version+1
                WHERE id=? AND version=? AND role='member' AND blocked=0 AND password IS NULL",
                [$native,$id,$version]);
            if ($changed->rowCount()!==1) return null;
            // The users update trigger consumes the staged credential.
            query('DELETE FROM activation_requests WHERE user=?',[$id]);
            audit($id,'Activated imported account by password');
            return one('SELECT * FROM users WHERE id=?',[$id]);
        });
    }
}
