<?php
declare(strict_types=1);

/**
 * An empty installation can run exactly one import at a time. Keep the queue
 * outside the database so SQLite readers can see progress during a rollback
 * rehearsal or the final transaction. Never store session cookies or passwords.
 */
final class ImportJobs {
    private static ?string $active=null;
    private static float $last=0;
    private const UNAVAILABLE='The private import queue is unavailable. Check the data folder permissions.';

    private static function directory(): string {
        $dir=dataDir().'/import-jobs';
        clearstatcache(true);
        ensure(!is_link($dir) && (is_dir($dir) || @mkdir($dir,0700) || is_dir($dir)),self::UNAVAILABLE,503);
        return $dir;
    }

    private static function lock(string $name) {
        $file=self::directory().'/'.$name.'.lock';
        ensure(!is_link($file) && ($fp=@fopen($file,'c+b')),self::UNAVAILABLE,503);
        $stat=fstat($fp);
        ensure($stat && $stat['nlink']===1 && ($stat['mode']&0170000)===0100000,self::UNAVAILABLE,503);
        return $fp;
    }

    // Lock only the short state transition. Never hold this across SQL work.
    private static function state(?callable $update=null): array {
        $lock=self::lock('state');
        try {
            ensure(flock($lock,LOCK_EX),self::UNAVAILABLE,503);
            $file=self::directory().'/current.json';
            $old=[];
            ensure(!is_link($file),self::UNAVAILABLE,503);
            if (file_exists($file)) {
                ensure(is_file($file) && filesize($file)<2097152 && fileinode($file)!==false,self::UNAVAILABLE,503);
                $old=json_decode((string)file_get_contents($file),true,32,JSON_THROW_ON_ERROR);
                ensure(is_array($old),self::UNAVAILABLE,503);
            }
            if (!$update) return $old;
            $next=$update($old);
            if ($next===$old) return $old;
            $next['updated']=time();
            $json=json_encode($next,JSON_THROW_ON_ERROR);
            $tmp=$file.'.'.bin2hex(random_bytes(12));
            $fp=@fopen($tmp,'xb');
            ensure($fp,self::UNAVAILABLE,503);
            try {
                ensure(strlen($json)<2097152 && fwrite($fp,$json)===strlen($json) && fflush($fp),self::UNAVAILABLE,503);
                fclose($fp);
                ensure(@rename($tmp,$file),self::UNAVAILABLE,503);
            } finally {
                if (is_resource($fp)) fclose($fp);
                if (is_file($tmp)) @unlink($tmp);
            }
            return $next;
        } finally {fclose($lock);}
    }

    public static function online(): bool {
        if (!is_file(dataDir().'/import-jobs/worker.lock')) return false;
        $worker=self::lock('worker');
        try {return !flock($worker,LOCK_EX|LOCK_NB);}
        finally {fclose($worker);}
    }

    private static function owner(array $j,int $uid): bool {
        return ($j['uid']??null)===$uid && ($j['version']??0)===(int)($_SESSION['version']??0);
    }

    public static function current(int $uid): array {
        if (!is_file(dataDir().'/import-jobs/current.json')) return [];
        $j=self::state();
        if (!self::owner($j,$uid)) return [];
        if ($j['status']==='review' && $j['review']['expires']<=time()) return [];
        return $j;
    }

    private static function summary(array $j): array {
        if (!$j) return ['status'=>'idle','online'=>self::online()];
        $result=array_intersect_key($j,array_flip(['id','status','stage','started','updated','position','total','error']));
        $result['online']=self::online();
        if ($j['status']==='review') $_SESSION['forum_import']=$j['review'];
        return $result;
    }

