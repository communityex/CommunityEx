<?php
declare(strict_types=1);

/** Transport only. The worker still validates gzip, parses SQL as data and
 * checks the complete source digest again before applying a reviewed import. */
final class ImportUpload {
    private const TTL=86400;
    private const GENERATED='/^uploaded-[a-f0-9]{32}\.(?:sql(?:\.gz)?|tar\.gz)$/D';
    private const STORAGE='Check free space and permissions in the private import inbox.';
    private const STALE='This upload expired or changed. Select the same backup or start a new upload.';
    private const QUOTA='The private browser upload budget is full. Cancel unfinished uploads or move old uploaded backups out of the inbox.';

    public static function maxSize(): int {
        $raw=getenv('CX_IMPORT_UPLOAD_BYTES');
        if ($raw===false || $raw==='') return PHP_INT_SIZE>=8 ? 8589934592 : PHP_INT_MAX;
        return preg_match('/^(?:0|[1-9][0-9]{0,15})$/D',$raw)?min((int)$raw,9007199254740991):0;
    }

    public static function chunkSize(): int {
        if (!self::maxSize() || !ini_get('file_uploads') || (int)ini_get('max_file_uploads')<1) return 0;
        $post=ini_parse_quantity((string)ini_get('post_max_size'));
        $file=ini_parse_quantity((string)ini_get('upload_max_filesize'));
        $bytes=min(4194304,$file>0?$file:PHP_INT_MAX,$post>0?$post-8192:PHP_INT_MAX);
        return $bytes<4096?0:$bytes;
    }

    private static function number(string $field): int {
        $raw=field($field,16);
        ensure(preg_match('/^(0|[1-9][0-9]*)$/D',$raw) && (string)(int)$raw===$raw,'Invalid byte count.');
        return (int)$raw;
    }

    private static function regular(string $path): bool {
        clearstatcache(true,$path);
        $st=@lstat($path);
        return $st && ($st['mode']&0170000)===0100000 && $st['nlink']===1 && !is_link($path) && realpath($path)===$path;
    }

    private static function locked(callable $work): array {
        clearstatcache(true);
        $data=realpath(dataDir());
        $web=realpath(__DIR__.'/public');
        ensure($data && $data!==dirname($data) && !is_link(rtrim(dataDir(),'/\\')) && $web
            && !str_starts_with(nativePathKey($data),nativePathKey($web)),self::STORAGE,503);
        $dir=$data.DIRECTORY_SEPARATOR.'import-inbox';
        ensure((is_dir($dir) || @mkdir($dir,0700) || is_dir($dir)) &&
            !is_link($dir) && realpath($dir)===$dir,self::STORAGE,503);
        $base=$dir.DIRECTORY_SEPARATOR;
        $path=$base.'.upload-lock';
        ensure(!is_link($path) && (!file_exists($path) || self::regular($path)) &&
            ($lock=@fopen($path,'c+b')),self::STORAGE,503);
        try {
            ensure(self::regular($path) && flock($lock,LOCK_EX|LOCK_NB),'Import inbox busy. Retry this transfer.',503);
            return $work($base);
        } finally {fclose($lock);}
    }

    private static function read(string $stem): array {
        $path=$stem.'.json';
        ensure(self::regular($path) && filesize($path)<=1024,self::STALE,409);
        $info=json_decode((string)@file_get_contents($path),true,4);
        ensure(is_array($info) && is_string($info['backup']??null)
            && preg_match(self::GENERATED,$info['backup'])
            && is_int($info['size']??null) && $info['size']>0 && is_int($info['offset']??null)
            && $info['offset']>=0 && $info['offset']<=$info['size'],self::STALE,409);
        return $info;
    }

    private static function create(string $path) {
        ensure(!is_link($path) && ($file=@fopen($path,'xb')),self::STORAGE,503);
        // An existing operator-managed inbox may have group access. Keep the
        // browser's backup and its transfer metadata private to the service.
        if (PHP_OS_FAMILY!=='Windows' && !@chmod($path,0600)) {
            fclose($file);
            @unlink($path);
            throw new Problem(self::STORAGE,503);
        }
        return $file;
    }

