<?php
declare(strict_types=1);

/**
 * Read the optional SMF Downloads System tables, independently of ordinary
 * attachments. Only import local packages. Categories start administrator-only
 * because SMF add-on permissions are distinct from forum permissions.
 */
final class SmfDownloads {
    private const TABLES=[
        'down_cat'=>['id_cat','id_parent title description'],
        'down_file'=>['id_file','id_cat id_member id_topic date title description views totaldownloads filesize orginalfilename originalfilename filename approved type'],
        'down_comment'=>['id_comment','id_file id_member approved comment date'],
        'down_rating'=>['id','id_file value']
    ];
    private array $records=[],$packages=[];
    private int $budget=33554432,$skipped=0;
    private ?string $digest=null;

    public function reader(string $table,string $prefix): ?Closure {
        if (!str_starts_with($table,$prefix)) return null;
        $kind=substr($table,strlen($prefix));
        if (!isset(self::TABLES[$kind])) return null;
        [$primary,$fields]=self::TABLES[$kind];
        $allow=array_flip(explode(' ',$fields));
        return function(array $row) use ($kind,$primary,$allow): void {
            ensure($this->digest===null,'SMF download projection already prepared.');
            $row=array_change_key_case($row,CASE_LOWER);
            $id=self::id($row[$primary]??null);
            if (!$id) {$this->skipped++;return;}
            ensure(!isset($this->records[$kind][$id]),'Duplicate SMF download record.');
            $data=array_intersect_key($row,$allow);
            foreach ($data as $v) {
                ensure($v===null || is_scalar($v),'Invalid SMF download field.');
                $this->budget-=strlen((string)$v);
            }
            $this->budget-=512;
            ensure($this->budget>=0,'SMF download metadata exceeds the import budget.');
            $this->records[$kind][$id]=$data;
        };
    }

    private static function id(mixed $v): int {
        return preg_match('/^[1-9][0-9]{0,9}$/D',(string)$v)?(int)$v:0;
    }

    private static function title(?string $s): string {
        return mb_substr(trim(preg_replace('/\s+/u',' ',plain($s??''))??''),0,180);
    }

    // Ignore the server's original absolute paths and URLs. The numeric name,
    // not the untrusted display filename, is the key used by Downloads System.
    private static function localFolder(?string $root,?string $approvedLibrary): ?string {
        if (!$root) return null;
        $root=rtrim(str_replace('\\','/',$root),'/');
        ensure(preg_match('~^(?:/[^/]|[a-z]:/)~i',$root) && !preg_match('~[\x00-\x1f]|(?:^|/)\.{1,2}(?:/|$)~',$root)
            && !str_contains(substr($root,2),':'),'Choose a local SMF forum folder without traversal.');
        $real=realpath($root);
        ensure($real && is_dir($real) && dirname($real)!==$real && !is_link($root)
            && nativePathKey($real)===nativePathKey($root),'Use an existing SMF forum folder without links.');
        $folder=$approvedLibrary??($real.DIRECTORY_SEPARATOR.'downloads');
        if (!is_dir($folder) || is_link($folder) || !($actual=realpath($folder))
            || dirname($actual)===$actual || nativePathKey($actual)!==nativePathKey($folder)) return null;
        $folder=$actual;
        foreach ([__DIR__,realpath(dataDir())?:dataDir()] as $dir) {
            $a=nativePathKey($dir);$b=nativePathKey($folder);
            ensure(!str_starts_with($a,$b) && !str_starts_with($b,$a),'Keep SMF downloads separate from CommunityEx and its data.');
        }
        return $folder;
    }

