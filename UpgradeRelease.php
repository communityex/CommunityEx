<?php
declare(strict_types=1);

// Only two trust sources are accepted. GitHub provides the asset digest over
// verified HTTPS. Alternatively, an operator can pin a local package outside
// the application. A checksum submitted alongside a ZIP proves neither origin.
final class UpgradeRelease {
    public const MAX_ZIP=16777216;
    private const MAX_TOTAL=67108864;
    private const MAX_FILE=2097152;
    private const MAX_ENTRIES=2000;
    private const API='https://api.github.com/repos/communityex/CommunityEx/releases/';
    private const RELEASES='https://github.com/communityex/CommunityEx/releases';
    private const OFFLINE='Cannot verify the official CommunityEx release. Check GitHub access, rate limits and your PHP CA bundle.';
    private const INVALID='Invalid CommunityEx release package.';
    private const STORAGE='Cannot use the private upgrade directory. Check CX_DATA and its permissions.';

    private static function allowed(): void {
        global $admin;
        ensure((PHP_SAPI==='cli' || !empty($admin)) && !defined('HOSTED_PATH') && !defined('HOSTED_GAME')
            && Assurance::validProfile() && !Assurance::restricted(),'Upgrades are unavailable in this environment.',403);
    }

    private static function version(string $version,bool $upgrade=true): void {
        ensure(preg_match('/^(?:0|[1-9][0-9]{0,4})(?:\.(?:0|[1-9][0-9]{0,4})){2}$/D',$version)
            && (!$upgrade || version_compare($version,VERSION,'>')),'Choose a newer stable release, using three version numbers.');
    }

    private static function pin(string $version): ?string {
        $pin=getenv('CX_UPGRADE_PIN');
        if ($pin===false || $pin==='') return null;
        ensure(str_starts_with($pin,$version.':') && preg_match('/^[0-9a-f]{64}$/D',substr($pin,strlen($version)+1)),
            'The operator release pin does not match this version. Check CX_UPGRADE_PIN.');
        return substr($pin,strlen($version)+1);
    }

