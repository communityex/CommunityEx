<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') { http_response_code(404); exit; }

// A fresh cookie jar per actor lets the same browser session lose a privilege
// between requests. Every permission decision below goes through the web app.
function workflowLogin(string $base,string $email,string $password): TestClient {
    $client=new TestClient($base);
    $client->request('?p=login');
    $client->action('login',['email'=>$email,'password'=>$password]);
    check(str_contains($client->request('?p=settings'),'name="current"'),'account settings after sign-in');
    return $client;
}

function workflowRoles(TestClient $admin,TestClient $mod,TestClient $writer,TestClient $reader,TestClient $guest,string $password): void {
    foreach ([$writer,$reader,$mod,$guest] as $visitor) {
        foreach (['admin','migration','appearance','storage'] as $route) $visitor->request('?p='.$route,null,403);
    }
    foreach ([$writer,$reader,$mod] as $visitor) {
        $visitor->action('settings',['title'=>'Denied'],403);
        $visitor->action('appearance',['layout'=>'midnight'],403);
        $visitor->action('storage',['downloads'=>''],403);
        $visitor->action('account',['id'=>2,'role'=>'member','blocked'=>'on'],403);
        $visitor->action('board',['name'=>'Denied'],403);
    }
    foreach (['inbox','saved','following','settings','new','alerts','activity&filter=mine','activity&filter=unread'] as $route)
        $guest->request('?p='.$route,null,403);
    $reader->request('?p=reports',null,403);
    $admin->action('account',['id'=>1,'role'=>'member'],422);
    $admin->action('account',['id'=>2,'role'=>'admin'],422);
    check(value('SELECT COUNT(*) FROM boards')===0 && setting('title')==='Workflow forum','denied changes leave site intact');
    check(value('SELECT COUNT(*) FROM users WHERE blocked=1')===0,'only administrators may block an account');

    child(['new-group','Project team']);
    child(['group','2','1']);
    $writer->request('?p=settings',null,403);
    $writer->action('login',['email'=>'writer@example.test','password'=>$password]);
    $boards=[
        ['name'=>'Discussion','access'=>'public','kind'=>'category'],
        ['name'=>'Open questions','access'=>'public','parent'=>1,'kind'=>'questions'],
        ['name'=>'Updates','access'=>'public','readonly'=>'on','parent'=>1],
        ['name'=>'Visitors welcome','access'=>'members','parent'=>1],
        ['name'=>'Internal room','access'=>'groups','kind'=>'category','teams[0]'=>1],
        ['name'=>'Team discussion','access'=>'public','parent'=>5],
        ['name'=>'Owner only','access'=>'admin']
    ];
    foreach ($boards as $board) $admin->action('board',$board+['kind'=>'discussions','icon'=>'chat']);
    check(str_contains($admin->request('?p=admin&id=5'),'Project team'),'group in forum editor');
    $admin->action('board',['id'=>5,'kind'=>'category','name'=>'Broken edit','access'=>'groups','icon'=>'chat'],422);
    check(value('SELECT name FROM boards WHERE id=5')==='Internal room' && value('SELECT team FROM grants WHERE board=5')===1,'invalid edit rolls back all group grants');

    foreach ([$admin,$mod,$writer,$reader,$guest] as $visitor) {
        $home=$visitor->request();
        check(str_contains($home,'Open questions'),'public child listed');
        check(str_contains($home,'Visitors welcome')===($visitor!==$guest),'member board audience');
        check(str_contains($home,'Team discussion')===($visitor===$writer || $visitor===$admin),'category restricts public child');
        check(str_contains($home,'Owner only')===($visitor===$admin),'admin-only board audience');
        $visitor->request('?p=board&id=4',null,$visitor===$guest?404:200);
        $visitor->request('?p=board&id=6',null,$visitor===$writer || $visitor===$admin?200:404);
        $visitor->request('?p=board&id=7',null,$visitor===$admin?200:404);
    }
    $writer->action('create',['board'=>1,'title'=>'In category','body'=>'No'],403);
    $reader->action('create',['board'=>3,'title'=>'Not staff','body'=>'No'],403);
    $mod->action('create',['board'=>3,'title'=>'Maintenance','body'=>'Published by staff']);
    $notice=value('SELECT id FROM topics WHERE board=3');
    check(str_contains($guest->request($mod->location),'Published by staff'),'read-only announcement');
    $reader->action('reply',['id'=>$notice,'body'=>'No'],403);
    $mod->action('reply',['id'=>$notice,'body'=>'Follow up']);
    check(value('SELECT COUNT(*) FROM posts WHERE topic=?',[$notice])===2,'moderator may post in a read-only forum');
}

