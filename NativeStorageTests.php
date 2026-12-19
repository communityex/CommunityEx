<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function nativeRoundTrip(int $id): ?string {
    $file=one('SELECT * FROM files WHERE id=?',[$id]);
    $opened=openLinkedFile($file);
    if (!$opened) return null;
    [$fp,$size]=$opened;
    try {
        $data=stream_get_contents($fp);
        check(strlen($data)===$size,'consistent verified attachment length');
        return $data;
    } finally {fclose($fp);}
}
function nativeStorageFixture(string $site,int $pid): void {
    $directory=$site.'/new';
    $original=$site.'/imported';
    $count=static fn()=>count(glob($directory.'/monthly_*_*/cx-*.blob'));
    file_put_contents($original.'/original.txt','do not modify');
    foreach (['uploads','downloads','screenshots'] as $kind) putenv('CX_'.strtoupper($kind).'='.$original);
    foreach (['database','local','a b','../../bad','123',str_repeat('a',33)] as $bad)
        rejects(fn()=>approveNativeStorage($bad,$directory),'alias');
    foreach ([$site,$original,$original.'/nested',__DIR__,__DIR__.'/public',dataDir()] as $bad)
        rejects(fn()=>approveNativeStorage('invalid',$bad),'separate private folder');
    foreach (['.',$site.'/missing','https://example.test/'] as $bad)
        rejects(fn()=>approveNativeStorage('invalid',$bad),'folder');
    check(!nativeStores(),'invalid paths never approved');
    child(['native-storage','vault',$directory]);
    child(['native-storage','archive',$site.'/other']);
    child(['native-storage','vault',$directory]);
    rejects(fn()=>approveNativeStorage('vault',$site.'/other'),'already points');
    rejects(fn()=>approveNativeStorage('nested',$directory.'/nested'),'separate private folder');
    rejects(fn()=>addStorage('uploads',$directory),'separate private folder');
    rejects(fn()=>selectNativeStorage($directory),'approved on this server');
    check(setting('attachment_store','database')==='database','approval alone keeps database storage');
    $dbFile=atomic(fn()=>saveAttachment($pid,'old.txt','old content'));
    check(value('SELECT digest FROM files WHERE id=?',[$dbFile])===hash('sha256','old content') && !$count(),'old storage unaffected');
    selectNativeStorage('vault');
    rejects(fn()=>saveAttachment($pid,'direct.txt','no transaction'),'post transaction');
    rejects(fn()=>atomic(fn()=>saveAttachment($pid,'zero.txt','')),'contain data');
    rejects(fn()=>atomic(fn()=>saveAttachment($pid,'excess.txt',str_repeat('x',NATIVE_LIMIT+1))),'at most 5 MiB');
    rejects(fn()=>atomic(fn()=>saveAttachment($pid,'bad.php','discard')),'Unsupported');
    check(nativeDisplayName('C:\\fakepath\\CON.txt')==='attachment.txt','reserved filenames replaced');
    check(nativeDisplayName("../hello\nworld.TXT")==='helloworld.txt','strip path components and control characters');
    check(mb_check_encoding(nativeDisplayName(str_repeat('雪',140).'.pdf')),'UTF-8 names shorten at character boundaries');
    check(!$count(),'invalid upload leaves no files');
    atomic(fn()=>saveAttachment($pid,'test.txt','rollback preview'),true);
    check(!$count() && !value('SELECT count(*) FROM native_files'),'preview removes uncommitted files');
    rejects(fn()=>atomic(function() use($pid) {
        saveAttachment($pid,'test.txt','one');
        saveAttachment($pid,'test.txt','two');
        throw new Problem('abort transaction');
    }),'abort transaction');
    check(!$count() && !value('SELECT count(*) FROM native_files'),'late rollback removes the batch');
    rejects(fn()=>atomic(fn()=>saveAttachment(99999,'test.txt','failed insert')),'FOREIGN KEY');
    check(!$count(),'failed row insert removes the newly created file');
    $sample="Example\n".str_repeat('Bytes',300000);
    $first=atomic(fn()=>saveAttachment($pid,'../folder/sample.txt',$sample));
    $second=atomic(fn()=>saveAttachment($pid,'sample.txt',$sample));
    $one=nativeFileRecord($first);
    $two=nativeFileRecord($second);
    check($count()===2 && $one['token']!==$two['token'],'duplicate filenames never overwrite each other');
    check($one['store']==='vault' && $one['sha256']===hash('sha256',$sample),'recorded original alias and digest');
    check(!value('SELECT COUNT(*) FROM media') && value('SELECT count(*) FROM objects')===1,'no imported-media or chunk aliases');
    check(nativeRoundTrip($first)===$sample && nativeFileSize(['id'=>$first])===strlen($sample),'large exact round trip');
    $path=nativeMonth(realpath($directory),$one['token']).'/cx-'.$one['token'].'.blob';
    $secondPath=nativeMonth(realpath($directory),$two['token']).'/cx-'.$two['token'].'.blob';
    check(is_file($path) && file_get_contents($path)===$sample,'opaque storage filename');
    check(basename(dirname($path))==='monthly_'.substr($one['token'],0,4).'_'.substr($one['token'],4,2),
        'folder matches the upload month');
    $flat=$directory.'/cx-'.$one['token'].'.blob';
    check(rename($path,$flat) && nativeRoundTrip($first)===$sample && rename($flat,$path),
        'older flat-folder files stay readable even when a monthly folder exists');
    check(checkNativeFiles()===['attachments'=>['verified'=>2]],'independent scan verifies stored files');
    child(['media','--hash']);
    saveSizePolicy(true);
    file_put_contents($path,'bad');
    check(nativeFileSize(['id'=>$first])===null && nativeRoundTrip($first)===null,'different length rejected despite local media exception');
    check(checkNativeFiles()['attachments']['size mismatch']===1,'size mismatch reported');
    file_put_contents($path,str_repeat('b',strlen($sample)));
    check(nativeRoundTrip($first)===null && checkNativeFiles()['attachments']['hash mismatch']===1,'same-length change rejected');
    unlink($path);
    check(nativeRoundTrip($first)===null && checkNativeFiles()['attachments']['missing']===1,'missing file reported');
    if (@link($secondPath,$path)) {
        check(nativeRoundTrip($second)===null,'hard link rejected');
        unlink($path);
    }
    file_put_contents($path,$sample);
    check(nativeRoundTrip($first)===$sample,'restoring verified bytes recovers the file');
    $opened=openNativeFile(['id'=>$first]);
    file_put_contents($path,'changed after verification');
    check(stream_get_contents($opened[0])===$sample,'read uses verified bytes if file changes afterward');
    fclose($opened[0]);
    file_put_contents($path,$sample);
    putenv('CX_DOWNLOADS='.$directory);
    rejects(fn()=>atomic(fn()=>saveAttachment($pid,'bad.txt','unsafe')),'separate private folder');
    check(nativeRoundTrip($first)===null,'imported path collision detected after configuration change');
    putenv('CX_DOWNLOADS='.$original);
    putenv('CX_ATTACHMENT_DIR='.$site.'/env');
    selectNativeStorage('local');
    $local=atomic(fn()=>saveAttachment($pid,'local.txt','from env'));
    check(nativeRoundTrip($local)==='from env','environment alias');
    putenv('CX_ATTACHMENT_DIR');
    rejects(fn()=>atomic(fn()=>saveAttachment($pid,'test.txt','unsafe fallback')),'unavailable');
    check(nativeRoundTrip($local)===null,'removed approvals are never inferred from the database');
    putenv('CX_ATTACHMENT_DIR='.$site.'/env');
    selectNativeStorage('archive');
    check(nativeRoundTrip($first)===$sample && nativeRoundTrip($local)==='from env','prior aliases still work after switching');
    rejects(fn()=>approveNativeStorage(NATIVE_PRIVATE,$directory),'alias');
    $builtIn=dataDir().'/attachments';
    putenv('CX_UPLOADS='.$builtIn);
    rejects(fn()=>selectNativeStorage(NATIVE_PRIVATE),'separate private folder');
    putenv('CX_UPLOADS='.$original);
    check(!file_exists($builtIn),'private root creation cannot overlap an imported media location');
    if (function_exists('symlink') && @symlink($directory,$builtIn)) {
        try {rejects(fn()=>selectNativeStorage(NATIVE_PRIVATE),'attachments folder');}
        finally {
            if (PHP_OS_FAMILY==='Windows') rmdir($builtIn);
            else unlink($builtIn);
        }
    }
    selectNativeStorage(NATIVE_PRIVATE);
    $private=atomic(fn()=>saveAttachment($pid,'private.txt','private content'));
    $record=nativeFileRecord($private);
    $diskPath=nativeMonth(realpath($builtIn),$record['token']).'/cx-'.$record['token'].'.blob';
    check($record['store']===NATIVE_PRIVATE && file_get_contents($diskPath)==='private content'
        && nativeRoundTrip($private)==='private content','built-in private folder stores original bytes with an opaque name');
    check(rename($builtIn,$builtIn.'-unavailable') && nativeRoundTrip($private)===null,'missing private folder fails closed');
    rejects(fn()=>atomic(fn()=>saveAttachment($pid,'missing.txt','no fallback')),'attachments folder');
    check(!file_exists($builtIn) && rename($builtIn.'-unavailable',$builtIn),'no replacement created during an outage');
    selectNativeStorage('database');
    check(nativeRoundTrip($private)==='private content','private files survive a switch to the database');
    check(file_get_contents($original.'/original.txt')==='do not modify' && count(glob($original.'/*'))===2,'original media directory untouched');
}

