<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }

// Exercise the renderer through the authenticated endpoint, including output headers.
function editorTestPreview(TestClient $actor,string $text,string $context='post'): string {
    $json=$actor->action('editor-preview',['context'=>$context,'body'=>$text],200);
    check(stripos($actor->headers,'Content-Type: application/json')!==false,'editor preview uses JSON');
    check(stripos($actor->headers,'Cache-Control: private, no-store')!==false,'preview is private and uncached');
    $payload=json_decode($json,true,flags:JSON_THROW_ON_ERROR);
    check(array_keys($payload)===['html'] && is_string($payload['html']),'preview returns only the rendered fragment');
    return $payload['html'];
}

function editorTestRendering(TestClient $actor): void {
    $cases=[
        '++Underlined++ and C++'=>'<u>Underlined</u> and C++',
        '++<sample>++'=>'<u>&lt;sample&gt;</u>',
        '**Strong** *quiet* _note_ ~~old~~ ***both***'=>'<strong>Strong</strong> <em>quiet</em> <em>note</em> <del>old</del> <strong><em>both</em></strong>',
        "# Title\r\n## Part\r### Detail"=>"<h2>Title</h2>\n<h3>Part</h3>\n<h4>Detail</h4>",
        "- One\n* Two\n+ **Three**\n1. Four\n2) Five"=>"<ul><li>One</li><li>Two</li><li><strong>Three</strong></li></ul>\n<ol><li>Four</li><li>Five</li></ol>",
        "> Person wrote:\n> _Hello_ 😀\n\nThanks"=>"<blockquote>Person wrote:\n<em>Hello</em> 😀</blockquote>\n\nThanks",
        '`**plain** <b>`'=>'<code>**plain** &lt;b&gt;</code>',
        "```php\n  <b>\n# Heading\nhttps://example.test\n```"=>"<pre><code>  &lt;b&gt;\n# Heading\nhttps://example.test</code></pre>",
        "‵‵‵\n> quote\n‵‵‵"=>"<pre><code>&gt; quote</code></pre>",
        "```\n**unclosed**"=>"<pre><code>**unclosed**</code></pre>",
        '[**News**](https://example.test/path?a=1&b=2)'=>'<a href="https://example.test/path?a=1&amp;b=2" rel="ugc nofollow noreferrer"><strong>News</strong></a>',
        'See http://example.test/faq(2).'=>'See <a href="http://example.test/faq(2)" rel="ugc nofollow noreferrer">http://example.test/faq(2)</a>.',
        '<i>text</i> & "more"'=>'&lt;i&gt;text&lt;/i&gt; &amp; &quot;more&quot;',
        'plain_file_name and *unfinished'=>'plain_file_name and *unfinished',
        '[label](file:///notes.txt)'=>'[label](file:///notes.txt)',
        'https://user@example.test/'=>'https://user@example.test/',
    ];
    foreach ($cases as $input=>$expected) {
        check(editorTestPreview($actor,$input)===$expected,'rendered text for '.substr($input,0,48));
    }
    $rendered=editorTestPreview($actor,'[https://example.test/](https://example.test/x) <img src="image.png">');
    check(substr_count($rendered,'<a ')===1 && !str_contains($rendered,'<img'),'no nested links or embedded images');
    $actor->action('editor-preview',['body'=>str_repeat('a',50001)],422);
    $actor->action('editor-preview',['body'=>str_repeat('a',30001),'context'=>'message'],422);
    check(!value('SELECT COUNT(*) FROM posts') && !value('SELECT COUNT(*) FROM messages'),'preview never publishes');
}

