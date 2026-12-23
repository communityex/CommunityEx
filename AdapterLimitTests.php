<?php
declare(strict_types=1);

// Tiny synthetic dumps. The groups use high source IDs to catch policies
// accidentally applied to an unrelated local group with the same number.
function adapterLimitTests(string $dir): void {
    global $db;
    $fixtures=[
        'smf'=><<<'SQL'
INSERT INTO smf_membergroups (id_group,group_name,max_messages) VALUES (83,'Readers',30);
INSERT INTO smf_members (id_member,member_name,email_address,id_group,is_activated) VALUES (13,'Reader','reader@example.test',83,1);
INSERT INTO smf_categories (id_cat,name) VALUES (1,'Category');
INSERT INTO smf_boards (id_board,id_cat,id_parent,name) VALUES (8,1,0,'Questions');
INSERT INTO smf_topics (id_topic,id_board,id_first_msg,approved) VALUES (2,8,17,1);
INSERT INTO smf_messages (id_msg,id_topic,id_member,poster_time,subject,body,approved) VALUES (17,2,13,100,'Question','Body',1);
INSERT INTO smf_settings (variable,value) VALUES ('attachmentNumPerPostLimit','3'),('attachmentSizeLimit','740'),('attachmentPostLimit','1900'),('mail_secret','secret-marker');
SQL,
        'mybb'=><<<'SQL'
INSERT INTO mybb_usergroups (gid,title,pmquota,maxpmrecipients,attachquota,maxposts,canpostattachments) VALUES
 (83,'Readers',25,5,2048,9,1),(91,'Artists',0,0,511,3,1),(97,'No cap',0,0,0,0,1),
 (102,'Malformed',10,0,'0.01','-2',1),(114,'Out of range',0,0,1024000001,10001,0);
INSERT INTO mybb_users (uid,username,email,usergroup,additionalgroups) VALUES (13,'Reader','reader@example.test',83,'91');
INSERT INTO mybb_forums (fid,pid,type,name,active,open) VALUES (8,0,'f','Questions',1,1);
INSERT INTO mybb_threads (tid,fid,subject,dateline,visible) VALUES (2,8,'Question',100,1);
INSERT INTO mybb_posts (pid,tid,uid,dateline,message,visible) VALUES (17,2,13,100,'Body',1);
INSERT INTO mybb_settings (name,value) VALUES ('maxattachments','4'),('private_key','secret-marker');
SQL,
        'phpbb'=><<<'SQL'
INSERT INTO phpbb_groups (group_id,group_name,group_message_limit,group_max_recipients) VALUES (83,'Readers',3,5);
INSERT INTO phpbb_users (user_id,username,user_email,user_type,group_id) VALUES (13,'Reader','reader@example.test',0,83);
INSERT INTO phpbb_forums (forum_id,parent_id,forum_name,forum_type,forum_status) VALUES (8,0,'Questions',1,0);
INSERT INTO phpbb_topics (topic_id,forum_id,topic_title,topic_poster,topic_time,topic_status,topic_visibility) VALUES (2,8,'Question',13,100,0,1);
INSERT INTO phpbb_posts (post_id,topic_id,poster_id,post_time,post_text,post_visibility) VALUES (17,2,13,100,'Body',1);
INSERT INTO phpbb_config (config_name,config_value) VALUES ('max_attachments',2),('max_filesize',4096),('attachment_quota',2048),('smtp_password','secret-marker');
SQL,
        'xenforo'=><<<'SQL'
INSERT INTO xf_user_group (user_group_id,title) VALUES (83,'Readers');
INSERT INTO xf_user (user_id,username,email,user_group_id,register_date,user_state) VALUES (13,'Reader','reader@example.test',83,100,'valid');
INSERT INTO xf_node (node_id,parent_node_id,title,node_type_id) VALUES (8,0,'Questions','Forum');
INSERT INTO xf_thread (thread_id,node_id,title,user_id,post_date,discussion_open,discussion_state) VALUES (2,8,'Question',13,100,1,'visible');
INSERT INTO xf_post (post_id,thread_id,user_id,post_date,message,message_state) VALUES (17,2,13,100,'Body','visible');
INSERT INTO xf_option (option_id,option_value) VALUES ('attachmentMaxPerMessage',3),('attachmentMaxFileSize',2048),('providerToken','secret-marker');
SQL
    ];
    $convert=static function(string $family,string $sql,string $name,?string $prefix=null) use ($dir):array {
        $path="$dir/limit-$name";
        file_put_contents($path.'.sql',$sql);
        $manifest=(new OtherForums($family,$prefix))->convert($path.'.sql',$path);
        $groups=array_column(iterator_to_array(readLines($path.'/groups.jsonl')),null,'id');
        foreach (glob($path.'/*.json*') as $file)
            check(!str_contains(file_get_contents($file),'secret-marker'),"$name private options excluded");
        check($manifest['inputSha256']===hash_file('sha256',$path.'.sql'),"$name source unchanged");
        return [$path,$groups];
    };
    foreach ($fixtures as $family=>$sql) {
        [$path,$groups]=$convert($family,$sql,$family);
        $db=connect(true,$path.'.sqlite');
        add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
        $preview=(new Migrator())->run($path);
        check(!value('SELECT count(*) FROM group_limits') && !value('SELECT count(*) FROM teams') &&
            !value("SELECT count(*) FROM settings WHERE name LIKE 'group_attachment_%' OR name LIKE 'group_quota_%'"),"$family quota preview rollback");
        $report=(new Migrator())->run($path,false);
        check($preview['groupLimits']===$report['groupLimits'] && $report['groupLimits']['reviewGroups']>0,"$family quota review parity");
        $team=(int)value("SELECT id FROM teams WHERE name='Readers'");
        $uid=(int)value("SELECT id FROM users WHERE name='Reader'");
        check($team===83 && $uid>0 && (int)value('SELECT team FROM membership WHERE user=? AND main=1',[$uid])===83,
            "$family original group number and membership");
        check(add('teams',['name'=>'New local group'])>max(array_keys($groups)),"$family next group ID stays free");
        $limits=memberGroupLimits($uid);
        $files=decodePostLimits(setting('group_attachment_'.$team,'{}'));
        $quotas=groupQuotasFor($uid);
        check($limits['upload_mib']===null && $limits['downloads']===null && $limits['messages']===null &&
            $limits['conversations']===null,"$family no invented daily quotas");
        check(in_array('unsupported-scope',$groups[83]['limitsReview'],true),"$family scope disclosed");
        switch ($family) {
            case 'mybb':
                check($files['attachment_storage_mib']===2 && $files['attachment_count']===4,'MyBB retained KiB to MiB and count');
                check($quotas===['attachment_storage_kib'=>511],'MyBB secondary group retains exact fractional MiB');
                check($limits['posts']===3 && $groups[83]['limits']['posts']===9 && $report['groupLimits']['fields']['posts']===2,'MyBB strictest daily post allowance');
                check(in_array('rolling-window',$groups[83]['limitsReview'],true),'MyBB moving window disclosed');
                foreach ([97,102,114] as $id)check($groups[$id]['limits']===['attachment_count'=>4],"MyBB invalid or unlimited group $id");
                foreach ([102,114] as $id)check(in_array('invalid-value',$groups[$id]['limitsReview'],true),"MyBB malformed group $id flagged");
                break;
            case 'smf':
                check($files===['attachment_count'=>3] && $quotas['attachment_kib']===740 && $quotas['attachment_total_kib']===1900,'SMF per-file and post totals stay separate');
                break;
            case 'phpbb':
                check(!$files && !$quotas && $report['groupLimits']['groups']===0,'phpBB global and mailbox capacities are review-only');
                break;
            case 'xenforo':
                check($files===['attachment_count'=>3] && in_array('unsupported-unit',$groups[83]['limitsReview'],true),'XenForo count only');
                break;
        }
        check((new Migrator())->run($path,false)===['status'=>'already imported'],"$family quota import repeat");
        $db=null;
    }
    $alternate=str_replace(['smf_',"'740'","'1900'"],['site_',"'2048'","'0'"],$fixtures['smf']);
    [, $rows]=$convert('smf',$alternate,'smf-whole','site_');
    check($rows[83]['limits']===['attachment_count'=>3,'attachment_mib'=>2],'SMF whole MiB and unlimited total');
    $alternate.="\nINSERT INTO site_settings (variable,value) VALUES ('attachmentSizeLimit',1024),('attachmentNumPerPostLimit','secret-marker');";
    [, $rows]=$convert('smf',$alternate,'smf-conflict','site_');
    check(!isset($rows[83]['limits']) && in_array('invalid-value',$rows[83]['limitsReview'],true),'conflicting settings require review');
    [, $rows]=$convert('mybb',str_replace("'maxattachments','4'","'maxattachments','0'",$fixtures['mybb']),'mybb-unlimited');
    check(!isset($rows[97]['limits']),'MyBB unlimited does not disable posting or storage');
    echo "Other forum quota checks passed.\n";
}
