<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function eventTimingTests(): void {
    $base=['start_date'=>'2024-02-29','start_time'=>'10:00','end_date'=>'','end_time'=>'11:00',
        'timezone'=>'America/New_York','recurrence'=>'yearly','repeat_every'=>'1','until_date'=>'2032-02-29'];
    $fields=static fn(array $changes=[])=>eventScheduleFields($changes+$base);
    $times=static function(array $row,string $a,string $b): array {
        $dates=[];
        foreach (eventSlots($row,$a,$b) as $slot) $dates[]=$slot['start']->format('Y-m-d H:i P');
        return $dates;
    };
    check($times($fields(),'2025-01-01','2040-01-01')===['2028-02-29 10:00 -05:00','2032-02-29 10:00 -05:00'],'leap-day series skips missing dates through its inclusive final date');
    $row=$fields(['start_date'=>'2024-01-31','recurrence'=>'monthly']);
    check($times($row,'2024-02-01','2024-05-31')===['2024-03-31 10:00 -04:00','2024-05-31 10:00 -04:00'],'month-end dates do not drift');
    $row=$fields(['recurrence'=>'weekly','repeat_every'=>'2']);
    check($times($row,'2024-02-29','2024-03-20')===['2024-02-29 10:00 -05:00','2024-03-14 10:00 -04:00'],'fortnightly schedule follows local time');
    $row=$fields(['start_date'=>'2024-03-09','start_time'=>'02:30','recurrence'=>'daily']);
    check($times($row,'2024-03-09','2024-03-11')===['2024-03-09 02:30 -05:00','2024-03-11 02:30 -04:00'],'nonexistent local time skipped during daylight saving');
    $row=$fields(['start_date'=>'2024-03-10','all_day'=>true,'recurrence'=>'none']);
    check($row['ends']-$row['starts']===23*3600,'all-day spring event ends at local midnight');
    check(!$times($row,'2024-03-11','2024-03-11'),'exclusive midnight is not an extra day');
    $row=$fields(['start_date'=>'2024-10-31','end_date'=>'2024-11-03','all_day'=>'on','recurrence'=>'yearly']);
    check(count($times($row,'2025-11-01','2025-11-02'))===1,'previous month occurrence overlaps this month');
    $row=$fields(['start_date'=>'1970-01-01','recurrence'=>'daily','until_date'=>'']);
    check(count($times($row,'2099-12-01','2099-12-31'))===31,'old daily series seeks directly to future month');
    $now=gmmktime(15,30,0,12,1,2099);
    check(nextEventSlot($row,$now)['start']->format('Y-m-d')==='2099-12-01','an ongoing event stays visible');
    check(nextEventSlot($row,$now+1800)['start']->format('Y-m-d')==='2099-12-02','ended occurrences disappear');
    foreach ([
        [['start_date'=>'2023-02-29'],'start date'],[['start_time'=>'27:13'],'start date'],
        [['start_date'=>'2024-03-10','start_time'=>'02:30'],'start date'],[['end_time'=>'09:55'],'end date'],
        [['timezone'=>'Local/Unknown'],'time zone'],[['recurrence'=>'often'],'repeat schedule'],
        [['repeat_every'=>'0'],'interval'],[['repeat_every'=>'100'],'interval'],[['until_date'=>'2023-01-01'],'final repeat'],
    ] as [$bad,$expected]) rejects(fn()=>$fields($bad),$expected);
    foreach (['http://example.test','javascript:alert(1)','https://user:pass@example.test','https://example.test/?access_token=private'] as $url) {
        check(!eventLinkValid($url),'reject unsafe event link');
    }
    check(eventLinkValid('https://example.test/visit?event=12'),'permit a safe event link');
}

