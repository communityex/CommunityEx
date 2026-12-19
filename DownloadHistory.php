<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/OfflineSource.php';

/** Keep the account link only for an explicit full-history transfer. Source
 * names, IP addresses and browser details are not part of this projection. */
final class DownloadReaders {
    private PDO $stage;
    private PDOStatement $save;
    private bool $available=false;

    public function __construct() {
        $this->stage=new PDO('sqlite:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $this->stage->exec('PRAGMA trusted_schema=OFF; CREATE TABLE receipts(file INTEGER,member INTEGER,stamp INTEGER)');
        $this->stage->beginTransaction();
        $this->save=$this->stage->prepare('INSERT INTO receipts VALUES(?,?,?)');
    }
    public function record(int $file,mixed $member,int $time): void {
        if ($member===null) return;
        $this->available=true;
        if (is_string($member) && ctype_digit($member) && (string)(int)$member===$member && (int)$member>0)
            $this->save->execute([$file,(int)$member,$time]);
    }
    public function apply(): int {
        global $db;
        if (!$this->available) return 0;
        ensure($db->inTransaction() && setting('download_reader_history')==='' && PHP_SAPI==='cli',
            'Download membership history already imported or unavailable.',409);
        $this->stage->commit();
        $maps=[];
        foreach (['members'=>'users','downloads'=>'downloads'] as $kind=>$table) {
            $maps[$kind]=[];
            $links=query("SELECT MIN(l.source_id) original_id,l.local_id FROM legacy l JOIN $table t ON t.id=l.local_id
                WHERE l.kind=? GROUP BY l.local_id HAVING COUNT(*)=1",[$kind]);
            foreach ($links as $link) $maps[$kind][$link['original_id']]=(int)$link['local_id'];
        }
        $total=0;$batch=[];
        $flush=static function()use(&$batch,&$total) {
            if (!$batch) return;
            $n=intdiv(count($batch),3);
            query('INSERT INTO download_receipts(listing,reader_id,recorded,handoff) VALUES '.
                implode(',',array_fill(0,$n,'(?,?,?,0)')),$batch);
            $total+=$n;$batch=[];
        };
        foreach ($this->stage->query('SELECT file,member,stamp FROM receipts',PDO::FETCH_NUM) as [$file,$member,$time]) {
            if (!isset($maps['downloads'][$file],$maps['members'][$member])) continue;
            array_push($batch,$maps['downloads'][$file],$maps['members'][$member],$time);
            if (count($batch)>=900) $flush();
        }
        $flush();
        configure('download_reader_history','all');
        return $total;
    }
}

/** Roll download log entries up before they reach the destination. The
 * scratch database holds file numbers, UTC day numbers and counts only. */
function importDownloadHistory(int $version,string $file,string $prefix='',bool $apply=false,bool $includeReaders=false): array {
    global $db;
    ensure(in_array($version,[4,5],true) && preg_match('/^[A-Za-z0-9_]{0,64}$/D',$prefix),
        'Use version 4 or 5 and a valid table prefix.');
    $stage=new PDO('sqlite:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $stage->exec('PRAGMA trusted_schema=OFF; PRAGMA temp_store=FILE; PRAGMA cache_size=-16384;
        CREATE TABLE daily(source INTEGER NOT NULL,day INTEGER NOT NULL,hits INTEGER NOT NULL,
            PRIMARY KEY(source,day)) WITHOUT ROWID');
    $count=$stage->prepare('INSERT INTO daily VALUES(?,?,1) ON CONFLICT(source,day) DO UPDATE SET hits=hits+1');
    $stats=['source_rows'=>0,'invalid_rows'=>0,'future_rows'=>0,'unmapped_hits'=>0,'mapped_downloads'=>0,
        'daily_totals'=>0,'mapped_hits'=>0,'hits_to_add'=>0];
    $found=false;
    $readers=$includeReaders?new DownloadReaders():null;
    $now=time();
    $stage->beginTransaction();
    OfflineSource::read($file,static function(string $path) use($prefix,$version,$count,$now,&$stats,&$found,$readers): void {
        (new DumpReader())->read($path,static function(string $table,array $fields) use($prefix,$version,$count,$now,&$stats,&$found,$readers) {
            if ($table===$prefix.'core_applications') {
                return static function(array $row) use($version): void {
                    if (in_array($row['app_directory']??'',['core','forums','downloads'],true) &&
                        preg_match('/^([0-9]+)\./D',$row['app_version']??'',$match))
                        ensure((int)$match[1]===$version,'The selected Invision version does not match this backup.');
                };
            }
            if ($table!==$prefix.'downloads_downloads') return null;
            ensure(!array_diff(['dfid','dtime'],$fields),'The download log must include dfid and dtime.');
            $found=true;
            return static function(array $row) use($count,$now,&$stats,$readers): void {
                $stats['source_rows']++;
                $id=$row['dfid']??'';
                $time=$row['dtime']??'';
                if (!preg_match('/^[1-9][0-9]{0,18}$/D',$id) || (string)(int)$id!==$id ||
                    !preg_match('/^[1-9][0-9]{0,18}$/D',$time) || (string)(int)$time!==$time) {
                    $stats['invalid_rows']++;
                    return;
                }
                if ((int)$time>$now) {$stats['future_rows']++;return;}
                $count->execute([(int)$id,intdiv((int)$time,86400)]);
                $readers?->record((int)$id,$row['dmid']??null,(int)$time);
            };
        });
    });
    ensure($found,'No download log found. Check the table prefix and backup.');
    $stage->commit();

    // Resolve only unambiguous source mappings under the destination write
    // lock. Do not substitute local numbers for missing or deleted records.
    return importModule(static function() use($db,$stage,$stats,$apply,$version,$readers) {
        ensure(!value('SELECT 1 FROM imports WHERE version<>? LIMIT 1',[$version]),
            'The selected version differs from the installed forum import.');
        $prior=setting('download_history_import');
        $fingerprint=hash_init('sha256');
        hash_update($fingerprint,"CommunityEx/download-history/v1/$version\n");
        $lookup=$db->prepare("SELECT d.id FROM legacy l JOIN downloads d ON d.id=l.local_id
            WHERE l.kind='downloads' AND l.source_id=? AND d.id>0 AND NOT EXISTS
            (SELECT 1 FROM legacy x WHERE x.kind='downloads' AND x.local_id=l.local_id AND x.source_id<>l.source_id)");
        $mysql=isMysql($db);
        $sql='INSERT INTO download_daily(download,day,hits) VALUES(?,?,?)
            ON CONFLICT(download,day) DO UPDATE SET hits=download_daily.hits+excluded.hits';
        $save=$db->prepare($sql.($mysql?'':" WHERE typeof(download_daily.hits)='integer' AND download_daily.hits>=0
              AND download_daily.hits<=9223372036854775807-excluded.hits"));
        // InnoDB enforces the integer column type and positive count check.
        // Check headroom under the same lock and retain the rollback message.
        $existing=$mysql?$db->prepare('SELECT hits FROM download_daily WHERE download=? AND day=? FOR UPDATE'):null;
        $invalid='An existing daily count is invalid or too large. No history was imported.';
        $last=$local=0;
        foreach ($stage->query('SELECT source,day,hits FROM daily ORDER BY source,day') as $row) {
            $source=$row['source'];
            if ($last!==$source) {
                $lookup->execute([(string)$source]);
                $local=(int)$lookup->fetchColumn();
                $lookup->closeCursor();
                $last=$source;
                if ($local) $stats['mapped_downloads']++;
            }
            $hits=$row['hits'];
            $day=$row['day'];
            hash_update($fingerprint,"$source,$local,$day,$hits\n");
            if (!$local) {$stats['unmapped_hits']+=$hits;continue;}
            $stats['daily_totals']++;
            $stats['mapped_hits']+=$hits;
            if ($prior!=='') continue;
            if ($existing) {
                $existing->execute([$local,$day]);
                $before=$existing->fetchColumn();
                $existing->closeCursor();
                ensure($before===false || ($before>=0 && $before<=PHP_INT_MAX-$hits),$invalid);
            }
            $save->execute([$local,$day,$hits]);
            ensure($save->rowCount()===1 || ($mysql && $save->rowCount()===2),$invalid);
            $stats['hits_to_add']+=$hits;
        }
        // A single historical baseline is additive to native activity. A
        // recompressed copy or reordered dump produces the same fingerprint.
        $digest=hash_final($fingerprint);
        if ($prior!=='') {
            ensure(hash_equals($prior,$digest),'Different download history or mappings have already been imported. Review the original baseline.');
            return ['status'=>'already imported']+$stats;
        }
        if ($apply && $stats['hits_to_add']) {
            if ($readers) $stats['member_receipts']=$readers->apply();
            configure('download_history_import',$digest);
            $audit=add('audit',['actor'=>null,'event'=>'Imported '.$stats['mapped_hits'].' historical downloads into '.
                $stats['daily_totals'].' daily totals for '.$stats['mapped_downloads'].' listings','created'=>time()]);
            Assurance::event('admin-record',0,$audit,'ok',Assurance::recordDigest('audit',$audit));
        }
        return ['status'=>$apply?($stats['hits_to_add']?'applied':'nothing mapped'):'preview']+$stats;
    },!$apply);
}

function downloadHistoryCommand(array $args): array {
    $apply=end($args)==='--apply';
    if ($apply) array_pop($args);
    ensure(in_array(count($args),[2,3],true) && in_array($args[0],['4','5'],true),
        'Use download-history 4|5 FILE [PREFIX] [--apply].');
    return importDownloadHistory((int)$args[0],$args[1],$args[2]??'',$apply);
}
