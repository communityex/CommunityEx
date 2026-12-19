<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/AchievementImport.php';

function achievementTestImport(string $site): void {
    $sql=<<<'SQL'
INSERT INTO demo_core_applications (app_directory,app_version) VALUES ('core','VERSION.0');
INSERT INTO demo_core_member_badges (id,member,badge,datetime,actor,recognize) VALUES
 (45,140,4,1680000000,7,'Omitted recognition'),(46,140,700,1680000000,7,NULL);
INSERT INTO demo_core_badges (id,image,manually_awarded,badge_use_image) VALUES (4,'omitted.png',1,1);
INSERT INTO demo_core_member_ranks (id,points,title,icon) VALUES (7,120,'Past title','unused.jpg');
INSERT INTO demo_core_members (member_id,achievements_points) VALUES (140,7654321),(3,8000000);
INSERT INTO demo_core_sys_lang_words (lang_id,word_key,word_default,word_custom) VALUES
 (1,'core_badges_4','Old award','<b>Imported helper</b>'),
 (1,'core_badges_desc_4','An earlier honor',NULL),
 (1,'core_member_ranks_7','Imported rank title',NULL),
 (1,'unrelated_4','Other text',NULL);
SQL;
    foreach ([4,5] as $version) {
        $file=$site.'/source'.$version.'.sql'.($version===5?'.gz':'');
        $fixture=str_replace('VERSION',(string)$version,$sql);
        file_put_contents($file,$version===5?gzencode($fixture):$fixture);
        $counts=importAchievements($version,$file,'demo_');
        check($counts['ranks']===1 && $counts['badges']===1 && $counts['awards']===1 && $counts['member_totals']===1,
            'Version '.$version.' recognized private migration records');
        check($counts['unmapped_members']===1 && $counts['unmapped_badges']===1,'Skip missing legacy mappings and badges');
        check(!value('SELECT count(*) FROM achievement_legacy_points') && !value('SELECT count(*) FROM achievement_badges WHERE source_id IS NOT NULL'),
            'Achievement preview rolls back');
        rejects(fn()=>importAchievements($version,$file,'other_'),'No supported');
        rejects(fn()=>importAchievements($version===4?5:4,$file,'demo_'),'does not match');
    }
    $added=importAchievements(5,$file,'demo_',true);
    check($added['status']==='applied' && value('SELECT recipient FROM achievement_legacy_points')===2 &&
        value('SELECT points FROM achievement_legacy_points')===7654321,'Imported points use mapped identities only');
    $badge=one('SELECT * FROM achievement_badges WHERE source_id=4');
    check($badge['title']==='Imported helper' && $badge['description']==='An earlier honor' && !$badge['enabled'] &&
        $badge['metric']==='manual','Badge translation is plain text and disabled');
    check(value('SELECT title FROM achievement_ranks WHERE source_id=7')==='Imported rank title' &&
        !value('SELECT enabled FROM achievement_ranks WHERE source_id=7'),'Imported ranks start hidden');
    check(!value('SELECT count(*) FROM achievement_awards'),'No historical awards become public');
    $again=importAchievements(5,$file,'demo_',true);
    check($again['already_staged']===4 && value('SELECT count(*) FROM achievement_legacy_awards')===1,'Repeat import is idempotent');
    file_put_contents($site.'/partial.sql.gz',substr(gzencode($sql),0,-5));
    rejects(fn()=>importAchievements(5,$site.'/partial.sql.gz','demo_',true),'gzip');
}

