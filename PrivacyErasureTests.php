<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

// The erasure operator needs no migration key. Treat the staged value as opaque
// and check that even a replacement with the same count invalidates approval.
function privacyErasureImportedLoginTests(): void {
    $now=time();
    $addMember=static function(string $name) use($now): int {
        $email=$name.'@example.test';
        $id=add('users',['name'=>$name,'joined'=>$now,'email'=>$email]);
        add('legacy',['kind'=>'members','source_id'=>'synthetic-'.$id,'local_id'=>$id,
            'original'=>json_encode(['email'=>$email],JSON_THROW_ON_ERROR)]);
        return $id;
    };
    $uid=$addMember('ImportedReader');
    $other=$addMember('ImportedNeighbor');
    $case=add('privacy_cases',['user'=>$uid,'kind'=>'deletion','status'=>'review','verified'=>1,
        'verified_by'=>1,'verified_at'=>$now,'verified_version'=>1,'created'=>$now,'updated'=>$now]);
    $stage=static fn(int $id)=>add('import_credentials',['user'=>$id,'version'=>1,'expires'=>$now+3600,
        'sealed'=>'synthetic-sealed-'.bin2hex(random_bytes(12))]);
    $grant=static fn(int $id)=>one('SELECT * FROM import_credentials WHERE user=?',[$id]);
    $empty=privacyErasure($case);
    $stage($uid);
    rejects(fn()=>privacyErasure($case,true,$empty['confirmation']),'changed preview');
    $preview=privacyErasure($case);
    check($empty['remove']['import_credentials']===0 && $preview['remove']['import_credentials']===1 &&
        !str_contains(json_encode($preview,JSON_THROW_ON_ERROR),'synthetic-sealed-'),'preview reports only the staged login count');
    query('UPDATE import_credentials SET sealed=? WHERE user=?',['synthetic-sealed-replacement',$uid]);
    rejects(fn()=>privacyErasure($case,true,$preview['confirmation']),'changed preview');
    $token=privacyErasure($case)['confirmation'];
    query('UPDATE import_credentials SET expires=expires-1 WHERE user=?',[$uid]);
    rejects(fn()=>privacyErasure($case,true,$token),'changed preview');
    $token=privacyErasure($case)['confirmation'];
    query('DELETE FROM import_credentials WHERE user=?',[$uid]);
    rejects(fn()=>privacyErasure($case,true,$token),'changed preview');
    $stage($uid);
    $preview=privacyErasure($case);
    configure("am:member-flags:$uid",'NZ');
    configure("am:member-flags:$other",'GB');
    rejects(fn()=>privacyErasure($case,true,$preview['confirmation']),'changed preview');
    $preview=privacyErasure($case);
    configure("am:member-flags:$uid",'DE');
    rejects(fn()=>privacyErasure($case,true,$preview['confirmation']),'changed preview');
    $preview=privacyErasure($case);
    $before=$grant($uid);
    $stage($other);
    $unrelated=$grant($other);
    $key=getenv('CX_AUDIT_KEY');
    putenv('CX_AUDIT_KEY=invalid-synthetic-key');
    try {
        rejects(fn()=>privacyErasure($case,true,$preview['confirmation']),'Audit key unavailable');
        check($before!==null && $grant($uid)===$before,'failed erasure restores the staged login');
    } finally {
        putenv($key===false?'CX_AUDIT_KEY':'CX_AUDIT_KEY='.$key);
    }
    $result=privacyErasure($case,true,$preview['confirmation']);
    check($result['remove']['addon_preferences']===1 && !value('SELECT 1 FROM settings WHERE name=?',["am:member-flags:$uid"])
        && value('SELECT value FROM settings WHERE name=?',["am:member-flags:$other"])==='GB','only the erased member loses add-on preferences');
    check($result['remove']['import_credentials']===1 && !str_contains(json_encode($result,JSON_THROW_ON_ERROR),'synthetic-sealed-'),
        'application reports the count without the sealed login');
    check($grant($uid)===null && $unrelated!==null && $grant($other)===$unrelated,'only the reviewed account loses its staged login');
}

