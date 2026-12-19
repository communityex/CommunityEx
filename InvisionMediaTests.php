<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/GalleryTests.php';

// Mixed INSERT column lists are intentional. A SQL NULL means no club,
// whereas an omitted club field says nothing about the forum's visibility.
function invisionPublicBoardTests(string $test,int $version):void {
    global $db;
    $private=$test.'/access';
    ensure(mkdir($private,0700),'Cannot create private access test.');
    putenv('CX_DATA='.$private);
    $db=connect(true);
    add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
    $sql=sqlFixture($version,'demo_')."INSERT INTO demo_core_groups(g_id,g_name,g_view_board) VALUES (2,'Guests',1);\n";
    $forum=static function(int $id,int $parent,array $changes=[],string $omit='',string $view='*',string $read='*')
        use(&$sql,$version):void {
        $fields=$changes+['id'=>$id,'parent_id'=>$parent,'name'=>"'Example $id'",'sub_can_post'=>1,
            'can_view_others'=>1,'hide_last_info'=>0,'redirect_on'=>0,'password'=>'NULL','club_id'=>'NULL'];
        if ($version===4) $fields+=['password_protected'=>0,'forum_type'=>"'discussion'"];
        unset($fields[$omit]);
        $sql.='INSERT INTO demo_forums_forums('.implode(',',array_keys($fields)).') VALUES ('.implode(',',$fields).");\n";
        $sql.="INSERT INTO demo_core_permission_index(perm_type,app,perm_type_id,perm_view,perm_2) VALUES ('forum','forums',$id,'$view','$read');\n";
    };
    $label=['sub_can_post'=>0,'can_view_others'=>0];
    $forum(101,-1,$label,'','*','');
    $forum(102,101);
    $forum(103,102,['club_id'=>0]);
    $forum(104,0);
    $forum(105,0,$label);
    $forum(106,105,['club_id'=>7]);
    $forum(107,101,['hide_last_info'=>1]);
    $forum(108,101,['can_view_others'=>0]);
    $forum(109,101,['password'=>"'sample-locked'"]);
    $forum(110,101,['redirect_on'=>1]);
    $forum(111,101,[],'',',7,');
    $forum(112,111);
    $forum(113,101,[],'','*',',7,');
    $forum(114,101,$label);
    $forum(115,101);
    $sql.="INSERT INTO demo_core_permission_index(perm_type,app,perm_type_id,perm_view,perm_2) VALUES ('forum','forums',115,'*','*');\n";
    $forum(116,101,['password'=>0]);
    foreach (['club_id','password','redirect_on','hide_last_info','can_view_others','sub_can_post'] as $index=>$missing)
        $forum(120+$index,101,[],$missing);
    if ($version===4) {
        $forum(130,101,['password_protected'=>1]);
        $forum(131,101,[],'password_protected');
        $forum(132,101,['forum_type'=>"'questions'"]);
        $forum(133,101,[],'forum_type');
    }
    $future=time()+604800;
    foreach ([[102,1,1,0,0],[101,1,1,0,0],[102,1,1,1,0],[102,1,$future,0,0],
        [102,1,1,0,1],[102,0,1,0,0],[112,1,1,0,0]] as $index=>[$board,$approved,$time,$archive,$scheduled]) {
        $id=200+$index;
        $sql.="INSERT INTO demo_forums_topics(tid,forum_id,title,approved,topic_firstpost,starter_id,start_date,topic_archive_status,is_future_entry)
            VALUES ($id,$board,'Guest topic $id',$approved,$id,12,$time,$archive,$scheduled);\n";
        $sql.="INSERT INTO demo_forums_posts(pid,topic_id,author_id,post_date,post,queued) VALUES ($id,$id,12,$time,'Post $id',0);\n";
    }
    $sql.="INSERT INTO demo_forums_posts(pid,topic_id,author_id,post_date,post,queued) VALUES (301,200,12,$future,'Scheduled reply',0);\n";
    file_put_contents($test.'/access.sql',$sql);
    $snapshot=$test.'/access-snapshot';
    (new Backup())->convert((string)$version,$test.'/access.sql',$snapshot,'demo_');
    check(!str_contains(file_get_contents($snapshot.'/forums.jsonl'),'sample-locked'),'never retain a forum secret');
    $run=static fn(bool $preview,callable $finish)=>(new Migrator())->run($snapshot,$preview,null,$finish)['extras'];
    $open=static fn():int=>restorePublicImportedBoards();
    rejects($open,'during import');
    check($run(true,$open)===4 && !value('SELECT 1 FROM boards'),'public forum rehearsal rolls back');
    check($run(true,static function():int {
        query("UPDATE source_acl SET readable=',7,' WHERE board=(SELECT local_id FROM legacy WHERE kind='forums' AND source_id='102')");
        return restorePublicImportedBoards();
    })===1,'a changed ACL excludes its descendants and unused category');
    check($run(false,$open)===4 && count(accessible(null))===4,'only safe, complete guest paths become public');
    check(array_column(rows("SELECT name FROM boards WHERE access='public' AND readonly=1 ORDER BY name"),'name')===
        ['Example 101','Example 102','Example 103','Example 104'],'read-only discussions under safe ancestors');
    check(!value("SELECT 1 FROM boards WHERE access NOT IN ('public','admin')") && !value('SELECT 1 FROM grants'),
        'no implicit grants to other groups');
    check(atomic($open)===0,'no repeated grants');
    withServer($private,static function(string $base):void {
        $guest=new TestClient($base);
        foreach (rows("SELECT t.id,t.title FROM topics t WHERE t.title LIKE 'Guest topic %'") as $topic) {
            $link='?p=topic&id='.$topic['id'];
            if ($topic['title']!=='Guest topic 200') $guest->request($link,null,404);
            else {
                $page=$guest->request($link);
                check(str_contains($page,'Post 200') && !str_contains($page,'Scheduled reply'),'guest sees only current approved posts');
            }
        }
    });
    $db=null;
}