function eventImportTests(): void {
    add('legacy',['kind'=>'members','source_id'=>'52','local_id'=>2,'original'=>'{}']);
    $raw=['event_id'=>'70','event_member_id'=>'52','event_title'=>'<b>Road trip</b>','event_is_anon'=>'0',
        'event_content'=>'<p>Welcome</p><script>ignored();</script><p>Directions</p>','event_start_date'=>'2010-07-10 00:00:00',
        'event_end_date'=>'2010-07-10 00:00:00','event_timezone'=>'Europe/London','event_all_day'=>'1',
        'event_approved'=>'1','event_recurring'=>'FREQ=YEARLY;INTERVAL=1;UNTIL=20500710T00000Z',
        'event_cover_photo'=>'monthly_2024_06/test.png','event_url'=>'javascript:void(0)'];
    $id=importEvent($raw);
    $row=one('SELECT * FROM events WHERE id=?',[$id]);
    check($id>0 && $row['access']==='admin' && $row['hidden']===1,'all imports are private drafts');
    check($row['author']===2 && $row['title']==='Road trip' && $row['body']==="Welcome\nDirections",'mapped member and plain text');
    check($row['url']==='' && $row['cover_path']==='monthly_2024_06/test.png','safe cover metadata only');
    check($row['recurrence']==='yearly' && $row['until_date']==='2050-07-10' && $row['review']==='','yearly rule with five time digits');
    check(count(iterator_to_array(eventSlots($row,'2049-01-01','2051-12-31')))===2,'last year included');
    check(!importEvent($raw),'duplicate import does not overwrite a reviewed event');
    foreach ([
        ['FREQ=YEARLY;INTERVAL=1;UNTIL=20500710T070000','yearly','2050-07-10'],
        ['FREQ=YEARLY;INTERVAL=1','yearly',null],
        ['RRULE:FREQ=MONTHLY;INTERVAL=3','monthly',null],
        ['FREQ=DAILY;INTERVAL=0','none',null],
        ['FREQ=MONTHLY;BYDAY=3MO','none',null],
        ['FREQ=YEARLY;UNTIL=20501350','none',null],
        ['invalid rule','none',null],
    ] as $key=>[$rule,$frequency,$until]) {
        $id=importEvent(['event_id'=>71+$key,'event_recurring'=>$rule,'event_is_anon'=>'1','event_cover_photo'=>'../secret.png']+$raw);
        $item=one('SELECT * FROM events WHERE id=?',[$id]);
        check($item['recurrence']===$frequency && $item['until_date']===$until && ($item['review']!=='')===($frequency==='none'),'recognize supported schedules and flag unsupported ones');
        check($item['author']===null && $item['cover_path']==='','anonymous authors and unsafe cover files excluded');
    }
    $id=importEvent(['event_id'=>90,'event_recurring'=>'FREQ=WEEKLY','event_recurring_end_date'=>'2029-11-04 00:00:00',
        'event_timezone'=>'Not/a/Zone','event_start_date'=>1700000000,'event_end_date'=>1700000010,'event_all_day'=>0,
        'event_content'=>'{{ unsafe expression }}','event_approved'=>0]+$raw);
    $item=one('SELECT * FROM events WHERE id=?',[$id]);
    check($item['starts']===1700000000 && $item['ends']===1700000010 && $item['until_date']==='2029-11-04','Unix times and separate expiry supported');
    check($item['body']==='' && str_contains($item['review'],'time zone') && str_contains($item['review'],'approval'),'unrecognized metadata marked for review');
    check(importEvent(['event_id'=>92,'event_start_date'=>'invalid']+$raw)===null,'invalid start remains in the original history only');
    check(importEvent(['event_id'=>['invalid']]+$raw)===null,'reject malformed identifiers');
}

function eventBackupTests(string $dir): void {
    global $db;
    foreach ([4,5] as $version) {
        $path="$dir/calendar-$version";
        $sql=sqlFixture($version,'cal_').<<<'SQL'
INSERT INTO cal_calendar_events (event_id,event_member_id,event_is_anon,event_title,event_content,event_approved,event_timezone,event_start_date,event_all_day,event_recurring,event_cover_photo,unrelated) VALUES
(210,12,0,'Summer fair','<p>Annual gathering</p>',1,'Europe/London','2020-07-10 00:00:00',1,'FREQ=YEARLY;INTERVAL=1;UNTIL=20500710T00000Z','monthly_2020_07/fair.jpg','ignore-me'),
(211,15,1,'Monthly club','Details',1,'UTC','2023-03-14 14:30:00',0,'FREQ=MONTHLY;INTERVAL=2',NULL,'ignore-me'),
(212,15,1,'Date unknown','Details',0,'UTC','0000-00-00',0,NULL,NULL,'ignore-me');
SQL;
        file_put_contents("$path.sql",$sql);
        (new Backup())->convert((string)$version,"$path.sql",$path,'cal_');
        $db=connect(true,"$path.sqlite");
        add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
        $import=new Migrator();
        $import->run($path);
        check(!value('SELECT count(*) FROM events'),"version $version preview rolls back events");
        $import->run($path,false);
        check(value("SELECT count(*) FROM history WHERE dataset='calendar_events'")===3,"version $version retains all calendar history");
        check(value("SELECT count(*) FROM events WHERE hidden=1 AND access='admin'")===2,"version $version maps valid dates to private drafts");
        $summer=one('SELECT * FROM events WHERE source_id=210');
        $club=one('SELECT * FROM events WHERE source_id=211');
        check($summer['author']===2 && $summer['cover_path']==='monthly_2020_07/fair.jpg' && $summer['until_date']==='2050-07-10',"version $version mapped author, cover metadata and yearly rule");
        check($club['author']===null && $club['recurrence']==='monthly' && $club['repeat_every']===2,"version $version respects anonymity and interval");
        check(!str_contains(file_get_contents("$path/history.jsonl"),'ignore-me'),"version $version excludes unrelated calendar fields");
        check($import->run($path,false)['status']==='already imported' && value('SELECT count(*) FROM events')===2,"version $version repeated import keeps one copy of each event");
        $db=null;
    }
}

