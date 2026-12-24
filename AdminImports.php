<?php
declare(strict_types=1);

function importedForumTeams(): array {
    $groups=[];$starters=[];$responders=[];
    foreach (rows("SELECT source_id,local_id,original FROM legacy WHERE kind='groups'") as $row) {
        $g=json_decode($row['original'],true,32,JSON_THROW_ON_ERROR)['original']??[];
        if (($g['g_view_board']??null)!=='1' || (int)$row['source_id']===2) continue;
        $key=$row['source_id'];
        $groups[$key]=(int)$row['local_id'];
        if (($g['g_post_new_topics']??'1')==='1') $starters[$key]=true;
        // A split own/other reply rule cannot grant unrestricted replies.
        if (($g['g_reply_own_topics']??'1')==='1' && ($g['g_reply_other_topics']??'1')==='1') $responders[$key]=true;
    }
    return [$groups,$starters,$responders];
}

// Translate source IDs before storing any local permission. A password
// exemption narrows the normal view/read intersection and never replaces it.
function importedForumRights(array $acl,string $kind,array $teams): ?array {
    [$groups,$starters,$responders]=$teams;
    $resolve=static function(?string $field) use($groups): array {
        if ($field==='*') return $groups;
        if (!preg_match('/^,?[1-9][0-9]*(?:,[1-9][0-9]*)*,?$/D',$field??'')) return [];
        return array_intersect_key($groups,array_flip(explode(',',trim($field,','))));
    };
    $allow=$resolve($acl['visible']??null);
    if ($kind!=='category') $allow=array_intersect_key($allow,$resolve($acl['readable']??null));
    if (array_key_exists('passwordGroups',$acl)) {
        $explicit=Source::overrideGroups($acl['passwordGroups']);
        if ($explicit===null || $kind!=='discussions' || ($acl['restricted']??0)!==1 || !empty($acl['guest'])) return null;
        $allow=array_intersect_key($allow,$resolve($explicit));
    } elseif (($acl['safeBranch']??false)!==true || ($kind!=='category' && !empty($acl['restricted']))) return null;
    if (!$allow) return null;
    return [
        'read'=>array_values($allow),
        'new'=>array_values(array_intersect_key($allow,$resolve($acl['topics']??null),$starters)),
        'reply'=>array_values(array_intersect_key($allow,$resolve($acl['replies']??null),$responders))
    ];
}

function restoreImportedForumRights(): array {
    $public=restorePublicImportedBoards();
    $teams=importedForumTeams();
    $grants=[];$writes=[];
    foreach (rows("SELECT b.id,b.access,b.kind,b.parent,l.original FROM boards b JOIN legacy l ON l.kind='forums' AND l.local_id=b.id") as $row) {
        $record=json_decode($row['original'],true,32,JSON_THROW_ON_ERROR);
        $acl=$record['acl']??[];
        $rights=importedForumRights($acl,$row['kind'],$teams);
        if (!$rights) continue;
        $id=(int)$row['id'];
        if ($row['access']==='admin') {
            // A public branch that failed ancestry validation stays closed.
            if (!empty($acl['guest'])) continue;
            $grants[$id]=$rights['read'];
            query("UPDATE boards SET access='groups',readonly=1 WHERE id=?",[$id]);
            foreach ($rights['read'] as $team) add('grants',['board'=>$id,'team'=>$team]);
            query("UPDATE topics SET hidden=1 WHERE board=? AND hidden=0 AND (archived=1 OR created<=0 OR created>? OR board IN (SELECT id FROM boards WHERE kind='category'))",[$id,time()]);
            query("UPDATE posts SET hidden=1 WHERE topic IN (SELECT id FROM topics WHERE board=?) AND hidden=0 AND (created<=0 OR created>?)",[$id,time()]);
        }
        if ($row['kind']==='category') continue;
        $writes[$id]=['new'=>$rights['new'],'reply'=>$rights['reply']];
        if ($rights['new'] || $rights['reply']) {
            query('UPDATE boards SET readonly=0 WHERE id=?',[$id]);
        }
    }
    configure('source_board_writes',json_encode($writes,JSON_THROW_ON_ERROR));
    return ['public'=>$public,'groups'=>count($grants),'admin'=>(int)value("SELECT COUNT(*) FROM boards WHERE access='admin'")];
}

require_once __DIR__.'/ImportJobs.php';
require_once __DIR__.'/ImportArchive.php';
require_once __DIR__.'/ImportUpload.php';
require_once __DIR__.'/ForumRoot.php';
require_once __DIR__.'/ImportMediaHints.php';

// Converters only receive a copy of an eligible private inbox entry. Media
// directories are selected separately and must be authorized by the operator.
final class AdminImport {
    public static function profiles(): array {
        $dir=dataDir().'/media-sources';
        if (is_link($dir) || !is_dir($dir)) return [];
        $names=[];
        foreach (glob($dir.'/*.json',GLOB_NOSORT)?:[] as $file) {
            $name=basename($file,'.json');
            if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/D',$name) && !is_link($file) && is_file($file)) $names[$name]=$name;
        }
        ksort($names);
        return $names;
    }
    public const PLATFORMS=[
        'smf'=>'Simple Machines Forum 2', 'mybb'=>'MyBB 1.8', 'xenforo'=>'XenForo 2',
        'phpbb'=>'phpBB 3', 'invision4'=>'Invision Community 4', 'invision5'=>'Invision Community 5'
    ];
    private const PREFIX=['smf'=>'smf_','mybb'=>'mybb_','xenforo'=>'xf_','phpbb'=>'phpbb_','invision4'=>'','invision5'=>''];
    private const MISSING='Choose an available SQL backup or archive from the private import inbox.';
    private const FORMAT='Invalid or incomplete backup. Match the file format to .sql or .sql.gz and export binary fields as hexadecimal.';
    private const CHANGED='The backup or snapshot changed. Run a new preview.';
    private const FAILED='Import validation failed. Check the platform, table prefix and backup format. Use the command line for detailed diagnostics.';

    public static function administrator(): int {
        global $admin;
        $uid=(int)($_SESSION['uid']??0);
        ensure($admin && $uid && value("SELECT 1 FROM users WHERE id=? AND version=? AND blocked=0 AND role='admin'",
            [$uid,$_SESSION['version']??0]),'Administrator access required.',403);
        return $uid;
    }

    public static function ready(): bool {
        if (setting('registration','closed')!=='closed' || value('SELECT count(*) FROM users')!==1) return false;
        foreach (['imports','legacy','history','teams','boards','topics','posts','threads','collections','files','site_pages','menu_items','events','gallery_albums','clubs','courses','blog_entries','shop_products','registration_requests'] as $table)
            if (value("SELECT 1 FROM $table LIMIT 1")) return false;
        return true;
    }

    private static function inbox(): ?string {
        clearstatcache(true);
        $data=realpath(dataDir());
        if (!$data || dirname($data)===$data) return null;
        $web=realpath(__DIR__.'/public');
        if ($web && str_starts_with(nativePathKey($data),nativePathKey($web))) return null;
        $inbox=$data.DIRECTORY_SEPARATOR.'import-inbox';
        // opendir/fopen are authoritative. Windows ACLs can make is_readable
        // return false for an otherwise readable directory.
        if (!is_dir($inbox) || is_link($inbox) || realpath($inbox)!==$inbox) return null;
        return $inbox;
    }

    private static function candidate(string $inbox,string $name): ?array {
        if (!preg_match('/^[a-z0-9][a-z0-9 _.-]{0,90}\.(?:sql(?:\.gz)?|tar\.gz|tgz)$/iD',$name)) return null;
        $path=$inbox.DIRECTORY_SEPARATOR.$name;
        if (is_link($path) || realpath($path)!==$path || !is_file($path)) return null;
        $st=@lstat($path);
        if (!$st || $st['nlink']!==1 || ($st['mode']&0170000)!==0100000 || $st['size']<1) return null;
        return $st;
    }

    public static function choices(): array {
        $inbox=self::inbox();
        if (!$inbox || !($handle=@opendir($inbox))) return [];
        $files=[];
        try {
            while (($name=readdir($handle))!==false) {
                $st=self::candidate($inbox,$name);
                if ($st) $files[$name]=$name.' · '.number_format((int)ceil($st['size']/1024)).' KiB';
            }
        } finally {closedir($handle);}
        ksort($files,SORT_NATURAL|SORT_FLAG_CASE);
        return $files;
    }

