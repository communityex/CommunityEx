<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

// Nothing in a forum backup can provide a remote host, credentials or a
// destination. Only the operator's CLI can select an approved profile.
final class MediaSource {
    private array $options=[];
    private string $prefix;
    private ?CurlHandle $handle=null;
    public readonly string $protocol;

    public static function relative(string $name): bool {
        if ($name==='' || strlen($name)>3072 || !mb_check_encoding($name,'UTF-8') ||
            preg_match('~[\p{C}:\\\\?#<>|*"]|%[0-9a-f]{2}~iu',$name)) return false;
        foreach (explode('/',$name) as $piece) {
            if ($piece==='' || strlen($piece)>255 || $piece[0]==='.' || trim($piece,' .')!==$piece ||
                preg_match('~^(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|$)|\.(?:php\d*|phtml|phar|user\.ini)(?:\.|$)~iD',$piece)) return false;
        }
        return true;
    }

    private static function configFile(string $name): string {
        $data=realpath(dataDir());
        ensure($data && !is_link(dataDir()),'Check the private data directory.');
        $dir=$data.DIRECTORY_SEPARATOR.'media-sources';
        $file=$dir.DIRECTORY_SEPARATOR.$name;
        ensure(!is_link($dir) && realpath($dir)===$dir && !is_link($file) && realpath($file)===$file &&
            is_file($file) && filesize($file)<=65536 && stat($file)['nlink']===1,
            'Check the private media profile or key file.');
        // Windows can deny an ACL probe even when the current process can open the file.
        $probe=@fopen($file,'rb');
        ensure($probe!==false,'Check the private media profile or key file.');
        fclose($probe);
        if (PHP_OS_FAMILY!=='Windows') ensure((fileperms($file)&0077)===0 && (fileperms($dir)&0022)===0,
            'Keep the operator profile and key private (0600), with a non-writable parent for other users.');
        return $file;
    }

