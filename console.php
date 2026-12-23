<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
umask(0077);
if (in_array($argv[1]??'',['requirements','install','setup','setup-web'],true)) {
    require_once __DIR__.'/InstallRequirements.php';
    if ($argv[1]==='requirements') {
        if (count($argv)>3) { fwrite(STDERR,"Choose one database.\n"); exit(1); }
        exit(InstallRequirements::report($argv[2]??'sqlite')?0:1);
    }
    $driver=$argv[1]==='install' && isset($argv[2])?strtolower(getenv('CX_DB_DRIVER')?:'sqlite'):null;
    if (!InstallRequirements::report($driver)) exit(1);
}
require_once __DIR__.'/UpgradeEngine.php';
UpgradeEngine::guard();
require __DIR__.'/Database.php';
require __DIR__.'/Import.php';
require __DIR__.'/Capture.php';
require __DIR__.'/Backup.php';
require __DIR__.'/Media.php';
require __DIR__.'/OtherForums.php';
require_once __DIR__.'/AccountActivation.php';
require_once __DIR__.'/SetupWeb.php';

function buildWeb(): void {
    $web = __DIR__.'/public';
    if (!file_exists($web) && !is_link($web)) ensure(@mkdir($web,0755),'Cannot create web root.');
    ensure(is_dir($web) && !is_link($web),'Invalid web root.');
    $data = realpath(dataDir());
    $root = realpath($web);
    ensure(!$data || !str_starts_with(strtolower($data.DIRECTORY_SEPARATOR),strtolower($root.DIRECTORY_SEPARATOR)), 'Keep the data outside the public folder.');
    $index = "<?php\ndeclare(strict_types=1);\nrequire dirname(__DIR__).'/Forum.php';\n";
    $assets=['import.js','theme.css','app.js','editor.js','editor.css','panels.css','theme-studio.css','theme-studio.js','admin.css','gallery.css','gallery.js','chat.css','chat.js',
        'similar-topics.js','voice-notes.js','turn-relay.js','voice-calls.js','addons.css','landscape.svg','mark.svg'];
    foreach (['index.php',...$assets] as $name) {
        $target=$web.'/'.$name;
        ensure(!is_link($target) && (!file_exists($target) || (is_file($target) && @lstat($target)['nlink']===1)),
            'Build into a clean web root without linked or conflicting assets.');
        if ($name!=='index.php') ensure(is_file(__DIR__.'/'.$name) && !is_link(__DIR__.'/'.$name),'Missing release asset '.$name.'.');
    }
    ensure(file_put_contents($web.'/index.php',$index)===strlen($index),'Cannot build entry point.');
    foreach ($assets as $name) {
        ensure(@copy(__DIR__.'/'.$name,$web.'/'.$name),'Cannot build static asset '.$name.'. Check file permissions.');
        chmod($web.'/'.$name,0644);
    }
    chmod($web.'/index.php',0644);
    chmod($web,0755);
}
function install(string $email,string $name,string $title,#[SensitiveParameter] ?array $config=null,string $store='database',bool $withDemo=false): void {
    ensure(validName($name) && mb_strlen($title)>0 && mb_strlen($title)<=60,'Invalid administrator or site name.');
    $email=emailFor($email);
    $password = getenv('CX_PASSWORD') ?: bin2hex(random_bytes(16));
    ensure(!DatabaseConfig::installed(dataDir()),'Database already exists. Use a new data directory.');
    buildWeb();
    createDatabaseForSetup($email,$name,$title,$password,$config,$store,$withDemo);
    if ($withDemo) echo "Sample content installed. This forum keeps your changes. Use an empty installation for migration.\n";
    echo "Installed. Document root: ".__DIR__."/public\nRegistration starts closed.\n";
    if (!getenv('CX_PASSWORD')) echo "Store your generated administrator password now: $password\n";
}
function command(array $args): void {
    global $db;
    $cmd=$args[1]??'help';
    requireSupportedPhp();
    foreach (['pdo','mbstring','dom'] as $ext) ensure(extension_loaded($ext),"Enable $ext.");
    ensure(defined('PASSWORD_ARGON2ID'),'Install PHP with Argon2 support.');
    if ($cmd==='upgrade' || $cmd==='upgrade-github' || $cmd==='update-check') {
        require_once __DIR__.'/UpgradeRelease.php';
        if ($cmd==='update-check') {
            $meta=UpgradeRelease::latest();
            echo $meta['available']?'Available '.$meta['version'].' '.$meta['url']:"No newer stable release.",PHP_EOL;
            return;
        }
        $local=$cmd==='upgrade';
        $confirmed=count($args)===($local?5:4) && end($args)==='--backup-confirmed';
        ensure($confirmed,'Back up and verify the forum, configuration, database and uploads. Pass --backup-confirmed last.');
        $package=$local?UpgradeRelease::stageLocal($args[3],$args[2]):UpgradeRelease::stageGithub($args[2]);
        try {
            $result=UpgradeEngine::apply($package['stage'],$package['version'],$package['files'],true);
            echo 'Installed CommunityEx '.$result['version'].'. Recovery folder upgrades/recovery-'.$result['recovery'].PHP_EOL;
        } finally { UpgradeRelease::cleanup($package['stage']); }
        return;
    }
    if ($cmd==='upgrade-existing') {
        ensure(count($args)===3 && $args[2]==='--backup-confirmed','Verify an external backup and pause all workers. Use upgrade-existing --backup-confirmed.');
        ensure(DatabaseConfig::installed(dataDir()),'Set CX_DATA to the existing site.');
        // Prove that the new code can build before it upgrades the old data.
        UpgradeEngine::prepareExisting();
        buildWeb();
        $db=connect(upgradeServer:true);
        require_once __DIR__.'/Chat.php';
        chatInstall($db);
        verifyDatabase();
        ensure(chatInstalled(),'Chat storage verification failed.');
        echo 'Upgraded existing database and built CommunityEx '.VERSION.'. Verify the new web root before switching.'.PHP_EOL;
        return;
    }
    if ($cmd==='setup' || ($cmd==='install' && !isset($args[2]))) {
        require_once __DIR__.'/Installer.php';
        installerWizard();
        return;
    }
    if ($cmd==='setup-web') {
        ensure(!DatabaseConfig::installed(dataDir()),'Database already exists. Use a new data directory.');
        buildWeb();
        $key=issueSetupKey();
        echo "Open ?p=setup and enter this single-use setup key within 30 minutes.\n$key\n";
        return;
    }
    if ($cmd==='native-storage' && !DatabaseConfig::installed(dataDir())) {
        CommunitySetup::approveFolder($args[2]??'',$args[3]??'');
        echo "Attachment folder approved. Select its alias during setup.\n";
        return;
    }
    if ($cmd==='install') {
        $sample=count($args)>3 && end($args)==='--with-demo';
        if ($sample) array_pop($args);
        ensure(count($args)<=5 && !in_array('--with-demo',$args,true),
            'Use install EMAIL [NAME] [SITE] [--with-demo]. Set database credentials in the environment only.');
        install($args[2]??'', $args[3]??'Administrator', $args[4]??'CommunityEx',withDemo:$sample);
        return;
    }
    if ($cmd==='build') {buildWeb();return;}
    if (in_array($cmd,['addon-create','addon-validate','addon-build','addon-inspect'],true)) {
        require_once __DIR__.'/AddonTools.php';
        addonTools($args);
        return;
    }
    if ($cmd==='other') {
        $result=(new OtherForums($args[2]??'',$args[5]??null))->convert($args[3]??'',$args[4]??'');
        echo json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
        return;
    }
    if ($cmd==='mysql') {
        $review=(new Backup())->convert($args[2]??'',$args[3]??'',$args[4]??'',$args[5]??'');
        echo json_encode($review['review']??[],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n";
        return;
    }
    if ($cmd==='capture') {
        capture($args[2]??'', $args[3]??'', $args[4]??'', in_array('--messages',$args,true));
        return;
    }
    if ($cmd==='help') {
        echo <<<'TXT'
CommunityEx • PHP forum software
  setup                           Start the interactive installation wizard
  requirements [DRIVER]           Check PHP, modules and database support (default sqlite)
  setup-web                       Issue a private, single-use browser setup key
  install EMAIL [NAME] [SITE] [--with-demo]  Create the administrator with optional sample content
      CX_DB_DRIVER                sqlite (default), mysql, mariadb or pgsql
      CX_DB_HOST, CX_DB_PORT      Server hostname and port (PostgreSQL uses 5432)
      CX_DB_NAME, CX_DB_USER      Empty database and dedicated database user
      CX_DB_PASSWORD              Database password from the environment
      CX_DB_CA                    Trusted CA file for remote database TLS
      CX_DATA                     Private local directory for settings and sessions
      CX_PASSWORD                 Optional administrator password during installation
  build                           Refresh public web files after an update
  demo                            Populate a blank installation with sample data
  capture 4|5 API_URL DIR [--messages]    Capture official REST data with CX_API_KEY
  mysql 4|5 FILE DIR [PREFIX]     Convert MySQL dump or @mysql to a snapshot
  other FAMILY FILE DIR [PREFIX]  Core imports for phpbb, xenforo, smf or mybb
  smf-theme FILE [PREFIX] [--root DIRECTORY] [--activate] [--apply]  Restore an imported SMF design
  mirror-image URL FILE SHA256   Approve a reviewed public illustration for inline posts
  search-index build|remove      Enable or remove fast SQLite substring search
  search-index status|refresh    Show status or apply the Search window add-on's settings
  performance-indexes [--apply]  Preview or add indexes for online members and profile activity
  storage KIND PATH               Approve and select a private media folder
  native-storage ALIAS PATH       Approve a private folder before setup or for File storage
  security-check                                      Review restricted deployment settings
  audit-verify [SEQUENCE:SEAL]                         Verify history and optional prior checkpoint
  privacy-export CASE_ID                              Prepare a verified request privately
  privacy-erase CASE_ID [--apply]                      Preview account anonymization
  theme-backup 4|5 FILE [PREFIX] [--logos DIRECTORY] [--apply]
  status-import 4|5 FILE [PREFIX] [--apply]            Stage profile updates
  cms-import 4|5 FILE [PREFIX] [--apply]               Stage database records as pages
  moderation-import [--apply]                         Stage private warning and report history
  polls-import [--apply]                              Stage historical poll results
  feedback-import [--apply]                           Stage comments and ratings
  feedback-format [--apply]                           Reformat unchanged imported download feedback
  feedback-authors [--apply]                          Restore verified linked owner comment bylines
  signature-preview MEMBER FILE                       Attach a reviewed image to a private signature preview
  notification-mail               Process opt-in email notifications
  rss-refresh                     Poll due RSS subscriptions and publish new topics
  download-history 4|5 FILE [PREFIX] [--apply]         Import UTC daily download totals
  achievements-import 4|5 FILE [PREFIX] [--apply]      Stage ranks and badges
  commerce-import 4|5 FILE [PREFIX] [--history] [--apply]
                                                      Stage hidden products and optional private history
  blog-import 4|5 FILE [PREFIX] [--apply]              Stage unpublished blogs
  clubs-import [--apply]                              Stage clubs from history
  gallery-import 4|5 FILE MEDIA_DIR [PREFIX] [--apply]  Private album import
  media [--hash]                  Check configured local upload roots
  media-report [--all]            Stream private scan results as JSON lines (default: exceptions)
  media-copy KIND DEST [PROFILE] [--apply]
                                  Plan or copy referenced files from local storage or a private
                                  SFTP/FTPS/FTP profile. See MEDIA-IMPORT.md before switching roots.
  import DIR [--apply]            Validate by default, or apply an offline snapshot
  group-limits-import DIR [--apply]  Preview or tighten quotas from a regenerated snapshot
  tasks                           Run all due jobs configured for cron
  abuse-refresh                   Update enabled registration network lists
  check                           Run database consistency checks
  backup FILE                     Create a new SQLite snapshot
  addon-create ID                 Create an add-on starter package
  addon-validate ID               Validate a local package manifest
  addon-build ID OUTPUT.zip       Package an add-on for distribution
  addon-inspect FILE.zip          Read package metadata without loading PHP
  addon-tasks                     Run scheduled add-on tasks that are due
  member-reminders [--send]       Preview queued reminders or deliver to verified opt-ins
  update-check                    Check the latest stable GitHub release
  upgrade VERSION ZIP --backup-confirmed   Install a verified official ZIP
  upgrade-github VERSION --backup-confirmed   Install the latest stable release
  upgrade-existing --backup-confirmed   Prepare older database in this fresh release tree
  chat-setup                      Prepare chat tables on an existing site
  chat-prune                      Remove expired chat messages
  download-prune                  Erase transfer records older than 30 days
  social-setup                    Prepare optional sign-in provider storage
  activation-mail                 Process imported account activation requests
  recover-email ID                Assign CX_VERIFIED_EMAIL to an import missing an address
  password ID                     Reset a verified account using CX_PASSWORD
  import-passwords FAMILY FILE IDS [--apply]  Preview or stage approved modern logins
  revoke-import-passwords [--apply]           Count or cancel outstanding login migrations
  accounts                        List account IDs, names and status
  group USER_ID GROUP_ID          Grant an existing user group membership
  revoke USER_ID GROUP_ID         Revoke group membership
  groups                          List group IDs
  promotions                      Process one scheduled batch of enabled group rules
  upload-clean                    Remove expired temporary post transfers
  new-group NAME                  Create a group
TXT;
        return;
    }
    if ($cmd==='performance-indexes') {
        ensure(in_array(array_slice($args,2),[[],['--apply']],true),'Use performance-indexes [--apply].');
        try {
            $result=DatabaseConfig::performanceIndexes(connect(requireCurrent:true),isset($args[2]));
        } catch (PDOException) {
            throw new Problem('Cannot check or create indexes. Check index names, privileges, available space and locks before retrying.');
        }
        foreach ($result as $name=>$status) echo "$name $status",PHP_EOL;
        if (in_array('planned',$result,true)) {
            echo "No changes made. Verify a backup and run php console.php performance-indexes --apply during maintenance. Index creation can block writers.",PHP_EOL;
        }
        return;
    }
    // Older updaters call chat-setup as their first post-publish operation.
    $upgrading=$cmd==='chat-setup' && preg_match('/^[a-f0-9]{32}$/D',(string)getenv('CX_UPGRADE_CHILD'));
    $db=connect(upgradeServer:$upgrading);
    switch ($cmd) {
        case 'member-reminders':
            ensure(count($args)===2 || (count($args)===3 && $args[2]==='--send'),'Use member-reminders [--send].');
            require_once __DIR__.'/Addons.php';
            $package=AddonCatalog::active(true)['member-reminders']??null;
            ensure($package,'Enable Member reminders first.');
            $report=AddonCatalog::run($package,'dispatch',['send'=>isset($args[2])]);
            ensure($report!=='','Dispatch unavailable.');
            echo $report.PHP_EOL;
            break;
        case 'addon-tasks':
            ensure(count($args)===2,'No extra arguments expected.');
            require_once __DIR__.'/Addons.php';
            echo addonTasks()." add-on tasks completed.\n";
            break;
        case 'download-prune':
            ensure(count($args)===2,'No extra arguments expected.');
            require_once __DIR__.'/DownloadTrends.php';
            echo pruneMemberTransfers()." expired download records removed.\n";
            break;
        case 'chat-setup':
        case 'chat-prune':
            ensure(count($args)===2,'No extra arguments expected.');
            require_once __DIR__.'/Chat.php';
            if ($cmd==='chat-setup') {
                chatInstall($db);
                echo "Chat storage ready. Review Administration → Chat before enabling it.\n";
            } else {
                ensure(chatInstalled(),'Prepare storage with chat-setup first.');
                require_once __DIR__.'/VoiceCalls.php';
                callCleanup();
                echo atomic(static fn()=>chatPrune())." expired chat messages removed.\n";
            }
            break;
        case 'social-setup':
            ensure(count($args)===2,'Use social-setup without arguments.');
            require_once __DIR__.'/SocialLogin.php';
            SocialLogin::install();
            echo "External sign-in storage ready. Enable configured providers under General settings.\n";
            break;
        case 'tasks':
            ensure(count($args)===2,'Use tasks without arguments.');
            require_once __DIR__.'/ScheduledTasks.php';
            $report=ScheduledTasks::run('cron');
            echo json_encode($report,JSON_THROW_ON_ERROR).PHP_EOL;
            ensure($report['status']!=='failed','Review failed jobs under Scheduled tasks.');
            return;
        case 'abuse-refresh':
            ensure(count($args)===2,'Use abuse-refresh without arguments.');
            require_once __DIR__.'/SignupNetworks.php';
            echo json_encode(SignupNetworks::refresh(),JSON_THROW_ON_ERROR).PHP_EOL;
            break;
        case 'import-passwords':
            require_once __DIR__.'/PasswordImport.php';
            ensure(count($args)===5 || (count($args)===6 && $args[5]==='--apply'),
                'Use import-passwords FAMILY FILE IDS [--apply]. See PASSWORD-IMPORT.md.');
            echo json_encode(PasswordImport::run($args[2],$args[3],$args[4],isset($args[5])),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
            break;
        case 'revoke-import-passwords':
            require_once __DIR__.'/PasswordImport.php';
            ensure(in_array(array_slice($args,2),[[],['--apply']],true),'Use revoke-import-passwords [--apply].');
            $count=PasswordImport::revoke(isset($args[2]));
            echo $count.(isset($args[2])?' migrations revoked.':' pending migrations. No changes made.').PHP_EOL;
            break;
        case 'security-check':
            require_once __DIR__.'/Traffic.php';
            require_once __DIR__.'/Privacy.php';
            $checks=Assurance::checks();
            echo json_encode(['restricted_readiness'=>$checks,'independent_review_required'=>true],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
            if (in_array(false,$checks,true)) exit(2);
            Assurance::verify();
            break;
        case 'audit-verify':
            ensure(count($args)<=3,'Use audit-verify [SEQUENCE:SEAL].');
            echo json_encode(Assurance::verify($args[2]??''),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
            break;
        case 'privacy-export': case 'privacy-erase':
            ensure(preg_match('/^[1-9][0-9]{0,16}$/D',$args[2]??'') && (count($args)===3 ||
                ($cmd==='privacy-erase' && count($args)===4 && $args[3]==='--apply')),'Supply one valid case number.');
            if ($cmd==='privacy-export') {
                require_once __DIR__.'/PrivacyExport.php';
                $result=privacyExport((int)$args[2]);
            } else {
                require_once __DIR__.'/PrivacyErasure.php';
                $result=privacyErasure((int)$args[2],isset($args[3]),getenv('CX_ERASURE_CONFIRM')?:null);
            }
            echo json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
            break;
        case 'search-index':
            ensure(count($args)===3 && in_array($args[2],['build','remove','status','refresh'],true),'Choose build, remove, status or refresh.');
            require_once __DIR__.'/SearchIndex.php';
            if ($args[2]==='status' || $args[2]==='refresh') {
                if ($args[2]==='refresh') SearchIndex::refresh();
                echo SearchIndex::status().PHP_EOL;
                break;
            }
            SearchIndex::rebuild($args[2]==='build');
            echo SearchIndex::available($db)?"Search index ready.\n":"Standard search active.\n";
            break;
        case 'mirror-image':
            ensure(count($args)===5,'Provide the original URL, local path and reviewed SHA-256.');
            require_once __DIR__.'/PostImages.php';
            LinkedImages::approve($args[2],$args[3],$args[4]);
            echo "Private illustration saved.\n";
            break;
        case 'smf-theme':
            require_once __DIR__.'/SmfTheme.php';
            echo json_encode(smfThemeCommand(array_slice($args,2)),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
            break;
        case 'theme-backup':
            require_once __DIR__.'/ThemeBackup.php';
            echo json_encode(themeBackupCommand(array_slice($args,2)),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
            break;
        case 'moderation-import':
            require_once __DIR__.'/Moderation.php';
            ensure(in_array(array_slice($args,2),[[],['--apply']],true),'Use moderation-import [--apply].');
            echo json_encode(importModeration(isset($args[2])),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
            break;
        case 'polls-import':
            require_once __DIR__.'/Participation.php';
            ensure(in_array(array_slice($args,2),[[],['--apply']],true),'Use polls-import [--apply].');
            echo json_encode(atomic(fn()=>stagePolls(),!isset($args[2])),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
            break;
        case 'signature-preview':
            ensure(count($args)===4 && ctype_digit($args[2]),'Use signature-preview MEMBER FILE.');
            stageSignatureImage((int)$args[2],$args[3]);
            echo "Saved for private review by this member.\n";
            break;
        case 'feedback-authors':
            require_once __DIR__.'/Feedback.php';
            ensure(in_array(array_slice($args,2),[[],['--apply']],true),'Use feedback-authors [--apply].');
            $apply=isset($args[2]);
            echo json_encode(['status'=>$apply?'applied':'preview','changed'=>atomic('restoreLinkedCommentAuthors',!$apply)],JSON_THROW_ON_ERROR).PHP_EOL;
            break;
        case 'feedback-format':
            require_once __DIR__.'/Feedback.php';
            ensure(in_array(array_slice($args,2),[[],['--apply']],true),'Use feedback-format [--apply].');
            echo json_encode(reformatImportedFeedback(isset($args[2])),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
            break;
        case 'feedback-import':
            require_once __DIR__.'/Feedback.php';
            ensure(in_array(array_slice($args,2),[[],['--apply']],true),'Use feedback-import [--apply].');
            echo json_encode(importFeedback(isset($args[2])),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
            break;
        case 'notification-mail':
            require_once __DIR__.'/NotificationMail.php';
            $result=processNotificationMail();
            echo json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
            ensure(!$result['failed'],'Some notification messages could not be delivered.');
            return;
        case 'rss-refresh':
            require_once __DIR__.'/RssSchedules.php';
            $summary=rssRefresh();
            echo json_encode($summary,JSON_THROW_ON_ERROR).PHP_EOL;
            ensure(!$summary['failed'],'Some feeds could not be refreshed. Review Import RSS.');
            return;
        case 'download-history':
            require_once __DIR__.'/DownloadHistory.php';
            echo json_encode(downloadHistoryCommand(array_slice($args,2)),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
            break;
        case 'cms-import':
            require_once __DIR__.'/CmsImport.php';
            echo json_encode(cmsImportCommand(array_slice($args,2)),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
            break;
        case 'status-import': case 'achievements-import':
            require_once __DIR__.($cmd==='status-import'?'/StatusImport.php':'/AchievementImport.php');
            $params=array_slice($args,2);
            $apply=end($params)==='--apply';
            if ($apply) array_pop($params);
            ensure(in_array(count($params),[2,3],true) && in_array($params[0],['4','5'],true),'Use '.$cmd.' 4|5 FILE [PREFIX] [--apply].');
            $reader=$cmd==='status-import'?'importStatuses':'importAchievements';
            echo json_encode($reader((int)$params[0],$params[1],$params[2]??'',$apply),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
            break;
        case 'commerce-import':
            require_once __DIR__.'/CommerceImport.php';
            echo json_encode(commerceImportCommand(array_slice($args,2)),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
            break;
        case 'blog-import':
            require_once __DIR__.'/BlogImport.php';
            echo json_encode(blogImportCommand(array_slice($args,2)),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
            break;
        case 'clubs-import':
            require_once __DIR__.'/ClubImport.php';
            ensure(in_array(array_slice($args,2),[[],['--apply']],true),'Use clubs-import [--apply].');
            echo json_encode(importClubs(isset($args[2])),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
            break;
        case 'gallery-import':
            require_once __DIR__.'/GalleryImport.php';
            echo json_encode(galleryImportCommand(array_slice($args,2)),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
            break;
        case 'activation-mail':
            echo processActivationMail()." activation emails sent.\n"; break;
        case 'demo':
            require __DIR__.'/Demo.php';
            atomic(fn()=>seedDemo());
            echo "Demo loaded.\n"; break;
        case 'native-storage':
            approveNativeStorage($args[2]??'',$args[3]??'');
            echo "Attachment folder approved. Select it in File storage.\n"; break;
        case 'storage':
            addStorage($args[2]??'',$args[3]??'');
            echo "Media path configured. Run media to check linked files.\n"; break;
        case 'media-copy':
            require_once __DIR__.'/MediaTransfer.php';
            $apply=end($args)==='--apply';
            if ($apply) array_pop($args);
            ensure(in_array(count($args),[4,5],true),'Use media-copy KIND DEST [PROFILE] [--apply].');
            $result=MediaTransfer::run($args[2],$args[3],$args[4]??null,$apply);
            echo json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
            if ($apply && $result['unresolved']) throw new Problem('Some files were not copied. Keep the current source and review the reported file IDs.');
            echo $apply?"Copy checked. No library was switched. Review before running storage and media --hash.\n":"Plan only. No files read or copied from the source. No remote connection.\n";
            break;
        case 'media-report':
            ensure(count($args)===2 || (count($args)===3 && $args[2]==='--all'),'Use media-report [--all].');
            $where=count($args)===3?'':" WHERE m.state NOT IN ('present','verified')";
            $stream=query('SELECT m.file,m.root,m.relative_path,m.state,m.expected,s.actual,m.sha256,
                f.post,f.message,f.avatar,f.download FROM media m JOIN files f ON f.id=m.file
                LEFT JOIN media_sizes s ON s.file=m.file'.$where.' ORDER BY m.file');
            foreach ($stream as $entry) {
                if ($entry['state']!=='size mismatch') unset($entry['actual']);
                echo json_encode($entry,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE).PHP_EOL;
            }
            break;
        case 'media':
            echo json_encode(checkMedia(in_array('--hash',$args,true))+checkNativeFiles(),JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n"; break;
        case 'check':
            verifyDatabase();
            foreach (['users','boards','topics','posts','files','messages','reactions'] as $table)
                echo "$table: ".value("SELECT count(*) FROM $table")."\n";
            echo "Integrity OK\n"; break;
        case 'group-limits-import':
            require_once __DIR__.'/GroupLimitBackfill.php';
            ensure(isset($args[2]) && !str_starts_with($args[2],'--') &&
                in_array(array_slice($args,3),[[],['--apply']],true),'Use group-limits-import DIR [--apply].');
            echo json_encode(GroupLimitBackfill::run($args[2],isset($args[3])),JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n";
            break;
        case 'import':
            ensure(!isset($args[3]) || ($args[3]==='--apply' && count($args)===4),'Expected import DIR [--apply].');
            $apply=isset($args[3]);
            $report=(new Migrator())->run($args[2]??'',!$apply);
            echo json_encode($report,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n";
            echo $apply ? "Import complete. Review private forums before release.\n" : "Dry run. No changes saved.\n";
            break;
        case 'backup':
            $file=$args[2]??'';
            ensure($file!=='' && !file_exists($file),'Specify a new backup path outside the web root.');
            $dir=realpath(dirname($file));
            ensure($dir && !str_starts_with(strtolower($dir.DIRECTORY_SEPARATOR),strtolower(__DIR__.'/public'.DIRECTORY_SEPARATOR)),'Invalid backup directory.');
            ensure(!isServerDb($db),'Use the backup tool for your configured database server. See UPGRADE.md.');
            query('VACUUM INTO ?',[$file]);
            echo "Backup created.\n"; break;
        case 'accounts':
            foreach (query('SELECT id,name,role,blocked,email,password IS NOT NULL AS active FROM users') as $u) {
                $u['needs_email']=!usableLoginAddress($u['email']);
                $u['active']=(int)($u['active'] && !$u['blocked'] && !$u['needs_email']);
                unset($u['email']);
                echo json_encode($u)."\n";
            }
            break;
        case 'recover-email':
        case 'password':
            $id=filter_var($args[2]??'',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            ensure($id && count($args)===3,'Supply only a positive local account ID.');
            if ($cmd==='recover-email') {
                recoverImportedEmail($id,(string)getenv('CX_VERIFIED_EMAIL'));
                echo "Verified address assigned. Now set a new password with php console.php password $id.\n";
                break;
            }
            operatorPassword($id,(string)getenv('CX_PASSWORD'));
            echo "Password set. Previous sessions are invalid.\n"; break;
        case 'new-group':
            $name=trim($args[2]??'');
            ensure($name!=='' && mb_strlen($name)<100,'Supply a group name.');
            echo "Group ".add('teams',['name'=>$name])."\n"; break;
        case 'groups':
            foreach (query('SELECT id,name FROM teams') as $g) echo json_encode($g)."\n";
            break;
        case 'upload-clean':
            require_once __DIR__.'/UploadChunks.php';
            echo UploadChunks::purge()." expired transfer files removed.".PHP_EOL;
            break;
        case 'promotions':
            ensure(count($args)===2,'Use promotions without arguments.');
            require_once __DIR__.'/Promotions.php';
            echo json_encode(runPromotions(),JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
            break;
        case 'group': case 'revoke':
            require_once __DIR__.'/Promotions.php';
            ensure(count($args)===4 && (string)(int)$args[2]===$args[2] && (string)(int)$args[3]===$args[3],
                'Use a positive member ID and group ID.');
            atomic(static function() use($cmd,$args){
                $user=(int)($args[2]??0);$team=(int)($args[3]??0);
                ensure($user>0 && $team>0 && value('SELECT 1 FROM users WHERE id=?',[$user])
                    && value('SELECT 1 FROM teams WHERE id=?',[$team]),'Choose a member and group.');
                $changed=query($cmd==='group'?'INSERT OR IGNORE INTO membership(user,team,main) VALUES(?,?,0)':
                    'DELETE FROM membership WHERE user=? AND team=?',[$user,$team])->rowCount();
                promotionManualChange($user,$team);
                if ($changed) {
                    query('UPDATE users SET version=version+1 WHERE id=?',[$user]);
                    query('DELETE FROM activation_requests WHERE user=?',[$user]);
                }
            });
            break;
        default: throw new Problem('Unknown command. Try php console.php help.');
    }
}
try {command($argv);}
catch(Throwable $e) {fwrite(STDERR,"CommunityEx: ".$e->getMessage()."\n");exit(1);}
