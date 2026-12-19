<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function feedbackHistoryTests(): void {
    $history=static function(string $dataset,int $item,array $data): void {
        add('history',['dataset'=>$dataset,'item'=>(string)$item,'metadata'=>json_encode($data,JSON_THROW_ON_ERROR)]);
    };
    add('legacy',['kind'=>'downloads','source_id'=>'911','local_id'=>1,'original'=>'{}']);
    add('legacy',['kind'=>'members','source_id'=>'66','local_id'=>4,'original'=>'{}']);
    $comment=['comment_id'=>'9','comment_fid'=>'911','comment_mid'=>'66','comment_date'=>'1600000000','comment_open'=>'1',
        'comment_text'=>'<p>Original note</p><script>ignored()</script><p>Second line</p>','comment_is_anon'=>'0'];
    $review=['review_id'=>'9','review_fid'=>'911','review_mid'=>'66','review_date'=>'1600000001',
        'review_approved'=>'1','review_rating'=>'5','review_text'=>'<p>Five stars</p>',
        'review_author_response'=>'<b>Thanks</b><style>not visible</style>','review_version'=>'3.1'];
    $history('downloads_comments',1,$comment);
    $history('downloads_comments',2,['comment_id'=>10,'comment_open'=>-1,'comment_text'=>'Suppressed note']+$comment);
    $history('downloads_comments',3,['comment_id'=>11,'comment_fid'=>1]+$comment);
    $history('downloads_reviews',1,$review);
    $history('downloads_reviews',2,['review_id'=>10,'review_approved'=>-3,'review_text'=>'Suppressed review',
        'review_rating'=>1,'review_author_response'=>'','review_is_anon'=>1]+$review);
    $history('downloads_reviews',3,['review_id'=>11,'review_text'=>'Rating unknown','review_rating'=>11,
        'review_author_response'=>'','review_approved'=>-1]+$review);
    $history('calendar_event_comments',1,['comment_eid'=>99,'comment_text'=>'Event history','comment_approved'=>1,'comment_is_anon'=>1]+$comment);
    $history('calendar_event_comments',2,['comment_eid'=>99,'comment_id'=>10,'comment_approved'=>1,'comment_text'=>'{{ unsafe }}']+$comment);
    $preview=importFeedback();
    check($preview['status']==='preview' && $preview['downloads_comments']===2 && $preview['downloads_reviews']===3 &&
        $preview['calendar_event_comments']===1 && $preview['responses']===1 && $preview['source_unapproved']===3 &&
        $preview['unmapped_targets']===1 && $preview['invalid']===1,'feedback projection and source restrictions');
    check(!value('SELECT count(*) FROM feedback') && !value('SELECT count(*) FROM audit'),'feedback preview rollback');
    importFeedback(true);
    check(value("SELECT count(*) FROM feedback WHERE state='pending'")===3 &&
        value("SELECT count(*) FROM feedback WHERE state='hidden'")===3 &&
        !value("SELECT count(*) FROM feedback WHERE state='published'"),'no feedback automatically published');
    $first=one("SELECT * FROM feedback WHERE source_dataset='downloads_comments' AND source_id=9");
    check($first['download']===1 && $first['author']===4 && !$first['anonymous'] && $first['body']==="Original note\n\nSecond line",
        'download and member mapped via legacy with safe paragraphs');
    $review=one("SELECT * FROM feedback WHERE source_dataset='downloads_reviews' AND source_id=9");
    check($review['rating']===5 && $review['version']==='3.1' && $review['response']==='**Thanks**' &&
        $review['author']===4 && $review['anonymous']===1,'response, rating, version and unknown anonymity');
    check(value('SELECT count(*) FROM feedback WHERE event=1 AND author IS NULL AND anonymous=1')===1 &&
        value('SELECT count(*) FROM feedback WHERE source_state=-3 AND author IS NULL')===1,'explicit anonymity removes author association');
    check(value("SELECT rating FROM feedback WHERE body='Rating unknown'")===null,'invalid source rating excluded from average');
    atomic(static function(){
        check(restoreApprovedDownloads()===['comment'=>1,'review'=>1],'Only approved download feedback');
        check(value("SELECT COUNT(*) FROM feedback WHERE state='published' AND event IS NULL AND source_state=1")===2,'imported approved scope');
        check(restoreApprovedDownloads()===['comment'=>0,'review'=>0],'never repeat a decision');
        check(!value("SELECT COUNT(*) FROM feedback WHERE state='published' AND event IS NOT NULL"),'event comments unaffected');
        query("UPDATE feedback SET state='pending',revision=3 WHERE state='published'");
        check(array_sum(restoreApprovedDownloads())===0,'preserve moderator decisions');
    },true);
    check(importFeedback(true)['already_staged']===6 && value('SELECT count(*) FROM audit')===1,'repeat import leaves reviewed entries alone');
    try {
        query("UPDATE feedback SET body=?,state='published' WHERE id=?",["Original note\nSecond line",$first['id']]);
        query("UPDATE feedback SET body='Edited review',response='Thanks' WHERE id=?",[$review['id']]);
        check(reformatImportedFeedback()['changed']===1 && value('SELECT body FROM feedback WHERE id=?',[$first['id']])==="Original note\nSecond line",'format preview rolls back');
        check(reformatImportedFeedback(true)['changed']===1 && reformatImportedFeedback(true)['changed']===0,'format repair is repeatable');
        check(value("SELECT body FROM feedback WHERE id=? AND state='published'",[$first['id']])===$first['body'],'format repair preserves approval');
        check(value("SELECT body FROM feedback WHERE id=? AND response='Thanks'",[$review['id']])==='Edited review','preserve edited reviews and responses together');
    } finally {
        foreach ([$first,$review] as $item) query('UPDATE feedback SET body=?,response=?,revision=?,state=? WHERE id=?',
            [$item['body'],$item['response'],$item['revision'],$item['state'],$item['id']]);
    }
    $notes=[];
    $pretty="<p>\r\n\tCafé &amp; 雪\r\n\t<br />\n\tNext line\n</p>\n\t<p>&nbsp;</p>\n\t<p>\n\tLast <strong>paragraph</strong>.\n</p>";
    check(feedbackSourceText($pretty,100000,$notes,true)==="Café & 雪\nNext line\n\nLast **paragraph**.",'remove indentation, retain paragraphs and hard breaks');
}

