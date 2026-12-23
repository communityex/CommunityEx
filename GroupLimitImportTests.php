<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

// Exercise the normalized snapshot contract independently of any source
// adapter. No production connection, account or password is required.
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) require_once __DIR__.'/tests.php';
require_once __DIR__.'/AdminImportTests.php';

function quotaSnapshot(string $dir,array $groups,array $members=[]): void {
    ensure(mkdir($dir,0700),'Cannot create test snapshot.');
    $manifest=['format'=>1,'source'=>'mysql-backup','version'=>5,'files'=>[]];
    foreach ([
        'groups'=>$groups,'members'=>$members,
        'forums'=>[['id'=>30,'name'=>'Community']],
        'topics'=>[['id'=>50,'title'=>'Workshop','forum'=>30,'date'=>10]],
        'posts'=>[['id'=>60,'topic'=>50,'content'=>'Workshop materials','date'=>10]],
        'collections'=>[['id'=>40,'name'=>'Manuals']],
        'downloads'=>[
            ['id'=>70,'collection'=>40,'title'=>'First','content'=>'Guide','created'=>5,'updated'=>10],
            ['id'=>71,'collection'=>40,'title'=>'Second','content'=>'Guide','created'=>5,'updated'=>10]
        ]
    ] as $name=>$rows) $manifest['files'][$name]=snapshotFile($dir,$name,$rows);
    file_put_contents($dir.'/manifest.json',json_encode($manifest,JSON_THROW_ON_ERROR));
}

function quotaImportConsole(array $arguments,int $expected=0): string {
    $process=proc_open([PHP_BINARY,__DIR__.'/console.php','import',...$arguments],
        [1=>['pipe','w'],2=>['redirect',1]],$pipes,__DIR__,null,['bypass_shell'=>true]);
    check(is_resource($process),'start isolated CLI import');
    $output=stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    check(proc_close($process)===$expected && !preg_match('/PHP (?:Warning|Notice|Deprecated|Fatal)/',$output),'CLI import exit status');
    return $output;
}

