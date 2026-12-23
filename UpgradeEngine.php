<?php
declare(strict_types=1);

/**
 * Only the trusted release verifier may call apply(). No request-supplied
 * filenames, executable paths or command arguments enter the deployment.
 */
final class UpgradeEngine {
    private const LOCK='/.cx-upgrade.lock';
    private const MARKER='/.cx-maintenance';
    private const MANIFEST='ReleaseFiles.json';
    private const INDEX="<?php\ndeclare(strict_types=1);\nrequire dirname(__DIR__).'/Forum.php';\n";
    private static $shared=null;
    private string $data;
    private string $cli;
    private string $id;
    private string $recovery;
    private array $before=[];
    private array $after=[];
    private array $modes=[];
    private array $changed=[];
    private array $directories=[];
    private bool $sqlite=false;
    private bool $migration=false;
    private string $snapshot='';
    private int $dbMode=0600;

    // A sleeping CLI worker must not prevent an operator from upgrading.
    public static function releaseWorker(): void {
        if (PHP_SAPI==='cli' && is_resource(self::$shared)) {
            fclose(self::$shared);
            self::$shared=null;
        }
    }

    private static function root(): string {
        return rtrim(getenv('CX_DATA')?:__DIR__.'/data',"/\\");
    }

    // Called before the first include that can touch the installation. The
    // handle lives until request shutdown. Fresh setup needs no lock file.
    public static function guard(): void {
        $base=self::root();
        if (is_resource(self::$shared)) return;
        $marker=$base.self::MARKER;
        clearstatcache(true);
        if (file_exists($marker) || is_link($marker)) {
            if (PHP_SAPI==='cli' && in_array($GLOBALS['argv'][1]??'',['build','chat-setup','check'],true)
                && preg_match('/^[a-f0-9]{32}$/D',(string)getenv('CX_UPGRADE_CHILD')) && !is_link($marker)
                && hash_equals((string)getenv('CX_UPGRADE_CHILD'),(string)@file_get_contents($marker,false,null,0,33))) return;
            self::offline();
        }
        if (!is_file($base.'/community.sqlite') && !is_file($base.'/database.json')) return;
        $path=$base.self::LOCK;
        if (is_link($path)) self::offline();
        $fp=@fopen($path,'rb');
        if (!$fp) {
            $fp=@fopen($path,'x+b');
            // This file contains no data. Workers and a deployment CLI that
            // use different accounts both need to obtain a shared lock.
            if ($fp) @chmod($path,0644);
            else {
                clearstatcache(true);
                if (!file_exists($path)) return; // Read-only installation.
                $fp=@fopen($path,'rb');
            }
        }
        if (!$fp || !@flock($fp,LOCK_SH|LOCK_NB)) self::offline();
        clearstatcache(true);
        if (file_exists($marker) || is_link($marker)) self::offline();
        self::$shared=$fp;
    }

    private static function offline(): never {
        if (PHP_SAPI==='cli') {
            fwrite(STDERR,"CommunityEx upgrade in progress. Check the private recovery directory.\n");
            exit(1);
        }
        http_response_code(503);
        header('Cache-Control: private, no-store');
        header('Retry-After: 60');
        header('Content-Type: text/plain; charset=UTF-8');
        exit('This community is undergoing maintenance. Please try again shortly.');
    }

    private static function need(mixed $condition,string $message): void {
        if (!$condition) throw new RuntimeException($message);
    }

    private static function path(string $path): string {
        return PHP_OS_FAMILY==='Windows'?strtolower(str_replace('\\','/',$path)):$path;
    }

    private static function directory(string $path): string {
        clearstatcache(true);
        $real=@realpath($path);
        self::need($real && is_dir($path) && !is_link($path) && self::path($path)===self::path($real),
            'Use real, absolute upgrade directories without links.');
        return $real;
    }

