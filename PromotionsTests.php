<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/Promotions.php';
require_once __DIR__.'/Actions.php';

function promotionsTests(string $dir): void {
    global $db,$admin,$me;
    $prior=[$db??null,$admin??false,$me??null,$_SESSION??[],$_POST,$_SERVER];
    $env=[];
    foreach (['CX_SECURITY_PROFILE'=>'standard','CX_DATA'=>$dir,'CX_AUDIT_KEY'=>null,'CX_ACTIVATION_REVIEW_GROUPS'=>null] as $key=>$v) {
        $env[$key]=getenv($key);
        putenv($v===null?$key:$key.'='.$v);
    }
    try {
        $db=connect(true,':memory:');
        $admin=true;
        $_SERVER['REQUEST_METHOD']='POST';
        $_SESSION=['uid'=>1,'version'=>1,'csrf'=>bin2hex(random_bytes(16))];
        foreach (['Owner','Qualified','Manual','Primary','Helper','Blocked','Pending','Recent','Hidden','Less','Second admin'] as $i=>$name)
            add('users',['name'=>$name,'role'=>match($i){0,10=>'admin',4=>'moderator',default=>'member'},
                'password'=>$i===6?null:'placeholder','joined'=>$i===7?time():1,'blocked'=>(int)($i===5),'reputation'=>$i===9?1:10]);
        $me=one('SELECT * FROM users WHERE id=1');
        foreach (['Readers','Staff','Restricted','Source','GLOBAL_MODERATORS','Renamed'] as $name) add('teams',compact('name'));
        add('legacy',['kind'=>'groups','source_id'=>'16','local_id'=>6,'original'=>'{"name":"Forum_Staff"}']);
        add('legacy',['kind'=>'groups','source_id'=>'14','local_id'=>4,'original'=>'{"original":{"g_access_cp":"1"}}']);
        add('membership',['user'=>3,'team'=>1,'main'=>0]);
        add('membership',['user'=>4,'team'=>1,'main'=>1]);
        add('boards',['name'=>'Example']);
        foreach ([0,1] as $hidden) add('topics',compact('hidden')+['title'=>'Thread','board'=>1,'created'=>1,'updated'=>1]);
        for ($uid=1;$uid<=11;$uid++) {
            add('posts',['topic'=>1,'author'=>$uid,'body'=>'Message','hidden'=>(int)($uid===9),'created'=>1]);
            add('posts',['topic'=>2,'author'=>$uid,'body'=>'Message','created'=>1]);
        }
        $post=static function(string $action,int $team,array $fields=[]) {
            $_POST=$fields+['id'=>(string)$team,'csrf'=>$_SESSION['csrf']];
            return atomic(fn()=>promotionAction('promotion-'.$action,$team,1));
        };
        $criteria=['team'=>'1','days'=>'7','posts'=>'1','reputation'=>'2','reverse'=>'1'];
        check(runPromotions()['rules']===0,'no implicit promotions');
        rejects(fn()=>$post('preview',0,array_fill_keys(['days','posts','reputation'],'0')+$criteria),'positive threshold');
        rejects(fn()=>$post('preview',0,['team'=>'2']+$criteria),'manual review');
        rejects(fn()=>$post('preview',0,['team'=>'4']+$criteria),'manual review');
        rejects(fn()=>$post('preview',0,['team'=>'5']+$criteria),'manual review');
        rejects(fn()=>$post('preview',0,['team'=>'6']+$criteria),'manual review');
        putenv('CX_ACTIVATION_REVIEW_GROUPS=3');
        rejects(fn()=>$post('preview',0,['team'=>'3']+$criteria),'manual review');
        putenv('CX_ACTIVATION_REVIEW_GROUPS');
        $post('preview',0,$criteria);
        $preview=$_SESSION['promotion_preview'];
        check(array_keys($preview['batch']['changes'])===[2] && !promotionRules(),'preview guards roles, hidden content and imported accounts');
        $confirm=['token'=>$preview['token'],'confirm'=>'1'];
        rejects(fn()=>$post('enable',1,['csrf'=>'expired']+$confirm),'Reload the administrator');
        query("UPDATE users SET role='member' WHERE id=1");
        rejects(fn()=>$post('enable',1,$confirm),'Administrator access');
        query("UPDATE users SET role='admin',version=version+1 WHERE id=1");
        rejects(fn()=>$post('enable',1,$confirm),'Administrator access');
        $_SESSION['version']=2;
        rejects(fn()=>$post('enable',1,$confirm),'preview has changed');
        $post('preview',0,$criteria);
        $_SESSION['promotion_preview']['expires']=time()-1;
        rejects(fn()=>$post('enable',1,['token'=>$_SESSION['promotion_preview']['token'],'confirm'=>'1']),'preview has changed');
        $post('preview',0,$criteria);
        $confirm=['token'=>$_SESSION['promotion_preview']['token'],'confirm'=>'1'];
        query('UPDATE users SET reputation=1 WHERE id=2');
        rejects(fn()=>$post('enable',1,$confirm),'preview has changed');
        query('UPDATE users SET reputation=10 WHERE id=2');
        $post('preview',0,$criteria);
        $post('enable',1,['token'=>$_SESSION['promotion_preview']['token'],'confirm'=>'1']);
        check(value('SELECT count(*) FROM membership')===2,'enabling waits for a run');
        rejects(fn()=>$post('enable',1,$confirm),'preview has changed');
        $revision=['revision'=>promotionRules()[1]['revision']];
        $post('run',1,$revision);
        check(value('SELECT main FROM membership WHERE user=2 AND team=1')===0 && value('SELECT version FROM users WHERE id=2')===2,
            'web run adds a secondary group and invalidates sessions');
        check(runPromotions()['added']===0 && value('SELECT count(*) FROM membership')===3,'scheduled retry is idempotent');
        query('UPDATE users SET reputation=0 WHERE id IN (2,3,4)');
        check(runPromotions()['removed']===1 && value('SELECT count(*) FROM membership')===2 &&
            value('SELECT main FROM membership WHERE user=4')===1,'only rule-owned secondary memberships reverse');
        check(value('SELECT count(*) FROM audit WHERE actor IS NULL')===1 && value('SELECT version FROM users WHERE id=2')===3,
            'scheduled reversal audited and sessions revoked');
        query('UPDATE users SET reputation=3 WHERE id=2');
        $db->exec("CREATE TRIGGER reject_audit BEFORE INSERT ON audit BEGIN SELECT RAISE(ABORT,'audit rejected'); END");
        rejects(fn()=>runPromotions(),'audit rejected');
        check(!value('SELECT 1 FROM membership WHERE user=2') && value('SELECT version FROM users WHERE id=2')===3,'audit failure rolls back changes');
        $db->exec('DROP TRIGGER reject_audit');
        check(runPromotions()['added']===1,'requalification supported');
        atomic(fn()=>promotionManualChange(2,1));
        query('UPDATE users SET reputation=0 WHERE id=2');
        check(runPromotions()['removed']===0,'manual confirmation protects automatic grant');
        atomic(static function() {
            query('DELETE FROM membership WHERE user=2 AND team=1');
            promotionManualChange(2,1);
        });
        query('UPDATE users SET reputation=4 WHERE id=2');
        check(runPromotions()['added']===0,'manual revocation survives reevaluation');
        for ($i=0;$i<PROMOTION_BATCH+3;++$i) {
            $uid=add('users',['name'=>'Account '.$i,'password'=>'placeholder','joined'=>1,'reputation'=>6]);
            add('posts',['topic'=>1,'author'=>$uid,'created'=>3,'body'=>'Example']);
        }
        $first=runPromotions();$second=runPromotions();
        check($first['checked']===PROMOTION_BATCH && !$first['cyclesCompleted'] && $second['cyclesCompleted']===1
            && $first['added']+$second['added']===PROMOTION_BATCH+3,'bounded work resumes at the next account');
        $post('pause',1,$revision);
        check(runPromotions()['rules']===0,'pause prevents processing');
        rejects(fn()=>$post('run',1,$revision),'Rule changed');
        $post('retire',1,['revision'=>promotionRules()[1]['revision'],'confirm'=>'1']);
        check(!promotionRules() && value('SELECT count(*) FROM membership')===PROMOTION_BATCH+5,'retire leaves memberships intact');
    } finally {
        [$db,$admin,$me,$_SESSION,$_POST,$_SERVER]=$prior;
        foreach ($env as $key=>$v) putenv($v===false?$key:$key.'='.$v);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    promotionsTests(sys_get_temp_dir());
    echo "PASS $checks promotion assertions.\n";
}
