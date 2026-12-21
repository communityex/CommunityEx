<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404);exit; }
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) require_once __DIR__.'/tests.php';

// Exercise real package administration in a temporary installation. Activity
// checks count indicators in posts, independent of avatars in the site header.
function readerAddonsTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/reader-addons-'.bin2hex(random_bytes(9));
    ensure(mkdir($site,0700),'Unable to create reader fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site,'CX_LOCAL_ONLY'=>'1','CX_DB_DRIVER'=>'sqlite','CX_CAPTCHA_MODE'=>'off',
        'CX_SECURITY_PROFILE'=>'standard','CX_HTTPS'=>null,'CX_ADDONS_OFF'=>null,'CX_CHALLENGE_LOGIN'=>null,
        'CX_AUDIT_KEY'=>null] as $name=>$value) {
        $restore[$name]=getenv($name);
        putenv($value===null?$name:$name.'='.$value);
    }
    try {
        $db=connect(true);
        $secret=bin2hex(random_bytes(24));
        $hash=passwordFor($secret);
        $now=time();
        foreach (['owner'=>'admin','reader'=>'member'] as $name=>$role)
            add('users',['name'=>$name,'email'=>$name.'@example.test','role'=>$role,'password'=>$hash,'joined'=>1,'public_stats'=>0]);
        add('boards',['name'=>'Studio','access'=>'public']);
        add('topics',['board'=>1,'author'=>1,'title'=>'Reader checks','created'=>1,'updated'=>10]);
        $sample='[spoiler]Result[/spoiler] [mark]Gold[/mark] [kbd]Alt[/kbd] x[sup]2[/sup]';
        foreach (['recent'=>[],'withheld'=>['public_stats'=>0],'blocked'=>['blocked'=>1],'unlisted'=>['listed'=>0],
            'past'=>['seen'=>1],'future'=>['seen'=>$now+7200],'migrated'=>['seen'=>$now-60]] as $name=>$attrs) {
            $id=add('users',$attrs+['name'=>$name,'joined'=>1,'seen'=>$now-10,'public_stats'=>1]);
            add('posts',['topic'=>1,'author'=>$id,'created'=>$id,'body'=>$id===3?$sample:'Another post']);
            if ($name==='migrated') add('legacy',['kind'=>'members','source_id'=>(string)$id,'local_id'=>$id,'original'=>'{}']);
        }
        add('imports',['source'=>'fixture','version'=>5,'digest'=>str_repeat('a',64),'completed'=>$now-30]);
        withServer($site,static function(string $origin) use($secret,$sample): void {
            $login=static function(string $name) use($origin,$secret): TestClient {
                $client=new TestClient($origin,false);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$secret]);
                $client->request();
                return $client;
            };
            $owner=$login('owner');
            $reader=$login('reader');
            $guest=new TestClient($origin,false);
            $owner->unlockAdmin($secret);
            $manage=static function(string $id,string $op,array $set=[]) use($owner): void {
                $html=$owner->request('?p=addons');
                preg_match_all('~<form\b[^>]*>.*?</form>~s',$html,$forms);
                foreach ($forms[0] as $form) {
                    if (!str_contains($form,'name="action" value="addon-'.$op.'"') ||
                        !str_contains($form,'name="addon" value="'.$id.'"')) continue;
                    check((bool)preg_match('/name="revision" value="([a-f0-9]+)"/',$form,$m),'settings revision');
                    $fields=['addon'=>$id,'revision'=>$m[1]];
                    if ($op==='save') {
                        $fields+=$set+['audience'=>'everyone','priority'=>'10'];
                        $manifest=json_decode(file_get_contents(__DIR__.'/addons/'.$id.'/addon.json'),true,8,JSON_THROW_ON_ERROR);
                        foreach ($manifest['settings'] as $key=>$spec) $fields+=['opt-'.$key=>$spec['default']];
                    }
                    $owner->action('addon-'.$op,$fields);
                    return;
                }
                throw new RuntimeException('Missing '.$id.' form for '.$op);
            };
            $topic='?p=topic&id=1';
            $status='member-presence';
            $kit='formatting-kit';
            $plain=$reader->request($topic);
            check(str_contains($plain,'data-reply-count') && str_contains($plain,'aria-pressed="false"'),'discussion choices');
            foreach (['follow','bookmark','like'] as $choice) {
                $fields=['csrf'=>$reader->csrf,'action'=>$choice,'id'=>'1'];
                $reader->request('',['csrf'=>'expired']+$fields+['set_to'=>'1'],403,choice:true);
                $reader->request('',$fields+['set_to'=>'x'],422,choice:true);
                foreach (['1','1','0','0'] as $desired) {
                    $result=json_decode($reader->request('',$fields+['set_to'=>$desired],choice:true),true,8,JSON_THROW_ON_ERROR);
                    check($result['action']===$choice && $result['id']===1 && $result['active']===($desired==='1')
                        && str_contains($reader->headers,'private, no-store'),'confirmed topic state on retry');
                    if ($choice==='like') check($result['reactions']===($desired==='1'?['Like 1']:[]),'only aggregate reactions returned');
                }
                $reader->action($choice,['id'=>'1']);
                $reader->action($choice,['id'=>'1']);
            }
            query('UPDATE posts SET hidden=1 WHERE id=2');
            query('UPDATE topics SET answer=2 WHERE id=1');
            check(!str_contains($reader->request($topic),'answer-link'),'hidden solution excluded from jump links');
            $reader->request('',['action'=>'like','id'=>'2','set_to'=>'1','csrf'=>$reader->csrf],404,choice:true);
            query('UPDATE posts SET hidden=0 WHERE id=2');
            check(str_contains($reader->request($topic),'answer-link'),'visible solution has a jump link');
            query('UPDATE topics SET answer=NULL WHERE id=1');
            check(str_contains($plain,$sample) && !str_contains($plain,'ax-presence') && !str_contains($plain,'compose-extras'),'all disabled initially');
            foreach ([$status,$kit] as $id) {
                $manage($id,'install');
                $manage($id,'enable');
            }
            $badge='class="ax-presence ';
            foreach ([$guest,$reader,$owner] as $who) {
                $page=$who->request($topic);
                check(substr_count($page,$badge)===1 && str_contains($page,'aria-label="Recently active"'),'only listed, current, unblocked activity');
                check(str_contains($page,'<kbd>Alt</kbd>') && str_contains($page,'<mark>Gold</mark>') && str_contains($page,'<sup>2</sup>'),'render package tags in posts');
            }
            $manage($status,'save',['audience'=>'members','opt-color'=>'blue','opt-shape'=>'diamond']);
            check(!str_contains($guest->request($topic),$badge),'members-only markers');
            check(str_contains($reader->request($topic),'ax-presence-blue ax-presence-diamond'),'custom marker');
            configure('online_visibility','off');
            check(!str_contains($reader->request($topic),$badge),'site visibility beats add-on settings');
            configure('online_visibility','all');
            $manage($status,'save',['opt-topics'=>'hide']);
            check(!str_contains($reader->request($topic),$badge),'topic placement can be turned off');
            check(str_contains($reader->request('?p=members'),$badge),'member list keeps its independent placement');
            $preview=static function(string $text,string $context='post') use ($reader): string {
                $raw=$reader->action('editor-preview',['context'=>$context,'body'=>$text],200);
                return json_decode($raw,true,flags:JSON_THROW_ON_ERROR)['html'];
            };
            $ui=$reader->request($topic);
            check(str_contains($ui,'data-tool="bb-spoiler"') && str_contains($reader->request('?p=new&id=1'),'data-tool="bb-kbd"'),'toolbar in quick and full replies');
            check(!str_contains($reader->request('?p=compose&id=1'),'compose-extras') && $preview($sample,'message')===$sample,'no action on private messages');
            check(str_contains($ui,$preview($sample)),'preview agrees with published post');
            check($preview('[B]safe [u]text[/u][/b]')==='<strong>safe <u>text</u></strong>','nested basic tags');
            check($preview('[mark]**bold**[/mark]')==='<mark><strong>bold</strong></mark>','mix with Markdown');
            check($preview('[kbd]<img>[/kbd]')==='<kbd>&lt;img&gt;</kbd>','escape markup');
            check($preview('[b]Open')==='[b]Open' && $preview('[invalid]text[/invalid]')==='[invalid]text[/invalid]','unknown and incomplete syntax');
            check($preview('`[b]code[/b]`')==='<code>[b]code[/b]</code>','protect inline code');
            check($preview("```\n[b]code[/b]\n```")==='<pre><code>[b]code[/b]</code></pre>','protect fenced code');
            check(str_contains($preview('[mark]https://example.test/path[/mark]'),'href="https://example.test/path"'),'keep closing tags out of links');
            $manage($kit,'save',['opt-order'=>'kbd, custom, mark, mark','opt-style'=>'strong','opt-caption'=>'Tips & advice','opt-basic'=>'off']);
            $new=$reader->request($topic);
            check(substr_count($new,'data-tool="bb-mark"')===1 && !str_contains($new,'data-tool="bb-spoiler"')
                && str_contains($new,'aria-label="Tips &amp; advice"') && strpos($new,'data-tool="bb-kbd"')<strpos($new,'data-tool="bb-hint"'),'button selection, order and caption escaping');
            check($preview('[hint]More[/hint] [b]off[/b]')==='<strong>More</strong> [b]off[/b]','custom alias and disabled basic syntax');
            $manage($kit,'save',['audience'=>'admin']);
            $restricted=$reader->request($topic);
            check(!str_contains($restricted,'compose-extras') && str_contains($restricted,'<kbd>Alt</kbd>'),'toolbar restriction never conceals content');
            $manage($kit,'disable');
            check($preview($sample)===$sample && value('SELECT body FROM posts WHERE id=1')===$sample,'disabling restores unchanged source');
        });
        echo "Presence privacy and editor package workflows passed.\n";
    } finally {
        $db=$old;
        foreach ($restore as $key=>$value) putenv($value===false?$key:$key.'='.$value);
        clearTestDir($site);
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    readerAddonsTests(sys_get_temp_dir());
    echo "PASS $checks reader add-on checks.\n";
}
