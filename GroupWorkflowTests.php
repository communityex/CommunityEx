<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function groupWorkflowTests(string $dir): void {
    global $db;
    $previous=$db??null;
    $site=$dir.'/group-lifecycle-'.bin2hex(random_bytes(7));
    ensure(mkdir($site,0700),'Cannot create group lifecycle fixture.');
    $env=[];
    foreach (['CX_DATA'=>$site,'CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_SECURITY_PROFILE'=>'standard',
        'CX_AUDIT_KEY'=>null,'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null] as $key=>$new) {
        $env[$key]=getenv($key);
        putenv($new===null?$key:$key.'='.$new);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        configure('seo_url','https://example.test/');
        $password=bin2hex(random_bytes(20));
        $hash=passwordFor($password);
        foreach (['owner'=>'admin','reader'=>'member','editor'=>'admin','helper'=>'moderator'] as $name=>$role)
            add('users',['name'=>$name,'role'=>$role,'email'=>$name.'@example.test','password'=>$hash,'joined'=>1]);
        add('teams',['name'=>'Production']);
        add('teams',['name'=>'Limited edition']);
        add('membership',['user'=>2,'team'=>1,'main'=>1]);
        add('membership',['user'=>2,'team'=>2]);
        add('membership',['user'=>4,'team'=>1]);
        add('group_limits',['team'=>2,'downloads'=>1,'posts'=>1]);
        add('boards',['name'=>'Lobby','kind'=>'category','access'=>'public']);
        add('boards',['name'=>'Public forum','parent'=>1,'access'=>'public']);
        add('boards',['name'=>'Studio','kind'=>'category','parent'=>1,'access'=>'groups']);
        add('grants',['board'=>3,'team'=>2]);
        add('boards',['name'=>'Studio workshop','parent'=>3,'access'=>'public']);
        foreach ([2=>'Public bulletin',4=>'Tuning bulletin'] as $board=>$title) {
            $topic=add('topics',compact('title','board')+['created'=>10,'updated'=>10,'author'=>1]);
            add('posts',compact('topic')+['body'=>'A short article about '.$title,'created'=>10,'author'=>1]);
        }
        putFile(2,'tuning.txt','Workshop attachment');
        add('site_pages',['slug'=>'tuning','title'=>'Tuning guide','body'=>'Workshop diagrams','access'=>'groups',
            'team'=>2,'state'=>'published','updated'=>10]);
        add('collections',['name'=>'Designs','access'=>'public']);
        add('collections',['name'=>'Reprints','access'=>'public','parent'=>1]);
        add('collection_groups',['collection'=>1,'team'=>2]);
        foreach (['Tuning notes','Tuning tables'] as $title) {
            $listing=add('downloads',compact('title')+['collection'=>2,'created'=>10,'updated'=>10,'description'=>'Release']);
            $stream=fopen('php://temp','w+b');
            fwrite($stream,$title);rewind($stream);
            putObject('download',$listing,'readme.txt',$stream,strlen($title),hash('sha256',$title));
            fclose($stream);
        }
        $parent=add('menu_items',['kind'=>'dropdown','label'=>'Tuning menu','access'=>'public','enabled'=>1]);
        foreach (['page'=>1,'board'=>4,'topic'=>2,'category'=>2,'download'=>1] as $kind=>$target)
            add('menu_items',compact('kind','parent','target')+['label'=>'Tuning '.$kind.' link','access'=>'public','enabled'=>1]);

        withServer($site,static function(string $base) use ($password) {
            $login=static function(string $name) use ($base,$password): TestClient {
                $client=new TestClient($base);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request('?p=settings');
                return $client;
            };
            $owner=$login('owner');$reader=$login('reader');$other=$login('reader');$helper=$login('helper');
            $guest=new TestClient($base);
            $public=static function(TestClient $c) {
                foreach (['?p=rss','?p=rss&board=1'] as $feed) {
                    $xml=$c->request($feed);
                    check(str_contains($xml,'Public bulletin') && !str_contains($xml,'Tuning bulletin'),'public RSS excludes group topics');
                }
                $c->request('?p=rss&board=4',null,404);
                $map=$c->request('?p=sitemap');
                check(str_contains($map,'p=topic&amp;id=1') && !str_contains($map,'p=topic&amp;id=2') &&
                    !str_contains($map,'p=board&amp;id=4') && !str_contains($map,'slug=tuning'),'sitemap uses guest audience');
            };
            $without=static function(TestClient $c,bool $signedIn) {
                $routes=['','?p=activity','?p=search&q=bulletin','?p=pages','?p=downloads','?p=downloads&q=notes'];
                if ($signedIn) array_push($routes,'?p=following','?p=saved','?p=alerts','?p=following-downloads');
                foreach ($routes as $url) {
                    $html=$c->request($url);
                    check(!str_contains($html,'Tuning') && !str_contains($html,'Studio workshop') && !str_contains($html,'1 updated'),
                        'no inherited private links at '.$url);
                }
                foreach (['board&id=4','topic&id=2','page&slug=tuning','downloads&category=2','downloads&id=1',
                    'jump&id=2','file&id=1','file&id=2'] as $route) $c->request('?p='.$route,null,404);
                $c->request('?p=file&id=2',null,404,'0-3');
            };
            foreach ([$owner,$guest,$reader,$helper] as $c) $public($c);
            $without($guest,false);$without($helper,true);
            $nav=$reader->request();
            foreach (['menu','page link','board link','topic link','category link','download link'] as $label)
                check(str_contains($nav,'Tuning '.$label),'authorized dropdown includes '.$label);
            check(str_contains($reader->request('?p=search&q=bulletin'),'Tuning bulletin'),'authorized search includes restricted topic');
            check(str_contains($reader->request('?p=page&slug=tuning'),'Workshop diagrams'),'secondary group opens page');
            check($reader->request('?p=file&id=1')==='Workshop attachment','attachment available');
            $reader->action('watch',['id'=>4]);
            $reader->action('bookmark',['id'=>2]);
            $reader->action('follow',['id'=>2]);
            $reader->action('download-follow',['id'=>1]);
            $reader->action('reply',['id'=>2,'body'=>'Thank you for the diagrams']);
            $other->action('reply',['id'=>2,'body'=>'One more question'],429);
            check($reader->request('?p=file&id=2')==='Tuning notes','first transfer');
            $other->request('?p=file&id=3',null,429);
            $owner->action('reply',['id'=>2,'body'=>'Here are the revised diagrams']);
            $owner->action('create',['board'=>4,'title'=>'Tuning schedule','body'=>'Review the dates']);
            $revision=static function(TestClient $c,string $url='?p=admin-downloads&id=1'): string {
                $form=$c->request($url);
                check((bool)preg_match('/name="revision" value="([0-9a-f]{64})"/',$form,$matches),'administrator form revision');
                return $matches[1];
            };
            $edit=['id'=>1,'title'=>'Tuning notes','description'=>'Release','version'=>'2.0','collection'=>2,'visibility'=>'listed'];
            $owner->action('manage-download-listing',['revision'=>$revision($owner)]+$edit);
            $followed=static function(TestClient $c) {
                foreach (['following','saved','alerts'] as $page)
                    check(str_contains($c->request('?p='.$page),'Tuning bulletin'),'followed topic visible in '.$page);
                check(str_contains($c->request('?p=alerts'),'Tuning schedule'),'forum subscription delivered');
                check(str_contains($c->request('?p=following-downloads&filter=updated'),'Tuning notes'),'unread package visible');
            };
            $followed($other);
            $change=['id'=>2,'team'=>2];
            $owner->action('manage-member-revoke',['member_version'=>1]+$change);
            foreach ([$reader,$other] as $old) {
                $old->request('?p=following',null,403);
                $old->request('?p=file&id=1',null,404);
                $old->request('?p=file&id=2',null,404);
                $old->action('reply',['id'=>2,'body'=>'Session closed'],403);
            }
            $removed=$login('reader');
            $without($removed,true);
            $removed->action('download-follow',['id'=>1],404);
            $removed->action('feedback-download',['id'=>1,'body'=>'No longer accessible'],404);
            $owner->action('manage-member-grant',['member_version'=>2]+$change);
            $removed->request('?p=settings',null,403);
            $restored=$login('reader');
            $followed($restored);
            check($restored->request('?p=file&id=2',null,206,'0-3')==='Tuni','existing transfer can resume after restoring membership');
            $restored->request('?p=file&id=3',null,429);
            $restored->action('reply',['id'=>2,'body'=>'Still at the limit'],429);
            check(value('SELECT count(*) FROM group_download_usage')===1,'same UTC allowance survives membership changes');

            // Administration should reflect the same effective audience as the catalog.
            foreach (['?p=admin-downloads','?p=admin-downloads&filter=categories'] as $url)
                check(str_contains($owner->request($url),'class="badge">Selected groups</span>'),'inherited group requirement shown in '.$url);
            $editor=$login('editor');
            $category='?p=admin-downloads&edit=category&id=2';
            foreach (['?p=admin-downloads&id=1',$category] as $url) {
                $form=$editor->request($url);
                check(str_contains($form,'Current category audience</h2><p>Selected groups</p>') &&
                    str_contains($form,'?p=group-access&amp;id=2'),'editors link to the inherited audience');
            }
            $oldRevision=$revision($editor);
            $categoryRevision=$revision($editor,$category);
            $newRevision=$revision($editor,'?p=admin-downloads&edit=listing');
            $gate='?p=group-access&id=1';
            $owner->action('group-access-save',['id'=>1,'revision'=>$revision($owner,$gate),'mode'=>'inherit',
                'complete'=>'1','step'=>'review']);
            $review=$owner->request($gate.'&review=1');
            check((bool)preg_match('/name="review" value="([0-9a-f]{48})"/',$review,$ticket),'group change ticket issued');
            $owner->action('group-access-save',['id'=>1,'step'=>'confirm','approved'=>'yes','review'=>$ticket[1]]);
            $editor->action('manage-download-listing',['revision'=>$oldRevision,'version'=>'3.0']+$edit,409);
            $editor->action('manage-download-listing',['id'=>0,'revision'=>$newRevision,'visibility'=>'hidden']+$edit,409);
            $editor->action('manage-download-category',['id'=>2,'revision'=>$categoryRevision,'parent'=>1,
                'name'=>'Revised category','access'=>'public'],409);
            check(value('SELECT version FROM downloads WHERE id=1')==='2.0' && value('SELECT count(*) FROM downloads')===2 &&
                value('SELECT name FROM collections WHERE id=2')==='Reprints','audience change invalidates open editors');
            check(str_contains($editor->request('?p=admin-downloads'),'class="badge">Everyone</span>') &&
                $guest->request('?p=file&id=2')==='Tuning notes','confirmed public access reflected in list and file delivery');
            $editor->action('manage-download-listing',['revision'=>$revision($editor),'version'=>'3.0']+$edit);
            check(value('SELECT version FROM downloads WHERE id=1')==='3.0','reloaded editor can submit under the new audience');
        });
        verifyDatabase();
        echo "Joined group, quota, navigation, RSS and subscription workflows passed.\n";
    } finally {
        $db=$previous;
        foreach ($env as $key=>$old) putenv($old===false?$key:$key.'='.$old);
        clearTestDir($site);
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    groupWorkflowTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
