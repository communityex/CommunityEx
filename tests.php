<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require __DIR__.'/Database.php';
require __DIR__.'/Import.php';
require __DIR__.'/Capture.php';
require __DIR__.'/Backup.php';
require __DIR__.'/Media.php';
require __DIR__.'/OtherForums.php';

putenv('CX_UPDATE_OFFLINE=1');
$checks=0;
function check(bool $pass,string $what): void {
    global $checks;
    if (!$pass) throw new RuntimeException('FAIL: '.$what);
    $checks++;
}
function rejects(callable $fn,string $message): void {
    try {$fn();}
    catch (Throwable $e) {check(str_contains($e->getMessage(),$message),'Expected '.$message.' but got '.$e->getMessage());return;}
    throw new RuntimeException('Did not reject '.$message);
}
function child(array $args): void {
    $handle=proc_open([PHP_BINARY,__DIR__.'/console.php',...$args],[1=>['pipe','w'],2=>['redirect',1]],$pipes,__DIR__,null,['bypass_shell'=>true]);
    $out=stream_get_contents($pipes[1]);fclose($pipes[1]);
    check(proc_close($handle)===0 && !preg_match('/PHP (?:Fatal|Warning|Deprecated|Notice)/',$out),'CLI '.$args[0]);
}
function fixture(int $version,string $dir): void {
    $rows=[
        '/core/groups'=>[['id'=>12,'name'=>'Members']],
        '/core/members'=>[
            ['id'=>9,'name'=>'Test Member','joined'=>'2020-04-03T13:24:27Z','primaryGroup'=>['id'=>12],'email'=>'sample@example.test'],
            ['id'=>10,'name'=>'Other Member','joined'=>1700000000,'primaryGroup'=>['id'=>12],'banned'=>true]
        ],
        '/forums/forums'=>[['id'=>4,'name'=>'Child','parentId'=>2],['id'=>2,'name'=>'Main','type'=>'category']],
        '/forums/topics'=>[['id'=>54,'title'=>'Migrated','forum'=>['id'=>4],'pinned'=>true,'locked'=>true,'tags'=>['import','test'],
            'firstPost'=>['id'=>73,'date'=>1700000000,'author'=>['id'=>9]],'posts'=>2,'bestAnswer'=>['id'=>74]]],
        '/forums/posts'=>[
            ['id'=>73,($version===4?'topic':'item_id')=>54,'date'=>1700000000,'author'=>['id'=>9],'content'=>'<p>Test</p><script>untrusted()</script>','reactions'=>[10=>['title'=>'Helpful']]],
            ['id'=>74,'item_id'=>54,'author'=>['id'=>0,'name'=>'Guest'],'content'=>'Second','date'=>1700000030,'hidden'=>true]
        ],
        '/core/messages'=>[['id'=>17,'title'=>'Private','date'=>1700000001,'author'=>['id'=>9],'content'=>'Start','participants'=>[9,10]]],
        '/core/messages/17/replies'=>[['id'=>27,'author'=>['id'=>10],'content'=>'Reply','date'=>1700000200]]
    ];
    // Force one row per page to exercise the real paginator without network access.
    $fetch=static function($url) use($rows) {
        parse_str(parse_url($url,PHP_URL_QUERY),$params);
        $page=(int)$params['page'];
        $set=$rows[parse_url($url,PHP_URL_PATH)];
        return ['page'=>$page,'totalResults'=>count($set),'totalPages'=>count($set),'results'=>array_slice($set,$page-1,1)];
    };
    capture((string)$version,'https://community.example.test/api',$dir,true,$fetch);
    mkdir($dir.'/files');
    $data=str_repeat('long attachment',81000);
    file_put_contents($dir.'/files/test.txt',$data);
    $m=json_decode(file_get_contents($dir.'/manifest.json'),true);
    $m['files']['attachments']=snapshotFile($dir,'attachments',[['id'=>33,'post'=>73,'name'=>'example.txt','path'=>'test.txt','sha256'=>hash('sha256',$data)]]);
    $m['files']['follows']=snapshotFile($dir,'follows',[['topic'=>54,'member'=>9]]);
    file_put_contents($dir.'/manifest.json',json_encode($m));
}
function importTests(string $dir): void {
    global $db;
    foreach ([4,5] as $v) {
        $db=connect(true,$dir."/test$v.sqlite");
        add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
        $snapshot=$dir."/test$v";
        fixture($v,$snapshot);
        $mig=new Migrator();
        $result=$mig->run($snapshot);
        check($result['rows']['posts']===2 && value('SELECT COUNT(*) FROM topics')===0,'dry run rollback');
        $original=file_get_contents("$snapshot/files/test.txt");
        file_put_contents("$snapshot/files/test.txt",'bad data');
        rejects(fn()=>$mig->run($snapshot,false),'checksum');
        check(value('SELECT count(*) FROM users')===1,'failed import rollback');
        file_put_contents("$snapshot/files/test.txt",$original);
        $mig->run($snapshot,false);
        check($mig->run($snapshot,false)['status']==='already imported','idempotent import');
        check(count(accessible(null))===0 && count(accessible(['id'=>1,'role'=>'admin']))===2,'imported hierarchy closed');
        check(value('SELECT parent FROM boards WHERE name=?',['Child'])===2,'parent remapping');
        check(value('SELECT COUNT(*) FROM users WHERE password IS NULL')===3,'no credentials copied');
        check(value('SELECT SUM(blocked) FROM users')===1,'ban preserved');
        check(value('SELECT author FROM posts WHERE id=1')===2,'author mapping');
        check(value('SELECT body FROM posts WHERE id=1')==='Test','legacy HTML text safety');
        $html="<p>\n\tFirst\n</p>\n\n<p>\n\tSecond<br>\n\tThird\n</p>".
            '<p><a href="<___base_url___>/topic/54-title/">View the full article</a></p>';
        $converted=importedPostText($html);
        check($converted==="First\n\nSecond\nThird\n\nView the full article",'source indentation does not inflate paragraph spacing');
        check(importedPostText("A\n\n\n\tB")==="A\n\n\n\tB",'plain text indentation retained');
        check(importedPostText("<pre>code\n\n\n\tindent</pre>")==="code\n\n\n\tindent",'preformatted whitespace retained');
        $tag=$v===4?'div':'header';
        $source="<p>\n\tIntro<br>\n\tSecond line<br>\n\t<br>\n\tNext paragraph\n</p>\n".
            '<blockquote class="ipsQuote" cite="<___base_url___>/topic/7/" data-ipsquote-userid="44">'.
            "<$tag class=\"ipsQuote_citation\">\n\tAvery said:\n</$tag>".
            "<div class=\"ipsQuote_contents\"><p>\n\tQuestion\n</p><p>Details</p></div></blockquote>".
            "<p>\n\tMy answer.\n</p>\n<pre>if (a &lt; b) {\n\tprint(1);\n}</pre><p>\n\tAfter.\n</p>";
        $expected="Intro\nSecond line\n\nNext paragraph\n\n> Avery said:\n> Question\n> \n> Details\n\nMy answer.\n\n".
            "‵‵‵\nif (a < b) {\n\tprint(1);\n}\n‵‵‵\n\nAfter.";
        check(importedPostText($source)===$expected,"v$v quotation and whitespace isolated from adjacent code");
        check(importedPostText($source,false)===$expected,"v$v private message preserves quoted passage");
        check(importedPostText('<blockquote data-cite="Alex" data-ipsquote-username="Alex"><div>Earlier</div></blockquote>')===
            "> Alex:\n> Earlier",'old quote with a display label');
        check(importedPostText('<blockquote data-cite="hidden@example.test" data-ipsquote-username="hidden@example.test">Text</blockquote>')===
            '> Text','do not import a hidden email as a quote title');
        check(importedPostText('<blockquote><p>Outer</p><blockquote>Inner</blockquote></blockquote><p>Reply</p>')===
            "> Outer\n> \n> > Inner\n\nReply",'nested quote and ordinary reply remain distinct');
        $oldPostJson=value("SELECT original FROM legacy WHERE kind='posts' AND local_id=1");
        query("UPDATE legacy SET original=? WHERE kind='posts' AND local_id=1",[json_encode(['content'=>$html])]);
        foreach ([plain($html),$converted] as $form) {
            $batch=[['id'=>1,'body'=>$form]];
            $layout=importedLayouts($batch,[1=>true]);
            check($layout[1]===['text'=>"First\n\nSecond\nThird",'label'=>'View the full article','target'=>1],'internal topic link remapped for visible target');
            check(importedLayouts($batch,[])[1]===['text'=>$converted],'private link withheld');
            check(importedLayouts([['id'=>1,'body'=>'Edited '.$form]],[1=>true])===[],'edited text takes priority');
        }
        query("UPDATE legacy SET original=? WHERE kind='posts' AND local_id=1",[$oldPostJson]);
        check(value('SELECT locked+pinned FROM topics')===2 && value('SELECT answer FROM topics')===2,'topic flags and answer');
        check(value('SELECT hidden FROM posts WHERE id=2')===1,'moderation state');
        check(value('SELECT COUNT(*) FROM reactions')===1 && value('SELECT COUNT(*) FROM follows')===1,'reactions and follows');
        check(value('SELECT COUNT(*) FROM messages')===2 && value('SELECT COUNT(*) FROM participants')===2,'message membership');
        check(implode('',array_column(rows('SELECT content FROM chunks ORDER BY seq'),'content'))===$original,'chunked binary integrity');
        query("UPDATE boards SET access='public' WHERE name='Child'");
        check(!accessible(null),'parent ACL cannot be bypassed');
        query("UPDATE boards SET access='groups' WHERE name='Main'");
        check((int)value("SELECT local_id FROM legacy WHERE kind='groups' AND source_id='12'")===12,'snapshot group number preserved');
        add('grants',['board'=>2,'team'=>12]);
        check(count(accessible(['id'=>2,'role'=>'member']))===2 && !accessible(['id'=>200,'role'=>'member']),'group membership inheritance');
        verifyDatabase();
        echo "Invision $v snapshot checks passed.\n";
    }
    rejects(fn()=>iterator_to_array(apiRows('/example',fn($path)=>['totalResults'=>3,'totalPages'=>3,'results'=>[['id'=>1]]])),'Repeated');
    rejects(fn()=>rejectSecrets(['account'=>['password'=>'discard']]),'secrets');
    rejects(fn()=>capture('5','http://localhost',$dir.'/invalid',false),'HTTPS');
    putenv('CX_UPLOADS='.$dir);
    check(mediaPath('uploads','../private.txt')===null && mediaPath('uploads','https://example.org')===null,'media confinement');
    check(mediaPath('uploads','test5/files/test.txt')!==null,'relative media path');
    $db=null;
}
function sqlFixture(int $version,string $prefix): string {
    $sql="-- Synthetic data. No product code or production records.\n";
    $tables=[
        'core_applications'=>['app_directory app_version',"(‘forums’,‘$version.0’ )"],
        'core_groups'=>['g_id g_name',"(7,'Readers')"],
        'core_members'=>['member_id name email member_group_id joined members_pass_hash',"(12,'Eli O\\'Brian','reader@example.test',7,1450000000,'DO-NOT-MIGRATE'),(15,'Lee','lee@example.test',7,1440000000,NULL)"],
        'forums_forums'=>['id parent_id sub_can_post name',"(1,-1,0,'Category'),(2,1,1,'Testing')"],
        'forums_topics'=>['tid forum_id title approved topic_firstpost starter_id start_date state pinned',"(9,2,'It''s a test',1,80,12,1460000000,'open',1)"],
        'forums_posts'=>['pid topic_id author_id post_date post queued',"(80,9,12,1460000000,'<p>Snowman ☃</p>',0),(82,9,15,1460000001,'A comma, a ; and a ) plus\\nnew line',0)"],
        'core_message_topics'=>['mt_id mt_title mt_date',"(1,'Private',1460000000)"],
        'core_message_posts'=>['msg_id msg_topic_id msg_author_id msg_date msg_post',"(1,1,12,1460000000,'Secret')"],
        'core_message_topic_user_map'=>['map_topic_id map_user_id map_user_active map_user_banned',"(1,12,1,0),(1,15,0,0)"],
        'core_attachments'=>['attach_id attach_file attach_location attach_filesize',"(40,'foo.txt','data/foo.txt',6)"],
        'core_attachments_map'=>['attachment_id location_key id1 id2',"(40,'forums_Forums',9,80)"],
        'core_permission_index'=>['perm_type app perm_type_id perm_view perm_2',"(‘forum’,‘forums’,2,‘,7,’,‘,7,’)"],
        'downloads_categories'=>['cid cparent cname',"(1,0,'Files')"],
        'downloads_files'=>['file_id file_name file_cat file_open file_submitter file_submitted',"(1,'Archive',1,1,12,1460000000)"]
    ];
    $q=chr(96);
    foreach ($tables as $table=>[$fields,$values]) {
        $cols=explode(' ',$fields);
        $defs=implode(",\n",array_map(fn($f)=>" $q$f$q TEXT",$cols));
        $explicit=$version===4?'':" (".$q.implode($q.','.$q,$cols).$q.")";
        $sql.="CREATE TABLE $q$prefix$table$q (\n$defs\n) ENGINE=InnoDB;\nINSERT INTO $q$prefix$table$q$explicit VALUES $values;\n";
    }
    return str_replace(['‘','’'],"'",$sql);
}
function sqlTests(string $dir): void {
    global $db;
    foreach ([4,5] as $v) {
        $source="$dir/source$v.sql".($v===4?'.gz':'');
        $sql=sqlFixture($v,'demo_')."INSERT INTO demo_forums_topics(tid,forum_id,title,approved,start_date,state,moved_to)
            VALUES (10,1,'Moved',1,1460000000,'closed','9&2');\n".
            "INSERT INTO demo_downloads_files(file_id,file_cat,file_name,file_open,file_submitted,file_pinned,file_featured)
            VALUES (8,1,'Archived release',0,1460000000,1,1);\n";
        file_put_contents($source,$v===4?gzencode($sql):$sql);
        $snapshot="$dir/sql$v";
        (new Backup())->convert((string)$v,$source,$snapshot,'demo_');
        check(!str_contains(file_get_contents("$snapshot/members.jsonl"),'DO-NOT-MIGRATE'),'exclude credentials');
        $db=connect(true,"$dir/sql$v.sqlite");
        add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
        foreach (['missing'=>'NULL','wrong-board'=>"'9&1'"] as $case=>$target) {
            file_put_contents("$dir/$case.sql",str_replace("'9&2'",$target,$sql));
            $bad="$dir/sql$v-$case";
            (new Backup())->convert((string)$v,"$dir/$case.sql",$bad,'demo_');
            rejects(fn()=>(new Migrator())->run($bad,false),'Missing posts for topic 10');
            check(!value('SELECT count(*) FROM topics'),'broken topic import rolls back');
        }
        $report=(new Migrator())->run($snapshot,false);
        check(value('SELECT count(*) FROM topics')===1 && value('SELECT count(*) FROM posts')===2
            && value("SELECT 1 FROM legacy WHERE kind='topics' AND source_id='10' AND local_id IS NULL")
            && ($report['review']['postless topic redirects retained in migration records only']??0)===1,
            'verified move marker is preserved without a duplicate topic or invented post');
        check(value('SELECT COUNT(*) FROM users')===3 && value('SELECT COUNT(*) FROM boards')===2,'SQL users and forums');
        $flagged=(int)value("SELECT id FROM downloads WHERE title='Archived release' AND hidden=1");
        check($flagged && setting('download_pin_'.$flagged)==='1' && setting('download_feature_'.$flagged)==='1',
            'SQL import preserves pin and feature without making a hidden download public');
        check(value('SELECT title FROM topics')==="It's a test",'escaped apostrophe');
        check(value('SELECT name FROM users WHERE id=2')==="Eli O'Brian",'escaped backslash');
        check(value('SELECT body FROM posts WHERE id=1')==='Snowman ☃','unicode preservation');
        check(str_contains(value('SELECT body FROM posts WHERE id=2'),"\nnew line"),'SQL escaped line break');
        check(value('SELECT count(*) FROM participants')===1,'exclude former participants');
        check(value('SELECT COUNT(*) FROM downloads')===2 && value('SELECT COUNT(*) FROM media')===1,'download and media mapping');
        if (!is_dir("$dir/data")) mkdir("$dir/data");
        file_put_contents("$dir/data/foo.txt",'sample');
        check(checkMedia(true)['uploads']['verified']===1,'hash linked media');
        file_put_contents("$dir/data/foo.txt",'change');
        check(checkMedia(true)['uploads']['hash mismatch']===1,'detect changed media');
        $db=null;
    }
    file_put_contents("$dir/bad.sql","INSERT INTO demo_core_members (member_id,name) VALUES (1,FUNCTION());");
    rejects(fn()=>Source::open("$dir/bad.sql",'demo_'),'literal');
    sqlPrivacyTests($dir);
    foreach ([4,5] as $version) {
        $prices=sqlFixture($version,'prices_').<<<'SQL'
INSERT INTO prices_downloads_files(file_id,file_cat,file_name,file_open,file_purchasable,file_cost,file_nexus,file_renewal_term,file_renewal_price,file_published) VALUES
(2,1,'Free',1,1,NULL,NULL,0,'{"GBP":{"amount":"0","currency":"GBP"}}',1450000000),
(3,1,'Store',1,1,NULL,'4',0,NULL,1450000000),
(4,1,'Renewing',1,1,NULL,NULL,1,'{"GBP":{"amount":"3","currency":"GBP"}}',1450000000),
(5,1,'Paid',1,0,'{"USD":{"amount":"1.00","currency":"USD"}}',NULL,0,NULL,1450000000),
(6,1,'Unknown',1,1,'malformed',NULL,0,NULL,1450000000),
(7,1,'Scheduled',1,1,'',NULL,0,NULL,4102444800),
(8,1,'Hidden',0,1,NULL,NULL,0,NULL,1450000000);
INSERT INTO prices_downloads_files(file_id,file_cat,file_name,file_open,file_purchasable) VALUES (9,1,'Incomplete',1,1);
SQL;
        $src=$dir.'/price'.$version.'.sql';
        file_put_contents($src,$prices);
        $path=$dir.'/prices'.$version;
        (new Backup())->convert((string)$version,$src,$path,'prices_');
        $records=array_column(array_map(fn($line)=>json_decode($line,true,flags:JSON_THROW_ON_ERROR),
            file($path.'/downloads.jsonl',FILE_IGNORE_NEW_LINES)) ,null,'id');
        check(count($records)===9 && !$records[1]['paid'] && !$records[2]['paid'],'zero renewal template is free');
        foreach ([3,4,5,6,9] as $id) check($records[$id]['paid'],'restricted or uncertain pricing is held');
        check($records[7]['hidden'] && $records[8]['hidden'] && !$records[2]['hidden'],'scheduled and hidden downloads');
    }
}

