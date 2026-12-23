<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/Flood.php';
require_once __DIR__.'/SearchIndex.php';

function searchFloodTests(string $dir): void {
    global $db;
    $prior=$db??null;
    $site=$dir.'/search-'.bin2hex(random_bytes(8));
    ensure(mkdir($site,0700),'Test setup failed.');
    $env=[];
    foreach (['CX_DATA'=>$site,'CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_SECURITY_PROFILE'=>'standard',
        'CX_AUDIT_KEY'=>null,'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null] as $key=>$new) {
        $env[$key]=getenv($key);
        putenv($new===null?$key:$key.'='.$new);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $secret=bin2hex(random_bytes(18));
        $hash=passwordFor($secret);
        foreach (['alex'=>'admin','reader'=>'member','helper'=>'moderator'] as $name=>$role)
            add('users',['name'=>$name,'role'=>$role,'joined'=>1,'email'=>$name.'@example.test','password'=>$hash]);
        add('boards',['name'=>'Forum one','access'=>'public']);
        add('boards',['name'=>'Private planning','access'=>'admin']);
        add('boards',['name'=>'Forum two','access'=>'public']);
        $now=time()-100;
        for ($i=1;$i<=26;$i++) {
            $title=$i===25?'Hidden item':($i===26?'Private item':'Weekly news '.$i);
            $topic=add('topics',['board'=>$i===26?2:($i===24?3:1),'title'=>$title,'author'=>2,'hidden'=>(int)($i===25),
                'created'=>$now+$i,'updated'=>$i===1?$now-604800:$now+$i,'tags'=>'information']);
            add('posts',['topic'=>$topic,'created'=>$now+$i,'author'=>2,'body'=>'Report on the local show']);
        }
        add('posts',['topic'=>1,'created'=>$now,'author'=>2,'body'=>'Unpublished response','hidden'=>1]);
        $team=add('teams',['name'=>'Authors']);
        add('membership',['user'=>2,'team'=>$team]);
        foreach (['published'=>'public','draft'=>'public','archived'=>'public','team'=>'groups','staff'=>'admin','member'=>'members'] as $slug=>$access) {
            add('site_pages',['title'=>'Guide '.$slug,'body'=>'See GitHub','slug'=>'help-'.$slug,'team'=>$team,
                'state'=>in_array($slug,['draft','archived'],true)?$slug:'published','access'=>$access,'updated'=>$now]);
        }
        $open=add('collections',['name'=>'Downloads','access'=>'public']);
        $private=add('collections',['name'=>'Unlisted','access'=>'admin']);
        $child=add('collections',['name'=>'Under admin','access'=>'public','parent'=>$private]);
        foreach (['Free','Hidden','Paid','Restricted child'] as $title) {
            add('downloads',['collection'=>$title==='Restricted child'?$child:$open,'title'=>$title.' package',
                'version'=>'5.4.3','description'=>'Available on GitHub','created'=>$now,'updated'=>$now,
                'hidden'=>(int)($title==='Hidden'),'paid'=>(int)($title==='Paid')]);
        }
        withServer($site,static function($base)use($secret){
            $guest=new TestClient($base);
            $owner=new TestClient($base);
            $user=new TestClient($base);
            $helper=new TestClient($base);
            foreach ([[$owner,'alex'],[$user,'reader'],[$helper,'helper']] as [$client,$login]) {
                $client->request('?p=login');
                $client->action('login',['email'=>$login.'@example.test','password'=>$secret]);
                $client->request();
            }
            $guest->request('?p=posting-controls',null,403);
            $helper->request('?p=posting-controls',null,403);
            $user->action('posting-controls',[],403);
            $settings=$owner->request('?p=posting-controls');
            $form=['search_area'=>'all'];
            foreach (postingSettings() as $key=>[$label,$default]) {
                check(str_contains($settings,'name="'.$key.'"'),'control rendered '.$key);
                $form[$key]=(string)$default;
            }
            $owner->action('posting-controls',['post_min_chars'=>'101','post_max_chars'=>'100']+$form,422);
            $owner->action('posting-controls',['flood_login-ip_hits'=>'0']+$form,422);
            check(setting('post_max_chars')==='','invalid settings do not partly commit');
            $search='?p=search&q=Report';
            $s=$guest->request($search.'&area=posts&sort=oldest&forum=1&started_by=reader');
            check(str_contains($s,'23 topics') && str_contains($s,'Weekly news 1</a>') && !str_contains($s,'Weekly news 21</a>'),'search starts on the correct page');
            check(str_contains($s,'area=posts&amp;forum=1') && str_contains($s,'sort=oldest&amp;started_by=reader'),'filters preserved in pagination');
            check(!str_contains($s,'Private planning') && !str_contains($s,'Hidden item'),'only permitted forum choices');
            $s=$guest->request($search.'&area=posts&sort=oldest&forum=1&started_by=reader&page=9999');
            check(str_contains($s,'Weekly news 23</a>') && !str_contains($s,'Weekly news 1</a>'),'clamp to final page');
            check(str_contains($guest->request($search.'&days=7'),'23 topics'),'recent activity filter');
            check(str_contains($guest->request($search.'&area=titles'),'No topics found.'),'body excluded');
            check(str_contains($guest->request('?p=search&q=Unpublished'),'No topics found.'),'hidden reply excluded');
            $guest->request($search.'&forum=2',null,404);
            $guest->request($search.'&sort=invalid',null,422);
            if (version_compare((string)value('SELECT sqlite_version()'),'3.43.0','>=') &&
                value("SELECT sqlite_compileoption_used('ENABLE_FTS5')")) {
                SearchIndex::rebuild(true);
                query("UPDATE posts SET body=body || ' 日本語検索' WHERE topic IN (1,25,26)");
                $unicode='?p=search&area=posts&q='.rawurlencode('日本語');
                $found=$guest->request($unicode);
                check(str_contains($found,'1 topic') && str_contains($found,'Weekly news 1</a>') &&
                    !str_contains($found,'Private item') && !str_contains($found,'Hidden item'),
                    'indexed multilingual search restricts topics and boards');
                query('UPDATE topics SET board=2 WHERE id=1');
                check(str_contains($guest->request($unicode),'No topics found.'),'moving a topic immediately revokes search access');
                query('UPDATE topics SET board=1 WHERE id=1');
                query("UPDATE posts SET body='Report on the local show' WHERE topic=1 AND hidden=0");
                check(str_contains($guest->request($unicode),'No topics found.'),'indexed search excludes hidden matching reply after an edit');
            }
            $resources=$guest->request('?p=search&q=github');
            check(str_contains($resources,'Guide published') && str_contains($resources,'Free package')
                && !str_contains($resources,'No topics found.'),'resource results without discussions');
            foreach (['Guide archived','Guide draft','Guide staff','Guide member','Guide team','Paid package','Hidden package','Restricted child package'] as $deny)
                check(!str_contains($resources,$deny),'excluded resource '.$deny);
            $mine=$user->request('?p=search&q=github');
            check(str_contains($mine,'Guide team') && str_contains($mine,'Guide member') && !str_contains($mine,'Guide staff'),'page audience follows membership');
            check(!str_contains($helper->request('?p=search&q=github'),'Guide team'),'other groups excluded');
            check(!str_contains($guest->request('?p=search&q=github&forum=1'),'resource-results'),'board filter narrows search');
            check(str_contains($guest->request('?p=downloads&q=5.4.3'),'Free package'),'version in catalog');
            check(str_contains($guest->request('?p=downloads&q=github'),'Free package'),'description in catalog');
            // Start the independent flood-limit fixture with a fresh time window.
            query('UPDATE limits SET expires=0');
            $settings=['search_min_chars'=>'3','flood_search-guest_hits'=>'2','flood_search-guest_seconds'=>'150',
                'flood_search-member_hits'=>'1','flood_publish_hits'=>'2','flood_publish_seconds'=>'180',
                'flood_login-ip_hits'=>'2','flood_login-ip_seconds'=>'42','flood_login-email_hits'=>'1',
                'flood_login-email_seconds'=>'155','post_min_chars'=>'2','title_min_chars'=>'4','search_area'=>'titles']+$form;
            $owner->action('posting-controls',$settings);
            $guest->request('?p=search&q=Hi');
            check(str_contains($guest->request($search),'No topics found.'),'new default title scope');
            $guest->request($search.'&area=posts');
            $other=new TestClient($base);
            $other->request($search,null,429);
            check(preg_match('/^Retry-After: [1-9][0-9]*/mi',$other->headers)===1,'guest delay returned to browser');
            $user->request($search);
            $user->request($search,null,429);
            $helper->request($search);
            $user->action('create',['title'=>'Ok','body'=>'Details','board'=>1],422);
            $user->action('reply',['body'=>'First','id'=>1]);
            $user->action('reply',['body'=>'Second','id'=>1],429);
            check(value('SELECT count(*) FROM posts WHERE topic=1')===3,'only one accepted reply');
            $owner->action('posting-controls',['member_search'=>'1','post_delay'=>'29','flood_publish_hits'=>'10']+$settings);
            $guest->request($search,null,403);
            $user->action('reply',['id'=>1,'body'=>'Third']);
            $user->action('reply',['id'=>1,'body'=>'Fourth'],429);
            check(value('SELECT count(*) FROM posts WHERE topic=1')===4,'minimum spacing enforced');
            $user->action('logout');
            foreach (['reader'=>303,'READER'=>429,'helper'=>429] as $name=>$status) {
                $visitor=new TestClient($base);
                $visitor->request('?p=login');
                $visitor->action('login',['email'=>$name.'@example.test','password'=>$secret],$status);
            }
            query('UPDATE limits SET expires=0');
            $visitor->request('?p=login');
            $visitor->action('login',['email'=>'helper@example.test','password'=>$secret]);
            check(str_contains($visitor->request(),'Account menu'),'expired login quota resets');
        });
        verifyDatabase();
        echo "Custom search, member settings, posting delay and login budgets passed.\n";
    } finally {
        $db=$prior;
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}
