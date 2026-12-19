<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/Blocks.php';

function rawBlockTests(string $dir): void {
    global $db;
    $previous=$db??null;
    $site=$dir.'/raw-block-'.bin2hex(random_bytes(8));
    ensure(mkdir($site.'/private',0700,true),'Cannot create isolated raw-block fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CHALLENGE_LOGIN'=>null,
        'CX_CAPTCHA_MODE'=>'off','CX_SECURITY_PROFILE'=>'standard','CX_AUDIT_KEY'=>null,'CX_ADSENSE_PUBLISHER'=>null] as $k=>$v) {
        $restore[$k]=getenv($k);
        putenv($v===null?$k:$k.'='.$v);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        ensure(realpath(one('PRAGMA database_list')['file'])===realpath($site.'/private/community.sqlite'),'Wrong test database.');
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Writer'=>'member','Reader'=>'member','Helper'=>'moderator'] as $name=>$role)
            add('users',['name'=>$name,'email'=>strtolower($name).'@example.test','role'=>$role,'joined'=>1,'password'=>$hash]);
        add('boards',['name'=>'Open','access'=>'public']);
        add('boards',['name'=>'Restricted','access'=>'admin']);
        add('teams',['name'=>'Studio']);
        add('membership',['team'=>1,'user'=>2]);
        add('topics',['board'=>1,'author'=>2,'title'=>'Ordinary posts','created'=>1,'updated'=>1]);
        $literal='<section style="color:blue">Plain post</section>';
        add('posts',['topic'=>1,'author'=>2,'body'=>$literal,'created'=>1]);
        // Text fixtures only. The loopback client does not fetch linked resources.
        $source="\n  ".'<style>article { color: rebeccapurple; }</style>'."\r\n".
            '<article data-note="raw & unique">Café · <a href="https://example.invalid/guide">Details</a>'.
            '<img src="https://example.invalid/poster.png" alt="Poster"><form><button>Inactive</button></form>'.
            '<script type="application/json">{"example":true}</script></article>'."\n  ";
        withServer($site,static function(string $origin) use ($password,$source): void {
            $login=static function(string $name) use ($origin,$password): TestClient {
                $client=new TestClient($origin);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request();
                return $client;
            };
            $owner=$login('owner');
            $writer=$login('writer');
            $reader=$login('reader');
            $mod=$login('helper');
            $guest=new TestClient($origin);
            $guest->request();
            $data=['id'=>0,'kind'=>'text','title'=>'Studio "note" & artwork','body'=>$source,'format'=>'raw',
                'position'=>1,'placement'=>'home','audience'=>'members','enabled'=>'on'];
            $save=static function(array $extra=[],int $status=303) use ($owner,$data): void {
                $owner->action('block-save',$extra+$data+['revision'=>setting('sidebar_revision','1')],$status);
            };
            $toggle=static fn()=>$owner->action('block-toggle',['id'=>5,'revision'=>setting('sidebar_revision')]);
            $frame='?p=block-html&id=5&placement=home';
            $board='?p=block-html&id=5&placement=board&board=1';
            $form=$owner->request('?p=blocks&add=text');
            check(str_contains($form,'value="raw">Raw HTML') && str_contains($form,'sandboxed frame'),'administrator-only selector explains isolation');
            foreach ([$guest,$reader,$mod] as $visitor) {
                $visitor->request('?p=blocks&add=text',null,403);
                $visitor->action('block-save',$data+['revision'=>'1'],403);
                $visitor->request($frame,null,404);
            }
            $owner->request('',['action'=>'block-save','csrf'=>'expired','revision'=>'1']+$data,403);
            $save(['body'=>'  '],422);
            $save(['body'=>str_repeat('a',4001)],422);
            $save(['format'=>'html'],422);
            $save();
            $item=blockLayout()[0];
            check($item['body']===$source && $item['format']==='raw' && blockTextBody($item)==='',
                'source markup and whitespace round trip without entering the inline renderer');
            $editor=$owner->request('?p=blocks&id=5');
            check(str_contains($editor,'&lt;article data-note=') && !str_contains($editor,'<article data-note=') &&
                !str_contains($editor,'<iframe class="raw-block"'),'editor only displays escaped source');
            check(!str_contains($guest->request(),'<iframe class="raw-block"'),'guest sees no member block');
            $guest->request($frame,null,404);
            $page=$writer->request();
            check(str_contains($page,'<iframe class="raw-block"') && str_contains($page,'sandbox="" referrerpolicy="no-referrer"')
                && str_contains($page,'title="Studio &quot;note&quot; &amp; artwork"') &&
                str_contains($page,'?p=block-html&amp;id=5&amp;placement=home') && !str_contains($page,'example.invalid')
                && !str_contains($page,'<style>article') && !str_contains($page,'srcdoc='),
                'parent receives only local lazy sandbox frame with escaped title');
            check(!str_contains($writer->headers,"'unsafe-inline'"),'normal parent policy remains restrictive');
            check($writer->request($frame)===$source,'frame response preserves all original bytes');
            foreach (['Content-Type: text/html; charset=UTF-8','Content-Security-Policy: sandbox;', "default-src 'none'",
                "script-src 'none'","style-src 'unsafe-inline' https:",'img-src https:',"frame-ancestors 'self'",
                "frame-src 'none'","form-action 'none'","base-uri 'none'","connect-src 'none'",
                'Referrer-Policy: no-referrer','X-Content-Type-Options: nosniff','Cache-Control: private, no-store',
                'X-Robots-Tag: noindex, nofollow','X-Frame-Options: SAMEORIGIN'] as $expected)
                check(stripos($writer->headers,$expected)!==false,'raw frame policy '.$expected);
            check(!preg_match('/allow-(scripts|same-origin|forms|popups|top-navigation)/i',$writer->headers.$page),
                'sandbox has no capability exceptions');
            foreach ([$board,'?p=block-html&id=5','?p=block-html&id=5&placement=both','?p=block-html&id=1&placement=home',
                $frame.'&board=1','?p=block-html&id=5a&placement=home'] as $bad) $writer->request($bad,null,404);
            $topic=$writer->request('?p=topic&id=1');
            check(str_contains($topic,'&lt;section style=') && !str_contains($topic,'<section style="color:blue"') &&
                !str_contains($topic,'<iframe class="raw-block"'),'post text is escaped and topic receives no raw block');
            $toggle();
            foreach ([$owner,$writer,$reader] as $visitor) $visitor->request($frame,null,404);
            $toggle();
            $save(['id'=>5,'audience'=>'group-1','placement'=>'board']);
            foreach ([$reader,$mod,$owner,$guest] as $visitor) $visitor->request($board,null,404);
            $writer->request($frame,null,404);
            $writer->request('?p=block-html&id=5&placement=board',null,404);
            $writer->request('?p=block-html&id=5&placement=board&board=2',null,404);
            check($writer->request($board)===$source,'group membership and eligible forum permit direct frame');
            query('DELETE FROM membership WHERE team=1 AND user=2');
            $writer->request($board,null,404);
            check(!str_contains($writer->request('?p=board&id=1'),'raw-block'),'revoked group membership removes frame and blocks its URL');
            $save(['id'=>5,'audience'=>'everyone','placement'=>'both']);
            configure('friendly_urls','1');
            $nested=$guest->request('forum/1-open/');
            check(str_contains($nested,'src="/?p=block-html&amp;id=5&amp;placement=board&amp;board=1"') &&
                !str_contains($nested,'example.invalid'),'nested pages use a mount-relative frame endpoint');
            check($guest->request($frame)===$source && $guest->request($board)===$source,'both placements allow an eligible guest');
            $owner->action('block-copy',['id'=>5,'revision'=>setting('sidebar_revision')]);
            $owner->request('?p=block-html&id=6&placement=home',null,404);
            $save(['id'=>5,'format'=>'text','audience'=>'everyone','body'=>'<aside>Ordinary text</aside>']);
            $guest->request($frame,null,404);
            check(str_contains($guest->request(),'&lt;aside&gt;Ordinary text&lt;/aside&gt;'),'switching format revokes raw delivery');
            $save(['id'=>5,'audience'=>'everyone']);
            configure('maintenance','1');
            $guest->request($frame,null,503);
            configure('maintenance','0');
            $layout=setting('sidebar_blocks');
            configure('sidebar_blocks','invalid');
            $guest->request($frame,null,404);
            configure('sidebar_blocks',$layout);
        },__DIR__.'/router.php');
        putenv('CX_SECURITY_PROFILE=restricted');
        $item=blockLayout()[0];
        check(!blockVisible($item,'home',[]),'restricted mode suppresses existing raw blocks');
        $method=$_SERVER['REQUEST_METHOD']??null;
        try {
            $_SERVER['REQUEST_METHOD']='GET';
            rejects(fn()=>serveRawBlock(5),'Block unavailable.');
        } finally {
            if ($method===null) unset($_SERVER['REQUEST_METHOD']);
            else $_SERVER['REQUEST_METHOD']=$method;
        }
        verifyDatabase();
        echo "Raw block isolation, placement, audience and post rendering passed.\n";
    } finally {
        $db=$previous;
        foreach ($restore as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-raw-block-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create a temporary block fixture.');
    try {
        rawBlockTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
