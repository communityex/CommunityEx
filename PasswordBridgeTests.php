<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/PasswordBridge.php';

function passwordBridgeTests(string $dir): void {
    global $db;
    $prior=$db??null;
    $site=$dir.'/password-bridge-'.bin2hex(random_bytes(10));
    ensure(mkdir($site,0700),'Cannot prepare password migration fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site,'CX_PASSWORD_IMPORT_KEY'=>null,'CX_SECURITY_PROFILE'=>'standard',
        'CX_AUDIT_KEY'=>null,'CX_ACTIVATION_REVIEW_GROUPS'=>null] as $name=>$value) {
        $restore[$name]=getenv($name);
        putenv($value===null?$name:$name.'='.$value);
    }
    try {
        $db=connect(true);
        check(!PasswordBridge::enabled(),'Password migration defaults to off');
        foreach ([str_repeat('0',64),str_repeat('AB',32),bin2hex(random_bytes(31))] as $invalid) {
            putenv('CX_PASSWORD_IMPORT_KEY='.$invalid);
            check(!PasswordBridge::enabled(),'Reject malformed or placeholder keys');
        }
        $key=bin2hex(random_bytes(32));
        putenv('CX_PASSWORD_IMPORT_KEY='.$key);
        foreach (['restricted','unknown'] as $profile) {
            putenv('CX_SECURITY_PROFILE='.$profile);
            check(!PasswordBridge::enabled(),'Only the standard profile allows password migration');
        }
        putenv('CX_SECURITY_PROFILE=standard');
        check(PasswordBridge::enabled(),'A random external key enables password migration on a supported installation');

        // Generate only synthetic native PHP verifiers. Bounds checks never
        // execute expensive work factors from rejected metadata.
        $password=bin2hex(random_bytes(24));
        $bcrypt=password_hash($password,PASSWORD_BCRYPT,['cost'=>10]);
        $argon=password_hash($password,PASSWORD_ARGON2ID,['memory_cost'=>19456,'time_cost'=>2,'threads'=>1]);
        check(PasswordBridge::supported($bcrypt) && PasswordBridge::supported($argon),'Native bcrypt and Argon2id accepted');
        check(PasswordBridge::supported(str_replace('$10$','$14$',$bcrypt),'reader')
            && !PasswordBridge::supported(str_replace('$10$','$15$',$bcrypt),'reader')
            && !PasswordBridge::supported(str_replace('$10$','$14$',$bcrypt),' '),'Bounded SMF auto-tuned cost');
        foreach (['',$password,$bcrypt."\n",substr($bcrypt,1),str_replace('$10$','$09$',$bcrypt),
            str_replace('$10$','$14$',$bcrypt),str_replace('v=19','v=16',$argon),str_replace('m=19456','m=8192',$argon),
            str_replace('m=19456','m=131073',$argon),str_replace('t=2','t=1',$argon),str_replace('t=2','t=6',$argon),
            str_replace('p=1','p=5',$argon),substr($argon,0,-1),$argon."\0",str_repeat('a',1024)] as $unsupported)
            check(!PasswordBridge::supported($unsupported),'Reject unsupported formats and costs before password verification');

        $member=static function(array $attrs=[],bool $imported=true): array {
            $name='Member'.bin2hex(random_bytes(6));
            $email=strtolower($name).'@example.test';
            $id=add('users',$attrs+['name'=>$name,'email'=>$email,'listed'=>0,'joined'=>1]);
            if ($imported) add('legacy',['kind'=>'members','local_id'=>$id,'source_id'=>$id,
                'original'=>json_encode(['email'=>$email],JSON_THROW_ON_ERROR)]);
            return one('SELECT * FROM users WHERE id=?',[$id]);
        };
        $expiry=time()+3600;
        $stage=static function(array $u,#[SensitiveParameter] string $hash) use($expiry): void {
            PasswordBridge::stage($u['id'],$u['version'],$u['email'],$hash,$expiry);
        };
        $pending=static fn(array $u): ?array=>one('SELECT * FROM import_credentials WHERE user=?',[$u['id']]);
        $owner=$member(['role'=>'admin'],false);
        rejects(fn()=>$stage($owner,$bcrypt),'Invalid imported credential');
        $mfa=$member();
        add('two_step',['user'=>$mfa['id'],'secret'=>'fixture']);
        foreach ([$mfa,$member([],false),$member(['role'=>'moderator']),$member(['role'=>'admin']),
            $member(['blocked'=>1]),$member(['password'=>$argon])] as $u) {
            rejects(fn()=>$stage($u,$bcrypt),'account changed');
            check(!$pending($u),'No staged login for an ineligible account');
        }
        $u=$member();
        foreach ([time()-1,time()+604900] as $expires)
            rejects(fn()=>PasswordBridge::stage($u['id'],1,$u['email'],$bcrypt,$expires),'Invalid imported credential');
        rejects(fn()=>PasswordBridge::stage($u['id'],2,$u['email'],$bcrypt,$expiry),'account changed');
        rejects(fn()=>PasswordBridge::stage($u['id'],1,'changed@example.test',$bcrypt,$expiry),'account changed');
        rejects(fn()=>$stage($u,$password),'Invalid imported credential');
        atomic(fn()=>$stage($u,$bcrypt),true);
        check(!$pending($u),'A dry run leaves no credential behind');
        $stage($u,$bcrypt);
        rejects(fn()=>$stage($u,$bcrypt),'already staged');
        $sealed=$pending($u)['sealed'];
        foreach ([$password,$bcrypt,$u['email'],$key] as $secret)
            check(!str_contains($sealed,$secret),'Only sealed credential data stored');
        check(value('SELECT password FROM users WHERE id=?',[$u['id']])===null,'Staging keeps the local account inactive');

        putenv('CX_PASSWORD_IMPORT_KEY='.bin2hex(random_bytes(32)));
        check(PasswordBridge::exchange($u,$password)===null,'A different key cannot activate an account');
        putenv('CX_PASSWORD_IMPORT_KEY='.$key);
        putenv('CX_SECURITY_PROFILE=restricted');
        check(PasswordBridge::exchange($u,$password)===null,'A profile change pauses staged credentials');
        putenv('CX_SECURITY_PROFILE=standard');
        foreach ([$password.'?',$password."\0",str_repeat('a',513)] as $invalid)
            check(PasswordBridge::exchange($u,$invalid)===null,'Invalid sign-in leaves the account inactive');
        check($pending($u)['sealed']===$sealed,'Failed attempts leave the grant unchanged');

        // The grant is scoped to one pending identity, version and expiry.
        $other=$member();
        $stage($other,$bcrypt);
        check($pending($other)['sealed']!==$sealed,'Each sealed record has a fresh nonce');
        query('UPDATE import_credentials SET sealed=? WHERE user=?',[$sealed,$other['id']]);
        check(PasswordBridge::exchange($other,$password)===null,'Sealed data cannot move between members');
        foreach ([$expiry+1,time()-1] as $changed) {
            query('UPDATE import_credentials SET expires=? WHERE user=?',[$changed,$u['id']]);
            check(PasswordBridge::exchange($u,$password)===null,'A changed or expired deadline does not activate');
        }
        query('UPDATE import_credentials SET expires=? WHERE user=?',[$expiry,$u['id']]);
        check(PasswordBridge::exchange(['email'=>'new@example.test']+$u,$password)===null,'Email bound to staged credential');
        query('UPDATE import_credentials SET version=2 WHERE user=?',[$u['id']]);
        check(PasswordBridge::exchange(['version'=>2]+$u,$password)===null,'Version bound to staged credential');
        query('UPDATE import_credentials SET version=1 WHERE user=?',[$u['id']]);

        $team=add('teams',['name'=>'Review']);
        add('membership',['user'=>$u['id'],'team'=>$team]);
        putenv('CX_ACTIVATION_REVIEW_GROUPS='.$team);
        check(PasswordBridge::exchange($u,$password)===null,'Current privileged memberships require operator review');
        putenv('CX_ACTIVATION_REVIEW_GROUPS');
        $duplicate=$member();
        query("UPDATE legacy SET original=? WHERE kind='members' AND local_id=?",
            [json_encode(['email'=>' '.strtoupper($u['email']).' ']),$duplicate['id']]);
        check(PasswordBridge::exchange($u,$password)===null,'Duplicate source email blocks activation despite local uniqueness');
        query("DELETE FROM legacy WHERE kind='members' AND local_id=?",[$duplicate['id']]);
        $source=static function(array $flags) use ($u):void {
            query("UPDATE legacy SET original=? WHERE kind='members' AND local_id=?",
                [json_encode(['email'=>$u['email']]+$flags,JSON_THROW_ON_ERROR),$u['id']]);
        };
        foreach (['isAdmin','validating','spammer','banned'] as $reason) {
            $source([$reason=>true]);
            check(PasswordBridge::exchange($u,$password)===null,'Recheck the source account state at first use');
        }
        $source([]);
        add('activation_requests',['ticket'=>'pending','user'=>$u['id'],'version'=>1,'address_hash'=>'pending','expires'=>$expiry]);
        $active=PasswordBridge::exchange($u,$password);
        check($active && $active['id']===$u['id'] && $active['version']===2 && !$active['listed']
            && $active['role']==='member' && password_verify($password,$active['password'])
            && !password_needs_rehash($active['password'],PASSWORD_ARGON2ID),'First login installs a fresh native password only');
        check(!$pending($u) && !value('SELECT 1 FROM activation_requests WHERE user=?',[$u['id']]),'Grant and pending activation removed');
        check(PasswordBridge::exchange($u,$password)===null && PasswordBridge::exchange($active,$password)===null,'Stale and active rows cannot reuse the grant');
        $events=rows('SELECT actor,event FROM audit');
        check($events===[['actor'=>$u['id'],'event'=>'Activated imported account by password']],'One fixed audit event without credential data');

        $smf=$member();
        foreach (["bad\n","bad\0name",'mémber',str_repeat('s',61)] as $badPrefix)
            rejects(fn()=>PasswordBridge::stage($smf['id'],1,$smf['email'],$bcrypt,$expiry,$badPrefix),'Invalid imported credential');
        rejects(fn()=>PasswordBridge::stage($smf['id'],1,$smf['email'],$argon,$expiry,'member'),'Invalid imported credential');
        // 23 printable bytes plus the 48-byte password fit under the bcrypt
        // boundary. The prefix is independent of the current display name.
        $prefix='reader name '.bin2hex(random_bytes(5)).'"';
        $smfHash=password_hash($prefix.$password,PASSWORD_BCRYPT,['cost'=>10]);
        PasswordBridge::stage($smf['id'],1,$smf['email'],$smfHash,$expiry,$prefix);
        check(!str_contains($pending($smf)['sealed'],$prefix) && !str_contains($pending($smf)['sealed'],$smfHash),
            'The source account name and verifier stay inside the sealed record');
        $updated=PasswordBridge::exchange($smf,$password);
        check($updated && !$pending($smf) && password_verify($password,$updated['password'])
            && !password_verify($prefix.$password,$updated['password'])
            && !password_needs_rehash($updated['password'],PASSWORD_ARGON2ID),'The new password has no account-name prefix');
        $long=$member();
        $tooLong=$prefix.'x';
        $longHash=password_hash($tooLong.$password,PASSWORD_BCRYPT,['cost'=>10]);
        PasswordBridge::stage($long['id'],1,$long['email'],$longHash,$expiry,$tooLong);
        check(PasswordBridge::exchange($long,$password)===null,'The bcrypt limit counts the combined input in bytes');
        $short=$member();
        $candidate=bin2hex(random_bytes(6));
        $shortHash=password_hash($prefix.$candidate,PASSWORD_BCRYPT,['cost'=>10]);
        PasswordBridge::stage($short['id'],1,$short['email'],$shortHash,$expiry,$prefix);
        check(PasswordBridge::exchange($short,$candidate)===null,'A prefix cannot satisfy the password policy');

        foreach ([bin2hex(random_bytes(6)),str_repeat('x',18),bin2hex(random_bytes(36))] as $candidate) {
            $weak=$member();
            $stage($weak,password_hash($candidate,PASSWORD_BCRYPT,['cost'=>10]));
            check(PasswordBridge::exchange($weak,$candidate)===null
                && value('SELECT password FROM users WHERE id=?',[$weak['id']])===null,'Enforce current policy and reject ambiguous bcrypt length');
        }
        $supported=[$argon];
        if (in_array('argon2i',password_algos(),true)) {
            $i=password_hash($password,PASSWORD_ARGON2I,['memory_cost'=>19456,'time_cost'=>3,'threads'=>1]);
            check(PasswordBridge::supported($i) && !PasswordBridge::supported(str_replace('t=3','t=2',$i)),'Argon2i bounds');
            $supported[]=$i;
        }
        foreach ($supported as $hash) {
            $next=$member();
            $stage($next,$hash);
            $active=PasswordBridge::exchange($next,$password);
            check($active && $active['password']!==$hash && password_verify($password,$active['password'])
                && !$pending($next),'Supported Argon passwords are rehashed and consumed');
        }
        foreach (['version=version+1','blocked=1',"role='moderator'","email=NULL","password=NULL"] as $update) {
            $changed=$member();
            $stage($changed,$bcrypt);
            query("UPDATE users SET $update WHERE id=?",[$changed['id']]);
            check(!$pending($changed),'An account update revokes a staged credential');
        }
        $changed=$member();
        $stage($changed,$bcrypt);
        add('two_step',['user'=>$changed['id'],'secret'=>'fixture']);
        check(!$pending($changed),'Two-step enrollment revokes the staged credential');
        verifyDatabase();
        echo "Opt-in imported credential checks passed.\n";
    } finally {
        $db=$prior;
        foreach ($restore as $name=>$value) putenv($value===false?$name:$name.'='.$value);
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    passwordBridgeTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
