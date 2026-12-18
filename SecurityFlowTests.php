<?php
declare(strict_types=1);

// Run with php SecurityFlowTests.php. No host, database or user arguments.
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/tests.php';

function extraLogin(string $base,string $name,#[SensitiveParameter] string $password): TestClient {
    $client=new TestClient($base);
    $client->request('?p=login');
    $before=clone $client;
    $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
    $client->request('?p=settings');
    check($client->cookie!=='' && $before->cookie!==$client->cookie && $client->csrf!=='' && $before->csrf!==$client->csrf,'sign-in rotates both credentials');
    return $client;
}

// Preload counters directly in this disposable DB. No timed waits or repeated login attempts.
function extraQuota(string $key,int $hits,int $seconds=180): void {
    query('INSERT OR REPLACE INTO limits(bucket,hits,expires) VALUES(?,?,?)',[hash('sha256',$key),$hits,time()+$seconds]);
}
function extraHits(string $key): int {
    return (int)value('SELECT hits FROM limits WHERE bucket=?',[hash('sha256',$key)]);
}
function extraChallenge(string $base,#[SensitiveParameter] string $password): void {
    foreach (['login','register'] as $action) {
        $client=new TestClient($base);
        $html=$client->request('?p='.$action);
        check(str_contains($html,'Verification is unavailable') && !str_contains($html,'data-sitekey='),'missing keys disable verification widget on '.$action);
        $fields=['password'=>$password,'email'=>($action==='login'?'author':'newcomer').'@example.test','name'=>'Newcomer'];
        $before=extraHits('account:127.0.0.1');
        $client->request('',['action'=>$action]+$fields,403);
        check(extraHits('account:127.0.0.1')===$before,'CSRF rejection precedes account processing');
        $client->action($action,$fields,503);
        $client->request('?p=settings',null,403);
    }
    check(extraHits('login-email:author@example.test')===0,'unavailable challenge precedes authentication');
    check(value('SELECT count(*) FROM users')===5 && !value('SELECT count(*) FROM registration_requests'),'unavailable challenge creates no member or request');
    echo "PASS unavailable challenge and unauthenticated CSRF\n";
}

function extraRateLimits(string $base,#[SensitiveParameter] string $password): void {
    query('DELETE FROM limits');
    $key='login-email:reader@example.test';
    extraQuota($key,11);
    extraLogin($base,'READER',$password);
    check(extraHits($key)===12,'case-normalized login permitted at threshold');
    $visitor=new TestClient($base);
    $visitor->request('?p=login');
    $visitor->action('login',['email'=>'reader@example.test','password'=>$password],429);
    $visitor->request('?p=settings',null,403);
    check(extraHits($key)===13,'second session shares same account quota');
    extraLogin($base,'author',$password);
    extraQuota($key,13,-1);
    extraLogin($base,'reader',$password);
    check(extraHits($key)===1,'expired limit restarts at one');
    extraQuota('signup:127.0.0.1',6);
    $visitor->action('register',['name'=>'Newcomer','email'=>'newcomer@example.test','password'=>$password],429);
    check(!value('SELECT count(*) FROM registration_requests') && value('SELECT count(*) FROM users')===5,'signup rate limit prevents pending and live accounts');
    extraQuota('account:127.0.0.1',20);
    $visitor->action('login',['email'=>'reader@example.test','password'=>$password],429);
    check(extraHits($key)===1,'IP quota enforced before per-account quota');
    $visitor->request('?p=settings',null,403);
    query('DELETE FROM limits');
    echo "PASS per-address, registration, IP and expiry limits\n";
}

function extraSessions(string $base,#[SensitiveParameter] string $password): void {
    $first=extraLogin($base,'visitor',$password);
    $other=extraLogin($base,'visitor',$password);
    check($first->cookie!==$other->cookie && $first->csrf!==$other->csrf,'independent browser sessions');
    $first->request('',['csrf'=>$other->csrf,'action'=>'logout'],403);
    $first->request('?p=settings');
    $stale=clone $first;
    $first->action('logout');
    $first->request('?p=login');
    check($stale->cookie!==$first->cookie && $stale->csrf!==$first->csrf,'logout rotates cookie and form token');
    $expired=['csrf'=>$stale->csrf,'action'=>'profile','bio'=>'Discard this change'];
    $stale->request('',$expired,403);
    $stale->request('?p=settings',null,403);
    $first->request('?p=settings',null,403);
    $other->request('?p=settings');
    $first->action('login',['email'=>'visitor@example.test','password'=>$password]);
    $first->request('?p=settings');
    $first->request('',$expired,403);
    $first->request('?p=settings');
    $other->action('password',['current'=>$password,'password'=>bin2hex(random_bytes(20))]);
    $first->action('profile',['bio'=>'Discard this change'],403);
    $first->request('?p=settings',null,403);
    $other->request('?p=settings',null,403);
    check(value('SELECT version FROM users WHERE id=5')===2 && value('SELECT bio FROM users WHERE id=5')==='','password rotation revokes older sessions without profile changes');
    echo "PASS logout, cross-session CSRF and account-wide session invalidation\n";
}

