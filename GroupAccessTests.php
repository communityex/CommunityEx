<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/GroupAccess.php';

function groupAccessTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/group-access';
    ensure(mkdir($site.'/data',0700,true),'Cannot create group access test site.');
    $env=[];
    foreach (['CX_DATA'=>$site.'/data','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_SECURITY_PROFILE'=>null,
        'CX_AUDIT_KEY'=>null,'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null] as $key=>$val) {
        $env[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $password=bin2hex(random_bytes(16));
        $hash=passwordFor($password);
        foreach (['owner'=>'admin','reader'=>'member','helper'=>'moderator','writer'=>'member'] as $name=>$role)
            add('users',['name'=>$name,'email'=>$name.'@example.test','role'=>$role,'password'=>$hash,'joined'=>1]);
        add('collections',['name'=>'Library','access'=>'public']);
        add('collections',['name'=>'Journals','access'=>'public','parent'=>1]);
        add('collections',['name'=>'Records','access'=>'admin','parent'=>2]);
        add('collections',['name'=>'Courses','access'=>'members','parent'=>1]);
        $sample='Workshop notes';
        foreach ([[],['hidden'=>1],['paid'=>1],['collection'=>3],['collection'=>4]] as $attrs) {
            $id=add('downloads',$attrs+['collection'=>2,'title'=>'A booklet','description'=>'Text','created'=>1,'updated'=>1]);
            $stream=fopen('php://temp','w+b');
            fwrite($stream,$sample);
            rewind($stream);
            $file=putObject('download',$id,'guide.txt',$stream,strlen($sample),hash('sha256',$sample));
            fclose($stream);
            check($file===$id,'fixture file numbering');
        }
        check(groupGatePath(2)===[] && groupGatePath(0)===[],'no initial restrictions');
        withServer($site,function(string $base) use($password,$sample) {
            $login=static function(string $name) use($base,$password): TestClient {
                $client=new TestClient($base);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request();
                return $client;
            };
            $field=static function(string $html,string $name): string {
                check((bool)preg_match('/name="'.$name.'" value="([0-9a-f]+)"/',$html,$m),'review field '.$name);
                return $m[1];
            };
            $page='?p=group-access&id=';
            $action='group-access-save';
            $owner=$login('owner');$reader=$login('reader');$helper=$login('helper');$writer=$login('writer');
            $guest=new TestClient($base);
            $guest->request();
            foreach ([$reader,$helper] as $other) {
                $other->request($page.'1',null,403);
                $other->action('group-add',['name'=>'Test'],403);
                $other->action($action,['id'=>1,'step'=>'confirm'],403);
            }
            $guest->request($page.'1',null,403);
            $form=$owner->request($page.'1');
            check(str_contains($form,'?p=admin-members') && str_contains($form,'?p=admin-forums') &&
                str_contains($form,'?p=group-limits'),'related settings linked');
            $owner->action('group-add',['name'=>'Artists & makers']);
            $owner->action('group-add',['name'=>' artists   & MAKERS '],422);
            $owner->action('group-add',['name'=>'Reviewers']);
            check(!value('SELECT 1 FROM membership') && !value('SELECT 1 FROM collection_groups'),'empty groups have no permissions');
            foreach ([[2,1,1],[2,2,0],[3,1,1],[4,2,1]] as [$user,$team,$main])
                add('membership',compact('user','team','main'));
            check(str_contains($owner->request($page.'1'),'group-limits&amp;id=1">Artists &amp; makers (#1)</a> · 2'),
                'group names escaped and membership count shown');
            check($guest->request('?p=file&id=1')===$sample,'public package initially available');
            $revision=$field($owner->request($page.'1'),'revision');
            $proposal=['id'=>1,'step'=>'review','mode'=>'selected','complete'=>'1','revision'=>$revision];
            $owner->request('',['action'=>$action,'csrf'=>'expired','teams[0]'=>'1']+$proposal,403);
            $owner->action($action,$proposal,422);
            $owner->action($action,['teams[0]'=>'999']+$proposal,422);
            $owner->action($action,['teams[0]'=>'1','teams[1]'=>'1']+$proposal,422);
            $owner->action($action,['teams[0]'=>'1','complete'=>'0']+$proposal,422);
            $owner->action($action,['mode'=>'inherit','teams[0]'=>'1']+$proposal,422);
            $owner->action($action,['revision'=>'changed','teams[0]'=>'1']+$proposal,409);
            $review=static function(int $id,array $teams,string $change) use($owner,$field,$page,$action): array {
                $rev=$field($owner->request($page.$id),'revision');
                $post=['id'=>$id,'step'=>'review','revision'=>$rev,'mode'=>$teams?'selected':'inherit','complete'=>'1'];
                foreach ($teams as $i=>$team) $post['teams['.$i.']']=(string)$team;
                $owner->action($action,$post);
                $html=$owner->request($page.$id.'&review=1');
                check(str_contains($html,$change),'preview explains '.$change);
                return ['id'=>$id,'step'=>'confirm','review'=>$field($html,'review'),'approved'=>'yes'];
            };
            $ticket=$review(1,[1],'Narrow access');
            check(groupGatePath(2)===[],'preview does not affect existing links');
            $owner->action($action,['approved'=>'no']+$ticket,422);
            $owner->action($action,['id'=>2]+$ticket,409);
            $owner->action($action,['teams[0]'=>'2']+$ticket);
            check(groupGatePath(2)===[1=>[1]],'confirmation uses reviewed groups only');
            $owner->action($action,$ticket,409);
            $guest->request('?p=file&id=1',null,404);
            $writer->request('?p=file&id=1',null,404);
            check($helper->request('?p=file&id=1')===$sample,'parent group available to permitted members');
            $child=$review(2,[2],'Narrow access');
            query("UPDATE collections SET access='members' WHERE id=1");
            $owner->action($action,$child,409);
            query("UPDATE collections SET access='public' WHERE id=1");
            $owner->action($action,$review(2,[2],'Narrow access'));
            check(groupGatePath(3)===[2=>[2],1=>[1]],'all active gates inherited by grandchildren');
            check($reader->request('?p=file&id=1')===$sample,'secondary membership can satisfy a child gate');
            $helper->request('?p=file&id=1',null,404);
            $writer->request('?p=file&id=1',null,404);
            foreach ([2,3,4] as $blocked) $reader->request('?p=file&id='.$blocked,null,404);
            check($owner->request('?p=file&id=1')===$sample,'administrator retains access');
            check($helper->request('?p=file&id=5')===$sample,'sibling category unaffected');
            $owner->action($action,$review(2,[1,2],'Widen access'));
            check($helper->request('?p=file&id=1')===$sample,'one group per level suffices');
            $writer->request('?p=file&id=1',null,404);
            $owner->action($action,$review(1,[2],'Replace group access'));
            check($writer->request('?p=file&id=1')===$sample,'group substitution takes effect immediately');
            $helper->request('?p=file&id=1',null,404);
            $owner->action($action,$review(2,[],'Widen access'));
            $guest->request('?p=file&id=1',null,404);
            $cancel=$review(1,[],'Widen access');
            $owner->action($action,['step'=>'cancel','id'=>1]);
            $owner->action($action,$cancel,409);
            $guest->request('?p=file&id=1',null,404);
            $owner->action($action,$review(1,[],'Widen access'));
            check($guest->request('?p=file&id=1')===$sample,'removing both gates restores the public category');
            $guest->request('?p=file&id=5',null,404);
            check(value("SELECT count(*) FROM audit WHERE actor=1 AND event LIKE '%for download category #%'")===6,
                'only confirmed changes recorded in administrator history');
            check(value("SELECT count(*) FROM audit WHERE actor=1 AND event LIKE 'Created member group #%'")===2,'group creation logged');
        });
        verifyDatabase();
        echo "Group creation, download access review and inherited file permissions passed.\n";
    } finally {
        $db=$old;
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-group-access-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create test folder.');
    try {
        groupAccessTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