function nativeStorageHttpTests(string $origin,string $password,string $site): void {
    $actors=[];
    foreach (['admin','member'] as $role) {
        $actor=new TestClient($origin);
        $actor->request('?p=login');
        $actor->action('login',['email'=>$role.'@example.test','password'=>$password]);
        $actor->request('?p=settings');
        $actors[]=$actor;
    }
    [$admin,$member]=$actors;
    $guest=new TestClient($origin);
    $settings=$admin->request('?p=storage');
    check(str_contains($settings,'name="attachment_store"') && str_contains($settings,'value="archive"'),'server-approved stores in selector');
    $member->request('?p=storage',null,403);
    $member->action('storage',['attachment_store'=>'archive'],403);
    $admin->action('storage',['attachment_store'=>'../../unapproved'],422);
    check(setting('attachment_store')==='database','unapproved path blocked by admin action');
    $admin->action('storage',['attachment_store'=>'archive']);
    check(setting('attachment_store')==='archive','administrator can change future storage');
    $data='An attachment uploaded through a real HTTP request.';
    file_put_contents($site.'/test.txt',$data);
    $topic=['board'=>1,'title'=>'Members only','body'=>'Shared notes'];
    $member->action('create',$topic+['attachment'=>new CURLFile($site.'/test.txt','text/plain','test.png')],422);
    $member->action('create',$topic+['attachment'=>new CURLFile($site.'/test.txt','text/plain','test.txt')]);
    $id=(int)value("SELECT file FROM native_files WHERE store='archive'");
    $record=nativeFileRecord($id);
    check($record['sha256']===hash('sha256',$data),'HTTP upload uses selected alias');
    $url='?p=file&id='.$id;
    $guest->request($url,null,404);
    check($member->request($url)===$data && $member->request($url,null,206,'3-12')===substr($data,3,10),'authorized full and range downloads');
    $topic=(int)value("SELECT id FROM topics WHERE title='Members only'");
    $page=$member->request('?p=topic&id='.$topic);
    check(str_contains($page,'test.txt') && !str_contains($page,$record['token']),'listing conceals physical names');
    $image=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',true);
    file_put_contents($site.'/test.png',$image);
    $member->action('reply',['id'=>$topic,'body'=>'Image','attachment'=>new CURLFile($site.'/test.png','image/png','photo.png')]);
    $picture=(int)value("SELECT id FROM files WHERE name='photo.png'");
    $preview='?p=preview&id='.$picture;
    $guest->request($preview,null,404);
    if (str_contains($member->request('?p=topic&id='.$topic),'?p=preview&amp;id='.$picture.'&amp;size=thumb')) {
        $rendered=$member->request($preview);
        check($rendered!==$image && getimagesizefromstring($rendered)['mime']==='image/png','re-encoded image follows the original audience');
    } else $member->request($preview,null,404);
    check($member->request('?p=file&id='.$picture)===$image,'permitted attachment download preserves the original');
    $admin->action('storage',['attachment_store'=>'database']);
    $member->action('reply',['id'=>$topic,'body'=>'Back to SQLite','attachment'=>new CURLFile($site.'/test.txt','text/plain','inside.txt')]);
    $dbFile=one("SELECT * FROM files WHERE name='inside.txt'");
    check($dbFile['digest']===hash('sha256',$data) && $member->request($url)===$data,'changing storage preserves old files');
    $admin->action('storage',['attachment_store'=>NATIVE_PRIVATE]);
    $member->action('reply',['id'=>$topic,'body'=>'Private storage','attachment'=>new CURLFile($site.'/test.txt','text/plain','default.txt')]);
    $privateId=(int)value("SELECT id FROM files WHERE name='default.txt'");
    $page=$member->request('?p=topic&id='.$topic);
    check($privateId && preg_match('~href="(\?p=file&amp;id='.$privateId.'&amp;key=[0-9]+\.[0-9a-f]{64})"~',$page,$match),
        'private files get a session-specific link');
    $keyed=html_entity_decode($match[1]);
    $admin->request($keyed,null,404);
    $member->request('?p=file&id='.$privateId,null,404);
    check($member->request($keyed)===$data && str_contains($member->headers,'default.txt'),'authorized download restores the display name');
    $admin->action('storage',['attachment_store'=>'database']);
    check($member->request($keyed)===$data,'session key remains required and usable after changing the default');
    $path=nativeMonth(realpath($site.'/other'),$record['token']).'/cx-'.$record['token'].'.blob';
    file_put_contents($path,str_repeat('t',strlen($data)));
    $member->request($url,null,404);
    $member->request($url,null,404,'1-2');
    file_put_contents($path,$data);
    query('UPDATE topics SET hidden=1 WHERE id=?',[$topic]);
    $member->request($keyed,null,404);
    $member->request($url,null,404);
    $member->request($preview,null,404);
}
function nativeStorageTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=realpath($dir).'/native-files';
    $env=[];
    foreach (['CX_DATA','CX_ATTACHMENT_DIR','CX_DOWNLOADS','CX_SCREENSHOTS','CX_UPLOADS','CX_HTTPS','CX_LOCAL_ONLY','CX_CAPTCHA_MODE','CX_CAPTCHA_LOGIN'] as $key) {
        $env[$key]=getenv($key);
        putenv($key);
    }
    try {
        foreach (['private/sessions','new/nested','imported/nested','other','env'] as $folder)
            ensure(mkdir($site.'/'.$folder,0700,true),'Cannot create private test folders.');
        putenv('CX_DATA='.$site.'/private');
        putenv('CX_LOCAL_ONLY=1');
        putenv('CX_CAPTCHA_MODE=off');
        $db=connect(true);
        $password=bin2hex(random_bytes(16));
        $hash=passwordFor($password);
        foreach (['admin','member'] as $role)
            add('users',['name'=>$role,'email'=>$role.'@example.test','joined'=>1,'role'=>$role,'password'=>$hash]);
        $board=add('boards',['name'=>'Private forum','access'=>'members']);
        $topic=add('topics',['board'=>$board,'title'=>'Fixture','created'=>1,'updated'=>1]);
        $pid=add('posts',['topic'=>$topic,'body'=>'Test','created'=>1]);
        nativeStorageFixture($site,$pid);
        withServer($site,fn($origin)=>nativeStorageHttpTests($origin,$password,$site));
        verifyDatabase();
        echo "New attachment storage checks passed.\n";
    } finally {
        $db=$old;
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-native-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create isolated test folder.');
    try {
        nativeStorageTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {
        clearTestDir($dir);
    }
}
