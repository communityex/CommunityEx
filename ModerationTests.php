<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/Moderation.php';

function moderationTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/moderation-'.bin2hex(random_bytes(8));
    ensure(mkdir($site.'/private',0700,true),'Cannot create moderation fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off',
        'CX_CHALLENGE_LOGIN'=>null,'CX_UPLOADS'=>null,'CX_DOWNLOADS'=>null,'CX_SCREENSHOTS'=>null,
        'CX_ATTACHMENT_DIR'=>null,'CX_AUDIT_KEY'=>null,'CX_SECURITY_PROFILE'=>'standard'] as $key=>$value) {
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
        add('legacy',['kind'=>'members','source_id'=>'120','local_id'=>2,'original'=>'{}']);
        $private='Moderator-only '.bin2hex(random_bytes(8));
        $history=static function(string $dataset,int $id,array $fields): void {
            add('history',['dataset'=>$dataset,'item'=>(string)$id,'metadata'=>json_encode($fields,JSON_THROW_ON_ERROR)]);
        };
        $history('core_members_warn_logs',1,['wl_id'=>'17','wl_member'=>'120','wl_points'=>'10','wl_suspend'=>'999',
            'wl_note_member'=>'Earlier private notice','wl_note_mods'=>'<p>'.$private.'</p>','wl_date'=>'1600000000','ignored'=>'Unrelated key']);
        $history('core_members_warn_logs',2,['wl_id'=>18,'wl_member'=>3,'wl_note_mods'=>'Unmapped note']);
        $history('core_rc_reports',3,['id'=>'66','rid'=>'7','report'=>'Earlier report','date_reported'=>1600000123,'report_by'=>120]);
        $history('core_rc_reports',4,['id'=>'67','rid'=>'999','report'=>'Orphaned submission']);
        $history('core_rc_index',5,['id'=>7,'author'=>120,'content_id'=>82,'status'=>1,'first_report_date'=>1600000000]);
        $history('other_dataset',6,['id'=>7,'body'=>'Unrelated key']);
        $accounts=rows('SELECT * FROM users ORDER BY id');
        $preview=importModeration();
        check($preview['warnings']===2 && $preview['report_cases']===1 && $preview['reports']===1 &&
            $preview['unlinked_reports']===1 && $preview['unmapped_members']===1,'Recognized moderation data only');
        check(value('SELECT count(*) FROM moderation_cases')===0 && value('SELECT count(*) FROM moderation_history')===0,
            'Private history preview is reversible');
        $result=importModeration(true);
        check($result['status']==='applied' && importModeration(true)['already_staged']===4,'Moderation projection is idempotent');
        check(!value('SELECT count(*) FROM moderation_notices') && $accounts===rows('SELECT * FROM users ORDER BY id'),
            'Legacy import applies no penalties, notices or user changes');
        check(value("SELECT member FROM moderation_cases WHERE origin='warning' AND source_id=17")===2 &&
            value("SELECT member FROM moderation_cases WHERE origin='warning' AND source_id=18")===null,'Only verified legacy mappings identify a local account');
        rejects(static fn()=>add('moderation_notices',['parent'=>1,'recipient'=>2,'issued'=>1,'title'=>'Wrong type','body'=>'Never issue']),
            'FOREIGN KEY');
        withServer($site,static function(string $origin) use($password,$private): void {
            $login=static function(string $name) use($origin,$password): TestClient {
                $client=new TestClient($origin);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request('?p=warnings');
                return $client;
            };
            $owner=$login('owner');
            $writer=$login('writer');
            $reader=$login('reader');
            $helper=$login('helper');
            $guest=new TestClient($origin);
            $cases='?p=moderation';
            $notices='?p=warnings';
            $native=['recipient'=>2,'subject'=>'Private subject','note'=>$private];
            $issue=['title'=>'An important note','body'=>'Please read our <guidelines>.','confirm'=>'on'];
            $guest->request($notices,null,403);
            foreach ([$guest,$writer,$reader,$helper] as $visitor) {
                $visitor->request($cases,null,403);
                $visitor->request($cases.'&id=1',null,403);
            }
            foreach ([$writer,$helper] as $visitor) {
                $visitor->action('moderation-open',$native,403);
                $visitor->action('moderation-note',['id'=>1,'revision'=>1,'note'=>'Not allowed'],403);
                check(!str_contains($visitor->request($notices),'Earlier private notice'),'Legacy warning not shown to participants');
            }
            $legacy=$owner->request($cases.'&id=1');
            check(str_contains($legacy,$private) && str_contains($legacy,'Earlier private notice') &&
                !str_contains($legacy,'Unrelated key') && !str_contains($legacy,'value="moderation-issue"'),
                'Historical case detail is allowlisted and has no issue control');
            check(str_contains($owner->request($cases.'&id=3'),'Earlier report'),'Imported report attached to its index');
            check(str_contains($owner->request($cases.'&q=Earlier%20report'),'Imported report #7'),'Search includes report material');
            $owner->action('moderation-issue',['id'=>1,'revision'=>1]+$issue,403);
            $owner->request('',['action'=>'moderation-open']+$native,403);
            $owner->action('moderation-open',['recipient'=>900]+$native,422);
            $owner->action('moderation-open',$native);
            $id=(int)value("SELECT id FROM moderation_cases WHERE origin='native'");
            check($owner->location===$cases.'&id='.$id && !value('SELECT count(*) FROM moderation_notices'),
                'Opening a native case never issues a notice');
            $revision=static fn(): int => (int)value('SELECT revision FROM moderation_cases WHERE id=?',[$id]);
            $save=static function(string $action,array $fields=[],int $status=303) use($owner,$revision,$id): void {
                $owner->action('moderation-'.$action,$fields+['id'=>$id,'revision'=>$revision()],$status);
            };
            $initial=$revision();
            $save('note',['note'=>"Owner's private decision"]);
            $save('issue',['revision'=>$initial]+$issue,409);
            $save('issue',['confirm'=>'']+$issue,422);
            $save('close',['note'=>'Private close reason']);
            $save('issue',$issue,403);
            $save('reopen',['note'=>'Private reopen reason']);
            $save('issue',$issue);
            $save('issue',$issue,409);
            $notice=$notices.'&id=1';
            foreach ([$reader,$helper,$owner] as $other) {
                $other->request($notice,null,404);
                $other->action('moderation-ack',['id'=>1],404);
            }
            $view=$writer->request($notice);
            check(str_contains($view,'Please read our &lt;guidelines&gt;.') && !str_contains($view,$private) &&
                !str_contains($view,'Private subject') && !str_contains($view,'Private close reason') && !str_contains($view,'Earlier private notice'),
                'Member sees only the explicitly issued title and escaped body');
            $writer->action('moderation-ack',['id'=>1]);
            $writer->action('moderation-ack',['id'=>1]);
            check(value("SELECT count(*) FROM moderation_history WHERE event='acknowledged'")===1 &&
                str_contains($writer->request($notice),'Acknowledged'),'Acknowledgment is private and idempotent');
            $writer->action('moderation-withdraw',['id'=>$id,'revision'=>$revision(),'note'=>'Not allowed'],403);
            $save('withdraw',['note'=>'Private withdrawal reason']);
            $writer->request($notice,null,404);
            check(!str_contains($writer->request($notices),'An important note'),'Withdrawal removes the member-facing record');
            $case=$owner->request($cases.'&id='.$id);
            check(str_contains($case,'Private withdrawal reason') && str_contains($case,'Acknowledged') &&
                str_contains($case,'Private close reason'),'Administrators retain case history');
            for ($i=0;$i<24;$i++) {
                add('moderation_cases',['origin'=>'native','member'=>2,'subject'=>"Writer's example ".$i,'created'=>2,'updated'=>2]);
                add('moderation_history',['parent'=>$id,'actor'=>1,'event'=>'note','note'=>'Page entry '.$i,'created'=>time()]);
            }
            $page=$owner->request($cases.'&filter=native&q='.rawurlencode("Writer's example").'&page=2');
            check(str_contains($page,'Writer&#039;s example 0') && !str_contains($page,'Writer&#039;s example 23'),
                'Punctuation search and case pagination');
            $log=$owner->request($cases.'&id='.$id.'&page=2');
            check(str_contains($log,$private) && !str_contains($log,'Page entry 23'),'Case history is paginated');
        });
        check(!value('SELECT sum(blocked) FROM users') && !value('SELECT sum(reputation) FROM users') &&
            !value('SELECT count(*) FROM shop_orders'),'Moderation changes no account, point or billing state');
        verifyDatabase();
        echo "Private moderation staging, notice delivery and case permission checks passed.\n";
    } finally {
        $db=$old;
        foreach ($restore as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-moderation-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create moderation fixture directory.');
    try {
        moderationTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
