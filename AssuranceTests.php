<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/TwoStep.php';
require_once __DIR__.'/Privacy.php';
require_once __DIR__.'/Traffic.php';

function assuranceMigrationTests(string $path): void {
    // Hold the writer lock until two independent readers have observed the
    // same old schema. Only one may run the non-repeatable table alterations.
    $file=$path.'/upgrade.sqlite';
    $locker=new PDO('sqlite:'.$file);
    $locker->exec('PRAGMA journal_mode=WAL');
    $locker->exec(file_get_contents(__DIR__.'/schema.sql'));
    $locker->exec("INSERT INTO users(name,joined) VALUES('Upgrade fixture',123)");
    $worker=<<<'PHP'
        require $argv[1];
        $probe=new PDO('sqlite:'.$argv[2]);
        echo databaseSchemaVersion($probe),PHP_EOL;
        fflush(STDOUT);
        $probe=null;
        $upgraded=connect(false,$argv[2]);
        echo databaseSchemaVersion($upgraded),PHP_EOL;
        PHP;
    $children=[];
    $locker->exec('BEGIN IMMEDIATE');
    try {
        for ($i=0;$i<2;$i++) {
            $process=proc_open([PHP_BINARY,'-r',$worker,'--',__DIR__.'/Database.php',$file],
                [1=>['pipe','w'],2=>['redirect',1]],$pipes,__DIR__,null,['bypass_shell'=>true]);
            ensure(is_resource($process),'Cannot start schema fixture worker.');
            $children[]=[$process,$pipes[1]];
        }
        foreach ($children as [,$pipe]) check(trim((string)fgets($pipe))==='1','upgrade worker observes original version');
        usleep(100000);
        $locker->exec('COMMIT');
    } finally {
        if ($locker->inTransaction()) $locker->exec('ROLLBACK');
        $results=[];
        foreach ($children as [$process,$pipe]) {
            $output=trim(stream_get_contents($pipe));
            fclose($pipe);
            $results[]=[proc_close($process),$output];
        }
    }
    foreach ($results as [$exit,$version])
        check($exit===0 && $version===(string)DATABASE_SCHEMA_VERSION,'simultaneous schema upgrades both succeed');
    check(databaseSchemaVersion($locker)===DATABASE_SCHEMA_VERSION &&
        $locker->query('SELECT public_stats FROM users WHERE joined=123')->fetchColumn()===1 &&
        $locker->query('SELECT count(*) FROM moderation_cases')->fetchColumn()===0,
        'concurrent migration preserves the account and installs moderation');
    $locker->exec('PRAGMA user_version='.(DATABASE_SCHEMA_VERSION+1));
    rejects(fn()=>connect(false,$file),'Unsupported schema version');
    check($locker->query('PRAGMA user_version')->fetchColumn()===DATABASE_SCHEMA_VERSION+1,'future schema is not downgraded');
}

