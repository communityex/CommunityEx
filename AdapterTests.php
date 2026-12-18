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
INSERT INTO smf_categories (id_cat,name,cat_order) VALUES (4,'Lobby',2);
INSERT INTO smf_boards (id_board,id_cat,id_parent,name,description,board_order,redirect) VALUES
 (4,4,0,'Main','Introduction',12,''),(7,4,4,'Subforum','Details',13,'');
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
        check($board && $board['position']===13 && $board['parent']==='Main' && $board['category']==='Lobby' && $board['kind']==='category',"$family nested forum");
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
    file_put_contents("$dir/missing-first.sql",str_replace('(6,7,8,2,1,11,1,0)','(6,7,42,2,1,11,1,0)',$samples['smf']));
    rejects(fn()=>(new OtherForums('smf'))->convert("$dir/missing-first.sql","$dir/bad-smf"),'Missing SMF first message');
    file_put_contents("$dir/missing-board.sql",str_replace('(6,7,8,2,1,11,1,0)','(6,11,8,2,1,11,1,0)',$samples['smf']));
    rejects(fn()=>(new OtherForums('smf'))->convert("$dir/missing-board.sql","$dir/bad-board"),'Missing SMF board');
    file_put_contents("$dir/missing-body.sql",str_replace('dateline,message,edittime','dateline,unknown,edittime',$samples['mybb']));
    rejects(fn()=>(new OtherForums('mybb'))->convert("$dir/missing-body.sql","$dir/bad-mybb"),'Missing fields');
}
