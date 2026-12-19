<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/Actions.php';
require_once __DIR__.'/AdminImports.php';
require_once __DIR__.'/ImportArchiveTests.php';

function importJobsTests(string $dir): void {
    global $db,$admin;
    $before=[$db??null,$admin??null,$_SESSION??null,$_POST,$_SERVER['REQUEST_METHOD']??null];
    $data=getenv('CX_DATA');
    $site=$dir.'/jobs-'.bin2hex(random_bytes(8));
    ensure(mkdir($site,0700),'Cannot create worker test fixture.');
    try {
        mkdir($site.'/import-inbox',0700);
        putenv('CX_DATA='.$site);
        $db=connect(true,$site.'/community.sqlite');
        add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
        configure('registration','closed');
        $_SERVER['REQUEST_METHOD']='POST';
        $_SESSION=['uid'=>1,'version'=>1,'csrf'=>bin2hex(random_bytes(32))];
        $args=['backup'=>'source.tar.gz','platform'=>'invision5','prefix'=>''];
        $source=$site.'/import-inbox/source.tar.gz';
        $archive=gzencode(importTarEntry('another.sql',"CREATE TABLE prices (id INT);\n").
            importTarEntry('db/forum.sql',sqlFixture(5,'demo_')).str_repeat("\0",1024));
        file_put_contents($source,$archive);
        $queue=$site.'/import-jobs/current.json';
        $save=static function(array $job)use($queue) {
            file_put_contents($queue,json_encode($job,JSON_THROW_ON_ERROR));
        };
        $job=static function(string $action,array $fields=[]): array {
            clearstatcache(true);
            $_POST=$fields+['csrf'=>$_SESSION['csrf']];
            return ImportJobs::handle('import-job-'.$action);
        };
        // The child inherits no database, site or service settings from the operator.
        $env=array_filter(getenv(),static fn($key)=>!str_starts_with(strtoupper($key),'CX_'),ARRAY_FILTER_USE_KEY);
        $env+=['CX_DATA'=>$site,'CX_DB_DRIVER'=>'sqlite','CX_LOCAL_ONLY'=>'1','CX_UPDATE_OFFLINE'=>'1'];
        $worker=static function()use($env,$job): array {
            $proc=proc_open([PHP_BINARY,'-d','log_errors=1','-d','error_reporting=-1',__DIR__.'/import-worker.php','--once'],
                [1=>['pipe','w'],2=>['redirect',1]],$pipes,__DIR__,$env,['bypass_shell'=>true]);
            $out=stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            check(proc_close($proc)===0 && trim($out)==='','worker exits without warnings or disclosing backup data');
            return $job('status');
        };

        $admin=false;
        rejects(fn()=>$job('status'),'Administrator');
        $admin=true;
        rejects(fn()=>$job('status',['csrf'=>'wrong']),'sign in');
        check($job('status')===['status'=>'idle','online'=>false],'new queue has no worker');
        rejects(fn()=>$job('apply'),'Preview this backup');
        rejects(fn()=>$job('preview',['backup'=>'../source.tar.gz']+$args),'private import inbox');
        rejects(fn()=>$job('preview',['prefix'=>'demo-']+$args),'table prefix');
        check($job('preview',$args)['status']==='queued','queue the preview');
        rejects(fn()=>$job('preview',$args),'already in progress');
        check(!ImportJobs::current(2) && !str_contains(file_get_contents($queue),$_SESSION['csrf']),'queue is owner-only and excludes CSRF tokens');
        $save(['started'=>time()-1000]+ImportJobs::current(1));
        check(str_contains($worker()['error']??'','expired') && AdminImport::ready(),'expired task rejected before importing');
        $job('preview',$args);
        $save(['status'=>'running']+ImportJobs::current(1));
        check(str_contains($worker()['error']??'','interrupted') && AdminImport::ready(),'interrupted preview requires a new review');
        $job('preview',$args);
        query('UPDATE users SET version=2 WHERE id=1');
        $_SESSION['version']=2;
        check($worker()['status']==='idle','former session jobs hidden');
        query('UPDATE users SET version=1 WHERE id=1');
        $_SESSION['version']=1;
        check(str_contains($job('status')['error']??'','Administrator') && AdminImport::ready(),'worker rechecks authority');

        $review=static function()use($job,$args,$worker): array {
            $job('preview',$args);
            $status=$worker();
            check($status['status']==='review' && !isset($status['review']) && !isset($status['request']),'worker provides review without exposing source');
            $s=AdminImport::preview();
            check($s['prefix']==='demo_' && $s['rows']['posts']===2 && AdminImport::ready(),'prefix detected, preview rolled back');
            return ['ticket'=>$s['ticket'],'digest'=>$s['digest']];
        };
        $expired=$review();
        $stale=ImportJobs::current(1);
        $stale['review']['expires']=time()-1;
        $save($stale);
        check($job('status')['status']==='idle','expired review no longer offered');
        rejects(fn()=>$job('apply',$expired+['confirm'=>'on']),'Preview this backup');
        $approval=$review();
        rejects(fn()=>$job('apply',$approval),'Confirm');
        rejects(fn()=>$job('apply',['ticket'=>'invalid']+$approval),'expired');
        $job('apply',$approval+['confirm'=>'on']);
        file_put_contents($source,$archive.gzencode(str_repeat("\0",512)));
        check(str_contains($worker()['error']??'','changed') && AdminImport::ready(),'changed archive invalidates approval');
        file_put_contents($source,$archive);
        $approval=$review();
        $job('apply',$approval+['confirm'=>'on','backup'=>'other.sql','prefix'=>'other_']);
        $running=['status'=>'running']+ImportJobs::current(1);
        check($worker()['status']==='complete' && value('SELECT digest FROM imports')===$approval['digest'],'worker uses reviewed source only');
        check(value('SELECT COUNT(*) FROM posts')===2 && value('SELECT COUNT(*) FROM users')===3 && !accessible(null),'private import committed');
        // Simulate a crash after commit but before the final status write.
        $save($running);
        check($worker()['status']==='complete' && value('SELECT COUNT(*) FROM audit')===1 && value('SELECT COUNT(*) FROM imports')===1,'commit recovered without replay');
        check(!glob($site.'/.import-*') && file_get_contents($source)===$archive,'private workspaces removed, inbox preserved');
    } finally {
        [$db,$admin,$_SESSION,$_POST,$method]=$before;
        if ($method===null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD']=$method;
        putenv($data===false?'CX_DATA':'CX_DATA='.$data);
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    importJobsTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
