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

function adminImportTests(string $dir): void {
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
        'invision5'=>sqlFixture(5,'')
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
            check(str_contains($html,'server timeouts') && str_contains($html,'no file size or record count cap'),'host limits explained');
            check(str_contains($html,'value="import-preview"') && !str_contains($html,'value="import-apply"') && !str_contains($html,$root),'no absolute paths or apply before preview');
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
            $plain=$prepare();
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
            check($apply()==='?p=migration' && !AdminImport::preview(),"$platform approval consumed");
            check(value('SELECT digest FROM imports')===$s['digest'] && value('SELECT count(*) FROM audit')===1,"$platform installed exact reviewed snapshot");
            check(value('SELECT count(*) FROM posts')===$s['rows']['posts'] && !accessible(null),"$platform private import");
            check(!value('SELECT count(*) FROM users WHERE id>1 AND (listed=1 OR password IS NOT NULL OR role<>\'member\')'),"$platform no login or staff grants");
            check(hash_file('sha256',$inbox.'/'.$s['name'])===$s['source'] && !glob($root.'/.import-*'),"$platform source intact and temporary files removed");
            check(str_contains(adminImportPageHtml(),'Review imported content') && !str_contains(adminImportPageHtml(),'backup.sql'),"$platform completed target hides inbox");
            rejects($apply,'empty installation');
            verifyDatabase();
            $db=null;
        }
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