    private static function regular(string $path,?string $digest=null): string {
        clearstatcache(true);
        $stat=@lstat($path);
        self::need($stat && ($stat['mode']&0170000)===0100000 && $stat['nlink']===1 && !is_link($path)
            && self::path((string)@realpath($path))===self::path($path),'A release file is missing, linked or unavailable.');
        $actual=@hash_file('sha256',$path);
        self::need($actual && ($digest===null || hash_equals($digest,$actual)),
            'A managed file changed. Review local edits before upgrading.');
        return $actual;
    }

    private static function manifest(string $base): array {
        $path=$base.'/'.self::MANIFEST;
        $digest=self::regular($path);
        self::need(filesize($path)<=1048576,'Invalid release manifest size.');
        $map=json_decode((string)@file_get_contents($path),true,8);
        self::need(is_array($map) && isset($map['Database.php'],$map['Forum.php'],$map['console.php'],$map['UpgradeEngine.php'])
            && count($map)<=4096,'The release needs a complete file manifest.');
        $seen=[strtolower(self::MANIFEST)=>true];
        foreach ($map as $name=>$hash) {
            self::need(is_string($name) && !isset($seen[strtolower($name)])
                && preg_match('~^(?:\.gitignore|LICENSE|[a-zA-Z0-9_-]{1,100}\.(?:php|md|css|js|svg|sql|txt)|addons/[a-z][a-z0-9-]{0,63}/addon\.(?:json|php))$~D',$name)
                && !preg_match('~(?:^|/)(?:con|prn|aux|nul|com\d|lpt\d)(?:\.|/)~i',$name)
                && is_string($hash) && preg_match('/^[a-f0-9]{64}$/D',$hash),'Unexpected release file entry.');
            $seen[strtolower($name)]=true;
            self::regular($base.'/'.$name,$hash);
        }
        $map[self::MANIFEST]=$digest;
        ksort($map);
        return $map;
    }

    private static function version(string $root): string {
        self::need(preg_match("/^const VERSION\s*=\s*'([0-9]+\.[0-9]+\.[0-9]+)';/m",
            (string)@file_get_contents($root.'/Database.php'),$match),'Cannot identify this CommunityEx version.');
        return $match[1];
    }

    // Temporary files are created beside the destination, even when CX_DATA
    // lives on a different volume. Only a verified file is ever renamed.
    private static function replace(string $source,string $target,string $hash,int $mode,?string $expected=null): void {
        self::directory(dirname($target));
        self::regular($source,$hash);
        $temp=dirname($target).'/.cx-'.bin2hex(random_bytes(16)).'.tmp';
        $out=@fopen($temp,'xb');
        self::need($out,'Cannot write the release. Run the upgrade CLI under the site owner account.');
        $in=null;
        try {
            $in=@fopen($source,'rb');
            self::need($in && stream_copy_to_stream($in,$out)===filesize($source) && fflush($out) && fsync($out),
                'Cannot complete a recovery or deployment copy.');
            fclose($out);
            self::regular($temp,$hash);
            self::need(@chmod($temp,$mode),'Cannot set release file permissions.');
            if ($expected===null) self::need(!file_exists($target) && !is_link($target),'A local file conflicts with the release.');
            else self::regular($target,$expected);
            self::need(@rename($temp,$target),'Cannot replace a release file. Check ownership and file locks.');
        } finally {
            if (is_resource($in)) fclose($in);
            if (is_resource($out)) fclose($out);
            if (is_file($temp) && !is_link($temp)) @unlink($temp);
        }
    }

    private function copyTree(string $source,string $to,array $map): void {
        self::need(@mkdir($to,0700),'Cannot create a recovery directory.');
        foreach ($map as $name=>$hash) {
            $dir=dirname($to.'/'.$name);
            if (!is_dir($dir)) self::need(@mkdir($dir,0700,true),'Cannot prepare the recovery tree.');
            if ($to===$this->recovery.'/release') {
                // A disposable working copy is never served. Its exact bytes
                // are checked again before use and after the public build.
                self::need(@copy($source.'/'.$name,$to.'/'.$name),'Cannot prepare the release.');
                self::regular($to.'/'.$name,$hash);
            } else self::replace($source.'/'.$name,$to.'/'.$name,$hash,0600);
        }
    }