    public static function handle(string $action): array {
        $uid=AdminImport::administrator();
        ensure(!Assurance::restricted() && ($_SERVER['REQUEST_METHOD']??'')==='POST' &&
            isset($_SESSION['csrf']) && is_string($_POST['csrf']??null) &&
            hash_equals($_SESSION['csrf'],$_POST['csrf']),'Refresh and sign in to administration again.',403);
        if ($action==='import-job-status') return self::summary(self::current($uid));
        ensure(in_array($action,['import-job-preview','import-job-apply'],true),'Unknown import action.');
        $apply=$action==='import-job-apply';
        $current=self::current($uid);
        ensure(!in_array($current['status']??'',['queued','running'],true),'An import is already in progress.',409);
        if ($apply) {
            ensure(($current['status']??'')==='review','Preview this backup first.',409);
            $_SESSION['forum_import']=$current['review'];
        }
        $request=AdminImport::request($apply?'import-apply':'import-preview');
        $j=self::state(static function(array $old)use($uid,$request,$apply){
            ensure(!in_array($old['status']??'',['queued','running'],true),'An import is already in progress.',409);
            if ($apply) ensure(($old['status']??null)==='review' && self::owner($old,$uid) &&
                hash_equals($old['review']['ticket'],$request['state']['ticket']),'This preview was replaced.',409);
            return ['uid'=>$uid,'version'=>$request['version'],'build'=>VERSION,'id'=>bin2hex(random_bytes(16)),
                'status'=>'queued','stage'=>$apply?'Waiting to import':'Waiting to preview','started'=>time(),'request'=>$request];
        });
        return self::summary($j);
    }

    public static function progress(string $stage,int $position=0,int $total=0): void {
        if (!self::$active || ($position>0 && microtime(true)-self::$last<0.8)) return;
        self::$last=microtime(true);
        self::state(static function(array $j)use($stage,$position,$total){
            ensure($j['id']===self::$active && $j['status']==='running',self::UNAVAILABLE);
            return compact('stage','position','total')+$j;
        });
    }

    private static function finish(array $job,string $status,array $extra=[]): void {
        self::state(static function(array $old)use($job,$status,$extra){
            ensure($old['id']===$job['id'],self::UNAVAILABLE);
            return $extra+['status'=>$status]+array_intersect_key($old,array_flip(['id','uid','version','started']));
        });
    }

    // A null profile means copy from the already approved filesystem root.
    // The browser can never specify a destination or remote credentials.
    public static function remotePlan(array $profiles): array {
        if (!$profiles) return [];
        ensure(PHP_SAPI==='cli' && !Assurance::restricted(),'Media copies require the private import worker.');
        require_once __DIR__.'/MediaTransfer.php';
        ensure(getenv('CX_MEDIA_STAGE'),'Set CX_MEDIA_STAGE on the import worker before copying files.',409);
        $root=nativeRoot((string)getenv('CX_MEDIA_STAGE'),true);
        ensure(!array_diff_key($profiles,STORAGE),'Unknown remote library.');
        $plan=[];
        foreach ($profiles as $kind=>$profile) {
            ensure($profile===null || (is_string($profile) && preg_match('/^[a-z][a-z0-9_-]{0,31}$/D',$profile)),'Invalid remote profile.');
            $stats=MediaTransfer::run($kind,$root,$profile,false);
            $hash=$profile===null?mediaRoot($kind):hash_file('sha256',dataDir().'/media-sources/'.$profile.'.json');
            ensure($hash,'Cannot validate remote profile.');
            $plan[$kind]=['profile'=>$profile,'protocol'=>$stats['source'],'paths'=>$stats['paths'],
                'expected_bytes'=>$stats['expected_bytes'],'unknown_sizes'=>$stats['unknown_sizes'],'unresolved'=>$stats['unresolved'],
                'identity'=>hash('sha256',$root."\0".$profile."\0".$hash)];
        }
        return $plan;
    }

    public static function copyRemote(array $remote): array {
        $result=[];$ready=[];
        foreach ($remote as $kind=>$plan) {
            $result[$kind]=['status'=>'review'];
            try {
                self::progress('Copying '.STORAGE[$kind]);
                ensure(self::remotePlan([$kind=>$plan['profile']])===[$kind=>$plan],'Remote plan changed.');
                if (!$plan['paths']) {$result[$kind]=['status'=>'empty'];continue;}
                $root=nativeRoot((string)getenv('CX_MEDIA_STAGE'),true);
                $space=@disk_free_space($root);
                ensure($space===false || $space>$plan['expected_bytes']+67108864,'Insufficient staging space.');
                $dest=$root.DIRECTORY_SEPARATOR.$kind.'-'.bin2hex(random_bytes(10));
                ensure(mkdir($dest,0700),'Cannot prepare private media staging folder.');
                $stats=MediaTransfer::run($kind,$dest,$plan['profile'],true);
                $result[$kind]['copied']=$stats['results']['copied']??0;
                $result[$kind]['unresolved']=$stats['unresolved'];
                if (!$stats['unresolved'] && $stats['paths']===$plan['paths']) {
                    $ready[$kind]=$dest;
                }
            } catch (Throwable) {
                error_log('Imported media transfer needs operator review. Check storage, profile, limits and connectivity.');
            }
        }
        // The staging parent must remain disjoint from all active libraries
        // until every separate copy has passed destination validation.
        foreach ($ready as $kind=>$dest) {
            try {
                addStorage($kind,$dest);
                $result[$kind]['status']='linked';
            } catch (Throwable) {
                error_log('Staged media is available for manual review in File storage.');
            }
        }
        return $result;
    }

