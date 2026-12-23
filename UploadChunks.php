<?php
declare(strict_types=1);

// Split transport only. The completed attachment still passes the same type,
// size, group, moderation and storage checks as a conventional form upload.
function postChunkSize(): int {
    if (!ini_get('file_uploads') || (int)ini_get('max_file_uploads')<1 || getenv('CX_UPLOAD_CHUNKS')==='0') return 0;
    $file=ini_parse_quantity((string)ini_get('upload_max_filesize'));
    $post=ini_parse_quantity((string)ini_get('post_max_size'));
    $size=min(524288,$file>0?$file:PHP_INT_MAX,$post>0?$post-16384:PHP_INT_MAX);
    return $size<65536?0:$size;
}

final class UploadChunks {
    private const TTL=1800;
    private const CAP=536870912;
    private const MAX_PARTS=512;
    private static ?string $checking=null;

    private static function locked(callable $fn): mixed {
        $dir=dataDir().'/upload-parts';
        ensure(!is_link($dir) && (is_dir($dir) || @mkdir($dir,0700) || is_dir($dir)),
            'Temporary upload space is unavailable.',503);
        $lock=$dir.'/.lock';
        ensure(!is_link($lock) && ($fp=@fopen($lock,'c+b')),'Upload lock unavailable.',503);
        try {
            ensure(flock($fp,LOCK_EX),'Temporary upload space busy.',503);
            return $fn($dir);
        } finally {fclose($fp);}
    }

    // Only names created here qualify for cleanup. A member can have just one
    // pending batch across devices. Other sessions cannot finish or read it.
    private static function sweep(string $dir,int $replace=0): array {
        $bytes=$count=$removed=0;
        foreach (new DirectoryIterator($dir) as $file) {
            if ($file->isDot() || $file->isLink() || !$file->isFile() ||
                !preg_match('/^u([1-9][0-9]*)-[0-9a-f]{48}-[0-9]{1,2}\.part$/D',$file->getFilename(),$m)) continue;
            if (((int)$m[1]===$replace || $file->getMTime()<time()-self::TTL) && @unlink($file->getPathname())) {
                ++$removed;
                continue;
            }
            ++$count;
            $bytes+=$file->getSize();
        }
        return [$bytes,$count,$removed];
    }

    public static function purge(): int {
        ensure(PHP_SAPI==='cli' || (class_exists(ScheduledTasks::class,false) && ScheduledTasks::executing('uploads')),'Operator access required.',403);
        return self::locked(static fn($dir)=>self::sweep($dir)[2]);
    }

    private static function active(string $id,int $uid): array {
        $batch=$_SESSION['post_upload']??null;
        ensure($batch && $uid===$batch['uid'] && $_SESSION['version']===$batch['version']
            && $batch['expires']>time() && hash_equals($batch['id'],$id),
            'This upload expired or was replaced. Attach the files again.',409);
        return $batch;
    }

    private static function path(string $dir,array $batch,int $slot): string {
        return $dir.'/u'.$batch['uid'].'-'.$batch['id'].'-'.$slot.'.part';
    }

    private static function discard(string $dir,array $batch): void {
        foreach (array_keys($batch['files']) as $slot) {
            $path=self::path($dir,$batch,$slot);
            if (is_file($path) && !is_link($path)) @unlink($path);
        }
        unset($_SESSION['post_upload']);
    }

    private static function number(string $key): int {
        $s=field($key,10);
        ensure(preg_match('/^(0|[1-9][0-9]*)$/D',$s),'Invalid upload position.');
        return (int)$s;
    }

    private static function canStage(): bool {
        global $boards,$staff;
        $target=isset($_POST['board'])?self::number('board'):null;
        $writable=false;
        foreach ($boards as $id=>$board) {
            if ($target!==null && (int)$id!==$target) continue;
            if (in_array($board['kind'],['category','redirect'],true) || ($board['readonly'] && !$staff)
                || (!($board['can_start']??true) && !($board['can_reply']??true))) continue;
            // An older editor omits the board. Allow that only where every
            // writable destination permits this member to attach files.
            if (!forumAttachmentAllowed((int)$id,true)) return false;
            $writable=true;
        }
        return $writable;
    }

