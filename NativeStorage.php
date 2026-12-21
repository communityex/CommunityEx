<?php
declare(strict_types=1);
require_once __DIR__.'/ProtectedStorage.php';
require_once __DIR__.'/StorageBudgets.php';
require_once __DIR__.'/Storage.php';
require_once __DIR__.'/UploadTypes.php';

const NATIVE_LIMIT=5*1024*1024;
// The prefix is outside the operator alias alphabet. Existing alias mappings
// (including one named "private") therefore keep their original meaning.
const NATIVE_PRIVATE='@private';

function nativeAlias(string $alias): bool {
    return (bool)preg_match('/^[a-z][a-z0-9_-]{0,31}$/D',$alias) && $alias!=='database';
}
function nativeStores(): array {
    $file=dataDir().'/native-storage.json';
    $stores=[];
    if (is_file($file)) {
        $raw=@file_get_contents($file);
        $stores=is_string($raw)?json_decode($raw,true,8):null;
        ensure(is_array($stores),'Cannot read the approved attachment folders.',503);
        foreach ($stores as $key=>$path) {
            ensure(is_string($key) && nativeAlias($key) && !in_array($key,['local','protected-web'],true) && is_string($path) && $path!=='',
                'Invalid attachment folder configuration.',503);
        }
    }
    $env=getenv('CX_ATTACHMENT_DIR');
    if (is_string($env) && $env!=='') $stores['local']=$env;
    return $stores;
}
function nativePathKey(string $path): string {
    if (PHP_OS_FAMILY==='Windows') $path=mb_strtolower(str_replace(chr(92),'/',$path));
    return rtrim($path,'/').'/';
}
function nativeDisjoint(string $a,string $b): void {
    $left=nativePathKey($a);
    $right=nativePathKey($b);
    ensure(!str_starts_with($left,$right) && !str_starts_with($right,$left),
        'New attachments need a separate private folder outside application, data and imported media directories.');
}
function ensureNativeSeparation(string $path): void {
    foreach (nativeStores() as $dir) nativeDisjoint($path,@realpath($dir)?:$dir);
}
function nativeMediaSeparation(string $path): void {
    foreach (array_keys(STORAGE) as $kind) {
        foreach (storageChoices($kind) as $folder) {
            nativeDisjoint($path,$folder);
            if ($resolved=@realpath($folder)) nativeDisjoint($path,$resolved);
        }
    }
}
function nativePrivateRoot(bool $provision=false): string {
    // Re-resolve the fixed directory on every operation. Never recreate a
    // missing volume on upload or accept a path from a settings row.
    $error='Check the attachments folder in the private data directory.';
    clearstatcache(true);
    $data=realpath(dataDir());
    ensure($data && is_dir($data) && $data!==dirname($data) && !is_link(rtrim(dataDir(),'/\\')),$error,503);
    nativeDisjoint($data,realpath(__DIR__.'/public')?:__DIR__.'/public');
    $root=$data.DIRECTORY_SEPARATOR.'attachments';
    nativeMediaSeparation($root);
    ensureNativeSeparation($root);
    ensure(!is_link($root),$error,503);
    if ($provision && !is_dir($root)) ensure(@mkdir($root,0700) || is_dir($root),$error,503);
    clearstatcache(true);
    ensure(is_dir($root) && !is_link($root) && realpath($root)===$root,$error,503);
    return $root;
}
function nativeRoot(string $path,bool $writing=false): string {
    // A root is selected by the operator. No HTTP value or backup row can provide a path.
    ensure($path!=='' && !str_contains($path,"\0") && !str_contains($path,'://'),'Invalid attachment folder.');
    clearstatcache(true);
    $real=@realpath($path);
    ensure($real && is_dir($real) && $real!==dirname($real) && !is_link($path) && nativePathKey($path)===nativePathKey($real),
        'Use an existing absolute private folder without links or traversal.');
    foreach ([__DIR__,dataDir()] as $folder) nativeDisjoint($real,realpath($folder)?:$folder);
    nativeMediaSeparation($real);
    // Windows can permit creating a file even when its directory fails is_writable().
    // Exclusive creation at upload time is the final access check on all platforms.
    if ($writing && PHP_OS_FAMILY!=='Windows') ensure(is_writable($real),'The approved attachment folder is unavailable for writes.',503);
    return $real;
}
function approveNativeStorage(string $alias,string $path): void {
    ensure(PHP_SAPI==='cli','Only the server operator can approve attachment folders.',403);
    ensure(nativeAlias($alias) && !in_array($alias,['local','protected-web'],true),'Use a new short lowercase alias other than database or local.');
    $root=nativeRoot($path,true);
    $file=dataDir().'/native-storage.json';
    $lock=@fopen($file.'.lock','cb');
    ensure($lock,'Cannot open attachment configuration.',503);
    try {
        ensure(flock($lock,LOCK_EX),'Cannot lock attachment configuration.',503);
        $stores=nativeStores();
        if (isset($stores[$alias])) {
            ensure(nativePathKey($stores[$alias])===nativePathKey($root),'That alias already points to another folder.');
            return;
        }
        ensureNativeSeparation($root);
        unset($stores['local']);
        $stores[$alias]=$root;
        $json=json_encode($stores,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT);
        $temp=$file.'.'.bin2hex(random_bytes(16));
        $fp=@fopen($temp,'xb');
        ensure($fp,'Cannot create attachment configuration.',503);
        try {
            ensure(fwrite($fp,$json)===strlen($json) && fsync($fp),'Cannot write attachment configuration.',503);
            fclose($fp);
            ensure(@rename($temp,$file),'Cannot save attachment configuration.',503);
        } finally {
            if (is_resource($fp)) fclose($fp);
            if (is_file($temp)) @unlink($temp);
        }
    } finally {fclose($lock);}
}
function nativeStorageControls(): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $current=setting('attachment_store','database');
    $choices=[NATIVE_PRIVATE=>'Private files (default)','database'=>'Database'];
    foreach (nativeStores() as $alias=>$path) $choices[$alias]=$alias.' · '.$path;
    if (ProtectedStorage::ready()) $choices['protected-web']='Protected web folder · public/attachments';
    if (!isset($choices[$current])) $choices[$current]=$current.' · unavailable';
    return '<label>New post attachments<select name="attachment_store">'.options($choices,$current).'</select></label>'
        .'<small>Private files are stored in <code>CX_DATA/attachments</code>. Only new uploads use this location. Keep previous folders available and back them up separately. '
        .'Approve a private folder on the server with <code>php console.php native-storage ALIAS "PATH"</code>.</small>';
}
function selectNativeStorage(string $alias): void {
    if ($alias===NATIVE_PRIVATE) nativePrivateRoot(true);
    elseif ($alias===ProtectedStorage::ALIAS) ProtectedStorage::root(true);
    elseif ($alias!=='database') {
        $stores=nativeStores();
        ensure(nativeAlias($alias) && isset($stores[$alias]),'Choose a folder approved on this server.');
        nativeRoot($stores[$alias],true);
    }
    configure('attachment_store',$alias);
}

