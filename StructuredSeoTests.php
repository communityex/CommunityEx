<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function structuredSeoTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/discovery';
    ensure(mkdir($site.'/data',0700,true),'Cannot create discovery fixture.');
    $env=[];
    foreach (['CX_DATA'=>$site.'/data','CX_LOCAL_ONLY'=>null,'CX_HTTPS'=>'1','CX_SECURITY_PROFILE'=>null,
        'CX_AUDIT_KEY'=>null,'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null,'REMOTE_USER'=>null] as $key=>$val) {
        $env[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $pw=bin2hex(random_bytes(17));
        $author=add('users',['name'=>'Publisher','role'=>'admin','email'=>'owner@example.test','password'=>passwordFor($pw),'joined'=>1]);
        $reader=add('users',['name'=>'Reader','joined'=>1]);
        $category=add('boards',['name'=>'News & events','kind'=>'category','access'=>'public']);
        $board=add('boards',['name'=>'Releases','parent'=>$category,'access'=>'public']);
        $title='A new season </script> & more';
        $t=add('topics',['title'=>$title,'board'=>$board,'created'=>10,'updated'=>30,'author'=>$author]);
        $first=add('posts',['topic'=>$t,'body'=>'The **first** release.','created'=>10,'author'=>$author,'edited'=>15]);
        add('posts',['topic'=>$t,'body'=>'Withdrawn reply','created'=>16,'author'=>$author,'hidden'=>1]);
        add('posts',['topic'=>$t,'body'=>'Find me at member@example.test','created'=>17,'author'=>$author]);
        add('posts',['topic'=>$t,'body'=>'Wonderful news','created'=>20,'author'=>$reader]);
        for ($i=1;$i<=10;$i++) add('posts',['topic'=>$t,'body'=>'A public reply '.$i,'created'=>20+$i,'author'=>$author]);
        $base='https://forum.example.test/';
        configure('title','Community news');
        $head=static fn(string $html)=>explode('</head>',$html,2)[0];
        $schema=static function(string $html) use($head): array {
            if (!preg_match('~<script type="application/ld\+json">(.*?)</script>~s',$head($html),$m)) return [];
            $data=json_decode($m[1],true,32,JSON_THROW_ON_ERROR);
            check($data['@context']==='https://schema.org','Schema context');
            return array_column($data['@graph'],null,'@type');
        };
        $path='?p=topic&id='.$t;
        withServer($site,static function(string $origin) use($head,$schema,$path,$base,$board,$category,$first,$reader,$pw,$title,$t) {
            $guest=new TestClient($origin);
            $owner=new TestClient($origin);
            $owner->request('?p=login');
            $owner->action('login',['email'=>'owner@example.test','password'=>$pw]);
            check(!$schema($guest->request($path)),'structured data defaults off');
            $guest->request('?p=crawlers',null,403);
            $page=$owner->request('?p=general');
            check(str_contains($page,'name="seo_structured"') && str_contains($page,'name="seo_snippets"'),'search controls');
            $form=['seo_url'=>$base,'zone'=>'UTC','posts_per_page'=>'10','online_minutes'=>'15','seo_structured'=>'discussion'];
            $owner->action('general-settings',['seo_snippets'=>'bad']+$form,422);
            $owner->action('general-settings',['seo_structured'=>'bad']+$form,422);
            $owner->action('general-settings',$form);
            $robots='?p=crawlers&download=1';
            $guest->request($robots,null,403);
            $owner->request($robots,null,409);
            check(str_contains($owner->request('?p=crawlers'),'GPTBot'),'admin sees crawler preferences');
            $owner->action('crawler-settings',['crawler[GPTBot]'=>'disallow','crawler[OAI-SearchBot]'=>'allow','crawler[Google-Extended]'=>'inherit']);
            $rules=$owner->request($robots);
            check(str_contains($rules,"GPTBot\nDisallow: /") && str_contains($rules,"OAI-SearchBot\nAllow: /")
                && !str_contains($rules,'Google-Extended') && str_contains($owner->headers,'private, no-store'),'private path-specific robots fragment');
            check($schema($guest->request())['WebSite']['url']===$base,'website identity');
            $data=$schema($guest->request('?p=board&id='.$board));
            check(count($data['BreadcrumbList']['itemListElement'])===3,'full public board chain');
            $page=$guest->request($path);
            $data=$schema($page);
            $crumbs=$data['BreadcrumbList']['itemListElement'];
            check(array_column($crumbs,'name')===['Home','News & events','Releases',$title] && $crumbs[3]['item']===$base.$path,'canonical escaped breadcrumb');
            $post=$data['DiscussionForumPosting'];
            check($post['headline']===$title && $post['author']['name']==='Publisher' && $post['text']==='The first release.'
                && $post['dateModified']===gmdate('c',15) && $post['datePublished']===gmdate('c',10),'original author and public text');
            check($post['comment'][0]['text']==='Wonderful news' && count($post['comment'])===8
                && !str_contains($head($page),'Withdrawn') && !str_contains($head($page),'@example.test'),'eligible ordered replies only');
            check(!isset($schema($guest->request($path.'&page=2'))['DiscussionForumPosting']),'only first page represents original');
            query('UPDATE users SET listed=0 WHERE id=?',[$reader]);
            check(!str_contains($head($owner->request($path)),'Wonderful news'),'unlisted author withheld on staff view');
            query('UPDATE posts SET hidden=1 WHERE id=?',[$first]);
            check(!isset($schema($guest->request($path))['DiscussionForumPosting']),'withdrawn opening post');
            query('UPDATE posts SET hidden=0 WHERE id=?',[$first]);
            query("UPDATE boards SET access='members' WHERE id=?",[$category]);
            $page=$head($owner->request($path));
            check(!$schema($page) && str_contains($page,'noindex, nofollow'),'private parent excluded on administrator view');
            query("UPDATE boards SET access='public' WHERE id=?",[$category]);
            $owner->action('general-settings',['seo_snippets'=>'short']+$form);
            $page=$head($guest->request($path));
            check(!isset($schema($page)['DiscussionForumPosting']) && str_contains($page,'max-snippet:160'),'short preview');
            $owner->action('general-settings',['seo_snippets'=>'none']+$form);
            $page=$head($guest->request($path));
            check(!str_contains($page,'name="description"') && !str_contains($page,'Wonderful news')
                && !isset($schema($page)['DiscussionForumPosting']) && str_contains($page,'nosnippet'),'no text snippet');
            $owner->action('general-settings',['seo_snippets'=>'full','friendly_urls'=>'1']+$form);
            $page=$head($guest->request($path));
            check(str_contains($page,'max-image-preview:large') && str_starts_with($schema($page)['DiscussionForumPosting']['url'],$base.'topic/'.$t.'-'),'friendly canonical');
            $owner->action('general-settings',['seo_structured'=>'site']+$form);
            check(array_keys($schema($guest->request($path)))===['BreadcrumbList'],'structure without user contributions');
            $owner->action('general-settings',$form);
            check(!$schema($owner->request('?p=general')),'admin page excluded');
        },__DIR__.'/router.php');
        foreach (['REMOTE_USER=private','CX_LOCAL_ONLY=1'] as $flag) {
            putenv($flag);
            withServer($site,static function(string $origin) use($path,$schema) {
                check(!$schema((new TestClient($origin))->request($path)),'protected or local installation excluded');
            });
            putenv(explode('=',$flag)[0]);
        }
        echo "Guest-only structured data, snippet and crawler controls passed.\n";
    } finally {
        $db=$old;
        foreach ($env as $k=>$val) putenv($val===false?$k:$k.'='.$val);
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-discovery-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create test folder.');
    try {structuredSeoTests($dir);echo "PASS $checks assertions.\n";}
    finally {clearTestDir($dir);}
}
