<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }

function safetyLogin(string $origin,string $name,string $password): TestClient {
    $client=new TestClient($origin);
    $client->request('?p=login');
    $before=$client->csrf;
    $headers=strtolower($client->headers);
    check(str_contains($headers,'httponly') && str_contains($headers,'samesite=lax'),'session cookie policy');
    check(str_contains($headers,"frame-ancestors 'none'") && str_contains($headers,"form-action 'self'"),'page isolation policy');
    $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
    $client->request('?p=settings');
    check($before!==$client->csrf && strlen($client->csrf)===64,'sign-in replaces anonymous form token');
    $client->request('',['action'=>'profile','bio'=>'Stale','csrf'=>$before],403);
    return $client;
}

function safetyForms(TestClient $owner,TestClient $author,TestClient $guest): void {
    $settings=['action'=>'settings','title'=>'Unapproved change','open'=>'on'];
    $owner->request('',$settings,403);
    $owner->request('',$settings+['csrf'=>$author->csrf],403);
    $author->request('',['action'=>'create','board'=>1,'title'=>'Invalid','body'=>'Invalid','csrf'=>$owner->csrf],403);
    check(setting('title')==='Safety fixture' && setting('registration')==='closed','rejected forms leave settings unchanged');
    check(value('SELECT count(*) FROM topics')===0 && value("SELECT count(*) FROM users WHERE bio<>''")===0,'rejected forms make no edits');

    $subject='Schedule <draft> & "notes"';
    $note='Template <field> & symbols';
    $fence=str_repeat(chr(96),3);
    $author->action('create',['board'=>1,'title'=>$subject,'body'=>"> $note\n$fence\n$note\n$fence\n**Final**"]);
    $topic=$guest->request($author->location);
    check(str_contains($topic,htmlspecialchars($subject)) && !str_contains($topic,$subject),'topic title is escaped');
    check(str_contains($topic,'<blockquote>'.htmlspecialchars($note).'</blockquote>') && str_contains($topic,'<strong>Final</strong>'),'quotes render as text and formatting still works');
    check(substr_count($topic,htmlspecialchars($note))===2 && !str_contains($topic,'<field>'),'code blocks preserve literal input');
    $search=$guest->request('?p=search&q='.rawurlencode($subject));
    check(str_contains($search,'value="'.htmlspecialchars($subject).'"') && !str_contains($search,'<draft>'),'search query is safe in HTML attributes');
    $author->action('profile',['listed'=>'on','bio'=>$subject]);
    check(str_contains($guest->request('?p=member&id=2'),htmlspecialchars($subject)),'profile text is escaped');
}

function safetyAppearance(TestClient $owner,TestClient $guest,string $pixel): void {
    $svg=static fn(string $shape)=>'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 2 2">'.$shape.'</svg>');
    $logo=$svg('<defs><linearGradient id="g"><stop offset="1" stop-color="#321"/></linearGradient></defs><rect width="2" height="2" fill="url(#g)"/>');
    $banner='data:image/png;base64,'.base64_encode($pixel);
    $owner->action('appearance',['layout'=>'classic','logo'=>$logo,'banner'=>$banner]);
    check($guest->request('?p=art&slot=banner')===$pixel,'valid raster artwork served byte-for-byte');
    check(str_contains(strtolower($guest->headers),'content-type: image/png'),'approved banner MIME');
    $guest->request('?p=art&slot=unknown',null,404);
    $audit=value('SELECT count(*) FROM audit');
    $invalid=[
        ['layout'=>'unavailable'],['support_url'=>'local-copy'],['product_url'=>'http://example.invalid/'],
        ['logo'=>$svg('<image/>')],['logo'=>$svg('<rect style="fill:blue"/>')],
        ['logo'=>$svg('<path fill="url(palette.svg)"/>')],['logo'=>$svg('<g>')],
        ['banner'=>'data:text/plain;base64,'.base64_encode('plain text')],
        ['banner'=>'data:image/jpeg;base64,'.base64_encode($pixel)],
        ['banner'=>'data:image/png;base64,unreadable!']
    ];
    foreach ($invalid as $input) $owner->action('appearance',$input+['layout'=>'midnight','strapline'=>'Uncommitted'],422);
    check(setting('layout')==='classic' && setting('strapline')==='' && setting('art_logo')===$logo && setting('art_banner')===$banner,'invalid artwork rolls back the entire settings form');
    check(value('SELECT count(*) FROM audit')===$audit,'rejected artwork does not record a success');
}

function safetyStorage(string $dir,TestClient $owner,TestClient $author,TestClient $guest,string $pixel): void {
    $root=realpath($dir.'/uploads');
    foreach ([$dir,dataDir(),dataDir().'/internal'] as $path) {
        rejects(fn()=>addStorage('uploads',$path),'Media must be separate');
    }
    check(!is_file(dataDir().'/storage.json'),'rejected private paths never enter the server allowlist');
    $owner->action('storage',['uploads'=>dataDir()],422);
    check(chosenRoot('uploads')===$root,'disallowed path leaves library intact');
    $file=add('files',['avatar'=>2,'name'=>'portrait.png','bytes'=>strlen($pixel)]);
    add('media',['root'=>'uploads','file'=>$file,'relative_path'=>'portrait.png','expected'=>strlen($pixel),'state'=>'present']);
    file_put_contents($root.'/portrait.png',$pixel);
    $preview='?p=preview&id='.$file;
    check($guest->request($preview)===$pixel,'listed avatar is visible');
    // Simulate a restored database specifying a library this host never approved.
    configure('path_uploads',realpath($dir.'/uploads-other'));
    check(chosenRoot('uploads')===null,'restored selection cannot authorize a sibling directory');
    $owner->request($preview,null,404);
    $owner->action('storage',['uploads'=>$root]);
    $author->action('profile',['bio'=>'Private']);
    $guest->request($preview,null,404);
    $guest->request('?p=file&id='.$file,null,404);
    check($author->request($preview)===$pixel,'unlisted author still sees personal avatar');
    check(!str_contains($guest->request('?p=topic&id=1'),'?p=member&amp;id=2"'),'unlisted authors do not link to their private profiles');
    foreach (['community.sqlite','storage.json','Content.sql','SafetyTests.php'] as $resource) $guest->request($resource,null,404);
}