// Only files created by the current transaction are eligible for cleanup.
// A crashed worker can leave an orphan, but no deletion is based on directory scans.
final class NativeUploadBatch {
    private static array $pending=[];
    private static bool $registered=false;

    public static function remember(string $path,$fp,PDO $db): void {
        $st=fstat($fp);
        ensure($st && $st['nlink']===1,'Cannot check new attachment.',503);
        self::$pending[$path]=[$db,$st['dev'],$st['ino']];
        if (!self::$registered) {
            register_shutdown_function(self::shutdown(...));
            self::$registered=true;
        }
    }
    public static function discard(string $path): void {
        if (!isset(self::$pending[$path])) return;
        [, $device,$inode]=self::$pending[$path];
        unset(self::$pending[$path]);
        clearstatcache(true,$path);
        $st=@lstat($path);
        if ($st && $st['dev']===$device && $st['ino']===$inode && $st['nlink']===1 && !is_link($path)
            && nativePathKey((string)@realpath($path))===nativePathKey($path)) {
            if (!@unlink($path)) error_log('CommunityEx attachment rollback left an unreferenced file.');
        }
    }
    public static function finish(bool $committed): void {
        if (!$committed) foreach (array_keys(self::$pending) as $path) self::discard($path);
        self::$pending=[];
    }
    public static function shutdown(): void {
        if (!self::$pending) return;
        [$db]=reset(self::$pending);
        if ($db->inTransaction()) {
            $db->exec('ROLLBACK');
            self::finish(false);
        }
    }
}
function nativeStorageFinish(bool $committed): void {
    NativeUploadBatch::finish($committed);
}
function nativeDisplayName(string $name): string {
    ensure(mb_check_encoding($name,'UTF-8'),'Invalid attachment name.');
    $leaf=basename(str_replace(chr(92),'/',$name));
    $leaf=trim(preg_replace('/[\p{C}<>:"|?*]/u','',$leaf),' .');
    $ext=strtolower(pathinfo($leaf,PATHINFO_EXTENSION));
    ensure(isset(postFileTypes(POST_FORMATS)[$ext]),'Unsupported attachment name.');
    $stem=trim(mb_strcut(pathinfo($leaf,PATHINFO_FILENAME),0,235,'UTF-8'),' .');
    if ($stem==='' || preg_match('/^(con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|$)/iD',$stem)) $stem='attachment';
    return $stem.'.'.$ext;
}
// Dates come from the upload token, never from a URL or the post's edit date.
// Old flat stores stay readable and never need to be moved during an upgrade.
function nativeMonth(string $root,string $token,bool $write=false): string {
    $stamp=substr($token,0,6);
    if (!preg_match('/^[0-9]{4}(?:0[1-9]|1[0-2])$/D',$stamp)) {
        ensure(!$write,'Invalid attachment date.',503);
        return $root;
    }
    $dir=$root.DIRECTORY_SEPARATOR.'monthly_'.substr($stamp,0,4).'_'.substr($stamp,4,2);
    clearstatcache(true,$dir);
    if (!$write && !file_exists($dir) && !is_link($dir)) return $root;
    if ($write && !is_dir($dir)) ensure(@mkdir($dir,0700) || is_dir($dir),'Cannot create the attachment month.',503);
    ensure(!is_link($dir) && is_dir($dir) && realpath($dir)===$dir,'Invalid attachment month.',503);
    return $dir;
}
function saveAttachment(int $post,string $name,string $bytes,?string $uploadPath=null): int {
    global $db;
    ensure($db->inTransaction(),'Save attachments within the post transaction.',500);
    $length=strlen($bytes);
    ensure($length>0 && $length<=NATIVE_LIMIT,'Attachment must contain data and be at most 5 MiB.');
    $name=nativeDisplayName($name);
    $types=postFileTypes(postFormats());
    ensure($types,'New post attachments are disabled.');
    checkPostFile($name,$bytes,$types,$uploadPath);
    chargePostUpload($post,$length,$bytes);
    $alias=setting('attachment_store','database');
    if ($alias==='database') return putFile($post,$name,$bytes);
    if ($alias===NATIVE_PRIVATE) $root=nativePrivateRoot();
    elseif ($alias===ProtectedStorage::ALIAS) $root=ProtectedStorage::root(true);
    else {
        $stores=nativeStores();
        ensure(isset($stores[$alias]),'The selected attachment folder is unavailable.',503);
        $root=nativeRoot($stores[$alias],true);
    }
    $token=gmdate('Ym').bin2hex(random_bytes(29));
    $root=nativeMonth($root,$token,true);
    $path=$root.DIRECTORY_SEPARATOR.'cx-'.$token.'.blob';
    $hash=hash('sha256',$bytes);
    // The browser filename is display metadata only. Exclusive creation protects existing files.
    $mask=umask(0077);
    try {$fp=@fopen($path,'x+b');}
    finally {umask($mask);}
    ensure($fp,'Cannot create attachment in the selected folder.',503);
    try {
        NativeUploadBatch::remember($path,$fp,$db);
        ensure(fwrite($fp,$bytes)===$length && fsync($fp) && rewind($fp),'Cannot write attachment.',503);
        $sum=hash_init('sha256');
        ensure(hash_update_stream($sum,$fp)===$length && hash_equals($hash,hash_final($sum)),'Cannot verify attachment.',503);
        fclose($fp);
        $id=add('files',['post'=>$post,'name'=>$name,'bytes'=>$length]);
        add('native_files',['file'=>$id,'store'=>$alias,'token'=>$token,'sha256'=>$hash]);
        return $id;
    } catch (Throwable $e) {
        if (is_resource($fp)) fclose($fp);
        NativeUploadBatch::discard($path);
        throw $e;
    }
}

