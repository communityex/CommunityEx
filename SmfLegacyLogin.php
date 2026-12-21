<?php
declare(strict_types=1);

/** Explicitly enabled for a private, local SMF 2.0.19 migration only.
 * Keep only an Argon2id verifier bound to this identity. The original fast
 * digest is never written into the application database or a log.
 */
final class SmfLegacyLogin {
    public const PREFIX='cx-smf20:';
    private static function bind(int $id,string $name,#[SensitiveParameter] string $digest): string {
        return 'communityex-smf20:'.$id.':'.strtolower($name).':'.$digest;
    }
    public static function wrap(int $id,string $name,#[SensitiveParameter] string $digest): string {
        ensure(PHP_SAPI==='cli' && getenv('CX_LOCAL_ONLY')==='1' && $id>1
            && preg_match('/^[\x20-\x7e]{1,80}$/D',$name) && preg_match('/^[a-f0-9]{40}$/D',$digest),'Unsupported SMF credential.');
        return self::PREFIX.base64_encode($name).':'.password_hash(self::bind($id,$name,$digest),PASSWORD_ARGON2ID);
    }
    public static function verify(int $id,#[SensitiveParameter] string $record,#[SensitiveParameter] string $password): bool {
        if (getenv('CX_LOCAL_ONLY')!=='1' || $id<=1 || !str_starts_with($record,self::PREFIX)
            || $password==='' || str_contains($password,"\0") || strlen($record)>260) return false;
        $parts=explode(':',substr($record,strlen(self::PREFIX)),2);
        if(count($parts)!==2 || !str_starts_with($parts[1],'$argon2id$'))return false;
        $name=base64_decode($parts[0],true);
        if ($name===false || !preg_match('/^[\x20-\x7e]{1,80}$/D',$name))return false;
        // Only SMF's 2.0 login convention, using its original username.
        $legacy=sha1(strtolower($name).$password);
        return password_verify(self::bind($id,$name,$legacy),$parts[1]);
    }
    public static function exchange(#[SensitiveParameter] array $user,#[SensitiveParameter] string $password): bool {
        if ($user['blocked'] || !self::verify($user['id'],$user['password'],$password))return false;
        $native=password_hash($password,PASSWORD_ARGON2ID);
        return query('UPDATE users SET password=? WHERE id=? AND version=? AND password=? AND blocked=0',
            [$native,$user['id'],$user['version'],$user['password']])->rowCount()===1;
    }
}
