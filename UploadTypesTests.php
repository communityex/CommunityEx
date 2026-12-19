<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function uploadArchiveChecks(string $path): void {
    $probe=static function(callable $populate,string $reason) use($path) {
        $zip=new ZipArchive();
        ensure($zip->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)===true,'Cannot create ZIP sample.');
        $populate($zip);
        ensure($zip->close(),'Cannot close ZIP sample.');
        rejects(fn()=>checkPostArchive($path,['txt'=>'text/plain']),$reason);
    };
    $probe(static fn($z)=>$z->addFromString('folder/CON.txt','Sample'),'Invalid ZIP path');
    $probe(static function($z) {
        $z->addFromString('First.txt','Sample');
        $z->addFromString('first.txt','Second sample');
    },'duplicate ZIP filename');
    $probe(static function($z) {
        $z->addFromString('note.txt','Sample');
        $z->setExternalAttributesName('note.txt',ZipArchive::OPSYS_UNIX,0120777<<16);
    },'ZIP links');
    $probe(static function($z) {
        for ($i=0;$i<129;$i++) $z->addFromString("notes-$i.txt",'Sample');
    },'128 entries');
    $probe(static fn($z)=>$z->addFromString('large.txt',str_repeat('a',NATIVE_LIMIT+1)),'5 MiB');
    if (ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256)) {
        $probe(static function($z) {
            $z->addFromString('notes.txt','Sample');
            $z->setEncryptionName('notes.txt',ZipArchive::EM_AES_256,bin2hex(random_bytes(16)));
        },'unencrypted ZIP');
    }
}

function uploadTypesTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/upload-types';
    $env=[];
    foreach (['CX_DATA','CX_ATTACHMENT_DIR','CX_DOWNLOADS','CX_SCREENSHOTS','CX_UPLOADS','CX_HTTPS','CX_LOCAL_ONLY','CX_CAPTCHA_MODE','CX_CHALLENGE_LOGIN'] as $key) {
        $env[$key]=getenv($key);
        putenv($key);
    }
    try {
        ensure(mkdir($site.'/private',0700,true) && mkdir($site.'/files',0700),'Cannot create test directories.');
        putenv('CX_DATA='.$site.'/private');
        putenv('CX_ATTACHMENT_DIR='.$site.'/files');
        putenv('CX_LOCAL_ONLY=1');
        putenv('CX_CAPTCHA_MODE=off');
        $db=connect(true);
        $password=bin2hex(random_bytes(20));
        $hash=passwordFor($password);
        foreach (['admin','member','moderator'] as $role)
            add('users',['name'=>$role,'email'=>$role.'@example.test','joined'=>1,'role'=>$role,'password'=>$hash]);
        add('boards',['name'=>'Private forum','access'=>'members']);
        $text="Instructions for a community workshop.\n";
        $gif=base64_decode('R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==',true);
        file_put_contents($site.'/notes.txt',$text);
        file_put_contents($site.'/test.gif',$gif);
        if (class_exists(ZipArchive::class)) uploadArchiveChecks($site.'/archive-checks.zip');
        withServer($site,static function(string $base) use($site,$password,$text,$gif) {
            $login=static function(string $role) use($base,$password): TestClient {
                $actor=new TestClient($base);
                $actor->request('?p=login');
                $actor->action('login',['email'=>$role.'@example.test','password'=>$password]);
                $actor->request('?p=settings');
                return $actor;
            };
            $admin=$login('admin');
            $member=$login('member');
            $mod=$login('moderator');
            $guest=new TestClient($base);
            $policy=static function(array $types,int $status=303) use($admin): void {
                $params=[];
                foreach ($types as $i=>$type) $params["types[$i]"]=$type;
                $admin->action('upload-types',$params,$status);
            };
            $initial=$admin->request('?p=storage');
            check(str_contains($initial,'Permitted file types') && str_contains($initial,'value="upload-types"'),'administrator policy form');
            check(substr_count($initial,'name="types[]"')===7 && str_contains($initial,'value="txt" checked') && !str_contains($initial,'value="gif" checked'),'supported types and default state');
            $member->action('upload-types',['types[0]'=>'gif'],403);
            $mod->action('upload-types',['types[0]'=>'gif'],403);
            $admin->request('',['action'=>'upload-types','csrf'=>$member->csrf,'types[0]'=>'gif'],403);
            $admin->action('upload-types',['types'=>'gif'],422);
            foreach ([['php'],['txt','html'],['svg'],['txt','txt'],['zip']] as $invalid) $policy($invalid,422);
            check(setting('attachment_types')==='' && !value('SELECT count(*) FROM audit'),'invalid or unauthorized policies have no effect');
            $new=$member->request('?p=new&id=1');
            check(str_contains($new,'accept=".png,.jpg,.jpeg,.webp,.txt,.pdf"') && str_contains($new,'PNG, JPEG, WebP, TXT, PDF'),'existing defaults honored');
            $topic=['board'=>1,'title'=>'Project documents','body'=>'Post a note'];
            $txt=new CURLFile($site.'/notes.txt','text/plain','Manual.TXT');
            $picture=new CURLFile($site.'/test.gif','image/gif','pixel.gif');
            $member->action('create',$topic+['attachment'=>$picture],422);
            check(!value('SELECT count(*) FROM topics'),'disallowed attachment rolls back the whole topic');
            $member->action('create',$topic+['attachment'=>$txt]);
            $topicId=value('SELECT id FROM topics');
            $url='?p=topic&id='.$topicId;
            $original='?p=file&id='.value("SELECT id FROM files WHERE name='Manual.txt'");
            $guest->request($original,null,404);
            check($member->request($original)===$text,'member can download authorized text');
            foreach (['application/octet-stream','attachment;','nosniff','sandbox'] as $header)
                check(str_contains(strtolower($member->headers),$header),'safe download header '.$header);
            $member->request(str_replace('?p=file','?p=preview',$original),null,404);

            $policy(['gif']);
            check($admin->location==='?p=storage#attachments' && setting('attachment_types')==='gif','policy saved independently');
            $admin->action('storage',['attachment_store'=>'local']);
            check(setting('attachment_types')==='gif','saving paths preserves upload policy');
            foreach ([$url,'?p=new&id=1'] as $page) {
                $form=$member->request($page);
                check(str_contains($form,'accept=".gif"') && preg_match('/data-bytes="([0-9]+)"/',$form,$cap)
                    && (int)$cap[1]>0 && (int)$cap[1]<=5*1048576 && str_contains($form,' × '.postUploadSize((int)$cap[1]).' · GIF') && !str_contains($form,'JPEG, WebP'),'current chooser and hint on '.$page);
            }
            $reply=['id'=>$topicId,'body'=>'New image'];
            $member->action('reply',$reply+['attachment'=>$txt],422);
            $member->action('reply',$reply+['attachment'=>new CURLFile($site.'/notes.txt','image/gif','pixel.gif')],422);
            $member->action('reply',$reply+['attachment'=>new CURLFile($site.'/test.gif','image/gif','pixel.php.gif')],422);
            check(!glob($site.'/files/monthly_????_??/*.blob') && value('SELECT count(*) FROM posts')===1,'disabled or mislabeled files roll back before writing any bytes');
            $member->action('reply',$reply+['attachment'=>$picture]);
            $pictureId=value("SELECT id FROM files WHERE name='pixel.gif'");
            check(value('SELECT count(*) FROM native_files')===1 && $member->request('?p=file&id='.$pictureId)===$gif,'allowed image and private store');
            if (str_contains($member->request('?p=topic&id='.$topicId),'?p=preview&amp;id='.$pictureId.'&amp;size=thumb')) {
                $rendered=$member->request('?p=preview&id='.$pictureId);
                check($rendered!==$gif && getimagesizefromstring($rendered)['mime']==='image/png','GIF becomes a static PNG preview');
            } else $member->request('?p=preview&id='.$pictureId,null,404);
            $guest->request('?p=preview&id='.$pictureId,null,404);
            $policy([]);
            check(!postFormats() && setting('attachment_store')==='local','disable all without changing storage');
            foreach ([$url,'?p=new&id=1'] as $page) {
                $form=$member->request($page);
                check(!str_contains($form,'name="attachment[]"') && !str_contains($form,'data-remove'),'disabled control absent from '.$page);
            }
            $admin->action('reply',$reply+['attachment'=>$picture],422);
            $member->action('create',$topic+['attachment'=>$txt],422);
            $member->action('reply',['id'=>$topicId,'body'=>'Text only']);
            check(value('SELECT count(*) FROM posts')===3 && count(glob($site.'/files/monthly_????_??/*.blob'))===1,'staff also subject to policy and ordinary text still works');
            check($member->request($original)===$text && $member->request('?p=file&id='.$pictureId)===$gif,'historical files unaffected by disabled uploads');
            rejects(fn()=>atomic(fn()=>saveAttachment(1,'extra.txt',$text)),'disabled');
            $admin->action('storage',['attachment_store'=>'database']);
            $policy(['jpeg','txt']);
            check(str_contains($member->request($url),'accept=".jpg,.jpeg,.txt"'),'JPEG format includes both extensions');
            rejects(fn()=>atomic(fn()=>saveAttachment(1,'extra.gif',$gif)),'Unsupported');
            $admin->action('reply',$reply+['attachment'=>new CURLFile($site.'/notes.txt','text/plain','notes.php')],422);
            if (class_exists(ZipArchive::class)) {
                $archive=static function(array $entries) use($site): CURLFile {
                    $path=$site.'/sample.zip';
                    $zip=new ZipArchive();
                    ensure($zip->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)===true,'Cannot create ZIP fixture.');
                    foreach ($entries as $name=>$bytes) $zip->addFromString($name,$bytes);
                    ensure($zip->close(),'Cannot save ZIP fixture.');
                    return new CURLFile($path,'application/zip','workshop.zip');
                };
                $admin->action('reply',$reply+['attachment'=>$archive(['notes.txt'=>$text])],422);
                $policy(['zip','txt']);
                check(str_contains($member->request($url),'accept=".txt,.zip"'),'optional archive chooser');
                foreach ([['nested.zip'=>$text],['unlisted.gif'=>$gif],['notes.txt'=>$gif],['examples/sample.html'=>$text]] as $entries)
                    $admin->action('reply',$reply+['attachment'=>$archive($entries)],422);
                check(!value("SELECT 1 FROM files WHERE name='workshop.zip'"),'unsafe and disabled archive entries refused');
                $admin->action('reply',$reply+['attachment'=>$archive(['examples/notes.txt'=>$text])]);
                $id=value("SELECT id FROM files WHERE name='workshop.zip'");
                $guest->request('?p=file&id='.$id,null,404);
                $member->request('?p=preview&id='.$id,null,404);
                check($member->request('?p=file&id='.$id)===file_get_contents($site.'/sample.zip'),'archive download byte-for-byte');
                check(str_contains(strtolower($member->headers),'content-disposition: attachment'),'ZIP only offered for download');
            } else {
                $policy(['txt','zip'],422);
                check(str_contains($initial,'value="zip" disabled'),'unavailable ZIP option disabled');
            }
            $policy(explode(',',POST_FORMAT_DEFAULTS));
            check(setting('attachment_types')===POST_FORMAT_DEFAULTS,'administrator can restore defaults');
        });
        verifyDatabase();
        echo "Upload policy, editor and download checks passed.\n";
    } finally {
        $db=$old;
        foreach ($env as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $folder=dirname(__DIR__).'/.upload-check-'.bin2hex(random_bytes(12));
    ensure(mkdir($folder,0700),'Cannot create isolated attachment test directory.');
    try {
        uploadTypesTests($folder);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($folder);}
}
