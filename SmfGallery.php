<?php
declare(strict_types=1);
require_once __DIR__.'/Gallery.php';
require_once __DIR__.'/NativeStorage.php';

/**
 * Static pictures from the SMF Gallery add-on. Its category permissions are
 * not forum board permissions. Stage only unambiguous source records and keep
 * the resulting albums private until an administrator chooses the audience.
 */
final class SmfGallery {
    private const MAX_BYTES=16*1024*1024;
    private int $metadataBudget=32*1024*1024;
    private array $categories=[],$userCategories=[],$restricted=[],$privateUsers=[],$photos=[],$prepared=[];
    private ?string $digest=null,$root=null;
    private bool $badPermissions=false;
    // Gallery Lite 10 on SMF 2.1 has no mature column. Require both exact
    // table shapes and positive install markers before accepting that variant.
    private const LITE_COLUMNS=[
        'cat'=>'id_cat title description roworder image id_parent redirect',
        'pic'=>'id_picture id_member date title description views filesize height width filename thumbfilename commenttotal id_cat approved allowcomments keywords totalratings rating type user_id_cat mediumfilename videofile orginalfilename allowratings'
    ];
    private array $installation=[];
    private bool $liteShape=true;
    private array $report=['sourcePhotos'=>0,'albums'=>0,'photos'=>0,'alreadyImported'=>0,
        'unavailable'=>0,'unsupported'=>0,'restricted'=>0,'unmappedAuthors'=>0];

    private static function id(mixed $value): int {
        return preg_match('/^[1-9][0-9]{0,9}$/D',(string)$value)?(int)$value:0;
    }

    private static function text(?string $value,int $max): string {
        $s=html_entity_decode($value??'',ENT_QUOTES|ENT_HTML5,'UTF-8');
        $s=strip_tags(mb_scrub($s,'UTF-8'));
        return mb_substr(trim(preg_replace('/[\p{Cc}\p{Cf}]+/u',' ',$s)??''),0,$max);
    }

    private static function restricted(array $row): bool {
        foreach (['hidden','removed','deleted','disabled','private','mature','locked','redirect','password','id_board'] as $key) {
            if (array_key_exists($key,$row) && !in_array($row[$key],['','0',0],true)) return true;
        }
        foreach (['approved','published','enabled','visible'] as $key) {
            if (array_key_exists($key,$row) && (string)$row[$key]!=='1') return true;
        }
        return false;
    }

    public function setting(string $name,mixed $value): void {
        if (!in_array($name,['smfVersion','gallery_smfversion','integrate_pre_include','integrate_actions'],true)) return;
        ensure($this->digest===null,'SMF gallery already prepared.');
        $s=is_string($value) && strlen($value)<=65536?$value:'';
        // Keep only booleans. These names are evidence, never callables.
        $this->installation[$name]=!isset($this->installation[$name]) && match($name) {
            'smfVersion'=>preg_match('/^2\.1(?:\.[0-9]+)?$/D',$s)===1,
            'gallery_smfversion'=>$s==='2.1beta',
            'integrate_pre_include'=>in_array('$sourcedir/GalleryHooks.php',array_map('trim',explode(',',$s)),true),
            'integrate_actions'=>in_array('gallery_actions',array_map('trim',explode(',',$s)),true)
        };
    }

