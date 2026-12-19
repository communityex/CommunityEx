<?php
declare(strict_types=1);

// Run only as "php ProtectedStorageTests.php". The first application include
// below is from a new private copy. Never build, provision or serve this tree.
if (PHP_SAPI!=='cli' || realpath($_SERVER['SCRIPT_FILENAME'])!==__FILE__) return;

function protectedStorageReject(callable $attempt,string $label): void {
    try { $attempt(); }
    catch (Problem $error) {
        check($error->getCode()>=400,$label);
        return;
    }
    throw new RuntimeException('Expected refusal for '.$label);
}

function protectedStorageLink(string $page,string $route,int $id,string $size=''): string {
    $page=html_entity_decode($page,ENT_QUOTES|ENT_HTML5,'UTF-8');
    preg_match_all('~(?:href|src)="(?:\./|/)?(\?p='.$route.'&id='.$id.'&[^"]+)"~',$page,$matches);
    foreach ($matches[1] as $url) {
        parse_str(substr($url,1),$query);
        if (($query['size']??'')===$size && preg_match('/^[0-9]{10}\.[a-f0-9]{64}$/D',$query['key']??'')) return $url;
    }
    throw new RuntimeException('No signed '.$route.' link in the rendered topic.');
}

function protectedStorageScenario(string $site): void {
    global $db;
    $root=$site.'/public/attachments';
    $db=connect(true);
    $secret=bin2hex(random_bytes(18));
    add('users',['name'=>'Reader','email'=>'reader@example.test','joined'=>1,'password'=>passwordFor($secret)]);
    $board=add('boards',['name'=>'Members','access'=>'members']);
    $topic=add('topics',['board'=>$board,'title'=>'Storage checks','author'=>1,'created'=>1,'updated'=>1]);
    $post=add('posts',['topic'=>$topic,'body'=>'Files for members','author'=>1,'created'=>1]);
    $bytes="Synthetic document\n".str_repeat("File contents preserved.\n",5000);
    $save=static fn()=>saveAttachment($post,'notes.txt',$bytes);
    $files=static fn()=>glob($root.'/monthly_????_??/cx-*.blob')?:[];

    check(!ProtectedStorage::available() && !is_dir($root),'web storage requires operator opt-in');
    protectedStorageReject(fn()=>ProtectedStorage::provision(),'provisioning without the server denial');
    protectedStorageReject(fn()=>atomic(fn()=>selectNativeStorage('protected-web')),'unapproved web storage');
    check(setting('attachment_store','database')==='database','unconfigured legacy storage falls back to the database');
    $ordinary=atomic($save);
    putenv('CX_PROTECTED_WEB=1');
    check(ProtectedStorage::available(),'protected storage available after opt-in');
    ProtectedStorage::provision();
    check(is_dir($root) && !is_link($root) && is_file($root.'/index.html') && ProtectedStorage::ready(),
        'private directory and index provisioned');
    $guards=[];
    foreach (['.htaccess','web.config'] as $file) {
        $content=file_get_contents($root.'/'.$file);
        $directive=$file==='.htaccess'?'Require all denied':'<add segment="attachments"';
        check(is_string($content) && str_contains($content,$directive),'access guard present for '.$file);
        $guards[$file]=$content;
    }
    check(!is_file(dataDir().'/attachment-web.key'),'no attachment encryption key needed');
    atomic(fn()=>selectNativeStorage('protected-web'));
    check(setting('attachment_store')==='protected-web','explicit store selection');
    atomic($save,true);
    check(!$files() && !value('SELECT count(*) FROM native_files'),'preview releases the new file');
    protectedStorageReject(fn()=>atomic(static function() use($save) {
        $save();$save();
        throw new Problem('Simulated late error.',409);
    }),'failed transaction');
    check(!$files() && value('SELECT count(*) FROM files')===1,'late rollback preserves unrelated files');

    $month=gmdate('Y_m');
    $id=atomic($save);
    $first=nativeFileRecord($id);
    check($first && $first['store']==='protected-web' && preg_match('/^[0-9a-f]{64}$/D',$first['token'])===1,
        'opaque protected attachment identity');
    $basename='cx-'.$first['token'].'.blob';
    $paths=$files();
    check(count($paths)===1 && basename($paths[0])===$basename,'unique generated name');
    $path=$paths[0];
    $folder=basename(dirname($path));
    check(in_array($folder,['monthly_'.$month,'monthly_'.gmdate('Y_m')],true),'UTC upload month folder');
    check(is_file($path) && !is_link($path) && !is_file(dirname($path).'/notes.txt') && file_get_contents($path)===$bytes,
        'unaltered document stored under its generated name');
    check(nativeInspect($first)===['verified',$bytes] && nativeFileSize(['id'=>$id])===strlen($bytes),
        'attachment inspection and size');
    $reader=openNativeFile(['id'=>$id]);
    check($reader && stream_get_contents($reader[0])===$bytes,'verified bytes read through native store');
    fclose($reader[0]);
    $second=atomic($save);
    check(nativeFileRecord($second)['token']!==$first['token'] && count($files())===2,'duplicate names never overwrite');
    atomic($save,true);
    check(count($files())===2 && nativeInspect($first)===['verified',$bytes],'rollback leaves existing files intact');
    $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',true);
    $image=atomic(fn()=>saveAttachment($post,'pixel.png',$png));
    check(checkNativeFiles()===['attachments'=>['verified'=>3]],'integrity scan covers every protected attachment');
    putenv('CX_PROTECTED_WEB');
    check(!ProtectedStorage::ready() && nativeInspect($first)[1]===null,'withdrawing operator approval stops reads');
    protectedStorageReject(fn()=>atomic($save),'withdrawing operator approval stops writes');
    putenv('CX_PROTECTED_WEB=1');

    // Temporarily withdraw each web-server guard in the isolated copy only.
    foreach ($guards as $file=>$original) {
        $guard=$root.'/'.$file;
        ensure(unlink($guard),'Unable to withdraw fixture guard.');
        clearstatcache(true);
        try {
            check(!ProtectedStorage::ready() && nativeInspect($first)[1]===null && openNativeFile(['id'=>$id])===null,
                'read refuses missing '.$file);
            protectedStorageReject(fn()=>atomic($save),'write refuses missing '.$file);
            check(count($files())===3 && !file_exists($guard),'failed request neither writes nor repairs guards');
        } finally {
            ensure(file_put_contents($guard,$original)===strlen($original),'Cannot restore fixture guard.');
            clearstatcache(true);
        }
        check(nativeInspect($first)===['verified',$bytes],'restored '.$file.' allows reads');
    }
    file_put_contents($path,str_repeat('x',strlen($bytes)));
    check(nativeInspect($first)[1]===null,'same-length storage corruption rejected');
    file_put_contents($path,$bytes);
    atomic(fn()=>selectNativeStorage('database'));
    check(nativeInspect($first)===['verified',$bytes],'later storage changes preserve existing file protection');

    withServer($site,static function(string $origin) use($secret,$folder,$basename,$id,$ordinary,$bytes,$image,$png,$topic,$post) {
        $guest=new TestClient($origin);
        $reader=new TestClient($origin);
        $another=new TestClient($origin);
        foreach ([$reader,$another] as $client) {
            $client->request('?p=login');
            $client->action('login',['email'=>'reader@example.test','password'=>$secret]);
        }
        check($reader->cookie!==$another->cookie,'distinct sessions for the same member');
        $page=$reader->request('?p=topic&id='.$topic);
        check(str_contains($page,'notes.txt') && !str_contains($page,$basename),'only display names on the topic');
        $url=protectedStorageLink($page,'file',$id);
        $picture=protectedStorageLink($page,'file',$image);
        foreach ([$reader,$guest] as $client) {
            $raw=$client->request('attachments/'.$folder.'/'.$basename,null,404);
            check(!str_contains($raw,'Synthetic document'),'router rejects direct blob retrieval');
        }
        $guest->request('attachments/',null,404);
        $guest->request($url,null,404);
        $reader->request('?p=file&id='.$id,null,404);
        $another->request($url,null,404);
        check($reader->request($url)===$bytes && $reader->request($url,null,206,'3-15')===substr($bytes,3,13),
            'authorized full and ranged attachment delivery');
        check($reader->request($picture)===$png,'authorized image download preserves the upload');
        check($reader->request('?p=file&id='.$ordinary)===$bytes,'ordinary database attachment keeps its existing URL');
        $guest->request('?p=file&id='.$ordinary,null,404);
        if (str_contains($page,'?p=preview&amp;id='.$image)) {
            $preview=protectedStorageLink($page,'preview',$image);
            $reader->request('?p=preview&id='.$image,null,404);
            $another->request($preview,null,404);
            $guest->request($preview,null,404);
            $data=$reader->request($preview);
            check(getimagesizefromstring($data)['mime']==='image/png','authorized preview route');
            $thumb=protectedStorageLink($page,'preview',$image,'thumb');
            check(getimagesizefromstring($reader->request($thumb))['mime']==='image/png','authorized thumbnail route');
            $another->request($thumb,null,404);
        } else echo "Image previews unavailable on this PHP runtime.\n";
        query('UPDATE posts SET hidden=1 WHERE id=?',[$post]);
        $reader->request($url,null,404);
        query('UPDATE posts SET hidden=0 WHERE id=?',[$post]);
        check($reader->request($url)===$bytes,'restored post restores access for authorized member');
        $reader->action('logout');
        $reader->request($url,null,404);
    },$site.'/router.php');
    verifyDatabase();
}

