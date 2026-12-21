<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

// Minimized synthetic records matching phpBB 3.3, SMF 2.1 and MyBB 1.8
// exports. No running source installation is needed for these regressions.
function phpBBLiveTests(string $dir): void {
    global $db;
    require_once __DIR__.'/Views.php';
    require_once __DIR__.'/Editor.php';
    require_once __DIR__.'/MediaTransfer.php';
    $previous=$db??null;
    $uploads=getenv('CX_UPLOADS');
    $base=$dir.'/vendor-regression';
    ensure(mkdir($base,0700),'Cannot create isolated import directory.');
    $fixture=static function(string $platform,string $sql) use($base):array {
        global $db;
        $target=$base.'/'.$platform;
        file_put_contents($target.'.sql',$sql);
        $manifest=(new OtherForums($platform,'vx_'))->convert($target.'.sql',$target);
        $db=connect(true,$target.'.sqlite');
        add('users',['name'=>'Supervisor','role'=>'admin','joined'=>1]);
        (new Migrator())->run($target);
        check(!value('SELECT count(*) FROM posts') && !value('SELECT count(*) FROM events'),"$platform preview rollback");
        (new Migrator())->run($target,false);
        check(!accessible(null),"$platform guest access denied before review");
        check((new Migrator())->run($target,false)===['status'=>'already imported'],"$platform no duplicate import");
        return $manifest;
    };
    try {
        $m=$fixture('phpbb',<<<'SQL'
INSERT INTO vx_groups (group_id,group_name) VALUES (3,'Members'),(7,'Guides &amp; Scouts'),(8,'Editors &amp;amp; Maps');
INSERT INTO vx_users (user_id,username,user_email,user_regdate,user_type,group_id) VALUES
 (1,'Anonymous','',101,2,3),(4,'Crawler','',102,2,3),(5,'Robot Club','reader@example.test',103,0,3),(6,'Pending','pending@example.test',104,1,3),
 (7,'Observer &amp; Co','observer@example.test',105,0,7),(8,'Supervis&#111;r','collision@example.test',106,0,7);
INSERT INTO vx_bots (user_id,bot_active) VALUES (4,0);
INSERT INTO vx_forums (forum_id,parent_id,forum_name,forum_type,forum_status) VALUES (4,0,'General',1,0);
INSERT INTO vx_topics (topic_id,forum_id,topic_title,topic_poster,topic_time,topic_status,topic_visibility) VALUES (6,4,'Notes',5,106,0,1);
INSERT INTO vx_posts (post_id,topic_id,poster_id,post_time,post_text,post_visibility) VALUES
 (8,6,5,106,'<r><B><s>[b]</s>Spring catalog<e>[/b]</e></B><br/>\n<br/>\nCafé 東京. <URL url="https://example.test/notes"><s>[url=https://example.test/notes]</s>Read more<e>[/url]</e></URL></r>',1),
 (9,6,5,107,'<r><QUOTE><s>[quote]</s>First<br/>\nSecond<e>[/quote]</e></QUOTE>\nNext.</r>',1),
 (10,6,5,108,'<r><LIST><s>[list]</s><LI><s>[*]</s>Photos</LI><LI><s>[*]</s>Notes</LI><e>[/list]</e></LIST>\nComplete.</r>',1),
 (11,6,5,109,'[i:x1234567]Old[/i:x1234567] [u]line[/u] [s]strike[/s]',1),
 (12,6,4,110,'<t>Without formatting<br/>\n[b]literally[/b]</t>',0),
 (13,6,5,111,'<r>[url=javascript:blocked]Text[/url]<iframe src="https://example.test"></iframe><br/>\n[img]https://youtu.be/abcdef12345[/img]</r>',1),
 (14,6,5,112,'[code][b]literal[/b]\nhttps://example.test/doc[/code]',1);
INSERT INTO vx_posts (post_id,topic_id,poster_id,post_username,post_time,post_text,post_visibility) VALUES
 (15,6,1,'River &amp; Sea',113,'Guest post',1),(16,6,8,'',114,'Collision post',1);
INSERT INTO vx_topics_watch (topic_id,user_id) VALUES (6,5),(6,5),(6,1),(6,4),(7,5),(6,88);
INSERT INTO vx_forums_watch (forum_id,user_id) VALUES (4,5),(4,5),(4,1),(4,4),(55,5),(4,99);
INSERT INTO vx_bookmarks (topic_id,user_id) VALUES (6,5),(6,4),(6,1);
SQL);
        check($m['skipped']['phpBB bot accounts']===1 && value('SELECT COUNT(*) FROM users')===5,'phpBB excludes registered crawlers and anonymous account');
        check(value("SELECT COUNT(*) FROM teams WHERE name IN ('Guides & Scouts','Editors &amp; Maps')")===2,'phpBB group names decoded exactly once');
        check(value("SELECT name FROM users WHERE email='observer@example.test'")==='Observer & Co' && value("SELECT guest FROM posts WHERE created=113")==='River & Sea','phpBB member and guest names decoded');
        check(value("SELECT COUNT(*) FROM users WHERE id=1 AND role='admin' AND name='Supervisor'")===1 &&
            value("SELECT COUNT(*) FROM posts p JOIN users u ON p.author=u.id WHERE p.created=114 AND u.role='member' AND u.name='Supervisor [import 8]' AND u.email='collision@example.test'")===1,'phpBB decoded names do not merge accounts or reassign posts to the owner');
        check(value("SELECT blocked FROM users WHERE name='Robot Club'")===0 && value("SELECT blocked FROM users WHERE name='Pending'")===1,'phpBB real members and status preserved');
        foreach (['follows','board_follows','bookmarks'] as $table)
            check(value("SELECT COUNT(*) FROM $table")===1 && value("SELECT user FROM $table")===2,"phpBB $table mapping excludes bots and orphans");
        $posts=rows('SELECT body,hidden,author FROM posts ORDER BY created');
        check($posts[0]['body']==="**Spring catalog**\n\nCafé 東京. [Read more](https://example.test/notes)",'phpBB s9e syntax, UTF-8, paragraph gap and links');
        check($posts[1]['body']==="> First\n> Second\nNext.",'phpBB multiline quotation');
        check($posts[2]['body']==="- Photos\n- Notes\nComplete.",'phpBB list layout');
        check($posts[3]['body']==='*Old* ++line++ ~~strike~~','phpBB legacy UID codes');
        check($posts[4]['body']==="Without formatting\n[b]literally[/b]" && !$posts[4]['author'] && $posts[4]['hidden'],'phpBB plain text and excluded poster');
        $html=bodyHtml($posts[5]['body'],true);
        check(!preg_match('~javascript:|<iframe|<img~i',$html) && str_contains($html,'Link: '),'No source embeds or unsafe links');
        check(str_contains(bodyHtml($posts[6]['body']),"<pre><code>[b]literal[/b]\nhttps://example.test/doc</code></pre>"),'BBCode code sample retains literal markup');
        $fixture('smf',<<<'SQL'
INSERT INTO vx_settings (variable,value) VALUES ('smfVersion','2.1.8');
INSERT INTO vx_membergroups (id_group,group_name) VALUES (3,'Members');
INSERT INTO vx_members (id_member,member_name,date_registered,is_activated) VALUES (9,'Reader',101,1);
INSERT INTO vx_categories (id_cat,name) VALUES (4,'Lobby');
INSERT INTO vx_boards (id_board,id_cat,id_parent,name) VALUES (7,4,0,'Main');
INSERT INTO vx_topics (id_topic,id_board,id_first_msg,approved) VALUES (6,7,8,1);
INSERT INTO vx_messages (id_msg,id_topic,id_member,poster_time,subject,body,approved) VALUES (8,6,9,145,'Workshop','[b]Intro[/b]<br />[i]Details[/i]',1);
INSERT INTO vx_attachments (id_attach,id_msg,id_folder,attachment_type,filename,file_hash,size,approved) VALUES (1,8,1,0,'notes.txt','0123456789abcdef0123456789abcdef01234567',4,1);
INSERT INTO vx_calendar (id_event,start_date,end_date,id_member,title,start_time,end_time,timezone,location) VALUES
 (1,'2027-02-23','2027-02-23',9,'Workshop','14:00:00','15:15:00','Europe/Paris','Pier'),
 (2,'2027-02-24','2027-02-25',9,'Exhibition',NULL,NULL,NULL,'Gallery');
SQL);
        check(value('SELECT body FROM posts')==="**Intro**\n*Details*",'SMF BBCode and HTML line break');
        check(value("SELECT COUNT(*) FROM events WHERE hidden=1 AND access='admin' AND author=2")===2,'SMF calendar is staged privately');
        check(value('SELECT ends-starts FROM events WHERE source_id=1')===4500 && value('SELECT timezone FROM events WHERE source_id=1')==='Europe/Paris','SMF timed event zone and duration');
        check(value('SELECT ends-starts FROM events WHERE source_id=2')===172800,'SMF inclusive all-day range');
        $path='1_0123456789abcdef0123456789abcdef01234567';
        $root=$base.'/attachments';
        mkdir($root,0700);
        putenv('CX_UPLOADS='.$root);
        file_put_contents($root.'/'.$path.'.dat','test');
        check(value('SELECT relative_path FROM media')===$path.'.dat' && checkMedia(true)===['uploads'=>['verified'=>1]],'SMF native file verified');
        query('UPDATE media SET relative_path=?',[$path]);
        check(checkMedia(true)===['uploads'=>['verified'=>1]],'SMF older snapshots resolve the native .dat file');
        check(!smfStoredName('downloads',$path) && !smfStoredName('uploads','../'.$path) && !smfStoredName('uploads','notes.txt'),'Only allow exact SMF upload identifiers');
        mkdir($base.'/copied',0700);
        $copy=MediaTransfer::run('uploads',realpath($base.'/copied'),null,true);
        check($copy['copied_bytes']===4 && file_get_contents($base.'/copied/'.$path)==='test','SMF earlier snapshot can copy a local .dat source');
        $mybb=$fixture('mybb',<<<'SQL'
INSERT INTO vx_usergroups (gid,title) VALUES (3,'Members');
INSERT INTO vx_users (uid,username,usergroup,regdate) VALUES (9,'Reader',3,101);
INSERT INTO vx_forums (fid,pid,type,name) VALUES (4,0,'f','Main');
INSERT INTO vx_threads (tid,fid,subject,uid,dateline,visible) VALUES (6,4,'Example',9,108,1);
INSERT INTO vx_posts (pid,tid,uid,dateline,message,visible) VALUES (8,6,9,108,'[list=1][*]First[*]Second[/list]',1);
INSERT INTO vx_events (eid,uid,name,description,visible,private,starttime,endtime,timezone,usingtime,repeats) VALUES
 (1,9,'Meeting','[b]Welcome[/b]',1,0,1798790400,1798794000,'2',1,''),
 (2,9,'Exhibit','',1,0,1798754400,0,'2',0,''),
 (3,9,'private-marker','',1,1,1798790400,1798794000,'0',1,''),
 (4,9,'Series','',0,0,1798790400,1799794000,'0',1,'unsupported-calendar-rule');
SQL);
        check(value('SELECT body FROM posts')==="1. First\n2. Second",'MyBB ordered list');
        check(value("SELECT COUNT(*) FROM events WHERE access='admin' AND hidden=1")===3 && $mybb['skipped']['private or unclassified calendar events']===1,'MyBB private event skipped and drafts hidden');
        check(!str_contains(file_get_contents($base.'/mybb/history.jsonl'),'private-marker'),'MyBB private content absent from snapshot');
        check(value('SELECT ends-starts FROM events WHERE source_id=1')===3600 && value('SELECT body FROM events WHERE source_id=1')==='**Welcome**','MyBB UTC duration and formatting');
        check(value('SELECT starts FROM events WHERE source_id=2')===1798761600 && value('SELECT all_day FROM events WHERE source_id=2')===1,'MyBB date-only offset restores local day');
        check(value("SELECT COUNT(*) FROM events WHERE source_id=4 AND review<>'' AND recurrence='none' AND ends=starts")===1,'MyBB series needs review');
        echo "phpBB formatting and subscriptions, SMF attachments and calendar projections passed.\n";
    } finally {
        $db=$previous;
        putenv($uploads===false?'CX_UPLOADS':'CX_UPLOADS='.$uploads);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    putenv('CX_DB_DRIVER=sqlite');
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-vendor-tests-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create temporary test directory.');
    try {
        phpBBLiveTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