    private function command(string $root,string $operation): string {
        $env=['CX_DATA'=>$this->data,'CX_UPGRADE_CHILD'=>$this->id,'CX_ADDONS_OFF'=>'1'];
        foreach (['SystemRoot','WINDIR','PATH','TMP','TEMP','TMPDIR','PHPRC','PHP_INI_SCAN_DIR','HOME'] as $key) {
            if (getenv($key)!==false) $env[$key]=getenv($key);
        }
        $args=[$this->cli,'-d','opcache.enable_cli=0','-d','zend.exception_ignore_args=1','-d','display_errors=1',
            '-d','log_errors=0',$root.'/console.php',$operation];
        $proc=@proc_open($args,[0=>['pipe','r'],1=>['pipe','w'],2=>['redirect',1]],$pipes,__DIR__,$env,['bypass_shell'=>true]);
        self::need(is_resource($proc),'Cannot start PHP CLI. Check CX_PHP_CLI.');
        fclose($pipes[0]);
        $text=stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status=proc_close($proc);
        self::need(!$status && is_string($text) && !preg_match('/\b(?:Warning|Deprecated|Notice|Fatal|Parse error)\b/i',$text)
            && ($operation!=='check' || str_contains($text,'Integrity OK')),
            'The release console failed during '.$operation.'. Check extensions, permissions and database health.');
        return $text;
    }

    private static function schema(string $root): int {
        self::need(preg_match('/^const DATABASE_SCHEMA_VERSION\s*=\s*([1-9][0-9]{0,6});/m',
            (string)@file_get_contents($root.'/Database.php'),$match),'Cannot read the release schema version.');
        return (int)$match[1];
    }

    private function snapshot(): array {
        $file=$this->data.'/community.sqlite';
        $config=$this->data.'/database.json';
        $this->sqlite=is_file($file);
        self::need(!is_link($file) && !is_link($config) && $this->sqlite!==is_file($config),'Select one installed database.');
        if ($this->sqlite) {
            $this->dbMode=fileperms($file)&0777;
            self::need(@lstat($file)['nlink']===1,'The SQLite database cannot be a linked file.');
            $db=new PDO('sqlite:'.$file);
            $db->exec('PRAGMA trusted_schema=OFF');
            $version=(int)$db->query('PRAGMA user_version')->fetchColumn();
            self::need($version>=1 && $version<=self::schema(__DIR__),'Unsupported SQLite schema. Check UPGRADE.md.');
            $backup=$this->recovery.'/before.sqlite';
            $db->prepare('VACUUM INTO ?')->execute([$backup]);
            $this->snapshot=self::regular($backup);
            $copy=new PDO('sqlite:'.$backup);
            $copy->exec('PRAGMA trusted_schema=OFF;PRAGMA query_only=ON');
            self::need($copy->query('PRAGMA integrity_check')->fetchColumn()==='ok'
                && (int)$copy->query('PRAGMA user_version')->fetchColumn()===$version
                && !$copy->query('PRAGMA foreign_key_check')->fetch(),'Cannot verify the SQLite backup.');
        } else {
            $db=DatabaseConfig::open($this->data);
            $version=(int)$db->query('SELECT schema_version FROM cx_install WHERE id=1')->fetchColumn();
            self::need($version===self::schema(__DIR__),'Unsupported server schema. Check UPGRADE.md.');
        }
        return ['schema'=>$version,'engine'=>$db->getAttribute(PDO::ATTR_DRIVER_NAME),'counts'=>self::counts($db),
            'sqlite_sha256'=>$this->snapshot];
    }

    private static function counts(PDO $db): array {
        $counts=[];
        foreach (['users','boards','topics','posts','files','messages','reactions'] as $table)
            $counts[$table]=(int)$db->query('SELECT count(*) FROM '.$table)->fetchColumn();
        return $counts;
    }