    // Validate CRC and end-of-stream for each gzip member. gzopen alone also
    // accepts plain bytes and can return SQL from a truncated gzip archive.
    private static function validateGzip(?InflateContext &$stream,string $bytes,bool $archive,int &$expanded): void {
        while ($bytes!=='') {
            $stream??=inflate_init(ZLIB_ENCODING_GZIP);
            $before=inflate_get_read_len($stream);
            $text=@inflate_add($stream,$bytes,ZLIB_SYNC_FLUSH);
            $consumed=inflate_get_read_len($stream)-$before;
            ensure(is_string($text) && ($archive || !str_contains($text,"\0")) && $consumed>0,self::FORMAT);
            $expanded+=strlen($text);
            if ($archive) ensure($expanded<=34359738368,'The tar archive exceeds the 32 GiB expanded size limit. Choose the individual SQL file.');
            if (inflate_get_status($stream)===ZLIB_STREAM_END) $stream=null;
            $bytes=substr($bytes,$consumed);
        }
    }

    // Stage and hash the original bytes in chunks. Keep gzip compressed on disk
    // for the same streaming DumpReader used by all six CLI adapters.
    private static function copySource(string $name,string $target): string {
        ensure(extension_loaded('zlib'),'Enable the PHP zlib extension for the streaming SQL reader.',503);
        ensure(isset(self::choices()[$name]),self::MISSING);
        $inbox=self::inbox();
        ensure($inbox && ($before=self::candidate($inbox,$name)),self::MISSING);
        $handle=@fopen($inbox.DIRECTORY_SEPARATOR.$name,'rb');
        ensure($handle,self::MISSING);
        try {
            $opened=fstat($handle);
            ensure($opened && $opened['dev']===$before['dev'] && $opened['ino']===$before['ino']
                && $opened['size']===$before['size'] && $opened['nlink']===1 && ($opened['mode']&0170000)===0100000,self::CHANGED);
            $copy=@fopen($target,'xb');
            $failure='Cannot stage a private copy. Check free disk space and data folder permissions.';
            ensure($copy,$failure);
            try {
                $archive=(bool)preg_match('/\.(?:tar\.gz|tgz)$/iD',$name);
                $gzip=$archive || str_ends_with(strtolower($name),'.gz');
                $expanded=0;
                $stream=null;
                $digest=hash_init('sha256');
                $size=0;
                while (!feof($handle)) {
                    // Bound expansion per inflate call even for very repetitive backups.
                    $chunk=fread($handle,$gzip?8192:131072);
                    ensure(is_string($chunk) && ($chunk!=='' || feof($handle)),self::CHANGED);
                    if ($chunk==='') break;
                    if (!$size) ensure($gzip===str_starts_with($chunk,"\x1f\x8b"),self::FORMAT);
                    if ($gzip) self::validateGzip($stream,$chunk,$archive,$expanded);
                    else ensure(!str_contains($chunk,"\0"),self::FORMAT);
                    $size+=strlen($chunk);
                    if ($size%1048576===0) ImportJobs::progress('Checking backup',$size,$opened['size']);
                    ensure($size<=$opened['size'],self::CHANGED);
                    ensure(@fwrite($copy,$chunk)===strlen($chunk),$failure);
                    hash_update($digest,$chunk);
                }
                ensure($stream===null,self::FORMAT);
                ensure($size===$opened['size'],self::CHANGED);
                ensure(@fflush($copy),$failure);
                return hash_final($digest);
            } finally {fclose($copy);}
        } finally {fclose($handle);}
    }

    // The operator's inbox is never cleaned here. Only remove files created in
    // the per-request workspace, even if conversion stops part way through.
    private static function cleanup(string $work): void {
        if (!is_dir($work) || is_link($work)) return;
        $snapshot=$work.'/snapshot';
        if (is_dir($snapshot) && !is_link($snapshot)) {
            foreach (@scandir($snapshot)?:[] as $name)
                if (preg_match('/^[A-Za-z]+\.jsonl?$/D',$name)) @unlink($snapshot.'/'.$name);
            @rmdir($snapshot);
        }
        if (is_file($work.'/copy.tar.gz')) @unlink($work.'/copy.tar.gz');
        if (is_file($work.'/copy.sql.gz')) @unlink($work.'/copy.sql.gz');
        if (is_file($work.'/copy.sql')) @unlink($work.'/copy.sql');
        @rmdir($work);
    }

    public static function preview(): ?array {
        $state=$_SESSION['forum_import']??null;
        if (!$state || $state['uid']!==($_SESSION['uid']??null) || $state['version']!==($_SESSION['version']??null) || $state['expires']<=time()) {
            unset($_SESSION['forum_import']);
            return null;
        }
        return $state;
    }

    public static function request(string $action): array {
        $uid=self::administrator();
        ensure(($_SERVER['REQUEST_METHOD']??'')==='POST' && isset($_SESSION['csrf']) && is_string($_POST['csrf']??null)
            && hash_equals($_SESSION['csrf'],$_POST['csrf']),'Form expired. Reload and try again.',403);
        ensure(in_array($action,['import-preview','import-apply'],true),'Unknown import operation.');
        throttle('forum-import:'.$uid,12,600);
        ensure(self::ready(),'Use an empty installation with only the original administrator and registration closed.',409);
        $apply=$action==='import-apply';
        $state=self::preview();
        $choose=isset($_POST['owner_review']) || isset($_POST['owner_choice']);
        unset($_SESSION['forum_import']);
        if ($apply || $choose) {
            ensure($state && hash_equals($state['ticket'],field('ticket',64,false)) && hash_equals($state['digest'],field('digest',64,false)),
                'This preview expired or was replaced. Run a new preview.',409);
            // The browser cannot substitute the source or change converter options.
            $platform=$state['platform'];
            $name=$state['name'];
            $prefix=$state['prefix'];
            $root=$state['root']??'';
            $auto=false;
            $options=$state['options']??[];
            if ($apply) {
                ensure(!$choose && (empty($state['ownerConflict']) || isset($options['owner'])),
                    'Choose what to do with the matching account and review the preview first.',409);
                ensure(($_POST['confirm']??null)==='on','Confirm the private import after reviewing the preview.');
            } else {
                $decision=$_POST['owner_choice']??'';
                ensure(!empty($state['ownerConflict']) && in_array($decision,['separate','link','source'],true),
                    'Choose how to handle the matching account.');
                ensure($decision==='separate' || !empty($state['ownerConflict']['id']),'This account cannot be linked.',409);
                ensure($decision!=='source' || (!empty($options['complete']) && !empty($options['logins']) && !empty($options['staff'])),
                    'Source sign-in requires a full migration with verified staff.',409);
                $options['owner']=$decision!=='separate';
                $options['source_owner']=$decision==='source';
            }
        } else {
            $options=['rights'=>($_POST['source_rights']??'')==='on',
                'smf_rights'=>($_POST['smf_board_rights']??'')==='on',
                'navigation'=>($_POST['restore_navigation']??'')==='on',
                'portraits'=>($_POST['show_portraits']??'')==='on',
                'directory'=>($_POST['directory_names']??'')==='on','feedback'=>($_POST['approved_feedback']??'')==='on','activate'=>($_POST['activate_theme']??'')==='on',
                'youtube'=>($_POST['load_youtube']??'')==='on',
                'events'=>($_POST['public_events']??'')==='on','themes'=>!isset($_POST['skip_themes'])];
            foreach (['downloads','gallery','portal'] as $module)
                $options['smf_'.$module]=!isset($_POST['skip_smf_'.$module]);
            if (($_POST['invision_full']??'')==='on') {
                $options['complete']=true;
                $options['readers']=($_POST['invision_readers']??'')==='on';
                foreach (['navigation','directory','portraits','activate','events','themes','feedback','rights'] as $key)
                    $options[$key]=true;
                $options['packages']=($_POST['invision_packages']??'')==='on';
                $options['logins']=($_POST['invision_accounts']??'')==='on';
                $options['staff']=$options['logins'] && ($_POST['invision_staff']??'')==='on';
            }
            $platform=field('platform',20);
            ensure($platform==='auto' || isset(self::PLATFORMS[$platform]),'Choose a supported forum platform.');
            $name=field('backup',100);
            $root=field('forum_root',1024,false);
            $mode=field('file_source',16,false);
            ensure(in_array($mode,['','auto','folder','remote','later'],true),'Choose a file source.');
            if ($mode==='auto') {$root='';$options['detect_root']=true;}
            if (in_array($mode,['auto','folder'],true)) {
                $strategy=field('file_strategy',16,false);
                ensure(in_array($strategy,['','link','copy'],true),'Choose how to use the original folders.');
                if ($strategy==='copy') $options['copy_local']=true;
            }
            if ($mode==='later') $root='';
            if ($mode==='remote') {
                $root='';
                $profiles=self::profiles();
                foreach (STORAGE as $kind=>$_) {
                    $nameForLibrary=field('remote_'.$kind,32,false);
                    if ($nameForLibrary==='') continue;
                    ensure(isset($profiles[$nameForLibrary]),'Select an approved media profile.');
                    $options['remote'][$kind]=$nameForLibrary;
                }
                ensure(!empty($options['remote']),'Install and select at least one private media profile.');
            }
            $prefix=field('prefix',64,false);
            ensure(preg_match('/^[A-Za-z0-9_]*$/D',$prefix),'Use letters, digits and underscores for the table prefix.');
            $auto=$prefix==='' && !isset($_POST['unprefixed']);
            if ($prefix==='') $prefix=isset($_POST['unprefixed'])?'':(self::PREFIX[$platform]??'');
        }
        ensure(self::inbox()!==null,self::MISSING);
        ensure(isset(self::choices()[$name]),self::MISSING);
        return compact('uid','platform','name','prefix','root','apply','auto','options')+[
            'version'=>(int)$_SESSION['version'],'state'=>($apply || $choose)?$state:null
        ];
    }

