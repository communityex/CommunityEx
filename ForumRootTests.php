<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) require_once __DIR__.'/tests.php';
require_once __DIR__.'/Media.php';
require_once __DIR__.'/ImportMediaHints.php';

// Exercise actual dump readers so a column, prefix or option name mismatch
// cannot be hidden by injecting a precomputed list of paths into the planner.
function forumRootHintTests(string $base,string $old,callable $config): void {
    $parent=dirname($old);
    foreach (['assets/posts','assets/packages','assets/pictures','assets/private/attachments','mirror/posts'] as $dir)
        ensure(mkdir($parent.'/'.$dir,0700,true),'Cannot create an external library fixture.');
    $posts=realpath($parent.'/assets/posts');
    $packages=realpath($parent.'/assets/packages');
    $pictures=realpath($parent.'/assets/pictures');
    $internal=realpath($parent.'/assets/private/attachments');
    $policy=['root'=>$old,'nearby'=>['assets/posts','assets/packages','assets/pictures','assets/private/attachments']];
    $config([$policy]);
    $settings=<<<'SQL'
INSERT INTO demo_core_sys_conf_settings (conf_key,conf_value) VALUES
 ('upload_dir','/legacy/obsolete'),
 ('upload_settings','{"filestorage__core_Attachment":"9","filestorage__downloads_Files":7,"filestorage__downloads_Screenshots":"8"}');
INSERT INTO demo_core_file_storage (id,method,configuration) VALUES
 (2,'FileSystem','{"dir":"{root}/downloads"}'),
 (7,'FileSystem','{"dir":"{root}/../assets/packages","url":"packages"}'),
 (8,'FileSystem','{"dir":"/old-host/assets/pictures"}'),
 (9,'FileSystem','{"dir":"../assets/posts","url":"https://example.invalid/ignored"}');
SQL;
    foreach ([4,5] as $version) {
        $platform='invision'.$version;
        $dest=$base.'/hints-'.$platform;
        file_put_contents($dest.'.sql',sqlFixture($version,'demo_').$settings);
        $hints=new ImportMediaHints();
        (new Backup())->convert((string)$version,$dest.'.sql',$dest,'demo_',$hints);
        $expected=['uploads'=>['../assets/posts'],'downloads'=>['../assets/packages'],'screenshots'=>['/old-host/assets/pictures']];
        check($hints->paths()==$expected,"$platform maps upload_settings IDs in either order and ignores unused stores");
        $plan=ForumRoot::plan($platform,$old,$dest,$hints->paths());
        check($plan===['uploads'=>$posts,'downloads'=>$packages,'screenshots'=>$pictures],"$platform maps approved external libraries by area");
        check(!str_contains(file_get_contents($dest.'/manifest.json'),'old-host'),"$platform source paths stay outside the manifest");
    }
    $dumps=[
        'smf'=><<<'SQL'
INSERT INTO demo_settings (variable,value) VALUES ('attachmentUploadDir','{"2":"/old/assets/posts"}');
INSERT INTO demo_membergroups (id_group,group_name) VALUES (2,'Members');
INSERT INTO demo_members (id_member,member_name,id_group) VALUES (1,'Reader',2);
INSERT INTO demo_categories (id_cat,name) VALUES (1,'Group');
INSERT INTO demo_boards (id_board,id_cat,id_parent,name) VALUES (1,1,0,'Board');
INSERT INTO demo_topics (id_topic,id_board,id_first_msg) VALUES (1,1,1);
INSERT INTO demo_messages (id_msg,id_topic,id_member,poster_time,subject,body) VALUES (1,1,1,1,'Test','Body');
SQL,
        'mybb'=><<<'SQL'
INSERT INTO demo_settings (name,value) VALUES ('uploadspath','../assets/posts');
INSERT INTO demo_usergroups (gid,title) VALUES (2,'Members');
INSERT INTO demo_users (uid,username,usergroup) VALUES (1,'Reader',2);
INSERT INTO demo_forums (fid,pid,type,name) VALUES (1,0,'f','Board');
INSERT INTO demo_threads (tid,fid,subject,dateline) VALUES (1,1,'Test',1);
INSERT INTO demo_posts (pid,tid,dateline,message) VALUES (1,1,1,'Body');
SQL,
        'phpbb'=><<<'SQL'
INSERT INTO demo_config (config_name,config_value) VALUES ('upload_path','/legacy/assets/posts');
INSERT INTO demo_groups (group_id,group_name) VALUES (2,'Members');
INSERT INTO demo_users (user_id,username,group_id) VALUES (1,'Reader',2);
INSERT INTO demo_forums (forum_id,parent_id,forum_type,forum_name) VALUES (1,0,1,'Board');
INSERT INTO demo_topics (topic_id,forum_id,topic_title,topic_time) VALUES (1,1,'Test',1);
INSERT INTO demo_posts (post_id,topic_id,post_time,post_text) VALUES (1,1,1,'Body');
SQL,
        'xenforo'=><<<'SQL'
INSERT INTO demo_option (option_id,option_value) VALUES ('internalDataPath','../assets/private/');
INSERT INTO demo_user_group (user_group_id,title) VALUES (2,'Members');
INSERT INTO demo_user (user_id,username,user_group_id) VALUES (1,'Reader',2);
INSERT INTO demo_node (node_id,parent_node_id,title,node_type_id) VALUES (1,0,'Board','Forum');
INSERT INTO demo_thread (thread_id,node_id,title,post_date) VALUES (1,1,'Test',1);
INSERT INTO demo_post (post_id,thread_id,post_date,message) VALUES (1,1,1,'Body');
SQL
    ];
    foreach ($dumps as $platform=>$sql) {
        $dest=$base.'/hints-'.$platform;
        file_put_contents($dest.'.sql',$sql);
        $hints=new ImportMediaHints();
        (new OtherForums($platform,'demo_',$hints))->convert($dest.'.sql',$dest);
        $target=$platform==='xenforo'?$internal:$posts;
        $expected=['uploads'=>$target];
        if ($platform==='smf') $expected['downloads']=realpath($old.'/downloads');
        check(ForumRoot::plan($platform,$old,$dest,$hints->paths())===$expected,"$platform uses the matching approved external library");
    }

    $hints=new ImportMediaHints();
    foreach (['https://example.invalid/files','//example.invalid/share/files','file:///tmp','php://filter',
        'C:/files:stream','{unsafe}/files','a:1:{i:0;s:4:"path";}',"bad\0path"] as $bad)
        $hints->setting('smf','attachmentUploadDir',$bad);
    $hints->setting('phpbb','unrelated','/legacy/assets/posts');
    $stores=$hints->invision('core_file_storage',['id','configuration','method']);
    $stores(['id'=>8,'method'=>'S3','configuration'=>'{"dir":"../assets/posts"}']);
    $options=$hints->invision('core_sys_conf_settings',['conf_value','conf_key']);
    $options(['conf_key'=>'upload_settings','conf_value'=>'{"filestorage__core_Attachment":8}']);
    check($hints->paths()===[],'remote storage, code, malformed paths and unrelated settings ignored');

    $empty=$base.'/no-files';
    $config([$old]);
    $hint=['uploads'=>[$posts]];
    check(ForumRoot::plan('mybb',$old,$empty,$hint)===['uploads'=>realpath($old.'/uploads')],'a dump cannot authorize an absolute directory');
    putenv('CX_UPLOADS='.$posts);
    check(ForumRoot::plan('mybb',$old,$empty,$hint)===['uploads'=>$posts],'operator library available to matching hint');
    putenv('CX_UPLOADS');
    $config([['root'=>$old,'nearby'=>['assets/posts','mirror/posts']]]);
    rejects(fn()=>ForumRoot::plan('mybb',$old,$empty,['uploads'=>['/old/posts']]),'equally well');
    $probe=$base.'/sample-files';
    ensure(mkdir($probe,0700),'Cannot create media sample fixture.');
    $sample=['root'=>'uploads','path'=>'sample.bin','bytes'=>4];
    file_put_contents($probe.'/media.jsonl',json_encode($sample,JSON_THROW_ON_ERROR)."\n");
    file_put_contents($posts.'/sample.bin','test');
    file_put_contents($parent.'/mirror/posts/sample.bin','test');
    rejects(fn()=>ForumRoot::plan('mybb',$old,$probe),'equally well');
    file_put_contents($parent.'/mirror/posts/sample.bin','wrong size');
    check(ForumRoot::plan('mybb',$old,$probe,['uploads'=>['../mirror/posts']])===['uploads'=>$posts],
        'exact size beats a stale external path hint');
    ensure(mkdir($parent.'/media/uploads',0700,true),'Cannot create base media fixture.');
    file_put_contents($parent.'/media/uploads/sample.bin','test');
    $config([['base'=>$parent]]);
    check(ForumRoot::plan('mybb',$old,$probe)===['uploads'=>realpath($parent.'/media/uploads')],
        'approved base recognizes a matching sibling media layout without a hint');
    $config([$old]);
    check(ForumRoot::plan('mybb',$old,$probe,['uploads'=>['../media/uploads']])===['uploads'=>realpath($old.'/uploads')],
        'exact approval does not inherit adjacent locations from an earlier base');
    $config([['root'=>$old,'constants'=>['INTERNAL_DATA_PATH'=>dirname($internal)]]]);
    check(ForumRoot::plan('xenforo',$old,$empty)===['uploads'=>$internal],'explicit internal data path adds its attachments folder');
    $config([['root'=>$old,'constants'=>['UPLOAD_PATH'=>$posts,'DOWNLOADS_DIR'=>$packages,'SCREENSHOTS_PATH'=>$pictures]]]);
    check(ForumRoot::plan('invision5',$old,$empty)===['uploads'=>$posts,'downloads'=>$packages,'screenshots'=>$pictures],'approved constants need no dump hints');
    $config([['root'=>$old,'constants'=>['UPLOAD_PATH'=>dataDir()]]]);
    rejects(fn()=>ForumRoot::plan('mybb',$old,$empty),'separate private folder');
    foreach ([['nearby'=>['../assets']],['constants'=>['UNKNOWN'=>$posts]],['constants'=>['UPLOAD_PATH'=>'relative']]] as $invalid) {
        $config([['root'=>$old]+$invalid]);
        rejects('ForumRoot::options',isset($invalid['constants']['UPLOAD_PATH'])?'absolute':'forum-roots.json');
    }
    $config([$old]);
}