function safetyMessages(TestClient $owner,TestClient $author,TestClient $reader,TestClient $guest,string $pixel): void {
    $author->action('send',['recipient'=>3,'title'=>'Only <participants>','body'=>'Private <note>']);
    $thread=value('SELECT id FROM threads');
    $message=value('SELECT id FROM messages');
    $stream=fopen('php://temp','w+b');
    try {
        fwrite($stream,$pixel);
        rewind($stream);
        $image=putObject('message',$message,'Test "one" & two.png',$stream,strlen($pixel),hash('sha256',$pixel));
    } finally {fclose($stream);}
    $conversation='?p=inbox&id='.$thread;
    $preview='?p=preview&id='.$image;
    $download='?p=file&id='.$image;
    $page=$reader->request($conversation);
    check(str_contains($page,'Only &lt;participants&gt;') && str_contains($page,'Private &lt;note&gt;'),'message subject and body escaped');
    check(str_contains($page,'Test &quot;one&quot; &amp; two.png'),'attachment title escaped');
    check($reader->request($preview)===$pixel,'recipient sees a private raster preview');
    $headers=strtolower($reader->headers);
    check((bool)preg_match('/^cache-control:[^\r\n]*\bno-store\b/m',$headers),'private previews must not be cached');
    check(str_contains($headers,'sandbox') && str_contains($headers,'nosniff'),'private preview response protections');
    check($reader->request($download,null,206,'-4')===substr($pixel,-4),'recipient may resume a private attachment');

    // Authorization depends on current participants, including for a saved preview URL.
    query('DELETE FROM participants WHERE thread=? AND user=3',[$thread]);
    foreach ([$guest,$reader,$owner] as $actor) {
        $status=$actor===$guest?403:404;
        $actor->request($preview,null,$status);
        $actor->request($download,null,$status,'0-3');
        $actor->request($conversation,null,$status);
    }
    $reader->action('send',['id'=>$thread,'body'=>'No longer a participant'],404);
    check($author->request($preview)===$pixel,'remaining participant retains access');
    query('DELETE FROM participants WHERE thread=?',[$thread]);
    $author->request($preview,null,404);
    $author->request($download,null,404);
    $owner->request($conversation,null,404);
    check(value('SELECT count(*) FROM messages')===1,'sealed conversation retained without unauthorized replies');
}

function safetyTests(string $parent): void {
    global $db;
    $previous=$db??null;
    $dir=$parent.'/safety';
    foreach (['','/private','/private/internal','/uploads','/uploads-other'] as $subdir) {
        ensure(mkdir($dir.$subdir,0700),'Cannot create safety fixture folder.');
    }
    $restore=[];
    foreach (['CX_DATA'=>realpath($dir.'/private'),'CX_UPLOADS'=>realpath($dir.'/uploads'),'CX_DOWNLOADS'=>null,'CX_SCREENSHOTS'=>null,'CX_HTTPS'=>null,'CX_LOCAL_ONLY'=>'1'] as $key=>$path) {
        $restore[$key]=getenv($key);
        putenv($path===null?$key:$key.'='.$path);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        // Start from a populated first-generation database and exercise the real upgrade.
        $db=new PDO('sqlite:'.dataDir().'/community.sqlite');
        $db->exec(file_get_contents(__DIR__.'/schema.sql'));
        configure('title','Safety fixture');
        configure('registration','closed');
        add('boards',['name'=>'Visible','access'=>'public']);
        $password=bin2hex(random_bytes(18));
        foreach (['owner','author','reader'] as $name) {
            add('users',['name'=>$name,'email'=>$name.'@example.test','role'=>$name==='owner'?'admin':'member','password'=>passwordFor($password),'joined'=>1]);
        }
        $db=connect();
        check(value('PRAGMA user_version')>=2 && value('SELECT count(*) FROM users')===3,'schema upgrade retains accounts');
        $db=connect();
        check(value('SELECT count(*) FROM boards')===1 && value('SELECT count(*) FROM site_pages')===0,'schema upgrade is repeatable');
        withServer($dir,function(string $origin) use($password,$dir) {
            $pixel=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAAAAAEAAGjChXjAAAAAElFTkSuQmCC',true);
            $guest=new TestClient($origin);
            $owner=safetyLogin($origin,'owner',$password);
            $author=safetyLogin($origin,'author',$password);
            $reader=safetyLogin($origin,'reader',$password);
            safetyForms($owner,$author,$guest);
            safetyAppearance($owner,$guest,$pixel);
            safetyStorage($dir,$owner,$author,$guest,$pixel);
            safetyMessages($owner,$author,$reader,$guest,$pixel);
            $token=$owner->csrf;
            $owner->action('logout');
            $owner->request('',['action'=>'settings','title'=>'Expired','csrf'=>$token],403);
            check(setting('title')==='Safety fixture','old session cannot update settings');
        });
        verifyDatabase();
        echo "Defensive regression checks passed.\n";
    } finally {
        $db=$previous;
        foreach ($restore as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-safety-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create isolated test directory.');
    try {
        safetyTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {
        clearTestDir($dir);
    }
}