function sqlPrivacyTests(string $dir): void {
    global $db;
    foreach ([4,5] as $version) {
        $root="$dir/bylines-$version";
        $sql=sqlFixture($version,'priv_').<<<'SQL'
INSERT INTO priv_core_message_topics(mt_id,mt_title,mt_date,mt_is_deleted) VALUES
(2,'Two',100,0),(3,'Three',100,0),(4,'Four',100,0),(5,'Deleted',100,1),
(6,'Former',100,0),(7,'Unknown',100,NULL),(8,'Eight',100,0),(9,'Nine',100,0);
INSERT INTO priv_core_message_topic_user_map(map_topic_id,map_user_id,map_user_active,map_user_banned,map_user_left,map_left_time,map_has_unread) VALUES
(2,12,1,0,0,NULL,0),(2,15,1,0,0,0,0),(2,15,1,0,1,0,0),
(3,12,0,0,0,0,0),(3,12,1,0,0,0,0),(3,15,1,0,0,0,0),(3,15,1,1,0,0,0),
(4,12,1,0,0,0,0),(4,12,1,0,0,0,1),(4,15,1,0,0,0,0),(4,15,1,0,NULL,0,0),
(5,12,1,0,0,0,0),(6,12,1,0,1,0,0),(6,15,1,0,0,120,0),(7,12,1,0,0,0,0),
(8,15,1,0,0,0,0),(8,12,1,NULL,0,0,0),(8,12,1,0,0,0,0),
(9,12,1,0,0,0,0),(9,12,NULL,0,0,0,0),(9,15,1,0,0,123,0),(9,15,1,0,0,0,0);
INSERT INTO priv_forums_topics(tid,forum_id,title,approved,topic_firstpost,starter_id,starter_name,start_date,is_anon) VALUES
(10,2,'Archived opener',1,100,12,'Private byline',100,1),
(11,2,'Archive ID fallback',1,110,12,'Private byline',100,1),
(12,2,'Missing first ID',1,NULL,12,'Private byline',100,1),
(13,2,'Stale first ID',1,999,12,'Private byline',100,1),
(14,2,'Post flag',1,140,12,'Private byline',100,0),
(15,2,'Ordinary opener',1,150,15,'Lee',100,0),
(16,2,'Archive flag',1,160,12,'Private byline',100,0),
(17,2,'Overlapping IDs',1,170,12,'Private byline',100,1);
INSERT INTO priv_forums_posts(pid,topic_id,author_id,author_name,post_date,post,queued,edit_name,is_anon,post_is_anon) VALUES
(101,10,15,'Lee',101,'Visible reply',0,NULL,0,0),
(120,12,12,'Private byline',100,'Unknown opener',0,'Private editor',0,0),
(121,12,15,'Lee',101,'Another visible reply',0,NULL,0,0),
(140,14,12,'Private byline',100,'Flagged first post',0,'Private editor',1,0),
(150,15,15,'Lee',100,'Signed',0,'Named editor',0,0),
(151,15,12,'Private byline',101,'Flagged reply',0,'Private editor',0,1);
INSERT INTO priv_forums_archive_posts(archive_id,archive_original_pid,archive_topic_id,archive_author_id,archive_author_name,archive_content_date,archive_content,archive_queued,archive_is_anon) VALUES
(810,100,10,12,'Private byline',100,'Original ID opener',0,0),
(110,NULL,11,12,'Private byline',100,'Archive ID opener',0,0),
(813,130,13,12,'Private byline',100,'Stale opener',0,0),
(815,152,15,12,'Private byline',102,'Flagged archive reply',0,1),
(816,160,16,12,'Private byline',100,'Flagged archive opener',0,1),
(817,170,17,12,'Private byline',100,'Original opener',0,0),
(170,171,17,12,'Private byline',101,'Ambiguous archive ID',0,0);
SQL;
        file_put_contents($root.'.sql',$sql);
        (new Backup())->convert((string)$version,$root.'.sql',$root,'priv_');
        $people=[];
        foreach (readLines($root.'/participants.jsonl') as $row)
            $people[]=$row['conversation'].'-'.$row['member'].'-'.(int)$row['seen'];
        sort($people);
        check($people===['2-12-1','4-12-0','8-15-1'],"version $version requires all participant rows to agree and preserves unread state");
        foreach (['topics','posts'] as $kind) {
            $snapshot=file_get_contents($root.'/'.$kind.'.jsonl');
            check(!str_contains($snapshot,'Private byline') && !str_contains($snapshot,'Private editor'),"version $version anonymous $kind snapshot");
        }
        check(str_contains($snapshot,'Named editor'),"version $version keeps signed post metadata");
        foreach (readLines($root.'/topics.jsonl') as $row) if ($row['id']===17)
            check($row['firstPost']['id']===170,"version $version prefers an original ID over a conflicting archive ID");
        $db=connect(true,$root.'.sqlite');
        add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
        (new Migrator())->run($root,false);
        check(value('SELECT count(*) FROM participants')===3,"version $version duplicate recipient rows never grant access");
        check(value("SELECT count(*) FROM topics WHERE author IS NULL AND guest='Anonymous'")===7,
            "version $version anonymous topic bylines survive first-post reconciliation");
        check(value("SELECT count(*) FROM posts WHERE author IS NULL AND guest='Anonymous'")===10,
            "version $version active and archived hidden bylines survive import");
        check(value("SELECT count(*) FROM posts WHERE author=3 AND body IN ('Visible reply','Another visible reply','Signed')")===3,
            "version $version separate identified replies stay signed");
        check(value("SELECT count(*) FROM legacy WHERE kind='posts' AND source_id IN ('100','110','130','160')")===4,
            "version $version archived original and fallback IDs preserved");
        $db=null;
    }
}