    public function __construct(string $profile,bool $apply) {
        ensure(preg_match('/^[a-z][a-z0-9_-]{0,31}$/D',$profile),'Use a short lowercase media profile name.');
        $cfg=json_decode(file_get_contents(self::configFile($profile.'.json')),true,5,JSON_THROW_ON_ERROR);
        ensure(is_array($cfg) && !array_diff(array_keys($cfg),['protocol','host','port','base','username','host_sha256','key','allow_plain_ftp','max_bytes']),
            'Check the media profile fields. Supply secrets outside the JSON profile.');
        ensure(is_string($cfg['protocol']??null),'Choose a media protocol.');
        $this->protocol=$protocol=$cfg['protocol'];
        $ssh=in_array($protocol,['sftp','ssh'],true);
        $plain=$protocol==='ftp';
        $scheme=match($protocol) {
            'sftp','ssh'=>'sftp','ftps-implicit'=>'ftps','ftps','ftp'=>'ftp',
            default=>throw new Problem('Choose sftp, ssh, ftps, ftps-implicit or ftp.')
        };
        ensure(extension_loaded('curl') && in_array($scheme,curl_version()['protocols'],true),'This PHP cURL build lacks the selected protocol.');
        $host=$cfg['host']??'';
        $port=$cfg['port']??($ssh?22:($scheme==='ftps'?990:21));
        $user=$cfg['username']??'';
        $base=$cfg['base']??'';
        ensure(is_string($host) && filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
            && is_int($port) && $port>=1 && $port<=65535 && is_string($user) && $user!=='' && !preg_match('/[\x00-\x1f\x7f]/',$user),
            'Supply a server name or IPv4 address, a numeric port and a username.');
        ensure(is_string($base) && str_starts_with($base,'/') && self::relative(substr($base,1)),
            'Use a dedicated absolute media subdirectory without a trailing slash.');
        ensure(is_int($cfg['max_bytes']??1) && ($cfg['max_bytes']??1)>0,'Choose a positive byte limit.');
        $this->limit=$cfg['max_bytes']??PHP_INT_MAX;
        $escaped=implode('/',array_map('rawurlencode',explode('/',substr($base,1))));
        // FTP paths start in the login directory. An encoded leading slash
        // selects the absolute folder within the account's filesystem.
        $this->prefix=$scheme.'://'.$host.':'.$port.'/'.($ssh?'':'%2F').$escaped.'/';
        $options=[
            CURLOPT_PROTOCOLS_STR=>$scheme,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',
            CURLOPT_NETRC=>CURL_NETRC_IGNORED,CURLOPT_USERNAME=>$user,
            CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_LOW_SPEED_LIMIT=>1,CURLOPT_LOW_SPEED_TIME=>60,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_TRANSFERTEXT=>false,
            CURLOPT_HEADER=>false,CURLOPT_VERBOSE=>false
        ];
        $password=getenv('CX_MEDIA_PASSWORD');
        if ($ssh) {
            ensure(defined('CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256'),'This cURL build cannot verify the SSH host fingerprint.');
            $pin=$cfg['host_sha256']??'';
            ensure(is_string($pin) && preg_match('~^(?:SHA256:)?([A-Za-z0-9+/]{43})=?$~D',$pin,$m)
                && base64_encode((string)base64_decode($m[1].'=',true))===$m[1].'=',
                'Supply the independently verified SHA256 SSH host fingerprint.');
            $options[CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256]=$m[1].'=';
            ensure(is_bool($cfg['key']??false),'Use true or false for key authentication.');
            if ($cfg['key']??false) {
                $options[CURLOPT_SSH_AUTH_TYPES]=CURLSSH_AUTH_PUBLICKEY;
                $options[CURLOPT_SSH_PRIVATE_KEYFILE]=self::configFile($profile.'.key');
                $pass=getenv('CX_MEDIA_KEY_PASSPHRASE');
                if (is_string($pass) && $pass!=='') $options[CURLOPT_KEYPASSWD]=$pass;
            } else $options[CURLOPT_SSH_AUTH_TYPES]=CURLSSH_AUTH_PASSWORD;
        } else {
            ensure(!isset($cfg['key']) && !isset($cfg['host_sha256']),'SSH options require an SFTP profile.');
            ensure(!$plain || ($cfg['allow_plain_ftp']??false)===true,
                'Plain FTP exposes credentials and files. Use FTPS or explicitly opt in on a trusted isolated network.');
            $options[CURLOPT_FTP_SKIP_PASV_IP]=true;
            $options[CURLOPT_USE_SSL]=$plain?CURLUSESSL_NONE:CURLUSESSL_ALL;
            if ($protocol==='ftps') $options[CURLOPT_FTPSSLAUTH]=CURLFTPAUTH_TLS;
        }
        if ($apply && empty($cfg['key'])) {
            ensure(is_string($password) && $password!=='' && !preg_match('/[\r\n]/',$password),'Set CX_MEDIA_PASSWORD in the operator environment.');
            $options[CURLOPT_PASSWORD]=$password;
        }
        if ($apply) {
            $this->handle=curl_init();
            ensure(curl_setopt_array($this->handle,$options),'The requested connection security options are unavailable.');
        }
    }

    public readonly int $limit;
    public function receive(string $name,callable $write): bool {
        ensure($this->handle && self::relative($name),'Unsafe file path or connection not configured.');
        $url=$this->prefix.implode('/',array_map('rawurlencode',explode('/',$name)));
        $c=$this->handle;
        ensure(curl_setopt_array($c,[CURLOPT_URL=>$url,CURLOPT_WRITEFUNCTION=>static fn($curl,$bytes)=>$write($bytes)]),
            'Cannot configure media transfer.');
        if (curl_exec($c)===true) return true;
        $code=curl_errno($c);
        // Some PHP builds omit the names of libcurl's remote access and
        // missing-file constants (9 and 78).
        if (in_array($code,[9,78,CURLE_PARTIAL_FILE,CURLE_WRITE_ERROR],true)) return false;
        // A bad login, connection error or trust failure stops the batch.
        // Do not print curl_error(), URLs, keys or remote diagnostic strings.
        throw new Problem("Remote transfer stopped (cURL $code). Check server, credentials, host verification and connectivity.");
    }
}

