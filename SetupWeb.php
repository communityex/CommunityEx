<?php
declare(strict_types=1);

/**
 * CLI and browser installations share the same exclusive lock and publisher.
 * Only the CLI creates the setup file. A missing or unreadable file fails closed.
 */
final class CommunitySetup {
    private const FILE='.communityex-setup';
    private const OFF='Setup is unavailable.';
    private const BUSY='Another setup operation is in progress. Try again shortly.';
    private const STORAGE='Check permissions on the private data directory.';
    private const KEY_TRIES=8;

    private static function folder(bool $create): string {
        clearstatcache(true);
        $path=rtrim(dataDir(),'/\\');
        ensure($path!=='' && !str_starts_with(str_replace('\\','/',$path),'//')
            && !preg_match('~^[a-z][a-z0-9+.-]*://|^[a-z]:$~i',$path) && !is_link($path),
            'Choose a private local data directory.');
        if ($create && !is_dir($path)) {
            require_once __DIR__.'/Installer.php';
            if (!preg_match('~^(?:[a-z]:)?/~i',str_replace('\\','/',$path))) $path=getcwd().DIRECTORY_SEPARATOR.$path;
            $path=installerDirectory($path);
            ensure(@mkdir($path,0700,true) || is_dir($path),self::STORAGE);
        }
        $root=realpath($path);
        $web=realpath(__DIR__.'/public')?:__DIR__.'/public';
        ensure($root && is_dir($root) && dirname($root)!==$root && !is_link($path)
            && !str_starts_with(nativePathKey($root),nativePathKey($web))
            && !str_starts_with(nativePathKey($web),nativePathKey($root)),
            'Choose a private data directory outside the public web root.');
        return $root;
    }

    private static function fresh(string $root,bool $cli): void {
        clearstatcache(true);
        ensure(!DatabaseConfig::installed($root),$cli?'Database already exists. Use a new data directory.':self::OFF,404);
        foreach (['','-wal','-shm','-journal'] as $suffix) {
            $path=$root.'/community.sqlite'.$suffix;
            ensure(!file_exists($path) && !is_link($path),$cli?'Database already exists. Use a new data directory.':self::OFF,404);
        }
    }

    // Open without truncating. Verify the locked file still matches the private
    // directory entry before rotating a key or changing any setup state.
    private static function locked(bool $cli,callable $operation): mixed {
        $mask=umask(0077);
        $file=null;
        try {
            $root=self::folder($cli);
            self::fresh($root,$cli);
            $path=$root.'/'.self::FILE;
            if ($cli && !file_exists($path) && !is_link($path)) $file=@fopen($path,'x+b');
            if (!$file) {
                ensure(is_file($path) && !is_link($path),$cli?self::STORAGE:self::OFF,404);
                $file=@fopen($path,'r+b');
            }
            ensure($file,$cli?self::STORAGE:self::OFF,404);
            ensure(flock($file,LOCK_EX|LOCK_NB),self::BUSY,409);
            self::fresh($root,$cli);
            $entry=@lstat($path);
            $opened=fstat($file);
            ensure($entry && $opened && ($entry['mode']&0170000)===0100000 && $entry['nlink']===1
                && $entry['dev']===$opened['dev'] && $entry['ino']===$opened['ino'],self::OFF,404);
            if ($cli && $opened['size']>0) self::read($file);
            $result=$operation($root,$file);
            if (DatabaseConfig::installed($root)) {
                // A published database independently disables the endpoint.
                // Erase the marker before closing it, then remove it on Windows too.
                @ftruncate($file,0);
                fclose($file);
                $file=null;
                @unlink($path);
            }
            return $result;
        } finally {
            if (is_resource($file)) fclose($file);
            umask($mask);
        }
    }

    private static function save($file,array $state): void {
        $json=json_encode($state,JSON_THROW_ON_ERROR);
        ensure(rewind($file) && ftruncate($file,0) && fwrite($file,$json)===strlen($json) && fflush($file) && fsync($file),self::STORAGE,503);
    }