    // Matching is opt-in and limited to one eligible account. Never identify
    // the owner by a display name, a privileged group, or a numeric ID alone.
    public static function ownerMatch(string $snapshot,int $uid,bool $detect=false): array {
        $owner=one("SELECT email FROM users WHERE id=1 AND role='admin' AND blocked=0");
        if ($detect && (!$owner || $uid!==1 || empty($owner['email']))) return [];
        ensure($owner && $uid===1 && !empty($owner['email']),'Only the installer account may link its history.',403);
        $email=emailFor($owner['email']);
        $match=null;
        foreach (readLines($snapshot.'/members.jsonl') as $r) {
            if (strtolower(trim((string)($r['email']??'')))!==$email) continue;
            $name=trim((string)($r['name']??''));
            if ($match || (int)$r['id']<=0 || !validName($name) || !empty($r['banned']) || !empty($r['validating']) || !empty($r['spammer'])) {
                if ($detect) return ['unavailable'=>true];
                throw new Problem('The matching account is ambiguous or ineligible. Keep the accounts separate.',409);
            }
            $match=['id'=>(int)$r['id'],'name'=>$name];
        }
        if ($detect && $match===null) return [];
        ensure($match!==null,'No matching owner email. Run a new preview to keep the installer login separate.',409);
        return $match;
    }

