<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/StatusImport.php';

function statusImportChecks(string $dir): void {
    $sql=<<<'SQL'
INSERT INTO demo_core_applications (app_directory,app_version) VALUES ('core','VERSION.0');
INSERT INTO demo_core_member_status_replies (reply_id,reply_status_id,reply_member_id,reply_date,reply_content,reply_approved) VALUES
 (40,10,91,1610000000,'<p>Archived reply</p>',1),(41,11,91,1610000001,'Missing parent',1),(42,10,91,1610000002,'Private reply',0);
INSERT INTO demo_core_member_status_updates (status_id,status_member_id,status_date,status_content,status_is_locked,status_author_id,status_approved) VALUES
 (10,91,1600000000,'<p>Old <b>greeting</b><img src="omitted.jpg"></p>',1,92,1),
 (11,91,1600000001,'Private update',0,91,0),(12,91,1600000002,'Unknown author',0,3,1),
 (13,91,1600000003,'No author',0,0,1);
SQL;
    foreach ([4,5] as $version) {
        $path=$dir.'/updates'.$version.'.sql'.($version===5?'.gz':'');
        $data=str_replace('VERSION',(string)$version,$sql);
        file_put_contents($path,$version===5?gzencode($data):$data);
        $report=importStatuses($version,$path,'demo_');
        check($report['updates']===1 && $report['replies']===1 && $report['not_approved']===2 &&
            $report['invalid']===1 && $report['unmapped_members']===1 && $report['unmapped_parents']===1,
            'Version '.$version.' update projection reports eligibility');
        check(!value('SELECT count(*) FROM status_updates') && !value('SELECT count(*) FROM status_replies'),'Preview leaves no drafts');
        rejects(fn()=>importStatuses($version,$path,'other_'),'No supported');
        rejects(fn()=>importStatuses($version===4?5:4,$path,'demo_'),'does not match');
    }
    $applied=importStatuses(5,$path,'demo_',true);
    check($applied['status']==='applied' && $applied['updates']===1 && $applied['replies']===1,'Apply status import');
    $parent=one('SELECT * FROM status_updates WHERE source_id=10');
    check($parent['profile']===2 && $parent['author']===3 && $parent['locked']===1 && $parent['state']==='draft' &&
        $parent['body']==='Old greeting','Mapped profile and separate author, plain text, lock and draft');
    check(value("SELECT count(*) FROM status_replies WHERE parent=1 AND author=2 AND state='draft'")===1,'Independent reply draft');
    check(importStatuses(5,$path,'demo_',true)['already_staged']===2,'Repeated import skips already staged items');
}