    private static function read($file): array {
        $state=json_decode(stream_get_contents($file,1024),true,8);
        ensure(is_array($state) && in_array($state['phase']??'',['key','owner'],true)
            && is_int($state['expires']??null)
            && is_string($state['hash']??null) && preg_match('/^[a-f0-9]{64}$/D',$state['hash'])
            && is_int($state['attempts']??null) && $state['attempts']>=0,self::OFF,404);
        return $state;
    }

    public static function issue(): string {
        ensure(PHP_SAPI==='cli',self::OFF,404);
        return self::locked(true,static function(string $root,$file) {
            $key=bin2hex(random_bytes(32));
            self::save($file,['phase'=>'key','hash'=>hash('sha256',$key),'expires'=>time()+1800,'attempts'=>0]);
            return $key;
        });
    }

    // A browser-supplied server must never receive the operator's environment
    // password. The operator alone selects the CA file on the host.
    private static function browserDatabase(): array {
        $driver=field('db_driver',7);
        ensure(in_array($driver,['mysql','mariadb','pgsql','sqlite'],true),'Choose MySQL, MariaDB, PostgreSQL or SQLite.');
        if ($driver==='sqlite') return ['driver'=>'sqlite'];
        $port=field('db_port',5,false);
        $password=$_POST['db_password']??null;
        ensure(is_string($password) && $password!=='' && strlen($password)<=1024 && !str_contains($password,"\0"),
            'Enter the database password for the selected server.');
        return [
            'driver'=>$driver,'host'=>field('db_host',253),'port'=>$port===''?($driver==='pgsql'?'5432':'3306'):$port,
            'name'=>field('db_name',64),'user'=>field('db_user',32),'password'=>$password,
            'ca'=>(string)getenv('CX_DB_CA')
        ];
    }

    private static function publish(string $email,string $name,string $title,#[SensitiveParameter] string $password,
        #[SensitiveParameter] array $config): array {
        global $db;
        ensure(!isset($db),'Setup requires a new database connection.',409);
        $title=trim($title);
        $name=trim($name);
        $email=emailFor(trim($email));
        ensure(validName($name),'Choose a display name with 2 to 40 letters, digits, spaces, dots, underscores or hyphens.');
        ensure($title!=='' && mb_check_encoding($title,'UTF-8') && mb_strlen($title)<=60 && !preg_match('/[\x00-\x1f\x7f]/',$title),
            'Use 1 to 60 characters for the site name.');
        $hash=passwordFor($password);
        $owner=null;
        DatabaseConfig::install($config,static function(PDO $connection) use($title,$name,$email,$hash,&$owner): void {
            global $db;
            // The database publisher controls the transaction. Release our
            // reference before the publisher closes and moves a SQLite file.
            $db=$connection;
            try {
                configure('title',$title);
                configure('intro','Ask questions, share ideas and meet other members.');
                configure('registration','closed');
                $id=add('users',['name'=>$name,'email'=>$email,'password'=>$hash,'role'=>'admin','joined'=>time()]);
                verifyDatabase();
                $owner=one('SELECT id,version FROM users WHERE id=?',[$id]);
                ensure($owner,'Unable to verify the new administrator.',503);
            } finally {
                $db=null;
            }
        });
        return $owner;
    }

    public static function cli(string $email,string $name,string $title,#[SensitiveParameter] string $password,
        #[SensitiveParameter] ?array $config=null): void {
        ensure(PHP_SAPI==='cli',self::OFF,404);
        self::locked(true,static fn($root,$file)=>self::publish($email,$name,$title,$password,$config??DatabaseConfig::defaults()));
    }

