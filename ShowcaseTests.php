<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/tests.php';
require_once __DIR__.'/showcase.php';

function exerciseShowcase(): void {
    global $db;
    putenv('CX_DATA='.__DIR__.'/unused');
    putenv('CX_DB_DRIVER=mysql');
    putenv('CX_HTTPS=1');
    putenv('CX_PASSWORD=unused');
    $root=showcaseWorkspace();
    check(getenv('CX_PASSWORD')===false && getenv('CX_HTTPS')===false
        && dataDir()===$root && DatabaseConfig::driver()==='sqlite','fresh isolated environment');
    $log=$root.'/test.log';
    $server=null;
    try {
        showcaseAssets($root.'/web');
        $secret=bin2hex(random_bytes(12));
        showcaseSeed($secret);
        $db=connect();
        foreach (['boards'=>11,'topics'=>17,'posts'=>49,'downloads'=>4,'events'=>4,'site_pages'=>7] as $table=>$count)
            check((int)value("SELECT COUNT(*) FROM $table")===$count,'sample '.$table);
        check(value("SELECT name FROM users WHERE password IS NOT NULL")==='Visitor','temporary member');
        check(value("SELECT t.title FROM topics t JOIN users u ON u.id=t.author JOIN boards b ON b.id=t.board
            WHERE b.name='Introductions' AND u.name='CommunityEx' ORDER BY t.updated DESC LIMIT 1")==='Welcome to CommunityEx','welcome author');
        check(setting('registration')==='closed' && setting('attachment_types')==='','local limits');
        rejects(fn()=>demoSample($db),'fresh installation');
        check(value('SELECT COUNT(*) FROM posts')===49,'re-seeding leaves posts alone');
        $socket=stream_socket_server('tcp://127.0.0.1:0');
        $host=stream_socket_get_name($socket,false);
        fclose($socket);
        $ini=php_ini_loaded_file();
        $server=proc_open([PHP_BINARY,...($ini?['-c',$ini]:[]),'-d','display_errors=0','-d','log_errors=1','-d','error_reporting=-1',
            '-S',$host,'-t',$root.'/web',__DIR__.'/DemoRouter.php'],
            [0=>['pipe','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes,__DIR__,null,['bypass_shell'=>true]);
        ensure(is_resource($server),'Cannot start demo server.');
        for ($i=0;$i<80;$i++) {
            if ($probe=@stream_socket_client('tcp://'.$host,$error,$message,0.1)) {fclose($probe);break;}
            usleep(40000);
        }
        $client=new TestClient('http://'.$host,false);
        $home=$client->request();
        foreach (['data-exchange','ex-hero','Welcome to CommunityEx','/cx-exchange.css','/pages/communityex-install/',DemoShowcase::releaseUrl()] as $marker)
            check(str_contains($home,$marker),'home includes '.$marker);
        foreach (['cx-exchange.css','cx-exchange.svg','cx-bubbles.svg','app.js','theme.css'] as $asset)
            check(hash('sha256',$client->request($asset))===hash_file('sha256',$root.'/web/'.$asset),'asset '.$asset);
        foreach (['install','welcome','download','docs','migrate'] as $slug)
            check(str_contains($client->request('pages/communityex-'.$slug.'/'),'ex-docs'),'guide '.$slug);
        foreach (['forums/','activity/','members/','events/','gallery/','forum/2-introductions/'] as $path)
            check(str_contains($client->request($path),'cx-exchange.css'),'route '.$path);
        $all=$client->request('downloads/');
        check(substr_count($all,'>Demo data</span>')>=3 && str_contains($all,'Official release'),'distinguish demo files');
        $catalog=$client->request('downloads/?q=CommunityEx');
        check(str_contains($catalog,'Official release') && substr_count($catalog,'class="file-title"')===1,'search releases');
        $github=$client->request('?p=search&q=gItHuB');
        check(str_contains($github,'resource-results') && str_contains($github,'communityex-docs')
            && preg_match('~downloads/4-communityex(?:-[a-z0-9-]+)?/~',$github) && !str_contains($github,'No topics found.'),'global search finds GitHub guides and release');
        check(str_contains($client->request('downloads/?q=github'),'Official release'),'filter by release description');
        check(str_contains($client->request('downloads/4/'),DemoShowcase::releaseUrl().'.sha256'),'release checksum');
        foreach (['community.sqlite','showcase.php','DemoRouter.php','ReleaseFiles.json'] as $path)
            $client->request($path,null,404);
        $client->request('?p=login');
        $client->action('login',['email'=>'Visitor','password'=>$secret]);
        $post='My first local message';
        $path='topic/17-welcome-to-communityex/';
        $client->request($path);
        $client->action('reply',['id'=>17,'body'=>$post]);
        check(str_contains($client->request($path),$post),'member reply');
        $client->action('theme-pick',['choice'=>'3']);
        check(!str_contains($client->request(),'<html data-exchange'),'theme choice');
        check(!preg_match('/PHP (?:Warning|Notice|Deprecated|Fatal)|CommunityEx: /',file_get_contents($log)),'server log is clean');
    } finally {
        if (is_resource($server)) {proc_terminate($server);proc_close($server);}
        $db=null;
        clearTestDir($root);
    }
}
exerciseShowcase();
echo "PASS $checks local demo checks.\n";