function editorTestForms(TestClient $actor,TestClient $guest): void {
    $new=$actor->request('?p=new&id=1');
    check(str_contains($new,'editor.css') && str_contains($new,'editor.js'),'composer styles and script linked');
    foreach (['app.js','editor.css','editor.js'] as $asset) {
        check($guest->request($asset)===file_get_contents(__DIR__.'/'.$asset),'served '.$asset.' matches the release source');
    }
    check(str_contains($new,'data-boards="1"') && str_contains($new,'data-save-key='),'only a writable public forum can save a tab draft');
    check(str_contains($new,'data-keep>') && !str_contains($new,'data-keep checked'),'tab drafts are opt-in');
    check(str_contains($new,'aria-label="Publish topic"') && str_contains($new,'name="attachment[]"'),'new topic text and file inputs available without script');
    check(str_contains($new,'data-mode="source"') && str_contains($new,'class="compose-expand"'),'source and expanded writing modes');
    check(str_contains($new,'class="compose-shortcuts" aria-haspopup="dialog" aria-keyshortcuts="Control+/ Meta+/"')
        && str_contains($new,'<dialog class="compose-keys" aria-label="Keyboard shortcuts">'),'accessible editor keyboard guide');
    check(substr_count($new,'aria-keyshortcuts="Control+')===9,'eight formatting and history shortcuts plus the guide');
    foreach (['bold','italic','underline','strike','heading','subhead','bullets','numbers','quote','inline','code','link','emoji','undo','redo','clear'] as $tool) {
        check((bool)preg_match('/<button type="button" data-tool="'.$tool.'" title="[^"]+" aria-label="[^"]+"/',$new),'accessible '.$tool.' control');
    }
    $text="**Welcome**\n\n- One\n- Two\n\nWelcome <friend> & team";
    $preview=editorTestPreview($actor,$text);
    $actor->action('create',['title'=>'Editor sample','board'=>1,'body'=>$text]);
    $topic=$actor->request($actor->location);
    check(str_contains($topic,'<div class="body">'.$preview.'</div>'),'published topic equals preview');
    check(str_contains($topic,'data-quote="1"') && str_contains($topic,'aria-label="Post reply"'),'quote action and reply editor');
    check(str_contains($topic,'data-reply-jump href="#reply"') && str_contains($topic,'class="badge topic-starter"'),'reply jump and topic author marker');
    check(str_contains($topic,'class="plain copy-post"') && str_contains($topic,'href="?p=jump&amp;id=1">#1</a>'),'post controls keep a usable permalink without JavaScript');
    check(str_contains($topic,'data-save-key=') && str_contains($topic,'name="attachment[]"'),'public reply has drafts and attachments');
    $public=$guest->request('?p=topic&id=1');
    check(!str_contains($public,'data-composer') && !str_contains($public,'data-reply-jump'),'guest has no reply form or editor shortcut');
    foreach ([$public,$guest->request('?p=login'),$actor->request('?p=board&id=1'),$actor->request()] as $reading) {
        check(!str_contains($reading,'src="editor.js?') && str_contains($reading,'src="app.js?') &&
            str_contains($reading,'editor.css?'),'reading pages keep video and post formatting without composer code');
    }
    foreach ([$new,$topic] as $page) {
        $head=explode('</head>',$page,2)[0];
        check(substr_count($page,'src="editor.js?')===1 && str_contains($head,'src="editor.js?') &&
            strpos($head,'src="app.js?')<strpos($head,'src="editor.js?'),'composer receives one script after the reader script');
    }
    query('UPDATE topics SET locked=1 WHERE id=1');
    try {
        $locked=$actor->request('?p=topic&id=1');
        check(!str_contains($locked,'data-composer') && !str_contains($locked,'src="editor.js?'),'locked topics skip the editor for members who cannot reply');
    } finally {
        query('UPDATE topics SET locked=0 WHERE id=1');
    }
    $reply="> Welcome\n\nThanks **again**";
    $actor->action('reply',['id'=>1,'body'=>$reply]);
    check(value('SELECT body FROM posts WHERE id=2')===$reply,'reply stores original markup');
    check(str_contains($guest->request('?p=activity'),'href="?p=jump&amp;id=2" title="Latest post"'),'last activity links to the visible reply');
    query('UPDATE posts SET hidden=1 WHERE id=2');
    try {
        $activity=$guest->request('?p=activity');
        check(str_contains($activity,'href="?p=jump&amp;id=1" title="Latest post"') && !str_contains($activity,'jump&amp;id=2'),'withheld reply excluded from activity shortcuts');
    } finally {
        query('UPDATE posts SET hidden=0 WHERE id=2');
    }
    $edit=$actor->request('?p=edit&id=1');
    check(str_contains($edit,'aria-label="Save changes"') && str_contains($edit,htmlspecialchars($text,ENT_QUOTES,'UTF-8').'</textarea>'),'edit form retains escaped input');
    check(!str_contains($edit,'data-save-key=') && !str_contains($edit,'name="attachment[]"'),'edits exclude drafts and new files');
    $actor->action('edit',['id'=>1,'body'=>'~~Changed~~']);
    check(str_contains($actor->request($actor->location),'<del>Changed</del>'),'edits use the same formatting');
    $actor->action('create',['board'=>3,'title'=>'Private category','body'=>'Hidden by parent category']);
    $private=$actor->request($actor->location);
    check(str_contains($private,'aria-label="Post reply"') && !str_contains($private,'data-save-key='),'private parent prevents browser drafts in a public child');
    $guest->request('?p=topic&id=2',null,404);
    $home=$guest->request();
    check(str_contains($home,'class="plain forum-fold"') && !str_contains($home,'Show forums in Private'),'only visible categories supply fold controls');
    check(!str_contains($guest->request('?p=activity'),'Private category'),'no activity shortcut through a restricted parent');

    $compose=$actor->request('?p=compose&id=2');
    $letter="**Private note**\n`draft`";
    $expected=editorTestPreview($actor,$letter,'message');
    check(!value('SELECT COUNT(*) FROM threads'),'message preview creates no conversation');
    $actor->action('send',['recipient'=>2,'title'=>'Test subject','body'=>$letter]);
    $thread=$actor->request($actor->location);
    check(str_contains($thread,'<div class="body">'.$expected.'</div>'),'private message equals preview');
    check(str_contains($thread,'data-message-quote="1"'),'private message quote action');
    foreach (['Send message'=>$compose,'Send reply'=>$thread] as $label=>$form) {
        check(substr_count($form,'src="editor.js?')===1,'private composer includes the editor for '.$label);
        check(str_contains($form,'aria-label="'.$label.'"') && str_contains($form,'data-context="message"'),'private composer for '.$label);
        check((bool)preg_match('/<textarea name="body"[^>]*maxlength="30000"[^>]*autocomplete="off"/',$form),'private body limit and autocomplete for '.$label);
        check(!str_contains($form,'data-keep') && !str_contains($form,'data-save-key') && !str_contains($form,'name="attachment[]"'),'no private draft or file controls for '.$label);
    }
    $actor->action('send',['id'=>1,'body'=>'> Private note']);
    check(str_ends_with($actor->location,'#message-2') && str_contains($actor->request($actor->location),'<blockquote>Private note</blockquote>'),'private reply opens at its rendered quote');
}

