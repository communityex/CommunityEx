<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

// Every assertion uses a synthetic site. Each visitor has independent cookies.
function blocksTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/blocks-'.bin2hex(random_bytes(7));
    ensure(mkdir($site.'/private',0700,true),'Cannot initialize the block fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off',
              'CX_UPLOADS'=>null,'CX_DOWNLOADS'=>null,'CX_SCREENSHOTS'=>null,'CX_ATTACHMENT_DIR'=>null,
              'CX_SECURITY_PROFILE'=>'standard','CX_CHALLENGE_LOGIN'=>null,'CX_AUDIT_KEY'=>null,
              'CX_ADSENSE_PUBLISHER'=>null,'CX_ADS_CONSENT'=>null] as $key=>$val) {
        $restore[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        configure('title','Block fixture');
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Writer'=>'member','Reader'=>'member','Helper'=>'moderator'] as $name=>$role) {
            add('users',['name'=>$name,'role'=>$role,'email'=>strtolower($name).'@example.test','password'=>$hash,'joined'=>1]);
        }
        add('boards',['name'=>'Open','access'=>'public']);
        add('boards',['name'=>'Hidden','access'=>'admin']);
        add('boards',['name'=>'Category','access'=>'public','kind'=>'category']);
        add('teams',['name'=>'Studio']);
        add('membership',['team'=>1,'user'=>2]);
        add('collections',['name'=>'Assets','access'=>'public']);
        add('gallery_albums',['title'=>'Artwork','access'=>'public','created'=>1,'updated'=>1]);
        $pixel=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        query("INSERT INTO gallery_images(album,state,created,updated,width,height,mime,bytes,photo,thumb)
            VALUES(1,'published',1,1,1,1,'image/png',?,CAST(? AS BLOB),CAST(? AS BLOB))",[strlen($pixel),$pixel,$pixel]);
        foreach ([1,2] as $id) {
            add('topics',['board'=>$id,'author'=>1,'title'=>'Board headline '.$id,'created'=>1,'updated'=>1]);
            add('posts',['topic'=>$id,'author'=>1,'body'=>'Opening message','created'=>1]);
        }
        withServer($site,static function(string $origin) use ($password): void {
            $login=static function(string $name) use ($origin,$password): TestClient {
                $client=new TestClient($origin);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request();
                return $client;
            };
            $guest=new TestClient($origin);
            $owner=$login('owner');
            $writer=$login('writer');
            $reader=$login('reader');
            $mod=$login('helper');
            $sidebar=static function(string $html): string {
                return preg_match('~<aside class="stack" aria-label="Community sidebar">(.*?)</aside>~s',$html,$m)?$m[1]:'';
            };
            $act=static function(string $kind,int $id,array $data=[],int $status=303) use ($owner): void {
                $owner->action('block-'.$kind,$data+['id'=>$id,'revision'=>setting('sidebar_revision','1')],$status);
            };
            $layout=static fn():array=>json_decode(setting('sidebar_blocks'),true,8,JSON_THROW_ON_ERROR);
            $home=$sidebar($guest->request());
            $board='?p=board&id=1';
            check(str_contains($home,'Latest activity') && str_contains($home,'Upcoming Events') &&
                str_contains($home,'Member Statistics') && str_contains($home,'Top Downloads'),'All four initial panels');
            check(str_contains($home,'title="All time" aria-current="true"'),'Initial period is all time');
            check($sidebar($guest->request($board))==='','Forum sidebar starts disabled');
            check(str_contains($home,'Board headline 1') && !str_contains($home,'Board headline 2') &&
                str_contains($sidebar($owner->request()),'Board headline 2'),'Activity panel respects existing forum audiences');
            foreach ([$guest,$writer,$mod] as $visitor) {
                $visitor->request('?p=blocks',null,403);
                $visitor->action('block-toggle',['id'=>1,'revision'=>'1'],403);
            }
            $adminList=$owner->request('?p=blocks');
            check(str_contains($adminList,'New text block') && str_contains($adminList,'4 of 4 enabled'),'Administrator block list');
            check(str_contains($owner->request('?p=blocks&id=3'),'Default download period'),'Period form');
            check(str_contains($owner->request('?p=blocks&add=text'),'Group · Studio'),'Available groups');
            $owner->request('',['action'=>'block-toggle','id'=>1,'revision'=>'1'],403);
            $act('move',1,['direction'=>'up'],422);
            $act('copy',1,[],422);
            $act('delete',1,['confirm'=>'on'],422);
            $act('toggle',99,[],404);
            $basic=['title'=>'Featured & <new>','audience'=>'everyone','placement'=>'both','position'=>1,'enabled'=>'on'];
            foreach (['period'=>'90','placement'=>'other','position'=>6,'audience'=>'group-5','title'=>str_repeat('A',101)] as $field=>$bad) {
                $act('save',3,[$field=>$bad]+$basic+['period'=>'30'],422);
            }
            check(setting('sidebar_blocks')==='' && setting('sidebar_revision','1')==='1','Invalid saves do not alter settings');
            $act('save',3,$basic+['period'=>'30']);
            $act('toggle',3,['revision'=>'1'],409);
            check(setting('block_download_period')==='30' && array_column($layout(),'id')===[3,1,2,4],'Position and default period persisted');
            $home=$sidebar($guest->request());
            check(strpos($home,'Featured &amp; &lt;new&gt;')<strpos($home,'Latest activity') &&
                str_contains($home,'title="Last 30 days" aria-current="true"'),'Escaped title, live order and period');
            $forum=$sidebar($guest->request($board.'&period=today'));
            check(str_contains($forum,'title="Today" aria-current="true"') && !str_contains($forum,'Latest activity')
                && setting('block_download_period')==='30','Visitor can switch period without editing the default');
            $act('move',3,['direction'=>'down']);
            check(array_column($layout(),'id')===[1,3,2,4],'Down arrow');
            $act('move',3,['direction'=>'up']);
            check(array_column($layout(),'id')===[3,1,2,4],'Up arrow');
            $custom=['title'=>'Group bulletin','body'=>'**News** <b>literal</b> [Docs](https://example.org) [local](file:///example)',
                'placement'=>'board','audience'=>'group-1','position'=>1,'enabled'=>'on'];
            $act('save',0,['body'=>' ']+$custom,422);
            $act('save',0,['body'=>str_repeat('A',4001)]+$custom,422);
            $act('save',0,$custom);
            $private=$sidebar($writer->request($board));
            check(str_contains($private,'Group bulletin') && str_contains($private,'<strong>News</strong>') &&
                str_contains($private,'&lt;b&gt;literal&lt;/b&gt;') && str_contains($private,'href="https://example.org"') &&
                !str_contains($private,'href="file:'),'Formatted text, literal HTML and safe links');
            check(!str_contains($writer->request(),'Group bulletin') && str_contains($writer->request('?p=board&id=3'),'Group bulletin'),
                'Opt-in placement on forum pages and categories');
            foreach ([$guest,$reader,$owner,$mod] as $visitor) {
                check(!str_contains($visitor->request($board),'Group bulletin'),'A group block requires actual membership');
            }
            check(str_contains($owner->request('?p=blocks&id=5'),'Saved text preview'),'Owner can edit and preview');
            $act('copy',5);
            check($owner->location==='?p=blocks&id=6' && $layout()[1]['enabled']===false &&
                !str_contains($writer->request($board),'Group bulletin (copy)'),'Copied text is hidden');
            $act('delete',6,[],422);
            $act('delete',6,['confirm'=>'on']);
            check(count($layout())===5,'Confirmed removal of copied block');
            $visitors=[$guest,$reader,$mod,$owner];
            foreach (['everyone'=>[0,1,2,3],'guests'=>[0],'members'=>[1,2,3],'staff'=>[2,3],'admin'=>[3]] as $audience=>$allowed) {
                $act('save',5,['placement'=>'both','audience'=>$audience]+$custom);
                foreach ($visitors as $index=>$visitor) {
                    check(str_contains($sidebar($visitor->request()),'Group bulletin')===in_array($index,$allowed,true),
                        'Visibility by audience '.$audience.' for visitor '.$index);
                }
            }
            $act('save',5,['placement'=>'both','audience'=>'everyone','enabled'=>'']+$custom);
            foreach ([1,2,3,4] as $id) $act('toggle',$id);
            $plain=$guest->request();
            check(!str_contains($plain,'aria-label="Community sidebar"') && !str_contains($plain,'class="columns"'),
                'No blank sidebar column when all blocks are hidden');
            $act('reset',0,['confirm'=>'on'],422);
            configure('sidebar_blocks','[{"kind":"text","body":"private draft"}]');
            check($sidebar($guest->request())==='' && str_contains($owner->request('?p=blocks'),'Restore defaults'),
                'Incomplete configuration fails closed');
            $act('reset',0,['confirm'=>'on']);
            check(count($layout())===4 && setting('block_download_period')==='all','Explicit recovery restores initial layout');

            // Direct sponsors are local content. All artwork and visibility
            // are rechecked on every page and only a deliberate link is live.
            check(str_contains($owner->request('?p=blocks&add=sponsor'),'HTTPS destination'),'Sponsor form');
            $owner->request('?p=blocks&add=other',null,404);
            $act('save',0,['kind'=>'other']+$custom,422);
            $today=gmdate('Y-m-d');
            $sponsor=['kind'=>'sponsor','title'=>'The <Market>','body'=>'Summer <b>fair</b> https://example.test/plain',
                'destination'=>'https://example.test/visit?a=1&b=2','photo'=>'1','start'=>$today,'end'=>$today,
                'audience'=>'guests','placement'=>'both','enabled'=>'on','position'=>1];
            foreach (['http://example.test','//example.test','https://name@example.test','file:///example'] as $url) {
                $act('save',0,['destination'=>$url]+$sponsor,422);
            }
            $act('save',0,['start'=>'2024-02-30']+$sponsor,422);
            $act('save',0,['end'=>'2019-01-01','start'=>'2020-01-01']+$sponsor,422);
            $act('save',0,['photo'=>'999']+$sponsor,422);
            $act('save',0,$sponsor);
            $sponsorHtml=$sidebar($guest->request());
            $photo='?p=gallery-file&amp;id=1&amp;size=thumb';
            check(str_contains($sponsorHtml,'>Sponsored<') && str_contains($sponsorHtml,'The &lt;Market&gt;')
                && str_contains($sponsorHtml,'Summer &lt;b&gt;fair&lt;/b&gt;') && !str_contains($sponsorHtml,'href="https://example.test/plain"')
                && str_contains($sponsorHtml,'rel="sponsored nofollow noopener noreferrer" href="https://example.test/visit?a=1&amp;b=2"')
                && str_contains($sponsorHtml,$photo),'Inclusive sponsor dates, literal text and one HTTPS link');
            check(!str_contains($writer->request(),'>Sponsored<') && str_contains($guest->request($board),'>Sponsored<'),
                'Sponsor audience and placement');
            check(str_contains($owner->request('?p=blocks&id=5'),'Saved sponsor preview'),'Saved sponsor preview');
            $act('save',5,['audience'=>'everyone']+$sponsor);
            query("UPDATE gallery_albums SET access='members' WHERE id=1");
            check(!str_contains($sidebar($guest->request()),$photo) && !str_contains($sidebar($owner->request()),$photo),
                'Private gallery photo disappears even for privileged viewers');
            $act('save',5,$sponsor,422);
            query("UPDATE gallery_albums SET access='public',archived=1 WHERE id=1");
            check(!str_contains($sidebar($owner->request()),$photo),'Archived album excluded');
            query('UPDATE gallery_albums SET archived=0 WHERE id=1');
            query("UPDATE gallery_images SET state='hidden' WHERE id=1");
            check(!str_contains($sidebar($owner->request()),$photo),'Hidden photo excluded');
            $act('save',5,['photo'=>'','start'=>'2099-01-01','end'=>'']+$sponsor);
            check(!str_contains($guest->request(),'>Sponsored<') && str_contains($owner->request('?p=blocks'),'Starts 2099-01-01 UTC'),
                'Future placements stay hidden');
            $act('save',5,['photo'=>'','start'=>'','end'=>'2000-01-01']+$sponsor);
            check(!str_contains($guest->request(),'>Sponsored<') && str_contains($owner->request('?p=blocks'),'Ended 2000-01-01 UTC'),
                'Past placements stay hidden');
            $act('save',5,['photo'=>'','start'=>'','end'=>'','destination'=>'']+$sponsor);
            check(str_contains($guest->request(),'>Sponsored<') && !str_contains($guest->request(),'rel="sponsored'),
                'Sponsor may omit dates, artwork and link');
            $act('delete',5,['confirm'=>'on']);

            $adForm=$owner->request('?p=blocks&add=adsense');
            check(str_contains($adForm,'AdSense ad slot ID') && !str_contains($adForm,'name="body"'),'Numeric ad slot editor only');
            $slot=['kind'=>'adsense','title'=>'Internal unit name','slot'=>'0012345678','position'=>1,
                'audience'=>'guests','placement'=>'both','enabled'=>'on'];
            foreach (['','123','00000123456','123456789a'] as $invalid) $act('save',0,['slot'=>$invalid]+$slot,422);
            $act('save',0,['audience'=>'staff']+$slot,422);
            $act('save',0,$slot+['body'=>'Ignored field']);
            check($layout()[0]['slot']==='0012345678' && $layout()[0]['body']==='','Slot retains leading zeros and accepts no ad markup');
            foreach ([$guest->request(),$guest->request($board),$owner->request()] as $html) {
                check(!str_contains($html,'0012345678') && !str_contains($html,'Internal unit name')
                    && !str_contains($html,'adsbygoogle') && !str_contains($html,'<h2>Advertisements</h2>'),
                    'No network ad markup or blank container by default');
            }
            $act('delete',5,['confirm'=>'on']);
            check(count($layout())===4,'Custom advertising can be removed');
        });
        verifyDatabase();
        echo "Sidebar ordering, audiences, sponsor dates, privacy, ad slots and recovery passed.\n";
    } finally {
        $db=$old;
        foreach ($restore as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-blocks-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create a temporary block fixture.');
    try {
        blocksTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
