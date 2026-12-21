<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function activeUsersTests(string $dir): void {
    global $db;
    $prior=$db??null;
    $site=$dir.'/active-users-'.bin2hex(random_bytes(8));
    ensure(mkdir($site,0700),'Cannot create activity fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site,'CX_DB_DRIVER'=>'sqlite','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,
        'CX_CAPTCHA_MODE'=>'off','CX_SECURITY_PROFILE'=>'standard','CX_CHALLENGE_LOGIN'=>null,
        'CX_AUDIT_KEY'=>null,'CX_IMPORT_ACTIVATION'=>null,'CX_NOTIFICATION_MAIL'=>null] as $key=>$val) {
        $restore[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $pass=bin2hex(random_bytes(20));
        $now=time();
        add('users',['name'=>'Owner','email'=>'owner@example.test','role'=>'admin','password'=>passwordFor($pass),
            'joined'=>1,'public_stats'=>0]);
        add('boards',['name'=>'Visible board','access'=>'public']);
        add('imports',['source'=>'fixture','version'=>5,'digest'=>str_repeat('a',64),'completed'=>$now-180]);
        $member=static function(string $name,int $age,array $attrs=[],bool $imported=false) use ($now): void {
            $id=add('users',$attrs+['name'=>$name,'joined'=>1,'seen'=>$now-$age]);
            if ($imported) add('legacy',['kind'=>'members','source_id'=>(string)$id,'local_id'=>$id,'original'=>'{}']);
        };
        $member('Zen & Oak',10);
        $member('LocalVisit',30,[],true);
        $member('EarlierToday',7200);
        $member('昨日',86000);
        $member('Expired',87000);
        $member('AheadOfClock',-3600);
        $member('LegacyOnly',240,[],true);
        $member('BlockedMember',4,['blocked'=>1]);
        $member('PrivateStats',4,['public_stats'=>0]);
        $member('LocalUnlisted',4,['listed'=>0]);
        $member('PrivateVisit',45,['listed'=>0],true);
        $member('PrivateHistory',3600,['listed'=>0],true);
        $member('PrivateOld',87000,['listed'=>0],true);
        $member('PrivateBlocked',60,['listed'=>0,'blocked'=>1],true);
        $member('PrivateOptOut',60,['listed'=>0,'public_stats'=>0],true);
        withServer($site,static function(string $base) use ($pass,$member): void {
            $guest=new TestClient($base);
            $owner=new TestClient($base,false);
            $day='?p=members&filter=active';
            $online='?p=members&filter=online';
            $summary=static function(TestClient $c): string {
                $html=$c->request();
                check(preg_match_all('~<section class="presence card".*?</section>~s',$html,$match)===1,
                    'Single presence summary on the forum home page');
                return $match[0][0];
            };
            $card=$summary($guest);
            check(str_contains($card,'<b>Members</b> 2 · <b>Guests</b> 1') && str_contains($card,'Active in 24h <strong>4</strong>')
                && str_contains($card,'filter=online') && str_contains($card,'filter=active'),'Separate online and daily totals and links');
            $active=$guest->request($day);
            foreach ([$active,$card] as $body) {
                foreach (['Zen &amp; Oak','LocalVisit','EarlierToday','昨日'] as $name)
                    check(str_contains($body,$name),'Visible daily member '.$name);
                foreach (['Expired','AheadOfClock','LegacyOnly','BlockedMember','PrivateStats','LocalUnlisted','PrivateVisit',
                    'PrivateHistory','PrivateOld','PrivateBlocked','PrivateOptOut','presence-private'] as $hidden)
                    check(!str_contains($body,$hidden),'Guest activity excludes '.$hidden);
                check(strpos($body,'Zen &amp; Oak')<strpos($body,'EarlierToday'),'Most recent visits first');
            }
            $body=$guest->request($online);
            check(str_contains($body,'LocalVisit') && !str_contains($body,'EarlierToday') && !str_contains($body,'LegacyOnly'),
                'An imported timestamp alone is not an online session');
            $body=$guest->request($day.'&q=earlier');
            check(str_contains($body,'EarlierToday') && !str_contains($body,'LocalVisit'),'Daily search respects the filter');

            $owner->request('?p=login');
            $owner->action('login',['email'=>'owner@example.test','password'=>$pass]);
            check(!str_contains($summary($owner),'presence-private'),'Administrator role alone cannot view private totals');
            $search='?p=members&q=Private';
            check(!str_contains($owner->request($search),'PrivateHistory'),'unclaimed directory names default private');
            configure('imported_directory','members');
            $visible=$owner->request($search);
            check(str_contains($visible,'PrivateHistory') && !str_contains($visible,'PrivateOptOut') && !str_contains($visible,'PrivateBlocked'),'member names respect blocks and privacy');
            check(!str_contains($guest->request($search),'PrivateHistory'),'guest excluded from member-only directory');
            configure('imported_directory','public');
            $member('PrivateMail@example.test',87000,['listed'=>0],true);
            $member('PrivateClaimed',87000,['listed'=>0,'password'=>'not-a-login'],true);
            $public=$guest->request($search);
            check(str_contains($public,'PrivateHistory') && !str_contains($public,'PrivateMail@') && !str_contains($public,'PrivateClaimed'),'public names omit emails and claimed opt-outs');
            $guest->request('?p=member&id=13',null,404);
            configure('imported_directory','private');
            $owner->unlockAdmin($pass);
            foreach ([$summary($owner),$owner->request($day)] as $body)
                check(str_contains($body,'Imported · Unlisted · Active in 24h <strong>2</strong>')
                    && !str_contains($body,'PrivateVisit') && !str_contains($body,'PrivateHistory'),
                    'Unlocked administrator sees only the eligible unlisted import count');
            check(!str_contains($summary($guest),'presence-private'),'No private totals cross sessions');
            $owner->action('admin-lock');
            check(!str_contains($summary($owner),'presence-private'),'Lock hides private totals immediately');

            for ($i=1;$i<=PAGE+1;$i++) $member('Daily reader '.$i,10000+$i);
            $body=$guest->request($day.'&q=Daily');
            check(str_contains($body,'rel="next"') && str_contains($body,'q=Daily&amp;filter=active')
                && !str_contains($body,'Daily reader 21'),'Daily list paginates with its filter');
            check(str_contains($guest->request($day.'&q=Daily&page=2'),'Daily reader 21'),'Second page of daily members');
            check(substr_count($summary($guest),'?p=member&amp;id=')===6,'Summary limits names, not the directory');
            configure('online_visibility','members');
            check(!str_contains($summary($guest),'Guests') && !str_contains($guest->request($day),'<b>Guests</b>'),
                'Members-only display omits guest count');
            configure('online_visibility','off');
            foreach ([$guest,$owner] as $client) {
                $client->request($day,null,404);
                $client->request($online,null,404);
                foreach ([$client->request(),$client->request('?p=members')] as $body)
                    check(!str_contains($body,'filter=active') && !str_contains($body,'filter=online') &&
                        !str_contains($body,'Active in 24h'),'Disabled activity hides links and counts');
            }
            configure('imported_directory','public');
            configure('imported_portraits','1');
            add('imports',['source'=>'mysql-backup','version'=>5,'digest'=>str_repeat('b',64),'completed'=>time()]);
            $thread=add('topics',['board'=>1,'title'=>'Mixed audiences','created'=>1,'updated'=>2]);
            $writers=[];
            foreach (['0','1'] as $hidden) {
                $team=add('teams',['name'=>'Team '.$hidden]);
                $rules=['g_hide_from_list'=>$hidden,'g_view_board'=>'1'];
                add('legacy',['kind'=>'groups','source_id'=>(string)$team,'local_id'=>$team,
                    'original'=>json_encode(['original'=>$rules],JSON_THROW_ON_ERROR)]);
                $uid=add('users',['name'=>'Imported writer '.$hidden,'email'=>'writer'.$hidden.'@example.test','joined'=>1,'listed'=>0]);
                $writers[]=$uid;
                add('legacy',['kind'=>'members','source_id'=>(string)$uid,'local_id'=>$uid,'original'=>'{}']);
                add('membership',['user'=>$uid,'team'=>$team,'main'=>1]);
                add('posts',['topic'=>$thread,'author'=>$uid,'body'=>'Shared post','created'=>$uid]);
            }
            $topicPage='?p=topic&id='.$thread;
            $body=$guest->request($topicPage);
            check(str_contains($body,'href="?p=member&amp;id='.$writers[0].'"') &&
                !str_contains($body,'href="?p=member&amp;id='.$writers[1].'"'),'Same-page portraits honor individual group membership');
            $guest->request('?p=member&id='.$writers[0]);
            $guest->request('?p=member&id='.$writers[1],null,404);
            query("UPDATE legacy SET original='{}' WHERE kind='groups'");
            $guest->request('?p=member&id='.$writers[0],null,404);
            check(!str_contains($guest->request($topicPage),'href="?p=member&amp;id='.$writers[0].'"'),
                'Concealed imported groups take effect on the next request');
        });
        verifyDatabase();
        echo "Active member visibility, migration history and directory checks passed.\n";
    } finally {
        $db=$prior;
        foreach ($restore as $key=>$value) putenv($value===false?$key:$key.'='.$value);
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    activeUsersTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
