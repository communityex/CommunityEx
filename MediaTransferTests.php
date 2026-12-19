<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/MediaTransfer.php';

function mediaTransferTests(string $dir): void {
    global $db;
    $original=$db??null;
    $env=[];
    foreach (['CX_DATA','CX_DB_DRIVER','CX_ATTACHMENT_DIR','CX_UPLOADS','CX_DOWNLOADS','CX_SCREENSHOTS',
              'CX_MEDIA_PASSWORD','CX_MEDIA_KEY_PASSPHRASE'] as $key) {
        $env[$key]=getenv($key);
        putenv($key);
    }
    $site=$dir.'/media-transfer';
    $library=$site.'/library';
    $target=$site.'/target';
    $profiles=$site.'/private/media-sources';
    try {
        foreach ([$profiles,$library.'/imports',$target] as $folder)
            ensure(mkdir($folder,0700,true),'Cannot create the media transfer fixture.');
        putenv('CX_DATA='.$site.'/private');
        putenv('CX_UPLOADS='.$library);
        $db=connect(true);
        $board=add('boards',['name'=>'Transfer']);
        $topic=add('topics',['board'=>$board,'title'=>'Example','created'=>1,'updated'=>1]);
        $post=add('posts',['topic'=>$topic,'body'=>'Example','created'=>1]);
        $link=static function(string $name,int $size,?string $sha=null,string $root='uploads') use($post): void {
            $id=add('files',['post'=>$post,'name'=>basename($name),'bytes'=>$size]);
            add('media',['file'=>$id,'root'=>$root,'relative_path'=>$name,'expected'=>$size,'sha256'=>$sha]);
        };
        $run=static fn(bool $apply,?string $profile=null)=>MediaTransfer::run('uploads',$target,$profile,$apply);
        foreach (['','../outside','/absolute','a/../b','a//b','a\\b','a:b',"a\nb",'a%2Fb','a?b','#name',
                  '.hidden/file','con.txt','AUX','a/COM1.jpg','file.','file ','file.PHP.jpg','file.phtml',
                  'file.phar','a/'.str_repeat('x',256)] as $path)
            check(!MediaSource::relative($path),'Unsafe media path rejected');
        check(MediaSource::relative('imports/café 01.png'),'UTF-8 media name accepted');
        rejects(fn()=>MediaTransfer::run('other',$target,null,false),'Choose uploads');
        rejects(fn()=>MediaTransfer::run('downloads',$target,null,false),'Configure the source');
        foreach ([$site.'/private',$library,$library.'/imports',$site] as $path)
            rejects(fn()=>MediaTransfer::run('uploads',$path,null,true),'separate private folder');
        rejects(fn()=>MediaTransfer::run('uploads',$site.'/absent',null,true),'existing absolute');
        rejects(fn()=>$run(false,'../source'),'short lowercase');
        rejects(fn()=>$run(false,'absent'),'private media profile');

        // Two references share one object. One came from an export without sizes.
        $bytes=str_repeat("\x00\xff",524288).'tail';
        $name='imports/photo 01.bin';
        $sha=hash('sha256',$bytes);
        $link($name,strlen($bytes),$sha);
        $link($name,0);
        $link('unknown.bin',0);
        $link('other.bin',5,null,'downloads');
        file_put_contents($library.'/'.$name,$bytes);
        file_put_contents($library.'/unknown.bin','abc');
        file_put_contents($library.'/other.bin','other');
        file_put_contents($library.'/unlisted.bin','skip');
        $plan=$run(false);
        check($plan['mode']==='preview' && $plan['source']==='local' && $plan['references']===3 && $plan['paths']===2,
            'Plan counts unique paths in one library');
        check($plan['expected_bytes']===strlen($bytes) && $plan['unknown_sizes']===1 && $plan['results']===['planned'=>2],
            'Unknown sizes and shared paths counted once');
        check($plan['copied_bytes']===0 && scandir($target)===['.','..'],'Preview creates no directories or files');

        // All profile checks are offline, including the dry run for a valid profile.
        $profile=static function(array $options) use($profiles): void {
            $file=$profiles.'/example.json';
            file_put_contents($file,json_encode($options,JSON_THROW_ON_ERROR));
            if (PHP_OS_FAMILY!=='Windows') ensure(chmod($file,0600),'Cannot secure test profile.');
            clearstatcache(true,$file);
        };
        $profile(['protocol'=>'https']);
        rejects(fn()=>$run(false,'example'),'Choose sftp');
        $profile(['protocol'=>'sftp','password'=>'example']);
        rejects(fn()=>$run(false,'example'),'Supply secrets outside');
        $base=['host'=>'127.0.0.1','username'=>'example','base'=>'/media'];
        $protocols=extension_loaded('curl')?curl_version()['protocols']:[];
        if (in_array('ftp',$protocols,true)) {
            $ftp=['protocol'=>'ftp']+$base;
            foreach ([[['base'=>'/'],'absolute media'],[['base'=>'/a/../b'],'absolute media'],
                      [['port'=>65536],'numeric port'],[['host'=>'user@host'],'server name'],
                      [['max_bytes'=>0],'positive byte'],[['key'=>true],'SSH options'],[[],'Plain FTP']] as [$fields,$error]) {
                $profile($fields+$ftp);
                rejects(fn()=>$run(false,'example'),$error);
            }
            $profile(['allow_plain_ftp'=>true,'max_bytes'=>100]+$ftp);
            $remote=$run(false,'example');
            check($remote['source']==='ftp' && $remote['results']['over profile limit']===1,'Profile byte ceiling');
            rejects(fn()=>$run(true,'example'),'CX_MEDIA_PASSWORD');
        }
        if (in_array('sftp',$protocols,true) && defined('CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256')) {
            $profile(['protocol'=>'sftp']+$base);
            rejects(fn()=>$run(false,'example'),'host fingerprint');
            $profile(['protocol'=>'ssh','host_sha256'=>'SHA256:'.rtrim(base64_encode(hash('sha256','example',true)),'=')]+$base);
            check($run(false,'example')['results']===['planned'=>2],'SSH alias accepts an unpadded SHA256 pin');
        }
        check(scandir($target)===['.','..'],'Profile checks leave staging empty');
        $copy=$run(true);
        check($copy['results']===['copied'=>2] && $copy['copied_bytes']===strlen($bytes)+3,'Copy only referenced files');
        check(file_get_contents($target.'/'.$name)===$bytes && file_get_contents($target.'/unknown.bin')==='abc',
            'Chunked binary copy preserves exact bytes');
        check(!file_exists($target.'/other.bin') && !file_exists($target.'/unlisted.bin'),'Skip other libraries and unrelated files');
        $repeat=$run(true);
        check($repeat['results']===['unchanged'=>2] && $repeat['copied_bytes']===0,'Repeated copy skips identical objects');

        // Exercise failures in a single batch and retry once the missing object arrives.
        file_put_contents($target.'/unknown.bin','xyz');
        $link('missing.bin',3);
        $link('short.bin',4);
        $link('empty.bin',0);
        $link('wrong.bin',3,hash('sha256','xyz'));
        $link('duplicate.bin',3);
        $link('duplicate.bin',4);
        $link('digests.bin',3,hash('sha256','xyz'));
        $link('digests.bin',3,hash('sha256','abc'));
        $link('malformed.bin',3,'invalid');
        $link('../outside.bin',3);
        foreach (['short.bin','wrong.bin','duplicate.bin','digests.bin','malformed.bin','../outside.bin'] as $file)
            file_put_contents($library.'/'.$file,'abc');
        file_put_contents($library.'/empty.bin','');
        $fail=$run(true);
        foreach (['unchanged'=>1,'conflict'=>1,'missing'=>1,'size mismatch'=>2,'hash mismatch'=>1,
                  'conflicting records'=>3,'unsafe'=>1] as $status=>$count)
            check(($fail['results'][$status]??0)===$count,'Media copy status '.$status);
        check($fail['unresolved']===9 && $fail['copied_bytes']===0 && count($fail['examples'])===9,'Failed transfers accounted for');
        foreach ($fail['examples'] as $item) check(array_keys($item)===['file','reason'],'Diagnostics omit source paths');
        check(scandir($target)===['.','..','imports','unknown.bin'] && file_get_contents($target.'/unknown.bin')==='xyz',
            'No partial files or overwrites after failure');
        file_put_contents($library.'/missing.bin','new');
        $retry=$run(true);
        check($retry['copied_bytes']===3 && $retry['unresolved']===8 && file_get_contents($target.'/missing.bin')==='new',
            'Retry publishes recovered file without disturbing conflicts');
        check(storageChoices('uploads')===[$library] && chosenRoot('uploads')===$library && setting('path_uploads')==='',
            'Copy never approves or activates the staging directory');
        check(file_get_contents($library.'/unknown.bin')==='abc' && hash_file('sha256',$library.'/'.$name)===$sha,
            'Source bytes remain untouched');
    } finally {
        $db=$original;
        foreach ($env as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-copy-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create media copy directory.');
    try {
        mediaTransferTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {
        clearTestDir($dir);
    }
}
