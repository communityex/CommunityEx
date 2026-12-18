<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/DownloadHistory.php';

function downloadHistoryTests(string $dir): void {
    global $db;
    $previous=$db??null;
    $root=$dir.'/history-'.bin2hex(random_bytes(10));
    ensure(mkdir($root,0700),'Cannot create the download history fixture.');
    $env=[];
    foreach (['CX_DATA'=>$root,'CX_SECURITY_PROFILE'=>'standard','CX_AUDIT_KEY'=>null] as $key=>$val) {
        $env[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        $db=connect(true);
        add('collections',['name'=>'Test']);
        foreach ([71,82,93] as $hits) {
            add('downloads',['collection'=>1,'title'=>'Example','description'=>'','created'=>1,'updated'=>1,'hits'=>$hits]);
        }
        foreach ([900=>2,901=>1,902=>3,903=>3,904=>77] as $source=>$local) {
            add('legacy',['kind'=>'downloads','source_id'=>$source,'local_id'=>$local,'original'=>'{}']);
        }
        add('legacy',['kind'=>'members','source_id'=>1,'local_id'=>2,'original'=>'{}']);
        query('INSERT INTO download_daily VALUES(2,1,5),(3,2,17)');
        $snapshot=static fn()=>rows('SELECT * FROM download_daily ORDER BY download,day');
        $before=$snapshot();
        $file=$root.'/fixture.sql';
        $gzip=$file.'.gz';
        $sql=str_replace('~',chr(96),<<<'SQL'
INSERT INTO cx_core_applications (app_directory,app_version) VALUES ('downloads','4.7.1');
INSERT INTO downloads_downloads (dfid,dtime) VALUES (900,86400);
CREATE TABLE ~cx_downloads_downloads~ (~did~ int,~dfid~ int,~dtime~ int,~other~ blob);
INSERT INTO ~cx_downloads_downloads~ VALUES (1,900,86399,'private-synthetic'),(2,900,86400,0xff),
 (3,900,86400,'another'),(4,900,86401,NULL),(5,901,172800,'marker');
INSERT INTO cx_downloads_downloads (dtime,dfid) VALUES (1,1),(2,902),(3,903),(4,904),(5,999),
 (0,900),(-4,900),(1,0),(NULL,900),(1,NULL),('12x',900),(2,'9.00'),(3,9223372036854775808),
 (4102444800,901);
SQL);
        file_put_contents($file,$sql);
        $run=static function(string ...$args):array {
            $proc=proc_open([PHP_BINARY,__DIR__.'/console.php','download-history',...$args],
                [1=>['pipe','w'],2=>['redirect',1]],$pipes,__DIR__,null,['bypass_shell'=>true]);
            $out=stream_get_contents($pipes[1]);fclose($pipes[1]);
            check(proc_close($proc)===0,'download history CLI completed');
            return json_decode($out,true,512,JSON_THROW_ON_ERROR);
        };
        $expected=['status'=>'preview','source_rows'=>19,'invalid_rows'=>8,'future_rows'=>1,
            'unmapped_hits'=>5,'mapped_downloads'=>2,'daily_totals'=>3,'mapped_hits'=>5,'hits_to_add'=>5];
        check($run('4',$file,'cx_')===$expected,'CLI returns aggregate totals only, excludes ambiguous and missing mappings');
        check($snapshot()===$before && !setting('download_history_import') && !value('SELECT count(*) FROM audit'),
            'preview preserves native counts and does not mark or log an import');
        rejects(fn()=>importDownloadHistory(4,$file,'other_'),'No download log found');
        rejects(fn()=>importDownloadHistory(5,$file,'cx_'),'selected Invision version');
        rejects(fn()=>downloadHistoryCommand(['4',$file,'--force']),'valid table prefix');
        rejects(fn()=>downloadHistoryCommand(['4',$file,'cx_','--apply','--apply']),'Use download-history');
        file_put_contents($gzip,gzencode("INSERT INTO downloads_downloads (dfid) VALUES (900);"));
        rejects(fn()=>importDownloadHistory(4,$gzip),'must include dfid and dtime');
        file_put_contents($gzip,substr(gzencode($sql),0,-3));
        rejects(fn()=>importDownloadHistory(4,$gzip,'cx_',true),'Incomplete gzip');
        file_put_contents($gzip,gzencode("INSERT INTO downloads_downloads (dfid,dtime) VALUES (1,76400);"));
        check(importDownloadHistory(5,$gzip,'',true)['status']==='nothing mapped' && !setting('download_history_import'),
            'no numeric fallback and no consumed baseline for unmapped data');
        $reordered="INSERT INTO downloads_downloads (dtime,dfid) VALUES (172800,901),(86401,900),(86400,900),".
            "(86400,900),(86399,900),(5,999),(4,904),(3,903),(2,902),(1,1);";
        file_put_contents($gzip,gzencode($reordered));
        check(importDownloadHistory(5,$gzip)['mapped_hits']===5,'version 5 compressed dump with explicit reordered columns');
        add('imports',['source'=>'example','version'=>4,'digest'=>'test','completed'=>1]);
        rejects(fn()=>importDownloadHistory(5,$gzip,'',true),'installed forum import');
        query('INSERT INTO download_daily VALUES(1,2,9223372036854775807)');
        rejects(fn()=>importDownloadHistory(4,$file,'cx_',true),'too large');
        query('DELETE FROM download_daily WHERE download=1 AND day=2');
        check($snapshot()===$before && !setting('download_history_import'),'late error rolls back earlier daily updates');
        $expected['status']='applied';
        check($run('4',$file,'cx_','--apply')===$expected,'explicit CLI apply adds the reviewed number of events');
        $after=$snapshot();
        check($after===[['download'=>1,'day'=>2,'hits'=>1],['download'=>2,'day'=>0,'hits'=>1],
            ['download'=>2,'day'=>1,'hits'=>8],['download'=>3,'day'=>2,'hits'=>17]],
            'UTC boundaries, same-second downloads and existing daily activity preserved');
        check(array_column(rows('SELECT hits FROM downloads ORDER BY id'),'hits')===[71,82,93],
            'daily import keeps all-time download counts intact');
        $repeat=importDownloadHistory(4,$gzip,'',true);
        check($repeat['status']==='already imported' && !$repeat['hits_to_add'] && $snapshot()===$after,
            'reordered compressed equivalent projection cannot double count');
        file_put_contents($gzip,gzencode($reordered."\nINSERT INTO downloads_downloads (dfid,dtime) VALUES (901,172800);"));
        rejects(fn()=>importDownloadHistory(4,$gzip,'',true),'Different download history');
        query("UPDATE legacy SET local_id=NULL WHERE kind='downloads' AND source_id='900'");
        rejects(fn()=>importDownloadHistory(4,$file,'cx_',true),'Different download history');
        check($snapshot()===$after && rows('SELECT actor,event FROM audit')===[
            ['actor'=>null,'event'=>'Imported 5 historical downloads into 3 daily totals for 2 listings']],
            'audit includes only totals and unsuccessful retries do not alter counts');
        echo "Daily download history import, UTC totals, mapping and repeat checks passed.\n";
    } finally {
        $db=$previous;
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
        clearTestDir($root);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    downloadHistoryTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
