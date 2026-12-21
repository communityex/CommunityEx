<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

require_once __DIR__.'/ReadableUrls.php';
function friendlyUrlTests(string $dir): void {
    global $db;
    $old=$db??null;
    $vars=[];
    foreach (['CX_DATA','CX_PASSWORD','CX_LOCAL_ONLY','CX_HTTPS','CX_CHALLENGE_LOGIN','CX_CAPTCHA_MODE'] as $key) {
        $vars[$key]=getenv($key);
        putenv($key);
    }
    $password=bin2hex(random_bytes(24));
    putenv('CX_DATA='.$dir.'/friendly');
    putenv('CX_PASSWORD='.$password);
    putenv('CX_LOCAL_ONLY=1');
    putenv('CX_CAPTCHA_MODE=off');
    try {
        child(['install','admin@example.test','Site owner','Pretty links']);
        $db=connect();
        $user=add('users',['name'=>'Sample reader','email'=>'reader@example.test','joined'=>1,'password'=>passwordFor($password)]);
        $public=add('boards',['name'=>'Open board','access'=>'public']);
        $staff=add('boards',['name'=>'Review board','access'=>'admin']);
        $topic=add('topics',['title'=>'Headings & anchors','board'=>$public,'author'=>$user,'created'=>1,'updated'=>1]);
        add('site_pages',['title'=>'Getting started','slug'=>'getting-started','body'=>'Page content','access'=>'public','state'=>'published','updated'=>1]);
        $thread=add('threads',['title'=>'A conversation','updated'=>1]);
        foreach ([1,$user] as $participant) add('participants',['thread'=>$thread,'user'=>$participant]);
        for ($n=1;$n<=PAGE;$n++) {
            $text=$n===1?'Example <a href="?p=topic&id=37">link</a>':'Reply number '.$n;
            add('posts',['topic'=>$topic,'author'=>$user,'body'=>$text,'created'=>$n]);
            add('messages',['thread'=>$thread,'author'=>$user,'body'=>'Message '.$n,'created'=>$n]);
        }
        $hidden=add('topics',['title'=>'Restricted topic','board'=>$staff,'created'=>1,'updated'=>1]);
        add('posts',['topic'=>$hidden,'body'=>'Restricted post','created'=>1]);
        $router=__DIR__.'/router.php';
        withServer($dir,function(string $base) use($password,$topic,$staff,$hidden,$thread,$user) {
            $guest=new TestClient($base);
            $owner=new TestClient($base);
            check(str_contains($guest->request(),'href="?p=board&amp;id=1"'),'legacy output unchanged by default');
            $guest->request('topic/1/',null,404);
            $owner->request('?p=login');
            $owner->action('login',['email'=>'admin@example.test','password'=>$password]);
            $probe=$owner->request('forums/');
            check(str_contains($owner->headers,'X-CommunityEx-Routing: ready') && str_contains($probe,'Friendly URL check passed.'),'probe before activation');
            check(str_contains($probe,'href="/?p=board&amp;id=1"'),'probe links retain query routing');
            configure('friendly_urls','1');
            check(str_contains($guest->request(),'href="/forum/1-open-board/"'),'homepage links to friendly board');
            check(str_contains($guest->request('forum/1/'),'href="/topic/1-headings-anchors/"'),'board links to topic');
            $topicHtml=$guest->request('topic/1/');
            foreach (['topic/1-headings-anchors/','topic/1-old-title/','?p=topic&id=1'] as $url)
                check(str_contains($guest->request($url),'Headings &amp; anchors'),'current, older and query addresses retain topic identity');
            $guest->request('topic/'.$hidden.'-hidden-name/',null,404);
            $guest->request('forum/'.$staff.'-private-name/',null,404);
            check(ReadableUrls::slug('Grüße · Café, città, año, pão!')==='grusse-cafe-citta-ano-pao','accented Latin titles');
            check(str_contains($topicHtml,'Headings &amp; anchors') && str_contains($topicHtml,'?p=topic&amp;id=37') &&
                !str_contains($topicHtml,'/topic/37/'),'heading and post example unchanged');
            check(str_contains($topicHtml,'href="#main"') && str_contains($topicHtml,'href="/theme.css?') &&
                str_contains($topicHtml,'src="/app.js?') && !str_contains($topicHtml,'src="/editor.js?'),'guest anchors and reading assets');
            check(str_contains($guest->request('index.php?p=topic&id=1'),'href="/post/1/"'),'old index.php links work');
            check(str_contains($guest->request('?p=topic&id=1'),'href="/post/1/"'),'old query links work');
            check(str_contains($guest->request('pages/getting-started/'),'Page content'),'page slug');
            check(str_contains($guest->request('members/'.$user.'/'),'Sample reader'),'member profile');
            check(str_contains($guest->request('search/?q=Headings%20%26'),'Headings &amp; anchors'),'encoded search term');
            $guest->request('events/');
            $guest->request('theme.css?v=6');
            $guest->request('forum/'.$staff.'/',null,404);
            $guest->request('topic/'.$hidden.'/',null,404);
            $guest->request('inbox/1/',null,403);
            $guest->request('topic/1/?p=admin',null,400);
            $guest->request('topic/1/?id=2',null,400);
            $guest->request('topic/1/page/2/?page=1',null,400);
            foreach (['unknown/','forum/','forum/0/','topic/1/page/0/','topic/1/extra/','pages/bad.slug/','admin/','schema.sql'] as $bad)
                $guest->request($bad,null,404);
            $member=new TestClient($base);
            $member->request('?p=login');
            $member->action('login',['email'=>'reader@example.test','password'=>$password,'reply'=>$topic]);
            check(str_contains($member->headers,'Location: /topic/1-headings-anchors/#reply'),'sign-in retains reply anchor');
            check(str_contains($member->request('topic/1/'),'action="/"'),'posts submit at root');
            $member->action('reply',['id'=>$topic,'body'=>'New reply at the end']);
            $postId=(int)value('SELECT max(id) FROM posts');
            $target='Location: /topic/1-headings-anchors/page/2/#post-'.$postId;
            check(str_contains($member->headers,$target),'reply jumps to last page and anchor');
            $last=$member->request('topic/1/page/2/');
            check(str_contains($last,'New reply at the end') && str_contains($last,'href="/topic/1-headings-anchors/" rel="prev"') &&
                str_contains($last,'action="/" method="get" class="pagejump"'),'numbered pagination and page chooser');
            $member->request('post/'.$postId.'/',null,303);
            check(str_contains($member->headers,$target),'stable post alias resolves to the correct page');
            $member->action('send',['id'=>$thread,'body'=>'Last message in conversation']);
            check(str_contains($member->headers,'Location: /inbox/1/page/2/#message-21'),'message redirects to last page');
            check(str_contains($member->request('inbox/1/page/2/?from=3'),'Last message in conversation'),'conversation page and return filter');
            $owner->request('?p=admin');
        },$router);
        // Model an internal web server rewrite at a non-root mount. SCRIPT_NAME
        // names the entry point, while REQUEST_URI retains the original path.
        $mount=$dir.'/subfolder-router.php';
        file_put_contents($mount,"<?php \$_SERVER['SCRIPT_NAME']='/community/index.php'; unset(\$_SERVER['PATH_INFO']); require ".var_export(__DIR__.'/public/index.php',true).";\n");
        withServer($dir,function(string $base) use($password) {
            $reader=new TestClient($base.'/community');
            $reader->request('?p=login');
            $reader->action('login',['email'=>'reader@example.test','password'=>$password]);
            $html=$reader->request('topic/1/');
            foreach (['href="/community/"','action="/community/"','src="/community/app.js?','src="/community/editor.js?','href="/community/topic/1-headings-anchors/page/2/"',
                'href="/community/?p=edit&amp;id=1"','href="/community/members/2/"'] as $attr) {
                check(str_contains($html,$attr),'subfolder '.$attr);
            }
            $reader->action('reply',['id'=>1,'body'=>'Subfolder response']);
            check(str_contains($reader->headers,'Location: /community/topic/1-headings-anchors/page/2/#post-'),'subfolder redirect');
            (new TestClient($base))->request('topic/1/',null,404);
            configure('friendly_urls','0');
            $reader->request('topic/1/',null,404);
            check(str_contains($reader->request('?p=topic&id=1'),'href="?p=jump&amp;id=1"'),'disabling returns to ordinary links');
        },$mount);
        echo "Friendly link and mount checks passed.\n";
    } finally {
        $db=$old;
        foreach ($vars as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-urls-'.bin2hex(random_bytes(12));
    ensure(mkdir($dir,0700),'Cannot create test directory.');
    try {
        friendlyUrlTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
