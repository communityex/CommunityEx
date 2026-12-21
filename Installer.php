<?php
declare(strict_types=1);

// The CLI owns the private directory. No path is accepted from a web form.
function installerDirectory(string $path): string {
    ensure($path!=='' && mb_check_encoding($path,'UTF-8') && !preg_match('/\p{Cc}/u',$path),'Enter a local absolute directory.');
    $windows=PHP_OS_FAMILY==='Windows';
    if ($windows) $path=str_replace('\\','/',$path);
    ensure($windows?preg_match('~^[a-z]:/~iD',$path):($path[0]==='/' && !str_starts_with($path,'//')),
        'Use an absolute path on a local drive.');
    $parts=explode('/',rtrim(substr($path,$windows?3:1),'/'));
    foreach ($parts as $part) {
        ensure(!in_array($part,['','.','..'],true),'Choose a dedicated directory without dot segments.');
        if ($windows) ensure(!preg_match('/[<>:"|?*]|[. ]$|^(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|$)/iD',$part),'Invalid Windows folder name.');
    }

    // Resolve the existing parent before adding any missing components. The
    // final folder often does not exist yet, including on a fresh checkout.
    clearstatcache(true);
    $dir=$windows?str_replace('/','\\',rtrim($path,'/')):rtrim($path,'/');
    $suffix='';
    while (!file_exists($dir)) {
        ensure(!is_link($dir) && dirname($dir)!==$dir,'Cannot resolve the private directory.');
        $suffix=DIRECTORY_SEPARATOR.basename($dir).$suffix;
        $dir=dirname($dir);
    }
    $parent=realpath($dir);
    ensure($parent && is_dir($parent) && ($windows || is_writable($parent)),'Choose a writable private directory.');
    $full=rtrim($parent,DIRECTORY_SEPARATOR).$suffix;
    ensure($full!=='' && $full!==dirname($full) && !preg_match('/\p{Cc}/u',$full),'Choose a dedicated private directory.');
    $data=mb_strtolower(nativePathKey($full));
    $public=mb_strtolower(nativePathKey(__DIR__.'/public'));
    ensure(!str_starts_with($data,$public) && !str_starts_with($public,$data),'Keep data separate from the public directory.');
    ensure(!DatabaseConfig::installed($full),'An installation already exists there. Choose another directory.');
    foreach (['','-wal','-shm','-journal'] as $tail) {
        $file=$full.'/community.sqlite'.$tail;
        ensure(!file_exists($file) && !is_link($file),'An installation or SQLite files already exist there. Choose another directory.');
    }
    return $full;
}

function installerPrompt(string $label, string $default, callable $validate): string {
    while (true) {
        echo $label, $default===''?'':" [$default]",' > ';
        $line=fgets(STDIN);
        ensure($line!==false,'Input ended. Setup cancelled before installation.');
        $value=trim($line," \r\n");
        try {
            ensure(mb_check_encoding($value,'UTF-8') && !preg_match('/\p{Cc}/u',$value),'Enter plain text in UTF-8.');
            return $validate($value===''?$default:$value);
        } catch (Problem $e) {
            echo $e->getMessage(),"\n";
        }
    }
}

