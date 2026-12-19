<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function postValidationTests(string $dir): void {
    global $db;
    $original=$db??null;
    $site=$dir.'/validation-'.bin2hex(random_bytes(8));
    ensure(mkdir($site.'/private',0700,true),'Cannot prepare post validation fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off',
        'CX_SECURITY_PROFILE'=>'standard','CX_CHALLENGE_LOGIN'=>null,'CX_AUDIT_KEY'=>null,
        'CX_UPLOADS'=>null,'CX_DOWNLOADS'=>null,'CX_SCREENSHOTS'=>null,'CX_ATTACHMENT_DIR'=>null] as $key=>$val) {
        $restore[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        // This fixture intentionally sends many invalid requests in one minute.
        // SearchFloodTests exercises the separate publishing budget.
        configure('flood_publish_hits','40');
        $pass=bin2hex(random_bytes(18));
        $hash=passwordFor($pass);
        foreach (['Owner'=>'admin','Reader'=>'member'] as $name=>$role) {
            add('users',['name'=>$name,'role'=>$role,'joined'=>1,'email'=>strtolower($name).'@example.test','password'=>$hash]);
        }
        add('boards',['name'=>'General','access'=>'public']);
        withServer($site,static function(string $base) use ($pass): void {
            $login=static function(string $name) use ($base,$pass): TestClient {
                $client=new TestClient($base);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$pass]);
                $client->request();
                return $client;
            };
            $admin=$login('owner');
            $reader=$login('reader');
            $topic=['board'=>1,'title'=>'Résumé','body'=>'A simple introduction.'];
            $empty=" \u{200B}\u{2060}\u{FEFF}\u{2800}\u{3164}\u{0301}\u{FE0F} ";
            foreach ([$empty,"\n \t\r\n","> ".$empty,'**'.trim($empty).'**','['.$empty.'](https://example.test/)',
                "Text\x01","Unsupported\u{202E}text",str_repeat('A',50001)] as $body) {
                $reader->action('create',['body'=>$body]+$topic,422);
            }
            foreach (['title'=>$empty,'tags'=>'discussion,'.$empty,'poll_question'=>$empty,'poll_choices'=>"Visible\n".$empty] as $field=>$value) {
                $reader->action('create',[$field=>$value]+['poll_question'=>'Choose one','poll_choices'=>"Yes\nNo"]+$topic,422);
            }
            foreach ([['title',"A\nB"],['tags',"topic\tname"],['poll_question',"question\rnext"],['tags',' , , ']] as [$field,$value])
                $admin->action('create',[$field=>$value]+$topic,422);
            check(!value('SELECT count(*) FROM topics') && !value('SELECT count(*) FROM posts') &&
                !value('SELECT count(*) FROM topic_polls'),'Invalid submissions leave no partial forum records');

            $fence=str_repeat(chr(96),3);
            $body="مرحبا بالعالم 👩🏽‍💻 भारत\n> Hello **world**\n$fence"."php\n\tif (\$a < 2) echo \"<example>\";\n$fence\n[Source](https://example.test/guide)";
            $reader->action('create',['body'=>$body,'tags'=>'café, 日本語','poll_question'=>'¿Cuál?','poll_choices'=>"Sí\r\nNo"]+$topic);
            check(value('SELECT body FROM posts')===$body && value('SELECT tags FROM topics')==='café, 日本語',
                'Source text, multilingual content and formatting remain unchanged');
            $view=$reader->request('?p=topic&id=1');
            check(str_contains($view,'<strong>world</strong>') && str_contains($view,'&lt;example&gt;') &&
                str_contains($view,'href="https://example.test/guide"') && str_contains($view,'¿Cuál?'),
                'Rendering preserves formatting and link text while escaping code');
            configure('post_min_chars','3');
            configure('post_max_chars','30');
            configure('title_min_chars','4');
            $reader->action('create',['title'=>'Hi'.$empty]+$topic,422);
            $reader->action('create',['title'=>'はい!']+$topic,422);
            $admin->action('create',['title'=>'No']+$topic,422);
            foreach (['reply','edit'] as $action) {
                foreach ([$empty,'**ab**',str_repeat('界',31),'a  b'] as $body)
                    $reader->action($action,['id'=>1,'body'=>$body],422);
            }
            check(value('SELECT count(*) FROM topics')===1 && value('SELECT count(*) FROM posts')===1,
                'Length limits also apply to replies, edits and administrators');
            $reader->action('reply',['id'=>1,'body'=>'**中文語**']);
            $reader->action('edit',['id'=>2,'body'=>str_repeat('界',30)]);
            check(value('SELECT body FROM posts WHERE id=2')===str_repeat('界',30),'Multibyte maximum is measured in characters');
            $reader->action('send',['recipient'=>1,'title'=>$empty,'body'=>'Hi'],422);
            $reader->action('send',['recipient'=>1,'title'=>'Hi','body'=>$empty],422);
            check(!value('SELECT count(*) FROM threads'),'Rejected messages do not create conversations');
            $reader->action('send',['recipient'=>1,'title'=>'Hi','body'=>'👋']);
            $reader->action('send',['id'=>1,'body'=>$empty],422);
            $reader->action('send',['id'=>1,'body'=>str_repeat('z',30001)],422);
            $reader->action('send',['id'=>1,'body'=>str_repeat('z',30000)]);
            check(value('SELECT count(*) FROM messages')===2,'Private messages retain independent limits and accept replies without subjects');
        });
        verifyDatabase();
        echo "Post, tag, poll and message validation with multilingual content passed.\n";
    } finally {
        $db=$original;
        foreach ($restore as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-validation-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create post validation fixture.');
    try {
        postValidationTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