    public function reader(string $table,string $prefix): ?Closure {
        if ($table===$prefix.'settings')
            return fn(array $r)=>$this->setting((string)($r['variable']??''),$r['value']??null);
        if (!str_starts_with($table,$prefix.'gallery_')) return null;
        $kind=substr($table,strlen($prefix.'gallery_'));
        if (!in_array($kind,['cat','catperm','usercat','usersettings','pic'],true)) return null;
        return function(array $source) use($kind): void {
            ensure($this->digest===null,'SMF gallery already prepared.');
            // Keep the in-memory projection bounded. Pixel data is read one file at a time.
            $this->metadataBudget-=1024;
            foreach ($source as $value) {
                ensure($value===null || is_scalar($value),'Invalid SMF gallery field.');
                $this->metadataBudget-=strlen((string)$value);
            }
            ensure($this->metadataBudget>=0,'SMF gallery metadata exceeds the import budget.');
            $r=array_change_key_case($source,CASE_LOWER);
            ensure(count($r)===count($source),'Ambiguous SMF gallery columns.');
            if ($this->liteShape && isset(self::LITE_COLUMNS[$kind])) {
                $expected=explode(' ',self::LITE_COLUMNS[$kind]);
                $this->liteShape=count($r)===count($expected) && !array_diff($expected,array_keys($r));
            }
            $owner=self::id($r['id_member']??null);
            $cat=self::id($r['id_cat']??null);
            $userCat=self::id($r['user_id_cat']??null);
            if ($kind==='catperm') {
                // A per-category exception may be inherited. Preserve the
                // restriction even if other groups have explicit grants.
                if (!$cat) $this->badPermissions=true;
                else $this->restricted[$cat]=true;
                return;
            }
            if ($kind==='usersettings') {
                if (!$owner) $this->badPermissions=true;
                elseif ((string)($r['private']??'')!=='0' || ($r['password']??null)!=='' || self::restricted($r))
                    $this->privateUsers[$owner]=true;
                return;
            }
            if ($kind==='cat' || $kind==='usercat') {
                $user=$kind==='usercat';
                $id=$user?$userCat:$cat;
                if (!$id) return;
                $parent=array_key_exists('id_parent',$r)?$r['id_parent']:'0';
                $entry=['owner'=>$owner,'parent'=>self::id($parent),'title'=>self::text($r['title']??'',120),
                    'description'=>self::text($r['description']??'',2000),
                    'blocked'=>self::restricted($r) || ($user?!$owner:(string)($r['id_member']??'0')!=='0')
                        || ((string)$parent!=='0' && !self::id($parent))];
                if ($user) $this->userCategories[$id]=isset($this->userCategories[$id])?['blocked'=>true]:$entry;
                else $this->categories[$id]=isset($this->categories[$id])?['blocked'=>true]:$entry;
                return;
            }
            $this->report['sourcePhotos']++;
            $id=self::id($r['id_picture']??null);
            if (!$id) {$this->report['unsupported']++;return;}
            if (array_key_exists($id,$this->photos)) {
                if ($this->photos[$id]) $this->report['restricted']++;
                $this->photos[$id]=null;
                $this->report['restricted']++;
                return;
            }
            $this->photos[$id]=null;
            $lite=!array_key_exists('mature',$r);
            if ((string)($r['approved']??'')!=='1' || ($lite?(!$this->liteShape || !$cat):(string)$r['mature']!=='0') || self::restricted($r)) {
                $this->report['restricted']++;return;
            }
            $filename=$r['filename']??'';
            $size=self::id($r['filesize']??null);
            $validAlbum=$cat?(string)($r['user_id_cat']??'0')==='0':($userCat && (string)($r['id_cat']??'0')==='0');
            if ((string)($r['type']??'')!=='0' || !empty($r['videofile']) || !empty($r['additionalcats'])
                || !$validAlbum || !$size || $size>self::MAX_BYTES
                || strlen($filename)>180 || !preg_match('~^(?:[0-9]+/)?[a-z0-9_-][a-z0-9_ -]*\.(?:jpe?g|png|gif|webp)$~iD',$filename)
                || preg_match('~(?:^|/)(?:con|nul|prn|aux|lpt[1-9]|com[1-9])\.~i',$filename)) {
                $this->report['unsupported']++;return;
            }
            $this->photos[$id]=compact('cat','userCat','owner','filename','size')+[
                'date'=>self::id($r['date']??null)?:null,'caption'=>self::text($r['title']??'',1000)];
            if ($lite) $this->photos[$id]['lite']=true;
        };
    }

    private function album(array $row): ?array {
        if (!empty($row['lite']) && (!$this->liteShape || count($this->installation)!==4 || in_array(false,$this->installation,true))) return null;
        $user=$row['userCat']>0;
        $id=$row['cat']?:$row['userCat'];
        if ($this->badPermissions || ($user && isset($this->privateUsers[$row['owner']]))) return null;
        $categories=$user?$this->userCategories:$this->categories;
        $album=$categories[$id]??null;
        $seen=[];
        while ($id) {
            $entry=$categories[$id]??null;
            if (!$entry || $entry['blocked'] || isset($seen[$id]) || count($seen)>=64
                || ($user?$entry['owner']!==$row['owner']:isset($this->restricted[$id]))) return null;
            $seen[$id]=true;
            $id=$entry['parent'];
        }
        return $album;
    }

    private static function root(string $path): string {
        $p=str_replace('\\','/',$path);
        ensure(!str_contains($p,'://') && !str_contains(substr($p,2),':') && !preg_match('~[\x00-\x1f]|^//|(?:^|/)\.{1,2}(?:/|$)~',$p)
            && (PHP_OS_FAMILY==='Windows'?preg_match('~^[a-z]:/~i',$p):str_starts_with($p,'/')),
            'Choose an absolute local SMF forum root without traversal.');
        $root=realpath($path);
        ensure($root && dirname($root)!==$root && is_dir($root) && !is_link($path)
            && nativePathKey($root)===nativePathKey($path),'Use an existing SMF forum root without links.');
        foreach ([__DIR__,realpath(dataDir())?:dataDir()] as $dir) {
            $a=nativePathKey($dir);$b=nativePathKey($root);
            ensure(!str_starts_with($a,$b) && !str_starts_with($b,$a),'Keep the SMF forum root separate from CommunityEx and its data.');
        }
        return $root;
    }

