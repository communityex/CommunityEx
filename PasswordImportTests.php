<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/PasswordImport.php';

// End-to-end tests use disposable installations and local HTTP only.
function passwordImportTests(string $dir,bool $web=true): void {
    global $db;
    $prior=$db??null;
    $restore=[];
    foreach (['CX_DATA','CX_PASSWORD','CX_PASSWORD_IMPORT_KEY','CX_SECURITY_PROFILE','CX_ACTIVATION_REVIEW_GROUPS','CX_HTTPS'] as $key) {
        $restore[$key]=getenv($key);
        putenv($key);
    }
    try {
        putenv('CX_PASSWORD='.bin2hex(random_bytes(18)));
        $password=bin2hex(random_bytes(14));
        $bcrypt=password_hash($password,PASSWORD_BCRYPT,['cost'=>10]);
        $smf=password_hash('readeralias'.$password,PASSWORD_BCRYPT,['cost'=>10]);
        $argon=password_hash($password,PASSWORD_ARGON2ID);
        $mybbSalt='P7k9Z2mx';
        $mybb=md5(md5($mybbSalt).md5($password));
        $xf='0x'.bin2hex('a:1:{s:4:"hash";s:60:"'.$bcrypt.'";}');
        $samples=[
            'phpbb'=><<<SQL
INSERT INTO old_groups (group_id,group_name) VALUES (2,'Registered');
INSERT INTO old_users (user_id,username,user_email,user_regdate,user_type,group_id,user_password,user_sig) VALUES
(19,'Reader','reader@example.test',101,0,2,'$argon','Private draft'),(23,'Later','later@example.test',104,0,2,'$bcrypt',''),
(24,'Another','dupe@example.test',101,0,2,'$bcrypt',''),(25,'Repeated','DUPE@example.test',101,0,2,'$bcrypt',''),
(26,'Pending','new@example.test',101,0,2,'incompatible','');
INSERT INTO old_forums (forum_id,parent_id,forum_name,forum_type,forum_status) VALUES (4,0,'First forum',1,0);
INSERT INTO old_topics (topic_id,forum_id,topic_title,topic_poster,topic_time,topic_status,topic_visibility) VALUES (6,4,'Test',19,106,0,1);
INSERT INTO old_posts (post_id,topic_id,poster_id,post_time,post_text,post_visibility) VALUES (8,6,19,106,'Text',1);
SQL,
            'xenforo'=><<<SQL
INSERT INTO old_user_group (user_group_id,title) VALUES (2,'Registered');
INSERT INTO old_user (user_id,username,email,user_group_id,register_date,user_state,is_banned) VALUES (19,'Reader','reader@example.test',2,101,'valid',0);
INSERT INTO old_user_profile (user_id,signature) VALUES (19,'Private draft');
INSERT INTO old_forum_watch (node_id,user_id) VALUES (4,19),(4,19),(999,19),(4,777);
INSERT INTO old_bookmark_item (user_id,content_type,content_id,message) VALUES
(19,'post',8,'excluded notes'),(19,'post',8,'duplicate'),(19,'conversation',8,'private'),(99,'post',8,'missing');
INSERT INTO old_user_authenticate (user_id,scheme_class,data) VALUES (19,'XF:Core',$xf);
INSERT INTO old_node (node_id,parent_node_id,title,node_type_id) VALUES (4,0,'First forum','Forum');
INSERT INTO old_thread (thread_id,node_id,title,user_id,post_date,discussion_open,discussion_state) VALUES (6,4,'Test',19,106,1,'visible');
INSERT INTO old_post (post_id,thread_id,user_id,post_date,message,message_state) VALUES (8,6,19,106,'Text','visible');
SQL,
            'mybb'=><<<SQL
INSERT INTO old_usergroups (gid,title) VALUES (2,'Registered');
INSERT INTO old_users (uid,username,email,usergroup,regdate,password,salt,signature) VALUES (19,'Reader','reader@example.test',2,101,'$mybb','$mybbSalt','Private draft');
INSERT INTO old_forums (fid,pid,name,type,active,open) VALUES (4,0,'First forum','f',1,1);
INSERT INTO old_threads (tid,fid,subject,uid,dateline,visible) VALUES (6,4,'Test',19,106,1);
INSERT INTO old_posts (pid,tid,uid,dateline,message,visible) VALUES (8,6,19,106,'Text',1);
SQL,
            'smf'=><<<SQL
INSERT INTO old_membergroups (id_group,group_name) VALUES (7,'Registered');
INSERT INTO old_members (id_member,member_name,real_name,email_address,date_registered,id_group,is_activated,passwd,password_salt,signature,last_login) VALUES (19,'ReaderAlias','Reader','reader@example.test',101,0,1,'$smf','test-cookie-salt','Private draft',988);
INSERT INTO old_categories (id_cat,name) VALUES (2,'Home');
INSERT INTO old_boards (id_board,id_cat,id_parent,name) VALUES (4,2,0,'First forum');
INSERT INTO old_topics (id_topic,id_board,id_first_msg,approved) VALUES (6,4,8,1);
INSERT INTO old_messages (id_msg,id_topic,id_member,poster_time,subject,body,approved) VALUES (8,6,19,106,'Test','Text',1);
SQL
        ];
        foreach ([4,5] as $version) {
            // Model both positional 4.7 backups and explicit-column 5.x dumps.
            $sql=str_replace("'$version.0'",$version===4?"'4.7.19'":"'5.1.2'",sqlFixture($version,'old_'));
            $q=chr(96);
            foreach (['members_pass_hash'=>['temp_ban','restrict_post','last_login','failed_logins','mfa_details'],
                'file_submitted'=>['file_downloads','file_views']] as $after=>$fields) {
                $col=$q.$after.$q;
                $more=$q.implode($q.','.$q,$fields).$q;
                $sql=str_replace([$col.' TEXT',$col.') VALUES'],
                    [$col.' TEXT,'.str_replace(',',' TEXT,',$more).' TEXT',$col.','.$more.') VALUES'],$sql);
            }
            $samples['invision'.$version]=str_replace(
                ["'DO-NOT-MIGRATE'",'1440000000,NULL)',"1,'Archive',1,1,12,1460000000)"],
                ["'$bcrypt',0,0,1654321000,'[]','{}'",'1440000000,NULL,0,0,0,NULL,NULL)',"1,'Archive',1,1,12,1460000000,301,804)"],$sql);
        }
        foreach ($samples as $family=>$sql) {
            $invision=str_starts_with($family,'invision');

            $base="$dir/login-$family";
            mkdir($base,0700);
            putenv('CX_DATA='.$base.'/site');
            putenv('CX_PASSWORD_IMPORT_KEY');
            child(['install','owner@example.test','Owner','Practice']);
            $db=connect();
            $input="$base/source.sql";
            $list="$base/reviewed.txt";
            $snapshot="$base/snapshot";
            file_put_contents($input,in_array($family,['phpbb','invision4'],true)?gzencode($sql):$sql);
            file_put_contents($list,$invision?"12\n":"19\n");
            if ($invision) (new Backup())->convert('auto',$input,$snapshot,'old_');
            else (new OtherForums($family,'old_'))->convert($input,$snapshot);
            $manifest=json_decode(file_get_contents("$snapshot/manifest.json"),true,64,JSON_THROW_ON_ERROR);
            check($manifest['prefix']==='old_' && $manifest['inputSha256']===hash('sha256',$sql),"$family bound manifest");
            $migrator=new Migrator();
            $migrator->run($snapshot);
            check(!value('SELECT count(*) FROM import_password_sources'),"$family preview rolls back identity");
            $migrator->run($snapshot,false);
            if ($invision) {
                check($family==='invision'.$manifest['version'] && value('SELECT last_login FROM users WHERE id=2')===1654321000,
                    "$family version and sign-in date");
                check(one('SELECT views,hits FROM downloads')===['views'=>804,'hits'=>301],"$family separate view and download counters");
                rejects(fn()=>PasswordImport::run($family==='invision4'?'invision5':'invision4',$input,$list),'matching Invision');
            } else {
                $original=json_decode(value("SELECT original FROM legacy WHERE kind='members' AND local_id=2"),true);
                check(($original['profile']['signature']??'')==='Private draft',"$family preserves a private signature draft");
                check(value('SELECT last_login FROM users WHERE id=2')===($family==='smf'?988:0),"$family distinguishes sign-in from last visit");
            }
            if ($family==='xenforo') {
                check(value('SELECT COUNT(*) FROM board_follows WHERE user=2')===1 && value('SELECT COUNT(*) FROM bookmarks WHERE user=2')===1,
                    'XenForo watches and bookmarks mapped once per topic');
                check(!str_contains(file_get_contents("$snapshot/bookmarks.jsonl"),'excluded notes'),'No private bookmark notes');
            }
            $content=file_get_contents("$snapshot/members.jsonl").file_get_contents("$snapshot/manifest.json")
                .json_encode(rows('SELECT * FROM legacy'),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
            foreach ([$bcrypt,$smf,$argon,$password,$mybb,$mybbSalt] as $secret) check(!str_contains($content,$secret),"$family snapshots exclude credentials");
            $run=static fn(bool $apply=false)=>PasswordImport::run($family,$input,$list,$apply);
            check($run()['eligible']===1 && !value('SELECT count(*) FROM import_credentials'),"$family preview without key");
            rejects(fn()=>$run(true),'private migration key');
            putenv('CX_PASSWORD_IMPORT_KEY='.bin2hex(random_bytes(32)));
            if ($family==='phpbb') {
                $saved=file_get_contents($input);
                file_put_contents($input,$sql."\n");
                rejects(fn()=>$run(true),'exact original');
                file_put_contents($input,$saved);
                foreach (["19\n19","19,23","19\n*","019","0","",'-4'] as $invalid) {
                    file_put_contents($list,$invalid);
                    rejects(fn()=>$run(true),'member');
                }
                file_put_contents($list,"19\n9999");
                rejects(fn()=>$run(true),'missing from');
                file_put_contents($list,"24\n25\n26");
                $review=$run(true);
                check($review['staged']===0 && $review['unsupported']===1 && $review['ineligible']===2,'duplicate and unsupported entries excluded');
                file_put_contents($list,"19\n23\n");
                child(['import-passwords',$family,$input,$list]);
                check(!value('SELECT count(*) FROM import_credentials'),'CLI dry run');
                child(['import-passwords',$family,$input,$list,'--apply']);
                check(PasswordImport::revoke(false)===2,'CLI stage and count');
                child(['revoke-import-passwords','--apply']);
                check(!PasswordImport::revoke(false),'CLI rollback');
                file_put_contents($list,"19\n");
            }
            check($run(true)['staged']===1 && $run(true)['staged']===0,"$family applies only once");
            check(value('SELECT password FROM users WHERE id=2')===null && PasswordImport::revoke(false)===1,"$family inactive until login");
            if ($family==='mybb') {
                $subject=one('SELECT * FROM users WHERE id=2');
                check(PasswordBridge::exchange($subject,$mybb)===null && PasswordImport::revoke(false)===1,
                    'MyBB source verifier cannot be used to sign in');
            }
            check(glob(dataDir().'/migration-*.sql')===[],"$family temporary backup removed");
            if (!$web) {
                $subject=one('SELECT * FROM users WHERE id=2');
                check(PasswordBridge::exchange($subject,'unrelated synthetic input')===null && PasswordImport::revoke(false)===1,
                    "$family denied login leaves the grant intact");
                $activated=PasswordBridge::exchange($subject,$password);
                check($activated && password_verify($password,$activated['password']) && PasswordImport::revoke(false)===0,
                    "$family single-use migration to a native login");
            } else withServer($base,static function(string $origin) use($family,$password) {
                $client=new TestClient($origin);
                $client->request('?p=login');
                $email='reader@example.test';
                $client->action('login',['email'=>$email,'password'=>'unrelated synthetic input'],403);
                check(PasswordImport::revoke(false)===1,"$family failed login leaves pending migration");
                $client->request('?p=login');
                $client->action('login',compact('email','password')+['page'=>'invalid page'],422);
                check(PasswordImport::revoke(false)===1,"$family invalid redirect leaves migration intact");
                $client->request('?p=login');
                $cookie=$client->cookie;
                $client->action('login',compact('email','password'));
                check($client->cookie!==$cookie && PasswordImport::revoke(false)===0,"$family session rotated and grant consumed");
                $client->request('?p=admin',null,403);
                $native=value('SELECT password FROM users WHERE id=2');
                check(password_get_info($native)['algoName']==='argon2id' && password_verify($password,$native),"$family new native login");
                $again=new TestClient($origin);
                $again->request('?p=login');
                $again->action('login',compact('email','password'));
            });
            check(!$run(true)['staged'],"$family cannot overwrite native password");
            query('UPDATE imports SET completed=?',[time()-604801]);
            rejects(fn()=>$run(true),'window is closed');
            verifyDatabase();
            $db=null;
        }
        echo "Six SQL password migration and first sign-in checks passed.\n";
    } finally {
        $db=$prior;
        foreach ($restore as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}