    // Each hop has its own handle. No browser credentials, authorization
    // headers, proxy settings or referer are forwarded to the asset host.
    private static function request(#[SensitiveParameter] string $url,int $limit,float $deadline,bool $api=false): array {
        ensure(getenv('CX_UPDATE_OFFLINE')!=='1','The server has disabled GitHub release checks.',503);
        ensure(function_exists('curl_init'),'Enable PHP cURL for online release checks.',503);
        $ms=(int)(($deadline-microtime(true))*1000);
        ensure($ms>0,self::OFFLINE,502);
        $body='';
        $handle=curl_init($url);
        $options=[
            CURLOPT_USERAGENT=>'CommunityEx-Release-Checker',CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_MAXREDIRS=>0,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_CONNECTTIMEOUT_MS=>min($ms,4000),CURLOPT_TIMEOUT_MS=>$ms,
            CURLOPT_HTTPHEADER=>$api?['Accept: application/vnd.github+json','X-GitHub-Api-Version: 2022-11-28']:[],
            CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk) use(&$body,$limit): int {
                if (strlen($body)+strlen($chunk)>$limit) return 0;
                $body.=$chunk;
                return strlen($chunk);
            }
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) $options[CURLOPT_PROTOCOLS_STR]='https';
        else $options[CURLOPT_PROTOCOLS]=CURLPROTO_HTTPS;
        ensure($handle && @curl_setopt_array($handle,$options) && @curl_exec($handle)===true,self::OFFLINE,502);
        return [curl_getinfo($handle,CURLINFO_RESPONSE_CODE),$body,(string)curl_getinfo($handle,CURLINFO_REDIRECT_URL)];
    }

    private static function metadata(string $json,?string $requested=null): array {
        $entry=json_decode($json,true,20);
        ensure(is_array($entry) && ($entry['draft']??true)===false && ($entry['prerelease']??true)===false
            && is_string($entry['tag_name']??null) && str_starts_with($entry['tag_name'],'v')
            && is_array($entry['assets']??null) && array_is_list($entry['assets']),self::OFFLINE,502);
        $version=substr($entry['tag_name'],1);
        self::version($version,false);
        $url=self::RELEASES.'/tag/v'.$version;
        ensure(($requested===null || $requested===$version) && ($entry['html_url']??null)===$url,self::OFFLINE,502);
        $zip="CommunityEx-$version.zip";
        $assets=[];
        foreach ($entry['assets'] as $asset) {
            $name=$asset['name']??null;
            if ($name!==$zip && $name!==$zip.'.sha256') continue;
            ensure(!isset($assets[$name]) && ($asset['state']??null)==='uploaded'
                && ($asset['browser_download_url']??null)===self::RELEASES."/download/v$version/$name"
                && is_int($asset['size']??null) && $asset['size']>0 && $asset['size']<=($name===$zip?self::MAX_ZIP:1024)
                && is_string($asset['digest']??null) && preg_match('/^sha256:([0-9a-f]{64})$/D',$asset['digest'],$m),
                self::OFFLINE,502);
            $assets[$name]=['sha256'=>$m[1],'size'=>$asset['size']];
        }
        ensure(count($assets)===2,'Wait for both official release assets and their GitHub digests.',502);
        return $assets[$zip]+compact('version','url')+['available'=>version_compare($version,VERSION,'>'),
            'checksum'=>$assets[$zip.'.sha256']];
    }

    private static function github(float $deadline,?string $version=null): array {
        if ($version!==null) self::version($version);
        $endpoint=self::API.($version===null?'latest':'tags/v'.$version);
        [$status,$body]=self::request($endpoint,524288,$deadline,true);
        if ($status===404 && $version===null)
            return ['available'=>false,'version'=>'','sha256'=>'','size'=>0,'url'=>self::RELEASES];
        ensure($status===200,self::OFFLINE,502);
        return self::metadata($body,$version);
    }

    public static function latest(): array {
        self::allowed();
        $result=self::github(microtime(true)+8);
        unset($result['checksum']);
        return $result;
    }

    private static function mirror(#[SensitiveParameter] string $url): void {
        ensure(strlen($url)<=8192 && preg_match('~^https://(?:release-assets|objects)\.githubusercontent\.com/github-production-release-asset/[0-9]+/[a-zA-Z0-9_-]+(?:\?[!-\x7e]+)?$~D',$url)
            && !strpbrk($url,"#\\"),self::OFFLINE,502);
    }

    private static function asset(array $meta,bool $checksum,float $deadline): string {
        $version=$meta['version'];
        $name="CommunityEx-$version.zip".($checksum?'.sha256':'');
        $target=$checksum?$meta['checksum']:$meta;
        $limit=$checksum?1024:$target['size'];
        [$status,$body,$redirect]=self::request(self::RELEASES."/download/v$version/$name",$limit,$deadline);
        if (in_array($status,[301,302,303,307,308],true)) {
            self::mirror($redirect);
            [$status,$body]=self::request($redirect,$limit,$deadline);
        }
        ensure($status===200 && strlen($body)===$target['size']
            && hash_equals($target['sha256'],hash('sha256',$body)),self::OFFLINE,502);
        return $body;
    }

    private static function checksum(array $meta,string $body): void {
        ensure(preg_match('/^([a-f0-9]{64})  ([A-Za-z0-9.-]+)(?:\r?\n)?$/D',$body,$matches)
            && $matches[2]==='CommunityEx-'.$meta['version'].'.zip' && hash_equals($meta['sha256'],$matches[1]),
            'The published checksum does not match GitHub. No update was staged.',502);
    }

    public static function stageGithub(string $version): array {
        self::allowed();
        self::version($version);
        $pin=self::pin($version);
        $deadline=microtime(true)+25;
        // Re-fetch instead of trusting an earlier admin check or hidden field.
        $meta=self::github($deadline);
        ensure($meta['version']===$version && ($pin===null || hash_equals($pin,$meta['sha256'])),
            'Check the latest release and the operator pin again.',409);
        self::checksum($meta,self::asset($meta,true,$deadline));
        return self::stage(self::asset($meta,false,$deadline),$version,$meta['sha256']);
    }

    public static function stageUpload(#[SensitiveParameter] array $upload,string $version): array {
        self::allowed();
        self::version($version);
        ensure(($upload['error']??null)===UPLOAD_ERR_OK && is_string($upload['tmp_name']??null)
            && is_uploaded_file($upload['tmp_name']) && ($upload['name']??null)==="CommunityEx-$version.zip"
            && is_int($upload['size']??null) && $upload['size']>0 && $upload['size']<=self::MAX_ZIP,
            'Upload the named CommunityEx release ZIP. Check the PHP upload limit.');
        return self::local($upload['tmp_name'],$version);
    }

    public static function stageLocal(string $path,string $version): array {
        ensure(PHP_SAPI==='cli','Use the local console.',403);
        self::allowed();
        self::version($version);
        return self::local($path,$version);
    }

    private static function local(string $path,string $version): array {
        ensure($path!=='' && !str_contains($path,"\0") && !str_contains($path,'://')
            && !is_link($path) && is_file($path) && is_string($real=@realpath($path)),'Choose a regular local ZIP file.');
        $data=@file_get_contents($real,false,null,0,self::MAX_ZIP+1);
        ensure(is_string($data) && $data!=='' && strlen($data)<=self::MAX_ZIP,'Use a release ZIP up to 16 MiB.');
        $hash=self::pin($version);
        if ($hash===null) {
            $meta=self::github(microtime(true)+8,$version);
            ensure(strlen($data)===$meta['size'],self::INVALID);
            $hash=$meta['sha256'];
        }
        return self::stage($data,$version,$hash);
    }

    private static function root(): string {
        clearstatcache(true);
        $data=realpath(dataDir());
        ensure($data && is_dir($data) && dirname($data)!==$data && !is_link(dataDir()),self::STORAGE,503);
        $root=$data.DIRECTORY_SEPARATOR.'upgrades';
        foreach ([__DIR__.'/public',$_SERVER['DOCUMENT_ROOT']??''] as $public) {
            if ($public==='') continue;
            $public=nativePathKey(realpath($public)?:$public);
            ensure(!str_starts_with(nativePathKey($root),$public)
                && !str_starts_with($public,nativePathKey($root)),self::STORAGE,503);
        }
        if (!is_dir($root)) ensure(@mkdir($root,0700) || is_dir($root),self::STORAGE,503);
        ensure(!is_link($root) && realpath($root)===$root,self::STORAGE,503);
        return $root;
    }

    private static function stage(#[SensitiveParameter] string $data,string $version,string $sha256): array {
        // Verify the exact bytes before giving the archive parser any input.
        ensure(hash_equals($sha256,hash('sha256',$data)),'Release ZIP does not match the trusted digest.');
        ensure(class_exists(ZipArchive::class),'Enable the PHP ZIP extension.');
        $stage=self::root().DIRECTORY_SEPARATOR.'release-'.bin2hex(random_bytes(16));
        ensure(@mkdir($stage,0700),self::STORAGE,503);
        try {
            $snapshot=$stage.DIRECTORY_SEPARATOR.'.verified.zip';
            self::write($snapshot,$data);
            unset($data);
            $zip=new ZipArchive();
            ensure(@$zip->open($snapshot,ZipArchive::RDONLY|ZipArchive::CHECKCONS)===true,self::INVALID);
            try {$files=self::unpack($zip,$stage,$version);}
            finally {$zip->close();}
            ensure(@unlink($snapshot),self::STORAGE,503);
            return compact('stage','files','version','sha256');
        } catch (Throwable $error) {
            self::cleanup($stage);
            throw $error;
        }
    }

    private static function write(string $path,#[SensitiveParameter] string $bytes): void {
        $fp=@fopen($path,'xb');
        ensure($fp,self::STORAGE,503);
        try {
            $st=fstat($fp);
            ensure($st && $st['nlink']===1 && @fwrite($fp,$bytes)===strlen($bytes) && @fflush($fp),self::STORAGE,503);
        } finally {fclose($fp);}
    }

    private static function entry(string $name): void {
        ensure(preg_match('~^(?:\.gitignore|LICENSE|ReleaseFiles\.json|[A-Za-z][A-Za-z0-9_-]{0,79}\.(?:php|sql|css|js|md|svg)|addons/[a-z][a-z0-9-]{1,39}/addon\.(?:json|php))$~D',$name)
            && !preg_match('~(?:^|/)(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|/)~i',$name),'Unsupported release file path.');
    }

    // Extract only the release layout. No archive permissions are applied,
    // symlinks are never created, and no staged script is loaded or executed.
    private static function unpack(ZipArchive $zip,string $stage,string $version): array {
        ensure($zip->numFiles>=4 && $zip->numFiles<=self::MAX_ENTRIES && $zip->getArchiveComment()==='',self::INVALID);
        $total=0;
        $files=$seen=[];
        $manifest=null;
        for ($i=0;$i<$zip->numFiles;$i++) {
            $stat=$zip->statIndex($i);
            $name=$zip->getNameIndex($i,ZipArchive::FL_ENC_RAW);
            ensure($stat && is_string($name) && $stat['name']===$name,self::INVALID);
            self::entry($name);
            $folded=strtolower($name);
            ensure(!isset($seen[$folded]),'Duplicate release file.');
            $seen[$folded]=true;
            $total+=$stat['size'];
            ensure($zip->getExternalAttributesIndex($i,$os,$attr)
                && in_array($os,[ZipArchive::OPSYS_UNIX,ZipArchive::OPSYS_DOS,ZipArchive::OPSYS_WINDOWS_NTFS],true)
                && in_array(($attr>>16)&0170000,[0,0100000],true) && !($attr&0x410)
                && $stat['size']>0 && $stat['size']<=self::MAX_FILE && $total<=self::MAX_TOTAL
                && $stat['comp_size']>0 && $stat['comp_size']<=self::MAX_ZIP && in_array($stat['comp_method'],[0,8],true)
                && ($stat['encryption_method']??-1)===0 && $zip->getCommentIndex($i)==='',self::INVALID);
            $stream=@$zip->getStreamIndex($i);
            ensure(is_resource($stream),self::INVALID);
            try {$bytes=@stream_get_contents($stream,$stat['size']+1);}
            finally {fclose($stream);}
            ensure(is_string($bytes) && strlen($bytes)===$stat['size'] && crc32($bytes)===$stat['crc']
                && mb_check_encoding($bytes,'UTF-8') && !str_contains($bytes,"\0"),self::INVALID);
            if ($name==='ReleaseFiles.json') $manifest=$bytes;
            if ($name==='Database.php')
                ensure(preg_match('/^const VERSION\s*=\s*\x27([0-9.]+)\x27;/m',$bytes,$m) && $m[1]===$version,
                    'The application version does not match the selected release.');
            $parts=explode('/',$name);
            $file=array_pop($parts);
            $dir=$stage;
            foreach ($parts as $part) {
                $dir.=DIRECTORY_SEPARATOR.$part;
                if (!is_dir($dir)) ensure(@mkdir($dir,0700),self::STORAGE,503);
                ensure(!is_link($dir) && realpath($dir)===$dir,self::STORAGE,503);
            }
            self::write($dir.DIRECTORY_SEPARATOR.$file,$bytes);
            $files[$name]=hash('sha256',$bytes);
        }
        ensure(is_string($manifest) && isset($files['Database.php'],$files['Forum.php'],$files['console.php']),self::INVALID);
        ksort($files,SORT_STRING);
        $expected=$files;
        unset($expected['ReleaseFiles.json']);
        $map=json_decode($manifest,true,4);
        // Source paths and digests cannot contain colons. Count map entries
        // before a duplicate JSON property could be silently overwritten.
        ensure(is_array($map) && substr_count($manifest,':')===count($expected),self::INVALID);
        ksort($map,SORT_STRING);
        ensure($map===$expected,'Release file manifest mismatch.');
        return $files;
    }

    public static function cleanup(string $stage): void {
        $base=self::root();
        ensure(dirname($stage)===$base && preg_match('/^release-[a-f0-9]{32}$/D',basename($stage))
            && !is_link($stage) && realpath($stage)===$stage,self::STORAGE,503);
        self::remove($stage,0);
    }

    private static function remove(string $dir,int $depth): void {
        $entries=@scandir($dir);
        ensure($entries!==false,self::STORAGE,503);
        foreach (array_diff($entries,['.','..']) as $name) {
            $path=$dir.DIRECTORY_SEPARATOR.$name;
            ensure(!is_link($path) && realpath($path)===$path,self::STORAGE,503);
            if (is_dir($path)) {
                ensure($depth<2 && ($depth!==0 || $name==='addons'),self::STORAGE,503);
                self::remove($path,$depth+1);
            } else ensure(is_file($path) && @unlink($path),self::STORAGE,503);
        }
        ensure(@rmdir($dir),self::STORAGE,503);
    }
}
