<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/PermissionAnalyzer.php';
require_once __DIR__.'/ForumPermissions.php';

function forumPermissionsTests(string $dir): void {
    global $db,$me,$admin;
    $old=[$db??null,$me??null,$admin??false,$_SESSION??[]];
    $site=$dir.'/matrix-'.bin2hex(random_bytes(6));
    ensure(mkdir($site,0700),'Missing test directory.');
    $restore=[];
    foreach (['CX_DATA'=>$site,'CX_LOCAL_ONLY'=>'1','CX_DB_DRIVER'=>'sqlite','CX_HTTPS'=>null,'CX_SECURITY_PROFILE'=>'standard',
        'CX_AUDIT_KEY'=>null,'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null] as $key=>$value) {
        $restore[$key]=getenv($key);
        putenv($value===null?$key:$key.'='.$value);
    }
    try {
        $db=connect(true);
        $pass=bin2hex(random_bytes(21));
        $hash=passwordFor($pass);
        foreach (['owner'=>'admin','participant'=>'member','artist'=>'member','mod'=>'moderator'] as $name=>$role)
            add('users',['name'=>$name,'email'=>$name.'@example.test','role'=>$role,'password'=>$hash,'joined'=>1]);
        add('boards',['name'=>'Parent','kind'=>'category','access'=>'public']);
        add('boards',['name'=>'Workshop','parent'=>1,'access'=>'public']);
        add('teams',['name'=>'Art & design']);
        add('teams',['name'=>'Editors']);
        foreach ([[2,1,1],[2,2,0],[3,1,1]] as [$user,$team,$main]) add('membership',compact('user','team','main'));
        $original=json_encode([2=>['new'=>[2],'reply'=>[1]]],JSON_THROW_ON_ERROR);
        configure('source_board_writes',$original);
        $admin=true;
        $me=['id'=>1,'role'=>'admin'];
        $_SESSION=['uid'=>1,'version'=>1];
        $inspect=static fn(int $uid)=>PermissionAnalyzer::inspect($uid,2);
        check($inspect(2)['topic'] && $inspect(3)['reply'] && !$inspect(3)['topic'],'analyzer matches imported secondary grants');
        withServer($site,static function(string $base) use ($pass,$inspect,$original) {
            $page='?p=admin-forums&id=2&edit=permissions';
            $action='forum-permissions';
            $login=static function(string $name)use($base,$pass) {
                $client=new TestClient($base,false);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$pass]);
                $client->request();
                return $client;
            };
            $field=static function(string $html,string $name) {
                check((bool)preg_match('/name="'.$name.'" value="([a-f0-9]+)"/',$html,$m),'matrix field '.$name);
                return $m[1];
            };
            $guest=new TestClient($base);
            $guest->request($page,null,403);
            foreach (['participant','mod'] as $name) {
                $member=$login($name);
                $member->request($page,null,403);
                $member->action($action,['id'=>2,'step'=>'review'],403);
            }
            $owner=$login('owner');
            $owner->action($action,['id'=>2,'step'=>'review'],403);
            $owner->unlockAdmin($pass);
            // The multipart test client needs the exact HTML field names.
            $submit=static function(array $payload,int $status=303) use($owner,$action) {
                $flat=[];
                foreach (explode('&',http_build_query($payload)) as $pair) {
                    [$name,$val]=explode('=',$pair,2);
                    $flat[urldecode($name)]=urldecode($val);
                }
                $owner->action($action,$flat,$status);
            };
            $form=$owner->request($page);
            check(str_contains($form,'Art &amp; design') && str_contains($form,'Original · Editors (#2)'),'imported labels and escaped names');
            check(str_contains($form,'aria-controls="forum-rows"') && str_contains($form,'name="preview_member"'),'accessible group filter and member preview');
            $revision=$field($form,'revision');
            $modes=['read'=>'groups','new'=>'members','reply'=>'none','attach'=>'groups','download'=>'members'];
            $post=['id'=>2,'step'=>'review','revision'=>$revision,'complete'=>'1','access_mode'=>$modes,'allow'=>['read'=>['1'],'attach'=>['2']],'preview_member'=>'2'];
            foreach ([['complete'=>''],['access_mode'=>['new'=>'public']+$modes],['allow'=>['read'=>['99']]],
                ['preview_member'=>'999'],['preview_member'=>'artist'],
                ['allow'=>['read'=>['1','1']]],['allow'=>[]],['allow'=>['read'=>['1'],'attach'=>['01']]]] as $bad)
                $submit($bad+$post,422);
            $submit($post);
            $review=$owner->request($page.'&review=1');
            $token=$field($review,'token');
            check(str_contains($review,'5 proposed changes') && str_contains($review,'Outside the proposed audience')
                && str_contains($review,'participant #2') && str_contains($review,'<strong>Can read</strong>')
                && !str_contains($review,'participant@example.test'),'read preview includes guests and group member without email');
            $edit=$owner->request($page.'&revise=1');
            check(str_contains($edit,'name="allow[read][]" value="1" checked') && $field($edit,'preview_member')==='2',
                'revising keeps proposed groups and member choice');
            check(isset(accessible(null)[2]) && !$inspect(3)['topic'],'permissions review is read only');
            query("UPDATE boards SET access='members' WHERE id=1");
            $owner->action($action,compact('token')+['id'=>2,'step'=>'confirm'],409);
            $submit($post,409);
            $post['revision']=$field($owner->request($page),'revision');
            $submit($post);
            $review=$owner->request($page.'&review=1');
            check(str_contains($review,'A parent forum blocks access'),'preview checks the guest path through parent forums');
            $token=$field($review,'token');
            $submit(['id'=>2,'step'=>'confirm','token'=>$token,'access_mode'=>['read'=>'public']]);
            $owner->action($action,['id'=>2,'step'=>'confirm','token'=>$token],409);
            check(!isset(accessible(null)[2]) && !$inspect(4)['canRead'] && $inspect(2)['canRead'],'read grant and parent enforced');
            $s=$inspect(3);
            check($s['topic'] && !$s['reply'] && !$s['attach'] && $s['files'],'start-only member and separate file grants');
            check($inspect(2)['forums'][2]['can_attach'] && !$inspect(2)['reply'],'secondary membership allows files only where posting permitted');
            check(setting('source_board_writes')===$original,'original grants retained');
            $post['revision']=$field($owner->request($page),'revision');
            foreach (['new','reply','attach','download'] as $key) $post['access_mode'][$key]='inherit';
            $submit($post);
            $owner->action($action,['id'=>2,'step'=>'cancel']);
            check($inspect(3)['topic'] && !$inspect(3)['reply'],'cancel retains old grants');
            $submit($post);
            $token=$field($owner->request($page.'&review=1'),'token');
            $owner->action($action,compact('token')+['id'=>2,'step'=>'confirm']);
            check(!$inspect(3)['topic'] && $inspect(3)['reply'] && $inspect(2)['topic'],'original rule restores imported permissions');
            check(value("SELECT COUNT(*) FROM audit WHERE event LIKE 'Changed forum #% permissions%'")===2,'one audit entry per committed change');
            query("UPDATE boards SET access='admin' WHERE id=1");
            check(!$inspect(2)['canRead'] && !$inspect(2)['files'],'parent revocation denies child and files immediately');
            $post['revision']=$field($owner->request($page),'revision');
            $post['access_mode']['read']='public';
            $submit($post);
            $review=$owner->request($page.'&review=1');
            check(substr_count($review,'A parent forum blocks access')===2 && !str_contains($review,'<strong>Can read</strong>'),
                'a public proposal cannot bypass a private parent for a member or a guest');
            $owner->action($action,['id'=>2,'step'=>'cancel']);
        });
        verifyDatabase();
        echo "Forum permission matrix, inherited rights, stale reviews, role boundaries and access diagnostics passed.\n";
    } finally {
        [$db,$me,$admin,$_SESSION]=$old;
        foreach ($restore as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}
