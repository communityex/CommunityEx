<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/Views.php';
require_once __DIR__.'/Editor.php';

function embedTests(string $dir): void {
    global $db,$boards;
    $previous=[$db??null,$boards??[]];
    $site=$dir.'/embeds-'.bin2hex(random_bytes(10));
    ensure(mkdir($site,0700),'Cannot create embed fixture.');
    $env=[];
    foreach (['CX_DATA'=>$site,'CX_HTTPS'=>null,'CX_LOCAL_ONLY'=>'1','CX_SECURITY_PROFILE'=>'standard',
        'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null,'CX_AUDIT_KEY'=>null] as $key=>$v) {
        $env[$key]=getenv($key);
        putenv($v===null?$key:$key.'='.$v);
    }
    try {
        $db=connect(true);
        $password=bin2hex(random_bytes(16));
        $member=['name'=>'Writer','role'=>'member','joined'=>1,'email'=>'writer@example.test','password'=>passwordFor($password)];
        $member['id']=add('users',$member);
        add('boards',['name'=>'Public & open','access'=>'public']);
        add('boards',['name'=>'Members','access'=>'members']);
        add('boards',['name'=>'Inside','access'=>'public','parent'=>2]);
        add('boards',['name'=>'Team','access'=>'groups']);
        add('teams',['name'=>'Private team']);
        add('grants',['board'=>4,'team'=>1]);
        foreach ([1,2,3,4,1,1] as $i=>$board) {
            $topic=add('topics',['board'=>$board,'title'=>$i===0?'Forum & <first>':'Discussion '.($i+1),
                'created'=>1,'updated'=>1,'hidden'=>(int)($i===4)]);
            add('posts',['topic'=>$topic,'body'=>'Never expand a post excerpt','created'=>1,'hidden'=>(int)($i===5)]);
        }
        $boards=accessible(null);
        $url='https://board.example.test/community/';
        $video='https://www.youtube.com/watch?v=Abc_dE-1234';
        $topic=$url.'?p=topic&id=1';
        $card=static fn(string $raw):string=>bodyHtml($raw,true);
        $breaks=str_repeat("\n",6000);
        check($card("A < B\r\nC & D\rE".$breaks."End")==="A &lt; B\nC &amp; D\nE".$breaks."End",
            'plain post shortcut escapes once, normalizes newlines and preserves blank runs');
        check(bodyHtml("One\nTwo\n\nThree",paragraphs:true)==='<p>One<br>Two</p><p>Three</p>',
            'plain download prose retains paragraph grouping');
        check($card("Line\n7. Step\n\nEnd")==="Line\n<ol><li>Step</li></ol>\n\nEnd",
            'a numbered list alone selects block formatting');
        $sample=[];
        foreach (["\n\n\t","\r\n\r\n\r\n\t",$breaks."\t","\r\n\r\n\t",$breaks] as $i=>$gap) {
            $text='One'.$gap.'Two';
            add('legacy',['kind'=>'posts','source_id'=>(string)(900+$i),'local_id'=>$i+1,
                'original'=>json_encode(['content'=>'<span>'.$text.'</span>'])]);
            $sample[]=['id'=>$i+1,'body'=>$text];
        }
        $layouts=importedLayouts($sample,$boards);
        check(count($layouts)===3 && isset($layouts[1],$layouts[2],$layouts[3]),
            'legacy layout markers preserve mixed line endings without matching unrelated whitespace');
        query("DELETE FROM legacy WHERE kind='posts'");
        $hasTopic=static fn(string $raw):bool=>str_contains($card($raw),'class="post-topic"');
        $hasVideo=static fn(string $raw):bool=>str_contains($card($raw),'data-load-video=');
        check(!$hasTopic($topic) && !$hasVideo($video),'absolute forum links need a site URL and YouTube defaults off');
        configure('seo_url',$url);
        $html=$card($topic);
        check(str_contains($html,'Forum &amp; &lt;first&gt;') && str_contains($html,'Public &amp; open') &&
            !str_contains($html,'Never expand'),'only escaped topic and board labels');
        $lines="?p=topic&id=1\n./?p=topic&id=1&page=2\n/community/topic/1/\n".$url.'topic/1/page/2/';
        check(substr_count($card($lines),'class="post-topic"')===4,'query links, root-relative mounts and friendly pagination');
        check(substr_count($card(str_repeat("topic/1/\n",25)),'class="post-topic"')===4,'bounded previews in link-heavy posts');
        foreach (['https://other.example.test/community/topic/1/','https://board.example.test/topic/1/',
            '//board.example.test/community/topic/1/','?p=topic&id=1&id=2','?p=topic&id=01','?p=topic&id=1&token=unknown',
            'topic/9223372036854775808/','/community/../topic/1/','https://board.example.test@external.example.test/community/topic/1/'] as $bad)
            check(!$hasTopic($bad),'ignore unrecognized or off-site routes');
        $restricted="?p=topic&id=2\ntopic/3/\ntopic/4/";
        check(!$hasTopic($restricted) && !str_contains($card($restricted),'Discussion'),'guest cannot expand members, nested or team content');
        $boards=accessible($member);
        check(substr_count($card($restricted),'class="post-topic"')===2,'member sees only allowed topics');
        add('membership',['user'=>1,'team'=>1]);
        $boards=accessible($member);
        check(substr_count($card($restricted),'class="post-topic"')===3,'team grant respects full board ancestry');
        $boards=accessible(['id'=>1,'role'=>'admin']);
        check(!$hasTopic("topic/5/\ntopic/6/\ntopic/99/"),'hidden topics and hidden-only discussions never expand');
        $boards=accessible(null);
        check(!$hasTopic($restricted),'no title reuse after switching readers');
        configure('embed_forum','0');
        check(!$hasTopic($topic) && str_contains($card($topic),'<a href='),'forum switch leaves ordinary links');
        configure('embed_forum','1');
        configure('embed_youtube','1');
        foreach ([$video,$video.'&t=15s','https://youtu.be/Abc_dE-1234?si=abc','https://www.youtube.com/shorts/Abc_dE-1234',
            'https://www.youtube.com/embed/Abc_dE-1234','https://youtube.com/watch?v=Abc_dE-1234',
            'https://m.youtube.com/watch?v=Abc_dE-1234','https://www.youtube-nocookie.com/embed/Abc_dE-1234'] as $input) {
            $html=$card($input);
            check(str_contains($html,'data-load-video="Abc_dE-1234"') && !preg_match('/<(iframe|img|a |script)| src=/i',$html),
                'video has a consent button, no preloaded third-party resource');
        }
        foreach (['https://www.youtube.com.example.test/watch?v=Abc_dE-1234','https://www.youtube.com@another.example.test/watch?v=Abc_dE-1234',
            'http://youtu.be/Abc_dE-1234','https://youtu.be/a','https://youtu.be/Abc_dE-12345','https://youtube.com.example.test/watch?v=Abc_dE-1234',
            $video.'&v=Abc_dE-1234',$video.'#invalid',$video.'/extra','https://www.youtube.com:443/watch?v=Abc_dE-1234'] as $input)
            check(!$hasVideo($input),'accept only canonical HTTPS YouTube hosts and one valid video identifier');
        $canonical='https://youtu.be/Abc_dE-1234';
        $frame='<iframe src="https://www.youtube-nocookie.com/embed/Abc_dE-1234?feature=oembed&amp;start=10"></iframe>';
        $quoted=importedPostText('<blockquote><p>First</p><blockquote>'.$frame.'</blockquote></blockquote><p>Outside</p>');
        check(substr_count($card($quoted),'<blockquote>')===2 && str_ends_with($card($quoted),"</blockquote>\n\nOutside")
            && !$hasVideo($quoted),'nested quotation renders without an embedded player or a quoted reply');
        $source='<p>Intro</p><div class="ipsEmbeddedVideo">'.$frame.'</div><p>End</p>';
        foreach (['importedPostText','importedDownloadText','importedEventText'] as $convert) {
            check($convert($source)==="Intro\n\n".$canonical."\n\nEnd",'recover imported video without duplicate spacing');
            foreach ([$frame,'<iframe data-src="//www.youtube.com/embed/Abc_dE-1234"></iframe>',
                '<object data="http://youtube.com/watch?v=Abc_dE-1234"></object>',
                '<div data-og-user_text="'.$video.'"></div>','<a href="'.$video.'">'.$video.'</a>'] as $markup)
                check($convert($markup)===$canonical,'imported players retain only a validated HTTPS video URL');
            foreach (['<script>'.$frame.'</script>','<iframe src="https://bad.test/embed/Abc_dE-1234"></iframe>',
                '<iframe src="https://www.youtube.com.evil.test/embed/Abc_dE-1234"></iframe>',
                '<blockquote>'.$frame.'</blockquote>','<a href="'.$video.'">A labelled link</a>'] as $markup)
                check(!$hasVideo($convert($markup)),'no auto-embeds from unrelated or quoted markup');
        }
        check($hasVideo(importedDownloadText('<ul><li>'.$frame.'</li></ul>')),'video-only item remains playable');
        // An imported forum link may include a page, or be a topic iframe.
        // The event keeps plain text. Only current readers may see the link.
        $raw='<p>Cabinet</p><a href="<___base_url___>/topic/833-cab/?page=3">Build</a>'.
            '<iframe src="<___base_url___>/topic/833-cab/?do=embed"></iframe>';
        $ev=['id'=>734,'source_id'=>921,'body'=>importedEventText($raw),'revision'=>1];
        add('legacy',['kind'=>'topics','source_id'=>'833','local_id'=>1,'original'=>'{}']);
        add('history',['dataset'=>'calendar_events','item'=>'734','metadata'=>json_encode(['event_id'=>921,'event_content'=>$raw])]);
        $html=eventBodyHtml($ev);
        check(substr_count($html,'?p=topic&amp;id=1"')===2 && str_contains($html,'Forum &amp; &lt;first&gt;') &&
            !str_contains($html,'<iframe') && !str_contains($html,'page=3'),'calendar topic embeds are escaped and missing pages clamp to the first page');
        $saved=$boards;unset($boards[1]);
        check(!str_contains(eventBodyHtml($ev),'<a ') && !str_contains(eventBodyHtml($ev),'first'),'calendar respects current board permissions');
        $boards=$saved;
        check(!str_contains(eventBodyHtml(array_replace($ev,['revision'=>2])),'?p=topic'),'calendar edits disable old source links');
        query("DELETE FROM legacy WHERE kind='topics' AND source_id='833'");
        query("DELETE FROM history WHERE dataset='calendar_events' AND item='734'");

        $only=bodyHtml($canonical."\n".$topic,videosOnly:true);
        check(str_contains($only,'data-load-video') && !str_contains($only,'post-topic'),'download and calendar rendering does not expand topic links');
        check(substr_count($card(str_repeat($canonical."\n",12)),'data-load-video')===4,'bound player prompts per body');
        $fence=str_repeat(chr(96),3);
        foreach ([$topic,$video] as $input) {
            $prose="Before $input\n> $input\n- $input\n# $input\n[caption]($input)\n$fence\n$input\n$fence";
            check(!str_contains($card($prose),'data-embed-source=') && !str_contains(bodyHtml($input),'data-embed-source='),
                'no expansions in prose, quotes, lists, headings, code, labelled links or other application content');
        }
        putenv('CX_SECURITY_PROFILE=restricted');
        check(!$hasVideo($video),'restricted mode overrides external embeds');
        check(!str_contains(bodyHtml($canonical,videosOnly:true),'data-load-video='),'restricted mode applies to download and calendar videos');
        putenv('CX_SECURITY_PROFILE=standard');
        $body=$topic."\n".$video."\n".$url.'topic/2/';
        query('UPDATE posts SET body=? WHERE id=1',[$body]);
        add('collections',['name'=>'Releases','access'=>'public']);
        add('downloads',['collection'=>1,'title'=>'Video example','description'=>importedDownloadText($source),'created'=>1,'updated'=>1]);
        add('events',['title'=>'Video launch','body'=>importedEventText($source),'starts'=>100,'ends'=>101,
            'timezone'=>'UTC','access'=>'public','hidden'=>0,'updated'=>1]);
        if (is_file(__DIR__.'/public/index.php')) {
            withServer($site,static function(string $base) use($password,$body) {
                $guest=new TestClient($base);
                $shown=$guest->request('?p=topic&id=1');
                check(str_contains($shown,'class="post-topic"') && !str_contains($shown,'Discussion 2') &&
                    str_contains($shown,'data-load-video='),'guest sees public card and video prompt only');
                check(str_contains($guest->headers,'https://www.youtube-nocookie.com'),'topic policy allows the opt-in player');
                check(str_contains($shown,'src="app.js?') && !str_contains($shown,'src="editor.js?'),'guest video needs only the reader script');
                $html='<p>Imported article</p><p><a href="<___base_url___>/topic/834/">View the full article</a></p>';
                $pid=add('posts',['topic'=>1,'created'=>2,'body'=>importedPostText($html)]);
                add('legacy',['kind'=>'posts','source_id'=>'900','local_id'=>$pid,'original'=>json_encode(['content'=>$html])]);
                add('legacy',['kind'=>'topics','source_id'=>'834','local_id'=>2,'original'=>'{}']);
                $link='<a href="?p=topic&amp;id=2">View the full article</a>';
                $shown=$guest->request('?p=topic&id=1');
                check(str_contains($shown,'View the full article') && !str_contains($shown,$link),
                    'deferred layout repair withholds a members-only target from guests');
                foreach (['downloads','events'] as $page) {
                    $shown=$guest->request('?p='.$page.'&id=1');
                    check(str_contains($shown,'data-load-video="Abc_dE-1234"') && !str_contains($shown,'<iframe') &&
                        str_contains($guest->headers,'frame-src https://www.youtube-nocookie.com'),'consent and CSP on '.$page);
                    check(str_contains($shown,'src="app.js?') && !str_contains($shown,'src="editor.js?'),'standalone video handler on '.$page);
                }
                $client=new TestClient($base);
                $client->request('?p=login');
                $client->action('login',['email'=>'writer@example.test','password'=>$password]);
                check(str_contains($client->request('?p=topic&id=1'),$link),
                    'deferred layout repair resolves a visible target for a member');
                foreach (['message','content','post'] as $context) {
                    $result=json_decode($client->action('editor-preview',compact('context','body'),200),true,512,JSON_THROW_ON_ERROR);
                    check(str_contains($result['html'],'Discussion 2')===($context==='post') &&
                        str_contains($result['html'],'data-load-video=')===($context==='post'),'only forum preview resolves allowed links');
                }
                configure('embed_youtube','0');
                $shown=$guest->request('?p=topic&id=1');
                check(!str_contains($shown,'data-load-video=') && !str_contains($guest->headers,'www.youtube-nocookie.com'),
                    'disabling videos removes player prompts and frame permission');
                foreach (['downloads','events'] as $page) {
                    $shown=$guest->request('?p='.$page.'&id=1');
                    check(!str_contains($shown,'data-load-video=') && !str_contains($guest->headers,'youtube-nocookie.com'),
                        'disabled player and CSP on '.$page);
                }
            });
        }
        check(value('SELECT body FROM posts WHERE id=1')===$body,'previews preserve original text');
        verifyDatabase();
        echo "Forum link cards, board visibility, YouTube click-to-load and preview checks passed.\n";
    } finally {
        [$db,$boards]=$previous;
        foreach ($env as $key=>$v) putenv($v===false?$key:$key.'='.$v);
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    embedTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
