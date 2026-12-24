<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/Actions.php';
require_once __DIR__.'/Views.php';
require_once __DIR__.'/AdminImports.php';

function adminImportPageHtml(): string {
    ob_start();
    try {adminImportsPage();return ob_get_contents();}
    finally {ob_end_clean();}
}

// Exercise both former ceilings with valid posts. Avoid constructing the whole
// test dump in memory, even on a memory-constrained local PHP installation.
function adminImportLargeSample(string $path): void {
    $file=fopen($path,'ab');
    try {
        $text=str_repeat('A project update from the workshop. ',12);
        fwrite($file,"\nINSERT INTO custom_posts (pid,tid,uid,dateline,message,visible) VALUES\n");
        for ($i=1;$i<=20000;$i++) {
            $row='('.($i+5).',4,9,'.($i+14).",'$text$i',1)".($i===20000?";\n":",\n");
            ensure(fwrite($file,$row)===strlen($row),'Could not stage synthetic large backup.');
        }
    } finally {fclose($file);}
}

function adminOwnerRightsTests(string $dir,bool $web): void {
    global $db,$admin;
    $root=$dir.'/owner-rights';
    ensure(mkdir($root.'/import-inbox',0700,true),'Cannot create owner test fixture.');
    putenv('CX_DATA='.$root);
    $db=connect(true);
    $secret=bin2hex(random_bytes(18));
    $hash=passwordFor($secret);
    add('users',['name'=>'Installer','role'=>'admin','joined'=>1,'password'=>$hash,'email'=>'reader@example.test']);
    configure('registration','closed');
    $admin=true;
    $_SERVER['REQUEST_METHOD']='POST';
    $_SESSION=['uid'=>1,'version'=>1,'csrf'=>bin2hex(random_bytes(32))];
    $candidate=['id'=>12,'name'=>'Original Owner','email'=>'READER@example.test'];
    $match=static function(array $people,int $uid=1) use($root):array {
        file_put_contents($root.'/members.jsonl',implode("\n",array_map('json_encode',$people))."\n");
        return AdminImport::ownerMatch($root,$uid);
    };
    rejects(fn()=>$match([$candidate],2),'Only the installer');
    rejects(fn()=>$match([['id'=>12,'name'=>'Installer']]),'No matching');
    rejects(fn()=>$match([$candidate,['id'=>16,'email'=>'reader@example.test']+$candidate]),'ambiguous');
    foreach (['banned','validating','spammer'] as $flag)
        rejects(fn()=>$match([[$flag=>true]+$candidate]),'ineligible');
    query('UPDATE users SET email=NULL WHERE id=1');
    rejects(fn()=>$match([$candidate]),'Only the installer');
    query("UPDATE users SET email='reader@example.test',blocked=1 WHERE id=1");
    rejects(fn()=>$match([$candidate]),'Only the installer');
    query('UPDATE users SET blocked=0 WHERE id=1');
    check($match([$candidate])===['id'=>12,'name'=>'Original Owner'],'case-insensitive match, no email in review');

    // Two people in a group named Owner. Only the installer has administrator access.
    $sql=str_replace(["Eli O\\'Brian","(`g_id`,`g_name`) VALUES (7,'Readers')",
        '`member_group_id`,`joined`,`members_pass_hash`',"'reader@example.test',7,1450000000","'lee@example.test',7,1440000000"],
        ['Original Owner',"(g_id,g_name,g_view_board) VALUES (7,'Owner',1)",
        '`member_group_id`,`mgroup_others`,`joined`,`members_pass_hash`',"'reader@example.test',7,'65,65',1450000000",
        "'lee@example.test',7,'',1440000000"],sqlFixture(5,'')).<<<'SQL'
INSERT INTO core_groups (g_id,g_name,g_view_board,g_post_new_topics,g_reply_own_topics,g_reply_other_topics) VALUES
(2,'Visitors',1,0,0,0),(31,'Starters',1,1,1,1),(42,'Respondents',1,1,1,1),(53,'No board access',0,1,1,1),(65,'Studio & Tools',1,0,0,0);
INSERT INTO core_members(member_id,name,email,member_group_id,joined) VALUES
(31,'Starter','open@example.test',31,1440000000),(42,'Responder','reply@example.test',42,1440000000),
(53,'No access','denied@example.test',53,1440000000);
INSERT INTO forums_forums(id,parent_id,name,sub_can_post,can_view_others,hide_last_info,redirect_on,password,club_id) VALUES
(91,-1,'Open category',0,0,0,0,NULL,NULL),(92,91,'Open discussion',1,1,0,0,NULL,NULL),
(93,91,'Readers',1,1,0,0,NULL,NULL),(94,91,'Viewers',1,1,0,0,NULL,NULL),
(95,91,'Unknown audience',1,1,0,0,NULL,NULL),(96,91,'Club only',1,1,0,0,NULL,4),
(97,-1,'Restricted category',0,0,0,0,NULL,NULL),(98,97,'Public child',1,1,0,0,NULL,NULL),
(99,97,'Restricted child',1,1,0,0,NULL,NULL);
INSERT INTO core_permission_index(perm_type,app,perm_type_id,perm_view,perm_2,perm_3,perm_4) VALUES
('forum','forums',91,'*','','',''),('forum','forums',92,'*','*',',31,',',42,'),
('forum','forums',93,',31,42,53,',',42,53,','*','*'),('forum','forums',94,',31,',',31,42,','*','*'),
('forum','forums',95,',984,','*','*','*'),('forum','forums',96,'*','*','*','*'),
('forum','forums',97,',31,','','',''),('forum','forums',98,'*','*','*','*'),
('forum','forums',99,',31,42,',',31,42,','*','*');
INSERT INTO forums_topics(tid,forum_id,title,approved,topic_firstpost,starter_id,start_date,state) VALUES
(103,92,'Town hall',1,200,12,1600000000,'open');
INSERT INTO forums_posts(pid,topic_id,author_id,post_date,post,queued) VALUES (200,103,12,1600000000,'Discussion opener',0);
SQL;
    // An exemption only waives a forum's password. View, read, write and
    // ancestor rights still apply, even to a linked installer account.
    $protected=static function(int $id,?string $override,array $fields=[],string $view='*',string $read='*') use(&$sql):void {
        $fields+=['id'=>$id,'parent_id'=>91,'name'=>"'Protected discussion $id'",'sub_can_post'=>1,
            'can_view_others'=>1,'hide_last_info'=>0,'redirect_on'=>0,'password'=>"'fixture-board-secret'",
            'password_override'=>$override===null?'NULL':"'$override'",'club_id'=>'NULL'];
        $sql.="\nINSERT INTO forums_forums(".implode(',',array_keys($fields)).') VALUES ('.implode(',',$fields).");\n";
        $sql.="INSERT INTO core_permission_index(perm_type,app,perm_type_id,perm_view,perm_2,perm_3,perm_4)
            VALUES ('forum','forums',$id,'$view','$read','31','42');\n";
    };
    $protected(101,'7,31,42,53');
    $protected(102,',31,42,',read:'31');
    $protected(103,'31,42',view:',42,');
    $protected(104,'7,31,42',['parent_id'=>97]);
    foreach ([null,'','*','31,unknown','31,,42','2','99999','0,31'] as $i=>$override) $protected(105+$i,$override);
    $protected(113,'31',['club_id'=>5]);
    $protected(114,'31',['can_view_others'=>0]);
    $protected(115,'31',['redirect_on'=>1]);
    $protected(116,'31',['hide_last_info'=>1]);
    $protected(117,'31');
    $sql.="INSERT INTO core_permission_index(perm_type,app,perm_type_id,perm_view,perm_2) VALUES ('forum','forums',117,'*','*');\n";
    $protected(118,'31');
    $protected(119,'65');
    file_put_contents($root.'/import-inbox/rights.sql',$sql);
    $first=static function():array {
        $_POST=['csrf'=>$_SESSION['csrf'],'platform'=>'auto','backup'=>'rights.sql','source_rights'=>'on'];
        adminImportAction('import-preview');
        $state=AdminImport::preview();
        $_POST=['csrf'=>$_SESSION['csrf'],'ticket'=>$state['ticket'],'digest'=>$state['digest'],'confirm'=>'on'];
        return $state;
    };
    $preview=static function(string $choice='link')use($first):array {
        $first();
        $_POST+=['owner_review'=>'1','owner_choice'=>$choice];
        adminImportAction('import-preview');
        $state=AdminImport::preview();
        $_POST=['csrf'=>$_SESSION['csrf'],'ticket'=>$state['ticket'],'digest'=>$state['digest'],'confirm'=>'on'];
        return $state;
    };
    $prompt=$first();
    $html=adminImportPageHtml();
    $groups=[['source'=>7,'name'=>'Owner','primary'=>true],['source'=>65,'name'=>'Studio & Tools','primary'=>false]];
    check($prompt['extras']['ownerGroups']===$groups && str_contains($html,'Original primary group')
        && str_contains($html,'Studio &amp; Tools') && str_contains($html,'Keep your installer password and administrator role'),
        'review the actual mapped groups before opting in to the installer link');
    check(isset($prompt['ownerConflict']['id']) && !isset($prompt['options']['owner']) &&
        substr_count($html,'name="owner_choice"')===2 && !str_contains($html,' checked') &&
        !str_contains($html,'reader@example.test') && !str_contains($html,'value="import-apply"'),
        'ask explicitly on a collision without preselecting a choice or revealing the email');
    rejects(fn()=>adminImportAction('import-apply'),'Choose what to do');
    $first();
    $_POST['owner_review']='1';
    rejects(fn()=>adminImportAction('import-preview'),'Choose how');
    $first();
    $_POST+=['owner_review'=>'1','owner_choice'=>'link'];
    $_POST['ticket']=str_repeat('0',48);
    rejects(fn()=>adminImportAction('import-preview'),'expired');
    $separate=$preview('separate');
    check($separate['options']['owner']===false && $separate['extras']['owner']===null &&
        !empty($separate['options']['rights']) && str_contains(adminImportPageHtml(),'will remain separate'),
        'separate choice retains the original preview settings and reports consequences');
    query('DELETE FROM limits');
    $state=$preview();
    check($state['extras']['ownerGroups']===$groups && str_contains(adminImportPageHtml(),'Original secondary group'),
        'linked preview confirms primary and secondary groups');
    check($state['extras']['owner']===['id'=>12,'name'=>'Original Owner'] && $state['extras']['rights']['public']===2,
        'preview discloses proposed owner and safe public access');
    check(AdminImport::ready() && value('SELECT name FROM users')==='Installer' && !setting('source_board_writes'),
        'preview leaves identity, membership and writing permissions untouched');
    query("UPDATE users SET email='changed@example.test' WHERE id=1");
    rejects(fn()=>adminImportAction('import-apply'),'No matching');
    check(AdminImport::ready(),'changed installer address rejects approval before writing');
    query("UPDATE users SET email='reader@example.test' WHERE id=1");
    $preview();
    $_SESSION['forum_import']['extras']['ownerGroups'][0]['source']=31;
    rejects(fn()=>adminImportAction('import-apply'),'changed');
    check(AdminImport::ready(),'changed membership review rolls back the import');
    query('DELETE FROM limits');
    $preview();
    adminImportAction('import-apply');
    $installer=one('SELECT * FROM users WHERE id=1');
    check($installer['name']==='Original Owner' && $installer['password']===$hash && $installer['role']==='admin'
        && $installer['email']==='reader@example.test' && value('SELECT count(*) FROM users')===5,'retain installer credentials and role');
    $local=static fn(string $kind,int $id):int=>(int)value('SELECT local_id FROM legacy WHERE kind=? AND source_id=?',[$kind,(string)$id]);
    check($local('members',12)===1 && value('SELECT COUNT(*) FROM posts WHERE author=1')===2
        && value('SELECT COUNT(*) FROM topics WHERE author=1')===2 && value('SELECT COUNT(*) FROM participants WHERE user=1')===1
        && value('SELECT team FROM membership WHERE user=1 AND main=1')===$local('groups',7),'history linked to installer, including posts and team');
    check(!value("SELECT 1 FROM users WHERE id<>1 AND (role<>'member' OR password IS NOT NULL)"),'no imported login or staff grants');
    check(value('SELECT COUNT(*) FROM membership WHERE user=1')===2
        && value('SELECT team FROM membership WHERE user=1 AND main=0')===$local('groups',65)
        && value('SELECT COUNT(*) FROM membership WHERE team=? AND main=1',[$local('groups',7)])===2,
        'secondary membership is unique and sharing the installer’s group does not grant admin privileges');
    $forum=static fn(int $id):int=>$local('forums',$id);
    $scope=static fn(int $id):array=>accessible(one('SELECT * FROM users WHERE id=?',[$local('members',$id)]));
    $a=$scope(31);$b=$scope(42);$denied=$scope(53);$guest=accessible(null);
    $open=$forum(92);
    check(count($guest)===2 && isset($guest[$open]) && !isset($guest[$forum(98)]),'no public child through a private category');
    check(isset($b[$forum(93)],$a[$forum(94)]) && !isset($a[$forum(93)]) && !isset($b[$forum(94)])
        && !isset($denied[$forum(93)]),'view, read and global access intersect using source team IDs');
    check(!isset($a[$forum(95)]) && !isset($a[$forum(96)]) && isset($a[$forum(99)]) && !isset($b[$forum(99)]),
        'unknown groups, clubs and private parents stay restricted');
    check($a[$open]['can_start'] && !$a[$open]['can_reply'] && !$b[$open]['can_start'] && $b[$open]['can_reply']
        && !$denied[$open]['can_reply'] && !$guest[$open]['can_start'],'separate public discussion write rights');
    $protectedBoard=$forum(101);
    check(isset($a[$protectedBoard],$b[$protectedBoard]) && !isset($denied[$protectedBoard]) && !isset($guest[$protectedBoard])
        && $a[$protectedBoard]['access']==='groups','protected forum requires a mapped exception and global board access');
    check($a[$protectedBoard]['can_start'] && !$a[$protectedBoard]['can_reply'] && !$b[$protectedBoard]['can_start']
        && $b[$protectedBoard]['can_reply'],'protected forum topic and reply rights remain separate');
    check(isset($a[$forum(102)],$b[$forum(103)],$a[$forum(104)]) &&
        !isset($b[$forum(102)]) && !isset($a[$forum(103)]) && !isset($b[$forum(104)]),
        'both override list formats intersect with read, view and ancestor restrictions');
    check(isset($a[$forum(118)]) && !isset($b[$forum(118)]) && !$a[$forum(118)]['can_reply'],
        'wildcard view and read permissions cannot widen a single group exemption');
    foreach (range(105,117) as $source) {
        $id=$forum($source);
        check(value('SELECT access FROM boards WHERE id=?',[$id])==='admin' && !value('SELECT 1 FROM grants WHERE board=?',[$id]),
            "unsafe protected forum $source has no implicit grants");
    }
    check(!value("SELECT 1 FROM legacy WHERE kind='forums' AND original LIKE '%fixture-board-secret%'"),
        'the forum password is never retained in imported permissions');

    // Supply new local test passwords only after checking the imported accounts.
    $topic=$local('topics',103);
    query('UPDATE users SET password=? WHERE id IN (?,?)',[$hash,$local('members',31),$local('members',42)]);
    if (!$web) return;
    withServer($root,static function(string $base) use($secret,$open,$topic,$forum):void {
        $login=static function(string $address) use($base,$secret,$topic):TestClient {
            $client=new TestClient($base,false);
            $client->request('?p=login');
            $client->action('login',['email'=>$address,'password'=>$secret]);
            $client->request('?p=topic&id='.$topic);
            return $client;
        };
        $starter=$login('open@example.test');
        $responder=$login('reply@example.test');
        $owner=$login('reader@example.test');
        $directory=$owner->request();
        check(str_contains($directory,'Protected discussion 101') && !str_contains($directory,'Protected discussion 118')
            && !str_contains($directory,'Protected discussion 104'),'owner sees only granted forums on ordinary sign-in');
        $owner->request('?p=board&id='.$forum(101));
        $owner->request('?p=board&id='.$forum(119));
        $starter->request('?p=board&id='.$forum(119),null,404);
        $owner->request('?p=board&id='.$forum(118),null,404);
        check(str_contains($owner->request('?p=admin'),'name="action" value="admin-unlock"'),
            'reading the protected forum does not unlock administration');
        (new TestClient($base))->request('?p=board&id='.$forum(101),null,404);
        $starter->request('?p=board&id='.$forum(93),null,404);
        $responder->request('?p=board&id='.$forum(99),null,404);
        $starter->action('reply',['id'=>$topic,'body'=>'Denied reply'],403);
        $responder->action('create',['board'=>$open,'title'=>'Rejected','body'=>'Denied start'],403);
        $starter->action('create',['board'=>$open,'title'=>'Permitted start','body'=>'New discussion']);
        $responder->action('reply',['id'=>$topic,'body'=>'Permitted reply']);
        check(!value("SELECT 1 FROM posts WHERE body LIKE 'Denied %'") && value("SELECT COUNT(*) FROM posts
            WHERE body IN ('New discussion','Permitted reply')")===2,'topic and reply actions enforce independent grants');
    });
    verifyDatabase();
    $db=null;
}

// Exercise the background worker as well as direct, rollback-only previews.
// A second browser cannot turn a stale account question into permission to link.
function adminCollisionTests(string $dir,array $examples): void {
    global $admin,$db;
    require_once __DIR__.'/UpgradeEngine.php';
    $examples['mybb']=str_replace(["username,usergroup","'Visitor',2"],["username,email,usergroup","'Visitor','reader@example.test',2"],$examples['mybb']);
    $examples['phpbb']=str_replace(["username,group_id","'Reader',2"],["username,user_email,group_id","'Reader','reader@example.test',2"],$examples['phpbb']);
    $examples['xenforo']=str_replace(["username,user_group_id","'Reader',2"],["username,email,user_group_id","'Reader','reader@example.test',2"],$examples['xenforo']);
    $examples['ambiguous']=str_replace('lee@example.test','READER@example.test',$examples['invision4']);
    $examples['invision4']=str_replace("Eli O\\'Brian",'Original Owner',$examples['invision4']);
    $examples['invision5']=str_replace("Eli O\\'Brian",'Original Owner',$examples['invision5']);
    foreach ($examples as $platform=>$sql) {
        $root=$dir.'/collision-'.$platform;
        ensure(mkdir($root.'/import-inbox',0700,true),'Cannot create collision fixture.');
        putenv('CX_DATA='.$root);
        $db=connect(true);
        add('users',['name'=>'Installer','role'=>'admin','joined'=>1,'email'=>'reader@example.test']);
        configure('registration','closed');
        file_put_contents($root.'/import-inbox/source.sql',$sql);
        $admin=true;
        $_SERVER['REQUEST_METHOD']='POST';
        $_SESSION=['uid'=>1,'version'=>1,'csrf'=>bin2hex(random_bytes(32))];
        $queue=static function(string $op,array $data)use($platform):void {
            global $db;
            $_POST=['csrf'=>$_SESSION['csrf']]+$data;
            $queued=ImportJobs::handle('import-job-'.$op);
            check($queued['status']==='queued',"$platform queued $op");
            $db=null;
            ImportJobs::worker(false);
            $db=connect();
            $summary=ImportJobs::handle('import-job-status');
            check($summary['status']===($op==='preview'?'review':'complete') &&
                !str_contains(json_encode($summary),'reader@example.test'),"$platform private job result");
        };
        $queue('preview',['platform'=>'auto','backup'=>'source.sql','link_owner'=>'on']);
        $state=AdminImport::preview();
        $html=adminImportPageHtml();
        $eligible=str_starts_with($platform,'invision');
        check(!empty($state['ownerConflict']) && !isset($state['options']['owner']) &&
            str_contains($html,'value="separate" required') && !str_contains($html,'value="import-apply"') &&
            str_contains($html,'value="link" required')===$eligible &&
            !str_contains($html,'reader@example.test'),"$platform explicit account choice without a default");
        $control=['owner_review'=>'1','ticket'=>$state['ticket'],'digest'=>$state['digest']];
        if (!$eligible) {
            $_POST=['csrf'=>$_SESSION['csrf'],'owner_choice'=>'link']+$control;
            rejects(fn()=>ImportJobs::handle('import-job-preview'),'cannot be linked');
            adminImportPageHtml();
        }
        $queue('preview',$control+['owner_choice'=>'separate','backup'=>'unrelated.sql','activate_theme'=>'on']);
        $review=AdminImport::preview();
        check($review['options']['owner']===false && !$review['options']['activate'] && $review['ticket']!==$state['ticket'] &&
            $review['source']===$state['source'] && AdminImport::ready(),"$platform choice bound to original backup and settings");
        $queue('apply',['ticket'=>$review['ticket'],'digest'=>$review['digest'],'confirm'=>'on','link_owner'=>'on']);
        check(value("SELECT name FROM users WHERE id=1")==='Installer' &&
            !value("SELECT 1 FROM legacy WHERE kind='members' AND local_id=1") &&
            value('SELECT 1 FROM users WHERE id>1 AND email IS NULL AND password IS NULL') &&
            !value("SELECT 1 FROM users WHERE id>1 AND role<>'member'"),"$platform installer remains separate, duplicate email removed");
        verifyDatabase();
        $db=null;
    }
}

function smfModuleImportTests(string $dir,string $sql): void {
    global $db,$admin;
    require_once __DIR__.'/GalleryTests.php';
    $site=$dir.'/smf-modules';
    foreach (['data/import-inbox','forum/attachments','forum/downloads/0','forum/gallery/1'] as $sub)
        ensure(mkdir($site.'/'.$sub,0700,true),'Cannot create the SMF module fixture.');
    putenv('CX_DATA='.$site.'/data');
    $db=connect(true);
    add('users',['name'=>'Installer','role'=>'admin','joined'=>1]);
    configure('registration','closed');
    $admin=true;
    $_SERVER['REQUEST_METHOD']='POST';
    $_SESSION=['uid'=>1,'version'=>1,'csrf'=>bin2hex(random_bytes(32))];
    $root=realpath($site.'/forum');
    file_put_contents(dataDir().'/forum-roots.json',json_encode([$root],JSON_THROW_ON_ERROR));
    $package=$root.'/downloads/0/9_1_2_3_4_5_6';
    file_put_contents($package,'Packet');
    $photo=galleryTestPng(180,90);
    $size=strlen($photo);
    file_put_contents($root.'/gallery/1/art.png',$photo);
    $sql.="\n".<<<SQL
        INSERT INTO smf_settings (variable,value) VALUES ('smfVersion','2.0.19'),('theme_guests','1');
        INSERT INTO smf_themes (id_member,id_theme,variable,value) VALUES (0,1,'name','Sky'),(0,1,'text_color','#242424');
        INSERT INTO smf_gallery_cat (ID_CAT,ID_PARENT,title,description) VALUES (1,0,'Art','');
        INSERT INTO smf_gallery_pic (ID_PICTURE,ID_MEMBER,ID_CAT,USER_ID_CAT,approved,mature,type,filename,filesize,title,date)
            VALUES (1,9,1,0,1,0,0,'1/art.png',$size,'Picture',14);
        INSERT INTO smf_down_cat (ID_CAT,ID_PARENT,title) VALUES (1,0,'Media');
        INSERT INTO smf_down_file (ID_FILE,ID_MEMBER,ID_CAT,date,title,type,approved,filename,orginalfilename,filesize)
            VALUES (1,9,1,14,'Artwork',0,1,'0/9_1_2_3_4_5_6','packet.zip',6);
        INSERT INTO smf_sp_blocks (id_block,label,type,state) VALUES (1,'Links','sp_html',1);
        INSERT INTO smf_sp_parameters (id_block,variable,value) VALUES (1,'content','<a href="https://www.example.org/">Reference</a>');
        SQL;
    file_put_contents(dataDir().'/import-inbox/site.sql',$sql);
    $preview=static function(array $flags=[])use($root): array {
        $_POST=$flags+['csrf'=>$_SESSION['csrf'],'backup'=>'site.sql','platform'=>'auto',
            'file_source'=>'folder','forum_root'=>$root,'activate_theme'=>'on'];
        adminImportAction('import-preview');
        $state=AdminImport::preview();
        check($state['platform']==='smf' && AdminImport::ready(),'auto-detected SMF preview rolls back');
        $_POST=['csrf'=>$_SESSION['csrf'],'ticket'=>$state['ticket'],'digest'=>$state['digest'],'confirm'=>'on'];
        return $state;
    };
    $skip=$preview(['skip_smf_downloads'=>'on','skip_smf_gallery'=>'on','skip_smf_portal'=>'on','skip_themes'=>'on']);
    check(!$skip['extras']['smfCounts'] && !$skip['extras']['designs'],'SMF add-ons can be omitted independently of the forum');
    $review=$preview();
    $counts=$review['extras']['smfCounts'];
    check($counts['downloads']['matched']===1 && $counts['portal']['links']===1 &&
        $counts['gallery']['photos']===(int)galleryGdReady() && $review['extras']['designs']['themes']===1,
        'selected SMF add-ons and theme share one preview');
    $html=adminImportPageHtml();
    check(str_contains($html,'SimplePortal') && str_contains($html,'files verified') && !str_contains($html,'packet.zip'),
        'render only aggregate SMF preview statistics');
    file_put_contents($package,'Parcel');
    rejects(fn()=>adminImportAction('import-apply'),'changed');
    check(AdminImport::ready() && !value("SELECT 1 FROM settings WHERE name='smf_portal_import'"),
        'a same-size package replacement cannot change a reviewed migration');
    file_put_contents($package,'Packet');
    $preview();
    adminImportAction('import-apply');
    check(value('SELECT COUNT(*) FROM downloads')===1 && value("SELECT COUNT(*) FROM site_pages WHERE state='draft'")===1
        && value('SELECT count(*) FROM gallery_images')===(int)galleryGdReady() && !collectionsFor(null)
        && value("SELECT sha256 FROM media WHERE root='downloads'")===hash('sha256','Packet') &&
        !rows('PRAGMA foreign_key_check'),'verified SMF packages, private imagery and draft pages commit together');
    $db=null;
}

function adminImportTests(string $dir,bool $web=true): void {
    global $admin,$db;
    $old=[getenv('CX_DATA'),$admin??null,$_SESSION??null,$_POST,$_SERVER['REQUEST_METHOD']??null];
    $examples=[
        'smf'=><<<'SQL'
INSERT INTO smf_membergroups (id_group,group_name) VALUES (2,'Members');
INSERT INTO smf_members (id_member,member_name,email_address,date_registered,id_group,is_activated) VALUES (9,'Reader','reader@example.test',10,2,1);
INSERT INTO smf_categories (id_cat,name) VALUES (1,'Main');
INSERT INTO smf_boards (id_board,id_cat,id_parent,name) VALUES (1,1,0,'Projects');
INSERT INTO smf_topics (id_topic,id_board,id_first_msg,locked,approved) VALUES (4,1,5,0,1);
INSERT INTO smf_messages (id_msg,id_topic,id_member,poster_time,subject,body,approved) VALUES (5,4,9,14,'First','Discussion',1);
SQL,
        'mybb'=><<<'SQL'
INSERT INTO custom_usergroups (gid,title) VALUES (2,'Readers');
INSERT INTO custom_users (uid,username,usergroup,regdate) VALUES (9,'Visitor',2,10);
INSERT INTO custom_forums (fid,pid,type,name,active,open) VALUES (1,0,'f','Projects',1,1);
INSERT INTO custom_threads (tid,fid,subject,uid,dateline,visible) VALUES (4,1,'First',9,14,1);
INSERT INTO custom_posts (pid,tid,uid,dateline,message,visible) VALUES (5,4,9,14,'Discussion',1);
SQL,
        'phpbb'=><<<'SQL'
INSERT INTO groups (group_id,group_name) VALUES (2,'Members');
INSERT INTO users (user_id,username,group_id,user_type,user_regdate) VALUES (9,'Reader',2,0,10);
INSERT INTO forums (forum_id,parent_id,forum_type,forum_name) VALUES (1,0,1,'Projects');
INSERT INTO topics (topic_id,forum_id,topic_title,topic_poster,topic_time,topic_visibility) VALUES (4,1,'First',9,14,1);
INSERT INTO posts (post_id,topic_id,poster_id,post_time,post_text,post_visibility) VALUES (5,4,9,14,'Discussion',1);
SQL,
        'xenforo'=><<<'SQL'
INSERT INTO xf_user_group (user_group_id,title) VALUES (2,'Readers');
INSERT INTO xf_user (user_id,username,user_group_id,register_date,user_state) VALUES (9,'Reader',2,10,'valid');
INSERT INTO xf_node (node_id,parent_node_id,title,node_type_id) VALUES (1,0,'Projects','Forum');
INSERT INTO xf_thread (thread_id,node_id,title,user_id,post_date,discussion_open,discussion_state) VALUES (4,1,'First',9,14,1,'visible');
INSERT INTO xf_post (post_id,thread_id,user_id,post_date,message,message_state) VALUES (5,4,9,14,'Discussion','visible');
SQL,
        'invision4'=>sqlFixture(4,''),
        'invision5'=>sqlFixture(5,'').<<<'SQL'

INSERT INTO core_groups (g_id,g_name,g_view_board,g_use_search,g_hide_from_list) VALUES (2,'Visitors',1,1,0),(3,'Members',1,1,0);
INSERT INTO downloads_reviews (review_id,review_fid,review_date,review_approved,review_text,review_rating) VALUES (12,1,1700000000,1,'Approved',5),(13,1,1700000001,-1,'Hidden',1);
INSERT INTO core_themes (set_id,set_name,set_is_default,set_css_variables) VALUES (44,'',1,'{"set__i-default-scheme":"dark","set__i-color-link":"#226688"}');
INSERT INTO core_sys_lang_words (lang_id,word_key,word_default,word_custom) VALUES (1,'core_theme_set_title_44','Original','Workshop');
INSERT INTO calendar_calendars (cal_id,cal_club_id) VALUES (1,NULL),(2,4),(3,NULL),(4,NULL);
INSERT INTO core_permission_index (perm_type,app,perm_type_id,perm_view,perm_2) VALUES ('calendar','calendar',1,'*','*'),('calendar','calendar',2,'*','*'),('calendar','calendar',3,'*',',3,'),('calendar','calendar',4,'*','*'),('calendar','calendar',4,'*','*');
INSERT INTO calendar_events (event_id,event_calendar_id,event_title,event_approved,event_start_date) VALUES
(1,1,'Open',1,'2019-01-01'),(2,2,'Club',1,'2020-01-01'),(3,3,'Restricted',1,'2021-01-01'),
(4,4,'Ambiguous',1,'2021-02-01'),(5,1,'Pending',0,'2021-03-01'),(6,9,'Unknown',1,'2021-04-01');
SQL
    ];
    try {
        foreach ($examples as $platform=>$sql) {
            $root=$dir.'/admin-import-'.$platform;
            ensure(mkdir($root,0700),'Cannot create synthetic import directory.');
            putenv('CX_DATA='.$root);
            $db=connect(true);
            add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
            configure('registration','closed');
            $admin=true;
            $_SERVER['REQUEST_METHOD']='POST';
            $_SESSION=['uid'=>1,'version'=>1,'csrf'=>bin2hex(random_bytes(32))];
            $preview=['csrf'=>$_SESSION['csrf'],'backup'=>'backup.sql','platform'=>$platform];
            if ($platform==='invision5') $preview+=['public_events'=>'on','load_youtube'=>'on','activate_theme'=>'on','directory_names'=>'on','approved_feedback'=>'on'];
            if ($platform==='mybb') $preview['prefix']='custom_';
            if ($platform==='phpbb') $preview['unprefixed']='on';
            $_POST=$preview;
            $run=static fn()=>adminImportAction('import-preview');
            $apply=static fn()=>adminImportAction('import-apply');
            $prepare=static function(string $name='backup.sql') use($preview,$run) {
                $_POST=$preview;
                $_POST['backup']=$name;
                check($run()==='?p=imports#review','preview redirect');
                $s=AdminImport::preview();
                check($s && $s['rows']['posts']>0 && $s['rows']['topics']===1,'preview returns counts');
                $_POST=['csrf'=>$_SESSION['csrf'],'confirm'=>'on','ticket'=>$s['ticket'],'digest'=>$s['digest']];
                return $s;
            };
            check(str_contains(adminImportPageHtml(),'No eligible backups') && !is_dir($root.'/import-inbox'),'inbox is operator opt-in');
            rejects($run,'private import inbox');
            $inbox=$root.'/import-inbox';
            mkdir($inbox,0700);
            $path=$inbox.'/backup.sql';
            file_put_contents($path,$sql);
            file_put_contents($inbox.'/notes.txt','test');
            // A valid gzip stream can contain several consecutive members.
            $compressed=$platform==='invision4'?gzencode(substr($sql,0,25)).gzencode(substr($sql,25)):gzencode($sql);
            file_put_contents($inbox.'/sample.sql.gz',$compressed);
            file_put_contents($inbox.'/bad.gz',$compressed);
            $html=adminImportPageHtml();
            check(str_contains($html,'backup.sql') && str_contains($html,'sample.sql.gz') && !str_contains($html,'notes.txt') && !str_contains($html,'bad.gz'),'only eligible files are listed');
            check(str_contains($html,'<details id="advanced-import"><summary>Advanced settings</summary>') &&
                strpos($html,'id="advanced-import"')<strpos($html,'name="activate_theme"') &&
                strpos($html,'id="invision-settings"')<strpos($html,'name="approved_feedback"'),'secondary controls collapsed');
            check(str_contains($html,'server timeouts') && str_contains($html,'no file size or record count cap'),'host limits explained');
            check(str_contains($html,'value="import-preview"') && !str_contains($html,'value="import-apply"') && !str_contains($html,$root),'no absolute paths or apply before preview');
            check(str_contains($html,'<select name="platform" required><option value="auto" selected>Detect automatically</option>'),"$platform detection selected by default");
            foreach (AdminImport::PLATFORMS as $label) check(str_contains($html,$label),'platform chooser '.$label);
            rejects($apply,'expired');
            if ($platform==='smf') {
                $admin=false;
                rejects('adminImportPageHtml','Administrator');
                rejects($run,'Administrator');
                $admin=true;
                query("UPDATE users SET role='moderator'");
                rejects($run,'Administrator');
                query("UPDATE users SET role='admin'");
                $_POST['csrf']='expired';
                rejects($run,'Form expired');
                $_POST=$preview;
                configure('registration','open');
                rejects($run,'empty installation');
                configure('registration','closed');
                foreach (['../backup.sql','@mysql','https://example.test/sample.sql'] as $bad) {
                    $_POST['backup']=$bad;
                    rejects($run,'available SQL');
                }
                $_POST=$preview;
                file_put_contents($path,gzencode($sql));
                rejects($run,'Invalid or incomplete');
                file_put_contents($path,'INSERT INTO smf_membergroups (id_group,group_name) VALUES (1,');
                rejects($run,'validation failed');
                file_put_contents($path,$sql);
                query('DELETE FROM limits');
                $_POST['backup']='sample.sql.gz';
                $damaged=$compressed;
                $damaged[-8]=chr(ord($damaged[-8])^1);
                foreach ([$sql,substr($compressed,0,-1),$damaged,$compressed.'extra'] as $bad) {
                    file_put_contents($inbox.'/sample.sql.gz',$bad);
                    rejects($run,'Invalid or incomplete');
                    check(!AdminImport::preview() && !glob($root.'/.import-*'),'bad gzip leaves no approval or copy');
                }
                file_put_contents($inbox.'/sample.sql.gz',$compressed);
                if (PHP_OS_FAMILY!=='Windows' && function_exists('symlink') && @symlink($path,$inbox.'/linked.sql'))
                    check(!isset(AdminImport::choices()['linked.sql']),'symlinks excluded');
                query('DELETE FROM limits');
                $prepare();
                unset($_POST['confirm']);
                rejects($apply,'Confirm');
                $prepare();
                $_SESSION['forum_import']['expires']=time()-1;
                rejects($apply,'expired');
                $prepare();
                $_POST['ticket']=str_repeat('0',48);
                rejects($apply,'expired');
                $prepare();
                file_put_contents($path,$sql."\n");
                rejects($apply,'changed');
                file_put_contents($path,$sql);
                $prepare();
                $_POST['digest']=$_SESSION['forum_import']['digest']=str_repeat('0',64);
                rejects($apply,'changed');
                query('DELETE FROM limits');
                $prepare();
                add('boards',['name'=>'Fresh topic board']);
                rejects($apply,'empty installation');
                query('DELETE FROM boards');
                $prepare();
                // Simulate an interrupted write after earlier rows and the audit were staged.
                query("CREATE TEMP TRIGGER stop_import BEFORE INSERT ON posts BEGIN SELECT RAISE(ABORT,'test stop'); END");
                rejects($apply,'validation failed');
                query('DROP TRIGGER stop_import');
                check(!value('SELECT count(*) FROM imports') && !value('SELECT count(*) FROM legacy') && !value('SELECT count(*) FROM audit'),'failed apply rolls back all records and audit');
                check(!glob($root.'/.import-*'),'failed import removes disposable files');
            }
            query('DELETE FROM limits');
            // Use the same neutral filename and omit both prefix controls for every product.
            $_POST=['csrf'=>$_SESSION['csrf'],'backup'=>'backup.sql','platform'=>'auto'];
            check($run()==='?p=imports#review',"$platform automatic preview redirect");
            $detected=AdminImport::preview();
            $expectedPrefix=match($platform) {
                'smf'=>'smf_', 'mybb'=>'custom_', 'xenforo'=>'xf_',
                'phpbb','invision4','invision5'=>''
            };
            check($detected && $detected['platform']===$platform,"$platform detected from SQL");
            check($detected['prefix']===$expectedPrefix,"$platform detected prefix");
            $plain=$prepare();
            check($detected['digest']===$plain['digest'] && $detected['rows']===$plain['rows'],"$platform automatic and explicit previews agree");
            $s=$prepare('sample.sql.gz');
            check($s['digest']===$plain['digest'] && $s['rows']===$plain['rows'],"$platform gzip and SQL agree");
            check($s['source']===hash('sha256',$compressed) && $plain['source']===hash('sha256',$sql),"$platform original file hash");
            if ($platform==='mybb') {
                adminImportLargeSample($path);
                clearstatcache(true,$path);
                check(filesize($path)>8*1024*1024 && isset(AdminImport::choices()['backup.sql']),'large dump selectable');
                $s=$prepare();
                check($s['rows']['posts']===20001,'all large dump records previewed');
                $source=fopen($path,'rb');
                $archive=gzopen($path.'.gz','wb');
                try {
                    while (!feof($source)) {
                        $chunk=fread($source,131072);
                        ensure(gzwrite($archive,$chunk)===strlen($chunk),'Could not compress synthetic backup.');
                    }
                } finally {fclose($source);gzclose($archive);}
                check(filesize($path.'.gz')>8192,'gzip fixture spans several input chunks');
                $largeGzip=$prepare('backup.sql.gz');
                check($largeGzip['digest']===$s['digest'] && $largeGzip['rows']===$s['rows'],'large gzip snapshot matches original SQL');
                $s=$largeGzip;
            }
            $html=adminImportPageHtml();
            check(str_contains($html,'value="import-apply"') && str_contains($html,$s['ticket']) && str_contains($html,$s['digest']),"$platform bound approval form");
            check(!str_contains($html,'reader@example.test') && !str_contains($html,'Test discussion text'),"$platform preview contains no row samples");
            check(value('SELECT count(*) FROM users')===1 && !value('SELECT count(*) FROM boards') && !value('SELECT count(*) FROM imports'),"$platform preview rollback");
            if ($platform==='invision5') {
                check($detected['extras']['public']===0 && empty($detected['extras']['designs']['activated']),'explicit visibility choices needed');
                check($s['extras']['events']===6 && $s['extras']['public']===1 && $s['extras']['designs']['activated'],'plan bound visibility');
                check(str_contains($html,'Workshop') && str_contains($html,'5 administrator drafts'),'review explains changes');
                check(!value("SELECT COUNT(*) FROM events") && !value("SELECT COUNT(*) FROM themes WHERE name='Workshop'"),'appearance and event preview rolls back');
            }
            check(setting('embed_youtube','0')==='0','preview never modifies the current player policy');
            check($apply()==='?p=migration' && !AdminImport::preview(),"$platform approval consumed");
            check(setting('embed_youtube','0')===($platform==='invision5'?'1':'0'),'apply preserves the explicit player choice');
            if ($platform==='invision5') {
                check(setting('imported_directory')==='public' && $s['extras']['directory']==='public','confirmed guest search permission');
                check($s['extras']['feedback']['review']===1 && value("SELECT COUNT(*) FROM feedback WHERE state='published' AND rating=5")===1 && value("SELECT COUNT(*) FROM feedback WHERE state='hidden' AND rating=1")===1,'source review decisions restored');
                check((int)setting('default_theme')===value("SELECT id FROM themes WHERE name='Workshop' AND enabled=1"),'imported default selected');
                check(value('SELECT COUNT(*) FROM themes WHERE enabled=1')===1 && value('SELECT COUNT(*) FROM themes WHERE enabled=0')>0,'only the imported default is offered');
                ob_start();themePicker();check(ob_get_clean()==='','single theme has no selection form');
                check(value("SELECT count(*) FROM events WHERE hidden=0 AND access='public' AND title='Open'")===1 && value("SELECT count(*) FROM events WHERE hidden=1 AND access='admin'")===5,'calendar scopes');
            }
            check(value('SELECT digest FROM imports')===$s['digest'] && value('SELECT count(*) FROM audit')===($platform==='invision5'?2:1),"$platform installed exact reviewed snapshot");
            check(value('SELECT count(*) FROM posts')===$s['rows']['posts'] && !accessible(null),"$platform private import");
            check(!value('SELECT count(*) FROM users WHERE id>1 AND (listed=1 OR password IS NOT NULL OR role<>\'member\')'),"$platform no login or staff grants");
            check(hash_file('sha256',$inbox.'/'.$s['name'])===$s['source'] && !glob($root.'/.import-*'),"$platform source intact and temporary files removed");
            check(str_contains(adminImportPageHtml(),'Review imported content') && !str_contains(adminImportPageHtml(),'backup.sql'),"$platform completed target hides inbox");
            rejects($apply,'empty installation');
            verifyDatabase();
            $db=null;
        }
        // Even when this suite runs beside the source tree, use a separate
        // approved forum root outside both the application and database.
        $mediaDir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-smf-modules-'.bin2hex(random_bytes(8));
        ensure(mkdir($mediaDir,0700),'Cannot create SMF forum root.');
        try {smfModuleImportTests($mediaDir,$examples['smf']);}
        finally {$db=null;clearTestDir($mediaDir);}
        adminOwnerRightsTests($dir,$web);
        adminCollisionTests($dir,$examples);
        $sample="<p>\n\t<strong>Start</strong><br>\n\tCafé&nbsp;雪<br>\n\t<br>\n\tNext\n</p>\n\n<p>\n\tEnd\n</p>";
        check(importedDownloadText($sample)==="**Start**\nCafé 雪\n\nNext\n\nEnd",'formatting follows HTML instead of source indentation');
        check(importedDownloadText("<ul><li>Alpha</li>\n\t<li>Beta</li></ul>")==="- Alpha\n- Beta",'lists preserve items');
        check(importedDownloadText("A\n  B")==="A\n  B" && str_contains(importedDownloadText("<pre>  x\n    y</pre>"),"  x\n    y"),'plain and code indentation is intentional');
        check(importedDownloadText('<p>A<img src="<fileStore>/x.png"><script>gone</script><br><a href="https://example.test/info">Help</a></p>')==="A\n[Help](https://example.test/info)",'no private file paths or scripts');
        echo "Admin import checks passed for six platforms.\n";
    } finally {
        $db=null;
        [$data,$admin,$_SESSION,$_POST,$method]=$old;
        putenv($data===false?'CX_DATA':'CX_DATA='.$data);
        if ($method===null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD']=$method;
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $folder=__DIR__.'/.import-check-'.bin2hex(random_bytes(12));
    ensure(mkdir($folder,0700),'Cannot create isolated import test directory.');
    try {
        adminImportTests($folder);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($folder);}
}
