<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/SetupWeb.php';
require_once __DIR__.'/InstallerTests.php';

// All key material is generated inside the test and kept out of test output.
// The setup route runs via the normal Forum.php request and session bootstrap.
function setupWebTests(string $dir): void {
    global $db;
    $environment=[];
    foreach (['CX_DATA','CX_HTTPS','CX_LOCAL_ONLY','CX_CAPTCHA_MODE','CX_CHALLENGE_LOGIN',
        'CX_DB_DRIVER','CX_DB_HOST','CX_DB_PORT','CX_DB_NAME','CX_DB_USER','CX_DB_PASSWORD','CX_DB_CA',
        'CX_ATTACHMENT_DIR','CX_PROTECTED_WEB','CX_DOWNLOADS','CX_SCREENSHOTS','CX_UPLOADS'] as $name) {
        $environment[$name]=getenv($name);
        putenv($name);
    }
    putenv('CX_LOCAL_ONLY=1');
    putenv('CX_CAPTCHA_MODE=off');
    $root=$dir.'/browser-setup';
    $marker=$root.'/.communityex-setup';
    $database=$root.'/community.sqlite';
    $password=bin2hex(random_bytes(24));
    $dbSecret=bin2hex(random_bytes(20));
    putenv('CX_DB_PASSWORD='.$dbSecret);
    $issue=static function() use($marker): string {
        $key=issueSetupKey();
        $record=file_get_contents($marker);
        check((bool)preg_match('/^[a-f0-9]{64}$/D',$key),'256-bit setup key');
        check(!str_contains($record,$key) && str_contains($record,hash('sha256',$key)),'only the key digest is stored');
        return $key;
    };
    $expire=static function() use($marker): void {
        $state=json_decode(file_get_contents($marker),true,flags:JSON_THROW_ON_ERROR);
        $state['expires']=time()-1;
        file_put_contents($marker,json_encode($state,JSON_THROW_ON_ERROR));
    };
    $post=static function(TestClient $client,string $action,#[SensitiveParameter] array $data,int $status=303): string {
        return $client->request('?p=setup',$data+['action'=>$action,'csrf'=>$client->csrf],$status);
    };
    try {
        $db=null;
        putenv('CX_DATA='.__DIR__.'/public');
        rejects('issueSetupKey','public web root');
        putenv('CX_DATA='.__DIR__.'/public/new-private-site');
        rejects('issueSetupKey','public directory');
        check(!is_dir(dataDir()),'refuse a public site before creating its directory');
        putenv('CX_DATA='.$root);
        ensure(mkdir($root,0700),'Cannot create test root.');
        withServer($root,static function(string $base) use($root,$marker,$database,$issue,$expire,$post,$password,$dbSecret) {
            global $db;
            $user=new TestClient($base);
            $other=new TestClient($base);
            (new TestClient($base))->request('?p=setup',null,404);
            check(!is_file($marker) && !is_file($database),'web requests never issue a key or create a database');
            $key=$issue();
            $first=$user->request('?p=setup');
            $headers=strtolower($user->headers);
            check(str_contains($first,'name="key"') && !str_contains($first,'name="password"')
                && !str_contains($first,'name="db_driver"') && !str_contains($first,$dbSecret) && !str_contains($first,$key),'first step only asks for a key');
            check(str_contains($headers,'private, no-store') && str_contains($headers,'no-referrer') && str_contains($headers,'httponly'),'private setup response and cookie policy');
            $other->request('?p=setup');
            $user->request('?p=setup&stage=owner',null,404);
            $post($user,'setup-owner',[],403);
            $post($user,'setup-key',['csrf'=>$other->csrf,'key'=>$key],403);
            $user->request('?p=setup',['action'=>'setup-key','key'=>$key],403);
            check(json_decode(file_get_contents($marker),true)['attempts']===0,'failed CSRF checks do not spend key attempts');

            $lock=fopen($marker,'r+b');
            ensure(flock($lock,LOCK_EX|LOCK_NB),'Cannot hold synthetic installation lock.');
            try {
                $user->request('?p=setup',null,409);
                rejects('issueSetupKey','in progress');
                rejects(fn()=>createDatabaseForSetup('a@example.test','Owner','Busy',$password),'in progress');
            } finally {fclose($lock);}
            check(!file_exists($database),'lock prevents a second installer');
            $expire();
            $post($user,'setup-key',['key'=>$key],404);
            $next=$issue();
            check($next!==$key,'new key invalidates old key');
            for ($i=0;$i<8;$i++) {
                $response=$post($i%2?$user:$other,'setup-key',['key'=>$key],$i===7?429:403);
                check(!str_contains($response,$key) && !str_contains($response,$next),'failed key never reflected');
            }
            $post($user,'setup-key',['key'=>$next],429);
            check(!is_file($database),'key attempts bounded across sessions');

            $claim=static function() use($user,$issue,$post,$marker,$dbSecret): void {
                $fresh=$issue();
                $user->request('?p=setup');
                $previous=clone $user;
                $post($user,'setup-key',['key'=>$fresh]);
                check($user->location==='?p=setup' && !str_contains($user->headers,$fresh),'key is absent from redirects');
                $owner=$user->request($user->location);
                check(str_contains($owner,'name="confirm"') && !str_contains($owner,$fresh),'owner form after key confirmation');
                check(str_contains($owner,'<option value="mysql">MySQL</option>')
                    && str_contains($owner,'<option value="mariadb">MariaDB</option>')
                    && str_contains($owner,'<option value="pgsql">PostgreSQL</option>')
                    && str_contains($owner,'<option value="sqlite" selected>SQLite</option>')
                    && str_contains($owner,'type="password" name="db_password"') && !str_contains($owner,$dbSecret),
                    'SQLite is the default and all server engines are explicit options');
                check($previous->cookie!==$user->cookie && $previous->csrf!==$user->csrf,'verified key rotates both credentials');
                check(!str_contains(file_get_contents($marker),hash('sha256',$fresh)),'key consumed before owner form');
                $post($previous,'setup-owner',[],403);
            };
            $claim();
            $other->request('?p=setup',null,404);
            $post($other,'setup-owner',[],404);
            $expire();
            $post($user,'setup-owner',[],404);
            $claim();
            $issue();
            $post($user,'setup-owner',[],403);
            $claim();
            $fields=['email'=>'Owner@Example.test','name'=>'Workshop Owner','title'=>'Workshop & notes','password'=>$password,
                'confirm'=>$password,'db_driver'=>'sqlite'];
            $form=$user->request('?p=setup');
            check(!str_contains($first,'pdo_mysql') && str_contains($form,'Installation requirements')
                && str_contains($form,'pdo_mysql') && str_contains($form,'pdo_pgsql') && str_contains($form,'pdo_sqlite')
                && str_contains($form,'data-for="mariadb"') && str_contains($form,'Optional features')
                && str_contains($form,'Required PHP modules available.') && !str_contains($form,$dbSecret),
                'browser shows the PHP capability report only after setup-key verification');
            check(str_contains($form,'Include demo content')
                && preg_match('/<input\b[^>]*\bname="with_demo"[^>]*>/i',$form,$option)
                && str_contains($option[0],'type="checkbox"') && str_contains($option[0],'value="1"')
                && !preg_match('/\bchecked\b/i',$option[0]),
                'the browser demo option is visible and off by default');
            check(str_contains($form,'name="attachment_store"') && str_contains($form,'value="@private" selected')
                && str_contains($form,'value="database"') && str_contains($form,'CX_DATA/attachments')
                && str_contains($form,'CX_ATTACHMENT_DIR') && str_contains($form,'CX_PROTECTED_WEB=1')
                && !str_contains($form,'value="protected-web"'),'browser defaults to private files with operator instructions');
            $post($user,'setup-owner',['csrf'=>$other->csrf]+$fields,403);
            $post($user,'setup-owner',['db_driver[0]'=>'sqlite']+array_diff_key($fields,['db_driver'=>null]),422);
            foreach ([['with_demo'=>'unexpected'],['with_demo[0]'=>'1']] as $invalid) {
                $post($user,'setup-owner',$invalid+$fields,422);
                check(!DatabaseConfig::installed($root),'invalid demo choices cannot publish an installation');
            }
            $missing=$post($user,'setup-owner',['db_driver'=>'mysql','db_password'=>'']+$fields,422);
            check(str_contains($missing,'Enter the database password') && !str_contains($missing,$dbSecret),
                'browser wizard never supplies the environment password for a submitted server');
            $dbPlan=['db_driver'=>'mysql','db_mode'=>'create','db_host'=>'127.0.0.1','db_port'=>'3306',
                'db_name'=>'cx_demo','db_user'=>'cx_forum','db_password'=>$dbSecret,'db_creator'=>'root','db_creator_password'=>$password];
            foreach ([['db_creator_password'=>''],['db_creator'=>''],['db_mode'=>'replace'],['db_name'=>'invalid-name'],
                ['db_user'=>'root'],['db_name'=>'mysql'],['db_creator'=>'cx_forum'],['db_creator'=>'bad;name']] as $invalidPlan) {
                $result=$post($user,'setup-owner',$invalidPlan+$dbPlan+$fields,422);
                check(!str_contains($result,$password) && !str_contains($result,$dbSecret)
                    && !is_file($root.'/database.json') && !is_file($root.'/.database-install'),
                    'invalid creation credentials are neither retained nor echoed');
            }
            $remote=$post($user,'setup-owner',['db_driver'=>'pgsql','db_host'=>'database.example.test','db_name'=>'cx_setup',
                'db_user'=>'tester','db_password'=>$dbSecret,'db_ca'=>'unused']+$fields,422);
            check(str_contains($remote,'CX_DB_CA') && !str_contains($remote,$dbSecret),
                'remote databases require a server-configured trusted CA before connecting');
            foreach ([['title'=>' '],['name'=>'-'],['email'=>'invalid'],['confirm'=>'mismatch'],['password'=>'short','confirm'=>'short'],
                ['db_driver'=>'other'],['attachment_store'=>'local'],['attachment_store'=>'unapproved'],['attachment_store'=>'protected-web'],
                ['db_driver'=>'mariadb','db_password'=>$dbSecret,'db_host'=>'']] as $invalid) {
                $result=$post($user,'setup-owner',$invalid+$fields,422);
                check(str_contains($result,'role="alert"') && !str_contains($result,$password)
                    && !str_contains($result,$dbSecret),'validation without password reflection');
                check(!is_file($database) && !is_file($root.'/database.json') && !glob($root.'/.install-*')
                    && !is_file($root.'/.database-install'),'invalid input leaves no database or staging files');
            }
            $before=clone $user;
            $post($user,'setup-owner',$fields+['db_host'=>'invalid.host.test','db_password'=>$dbSecret]);
            check($user->location==='?p=setup' && $before->cookie!==$user->cookie,'owner sign-in rotates the verified session');
            $success=$user->request($user->location);
            check(str_contains($success,'Step 3 of 3') && str_contains($success,'?p=imports') && !str_contains($success,$password),'success and next steps');
            check(!is_file($marker) && !is_file($root.'/database.json') && !glob($root.'/.install-*')
                && !is_file($root.'/.database-install'),'SQLite ignores server fields and removes installer state');
            $home=$user->request();
            check(str_contains($home,'href="?p=imports"'),'new owner can resume import from the empty forum');
            foreach ([$success,$home] as $entry)
                check(str_contains($entry,'?p=admin-forums&amp;edit=add'),'new owner can open the forum editor');
            $prompt=$user->request('?p=imports');
            check(str_contains($prompt,'value="admin-unlock"') && str_contains($prompt,'name="destination" value="imports"'),
                'setup owner needs separate administrator sign-in with import destination');
            $originalCookie=$user->cookie;
            $user->action('admin-unlock',['password'=>$password,'destination'=>'imports']);
            check($user->location==='?p=imports' && $user->cookie!==$originalCookie,'authenticated owner returns directly to import');
            $tool=$user->request($user->location);
            check(str_contains($tool,'Import forums') && str_contains($tool,'id="sql-file"') && str_contains($tool,'name="forum_root"'),
                'setup owner sees the upload and single folder controls');
            $user->action('admin-lock');
            $prompt=$user->request('?p=admin-forums&edit=add');
            check(str_contains($prompt,'value="admin-unlock"') && str_contains($prompt,'name="destination" value="new-forum"'),
                'creating the first forum still requires the administrator password');
            $user->action('admin-unlock',['password'=>$password,'destination'=>'new-forum']);
            check($user->location==='?p=admin-forums&edit=add' && str_contains($user->request($user->location),'Add a forum'),
                'owner reaches the new forum form directly');
            check(str_contains($user->request('?p=migration'),'No imports yet'),'migration review remains available before import');
            $user->action('admin-lock');
            $user->request('?p=admin');
            $user->action('admin-unlock',['password'=>$password]);
            check($user->location==='?p=admin','no destination opens the dashboard');
            $user->request('?p=admin');
            $user->action('admin-lock');
            $user->request('?p=admin');
            $user->action('admin-unlock',['password'=>$password,'destination'=>'https://outside.example.test/']);
            check($user->location==='?p=admin','external admin destinations cannot change the redirect');
            $user->request('?p=admin');
            $before->request('?p=admin',null,403);
            $other->request('?p=admin',null,403);
            $user->request('?p=setup',null,404);
            $other->request('?p=setup',null,404);
            $post($user,'setup-owner',$fields,404);
            rejects('issueSetupKey','already exists');
            rejects(fn()=>createDatabaseForSetup('owner@example.test','Another','Overwritten',$password),'already exists');
            $db=connect();
            verifyDatabase();
            $owner=one('SELECT * FROM users');
            check(value('SELECT count(*) FROM users')===1 && $owner['email']==='owner@example.test' && $owner['role']==='admin','one normalized administrator');
            check(password_get_info($owner['password'])['algoName']==='argon2id' && password_verify($password,$owner['password']),'Argon2id password');
            check(setting('title')==='Workshop & notes' && setting('registration')==='closed' && setting('attachment_store')===NATIVE_PRIVATE
                && count(scandir($root.'/attachments'))===2 && !value('SELECT count(*) FROM boards'),
                'closed import-ready site defaults to a private folder with no leftover probe');
            $db=null;
            $user->action('logout');
            $user->request('?p=login');
            $user->action('login',['email'=>'owner@example.test','password'=>$password]);
            $user->unlockAdmin($password);
        });
        $log=file_get_contents($root.'/server.log');
        check(!str_contains($log,$password) && !str_contains($log,$dbSecret) && !preg_match('/\b[a-f0-9]{64}\b/',$log),'no passwords or setup keys logged');

        $store=realpath($dir).'/approved-private-folder';
        $local=realpath($dir).'/second-private-folder';
        ensure(mkdir($store,0700) && mkdir($local,0700),'Cannot prepare approved folders.');
        $root=$dir.'/setup-private-storage';
        putenv('CX_DATA='.$root);
        putenv('CX_ATTACHMENT_DIR='.$local);
        $key=issueSetupKey();
        CommunitySetup::approveFolder('resources',$store);
        withServer($root,static function(string $base) use($key,$post,$password,$root,$store,$local) {
            global $db;
            $user=new TestClient($base);
            $first=$user->request('?p=setup');
            check(!str_contains($first,'resources') && !str_contains($first,'attachment_store'),'aliases withheld until setup key accepted');
            $post($user,'setup-key',['key'=>$key]);
            $form=$user->request('?p=setup');
            check(str_contains($form,'value="local"') && str_contains($form,'value="resources"')
                && !str_contains($form,basename($store)) && !str_contains($form,basename($local)),'approved aliases without raw paths');
            $fields=['email'=>'owner@example.test','name'=>'Site Owner','title'=>'Folder test','password'=>$password,'confirm'=>$password,
                'db_driver'=>'sqlite'];
            $bad=$post($user,'setup-owner',$fields+['attachment_store'=>$store],422);
            check(!str_contains($bad,basename($store)) && !DatabaseConfig::installed($root),'browser cannot name a path even when approved');
            rmdir($local);
            $post($user,'setup-owner',$fields+['attachment_store'=>'local'],422);
            check(!DatabaseConfig::installed($root) && !is_dir($local),'missing storage stops publication without creating a folder');
            $post($user,'setup-owner',$fields+['attachment_store'=>'resources']);
            $db=connect();
            check(setting('attachment_store')==='resources' && count(scandir($store))===2,'browser selects a verified alias without a leftover probe');
            $db=null;
        });
        putenv('CX_ATTACHMENT_DIR');
        $root=$dir.'/setup-attachment-database';
        putenv('CX_DATA='.$root);
        $key=issueSetupKey();
        withServer($root,static function(string $base) use($key,$post,$password,$root) {
            global $db;
            $user=new TestClient($base);
            $user->request('?p=setup');
            $post($user,'setup-key',['key'=>$key]);
            $user->request('?p=setup');
            $fields=['email'=>'owner@example.test','name'=>'Site Owner','title'=>'SQL files','password'=>$password,
                'confirm'=>$password,'db_driver'=>'sqlite','attachment_store'=>'database'];
            $fields=['with_demo'=>'1','name'=>'CommunityEx']+$fields;
            $retry=$post($user,'setup-owner',['confirm'=>'wrong']+$fields,422);
            check(str_contains($retry,'value="database" selected'),'retain explicit attachment choice on retry');
            check(preg_match('/<input\b[^>]*\bname="with_demo"[^>]*>/i',$retry,$option)
                && preg_match('/\bchecked\b/i',$option[0]),'retain the demo choice after validation fails');
            $post($user,'setup-owner',$fields);
            $db=connect();
            checkInstalledDemo($db,'SQL files','CommunityEx','database',$password);
            check(setting('attachment_store')==='database' && !file_exists($root.'/attachments'),
                'explicit database choice during browser setup leaves no private attachment directory');
            $db=null;
            $success=$user->request($user->location);
            check(str_contains($success,'Explore your forum') && str_contains($success,'href="?p=admin"')
                && !str_contains($success,'?p=imports'),'demo confirmation links to the populated site and administration');
            check(str_contains($user->request(),'Welcome to CommunityEx'),'owner sees seeded discussions after setup');
            $user->action('logout');
            $user->request('?p=login');
            $user->action('login',['email'=>'owner@example.test','password'=>$password]);
            $user->unlockAdmin($password);
        });

        // Check shared CLI publication against an expired browser setup, a
        // leftover SQLite journal and a pre-existing empty database file.
        $root=$dir.'/console-setup';
        $marker=$root.'/.communityex-setup';
        $database=$root.'/community.sqlite';
        putenv('CX_DATA='.$root);
        issueSetupKey();
        $state=json_decode(file_get_contents($marker),true);
        file_put_contents($marker,'unrelated file');
        rejects('issueSetupKey','unavailable');
        check(file_get_contents($marker)==='unrelated file','preserve files with an unrelated format');
        $state['expires']=1;
        file_put_contents($marker,json_encode($state));
        file_put_contents($database.'-wal','synthetic journal');
        rejects('issueSetupKey','already exists');
        check(file_get_contents($database.'-wal')==='synthetic journal','preserve sidecar from an existing installation');
        unlink($database.'-wal');
        touch($database);
        rejects(fn()=>createDatabaseForSetup('owner@example.test','Owner','CLI',$password),'already exists');
        check(filesize($database)===0,'never overwrite an existing empty database');
        unlink($database);
        file_put_contents($root.'/database.json','reserved');
        rejects('issueSetupKey','already exists');
        check(file_get_contents($root.'/database.json')==='reserved','a server database configuration blocks setup even when unreadable');
        unlink($root.'/database.json');
        createDatabaseForSetup('owner@example.test','Owner','CLI',$password);
        $db=connect();
        verifyDatabase();
        check(setting('title')==='CLI' && !is_file($marker),'CLI install works after browser key expiry');
        echo "Private setup and shared installation checks passed.\n";
    } finally {
        $db=null;
        foreach ($environment as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $folder=sys_get_temp_dir().'/cx-setup-check-'.bin2hex(random_bytes(12));
    ensure(mkdir($folder,0700),'Cannot create test directory.');
    try {
        setupWebTests($folder);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($folder);}
}
