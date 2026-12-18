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

function installerWizard(): void {
    ensure(PHP_SAPI==='cli','Use the command line for setup.');
    foreach (['pdo_sqlite','mbstring','dom','fileinfo','zlib','session','filter'] as $ext) {
        ensure(extension_loaded($ext),"Enable the PHP $ext extension before setup.");
    }
    ensure(defined('PASSWORD_ARGON2ID'),'Install PHP with Argon2id support.');
    ensure(!is_link(__DIR__.'/public') && (!file_exists(__DIR__.'/public') || is_dir(__DIR__.'/public')),'Invalid public directory.');
    echo "CommunityEx setup\nPress Enter to accept a value in brackets. No files change before confirmation.\n";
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
    echo "Store SQLite and sessions on a local disk outside public and any shared or synchronized folders.\n";
    $default=dataDir();
    ensure(mb_check_encoding($default,'UTF-8') && !preg_match('/\p{Cc}/u',$default),'Invalid CX_DATA value.');
    $dir=installerPrompt('Private data directory',$default,'installerDirectory');
    $password=getenv('CX_PASSWORD')?'Use CX_PASSWORD from the environment':'Generate a password and display it once';
    echo "\nReview your installation\n",
        "  Site           $title\n  Administrator  $owner <$email>\n  Password       $password\n",
        "  Registration   Closed\n  Private data   $dir\n  Web root       ".__DIR__."/public\n",
        "Setup will create a new database and refresh the public web files.\n";
    $answer=installerPrompt('Install now? Enter yes to continue','no',static fn(string $v): string=>strtolower($v));
    if ($answer!=='yes') {
        echo "Setup cancelled. No files changed.\n";
        return;
    }

    // Recheck after the pause and use the same installer as scripted installs.
    ensure(installerDirectory($dir)===$dir,'The selected directory changed. Run setup again.');
    ensure(putenv('CX_DATA='.$dir),'Cannot select the private data directory.');
    install($email,$owner,$title);

    echo "\nKeep CX_DATA set for the web server and future console commands. Serve only the public folder.\n",
        "For local testing, run these commands from the CommunityEx source directory.\n";
    if (PHP_OS_FAMILY==='Windows') {
        echo "Windows PowerShell\n",
            "Remove-Item Env:CX_PASSWORD -ErrorAction SilentlyContinue\n",
            "\$env:CX_DATA = '".str_replace("'","''",$dir)."'\n",
            "\$env:CX_LOCAL_ONLY = '1'\n";
    } else {
        echo "Linux or macOS shell\nunset CX_PASSWORD\nexport CX_DATA='".str_replace("'","'\\''",$dir)."'\nexport CX_LOCAL_ONLY=1\n";
    }
    echo "php -S 127.0.0.1:8080 -t public router.php\n",
        "Open http://127.0.0.1:8080/ and sign in with the owner email and password.\n",
        "For a new community, create your first forum in Administration.\n",
        "For migration, keep this installation empty and registration closed.\n",
        "Create this private folder and put a copy of a .sql or .sql.gz backup inside it.\n",
        $dir.DIRECTORY_SEPARATOR."import-inbox\n",
        "Choose Administration > Import forums and review the preview before applying it.\n",
        "See MIGRATION.md for large backups, media folders and permission checks.\n";
}
