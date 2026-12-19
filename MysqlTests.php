<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

// Defaults to SQLite. Run once per empty server database with CX_DB_DRIVER, HOST, PORT,
// NAME, USER and PASSWORD set (all prefixed CX_DB_). Leave CX_DATA unset.
// The suite removes its own temporary files and never drops the database.
require __DIR__.'/tests.php';

function sqlTestImport(string $dir): void {
    $source=$dir.'/fixture.sql';
    file_put_contents($source,sqlFixture(5,'demo_'));
    $snapshot=$dir.'/snapshot';
    // Keep fixture progress out of stdout so the activation session can start.
    ob_start();
    try {(new Backup())->convert('5',$source,$snapshot,'demo_');}
    finally {ob_end_clean();}
    $import=new Migrator();
    $report=$import->run($snapshot);
    check($report['rows']['posts']===2 && value('SELECT COUNT(*) FROM topics')===0,'rollback after import preview');
    check(value('SELECT COUNT(*) FROM users')===1,'preview preserves administrator');
    $import->run($snapshot,false);
    check($import->run($snapshot,false)['status']==='already imported','repeat migration is idempotent');
    check(value('SELECT COUNT(*) FROM users')===3 && value('SELECT COUNT(*) FROM boards')===2,'migrated users and boards');
    check(value('SELECT COUNT(*) FROM users WHERE password IS NULL')===2,'private source passwords excluded');
    check(value("SELECT COUNT(*) FROM posts WHERE body='Snowman ☃'")===1,'imported UTF-8');
    check(value('SELECT COUNT(*) FROM downloads')===1 && value('SELECT COUNT(*) FROM media')===1,'linked files imported');
    check(!accessible(null) && count(accessible(['role'=>'admin','id'=>1]))===2,'imported boards require review');
    require_once __DIR__.'/DownloadHistory.php';
    $log=$dir.'/downloads.sql';
    file_put_contents($log,'INSERT INTO demo_downloads_downloads(dfid,dtime) VALUES (1,86401),(1,86500),(1,172800),(99,1);');
    $listing=value("SELECT local_id FROM legacy WHERE kind='downloads' AND source_id='1'");
    query('INSERT INTO download_daily(download,day,hits) VALUES(?,?,?)',[$listing,1,PHP_INT_MAX]);
    rejects(fn()=>importDownloadHistory(5,$log,'demo_',true),'daily count is invalid or too large');
    query('UPDATE download_daily SET hits=3 WHERE download=? AND day=1',[$listing]);
    $counts=static fn()=>rows('SELECT day,hits FROM download_daily WHERE download=? ORDER BY day',[$listing]);
    $preview=importDownloadHistory(5,$log,'demo_');
    check($preview['mapped_hits']===3 && $preview['unmapped_hits']===1 && $counts()===[['day'=>1,'hits'=>3]],
        'history preview rolls back new and updated daily counters');
    check(importDownloadHistory(5,$log,'demo_',true)['status']==='applied'
        && importDownloadHistory(5,$log,'demo_',true)['status']==='already imported'
        && $counts()===[['day'=>1,'hits'=>5],['day'=>2,'hits'=>1]],'daily history import adds to existing counts once');
    verifyDatabase();
}

function sqlTestActivation(string $dir): void {
    require_once __DIR__.'/Actions.php';
    require_once __DIR__.'/AccountActivation.php';
    // Exercise the real queue and password update, replacing only delivery.
    // Never let the HTTP server inherit an enabled mail transport.
    if (!function_exists('mail')) {
        function mail(...$args): bool {throw new LogicException('Only the test mailbox is available.');}
    }
    session_save_path($dir);
    ensure(session_start(),'Cannot start a test session.');
    putenv('CX_IMPORT_ACTIVATION=1');
    putenv('CX_MAIL_FROM=forum@example.test');
    putenv('CX_MAIL_TRANSPORT=php');
    try {
        $mailbox=[];
        $deliver=static function(string $to,string $code) use(&$mailbox): bool {
            $mailbox[]=[$to,$code];
            return true;
        };
        queueActivation('absent@example.test');
        queueActivation('reader@example.test');
        check(processActivationMail($deliver)===1 && processActivationMail($deliver)===0,'one worker claims each activation');
        check(count($mailbox)===1 && $mailbox[0][0]==='reader@example.test','messages only for eligible imported users');
        $password=bin2hex(random_bytes(18));
        rejects(fn()=>confirmImportedActivation('invalid',$password),'Invalid or expired');
        check(value('SELECT attempts FROM activation_requests')===1,'invalid attempt counted before password update');
        check(confirmImportedActivation($mailbox[0][1],$password)==='?p=login','valid code activates imported account');
        check(!value('SELECT COUNT(*) FROM activation_requests')
            && password_verify($password,value("SELECT password FROM users WHERE email='reader@example.test'")),
            'activation sets a new password and removes all pending codes');
    } finally {
        session_destroy();
        foreach (['CX_IMPORT_ACTIVATION','CX_MAIL_FROM','CX_MAIL_TRANSPORT'] as $key) putenv($key);
    }
}

