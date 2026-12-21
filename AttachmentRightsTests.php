<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/UploadChunksTests.php';
require_once __DIR__.'/GalleryTests.php';

function attachmentRightsTests(string $dir): void {
    global $db;
    $old=$db??null;
    $scan=getenv('PHP_INI_SCAN_DIR');
    $site=$dir.'/rights-'.bin2hex(random_bytes(8));
    ensure(mkdir($site,0700),'Cannot create the forum rights fixture.');
    try {
        foreach (['data','public','tmp'] as $folder) ensure(mkdir($site.'/'.$folder,0700),'Cannot prepare test directories.');
        $db=connect(true,$site.'/data/community.sqlite');
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Writer'=>'member','Helper'=>'moderator'] as $name=>$role)
            add('users',compact('name','role')+['joined'=>1,'email'=>strtolower($name).'@example.test','password'=>$hash]);
        add('teams',['name'=>'Readers']);
        add('teams',['name'=>'Contributors']);
        add('membership',['user'=>2,'team'=>1,'main'=>1]);
        add('membership',['user'=>2,'team'=>2,'main'=>0]);
        foreach (['Workshop'=>'public','Lounge'=>'public','Office'=>'admin'] as $name=>$access) {
            $board=add('boards',compact('name','access'));
            $topic=add('topics',compact('board')+['title'=>$name.' notes','created'=>1,'updated'=>1,'author'=>2]);
            add('posts',compact('topic')+['author'=>2,'body'=>'First note','created'=>1]);
            add('posts',compact('topic')+['author'=>2,'body'=>'Second note','created'=>1]);
        }
        $png=galleryTestPng(32,24);
        $gd=galleryTestGd($site);
        putFile(1,'confidential.png',$png);
        putFile(3,'ordinary.png',$png);
        putFile(5,'office.png',$png);
        configure('attachment_types','txt,png');
        configure('flood_publish_hits','50');
        $rules=static function(array $rights): void {
            configure('forum_permissions',json_encode([1=>$rights,3=>['download'=>'public','attach'=>'members']],JSON_THROW_ON_ERROR));
        };
        $rules(['attach'=>'none','download'=>'none']);
        uploadChunksServer($site,static function(string $base) use($password,$png,$gd,$rules,$site) {
            $login=static function(string $name) use($base,$password): TestClient {
                $client=new TestClient($base,false);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request();
                return $client;
            };
            $member=$login('writer');
            $moderator=$login('helper');
            $owner=$login('owner');
            $guest=new TestClient($base);
            foreach ([$guest,$member,$moderator,$owner] as $viewer) {
                $html=$viewer->request('?p=topic&id=1');
                check(str_contains($html,'First note') && !str_contains($html,'confidential.png')
                    && !str_contains($html,'name="attachment[]"'),'attachment restrictions leave the discussion visible');
                $viewer->request('?p=file&id=1',null,404);
                $viewer->request('?p=preview&id=1&size=thumb',null,404);
                $viewer->request('?p=file&id=3',null,404);
                check($viewer->request('?p=file&id=2')===$png,'unconfigured board retains the default download right');
            }
            $list=$moderator->request('?p=post-images');
            check(str_contains($list,'ordinary.png') && !str_contains($list,'confidential.png'),'moderation excludes restricted files');
            $moderator->request('?p=post-images&id=1',null,404);
            $moderator->request('?p=preview&id=1&review=1',null,404);
            $moderator->action('post-image-hide',['id'=>1,'post'=>1,'revision'=>0],404);
            $owner->unlockAdmin($password);
            check($owner->request('?p=file&id=1')===$png,'unlocking administration grants access');
            check(str_contains($member->request('?p=new&id=1'),'data-attachment-boards="2"'),'picker knows each writable upload destination');
            $form=['board'=>1,'title'=>'Fresh topic','body'=>'A new topic.'];
            $reply=['id'=>1,'body'=>'A short reply.'];
            $contents="A small sample file.\n";
            $file=['attachment'=>new CURLStringFile($contents,'memo.txt','text/plain')];
            $chunk=['slot'=>0,'name'=>'memo.txt','size'=>strlen($contents),'offset'=>0,'piece'=>new CURLStringFile($contents,'chunk.bin')];
            $member->action('create',$form+$file,403);
            $member->action('reply',$reply+$file,403);
            $member->action('attachment-chunk',$chunk,403);
            $member->action('attachment-chunk',['board'=>1]+$chunk,403);
            $member->action('attachment-chunk',['board'=>3]+$chunk,403);
            check(!glob($site.'/data/upload-parts/*.part'),'denied requests never stage a file');
            $stage=static function(int $board) use($member,$chunk): array {
                $result=$member->action('attachment-chunk',compact('board')+$chunk,200);
                return ['attachment_batch'=>json_decode($result,true,8,JSON_THROW_ON_ERROR)['batch'],'attachment_count'=>1];
            };
            $member->action('reply',$reply+$stage(2),403);
            $rules(['attach'=>[2],'download'=>[2]]);
            $html=$member->request('?p=topic&id=1');
            check(str_contains($html,'confidential.png') && str_contains($html,'name="attachment[]"'),'secondary group grants upload and download');
            if ($gd) $member->request('?p=preview&id=1&size=thumb');
            $guest->request('?p=file&id=1',null,404);
            $pending=$stage(1);
            $rules(['attach'=>'none','download'=>'members']);
            $member->action('create',$form+$pending,403);
            check(!glob($site.'/data/upload-parts/*.part') && (int)value('SELECT COUNT(*) FROM posts')===6
                && (int)value('SELECT COUNT(*) FROM files')===3 && (int)value('SELECT COUNT(*) FROM topics')===3,
                'a destination mismatch or revoked grant rejects the entire post and removes staged files');
            $member->action('reply',$reply);
            check($member->request('?p=file&id=1')===$png,'members can read while uploads are off');
            $guest->request('?p=file&id=1',null,404);
            $rules(['attach'=>'members','download'=>'none']);
            $member->action('reply',['id'=>1,'body'=>'A note for staff.']+$file);
            check((int)value('SELECT COUNT(*) FROM files')===4,'members can submit without download permission');
            $member->request('?p=file&id=4',null,404);

            // Same timestamp and author. The opening post is determined by
            // the same stable ordering as the discussion, never by ownership.
            foreach ([1,2] as $allowed) {
                $denied=3-$allowed;
                $rules(['new'=>$allowed===1?'members':'none','reply'=>$allowed===2?'members':'none']);
                $html=$member->request('?p=topic&id=1');
                check(str_contains($html,'?p=edit&amp;id='.$allowed.'"') && !str_contains($html,'?p=edit&amp;id='.$denied.'"'),
                    'edit links distinguish a topic starter from a reply');
                $member->request('?p=edit&id='.$allowed);
                $member->request('?p=edit&id='.$denied,null,403);
                $member->action('edit',['id'=>$denied,'body'=>'Forbidden edit.'],403);
                $member->action('edit',['id'=>$allowed,'body'=>'Edited post '.$allowed.'.']);
            }
            foreach (['locked','archived'] as $flag) {
                query("UPDATE topics SET $flag=1 WHERE id=1");
                $member->action('edit',['id'=>2,'body'=>'Closed edit.'],403);
                query("UPDATE topics SET $flag=0 WHERE id=1");
            }
            query('UPDATE posts SET hidden=1 WHERE id=1');
            check(str_contains($member->request('?p=topic&id=1'),'?p=edit&amp;id=2"'),
                'a hidden opening post does not turn a reply into a topic starter');
            $member->request('?p=edit&id=1',null,404);
            $member->request('?p=edit&id=2');
            $rules(['new'=>'members','reply'=>'none']);
            $member->request('?p=edit&id=2',null,403);
            $member->action('edit',['id'=>2,'body'=>'Wrong post type.'],403);
        });
    } finally {
        $db=$old;
        putenv($scan===false?'PHP_INI_SCAN_DIR':'PHP_INI_SCAN_DIR='.$scan);
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    attachmentRightsTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