$parent=realpath(sys_get_temp_dir());
if (!$parent) throw new RuntimeException('Private temporary directory unavailable.');
$site=$parent.DIRECTORY_SEPARATOR.'cx-protected-web-'.bin2hex(random_bytes(12));
if (!mkdir($site,0700)) throw new RuntimeException('Cannot create temporary fixture.');
try {
    // Copy source files only. No existing public, data, configuration or
    // user-installed add-on directories enter the test environment.
    foreach (new FilesystemIterator(__DIR__) as $file) {
        if ($file->isLink() || !$file->isFile() || !in_array($file->getExtension(),['php','sql','css','js','svg'],true)) continue;
        if (str_ends_with($file->getFilename(),'Tests.php')) continue;
        if (!copy($file->getPathname(),$site.'/'.$file->getFilename())) throw new RuntimeException('Runtime copy failed.');
    }
    foreach (array_keys(getenv()) as $name) if (str_starts_with(strtoupper($name),'CX_')) putenv($name);
    mkdir($site.'/private',0700);
    putenv('CX_DATA='.$site.'/private');
    putenv('CX_DB_DRIVER=sqlite');
    putenv('CX_LOCAL_ONLY=1');
    putenv('CX_SECURITY_PROFILE=standard');
    putenv('CX_CAPTCHA_MODE=off');
    if (!extension_loaded('gd') && is_file(ini_get('extension_dir').'/php_gd.dll')) {
        mkdir($site.'/ini',0700);
        file_put_contents($site.'/ini/fixture.ini',"extension=gd\n");
        putenv('PHP_INI_SCAN_DIR='.(getenv('PHP_INI_SCAN_DIR')?:'').PATH_SEPARATOR.$site.'/ini');
    }
    require $site.'/tests.php';
    require_once $site.'/ProtectedStorage.php';
    check(dirname((new ReflectionFunction('saveAttachment'))->getFileName())===realpath($site),
        'only the isolated runtime is loaded');
    child(['build']);
    protectedStorageScenario($site);
    echo "PASS $checks protected attachment checks.\n";
} finally {
    $db=null;
    gc_collect_cycles();
    if (is_dir($site) && !is_link($site) && realpath(dirname($site))===$parent
        && preg_match('/^cx-protected-web-[0-9a-f]{24}$/D',basename($site))) {
        $entries=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site,FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) rmdir($entry->getPathname());
            else unlink($entry->getPathname());
        }
        unset($entries);
        rmdir($site);
    }
}
