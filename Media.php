<?php
declare(strict_types=1);

require_once __DIR__.'/Storage.php';

// Roots are operator configuration. The import can only name a relative file
// within one of these roots. Never follow a URL from an old post or database.
function mediaRoot(string $kind): ?string {
    static $roots=[];
    $path=chosenRoot($kind);
    if (!$path) return null;
    if (isset($roots[$path])) return $roots[$path];
    $root=realpath($path);
    // Windows can allow a named subfolder but deny enumeration of its share.
    // The target file still has to resolve canonically beneath the configured path.
    if (!$root && PHP_OS_FAMILY==='Windows' && str_starts_with($path,'\\\\') &&
        !preg_match('~(?:^|[\\\\/])\.{1,2}(?:[\\\\/]|$)~',$path) && is_dir($path)) {
        $root=rtrim(str_replace('/','\\',$path),'\\');
    }
    return $roots[$path]=$root?:null;
}
// Earlier SMF snapshots and backups without a version setting omit the
// 2.1 .dat suffix. Never infer a filename from a member's display name.
function smfStoredName(string $kind,string $path): ?string {
    return $kind==='uploads' && preg_match('~^(?:[0-9]{1,10}/)?[1-9][0-9]{0,9}_[0-9a-f]{40}$~iD',$path)?$path.'.dat':null;
}
function mediaPath(string $kind,string $path): ?string {
    $root=mediaRoot($kind);
    if (!$root || !$path || preg_match('~[\x00-\x1f:\\\\]|(^|/)\.{0,2}(/|$)~',$path)) return null;
    $candidate=$root.DIRECTORY_SEPARATOR.$path;
    $full=realpath($candidate);
    if (!$full && !is_link($candidate) && ($native=smfStoredName($kind,$path)))
        $full=realpath($root.DIRECTORY_SEPARATOR.$native);
    if (!$full || !is_file($full)) return null;
    $prefix=$root.DIRECTORY_SEPARATOR;
    if (PHP_OS_FAMILY==='Windows' ? strncasecmp($full,$prefix,strlen($prefix))!==0 : !str_starts_with($full,$prefix)) return null;
    return $full;
}
function checkMedia(bool $hash=false,bool $pendingAvatarsOnly=false): array {
    global $db;
    // Imported avatars often lack a size. Discover it without forcing an
    // automatic scan of every post, private message and downloadable file.
    $filter='';$selection=null;
    if ($pendingAvatarsOnly) {
        if (!chosenRoot('uploads')) return [];
        $selection=setting('path_uploads');
        $filter=" AND state='pending' AND root='uploads'
            AND EXISTS (SELECT 1 FROM files f WHERE f.id=media.file AND f.avatar IS NOT NULL)";
    }
    $q=$db->prepare('UPDATE media SET state=?,sha256=? WHERE file=?'.($pendingAvatarsOnly?" AND state='pending'":''));
    $bytes=$db->prepare('UPDATE files SET bytes=? WHERE id=?');
    $sizes=$db->prepare('INSERT OR REPLACE INTO media_sizes(file,actual) VALUES(?,?)');
    $allowDifferent=allowDifferentSizes();
    $last=0;$stats=[];
    while ($items=rows("SELECT file,root,relative_path,expected,sha256 FROM media WHERE file>?$filter ORDER BY file LIMIT 300",[$last])) {
        $changes=[];
        foreach ($items as $item) {
            $last=$item['file'];
            $root=$item['root'];
            $full=mediaPath($root,$item['relative_path']);
            $actual=$full?@filesize($full):false;
            $sum=$item['sha256'];
            if ($actual===false) $state='missing';
            elseif ($actual<=0) $state='empty';
            else {
                $different=$item['expected']>0 && $actual!==$item['expected'];
                $state=$different?'size mismatch':'present';
                // Preserve existing fingerprints, even when the length has changed.
                if ($sum!==null || ($hash && (!$different || $allowDifferent))) {
                    $computed=@hash_file('sha256',$full);
                    if (!$computed || ($sum!==null && !hash_equals($sum,$computed))) $state='hash mismatch';
                    else {
                        $sum=$computed;
                        if (!$different) $state='verified';
                    }
                }
            }
            $changes[]=[$state,$sum,$last,$actual];
            $stats[$root][$state]=1+($stats[$root][$state]??0);
        }
        // Do not hold the SQLite write lock while waiting on network storage.
        atomic(function() use($changes,$q,$bytes,$sizes,$pendingAvatarsOnly,$selection) {
            // A path change or concurrent manual scan wins over stale results.
            if ($pendingAvatarsOnly) ensure(setting('path_uploads')===$selection,'Upload folder changed during avatar checks.');
            foreach ($changes as [$state,$sum,$id,$size]) {
                $q->execute([$state,$sum,$id]);
                if ($pendingAvatarsOnly && !$q->rowCount()) continue;
                if ($state==='size mismatch') $sizes->execute([$id,$size]);
                if (in_array($state,['present','verified'],true)) $bytes->execute([$size,$id]);
            }
        });
    }
    return $stats;
}
function linkedPath(array $ref,bool $portrait=false): ?string {
    if (!in_array($ref['state'],['present','verified','pending','image variant','size mismatch'],true)) return null;
    if ($ref['state']==='verified' && !$ref['sha256']) return null;
    if ($ref['state']==='size mismatch' && !$portrait && !allowDifferentSizes()) return null;
    return mediaPath($ref['root'],$ref['relative_path']);
}
function usableLength(array $ref,int|false $size): bool {
    if ($size===false || $size<=0) return false;
    // Some source records (e.g. avatars) had no original size. Use the last scan.
    $expected=$ref['expected']?:$ref['bytes'];
    return $size===$expected || allowDifferentSizes();
}
// Render lists from the last scan, even if the network share is slow. Opening a
// download or preview always rechecks the real file and its permissions.
function linkedSize(array $ref): ?int {
    if (!chosenRoot($ref['root'])) return null;
    if ($ref['state']==='verified' && !$ref['sha256']) return null;
    if (in_array($ref['state'],['present','verified'],true) && ($ref['bytes']??0)>0) return $ref['bytes'];
    if ($ref['state']==='size mismatch' && !empty($ref['actual'])) return allowDifferentSizes()?$ref['actual']:null;
    $path=linkedPath($ref);
    $actual=$path?@filesize($path):false;
    return usableLength($ref,$actual)?$actual:null;
}
function openLinkedFile(array $f,bool $avatarPreview=false): ?array {
    $ref=one('SELECT * FROM media WHERE file=?',[$f['id']]);
    if (!$ref) return openNativeFile($f);
    $portrait=$avatarPreview && !empty($f['avatar']) && $ref['root']==='uploads';
    if (!($path=linkedPath($ref,$portrait)) || !($fp=@fopen($path,'rb'))) return null;
    // Verify and stream the very same handle. A path could change between opens.
    $size=fstat($fp)['size']??false;
    $ok=usableLength($ref+$f,$size);
    // An imported portrait may be resized or have no source byte count.
    // This exception is confined to raster previews and never skips a hash.
    if ($portrait) $ok=$size>0 && $size<=12*1024*1024;
    if ($ok && $ref['sha256']!==null) {
        $hash=hash_init('sha256');
        $ok=hash_update_stream($hash,$fp)===$size && hash_equals($ref['sha256'],hash_final($hash));
    }
    if (!$ok || !rewind($fp)) {
        fclose($fp);
        return null;
    }
    return [$fp,$size];
}
// Use a single range for both linked files and native chunked attachments.
function downloadRange(int $size,?string $range): ?array {
    $from=0;$to=$size-1;
    header('Accept-Ranges: bytes');
    if ($range!==null) {
        if (preg_match('/^bytes=(\d*)-(\d*)$/iD',trim($range),$m) && ($m[1]!=='' || $m[2]!=='')) {
            if ($m[1]==='') $from=max(0,$size-(int)$m[2]);
            else {
                $from=(int)$m[1];
                if ($m[2]!=='') $to=min((int)$m[2],$to);
            }
        } else $from=$size;
        if ($from>$to || $from>=$size) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            header('Content-Length: 0');
            return null;
        }
        http_response_code(206);
        header("Content-Range: bytes $from-$to/$size");
    }
    $remaining=$to-$from+1;
    header('Content-Length: '.$remaining);
    return [$from,$remaining];
}
function sendStream($fp,int $from,int $remaining): bool {
    if (fseek($fp,$from)!==0) return false;
    while ($remaining>0 && !connection_aborted()) {
        $block=fread($fp,min(1048576,$remaining));
        if ($block===false || $block==='') break;
        echo $block;
        $remaining-=strlen($block);
        if ($remaining>0) ob_flush();
    }
    return $remaining===0 && !connection_aborted();
}

