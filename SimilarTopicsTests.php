<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/SimilarTopics.php';
require_once __DIR__.'/Flood.php';

function similarTopicsTests(string $dir): void {
    global $db,$boards,$me;
    $old=[$db??null,$boards??[],$me??null];
    $site=$dir.'/related-'.bin2hex(random_bytes(8));
    ensure(mkdir($site,0700),'Cannot create suggestions fixture.');
    $env=[];
    foreach (['CX_DB_DRIVER'=>'sqlite','CX_DATA'=>$site,'CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,
        'CX_SECURITY_PROFILE'=>'standard','CX_AUDIT_KEY'=>null,'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null] as $key=>$value) {
        $env[$key]=getenv($key);
        putenv($value===null?$key:$key.'='.$value);
    }
    try {
        $db=connect(true);
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Reader'=>'member','Helper'=>'moderator'] as $name=>$role)
            add('users',compact('name','role')+['joined'=>1,'email'=>strtolower($name).'@example.test','password'=>$hash]);
        add('boards',['name'=>'Public','access'=>'public']);
        add('boards',['name'=>'Restricted','access'=>'groups','kind'=>'category']);
        add('boards',['name'=>'Child','access'=>'public','parent'=>2]);
        add('boards',['name'=>'Read only','access'=>'public','readonly'=>1]);
        add('boards',['name'=>'Staff area','access'=>'admin']);
        add('boards',['name'=>'Large board','access'=>'public']);
        add('teams',['name'=>'Private members']);
        add('grants',['board'=>2,'team'=>1]);
        $insert=static function(int $board,string $title,string $tags='',int $hidden=0,int $state=0,int $stamp=100):int {
            $topic=add('topics',compact('board','title','tags','hidden')+['author'=>2,'created'=>10,'updated'=>$stamp]);
            add('posts',compact('topic')+['author'=>2,'created'=>10,'body'=>'Body marker','hidden'=>$state]);
            return $topic;
        };
        $id=$insert(1,'Café lighting','studio');
        $exact=$insert(1,'CAFÉ LIGHTING!');
        $tag=$insert(1,'Composition guide','Camera, Studio');
        $partial=$insert(1,'Lighting <practice> & tips');
        $hidden=$insert(1,'Lighting suppressed','',1);
        $insert(1,'Lighting pending','',2);
        $insert(1,'Lighting post hidden','',0,1);
        $insert(1,'Lighting post pending','',0,2);
        $insert(1,'Unrelated subject');
        $insert(3,'Lighting private');
        $insert(4,'Lighting archived');
        $insert(5,'Lighting staff');
        $oldest=$insert(6,'Exact title');
        for ($i=1;$i<=121;$i++) $insert(6,'Title number '.$i,'',0,0,100+$i);
        $me=null;$boards=accessible(null);
        $ids=static fn(...$args)=>array_column(similarTopicsFor(...$args),'id');
        check($ids(1,'Café lighting','studio',$id)===[$exact,$tag,$partial],'Unicode title, tag and word ranking with source exclusion');
        check(!$ids(1,'!!!') && !$ids(1,'Body marker') && !$ids(1,'xyz'),'empty or unrelated subjects and post bodies ignored');
        check(!$ids(2,'Lighting') && !$ids(3,'Lighting') && !$ids(5,'Lighting') && !$ids(999,'Lighting'),'unknown and private ancestors excluded');
        $window=$ids(6,'Exact title');
        check(count($window)===5 && !in_array($oldest,$window,true) && $window===range($oldest+121,$oldest+117),
            'candidate bound, output bound and recency tie break');
        configure('member_search','1');
        check(!$ids(1,'Lighting'),'guest search policy honored');
        configure('member_search','0');
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        withServer($site,static function(string $base)use($password,$id,$exact,$tag,$partial,$hidden) {
            $guest=new TestClient($base);
            $owner=new TestClient($base);
            $member=new TestClient($base);
            $helper=new TestClient($base);
            foreach ([[$owner,'owner'],[$member,'reader'],[$helper,'helper']] as [$client,$name]) {
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request('?p=members');
            }
            $topic='?p=topic&id='.$id;
            $page=$guest->request($topic);
            check(str_contains($page,'data-similar-topics') && str_contains($page,'Lighting &lt;practice&gt; &amp; tips') &&
                !str_contains($page,'Lighting <practice>') && !str_contains($page,'Lighting suppressed'),'escaped public suggestions');
            check(!str_contains($helper->request('?p=topic&id='.$hidden),'data-similar-topics'),'hidden source has no suggestions');
            check(!str_contains($member->request('?p=topic&id='.$partial),'data-similar-picker'),'no picker on replies');
            $new=$member->request('?p=new&id=1');
            check(str_contains($new,'data-similar-picker') && str_contains($new,'similar-topics.js?v=1'),'new topic picker loaded');
            $draft=['board'=>1,'title'=>'Café lighting','tags'=>'studio'];
            $guest->action('similar-topics',$draft,403);
            $member->request('',['action'=>'similar-topics','csrf'=>'expired']+$draft,403);
            foreach ([3=>404,4=>403,5=>404,999=>404] as $board=>$status)
                $member->action('similar-topics',['board'=>$board]+$draft,$status);
            $member->action('similar-topics',['title'=>str_repeat('a',181)]+$draft,422);
            $member->action('similar-topics',['tags'=>str_repeat('a',151)]+$draft,422);
            $before=value('SELECT count(*) FROM topics');
            $json=$member->action('similar-topics',$draft,200);
            $data=json_decode($json,true,8,JSON_THROW_ON_ERROR)['topics'];
            check(array_map('intval',array_column($data,'id'))===[$id,$exact,$tag,$partial] && array_keys($data[0])===['title','id'],
                'picker returns only eligible topic titles and identifiers');
            check(!str_contains($json,'Body marker') && !str_contains($json,'<practice>') && value('SELECT count(*) FROM topics')===$before,
                'draft checks publish nothing and exclude post content');
            check(stripos($member->headers,'application/json')!==false && stripos($member->headers,'no-store')!==false,'uncached JSON');
            $adminResults=$owner->action('similar-topics',$draft,200);
            check(!str_contains($adminResults,'suppressed') && !str_contains($adminResults,'pending') &&
                !str_contains($adminResults,'private') && !str_contains($adminResults,'staff'),'even privileged suggestions stay in one forum and hide pending content');
            add('membership',['user'=>2,'team'=>1,'main'=>0]);
            check(str_contains($member->action('similar-topics',['board'=>3]+$draft,200),'Lighting private'),'secondary group permits selected child');
            query('DELETE FROM membership WHERE user=2');
            $member->action('similar-topics',['board'=>3]+$draft,404);
            $controls=$owner->request('?p=posting-controls');
            check(str_contains($controls,'name="similar_topics" checked') && str_contains($controls,'name="similar_topics_compose" checked'),
                'both settings initially enabled');
            $settings=['search_area'=>'all','similar_topics_present'=>'1'];
            foreach (postingSettings() as $key=>[$label,$default]) $settings[$key]=(string)$default;
            $member->action('posting-controls',$settings,403);
            $helper->action('posting-controls',$settings,403);
            $owner->action('posting-controls',['similar_topics_compose'=>'invalid']+$settings,422);
            check(setting('similar_topics','1')==='1','invalid settings roll back');
            $owner->action('posting-controls',['similar_topics_compose'=>'on']+$settings);
            check(!str_contains($member->request($topic),'data-similar-topics') &&
                str_contains($member->request('?p=new'),'data-similar-picker'),'discussion setting independent');
            $owner->action('posting-controls',['similar_topics'=>'on','member_search'=>'on']+$settings);
            check(str_contains($member->request($topic),'data-similar-topics') && !str_contains($guest->request($topic),'data-similar-topics'),
                'member-only search policy hides guest panel');
            check(!str_contains($member->request('?p=new'),'data-similar-picker'),'composer disabled');
            $member->action('similar-topics',$draft,403);
            $owner->action('posting-controls',['similar_topics_compose'=>'on','search_min_chars'=>'4',
                'flood_search-member_hits'=>'1','flood_search-member_seconds'=>'200']+$settings);
            $member->action('similar-topics',['title'=>'abc']+$draft,422);
            $member->action('similar-topics',$draft,200);
            $member->action('similar-topics',$draft,429);
        });
        echo "Similar topics, visibility, composer and settings checks passed.\n";
    } finally {
        [$db,$boards,$me]=$old;
        foreach ($env as $key=>$value) putenv($value===false?$key:$key.'='.$value);
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    similarTopicsTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
