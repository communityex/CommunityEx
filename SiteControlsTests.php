<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
foreach (['Views','SiteControls','Ads','CommerceLocation','Events','DemoArt'] as $module)
    require_once __DIR__.'/'.$module.'.php';

function siteControlsTests(string $dir): void {
    global $db,$secure,$route,$adNonce,$me;
    $previous=[$db??null,$secure??null,$route??null,$adNonce??null,$me??null,$_SERVER];
    $site=$dir.'/controls-'.bin2hex(random_bytes(10));
    ensure(mkdir($site,0700),'Cannot create site controls fixture.');
    $publisher='ca-pub-1234567890123456';
    $env=[];
    foreach (['CX_DATA'=>$site,'CX_HTTPS'=>'1','CX_SECURITY_PROFILE'=>'standard','CX_LOCAL_ONLY'=>'1',
        'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null,'CX_AUDIT_KEY'=>null,'CX_COMMERCE_GEOIP'=>null,
        'CX_ADSENSE_PUBLISHER'=>$publisher,'CX_ADS_CONSENT'=>null] as $key=>$val) {
        $env[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        $db=connect(true);
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Reader'=>'member'] as $name=>$role)
            add('users',['name'=>$name,'email'=>strtolower($name).'@example.test','joined'=>1,'role'=>$role,'password'=>$hash]);
        add('boards',['name'=>'Test board','access'=>'public']);
        check(blockNetwork('192.0.2.200/25')[0]==='192.0.2.128/25' &&
            inBlockedRange('192.0.2.255','192.0.2.128/25') && !inBlockedRange('192.0.2.127','192.0.2.128/25'),
            'partial-byte IPv4 range boundaries');
        check(inBlockedRange('2001:db8:0:7fff::1','2001:db8::/49') && !inBlockedRange('2001:db8:0:8000::1','2001:db8::/49')
            && !inBlockedRange('192.0.2.7','2001:db8::/32'),'IPv6 range boundaries and family isolation');
        check(inBlockedRange('::ffff:192.0.2.7','192.0.2.7') && blockNetwork('::ffff:192.0.2.7')[0]==='192.0.2.7',
            'mapped and ordinary IPv4 addresses share one rule');
        rejects(fn()=>blockNetwork('192.0.2.0/0'),'nonzero prefix');
        rejects(fn()=>blockNetwork('::/129'),'Invalid address prefix');
        rejects(fn()=>blockNetwork('host.example.test'),'valid IPv4 or IPv6');
        $rule=add('ip_blocks',['network'=>'192.0.2.0/24','expires'=>0,'created'=>1]);
        $_SERVER['REMOTE_ADDR']='192.0.2.7';
        $_SERVER['HTTP_X_FORWARDED_FOR']='198.51.100.4';
        rejects(fn()=>checkClientNetwork(),'unavailable from this network');
        $_SERVER['REMOTE_ADDR']='198.51.100.4';
        $_SERVER['HTTP_X_FORWARDED_FOR']='192.0.2.7';
        checkClientNetwork();
        query('DELETE FROM ip_blocks WHERE id=?',[$rule]);

        check(!commerceCountry(['GEOIP_COUNTRY_CODE'=>'US']),'country estimate off by default');
        putenv('CX_COMMERCE_GEOIP=1');
        check(commerceCountry(['GEOIP_COUNTRY_CODE'=>'CA'])==='CA' && !commerceCountry(['HTTP_GEOIP_COUNTRY_CODE'=>'CA'])
            && !commerceCountry(['GEOIP_COUNTRY_CODE'=>'XX']) && !commerceCountry(['GEOIP_COUNTRY_CODE'=>'bad']),
            'only a valid server country hint is used');
        $_SERVER['GEOIP_COUNTRY_CODE']='CA';
        ob_start();commerceLocationNotice();$hint=ob_get_clean();
        check(str_contains($hint,'Estimated country') && str_contains($hint,'does not determine the tax') &&
            !str_contains($hint,$_SERVER['REMOTE_ADDR']),'country is advisory and no address is rendered');
        $request=['REQUEST_METHOD'=>'GET','CX_ADS_CONSENT'=>'granted'];
        check(adSensePermitted($request,$publisher) && !adSensePermitted($request,'invalid') &&
            !adSensePermitted(['REQUEST_METHOD'=>'GET','HTTP_CX_ADS_CONSENT'=>'granted'],$publisher),
            'only trusted consent and an exact publisher ID enable ads');
        foreach (['HTTP_SEC_GPC'=>'1','HTTP_DNT'=>'1','REQUEST_METHOD'=>'POST'] as $key=>$v)
            check(!adSensePermitted([$key=>$v]+$request,$publisher),'privacy signal or non-GET blocks ad loading');
        $_SERVER=$request+$_SERVER;
        $route='home';$me=null;$secure=false;$adNonce=null;
        check(adSenseSlot('1234567890')==='','insecure website suppresses ads');
        $secure=true;
        putenv('CX_SECURITY_PROFILE=restricted');
        check(adSenseSlot('1234567890')==='','restricted deployment suppresses ads');
        putenv('CX_SECURITY_PROFILE=standard');
        $me=['id'=>2];
        check(adSenseSlot('1234567890')==='','signed-in audience excluded');
        $me=null;$route='inbox';
        check(adSenseSlot('1234567890')==='' && $adNonce===null,'no ad code or nonce on private routes');
        $route='board';
        check(adSenseSlot('abc')==='','invalid slot rejected');
        $ad=adSenseSlot('1234567890').adSenseSlot('1234567891');
        check(substr_count($ad,'adsbygoogle.js')===1 && substr_count($ad,'nonce="'.$adNonce.'"')===3,
            'two guest placements share one loader and a request nonce');
        $saved='ca-pub-0000000000000012';
        configure('adsense_publisher',$saved);
        check(str_contains(adSenseSlot('1234567890'),'data-ad-client="'.$publisher.'"'),'server ID takes priority');
        putenv('CX_ADSENSE_PUBLISHER=invalid');
        check(adSenseSlot('1234567890')==='','invalid override cannot fall back to a saved publisher');
        putenv('CX_ADSENSE_PUBLISHER');
        check(str_contains(adSenseSlot('1234567890'),'data-ad-client="'.$saved.'"'),'eligible slot uses saved publisher ID');
        unset($_SERVER['CX_ADS_CONSENT']);
        $_SERVER['HTTP_CX_ADS_CONSENT']='granted';
        check(adSenseSlot('1234567890')==='','saved publisher never trusts a browser consent header');
        configure('adsense_publisher','');
        putenv('CX_ADSENSE_PUBLISHER='.$publisher);
        $_SERVER=$previous[5];

        $venue='Hall <East> & Park #2';
        $map=eventMapLinks($venue,'Place_123');
        check(eventMapLinks('','')==='' && !str_contains($map,'<East>') && substr_count($map,'noopener noreferrer nofollow')===2
            && substr_count($map,urlencode($venue))===2 && str_contains($map,'query_place_id=Place_123') &&
            str_contains($map,'destination_place_id=Place_123') && !str_contains($map,'<iframe'),'safe map links, no embedded player');
        atomic(fn()=>demoAlbums());
        if (galleryGdReady()) {
            check(value("SELECT count(*) FROM gallery_albums WHERE archived=0 AND access='public'")===3 &&
                value("SELECT count(*) FROM gallery_images WHERE state='published' AND length(thumb)>0 AND bytes>0")===9,
                'GD generates three local albums with nine previewable images');
            $png=demoPrint(0);
            check($png===demoPrint(0) && getimagesizefromstring($png)['mime']==='image/png','sample artwork generated deterministically');
        } else check(!value('SELECT count(*) FROM gallery_albums'),'GD unavailable leaves no empty albums');

        if (is_file(__DIR__.'/public/index.php')) {
            $items=blockDefaults();
            $items[]=['id'=>5,'kind'=>'adsense','title'=>'Test slot','slot'=>'1234567890','start'=>'','end'=>'','body'=>'',
                'audience'=>'guests','placement'=>'home','enabled'=>true];
            configure('sidebar_blocks',json_encode($items,JSON_THROW_ON_ERROR));
            // Reproduce the trusted server variables in the local test server.
            // The HTTP client never loads external scripts or follows map links.
            $router=$site.'/test-router.php';
            file_put_contents($router,<<<'PHP'
<?php
$_SERVER['SCRIPT_NAME']='/index.php';
$_SERVER['CX_ADS_CONSENT']='granted';
$_SERVER['GEOIP_COUNTRY_CODE']='CA';
require $_SERVER['DOCUMENT_ROOT'].'/index.php';
PHP);
            withServer($site,static function(string $base) use($password,$venue,$publisher,$saved) {
                $guest=new TestClient($base);
                $home=$guest->request();
                check(str_contains($home,'adsbygoogle.js') && preg_match('/nonce="([^"]+)"/',$home,$m)
                    && str_contains($guest->headers,"'nonce-".$m[1]."'"),'consenting guest has matching nonce in page and policy');
                $guest->request('?p=site-controls',null,403);
                $login=static function(string $name) use($base,$password): TestClient {
                    $client=new TestClient($base);
                    $client->request('?p=login');
                    $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                    $client->request('?p=settings');
                    return $client;
                };
                $admin=$login('owner');$member=$login('reader');
                check(!str_contains($member->request(),'adsbygoogle.js') &&
                    str_contains($member->request('?p=cart'),'Estimated country'),'member pages avoid ads and cart shows country notice');
                $member->request('?p=site-controls',null,403);
                foreach (['ip-add','ip-remove','embed-settings','ads-settings'] as $action) $member->action($action,[],403);
                $panel=$admin->request('?p=site-controls');
                check(str_contains($panel,'id="advertising"') && str_contains($panel,'CX_ADSENSE_PUBLISHER')
                    && !str_contains($panel,$publisher) && !str_contains($panel,'name="adsense_publisher"'),
                    'server-managed ID is hidden and locked in administration');
                $admin->action('ads-settings',['adsense_publisher'=>$saved],403);
                check(setting('adsense_publisher')==='','server-managed ID cannot be shadowed by a forged form');
                check(str_contains($admin->request('?p=blocks&add=adsense'),'?p=site-controls#advertising'),
                    'slot editor links directly to publisher settings');
                $rule=['network'=>'192.0.2.0/24','duration'=>'1','reason'=>'Test <rule>','confirm_block'=>'on'];
                foreach (['127.0.0.1','127.0.0.0/8','192.0.2.3/24'] as $bad)
                    $admin->action('ip-add',['network'=>$bad]+$rule,422);
                $admin->action('ip-add',['network'=>'192.0.2.7','duration'=>'24'],422);
                $admin->action('ip-add',$rule);
                $admin->action('ip-add',$rule,409);
                $row=one('SELECT * FROM ip_blocks');
                check($row['actor']===1 && abs($row['expires']-time()-3600)<30 &&
                    str_contains($admin->request('?p=site-controls'),'Test &lt;rule&gt;'),'timed block has actor and escaped reason');
                $admin->action('ip-remove',['id'=>$row['id']]);
                $admin->action('ip-remove',['id'=>$row['id']],409);
                $admin->action('embed-settings',['embed_youtube'=>'on']);
                check(setting('embed_forum')==='0' && setting('embed_youtube')==='1','admin embed options saved independently');
                $form=['start_date'=>gmdate('Y-m-d',time()+86400*2),'start_time'=>'11:00','end_time'=>'12:00',
                    'timezone'=>'UTC','recurrence'=>'none','repeat_every'=>'1','title'=>'Test event','state'=>'published',
                    'access'=>'members','venue'=>$venue,'place_id'=>'Place_123'];
                $admin->action('event',['venue'=>'']+$form,422);
                $admin->action('event',['place_id'=>'bad place']+$form,422);
                $admin->action('event',$form);
                $path='?p=events&id='.value('SELECT id FROM events');
                $guest->request($path,null,404);
                check(str_contains($member->request($path),'destination_place_id=Place_123'),'venue respects event audience');
                $id=add('ip_blocks',['network'=>'127.0.0.1','expires'=>0,'created'=>1]);
                $guest->request('?p=login',null,403);
                $admin->request('?p=site-controls',null,403);
                query('UPDATE ip_blocks SET expires=? WHERE id=?',[time()-1,$id]);
                $guest->request('?p=login');
                $admin->request('?p=site-controls');
            },$router);
            putenv('CX_ADSENSE_PUBLISHER');
            // This second server has no consent integration at all.
            withServer($site,static function(string $base) use($password,$saved) {
                $admin=new TestClient($base,false);
                $admin->request('?p=login');
                $admin->action('login',['email'=>'owner@example.test','password'=>$password]);
                $admin->request('?p=settings');
                $admin->action('ads-settings',['adsense_publisher'=>$saved],403);
                $admin->unlockAdmin($password);
                $panel=$admin->request('?p=site-controls');
                check(str_contains($panel,'name="adsense_publisher"') && str_contains($panel,'CX_ADS_CONSENT=granted'),
                    'unmanaged ID is editable and consent instructions are included');
                $admin->request('',['action'=>'ads-settings','adsense_publisher'=>$saved,'csrf'=>'bad'],403);
                $admin->action('ads-settings',[],422);
                foreach (['bad','ca-pub-123456789012345','ca-pub-12345678901234567','ca-pub-123456789012345a',
                    $saved."\n",' '.$saved,$saved.'">'] as $bad) $admin->action('ads-settings',['adsense_publisher'=>$bad],422);
                check(setting('adsense_publisher')==='','invalid or missing input cannot set the ID');
                $admin->action('ads-settings',['adsense_publisher'=>$saved,'CX_ADS_CONSENT'=>'granted']);
                check($admin->location==='?p=site-controls#advertising' && setting('adsense_publisher')===$saved &&
                    str_contains($admin->request('?p=site-controls'),'value="'.$saved.'"'),'publisher round trip retains leading zeros');
                check(setting('embed_youtube')==='1' && setting('embed_forum')==='0','ad settings do not overwrite embed choices');
                check(!str_contains((new TestClient($base))->request(),'adsbygoogle.js'),'a form cannot manufacture guest consent');
                $admin->action('ads-settings',['adsense_publisher'=>'']);
                check(setting('adsense_publisher')==='' && value("SELECT count(*) FROM audit WHERE event LIKE '%AdSense publisher ID'")==2
                    && !value('SELECT 1 FROM audit WHERE event LIKE ?',['%'.$saved.'%']),'clearing disables ads and audits omit ID values');
            });
        }
        verifyDatabase();
        echo "Site controls, IP ranges, ads, location hints, event maps and sample art passed.\n";
    } finally {
        [$db,$secure,$route,$adNonce,$me,$_SERVER]=$previous;
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    siteControlsTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
