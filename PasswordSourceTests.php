<?php
declare(strict_types=1);
require_once __DIR__.'/PasswordSource.php';

// These short-lived synthetic dumps contain no actual accounts or passwords.
function passwordSourceTests(string $dir): void {
    $bcrypt=password_hash(bin2hex(random_bytes(32)),PASSWORD_BCRYPT,['cost'=>10]);
    $argon=password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID);
    $smf=password_hash('login reader'.bin2hex(random_bytes(16)),PASSWORD_BCRYPT,['cost'=>10]);
    $tokens=[
        '@B@'=>$bcrypt,'@SMF@'=>$smf,'@A@'=>$argon,
        '@XF@'=>'0x'.bin2hex('a:1:{s:4:"hash";s:'.strlen($bcrypt).':"'.$bcrypt.'";}'),
        '@JSON@'=>'0x'.bin2hex(json_encode(['hash'=>$argon],JSON_THROW_ON_ERROR)),
    ];
    $cases=[
        'phpbb'=>[null,<<<'SQL'
INSERT INTO phpbb_user_group (user_id,group_id,user_pending,group_leader) VALUES (9,8,0,0),(10,2,0,1);
INSERT INTO phpbb_users (user_id,user_email,user_type,group_id,user_password,user_pass_convert,user_mfa) VALUES
 (1,'guest@example.test',0,2,'@B@',0,0),
 (3,'argon@example.test',0,2,'@A@',0,0),
 (4,'founder@example.test',3,2,'@B@',0,0),
 (5,'inactive@example.test',1,2,'@B@',0,0),
 (6,'admin@example.test',0,5,'@B@',0,0),
 (7,'reader@example.test',0,2,'unsupported-marker',0,0),
 (8,'pending@example.test',0,2,'@B@',1,0),
 (9,'team@example.test',0,2,'@B@',0,0),
 (10,'leader@example.test',0,2,'@B@',0,0),
 (11,'mfa@example.test',0,2,'@B@',0,1),
 (12,'blocked@example.test',0,2,'@B@',0,0),
 (13,'suspended@example.test',0,2,'@B@',0,0),
 (14,'acl@example.test',0,2,'@B@',0,0),
 (15,'not-an-address',0,2,'@A@',0,0),
 (16,'wrapped@example.test',0,2,'$wrapped$@B@',0,0),
 (17,'wrapped-again@example.test',0,2,'@B@.legacy',0,0);
INSERT INTO phpbb_users (user_id,user_email,user_type,group_id,user_password,user_form_salt,external_salt) VALUES
 (2,' Reader@EXAMPLE.test ',0,2,'@B@','form-token',''),
 (18,'extra@example.test',0,2,'@B@','form-token','separate');
INSERT INTO phpbb_groups (group_id,group_name) VALUES (8,'Staff');
INSERT INTO phpbb_banlist (ban_userid,ban_email) VALUES (12,''),(0,'SUSPENDED@example.test');
INSERT INTO phpbb_acl_users (user_id) VALUES (14);
SQL,18],
        'smf'=>['old_',<<<'SQL'
INSERT INTO old_members (id_member,member_name,real_name,email_address,id_group,is_activated,additional_groups,passwd,tfa_secret,password_salt) VALUES
 (2,'LoGiN Reader','Public Alias',' Reader@EXAMPLE.test ',0,1,'','@SMF@','','cookie-only'),
 (3,'login3','Name 3','argon@example.test',4,1,'','@A@','',''),
 (4,'login4','Name 4','inactive@example.test',0,0,'','@A@','',''),
 (5,'login5','Name 5','admin@example.test',1,1,'','@B@','',''),
 (6,'login6','Name 6','mfa@example.test',0,1,'','@B@','mfa-marker',''),
 (7,'login7','Name 7','reader@example.test',0,1,'','unsupported-marker','',''),
 (8,'login8','Name 8','other@example.test',0,1,'1','@B@','',''),
 (9,'login9','Name 9','banned@example.test',4,1,'','@B@','',''),
 (10,'login10','Name 10','moderator@example.test',0,1,'','@B@','',''),
 (11,'login11','Name 11','group@example.test',0,1,'5','@B@','',''),
 (12,'login12','Name 12','legacy@example.test',0,1,'','unsupported-marker','','cookie-only'),
 (13,'login13','Name 13','privilege@example.test',6,1,'','@B@','',''),
 (14,'Jürgen','Alias','case@example.test',0,1,'','@B@','','cookie'),
 (15,'','Alias','blank@example.test',0,1,'','@B@','',''),
 (16,'   ','Alias','whitespace@example.test',0,1,'','@B@','','');
INSERT INTO old_members (id_member,member_name,email_address,id_group,is_activated,passwd,external_salt)
 VALUES (17,'Login','salted@example.test',0,1,'@B@','unknown');
INSERT INTO old_members (id_member,email_address,id_group,is_activated,passwd)
 VALUES (18,'missing@example.test',0,1,'@B@');
INSERT INTO old_members (id_member,member_name,email_address,id_group,is_activated,passwd)
 VALUES (19,'@LONG@','long@example.test',0,1,'@B@');
INSERT INTO old_ban_items (id_member) VALUES (9);
INSERT INTO old_moderators (id_member) VALUES (10);
INSERT INTO old_moderator_groups (id_group) VALUES (5);
INSERT INTO old_permissions (id_group,permission,add_deny) VALUES (6,'admin_forum',1);
SQL,18],
        'mybb'=>['',<<<'SQL'
INSERT INTO users (uid,email,usergroup,additionalgroups,password,salt,is_locked) VALUES
 (2,' Reader@EXAMPLE.test ',2,'','@B@','',0),
 (3,'argon@example.test',2,'','@A@','',0),
 (4,'pending@example.test',2,'','@B@','',0),
 (5,'admin@example.test',4,'','@B@','',0),
 (6,'banned@example.test',2,'','@B@','',0),
 (7,'reader@example.test',2,'','unsupported-marker','',0),
 (8,'locked@example.test',2,'','@B@','',1),
 (9,'salted@example.test',2,'','@B@','extra',0),
 (10,'staff@example.test',2,'8','@B@','',0),
 (11,'mod@example.test',2,'','@B@','',0),
 (12,'suspended@example.test',9,'','@B@','',0),
 (13,'activate@example.test',5,'','@B@','',0);
INSERT INTO awaitingactivation (uid,type) VALUES (4,'r');
INSERT INTO banned (uid) VALUES (6);
INSERT INTO usergroups (gid,isbannedgroup,cancp) VALUES (8,0,1),(9,1,0);
INSERT INTO moderators (id,isgroup) VALUES (11,0);
INSERT INTO users (uid,email,usergroup,additionalgroups,password,salt,is_locked) VALUES
 (14,'acp@example.test',2,'12','@B@','',0);
INSERT INTO adminoptions (uid) VALUES (0),(-4),(-12);
SQL,13],
        'xenforo'=>[null,<<<'SQL'
INSERT INTO xf_user_authenticate (user_id,scheme_class,data) VALUES
 (2,'XF:Core',@XF@),(3,'XenForo_Authentication_Core',@JSON@),
 (4,'XF:Core','@B@'),(5,'XF:Core','@B@'),(6,'XF:Core','@B@'),
 (7,'Custom',@XF@),(8,'XF:Core','@B@'),(9,'XF:Core','@B@'),
 (10,'XF:Core','a:1:{s:4:"hash";s:8:"@B@";}'),
 (11,'XF:Core','{"hash":"@B@","other":"unsupported-marker"}'),
 (12,'XF:Core','@B@'),(13,'XF:Core','@A@'),
 (14,'XF:Core','@B@'),(15,'XF:Core','@B@'),(16,'XF:Core','@B@');
INSERT INTO xf_user (user_id,email,user_state,user_group_id,is_banned,is_staff,security_lock) VALUES
 (2,' Reader@EXAMPLE.test ','valid',2,0,0,''),
 (3,'argon@example.test','valid',2,0,0,''),
 (4,'pending@example.test','email_confirm',2,0,0,''),
 (5,'staff@example.test','valid',2,0,1,''),
 (6,'banned@example.test','valid',2,1,0,''),
 (7,'reader@example.test','valid',2,0,0,''),
 (8,'locked@example.test','valid',2,0,0,'reset'),
 (9,'tfa@example.test','valid',2,0,0,''),
 (10,'bad-size@example.test','valid',2,0,0,''),
 (11,'extra@example.test','valid',2,0,0,''),
 (12,'external@example.test','valid',2,0,0,''),
 (13,'admin@example.test','valid',2,0,0,''),
 (14,'mod@example.test','valid',2,0,0,''),
 (15,'ban@example.test','valid',2,0,0,''),
 (16,'direct@example.test','valid',2,0,0,''),
 (17,'absent@example.test','valid',2,0,0,'');
INSERT INTO xf_user_tfa (user_id) VALUES (9);
INSERT INTO xf_user_external_auth (user_id) VALUES (12);
INSERT INTO xf_admin (user_id) VALUES (13);
INSERT INTO xf_moderator (user_id) VALUES (14);
INSERT INTO xf_user_ban (user_id) VALUES (15);
SQL,16],
    ];
    $file=$dir.'/password-source-'.bin2hex(random_bytes(8)).'.sql';
    try {
        foreach ($cases as $family=>[$prefix,$sql,$count]) {
            $body=strtr($sql,$tokens+['@LONG@'=>str_repeat('x',57)]);
            $data=$family==='smf'?gzencode($body):$body;
            file_put_contents($file,$data);
            ob_start();
            try {$rows=iterator_to_array(PasswordSource::read($family,$file,$prefix));}
            finally {$output=ob_get_clean();}
            check($output==='' && file_get_contents($file)===$data,"$family private read-only pass");
            check(count($rows)===$count,"$family every account included");
            check($rows[2]['email']==='reader@example.test' && $rows[7]['email']===$rows[2]['email'],
                "$family unsupported address retained for duplicate detection");
            foreach ($rows as $id=>$r) {
                $expected=match(true) {
                    $family==='smf'=>$id===2?$smf:null,
                    $id===2 || ($family==='xenforo' && $id===16)=>$bcrypt,
                    $id===3=>$argon,
                    default=>null,
                };
                $login=$family==='smf' && $id===2?'login reader':'';
                check(is_int($id) && array_keys($r)===['email','hash','prefix'] &&
                    $r['hash']===$expected && $r['prefix']===$login,"$family eligibility $id");
            }
            foreach ([[2=>true,3=>false,4=>true],[2=>1,3=>true],[]] as $approved) {
                $subset=iterator_to_array(PasswordSource::read($family,$file,$prefix,$approved));
                check(array_keys($subset)===array_keys($rows),"$family allowlist retains all source IDs");
                foreach ($rows as $id=>$r) {
                    $expected=($approved[$id]??false)===true?$r:['email'=>$r['email'],'hash'=>null,'prefix'=>''];
                    check($subset[$id]===$expected,"$family credential allowlist $id");
                }
            }
        }
        $stock=bin2hex(random_bytes(16));
        $salt='gH6xQ3n0';
        $legacy=<<<SQL
INSERT INTO mybb_users (uid,email,usergroup,password,salt,loginattempts,password_scheme,external_salt) VALUES
 (2,'active@example.test',2,'$stock','$salt',0,'',''),
 (3,'no-salt@example.test',2,'$stock','',0,'',''),
 (4,'bad-salt@example.test',2,'$stock','not-valid',0,'',''),
 (5,'pending@example.test',2,'$stock','$salt',0,'',''),
 (6,'staff@example.test',4,'$stock','$salt',0,'',''),
 (7,'locked@example.test',2,'$stock','$salt',1,'',''),
 (8,'plugin@example.test',2,'$stock','$salt',0,'custom',''),
 (9,'extra@example.test',2,'$stock','$salt',0,'','extra');
INSERT INTO mybb_awaitingactivation (uid,type) VALUES (5,'r');
SQL;
        file_put_contents($file,$legacy);
        $rows=iterator_to_array(PasswordSource::read('mybb',$file));
        check($rows[2]['hash']===$stock && $rows[2]['mybbSalt']===$salt,'Standard MyBB 1.8 pair identified');
        foreach (range(3,9) as $id) check($rows[$id]['hash']===null && !isset($rows[$id]['mybbSalt']),'Excluded MyBB pair '.$id);
        $subset=iterator_to_array(PasswordSource::read('mybb',$file,null,[3=>true]));
        check($subset[2]['hash']===null && !isset($subset[2]['mybbSalt']),'MyBB approved list protects both fields');
        file_put_contents($file,strtr($cases['phpbb'][1],$tokens).
            "\nINSERT INTO phpbb_banlist (ban_userid,ban_email) VALUES (0,'*@example.test');");
        $rows=iterator_to_array(PasswordSource::read('phpbb',$file));
        check($rows[2]['hash']===null && $rows[3]['hash']===null,'Unresolved email ban prevents staging');
        foreach ([
            "INSERT INTO phpbb_users (user_id,user_email) VALUES (2,'first@example.test'),(2,'second@example.test');",
            "INSERT INTO phpbb_users (user_id,user_email) VALUES ('02','first@example.test');",
            "INSERT INTO phpbb_users (user_id,user_id) VALUES (2,2);",
            "INSERT INTO phpbb_users (user_id,user_email) VALUES (2,'first@example.test'),",
        ] as $sql) {
            file_put_contents($file,$sql);
            rejects(fn()=>PasswordSource::read('phpbb',$file)->current(),'Invalid password source');
            rejects(fn()=>PasswordSource::read('phpbb',$file,null,[])->current(),'Invalid password source');
        }
        file_put_contents($file,strtr($cases['xenforo'][1],$tokens).
            "\nINSERT INTO xf_user_authenticate (user_id,scheme_class,data) VALUES (2,'XF:Core','unsupported-marker');");
        rejects(fn()=>PasswordSource::read('xenforo',$file)->current(),'duplicate IDs');
        rejects(fn()=>PasswordSource::read('xenforo',$file,null,[3=>true])->current(),'duplicate IDs');
        // Only the first source account is eligible. Includes late status
        // tables so a grant cannot be issued before the entire dump is read.
        $rows=[];
        foreach (range(10,20) as $id) {
            $group=$id===11?4:($id===19?20:3);
            $ban=(int)($id===12);
            $lock=(int)($id===13);
            $mfa=$id===14?'active':'[]';
            $fail=$id===15?'recent':'{}';
            $salt=$id===20?'legacy':'';
            $rows[]="($id,'user$id@example.test',$group,$ban,$lock,'$mfa','$fail','$salt','$bcrypt')";
        }
        file_put_contents($file,'INSERT INTO core_members (member_id,email,member_group_id,temp_ban,restrict_post,'.
            'mfa_details,failed_logins,members_pass_salt,members_pass_hash) VALUES '.implode(',',$rows).";\n".
            "INSERT INTO core_validating (member_id) VALUES (16);\n".
            "INSERT INTO core_login_links (token_member) VALUES (17);\n".
            "INSERT INTO core_admin_permission_rows (row_id_type,row_id) VALUES ('member',18);\n".
            "INSERT INTO core_moderators (type,id) VALUES ('g',20);");
        $accounts=iterator_to_array(PasswordSource::read('invision',$file));
        check(count($accounts)===11 && array_keys(array_filter($accounts,fn($r)=>$r['hash']!==null))===[10],
            'Invision staff, pending, external, restricted, legacy, MFA and locked logins require recovery');
        rejects(fn()=>PasswordSource::read('unsupported',$file)->current(),'Choose invision');
        rejects(fn()=>PasswordSource::read('mybb',$file,'../')->current(),'prefix');
        rejects(fn()=>PasswordSource::read('mybb',$file)->current(),'No source accounts');
    } finally {
        if (is_file($file)) unlink($file);
    }
}
