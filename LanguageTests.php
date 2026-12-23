<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function languageTestCatalog(): array {
    $codes=array_keys(UiLanguage::NAMES);
    check($codes===['en','de','es','fr','it','nl','pt','pl','tr','ja','pt-BR'],'Catalog column order');
    foreach (['pt-BR'=>'pt-BR','pt-br'=>'pt-BR','pt-Latn-BR'=>'pt-BR','pt-PT'=>'pt','pt'=>'pt',
        'pl-PL'=>'pl','tr-TR'=>'tr','ja-JP'=>'ja','pt-BR;q=0,ja;q=0.9'=>'ja',
        'pt-BR;q=0.7,pl;q=0.9'=>'pl','pt-BRO'=>'pt','ja;q=2'=>'en'] as $header=>$expected)
        check(UiLanguage::negotiate($header,$codes,'en')===$expected,'Regional matching '.$header);
    check(UiLanguage::negotiate('pt-BR',['en','pt'],'en')==='pt','Fallback for existing Portuguese sites');
    check(UiLanguage::negotiate('pt',['en','pt-BR'],'en')==='pt-BR','Generic Portuguese with Brazilian pack only');
    $tokens=static function(string $s): array {
        preg_match_all('/\{[a-zA-Z0-9_]+\}/',$s,$m);
        sort($m[0]);
        return $m[0];
    };
    $all=[];
    foreach (['LanguageForum','LanguageAdmin','LanguageAccount','LanguageContent'] as $file) {
        $pack=require __DIR__.'/'.$file.'.php';
        $bad=[];
        foreach ($pack as $key=>$row) {
            if (!is_string($key) || trim($key)==='' || !is_array($row) || !array_is_list($row) || count($row)!==count($codes)-1) {
                $bad[]=$key;
                continue;
            }
            $expected=$tokens($key);
            foreach ($row as $i=>$text) {
                if (!is_string($text) || trim($text)==='' || !mb_check_encoding($text,'UTF-8') || $tokens($text)!==$expected)
                    $bad[]=$key.' column '.$i;
            }
        }
        check($pack && !$bad,$file.' requires all translations with matching placeholders. '.implode(', ',array_slice($bad,0,3)));
        $all+=$pack;
    }
    check(cxText('Sign in')==='Sign in' && cxText('Unlisted {name}',['name'=>'Guest'])==='Unlisted Guest'
        && cxHtml('Unlisted {name}',['name'=>'<Member>'])==='Unlisted &lt;Member&gt;','English fallback, interpolation and escaping');
    return $all;
}

// TestClient normally sends a single session cookie. Retain it when the
// language action sets its separate preference, just as a browser would.
function languageTestPick(TestClient $client,string $session,string $code): string {
    $client->action('language-pick',['language'=>$code,'back[p]'=>'topic','back[id]'=>'1','back[extra]'=>'omit']);
    check($client->location==='?p=topic&id=1','Language selection preserves the current topic and drops unrelated fields');
    check((bool)preg_match('/^Set-Cookie: (cx_lang_[a-f0-9]+)=([^;]*);([^\r\n]+)/mi',$client->headers,$m)
        && stripos($m[3],'HttpOnly')!==false && stripos($m[3],'SameSite=Lax')!==false,'Language preference cookie attributes');
    if ($code==='') check(stripos($m[3],'Max-Age=0')!==false,'Automatic clears the explicit choice');
    else check($m[2]===$code,'Explicit language saved');
    $client->cookie=$session.($code===''?'':'; '.$m[1].'='.$code);
    return $m[1];
}

function languageTestBrowser(TestClient $client,string $header,string $expected): void {
    $ch=curl_init($client->origin.'/');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_COOKIE=>$client->cookie,CURLOPT_PROXY=>'',
        CURLOPT_TIMEOUT=>10,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_HTTPHEADER=>['Accept-Language: '.$header]]);
    $body=curl_exec($ch);
    check(curl_getinfo($ch,CURLINFO_RESPONSE_CODE)===200 && is_string($body) && str_contains($body,'<html lang="'.$expected.'"'),
        'Browser language precedence, expected '.$expected);
}

