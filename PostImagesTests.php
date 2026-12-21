<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/GalleryTests.php';

function postImagesTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/post-images-'.bin2hex(random_bytes(7));
    ensure(mkdir($site.'/private',0700,true),'Cannot initialize image fixture.');
    $restore=['PHP_INI_SCAN_DIR'=>getenv('PHP_INI_SCAN_DIR')];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off',
              'CX_UPLOADS'=>null,'CX_DOWNLOADS'=>null,'CX_SCREENSHOTS'=>null,'CX_ATTACHMENT_DIR'=>null,
              'CX_SECURITY_PROFILE'=>'standard','CX_CHALLENGE_LOGIN'=>null,'CX_AUDIT_KEY'=>null] as $key=>$val) {
        $restore[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        configure('title','Post images fixture');
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Writer'=>'member','Helper'=>'moderator'] as $name=>$role) {
            add('users',['name'=>$name,'role'=>$role,'email'=>strtolower($name).'@example.test','password'=>$hash,'joined'=>1]);
        }
        $marker='Camera metadata'.bin2hex(random_bytes(5));
        $png=galleryTestPng(2048,128,$marker);
        file_put_contents($site.'/test.png',$png);
        foreach ([1=>'public',2=>'members',3=>'admin'] as $id=>$scope) {
            add('boards',['name'=>'Board '.$id,'access'=>$scope]);
            add('topics',['board'=>$id,'title'=>'Discussion '.$id,'author'=>2,'created'=>1,'updated'=>1]);
            add('posts',['topic'=>$id,'author'=>2,'body'=>'Message '.$id,'created'=>1]);
            putFile($id,$scope.'.png',$png);
        }
        putFile(1,'notes.txt','A note');
        putFile(1,'illustration.svg','<svg/>');
        putFile(1,'incorrect.png','This is plain text.');
        add('threads',['title'=>'Private','updated'=>1]);
        add('messages',['thread'=>1,'author'=>2,'body'=>'Private','created'=>1]);
        add('files',['message'=>1,'name'=>'secret.png','bytes'=>1]);
        $wrongType=putFile(1,'mismatched.jpg',$png);
        $gd=galleryTestGd($site);
        withServer($site,static function(string $origin) use($site,$password,$marker,$png,$gd,$wrongType):void {
            $login=static function(string $name) use ($origin,$password): TestClient {
                $client=new TestClient($origin);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request();
                return $client;
            };
            $owner=$login('owner');
            $writer=$login('writer');
            $helper=$login('helper');
            $guest=new TestClient($origin);
            $guest->request();
            $url='?p=post-images';
            $preview='?p=preview&id=1';
            $download='?p=file&id=1';
            $fields=['id'=>1,'post'=>1,'revision'=>0];
            foreach ([$guest,$writer] as $visitor) {
                $visitor->request($url,null,403);
                $visitor->action('post-image-hide',$fields,403);
            }
            $owner->request('',['action'=>'post-image-hide','csrf'=>'expired']+$fields,403);
            $list=$helper->request($url);
            check(str_contains($list,'public.png') && str_contains($list,'members.png') && !str_contains($list,'admin.png')
                && !str_contains($list,'secret.png') && !str_contains($list,'illustration.svg'),'Moderator gallery scoped to accessible post raster files');
            $adminList=$owner->request($url);
            check(str_contains($adminList,'admin.png') && !str_contains($adminList,'secret.png'),'Administrator gallery excludes messages');
            $guest->request('?p=preview&id=2',null,404);
            $helper->request('?p=preview&id=3',null,404);
            foreach ([3,4,5,7] as $id) $helper->action('post-image-hide',['id'=>$id]+$fields,404);
            foreach ([4,5,6] as $id) $owner->request('?p=preview&id='.$id,null,404);
            $writer->action('reply',['id'=>1,'body'=>'Attached photo','attachment'=>new CURLFile($site.'/test.png','image/png','camera.png')]);
            $uploaded=(int)value("SELECT id FROM files WHERE name='camera.png'");
            $page=$guest->request('?p=topic&id=1');
            check($uploaded>0 && str_contains($page,'camera.png') && str_contains($page,'?p=preview&amp;id='.$uploaded.'&amp;size=thumb')===$gd,
                'Uploaded photo uses a generated thumbnail when GD is available');
            if ($gd) {
                $reference=galleryGdReady()?galleryNormalize($png):null;
                foreach ([$preview=>1920,'?p=preview&id='.$uploaded.'&size=thumb'=>480] as $path=>$width) {
                    $raster=$guest->request($path);
                    $info=getimagesizefromstring($raster);
                    check($info[0]===$width && $info['mime']==='image/png' && !str_contains($raster,$marker)
                        && str_contains($guest->headers,'no-store'),'Resized preview strips original metadata');
                    if ($reference) check($raster===$reference[$width===480?'thumb':'photo'],
                        'Single-size response matches the stored gallery rendition');
                }
                foreach (['thumb','photo'] as $size) $guest->request('?p=preview&id='.$wrongType.'&size='.$size,null,404);
                $guest->request($preview.'&size=raw',null,404);
                $writer->request('?p=preview&id=2');
            } else $guest->request($preview,null,404);
            check($guest->request($download)===$png,'Download preserves original');
            $helper->action('post-image-hide',$fields);
            $helper->action('post-image-hide',$fields,409);
            foreach ([$guest,$writer,$helper,$owner] as $client) {
                $client->request($download,null,404);
                $client->request($preview,null,404);
                $client->request($preview.'&size=thumb',null,404);
            }
            $guest->request($download,null,404,'1-2');
            $guest->request($preview.'&review=1',null,404);
            if ($gd) $helper->request($preview.'&review=1');
            check(!str_contains($guest->request('?p=topic&id=1'),'public.png') &&
                str_contains($owner->request($url.'&filter=hidden'),'public.png'),'Hidden image removed from posts and retained in review');
            $helper->action('post-image-restore',$fields,409);
            $owner->action('post-image-restore',['revision'=>1]+$fields);
            check($guest->request($download)===$png && value('SELECT hidden FROM posts WHERE id=1')===0,
                'Restored attachment retains source and post');
            query('UPDATE posts SET hidden=1 WHERE id=1');
            $guest->request($download,null,404);
            $writer->request($preview,null,404);
            check(value("SELECT count(*) FROM audit WHERE event LIKE '%image #1 on post #1'")===2,'Both moderation changes audited');
            for ($n=1;$n<=PAGE;$n++) putFile(2,'Frame-'.$n.'.png',$png);
            $first=$helper->request($url);
            $last=$helper->request($url.'&page=2');
            check(substr_count($first,'class="card ga-tile"')===PAGE && str_contains($last,'public.png') &&
                !str_contains($last,'secret.png') && !str_contains($last,'admin.png'),'Pagination stays within the forum audience');
        });
        verifyDatabase();
        echo "Inline post image permissions, visibility and moderation passed".($gd?" with GD.\n":" without GD.\n");
    } finally {
        $db=$old;
        foreach ($restore as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-images-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create a temporary image fixture.');
    try {postImagesTests($dir); echo "PASS $checks assertions.\n";}
    finally {clearTestDir($dir);}
}
