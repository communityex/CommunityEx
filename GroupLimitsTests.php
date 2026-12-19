<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/GroupLimits.php';
require_once __DIR__.'/Actions.php';

function groupLimitsTests(string $dir): void {
    global $db,$me,$admin;
    $previous=[$db??null,$me??null,$admin??null,$_POST,$_SESSION??[],$_SERVER];
    $site=$dir.'/groups-'.bin2hex(random_bytes(10));
    ensure(mkdir($site,0700),'Cannot create group limits fixture.');
    $env=[];
    foreach (['CX_DATA'=>$site,'CX_HTTPS'=>null,'CX_SECURITY_PROFILE'=>'standard','CX_LOCAL_ONLY'=>'1',
        'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null,'CX_AUDIT_KEY'=>null] as $key=>$val) {
        $env[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        $db=connect(true);
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Reader'=>'member','Other'=>'member'] as $name=>$role)
            add('users',['name'=>$name,'email'=>strtolower($name).'@example.test','joined'=>1,'role'=>$role,'password'=>$hash]);
        foreach (['Regular','Limited'] as $name) add('teams',compact('name'));
        add('membership',['user'=>2,'team'=>1,'main'=>1]);
        add('membership',['user'=>2,'team'=>2,'main'=>0]);
        add('boards',['name'=>'Test board','access'=>'public']);
        add('collections',['name'=>'Test downloads','access'=>'members']);
        $files=[];
        foreach (['first','second','hidden','paid'] as $name) {
            $listing=add('downloads',['collection'=>1,'title'=>$name,'description'=>'Fixture','created'=>1,
                'updated'=>1,'hidden'=>(int)($name==='hidden'),'paid'=>(int)($name==='paid')]);
            $fp=fopen('php://temp','w+b');
            fwrite($fp,$name);rewind($fp);
            $files[$name]=putObject('download',$listing,$name.'.txt',$fp,strlen($name),hash('sha256',$name));
            fclose($fp);
        }
        $picture=add('files',['download'=>2,'name'=>'thumb.png','bytes'=>3]);
        add('media',['file'=>$picture,'root'=>'screenshots','relative_path'=>'thumb.png','expected'=>3]);
        $me=one('SELECT * FROM users WHERE id=2');$admin=false;
        $first=fileFor($files['first']);
        $_SERVER['REQUEST_METHOD']='GET';
        reserveGroupDownload($first);
        check(!array_filter(memberGroupLimits(2),static fn($v)=>$v!==null) &&
            !value('SELECT count(*) FROM group_download_usage'),'no limits or download tracking by default');
        $blank=array_fill_keys(array_keys(GROUP_LIMIT_FIELDS),'');
        $save=static function(int $team,int $rev,array $form) use($blank):void {
            $_POST=['id'=>(string)$team,'group_revision'=>(string)$rev]+$form+$blank;
            atomic(fn()=>saveGroupLimits($team,1));
        };
        rejects(fn()=>$save(1,0,['topics'=>'2']),'Administrator access');
        $me=one('SELECT * FROM users WHERE id=1');$admin=true;
        foreach (['-1','1.5','10001','01','1e3'] as $bad) rejects(fn()=>$save(1,0,['downloads'=>$bad]),'whole number');
        $save(1,0,['upload_mib'=>'4','downloads'=>'3','messages'=>'0','topics'=>'2','posts'=>'6']);
        $save(2,0,['upload_mib'=>'1','downloads'=>'1','posts'=>'1']);
        rejects(fn()=>$save(2,0,[]),'Group limits changed');
        $limits=memberGroupLimits(2);
        check($limits['upload_mib']===1 && $limits['downloads']===1 && $limits['messages']===0 &&
            $limits['topics']===2 && $limits['posts']===1 && $limits['reports']===null,
            'strictest primary and secondary group limits applied independently');
        check(groupDailyLimit(1,5)===1 && groupDailyLimit(5,1)===1 && groupDailyLimit(0,0)===0 &&
            groupDailyLimit(0,null)===null && groupDailyLimit(0,4)===4,'groups cannot raise site policy');
        query('UPDATE storage_budget SET daily_mib=0');
        atomic(fn()=>chargeMemberUpload(2,STORAGE_MIB,0));
        rejects(fn()=>atomic(fn()=>chargeMemberUpload(2,1,0)),'daily allowance');
        atomic(fn()=>chargeMemberUpload(3,2*STORAGE_MIB,0));
        check(value('SELECT bytes FROM member_upload_usage WHERE member=2')===STORAGE_MIB,'rejected upload rolls back');
        $save(2,1,['upload_mib'=>'0','downloads'=>'1','posts'=>'1']);
        rejects(fn()=>atomic(fn()=>chargeMemberUpload(2,1,0)),'unavailable for your group');
        $me=one('SELECT * FROM users WHERE id=2');$admin=false;
        $_SERVER['REQUEST_METHOD']='HEAD';
        reserveGroupDownload($first);
        $_SERVER['REQUEST_METHOD']='GET';
        reserveGroupDownload(fileFor($picture));
        check(!value('SELECT count(*) FROM group_download_usage'),'HEAD and screenshots excluded');
        add('group_download_usage',['day'=>intdiv(time(),86400)-31,'member'=>2,'listing'=>2]);
        reserveGroupDownload($first);
        reserveGroupDownload($first);
        rejects(fn()=>reserveGroupDownload(fileFor($files['second'])),'allowance reached');
        check(value('SELECT count(*) FROM group_download_usage')===1 && value('SELECT listing FROM group_download_usage')===1,
            'old usage cleared and repeated listing uses one slot');
        query('DELETE FROM group_download_usage');
        $_SERVER=$previous[5];
        if (is_file(__DIR__.'/public/index.php')) {
            withServer($site,static function(string $base) use($password,$files,$blank) {
                $login=static function(string $name) use($base,$password):TestClient {
                    $client=new TestClient($base);
                    $client->request('?p=login');
                    $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                    $client->request('?p=settings');
                    return $client;
                };
                $owner=$login('owner');$reader=$login('reader');$second=$login('reader');$other=$login('other');
                $reader->request('?p=group-limits',null,403);
                $reader->action('group-limits-save',['id'=>1],403);
                $form=$owner->request('?p=group-limits&id=2');
                check(str_contains($form,'name="group_revision" value="2"') && str_contains($form,'Limited'),
                    'administrator sees selected group and revision');
                $path=static fn(string $name):string=>'?p=file&id='.$files[$name];
                $reader->request($path('hidden'),null,404);
                $reader->request($path('paid'),null,404);
                $reader->request($path('first'),null,416,'10-15');
                check(!value('SELECT count(*) FROM group_download_usage'),'invalid and inaccessible files are free');
                check($reader->request($path('first'),null,206,'0-1')==='fi' &&
                    $second->request($path('first'),null,206,'2-4')==='rst' &&
                    $reader->request($path('first'))==='first','ranges and retries share one listing across sessions');
                $denied=$second->request($path('second'),null,429,'0-1');
                check(str_contains($denied,'allowance reached') && !str_contains($second->headers,'Content-Range:') &&
                    !str_contains($second->headers,'Content-Disposition:'),'quota denial is HTML without package headers');
                check($other->request($path('second'))==='second','unrelated member inherits normal permissions');
                $reader->action('create',['board'=>1,'title'=>'First post','body'=>'Discussion']);
                $second->action('reply',['id'=>1,'body'=>'Another post'],429);
                $reader->action('send',['id'=>0,'title'=>'Group limit','recipient'=>1,'body'=>'Not sent'],403);
                $change=['id'=>2,'group_revision'=>2,'downloads'=>'0']+$blank;
                $owner->action('group-limits-save',$change);
                $owner->action('group-limits-save',$change,409);
                $reader->request($path('first'),null,403);
                $owner->action('group-limits-save',['id'=>2,'group_revision'=>3]+$blank);
                check($reader->request($path('second'))==='second' && memberGroupLimits(2)['downloads']===3,
                    'clearing the stricter group restores the other group limit');
            });
        }
        verifyDatabase();
        echo "Group allowances, inherited limits and distinct download accounting passed.\n";
    } finally {
        [$db,$me,$admin,$_POST,$_SESSION,$_SERVER]=$previous;
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    groupLimitsTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