function extraPreview(TestClient $client,string $context,string $text): string {
    $json=$client->action('editor-preview',['context'=>$context,'body'=>$text],200);
    $headers=strtolower($client->headers);
    check(str_contains($headers,'application/json') && str_contains($headers,'private, no-store'),'preview response privacy');
    $html=json_decode($json,true,flags:JSON_THROW_ON_ERROR)['html'];
    foreach (['<strong>Sample</strong> &lt;label&gt;','Manual &lt;copy&gt;','?a=1&amp;b=2','rel="ugc nofollow noreferrer"','<pre><code>&lt;em&gt;inline&lt;/em&gt;</code></pre>'] as $part)
        check(str_contains($html,$part),'escaped '.$context.' preview '.$part);
    check(!str_contains($html,'<label>') && !str_contains($html,'<copy>') && !str_contains($html,'<em>inline'),'literal HTML remains text');
    return $html;
}

function extraListings(TestClient $reader,bool $visible): void {
    foreach (['activity','saved','following','search&q=IndigoReply','alerts'] as $page)
        check(str_contains($reader->request('?p='.$page),'Copper ledger sample')===$visible,'visibility follows current access on '.$page);
}

function extraDiscussion(string $base,#[SensitiveParameter] string $password): void {
    $guest=new TestClient($base);
    $guest->request('?p=login');
    $owner=extraLogin($base,'owner',$password);
    $author=extraLogin($base,'author',$password);
    $reader=extraLogin($base,'reader',$password);
    $mod=extraLogin($base,'moderator',$password);
    foreach ([$reader,$mod] as $client) {
        foreach (['guard','menus','page-editor','storage'] as $page) $client->request('?p='.$page,null,403);
        $client->action('account',['id'=>3,'role'=>'moderator'],403);
    }
    check(value('SELECT role FROM users WHERE id=3')==='member','unauthorized role changes rejected');

    $body="> **Sample** <label>\n\n[Manual <copy>](https://example.test/guide?a=1&b=2)\n\n```\n<em>inline</em>\n```";
    $guest->action('editor-preview',['context'=>'post','body'=>$body],403);
    $author->request('',['csrf'=>$reader->csrf,'action'=>'editor-preview','context'=>'message','body'=>$body],403);
    $preview=extraPreview($author,'post',$body);
    $private=extraPreview($author,'message',$body);
    check(!value('SELECT count(*) FROM posts') && !value('SELECT count(*) FROM messages'),'previews never create content');

    extraQuota('publish:2',14);
    $author->action('create',['board'=>1,'title'=>'Copper ledger sample','body'=>$body]);
    $tid=value('SELECT id FROM topics');
    $topic='?p=topic&id='.$tid;
    check(str_contains($guest->request($topic),$preview),'published topic uses the exact preview');
    $mail=['recipient'=>3,'title'=>'Sample notes','body'=>$body];
    $author->action('send',$mail,429);
    check(!value('SELECT count(*) FROM threads') && !value('SELECT count(*) FROM messages'),'public and private posts share publish quota');
    extraQuota('security:2',10);
    $author->action('password',['current'=>$password,'password'=>bin2hex(random_bytes(20))],429);
    check(value('SELECT version FROM users WHERE id=2')===1 && password_verify($password,value('SELECT password FROM users WHERE id=2')),'throttled password change leaves account unchanged');
    extraQuota('write:2',70);
    $author->action('editor-preview',['body'=>$body],429);
    $author->request('?p=settings');
    query('DELETE FROM limits');
    $author->action('send',$mail);
    $conversation='?p=inbox&id='.value('SELECT id FROM threads');
    check(str_contains($reader->request($conversation),$private),'only participants see formatted message');
    foreach ([$mod,$owner] as $client) {
        $client->request($conversation,null,404);
        $client->action('send',['id'=>1,'body'=>'Ineligible reply'],404);
    }
    check(value('SELECT count(*) FROM messages')===1,'staff cannot join an unrelated conversation');
    echo "PASS member quotas, safe previews, post rendering and private message boundaries\n";

    $reader->action('bookmark',['id'=>$tid]);
    $reader->action('follow',['id'=>$tid]);
    $author->action('reply',['id'=>$tid,'body'=>'IndigoReply has a printable note.']);
    $pid=value('SELECT max(id) FROM posts');
    $file='?p=file&id='.putFile($pid,'note.txt','Sample text');
    $jump='?p=jump&id='.$pid;
    $reader->action('report',['id'=>$pid,'reason'=>'Review the printable note']);
    check(str_contains($mod->request('?p=reports'),'Review the printable note'),'visible report in staff queue');
    check($guest->request($file,null,206,'0-3')==='Samp','visible reply supports partial download');
    $guest->request($jump,null,303);
    extraListings($reader,true);
    $mod->action('moderate',['id'=>$pid]);
    foreach ([$guest,$reader,$author] as $client) {
        check(!str_contains($client->request($topic),'IndigoReply'),'hidden reply absent for regular users');
        $client->request($file,null,404,'0-3');
        $client->request($jump,null,404);
    }
    foreach (['alerts','search&q=IndigoReply'] as $page)
        check(!str_contains($reader->request('?p='.$page),'Copper ledger sample'),'hidden reply omitted from '.$page);
    $reader->action('like',['id'=>$pid],404);
    $mod->action('moderate',['id'=>$pid]);
    extraListings($reader,true);
    $mod->action('hidden',['id'=>$tid]);
    extraListings($reader,false);
    $reader->request($topic,null,404);
    $reader->request($file,null,404);
    $reader->action('reply',['id'=>$tid,'body'=>'Should not appear'],404);
    check(str_contains($mod->request($topic),'IndigoReply'),'staff can review hidden topics within their scope');
    $mod->action('hidden',['id'=>$tid]);
    echo "PASS hidden replies, topic listings, notifications and partial download privacy\n";

    $mod->action('move',['id'=>$tid,'board'=>3],404);
    $owner->action('move',['id'=>$tid,'board'=>3]);
    check(str_contains($reader->request($topic),'IndigoReply') && $reader->request($file)==='Sample text','team membership grants access through private category');
    extraListings($reader,true);
    check(!str_contains($mod->request('?p=reports'),'Review the printable note') && str_contains($owner->request('?p=reports'),'Review the printable note'),'reports respect new board audience');
    query('DELETE FROM membership WHERE user=3 AND team=1');
    foreach ([$guest,$author,$mod,$reader] as $client) {
        $client->request('?p=board&id=3',null,404);
        $client->request($topic,null,404);
        $client->request($jump,null,404);
        $client->request($file,null,404,'0-3');
        check(!str_contains($client->request(),'Corner studio'),'private child absent from home');
    }
    extraListings($reader,false);
    $author->action('edit',['id'=>$pid,'body'=>'Should not change'],404);
    $mod->action('moderate',['id'=>$pid],404);
    $reader->action('like',['id'=>$pid],404);
    check(value('SELECT count(*) FROM posts')===2 && !value('SELECT count(*) FROM reactions'),'denied actions leave content intact');
    check(str_contains($owner->request($topic),'IndigoReply') && $owner->request($file)==='Sample text','owner retains access');
    $owner->action('account',['id'=>4,'role'=>'member']);
    $mod->request('?p=reports',null,403);
    $mod->request('?p=settings',null,403);
    $mod->action('moderate',['id'=>$pid],403);
    check(value('SELECT hidden FROM posts WHERE id=?',[$pid])===0,'demotion invalidates staff session');
    echo "PASS private move, inherited permissions, membership revocation and staff demotion\n";
}