function privacyErasureTests(string $dir): void {
    global $db;
    require_once __DIR__.'/PrivacyErasure.php';
    $previous=$db??null;
    $root=$dir.'/synthetic-anonymization-'.bin2hex(random_bytes(10));
    ensure(mkdir($root,0700),'Cannot create empty anonymization fixture.');
    $key=bin2hex(random_bytes(32));
    $env=[];
    foreach (['CX_DATA'=>$root,'CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null,
        'CX_ERASURE_HOLD'=>null,'CX_ERASURE_CONFIRM'=>null,'CX_PASSWORD_IMPORT_KEY'=>null,
        'CX_SECURITY_PROFILE'=>'standard','CX_AUDIT_KEY'=>$key] as $name=>$val) {
        $env[$name]=getenv($name);
        putenv($val===null?$name:$name.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        ensure(realpath(one('PRAGMA database_list')['file'])===realpath($root.'/community.sqlite'),'Wrong synthetic test database.');
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        $now=time();
        foreach (['Owner'=>'admin','Reader'=>'member','Helper'=>'moderator','Neighbor'=>'member','Manager'=>'admin'] as $name=>$role) {
            add('users',['name'=>$name,'role'=>$role,'joined'=>$now,'bio'=>'Synthetic profile','email'=>strtolower($name).'@example.test','password'=>$hash]);
        }
        $case=static fn(int $uid,string $kind='deletion')=>add('privacy_cases',['user'=>$uid,'kind'=>$kind,'status'=>'review',
            'verified'=>1,'verified_by'=>1,'verified_at'=>$now,'verified_version'=>1,'created'=>$now,'updated'=>$now]);
        $id=$case(2);
        $other=$case(4);
        $access=$case(2,'access');
        foreach ([1,3,5] as $staff) {
            $number=$case($staff);
            rejects(fn()=>privacyErasure($number),'staff accounts');
        }
        rejects(fn()=>privacyErasure($access),'verified deletion request');
        rejects(fn()=>privacyErasure(999),'verified deletion request');
        query('UPDATE privacy_cases SET verified=0 WHERE id=?',[$id]);
        rejects(fn()=>privacyErasure($id),'verified deletion request');
        query('UPDATE privacy_cases SET verified=1,verified_version=3 WHERE id=?',[$id]);
        rejects(fn()=>privacyErasure($id),'verified deletion request');
        query('UPDATE privacy_cases SET verified_version=1 WHERE id=?',[$id]);
        query('UPDATE users SET blocked=1 WHERE id=1');
        rejects(fn()=>privacyErasure($id),'active administrator');
        query('UPDATE users SET blocked=0 WHERE id=1');
        putenv('CX_ERASURE_HOLD=1');
        rejects(fn()=>privacyErasure($id),'retention hold');
        putenv('CX_ERASURE_HOLD');
        add('boards',['name'=>'General','access'=>'public']);
        add('topics',['board'=>1,'author'=>2,'title'=>'Historical topic','created'=>$now,'updated'=>$now]);
        add('posts',['topic'=>1,'author'=>2,'body'=>'Historical contribution','created'=>$now]);
        add('threads',['title'=>'Private thread','updated'=>$now]);
        foreach ([2,4] as $uid) add('participants',['thread'=>1,'user'=>$uid]);
        add('messages',['thread'=>1,'author'=>2,'body'=>'Private history','created'=>$now]);
        add('files',['name'=>'photo.png','avatar'=>2,'bytes'=>123]);
        add('legacy',['kind'=>'members','source_id'=>'44','local_id'=>2,'original'=>'{"name":"Archived identity"}']);
        withServer($dir,function(string $base) use($password,$key,$root,$id,$other,$access) {
            $login=static function(string $name) use($base,$password): TestClient {
                $client=new TestClient($base);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request('?p=settings');
                return $client;
            };
            $member=$login('reader');
            $admin=$login('owner');
            foreach ([2,4] as $uid) {
                add('two_step',['user'=>$uid,'secret'=>'synthetic-secret-'.$uid]);
                add('recovery_codes',['user'=>$uid,'digest'=>hash('sha256','synthetic-'.$uid)]);
                add('activation_requests',['user'=>$uid,'ticket'=>'synthetic-ticket-'.$uid,'address_hash'=>'synthetic','expires'=>time()+300]);
            }
            $unrelated=one('SELECT * FROM users WHERE id=4');
            $before=one('SELECT * FROM users WHERE id=2');
            rejects(fn()=>privacyErasure($id,true),'CX_ERASURE_CONFIRM');
            $preview=privacyErasure($id);
            check($preview['status']==='preview' && $preview['account_id']===2 && $preview['case_id']===$id &&
                $preview['remove']===['addon_preferences'=>0,'activation_requests'=>1,'import_credentials'=>0,'authenticators'=>1,'recovery_codes'=>1] &&
                $preview['retained_examples_for_review']['posts']===1 && $preview['retained_examples_for_review']['private_messages']===1,
                'preview counts core credentials and retained material');
            $report=json_encode($preview,JSON_THROW_ON_ERROR);
            foreach (['reader@example.test','Synthetic profile','Reader','synthetic-secret','synthetic-ticket','Archived identity','Private history'] as $private)
                check(!str_contains($report,$private),'preview omits private details');
            check(is_file($root.'/privacy-confirmation.key') && one('SELECT * FROM users WHERE id=2')===$before &&
                value('SELECT count(*) FROM activation_requests')===2,'preview leaves database unchanged');
            $token=$preview['confirmation'];
            rejects(fn()=>privacyErasure($other,true,$token),'changed preview');
            rejects(fn()=>privacyErasure($id,true,'0000000000'.substr($token,10)),'changed preview');
            query('UPDATE privacy_cases SET legal_hold=1 WHERE id=?',[$access]);
            rejects(fn()=>privacyErasure($id,true,$token),'hold is active');
            query('UPDATE privacy_cases SET legal_hold=0,revision=revision+1 WHERE id=?',[$access]);
            rejects(fn()=>privacyErasure($id,true,$token),'changed preview');
            $token=privacyErasure($id)['confirmation'];
            query("UPDATE users SET bio='Updated profile' WHERE id=2");
            rejects(fn()=>privacyErasure($id,true,$token),'changed preview');
            $token=privacyErasure($id)['confirmation'];
            query("UPDATE privacy_cases SET notes='New review',revision=revision+1 WHERE id=?",[$id]);
            rejects(fn()=>privacyErasure($id,true,$token),'changed preview');
            $token=privacyErasure($id)['confirmation'];
            query("UPDATE activation_requests SET address_hash='changed' WHERE user=2");
            rejects(fn()=>privacyErasure($id,true,$token),'changed preview');
            $token=privacyErasure($id)['confirmation'];
            query("UPDATE users SET role='moderator' WHERE id=2");
            rejects(fn()=>privacyErasure($id,true,$token),'staff accounts');
            query("UPDATE users SET role='member' WHERE id=2");

            // A missing strict-mode logging key must roll back both the account
            // changes and removal of credentials, even after SQL updates ran.
            putenv('CX_SECURITY_PROFILE=restricted');
            putenv('CX_AUDIT_KEY');
            rejects(fn()=>privacyErasure($id,true,$token),'Audit key unavailable');
            check(value('SELECT email FROM users WHERE id=2')==='reader@example.test' && value('SELECT count(*) FROM two_step')===2 &&
                !value('SELECT 1 FROM audit WHERE event=?',[privacyAnonymizationEvent($id,2)]),'audit failure rolls back anonymization');
            putenv('CX_AUDIT_KEY='.$key);
            $result=privacyErasure($id,true,$token);
            putenv('CX_SECURITY_PROFILE=standard');
            check($result['status']==='core account anonymized' && $result['manual_review_required'] &&
                !isset($result['confirmation']),'application reports manual follow-up without token');
            $subject=one('SELECT * FROM users WHERE id=2');
            check($subject['password']===null && $subject['email']===null && $subject['bio']==='' &&
                $subject['version']===2 && $subject['blocked']===1 && !$subject['listed'] && !$subject['public_stats'] &&
                !$subject['seen'] && !$subject['joined'] && str_starts_with($subject['name'],'Former member '),
                'identity reset and session version revoked');
            foreach (['activation_requests','recovery_codes','two_step'] as $table)
                check(!value("SELECT count(*) FROM $table WHERE user=2") && value("SELECT count(*) FROM $table WHERE user=4")===1,
                    'only subject credentials removed from '.$table);
            check(one('SELECT * FROM users WHERE id=4')===$unrelated && value('SELECT body FROM posts')==='Historical contribution' &&
                value('SELECT body FROM messages')==='Private history' && value('SELECT count(*) FROM participants')===2 &&
                value('SELECT count(*) FROM files WHERE avatar=2')===1 && str_contains(value('SELECT original FROM legacy'),'Archived identity'),
                'unrelated accounts, participation, files, private history and import archive retained');
            check(value("SELECT count(*) FROM security_events WHERE event='privacy-erasure' AND actor=0 AND reference=?",[$id])===1 &&
                Assurance::verify()['verified_events']>0,'anonymization event sealed in strict mode');
            $request=one('SELECT c.*,u.version,u.blocked FROM privacy_cases c JOIN users u ON u.id=c.user WHERE c.id=?',[$id]);
            check($request['status']==='review' && $request['revision']===3 && privacyAnonymized($request) && !privacyVerified($request),
                'case remains pending manual review and verification cannot be reused');
            rejects(fn()=>privacyErasure($id,true,$token),'verified deletion request');
            $member->request('?p=settings',null,403);
            $admin->request('?p=privacy-admin&id='.$id);
            $finish=['id'=>$id,'revision'=>3,'decision'=>'complete','response'=>'Separate delivery arranged'];
            $admin->action('privacy-case',$finish,422);
            $admin->action('privacy-case',['residual_reviewed'=>'on']+$finish);
            check(value('SELECT status FROM privacy_cases WHERE id=?',[$id])==='completed',
                'separate administrator review closes only the verified anonymization case');
        });
        privacyErasureImportedLoginTests();
        verifyDatabase();
        echo "Synthetic core anonymization, case authority, holds, rollback and residual checks passed.\n";
    } finally {
        $db=$previous;
        foreach ($env as $name=>$val) putenv($val===false?$name:$name.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-erasure-'.bin2hex(random_bytes(12));
    ensure(mkdir($dir,0700),'Cannot create disposable anonymization fixture.');
    try {privacyErasureTests($dir);echo "PASS $checks assertions.\n";}
    finally {clearTestDir($dir);}
}
