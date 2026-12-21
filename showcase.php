<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
umask(0077);

require_once __DIR__.'/Database.php';
require_once __DIR__.'/ChatSchema.php';
require_once __DIR__.'/DemoSample.php';
require_once __DIR__.'/DemoShowcase.php';

function showcaseSeed(#[SensitiveParameter] string $password): void {
    global $db;
    $db=connect(true);
    try {
        chatInstall($db);
        atomic(static function() use ($db,$password) {
            demoSample($db);
            foreach (['title'=>'CommunityEx','friendly_urls'=>'1','registration'=>'closed',
                'login_identity'=>'username','attachment_types'=>'','demo'=>'1'] as $name=>$value) configure($name,$value);
            selectNativeStorage('database');
            DemoShowcase::seed();
            $now=time();
            $project=add('collections',['name'=>'CommunityEx','access'=>'public']);
            $release=add('downloads',['collection'=>$project,'title'=>'CommunityEx','version'=>VERSION,
                'description'=>'The official CommunityEx release for self-hosted forums. Download the ZIP from GitHub and follow the installation guide.',
                'author'=>13,'created'=>$now,'updated'=>$now]);
            ensure($release===4 && $project===4,'Sample download numbering changed.');
            configure('download_external_'.$release,json_encode(['url'=>DemoShowcase::releaseUrl(),'bytes'=>null],JSON_THROW_ON_ERROR));
            add('users',['name'=>'Visitor','email'=>'visitor@example.test','role'=>'member','listed'=>0,
                'password'=>passwordFor($password),'joined'=>$now]);
            ensure(!value("SELECT 1 FROM users WHERE role<>'member' OR (name<>'Visitor' AND password IS NOT NULL)"),'Unexpected sample account.');
            verifyDatabase();
        });
    } finally {
        $db=null;
    }
}

// The built-in server never sees the project or private data as its document
// root. Copy only versioned browser assets, even from an existing installation.
function showcaseAssets(string $web): void {
    ensure(mkdir($web,0700),'Cannot create demo web directory.');
    $files=json_decode(file_get_contents(__DIR__.'/ReleaseFiles.json'),true,4,JSON_THROW_ON_ERROR);
    foreach ($files as $name=>$hash) {
        if (!preg_match('/^[A-Za-z0-9_-]+\.(?:js|css|svg)$/D',$name)) continue;
        $src=__DIR__.'/'.$name;
        ensure(is_file($src) && !is_link($src) && filesize($src)<=4194304,'Invalid browser asset.');
        $bytes=file_get_contents($src);
        ensure(is_string($bytes),'Cannot read browser asset.');
        // Windows Git can check out these text files with CRLF. Accept only
        // the original release bytes or their exact LF reconstruction.
        if (hash('sha256',$bytes)!==$hash) $bytes=str_replace("\r\n","\n",$bytes);
        ensure(hash('sha256',$bytes)===$hash,'An asset differs from ReleaseFiles.json. Use a clean release.');
        ensure(file_put_contents($web.'/'.$name,$bytes)===strlen($bytes),'Cannot write browser asset.');
    }
    foreach (['theme.css','app.js','cx-exchange.css','cx-exchange.svg','cx-bubbles.svg'] as $name)
        ensure(is_file($web.'/'.$name),'Demo assets missing. Use the complete release.');
}

function showcaseWorkspace(): string {
    // Never inherit credentials or configuration for a real CommunityEx site.
    foreach (array_keys(getenv()) as $key)
        if (str_starts_with(strtoupper($key),'CX_') || $key==='PHP_CLI_SERVER_WORKERS') ensure(putenv($key),'Cannot isolate environment.');
    $id=bin2hex(random_bytes(16));
    $base=realpath(sys_get_temp_dir());
    ensure($base!==false,'No system temporary directory.');
    $root=$base.DIRECTORY_SEPARATOR.'communityex-demo-'.$id;
    ensure(mkdir($root,0700),'Cannot create a private demo directory.');
    foreach (['CX_DATA'=>$root,'CX_DB_DRIVER'=>'sqlite','CX_LOCAL_ONLY'=>'1','CX_SHOWCASE'=>$id,
        'CX_LOCAL_COOKIE'=>'communityex'.substr($id,0,16),'CX_UPDATE_OFFLINE'=>'1'] as $key=>$value)
        ensure(putenv($key.'='.$value),'Cannot set up the temporary demo.');
    return $root;
}

function showcaseRun(array $args): int {
    requireSupportedPhp();
    $port=$args[1]??'8080';
    $check=$port==='--check';
    ensure(count($args)<=2 && ($check || (preg_match('/^[1-9][0-9]{3,4}$/D',$port) && (int)$port>=1024 && (int)$port<=65535)),
        'Use php showcase.php [1024-65535] or php showcase.php --check.');
    foreach (['pdo_sqlite','mbstring','dom','fileinfo','session','zlib'] as $ext)
        ensure(extension_loaded($ext),"Enable $ext for PHP CLI.");
    ensure(defined('PASSWORD_ARGON2ID'),'Enable PHP with Argon2id support.');
    ensure($check || function_exists('proc_open'),'Enable proc_open for your local PHP CLI.');
    $root=showcaseWorkspace();
    $web=$root.DIRECTORY_SEPARATOR.'web';
    echo "Disposable sample folder  $root\n";
    showcaseAssets($web);
    $password=bin2hex(random_bytes(12));
    showcaseSeed($password);
    if ($check) {
        echo 'CommunityEx '.VERSION." sample and database verified.\n";
        return 0;
    }
    $host='127.0.0.1:'.$port;
    $cmd=[PHP_BINARY];
    if ($ini=php_ini_loaded_file()) array_push($cmd,'-c',$ini);
    array_push($cmd,'-d','display_errors=0','-d','expose_php=0','-S',$host,'-t',$web,__DIR__.'/DemoRouter.php');
    $process=proc_open($cmd,[0=>STDIN,1=>STDOUT,2=>STDERR],$pipes,__DIR__,null,['bypass_shell'=>true]);
    ensure(is_resource($process),'Could not start PHP’s local server.');
    echo "CommunityEx ".VERSION."   http://$host/\n";
    echo "Member  Visitor\nTemporary password  $password\n";
    echo "Use sample data only. Press Ctrl+C to stop. Run the command again for a fresh forum.\n";
    return proc_close($process);
}

if (realpath($_SERVER['SCRIPT_FILENAME']??'')!==__FILE__) return;
try {exit(showcaseRun($argv));}
catch (Throwable $e) {fwrite(STDERR,'CommunityEx demo: '.$e->getMessage().PHP_EOL);exit(1);}
