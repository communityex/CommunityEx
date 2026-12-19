<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/PasswordImport.php';

// End-to-end tests use disposable installations and local HTTP only.
function passwordImportTests(string $dir): void {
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
        $xf='0x'.bin2hex('a:1:{s:4:"hash";s:60:"'.$bcrypt.'";}');
        $samples=[
            'phpbb'=><<<SQL
INSERT INTO old_groups (group_id,group_name) VALUES (2,'Registered');
INSERT INTO old_users (user_id,username,user_email,user_regdate,user_type,group_id,user_password) VALUES
(19,'Reader','reader@example.test',101,0,2,'$argon'),(23,'Later','later@example.test',104,0,2,'$bcrypt'),
(24,'Another','dupe@example.test',101,0,2,'$bcrypt'),(25,'Repeated','DUPE@example.test',101,0,2,'$bcrypt'),
(26,'Pending','new@example.test',101,0,2,'incompatible');
INSERT INTO old_forums (forum_id,parent_id,forum_name,forum_type,forum_status) VALUES (4,0,'First forum',1,0);
INSERT INTO old_topics (topic_id,forum_id,topic_title,topic_poster,topic_time,topic_status,topic_visibility) VALUES (6,4,'Test',19,106,0,1);
INSERT INTO old_posts (post_id,topic_id,poster_id,post_time,post_text,post_visibility) VALUES (8,6,19,106,'Text',1);
SQL,
            'xenforo'=><<<SQL
INSERT INTO old_user_group (user_group_id,title) VALUES (2,'Registered');
INSERT INTO old_user (user_id,username,email,user_group_id,register_date,user_state,is_banned) VALUES (19,'Reader','reader@example.test',2,101,'valid',0);
INSERT INTO old_user_authenticate (user_id,scheme_class,data) VALUES (19,'XF:Core',$xf);
INSERT INTO old_node (node_id,parent_node_id,title,node_type_id) VALUES (4,0,'First forum','Forum');
INSERT INTO old_thread (thread_id,node_id,title,user_id,post_date,discussion_open,discussion_state) VALUES (6,4,'Test',19,106,1,'visible');
INSERT INTO old_post (post_id,thread_id,user_id,post_date,message,message_state) VALUES (8,6,19,106,'Text','visible');
SQL,
            'mybb'=><<<SQL
INSERT INTO old_usergroups (gid,title) VALUES (2,'Registered');
INSERT INTO old_users (uid,username,email,usergroup,regdate,password,salt) VALUES (19,'Reader','reader@example.test',2,101,'$bcrypt','');
INSERT INTO old_forums (fid,pid,name,type,active,open) VALUES (4,0,'First forum','f',1,1);
INSERT INTO old_threads (tid,fid,subject,uid,dateline,visible) VALUES (6,4,'Test',19,106,1);
INSERT INTO old_posts (pid,tid,uid,dateline,message,visible) VALUES (8,6,19,106,'Text',1);
SQL,
            'smf'=><<<SQL
INSERT INTO old_membergroups (id_group,group_name) VALUES (7,'Registered');
INSERT INTO old_members (id_member,member_name,real_name,email_address,date_registered,id_group,is_activated,passwd,password_salt) VALUES (19,'ReaderAlias','Reader','reader@example.test',101,0,1,'$smf','test-cookie-salt');
INSERT INTO old_categories (id_cat,name) VALUES (2,'Home');
INSERT INTO old_boards (id_board,id_cat,id_parent,name) VALUES (4,2,0,'First forum');
INSERT INTO old_topics (id_topic,id_board,id_first_msg,approved) VALUES (6,4,8,1);
INSERT INTO old_messages (id_msg,id_topic,id_member,poster_time,subject,body,approved) VALUES (8,6,19,106,'Test','Text',1);
SQL
        ];
        foreach ($samples as $family=>$sql) {
            $base="$dir/login-$family";
            mkdir($base,0700);
            putenv('CX_DATA='.$base.'/site');
            putenv('CX_PASSWORD_IMPORT_KEY');
            child(['install','owner@example.test','Owner','Practice']);
            $db=connect();
            $input="$base/source.sql";
            $list="$base/reviewed.txt";
            $snapshot="$base/snapshot";
            file_put_contents($input,$family==='phpbb'?gzencode($sql):$sql);
            file_put_contents($list,"19\n");
            $manifest=(new OtherForums($family,'old_'))->convert($input,$snapshot);
            check($manifest['prefix']==='old_' && $manifest['inputSha256']===hash('sha256',$sql),"$family bound manifest");
            $migrator=new Migrator();
            $migrator->run($snapshot);
            check(!value('SELECT count(*) FROM import_password_sources'),"$family preview rolls back identity");
            $migrator->run($snapshot,false);
            $content=file_get_contents("$snapshot/members.jsonl").file_get_contents("$snapshot/manifest.json")
                .json_encode(rows('SELECT * FROM legacy'),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
            foreach ([$bcrypt,$smf,$argon,$password] as $secret) check(!str_contains($content,$secret),"$family snapshots exclude credentials");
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
            check(glob(dataDir().'/migration-*.sql')===[],"$family temporary backup removed");
            withServer($base,static function(string $origin) use($family,$password) {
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
        echo "Four forum password migration and first sign-in checks passed.\n";
    } finally {
        $db=$prior;
        foreach ($restore as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}