function otherTests(string $dir): void {
    global $db;
    $samples=[
        'phpbb'=><<<'SQL'
INSERT INTO phpbb_groups (group_id,group_name) VALUES (3,'Ordinary users');
INSERT INTO phpbb_users (user_id,username,user_email,user_regdate,user_type,group_id,user_password) VALUES (19,'Test','test@example.test',101,0,3,'ignored');
INSERT INTO phpbb_forums (forum_id,parent_id,forum_name,forum_type,forum_status) VALUES (4,0,'First forum',1,0);
INSERT INTO phpbb_topics (topic_id,forum_id,topic_title,topic_poster,topic_time,topic_status,topic_visibility) VALUES (6,4,'Test',19,106,0,1);
INSERT INTO phpbb_posts (post_id,topic_id,poster_id,post_time,post_text,post_visibility) VALUES (8,6,19,106,'Text',1),(10,6,1,107,'Hidden',0);
INSERT INTO phpbb_attachments (attach_id,post_msg_id,in_message,is_orphan,physical_filename,real_filename,filesize) VALUES (27,8,0,0,'data/foo.txt','example.txt',6);
INSERT INTO phpbb_topics_watch (topic_id,user_id) VALUES (6,19);
SQL,
        'xenforo'=><<<'SQL'
INSERT INTO xf_user_group (user_group_id,title) VALUES (8,'Registered');
INSERT INTO xf_user (user_id,username,email,user_group_id,register_date,user_state) VALUES (19,'Test','test@example.test',8,101,'valid');
INSERT INTO xf_node (node_id,parent_node_id,title,node_type_id) VALUES (4,0,'First forum','Forum');
INSERT INTO xf_thread (thread_id,node_id,title,user_id,post_date,discussion_open,discussion_state) VALUES (6,4,'Test',19,106,1,'visible');
INSERT INTO xf_post (post_id,thread_id,user_id,post_date,message,message_state) VALUES (8,6,19,106,'Text','visible'),(10,6,0,107,'Hidden','deleted');
INSERT INTO xf_thread_watch (thread_id,user_id) VALUES (6,19);
SQL
    ];
    foreach ($samples as $kind=>$sql) {
        file_put_contents("$dir/$kind.sql",$sql);
        $db=connect(true,"$dir/$kind.sqlite");
        add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
        (new OtherForums($kind))->convert("$dir/$kind.sql","$dir/$kind");
        (new Migrator())->run("$dir/$kind",false);
        check(value('SELECT COUNT(*) FROM posts')===2 && value('SELECT SUM(hidden) FROM posts')===1,"$kind post visibility");
        check(value('SELECT COUNT(*) FROM follows')===1 && value('SELECT COUNT(*) FROM topics')===1,"$kind topics");
        check(!accessible(null) && value('SELECT COUNT(*) FROM users')===2,"$kind access");
        check(value('SELECT author FROM posts WHERE id=1')===2,"$kind authors");
        if ($kind==='phpbb') check(value('SELECT COUNT(*) FROM media')===1,'phpBB attachment');
        echo "$kind snapshot checks passed.\n";
        $db=null;
    }
}
final class TestClient {
    public string $csrf='';
    public string $cookie='';
    public string $headers='';
    public string $location='';
    public function __construct(public string $origin,private bool $unlockFixtureAdmin=true) {}
    public function request(string $path='',#[SensitiveParameter] ?array $data=null,int $status=200,?string $range=null,bool $choice=false): string {
        $ch=curl_init($this->origin.'/'.$path);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true,CURLOPT_COOKIE=>$this->cookie,
            CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>35,CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,CURLINFO_HEADER_OUT=>true]);
        if ($data!==null) curl_setopt($ch,CURLOPT_POSTFIELDS,$data);
        if ($range!==null) curl_setopt($ch,CURLOPT_RANGE,$range);
        if ($choice) curl_setopt($ch,CURLOPT_HTTPHEADER,['X-CommunityEx-Choice: 1']);
        $response=curl_exec($ch);
        check(is_string($response),'HTTP connection');
        $code=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
        $bytes=curl_getinfo($ch,CURLINFO_HEADER_SIZE);
        $this->headers=substr($response,0,$bytes);
        $body=substr($response,$bytes);
        if ($code!==$status && preg_match('~<h1>([^<>]+)</h1>~',$body,$error)) echo 'Unexpected heading: '.$error[1].PHP_EOL;
        check($code===$status,"HTTP $path expected $status, got $code for ".($data['action']??'GET'));
        if (preg_match('/Set-Cookie: ([^;]+)/i',$this->headers,$m)) {
            $this->cookie=$m[1];
        }
        if (preg_match('/name="csrf" value="([a-f0-9]+)"/',$body,$m)) $this->csrf=$m[1];
        $this->location=preg_match('/Location: \.\/(.*)\r/i',$this->headers,$m)?trim($m[1]):'';
        return $body;
    }
    public function action(string $action,#[SensitiveParameter] array $data=[],int $status=303): string {
        global $db;
        $body=$this->request('',['csrf'=>$this->csrf,'action'=>$action]+$data,$status);
        // Most feature fixtures request an administrator who is ready to work.
        // Exercise the real unlock form. Session tests opt out and two-step
        // fixtures finish the second factor before explicitly unlocking.
        if ($this->unlockFixtureAdmin && $action==='login' && $status===303 && $this->location!=='?p=second'
            && isset($data['email'],$data['password']) && $db instanceof PDO &&
            value("SELECT 1 FROM users WHERE role='admin' AND email=? COLLATE NOCASE",[trim($data['email'])])) {
            $location=$this->location;
            $headers=$this->headers;
            $this->unlockAdmin($data['password']);
            $this->location=$location;
            $this->headers=$headers;
        }
        return $body;
    }
    public function unlockAdmin(#[SensitiveParameter] string $password): void {
        $challenge=$this->request('?p=admin');
        check(str_contains($challenge,'name="action" value="admin-unlock"'),'administrator receives a password prompt');
        $cookie=$this->cookie;
        $csrf=$this->csrf;
        $this->action('admin-unlock',compact('password'));
        check($this->location==='?p=admin' && $this->cookie!==$cookie,'unlock redirects and rotates the session');
        $dashboard=$this->request('?p=admin');
        check($this->csrf!==$csrf && str_contains($dashboard,'name="action" value="admin-lock"'),
            'dashboard unlocked with a new form token');
    }
}
function withServer(string $dir,callable $callback,?string $router=null): void {
    $sock=stream_socket_server('tcp://127.0.0.1:0');
    $address=stream_socket_get_name($sock,false);
    fclose($sock);
    $log="$dir/server.log";
    $cmd=[PHP_BINARY,'-d','error_reporting=-1','-d','log_errors=1','-d','display_errors=0','-S',$address,'-t',__DIR__.'/public'];
    if ($router!==null) $cmd[]=$router;
    // Many virtual users share a single address in the test harness. Exercise
    // the production window separately with deterministic timestamps.
    $childEnv=getenv();
    foreach (['REQUESTS','POSTS','SESSIONS','TOTAL_REQUESTS','TOTAL_POSTS','TOTAL_SESSIONS'] as $metric) $childEnv['CX_RPM_'.$metric]='10000';
    $process=proc_open($cmd,[0=>['pipe','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes,__DIR__,$childEnv,['bypass_shell'=>true]);
    try {
        for ($try=0;$try<75;$try++) {
            $conn=@stream_socket_client('tcp://'.$address,$err,$msg,0.1);
            if ($conn) {fclose($conn);break;}
            usleep(40000);
        }
        ensure((bool)$conn,'Cannot start loopback test server.');
        $callback('http://'.$address);
    } finally {
        proc_terminate($process);proc_close($process);
    }
    check(!preg_match('/PHP (?:Warning|Deprecated|Fatal|Notice)|CommunityEx: /',file_get_contents($log)),'PHP server log must be clean');
}
function httpTests(string $dir): void {
    global $db;
    $password=bin2hex(random_bytes(14));
    putenv("CX_PASSWORD=$password");
    putenv('CX_DATA='.$dir.'/site');
    putenv('CX_HTTPS');
    child(['install','owner@example.test','Admin','Test board']);
    child(['check']);
    $db=connect();
    check(password_verify($password,value('SELECT password FROM users WHERE id=1')),'installation password');
    withServer($dir,function(string $base) use($password,$dir) {
        $owner=new TestClient($base);
        $member=new TestClient($base);
        $guest=new TestClient($base);
        $home=$guest->request();
        check(str_contains($home,'Test board') && !str_contains($home,'Join now'),'closed registration');
        check(str_contains(strtolower($guest->headers),'content-security-policy:') && str_contains(strtolower($guest->headers),'httponly'),'response protections');
        $guest->request('?p=register',null,403);
        $guest->request('?p=admin',null,403);
        $guest->request('schema.sql',null,404);
        $guest->request('',['action'=>'settings','csrf'=>'bogus'],403);
        $owner->request('?p=login');
        $old=$owner->cookie;
        check(strlen($owner->csrf)===64,'Form token present');
        check(strlen($old)>15,'Session cookie present');
        $owner->request('?p=login');
        check($old===$owner->cookie,'Session persisted across two requests');
        $owner->action('login',['email'=>'owner@example.test','password'=>$password]);
        check($old!==$owner->cookie,'session rotation');
        $owner->request('?p=admin');
        $guest->request('?p=storage',null,403);
        mkdir("$dir/library");
        child(['storage','downloads',"$dir/library"]);
        $folder=realpath("$dir/library");
        check(str_contains($owner->request('?p=storage'),htmlspecialchars($folder)),'administrator can select an approved library');
        $owner->action('storage',['downloads'=>$dir],422);
        $owner->action('storage',['downloads'=>$folder]);
        check(setting('path_downloads')===$folder,'approved path persisted');
        $owner->action('settings',['title'=>'Test board','intro'=>'Start a discussion','open'=>'on']);
        $owner->action('board',['name'=>'Main','kind'=>'category','icon'=>'chat','access'=>'public']);
        $owner->action('board',['name'=>'Help','kind'=>'discussions','icon'=>'help','access'=>'public','parent'=>'1']);
        $owner->action('board',['name'=>'Staff only','kind'=>'discussions','icon'=>'help','access'=>'admin']);
        $owner->action('board',['id'=>'1','name'=>'Cycle','kind'=>'category','icon'=>'chat','access'=>'public','parent'=>'2'],422);
        check(!str_contains($guest->request(),'Staff only'),'guest directory privacy');
        $guest->request('?p=board&id=3',null,404);
        $member->request('?p=register');
        $member->action('register',['name'=>'Reader','email'=>'reader@example.test','password'=>$password]);
        $member->request('?p=new');
        $member->action('board',['name'=>'Nope'],403);
        $member->action('create',['board'=>3,'title'=>'Hidden','body'=>'Denied'],404);
        $member->action('create',['board'=>2,'title'=>'Welcome','body'=>'Hello <script>bad()</script>','tags'=>'test']);
        $topic=$member->request($member->location);
        check(str_contains($topic,'&lt;script&gt;') && !str_contains($topic,'<script>bad()'),'escape user content');
        $member->action('bookmark',['id'=>1]);
        check(str_contains($member->request('?p=saved'),'Welcome'),'saved topics');
        $owner->request('?p=topic&id=1');
        file_put_contents("$dir/example.txt","A short text attachment.\n");
        $owner->action('reply',['id'=>1,'body'=>'Another reply','attachment'=>new CURLFile("$dir/example.txt",'text/plain','example.txt')]);
        check($guest->request('?p=file&id=1')==="A short text attachment.\n",'authenticated policy for public file');
        $member->action('edit',['id'=>2,'body'=>'Forbidden'],403);
        check(str_contains($member->request('?p=alerts'),'Welcome'),'notification');
        $member->action('like',['id'=>2]);
        $member->action('report',['id'=>2,'reason'=>'Review requested']);
        check(str_contains($owner->request('?p=reports'),'Review requested'),'moderation queue');
        $owner->action('resolve',['id'=>2]);
        $owner->action('moderate',['id'=>2]);
        $guest->request('?p=file&id=1',null,404);
        check(!str_contains($guest->request('?p=search&q=Another'),'Welcome'),'hidden post search');
        $owner->action('moderate',['id'=>2]);
        $owner->action('locked',['id'=>1]);
        $member->action('reply',['id'=>1,'body'=>'Not allowed'],403);
        $owner->action('locked',['id'=>1]);
        $owner->action('move',['id'=>1,'board'=>3]);
        check(!str_contains($member->request('?p=saved'),'Welcome'),'moved bookmark confidentiality');
        $member->request('?p=topic&id=1',null,404);
        $guest->request('?p=file&id=1',null,404);
        $owner->action('move',['id'=>1,'board'=>2]);
        $member->action('send',['recipient'=>1,'title'=>'Message','body'=>'Private note']);
        check(str_contains($owner->request('?p=inbox&id=1'),'Private note'),'message recipients');
        $guest->request('?p=inbox&id=1',null,403);
        atomic(function(){
            for ($n=2;$n<=2*PAGE;$n++) add('messages',['thread'=>1,'author'=>2,'body'=>'Row '.$n,'created'=>time()]);
            for ($n=1;$n<=9*PAGE;$n++) {
                $t=add('threads',['title'=>'Conversation '.$n,'updated'=>time()-$n]);
                add('participants',['user'=>1,'thread'=>$t]);
            }
        });
        $owner->action('send',['id'=>1,'body'=>'New page reply']);
        check($owner->location==='?p=inbox&id=1&page=3#message-41','reply redirects to exact message on a new page');
        $last=$owner->request($owner->location);
        check(str_contains($last,'id="message-41"') && str_contains($last,'New page reply') && !str_contains($last,'rel="next"'),'last page shows reply');
        $middle=$member->request('?p=inbox&id=1&page=2&from=4');
        check(substr_count($middle,'aria-current="page">2<')===2 && str_contains($middle,'name="id" value="1"') && str_contains($middle,'?p=inbox&amp;page=4'),'conversation pager preserves context');
        check(value('SELECT seen FROM participants WHERE user=2 AND thread=1')===0,'reading an earlier page keeps unread status');
        check(str_contains($member->request('?p=inbox&id=1&page=9999'),'New page reply'),'stale page clamps to last page');
        check(value('SELECT seen FROM participants WHERE user=2 AND thread=1')===1,'reading last page marks conversation seen');
        $inbox=$owner->request('?p=inbox&page=5');
        check(str_contains($inbox,'aria-label="Page 10"') && str_contains($inbox,'aria-label="Page 1"') && str_contains($inbox,'aria-label="Jump to page"'),'inbox has first and last links plus jump');
        check(!str_contains($member->request('?p=inbox'),'aria-label="Jump to page"'),'inbox counts scoped to participants');
        $other=new TestClient($base);
        $other->request('?p=register');
        $other->action('register',['name'=>'Other','email'=>'other@example.test','password'=>$password]);
        $other->request('?p=inbox&id=1',null,404);
        $other->request();
        $other->action('send',['id'=>1,'body'=>'unauthorized'],404);
        $member->request('?p=settings');
        $member->action('profile',['bio'=>'Test bio','listed'=>'on']);
        check(str_contains($member->request('?p=member&id=2'),'Test bio'),'profile');
        // Same-second imports, including a hidden post on a page boundary.
        // Filtering after LIMIT would omit a visible reply or leak the hidden one.
        $start=time()-900;
        $long=add('topics',['board'=>2,'author'=>1,'title'=>'Page boundaries','created'=>$start,'updated'=>$start]);
        $all=$visible=[];
        for ($i=1;$i<=2*PAGE+3;$i++) {
            $hidden=(int)($i===PAGE || $i===2*PAGE+1);
            $pid=add('posts',['topic'=>$long,'author'=>1,'created'=>$start,'hidden'=>$hidden,
                'body'=>$hidden?'Moderator only boundary':'Visible reply '.$i]);
            $all[]=$pid;
            if (!$hidden) $visible[]=$pid;
        }
        foreach ([[$guest,$visible],[$member,$visible],[$owner,$all]] as [$viewer,$expected]) {
            $html=$viewer->request("?p=topic&id=$long&page=2");
            preg_match_all('/id="post-([0-9]+)"/',$html,$ids);
            check(array_map('intval',$ids[1])===array_slice($expected,PAGE,PAGE),'stable reply order within viewer scope');
            if ($viewer!==$owner) check(!str_contains($html,'Moderator only boundary'),'hidden text excluded from pagination and metadata');
        }
        $member->request('?p=settings');
        $owner->action('account',['id'=>2,'role'=>'member','blocked'=>'1']);
        $member->request('?p=settings',null,403);
        $owner->action('logout');
        $owner->request('?p=admin',null,403);
    });
    child(['backup',$dir.'/backup.sqlite']);
    check(filesize($dir.'/backup.sqlite')>10000,'backup snapshot');
    $db=null;
    echo "HTTP workflow checks passed.\n";
}
function clearTestDir(string $dir): void {
    $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $item) {
        if ($item->isDir() && !$item->isLink()) rmdir($item->getPathname());
        else unlink($item->getPathname());
    }
    rmdir($dir);
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    putenv('CX_DB_DRIVER=sqlite');
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-tests-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create test directory.');
    try {
        require_once __DIR__.'/TrafficTests.php';
        trafficTests($dir);
        importTests($dir);
        sqlTests($dir);
        require_once __DIR__.'/ContentProjectionTests.php';
        contentProjectionTests($dir);
        otherTests($dir);
        require_once __DIR__.'/AdapterTests.php';
        adapterTests($dir);
        require_once __DIR__.'/AdapterLimitTests.php';
        adapterLimitTests($dir);
        require_once __DIR__.'/InvisionGroupLimitsTests.php';
        invisionGroupLimitsTests($dir);
        require_once __DIR__.'/InvisionMigrationTests.php';
        completeMigrationTests($dir);
        require_once __DIR__.'/InvisionMediaTests.php';
        invisionMediaTests($dir);
        httpTests($dir);
        require_once __DIR__.'/ManualChecks.php';
        check(checkCommunityManuals()>0,'manual version and local links');
        require_once __DIR__.'/AdminSessionTests.php';
        adminSessionTests($dir);
        require_once __DIR__.'/AdminSetupTests.php';
        adminSetupTests();
        require_once __DIR__.'/SetupWebTests.php';
        setupWebTests($dir);
        require_once __DIR__.'/InstallerTests.php';
        installerTests($dir);
        require_once __DIR__.'/WorkflowTests.php';
        workflowTests($dir);
        require_once __DIR__.'/MediaTests.php';
        mediaTests($dir);
        require_once __DIR__.'/MediaTransferTests.php';
        mediaTransferTests($dir);
        require_once __DIR__.'/SafetyTests.php';
        safetyTests($dir);
        require_once __DIR__.'/SiteContentTests.php';
        siteContentTests($dir);
        require_once __DIR__.'/SignupGuardTests.php';
        signupGuardTests();
        require_once __DIR__.'/SignupNetworksTests.php';
        signupNetworksTests($dir);
        require_once __DIR__.'/ScheduledTasksTests.php';
        scheduledTasksTests($dir);
        require_once __DIR__.'/TwoStepTests.php';
        twoStepTests($dir);
        require_once __DIR__.'/EditorTests.php';
        editorTests($dir);
        require_once __DIR__.'/EventsTests.php';
        eventsTests($dir);
        require_once __DIR__.'/RegistrationTests.php';
        registrationTests($dir);
        require_once __DIR__.'/SignupPoliciesTests.php';
        signupPoliciesTests($dir);
        require_once __DIR__.'/ApprovalPolicyTests.php';
        approvalPolicyTests($dir);
        require_once __DIR__.'/PostApprovalsTests.php';
        postApprovalsTests($dir);
        require_once __DIR__.'/ActivationTests.php';
        activationTests($dir);
        require_once __DIR__.'/PasswordSourceTests.php';
        passwordSourceTests($dir);
        require_once __DIR__.'/PasswordBridgeTests.php';
        passwordBridgeTests($dir);
        require_once __DIR__.'/PasswordImportTests.php';
        passwordImportTests($dir);
        require_once __DIR__.'/LoginIdentityTests.php';
        loginIdentityTests($dir);
        require_once __DIR__.'/PaletteTests.php';
        paletteTests($dir);
        require_once __DIR__.'/ThemeTests.php';
        themeTests($dir);
        require_once __DIR__.'/ThemeImportTests.php';
        themeImportTests($dir);
        require_once __DIR__.'/AdminImportTests.php';
        adminImportTests($dir);
        require_once __DIR__.'/ForumThemeTests.php';
        $fixture=$dir.'/forum-design-'.bin2hex(random_bytes(5));
        ensure(mkdir($fixture,0700),'Cannot create forum style test workspace.');
        try {forumThemeTests($fixture);}
        finally {clearTestDir($fixture);}
        foreach (['SmfEligibility','SmfTheme','SmfDownloads','SmfGallery','SmfPages','SmfBoardRights'] as $component) {
            require_once __DIR__.'/'.$component.'Tests.php';
            $fixture=$dir.'/'.$component.'-'.bin2hex(random_bytes(6));
            ensure(mkdir($fixture,0700),'Cannot create SMF test workspace.');
            try {(lcfirst($component).'Tests')($fixture);}
            finally {clearTestDir($fixture);}
        }
        require_once __DIR__.'/SearchIndexTests.php';
        searchIndexTests($dir);
        require_once __DIR__.'/PhpBBLiveTests.php';
        phpBBLiveTests($dir);
        require_once __DIR__.'/ForumRootTests.php';
        forumRootTests($dir);
        require_once __DIR__.'/NativeStorageTests.php';
        nativeStorageTests($dir);
        require_once __DIR__.'/UploadTypesTests.php';
        uploadTypesTests($dir);
        require_once __DIR__.'/AdminSettingsTests.php';
        adminSettingsTests($dir);
        require_once __DIR__.'/TopicLockTests.php';
        topicLockTests($dir);
        require_once __DIR__.'/FriendlyUrlTests.php';
        friendlyUrlTests($dir);
        require_once __DIR__.'/RoutingDownloadsTests.php';
        routingDownloadsTests($dir);
        require_once __DIR__.'/EmailSettingsTests.php';
        emailSettingsTests($dir);
        require_once __DIR__.'/GalleryTests.php';
        galleryTests($dir);
        require_once __DIR__.'/GalleryImportTests.php';
        galleryImportTests($dir);
        require_once __DIR__.'/AdminMembersTests.php';
        adminMembersTests($dir);
        require_once __DIR__.'/AdminDownloadsTests.php';
        adminDownloadsTests($dir);
        require_once __DIR__.'/ExternalPackageTests.php';
        externalPackageTests($dir);
        require_once __DIR__.'/DownloadApprovalsTests.php';
        downloadApprovalsTests($dir);
        require_once __DIR__.'/ThemeLibraryTests.php';
        themeLibraryTests($dir);
        require_once __DIR__.'/PublishingLimitsTests.php';
        publishingLimitsTests($dir);
        require_once __DIR__.'/StorageBudgetTests.php';
        storageBudgetTests($dir);
        require_once __DIR__.'/ClubImportTests.php';
        clubImportTests($dir);
        require_once __DIR__.'/ClubTests.php';
        clubTests($dir);
        require_once __DIR__.'/BlogTests.php';
        blogTests($dir);
        require_once __DIR__.'/CourseTests.php';
        courseTests($dir);
        require_once __DIR__.'/FeedbackTests.php';
        feedbackTests($dir);
        require_once __DIR__.'/AchievementTests.php';
        achievementTests($dir);
        require_once __DIR__.'/CommerceTests.php';
        commerceTests($dir);
        require_once __DIR__.'/PrivacyTests.php';
        privacyTests($dir);
        require_once __DIR__.'/StatusTests.php';
        statusTests($dir);
        require_once __DIR__.'/CmsImportTests.php';
        cmsImportTests($dir);
        require_once __DIR__.'/ThemeBackupTests.php';
        themeBackupTests($dir);
        require_once __DIR__.'/PrivacyExportTests.php';
        privacyExportTests($dir);
        require_once __DIR__.'/PrivacyErasureTests.php';
        privacyErasureTests($dir);
        require_once __DIR__.'/ParticipationTests.php';
        participationTests($dir);
        require_once __DIR__.'/ModuleAccessTests.php';
        moduleAccessTests($dir);
        require_once __DIR__.'/ModerationTests.php';
        moderationTests($dir);
        require_once __DIR__.'/AssuranceTests.php';
        assuranceTests($dir);
        require_once __DIR__.'/BlocksTests.php';
        blocksTests($dir);
        require_once __DIR__.'/PageLayoutTests.php';
        pageLayoutTests($dir);
        require_once __DIR__.'/DownloadTrendsTests.php';
        downloadTrendsTests($dir);
        require_once __DIR__.'/DownloadHistoryTests.php';
        downloadHistoryTests($dir);
        require_once __DIR__.'/StripeCheckoutTests.php';
        stripeCheckoutTests($dir);
        require_once __DIR__.'/StripeBillingTests.php';
        stripeBillingTests($dir);
        require_once __DIR__.'/StripeBillingEventTests.php';
        stripeBillingEventTests($dir);
        require_once __DIR__.'/CommerceImportTests.php';
        commerceImportTests($dir);
        require_once __DIR__.'/CommerceHistoryTests.php';
        commerceHistoryTests($dir);
        require_once __DIR__.'/PayPalTests.php';
        payPalTests($dir);
        require_once __DIR__.'/BlockHtmlTests.php';
        blockHtmlTests($dir);
        require_once __DIR__.'/HomepageTests.php';
        homepageTests($dir);
        require_once __DIR__.'/DonationTests.php';
        donationTests($dir);
        require_once __DIR__.'/SubscriptionTests.php';
        subscriptionTests($dir);
        require_once __DIR__.'/RawBlockTests.php';
        rawBlockTests($dir);
        require_once __DIR__.'/ProfileIdentityTests.php';
        profileIdentityTests($dir);
        require_once __DIR__.'/TimedBanTests.php';
        timedBanTests($dir);
        require_once __DIR__.'/SeoTests.php';
        seoTests($dir);
        require_once __DIR__.'/StructuredSeoTests.php';
        structuredSeoTests($dir);
        require_once __DIR__.'/PerformanceIndexTests.php';
        performanceIndexTests($dir);
        require_once __DIR__.'/CrawlerPolicyTests.php';
        crawlerPolicyTests();
        require_once __DIR__.'/SessionPolicyTests.php';
        sessionPolicyTests();
        require_once __DIR__.'/DeleteReplyTests.php';
        deleteReplyTests($dir);
        require_once __DIR__.'/EmbedTests.php';
        embedTests($dir);
        require_once __DIR__.'/PostImagesTests.php';
        postImagesTests($dir);
        require_once __DIR__.'/SiteControlsTests.php';
        siteControlsTests($dir);
        require_once __DIR__.'/RssImportTests.php';
        rssImportTests($dir);
        require_once __DIR__.'/RssSchedulesTests.php';
        rssSchedulesTests($dir);
        require_once __DIR__.'/DownloadFollowsTests.php';
        downloadFollowsTests($dir);
        require_once __DIR__.'/GroupLimitsTests.php';
        groupLimitsTests($dir);
        require_once __DIR__.'/GroupLimitImportTests.php';
        groupLimitImportTests($dir);
        require_once __DIR__.'/GroupLimitBackfillTests.php';
        groupLimitBackfillTests($dir);
        require_once __DIR__.'/GroupQuotaTests.php';
        groupQuotaTests($dir);
        require_once __DIR__.'/PermissionAnalyzerTests.php';
        permissionAnalyzerTests($dir);
        require_once __DIR__.'/ForumPermissionsTests.php';
        forumPermissionsTests($dir);
        require_once __DIR__.'/AttachmentRightsTests.php';
        attachmentRightsTests($dir);
        require_once __DIR__.'/AdminSearchTests.php';
        adminSearchTests($dir);
        require_once __DIR__.'/PromotionsTests.php';
        promotionsTests($dir);
        require_once __DIR__.'/SimilarTopicsTests.php';
        similarTopicsTests($dir);
        require_once __DIR__.'/UploadChunksTests.php';
        uploadChunksTests($dir);
        require_once __DIR__.'/ImportUploadTests.php';
        importUploadTests($dir);
        require_once __DIR__.'/ImportArchiveTests.php';
        importArchiveTests($dir);
        require_once __DIR__.'/ImportJobsTests.php';
        importJobsTests($dir);
        require_once __DIR__.'/AddonFieldsTests.php';
        addonFieldsTests($dir);
        require_once __DIR__.'/AddonSearchTests.php';
        addonSearchTests($dir);
        require_once __DIR__.'/ReaderAddonsTests.php';
        readerAddonsTests($dir);
        require_once __DIR__.'/CampaignProgressTests.php';
        campaignProgressTests($dir);
        require_once __DIR__.'/SponsorRotationTests.php';
        sponsorRotationTests($dir);
        require_once __DIR__.'/SearchWindowTests.php';
        searchWindowTests($dir);
        require_once __DIR__.'/MemberFlagsTests.php';
        memberFlagsTests($dir);
        require_once __DIR__.'/MemberRemindersTests.php';
        memberRemindersTests($dir);
        require_once __DIR__.'/NotificationControlTests.php';
        notificationControlTests($dir);
        require_once __DIR__.'/GroupAccessTests.php';
        groupAccessTests($dir);
        require_once __DIR__.'/AccountLifecycleTests.php';
        accountLifecycleTests($dir);
        require_once __DIR__.'/PostValidationTests.php';
        postValidationTests($dir);
        require_once __DIR__.'/GroupWorkflowTests.php';
        groupWorkflowTests($dir);
        require_once __DIR__.'/SiteCacheTests.php';
        siteCacheTests($dir);
        require_once __DIR__.'/AdminNoticesTests.php';
        adminNoticesTests($dir);
        require_once __DIR__.'/PhpSafetyTests.php';
        phpSafetyTests($dir);
        require_once __DIR__.'/SearchFloodTests.php';
        searchFloodTests($dir);
        require_once __DIR__.'/LanguageTests.php';
        languageTests($dir);
        require_once __DIR__.'/ActiveUsersTests.php';
        activeUsersTests($dir);
        require_once __DIR__.'/NotificationMailTests.php';
        notificationMailTests($dir);
        require_once __DIR__.'/UpgradeReleaseTests.php';
        upgradeReleaseTests($dir);
        require_once __DIR__.'/UpgradeAdminTests.php';
        upgradeAdminTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {
        $db=null;
        if (is_file($dir.'/server.log') && preg_match('/^.*(?:PHP (?:Warning|Fatal|Deprecated|Notice)|CommunityEx: ).*$/m',file_get_contents($dir.'/server.log'),$error)) echo substr($error[0],0,220);
        clearTestDir($dir);
    }
}
