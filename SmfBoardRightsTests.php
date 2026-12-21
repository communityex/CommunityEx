<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/SmfBoardRights.php';

function smfBoardRightsTests(string $dir): void {
    global $db,$admin;
    $old=$db??null;$oldData=getenv('CX_DATA');
    $prior=[$admin??false,$_POST,$_SESSION??[],$_SERVER['REQUEST_METHOD']??null];
    $base=$dir.'/smf-rights-'.bin2hex(random_bytes(6));
    ensure(mkdir($base,0700,true),'Create the SMF rights fixture.');
    try {
        $sql=<<<'SQL'
            INSERT INTO old_settings (variable,value) VALUES
                ('smfVersion','2.1.8'),('allow_guestAccess','1'),('permission_enable_deny','1'),('permission_enable_postgroups','0');
            INSERT INTO old_membergroups (id_group,group_name,id_parent,min_posts) VALUES
                (1,'Administrators',-2,-1),(2,'Moderators',-2,-1),(3,'Board moderators',-2,-1),(4,'Post rank',-2,0),(5,'Team',0,-1);
            INSERT INTO old_members (id_member,member_name,real_name,id_group,additional_groups,id_post_group,date_registered,is_activated,email_address) VALUES
                (10,'artist','Artist',0,'',4,104,1,'artist@example.invalid'),
                (11,'staff','Staff',5,'',4,101,1,'staff@example.invalid'),
                (12,'disabled','Disabled',0,'',4,102,0,'hold@example.invalid'),
                (14,'secondary','Secondary',0,'5',4,105,1,'secondary@example.invalid'),
                (15,'multiple','Multiple',5,'2',4,106,1,'multiple@example.invalid'),
                (16,'disabledteam','Disabled team',5,'',4,107,0,'disabledteam@example.invalid'),
                (13,'chief','Chief',1,'',4,103,1,'lead@example.invalid');
            INSERT INTO old_permission_profiles (id_profile) VALUES (1),(2);
            INSERT INTO old_board_permissions (id_profile,id_group,permission,add_deny) VALUES
                (1,0,'post_new',1),(1,0,'post_attachment',1),(1,0,'post_reply_any',1),(1,0,'post_reply_own',1),(1,5,'post_new',0),
                (2,0,'post_attachment',1),(2,0,'post_reply_own',1),(2,0,'post_new',1);
            INSERT INTO old_categories (id_cat,name,cat_order) VALUES (1,'Forum',1);
            INSERT INTO old_boards (id_board,id_parent,id_cat,id_profile,member_groups,deny_member_groups,redirect,name,description,board_order) VALUES
                (1,0,1,1,'-1,0,2,5','','','Open','',1),
                (2,0,1,1,'5','','','Private','',2),
                (3,2,1,1,'-1,0,2,5','','','Nested','',3),
                (4,0,1,1,'-1,0,2,5','5','','Denied','',4),
                (5,0,1,2,'0','','','Restricted replies','',5),
                (6,0,1,9,'-1,0,2,5','','','Missing profile','',6),
                (7,0,1,1,'4','','','Post counts only','',7);
            INSERT INTO old_topics (id_topic,id_board,id_first_msg,approved) VALUES (1,1,1,1);
            INSERT INTO old_messages (id_msg,id_topic,id_member,poster_name,poster_time,subject,body,approved) VALUES
                (1,1,10,'Artist',111,'Topic','Text',1),
                (2,1,10,'Artist',4102444800,'Later','Scheduled',1),
                (3,1,10,'Artist',112,'Review','Pending',0);
            SQL;
        $visibility=<<<'SQL'

            INSERT INTO old_board_permissions_view (id_group,id_board,deny) VALUES
                (-1,1,0),(0,1,0),(2,1,0),(5,1,0),(5,2,0),(-1,3,0),(0,3,0),(2,3,0),(5,3,0),
                (-1,4,0),(0,4,0),(2,4,0),(5,4,1),(0,5,0),(-1,6,0),(0,6,0),(2,6,0),(5,6,0),(4,7,0);
            SQL;
        foreach (['2.1','2.0'] as $version) {
            $path=$base.'/'.$version;
            mkdir($path,0700);
            putenv('CX_DATA='.$path.'/data');
            $file=$path.'/old.sql';
            $content=$version==='2.1'?$sql:str_replace(['2.1.8',',deny_member_groups',",'5','','Denied'",",'','','"],['2.0.19','',",'','Denied'",",'','"],$sql);
            if ($version==='2.1') $content.=$visibility;
            file_put_contents($file,$content);
            $rights=SmfBoardRights::scan($file,'old_');
            $db=connect(true,':memory:');
            add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
            $snap=$path.'/snap';
            (new OtherForums('smf','old_'))->convert($file,$snap);
            $migrate=static fn(bool $apply)=>(new Migrator())->run($snap,!$apply,null,fn()=>$rights->save($apply))['extras'];
            $preview=$migrate(false);
            check($preview['admin']>0 && !value('SELECT count(*) FROM boards') && !setting('source_board_writes'),'SMF rights dry run is atomic');
            $migrate(true);
            $byName=static function(?string $name):array {
                $user=$name?one('SELECT * FROM users WHERE name=?',[$name]):null;
                return array_column(accessible($user),null,'name');
            };
            $guest=$byName(null);$member=$byName('Artist');$staff=$byName('Staff');
            check(isset($guest['Open']) && !$guest['Open']['can_start'] && !$guest['Open']['can_reply'],'guest read only');
            check(!isset($guest['Private']) && !isset($guest['Nested']) && !isset($guest['Missing profile']),'guest respects ancestry and unknown profiles');
            check(isset($member['Open']) && $member['Open']['can_start'] && $member['Open']['can_reply'],'SMF primary zero permissions');
            check(!isset($member['Post counts only']) && !isset($member['Private']),'SMF post ranks do not grant access');
            check($member['Restricted replies']['can_start'] && !$member['Restricted replies']['can_reply'],'own replies do not grant all replies');
            check(isset($staff['Private'],$staff['Nested']) && !$staff['Private']['can_start'] && $staff['Private']['can_reply'],'SMF inheritance and explicit deny');
            foreach (['Secondary','Multiple','Disabled team'] as $name) {
                $restricted=$byName($name);
                check(!isset($restricted['Private']) && !isset($restricted['Nested']),'ambiguous or inactive membership excluded from primary grants');
            }
            check((int)value("SELECT COUNT(*) FROM teams t JOIN membership m ON m.team=t.id WHERE t.name='Verified SMF primary group 5' AND m.main=0")===1,
                'only verified primary member enters the separate access team');
            check(isset($guest['Denied'])===($version==='2.0') && isset($staff['Denied'])===($version==='2.0'),'board deny is not erased by a guest grant');
            check(!$byName('Disabled')['Open']['can_start'] && !isset($byName('Chief')['Private']),'no blocked or unverified staff grants');
            check(!value("SELECT 1 FROM users WHERE id>1 AND role<>'member'"),'no automatic promotion');
            check(value('SELECT COUNT(*) FROM posts WHERE hidden=0')===1,'SMF rights do not publish scheduled or unapproved posts');
            rejects(fn()=>atomic(fn()=>$rights->save(true)),'untouched');
            file_put_contents($file,$content."\n");
            $changed=SmfBoardRights::scan($file,'old_');
            rejects(fn()=>atomic(fn()=>$changed->save(true)),'exact original');
        }
        $input=$base.'/invalid.sql';
        file_put_contents($input,str_replace("'permission_enable_postgroups','0'","'permission_enable_postgroups','1'",$sql));
        rejects(fn()=>SmfBoardRights::scan($input,'old_'),'post-count');
        file_put_contents($input,str_replace('2.0.19','2.1.8',$content));
        rejects(fn()=>SmfBoardRights::scan($input,'old_'),'denied board groups');
        file_put_contents($input,$sql);
        rejects(fn()=>SmfBoardRights::scan($input,'old_'),'board visibility records');
        $sql.=$visibility;

        // A 2.1 upgrade can omit the unchecked post-group setting while
        // keeping visibility rows on boards already open to everyone.
        $global="\nINSERT INTO old_permissions (id_group,permission,add_deny) VALUES (0,'search_posts',1);";
        $missing=str_replace(",('permission_enable_postgroups','0')",'',$sql);
        $upgrade=str_replace(["'4','','','Post counts only'","(4,7,0)"],
            ["'-1,0,4','','','Post counts only'","(-1,7,0),(0,7,0),(4,7,0)"],$missing).$global;
        file_put_contents($input,$upgrade);
        check(SmfBoardRights::scan($input,'old_') instanceof SmfBoardRights,'verified SMF 2.1 default without rank authority');
        foreach ([
            $missing.$global,
            str_replace($global,'',$upgrade),
            str_replace("0,'search_posts',1","4,'search_posts',1",$upgrade),
            str_replace("0,'search_posts',1","99,'search_posts',0",$upgrade),
            str_replace("1,0,'post_new',1","1,4,'post_new',0",$upgrade),
            str_replace("1,0,'post_new',1","1,4,'modify_any',1",$upgrade),
            str_replace("(4,7,0)","(4,7,1)",$upgrade),
            str_replace("'-1,0,4','','','Post counts only'","'-1,0,4','4','','Post counts only'",$upgrade),
            str_replace("(-1,7,0),(0,7,0),(4,7,0)","(-1,7,0),(0,7,0)",$upgrade),
            str_replace("5,'Team',0,-1","5,'Team',4,-1",$upgrade),
            str_replace("4,'Post rank',-2,0","4,'Post rank',5,0",$upgrade),
            str_replace("'Artist',0,'',4","'Artist',4,'',4",$upgrade),
            str_replace("'Artist',0,'',4","'Artist',0,'',99",$upgrade),
            str_replace("'Artist',0,'',4","'Artist',0,'',5",$upgrade),
            str_replace("2.1.8","2.0.19",$upgrade),
            str_replace("'permission_enable_postgroups','0'","'permission_enable_postgroups',''",$sql).$global,
        ] as $unsafe) {
            file_put_contents($input,$unsafe);
            rejects(fn()=>SmfBoardRights::scan($input,'old_'),'post-count');
        }

        // Exercise the same worker code used for uploaded archives. Invision
        // options must never open SMF boards on an auto-detected import.
        require_once __DIR__.'/AdminImportTests.php';
        $site=$base.'/worker';
        ensure(mkdir($site.'/import-inbox',0700,true),'Cannot create SMF worker fixture.');
        putenv('CX_DATA='.$site);
        $db=connect(true);
        add('users',['name'=>'Installer','role'=>'admin','joined'=>1]);
        configure('registration','closed');
        $admin=true;
        $_SERVER['REQUEST_METHOD']='POST';
        $_SESSION=['uid'=>1,'version'=>1,'csrf'=>bin2hex(random_bytes(32))];
        $input=$site.'/import-inbox/rights.sql.gz';
        file_put_contents($input,gzencode($sql));
        $form=['csrf'=>$_SESSION['csrf'],'backup'=>'rights.sql.gz','platform'=>'auto','source_rights'=>'on'];
        $_POST=$form;
        adminImportAction('import-preview');
        $state=AdminImport::preview();
        check($state['platform']==='smf' && empty($state['extras']['rights']) && AdminImport::ready(),'SMF access is opt in');
        $_POST=$form+['smf_board_rights'=>'on'];
        file_put_contents($input,gzencode(str_replace('(-1,1,0)','(-1,1,1)',$sql)));
        adminImportAction('import-preview');
        check(AdminImport::preview()['extras']['rights']['public']===0,'denied SMF 2.1 visibility overrides stale board lists');
        file_put_contents($input,gzencode($sql));
        adminImportAction('import-preview');
        $state=AdminImport::preview();
        $summary=$state['extras']['rights'];
        check($summary['public']===2 && $summary['post']===3 && $summary['reply']===4
            && AdminImport::ready() && !setting('source_board_writes'),'SMF worker estimates only verified access and rolls back');
        $html=adminImportPageHtml();
        check(str_contains($html,'name="smf_board_rights"') && str_contains($html,'Verified SMF groups')
            && !str_contains($html,'artist@example.invalid'),'SMF worker preview contains aggregate permissions only');
        $_POST=['csrf'=>$_SESSION['csrf'],'ticket'=>$state['ticket'],'digest'=>$state['digest'],'confirm'=>'on'];
        file_put_contents($input,gzencode(str_replace('Restricted replies','Different',$sql)));
        rejects(fn()=>adminImportAction('import-apply'),'changed');
        check(AdminImport::ready() && !value('SELECT count(*) FROM grants'),'SMF access refuses a changed backup without side effects');
        file_put_contents($input,gzencode($sql));
        $_POST=$form+['smf_board_rights'=>'on'];
        adminImportAction('import-preview');
        $state=AdminImport::preview();
        $_POST=['csrf'=>$_SESSION['csrf'],'ticket'=>$state['ticket'],'digest'=>$state['digest'],'confirm'=>'on'];
        adminImportAction('import-apply');
        check(count(accessible(null))===2 && $byName('Artist')['Open']['can_start']
            && !isset($byName('Artist')['Private']) && !rows('PRAGMA foreign_key_check'),'SMF worker applies reviewed access atomically');
    } finally {
        $db=$old;
        [$admin,$_POST,$_SESSION,$method]=$prior;
        if ($method===null) unset($_SERVER['REQUEST_METHOD']);
        else $_SERVER['REQUEST_METHOD']=$method;
        putenv($oldData===false?'CX_DATA':'CX_DATA='.$oldData);
        clearTestDir($base);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    smfBoardRightsTests(sys_get_temp_dir());
    echo "PASS $checks SMF board access checks.\n";
}
