<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) require_once __DIR__.'/tests.php';

function memberFlagsTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/flags-'.bin2hex(random_bytes(9));
    ensure(mkdir($site,0700),'Cannot prepare flag test site.');
    $restore=[];
    foreach (['CX_DATA'=>$site,'CX_LOCAL_ONLY'=>'1','CX_DB_DRIVER'=>'sqlite','CX_CAPTCHA_MODE'=>'off',
        'CX_SECURITY_PROFILE'=>'standard','CX_HTTPS'=>null,'CX_ADDONS_OFF'=>null,'CX_CHALLENGE_LOGIN'=>null,
        'CX_AUDIT_KEY'=>null] as $name=>$value) {
        $restore[$name]=getenv($name);
        putenv($value===null?$name:$name.'='.$value);
    }
    try {
        ensure(is_file(__DIR__.'/public/index.php'),'Run php console.php build first.');
        $db=connect(true);
        $secret=bin2hex(random_bytes(24));
        $hash=passwordFor($secret);
        foreach (['owner'=>'admin','artist'=>'member','reader'=>'member'] as $name=>$role)
            add('users',['name'=>$name,'email'=>$name.'@example.test','role'=>$role,'password'=>$hash,'joined'=>1,'public_stats'=>1]);
        add('teams',['name'=>'Studio']);
        add('membership',['team'=>1,'user'=>2]);
        add('boards',['name'=>'Drawing','access'=>'public']);
        add('topics',['board'=>1,'author'=>2,'title'=>'Practice','created'=>1,'updated'=>1]);
        foreach ([2,3,2] as $author) add('posts',['topic'=>1,'author'=>$author,'body'=>'Review','created'=>1]);
        withServer($site,static function(string $origin) use($secret): void {
            $login=static function(string $name) use($origin,$secret): TestClient {
                $client=new TestClient($origin,false);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$secret]);
                $client->request();
                return $client;
            };
            $owner=$login('owner');
            $artist=$login('artist');
            $reader=$login('reader');
            $guest=new TestClient($origin,false);
            $slug='member-flags';
            $page='?p=addon&slug='.$slug;
            $profile='?p=member&id=2';
            $topic='?p=topic&id=1';
            $guest->request($page,null,404);
            $owner->unlockAdmin($secret);
            $ticket=static function(string $html,string $op) use ($slug): array {
                preg_match_all('~<form\b[^>]*>.*?</form>~s',$html,$forms);
                foreach ($forms[0] as $form) {
                    if (!str_contains($form,'name="action" value="addon-'.$op.'"') ||
                        !str_contains($form,'name="addon" value="'.$slug.'"')) continue;
                    check((bool)preg_match('/name="revision" value="([a-f0-9]+)"/',$form,$m),'flag form revision');
                    return ['addon'=>$slug,'revision'=>$m[1]];
                }
                throw new RuntimeException('No flag form for '.$op);
            };
            $manage=static function(string $op,array $options=[]) use($owner,$ticket): void {
                $fields=$ticket($owner->request('?p=addons'),$op);
                $owner->action('addon-'.$op,$fields+$options);
            };
            $manage('install');
            $manage('enable');
            $empty=$guest->request($page);
            check(str_contains($empty,'No flags to show yet') && !str_contains($empty,'name="flag"'),'empty directory and anonymous controls');
            check(!str_contains($guest->request(),'id="addon-member-flags"'),'empty sidebar omitted');
            $form=$artist->request($page);
            preg_match_all('/<option value="([A-Z]{2})">/',$form,$codes);
            check(count(array_unique($codes[1]))===249 && str_contains($form,'United Kingdom (GB)')
                && str_contains($form,'Antigua &amp; Barbuda (AG)'),'country and territory list with escaped names');
            $choose=$ticket($form,'run')+['operation'=>'choose'];
            $guest->action('addon-run',$choose+['flag'=>'GB'],403);
            $artist->request('',['action'=>'addon-run','csrf'=>'missing','flag'=>'GB']+$choose,403);
            foreach (['ZZ','UK','gb','GBR',''] as $invalid) $artist->action('addon-run',$choose+['flag'=>$invalid],422);
            $artist->action('addon-run',$choose+['flag'=>'GB','id'=>3],403);
            check(!value("SELECT 1 FROM settings WHERE name LIKE 'am:member-flags:%'"),'invalid requests never opt a member in');
            $artist->action('addon-run',$choose+['flag'=>'GB']);
            check(setting('am:member-flags:2')==='GB' && setting('am:member-flags:3')==='','self only');
            check(str_contains($artist->request('?p=settings'),'slug=member-flags'), 'flag chooser linked from settings');
            check(str_contains($guest->request(),'id="addon-member-flags"') && str_contains($guest->request($profile),'United Kingdom')
                && substr_count($guest->request($topic),'ax-post-flag')===2,'sidebar, member and post placements');
            $gb=$page.'&flag=GB';
            $badge=$guest->request($profile);
            check(str_contains($badge,'class="ax-flag-mark" aria-hidden="true"><svg') &&
                str_contains($badge,'</svg></span><bdi>United Kingdom</bdi>'),'local vector graphic with readable name');
            $list=$guest->request($gb);
            check(str_contains($list,'<bdi>artist</bdi>') && !str_contains($list,'artist@example.test') && !str_contains($list,'<bdi>reader</bdi>'),
                'only the public display name of the member who opted in');
            foreach (['03','3x','3:extra','3.0','+3','3 ','3000000','999999999999999999999'] as $alias)
                configure('am:member-flags:'.$alias,'GB');
            configure('am:member-flags:1','invalid');
            $canonical=$guest->request($gb);
            check(substr_count($canonical,'class="ax-flag-member"')===1 && str_contains($canonical,'<bdi>artist</bdi>') &&
                !str_contains($canonical,'<bdi>reader</bdi>'),'noncanonical and orphan keys never confer directory visibility');
            check(str_contains($guest->request($page),'aria-label="Members 1"'),'invalid IDs do not inflate totals');
            foreach (['listed'=>0,'public_stats'=>0,'blocked'=>1] as $column=>$denied) {
                query("UPDATE users SET $column=? WHERE id=2",[$denied]);
                check(!str_contains($guest->request($gb),'<bdi>artist</bdi>') && !str_contains($owner->request($gb),'<bdi>artist</bdi>')
                    && !str_contains($guest->request(),'id="addon-member-flags"') && !str_contains($owner->request($topic),'ax-post-flag'),
                    $column.' suppresses directory, counts and post flags for guests and administrators');
                if ($column==='public_stats') $artist->action('addon-run',$choose+['flag'=>'JP'],403);
                query("UPDATE users SET $column=? WHERE id=2",[1-$denied]);
            }
            $artist->action('addon-run',$choose+['flag'=>'JP']);
            check(str_contains($guest->request($profile),'Japan') && !str_contains($guest->request($gb),'<bdi>artist</bdi>'),
                'changing flag immediately removes previous listing');
            query('UPDATE users SET listed=0 WHERE id=2');
            $private=$artist->request($page);
            check(!str_contains($private,'name="flag"') && str_contains($private,'Remove flag'),'private profile can still withdraw');
            $artist->action('addon-run',['operation'=>'remove']+$choose);
            check(setting('am:member-flags:2')==='','removal erases stored choice');
            query('UPDATE users SET listed=1 WHERE id=2');
            $artist->action('addon-run',$choose+['flag'=>'CA']);
            $reader->action('addon-run',$choose+['flag'=>'FR']);
            // Fill a second page with fictional readers and exercise a long directory.
            for ($i=1;$i<=24;$i++) {
                $id=add('users',['name'=>'Reader '.sprintf('%02d',$i),'joined'=>1,'public_stats'=>1]);
                configure('am:member-flags:'.$id,'CA');
            }
            $ca=$page.'&flag=CA';
            for ($i=0;$i<24;$i++) {
                $uid=add('users',['name'=>'Artist '.sprintf('%02d',$i),'joined'=>1,'public_stats'=>1]);
                configure('am:member-flags:'.$uid,$codes[1][$i]);
            }
            $first=$guest->request($page);
            $last=$guest->request($page.'&pg=99');
            check(substr_count($first,'<a class="ax-flag"')===24 && str_contains($first,'rel="next"') &&
                str_contains($last,'rel="prev"') && !str_contains($last,'rel="next"') &&
                str_contains($last,'&amp;flag=FR'),'bounded directory, clamped final page and navigation');
            check(substr_count($guest->request($ca),'class="ax-flag-member"')===24
                && substr_count($guest->request($ca.'&pg=2'),'class="ax-flag-member"')===1,'filtered paging');
            $manage('save',['priority'=>'5','audience'=>'group-1','opt-sidebar'=>'show','opt-limit'=>'1',
                'opt-symbols'=>'code','opt-profiles'=>'hide','opt-posts'=>'hide']);
            $guest->request($page,null,404);
            $reader->request($page,null,404);
            $reader->action('addon-run',$choose+['flag'=>'US'],403);
            $artist->action('addon-run',$choose+['flag'=>'US'],409);
            $featured=$artist->request();
            check(str_contains($featured,'>CA</span><bdi>Canada') && !str_contains($featured,'&amp;flag=FR')
                && !str_contains($artist->request($profile),'ax-flag-mark') && !str_contains($artist->request($topic),'ax-post-flag'),
                'fallback letters, highest count, group audience and placement controls');
            configure('am:other:2','keep');
            $manage('disable');
            $manage('uninstall',['confirm'=>$slug]);
            check(!value("SELECT 1 FROM settings WHERE name LIKE 'am:member-flags:%'") && setting('am:other:2')==='keep',
                'only member flag preferences removed on uninstall');
        });
        echo "Member flag consent, country list, visibility, directory and cleanup passed.\n";
    } finally {
        $db=$old;
        foreach ($restore as $name=>$value) putenv($value===false?$name:$name.'='.$value);
        clearTestDir($site);
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    memberFlagsTests(sys_get_temp_dir());
    echo "PASS $checks member flag checks.\n";
}