function installerDatabase(): array {
    $config=DatabaseConfig::defaults();
    $config['driver']=installerPrompt('Database engine (sqlite, mysql, mariadb or pgsql)',$config['driver'],static function(string $v): string {
        $engine=strtolower($v);
        ensure(in_array($engine,['sqlite','mysql','mariadb','pgsql'],true),'Choose sqlite, mysql, mariadb or pgsql.');
        return $engine;
    });
    if ($config['driver']==='sqlite') {
        ensure(extension_loaded('pdo_sqlite'),'Enable pdo_sqlite for SQLite.');
        return ['driver'=>'sqlite'];
    }

    $pg=$config['driver']==='pgsql';
    $extension=$pg?'pdo_pgsql':'pdo_mysql';
    ensure(extension_loaded($extension),"Enable $extension for the chosen database.");
    echo "Use an empty database dedicated to CommunityEx. Set CX_DB_CA for a remote TLS connection.\n";
    $config['host']=installerPrompt('Database host',$config['host'],static function(string $v): string {
        ensure(filter_var($v,FILTER_VALIDATE_IP) || filter_var($v,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME),
            'Enter a hostname or IP address.');
        return $v;
    });
    $port=getenv('CX_DB_PORT')?:($pg?'5432':'3306');
    $config['port']=installerPrompt('Database port',$port,static function(string $v): string {
        ensure(preg_match('/^[1-9][0-9]{0,4}$/D',$v) && (int)$v<=65535,'Enter a port from 1 to 65535.');
        return $v;
    });
    $config['name']=installerPrompt('Database name',$config['name']?:'communityex',static function(string $v) use($pg): string {
        $max=$pg?63:64;
        ensure(preg_match('/^[A-Za-z0-9_]+$/D',$v) && strlen($v)<=$max,"Use 1 to $max letters, numbers or underscores.");
        return $v;
    });
    $config['user']=installerPrompt('Database user',$config['user']?:'communityex',static function(string $v): string {
        ensure(preg_match('/^[A-Za-z0-9_.-]{1,32}$/D',$v),'Use 1 to 32 letters, numbers, dots, underscores or hyphens.');
        return $v;
    });
    $config['create']=installerPrompt('Create a new database? Existing databases will never be replaced (yes/no)','no',
        static function(string $answer): string {
            ensure(in_array(strtolower($answer),['yes','no'],true),'Enter yes or no.');
            return strtolower($answer);
        })==='yes';
    if ($config['create']) {
        echo "The forum login must already exist. Grant it access to this database name.\n",
             "For a one-time creator login, set CX_DB_CREATOR and CX_DB_CREATOR_PASSWORD in this process environment.\n";
        $creator=installerPrompt('Database server login (root, postgres or delegated user, or type same for the forum login)',
            (string)(getenv('CX_DB_CREATOR')?:($pg?'postgres':'root')),static function(string $v):string {
                ensure(preg_match('/^[A-Za-z0-9_.-]{1,32}$/D',$v),'Enter a database server login.');
                return $v;
            });
        if ($creator==='same') $creator='';
        // No echoed password prompt. A private process variable works on both
        // Windows and Unix, and never becomes part of the command arguments.
        $secret=$creator===''?'':(string)getenv('CX_DB_CREATOR_PASSWORD');
        ensure(($creator==='')===($secret===''),'Set CX_DB_CREATOR_PASSWORD privately before setup, or use the browser installer.');
        if ($creator!=='') $config['creator']=['user'=>$creator,'password'=>$secret];
    }
    // Never echo the database password or accept it on a command line.
    ensure($config['password']!=='','Set CX_DB_PASSWORD in your terminal environment and restart setup.');
    return $config;
}