function groupLimitImportTests(string $dir): void {
    global $db,$admin,$me;
    $old=[$db??null,$admin??false,$me??null,$_SESSION??[]];
    $work=$dir.'/group-limit-import-'.bin2hex(random_bytes(9));
    ensure(mkdir($work,0700),'Cannot create private test directory.');
    $env=[];
    foreach (['CX_DATA'=>$work,'CX_LOCAL_ONLY'=>'1','CX_DB_DRIVER'=>'sqlite','CX_HTTPS'=>null,
        'CX_SECURITY_PROFILE'=>'standard','CX_CAPTCHA_MODE'=>'off','CX_AUDIT_KEY'=>null,'CX_CHALLENGE_LOGIN'=>null] as $k=>$v) {
        $env[$k]=getenv($k);
        putenv($v===null?$k:$k.'='.$v);
    }
    try {
        $db=connect(true);
        $password=bin2hex(random_bytes(20));
        $hash=passwordFor($password);
        add('users',['name'=>'Owner','email'=>'owner@example.test','role'=>'admin','password'=>$hash,'joined'=>1]);
        $admin=true;
        $_SESSION=['uid'=>1,'version'=>1,'csrf'=>bin2hex(random_bytes(32))];
        $migrator=new Migrator();
        $max=array_fill_keys(array_keys(GROUP_LIMIT_FIELDS),10000);
        $max['upload_mib']=1000000;
        foreach (POST_ATTACHMENT_FIELDS+GROUP_QUOTA_FIELDS as $key=>$spec) $max[$key]=$spec[1];
        foreach ($max as $key=>$ceiling) {
            foreach ([null,0,1,$ceiling] as $v) {
                [$rules]=GroupLimitImport::normalize(['limits'=>[$key=>$v]]);
                check($rules===($v===null?[]:[$key=>$v]),'preserve valid '.$key);
            }
            foreach ([-1,$ceiling+1,'0','',1.5,true,false,[]] as $bad)
                rejects(fn()=>GroupLimitImport::normalize(['limits'=>[$key=>$bad]]),'integer');
        }
        foreach ([null,false,'',42,['arbitrary'=>2],['unexpected'=>null],[1]] as $bad)
            rejects(fn()=>GroupLimitImport::normalize(['limits'=>$bad]),'invalid limits map');
        foreach ([null,123,'test',['source-field'=>'invalid-value'],['raw provider value'],[1],[[]],array_fill(0,65,'rolling-window')] as $bad)
            rejects(fn()=>GroupLimitImport::normalize(['limitsReview'=>$bad]),'group limit review');
        foreach (array_keys(GroupLimitImport::REVIEW) as $code) {
            [, $reasons]=GroupLimitImport::normalize(['limitsReview'=>[$code,$code]]);
            check($reasons===[$code],'count each review category once per group');
        }

        // Try malformed snapshots after inserting a valid policy. The entire
        // operation must roll back, including JSON settings and native rows.
        $full=['id'=>1,'name'=>'Full policy','limits'=>$max];
        foreach ([
            ['limits'=>['posts'=>-1]],['limits'=>['downloads'=>'0']],['limits'=>['attachment_count'=>21]],
            ['limits'=>['download_day_kib'=>1000000001]],['limits'=>['unknown-input'=>123]],
            ['limitsReview'=>['unknown-input']],['limits'=>['password'=>'unknown-input']]
        ] as $i=>$bad) {
            $where=$work.'/invalid-'.$i;
            quotaSnapshot($where,[$full,['id'=>2,'name'=>'Invalid']+$bad]);
            try {
                $migrator->run($where,false);
                throw new RuntimeException('Expected invalid import refusal.');
            } catch (Problem $e) {
                check($e->getCode()===422 && str_starts_with($e->getMessage(),'groups line 2:') &&
                    !str_contains($e->getMessage(),'unknown-input'),'bounded group error');
            }
            check(!value('SELECT count(*) FROM teams') && !value('SELECT count(*) FROM group_limits') &&
                !value('SELECT count(*) FROM legacy') && !setting('group_attachment_1') &&
                !setting('group_quota_1'),'all quota stores rolled back');
        }
        $groups=[
            ['id'=>1,'name'=>'Workshop authors','limits'=>[
                'posts'=>6,'topics'=>2,'messages'=>3,'downloads'=>4,'upload_mib'=>5,'attachment_count'=>2,
                'attachment_mib'=>3,'attachment_storage_mib'=>4,'attachment_kib'=>16,'attachment_total_kib'=>32,
                'download_min_posts'=>0,'downloads_weekly'=>7,'download_month_kib'=>128
            ],'limitsReview'=>['rolling-window','rolling-window']],
            ['id'=>22,'name'=>'Limited access','limits'=>[
                'posts'=>1,'topics'=>null,'downloads'=>1,'upload_mib'=>1,'messages'=>0,'reports'=>0,
                'attachment_count'=>1,'attachment_mib'=>1,'attachment_kib'=>4,'attachment_total_kib'=>8,
                'attachment_storage_kib'=>10,'downloads_weekly'=>5,'download_month_kib'=>64
            ],'limitsReview'=>['rolling-window','invalid-value']],
            ['id'=>23,'name'=>'Read only','limits'=>['posts'=>0,'downloads'=>0,'upload_mib'=>0]],
            ['id'=>24,'name'=>'Inherit','limits'=>['posts'=>null,'attachment_count'=>null,'download_min_posts'=>null]],
            ['id'=>25,'name'=>'No files','limits'=>['attachment_count'=>0]],
            ['id'=>26,'name'=>'Threshold','limits'=>['download_min_posts'=>1]],
            ['id'=>27,'name'=>'One per week','limits'=>['downloads_weekly'=>1,'downloads_monthly'=>3]],
            ['id'=>28,'name'=>'No explicit limits','limitsReview'=>['unsupported-period']],
            ['id'=>29,'name'=>'Original format']
        ];
        $members=[];
        foreach (['Reader'=>[1,22,22,1],'Restricted'=>[23,1],'Normal'=>[24],'NoFiles'=>[25],'Beginner'=>[26,1],'Weekly'=>[27]] as $name=>$ids) {
            $members[]=['id'=>100+count($members),'name'=>$name,'joined'=>1,'email'=>strtolower($name).'@example.test',
                'primaryGroup'=>['id'=>array_shift($ids)],'secondaryGroups'=>array_map(static fn($id)=>['id'=>$id],$ids)];
        }
        $snapshot=$work.'/snapshot';
        quotaSnapshot($snapshot,$groups,$members);
        $preview=$migrator->run($snapshot);
        $summary=$preview['groupLimits'];
        check($summary['groups']===6 && $summary['reviewGroups']===3 && $summary['fields']['posts']===3 &&
            $summary['fields']['attachment_count']===3 && $summary['fields']['downloads_weekly']===3,
            'summary counts only groups with explicit limits');
        check($preview['review'][GroupLimitImport::REVIEW['rolling-window']]===2 &&
            !str_contains(json_encode($preview),'Workshop authors') && !str_contains(json_encode($preview),'@example.test'),
            'review labels and counts exclude names and addresses');
        check(!value('SELECT count(*) FROM teams') && !setting('group_quota_1') && !setting('group_attachment_1'),
            'preview leaves all settings untouched');
        $dry=quotaImportConsole([$snapshot]);
        check(str_contains($dry,'"groupLimits"') && str_contains($dry,'"reviewGroups": 3') &&
            str_contains($dry,'Dry run.') && !str_contains($dry,'reader@example.test') &&
            !value('SELECT count(*) FROM teams') && !setting('group_quota_1'),'CLI previews counts only and rolls back');
        $refusal=quotaImportConsole([$work.'/invalid-5','--apply'],1);
        check(str_contains($refusal,'Unknown group limit review reason.') && !str_contains($refusal,'unknown-input') &&
            !value('SELECT count(*) FROM teams'),'CLI rejects invalid review data without echoing input');
        quotaImportConsole([$snapshot,'--unknown'],1);
        $_SESSION['forum_import']=$preview+['uid'=>1,'expires'=>time()+60,'platform'=>'invision5','name'=>'example.sql',
            'prefix'=>'','source'=>str_repeat('a',64),'digest'=>str_repeat('b',64),'ticket'=>str_repeat('c',64)];
        $_SESSION['forum_import']['version']=1;
        $html=adminImportPageHtml();
        check(str_contains($html,'Groups with explicit limits · 6') && str_contains($html,'Groups needing review · 3') &&
            str_contains($html,'Distinct downloads per week') && !str_contains($html,'Workshop authors'),'safe administrator preview');
        unset($_SESSION['forum_import']);

        // An existing stricter local policy must never be weakened. Group and
        // source IDs can overlap and names are not permission identifiers.
        add('teams',['name'=>'Workshop authors']);
        add('group_limits',['team'=>1,'posts'=>0,'messages'=>3]);
        configure('group_attachment_1','{"attachment_count":1}');
        configure('group_quota_1','{"download_min_posts":20,"downloads_weekly":5}');
        $merge=static function(array $values) {
            $report=['review'=>[],'groupLimits'=>['groups'=>0,'fields'=>[],'reviewGroups'=>0]];
            GroupLimitImport::apply(1,['limits'=>$values],$report);
        };
        rejects(fn()=>$merge(['posts'=>3]),'transaction');
        atomic(fn()=>$merge(['posts'=>12,'messages'=>null,'attachment_count'=>4,'download_min_posts'=>5,'downloads_weekly'=>10]));
        check((int)value('SELECT revision FROM group_limits WHERE team=1')===1,'looser rules do not invalidate local settings');
        atomic(fn()=>$merge(['messages'=>1,'attachment_count'=>0,'download_min_posts'=>22,'downloads_weekly'=>3]));
        check((int)value('SELECT revision FROM group_limits WHERE team=1')===2 &&
            (int)value('SELECT messages FROM group_limits WHERE team=1')===1 &&
            decodePostLimits(setting('group_attachment_1'))['attachment_count']===0 &&
            decodeGroupQuotas(setting('group_quota_1'))===['download_min_posts'=>22,'downloads_weekly'=>3],
            'strictest cap and highest minimum retained');
        $result=$migrator->run($snapshot,false);
        check($result===$preview && (int)value('SELECT posts FROM group_limits WHERE team=1')===0 &&
            (int)value("SELECT local_id FROM legacy WHERE kind='groups' AND source_id='1'")!==1,
            'mapping never writes an unrelated team');
        check($migrator->run($snapshot,false)===['status'=>'already imported'] &&
            (int)value('SELECT count(*) FROM group_limits')===7,'repeat import cannot duplicate policies');
        check(!accessible(null) && (int)value('SELECT count(*) FROM users WHERE password IS NULL')===6,
            'group limits never open forums or grant credentials');
        $reader=(int)value("SELECT id FROM users WHERE name='Reader'");
        $secondary=(int)value("SELECT local_id FROM legacy WHERE kind='groups' AND source_id='22'");
        check($secondary===22 && (int)value("SELECT local_id FROM legacy WHERE kind='groups' AND source_id='1'")>29 &&
            !value('SELECT 1 FROM membership WHERE team=1'),'a collision preserves later IDs and grants no local memberships');
        check((int)value('SELECT COUNT(*) FROM membership WHERE user=?',[$reader])===2 &&
            (int)value('SELECT SUM(main) FROM membership WHERE user=?',[$reader])===1 &&
            (int)value('SELECT main FROM membership WHERE user=? AND team=?',[$reader,$secondary])===0,'secondary membership deduplicated');
        $daily=memberGroupLimits($reader);
        $more=groupQuotasFor($reader);
        check($daily['posts']===1 && $daily['downloads']===1 && $daily['topics']===2 && $daily['messages']===0 &&
            $daily['reports']===0 && $daily['conversations']===null && $daily['upload_mib']===1,'effective daily member limits');
        check($more['attachment_kib']===4 && $more['attachment_total_kib']===8 && $more['attachment_storage_kib']===10 &&
            $more['downloads_weekly']===5 && $more['download_month_kib']===64,'effective secondary quotas');
        check(groupQuotasFor((int)value("SELECT id FROM users WHERE name='Beginner'"))['download_min_posts']===1,
            'highest inherited post minimum wins');
        $review=GroupLimitImport::reviewForTeam($secondary);
        check(count($review)===2 && in_array('Invalid source limits',$review,true),'administrator notes mapped to local group');
        check(!GroupLimitImport::reviewForTeam(1),'no notes on unrelated group');

        // Simulate the separate operator steps to activate test credentials,
        // set audiences and supply package bytes. The import never does this.
        ensure(is_file(__DIR__.'/public/index.php'),'Run php console.php build first.');
        query('UPDATE users SET listed=1,password=? WHERE role=?',[$hash,'member']);
        query("UPDATE boards SET access='members'");
        query("UPDATE collections SET access='members'");
        $files=[];
        foreach (rows('SELECT id,title FROM downloads ORDER BY id') as $item) {
            $stream=fopen('php://temp','w+b');
            fwrite($stream,$item['title']);rewind($stream);
            $files[]=putObject('download',$item['id'],'readme.txt',$stream,strlen($item['title']),hash('sha256',$item['title']));
            fclose($stream);
        }
        file_put_contents($work.'/test.txt','Small sample text.');
        withServer($work,static function(string $base) use($password,$secondary,$files,$work) {
            $login=static function(string $name) use($base,$password): TestClient {
                $client=new TestClient($base);
                $client->request('?p=login');
                $client->action('login',['email'=>strtolower($name).'@example.test','password'=>$password]);
                $client->request('?p=settings');
                return $client;
            };
            $owner=$login('Owner');
            $reader=$login('Reader');
            $second=$login('Reader');
            $blocked=$login('Restricted');
            $normal=$login('Normal');
            $noFiles=$login('NoFiles');
            $group='?p=group-limits&id='.$secondary;
            $screen=$owner->request($group);
            check(str_contains($screen,'Invalid source limits') && str_contains($screen,'Rolling usage windows') &&
                str_contains($screen,'name="group_revision" value="1"'),'imported limits available for staff review');
            check(!str_contains($reader->request($group,null,403),'Invalid source limits'),'private notes excluded for members');
            $owner->action('group-limits-save',['id'=>$secondary,'group_revision'=>0],409);
            $first='?p=file&id='.$files[0];
            $next='?p=file&id='.$files[1];
            check($reader->request($first)==='First' && $second->request($first,null,206,'2-4')==='rst',
                'repeat and partial transfer share listing quota');
            $second->request($next,null,429);
            $blocked->request($first,null,403);
            check($normal->request($next)==='Second','null download rule inherits site defaults');
            $post=['id'=>1,'body'=>'A response to the topic.'];
            $blocked->action('reply',$post,403);
            $reader->action('send',['id'=>0,'title'=>'Details','recipient'=>1,'body'=>'Not permitted'],403);
            $reader->action('report',['id'=>1,'reason'=>'Testing group limit'],403);
            $text=new CURLFile($work.'/test.txt','text/plain','test.txt');
            $noFiles->action('reply',$post+['attachment'=>$text],403);
            $noFiles->action('reply',$post);
            $reader->action('reply',$post+['attachment[0]'=>$text,'attachment[1]'=>$text,'attachment_count'=>2],422);
            $reader->action('create',['board'=>1,'title'=>'New workshop','body'=>'Project notes.','attachment'=>$text]);
            $second->action('reply',$post,429);
            check((int)value('SELECT COUNT(*) FROM files WHERE post IS NOT NULL')===1,'failed upload batches roll back');
            configure('daily_posts','1');
            $normal->action('reply',$post);
            $normal->action('reply',['body'=>'Another response to this forum.']+$post,429);
            check((int)value('SELECT COUNT(*) FROM messages')===0 && (int)value('SELECT COUNT(*) FROM flags')===0,
                'blocked private message and report left no content');
        });
        query('UPDATE group_limits SET posts=0,revision=revision+1 WHERE team=?',[$secondary]);
        check($migrator->run($snapshot,false)['status']==='already imported' && memberGroupLimits($reader)['posts']===0,
            'repeating an import preserves administrator changes');
        verifyDatabase();

        // Keep the CLI apply pass independent of the browser fixture and
        // verify restart, repeat and different-source handling on disk.
        $db=null;
        $cli=$work.'/terminal site';
        ensure(mkdir($cli,0700),'Cannot initialize disposable CLI installation.');
        putenv('CX_DATA='.$cli);
        $db=connect(true);
        add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
        $applied=quotaImportConsole([$snapshot,'--apply']);
        check(str_contains($applied,'Import complete.') && str_contains($applied,'"downloads_weekly": 3') &&
            (int)value('SELECT COUNT(*) FROM group_limits')===6 && memberGroupLimits(2)['posts']===1 &&
            groupQuotasFor(2)['downloads_weekly']===5,'CLI apply materializes both policy stores');
        query('UPDATE group_limits SET posts=0,revision=revision+1 WHERE team=22');
        configure('group_attachment_22','{"attachment_count":0}');
        configure('group_quota_22','{"downloads_weekly":0}');
        $repeat=quotaImportConsole([$snapshot,'--apply']);
        check(str_contains($repeat,'already imported') && memberGroupLimits(2)['posts']===0 &&
            postUploadLimits(2)['count']===0 && groupQuotasFor(2)['downloads_weekly']===0,
            'CLI repeat preserves administrator changes across all three policy stores');
        $conflict=quotaImportConsole([$work.'/invalid-1','--apply'],1);
        check(str_contains($conflict,'different snapshot') && memberGroupLimits(2)['posts']===0,
            'CLI rejects another source after import');
        verifyDatabase();
    } finally {
        $db=null;
        [$db,$admin,$me,$_SESSION]=$old;
        foreach ($env as $k=>$v) putenv($v===false?$k:$k.'='.$v);
        clearTestDir($work);
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    groupLimitImportTests(sys_get_temp_dir());
    echo "PASS $checks group-limit import checks.\n";
}