function languageTestOnline(TestClient $guest,TestClient $reader,TestClient $owner): void {
    $path='?p=members&filter=online';
    $markers=static fn():array=>rows("SELECT * FROM limits WHERE bucket GLOB 'online:*'");
    $rows=$markers();
    check(count($rows)===1 && preg_match('/^online:[a-f0-9]{32}$/D',$rows[0]['bucket']) && $rows[0]['hits']===1,
        'One anonymous marker remains after two other visitors sign in');
    $marker=$rows[0]['bucket'];
    $body=$guest->request($path);
    check(str_contains($body,'<b>Members</b> 1 · <b>Guests</b> 1') && str_contains($body,'PublicReader'),
        'Active members and guests counted separately');
    foreach (['UnlistedReader','OptOutReader','BlockedReader','InactiveReader','OwnerStaff','@example.test',substr($marker,7)] as $hidden)
        check(!str_contains($body,$hidden),'Online directory respects privacy and activity filters');
    $another=new TestClient($guest->origin);
    check(str_contains($another->request($path),'<b>Guests</b> 2') && count($markers())===2,'Another visitor gets a distinct marker');
    query('UPDATE limits SET expires=? WHERE bucket=?',[time()-10,$marker]);
    check(str_contains($another->request($path),'<b>Guests</b> 1'),'Expired markers never contribute to totals');

    $common=['zone'=>'UTC','posts_per_page'=>'20','online_minutes'=>'5'];
    $reader->action('general-settings',$common+['online_visibility'=>'off'],403);
    $owner->action('general-settings',$common+['online_visibility'=>'unknown'],422);
    check(onlinePolicy()==='all','Invalid and unauthorized changes leave the audience intact');
    $owner->action('general-settings',$common+['online_visibility'=>'members']);
    $fresh=new TestClient($guest->origin);
    $body=$fresh->request($path);
    check(str_contains($body,'PublicReader') && !str_contains($body,'<b>Guests</b>') && !$markers(),
        'Members-only list clears anonymous markers and stops counting guests');

    // A custom banner can render a separate presence strip. Check both states.
    configure('default_theme','3');
    query("INSERT OR REPLACE INTO theme_fields(theme,name,value) VALUES(3,'art_banner_key','fixture')");
    $home=$fresh->request();
    check(str_contains($home,'class="presence ') && str_contains($home,'filter=online'),'Custom banner displays allowed presence');
    $owner->action('general-settings',$common+['online_visibility'=>'off']);
    $fresh->request($path,null,404);
    $reader->request($path,null,404);
    check(!str_contains($fresh->request('?p=members'),'filter=online') && !$markers(),'Online directory hidden when disabled');
    $home=$fresh->request();
    check(!str_contains($home,'class="presence ') && !str_contains($home,'filter=online'),'Disabled presence stays hidden on custom banners');
    configure('default_theme','1');
}

