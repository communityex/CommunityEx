<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function homepageTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/homepage-'.bin2hex(random_bytes(8));
    ensure(mkdir($site.'/private',0700,true),'Cannot create homepage fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off',
        'CX_CHALLENGE_LOGIN'=>null,'CX_SECURITY_PROFILE'=>'standard','CX_AUDIT_KEY'=>null] as $k=>$v) {
        $restore[$k]=getenv($k);
        putenv($v===null?$k:$k.'='.$v);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        configure('title','Homepage fixture');
        configure('intro','Forum welcome');
        $base='https://community.example.test/section/';
        configure('seo_url',$base);
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Reader'=>'member','Helper'=>'moderator'] as $name=>$role)
            add('users',['name'=>$name,'role'=>$role,'joined'=>time(),'email'=>strtolower($name).'@example.test','password'=>$hash]);
        add('boards',['name'=>'Public discussion board','access'=>'public']);
        $page=static fn(string $title,string $slug,string $body,string $access='public',string $state='published')=>
            add('site_pages',compact('title','slug','body','access','state')+['updated'=>1]);
        $page('Welcome & news','welcome','A **public** introduction <script>example</script>');
        $page('Second guide','guide','Public guide');
        $page('Members only','inside','Member-only paragraph','members');
        $page('Staff only','staff','Private paragraph','admin');
        $page('Draft','draft','Draft paragraph','public','draft');
        $page('Archive','archive','Old paragraph','public','archived');
        $page('Group guide','group','Group paragraph','groups');
        $page('No content','empty','');
        withServer($site,static function(string $origin) use ($base,$password): void {
            $login=static function(string $name) use ($origin,$password): TestClient {
                $client=new TestClient($origin);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request('?p=pages');
                return $client;
            };
            $owner=$login('owner');
            $reader=$login('reader');
            $helper=$login('helper');
            $guest=new TestClient($origin);
            $nav=static function(string $html): string {
                check((bool)preg_match('~<nav class="row tabs"[^>]*>(.*?)</nav>~s',$html,$match),'main navigation exists');
                return $match[1];
            };
            $canonical=static fn(string $html,string $url): bool=>
                substr_count($html,'rel="canonical"')===1 && str_contains($html,'rel="canonical" href="'.$url.'"');
            check(str_contains($guest->request(),'Public discussion board'),'forums are the default root');
            $pages=$owner->request('?p=pages');
            check((bool)preg_match('~<select name="homepage_page"[^>]*>(.*?)</select>~s',$pages,$matches),'homepage selector under Pages');
            check(substr_count($matches[1],'<option')===3 && str_contains($matches[1],'value="0" selected') &&
                str_contains($matches[1],'Welcome &amp; news') && str_contains($matches[1],'Second guide'),
                'only published public pages with content and the directory are selectable');
            foreach ([$guest,$reader,$helper] as $user) {
                check(!str_contains($user->request('?p=pages'),'name="homepage_page"'),'homepage selector restricted to administrators');
                $user->action('save-homepage',['homepage_page'=>1],403);
            }
            $owner->request('',['action'=>'save-homepage','homepage_page'=>1,'csrf'=>'expired'],403);
            foreach ([3,4,5,6,7,8,999,'-1','1a','01','https://example.test/'] as $invalid)
                $owner->action('save-homepage',['homepage_page'=>$invalid],422);
            $owner->action('save-homepage',['homepage_page[]'=>1],422);
            check(setting('homepage_page','0')==='0','invalid and unauthorized actions keep the site default');
            $owner->action('save-homepage',['homepage_page'=>1]);
            check($owner->location==='?p=pages' && setting('homepage_page')==='1' &&
                value("SELECT 1 FROM audit WHERE actor=1 AND event='Set page #1 as homepage'"),'audited homepage selection by stable page ID');
            foreach ([$owner,$reader,$guest] as $visitor) {
                $home=$visitor->request();
                check(str_contains($home,'<title>Welcome &amp; news · Homepage fixture</title>') &&
                    str_contains($home,'A <strong>public</strong> introduction') && !str_contains($home,'<script>example</script>') &&
                    !str_contains($home,'Public discussion board') && $visitor->location==='','public page rendered at root with escaped text and no redirect');
                check(str_contains($home,'<meta name="description" content="A public introduction') && $canonical($home,$base),
                    'selected page supplies canonical homepage and default description');
                $links=$nav($home);
                check(str_contains($links,'href="./" aria-current="page"') && str_contains($links,'href="?p=home"'),
                    'default menu separates Home and Forums');
            }
            check(str_contains($guest->request('index.php'),'A <strong>public</strong> introduction'),'index entry point shares root');
            $guest->request('?p=homepage',null,404);
            $directory=$guest->request('?p=home');
            check(str_contains($directory,'Public discussion board') && $canonical($directory,$base.'?p=home') &&
                str_contains($directory,'content="Forum welcome"'),'query URL always opens the forum directory');
            check($canonical($guest->request('?p=page&slug=welcome'),$base),'saved page alias points to root canonical');
            check($canonical($guest->request('?p=page&slug=guide'),$base.'?p=page&amp;slug=guide'),'other page canonical is unchanged');
            check(str_contains($guest->request('?p=pages'),'href="./">Welcome &amp; news</a>'),'page list links to root');
            $xml=$guest->request('?p=sitemap');
            check(substr_count($xml,'<loc>'.$base.'</loc>')===1 && str_contains($xml,'<loc>'.$base.'?p=home</loc>') &&
                !str_contains($xml,'slug=welcome') && str_contains($xml,'slug=guide'),'query sitemap has one canonical per document');
            check(str_contains($guest->request('?p=rss'),'<link>'.$base.'?p=home</link>'),'forum feed links to forum directory');
            configure('seo_description','A custom & concise summary');
            check(str_contains($guest->request(),'content="A custom &amp; concise summary"'),'custom SEO summary wins on root');
            configure('friendly_urls','1');
            check(str_contains($nav($guest->request()),'href="/forums/"'),'readable directory link from custom homepage');
            $directory=$guest->request('forums/');
            check($canonical($directory,$base.'forums/') && str_contains($directory,'Public discussion board') &&
                str_contains($directory,'href="/forum/1-public-discussion-board/"'),'friendly forums and board links');
            check($canonical($guest->request('pages/welcome/'),$base),'friendly page alias uses root canonical');
            check($canonical($guest->request('pages/guide/'),$base.'pages/guide/'),'friendly alternate page canonical');
            $xml=$guest->request('?p=sitemap');
            check(str_contains($xml,'<loc>'.$base.'forums/</loc>') && !str_contains($xml,'pages/welcome/') &&
                str_contains($xml,'pages/guide/'),'friendly homepage and forum sitemap');
            $guest->request('forums/?p=page',null,400);

            $save=static fn(string $label,string $kind,array $extra=[])=>$owner->action('save-menu',
                $extra+['label'=>$label,'kind'=>$kind,'enabled'=>'1','access'=>'public']);
            $owner->action('save-menu',['mode'=>'custom']);
            $save('Welcome link','page',['target_page'=>1]);
            $save('Start here','homepage');
            $links=$nav($guest->request());
            check(str_contains($links,'href="/">Welcome link') && str_contains($links,'href="/">Start here') &&
                substr_count($links,'href="/forums/"')===1,'custom menu receives separate forums entry and canonical home links');
            $save('Private menu','dropdown',['access'=>'admin']);
            $parent=value("SELECT id FROM menu_items WHERE label='Private menu'");
            $save('Private directory','forums',['parent'=>$parent]);
            check(substr_count($nav($guest->request()),'href="/forums/"')===1,'private dropdown cannot strand guests');
            $save('All discussions','forums');
            $links=$nav($guest->request());
            check(str_contains($links,'href="/forums/">All discussions') && substr_count($links,'href="/forums/"')===1,
                'explicit forums menu entry suppresses automatic duplicate');

            $edit=['id'=>1,'title'=>'Renamed welcome','slug'=>'fresh','body'=>'Fresh homepage text','revision'=>1,
                'access'=>'public','state'=>'published'];
            $owner->action('save-page',$edit);
            check(str_contains($guest->request(),'Fresh homepage text') && $canonical($guest->request('pages/fresh/'),$base),
                'renames keep the homepage association');
            $owner->action('save-page',['access'=>'members']+$edit,409);
            check(setting('homepage_page')==='1','stale form cannot detach the selected page');
            $owner->action('save-page',['access'=>'members','revision'=>2]+$edit);
            check(setting('homepage_page')==='0' && str_contains($guest->request(),'Public discussion board') &&
                !str_contains($guest->request(),'Fresh homepage text'),'restricted page restores forums in the save transaction');
            $guest->request('pages/fresh/',null,404);
            check(str_contains($reader->request('pages/fresh/'),'Fresh homepage text'),'page retains its normal signed-in audience');
            foreach ([1,3,4,5,6,7,8,999] as $stale) {
                configure('homepage_page',(string)$stale);
                foreach ([$guest,$reader,$owner] as $visitor) {
                    $html=$visitor->request();
                    check(str_contains($html,'Public discussion board') && $canonical($html,$base),
                        'invalid or nonpublic stored homepage falls back even for privileged visitors');
                }
            }
            $owner->action('save-homepage',['homepage_page'=>2]);
            $owner->action('save-page',['id'=>2,'title'=>'Second guide','slug'=>'guide','revision'=>1,
                'state'=>'draft','access'=>'public','body'=>'Unpublished']);
            check(setting('homepage_page')==='0' && str_contains($guest->request(),'Public discussion board'),
                'drafting selected page reverts to forum directory');
            $owner->action('save-page',['revision'=>3]+$edit);
            $owner->action('save-homepage',['homepage_page'=>1]);
            configure('maintenance','1');
            $guest->request('',null,503);
            $guest->request('forums/',null,503);
            check(str_contains($owner->request(),'name="robots" content="noindex, nofollow"'),'maintenance overrides homepage indexing');
            configure('maintenance','0');
            $owner->action('save-homepage',['homepage_page'=>0]);
            check(str_contains($guest->request(),'Public discussion board') && $canonical($guest->request('forums/'),$base),
                'explicit reset restores the original canonical directory');
        },__DIR__.'/router.php');
        verifyDatabase();
        echo "Homepage, directory access, menus, audience fallback and search indexing passed.\n";
    } finally {
        $db=$old;
        foreach ($restore as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-home-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create temporary homepage fixture.');
    try {
        homepageTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