function workflowDiscussion(string $dir,TestClient $admin,TestClient $mod,TestClient $writer,TestClient $reader,TestClient $guest,string $password): void {
    $reader->action('watch',['id'=>2]);
    $sample="Fixture for the discussion.\n";
    file_put_contents($dir.'/sample.txt',$sample);
    $topic=['board'=>2,'title'=>'A public question','body'=>'First thought','tags'=>'sample, café'];
    $writer->action('create',$topic+['attachment'=>new CURLFile($dir.'/sample.txt','text/plain','example.png')],422);
    check(!value('SELECT COUNT(*) FROM topics WHERE board=2'),'unsupported file cancels the entire topic');
    $writer->action('create',$topic+['attachment'=>new CURLFile($dir.'/sample.txt','text/plain','example.txt')]);
    $tid=value('SELECT id FROM topics WHERE board=2');
    $pid=value('SELECT id FROM posts WHERE topic=?',[$tid]);
    $fid=value('SELECT id FROM files WHERE post=?',[$pid]);
    check($guest->request('?p=file&id='.$fid)===$sample,'public post attachment');
    check(str_contains($writer->request($writer->location),'First thought'),'post destination');
    check(str_contains($writer->request('?p=activity&filter=mine'),'A public question'),'my topics');
    check(!str_contains($reader->request('?p=activity&filter=mine'),'A public question'),'other members have their own topic list');
    check(str_contains($reader->request('?p=alerts'),'A public question'),'forum follow notification');
    $reader->action('read');
    check(!value('SELECT COUNT(*) FROM alerts WHERE user=3 AND seen=0'),'mark read');
    check(str_contains($reader->request('?p=activity&filter=unread'),'A public question'),'new topic appears in unread');
    $reader->request('?p=topic&id='.$tid);
    check(!str_contains($reader->request('?p=activity&filter=unread'),'A public question'),'read topic disappears from unread');
    $writer->action('edit',['id'=>$pid,'body'=>'Edited first thought']);
    check(str_contains($guest->request($writer->location),'Edited first thought'),'author can edit own post');
    $reader->request('?p=edit&id='.$pid,null,403);
    $reader->action('edit',['id'=>$pid,'body'=>'No'],403);
    $reader->action('follow',['id'=>$tid]);
    $reader->action('bookmark',['id'=>$tid]);
    foreach (['saved','following'] as $route) check(str_contains($reader->request('?p='.$route),'A public question'),$route.' topic present');
    $reader->action('like',['id'=>$pid]);
    check(value('SELECT COUNT(*) FROM reactions WHERE post=?',[$pid])===1,'reaction saved');
    $reader->action('like',['id'=>$pid]);
    check(!value('SELECT COUNT(*) FROM reactions WHERE post=?',[$pid]),'reaction withdrawn');
    $reader->action('reply',['id'=>$tid,'body'=>'A second opinion']);
    $reply=value('SELECT MAX(id) FROM posts WHERE topic=?',[$tid]);
    $writer->action('report',['id'=>$reply,'reason'=>'Please review this reply']);
    check(str_contains($mod->request('?p=reports'),'Please review this reply'),'report available to moderator');
    foreach (['answer','resolve','moderate'] as $action) $writer->action($action,['id'=>$reply],403);
    $mod->action('resolve',['id'=>$reply]);
    check(!str_contains($admin->request('?p=reports'),'Please review this reply'),'resolved item removed from queue');
    $mod->action('answer',['id'=>$reply]);
    check(str_contains($guest->request('?p=topic&id='.$tid),'Solution'),'marked answer visible');
    $mod->action('moderate',['id'=>$reply]);
    check(!str_contains($guest->request('?p=topic&id='.$tid),'A second opinion'),'hidden reply withheld');
    $guest->request('?p=jump&id='.$reply,null,404);
    $mod->action('moderate',['id'=>$reply]);
    $mod->action('edit',['id'=>$reply,'body'=>'Moderated response']);
    check(str_contains($guest->request($mod->location),'Moderated response'),'moderator edit saved');
    check(value('SELECT COUNT(*) FROM audit WHERE actor=4 AND event LIKE ?',["Edited post #$reply%"])===1,'moderator edit recorded');

    foreach (['pinned','locked','hidden'] as $toggle) {
        $writer->action($toggle,['id'=>$tid],403);
        $mod->action($toggle,['id'=>$tid]);
        check(value("SELECT $toggle FROM topics WHERE id=?",[$tid])===1,'moderator toggled '.$toggle);
    }
    $reader->request('?p=topic&id='.$tid,null,404);
    $guest->request('?p=file&id='.$fid,null,404);
    $mod->action('hidden',['id'=>$tid]);
    $writer->action('edit',['id'=>$pid,'body'=>'No'],403);
    $mod->action('locked',['id'=>$tid]);

    // A moderator may edit content in this forum but cannot move it across audiences.
    $mod->action('move',['id'=>$tid,'board'=>4],403);
    $admin->action('move',['id'=>$tid,'board'=>6]);
    $writer->request('?p=topic&id='.$tid);
    check($writer->request('?p=file&id='.$fid)===$sample,'team member retains access after move');
    child(['revoke','2','1']);
    $writer->request('?p=settings',null,403);
    $writer->action('login',['email'=>'writer@example.test','password'=>$password]);
    foreach ([$guest,$reader,$mod,$writer] as $visitor) {
        $visitor->request('?p=topic&id='.$tid,null,404);
        $visitor->request('?p=jump&id='.$pid,null,404);
        $visitor->request('?p=file&id='.$fid,null,404);
        foreach (['','?p=activity','?p=search&q=thought'] as $url)
            check(!str_contains($visitor->request($url),'A public question'),'moved question absent from '.$url);
        if ($visitor!==$guest) foreach (['saved','following','alerts'] as $route)
            check(!str_contains($visitor->request('?p='.$route),'A public question'),'moved question absent from '.$route);
    }
    $mod->action('moderate',['id'=>$pid],404);
    $admin->action('move',['id'=>$tid,'board'=>2]);
    check(str_contains($reader->request('?p=saved'),'A public question'),'bookmark survives permission changes');

    // Place an invisible reply among exactly one page of visible posts.
    $hidden=add('posts',['topic'=>$tid,'author'=>2,'body'=>'Hidden row','created'=>time(),'hidden'=>1]);
    for ($n=3;$n<=PAGE;$n++) add('posts',['topic'=>$tid,'author'=>2,'body'=>"Row $n",'created'=>time()]);
    $last=value('SELECT MAX(id) FROM posts WHERE topic=?',[$tid]);
    $reader->request('?p=jump&id='.$last,null,303);
    check($reader->location==="?p=topic&id=$tid&page=1#post-$last",'member jump ignores hidden replies');
    $mod->request('?p=jump&id='.$last,null,303);
    check($mod->location==="?p=topic&id=$tid&page=2#post-$last",'staff jump includes hidden replies');
    $writer->action('reply',['id'=>$tid,'body'=>'Just over the boundary']);
    $new=value('SELECT MAX(id) FROM posts WHERE topic=?',[$tid]);
    check($writer->location==="?p=topic&id=$tid&page=2#post-$new",'topic reply starts next page');
    check(str_contains($writer->request($writer->location),'Just over the boundary'),'new message at destination');
    $reader->request('?p=jump&id='.$hidden,null,404);
    check(str_contains($reader->request('?p=topic&id='.$tid.'&page=99999'),'Just over the boundary'),'stale bookmark clamped to last visible page');
}

