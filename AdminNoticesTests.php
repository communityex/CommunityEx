<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/AdminNotices.php';

function adminNoticesTests(string $dir): void {
    global $db;
    $original=$db??null;
    $site=$dir.'/admin-notices-'.bin2hex(random_bytes(8));
    ensure(mkdir($site.'/private',0700,true),'Cannot prepare admin review fixture.');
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
        $pass=bin2hex(random_bytes(18));
        $hash=passwordFor($pass);
        foreach (['Owner'=>'admin','Member'=>'member','Helper'=>'moderator'] as $name=>$role) {
            add('users',['name'=>$name,'role'=>$role,'joined'=>1,'email'=>strtolower($name).'@example.test','password'=>$hash]);
        }
        add('boards',['name'=>'Forum','access'=>'public']);
        withServer($site,static function(string $base) use ($pass,$hash): void {
            $login=static function(string $name) use ($base,$pass): TestClient {
                $client=new TestClient($base);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$pass]);
                $client->request();
                return $client;
            };
            $admin=$login('owner');
            $member=$login('member');
            $helper=$login('helper');
            $guest=new TestClient($base);
            $empty=$admin->request('?p=admin');
            check(str_contains($empty,'No outstanding items.') && !str_contains($empty,'?p=admin#admin-notices'),'No badge for an empty queue');
            $private='Sensitive fixture text';
            $member->action('privacy-request',['kind'=>'deletion','details'=>$private]);
            $member->action('privacy-request',['kind'=>'access','details'=>$private]);
            query("UPDATE privacy_cases SET status='review',legal_hold=1 WHERE kind='deletion'");
            $member->action('create',['board'=>1,'title'=>'Public topic','body'=>'Public content']);
            $helper->action('report',['id'=>1,'reason'=>$private]);
            $now=time();
            $dates=['created'=>$now,'updated'=>$now];
            add('moderation_cases',['member'=>2,'origin'=>'native','subject'=>$private]+$dates);
            foreach (['review','email','expired'] as $type) {
                add('registration_requests',['name'=>$type,'email'=>$type.'@example.test','password'=>$hash,
                    'method'=>$type==='email'?'email':'review','created'=>$now-10,'expires'=>$now+($type==='expired'?-1:600)]);
            }
            add('gallery_albums',['title'=>'Album']+$dates);
            query("INSERT INTO gallery_images(album,author,created,updated,width,height,mime,bytes,photo,thumb)
                VALUES (1,2,?,?,1,1,'image/png',1,x'01',x'01')",[$now,$now]);
            foreach (['submitted','confirmed','declined','cancelled'] as $state)
                add('shop_orders',['member'=>2,'state'=>$state,'currency'=>'EUR','total'=>123]+$dates);
            add('blog_entries',['category'=>1,'author'=>2,'title'=>'A pending blog','body'=>$private,'state'=>'pending']+$dates);
            add('blog_comments',['entry'=>1,'author'=>2,'body'=>$private,'state'=>'pending']+$dates);
            add('collections',['name'=>'Collection']);
            add('downloads',['collection'=>1,'title'=>'Listing','description'=>'Private listing']+$dates);
            add('feedback',['download'=>1,'kind'=>'comment','author'=>2,'created'=>$now,'body'=>$private]);
            add('status_updates',['author'=>2,'profile'=>2,'body'=>$private,'state'=>'pending']+$dates);
            add('status_updates',['author'=>2,'profile'=>2,'body'=>'Published update','state'=>'published']+$dates);
            add('status_replies',['parent'=>2,'author'=>2,'body'=>$private,'state'=>'pending']+$dates);
            add('clubs',['name'=>'Club','archived'=>0,'mode'=>'approval']+$dates);
            add('club_members',['user'=>2,'club'=>1,'joined'=>$now,'state'=>'pending']);

            $rows=adminNoticeQueues();
            check(count($rows)===13 && array_unique(array_column($rows,'count'))===[1],
                'Only active work is counted once per queue, excluding expired applications and unpublished blog replies');
            $json=json_encode($rows,JSON_THROW_ON_ERROR);
            check(!str_contains($json,'@') && !str_contains($json,$private),'Aggregate summaries omit addresses and private material');
            $overview=$admin->request('?p=admin');
            check(str_contains($overview,'Administrator review queue (13 open)') &&
                !str_contains($overview,$private),'Header total and review prompt contain no private text');
            foreach ($rows as $key=>$row) {
                check(str_starts_with($row['url'],'?p=') && str_contains($overview,'href="'.htmlspecialchars($row['url']).'"'),
                    'Local link to '.$key);
                $queue=$admin->request($row['url']);
                if ($key==='deletion' || $key==='privacy') {
                    $deletion=$key==='deletion';
                    check(str_contains($queue,'?p=privacy-admin&amp;id=1')===$deletion &&
                        str_contains($queue,'?p=privacy-admin&amp;id=2')!==$deletion,'Privacy requests use distinct active filters');
                }
            }
            foreach ([$guest,$member,$helper] as $viewer) {
                $home=$viewer->request();
                check(!str_contains($home,'admin-notices') && !str_contains($home,'Deletion requests'),'Admin counts are private');
                $viewer->request('?p=admin',null,403);
                $viewer->request('?p=privacy-admin&filter=deletion',null,403);
            }
            $helper->action('resolve',['id'=>1]);
            query("UPDATE privacy_cases SET status='declined',closed=? WHERE kind='access'",[$now]);
            query("UPDATE shop_orders SET state='cancelled' WHERE state='submitted'");
            $fresh=adminNoticeQueues();
            check($fresh['privacy']['count']===0 && $fresh['reports']['count']===0 && $fresh['orders']['count']===0 &&
                $fresh['deletion']['count']===1,'Resolving items immediately refreshes the CLI summary while held requests remain open');
            check(str_contains($admin->request(),'Administrator review queue (10 open)'),'Next request shows updated total');
        });
        verifyDatabase();
        echo "Administrator review prompts, queue totals, links and privacy filters passed.\n";
    } finally {
        $db=$original;
        foreach ($restore as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-notices-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create admin review fixture.');
    try {
        adminNoticesTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
