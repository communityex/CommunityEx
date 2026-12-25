<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

// Standalone developer test. Execute only copies of the distributed
// packages and synthetic fixtures in a fresh private directory.
require_once __DIR__.'/Database.php';
require_once __DIR__.'/Actions.php';
require_once __DIR__.'/Views.php';
require_once __DIR__.'/Events.php';
require_once __DIR__.'/Ads.php';
require_once __DIR__.'/Commerce.php';

function member(): int {
    global $me;
    ensure($me,'Sign in to continue.',403);
    return $me['id'];
}
function param(string $key,string $fallback=''): string {return $_GET[$key]??$fallback;}
function addonHtml(): string {
    ob_start();
    try {addonPage();return ob_get_contents();}
    finally {ob_end_clean();}
}
function loginAs(int $id): void {
    global $me,$admin,$staff,$boards;
    $me=one('SELECT * FROM users WHERE id=? AND blocked=0',[$id]);
    $_SESSION=['csrf'=>'test-csrf','uid'=>$id,'version'=>1];
    $admin=($me['role']??null)==='admin';
    $staff=$admin || ($me['role']??null)==='moderator';
    $boards=accessible($me);
    AddonCatalog::reset();
}
function check(bool $test,string $what): void {
    global $checks;
    if (!$test) throw new RuntimeException('Failure: '.$what);
    ++$checks;
}
function denied(callable $fn,int $status): void {
    try {$fn();}
    catch (Problem $e) {check($e->getCode()===$status,'Status '.$status.' got '.$e->getCode().' '.$e->getMessage());return;}
    throw new RuntimeException('Expected rejection '.$status);
}
function manage(string $id,string $op,array $fields=[]): string {
    $r=AddonCatalog::registry()[$id]??null;
    $m=AddonCatalog::discover()[$id]??null;
    $_POST=$fields+['addon'=>$id,'revision'=>$op==='run'?$r['revision']:addonRevision($r,$m)];
    if ($op==='save' && $r) {
        $_POST+=['audience'=>$r['audience'],'priority'=>(string)$r['priority']];
        foreach ($r['options'] as $key=>$v) $_POST+=['opt-'.$key=>$v];
    }
    return atomic(static fn()=>change('addon-'.$op,0));
}
function panel(): string {
    ob_start();
    try {addonAdminPage();return ob_get_contents();}
    finally {ob_end_clean();}
}
function seedTopic(int $board,string $title,int $posts=1,int $hidden=0,int $locked=0): int {
    $id=add('topics',compact('board','title','hidden','locked')+['created'=>time(),'updated'=>time(),'author'=>2]);
    for ($i=0;$i<$posts;$i++) add('posts',['topic'=>$id,'author'=>2,'created'=>time(),'body'=>'Example']);
    return $id;
}
function fixture(string $id,array $override=[],?string $code=null): void {
    global $dir;
    $folder=$dir.'/addons/'.$id;
    if (!is_dir($folder)) mkdir($folder,0700);
    $m=$override+['id'=>$id,'api'=>1,'version'=>'1.0.0','minimum'=>'0.3.14','name'=>'Test','summary'=>'Synthetic package','hooks'=>['home.top']];
    file_put_contents($folder.'/addon.json',json_encode($m,JSON_THROW_ON_ERROR));
    file_put_contents($folder.'/addon.php',$code??'<?php return ["home.top"=>static fn()=>"<b>Test</b>"];');
    clearstatcache();
    AddonCatalog::reset();
}