    // The transaction is committed. A slow or disconnected media share must
    // never hold up the completion notice or turn a successful import into a failure.
    private static function complete(array $job,bool $resume=false): void {
        $remote=$job['request']['state']['extras']['remote']??[];
        // Never repeat a partial remote transfer following a worker crash.
        $report=$resume?array_fill_keys(array_keys($remote),['status'=>'review']):self::copyRemote($remote);
        self::finish($job,'complete',['media'=>$report]);
        $uploads=$job['request']['state']['plan']['uploads']??null;
        if (($report['uploads']['status']??'')==='linked') $uploads=chosenRoot('uploads');
        if (!is_string($uploads) || $uploads==='') return;
        try {
            if (chosenRoot('uploads')===$uploads) checkMedia(false,true);
        } catch (Throwable) {
            error_log('Imported avatars could not all be checked. Run php console.php media to retry.');
        }
    }

    // Called by the CLI under the single worker lock. An interrupted import
    // must never be blindly replayed, especially after a successful commit.
    private static function once(): void {
        global $db;
        if (!is_file(self::directory().'/current.json')) return;
        $j=self::state();
        if (!in_array($j['status'],['queued','running'],true)) return;
        $error='Import interrupted. Check the installation and run a new preview.';
        try {
            ensure($j['build']===VERSION && !Assurance::restricted(),self::UNAVAILABLE);
            $db=connect();
            if ($j['status']==='running') {
                $digest=$j['request']['state']['digest']??null;
                if ($j['request']['apply'] && $digest && value('SELECT digest FROM imports LIMIT 1')===$digest) {
                    self::complete($j,true);
                    return;
                }
                self::finish($j,'failed',['error'=>$error]);
                return;
            }
            ensure($j['started']>time()-900,'The pending job expired. Run a new preview.',409);
            self::$active=$j['id'];
            self::state(static fn($old)=>['status'=>'running','stage'=>'Starting']+$old);
            $result=AdminImport::execute($j['request']);
            if ($j['request']['apply']) self::complete($j);
            else self::finish($j,'review',['review'=>$result]);
        } catch(Throwable $e) {
            if ($e instanceof Problem) $error=mb_substr($e->getMessage(),0,240);
            self::finish($j,'failed',['error'=>$error]);
        } finally {
            self::$active=null;
            $db=null;
            gc_collect_cycles();
        }
    }

    public static function worker(bool $watch): void {
        ensure(PHP_SAPI==='cli' && !Assurance::restricted(),'Imports are unavailable.');
        $worker=self::lock('worker');
        try {
            ensure(flock($worker,LOCK_EX|LOCK_NB),'Another import worker is active.');
            $release=__DIR__.'/ReleaseFiles.json';
            $build=is_file($release)?hash_file('sha256',$release):null;
            do {
                clearstatcache(true);
                if (is_file(self::directory().'/stop')) break;
                if (is_file(self::directory().'/current.json') && in_array(self::state()['status']??'', ['queued','running'],true)) {
                    UpgradeEngine::guard();
                    try {
                        // A long-running worker must be restarted when the software changes.
                        if ($build!==null && (!is_file($release) || hash_file('sha256',$release)!==$build)) break;
                        self::once();
                    } finally {UpgradeEngine::releaseWorker();}
                }
                if ($watch) sleep(1);
            } while ($watch);
        } finally {fclose($worker);}
    }
}

