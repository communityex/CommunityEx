<?php
declare(strict_types=1);

// Synthetic exports only. The two sources describe the same discussion so
// ownership, moderation and hierarchy checks can run against both adapters.
function adapterTests(string $dir): void {
    global $db;
    $samples=[
        'smf'=><<<'SQL'
INSERT INTO smf_membergroups (id_group,group_name) VALUES (3,'Regulars'),(9,'Artists');
INSERT INTO smf_members (id_member,member_name,real_name,email_address,date_registered,last_login,id_group,additional_groups,id_post_group,is_activated,passwd) VALUES
 (19,'handle','Reader','reader@example.test',101,151,3,'9,3',9,1,'secret-marker'),
 (31,'blocked','Blocked','blocked@example.test',110,0,0,'',0,1,'secret-marker'),
 (32,'awaiting','Awaiting','awaiting@example.test',111,0,0,'',0,0,'secret-marker'),
 (33,'Guestbook','','guestbook@example.test',112,0,0,'',0,1,'secret-marker');
INSERT INTO smf_ban_items (id_member) VALUES (31);
INSERT INTO smf_categories (id_cat,name,cat_order) VALUES (4,'Lobby &#38; News',2);
INSERT INTO smf_boards (id_board,id_cat,id_parent,name,description,board_order,redirect) VALUES
 (4,4,0,'Gallery &amp; Photography','Introduction',12,''),(7,4,4,'Subforum','Details',13,'');
INSERT INTO smf_topics (id_topic,id_board,id_first_msg,locked,is_sticky,num_views,approved,id_redirect_topic) VALUES
 (6,7,8,2,1,11,1,0),(10,4,11,0,0,3,0,0),(99,7,12,0,0,0,1,6);
INSERT INTO smf_messages (id_msg,id_topic,id_member,poster_name,poster_time,subject,body,modified_time,approved) VALUES
 (8,6,19,'Reader',145,'Cats &amp; dogs','The first ☃',0,1),(9,6,19,'Reader',148,'Re','A reply',155,1),
 (10,6,0,'Visitor',149,'Re','Moderated',0,0),(11,10,999,'Retired',150,'Pending','Hidden topic',0,1),
 (12,99,19,'Reader',149,'Redirect','redirect-marker',0,1);
INSERT INTO smf_log_notify (id_member,id_topic,id_board) VALUES (19,6,0),(19,0,7),(31,99,0),(1000,6,0);
INSERT INTO smf_attachments (id_attach,id_msg,id_folder,attachment_type,filename,file_hash,size,approved) VALUES
 (55,8,2,0,'sample.png','0123456789abcdef0123456789abcdef01234567',65,1),
 (56,8,2,3,'thumb.png','0123456789abcdef0123456789abcdef01234567',12,1),
 (57,8,2,0,'private.png','0123456789abcdef0123456789abcdef01234567',65,0),
 (58,8,2,0,'old.png','',51,1);
INSERT INTO smf_personal_messages (id_pm,body) VALUES (41,'private-marker');
SQL,
        'mybb'=><<<'SQL'
INSERT INTO mybb_usergroups (gid,title,isbannedgroup) VALUES (3,'Regulars',0),(9,'Artists',0),(12,'Suspended',1);
INSERT INTO mybb_users (uid,username,email,regdate,lastactive,usergroup,additionalgroups,reputation,password,loginkey) VALUES
 (19,'Reader','reader@example.test',101,151,3,'9,3',4,'secret-marker','secret-marker'),
 (31,'Blocked','blocked@example.test',110,0,3,'',0,'secret-marker','secret-marker'),
 (32,'Awaiting','awaiting@example.test',111,0,3,'',0,'secret-marker','secret-marker'),
 (33,'Guestbook','guestbook@example.test',112,0,3,'',0,'secret-marker','secret-marker'),
 (34,'Suspended','suspended@example.test',113,0,12,'',0,'secret-marker','secret-marker');
INSERT INTO mybb_banned (uid) VALUES (31);
INSERT INTO mybb_awaitingactivation (uid,type,code) VALUES (32,'r','secret-marker');
INSERT INTO mybb_forums (fid,pid,name,description,type,disporder,active,open,link,password) VALUES
 (1,0,'Lobby','','c',2,1,1,'','secret-marker'),(4,1,'Main','Introduction','f',12,1,1,'',''),
 (7,4,'Subforum','Details','f',13,1,1,'','');
INSERT INTO mybb_threads (tid,fid,subject,uid,username,dateline,closed,sticky,views,visible) VALUES
 (6,7,'Cats &amp; dogs',19,'Reader',145,'1',1,11,1),(10,4,'Pending',999,'Retired',150,'0',0,3,0),
 (99,7,'redirect-marker',19,'Reader',149,'moved|6',0,0,1),(77,7,'draft-marker',19,'Reader',151,'0',0,0,-2);
INSERT INTO mybb_posts (pid,tid,uid,username,dateline,message,edittime,visible) VALUES
 (8,6,19,'Reader',145,'The first ☃',0,1),(9,6,19,'Reader',148,'A reply',155,1),
 (10,6,0,'Visitor',149,'Moderated',0,-1),(11,10,999,'Retired',150,'Hidden topic',0,1),
 (12,99,19,'Reader',149,'redirect-marker',0,1),(13,77,19,'Reader',151,'draft-marker',0,1),
 (14,6,19,'Reader',151,'draft-marker',0,-2);
INSERT INTO mybb_threadsubscriptions (uid,tid) VALUES (19,6),(19,6),(999,6),(31,77),(31,99);
INSERT INTO mybb_forumsubscriptions (uid,fid) VALUES (19,7),(19,7),(999,7);
INSERT INTO mybb_attachments (aid,pid,filename,attachname,filesize,visible) VALUES
 (55,8,'sample.png','202501/post_file.attach',65,1),(56,8,'private.png','202501/hidden.attach',65,0),
 (57,14,'draft-marker','202501/draft.attach',65,1),(58,8,'unsafe.png','../unknown',65,1);
INSERT INTO mybb_privatemessages (pmid,message) VALUES (41,'private-marker');
SQL
    ];
    rejects(fn()=>new OtherForums('other'),'Choose phpbb');
    rejects(fn()=>new OtherForums('smf','../'),'prefix');
    foreach ($samples as $family=>$sql) {
        $smf=$family==='smf';
        $source="$dir/$family.sql".($smf?'.gz':'');
        $dest="$dir/$family";
        file_put_contents($source,$smf?gzencode($sql):$sql);
        $before=hash_file('sha256',$source);
        child(['other',$family,$source,$dest]);
        check(hash_file('sha256',$source)===$before,"$family source unchanged");
        $manifest=json_decode(file_get_contents("$dest/manifest.json"),true,32,JSON_THROW_ON_ERROR);
        check($manifest['source']===$family && $manifest['version']===($smf?2:1),"$family version");
        check($manifest['skipped']['redirects']===1,"$family redirect stub");
        check($manifest['skipped']['unlinked or excluded attachments']===2,"$family excluded attachments");
        check($manifest['skipped'][$smf?'legacy filenames':'invalid paths']===1,"$family unmatched attachment");
        if (!$smf) check($manifest['skipped']['draft topics']===1 && $manifest['skipped']['draft posts']===1,'MyBB private drafts');
        foreach (array_keys($manifest['files']) as $name)
            check(!preg_match('/(?:private|secret|draft|redirect)-marker/',file_get_contents("$dest/$name.jsonl")),"$family private data excluded from $name");
        $db=connect(true,"$dir/$family.sqlite");
        add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
        (new Migrator())->run($dest);
        check(value('SELECT count(*) FROM users')===1 && !value('SELECT count(*) FROM boards'),"$family dry run rollback");
        (new Migrator())->run($dest,false);
        check((new Migrator())->run($dest,false)===['status'=>'already imported'],"$family repeat import");
        check(!accessible(null) && !accessible(['id'=>2,'role'=>'member']),"$family private by default");
        check(!value("SELECT count(*) FROM users WHERE id<>1 AND (password IS NOT NULL OR listed=1 OR role<>'member')"),"$family no login or privileged accounts");
        check(value("SELECT count(*) FROM users WHERE blocked=1 AND name IN ('Blocked','Awaiting')")===2,"$family restricted members");
        check(value("SELECT blocked FROM users WHERE name='Guestbook'")===0,"$family ordinary member");
        if (!$smf) check(value("SELECT blocked FROM users WHERE name='Suspended'")===1,'MyBB blocked group');
        $reader=one("SELECT * FROM users WHERE name='Reader'");
        check($reader['joined']===101 && $reader['seen']===151 && $reader['email']==='reader@example.test' && !$reader['blocked'],"$family member fields");
        check(value('SELECT count(*) FROM membership WHERE user=?',[$reader['id']])===2 && value('SELECT sum(main) FROM membership WHERE user=?',[$reader['id']])===1,"$family group memberships");
        $board=one("SELECT s.id,s.position,b.name parent,c.name category,c.kind FROM boards s JOIN boards b ON s.parent=b.id JOIN boards c ON b.parent=c.id WHERE s.name='Subforum'");
        check($board && $board['position']===13 && $board['parent']===($smf?'Gallery & Photography':'Main')
            && $board['category']===($smf?'Lobby & News':'Lobby') && $board['kind']==='category',"$family nested forum");
        if ($smf) check(OtherForums::smfTitle('AT&amp;T &amp;amp; &#039;A&#039;')==="AT&T &amp; 'A'",'SMF labels decode once');
        $topic=one("SELECT * FROM topics WHERE title='Cats & dogs'");
        check($topic && $topic['board']===$board['id'] && $topic['created']===145 && $topic['author']===$reader['id'],"$family topic ownership");
        check($topic['pinned'] && $topic['locked'] && $topic['views']===11 && !$topic['hidden'],"$family topic moderation");
        check(value('SELECT count(*) FROM topics')===2 && value("SELECT hidden FROM topics WHERE title='Pending'")===1,"$family hidden topic");
        check(value('SELECT count(*) FROM posts')===4 && value("SELECT edited FROM posts WHERE body='A reply'")===155,"$family replies and edits");
        check(value("SELECT author FROM posts WHERE body='The first ☃'")===$reader['id'],"$family UTF-8 body");
        check(value("SELECT guest FROM posts WHERE hidden=1 AND author IS NULL")==='Visitor',"$family guest moderation");
        check(value("SELECT guest FROM posts WHERE body='Hidden topic' AND author IS NULL")==='Retired',"$family missing member");
        check(value('SELECT count(*) FROM follows')===1 && value('SELECT count(*) FROM board_follows')===1,"$family subscriptions");
        $path=$smf?'55_0123456789abcdef0123456789abcdef01234567':'202501/post_file.attach';
        check(value('SELECT count(*) FROM media')===1 && value("SELECT relative_path FROM media m JOIN files f ON f.id=m.file JOIN posts p ON p.id=f.post WHERE m.root='uploads' AND m.expected=65 AND f.name='sample.png' AND p.body='The first ☃'")===$path,"$family media link");
        $db=null;
        rejects(fn()=>(new OtherForums($family,'wrong_'))->convert($source,"$dir/wrong-$family"),'Missing tables');
        $custom="$dir/custom-$family.sql";
        // A regular dump may rely on CREATE TABLE column order instead of
        // listing the column names again in every extended INSERT.
        $implicit=preg_replace_callback('/INSERT INTO (\w+) \(([^)]+)\) VALUES/',static function(array $m): string {
            $cols=implode(', ',array_map(static fn($field)=>"`$field` text",explode(',',$m[2])));
            return "CREATE TABLE `$m[1]` ($cols) ENGINE=InnoDB;\nINSERT INTO `$m[1]` VALUES";
        },str_replace($family.'_','forum_',$sql));
        file_put_contents($custom,$implicit);
        $second=(new OtherForums($family,'forum_'))->convert($custom,"$dir/custom-$family");
        check($second['files']===$manifest['files'],"$family custom prefix and implicit column order");
        $limited="$dir/limited-$family";
        file_put_contents($limited.'.sql',str_replace($smf?'approved':'visible','unknown_flag',$sql));
        (new OtherForums($family))->convert($limited.'.sql',$limited);
        foreach (['topics','posts'] as $kind) {
            $items=iterator_to_array(readLines("$limited/$kind.jsonl"));
            check($items && !array_filter($items,static fn($r)=>!$r['hidden']),"$family hide $kind without visibility");
        }
        check(filesize("$limited/media.jsonl")===0,"$family only approved files");
        echo "$family snapshot checks passed.\n";
    }
    $decorated='[move][glow=red]News[/glow][/move][hr][table][tr][td]A[/td][td]B[/td][/tr][tr][td]C[/td][td]D[/td][/tr][/table]'.
        '[iurl=https://example.org/help]Help[/iurl][iurl=javascript:noop]plain[/iurl][code][move]literal[/move][/code]';
    file_put_contents("$dir/styled.sql",str_replace('The first ☃',$decorated,$samples['smf']));
    (new OtherForums('smf'))->convert("$dir/styled.sql","$dir/styled");
    $body=array_column(iterator_to_array(readLines("$dir/styled/posts.jsonl"),false),'content','id')[8];
    check(str_contains($body,"News\n---\nA | B\nC | D\n") && str_contains($body,'[Help](https://example.org/help)plain')
        && !str_contains($body,'javascript:') && str_contains($body,'[move]literal[/move]'),'SMF table rows, legacy styling, safe links and literal code');
    $id='ABc_d-12345';$url='https://www.youtube.com/watch?v='.$id;
    $legacy="http://www.youtube.com/watch?feature=player&amp;v=$id";
    $oldPlayer="http://www.youtube.com/v/$id&amp;hl=en";
    $fence=str_repeat(chr(96),3);
    $videos=implode('<br />',[
        "Start[youtube]{$id}[/youtube]End","[center][youtube]{$legacy}[/youtube][/center]",
        "[url]{$oldPlayer}[/url]","[media=youtube]{$id}[/media]","[video]https://youtu.be/{$id}[/video]",
        "http://m.youtube.com/watch?v=$id","See [url=$legacy]this film[/url] for details.",
        "http://se.youtube.com/watch?v=$id","//au.youtube.com/watch?v=$id","http://gaming.youtube.com/watch?v=$id",
        "[quote][youtube]{$id}[/youtube][/quote]","[code][youtube]{$id}[/youtube][/code]",
        $fence,"[youtube]{$id}[/youtube]",$fence,"[nobbc]{$legacy}[/nobbc]",
        "http://www.youtube.com.invalid/watch?v=$id","http://www.youtube.com@invalid.test/watch?v=$id",
        "https://youtube.com/watch?v=$id&amp;v=$id","[youtube]wrong[/youtube]",
        '[youtube]javascript:alert(1)[/youtube]','<script>bad()</script>','http://example.test/file'
    ]);
    file_put_contents("$dir/videos.sql",str_replace('The first ☃',$videos,$samples['smf']));
    (new OtherForums('smf'))->convert("$dir/videos.sql","$dir/videos");
    $db=connect(true,"$dir/videos.sqlite");
    add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
    (new Migrator())->run("$dir/videos",false);
    $body=value('SELECT body FROM posts WHERE id=(SELECT local_id FROM legacy WHERE kind=? AND source_id=?)',['posts','8']);
    check(count(array_filter(explode("\n",$body),fn($s)=>$s===$url))===9
        && str_starts_with($body,"Start\n$url\nEnd"),'SMF YouTube IDs, player URLs, mobile links and wrapped media on separate lines');
    check(str_contains($body,"See [this film]($url) for details.") && str_contains($body,"> $url"),'SMF named and quoted video links keep their context');
    check(substr_count($body,"[youtube]{$id}[/youtube]")===2 && str_contains($body,"$fence\nhttp://www.youtube.com/watch?feature=player&v=$id\n$fence"),
        'SMF literal BBCode and native fences stay literal');
    check(substr_count($body,$url)===11 && str_contains($body,'Link: http://example.test/file') && !str_contains($body,'bad()')
        && !str_contains($body,'v=wrong'),'SMF rejects duplicate IDs, fake hosts, scripts and invalid video IDs');
    $db=null;
    file_put_contents("$dir/missing-first.sql",str_replace('(6,7,8,2,1,11,1,0)','(6,7,42,2,1,11,1,0)',$samples['smf']));
    rejects(fn()=>(new OtherForums('smf'))->convert("$dir/missing-first.sql","$dir/bad-smf"),'Missing SMF first message');
    file_put_contents("$dir/missing-board.sql",str_replace('(6,7,8,2,1,11,1,0)','(6,11,8,2,1,11,1,0)',$samples['smf']));
    rejects(fn()=>(new OtherForums('smf'))->convert("$dir/missing-board.sql","$dir/bad-board"),'Missing SMF board');
    file_put_contents("$dir/missing-body.sql",str_replace('dateline,message,edittime','dateline,unknown,edittime',$samples['mybb']));
    rejects(fn()=>(new OtherForums('mybb'))->convert("$dir/missing-body.sql","$dir/bad-mybb"),'Missing fields');
    adapterPollTests($dir,$samples['mybb']);
    adapterMediaTests($dir,$samples);
}