function languageTests(string $dir): void {
    global $db;
    $catalog=languageTestCatalog();
    $prior=$db??null;
    $site=$dir.'/languages-'.bin2hex(random_bytes(8));
    ensure(mkdir($site.'/private',0700,true),'Cannot prepare language fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off',
        'CX_SECURITY_PROFILE'=>'standard','CX_CHALLENGE_LOGIN'=>null,'CX_AUDIT_KEY'=>null,'CX_NOTIFICATION_MAIL'=>null,
        'CX_IMPORT_ACTIVATION'=>null,'CX_UPLOADS'=>null,'CX_DOWNLOADS'=>null,'CX_SCREENSHOTS'=>null,'CX_ATTACHMENT_DIR'=>null] as $key=>$val) {
        $restore[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $december=new DateTimeImmutable('2024-12-17 20:34:56',new DateTimeZone('UTC'));
        try {
            foreach (['en'=>'Dec 17, 2024','de'=>'17. Dez. 2024','es'=>'17 dic 2024',
                'fr'=>'17 déc. 2024','it'=>'17 dic 2024','nl'=>'17 dec 2024','pt'=>'17 dez. 2024',
                'pl'=>'17 gru 2024','tr'=>'17 Ara 2024','ja'=>'2024年12月17日','pt-BR'=>'17 dez. 2024'] as $code=>$date) {
                configure('interface_languages',json_encode(['default'=>$code,'enabled'=>[$code],'browser'=>false]));
                UiLanguage::start(false,'/fixture/');
                check(UiLanguage::date($december,'M j, Y')===$date,'Localized month and date order for '.$code);
                check(UiLanguage::date($december,'Y-m-d H:i e')==='2024-12-17 20:34 UTC','Unchanged machine date for '.$code);
                check(UiLanguage::date($december,'M j, Y H:i')===$date.' 20:34','Preserve display time for '.$code);
            }
        } finally {
            configure('interface_languages','{}');
            UiLanguage::start(false,'/');
        }
        $pass=bin2hex(random_bytes(20));
        $hash=passwordFor($pass);
        $now=time();
        foreach (['PublicReader'=>[],'OwnerStaff'=>['role'=>'admin','public_stats'=>0],'OptOutReader'=>['public_stats'=>0],
            'UnlistedReader'=>['listed'=>0],'BlockedReader'=>['blocked'=>1],'InactiveReader'=>['seen'=>$now-7200]] as $name=>$attrs)
            add('users',$attrs+['name'=>$name,'role'=>'member','password'=>$hash,'joined'=>1,'seen'=>$now,
                'listed'=>1,'public_stats'=>1,'email'=>strtolower($name).'@example.test']);
        add('boards',['name'=>'General','access'=>'public']);
        withServer($site,static function(string $base) use ($pass,$catalog): void {
            $login=static function(string $user) use ($base,$pass): TestClient {
                $client=new TestClient($base);
                $client->request('?p=login');
                $client->action('login',['email'=>$user.'@example.test','password'=>$pass]);
                $client->request();
                return $client;
            };
            $guest=new TestClient($base);
            $guest->request();
            $session=$guest->cookie;
            $reader=$login('publicreader');
            $owner=$login('ownerstaff');
            languageTestOnline($guest,$reader,$owner);

            $title='Save changes';
            $body="Search forums\n**Bold** & café 日本語 😀";
            $reader->action('create',['board'=>1,'title'=>$title,'body'=>$body]);
            $guest->request('?p=topic&id=1');
            $guest->request('',['action'=>'language-pick','language'=>'de'],403);
            check(!str_contains($guest->headers,'cx_lang_'),'Language change requires a valid form token');
            $guest->action('language-pick',['language'=>'xx'],422);
            $reader->request('?p=languages',null,403);
            $reader->action('languages',['default_language'=>'de','enabled[0]'=>'de'],403);
            $owner->action('languages',['default_language'=>'de','enabled[0]'=>'fr'],422);
            check(UiLanguage::configuration()['default']==='en','Only valid administrator updates take effect');
            check(str_contains($owner->request('?p=languages'),'name="default_language"'),'Administrator settings available');
            languageTestBrowser($guest,'it-IT','en');

            $readerSession=$reader->cookie;
            foreach (array_keys(UiLanguage::NAMES) as $index=>$code) {
                $label=static fn(string $key):string=>htmlspecialchars($index?$catalog[$key][$index-1]:$key,ENT_QUOTES,'UTF-8');
                $key=languageTestPick($guest,$session,$code);
                $page=$guest->request($guest->location);
                check(str_contains($page,'<html lang="'.$code.'"') && stripos($guest->headers,'Content-Language: '.$code)!==false,
                    'Matching document and response language for '.$code);
                check(str_contains($page,'href="#language-picker"') && str_contains($page,'name="language"')
                    && str_contains($page,'lang="'.$code.'" value="'.$code.'" selected>'.UiLanguage::NAMES[$code].'</option>')
                    && str_contains($page,'aria-label="'.$label('Search forums').'"'),'Selected language and translated controls for '.$code);
                check(str_contains($page,'<label>'.$label('Theme').'<select name="choice">')
                    && str_contains($page,'>'.$label('Site default').' · ')
                    && substr_count($page,'<button class="soft">'.$label('Apply').'</button>')>=2,
                    'Both footer pickers use the selected language for '.$code);
                check(str_contains($page,'<h1>'.$title.'</h1>') && str_contains($page,
                    '<div class="body">Search forums'."\n".'<strong>Bold</strong> &amp; café 日本語 😀</div>'),
                    'Member content preserved for '.$code);
                $reader->cookie=$readerSession.'; '.$key.'='.$code;
                $editor=$reader->request('?p=topic&id=1');
                check(str_contains($editor,'aria-label="'.$label('Post reply').'"') &&
                    str_contains($editor,'aria-label="'.$label('Bold').'"'),'Translated reply editor for '.$code);
                $n=preg_match_all('/data-cx-labels="([^"]+)"/',$editor,$labels);
                check($n===($code==='en'?0:2),'Client-side labels supplied only when needed');
                foreach ($labels[1] as $json) {
                    $strings=json_decode(html_entity_decode($json,ENT_QUOTES|ENT_HTML5,'UTF-8'),true,8,JSON_THROW_ON_ERROR);
                    $term=isset($strings['words'])?'words':'Load YouTube video';
                    check($strings[$term]===$catalog[$term][$index-1],'JavaScript receives localized labels as data');
                }
            }
            check(value('SELECT title FROM topics WHERE id=1')===$title && value('SELECT body FROM posts WHERE id=1')===$body,
                'No stored text changes when changing languages');
            $owner->action('languages',['default_language'=>'pt-BR','enabled[0]'=>'pt-BR','enabled[1]'=>'pt','browser_language'=>'1']);
            languageTestBrowser($guest,'pt-PT','pt-BR'); // Explicit choice wins.
            languageTestPick($guest,$session,'');
            languageTestBrowser($guest,'ja-JP','pt-BR');
            languageTestBrowser($guest,'pt-PT','pt');
            languageTestBrowser($guest,'pt-br','pt-BR');
            $owner->action('languages',['default_language'=>'fr','enabled[0]'=>'de','enabled[1]'=>'fr','browser_language'=>'1']);
            languageTestBrowser($guest,'de-DE;q=0.8, fr;q=0.3','de');
            $guest->action('language-pick',['language'=>'pt'],422);
            $guest->cookie=$session.'; '.$key.'=xx';
            languageTestBrowser($guest,'it-IT, de;q=0','fr');
            languageTestPick($guest,$session,'fr');
            languageTestBrowser($guest,'de-DE','fr');
            languageTestPick($guest,$session,'');
            languageTestBrowser($guest,'de-DE','de');
            $owner->action('languages',['default_language'=>'fr','enabled[0]'=>'fr']);
            $page=$guest->request();
            check(str_contains($page,'<html lang="fr"') && !str_contains($page,'language-picker')
                && !str_contains($page,'name="language"'),'One enabled language hides both picker and shortcut');
            $guest->action('language-pick',['language'=>'de'],422);
            // Verify missing keys in a translated context, then restore the
            // default for other command-line tests sharing this process.
            try {
                UiLanguage::start(false,'/fixture/');
                check(cxLocale()==='fr' && cxText('Unknown label {n}',['n'=>3])==='Unknown label 3',
                    'Untranslated label falls back to English with substitutions');
            } finally {
                configure('interface_languages','{}');
                UiLanguage::start(false,'/');
            }
            check(str_contains($guest->request(),'<html lang="en"'),'Malformed language settings fall back to English');
        });
        verifyDatabase();
        echo "Languages, editor labels, audience rules and online privacy passed.\n";
    } finally {
        $db=$prior;
        foreach ($restore as $key=>$value) putenv($value===false?$key:$key.'='.$value);
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    languageTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
