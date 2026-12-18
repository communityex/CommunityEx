<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }

function mediaTests(string $dir): void {
    global $db;
    $original=$db??null;
    $env=[];
    foreach (['CX_DATA','CX_LOCAL_ONLY','CX_HTTPS','CX_DOWNLOADS','CX_SCREENSHOTS','CX_UPLOADS'] as $var) {
        $env[$var]=getenv($var);
        putenv($var);
    }
    $test=$dir.'/media-http';
    $library=$test.'/library';
    try {
        ensure(mkdir($library,0700,true) && mkdir($test.'/private',0700),'Cannot create media test site.');
        putenv('CX_DATA='.$test.'/private');
        putenv('CX_LOCAL_ONLY=1');
        $opts=['downloads'=>$library,'uploads'=>$library,'screenshots'=>$library];
        foreach ($opts as $kind=>$path) putenv('CX_'.strtoupper($kind).'='.$path);
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $password=bin2hex(random_bytes(16));
        foreach (['admin','member'] as $role) {
            add('users',['name'=>$role,'email'=>$role.'@example.test','joined'=>1,'role'=>$role,'password'=>passwordFor($password)]);
        }
        $category=add('collections',['name'=>'Downloads','access'=>'admin']);
        $record=add('downloads',['collection'=>$category,'title'=>'Example','description'=>'File test','created'=>1,'updated'=>1]);
        $link=static function(string $name,int $expected,?string $sha=null,string $root='downloads') use($record): int {
            $id=add('files',['download'=>$record,'name'=>basename($name),'bytes'=>$expected]);
            add('media',['file'=>$id,'root'=>$root,'relative_path'=>$name,'expected'=>$expected,'sha256'=>$sha]);
            return $id;
        };
        file_put_contents($test.'/outside.bin','outside');
        $sample="ab\x00cd\xfeef";
        $sha=hash('sha256',$sample);
        file_put_contents($library.'/sample.bin',$sample);
        file_put_contents($library.'/empty.bin','');
        $short=$link('sample.bin',31);
        $long=$link('sample.bin',3);
        $same=$link('sample.bin',8,$sha);
        $badHash=$link('sample.bin',5,hash('sha256','other'));
        $missing=$link('absent.bin',99);
        $escape=$link('../outside.bin',7);
        $empty=$link('empty.bin',80);
        $shot=$link('sample.bin',5,null,'screenshots');
        $board=add('boards',['name'=>'Members','access'=>'members']);
        $topic=add('topics',['board'=>$board,'title'=>'Chunk tests','created'=>1,'updated'=>1]);
        $post=add('posts',['topic'=>$topic,'body'=>'Chunk tests','created'=>1]);
        $embedded=putFile($post,'native.bin',str_repeat('a',1048576).'bcd');
        $scan=checkMedia();
        check($scan['downloads']===['size mismatch'=>2,'verified'=>1,'hash mismatch'=>1,'missing'=>2,'empty'=>1],'classify differing, invalid and missing media');
        check(!allowDifferentSizes(),'size override defaults off');
        $signin=static function(string $origin,string $role) use($password): TestClient {
            $client=new TestClient($origin);
            $client->request('?p=login');
            $client->action('login',['email'=>$role.'@example.test','password'=>$password]);
            return $client;
        };
        withServer($test,function(string $origin) use($short,$long,$same,$badHash,$missing,$escape,$empty,$shot,$embedded,$signin,$opts,$sample,$library,$record,$category,$sha) {
            $admin=$signin($origin,'admin');
            $member=$signin($origin,'member');
            $guest=new TestClient($origin);
            $enabled=$opts+['allow_different_sizes'=>'on'];
            $file='?p=file&id=';
            $page='?p=downloads&id='.$record;
            $admin->request($file.$short,null,404);
            check($admin->request($file.$same)===$sample,'strict mode streams exact files');
            $member->action('storage',$enabled,403);
            check(!allowDifferentSizes(),'member cannot enable local override');
            $storage=$admin->request('?p=storage');
            check(str_contains($storage,'name="allow_different_sizes"'),'admin local opt-in shown');
            $admin->action('storage',$enabled);
            check(allowDifferentSizes(),'admin local opt-in persisted');
            $guest->request($file.$short,null,404);
            $member->request($file.$long,null,404);
            $guest->request($file.$embedded,null,404);
            $list=$admin->request($page);
            check(substr_count($list,'<small>8 B</small>')===4 && substr_count($list,'Unavailable')===4,'listing uses actual media lengths');
            foreach ([$missing,$escape,$empty,$badHash] as $id) $admin->request($file.$id,null,404);
            foreach ([$short,$long,$shot] as $id) check($admin->request($file.$id)===$sample,'differing file streamed unchanged');
            foreach (['0-0'=>[0,0],'2-'=>[2,7],'-3'=>[5,7],'-99'=>[0,7],'6-99'=>[6,7],'7-7'=>[7,7]] as $range=>[$first,$last]) {
                $body=$admin->request($file.$short,null,206,(string)$range);
                $length=$last-$first+1;
                check($body===substr($sample,$first,$length),'range bytes '.$range);
                check(str_contains($admin->headers,"Content-Range: bytes $first-$last/8") && str_contains($admin->headers,"Content-Length: $length\r\n"),'range headers '.$range);
            }
            foreach (['8-','9-11','4-2','-0','0-2,4-5'] as $range) {
                $body=$admin->request($file.$long,null,416,$range);
                check($body==='' && str_contains($admin->headers,'Content-Range: bytes */8'),'reject invalid range '.$range);
            }
            check(value('SELECT hits FROM downloads WHERE id=?',[$record])===3,'exclude invalid requests, screenshots and ranges from download totals');
            check($member->request($file.$embedded,null,206,'1048574-1048577')==='aabc','native stream range spans object chunks');
            check($member->request($file.$embedded,null,206,'-2')==='cd','native stream suffix');
            query("UPDATE collections SET access='public' WHERE id=?",[$category]);
            check($guest->request($file.$long)===$sample,'public eligible guest uses same length policy');
            query('UPDATE downloads SET paid=1 WHERE id=?',[$record]);
            $member->request($file.$long,null,404);
            query('UPDATE downloads SET hidden=1,paid=0 WHERE id=?',[$record]);
            $guest->request($file.$short,null,404);
            query('UPDATE downloads SET hidden=0 WHERE id=?',[$record]);
            checkMedia(true);
            check(value('SELECT sha256 FROM media WHERE file=?',[$short])===$sha,'hash records local baseline');
            check(value('SELECT expected FROM media WHERE file=?',[$short])===31 && value('SELECT bytes FROM files WHERE id=?',[$short])===31,'original sizes preserved');
            check(file_get_contents($library.'/sample.bin')===$sample,'NAS fixture remains byte-identical');
            file_put_contents($library.'/sample.bin','12345678');
            $guest->request($file.$short,null,404,'0-1');
            $admin->request($file.$same,null,404);
            check(checkMedia()['downloads']['hash mismatch']===4,'checksum takes precedence over size variation');
            file_put_contents($library.'/sample.bin',$sample);
            checkMedia();
            $admin->action('storage',$opts);
            $admin->request($file.$long,null,404);
            $admin->action('storage',$enabled);
        });
        // Switching out of loopback mode must disable the preference immediately.
        putenv('CX_LOCAL_ONLY');
        check(!allowDifferentSizes(),'override does not travel with the database');
        withServer($test,function(string $origin) use($signin,$opts,$long) {
            $admin=$signin($origin,'admin');
            check(!str_contains($admin->request('?p=storage'),'name="allow_different_sizes"'),'nonlocal setup hides local option');
            $admin->action('storage',$opts+['allow_different_sizes'=>'on'],422);
            $admin->request('?p=file&id='.$long,null,404);
        });
        echo "Media and byte range checks passed.\n";
    } finally {
        $db=$original;
        foreach ($env as $var=>$previous) putenv($previous===false?$var:$var.'='.$previous);
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-media-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create media test directory.');
    try {
        mediaTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {
        clearTestDir($dir);
    }
}
