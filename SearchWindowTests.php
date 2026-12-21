<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/SearchIndex.php';
require_once __DIR__.'/Addons.php';

function searchWindowTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/window-'.bin2hex(random_bytes(8));
    ensure(mkdir($site,0700),'Could not create isolated search window test site.');
    $env=[];
    foreach (['CX_DATA'=>$site,'CX_LOCAL_ONLY'=>'1','CX_ADDONS_OFF'=>null,'CX_DB_DRIVER'=>'sqlite',
        'CX_SECURITY_PROFILE'=>'standard','CX_HTTPS'=>null,'CX_AUDIT_KEY'=>null] as $k=>$v) {
        $env[$k]=getenv($k);
        putenv($v===null?$k:$k.'='.$v);
    }
    try {
        $db=connect(true);
        AddonCatalog::reset();
        $m=AddonCatalog::package('search-window');
        check($m['compatible'] && !SearchIndex::available($db),'no FTS by default');
        if (!SearchIndex::supported($db)) {
            check(str_contains(SearchIndex::status(),'requires SQLite'),'unsupported engine explained');
            rejects(fn()=>SearchIndex::rebuild(true),'FTS5');
            return;
        }
        $enable=static function(bool $on=true,string $days='30') use($m): void {
            configure('addons_registry',json_encode(['search-window'=>[
                'version'=>$m['version'],'schema'=>1,'digest'=>$m['digest'],'priority'=>100,'requires'=>[],
                'audience'=>'admin','revision'=>bin2hex(random_bytes(16)),'enabled'=>$on,'options'=>['days'=>$days]
            ]],JSON_THROW_ON_ERROR));
            AddonCatalog::reset();
        };
        $count=static fn()=>(int)value('SELECT count(*) FROM cx_post_terms');
        $indexed=static fn(int $id)=>(bool)value('SELECT 1 FROM cx_post_terms WHERE rowid=?',[$id]);
        $now=time();
        $past=$now-40*86400;
        $hash=passwordFor($secret=bin2hex(random_bytes(20)));
        add('users',['name'=>'Owner','email'=>'owner@example.test','password'=>$hash,'role'=>'admin','joined'=>1]);
        add('boards',['name'=>'Ideas','access'=>'public']);
        add('boards',['name'=>'Internal','access'=>'admin']);
        foreach (['Recent','Earlier','Secret','Unpublished','Hidden thread','In progress'] as $i=>$title) {
            $created=$i===0?$now:$past;
            $topic=add('topics',['board'=>$i===2?2:1,'title'=>$title,'created'=>$created,'updated'=>$i===5?$now:$created,
                'author'=>1,'hidden'=>(int)($i===4)]);
            add('posts',['topic'=>$topic,'author'=>1,'created'=>$created,'body'=>'Needle 日本語 24%_open','hidden'=>(int)($i===3)]);
        }
        add('posts',['topic'=>6,'author'=>1,'created'=>$now,'body'=>'Recent follow-up']);
        rejects(fn()=>SearchIndex::refresh(),'Enable the Search window');
        $enable();
        check(addonTasks()===1 && !SearchIndex::available($db),'scheduler cannot make a new index');
        child(['search-index','refresh']);
        child(['search-index','status']);
        check($count()===2 && $indexed(1) && $indexed(7) && !$indexed(2) &&
            str_contains(SearchIndex::status(),'30 days'),'only recent posts in FTS');
        $boundary=(int)setting('cx_terms_since');
        query('UPDATE posts SET created=? WHERE id=2',[$boundary]);
        check($indexed(2),'inclusive lower bound');
        query('UPDATE posts SET hidden=1 WHERE id=2');
        check(!$indexed(2),'hidden posts leave FTS');
        query('UPDATE posts SET hidden=0,created=? WHERE id=2',[$boundary-1]);
        check(!$indexed(2),'older visible posts stay outside FTS');
        $late=add('posts',['topic'=>1,'created'=>$past,'body'=>'Late import']);
        check(!$indexed($late),'backdated additions stay outside FTS');
        query('DELETE FROM posts WHERE id=?',[$late]);
        $verify=static function(string $base) use ($secret):void {
            $guest=new TestClient($base);
            foreach (['needle','日本語','24%_o','24'] as $q) {
                $html=$guest->request('?p=search&area=posts&q='.rawurlencode($q));
                check(str_contains($html,'3 topics') && str_contains($html,'Earlier</a>') && str_contains($html,'Recent</a>')
                    && str_contains($html,'In progress</a>') && !str_contains($html,'Secret</a>')
                    && !str_contains($html,'Unpublished</a>') && !str_contains($html,'Hidden thread</a>'),
                    'literal matching across the boundary without leaking hidden or restricted posts');
            }
            $narrow=$guest->request('?p=search&q=needle&days=1&area=posts');
            check(str_contains($narrow,'2 topics') && str_contains($narrow,'In progress</a>') &&
                !str_contains($narrow,'Earlier</a>'),'topic activity date does not discard older replies');
            check(str_contains($guest->request('?p=search&q=needle&area=titles'),'No topics found.'),'post text excluded from title scope');
            $owner=new TestClient($base);
            $owner->request('?p=login');
            $owner->action('login',['email'=>'owner@example.test','password'=>$secret]);
            $owner->request();
            check(str_contains($owner->request('?p=admin'),'php console.php search-index refresh'),'admin guidance');
        };
        withServer($site,$verify);
        $enable(false);
        rejects(fn()=>SearchIndex::refresh(),'Enable the Search window');
        configure('addon_tasks_search-window','{}');
        check(addonTasks()===0 && $count()===2,'disabled window leaves the index alone');
        withServer($site,static function($base):void {
            check(str_contains((new TestClient($base))->request('?p=search&q=needle'),'3 topics'),'old posts searchable without add-on');
        });
        $enable(true,'3651');
        rejects(fn()=>SearchIndex::refresh(),'Enable the Search window');
        $enable(true,'90');
        check(addonTasks()===1 && $count()===2,'changing the horizon needs explicit CLI approval');
        child(['search-index','refresh']);
        check($count()===6 && $indexed(2) && !$indexed(4),'expanded window indexes visible older posts');
        // Move the last boundary back one hour and add a post that will age out.
        $start=(int)setting('cx_terms_since');
        configure('cx_terms_since',(string)($start-3600));
        $aged=add('posts',['topic'=>2,'created'=>$start-1800,'body'=>'Aging text']);
        check($indexed($aged),'new post within the prior window');
        configure('addon_tasks_search-window','{}');
        child(['addon-tasks']);
        check(!$indexed($aged) && $count()===6 && addonTasks()===0 &&
            (int)value('SELECT count(*) FROM posts')===8,'scheduled advance removes only index entries once');
        check(!value('PRAGMA trusted_schema'),'trusted schema stays disabled');
        child(['search-index','build']);
        configure('addon_tasks_search-window','{}');
        check(addonTasks()===1 && $count()===7 && setting('cx_terms_since')==='' && setting('cx_terms_days')==='',
            'full index restored without automatic windowing');
        child(['search-index','remove']);
        check(!SearchIndex::available($db) && value('SELECT count(*) FROM posts')===8,'standard search restored, no posts lost');
        verifyDatabase();
        echo "SQLite search windows, scheduled refresh, search parity and visibility passed.\n";
    } finally {
        AddonCatalog::reset();
        $db=$old;
        foreach ($env as $k=>$v) putenv($v===false?$k:$k.'='.$v);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-window-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create search test folder.');
    try {searchWindowTests($dir); echo "PASS $checks assertions.\n";}
    finally {clearTestDir($dir);}
}
