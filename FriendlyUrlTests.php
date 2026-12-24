<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

require_once __DIR__.'/ReadableUrls.php';

function friendlyContentTests(TestClient $guest,TestClient $owner,int $user): void {
    global $db;
    require_once __DIR__.'/GalleryTests.php';
    configure('blogs_access','public');
    $dates=['created'=>1,'updated'=>1];
    $category=add('collections',['name'=>'Creative tools','access'=>'public']);
    $restricted=add('collections',['name'=>'Internal releases','access'=>'admin']);
    $download=['description'=>'Package description','author'=>$user]+$dates;
    $file=add('downloads',['collection'=>$category,'title'=>'Brush pack']+$download);
    $draft=add('downloads',['collection'=>$category,'title'=>'Hidden brushes','hidden'=>1]+$download);
    $privateFile=add('downloads',['collection'=>$restricted,'title'=>'Internal brushes']+$download);
    $album=add('gallery_albums',['title'=>'Sea views','access'=>'public']+$dates);
    $privateAlbum=add('gallery_albums',['title'=>'Private views','access'=>'members']+$dates);
    // These routes read captions, not raster data. Seed a valid image without requiring GD.
    $png=galleryTestPng(2,1);
    $image=static function(int $album,string $caption,string $state='published') use($db,$user,$png): int {
        $stmt=$db->prepare("INSERT INTO gallery_images(album,author,caption,state,created,updated,width,height,mime,bytes,photo,thumb)
            VALUES(?,?,?,?,1,1,2,1,'image/png',?,?,?)");
        foreach ([$album,$user,$caption,$state,strlen($png)] as $i=>$value)
            $stmt->bindValue($i+1,$value,is_int($value)?PDO::PARAM_INT:PDO::PARAM_STR);
        foreach ([6,7] as $index) $stmt->bindValue($index,$png,PDO::PARAM_LOB);
        $stmt->execute();
        return (int)$db->lastInsertId();
    };
    $photo=$image($album,'Blue harbour');
    $hiddenPhoto=$image($album,'Hidden sunset','hidden');
    $privatePhoto=$image($privateAlbum,'Private harbour');
    $section=add('blog_categories',['name'=>'Studio notes','access'=>'public']);
    $staffSection=add('blog_categories',['name'=>'Staff notes','access'=>'staff']);
    $entry=['body'=>'New entry','author'=>$user,'state'=>'published','published'=>1]+$dates;
    $blog=add('blog_entries',['category'=>$section,'title'=>'Spring ideas']+$entry);
    $hiddenEntry=add('blog_entries',['category'=>$section,'title'=>'Hidden ideas','state'=>'hidden']+$entry);
    $staffEntry=add('blog_entries',['category'=>$staffSection,'title'=>'Staff ideas']+$entry);
    $club=add('clubs',['name'=>'Sketch club','mode'=>'approval','archived'=>0]+$dates);
    $privateClub=add('clubs',['name'=>'Private club','mode'=>'private','archived'=>0]+$dates);
    $discussion=add('club_topics',['club'=>$club,'title'=>'Members discussion','author'=>$user]+$dates);
    add('club_posts',['topic'=>$discussion,'body'=>'Club post','author'=>$user,'created'=>1]);

    // Exercise the actual generated links as well as bookmarks saved before a rename.
    $routes=[
        ['downloads/',"downloads/$file",'brush-pack',"?p=downloads&id=$file",'Brush pack'],
        ["downloads/$file/","downloads/category/$category",'creative-tools',"?p=downloads&category=$category",'Creative tools'],
        ['gallery/?filter=albums',"album/$album",'sea-views',"?p=album&id=$album",'Sea views'],
        ["album/$album/","photo/$photo",'blue-harbour',"?p=photo&id=$photo",'Blue harbour'],
        ['blogs/',"blogs/$blog",'spring-ideas',"?p=blog&id=$blog",'Spring ideas'],
        ["blogs/$blog/","blogs/category/$section",'studio-notes',"?p=blogs&category=$section",'Studio notes'],
        ['clubs/',"clubs/$club",'sketch-club',"?p=club&id=$club",'Sketch club'],
    ];
    foreach ($routes as [$listing,$path,$slug,$query,$title]) {
        $target="$path-$slug/";
        $suffix=str_starts_with($path,'photo/')?'?from=album':'';
        check(str_contains($guest->request($listing),'href="/'.$target.$suffix.'"'),
            'generated public link '.$target);
        foreach ([$target,"$path-older-name/","$path/",$query] as $url)
            check(str_contains($guest->request($url),$title),'item identity at '.$url);
    }
    check(str_contains($guest->request("photo/$photo-blue-harbour/page/2/?from=album"),
        'href="/album/'.$album.'-sea-views/page/2/#photo-'.$photo.'"'),'photo remembers the album page and anchor');
    foreach (["downloads/category/$category-creative-tools/"=>$category,"blogs/category/$section-studio-notes/"=>$section] as $path=>$id) {
        $filtered=$guest->request($path.'?q=Blue%20%26%20green');
        check(str_contains($filtered,'<option value="'.$id.'" selected data-cx-path="/'.$path.'"')
            && str_contains($filtered,'value="Blue &amp; green"'),'category picker and query retained on '.$path);
        $guest->request($path.'?category=2',null,400);
        $guest->request($path.'?id=2',null,400);
    }
    foreach (['downloads/category/','blogs/category/0-invalid/','downloads/1--invalid/','photo/01-test/'] as $bad)
        $guest->request($bad,null,404);

    foreach (["downloads/$draft","downloads/$privateFile","downloads/category/$restricted","album/$privateAlbum",
        "photo/$privatePhoto","photo/$hiddenPhoto","blogs/$staffEntry","blogs/$hiddenEntry","blogs/category/$staffSection",
        "clubs/$privateClub","club-topics/$discussion"] as $path) {
        $guest->request($path.'/',null,404);
        $guest->request($path.'-guessed-name/',null,404);
    }
    foreach ([
        ['downloads/',"downloads/$draft"],["downloads/$privateFile/","downloads/category/$restricted"],
        ['gallery/?filter=albums',"album/$privateAlbum"],["album/$privateAlbum/","photo/$privatePhoto"],
        ['blogs/',"blogs/$staffEntry"],["blogs/$staffEntry/","blogs/category/$staffSection"],
        ['clubs/',"clubs/$privateClub"],["clubs/$club/","club-topics/$discussion"]
    ] as [$listing,$path]) {
        $html=$owner->request($listing);
        check(str_contains($html,'href="/'.$path.'/') && !str_contains($html,'href="/'.$path.'-'),
            'administrator links omit restricted titles for '.$path);
    }
}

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
            friendlyContentTests($guest,$owner,$user);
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
            $cat=(int)value("SELECT id FROM collections WHERE name='Creative tools'");
            $categoryUrl="downloads/category/$cat-creative-tools/";
            check(str_contains($reader->request($categoryUrl),'data-cx-path="/community/'.$categoryUrl.'"'),
                'category picker retains the installation prefix');
            (new TestClient($base))->request('topic/1/',null,404);
            configure('friendly_urls','0');
            $reader->request('topic/1/',null,404);
            $reader->request($categoryUrl,null,404);
            check(!str_contains($reader->request('?p=downloads&category='.$cat),'data-cx-path='),
                'disabled routing keeps the ordinary category form');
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
