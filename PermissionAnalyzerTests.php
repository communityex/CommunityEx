<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) require_once __DIR__.'/tests.php';
require_once __DIR__.'/PermissionAnalyzer.php';

function permissionAnalyzerTests(string $dir): void {
    global $db,$me,$admin;
    $old=[$db??null,$me??null,$admin??false,$_SESSION??[]];
    $work=$dir.'/permissions-'.bin2hex(random_bytes(8));
    ensure(mkdir($work,0700),'Cannot create private test directory.');
    $environment=[];
    foreach (['CX_DATA'=>$work,'CX_DB_DRIVER'=>'sqlite','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,
        'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null,'CX_SECURITY_PROFILE'=>'standard','CX_AUDIT_KEY'=>null] as $key=>$v) {
        $environment[$key]=getenv($key);
        putenv($v===null?$key:$key.'='.$v);
    }
    try {
        $db=connect(true);
        $password=bin2hex(random_bytes(24));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Reader'=>'member','Helper'=>'moderator','Blocked'=>'member','Visitor'=>'member'] as $name=>$role)
            add('users',['name'=>$name,'joined'=>time(),'role'=>$role,'blocked'=>(int)($name==='Blocked'),
                'email'=>strtolower($name).'@example.test','password'=>$hash]);
        add('teams',['name'=>'First']);
        add('teams',['name'=>'Second <script>']);
        add('legacy',['kind'=>'groups','source_id'=>'96','local_id'=>2,'original'=>'{"note":"private text"}']);
        foreach ([1,2] as $team) {
            add('membership',['team'=>$team,'user'=>2,'main'=>(int)($team===1)]);
            add('group_limits',['team'=>$team,'topics'=>3-$team,'posts'=>5,'downloads'=>2]);
        }
        add('boards',['name'=>'Parent','access'=>'groups','kind'=>'category']);
        add('boards',['name'=>'Child','access'=>'public','parent'=>1]);
        add('boards',['name'=>'Announcements','access'=>'public','readonly'=>1]);
        add('boards',['name'=>'Private','access'=>'admin']);
        add('grants',['board'=>1,'team'=>1]);
        add('collections',['name'=>'Start','access'=>'public']);
        add('collections',['name'=>'End','access'=>'members','parent'=>1]);
        add('collection_groups',['collection'=>1,'team'=>2]);
        add('collection_groups',['collection'=>2,'team'=>1]);
        configure('group_quota_1','{"download_min_posts":1,"downloads_weekly":1,"download_day_kib":4}');
        configure('group_quota_2','{"download_min_posts":2,"download_month_kib":1}');
        configure('group_attachment_2','{"attachment_count":0}');
        configure('review_topics_group_1','0');
        configure('review_topics_group_2','1');
        configure('review_replies_group_2','1');
        configure('review_replies_member_2','0');
        configure('daily_new_pm_off','1');
        $me=['id'=>1,'role'=>'admin'];
        $admin=true;
        $_SESSION=['uid'=>1,'version'=>1];
        $identity=[$me,$admin,$_SESSION];
        $inspect=static fn($id,$board=2,$category=2,$elevated=false)=>PermissionAnalyzer::inspect($id,$board,$category,$elevated);
        $before=value('SELECT total_changes()');
        $r=$inspect(2);
        check($r['canRead'] && $r['topic'] && $r['reply'] && !$r['attach'],'forum inherited membership and attachment rule');
        check($r['canBrowse'] && !$r['newDownload'] && !$r['submit'],'download gates and minimum posts');
        check($r['groups'][2]['source']==='96' && !$r['groups'][2]['main'] && $r['publishing']['topics']['cap']===1,
            'secondary provenance and minimum daily cap');
        check($r['publishing']['topics']['source']==='group #2' && $r['publishing']['posts']['source']==='group #1, group #2' &&
            $r['publishing']['reports']['source']==='site','winning policies and equal caps');
        check($r['approvals']['New topics']==='Administrator approval · group #2' &&
            $r['approvals']['Replies']==='Publish immediately · member override','approval conflict and member override');
        check(!$r['publishing']['messages']['open'] && !$r['publishing']['conversations']['open'],'first week policy');
        foreach ([0,3,4,5] as $id) {
            $r=$inspect($id);
            check(!$r['canRead'] && !$r['canBrowse'] && !$r['topic'] && !$r['submit'],'audience denial '.$id);
        }
        check($inspect(3,3)['topic'] && !$inspect(2,3)['topic'] && !$inspect(2,1)['topic'],'moderator read-only exception and category exclusion');
        check(!$inspect(4,3)['canRead'] && $inspect(0,3)['canRead'],'blocked account and guest differ');
        check(!$inspect(1,4)['canRead'] && $inspect(1,4,2,true)['canRead'],'separate assumed administrator grant');
        rejects(fn()=>$inspect(2,4,2,true),'eligible administrator');
        rejects(fn()=>$inspect(87),'Member not found');
        rejects(fn()=>$inspect(2,99),'Forum not found');
        rejects(fn()=>$inspect(2,2,99),'Category not found');
        check([$me,$admin,$_SESSION]===$identity && value('SELECT total_changes()')===$before,'no viewer change or database write');
        $_SESSION['version']=7;
        rejects(fn()=>$inspect(2),'Administrator access required');
        $_SESSION['version']=1;
        add('topics',['title'=>'Sample','board'=>2,'created'=>1,'updated'=>1]);
        foreach ([0,0,1] as $hidden) add('posts',['author'=>2,'topic'=>1,'body'=>'Text','hidden'=>$hidden,'created'=>1]);
        check($inspect(2)['newDownload'],'published posts count');
        query('UPDATE topics SET hidden=1');
        check(!$inspect(2)['newDownload'],'hidden topics do not count');
        query('UPDATE topics SET hidden=0');
        $starts=quotaPeriodStarts(time());
        add('downloads',['collection'=>2,'title'=>'Test','description'=>'Sample','created'=>1,'updated'=>1]);
        add('group_download_usage',['member'=>2,'listing'=>1,'day'=>$starts['day']]);
        check(!$inspect(2)['newDownload'],'weekly listing exhaustion');
        query('DELETE FROM group_download_usage');
        configure('download_transfer_2',json_encode(['month'=>[$starts['month'],1024]]));
        check(!$inspect(2)['newDownload'],'monthly transfer exhaustion');
        configure('download_transfer_2','{"week":[0,-1]}');
        rejects(fn()=>$inspect(2),'transfer accounting');
        configure('download_transfer_2',json_encode(['month'=>[$starts['month']-1,1024]]));
        check($inspect(2)['newDownload'],'previous transfer window ignored');
        add('limits',['bucket'=>hash('sha256','daily-publish:2:topics'),'hits'=>1,'expires'=>time()+120]);
        check(!$inspect(2)['topic'] && $inspect(2)['reply'],'topics and posts have distinct counters');
        configure('maintenance','1');
        check(!$inspect(2)['canRead'] && $inspect(1,4,2,true)['canRead'],'maintenance gate');
        configure('maintenance','0');
        putenv('CX_SECURITY_PROFILE=restricted');
        check(!$inspect(2)['canRead'] && !$inspect(0,3)['canRead'],'restricted mode requires enrolled authentication');
        putenv('CX_SECURITY_PROFILE=standard');
        configure('member_packages','1');
        check($inspect(2)['submit'],'member package access is separate from forum attachments');
        query('UPDATE group_limits SET upload_mib=0 WHERE team=1');
        check(!$inspect(2)['submit'],'explicit upload block prevents member submissions');
        query('UPDATE group_limits SET upload_mib=NULL WHERE team=1');
        query('UPDATE boards SET parent=2 WHERE id=1');
        check(!$inspect(2)['canRead'],'cyclic parent fails closed');
        query('UPDATE boards SET parent=NULL WHERE id=1');
        withServer($work,static function(string $url) use($password,$hash) {
            $route='?p=permission-analyzer&id=2&board=2&collection=2';
            $guest=new TestClient($url);
            $guest->request($route,null,403);
            foreach (['reader','helper','owner'] as $name) {
                $client=new TestClient($url,false);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                if ($name!=='owner') {
                    $client->request($route,null,403);
                    continue;
                }
                $prompt=$client->request($route);
                check(str_contains($prompt,'admin-unlock') && !str_contains($prompt,'Second &lt;script&gt;'),'separate admin grant required');
                $client->unlockAdmin($password);
                $html=$client->request($route);
                check(str_contains($html,'Second &lt;script&gt;') && !str_contains($html,'Second <script>') &&
                    str_contains($html,'Administrator approval · group #2') && str_contains($html,'imported #96'),'escaped source and decision');
                check(!str_contains($html,'private text') && !str_contains($html,'reader@example.test') && !str_contains($html,$hash),'no account secrets');
                $client->request('?p=permission-analyzer');
                $client->request($route.'&elevated=1',null,400);
                $client->request('?p=permission-analyzer&id=2abc',null,400);
                $client->request('?p=permission-analyzer&id=2&board[]=2',null,400);
                $client->request('?p=permission-analyzer&id=5678',null,404);
                check(str_contains($client->request('?p=admin-members&id=2'),'permission-analyzer'),'member directory link and unchanged administrator');
            }
        });
    } finally {
        $db=null;
        [$db,$me,$admin,$_SESSION]=$old;
        foreach ($environment as $key=>$v) putenv($v===false?$key:$key.'='.$v);
        clearTestDir($work);
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    permissionAnalyzerTests(sys_get_temp_dir());
    echo "PASS $checks permission analyzer checks.\n";
}
