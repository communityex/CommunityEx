<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

// A small cross-module fixture catches permission gaps in shared routing,
// account visibility and navigation. Individual suites test each editor.
function moduleAccessFixture(string $password): string {
    require_once __DIR__.'/GalleryTests.php';
    $now=time();
    $hash=passwordFor($password);
    foreach (['Owner'=>'admin','Reader'=>'member','Helper'=>'moderator','Artist'=>'member','Manager'=>'admin'] as $name=>$role) {
        add('users',['name'=>$name,'role'=>$role,'joined'=>$now,'password'=>$hash,'email'=>strtolower($name).'@example.test']);
    }
    $times=['created'=>$now,'updated'=>$now];
    add('boards',['name'=>'Public forum','access'=>'public']);
    add('boards',['name'=>'Private forum']);
    add('topics',['board'=>1,'author'=>4,'title'=>'Public topic']+$times);
    add('posts',['topic'=>1,'author'=>4,'body'=>'Visible public post','created'=>$now]);
    add('status_updates',['profile'=>4,'author'=>4,'state'=>'published','body'=>'Visible profile update']+$times);
    add('site_pages',['title'=>'Private document','slug'=>'private-document','body'=>'Private page body','updated'=>$now]);
    add('courses',['title'=>'Draft course','author'=>1]+$times);
    add('blog_entries',['title'=>'Imported article','author'=>4,'state'=>'staged','source_id'=>70,'category'=>1,'body'=>'Staged blog body']+$times);
    add('clubs',['name'=>'Archived club']+$times);
    add('club_members',['club'=>1,'user'=>2,'state'=>'active','joined'=>$now]);
    add('club_topics',['club'=>1,'author'=>2,'title'=>'Club discussion only']+$times);
    add('club_posts',['topic'=>1,'author'=>2,'body'=>'Club-only contribution','created'=>$now]);
    add('club_forums',['club'=>1,'board'=>2]);
    add('shop_products',['name'=>'Catalog item','access'=>'public','price'=>500,'currency'=>'USD']+$times);
    add('shop_orders',['member'=>2,'state'=>'submitted','total'=>500,'currency'=>'USD']+$times);
    add('shop_items',['order_id'=>1,'product'=>1,'name'=>'Private order line','price'=>500,'quantity'=>1,'days'=>0]);
    add('collections',['name'=>'Published files','access'=>'public']);
    add('downloads',['collection'=>1,'title'=>'Public download','author'=>4,'description'=>'Public description']+$times);
    add('feedback',['download'=>1,'kind'=>'comment','author'=>4,'created'=>$now,'body'=>'Shared feedback','state'=>'published']);
    add('events',['title'=>'Draft event','author'=>4,'starts'=>$now,'ends'=>$now+3600,'timezone'=>'UTC','updated'=>$now]);
    add('privacy_cases',['user'=>4,'kind'=>'access','details'=>'Private case details']+$times);
    add('gallery_albums',['title'=>'Public album','access'=>'public']+$times);
    add('gallery_albums',['title'=>'Restricted album']+$times);
    $png=galleryTestPng(2,2);
    foreach ([[1,'Open picture','published'],[1,'Awaiting review','pending'],[2,'Restricted picture','published']] as [$album,$label,$state])
        query("INSERT INTO gallery_images(album,author,caption,state,created,updated,width,height,mime,bytes,photo,thumb)
            VALUES(?,4,?,?,?,?,2,2,'image/png',?,CAST(? AS BLOB),CAST(? AS BLOB))",[$album,$label,$state,$now,$now,strlen($png),$png,$png]);
    return $png;
}

function moduleAccessTests(string $dir): void {
    global $db;
    $previous=$db??null;
    $root=$dir.'/module-access-'.bin2hex(random_bytes(8));
    ensure(mkdir($root,0700),'Cannot create isolated module fixture.');
    $env=[];
    foreach (['CX_DATA'=>$root,'CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null,
        'CX_SECURITY_PROFILE'=>'standard','CX_AUDIT_KEY'=>null,'CX_UPLOADS'=>null,'CX_DOWNLOADS'=>null,
        'CX_SCREENSHOTS'=>null,'CX_ATTACHMENT_DIR'=>null,'CX_PRIVACY_CONTACT'=>null] as $key=>$val) {
        $env[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $password=bin2hex(random_bytes(18));
        $png=moduleAccessFixture($password);
        withServer($dir,function(string $base) use($password,$png) {
            $login=static function(string $name) use($base,$password): TestClient {
                $client=new TestClient($base);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request();
                return $client;
            };
            $guest=new TestClient($base);
            $guest->request('?p=login');
            $admin=$login('owner');
            $reader=$login('reader');
            $helper=$login('helper');
            $artist=$login('artist');
            $manager=$login('manager');

            // Route access is checked independently of whether the link is
            // present in the current theme or administration sidebar.
            $management=['admin','admin-members','admin-downloads','admin-audit','general','security-review',
                'privacy-admin&id=1','guard','status-review','feedback-review','achievement-admin','polls',
                'commerce-admin','commerce-products','commerce-orders','club-edit','club-members&id=1',
                'course-admin','gallery-review&filter=pending'];
            foreach ($management as $route) {
                foreach ([$guest,$reader,$helper] as $actor) $actor->request('?p='.$route,null,403);
            }
            foreach (['admin','admin-members','privacy-admin&id=1','commerce-admin','club-members&id=1',
                'course-admin','feedback-review','gallery-review&filter=pending'] as $route) $admin->request('?p='.$route);
            $reader->request('?p=reports',null,403);
            $helper->request('?p=reports');
            $helper->request('?p=gallery-review&filter=hidden');
            $form=['id'=>1,'revision'=>1,'member_id'=>2,'member_revision'=>1,'decision'=>'remove','access'=>'public',
                'title'=>'Updated','name'=>'Updated','mode'=>'open','enabled'=>'on','allow_polls'=>'on'];
            foreach (['manage-member-block','commerce-settings','commerce-order','club-save',
                'gallery-album','course-save','blog-settings','achievement-settings','status-settings','poll-setting',
                'feedback-moderate','privacy-case','general-settings'] as $action) {
                foreach ([$reader,$helper] as $actor) $actor->action($action,$form,403);
            }
            $guest->action('commerce-settings',$form,403);
            $reader->action('club-member',$form,404);
            check(!setting('commerce_access') && !setting('blogs_access') && !setting('allow_polls') &&
                value('SELECT archived FROM clubs')===1 && value('SELECT state FROM club_members')==='active' &&
                !value('SELECT blocked FROM users WHERE id=1') && value('SELECT title FROM gallery_albums WHERE id=1')==='Public album',
                'denied forms preserve settings, membership and content');

            // The fixture deliberately gives different objects the same local
            // ID so a permission on one resource cannot authorize another.
            foreach ([$guest,$reader,$helper] as $actor) {
                foreach (['shop','product&id=1','course&id=1','blogs','blog&id=1','events&id=1',
                    'page&slug=private-document','club&id=1','club-topic&id=1','album&id=2','photo&id=3',
                    'gallery-file&id=3&size=thumb'] as $route) $actor->request('?p='.$route,null,404);
                check(!str_contains($actor->request('?p=clubs'),'Archived club') &&
                    !str_contains($actor->request('?p=gallery'),'Restricted picture'),'private defaults hidden from directories');
            }
            $reader->action('commerce-add',['id'=>1,'revision'=>1,'quantity'=>1],403);
            $reader->request('?p=orders&id=1');
            $guest->request('?p=orders&id=1',null,403);
            $admin->request('?p=commerce-orders&id=1');
            $helper->request('?p=orders&id=1',null,404);
            $artist->action('commerce-cancel',['id'=>1,'previous'=>'submitted','state'=>'cancelled'],404);
            check(value('SELECT state FROM shop_orders')==='submitted' && !value('SELECT count(*) FROM shop_cart'),
                'private order and closed storefront stay independent');
            $admin->action('commerce-settings',['access'=>'members']);
            $reader->request('?p=product&id=1');
            $guest->request('?p=product&id=1',null,404);
            $admin->action('club-save',['id'=>1,'revision'=>1,'name'=>'Private club','mode'=>'private']);
            check(str_contains($reader->request('?p=club-topic&id=1'),'Club-only contribution') &&
                !str_contains($reader->request('?p=club&id=1'),'Private forum'),'club access grants no board access');
            $reader->request('?p=board&id=2',null,404);
            $helper->request('?p=club-topic&id=1',null,404);
            $reader->action('club-member',['revision'=>2]+$form,403);
            $admin->action('club-member',['id'=>1,'revision'=>2,'member_id'=>2,'member_revision'=>1,'decision'=>'remove']);
            $reader->request('?p=club-topic&id=1',null,404);
            $reader->action('club-reply',['id'=>1,'revision'=>2,'body'=>'No longer a member'],404);

            $photo='?p=photo&id=1';
            $profile='?p=member&amp;id=4';
            check(str_contains($guest->request($photo),$profile) && str_contains($reader->request('?p=status&id=1'),'Visible profile update'),
                'initially listed photographer and public statistics');
            $guest->request('?p=photo&id=2',null,404);
            $reader->request('?p=gallery-file&id=2&size=thumb',null,404);
            $artist->request('?p=gallery-file&id=3&size=photo',null,404);
            $artist->action('privacy-preferences',['previous'=>'11','listed'=>'on']);
            $reader->request('?p=status&id=1',null,404);
            $reader->request('?p=achievements&id=4',null,404);
            check(str_contains($guest->request($photo),$profile) && !str_contains($guest->request('?p=leaderboard'),'Artist'),
                'opting out of statistics leaves a listed profile accessible');
            $artist->action('privacy-preferences',['previous'=>'10','public_stats'=>'on']);
            foreach ([$guest,$reader,$helper] as $actor) {
                $actor->request('?p=member&id=4',null,404);
                foreach (['gallery','album&id=1','photo&id=1','downloads&id=1','topic&id=1'] as $route) {
                    $body=$actor->request('?p='.$route);
                    check(!str_contains($body,$profile) && !str_contains($body,'artist@example.test') &&
                        !str_contains($body,'Private case details'),'unlisted profile details suppressed on '.$route);
                }
                check($actor->request('?p=gallery-file&id=1&size=photo')===$png &&
                    str_contains(strtolower($actor->headers),'private, no-store'),'published gallery asset keeps its audience');
            }
            $reader->request('?p=compose&id=4',null,404);
            $artist->request('?p=member&id=4');
            $admin->request('?p=member&id=4');
            $admin->action('gallery-album',['id'=>1,'revision'=>1,'title'=>'Public album','access'=>'public','archived'=>'on']);
            foreach ([$guest,$reader,$helper,$artist] as $actor) {
                $actor->request($photo,null,404);
                $actor->request('?p=gallery-file&id=1&size=thumb',null,404);
            }
            check(!str_contains($admin->request($photo),'value="gallery-caption"'),'archived photos read-only even in admin view');
            $manager->request('?p=commerce-admin');
            query('UPDATE users SET version=version+1 WHERE id=5');
            $manager->action('commerce-settings',['access'=>'public'],403);
            $manager->request('?p=privacy-admin',null,403);
            check(setting('commerce_access')==='members','revoked session cannot change commerce visibility');
        });
        verifyDatabase();
        echo "Cross-module administration, commerce, club and profile access checks passed.\n";
    } finally {
        $db=$previous;
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-module-access-'.bin2hex(random_bytes(12));
    ensure(mkdir($dir,0700),'Cannot create isolated module access fixture.');
    try {moduleAccessTests($dir);echo "PASS $checks assertions.\n";}
    finally {clearTestDir($dir);}
}
