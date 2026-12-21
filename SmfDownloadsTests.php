<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/SmfDownloads.php';

function smfDownloadsTests(string $dir): void {
    global $db;
    $old=$db??null;$oldData=getenv('CX_DATA');
    $temp=$dir.'/smf-downloads-'.bin2hex(random_bytes(8));
    $root=$temp.'/forum';
    ensure(mkdir($root.'/downloads/0',0700,true) && mkdir($temp.'/data',0700),'Downloads fixture not created.');
    putenv('CX_DATA='.$temp.'/data');
    try {
        $db=connect(true);
        $uid=add('users',['name'=>'Archivist','joined'=>50]);
        add('legacy',['kind'=>'members','source_id'=>'21','local_id'=>$uid,'original'=>'{}']);
        $package=$root.'/downloads/0/21_16_12_19_1_12_34';
        file_put_contents($package,'packet');
        $fixture=static function(): SmfDownloads {
            $import=new SmfDownloads;
            $cat=$import->reader('forum_down_cat','forum_');
            $file=$import->reader('forum_down_file','forum_');
            $comments=$import->reader('forum_down_comment','forum_');
            $ratings=$import->reader('forum_down_rating','forum_');
            foreach ([[5,4],[4,0],[6,7],[7,6],[8,44]] as [$id,$parent])
                $cat(['ID_CAT'=>$id,'ID_PARENT'=>$parent,'title'=>'Album &amp; art']);
            $common=['ID_CAT'=>5,'ID_MEMBER'=>21,'title'=>'Art &amp; notes','description'=>'Read<br>me',
                'date'=>110,'approved'=>1,'totaldownloads'=>7,'views'=>25,'type'=>0,
                'filename'=>'0/21_16_12_19_1_12_34','orginalfilename'=>'packet.zip','filesize'=>6];
            $file(['ID_FILE'=>1]+$common);
            $file(['id_file'=>2,'approved'=>0,'filename'=>'0/21_16_12_19_1_12_35']+$common);
            $file(['ID_FILE'=>3,'filename'=>'../config.ini']+$common);
            $file(['ID_FILE'=>4,'orginalfilename'=>'bad/name.zip']+$common);
            $file(['ID_FILE'=>5,'type'=>1,'fileurl'=>'https://example.invalid/archive']+$common);
            $file(['ID_FILE'=>6,'ID_CAT'=>8]+$common);
            $comments(['ID_COMMENT'=>31,'ID_FILE'=>1,'ID_MEMBER'=>21,'comment'=>'Nice &amp; clear','approved'=>1,'date'=>112]);
            $comments(['ID_COMMENT'=>32,'ID_FILE'=>1,'ID_MEMBER'=>22,'comment'=>'Held','approved'=>0,'date'=>113]);
            $ratings(['ID'=>31,'ID_FILE'=>1,'ID_MEMBER'=>21,'value'=>4]);
            $ratings(['ID'=>32,'ID_FILE'=>1,'value'=>0]);
            return $import;
        };
        $empty=new SmfDownloads;
        check(!$empty->reader('backup_forum_down_file','forum_') && !$empty->reader('forum_down_userquota','forum_'),
            'ignore unrelated backups and quota data');
        $empty->prepare(null);
        check(atomic(fn()=>$empty->save(true))['downloads']===0 && setting('smf_download_import')==='','absent module no-op');
        $dup=new SmfDownloads;
        $read=$dup->reader('x_down_file','x_');
        $read(['ID_FILE'=>5]);
        rejects(fn()=>$read(['id_file'=>5]),'Duplicate SMF');
        rejects(fn()=>$fixture()->prepare($root.'/../forum'),'without traversal');
        $reader=$fixture();
        $hash=$reader->prepare($root);
        check($hash===$fixture()->prepare($root) && $hash!==$fixture()->prepare(null),'deterministic asset preview');
        rejects(fn()=>$reader->save(true),'inside an import');
        $preview=atomic(fn()=>$reader->save(false),true);
        check(!value('SELECT COUNT(*) FROM downloads') && !value('SELECT COUNT(*) FROM feedback')
            && !value('SELECT COUNT(*) FROM collections') && setting('smf_download_import')==='','preview rolls back all records');
        check($preview===['categories'=>2,'downloads'=>4,'files'=>2,'matched'=>1,'unavailable'=>3,
            'comments'=>2,'ratings'=>1,'skipped'=>6,'alreadyImported'=>0],'projection rejects orphaned, invalid and remote records');
        $pending=$fixture();$pending->prepare(null);
        atomic(function() use($pending): void {
            $pending->save(false);
            check(value("SELECT COUNT(*) FROM media WHERE state='pending'")===2,'metadata import without files leaves references pending');
        },true);
        file_put_contents($package,'parcel');
        check($fixture()->prepare($root)!==$hash,'same-length file replacement invalidates preview');
        file_put_contents($package,'short');
        clearstatcache();
        $changed=$fixture();
        check($changed->prepare($root)!==$hash,'size change invalidates preview');
        atomic(function() use($changed): void {
            $changed->save(false);
            check(value("SELECT COUNT(*) FROM media WHERE state='size mismatch'")===1,'do not serve mismatched packages');
        },true);
        file_put_contents($package,'packet');clearstatcache();
        check(atomic(fn()=>$reader->save(true))===$preview,'apply counts match preview');
        check(count(collectionsFor(null))===0 && count(collectionsFor(['role'=>'admin']))===2
            && value('SELECT COUNT(*) FROM collections WHERE parent IS NOT NULL')===1,'parents and private defaults');
        check(value('SELECT COUNT(*) FROM downloads WHERE hidden=1')===1 && value('SELECT COUNT(*) FROM files')===2
            && value("SELECT COUNT(*) FROM media WHERE state='missing'")===1,'unapproved hidden and unavailable records withheld');
        check(value("SELECT COUNT(*) FROM downloads WHERE title='Art & notes' AND author=? AND views=25 AND hits=7",[$uid])===4,
            'mapped byline and original totals');
        check(value("SELECT COUNT(*) FROM feedback WHERE state='pending' AND source_state=1")===2 &&
            value("SELECT COUNT(*) FROM feedback WHERE state='hidden' AND author IS NULL")===1,'review required and missing authors never reassigned');
        check(value("SELECT COUNT(*) FROM feedback WHERE rating=4 AND anonymous=1 AND author IS NULL AND created=0")===1,
            'star votes do not acquire a fabricated date or byline');
        check(atomic(fn()=>$reader->save(true))['alreadyImported']===1 && value('SELECT COUNT(*) FROM downloads')===4
            && !rows('PRAGMA foreign_key_check'),'repeat import leaves local records alone');
        echo "SMF Downloads System categories, local packages, attribution, ratings and visibility passed.\n";
    } finally {
        $db=$old;
        putenv($oldData===false?'CX_DATA':'CX_DATA='.$oldData);
        clearTestDir($temp);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    smfDownloadsTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