function nativeFileRecord(int $file): ?array {
    return one('SELECT n.*,f.bytes FROM native_files n JOIN files f ON f.id=n.file
        WHERE n.file=? AND f.post IS NOT NULL AND f.digest IS NULL',[$file]);
}
function nativeInspect(array $record,bool $verify=true): array {
    $private=$record['store']===NATIVE_PRIVATE;
    if (!preg_match('/^[0-9a-f]{64}$/D',$record['token']) || (!$private && !nativeAlias($record['store']))
        || $record['bytes']<=0 || $record['bytes']>NATIVE_LIMIT) return ['invalid metadata',null];
    try {
        $web=$record['store']===ProtectedStorage::ALIAS;
        if ($private) $base=nativePrivateRoot();
        elseif ($web) $base=ProtectedStorage::root();
        else {
            $paths=nativeStores();
            if (!isset($paths[$record['store']])) return ['unapproved',null];
            $base=nativeRoot($paths[$record['store']]);
        }
        $root=nativeMonth($base,$record['token']);
        if ($web || $private) {
            if ($root===$base) return ['missing',null];
        } elseif ($root!==$base && !file_exists($root.DIRECTORY_SEPARATOR.'cx-'.$record['token'].'.blob')) $root=$base;
    } catch (Problem|JsonException) {return ['unavailable',null];}
    $path=$root.DIRECTORY_SEPARATOR.'cx-'.$record['token'].'.blob';
    $st=@lstat($path);
    if (!$st || ($st['mode']&0170000)!==0100000 || $st['nlink']!==1 || is_link($path)
        || nativePathKey((string)@realpath($path))!==nativePathKey($path)) return ['missing',null];
    if ($st['size']!==$record['bytes']) return ['size mismatch',null];
    if (!$verify) return ['present',null];
    $fp=@fopen($path,'rb');
    if (!$fp) return ['unavailable',null];
    try {
        $opened=fstat($fp);
        if (!$opened || $opened['dev']!==$st['dev'] || $opened['ino']!==$st['ino'] || $opened['nlink']!==1) return ['unavailable',null];
        $bytes=stream_get_contents($fp,$record['bytes']+1);
    } finally {fclose($fp);}
    if (!is_string($bytes) || strlen($bytes)!==$record['bytes']) return ['size mismatch',null];
    if (!hash_equals($record['sha256'],hash('sha256',$bytes))) return ['hash mismatch',null];
    return ['verified',$bytes];
}
function nativeFileSize(array $file): ?int {
    $row=nativeFileRecord($file['id']);
    return $row && nativeInspect($row,false)[0]==='present'?$row['bytes']:null;
}
function openNativeFile(array $file): ?array {
    $row=nativeFileRecord($file['id']);
    if (!$row) return null;
    [, $bytes]=nativeInspect($row);
    if ($bytes===null) return null;
    // Bound to 5 MiB, so range requests and previews can serve exactly the bytes checked.
    $fp=fopen('php://memory','w+b');
    if (fwrite($fp,$bytes)!==$row['bytes'] || !rewind($fp)) {fclose($fp);return null;}
    return [$fp,$row['bytes']];
}
function checkNativeFiles(): array {
    $states=[];
    foreach (query('SELECT n.*,f.bytes FROM native_files n JOIN files f ON f.id=n.file') as $row) {
        [$state]=nativeInspect($row);
        $states[$state]=1+($states[$state]??0);
    }
    return $states?['attachments'=>$states]:[];
}
