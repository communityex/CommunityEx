<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/DeleteReply.php';
require_once __DIR__.'/TwoStep.php';

// Use the migration pipeline so this discussion carries the actual source
// mappings, a hidden solution, an attachment, reactions and a topic subscription.
function importedTopicRemovalTests(string $site): void {
    global $db;
    $data=$site.'/imported';
    ensure(mkdir($data,0700),'Cannot create imported discussion site.');
    putenv('CX_DATA='.$data);
    $db=connect(true);
    $password=bin2hex(random_bytes(18));
    $hash=passwordFor($password);
    add('users',['name'=>'Owner','role'=>'admin','email'=>'owner@example.test','password'=>$hash,'joined'=>1]);
    fixture(5,$site.'/snapshot');
    (new Migrator())->run($site.'/snapshot',false);
    query("UPDATE boards SET access='public'");
    query("UPDATE users SET email='author@example.test',password=? WHERE id=2",[$hash]);
    $mod=add('users',['name'=>'Helper','role'=>'moderator','email'=>'mod@example.test','password'=>$hash,'joined'=>1]);
    $attachment=file_get_contents($site.'/snapshot/files/test.txt');
    $topic=(int)value("SELECT local_id FROM legacy WHERE kind='topics' AND source_id='54'");
    $board=(int)value('SELECT board FROM topics WHERE id=?',[$topic]);
    $file=(int)value('SELECT id FROM files WHERE post=1');
    check($topic>0 && $file>0 && $board>0 && value('SELECT count(*) FROM posts WHERE topic=?',[$topic])===2,
        'imported thread and file exist');
    $protected=static fn()=>[
        rows('SELECT * FROM legacy ORDER BY kind,source_id'),
        rows('SELECT * FROM posts ORDER BY id'),
        rows('SELECT * FROM files ORDER BY id'),
        rows('SELECT * FROM reactions ORDER BY post'),
        rows('SELECT * FROM follows ORDER BY topic'),
        rows('SELECT board,created,updated,author,title,locked,answer FROM topics ORDER BY id')
    ];
    $original=$protected();
    withServer($site,static function(string $base) use($password,$mod,$topic,$board,$file,$attachment,$original,$protected): void {
        $login=static function(string $name,bool $unlock=false) use($base,$password): TestClient {
            $c=new TestClient($base,$unlock);
            $c->request('?p=login');
            $c->action('login',['email'=>$name.'@example.test','password'=>$password]);
            $c->request();
            return $c;
        };
        $owner=$login('owner',true);
        $locked=$login('owner');
        $moderator=$login('mod');
        $author=$login('author');
        $guest=new TestClient($base);
        $path='?p=topic&id='.$topic;
        $forum='?p=board&id='.$board;
        $bin=$forum.'&filter=trash';
        $download='?p=file&id='.$file;
        $target=['id'=>$topic];
        $confirmed=$target+['confirm'=>'trash'];
        $state=static fn()=>(int)value('SELECT hidden FROM topics WHERE id=?',[$topic]);
        $absent=static function(TestClient $viewer) use($path,$forum,$download): void {
            $viewer->request($path,null,404);
            $viewer->request('?p=jump&id=1',null,404);
            $viewer->request($download,null,404);
            foreach ([$forum,$forum.'&filter=featured','?p=activity&filter=featured'] as $url)
                check(!str_contains($viewer->request($url),'Migrated'),'removed topic absent from '.$url);
        };
        check($guest->request($download)===$attachment,'public import attachment starts readable');
        check(str_contains($owner->request($path),'value="trash-topic"'),'unlocked admin sees trash control');
        foreach ([$guest,$author,$moderator,$locked] as $other) {
            check(!str_contains($other->request($path),'value="trash-topic"'),'no trash control without admin unlock');
            $other->action('trash-topic',$confirmed,403);
        }
        foreach (['pinned','featured','hidden'] as $flag) {
            $author->action($flag,$target,403);
            $locked->action($flag,$target,403);
        }
        $owner->request('',['action'=>'trash-topic','csrf'=>'expired']+$confirmed,403);
        $owner->action('trash-topic',$target,422);
        $owner->action('recover-topic',$target,409);
        query('UPDATE posts SET hidden=2 WHERE id=2');
        $owner->action('trash-topic',$confirmed,409);
        query('UPDATE posts SET hidden=1 WHERE id=2');
        check($state()===0 && $protected()===$original,'failed removals leave imported data intact');
        // The source topic is pinned. Toggle it in both directions.
        $moderator->action('pinned',$target);
        check((int)value('SELECT pinned FROM topics WHERE id=?',[$topic])===0,'moderator unpins imported topic');
        $moderator->action('pinned',$target);
        $moderator->action('featured',$target);
        $page=$author->request($path);
        check(str_contains($page,'Pinned') && str_contains($page,'Featured') &&
            str_contains($guest->request($forum.'&filter=featured'),'Migrated'),'pin and feature visible to readers');
        $moderator->action('hidden',$target);
        check($state()===1,'moderator hides topic');
        $absent($author);
        check(!str_contains($owner->request($path),'value="delete-topic"'),'imported discussion cannot be purged');
        $moderator->action('hidden',$target);
        check($guest->request($download)===$attachment,'unhide restores file access');

        $owner->action('trash-topic',$confirmed);
        check($owner->location===$forum && $state()===4,'thread moved to its board trash');
        $owner->action('trash-topic',$confirmed,409);
        $owner->action('hidden',$target,404);
        $moderator->action('featured',$target,404);
        foreach ([$guest,$author,$moderator,$locked,$owner] as $viewer) $absent($viewer);
        foreach ([$guest,$author,$moderator,$locked] as $other) {
            $page=$other->request($bin);
            check(!str_contains($page,'Migrated') && !str_contains($page,'value="recover-topic"'),'trash is admin only');
            $other->action('recover-topic',$target,403);
        }
        $page=$owner->request($bin);
        check(str_contains($page,'Migrated') && str_contains($page,'value="recover-topic"') &&
            !str_contains($page,'example.txt'),'trash lists only the record and restore action');
        check($protected()===$original,'trash preserves source mappings, posts and relationships');
        $owner->action('recover-topic',$target);
        check($owner->location===$path && $state()===1,'recovery is a hidden review step');
        $owner->action('recover-topic',$target,409);
        $absent($guest);
        $absent($author);
        $page=$moderator->request($path);
        check(str_contains($page,'Hidden topic') && str_contains($page,'Second') && $owner->request($download)===$attachment,
            'staff can review the hidden thread and attachment');
        $owner->action('hidden',$target);
        $page=$guest->request($path);
        check($state()===0 && str_contains($page,'Pinned') && str_contains($page,'Featured') &&
            !str_contains($page,'>Second<') && $guest->request($download)===$attachment && $protected()===$original,
            'republishing preserves hidden replies, flags and all original attachment bytes');
        foreach (['Moved to trash','Restored as hidden'] as $description)
            check(value('SELECT count(*) FROM audit WHERE actor=1 AND event=?',[$description.' topic #'.$topic])===1,
                'one administrator audit entry for '.$description);
        foreach (['pinned'=>2,'featured'=>1,'hidden'=>2] as $flag=>$count)
            check(value('SELECT count(*) FROM audit WHERE actor=? AND event=?',[$mod,"Toggled $flag on topic #$topic"])===$count,
                'only successful moderator changes audited for '.$flag);
    });
    verifyDatabase();
    echo "Imported topic moderation, trash, hidden recovery and attachment checks passed.\n";
}

function deleteReplyTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/removal';
    ensure(mkdir($site.'/data',0700,true),'Cannot create deletion test site.');
    $env=[];
    foreach (['CX_DATA'=>$site.'/data','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_SECURITY_PROFILE'=>null,
        'CX_AUDIT_KEY'=>null,'CX_ERASURE_HOLD'=>null,'CX_POST_HISTORY'=>null,'CX_CAPTCHA_MODE'=>'off',
        'CX_CHALLENGE_LOGIN'=>null] as $key=>$val) {
        $env[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['owner'=>'admin','helper'=>'admin','mod'=>'moderator','writer'=>'member'] as $name=>$role)
            add('users',['name'=>$name,'email'=>$name.'@example.test','password'=>$hash,'joined'=>1,'role'=>$role]);
        add('boards',['name'=>'Questions','access'=>'public']);
        add('topics',['board'=>1,'title'=>'How to fold','created'=>1,'updated'=>2,'author'=>4,'answer'=>2]);
        add('posts',['topic'=>1,'body'=>'Opening question','author'=>4,'created'=>1]);
        add('posts',['topic'=>1,'body'=>'Superseded reply','author'=>4,'created'=>2,'hidden'=>1]);
        add('flags',['post'=>2,'user'=>3,'reason'=>'Review please','closed'=>1]);
        add('alerts',['post'=>2,'user'=>3]);
        add('reactions',['post'=>2,'user'=>3,'label'=>'Like']);
        add('reads',['topic'=>1,'user'=>4,'last_post'=>2]);
        $t=one('SELECT * FROM topics WHERE id=1');
        $p=one('SELECT * FROM posts WHERE id=2');
        check(replyRemovalExpiry('1900000000.12e4'.str_repeat('a',60))===1900000000,'digest cannot alter the review deadline');
        check(replyRemovalExpiry('1900000000.invalid')===0,'reject an incomplete proof');
        check(replyRetention($t,$p,false)==='','eligible hidden local reply');
        foreach (['CX_ERASURE_HOLD'=>'1','CX_POST_HISTORY'=>'1','CX_SECURITY_PROFILE'=>'restricted',
            'CX_AUDIT_KEY'=>bin2hex(random_bytes(32))] as $key=>$val) {
            putenv($key.'='.$val);
            check(replyRetention($t,$p,false)!=='','retention protection '.$key);
            putenv($key);
        }
        foreach ([
            "INSERT INTO settings VALUES('sealed_log','1')",
            "INSERT INTO security_events VALUES(1,1,1,'Test','ok',0,'a','b','c')",
            "INSERT INTO legacy VALUES('posts','77',2,'{}')",
            "INSERT INTO flags(post,user,reason) VALUES(2,2,'Open')",
            "INSERT INTO flags(post,user,reason,closed) VALUES(2,2,'Unknown',NULL)",
            "INSERT INTO flags(post,user,reason,closed) VALUES(2,2,'Other status',2)",
            "INSERT INTO files(post,name,bytes) VALUES(2,'note.txt',5)",
            "INSERT INTO post_revisions(post,editor,previous,changed,reason) VALUES(2,1,'Old body',1,'Edit')",
            "INSERT INTO privacy_cases(user,kind,created,updated,legal_hold) VALUES(4,'access',1,1,1)",
            "INSERT INTO privacy_cases(user,kind,created,updated,legal_hold) VALUES(3,'access',1,1,1)"
        ] as $sql) atomic(function() use($sql,$t,$p) {
            query($sql);
            check(replyRetention($t,$p,false)!=='','protected reply retained');
        },true);
        check(replyRetention(['archived'=>1]+$t,$p,false)!=='','archived posts protected');
        check(replyRetention(['hidden'=>1]+$t,$p,true)!=='','topics with replies require individual review');

        withServer($site,function(string $base) use($password) {
            $login=static function(string $name) use($base,$password): TestClient {
                $client=new TestClient($base);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request();
                return $client;
            };
            $review=static function(string $html,string $kind,int $id) use($password): array {
                check((bool)preg_match('~name="action" value="delete-'.$kind.'"><input type="hidden" name="id" value="'.$id.
                    '"><input type="hidden" name="revision" value="([^"]+)"~',$html,$m),'review form for '.$kind);
                return ['id'=>$id,'revision'=>$m[1],'current'=>$password,'reason'=>'duplicate',
                    'confirm'=>'DELETE '.strtoupper($kind).' '.$id];
            };
            $owner=$login('owner');$helper=$login('helper');$moderator=$login('mod');$author=$login('writer');
            $path='?p=topic&id=1';
            $action='delete-reply';
            $ticket=$review($owner->request($path),'reply',2);
            foreach ([$moderator,$author] as $other) {
                check(!str_contains($other->request($path),'value="delete-reply"'),'reply deletion controls are administrator-only');
                $other->action($action,$ticket,403);
            }
            $owner->request('',['action'=>$action,'csrf'=>'expired']+$ticket,403);
            $helper->request($path);
            $helper->action($action,$ticket,409);
            $helper->action('moderate',['id'=>1]);
            $helper->action($action,['id'=>1]+$ticket,409);
            $helper->action('moderate',['id'=>1]);
            $helper->action('moderate',['id'=>2]);
            $owner->action($action,$ticket,409);
            $helper->action('moderate',['id'=>2]);
            query("UPDATE posts SET body='Revised reply' WHERE id=2");
            $owner->action($action,$ticket,409);
            $ticket=$review($owner->request($path),'reply',2);
            query('UPDATE flags SET closed=0');
            $owner->action($action,$ticket,409);
            $helper->action('resolve',['id'=>2]);
            $case=add('privacy_cases',['user'=>4,'kind'=>'restriction','created'=>1,'updated'=>1,'legal_hold'=>1]);
            $owner->action($action,$ticket,409);
            query('UPDATE privacy_cases SET legal_hold=0 WHERE id=?',[$case]);
            $owner->action($action,['confirm'=>'DELETE']+$ticket,422);
            $owner->action($action,['current'=>'unrelated']+$ticket,403);
            $factor=bin2hex(random_bytes(16));
            add('two_step',['user'=>1,'secret'=>TwoStep::seal(1,'seed',random_bytes(20),true)]);
            add('recovery_codes',['user'=>1,'digest'=>TwoStep::recoveryDigest(1,$factor)]);
            $ticket=$review($owner->request($path),'reply',2);
            $owner->action($action,['factor'=>'invalid']+$ticket,403);
            check(value('SELECT count(*) FROM posts')===2 && value('SELECT answer FROM topics WHERE id=1')===2,
                'all failed confirmations leave the reply and solution intact');
            $owner->action($action,['factor'=>$factor]+$ticket);
            check(str_ends_with($owner->location,'#post-1') && value('SELECT count(*) FROM posts')===1,'redirect to preceding post');
            foreach (['reactions','flags','alerts','recovery_codes'] as $table) check(!value("SELECT 1 FROM $table"),'cleared '.$table);
            check(value('SELECT answer FROM topics WHERE id=1')===null && value('SELECT updated FROM topics WHERE id=1')===1 &&
                value('SELECT last_post FROM reads WHERE topic=1 AND user=4')===1,'solution, timestamp and read marker repaired');
            $audit=value("SELECT event FROM audit WHERE actor=1 AND event LIKE 'Permanently deleted reply%'");
            check(str_contains($audit,'#2') && str_contains($audit,'Duplicate') && !str_contains($audit,'Revised reply'),'audit excludes deleted text');
            $owner->action($action,$ticket,404);
            $helper->action('reply',['id'=>1,'body'=>'Follow-up']);
            check(value('SELECT max(id) FROM posts')===3,'a new post never reuses the retired ID');
            $helper->request('?p=jump&id=2',null,404);
            $helper->action('create',['board'=>1,'title'=>'Example','body'=>'Only post']);
            $helper->action('hidden',['id'=>2]);
            $topic=one('SELECT * FROM topics WHERE id=2');
            $opening=one('SELECT * FROM posts WHERE topic=2');
            foreach ([
                "INSERT INTO legacy VALUES('topics','42',2,'{}')",
                "INSERT INTO topic_polls(topic,questions,state) VALUES(2,'[]','closed')",
                "INSERT INTO downloads(collection,title,description,created,updated,topic) VALUES(1,'Manual','Text',1,1,2)",
                "INSERT INTO menu_items(label,kind,target) VALUES('Read','topic','2')"
            ] as $sql) atomic(function() use($sql,$topic,$opening) {
                add('collections',['name'=>'Resources']);
                query($sql);
                check(replyRetention($topic,$opening,true)!=='','linked topic retained');
            },true);
            add('bookmarks',['user'=>3,'topic'=>2]);
            $reviewed=$review($helper->request('?p=topic&id=2'),'topic',2);
            $moderator->action('delete-topic',$reviewed,403);
            $helper->action('delete-reply',['id'=>4]+$reviewed,409);
            $helper->action('delete-topic',$reviewed);
            check($helper->location==='?p=board&id=1' && !value('SELECT 1 FROM topics WHERE id=2')
                && !value('SELECT 1 FROM posts WHERE topic=2'),'standalone hidden topic and opening post removed together');
            foreach (['reads','bookmarks','follows'] as $table)
                check(!value("SELECT 1 FROM $table WHERE topic=2"),'removed linked topic '.$table);
            $helper->action('create',['board'=>1,'title'=>'Next example','body'=>'Another opening']);
            check(value('SELECT max(id) FROM topics')===3 && value('SELECT max(id) FROM posts')===5,'retired topic and root IDs stay unavailable');
        });
        verifyDatabase();
        echo "Hidden reply and standalone topic deletion checks passed.\n";
        importedTopicRemovalTests($site);
    } finally {
        $db=$old;
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-removal-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create test folder.');
    try {
        deleteReplyTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