function eventDownloadFixtures(): void {
    $public=add('collections',['name'=>'Public','access'=>'public']);
    $members=add('collections',['name'=>'Members','access'=>'members']);
    $staff=add('collections',['name'=>'Private','access'=>'admin']);
    $nested=add('collections',['name'=>'Nested','access'=>'public','parent'=>$staff]);
    foreach ([
        [$public,'Starter package',1100],[$public,'Second package',800],[$members,'Member download',2400],
        [$nested,'Admin download',3700],[$public,'Paid package',4200],[$public,'Hidden package',7600],[$public,'Missing package',8200]
    ] as [$collection,$title,$hits]) {
        $item=add('downloads',['collection'=>$collection,'title'=>$title,'description'=>'Demo','created'=>1,'updated'=>1,'hits'=>$hits,
            'hidden'=>(int)($title==='Hidden package'),'paid'=>(int)($title==='Paid package')]);
        $package=add('files',['name'=>'package.zip','download'=>$item,'bytes'=>8]);
        add('media',['file'=>$package,'root'=>'downloads','relative_path'=>'package.zip','expected'=>8,'state'=>$title==='Missing package'?'missing':'present']);
        $pic=add('files',['name'=>'screenshot.png','download'=>$item,'bytes'=>80]);
        add('media',['file'=>$pic,'root'=>'screenshots','relative_path'=>'screenshot.png','expected'=>80,'state'=>'present']);
    }
}

function eventHttpTests(string $origin,string $password): void {
    $guest=new TestClient($origin);
    $people=[];
    foreach (['admin','member','moderator'] as $role) {
        $client=new TestClient($origin);
        $client->request('?p=login');
        $client->action('login',['email'=>$role.'@example.test','password'=>$password]);
        $client->request('?p=settings');
        $people[]=$client;
    }
    [$admin,$member,$moderator]=$people;
    foreach ([$guest,$moderator,$member] as $client) {
        $client->request('?p=event-edit',null,403);
        $client->request('?p=events&filter=drafts',null,403);
        $client->request('?p=events&id=1',null,404);
        check(!str_contains($client->request('?p=events'),'Road trip'),'draft omitted from the calendar');
    }
    foreach ([$member,$moderator] as $client) $client->action('event',['id'=>1,'title'=>'Denied'],403);
    check(str_contains($admin->request('?p=events&filter=drafts'),'Road trip'),'administrator finds imported drafts');
    check(str_contains($admin->request('?p=event-edit&id=1'),'test.png'),'administrator sees private cover metadata');
    check(str_contains($admin->request('?p=event-edit'),'value="draft" selected'),'new events default to a draft');
    $admin->request('?p=event-edit&id=9999',null,404);
    $start=gmdate('Y-m-d',time()+86400*3);
    $form=['start_date'=>$start,'start_time'=>'11:00','end_time'=>'12:00','timezone'=>'UTC','recurrence'=>'yearly',
        'repeat_every'=>'1','title'=>'Public gathering','body'=>'**Details** <script>bad()</script>','url'=>'https://example.test/calendar',
        'state'=>'published','access'=>'public'];
    $admin->action('event',['url'=>'javascript:alert(1)']+$form,422);
    $admin->action('event',['start_date'=>'2024-02-31']+$form,422);
    $admin->action('event',['access'=>'groups','team'=>999]+$form,422);
    $admin->action('event',$form);
    $id=(int)value("SELECT id FROM events WHERE title='Public gathering'");
    check($id>0 && $admin->location==='?p=events&id='.$id,'new event lands on its own detail page');
    $path='?p=events&id='.$id;
    $html=$guest->request($path.'&date='.$start);
    check(str_contains($html,'<strong>Details</strong>') && !str_contains($html,'<script>bad()') && str_contains($html,'https://example.test/calendar'),'escaped details and safe links');
    $guest->request($path.'&date=2001-01-01',null,404);
    $guest->request($path.'&date=2001-02-31',null,400);
    $month='?p=events&view=month&month='.substr($start,0,7);
    $html=$guest->request($month);
    check(str_contains($html,'Public gathering') && str_contains($html,'rel="prev"') && str_contains($html,'rel="next"') && str_contains($html,'name="month"'),'calendar navigation and agenda');
    $guest->request('?p=events&view=month&month=2026-13',null,400);
    check(str_contains($guest->request(),'Public gathering'),'upcoming calendar panel');
    $admin->action('event',['id'=>$id,'revision'=>1,'access'=>'groups','team'=>1]+$form);
    $admin->action('event',['id'=>$id,'revision'=>1]+$form,409);
    foreach ([$guest,$moderator,$admin,$member] as $client) {
        $allowed=$client===$member || $client===$admin;
        $client->request($path,null,$allowed?200:404);
        foreach (['','?p=events',$month] as $where) check(str_contains($client->request($where),'Public gathering')===$allowed,'group audience across panels, list and month');
    }
    $admin->action('event',['id'=>$id,'revision'=>2,'access'=>'members']+$form);
    $guest->request($path,null,404);
    $moderator->request($path);
    $admin->action('event',['id'=>$id,'revision'=>3,'state'=>'draft']+$form);
    $member->request($path,null,404);
    check(!str_contains($guest->request(),'Public gathering') && str_contains($admin->request($path),'Administrator preview'),'unpublishing removes a public event');
    $admin->action('event',['id'=>$id,'revision'=>4,'all_day'=>'on','end_date'=>$start]+$form);
    check(str_contains($guest->request($path),'All day'),'administrator can republish as an all-day series');
    check(value('SELECT revision FROM events WHERE id=?',[$id])===5,'stale edit did not replace a newer revision');
    foreach ([$guest,$member,$admin] as $client) {
        $html=$client->request();
        check(str_contains($html,'Member Statistics') && str_contains($html,'Newest visible') && !str_contains($html,'Private profile') && !str_contains($html,'Blocked profile'),'newest member respects profile choices');
        check(str_contains($html,'Starter package') && str_contains($html,'Second package') && strpos($html,'Starter package')<strpos($html,'Second package'),'download ranking');
        check(str_contains($html,'Member download')===($client!==$guest) && str_contains($html,'Admin download')===($client===$admin),'download audiences include ancestor category');
        check(!str_contains($html,'Paid package') && !str_contains($html,'Hidden package') && !str_contains($html,'Missing package'),'restricted files never enter rankings');
        check(str_contains($html,'?p=preview&amp;id=2') && !str_contains($html,'?p=preview&amp;id=10'),'authorized screenshot links only');
    }
}