function forumRootTests(string $dir): void {
    global $db;
    $prev=$db??null;
    $env=[];
    foreach (['CX_DATA','CX_FORUM_ROOT','CX_UPLOADS','CX_DOWNLOADS','CX_SCREENSHOTS','CX_ATTACHMENT_DIR'] as $var) {
        $env[$var]=getenv($var);
        putenv($var);
    }
    try {
        $base=realpath($dir).'/forum-root';
        $private=$base.'/private';
        $backup=$base.'/migration';
        $old=$backup.'/old forum';
        $json=$private.'/forum-roots.json';
        $snapshot=$base.'/snapshot';
        foreach ([$private,$old.'/uploads/2020',$old.'/attachments',$old.'/internal_data/attachments',
            $old.'/files',$old.'/downloads',$old.'/screenshots',$old.'/custom/package',
            $backup.'-other/uploads',$backup.'/empty',$backup.'/shared/uploads',$base.'/records'] as $d)
            ensure(mkdir($d,0700,true),'Cannot create forum folder fixture.');
        putenv('CX_DATA='.$private);
        $db=connect(true);
        add('users',['name'=>'Operator','role'=>'admin','joined'=>1]);
        $config=static function(array $items) use($json):void {
            file_put_contents($json,json_encode($items,JSON_THROW_ON_ERROR));
        };
        $plan=static fn(string $platform,string $root)=>ForumRoot::plan($platform,$root,$snapshot);
        $root=realpath($old);
        $uploads=realpath($old.'/uploads');
        check(ForumRoot::options()===[] && $plan('mybb','')===[],'forum media optional by default');
        rejects(fn()=>$plan('mybb',$old),'approved');
        putenv('CX_FORUM_ROOT='.$old);
        check(ForumRoot::options()===[$root],'operator environment accepted');
        check($plan('smf',$old.'/')===['uploads'=>realpath($old.'/attachments'),'downloads'=>realpath($old.'/downloads')],
            'SMF attachments and Downloads System packages have separate roots');
        foreach (['xenforo'=>'internal_data/attachments','phpbb'=>'files','mybb'=>'uploads'] as $driver=>$sub)
            check($plan($driver,$old.'/')===['uploads'=>realpath($old.'/'.$sub)],'forum media layout '.$driver);
        foreach (['invision4','invision5'] as $driver) {
            check($plan($driver,$old)===['uploads'=>$uploads,'downloads'=>realpath($old.'/downloads'),
                'screenshots'=>realpath($old.'/screenshots')],'separate libraries '.$driver);
        }
        rejects(fn()=>$plan('mybb',$backup.'/shared'),'approved');
        putenv('CX_FORUM_ROOT');
        $config([['base'=>$backup]]);
        $shared=realpath($backup.'/shared/uploads');
        check($plan('invision5',$backup.'/shared')===['uploads'=>$shared,'downloads'=>$shared,'screenshots'=>$shared],
            'shared uploads without SQL metadata');
        $protected=$backup.'/shared/downloads_protect_example';
        ensure(mkdir($protected,0700),'Sample protected package folder.');
        check($plan('invision4',$backup.'/shared')['downloads']===realpath($protected),'unique protected downloads folder');
        ensure(mkdir($protected.'_other',0700),'Second protected package folder.');
        rejects(fn()=>$plan('invision5',$backup.'/shared'),'Multiple protected');
        $config([['base'=>$backup],['root'=>$backup.'/shared','libraries'=>['downloads'=>'downloads_protect_example']]]);
        check($plan('invision5',$backup.'/shared')['downloads']===realpath($protected),'operator resolves a protected directory collision');
        rejects(fn()=>$plan('mybb',$backup.'-other'),'approved');
        rejects(fn()=>$plan('mybb',$backup.'/empty'),'No media folders');
        foreach (['.', '/', 'relative/forum', 'https://example.test/forum','file:///etc','php://filter',
            $old.'/../shared', $old.'/./uploads', $old.'//nested', $old.'/folder.', $old."\0sample"] as $bad)
            rejects(fn()=>$plan('smf',$bad),'absolute');
        if (PHP_OS_FAMILY==='Windows') {
            check($plan('mybb',strtolower(str_replace('\\','/',$root)))!==[],'drive letter case and path separators');
            foreach (['C:oldforum','C:/','//./pipe/data','//?/C:/oldforum','C:/oldforum:stream','C:/NUL/foo','//host/share']
                as $bad) rejects(fn()=>$plan('smf',$bad),'absolute');
            // No network access. The server and share are approved lexically only.
            $config(['//nas.example.test/share/test forum']);
            check(ForumRoot::options()===['\\\\nas.example.test\\share\\test forum'],'UNC spelling normalized');
            rejects(fn()=>$plan('invision5','\\\\other.example.test\\share\\test forum'),'approved');
        } elseif (function_exists('symlink') && @symlink($old,$backup.'/linked')) {
            try {rejects(fn()=>$plan('mybb',$backup.'/linked'),'absolute');}
            finally {unlink($backup.'/linked');}
        }
        $config([['root'=>$old,'libraries'=>['uploads'=>'../private']]]);
        rejects('ForumRoot::options','forum-roots.json');
        $config([['base'=>$backup],['root'=>$old,'libraries'=>['downloads'=>'custom/package']]]);
        check($plan('invision4',$old)['downloads']===realpath($old.'/custom/package'),'operator mapping overrides base');
        $config([$old]);
        forumRootHintTests($base,$old,$config);
        $records=$base.'/records';
        foreach (['../config','/attachments/file','https://example.invalid/file','private.php','hidden.PHTML','.env'] as $bad) {
            file_put_contents($records.'/media.jsonl',json_encode(['root'=>'uploads','path'=>$bad])."\n");
            rejects(fn()=>ForumRoot::plan('mybb',$old,$records),'automatic linking');
        }
        file_put_contents($old.'/downloads/photo.zip','size mismatch');
        file_put_contents($old.'/uploads/photo.zip','test');
        file_put_contents($records.'/media.jsonl',json_encode(['root'=>'downloads','path'=>'photo.zip','bytes'=>4])."\n");
        check(ForumRoot::plan('invision5',$old,$records)['downloads']===$uploads,'sample sizes distinguish shared folders');
        putenv('CX_ATTACHMENT_DIR='.$uploads);
        rejects(fn()=>$plan('mybb',$old),'separate private folder');
        putenv('CX_ATTACHMENT_DIR');
        $config([$private]);
        rejects(fn()=>$plan('smf',$private),'separate private folder');
        $config([$old]);

        // Exercise the real migration transaction, including a failed commit
        // and the resulting attachment lookup. Source files stay untouched.
        fixture(5,$snapshot);
        $manifest=json_decode(file_get_contents($snapshot.'/manifest.json'),true);
        $manifest['files']['media']=snapshotFile($snapshot,'media',[[
            'id'=>41,'kind'=>'post','parent'=>73,'root'=>'uploads','path'=>'2020/ex.bin','name'=>'demo.bin','bytes'=>4
        ]]);
        file_put_contents($snapshot.'/manifest.json',json_encode($manifest,JSON_THROW_ON_ERROR));
        file_put_contents($old.'/uploads/2020/ex.bin','demo');
        $map=$plan('invision5',$root);
        $save=static fn()=>ForumRoot::apply('invision5',$root,$map);
        $import=static fn(bool $preview,callable $guard)=>(new Migrator())->run($snapshot,$preview,$guard);
        $import(true,$save);
        check(!chosenRoot('uploads') && !setting('import_media_folders'),'dry run leaves paths unchanged');
        rejects(fn()=>$import(false,static function()use($save){$save();throw new Problem('Test abort');}),'Test abort');
        check(!chosenRoot('uploads') && !setting('import_media_folders'),'aborted import rolls back all roots');
        rejects(fn()=>ForumRoot::apply('invision5',$root,['uploads'=>$private]),'changed');
        $config([]);
        rejects(fn()=>$import(false,$save),'approved');
        $config([$old]);
        $import(false,$save);
        check(!file_exists($private.'/storage.json') && chosenRoot('uploads')===$uploads,'approval persists without storage file writes');
        $file=one('SELECT f.* FROM files f JOIN media m ON m.file=f.id');
        [$stream,$length]=openLinkedFile($file);
        check($length===4 && stream_get_contents($stream)==='demo','single root resolves a linked post file');
        fclose($stream);
        $config([]);
        check(!chosenRoot('uploads') && !openLinkedFile($file),'revocation removes access to the imported library');
        $config([$old]);
        check(chosenRoot('uploads')===$uploads,'current operator may approve again');
        $external=realpath($backup.'/assets/posts');
        $config([['root'=>$old,'nearby'=>['assets/posts']]]);
        $outside=ForumRoot::plan('mybb',$old,$base.'/no-files',['uploads'=>['../assets/posts']]);
        $config([$old]);
        rejects(fn()=>ForumRoot::apply('mybb',$old,$outside),'changed');
        check(chosenRoot('uploads')===$uploads,'revocation between preview and apply preserves the previous choice');
        $config([['root'=>$old,'nearby'=>['assets/posts']]]);
        atomic(fn()=>ForumRoot::apply('mybb',$old,$outside));
        check(chosenRoot('uploads')===$external,'approved external library persisted');
        ensure(mkdir($external.'/2020',0700),'Cannot create external post fixture.');
        file_put_contents($external.'/2020/ex.bin','copy');
        [$stream,$length]=openLinkedFile($file);
        check($length===4 && stream_get_contents($stream)==='copy','linked file opens from the approved external location');
        fclose($stream);
        $config([$old]);
        check(chosenRoot('uploads')===null && !openLinkedFile($file),'revoking an external library closes access while the forum root stays approved');
        configure('import_media_folders',json_encode(['platform'=>'mybb','root'=>$root,'plan'=>['uploads'=>$private]]));
        configure('path_uploads',$private);
        check(chosenRoot('uploads')===null,'restored database cannot select an unapproved directory');
        echo "Single forum roots, six layouts, private media and atomic selection passed.\n";
    } finally {
        $db=$prev;
        foreach ($env as $key=>$value) putenv($key.($value!==false?'='.$value:''));
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    putenv('CX_DB_DRIVER=sqlite');
    $folder=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-root-tests-'.bin2hex(random_bytes(10));
    ensure(mkdir($folder,0700),'Cannot create isolated root tests directory.');
    try {
        forumRootTests($folder);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($folder);}
}
