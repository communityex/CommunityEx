<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/PrivacyExport.php';

function privacyExportTests(string $dir): void {
    global $db;
    $previous=$db??null;
    $site=$dir.'/privacy-export-'.bin2hex(random_bytes(6));
    ensure(mkdir($site.'/private',0700,true),'Cannot initialize privacy fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,
              'CX_UPLOADS'=>null,'CX_DOWNLOADS'=>null,'CX_SCREENSHOTS'=>null,'CX_ATTACHMENT_DIR'=>null,
              'CX_SECURITY_PROFILE'=>'standard','CX_AUDIT_KEY'=>null] as $key=>$value) {
        $restore[$key]=getenv($key);
        putenv($value===null?$key:$key.'='.$value);
    }
    try {
        $db=connect(true);
        $private='Omitted-'.bin2hex(random_bytes(12));
        foreach (['Operator','Requester','Neighbor'] as $key=>$name) {
            add('users',['name'=>$name,'email'=>strtolower($name).'@example.test','joined'=>1,'password'=>$private,
                'role'=>$key===0?'admin':'member','bio'=>$key===1?'My biography':$private]);
        }
        add('teams',['name'=>$private]);
        add('two_step',['user'=>2,'secret'=>$private]);
        add('registration_requests',['name'=>'Legacy','email'=>'stale@example.test','password'=>$private,'method'=>'email',
            'created'=>1,'expires'=>2,'digest'=>$private]);
        add('legacy',['kind'=>'members','source_id'=>8,'local_id'=>2,'original'=>$private]);
        add('history',['dataset'=>'private','item'=>1,'metadata'=>$private]);
        add('boards',['name'=>'Public','access'=>'public']);
        add('boards',['name'=>$private,'access'=>'admin']);
        add('topics',['id'=>1,'title'=>'My public topic','board'=>1,'author'=>2,'created'=>1,'updated'=>1]);
        add('topics',['id'=>2,'title'=>$private,'board'=>2,'author'=>2,'created'=>1,'updated'=>1]);
        add('topics',['id'=>3,'title'=>$private,'board'=>1,'author'=>3,'created'=>1,'updated'=>1]);
        foreach ([[1,2,'My contribution',0],[1,3,$private,0],[1,2,$private,1],[2,2,$private,0],[1,2,$private,0],[3,3,$private,0]] as $post) {
            add('posts',['topic'=>$post[0],'author'=>$post[1],'body'=>$post[2],'created'=>1,'hidden'=>$post[3]]);
        }
        add('post_revisions',['post'=>1,'editor'=>2,'previous'=>'My earlier version','changed'=>1,'reason'=>$private]);
        add('post_revisions',['post'=>2,'editor'=>2,'previous'=>$private,'changed'=>1,'reason'=>$private]);
        add('post_revisions',['post'=>5,'editor'=>1,'previous'=>$private,'changed'=>1,'reason'=>$private]);
        add('post_revisions',['post'=>5,'editor'=>2,'previous'=>$private,'changed'=>2,'reason'=>$private]);
        add('threads',['title'=>$private,'updated'=>1]);
        add('participants',['thread'=>1,'user'=>2]);
        add('participants',['thread'=>1,'user'=>3]);
        add('messages',['thread'=>1,'author'=>2,'body'=>'My outgoing note','created'=>1]);
        add('messages',['thread'=>1,'author'=>3,'body'=>$private,'created'=>1]);
        add('status_updates',['profile'=>2,'author'=>2,'created'=>1,'updated'=>1,'body'=>'Published text','state'=>'published']);
        add('status_updates',['profile'=>2,'author'=>3,'created'=>1,'updated'=>1,'body'=>$private,'state'=>'published']);
        add('status_updates',['profile'=>2,'author'=>2,'created'=>1,'updated'=>1,'body'=>$private,'state'=>'draft']);
        add('courses',['title'=>$private,'author'=>1,'created'=>1,'updated'=>1]);
        add('course_enrollments',['course'=>1,'learner'=>2,'joined'=>1]);
        $case=['user'=>2,'kind'=>'export','status'=>'review','details'=>$private,'notes'=>$private,'response'=>$private,
            'created'=>1,'updated'=>1,'verified'=>1,'verified_version'=>1,'verified_by'=>1,'verified_at'=>1];
        $request=add('privacy_cases',$case);
        $other=add('privacy_cases',['kind'=>'deletion']+$case);
        $access=add('privacy_cases',['kind'=>'access','legal_hold'=>1]+$case);
        $folder=$site.'/private/exports';
        $denied='verified access or export';
        rejects(fn()=>privacyExport(98765),$denied);
        rejects(fn()=>privacyExport($other),$denied);
        query('UPDATE privacy_cases SET verified=0 WHERE id=1');
        rejects(fn()=>privacyExport($request),$denied);
        query("UPDATE privacy_cases SET verified=1,status='open' WHERE id=1");
        rejects(fn()=>privacyExport($request),$denied);
        query("UPDATE privacy_cases SET status='completed',closed=3 WHERE id=1");
        rejects(fn()=>privacyExport($request),$denied);
        query("UPDATE privacy_cases SET status='review',closed=NULL WHERE id=1");
        query('UPDATE users SET blocked=1 WHERE id=2');
        rejects(fn()=>privacyExport($request),$denied);
        query('UPDATE users SET blocked=0,version=2 WHERE id=2');
        rejects(fn()=>privacyExport($request),$denied);
        query('UPDATE users SET version=1 WHERE id=2');
        check(!file_exists($folder),'Denied attempts do not create files');

        // Neither an unrelated existing file nor a duplicate invocation may be overwritten.
        file_put_contents($folder,'protected');
        rejects(fn()=>privacyExport($request),'Private export failed');
        check(file_get_contents($folder)==='protected','Existing export path protected');
        unlink($folder);
        $result=privacyExport($request);
        check($result['case']===$request && $result['status']==='ready-for-review' &&
            preg_match('/^request-[a-f0-9]{40}\.json$/D',$result['file'])===1,'Private opaque basename');
        $file=$folder.'/'.$result['file'];
        check(is_file($file) && !is_link($file),'Export committed as a regular file');
        if (PHP_OS_FAMILY!=='Windows') check((fileperms($file)&0077)===0 && (fileperms($folder)&0077)===0,'Owner-only permissions');
        $bytes=file_get_contents($file);
        $report=json_decode($bytes,true,32,JSON_THROW_ON_ERROR);
        $records=$report['sections'];
        check(!str_contains($bytes,$private) && !str_contains($bytes,'Neighbor') && !str_contains($bytes,'Operator'),
            'No credentials, third-party records, notes, restricted material or imported history');
        check($records['profile'][0]['email']==='requester@example.test' && $records['profile'][0]['bio']==='My biography',
            'Requested account profile only');
        check(array_column($records['posts'],'body')===['My contribution'] && array_column($records['topics'],'title')===['My public topic'],
            'Only own visible contributions');
        check(array_column($records['post_revisions'],'previous')===['My earlier version'],'Only same-owner edit history');
        check(array_column($records['sent_messages'],'body')===['My outgoing note'],'Sent messages only');
        check(array_column($records['profile_updates'],'body')===['Published text'] && count($records['course_enrollments'])===1,
            'Published updates and own enrollment');
        check(array_sum(array_map('count',$records))===$result['rows'] && count($records)===$result['sections'],
            'Summary matches streamed sections');
        $second=privacyExport($access);
        check($result['file']!==$second['file'] && file_get_contents($file)===$bytes,'Access request with preservation hold produces a separate review copy');
        check(value('SELECT status FROM privacy_cases WHERE id=1')==='review','Preparing a file never completes a request');

        // A failure after publication must remove the new file and rollback its audit record.
        $before=scandir($folder);
        $db->exec("CREATE TRIGGER fail_export_audit BEFORE INSERT ON audit BEGIN SELECT RAISE(ABORT,'Test audit failure'); END");
        rejects(fn()=>privacyExport($request),'Private export failed');
        $db->exec('DROP TRIGGER fail_export_audit');
        check(scandir($folder)===$before && value('SELECT count(*) FROM audit')===2,'Failed audit cleans all staged and published files');
        query('UPDATE users SET bio=? WHERE id=2',["\xff"]);
        rejects(fn()=>privacyExport($request),'Private export failed');
        check(scandir($folder)===$before && !$db->inTransaction(),'Stream failure removes partial files and closes transaction');
        query('UPDATE users SET bio=? WHERE id=2',['My biography']);
        $process=proc_open([PHP_BINARY,__DIR__.'/console.php','privacy-export',(string)$request],
            [1=>['pipe','w'],2=>['redirect',1]],$pipes,__DIR__,null,['bypass_shell'=>true]);
        $output=stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        check(proc_close($process)===0 && !str_contains($output,$private) && !str_contains(strtolower($output),'requester') &&
            !str_contains($output,'@example.test') && !str_contains($output,$site),'CLI emits no private data or paths');
        $summary=json_decode($output,true,8,JSON_THROW_ON_ERROR);
        check(is_file($folder.'/'.$summary['file']) && file_get_contents($file)===$bytes,'Command-line export does not overwrite prior copies');
        verifyDatabase();
        echo "Verified privacy export, data minimization and failure cleanup checks passed.\n";
    } finally {
        $db=$previous;
        foreach ($restore as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-export-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create a privacy export test directory.');
    try {
        privacyExportTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
