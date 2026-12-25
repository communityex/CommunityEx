<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

// Exercise the real CLI in isolated release copies. Optional --previous takes a
// *trusted* older CommunityEx source directory and installs fresh test data.
// Historical releases predate release manifests, so only the fixture receives
// a baseline manifest and upgrade bootstrap. No operator files are changed.
final class UpgradeEngineTests {
    private static int $checks=0;
    private static function ok(mixed $test,string $message): void {
        self::$checks++;
        if (!$test) throw new RuntimeException('FAIL: '.$message);
    }
    private static function remove(string $path): void {
        if (!is_dir($path) || is_link($path)) {unlink($path);return;}
        foreach (new FilesystemIterator($path) as $entry) self::remove($entry->getPathname());
        rmdir($path);
    }
    private static function cloneRelease(string $source,string $to): array {
        self::ok(mkdir($to,0700,true),'create fixture');
        $files=[];
        $names=['.gitignore','LICENSE',...array_diff(scandir($source),['.','..','.gitignore','LICENSE'])];
        foreach (glob($source.'/addons/*/addon.json') as $package) {
            $name='addons/'.basename(dirname($package)).'/addon';
            $names[]=$name.'.php';
            $names[]=$name.'.json';
        }
        foreach ($names as $name) {
            if (!preg_match('~^(?:\.gitignore|LICENSE|[A-Za-z0-9_-]+\.(?:php|md|css|js|sql|svg)|addons/[a-z0-9-]+/addon\.(?:php|json))$~D',$name)) continue;
            if (!is_file($source.'/'.$name) || is_link($source.'/'.$name)) continue;
            if (!is_dir(dirname($to.'/'.$name))) mkdir(dirname($to.'/'.$name),0700,true);
            self::ok(copy($source.'/'.$name,$to.'/'.$name),'copy release file');
            $files[$name]=hash_file('sha256',$to.'/'.$name);
        }
        return $files;
    }
    private static function seal(string $base,array $files): array {
        unset($files['ReleaseFiles.json']);
        foreach ($files as $name=>$hash) $files[$name]=hash_file('sha256',$base.'/'.$name);
        ksort($files);
        $path=$base.'/ReleaseFiles.json';
        file_put_contents($path,json_encode($files,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
        $files['ReleaseFiles.json']=hash_file('sha256',$path);
        return $files;
    }
    private static function process(string $root,array $args,bool $ok,string $pin=''): string {
        $env=['CX_DATA'=>$root.'/data','CX_PASSWORD'=>bin2hex(random_bytes(32)),'CX_ADDONS_OFF'=>'1'];
        if ($pin!=='') $env['CX_UPGRADE_PIN']=$pin;
        foreach (['SystemRoot','WINDIR','PATH','TMP','TEMP','TMPDIR','PHPRC','PHP_INI_SCAN_DIR'] as $key)
            if (getenv($key)!==false) $env[$key]=getenv($key);
        $p=proc_open([PHP_BINARY,'-d','zend.exception_ignore_args=1',...$args],[0=>['pipe','r'],1=>['pipe','w'],2=>['redirect',1]],
            $pipes,$root,$env,['bypass_shell'=>true]);
        self::ok(is_resource($p),'launch CLI');
        fclose($pipes[0]);
        $out=stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status=proc_close($p);
        self::ok(($status===0)===$ok,"CLI result ($status) ".substr(str_replace($env['CX_PASSWORD'],'[redacted]',$out),-360));
        self::ok(!preg_match('/PHP (Warning|Deprecated|Fatal|Notice)/',$out),'CLI diagnostics');
        return $out;
    }
    private static function manualUpgrade(string $root): void {
        self::cloneRelease(__DIR__,$root);
        self::process($root,['console.php','install','test@example.test','Test Owner','Upgrade test'],true);
        $data=$root.'/data';
        $file=$data.'/community.sqlite';
        // Recreate older topic and feedback tables on a disposable database.
        $db=new PDO('sqlite:'.$file);
        $db->exec("DROP TABLE feedback_replies;
            ALTER TABLE topics DROP COLUMN lock_at;
            INSERT INTO boards(id,name) VALUES(9001,'Expiry test');
            INSERT INTO topics(board,title,created,updated,locked) VALUES
                (9001,'Already locked',100,100,1),(9001,'Open',200,200,0);
            INSERT INTO posts(topic,body,created) SELECT id,title,created FROM topics WHERE board=9001;
            PRAGMA user_version=21");
        $db=null;
        $before=hash_file('sha256',$file);
        $cmd=['console.php','upgrade-existing','--backup-confirmed'];
        $refuse=static function(string $reason)use($root,$cmd,$file,$before): void {
            self::ok(str_contains(self::process($root,$cmd,false),$reason),'refused '.$reason);
            self::ok(hash_file('sha256',$file)===$before,'failed preflight left database untouched');
        };
        self::ok(str_contains(self::process($root,['console.php','upgrade-existing'],false),'backup'),'require backup');
        $lock=fopen($data.'/.cx-upgrade.lock','cb');
        self::ok(flock($lock,LOCK_SH|LOCK_NB),'active reader on manual upgrade');
        try {$refuse('Close active requests');} finally {fclose($lock);}
        file_put_contents($data.'/database.json','{}');
        $refuse('Select one installed database');
        unlink($data.'/database.json');
        unlink($root.'/public/theme.css');
        mkdir($root.'/public/theme.css');
        $refuse('conflicting assets');
        rmdir($root.'/public/theme.css');
        for ($i=0;$i<2;$i++) {
            self::ok(str_contains(self::process($root,$cmd,true),'Upgraded existing database'),'manual upgrade and retry');
            self::ok(str_contains(self::process($root,['console.php','check'],true),'Integrity OK'),'manual integrity');
        }
        self::ok(is_file($root.'/public/theme.css'),'rebuilt missing assets');
        $db=new PDO('sqlite:'.$file);
        self::ok((int)$db->query('PRAGMA user_version')->fetchColumn()>=24,'manual migration completed');
        self::ok($db->query('SELECT locked,lock_at FROM topics WHERE board=9001 ORDER BY created')->fetchAll(PDO::FETCH_NUM)
            ===[[1,0],[0,0]],'manual topic locks survive upgrade with automatic expiry off');
        self::ok((int)$db->query("SELECT count(*) FROM users WHERE role='admin' AND email='test@example.test'")->fetchColumn()===1,
            'original owner preserved');
    }
    private static function exercise(string $dir,string $source): void {
        if ($source===__DIR__) self::manualUpgrade($dir.'/manual');
        $current=$dir.'/site a';
        $baseline=self::cloneRelease($source,$current);
        if (!isset($baseline['UpgradeEngine.php'])) {
            self::ok(copy(__DIR__.'/UpgradeEngine.php',$current.'/UpgradeEngine.php'),'legacy fixture bootstrap');
            $baseline['UpgradeEngine.php']='';
        }
        $data=$current.'/data';
        $stage=$data.'/upgrades/release-'.bin2hex(random_bytes(16));
        $package=self::cloneRelease(__DIR__,$stage);
        $version=static function(string $base): string {
            preg_match("/^const VERSION\s*=\s*'([0-9.]+)';/m",file_get_contents($base.'/Database.php'),$m);
            return $m[1];
        };
        $old=$version($current);
        $new=$version($stage);
        preg_match('/^const DATABASE_SCHEMA_VERSION\s*=\s*([0-9]+);/m',file_get_contents($stage.'/Database.php'),$schemaMatch);
        $target=(int)$schemaMatch[1];
        if ($old===$new) {
            [$a,$b,$c]=explode('.',$old);
            $new=$a.'.'.$b.'.'.((int)$c+1);
            $program=str_replace("'$old'","'$new'",file_get_contents($stage.'/Database.php'));
            // Simulate a newer release that adds an extra table after schema 20.
            // Only the isolated copy of the future version sees this migration.
            $target++;
            $program=str_replace($schemaMatch[0],"const DATABASE_SCHEMA_VERSION = $target;",$program);
            $anchor="if (\$version<DATABASE_SCHEMA_VERSION) \$db->exec('PRAGMA user_version='.DATABASE_SCHEMA_VERSION);";
            self::ok(str_contains($program,$anchor),'find the migration boundary');
            $program=str_replace($anchor,"if (\$version<$target) \$db->exec('CREATE TABLE upgrade_probe (id INTEGER PRIMARY KEY)');\n            ".$anchor,$program);
            file_put_contents($stage.'/Database.php',$program);
        }
        self::ok(version_compare($new,$old,'>'),'newer release');
        file_put_contents($stage.'/theme.css',"\n/* test upgrade */\n",FILE_APPEND);
        file_put_contents($current.'/OldReleaseFile.md','fixture');
        $baseline['OldReleaseFile.md']='';
        $baseline=self::seal($current,$baseline);
        $package=self::seal($stage,$package);
        self::process($current,['console.php','install','owner@example.test','Test Owner','Version test'],true);
        $file=$data.'/community.sqlite';
        $schema=fn(string $path)=>(int)(new PDO('sqlite:'.$path))->query('PRAGMA user_version')->fetchColumn();
        $from=$schema($file);
        $private=['public/attachments/monthly_2026_01/cx-unit.blob','data/attachments/monthly_2025_06/cx-unit.blob',
            'addons/local-extension/addon.php','public/.htaccess','data/native-storage.json','public/local.css'];
        foreach ($private as $name) {
            if (!is_dir(dirname($current.'/'.$name))) mkdir(dirname($current.'/'.$name),0700,true);
            file_put_contents($current.'/'.$name,'untouched');
        }
        $invoke=static function(bool $success,bool $confirmed=true) use ($current,$stage,$new): string {
            $code=<<<'RUN'
            require 'UpgradeEngine.php';
            UpgradeEngine::guard();
            $map=json_decode(file_get_contents($argv[1].'/ReleaseFiles.json'),true,8,JSON_THROW_ON_ERROR);
            $map['ReleaseFiles.json']=hash_file('sha256',$argv[1].'/ReleaseFiles.json');
            try {echo json_encode(UpgradeEngine::apply($argv[1],$argv[2],$map,$argv[3]==='yes'),JSON_THROW_ON_ERROR);}
            catch (Throwable $e) {echo $e->getMessage();exit(1);}
            RUN;
            return self::process($current,['-r',$code,$stage,$new,$confirmed?'yes':'no'],$success);
        };
        self::ok(str_contains($invoke(false,false),'Back up'),'backup acknowledgement required');
        file_put_contents($data.'/.cx-maintenance','interrupted');
        self::ok(str_contains($invoke(false),'upgrade in progress'),'persistent offline marker');
        unlink($data.'/.cx-maintenance');
        $lock=fopen($data.'/.cx-upgrade.lock','cb');
        self::ok(flock($lock,LOCK_SH|LOCK_NB),'simulated active worker');
        self::ok(str_contains($invoke(false),'Close active requests'),'busy site');
        fclose($lock);
        foreach (['theme.css','public/theme.css','Database.php'] as $modified) {
            $path=$current.'/'.$modified;
            $original=file_get_contents($path);
            file_put_contents($path,"\n/* local edit */\n",FILE_APPEND);
            $result=$invoke(false);
            self::ok(str_contains($result,'managed file changed'),'local changes stop upgrade '.$modified.' '.$result);
            self::ok(str_contains(file_get_contents($path),'local edit'),'local edit preserved');
            file_put_contents($path,$original);
        }
        $script=file_get_contents($stage.'/console.php');
        file_put_contents($stage.'/console.php',$script."\nif ((\$argv[1]??'')==='check') exit(1);\n");
        self::ok(str_contains($invoke(false),'managed file changed'),'tampering after staging detected');
        $package=self::seal($stage,$package);
        $failure=$invoke(false);
        self::ok(str_contains($failure,'during check') && str_contains($failure,'cancelled'),'rollback after failed database checks '.$failure);
        self::ok(!file_exists($data.'/.cx-maintenance') && $schema($file)===$from,'old schema reopens');
        foreach ($baseline as $name=>$hash) self::ok(hash_file('sha256',$current.'/'.$name)===$hash,'restored source');
        self::ok(hash_file('sha256',$current.'/public/theme.css')===$baseline['theme.css'],'restored assets');
        file_put_contents($stage.'/console.php',$script);
        $package=self::seal($stage,$package);
        if ($source===__DIR__ && class_exists(ZipArchive::class)) {
            // Use an offline operator pin. The console must consume the ZIP,
            // verify and extract its manifest, apply it and clean its stage.
            $asset=$dir.'/CommunityEx-'.$new.'.zip';
            $zip=new ZipArchive();
            self::ok($zip->open($asset,ZipArchive::CREATE|ZipArchive::EXCL)===true,'local fixture ZIP');
            foreach ($package as $name=>$hash) self::ok($zip->addFile($stage.'/'.$name,$name),'add release file');
            self::ok($zip->close(),'close release ZIP');
            $out=self::process($current,['console.php','upgrade',$new,$asset,'--backup-confirmed'],true,
                $new.':'.hash_file('sha256',$asset));
            self::ok(str_contains($out,'Installed CommunityEx '.$new) && preg_match('/recovery-([a-f0-9]{32})/',$out,$receipt),
                'console verified and applied the pinned archive');
            self::ok(count(glob($data.'/upgrades/release-*'))===1 && is_dir($stage),'console cleans its own staging folder');
            $id=$receipt[1];
        } else {
            $result=json_decode($invoke(true),true,8,JSON_THROW_ON_ERROR);
            self::ok($result['version']===$new && $result['files']===count($package),'release receipt');
            $id=$result['recovery'];
        }
        $recovery=$data.'/upgrades/recovery-'.$id;
        self::ok(is_file($recovery.'/plan.json') && $schema($recovery.'/before.sqlite')===$from,'verified original SQLite backup');
        foreach ($baseline as $name=>$hash) self::ok(hash_file('sha256',$recovery.'/source/'.$name)===$hash,'source snapshot');
        foreach ($package as $name=>$hash) self::ok(hash_file('sha256',$current.'/'.$name)===$hash,'installed source');
        self::ok($schema($file)===$target && !file_exists($data.'/.cx-maintenance') && !file_exists($current.'/OldReleaseFile.md'),'schema and retired files');
        self::ok(hash_file('sha256',$current.'/public/theme.css')===$package['theme.css'],'new public assets');
        foreach ($private as $name) self::ok(file_get_contents($current.'/'.$name)==='untouched','preserve private data and local content');
        $pdo=new PDO('sqlite:'.$file);
        self::ok((int)$pdo->query("SELECT COUNT(*) FROM chat_rooms WHERE kind='members'")->fetchColumn()===1,'one members room');
        self::ok((int)$pdo->query('SELECT count(*) FROM users')->fetchColumn()===1,'site account preserved');
        $pdo=null;
        self::process($current,['console.php','check'],true);
        self::ok(str_contains($invoke(false),'newer'),'repeat application denied');
        echo 'PASS '.self::$checks." upgrade checks ($old schema $from to $new schema $target).\n";
    }
    public static function run(string $source): void {
        $base=realpath(sys_get_temp_dir());
        $dir=$base.DIRECTORY_SEPARATOR.'cx-ut-'.bin2hex(random_bytes(10));
        self::ok($base && is_dir($source) && mkdir($dir,0700),'disposable fixture');
        try {self::exercise($dir,$source);}
        finally {
            if (realpath(dirname($dir))===$base && !is_link($dir) && preg_match('/^cx-ut-[a-f0-9]{20}$/D',basename($dir)))
                self::remove($dir);
        }
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    if ($argc!==1 && ($argc!==3 || $argv[1]!=='--previous')) throw new RuntimeException('Use --previous TRUSTED_OLDER_SOURCE.');
    UpgradeEngineTests::run($argv[2]??__DIR__);
}
