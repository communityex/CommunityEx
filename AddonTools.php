<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404); exit;}
require_once __DIR__.'/Addons.php';

// A packaging tool, not an installer. The only PHP loaded is the trusted
// application. Unreviewed entry files are read as bytes and never included.
final class AddonTools {
    private const FILES=['addon.json'=>32768,'addon.php'=>262144];
    private const ZIP_LIMIT=524288;
    public function __construct(private readonly string $root) {}

    private static function identifier(string $id): void {
        ensure(AddonCatalog::slug($id) && !preg_match('/^(con|prn|aux|nul|com[0-9]|lpt[0-9])$/D',$id),
            'Use a portable identifier of 2–40 lowercase letters, digits and hyphens, starting with a letter.');
    }

    private function directory(string $id,bool $create): string {
        self::identifier($id);
        $base=$this->root.DIRECTORY_SEPARATOR.'addons';
        if ($create && !file_exists($base) && !is_link($base))
            ensure(@mkdir($base,0700),'Cannot create the add-ons directory.');
        ensure(is_dir($base) && !is_link($base) && realpath($base)===$base,'Missing or linked add-ons directory.');
        $dir=$base.DIRECTORY_SEPARATOR.$id;
        if ($create) ensure(@mkdir($dir,0700),'Cannot create the package. Choose a new identifier.');
        ensure(is_dir($dir) && !is_link($dir) && realpath($dir)===$dir,'Missing or linked package.');
        return $dir;
    }

    private static function writeNew(string $path,string $bytes): void {
        // Exclusive creation also protects a destination created after validation.
        $file=@fopen($path,'xb');
        ensure($file!==false,'Cannot create file. Choose a new writable destination.');
        $ok=false;
        try {
            $ok=@fwrite($file,$bytes)===strlen($bytes) && @fflush($file);
        } finally {
            @fclose($file);
            if (!$ok) @unlink($path);
        }
        ensure($ok,'Writing the package failed.');
    }

