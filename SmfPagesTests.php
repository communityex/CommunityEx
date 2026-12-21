<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/SmfPages.php';

function smfPagesTests(string $dir): void {
    global $db;
    $old=$db??null;$oldData=getenv('CX_DATA');
    $base=$dir.'/portal-'.bin2hex(random_bytes(8));
    ensure(mkdir($base,0700),'Cannot create SimplePortal fixture.');
    putenv('CX_DATA='.$base);
    try {
        $db=connect(true);
        $board=add('boards',['name'=>'Workshop','description'=>'','kind'=>'discussions','access'=>'admin']);
        add('legacy',['kind'=>'forums','source_id'=>'19','local_id'=>$board,'original'=>'{}']);
        $reader=new SmfPages;
        $reader->setting('allow_guestAccess','1');
        check(!$reader->reader('archive_forum_sp_blocks','forum_') && !$reader->reader('forum_sp_shouts','forum_'),
            'ignore backup tables and chat logs');
        $pages=$reader->reader('forum_sp_pages','forum_');
        $params=$reader->reader('forum_sp_parameters','forum_');
        $blocks=$reader->reader('forum_sp_blocks','forum_');
        $pages(['id_page'=>1,'title'=>'Introduction','body'=>'<p>A safe page.</p>','type'=>'html']);
        $pages(['id_page'=>2,'title'=>'Dynamic page','body'=>'ignored','type'=>'php']);
        $pages(['id_page'=>3,'title'=>'Unsafe page','body'=>'<script>discard</script>','type'=>'html']);
        $params(['id_block'=>9,'variable'=>'content','value'=><<<'FIXTURE'
            global $settings, $scripturl;
            echo '<p align="center">
            <a href="', $scripturl, '?action=game&game=maze">Maze</a></p>';
            FIXTURE]);
        $params(['id_block'=>8,'variable'=>'content','value'=><<<'FIXTURE'
            <a href="https://www.example.org/resources/" onclick="discard()"><b>Reference</b></a>
            <a href="http://www.example.org/">Legacy reference</a>
            <a href="https://www.example.org/?token=discard">Bad</a>
            <a href="https://127.0.0.1/">Local</a>
            <a href="https://user@example.org/">Invalid</a>
            <a href="javascript:discard()">Bad</a>
            <a href="https://host.local/">Bad</a>
            <a href="', $scripturl, '?board=19.0">Workshop</a>
            <a href="index.php?board=20.0">Unknown board</a>
            <a href="?action=downloads">Files</a>
            <a href="?action=admin">Staff</a>
            FIXTURE]);
        $params(['id_block'=>10,'variable'=>'content','value'=>'<a href="https://www.example.org/">Disabled</a>']);
        $meta=['state'=>1,'permission_set'=>0,'groups_allowed'=>'-1,0,2','groups_denied'=>'','type'=>'sp_php',
            'display_custom'=>'','display'=>'sportal'];
        // A partial match is never enough to make a draft public. Exercise
        // both SQL table orders and roll every case back on an empty database.
        $probe=static function(string $source,string $type='sp_html',array $override=[],bool $guest=true) use($meta):bool {
            $item=new SmfPages();
            if ($guest) $item->setting('allow_guestAccess','1');
            $row=$item->reader('old_sp_blocks','old_');
            $content=$item->reader('old_sp_parameters','old_');
            $row($override+['id_block'=>1,'type'=>$type,'label'=>'Archive']+$meta);
            $content(['id_block'=>1,'variable'=>'content','value'=>$source]);
            $item->prepare(null);
            return atomic(static function() use($item):bool {
                $item->save(false);
                $side=array_slice(blockLayout(),count(blockDefaults()));
                return !empty($side[0]['enabled']) || (isset($side[0]) && $side[0]['audience']!=='admin');
            },true);
        };
        $link='<a href="https://example.org/help">Help</a>';
        $php=<<<'PHP'
            global $settings;
            echo '<p align="center"><a target="_blank" href="https://example.org/help"><img border="0" src="', $settings['images_url'], '/badge.png" width="128" height="32"><br>Help</a></p>';
            PHP;
        $encode=static fn(string $v)=>htmlspecialchars($v,ENT_QUOTES|ENT_HTML401,'UTF-8');
        check($probe($link) && $probe('<p>'.$link.'<br>'.$link.'</p>'),'public simple HTML lists');
        check($probe($encode($php),'sp_php'),'exact escaped PHP list with literal image placeholder');
        foreach ([
            'comment'=>'<!--'.$link.'-->',
            'incomplete comment'=>'<!--'.$link,
            'encoded comment'=>$encode('<!--'.$link.'-->'),
            'partially hidden'=>$link.'<!--'.$link.'-->',
            'hidden wrapper'=>'<div hidden>'.$link.'</div>',
            'style'=>'<p style="display:none">'.$link.'</p>',
            'hidden attribute'=>str_replace('<a ','<a hidden ',$link),
            'event handler'=>str_replace('<a ','<a onclick="return false" ',$link),
            'hidden label'=>str_replace('Help','<span hidden>Secret</span>Help',$link),
            'unbalanced paragraph'=>'<p>'.$link,
            'embedded script'=>'<script>ignored()</script>'.$link,
            'mixed destination'=>$link.'<a href="?action=admin">Staff</a>',
            'unknown element'=>$link.'<details>'.$link.'</details>',
            'extra text'=>$link.'extra',
            'encoded twice'=>$encode($encode($link)),
            'mixed escaping'=>'<p>'.$encode($link).'</p>',
            'improper type'=>$php,
            'too many anchors'=>str_repeat($link,101),
        ] as $case=>$unsafe) check(!$probe($unsafe),'do not publish '.$case);
        foreach ([
            'conditional'=>'if (false) { '.$php.' }',
            'code before'=>'return; '.$php,
            'code after'=>$php.' run();',
            'commented out'=>'/* '.$php.' */',
            'hidden list'=>str_replace('<p align="center">','<p hidden>',$php),
            'unknown expression'=>str_replace('$settings','other()',$php),
            'additional echo'=>$php.$php,
            'image traversal'=>str_replace('/badge.png','/../badge.png',$php),
            'missing prologue'=>str_replace('global $settings;','',$php),
            'raw HTML in PHP block'=>$link
        ] as $case=>$unsafe) check(!$probe($encode($unsafe),'sp_php'),'do not publish PHP '.$case);
        check(!$probe($link,'sp_html',[],false),'missing site guest setting');
        foreach (['groups_allowed'=>'-1,broken','groups_denied'=>'-1','display_custom'=>'condition',
            'permission_set'=>'2','display'=>'custom','label'=>'<span hidden>Archive</span>'] as $key=>$bad)
            check(!$probe($link,'sp_html',[$key=>$bad]),'ambiguous metadata '.$key);
        $dup=(new SmfPages())->reader('old_sp_blocks','old_');
        $dup(['id_block'=>1,'state'=>0,'label'=>'Disabled']+$meta);
        rejects(fn()=>$dup(['id_block'=>1,'label'=>'Public']+$meta),'Duplicate SimplePortal block');
        $blocks(['id_block'=>9,'label'=>'Games']+$meta);
        $blocks(['id_block'=>8,'label'=>'Web sites','groups_denied'=>'-1']+$meta);
        $blocks(['id_block'=>10,'label'=>'Disabled','state'=>0]+$meta);
        rejects(fn()=>$params(['id_block'=>8,'variable'=>'content','value'=>'anything']),'Duplicate SimplePortal');
        $reader->prepare(null);
        rejects(fn()=>$reader->save(true),'inside an import');
        $preview=atomic(fn()=>$reader->save(false),true);
        check($preview===['pages'=>3,'blocks'=>2,'menus'=>2,'links'=>1,'games'=>1,'labelsOnly'=>1,'skipped'=>4,'alreadyImported'=>0],
            'recognize only safe literal anchors, local destinations and static pages');
        check(!value('SELECT COUNT(*) FROM site_pages') && !value('SELECT COUNT(*) FROM menu_items') &&
            setting('sidebar_blocks')==='' && setting('smf_portal_import')==='','rollback leaves settings, menus and pages unchanged');
        check(atomic(fn()=>$reader->save(true))===$preview,'matching preview and apply');
        check(value("SELECT COUNT(*) FROM site_pages WHERE access='admin' AND state='draft'")===3 &&
            value('SELECT COUNT(*) FROM page_versions')===3,'only administrator drafts and matching revisions');
        check(value("SELECT COUNT(*) FROM menu_items WHERE access='admin' AND enabled=0")===2 &&
            (int)value("SELECT target FROM menu_items WHERE kind='board'")===$board,'menu items remain private with mapped board targets');
        $side=blockLayout();
        check(array_column(array_slice($side,count(blockDefaults())),'placement')===['bottom','bottom'],
            'new portal blocks go below the forum index without moving existing sidebars');
        $extra=array_slice($side,count(blockDefaults()));
        check(count($extra)===2 && $extra[0]['enabled'] && $extra[0]['audience']==='everyone'
            && !$extra[1]['enabled'] && $extra[1]['audience']==='admin',
            'publish public arcade list automatically and keep denied blocks private');
        $safe=json_encode([rows('SELECT body FROM site_pages'),rows("SELECT original FROM legacy WHERE kind='smfPortalBlocks'"),$side],
            JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        check(!preg_match('~discard|scripturl|javascript|@|http://|127\.0\.0\.1|\.swf|\.local|<|>~i',$safe) &&
            str_contains($safe,'https://www.example.org/resources/') && str_contains($safe,'Legacy reference'),
            'no executable content, third-party requests or untrusted destinations');
        $projection=json_decode(value("SELECT original FROM legacy WHERE kind='smfPortalBlocks' AND source_id='9'"),true);
        check($projection['guest']===true && $projection['games']===['maze'=>'Maze'] &&
            !json_decode(value("SELECT original FROM legacy WHERE kind='smfPortalBlocks' AND source_id='8'"),true)['guest'],
            'game titles and eligibility indicators preserve source visibility');
        check(atomic(fn()=>$reader->save(true))['alreadyImported']===1 && value('SELECT COUNT(*) FROM site_pages')===3 &&
            !rows('PRAGMA foreign_key_check'),'repeat import protects existing content');
        echo "SimplePortal safe pages, block links, archive game names and disabled menus passed.\n";
    } finally {
        $db=$old;
        putenv($oldData===false?'CX_DATA':'CX_DATA='.$oldData);
        clearTestDir($base);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    smfPagesTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