    // An accepted key is consumed immediately. The owner form belongs only to
    // this rotated browser session, and reissuing a key revokes the old grant.
    private static function dispatch(string $root,$file): array {
        $state=self::read($file);
        ensure($state['expires']>time(),self::OFF,404);
        $post=$_SERVER['REQUEST_METHOD']==='POST';
        if ($state['phase']==='key') {
            ensure($state['attempts']<self::KEY_TRIES,'Setup paused. Issue a new key from the server console.',429);
            if (!$post) return [1,''];
            ensure(($_POST['action']??null)==='setup-key','Enter your current setup key first.',403);
            $key=$_POST['key']??null;
            if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D',$key) || !hash_equals($state['hash'],hash('sha256',$key))) {
                $state['attempts']++;
                self::save($file,$state);
                ensure($state['attempts']<self::KEY_TRIES,'Setup paused. Issue a new key from the server console.',429);
                http_response_code(403);
                return [1,'The setup key was not accepted. Check the latest key from the server console.'];
            }
            sessionFor(null);
            $grant=bin2hex(random_bytes(32));
            self::save($file,['phase'=>'owner','hash'=>hash('sha256',$grant),'expires'=>time()+900,'attempts'=>0]);
            $_SESSION['setup_grant']=$grant;
            return [0,''];
        }
        $grant=$_SESSION['setup_grant']??null;
        ensure(is_string($grant) && hash_equals($state['hash'],hash('sha256',$grant)),self::OFF,404);
        if (!$post) return [2,''];
        ensure(($_POST['action']??null)==='setup-owner','Reload the owner form to continue.',403);
        try {
            $password=secretField('password');
            ensure(hash_equals($password,secretField('confirm')),'The passwords do not match.');
            $owner=self::publish(field('email',254),field('name',40),field('title',60),$password,self::browserDatabase());
        } catch (Problem $e) {
            if ($e->getCode()!==422) throw $e;
            http_response_code(422);
            return [2,$e->getMessage()];
        }
        sessionFor($owner);
        $_SESSION['setup_done']=time()+120;
        return [0,''];
    }

    public static function web(): never {
        header('Cache-Control: private, no-store');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
        ensure(count($_GET)===1 && ($_GET['p']??null)==='setup',self::OFF,404);
        $method=$_SERVER['REQUEST_METHOD'];
        ensure($method==='GET' || $method==='POST','Method not allowed.',405);
        if ($method==='POST') {
            ensure(is_string($_POST['csrf']??null) && isset($_SESSION['csrf']) && hash_equals($_SESSION['csrf'],$_POST['csrf']),
                'Form expired. Reload and try again.',403);
        }
        if ($method==='GET' && !empty($_SESSION['uid']) && ($_SESSION['setup_done']??0)>time() && DatabaseConfig::installed(dataDir())) {
            unset($_SESSION['setup_done']);
            self::render(3,'');
            exit;
        }
        [$step,$error]=self::locked(false,self::dispatch(...));
        if (!$step) redirectTo('?p=setup');
        self::render($step,$error);
        exit;
    }

    private static function render(int $step,string $error): void {
        $heading=[1=>'Connect your server',2=>'Create your community',3=>'Your community is ready'][$step];
        $driver=$step===2?($_POST['db_driver']??DatabaseConfig::driver()):null;
        if (!in_array($driver,['sqlite','mysql','mariadb','pgsql'],true)) $driver=DatabaseConfig::DEFAULT_DRIVER;
        ?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?=esc($heading)?> · CommunityEx</title>
<link rel="icon" href="mark.svg"><link rel="stylesheet" href="theme.css?v=6">
<?php if ($step===2): ?><script src="app.js?v=7" defer></script><?php endif;?></head>
<body><header><div class="wrap narrow row mast"><div class="brand"><img src="mark.svg" width="35" height="35" alt="">Community<span>Ex</span></div></div></header>
<main class="wrap narrow stack">
<section class="hero"><div><h1><?=esc($heading)?></h1><p>Installation · Step <?=$step?> of 3</p></div></section>
<section class="card pad">
<?php if ($error!==''): ?><p class="notice" role="alert"><?=esc($error)?></p><?php endif;?>
<?php if ($step===3):?>
<h2>Choose your next step</h2>
<p>You’re signed in as the owner. Registration is closed, and the installer has been disabled.</p>
<p>If you’re moving a community, import your backup before adding forums or members. For a new site, start with your first discussion forum.</p>
<div class="tools"><a class="btn primary" href="?p=imports">Import forums</a><a class="btn soft" href="?p=admin#form">Create a forum</a></div>
<p><a class="more" href="?p=settings">Set up two-step sign-in</a> before inviting your members.</p>
<?php else:?>
<form class="stack" method="post" action="?p=setup">
<input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>">
<?php if ($step===1):?>
<input type="hidden" name="action" value="setup-key">
<label>Single-use setup key<input name="key" type="password" autocomplete="off" minlength="64" maxlength="64" spellcheck="false" required autofocus></label>
<small>Enter the key from <code>php console.php setup-web</code>. It expires after 30 minutes. Keep the key out of the address bar.</small>
<button class="primary">Verify setup key</button>
<?php else:?>
<input type="hidden" name="action" value="setup-owner">
<small>Finish within 15 minutes in this browser. Registration starts closed.</small>
<h2>Database</h2>
<label>Database engine<select name="db_driver" data-destination required>
<?php foreach (['sqlite'=>'SQLite','mysql'=>'MySQL','mariadb'=>'MariaDB','pgsql'=>'PostgreSQL'] as $value=>$name):?>
<option value="<?=$value?>"<?=$value===$driver?' selected':''?>><?=$name?></option>
<?php endforeach;?></select></label>
<small data-for="sqlite">SQLite stores this forum in a private file on your server. No database server or credentials are needed.</small>
<div class="stack" data-for="mysql mariadb pgsql">
<small>Prepare a dedicated empty database and a user with access to it. For remote servers, configure the trusted CA file in <code>CX_DB_CA</code> on the web host.</small>
<div class="tools">
<label class="grow">Host<input name="db_host" value="127.0.0.1" maxlength="253" autocomplete="off" spellcheck="false"></label>
<label>Port (optional)<input name="db_port" placeholder="Default" maxlength="5" inputmode="numeric" autocomplete="off"></label>
</div>
<small>The default port is 3306 for MySQL and MariaDB or 5432 for PostgreSQL.</small>
<label>Database name<input name="db_name" maxlength="64" autocomplete="off" spellcheck="false"></label>
<label>Database user<input name="db_user" maxlength="32" autocomplete="off" spellcheck="false"></label>
<label>Database password<input type="password" name="db_password" maxlength="1024" autocomplete="off"></label>
<small>Keep the database connection settings in the private data directory outside the web root.</small>
</div>
<h2>Community owner</h2>
<?=input('title','Site name','','text',60)?>
<?=input('name','Owner display name','','text',40)?>
<label>Owner email<input name="email" type="email" maxlength="254" autocomplete="username" required></label>
<label>Password<input name="password" type="password" autocomplete="new-password" minlength="15" maxlength="512" required aria-describedby="requirements"></label>
<small id="requirements">Use a unique passphrase with at least 15 characters and no more than 512 bytes.</small>
<label>Confirm password<input name="confirm" type="password" autocomplete="new-password" minlength="15" maxlength="512" required></label>
<button class="primary">Install CommunityEx</button>
<?php endif;?></form>
<?php endif;?></section></main>
<footer class="wrap narrow row"><span>CommunityEx <?=esc(VERSION)?></span></footer></body></html><?php
    }
}

function issueSetupKey(): string {
    return CommunitySetup::issue();
}
function createDatabaseForSetup(string $email,string $name,string $title,#[SensitiveParameter] string $password,
    #[SensitiveParameter] ?array $config=null): void {
    CommunitySetup::cli($email,$name,$title,$password,$config);
}
function setupWeb(): never {
    CommunitySetup::web();
}
