<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/GroupLimits.php';
require_once __DIR__.'/Actions.php';

// Synthetic SQLite data and, when the public files are built, a loopback-only
// client. Explicit calendar instants keep the reset tests independent of today.
function groupQuotaTests(string $dir): void {
    global $db,$me,$admin;
    $old=[$db??null,$me??null,$admin??false,$_SESSION??[],$_POST,$_SERVER];
    $site=$dir.'/quota-'.bin2hex(random_bytes(10));
    ensure(mkdir($site,0700),'Cannot create quota fixture.');
    $env=[];
    foreach (['CX_DATA'=>$site,'CX_DB_DRIVER'=>'sqlite','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,
        'CX_SECURITY_PROFILE'=>'standard','CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null,'CX_AUDIT_KEY'=>null] as $key=>$new) {
        $env[$key]=getenv($key);
        putenv($new===null?$key:$key.'='.$new);
    }
    try {
        $db=connect(true);
        $password=bin2hex(random_bytes(20));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Reader'=>'member','Other'=>'member'] as $name=>$role)
            add('users',compact('name','role')+['email'=>strtolower($name).'@example.test','password'=>$hash,'joined'=>1]);
        foreach (['Regular','Secondary'] as $name) add('teams',compact('name'));
        add('membership',['user'=>2,'team'=>1,'main'=>1]);
        add('membership',['user'=>2,'team'=>2,'main'=>0]);
        add('boards',['name'=>'Board','access'=>'public']);
        foreach ([0,1] as $hidden)
            add('topics',compact('hidden')+['board'=>1,'title'=>'Example','author'=>2,'created'=>1,'updated'=>1]);
        foreach ([[1,2,0],[1,2,1],[2,2,0],[1,3,0]] as [$topic,$author,$hidden])
            add('posts',compact('topic','author','hidden')+['body'=>'Example','created'=>1]);
        putFile(1,'first.txt',str_repeat('A',300));
        putFile(2,'held.txt',str_repeat('B',700));
        putFile(4,'other.txt',str_repeat('C',200));
        add('collections',['name'=>'Catalog','access'=>'members']);
        $files=[];
        foreach (['A','B','C'] as $title) {
            $listing=add('downloads',compact('title')+['collection'=>1,'description'=>'Example','created'=>1,'updated'=>1]);
            $data=str_repeat($title,1024);
            $stream=fopen('php://memory','w+b');
            fwrite($stream,$data);rewind($stream);
            $files[$listing]=putObject('download',$listing,'file.txt',$stream,strlen($data),hash('sha256',$data));
            fclose($stream);
        }
        $picture=add('files',['download'=>1,'name'=>'thumb.png','bytes'=>150]);
        add('media',['file'=>$picture,'root'=>'screenshots','relative_path'=>'thumb.png','expected'=>150]);

        // Jan 31, Feb 1 and Feb 2 are Saturday, Sunday and Monday in 2026.
        $sat=quotaPeriodStarts(gmmktime(23,59,59,1,31,2026));
        $sun=quotaPeriodStarts(gmmktime(0,0,0,2,1,2026));
        $mon=quotaPeriodStarts(gmmktime(0,0,0,2,2,2026));
        check($sat['week']===$sun['week'] && $sun['week']!==$mon['week'] && $mon['week']===$mon['day'],'Monday UTC reset');
        atomic(fn()=>reserveListingSlots(3,1,null,['downloads_weekly'=>1],$sat));
        atomic(fn()=>reserveListingSlots(3,1,1,[],$sun));
        check(value('SELECT COUNT(*) FROM group_download_usage WHERE member=3')===2,'daily policy preserves an active week across group changes');
        rejects(fn()=>atomic(fn()=>reserveListingSlots(3,2,null,['downloads_weekly'=>1],$sun)),'Weekly');
        query('DELETE FROM group_download_usage');
        check($sat['month']!==$sun['month'] && $sun['month']===$sun['day'] && $sun['month']===$mon['month'],'month UTC reset');
        $slots=static fn(int $item,array $time,?int $daily=null)=>atomic(fn()=>reserveListingSlots(3,$item,$daily,
            ['downloads_weekly'=>1,'downloads_monthly'=>2],$time));
        $slots(1,$sat);$slots(1,$sat);
        rejects(fn()=>$slots(2,$sun),'Weekly');
        $slots(1,$sun);
        $slots(2,$mon);
        rejects(fn()=>$slots(3,$mon,1),'Daily');
        rejects(fn()=>$slots(3,$mon),'Weekly');
        rejects(fn()=>atomic(fn()=>reserveListingSlots(3,3,null,['downloads_monthly'=>2],$mon)),'Monthly');
        check(value('SELECT COUNT(*) FROM group_download_usage WHERE member=3 AND day>=?',[$sun['month']])===2,'distinct slots and monthly retention');
        $bytes=static fn(array $when,int $amount,array $rules)=>atomic(fn()=>reserveTransferBytes(3,$amount,$rules,$when));
        $windows=['download_day_kib'=>1,'download_week_kib'=>2,'download_month_kib'=>2];
        $bytes($sat,1024,$windows);
        rejects(fn()=>$bytes($sat,1,$windows),'this day');
        $bytes($sun,1024,$windows);
        rejects(fn()=>$bytes($sun,1,['download_week_kib'=>2]),'this week');
        $bytes($mon,1024,$windows);
        rejects(fn()=>$bytes($mon,1,['download_month_kib'=>2]),'this month');
        $counter=json_decode(setting('download_transfer_3'),true);
        check($counter===['day'=>[$mon['day'],1024],'week'=>[$mon['week'],1024],'month'=>[$sun['day'],2048]],'independent counters across resets');
        rejects(fn()=>$bytes($mon,-1,$windows),'accounting');
        rejects(fn()=>$bytes($mon,1,['download_day_kib'=>0]),'unavailable');
        query('DELETE FROM group_download_usage');

        $actor=static function(int $id):void {
            global $me,$admin;
            $me=one('SELECT * FROM users WHERE id=?',[$id]);
            $admin=$me['role']==='admin';
        };
        $base=array_fill_keys(array_keys(GROUP_LIMIT_FIELDS+POST_ATTACHMENT_FIELDS),'');
        $blank=array_fill_keys(array_keys(GROUP_QUOTA_FIELDS),'');
        $save=static function(int $team,int $rev,array $fields,bool $complete=true)use($base,$blank):void {
            global $me;
            $_POST=['id'=>(string)$team,'group_revision'=>(string)$rev]+$fields+$base+($complete?$blank:[]);
            atomic(fn()=>saveGroupLimits($team,$me['id']));
        };
        $actor(2);
        rejects(fn()=>$save(1,0,['downloads_weekly'=>'2']),'Administrator access');
        $actor(1);
        rejects(fn()=>$save(1,0,['downloads_weekly'=>'2'],false),'Incomplete group quotas');
        foreach (GROUP_QUOTA_FIELDS as $field=>[$label,$max]) {
            rejects(fn()=>$save(1,0,[$field=>(string)($max+1)]),'whole number');
            check(decodeGroupQuotas(json_encode([$field=>$max]))===[$field=>$max],'valid maximum for '.$field);
        }
        foreach (['01','-1','1e3','1.5'] as $invalid) rejects(fn()=>$save(1,0,['attachment_kib'=>$invalid]),'whole number');
        rejects(fn()=>decodeGroupQuotas('{"attachment_kib":"2"}'),'Review');
        rejects(fn()=>decodeGroupQuotas('{"other":1}'),'Invalid');
        check(!value('SELECT count(*) FROM group_limits') && !setting('group_quota_1'),'invalid admin forms roll back');
        $first=['download_min_posts'=>'1','downloads_weekly'=>'2','downloads_monthly'=>'3','download_day_kib'=>'3',
            'attachment_mib'=>'1','attachment_storage_mib'=>'1','attachment_kib'=>'2048','attachment_count'=>'2'];
        $second=['download_min_posts'=>'2','downloads_weekly'=>'1','downloads_monthly'=>'4','download_day_kib'=>'1',
            'attachment_kib'=>'450','attachment_total_kib'=>'768','attachment_storage_kib'=>'850'];
        $save(1,0,$first);
        $save(2,0,$second);
        rejects(fn()=>$save(2,0,[]),'Group limits changed');
        $save(2,1,[],false);
        $rules=groupQuotasFor(2);
        check($rules['download_min_posts']===2 && $rules['downloads_weekly']===1 && $rules['downloads_monthly']===3 &&
            $rules['download_day_kib']===1,'highest post requirement and lowest caps across memberships');
        check(!groupQuotasFor(0) && !groupQuotasFor(3),'guest and unassigned member have no rules');
        $uploads=postUploadLimits(2);
        check($uploads['bytes']===450*1024 && $uploads['total']===768*1024,'exact per-file and combined KiB limits');
        check($uploads['retained']===850*1024-1000,'storage includes hidden files and excludes other members');
        $save(2,2,['attachment_kib'=>'0']+$second);
        check(postUploadLimits(2)['count']===0,'zero file allowance blocks attachments');
        $save(2,3,['attachment_total_kib'=>'0']+$second);
        check(postUploadLimits(2)['count']===0,'zero post allowance blocks attachments');
        $save(2,4,['attachment_storage_kib'=>'0']+$second);
        check(postUploadLimits(2)['count']===0,'zero storage blocks attachments');
        $save(2,5,$second);

        $actor(2);
        $a=fileFor($files[1]);$b=fileFor($files[2]);
        foreach (['HEAD','POST'] as $method) {
            $_SERVER['REQUEST_METHOD']=$method;
            reserveGroupDownload($a);
        }
        $_SERVER['REQUEST_METHOD']='GET';
        reserveGroupDownload(fileFor($picture));
        rejects(fn()=>reserveGroupDownload($a),'2 published posts');
        check(!setting('download_transfer_2') && !value('SELECT count(*) FROM group_download_usage'),'no charges for metadata, non-GET or unmet post count');
        add('posts',['author'=>2,'topic'=>1,'hidden'=>0,'body'=>'Second published reply','created'=>4]);
        reserveGroupDownload($a,300);
        reserveGroupDownload($a,300);
        rejects(fn()=>reserveGroupDownload($b,1),'Weekly');
        rejects(fn()=>reserveGroupDownload($a,425),'allowance reached');
        check(json_decode(setting('download_transfer_2'),true)['day'][1]===600 && value('SELECT count(*) FROM group_download_usage')===1,
            'retries count actual bytes once per request and keep one slot');
        reserveGroupDownload($a,424);
        rejects(fn()=>reserveGroupDownload($a,1),'allowance reached');
        $actor(1);
        $save(2,6,['downloads_weekly'=>'0']+$second);
        $actor(2);
        rejects(fn()=>reserveGroupDownload($a),'unavailable');
        $actor(1);
        $save(2,7,[]);
        check(!setting('group_quota_2') && groupQuotasFor(2)['download_min_posts']===1,'cleared settings inherit');
        check(postUploadLimits(2)['bytes']===1048576,'smaller MiB limit wins');
        $save(2,8,['downloads_weekly'=>'2']+$second);
        $actor(2);
        rejects(fn()=>reserveGroupDownload($b),'allowance reached');
        check(!value('SELECT 1 FROM group_download_usage WHERE listing=2'),'byte denial rolls back new slot');
        query('DELETE FROM group_download_usage');
        query("DELETE FROM settings WHERE name='download_transfer_2'");
        reserveGroupDownload($a);
        check(json_decode(setting('download_transfer_2'),true)['day'][1]===1024,'whole package defaults to file size');
        query('DELETE FROM group_download_usage');
        query("DELETE FROM settings WHERE name='download_transfer_2'");

        if (is_file(__DIR__.'/public/index.php')) {
            withServer($site,static function(string $baseUrl)use($password,$files,$base,$blank,$second) {
                $login=static function(string $name)use($password,$baseUrl):TestClient {
                    $c=new TestClient($baseUrl);
                    $c->request('?p=login');
                    $c->action('login',['email'=>$name.'@example.test','password'=>$password]);
                    $c->request('?p=settings');
                    return $c;
                };
                $owner=$login('owner');$reader=$login('reader');
                $page=$owner->request('?p=group-limits&id=2');
                foreach (array_keys($blank) as $key) check(str_contains($page,'name="'.$key.'"'),'quota form includes '.$key);
                $form=['id'=>2,'group_revision'=>9]+$second+$blank+$base;
                $reader->action('group-limits-save',$form,403);
                $owner->action('group-limits-save',$form);
                $owner->action('group-limits-save',$form,409);
                $path='?p=file&id='.$files[1];
                $reader->request($path,null,416,'1024-1030');
                check(!setting('download_transfer_2'),'invalid range is free');
                check($reader->request($path,null,206,'512-1023')===str_repeat('A',512),'range uses length, not offset');
                check($reader->request($path,null,206,'512-1023')===str_repeat('A',512),'repeated range reaches exact cap');
                $reader->request($path,null,429,'0-0');
                check(stripos($reader->headers,'Content-Range:')===false && stripos($reader->headers,'Content-Disposition:')===false,
                    'transfer denial clears binary headers');
                check(json_decode(setting('download_transfer_2'),true)['day'][1]===1024,'HTTP retry byte accounting');
            });
        }
        verifyDatabase();
        echo "Group quota windows, post eligibility, precise sizes and transfer accounting passed.\n";
    } finally {
        [$db,$me,$admin,$_SESSION,$_POST,$_SERVER]=$old;
        foreach ($env as $key=>$value) putenv($value===false?$key:$key.'='.$value);
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    groupQuotaTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
