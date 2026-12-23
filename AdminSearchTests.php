<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function adminSearchTests(string $dir): void {
    global $db;
    $original=$db??null;
    $test=$dir.'/admin-search-'.bin2hex(random_bytes(8));
    check(mkdir($test,0700),'settings search private directory');
    $before=[];
    foreach (['CX_DATA'=>$test,'CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null] as $key=>$value) {
        $before[$key]=getenv($key);
        putenv($value===null?$key:$key.'='.$value);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $password=bin2hex(random_bytes(18));
        foreach (['admin','moderator','member'] as $role) add('users',['name'=>ucfirst($role),'email'=>$role.'@example.test',
            'role'=>$role,'password'=>passwordFor($password),'joined'=>time()]);
        configure('intro','Fictional private value');
        withServer($test,static function(string $origin) use($password): void {
            $url='?p=admin&settings_search=';
            $guest=new TestClient($origin);
            $guest->request($url.'smtp',null,403);
            $guest->request('?p=admin&find_settings=cache',null,403);
            foreach (['member','moderator','admin'] as $role) {
                $client=new TestClient($origin,false);
                $client->request('?p=login');
                $client->action('login',['email'=>$role.'@example.test','password'=>$password]);
                $client->request($url.'settings',null,403);
            }
            $client->unlockAdmin($password);
            $client->request($url.'members',['action'=>'settings'],405);
            $client->request($url.str_repeat('x',81),null,400);
            $client->request('?p=admin&settings_search[]=mail',null,400);
            foreach (['smtp'=>'email#mail-transport','telemetryxyz'=>'','x'=>'','forum permissions'=>'admin-forums',
                'forum access'=>'admin-forums','permissions matrix'=>'admin-forums','friendly URLs'=>'general',
                'web updates'=>'tasks','cronjob'=>'tasks','shared method'=>'tasks','scheduled tasks'=>'tasks',
                'palette'=>'appearance#customize','turnstile'=>'guard','notifications'=>'email#mail-updates',
                'privacy policy'=>'guard#signup-notices','paypal'=>'commerce-admin#payment-setup','voice calls'=>'chat-admin#call-setup',
                'yearly donation'=>'commerce-plans','recurring plans'=>'commerce-products',
                'albums'=>'gallery&filter=albums','calendar'=>'events&filter=all','phpBB'=>'imports','cache'=>'site-cache',
                'fictional private value'=>''] as $query=>$expected) {
                $body=$client->request($url.rawurlencode($query));
                check(str_contains(strtolower($client->headers),'application/json') && str_contains(strtolower($client->headers),'no-store'),'private JSON');
                $hits=json_decode($body,true,8,JSON_THROW_ON_ERROR)['results'];
                check(count($hits)<=10 && ($expected===''?!$hits:($hits[0]['href']??null)==='?p='.$expected),'settings match '.$query);
                check(!str_contains($body,'example.test') && !str_contains($body,'Fictional private value'),'no account or setting data');
                foreach ($hits as $hit) check(array_keys($hit)===['label','context','href'] && str_starts_with($hit['href'],'?p='),'static local link');
            }
            $html=$client->request('?p=admin&find_settings=SMTP');
            check(str_contains($html,'class="admin-finder"') && str_contains($html,'href="?p=email#mail-transport"'),'search form works without JavaScript');
            $client->action('admin-lock');
            $client->request($url.'smtp',null,403);
        });
        echo "Administrator settings search checks passed.\n";
    } finally {
        $db=$original;
        foreach ($before as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-search-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create a temporary search fixture.');
    try {
        adminSearchTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
