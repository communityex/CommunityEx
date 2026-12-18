<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/RssSchedules.php';

function rssSchedulesTests(string $dir): void {
    global $db;
    $site=$dir.'/schedule-'.bin2hex(random_bytes(6));
    ensure(mkdir($site,0700),'Schedule fixture unavailable.');
    $saved=[$db??null,$_POST,$_SESSION??[]];
    $env=[];
    foreach (['CX_DATA'=>$site,'CX_SECURITY_PROFILE'=>'standard','CX_AUDIT_KEY'=>null] as $k=>$v) {
        $env[$k]=getenv($k);
        putenv($v===null?$k:$k.'='.$v);
    }
    try {
        $db=connect(true);
        $uid=add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
        $board=add('boards',['name'=>'News','access'=>'public']);
        foreach (['file:///tmp/test','http://invalid.test/','https://localhost/','https://example.test:8888/','https://127.0.0.1/'] as $invalid)
            rejects(fn()=>rssHost($invalid),'HTTPS');
        $path=$site.'/rss-sources.json';
        file_put_contents($path,'{"News":"https://news.example.test/rss"}');
        $_POST=['destination'=>(string)$board,'source'=>'News','hours'=>'1'];
        rejects(fn()=>rssScheduleAction('rss-subscribe',0,$uid),'Confirm');
        $_POST['consent']='1';
        atomic(fn()=>rssScheduleAction('rss-subscribe',0,$uid));
        $poll=static fn($url)=>'<rss version="2.0"><channel><item><title>Week one</title><description>Review</description><guid>first</guid></item></channel></rss>';
        $reset=static fn()=>query('UPDATE rss_schedules SET due=0');
        check(rssRefresh($poll)===['checked'=>1,'published'=>1,'failed'=>0],'first scheduled topic');
        check(rssRefresh($poll)['checked']===0,'skip until due');
        $reset();
        check(rssRefresh($poll)['published']===0 && value('SELECT count(*) FROM topics')===1,'repeated poll skips duplicate');
        $reset();
        $next=static fn($url)=>str_replace(['Week one','first'],['Week two','second'],$poll($url));
        check(rssRefresh($next)['published']===1,'new entry imported');
        $reset();
        configure('maintenance','1');
        check(rssRefresh($poll)['checked']===0,'maintenance pauses polls');
        configure('maintenance','0');
        check(rssRefresh(fn($url)=>'not XML')['failed']===1,'invalid document rejected');
        $reset();
        $changed=static function($url) use ($poll) {
            query("UPDATE boards SET access='members'");
            return str_replace(['Week one','first'],['Week three','third'],$poll($url));
        };
        check(rssRefresh($changed)['failed']===1 && value('SELECT count(*) FROM topics')===2,'audience change during poll prevents publication');
        $reset();
        query("UPDATE boards SET access='public'");
        query('UPDATE users SET blocked=1');
        check(rssRefresh($poll)['failed']===1,'blocked operator pauses publishing');
        query('UPDATE users SET blocked=0');
        $reset();
        file_put_contents($path,'{"News":"https://example.test/changed"}');
        check(rssRefresh($poll)['failed']===1,'changed URL needs fresh authorization');
        atomic(fn()=>rssScheduleAction('rss-unsubscribe',1,$uid));
        check(!value('SELECT 1 FROM rss_schedules') && value('SELECT count(*) FROM topics')===2,'stopping preserves published topics');
        verifyDatabase();
        echo "Scheduled RSS import, repeat reads and authorization changes passed.\n";
    } finally {
        [$db,$_POST,$_SESSION]=$saved;
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}
