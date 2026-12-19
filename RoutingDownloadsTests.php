<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/RoutingDownloads.php';

function routingDownloadsTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/routing-'.bin2hex(random_bytes(8));
    ensure(mkdir($site,0700),'Cannot create routing fixture.');
    $vars=[];
    foreach (['CX_DATA'=>$site,'CX_DB_DRIVER'=>'sqlite','CX_HTTPS'=>null,'CX_LOCAL_ONLY'=>'1',
        'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null,'CX_SECURITY_PROFILE'=>'standard'] as $name=>$value) {
        $vars[$name]=getenv($name);
        putenv($value===null?$name:$name.'='.$value);
    }
    try {
        $files=['apache'=>'communityex-apache.htaccess','nginx'=>'communityex-nginx.conf'];
        $base='/Forum_2/v.1-qa/';
        foreach (['index.php','//index.php','/../index.php','/.hidden/index.php','/bad name/index.php',
            '/test%20site/index.php','/a;/index.php',"/a\n/index.php",'/app/other.php','/index.php/jump',[]] as $bad) {
            rejects(static fn()=>RoutingDownloads::configuration('apache',['SCRIPT_NAME'=>$bad]),'Page not found');
        }
        rejects(static fn()=>RoutingDownloads::configuration('other',['SCRIPT_NAME'=>'/index.php']),'Unknown routing');
        foreach (array_keys($files) as $type) {
            $script=['SCRIPT_NAME'=>$base.'index.php'];
            $text=RoutingDownloads::configuration($type,$script);
            check($text===RoutingDownloads::configuration($type,$script+['HTTP_HOST'=>'ignored.example.test',
                'HTTP_X_FORWARDED_PREFIX'=>'/wrong/','SERVER_NAME'=>'ignored','REQUEST_URI'=>'/other/?secret=abc',
                'DOCUMENT_ROOT'=>'/tmp/private','PHP_AUTH_PW'=>'private']),'only the validated mount affects output');
            if ($type==='apache') {
                check(str_contains($text,"RewriteBase $base\n") && str_contains($text,'RewriteCond %{REQUEST_FILENAME} !-f')
                    && str_contains($text,'RewriteCond %{REQUEST_FILENAME} !-d') && str_ends_with($text,"RewriteRule ^ index.php [END]\n"),
                    'Apache uses a relative entry point and preserves existing files and directories');
            } else {
                check(str_contains($text,'location '.$base.' {') && str_contains($text,'try_files $uri $uri/ '.$base.'index.php$is_args$args;'),
                    'Nginx preserves existing files, directories, installation path and query arguments');
            }
        }
        $db=connect(true);
        $password=bin2hex(random_bytes(20));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Reader'=>'member','Helper'=>'moderator'] as $name=>$role)
            add('users',['name'=>$name,'role'=>$role,'joined'=>1,'email'=>strtolower($name).'@example.test','password'=>$hash]);
        configure('title','Routing test');
        configure('seo_url','https://unrelated.example.test/elsewhere/');
        configure('friendly_urls','0');
        $public=scandir(__DIR__.'/public');
        $nested=$site.'/nested-router.php';
        file_put_contents($nested,"<?php \$_SERVER['SCRIPT_NAME']=".var_export($base.'index.php',true)."; unset(\$_SERVER['PATH_INFO']); require ".var_export(__DIR__.'/public/index.php',true).";\n");
        foreach (['/'=>__DIR__.'/router.php',$base=>$nested] as $mount=>$router) {
            withServer($site,static function(string $origin)use($mount,$password,$files):void {
                $url=$origin.rtrim($mount,'/');
                $login=static function(string $name)use($url,$password):TestClient {
                    $c=new TestClient($url,false);
                    $c->request('?p=login');
                    $c->action('login',['email'=>$name.'@example.test','password'=>$password]);
                    return $c;
                };
                $link='?p=general&routing=';
                $guest=new TestClient($url);
                foreach ([$guest,$login('reader'),$login('helper')] as $c) {
                    foreach (array_keys($files) as $type) {
                        $c->request($link.$type,null,403);
                        check(stripos($c->headers,'Content-Disposition:')===false,'no rules for guests, members or moderators');
                    }
                }
                $owner=$login('owner');
                $prompt=$owner->request($link.'apache');
                check(str_contains($prompt,'value="admin-unlock"') && stripos($owner->headers,'Content-Disposition:')===false,
                    'forum login alone cannot fetch routing files');
                $owner->unlockAdmin($password);
                $admin=$owner->request('?p=general');
                check(str_contains($admin,'<code>'.$mount.'</code>') && str_contains($admin,'href="./forums/"')
                    && str_contains($admin,'nginx -t'),'detected path and verification instructions');
                foreach ($files as $type=>$name) {
                    check(str_contains($admin,'?p=general&amp;routing='.$type.'" download'),'download link '.$type);
                    $body=$owner->request($link.$type);
                    $headers=strtolower($owner->headers);
                    check(str_contains($headers,'content-type: text/plain; charset=utf-8')
                        && str_contains($headers,'content-disposition: attachment; filename="'.$name.'"')
                        && str_contains($headers,'x-content-type-options: nosniff') && str_contains($headers,'no-store'),'attachment headers '.$type);
                    check($body===RoutingDownloads::configuration($type,['SCRIPT_NAME'=>$mount.'index.php'])
                        && !str_contains($body,'unrelated.example.test') && !str_contains($body,$password),'exact read-only routing content '.$type);
                }
                check(setting('friendly_urls')==='0','downloads preserve URL setting');
                foreach (['','other','apache&mount=other','apache%0A','apache%2Findex.php'] as $invalid)
                    $owner->request($link.$invalid,null,404);
                $owner->request('?p=general&routing[]=apache',null,404);
                $probe=$owner->request('forums/');
                check(str_contains($probe,'Friendly URL check passed.') && str_contains($owner->headers,'X-CommunityEx-Routing: ready'),'routing probe before enabling');
                configure('friendly_urls','1');
                $enabled=$owner->request('?p=general');
                check(str_contains($enabled,'href="'.$mount.'?p=general&amp;routing=apache"'),'download link remains mounted');
                $owner->request($link.'nginx');
                configure('maintenance','1');
                $guest->request($link.'nginx',null,503);
                $owner->request($link.'apache');
                configure('maintenance','0');
                configure('friendly_urls','0');
                $owner->action('admin-lock');
                check(str_contains($owner->request($link.'nginx'),'value="admin-unlock"'),'locking revokes download access');
            },$router);
        }
        check(scandir(__DIR__.'/public')===$public,'no new files in the public directory');
        echo "Administrator routing download checks passed.\n";
    } finally {
        $db=$old;
        foreach ($vars as $name=>$value) putenv($value===false?$name:$name.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-routing-'.bin2hex(random_bytes(12));
    ensure(mkdir($dir,0700),'Cannot create test directory.');
    try {
        routingDownloadsTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