function statusTests(string $dir): void {
    global $db;
    $previous=$db??null;
    $site=$dir.'/statuses-'.bin2hex(random_bytes(8));
    ensure(mkdir($site.'/private',0700,true),'Cannot create update fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off',
        'CX_CHALLENGE_LOGIN'=>null,'CX_UPLOADS'=>null,'CX_DOWNLOADS'=>null,'CX_SCREENSHOTS'=>null,'CX_ATTACHMENT_DIR'=>null] as $key=>$value) {
        $restore[$key]=getenv($key);
        putenv($value===null?$key:$key.'='.$value);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Writer'=>'member','Reader'=>'member','Helper'=>'moderator'] as $name=>$role) {
            add('users',['name'=>$name,'role'=>$role,'email'=>strtolower($name).'@example.test',
                'password'=>$hash,'joined'=>time()]);
        }
        foreach ([91=>2,92=>3] as $source=>$local) add('legacy',['kind'=>'members','source_id'=>$source,'local_id'=>$local,'original'=>'{}']);
        statusImportChecks($site);
        withServer($site,static function(string $origin) use ($password): void {
            $login=static function(string $name) use ($origin,$password): TestClient {
                $client=new TestClient($origin);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request('?p=statuses');
                return $client;
            };
            $guest=new TestClient($origin);
            $owner=$login('owner');
            $writer=$login('writer');
            $reader=$login('reader');
            $helper=$login('helper');
            $feed='?p=statuses';
            $review='?p=status-review';
            $imported='?p=status&id=1';
            $native='?p=status&id=2';
            $profile='?p=member&id=2';
            $guest->request($feed,null,403);
            $guest->request($imported,null,403);
            $writer->request($review,null,403);
            $helper->request($review,null,403);
            foreach ([$reader,$writer,$owner] as $visitor) {
                $visitor->request($imported,null,404);
                check(!str_contains($visitor->request($feed.'&filter=mine'),'Old greeting') &&
                    !str_contains($visitor->request($profile),'Old greeting'),'Imported drafts stay out of profiles and authored lists');
            }
            check(str_contains($owner->request($review.'&filter=draft'),'Old greeting') &&
                str_contains($owner->request($review.'&filter=draft&from=reply'),'Archived reply'),'Separate administrator review queues');
            $decision=['id'=>1,'revision'=>1,'kind'=>'update','decision'=>'published'];
            $writer->action('status-review',$decision,403);
            $owner->action('status-review',['kind'=>'reply']+$decision,409);
            $owner->action('status-review',$decision);
            $visible=$writer->request($imported);
            check(str_contains($visible,'Old greeting') && !str_contains($visible,'Archived reply') &&
                !str_contains($visible,'name="body"'),'Published update keeps replies private and lock effective');
            $owner->action('status-review',['kind'=>'reply']+$decision);
            check(str_contains($helper->request($imported),'Archived reply'),'Explicit parent and reply approvals');
            check(!str_contains($guest->request($profile),'Old greeting'),'Profile embed never discloses updates to guests');
            $reader->action('status-reply',['id'=>1,'revision'=>2,'body'=>'Closed thread'],403);
            $helper->action('status-lock',['id'=>1,'revision'=>2],403);
            $writer->action('status-lock',['id'=>1,'revision'=>2]);
            $reader->action('status-lock',['id'=>1,'revision'=>2],409);
            $reader->action('status-post',['id'=>2,'body'=>'Wrong profile'],403);
            $writer->request('',['action'=>'status-post','body'=>'No token'],403);
            $writer->action('status-post',['body'=>'Today & <tomorrow>']);
            check($writer->location==='?p=statuses&filter=mine' && str_contains($writer->request($writer->location),'Today &amp; &lt;tomorrow&gt;'),
                'Native posting defaults to review and escapes text');
            $writer->action('status-post',['body'=>'Today & <tomorrow>'],409);
            $reader->request($native,null,404);
            $owner->action('status-review',['id'=>2]+$decision);
            $owner->action('status-review',['id'=>2]+$decision,422);
            check(str_contains($reader->request($profile),'Today &amp; &lt;tomorrow&gt;'),'Published updates appear on member profiles');
            $reader->action('status-reply',['id'=>2,'body'=>'Waiting reply','revision'=>2]);
            check(str_contains($reader->location,'#status-reply-2') && str_contains($reader->request($native),'Waiting reply') &&
                !str_contains($writer->request($native),'Waiting reply'),'Only the sender sees their own pending reply');
            $owner->action('status-review',['id'=>2,'kind'=>'reply','decision'=>'rejected']+$decision);
            check(!str_contains($reader->request($native),'Waiting reply'),'Rejected replies removed from conversations');
            $owner->action('status-review',['id'=>2,'kind'=>'reply','revision'=>2]+$decision);
            check(str_contains($writer->request($native),'Waiting reply'),'Administrator can restore a rejected reply');
            query('UPDATE users SET public_stats=0 WHERE id=3');
            $writer->request($imported,null,404);
            check(!str_contains($writer->request($native),'Waiting reply'),'Author privacy applies to replies independently');
            $reader->action('status-post',['body'=>'Private profile'],403);
            query('UPDATE users SET public_stats=1 WHERE id=3');
            foreach (['blocked=1','listed=0','public_stats=0'] as $rule) {
                query('UPDATE users SET '.$rule.' WHERE id=2');
                $reader->request($imported,null,404);
                $reader->request($native,null,404);
                check(!str_contains($reader->request($feed),'Old greeting'),'Profile privacy hides updates in the feed');
                query('UPDATE users SET blocked=0,listed=1,public_stats=1 WHERE id=2');
            }
            $owner->action('status-settings',['revision'=>1,'enabled'=>'on','replies'=>'on']);
            for ($i=0;$i<19;$i++) add('status_replies',['parent'=>2,'author'=>2,'body'=>'Published '.$i,
                'created'=>time()-1,'updated'=>time(),'state'=>'published']);
            $reader->action('status-reply',['id'=>2,'revision'=>2,'body'=>'Page two']);
            check(str_contains($reader->location,'&page=2#status-reply-22') &&
                str_contains($reader->request($reader->location),'Page two'),'Posting jumps to the correct visible page and anchor');
            $writer->action('status-hide',['id'=>22,'kind'=>'reply','revision'=>1]);
            $reader->action('status-hide',['id'=>2,'kind'=>'update','revision'=>2],403);
            $writer->action('status-hide',['id'=>2,'kind'=>'update','revision'=>2]);
            $reader->request($native,null,404);
            $owner->action('status-settings',['revision'=>2]);
            $reader->request($feed,null,404);
            $owner->request($review);
            check(!str_contains($reader->request($profile),'Old greeting'),'Feature switch disables profile embedding');
        });
        verifyDatabase();
        echo "Member update import, privacy, reply paging and review checks passed.\n";
    } finally {
        $db=$previous;
        foreach ($restore as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-statuses-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create temporary update directory.');
    try {
        statusTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
