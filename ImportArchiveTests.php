<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/ImportJobs.php';
require_once __DIR__.'/ImportArchive.php';

// Tiny USTAR records let us exercise checksums, paths and end markers without
// relying on a tar executable or extracting anything named by the archive.
function importTarEntry(string $name,string $body,string $type='0',string $prefix=''): string {
    $header=pack('a100a8a8a8a12a12a8a1a100a6a2',$name,"0000600\0","0000000\0","0000000\0",
        sprintf("%011o\0",strlen($body)),"00000000000\0",'        ',$type,'',"ustar\0",'00');
    $header=str_pad(str_pad($header,345,"\0").$prefix,512,"\0");
    $header=substr_replace($header,sprintf("%06o\0 ",array_sum(unpack('C*',$header))),148,8);
    return $header.$body.str_repeat("\0",(512-strlen($body)%512)%512);
}

function importArchiveTests(string $dir): void {
    $site=$dir.'/archive-'.bin2hex(random_bytes(8));
    ensure(mkdir($site,0700),'Cannot prepare the import archive fixture.');
    try {
        $tar=$site.'/backup.tar.gz';
        $out=$site.'/selected.sql';
        $end=str_repeat("\0",1024);
        $filler=importTarEntry('catalog.sql',"CREATE TABLE inventory (id INT);\n");
        $forum=sqlFixture(5,'demo_');
        $selected=importTarEntry('forum.SQL',$forum,'0','nested/folder');
        $good=importTarEntry('nested/','','5').$filler.$selected.$filler.$end;
        $inspect=static fn(?string $prefix=null)=>ImportArchive::inspect($tar,'invision5',$prefix,'',$out);
        $detect=static fn(?string $prefix=null)=>ImportArchive::inspect($tar,'auto',$prefix,'',$out);
        file_put_contents($tar,gzencode($good));
        check($inspect()===['demo_',3] && file_get_contents($out)===$forum,'only the matching SQL stream is staged');
        check(!file_exists($site.'/nested') && !file_exists($site.'/catalog.sql'),'archive paths are never materialized');
        rejects($inspect,'Cannot stage');
        check(file_get_contents($out)===$forum,'a staging collision cannot overwrite data');
        unlink($out);
        check($detect()===['demo_',3,'invision'] && file_get_contents($out)===$forum,'detect one family among three dumps');
        unlink($out);
        rejects(static fn()=>$inspect('absent_'),'No matching forum');
        rejects(static fn()=>$detect('absent_'),'No matching forum');
        $second=importTarEntry('second.sql',sqlFixture(4,'alt_'));
        file_put_contents($tar,gzencode($selected.$second.$end));
        rejects($inspect,'More than one');
        rejects($detect,'More than one');
        check(!file_exists($out),'ambiguity leaves no partial selection');
        check($inspect('alt_')===['alt_',2] && file_get_contents($out)===sqlFixture(4,'alt_'),'explicit prefix resolves ambiguity');
        unlink($out);
        file_put_contents($tar,gzencode($selected.$selected.$end));
        rejects(static fn()=>$inspect('demo_'),'More than one');
        rejects(static fn()=>$detect('demo_'),'More than one');

        $bad=$selected;
        $bad[12]='X';
        $padding=$filler;
        $padding[-1]='X';
        foreach ([$bad.$end,substr($selected,0,514),$selected.substr($end,0,512),$selected.$end.'extra',
            $selected.$padding.$end,$selected.importTarEntry('zero.sql','').$end,
            $selected.importTarEntry('other.sql',"bad\0input").$end,
            $selected.importTarEntry('file.sql','link','2').$end,
            $selected.importTarEntry('file.sql','link','1').$end,
            $selected.importTarEntry('file.sql','bad','0','../outside').$end,
            $selected.str_repeat($filler,256).$end] as $bytes) {
            file_put_contents($tar,gzencode($bytes));
            rejects($inspect,'tar backup');
            check(!file_exists($out),'a bad archive cannot publish the first matching database');
        }
        foreach (['../x.sql','nested/../x.sql','/x.sql','x\\y.sql','C:/x.sql','x.php',"bad\nname.sql"] as $name) {
            file_put_contents($tar,gzencode(importTarEntry($name,$forum).$end));
            rejects($inspect,'tar backup');
        }
        $plain=$site.'/simple.sql';
        $infer=static fn(?string $prefix=null)=>ImportArchive::inspect($plain,'auto',$prefix,'fallback_',null);
        $samples=[];
        foreach (['smf'=>'members boards topics messages','mybb'=>'users forums threads posts',
            'phpbb'=>'users forums topics posts','xenforo'=>'user node thread post',
            'invision4'=>'core_members forums_forums forums_topics forums_posts'] as $platform=>$tables) {
            $sql='';
            foreach(explode(' ',$tables) as $name) $sql.='CREATE TABLE IF NOT EXISTS '.chr(96).'p_'.$name.chr(96)." (id INT);\n";
            $samples[$platform]=$sql;
            $family=$platform==='invision4'?'invision':$platform;
            file_put_contents($plain,$sql);
            check(ImportArchive::inspect($plain,$platform,null,'',null)===['p_',1],'automatic table prefix for '.$platform);
            check($infer()===['p_',1,$family],'identify family in plain SQL for '.$platform);
            file_put_contents($tar,gzencode($filler.importTarEntry('forum.sql',$sql).$end));
            check($detect('p_')===['p_',2,$family] && file_get_contents($out)===$sql,'detect with explicit prefix for '.$platform);
            unlink($out);
        }
        file_put_contents($plain,str_replace('p_','',$samples['mybb']));
        check($infer('')===['',1,'mybb'],'auto with a forced empty prefix');
        rejects(static fn()=>$infer('p_'),'No matching forum');
        file_put_contents($plain,$samples['phpbb'].$samples['mybb']);
        rejects($infer,'More than one');
        rejects(static fn()=>$infer('p_'),'More than one');
        check(ImportArchive::inspect($plain,'phpbb',null,'',null)===['p_',1],'explicit product resolves overlapping signatures');
        file_put_contents($plain,"CREATE TABLE unrelated (id INT);\n");
        rejects($infer,'No matching forum');
        check(ImportArchive::inspect($plain,'smf',null,'smf_',null)===['smf_',1],'explicit product retains converter fallback');
        file_put_contents($tar,gzencode($selected.importTarEntry('other.sql',$samples['xenforo']).$end));
        rejects($detect,'More than one');
        check(!file_exists($out),'different products in separate dumps require disambiguation before staging');
        check($detect('p_')===['p_',2,'xenforo'] && file_get_contents($out)===$samples['xenforo'],'prefix restricts automatic product search');
        unlink($out);
        $partial=explode("\n",$samples['smf'],3);
        file_put_contents($tar,gzencode(importTarEntry('first.sql',$partial[0]."\n".$partial[1]).
            importTarEntry('second.sql',$partial[2]).$end));
        rejects($detect,'No matching forum');
        file_put_contents($plain,gzencode('--'.str_repeat('a',262130)."\n".$forum));
        check(ImportArchive::inspect($plain,'invision5',null,'',null)===['demo_',1],'streamed gzip crosses a reader boundary');
        check($infer()===['demo_',1,'invision'],'auto detects compressed SQL across a reader boundary');
        file_put_contents($plain,$forum.sqlFixture(5,'old_'));
        rejects(static fn()=>ImportArchive::inspect($plain,'invision5',null,'',null),'More than one');
        rejects($infer,'More than one');
        check($infer('old_')===['old_',1,'invision'],'automatic product under one explicit prefix');
        check(ImportArchive::inspect($plain,'invision5','demo_','',null)===['demo_',1],'explicit plain SQL prefix');
    } finally {clearTestDir($site);}
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    importArchiveTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
