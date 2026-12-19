<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/GalleryTests.php';
require_once __DIR__.'/PrivacyErasure.php';
require_once __DIR__.'/PrivacyExport.php';

// Disposable site only. The image and imported member record are synthetic.
function profileIdentityTests(string $dir): void {
    global $db;
    $previous=$db??null;
    $site=$dir.'/profile-identity-'.bin2hex(random_bytes(8));
    ensure(mkdir($site.'/private',0700,true) && mkdir($site.'/uploads',0700),'Cannot initialize profile fixture.');
    $restore=['PHP_INI_SCAN_DIR'=>getenv('PHP_INI_SCAN_DIR')];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off',
        'CX_CHALLENGE_LOGIN'=>null,'CX_UPLOADS'=>realpath($site.'/uploads'),'CX_DOWNLOADS'=>null,
        'CX_SCREENSHOTS'=>null,'CX_ATTACHMENT_DIR'=>null,'CX_SECURITY_PROFILE'=>'standard','CX_AUDIT_KEY'=>null,
        'CX_ERASURE_HOLD'=>null,'CX_ERASURE_CONFIRM'=>null] as $k=>$v) {
        $restore[$k]=getenv($k);
        putenv($v===null?$k:$k.'='.$v);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        ensure(realpath(one('PRAGMA database_list')['file'])===realpath($site.'/private/community.sqlite'),'Wrong test database.');
        $now=time();
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Writer'=>'member','Reader'=>'member','Helper'=>'moderator'] as $name=>$role)
            add('users',['name'=>$name,'role'=>$role,'joined'=>$now,'email'=>strtolower($name).'@example.test','password'=>$hash]);
        configure('title','Profile checks');
        configure('attachment_types','png,jpeg');
        configure('flood_publish_hits','50');
        add('boards',['name'=>'Discussion','access'=>'public']);
        add('topics',['board'=>1,'title'=>'Profiles','author'=>2,'created'=>$now,'updated'=>$now]);
        add('posts',['topic'=>1,'author'=>2,'body'=>'Visible reply','created'=>$now]);
        add('posts',['topic'=>1,'author'=>2,'body'=>'Hidden reply','created'=>$now,'hidden'=>1]);
        $legacy='<p>Archive &amp; friends</p><script>unsafe()</script><img src="https://invalid.test/pixel">'.
            '<a href="https://invalid.test">Hello</a>[img]https://invalid.test/photo[/img]';
        add('legacy',['kind'=>'members','source_id'=>'28','local_id'=>2,
            'original'=>json_encode(['profile'=>['signature'=>$legacy]],JSON_THROW_ON_ERROR)]);
        $pixel=galleryTestPng(20,12);
        file_put_contents($site.'/uploads/portrait.png',$pixel);
        $old=add('files',['avatar'=>2,'name'=>'portrait.png','bytes'=>strlen($pixel)]);
        add('media',['file'=>$old,'root'=>'uploads','relative_path'=>'portrait.png','expected'=>strlen($pixel),'state'=>'present']);
        $marker='Synthetic camera data '.bin2hex(random_bytes(8));
        $source=galleryTestPng(780,480,$marker);
        file_put_contents($site.'/photo.png',$source);
        file_put_contents($site.'/second.png',galleryTestPng(130,80));
        file_put_contents($site.'/wide.png',galleryTestPng(8193,1));
        file_put_contents($site.'/fake.png','<svg xmlns="http://www.w3.org/2000/svg"></svg>');
        $login=static function(string $origin,string $name) use ($password): TestClient {
            $client=new TestClient($origin);
            $client->request('?p=login');
            $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
            $client->request('?p=settings');
            return $client;
        };
        $file=static fn(string $name='photo.png'): CURLFile=>new CURLFile($site.'/'.$name,'image/png',$name);
        if (!galleryGdReady()) {
            withServer($site,static function(string $origin) use ($login,$file): void {
                $writer=$login($origin,'writer');
                if (!str_contains($writer->request('?p=settings'),'name="avatar"')) {
                    $writer->action('identity-avatar',['profile_revision'=>0,'avatar'=>$file()],403);
                    check(profileIdentity(2)['revision']===0,'missing GD protects the previous avatar');
                }
            });
        }
        $gd=galleryTestGd($site);
        withServer($site,static function(string $origin) use ($site,$login,$file,$gd,$marker,$source,$pixel,$old): void {
            $guest=new TestClient($origin);
            $guest->request();
            $admin=$login($origin,'owner');
            $writer=$login($origin,'writer');
            $reader=$login($origin,'reader');
            $helper=$login($origin,'helper');
            $rev=static fn(int $id=2): array=>['profile_revision'=>profileIdentity($id)['revision']];
            $topic='?p=topic&id=1';
            $profile='?p=member&id=2';
            $preview='?p=preview&id=';
            $guest->request('?p=settings',null,403);
            $guest->action('identity-signature',['signature'=>'No session']+$rev(),403);
            $reader->action('identity-signature',['id'=>2,'signature'=>'Not mine']+$rev(),403);
            $writer->request('',['action'=>'identity-signature','csrf'=>'expired','signature'=>'Bad token']+$rev(),403);
            $reader->action('identity-policy',[],403);
            check($guest->request($preview.$old)===$pixel,'imported avatar remains visible when listed');
            $settings=$writer->request('?p=settings');
            check(str_contains($settings,'Review imported signature') && str_contains($settings,"Archive &amp; friends\nHello")
                && !str_contains($settings,'invalid.test') && !str_contains($settings,'unsafe()'),'private import preview is plain text');
            check(!str_contains($reader->request('?p=settings'),'Archive') && !str_contains($guest->request($profile),'Archive')
                && !str_contains($guest->request($topic),'Archive'),'only owner can review imported suggestion');
            $writer->action('identity-signature',['signature'=>"Archive & friends\nHello"]+$rev());
            check(!str_contains($guest->request($topic),'Archive') && !str_contains($admin->request('?p=admin-members&id=2'),'Archive &amp; friends'),
                'saving a draft does not publish it or share it with staff');
            foreach (['https://example.test','www.example.test','[img]image[/img]','<img src=x>',"one\ntwo\nthree\nfour\nfive",
                str_repeat('é',301),"bidi\u{202e}spoof","example.\u{200B}test"] as $bad)
                $writer->action('identity-signature',['signature'=>$bad,'signature_visible'=>'on']+$rev(),422);
            check(profileIdentity(2)['signature']==="Archive & friends\nHello",'invalid signature leaves draft unchanged');
            $text="Research & ideas\n2 < 3";
            $escaped="Research &amp; ideas\n2 &lt; 3";
            $publish=['signature'=>$text,'signature_visible'=>'on'];
            $writer->action('identity-signature',$publish+$rev());
            check(str_contains($guest->request($profile),$escaped) && str_contains($guest->request($topic),$escaped)
                && substr_count($helper->request($topic),$escaped)===1,'escaped signature on profile and visible posts only');
            $reader->action('identity-reader',$rev(3));
            check(!str_contains($reader->request($topic),$escaped) && !str_contains($reader->request($profile),$escaped)
                && str_contains($guest->request($topic),$escaped),'reader opt-out affects only that member');
            $reader->action('identity-reader',['show_signatures'=>'on']+$rev(3));
            check(str_contains($reader->request($topic),$escaped),'reader opt-in restores signatures');
            $writer->action('profile',['bio'=>'Testing']);
            $guest->request($profile,null,404);
            $guest->request($preview.$old,null,404);
            check(!str_contains($guest->request($topic),$escaped) && $writer->request($preview.$old)===$pixel,
                'unlisting hides signature and protects preview');
            $helper->action('identity-remove-signature',['id'=>2]+$rev(),403);
            $writer->action('profile',['bio'=>'Testing','listed'=>'1']);
            query('UPDATE users SET blocked=1 WHERE id=2');
            check(!str_contains($guest->request($topic),$escaped),'blocked signature hidden');
            $guest->request($preview.$old,null,404);
            query('UPDATE users SET blocked=0 WHERE id=2');
            check(str_contains($admin->request('?p=admin-members'),'Avatars and signatures'),'site-wide profile settings available');
            $admin->action('identity-policy');
            $guest->request($preview.$old,null,404);
            $writer->action('identity-signature',$publish+$rev(),403);
            check(!str_contains($guest->request($topic),$escaped),'site-wide switch hides existing signatures');
            $admin->action('identity-policy',['profile_avatars'=>'on','profile_signatures'=>'on']);
            $stale=$rev();
            $reader->action('identity-remove-signature',['id'=>2]+$rev(),403);
            $helper->action('identity-remove-signature',['id'=>1]+$rev(1),403);
            check(str_contains($helper->request($profile),'Remove signature'),'moderator has profile removal controls');
            $helper->action('identity-remove-signature',['id'=>2]+$rev());
            $writer->action('identity-signature',$publish+$stale,409);
            check(!str_contains($guest->request($topic),$escaped) && !str_contains($writer->request('?p=settings'),'Review imported signature'),
                'staff removal defeats stale edits and imported fallback');
            $writer->action('identity-signature',$publish+$rev());
            $admin->action('identity-remove-signature',['id'=>2]+$rev());
            check((int)value("SELECT COUNT(*) FROM audit WHERE event='Removed signature for member #2'")===2,
                'moderator and administrator removals audited without signature text');
            $writer->action('identity-signature',$publish+$rev());
            $writer->action('identity-remove-signature',$rev());
            check(profileIdentity(2)['signature']==='','member can remove signature');
            $writer->action('identity-signature',$publish+$rev());

            $reader->action('identity-remove-avatar',['id'=>2]+$rev(),403);
            $reader->action('identity-avatar',['id'=>2,'avatar'=>$file()]+$rev(),403);
            $writer->action('identity-avatar',['avatar'=>'https://invalid.test']+$rev(),422);
            $writer->action('identity-remove-avatar',$rev());
            $guest->request($preview.$old,null,404);
            $writer->request('?p=file&id='.$old,null,404);
            check(profileAvatarFile(2)===0 && file_get_contents($site.'/uploads/portrait.png')===$pixel,
                'removed import returns to initials without modifying the source');
            if (!$gd) {
                $writer->action('identity-avatar',['avatar'=>$file()]+$rev(),403);
                return;
            }
            check(str_contains($settings,'name="avatar"') && str_contains($settings,'enctype="multipart/form-data"'),
                'member avatar upload form uses multipart');
            $upload=static function(string $name='photo.png',int $status=303) use ($writer,$rev,$file): void {
                $writer->action('identity-avatar',['avatar'=>$file($name)]+$rev(),$status);
            };
            $upload('fake.png',422);
            $upload('wide.png',422);
            configure('attachment_types','jpeg');
            $upload('photo.png',422);
            configure('attachment_types','png,jpeg');
            $upload();
            $active=profileAvatarFile(2);
            $photo=$guest->request($preview.$active);
            $info=getimagesizefromstring($photo);
            check($active!==$old && $info[0]===256 && $info[1]===256 && $info['mime']==='image/png'
                && !str_contains($photo,$marker) && $photo!==$source,'new avatar is a re-encoded square without metadata');
            check(storageBudget()['database_bytes']===strlen($photo) &&
                value('SELECT bytes FROM member_upload_usage WHERE member=2')===max(strlen($source),strlen($photo)),
                'stored and submitted image bytes charged');
            $guest->request($preview.$old,null,404);
            $writer->action('profile',['bio'=>'Testing']);
            $guest->request($preview.$active,null,404);
            $guest->request('?p=file&id='.$active,null,404);
            check($writer->request($preview.$active)===$photo,'owner can review their private upload');
            $writer->action('profile',['listed'=>'1']);
            add('teams',['name'=>'No uploads']);
            add('membership',['team'=>1,'user'=>2,'main'=>1]);
            add('group_limits',['team'=>1,'upload_mib'=>0]);
            $before=$rev();
            $upload('second.png',403);
            check($before===$rev() && $guest->request($preview.$active)===$photo,
                'rejected group quota preserves earlier photo and revision');
            query('DELETE FROM group_limits WHERE team=1');
            $shared=putFile(1,'shared.png',$photo);
            $upload('second.png');
            $replacement=$guest->request($preview.profileAvatarFile(2));
            check(getimagesizefromstring($replacement)[0]===80 && $guest->request($preview.$shared)===$photo,
                'replacement leaves a shared post object readable');
            $writer->action('identity-remove-avatar',$rev());
            check(!profileAvatarFile(2) && storageBudget()['database_bytes']===strlen($photo),
                'removal releases only unshared bytes and never restores imported avatar');
            $guest->request($preview.$old,null,404);
            $upload();
            $helper->action('identity-remove-avatar',['id'=>2]+$rev());
            check(!profileAvatarFile(2) && value('SELECT COUNT(*) FROM objects')===1,'moderator can remove a shared avatar');
            $upload('second.png');
        });

        $case=static fn(string $kind)=>add('privacy_cases',['user'=>2,'kind'=>$kind,'status'=>'review',
            'verified'=>1,'verified_by'=>1,'verified_at'=>$now,'verified_version'=>1,'created'=>$now,'updated'=>$now]);
        $export=privacyExport($case('access'));
        $data=json_decode(file_get_contents(dataDir().'/exports/'.$export['file']),true,128,JSON_THROW_ON_ERROR);
        $section=$data['sections']['profile_identity'];
        check(count($section)===1 && $section[0]['signature']===profileIdentity(2)['signature'] &&
            ($section[0]['uploaded_avatar_bytes']!==null)===$gd && !isset($section[0]['digest']),'private export contains only own profile settings and size');
        $id=$case('deletion');
        $first=privacyErasure($id);
        check($first['profile_reset']===['signatures'=>1,'uploaded_avatars'=>(int)$gd] &&
            $first['retained_examples_for_review']['avatars']===1,'erasure preview distinguishes local and imported avatars');
        query("UPDATE profile_identity SET signature='Changed signature' WHERE member=2");
        rejects(fn()=>privacyErasure($id,true,$first['confirmation']),'Expired or changed preview');
        $second=privacyErasure($id);
        privacyErasure($id,true,$second['confirmation']);
        check(profileIdentity(2)['signature']==='' && !profileAvatarFile(2) && !profileAvatarAllowed(2,$old)
            && !value('SELECT 1 FROM files WHERE avatar=2 AND digest IS NOT NULL'),
            'erasure removes native avatar and signature, suppressing imports');
        verifyDatabase();
        echo 'Profile and privacy checks passed. '.($gd?'GD avatar checks passed.':'GD unavailable, uploads disabled.').PHP_EOL;
    } finally {
        $db=$previous;
        foreach ($restore as $k=>$v) putenv($v===false?$k:$k.'='.$v);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-profile-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create temporary profile fixture.');
    try {
        profileIdentityTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
