<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;

// Limit the child only. The test must transfer a file larger than both PHP
// request ceilings without changing php.ini or the suite's other HTTP tests.
function uploadChunksServer(string $site,callable $test): void {
    $sock=stream_socket_server('tcp://127.0.0.1:0');
    $address=stream_socket_get_name($sock,false);
    fclose($sock);
    $log=$site.'/server.log';
    file_put_contents($site.'/public/index.php','<?php require '.var_export(__DIR__.'/Forum.php',true).';');
    $cmd=[PHP_BINARY,'-d','error_reporting=-1','-d','log_errors=1','-d','display_errors=0',
        '-d','upload_max_filesize=256K','-d','post_max_size=512K','-d','upload_tmp_dir=',
        '-S',$address,'-t',$site.'/public'];
    $env=getenv();
    foreach (array_keys($env) as $key) if (str_starts_with(strtoupper($key),'CX_')) unset($env[$key]);
    $env+=['CX_DATA'=>$site.'/data','CX_DB_DRIVER'=>'sqlite','CX_LOCAL_ONLY'=>'1','CX_CAPTCHA_MODE'=>'off'];
    $env['TEMP']=$env['TMP']=$env['TMPDIR']=$site.'/tmp';
    $process=proc_open($cmd,[0=>['pipe','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes,__DIR__,$env,['bypass_shell'=>true]);
    try {
        for ($try=0;$try<75;$try++) {
            $conn=@stream_socket_client('tcp://'.$address,$err,$msg,0.1);
            if ($conn) {fclose($conn);break;}
            usleep(40000);
        }
        ensure((bool)$conn,'Cannot start the chunk transfer test server.');
        $test('http://'.$address);
    } finally {
        fclose($pipes[0]);
        proc_terminate($process);
        proc_close($process);
    }
    check(!preg_match('/PHP (?:Warning|Deprecated|Fatal|Notice)|CommunityEx: /',file_get_contents($log)),'clean chunk transfer server log');
}

function uploadChunksTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/chunks-'.bin2hex(random_bytes(8));
    ensure(mkdir($site,0700),'Cannot create the attachment test fixture.');
    try {
        foreach (['data','public','tmp'] as $folder) ensure(mkdir($site.'/'.$folder,0700),'Cannot prepare fixture directories.');
        $db=connect(true,$site.'/data/community.sqlite');
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Reader'=>'member','Helper'=>'member'] as $name=>$role)
            add('users',compact('name','role')+['joined'=>1,'email'=>strtolower($name).'@example.test','password'=>$hash]);
        add('boards',['name'=>'Workshop','access'=>'members']);
        add('teams',['name'=>'Readers']);
        add('membership',['user'=>2,'team'=>1,'main'=>1]);
        add('group_limits',['team'=>1,'upload_mib'=>4]);
        configure('attachment_types','txt,png');
        configure('flood_publish_hits','50');
        uploadChunksServer($site,static function(string $base) use($password,$site) {
            $login=static function(string $name) use($base,$password):TestClient {
                $client=new TestClient($base);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request('?p=new&id=1');
                return $client;
            };
            $member=$login('reader');
            $second=$login('reader');
            $other=$login('helper');
            $guest=new TestClient($base);
            $guest->request('?p=login');
            $limit=256*1024;
            $piece=static function(string $name,string $data,int $slot=0,int $offset=0,string $batch='') use($limit):array {
                return compact('name','slot','offset','batch')+['size'=>strlen($data),
                    'piece'=>new CURLStringFile(substr($data,$offset,$limit),'chunk.bin','application/octet-stream')];
            };
            $send=static function(array $fields) use($member,$limit):string {
                $body=$member->action('attachment-chunk',$fields,200);
                $json=json_decode($body,true,8,JSON_THROW_ON_ERROR);
                check(str_contains(strtolower($member->headers),'application/json') &&
                    preg_match('/^[a-f0-9]{48}$/D',$json['batch']??'')===1 &&
                    ($fields['batch']==='' || $json['batch']===$fields['batch']) &&
                    $json['offset']===min($fields['size'],$fields['offset']+$limit),'chunk acknowledgement, batch identity and offset');
                return $json['batch'];
            };
            $count=static fn()=>[(int)value('SELECT COUNT(*) FROM topics'),(int)value('SELECT COUNT(*) FROM posts'),
                (int)value('SELECT COUNT(*) FROM files'),(int)value('SELECT COALESCE(SUM(bytes),0) FROM member_upload_usage WHERE member=2')];
            $parts=static fn()=>glob($site.'/data/upload-parts/*.part');
            $form=['title'=>'Workshop notes','body'=>'Here are the workshop notes.','board'=>1];
            $large=str_repeat("Sample notes for the workshop.\n",20000);
            $small="A second note, café.\n";
            $first=$piece('notes.txt',$large);
            $guest->action('attachment-chunk',$first,403);
            $member->request('',['action'=>'attachment-chunk','csrf'=>'expired']+$first,403);
            configure('attachment_types','png');
            $member->action('attachment-chunk',$first,422);
            configure('attachment_types','txt,png');
            configure('group_attachment_1','{"attachment_count":0}');
            $member->action('attachment-chunk',$first,403);
            configure('group_attachment_1','{}');
            configure('group_quota_1','{"attachment_storage_kib":300}');
            $member->action('attachment-chunk',$first,422);
            configure('group_quota_1','{"attachment_kib":300}');
            $member->action('attachment-chunk',$first,422);
            configure('group_quota_1','{}');
            query('UPDATE group_limits SET upload_mib=1 WHERE team=1');
            $member->action('attachment-chunk',['size'=>1048577]+$first,422);
            query('UPDATE group_limits SET upload_mib=4 WHERE team=1');
            $member->action('attachment-chunk',['piece'=>new CURLStringFile($small,'chunk.bin')]+$first,422);
            check($parts()===[],'size, type and group refusals leave no staged bytes');

            $batch=$send($first);
            $next=$piece('notes.txt',$large,0,$limit,$batch);
            $pending=$form+['attachment_batch'=>$batch,'attachment_count'=>1];
            $member->action('attachment-chunk',['batch'=>$batch]+$first,409);
            $member->action('attachment-chunk',$piece('notes.txt',$large,0,$limit*2,$batch),409);
            $member->action('attachment-chunk',$piece('extra.txt',$small,1,0,$batch),409);
            $member->action('attachment-chunk',['name'=>'different.txt']+$next,409);
            foreach ([$other,$second] as $foreign) {
                $foreign->action('attachment-chunk',$next,409);
                $foreign->action('attachment-cancel',compact('batch'),409);
                $foreign->action('create',$pending,409);
            }
            $member->action('create',$pending,409);
            check($count()===[0,0,0,0],'incomplete or unauthorized publication leaves no topic, post, attachment or quota charge');
            $cancel=$member->action('attachment-cancel',compact('batch'),200);
            check(json_decode($cancel,true,8,JSON_THROW_ON_ERROR)['cancelled']===true && $parts()===[],'cancel removes partial file');
            $member->action('attachment-cancel',compact('batch'),409);
            $member->action('attachment-chunk',$next,409);
            $member->action('create',$pending,409);

            // Publication must repeat policy and file checks, even on the last
            // attachment. No earlier write or quota charge should survive.
            $batch=$send($piece('small.txt',$small));
            configure('group_quota_1','{"attachment_total_kib":1}');
            $member->action('attachment-chunk',$piece('second.txt',str_repeat('x',1024),1,0,$batch),422);
            configure('group_quota_1','{}');
            $send($piece('incomplete.png',$small,1,0,$batch));
            $member->action('create',$form+['attachment_batch'=>$batch,'attachment_count'=>2],422);
            check($parts()===[] && $count()===[0,0,0,0],'invalid last file rolls back the entire post and clears staging');
            $batch=$send($piece('small.txt',$small));
            configure('attachment_types','png');
            $member->action('create',$form+['attachment_batch'=>$batch,'attachment_count'=>1],422);
            configure('attachment_types','txt,png');
            check($parts()===[] && $count()===[0,0,0,0],'revoked type permission is rechecked at publication');

            $batch=$send($first);
            for ($offset=$limit;$offset<strlen($large);$offset+=$limit)
                $send($piece('notes.txt',$large,0,$offset,$batch));
            $send($piece('extra.txt',$small,1,0,$batch));
            check($count()===[0,0,0,0],'staging alone does not publish files or consume the daily allowance');
            $publish=$form+['attachment_batch'=>$batch,'attachment_count'=>2];
            $member->action('create',['attachment_count'=>1]+$publish,409);
            $member->action('create',['attachment'=>new CURLStringFile($small,'native.txt','text/plain')]+$publish,422);
            $member->action('create',$publish);
            $size=strlen($large)+strlen($small);
            check($parts()===[] && $count()===[1,1,2,$size],'one topic and two files charged once and removed from staging');
            foreach (['notes.txt'=>$large,'extra.txt'=>$small] as $name=>$bytes) {
                $row=one('SELECT * FROM files WHERE post=1 AND name=?',[$name]);
                check($row && $row['bytes']===strlen($bytes) && $row['digest']===hash('sha256',$bytes),'reassembled attachment digest and length');
                $url='?p=file&id='.$row['id'];
                check($member->request($url)===$bytes,'exact attachment bytes delivered to an authorized reader');
                $guest->request($url,null,404);
            }
            // Change the text to exercise the batch check independently of spam filtering.
            $member->action('create',['title'=>'Another subject','body'=>'Updated workshop description.']+$publish,409);
            check($count()===[1,1,2,$size],'consumed batch cannot create a second topic or double charge');

            $reply=['id'=>1,'body'=>'Here is the revised copy.'];
            $updated="New material.\n";
            $batch=$send($piece('revised.txt',$updated));
            $member->action('reply',$reply+['attachment_batch'=>$batch,'attachment_count'=>1]);
            $size+=strlen($updated);
            check($count()===[1,2,3,$size] && value('SELECT digest FROM files WHERE post=2')===hash('sha256',$updated),
                'staged file attached to reply');
            $member->action('reply',['id'=>1,'body'=>'An ordinary multipart reply.','attachment_count'=>1,
                'attachment'=>new CURLStringFile($small,'native.txt','text/plain')]);
            $member->action('reply',['id'=>1,'body'=>'No file needed.']);
            $size+=strlen($small);
            check($count()===[1,4,4,$size] && value('SELECT name FROM files WHERE post=3')==='native.txt',
                'ordinary forms with and without files still work');

            $before=$count();
            if (class_exists(ZipArchive::class)) {
                configure('attachment_types','txt,png,zip');
                $zip=new ZipArchive();
                $path=$site.'/notes.zip';
                check($zip->open($path,ZipArchive::CREATE|ZipArchive::EXCL)===true && $zip->addFromString('notes.txt',$small)
                    && $zip->close(),'synthetic archive fixture');
                $bytes=file_get_contents($path);
                $batch=$send($piece('notes.zip',$bytes));
                $member->action('reply',['id'=>1,'body'=>'Workshop archive.','attachment_batch'=>$batch,'attachment_count'=>1]);
                $before=[1,5,5,$size+strlen($bytes)];
                check($count()===$before && value('SELECT digest FROM files WHERE post=5')===hash('sha256',$bytes),
                    'staged archive passes the same checks as a direct upload');
            }
            $batch=$send($first);
            query('UPDATE users SET version=version+1 WHERE id=2');
            $member->action('attachment-chunk',$piece('notes.txt',$large,0,$limit,$batch),403);
            check($count()===$before,'expired session cannot continue the transfer');

            // An abandoned upload is swept during a later transfer. Only
            // expired part files owned by the transfer service are eligible.
            $abandoned=$parts();
            $marker=$site.'/data/upload-parts/keep.txt';
            $old=time()-3600;
            check(count($abandoned)===1 && touch($abandoned[0],$old) && touch($marker,$old),'age the abandoned upload');
            $body=$other->action('attachment-chunk',$piece('new.txt',$small),200);
            clearstatcache();
            check(!file_exists($abandoned[0]) && is_file($marker) && count($parts())===1,'sweep preserves unrelated files and new upload');
            $other->action('attachment-cancel',['batch'=>json_decode($body,true,8,JSON_THROW_ON_ERROR)['batch']],200);
            check($parts()===[],'no staged uploads left after cancellation');
        });
    } finally {
        $db=$old;
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    uploadChunksTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