function workflowPrivacy(TestClient $admin,TestClient $mod,TestClient $writer,TestClient $reader,TestClient $guest): void {
    $writer->request('?p=compose&id=3');
    $writer->action('send',['recipient'=>3,'title'=>'Direct conversation','body'=>'Fixture message']);
    $thread=value('SELECT id FROM threads');
    $message=value('SELECT id FROM messages');
    check(str_contains($writer->request($writer->location),'Fixture message'),'sender follows message link');
    $file=add('files',['message'=>$message,'name'=>'private.txt','bytes'=>7]);
    file_put_contents(chosenRoot('uploads').'/private.txt','example');
    add('media',['file'=>$file,'root'=>'uploads','relative_path'=>'private.txt','expected'=>7]);
    foreach ([$mod,$admin] as $visitor) {
        check(!str_contains($visitor->request('?p=inbox'),'Direct conversation'),'no staff inbox override');
        $visitor->request('?p=inbox&id='.$thread,null,404);
        $visitor->request('?p=file&id='.$file,null,404);
        $visitor->action('send',['id'=>$thread,'body'=>'Denied'],404);
    }
    $guest->request('?p=file&id='.$file,null,403);
    check(value('SELECT COUNT(*) FROM messages')===1 && !value('SELECT seen FROM participants WHERE user=3 AND thread=?',[$thread]),'foreign requests did not change messages or read state');
    check(str_contains($reader->request('?p=inbox'),'Direct conversation'),'recipient can see conversation');
    check(str_contains($reader->request('?p=inbox&id='.$thread),'private.txt'),'private attachment link');
    check($reader->request('?p=file&id='.$file)==='example','private attachment content');
    check(value('SELECT seen FROM participants WHERE user=3 AND thread=?',[$thread])===1,'recipient read state');
    $reader->action('send',['id'=>$thread,'body'=>'A private answer']);
    check(str_contains($writer->request($reader->location),'A private answer'),'reply delivery');
    $writer->action('profile',['bio'=>'Unlisted biography']);
    check(str_contains($writer->request('?p=member&id=2'),'Unlisted biography'),'member can see own unlisted profile');
    check(str_contains($admin->request('?p=member&id=2'),'Unlisted biography'),'administrator can manage an unlisted profile');
    foreach ([$mod,$reader,$guest] as $visitor) {
        $visitor->request('?p=member&id=2',null,404);
        check(!str_contains($visitor->request('?p=members'),'?p=member&amp;id=2"'),'unlisted member excluded from directory');
    }
    $reader->request('?p=compose&id=2',null,404);
    $reader->action('send',['recipient'=>2,'title'=>'Denied','body'=>'Denied'],422);
    $writer->action('profile',['bio'=>'Listed biography','listed'=>'on']);
    check(str_contains($guest->request('?p=member&id=2'),'Listed biography'),'profile opt-in');
}