function sqlTestPasswordBridge(): void {
    require_once __DIR__.'/PasswordBridge.php';
    // Exercise real trigger consumption with a synthetic grant, independently
    // of the imported member used for email activation.
    putenv('CX_PASSWORD_IMPORT_KEY='.bin2hex(random_bytes(32)));
    try {
        $address='bridge@example.test';
        $id=add('users',['name'=>'Bridge fixture','email'=>$address,'joined'=>1,'listed'=>0]);
        add('legacy',['kind'=>'members','local_id'=>$id,'source_id'=>'bridge-test',
            'original'=>json_encode(['email'=>$address],JSON_THROW_ON_ERROR)]);
        $user=one('SELECT * FROM users WHERE id=?',[$id]);
        $password=bin2hex(random_bytes(18));
        $hash=password_hash($password,PASSWORD_BCRYPT,['cost'=>10]);
        PasswordBridge::stage($id,$user['version'],$address,$hash,time()+3600);
        $pending=static fn()=>value('SELECT count(*) FROM import_credentials WHERE user=?',[$id]);
        check(PasswordBridge::exchange($user,'incorrect')===null && $pending()===1,'invalid password leaves grant intact');
        $active=PasswordBridge::exchange($user,$password);
        check($active && $active['id']===$id && $active['version']===$user['version']+1
            && $active['password']!==$hash && password_verify($password,$active['password']),
            'password exchange activates the intended member with a new hash');
        check($pending()===0 && PasswordBridge::exchange($user,$password)===null,'grant consumed exactly once');
    } finally {
        putenv('CX_PASSWORD_IMPORT_KEY');
    }
}

// Use the actor's existing authenticated session. Sending HEAD as a guest
// would leave all member read cursors untouched even on a broken build.
function sqlTestHead(TestClient $actor,string $path,int $expected=200): void {
    $ch=curl_init($actor->origin.'/'.$path);
    curl_setopt_array($ch,[CURLOPT_NOBODY=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_COOKIE=>$actor->cookie,
        CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>35,CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false]);
    check(curl_exec($ch)==='' && curl_getinfo($ch,CURLINFO_RESPONSE_CODE)===$expected,
        "HEAD $path returns $expected without a body");
}

function sqlTestReactions(TestClient $owner,TestClient $reader,TestClient $guest,string $url,int $first,int $reply): void {
    $owner->action('like',['id'=>$first]);
    $reader->action('like',['id'=>$reply]);
    // Imported labels share the same post/user key as a local Like.
    $other=(int)value("SELECT id FROM users WHERE email='reader@example.test'");
    add('reactions',['post'=>$first,'user'=>$other,'label'=>'Like']);
    add('reactions',['post'=>$reply,'user'=>$other,'label'=>'<Helpful>']);
    $article=static function(string $html,int $post): string {
        check((bool)preg_match('~<article\b[^>]*\bid="post-'.$post.'">(.*?)</article>~s',$html,$match),'post rendered for reaction check');
        return $match[1];
    };
    foreach ([$guest,$reader,$owner] as $actor) {
        $html=$actor->request($url);
        $opening=$article($html,$first);
        $response=$article($html,$reply);
        check(str_contains($opening,'>Like 2</span>') && !str_contains($opening,'Helpful')
            && str_contains($response,'>Like 1</span>') && str_contains($response,'>&lt;Helpful&gt; 1</span>')
            && !str_contains($html,'<Helpful>'),'reaction counts stay grouped by post and escaped label');
        if ($actor===$guest) {
            check(!str_contains($html,'name="action" value="like"'),'guest sees badges without reaction controls');
        } else {
            check(str_contains($opening,$actor===$owner?'Undo reaction</button>':'Like</button>')
                && str_contains($response,$actor===$reader?'Undo reaction</button>':'Like</button>'),
                'undo state belongs to this viewer and post only');
        }
    }
    $reader->action('like',['id'=>$reply]);
    $response=$article($reader->request($url),$reply);
    check(str_contains($response,'Like</button>') && !str_contains($response,'>Like 1</span>')
        && str_contains($response,'>&lt;Helpful&gt; 1</span>'),'withdrawing one reaction preserves another label');
}

