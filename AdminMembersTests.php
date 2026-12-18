<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function adminMembersTests(string $dir): void {
    global $db;
    $previous=$db??null;
    $private=$dir.'/admin-members';
    ensure(mkdir($private,0700),'Cannot create isolated account directory.');
    $env=[];
    foreach (['CX_DATA'=>$private,'CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null] as $name=>$value) {
        $env[$name]=getenv($name);
        putenv($value===null?$name:$name.'='.$value);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $password=bin2hex(random_bytes(20));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Reader'=>'member','Helper'=>'moderator','Other admin'=>'admin','Locked'=>'member'] as $name=>$role) {
            add('users',['name'=>$name,'role'=>$role,'joined'=>time(),'blocked'=>(int)($name==='Locked'),
                'email'=>strtolower(str_replace(' ','-',$name)).'@example.test','password'=>$hash]);
        }
        $pending=add('users',['name'=>'Imported <account>','role'=>'member','listed'=>0,'joined'=>10]);
        add('legacy',['kind'=>'members','source_id'=>18,'local_id'=>$pending,'original'=>'{}']);
        add('two_step',['user'=>$pending,'secret'=>'synthetic-factor-secret']);
        for ($n=1;$n<=PAGE+3;$n++) add('users',['name'=>sprintf('Searchable %02d',$n),'joined'=>$n,'email'=>'sample'.$n.'@example.test']);
        $primary=add('teams',['name'=>'First group']);
        $team=add('teams',['name'=>'Research <review>']);
        add('membership',['user'=>2,'team'=>$primary,'main'=>1]);
        $board=add('boards',['name'=>'Team board','access'=>'groups']);
        add('grants',['board'=>$board,'team'=>$team]);
        add('activation_requests',['ticket'=>'synthetic-test','user'=>2,'version'=>1,'address_hash'=>'sample','expires'=>time()+600]);
        withServer($dir,function(string $base) use($password,$hash,$pending,$primary,$team,$board) {
            $login=static function(string $name) use($base,$password): TestClient {
                $client=new TestClient($base);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request();
                return $client;
            };
            $guest=new TestClient($base);
            $reader=$login('reader');
            $helper=$login('helper');
            $owner=$login('owner');
            foreach ([$guest,$reader,$helper] as $visitor) {
                $denied=$visitor->request('?p=admin-members',null,403);
                check(!str_contains($denied,'reader@example.test'),'account directory restricted');
                $visitor->request('?p=admin-members&id=2',null,403);
            }
            foreach ([$reader,$helper] as $visitor) {
                $visitor->action('manage-member-search',['q'=>'reader'],403);
                $visitor->action('manage-member-block',['id'=>2,'blocked'=>1,'member_version'=>1],403);
            }
            $memberView=$owner->request('?p=admin-members');
            check(str_contains($memberView,'Find accounts') && str_contains($memberView,'manage-member-search'),'admin directory');
            $where='';
            $search=static function(array $query) use ($owner,&$where): string {
                $owner->action('manage-member-search',$query);
                $where=$owner->location;
                check((bool)preg_match('/^\?p=admin-members&filter=[a-f0-9]{32}$/D',$where),'opaque search handle only');
                return $owner->request($where);
            };
            $results=$search(['q'=>'READER@EXAMPLE.TEST']);
            check(str_contains($results,'reader@example.test') && !str_contains($results,'helper@example.test'),'case-insensitive email search');
            check(!str_contains($where,'reader') && !str_contains($where,'@'),'email stays out of search URL');
            $other=$login('other-admin');
            $expired=$other->request($where);
            check(str_contains($expired,'search expired'),'search handles belong to one administrator session');
            $results=$search(['q'=>'#'.$pending]);
            check(str_contains($results,'Imported &lt;account&gt;') && !str_contains($results,'reader@example.test'),'account ID search and name escaping');
            $results=$search(['q'=>'Help','role'=>'moderator','status'=>'unblocked']);
            check(str_contains($results,'helper@example.test') && !str_contains($results,'locked@example.test'),'combined name and role filters');
            $results=$search(['role'=>'member','status'=>'blocked']);
            check(str_contains($results,'locked@example.test') && !str_contains($results,'reader@example.test'),'blocked status filter');
            check(str_contains($search(['q'=>'not-here']),'No accounts match'),'empty search results');
            $results=$search(['q'=>'Searchable','role'=>'member','status'=>'pending']);
            $token=explode('filter=',$where)[1];
            check(str_contains($results,'page=2&amp;p=admin-members&amp;filter='.$token) &&
                str_contains($results,'name="filter" value="'.$token.'"'),'pagination keeps filters without disclosing terms');
            $last=$owner->request($where.'&page=2');
            check(str_contains($last,'Searchable 23') && !str_contains($last,'Searchable 01'),'second result page');
            $owner->action('manage-member-search',['role'=>'root'],422);
            $owner->action('manage-member-search',['status'=>'unknown'],422);

            $inactive=$owner->request('?p=admin-members&id='.$pending);
            check(str_contains($inactive,'missing login email') && str_contains($inactive,'Two-step sign-in') &&
                str_contains($inactive,'Enabled') && !str_contains($inactive,'synthetic-factor-secret'),'import state and two-step status without key');
            $detail=$owner->request('?p=admin-members&id=2');
            check(str_contains($detail,'First group') && str_contains($detail,'Primary') && str_contains($detail,'Research &lt;review&gt;') &&
                str_contains($detail,'name="member_version" value="1"') && !str_contains($detail,$hash),'membership overview and versioned controls');
            foreach ([1,4] as $id) {
                $protected=$owner->request('?p=admin-members&id='.$id);
                check(str_contains($protected,'Protected account') && !str_contains($protected,'value="manage-member-'),'protected account has no actions');
                foreach (['role','block','sessions','grant','revoke'] as $verb) {
                    $owner->action('manage-member-'.$verb,['id'=>$id,'role'=>'member','blocked'=>'1','team'=>$team,'member_version'=>1],403);
                }
            }
            $owner->request('?p=admin-members&id=123456',null,404);
            $act=static function(string $verb,int $version,array $fields=[],int $status=303) use($owner): void {
                $owner->action('manage-member-'.$verb,['id'=>2,'member_version'=>$version]+$fields,$status);
                if ($status===303) check($owner->location==='?p=admin-members&id=2','return to the selected account');
            };
            $owner->request('',['action'=>'manage-member-role','role'=>'moderator','id'=>2,'member_version'=>1,'csrf'=>'expired'],403);
            $act('role',1,['role'=>'admin'],422);
            $act('block',1,['blocked'=>'2'],422);
            $act('grant',1,['team'=>999],422);
            $act('grant',1,['team'=>$primary],409);
            $act('revoke',1,['team'=>$team],409);
            check(!value('SELECT count(*) FROM audit') && value('SELECT version FROM users WHERE id=2')===1,'failed actions preserve account and audit');
            $act('role',1,['role'=>'moderator']);
            check(value('SELECT role FROM users WHERE id=2')==='moderator' && !value('SELECT count(*) FROM activation_requests WHERE user=2'),
                'role changed and obsolete activation attempts cleared');
            $reader->request('?p=settings',null,403);
            $act('block',1,['blocked'=>1],409);
            $act('role',2,['role'=>'member']);
            $reader=$login('reader');
            $act('sessions',3);
            $reader->request('?p=settings',null,403);
            $act('block',4,['blocked'=>1]);
            $reader->request('?p=login');
            $reader->action('login',['email'=>'reader@example.test','password'=>$password],403);
            $act('block',5,['blocked'=>0]);
            $reader=$login('reader');
            $reader->request('?p=board&id='.$board,null,404);
            $act('grant',6,['team'=>$team]);
            $reader->request('?p=settings',null,403);
            $reader=$login('reader');
            check(str_contains($reader->request('?p=board&id='.$board),'Team board'),'group grant allows access after fresh sign-in');
            $act('revoke',7,['team'=>$team]);
            $reader->request('?p=settings',null,403);
            $login('reader')->request('?p=board&id='.$board,null,404);
            check(value('SELECT count(*) FROM membership WHERE user=2 AND main=1')===1,'unrelated primary membership retained');
            $audit=rows('SELECT actor,event FROM audit ORDER BY id');
            check(count($audit)===7 && count(array_filter($audit,static fn($r)=>$r['actor']===1 &&
                str_contains($r['event'],'#2') && !str_contains($r['event'],'@')))===7,'one audit entry per change with numeric identity');
            check(value('SELECT password FROM users WHERE id=2')===$hash && value('SELECT version FROM users WHERE id=2')===8 &&
                value('SELECT count(*) FROM users WHERE role=\'admin\' AND blocked=0 AND version=1')===2,'credentials and privileged users unchanged');
        });
        verifyDatabase();
        echo "Admin account search, access, groups and revocation checks passed.\n";
    } finally {
        $db=$previous;
        foreach ($env as $name=>$value) putenv($value===false?$name:$name.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-admin-members-'.bin2hex(random_bytes(12));
    ensure(mkdir($dir,0700),'Cannot create isolated member fixture.');
    try {adminMembersTests($dir);echo "PASS $checks assertions.\n";}
    finally {clearTestDir($dir);}
}