final class MediaTransfer {
    private static function target(string $dest): string {
        $path=nativeRoot($dest,true);
        ensureNativeSeparation($path);
        return $path;
    }
    private static function directory(string $root,string $name,bool $create): ?string {
        $parts=explode('/',$name);
        $path=$root;
        $last=array_pop($parts);
        foreach ($parts as $part) {
            $path.=DIRECTORY_SEPARATOR.$part;
            if (is_link($path)) return null;
            if ($create && !is_dir($path) && !@mkdir($path,0700)) return null;
            if (!is_dir($path) || realpath($path)!==$path) return null;
        }
        $file=$path.DIRECTORY_SEPARATOR.$last;
        return is_link($file)?null:$file;
    }
    private static function existing(string $file,int $size,?string $known): string {
        $st=@lstat($file);
        if (!$st || ($st['mode']&0170000)!==0100000 || $st['nlink']!==1 || $st['size']!==$size ||
            $known===null || realpath($file)!==$file) return 'conflict';
        return @hash_file('sha256',$file)===$known?'unchanged':'conflict';
    }

    // Prefer atomic publication. Some private shares and Windows accounts
    // disallow hard links. Use exclusive creation there and verify again.
    // The staging tree stays offline until the operator approves it.
    private static function publish(string $tmp,string $file,int $bytes,string $digest): void {
        ensure(!is_link($file),'Unsafe destination file.');
        if (@link($tmp,$file)) return;
        $in=@fopen($tmp,'rb');
        ensure($in!==false,'Cannot read staged media.');
        $out=null;
        $ok=false;
        try {
            $out=@fopen($file,'xb');
            ensure($out!==false,'Cannot create destination without overwriting. Check permissions and retry.');
            ensure(@stream_copy_to_stream($in,$out)===$bytes && fflush($out) && fsync($out),
                'Write failed. Check free space and permissions.');
            fclose($out);
            ensure(@hash_file('sha256',$file)===$digest,'Destination verification failed.');
            $ok=true;
        } finally {
            fclose($in);
            if (is_resource($out)) fclose($out);
            if (!$ok && $out && !is_link($file) && realpath($file)===$file) @unlink($file);
        }
    }

    // Copy one referenced object to a random sibling before publication.
    private static function copyOne(?MediaSource $remote,?string $root,string $dest,string $name,int $expected,?string $known,string $kind): array {
        $source=$remote?null:self::directory($root,$name,false);
        $in=null;
        if (!$remote) {
            if ($source && !file_exists($source) && ($native=smfStoredName($kind,$name)))
                $source=self::directory($root,$native,false);
            if (!$source || !is_file($source) || realpath($source)!==$source || !($in=@fopen($source,'rb'))) return ['missing',0];
            $stat=fstat($in);
            if (!$stat || $stat['nlink']!==1 || ($stat['mode']&0170000)!==0100000) {fclose($in);return ['unsafe',0];}
        }
        $out=$tmp=null;
        $count=0;$failure=null;
        try {
            if (!$remote && (!$stat['size'] || ($expected && $stat['size']!==$expected))) return ['size mismatch',0];
            $file=self::directory($dest,$name,true);
            if (!$file) return ['unsafe',0];
            if (file_exists($file) && $known && $expected) return [self::existing($file,$expected,$known),0];
            $tmp=dirname($file).DIRECTORY_SEPARATOR.'.cx-transfer-'.bin2hex(random_bytes(16));
            $out=@fopen($tmp,'xb');
            if (!$out) {
                $tmp=null;
                throw new Problem('Cannot create a private temporary file in the destination.');
            }
            $hash=hash_init('sha256');
            $cap=min($expected?:PHP_INT_MAX,$remote?->limit??PHP_INT_MAX);
            // Some archives have no original size. Check free space again
            // for every file and leave room for the database and logs.
            $free=@disk_free_space($dest);
            if ($free!==false) {
                $budget=max(0,(int)$free-67108864);
                ensure($budget>0 && $expected<=$budget,'Not enough free space for the next media file.');
                $cap=min($cap,$budget);
            }
            $write=static function(string $bytes) use(&$count,&$failure,$out,$hash,$cap): int {
                $n=strlen($bytes);
                if ($n>$cap-$count) {$failure='size mismatch';return 0;}
                if (@fwrite($out,$bytes)!==$n) {$failure='write failed';return 0;}
                hash_update($hash,$bytes);
                $count+=$n;
                return $n;
            };
            if ($remote) $complete=$remote->receive($name,$write);
            else {
                while (!feof($in)) {
                    $chunk=@fread($in,1048576);
                    if ($chunk===false || $chunk==='' || !$write($chunk)) break;
                }
                $complete=$stat['size']===$count && feof($in);
            }
            if ($failure==='write failed') throw new Problem('Write failed. Check free space and permissions.');
            if ($failure) return [$failure,0];
            if (!$complete) return ['missing or incomplete',0];
            if ($count===0 || ($expected && $expected!==$count)) return ['size mismatch',0];
            $digest=hash_final($hash);
            if ($known!==null && !hash_equals($known,$digest)) return ['hash mismatch',0];
            ensure(fflush($out) && fsync($out),'Could not flush staged media.');
            fclose($out);$out=null;
            ensure(@hash_file('sha256',$tmp)===$digest,'Local media verification failed.');
            clearstatcache(true,$file);
            if (file_exists($file)) return [self::existing($file,$count,$digest),0];
            self::publish($tmp,$file,$count,$digest);
            return ['copied',$count];
        } finally {
            if (is_resource($in)) fclose($in);
            if (is_resource($out)) fclose($out);
            if ($tmp!==null && is_file($tmp) && !is_link($tmp)) @unlink($tmp);
        }
    }