function feedbackTests(string $dir): void {
    global $db;
    require_once __DIR__.'/Feedback.php';
    $previous=$db??null;
    $root=$dir.'/feedback-site';
    ensure(mkdir($root,0700),'Cannot create feedback fixture.');
    $env=[];
    foreach (['CX_DATA'=>$root,'CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null] as $key=>$val) {
        $env[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        $now=time();
        foreach (['Owner'=>'admin','Writer'=>'member','Helper'=>'moderator','OriginalAuthor'=>'member'] as $name=>$role) {
            add('users',['name'=>$name,'role'=>$role,'joined'=>$now,'email'=>strtolower($name).'@example.test','password'=>$hash]);
        }
        add('boards',['name'=>'General','access'=>'public']);
        add('collections',['name'=>'Files','access'=>'public']);
        add('collections',['name'=>'Private','access'=>'admin']);
        add('collections',['name'=>'Restricted child','access'=>'public','parent'=>2]);
        foreach (['Visible'=>[],'Paid'=>['paid'=>1],'Hidden'=>['hidden'=>1],'Private'=>['collection'=>3]] as $title=>$changes)
            add('downloads',$changes+['collection'=>1,'title'=>$title,'author'=>1,'description'=>'Sample','created'=>$now,'updated'=>$now,'version'=>'2.0']);
        add('teams',['name'=>'Organizers']);
        foreach (['Public event'=>['source_id'=>99],'Private event'=>['access'=>'admin'],'Draft'=>['hidden'=>1],
            'Past event'=>['starts'=>$now-3600,'ends'=>$now-1],'Group event'=>['access'=>'groups','team'=>1]] as $title=>$changes)
            add('events',$changes+['title'=>$title,'access'=>'public','hidden'=>0,'starts'=>$now+3600,'ends'=>$now+7200,'timezone'=>'UTC','updated'=>$now]);
        feedbackHistoryTests();
        withServer($dir,function(string $base) use($password) {
            $login=static function(string $name) use($base,$password): TestClient {
                $client=new TestClient($base);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request();
                return $client;
            };
            $owner=$login('owner');
            $writer=$login('writer');
            $helper=$login('helper');
            $guest=new TestClient($base);
            $download='?p=downloads&id=1';
            $event='?p=events&id=1';
            $queue='?p=feedback-review';
            $guest->request($queue,null,403);
            $writer->request($queue,null,403);
            $helper->request($queue,null,403);
            $pending=$owner->request($queue);
            check(str_contains($pending,'Original note') && str_contains($pending,'Five stars') && str_contains($pending,'Thanks') &&
                str_contains($pending,'Event history') && !str_contains($pending,'Suppressed review'),'review queue isolation');
            check(str_contains($owner->request($queue.'&filter=hidden'),'Suppressed review'),'source-hidden queue visible to admin');
            check(!str_contains($guest->request($event),'Event history') && !str_contains($guest->request($download),'Five stars'),
                'pending feedback invisible on public records');
            $review=(int)value("SELECT id FROM feedback WHERE body='Five stars'");
            $approve=['id'=>$review,'revision'=>1,'decision'=>'approve'];
            $helper->action('feedback-moderate',$approve,403);
            $writer->action('feedback-moderate',$approve,403);
            $owner->action('feedback-moderate',$approve);
            $owner->action('feedback-moderate',$approve,409);
            $visible=$guest->request($download);
            check(str_contains($visible,'5.0 out of 5 based on 1 rating') && str_contains($visible,'<strong>Thanks</strong>') &&
                str_contains($visible,'Anonymous') && !str_contains($visible,'OriginalAuthor') && !str_contains($visible,'Suppressed'),
                'published ratings, responses and anonymous attribution');
            $owner->action('feedback-moderate',['revision'=>2,'decision'=>'hide']+$approve);
            check(!str_contains($guest->request($download),'Five stars'),'hiding removes feedback and rating');
            $owner->action('feedback-moderate',['revision'=>3]+$approve,422);
            $owner->action('feedback-moderate',['revision'=>3,'decision'=>'reopen']+$approve);
            $owner->action('feedback-moderate',['revision'=>4]+$approve);
            $eventComment=(int)value("SELECT id FROM feedback WHERE body='Event history'");
            $owner->action('feedback-moderate',['id'=>$eventComment]+$approve);
            check(str_contains($guest->request($event),'Event history'),'event comment appears after review');
            $data=['id'=>1,'body'=>'A helpful download review with details','rating'=>4];
            $owner->action('feedback-download',$data,403);
            $writer->action('feedback-download',['rating'=>0]+$data,422);
            $writer->action('feedback-event',$data,422);
            foreach ([2,3,4] as $id) {
                $writer->request('?p=downloads&id='.$id,null,404);
                $writer->action('feedback-download',['id'=>$id]+$data,404);
            }
            foreach ([2,3,5] as $id) {
                $writer->request('?p=events&id='.$id,null,404);
                $writer->action('feedback-event',['id'=>$id,'body'=>'Inaccessible'],404);
            }
            $writer->action('feedback-event',['id'=>4,'body'=>'Old event'],403);
            check(str_contains($writer->request('?p=events&id=4'),'Comments are closed'),'past events read only');
            add('membership',['team'=>1,'user'=>2]);
            $writer->action('feedback-event',['id'=>5,'body'=>'For organizers']);
            query('DELETE FROM membership WHERE user=2');
            $writer->action('feedback-event',['id'=>5,'body'=>'Removed'],404);
            $writer->action('feedback-download',$data);
            check($writer->location===$download.'#feedback' && !str_contains($guest->request($download),'A helpful download'),
                'native review waits for approval');
            $writer->action('feedback-download',$data,409);
            $writer->action('feedback-event',['id'=>1,'body'=>$data['body']],422);
            $native=(int)value('SELECT id FROM feedback WHERE author=2 AND download=1');
            query('UPDATE downloads SET paid=1 WHERE id=1');
            $owner->action('feedback-moderate',['id'=>$native]+$approve,403);
            $guest->request($download,null,404);
            query('UPDATE downloads SET paid=0 WHERE id=1');
            $owner->action('feedback-moderate',['id'=>$native]+$approve);
            check(str_contains($guest->request($download),'4.5 out of 5 based on 2 ratings'),'rating average uses only approved reviews');
            $writer->action('feedback-download',['id'=>1,'body'=>'Another comment']);
            $comment=(int)value("SELECT id FROM feedback WHERE body='Another comment'");
            $owner->action('feedback-moderate',['id'=>$comment,'decision'=>'reject']+$approve);
            check(str_contains($owner->request($queue.'&filter=rejected&category=download&id=1'),'Another comment') &&
                !str_contains($guest->request($download),'Another comment'),'rejected feedback remains private');
            configure('daily_new_posts','3');
            $writer->action('feedback-event',['id'=>1,'body'=>'Over the limit'],429);
            check(value('SELECT count(*) FROM feedback WHERE author=2')===3,'feedback uses daily posting quota atomically');
            for ($i=1;$i<=PAGE;$i++) add('feedback',['download'=>1,'author'=>2,'body'=>'Additional note '.$i,
                'kind'=>'comment','state'=>'published','created'=>time()+$i]);
            $reviewTab=$guest->request($download.'&filter=review');
            check(str_contains($reviewTab,'Five stars') && str_contains($reviewTab,'★ 4.5/5') && !str_contains($guest->request($download.'&filter=comment'),'Five stars'),'rating summary and filtered feedback tabs');
            check(str_contains($guest->request($download.'&page=2'),'Five stars') && str_contains($guest->request($download),'Next'),
                'feedback pager uses the owning record');
            $published=$queue.'&category=download&id=1&filter=published';
            check(str_contains($owner->request($published.'&page=2'),'Five stars') && str_contains($owner->request($published),'Next'),
                'moderation pager retains record and status filters');
            $entry=add('feedback',['event'=>1,'author'=>2,'body'=>'Event comment before closing','kind'=>'comment','created'=>time()]);
            query('UPDATE events SET hidden=1 WHERE id=1');
            $owner->action('feedback-moderate',['id'=>$entry]+$approve,403);
            $guest->request($event,null,404);
            query("UPDATE collections SET access='admin' WHERE id=1");
            $writer->request($download,null,404);
            $writer->action('feedback-download',['id'=>1,'body'=>'Category closed'],404);
        });
        verifyDatabase();
        echo "Feedback staging, moderation, ratings, access, pagination and publishing checks passed.\n";
    } finally {
        $db=$previous;
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-feedback-'.bin2hex(random_bytes(12));
    ensure(mkdir($dir,0700),'Cannot create isolated feedback fixture.');
    try {feedbackTests($dir);echo "PASS $checks assertions.\n";}
    finally {clearTestDir($dir);}
}