    // Commit a new offset only after the entire chunk has been written. A
    // crash between these two steps leaves a tail that the next request trims.
    private static function save(string $stem,array $info): void {
        $next=$stem.'.next';
        $bytes=json_encode($info,JSON_THROW_ON_ERROR);
        if (self::regular($next)) ensure(@unlink($next),self::STORAGE,503);
        $file=self::create($next);
        try {
            $ok=@fwrite($file,$bytes)===strlen($bytes) && @fflush($file);
        } finally {fclose($file);}
        ensure($ok && @rename($next,$stem.'.json'),self::STORAGE,503);
    }

    private static function discard(string $stem): void {
        foreach (['.part','.next','.json'] as $ext) {
            $path=$stem.$ext;
            if (self::regular($path)) ensure(@unlink($path),self::STORAGE,503);
        }
    }

    // Reserve full sizes, not just bytes received so far. Operator-staged
    // backups and completed uploads are never removed by draft cleanup.
    private static function reserve(string $dir,int $size): void {
        $budget=self::maxSize();
        $pending=0;
        $active=0;
        foreach (new DirectoryIterator($dir) as $file) {
            $name=$file->getFilename();
            if ($file->isLink() || !$file->isFile()) continue;
            if (preg_match(self::GENERATED,$name)) {
                $budget-=$file->getSize();
            } elseif (preg_match('/^(\.upload-[a-f0-9]{48})\.json$/D',$name,$match)) {
                $stem=$dir.$match[1];
                if ($file->getMTime()<=time()-self::TTL) {self::discard($stem);continue;}
                // Renaming the draft releases its reservation immediately.
                // The completed file counts only while still in this inbox.
                if (!self::regular($stem.'.part')) continue;
                $info=self::read($stem);
                ++$active;
                $budget-=$info['size'];
                $pending+=$info['size']-$info['offset'];
            }
        }
        ensure($active<16 && $budget>=$size,self::QUOTA,409);
        self::space($dir,$pending+$size);
    }

    private static function space(string $dir,int $bytes): void {
        $free=@disk_free_space($dir);
        ensure($free===false || $free-$bytes>=67108864,self::STORAGE,507);
    }

    private static function piece(): string {
        $file=$_FILES['chunk']??null;
        $limit=self::chunkSize();
        ensure(!in_array($file['error']??null,[UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE],true)
            && (!is_int($file['size']??null) || $file['size']<=$limit),'Send a smaller chunk.',413);
        ensure(count($_FILES)===1 && ($file['error']??null)===UPLOAD_ERR_OK && is_string($file['tmp_name']??null)
            && is_uploaded_file($file['tmp_name']) && is_int($file['size']??null) && $file['size']>0,
            'Missing or incomplete backup chunk.');
        $data=@file_get_contents($file['tmp_name'],false,null,0,$limit+1);
        ensure(is_string($data) && strlen($data)===$file['size']
            && hash_equals(hash('sha256',$data),field('sha256',64)),'Chunk checksum failed. Retry this transfer.');
        return $data;
    }

    private static function append(string $dir,string $stem,array $info,string $bytes): array {
        $offset=self::number('offset');
        $end=$offset+strlen($bytes);
        $current=$info['offset'];
        ensure($offset<=$current && $end<=$info['size'],self::STALE,409);
        $gzip=str_ends_with($info['backup'],'.gz');
        ensure(($gzip || !str_contains($bytes,"\0")) &&
            ($offset || (strlen($bytes)>=2 && $gzip===str_starts_with($bytes,"\x1f\x8b"))),
            'Backup content does not match the file extension.');
        $path=$stem.'.part';
        ensure(self::regular($path) && ($file=@fopen($path,'r+b')),self::STALE,409);
        try {
            $st=fstat($file);
            ensure($st && $st['nlink']===1 && $st['size']>=$current && fseek($file,$offset)===0,self::STALE,409);
            if ($st['size']>$current) ensure(@ftruncate($file,$current),self::STORAGE,503);
            if ($offset<$current) {
                // A lost HTTP response can cause an exact retry after commit.
                ensure($end<=$current && fread($file,strlen($bytes))===$bytes,self::STALE,409);
                return $info;
            }
            self::space($dir,strlen($bytes));
            ensure(@fwrite($file,$bytes)===strlen($bytes) && @fflush($file),self::STORAGE,503);
            $info['offset']=$end;
            self::save($stem,$info);
            return $info;
        } finally {fclose($file);}
    }