function assuranceSessionTests(string $path,string $password): void {
    // A standard site using a sealed log must also discard failed sign-ins.
    // Simulate a failed success record only, so the error event can be logged.
    putenv('CX_SECURITY_PROFILE=standard');
    try {
        withServer($path,function(string $base) use($password) {
            $client=new TestClient($base);
            $client->request('?p=login');
            $member=['email'=>'member@example.test','password'=>$password];
            $owner=['email'=>'owner@example.test','password'=>$password];
            query("CREATE TRIGGER synthetic_audit_failure BEFORE INSERT ON security_events
                WHEN NEW.result='ok' AND NEW.event IN ('login','login-challenge')
                BEGIN SELECT raise(ABORT,'Synthetic unavailable storage'); END");
            $client->action('login',$member,503);
            $client->request('?p=settings',null,403);
            $client->request('?p=login');
            $client->action('login',$owner,503);
            $client->request('?p=second',null,403);
            query('DROP TRIGGER synthetic_audit_failure');
            $client->request('?p=login');
            $client->action('login',$owner);
            $client->request('?p=second');
            $code=bin2hex(random_bytes(16));
            add('recovery_codes',['user'=>1,'digest'=>TwoStep::recoveryDigest(1,$code)]);
            query("CREATE TRIGGER synthetic_audit_failure BEFORE INSERT ON security_events
                WHEN NEW.result='ok' AND NEW.event IN ('second','profile')
                BEGIN SELECT raise(ABORT,'Synthetic unavailable storage'); END");
            $client->action('second',['code'=>$code],503);
            $client->request('?p=admin',null,403);
            $client->request('?p=login');
            $client->action('login',$member);
            $client->request('?p=settings');
            $client->action('profile',['bio'=>'Should roll back'],503);
            $client->request('?p=settings',null,403);
            check(value('SELECT bio FROM users WHERE id=2')==='','unsealed authenticated change rolls back');
            check(value("SELECT count(*) FROM security_events WHERE result='error'")>=4,'failed seals leave error outcomes');
        });
    } finally {
        query('DROP TRIGGER IF EXISTS synthetic_audit_failure');
        putenv('CX_SECURITY_PROFILE=restricted');
    }
}

function assuranceTests(string $dir): void {
    global $db;
    $prior=$db??null;
    $path=$dir.'/assurance';
    ensure(mkdir($path,0700),'Cannot create security fixture.');
    $key=bin2hex(random_bytes(32));
    $saved=[];
    foreach (['CX_DATA'=>$path,'CX_HTTPS'=>'1','CX_LOCAL_ONLY'=>'1','CX_SECURITY_PROFILE'=>'restricted',
        'CX_AUDIT_KEY'=>$key,'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null] as $name=>$v) {
        $saved[$name]=getenv($name);
        putenv($v===null?$name:$name.'='.$v);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        assuranceMigrationTests($path);
        $db=connect(true);
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Member'=>'member'] as $name=>$role)
            add('users',['name'=>$name,'role'=>$role,'password'=>$hash,'joined'=>time(),'email'=>strtolower($name).'@example.test']);
        configure('registration','closed');
        $fid=add('boards',['name'=>'Confidential workspace','access'=>'public']);
        $tid=add('topics',['title'=>'Confidential topic','author'=>1,'board'=>$fid,'created'=>1,'updated'=>1]);
        $pid=add('posts',['topic'=>$tid,'author'=>1,'created'=>1,'body'=>'Previous words']);
        $seed=random_bytes(20);
        add('two_step',['user'=>1,'secret'=>TwoStep::seal(1,'seed',$seed,true)]);
        $good=['uid'=>1,'verified_mfa'=>1,'started'=>2000,'touched'=>2000];
        check(!Assurance::expired($good,2899) && Assurance::expired($good,2900),'inactivity boundary');
        check(Assurance::expired(['touched'=>30800]+$good,30800),'absolute session limit');
        check(Assurance::expired(['verified_mfa'=>2]+$good,2002),'MFA applies to this account only');
        check(Assurance::expired(['uid'=>1],2002),'old sessions do not inherit access');
        rejects(fn()=>Assurance::startup(false),'unavailable');
        putenv('CX_AUDIT_KEY');
        rejects(fn()=>Assurance::startup(true),'unavailable');
        putenv('CX_AUDIT_KEY='.$key);
        putenv('CX_SECURITY_PROFILE=typo');
        rejects(fn()=>Assurance::startup(true),'Invalid deployment');
        putenv('CX_SECURITY_PROFILE=restricted');
        check(in_array(false,Assurance::checks(),true),'missing operational prerequisites flagged');
        withServer($path,function(string $base) use($password,$seed,$pid) {
            $visitor=new TestClient($base);
            $visitor->request('',null,303);
            foreach (['register','activate','admin','security-review','members','topic&id=1','file&id=1','imports','setup'] as $page) {
                $html=$visitor->request('?p='.$page,null,403);
                check(!str_contains($html,'Confidential'),'private site content unavailable');
            }
            $notice=$visitor->request('?p=privacy');
            check(str_contains($notice,'Privacy notice') && !str_contains($notice,'Confidential'),'guest privacy notice without site navigation');
            $login=$visitor->request('?p=login');
            check(!str_contains($login,'Confidential') && !str_contains($login,'?p=register'),'restricted login only');
            check(stripos($visitor->headers,'Strict-Transport-Security:')!==false && str_contains($visitor->cookie,'__Host-'),'secure restricted headers');
            $visitor->action('register',[],403);
            $visitor->action('login',['email'=>'member@example.test','password'=>$password],403);
            $visitor->request('?p=member&id=2',null,403);
            $visitor->action('login',['email'=>'owner@example.test','password'=>$password]);
            $visitor->request('?p=admin',null,403);
            $visitor->request('?p=second');
            $visitor->action('second',['code'=>TwoStep::code($seed,intdiv(time(),30))]);
            $visitor->unlockAdmin($password);
            $visitor->request('?p=security-review');
            foreach (['two-step-disable','import-preview','theme-import','gallery-upload','test-email'] as $denied)
                $visitor->action($denied,[],403);
            $visitor->action('settings',['open'=>'on','title'=>'Review'],403);
            $visitor->action('settings',['title'=>'Review']);
            $appearance=['layout'=>'classic','logo'=>'','banner'=>''];
            $image='data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
            foreach (['logo','banner'] as $slot) $visitor->action('appearance',[$slot=>$image]+$appearance,403);
            $visitor->action('appearance',$appearance);
            check(!value("SELECT 1 FROM theme_fields WHERE name IN ('art_logo','art_banner') AND value<>''"),
                'restricted theme changes leave upload fields empty');
            $visitor->action('edit',['id'=>$pid,'body'=>'Corrected'],422);
            $visitor->action('edit',['id'=>$pid,'body'=>'Corrected','edit_reason'=>'Spelling']);
            $visitor->action('logout');
            $visitor->request('?p=admin',null,403);
        });
        assuranceSessionTests($path,$password);
        check(value('SELECT previous FROM post_revisions')==='Previous words' && value('SELECT body FROM posts')==='Corrected','reasoned revision retains earlier value');
        check(value("SELECT COUNT(*) FROM security_events WHERE result='denied'")>=5,'authentication and policy denials recorded');
        $text=json_encode(rows('SELECT * FROM security_events'));
        foreach ([$password,$key,'Spelling','Previous words','Corrected','owner@example.test'] as $secret)
            check(!str_contains($text,$secret),'sealed log excludes content and credentials');
        $anchor=Assurance::verify();
        check($anchor['verified_events']>10 && Assurance::verify($anchor['checkpoint'])['prior_checkpoint_checked'],'verify anchored events');
        child(['audit-verify',$anchor['checkpoint']]);
        putenv('CX_AUDIT_KEY='.bin2hex(random_bytes(32)));
        rejects(fn()=>Assurance::verify(),'verification failed');
        putenv('CX_AUDIT_KEY='.$key);
        // Model storage damage in a disposable database. None of these tests
        // send crafted requests to deployed servers.
        atomic(function() {
            query("UPDATE post_revisions SET previous='damaged'");
            rejects(fn()=>Assurance::verify(),'Linked record changed');
        },true);
        atomic(function() {
            query("UPDATE security_events SET actor=100 WHERE seq=1");
            rejects(fn()=>Assurance::verify(),'verification failed');
        },true);
        atomic(function() use($anchor) {
            query('DELETE FROM security_events WHERE seq=?',[$anchor['verified_events']]);
            rejects(fn()=>Assurance::verify($anchor['checkpoint']),'checkpoint is missing');
        },true);
        check(Assurance::verify()===$anchor,'rehearsal changes rolled back');
        configure('privacy_controller','Test operator');
        configure('privacy_contact','review@example.test');
        foreach (PRIVACY_NOTICE as $category=>$_) configure('privacy_'.$category,'Example operator disclosure');
        query('UPDATE users SET blocked=1 WHERE id=2');
        check(!in_array(false,Assurance::checks(),true),'machine-checkable prerequisites satisfied');
        child(['security-check']);
    } finally {
        $db=$prior;
        foreach ($saved as $name=>$v) putenv($v===false?$name:$name.'='.$v);
    }
    echo "Restricted access, MFA, timeouts, audit checkpoints and edit history checks passed.\n";
}
