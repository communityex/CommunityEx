<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/ThemeImport.php';

// Synthetic design data only. These fixtures do not contain vendor code.
function themeImportTests(string $dir): void {
    global $db;
    $path=$dir.'/theme-data';
    $read=static function(string $format,string $content) use($path): array {
        file_put_contents($path,$content);
        return ThemeDesignReader::inspect($path,$format);
    };
    $css=<<<'CSS'
        /* --i-background_1: #333; */
        :root {
            --blue: #264B80; --i-background_1: #fff; --i-background_2: rgb(240, 244, 248);
            --i-color_text: 18 34 51; --i-color_link: var(--blue); --i-color_primary: hsl(240,100%,50%);
            --i-layout-width: 1320px; --i-border-radius: 18px; --i-font-family: Georgia,serif;
        }
        [data-ips-scheme="dark"] { --i-background_1: #112233; --i-color_text: #fff; }
        @import "https://example.invalid/test.css";
        .untrusted { background:url(https://example.invalid/bg.png); }
        CSS;
    $design=$read('css',$css);
    $colors=$design['palette'];
    check($colors['light']===['base'=>'#ffffff','paper'=>'#f0f4f8','ink'=>'#122233','accent'=>'#264b80','button'=>'#0000ff'],'theme CSS tokens, references, RGB and HSL');
    check($colors['dark']['base']==='#112233' && $colors['dark']['ink']==='#ffffff','theme dark mode');
    check($colors['width']===1320 && $colors['radius']===18 && $colors['font']==='serif','theme options');
    check(!str_contains(json_encode($design),'example.invalid') && !str_contains(paletteCss($colors),'url('),'no foreign stylesheet content');
    $manifest=json_encode(['theme'=>['name'=>'Ocean'], 'settings'=>[
        ['key'=>'body_background','value'=>'#fff','dark_value'=>'#123'],
        ['key'=>'text_color','value'=>'#eee'],['key'=>'density','value'=>'compact'],
        ['key'=>'header_logo','value'=>'images/mark.svg'],['key'=>'banner','value'=>'https://example.invalid/banner.png']
    ],'colors'=>['light'=>['primary_button'=>[10,11,12]]],
        'templates'=>['color_link'=>'#010203'],'js'=>['text_color'=>'#333'],'font'=>'url(https://example.invalid/font)'
    ],JSON_THROW_ON_ERROR);
    $json=$read('json',$manifest);
    check($json['name']==='Ocean' && $json['palette']['dark']['base']==='#112233' && $json['palette']['light']['button']==='#0a0b0c','theme JSON settings');
    check(in_array('light.ink',$json['adjusted'],true) && checkedPalette($json['palette'])===$json['palette'],'low-contrast colors repaired and reported');
    check(!$json['art'] && !isset($json['palette']['font']) && $json['palette']['density']==='compact','remote assets omitted');
    check(!in_array('light.accent',$json['mapped'],true),'template metadata skipped');
    $custom=$read('json','{"options":{"font_size":"18px","line_height":"165%","button_radius":26,"avatar_radius":"0%"}}');
    foreach (['font_size'=>18,'line_height'=>165,'button_radius'=>26,'avatar_radius'=>0] as $key=>$n)
        check($custom['palette'][$key]===$n,'Theme import of '.$key);
    rejects(fn()=>$read('json','{"font_size":"48px","line_height":"100px","avatar_radius":"60%","button_radius":"10%"}'),'No supported');
    rejects(fn()=>$read('json','{"colors":'),'JSON');
    rejects(fn()=>$read('json','{"custom":true}'),'No supported');
    rejects(fn()=>$read('css',':root {--logo:url(https://example.invalid/logo.svg);--ink:var(--ink)}'),'No supported');
    rejects(fn()=>$read('css',str_repeat(' ',4194305)),'4 MiB');
    rejects(fn()=>$read('json',str_repeat('[',26).str_repeat(']',26)),'JSON');
    rejects(fn()=>$read('json',"{\x00}"),'UTF-8');
    rejects(fn()=>$read('json','{"logo":"data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" onload="untrusted"/>').'"}'),'SVG');
    $picture='<svg xmlns="http://www.w3.org/2000/svg"><circle r="5"/></svg>';
    $art='data:image/svg+xml;base64,'.base64_encode($picture);
    if (class_exists(XMLReader::class)) {
        $xml='<theme name="Tide"><settings><setting key="bodyBackground" value="#fefefe" dark_value="#101426"/>'
            .'<setting name="link"><![CDATA[#224488]]></setting><setting><key>border_radius</key><value>7px</value></setting>'
            .'</settings><template><setting name="width">1250</setting></template>'
            .'<resource name="logo.svg" encoding="base64">'.base64_encode($picture).'</resource></theme>';
        $result=$read('xml',$xml);
        check($result['palette']['light']['base']==='#fefefe' && $result['palette']['dark']['base']==='#101426' && $result['palette']['radius']===7,'theme XML attribute and nested settings');
        check($result['palette']['light']['accent']==='#224488' && !isset($result['palette']['width']) && $result['art']['logo']===$art,'theme CDATA, artwork and template isolation');
        rejects(fn()=>$read('xml','<!DOCTYPE t [<!ENTITY x SYSTEM "file:///never">]><t>&x;</t>'),'entities');
        rejects(fn()=>$read('xml','<theme><setting key="base">#fff</theme>'),'XML');
        rejects(fn()=>$read('xml','<?xml-stylesheet href="https://example.invalid/"?><theme/>'),'processing instructions');
    }
    $package=$dir.'/theme.json';
    file_put_contents($package,$manifest);
    if (class_exists(ZipArchive::class)) {
        $archive=$dir.'/theme.zip';
        $zip=static function(array $items,bool $link=false) use($archive): array {
            $z=new ZipArchive();
            check($z->open($archive,ZipArchive::CREATE|ZipArchive::OVERWRITE)===true,'create theme test archive');
            foreach ($items as $name=>$data) $z->addFromString($name,$data);
            if ($link) $z->setExternalAttributesIndex(0,ZipArchive::OPSYS_UNIX,0120777<<16);
            $z->close();
            return ThemeDesignReader::inspect($archive,'zip');
        };
        foreach (['../theme.css','/theme.css','C:/theme.css','a\\theme.css','x//theme.css','a/./theme.css'] as $name) {
            rejects(fn()=>$zip([$name=>$css]),'archive path');
        }
        rejects(fn()=>$zip(['a/theme.css'=>$css,'A/THEME.CSS'=>$css]),'archive path');
        rejects(fn()=>$zip(['theme.css'=>$css],true),'special files');
        rejects(fn()=>$zip(['large.css'=>str_repeat(' ',1500000)]),'expansion limit');
        rejects(fn()=>$zip(['logo.png'=>'fake']),'Invalid image');
        rejects(fn()=>$zip(['templates/colors.css'=>$css,'x.php'=>"\x00",'script.js'=>'ignored']),'No supported');
        $z=$zip(['export/design.json'=>$manifest,'export/images/mark.svg'=>$picture,'export/banner.svg'=>$picture,
            'export/x.php'=>"\x00",'export/templates/unsafe.xml'=>"\x00",'export/custom.css'=>$css]);
        check($z['art']===['logo'=>$art,'banner'=>$art] && $z['name']==='Ocean','ZIP reference and named art');
        check($z['palette']['light']['button']==='#0a0b0c' && $z['palette']['width']===1320,'explicit settings override CSS defaults');
        $package=$archive;
    }
    $password=bin2hex(random_bytes(18));
    putenv('CX_DATA='.$dir.'/imported-theme');
    putenv('CX_PASSWORD='.$password);
    child(['install','owner@example.test','Owner','Import fixtures']);
    $db=connect();
    add('users',['name'=>'Reader','email'=>'reader@example.test','joined'=>time(),'password'=>passwordFor($password)]);
    withServer($dir,function(string $base) use($password,$package,$art): void {
        $upload=['theme_package'=>new CURLFile($package,'application/octet-stream',basename($package))];
        $owner=new TestClient($base);$reader=new TestClient($base);$guest=new TestClient($base);
        foreach (['owner'=>$owner,'reader'=>$reader] as $who=>$client) {
            $client->request('?p=login');
            $client->action('login',['email'=>$who.'@example.test','password'=>$password]);
            $client->request();
        }
        $before=value('SELECT count(*) FROM themes');
        $default=setting('default_theme');
        $guest->request();
        $guest->action('theme-inspect',$upload,403);
        $reader->action('theme-inspect',$upload,403);
        $owner->request('',['action'=>'theme-inspect','csrf'=>'wrong']+$upload,403);
        $owner->action('theme-inspect',[],422);
        $review=static function() use ($owner,$upload): string {
            $owner->action('theme-inspect',$upload);
            $html=$owner->request('?p=appearance');
            check(str_contains($html,'Review design') && preg_match('/name="theme_token" value="([0-9a-f]{48})"/',$html,$m),'administrator reviews import');
            return $m[1];
        };
        $first=$review();
        $owner->action('theme-cancel',['theme_token'=>$first]);
        check(!str_contains($owner->request('?p=appearance'),'name="theme_token"'),'discard review');
        $second=$review();
        check(value('SELECT count(*) FROM themes')===$before,'dry run has no database writes to themes');
        $data=['theme_token'=>$second,'theme_name'=>'Imported Ocean','layout'=>'midnight'];
        $reader->action('theme-import',$data,403);
        $owner->action('theme-import',['theme_token'=>$first]+$data,409);
        $owner->action('theme-import',['theme_name'=>'Classic']+$data,422);
        $owner->action('theme-import',$data);
        $id=value('SELECT id FROM themes WHERE name=?',['Imported Ocean']);
        check($id && !value('SELECT enabled FROM themes WHERE id=?',[$id]) && setting('default_theme')===$default,'import stays private and site default stays unchanged');
        $guest->request('?p=theme-css&id='.$id,null,404);
        $reader->request('?p=home&preview_theme='.$id);
        $owner->action('theme-import',$data,409);
        check(str_contains($owner->request('?p=appearance&id='.$id),'Customize Imported Ocean'),'import is editable');
        check(str_contains($owner->request('?p=theme-css&id='.$id),'--button:#0a0b0c'),'generated theme stylesheet');
        if (str_ends_with($package,'.zip')) {
            $guest->request('?p=art&theme='.$id.'&slot=logo',null,404);
            check('data:image/svg+xml;base64,'.base64_encode($owner->request('?p=art&theme='.$id.'&slot=logo'))===$art,'checked artwork preview');
        }
    });
    $db=null;
    echo "Theme data import and private review passed.\n";
}
