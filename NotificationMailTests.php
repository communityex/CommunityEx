<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/NotificationMail.php';
require_once __DIR__.'/Actions.php';
require_once __DIR__.'/Views.php';
require_once __DIR__.'/DownloadFollows.php';

// All deliveries terminate in an in-memory collector. Even a failing check
// never submits an address to mail(), SMTP, a public site or a real provider.
function notificationMailTests(string $dir): void {
    global $db,$me,$admin;
    $prior=[$db??null,$me??null,$admin??null,$_POST,$_SESSION??[]];
    $site=$dir.'/mail-updates-'.bin2hex(random_bytes(8));
    ensure(mkdir($site,0700),'Cannot create notification fixture.');
    $env=[];
    foreach (['CX_DATA'=>$site,'CX_SECURITY_PROFILE'=>'standard','CX_AUDIT_KEY'=>null,'CX_NOTIFICATION_MAIL'=>null,
        'CX_MAIL_TRANSPORT'=>'php','CX_MAIL_FROM'=>'sender@example.test'] as $k=>$v) {
        $env[$k]=getenv($k);
        putenv($v===null?$k:$k.'='.$v);
    }
    try {
        $db=connect(true);
        $_SESSION=['csrf'=>bin2hex(random_bytes(32))];
        foreach (['Owner'=>'admin','Reader'=>'member','Second'=>'member','Writer'=>'member','Review'=>'moderator'] as $name=>$role)
            add('users',['name'=>$name,'role'=>$role,'joined'=>1,'email'=>strtolower($name).'@example.test']);
        $act=static function(int $uid,string $action,array $fields=[]) {
            global $me,$admin;
            $me=one('SELECT * FROM users WHERE id=?',[$uid]);
            $admin=$me['role']==='admin';
            $_POST=$fields;
            return atomic(fn()=>notificationMailAction('notification-'.$action,$uid));
        };
        $render=static function():string {
            ob_start();
            try {notificationMailControls();return ob_get_contents();}
            finally {ob_end_clean();}
        };
        $toggle=static function(string $choice,int $actor=1) {
            global $admin,$me;
            $me=one('SELECT * FROM users WHERE id=?',[$actor]);
            $admin=$me['role']==='admin';
            $_POST=['mail_updates'=>$choice];
            return atomic(fn()=>saveEmailSettings($actor));
        };
        $mail=[];
        $capture=static function($to,$subject,$body) use(&$mail): bool {
            global $db;
            check(!$db->inTransaction(),'notification dispatch occurs outside write transactions');
            $mail[]=[$to,$subject,$body];
            return true;
        };
        $worker=static fn()=>processNotificationMail($capture);
        $reset=static fn()=>query('UPDATE notification_mail SET due=0');
        $state=static fn(int $id)=>one('SELECT * FROM notification_mail WHERE user=?',[$id]);
        $codeFor=static function(int $uid,array $prefs) use($act,$worker,$render,&$mail): string {
            $start=count($mail);
            $act($uid,'save',$prefs);
            check(count($mail)===$start && str_contains($render(),'confirmation email is queued'),'web form only queues');
            check($worker()['sent']===1 && count($mail)===$start+1,'worker sends one verification');
            [$to,$subject,$body]=$mail[$start];
            check($to===value('SELECT email FROM users WHERE id=?',[$uid]) && str_contains($subject,'Confirm') &&
                preg_match('/code is ([0-9]{8})\./',$body,$m)===1,'code goes only to the saved mailbox');
            check(str_contains($render(),'notification-confirm'),'code entry after dispatch');
            return $m[1];
        };

        rejects(fn()=>$worker(),'disabled');
        rejects(fn()=>$act(2,'save',['topics'=>1]),'unavailable');
        rejects(fn()=>$toggle('resume'),'server controls');
        putenv('CX_NOTIFICATION_MAIL=1');
        rejects(fn()=>$worker(),'HTTPS');
        rejects(fn()=>$toggle('resume'),'HTTPS');
        configure('seo_url','https://forum.example.test/community/');
        rejects(fn()=>$toggle('pause',2),'Administrator');
        rejects(fn()=>$toggle('reset'),'pause or resume');
        putenv('CX_SECURITY_PROFILE=restricted');
        rejects(fn()=>$toggle('resume'),'server controls');
        putenv('CX_SECURITY_PROFILE=standard');
        rejects(fn()=>$act(5,'save',['staff'=>1]),'Administrator');
        rejects(fn()=>$act(2,'save',[]),'Choose');
        check(!str_contains($render(),'name="staff"') && str_contains($render(),'Send a verification code'),'ordinary member sees no admin preference');
        $code=$codeFor(3,['boards'=>1,'email'=>'wrong@example.test']);
        check(!str_contains(json_encode($state(3)),$code) && $worker()['checked']===0,'clear code is not stored or mailed twice');
        $wrong=$code==='11111111'?'22222222':'11111111';
        for ($i=1;$i<=5;$i++) $act(3,'confirm',['code'=>$wrong]);
        check(!$state(3),'five incorrect attempts cancel verification');
        rejects(fn()=>$act(3,'confirm',['code'=>$code]),'new verification');
        $code=$codeFor(3,['topics'=>1]);
        query('UPDATE notification_mail SET expires=1 WHERE user=3');
        rejects(fn()=>$act(3,'confirm',['code'=>$code]),'new verification');
        check($worker()['sent']===0 && !$state(3),'expired verification removed');

        $team=add('teams',['name'=>'Private team']);
        add('membership',['user'=>2,'team'=>$team]);
        $parent=add('boards',['kind'=>'category','name'=>'Private board','access'=>'groups']);
        add('grants',['team'=>$team,'board'=>$parent]);
        $board=add('boards',['name'=>'Private forum','access'=>'public','parent'=>$parent]);
        add('board_follows',['user'=>2,'board'=>$board]);
        $category=add('collections',['name'=>'Private collection','access'=>'members']);
        add('collection_groups',['team'=>$team,'collection'=>$category]);
        $collection=add('collections',['name'=>'Products','access'=>'public','parent'=>$category]);
        $download=add('downloads',['title'=>'Secret package','description'=>'Private summary','collection'=>$collection,'created'=>1,'updated'=>1]);
        add('download_follows',['user'=>2,'download'=>$download,'seen'=>0,'followed'=>1]);
        $edit=static fn()=>recordDownloadEdit($download,true,false,false);
        $post=static function(?int $topic=null) use($board): int {
            if (!$topic) {
                $topic=add('topics',['author'=>4,'title'=>'Secret discussion','board'=>$board,'created'=>1,'updated'=>1]);
                add('follows',['user'=>2,'topic'=>$topic]);
            }
            $pid=add('posts',['topic'=>$topic,'author'=>4,'body'=>'Private post','created'=>1]);
            add('alerts',['post'=>$pid,'user'=>2]);
            return $topic;
        };
        $topic=$post();$edit();
        $code=$codeFor(2,['topics'=>1,'boards'=>1,'downloads'=>1]);
        $act(2,'confirm',['code'=>$code]);
        check($state(2)['state']==='active' && $state(2)['digest']===null,'email updates require confirmation');
        $previous=$state(2);
        check($toggle('pause')==='?p=email#mail-updates' && !notificationMailEnabled(),'admin pause takes effect');
        $pauseResult=$worker();
        check($pauseResult['paused']===true && $pauseResult['checked']===0 && $state(2)===$previous,'scheduled job pauses without consuming consent');
        check(!atomic(fn()=>notificationMailClaim(2,null)),'pause blocks already selected jobs');
        rejects(fn()=>$act(2,'save',['topics'=>1]),'unavailable');
        check(str_contains($render(),'notification-stop'),'paused users can still unsubscribe');
        configure('maintenance','1');
        rejects(fn()=>$toggle('resume'),'maintenance');
        configure('maintenance','0');
        if (function_exists('mail')) {
            check($toggle('resume')==='?p=email#mail-updates' && notificationMailEnabled(),'authorized resume restores worker');
        } else {
            rejects(fn()=>$toggle('resume'),'sender');
            configure('notification_mail_paused','0');
        }
        check($state(2)===$previous,'notification choices survive a pause');
        rejects(fn()=>$act(2,'confirm',['code'=>$code]),'new verification');
        check($worker()['sent']===0,'events before confirmation are excluded');
        $reset();$post($topic);$post();$edit();$edit();
        check($worker()['sent']===1,'several unread events produce one digest');
        [$to,$subject,$body]=end($mail);
        check($to==='reader@example.test' && str_contains($body,'https://forum.example.test/community/?p=alerts') &&
            str_contains($body,'?p=following-downloads&filter=updated') && str_contains($body,'?p=settings#email-updates') &&
            !preg_match('/secret|private|writer|reader|admin|@/i',$body),'mail contains fixed internal links only');
        check(value('SELECT count(*) FROM notification_edits')===1,'one edit cursor per listing');
        check($worker()['checked']===0 && $state(2)['due']>=time()+3590,'activity bounded to one digest per hour');
        $reset();check($worker()['sent']===0,'already mailed alerts and edits cannot repeat');
        $reset();$post($topic);$edit();
        query('DELETE FROM membership WHERE user=2');
        check($worker()['sent']===0,'removed parent audience suppresses alerts and download updates');
        add('membership',['user'=>2,'team'=>$team]);
        $reset();check($worker()['sent']===0,'restoring group membership does not replay skipped updates');
        $reset();$post($topic);$edit();
        query('UPDATE topics SET hidden=1');
        query('UPDATE downloads SET paid=1');
        check($worker()['sent']===0,'hidden discussions and paid downloads are excluded');
        query('UPDATE topics SET hidden=0');query('UPDATE downloads SET paid=0');
        $reset();$post($topic);$edit();
        query('UPDATE alerts SET seen=1');
        query('UPDATE download_follows SET seen=(SELECT revision FROM download_changes)');
        check($worker()['sent']===0,'read activity is skipped');
        $reset();$post($topic);$edit();
        query('DELETE FROM follows WHERE user=2');query('DELETE FROM download_follows WHERE user=2');
        check($worker()['sent']===0,'unfollowing cancels unsent activity');
        $act(2,'save',['topics'=>1]);
        $reset();$post();check($worker()['sent']===0,'forum and topic choices are independent');
        $act(2,'save',['boards'=>1]);
        $reset();$post();
        $failure=static function(){throw new RuntimeException('Synthetic private relay error');};
        $result=processNotificationMail($failure);
        check($result['failed']===1 && !str_contains(json_encode($result),'private'),'transport failure emits only counts');
        $reset();check($worker()['sent']===0,'ambiguous transport result is not retried automatically');
        $post();$reset();
        configure('maintenance','1');
        rejects(fn()=>$worker(),'disabled');
        configure('maintenance','0');
        putenv('CX_SECURITY_PROFILE=restricted');
        rejects(fn()=>$worker(),'disabled');
        $act(2,'stop');
        putenv('CX_SECURITY_PROFILE=standard');
        check(!$state(2) && $worker()['sent']===0,'unsubscribe works during operator pause');

        $code=$codeFor(1,['staff'=>1]);
        $act(1,'confirm',['code'=>$code]);
        check(str_contains($render(),'name="staff"'),'administrator preference available');
        add('privacy_cases',['user'=>2,'kind'=>'deletion','created'=>time(),'updated'=>time()]);
        check($worker()['sent']===1 && end($mail)[0]==='owner@example.test' && str_contains(end($mail)[2],'?p=admin#admin-notices')
            && !str_contains(end($mail)[2],'deletion'),'admin digest excludes private queue details');
        $reset();check($worker()['sent']===0,'unchanged admin queue skipped');
        query("UPDATE users SET role='member' WHERE id=1");
        check(!$state(1),'demotion removes consent');
        $act(2,'save',['boards'=>1]);
        query("UPDATE users SET email='new@example.test' WHERE id=2");
        check(!$state(2) && $worker()['sent']===0,'changed address cannot inherit pending or confirmed delivery');
        $act(2,'save',['boards'=>1]);
        query('UPDATE users SET blocked=1 WHERE id=2');
        check(!$state(2) && $worker()['sent']===0,'suspension clears pending jobs');
        $act(4,'save',['topics'=>1]);
        query('UPDATE users SET version=version+1 WHERE id=4');
        check(!$state(4) && $worker()['sent']===0,'account revocation clears consent');
        verifyDatabase();
        echo "Opt-in mail, verification, combined digests, access changes and delivery failure checks passed.\n";
    } finally {
        [$db,$me,$admin,$_POST,$_SESSION]=$prior;
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    notificationMailTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