    private function read(array $row): ?string {
        if (!$this->root) return null;
        $path=$this->root;
        foreach (explode('/','gallery/'.$row['filename']) as $segment) {
            $path.=DIRECTORY_SEPARATOR.$segment;
            clearstatcache(true,$path);
            if (is_link($path)) return null;
        }
        $real=realpath($path);
        if (!$real || nativePathKey($real)!==nativePathKey($path)) return null;
        $s=@lstat($real);
        if (!$s || $s['nlink']!==1 || ($s['mode']&0170000)!==0100000 || $s['size']!==$row['size']) return null;
        $fp=@fopen($real,'rb');
        if (!$fp) return null;
        try {
            $opened=fstat($fp);
            if (!$opened || $opened['dev']!==$s['dev'] || $opened['ino']!==$s['ino'] || $opened['nlink']!==1) return null;
            $data=stream_get_contents($fp,$row['size']+1);
            return is_string($data) && strlen($data)===$row['size']?$data:null;
        } finally {fclose($fp);}
    }

    public function prepare(?string $root,?string $inputSha256=null): string {
        ensure($this->digest===null,'SMF gallery already prepared.');
        if ($root!==null && $this->photos) $this->root=self::root($root);
        $hash=hash_init('sha256');
        hash_update($hash,'smf-gallery-1:'.($inputSha256??''));
        ksort($this->photos,SORT_NUMERIC);
        foreach ($this->photos as $id=>$row) {
            if (!$row) continue;
            $album=$this->album($row);
            if (!$album) {$this->report['restricted']++;continue;}
            $data=$this->read($row);
            if (!$data || !galleryGdReady()) {$this->report['unavailable']++;continue;}
            $info=@getimagesizefromstring($data);
            $mime=$info['mime']??'';
            $limit=ini_parse_quantity(ini_get('memory_limit'));
            $pixels=($info[0]??0)*($info[1]??0);
            if (!$pixels || $pixels>GALLERY_MAX_PIXELS || max($info[0],$info[1])>8192
                || !in_array($mime,['image/jpeg','image/png','image/gif','image/webp'],true)
                || (new finfo(FILEINFO_MIME_TYPE))->buffer($data)!==$mime
                || ($limit>0 && memory_get_usage(true)+5*$pixels+12*min($pixels,1920*1920)+4194304>=$limit)) {
                $this->report['unsupported']++;continue;
            }
            $sha=hash('sha256',$data);
            $this->prepared[$id]=$row+compact('album','sha');
            hash_update($hash,json_encode([$id,$this->prepared[$id]],JSON_THROW_ON_ERROR));
            unset($data);
        }
        $this->photos=[];
        return $this->digest=hash_final($hash);
    }

    /** The importer's preview transaction rolls back the same work as apply. */
    public function save(bool $apply): array {
        global $db;
        ensure($this->digest!==null && $db->inTransaction(),'Prepare SMF gallery inside an import workflow.');
        ensure(PHP_SAPI==='cli' || !$this->prepared,'Use the private import worker to convert SMF gallery images.',409);
        $report=$this->report;
        $albums=[];$position=0;
        foreach ($this->prepared as $id=>$row) {
            if (class_exists('ImportJobs',false))
                ImportJobs::progress($apply?'Importing gallery images':'Checking gallery images',++$position,count($this->prepared));
            if (value("SELECT 1 FROM legacy WHERE kind='smf-photo' AND source_id=?",[(string)$id])) {
                $report['alreadyImported']++;continue;
            }
            $bytes=$this->read($row);
            ensure($bytes && hash_equals($row['sha'],hash('sha256',$bytes)),'SMF gallery file changed. Run the preview again.');
            $raster=@imagecreatefromstring($bytes);
            if (!$raster) {$report['unsupported']++;continue;}
            // Large originals are resized before using the normal gallery writer.
            if (strlen($bytes)>GALLERY_IMPORT_LIMIT) {
                [$bytes]=galleryRendition($raster,1920,getimagesizefromstring($bytes)[2]===IMAGETYPE_JPEG);
            }
            unset($raster);
            if (strlen($bytes)>GALLERY_IMPORT_LIMIT) {$report['unsupported']++;continue;}
            $key=$row['cat']?'c'.$row['cat']:'u'.$row['userCat'];
            if (!isset($albums[$key])) {
                $album=$row['album'];
                $albums[$key]=stageGalleryAlbum($album['title']?:'Imported photos',$album['description']);
                $report['albums']++;
            }
            $author=$row['owner']?(int)value("SELECT local_id FROM legacy WHERE kind='members' AND source_id=?",[(string)$row['owner']]):0;
            if (!$author && $row['owner']) $report['unmappedAuthors']++;
            $local=stageGalleryImage($albums[$key],$bytes,$row['caption'],$author?:null,$row['date']);
            add('legacy',['kind'=>'smf-photo','source_id'=>(string)$id,'local_id'=>$local,
                'original'=>json_encode(['album'=>$key,'sha256'=>$row['sha']],JSON_THROW_ON_ERROR)]);
            $report['photos']++;
            unset($bytes);
        }
        return ['status'=>$apply?'imported privately':'preview only','galleryDigest'=>$this->digest]+$report;
    }
}