$checks=0;
$dir=sys_get_temp_dir().'/communityex-addon-'.bin2hex(random_bytes(12));
ensure(mkdir($dir,0700) && mkdir($dir.'/addons',0700),'Unable to create private test directory.');
try {
    putenv('CX_DATA='.$dir);
    putenv('CX_SECURITY_PROFILE=standard');
    putenv('CX_ADDONS_OFF');
    putenv('CX_AUDIT_KEY');
    ini_set('error_log',$dir.'/test.log');
    copy(__DIR__.'/AddonFields.php',$dir.'/AddonFields.php');
    copy(__DIR__.'/Addons.php',$dir.'/Addons.php');
    require $dir.'/Addons.php';
    $names=['notice-board','open-questions','reading-time','event-clock','community-goal','community-pulse','support-details',
        'campaign-progress','sponsor-rotation','formatting-kit','member-presence','member-flags','member-reminders','search-window','notification-control'];
    foreach ($names as $id) {
        mkdir($dir.'/addons/'.$id,0700);
        foreach (['addon.json','addon.php'] as $name) {
            $path='addons/'.$id.'/'.$name;
            check(copy(__DIR__.'/'.$path,$dir.'/'.$path),'copy fixture '.$path);
        }
    }
    $db=connect(true,':memory:');
    foreach (['admin','member','moderator','member'] as $i=>$role)
        add('users',['name'=>'Test user '.$i,'role'=>$role,'joined'=>1,'seen'=>time()]);
    add('teams',['name'=>'Early readers']);
    add('membership',['user'=>2,'team'=>1]);
    loginAs(1);
    check(AddonCatalog::editorFormats()===[],'format lookup can precede all other hooks');
    check(count(AddonCatalog::discover())===count($names),'bundled add-ons');
    check(!AddonCatalog::registry() && addonRender('home.top')==='','opt-in packages');
    $initial=panel();
    check(str_contains($initial,'0 installed') && substr_count($initial,'value="addon-install"')===count($names),'installer list');
    check(substr_count($initial,'value="test-csrf"')===count($names)+1,'administration forms use session token');
    foreach ([0,2,3,4] as $actor) {
        loginAs($actor);
        denied(fn()=>panel(),403);
        foreach (['install','update','uninstall','enable','disable','save','pause','resume'] as $op)
            denied(fn()=>manage('notice-board',$op),403);
    }
    loginAs(1);
    denied(fn()=>addonChange('addon-install',0),403);
    foreach (['../escape','UPPER','php://filter','/tmp','implicit.php','a_b',str_repeat('x',41)] as $id)
        denied(fn()=>AddonCatalog::package($id),422);
    denied(fn()=>manage('notice-board','install',['revision'=>'stale']),409);
    foreach ($names as $id) {
        check(manage($id,'install')==='?p=addons#addon-'.$id,'install '.$id);
        check(!isset(AddonCatalog::active()[$id]),'inert at installation');
        denied(fn()=>manage($id,'install'),422);
        manage($id,'enable');
        check(isset(AddonCatalog::active()[$id]),'activation '.$id);
        denied(fn()=>manage($id,'uninstall',['confirm'=>$id]),409);
    }
    check(str_contains(panel(),count($names).' installed · '.count($names).' enabled'),'status counts');
    // The isolated pulse fixture below assumes a single menu item and task.
    // Each extra package exercises its own live hooks in its dedicated suite.
    check(isset(addonNavigation()['member-flags']) && !isset(addonNavigation()['member-reminders']),'public and private add-on menu choices');
    foreach (['member-flags','member-reminders','search-window','notification-control'] as $extra) manage($extra,'disable');
    check(str_contains(panel(),'name="opt-speed"') && str_contains(panel(),'name="opt-when"'),'typed settings form');
    check(str_contains(addonRender('home.top'),'Welcome to our community'),'notice');
    check(addonRender('topic.top',['topic'=>[]])==='','notice placement');
    $old=AddonCatalog::registry()['notice-board'];
    manage('notice-board','save',['opt-headline'=>'<script>Title</script>','opt-message'=>'<svg>Example',
        'opt-link'=>'https://example.test/info?a=1&b=2','opt-placement'=>'both','priority'=>'1']);
    $home=addonRender('home.top');
    check(strpos($home,'ax-notice')<strpos($home,'ax-goal'),'priority order');
    check(str_contains($home,'&lt;script&gt;Title') && str_contains($home,'&lt;svg&gt;') &&
        str_contains($home,'1&amp;b=2') && !str_contains($home,'<script>'),'escaped markup and URL');
    check(!str_contains(panel(),'<script>'),'settings escaped');
    check(str_contains(addonRender('topic.top',['topic'=>[]]),'&lt;script&gt;'),'topic placement');
    denied(fn()=>manage('notice-board','save',['revision'=>addonRevision($old,AddonCatalog::package('notice-board'))]),409);
    foreach ([
        'opt-headline'=>['',str_repeat('x',101),['not scalar']],
        'opt-link'=>['http://example.test','javascript:alert(1)','https://test@example.test','https://example.test\\bad'],
        'opt-start'=>['2025-02-29','not a day'],'opt-placement'=>['missing'],'priority'=>['-1','1000'],'audience'=>['group-2','unknown']
    ] as $key=>$values) foreach ($values as $v) denied(fn()=>manage('notice-board','save',[$key=>$v]),422);
    foreach (['opt-speed'=>['0','59','601','060','1e2',[]],'opt-minimum'=>['5001']] as $key=>$values)
        foreach ($values as $v) denied(fn()=>manage('reading-time','save',[$key=>$v]),422);
    manage('notice-board','save',['opt-start'=>gmdate('Y-m-d',time()+86400)]);
    check(!str_contains(addonRender('home.top'),'ax-notice'),'future');
    manage('notice-board','save',['opt-start'=>'','opt-end'=>gmdate('Y-m-d',time()-86400)]);
    check(!str_contains(addonRender('home.top'),'ax-notice'),'expired');
    manage('notice-board','save',['opt-start'=>gmdate('Y-m-d'),'opt-end'=>gmdate('Y-m-d')]);
    foreach (['guests'=>[0],'members'=>[1,2,3,4],'staff'=>[1,3],'admin'=>[1],'group-1'=>[2],'everyone'=>[0,1,2,3,4]] as $audience=>$allowed) {
        loginAs(1);
        manage('notice-board','save',['audience'=>$audience]);
        foreach (range(0,4) as $viewer) {
            loginAs($viewer);
            check(str_contains(addonRender('home.top'),'ax-notice')===in_array($viewer,$allowed,true),'audience '.$audience.' viewer '.$viewer);
        }
    }

    // A renderer can change identity or leave an administrative context
    // before the next lookup. Do not depend on loginAs resetting the catalog.
    loginAs(1);
    manage('notice-board','save',['audience'=>'admin']);
    check(isset(AddonCatalog::active()['notice-board']),'admin sees private notice');
    $admin=false;
    check(!isset(AddonCatalog::active()['notice-board']),'closing administration rechecks the audience');
    $admin=true;
    manage('notice-board','save',['audience'=>'group-1']);
    loginAs(2);
    check(isset(AddonCatalog::active()['notice-board']),'member audience before changing identity');
    $me=one('SELECT * FROM users WHERE id=4');
    check(!isset(AddonCatalog::active()['notice-board']),'member switch invalidates group-specific visibility');
    loginAs(1);
    manage('notice-board','save',['audience'=>'everyone']);

    // A public child of a restricted parent must not leak in widgets.
    add('boards',['name'=>'Visible','access'=>'public']);
    add('boards',['name'=>'Private','access'=>'admin']);
    add('boards',['name'=>'Child','parent'=>2,'access'=>'public']);
    add('boards',['name'=>'Read only','access'=>'public','readonly'=>1]);
    $single=seedTopic(1,'<Question>');
    seedTopic(1,'Answered',2);
    seedTopic(1,'Hidden topic',1,1);
    seedTopic(1,'Locked',1,0,1);
    seedTopic(1,'No posts',0);
    seedTopic(3,'Restricted topic');
    seedTopic(4,'Read-only topic');
    add('posts',['topic'=>$single,'body'=>'Pending','author'=>2,'hidden'=>2,'created'=>time()]);
    loginAs(0);
    $html=addonRender('home.aside');
    check(str_contains($html,'&lt;Question&gt;'),'visible waiting discussion');
    query('UPDATE topics SET lock_at=? WHERE id=?',[time(),$single]);
    check(!str_contains(addonRender('home.aside'),'&lt;Question&gt;'),'scheduled close removes an unanswered topic');
    query('UPDATE topics SET lock_at=0,updated=? WHERE id=?',[time()-86400,$single]);
    configure('topic_lock_days','1');
    check(!str_contains(addonRender('home.aside'),'&lt;Question&gt;'),'inactivity removes an unanswered topic');
    query('UPDATE topics SET lock_at=-1 WHERE id=?',[$single]);
    check(str_contains(addonRender('home.aside'),'&lt;Question&gt;'),'exempt unanswered topic remains eligible');
    query('UPDATE topics SET lock_at=0,updated=created WHERE id=?',[$single]);
    configure('topic_lock_days','0');
    foreach (['Answered','Hidden topic','Locked','No posts','Restricted topic','Read-only topic'] as $forbidden)
        check(!str_contains($html,$forbidden),'inaccessible topic '.$forbidden);
    check(!str_contains($html,'ax-count'),'no event yet');
    foreach ([['Hidden','public',1],['Secret','admin',0],['Public <event>','public',0]] as $index=>[$title,$access,$hidden]) {
        $start=time()+($index+1)*3600;
        add('events',compact('title','access','hidden')+['starts'=>$start,'ends'=>$start+3600,'timezone'=>'UTC','updated'=>time()]);
    }
    $html=addonRender('home.aside');
    check(str_contains($html,'Public &lt;event&gt;') && str_contains($html,'<time datetime=') && str_contains($html,'to go'),'event timing');
    check(!str_contains($html,'Hidden') && !str_contains($html,'Secret'),'event permissions');
    query('UPDATE events SET starts=?,ends=?,recurrence=? WHERE id=3',[time()-86430,time()-86000,'daily']);
    check(str_contains(addonRender('home.aside'),'Happening now'),'recurring event');
    loginAs(1);
    check(str_contains(addonRender('home.aside'),'Restricted topic'),'admin board access');
    $read=static fn($body,$hidden=0)=>addonRender('post.footer',['post'=>compact('body','hidden')]);
    check($read('Short post')==='','skip short posts');
    check(str_contains($read(str_repeat('word ',441)),'3 min read'),'long post');
    check($read(str_repeat('word ',441),1)==='','hidden post');
    manage('reading-time','save',['opt-minimum'=>'1','opt-speed'=>'60','opt-detail'=>'words']);
    check(str_contains($read('日本語 text https://example.test'), '4 words'),'Unicode estimate');
    check(str_contains($read(str_repeat('t ',61)),'2 min read'),'configured speed');

    $pulse='community-pulse';
    $_GET=['slug'=>'notice-board'];
    denied(fn()=>addonHtml(),404);
    $_GET=['slug'=>$pulse];
    check(addonPageTitle()==='Community pulse' && addonNavigation()===[$pulse=>'Community pulse'],'opt-in page navigation');
    $sum=static function(): int {
        $html=addonHtml();
        check(preg_match_all('/<meter value="(\d+)"/',$html,$matches)===7,'seven daily totals');
        return array_sum($matches[1]);
    };
    $baseCount=$sum();
    check($baseCount===5,'only public posts counted for admin');
    $newTopic=seedTopic(3,'First public <title>');
    $pid=(int)value('SELECT id FROM posts WHERE topic=?',[$newTopic]);
    $publish=static fn($post)=>atomic(static fn()=>PostApprovals::publish($post,$newTopic,2,3));
    $publish($pid);
    check(setting('addon_data_community-pulse')==='' && $sum()===$baseCount,'private parent excluded at publication');
    query("UPDATE boards SET access='public' WHERE id=2");
    $publish($pid);
    check(str_contains(addonHtml(),'First public &lt;title&gt;') && $sum()===$baseCount+2,'permitted post rechecked and escaped');
    $reply=add('posts',['topic'=>$newTopic,'author'=>2,'body'=>'Body','created'=>time(),'hidden'=>2]);
    atomic(static fn()=>addonPublished($reply,false));
    check(str_contains(addonHtml(),'p=jump&amp;id='.$pid.'"') && $sum()===$baseCount+2,'pending reply excluded');
    query('UPDATE posts SET hidden=0 WHERE id=?',[$reply]);
    atomic(static fn()=>PostApprovals::publish($reply,$newTopic,2,null));
    check(str_contains(addonHtml(),'p=jump&amp;id='.$reply.'"') && $sum()===$baseCount+3,'published reply observer');
    query("UPDATE boards SET access='admin' WHERE id=2");
    check(!str_contains(addonHtml(),'First public') && $sum()===$baseCount,'permission revocation removes title and counts');
    query('UPDATE posts SET hidden=1 WHERE id=?',[$reply]);
    check(addonTasks()===1 && addonTasks()===0,'schedule runs only once while due');
    check(!str_contains(setting('addon_data_community-pulse'),'recent'),'stale publication pointer pruned');
    configure('interface_languages',json_encode(['enabled'=>['en','pt-BR'],'default'=>'pt-BR','browser'=>false]));
    UiLanguage::start(false,'/');
    check(str_contains(addonHtml(),'Postagens públicas') && addonNavigation()[$pulse]==='Atividade da comunidade','Brazilian translation');
    $translation=new AddonContext('example',[],'revision',[],false,['en'=>['greeting'=>'Hi {who}','hello'=>'Welcome'],'pt'=>['greeting'=>'Olá {who}']]);
    check($translation->text('greeting',['who'=>'World'])==='Olá World' && $translation->text('hello')==='Welcome','translation fallbacks');
    configure('interface_languages','');
    UiLanguage::start(false,'/');
    manage($pulse,'save',['audience'=>'group-1']);
    loginAs(4);
    denied(fn()=>addonHtml(),404);
    check(!addonNavigation(),'hidden menu');
    loginAs(2);
    check(str_contains(addonHtml(),'Public posts') && $sum()===$baseCount,'group page');
    loginAs(1);
    manage($pulse,'save',['audience'=>'everyone']);
    $pause=static function(bool $on,?string $revision=null): string {
        $_POST=['revision'=>$revision??hash('sha256',setting('addons_paused','0'))];
        return atomic(static fn()=>change($on?'addon-pause':'addon-resume',0));
    };
    denied(fn()=>$pause(true,'stale'),409);
    check($pause(true)==='?p=addons','admin pause');
    check(!addonNavigation() && !addonTasks() && addonRender('home.top')==='','global pause');
    denied(fn()=>addonHtml(),404);
    check(str_contains(panel(),'Resume enabled add-ons'),'resume UI');
    putenv('CX_ADDONS_OFF=1');
    denied(fn()=>$pause(false),403);
    putenv('CX_ADDONS_OFF');
    check($pause(false)==='?p=addons' && addonNavigation() && str_contains(panel(),'Pause all add-ons'),'active set restored');

    check(!is_file($dir.'/test.log'),'no warnings from the bundled packages');

    $goal='community-goal';
    $log=static fn()=>manage('community-goal','run',['operation'=>'contribute']);
    manage($goal,'save',['opt-target'=>'2','audience'=>'group-1']);
    $before=AddonCatalog::registry()[$goal]['revision'];
    loginAs(4);
    denied($log,403);
    loginAs(2);
    check(str_contains(addonRender('home.top'),'value="addon-run"'),'member button');
    check($log()==='?p=home#addon-community-goal','local redirect');
    check(str_contains(addonRender('home.top'),'1 of 2'),'contribution counted');
    denied($log,429);
    denied(fn()=>manage('community-goal','run',['operation'=>'unknown']),403);
    loginAs(1);
    manage($goal,'save',['audience'=>'everyone']);
    loginAs(0);
    check(!str_contains(addonRender('home.top'),'value="addon-run"'),'guest has no action');
    denied($log,403);
    loginAs(4);
    denied(fn()=>manage('community-goal','run',['operation'=>'contribute','revision'=>$before]),409);
    $log();
    check(str_contains(addonRender('home.top'),'Goal reached!'),'goal reached');
    loginAs(1);
    denied($log,409);
    manage($goal,'save',['opt-campaign'=>'2']);
    check(str_contains(addonRender('home.top'),'0 of 2'),'new campaign');
    $log();
    check(str_contains(addonRender('home.top'),'1 of 2'),'fresh tally');
    putenv('CX_ADDONS_OFF=1');
    check(addonRender('home.top')==='' && str_contains(panel(),'paused all add-ons'),'recovery');
    denied($log,403);
    manage($goal,'disable');
    denied(fn()=>manage('community-goal','enable'),403);
    putenv('CX_ADDONS_OFF');
    putenv('CX_SECURITY_PROFILE=restricted');
    check(addonRender('home.top')==='','restricted mode');
    denied(fn()=>manage('community-goal','enable'),403);
    putenv('CX_SECURITY_PROFILE=standard');
    check(setting('addon_data_community-goal')!=='','preserve data on disable');
    denied($log,403);
    manage($goal,'enable');
    check(str_contains(addonRender('home.top'),'1 of 2'),'data restored');
    manage($goal,'disable');
    denied(fn()=>manage('community-goal','uninstall',['confirm'=>'wrong']),422);
    manage($goal,'uninstall',['confirm'=>$goal]);
    check(setting('addon_data_community-goal')==='' && !isset(AddonCatalog::registry()[$goal]),'remove scoped values');
    check(is_file($dir.'/addons/community-goal/addon.php'),'files remain on disk');
    check(value('SELECT COUNT(*) FROM audit')>20,'lifecycle audit');
    check(!value("SELECT COUNT(*) FROM audit WHERE event LIKE '%<script>%'"),'no setting payloads in audit');

    fixture('future',['minimum'=>'99.0.0']);
    fixture('retired',['minimum'=>'0.1.0','maximum'=>'0.1.3']);
    foreach (['future','retired'] as $id) denied(fn()=>manage($id,'install'),422);
    foreach ([['api'=>2],['id'=>'other'],['hooks'=>['missing']],['actions'=>['invalid!']],
        ['requires'=>['broken'=>'1.0.0']],['version'=>'latest'],['settings'=>['bad'=>['type'=>'javascript']]],['extra'=>true]] as $fields) {
        fixture('broken',$fields);
        check(isset(AddonCatalog::discover()['broken']['error']),'reject invalid manifest');
    }
    fixture('broken');
    file_put_contents($dir.'/addons/broken/extra.php','<?php');
    denied(fn()=>AddonCatalog::package('broken'),422);
    unlink($dir.'/addons/broken/extra.php');
    file_put_contents($dir.'/addons/broken/addon.json',str_repeat('{}',18000));
    denied(fn()=>AddonCatalog::package('broken'),422);
    fixture('base');
    fixture('dependent',['requires'=>['base'=>'1.1.0']]);
    denied(fn()=>manage('dependent','install'),422);
    manage('base','install');
    denied(fn()=>manage('dependent','install'),422);
    manage('base','enable');
    check(str_contains(addonRender('home.top'),'<b>Test</b>'),'synthetic execution');
    fixture('base',[],'<?php throw new RuntimeException("No");');
    check(!str_contains(addonRender('home.top'),'<b>Test</b>'),'changed source suspended');
    check(str_contains(panel(),'Package changed.'),'changed package warning');
    manage('base','disable');
    denied(fn()=>manage('base','enable'),409);
    denied(fn()=>manage('base','update'),422);
    fixture('base',['version'=>'1.1.0']);
    manage('base','update');
    check(!isset(AddonCatalog::active()['base']),'updates disabled');
    manage('dependent','install');
    denied(fn()=>manage('dependent','enable'),409);
    manage('base','enable');
    manage('dependent','enable');
    denied(fn()=>manage('base','disable'),409);
    fixture('base',['version'=>'1.2.0','requires'=>['dependent'=>'1.0.0']]);
    check(!isset(AddonCatalog::active()['dependent']),'suspend invalid dependency chain');
    manage('dependent','disable');
    manage('base','disable');
    denied(fn()=>manage('base','update'),422);
    denied(fn()=>manage('base','uninstall',['confirm'=>'base']),409);
    unlink($dir.'/addons/dependent/addon.php');
    manage('dependent','uninstall',['confirm'=>'dependent']);
    manage('base','uninstall',['confirm'=>'base']);
    check(!is_file($dir.'/test.log'),'no unexpected warnings');

    // Discovery and installation must never load PHP. During rendering, a
    // throwing package cannot inject partial output or break another widget.
    fixture('fault',[],'<?php echo "private diagnostic"; throw new RuntimeException("sensitive text");');
    manage('fault','install');
    manage('fault','enable');
    panel();
    check(!is_file($dir.'/test.log'),'discovery stays inert');
    ob_start();
    $safe=addonRender('home.top');
    $noise=ob_get_clean();
    check($noise==='' && str_contains($safe,'ax-notice') && !str_contains($safe,'private diagnostic'),'isolate failure');
    $logText=file_get_contents($dir.'/test.log');
    check(str_contains($logText,'fault') && !str_contains($logText,'sensitive text'),'safe diagnostic');
    manage('fault','disable');
    foreach ([
        'parse'=>'<?php return [',
        'warning'=>'<?php trigger_error("hidden warning",E_USER_WARNING);',
        'missing'=>'<?php return [];',
        'badresult'=>'<?php return ["home.top"=>static fn()=>123];',
        'large'=>'<?php return ["home.top"=>static fn()=>str_repeat("x",131073)];'
    ] as $bad=>$source) {
        fixture($bad,[],$source);
        manage($bad,'install');
        manage($bad,'enable');
        $safe=addonRender('home.top');
        check(str_contains($safe,'ax-notice') && strlen($safe)<4096,'other output survives '.$bad);
        check(str_contains(file_get_contents($dir.'/test.log'),'add-on '.$bad.' skipped'),'diagnostic for '.$bad);
        manage($bad,'disable');
    }
    check(!str_contains(file_get_contents($dir.'/test.log'),'hidden warning'),'omit warning payload');
    fixture('rollback',['actions'=>['fail']],'<?php return [
        "home.top"=>static fn()=>"",
        "action.fail"=>static function($ctx){$ctx->put("total","1");throw new RuntimeException();}
    ];');
    manage('rollback','install');
    manage('rollback','enable');
    denied(fn()=>manage('rollback','run',['operation'=>'fail']),503);
    check(setting('addon_data_rollback')==='','failed action rollback');
    $ctx=new AddonContext('test',[],'revision',[],false);
    denied(fn()=>$ctx->put('key','data'),403);
    denied(fn()=>$ctx->get('../invalid'),422);
    $ctx=new AddonContext('test',[],'revision',[],true);
    denied(fn()=>atomic(fn()=>$ctx->put('key',str_repeat('z',16384))),422);

    foreach ([
        ['extensions'=>['unsafe/path']],['php'=>'8'],['schema'=>-1],['lifecycle'=>['remove']],['events'=>['unknown']],
        ['page'=>['title'=>'Bad','menu'=>'TRUE']],['tasks'=>['fast'=>1]],['phrases'=>['fr'=>['key'=>'valeur']]],
        ['phrases'=>['en'=>['test'=>'hello'],'xx'=>['test'=>'unavailable']]],['hooks'=>[]]
    ] as $invalid) {
        fixture('invalid',$invalid);
        denied(fn()=>AddonCatalog::package('invalid'),422);
    }
    foreach ([['php'=>'99.0.0'],['extensions'=>['cx_missing_fixture']]] as $requirements) {
        fixture('requirements',$requirements);
        check(!AddonCatalog::package('requirements')['compatible'],'runtime requirements');
        denied(fn()=>manage('requirements','install'),422);
    }

    // Upgrade transitions and cleanup are part of the administrative write,
    // including rollback if a callback fails after modifying its scoped data.
    $hooks=['lifecycle'=>['install','upgrade','uninstall']];
    $callbacks=<<<'PHP'
<?php
return [
    'home.top'=>static fn()=>'<p>Ready</p>',
    'install'=>static function($ctx,$v){$ctx->put('version',$v['from'].'/'.$v['to']);},
    'upgrade'=>static function($ctx,$v){$ctx->put('version',$ctx->get('version').'/'.$v['to']);},
    'uninstall'=>static function($ctx,$v){configure('fixture-removed',$v['previousVersion']);}
];
PHP;
    fixture('versions',$hooks,$callbacks);
    manage('versions','install');
    $storage=static fn($key)=>json_decode(setting('addon_data_'.$key,'{}'),true);
    check($storage('versions')===['version'=>'0/1'],'fresh migration');
    $next=['schema'=>2,'version'=>'1.1.0'];
    fixture('versions',$next);
    denied(fn()=>manage('versions','update'),409);
    $upgradeTail="\$ctx->get('version').'/'.\$v['to']);";
    fixture('versions',$hooks+$next,str_replace($upgradeTail,$upgradeTail.'throw new RuntimeException();',$callbacks));
    denied(fn()=>manage('versions','update'),503);
    check($storage('versions')===['version'=>'0/1'] && AddonCatalog::registry()['versions']['schema']===1,'rollback upgrade');
    fixture('versions',$hooks+$next,$callbacks);
    manage('versions','update');
    check($storage('versions')===['version'=>'0/1/2'] && AddonCatalog::registry()['versions']['schema']===2,'commit upgrade');
    fixture('versions',$hooks+['version'=>'1.2.0','schema'=>1],$callbacks);
    denied(fn()=>manage('versions','update'),409);
    fixture('versions',$hooks+$next,$callbacks);
    manage('versions','uninstall',['confirm'=>'versions']);
    check(setting('fixture-removed')==='1.1.0' && !$storage('versions'),'cleanup callback');
    configure('fixture-removed','');
    fixture('versions',$hooks,$callbacks);
    manage('versions','install');
    fixture('versions',$hooks,$callbacks."\n// Changed after approval.");
    configure('am:versions:12','test');
    configure('am:versions-extra:12','keep');
    manage('versions','uninstall',['confirm'=>'versions']);
    check(!value('SELECT 1 FROM settings WHERE name=?',['am:versions:12']) &&
        value('SELECT value FROM settings WHERE name=?',['am:versions-extra:12'])==='keep','only removed package loses member preferences');
    check(setting('fixture-removed')==='' && !$storage('versions'),'no callback for changed files');
    fixture('versions',$hooks,$callbacks);
    manage('versions','install');
    $pause(true);
    manage('versions','uninstall',['confirm'=>'versions']);
    check(setting('fixture-removed')==='' && !$storage('versions'),'no callback during recovery');
    $pause(false);

    $failedHooks=<<<'PHP'
<?php
$fail=static function($ctx){$ctx->put('attempt','partial');throw new RuntimeException();};
return [
    'home.top'=>static fn()=>'',
    'topic.published'=>$fail,
    'task.failing'=>$fail,
    'task.stable'=>static function($ctx){$ctx->put('completed','yes');}
];
PHP;
    fixture('observer',['events'=>['topic.published'],'tasks'=>['failing'=>60,'stable'=>120]],$failedHooks);
    manage('observer','install');
    manage('observer','enable');
    $newId=atomic(static function(): int {
        $topic=seedTopic(1,'New post after callback failure');
        $post=(int)value('SELECT id FROM posts WHERE topic=?',[$topic]);
        addonPublished($post);
        return $post;
    });
    check(value('SELECT 1 FROM posts WHERE id=?',[$newId]) && !$storage('observer'),'observer rollback preserves new topic');
    check((int)$storage('community-pulse')['recent']===$newId,'successful observer retained');
    denied(fn()=>addonTasks(),503);
    check($storage('observer')===['completed'=>'yes'],'failed task rollback and independent task success');
    $schedule=json_decode(setting('addon_tasks_observer'),true);
    check(isset($schedule['stable']) && !isset($schedule['failing']),'retry failed task only');
    manage('observer','disable');
    manage('observer','uninstall',['confirm'=>'observer']);
    check(setting('addon_tasks_observer')==='','remove task data');

    configure(AddonCatalog::KEY,'broken');
    AddonCatalog::reset();
    check(addonRender('home.top')==='','damaged registry fails closed');
    denied(fn()=>panel(),503);
    echo "PASS $checks add-on checks.\n";
} finally {
    $db=null;
    ini_restore('error_log');
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname());
        else unlink($file->getPathname());
    }
    rmdir($dir);
}
