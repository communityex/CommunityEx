<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

require_once __DIR__.'/DumpReader.php';
require_once __DIR__.'/Import.php';
require_once __DIR__.'/Gallery.php';

// This is deliberately separate from the forum snapshot. The operator grants
// access to one private image tree for this run. No HTTP or persistent path.
function galleryImportCommand(array $args): array {
    $apply=end($args)==='--apply';
    if ($apply) array_pop($args);
    ensure(in_array(count($args),[3,4],true) && in_array($args[0],['4','5'],true),
        'Expected gallery-import 4|5 FILE MEDIA_DIR [PREFIX] [--apply].');
    $prefix=$args[3]??'';
    ensure(preg_match('/^[a-zA-Z0-9_]{0,64}$/D',$prefix),'Use letters, digits and underscores in the table prefix.');
    return (new GalleryImporter())->run($args[0],$args[1],$args[2],$prefix,$apply);
}

final class GalleryImporter {
    private PDO $source;
    private string $root;
    private array $skipped=[];
    private int $seen=0;
    private bool $schema=false;

    private function skip(string $reason): void {
        $this->skipped[$reason]=($this->skipped[$reason]??0)+1;
    }

    private static function local(string $path): bool {
        return $path!=='' && !preg_match('~[\x00-\x1f]|://|^[/\\\\]{2}~',$path)
            && !str_contains(substr($path,2),':');
    }

    private static function directory(string $path): string {
        $windows=PHP_OS_FAMILY==='Windows';
        ensure(self::local($path) && ($windows?preg_match('~^[a-z]:[/\\\\]~i',$path):str_starts_with($path,'/')),
            'Supply an absolute local Gallery media directory.');
        $path=rtrim($path,'/\\');
        $real=realpath($path);
        ensure($real && dirname($real)!==$real && is_dir($real) && !is_link($path)
            && nativePathKey($path)===nativePathKey($real),'Choose an existing dedicated Gallery folder without links or traversal.');
        foreach ([__DIR__,realpath(dataDir())?:dataDir()] as $private) {
            $a=nativePathKey($real);$b=nativePathKey($private);
            ensure(!str_starts_with($a,$b) && !str_starts_with($b,$a),
                'Keep Gallery media separate from the application, public folder and private database.');
        }
        return $real;
    }

    private static function dump(string $path): string {
        ensure(self::local($path) && preg_match('/\.sql(?:\.gz)?$/iD',$path) && !is_link($path) && is_file($path),
            'Supply a local .sql or .sql.gz backup.');
        $file=realpath($path);
        ensure($file && !str_starts_with(nativePathKey($file),nativePathKey(__DIR__.'/public')),
            'Keep the readable backup outside the public folder.');
        $header=@file_get_contents($file,false,null,0,2);
        ensure(is_string($header) && strlen($header)===2 && str_ends_with(strtolower($path),'.gz')===($header==="\x1f\x8b"),
            'Check the backup format and extension.');
        return $file;
    }

    // gzopen can return all the SQL even if the final checksum is missing.
    // Require a complete stream before the first row can enter staging.
    private static function fingerprint(string $file): string {
        $fp=@fopen($file,'rb');
        ensure($fp,'Cannot open Gallery backup.');
        $hash=hash_init('sha256');
        $gzip=str_ends_with(strtolower($file),'.gz');
        $stream=null;
        try {
            while (!feof($fp)) {
                $bytes=fread($fp,$gzip?8192:131072);
                ensure($bytes!==false && ($bytes!=='' || feof($fp)),'Incomplete Gallery backup read.');
                hash_update($hash,$bytes);
                while ($gzip && $bytes!=='') {
                    $stream??=inflate_init(ZLIB_ENCODING_GZIP);
                    $before=inflate_get_read_len($stream);
                    ensure(@inflate_add($stream,$bytes,ZLIB_SYNC_FLUSH)!==false,'Invalid Gallery gzip backup.');
                    $used=inflate_get_read_len($stream)-$before;
                    ensure($used>0,'Invalid Gallery gzip backup.');
                    if (inflate_get_status($stream)===ZLIB_STREAM_END) $stream=null;
                    $bytes=substr($bytes,$used);
                }
            }
            ensure($stream===null,'Truncated Gallery gzip backup.');
        } finally {fclose($fp);}
        return hash_final($hash);
    }

    private static function text(?string $s,int $limit): string {
        ensure(mb_check_encoding($s??'','UTF-8'),'Use a UTF-8 Gallery backup.');
        $v=plain($s??'');
        $v=preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/u',' ',$v);
        return mb_substr(trim($v),0,$limit);
    }

