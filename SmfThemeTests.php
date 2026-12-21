<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/SmfTheme.php';

function smfThemeTests(string $dir): void {
    global $db;
    $old=$db??null;$oldData=getenv('CX_DATA');
    try {
        putenv('CX_DATA='.$dir.'/private');
        $root=$dir.'/forum';$skin=$root.'/Themes/Orbit';
        mkdir($skin.'/css',0700,true);
        mkdir($skin.'/images/custom',0700,true);
        mkdir($root.'/Themes/Legacy/images',0700,true);
        $root=realpath($root);
        $gd=galleryGdReady();
        if ($gd) foreach ([$skin.'/images/logo.png'=>50,$root.'/Themes/Legacy/images/brand.png'=>60,
            $skin.'/images/custom/header.png'=>140] as $file=>$width) {
            $image=imagecreatetruecolor($width,32);
            imagefill($image,0,0,imagecolorallocate($image,45,108,198));
            imagepng($image,$file);
            file_put_contents($file,'discard-marker',FILE_APPEND);
        }
        $css=<<<'CSS'
            @import url("https://invalid.example/style.css");
            body { background: #101627; color: #dedede; font: 12px/140% Arial, sans-serif; }
            .windowbg { background-color: #1a2334; }
            a:link, a:visited { color:#91d7ff; }
            .catbg { background:#124fed; }
            #wrapper { max-width: 1210px; }
            div.header_back { background:url(../images/custom/header.png) no-repeat center; }
            div.header_back:before { background:url(../images/custom/unrelated.png); }
            .unrecognized { color: expression(discard-marker); }
            CSS;
        file_put_contents($skin.'/css/index.css',$css);
        file_put_contents($skin.'/index.template.php','<?php throw new Exception("discard-marker");');
        $sql=<<<'SQL'
            INSERT INTO old_settings (variable,value) VALUES
                ('theme_guests','9'),('theme_default','1'),('knownThemes','1,3,9'),('theme_allow','0'),
                ('smfVersion','2.0.19'),('irrelevant','discard-marker');
            INSERT INTO old_themes (id_member,id_theme,variable,value) VALUES
                (0,1,'name','Classic'),(0,1,'text_color','#242424'),(0,1,'theme_width','1150'),
                (0,3,'name','Legacy'),(0,3,'theme_dir','/old/forum/Themes/Legacy'),
                (0,9,'name','Orbit &amp; Sky'),(0,9,'theme_url','https://forum.example/board/Themes/Orbit'),
                (0,9,'theme_dir','/old/forum/Themes/Orbit'),(0,9,'link_color','#9fe'),
                (0,9,'header_logo_url','https://forum.example/board/Themes/Legacy/images/brand.png'),
                (0,9,'template','discard-marker'),(7,9,'name','discard-marker'),(-1,9,'link_color','#000');
            INSERT INTO old_membergroups (id_group,group_name) VALUES (3,'Regulars');
            INSERT INTO old_members (id_member,member_name,real_name,id_group,date_registered,is_activated)
                VALUES (7,'visitor','Visitor',3,100,1);
            INSERT INTO old_categories (id_cat,name,cat_order) VALUES (4,'Category',1);
            INSERT INTO old_boards (id_board,id_cat,id_parent,name,description,board_order,redirect)
                VALUES (2,4,0,'General','Forum',1,'');
            INSERT INTO old_topics (id_topic,id_board,id_first_msg,locked,is_sticky,num_views,approved,id_redirect_topic)
                VALUES (3,2,15,0,0,1,1,0);
            INSERT INTO old_messages (id_msg,id_topic,id_member,poster_name,poster_time,subject,body,modified_time,approved)
                VALUES (15,3,7,'Visitor',101,'Hello','SMF test',0,1);
            SQL;
        $input=$dir.'/old.sql.gz';file_put_contents($input,gzencode($sql));
        $t=new SmfTheme();
        $snap=$dir.'/snapshot';
        (new OtherForums('smf','old_',null,$t))->convert($input,$snap);
        $key=$t->prepare($root,hash('sha256',$sql));
        $db=connect(true,':memory:');
        add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
        $initial=setting('default_theme');
        $total=value('SELECT count(*) FROM themes');
        add('theme_choices',['user'=>1,'theme'=>(int)$initial]);
        $preview=(new Migrator())->run($snap,true,null,fn()=>$t->save('smf',false,true))['extras'];
        check($preview['activated'] && $preview['defaultName']==='Orbit & Sky' && $preview['layout']==='midnight',
            'guest theme wins over default and individual overrides');
        check($preview['palette']['dark']['accent']==='#99ffee' && $preview['palette']['dark']['base']==='#101627'
            && $preview['palette']['width']===1210 && $preview['palette']['font']==='system','CSS data and SQL precedence');
        check((bool)$preview['banner']===$gd && (bool)$preview['logos']===$gd,'optional GD artwork');
        check($total===value('SELECT count(*) FROM themes') && $initial===setting('default_theme'),'combined preview rolled back');
        (new Migrator())->run($snap,false);
        $args=[$input,'old_','--root',$root,'--snapshot',$snap,'--activate'];
        $before=smfThemeCommand($args);
        check($before['themeDigest']===$key && setting('default_theme')===$initial,'CLI preview matches combined preview');
        rejects(fn()=>smfThemeCommand([$input,'wrong_']),'original SMF SQL backup');
        rejects(fn()=>smfThemeCommand([...$args,'--activate']),'repeated');
        file_put_contents($skin.'/css/index.css',$css."\nbody { color: #eeeeee; }");
        rejects(fn()=>smfThemeCommand([...$args,'--apply','--digest',$key]),'design changed');
        file_put_contents($skin.'/css/index.css',$css);
        query("DELETE FROM import_password_sources");
        rejects(fn()=>(new SmfTheme())->run($input,'old_',$root,true),'original SMF SQL backup');
        $changed=$dir.'/other.sql';file_put_contents($changed,$sql."\n");
        rejects(fn()=>(new SmfTheme())->run($changed,'old_',$root,true,true,null,$snap),'original SMF SQL backup');
        $result=smfThemeCommand([...$args,'--apply','--digest',$key]);
        check($result['activated'] && setting('default_theme')!==$initial && setting('layout')==='midnight','selected theme activated');
        check((int)value('SELECT theme FROM theme_choices WHERE user=1')===(int)$initial &&
            (int)value('SELECT enabled FROM themes WHERE id=?',[$initial])===1,'member choice preserved');
        check(!str_contains(json_encode(rows("SELECT original FROM legacy WHERE kind='smf-theme'")),'discard-marker') &&
            !str_contains(json_encode($result),'invalid.example'),'no source styles or unknown settings in public data');
        if ($gd) {
            $logo=base64_decode(explode(',',setting('art_logo'),2)[1],true);
            check(getimagesizefromstring($logo)[0]===60 && !str_contains($logo,'discard-marker'),'verified sibling logo, metadata removed');
            check(getimagesizefromstring(base64_decode(explode(',',setting('art_banner'),2)[1],true))[0]===140,'local header asset');
        }
        $again=smfThemeCommand([...$args,'--apply']);
        check(!$again['themes'] && $again['alreadyImported']===$result['themes'],'no duplicates');
        foreach (['../secret.png','/assets/../../secret.png','images/%2e%2e/logo.png','file:///images/logo.png',
            'https://wrong.example/board/Themes/Orbit/images/logo.png','https://x@forum.example/board/Themes/Orbit/images/logo.png',
            'https://forum.example/board/Themes/Unregistered/images/logo.png','images/other.php.png'] as $url) {
            $unsafe=new SmfTheme();$unsafe->setting('theme_guests','9');
            foreach (['theme_url'=>'https://forum.example/board/Themes/Orbit','header_logo_url'=>$url] as $k=>$v)
                $unsafe->themeRow(['id_member'=>'0','id_theme'=>'9','variable'=>$k,'value'=>$v]);
            $unsafe->prepare($root);
            $x=atomic(fn()=>$unsafe->save('smf',false,true),true);
            check($x['logosUnavailable']===1,'unsafe logo rejected');
        }
        rejects(fn()=>(new SmfTheme())->prepare($root.'/Themes/..'),'without traversal');
        $db=connect(true,':memory:');
        $initial=setting('default_theme');
        $unselected=new SmfTheme();
        $unselected->setting('theme_guests','1');
        $unselected->themeRow(['id_theme'=>1,'id_member'=>0,'variable'=>'link_color','value'=>'#ccc']);
        $unselected->prepare(null);
        $private=atomic(fn()=>$unselected->save('smf',true,false));
        check(!$private['activated'] && $private['contrastAdjustments']>0 && setting('default_theme')===$initial,'private import and contrast adjustment');
    } finally {
        $db=$old;
        putenv($oldData===false?'CX_DATA':'CX_DATA='.$oldData);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-smf-theme-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create isolated test folder.');
    try {
        smfThemeTests($dir);
        echo "PASS $checks SMF theme checks.\n";
    } finally {clearTestDir($dir);}
}