// A member discussing markup and configuration names should see their exact
// examples in a post, in a quote and in a search, including literal % and _.
function editorTestLiteralText(TestClient $writer,TestClient $guest): void {
    $beforeTopics=rows('SELECT * FROM topics ORDER BY id');
    $beforePosts=rows('SELECT * FROM posts ORDER BY id');
    $beforeMessages=rows('SELECT * FROM messages ORDER BY id');
    $beforeAccounts=rows('SELECT id,name,role,blocked,version FROM users ORDER BY id');
    $title=<<<'TITLE'
O'Brien's "Arcade" preset (50%_wide) & <kbd>Start</kbd>
TITLE;
    $body=<<<'TEXT'
The manual says <mark>Save & exit</mark>. Is John's "cabinet_A" profile at 75%?
TEXT;
    $excerpt=<<<'TEXT'
I'd use "Player 1" & <small>Original size</small>.
TEXT;
    $reply="> Reader wrote:\n> ".$excerpt."\n\nThanks!";
    $escaped=static fn(string $s): string=>htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $quoteHtml="<blockquote>Reader wrote:\n".$escaped($excerpt)."</blockquote>\n\nThanks!";
    check(editorTestPreview($writer,$body)===$escaped($body),'preview preserves literal markup and punctuation');
    check(editorTestPreview($writer,$reply)===$quoteHtml,'only the requested blockquote is rendered');
    $writer->action('create',['board'=>1,'title'=>$title,'body'=>$body]);
    $id=value('SELECT id FROM topics WHERE title=? AND board=1 AND author=1',[$title]);
    check($id && value('SELECT title FROM topics WHERE id=?',[$id])===$title,'title stored as supplied');
    $writer->action('reply',['id'=>$id,'body'=>$reply]);
    $stored=rows('SELECT body FROM posts WHERE topic=? ORDER BY created,id',[$id]);
    check(array_column($stored,'body')===[$body,$reply],'literal post and quote stored exactly once without HTML encoding');
    foreach ([$writer,$guest] as $visitor) {
        $html=$visitor->request('?p=topic&id='.$id);
        check(str_contains($html,'<h1>'.$escaped($title).'</h1>'),'literal topic heading');
        check(str_contains($html,'<div class="body">'.$escaped($body).'</div>'),'literal post body');
        check(str_contains($html,'<div class="body">'.$quoteHtml.'</div>'),'literal markup inside rendered quote');
        foreach (['<kbd>Start</kbd>','<mark>Save & exit</mark>','<small>Original size</small>'] as $tag) {
            check(!str_contains($html,$tag),'examples do not become elements');
        }
        foreach ([$title,$body,$excerpt,'50%_wide','cabinet_A'] as $term) {
            $search=$visitor->request('?p=search&q='.rawurlencode($term));
            check(str_contains($search,'value="'.$escaped($term).'" required>'),'search box safely retains the query');
            check(str_contains($search,'href="?p=topic&amp;id='.$id.'">'.$escaped($title).'</a>'),'literal search finds the correct topic');
        }
        foreach (['50%_ide','cabinet__'] as $missing) {
            $search=$visitor->request('?p=search&q='.rawurlencode($missing));
            check(str_contains($search,'No topics found.') && !str_contains($search,'href="?p=topic&amp;id='.$id.'"'),'percent and underscore never expand as wildcards');
        }
    }
    check(rows('SELECT * FROM topics WHERE id<>? ORDER BY id',[$id])===$beforeTopics,'unrelated topics unchanged');
    check(rows('SELECT * FROM posts WHERE topic<>? ORDER BY id',[$id])===$beforePosts,'unrelated posts unchanged');
    check(rows('SELECT * FROM messages ORDER BY id')===$beforeMessages,'private conversations unchanged');
    check(rows('SELECT id,name,role,blocked,version FROM users ORDER BY id')===$beforeAccounts &&
        value('SELECT role FROM users WHERE id=1')==='member','accounts and member privileges unchanged');
}

