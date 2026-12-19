<?php
declare(strict_types=1);

/**
 * A pending listing remains inaccessible like a draft. Keep the deferred
 * notification flags together so repeated edits publish just one revision.
 */
final class DownloadApprovals {
    private const STALE='This submission or its audience changed. Reload the approval queue.';
    private const INVALID='A download file is missing or has changed. Check the listing before approval.';
    private static ?array $prepared=null;

    private static function state(int $id): array {
        $raw=setting('download_review_'.$id);
        if ($raw==='') return [];
        $data=json_decode($raw,true);
        ensure(is_array($data) && isset($data['nonce'],$data['member'],$data['version'],$data['details'],$data['package']),
            'Invalid review record. Check the download before publishing.',409);
        return $data;
    }

    public static function required(?array $row): bool {
        // An unresolved review cannot be bypassed by resaving or changing a setting.
        return setting('review_downloads','0')==='1' || ($row['hidden']??0)===2
            || (isset($row['id']) && self::state($row['id']));
    }

    private static function hold(int $id,int $member,bool $version,bool $details,bool $package): void {
        $old=self::state($id);
        configure('download_review_'.$id,json_encode([
            'nonce'=>bin2hex(random_bytes(16)), 'member'=>$old['member']??$member,
            'version'=>$version || !empty($old['version']), 'details'=>$details || !empty($old['details']),
            'package'=>$package || !empty($old['package'])
        ],JSON_THROW_ON_ERROR));
    }

    // Called by the member upload handler after all data is stored, before commit.
    public static function pending(int $id,int $uid,bool $version=true,bool $details=true,bool $package=true): void {
        global $db;
        ensure($db->inTransaction() && $uid>0 && value('SELECT 1 FROM downloads WHERE id=? AND author=? AND hidden=2 AND paid=0',[$id,$uid]),
            'Invalid pending download.',409);
        self::hold($id,$uid,$version,$details,$package);
        audit($uid,"Submitted download #$id for approval");
    }

    public static function saved(int $id,int $uid,int $hidden,?array $before,bool $package): void {
        $after=downloadCurrent('downloads',$id);
        $version=!$before || (string)$before['version']!==(string)$after['version'];
        $details=!$before || $before['title']!==$after['title'] || $before['description']!==$after['description']
            || $before['collection']!==$after['collection'];
        if ($hidden===2 || ($hidden && $before && self::required($before))) {
            self::hold($id,0,$version,$details,$package);
            if ($hidden===2) audit($uid,"Submitted download #$id for approval");
        } elseif ($before) recordDownloadEdit($id,$version,$details,$package);
    }

