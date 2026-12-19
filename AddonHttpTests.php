<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/tests.php';

// Loopback only. Independent browser sessions exercise real CSRF forms,
// administrator unlock, direct requests and ordinary member publication.
ensure(is_file(__DIR__.'/public/index.php'),'Run php console.php build first.');
$site=sys_get_temp_dir().'/communityex-addon-http-'.bin2hex(random_bytes(10));
ensure(mkdir($site,0700),'Cannot create an isolated forum.');
try {
    foreach (['CX_DATA'=>$site,'CX_LOCAL_ONLY'=>'1','CX_DB_DRIVER'=>'sqlite','CX_CAPTCHA_MODE'=>'off',
        'CX_SECURITY_PROFILE'=>'standard','CX_HTTPS'=>null,'CX_ADDONS_OFF'=>null,'CX_CHALLENGE_LOGIN'=>null,
        'CX_AUDIT_KEY'=>null,'CX_POST_HISTORY'=>null] as $k=>$v) putenv($v===null?$k:$k.'='.$v);
    $db=connect(true);
    $secret=bin2hex(random_bytes(24));
    $hash=passwordFor($secret);
    foreach (['owner'=>'admin','writer'=>'member','reader'=>'member','helper'=>'moderator'] as $name=>$role)
        add('users',['name'=>$name,'email'=>$name.'@example.test','role'=>$role,'password'=>$hash,'joined'=>time()-864000]);
    add('boards',['name'=>'Category','kind'=>'category','access'=>'public']);
    add('boards',['name'=>'Chatter','parent'=>1,'access'=>'public']);
    add('boards',['name'=>'Member area','access'=>'members']);
    add('teams',['name'=>'Authors']);
    add('membership',['user'=>2,'team'=>1]);
    withServer($site,static function(string $origin) use($secret) {
        $login=static function(string $name) use($origin,$secret): TestClient {
            $client=new TestClient($origin,false);
            $client->request('?p=login');
            $client->action('login',['email'=>$name.'@example.test','password'=>$secret]);
            $client->request();
            return $client;
        };
        $owner=$login('owner');
        $otherOwner=$login('owner');
        $writer=$login('writer');
        $reader=$login('reader');
        $helper=$login('helper');
        $guest=new TestClient($origin,false);
        $guest->request();
        $page='?p=addon&slug=community-pulse';
        $manager='?p=addons';
        $guest->request($page,null,404);
        $guest->request('?p=addon&slug=notice-board',null,404);
        $guest->request('?p=addon&slug=invalid',null,404);
        check(str_contains($owner->request($manager),'value="admin-unlock"'),'manager prompts before listing packages');
        $owner->unlockAdmin($secret);
        $readForm=static function(string $html,string $op,string $id=''): array {
            preg_match_all('~<form\b[^>]*>.*?</form>~s',$html,$forms);
            foreach ($forms[0] as $form) {
                if (!str_contains($form,'name="action" value="addon-'.$op.'"')) continue;
                if ($id!=='' && !str_contains($form,'name="addon" value="'.$id.'"')) continue;
                check(preg_match('/name="revision" value="([a-f0-9]+)"/',$form,$matches)===1,'revision on '.$op);
                return ['addon'=>$id,'revision'=>$matches[1]];
            }
            throw new RuntimeException('Missing form '.$id.' '.$op);
        };
        $fields=static fn($op,$id='')=>$readForm($owner->request($manager),$op,$id);
        $install=$fields('install','community-goal');
        foreach ([$writer,$reader,$helper,$guest] as $client) $client->request($manager,null,403);
        foreach ([$writer,$reader,$helper,$guest,$otherOwner] as $client) {
            $client->action('addon-install',$install,403);
            $client->action('addon-pause',$install,403);
        }
        $owner->request('',['csrf'=>'stale','action'=>'addon-install']+$install,403);
        $owner->action('addon-install',['addon'=>'unknown']+$install,409);
        $owner->action('addon-install',['addon'=>'bad/path']+$install,422);
        check(setting('addons_registry')==='','no registration on rejected requests');
        foreach (['community-goal','community-pulse','notice-board','open-questions','event-clock','reading-time'] as $id) {
            $ticket=$fields('install',$id);
            $owner->action('addon-install',$ticket);
            $owner->action('addon-install',$ticket,409);
            $owner->action('addon-enable',$fields('enable',$id));
        }
        $navigation='?p=addon&amp;slug=community-pulse';
        check(str_contains($guest->request(),$navigation),'menu link present');
        check(str_contains($guest->request($page),'Community pulse') && stripos($guest->headers,'no-store')!==false,'public pulse privacy');
        check(!str_contains($guest->request(),'value="addon-run"'),'guest cannot contribute');
        $memberForm=$readForm($writer->request(),'run','community-goal')+['operation'=>'contribute'];
        $writer->request('',['csrf'=>'missing','action'=>'addon-run']+$memberForm,403);
        $guest->action('addon-run',$memberForm,403);
        $writer->action('addon-run',['operation'=>'missing']+$memberForm,403);
        $writer->action('addon-run',$memberForm);
        $writer->action('addon-run',$memberForm,429);
        check(str_contains($guest->request(),'1 of 100'),'one counted contribution');
        $owner->action('addon-save',$fields('save','community-goal')+[
            'priority'=>'5','audience'=>'group-1','opt-heading'=>'Book group','opt-prompt'=>'A chapter each day',
            'opt-target'=>'25','opt-campaign'=>'2','opt-button'=>'Count mine'
        ]);
        $writer->action('addon-run',$memberForm,409);
        $newForm=$readForm($writer->request(),'run','community-goal')+['operation'=>'contribute'];
        foreach ([$guest,$reader,$helper,$otherOwner] as $client) {
            check(!str_contains($client->request(),'Book group'),'group view denied');
            $client->action('addon-run',$newForm,403);
        }
        $writer->action('addon-run',$newForm);
        check(str_contains($writer->request(),'1 of 25'),'campaign reset and group write');
        $owner->action('addon-save',$fields('save','community-pulse')+['priority'=>'4','audience'=>'group-1','opt-recent'=>'show']);
        check(!str_contains($reader->request(),$navigation) && str_contains($writer->request(),$navigation),'member navigation access');
        $reader->request($page,null,404);
        $guest->request($page,null,404);
        $writer->request($page);
        $owner->action('addon-save',$fields('save','community-pulse')+['priority'=>'4','audience'=>'everyone','opt-recent'=>'show']);

        $writer->action('create',['board'=>2,'title'=>'Public workshop','body'=>str_repeat('Reading practice. ',140)]);
        $pid=(int)value('SELECT id FROM posts WHERE topic=1');
        check(str_contains($guest->request($page),'Public workshop'),'new topic event');
        check(str_contains($reader->request('?p=topic&id=1'),'2 min read'),'reading time attached to enabled post');
        check(str_contains($reader->request(),'addon-open-questions'),'first visible question');
        $writer->action('create',['board'=>3,'title'=>'Private project','body'=>'Only members can see this.']);
        foreach ([$owner,$guest,$reader] as $client) {
            $pulse=$client->request($page);
            check(!str_contains($pulse,'Private project') && str_contains($pulse,'Public workshop'),'public totals ignore private material');
        }
        $reader->action('reply',['id'=>1,'body'=>'Joining the workshop this week.']);
        $reply=(int)value('SELECT MAX(id) FROM posts WHERE topic=1');
        check($reply>$pid && str_contains($guest->request($page),'p=jump&amp;id='.$reply.'"'),'reply event');
        query("UPDATE boards SET access='admin' WHERE id=1");
        foreach ([$owner,$guest,$reader] as $client) {
            $pulse=$client->request($page);
            check(!str_contains($pulse,'Public workshop') && substr_count($pulse,'meter value="0"')===7,'parent restriction effective immediately');
        }
        query("UPDATE boards SET access='public' WHERE id=1");
        configure('review_topics','1');
        $writer->action('create',['board'=>2,'title'=>'Pending workshop','body'=>'Wait for approval.']);
        $pending=(int)value('SELECT id FROM posts WHERE hidden=2');
        check($pending>0 && !str_contains($guest->request($page),'Pending workshop'),'pending event suppressed');
        $queue=$owner->request('?p=approvals');
        check((bool)preg_match('~name="action" value="approve-post"><input type="hidden" name="id" value="'.$pending.
            '"><input type="hidden" name="revision" value="([a-f0-9]{64})"~',$queue,$stamp),'approval form');
        $owner->action('approve-post',['id'=>$pending,'revision'=>$stamp[1]]);
        check(str_contains($guest->request($page),'Pending workshop'),'first approval event');
        query('UPDATE posts SET hidden=1 WHERE id=?',[$pending]);
        check(!str_contains($guest->request($page),'Pending workshop'),'hidden post immediately excluded');

        $paused=$fields('pause');
        $owner->action('addon-pause',$paused);
        $owner->action('addon-pause',$paused,409);
        $writer->action('addon-run',$newForm,403);
        $guest->request($page,null,404);
        check(!str_contains($writer->request(),'Book group'),'all callbacks paused');
        $owner->action('addon-resume',$fields('resume'));
        check(str_contains($writer->request(),'Book group'),'resume all');
        $stale=$fields('disable','community-pulse');
        $owner->action('admin-lock');
        $owner->request();
        $owner->action('addon-disable',$stale,403);
        $owner->unlockAdmin($secret);
        $owner->action('addon-disable',$stale);
        $guest->request($page,null,404);
        $remove=$fields('uninstall','community-pulse');
        $owner->action('addon-uninstall',['confirm'=>'wrong']+$remove,422);
        $owner->action('addon-uninstall',['confirm'=>'community-pulse']+$remove);
        check(setting('addon_data_community-pulse')==='','scoped data removed');
        $owner->action('addon-disable',$fields('disable','community-goal'));
        $writer->action('addon-run',$newForm,403);
        check((int)value("SELECT count(*) FROM audit WHERE event LIKE '%add-on%'")>=20,'audited lifecycle');
        check(!str_contains(file_get_contents(dataDir().'/server.log'),'CommunityEx add-on '),'no callback errors');
    });
    echo "PASS $checks add-on HTTP checks.\n";
} finally {
    $db=null;
    clearTestDir($site);
}