function sqlTestDownloads(TestClient $owner,TestClient $reader,TestClient $guest): void {
    $collection=add('collections',['name'=>'Public files','access'=>'public']);
    $id=add('downloads',['collection'=>$collection,'title'=>'Sky chart','author'=>1,'description'=>'Printable map',
        'created'=>time(),'updated'=>time(),'version'=>'1']);
    $bytes="Fixture\0\xff\n".random_bytes(128);
    $stream=fopen('php://temp','w+b');
    fwrite($stream,$bytes);
    rewind($stream);
    try {
        $file=putObject('download',$id,'chart.bin',$stream,strlen($bytes),hash('sha256',$bytes));
    } finally {fclose($stream);}
    check($reader->request('?p=file&id='.$file)===$bytes,'binary attachment round trip');
    check(str_contains($reader->request('?p=home&period=7'),'Sky chart'),'weekly top downloads include new download');
    $page='?p=downloads&id='.$id;
    $reader->request($page);
    $reader->action('download-follow',['id'=>$id]);
    $reader->action('download-follow',['id'=>$id]);
    check(value('SELECT COUNT(*) FROM download_follows WHERE download=?',[$id])===1,'duplicate follow keeps one subscription');
    require_once __DIR__.'/DownloadFollows.php';
    recordDownloadEdit($id,true,false,false);
    check(str_contains($reader->request('?p=following-downloads&filter=updated'),'Sky chart'),'followed version is marked updated');
    sqlTestHead($reader,$page);
    check(value('SELECT seen FROM download_follows WHERE download=?',[$id])===0,'HEAD preserves unread download revisions');
    $reader->request($page);
    check(value('SELECT seen FROM download_follows WHERE download=?',[$id])===1,'GET marks the followed revision seen');
    $reader->action('feedback-download',['id'=>$id,'body'=>'A useful printable map for an evening walk','rating'=>4]);
    $entry=value('SELECT id FROM feedback WHERE download=?',[$id]);
    check(!str_contains($guest->request($page),'evening walk'),'unapproved review stays private');
    $owner->action('feedback-moderate',['id'=>$entry,'decision'=>'approve','revision'=>1]);
    check(str_contains($guest->request($page),'4.0 out of 5 based on 1 rating'),'approved review contributes to rating');
}

function sqlTestOrders(TestClient $owner,TestClient $reader,TestClient $guest): void {
    $owner->request('?p=commerce-admin');
    $guest->request('?p=shop',null,404);
    $reader->action('commerce-settings',['access'=>'public'],403);
    $owner->action('commerce-settings',['access'=>'public']);
    $product=['name'=>'Member handbook','category'=>'Books','description'=>'Printed guide','days'=>0,
        'currency'=>'USD','price'=>'12.34','access'=>'public','stock'=>4,'reviewed'=>'on'];
    $owner->action('commerce-save',$product);
    $id=(int)value('SELECT id FROM shop_products WHERE name=?',[$product['name']]);
    check($id>0 && str_contains($guest->request('?p=product&id='.$id),'Member handbook'),'public product');
    $item=['id'=>$id,'quantity'=>1,'revision'=>1];
    $guest->action('commerce-add',$item,403);
    $reader->action('commerce-add',$item);
    $reader->action('commerce-add',$item);
    $checkout=['manual'=>'on','total'=>'1'];
    $cart=$reader->request('?p=cart');
    check(preg_match('/name="revision" value="([a-f0-9]{64})"/',$cart,$token)===1,'cart revision');
    $reader->action('commerce-checkout',$checkout+['revision'=>$token[1]]);
    $order=one('SELECT id,state,total FROM shop_orders');
    check($order && $order['total']===2468 && $order['state']==='submitted','catalog prices determine manual total');
    check(value('SELECT stock FROM shop_products WHERE id=?',[$id])===2,'manual order reserves inventory');
    $move=['id'=>$order['id'],'previous'=>'submitted','state'=>'confirmed'];
    $reader->action('commerce-order',$move,403);
    $owner->action('commerce-order',$move);
    $owner->action('commerce-order',$move,409);
    $owner->action('commerce-order',['id'=>$order['id'],'previous'=>'confirmed','state'=>'completed','fulfilled'=>'on']);
    $reader->request('?p=orders&id='.$order['id']);
    check(value('SELECT state FROM shop_orders WHERE id=?',[$order['id']])==='completed','manual order completed');
    check(!value('SELECT COUNT(*) FROM billing_subscriptions'),'no recurring agreements');
}