    private function create(string $id): void {
        self::identifier($id);
        $manifest=['id'=>$id,'api'=>1,'name'=>ucwords(str_replace('-',' ',$id)),
            'version'=>'1.0.0','minimum'=>VERSION,'summary'=>'Show a greeting on the forum directory.',
            'hooks'=>['home.top'],'settings'=>['greeting'=>['type'=>'text','label'=>'Greeting',
                'max'=>120,'default'=>'Welcome to the community.']]];
        $files=['addon.json'=>json_encode($manifest,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n",
            'addon.php'=><<<'PHP'
<?php
declare(strict_types=1);

// Audience and visibility checks run before the selected hook is called.
return [
    'home.top'=>static function(AddonContext $ctx,array $data): string {
        return '<section class="card pad" id="addon-'.esc($ctx->id).'">'.
            esc($ctx->options['greeting']).'</section>';
    }
];

PHP];
        self::review($id,$files);
        $dir=$this->directory($id,true);
        $created=[];
        try {
            foreach ($files as $name=>$bytes) {
                $path=$dir.DIRECTORY_SEPARATOR.$name;
                self::writeNew($path,$bytes);
                $created[]=$path;
            }
        } catch (Throwable $error) {
            foreach ($created as $path) @unlink($path);
            @rmdir($dir);
            throw $error;
        }
    }

    private function read(string $id): array {
        $dir=$this->directory($id,false);
        $names=@scandir($dir);
        ensure(is_array($names) && !array_diff($names,['.','..',...array_keys(self::FILES)]),
            'Keep only addon.json and addon.php in the package directory.');
        $files=[];
        foreach (self::FILES as $name=>$max) {
            $path=$dir.DIRECTORY_SEPARATOR.$name;
            ensure(!is_link($path) && is_file($path) && realpath($path)===$path,'Missing or linked package file.');
            $bytes=@file_get_contents($path,false,null,0,$max+1);
            ensure(is_string($bytes) && strlen($bytes)<=$max && trim($bytes)!=='','Empty, unreadable or oversized package file.');
            $files[$name]=$bytes;
        }
        return $files;
    }

    private static function review(string $id,array $files): array {
        $code=$files['addon.php'];
        $m=AddonCatalog::manifest($id,$files['addon.json'],$code);
        ensure(class_exists(PhpToken::class),'Enable the PHP tokenizer for package checks.');
        ensure(mb_check_encoding($code,'UTF-8') && !str_contains($code,"\0") && preg_match('/^<\?php\s/',$code),
            'Use a UTF-8 PHP entry file starting with <?php.');
        // Parsing checks the language grammar without evaluating a top-level
        // statement. Only a human code review can establish whether to trust it.
        try {$tokens=PhpToken::tokenize($code,TOKEN_PARSE);}
        catch (CompileError $e) {throw new Problem('Invalid PHP syntax near line '.$e->getLine().'.');}
        $returns=false;
        foreach ($tokens as $token) {
            ensure(!in_array($token->id,[T_INLINE_HTML,T_CLOSE_TAG,T_HALT_COMPILER],true),
                'Use PHP only, without inline output, a closing tag or a compiler halt.');
            if ($token->id===T_RETURN) $returns=true;
        }
        ensure($returns,'The entry file must return its callback map.');
        $report=array_intersect_key($m,array_flip(['id','api','version','minimum','maximum','compatible',
            'php','extensions','requires','hooks','actions','events','lifecycle','schema','tasks','topicFields']));
        $report['options']=array_keys($m['settings']);
        $report['languages']=array_keys($m['phrases']);
        $report['page']=isset($m['page']);
        $report['menu']=$m['page']['menu']??false;
        $report['fingerprint']=$m['digest'];
        $report['files']=[];
        foreach ($files as $name=>$bytes)
            $report['files'][$name]=['bytes'=>strlen($bytes),'sha256'=>hash('sha256',$bytes)];
        return $report;
    }

    private function archivePath(string $path,bool $writing): string {
        ensure(strlen($path)<=4096 && !str_contains($path,'://') && !preg_match('/[\x00-\x1f\x7f]/',$path)
            && !str_contains(preg_replace('~^[A-Za-z]:[\\\\/]~','',$path),':')
            && !preg_match('~^[\\\\/]{2}~',$path) && str_ends_with(strtolower($path),'.zip'),
            'Use a local ZIP filename.');
        ensure(strlen(basename($path))>4 && !preg_match('/^(con|prn|aux|nul|com[0-9]|lpt[0-9])\./i',basename($path)),
            'Use a portable ZIP filename.');
        $dir=realpath(dirname($path));
        ensure($dir!==false && is_dir($dir),'Choose an existing directory for the ZIP.');
        if ($writing) foreach (['public','addons'] as $subdir) {
            $base=realpath($this->root.DIRECTORY_SEPARATOR.$subdir);
            ensure(!$base || !str_starts_with(strtolower($dir.DIRECTORY_SEPARATOR),strtolower($base.DIRECTORY_SEPARATOR)),
                'Save archives outside public and addons.');
        }
        $file=$dir.DIRECTORY_SEPARATOR.basename($path);
        ensure(!is_link($file) && ($writing?!file_exists($file):is_file($file)),
            $writing?'Choose a new ZIP filename. Existing files are never replaced.':'Choose an existing regular ZIP file.');
        return $file;
    }

    private static function withTemporaryZip(Closure $operation): array {
        $temp=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-package-'.bin2hex(random_bytes(16));
        ensure(@mkdir($temp,0700),'Cannot create a private staging directory.');
        $path=$temp.DIRECTORY_SEPARATOR.'package.zip';
        try {return $operation($path);}
        finally {
            if (is_file($path)) @unlink($path);
            @rmdir($temp);
        }
    }

    private static function inspectSnapshot(string $file): array {
        ensure(class_exists(ZipArchive::class),'Enable the PHP ZIP extension.');
        $length=@filesize($file);
        ensure(is_int($length) && $length>0 && $length<=self::ZIP_LIMIT,'Use a ZIP of at most 512 KiB.');
        $zip=new ZipArchive();
        ensure(@$zip->open($file,ZipArchive::RDONLY|ZipArchive::CHECKCONS)===true,'Cannot read this ZIP.');
        $id=null;
        $files=[];
        try {
            ensure($zip->numFiles===2 && $zip->getArchiveComment()==='','Expected just two files with no archive comment.');
            for ($i=0;$i<2;++$i) {
                $s=$zip->statIndex($i);
                $name=$zip->getNameIndex($i,ZipArchive::FL_ENC_RAW);
                ensure($s && $name===$s['name'] && preg_match('~^([a-z][a-z0-9-]{1,39})/(addon\.(?:json|php))$~D',$name,$parts),
                    'Invalid archive path. Expected package-id/addon.json and package-id/addon.php.');
                $id??=$parts[1];
                self::identifier($id);
                $leaf=$parts[2];
                ensure($id===$parts[1] && !isset($files[$leaf]),'Duplicate file or mixed package identifiers.');
                ensure($zip->getExternalAttributesIndex($i,$system,$attributes)
                    && in_array($system,[ZipArchive::OPSYS_DOS,ZipArchive::OPSYS_UNIX,ZipArchive::OPSYS_WINDOWS_NTFS],true)
                    && in_array(($attributes>>16)&0170000,[0,0100000],true) && !($attributes&0x410),
                    'Archive links, directories and special files are unsupported.');
                $max=self::FILES[$leaf];
                ensure($s['size']>0 && $s['size']<=$max && $s['comp_size']>0 && $s['comp_size']<=$length
                    && ($s['encryption_method']??-1)===0 && in_array($s['comp_method'],[0,8],true)
                    && $zip->getCommentIndex($i)==='','Use ordinary unencrypted files within the size limits.');
                // Never trust the advertised size alone. Bound the actual
                // uncompressed read and compare both length and checksum.
                $stream=@$zip->getStreamIndex($i);
                ensure(is_resource($stream),'Cannot open package file.');
                try {$bytes=@stream_get_contents($stream,$max+1);}
                finally {fclose($stream);}
                ensure(is_string($bytes) && trim($bytes)!=='' && strlen($bytes)===$s['size'] && crc32($bytes)===$s['crc'],
                    'Empty or corrupt package file.');
                $files[$leaf]=$bytes;
            }
        } finally {$zip->close();}
        $hash=@hash_file('sha256',$file);
        ensure(is_string($hash),'Cannot calculate ZIP checksum.');
        return self::review($id,$files)+['zip_sha256'=>$hash];
    }

    private static function build(string $target,string $id,array $files,array $report): array {
        ensure(class_exists(ZipArchive::class),'Enable the PHP ZIP extension.');
        return self::withTemporaryZip(static function(string $path) use ($target,$id,$files,$report): array {
            $zip=new ZipArchive();
            ensure(@$zip->open($path,ZipArchive::CREATE|ZipArchive::EXCL)===true,'Cannot prepare ZIP.');
            try {
                foreach ($files as $leaf=>$bytes) {
                    $entry=$id.'/'.$leaf;
                    ensure($zip->addFromString($entry,$bytes) && $zip->setCompressionName($entry,ZipArchive::CM_STORE)
                        && $zip->setMtimeName($entry,946684800)
                        && $zip->setExternalAttributesName($entry,ZipArchive::OPSYS_UNIX,0100644<<16),
                        'Cannot add package file.');
                }
            } finally {ensure(@$zip->close(),'Cannot finish ZIP.');}
            $check=self::inspectSnapshot($path);
            $bytes=@file_get_contents($path,false,null,0,self::ZIP_LIMIT+1);
            ensure($check['fingerprint']===$report['fingerprint'] && is_string($bytes) && strlen($bytes)<=self::ZIP_LIMIT
                && hash('sha256',$bytes)===$check['zip_sha256'],'Built ZIP failed verification.');
            self::writeNew($target,$bytes);
            return $check;
        });
    }

    public function run(array $args): array {
        $command=$args[1]??'';
        ensure(in_array($command,['addon-create','addon-validate','addon-build','addon-inspect'],true)
            && count($args)===($command==='addon-build'?4:3),'Expected addon-create ID, addon-validate ID, addon-build ID OUTPUT.zip or addon-inspect FILE.zip.');
        $id=$args[2];
        if ($command==='addon-inspect') {
            // Report a checksum of exactly the bytes we inspected, even if
            // the original file is replaced while it is being reviewed.
            $bytes=@file_get_contents($this->archivePath($id,false),false,null,0,self::ZIP_LIMIT+1);
            ensure(is_string($bytes) && $bytes!=='' && strlen($bytes)<=self::ZIP_LIMIT,'Use a ZIP of at most 512 KiB.');
            return self::withTemporaryZip(static function(string $path) use ($bytes): array {
                self::writeNew($path,$bytes);
                return self::inspectSnapshot($path);
            });
        }
        if ($command==='addon-create') $this->create($id);
        $files=$this->read($id);
        $report=self::review($id,$files);
        ensure($report['compatible'],'The package is incompatible with this application or PHP installation.');
        return $command==='addon-build'?self::build($this->archivePath($args[3],true),$id,$files,$report):$report;
    }
}

function addonTools(array $args): void {
    $report=(new AddonTools(__DIR__))->run($args);
    echo json_encode(['command'=>$args[1]]+$report+
        ['review'=>'Review the PHP and dependencies before installation. No package code was run.'],
        JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
}
