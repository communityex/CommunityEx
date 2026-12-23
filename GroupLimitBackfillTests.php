<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) require_once __DIR__.'/tests.php';
require_once __DIR__.'/GroupLimitBackfill.php';

function groupLimitBackfillTests(string $dir): void {
    global $db;
    $old=$db??null;
    $work=$dir.'/quota-backfill-'.bin2hex(random_bytes(8));
    ensure(mkdir($work,0700),'Cannot create disposable directory.');
    $env=[];
    foreach (['CX_DATA','CX_DB_DRIVER','CX_LOCAL_ONLY','CX_AUDIT_KEY'] as $key) $env[$key]=getenv($key);
    putenv('CX_DB_DRIVER=sqlite');
    putenv('CX_LOCAL_ONLY=1');
    putenv('CX_AUDIT_KEY');
    try {
        $cli=static function(array $args,int $expected=0): string {
            $process=proc_open([PHP_BINARY,__DIR__.'/console.php','group-limits-import',...$args],
                [1=>['pipe','w'],2=>['redirect',1]],$pipes,__DIR__,null,['bypass_shell'=>true]);
            check(is_resource($process),'start group limit backfill');
            $output=stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            check(proc_close($process)===$expected && !preg_match('/PHP (?:Warning|Notice|Deprecated|Fatal)/',$output),
                'backfill command status');
            return $output;
        };
        foreach ([['mysql-backup',5],['mysql-backup',4],['mybb',1],['phpbb',3],['smf',2],['xenforo',2]] as [$source,$version]) {
            $home=$work.'/'.$source.$version;
            ensure(mkdir($home,0700),'Cannot create test installation.');
            putenv('CX_DATA='.$home);
            $db=connect(true);
            add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
            add('teams',['name'=>'Existing local group']);
            $snapshot=$home.'/new snapshot';
            mkdir($snapshot,0700);
            $digest=hash('sha256','example-'.$source);
            $m=['format'=>1,'source'=>$source,'version'=>$version,'inputSha256'=>$digest,
                'prefix'=>$version===4?'':'src_','files'=>[]];
            $groups=[['id'=>47,'name'=>'Writing club'],['id'=>'12','name'=>'Guests']];
            foreach (['groups'=>$groups,'members'=>[],'forums'=>[['id'=>5,'name'=>'Lobby']],
                'topics'=>[['id'=>9,'forum'=>5,'title'=>'First topic','date'=>5]],
                'posts'=>[['id'=>4,'topic'=>9,'content'=>'Keep this','date'=>5]]] as $kind=>$rows) {
                $m['files'][$kind]=snapshotFile($snapshot,$kind,$rows);
            }
            $save=static fn(array $manifest)=>file_put_contents($snapshot.'/manifest.json',json_encode($manifest,JSON_THROW_ON_ERROR));
            $save($m);
            rejects(fn()=>GroupLimitBackfill::run($snapshot),'matching forum import');
            (new Migrator())->run($snapshot,false);
            // Recreate a pre-preservation import so the backfill still exercises
            // unequal source and destination IDs without changing a live site.
            check((int)value("SELECT local_id FROM legacy WHERE kind='groups' AND source_id='47'")===47 &&
                (int)value("SELECT local_id FROM legacy WHERE kind='groups' AND source_id='12'")===12,
                $source.' fresh import preserves sparse IDs');
            foreach ([47=>2,12=>3] as $oldId=>$newId) {
                query('UPDATE teams SET id=? WHERE id=?',[$newId,$oldId]);
                query("UPDATE legacy SET local_id=? WHERE kind='groups' AND source_id=?",[$newId,(string)$oldId]);
            }
            $history=rows('SELECT * FROM legacy ORDER BY kind,source_id');
            $imports=rows('SELECT * FROM imports');
            query('UPDATE posts SET body=? WHERE id=1',['Later edit']);
            add('group_limits',['team'=>2,'posts'=>1]);
            configure('group_quota_2','{"downloads_weekly":1,"download_min_posts":4}');
            $groups[0]+=['limits'=>['posts'=>5,'attachment_count'=>2,'downloads_weekly'=>9,'download_min_posts'=>2],
                'limitsReview'=>['rolling-window']];
            $groups[1]+=['limits'=>['posts'=>0,'downloads'=>0,'attachment_kib'=>42],'limitsReview'=>['binary-kib']];
            $replace=static function(array $rows) use($snapshot,$save,&$m) {
                unlink($snapshot.'/groups.jsonl');
                $m['files']['groups']=snapshotFile($snapshot,'groups',$rows);
                $save($m);
            };
            $replace(array_reverse($groups));
            $preview=GroupLimitBackfill::run($snapshot);
            check($preview['status']==='preview' && $preview['checkedGroups']===2 && $preview['changedGroups']===2 &&
                $preview['groupLimits']['groups']===2 && $preview['reviewByTeam'][2]===['rolling-window'] &&
                $preview['reviewByTeam'][3]===['binary-kib'] && !str_contains(json_encode($preview),'Writing club'),
                $source.' reports counts and local review IDs only');
            $unchanged=static fn()=>value('SELECT COUNT(*) FROM group_limits')===1 &&
                value('SELECT revision FROM group_limits WHERE team=2')===1 && !setting('group_attachment_2') && !setting('group_quota_3');
            check($unchanged(),$source.' preview rolled back');
            foreach ([['inputSha256'=>str_repeat('1',64)],['prefix'=>'different_'],['source'=>$source==='mybb'?'smf':'mybb',
                'version'=>$source==='mybb'?2:1]] as $wrong) {
                $save($wrong+$m);
                rejects(fn()=>GroupLimitBackfill::run($snapshot,true),isset($wrong['source'])?'matching forum import':'original SQL backup');
            }
            $save($m);
            if ($source==='mysql-backup') {
                query("DELETE FROM settings WHERE name='mysql_import_prefix'");
                rejects(fn()=>GroupLimitBackfill::run($snapshot,true),'saved backup identity');
                configure('mysql_import_prefix',$m['prefix']);
                query("DELETE FROM settings WHERE name='mysql_import_digest'");
                rejects(fn()=>GroupLimitBackfill::run($snapshot,true),'saved backup identity');
                configure('mysql_import_digest',$digest);
                add('import_password_sources',['source'=>$source,'digest'=>$digest,'prefix'=>$m['prefix']]);
                rejects(fn()=>GroupLimitBackfill::run($snapshot,true),'SQL backup identity');
                query('DELETE FROM import_password_sources');
            } else {
                query('DELETE FROM import_password_sources');
                rejects(fn()=>GroupLimitBackfill::run($snapshot,true),'SQL backup identity');
                add('import_password_sources',['source'=>$source,'digest'=>$digest,'prefix'=>$m['prefix']]);
                configure('mysql_import_digest',$digest);
                rejects(fn()=>GroupLimitBackfill::run($snapshot,true),'SQL backup identity');
                query("DELETE FROM settings WHERE name='mysql_import_digest'");
            }
            if ($version===5) {
                $save(['version'=>4]+$m);
                rejects(fn()=>GroupLimitBackfill::run($snapshot,true),'matching forum import');
                foreach ([['inputSha256'=>null],['source'=>'untrusted'],['files'=>['../bad'=>[]]+$m['files']]] as $bad) {
                    $save($bad+$m);
                    rejects(fn()=>GroupLimitBackfill::run($snapshot,true),'complete SQL snapshot');
                }
                foreach (['posts','groups'] as $kind) {
                    foreach (['rows'=>25,'sha256'=>str_repeat('0',64)] as $field=>$bad) {
                        $invalid=$m;
                        $invalid['files'][$kind][$field]=$bad;
                        $save($invalid);
                        rejects(fn()=>GroupLimitBackfill::run($snapshot,true),'checksum mismatch');
                    }
                }
                foreach ([
                    [[$groups[0]],'group count'],
                    [[$groups[0],$groups[0]],'Duplicate group ID'],
                    [[$groups[0],['id'=>13]+$groups[1]],'group mapping'],
                    [[$groups[0],['id'=>'012']+$groups[1]],'Invalid source group ID'],
                    [[$groups[0],['name'=>'Changed']+$groups[1]],'group mapping'],
                    [[$groups[0],['limits'=>['posts'=>-1]]+$groups[1]],'integer'],
                    [[$groups[0],['limitsReview'=>['private-data']]+$groups[1]],'review reason']
                ] as [$bad,$reason]) {
                    $replace($bad);
                    rejects(fn()=>GroupLimitBackfill::run($snapshot,true),$reason);
                }
                $replace($groups);
                query("UPDATE teams SET name='Local rename' WHERE id=2");
                rejects(fn()=>GroupLimitBackfill::run($snapshot,true),'group mapping');
                query("UPDATE teams SET name='Writing club' WHERE id=2");
                query("UPDATE legacy SET local_id=2 WHERE kind='groups' AND source_id='12'");
                rejects(fn()=>GroupLimitBackfill::run($snapshot,true),'group mapping');
                query("UPDATE legacy SET local_id=3 WHERE kind='groups' AND source_id='12'");
                query("CREATE TRIGGER fail_policy BEFORE INSERT ON settings WHEN NEW.name='group_quota_3'
                    BEGIN SELECT RAISE(ABORT,'forced rollback'); END");
                rejects(fn()=>GroupLimitBackfill::run($snapshot,true),'forced rollback');
                query('DROP TRIGGER fail_policy');
                foreach ([[],[$snapshot,'--unknown'],[$snapshot,'--apply','--apply']] as $args)
                    check(str_contains($cli($args,1),'Use group-limits-import'),'unknown CLI options rejected');
                $dry=$cli([$snapshot]);
                check(json_decode($dry,true)['status']==='preview' && !str_contains($dry,$digest),'CLI preview excludes source hash');
            }
            check($unchanged(),$source.' failures left the original limits unchanged');
            $applied=$version===5?json_decode($cli([$snapshot,'--apply']),true):GroupLimitBackfill::run($snapshot,true);
            check($applied===['status'=>'applied']+$preview,$source.' apply matches preview');
            check(value('SELECT posts FROM group_limits WHERE team=2')===1 &&
                value('SELECT posts FROM group_limits WHERE team=3')===0 &&
                decodePostLimits(setting('group_attachment_2'))['attachment_count']===2 &&
                decodeGroupQuotas(setting('group_quota_2'))===['downloads_weekly'=>1,'download_min_posts'=>4] &&
                decodeGroupQuotas(setting('group_quota_3'))['attachment_kib']===42 &&
                !value('SELECT 1 FROM group_limits WHERE team=1'),$source.' stricter settings preserved, original IDs correctly mapped');
            check(GroupLimitBackfill::run($snapshot,true)['changedGroups']===0 &&
                value('SELECT revision FROM group_limits WHERE team=2')===2,$source.' idempotent apply');
            check(rows('SELECT * FROM legacy ORDER BY kind,source_id')===$history && rows('SELECT * FROM imports')===$imports &&
                value('SELECT body FROM posts WHERE id=1')==='Later edit',$source.' original archive and later member edits preserved');
            verifyDatabase();
            $db=null;
        }
    } finally {
        $db=$old;
        foreach ($env as $key=>$value) putenv($value===false?$key:$key.'='.$value);
        clearTestDir($work);
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    groupLimitBackfillTests(sys_get_temp_dir());
    echo "PASS $checks quota backfill checks.\n";
}
