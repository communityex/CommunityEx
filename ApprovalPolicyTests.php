<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/ApprovalPolicy.php';

function approvalPolicyTests(string $dir): void {
    global $db;
    $previous=$db??null;
    $site=$dir.'/approval-rules';
    $env=[];
    foreach (['CX_DATA'=>$site,'CX_HTTPS'=>null,'CX_LOCAL_ONLY'=>'1','CX_SECURITY_PROFILE'=>'standard',
        'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null,'CX_AUDIT_KEY'=>null] as $key=>$val) {
        $env[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        ensure(mkdir($site,0700),'Cannot create approval fixture.');
        $db=connect(true);
        $password=bin2hex(random_bytes(20));
        $hash=passwordFor($password);
        foreach (['admin','moderator','member'] as $role)
            add('users',['name'=>$role,'role'=>$role,'joined'=>1,'email'=>$role.'@example.test','password'=>$hash]);
        foreach (['Primary','Extra'] as $name) add('teams',compact('name'));
        foreach ([1,2] as $team) add('membership',['team'=>$team,'user'=>3,'main'=>(int)($team===1)]);
        add('collections',['name'=>'Public files','access'=>'public']);
        add('collections',['name'=>'Private files','access'=>'admin']);
        $bytes="Synthetic community member package.\n";
        file_put_contents($site.'/fixture.txt',$bytes);
        withServer($site,static function(string $base) use($site,$password,$bytes) {
            $login=static function(string $role,bool $unlock=true) use($base,$password): TestClient {
                $client=new TestClient($base,$unlock);
                $client->request('?p=login');
                $client->action('login',['email'=>$role.'@example.test','password'=>$password]);
                $client->request('?p=settings');
                return $client;
            };
            $admin=$login('admin');
            $mod=$login('moderator');
            $member=$login('member');
            $guest=new TestClient($base);
            $locked=$login('admin',false);
            $form=static function(string $scope,int $id) use($admin):array{
                $url=match($scope) {'site'=>'approvals','member'=>'admin-members','group'=>'group-limits'};
                $page=$admin->request('?p='.$url.($id?'&id='.$id:''));
                check(preg_match('/name="approval_revision" value="([0-9a-f]{64})"/',$page,$m)===1,'revision for '.$scope);
                return ['id'=>$id,'approval_scope'=>$scope,'approval_revision'=>$m[1]]+
                    array_fill_keys(['review_topics','review_replies','review_edits','review_downloads'],$scope==='site'?'0':'inherit');
            };
            foreach (['topics','replies','edits','downloads'] as $kind)
                check(!ApprovalPolicy::required($kind,3),'immediate publishing by default');
            $member->request('?p=submit-download',null,403);
            $siteForm=$form('site',0);
            foreach ([$mod,$member,$locked] as $person) $person->action('approval-settings',$siteForm,403);
            $admin->action('approval-settings',['review_edits'=>'inherit']+$siteForm,422);
            $admin->action('approval-settings',['member_packages'=>'on','review_replies'=>'1']+$siteForm);
            $admin->action('approval-settings',$siteForm,409);
            check(ApprovalPolicy::required('replies',3) && !ApprovalPolicy::required('topics',3),'site rule for replies');
            $admin->action('approval-settings',['review_downloads'=>'0','review_replies'=>'0']+$form('group',1));
            check(!ApprovalPolicy::required('replies',3),'primary group over site');
            $admin->action('approval-settings',['review_downloads'=>'1','review_edits'=>'1']+$form('group',2));
            check(ApprovalPolicy::required('downloads',3) && ApprovalPolicy::required('edits',3),'secondary requirement wins conflicting groups');
            $forMember=$form('member',3);
            $admin->action('approval-settings',['id'=>'1']+$forMember,403);
            $admin->action('approval-settings',['review_topics'=>'1','review_downloads'=>'0']+$forMember);
            check(!ApprovalPolicy::required('downloads',3) && ApprovalPolicy::required('topics',3) &&
                ApprovalPolicy::required('edits',3),'member selections, independent inheritance');
            $guest->request('?p=submit-download',null,403);
            check(str_contains($member->request('?p=downloads'),'p=submit-download'),'member submission link');
            check(str_contains($member->request('?p=submit-download'),'multipart/form-data'),'member upload form');
            $data=['title'=>'My first package','collection'=>'1','body'=>'My first text file.',
                'package'=>new CURLFile($site.'/fixture.txt','text/plain','readme.txt')];
            $member->action('submit-download',['collection'=>'2']+$data,403);
            $member->action('submit-download',['visibility'=>'listed']+$data,422);
            $member->action('submit-download',['package'=>new CURLFile($site.'/fixture.txt','image/png','bad.png')]+$data,422);
            check(!value('SELECT 1 FROM downloads') && !value('SELECT 1 FROM member_upload_usage'),'rejected packages do not consume storage');
            $member->action('submit-download',$data);
            check($guest->request('?p=file&id=1')===$bytes,'immediate download is accessible');
            $member->action('submit-download',$data,409);
            $admin->action('approval-settings',$form('member',3));
            check(ApprovalPolicy::required('downloads',3) && !ApprovalPolicy::required('topics',3),'clear overrides');
            $member->action('submit-download',['title'=>'Held download','body'=>'A pending upload.']+$data);
            check((int)value('SELECT hidden FROM downloads WHERE id=2')===2,'pending by secondary group');
            foreach ([$guest,$member,$mod] as $client) {
                $client->request('?p=downloads&id=2',null,404);
                $client->request('?p=file&id=2',null,404);
                check(!str_contains($client->request('?p=downloads'),'Held download'),'private while waiting');
            }
            check(str_contains($admin->request('?p=admin'),'Downloads awaiting approval'),'admin work count');
            $queue=$admin->request('?p=approvals');
            check(str_contains($queue,'Held download') && preg_match('/value="approve-download".*?name="revision" value="([a-f0-9]+)"/s',$queue,$m)===1,'download review form');
            $decision=['id'=>'2','revision'=>$m[1]];
            $mod->action('approve-download',$decision,403);
            $admin->action('approve-download',$decision);
            check($guest->request('?p=file&id=2')===$bytes,'published only after approval');
            check((int)value('SELECT bytes FROM member_upload_usage WHERE member=3')===2*strlen($bytes),'counts each submission even if deduplicated');
            add('group_limits',['team'=>2,'upload_mib'=>0]);
            $member->action('submit-download',['title'=>'Quota denied','body'=>'Third upload']+$data,403);
            check((int)value('SELECT COUNT(*) FROM downloads')===2,'upload group block still applies');
        });
        verifyDatabase();
        echo "Approval rules, member submissions, access and group precedence passed.\n";
    } finally {
        $db=$previous;
        foreach ($env as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $folder=dirname(__DIR__).'/.approval-tests-'.bin2hex(random_bytes(12));
    ensure(mkdir($folder,0700),'Cannot create isolated approval test site.');
    try {approvalPolicyTests($folder);echo "PASS $checks assertions.\n";}
    finally {clearTestDir($folder);}
}
