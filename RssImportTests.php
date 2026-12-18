<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/RssImport.php';

function rssImportTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/rss-import';
    ensure(mkdir($site.'/data',0700,true),'Cannot create RSS test site.');
    $env=[];
    foreach (['CX_DATA'=>$site.'/data','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_SECURITY_PROFILE'=>null,
        'CX_AUDIT_KEY'=>null,'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null] as $key=>$val) {
        $env[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $pass=bin2hex(random_bytes(20));
        $hash=passwordFor($pass);
        foreach (['owner'=>'admin','reader'=>'member','helper'=>'moderator'] as $name=>$role)
            add('users',['name'=>$name,'email'=>$name.'@example.test','role'=>$role,'password'=>$hash,'joined'=>1]);
        add('boards',['name'=>'Open','access'=>'public']);
        add('boards',['name'=>'Private parent','kind'=>'category','access'=>'admin']);
        add('boards',['name'=>'Workshop','parent'=>2,'access'=>'public']);
        add('boards',['name'=>'Redirect','kind'=>'redirect','access'=>'public']);
        add('board_follows',['board'=>1,'user'=>2]);
        $xml=<<<'RSS'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><title>Dispatch</title>
<item><guid>one</guid><title>Paper &amp; ink</title><author>external@example.test</author>
<description><![CDATA[<p><strong>Fold</strong> café and <em>print</em>.</p><ul><li>Cut</li><li>Press</li></ul>
<script>discardScript</script><iframe>discardFrame</iframe><img src="https://images.example.test/x" alt="drop">
<a href="https://docs.example.test/guide" onclick="discardAttr">Guide</a>
<a href="http://unsafe.example.test">Unlinked</a><a href="https://docs.example.test/path?key=discardQuery">Public words</a>
<a href="javascript:discardScheme">No action</a> reader@example.test https://urls.example.test/hidden]]></description></item>
<item><guid>one</guid><title>Same identity</title></item>
<item><title>Weaving</title><content:encoded><![CDATA[<p>Weave a ribbon.</p>]]></content:encoded></item>
<item><title>Weaving</title><description>Weave a ribbon.</description></item>
<item><title>Tools</title></item></channel></rss>
RSS;
        $rows=rssParse($xml);
        check(count($rows)===5 && $rows[4]['body']==='Tools','title-only feed entries');
        $body=$rows[0]['body'];
        foreach (['**Fold**','café','*print*',"- Cut\n- Press",'[Guide](https://docs.example.test/guide)','Unlinked'] as $part)
            check(str_contains($body,$part),'safe formatting retained '.$part);
        check(!preg_match('~discard|@|images\.|urls\.|unsafe\.|<|>|javascript:~i',$body),'untrusted attributes, addresses and resources omitted');
        check(rssParse($xml)===$rows,'link conversion is deterministic for duplicate detection');
        foreach (['http://docs.example.test/','https://name@docs.example.test/','https://docs.example.test/?secret=1',
            'https://docs.example.test/#fragment','https://127.0.0.1/','https://internal.local/','https://docs.example.test:8080/'] as $url)
            check(!rssSafeLink($url),'link requires a simple public HTTPS destination');
        check(rssBody('<ol><li>First</li><li>Second</li></ol>')==="1. First\n1. Second",'numbered list conversion');
        check(rssBody('<a href="https://docs.example.test/"><script>discard</script>Docs</a>')==='[Docs](https://docs.example.test/)',
            'strip active content from link labels');
        check(rssBody('?p=topic&id=123')==='','no local topic embeds from an external feed');
        check(count(rssPending(1,$rows))===3,'duplicate text and source IDs suppressed');
        check(rssDestination(1)['public'] && !rssDestination(3)['public'],'parent restrictions evaluated');
        rejects(fn()=>rssDestination(4),'Choose a discussion');
        foreach (['<!DOCTYPE rss><rss/>','<!DOCTYPE rss [<!ENTITY label "sample">]><rss/>',
            '<?xml-stylesheet type="text/css" href="style.css"?><rss/>',
            '<?xml version="1.0" encoding="ISO-8859-1"?><rss/>',"\0<rss/>"] as $bad)
            rejects(fn()=>rssParse($bad),'UTF-8 RSS');
        foreach (['<rss>','<feed/>','<rss version="2.0"><channel><include xmlns="http://www.w3.org/2001/XInclude"/></channel></rss>'] as $bad)
            rejects(fn()=>rssParse($bad),'well-formed');
        rejects(fn()=>rssParse(str_repeat('a',RSS_UPLOAD_BYTES+1)),'1 MiB');
        rejects(fn()=>rssParse(str_replace('Paper &amp; ink',str_repeat('z',181),$xml)),'forum limit');
        rejects(fn()=>rssPublish(1,1,$rows),'transaction');
        rejects(fn()=>atomic(fn()=>rssPublish(1,2,$rows)),'administrator');
        query('UPDATE users SET blocked=1 WHERE id=1');
        rejects(fn()=>atomic(fn()=>rssPublish(1,1,$rows)),'administrator');
        query('UPDATE users SET blocked=0 WHERE id=1');
        putenv('CX_SECURITY_PROFILE=restricted');
        rejects(fn()=>atomic(fn()=>rssPublish(1,1,$rows)),'administrator');
        putenv('CX_SECURITY_PROFILE');
        // CLI worker needs no request globals or browser session.
        atomic(function() use ($rows) {
            check(rssPublish(1,1,$rows)===3 && rssPublish(1,1,$rows)===0,'CLI publication is idempotent');
            check(value('SELECT count(*) FROM alerts')===3 && value('SELECT count(*) FROM follows')===3,'native follow and alerts');
            check(count(rssPending(3,$rows))===3,'identity is destination-specific');
        },true);
        check(!value('SELECT 1 FROM topics') && !value('SELECT 1 FROM rss_imports'),'transaction rollback includes deduplication');
        add('limits',['bucket'=>hash('sha256','publish:1'),'hits'=>14,'expires'=>time()+300]);
        rejects(fn()=>atomic(fn()=>rssPublish(1,1,$rows)),'Too many attempts');
        check(!value('SELECT 1 FROM posts') && !value('SELECT 1 FROM rss_imports'),'batch rolled back when publishing limit reached');
        query('DELETE FROM limits');
        file_put_contents($site.'/feed.xml',$xml);
        file_put_contents($site.'/bad.xml','<!DOCTYPE rss><rss/>');
        withServer($site,function(string $base) use($site,$pass,$body) {
            $login=static function(string $name) use($base,$pass): TestClient {
                $client=new TestClient($base);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$pass]);
                $client->request();
                return $client;
            };
            $token=static function(string $html): string {
                check((bool)preg_match('/name="review" value="([0-9a-f]{48})"/',$html,$m),'session-bound review proof');
                return $m[1];
            };
            $upload=static fn(string $name='sample.rss',string $file='feed.xml')=>new CURLFile($site.'/'.$file,'application/rss+xml',$name);
            $page='?p=rss-import';
            $preview='rss-import-preview';$apply='rss-import-apply';
            $owner=$login('owner');$reader=$login('reader');$mod=$login('helper');
            foreach ([$reader,$mod] as $client) {
                $client->request($page,null,403);
                $client->action($preview,['board'=>1,'feed'=>$upload()],403);
                $client->action($apply,[],403);
            }
            $html=$owner->request($page);
            check(str_contains($html,'multipart/form-data') && str_contains($html,'name="feed"'),'local feed form available');
            $owner->request('',['action'=>$preview,'csrf'=>'invalid','board'=>1,'feed'=>$upload()],403);
            $owner->action($preview,['board'=>1,'feed'=>$upload('feed.txt')],422);
            $owner->action($preview,['board'=>1,'feed'=>$upload('bad.xml','bad.xml')],422);
            $owner->action($preview,['board'=>2,'feed'=>$upload()],403);
            $owner->action($preview,['board'=>3,'feed'=>$upload()]);
            $review=$owner->request($page);
            check(str_contains($review,'Private parent (Administrators)') && str_contains($review,'3 new · 2 duplicate'),
                'preview shows the real audience and deduplication');
            check(str_contains($review,'<strong>Fold</strong>') && str_contains($review,'<em>print</em>') &&
                str_contains($review,'<li>Press</li>') && str_contains($review,'href="https://docs.example.test/guide"') &&
                !str_contains($review,'discardScript'),'approved markup in preview');
            check(!value('SELECT 1 FROM posts') && !value('SELECT 1 FROM rss_imports'),'preview has no publication side effects');
            $confirm=['review'=>$token($review),'items[0]'=>'0','approved'=>'yes'];
            $owner->action($apply,['approved'=>'no']+$confirm,422);
            $owner->action($apply,['items[0]'=>'99']+$confirm,422);
            query("UPDATE boards SET access='public' WHERE id=2");
            $owner->action($apply,$confirm,409);
            query("UPDATE boards SET access='admin' WHERE id=2");
            $owner->action($apply,['board'=>1,'author'=>2,'body'=>'Unreviewed text','title'=>'Unreviewed title']+$confirm);
            check(value('SELECT board FROM topics')===3 && value('SELECT author FROM posts')===1 &&
                value('SELECT body FROM posts')===$body && value('SELECT title FROM topics')==='Paper & ink',
                'only reviewed content published by current administrator to reviewed board');
            $reader->request('?p=topic&id=1',null,404);
            $owner->action($apply,$confirm,409);
            $owner->action('rss-import-cancel');
            $owner->action($preview,['board'=>3,'feed'=>$upload('feed.xml')]);
            $next=$owner->request($page);
            check(str_contains($next,'2 new · 3 duplicate'),'re-import after selective publication');
            $owner->action($apply,['review'=>$token($next),'items[0]'=>'0','items[1]'=>'1','approved'=>'yes']);
            check(value('SELECT count(*) FROM topics')===3 && value('SELECT count(*) FROM posts')===3,'selective batch applied');
            check(value("SELECT count(*) FROM audit WHERE actor=1 AND event LIKE 'Imported % RSS topics into forum #3'")===2,
                'administrative log records only batch and destination');
            $owner->action($preview,['board'=>3,'feed'=>$upload()]);
            check(!str_contains($owner->request($page),'name="review"'),'completed feed has no publish control');
        });
        verifyDatabase();
        echo "RSS upload, review, formatting and transactional publishing passed.\n";
    } finally {
        $db=$old;
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-rss-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create test folder.');
    try {
        rssImportTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
