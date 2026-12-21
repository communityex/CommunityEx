<?php
declare(strict_types=1);

const GALLERY_IMPORT_LIMIT=12*1024*1024;
const GALLERY_MAX_PIXELS=12000000;

// All reads, including image bytes, use the album as the outer permission
// boundary. Being the photographer or a moderator never overrides that scope.
function galleryAlbumScope(): string {
    global $me,$admin;
    if ($admin) return '1';
    return $me?'a.archived=0 AND a.access IN (\'public\',\'members\')':"a.archived=0 AND a.access='public'";
}

function galleryImageScope(string $filter): string {
    global $me,$admin,$staff;
    $uid=(int)($me['id']??0);
    $rule=match($filter) {
        'published'=>"i.state='published'",
        'mine'=>$uid?"i.author=$uid":throw new Problem('Sign in to continue.',403),
        'pending'=>$admin?"i.state='pending'":throw new Problem('Administrator access required.',403),
        'hidden','rejected'=>$staff?"i.state='$filter'":throw new Problem('Staff only.',403),
        'visible'=>$staff?'1':"i.state='published' OR i.author=$uid",
        default=>throw new Problem('Unknown gallery filter.',400)
    };
    return '('.galleryAlbumScope().') AND ('.$rule.')';
}

const GALLERY_ALBUM_SELECT="SELECT a.*,
    (SELECT count(*) FROM gallery_images g WHERE g.album=a.id AND g.state='published') AS count,
    (SELECT g.id FROM gallery_images g WHERE g.album=a.id AND g.state='published'
     ORDER BY g.created DESC,g.id DESC LIMIT 1) AS cover FROM gallery_albums a";
const GALLERY_IMAGE_SELECT='SELECT i.id,i.album,i.author,i.caption,i.created,i.updated,i.revision,
    i.state,i.width,i.height,i.mime,i.bytes,a.title album_title,a.access album_access,
    a.archived album_archived,u.name username FROM gallery_images i
    JOIN gallery_albums a ON a.id=i.album LEFT JOIN users u ON u.id=i.author';

function galleryAlbumCount(): int {
    return (int)value('SELECT count(*) FROM gallery_albums a WHERE '.galleryAlbumScope());
}
function galleryAlbums(int $limit=24,int $offset=0): array {
    return rows(GALLERY_ALBUM_SELECT.' WHERE '.galleryAlbumScope().' ORDER BY a.archived,a.updated DESC,a.id DESC LIMIT ? OFFSET ?',
        [min(100,max(1,$limit)),max(0,$offset)]);
}
function galleryAlbum(int $id): array {
    $row=one(GALLERY_ALBUM_SELECT.' WHERE a.id=? AND '.galleryAlbumScope(),[$id]);
    ensure($row,'Album not found.',404);
    return $row;
}

function galleryImageCount(int $album=0,string $filter='published'): int {
    $sql='SELECT count(*) FROM gallery_images i JOIN gallery_albums a ON a.id=i.album WHERE '.galleryImageScope($filter);
    return (int)value($sql.($album?' AND i.album=?':''),$album?[$album]:[]);
}
function galleryImages(int $album=0,string $filter='published',int $limit=24,int $offset=0): array {
    $sql=GALLERY_IMAGE_SELECT.' WHERE '.galleryImageScope($filter).($album?' AND i.album=?':'');
    $args=$album?[$album]:[];
    return rows($sql.' ORDER BY i.created DESC,i.id DESC LIMIT ? OFFSET ?',
        [...$args,min(100,max(1,$limit)),max(0,$offset)]);
}
function galleryImage(int $id): array {
    $row=one(GALLERY_IMAGE_SELECT.' WHERE i.id=? AND '.galleryImageScope('visible'),[$id]);
    ensure($row,'Photo not found.',404);
    return $row;
}

function galleryNeighbours(int $id): array {
    $image=galleryImage($id);
    // Keep pending, hidden and rejected rows out of public photo navigation.
    $sql='SELECT i.id FROM gallery_images i JOIN gallery_albums a ON a.id=i.album WHERE '
        .galleryImageScope('visible').' AND i.album=? AND i.state=? AND (i.created,i.id)';
    $args=[$image['album'],$image['state'],$image['created'],$id];
    return [
        'previous'=>value($sql.'>(?,?) ORDER BY i.created,i.id LIMIT 1',$args)?:null,
        'next'=>value($sql.'<(?,?) ORDER BY i.created DESC,i.id DESC LIMIT 1',$args)?:null
    ];
}