function eventsTests(string $dir): void {
    global $db;
    require_once __DIR__.'/Events.php';
    $original=$db??null;
    $site=$dir.'/calendar';
    ensure(mkdir($site.'/private/sessions',0700,true),'Cannot create event test folder.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_HTTPS'=>null,'CX_LOCAL_ONLY'=>'1','CX_DOWNLOADS'=>null,'CX_SCREENSHOTS'=>null,
        'CX_UPLOADS'=>null,'CX_CAPTCHA_MODE'=>'off','CX_CAPTCHA_LOGIN'=>null] as $key=>$path) {
        $restore[$key]=getenv($key);
        putenv($path===null?$key:$key.'='.$path);
    }
    try {
        eventTimingTests();
        eventBackupTests($site);
        $db=connect(true);
        $password=bin2hex(random_bytes(16));
        $hash=passwordFor($password);
        foreach (['admin','member','moderator'] as $role) {
            add('users',['name'=>$role,'email'=>$role.'@example.test','password'=>$hash,'role'=>$role,'joined'=>1]);
        }
        add('users',['name'=>'Newest visible','joined'=>1000]);
        add('users',['name'=>'Private profile','joined'=>1100,'listed'=>0]);
        add('users',['name'=>'Blocked profile','joined'=>1200,'blocked'=>1]);
        add('teams',['name'=>'Community team']);
        add('membership',['user'=>2,'team'=>1]);
        eventImportTests();
        eventDownloadFixtures();
        withServer($site,fn(string $origin)=>eventHttpTests($origin,$password));
        $log=file_get_contents($site.'/server.log');
        check(!preg_match('/PHP (Warning|Fatal|Deprecated|Notice)|CommunityEx: /',$log),'calendar server log clean');
        verifyDatabase();
        echo "Event calendar and sidebar checks passed.\n";
    } finally {
        $db=$original;
        foreach ($restore as $key=>$path) putenv($path===false?$key:$key.'='.$path);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-events-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create isolated test folder.');
    try {
        eventsTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {
        clearTestDir($dir);
    }
}
