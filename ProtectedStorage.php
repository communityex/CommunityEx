<?php
declare(strict_types=1);

// Raw bytes under the document root require an independent web server denial.
// An operator enables the option only after configuring that denial.
final class ProtectedStorage {
    public const ALIAS='protected-web';
    private const GUARDS=[
        '.htaccess'=>"Require all denied\n",
        'web.config'=>"<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<configuration><system.webServer><security><requestFiltering><hiddenSegments><add segment=\"attachments\" /></hiddenSegments></requestFiltering></security><handlers><clear /></handlers></system.webServer></configuration>\n",
        'index.html'=>"<!doctype html><title>Unavailable</title>\n"
    ];
    private const ERROR='Protected attachment storage is unavailable. Check the server denial, folder and guard files.';

    public static function available(): bool {
        return getenv('CX_PROTECTED_WEB')==='1';
    }

    private static function folder(bool $create): string {
        ensure(self::available(),self::ERROR,503);
        $public=__DIR__.DIRECTORY_SEPARATOR.'public';
        $root=$public.DIRECTORY_SEPARATOR.'attachments';
        clearstatcache(true);
        ensure(is_dir($public) && !is_link($public) && realpath($public)===$public && !is_link($root),self::ERROR,503);
        if ($create && !is_dir($root)) ensure(@mkdir($root,0700),self::ERROR,503);
        ensure(is_dir($root) && realpath($root)===$root,self::ERROR,503);
        nativeDisjoint($root,realpath(dataDir())?:dataDir());
        foreach (array_keys(STORAGE) as $kind)
            foreach (storageChoices($kind) as $path) nativeDisjoint($root,@realpath($path)?:$path);
        return $root;
    }

    public static function provision(): void {
        $root=self::folder(true);
        $entries=@scandir($root);
        ensure($entries && !array_diff($entries,['.','..',...array_keys(self::GUARDS)]),
            'Choose an empty public/attachments directory for setup.');
        foreach (self::GUARDS as $name=>$value) {
            $path=$root.DIRECTORY_SEPARATOR.$name;
            ensure(!is_link($path),self::ERROR,503);
            if (file_exists($path)) continue;
            $fp=@fopen($path,'xb');
            ensure($fp,self::ERROR,503);
            try {ensure(fwrite($fp,$value)===strlen($value) && fsync($fp),self::ERROR,503);}
            finally {fclose($fp);}
        }
        $probe=self::root(true).DIRECTORY_SEPARATOR.'.probe-'.bin2hex(random_bytes(16));
        $fp=@fopen($probe,'xb');
        ensure($fp,self::ERROR,503);
        fclose($fp);
        ensure(@unlink($probe),self::ERROR,503);
    }

    public static function root(bool $write=false): string {
        $root=self::folder(false);
        foreach (self::GUARDS as $name=>$content) {
            $path=$root.DIRECTORY_SEPARATOR.$name;
            $st=@lstat($path);
            ensure($st && $st['nlink']===1 && is_file($path) && !is_link($path) && $st['size']===strlen($content)
                && @file_get_contents($path)===$content,self::ERROR,503);
        }
        if ($write && PHP_OS_FAMILY!=='Windows') ensure(is_writable($root),self::ERROR,503);
        return $root;
    }

    public static function ready(): bool {
        try {self::root();return true;} catch (Problem) {return false;}
    }

    // A short-lived link is scoped to one running session, file and action.
    // Never put the physical name, session ID or form token in the URL.
    private static function signature(int $file,string $action,int $expires): string {
        ensure(session_status()===PHP_SESSION_ACTIVE && session_id()!=='' &&
            is_string($_SESSION['csrf']??null) && strlen($_SESSION['csrf'])>=32,'File unavailable.',404);
        $_SESSION['attachment_secret']??=bin2hex(random_bytes(32));
        return hash_hmac('sha256',implode('|',['attachment-v1',session_id(),$file,$action,$expires]),$_SESSION['attachment_secret']);
    }

    public static function link(int $file,string $action): string {
        $expires=time()+1800;
        return '&amp;key='.$expires.'.'.self::signature($file,$action,$expires);
    }

    public static function keyed(mixed $store): bool {
        return $store===self::ALIAS || $store===NATIVE_PRIVATE;
    }

    public static function check(int $file,string $action): void {
        if (!self::keyed(value('SELECT store FROM native_files WHERE file=?',[$file]))) return;
        $key=$_GET['key']??null;
        ensure(is_string($key) && preg_match('/^([0-9]{10})\.([a-f0-9]{64})$/D',$key,$match)
            && (int)$match[1]>time() && (int)$match[1]<=time()+1800
            && hash_equals(self::signature($file,$action,(int)$match[1]),$match[2]),'File unavailable.',404);
        header('Cache-Control: private, no-store');
        header('Referrer-Policy: no-referrer');
    }
}