    public static function handle(string $action): never {
        $uid=member();
        $token=field('batch',48,false);
        $max=postChunkSize();
        ensure($max,'Split transfers are disabled.',403);
        throttle('attachment-chunks:'.$uid,240,60);
        if ($action==='attachment-cancel') {
            self::locked(static fn($dir)=>self::discard($dir,self::active($token,$uid)));
            $result=['cancelled'=>true];
        } else {
            ensure(self::canStage(),'Attachments are unavailable in this forum.',403);
            $slot=self::number('slot');
            $offset=self::number('offset');
            $size=self::number('size');
            $name=field('name',255);
            ensure(!preg_match('/[\p{C}\/\\\\]/u',$name),'Choose a simple filename.');
            $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
            ensure(isset(postFileTypes(postFormats())[$ext]),'Choose a permitted file.');
            $limits=postUploadLimits($uid,true);
            ensure($limits['count']>0,'Uploads are unavailable for your group.',403);
            ensure($slot<$limits['count'] && $size>0 && $size<=$limits['bytes'] && $offset<$size,
                'Check attachment size and count.');
            $file=$_FILES['piece']??null;
            ensure(count($_FILES)===1 && ($file['error']??null)===UPLOAD_ERR_OK && is_string($file['tmp_name']??null)
                && is_uploaded_file($file['tmp_name']) && $file['size']===min($max,$size-$offset),'Incomplete upload. Please retry.');
            $data=file_get_contents($file['tmp_name'],false,null,0,$max+1);
            ensure(is_string($data) && strlen($data)===$file['size'],'Incomplete upload. Please retry.');
            $result=self::locked(static function($dir) use($uid,$token,$slot,$size,$offset,$name,$limits,$data) {
                if ($token==='') {
                    ensure(!$slot && !$offset,'Start a new upload.',409);
                    $batch=['id'=>bin2hex(random_bytes(24)),'uid'=>$uid,'version'=>$_SESSION['version'],
                        'expires'=>time()+self::TTL,'files'=>[]];
                } else $batch=self::active($token,$uid);
                $files=$batch['files'];
                if (!$offset) {
                    ensure(count($files)===$slot && (!$slot || $files[$slot-1]['offset']===$files[$slot-1]['size']),
                        'Finish each attachment in order.',409);
                    $files[]=compact('name','size','offset');
                }
                ensure(count($files)===$slot+1 && $files[$slot]===compact('name','size','offset'),
                    'Upload order changed. Please retry.',409);
                $total=array_sum(array_column($files,'size'));
                ensure($total<=min($limits['total'],$limits['retained']??PHP_INT_MAX,$limits['daily']??PHP_INT_MAX),
                    'These files exceed your attachment allowance.');
                [$used,$count]=self::sweep($dir,$token===''?$uid:0);
                ensure($used+strlen($data)<=self::CAP && ($offset || $count<self::MAX_PARTS),
                    'Temporary upload storage is full. Try again later.',503);
                $path=self::path($dir,$batch,$slot);
                ensure(!is_link($path) && ($fp=@fopen($path,$offset?'r+b':'x+b')),
                    'This upload was replaced. Please retry.',409);
                try {
                    $st=fstat($fp);
                    ensure($st && $st['nlink']===1 && $st['size']===$offset && fseek($fp,$offset)===0,
                        'Upload position changed. Please retry.',409);
                    ensure(fwrite($fp,$data)===strlen($data) && fflush($fp),'Cannot store this upload.',503);
                } finally {fclose($fp);}
                $files[$slot]['offset']+=strlen($data);
                $batch['files']=$files;
                $_SESSION['post_upload']=$batch;
                return ['batch'=>$batch['id'],'offset'=>$files[$slot]['offset']];
            });
        }
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($result,JSON_THROW_ON_ERROR);
        exit;
    }

    public static function stagedArchive(string $path): bool {
        return self::$checking!==null && $path===self::$checking;
    }

    // Consume once, under the post transaction. Failed validation rolls the
    // entire post back and requires a fresh upload. Never accept client paths.
    public static function consume(string $id,int $uid,int $expected,callable $save): void {
        ensure(postChunkSize()>0,'Split transfers are disabled.',403);
        self::locked(static function($dir) use($id,$uid,$expected,$save) {
            $batch=self::active($id,$uid);
            $files=$batch['files'];
            ensure($expected && $expected===count($files),'Incomplete attachment batch.',409);
            foreach ($files as $slot=>&$file) {
                $path=self::path($dir,$batch,$slot);
                ensure($file['offset']===$file['size'] && is_file($path) && !is_link($path) &&
                    filesize($path)===$file['size'],'Finish uploading before posting.',409);
                $file['tmp_name']=$path;
            }
            unset($file);
            try {$save($files);}
            finally {self::discard($dir,$batch);}
        });
    }

    public static function save(int $post,array $file,string $data): void {
        // Only internal callers supply a path from the locked staging batch.
        self::$checking=$file['tmp_name'];
        try {saveAttachment($post,$file['name'],$data,self::$checking);}
        finally {self::$checking=null;}
    }
}
