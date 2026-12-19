<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

// Model an upgrade with one deduplicated object, a folder attachment, a
// private gallery image, and a very large linked file outside the budget.
function storageBudgetUpgrade(string $fixture): void {
    global $db;
    $db=new PDO('sqlite:'.$fixture);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
    foreach (['schema','Content','Accounts','Events','Activation','Themes','NativeStorage','MediaSizes','Gallery'] as $sql)
        $db->exec(file_get_contents(__DIR__.'/'.$sql.'.sql'));
    $board=add('boards',['name'=>'Upgrade']);
    $topic=add('topics',['board'=>$board,'title'=>'Size check','created'=>1,'updated'=>1]);
    $post=add('posts',['topic'=>$topic,'body'=>'Fixture','created'=>1]);
    putFile($post,'one.txt','abc');
    putFile($post,'two.txt','abc');
    $file=add('files',['post'=>$post,'name'=>'folder.txt','bytes'=>7]);
    add('native_files',['file'=>$file,'store'=>'vault','token'=>str_repeat('1',64),'sha256'=>str_repeat('2',64)]);
    $link=add('files',['post'=>$post,'name'=>'remote.zip','bytes'=>123456789012]);
    add('media',['file'=>$link,'root'=>'uploads','relative_path'=>'remote.zip','expected'=>123456789012]);
    add('gallery_albums',['title'=>'Archive','archived'=>1,'access'=>'admin','created'=>1,'updated'=>1]);
    $db->exec("INSERT INTO gallery_images(album,state,created,updated,width,height,mime,bytes,photo,thumb)
        VALUES(1,'hidden',1,1,2,1,'image/png',10,zeroblob(10),zeroblob(4))");
    check(value('PRAGMA user_version')===9,'migration starts with the previous gallery schema');
    $db=null;
    $db=connect(false,$fixture);
    $b=storageBudget();
    check(value('PRAGMA user_version')>=10 && $b['database_bytes']===3 && $b['folder_bytes']===7
        && $b['gallery_bytes']===14 && $b['used']===24,'migration counts saved media once and excludes linked files');
    atomic(fn()=>installStorageBudgets($db));
    check(storageBudget()===$b,'migration can be repeated without double counting');
    query("UPDATE gallery_images SET state='rejected',caption='Reviewed'");
    query('UPDATE files SET bytes=1 WHERE id=?',[$link]);
    check(storageBudget()===$b,'moderation and linked size updates do not change usage');
    atomic(function() use($file) {
        query('UPDATE gallery_images SET thumb=zeroblob(6)');
        query('UPDATE files SET bytes=8 WHERE id=?',[$file]);
        check(storageBudget()['used']===27,'size updates count their actual differences');
        query('DELETE FROM gallery_images');
        query('DELETE FROM native_files');
        query('DELETE FROM files WHERE digest IS NOT NULL');
        check(storageBudget()['used']===3,'object remains counted until its own removal');
        query('DELETE FROM chunks');
        query('DELETE FROM objects');
        check(storageBudget()['used']===0,'removing storage rows releases all corresponding bytes');
    },true);
    check(storageBudget()===$b,'preview rollback restores original totals');
    verifyDatabase();
    $db=null;
}

function storageBudgetTests(string $dir): void {
    global $db;
    require_once __DIR__.'/GalleryTests.php';
    $previous=$db??null;
    $site=$dir.'/upload-budgets';
    $old=[];
    foreach (['CX_DATA','CX_HTTPS','CX_LOCAL_ONLY','CX_DOWNLOADS','CX_SCREENSHOTS','CX_UPLOADS','CX_ATTACHMENT_DIR',
        'CX_CAPTCHA_MODE','CX_CHALLENGE_LOGIN','PHP_INI_SCAN_DIR'] as $key) {
        $old[$key]=getenv($key);
        if ($key!=='PHP_INI_SCAN_DIR') putenv($key);
    }
    try {
        ensure(mkdir($site.'/private',0700,true) && mkdir($site.'/vault',0700),'Cannot create synthetic storage.');
        putenv('CX_DATA='.$site.'/private');
        putenv('CX_LOCAL_ONLY=1');
        putenv('CX_CAPTCHA_MODE=off');
        putenv('CX_ATTACHMENT_DIR='.$site.'/vault');
        storageBudgetUpgrade($site.'/previous.sqlite');
        $db=connect(true);
        $b=storageBudget();
        check($b['used']===0 && $b['daily_mib']===50 && $b['total_mib']===10240,'fresh installation has upload defaults');
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['admin','member','moderator'] as $role)
            add('users',['name'=>$role,'role'=>$role,'joined'=>1,'email'=>$role.'@example.test','password'=>$hash]);
        $board=add('boards',['name'=>'Discussion','access'=>'members']);
        $topic=add('topics',['board'=>$board,'title'=>'Uploads','created'=>1,'updated'=>1]);
        $post=add('posts',['topic'=>$topic,'author'=>2,'body'=>'Starting post','created'=>1]);
        add('gallery_albums',['title'=>'Photography','access'=>'members','created'=>1,'updated'=>1,'allow_members'=>1]);
        rejects(fn()=>chargeMemberUpload(2,10,10),'transaction');
        $memberUsed=static fn(int $id=2): int => (int)value('SELECT bytes FROM member_upload_usage WHERE member=?',[$id]);
        atomic(fn()=>saveAttachment($post,'trial.txt','Preview attachment'),true);
        check(storageBudget()['used']===0 && !$memberUsed(),'preview never consumes the upload allowance');
        rejects(fn()=>atomic(function() use ($post) {
            saveAttachment($post,'trial.txt','A valid document');
            throw new Problem('Cancel the post');
        }),'Cancel the post');
        check(storageBudget()['used']===0 && !$memberUsed(),'late failure restores member allowance and community totals');
        $png=galleryTestPng(40,40,'Synthetic');
        file_put_contents($site.'/photo.png',$png);
        $gd=galleryTestGd($site);
        withServer($site,static function(string $origin) use($site,$topic,$post,$password,$memberUsed,$gd,$png) {
            $login=static function(string $role) use ($origin,$password): TestClient {
                $user=new TestClient($origin);
                $user->request('?p=login');
                $user->action('login',['email'=>$role.'@example.test','password'=>$password]);
                $user->request('?p=settings');
                return $user;
            };
            $owner=$login('admin');
            $member=$login('member');
            $mod=$login('moderator');
            $action='storage-budgets';
            $limits=['daily_mib'=>'1','total_mib'=>'1'];
            $panel=$owner->request('?p=storage');
            check(str_contains($panel,'id="budgets"') && str_contains($panel,'name="daily_mib"')
                && str_contains($panel,'name="total_mib"'),'storage panel exposes both limits');
            $member->request('?p=storage',null,403);
            $member->action($action,$limits,403);
            $mod->action($action,$limits,403);
            $owner->request('',['action'=>$action,'csrf'=>$member->csrf]+$limits,403);
            foreach (['-1','1.5','no','1e3','9999999999999999',''] as $bad)
                $owner->action($action,['total_mib'=>$bad]+$limits,422);
            check(storageBudget()['daily_mib']===50 && storageBudget()['total_mib']===10240,'invalid edits preserve both limits');
            $owner->action($action,$limits);
            check($owner->location==='?p=storage#budgets' && storageBudget()['daily_mib']===1,'successful limit change returns to its section');
            $data=str_repeat('abc ',STORAGE_MIB/4);
            file_put_contents($site.'/report.txt',$data);
            $reply=['id'=>$topic,'body'=>'Report','attachment'=>new CURLFile($site.'/report.txt','text/plain','report.txt')];
            $photo=['id'=>1,'image'=>new CURLFile($site.'/photo.png','image/png','photo.png'),'caption'=>'Example'];
            $member->action('reply',$reply);
            check(storageBudget()['used']===STORAGE_MIB && $memberUsed()===STORAGE_MIB,'member can use the exact allowance');
            $member->action('reply',$reply,429);
            check(value('SELECT count(*) FROM posts')===2 && $memberUsed()===STORAGE_MIB,'daily refusal rolls back the attempted post');
            $mod->action('reply',$reply);
            check(storageBudget()['used']===STORAGE_MIB && $memberUsed(3)===STORAGE_MIB,'reused object counts once in total and once for each uploader');
            $owner->action('storage',['attachment_store'=>'local']);
            $owner->action('reply',$reply,422);
            check(!glob($site.'/vault/monthly_????_??/cx-*.blob') && !$memberUsed(1),'folder copy is refused before writing and staff have no bypass');
            if ($gd) $member->action('gallery-upload',$photo,422);
            $owner->action($action,['daily_mib'=>'1','total_mib'=>'0']);
            if ($gd) $member->action('gallery-upload',$photo,429);
            check(!value('SELECT count(*) FROM gallery_images'),'failed gallery uploads leave no photos');
            query('UPDATE member_upload_usage SET day=day-1 WHERE member=2');
            $member->action('reply',$reply);
            check(storageBudget()['folder_bytes']===STORAGE_MIB && $memberUsed()===STORAGE_MIB
                && value('SELECT count(*) FROM member_upload_usage WHERE member=2')===1,'new UTC day replaces the old charge');
            $owner->action($action,['daily_mib'=>'0','total_mib'=>'0']);
            $member->action('reply',$reply);
            check(storageBudget()['used']===3*STORAGE_MIB && $memberUsed()===2*STORAGE_MIB,'disabled limits continue measuring growth');
            if ($gd) {
                $member->action('gallery-upload',$photo);
                $image=one('SELECT state,bytes+length(thumb) stored FROM gallery_images');
                check($image['state']==='pending' && storageBudget()['gallery_bytes']===$image['stored']
                    && $memberUsed()===2*STORAGE_MIB+max(strlen($png),$image['stored']),'photo and thumbnail share the attachment allowance');
            }
            $owner->action($action,$limits);
            check(str_contains($owner->request('?p=storage'),'Uploads requiring more space are paused'),'lowered ceiling warns about exhausted budget');
            // Batch validation checks the member's remaining bytes before
            // inspecting files for possible storage deduplication.
            $member->action('reply',$reply,429);
            $owner->action($action,['daily_mib'=>'0','total_mib'=>'1']);
            $member->action('reply',$reply,422);
            $file=(int)value('SELECT id FROM files ORDER BY id LIMIT 1');
            check($member->request('?p=file&id='.$file)===$data,'existing downloads still work after limits are lowered');
            $before=storageBudget()['used'];
            atomic(fn()=>putFile($post,'import.txt','Imported data'));
            check(storageBudget()['used']===$before+strlen('Imported data'),'offline object import remains available over the limit and is measured');
        });
        verifyDatabase();
        echo 'Storage budget migration, enforcement and rollback checks passed. '.($gd?'Gallery uploads checked.':'Gallery HTTP upload skipped without GD.').PHP_EOL;
    } finally {
        $db=$previous;
        foreach ($old as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-budgets-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create isolated test folder.');
    try {
        storageBudgetTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
