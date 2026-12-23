<?php
declare(strict_types=1);
require_once __DIR__.'/UpgradeRelease.php';

final class UpgradeAdmin {
    private const RELEASE='https://github.com/communityex/CommunityEx/releases/tag/v';

    private static function supported():bool {
        return Assurance::validProfile() && !Assurance::restricted()
            && !defined('HOSTED_GAME') && !defined('HOSTED_PATH');
    }
    private static function permitted():bool {
        global $admin;
        return $admin && self::supported();
    }
    private static function state():array {
        $meta=json_decode(setting('update_release','{}'),true,4);
        $version=$meta['version']??'';
        if (!is_string($version) || !preg_match('/^(?:0|[1-9][0-9]{0,4})(?:\.(?:0|[1-9][0-9]{0,4})){2}$/D',$version)) $version='';
        $bytes=$meta['size']??0;
        return [$version,(int)($meta['checked']??0),is_int($bytes) && $bytes>0 && $bytes<=UpgradeRelease::MAX_ZIP?$bytes:0];
    }
    private static function hiddenKey():string {
        return 'update_hidden_'.member();
    }
    private static function online():bool {
        return getenv('CX_UPDATE_OFFLINE')!=='1';
    }
    private static function automatic():bool {
        return setting('update_checks','1')==='1';
    }
    private static function due():bool {
        if (!self::online() || !self::automatic() || !is_file(__DIR__.'/ReleaseFiles.json')) return false;
        [, $last]=self::state();
        return max($last,(int)setting('update_attempt','0'))<=time()-86400;
    }
    private static function check(bool $explicit,bool $background=false):void {
        if (!$explicit) {
            if ((!$background && ($_SERVER['REQUEST_METHOD']??'')!=='GET') || !self::due()) return;
            // Claim a check briefly under the write lock. Never hold a DB
            // transaction while waiting for the release service.
            $due=atomic(static function(){
                [, $last]=self::state();
                if (max($last,(int)setting('update_attempt','0'))>time()-86400) return false;
                configure('update_attempt',(string)time());
                return true;
            });
            if (!$due) return;
        }
        try {
            ensure(self::online(),'This site is offline for release checks. Ask the operator for a pinned ZIP.',403);
            $latest=UpgradeRelease::latest();
            atomic(static function()use($latest) {
                // Size is only a display hint. Installation verifies the release independently.
                configure('update_release',json_encode(['checked'=>time(),'version'=>$latest['version'],'size'=>$latest['size']],JSON_THROW_ON_ERROR));
                configure('update_failure','0');
            });
        } catch (Throwable $e) {
            configure('update_failure','1');
            if ($explicit) throw $e;
        }
    }
    private static function dismiss(string $version):string {
        return form('update-hide',0,'inline').'<input type="hidden" name="version" value="'.esc($version).'">'.
            '<button class="soft">Hide this release</button></form>';
    }
    private static function visibleRelease():string {
        [$version]=self::state();
        return $version!=='' && version_compare($version,VERSION,'>') && setting(self::hiddenKey())!==$version?$version:'';
    }
    // An ordinary administrator session can read release metadata and dismiss
    // its own banner. All installation and configuration actions stay locked.
    public static function forumNotice():void {
        if (!AdminSession::eligible() || !self::supported()) return;
        $version=self::visibleRelease();
        $due=($_SERVER['REQUEST_METHOD']??'')==='GET' && self::due();
        if ($version==='' && !$due) return;
        echo '<aside class="notice" data-release-banner'.($due?' data-check-release':'').($version===''?' hidden':'').'>'.
            '<div class="tools"><strong data-release-label>'.($version!==''?'CommunityEx '.esc($version).' is available':'').'</strong>'.
            '<a class="btn soft" href="?p=updates">Review update</a>'.form('update-dismiss',0,'inline').
            '<input type="hidden" name="version" value="'.esc($version).'">';
        foreach (UiLanguage::route($_GET) as $key=>$value)
            echo '<input type="hidden" name="back['.$key.']" value="'.esc($value).'">';
        echo '<button class="soft">Hide this release</button></form></div></aside>';
    }
    public static function notice():void {
        if (!self::permitted()) return;
        self::check(false);
        $version=self::visibleRelease();
        if ($version==='') return;
        echo '<section class="card pad stack"><h2>CommunityEx '.esc($version).' is available</h2>'.
            '<p>You are running '.esc(VERSION).'. Review the release and back up the forum before upgrading.</p>'.
            '<div class="tools"><a class="btn primary" href="?p=updates">Review update</a>'.self::dismiss($version).'</div></section>';
    }
    private static function confirmation():string {
        return '<label class="check"><input type="checkbox" name="backup" required>I verified a restorable backup of the database, configuration, source and uploads, and paused jobs.</label>'.
            input('password','Confirm administrator password','','password',512);
    }
    private static function uploadAdvice(int $file,int $body,int $bytes,bool $enabled,bool $github):string {
        $alternative=$github?'Use Install from GitHub above or ask the operator to install the ZIP from the console.'
            :'Ask the operator to install the ZIP from the console.';
        if (!$enabled) return '<p class="notice">PHP file uploads are disabled. '.$alternative.'</p>';
        // The request also carries the form fields and multipart boundaries.
        $limit=min(UpgradeRelease::MAX_ZIP,$file>0?$file:PHP_INT_MAX);
        $limits='ZIP limit on this site is '.postUploadSize($limit).'.';
        if ($body>0) $limits.=' The entire request, including form data, must fit within '.postUploadSize($body).'.';
        $limits.=' A web server or proxy may impose a lower limit.';
        if ($bytes>0) $limits.=' The latest release ZIP is '.postUploadSize($bytes).'.';
        $tooLarge=$bytes>$limit || ($body>0 && $bytes>=$body);
        return '<p>'.$limits.'</p>'.($tooLarge?'<p class="notice">The latest ZIP exceeds the upload limits. '.$alternative.'</p>'
            :'<small>ZIP too large? '.$alternative.'</small>');
    }
    public static function page():void {
        ensure(self::permitted(),'Administrator access required on a standard installation.',403);
        self::check(false);
        [$version,$checked,$bytes]=self::state();
        $new=$version!=='' && version_compare($version,VERSION,'>');
        $hidden=setting(self::hiddenKey())===$version && $new;
        titleBar('Software updates');
        echo '<div class="stack"><section class="card pad stack"><h2>Installed version '.esc(VERSION).'</h2>';
        if ($new) echo '<h3>CommunityEx '.esc($version).' is available</h3><a class="more" rel="noreferrer" href="'.self::RELEASE.$version.'">Read release notes</a>';
        elseif ($checked) echo '<p>No newer stable version was found at the last successful check.</p>';
        if ($checked) echo '<small>Last successful check '.gmdate('Y-m-d H:i',$checked).' UTC</small>';
        if (!self::online()) echo '<p>Online checks are disabled by the operator. Use a pinned ZIP.</p>';
        elseif (setting('update_failure')==='1') echo '<p class="notice">The latest check failed. Previously saved information may be out of date.</p>';
        echo '<div class="tools">';
        if (self::online()) echo actionBtn('update-check',0,'Check GitHub now');
        if ($new) echo $hidden?actionBtn('update-show',0,'Show this release again'):self::dismiss($version);
        echo '</div>'.form('update-settings').box('checks','Check GitHub daily when an administrator visits the forum or dashboard',self::automatic()).
            '<small>GitHub receives the server IP and a request for the public release. Checks never install updates. Hiding a notice applies to your account for this version only.</small>'.
            '<button class="soft">Save update settings</button></form></section>';
        echo '<section class="card pad stack"><h2>Before installing</h2>'.
            '<p class="notice"><strong>Back up and test a restore first.</strong> An upgrade can change your database and interrupt the site. Pause traffic and background jobs. Include all media folders and external database snapshots.</p>'.
            '<p>Setup verifies the official package, backs up managed files, runs database migrations, rebuilds assets and checks integrity. Keep a separate database backup for MySQL, MariaDB and PostgreSQL.</p>'.
            '<a class="more" rel="noreferrer" href="https://github.com/communityex/CommunityEx/blob/main/UPGRADE.md">Upgrade and recovery instructions</a></section>';
        if (PHP_SAPI!=='cli-server' && !getenv('CX_PHP_CLI')) echo '<p class="notice">For web installation the operator must set CX_PHP_CLI to the absolute PHP CLI path. You can also update from the console.</p>';
        if ($new && self::online()) echo '<section class="card pad stack"><h2>Install from GitHub</h2>'.
            form('update-github').'<input type="hidden" name="version" value="'.esc($version).'">'.self::confirmation().
            '<button class="primary">Download and install '.esc($version).'</button></form></section>';
        $enabled=(bool)ini_get('file_uploads') && (int)ini_get('max_file_uploads')>0;
        echo '<section class="card pad stack"><h2>Upload a release ZIP</h2>'.
            '<p>Choose the named CommunityEx release asset. The SHA-256 digest must match GitHub or the server operator’s release pin. GitHub’s automatic source archives do not qualify.</p>'.
            self::uploadAdvice(ini_parse_quantity((string)ini_get('upload_max_filesize')),
                ini_parse_quantity((string)ini_get('post_max_size')),$new?$bytes:0,$enabled,$new && self::online());
        if ($enabled) echo form('update-upload').input('version','Release version (X.Y.Z)',$new?$version:'','text',17).
            '<label>CommunityEx release ZIP<input type="file" name="package" accept=".zip" required></label>'.
            self::confirmation().'<button class="primary">Verify and install ZIP</button></form>';
        echo '</section></div>';
    }
    public static function action(string $action):never {
        global $me,$db;
        if ($action==='update-browse' || $action==='update-dismiss') {
            ensure(AdminSession::eligible() && self::supported(),'Administrator access required.',403);
            if ($action==='update-browse') {
                header('Cache-Control: private, no-store');
                header('Content-Type: application/json; charset=UTF-8');
                self::check(false,true);
                echo json_encode(['version'=>self::visibleRelease()],JSON_THROW_ON_ERROR);
                exit;
            }
            $back=UiLanguage::route(is_array($_POST['back']??null)?$_POST['back']:[]);
            atomic(static function(){
                refreshViewer();
                ensure(AdminSession::eligible() && self::supported(),'Administrator access required.',403);
                $version=self::visibleRelease();
                ensure($version!=='' && $version===field('version',17),'The available release changed. Reload the page.',409);
                configure(self::hiddenKey(),$version);
            });
            redirectTo($back?'?'.http_build_query($back,'','&',PHP_QUERY_RFC3986):'');
        }
        ensure(self::permitted(),'Administrator access required.',403);
        $uid=member();
        if ($action==='update-check') {
            throttle('release-check',6,300);
            self::check(true);
        } elseif (in_array($action,['update-settings','update-hide','update-show'],true)) {
            atomic(static function() use($action,$uid){
                refreshViewer();
                ensure(self::permitted(),'Administrator access required.',403);
                if ($action==='update-settings') {
                    $enabled=field('checks',3,false)==='on';
                    configure('update_checks',$enabled?'1':'0');
                    audit($uid,$enabled?'Enabled daily release checks':'Paused daily release checks');
                } elseif ($action==='update-hide') {
                    [$current]=self::state();
                    ensure($current===field('version',17) && version_compare($current,VERSION,'>'),'The available release changed. Reload the page.',409);
                    configure(self::hiddenKey(),$current);
                } else configure(self::hiddenKey(),'');
            });
        } else {
            ensure(in_array($action,['update-upload','update-github'],true),'Unknown update action.',400);
            ensure(field('backup',3,false)==='on','Verify your backups before continuing.');
            $version=field('version',17);
            throttle('upgrade-admin:'.$uid,5,300);
            ensure(password_verify(secretField('password'),(string)$me['password']),'Sign-in details were not accepted.',403);
            if ($action==='update-github') {
                ensure(self::online(),'Online updates are disabled.',403);
                ensure(self::state()[0]===$version,'Check the available version again.',409);
                $package=UpgradeRelease::stageGithub($version);
            } else {
                ensure(self::online() || getenv('CX_UPGRADE_PIN'),'Set a trusted operator release pin for an offline update.');
                $package=UpgradeRelease::stageUpload($_FILES['package']??[],$version);
            }
            try {
                // Recheck the actor after network and filesystem operations.
                atomic(static function()use($uid,$version,$package){
                    refreshViewer();
                    ensure(self::permitted() && member()===$uid,'Administrator session expired.',403);
                    audit($uid,'Requested verified CommunityEx '.$version.' upgrade from '.VERSION);
                    Assurance::event('update-approved',$uid,0,'ok',$package['sha256']);
                });
                session_write_close();
                $db=null;
                try {
                    $result=UpgradeEngine::apply($package['stage'],$version,$package['files'],true);
                } catch (RuntimeException $e) {
                    $message=get_class($e)===RuntimeException::class?$e->getMessage():'Upgrade interrupted. Check the private recovery directory.';
                    throw new Problem($message,503);
                }
            } finally {
                UpgradeRelease::cleanup($package['stage']);
            }
            // Do not render mixed old and new code or access the upgraded DB.
            header('Location: ./?p=updates',true,303);
            exit;
        }
        redirectTo('?p=updates');
    }
}
