<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/ThemePalette.php';

function themeLibraryTests(string $dir): void {
    global $db;
    $previous=$db??null;
    $site=$dir.'/library-'.bin2hex(random_bytes(8));
    ensure(mkdir($site.'/private',0700,true),'Cannot create the theme library fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off',
              'CX_CHALLENGE_LOGIN'=>null,'CX_UPLOADS'=>null,'CX_DOWNLOADS'=>null,'CX_SCREENSHOTS'=>null,
              'CX_ATTACHMENT_DIR'=>null] as $key=>$val) {
        $restore[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $password=bin2hex(random_bytes(18));
        add('users',['name'=>'Owner','role'=>'admin','email'=>'owner@example.test','password'=>passwordFor($password),'joined'=>time()]);
        $palette=checkedPalette(palettePresets()['Harbor']+['density'=>'compact','radius'=>0]);
        $id=add('themes',['name'=>'Coast & <islands>','palette'=>json_encode($palette,JSON_THROW_ON_ERROR)]);
        add('theme_fields',['theme'=>$id,'name'=>'layout','value'=>'midnight']);
        withServer($site,static function(string $origin) use ($password,$id,$palette): void {
            $guest=new TestClient($origin);
            $guest->request('?p=appearance',null,403);
            $owner=new TestClient($origin);
            $owner->request('?p=login');
            $owner->action('login',['email'=>'owner@example.test','password'=>$password]);
            $url='?p=appearance&id='.$id;
            $page=$owner->request($url);
            check(str_contains($page,'href="#theme-import"') && str_contains($page,'id="theme-import"') &&
                str_contains($page,'href="#customize"'),'Library links reach import and customization');
            check(substr_count($page,'class="theme-pair"')===4 && substr_count($page,'data-status="default"')===1 &&
                substr_count($page,'data-status="available"')===2 && substr_count($page,'data-status="hidden"')===1,
                'Default, available and hidden appearances have separate previews');
            $tile=static function(string $page) use($id): string {
                $found=preg_match('~<article [^>]*aria-labelledby="theme-name-'.$id.'".*?</article>~s',$page,$m);
                check($found===1,'Selected theme tile');
                return $m[0];
            };
            $card=$tile($page);
            check(str_contains($card,'Coast &amp; &lt;islands&gt;') && !str_contains($card,'<islands>') &&
                !str_contains($card,'style=') && substr_count($card,'viewBox="0 0 208 142"')===2,
                'Escaped title and two declarative color previews');
            foreach (['light','dark'] as $mode) {
                foreach ($palette[$mode] as $key=>$color) {
                    check(str_contains($card,'fill="'.$color.'"'),"Preview uses stored $mode $key");
                }
            }
            check(str_contains($card,'?p=home&amp;preview_theme='.$id) && str_contains($card,'?p=appearance&amp;id='.$id.'#customize'),
                'Full preview and edit target the selected theme');
            check(substr_count($card,'name="revision" value="1"')===3 && substr_count($card,'name="csrf" value="'.$owner->csrf.'"')===3,
                'Each management action carries the concurrency and CSRF tokens');
            $owner->action('theme-toggle',['id'=>$id,'revision'=>1]);
            $active=$tile($owner->request($url));
            check(str_contains($active,'data-status="available"') && str_contains($active,'>Hide</button>'),'Publishing updates the tile');
            $owner->action('theme-default',['id'=>$id,'revision'=>2]);
            $current=$tile($owner->request($url));
            check(str_contains($current,'data-status="default"') && !str_contains($current,'value="theme-toggle"') &&
                str_contains($current,'value="theme-copy"'),'The default may be copied but cannot be hidden');
            $owner->action('theme-copy',['id'=>$id,'revision'=>3,'theme_name'=>'Coast draft']);
            check(value("SELECT enabled FROM themes WHERE name='Coast draft'")===0 &&
                !str_contains($guest->request(),'Coast draft'),'Copies stay hidden from visitors');
        });
        echo "Theme library preview and management checks passed.\n";
    } finally {
        $db=$previous;
        foreach ($restore as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-library-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create a temporary theme fixture.');
    try {
        themeLibraryTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