    private function restoreSqlite(): void {
        $file=$this->data.'/community.sqlite';
        // A WAL and its database must never be separated. If another process
        // still owns any journal, leave recovery to the operator.
        self::regular($file);
        $db=new PDO('sqlite:'.$file);
        self::need((int)$db->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchColumn()===0,'SQLite checkpoint is busy.');
        $db=null;
        clearstatcache(true);
        foreach (['-wal','-shm','-journal'] as $suffix) self::need(!file_exists($file.$suffix) && !is_link($file.$suffix),
            'SQLite sidecars remain. Restore the snapshot offline.');
        self::replace($this->recovery.'/before.sqlite',$file,$this->snapshot,$this->dbMode,self::regular($file));
        self::regular($file,$this->snapshot);
    }

    private function plan(string $stage,string $version,array $files): void {
        $this->before=self::manifest(__DIR__);
        $this->after=self::manifest($stage);
        ksort($files);
        self::need($files===$this->after,'The staged release no longer matches the verified package.');
        $current=self::version(__DIR__);
        self::need(self::version($stage)===$version && version_compare($version,$current,'>')
            && (!defined('VERSION') || VERSION===$current),'Only a newer, matching release can be applied.');
        $next=$this->recovery.'/release';
        $this->copyTree($stage,$next,$this->after);
        foreach ($this->after as $name=>$hash) {
            if (str_ends_with($name,'.php')) token_get_all(file_get_contents($next.'/'.$name),TOKEN_PARSE);
        }
        $this->command($next,'build');
        self::directory(__DIR__.'/public');
        self::directory($next.'/public');
        $index=hash('sha256',self::INDEX);
        $this->before['public/index.php']=$index;
        $assets=['public/index.php'=>$index];
        foreach ($this->before as $name=>$hash) {
            if (preg_match('/^[a-zA-Z0-9_-]+\.(?:css|js|svg)$/D',$name) && is_file(__DIR__.'/public/'.$name))
                $this->before['public/'.$name]=$hash;
        }
        foreach (new FilesystemIterator($next.'/public') as $entry) {
            $name=$entry->getFilename();
            if ($name==='index.php') continue;
            self::need(isset($this->after[$name]) && preg_match('/^[a-zA-Z0-9_-]+\.(?:css|js|svg)$/D',$name),
                'Unexpected public build output.');
            $assets['public/'.$name]=$this->after[$name];
        }
        foreach ($assets as $name=>$hash) self::regular($next.'/'.$name,$hash);
        $this->after+=$assets;
        $packages=[];
        foreach ($this->before as $name=>$hash) {
            $target=__DIR__.'/'.$name;
            self::regular($target,$hash);
            $this->modes[$name]=fileperms($target)&0777;
            if (str_starts_with($name,'addons/')) $packages[dirname($name)]=true;
        }
        foreach (array_diff_key($this->after,$this->before) as $name=>$hash) {
            $target=__DIR__.'/'.$name;
            self::need(!is_link($target) && !file_exists($target),'A new file conflicts with a local customization.');
            if (str_starts_with($name,'addons/') && !isset($packages[dirname($name)]))
                self::need(!file_exists(dirname($target)) && !is_link(dirname($target)),
                    'A bundled add-on conflicts with a local package.');
        }
        $this->copyTree(__DIR__,$this->recovery.'/source',$this->before);
        $target=self::schema($next);
        self::need($target>=self::schema(__DIR__),'A release cannot downgrade the installed schema.');
        $db=$this->snapshot();
        $plan=json_encode(['from'=>$current,'to'=>$version,'old'=>$this->before,'new'=>$this->after,
            'permissions'=>$this->modes,'database'=>$db,'target_schema'=>$target],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
        self::need(@file_put_contents($this->recovery.'/plan.json',$plan,LOCK_EX)===strlen($plan),'Cannot record the recovery plan.');
        // Recheck the private build before replacing any live files. The
        // incoming staging directory stays read-only throughout.
        foreach ($this->after as $name=>$hash) self::regular($next.'/'.$name,$hash);
        foreach ($this->before as $name=>$hash) self::regular(__DIR__.'/'.$name,$hash);
        $this->publish();
        $this->migration=true;
        $this->command(__DIR__,'chat-setup');
        // The new release owns the new schema. Loading a newer server schema
        // through this process's older DatabaseConfig could reject a valid upgrade.
        $report=$this->command(__DIR__,'check');
        foreach ($db['counts'] as $table=>$count)
            self::need(preg_match('/^'.$table.': ([0-9]+)\r?$/m',$report,$match) && (int)$match[1]===$count,
                'Core record counts differ after upgrade.');
        if ($this->sqlite) {
            $connection=new PDO('sqlite:'.$this->data.'/community.sqlite');
            self::need((int)$connection->query('PRAGMA user_version')->fetchColumn()===$target,'The target SQLite schema was not reached.');
        }
        foreach ($this->after as $name=>$hash) self::regular(__DIR__.'/'.$name,$hash);
    }

    private function publish(): void {
        foreach ($this->after+$this->before as $name=>$_) {
            $old=$this->before[$name]??null;
            $new=$this->after[$name]??null;
            if ($old===$new) continue;
            $path=__DIR__.'/'.$name;
            if (str_starts_with($name,'addons/')) {
                foreach ([__DIR__.'/addons',dirname($path)] as $dir) {
                    if (!is_dir($dir)) {
                        self::need(!is_link($dir) && @mkdir($dir,0755),'Cannot prepare the bundled add-on.');
                        $this->directories[]=$dir;
                        self::need(@chmod($dir,0755),'Cannot set directory permissions.');
                    }
                    self::directory($dir);
                }
            }
            if ($new===null) {
                self::regular($path,$old);
                self::need(@unlink($path),'Cannot retire an obsolete release file.');
            } else {
                self::replace($this->recovery.'/release/'.$name,$path,$new,$this->modes[$name]??0644,$old);
            }
            $this->changed[]=$name;
            self::invalidate($path);
        }
    }

    private static function invalidate(string $path): void {
        if (str_ends_with($path,'.php') && function_exists('opcache_invalidate') && function_exists('opcache_is_script_cached')
            && @opcache_is_script_cached($path)) self::need(@opcache_invalidate($path,true),'Reload PHP workers before reopening.');
    }

    private function rollback(): bool {
        $clean=true;
        if ($this->migration) {
            if (!$this->sqlite) $clean=false;
            else try {$this->restoreSqlite();} catch (Throwable) {$clean=false;}
        }
        foreach (array_reverse($this->changed) as $name) {
            try {
                $path=__DIR__.'/'.$name;
                $new=$this->after[$name]??null;
                if (isset($this->before[$name])) {
                    self::replace($this->recovery.'/source/'.$name,$path,$this->before[$name],$this->modes[$name],$new);
                    self::regular($path,$this->before[$name]);
                } else {
                    self::regular($path,$new);
                    self::need(@unlink($path),'Cannot remove an incomplete release file.');
                }
                self::invalidate($path);
            } catch (Throwable) {$clean=false;}
        }
        foreach (array_reverse($this->directories) as $dir) if (!@rmdir($dir)) $clean=false;
        return $clean;
    }

    // A fresh source directory still shares the original site's data. Both
    // upgrade methods must exclude requests and workers using that same data.
    private static function exclusiveLock(string $data) {
        $lockPath=$data.self::LOCK;
        $marker=$data.self::MARKER;
        self::need(!is_link($lockPath) && !is_link($marker) && !file_exists($marker),'An upgrade requires recovery. Check the private maintenance marker.');
        if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
        if (is_resource(self::$shared)) {fclose(self::$shared);self::$shared=null;}
        $lock=@fopen($lockPath,'c+b');
        self::need($lock && @flock($lock,LOCK_EX|LOCK_NB),'Close active requests and jobs. Retry as the site owner.');
        clearstatcache(true);
        self::need(!file_exists($marker) && !is_link($marker) && !is_link($lockPath) && fstat($lock)['nlink']===1,
            'Check maintenance and upgrade lock files.');
        return $lock;
    }

    /** Hold the exclusive lock to CLI shutdown, including the final checks. */
    public static function prepareExisting(): void {
        self::need(PHP_SAPI==='cli','Use the upgrade console.');
        $data=self::directory(self::root());
        self::$shared=self::exclusiveLock($data);
        $file=$data.'/community.sqlite';
        $config=$data.'/database.json';
        self::need(!is_link($file) && !is_link($config) && file_exists($file)!==file_exists($config),
            'Select one installed database in CX_DATA.');
        $path=file_exists($file)?$file:$config;
        self::need(is_file($path) && @lstat($path)['nlink']===1,'Check the existing database file or configuration.');
        require_once __DIR__.'/InstallRequirements.php';
        $problem=InstallRequirements::problem(DatabaseConfig::driver());
        self::need($problem==='',$problem);
    }

    /** Apply one already authenticated stage under this site's private directory. */
    public static function apply(string $stage,string $version,array $files,bool $backupConfirmed): array {
        self::need($backupConfirmed,'Back up and verify the database, application, configuration and uploads first.');
        self::need(function_exists('proc_open'),'Use the PHP CLI with proc_open enabled for this upgrade.');
        $self=new self();
        $self->data=self::directory(self::root());
        $root=self::directory(__DIR__);
        $public=self::directory(__DIR__.'/public');
        self::need($self->data!==$root && !str_starts_with(self::path($self->data.'/'),self::path($public.'/'))
            && !str_starts_with(self::path($self->data.'/'),self::path($root.'/addons/')),
            'Choose a private data directory outside public and add-ons.');
        $upgrades=self::directory($self->data.'/upgrades');
        $stage=self::directory($stage);
        self::need(dirname($stage)===$upgrades && preg_match('/^release-[a-f0-9]{32}$/D',basename($stage)),'Invalid staged release directory.');
        $binary=in_array(PHP_SAPI,['cli','cli-server'],true)?PHP_BINARY:(string)getenv('CX_PHP_CLI');
        $cli=$binary!==''?@realpath($binary):false;
        self::need($cli && is_file($cli) && is_executable($cli) && preg_match('~^(?:/|[A-Za-z]:[\\\\/])~',$binary),
            'Set CX_PHP_CLI to the absolute PHP CLI executable or use the upgrade console.');
        $self->cli=$cli;
        $self->id=bin2hex(random_bytes(16));
        $self->recovery=$upgrades.'/recovery-'.$self->id;
        $marker=$self->data.self::MARKER;
        $lock=self::exclusiveLock($self->data);
        $mask=umask(0077);
        try {
            self::need(@mkdir($self->recovery,0700),'Cannot prepare a private recovery directory.');
            $fp=@fopen($marker,'xb');
            self::need($fp,'Cannot enter maintenance.');
            $ok=fwrite($fp,$self->id)===32 && fsync($fp);
            fclose($fp);
            self::need($ok,'Check the private maintenance marker.');
            try {
                if (function_exists('set_time_limit')) @set_time_limit(0);
                ignore_user_abort(true);
                $self->plan($stage,$version,$files);
            } catch (Throwable $error) {
                $message=get_class($error)===RuntimeException::class?$error->getMessage():'Release validation or database preparation failed.';
                if (!$self->rollback() || !@unlink($marker)) throw new RuntimeException(
                    $message.' Maintenance remains active. Verify or restore the database and application from recovery-'.$self->id.'.');
                throw new RuntimeException($message.' The upgrade was cancelled. Check recovery-'.$self->id.'.');
            }
            self::need(@unlink($marker),'Release applied. Check the private maintenance marker before reopening.');
            return ['version'=>$version,'recovery'=>$self->id,'files'=>count($files)];
        } finally {
            umask($mask);
            fclose($lock);
        }
    }
}
