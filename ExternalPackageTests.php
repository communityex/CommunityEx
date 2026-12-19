<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function externalPackageTests(string $dir): void {
    global $db;
    $previous=$db??null;
    $site=$dir.'/external-downloads';
    ensure(mkdir($site.'/private',0700,true),'Cannot create package test directory.');
    $old=[];
    foreach (['CX_DATA'=>$site.'/private','CX_DB_DRIVER'=>'sqlite','CX_HTTPS'=>null,'CX_SECURITY_PROFILE'=>'standard',
        'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null,'CX_LOCAL_ONLY'=>'1','CX_DOWNLOADS'=>null] as $name=>$value) {
        $old[$name]=getenv($name);
        putenv($value===null?$name:$name.'='.$value);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $password=bin2hex(random_bytes(20));
        $hash=passwordFor($password);
        foreach (['admin','member','moderator'] as $role)
            add('users',['name'=>$role,'role'=>$role,'joined'=>1,'email'=>$role.'@example.test','password'=>$hash]);
        $parent=add('collections',['name'=>'Library','access'=>'public']);
        $collection=add('collections',['name'=>'Tools','access'=>'public','parent'=>$parent]);
        $team=add('teams',['name'=>'Readers']);
        add('membership',['team'=>$team,'user'=>2]);
        // TestClient never follows Location. No connection to a file server is needed.
        withServer($site,static function(string $base) use ($password,$parent,$collection,$team) {
            $login=static function(string $role,bool $unlock=true) use ($base,$password): TestClient {
                $client=new TestClient($base,$unlock);
                $client->request('?p=login');
                $client->action('login',['email'=>$role.'@example.test','password'=>$password]);
                $client->request('?p=settings');
                return $client;
            };
            $guest=new TestClient($base);
            $guest->request('?p=login');
            $admin=$login('admin');
            $locked=$login('admin',false);
            $member=$login('member');
            $mod=$login('moderator');
            $editor=static function(int $id) use ($admin): array {
                $html=$admin->request('?p=admin-downloads&id='.$id);
                check((bool)preg_match('/name="revision" value="([0-9a-f]{64})"/',$html,$m),'download edit revision');
                return ['id'=>$id,'revision'=>$m[1]];
            };
            $click=static function(TestClient $client,int $id): string {
                $page=$client->request('?p=downloads&id='.$id);
                check(str_contains($page,'External download') && str_contains($page,'files.example.org')
                    && !str_contains($page,'guide%20book') && !str_contains($page,'release.zip')
                    && preg_match('/href="(\?p=downloads&amp;id='.$id.'&amp;external=[^"]+)"/',$page,$match),
                    'visible hostname and local session link without the source address');
                return html_entity_decode($match[1]);
            };
            $save='manage-download-listing';
            $url='https://files.example.org/guide%20book.zip?version=one&edition=full';
            $sample=['collection'=>$collection,'title'=>'Documentation','visibility'=>'listed','external_url'=>$url,'external_bytes'=>'1024'];
            check(str_contains($admin->request('?p=admin-downloads&edit=listing'),'name="external_url"'),'external editor without a local library');
            foreach ([$locked,$mod,$member,$guest] as $other) $other->action($save,$sample,403);
            foreach (['http://files.example.org/a','https://localhost/a','https://test.home.arpa/a','https://db.internal/',
                'https://[::1]/a','https://127.0.0.1/a','https://2130706433/a','https://127.0.0.1.nip.io/',
                'https://example.org:8443/a','https://example.org@other.org/','https://example.org\\@other.org/a',
                'https://user:pass@example.org/a','https://example.org#hidden','https://xn--file.example.org/a',
                'https://files.example.org/%0a','https://files.example.org/%ff','https://files.example.org/%5c',
                "https://files.example.org/a\r\n",'https://files.example.org/%E2%80%AE/a'] as $invalid)
                $admin->action($save,['external_url'=>$invalid]+$sample,422);
            foreach (['0','1.5','-1','1e9','9999999999999999999'] as $bytes)
                $admin->action($save,['external_bytes'=>$bytes]+$sample,422);
            check(!value('SELECT COUNT(*) FROM downloads'),'invalid links leave no listing');
            $admin->action($save,$sample);
            $id=(int)value('SELECT id FROM downloads');
            check(!value('SELECT COUNT(*) FROM files') && !str_contains($admin->request('?p=admin-downloads&filter=unlinked'),'Documentation'),
                'link is a package without a local file');
            $old=$editor($id);
            $link=$click($guest,$id);
            $member->request($link,null,404);
            $guest->request('?p=downloads&id='.$id.'&external=bad',null,404);
            $guest->request($link,null,404,'0-1');
            $guest->request($link,null,302);
            check(str_contains($guest->headers,"Location: ".$url."\r\n") && str_contains($guest->headers,'Referrer-Policy: no-referrer')
                && str_contains($guest->headers,'no-store'),'private, uncached redirect preserves approved query exactly');
            require_once __DIR__.'/DownloadTrends.php';
            check((int)value('SELECT hits FROM downloads')===1 && (int)value('SELECT SUM(hits) FROM download_daily')===1 &&
                array_column(topDownloadItems(collectionsFor(null),'today',intdiv(time(),86400)),'id')===[$id],
                'only successful redirects count toward lifetime and period rankings');
            $second='https://files.example.org/release.zip';
            $revision=['external_url'=>$second,'external_bytes'=>'']+$sample;
            $admin->action($save,$old+$revision);
            $guest->request($link,null,404);
            $admin->action($save,$old+$sample,409);
            $guestLink=$click($guest,$id);
            $memberLink=$click($member,$id);
            query("UPDATE collections SET access='members' WHERE id=?",[$parent]);
            $guest->request($guestLink,null,404);
            $modLink=$click($mod,$id);
            add('collection_groups',['collection'=>$parent,'team'=>$team]);
            $mod->request($modLink,null,404);
            $mod->request('?p=downloads&id='.$id,null,404);
            $member->request($memberLink,null,302);
            check(str_contains($member->headers,'Location: '.$second),'unknown size is allowed without a transfer cap');
            foreach (['paid'=>1,'hidden'=>1] as $field=>$flag) {
                query("UPDATE downloads SET $field=? WHERE id=?",[$flag,$id]);
                $member->request($memberLink,null,404);
                query("UPDATE downloads SET $field=0 WHERE id=?",[$id]);
            }
            add('group_limits',['team'=>$team,'downloads'=>1]);
            configure('group_quota_'.$team,'{"download_day_kib":1}');
            $member->request($memberLink,null,403);
            check(!value('SELECT COUNT(*) FROM group_download_usage'),'missing size rolls back the slot');
            configure('review_downloads','1');
            $admin->action($save,$editor($id)+$sample);
            $member->request($memberLink,null,404);
            $review=static function() use ($id,$admin): array {
                $html=$admin->request('?p=approvals');
                check(str_contains($html,'files.example.org') && preg_match('/value="approve-download"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="revision" value="([0-9a-f]{64})"/',$html,$m),
                    'reviewer sees the destination host');
                return ['id'=>$id,'revision'=>$m[1]];
            };
            $decision=$review();
            $admin->action('approve-download',['external_url'=>$second]+$decision,403);
            $admin->action($save,$editor($id)+['external_url'=>$second]+$sample);
            $admin->action('approve-download',$decision,409);
            $admin->action('approve-download',$review());
            $memberLink=$click($member,$id);
            configure('group_quota_'.$team,'{"download_day_kib":1,"download_min_posts":1}');
            $member->request($memberLink,null,403);
            $board=add('boards',['name'=>'Discussion','access'=>'public']);
            $topic=add('topics',['title'=>'Hello','board'=>$board,'created'=>1,'updated'=>1]);
            add('posts',['author'=>2,'topic'=>$topic,'body'=>'Hello','created'=>1]);
            $member->request($memberLink,null,302);
            $member->request($memberLink,null,429);
            configure('review_downloads','0');
            configure('group_quota_'.$team,'{}');
            $admin->action($save,['title'=>'Second']+$sample);
            $next=(int)value('SELECT MAX(id) FROM downloads');
            $member->request($click($member,$next),null,429);
            check((int)value('SELECT COUNT(*) FROM group_download_usage')===1 && (int)value('SELECT SUM(hits) FROM downloads')===3 &&
                (int)value('SELECT SUM(hits) FROM download_daily')===3,'no usage or statistics for denied clicks');
            $blank=['external_url'=>'','external_bytes'=>'']+$sample;
            $admin->action($save,$editor($id)+$blank,422);
            $admin->action($save,$editor($id)+['visibility'=>'hidden']+$blank);
            $member->request($memberLink,null,404);
            check(setting('download_external_'.$id)==='' && str_contains($admin->request('?p=admin-downloads&filter=unlinked'),'Documentation')
                && !str_contains(json_encode(rows('SELECT * FROM audit')),'files.example.org'),'unlink returns hidden draft and keeps URLs out of audit events');
        });
        verifyDatabase();
        echo "External package and redirect checks passed.\n";
    } finally {
        $db=$previous;
        foreach ($old as $name=>$value) putenv($value===false?$name:$name.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-external-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot prepare test directory.');
    try {
        externalPackageTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {
        clearTestDir($dir);
    }
}
