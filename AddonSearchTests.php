<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/Addons.php';

// The bundled support package supplies the approved labels and field types.
// Its visibility is changed between requests against this disposable site only.
function addonSearchTests(string $dir): void {
    global $db;
    $previous=$db??null;
    $site=$dir.'/addon-search-'.bin2hex(random_bytes(8));
    ensure(mkdir($site,0700),'Cannot create search fixture.');
    $env=[];
    foreach (['CX_DATA'=>$site,'CX_DB_DRIVER'=>'sqlite','CX_LOCAL_ONLY'=>'1','CX_SECURITY_PROFILE'=>'standard',
        'CX_ADDONS_OFF'=>null,'CX_HTTPS'=>null,'CX_AUDIT_KEY'=>null,'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null] as $k=>$v) {
        $env[$k]=getenv($k);
        putenv($v===null?$k:$k.'='.$v);
    }
    try {
        ensure(is_file(__DIR__.'/public/index.php'),'Run php console.php build before search integration tests.');
        $db=connect(true);
        $secret=bin2hex(random_bytes(18));
        $hash=passwordFor($secret);
        foreach (['owner'=>'admin','writer'=>'member','reader'=>'member'] as $name=>$role)
            add('users',['name'=>$name,'role'=>$role,'joined'=>1,'email'=>$name.'@example.test','password'=>$hash]);
        add('teams',['name'=>'Support']);
        add('membership',['team'=>1,'user'=>2,'main'=>1]);
        add('boards',['name'=>'Questions','access'=>'public']);
        add('boards',['name'=>'Private coordination','access'=>'admin']);
        add('boards',['name'=>'Group category','access'=>'groups','kind'=>'category']);
        add('grants',['board'=>3,'team'=>1]);
        add('boards',['name'=>'Restricted child','access'=>'public','parent'=>3]);
        $package=AddonCatalog::package('support-details');
        $set=static function(string $audience='everyone',bool $enabled=true) use($package): void {
            $state=['version'=>$package['version'],'schema'=>$package['schema'],'digest'=>$package['digest'],
                'revision'=>bin2hex(random_bytes(16)),'requires'=>$package['requires'],'priority'=>100,
                'options'=>AddonCatalog::defaults($package),'audience'=>$audience,'enabled'=>$enabled];
            configure(AddonCatalog::KEY,json_encode([$package['id']=>$state],JSON_THROW_ON_ERROR));
        };
        $platform=$package['topicFields']['platform'];
        $choice=array_key_first($platform['items']);
        $label=$platform['items'][$choice];
        $now=time()-50;
        for ($i=1;$i<=26;++$i) {
            $board=match($i){24=>2,25=>4,default=>1};
            $title=match($i){23=>'Hidden subject',24=>'Staff subject',25=>'Group subject',26=>'Old value',default=>'Reference item '.$i};
            add('topics',['board'=>$board,'title'=>$title,'author'=>2,'hidden'=>(int)($i===23),
                'created'=>$now+$i,'updated'=>$i===1?$now-8*86400:$now+$i]);
            add('posts',['topic'=>$i,'author'=>2,'created'=>$now+$i,'body'=>$i===1?'Diagnostic output':'Other details']);
            configure('at:support-details:platform:'.$i,$i===26?'retired-choice':$choice);
            $value=match($i) {
                1=>'9.2%_a',
                26=>'oversized'.str_repeat('z',$package['topicFields']['version']['max']),
                default=>'10.1'
            };
            configure('at:support-details:version:'.$i,$value);
        }
        add('posts',['topic'=>1,'author'=>2,'created'=>$now,'body'=>'Hidden response','hidden'=>1]);
        configure('flood_search-guest_hits','100');
        $filter='?p=search&topic_field=support-details%3Aplatform&field_value='.rawurlencode(mb_strtoupper($label));
        $version='?p=search&topic_field=support-details%3Aversion&field_value=';
        withServer($site,static function(string $origin) use($set,$secret,$filter,$version,$platform,$label) {
            $guest=new TestClient($origin);
            $writer=new TestClient($origin);
            $reader=new TestClient($origin);
            foreach ([[$writer,'writer'],[$reader,'reader']] as [$client,$name]) {
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$secret]);
                $client->request();
            }
            check(!str_contains($guest->request('?p=search'),'name="topic_field"'),'no controls for an uninstalled package');
            $guest->request($filter,null,422);
            $set();
            $menu=$guest->request('?p=search');
            check(str_contains($menu,'name="topic_field"') && str_contains($menu,'name="field_value"')
                && str_contains($menu,'>'.$platform['label'].'</option>'),'authorized search filters');
            $guest->request('?p=search&field_value=9.2',null,422);
            $guest->request('?p=search&topic_field=support-details%3Aversion',null,422);
            $guest->request('?p=search&topic_field=missing%3Aversion&field_value=9.2',null,422);
            $guest->request($version.str_repeat('a',151),null,422);
            $guest->request($version.'ab%0Acd',null,422);
            $result=$guest->request($filter.'&sort=oldest&forum=1&started_by=writer');
            check(str_contains($result,'22 topics') && str_contains($result,'Reference item 1</a>')
                && !str_contains($result,'Reference item 22</a>'),'choice labels, filters and first result page');
            check(str_contains($result,'topic_field=support-details%3Aplatform&amp;field_value=') &&
                str_contains($result,'value="support-details:platform" selected'),'pagination and selection preserve the field');
            $last=$guest->request($filter.'&sort=oldest&page=9999');
            check(str_contains($last,'Reference item 22</a>') && !str_contains($last,'Reference item 1</a>')
                && !str_contains($last,'Hidden subject') && !str_contains($last,'Staff subject')
                && !str_contains($last,'Group subject'),'pager clamps inside authorized results');
            $guest->request($filter.'&forum=2',null,404);
            check(str_contains($guest->request($filter.'&days=7'),'21 topics'),'date scope applies to field-only search');
            check(str_contains($writer->request($filter),'Group subject') &&
                !str_contains($reader->request($filter),'Group subject'),'restricted ancestor and group gate');
            check(str_contains($guest->request($filter.'&q=diagnostic&area=posts'),'1 topic') &&
                str_contains($guest->request($filter.'&q=diagnostic&area=titles'),'No topics found.'),'ordinary filters intersect a field');
            check(str_contains($guest->request($filter.'&q=Hidden%20response&area=posts'),'No topics found.'),'hidden text excluded');
            check(str_contains($guest->request($version.rawurlencode('2%_A')),'Reference item 1</a>') &&
                str_contains($guest->request($version.'9%25'),'No topics found.'),'field phrases use literal substrings');
            check(str_contains($guest->request('?p=search&q=9.2'),'No topics found.'),'ordinary searches exclude custom values');
            check(str_contains($guest->request($version.'oversized'),'No topics found.'),'outdated text values beyond the current maximum stay hidden');
            check(str_contains($guest->request('?p=search&topic_field=support-details%3Aplatform&field_value=retired-choice'),
                'No topics found.'),'removed choice never matches raw storage');
            $set('group-1');
            check(str_contains($writer->request($filter),'23 topics'),'field available to authorized team');
            foreach ([$guest,$reader] as $limited) {
                check(!str_contains($limited->request('?p=search'),'support-details:platform'),'ineligible users see no field');
                $error=$limited->request($filter,null,422);
                check(!str_contains($error,'support-details:platform') && !str_contains($error,'>'.$label.'</option>'),
                    'stale filter discloses no options');
            }
            // The reviewer is outside the group. Only the unlocked approval
            // card may reveal a held topic's submitted details to that admin.
            $owner=new TestClient($origin);
            $owner->request('?p=login');
            $owner->action('login',['email'=>'owner@example.test','password'=>$secret]);
            $ticket=static function(string $html,int $post,string $op='approve'): array {
                check((bool)preg_match('~name="action" value="'.$op.'-post"><input type="hidden" name="id" value="'.$post.
                    '"><input type="hidden" name="revision" value="([a-f0-9]{64})"~',$html,$m),'current post review revision');
                return ['id'=>$post,'revision'=>$m[1]];
            };
            $queue='?p=approvals';
            configure('review_topics_group_1','1');
            $form=$writer->request('?p=new&id=1');
            check((bool)preg_match('/name="addon_fields_revision" value="([a-f0-9]{64})"/',$form,$m),'member field revision');
            $data=['addon_fields_revision'=>$m[1],'addon_fields[support-details][platform]'=>'mac',
                'addon_fields[support-details][version]'=>'Rev <sample> 775'];
            $title='New support question';
            $writer->action('create',['board'=>1,'title'=>$title,'body'=>'Please check this version.']+$data);
            $topic=(int)value('SELECT id FROM topics WHERE hidden=2 AND title=?',[$title]);
            $post=(int)value('SELECT id FROM posts WHERE topic=? AND hidden=2',[$topic]);
            $url='?p=topic&id='.$topic;
            check($post && !str_contains($writer->request($version.'775'),$title),'held fields never appear in search');
            foreach ([$guest,$reader,$writer] as $client)
                check(!str_contains($client->request($queue,null,403),'775'),'admin review unavailable to others');
            $html=$owner->request($queue);
            check(str_contains($html,'Rev &lt;sample&gt; 775') && !str_contains($html,'Rev <sample> 775')
                && str_contains($html,'macOS'),'reviewer sees escaped values and choice labels');
            $approve=$ticket($html,$post);
            configure('at:support-details:version:'.$topic,'Rev 776');
            $owner->action('approve-post',$approve,409);
            $set('group-1',false);
            $html=$owner->request($queue);
            check(!str_contains($html,'Rev 776') && !str_contains($html,'value="approve-post"')
                && str_contains($html,'cannot be reviewed'),'inactive fields withheld during review');
            $owner->action('approve-post',$ticket($html,$post,'decline'),409);
            $set('group-1');
            $html=$owner->request($queue);
            check(str_contains($html,'Rev 776'),'current value visible before decision');
            $owner->action('approve-post',$ticket($html,$post));
            check(str_contains($writer->request($version.'776'),$title) && str_contains($writer->request($url),'Rev 776'),
                'group member can see and search approved details');
            foreach ([$guest,$reader,$owner] as $client)
                check(!str_contains($client->request($url),'Rev 776'),'regular views still enforce the audience');
            configure('review_edits_group_1','1');
            check(!str_contains($writer->request('?p=edit&id='.$post),'name="addon_fields_revision"'),'no fields on edits requiring review');
            $writer->action('edit',['id'=>$post,'body'=>'Changed draft.']+$data,409);
            check(setting('at:support-details:version:'.$topic)==='Rev 776','reviewed edit cannot replace approved details');
            $set('everyone',false);
            $writer->request($filter,null,422);
            $set();
            configure('addons_paused','1');
            $writer->request($filter,null,422);
            configure('addons_paused','0');
            configure('member_search','1');
            $guest->request($filter,null,403);
            configure('search_min_chars','3');
            check(str_contains($reader->request($version.'9'),'at least 3 characters'),'minimum phrase applies to field values');
            configure('flood_search-member_seconds','99');
            configure('flood_search-member_hits','1');
            $reader->request($version.'9.2');
            $reader->request($version.'9.2',null,429);
            check(preg_match('/^Retry-After: [1-9]/mi',$reader->headers)===1,'field searches obey the member flood budget');
        });
        verifyDatabase();
    } finally {
        AddonCatalog::reset();
        $db=$previous;
        foreach ($env as $key=>$v) putenv($v===false?$key:$key.'='.$v);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().'/cx-search-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Private test directory unavailable.');
    try {addonSearchTests($dir); echo "PASS $checks assertions.\n";}
    finally {clearTestDir($dir);}
}