// Rendered names, supported public poll totals and linked media must stay
// attached to their own source record. No participant data is required.
function adapterPollTests(string $dir,string $mybb): void {
    global $db;
    $mybb=str_replace(['closed,sticky,views,visible','11,1),(10,4','0,3,0),','The first ☃','A reply'],
        ['closed,sticky,views,visible,poll','11,1,4),(10,4','0,3,0,5),',
        "The first ☃\n[attachment=55]",'[video=youtube]https://youtu.be/ABc_d-12345[/video]'],$mybb);
    $mybb=str_replace(["'moved|6',0,0,1)","'0',0,0,-2);"],["'moved|6',0,0,1,0)","'0',0,0,-2,0);"],$mybb);
    $mybb=str_replace(['visible,poll)','11,1,4)','0,3,0,5)',"'moved|6',0,0,1,0)","'0',0,0,-2,0)"],
        ['visible,poll,prefix)','11,1,4,2)','0,3,0,5,3)',"'moved|6',0,0,1,0,0)","'0',0,0,-2,0,0)"],$mybb);
    $mybb.="\n".<<<'SQL'
INSERT INTO mybb_threadprefixes (pid,prefix,displaystyle) VALUES
 (2,'Q &amp; A','<strong>template-marker</strong>'),(3,'First','ignored'),(3,'Second','ignored');
INSERT INTO mybb_polls (pid,tid,question,options,votes,numoptions,multiple,maxoptions) VALUES
 (4,6,'Which?','Blue||~|~||Gold','5||~|~||0',2,1,2),
 (5,10,'hidden-poll','A||~|~||B','4||~|~||1',2,0,0);
INSERT INTO mybb_pollvotes (pid,uid) VALUES (4,19);
INSERT INTO mybb_posts (pid,tid,uid,username,dateline,message,edittime,visible) VALUES
 (21,6,19,'Reader',152,'Top\r\n [ATTACHMENT=61] \r\nMiddle\r\n[attachment=62]\r\nBottom',0,1),
 (22,6,19,'Reader',153,'Inline [attachment=63]\n[attachment=61]\n[attachment=64]\n[attachment=65]\n[attachment=66]\n[attachment=999]',0,1),
 (23,6,19,'Reader',154,'[code]\n[attachment=67]\n[/code]',0,1),
 (24,6,19,'Reader',155,'[attachment=68]',0,1),
 (25,6,19,'Reader',156,'[attachment=69]\nStart\n[attachment=69]\nEnd',0,1);
INSERT INTO mybb_attachments (aid,pid,filename,attachname,filesize,visible) VALUES
 (61,21,'one.png','a.attach',10,1),(62,21,'two.png','b.attach',20,1),
 (63,22,'inline.png','c.attach',30,1),(64,22,'hidden.png','d.attach',40,0),
 (65,22,'bad.png','../bad',50,1),(66,22,'dup.png','e.attach',60,1),(66,22,'dup2.png','f.attach',70,1),
 (67,23,'code.png','g.attach',80,1),(68,24,'sole.png','h.attach',90,1),(69,25,'repeat.png','i.attach',100,1);
INSERT INTO mybb_users (uid,username,usergroup,avatar,avatartype) VALUES
 (35,'Portrait',3,'./uploads/avatars/avatar_35.png?dateline=100','upload'),
 (36,'Wrong member',3,'./uploads/avatars/avatar_35.png','upload'),
 (37,'Remote',3,'https://example.test/avatar_37.png','remote');
SQL;
    $bb=<<<'SQL'
INSERT INTO phpbb_groups (group_id,group_name) VALUES (3,'Members');
INSERT INTO phpbb_users (user_id,username,user_type,group_id) VALUES (19,'Reader',0,3);
INSERT INTO phpbb_forums (forum_id,forum_name,forum_type) VALUES (4,'Art &amp; Craft',1);
INSERT INTO phpbb_topics (topic_id,forum_id,topic_title,topic_poster,topic_time,topic_visibility,poll_title,poll_max_options,poll_start) VALUES
 (6,4,'Cats &amp; dogs',19,106,1,'<t>Which?</t>',1,106),(10,4,'Bad poll',19,109,1,'Duplicate options',1,109);
INSERT INTO phpbb_posts (post_id,topic_id,poster_id,post_time,post_text,post_visibility) VALUES
 (8,6,19,106,'Test',1),(9,10,19,109,'Other',1);
INSERT INTO phpbb_poll_options (topic_id,poll_option_id,poll_option_text,poll_option_total) VALUES
 (6,2,'<t>Gold</t>',0),(6,1,'<t>Blue</t>',5),(10,1,'A',1),(10,1,'B',2);
SQL;
    foreach (['mybb'=>$mybb,'phpbb'=>$bb] as $family=>$sql) {
        $base=$dir.'/poll-'.$family;
        file_put_contents($base.'.sql',$sql);
        (new OtherForums($family))->convert($base.'.sql',$base);
        $db=connect(true,':memory:');
        add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
        (new Migrator())->run($base,false);
        check((int)value('SELECT COUNT(*) FROM topics WHERE poll IS NOT NULL')===1,$family.' rejects hidden or ambiguous poll');
        $poll=json_decode(value("SELECT poll FROM topics WHERE title='Cats & dogs'"),true)['choices'][0];
        check($poll['votes']===[5,0] && array_map('plain',$poll['choice'])===['Blue','Gold']
            && $poll['multi']===($family==='mybb'),$family.' ordered poll results and zero votes');
        if ($family==='mybb') {
            check(value("SELECT tags FROM topics WHERE title='Cats & dogs'")==='Q & A' &&
                value("SELECT tags FROM topics WHERE title='Pending'")==='' && (int)value("SELECT COUNT(*) FROM topics")===2,
                'MyBB plain prefixes map to tags, ambiguous IDs and display templates stay out');
            check(value('SELECT COUNT(*) FROM files WHERE avatar IS NOT NULL')===1,'Only owner-matching uploaded MyBB avatar included');
            check(value("SELECT COUNT(*) FROM posts WHERE body='The first ☃'")===1,'MyBB linked file placeholder removed');
            $bodies=array_column(rows("SELECT l.source_id,p.body FROM legacy l JOIN posts p ON l.local_id=p.id WHERE l.kind='posts'"),'body','source_id');
            check($bodies[21]==="Top\nMiddle\nBottom" && $bodies[25]==="Start\nEnd",'MyBB standalone file lines removed without joining paragraphs');
            check($bodies[22]==="Inline [attachment=63]\n[attachment=61]\n[attachment=64]\n[attachment=65]\n[attachment=66]\n[attachment=999]",
                'MyBB retains inline, unrelated, hidden, unsafe, ambiguous and unknown markers');
            check(str_contains($bodies[23],'[attachment=67]') && $bodies[24]==='[attachment=68]','MyBB retains code and file-only text');
            check(value("SELECT COUNT(*) FROM posts WHERE body='https://www.youtube.com/watch?v=ABc_d-12345'")===1,
                'MyBB supported YouTube code becomes canonical URL');
        } else check(value("SELECT name FROM boards LIMIT 1")==='Art & Craft','phpBB forum title decoded once');
        $db=null;
    }
}

