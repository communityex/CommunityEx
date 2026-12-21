<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) require_once __DIR__.'/tests.php';

// Only the disposable forum receives requests. Never follow sponsor links.
function sponsorRotationTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/sponsor-'.bin2hex(random_bytes(9));
    ensure(mkdir($site,0700),'Unable to prepare sponsor tests.');
    $restore=[];
    foreach (['CX_DATA'=>$site,'CX_LOCAL_ONLY'=>'1','CX_DB_DRIVER'=>'sqlite','CX_CAPTCHA_MODE'=>'off',
        'CX_SECURITY_PROFILE'=>'standard','CX_HTTPS'=>null,'CX_ADDONS_OFF'=>null,'CX_CHALLENGE_LOGIN'=>null,
        'CX_AUDIT_KEY'=>null,'CX_ADSENSE_PUBLISHER'=>null,'CX_ADS_CONSENT'=>null] as $name=>$value) {
        $restore[$name]=getenv($name);
        putenv($value===null?$name:$name.'='.$value);
    }
    try {
        ensure(is_file(__DIR__.'/public/index.php'),'Run php console.php build first.');
        $db=connect(true);
        $secret=bin2hex(random_bytes(24));
        $hash=passwordFor($secret);
        foreach (['owner'=>'admin','reader'=>'member'] as $name=>$role)
            add('users',['name'=>$name,'email'=>$name.'@example.test','role'=>$role,'password'=>$hash,'joined'=>1]);
        add('teams',['name'=>'Studio']);
        add('membership',['team'=>1,'user'=>2]);
        foreach ([1,2] as $id) {
            add('boards',['name'=>'Project '.$id,'access'=>'public']);
            add('topics',['board'=>$id,'author'=>1,'title'=>'Workspace '.$id,'created'=>1,'updated'=>1]);
            add('posts',['topic'=>$id,'author'=>1,'body'=>'Opening message','created'=>1]);
        }
        withServer($site,static function(string $origin) use($secret): void {
            $login=static function(string $name) use($origin,$secret): TestClient {
                $client=new TestClient($origin,false);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$secret]);
                $client->request();
                return $client;
            };
            $owner=$login('owner');
            $reader=$login('reader');
            $guest=new TestClient($origin,false);
            $ad=static fn(string $html):string=>preg_match('~<section class="card ax-sponsor"[^>]*>.*?</section>~s',$html,$m)?$m[0]:'';
            check($ad($guest->request())==='','sponsor package is opt in');
            $name='sponsor-rotation';
            foreach ([$guest,$reader,$owner] as $actor) $actor->action('addon-install',['addon'=>$name],403);
            $owner->unlockAdmin($secret);
            $manifest=json_decode(file_get_contents(__DIR__.'/addons/'.$name.'/addon.json'),true,8,JSON_THROW_ON_ERROR);
            $defaults=[];
            foreach ($manifest['settings'] as $key=>$spec) $defaults['opt-'.$key]=$spec['default'];
            $manage=static function(string $op,array $options=[],int $status=303) use($owner,$name,$defaults): void {
                $panel=$owner->request('?p=addons');
                preg_match_all('~<form\b[^>]*>.*?</form>~s',$panel,$forms);
                foreach ($forms[0] as $form) {
                    if (!str_contains($form,'name="action" value="addon-'.$op.'"') ||
                        !str_contains($form,'name="addon" value="'.$name.'"')) continue;
                    check((bool)preg_match('/name="revision" value="([a-f0-9]+)"/',$form,$m),'sponsor settings ticket');
                    $fields=['addon'=>$name,'revision'=>$m[1]];
                    if ($op==='save') $fields+=$options+$defaults+['audience'=>'everyone','priority'=>'10'];
                    $owner->action('addon-'.$op,$fields,$status);
                    return;
                }
                throw new RuntimeException('Missing sponsor form for '.$op);
            };
            $manage('install');
            $manage('enable');
            check($ad($guest->request())==='','unconfigured campaigns are silent');
            $a=['opt-a-sponsor'=>'Paper & <Ink>','opt-a-message'=>'<em>Spring</em> news',
                'opt-a-url'=>'https://paper.example.test/books?a=1&b=2','opt-a-button'=>'Meet <us>'];
            $b=['opt-b-sponsor'=>'Indigo Studio','opt-b-url'=>'https://studio.example.test/'];
            foreach (['opt-a-url'=>'http://paper.example.test','opt-b-url'=>'https://name@studio.example.test',
                'opt-a-start'=>'2031-02-29','opt-a-board'=>'-1','opt-a-weight'=>'101','opt-b-audience'=>'other'] as $field=>$bad)
                $manage('save',[$field=>$bad]+$a,422);
            $manage('save',['opt-a-start'=>gmdate('Y-m-d'),'opt-a-end'=>gmdate('Y-m-d')]+$a);
            $html=$ad($guest->request());
            check(str_contains($html,'>Sponsored<') && str_contains($html,'Paper &amp; &lt;Ink&gt;')
                && str_contains($html,'&lt;em&gt;Spring&lt;/em&gt;') && str_contains($html,'Meet &lt;us&gt;')
                && str_contains($html,'rel="sponsored nofollow noopener noreferrer" referrerpolicy="no-referrer"')
                && str_contains($html,'href="https://paper.example.test/books?a=1&amp;b=2"')
                && substr_count($html,'href=')===1 && !str_contains($html,'src='),'escaped local text, disclosure, inclusive dates and one direct link');
            foreach (['Sec-GPC: 1','DNT: 1'] as $privacy) {
                $curl=curl_init($origin.'/');
                curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>[$privacy],CURLOPT_TIMEOUT=>10,
                    CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false]);
                $page=curl_exec($curl);
                check(is_string($page) && curl_getinfo($curl,CURLINFO_RESPONSE_CODE)===200 && $ad($page)==='',
                    'visitor privacy preference suppresses sponsor');
            }
            $manage('save',['opt-a-start'=>'2099-01-01','opt-b-end'=>'2000-01-01']+$a+$b);
            check($ad($guest->request())==='','future and expired campaigns do not render');
            $manage('save',['opt-a-weight'=>'0','opt-b-board'=>'1']+$a+$b);
            check($ad($reader->request())==='' && $ad($reader->request('?p=board&id=2'))===''
                && $ad($reader->request('?p=topic&id=2'))==='','board restriction and paused campaign');
            foreach (['board','topic'] as $page)
                check(str_contains($ad($reader->request('?p='.$page.'&id=1')),'Indigo Studio'),'specific forum '.$page);
            $manage('save',['opt-a-placement'=>'home','opt-b-placement'=>'discussion']+$a+$b);
            check(str_contains($ad($guest->request()),'Paper &amp;') && str_contains($ad($guest->request('?p=topic&id=1')),'Indigo Studio'),
                'placement before weighting');
            query('UPDATE topics SET hidden=1 WHERE id=1');
            check($ad($owner->request('?p=topic&id=1'))==='','no placement in a hidden topic');
            $manage('save',['opt-a-audience'=>'guests','opt-b-audience'=>'members']+$a+$b);
            check(str_contains($ad($guest->request()),'Paper &amp;') && str_contains($ad($reader->request()),'Indigo Studio'),
                'per-campaign audiences');
            $manage('save',['audience'=>'group-1','opt-a-weight'=>'2']+$a+$b);
            check($ad($guest->request())==='' && $ad($owner->request())==='','shared package audience is always enforced');
            // Any particular draw may repeat. Never require a statistical split in CI.
            $settings=setting('addons_registry');
            for ($i=0;$i<4;$i++) {
                $page=$reader->request();
                check(substr_count($page,'id="addon-sponsor-rotation"')===1
                    && str_contains($ad($page),'Paper &amp;')!==str_contains($ad($page),'Indigo Studio'),'one eligible sponsor per request');
            }
            check(setting('addons_registry')===$settings,'rotation does not write package settings');
            $manage('disable');
            check($ad($reader->request())==='','disabled package removes the placement');
        });
        echo "Sponsor rotation, scheduling, targeting and privacy checks passed.\n";
    } finally {
        $db=$old;
        foreach ($restore as $name=>$value) putenv($value===false?$name:$name.'='.$value);
        clearTestDir($site);
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    sponsorRotationTests(sys_get_temp_dir());
    echo "PASS $checks sponsor checks.\n";
}