// Exercise SQL conversion, preview rollback, linked bytes and the same HTTP
// authorization that a visitor encounters after a forum is opened.
function invisionMediaTests(string $dir):void {
    global $db;
    $previous=$db??null;
    $base=$dir.'/invision-files-'.bin2hex(random_bytes(8));
    $restore=[];
    foreach(['CX_DATA','CX_UPLOADS','CX_DOWNLOADS','CX_SCREENSHOTS','CX_DB_DRIVER','CX_ATTACHMENT_DIR',
        'CX_HTTPS','CX_LOCAL_ONLY','CX_CAPTCHA_MODE','CX_AUDIT_KEY','CX_SECURITY_PROFILE','CX_CHALLENGE_LOGIN'] as $key) {
        $restore[$key]=getenv($key);
        putenv($key);
    }
    try {
        putenv('CX_DB_DRIVER=sqlite');putenv('CX_LOCAL_ONLY=1');putenv('CX_CAPTCHA_MODE=off');
        $image=galleryTestPng(8,6);
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach([4,5] as $version) {
            $test="$base/v$version";
            ensure(mkdir("$test/data",0700,true),'Cannot create private fixture.');
            putenv("CX_DATA=$test/data");
            foreach(['uploads','downloads','screenshots'] as $root){
                ensure(mkdir("$test/$root/monthly_2026_01",0700,true),'Cannot initialize library.');
                putenv('CX_'.strtoupper($root).'='.realpath("$test/$root"));
            }
            if(!is_file(__DIR__.'/public/index.php'))child(['build']);
            $source="$test/backup.sql".($version===4?'.gz':'');
            $sql=sqlFixture($version,'demo_').<<<'SQL'
                INSERT INTO demo_core_members(member_id,name,member_group_id,pp_photo_type,pp_main_photo,pp_thumb_photo,pp_cover_photo,pp_cover_offset) VALUES
                    (20,'Icon',7,'custom',NULL,'monthly_2026_01/icon.png','monthly_2026_01/landscape.png',47),
                    (21,'Full',7,'custom','monthly_2026_01/full.png','unused.png','../secret.png',0),
                    (22,'Link',7,'custom','https://example.invalid/avatar.png','unused.png','https://example.invalid/x.jpg',0),
                    (23,'External',7,'gravatar','unused.png',NULL,NULL,NULL);
                INSERT INTO demo_forums_archive_posts(archive_id,archive_original_pid,archive_topic_id,archive_author_id,archive_content_date,archive_content,archive_queued) VALUES
                    (9,191,9,12,1460000002,'Archived',0),(192,0,9,12,1460000003,'Hidden archive',1),
                    (10,193,9,12,1460000004,'Missing visibility',NULL),
                    (11,194,9,12,1460000005,'Ambiguous public archive ID',0),
                    (194,195,9,12,1460000006,'Conflicting private archive ID',1);
                INSERT INTO demo_core_message_topics(mt_id,mt_title,mt_date,mt_is_deleted) VALUES
                    (2,'Deleted',1460000001,1),(3,'Active',1460000001,0);
                INSERT INTO demo_core_message_posts(msg_id,msg_topic_id,msg_author_id,msg_date,msg_post) VALUES
                    (2,2,12,1460000002,'Deleted'),(3,3,12,1460000002,'Private');
                INSERT INTO demo_core_message_topic_user_map(map_topic_id,map_user_id,map_user_active,map_user_banned)
                    VALUES (3,12,1,0),(3,15,0,0);
                INSERT INTO demo_core_attachments(attach_id,attach_file,attach_location,attach_filesize,attach_moderation_status) VALUES
                    (41,'Original.txt','monthly_2026_01/post #1.dat',4,'approved'),
                    (42,'Private.txt','monthly_2026_01/private.dat',7,'skipped'),
                    (43,'Description.pdf','monthly_2026_01/docs.dat',3,'approved'),
                    (44,'Withheld','pending',1,'pending'),
                    (45,'Escaped','../outside.dat',1,'approved'),
                    (46,'Bad','https://example.invalid/missing',1,'approved'),
                    (47,'Unused','unclaimed',1,'approved'),
                    (48,'Missing','nosuch.txt',3,'approved'),
                    (49,'Empty segment','bad//segment',1,'approved'),
                    (50,'Negative','negative.dat',-10,'approved'),
                    (51,'Old.txt','monthly_2026_01\\archive.dat',3,'approved'),
                    (52,'Hidden.txt','monthly_2026_01/hidden.dat',6,'approved'),
                    (53,'Unknown','unknown',1,NULL);
                INSERT INTO demo_core_attachments_map(attachment_id,location_key,id1,id2,id3) VALUES
                    (41,'forums_Forums',9,80,NULL),(41,'forums_Forums',9,80,NULL),
                    (41,'forums_Forums',9,82,NULL),(41,'forums_Forums',7,80,NULL),
                    (42,'core_Messaging',3,3,NULL),(42,'core_Messaging',2,3,NULL),(42,'core_Messaging',2,2,NULL),
                    (43,'downloads_Downloads',1,NULL,'desc'),(43,'downloads_Downloads',1,8,'review'),
                    (43,'downloads_Downloads',1,9,NULL),(43,'downloads_Downloads',1,10,'changelog'),
                    (43,'downloads_Downloads',1,11,'desc'),(43,'core_Signatures',12,NULL,NULL),
                    (44,'forums_Forums',9,80,NULL),(45,'forums_Forums',9,80,NULL),(46,'forums_Forums',9,80,NULL),
                    (48,'forums_Forums',9,80,NULL),(49,'forums_Forums',9,80,NULL),(50,'forums_Forums',9,80,NULL),
                    (51,'forums_Forums',9,191,NULL),(51,'forums_Forums',9,9,NULL),(52,'forums_Forums',9,192,NULL),
                    (52,'forums_Forums',9,193,NULL),(52,'forums_Forums',9,194,NULL),
                    (53,'forums_Forums',9,80,NULL),(54,'forums_Forums',9,80,NULL);
                INSERT INTO demo_downloads_files(file_id,file_name,file_cat,file_open,file_cost,file_submitted) VALUES
                    (2,'Paid',1,1,12,1460000000),(3,'Secret',1,0,0,1460000000);
                INSERT INTO demo_downloads_files_records(record_id,record_file_id,record_type,record_location,record_realname,record_size,record_backup,record_hidden) VALUES
                    (101,1,'upload','monthly_2026_01/package.dat','Original.zip',6,0,0),
                    (102,1,'ssupload','monthly_2026_01/screen.dat','Preview.png',0,0,0),
                    (103,1,'upload','old','old.zip',10,1,0),(104,1,'upload','hidden','hidden.zip',10,0,1),
                    (105,1,'link','https://example.invalid/remote','remote.zip',10,0,0),
                    (106,2,'upload','paid.dat','paid.zip',4,0,0),(107,3,'upload','secret.dat','secret.zip',6,0,0),
                    (108,9,'upload','orphan','orphan.zip',10,0,0),(109,1,'upload','/escape','bad.zip',10,0,0),
                    (110,1,'upload','unknown','unknown.zip',10,NULL,0);
                SQL;
            file_put_contents($source,$version===4?gzencode($sql):$sql);
            $snapshot=$test.'/snapshot';
            $report=(new Backup())->convert((string)$version,$source,$snapshot,'demo_');
            check($report['media']===['posts'=>3,'archived posts'=>3,'messages'=>1,'download descriptions'=>1,
                'avatars'=>2,'download packages'=>3,'screenshots'=>1],'Invision media source counts');
            foreach(['duplicate attachment associations'=>1,'missing attachment records'=>1,
                'withheld or unknown attachment moderation'=>3,'attachments without a source mapping'=>1,
                'unmatched post attachments'=>3,'unmatched or deleted message attachments'=>2,
                'archived posts without a visibility flag'=>1,
                'download attachments requiring separate visibility review'=>4,'unsupported attachment locations'=>1,
                'invalid attachment locations or sizes'=>4,'custom avatars using only a thumbnail'=>1,
                'custom avatars without a usable storage path'=>1,'hidden, historical or uncertain download records'=>3,
                'unmatched download records'=>1,'external or unsupported download records'=>1,
                'invalid download locations or sizes'=>1] as $label=>$count)
                check(($report['review'][$label]??0)===$count,'Review report for '.$label);
            $db=connect(true);
            add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
            $import=new Migrator();
            check($import->run($snapshot)['rows']['media']===14 && !value('SELECT count(*) FROM files'),'media preview rollback');
            check($import->run($snapshot,false)['rows']['media']===14,'media associations applied');
            check($import->run($snapshot,false)['status']==='already imported','repeat leaves associations unchanged');
            foreach(['uploads/monthly_2026_01/post #1.dat'=>'post','uploads/monthly_2026_01/private.dat'=>'private',
                'uploads/monthly_2026_01/docs.dat'=>'doc','uploads/monthly_2026_01/archive.dat'=>'old',
                'uploads/monthly_2026_01/hidden.dat'=>'hidden','uploads/monthly_2026_01/icon.png'=>$image,
                'uploads/monthly_2026_01/full.png'=>$image,'downloads/monthly_2026_01/package.dat'=>'binary',
                'downloads/paid.dat'=>'paid','downloads/secret.dat'=>'secret','screenshots/monthly_2026_01/screen.dat'=>$image] as $key=>$bytes)
                file_put_contents("$test/$key",$bytes);
            // A fresh import has no byte count for custom avatars. Bootstrap
            // only their lengths, without granting profile or file access.
            $icon=(int)value("SELECT id FROM users WHERE name='Icon'");
            $pending=profileAvatarFile($icon);
            check(value("SELECT count(*) FROM history WHERE dataset='core_member_covers'")===1,'only safe local covers are staged');
            file_put_contents("$test/uploads/monthly_2026_01/landscape.png",$image);
            check($pending>0,'unscanned avatar recognized in authorized uploads library');
            putenv('CX_UPLOADS');
            check(!profileAvatarFile($icon) && checkMedia(false,true)===[] && !value("SELECT 1 FROM media WHERE state<>'pending'"),
                'no automatic scan without approved uploads');
            putenv('CX_UPLOADS='.realpath("$test/uploads"));
            withServer($test,static function(string $base) use($pending,$icon,$image) {
                $guest=new TestClient($base);
                $link='?p=preview&id='.$pending;
                $banner='?p=profile-cover&id='.$icon;
                $guest->request($link,null,404);
                $guest->request($banner,null,404);
                query('UPDATE users SET listed=1 WHERE id=?',[$icon]);
                $profile=$guest->request('?p=member&id='.$icon);
                check(str_contains($profile,'?p=profile-cover&amp;id='.$icon.'" data-cover-offset="47"')
                    && !str_contains($profile,'landscape.png') && $guest->request($banner)===$image,'mapped cover served by member ID');
                configure('profile_avatars','0');
                $guest->request($banner,null,404);
                configure('profile_avatars','1');
                check(str_contains($guest->request('?p=member&id='.$icon),'?p=preview&amp;id='.$pending.'"')
                    && $guest->request($link)===$image,'listed photo loads without a background scan');
                $guest->request('?p=file&id='.$pending,null,404);
                query('UPDATE files SET bytes=1 WHERE id=?',[$pending]);
                check($guest->request($link)===$image,'avatar preview allows a stale imported length');
                query("UPDATE media SET state='size mismatch',expected=1 WHERE file=?",[$pending]);
                check(profileAvatarFile($icon)===$pending && $guest->request($link)===$image,'resized imported avatar');
                $guest->request('?p=file&id='.$pending,null,404);
                query('UPDATE media SET sha256=? WHERE file=?',[hash('sha256','different'),$pending]);
                $guest->request($link,null,404);
                query("UPDATE media SET state='pending',expected=0,sha256=NULL WHERE file=?",[$pending]);
                query('UPDATE files SET bytes=0 WHERE id=?',[$pending]);
                query('UPDATE users SET listed=0 WHERE id=?',[$icon]);
                $guest->request($banner,null,404);
                check(!value("SELECT 1 FROM media WHERE state<>'pending'"),'previews never write back to the library or cache');
            });
            check(checkMedia(false,true)===['uploads'=>['present'=>2]] && checkMedia(false,true)===[],
                'scan fresh avatars only once');
            $portrait=profileAvatarFile($icon);
            check($portrait && value('SELECT bytes FROM files WHERE id=?',[$portrait])===strlen($image) &&
                value("SELECT COUNT(*) FROM media WHERE state='pending'")===12,'other imported files still await manual checks');
            withServer($test,static function(string $base) use($portrait,$icon,$image) {
                $guest=new TestClient($base);
                $link='?p=preview&id='.$portrait;
                $guest->request($link,null,404);
                query('UPDATE users SET listed=1 WHERE id=?',[$icon]);
                check(str_contains($guest->request('?p=member&id='.$icon),'?p=preview&amp;id='.$portrait.'"') &&
                    $guest->request($link)===$image,'listed profile shows the imported avatar before a full scan');
                query('UPDATE users SET blocked=1 WHERE id=?',[$icon]);
                $guest->request($link,null,404);
                query('UPDATE users SET blocked=0,listed=0 WHERE id=?',[$icon]);
            });
            $scan=checkMedia(true);
            check($scan['uploads']['verified']===9 && $scan['uploads']['missing']===1 && $scan['screenshots']['verified']===1
                && $scan['downloads']['verified']===3,'verify copied file tree without basename substitution');
            check(value("SELECT count(*) FROM history WHERE dataset='core_attachments_map'")===27,'preserve withheld association metadata');
            query("UPDATE users SET password=? WHERE email IN ('reader@example.test','lee@example.test')",[$hash]);
            withServer($test,function(string $base)use($password,$image,$test) {
                $guest=new TestClient($base);
                $participant=new TestClient($base);
                $former=new TestClient($base);
                foreach(['reader'=>$participant,'lee'=>$former] as $name=>$visitor){
                    $visitor->request('?p=login');
                    $visitor->action('login',['email'=>$name.'@example.test','password'=>$password]);
                }
                $ids=array_column(rows('SELECT id,name FROM files ORDER BY id'),'id','name');
                $file='?p=file&id=';
                $view='?p=preview&id=';
                check($participant->request($file.$ids['Private.txt'])==='private','participant can read only assigned message bytes');
                $former->request($file.$ids['Private.txt'],null,404);
                $guest->request($file.$ids['Old.txt'],null,404);
                $guest->request($file.$ids['Original.zip'],null,404);
                $guest->request($view.$ids['icon.png'],null,404);
                query("UPDATE boards SET access='public'");
                query("UPDATE collections SET access='public'");
                query("UPDATE users SET listed=1 WHERE name='Icon'");
                check($guest->request($view.$ids['icon.png'])===$image,'thumbnail-only custom avatar');
                check($guest->request($file.$ids['Original.txt'])==='post','post file can be opened');
                check($guest->request($file.$ids['Old.txt'])==='old','archived source ID remapped');
                $hidden=rows("SELECT id FROM files WHERE name='Hidden.txt'");
                check(count($hidden)===2,'skip the conflicting archive reference');
                foreach ($hidden as $item) $guest->request($file.$item['id'],null,404);
                $guest->request($file.$ids['Missing'],null,404);
                check($guest->request($file.$ids['Description.pdf'])==='doc','direct download description attachment');
                check($guest->request($file.$ids['Original.zip'])==='binary','package uses separate download root');
                check($guest->request($view.$ids['Preview.png'])===$image,'screenshot uses separate screenshot root');
                $guest->request($file.$ids['paid.zip'],null,404);
                $guest->request($file.$ids['secret.zip'],null,404);
                file_put_contents("$test/downloads/monthly_2026_01/package.dat",'mutate');
                $guest->request($file.$ids['Original.zip'],null,404);
                query("UPDATE boards SET access='admin'");
                $guest->request($file.$ids['Old.txt'],null,404);
                query('DELETE FROM participants');
                $participant->request($file.$ids['Private.txt'],null,404);
            });
            $db=null;
            invisionPublicBoardTests($test,$version);
        }
    } finally {
        $db=$previous;
        foreach($restore as $key=>$value)putenv($value===false?$key:$key.'='.$value);
    }
}

if(realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__){
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-invision-files-'.bin2hex(random_bytes(12));
    ensure(mkdir($dir,0700),'Cannot create media test directory.');
    try {invisionMediaTests($dir);echo "PASS $checks assertions.\n";}
    finally {clearTestDir($dir);}
}