// Inline previews are restricted to raster images. Use the same audience and
// integrity checks as attachment downloads, even for a cached avatar.
function previewImage(int $id): never {
    // This read-only branch does not issue session-bound post attachment keys.
    session_write_close();
    $f=fileFor($id);
    $limit=12*1024*1024;
    if ($f['digest']) {
        ensure($f['bytes']<=$limit,'Preview unavailable.',404);
        $size=$f['bytes'];
        $data='';
        foreach (query('SELECT content FROM chunks WHERE digest=? ORDER BY seq',[$f['digest']]) as $part) $data.=$part['content'];
    } else {
        $opened=openLinkedFile($f,avatarPreview:!empty($f['avatar']));
        ensure($opened,'Preview unavailable.',404);
        [$fp,$size]=$opened;
        try {
            ensure($size<=$limit,'Preview unavailable.',404);
            $data=stream_get_contents($fp,$limit);
        } finally {fclose($fp);}
    }
    ensure(is_string($data) && $size===strlen($data),'Preview unavailable.',404);
    $limited=$f['avatar'] && !$f['digest'] && !visibleProfile((int)$f['avatar']);
    serveRasterPreview($data,$limited);
}

function serveRasterPreview(string $data,bool $limited): never {
    $size=strlen($data);
    $info=@getimagesizefromstring($data);
    $types=[IMAGETYPE_JPEG=>'image/jpeg',IMAGETYPE_PNG=>'image/png',IMAGETYPE_GIF=>'image/gif',IMAGETYPE_WEBP=>'image/webp'];
    ensure($info && isset($types[$info[2]]) && $info[0]*$info[1]<=40000000,'Preview unavailable.',404);
    if ($limited) {
        // Limited author cards show pixels only. Do not send original EXIF,
        // comments, trailing data or the full-resolution file to this audience.
        ensure(extension_loaded('gd') && $info[0]*$info[1]<=8000000,'Preview unavailable.',404);
        $source=@imagecreatefromstring($data);
        ensure($source,'Preview unavailable.',404);
        $scale=min(1,320/max($info[0],$info[1]));
        $w=max(1,(int)round($info[0]*$scale));
        $h=max(1,(int)round($info[1]*$scale));
        $copy=imagecreatetruecolor($w,$h);
        imagealphablending($copy,false);
        imagesavealpha($copy,true);
        ensure(imagecopyresampled($copy,$source,0,0,0,0,$w,$h,$info[0],$info[1]),'Preview unavailable.',404);
        ob_start();
        try {
            $info[2]=$info[2]===IMAGETYPE_JPEG?IMAGETYPE_JPEG:IMAGETYPE_PNG;
            $ok=$info[2]===IMAGETYPE_JPEG?imagejpeg($copy,null,90):imagepng($copy);
            $data=ob_get_contents();
        } finally {ob_end_clean();}
        ensure($ok && $data,'Preview unavailable.',404);
        $size=strlen($data);
        header('Cache-Control: private, no-store');
    }
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Content-Type: '.$types[$info[2]]);
    header('Content-Length: '.$size);
    header('Content-Disposition: inline');
    echo $data;
    exit;
}
function sendChunks(string $digest,int $from,int $remaining): bool {
    foreach (query('SELECT content FROM chunks WHERE digest=? ORDER BY seq',[$digest]) as $chunk) {
        $bytes=$chunk['content'];
        if ($from>=strlen($bytes)) {
            $from-=strlen($bytes);
            continue;
        }
        $part=substr($bytes,$from,$remaining);
        echo $part;
        $from=0;
        $remaining-=strlen($part);
        if (!$remaining || connection_aborted()) break;
        ob_flush();
    }
    return $remaining===0 && !connection_aborted();
}