function sqlTestSpamRefusal(TestClient $owner,TestClient $guest): void {
    $owner->action('guard',['activation'=>'direct','spam'=>'on','first_links'=>2,
        'blocked_domains'=>'mail.example.test','blocked_links'=>'promotions.example.test']);
    // Seed a full log and a late-arriving expired event. Both retention
    // conditions must run even though the request itself ends in HTTP 422.
    $batch=implode(',',array_fill(0,100,"(?,'Registration','Recent fixture')"));
    $times=array_fill(0,100,time());
    for ($i=0;$i<20;$i++) query("INSERT INTO guard_events(created,area,reason) VALUES $batch",$times);
    add('guard_events',['created'=>time()-31*86400,'area'=>'Registration','reason'=>'Expired fixture']);
    $guest->request('?p=register');
    $address='blocked@sub.mail.example.test';
    $guest->action('register',['name'=>'Rejected application','email'=>$address,'password'=>bin2hex(random_bytes(18))],422);
    check(!value('SELECT 1 FROM users WHERE email=?',[$address])
        && !value('SELECT 1 FROM registration_requests WHERE email=?',[$address]),'blocked signup creates no user or pending request');
    check(one('SELECT area,reason FROM guard_events ORDER BY id DESC LIMIT 1')===
        ['area'=>'Registration','reason'=>'Blocked email domain'],'registration refusal persists without rejected address');
    check(value('SELECT COUNT(*) FROM guard_events')===1999
        && !value("SELECT 1 FROM guard_events WHERE reason='Expired fixture'"),'refusal cleanup keeps only recent events within the size cap');
    check(str_contains($owner->request('?p=guard'),'Blocked email domain'),'administrator sees retained refusal reason');
}

