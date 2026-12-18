<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function downloadFollowsTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/download-follows-'.bin2hex(random_bytes(7));
    ensure(mkdir($site.'/private',0700,true) && mkdir($site.'/packages',0700),'Cannot initialize download follow fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off',
              'CX_UPLOADS'=>null,'CX_DOWNLOADS'=>$site.'/packages','CX_SCREENSHOTS'=>null,'CX_ATTACHMENT_DIR'=>null,
              'CX_SECURITY_PROFILE'=>'standard','CX_CHALLENGE_LOGIN'=>null,'CX_AUDIT_KEY'=>null] as $key=>$val) {
        $restore[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        configure('title','Download follows fixture');
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Writer'=>'member','Reader'=>'member','Helper'=>'moderator'] as $name=>$role) {
            add('users',['name'=>$name,'role'=>$role,'email'=>strtolower($name).'@example.test','password'=>$hash,'joined'=>1]);
        }
        add('collections',['name'=>'Libraries','access'=>'members']);
        add('collections',['name'=>'Tools','access'=>'members','parent'=>1]);
        add('collections',['name'=>'Staff','access'=>'admin']);
        file_put_contents($site.'/packages/release.txt',"Download release.\n");
        file_put_contents($site.'/packages/update.txt',"New package.\n");
        withServer($site,static function(string $origin) use ($password): void {
            $login=static function(string $name) use ($origin,$password): TestClient {
                $client=new TestClient($origin);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request();
                return $client;
            };
            $owner=$login('owner');
            $writer=$login('writer');
            $reader=$login('reader');
            $helper=$login('helper');
            $guest=new TestClient($origin);
            $guest->request('?p=login');
            $view='?p=downloads&id=1';
            $all='?p=following-downloads';
            $changed=$all.'&filter=updated';
            $fields=['title'=>'Toolkit <preview>','collection'=>2,'version'=>'1.0','description'=>'First edition','visibility'=>'listed'];
            $owner->action('manage-download-listing',$fields+['relative_path'=>'release.txt']);
            $edit=static function(array $values,int $status=303) use ($owner,$fields):void {
                $html=$owner->request('?p=admin-downloads&id=1');
                check((bool)preg_match('/name="revision" value="([0-9a-f]{64})"/',$html,$m),'Download edit revision');
                $owner->action('manage-download-listing',['id'=>1,'revision'=>$m[1]]+$values+$fields,$status);
            };
            $guest->request($all,null,403);
            $guest->action('download-follow',['id'=>1],403);
            $writer->request('',['csrf'=>'expired','action'=>'download-follow','id'=>1],403);
            $writer->action('download-follow',['id'=>99],404);
            check(str_contains($writer->request($view),'Follow download'),'Follow control on an accessible package');
            $writer->action('download-follow',['id'=>1]);
            $writer->action('download-follow',['id'=>1]);
            check($writer->location===$view && value('SELECT COUNT(*) FROM download_follows')===1,'Idempotent follow');
            check(str_contains($writer->request($all),'Toolkit &lt;preview&gt;') && !str_contains($reader->request($all),'Toolkit'),
                'Private and escaped subscription list');
            check(str_contains($writer->request($view),'Unfollow download'),'Unfollow control');
            $reader->action('download-follow',['id'=>1]);
            $reader->request('?p=file&id=1');
            $edit([]);
            check(!str_contains($writer->request($changed),'Toolkit'),'Reading a package or saving identical fields is not an edit');
            $edit(['version'=>'2.0']);
            $edit(['version'=>'2.0','description'=>'Second edition']);
            $edit(['version'=>'2.0','description'=>'Second edition','relative_path'=>'update.txt']);
            $writer->action('download-follow',['id'=>1]);
            $updates=$writer->request($changed);
            check(str_contains($updates,'New version') && str_contains($updates,'Package added') && str_contains($updates,'Listing edited'),
                'Multiple changes retained across same-second edits and repeated follow actions');
            check(str_contains($writer->request('?p=downloads'),'1 updated'),'Unread link');
            check(str_contains($writer->request($view),'Since your last visit') && !str_contains($writer->request($view),'Since your last visit'),
                'Opening a listing marks the displayed revision seen');
            check(!str_contains($writer->request($changed),'Toolkit') && str_contains($reader->request($changed),'Toolkit'),
                'Independent member reading positions');
            $edit(['version'=>'3.0','description'=>'Second edition','relative_path'=>'missing.txt'],422);
            check(!str_contains($writer->request($changed),'Toolkit'),'An unsuccessful save does not signal a change');
            $edit(['version'=>'3.0','description'=>'Second edition']);
            foreach (['hidden=1','paid=1','collection=3'] as $restriction) {
                query('UPDATE downloads SET '.$restriction.' WHERE id=1');
                check(!str_contains($writer->request($all),'Toolkit') && !str_contains($writer->request('?p=downloads'),'1 updated'),
                    'Unavailable listing and count suppressed');
                $writer->request($view,null,404);
                $helper->action('download-follow',['id'=>1],404);
                $writer->action('download-unfollow',['id'=>1],404);
                query('UPDATE downloads SET hidden=0,paid=0,collection=2 WHERE id=1');
            }
            query("UPDATE collections SET access='admin' WHERE id=1");
            check(!str_contains($reader->request($changed),'Toolkit'),'Ancestor restrictions apply to existing subscriptions');
            $writer->action('download-follow',['id'=>1],404);
            query("UPDATE collections SET access='members' WHERE id=1");
            $team=add('teams',['name'=>'Release reviewers']);
            add('collection_groups',['collection'=>1,'team'=>$team]);
            add('membership',['user'=>3,'team'=>$team]);
            check(!str_contains($writer->request($all),'Toolkit') && str_contains($reader->request($changed),'Toolkit'),
                'A parent category group gate is checked per subscriber');
            query('DELETE FROM membership WHERE user=3 AND team=?',[$team]);
            check(!str_contains($reader->request($all),'Toolkit') && !str_contains($reader->request('?p=downloads'),'1 updated'),
                'Revoked membership removes titles and change counts');
            query('DELETE FROM collection_groups WHERE collection=1 AND team=?',[$team]);
            $writer->action('download-unfollow',['id'=>1,'from'=>'list','filter'=>'updated']);
            check($writer->location===$changed && !str_contains($writer->request($all),'Toolkit') &&
                str_contains($reader->request($changed),'Toolkit'),'Unfollow returns to the selected view and affects only its owner');
            for ($n=1;$n<=PAGE;$n++) {
                $id=add('downloads',['title'=>'Archive '.$n,'description'=>'Archived item','collection'=>2,'created'=>1,'updated'=>1]);
                add('download_follows',['user'=>3,'download'=>$id,'followed'=>1,'seen'=>0]);
            }
            $first=$reader->request($all);
            $last=$reader->request($all.'&page=2');
            check(str_contains($first,'Toolkit') && str_contains($first,'page=2') && str_contains($last,'Archive 1') && !str_contains($last,'Toolkit'),
                'Changed items sort first and the last page remains accessible');
            check(value('SELECT COUNT(*) FROM alerts')===0,'Download follows do not create unrelated post alerts');
        });
        verifyDatabase();
        echo "Following downloads, listing changes, reading positions and permissions passed.\n";
    } finally {
        $db=$old;
        foreach ($restore as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-download-follows-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create a temporary download fixture.');
    try {downloadFollowsTests($dir);echo "PASS $checks assertions.\n";}
    finally {clearTestDir($dir);}
}