// Use actual files and the same scanner and handle checks used by downloads.
// Two identical display names refer to different bytes in each source.
function adapterMediaTests(string $dir,array $samples): void {
    global $db;
    $old=getenv('CX_UPLOADS');
    $smfHash='0123456789abcdef0123456789abcdef01234567';
    $key='AZaz0123456789abcdef0123456789_x';
    $hash='0123456789abcdef0123456789abcdef';
    $xf=<<<'SQL'
INSERT INTO xf_user_group (user_group_id,title) VALUES (3,'Members');
INSERT INTO xf_user (user_id,username,email,user_group_id,register_date,user_state) VALUES (19,'Reader','reader@example.test',3,101,'valid');
INSERT INTO xf_node (node_id,parent_node_id,title,node_type_id) VALUES (4,0,'Main','Forum');
INSERT INTO xf_thread (thread_id,node_id,title,user_id,post_date,discussion_open,discussion_state,discussion_type) VALUES
 (6,4,'Test',19,106,1,'visible','discussion'),(10,4,'Redirect',19,111,0,'visible','redirect');
INSERT INTO xf_post (post_id,thread_id,user_id,post_date,message,message_state) VALUES
 (8,6,19,106,'Text','visible'),(9,6,19,107,'Archived','deleted'),(12,10,19,111,'redirect-marker','visible');
INSERT INTO xf_attachment (attachment_id,data_id,content_type,content_id,unassociated,temp_hash) VALUES
 (55,999,'post',8,0,''),(60,1000,'post',9,0,''),(61,999,'conversation_message',8,0,''),
 (62,999,'post',8,1,'secret-marker'),(63,999,'post',12,0,''),(64,999,'post',777,0,''),
 (65,1001,'post',8,0,''),(66,1002,'post',8,0,''),(67,1003,'post',8,0,''),(68,1004,'post',8,0,'');
SQL;
    $bb=<<<'SQL'
INSERT INTO phpbb_groups (group_id,group_name) VALUES (3,'Members');
INSERT INTO phpbb_users (user_id,username,user_email,user_regdate,user_type,group_id) VALUES (19,'Reader','reader@example.test',101,0,3);
INSERT INTO phpbb_forums (forum_id,parent_id,forum_name,forum_type,forum_status) VALUES (4,0,'Main',1,0);
INSERT INTO phpbb_topics (topic_id,forum_id,topic_title,topic_poster,topic_time,topic_status,topic_visibility,topic_moved_id) VALUES
 (6,4,'Test',19,106,0,1,0),(10,4,'Redirect',19,111,0,1,6);
INSERT INTO phpbb_posts (post_id,topic_id,poster_id,post_time,post_text,post_visibility) VALUES
 (8,6,19,106,'Text',1),(9,6,19,107,'Archived',0),(12,10,19,111,'redirect-marker',1);
INSERT INTO phpbb_attachments (attach_id,post_msg_id,in_message,is_orphan,physical_filename,real_filename,filesize) VALUES
 (55,8,0,0,'19_a487f31','sample.png',65),(60,9,0,0,'19_b879c54','sample.png',65),
 (61,8,1,0,'private-marker','private.png',65),(62,8,0,1,'secret-marker','orphan.png',65),
 (63,12,0,0,'redirect-marker','redirect.png',65),(64,8,0,0,'../private','path.png',65),
 (65,8,0,0,'NUL.txt','device.txt',65),(66,8,0,0,'.htaccess','dotfile',65);
SQL;
    $cases=[
        'smf'=>[$samples['smf'].<<<SQL

INSERT INTO smf_attachments (id_attach,id_msg,id_folder,attachment_type,filename,file_hash,size,approved) VALUES
 (60,9,5,0,'sample.png','$smfHash',65,1),(61,8,'../6',0,'unsafe.png','$smfHash',65,1),
 (62,8,5,0,'private-marker','$smfHash',65,1),(62,9,5,0,'private-marker','$smfHash',65,0);
SQL,["2/55_$smfHash","5/60_$smfHash"]],
        'mybb'=>[$samples['mybb'].<<<'SQL'

INSERT INTO mybb_attachments (aid,pid,filename,attachname,filesize,visible) VALUES
 (60,9,'sample.png','202502/post_19_1469075441_27f90b1029ac23ef.attach',65,1),
 (61,8,'invalid.png','https://example.invalid/secret-marker',65,1),(62,9,'invalid.png','AUX',65,1),
 (63,8,'invalid.png','202502//secret-marker',65,1),(64,8,'invalid.png','invalid.attach',-1,1);
SQL,['202501/post_file.attach','202502/post_19_1469075441_27f90b1029ac23ef.attach']],
        'phpbb'=>[$bb,['19_a487f31','19_b879c54']],
        'xenforo'=>[$xf.<<<SQL

INSERT INTO xf_attachment_data (data_id,filename,file_size,file_key,file_hash,file_path) VALUES
 (999,'sample.png',65,'$key','$hash',''),(1000,'sample.png',65,'$hash','$hash',''),
 (1001,'unsafe.png',65,'../secret-marker','$hash',''),(1002,'external.png',65,'$hash','$hash','custom/secret-marker'),
 (1003,'private-marker',65,'$hash','$hash',''),(1003,'private-marker',65,'$key','$hash','');
SQL,["0/999-$key.data","1/1000-$hash.data"]]
    ];
    try {
        foreach ($cases as $family=>[$sql,$paths]) {
            $base="$dir/files-$family";
            file_put_contents($base.'.sql',$sql);
            $m=(new OtherForums($family))->convert($base.'.sql',$base);
            $media=iterator_to_array(readLines("$base/media.jsonl"),false);
            check(count($media)===2 && $m['files']['media']['rows']===2,"$family eligible attachments");
            check(!preg_match('/(?:private|secret|redirect)-marker/',file_get_contents("$base/media.jsonl").file_get_contents("$base/posts.jsonl")),
                "$family no private or ambiguous file names");
            if ($family==='smf') check($m['skipped']['SMF upload folders to arrange by ID']===2 &&
                $m['skipped']['invalid SMF attachment folders']===1,'SMF folder review');
            if ($family==='xenforo') check($m['skipped']['custom XenForo attachment storage']===1 &&
                $m['skipped']['invalid XenForo attachment keys']===1 && $m['skipped']['unlinked or excluded attachments']===6,
                'XenForo custom and unmatched records reported');
            $db=connect(true,$base.'.sqlite');
            add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
            (new Migrator())->run($base,false);
            check(!accessible(null) && !accessible(['id'=>2,'role'=>'member']),"$family private board after file import");
            $root=$base.'-uploads';
            mkdir($root,0700);
            putenv('CX_UPLOADS='.$root);
            file_put_contents("$root/sample.png",str_repeat('x',65));
            check((checkMedia()['uploads']['missing']??0)===2,"$family no display-name fallback");
            foreach ($paths as $i=>$path) {
                if (!is_dir(dirname("$root/$path"))) mkdir(dirname("$root/$path"),0700,true);
                $bytes[$i]="\0".str_repeat((string)$i,64);
                file_put_contents("$root/$path",$bytes[$i]);
            }
            check((checkMedia(true)['uploads']['verified']??0)===2,"$family scan copied files");
            foreach ($paths as $i=>$path) {
                $file=one("SELECT f.*,l.source_id FROM files f JOIN media m ON m.file=f.id
                    JOIN legacy l ON l.kind='posts' AND l.local_id=f.post WHERE m.relative_path=?",[$path]);
                check($file && $file['name']==='sample.png' && (int)$file['source_id']===(8+$i),"$family exact original post");
                if ($family==='phpbb'||$family==='xenforo')
                    check((int)value('SELECT hidden FROM posts WHERE id=?',[$file['post']])===$i,"$family post visibility preserved");
                [$handle,$length]=openLinkedFile($file);
                try {check($length===65 && stream_get_contents($handle)===$bytes[$i],"$family attachment bytes");}
                finally {fclose($handle);}
                file_put_contents("$root/$path",str_repeat('z',65));
                check(openLinkedFile($file)===null,"$family reject replacement with same size");
            }
            $db=null;
        }
        $base="$dir/polls-smf";
        $pollSql=str_replace(['approved,id_redirect_topic','1,11,1,0)','0,3,0,0)','0,0,1,6)'],
            ['approved,id_redirect_topic,id_poll','1,11,1,0,41)','0,3,0,0,42)','0,0,1,6,0)'],$samples['smf']).<<<'SQL'

INSERT INTO smf_polls (id_poll,question,max_votes,hide_results,poster_name) VALUES
 (41,'Pick two',2,0,'secret-marker'),(42,'private-marker',1,0,'secret-marker');
INSERT INTO smf_poll_choices (id_poll,id_choice,label,votes) VALUES
 (41,10,'Third',3),(41,2,'Second',0),(41,0,'First',1),(42,0,'A',2),(42,1,'B',2);
INSERT INTO smf_log_polls (id_poll,id_member,voter) VALUES (41,19,'secret-marker');
SQL;
        file_put_contents($base.'.sql',$pollSql);
        (new OtherForums('smf'))->convert($base.'.sql',$base);
        check(!str_contains(file_get_contents("$base/topics.jsonl"),'-marker'),'SMF excludes voters and hidden topic polls');
        $db=connect(true,$base.'.sqlite');
        add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
        $report=(new Migrator())->run($base);
        check($report['polls']['votes']===4 && !value('SELECT count(*) FROM topic_polls'),'SMF poll preview rolls back');
        (new Migrator())->run($base,false);
        $polls=rows('SELECT * FROM topic_polls');
        $q=json_decode($polls[0]['questions'],true,16,JSON_THROW_ON_ERROR)[0];
        check(count($polls)===1 && $polls[0]['state']==='pending' && $polls[0]['imported']===1 &&
            $q['title']==='Pick two' && $q['multi'] && array_column($q['choices'],'votes')===[1,0,3] &&
            array_column($q['choices'],'text')===['First','Second','Third'],'SMF pending historical totals in numeric choice order');
        $db=null;
        foreach (['hidden'=>['two\',2,0','two\',2,1'],'duplicate'=>['41,10,','41,2,'],'negative'=>["'Third',3","'Third',-1"]] as $kind=>[$from,$to]) {
            file_put_contents($base.'.sql',str_replace($from,$to,$pollSql));
            (new OtherForums('smf'))->convert($base.'.sql',"$base-$kind");
            check(!str_contains(file_get_contents("$base-$kind/topics.jsonl"),'"poll":'),"SMF excludes $kind results");
        }
        $base="$dir/files-smf-old";
        $legacySql=$samples['smf'].<<<'SQL'

INSERT INTO smf_settings (variable,value) VALUES ('smfVersion','2.0.15');
INSERT INTO smf_attachments (id_attach,id_msg,id_folder,attachment_type,filename,file_hash,size,approved) VALUES
 (60,9,5,0,'A &amp; B-(V1).txt','',4,1),(61,8,5,0,'wrong.txt','broken',4,1),
 (62,8,5,0,'../secret-marker','',4,1),(63,8,5,0,'dir&#47;private-marker','',4,1),
 (64,8,5,0,'missing.txt',NULL,4,1),(65,8,5,0,'hidden.txt','',4,0);
SQL;
        file_put_contents($base.'.sql',$legacySql);
        (new OtherForums('smf'))->convert($base.'.sql',$base);
        $paths=array_column(iterator_to_array(readLines("$base/media.jsonl"),false),'path','id');
        $legacyPath='5/60_A__B-V1_txt18d20d88b42d577bf1b8d10c2568e285';
        check(count($paths)===3 && $paths[55]==="2/55_$smfHash" &&
            $paths[58]==='2/58_old_pngd931be854dc98769d5ff2e35fe25e1ec' && $paths[60]===$legacyPath,
            'SMF 2.0 mixed legacy and modern names, folder IDs, unsafe names and invalid hashes');
        $db=connect(true,$base.'.sqlite');
        add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
        (new Migrator())->run($base,false);
        $root=$base.'-uploads';
        mkdir("$root/5",0700,true);
        putenv('CX_UPLOADS='.$root);
        file_put_contents("$root/$legacyPath",'test');
        $scan=checkMedia(true)['uploads'];
        check($scan['verified']===1 && $scan['missing']===2,'SMF legacy file verified by the normal scanner');
        $file=one("SELECT f.* FROM files f JOIN media m ON m.file=f.id JOIN posts p ON p.id=f.post
            WHERE m.relative_path=? AND p.body='A reply'",[$legacyPath]);
        [$handle,$length]=openLinkedFile($file);
        try {check($length===4 && stream_get_contents($handle)==='test','SMF legacy attachment opens on the original post');}
        finally {fclose($handle);}
        $db=null;
        file_put_contents($base.'.sql',str_replace('2.0.15','2.1.8',$legacySql));
        (new OtherForums('smf'))->convert($base.'.sql',$base.'-modern');
        $paths=array_column(iterator_to_array(readLines("$base-modern/media.jsonl"),false),'path','id');
        check($paths===[55=>"55_$smfHash.dat"],'SMF 2.1 never infers legacy names from missing or malformed hashes');
        $base="$dir/files-xf-old";
        file_put_contents($base.'.sql',$xf."\nINSERT INTO xf_attachment_data (data_id,filename,file_size,file_hash)
            VALUES (999,'sample.png',65,'$hash');");
        (new OtherForums('xenforo'))->convert($base.'.sql',$base);
        $rows=iterator_to_array(readLines("$base/media.jsonl"),false);
        check(count($rows)===1 && $rows[0]['path']==="0/999-$hash.data",'XenForo older storage hash before file_key');
    } finally {
        $db=null;
        putenv($old===false?'CX_UPLOADS':'CX_UPLOADS='.$old);
    }
    echo "Four forum attachment storage checks passed.\n";
}