function sqlTestForum(string $base,#[SensitiveParameter] string $password): void {
    $guest=new TestClient($base,false);
    $owner=new TestClient($base,false);
    $reader=new TestClient($base,false);
    $home=$guest->request();
    check(str_contains($home,'Server test') && !str_contains($home,'Snowman'),'private import excluded from home');
    $guest->request('?p=register',null,403);
    $guest->request('?p=admin',null,403);
    $owner->request('?p=login');
    $owner->action('login',['email'=>'owner@example.test','password'=>$password]);
    $owner->request('?p=admin');
    $owner->action('settings',['title'=>'Closed','intro'=>'Not allowed'],403);
    $owner->unlockAdmin($password);
    foreach (['general','admin-forums','admin-members','group-limits','admin-downloads','commerce-orders','admin-audit'] as $route) {
        $owner->request('?p='.$route);
        $guest->request('?p='.$route,null,403);
    }
    $owner->action('settings',['title'=>'Server test','intro'=>'Start a discussion','open'=>'on']);
    $owner->action('board',['name'=>'Lobby','kind'=>'discussions','icon'=>'chat','access'=>'public']);
    $board=(int)value("SELECT id FROM boards WHERE name='Lobby'");
    check($board>0 && str_contains($guest->request('?p=board&id='.$board),'Lobby'),'public board');
    sqlTestSpamRefusal($owner,$guest);
    $reader->request('?p=register');
    $credentials=['email'=>'new-reader@example.test','password'=>bin2hex(random_bytes(18))];
    $reader->action('register',['name'=>'New reader']+$credentials);
    $reader->request('?p=settings');
    $reader->action('logout');
    $reader->request('?p=settings',null,403);
    $reader->request('?p=login');
    $reader->action('login',$credentials);
    $reader->request('?p=settings');
    $reader->request('?p=admin',null,403);
    $reader->action('admin-unlock',['password'=>$password],403);
    $reader->action('identity-signature',['profile_revision'=>0,'signature'=>'Draft']);
    $reader->action('identity-signature',['profile_revision'=>1,'signature'=>'Clear skies','signature_visible'=>'on']);
    $reader->action('identity-signature',['profile_revision'=>1,'signature'=>'Stale update'],409);
    $reader->action('create',['board'=>$board,'title'=>'Filtered topic','body'=>'https://promotions.example.test/private'],422);
    check(!value('SELECT 1 FROM topics WHERE board=?',[$board])
        && one('SELECT area,reason FROM guard_events ORDER BY id DESC LIMIT 1')===['area'=>'Posts','reason'=>'Blocked destination'],
        'blocked topic persists its reason without saving the post');
    $reader->action('create',['board'=>$board,'title'=>'Astronomy 🌙','body'=>'Orbit <em>sun</em>','tags'=>'space',
        'poll_question'=>'What should we observe?','poll_choices'=>"Moon\nPlanets"]);
    $topic=(int)value('SELECT id FROM topics WHERE board=?',[$board]);
    $url='?p=topic&id='.$topic;
    $first=(int)value('SELECT id FROM posts WHERE topic=?',[$topic]);
    $uid=(int)value('SELECT author FROM posts WHERE id=?',[$first]);
    query('UPDATE users SET seen=1 WHERE id=?',[$uid]);
    $views=static fn()=>value('SELECT views FROM topics WHERE id=?',[$topic]);
    $read=static fn()=>value('SELECT last_post FROM reads WHERE topic=? AND user=?',[$topic,$uid]);
    $seen=static fn()=>value('SELECT seen FROM users WHERE id=?',[$uid]);
    $before=$views();
    sqlTestHead($guest,$url);
    sqlTestHead($reader,$url);
    check($views()===$before && !$read() && $seen()===1,'HEAD leaves topic views, read state and member activity untouched');
    check(str_contains($reader->request($url),'&lt;em&gt;sun&lt;/em&gt;'),'escaped post');
    check($views()===$before+1 && $read()===$first && $seen()>1,'GET records one topic view, first read and member activity');
    check(str_contains($owner->request($url),'Clear skies'),'published signature survives a stale edit');
    $ballot=['id'=>$topic,'choices[0]'=>'0'];
    $owner->action('poll-vote',$ballot);
    $reader->action('poll-vote',$ballot);
    $reader->action('poll-vote',$ballot,409);
    check(value('SELECT votes FROM poll_counts WHERE topic=? AND choice=0',[$topic])===2,'one vote per member');
    $owner->action('reply',['id'=>$topic,'body'=>'A unique stargazing marker']);
    sqlTestHead($reader,$url);
    check($read()===$first,'HEAD does not advance an existing read cursor');
    check(str_contains($reader->request($url),'unique stargazing marker'),'posted reply');
    $search='?p=search&q=stargazing';
    check(str_contains($guest->request($search),'Astronomy 🌙'),'guest search indexes visible reply');
    $post=(int)value('SELECT max(id) FROM posts WHERE topic=?',[$topic]);
    check($read()===$post,'GET advances to the newly visible reply');
    sqlTestReactions($owner,$reader,$guest,$url,$first,$post);
    $reader->action('report',['id'=>$post,'reason'=>'Synthetic review']);
    check(str_contains($owner->request('?p=reports'),'Synthetic review'),'moderation report');
    $owner->action('resolve',['id'=>$post]);
    $owner->action('moderate',['id'=>$post]);
    check(!str_contains($guest->request($search),'Astronomy 🌙'),'hidden replies excluded from search');
    check(!str_contains($guest->request($url),'&lt;Helpful&gt;'),'hidden reply badges stay hidden from guests');
    $owner->action('moderate',['id'=>$post]);
    $reader->action('reply',['id'=>$topic,'body'=>'My telescope is ready for tonight.']);
    check(str_contains($guest->request($url),'My telescope is ready'),'guest can read new member reply');
    check(str_contains($reader->request('?p=search&q=telescope'),'Astronomy 🌙'),'member can search replies');
    $reader->request('?p=achievements');
    $owner->request('?p=leaderboard&filter=7');
    $reader->action('send',['recipient'=>1,'title'=>'A direct message','body'=>'Personal message marker']);
    $thread=(int)value("SELECT id FROM threads WHERE title='A direct message'");
    $inboxSeen=static fn()=>value('SELECT seen FROM participants WHERE thread=? AND user=1',[$thread]);
    sqlTestHead($guest,'?p=inbox&id='.$thread,403);
    sqlTestHead($owner,'?p=inbox&id='.$thread);
    check($inboxSeen()===0,'HEAD leaves the private conversation unread');
    check(str_contains($owner->request('?p=inbox&id='.$thread),'Personal message marker'),'private message');
    check($inboxSeen()===1,'GET marks the last conversation page read');
    $guest->request('?p=inbox&id='.$thread,null,403);
    foreach (['languages','blocks','site-controls','site-cache','posting-controls','post-images','moderation','warnings',
        'statuses','status-review','privacy','privacy-admin','security-review','polls','commerce-donations','commerce-plans',
        'commerce-subscriptions','commerce-history','commerce-products','achievement-admin','leaderboard','feedback-review',
        'clubs','courses','course-admin','blogs','blog-review','blog-settings','gallery','gallery-review','pages',
        'page-editor','menus','activity','saved','following','members','inbox','alerts','downloads','migration','imports',
        'rss-import','group-access','following-downloads','email','events','event-edit','guard','storage','appearance'] as $route) {
        $owner->request('?p='.$route);
    }
    sqlTestDownloads($owner,$reader,$guest);
    sqlTestOrders($owner,$reader,$guest);
    $owner->action('admin-lock');
    $owner->request('?p=settings');
    check(str_contains($owner->request('?p=admin'),'admin-unlock'),'admin area locked independently');
}

