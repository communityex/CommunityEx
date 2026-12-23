<?php
declare(strict_types=1);

/** Site-wide jobs. Requests can wake the scheduler, never choose the work or its inputs. */
final class ScheduledTasks {
    private const JOBS=[
        'drop'=>['Spamhaus DROP',86400,'Daily','Refresh the IPv4 and IPv6 lists when registration screening is enabled.'],
        'uploads'=>['Temporary uploads',3600,'Hourly','Remove abandoned upload parts older than 30 minutes. Completed attachments are untouched.'],
        'rss'=>['RSS imports',300,'Every 5 minutes','Checks approved subscriptions. Due feeds can publish topics.'],
        'mail'=>['Notification email',300,'Every 5 minutes','Process opted-in updates and confirmation requests using your configured mail transport.']
    ];
    private const METHODS=['cron'=>'Cron job','visit'=>'Web visits','both'=>'Web visits and cron'];
    private const MODES=['off'=>'Off','shared'=>'Use shared method']+self::METHODS;
    private static ?string $running=null;

    public static function executing(string $job): bool {
        return self::$running===$job;
    }
    private static function marker(string $key): bool {
        $path=dataDir().'/'.$key;
        return is_file($path) || is_link($path) || file_exists($path);
    }
    private static function localOnly(): bool {
        return self::marker('tasks-local-only') || getenv('CX_TASKS_LOCAL_ONLY')==='1';
    }
    private static function cronOnly(): bool {
        return Assurance::restricted() || self::marker('tasks-cron-only') || getenv('CX_TASKS_CRON_ONLY')==='1';
    }
    /** Preserve overrides when the administrator changes the shared method. */
    private static function schedules(): array {
        $saved=json_decode(setting('task_modes','{}'),true,4);
        $method=$saved['method']??'';
        $valid=is_string($method) && isset(self::METHODS[$method]);
        $modes=[];
        foreach (self::JOBS as $job=>$_) {
            $mode=$saved[$job]??'off';
            if ($mode==='shared' && !$valid) $mode='off';
            $modes[$job]=is_string($mode) && isset(self::MODES[$mode])?$mode:'off';
        }
        return [$valid?$method:'cron',$modes];
    }
    private static function read(): array {
        $path=dataDir().'/tasks-state.json';
        if (!file_exists($path) && !is_link($path)) return [];
        ensure(!is_link($path) && is_file($path),'Invalid task state.');
        $raw=@file_get_contents($path,false,null,0,8193);
        ensure(is_string($raw) && strlen($raw)<=8192,'Cannot read task state.');
        $data=json_decode($raw,true,5,JSON_THROW_ON_ERROR);
        ensure(is_array($data),'Invalid task state.');
        foreach ($data as $key=>$row) {
            ensure(isset(self::JOBS[$key]) && is_array($row) && is_int($row['next']??null)
                && is_int($row['at']??null) && is_int($row['success']??null)
                && in_array($row['status']??null,['started','done','failed','recent','paused'],true)
                && in_array($row['via']??null,['visit','cron'],true),'Invalid task state.');
        }
        return $data;
    }
    // Readers never wait for a download or see a partial record.
    private static function write(array $state): void {
        $path=dataDir().'/tasks-state.json';
        $temp=$path.'.'.bin2hex(random_bytes(12)).'.tmp';
        $raw=json_encode($state,JSON_THROW_ON_ERROR);
        $out=@fopen($temp,'xb');
        ensure($out!==false,'Cannot create task state.');
        try {
            try {
                ensure(@chmod($temp,0600) && fwrite($out,$raw)===strlen($raw) && fflush($out) && fsync($out),'Cannot store task state.');
            } finally {fclose($out);}
            ensure(!is_link($path) && @rename($temp,$path),'Cannot publish task state.');
        } finally {if (file_exists($temp)) @unlink($temp);}
    }
    private static function due(string $via,array $state): array {
        if (!Assurance::validProfile() || ($via==='visit' && self::cronOnly()) || setting('maintenance')==='1') return [];
        if (self::localOnly()) {
            // The operator supplies a validated local inbox. This never turns
            // filtering on and never grants the site a network connection.
            $path=dataDir().'/signup-drop.incoming';
            return ($state['drop']['next']??0)<=time() && is_file($path) && !is_link($path)?['drop']:[];
        }
        $due=[];
        [$method,$modes]=self::schedules();
        foreach ($modes as $job=>$mode) {
            if ($mode==='shared') $mode=$method;
            if (($mode!==$via && $mode!=='both') || ($state[$job]['next']??0)>time()) continue;
            if ($job==='drop' && setting('abuse_drop')!=='on') continue;
            if (in_array($job,['rss','mail'],true) && Assurance::restricted()) continue;
            $due[]=$job;
        }
        // A busy feed or mail queue must not starve other jobs on quiet sites.
        usort($due,static fn($a,$b)=>($state[$a]['at']??0)<=>($state[$b]['at']??0));
        return $due;
    }
    public static function hint(string $route): void {
        if (($_SERVER['REQUEST_METHOD']??'')!=='GET' || !in_array($route,['home','homepage','board','topic','activity','members','member','downloads'],true)) return;
        try {
            if (setting('task_modes')==='' && !self::localOnly()) return;
            if (!self::due('visit',self::read())) return;
            $_SESSION['task_ticket']??=bin2hex(random_bytes(24));
            echo '<meta name="cx-tasks" content="'.esc($_SESSION['task_ticket']).'" data-csrf="'.esc($_SESSION['csrf']).'">';
        } catch (Throwable) { /* A damaged schedule must not interrupt browsing. */ }
    }
    public static function visit(): never {
        ensure(isset($_SESSION['task_ticket']) && is_string($_POST['ticket']??null)
            && hash_equals($_SESSION['task_ticket'],$_POST['ticket']) && !$_FILES
            && !array_diff(array_keys($_POST),['action','csrf','ticket']),'Invalid task request.',403);
        unset($_SESSION['task_ticket']);
        session_write_close();
        // Scheduled work has no browsing user's authority or request inputs.
        $_POST=$_GET=$_FILES=$_REQUEST=$_SESSION=$_COOKIE=[];
        $GLOBALS['me']=null;
        $GLOBALS['staff']=$GLOBALS['admin']=false;
        ignore_user_abort(true);
        try { self::run('visit'); }
        catch (Throwable) {error_log('CommunityEx scheduled tasks unavailable. Check private storage.');}
        ob_clean();
        http_response_code(204);
        exit;
    }
    public static function run(string $via): array {
        global $db;
        ensure($via===(PHP_SAPI==='cli'?'cron':'visit') && !$db->inTransaction(),'Invalid task context.',403);
        $path=dataDir().'/tasks.lock';
        ensure(!is_link($path) && (!file_exists($path) || is_file($path)) && ($lock=@fopen($path,'c+b')),'Cannot open task lock.');
        $summary=['status'=>'idle','jobs'=>[]];
        try {
            if (!flock($lock,LOCK_EX|LOCK_NB)) return ['status'=>'busy','jobs'=>[]];
            $state=self::read();
            foreach (self::due($via,$state) as $job) {
                if (!in_array($job,self::due($via,$state),true)) continue;
                $local=self::localOnly();
                $interval=$local?900:self::JOBS[$job][1];
                $retry=$job==='drop' && !$local?3600:min(300,$interval);
                $now=time();
                // Commit the attempt first. Even a killed worker leaves a cooldown.
                $state[$job]=['at'=>$now,'via'=>$via,'status'=>'started','success'=>$state[$job]['success']??0,'next'=>$now+$retry];
                self::write($state);
                self::$running=$job;
                try {
                    $result=self::perform($job,$local);
                    $status=($result['failed']??0)?'failed':((!empty($result['paused']) || ($result['status']??'')==='disabled')?'paused':'done');
                    if (($result['status']??'')==='recent') {
                        $status='recent';
                        $interval=max(60,(int)$result['retry_after']);
                    }
                } catch (Throwable) {
                    $status='failed';
                } finally {self::$running=null;}
                $state[$job]['status']=$status;
                $state[$job]['next']=time()+($status==='failed'?$retry:$interval);
                if ($status==='done') $state[$job]['success']=time();
                self::write($state);
                $summary['jobs'][$job]=$status;
                if ($via==='visit') break;
            }
            if ($summary['jobs']) $summary['status']=in_array('failed',$summary['jobs'],true)?'failed':'complete';
            return $summary;
        } finally {fclose($lock);}
    }
    private static function perform(string $job,bool $local): array {
        if ($local) {
            ensure($job==='drop','Only local feeds are permitted.');
            require_once __DIR__.'/SignupNetworks.php';
            return SignupNetworks::adopt();
        }
        switch ($job) {
            case 'drop':
                require_once __DIR__.'/SignupNetworks.php';
                return SignupNetworks::refresh();
            case 'uploads':
                require_once __DIR__.'/UploadChunks.php';
                UploadChunks::purge();
                return [];
            case 'rss':
                require_once __DIR__.'/RssSchedules.php';
                return rssRefresh();
            case 'mail':
                require_once __DIR__.'/NotificationMail.php';
                return processNotificationMail();
        }
        throw new Problem('Invalid scheduled task.');
    }
    public static function save(): string {
        global $admin;
        ensure($admin && !self::localOnly(),'Administrator access required or schedules managed by host.',403);
        $cron=self::cronOnly();
        $method=field('task_method',5);
        ensure(isset(self::METHODS[$method]) && (!$cron || $method==='cron'),'Choose an available method.');
        $modes=['method'=>$method];
        foreach (self::JOBS as $key=>$_) {
            $mode=field('task_'.$key,6);
            ensure(isset(self::MODES[$mode]) && (!$cron || in_array($mode,['off','shared','cron'],true)),'Choose an available schedule.');
            $modes[$key]=$mode;
        }
        $encoded=json_encode($modes,JSON_THROW_ON_ERROR);
        configure('task_modes',$encoded);
        audit(member(),'Scheduled tasks '.$encoded);
        $_SESSION['notice']='Task schedules saved.';
        return '?p=tasks';
    }
    private static function stamp(int $at): string {
        return $at?gmdate('Y-m-d H:i',$at).' UTC':'Never';
    }
    public static function page(): void {
        global $admin;
        ensure($admin,'Administrator access required.',403);
        titleBar('Scheduled tasks','<a class="btn soft" href="?p=setup-guides#setup-operations">Setup guides</a>');
        try {$state=self::read();}
        catch (Throwable) {echo '<p role="alert">Task history is unreadable. Pause workers and check tasks-state.json in private storage.</p>'; $state=[];}
        [$method,$modes]=self::schedules();
        $local=self::localOnly();
        $cron=self::cronOnly();
        $methods=$cron?['cron'=>self::METHODS['cron']]:self::METHODS;
        $choices=['off'=>self::MODES['off'],'shared'=>self::MODES['shared']]+$methods;
        if (!$local) echo form('save-tasks');
        echo '<section class="card pad stack">';
        if ($local) echo '<h2>Managed by the host</h2><p>'.($cron?'Cron checks':'Web visits and cron check').' the local Spamhaus inbox for a newer copy every 15 minutes. No internet requests are made.</p>';
        else {
            echo '<label>Run tasks using<select name="task_method">'.options($methods,$cron?'cron':$method).'</select></label>';
            echo '<p>Choose <strong>Use shared method</strong> for each task you want to run this way. Off keeps a task disabled. A specific method overrides the shared choice.</p>';
            echo $cron?'<p>Server policy requires cron. Visit-only tasks are paused and shown as Off. Saving keeps them off.</p>':'<p>Web visits run one due task after a page loads. Cron also works when nobody visits. Both methods share the same schedule.</p>';
            echo '<details><summary>Set up a cron job</summary><p>Run <code>php console.php tasks</code> every five minutes as the forum service account. Use the same private data directory as the website. Replace the example paths with absolute paths on your server.</p>';
            echo '<pre><code>*/5 * * * * CX_DATA=/srv/forum-data /usr/bin/php /srv/forum/console.php tasks</code></pre><p>Saving here does not install a server job. Remove separate schedules for the same tasks.</p></details>';
            echo '<p>RSS can publish topics and email can contact subscribed members. Check your source settings and mail transport before enabling them.</p>';
        }
        echo '<p><a href="?p=guard">Registration &amp; spam</a> · <a href="?p=rss-import">Import RSS</a> · <a href="?p=email">Email settings</a></p></section>';
        foreach (self::JOBS as $key=>[$label,,$frequency,$hint]) {
            if ($local && $key!=='drop') continue;
            $row=$state[$key]??null;
            echo '<section class="card pad stack"><h2>'.esc($label).'</h2>';
            if (!$local) {
                $mode=$modes[$key];
                if ($cron && ($mode==='visit' || ($mode==='shared' && $method==='visit'))) $mode='off';
                if ($cron && $mode==='both') $mode='cron';
                echo '<label>'.esc($frequency).'<select aria-label="'.esc($label.' schedule').'" name="task_'.$key.'">'.options($choices,$mode).'</select></label><small>'.esc($hint).'</small>';
            }
            if ($key==='drop' && setting('abuse_drop')!=='on') echo '<p>Registration screening with DROP is off.</p>';
            if (in_array($key,['rss','mail'],true) && Assurance::restricted()) echo '<p>The restricted profile pauses this task.</p>';
            if ($row) {
                echo '<p>Last attempt '.self::stamp($row['at']).' · '.esc($row['via']).' · '.esc($row['status']).'</p>';
                echo '<small>Last success '.self::stamp($row['success']).($local || $modes[$key]!=='off'?' · Next eligible '.self::stamp($row['next']):'').'</small>';
                if ($row['status']==='failed') echo '<p role="alert">Check the feature settings, worker prerequisites and private storage. The next run will retry.</p>';
            } else echo '<small>No scheduled runs recorded.</small>';
            echo '</section>';
        }
        if (!$local) echo '<div><button class="primary">Save schedules</button></div></form>';
    }
}
