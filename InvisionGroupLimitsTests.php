<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }

function invisionGroupLimitsTests(string $dir): void {
    global $db;
    $previous=$db??null;
    $data=getenv('CX_DATA');
    $driver=getenv('CX_DB_DRIVER');
    putenv('CX_DB_DRIVER=sqlite');
    putenv('CX_DATA='.$dir);
    try {
        $project=InvisionGroupLimits::project(...);
        check($project([])===[],'older group rows inherit limits');
        $unlimited=['g_attach_max'=>'-1','g_attach_per_post'=>'0','g_pm_perday'=>'-1','g_ppd_limit'=>'0',
            'g_use_pm'=>'1','g_post_new_topics'=>'1','g_reply_own_topics'=>'1','g_reply_other_topics'=>'1',
            'idm_restrictions'=>'{"daily_dl":0,"weekly_dl":"0","monthly_dl":0,"daily_bw":0,"min_posts":0}'];
        check($project($unlimited)===[],'unlimited and absent quotas do not block members');
        $blocked=$project(['g_attach_max'=>0,'g_pm_perday'=>4,'g_use_pm'=>0,'g_post_new_topics'=>0,
            'g_reply_own_topics'=>0,'g_reply_other_topics'=>0,'g_ppd_limit'=>6]);
        check($blocked['limits']===['topics'=>0,'posts'=>0,'messages'=>0,'conversations'=>0,
            'attachment_storage_kib'=>0],'explicit prohibitions override positive quotas');
        check($project(['g_pm_perday'=>0])['limits']===['conversations'=>0],'disabled conversation starts allow replies');
        $partial=$project(['g_reply_own_topics'=>1,'g_reply_other_topics'=>0,'g_ppd_limit'=>5,'g_ppd_unit'=>12]);
        check($partial['limits']===['posts'=>5] && in_array('timed-removal',$partial['limitsReview'],true)
            && in_array('unsupported-scope',$partial['limitsReview'],true),'temporary caps retained with a review flag');
        foreach (['invalid','[]x','[1,2]',str_repeat('0',16385)] as $bad) {
            $result=$project(['idm_restrictions'=>$bad]);
            check($result===['limitsReview'=>['invalid-value']],'unknown restrictions are not interpreted');
        }
        $edge=$project(['g_ppd_limit'=>'x','g_use_pm'=>false,'g_attach_per_post'=>34000,
            'idm_restrictions'=>'{"daily_dl":false,"weekly_dl":99999999,"monthly_dl":1.5,"min_posts":50000000,"daily_bw":-1}']);
        check($edge['limits']===['attachment_total_kib'=>34000,'downloads_weekly'=>10000000,'downloads'=>0]
            && !array_diff(['invalid-value','unsupported-unlimited'],$edge['limitsReview']),
            'retained large group setting, minimum post overflow and unsupported sentinel handling');
        check(postRequestBudget(26*1048576)===25*1048576 && postRequestBudget(80*1048576)===79*1048576
            && postRequestBudget(0)===PHP_INT_MAX,'host request budget follows PHP independently of imported limits');
        $rest=iterator_to_array(apiRows('/core/groups',static fn()=>[['id'=>11,'limits'=>['posts'=>0],'limitsReview'=>['raw']]]));
        check($rest===[['id'=>11,'limitsReview'=>['unsupported-scope']]],'unverified REST settings cannot inject normalized limits');

        foreach ([4,5] as $version) {
            $source="$dir/quota-$version.sql".($version===4?'.gz':'');
            $snapshot="$dir/quota-$version";
            $sql=sqlFixture($version,'synthetic_');
            $fields=['g_ppd_limit','g_ppd_unit','g_pm_perday','g_attach_max','g_attach_per_post','idm_restrictions'];
            $downloads='{"daily_dl":3,"weekly_dl":"11","monthly_dl":25,"daily_bw":"2401","weekly_bw":7001,'.
                '"monthly_bw":9102,"min_posts":"2","limit_sim":2,"extension":"EXCLUDED-EXTENSION-DATA"}';
            $sql=str_replace([
                '`g_name` TEXT','`g_id`,`g_name`',"(7,'Readers')"
            ],[
                "`g_name` TEXT,\n `".implode("` TEXT,\n `",$fields)."` TEXT",
                '`g_id`,`g_name`,`'.implode('`,`',$fields).'`',
                "(7,'Readers',5,2,6,54321,1001,'$downloads'),(8,'Other',0,0,-1,-1,0,'{}')"
            ],$sql);
            file_put_contents($source,$version===4?gzencode($sql):$sql);
            $inventory=(new Backup())->convert((string)$version,$source,$snapshot,'synthetic_');
            $output=file_get_contents("$snapshot/groups.jsonl");
            check(!str_contains($output,'EXCLUDED-EXTENSION-DATA') && !str_contains($output,'idm_restrictions'),
                "Invision $version snapshot excludes raw restrictions");
            check(($inventory['review'][GroupLimitImport::REVIEW['binary-kib']]??0)===1,
                "Invision $version counts unit assumptions once per group");
            $db=connect(true,"$dir/quota-$version.sqlite");
            add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
            $migrator=new Migrator();
            $preview=$migrator->run($snapshot);
            check($preview['groupLimits']['groups']===1 && $preview['groupLimits']['reviewGroups']===1
                && value('SELECT count(*) FROM group_limits')===0 && setting('group_quota_1','')==='',
                "Invision $version dry run rolls back all quotas");
            $saved=$migrator->run($snapshot,false);
            check($saved['groupLimits']===$preview['groupLimits'] && $saved['groupLimits']['fields']['downloads_monthly']===1,
                "Invision $version preview and apply agree");
            $member=(int)value('SELECT id FROM users WHERE email=?',['reader@example.test']);
            $daily=memberGroupLimits($member);
            check($daily['posts']===5 && $daily['downloads']===3 && $daily['conversations']===6 && $daily['messages']===null,
                "Invision $version applies conversation and posting limits to the local member");
            $quotas=groupQuotasFor($member);
            check($quotas==['attachment_storage_kib'=>54321,'attachment_total_kib'=>1001,
                'downloads_weekly'=>11,'downloads_monthly'=>25,'download_day_kib'=>2401,'download_week_kib'=>7001,
                'download_month_kib'=>9102,'download_min_posts'=>2],"Invision $version transfers all supported download and storage quotas");
            $team=(int)value('SELECT team FROM membership WHERE user=?',[$member]);
            check($team===7 && (int)value("SELECT local_id FROM legacy WHERE kind='groups' AND source_id='7'")===7,
                "Invision $version keeps original group IDs for membership and limits");
            check(in_array('Temporary limits kept until manual review',GroupLimitImport::reviewForTeam($team),true)
                && $migrator->run($snapshot,false)['status']==='already imported',
                "Invision $version keeps source caveats and is idempotent");
            $db=null;
        }
    } finally {
        $db=$previous;
        putenv($data===false?'CX_DATA':'CX_DATA='.$data);
        putenv($driver===false?'CX_DB_DRIVER':'CX_DB_DRIVER='.$driver);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-invision-quotas-'.bin2hex(random_bytes(12));
    ensure(mkdir($dir,0700),'Cannot create quota test folder.');
    try {invisionGroupLimitsTests($dir);echo "PASS $checks assertions.\n";}
    finally {clearTestDir($dir);}
}
