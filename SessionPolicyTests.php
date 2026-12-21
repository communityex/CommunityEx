<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function sessionPolicyTests(): void {
    global $db;
    $old=$db??null;
    $site=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-policy-'.bin2hex(random_bytes(10));
    ensure(mkdir($site,0700) && mkdir($site.'/private',0700),'Cannot initialize the session test site.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_DB_DRIVER'=>'sqlite','CX_SECURITY_PROFILE'=>'standard',
              'CX_HTTPS'=>null,'CX_LOCAL_ONLY'=>null,'CX_LOCAL_COOKIE'=>null,'CX_SESSION_SCOPE'=>null,
              'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null,'CX_AUDIT_KEY'=>bin2hex(random_bytes(32)),
              'CX_UPLOADS'=>null,'CX_DOWNLOADS'=>null,'CX_SCREENSHOTS'=>null,'CX_ATTACHMENT_DIR'=>null] as $key=>$val) {
        $restore[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        $db=connect(true);
        configure('title','Session policy fixture');
        $password=bin2hex(random_bytes(16));
        add('users',['name'=>'Reader','email'=>'reader@example.test','password'=>passwordFor($password),'joined'=>1]);
        add('users',['name'=>'Writer','joined'=>1]);
        foreach (['Discussion','Empty thread','Other participants'] as $title) {
            $thread=add('threads',['title'=>$title,'updated'=>100]);
            add('participants',['thread'=>$thread,'user'=>2]);
            if ($thread!==3) add('participants',['thread'=>$thread,'user'=>1]);
        }
        for ($n=1;$n<=PAGE+1;$n++)
            add('messages',['thread'=>1,'author'=>2,'created'=>100,'body'=>$n===PAGE+1?'Final row':'Earlier row']);
        // All threads share a timestamp. The inaccessible thread between
        // these rows and the first two must never occupy a pagination slot.
        for ($n=1;$n<PAGE;$n++) {
            $thread=add('threads',['title'=>'Mail '.$n,'updated'=>100]);
            add('participants',['thread'=>$thread,'user'=>1]);
            add('messages',['thread'=>$thread,'author'=>2,'created'=>100,'body'=>'Original']);
            add('messages',['thread'=>$thread,'author'=>1,'created'=>100,'body'=>'Mine']);
        }
        // Count every receipt write, including updates that simply repeat seen=1.
        $db->exec('CREATE TABLE receipt_writes(thread INTEGER,reader INTEGER);
            CREATE TRIGGER record_seen AFTER UPDATE OF seen ON participants BEGIN
              INSERT INTO receipt_writes VALUES(NEW.thread,NEW.user);
            END;');

        // Emulate server-side HTTPS and conflicting php.ini defaults in the
        // disposable loopback router. No test headers are handled by the app.
        $router=$site.'/router.php';
        $bootstrap=<<<'PHP'
        <?php
        ini_set('session.cookie_lifetime','86400');
        ini_set('session.cookie_domain','.example.test');
        ini_set('session.cookie_path','/old/');
        ini_set('session.use_cookies','0');
        $_SERVER['SCRIPT_NAME']='/index.php';
        $mode=$_GET['fixture']??'';
        if ($mode!=='') $_SERVER['HTTP_HOST']='forum.example.test';
        if ($mode==='plain') $_SERVER['HTTP_X_FORWARDED_PROTO']='https';
        if ($mode==='local') putenv('CX_LOCAL_ONLY=1');
        if ($mode==='local' || $mode==='https') $_SERVER['HTTPS']='on';
        if ($mode==='nested') {
            putenv('CX_HTTPS=1');
            putenv('CX_SESSION_SCOPE=SessionTest');
            $_SERVER['SCRIPT_NAME']='/talk/index.php';
            $_SERVER['REQUEST_URI']='/talk'.$_SERVER['REQUEST_URI'];
        }
        PHP;
        ensure(file_put_contents($router,$bootstrap."\nrequire ".var_export(__DIR__.'/Forum.php',true).";\n"),'Cannot prepare test router.');
        withServer($site,static function(string $base) use($password,$site): void {
            $sessions=static fn()=>glob($site.'/private/sessions/sess_*')?:[];
            foreach (['plain'=>'HTTPS is required','local'=>'This installation is local only'] as $mode=>$message) {
                $client=new TestClient($base);
                $body=$client->request('?p=login&fixture='.$mode,null,403);
                check(str_contains($body,$message) && !preg_match('/^Set-Cookie:/mi',$client->headers)
                    && !$sessions(),'denied requests create neither session files nor cookies');
            }
            foreach (['https'=>['__Host-communityex','/'],'nested'=>['__Secure-SessionTest','/talk/']] as $mode=>[$name,$path]) {
                $client=new TestClient($base);
                $client->request('?p=login&fixture='.$mode);
                check(str_starts_with($client->cookie,$name.'=') && preg_match('/^Set-Cookie: ([^\r\n]+)/mi',$client->headers,$match),
                    'HTTPS issues a scoped session cookie even with cookies off in the inherited settings');
                $parts=explode('; ',strtolower($match[1]));
                check(!array_diff(['secure','httponly','samesite=lax','path='.$path],$parts)
                    && !preg_match('/;\s*(domain|expires|max-age)=/i',$match[1]),'host-only session cookie uses safe lifetime, flags and path');
            }

            $reader=new TestClient($base);
            $reader->request('?p=login');
            check(str_starts_with($reader->cookie,'communityex=') && $sessions(),'local development on loopback still starts a session');
            $reader->action('login',['email'=>'reader@example.test','password'=>$password]);
            $inbox=$reader->request('?p=inbox');
            $older=$reader->request('?p=inbox&page=2');
            check(substr_count($inbox,'<li class="mail-thread')===PAGE && str_contains($inbox,'>Empty thread</a>') &&
                !str_contains($inbox,'>Discussion</a>') && !str_contains($inbox.$older,'Other participants'),
                'thread list filters membership before paging and preserves empty conversations');
            check(substr_count($inbox,'>Writer<')===PAGE-1 && substr_count($older,'<li class="mail-thread')===1 &&
                str_contains($older,'>Discussion</a>') && str_contains($older,'id=1&amp;from=2&amp;page=2'),
                'latest other author, message count and page links belong to the selected threads');
            $reader->request('?p=inbox&id=3',null,404);
            $reader->request('?p=inbox&id=2&page=900');
            $first=$reader->request('?p=inbox&id=1');
            check(str_contains($first,'Earlier row') && !str_contains($first,'Final row'),'lookahead row is withheld');
            $last='?p=inbox&id=1&page=2';
            $head=curl_init($base.'/'.$last);
            curl_setopt_array($head,[CURLOPT_NOBODY=>true,CURLOPT_COOKIE=>$reader->cookie,CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false]);
            check(curl_exec($head)==='' && curl_getinfo($head,CURLINFO_RESPONSE_CODE)===200,'authenticated HEAD reaches the final page');
            check(!value('SELECT COUNT(*) FROM receipt_writes'),'HEAD, empty results, nonparticipants and partial pages never mark a conversation read');
            check(str_contains($reader->request($last),'Final row'),'member sees the last message');
            $reader->request($last);
            $reader->request('?p=inbox&id=1&page=900');
            check(value('SELECT COUNT(*) FROM receipt_writes')===1 && value('SELECT seen FROM participants WHERE thread=1 AND user=1')===1
                && value('SELECT SUM(seen) FROM participants')===1,'repeat visits and stale bookmarks write once for the current participant');
        },$router);
        echo "Early HTTPS checks, session cookie scoping and private read receipts passed.\n";
    } finally {
        $db=$old;
        foreach ($restore as $key=>$val) putenv($val===false?$key:$key.'='.$val);
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    sessionPolicyTests();
    echo "PASS $checks assertions.\n";
}
