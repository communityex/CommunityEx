<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/ForumTheme.php';

function forumThemeTests(string $dir): void {
    global $db;
    $old=$db??null;
    $previous=getenv('CX_DATA');
    try {
        putenv('CX_DATA='.$dir.'/private');
        $root=$dir.'/source';
        mkdir($root.'/styles/coast/theme',0700,true);
        $root=realpath($root);
        $db=connect(true,':memory:');
        add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
        $initial=setting('default_theme');
        $count=value('SELECT COUNT(*) FROM themes');
        $input=$root.'/styles/coast/theme/stylesheet.css';
        $make=static function() use($root): PhpbbTheme {
            $style=new PhpbbTheme();
            $style->setting('default_style','5');
            $row=$style->reader('source_styles','source_');
            $row(['style_id'=>'5','style_name'=>'Port &amp; Coast','style_path'=>'coast','style_active'=>'1']);
            $row(['style_id'=>'6','style_name'=>'Traversal','style_path'=>'../coast','style_active'=>'1']);
            $row(['style_id'=>'7','style_name'=>'Inactive','style_path'=>'coast','style_active'=>'0']);
            return $style;
        };
        $css='@import url(https://example.test/ignored.css); body{background:#f6fdfc;color:#102d36}'.
            'a{color:#006654} .site_logo{background-image:url(https://example.test/logo.png)}';
        file_put_contents($input,$css);
        $style=$make();
        $key=$style->prepare($root);
        $before=atomic(fn()=>$style->save('phpbb',false,true),true);
        check($before['activated'] && $before['defaultName']==='Port & Coast' && $before['themes']===1
            && $before['logos']===0 && $before['palette']['light']['accent']==='#006654','phpBB active style and local-only artwork');
        check($count===value('SELECT COUNT(*) FROM themes') && $initial===setting('default_theme'),'Style preview rolls back');
        file_put_contents($input,$css."\n/* edit after preview */");
        check($make()->prepare($root)!==$key,'A local stylesheet change invalidates the review even when colors match');
        $missing=$make();
        $missing->prepare(null);
        $before=atomic(fn()=>$missing->save('phpbb',false,true),true);
        check(!$before['activated'] && !$before['themes'],'phpBB without files does not invent a theme');
        $mybb=new MybbTheme();
        $styles=$mybb->reader('mt_themestylesheets','mt_');
        $theme=$mybb->reader('mt_themes','mt_');
        foreach (['2'=>'all','3'=>'4'] as $id=>$groups) {
            $styles(['tid'=>(string)$id,'name'=>'global.css','stylesheet'=>$css.' .thead{background:#175544}']);
            $theme(['tid'=>(string)$id,'def'=>$id===2?'1':'0','pid'=>'1','allowedgroups'=>$groups,
                'name'=>'Garden '.$id,'properties'=>'s:4:"logo";s:20:"images/../secret.png";']);
        }
        $mybb->prepare($root);
        $converted=atomic(fn()=>$mybb->save('mybb',true,false));
        check(!$converted['activated'] && $converted['themes']===1 && !$converted['logos']
            && $converted['palette']['light']['button']==='#175544','MyBB private review, restricted style and local logo validation');
        check(setting('default_theme')===$initial && !value("SELECT 1 FROM themes WHERE name='Garden 3' OR (name='Garden 2' AND enabled=1)"),
            'Only public source styles are eligible and activation is optional');
        check(!str_contains(json_encode(rows('SELECT palette FROM themes')),'example.test'),'No source stylesheet or external URL in palettes');
        $inherit=new MybbTheme();
        $importRow=$inherit->reader('mt_themes','mt_');
        foreach ([4=>1,5=>4,6=>7,7=>6,8=>9,9=>1,1=>0] as $id=>$parent) {
            $importRow(['tid'=>(string)$id,'def'=>$id===5?'1':'0','pid'=>(string)$parent,
                'allowedgroups'=>$id===9?'4':'all','name'=>'Child '.$id]);
        }
        $sheet=$inherit->reader('mt_themestylesheets','mt_');
        $sheet(['tid'=>'1','name'=>'global.css','stylesheet'=>$css]);
        $sheet(['tid'=>'9','name'=>'global.css','stylesheet'=>'a{color:#990000}']);
        $inherit->prepare(null);
        $result=atomic(fn()=>$inherit->save('mybb',false,true),true);
        check($result['themes']===2 && $result['defaultName']==='Child 5' &&
            $result['palette']['light']['accent']==='#006654','MyBB inherited styles exclude cycles and restricted parents');
        check($result['invalidParents']===3 && $result['inheritedThemes']===2,'unresolved parents and inherited designs are counted separately');

        $base=$root.'/styles/harbour/theme';
        mkdir($base.'/images/brand',0700,true);
        mkdir($root.'/images/harbour',0700,true);
        $parentSheet=$base.'/colours.css';
        file_put_contents($parentSheet,'body{background:#fdfdfd;color:#132b39;font-size:17px;line-height:1.6}'.
            '.button{border-radius:14px} .avatar img{border-radius:25%} a{color:#900}'.
            '.site_logo {background:url("./images/brand/mark.png?v=2") no-repeat}'.
            '.headerbar{background-image:url(images/header.png)}');
        file_put_contents($input,'a{color:#005c6e} #wrap{max-width:1320px}');
        $makeFamily=static function(string $parent='0'):PhpbbTheme {
            $theme=new PhpbbTheme();
            $theme->setting('default_style','11');
            $rows=$theme->reader('styles','');
            foreach ([10=>['harbour',$parent],11=>['coast','10']] as $n=>[$folder,$source])
                $rows(['style_id'=>(string)$n,'style_active'=>'1','style_name'=>'Style '.$n,'style_path'=>$folder,'style_parent_id'=>$source]);
            return $theme;
        };
        $family=$makeFamily();
        $digest=$family->prepare($root);
        $preview=atomic(fn()=>$family->save('phpbb',false,true),true);
        $p=$preview['palette'];
        check($preview['inheritedThemes']===1 && $p['light']['ink']==='#132b39' && $p['light']['accent']==='#005c6e'
            && $p['width']===1320,'phpBB combines child overrides with active parent values');
        check($p['font_size']===17 && $p['line_height']===160 && $p['button_radius']===14 && $p['avatar_radius']===25,
            'forum CSS measurements map to the theme editor');
        check(!$preview['defaultLogo'] && $preview['logosUnavailable']>0 && in_array('light.accent',$preview['matched'],true),
            'preview distinguishes unmatched local art and verified source colours');
        $cycle=$makeFamily('11');
        $cycle->prepare($root);
        $preview=atomic(fn()=>$cycle->save('phpbb',false,true),true);
        check($preview['invalidParents']===2 && !$preview['inheritedThemes'] && !isset($preview['palette']['font_size']),
            'cycles retain only direct child settings');
        if (galleryGdReady()) {
            $image=imagecreatetruecolor(112,40);
            imagefill($image,0,0,0x123456);
            foreach ([$base.'/images/brand/mark.png',$base.'/images/header.png',$root.'/images/harbour/mark.png'] as $path)
                imagepng($image,$path);
            $family=$makeFamily();
            check($family->prepare($root)!==$digest,'adding a previously missing image invalidates the theme review');
            $preview=atomic(fn()=>$family->save('phpbb',false,true),true);
            check($preview['defaultLogo'] && $preview['banner'],'phpBB inherits local logo and masthead in their declaring folder');
            $probe=static function(string $logo,string $allowed='all') use($root):array {
                $reader=new MybbTheme();
                $reader->setting('bburl','https://example.test/forum');
                $rows=$reader->reader('themes','');
                $rows(['tid'=>'1','pid'=>'0','allowedgroups'=>$allowed,'properties'=>serialize(['logo'=>$logo,'imgdir'=>'images/harbour'])]);
                $rows(['tid'=>'21','pid'=>'1','def'=>'1','allowedgroups'=>'all','name'=>'Ink &amp; Slate']);
                $sheet=$reader->reader('themestylesheets','');
                $sheet(['tid'=>'21','name'=>'global.css','stylesheet'=>'a{color:#005c6e}']);
                $reader->prepare($root);
                return atomic(fn()=>$reader->save('mybb',false,true),true);
            };
            $matched=$probe('https://example.test/forum/images/harbour/mark.png?v=2');
            check($matched['defaultName']==='Ink & Slate' && $matched['defaultLogo'] && $matched['inheritedThemes']===1,
                'MyBB resolves same-forum URLs locally even with an overriding stylesheet');
            check($probe('{$theme[\'imgdir\']}/mark.png')['defaultLogo'],'MyBB resolves the image directory placeholder without executing a template');
            check(!$probe('https://other.test/forum/images/harbour/mark.png')['defaultLogo']
                && !$probe('images/harbour/mark.png','4')['defaultLogo'] && !$probe('../images/harbour/mark.png')['defaultLogo'],
                'MyBB rejects remote, restricted and escaping parent assets');
        }
    } finally {
        $db=$old;
        putenv($previous===false?'CX_DATA':'CX_DATA='.$previous);
    }
}