umask(0077);
$dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-security-'.bin2hex(random_bytes(10));
ensure(mkdir($dir,0700),'Cannot create isolated fixture.');
try {
    ensure(mkdir($dir.'/private',0700),'Cannot create private data directory.');
    foreach (['CX_HTTPS','CX_UPLOADS','CX_SCREENSHOTS','CX_DOWNLOADS','CX_ATTACHMENT_DIR','CX_MAIL_FROM','CX_IMPORT_ACTIVATION',
        'CX_CHALLENGE_SITE_KEY','CX_CHALLENGE_SECRET','CX_CHALLENGE_HOSTNAME','CX_CHALLENGE_SEND_IP','CX_PASSWORD','PHP_CLI_SERVER_WORKERS'] as $k)
        putenv($k);
    putenv('CX_LOCAL_ONLY=1');
    putenv('CX_DATA='.$dir.'/private');
    ensure(dataDir()===$dir.'/private','Refusing to run outside fixture.');
    $db=connect(true);
    configure('title','Test workshop');
    configure('registration','open');
    configure('activation','review');
    $pass=bin2hex(random_bytes(20));
    $hash=passwordFor($pass);
    foreach (['owner'=>'admin','author'=>'member','reader'=>'member','moderator'=>'moderator','visitor'=>'member'] as $name=>$role)
        add('users',['name'=>$name,'email'=>$name.'@example.test','password'=>$hash,'role'=>$role,'joined'=>1]);
    add('boards',['name'=>'Public workshop','access'=>'public']);
    add('boards',['name'=>'Team','access'=>'groups','kind'=>'category']);
    add('boards',['name'=>'Corner studio','access'=>'public','parent'=>2]);
    add('teams',['name'=>'Studio']);
    add('grants',['team'=>1,'board'=>2]);
    add('membership',['user'=>3,'team'=>1]);

    // Missing keys force local refusal. No request to a verification service can occur.
    putenv('CX_CAPTCHA_MODE=turnstile');
    putenv('CX_CHALLENGE_LOGIN=1');
    withServer($dir,static fn(string $base)=>extraChallenge($base,$pass));
    putenv('CX_CAPTCHA_MODE=off');
    putenv('CX_CHALLENGE_LOGIN');
    withServer($dir,static function(string $base) use($pass) {
        extraRateLimits($base,$pass);
        extraSessions($base,$pass);
        extraDiscussion($base,$pass);
    });
    verifyDatabase();
    echo "PASS $checks checks, including HTTP results and clean server logs. Database integrity verified.\n";
} finally {
    $db=null;
    clearTestDir($dir);
}