function editorWatchTests(TestClient $actor,TestClient $guest): void {
    $key=static function(string $html): array {
        check(preg_match('/data-watch="([a-f0-9]{64})" data-latest="(\d+)"/',$html,$m)===1,'discussion cursor');
        return [$m[1],$m[2]];
    };
    $poll=static function(TestClient $viewer,string $path,array $marker,int $expected,bool|string $load=false,bool $viewed=false): string {
        $ch=curl_init($viewer->origin.'/'.$path);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_COOKIE=>$viewer->cookie,CURLOPT_PROXY=>'',
            CURLOPT_TIMEOUT=>10,CURLOPT_HTTPHEADER=>['X-CommunityEx-Watch: '.$marker[0],'X-CommunityEx-After: '.$marker[1],
                'X-CommunityEx-Load: '.(is_string($load)?$load:(int)$load),'X-CommunityEx-Viewed: '.(int)$viewed]]);
        $response=curl_exec($ch);
        check(is_string($response) && curl_getinfo($ch,CURLINFO_RESPONSE_CODE)===$expected,'discussion poll '.$path.' '.$expected);
        return $response;
    };
    $thread='?p=inbox&id=1';
    $topic='?p=topic&id=1';
    $send=static function(string $action,string $watch,int $status,string $csrf,string $body) use($actor): array {
        $ch=curl_init($actor->origin.'/');
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_COOKIE=>$actor->cookie,CURLOPT_PROXY=>'',
            CURLOPT_TIMEOUT=>10,CURLOPT_HTTPHEADER=>['X-CommunityEx-Reply: '.$watch],
            CURLOPT_POSTFIELDS=>['action'=>$action,'id'=>'1','csrf'=>$csrf,'body'=>$body]]);
        $json=curl_exec($ch);
        check(curl_getinfo($ch,CURLINFO_RESPONSE_CODE)===$status && str_starts_with((string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE),'application/json'),
            'JSON reply status '.$status.' for '.$action);
        return json_decode($json,true,flags:JSON_THROW_ON_ERROR);
    };
    $writer=$key($actor->request($topic));
    $conversation=$key($actor->request($thread));
    $total=value('SELECT COUNT(*) FROM posts');
    $send('reply',$conversation[0],403,$actor->csrf,'Wrong stream');
    $send('reply',$writer[0],403,'expired','Old page');
    $send('reply',$writer[0],422,$actor->csrf,'');
    check($total===value('SELECT COUNT(*) FROM posts'),'failed inline replies do not write');
    foreach (['reply'=>[$writer,$topic,'post'],'send'=>[$conversation,$thread,'message']] as $action=>[$marker,$path,$prefix]) {
        $text='Submitted inline to '.$prefix;
        $result=$send($action,$marker[0],200,$actor->csrf,$text);
        check(preg_match('/#'.$prefix.'-([0-9]+)$/D',$result['next'],$match)===1,'committed reply destination');
        $fragment=json_decode($poll($actor,$path,[$marker[0],$match[1]],200,'posted'),true)['html'];
        check(substr_count($fragment,$text)===1 && str_contains($fragment,'id="'.substr($match[0],1).'"') &&
            !str_contains($fragment,'data-composer'),'one in-place reply, including at the same cursor');
    }
    $conversation=$key($actor->request($thread));
    $public=$key($guest->request($topic));
    $visits=value('SELECT views FROM topics WHERE id=1');
    $poll($guest,$topic,$public,204);
    $poll($actor,$thread,$public,403);
    $poll($guest,$thread,$conversation,403,true);
    $poll($actor,$thread,[$conversation[0],'invalid'],400);
    add('posts',['topic'=>1,'author'=>2,'created'=>time()+1,'body'=>'Withheld during review','hidden'=>2]);
    $poll($guest,$topic,$public,204);
    add('posts',['topic'=>1,'author'=>2,'created'=>time()+2,'body'=>'Fresh topic reply']);
    check(json_decode($poll($guest,$topic,$public,200),true)===['page'=>1],'poll returns only the page number');
    $fragment=json_decode($poll($guest,$topic,$public,200,true),true)['html'];
    check(str_contains($fragment,'Fresh topic reply') && !str_contains($fragment,'Withheld during review') &&
        !str_contains($fragment,'data-composer') && $visits===value('SELECT views FROM topics WHERE id=1'),'no hidden posts or added views');
    $poll($guest,$topic,$key($fragment),204);
    query('UPDATE topics SET hidden=1 WHERE id=1');
    $poll($guest,$topic,$public,404,true);
    query('UPDATE topics SET hidden=0 WHERE id=1');
    $uid=(int)value("SELECT id FROM users WHERE name='writer'");
    query('UPDATE participants SET seen=0 WHERE thread=1 AND user=?',[$uid]);
    add('messages',['thread'=>1,'author'=>2,'created'=>time()+2,'body'=>'New private response']);
    $poll($actor,$thread,$conversation,200);
    check(!value('SELECT seen FROM participants WHERE thread=1 AND user=?',[$uid]),'poll preserves unread messages');
    $offscreen=json_decode($poll($actor,$thread,$conversation,200,'background'),true)['html'];
    check(!value('SELECT seen FROM participants WHERE thread=1 AND user=?',[$uid]),'offscreen appends preserve unread messages');
    $poll($actor,$thread,$conversation,200,false,true);
    check(!value('SELECT seen FROM participants WHERE thread=1 AND user=?',[$uid]),'older visible cursor cannot acknowledge a newer message');
    $poll($actor,$thread,$key($offscreen),204,false,true);
    check((bool)value('SELECT seen FROM participants WHERE thread=1 AND user=?',[$uid]),'reaching the newest displayed message updates its receipt');
    query('UPDATE participants SET seen=0 WHERE thread=1 AND user=?',[$uid]);
    $messages=json_decode($poll($actor,$thread,$conversation,200,true),true)['html'];
    check(str_contains($messages,'New private response') && value('SELECT seen FROM participants WHERE thread=1 AND user=?',[$uid]),
        'reading fresh private messages marks the visible page');
    // Fill a page, then receive two messages with interleaved attachment IDs.
    // Neither the lookahead nor a different conversation may supply files.
    $cursor=$key($messages);
    $stamp=time()+10;
    for ($i=(int)value('SELECT COUNT(*) FROM messages WHERE thread=1');$i<PAGE;$i++)
        $boundary=add('messages',['thread'=>1,'author'=>2,'created'=>$stamp,'body'=>'Filler']);
    $first=add('messages',['thread'=>1,'author'=>2,'created'=>$stamp,'body'=>'First on next page']);
    $other=add('threads',['title'=>'Another thread','updated'=>$stamp]);
    add('participants',['thread'=>$other,'user'=>2]);
    $foreign=add('messages',['thread'=>$other,'author'=>2,'created'=>$stamp,'body'=>'Private']);
    $second=add('messages',['thread'=>1,'author'=>2,'created'=>$stamp,'body'=>'Last on next page']);
    foreach ([[$first,'alpha.txt'],[$foreign,'unrelated.txt'],[$boundary,'previous.txt'],
              [$second,'gamma.txt'],[$first,'beta.txt']] as [$message,$name])
        add('files',['message'=>$message,'name'=>$name,'bytes'=>7]);
    $previous=$actor->request($thread);
    check(str_contains($previous,'previous.txt') && !str_contains($previous,'alpha.txt') &&
        !str_contains($previous,'unrelated.txt'),'first page excludes lookahead and unrelated attachments');
    $notice=json_decode($poll($actor,$thread,$cursor,200),true);
    check($notice===['page'=>2],'notification never sends attachment metadata');
    $live=json_decode($poll($actor,$thread,$cursor,200,true),true)['html'];
    foreach ([$live,$actor->request($thread.'&page=2')] as $html) {
        check(!str_contains($html,'previous.txt') && !str_contains($html,'unrelated.txt'),
            'paged and live message attachments are restricted to the visible page');
        check((bool)preg_match('~id="message-'.$first.'".*?alpha\.txt.*?beta\.txt.*?id="message-'.$second.'".*?gamma\.txt~s',$html),
            'files grouped by message in file order, even when IDs interleave');
    }
    query('DELETE FROM participants WHERE thread=1 AND user=?',[$uid]);
    $poll($actor,$thread,$conversation,404,true);
    add('participants',['thread'=>1,'user'=>$uid,'seen'=>1]);
}