function galleryCanUpload(array $album): bool {
    global $me,$staff,$admin;
    return $me && !$album['archived'] && ($admin || $album['access']!=='admin')
        && ($staff || $album['allow_members']);
}
function galleryUploadChoices(): array {
    global $me,$staff;
    if (!$me) return [];
    return array_column(rows('SELECT a.id,a.title FROM gallery_albums a WHERE '.galleryAlbumScope()
        .' AND a.archived=0'.($staff?'':' AND a.allow_members=1').' ORDER BY a.title COLLATE NOCASE,a.id'),'title','id');
}

function galleryGdReady(): bool {
    return extension_loaded('gd') && function_exists('imagecreatefromstring') && function_exists('imagejpeg')
        && function_exists('imagepng') && class_exists(finfo::class);
}
function galleryUploadTypes(): array {
    if (!galleryGdReady()) return [];
    $types=postFileTypes(postFormats());
    $readers=['image/jpeg'=>'imagecreatefromjpeg','image/png'=>'imagecreatefrompng',
        'image/gif'=>'imagecreatefromgif','image/webp'=>'imagecreatefromwebp'];
    return array_filter($types,static fn($mime)=>isset($readers[$mime]) && function_exists($readers[$mime]));
}

// Copy pixels to a new canvas even for small images. No original byte stream,
// filename, animation frames or embedded camera/location metadata survive.
function galleryRendition(GdImage $source,int $edge,bool $jpeg): array {
    $w=imagesx($source);
    $h=imagesy($source);
    $ratio=min(1,$edge/max($w,$h));
    $width=max(1,(int)round($w*$ratio));
    $height=max(1,(int)round($h*$ratio));
    $canvas=imagecreatetruecolor($width,$height);
    ensure($canvas,'Image processing is unavailable.',503);
    if (!$jpeg) {
        imagealphablending($canvas,false);
        imagesavealpha($canvas,true);
        imagefill($canvas,0,0,imagecolorallocatealpha($canvas,0,0,0,127));
    }
    ensure(imagecopyresampled($canvas,$source,0,0,0,0,$width,$height,$w,$h),'Cannot resize this image.');
    ob_start();
    try {
        $ok=$jpeg?@imagejpeg($canvas,null,88):@imagepng($canvas,null,6);
        $bytes=ob_get_contents();
    } finally {ob_end_clean();}
    ensure($ok && is_string($bytes) && $bytes!=='','Cannot encode this image.');
    return [$bytes,$width,$height];
}

// Gallery storage needs both sizes. A post preview needs one. Keep the same
// validation and memory budget before decoding either kind of source.
function galleryDecode(string $bytes,?string $expectedMime=null): array {
    ensure(galleryGdReady(),'Enable GD with PNG and JPEG support to process photos.',503);
    ensure($bytes!=='' && strlen($bytes)<=GALLERY_IMPORT_LIMIT,'Invalid gallery image size.');
    $info=@getimagesizefromstring($bytes);
    $mime=$info['mime']??'';
    ensure(($expectedMime===null || $mime===$expectedMime) &&
        in_array($mime,['image/jpeg','image/png','image/gif','image/webp'],true)
        && (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes)===$mime,'Use a valid JPEG, PNG, GIF or WebP image.');
    [$w,$h]=$info;
    ensure($w>0 && $h>0 && max($w,$h)<=8192 && $w*$h<=GALLERY_MAX_PIXELS,
        'Use an image up to 12 megapixels and 8192 pixels per side.');
    $limit=ini_parse_quantity(ini_get('memory_limit'));
    $budget=5*$w*$h+12*min($w*$h,1920*1920)+4*1024*1024;
    ensure($limit<=0 || memory_get_usage(true)+$budget<$limit,'Use a smaller photo for this server.');
    $source=@imagecreatefromstring($bytes);
    ensure($source && imagesx($source)===$w && imagesy($source)===$h,'Cannot decode this image.');
    return [$source,$mime==='image/jpeg'];
}

function galleryNormalize(string $bytes): array {
    [$source,$jpeg]=galleryDecode($bytes);
    [$thumb]=galleryRendition($source,480,$jpeg);
    [$photo,$width,$height]=galleryRendition($source,1920,$jpeg);
    return ['photo'=>$photo,'thumb'=>$thumb,'width'=>$width,'height'=>$height,
        'mime'=>$jpeg?'image/jpeg':'image/png','bytes'=>strlen($photo)];
}