    // Use the actual mapped memberships, both before and after linking.
    // A group name (including "Owner") never grants an administrator role.
    private static function ownerGroups(array $match,bool $linked): array {
        if (!isset($match['id'])) return [];
        $row=one("SELECT local_id,original FROM legacy WHERE kind='members' AND source_id=?",[(string)$match['id']]);
        ensure($row && ((int)$row['local_id']===1)===$linked,self::CHANGED,409);
        $source=json_decode($row['original'],true,128,JSON_THROW_ON_ERROR);
        $primary=(int)$source['primaryGroup'];
        $expected=array_fill_keys([$primary,...$source['secondaryGroups']],true);
        $groups=[];
        foreach (rows("SELECT l.source_id,t.name,m.main FROM membership m JOIN teams t ON t.id=m.team
            JOIN legacy l ON l.kind='groups' AND l.local_id=m.team WHERE m.user=? ORDER BY m.main DESC,m.team",[$row['local_id']]) as $group) {
            $id=(int)$group['source_id'];
            ensure(isset($expected[$id]) && (bool)$group['main']===($id===$primary),self::CHANGED,409);
            unset($expected[$id]);
            $groups[]=['source'=>$id,'name'=>$group['name'],'primary'=>$id===$primary];
        }
        ensure(!$expected && (!$linked || value("SELECT 1 FROM users WHERE id=1 AND role='admin' AND blocked=0")),self::CHANGED,409);
        return $groups;
    }

    // Recheck the grant against the database at execution and again inside
    // the write transaction. The command-line worker never opens a web session.
    private static function authorized(int $uid,int $version): bool {
        return !Assurance::restricted() && (bool)value("SELECT 1 FROM users WHERE id=? AND version=? AND blocked=0 AND role='admin'",[$uid,$version]);
    }

    public static function execute(array $job): array {
        ['uid'=>$uid,'version'=>$version,'platform'=>$platform,'name'=>$name,'prefix'=>$prefix,
            'root'=>$root,'apply'=>$apply,'state'=>$state]=$job;
        ensure(self::authorized($uid,$version),'Administrator access required.',403);
        ensure(self::ready(),'Import requires an empty installation with registration closed.',409);
        ensure((!$apply && $platform==='auto' || isset(self::PLATFORMS[$platform])) && is_string($prefix) && preg_match('/^[A-Za-z0-9_]{0,64}$/D',$prefix),self::FAILED);
        if ($apply) ensure($state && $state['uid']===$uid && $state['version']===$version
            && $state['expires']>time() && $state['name']===$name && $state['platform']===$platform
            && $state['prefix']===$prefix && ($state['root']??'')===$root,self::CHANGED,409);
        $work=realpath(dataDir()).DIRECTORY_SEPARATOR.'.import-'.bin2hex(random_bytes(16));
        ensure(@mkdir($work,0700),'Cannot create private import workspace.');
        register_shutdown_function(static fn()=>self::cleanup($work));
        try {
            ImportJobs::progress('Checking backup');
            $archive=(bool)preg_match('/\.(?:tar\.gz|tgz)$/iD',$name);
            $path=$work.($archive?'/copy.tar.gz':'/copy.sql');
            $source=self::copySource($name,$path);
            if ($state) ensure(hash_equals($state['source'],$source),self::CHANGED,409);
            $selection=ImportArchive::inspect($path,$platform,!empty($job['auto'])?null:$prefix,$prefix,$archive?$work.'/copy.sql':null);
            [$prefix,$databases]=$selection;
            if ($platform==='auto') $platform=$selection[2];
            $options=$job['options']??[];
            if ($apply) ensure($options===($state['options']??[]),self::CHANGED,409);
            if (!empty($options['source_owner'])) {
                ensure(!empty($options['owner']) && !empty($options['complete']) && !empty($options['logins'])
                    && !empty($options['staff']) && str_starts_with($platform,'invision'),
                    'Choose an eligible source administrator first.',409);
            }
            if (!empty($options['complete']) && str_starts_with($platform,'invision'))
                ensure(PHP_SAPI==='cli','Full migrations need the private import worker. Start the worker and retry.',409);
            $hints=$root!=='' || !empty($options['detect_root'])?new ImportMediaHints():null;
            $themes=null;
            $smfModules=[];
            $smfRights=null;
            if ($platform==='smf' && !empty($options['smf_rights'])) {
                ensure(PHP_SAPI==='cli','Start the private import worker to restore SMF permissions.',409);
                require_once __DIR__.'/SmfBoardRights.php';
                $smfRights=new SmfBoardRights($prefix);
            }
            $snapshot=$work.'/snapshot';
            ImportJobs::progress('Reading SQL');
            require_once __DIR__.'/Import.php';
            require_once __DIR__.'/Capture.php';
            require_once __DIR__.'/Backup.php';
            require_once __DIR__.'/OtherForums.php';
            // Progress output and parser diagnostics are CLI-only. Never print
            // paths, source data or raw exception messages into an admin page.
            ob_start();
            try {
                if (str_starts_with($platform,'invision')) {
                    if (!empty($options['themes'])) {
                        require_once __DIR__.'/ThemeBackup.php';
                        $themes=new ThemeBackup();
                    }
                    $inventory=(new Backup())->convert($platform==='invision'?'auto':substr($platform,-1),$work.'/copy.sql',$snapshot,$prefix,$hints,$themes);
                    $review=$inventory['review']??[];
                } else {
                    if (!empty($options['themes'])) {
                        require_once __DIR__.'/SmfTheme.php';
                        $themes=match($platform) {
                            'smf'=>new SmfTheme(),'phpbb'=>new PhpbbTheme(),'mybb'=>new MybbTheme(),
                            default=>null
                        };
                    }
                    if ($platform==='smf') {
                        if ($options['smf_downloads']??true) {
                            require_once __DIR__.'/SmfDownloads.php';
                            $smfModules['downloads']=new SmfDownloads();
                        }
                        if ($options['smf_gallery']??true) {
                            require_once __DIR__.'/SmfGallery.php';
                            $smfModules['gallery']=new SmfGallery();
                        }
                        if ($options['smf_portal']??true) {
                            require_once __DIR__.'/SmfPages.php';
                            $smfModules['portal']=new SmfPages();
                        }
                    }
                    $inventory=(new OtherForums($platform,$prefix,$hints,$themes,$smfModules,$smfRights))->convert($work.'/copy.sql',$snapshot);
                    $review=$inventory['skipped']??[];
                }
                $manifest=file_get_contents($snapshot.'/manifest.json');
                $metadata=json_decode($manifest,true,32,JSON_THROW_ON_ERROR);
                $files=$metadata['files'];
                if ($platform==='invision') $platform='invision'.$metadata['version'];
                ensure(isset(self::PLATFORMS[$platform]),self::FAILED);
            } catch (Throwable $error) {
                if ($error instanceof Problem && $error->getMessage()===Backup::NEED_VERSION) throw $error;
                if ($smfRights) throw new Problem('Cannot verify SMF records and permissions together. Check the backup or turn off SMF board access and preview a private import.',409);
                throw new Problem(self::FAILED,422);
            } finally {ob_end_clean();}
            $digest=hash('sha256',$manifest);
            if ($state) ensure(hash_equals($state['digest'],$digest),self::CHANGED,409);
            ensure(!empty($files['forums']['rows']),'The backup has no discussion forums.');

            ImportJobs::progress('Checking media folders');
            if (!$state && !empty($options['detect_root'])) {
                $selection=ForumRoot::detect($platform,$snapshot,$hints?->paths()??[]);
                $root=$selection['root']??'';
                $plan=$selection['plan']??[];
            } else $plan=$root===''?[]:ForumRoot::plan($platform,$root,$snapshot,$hints?->paths()??[]);
            if ($apply) ensure($plan===($state['plan']??[]),self::CHANGED,409);
            // Forum styles live beside uploads. Only the operator-authorised
            // root is permitted, never an absolute path from source settings.
            $artRoot=in_array($platform,['smf','phpbb','mybb'],true)?($root!==''?$root:null):($plan['uploads']??null);
            $themeDigest=$themes?->prepare($artRoot,$metadata['inputSha256']??null)??'';
            if ($apply) ensure($themeDigest===($state['themeDigest']??''),self::CHANGED,409);
            $smfDigests=[];
            foreach ($smfModules as $key=>$module) {
                ImportJobs::progress('Checking Simple Machines '.ucfirst($key));
                $input=$metadata['inputSha256']??null;
                $smfDigests[$key]=$key==='downloads'
                    ?$module->prepare(isset($plan['downloads'])?$artRoot:null,$input,$plan['downloads']??null)
                    :$module->prepare($artRoot,$input);
            }
            if ($apply) ensure($smfDigests===($state['smfDigests']??[]),self::CHANGED,409);
            ImportJobs::progress($apply?'Importing records':'Validating records');
            // The second authorization and emptiness checks share the write lock
            // with the import. A concurrent setup action cannot be overwritten.
            $guard=static function(string $actual) use($uid,$version,$digest,$apply,$platform,$root,$plan): void {
                ensure(self::authorized($uid,$version) && self::ready() && hash_equals($digest,$actual),self::CHANGED,409);
                if ($root!=='') ForumRoot::apply($platform,$root,$plan);
                if ($apply) audit($uid,'Imported '.self::PLATFORMS[$platform].' · '.substr($digest,0,16));
            };
            try {
                // Apply designs and calendar visibility under the same lock and rollback as the data.
                $invision=str_starts_with($platform,'invision');
                // Missing choice means that only a rollback preview is allowed.
                // Never offer linking for adapters without Invision's status checks.
                $ownerConflict=self::ownerMatch($snapshot,$uid,true);
                if (!$invision && $ownerConflict) $ownerConflict=['unsupported'=>true];
                $owner=null;
                if ($invision && !empty($options['owner'])) {
                    ensure($ownerConflict,'No matching owner email. Run a new preview.',409);
                    ensure(isset($ownerConflict['id']),'The matching account is ambiguous or ineligible.',409);
                    $owner=$ownerConflict;
                }
                if ($state) ensure(($state['ownerConflict']??[])===$ownerConflict,self::CHANGED,409);
                if ($apply && $ownerConflict) ensure(isset($options['owner']) && $options['owner']===($state['options']['owner']??null),
                    'Choose what to do with the matching account and review the preview first.',409);
                if ($apply) ensure(($state['extras']['owner']??null)===$owner,self::CHANGED,409);
                $finish=static function() use($platform,$apply,$themes,$smfModules,$smfRights,$options,$owner,$ownerConflict,$invision,$state,$plan,$work,$prefix,$inventory): array {
                    // Resolve the real member and board mappings under the
                    // migration lock before inventorying any package copies.
                    $smfCounts=[];
                    foreach ($smfModules as $key=>$module) {
                        $counts=$module->save($apply);
                        unset($counts['status'],$counts['galleryDigest']);
                        $smfCounts[$key]=$counts;
                    }
                    if ($apply) ensure($smfCounts===($state['extras']['smfCounts']??[]),self::CHANGED,409);
                    $copyLocal=!empty($options['copy_local']);
                    ensure(!$copyLocal || $plan,'No approved local libraries to copy. Select the original forum folder.',409);
                    $remote=ImportJobs::remotePlan($copyLocal?array_fill_keys(array_keys($plan),null):($options['remote']??[]));
                    if ($state) ensure(($state['extras']['remote']??[])===$remote,self::CHANGED,409);
                    $rights=$invision && !empty($options['rights'])?restoreImportedForumRights():null;
                    if ($smfRights) {
                        $rights=$smfRights->save($apply);
                        unset($rights['status']);
                        if ($apply) ensure($rights===($state['extras']['rights']??null),self::CHANGED,409);
                    }
                    $navigation=$invision && !empty($options['navigation'])?restoreImportedNavigation(!empty($options['packages'])):null;
                    $designs=$themes?->save($invision?substr($platform,-1):$platform,$apply,!empty($options['activate']));
                    $public=str_starts_with($platform,'invision') && !empty($options['events'])?restorePublicCalendar():0;
                    $events=(int)value('SELECT COUNT(*) FROM events WHERE source_id IS NOT NULL');
                    // This site setting is part of the previewed import transaction.
                    // An unchecked option never turns off an existing player policy.
                    if ($invision && !empty($options['youtube']) && !Assurance::restricted()) configure('embed_youtube','1');
                    $feedback=[];
                    if (str_starts_with($platform,'invision') && !empty($options['feedback'])) {
                        require_once __DIR__.'/Feedback.php';
                        $feedback=restoreApprovedDownloads();
                    }
                    $directory='private';
                    if (str_starts_with($platform,'invision') && !empty($options['directory'])) {
                        // Standard guest and member group IDs. Unknown permissions never grant visibility.
                        foreach (['2'=>'public','3'=>'members'] as $id=>$audience) {
                            $group=value("SELECT original FROM legacy WHERE kind='groups' AND source_id=?",[(string)$id]);
                            $g=$group?json_decode($group,true,32)['original']??[]:[];
                            if (($g['g_view_board']??'')==='1' && ($g['g_use_search']??'')==='1') {
                                $directory=$audience;
                                break;
                            }
                        }
                        configure('imported_directory',$directory);
                        configure('imported_portraits',!empty($options['portraits']) && $directory!=='private'?'1':'0');
                    }
                    $modules=[];
                    if ($invision && !empty($options['complete'])) {
                        require_once __DIR__.'/InvisionMigration.php';
                        $modules=InvisionMigration::run((int)substr($platform,-1),$work.'/copy.sql',$prefix,$inventory,$options,$owner);
                        if ($apply) ensure($modules===($state['extras']['modules']??null),'The module results changed. Run a new preview.',409);
                    }
                    $ownerGroups=self::ownerGroups($ownerConflict,$owner!==null);
                    if ($apply) ensure($ownerGroups===($state['extras']['ownerGroups']??[]),self::CHANGED,409);
                    return compact('designs','public','events','feedback','directory','owner','ownerGroups','rights','navigation','remote','modules','smfCounts');
                };
                $result=(new Migrator($owner['id']??null))->run($snapshot,!$apply,$guard,$finish);
            } catch (Throwable $error) {
                if ($error instanceof Problem && in_array($error->getCode(),[403,409],true)) throw $error;
                throw new Problem(self::FAILED,422);
            }
            if ($apply) return ['digest'=>$digest];
            return compact('uid','platform','name','prefix','source','digest','root','plan','version','databases','options','themeDigest','smfDigests')+[
                'extras'=>$result['extras'],'ownerConflict'=>$ownerConflict,
                'ticket'=>bin2hex(random_bytes(24)),'expires'=>time()+3600,
                'rows'=>$result['rows'],'review'=>array_filter($review+$result['review']),
                'groupLimits'=>$result['groupLimits']
            ];
        } finally {self::cleanup($work);}
    }

    public static function run(string $action): string {
        $job=self::request($action);
        ensure(empty($job['options']['remote']) && empty($job['options']['copy_local']),'Use the background worker to copy files.');
        $result=self::execute($job);
        if ($job['apply']) {
            $_SESSION['notice']='Import complete. Review permissions and file links before opening the site.';
            return '?p=migration';
        }
        $_SESSION['forum_import']=$result;
        return '?p=imports#review';
    }
}

function adminImportAction(string $action): string {
    return AdminImport::run($action);
}

// Display only the validated projection, never source CSS, paths or images.
function importDesignReview(array $designs,string $platform): void {
    $name=$designs['defaultName']??'';
    $mode=($designs['layout']??'')==='midnight'?'dark':'light';
    $palette=$designs['palette']??[];
    $folder=match ($platform) {'phpbb'=>'styles','mybb'=>'images','smf'=>'Themes',default=>'uploads'};
    $local=$designs['localFolder']??null;
    $needsFiles=$local===false || !empty($designs['logosNotRequested']);
    ?>
    <fieldset class="stack">
        <legend>Imported designs</legend>
        <div class="row tools">
            <strong><?=esc($name?:'No matching default theme')?></strong>
            <span class="badge"><?=!empty($designs['activated'])?'New default on apply':($name?'Private on apply':'Current default kept')?></span>
        </div>
        <?php if (!empty($designs['layout'])): ?>
        <div class="muted"><?=esc(ucfirst($designs['layout']))?> layout · <?=!empty($designs['defaultLogo'])?'Logo matched':'No logo matched'?> · <?=!empty($designs['banner'])?'Banner matched':'No banner matched'?></div>
        <?php endif; ?>
        <?php if (!empty($palette[$mode])): ?>
        <div class="row tools" role="group" aria-label="Default theme colours">
            <?php foreach (['base'=>'Page','paper'=>'Cards','ink'=>'Text','accent'=>'Links','button'=>'Buttons'] as $key=>$label):
                $hex=$palette[$mode][$key]??'';
                if (!preg_match('/^#[a-f0-9]{6}$/iD',$hex)) continue;
                $status=in_array("$mode.$key",$designs['corrected']??[],true)?'Contrast adjusted':
                    (in_array("$mode.$key",$designs['matched']??[],true)?'Matched':'Fallback'); ?>
                <label><?=esc($label)?><input type="color" disabled value="<?=esc($hex)?>"><small><?=esc(strtoupper($hex))?> · <?=$status?></small></label>
            <?php endforeach; ?>
        </div>
        <?php $details=[];
        foreach (['width'=>'Page width','radius'=>'Corners','font_size'=>'Font size','line_height'=>'Line height','button_radius'=>'Button corners','avatar_radius'=>'Avatar corners'] as $key=>$label)
            if (isset($palette[$key])) $details[]=$label.' '.(int)$palette[$key].(in_array($key,['line_height','avatar_radius'],true)?'%':' px');
        if ($details): ?><small><?=esc(implode(' · ',$details))?></small><?php endif; endif;?>
        <div class="stat row"><span>Designs ready</span><b><?=number_format($designs['themes'])?> of <?=number_format($designs['sourceThemes'])?></b></div>
        <small><?=number_format($designs['mappedSettings'])?> settings mapped · <?=number_format($designs['logos'])?> logos · <?=number_format($designs['contrastAdjustments'])?> contrast adjustments<?php if (!empty($designs['inheritedThemes'])): ?> · <?=number_format($designs['inheritedThemes'])?> with inherited styles<?php endif;?></small>
        <?php if (!empty($designs['linkHosts'])): ?><p>Imported header links · <?=esc(implode(', ',$designs['linkHosts']))?></p><?php endif;?>
        <?php if ($needsFiles || !empty($designs['logosUnavailable']) || !empty($designs['invalidParents']) || !empty($designs['unsupportedThemes'])): ?>
        <div class="notice"><strong>Check before applying</strong>
            <?php if ($needsFiles): ?><p>For local artwork and styles, choose the original forum folder containing <code><?=esc($folder)?></code> and run a new preview.</p><?php endif; ?>
            <?php if (!empty($designs['logosUnavailable'])): ?><p><?=number_format($designs['logosUnavailable'])?> logo references could not be matched. Check the original files and PHP image support. Remote artwork is skipped.</p><?php endif; ?>
            <?php if (!empty($designs['invalidParents'])): ?><p><?=number_format($designs['invalidParents'])?> parent chains could not be resolved. Check the parent theme records and their visibility.</p><?php endif; ?>
            <?php if (!empty($designs['unsupportedThemes'])): ?><p><?=number_format($designs['unsupportedThemes'])?> designs had no supported settings or artwork and will be skipped.</p><?php endif;?>
        </div>
        <?php endif; ?>
        <small>Review imported designs in Administration → Themes. Only the selected default will be enabled automatically.</small>
    </fieldset>
    <?php
}

function importOwnerGroupReview(array $groups): void {
    if (!$groups) return;
    echo '<dl>';
    foreach ($groups as $group) {
        echo '<dt>'.($group['primary']?'Original primary group':'Original secondary group').'</dt><dd><strong>'
            .esc($group['name']).'</strong> (#'.(int)$group['source'].')</dd>';
    }
    echo '</dl>';
}

function adminImportsPage(): void {
    $uid=AdminImport::administrator();
    titleBar(cxText('Import forums'),'<a class="btn soft" href="?p=admin">'.cxHtml('Administration').'</a>');
    $ready=AdminImport::ready();
    $files=$ready?AdminImport::choices():[];
    $job=ImportJobs::current($uid);
    $busy=in_array($job['status']??'',['queued','running'],true);
    if (($job['status']??'')==='review') $_SESSION['forum_import']=$job['review'];
    $roots=$ready?ForumRoot::options():[];
    $state=$ready && !$busy?AdminImport::preview():null;
    if (($_GET['review']??'')==='restart') $state=null;
    $match=$state['ownerConflict']??[];
    $ask=$match && (!isset($state['options']['owner']) || ($_GET['review']??'')==='account');
    ?>
    <div class="columns admin"><div class="stack">
    <?php if ($ready):?>
    <section id="import-task" class="card pad stack" data-job="<?=esc($busy?$job['id']:'')?>" data-online="<?=ImportJobs::online()?'1':'0'?>" <?=!$busy && ($job['status']??'')!=='failed'?'hidden':''?>>
        <h2>Database import</h2>
        <progress aria-label="Import stage progress" <?=$busy?'':'hidden'?>></progress>
        <span id="import-phase" role="status"><?=esc($job['error']??$job['stage']??'')?></span>
        <small id="import-help">The background worker keeps running if you close this tab. Return to Import forums to see the result.</small>
        <a href="?p=imports" class="more" id="import-refresh">Refresh status</a>
    </section>
    <?php endif;?>

    <?php if ($ask): ?>
    <section class="card pad stack" id="review">
        <h2>Administrator email found in the backup</h2>
        <p>No records have been saved. Your current email and administrator access will stay with this login.</p>
        <?php if (isset($match['id'])): ?>
            <p>The email matches <strong><?=esc($match['name'])?></strong> in the backup. Link the account only if it belongs to you.</p>
            <?php importOwnerGroupReview($state['extras']['ownerGroups']??[]); ?>
        <?php elseif (!empty($match['unsupported'])): ?>
            <p>This importer cannot verify the original account’s status. You can continue with separate accounts.</p>
        <?php else: ?>
            <p>The email matches multiple accounts or an account that cannot be linked. Keep them separate or check your backup.</p>
        <?php endif;?>
        <?=form('import-preview',0,'stack')?>
            <input type="hidden" name="backup" value="<?=esc($state['name'])?>">
            <input type="hidden" name="ticket" value="<?=esc($state['ticket'])?>">
            <input type="hidden" name="digest" value="<?=esc($state['digest'])?>">
            <input type="hidden" name="owner_review" value="1">
            <fieldset class="stack"><legend>How should the import handle this match?</legend>
                <label class="check"><input type="radio" name="owner_choice" value="separate" required>Keep the accounts separate</label>
                <small>Your installer profile stays as it is. The imported history stays with a separate account without a login or the duplicate email.</small>
                <?php if (isset($match['id'])): ?>
                <label class="check"><input type="radio" name="owner_choice" value="link" required>Link my account and history with my original groups</label>
                <small>Restore your original display name, primary and secondary groups, posts and private conversations. Keep your installer password and administrator role.</small>
                <?php if (!empty($state['options']['complete']) && !empty($state['options']['staff']) && !empty($state['options']['logins'])): ?>
                <label class="check"><input type="radio" name="owner_choice" value="source" required>Link my history and use my original forum password and groups</label>
                <small>This replaces the installer password and ends your current session. It requires a verified unrestricted source administrator with a supported password. Choose it only if you can still sign in to that account.</small>
                <?php endif;?>
                <?php endif;?>
            </fieldset>
            <button class="primary">Preview this choice</button>
        </form>
        <a class="more" href="?p=imports&amp;review=restart">Change backup or settings</a>
    </section>
    <?php else: if ($state): ?>
    <section class="card pad" id="review"><h2><?=cxHtml('Review your preview')?></h2>
    <p><?=esc(AdminImport::PLATFORMS[$state['platform']])?> · <?=esc($state['name'])?> · <?=$state['prefix']!==''?cxHtml('Prefix {name}',['name'=>$state['prefix']]):cxHtml('No prefix')?></p>
    <p><?=cxHtml('Validation passed. No records were saved. This preview expires at {time} UTC.',['time'=>gmdate('H:i',$state['expires'])])?></p>
    <?php if (($state['databases']??1)>1): ?><p>Found one matching forum among <?=number_format($state['databases'])?> SQL files. Only the matching database is selected.</p><?php endif;?>
    <?php if (!empty($state['plan'])): ?>
    <h3>Original media folders</h3><dl>
    <?php foreach (STORAGE as $key=>$label): ?><dt><?=esc($label)?></dt>
        <dd><code><?=esc($state['plan'][$key]??'No directory found. Link this library later.')?></code></dd>
    <?php endforeach;?></dl><p><?=empty($state['options']['copy_local'])?'Use the original files in place.':'Create independent copies and keep the originals untouched.'?> Verify missing files and permissions in File storage after importing.</p>
    <?php endif;?>
    <?php $extra=$state['extras']??[]; $designs=$extra['designs']??[];
    if (!empty($extra['remote'])): ?>
    <h3>Copy media files</h3>
    <p>After saving the database, the worker will copy files into private storage. Only complete libraries will be linked.
        Allow at least <?=number_format(array_sum(array_column($extra['remote'],'expected_bytes'))/1073741824,2)?> GiB plus space for
        <?=number_format(array_sum(array_column($extra['remote'],'unknown_sizes')))?> files of unknown size.</p>
    <?php foreach ($extra['remote'] as $kind=>$copy): ?>
    <p><?=esc(STORAGE[$kind])?> · <?=esc($copy['profile']??'Original folder')?> (<?=esc(strtoupper($copy['protocol']))?>) · <?=number_format($copy['paths'])?> files · <?=number_format($copy['expected_bytes'])?> known bytes · <?=number_format($copy['unresolved'])?> need review</p>
    <?php if ($copy['protocol']==='ftp'):?><strong>Plain FTP sends credentials and media without encryption.</strong><?php endif;?>
    <?php endforeach; endif;
    if (!empty($extra['smfCounts'])): ?>
    <h3>Simple Machines add-ons</h3>
    <?php foreach ($extra['smfCounts'] as $module=>$counts): ?>
    <p><strong><?=esc(['downloads'=>'Downloads System','gallery'=>'Gallery','portal'=>'SimplePortal'][$module])?></strong>
    <?php $shown=false; foreach ($counts as $key=>$count): if (!$count) continue; $shown=true; ?>
    · <?=number_format($count)?> <?=esc(['sourcePhotos'=>'source photos','matched'=>'files verified','unavailable'=>'unavailable',
        'labelsOnly'=>'labels without links','games'=>'game titles','unmappedAuthors'=>'unmatched authors'][$key]??$key)?>
    <?php endforeach; if (!$shown): ?> · No matching records<?php endif;?></p>
    <?php endforeach; ?>
    <p>Public SimplePortal link and arcade lists appear automatically at the bottom of the home page. Edit or disable them in Blocks. Restricted lists, menus, pages, albums and categories stay private. Games import as titles only.</p>
    <?php endif;
    if (!empty($extra['modules'])): ?>
    <h3>Full migration</h3>
    <?php foreach ($extra['modules'] as $module=>$result): ?>
    <p><strong><?=esc($module)?></strong> · <?=esc($result['status']==='review'?'Held for review':'Included')?>
    <?php foreach ($result['counts'] as $name=>$count): if (!$count) continue; ?>
        · <?=esc(str_replace('_',' ',$name))?> <?=number_format($count)?>
    <?php endforeach;?></p>
    <?php endforeach;endif;?>
    <?php if (!empty($extra['owner'])): ?>
    <h3>Installer account</h3><p>Your existing login will become <strong><?=esc($extra['owner']['name'])?></strong> (source member #<?=(int)$extra['owner']['id']?>), including posts, groups and private conversations. <?=!empty($state['options']['source_owner'])?'Your original forum password will replace the installer password. Sign in again after import.':'Your installer password and administrator role stay unchanged.'?></p>
    <?php importOwnerGroupReview($extra['ownerGroups']??[]); ?>
    <?php elseif ($match): ?>
    <h3>Installer account</h3><p>The matching account and its history will remain separate from your administrator login.</p>
    <?php endif; if ($match): ?>
    <a class="more" href="?p=imports&amp;review=account#review">Change account choice</a>
    <?php endif; if (isset($extra['rights'])): ?>
    <h3>Forum access</h3><p><?=$extra['rights']['public']?> public · <?=$extra['rights']['groups']?> group-restricted · <?=$extra['rights']['admin']?> held for administrator review. Counts include categories.</p>
    <?php if ($state['platform']==='smf'): ?>
    <p>Verified SMF groups can start topics in <?=(int)$extra['rights']['post']?> forums and reply in <?=(int)$extra['rights']['reply']?>. Public forums become readable as soon as you apply. Review posting rules, attachments and restricted forums before inviting members.</p>
    <?php endif; ?>
    <?php endif;
    if (isset($extra['navigation'])): $nav=$extra['navigation'];?>
    <h3>Navigation and visibility</h3>
    <p><?=$nav['links']?> menu entries enabled · <?=$nav['pages']?> public pages · <?=$nav['categories']?> download categories with audience rules.
    Verify public page contents before applying. <?=!empty($state['options']['packages'])?'Verified signed-in groups can download eligible files.':'Packages stay restricted until reviewed.'?></p>
    <?php endif;
    if ($designs) importDesignReview($designs,$state['platform']);
    if (!empty($extra['events'])): ?>
    <?php if (!empty($state['options']['youtube'])): ?><p>Click-to-load YouTube players will be enabled site-wide.</p><?php endif; ?>
    <h3>Calendar</h3><p><?=number_format($extra['public'])?> public events · <?=number_format($extra['events']-$extra['public'])?> administrator drafts.</p>
    <?php endif;?>
    <?php if (str_starts_with($state['platform'],'invision') && !empty($state['options']['directory'])): ?>
    <p>Imported display names · <?=esc(['public'=>'Guests and members','members'=>'Signed-in members','private'=>'Administrators only'][$extra['directory']])?>. Profiles remain private.</p>
    <?php if (!empty($state['options']['portraits']) && $extra['directory']!=='private'):?>
    <p>Author photos and recent topics will use this audience and the reader’s forum permissions.</p>
    <?php endif;?>
    <?php elseif (str_starts_with($state['platform'],'invision')): ?>
    <p>Imported names stay in the administrator directory. Change this in Advanced settings.</p>
    <?php endif; if (!empty($extra['feedback'])): ?>
    <h3>Approved download feedback</h3><p><?=number_format($extra['feedback']['review'])?> reviews · <?=number_format($extra['feedback']['comment'])?> comments will follow their download’s visibility.</p>
    <?php elseif (!empty($state['rows']['downloads']) && str_starts_with($state['platform'],'invision')): ?>
    <p>Imported feedback will wait for moderation. Change this in Advanced settings.</p>
    <?php endif;?>
    <?php foreach ($state['rows'] as $kind=>$count): if (!$count) continue; ?>
    <div class="stat row"><span><?=esc(ucfirst(preg_replace('/[A-Z]/',' $0',$kind)))?></span><b><?=number_format($count)?></b></div>
    <?php endforeach; $limits=$state['groupLimits']??null;
    if ($limits && ($limits['groups'] || $limits['reviewGroups'])): ?>
    <h3><?=cxHtml('Group limits')?></h3>
    <p><?=cxHtml('Groups with explicit limits · {count}',['count'=>number_format($limits['groups'])])?>
    · <?=cxHtml('Groups needing review · {count}',['count'=>number_format($limits['reviewGroups'])])?></p>
    <?php foreach ($limits['fields'] as $key=>$count):
        $label=GROUP_LIMIT_FIELDS[$key]??POST_ATTACHMENT_FIELDS[$key][0]??GROUP_QUOTA_FIELDS[$key][0]; ?>
    <div class="stat row"><span><?=esc($label)?> · <?=cxHtml('Groups')?></span><b><?=number_format($count)?></b></div>
    <?php endforeach; ?>
    <small><?=cxHtml('Daily allowances reset at midnight UTC. A zero allowance blocks an activity. Blank fields inherit. Check group limits before opening the forum.')?></small>
    <?php endif; if ($state['review']): ?><h3><?=cxHtml('Skipped or needing review')?></h3>
    <?php foreach ($state['review'] as $label=>$count): ?>
    <div class="stat row"><span><?=esc(ucfirst($label))?></span><b><?=number_format($count)?></b></div>
    <?php endforeach; endif;?>
    <details class="review"><summary><?=cxHtml('SHA-256 checksums')?></summary>
    <?php foreach (['source'=>'Backup','digest'=>'Snapshot'] as $key=>$label): ?>
    <p><?=cxHtml($label)?><br><code><?=implode('<wbr>',str_split(esc($state[$key]),12))?></code></p>
    <?php endforeach;?></details>
    <?=form('import-apply')?>
    <input type="hidden" name="ticket" value="<?=esc($state['ticket'])?>">
    <input type="hidden" name="digest" value="<?=esc($state['digest'])?>">
    <label class="check"><input type="checkbox" name="confirm" required><?=cxHtml('I reviewed the counts and have a separate backup.')?></label>
    <button class="primary"><?=$state['platform']==='smf' && !empty($extra['rights'])?'Apply import with reviewed permissions':cxHtml('Apply private import')?></button></form></section>
    <?php endif;?>
    <section class="card pad"><h2><?=cxHtml($state?'Start another preview':'Choose your backup')?></h2>
    <?php if (!$ready):?>
    <?php if (($job['status']??'')==='complete' && value('SELECT 1 FROM imports LIMIT 1')): ?>
    <p>Import complete. Review forum permissions and file access before opening registration.</p>
    <?php foreach ($job['media']??[] as $kind=>$report):?>
    <p><?=esc(STORAGE[$kind])?> · <?=esc($report['status'])?> · <?=number_format($report['copied']??0)?> files copied.
        <?php if ($report['status']==='review'):?>Source unchanged. Review the private staging folder before retrying.<?php endif;?></p>
    <?php endforeach;?>
    <?php else:?>
    <p><?=cxHtml('Imports need an empty installation with registration closed and only its original administrator. Existing communities cannot be merged or overwritten.')?></p><?php endif;?>
    <?php if (value('SELECT 1 FROM imports LIMIT 1')): ?><a class="more" href="?p=migration"><?=cxHtml('Review imported content')?></a><?php endif;?>
    <?php else:?>
    <?php mediaProfileGuide(); ?>
    <?=form('import-preview',0,'stack')?>
    <label><?=cxHtml('Source platform')?><select name="platform" required><?=options(['auto'=>'Detect automatically']+AdminImport::PLATFORMS,'auto')?></select></label>
    <?php if ($chunk=ImportUpload::chunkSize()): ?>
    <section id="sql-transfer" class="stack" hidden data-part="<?=$chunk?>" data-budget="<?=ImportUpload::maxSize()?>">
        <label class="sql-picker"><strong>Upload a database backup</strong>
            <span>Choose a MySQL or MariaDB export in .sql, .sql.gz, .tar.gz or .tgz format. Large files upload in small pieces.</span>
            <input type="file" accept=".sql,.sql.gz,.tar.gz,.tgz,.gz" id="sql-file">
        </label>
        <div id="sql-progress" hidden>
            <progress max="100" value="0" aria-label="Backup upload progress"></progress>
            <div class="row tools"><span class="grow" id="sql-bytes"></span>
                <button type="button" id="sql-pause" class="btn soft">Pause</button>
                <button type="button" id="sql-cancel" class="btn soft">Cancel upload</button></div>
        </div>
        <span role="status" id="sql-message">After an interruption, select the same file to resume within 24 hours.</span>
    </section>
    <noscript>Use JavaScript to upload a file or select a backup from the private inbox below.</noscript>
    <?php else: ?><p>Browser uploads are disabled. Use the private inbox.</p><?php endif;?>
    <label><?=cxHtml('Backup file')?><select name="backup" required><?=options([''=>cxText('Select a backup')]+$files,$state['name']??(count($files)===1?array_key_first($files):''))?></select></label>
    <small id="sql-empty" <?=$files?'hidden':''?>>No eligible backups in the private inbox yet. Upload a file above or ask the server operator to stage one.</small>
    <label>File source<select name="file_source" id="file-source">
        <option value="auto">Find files automatically on this server or NAS</option>
        <option value="folder">Choose the original forum folder</option>
        <option value="remote">Copy from SFTP, FTPS or FTP</option>
        <option value="later">Import database only and link files later</option>
    </select></label>
    <small id="source-auto">The preview checks approved roots and matches file samples to the backup. Review the selected paths before importing.</small>
    <fieldset class="stack" id="source-strategy"><legend>Server or NAS files</legend>
    <label class="check"><input type="radio" name="file_strategy" value="link" checked>Use files in place</label>
    <small>Keep using the original folders. They must remain accessible to the forum.</small>
    <label class="check"><input type="radio" name="file_strategy" value="copy">Create new copies</label>
    <small>Copy referenced files into private storage. Original files are left untouched. Set CX_MEDIA_STAGE on the worker first.</small>
    </fieldset>
    <fieldset id="source-remote" class="stack"><legend>Approved remote profiles</legend>
    <small>SFTP, FTPS and FTP always download copies. Members never connect to the original server.</small>
    <?php $profiles=AdminImport::profiles();foreach(STORAGE as $kind=>$label):
        $match=array_filter($profiles,static fn($name)=>$name===$kind || str_ends_with($name,'-'.$kind));?>
    <label><?=esc($label)?><select name="remote_<?=$kind?>"><?=options([''=>'Skip this library']+$profiles,count($match)===1?reset($match):'')?></select></label>
    <?php endforeach;?>
    <small>Each library uses an operator-approved profile. <a href="#media-profile" id="profile-help">Create a profile</a> and refresh this page after installation.</small>
    </fieldset>
    <div id="source-folder"><label>Original forum root <span class="muted">Optional</span>
        <input name="forum_root" type="text" list="forum-roots" maxlength="1024" autocomplete="off"
            placeholder="Folder containing the uploads directory" value="<?=esc($state['root']??(count($roots)===1?$roots[0]:''))?>">
    </label>
    <datalist id="forum-roots"><?php foreach ($roots as $choice):?><option value="<?=esc($choice)?>"></option><?php endforeach;?></datalist>
    <small>Use one approved folder on this server or a mounted share. The preview checks the source settings, file samples and approved nearby media folders. Leave blank to link files later.</small>
    <?php if (!$roots):?><small>To approve a parent folder, set <code>CX_FORUM_ROOT</code> or add it to <code>forum-roots.json</code> in the private data folder.</small><?php endif;?>
    </div>
    <?php $local=getenv('CX_LOCAL_ONLY')==='1'; ?>
    <fieldset class="stack"><legend>Invision 4 and 5 migration</legend>
    <?=box('invision_full','Import the complete community in one job',!empty($state['options']['complete']))?>
    <small>Includes supported modules, history, menus, permissions, theme, calendars, feedback, names and portraits. A public store can reopen with eligible products and new subscription offers. Check the preview counts. Checkout requires your own gateway. Existing subscriptions and keys stay out.</small>
    <?=box('invision_packages','Allow signed-in groups with matching source permissions to download free files',!empty($state['options']['packages']))?>
    <?=box('invision_readers','Import matched download history for administrators and retain new member downloads beyond 30 days',!empty($state['options']['readers']))?>
    <small>Guests remain anonymous. Without this option the import keeps daily totals and new member history expires after 30 days.</small>
    <?=box('invision_accounts','Keep eligible member sign-ins from this trusted backup',!empty($state['options']['logins']))?>
    <small>This stores a second copy of supported password hashes. Use only your own trusted backup. Password changes will not sync. Restricted accounts stay locked.</small>
    <?=box('invision_staff','Also restore verified unrestricted administrator and moderator group roles',!empty($state['options']['staff']))?>
    <small>These three choices only apply to a full import. Staff access requires sign-in migration. You can choose how to handle a matching installer account after validation.</small>
    </fieldset>
    <details id="advanced-import"><summary>Advanced settings</summary>
    <div class="stack">
    <?=input('prefix','Custom table prefix',$state['prefix']??'','text',64,false)?>
    <small><?=cxHtml('Leave blank to detect the table prefix automatically.')?></small>
    <?=box('unprefixed','Use no prefix when blank',isset($state) && $state['prefix']==='')?>
    <fieldset class="stack" id="import-designs"><legend>Invision, Simple Machines, phpBB and MyBB themes</legend>
    <?=box('activate_theme','Use the original default theme when available',$state['options']['activate']??$local)?>
    <small>Supported colours, layout and logos are converted to editable designs. Activating an Invision default hides other themes. Simple Machines, phpBB and MyBB keep existing theme choices. Review imported designs in Administration → Themes.</small>
    <small>For Simple Machines, select the original forum folder including Themes and attachments. A database backup alone may contain only the theme name.</small>
    <small>For phpBB, include <code>styles</code> with the active parent styles. For MyBB, include <code>images</code> and the parent themes in the backup. Preview the matched colours and artwork before applying. Templates, scripts and external resources stay on the original site.</small>
    <?=box('skip_themes','Skip all theme imports',isset($state['options']) && empty($state['options']['themes']))?>
    </fieldset>
    <fieldset class="stack" id="smf-settings"><legend>Simple Machines add-ons</legend>
    <?=box('smf_board_rights','Restore verified SMF board access and posting permissions',!empty($state['options']['smf_rights']))?>
    <small>Optional. Public forums become readable immediately after import. Keep this off for a private review. Requires the import worker and a complete SMF 2.0 or 2.1 backup. Boards with unclear access stay restricted. Check custom groups and attachment permissions before opening the site.</small>
    <small>Public SimplePortal link and arcade lists appear below the forums automatically. You can change them in Blocks. Restricted blocks, page drafts and menus stay private. Use the worker to process gallery images.</small>
    <?=box('skip_smf_downloads','Skip Downloads System categories, packages and feedback',!($state['options']['smf_downloads']??true))?>
    <?=box('skip_smf_gallery','Skip Gallery albums and photos',!($state['options']['smf_gallery']??true))?>
    <?=box('skip_smf_portal','Skip SimplePortal pages, links, arcade titles and menu entries',!($state['options']['smf_portal']??true))?>
    </fieldset>
    <fieldset class="stack" id="invision-settings"><legend>Invision</legend>
    <?=box('directory_names','Match display names to the original search permissions',$state['options']['directory']??$local)?>
    <small>Uses the standard guest and member groups. Excludes blocked users, hidden primary groups and names containing @. Profiles stay private.</small>
    <?=box('show_portraits','Show imported author photos and activity cards',$state['options']['portraits']??$local)?>
    <small>Requires display names above. Only shows authors with readable posts. Photo previews require PHP GD.</small>
    <?=box('source_rights','Restore supported forum permissions',$state['options']['rights']??$local)?>
    <small>Guests can read verified public forums immediately. Passwords, clubs and uncertain access rules require administrator review.</small>
    <?=box('restore_navigation','Restore menus, public pages and download listings',$state['options']['navigation']??$local)?>
    <small>Use the original guest and group permissions. Review public page contents first. File packages stay restricted until reviewed separately.</small>
    <?=box('public_events','Show approved events on public calendars',$state['options']['events']??$local)?>
    <small>Club events, unknown permissions and schedules needing review stay in administrator drafts. Check the counts before applying.</small>
    <?=box('load_youtube','Enable click-to-load YouTube players on this site',$state['options']['youtube']??($local && setting('embed_youtube','unset')==='unset'))?>
    <small>Works in events, downloads and forum posts. YouTube receives the visitor’s IP address and site origin only when the player is loaded. Leave unchecked to keep the current setting.</small>
    <?=box('approved_feedback','Restore approved reviews, ratings and comments on available downloads',$state['options']['feedback']??$local)?>
    <small>Feedback follows each download’s audience. Hidden, paid and uncertain items stay in review.</small>
    </fieldset>
    </div></details>
    <button class="primary" id="run-import-preview"><?=cxHtml('Run preview')?></button></form>

    <?php endif;?>
    <p>Preview checks relationships and rolls back the import. Applying checks the snapshot again. Forums stay private unless you choose to restore access. If your email is in the backup, you’ll be asked how to handle it.</p></section>
    <?php endif;?>
    <section class="card pad"><h2><?=cxHtml('What transfers')?></h2>
    <p><?=cxHtml('Simple Machines Forum, MyBB, XenForo and phpBB support experimental core imports of members, groups, forums, topics and posts. Their private messages require separate migration. Simple Machines also supports optional board permissions and conversion of the default design. Review all other permissions manually.')?></p>
    <p><?=cxHtml('Invision 4 and 5 backups can also include private messages, downloads and other supported content. Review the migration guide before selecting a backup. Media files stay in their original storage.')?></p></section>
    <section class="card pad"><h2>Attachments and original files</h2>
    <p>Keep a matching files backup. Choose the original forum root above to find the media folders automatically. For other locations, configure each library separately in <a class="more" href="?p=storage">File storage</a>.</p>
    <p>For a private server transfer, the operator can preview <code>php console.php media-copy uploads DEST PROFILE</code>. Use a dedicated SFTP, FTPS or FTP account. Keep credentials outside this form.</p>
    <p>See <code>MEDIA-IMPORT.md</code> for each platform’s folder layout, gallery import and files needing manual review. Check private messages with a participant and an unrelated account before opening access.</p></section>
    </div><aside class="stack"><section class="card pad"><h2><?=cxHtml('Private inbox')?></h2>
    <p>To stage a file directly, create <code>import-inbox</code> inside the private <code>CX_DATA</code> folder, outside the web root. Limit write access to the server operator. Copy a trusted UTF-8 MySQL backup there and remove it after migration.</p>
    <p>Use <code>.sql</code>, <code>.sql.gz</code>, <code>.tar.gz</code> or <code>.tgz</code>. For archives with several databases, the preview requires exactly one matching forum.</p></section>
    <section class="card pad"><h2><?=cxHtml('Larger backups')?></h2><p>The command-line importer has no file size or record count cap. Browser transfers respect the private inbox budget, disk space and PHP limits per request.</p>
    <p>Run the worker to keep long previews and imports outside web server timeouts. Start it from the software directory using the same private data folder.</p>
    <p><code>php import-worker.php --watch</code></p>
    <p><?=ImportJobs::online()?'Worker connected.':'Worker offline. Start it before previewing or schedule a regular run with --once.'?></p>
    <p>After verifying the migration, remove the original backup from the private inbox.</p>
    <p><?=cxHtml('Choose one conversion command and a new private snapshot folder.')?></p>
    <p><code>php console.php other smf forum.sql.gz snapshot</code></p>
    <p>Replace <code>smf</code> with <code>mybb</code>, <code>xenforo</code> or <code>phpbb</code> as needed.</p>
    <h3>Optional password migration</h3>
    <p>For eligible members, the server operator can preview a second pass with the original SQL backup and a private list of reviewed source IDs. Choose <code>invision4</code>, <code>invision5</code>, <code>phpbb</code>, <code>smf</code>, <code>mybb</code> or <code>xenforo</code>.</p>
    <p><code>php console.php import-passwords smf forum.sql.gz approved.txt</code></p>
    <p>Only compatible modern hashes qualify during the first seven days. See <code>PASSWORD-IMPORT.md</code> for supported formats and verified activation options.</p>
    <h3>Invision Community</h3>
    <p><code>php console.php mysql 5 forum.sql snapshot</code></p>
    <p>Use 4 for Invision 4. Preview the snapshot with <code>php console.php import snapshot</code>. Add <code>--apply</code> only after reviewing the results.</p></section></aside></div>
    <?php
}