function workflowLibrary(string $dir,TestClient $admin,TestClient $reader,TestClient $guest): void {
    $a=realpath($dir.'/library-a');
    $b=realpath($dir.'/library-b');
    $bytes=random_bytes(513);
    foreach ([$a,$b] as $folder) {
        file_put_contents($folder.'/package.bin',$bytes);
        child(['storage','downloads',$folder]);
    }
    $admin->request('?p=storage');
    $admin->action('storage',['downloads'=>$a]);
    check(chosenRoot('downloads')===$a,'administrator selected first library');
    $admin->action('storage',['downloads'=>$b,'screenshots'=>$dir],422);
    check(chosenRoot('downloads')===$a,'failed library update rolls back all path choices');

    $parent=add('collections',['name'=>'Managed downloads','access'=>'admin']);
    $category=add('collections',['name'=>'Release files','parent'=>$parent,'access'=>'public']);
    foreach (['Free','Paid','Hidden'] as $type) {
        $id=add('downloads',['title'=>$type.' package','description'=>'Small fixture','created'=>1,'updated'=>1,
            'collection'=>$category,'paid'=>(int)($type==='Paid'),'hidden'=>(int)($type==='Hidden')]);
        $linked[$type]=add('files',['download'=>$id,'name'=>'package.bin','bytes'=>strlen($bytes)]);
        add('media',['root'=>'downloads','relative_path'=>'package.bin','file'=>$linked[$type],'expected'=>strlen($bytes)]);
        $listing[$type]=$id;
    }
    $guest->request('?p=downloads&category='.$category,null,404);
    $reader->request('?p=downloads&id='.$listing['Free'],null,404);
    $reader->request('?p=file&id='.$linked['Free'],null,404);
    $admin->action('collection',['id'=>$parent,'access'=>'members']);
    $guest->request('?p=downloads&id='.$listing['Free'],null,404);
    $library=$reader->request('?p=downloads&category='.$category);
    check(str_contains($library,'Free package'),'member can see listing');
    $filtered=$reader->request('?p=downloads&category='.$category.'&q=Free');
    check(str_contains($filtered,'value="'.$category.'" selected>Release files') &&
        str_contains($filtered,'name="q" value="Free"') && str_contains($filtered,'>Filter</button>') &&
        str_contains($filtered,'Free package'),'download filters retain the chosen category and query');
    check(!str_contains($reader->request('?p=downloads&category='.$category.'&q=unmatched'),'Free package'),
        'the search term narrows the selected category');
    foreach (['Paid','Hidden'] as $type) {
        check(!str_contains($library,$type.' package'),'restricted listing absent');
        $reader->request('?p=downloads&id='.$listing[$type],null,404);
        $reader->request('?p=file&id='.$linked[$type],null,404);
        $admin->request('?p=downloads&id='.$listing[$type]);
        check($admin->request('?p=file&id='.$linked[$type])===$bytes,'admin can review restricted file');
    }
    $admin->action('collection',['id'=>$parent,'access'=>'public']);
    $file='?p=file&id='.$linked['Free'];
    check(str_contains($guest->request('?p=downloads&id='.$listing['Free']),'package.bin'),'public package link');
    foreach (['0-0'=>[0,1],'2-7'=>[2,6],'-8'=>[505,8],'512-'=>[512,1],'510-999'=>[510,3]] as $range=>[$offset,$length]) {
        $part=$guest->request($file,null,206,(string)$range);
        check($part===substr($bytes,$offset,$length),'exact bytes for range '.$range);
        check(str_contains(strtolower($guest->headers),"content-range: bytes $offset-".($offset+$length-1).'/513'),'range headers for '.$range);
    }
    foreach (['513-','4-2','-0'] as $range) {
        $guest->request($file,null,416,$range);
        check(str_contains(strtolower($guest->headers),'content-range: bytes */513'),'invalid range length');
    }
    check(value('SELECT hits FROM downloads WHERE id=?',[$listing['Free']])===0,'ranges do not inflate full download count');
    check($guest->request($file)===$bytes,'binary payload unchanged');
    check(value('SELECT hits FROM downloads WHERE id=?',[$listing['Free']])===1,'full package counted once');
    check(str_contains(strtolower($guest->headers),'content-disposition: attachment'),'download served as attachment');

    child(['media','--hash']);
    check(value("SELECT COUNT(*) FROM media WHERE root='downloads' AND state='verified'")===3,'library verification');
    $admin->action('storage',['downloads'=>$b]);
    check(value("SELECT COUNT(*) FROM media WHERE root='downloads' AND state='pending'")===3,'library switch clears previous verification state');
    check($guest->request($file)===$bytes,'same file in alternate root');
    file_put_contents($b.'/package.bin',str_repeat('x',513));
    child(['media','--hash']);
    $guest->request($file,null,404);
    $admin->action('storage',['downloads'=>$a]);
    child(['media']);
    check($guest->request($file)===$bytes,'valid original restored after failed integrity check');
}