    private static function number(?string $value): int {
        if ($value===null || $value==='') return 0;
        ensure(ctype_digit($value) && (string)(int)$value===$value,'Invalid Gallery record number.');
        return (int)$value;
    }

    // The staging table contains only normalized labels and local image
    // references. Nothing from the dump becomes a SQL identifier or statement.
    private function project(string $file,string $version,string $prefix): void {
        $this->source=new PDO('sqlite:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $this->source->exec('CREATE TABLE items(kind TEXT,id INTEGER,record TEXT,PRIMARY KEY(kind,id)) WITHOUT ROWID');
        $this->source->beginTransaction();
        $insert=$this->source->prepare('INSERT OR IGNORE INTO items VALUES(?,?,?)');
        $put=static function(string $kind,int $id,array $data) use($insert): void {
            ensure($id>0,'Missing Gallery source ID.');
            $insert->execute([$kind,$id,json_encode($data,JSON_THROW_ON_ERROR)]);
            ensure($insert->rowCount()===1,'Duplicate Gallery record. Check the source tables.');
        };
        (new DumpReader())->read($file,function(string $table,array $columns) use($version,$prefix,$put) {
            if ($table===$prefix.'core_applications') {
                return static function(array $r) use($version): void {
                    if (($r['app_directory']??'')==='gallery' && preg_match('/^([45])\./',$r['app_version']??'',$m))
                        ensure($m[1]===$version,'Gallery version does not match the selected version.');
                };
            }
            if ($table===$prefix.'gallery_images') {
                ensure(!array_diff(['image_id','image_approved'],$columns)
                    && array_intersect(['image_masked_file_name','image_file_name'],$columns)
                    && array_intersect(['image_album_id','image_category_id'],$columns),
                    'Unsupported gallery_images fields. See GALLERY-IMPORT.md.');
                $this->schema=true;
                return function(array $r) use($put): void {
                    $this->seen++;
                    if ($r['image_approved']!=='1' || !empty($r['image_hidden']) || !empty($r['image_deleted'])
                        || !empty($r['image_is_future']) || (int)($r['image_date']??0)>time()) {
                        $this->skip('unapproved, hidden or future');return;
                    }
                    if (!empty($r['image_media'])) {$this->skip('other media');return;}
                    $name=array_key_exists('image_masked_file_name',$r)?$r['image_masked_file_name']:$r['image_file_name'];
                    $dir=$r['image_directory']??'';
                    $path=$dir && !str_contains((string)$name,'/')?$dir.'/'.$name:(string)$name;
                    if (!mb_check_encoding($path,'UTF-8') || strlen($path)>1024) {$this->skip('unsafe path');return;}
                    $caption=self::text($r['image_caption']??'',1000);
                    $body=self::text($r['image_description']??'',1000);
                    $put('image',self::number($r['image_id']),[
                        'album'=>self::number($r['image_album_id']??null),
                        'category'=>self::number($r['image_category_id']??null),
                        'path'=>$path,'size'=>self::number($r['image_file_size']??null),
                        'created'=>self::number($r['image_date']??null),
                        'caption'=>mb_substr(trim($caption."\n".$body),0,1000)
                    ]);
                };
            }
            $kind=match ($table) {
                $prefix.'gallery_albums',$prefix.'gallery_albums_main'=>'album',
                $prefix.'gallery_categories'=>'category',
                default=>null
            };
            if (!$kind) return null;
            return static function(array $r) use($kind,$put): void {
                $id=self::number($r[$kind.'_id']??null);
                $title=self::text($r[$kind.'_name']??'',120)?:'Imported '.$kind.' '.$id;
                $hidden=!empty($r[$kind.'_hidden']) || !empty($r[$kind.'_deleted'])
                    || (array_key_exists($kind.'_approved',$r) && $r[$kind.'_approved']!=='1');
                $put($kind,$id,['title'=>$title,'description'=>self::text($r[$kind.'_description']??'',2000),'hidden'=>$hidden]);
            };
        });
        ensure($this->schema && $this->seen,'No Gallery image rows found. Check the application, backup and prefix.');
        $this->source->commit();
    }

    private function bytes(array $photo): ?string {
        $path=$photo['path'];
        if (preg_match('~[\x00-\x1f\x7f:\\\\%?#]|(?:^|/)\.{0,2}(?:/|$)~',$path)
            || !preg_match('/\.(?:jpe?g|png|webp|gif)$/iD',$path,$match)) {
            $this->skip('unsafe path or unsupported format');return null;
        }
        $file=$this->root;
        foreach (explode('/',$path) as $part) {
            $file.=DIRECTORY_SEPARATOR.$part;
            if (is_link($file)) {$this->skip('linked path');return null;}
        }
        $real=realpath($file);
        $st=$real?@lstat($real):false;
        if (!$st || !is_file($real) || $st['nlink']!==1 || nativePathKey($real)!==nativePathKey($file)) {
            $this->skip('missing or unsafe file');return null;
        }
        $size=$st['size'];
        if ($size<1 || $size>GALLERY_IMPORT_LIMIT || ($photo['size'] && $photo['size']!==$size)) {
            $this->skip('empty, oversized or length mismatch');return null;
        }
        $fp=@fopen($real,'rb');
        if (!$fp) {$this->skip('unreadable file');return null;}
        try {
            $opened=fstat($fp);
            ensure($opened && $opened['ino']===$st['ino'] && $opened['dev']===$st['dev'] && $opened['size']===$size
                && $opened['nlink']===1,'Gallery file changed during import.');
            $data=stream_get_contents($fp,$size+1);
            ensure(is_string($data) && strlen($data)===$size,'Incomplete Gallery file read.');
        } finally {fclose($fp);}
        $suffix=strtolower(substr($match[0],1));
        $mime='image/'.($suffix==='jpg'?'jpeg':$suffix);
        if ((new finfo(FILEINFO_MIME_TYPE))->buffer($data)!==$mime) {$this->skip('image type mismatch');return null;}
        return $data;
    }

    public function run(string $version,string $backup,string $media,string $prefix,bool $apply): array {
        ensure(PHP_SAPI==='cli' && galleryGdReady() && extension_loaded('zlib'),
            'Enable PHP GD, fileinfo and zlib for the CLI Gallery import.');
        $file=self::dump($backup);
        $this->root=self::directory($media);
        ensure(!str_starts_with(nativePathKey($file),nativePathKey($this->root)),'Keep the backup outside the Gallery media folder.');
        $digest=self::fingerprint($file);
        $key=hash('sha256',$version.'|'.$prefix.'|'.$digest);
        $previous=setting('gallery_import_digest');
        if ($previous===$key) return ['status'=>'already imported'];
        ensure($previous==='','Gallery was already imported. Use a fresh rehearsal installation.');
        $this->project($file,$version,$prefix);
        ensure(hash_file('sha256',$file)===$digest,'The Gallery backup changed during conversion.');
        return atomic(function() use($apply,$key,$version) {
            global $db;
            ensure(setting('gallery_import_digest')==='','Gallery import already committed.');
            $lookup=$this->source->prepare('SELECT record FROM items WHERE kind=? AND id=?');
            $albums=[];$count=$total=0;
            foreach ($this->source->query("SELECT record FROM items WHERE kind='image' ORDER BY id") as $row) {
                $image=json_decode($row['record'],true,16,JSON_THROW_ON_ERROR);
                $kind=$image['album']?'album':'category';
                $id=$image[$kind];
                $group=$kind.'-'.$id;
                if (!$id) {$this->skip('unassigned image');continue;}
                if (!isset($albums[$group])) {
                    $lookup->execute([$kind,$id]);
                    $meta=$lookup->fetchColumn();
                    $lookup->closeCursor();
                    if (!$meta) {$this->skip('missing album or category');continue;}
                    $parent=json_decode($meta,true,16,JSON_THROW_ON_ERROR);
                    if ($parent['hidden']) {$this->skip('hidden album or category');continue;}
                }
                $bytes=$this->bytes($image);
                if ($bytes===null) continue;
                // An invalid first photo must not leave an empty album behind.
                $db->exec('SAVEPOINT gallery_candidate');
                $album=$albums[$group]??stageGalleryAlbum($parent['title'],$parent['description']);
                try {
                    stageGalleryImage($album,$bytes,$image['caption'],null,$image['created']?:null);
                } catch (Problem $e) {
                    if ($e->getCode()!==422) throw $e;
                    $db->exec('ROLLBACK TO gallery_candidate');
                    $db->exec('RELEASE gallery_candidate');
                    $this->skip('invalid or unsupported image');continue;
                }
                $db->exec('RELEASE gallery_candidate');
                $albums[$group]=$album;
                $count++;$total+=strlen($bytes);
                unset($bytes);
            }
            if ($apply) ensure($count>0,'No verified Gallery images. Run a preview and check the skipped counts.');
            if ($count) configure('gallery_import_digest',$key);
            return ['status'=>$apply?'imported privately':'preview only','version'=>$version,'sourceImages'=>$this->seen,
                'albums'=>count($albums),'images'=>$count,'inputBytes'=>$total,'skipped'=>$this->skipped];
        },!$apply);
    }
}
