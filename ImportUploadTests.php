<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/Actions.php';
require_once __DIR__.'/AdminImports.php';
require_once __DIR__.'/ImportUpload.php';
require_once __DIR__.'/UploadChunksTests.php';

function importUploadTests(string $dir): void {
    global $db,$admin;
    $before=[$db??null,$admin??null,$_SESSION??null,$_POST,$_FILES,$_SERVER['REQUEST_METHOD']??null];
    $data=getenv('CX_DATA');
    $budget=getenv('CX_IMPORT_UPLOAD_BYTES');
    $site=$dir.'/backup-chunks-'.bin2hex(random_bytes(8));
    ensure(mkdir($site,0700),'Cannot create import transfer test directory.');
    try {
        foreach (['public','data','tmp'] as $folder) ensure(mkdir($site.'/'.$folder,0700),'Cannot prepare import fixture.');
        putenv('CX_DATA='.$site.'/data');
        $db=connect(true,$site.'/data/community.sqlite');
        $password=bin2hex(random_bytes(20));
        add('users',['name'=>'Owner','role'=>'admin','joined'=>1,'email'=>'owner@example.test','password'=>passwordFor($password)]);
        configure('registration','closed');
        $admin=true;
        $_SERVER['REQUEST_METHOD']='POST';
        $_SESSION=['uid'=>1,'version'=>1,'csrf'=>bin2hex(random_bytes(32))];
        $meta=['name'=>'Backup.sql','size'=>'3000','fingerprint'=>hash('sha256','fixture')];
        $start=static fn()=>ImportUpload::handle('import-upload-start');
        $_POST=['csrf'=>$_SESSION['csrf']]+$meta;
        $_FILES=[];
        putenv('CX_IMPORT_UPLOAD_BYTES=0');
        rejects($start,'disabled');
        putenv('CX_IMPORT_UPLOAD_BYTES=4096');
        $admin=false;
        rejects($start,'Administrator');
        $admin=true;
        $_SERVER['REQUEST_METHOD']='GET';
        rejects($start,'Form expired');
        $_SERVER['REQUEST_METHOD']='POST';
        $inbox=$site.'/data/import-inbox';
        check(!file_exists($inbox),'disabled, unauthenticated and GET requests cannot provision an inbox');
        $first=$start();
        check($first['offset']===0 && !AdminImport::choices(),'no unfinished files offered as backups');
        rejects($start,'budget');
        $stem=$inbox.'/.upload-'.$first['id'];
        $keep=$inbox.'/operator.sql';
        file_put_contents($keep,'SELECT 1;');
        touch($keep,time()-90000);
        touch($stem.'.json',time()-90000);
        $_POST['id']=$first['id'];
        rejects($start,'expired');
        unset($_POST['id']);
        $last=$start();
        check(!is_file($stem.'.part') && !is_file($stem.'.json') && file_get_contents($keep)==='SELECT 1;',
            'the next start recovers expired space without touching operator files');
        $_POST['id']=$last['id'];
        $_SESSION['version']=2;
        query('UPDATE users SET version=2');
        rejects($start,'expired');
        $_SESSION['version']=1;
        query('UPDATE users SET version=1');
        check(ImportUpload::handle('import-upload-cancel')===['cancelled'=>true],'cancel releases reserved space');
        unset($_POST['id']);
        $_POST['name']='archive.tgz';
        $moved=$start();
        $stem=$inbox.'/.upload-'.$moved['id'];
        if (PHP_OS_FAMILY!=='Windows')
            check(!(fileperms($stem.'.part')&0077) && !(fileperms($stem.'.json')&0077),'owner-only upload permissions');
        // Simulate moving a completed file to operator storage. The retained
        // retry record alone must not block a replacement upload for 24 hours.
        $item=json_decode(file_get_contents($stem.'.json'),true,8,JSON_THROW_ON_ERROR);
        file_put_contents($stem.'.part',str_repeat('x',3000));
        $item['offset']=3000;
        file_put_contents($stem.'.json',json_encode($item,JSON_THROW_ON_ERROR));
        $_POST['id']=$moved['id'];
        $done=ImportUpload::handle('import-upload-finish');
        check(str_ends_with($done['backup'],'.tar.gz'),'short TAR names use the canonical inbox extension');
        unset($_POST['id']);
        $_POST['name']='another.sql';
        rejects($start,'budget');
        ensure(rename($inbox.'/'.$done['backup'],$site.'/removed.tar.gz'),'stage operator move');
        $retry=$start();
        $_POST['id']=$retry['id'];
        check(ImportUpload::handle('import-upload-cancel')===['cancelled'=>true],'operator move releases the budget');
        unlink($keep);
        query('DELETE FROM limits');

        // Exercise real PHP multipart handling at 256 KiB per file and 512 KiB
        // per request. Neither temporary site nor server uses the caller's DB.
        uploadChunksServer($site,static function(string $base) use ($password,$inbox) {
            $login=static function() use ($base,$password): TestClient {
                $owner=new TestClient($base,false);
                $owner->request('?p=login');
                $owner->action('login',['email'=>'owner@example.test','password'=>$password]);
                return $owner;
            };
            $owner=$login();
            $bytes="-- Synthetic archive\n".str_repeat("-- Discussion text for streaming tests\n",20000).
                "INSERT INTO mybb_forums (fid,pid,type,name,active) VALUES (1,0,'f','Projects',1);\n";
            $source=static fn(string $bytes,string $name)=>['name'=>$name,'size'=>(string)strlen($bytes),'fingerprint'=>hash('sha256',$bytes)];
            $args=$source($bytes,'My backup 01.sql');
            $start='import-upload-start';
            $part='import-upload-part';
            $finish='import-upload-finish';
            $cancel='import-upload-cancel';
            $decode=static fn(string $body)=>json_decode($body,true,8,JSON_THROW_ON_ERROR);
            $piece=static fn(string $id,int $offset,string $bytes)=>[
                'id'=>$id,'offset'=>(string)$offset,'sha256'=>hash('sha256',$bytes),
                'chunk'=>new CURLStringFile($bytes,'block.bin','application/octet-stream')
            ];
            $owner->action($start,$args,403);
            $owner->unlockAdmin($password);
            $owner->request('',['action'=>$start,'csrf'=>'stale']+$args,403);
            foreach (['../a.sql','c:\archive.sql','a.sql.zip','a.gz','a.tar','a.tgz.gz','a.sql.php','report.sql:bad.sql'] as $bad)
                $owner->action($start,['name'=>$bad]+$args,422);
            $owner->action($start,['fingerprint'=>'bad']+$args,422);
            $owner->action($start,['size'=>'-5']+$args,422);
            $owner->action($start,['size'=>'0']+$args,422);
            $owner->action($start,['id'=>'../draft']+$args,409);
            configure('registration','open');
            $owner->action($start,$args,409);
            configure('registration','closed');
            $batch=$decode($owner->action($start,$args,200));
            $id=$batch['id'];
            $limit=$batch['chunkSize'];
            check(strlen($bytes)>524288 && $limit===262144 && $batch['offset']===0 && !$batch['complete'],'browser backup exceeds both host upload limits');
            $pending=compact('id');
            $chunk=substr($bytes,0,$limit);
            $first=$piece($id,0,$chunk);
            $owner->action($part,$piece($id,0,$chunk.'x'),413);
            $owner->action($part,$piece($id,1,$chunk),409);
            $owner->action($part,['sha256'=>str_repeat('a',64)]+$first,422);
            $owner->action($part,$piece($id,0,"SQL\0"),422);
            $owner->action($part,$piece($id,0,gzencode($bytes)),422);
            $owner->action($finish,$pending,409);
            check($decode($owner->action($part,$first,200))['offset']===$limit,'first validated chunk advances the offset');
            check($decode($owner->action($part,$first,200))['offset']===$limit,'lost response retries are idempotent');
            $owner->action($part,$piece($id,0,'changed'),409);
            $owner->action($start,['fingerprint'=>hash('sha256','wrong')]+$pending+$args,409);
            $owner->action($start,['name'=>'other.sql']+$pending+$args,409);
            $owner->action($start,['size'=>'3']+$pending+$args,409);
            check(!AdminImport::choices(),'an interrupted backup stays private and unavailable to the converter');
            file_put_contents($inbox.'/.upload-'.$id.'.part','interrupted tail',FILE_APPEND);
            $owner=$login();
            $owner->action($start,$pending+$args,403);
            $owner->unlockAdmin($password);
            $next=$decode($owner->action($start,$pending+$args,200));
            check($next['id']===$id && $next['offset']===$limit,'the owner resumes after a separate admin sign-in');
            for ($offset=$limit;$offset<strlen($bytes);$offset+=65536) {
                $slice=substr($bytes,$offset,65536);
                $next=$decode($owner->action($part,$piece($id,$offset,$slice),200));
                check($next['offset']===$offset+strlen($slice) && !$next['complete'],'variable chunk sizes preserve the checkpoint');
            }
            $owner->action($part,$piece($id,strlen($bytes),'more'),409);
            $done=$decode($owner->action($finish,$pending,200));
            check($done['complete'] && isset(AdminImport::choices()[$done['backup']]) &&
                file_get_contents($inbox.'/'.$done['backup'])===$bytes,'final backup is selectable with exact original bytes');
            check($decode($owner->action($finish,$pending,200))===$done && $decode($owner->action($start,$pending+$args,200))===$done,
                'repeated finish or resume reuses the same inbox item');
            $owner->action($cancel,$pending,200);
            check(is_file($inbox.'/'.$done['backup']),'late cancellation cannot delete a completed backup');
            $gzip=gzencode($bytes);
            $compressed=$source($gzip,'archive.SQL.GZ');
            $next=$decode($owner->action($start,$compressed,200));
            $owner->action($part,$piece($next['id'],0,'not gzip'),422);
            $owner->action($part,$piece($next['id'],0,$gzip),200);
            $item=$decode($owner->action($finish,['id'=>$next['id']],200));
            check(str_ends_with($item['backup'],'.sql.gz') && file_get_contents($inbox.'/'.$item['backup'])===$gzip,
                'gzip remains compressed until the validation worker opens it');
            // A genuine gzip-compressed tar stream. Only the worker should
            // inspect its members. The uploader preserves every archive byte.
            $header=pack('a100a8a8a8a12a12a8a1a100a6a2','forums.sql',"0000600\0","0000000\0","0000000\0",
                sprintf("%011o\0",strlen($bytes)),"00000000000\0",'        ','0','',"ustar\0",'00');
            $header=str_pad($header,512,"\0");
            $header=substr_replace($header,sprintf("%06o\0 ",array_sum(unpack('C*',$header))),148,8);
            $tar=gzencode($header.$bytes.str_repeat("\0",1024+(512-strlen($bytes)%512)%512));
            foreach (['forums.TAR.GZ','backup.tgz'] as $filename) {
                $archive=$source($tar,$filename);
                $next=$decode($owner->action($start,$archive,200));
                $owner->action($part,$piece($next['id'],0,'plain text'),422);
                $owner->action($part,$piece($next['id'],0,substr($tar,0,16)),200);
                $resume=$decode($owner->action($start,['id'=>$next['id']]+$archive,200));
                check($resume['offset']===16,'tar metadata supports resumed transfer');
                $owner->action($part,$piece($next['id'],16,substr($tar,16)),200);
                $item=$decode($owner->action($finish,['id'=>$next['id']],200));
                check(str_ends_with($item['backup'],'.tar.gz') && file_get_contents($inbox.'/'.$item['backup'])===$tar,
                    'tar.gz and tgz stay compressed with canonical extension');
            }
            $next=$decode($owner->action($start,$args,200));
            $owner->action($part,$piece($next['id'],0,$chunk),200);
            $owner->action($cancel,['id'=>$next['id']],200);
            $owner->action($part,$piece($next['id'],0,$chunk),409);
            check(count(AdminImport::choices())===4 && !glob($inbox.'/.upload-*.part') && AdminImport::ready(),
                'cancel removes only the selected draft and publication has not begun');
        });
    } finally {
        $db=null;
        [$db,$admin,$_SESSION,$_POST,$_FILES,$method]=$before;
        putenv($data===false?'CX_DATA':'CX_DATA='.$data);
        putenv($budget===false?'CX_IMPORT_UPLOAD_BYTES':'CX_IMPORT_UPLOAD_BYTES='.$budget);
        if ($method===null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD']=$method;
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    importUploadTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