function workflowAppearance(TestClient $admin,TestClient $guest): void {
    $admin->request('?p=appearance');
    $logo='<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10" fill="#90f"/></svg>';
    $image='data:image/svg+xml;base64,'.base64_encode($logo);
    $admin->action('appearance',['layout'=>'midnight','strapline'=>'A & B','logo'=>$image,'eyebrow'=>'Synthetic banner']);
    $home=$guest->request();
    check(str_contains($home,'A &amp; B') && str_contains($home,'Synthetic banner'),'local theme labels escaped');
    check($guest->request('?p=art&slot=logo')===$logo,'artwork served unchanged');
    check(str_contains(strtolower($guest->headers),'content-type: image/svg+xml') && str_contains(strtolower($guest->headers),'sandbox'),'artwork response isolation');
    $admin->action('appearance',['layout'=>'classic','logo'=>'data:image/png;base64,'.base64_encode('invalid image')],422);
    check(setting('layout')==='midnight' && setting('art_logo')===$image,'invalid image preserves working theme');
    $admin->action('appearance',['layout'=>'classic','clear_logo'=>'on']);
    $guest->request('?p=art&slot=logo',null,404);
}

function workflowAccounts(string $base,string $password,TestClient $admin,TestClient $mod,TestClient $writer,TestClient $reader): void {
    $otherSession=workflowLogin($base,'writer@example.test',$password);
    $newPassword=bin2hex(random_bytes(16));
    $writer->action('password',['current'=>'incorrect','password'=>$newPassword],403);
    $writer->action('password',['current'=>$password,'password'=>$newPassword]);
    $writer->request('?p=settings',null,403);
    $otherSession->request('?p=settings',null,403);
    $writer->request('?p=login');
    $writer->action('login',['email'=>'writer@example.test','password'=>$password],403);
    $writer=workflowLogin($base,'writer@example.test',$newPassword);
    $admin->action('account',['id'=>3,'role'=>'member','blocked'=>'on']);
    $reader->request('?p=settings',null,403);
    $writer->request('?p=member&id=3',null,404);
    $reader->request('?p=login');
    $reader->action('login',['email'=>'reader@example.test','password'=>$password],403);
    $admin->action('account',['id'=>3,'role'=>'member']);
    $reader->request('?p=settings',null,403);
    $reader=workflowLogin($base,'reader@example.test',$password);
    $admin->action('account',['id'=>4,'role'=>'member']);
    $mod->request('?p=reports',null,403);
    $mod=workflowLogin($base,'moderator@example.test',$password);
    $mod->request('?p=reports',null,403);
    $mod->action('pinned',['id'=>1],403);
    $admin->action('settings',['title'=>'Workflow forum']);
    $stranger=new TestClient($base);
    $stranger->request('?p=login');
    $stranger->action('register',['email'=>'late@example.test','name'=>'Latecomer','password'=>$password],403);
    check(value('SELECT COUNT(*) FROM users')===4,'registration closed again');
    foreach ([$writer,$reader,$mod,$admin] as $client) {
        $client->action('logout');
        $client->request('?p=settings',null,403);
    }
}