function achievementTests(string $dir): void {
    global $db;
    $previous=$db??null;
    $site=$dir.'/achievements-'.bin2hex(random_bytes(8));
    ensure(mkdir($site.'/private',0700,true),'Cannot create achievement fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off',
        'CX_CHALLENGE_LOGIN'=>null,'CX_UPLOADS'=>null,'CX_DOWNLOADS'=>null,'CX_SCREENSHOTS'=>null,'CX_ATTACHMENT_DIR'=>null] as $key=>$value) {
        $restore[$key]=getenv($key);
        putenv($value===null?$key:$key.'='.$value);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Writer'=>'member','Reader'=>'member','Helper'=>'moderator',
            'UnlistedPerson'=>'member','BlockedPerson'=>'member','RestrictedPerson'=>'member'] as $name=>$role) {
            add('users',['name'=>$name,'role'=>$role,'email'=>strtolower($name).'@example.test',
                'password'=>$hash,'joined'=>time(),'blocked'=>(int)($name==='BlockedPerson'),
                'listed'=>(int)($name!=='UnlistedPerson'),'reputation'=>1234567]);
        }
        add('legacy',['kind'=>'members','source_id'=>'140','local_id'=>2,'original'=>'{}']);
        add('boards',['name'=>'Open area','access'=>'public']);
        add('boards',['name'=>'Members','access'=>'members']);
        add('boards',['name'=>'Restricted child','access'=>'public','parent'=>2]);
        foreach ([[1,0,0],[1,1,0],[3,0,0],[1,0,1]] as $i=>[$board,$hidden,$archived]) {
            add('topics',['title'=>'Topic '.($i+1),'board'=>$board,'author'=>2,'created'=>1,'updated'=>1,'hidden'=>$hidden,'archived'=>$archived]);
        }
        foreach ([[1,2,0],[1,2,0],[1,2,1],[2,2,0],[3,2,0],[4,2,0],[1,5,0],[1,6,0],[3,7,0]] as $i=>[$topic,$author,$hidden]) {
            add('posts',['topic'=>$topic,'author'=>$author,'hidden'=>$hidden,'body'=>'Synthetic post','created'=>$i===0?1:time()]);
        }
        query('UPDATE topics SET answer=2 WHERE id=1');
        foreach ([2,3,5,6] as $user) add('reactions',['post'=>2,'user'=>$user,'label'=>'Like']);
        achievementTestImport($site);
        withServer($site,static function(string $origin) use ($password): void {
            $login=static function(string $name) use ($origin,$password): TestClient {
                $client=new TestClient($origin);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request('?p=leaderboard');
                return $client;
            };
            $guest=new TestClient($origin);
            $owner=$login('owner');
            $writer=$login('writer');
            $reader=$login('reader');
            $helper=$login('helper');
            $page='?p=achievements&id=2';
            $settings='?p=achievement-admin';
            foreach ([$guest,$writer,$helper] as $visitor) $visitor->request($settings,null,403);
            $guest->request('?p=achievements',null,403);
            foreach ([$guest,$writer,$owner] as $visitor) {
                $leaders=$visitor->request('?p=leaderboard');
                check(str_contains($leaders,'9 points') && str_contains($leaders,'2 posts') &&
                    !str_contains($leaders,'1234567') && !str_contains($leaders,'7654321') &&
                    !str_contains($leaders,'UnlistedPerson') && !str_contains($leaders,'BlockedPerson') &&
                    !str_contains($leaders,'RestrictedPerson'),'Only publicly attributable points are counted');
                $visitor->request('?p=achievements&id=5',null,404);
                $visitor->request('?p=achievements&id=6',null,404);
                $profile=$visitor->request($page);
                check(str_contains($profile,'Helping hand') && !str_contains($profile,'Imported helper') &&
                    !str_contains($profile,'imported points'),'Automatic public badges omit private imports');
            }
            check(str_contains($guest->request('?p=leaderboard&filter=7'),'8 points'),'Time filtering uses the public post date');
            $adminPage=$owner->request($settings);
            check(str_contains($adminPage,'Imported leaderboard') && str_contains($adminPage,'7,654,321 points'),'private historical top scores');
            add('legacy',['kind'=>'members','source_id'=>'145','local_id'=>5,'original'=>'{}']);
            configure('achievement_import_preview','1');
            check(!str_contains($guest->request('?p=leaderboard'),'UnlistedPerson'),'claimed unlisted account remains private');
            query('UPDATE users SET password=NULL WHERE id=5');
            $localBoard=$guest->request('?p=leaderboard');
            check(str_contains($localBoard,'UnlistedPerson') && !str_contains($localBoard,'?p=achievements&amp;id=5') &&
                !str_contains($localBoard,'7,654,321') && !str_contains($localBoard,'RestrictedPerson'),'local preview shows only public bylines');
            $guest->request('?p=achievements&id=5',null,404);
            query('UPDATE users SET public_stats=0 WHERE id=5');
            check(!str_contains($guest->request('?p=leaderboard'),'UnlistedPerson'),'local preview respects private statistics');
            query('UPDATE users SET public_stats=1 WHERE id=5');
            configure('achievement_import_preview','0');
            check(!str_contains($guest->request('?p=leaderboard'),'UnlistedPerson'),'leaving the preview restores the ordinary leaderboard');
            query('UPDATE users SET public_stats=0 WHERE id=3');
            check(str_contains($guest->request($page),'7 points'),'Reactions from members with private statistics are excluded');
            query('UPDATE users SET public_stats=0 WHERE id=2');
            $guest->request($page,null,404);
            check(str_contains($reader->request('?p=leaderboard'),'No public contributions'),'Private statistics suppress all public scoring');
            query('UPDATE users SET public_stats=1 WHERE id IN (2,3)');
            check(str_contains($owner->request($settings),'Imported helper'),'Imported badge available for admin review');
            $weights=['enabled'=>'on','history'=>'on','posts'=>2,'answers'=>6,'likes'=>3,'revision'=>1];
            $writer->action('achievement-settings',$weights,403);
            $helper->action('achievement-rank',['title'=>'Staff','points'=>2],403);
            $owner->request('',['action'=>'achievement-settings']+$weights,403);
            $owner->action('achievement-settings',['answers'=>101]+$weights,422);
            check(setting('achievement_posts','1')==='1','Invalid scoring settings roll back');
            $owner->action('achievement-settings',$weights);
            $owner->action('achievement-settings',$weights,409);
            check(str_contains($guest->request($page),'13 points'),'Score weights apply immediately');
            $own=$writer->request('?p=achievements');
            check(str_contains($own,'7,654,321 imported points') && !str_contains($own,'Imported helper'),'Historical points appear privately after opt-in');
            $manual=(int)value('SELECT id FROM achievement_badges WHERE source_id=4');
            $badge=['id'=>$manual,'revision'=>1,'title'=>'Past <helper>','metric'=>'manual','enabled'=>'on'];
            $owner->action('achievement-badge',$badge);
            check(str_contains($writer->request($page),'Past &lt;helper&gt;'),'Imported award is shown privately after approval');
            foreach ([$guest,$reader,$owner] as $other) {
                $public=$other->request($page);
                check(!str_contains($public,'Past &lt;helper&gt;') && !str_contains($public,'imported points'),'Imported awards are never public');
            }
            $rank=['title'=>'Bright & early','points'=>10,'enabled'=>'on'];
            $owner->action('achievement-rank',$rank);
            $owner->action('achievement-rank',$rank,422);
            check(str_contains($guest->request($page),'Bright &amp; early'),'New rank threshold takes effect');
            $owner->action('achievement-badge',['title'=>'Answering','metric'=>'answers','target'=>1,'enabled'=>'on']);
            check(str_contains($guest->request($page),'Answering'),'Custom automatic award');
            $owner->action('achievement-badge',['title'=>'Local helper','metric'=>'manual','enabled'=>'on']);
            $award=['id'=>value("SELECT id FROM achievement_badges WHERE title='Local helper'"),'revision'=>1,'recipient'=>2];
            $writer->action('achievement-award',$award,403);
            $owner->action('achievement-award',['recipient'=>5]+$award,422);
            $owner->action('achievement-award',$award);
            $owner->action('achievement-award',$award,409);
            check(str_contains($guest->request($page),'Local helper'),'Public manual award');
            $owner->action('achievement-revoke',$award);
            check(!str_contains($guest->request($page),'Local helper'),'Manual award revocation');
            query('UPDATE posts SET hidden=1 WHERE id=2');
            $profile=$reader->request($page);
            check(str_contains($profile,'2 points') && !str_contains($profile,'Answering') && !str_contains($profile,'Helping hand'),
                'Hidden accepted answer loses reactions and badges immediately');
            query("UPDATE boards SET access='admin' WHERE id=1");
            check(str_contains($owner->request('?p=leaderboard'),'No public contributions') &&
                str_contains($guest->request($page),'0 points'),'Restricting a board removes its public scores');
            $owner->action('achievement-settings',['posts'=>1,'answers'=>1,'likes'=>1,'revision'=>2]);
            $guest->request('?p=leaderboard',null,404);
            $reader->request($page,null,404);
            $owner->request($settings);
        });
        verifyDatabase();
        echo "Rank, badge, historical import and leaderboard privacy checks passed.\n";
    } finally {
        $db=$previous;
        foreach ($restore as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-achievements-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create achievement test directory.');
    try {
        achievementTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
