<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) require_once __DIR__.'/tests.php';
require_once __DIR__.'/UpgradeRelease.php';

// Real ZIPs and multipart upload requests, but no GitHub account or network
// access. Exercise parsing separately without a public override for trust.
function upgradeReleaseTests(string $dir): void {
    $site=$dir.'/release-'.bin2hex(random_bytes(10));
    ensure(mkdir($site.'/data',0700,true),'Cannot create upgrade test installation.');
    $env=[];
    foreach (['CX_DATA'=>$site.'/data','CX_SECURITY_PROFILE'=>'standard','CX_UPGRADE_PIN'=>null,'CX_UPDATE_OFFLINE'=>'1'] as $key=>$value) {
        $env[$key]=getenv($key);
        putenv($value===null?$key:$key.'='.$value);
    }
    try {
        $call=static fn(string $method,...$args)=>(new ReflectionMethod(UpgradeRelease::class,$method))->invoke(null,...$args);
        $version='99.0.3';
        $zipName="CommunityEx-$version.zip";
        $base='https://github.com/communityex/CommunityEx/releases';
        $info=['tag_name'=>'v'.$version,'html_url'=>$base.'/tag/v'.$version,'draft'=>false,'prerelease'=>false,'assets'=>[]];
        $digest=hash('sha256','example');
        $line=$digest.'  '.$zipName."\n";
        foreach ([$zipName=>'example',$zipName.'.sha256'=>$line] as $name=>$data)
            $info['assets'][]=['name'=>$name,'size'=>strlen($data),'state'=>'uploaded','digest'=>'sha256:'.hash('sha256',$data),
                'browser_download_url'=>$base."/download/v$version/$name"];
        $meta=$call('metadata',json_encode($info));
        check($meta['available'] && $meta['version']===$version && $meta['sha256']===$digest && $meta['size']===7
            && $meta['url']===$info['html_url'],'trusted GitHub metadata');
        check(!$call('metadata',str_replace($version,VERSION,json_encode($info)))['available'],'already current');
        $call('checksum',$meta,$line);
        $call('checksum',$meta,rtrim($line)."\r\n");
        foreach (['',str_replace('  ',' ',$line),str_replace($version,'0.1.0',$line),$line.$line,hash('sha256','bad').'  '.$zipName] as $bad)
            rejects(fn()=>$call('checksum',$meta,$bad),'checksum');
        foreach (['','{}','[]','{"tag_name":22}','"text"'] as $bad)
            rejects(fn()=>$call('metadata',$bad),'verify');
        rejects(fn()=>$call('metadata',json_encode($info),'99.0.2'),'verify');
        foreach (['draft'=>true,'prerelease'=>true,'html_url'=>'https://example.test/','tag_name'=>'wrong','assets'=>false] as $key=>$bad)
            rejects(fn()=>$call('metadata',json_encode([$key=>$bad]+$info)),'verify');
        foreach (['size'=>0,'digest'=>'sha256:invalid','browser_download_url'=>'https://example.test/','state'=>'pending'] as $key=>$bad) {
            $copy=$info;
            $copy['assets'][0][$key]=$bad;
            rejects(fn()=>$call('metadata',json_encode($copy)),'verify');
        }
        $copy=$info;
        $copy['assets'][]=$copy['assets'][0];
        rejects(fn()=>$call('metadata',json_encode($copy)),'verify');
        $copy['assets']=[$copy['assets'][0]];
        rejects(fn()=>$call('metadata',json_encode($copy)),'both official');
        $mirror='https://release-assets.githubusercontent.com/github-production-release-asset/123/a1-b2?se=123&sig=sample%3D';
        $call('mirror',$mirror);
        $call('mirror',str_replace('release-assets.','objects.',$mirror));
        foreach (['http://example.test/',str_replace('https:','http:',$mirror),str_replace('.com/','.com.example.test/',$mirror),
            str_replace('.com/','.com:8443/',$mirror),str_replace('/123/','/other/',$mirror),$mirror.'#test',
            $mirror."\\other",$mirror."\n",$mirror.str_repeat('a',8192)] as $bad)
            rejects(fn()=>$call('mirror',$bad),'verify');
        foreach (['0.0.0',VERSION,'01.2.3','1.02.3','1.2','v99.0.3','99.0.3-beta','99.0.3/extra',"99.0.3\n"] as $bad)
            rejects(fn()=>UpgradeRelease::stageGithub($bad),'newer stable');
        putenv('CX_SECURITY_PROFILE=restricted');
        rejects(fn()=>UpgradeRelease::latest(),'unavailable');
        putenv('CX_SECURITY_PROFILE=standard');

        $path=$site.'/'.$zipName;
        $source=['Database.php'=>"<?php\nconst VERSION = '$version';\n",
            'console.php'=>"<?php\nthrow new Exception('Never run during staging.');\n",
            'Forum.php'=>"<?php\nreturn 42;\n",'addons/sample/addon.json'=>'{}','addons/sample/addon.php'=>'<?php return [];',
            'LICENSE'=>'sample','.gitignore'=>'data/','README.md'=>'Example','schema.sql'=>'SELECT 1;','app.js'=>'"use strict";'];
        $archive=static function(array $files,?Closure $edit=null) use($path,$version): string {
            $z=new ZipArchive();
            ensure($z->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)===true,'Cannot create ZIP.');
            $map=[];
            foreach ($files as $name=>$bytes) {
                $z->addFromString($name,$bytes);
                $map[$name]=hash('sha256',$bytes);
            }
            if ($edit) $edit($z,$map);
            else $z->addFromString('ReleaseFiles.json',json_encode($map,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT));
            ensure($z->close(),'Cannot write test ZIP.');
            clearstatcache(true,$path);
            $digest=hash_file('sha256',$path);
            putenv("CX_UPGRADE_PIN=$version:$digest");
            return $digest;
        };
        $hash=$archive($source);
        $stage=static fn()=>UpgradeRelease::stageLocal($path,$version);
        rejects(fn()=>UpgradeRelease::latest(),'disabled GitHub');
        rejects(fn()=>UpgradeRelease::stageGithub($version),'disabled GitHub');
        putenv('CX_UPGRADE_PIN');
        rejects($stage,'disabled GitHub');
        putenv('CX_UPGRADE_PIN='.$version.':'.$hash);
        $result=$stage();
        $root=realpath(dataDir()).DIRECTORY_SEPARATOR.'upgrades';
        $empty=static fn()=>check(count(scandir($root))===2,'failed release leaves no staging files');
        check($result['version']===$version && $result['sha256']===$hash && dirname($result['stage'])===$root
            && preg_match('/^release-[0-9a-f]{32}$/D',basename($result['stage']))===1,'version and private stage');
        check(isset($result['files']['ReleaseFiles.json']) && count($result['files'])===count($source)+1,'manifest included in verified set');
        foreach ($result['files'] as $file=>$digest)
            check(hash_file('sha256',$result['stage'].'/'.$file)===$digest &&
                ($file==='ReleaseFiles.json' || hash('sha256',$source[$file])===$digest),'verified bytes for '.$file);
        check(!is_file($result['stage'].'/.verified.zip'),'no staging ZIP left');
        rejects(fn()=>UpgradeRelease::cleanup($root),'private upgrade');
        rejects(fn()=>UpgradeRelease::cleanup($result['stage'].'/addons'),'private upgrade');
        UpgradeRelease::cleanup($result['stage']);
        $empty();
        foreach (['invalid','1.0.0:'.$hash,$version.':bad'] as $pin) {
            putenv('CX_UPGRADE_PIN='.$pin);
            rejects($stage,'operator release pin');
        }
        putenv("CX_UPGRADE_PIN=$version:".hash('sha256','wrong'));
        rejects($stage,'trusted digest');
        $upload=['tmp_name'=>$path,'name'=>$zipName,'size'=>filesize($path),'error'=>UPLOAD_ERR_OK];
        rejects(fn()=>UpgradeRelease::stageUpload($upload,$version),'named CommunityEx');
        rejects(fn()=>UpgradeRelease::stageLocal('https://example.test/files.zip',$version),'regular local');
        foreach (['../escape.php','/absolute.php','..\outside.php','data/site.php','addons/tools/index.php',
            'addons/aux/addon.php','CON.php','LPT1.php','app.php.','public/test.js','.env','Source.txt','test:stream.php'] as $bad) {
            $archive([$bad=>'sample']+$source);
            rejects($stage,'release file path');
            $empty();
        }
        $archive(['forum.php'=>'again']+$source);
        rejects($stage,'Duplicate');
        $archive(['Database.php'=>"<?php\nconst VERSION = '99.0.1';"]+$source);
        rejects($stage,'application version');
        foreach (["a\0b","\xff",'',str_repeat('x',2097153)] as $bad) {
            $archive(['Other.php'=>$bad]+$source);
            rejects($stage,'Invalid CommunityEx');
            $empty();
        }
        foreach ([0120777,0040755,0010644] as $mode) {
            $archive($source,static function(ZipArchive $z,array $map) use($mode) {
                $z->setExternalAttributesIndex(2,ZipArchive::OPSYS_UNIX,$mode<<16);
                $z->addFromString('ReleaseFiles.json',json_encode($map));
            });
            rejects($stage,'Invalid CommunityEx');
            $empty();
        }
        $archive($source,static function(ZipArchive $z,array $map) {
            $map['Forum.php']=hash('sha256','changed');
            $z->addFromString('ReleaseFiles.json',json_encode($map));
        });
        rejects($stage,'manifest mismatch');
        $archive($source,static function(ZipArchive $z,array $map) {
            $z->addFromString('ReleaseFiles.json','{"Forum.php":"0",'.substr(json_encode($map),1));
        });
        rejects($stage,'Invalid CommunityEx');
        $archive($source,static function() {});
        rejects($stage,'Invalid CommunityEx');
        $empty();

        // A disposable loopback endpoint exercises is_uploaded_file() and a
        // browser-supplied digest that disagrees with the server's pinned one.
        $archive($source);
        $router=$site.'/router.php';
        $script=<<<'PHP'
<?php
if (PHP_SAPI!=='cli-server' || $_SERVER['REMOTE_ADDR']!=='127.0.0.1') exit;
require_once __APP__.'/Database.php';
require_once __APP__.'/UpgradeRelease.php';
$admin=true;
try {
    $receipt=UpgradeRelease::stageUpload($_FILES['package'],'99.0.3');
    UpgradeRelease::cleanup($receipt['stage']);
    echo $receipt['sha256'];
} catch (Problem $e) {http_response_code(422);}
PHP;
        file_put_contents($router,str_replace('__APP__',var_export(__DIR__,true),$script));
        ensure(is_file(__DIR__.'/public/index.php'),'Run php console.php build before upload tests.');
        $file=static fn(string $name)=>new CURLFile($path,'application/zip',$name);
        withServer($site,static function(string $origin) use($file,$path,$zipName) {
            $client=new TestClient($origin);
            $client->request('',['package'=>$file('other.zip')],422);
            $original=hash_file('sha256',$path);
            check($client->request('',['package'=>$file($zipName)])===$original,'multipart upload with operator pin');
            file_put_contents($path,'changed',FILE_APPEND);
            $digest=hash_file('sha256',$path);
            $client->request('',['package'=>$file($zipName),'sha256'=>$digest,'CX_UPGRADE_PIN'=>'99.0.3:'.$digest],422);
        },$router);
        $empty();
    } finally {
        foreach ($env as $key=>$value) putenv($value===false?$key:$key.'='.$value);
        clearTestDir($site);
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    upgradeReleaseTests(sys_get_temp_dir());
    echo "PASS $checks release verification checks.\n";
}
