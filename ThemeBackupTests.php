<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function themeBackupFixture(string $site,string $version,bool $gd): int {
    global $db;
    $prefix=$version==='4'?'demo_':'';
    $sql=<<<SQL
        INSERT INTO {$prefix}core_applications (app_directory,app_version) VALUES ('core','$version.1');
        INSERT INTO {$prefix}core_theme_settings_values (sv_id,sv_value) VALUES (12,'#123456'),(13,'discard value');
        INSERT INTO {$prefix}core_theme_editor_settings (setting_id,setting_key,setting_type,setting_default,setting_set_id)
            VALUES (20,'font_family','Text','Georgia',1),(21,'unrelated','text','discard this',2);
        INSERT INTO {$prefix}core_themes
            (set_id,set_parent_id,set_name,set_is_default,set_css_variables,set_logo_data,set_theme_editor_data,set_view_options)
            VALUES (1,0,'Classic',1,'{"set__i-default-scheme":"dark","set__i-color-link":"#eeeeee","set__i-color-background":"#ffffff"}',
                '{"front-dark":{"file":"brand/dark.png"},"front":"missing.png"}','{"header":{"unrelated":"discard header"}}','{}'),
                (2,1,'Weekend',0,'[{"key":"set__i-color-primary","value":"#834"}]','{}','{"colors":{"dark":{"ink":"#fafafa"}}}','{}'),
                (3,0,'Unrelated',0,'{"layout_forums_forum":"unsupported","set__i-font-size":"44px"}',
                    '{"front":"../outside.png"}','{"unrelated":"discard data"}','{}'),
                (4,4,'Archive',0,'{"width":"1270px","unrelated":"discard this too"}','{"mobile":"invalid.png"}','{}','{}'),
                (5,0,'Logo only',0,'{}','{"front":"brand/dark.png"}','{}','{}'),
                (6,0,'External',0,'{}','{"front":"https://example.test/logo.png"}','{}','{}');
        INSERT INTO {$prefix}core_theme_settings_fields (sc_id,sc_set_id,sc_key,sc_type,sc_default)
            VALUES (12,1,'button_primary','Color','#222222'),(13,1,'unrelated','Text','discard field'),
                   (14,1,'border_radius','Number','9'),(15,3,'primary','Unsupported','#555555');
        INSERT INTO {$prefix}unrelated_theme_table (id,name) VALUES (1,'discard unrelated');
        SQL;
    $file=$site.'/theme'.$version.($prefix?'.sql.gz':'.sql');
    file_put_contents($file,$prefix?gzencode($sql):$sql);
    $args=[$version,$file,$prefix];
    $root=realpath($site.'/logos');
    $initial=setting('default_theme');
    $before=value('SELECT count(*) FROM themes');
    $preview=themeBackupCommand($args);
    check($preview['sourceThemes']===6 && $preview['themes']===3 && $preview['unsupportedThemes']===3
        && $preview['logos']===0 && $preview['logosNotRequested']===6,'preview uses only supported data and never infers a logo folder');
    check($preview['invalidParents']===1 && $preview['contrastAdjustments']>0,'broken inheritance noted and contrast adjusted');
    check($before===value('SELECT count(*) FROM themes') && !value('SELECT count(*) FROM legacy'),'theme preview rolls back');
    rejects(fn()=>themeBackupCommand([$version==='4'?'5':'4',$file,$prefix]),'version mismatch');
    rejects(fn()=>themeBackupCommand([$version,$file,'other_']),'No theme records');
    rejects(fn()=>themeBackupCommand([$version,$file,'!']),'table prefix');
    rejects(fn()=>themeBackupCommand([...$args,'--logos','../invalid']),'absolute local logo directory');
    rejects(fn()=>themeBackupCommand([...$args,'--logos',__DIR__]),'separate from the application');
    if (!$gd) rejects(fn()=>themeBackupCommand([...$args,'--logos',$root]),'Enable GD');
    $bad=$site.'/damaged.sql.gz';
    file_put_contents($bad,substr(gzencode($sql),0,-5));
    rejects(fn()=>themeBackupCommand([$version,$bad,$prefix,'--apply']),'Incomplete gzip');
    $bad=$site.'/duplicate.sql';
    file_put_contents($bad,$sql."INSERT INTO {$prefix}core_themes (set_id,set_name) VALUES (1,'duplicate');");
    rejects(fn()=>themeBackupCommand([$version,$bad,$prefix,'--apply']),'duplicate theme');
    $db->exec("CREATE TEMP TRIGGER theme_fail BEFORE INSERT ON themes WHEN NEW.name='Weekend'
        BEGIN SELECT RAISE(ABORT,'rollback test'); END");
    rejects(fn()=>themeBackupCommand([...$args,'--apply']),'rollback test');
    $db->exec('DROP TRIGGER theme_fail');
    check(value('SELECT count(*) FROM themes')===$before && !value('SELECT count(*) FROM legacy'),'late failure restores library');
    if ($gd) array_push($args,'--logos',$root);
    $result=themeBackupCommand([...$args,'--apply']);
    check($result['themes']===($gd?4:3) && $result['logos']===($gd?3:0) && !str_contains(json_encode($result),'Weekend'),
        'successful report contains counts only');
    if ($gd) check($result['logosUnavailable']===3,'invalid, outside and URL logo candidates rejected');
    $again=themeBackupCommand([...$args,'--apply']);
    check(!$again['themes'] && $again['alreadyImported']===$result['themes'],'repeat application does not duplicate records');
    $row=one("SELECT * FROM themes WHERE name='Classic (2)'");
    $child=one("SELECT * FROM themes WHERE name='Weekend'");
    $parent=json_decode($row['palette'],true);
    $colors=json_decode($child['palette'],true);
    check($parent['light']['button']==='#123456' && $parent['radius']===9 && $parent['font']==='serif'
        && paletteContrast($parent['light']['accent'],$parent['light']['paper'])>=4.5,'approved overrides and standard contrast policy');
    check($colors['light']['button']==='#883344' && $colors['dark']['ink']==='#fafafa' && $colors['radius']===9,
        'nested light and dark settings and inherited options');
    check(value("SELECT value FROM theme_fields WHERE theme=? AND name='layout'",[$row['id']])==='midnight'
        && $row['enabled']===0 && $child['enabled']===0 && setting('default_theme')===$initial,'import stays disabled and preserves the selected theme');
    check(!value("SELECT count(*) FROM theme_fields WHERE theme>? AND name NOT IN ('layout','art_logo','art_logo_key')",[$before]),
        'design fields limited to layout and validated logo');
    check(!str_contains(json_encode(rows('SELECT * FROM themes')),'discard') &&
        !str_contains(json_encode(rows('SELECT * FROM legacy')),'discard'),'unrelated data excluded');
    if ($gd) {
        $data=value("SELECT value FROM theme_fields WHERE theme=? AND name='art_logo'",[$row['id']]);
        $bytes=base64_decode(explode(',',$data,2)[1],true);
        check(getimagesizefromstring($bytes)[0]===64 && !str_contains($bytes,'discard metadata'),'logo pixels preserved and metadata removed');
        check(str_contains(file_get_contents($root.'/brand/dark.png'),'discard metadata'),'logo source unchanged');
    }
    verifyDatabase();
    return $row['id'];
}

function classicThemeBackupFixture(string $site,bool $gd): void {
    if ($gd) {
        $spacer=imagecreatetruecolor(4,12);
        imagealphablending($spacer,false);
        imagesavealpha($spacer,true);
        imagefill($spacer,0,0,imagecolorallocatealpha($spacer,0,0,0,127));
        imagepng($spacer,$site.'/logos/spacer.png');
    }
    $sql=<<<'SQL'
        INSERT INTO core_themes (set_id,set_name,set_is_default,set_skin_gen_data,set_logo_data) VALUES
            (20,'Charcoal',1,NULL,'{"front":{"url":"spacer.png"},"mobile":{"url":"brand/dark.png"}}'),
            (21,'Remote',0,NULL,'{"front":{"url":"https://example.test/logo.png"}}');
        INSERT INTO core_theme_settings_fields (sc_id,sc_set_id,sc_key,sc_type,sc_default) VALUES
            (1,20,'page_background','Color','#101318'),(2,20,'area_background','Color','#1a1e22'),
            (3,20,'text_color','Color','#c1c5c8'),(4,20,'text_dark','Color','#000000'),
            (5,20,'text_light','Color','#eeeeee'),(6,20,'area_background_light','Color','#bbbbbb'),
            (7,20,'primary_button','Color','#fac000'),(8,20,'brand_primary','Color','#002266'),
            (9,20,'sample_layout_container_max_width','Number','1260'),(10,20,'body_font','Select','Arial'),
            (11,20,'link','Color','#cadfef');
        SQL;
    $file=$site.'/classic.sql';
    file_put_contents($file,$sql);
    $root=$gd?realpath($site.'/logos'):null;
    $args=['4',$file];
    if ($root) array_push($args,'--logos',$root);
    $preview=themeBackupCommand($args);
    check($preview['themes']===1 && $preview['logos']===($gd?1:0),'v4 URL fields accept only local logo files');
    // The combined importer may read the theme tables before the version is known.
    $reader=new ThemeBackup();
    (new DumpReader())->read($file,fn($table)=>$reader->reader($table,''));
    $reader->prepare($root);
    atomic(fn()=>$reader->save('4',true));
    $id=value("SELECT id FROM themes WHERE name='Charcoal'");
    $palette=json_decode(value('SELECT palette FROM themes WHERE id=?',[$id]),true);
    check(value("SELECT value FROM theme_fields WHERE theme=? AND name='layout'",[$id])==='midnight'
        && $palette['dark']===['base'=>'#101318','paper'=>'#1a1e22','ink'=>'#c1c5c8','accent'=>'#cadfef','button'=>'#fac000']
        && $palette['width']===1260 && $palette['font']==='system','v4 primary palette and layout survive secondary shades');
    if ($gd) {
        $logo=value("SELECT value FROM theme_fields WHERE theme=? AND name='art_logo'",[$id]);
        check(getimagesizefromstring(base64_decode(explode(',',$logo,2)[1],true))[0]===64,'transparent spacer falls back to visible local logo');
        classicCoverFixture($root);
    }
}

function classicCoverFixture(string $root): void {
    $folder='monthly_2020_02/';
    ensure(mkdir($root.'/'.$folder,0700),'Cannot create cover fixture.');
    file_put_contents($root.'/'.$folder.'cover.png',galleryTestPng(640,240,'private metadata'));
    file_put_contents($root.'/'.$folder.'slide.png',galleryTestPng(480,160));
    file_put_contents($root.'/'.$folder.'icon.png',galleryTestPng(32,32));
    $probe=static function(array $values,string $version='') use($root,$folder): int {
        $reader=new ThemeBackup();
        $reader->reader('core_themes','',$version)(['set_id'=>'93','set_name'=>'Example','set_skin_gen_data'=>null,
            'set_view_options'=>'{"width":"1260px"}']);
        $field=$reader->reader('core_theme_settings_fields','',$version);
        $value=$reader->reader('core_theme_settings_values','',$version);
        foreach (['guestmessage','guestmessage_cover','slider_enable','s1i','header_background_image','navbar_image_1'] as $i=>$slot) {
            $id=(string)($i+1);
            $value(['sv_id'=>$id,'sv_value'=>$values[$i]??'']);
            $field(['sc_id'=>$id,'sc_set_id'=>'93','sc_key'=>'veilon_'.$slot,
                'sc_type'=>in_array($i,[0,2],true)?'other':'Upload','sc_default'=>$i===1?$folder.'cover.png':'']);
        }
        $reader->prepare($root);
        return atomic(function()use($reader): int {
            $reader->save('4',false);
            $data=value("SELECT f.value FROM theme_fields f JOIN legacy l ON l.local_id=f.theme
                WHERE f.name='art_banner' AND l.kind='theme-design' AND l.source_id='93'");
            if (!$data) return 0;
            $bytes=base64_decode(explode(',',$data,2)[1],true);
            check(!str_contains($bytes,'private metadata'),'v4 covers are normalized before storing');
            return getimagesizefromstring($bytes)[0];
        },true);
    };
    $cover=$folder.'cover.png';$slide=$folder.'slide.png';
    check($probe(['1',$cover,'1',$slide])===640,'autodetected v4 guest cover has priority over the first slide');
    check($probe(['1',$cover,'0','',$slide],'4')===480,'explicit v4 header has priority over the guest cover');
    check($probe(['0',$cover,'1',$slide])===480,'slider fallback requires an enabled slider');
    check($probe(['0',$cover,'0',$slide,'',$cover])===0,'disabled panels and unrelated uploads are ignored');
    check($probe(['1',$cover],'5')===0,'v4 cover fields are not mapped for v5');
    foreach (['','https://example.invalid/'.$cover,'../'.$cover,$folder.'icon.png',$folder.'cover.png?x','data:image/png;base64,AAAA'] as $unsafe)
        check($probe(['1',$unsafe])===0,'cleared, tiny or invalid cover cannot revive an old default');
}

function themeBackupTests(string $dir): void {
    global $db;
    require_once __DIR__.'/ThemeBackup.php';
    require_once __DIR__.'/GalleryTests.php';
    $previous=$db??null;
    $site=$dir.'/theme-backup-qa';
    $old=[];
    foreach (['CX_DATA','CX_HTTPS','CX_LOCAL_ONLY','CX_CAPTCHA_MODE','CX_CHALLENGE_LOGIN'] as $key) {
        $old[$key]=getenv($key);
        putenv($key);
    }
    try {
        ensure(mkdir($site.'/private',0700,true) && mkdir($site.'/logos/brand',0700,true),'Cannot create theme fixture.');
        putenv('CX_DATA='.$site.'/private');
        putenv('CX_LOCAL_ONLY=1');
        putenv('CX_CAPTCHA_MODE=off');
        $gd=galleryGdReady();
        file_put_contents($site.'/logos/brand/dark.png',galleryTestPng(64,40,'discard metadata'));
        file_put_contents($site.'/outside.png',galleryTestPng(40,40));
        file_put_contents($site.'/logos/invalid.png','Invalid image');
        foreach (['4','5'] as $version) {
            $db=connect(true,$version==='4'?$site.'/earlier.sqlite':null);
            $id=themeBackupFixture($site,$version,$gd);
            if ($version==='4') classicThemeBackupFixture($site,$gd);
        }
        $password=bin2hex(random_bytes(20));
        $hash=passwordFor($password);
        foreach (['admin','member'] as $role)
            add('users',['name'=>$role,'role'=>$role,'joined'=>1,'email'=>$role.'@example.test','password'=>$hash]);
        withServer($site,static function(string $base) use($password,$id,$gd) {
            $css='?p=theme-css&id='.$id;
            $logo='?p=art&theme='.$id.'&slot=logo';
            foreach (['guest','member','admin'] as $role) {
                $actor=new TestClient($base);
                if ($role!=='guest') {
                    $actor->request('?p=login');
                    $actor->action('login',['email'=>$role.'@example.test','password'=>$password]);
                }
                if ($role==='admin') {
                    check(str_contains($actor->request('?p=appearance&id='.$id),'Classic (2)'),'administrator can review draft');
                    check(str_contains($actor->request($css),'--button:#123456'),'only generated palette CSS is served');
                    if ($gd) check(getimagesizefromstring($actor->request($logo))[0]===64,'administrator can preview the normalized logo');
                } else {
                    $actor->request($css,null,404);
                    $actor->request($logo,null,404);
                }
            }
        });
        echo 'Private theme transfer, inheritance and access checks passed. '.($gd?'Logo normalization passed.':'Missing GD handled.').PHP_EOL;
    } finally {
        $db=$previous;
        foreach ($old as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-theme-backup-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create isolated test folder.');
    try {
        themeBackupTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