    private static function files(int $id): array {
        if (function_exists('previewListingEligible')) return [];
        return rows('SELECT f.id,f.name,f.digest,f.bytes,m.root,m.relative_path,m.expected,m.state,m.sha256,o.bytes AS object_bytes
            FROM files f LEFT JOIN media m ON m.file=f.id LEFT JOIN objects o ON o.digest=f.digest
            WHERE f.download=? ORDER BY f.id',[$id]);
    }

    private static function revision(array $row,array $categories,array $rules,array $files): string {
        return hash_hmac('sha256',json_encode($files,JSON_THROW_ON_ERROR),downloadEditKey($row,$categories,$rules));
    }

    private static function item(int $id): array {
        ensure(!$_FILES && !array_intersect(['relative_path','path','url','external_url','external_bytes','destination','file','package','paid','visibility'],array_keys($_POST)),
            'Only an approval decision can be submitted.',403);
        $row=downloadCurrent('downloads',$id);
        ensure($row['hidden']===2,self::STALE,409);
        $categories=array_column(rows('SELECT * FROM collections'),null,'id');
        $files=self::files($id);
        $revision=self::revision($row,$categories,downloadGroupRules(),$files);
        ensure(hash_equals($revision,field('revision',64,false)),self::STALE,409);
        return [$row,$categories,$files,$revision];
    }

    private static function checkObject(array $file): void {
        $seq=$bytes=0;
        $hash=hash_init('sha256');
        foreach (query('SELECT seq,content FROM chunks WHERE digest=? ORDER BY seq',[$file['digest']]) as $chunk) {
            ensure($chunk['seq']===$seq++,self::INVALID,409);
            hash_update($hash,$chunk['content']);
            $bytes+=strlen($chunk['content']);
        }
        ensure($bytes===$file['bytes'] && hash_equals($file['digest'],hash_final($hash)),self::INVALID,409);
    }

    private static function validate(array $item,bool $verify): array {
        [$row,$categories,$files,$revision]=$item;
        $id=$row['id'];
        $state=self::state($id);
        ensure($state && !$row['paid'] && isset($categories[$row['collection']]),self::STALE,409);
        downloadCategoryRank($categories,$row['collection']);
        if (function_exists('previewListingEligible')) {
            // The hosted catalogue can include information-only listings. It
            // has its own eligibility and delivery rules, and no package editor.
            ensure(!$state['member'] && previewListingEligible($row),'This preview entry is restricted.',403);
            return [$id,$revision];
        }
        if ($state['member']) {
            $user=one('SELECT id,role FROM users WHERE id=? AND blocked=0',[$state['member']]);
            ensure($user && $user['id']===$row['author'] && isset(collectionsFor($user)[$row['collection']]),
                'The submitter no longer has access to this category.',403);
        }
        $packages=[];
        if (ExternalPackages::raw($id)!=='') {
            $external=ExternalPackages::read($id);
            ensure($external,'Review the external package before approving.',409);
            $packages[]=$external;
        }
        foreach ($files as $file) {
            if ($file['root']==='screenshots') continue;
            ensure($file['bytes']>0,self::INVALID,409);
            if ($file['digest']) {
                ensure(!$file['root'] && $file['object_bytes']===$file['bytes'],self::INVALID,409);
                if ($state['member']) {
                    $ext=strtolower(pathinfo($file['name'],PATHINFO_EXTENSION));
                    ensure($file['bytes']<=NATIVE_LIMIT && isset(postFileTypes(postFormats())[$ext]),
                        'This upload type or size is no longer permitted.',409);
                }
                if ($verify) self::checkObject($file);
                $packages[]=$file['digest'];
            } else {
                ensure($file['root']==='downloads',self::INVALID,409);
                $packages[]=ManagedPackage::reviewIdentity($file,$verify);
            }
        }
        ensure($packages,self::INVALID,409);
        return [$id,$revision,$packages];
    }

    // Hash linked files and uploaded data without locking the site for writes.
    public static function prepare(int $id): void {
        self::$prepared=null;
        memberAdminActor();
        self::$prepared=self::validate(self::item($id),true);
    }

    public static function decide(int $id,bool $approve): string {
        global $db;
        $uid=memberAdminActor();
        ensure($db->inTransaction(),'Missing review transaction.',500);
        $item=self::item($id);
        $proof=self::$prepared;
        self::$prepared=null;
        if ($approve) ensure($proof && $proof===self::validate($item,false),self::STALE,409);
        ensure(query('UPDATE downloads SET hidden=?,updated=? WHERE id=? AND hidden=2',[$approve?0:1,time(),$id])->rowCount()===1,self::STALE,409);
        if ($approve) {
            $state=self::state($id);
            recordDownloadEdit($id,$state['version'],$state['details'],$state['package']);
            query('DELETE FROM settings WHERE name=?',['download_review_'.$id]);
        }
        audit($uid,($approve?'Approved':'Declined')." download #$id");
        $_SESSION['notice']=$approve?'Download published.':'Download declined and saved as a hidden draft.';
        return '?p=approvals#pending-downloads';
    }

    public static function render(): void {
        memberAdminActor();
        $count=(int)value('SELECT COUNT(*) FROM downloads WHERE hidden=2');
        $page=max(1,min((int)param('download_page','1'),(int)ceil($count/20)));
        $offset=($page-1)*20;
        echo '<section class="card pad stack" id="pending-downloads"><h2>'.cxHtml('Downloads awaiting approval').' ('.$count.')</h2>';
        if (!$count) {echo '<p class="muted">'.cxHtml('No downloads are waiting.').'</p></section>';return;}
        $categories=array_column(rows('SELECT * FROM collections'),null,'id');
        $rules=downloadGroupRules();
        foreach (rows("SELECT * FROM downloads WHERE hidden=2 ORDER BY updated,id LIMIT 20 OFFSET $offset") as $row) {
            $id=$row['id'];
            $files=self::files($id);
            $revision=self::revision($row,$categories,$rules,$files);
            $collection=(int)$row['collection'];
            try {$audience=downloadAudienceLabel($categories,$rules,$collection);}
            catch (Problem) {$audience='Invalid category';}
            echo '<article class="stack"><h3>'.esc($row['title']).' '.esc((string)$row['version']).'</h3>'.
                '<p class="muted">'.esc($categories[$collection]['name']??'Unknown category').' · '.cxHtml($audience).' · #'.$id.'</p>'.
                '<p>'.esc(mb_strimwidth((string)$row['description'],0,400,'…')).'</p>';
            if ($external=ExternalPackages::read($id)) echo '<p>'.cxHtml('External download').' · '.esc($external['host']).
                ' · '.cxHtml('Inspect the URL and size before approval.').'</p>';
            echo '<div class="tools"><a class="btn soft" href="?p=admin-downloads&amp;id='.$id.'">'.cxHtml('Inspect listing and files').'</a>';
            foreach (['approve-download'=>'Approve','decline-download'=>'Decline'] as $action=>$label)
                echo form($action,$id,'inline').'<input type="hidden" name="revision" value="'.$revision.'"><button class="'.
                    ($action==='approve-download'?'primary':'soft').'">'.cxHtml($label).'</button></form>';
            echo '</div></article>';
        }
        foreach ([-1=>'Previous',1=>'Next'] as $step=>$label) {
            $next=$page+$step;
            if ($next>=1 && ($next-1)*20<$count) echo '<a href="?p=approvals&amp;download_page='.$next.'#pending-downloads">'.cxHtml($label).'</a>';
        }
        echo '</section>';
    }
}