// Low-level insertion stays private. Only the installer can generate its
// fixed artwork without charging an uploader or accepting external bytes.
final class GalleryWriter {
    private static function store(int $album,?int $author,string $caption,string $bytes,string $state,int $created,bool $generated=false): int {
        global $db;
        ensure($db->inTransaction(),'Save photos inside a transaction.',500);
        ensure(mb_check_encoding($caption,'UTF-8') && !str_contains($caption,"\0") && mb_strlen($caption)<=1000,
            'Use a caption up to 1000 characters.');
        $image=galleryNormalize($bytes);
        if (PHP_SAPI!=='cli' && !$generated) {
            $footprint=$image['bytes']+strlen($image['thumb']);
            chargeMemberUpload((int)$author,max(strlen($bytes),$footprint),$footprint);
        }
        $stmt=$db->prepare('INSERT INTO gallery_images(album,author,caption,state,created,updated,width,height,mime,bytes,photo,thumb)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
        foreach ([$album,$author,$caption,$state,$created,$created,$image['width'],$image['height'],$image['mime'],$image['bytes']] as $i=>$value) {
            $stmt->bindValue($i+1,$value,$value===null?PDO::PARAM_NULL:(is_int($value)?PDO::PARAM_INT:PDO::PARAM_STR));
        }
        $stmt->bindValue(11,$image['photo'],PDO::PARAM_LOB);
        $stmt->bindValue(12,$image['thumb'],PDO::PARAM_LOB);
        $stmt->execute();
        $id=(int)$db->lastInsertId();
        if ($state==='published') query('UPDATE gallery_albums SET updated=max(updated,?) WHERE id=?',[$created,$album]);
        return $id;
    }

    public static function installSamples(): void {
        global $db;
        ensure($db->inTransaction() && !DatabaseConfig::installed(dataDir()) && !value('SELECT 1 FROM gallery_albums LIMIT 1'),
            'Sample albums are available during installation only.',403);
        require_once __DIR__.'/DemoArt.php';
        $now=time();
        foreach (demoArtCollections() as $index=>[$title,$description,$captions]) {
            $album=add('gallery_albums',compact('title','description')+['access'=>'public','created'=>$now,'updated'=>$now]);
            foreach ($captions as $offset=>$caption) {
                $i=$index+3*$offset;
                self::store($album,null,$caption,demoPrint($i),'published',$now-(8-$i)*3600,true);
            }
        }
    }

    public static function upload(int $album): string {
        global $staff;
        $uid=member();
        ensure(galleryCanUpload(galleryAlbum($album)),'Uploads are unavailable for this album.',403);
        ensure(galleryGdReady(),'Gallery uploads require GD image support.',503);
        $types=galleryUploadTypes();
        ensure($types,'No gallery file types are enabled.');
        $file=$_FILES['image']??null;
        ensure(($file['error']??null)===UPLOAD_ERR_OK && is_string($file['name']) && is_string($file['tmp_name'])
            && is_uploaded_file($file['tmp_name']) && $file['size']>0 && $file['size']<=NATIVE_LIMIT,
            'Choose one image up to 5 MiB.');
        $data=file_get_contents($file['tmp_name'],false,null,0,NATIVE_LIMIT+1);
        ensure(is_string($data) && strlen($data)===$file['size'],'Could not read this photo.');
        checkPostFile(nativeDisplayName($file['name']),$data,$types);
        $state=$staff?'published':'pending';
        $id=self::store($album,$uid,field('caption',1000,false),$data,$state,time());
        $_SESSION['notice']=$staff?'Photo published.':'Photo submitted for administrator review.';
        return '?p=photo&id='.$id;
    }

    public static function stage(int $album,string $bytes,string $caption,?int $author,?int $created): int {
        ensure(PHP_SAPI==='cli','Operator access required.',403);
        ensure(value("SELECT 1 FROM gallery_albums WHERE id=? AND access='admin' AND archived=1 AND allow_members=0",[$album]),
            'Use a private, archived staging album.');
        ensure($author===null || value('SELECT 1 FROM users WHERE id=?',[$author]),'Unknown photo owner.');
        return self::store($album,$author,$caption,$bytes,'published',$created??time());
    }
}

// Offline importers supply approved bytes, never a URL or user-controlled path.
// Only an administrator can restore and choose an audience for staged albums.
function stageGalleryAlbum(string $title,string $description=''): int {
    global $db;
    ensure(PHP_SAPI==='cli','Operator access required.',403);
    ensure($db->inTransaction(),'Stage albums inside a transaction.',500);
    $title=trim($title);
    ensure($title!=='' && mb_check_encoding([$title,$description],'UTF-8') && !str_contains($title.$description,"\0")
        && mb_strlen($title)<=120 && mb_strlen($description)<=2000,'Invalid staging album details.');
    return add('gallery_albums',['title'=>$title,'description'=>$description,'access'=>'admin','archived'=>1,
        'allow_members'=>0,'created'=>time(),'updated'=>time()]);
}
function stageGalleryImage(int $album,string $bytes,string $caption='',?int $author=null,?int $created=null): int {
    return GalleryWriter::stage($album,$bytes,$caption,$author,$created);
}

function galleryCheckRevision(array $row): void {
    ensure((string)$row['revision']===field('revision',16,false),'This item changed. Reload before editing.',409);
}

function galleryAction(string $action,int $id): string {
    global $admin,$staff;
    $uid=member();
    if ($action==='gallery-upload') return GalleryWriter::upload($id);
    if ($action==='gallery-album') {
        ensure($admin,'Administrator access required.',403);
        if ($id) galleryCheckRevision(galleryAlbum($id));
        $access=field('access',16);
        ensure(in_array($access,['public','members','admin'],true),'Choose an album audience.');
        $fields=['title'=>field('title',120),'description'=>field('description',2000,false),'access'=>$access,
            'archived'=>(int)!empty($_POST['archived']),'allow_members'=>(int)!empty($_POST['allow_members']),'updated'=>time()];
        if ($id) {
            query('UPDATE gallery_albums SET title=?,description=?,access=?,archived=?,allow_members=?,updated=?,revision=revision+1 WHERE id=?',
                [...array_values($fields),$id]);
        } else $id=add('gallery_albums',$fields+['created'=>time()]);
        audit($uid,"Saved gallery album #$id ($access)");
        $_SESSION['notice']='Album saved.';
        return '?p=album&id='.$id;
    }

    $image=galleryImage($id);
    ensure(!$image['album_archived'],'Restore the album before editing photos.',403);
    $state=$image['state'];
    $caption=$image['caption'];
    if (in_array($action,['gallery-caption','gallery-hide'],true)) {
        ensure($staff || $image['author']===$uid,'Only the owner or staff can edit this photo.',403);
        if ($action==='gallery-hide') {
            ensure(in_array($state,['pending','published'],true),'This photo is already unavailable.');
            $state='hidden';
        } else {
            $caption=field('caption',1000,false);
            if (!$staff && $state==='published' && $caption!==$image['caption']) $state='pending';
        }
    } else {
        ensure($admin,'Administrator access required.',403);
        if ($action==='gallery-approve') {
            ensure($state!=='published','This photo is already published.');
            $state='published';
        } elseif ($action==='gallery-reject') {
            ensure($state==='pending','Only pending photos may be rejected.');
            $state='rejected';
        } else throw new Problem('Unknown gallery action.',400);
    }
    galleryCheckRevision($image);
    $now=time();
    query('UPDATE gallery_images SET state=?,caption=?,updated=?,revision=revision+1 WHERE id=?',[$state,$caption,$now,$id]);
    if ($state==='published' || $image['state']==='published') query('UPDATE gallery_albums SET updated=? WHERE id=?',[$now,$image['album']]);
    if ($staff) audit($uid,"$action on gallery photo #$id");
    $_SESSION['notice']=$state==='pending'?'Photo awaiting administrator review.':'Photo updated.';
    return in_array($action,['gallery-approve','gallery-reject'],true)?'?p=gallery-review':'?p=photo&id='.$id;
}

function serveGalleryFile(int $id,string $size='photo'): never {
    ensure(in_array($size,['photo','thumb'],true),'Photo not found.',404);
    // Select the requested bytes and apply both permissions in the same read.
    $row=one("SELECT i.mime,i.$size data FROM gallery_images i JOIN gallery_albums a ON a.id=i.album
        WHERE i.id=? AND ".galleryImageScope('visible'),[$id]);
    ensure($row && in_array($row['mime'],['image/jpeg','image/png'],true),'Photo not found.',404);
    session_write_close();
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline');
    header('Content-Type: '.$row['mime']);
    header('Content-Length: '.strlen($row['data']));
    ob_end_clean();
    echo $row['data'];
    exit;
}