    private static function package(array $row,?string $folder): ?array {
        $path=(string)($row['filename']??'');
        $size=(int)($row['filesize']??0);
        $name=trim((string)($row['orginalfilename']??$row['originalfilename']??''));
        if ($size<1 || (string)$size!==(string)$row['filesize'] ||
            !preg_match('~^(?:[0-9]{1,10}/)?[1-9][0-9]{0,9}(?:_[0-9]{1,6}){6}$~D',$path)
            || $name==='' || strlen($name)>255 || preg_match('~[\\\\/:\x00-\x1f\x7f]|^\.+$~',$name)) return null;
        $state='pending';$sha256=null;
        if ($folder!==null) {
            $candidate=$folder.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$path);
            clearstatcache(true,$candidate);
            $stat=@lstat($candidate);
            $ok=$stat && ($stat['mode']&0170000)===0100000 && $stat['nlink']===1 &&
                !is_link(dirname($candidate)) && !is_link($candidate) && realpath($candidate)===$candidate;
            $state=!$ok?'missing':($stat['size']===$size?'present':'size mismatch');
            // Include the content in the preview digest even when an operator
            // replaces a package with another file of exactly the same size.
            if ($state==='present') {
                $state='missing';
                $fp=@fopen($candidate,'rb');
                if ($fp) try {
                    $opened=fstat($fp);
                    $hash=hash_init('sha256');
                    if ($opened && $opened['dev']===$stat['dev'] && $opened['ino']===$stat['ino']
                        && $opened['nlink']===1 && $opened['size']===$size
                        && hash_update_stream($hash,$fp)===$size && feof($fp)) {
                        $sha256=hash_final($hash);
                        $state='verified';
                    }
                } finally {fclose($fp);}
            }
        }
        return compact('path','name','size','state','sha256');
    }

    public function prepare(?string $root,?string $inputSha256=null,?string $approvedLibrary=null): string {
        ensure($this->digest===null,'SMF download projection already prepared.');
        $folder=empty($this->records['down_file'])?null:self::localFolder($root,$approvedLibrary);
        $hash=hash_init('sha256');
        hash_update($hash,$inputSha256??'');
        foreach ($this->records as $kind=>$items) foreach ($items as $id=>$row) {
            $file=null;
            if ($kind==='down_file' && (string)($row['type']??'')==='0') {
                $file=self::package($row,$folder);
                if ($file) $this->packages[$id]=$file;
            }
            hash_update($hash,json_encode([$kind,$id,$row,$file],JSON_THROW_ON_ERROR));
        }
        return $this->digest=hash_final($hash);
    }

    private static function mapped(string $kind,int $source): ?int {
        if (!$source) return null;
        return (int)value('SELECT local_id FROM legacy WHERE kind=? AND source_id=?',[$kind,(string)$source])?:null;
    }

    private static function remember(string $kind,int $id,int $local): void {
        add('legacy',['kind'=>$kind,'source_id'=>(string)$id,'local_id'=>$local,
            'original'=>json_encode(['source'=>'smf_downloads','id'=>$id],JSON_THROW_ON_ERROR)]);
    }

    /** Preview runs the same inserts inside the caller's rollback transaction. */
    public function save(bool $apply): array {
        global $db;
        require_once __DIR__.'/Import.php';
        ensure($this->digest!==null && $db->inTransaction(),'Prepare SMF downloads inside an import workflow.');
        $report=['categories'=>0,'downloads'=>0,'files'=>0,'matched'=>0,'unavailable'=>0,
            'comments'=>0,'ratings'=>0,'skipped'=>$this->skipped,'alreadyImported'=>0];
        if (!$this->records) return $report;
        if (setting('smf_download_import')!=='') {
            $report['alreadyImported']=1;
            return $report;
        }
        ensure(!value("SELECT 1 FROM legacy WHERE kind IN ('downloads','collections') LIMIT 1"),'This installation already contains imported download references.');
        $categories=$listings=[];
        // Only resolve children of an imported parent. A cycle or missing
        // parent must never turn a restricted category into a root category.
        $remaining=$this->records['down_cat']??[];
        for ($depth=0;$remaining && $depth<64;$depth++) {
            $before=count($remaining);
            foreach ($remaining as $id=>$row) {
                $parent=(string)($row['id_parent']??'');
                if ($parent!=='0' && !isset($categories[$parent])) continue;
                $name=self::title($row['title']??'');
                if ($name==='') continue;
                $local=add('collections',['name'=>$name,'description'=>plain((string)($row['description']??'')),
                    'parent'=>$categories[$parent]??null,'access'=>'admin']);
                self::remember('collections',$id,$local);
                $categories[$id]=$local;
                unset($remaining[$id]);
                $report['categories']++;
            }
            if ($before===count($remaining)) break;
        }
        $report['skipped']+=count($remaining);
        foreach ($this->records['down_file']??[] as $id=>$row) {
            $category=$categories[self::id($row['id_cat']??null)]??null;
            $title=self::title($row['title']??'');
            if (!$category || $title==='' || (string)($row['type']??'')!=='0') {$report['skipped']++;continue;}
            $date=self::id($row['date']??null);
            $local=add('downloads',['collection'=>$category,'title'=>$title,
                'description'=>importedDownloadText((string)($row['description']??''),false),
                'author'=>self::mapped('members',self::id($row['id_member']??null)),
                'topic'=>self::mapped('topics',self::id($row['id_topic']??null)),
                'created'=>$date,'updated'=>$date,'views'=>max(0,(int)($row['views']??0)),
                'hits'=>max(0,(int)($row['totaldownloads']??0)),'hidden'=>(int)((string)($row['approved']??'')!=='1')]);
            $listings[$id]=$local;
            self::remember('downloads',$id,$local);
            $report['downloads']++;
            if (!isset($this->packages[$id])) {$report['unavailable']++;continue;}
            $ref=$this->packages[$id];
            $file=add('files',['download'=>$local,'name'=>$ref['name'],'bytes'=>$ref['size']]);
            add('media',['file'=>$file,'root'=>'downloads','relative_path'=>$ref['path'],
                'expected'=>$ref['size'],'state'=>$ref['state'],'sha256'=>$ref['sha256']]);
            $report['files']++;
            $report[$ref['state']==='verified'?'matched':'unavailable']++;
        }
        foreach (['down_comment','down_rating'] as $kind) foreach ($this->records[$kind]??[] as $id=>$row) {
            $listing=$listings[self::id($row['id_file']??null)]??null;
            $rating=$kind==='down_rating';
            $body=$rating?'':importedDownloadText((string)($row['comment']??''),false);
            if (!$listing || ($rating?!preg_match('/^[1-5]$/D',(string)($row['value']??'')):$body==='')) {
                $report['skipped']++;continue;
            }
            // A bare star vote does not carry a public byline or timestamp.
            $approved=$rating || (string)($row['approved']??'')==='1';
            add('feedback',['download'=>$listing,'kind'=>$rating?'review':'comment',
                'author'=>$rating?null:self::mapped('members',self::id($row['id_member']??null)),
                'anonymous'=>(int)$rating,'created'=>self::id($row['date']??null),'body'=>$body,
                'rating'=>$rating?(int)$row['value']:null,'state'=>$approved?'pending':'hidden',
                'source_dataset'=>'smf_'.$kind,'source_id'=>$id,'source_state'=>(int)$approved]);
            $report[$rating?'ratings':'comments']++;
        }
        if ($apply && ($categories || $listings)) configure('smf_download_import',$this->digest);
        return $report;
    }
}