function editorTests(string $dir): void {
    global $db;
    $original=$db??null;
    $site=$dir.'/editor';
    ensure(mkdir($site.'/private',0700,true),'Cannot initialize editor fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_UPLOADS'=>null,'CX_DOWNLOADS'=>null,'CX_SCREENSHOTS'=>null] as $key=>$path) {
        $restore[$key]=getenv($key);
        putenv($path===null?$key:$key.'='.$path);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php') || !is_file(__DIR__.'/public/editor.js')) child(['build']);
        $db=connect(true);
        configure('title','Editor test');
        $password=bin2hex(random_bytes(16));
        foreach (['writer','reader'] as $name) {
            add('users',['name'=>$name,'email'=>$name.'@example.test','password'=>passwordFor($password),'role'=>'member','joined'=>1]);
        }
        add('boards',['name'=>'Public','access'=>'public']);
        add('boards',['name'=>'Private','kind'=>'category','access'=>'members']);
        add('boards',['name'=>'Inside','parent'=>2,'access'=>'public']);
        add('boards',['name'=>'Read only','access'=>'public','readonly'=>1]);
        withServer($site,function(string $origin) use($password) {
            $guest=new TestClient($origin);
            $guest->request('?p=login');
            $guest->action('editor-preview',['body'=>'Preview'],403);
            $actor=new TestClient($origin);
            $actor->request('?p=login');
            $actor->action('login',['email'=>'writer@example.test','password'=>$password]);
            $actor->request('?p=settings');
            $actor->request('',['action'=>'editor-preview','body'=>'Preview','csrf'=>'expired'],403);
            editorTestRendering($actor);
            editorTestForms($actor,$guest);
            editorTestLiteralText($actor,$guest);
            editorWatchTests($actor,$guest);
        });
        verifyDatabase();
        echo "Editor previews and posting checks passed.\n";
    } finally {
        $db=$original;
        foreach ($restore as $key=>$path) putenv($path===false?$key:$key.'='.$path);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-editor-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create isolated test directory.');
    try {
        editorTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {
        clearTestDir($dir);
    }
}
