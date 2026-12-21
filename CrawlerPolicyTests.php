<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/Views.php';
require_once __DIR__.'/CrawlerPolicy.php';

// Exercise the same settings and preview paths without contacting any crawler.
function crawlerPolicyTests(): void {
    global $db,$admin,$me;
    $saved=[$db??null,$admin??false,$me??null,$_POST,$_GET,$_SESSION??[],$_SERVER];
    $env=[];
    foreach (['CX_SECURITY_PROFILE','CX_AUDIT_KEY'] as $key) {
        $env[$key]=getenv($key);
        putenv($key);
    }
    $capture=static function():string {
        ob_start();
        try {CrawlerPolicy::page();return ob_get_contents();}
        finally {ob_end_clean();}
    };
    try {
        $db=new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE settings(name TEXT PRIMARY KEY,value TEXT);
            CREATE TABLE audit(id INTEGER PRIMARY KEY,actor INTEGER,event TEXT,created INTEGER)');
        $_SESSION=['csrf'=>'fixture'];
        $_SERVER['SCRIPT_NAME']='/Talk/Boards/index.php';
        $_SERVER['HTTP_HOST']='untrusted.example.test';
        $_SERVER['REQUEST_METHOD']='GET';
        $_GET=['p'=>'crawlers','download'=>'1'];
        $db->beginTransaction();
        $admin=false;
        $me=['id'=>1,'role'=>'admin'];
        // An account role alone never grants access to the operator download.
        rejects($capture,'Administrator access required');
        rejects(fn()=>CrawlerPolicy::download(),'Administrator access required');
        rejects(fn()=>CrawlerPolicy::save(),'Administrator access required');
        $admin=true;
        $base='https://www.example.test:8443/Talk/Boards/';
        configure('seo_url',$base);
        $html=$capture();
        check(substr_count($html,'value="inherit" selected')===3 && !str_contains($html,'download=1'),'all three controls default to inherit');
        rejects(fn()=>CrawlerPolicy::download(),'at least one explicit crawler rule');
        $choice=['OAI-SearchBot'=>'allow','GPTBot'=>'disallow','Google-Extended'=>'inherit'];
        foreach ([null,'allow',[],['GPTBot'=>'allow'],$choice+['*'=>'allow'],['GPTBot'=>['allow']]+$choice,
            ['OAI-SearchBot'=>"allow\nAllow: /"]+$choice,['Google-Extended'=>0]+$choice] as $invalid) {
            $_POST=['crawler'=>$invalid];
            rejects(fn()=>CrawlerPolicy::save(),'Choose one preference');
        }
        check(setting('crawler_policy')==='' && !value('SELECT count(*) FROM audit'),'invalid settings never mutate the database');
        $_POST=['crawler'=>$choice];
        check(CrawlerPolicy::save()==='?p=crawlers' && json_decode(setting('crawler_policy'),true)===$choice,'saved crawler selections');
        check((int)value('SELECT actor FROM audit')===1,'preference update audited');
        $html=$capture();
        check(str_contains($html,"User-agent: OAI-SearchBot\nAllow: /Talk/Boards/\n\nUser-agent: GPTBot\nDisallow: /Talk/Boards/\n")
            && !str_contains($html,'User-agent: Google-Extended') && str_contains($html,'?p=crawlers&amp;download=1'),'only explicit choices exported');
        check(!str_contains($html,'untrusted.example.test') && !str_contains($html,'www.example.test'),'preview omits host names');
        foreach (['','http://www.example.test/Talk/Boards/','https://www.example.test/','https://www.example.test/talk/boards/',
            'https://www.example.test/Talk/../Boards/',$base.'?abc',$base.'#fragment',$base."\r\n",'https://user@www.example.test/Talk/Boards/'] as $invalid) {
            configure('seo_url',$invalid);
            $html=$capture();
            check(str_contains($html,'General settings') && !str_contains($html,'download=1') && !str_contains($html,'User-agent:'),'bad or mismatched site address cannot broaden the rules');
            rejects(fn()=>CrawlerPolicy::download(),'Check your public site address');
        }
        $_SERVER['SCRIPT_NAME']='/index.php';
        configure('seo_url','https://www.example.test');
        $_POST=['crawler'=>['GPTBot'=>'inherit','Google-Extended'=>'disallow','OAI-SearchBot'=>'inherit']];
        CrawlerPolicy::save();
        $html=$capture();
        check(str_contains($html,"User-agent: Google-Extended\nDisallow: /\n") && substr_count($html,'User-agent:')===1,'root installation and independent product token');
        $_GET['host']='ignored.example.test';
        rejects(fn()=>CrawlerPolicy::download(),'Unknown download');
        unset($_GET['host']);
        $_SERVER['REQUEST_METHOD']='POST';
        rejects(fn()=>CrawlerPolicy::download(),'Method not allowed');
        configure('crawler_policy','{"GPTBot":"allow"}');
        check(!str_contains($capture(),'download=1'),'malformed settings omit all directives');
        $db->rollBack();
        rejects(fn()=>CrawlerPolicy::save(),'Administrator access required');
        echo "Crawler preferences, operator unlock, installation scope and merge preview passed.\n";
    } finally {
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
        [$db,$admin,$me,$_POST,$_GET,$_SESSION,$_SERVER]=$saved;
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    crawlerPolicyTests();
    echo "PASS $checks assertions.\n";
}
