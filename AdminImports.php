<?php
declare(strict_types=1);

/**
 * Only the server operator can supply a backup. The web form selects a name from
 * one private inbox and can never pass a path, DSN or URL to a converter.
 */
final class AdminImport {
    public const PLATFORMS=[
        'smf'=>'Simple Machines Forum 2', 'mybb'=>'MyBB 1.8', 'xenforo'=>'XenForo 2',
        'phpbb'=>'phpBB 3', 'invision4'=>'Invision Community 4', 'invision5'=>'Invision Community 5'
    ];
    private const PREFIX=['smf'=>'smf_','mybb'=>'mybb_','xenforo'=>'xf_','phpbb'=>'phpbb_','invision4'=>'','invision5'=>''];
    private const MISSING='Choose an available SQL or gzip backup in the private import inbox.';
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
        if (!preg_match('/^[a-z0-9][a-z0-9 _.-]{0,90}\.sql(?:\.gz)?$/iD',$name)) return null;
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
    private static function validateGzip(?InflateContext &$stream,string $bytes): void {
        while ($bytes!=='') {
            $stream??=inflate_init(ZLIB_ENCODING_GZIP);
            $before=inflate_get_read_len($stream);
            $text=@inflate_add($stream,$bytes,ZLIB_SYNC_FLUSH);
            $consumed=inflate_get_read_len($stream)-$before;
            ensure(is_string($text) && !str_contains($text,"\0") && $consumed>0,self::FORMAT);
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
                $gzip=str_ends_with(strtolower($name),'.gz');
                $stream=null;
                $digest=hash_init('sha256');
                $size=0;
                while (!feof($handle)) {
                    // Bound expansion per inflate call even for very repetitive backups.
                    $chunk=fread($handle,$gzip?8192:131072);
                    ensure(is_string($chunk) && ($chunk!=='' || feof($handle)),self::CHANGED);
                    if ($chunk==='') break;
                    if (!$size) ensure($gzip===str_starts_with($chunk,"\x1f\x8b"),self::FORMAT);
                    if ($gzip) self::validateGzip($stream,$chunk);
                    else ensure(!str_contains($chunk,"\0"),self::FORMAT);
                    $size+=strlen($chunk);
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

    public static function run(string $action): string {
        $uid=self::administrator();
        ensure(($_SERVER['REQUEST_METHOD']??'')==='POST' && isset($_SESSION['csrf']) && is_string($_POST['csrf']??null)
            && hash_equals($_SESSION['csrf'],$_POST['csrf']),'Form expired. Reload and try again.',403);
        ensure(in_array($action,['import-preview','import-apply'],true),'Unknown import operation.');
        throttle('forum-import:'.$uid,12,600);
        ensure(self::ready(),'Use an empty installation with only the original administrator and registration closed.',409);
        $apply=$action==='import-apply';
        $state=self::preview();
        unset($_SESSION['forum_import']);
        if ($apply) {
            ensure($state && hash_equals($state['ticket'],field('ticket',64,false)) && hash_equals($state['digest'],field('digest',64,false)),
                'This preview expired or was replaced. Run a new preview.',409);
            ensure(($_POST['confirm']??null)==='on','Confirm the private import after reviewing the preview.');
            // The browser cannot substitute the source or change converter options.
            $platform=$state['platform'];
            $name=$state['name'];
            $prefix=$state['prefix'];
        } else {
            $platform=field('platform',20);
            ensure(isset(self::PLATFORMS[$platform]),'Choose a supported forum platform.');
            $name=field('backup',100);
            $prefix=field('prefix',64,false);
            ensure(preg_match('/^[A-Za-z0-9_]*$/D',$prefix),'Use letters, digits and underscores for the table prefix.');
            if ($prefix==='') $prefix=isset($_POST['unprefixed'])?'':self::PREFIX[$platform];
        }
        ensure(self::inbox()!==null,self::MISSING);
        $work=realpath(dataDir()).DIRECTORY_SEPARATOR.'.import-'.bin2hex(random_bytes(16));
        ensure(@mkdir($work,0700),'Cannot create private import workspace.');
        register_shutdown_function(static fn()=>self::cleanup($work));
        try {
            $source=self::copySource($name,$work.'/copy.sql');
            if ($apply) ensure(hash_equals($state['source'],$source),self::CHANGED,409);
            $snapshot=$work.'/snapshot';
            require_once __DIR__.'/Import.php';
            require_once __DIR__.'/Capture.php';
            require_once __DIR__.'/Backup.php';
            require_once __DIR__.'/OtherForums.php';
            // Progress output and parser diagnostics are CLI-only. Never print
            // paths, source data or raw exception messages into an admin page.
            ob_start();
            try {
                if (str_starts_with($platform,'invision')) {
                    $inventory=(new Backup())->convert(substr($platform,-1),$work.'/copy.sql',$snapshot,$prefix);
                    $review=$inventory['review']??[];
                } else {
                    $inventory=(new OtherForums($platform,$prefix))->convert($work.'/copy.sql',$snapshot);
                    $review=$inventory['skipped']??[];
                }
                $manifest=file_get_contents($snapshot.'/manifest.json');
                $files=json_decode($manifest,true,32,JSON_THROW_ON_ERROR)['files'];
            } catch (Throwable) {
                throw new Problem(self::FAILED,422);
            } finally {ob_end_clean();}
            $digest=hash('sha256',$manifest);
            if ($apply) ensure(hash_equals($state['digest'],$digest),self::CHANGED,409);
            ensure(!empty($files['forums']['rows']),'The backup has no discussion forums.');

            // The second authorization and emptiness checks share the write lock
            // with the import. A concurrent setup action cannot be overwritten.
            $guard=static function(string $actual) use($uid,$digest,$apply,$platform): void {
                ensure(self::administrator()===$uid && self::ready() && hash_equals($digest,$actual),self::CHANGED,409);
                if ($apply) audit($uid,'Imported '.self::PLATFORMS[$platform].' · '.substr($digest,0,16));
            };
            try {
                $result=(new Migrator())->run($snapshot,!$apply,$guard);
            } catch (Throwable $error) {
                if ($error instanceof Problem && in_array($error->getCode(),[403,409],true)) throw $error;
                throw new Problem(self::FAILED,422);
            }
            if ($apply) {
                $_SESSION['notice']='Import complete. Review permissions and file links before opening the site.';
                return '?p=migration';
            }
            $_SESSION['forum_import']=compact('uid','platform','name','prefix','source','digest')+[
                'version'=>$_SESSION['version'],'ticket'=>bin2hex(random_bytes(24)),'expires'=>time()+900,
                'rows'=>$result['rows'],'review'=>array_filter($review+$result['review']),
                'groupLimits'=>$result['groupLimits']
            ];
            return '?p=imports#review';
        } finally {self::cleanup($work);}
    }
}

function adminImportAction(string $action): string {
    return AdminImport::run($action);
}

function adminImportsPage(): void {
    AdminImport::administrator();
    titleBar(cxText('Import forums'),'<a class="btn soft" href="?p=admin">'.cxHtml('Administration').'</a>');
    $ready=AdminImport::ready();
    $files=$ready?AdminImport::choices():[];
    $state=$ready?AdminImport::preview():null;
    ?>
    <div class="columns admin"><div class="stack">
    <?php if ($state): ?>
    <section class="card pad" id="review"><h2><?=cxHtml('Review your preview')?></h2>
    <p><?=esc(AdminImport::PLATFORMS[$state['platform']])?> · <?=esc($state['name'])?> · <?=$state['prefix']!==''?cxHtml('Prefix {name}',['name'=>$state['prefix']]):cxHtml('No prefix')?></p>
    <p><?=cxHtml('Validation passed. No records were saved. This preview expires at {time} UTC.',['time'=>gmdate('H:i',$state['expires'])])?></p>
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
    <button class="primary"><?=cxHtml('Apply private import')?></button></form></section>
    <?php endif;?>
    <section class="card pad"><h2><?=cxHtml($state?'Start another preview':'Choose your backup')?></h2>
    <?php if (!$ready):?>
    <p><?=cxHtml('Imports need an empty installation with registration closed and only its original administrator. Existing communities cannot be merged or overwritten.')?></p>
    <?php if (value('SELECT 1 FROM imports LIMIT 1')): ?><a class="more" href="?p=migration"><?=cxHtml('Review imported content')?></a><?php endif;?>
    <?php elseif (!$files):?>
    <p><?=cxHtml('No eligible backups found. Ask the server operator to put a .sql or .sql.gz backup in the private inbox.')?></p>
    <?php else:?>
    <?=form('import-preview')?>
    <label><?=cxHtml('Source platform')?><select name="platform" required><?=options([''=>cxText('Select a platform')]+AdminImport::PLATFORMS,$state['platform']??'')?></select></label>
    <label><?=cxHtml('Backup file')?><select name="backup" required><?=options([''=>cxText('Select a backup')]+$files,$state['name']??'')?></select></label>
    <?=input('prefix','Custom table prefix',$state['prefix']??'','text',64,false)?>
    <small><?=cxHtml('Leave blank for the default prefix. Invision uses no prefix by default.')?></small>
    <?=box('unprefixed','Use no prefix when blank',isset($state) && $state['prefix']==='')?>
    <button class="primary"><?=cxHtml('Run preview')?></button></form>
    <?php endif;?>
    <p><?=cxHtml('A preview checks relationships and rolls back all imported records. Applying rebuilds the snapshot and checks both hashes. Forums start private and imported accounts have no passwords.')?></p></section>
    <section class="card pad"><h2><?=cxHtml('What transfers')?></h2>
    <p><?=cxHtml('Simple Machines Forum, MyBB, XenForo and phpBB support experimental core imports of members, groups, forums, topics and posts. Their private messages, themes and permissions require separate migration.')?></p>
    <p><?=cxHtml('Invision 4 and 5 backups can also include private messages, downloads and other supported content. Review the migration guide before selecting a backup. Media files stay in their original storage.')?></p></section>
    <section class="card pad"><h2>Attachments and original files</h2>
    <p>Keep the matching uploads backup. SQL supplies the links. Copy each original folder tree separately or mount it read-only, then choose its library in <a class="more" href="?p=storage">File storage</a>.</p>
    <p>For a private server transfer, the operator can preview <code>php console.php media-copy uploads DEST PROFILE</code>. Use a dedicated SFTP, FTPS or FTP account. Keep credentials outside this form.</p>
    <p>See <code>MEDIA-IMPORT.md</code> for each platform’s folder layout, gallery import and files needing manual review. Check private messages with a participant and an unrelated account before opening access.</p></section>
    </div><aside class="stack"><section class="card pad"><h2><?=cxHtml('Private inbox')?></h2>
    <p>Create <code>import-inbox</code> inside the private <code>CX_DATA</code> folder, outside the web root. Limit write access to the server operator. Copy a trusted UTF-8 MySQL backup there and remove it after migration.</p>
    <p>Use plain SQL such as <code>forum.sql</code> or gzip such as <code>forum.sql.gz</code>. All six importers process the entire backup for their supported content.</p></section>
    <section class="card pad"><h2><?=cxHtml('Larger backups')?></h2><p><?=cxHtml('CommunityEx sets no file size or record count cap. Available disk space, PHP memory and server timeouts still apply. Use the server console for large imports or detailed diagnostics.')?></p>
    <p><?=cxHtml('Choose one conversion command and a new private snapshot folder.')?></p>
    <p><code>php console.php other smf forum.sql.gz snapshot</code></p>
    <p>Replace <code>smf</code> with <code>mybb</code>, <code>xenforo</code> or <code>phpbb</code> as needed.</p>
    <h3>Optional password migration</h3>
    <p>For eligible members of these four platforms, the server operator can preview a second pass with the original backup and a private list of reviewed source IDs.</p>
    <p><code>php console.php import-passwords smf forum.sql.gz approved.txt</code></p>
    <p>Only compatible modern hashes qualify during the first seven days. See <code>PASSWORD-IMPORT.md</code> for supported formats and verified activation options.</p>
    <h3>Invision Community</h3>
    <p><code>php console.php mysql 5 forum.sql snapshot</code></p>
    <p>Use 4 for Invision 4. Preview the snapshot with <code>php console.php import snapshot</code>. Add <code>--apply</code> only after reviewing the results.</p></section></aside></div>
    <?php
}
