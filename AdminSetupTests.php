<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/AdminSession.php';
require_once __DIR__.'/Views.php';
require_once __DIR__.'/AdminSetup.php';

function adminSetupTests(): void {
    global $db,$admin;
    $saved=[$db??null,$admin??false,$_SESSION??[],AdminSession::eligible()];
    $prior=getenv('CX_SMTP_PASSWORD');
    $marker=bin2hex(random_bytes(12));
    $capture=static function(callable $render):string {
        ob_start();
        try {$render();return ob_get_contents();}
        finally {ob_end_clean();}
    };
    try {
        putenv('CX_SMTP_PASSWORD='.$marker);
        $db=new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE settings(name TEXT PRIMARY KEY,value TEXT)');
        configure('title',$marker);
        $db->exec('PRAGMA query_only=ON');
        check(adminSection('setup-guides') && ADMIN_NAV['Configuration']['setup-guides']==='Setup guides','configuration route');
        foreach ([null,'member','moderator','admin'] as $role) {
            $user=$role?['id'=>5,'version'=>1,'role'=>$role]:null;
            $_SESSION=['csrf'=>'test-token'];
            $admin=AdminSession::resolve($user);
            check(!$admin && AdminSession::promptFor('setup-guides')===($role==='admin'),'only eligible administrators get the unlock prompt');
            try {
                $capture('adminSetupPage');
                check(false,'page requires administration');
            } catch (Problem $e) {check($e->getCode()===403,'locked page rejects request');}
        }
        $user=['id'=>5,'version'=>1,'role'=>'admin'];
        $_SESSION['admin_grant']=['id'=>5,'version'=>1,'at'=>time()];
        $admin=AdminSession::resolve($user);
        check($admin && !AdminSession::promptFor('setup-guides'),'unlocked request');
        $nav=$capture(fn()=>adminNav('setup-guides'));
        check(str_contains($nav,'href="?p=setup-guides" aria-current="page"'),'active guide navigation');
        $html=$capture('adminSetupPage');
        check(!str_contains($html,$marker) && !str_contains($html,'test-token'),'no private configuration or session content');
        check(!preg_match('~<(?:form|button|input|script|img|iframe)\b~i',$html),'no mutations or external resources');
        preg_match_all('~href="([^"]+)"~',$html,$matches);
        foreach ($matches[1] as $url) {
            if (str_starts_with($url,'#')) {
                check(str_contains($html,'id="'.substr($url,1).'"'),'local section exists');
            } else {
                check(preg_match('~^\?p=([a-z-]+)(?:#[a-z-]+)?$~D',$url,$parts)===1 && adminSection($parts[1]),'internal settings link '.$url);
            }
        }
        foreach (['#setup-server','#setup-community','#setup-services','#setup-operations','?p=general','?p=guard',
            '?p=email#mail-transport','?p=commerce-admin#payment-setup','?p=chat-admin#call-setup','?p=site-controls#advertising',
            '?p=storage','?p=imports','?p=updates'] as $link)
            check(in_array($link,$matches[1],true),'guide links to '.$link);
        foreach (['CX_DATA','php console.php check','php import-worker.php --watch','php console.php backup FILE',
            'php console.php native-storage','php console.php notification-mail','php console.php rss-refresh'] as $hint)
            check(str_contains($html,$hint),'operator steps cover '.$hint);
        $_SESSION['admin_grant']['at']-=AdminSession::LIFETIME;
        $admin=AdminSession::resolve($user);
        check(!$admin && AdminSession::promptFor('setup-guides'),'expired grant requires a new unlock');
        rejects(fn()=>$capture('adminSetupPage'),'Administrator access required');
        echo "Setup guides, internal controls and administrator permissions passed.\n";
    } finally {
        putenv($prior===false?'CX_SMTP_PASSWORD':'CX_SMTP_PASSWORD='.$prior);
        $user=$saved[3]?['id'=>5,'version'=>1,'role'=>'admin']:null;
        $_SESSION=[];
        AdminSession::resolve($user);
        [$db,$admin,$_SESSION]=$saved;
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    adminSetupTests();
    echo "PASS $checks assertions.\n";
}