    public static function run(string $kind,string $dest,?string $profile,bool $apply): array {
        ensure(isset(STORAGE[$kind]),'Choose uploads, downloads or screenshots.');
        $remote=$profile!==null?new MediaSource($profile,$apply):null;
        $source=$remote?null:mediaRoot($kind);
        ensure($remote || ($source && is_dir($source)),'Configure the source library or specify a remote profile.');
        $dest=self::target($dest);
        if ($source) nativeDisjoint($dest,$source);
        $stats=['library'=>$kind,'mode'=>$apply?'copy':'preview','source'=>$remote?->protocol??'local','references'=>0,
            'paths'=>0,'expected_bytes'=>0,'unknown_sizes'=>0,'copied_bytes'=>0,'results'=>[],'unresolved'=>0,'examples'=>[]];
        // A single path may belong to several posts or conversations. Keep all
        // relationships in the database and transfer its bytes at most once.
        $list=query('SELECT relative_path,MIN(file) AS first_file,COUNT(*) AS copies,MAX(expected) AS bytes,
            MIN(NULLIF(expected,0)) AS smallest,MIN(sha256) AS sha,MAX(sha256) AS other_sha
            FROM media WHERE root=? GROUP BY relative_path ORDER BY MIN(file)',[$kind]);
        foreach ($list as $item) {
            $stats['references']+=(int)$item['copies'];$stats['paths']++;
            $bytes=(int)$item['bytes'];
            if ($bytes>0) $stats['expected_bytes']+=$bytes; else $stats['unknown_sizes']++;
            $name=$item['relative_path'];
            if (!MediaSource::relative($name)) $result='unsafe';
            elseif ($bytes<0 || (int)$item['smallest']!==$bytes || $item['sha']!==$item['other_sha'] ||
                ($item['sha']!==null && !preg_match('/^[0-9a-f]{64}$/D',$item['sha']))) $result='conflicting records';
            elseif ($remote && $bytes>$remote->limit) $result='over profile limit';
            elseif (!$apply) $result='planned';
            else {
                [$result,$written]=self::copyOne($remote,$source,$dest,$name,$bytes,$item['sha'],$kind);
                $stats['copied_bytes']+=$written;
            }
            $stats['results'][$result]=1+($stats['results'][$result]??0);
            if (!in_array($result,['copied','unchanged','planned'],true)) {
                $stats['unresolved']++;
                if (count($stats['examples'])<25) $stats['examples'][]=['file'=>(int)$item['first_file'],'reason'=>$result];
            }
        }
        return $stats;
    }
}