function sqlTestRun(bool $sqlite): void {
    global $db,$checks;
    umask(0077);
    foreach (getenv() as $key=>$v) {
        if (str_starts_with($key,'CX_') && !str_starts_with($key,'CX_DB_') && $key!=='CX_DATA') putenv($key);
    }
    if ($sqlite || !getenv('CX_DB_DRIVER')) putenv('CX_DB_DRIVER=sqlite');
    $driver=getenv('CX_DB_DRIVER');
    if ($driver!=='sqlite') {
        ensure(in_array($driver,['mysql','mariadb','pgsql'],true),'Choose mysql, mariadb or pgsql.');
        ensure(in_array(getenv('CX_DB_HOST'),['localhost','127.0.0.1','::1'],true),'Set CX_DB_HOST to a loopback test server.');
        ensure(preg_match('/^cx_[a-zA-Z0-9_]{1,52}$/D',(string)getenv('CX_DB_NAME')),'Use an empty test database named cx_ followed by a suffix.');
    }
    $temp=realpath(sys_get_temp_dir());
    $dir=getenv('CX_DATA')?:$temp.DIRECTORY_SEPARATOR.'cx-sql-'.bin2hex(random_bytes(12));
    ensure($temp && realpath(dirname($dir))===$temp && !file_exists($dir) && !is_link($dir) && mkdir($dir,0700),
        'Unset CX_DATA or choose a new directory directly inside the system temporary directory.');
    try {
        putenv('CX_DATA='.$dir);
        putenv('CX_CAPTCHA_MODE=off');
        $password=bin2hex(random_bytes(18));
        putenv('CX_PASSWORD='.$password);
        child(['install','owner@example.test','Admin','Server test']);
        putenv('CX_PASSWORD');
        $db=connect();
        $pdoDriver=$db->getAttribute(PDO::ATTR_DRIVER_NAME);
        check($pdoDriver===($driver==='mariadb'?'mysql':$driver) && DatabaseConfig::driver()===$driver,'requested backend is active');
        check(password_verify($password,value("SELECT password FROM users WHERE role='admin'")),'CLI administrator password');
        child(['check']);
        sqlTestImport($dir);
        if ($pdoDriver==='mysql') {
            require_once __DIR__.'/MysqlWritesTests.php';
            mysqlWritesTests();
        } elseif ($pdoDriver==='pgsql') {
            require_once __DIR__.'/PgWritesTests.php';
            pgWritesTests();
        }
        sqlTestPasswordBridge();
        sqlTestActivation($dir);
        withServer($dir,static fn(string $base)=>sqlTestForum($base,$password));
        verifyDatabase();
        child(['check']);
        echo "PASS $driver, $checks checks for installation, import, permissions, HTTP and manual orders.\n";
    } finally {
        $db=null;
        clearTestDir($dir);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    try {
        sqlTestRun(($argv[1]??'')==='--sqlite');
    } catch (Throwable $e) {
        $message=$e instanceof Problem || get_class($e)===RuntimeException::class?$e->getMessage():'Check the test database and PHP configuration.';
        fwrite(STDERR,'FAIL '.basename($e->getFile()).':'.$e->getLine().' '.$message."\n");
        exit(1);
    }
}