    public static function handle(string $action): array {
        $uid=AdminImport::administrator();
        ensure(($_SERVER['REQUEST_METHOD']??'')==='POST' && isset($_SESSION['csrf']) && is_string($_POST['csrf']??null)
            && hash_equals($_SESSION['csrf'],$_POST['csrf']),'Form expired. Reload and try again.',403);
        ensure(in_array($action,['import-upload-start','import-upload-part','import-upload-finish','import-upload-cancel'],true),
            'Unknown backup upload operation.');
        ensure(AdminImport::ready(),'Use an empty installation with registration closed.',409);
        $start=$action==='import-upload-start';
        $id=field('id',48,false);
        $new=$start && $id==='';
        ensure($new || preg_match('/^[0-9a-f]{48}$/D',$id),self::STALE,409);
        $chunkSize=self::chunkSize();
        ensure($chunkSize>0 || $action==='import-upload-cancel','Browser backup uploads are disabled.',403);
        if ($new) {
            throttle('import-upload:'.$uid,24,600);
            $id=bin2hex(random_bytes(24));
        }
        $identity=['uid'=>$uid,'version'=>$_SESSION['version']];
        if ($start) {
            $name=field('name',255);
            $size=self::number('size');
            $fingerprint=field('fingerprint',64);
            ensure(!preg_match('~[\p{C}/\\\\:]~u',$name) && preg_match('/^.+\.(?:sql(?:\.gz)?|tar\.gz|tgz)$/iD',$name),
                'Choose a .sql, .sql.gz, .tar.gz or .tgz backup.');
            ensure($size>=2 && $size<=self::maxSize(),'Backup size exceeds the browser upload budget.');
            ensure(preg_match('/^[0-9a-f]{64}$/D',$fingerprint),'Invalid backup fingerprint.');
            $identity+=['name'=>hash('sha256',$name),'size'=>$size,'fingerprint'=>$fingerprint];
        }
        $part=$action==='import-upload-part'?self::piece():null;
        return self::locked(static function(string $dir) use($action,$id,$identity,$new,$part,$chunkSize): array {
            $stem=$dir.'.upload-'.$id;
            if ($new) {
                self::reserve($dir,$identity['size']);
                $name=strtolower(field('name',255));
                $suffix=match(true) {
                    str_ends_with($name,'.tar.gz'),str_ends_with($name,'.tgz')=>'.tar.gz',
                    str_ends_with($name,'.sql.gz')=>'.sql.gz',
                    default=>'.sql'
                };
                $info=$identity+['offset'=>0,'backup'=>'uploaded-'.bin2hex(random_bytes(16)).$suffix];
                self::save($stem,$info);
                fclose(self::create($stem.'.part'));
            } else {
                $info=self::read($stem);
                ensure(filemtime($stem.'.json')>time()-self::TTL,self::STALE,409);
                foreach ($identity as $key=>$expected) ensure(($info[$key]??null)===$expected,self::STALE,409);
            }
            $dest=$dir.$info['backup'];
            $size=$info['size'];
            $complete=self::regular($dest);
            if ($complete) {
                ensure($info['offset']===$size && filesize($dest)===$size && !file_exists($stem.'.part'),self::STALE,409);
            } elseif ($action==='import-upload-cancel') {
                self::discard($stem);
                return ['cancelled'=>true];
            } elseif ($part!==null) {
                $info=self::append($dir,$stem,$info,$part);
            } elseif ($action==='import-upload-finish') {
                $path=$stem.'.part';
                ensure($info['offset']===$size && self::regular($path) && filesize($path)===$size,self::STALE,409);
                ensure(!file_exists($dest) && !is_link($dest) && @rename($path,$dest),self::STORAGE,503);
                $complete=true;
            } else {
                ensure(self::regular($stem.'.part') && filesize($stem.'.part')>=$info['offset'],self::STALE,409);
            }
            return compact('id','size','chunkSize','complete')+['offset'=>$info['offset']]+($complete?['backup'=>$info['backup']]:[]);
        });
    }
}
