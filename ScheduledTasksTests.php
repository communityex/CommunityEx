<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function scheduledTasksTests(string $dir): void {
    global $db;
    require_once __DIR__.'/ScheduledTasks.php';
    require_once __DIR__.'/SignupNetworksTests.php';
    require_once __DIR__.'/SignupNetworks.php';
    $old=$db??null;
    $site=$dir.'/tasks-'.bin2hex(random_bytes(8));
    ensure(mkdir($site,0700),'Cannot prepare task tests.');
    $password=bin2hex(random_bytes(20));
    $env=[];
    foreach (['CX_DATA'=>$site,'CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_PASSWORD'=>$password,
        'CX_SECURITY_PROFILE'=>'standard','CX_TASKS_CRON_ONLY'=>null,'CX_TASKS_LOCAL_ONLY'=>null,
        'CX_NOTIFICATION_MAIL'=>null,'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null] as $k=>$v) {
        $env[$k]=getenv($k);
        putenv($v===null?$k:$k.'='.$v);
    }
    try {
        child(['install','tester@example.test','Task Admin','Schedule tests']);
        $db=connect();
        $state=$site.'/tasks-state.json';
        $read=static fn()=>json_decode(file_get_contents($state),true,8,JSON_THROW_ON_ERROR);
        $reset=static function() use($state) { if (is_file($state)) unlink($state); };
        check(ScheduledTasks::run('cron')['status']==='idle' && !file_exists($state),'no implicit jobs');
        rejects(fn()=>ScheduledTasks::run('visit'),'Invalid task context');
        rejects(fn()=>SignupNetworks::adopt(),'Use the scheduler');
        $save=['task_method'=>'both','task_mail'=>'off','task_rss'=>'off','task_uploads'=>'shared','task_drop'=>'off'];
        $visit=static function(TestClient $guest):array {
            $html=$guest->request();
            check((bool)preg_match('/name="cx-tasks" content="([a-f0-9]{48})" data-csrf="([a-f0-9]+)"/',$html,$m),'only due pages offer a ticket');
            return ['ticket'=>$m[1],'action'=>'task-tick','csrf'=>$m[2]];
        };
        withServer($site,static function($base) use($site,$password,$state,$read,$reset,$visit,$save) {
            $guest=new TestClient($base,false);
            check(!str_contains($guest->request(),'name="cx-tasks"'),'no request on an unscheduled forum');
            $guest->request('?p=tasks',null,403);
            $owner=new TestClient($base,false);
            $owner->request('?p=login');
            $owner->action('login',['email'=>'tester@example.test','password'=>$password]);
            check(str_contains($owner->request('?p=tasks'),'admin-unlock'),'admin unlock required');
            $owner->action('save-tasks',$save,403);
            $owner->unlockAdmin($password);
            $page=$owner->request('?p=tasks');
            check(substr_count($page,'value="save-tasks"')===1 && substr_count($page,'Save schedules')===1,'one schedule form');
            foreach (['method','drop','uploads','rss','mail'] as $field) {
                check(substr_count($page,'name="task_'.$field.'"')===1,'one control on the shared page for '.$field);
            }
            check(substr_count($page,'value="off" selected>Off')===4 && str_contains($page,'value="cron" selected>Cron job'),'default method never enables jobs');
            $owner->action('save-tasks',['task_method'=>'off']+$save,422);
            $owner->action('save-tasks',['task_mail'=>'bogus']+$save,422);
            check(setting('task_modes')==='','invalid schedule rolled back');
            $owner->action('save-tasks',$save);
            check($owner->location==='?p=tasks' && value("SELECT COUNT(*) FROM audit WHERE event LIKE 'Scheduled tasks %'")==1,'admin changes audited');
            $page=$owner->request('?p=tasks');
            check(str_contains($page,'value="both" selected>Web visits and cron') && str_contains($page,'value="shared" selected>Use shared method'),'saved shared choice and selected jobs');
            $parts=$site.'/upload-parts';
            if (!is_dir($parts)) mkdir($parts,0700);
            $part=$parts.'/u1-'.str_repeat('a',48).'-0.part';
            file_put_contents($part,'temporary');
            touch($part,time()-1900);
            file_put_contents($parts.'/other','permanent');
            $tick=$visit($guest);
            $guest->request('',['csrf'=>'bad']+$tick,403);
            $guest->request('',['job'=>'mail']+$tick,403);
            check(is_file($part) && !file_exists($state),'no forced work');
            check($guest->request('',$tick,204)==='','no public worker report');
            $guest->request('',$tick,403);
            clearstatcache();
            check(!file_exists($part) && is_file($parts.'/other') && $read()['uploads']['via']==='visit','visit cleanup isolated');
            check(!str_contains($guest->request(),'name="cx-tasks"'),'no extra request while current');
            check(ScheduledTasks::run('cron')['status']==='idle','cron shares the visit clock');
            $reset();
            $ticket=$visit($guest);
            child(['tasks']);
            check($read()['uploads']['via']==='cron','CLI executes due job');
            $guest->request('',$ticket,204);
            check($read()['uploads']['via']==='cron','stale page does not repeat a cron run');
            $reset();
            $owner->action('save-tasks',['task_method'=>'cron']+$save);
            check(!str_contains($guest->request(),'name="cx-tasks"'),'cron only');
            $owner->action('save-tasks',['task_method'=>'visit','task_rss'=>'cron']+$save);
            check(ScheduledTasks::run('cron')['jobs']===['rss'=>'done'],'a cron override ignores the shared web method');
            $reset();
            $owner->action('save-tasks',['task_method'=>'visit']+$save);
            check(ScheduledTasks::run('cron')['status']==='idle','visit only');
            $ticket=$visit($guest);
            file_put_contents($site.'/tasks-cron-only','');
            $guest->request('',$ticket,204);
            check(!file_exists($state) && !str_contains($guest->request(),'name="cx-tasks"'),'operator pause affects existing tickets');
            $owner->action('save-tasks',$save,422);
            $owner->action('save-tasks',['task_method'=>'cron','task_mail'=>'visit']+$save,422);
            $page=$owner->request('?p=tasks');
            check(!str_contains($page,'value="visit"') && !str_contains($page,'value="both"') && substr_count($page,'value="off" selected>Off')===4,'cron policy does not activate a visit-only job');
            unlink($site.'/tasks-cron-only');
            $owner->action('save-tasks',['task_rss'=>'both','task_uploads'=>'off','task_mail'=>'both']+$save);
            $guest->request('',$visit($guest),204);
            check(array_keys($read())===['rss'] && $read()['rss']['status']==='done','one empty RSS check per visit');
            $guest->request('',$visit($guest),204);
            check($read()['mail']['status']==='failed' && $read()['mail']['next']>time(),'unprovisioned email fails privately with cooldown');
            $owner->action('save-tasks',['task_drop'=>'both','task_uploads'=>'off']+$save);
            $reset();
            check(!str_contains($guest->request(),'name="cx-tasks"'),'disabled list stays off');
            file_put_contents($site.'/signup-drop.lock',(string)time());
            configure('abuse_drop','on');
            $guest->request('',$visit($guest),204);
            check($read()['drop']['status']==='recent' && !is_file($site.'/signup-drop.json'),'manual refresh cooldown shared with visits');
            $reset();
            file_put_contents($site.'/tasks-local-only','');
            $in=$site.'/signup-drop.incoming';
            $feed=['fetched'=>time(),'ipv4'=>signupNetworkFixture('203.0.113.0/24'),'ipv6'=>signupNetworkFixture('2001:db8:5000::/48')];
            file_put_contents($in,json_encode($feed));
            $page=$owner->request('?p=tasks');
            check(str_contains($page,'Managed by the host') && !str_contains($page,'name="task_method"') && !str_contains($page,'value="save-tasks"'),'host schedule read only');
            $owner->action('save-tasks',$save,403);
            $guest->request('',$visit($guest),204);
            check($read()['drop']['status']==='done' && SignupNetworks::reason('203.0.113.8')!==null
                && SignupNetworks::reason('2001:db8:5000::3')!==null,'host inbox adopted without outbound access');
            $reset();
            $prior=file_get_contents($site.'/signup-drop.json');
            file_put_contents($in,'{}');
            check(ScheduledTasks::run('cron')['status']==='failed' && file_get_contents($site.'/signup-drop.json')===$prior,'invalid inbox preserves cache');
            $reset();
            $feed['fetched']-=5;
            file_put_contents($in,json_encode($feed));
            check(ScheduledTasks::run('cron')['status']==='complete' && file_get_contents($site.'/signup-drop.json')===$prior,'no cache downgrade');
            $reset();
            check(SignupNetworks::refresh()['status']==='disabled','local-only marker blocks direct provider refresh');
            unlink($site.'/tasks-local-only');
            configure('abuse_drop','off');
        });
        putenv('CX_SECURITY_PROFILE=restricted');
        configure('task_modes','{"mail":"both","rss":"both","uploads":"visit"}');
        check(ScheduledTasks::run('cron')['status']==='idle','restricted mode pauses mail and RSS');
        putenv('CX_SECURITY_PROFILE=standard');
        configure('task_modes','{"method":"bogus","uploads":"shared"}');
        check(ScheduledTasks::run('cron')['status']==='idle','invalid shared method cannot start jobs');
        configure('task_modes','{"uploads":"both"}');
        configure('maintenance','1');
        check(ScheduledTasks::run('cron')['status']==='idle','maintenance pause');
        configure('maintenance','0');
        $lock=fopen($site.'/tasks.lock','c+b');
        try {
            check(flock($lock,LOCK_EX|LOCK_NB) && ScheduledTasks::run('cron')['status']==='busy','concurrent run yields without waiting');
        } finally {fclose($lock);}
        file_put_contents($state,'{');
        rejects(fn()=>ScheduledTasks::run('cron'),'Syntax error');
        check(!ScheduledTasks::executing('drop'),'worker permission released');
        echo "Scheduled visit and cron checks passed.\n";
    } finally {
        $db=$old;
        foreach ($env as $k=>$v) putenv($v===false?$k:$k.'='.$v);
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    scheduledTasksTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
