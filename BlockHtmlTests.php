<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/Blocks.php';

function blockHtmlTests(string $dir): void {
    global $db;
    $rich='<p>Grüße &amp; café<br><strong>News</strong></p><hr><ul><li><a href="https://example.org/help?a=1&b=2">Help</a></li></ul>';
    $clean='<p>Grüße &amp; café<br><strong>News</strong></p><hr><ul><li><a href="https://example.org/help?a=1&amp;b=2" rel="nofollow noopener noreferrer">Help</a></li></ul>';
    check(BlockHtml::render($rich)===$clean,'preserved Unicode and escaped approved links');
    check(BlockHtml::render('<p>&lt;strong&gt; &copy; &amp;</p>')==='<p>&lt;strong&gt; © &amp;</p>','entities remain text');
    check(BlockHtml::render('<blockquote><p><i>Good</i></p></blockquote>')==='<blockquote><p><i>Good</i></p></blockquote>',
        'nested inert formatting');
    foreach ([
        '','<hr>','<p>Missing end','<script></script>content','<style></style>text','<form>example</form>',
        '<iframe>embedded</iframe>','<img src="https://example.org/test.png"/>example','<svg>vector</svg>',
        '<p style="color:red">Styled</p>','<b class="test">Formatted</b>','<div id="duplicate">text</div>',
        '<a href="http://example.org">Plain HTTP</a>','<a href="//example.org">Relative host</a>',
        '<a href="https://user@example.org">Credentials</a>','<a href="https://example.org" target="_blank">Extra</a>',
        '<a href="https://example.org"><a href="https://example.org">Nested</a></a>',
        '<p><div>Invalid structure</div></p>','<ul>missing item</ul>','<li>Missing list</li>',
        '<!--comment-->Text','<!DOCTYPE html>text','<?xml version="1.0"?>text','<b xmlns="urn:test">Text</b>',
        str_repeat('<b>',17).'Text'.str_repeat('</b>',17),str_repeat('x',4001)
    ] as $n=>$rejected) check(BlockHtml::render($rejected)===null,'reject unsupported HTML fixture '.($n+1));

    $saved=$db??null;
    $site=$dir.'/block-html-'.bin2hex(random_bytes(8));
    ensure(mkdir($site.'/private',0700,true),'Cannot create test fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off',
        'CX_SECURITY_PROFILE'=>'standard','CX_CHALLENGE_LOGIN'=>null,'CX_AUDIT_KEY'=>null] as $key=>$val) {
        $restore[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $password=bin2hex(random_bytes(18));
        add('users',['name'=>'Owner','role'=>'admin','joined'=>1,'email'=>'owner@example.test','password'=>passwordFor($password)]);
        add('boards',['name'=>'Open','access'=>'public']);
        withServer($site,static function(string $origin) use($password,$rich,$clean) {
            $owner=new TestClient($origin);
            $guest=new TestClient($origin);
            $owner->request('?p=login');
            $owner->action('login',['email'=>'owner@example.test','password'=>$password]);
            $page=$owner->request('?p=blocks&add=text');
            check(str_contains($page,'name="format"') && str_contains($page,'Safe HTML'),'format selector in editor');
            $input=['id'=>0,'kind'=>'text','format'=>'html','body'=>$rich,'title'=>'Guides & notes','audience'=>'members',
                'placement'=>'home','position'=>1,'enabled'=>'on'];
            $save=static function(array $extra=[],int $status=303) use ($owner,$input) {
                $owner->action('block-save',$extra+$input+['revision'=>setting('sidebar_revision','1')],$status);
            };
            $guest->request();
            $guest->action('block-save',$input+['revision'=>'1'],403);
            $save(['format'=>'other'],422);
            $save(['body'=>'<p class="other">Example</p>'],422);
            check(setting('sidebar_blocks')==='','invalid block leaves sidebar untouched');
            $save();
            check(str_contains($owner->request(),$clean) && !str_contains($guest->request(),'Guides &amp; notes'),
                'HTML obeys member-only audience');
            $page=$owner->request('?p=blocks&id=5');
            check(str_contains($page,$clean) && str_contains($page,'&lt;strong&gt;News&lt;/strong&gt;'),
                'preview uses the same safe rendering and editor escapes raw input');
            $save(['id'=>5,'format'=>'text','body'=>'<strong>Literal</strong>','audience'=>'everyone']);
            check(str_contains($guest->request(),'&lt;strong&gt;Literal&lt;/strong&gt;'),'switching to text preserves literal HTML');
            $save(['id'=>5,'audience'=>'everyone']);
            check(str_contains($guest->request(),$clean),'public HTML renders after explicit selection');
            $items=blockLayout();
            $items[0]['body']='<form>Invalid saved content</form>';
            configure('sidebar_blocks',json_encode($items,JSON_THROW_ON_ERROR));
            check(blockLayout()===null && blockTextBody($items[0])==='','stored markup always rechecked');
        });
        verifyDatabase();
    } finally {
        $db=$saved;
        foreach ($restore as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-block-html-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create a temporary fixture.');
    try {
        blockHtmlTests($dir);
        echo "PASS $checks safe HTML assertions.\n";
    } finally {clearTestDir($dir);}
}
