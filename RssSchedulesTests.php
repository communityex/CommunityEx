<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/RssSchedules.php';
require_once __DIR__.'/Views.php';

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
        $_SESSION=['csrf'=>bin2hex(random_bytes(32))];
        $uid=add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
        $board=add('boards',['name'=>'News','access'=>'public']);
        foreach (['file:///tmp/test','http://invalid.test/','https://localhost/','https://example.test:8888/','https://127.0.0.1/'] as $invalid)
            rejects(fn()=>rssHost($invalid),'HTTPS');
        $path=$site.'/rss-sources.json';
        file_put_contents($path,'{"News":"https://news.example.test/rss"}');
        $form=static function(string $name) use ($board): array {
            ob_start();
            try {rssSchedulesPage();$html=ob_get_contents();}
            finally {ob_end_clean();}
            check(!str_contains($html,'https://news.example.test/rss'),'source URLs stay outside the browser');
            $doc=new DOMDocument();
            $doc->loadHTML($html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
            $data=['hours'=>'1'];
            foreach ($doc->getElementsByTagName('select') as $select) {
                $key=$select->getAttribute('name');
                if (!in_array($key,['source','destination'],true)) continue;
                foreach ($select->getElementsByTagName('option') as $option) {
                    $value=$option->getAttribute('value');
                    if (str_starts_with($value,($key==='source'?$name:$board).':')) $data[$key]=$value;
                }
            }
            check(isset($data['source'],$data['destination']),'subscription form presents approved choices');
            return $data;
        };
        $_POST=$form('News');
        rejects(fn()=>rssScheduleAction('rss-subscribe',0,$uid),'Confirm');
        $_POST['consent']='1';
        file_put_contents($path,'{"News":"https://news.example.test/replaced"}');
        rejects(fn()=>atomic(fn()=>rssScheduleAction('rss-subscribe',0,$uid)),'Reload and review');
        file_put_contents($path,'{"News":"https://news.example.test/rss"}');
        $parent=add('boards',['name'=>'Section','access'=>'admin','kind'=>'category']);
        query('UPDATE boards SET parent=? WHERE id=?',[$parent,$board]);
        $_POST=$form('News')+['consent'=>'1'];
        query("UPDATE boards SET access='public' WHERE id=?",[$parent]);
        rejects(fn()=>atomic(fn()=>rssScheduleAction('rss-subscribe',0,$uid)),'Reload and review');
        check(!value('SELECT 1 FROM rss_schedules'),'stale consent never subscribes a newly public audience');
        $_POST=$form('News')+['consent'=>'1'];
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
        // Two due feeds from one author share the rate window. The second
        // batch must roll back in full and get a timely retry without duplicates.
        file_put_contents($path,'{"News":"https://news.example.test/rss","More":"https://more.example.test/rss"}');
        foreach (['News','More'] as $name) {
            $_POST=$form($name)+['consent'=>'1'];
            atomic(fn()=>rssScheduleAction('rss-subscribe',0,$uid));
        }
        $many=static function(string $url): string {
            $name=str_contains($url,'news.')?'News':'More';
            $xml='<rss version="2.0"><channel>';
            for ($i=1;$i<=9;$i++) $xml.="<item><title>$name issue $i</title><guid>$name-$i</guid></item>";
            return $xml.'</channel></rss>';
        };
        query('DELETE FROM limits');
        check(rssRefresh($many)===['checked'=>2,'published'=>9,'failed'=>0],'shared quota defers the entire second feed');
        $deferred=one("SELECT * FROM rss_schedules WHERE source='More'");
        check($deferred['result']==='Waiting for publishing allowance' && $deferred['due']>=time()+58 &&
            $deferred['due']<=time()+60,'deferred feed retries after one publish window');
        check(!value("SELECT 1 FROM topics WHERE title LIKE 'More issue %'"),'no partial publication');
        query('DELETE FROM limits');
        query("UPDATE rss_schedules SET due=0 WHERE source='More'");
        check(rssRefresh($many)===['checked'=>1,'published'=>9,'failed'=>0],'deferred batch publishes after the rate window');
        $reset();
        check(rssRefresh($many)['published']===0 && value('SELECT count(*) FROM topics')===20,'both batches remain idempotent');
        if (function_exists('floodRule')) {
            configure('flood_publish_hits','3');
            configure('flood_publish_seconds','137');
            $recent=static fn($url)=>str_replace(['issue','<guid>'],['edition','<guid>next-'],$many($url));
            $reset();
            $before=time();
            check(rssRefresh($recent)===['checked'=>2,'published'=>3,'failed'=>0],
                'custom publishing ceiling limits the scheduled batch');
            $due=value("SELECT due FROM rss_schedules WHERE source='More'");
            check($due>=$before+137 && $due<=time()+137,'configured window determines retry time');
            query('DELETE FROM limits');
            query("UPDATE rss_schedules SET due=0 WHERE source='More'");
            check(rssRefresh($recent)['published']===3,'custom allowance resumes the other subscription');
            query('DELETE FROM limits');
            query("UPDATE rss_schedules SET due=0 WHERE source='More'");
            check(rssRefresh($recent)['published']===3 &&
                value("SELECT count(DISTINCT title) FROM topics WHERE title LIKE 'More edition %'")===6,
                'next batch skips the first three entries');
        }
        $reset();
        $stopped=static function($url) {
            query('DELETE FROM rss_schedules');
            return '<rss version="2.0"><channel><item><title>Never published</title></item></channel></rss>';
        };
        check(rssRefresh($stopped)['published']===0 && !value("SELECT 1 FROM topics WHERE title='Never published'"),
            'stopping a subscription in flight prevents publishing');
        verifyDatabase();
        echo "Scheduled RSS import, repeat reads and authorization changes passed.\n";
    } finally {
        [$db,$_POST,$_SESSION]=$saved;
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}
