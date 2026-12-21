<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404); exit;}
require_once __DIR__.'/Database.php';
require_once __DIR__.'/AddonTools.php';

function addonToolsTests(): int {
    $base=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-addons-'.bin2hex(random_bytes(12));
    ensure(mkdir($base,0700),'Cannot create test directory.');
    $root=realpath($base);
    ensure(is_string($root) && !is_link($base),'Cannot resolve test directory.');
    $tools=new AddonTools($root);
    $count=0;
    $ok=static function(bool $condition,string $message) use (&$count): void {
        if (!$condition) throw new RuntimeException($message);
        ++$count;
    };
    $run=static fn(string ...$args)=>$tools->run(['console.php',...$args]);
    $reject=static function(string ...$args) use ($run,$ok): void {
        try {$run(...$args);}
        catch (Problem $e) {$ok($e->getMessage()!=='','Missing error diagnostic.');return;}
        throw new RuntimeException('Invalid operation accepted for '.$args[0].'.');
    };
    $package='test-greeting';
    $dir=$root.'/addons/'.$package;
    $archive=$root.'/example.zip';
    $zipCase=static function(array $data,?Closure $mutate=null) use ($root): string {
        $path=$root.'/case-'.bin2hex(random_bytes(6)).'.zip';
        $zip=new ZipArchive();
        ensure($zip->open($path,ZipArchive::CREATE|ZipArchive::EXCL)===true,'Cannot create ZIP test case.');
        foreach ($data as $entry=>$bytes) ensure($zip->addFromString($entry,$bytes),'Cannot add ZIP test entry.');
        if ($mutate) $mutate($zip);
        ensure($zip->close(),'Cannot finish ZIP test case.');
        return $path;
    };
    try {
        mkdir($root.'/public',0700);
        foreach (['','a','A-b','ab_cd','../abc','abc/def','abc\\def','abc.php','a b','nul','com1',str_repeat('x',41)] as $id)
            $reject('addon-create',$id);
        $reject('addon-inspect');
        $reject('addon-build',$package);
        $reject('addon-create',$package,'extra');
        $reject('addon-validate',$package);
        $reject('unknown',$package);
        $report=$run('addon-create',$package);
        $ok($report['id']===$package && $report['compatible'] && $report['version']==='1.0.0','Unexpected scaffold.');
        $ok($report['options']===['greeting'] && $report['hooks']===['home.top'],'Missing scaffold metadata.');
        $ok(!$report['page'] && !$report['menu'] && !str_contains(json_encode($report),$root),'Unnecessary metadata.');
        $json=file_get_contents($dir.'/addon.json');
        $php=file_get_contents($dir.'/addon.php');
        $ok($report['fingerprint']===hash('sha256',hash('sha256',$json).hash('sha256',$php)),'Incorrect fingerprint.');
        $reject('addon-create',$package);
        $ok($run('addon-validate',$package)===$report,'Existing package changed.');
        $build=$run('addon-build',$package,$archive);
        $ok($build['zip_sha256']===hash_file('sha256',$archive),'Output checksum mismatch.');
        $ok($build===$run('addon-inspect',$archive),'ZIP review changed metadata.');
        $ok($build===$run('addon-build',$package,$root.'/repeat.zip'),'Repeated local build differs.');
        $reject('addon-build',$package,$archive);
        $ok(hash_file('sha256',$archive)===$build['zip_sha256'],'Archive overwritten.');
        foreach ([$root.'/public/download.zip',$dir.'/bundle.zip',$root.'/public/../public/alias.zip',
            $root.'/missing/archive.zip',$root.'/image.php',$root.'/con.zip','php://memory.zip'] as $target)
            $reject('addon-build',$package,$target);
        $ok(!is_file($root.'/public/download.zip') && !is_file($dir.'/bundle.zip'),'Archive in managed folder.');
        $reject('addon-inspect',$root.'/missing.zip');
        $reject('addon-inspect','https://example.invalid/package.zip');
        file_put_contents($root.'/bad.zip','not a ZIP');
        $reject('addon-inspect',$root.'/bad.zip');
        file_put_contents($root.'/large.zip',str_repeat('x',524289));
        $reject('addon-inspect',$root.'/large.zip');

        $entries=[$package.'/addon.json'=>$json,$package.'/addon.php'=>$php];
        $ok($run('addon-inspect',$zipCase($entries))['fingerprint']===$report['fingerprint'],'Standard deflated ZIP.');
        foreach (['addon.json','/addon.json','../addon.json','../test-greeting/addon.json',
            'test-greeting\\addon.json','other-package/addon.json','test-greeting/ADDON.JSON',
            'test-greeting/extra/addon.json','test-greeting/.hidden','con/addon.json'] as $name)
            $reject('addon-inspect',$zipCase([$name=>$json,$package.'/addon.php'=>$php]));
        $reject('addon-inspect',$zipCase($entries+['unexpected.txt'=>'extra']));
        $reject('addon-inspect',$zipCase([$package.'/addon.php'=>$php]));
        $reject('addon-inspect',$zipCase($entries,static fn($z)=>$z->setArchiveComment('unexpected')));
        $reject('addon-inspect',$zipCase($entries,static fn($z)=>$z->setCommentIndex(1,'unexpected')));
        if (ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256))
            $reject('addon-inspect',$zipCase($entries,static fn($z)=>$z->setEncryptionIndex(1,ZipArchive::EM_AES_256,bin2hex(random_bytes(16)))));
        foreach ([0120777,0040755,0010644] as $mode)
            $reject('addon-inspect',$zipCase($entries,static fn($z)=>$z->setExternalAttributesIndex(1,ZipArchive::OPSYS_UNIX,$mode<<16)));
        foreach (['','{}','{"id":"wrong"}',str_repeat('x',32769)] as $invalid)
            $reject('addon-inspect',$zipCase([$package.'/addon.json'=>$invalid]+$entries));
        foreach (['','<html>',$php.'?>','<?php return [;','<?php 1;','<?php __halt_compiler();',
            "<?php return [];\0",str_repeat('x',262145)] as $invalid) {
            $reject('addon-inspect',$zipCase([$package.'/addon.php'=>$invalid]+$entries));
            file_put_contents($dir.'/addon.php',$invalid);
            $reject('addon-validate',$package);
        }
        $sentinel=$root.'/unexpected-side-effect';
        $inert='<?php file_put_contents('.var_export($sentinel,true).',"unexpected"); return [];';
        file_put_contents($dir.'/addon.php',$inert);
        $run('addon-validate',$package);
        $run('addon-build',$package,$root.'/review-only.zip');
        $run('addon-inspect',$root.'/review-only.zip');
        $ok(!file_exists($sentinel),'Review or packaging executed entry code.');
        file_put_contents($dir.'/addon.php',$php);
        file_put_contents($dir.'/extra.txt','excluded');
        $reject('addon-validate',$package);
        unlink($dir.'/extra.txt');
        $future=json_decode($json,true,10,JSON_THROW_ON_ERROR);
        $future['minimum']='999.0.0';
        file_put_contents($dir.'/addon.json',json_encode($future));
        $reject('addon-validate',$package);
        $reject('addon-build',$package,$root.'/future.zip');
        $ok(!$run('addon-inspect',$zipCase([$package.'/addon.json'=>json_encode($future)]+$entries))['compatible'],
            'Compatibility mismatch was hidden.');
        // Test copies of the shipped packages with no application database.
        foreach (['community-goal','community-pulse','event-clock','notice-board','open-questions','reading-time','support-details',
            'campaign-progress','sponsor-rotation','formatting-kit','member-presence','member-flags','member-reminders','search-window','notification-control'] as $id) {
            $source=__DIR__.'/addons/'.$id;
            ensure(!is_link($source) && is_dir($source),'Missing sample package.');
            $target=$root.'/addons/'.$id;
            if (file_exists($target)) continue;
            mkdir($target,0700);
            foreach (['addon.php','addon.json'] as $name) {
                ensure(!is_link($source.'/'.$name) && copy($source.'/'.$name,$target.'/'.$name),'Missing sample.');
            }
            $zip=$root.'/sample-'.$id.'.zip';
            $check=$run('addon-build',$id,$zip);
            $ok($check===$run('addon-inspect',$zip),'Sample inspection failed.');
            $ok($check['fingerprint']===AddonCatalog::package($id)['digest'],'Runtime and toolkit fingerprint differ.');
        }
        return $count;
    } finally {
        // No recursion or link following outside the known fixture structure.
        foreach (glob($root.'/addons/*',GLOB_ONLYDIR)?:[] as $dir) {
            if (is_link($dir)) continue;
            foreach (['addon.json','addon.php','extra.txt'] as $file) if (is_file($dir.'/'.$file)) unlink($dir.'/'.$file);
            rmdir($dir);
        }
        foreach (glob($root.'/*')?:[] as $file) if (is_file($file)) unlink($file);
        foreach (['addons','public'] as $folder) if (is_dir($root.'/'.$folder)) rmdir($root.'/'.$folder);
        rmdir($root);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) echo 'PASS '.addonToolsTests()." add-on tool checks.\n";