function workflowTests(string $parent): void {
    global $db;
    $dir=$parent.'/workflow';
    ensure(mkdir($dir,0700),'Missing or reused workflow test folder.');
    foreach (['data','uploads','screenshots','library-a','library-b'] as $part) ensure(mkdir($dir.'/'.$part,0700),'Cannot prepare workflow fixture.');
    $env=['CX_DATA'=>$dir.'/data','CX_UPLOADS'=>$dir.'/uploads','CX_SCREENSHOTS'=>$dir.'/screenshots',
        'CX_DOWNLOADS'=>null,'CX_HTTPS'=>null,'CX_LOCAL_ONLY'=>'1','CX_PASSWORD'=>null];
    $old=[];
    foreach ($env as $key=>$value) {
        $old[$key]=getenv($key);
        putenv($value===null?$key:"$key=$value");
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $password=bin2hex(random_bytes(16));
        $db=connect(true);
        configure('title','Workflow forum');
        configure('registration','closed');
        add('users',['name'=>'Owner','email'=>'owner@example.test','password'=>passwordFor($password),'role'=>'admin','joined'=>time()]);
        withServer($dir,function(string $base) use ($password,$dir) {
            $admin=workflowLogin($base,'owner@example.test',$password);
            $admin->action('settings',['title'=>'Workflow forum','open'=>'on']);
            $guest=new TestClient($base);
            foreach (['Writer','Reader','Moderator'] as $name) {
                $client=new TestClient($base);
                $client->request('?p=register');
                $client->action('register',['name'=>$name,'email'=>strtolower($name).'@example.test','password'=>$password]);
                $client->request('?p=settings');
                $actors[]=$client;
            }
            [$writer,$reader,$mod]=$actors;
            $admin->action('account',['id'=>4,'role'=>'moderator']);
            $mod->request('?p=settings',null,403);
            $mod=workflowLogin($base,'moderator@example.test',$password);
            workflowRoles($admin,$mod,$writer,$reader,$guest,$password);
            workflowDiscussion($dir,$admin,$mod,$writer,$reader,$guest,$password);
            workflowPrivacy($admin,$mod,$writer,$reader,$guest);
            workflowLibrary($dir,$admin,$reader,$guest);
            workflowAppearance($admin,$guest);
            workflowAccounts($base,$password,$admin,$mod,$writer,$reader);
        });
        verifyDatabase();
        echo "Member, moderator and administrator workflows passed.\n";
    } finally {
        $db=null;
        foreach ($old as $key=>$value) putenv($value===false?$key:"$key=$value");
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-workflow-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create test directory.');
    try {
        workflowTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {
        clearTestDir($dir);
    }
}