function installerWizard(): void {
    ensure(PHP_SAPI==='cli','Use the command line for setup.');
    foreach (['mbstring','dom','fileinfo','zlib','session','filter'] as $ext) {
        ensure(extension_loaded($ext),"Enable the PHP $ext extension before setup.");
    }
    ensure(defined('PASSWORD_ARGON2ID'),'Install PHP with Argon2id support.');
    ensure(!is_link(__DIR__.'/public') && (!file_exists(__DIR__.'/public') || is_dir(__DIR__.'/public')),'Invalid public directory.');
    echo "CommunityEx setup\nPress Enter to accept a value in brackets. No files change before confirmation.\n";
    echo "SQLite is the default and needs no database server. For MySQL, MariaDB or PostgreSQL (pgsql), set CX_DB_PASSWORD in the environment first.\n";
    if (!extension_loaded('gd')) echo "Optional GD is unavailable. Image previews may be limited.\n";
    if (!extension_loaded('curl')) echo "Enable cURL before using the REST importer or CAPTCHA.\n";
    $title=installerPrompt('Site title','CommunityEx',static function(string $s): string {
        ensure($s!=='' && mb_strlen($s)<=60,'Use 1 to 60 characters for the site title.');
        return $s;
    });
    $owner=installerPrompt('Owner display name','Administrator',static function(string $s): string {
        ensure(validName($s),'Start with a letter or digit. Use 2 to 40 letters, numbers, spaces, dots, hyphens or underscores.');
        return $s;
    });
    $email=installerPrompt('Owner sign-in email','','emailFor');
    echo "Keep database settings, sessions and any SQLite files on a local disk outside public and any shared or synchronized folders.\n";
    $default=dataDir();
    ensure(mb_check_encoding($default,'UTF-8') && !preg_match('/\p{Cc}/u',$default),'Invalid CX_DATA value.');
    $dir=installerPrompt('Private data directory',$default,'installerDirectory');
    // Resolve defaults against the new site even when the shell was originally
    // configured for an existing installation using a different engine.
    ensure(putenv('CX_DATA='.$dir),'Cannot select the private data directory.');
    $config=installerDatabase();
    echo "Demo content adds public forums, fictional profiles, posts, events and sample files. They stay on your site until you remove them.\n",
        "Your site name and administrator account stay as entered. Registration stays closed and the sample members cannot sign in.\n",
        "Choose no for a blank forum or to import an existing community.\n";
    $withDemo=installerPrompt('Include demo content? (yes/no)','no',static function(string $answer): string {
        ensure(in_array(strtolower($answer),['yes','no'],true),'Enter yes or no.');
        return strtolower($answer);
    })==='yes';
    $engine=['mysql'=>'MySQL','mariadb'=>'MariaDB','pgsql'=>'PostgreSQL','sqlite'=>'SQLite'][$config['driver']];
    $summary=$config['driver']==='sqlite'?'Private local file':$config['name'].' on '.$config['host'].' port '.$config['port'].' as '.$config['user'];
    if ($config['create']??false) $summary.=' (create new database)';
    $password=getenv('CX_PASSWORD')?'Use CX_PASSWORD from the environment':'Generate a password and display it once';
    echo "\nReview your installation\n",
        "  Site           $title\n  Administrator  $owner <$email>\n  Password       $password\n",
        "  Demo content   ",$withDemo?'Yes · public sample content':'No · empty forum',"\n",
        "  Registration   Closed\n  Private data   $dir\n  Web root       ".__DIR__."/public\n",
        "  Database       $engine · $summary\n  Attachments    Private files · $dir/attachments (default)\n",
        "Attachments use monthly folders and are stored unencrypted. Back up the private data directory.\n",
        "Setup will create the forum tables and refresh the public web files.\n";
    $store=NATIVE_PRIVATE;
    $webOption=ProtectedStorage::available();
    if ($webOption) echo "The protected-web option stores files unencrypted in public/attachments. The web server must deny direct access.\n";
    else echo "To enable protected-web, first verify the web server or local router denies /attachments, then set CX_PROTECTED_WEB=1.\n";
    $answer=installerPrompt('Install now? Enter yes for private files, database to store files in SQL, folder for a custom path'.($webOption?' or protected-web':''),'no',
        static fn(string $v): string=>strtolower($v));
    if ($answer==='database') {
        $store='database';
        $answer=installerPrompt('Store new attachments in the database? Enter yes to install','no',static fn(string $v): string=>strtolower($v));
    } elseif ($answer==='protected-web' && $webOption) {
        $store='protected-web';
        echo "Back up public/attachments and the private data directory together. Verify that direct web access is denied.\n";
        $answer=installerPrompt('Install with protected-web? Enter yes to continue','no',static fn(string $v): string=>strtolower($v));
    } elseif ($answer==='folder') {
        echo "Use an existing writable directory outside the application, web root, data and imported media folders.\n",
            "The web server needs write access. Back this folder up separately.\n";
        foreach (nativeStores() as $alias=>$path) if ($alias!=='protected-web') echo "Approved folder  $alias\n";
        $store=installerPrompt('New post attachments (absolute folder path, approved alias or database)',NATIVE_PRIVATE,
            static function(string $value): string {
                if ($value===NATIVE_PRIVATE || $value==='database') return $value;
                ensure($value!=='protected-web','Choose protected-web at the installation prompt instead.');
                $stores=nativeStores();
                if (isset($stores[$value])) {
                    nativeRoot($stores[$value],true);
                    return $value;
                }
                $path=nativeRoot($value,true);
                foreach ($stores as $alias=>$existing) {
                    if ($alias!=='protected-web' && nativePathKey($path)===nativePathKey($existing)) return $alias;
                }
                ensureNativeSeparation($path);
                return $path;
            });
        echo "New post attachments will use ".match ($store) {
            'database'=>'the database',NATIVE_PRIVATE=>$dir.'/attachments',default=>$store
        }.".\n";
        $answer=installerPrompt('Install now? Enter yes to continue','no',static fn(string $v): string=>strtolower($v));
    }
    if ($answer!=='yes') {
        echo "Setup cancelled. No files changed.\n";
        return;
    }

    // Recheck after the pause and use the same installer as scripted installs.
    ensure(installerDirectory($dir)===$dir,'The selected directory changed. Run setup again.');
    install($email,$owner,$title,$config,$store,$withDemo);

    echo "\nKeep CX_DATA set for the web server and future console commands. Serve only the public folder.\n",
        "For local testing, run these commands from the CommunityEx source directory.\n";
    if (PHP_OS_FAMILY==='Windows') {
        echo "Windows PowerShell\n",
            "Remove-Item Env:CX_PASSWORD,Env:CX_DB_PASSWORD -ErrorAction SilentlyContinue\n",
            "\$env:CX_DATA = '".str_replace("'","''",$dir)."'\n",
            "\$env:CX_LOCAL_ONLY = '1'\n";
    } else {
        echo "Linux or macOS shell\nunset CX_PASSWORD CX_DB_PASSWORD\nexport CX_DATA='".str_replace("'","'\\''",$dir)."'\nexport CX_LOCAL_ONLY=1\n";
    }
    echo "php -S 127.0.0.1:8080 -t public router.php\n",
        "Open http://127.0.0.1:8080/ and sign in with the owner email and password.\n";
    if ($withDemo) {
        echo "The sample forums, discussions and files are public. Review them before inviting members. Registration remains closed.\n";
        return;
    }
    echo "For a new community, create your first forum in Administration.\n",
        "For migration, keep this installation empty and registration closed.\n",
        "Create this private folder and put a copy of a .sql or .sql.gz backup inside it.\n",
        $dir.DIRECTORY_SEPARATOR."import-inbox\n",
        "Choose Administration > Import forums and review the preview before applying it.\n",
        "See MIGRATION.md for large backups, media folders and permission checks.\n";
}
