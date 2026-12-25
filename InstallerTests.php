<?php
declare(strict_types=1);

function checkInstalledDemo(PDO $pdo,string $title,string $name,string $store,#[SensitiveParameter] string $password): void {
    $settings=$pdo->query('SELECT name,value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    check($settings['title']===$title && $settings['registration']==='closed' && $settings['attachment_store']===$store,
        'sample data preserves the site title, closed registration and chosen attachment store');
    $owner=$pdo->query("SELECT * FROM users WHERE role='admin'")->fetchAll(PDO::FETCH_ASSOC);
    check(count($owner)===1 && $owner[0]['name']===$name && $owner[0]['email']==='owner@example.test'
        && !$owner[0]['blocked'] && password_verify($password,$owner[0]['password']),
        'sample installation keeps one working owner account');
    $sameName=$pdo->prepare('SELECT COUNT(*) FROM users WHERE name=? COLLATE NOCASE');
    $sameName->execute([$name]);
    check((int)$sameName->fetchColumn()===1,'a sample profile cannot take the owner display name');
    check((int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='member' AND email IS NULL AND password IS NULL")->fetchColumn()===13,
        'fictional members have no login details');
    require_once __DIR__.'/Gallery.php';
    $photos=galleryGdReady();
    foreach (['users'=>14,'boards'=>11,'topics'=>17,'posts'=>49,'events'=>4,'downloads'=>3,
              'gallery_albums'=>$photos?3:0,'gallery_images'=>$photos?9:0] as $table=>$expected) {
        check((int)$pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn()===$expected,"installed sample count for $table");
    }
    check((int)$pdo->query("SELECT COUNT(*) FROM topics t JOIN posts p ON p.topic=t.id AND p.author=t.author
        JOIN users u ON u.id=t.author WHERE t.title='Welcome to CommunityEx' AND u.role='member'")->fetchColumn()===1,
        'welcome post belongs to a sample profile even when the owner is named CommunityEx');
    check(!$pdo->query('PRAGMA foreign_key_check')->fetch(),'installed sample references are valid');
}

function installerTests(string $dir): void {
    // install() refreshes public assets. Exercise the complete CLI in a
    // disposable source tree, so the test never touches an operator's site.
    $root=$dir.'/installer';
    ensure(mkdir($root,0700),'Cannot create disposable installer fixture.');
    $root=realpath($root);
    $files=['console.php','router.php','UpgradeEngine.php','ChatSchema.php','Installer.php','SetupWeb.php','Database.php','TopicLocks.php','Languages.php','Online.php','Import.php','Capture.php','Backup.php',
        'Media.php','MediaTransfer.php','ExternalPackages.php','OtherForums.php','AccountActivation.php','EmailSettings.php','NativeStorage.php','ProtectedStorage.php','StorageBudgets.php','Storage.php','UploadTypes.php','Content.php',
        'Events.php','Source.php','ContentImport.php','DumpReader.php','Embeds.php','Seo.php','ReadableUrls.php','schema.sql','Accounts.sql','Activation.sql',
        'Content.sql','Events.sql','Themes.sql','NativeStorage.sql','MediaSizes.sql','Gallery.sql','Clubs.sql','Blogs.sql','Courses.sql','ClubImport.php','Feedback.sql','Commerce.sql','Achievements.sql','Participation.sql','Participation.php','Privacy.sql','Statuses.sql','Assurance.sql','Moderation.sql','DownloadTrends.php','DownloadsDaily.sql','Payments.sql','TimedBans.sql','SiteControls.sql','PostImages.sql','RssImport.sql','RssSchedules.sql','DownloadFollows.sql','GroupAccess.sql','GroupLimits.sql','NotificationMail.sql','PasswordImport.sql','Billing.sql','ProfileIdentity.sql','PayPal.sql','CommerceImport.sql','Donations.sql','Gallery.php','ProfileIdentity.php','GroupLimits.php','Assurance.php','Feedback.php','PublishingLimits.php','theme.css','app.js','editor.js',
        'DemoSample.php','DemoArt.php','editor.css','panels.css','theme-studio.css','theme-studio.js','admin.css','gallery.css','gallery.js','chat.css','chat.js',
        'import.js','ForumRoot.php','ImportMediaHints.php','ImportArchive.php','ImportUpload.php','ImportJobs.php','import-worker.php','AdminImports.php',
        'VoiceNotes.php','TurnRelay.php','VoiceCalls.php','similar-topics.js','voice-notes.js','turn-relay.js','voice-calls.js','addons.css','landscape.svg','mark.svg'];
    foreach (['Database*.php','Mysql*.php','Pg*.php','Group*.php','InvisionGroupLimits.php','*Schema.sql'] as $pattern) {
        foreach (glob(__DIR__.'/'.$pattern) as $file) {
            if (!str_ends_with($file,'Tests.php')) $files[]=basename($file);
        }
    }
    $files[]='InstallRequirements.php';
    foreach (array_unique($files) as $name) {
        ensure(copy(__DIR__.'/'.$name,$root.'/'.$name),'Cannot prepare installer fixture.');
    }
    $run=static function(string|array $cmd,string $input,string $password='',array $options=[]) use ($root): array {
        $env=$options+['CX_DATA'=>$root.'/private','CX_PASSWORD'=>$password];
        foreach (['PATH','SystemRoot','TEMP','TMP','TMPDIR','PHPRC','PHP_INI_SCAN_DIR'] as $key) {
            if (getenv($key)!==false) $env[$key]=getenv($key);
        }
        $process=proc_open([PHP_BINARY,$root.'/console.php',...(array)$cmd],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['redirect',1]],$pipes,$root,$env,['bypass_shell'=>true]);
        ensure(is_resource($process),'Cannot launch installer fixture.');
        fwrite($pipes[0],$input);
        fclose($pipes[0]);
        $out=stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit=proc_close($process);
        check(!preg_match('/PHP (Warning|Deprecated|Fatal|Notice)/',$out),'installer ran without PHP diagnostics');
        return [$exit,$out];
    };

    foreach (['sqlite'=>'sqlite','mysql'=>'mysql','mariadb'=>'mysql','pgsql'=>'pgsql'] as $choice=>$pdo) {
        [$status,$info]=$run(['requirements',$choice],'');
        check(($status===0)===in_array($pdo,PDO::getAvailableDrivers(),true)
            && str_contains($info,'pdo_'.$pdo) && str_contains($info,'mbstring') && str_contains($info,'Argon2id')
            && str_contains($info,'(selected)') && str_contains($info,'GD · gallery'),
            'requirements validates only the selected driver and labels optional features');
    }
    [$status,$info]=$run(['requirements','unknown'],'');
    check($status!==0 && str_contains($info,'Usage') && !file_exists($root.'/public') && !file_exists($root.'/private'),
        'requirements checks cannot create or populate a site');
    $ownerFields="\n\nowner@example.test\n\n";
    $defaults=$ownerFields."\n\n"; // SQLite, then leave demo content off.
    [$exit,$out]=$run('setup',$defaults."\n");
    check($exit===0 && str_contains($out,'[sqlite]') && str_contains($out,'SQLite · Private local file')
        && str_contains($out,'Setup cancelled') && !file_exists($root.'/private') && !file_exists($root.'/public'),
        'setup defaults to cancellation without creating directories');
    [$exit,$out]=$run('setup',$defaults);
    check($exit!==0 && str_contains($out,'Input ended') && !file_exists($root.'/private'),'EOF cannot confirm installation');

    $password=bin2hex(random_bytes(20));
    $dbSecret=bin2hex(random_bytes(20));
    foreach (['mysql'=>'MySQL','mariadb'=>'MariaDB','pgsql'=>'PostgreSQL'] as $engine=>$label) {
        if (!extension_loaded($engine==='pgsql'?'pdo_pgsql':'pdo_mysql')) continue;
        $cancel=$ownerFields."$engine\n127.0.0.1\n\ncx_create_test\nforum_user\nyes\n\n\nno\n";
        [$exit,$out]=$run('setup',$cancel,$password,['CX_DB_PASSWORD'=>$dbSecret,'CX_DB_CREATOR_PASSWORD'=>$password]);
        check($exit===0 && str_contains($out,'create new database') && str_contains($out,'Setup cancelled')
            && !str_contains($out,$dbSecret) && !str_contains($out,$password) && !is_dir($root.'/private'),
            'one-time server credentials and confirmation before database creation');
        $review=$ownerFields."other\n$engine\n127.0.0.1\n65536\n\nbad/name\ncx_setup_wizard\nforum_user\nno\n\nno\n";
        [$exit,$out]=$run('setup',$review,$password,['CX_DB_PASSWORD'=>$dbSecret]);
        check($exit===0 && str_contains($out,'Choose sqlite, mysql, mariadb or pgsql') && str_contains($out,'65535')
            && str_contains($out,'letters, numbers or underscores') && str_contains($out,"$label · cx_setup_wizard")
            && str_contains($out,$engine==='pgsql'?'port 5432':'port 3306')
            && str_contains($out,'Setup cancelled') && !str_contains($out,$dbSecret) && !str_contains($out,$password)
            && !is_dir($root.'/private') && !is_dir($root.'/public'),'review database choices without connecting or disclosing secrets');
    }
    $headless=['install','owner@example.test','Local Owner','Fresh forum'];
    [$exit,$out]=$run($headless,'',$password,['CX_DATA'=>$root.'/scripted']);
    check($exit===0 && is_file($root.'/scripted/community.sqlite') && !is_file($root.'/scripted/database.json')
        && !str_contains($out,$password),'scripted install defaults to SQLite without a server');
    $pdo=new PDO('sqlite:'.$root.'/scripted/community.sqlite');
    check((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn()===1
        && !(int)$pdo->query('SELECT COUNT(*) FROM boards')->fetchColumn(),'scripted install defaults to an empty forum');
    $pdo=null;
    $scripted=$root.'/scripted-demo';
    [$exit,$out]=$run(['install','OWNER@example.test','CommunityEx','Scripted site','--with-demo'],'',$password,['CX_DATA'=>$scripted]);
    check($exit===0 && !str_contains($out,$password) && is_file($scripted.'/community.sqlite'),
        'scripted install accepts the trailing demo option without prompting');
    checkInstalledDemo(new PDO('sqlite:'.$scripted.'/community.sqlite'),'Scripted site','CommunityEx','database',$password);
    $guided=$root.'/guided-demo';
    $input="Studio forum\nMira North\nOWNER@example.test\n\nsqlite\nyes\n";
    [$exit,$out]=$run('setup',$input."no\n",$password,['CX_DATA'=>$guided]);
    check($exit===0 && str_contains($out,'Setup cancelled') && !is_dir($guided),
        'selecting sample content does not confirm installation');
    [$exit,$out]=$run('setup',$input."yes\n",$password,['CX_DATA'=>$guided]);
    check($exit===0 && preg_match('/Include demo content[^\n]*\[no\]/i',$out)
        && !str_contains($out,$password) && is_file($guided.'/community.sqlite'),
        'interactive setup offers sample content as an explicit opt-in');
    check(preg_match('/Demo content\s+Yes/i',$out) && !str_contains($out,'Import forums'),
        'the installation review and next steps describe a populated forum');
    checkInstalledDemo(new PDO('sqlite:'.$guided.'/community.sqlite'),'Studio forum','Mira North',NATIVE_PRIVATE,$password);
    $server=$root.'/configured';
    mkdir($server,0700);
    file_put_contents($server.'/database.json','existing server config');
    [$exit,$out]=$run($headless,'',$password,['CX_DB_DRIVER'=>'sqlite','CX_DATA'=>$server]);
    check($exit!==0 && str_contains($out,'already exists') && file_get_contents($server.'/database.json')==='existing server config'
        && !is_file($server.'/community.sqlite'),'server installation blocks a scripted SQLite install');
    $selected=$root."/Owner's data/site";
    $input=str_repeat('x',61)."\nTest site\n!\nTest Owner\ninvalid\nOWNER@example.test\n".
        "relative\n$root/public/nested\n$root/../other\n$selected\nsqlite\n\nyes\n";
    [$exit,$out]=$run('setup',$input,$password);
    check($exit===0 && str_contains($out,'absolute path') && str_contains($out,'separate from the public') &&
        str_contains($out,'without dot segments') && str_contains($out,'valid email'),'setup re-prompts for invalid input');
    check(str_contains($out,'Review your installation') && str_contains($out,'Test Owner <owner@example.test>') &&
        str_contains($out,'CX_PASSWORD') && !str_contains($out,$password),'review shows identity and keeps the supplied secret private');
    check(is_file($root.'/public/index.php') && is_file($selected.'/community.sqlite') &&
        !file_exists($root.'/public/nested') && !file_exists($root.'/private'),'install respects the reviewed data directory');
    check(str_contains($out,'CX_DATA') && str_contains($out,'127.0.0.1:8080') && str_contains($out,'Import forums'),
        'setup explains local start and import');
    $pdo=new PDO('sqlite:'.$selected.'/community.sqlite');
    $owner=$pdo->query('SELECT name,email,password,role FROM users')->fetchAll(PDO::FETCH_ASSOC);
    $settings=$pdo->query('SELECT name,value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    check(!(int)$pdo->query('SELECT COUNT(*) FROM boards')->fetchColumn(),'interactive setup defaults to an empty forum');
    check(count($owner)===1 && $owner[0]['role']==='admin' && $owner[0]['email']==='owner@example.test' &&
        $owner[0]['name']==='Test Owner' && password_verify($password,$owner[0]['password']),'setup creates one administrator');
    check($settings['title']==='Test site' && $settings['registration']==='closed' && $settings['attachment_store']===NATIVE_PRIVATE
        && count(scandir($selected.'/attachments'))===2 && str_contains($out,'Private files'),
        'initial registration closed and default attachment folder created and tested');
    $pdo=null;
    $before=hash_file('sha256',$selected.'/community.sqlite');
    [$exit,$out]=$run('setup',"\n\nanother@example.test\n$selected\n");
    check($exit!==0 && str_contains($out,'already exist') && hash_file('sha256',$selected.'/community.sqlite')===$before,
        'existing installation is preserved');
    $stale=$root.'/stale';
    mkdir($stale,0700);
    file_put_contents($stale.'/community.sqlite-wal','test');
    [$exit,$out]=$run('setup',"\n\nanother@example.test\n$stale\n");
    check($exit!==0 && str_contains($out,'already exist') && !file_exists($stale.'/community.sqlite'),
        'stale WAL blocks installation');
    if (function_exists('symlink') && @symlink($root.'/public',$root.'/alias')) {
        [$exit,$out]=$run('setup',"\n\nanother@example.test\n$root/alias/private\n");
        check($exit!==0 && str_contains($out,'separate from the public') && !file_exists($root.'/public/private'),
            'a missing directory under an alias of the web root is rejected');
        if (PHP_OS_FAMILY==='Windows') rmdir($root.'/alias');
        else unlink($root.'/alias');
    }

    $media=realpath($dir).'/imported-media';
    $sqlOnly=$root.'/sql-only';
    [$exit,$out]=$run('setup',$defaults."database\nno\n",$password,['CX_DATA'=>$sqlOnly]);
    check($exit===0 && !is_dir($sqlOnly),'database storage requires confirmation');
    [$exit,$out]=$run('setup',$defaults."database\nyes\n",$password,['CX_DATA'=>$sqlOnly]);
    check($exit===0 && !file_exists($sqlOnly.'/attachments'),'explicit database storage creates no attachment folder');
    $pdo=new PDO('sqlite:'.$sqlOnly.'/community.sqlite');
    check($pdo->query("SELECT value FROM settings WHERE name='attachment_store'")->fetchColumn()==='database','SQL store selected');
    $pdo=null;
    $occupied=$root.'/occupied';
    mkdir($occupied,0700);
    file_put_contents($occupied.'/attachments','existing file');
    [$exit,$out]=$run('setup',$defaults."yes\n",$password,['CX_DATA'=>$occupied]);
    check($exit!==0 && !file_exists($occupied.'/community.sqlite') && file_get_contents($occupied.'/attachments')==='existing file',
        'unavailable private files stop setup without fallback to database storage');
    $files=realpath($dir).'/new attachments';
    $data=$root.'/attachments-test';
    mkdir($media,0700);
    mkdir($files,0700);
    $env=['CX_DATA'=>$data,'CX_UPLOADS'=>$media];
    $choose=$defaults."folder\n";
    [$exit,$out]=$run('setup',$choose."$files\nno\n",$password,$env);
    check($exit===0 && str_contains($out,'Setup cancelled') && !is_dir($data) && count(scandir($files))===2,
        'cancel a private path without storing the alias or writing a probe');
    $private=realpath($dir).'/private-data';
    mkdir($private,0700);
    [$exit,$out]=$run('setup',$choose."$private\ndatabase\nno\n",$password,['CX_DATA'=>$private]);
    check($exit===0 && str_contains($out,'separate private folder') && count(scandir($private))===2,
        'attachment directory cannot overlap private site data outside the application');
    [$exit,$out]=$run('setup',$choose."relative\n$root/public\n$root\n$media\n$files\nyes\n",$password,$env);
    check($exit===0 && str_contains($out,'existing absolute') && substr_count($out,'separate private folder')>=3
        && !str_contains($out,$password),'reject missing, app, public and imported media paths before selecting a private folder');
    $pdo=new PDO('sqlite:'.$data.'/community.sqlite');
    $map=json_decode(file_get_contents($data.'/native-storage.json'),true,flags:JSON_THROW_ON_ERROR);
    check($pdo->query("SELECT value FROM settings WHERE name='attachment_store'")->fetchColumn()==='posts' &&
        realpath($map['posts'])===realpath($files) && count(scandir($files))===2,'CLI saves alias only and removes the write probe');
    $pdo=null;
    $env['CX_DATA']=$root.'/preapproved';
    [$exit,$out]=$run(['native-storage','resources',$files],'',$password,$env);
    check($exit===0 && !is_file($env['CX_DATA'].'/community.sqlite'),'server operator may approve an alias before setup');
    [$exit,$out]=$run('setup',$choose."resources\nyes\n",$password,$env);
    check($exit===0 && str_contains($out,'Approved folder  resources'),'CLI accepts prior approval');
    $pdo=new PDO('sqlite:'.$env['CX_DATA'].'/community.sqlite');
    check($pdo->query("SELECT value FROM settings WHERE name='attachment_store'")->fetchColumn()==='resources','prior alias selected');
    $pdo=null;
    $env=['CX_DATA'=>$root.'/protected-data'];
    [$exit,$out]=$run('setup',$defaults."protected-web\nyes\n",$password,$env);
    check($exit===0 && str_contains($out,'CX_PROTECTED_WEB=1') && !is_dir($env['CX_DATA']) && !is_dir($root.'/public/attachments'),
        'protected web storage requires operator enablement');
    [$exit,$out]=$run('setup',$defaults."protected-web\nyes\n",$password,$env+['CX_PROTECTED_WEB'=>'1']);
    check($exit===0 && is_dir($root.'/public/attachments'),'explicit public storage creates the protected folder only in the disposable installation');
    $pdo=new PDO('sqlite:'.$env['CX_DATA'].'/community.sqlite');
    check($pdo->query("SELECT value FROM settings WHERE name='attachment_store'")->fetchColumn()==='protected-web',
        'protected storage uses a dedicated alias');
    $pdo=null;
    [$exit,$out]=$run('install',$defaults."yes\n");
    check($exit===0 && preg_match_all('/generated administrator password now: ([a-f0-9]{32})\b/i',$out,$generated)===1,
        'bare install opens the wizard and prints the generated password once');
    $pdo=new PDO('sqlite:'.$root.'/private/community.sqlite');
    $hash=$pdo->query("SELECT password FROM users WHERE name='Administrator' AND role='admin'")->fetchColumn();
    check(password_verify($generated[1][0],$hash),'generated password matches the installed account');

    // A raw BEGIN IMMEDIATE is not visible to PDO on PHP 8.3. A competing
    // connection must be excluded even before the first application write.
    global $db;
    $previous=$db??null;
    try {
        $db=connect(false,$root.'/private/community.sqlite');
        $pdo->exec('PRAGMA busy_timeout=10');
        $old=setting('title');
        atomic(function() use ($db,$pdo) {
            check($db->inTransaction(),'SQLite writer is tracked by PDO');
            $busy=false;
            try {$pdo->exec("UPDATE settings SET value=value WHERE name='title'");}
            catch (PDOException $e) {$busy=($e->errorInfo[1]??0)===5;}
            check($busy,'concurrent writes are excluded before the first read');
            configure('title','Staged');
        },true);
        check(!$db->inTransaction() && setting('title')===$old,'preview releases the writer without committing');
        try {atomic(function(){ configure('title','Interrupted'); throw new RuntimeException('cancel'); });}
        catch (RuntimeException $e) {if ($e->getMessage()!=='cancel') throw $e;}
        check(!$db->inTransaction() && setting('title')===$old,'interrupted write rolls back');
        atomic(fn()=>configure('title','Committed'));
        check(!$db->inTransaction() && setting('title')==='Committed','commit releases writer');
    } finally {
        $pdo=null;
        $db=$previous;
    }
}
