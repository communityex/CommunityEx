<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/Seo.php';

function seoTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/seo';
    ensure(mkdir($site.'/data',0700,true),'Cannot create SEO test site.');
    $env=[];
    foreach (['CX_DATA'=>$site.'/data','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_SECURITY_PROFILE'=>null,
        'CX_AUDIT_KEY'=>null,'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null] as $key=>$val) {
        $env[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        configure('intro','Public welcome');
        $password=bin2hex(random_bytes(16));
        add('users',['name'=>'Owner','role'=>'admin','email'=>'owner@example.test','password'=>passwordFor($password),'joined'=>1]);
        $open=add('boards',['name'=>'Public board','description'=>'Public board summary','access'=>'public']);
        $private=add('boards',['name'=>'Members','access'=>'members']);
        $nested=add('boards',['name'=>'Restricted child','parent'=>$private,'access'=>'public']);
        add('boards',['name'=>'Shortcut','kind'=>'redirect','access'=>'public']);
        $topic=static fn(int $board,int $hidden=0)=>add('topics',['title'=>'Example topic','board'=>$board,
            'hidden'=>$hidden,'created'=>10,'updated'=>20]);
        $post=static fn(int $topic,string $body,int $hidden=0)=>add('posts',['topic'=>$topic,'body'=>$body,
            'hidden'=>$hidden,'created'=>10]);
        $main=$topic($open);
        query('UPDATE topics SET title=? WHERE id=?',['Fold & <share> "ideas"',$main]);
        configure('title','Art & design');
        $post($main,'Withheld first post',1);
        $post($main,"> Quoted paragraph\n**Welcome** & \"hello\" reader@example.test https://example.test/archive?key=discard");
        for ($i=2;$i<=11;$i++) $post($main,'Public reply '.$i);
        $post($topic($nested),'Restricted by ancestor');
        $post($topic($open,1),'Hidden topic');
        $post($topic($open),'All replies hidden',1);
        foreach (['guide'=>['public','published'],'unreleased'=>['public','draft'],'staff'=>['admin','published'],
            'retired'=>['public','archived'],'internal'=>['members','published']] as $slug=>[$access,$state])
            add('site_pages',['title'=>'Article','slug'=>$slug,'body'=>'Article '.$slug.' '.str_repeat('界',180),
                'access'=>$access,'state'=>$state,'updated'=>1]);
        $base='https://community.example.test/Hub/';
        check(seoBase('https://Community.example.test:443/Hub')===$base,'canonical site directory including case');
        check(seoBase('https://forum.example.test:9443')==='https://forum.example.test:9443/','alternate HTTPS port');
        foreach (['http://local.example.test','https://example.test/login?x=1','https://example.test/#anchor',
            'https://example.test/../data','https://example.test//folder','https://member@example.test/',
            'https://127.0.0.1','https://localhost','https://example.test:65536','https://example.test/index.php'] as $url)
            rejects(fn()=>seoBase($url),'public HTTPS');

        withServer($site,function(string $origin) use($password,$base,$open,$main) {
            $guest=new TestClient($origin);
            $owner=new TestClient($origin);
            $head=static fn(string $html)=>explode('</head>',$html,2)[0];
            $noindex=static function(string $html) use($head): bool {
                $meta=$head($html);
                return str_contains($meta,'name="robots" content="noindex, nofollow"') &&
                    !str_contains($meta,'rel="canonical"') && !str_contains($meta,'name="description"');
            };
            $xml=static function(string $text,string $tag='urlset'): array {
                $doc=new DOMDocument();
                check($doc->loadXML($text,LIBXML_NONET) && $doc->documentElement->localName===$tag &&
                    $doc->documentElement->namespaceURI==='http://www.sitemaps.org/schemas/sitemap/0.9','valid sitemap XML '.$tag);
                $urls=[];
                foreach ($doc->getElementsByTagName('loc') as $element) $urls[]=$element->textContent;
                return $urls;
            };
            $feed=static function(TestClient $client,int $board=0,string $title='Art & design',string $home='') use($base): array {
                $path='?p=rss'.($board?'&board='.$board:'');
                $text=$client->request($path);
                check(str_contains(strtolower($client->headers),'application/rss+xml'),'RSS media type');
                $doc=new DOMDocument();
                check($doc->loadXML($text,LIBXML_NONET) && $doc->documentElement->nodeName==='rss'
                    && $doc->documentElement->getAttribute('version')==='2.0','parse RSS 2.0');
                check($doc->getElementsByTagName('title')->item(0)->textContent===$title &&
                    $doc->getElementsByTagName('link')->item(0)->textContent===$base.$home,'channel title and public site URL');
                check($doc->getElementsByTagNameNS('http://www.w3.org/2005/Atom','link')->item(0)->getAttribute('href')===$base.$path,
                    'feed self reference includes the selected board');
                check(!str_contains($text,'Withheld') && !str_contains($text,'reader@example') && !str_contains($text,'Public reply'),
                    'post bodies and member details omitted');
                $items=[];
                foreach ($doc->getElementsByTagName('item') as $item) {
                    $row=[];
                    foreach ($item->childNodes as $node) $row[$node->nodeName]=$node->textContent;
                    $items[]=$row;
                }
                return $items;
            };
            $home=$head($guest->request());
            check(!str_contains($home,'rel="canonical"') && str_contains($home,'Public welcome'),'no guessed canonical before configuration');
            $guest->request('?p=sitemap',null,404);
            $guest->request('?p=rss',null,404);
            $owner->request('?p=login');
            $owner->action('login',['email'=>'owner@example.test','password'=>$password]);
            $settings=$owner->request('?p=general');
            check(str_contains($settings,'name="seo_url"') && str_contains($settings,'name="seo_description"'),'SEO controls');
            check(str_contains($settings,'name="rss_title"') && str_contains($settings,'name="rss_count"'),'RSS controls');
            $form=['seo_url'=>$base,'seo_description'=>'Creative ideas & projects','zone'=>'UTC','posts_per_page'=>'10','online_minutes'=>'15'];
            $guest->action('general-settings',$form,403);
            $owner->action('general-settings',['seo_url'=>'https://example.test/?private']+$form,422);
            $owner->action('general-settings',['seo_description'=>str_repeat('x',161)]+$form,422);
            $owner->action('general-settings',['rss_title'=>str_repeat('x',101)]+$form,422);
            foreach (['0','2x','101'] as $count) $owner->action('general-settings',['rss_count'=>$count]+$form,422);
            check(setting('seo_url')==='','invalid changes and guest requests leave settings unchanged');
            $owner->action('general-settings',$form);
            $home=$head($guest->request('?p=home&period=30'));
            check(str_contains($home,'rel="canonical" href="'.$base.'"') && str_contains($home,'Creative ideas &amp; projects'),
                'configured address and home description, no filter parameters');
            check(str_contains($home,'type="application/rss+xml"') && str_contains($home,'href="'.$base.'?p=rss"'),
                'public RSS discovery link');
            $boardHtml=$guest->request('?p=board&id='.$open);
            $board=$head($boardHtml);
            check(str_contains($board,$base.'?p=board&amp;id=1') && str_contains($board,'Public board summary'),'public board metadata');
            check(str_contains($board,$base.'?p=rss&amp;board=1') && str_contains($boardHtml,'>Forum RSS</a>'),'public forum RSS links');
            check(!str_contains($owner->request('?p=board&id=3'),'Forum RSS'),'no feed link on restricted descendants');
            foreach ([$guest,$owner] as $client) {
                $topic=$head($client->request('?p=topic&id='.$main));
                check(str_contains($topic,'content="Welcome &amp; &quot;hello&quot;"') &&
                    !preg_match('/Withheld|Quoted paragraph|reader@example|key=discard/',$topic),'only guest-visible post text in metadata');
                $page=$head($client->request('?p=topic&id='.$main.'&page=2'));
                check(str_contains($page,$base.'?p=topic&amp;id=1&amp;page=2') && str_contains($page,'Public reply 11'),
                    'pagination uses guest post positions even for an owner');
                check($noindex($client->request('?p=topic&id='.$main.'&page=3')),'out-of-range topic page');
                $set=$xml($client->request('?p=sitemap'));
                check($set===[$base,$base.'?p=board&id=1',$base.'?p=page&slug=guide',$base.'?p=topic&id=1'],
                    'guest and owner receive the same public-only sitemap');
                check(str_contains(strtolower($client->headers),'application/xml'),'sitemap media type');
                $items=$feed($client);
                check(count($items)===1 && $items[0]['title']==='Fold & <share> "ideas"' &&
                    $items[0]['link']===$base.'?p=topic&id=1' && $items[0]['pubDate']===gmdate(DATE_RSS,10),
                    'public topic titles and dates, with the same scope for guest and administrator');
                check($feed($client,$open,'Art & design · Public board','?p=board&id=1')===$items,'board feed uses public topic scope');
                foreach (['2','3','4','5','0','','-1','001'] as $key) $client->request('?p=rss&board='.$key,null,404);
            }
            $article=$head($guest->request('?p=page&slug=guide'));
            check(str_contains($article,'Article guide') && str_contains($article,'…') && mb_check_encoding($article,'UTF-8'),
                'page metadata is shortened without breaking Unicode');
            foreach (['board&id=2','board&id=3','topic&id=2','topic&id=3','topic&id=4','page&slug=unreleased',
                'page&slug=internal','page&slug=retired','page&slug=staff','admin','inbox','search&q=example'] as $path)
                check($noindex($owner->request('?p='.$path)),'excluded from indexing '.$path);
            check($noindex($guest->request('?p=login')),'sign-in is excluded');
            $guest->request('?p=sitemap&part=2',null,404);
            $guest->request('?p=sitemap&part=-1',null,404);
            configure('friendly_urls','1');
            check(str_contains($head($guest->request('topic/1/page/2/')),$base.'topic/1-fold-share-ideas/page/2/'),'friendly page canonical');
            check($xml($owner->request('?p=sitemap'))===[$base,$base.'forum/1-public-board/',$base.'pages/guide/',$base.'topic/1-fold-share-ideas/'],
                'friendly paths retain the public installation directory');
            $friendly=$feed($owner);
            check($friendly[0]['link']===$base.'topic/1-fold-share-ideas/' && $friendly[0]['guid']===$items[0]['guid'],'RSS identity survives routing changes');
            query("UPDATE boards SET access='admin' WHERE id=?",[$open]);
            check($xml($owner->request('?p=sitemap'))===[$base,$base.'pages/guide/'] &&
                $noindex($owner->request('topic/1/')),'withdrawn access affects the next request');
            check($feed($owner)===[],'empty feed after withdrawing board access');
            $owner->request('?p=rss&board=1',null,404);
            query("UPDATE boards SET access='public' WHERE id=?",[$open]);
            // Cross the sitemap boundary with real visible records. Keep the
            // fixture local and insert it in two statements for quick tests.
            query("WITH RECURSIVE seq(x) AS (SELECT 1 UNION ALL SELECT x+1 FROM seq WHERE x<".SEO_SITEMAP_SIZE.")
                INSERT INTO topics(board,title,created,updated) SELECT ?, 'Example ' || x, 10, 20 FROM seq",[$open]);
            query("INSERT INTO posts(topic,body,created) SELECT id,'Public',10 FROM topics WHERE id>4");
            $parts=$xml($guest->request('?p=sitemap'),'sitemapindex');
            check($parts===[$base.'?p=sitemap&part=1',$base.'?p=sitemap&part=2'],'sitemap index part links');
            $first=$xml($guest->request('?p=sitemap&part=1'));
            $second=$xml($guest->request('?p=sitemap&part=2'));
            check(count($first)===SEO_SITEMAP_SIZE && count($second)===4 &&
                count(array_unique([...$first,...$second]))===SEO_SITEMAP_SIZE+4,'public sitemap pages do not overlap');
            $guest->request('?p=sitemap&part=3',null,404);
            query('UPDATE topics SET created=? WHERE id=(SELECT max(id) FROM topics)',[time()+86400]);
            $recent=$feed($guest);
            check(count($recent)===25 && $recent[0]['title']==='Example '.(SEO_SITEMAP_SIZE-1) &&
                count(array_unique(array_column($recent,'guid')))===25,'25 latest topics in stable order with future dates excluded');
            $owner->action('general-settings',['friendly_urls'=>'1','rss_title'=>'Updates & events','rss_count'=>'3']+$form);
            $category=add('boards',['name'=>'Learning & sharing','kind'=>'category','access'=>'public']);
            $child=add('boards',['name'=>'Skills','parent'=>$category,'access'=>'public']);
            $staff=add('boards',['name'=>'Internal','parent'=>$category,'access'=>'admin']);
            foreach ([$child,$staff] as $forum) {
                $topicId=add('topics',['title'=>'News '.$forum,'board'=>$forum,'created'=>500,'updated'=>500]);
                add('posts',['topic'=>$topicId,'body'=>'Announcement','created'=>500]);
            }
            $latest=$feed($guest,0,'Updates & events');
            check(count($latest)===3 && $latest[0]['title']==='News '.$child,'custom title and item count');
            $forumItems=$feed($owner,$child,'Updates & events · Skills','forum/'.$child.'-skills/');
            $categoryItems=$feed($owner,$category,'Updates & events · Learning & sharing','forum/'.$category.'-learning-sharing/');
            check($forumItems===$categoryItems && $forumItems===[$latest[0]],'only public child topics included in category feed');
            check($feed($guest,$open,'Updates & events · Public board','forum/1-public-board/')===array_slice($recent,0,3),
                'a forum omits other public forums and respects the feed length');
            $owner->request('?p=rss&board='.$staff,null,404);
            configure('maintenance','1');
            $owner->request('?p=sitemap',null,404);
            $guest->request('?p=sitemap',null,503);
            $owner->request('?p=rss',null,404);
            $guest->request('?p=rss',null,503);
            check($noindex($owner->request()),'maintenance hides public metadata from administrators too');
            configure('maintenance','0');
            configure('seo_url','not a URL');
            $guest->request('?p=sitemap',null,404);
            check(!str_contains($head($guest->request()),'canonical'),'invalid stored URL fails closed');
            configure('seo_url',$base);
        },__DIR__.'/router.php');
        // Loopback fixtures can model a public HTTPS installation without
        // contacting any of the selected social providers.
        putenv('CX_LOCAL_ONLY');
        putenv('CX_HTTPS=1');
        configure('friendly_urls','0');
        withServer($site,function(string $origin) use($base,$password,$main) {
            $guest=new TestClient($origin);
            $owner=new TestClient($origin);
            $owner->request('?p=login');
            $owner->action('login',['email'=>'owner@example.test','password'=>$password]);
            $settings=$owner->request('?p=general');
            check(str_contains($settings,'name="profile_facebook"') && str_contains($settings,'name="social_cards"')
                && str_contains($settings,'name="social_share[]"'),'administrator social controls');
            $path='?p=topic&id='.$main.'&discard=private';
            $absent=static fn(string $html)=>!str_contains($html,'property="og:') &&
                !str_contains($html,'name="twitter:') && !str_contains($html,'Share this page');
            check($absent($guest->request($path)),'sharing starts off');
            $form=['zone'=>'UTC','posts_per_page'=>'10','online_minutes'=>'15','seo_url'=>$base,'social_form'=>'1',
                'social_cards'=>'on','social_image'=>'images/community.jpg','social_share[0]'=>'linkedin','social_share[1]'=>'bluesky',
                'profile_custom'=>'https://social.example.test/@makers','social_label'=>'Arts & Crafts',
                'profile_facebook'=>'https://www.facebook.com/creators'];
            $guest->action('general-settings',$form,403);
            $owner->request('',['action'=>'general-settings','csrf'=>str_repeat('f',64)]+$form,403);
            foreach (['https://facebook.com.invalid/bad','https://owner@facebook.com/abc','http://facebook.com/user',
                'https://facebook.com/share?token=x','https://www.facebook.com/../user','javascript:alert(1)'] as $url)
                $owner->action('general-settings',['profile_facebook'=>$url]+$form,422);
            foreach (['social_image'=>'//outside.example.test/logo.png','social_share[0]'=>'other','social_share[2][0]'=>'x',
                'social_label'=>'<b>','profile_custom'=>'https://127.0.0.1/'] as $field=>$value)
                $owner->action('general-settings',[$field=>$value]+$form,422);
            $owner->action('general-settings',['social_share[0]'=>'bluesky']+$form,422);
            check(setting('social_links')==='','invalid options and unauthorized saves have no effect');
            $owner->action('general-settings',$form);
            $content=$guest->request($path);
            $url=$base.'?p=topic&id='.$main;
            check(str_contains($content,'property="og:url" content="'.htmlspecialchars($url).'"')
                && str_contains($content,'property="og:title" content="Fold &amp; &lt;share&gt; &quot;ideas&quot;"')
                && str_contains($content,'property="og:description" content="Welcome &amp; &quot;hello&quot;"')
                && str_contains($content,'property="og:image" content="'.$base.'images/community.jpg"')
                && str_contains($content,'name="twitter:card" content="summary_large_image"'),'escaped guest-safe public preview');
            foreach ([$content,$owner->request($path)] as $page) {
                $head=explode('</head>',$page,2)[0];
                foreach (['title'=>'Fold &amp; &lt;share&gt; &quot;ideas&quot;','description'=>'Welcome &amp; &quot;hello&quot;',
                    'image'=>$base.'images/community.jpg'] as $key=>$expected)
                    check(substr_count($head,'name="twitter:'.$key.'" content="'.$expected.'"')===1,'one escaped public card '.$key);
                check(!preg_match('/Withheld|Quoted paragraph|reader@example|key=discard|discard=private|twitter:creator/',$head),
                    'cards omit hidden replies, addresses, account names and query parameters');
            }
            $saved=setting('social_links');
            $options=json_decode($saved,true,6,JSON_THROW_ON_ERROR);
            configure('social_links',json_encode(['image'=>'']+$options,JSON_THROW_ON_ERROR));
            $text=$guest->request($path);
            check(str_contains($text,'name="twitter:card" content="summary"') &&
                str_contains($text,'name="twitter:title"') && !str_contains($text,'twitter:image') &&
                !str_contains($text,'og:image'),'text-only cards never select an image');
            configure('social_links',json_encode(['cards'=>false]+$options,JSON_THROW_ON_ERROR));
            $buttons=$guest->request($path);
            check(!str_contains($buttons,'name="twitter:') && !str_contains($buttons,'property="og:') &&
                str_contains($buttons,'Share this page'),'share buttons alone do not enable rich metadata');
            configure('social_links',$saved);
            check(str_contains($content,'href="https://www.linkedin.com/sharing/share-offsite/?url='.rawurlencode($url).'"')
                && str_contains($content,'href="https://bsky.app/intent/compose?text='.rawurlencode($url).'"')
                && !str_contains($content,'sharer/sharer.php') && !str_contains($content,'discard%3Dprivate'),
                'selected share providers receive the canonical URL only');
            check(str_contains($content,'rel="me noopener noreferrer" href="https://social.example.test/@makers">Arts &amp; Crafts</a>')
                && !preg_match('~<(?:script|iframe|img)[^>]*src="https://(?:www[.])?(?:facebook|linkedin|bsky)[.]~',$content),
                'plain profile links without network embeds');
            foreach (['board&id=3','topic&id=2','topic&id=3','page&slug=internal','admin','inbox','member&id=1'] as $page)
                check($absent($owner->request('?p='.$page)),'private view has no sharing '.$page);
            check(!$absent($guest->request('?p=page&slug=guide')),'published public page offers sharing');
            configure('friendly_urls','1');
            check(str_contains($guest->request('topic/1/page/2/'),rawurlencode($base.'topic/1-fold-share-ideas/page/2/')),
                'friendly paginated canonical link');
            configure('blogs_access','public');
            $entry=add('blog_entries',['title'=>'Public journal','author'=>1,'body'=>'Public entry','state'=>'published',
                'category'=>1,'published'=>5,'created'=>5,'updated'=>5]);
            $blog=$guest->request('?p=blog&id='.$entry);
            check(str_contains($blog,'property="og:url" content="'.$base.'blogs/'.$entry.'-public-journal/"') &&
                str_contains($blog,'name="twitter:description" content="Public entry"'),'published blog uses its canonical entry link and text');
            configure('seo_snippets','none');
            foreach ([$path,'?p=blog&id='.$entry] as $url) {
                $limited=$guest->request($url);
                check(str_contains($limited,'name="twitter:title"') && !str_contains($limited,'twitter:description') &&
                    !str_contains($limited,'og:description'),'disabled snippets apply to both card formats');
            }
            configure('seo_snippets','default');
            query("UPDATE blog_categories SET access='admin' WHERE id=1");
            check($absent($owner->request('?p=blog&id='.$entry)),'staff-only blog category excluded');
            query("UPDATE blog_categories SET access='public' WHERE id=1");
            configure('blogs_access','members');
            check($absent($owner->request('?p=blog&id='.$entry)),'private blog module excluded');
            configure('maintenance','1');
            check($absent($owner->request($path)),'no previews in maintenance');
            configure('maintenance','0');
            configure('seo_url','');
            check($absent($guest->request($path)),'no canonical URL means no share buttons or cards');
            configure('seo_url',$base);
            $saved=setting('social_links');
            configure('social_links','{"profiles":{"custom":"javascript:alert(1)"},"label":"bad","share":["x"]}');
            $content=$guest->request($path);
            check($absent($content) && !str_contains($content,'javascript:alert'),'invalid stored settings fail closed');
            configure('social_links',$saved);
            $owner->action('general-settings',['social_form'=>'1','zone'=>'UTC','posts_per_page'=>'10','online_minutes'=>'15']);
            $content=$guest->request($path);
            check($absent($content) && !str_contains($content,'social.example.test'),'administrator can clear all social settings');
            configure('social_links',$saved);
        },__DIR__.'/router.php');
        putenv('CX_LOCAL_ONLY=1');
        withServer($site,function(string $origin) {
            $client=new TestClient($origin);
            $page=$client->request();
            check(!str_contains($page,'property="og:') && !str_contains($page,'name="twitter:') && !str_contains($page,'Share this page'),'local-only sites never share');
        });
        putenv('CX_SECURITY_PROFILE=restricted');
        putenv('CX_AUDIT_KEY='.bin2hex(random_bytes(32)));
        putenv('CX_HTTPS=1');
        withServer($site,function(string $base) {
            $guest=new TestClient($base);
            $guest->request('?p=sitemap',null,403);
            $guest->request('?p=rss',null,403);
            check(str_contains($guest->request('?p=login'),'name="robots" content="noindex, nofollow"'),'restricted guest login stays private');
        });
        verifyDatabase();
        echo "Canonical addresses, public descriptions, sitemap and forum RSS checks passed.\n";
    } finally {
        $db=$old;
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-seo-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create test folder.');
    try {
        seoTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
