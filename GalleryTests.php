<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

// A two-colour synthetic raster with a standard PNG text chunk. Generating it
// directly keeps the test runner independent of the web server's GD settings.
function galleryTestPng(int $width,int $height,string $marker=''): string {
    $chunk=static fn(string $key,string $body): string =>
        pack('N',strlen($body)).$key.$body.pack('N',crc32($key.$body));
    $row="\0".str_repeat("\x58\x72\xc5",intdiv($width,2)).str_repeat("\x9c\xde\xd3",$width-intdiv($width,2));
    return "\x89PNG\r\n\x1a\n".$chunk('IHDR',pack('NNCCCCC',$width,$height,8,2,0,0,0))
        .($marker!==''?$chunk('tEXt',"Comment\0".$marker):'')
        .$chunk('IDAT',gzcompress(str_repeat($row,$height))).$chunk('IEND','');
}

// withServer starts a fresh PHP executable, so -d options on this test runner
// do not carry over. Load the bundled GD module in the fixture only, if present.
function galleryTestGd(string $site): bool {
    $probe=static function(): bool {
        $code='exit(extension_loaded("gd") && function_exists("imagepng") && function_exists("imagejpeg") && class_exists("finfo") ? 0 : 11);';
        $process=proc_open([PHP_BINARY,'-r',$code],[1=>['pipe','w'],2=>['redirect',1]],$pipes,__DIR__,null,['bypass_shell'=>true]);
        $output=stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status=proc_close($process);
        check(in_array($status,[0,11],true) && trim($output)==='','Probe image processing in a fresh PHP child');
        return $status===0;
    };
    if ($probe()) return true;
    $module=DIRECTORY_SEPARATOR==='\\'?'php_gd.dll':'gd.so';
    if (!is_file(ini_get('extension_dir').DIRECTORY_SEPARATOR.$module)) return false;
    $ini=$site.'/php-scan';
    ensure(mkdir($ini,0700) && file_put_contents($ini.'/test.ini',"extension=gd\n"),'Cannot prepare test configuration.');
    putenv('PHP_INI_SCAN_DIR='.(getenv('PHP_INI_SCAN_DIR')?:'').PATH_SEPARATOR.$ini);
    return $probe();
}

function galleryTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/gallery-'.bin2hex(random_bytes(8));
    ensure(mkdir($site.'/private',0700,true),'Cannot create test gallery.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off',
              'CX_CHALLENGE_LOGIN'=>null,'CX_UPLOADS'=>null,'CX_DOWNLOADS'=>null,'CX_SCREENSHOTS'=>null,
              'CX_ATTACHMENT_DIR'=>null] as $key=>$val) {
        $restore[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    $restore['PHP_INI_SCAN_DIR']=getenv('PHP_INI_SCAN_DIR');
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Artist'=>'member','Reader'=>'member','Helper'=>'moderator'] as $name=>$role) {
            add('users',['name'=>$name,'role'=>$role,'email'=>strtolower($name).'@example.test',
                'password'=>$hash,'joined'=>time()]);
        }
        configure('title','Gallery fixture');
        configure('attachment_types','png,jpeg');
        $marker='Synthetic caption metadata '.bin2hex(random_bytes(12));
        $source=galleryTestPng(2048,128,$marker);
        file_put_contents($site.'/landscape.png',$source);
        file_put_contents($site.'/wide.png',galleryTestPng(8193,1));
        $gd=galleryTestGd($site);

        withServer($site,static function(string $origin) use ($site,$password,$gd,$source,$marker): void {
            global $db;
            $login=static function(string $name) use ($origin,$password): TestClient {
                $client=new TestClient($origin);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request('?p=gallery');
                return $client;
            };
            $guest=new TestClient($origin);
            $owner=$login('owner');
            $artist=$login('artist');
            $reader=$login('reader');
            $helper=$login('helper');
            $dashboard=$owner->request('?p=gallery&filter=albums');
            check(str_contains($dashboard,'id="new-album"') && str_contains($dashboard,'value="admin" selected'),'Album creation starts private');
            $guest->request('?p=gallery&filter=mine',null,403);
            $guest->request('?p=gallery&filter=upload',null,403);
            $reader->request('?p=gallery-review',null,403);
            $helper->request('?p=gallery-review&filter=pending',null,403);
            $artist->action('gallery-album',['title'=>'Disallowed','access'=>'public'],403);
            $owner->request('',['action'=>'gallery-album','title'=>'Missing token','access'=>'public'],403);
            $owner->action('gallery-album',['title'=>'Unknown audience','access'=>'invalid'],422);
            check(value('SELECT count(*) FROM gallery_albums')===0,'Failed album saves leave no rows');

            $album=['title'=>'Nature & light','description'=>'A <seasonal> collection','access'=>'public','allow_members'=>'on'];
            $owner->action('gallery-album',$album);
            check($owner->location==='?p=album&id=1','Album creation opens its own page');
            $owner->action('gallery-album',['title'=>'Member collection','access'=>'members']);
            $owner->action('gallery-album',['title'=>'Private collection','access'=>'admin']);
            $albums=$guest->request('?p=gallery&filter=albums');
            check(str_contains($albums,'Nature &amp; light') && !str_contains($albums,'Member collection') &&
                !str_contains($albums,'Private collection') && !str_contains($albums,'id="new-album"'),'Guest directory is public only');
            $visible=$guest->request('?p=album&id=1');
            check(str_contains($visible,'A &lt;seasonal&gt; collection') && !str_contains($visible,'id="manage-album"'),'Escaped description and no guest controls');
            $guest->request('?p=album&id=2',null,404);
            $artist->request('?p=album&id=2');
            $helper->request('?p=album&id=3',null,404);
            $owner->request('?p=album&id=3');
            $owner->action('gallery-album',['id'=>1,'revision'=>0]+$album,409);

            $send=static function(TestClient $client,int $album,string $file,string $caption,int $status=303): void {
                $client->action('gallery-upload',['id'=>$album,'image'=>new CURLFile($file,'image/png',basename($file)),
                    'caption'=>$caption],$status);
            };
            $send($artist,2,$site.'/landscape.png','Members cannot submit here',403);
            $send($artist,3,$site.'/landscape.png','No access',404);
            $caption='Sunlight & snow <winter>';
            $form=$artist->request('?p=gallery&filter=upload&id=1');
            if ($gd) {
                check(str_contains($form,'name="image"') && str_contains($form,'enctype="multipart/form-data"') &&
                    str_contains($form,'value="1" selected>Nature &amp; light') && !str_contains($form,'Member collection'),
                    'Only albums accepting member submissions appear in the uploader');
                $send($artist,1,$site.'/wide.png','Image exceeds one side limit',422);
                configure('attachment_types','jpeg');
                $send($artist,1,$site.'/landscape.png','Disabled format',422);
                configure('attachment_types','png,jpeg');
                check(value('SELECT count(*) FROM gallery_images')===0,'Invalid or disabled files leave no image records');
                $send($artist,1,$site.'/landscape.png',$caption);
                check($artist->location==='?p=photo&id=1','Member submission opens its waiting preview');
                $stored=one('SELECT * FROM gallery_images WHERE id=1');
                check($stored['width']===1920 && $stored['height']===120 && $stored['bytes']===strlen($stored['photo']),
                    'Photo is bounded and keeps its aspect ratio');
                foreach (['photo'=>[1920,120],'thumb'=>[480,30]] as $kind=>$dimensions) {
                    $bytes=$stored[$kind];
                    check(array_slice(getimagesizefromstring($bytes),0,2)===$dimensions &&
                        !str_contains($bytes,$marker) && $bytes!==$source,'Re-encoded '.$kind.' excludes original bytes and metadata');
                }
                $send($helper,2,$site.'/landscape.png','Staff photo');
                $send($owner,3,$site.'/landscape.png','Restricted photo');
            } else {
                check(!str_contains($form,'name="image"'),'Uploads unavailable without GD');
                $send($artist,1,$site.'/landscape.png',$caption,503);
                // Pre-normalized fixtures exercise serving and review on read-only image hosts.
                $png=galleryTestPng(2,1);
                foreach ([[1,2,$caption,'pending'],[2,4,'Staff photo','published'],[3,1,'Restricted photo','published']] as [$albumId,$author,$text,$state]) {
                    query("INSERT INTO gallery_images(album,author,caption,state,created,updated,width,height,mime,bytes,photo,thumb)
                        VALUES(?,?,?,?,1,1,2,1,'image/png',?,CAST(? AS BLOB),CAST(? AS BLOB))",
                        [$albumId,$author,$text,$state,strlen($png),$png,$png]);
                }
            }
            check(value("SELECT count(*) FROM gallery_images WHERE state='published'")===2 &&
                value('SELECT state FROM gallery_images WHERE id=1')==='pending','Staff publish directly and members wait for approval');
            $guest->request('?p=gallery-file&id=2&size=photo',null,404);
            $reader->request('?p=gallery-file&id=2&size=photo');
            $helper->request('?p=gallery-file&id=3&size=thumb',null,404);
            $owner->request('?p=gallery-file&id=3&size=thumb');

            foreach ([$guest,$reader] as $visitor) {
                $visitor->request('?p=photo&id=1',null,404);
                foreach (['thumb','photo'] as $size) $visitor->request('?p=gallery-file&id=1&size='.$size,null,404);
                check(!str_contains($visitor->request('?p=gallery'),'Sunlight'),'Pending captions stay out of Latest');
            }
            check(str_contains($artist->request('?p=gallery&filter=mine'),'Awaiting review') &&
                !str_contains($reader->request('?p=gallery&filter=mine'),'Sunlight'),'My photos is scoped to the viewer');
            $waiting=$artist->request('?p=photo&id=1');
            check(str_contains($waiting,'Sunlight &amp; snow &lt;winter&gt;') && !str_contains($waiting,'value="gallery-approve"'),
                'Owner sees a safe preview and cannot approve it');
            $queue=$owner->request('?p=gallery-review');
            check(str_contains($queue,'value="gallery-approve"') && str_contains($queue,'value="gallery-reject"'),'Pending review controls');
            $artist->action('gallery-approve',['id'=>1,'revision'=>1],403);
            $helper->action('gallery-approve',['id'=>1,'revision'=>1],403);
            $owner->action('gallery-approve',['id'=>1,'revision'=>1]);
            check($owner->location==='?p=gallery-review','Approval returns to the review queue');
            $owner->action('gallery-reject',['id'=>1,'revision'=>1],422);
            $guest->request('?p=gallery-file&id=1&size=original',null,404);
            foreach (['thumb','photo'] as $size) {
                $bytes=$guest->request('?p=gallery-file&id=1&size='.$size);
                $headers=strtolower($guest->headers);
                check($bytes===value("SELECT $size FROM gallery_images WHERE id=1") && !str_contains($bytes,$marker) &&
                    str_contains($headers,'content-type: image/png') && str_contains($headers,'cache-control: private, no-store') &&
                    str_contains($headers,'x-content-type-options: nosniff'),'Only normalized '.$size.' bytes are served with private headers');
            }
            $published=$guest->request('?p=gallery');
            check(str_contains($published,'Sunlight &amp; snow') && !str_contains($published,'Staff photo') &&
                !str_contains($published,'Restricted photo'),'Publication respects album audiences');
            $reader->action('gallery-caption',['id'=>1,'revision'=>2,'caption'=>'Changed by reader'],403);
            $reader->action('gallery-hide',['id'=>1,'revision'=>2],403);
            $artist->action('gallery-caption',['id'=>1,'revision'=>1,'caption'=>'Stale edit'],409);
            $artist->action('gallery-caption',['id'=>1,'revision'=>2,'caption'=>'Winter dusk']);
            check(value('SELECT state FROM gallery_images WHERE id=1')==='pending','Member edits return to the review queue');
            $guest->request('?p=gallery-file&id=1&size=thumb',null,404);
            $owner->action('gallery-reject',['id'=>1,'revision'=>3]);
            check(str_contains($helper->request('?p=gallery-review&filter=rejected'),'Winter dusk'),'Moderator can inspect rejections');
            $owner->action('gallery-approve',['id'=>1,'revision'=>4]);
            $artist->action('gallery-hide',['id'=>1,'revision'=>5]);
            $guest->request('?p=photo&id=1',null,404);
            check(str_contains($helper->request('?p=gallery-review&filter=hidden'),'Winter dusk'),'Hidden photo is visible to staff');
            $owner->action('gallery-approve',['id'=>1,'revision'=>6]);
            $helper->action('gallery-caption',['id'=>1,'revision'=>7,'caption'=>'Winter morning']);
            check(str_contains($guest->request('?p=photo&id=1'),'Winter morning'),'Staff corrections stay published');

            $owner->action('gallery-album',['id'=>1,'revision'=>1,'archived'=>'on']+$album);
            foreach ([$guest,$artist,$helper] as $visitor) {
                $visitor->request('?p=album&id=1',null,404);
                $visitor->request('?p=gallery-file&id=1&size=thumb',null,404);
                $visitor->request('?p=photo&id=1',null,404);
            }
            check(!str_contains($owner->request('?p=photo&id=1'),'value="gallery-caption"'),'Archived photos are read-only even for the administrator');
            $owner->action('gallery-hide',['id'=>1,'revision'=>8],403);
            $owner->action('gallery-album',['id'=>1,'revision'=>2]+$album);
            $guest->request('?p=album&id=1');

            // Equal creation times exercise the ID tie-breaker across a page boundary.
            for ($i=0;$i<24;$i++) query("INSERT INTO gallery_images(album,author,caption,state,created,updated,width,height,mime,bytes,photo,thumb)
                SELECT album,author,?,state,created,updated,width,height,mime,bytes,photo,thumb FROM gallery_images WHERE id=1",['Frame '.$i]);
            $first=$guest->request('?p=album&id=1');
            $last=$guest->request('?p=album&id=1&page=2');
            check(substr_count($first,'class="card ga-tile"')===24 && str_contains($first,'id="photo-27"') &&
                substr_count($last,'class="card ga-tile"')===1 && str_contains($last,'id="photo-1"'),'Album paging is deterministic');
            $view=$guest->request('?p=photo&id=4&from=album');
            check(str_contains($view,'data-ga-nav="previous"') && str_contains($view,'data-ga-nav="next"') &&
                str_contains($view,'?p=photo&amp;id=5#viewer') && str_contains($view,'?p=photo&amp;id=1#viewer'),
                'Viewer links skip other albums and support keyboard navigation');
            $owner->action('gallery-album',['id'=>1,'revision'=>3,'access'=>'members']+$album);
            $guest->request('?p=gallery-file&id=4&size=photo',null,404);
            $artist->request('?p=gallery-file&id=4&size=photo');
            check(value('SELECT count(*) FROM gallery_images')===27,'Editing album visibility preserves all photos');
        });
        verifyDatabase();
        echo 'Gallery permissions, review, delivery and paging passed. '.($gd?'Upload resizing and metadata checks passed.':'GD unavailable, upload processing skipped.').PHP_EOL;
    } finally {
        $db=$old;
        foreach ($restore as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-gallery-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create a temporary gallery fixture.');
    try {
        galleryTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
