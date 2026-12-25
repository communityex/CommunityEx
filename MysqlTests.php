<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

// Defaults to SQLite. Run once per empty server database with CX_DB_DRIVER, HOST, PORT,
// NAME, USER and PASSWORD set (all prefixed CX_DB_). Leave CX_DATA unset.
// The suite removes its own temporary files and never drops the database.
require __DIR__.'/tests.php';

function sqlTestImport(string $dir): void {
    $source=$dir.'/fixture.sql';
    $sql=str_replace(['`g_name` TEXT','`g_id`,`g_name`',"(7,'Readers')"],[
        '`g_name` TEXT,`g_ppd_limit` TEXT,`g_attach_per_post` TEXT,`idm_restrictions` TEXT',
        '`g_id`,`g_name`,`g_ppd_limit`,`g_attach_per_post`,`idm_restrictions`',
        "(7,'Readers',75,1200,'{\"daily_dl\":4,\"weekly_dl\":10,\"monthly_dl\":20,\"daily_bw\":1}')"
    ],sqlFixture(5,'demo_'));
    file_put_contents($source,$sql);
    $snapshot=$dir.'/snapshot';
    // Keep fixture progress out of stdout so the activation session can start.
    ob_start();
    try {(new Backup())->convert('5',$source,$snapshot,'demo_');}
    finally {ob_end_clean();}
    $import=new Migrator();
    $report=$import->run($snapshot);
    check($report['rows']['posts']===2 && value('SELECT COUNT(*) FROM topics')===0,'rollback after import preview');
    check(value('SELECT COUNT(*) FROM users')===1,'preview preserves administrator');
    check($report['groupLimits']['groups']===1 && !value('SELECT COUNT(*) FROM group_limits'),
        'preview recognizes group rules and leaves no limits behind');
    $import->run($snapshot,false);
    check($import->run($snapshot,false)['status']==='already imported','repeat migration is idempotent');
    check(value('SELECT COUNT(*) FROM users')===3 && value('SELECT COUNT(*) FROM boards')===2,'migrated users and boards');
    check(value('SELECT COUNT(*) FROM users WHERE password IS NULL')===2,'private source passwords excluded');
    check(value("SELECT COUNT(*) FROM posts WHERE body='Snowman ☃'")===1,'imported UTF-8');
    check(value('SELECT COUNT(*) FROM downloads')===1 && value('SELECT COUNT(*) FROM media')===1,'linked files imported');
    check(!accessible(null) && count(accessible(['role'=>'admin','id'=>1]))===2,'imported boards require review');
    require_once __DIR__.'/DownloadHistory.php';
    $log=$dir.'/downloads.sql';
    file_put_contents($log,'INSERT INTO demo_downloads_downloads(dfid,dtime) VALUES (1,86401),(1,86500),(1,172800),(99,1);');
    $listing=value("SELECT local_id FROM legacy WHERE kind='downloads' AND source_id='1'");
    $reader=(int)value("SELECT id FROM users WHERE email='reader@example.test'");
    $rules=groupQuotasFor($reader);
    check($rules['downloads_weekly']===10 && $rules['downloads_monthly']===20 &&
        $rules['attachment_total_kib']===1200 && memberGroupLimits($reader)['posts']===75,
        'mapped group caps are enforced on this engine');
    $starts=quotaPeriodStarts(time());
    atomic(static function() use($reader,$listing,$rules,$starts){
        reserveListingSlots($reader,$listing,4,$rules,$starts);
        reserveListingSlots($reader,$listing,4,$rules,$starts);
        reserveTransferBytes($reader,1024,$rules,$starts);
    });
    rejects(fn()=>atomic(fn()=>reserveTransferBytes($reader,1,$rules,$starts)),'allowance reached');
    check((int)value('SELECT COUNT(*) FROM group_download_usage WHERE member=?',[$reader])===1,
        'repeated listing uses one slot across all periods');
    query('INSERT INTO download_daily(download,day,hits) VALUES(?,?,?)',[$listing,1,PHP_INT_MAX]);
    rejects(fn()=>importDownloadHistory(5,$log,'demo_',true),'daily count is invalid or too large');
    query('UPDATE download_daily SET hits=3 WHERE download=? AND day=1',[$listing]);
    $counts=static fn()=>rows('SELECT day,hits FROM download_daily WHERE download=? ORDER BY day',[$listing]);
    $preview=importDownloadHistory(5,$log,'demo_');
    check($preview['mapped_hits']===3 && $preview['unmapped_hits']===1 && $counts()===[['day'=>1,'hits'=>3]],
        'history preview rolls back new and updated daily counters');
    check(importDownloadHistory(5,$log,'demo_',true)['status']==='applied'
        && importDownloadHistory(5,$log,'demo_',true)['status']==='already imported'
        && $counts()===[['day'=>1,'hits'=>5],['day'=>2,'hits'=>1]],'daily history import adds to existing counts once');
    verifyDatabase();
}

// Only run against this suite's freshly installed server fixture. A genuine
// 23 -> 24 migration must preserve imported locks and keep schedules off.
function sqlTestTopicExpiry(string $password): void {
    global $db;
    $topics=rows('SELECT id,locked,lock_at FROM topics ORDER BY id');
    check($topics && !value('SELECT COUNT(*) FROM topics WHERE lock_at<>0')
        && databaseSchemaVersion($db)===DATABASE_SCHEMA_VERSION && password_verify($password,value('SELECT password FROM users WHERE id=1')),
        'newly imported topics inherit the site policy');
    if (isServerDb($db)) {
        check(DatabaseConfig::matches(dataDir()),'disposable topic migration fixture');
        $db->exec('ALTER TABLE topics DROP COLUMN lock_at');
        $db->exec('UPDATE cx_install SET schema_version=23 WHERE id=1');
        rejects(fn()=>connect(),'selected database and application version');
        if (isMysql($db)) {
            $db->exec('ALTER TABLE topics ADD COLUMN lock_at BIGINT UNSIGNED NOT NULL DEFAULT 0');
            rejects(fn()=>connect(upgradeServer:true),'Unexpected topic expiry column');
            check(databaseSchemaVersion($db)===23,'reject unsigned topic override on interrupted upgrade');
            $db->exec('ALTER TABLE topics DROP COLUMN lock_at');
        }
        child(['upgrade-existing','--backup-confirmed']);
        check(databaseSchemaVersion($db)===DATABASE_SCHEMA_VERSION && rows('SELECT id,locked,lock_at FROM topics ORDER BY id')===$topics,
            'topic lock migration preserves imported topics');
    }
    foreach ([-1,4102444800,0] as $stamp) {
        query('UPDATE topics SET lock_at=? WHERE id=?',[$stamp,$topics[0]['id']]);
        check(value('SELECT lock_at FROM topics WHERE id=?',[$topics[0]['id']])===$stamp,
            'signed topic expiry and post-2038 deadlines round trip');
    }
}

// Exercise an interrupted 20 -> 21 migration only inside this run's new,
// disposable server database. The two ALTERs and receipt CREATE have committed.
function sqlTestReceiptRetry(string $password): void {
    global $db;
    check(isMysql($db) && databaseSchemaVersion($db)===DATABASE_SCHEMA_VERSION && DatabaseConfig::matches(dataDir())
        && password_verify($password,value('SELECT password FROM users WHERE id=1'))
        && !value('SELECT COUNT(*) FROM feedback_replies') && !value('SELECT COUNT(*) FROM download_receipts'),
        'fresh server fixture for receipt retry');
    $download=(int)value('SELECT id FROM downloads LIMIT 1');
    $db->exec('DROP TABLE feedback_replies');
    $db->exec('UPDATE cx_install SET schema_version=20 WHERE id=1');
    rejects(fn()=>connect(),'selected database and application version');
    $db->exec('ALTER TABLE download_receipts DROP INDEX receipts_by_date');
    rejects(fn()=>connect(upgradeServer:true),'Unexpected download receipt table');
    check(databaseSchemaVersion($db)===20,'incomplete receipt indexes stop the upgrade');
    $db->exec('CREATE INDEX receipts_by_date ON download_receipts(recorded)');
    query('INSERT INTO download_receipts(listing,reader_id,recorded,handoff) VALUES(?,1,42,0)',[$download]);
    rejects(fn()=>connect(upgradeServer:true),'Unexpected download receipt table');
    check(databaseSchemaVersion($db)===20 && value('SELECT recorded FROM download_receipts')===42,
        'unexpected receipts are preserved without advancing the schema');
    query('DELETE FROM download_receipts WHERE listing=? AND reader_id=1 AND recorded=42',[$download]);
    child(['upgrade-existing','--backup-confirmed']);
    check(databaseSchemaVersion($db)===DATABASE_SCHEMA_VERSION && !value('SELECT COUNT(*) FROM feedback_replies')
        && value('SELECT id FROM downloads LIMIT 1')===$download,'receipt retry finishes both migrations and preserves listings');
}

function sqlTestActivation(string $dir): void {
    require_once __DIR__.'/Actions.php';
    require_once __DIR__.'/AccountActivation.php';
    // Exercise the real queue and password update, replacing only delivery.
    // Never let the HTTP server inherit an enabled mail transport.
    if (!function_exists('mail')) {
        function mail(...$args): bool {throw new LogicException('Only the test mailbox is available.');}
    }
    session_save_path($dir);
    ensure(session_start(),'Cannot start a test session.');
    putenv('CX_IMPORT_ACTIVATION=1');
    putenv('CX_MAIL_FROM=forum@example.test');
    putenv('CX_MAIL_TRANSPORT=php');
    try {
        $mailbox=[];
        $deliver=static function(string $to,string $code) use(&$mailbox): bool {
            $mailbox[]=[$to,$code];
            return true;
        };
        queueActivation('absent@example.test');
        queueActivation('reader@example.test');
        check(processActivationMail($deliver)===1 && processActivationMail($deliver)===0,'one worker claims each activation');
        check(count($mailbox)===1 && $mailbox[0][0]==='reader@example.test','messages only for eligible imported users');
        $password=bin2hex(random_bytes(18));
        rejects(fn()=>confirmImportedActivation('invalid',$password),'Invalid or expired');
        check(value('SELECT attempts FROM activation_requests')===1,'invalid attempt counted before password update');
        check(confirmImportedActivation($mailbox[0][1],$password)==='?p=login','valid code activates imported account');
        check(!value('SELECT COUNT(*) FROM activation_requests')
            && password_verify($password,value("SELECT password FROM users WHERE email='reader@example.test'")),
            'activation sets a new password and removes all pending codes');
    } finally {
        session_destroy();
        foreach (['CX_IMPORT_ACTIVATION','CX_MAIL_FROM','CX_MAIL_TRANSPORT'] as $key) putenv($key);
    }
}

function sqlTestPasswordBridge(): void {
    require_once __DIR__.'/PasswordBridge.php';
    // Exercise real trigger consumption with a synthetic grant, independently
    // of the imported member used for email activation.
    putenv('CX_PASSWORD_IMPORT_KEY='.bin2hex(random_bytes(32)));
    try {
        $address='bridge@example.test';
        $id=add('users',['name'=>'Bridge fixture','email'=>$address,'joined'=>1,'listed'=>0]);
        add('legacy',['kind'=>'members','local_id'=>$id,'source_id'=>'bridge-test',
            'original'=>json_encode(['email'=>$address],JSON_THROW_ON_ERROR)]);
        $user=one('SELECT * FROM users WHERE id=?',[$id]);
        $password=bin2hex(random_bytes(18));
        $hash=password_hash($password,PASSWORD_BCRYPT,['cost'=>10]);
        PasswordBridge::stage($id,$user['version'],$address,$hash,time()+3600);
        $pending=static fn()=>value('SELECT count(*) FROM import_credentials WHERE user=?',[$id]);
        check(PasswordBridge::exchange($user,'incorrect')===null && $pending()===1,'invalid password leaves grant intact');
        $active=PasswordBridge::exchange($user,$password);
        check($active && $active['id']===$id && $active['version']===$user['version']+1
            && $active['password']!==$hash && password_verify($password,$active['password']),
            'password exchange activates the intended member with a new hash');
        check($pending()===0 && PasswordBridge::exchange($user,$password)===null,'grant consumed exactly once');
    } finally {
        putenv('CX_PASSWORD_IMPORT_KEY');
    }
}

// Use the actor's existing authenticated session. Sending HEAD as a guest
// would leave all member read cursors untouched even on a broken build.
function sqlTestHead(TestClient $actor,string $path,int $expected=200): void {
    $ch=curl_init($actor->origin.'/'.$path);
    curl_setopt_array($ch,[CURLOPT_NOBODY=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_COOKIE=>$actor->cookie,
        CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>35,CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false]);
    check(curl_exec($ch)==='' && curl_getinfo($ch,CURLINFO_RESPONSE_CODE)===$expected,
        "HEAD $path returns $expected without a body");
}

function sqlTestReactions(TestClient $owner,TestClient $reader,TestClient $guest,string $url,int $first,int $reply): void {
    $owner->action('like',['id'=>$first]);
    $reader->action('like',['id'=>$reply]);
    // A retry from the enhanced button must work on each SQL adapter.
    $reader->action('like',['id'=>$reply,'set_to'=>'1']);
    check(value('SELECT COUNT(*) FROM reactions WHERE post=?',[$reply])===1,'retrying a like leaves one reaction');
    // Imported labels share the same post/user key as a local Like.
    $other=(int)value("SELECT id FROM users WHERE email='reader@example.test'");
    add('reactions',['post'=>$first,'user'=>$other,'label'=>'Like']);
    add('reactions',['post'=>$reply,'user'=>$other,'label'=>'<Helpful>']);
    $article=static function(string $html,int $post): string {
        check((bool)preg_match('~<article\b[^>]*\bid="post-'.$post.'">(.*?)</article>~s',$html,$match),'post rendered for reaction check');
        return $match[1];
    };
    foreach ([$guest,$reader,$owner] as $actor) {
        $html=$actor->request($url);
        $opening=$article($html,$first);
        $response=$article($html,$reply);
        check(str_contains($opening,'>Like 2</span>') && !str_contains($opening,'Helpful')
            && str_contains($response,'>Like 1</span>') && str_contains($response,'>&lt;Helpful&gt; 1</span>')
            && !str_contains($html,'<Helpful>'),'reaction counts stay grouped by post and escaped label');
        if ($actor===$guest) {
            check(!str_contains($html,'name="action" value="like"'),'guest sees badges without reaction controls');
        } else {
            check(str_contains($opening,$actor===$owner?'Undo reaction</button>':'Like</button>')
                && str_contains($response,$actor===$reader?'Undo reaction</button>':'Like</button>'),
                'undo state belongs to this viewer and post only');
        }
    }
    $reader->action('like',['id'=>$reply]);
    $response=$article($reader->request($url),$reply);
    check(str_contains($response,'Like</button>') && !str_contains($response,'>Like 1</span>')
        && str_contains($response,'>&lt;Helpful&gt; 1</span>'),'withdrawing one reaction preserves another label');
}

function sqlTestWriters(TestClient $owner,TestClient $guest): void {
    $owner->action('blog-settings',['access'=>'public','writers'=>'members','comments'=>'members']);
    $email='writer-fixture@example.test';
    $password=bin2hex(random_bytes(20));
    $uid=add('users',['name'=>'Journalist','email'=>$email,'password'=>passwordFor($password),'joined'=>time()]);
    $member=new TestClient($owner->origin,false);
    $member->request('?p=login');
    $member->action('login',compact('email','password'));
    $member->request('?p=blog-editor');
    $member->action('blog-save',['title'=>'City diary','body'=>'Field notes from the historic district.','intent'=>'submit','category'=>1,'comments_open'=>'on']);
    $id=(int)value("SELECT id FROM blog_entries WHERE author=? AND state='published'",[$uid]);
    check($id>0,'member published directly');
    $member->action('blog-introduction',['id'=>$id,'revision'=>1,'previous'=>0]);
    check(str_contains($guest->request('?p=blogs&filter=writers&q=journa'),'City diary'),'writer lookup and selected title');
    check(str_contains($guest->request('?p=blogs&id='.$uid),'Field notes'),'published entry on writer page');
    $member->action('blog-comment',['id'=>$id,'body'=>'Which neighborhood should we visit next?']);
    check(str_contains($guest->request('?p=blog&id='.$id),'Which neighborhood'),'member comment published directly');
    query('UPDATE users SET listed=0 WHERE id=?',[$uid]);
    check(!str_contains($guest->request('?p=blogs&filter=writers'),'City diary'),'unlisted writer outside directory');
    $guest->request('?p=blogs&id='.$uid,null,404);
}

function sqlTestAttachments(TestClient $owner,TestClient $guest,int $board): void {
    require_once __DIR__.'/GroupLimits.php';
    // A separate member keeps this exercise inside the normal posting window.
    $email='upload-fixture@example.test';
    $password=bin2hex(random_bytes(20));
    $uid=add('users',['name'=>'Attachment tester','email'=>$email,'password'=>passwordFor($password),'joined'=>time()]);
    $member=new TestClient($owner->origin,false);
    $member->request('?p=login');
    $member->action('login',compact('email','password'));
    $hasPicker=static fn(string $html): bool=>(bool)preg_match('~<input\b(?=[^>]*name="attachment\[\]")(?=[^>]*\bmultiple\b)[^>]*>~i',$html);
    check($hasPicker($member->request('?p=new')),'new topic accepts multiple files');
    $batch=static function(array $files): array {
        $data=['attachment_count'=>(string)count($files)];
        $i=0;
        foreach ($files as $name=>$bytes) {
            $mime=str_ends_with($name,'.png')?'image/png':'text/plain';
            $data['attachment['.$i++.']']=new CURLStringFile($bytes,$name,$mime);
        }
        return $data;
    };
    $usage=static fn()=>(int)value('SELECT bytes FROM member_upload_usage WHERE member=?',[$uid]);
    $state=static function() use($usage): array {
        $snapshot=[$usage(),one('SELECT database_bytes,folder_bytes FROM storage_budget WHERE id=1')];
        foreach (['topics','posts','follows','alerts','files','objects','chunks'] as $table)
            $snapshot[]=value("SELECT count(*) FROM $table");
        return $snapshot;
    };
    $reject=static function(string $why,array $target,array $files,int $status=422) use($state,$member): void {
        $before=$state();
        $member->action(isset($target['board'])?'create':'reply',$target+['body'=>'Rejected submission for '.$why]+$files,$status);
        check($state()===$before,$why.' leaves no partial post, file, notification or storage charge');
    };
    $topic=['board'=>$board,'title'=>'Observation reports'];
    $six=[];
    for ($i=1;$i<=6;$i++) $six["note-$i.txt"]="Observation number $i.\n";
    $reject('default attachment count',$topic,$batch($six));

    $primary=add('teams',['name'=>'Upload contributors']);
    $secondary=add('teams',['name'=>'Limited contributors']);
    add('membership',['user'=>$uid,'team'=>$primary,'main'=>1]);
    add('membership',['user'=>$uid,'team'=>$secondary,'main'=>0]);
    $save=static function(int $team,int $revision,array $values) use($owner): void {
        $owner->action('group-limits-save',['id'=>$team,'group_revision'=>$revision]+$values+
            array_fill_keys(array_keys(GROUP_LIMIT_FIELDS),'')+['attachment_count'=>'','attachment_mib'=>'','attachment_storage_mib'=>'']);
    };
    $save($primary,0,['attachment_count'=>4,'attachment_mib'=>3,'attachment_storage_mib'=>6,'upload_mib'=>8]);
    $save($secondary,0,['attachment_count'=>2,'attachment_mib'=>1,'attachment_storage_mib'=>1]);
    $text=static fn(string $name,int $bytes): string=>substr(str_repeat($name."\n",1+intdiv($bytes,strlen($name)+1)),0,$bytes);
    $opening=['north.txt'=>"Northern sky details.\n",'south.txt'=>"Southern sky details.\n"];
    $member->action('create',$topic+['body'=>'Attached two observation reports.']+$batch($opening));
    $id=(int)value('SELECT id FROM topics WHERE board=? AND author=?',[$board,$uid]);
    $url='?p=topic&id='.$id;
    check($id>0 && $hasPicker($member->request($url)),'reply accepts multiple files');
    $owner->action('follow',['id'=>$id]);
    $reply=['id'=>$id];
    $notes=['east.txt'=>$text('Eastern sky',262144),'west.txt'=>$text('Western sky',262144)];
    $member->action('reply',$reply+['body'=>'The second pair covers the rest of the sky.']+$batch($notes));
    $legacy=['extra.txt'=>"One final observation.\n"];
    $member->action('reply',$reply+['body'=>'Older single attachment form.',
        'attachment'=>new CURLStringFile($legacy['extra.txt'],'extra.txt','text/plain')]);
    $posts=rows('SELECT id FROM posts WHERE topic=? ORDER BY id',[$id]);
    check(count($posts)===3,'multiple topic and reply uploads and a legacy single file create exactly three posts');
    $html=$guest->request($url);
    $submitted=0;
    foreach ([$opening,$notes,$legacy] as $i=>$expected) {
        $saved=rows('SELECT id,name FROM files WHERE post=? ORDER BY id',[$posts[$i]['id']]);
        check(array_column($saved,'name')===array_keys($expected),'each post retains its own files in submission order');
        foreach ($saved as $row) {
            $bytes=$expected[$row['name']];
            $submitted+=strlen($bytes);
            check(str_contains($html,$row['name']) && $guest->request('?p=file&id='.$row['id'])===$bytes,
                'listed attachment round-trips without changes');
        }
    }
    check($usage()===$submitted,'daily usage charges each successful attachment once');

    // Verify the same storage and delivery path after staged transfer on each engine.
    $sample="Clouds at sunrise.\n";
    $part=json_decode($member->action('attachment-chunk',['slot'=>0,'offset'=>0,'size'=>strlen($sample),
        'name'=>'cloud.txt','piece'=>new CURLStringFile($sample,'piece.bin','application/octet-stream')],200),true,8,JSON_THROW_ON_ERROR);
    check($part['offset']===strlen($sample) && strlen($part['batch'])===48,'temporary file accepted');
    $member->action('reply',$reply+['attachment_batch'=>$part['batch'],'attachment_count'=>1,'body'=>'Observation for tomorrow.']);
    $submitted+=strlen($sample);
    $fid=value("SELECT id FROM files WHERE name='cloud.txt'");
    check($fid && $guest->request('?p=file&id='.$fid)===$sample && $usage()===$submitted,'staged file delivery and single charge');
    $member->action('attachment-cancel',['batch'=>$part['batch']],409);

    // Every rejected batch has a valid first file. Neither the preceding
    // bytes nor any associated content may survive the failed transaction.
    $first=['valid.txt'=>"Valid first file in a rejected batch.\n"];
    $reject('invalid image bytes',$topic+['tags'=>'validation'],$batch($first+['wrong.png'=>"This is plain text.\n"]));
    $reject('unsupported type',$reply,$batch($first+['wrong.xyz'=>"Unsupported extension.\n"]));
    $reject('secondary group count',$reply,$batch(array_slice($six,0,3,true)));
    $reject('truncated multipart upload',$reply,['attachment_count'=>'2']+$batch($first));
    $reject('secondary group file size',$reply,$batch($first+['large.txt'=>$text('Too large for this group',1048577)]));
    // Each file fits separately. The first fits the remaining allowance,
    // but counting it together with the second crosses one MiB.
    $pair=$batch(['chart.txt'=>$text('Chart',307200),'key.txt'=>$text('Key',307200)]);
    $reject('retained account allowance',$reply,$pair);
    $save($secondary,1,['upload_mib'=>1]);
    $reject('daily upload allowance',$reply,$pair,429);
    $save($secondary,2,['attachment_count'=>0]);
    $reject('zero attachment allowance',$reply,['attachment'=>new CURLStringFile("Legacy form.\n",'legacy.txt','text/plain')],403);
    $member->action('reply',$reply+['body'=>'A note without files is still welcome.','attachment_count'=>'0']);
    check($usage()===$submitted,'blocking attachments still permits plain replies without charging bytes');
}

function sqlTestDownloads(TestClient $owner,TestClient $reader,TestClient $guest): void {
    $collection=add('collections',['name'=>'Public files','access'=>'public']);
    $id=add('downloads',['collection'=>$collection,'title'=>'Sky chart','author'=>1,'description'=>'Printable map',
        'created'=>time(),'updated'=>time(),'version'=>'1']);
    $bytes="Fixture\0\xff\n".random_bytes(128);
    $stream=fopen('php://temp','w+b');
    fwrite($stream,$bytes);
    rewind($stream);
    try {
        $file=putObject('download',$id,'chart.bin',$stream,strlen($bytes),hash('sha256',$bytes));
    } finally {fclose($stream);}
    check($reader->request('?p=file&id='.$file)===$bytes,'binary attachment round trip');
    check(str_contains($reader->request('?p=home&period=7'),'Sky chart'),'weekly top downloads include new download');
    $page='?p=downloads&id='.$id;
    $reader->request($page);
    $reader->action('download-follow',['id'=>$id]);
    $reader->action('download-follow',['id'=>$id]);
    check(value('SELECT COUNT(*) FROM download_follows WHERE download=?',[$id])===1,'duplicate follow keeps one subscription');
    require_once __DIR__.'/DownloadFollows.php';
    recordDownloadEdit($id,true,false,false);
    check(str_contains($reader->request('?p=following-downloads&filter=updated'),'Sky chart'),'followed version is marked updated');
    sqlTestHead($reader,$page);
    check(value('SELECT seen FROM download_follows WHERE download=?',[$id])===0,'HEAD preserves unread download revisions');
    $reader->request($page);
    check(value('SELECT seen FROM download_follows WHERE download=?',[$id])===1,'GET marks the followed revision seen');
    $reader->action('feedback-download',['id'=>$id,'body'=>'A useful printable map for an evening walk','rating'=>4]);
    $entry=value('SELECT id FROM feedback WHERE download=?',[$id]);
    check(!str_contains($guest->request($page),'evening walk'),'unapproved review stays private');
    $owner->action('feedback-moderate',['id'=>$entry,'decision'=>'approve','revision'=>1]);
    check(str_contains($guest->request($page),'4.0 out of 5 based on 1 rating'),'approved review contributes to rating');
}

function sqlTestOrders(TestClient $owner,TestClient $reader,TestClient $guest): void {
    $owner->request('?p=commerce-admin');
    $guest->request('?p=shop',null,404);
    $reader->action('commerce-settings',['access'=>'public'],403);
    $owner->action('commerce-settings',['access'=>'public']);
    $product=['name'=>'Member handbook','category'=>'Books','description'=>'Printed guide','days'=>0,
        'currency'=>'USD','price'=>'12.34','access'=>'public','stock'=>4,'reviewed'=>'on'];
    $owner->action('commerce-save',$product);
    $id=(int)value('SELECT id FROM shop_products WHERE name=?',[$product['name']]);
    check($id>0 && str_contains($guest->request('?p=product&id='.$id),'Member handbook'),'public product');
    $item=['id'=>$id,'quantity'=>1,'revision'=>1];
    $guest->action('commerce-add',$item,403);
    $reader->action('commerce-add',$item);
    $reader->action('commerce-add',$item);
    $checkout=['manual'=>'on','total'=>'1'];
    $cart=$reader->request('?p=cart');
    check(preg_match('/name="revision" value="([a-f0-9]{64})"/',$cart,$token)===1,'cart revision');
    $reader->action('commerce-checkout',$checkout+['revision'=>$token[1]]);
    $order=one('SELECT id,state,total FROM shop_orders');
    check($order && $order['total']===2468 && $order['state']==='submitted','catalog prices determine manual total');
    check(value('SELECT stock FROM shop_products WHERE id=?',[$id])===2,'manual order reserves inventory');
    $move=['id'=>$order['id'],'previous'=>'submitted','state'=>'confirmed'];
    $reader->action('commerce-order',$move,403);
    $owner->action('commerce-order',$move);
    $owner->action('commerce-order',$move,409);
    $owner->action('commerce-order',['id'=>$order['id'],'previous'=>'confirmed','state'=>'completed','fulfilled'=>'on']);
    $reader->request('?p=orders&id='.$order['id']);
    check(value('SELECT state FROM shop_orders WHERE id=?',[$order['id']])==='completed','manual order completed');
    check(!value('SELECT COUNT(*) FROM billing_subscriptions'),'no recurring agreements');
}

function sqlTestSpamRefusal(TestClient $owner,TestClient $guest): void {
    $owner->action('guard',['activation'=>'direct','spam'=>'on','first_links'=>2,
        'blocked_domains'=>'mail.example.test','blocked_links'=>'promotions.example.test']);
    // Seed a full log and a late-arriving expired event. Both retention
    // conditions must run even though the request itself ends in HTTP 422.
    $batch=implode(',',array_fill(0,100,"(?,'Registration','Recent fixture')"));
    $times=array_fill(0,100,time());
    for ($i=0;$i<20;$i++) query("INSERT INTO guard_events(created,area,reason) VALUES $batch",$times);
    add('guard_events',['created'=>time()-31*86400,'area'=>'Registration','reason'=>'Expired fixture']);
    $guest->request('?p=register');
    $address='blocked@sub.mail.example.test';
    $guest->action('register',['name'=>'Rejected application','email'=>$address,'password'=>bin2hex(random_bytes(18))],422);
    check(!value('SELECT 1 FROM users WHERE email=?',[$address])
        && !value('SELECT 1 FROM registration_requests WHERE email=?',[$address]),'blocked signup creates no user or pending request');
    check(one('SELECT area,reason FROM guard_events ORDER BY id DESC LIMIT 1')===
        ['area'=>'Registration','reason'=>'Blocked email domain'],'registration refusal persists without rejected address');
    check(value('SELECT COUNT(*) FROM guard_events')===1999
        && !value("SELECT 1 FROM guard_events WHERE reason='Expired fixture'"),'refusal cleanup keeps only recent events within the size cap');
    check(str_contains($owner->request('?p=guard'),'Blocked email domain'),'administrator sees retained refusal reason');
}

function sqlTestForum(string $base,#[SensitiveParameter] string $password): void {
    $guest=new TestClient($base,false);
    $owner=new TestClient($base,false);
    $reader=new TestClient($base,false);
    $home=$guest->request();
    check(str_contains($home,'Server test') && !str_contains($home,'Snowman'),'private import excluded from home');
    $guest->request('?p=register',null,403);
    $guest->request('?p=admin',null,403);
    $owner->request('?p=login');
    $owner->action('login',['email'=>'owner@example.test','password'=>$password]);
    $owner->request('?p=admin');
    $owner->action('settings',['title'=>'Closed','intro'=>'Not allowed'],403);
    $owner->unlockAdmin($password);
    foreach (['general','admin-forums','admin-members','group-limits','admin-downloads','commerce-orders','admin-audit','permission-analyzer','promotions'] as $route) {
        $owner->request('?p='.$route);
        $guest->request('?p='.$route,null,403);
    }
    $owner->action('settings',['title'=>'Server test','intro'=>'Start a discussion','open'=>'on']);
    $owner->action('board',['name'=>'Lobby','kind'=>'discussions','icon'=>'chat','access'=>'public']);
    $board=(int)value("SELECT id FROM boards WHERE name='Lobby'");
    check($board>0 && str_contains($guest->request('?p=board&id='.$board),'Lobby'),'public board');
    sqlTestSpamRefusal($owner,$guest);
    $reader->request('?p=register');
    $credentials=['email'=>'new-reader@example.test','password'=>bin2hex(random_bytes(18))];
    $reader->action('register',['name'=>'New reader']+$credentials);
    $reader->request('?p=settings');
    $reader->action('logout');
    $reader->request('?p=settings',null,403);
    $reader->request('?p=login');
    $reader->action('login',$credentials);
    $reader->request('?p=settings');
    $reader->request('?p=admin',null,403);
    $reader->action('admin-unlock',['password'=>$password],403);
    $reader->action('identity-signature',['profile_revision'=>0,'signature'=>'Draft']);
    $reader->action('identity-signature',['profile_revision'=>1,'signature'=>'Clear skies','signature_visible'=>'on']);
    $reader->action('identity-signature',['profile_revision'=>1,'signature'=>'Stale update'],409);
    $reader->action('create',['board'=>$board,'title'=>'Filtered topic','body'=>'https://promotions.example.test/private'],422);
    check(!value('SELECT 1 FROM topics WHERE board=?',[$board])
        && one('SELECT area,reason FROM guard_events ORDER BY id DESC LIMIT 1')===['area'=>'Posts','reason'=>'Blocked destination'],
        'blocked topic persists its reason without saving the post');
    $reader->action('create',['board'=>$board,'title'=>'Astronomy 🌙','body'=>'Orbit <em>sun</em>','tags'=>'space',
        'poll_question'=>'What should we observe?','poll_choices'=>"Moon\nPlanets"]);
    $topic=(int)value('SELECT id FROM topics WHERE board=?',[$board]);
    $url='?p=topic&id='.$topic;
    $first=(int)value('SELECT id FROM posts WHERE topic=?',[$topic]);
    $uid=(int)value('SELECT author FROM posts WHERE id=?',[$first]);
    $reader->request('?p=permission-analyzer&id='.$uid,null,403);
    $reader->request('?p=promotions',null,403);
    $owner->request('?p=permission-analyzer&id='.$uid.'&board='.$board);
    $suggestions=json_decode($reader->action('similar-topics',['board'=>$board,'title'=>'Astronomy','tags'=>'space'],200),true,8,JSON_THROW_ON_ERROR);
    check((int)($suggestions['topics'][0]['id']??0)===$topic,'same-board discussion suggestion');
    query('UPDATE users SET seen=1 WHERE id=?',[$uid]);
    $views=static fn()=>value('SELECT views FROM topics WHERE id=?',[$topic]);
    $read=static fn()=>value('SELECT last_post FROM reads WHERE topic=? AND user=?',[$topic,$uid]);
    $seen=static fn()=>value('SELECT seen FROM users WHERE id=?',[$uid]);
    $before=$views();
    sqlTestHead($guest,$url);
    sqlTestHead($reader,$url);
    check($views()===$before && !$read() && $seen()===1,'HEAD leaves topic views, read state and member activity untouched');
    check(str_contains($reader->request($url),'&lt;em&gt;sun&lt;/em&gt;'),'escaped post');
    check($views()===$before+1 && $read()===$first && $seen()>1,'GET records one topic view, first read and member activity');
    check(str_contains($owner->request($url),'Clear skies'),'published signature survives a stale edit');
    $schedule=['id'=>$topic,'lock_mode'=>'after','lock_amount'=>'3','lock_unit'=>'hour'];
    $reader->action('topic-lock-schedule',$schedule,403);
    $start=time();
    $owner->action('topic-lock-schedule',$schedule);
    $at=value('SELECT lock_at FROM topics WHERE id=?',[$topic]);
    check($at>=$start+10800 && $at<=time()+10800 && str_contains($reader->request($url),'value="reply"'),
        'future topic expiry accepted without closing replies early');
    query('UPDATE topics SET lock_at=? WHERE id=?',[time(),$topic]);
    $reader->action('reply',['id'=>$topic,'body'=>'Late reply'],403);
    check(!str_contains($reader->request($url),'value="reply"') && value('SELECT COUNT(*) FROM posts WHERE topic=?',[$topic])===1,
        'expired topic closes replies and rejects stale forms');
    $owner->action('topic-lock-schedule',['id'=>$topic,'lock_mode'=>'default']);
    check(value('SELECT lock_at FROM topics WHERE id=?',[$topic])===0 && str_contains($reader->request($url),'value="reply"'),
        'clearing a topic expiry restores the site policy');
    $ballot=['id'=>$topic,'choices[0]'=>'0'];
    $owner->action('poll-vote',$ballot);
    $reader->action('poll-vote',$ballot);
    $reader->action('poll-vote',$ballot,409);
    check(value('SELECT votes FROM poll_counts WHERE topic=? AND choice=0',[$topic])===2,'one vote per member');
    $owner->action('reply',['id'=>$topic,'body'=>'A unique stargazing marker']);
    sqlTestHead($reader,$url);
    check($read()===$first,'HEAD does not advance an existing read cursor');
    check(str_contains($reader->request($url),'unique stargazing marker'),'posted reply');
    $search='?p=search&q=stargazing';
    check(str_contains($guest->request($search),'Astronomy 🌙'),'guest search indexes visible reply');
    $post=(int)value('SELECT max(id) FROM posts WHERE topic=?',[$topic]);
    check($read()===$post,'GET advances to the newly visible reply');
    sqlTestReactions($owner,$reader,$guest,$url,$first,$post);
    $reader->action('report',['id'=>$post,'reason'=>'Synthetic review']);
    check(str_contains($owner->request('?p=reports'),'Synthetic review'),'moderation report');
    $owner->action('resolve',['id'=>$post]);
    $owner->action('moderate',['id'=>$post]);
    check(str_contains($owner->request($url),'A unique stargazing marker'),'administrator can open a topic containing a hidden reply with a resolved report');
    check(!str_contains($reader->request($url),'A unique stargazing marker'),'a hidden reply stays hidden from the reporting member');
    check(!str_contains($guest->request($search),'Astronomy 🌙'),'hidden replies excluded from search');
    check(!str_contains($guest->request($url),'&lt;Helpful&gt;'),'hidden reply badges stay hidden from guests');
    $owner->action('moderate',['id'=>$post]);
    $reader->action('reply',['id'=>$topic,'body'=>'My telescope is ready for tonight.']);
    check(str_contains($guest->request($url),'My telescope is ready'),'guest can read new member reply');
    check(str_contains($reader->request('?p=search&q=telescope'),'Astronomy 🌙'),'member can search replies');
    $reader->request('?p=achievements');
    $owner->request('?p=leaderboard&filter=7');
    $reader->action('send',['recipient'=>1,'title'=>'A direct message','body'=>'Personal message marker']);
    $thread=(int)value("SELECT id FROM threads WHERE title='A direct message'");
    $inboxSeen=static fn()=>value('SELECT seen FROM participants WHERE thread=? AND user=1',[$thread]);
    sqlTestHead($guest,'?p=inbox&id='.$thread,403);
    sqlTestHead($owner,'?p=inbox&id='.$thread);
    check($inboxSeen()===0,'HEAD leaves the private conversation unread');
    check(str_contains($owner->request('?p=inbox&id='.$thread),'Personal message marker'),'private message');
    check($inboxSeen()===1,'GET marks the last conversation page read');
    $guest->request('?p=inbox&id='.$thread,null,403);
    foreach (['languages','blocks','site-controls','site-cache','posting-controls','post-images','moderation','warnings',
        'statuses','status-review','privacy','privacy-admin','security-review','polls','commerce-donations','commerce-plans',
        'commerce-subscriptions','commerce-history','commerce-products','achievement-admin','leaderboard','feedback-review',
        'clubs','courses','course-admin','blogs','blog-review','blog-settings','gallery','gallery-review','pages',
        'page-editor','menus','activity','saved','following','members','inbox','alerts','downloads','migration','imports',
        'rss-import','group-access','following-downloads','email','events','event-edit','guard','storage','appearance'] as $route) {
        $owner->request('?p='.$route);
    }
    sqlTestDownloads($owner,$reader,$guest);
    sqlTestOrders($owner,$reader,$guest);
    sqlTestAttachments($owner,$guest,$board);
    sqlTestWriters($owner,$guest);
    sqlTestSocialStorage();
    require_once __DIR__.'/ChatHttpTests.php';
    chatHttpTests($owner,$guest);
    sqlTestPromotion($owner,$guest,$board);
    // Give this independent workflow its own write window in the disposable site.
    query('DELETE FROM limits WHERE bucket=?',[hash('sha256','write:1')]);
    sqlTestTopicFields($owner,$guest,$board);
    $owner->action('admin-lock');
    $owner->request('?p=settings');
    check(str_contains($owner->request('?p=admin'),'admin-unlock'),'admin area locked independently');
}

// Keep the application opt-in. Install, try, disable and uninstall a real
// package through the administrator UI on each supported database.
function sqlTestTopicFields(TestClient $owner,TestClient $guest,int $board): void {
    $change=static function(string $op) use($owner) {
        $html=$owner->request('?p=addons');
        preg_match_all('~<form\b[^>]*>.*?</form>~s',$html,$forms);
        foreach($forms[0] as $form) {
            if (!str_contains($form,'name="action" value="addon-'.$op.'"') ||
                !str_contains($form,'name="addon" value="support-details"')) continue;
            check((bool)preg_match('/name="revision" value="([a-f0-9]+)"/',$form,$m),'current package revision');
            $owner->action('addon-'.$op,['revision'=>$m[1],'addon'=>'support-details','confirm'=>'support-details']);
            return;
        }
        throw new RuntimeException('Missing package action '.$op);
    };
    $change('install');
    $change('enable');
    $payload=static function(string $html,string $value) {
        check((bool)preg_match('/name="addon_fields_revision" value="([a-f0-9]+)"/',$html,$m),'topic field revision');
        return ['addon_fields_revision'=>$m[1],'addon_fields[support-details][platform]'=>'windows',
            'addon_fields[support-details][version]'=>$value];
    };
    $title='Testing portable custom details';
    $base=['board'=>$board,'title'=>$title,'body'=>'This text has no platform or version.'];
    $owner->action('create',$base+$payload($owner->request('?p=new&id='.$board),'Build 8773'));
    $topic=(int)value('SELECT id FROM topics WHERE title=?',[$title]);
    $post=(int)value('SELECT id FROM posts WHERE topic=?',[$topic]);
    $url='?p=topic&id='.$topic;
    $filter='?p=search&topic_field=support-details%3A';
    check($post && str_contains($guest->request($url),'Build 8773'),'custom text on public topic');
    check(str_contains($guest->request($filter.'platform&field_value=Windows'),$title),'choice field matches');
    check(str_contains($guest->request($filter.'version&field_value=8773&q=portable'),$title),'combined text filter');
    $edit=['id'=>$post,'body'=>'Edited text.']+$payload($owner->request('?p=edit&id='.$post),'Build 8834');
    $owner->action('edit',$edit);
    $owner->action('edit',$edit,409);
    check(!str_contains($guest->request($filter.'version&field_value=8773'),$title),'old value gone');
    check(str_contains($guest->request($filter.'version&field_value=8834'),$title),'new value indexed');
    $owner->action('hidden',['id'=>$topic]);
    check(!str_contains($guest->request($filter.'version&field_value=8834'),$title),'hidden topic unavailable');
    $owner->action('hidden',['id'=>$topic]);
    $change('disable');
    $guest->request($filter.'version&field_value=8834',null,422);
    check(!str_contains($guest->request($url),'Build 8834'),'disabled package hidden');
    $change('uninstall');
    check(!value("SELECT 1 FROM settings WHERE name LIKE 'at:support-details:%'"),'removal clears fields');
}


function sqlTestPromotion(TestClient $owner,TestClient $guest,int $board): void {
    $uid=add('users',['name'=>'Promotion reader','joined'=>time()-864000,'reputation'=>7000,
        'password'=>passwordFor(bin2hex(random_bytes(18)))]);
    $team=add('teams',['name'=>'Long service']);
    $access=static fn()=>value('SELECT 1 FROM membership WHERE user=? AND team=?',[$uid,$team]);
    $owner->action('promotion-preview',['team'=>$team,'days'=>1,'posts'=>0,'reputation'=>7000,'reverse'=>1]);
    $page=$owner->request('?p=promotions&review=1');
    check(!$access() && preg_match('/name="token" value="([a-f0-9]{48})"/',$page,$m),'group preview without membership changes');
    $owner->action('promotion-enable',['id'=>$team,'confirm'=>1,'token'=>$m[1]]);
    $rules=json_decode(setting('promotion_rules'),true,8,JSON_THROW_ON_ERROR);
    $data=['id'=>$team,'revision'=>$rules[$team]['revision']];
    $guest->request();
    $guest->action('promotion-run',$data,403);
    check(!$access(),'a guest cannot trigger a rule');
    $owner->action('promotion-run',$data);
    check($access() && value('SELECT version FROM users WHERE id=?',[$uid])===2,'secondary membership grant and session revocation');
    $owner->request('?p=permission-analyzer&id='.$uid.'&board='.$board);
    query('UPDATE users SET reputation=0 WHERE id=?',[$uid]);
    $owner->action('promotion-run',$data);
    check(!$access(),'automatic membership removed after eligibility change');
    $owner->action('promotion-pause',$data);
}

function sqlTestSocialStorage(): void {
    require_once __DIR__.'/SocialLogin.php';
    SocialLogin::install();
    SocialLogin::install();
    check(setting('social_schema')==='1' && setting('social_providers')==='','optional sign-in setup is repeatable and leaves providers off');
    $uid=(int)value("SELECT id FROM users WHERE name='Journalist'");
    $pending=['name'=>'Pending identity','email'=>'pending-identity@example.test','password'=>passwordFor(bin2hex(random_bytes(25))),
        'method'=>'review','digest'=>bin2hex(random_bytes(32)),'created'=>time(),'expires'=>time()+500];
    $key=bin2hex(random_bytes(32));
    $insert=static function(int $request) use ($key) {
        query('INSERT INTO social_accounts(identity_key,provider,owner_id,request_id,linked_at) VALUES(?,?,?,?,?)',
            [$key,'github',null,$request,time()]);
    };
    $id=add('registration_requests',$pending);
    $insert($id);
    query('DELETE FROM registration_requests WHERE id=?',[$id]);
    check(!value('SELECT 1 FROM social_accounts WHERE identity_key=?',[$key]),'rejected registrations release the provider identity');
    $id=add('registration_requests',$pending);
    $insert($id);
    atomic(static function()use($id,$uid){
        SocialLogin::activate($id,$uid);
        query('DELETE FROM registration_requests WHERE id=?',[$id]);
    });
    check((int)value('SELECT owner_id FROM social_accounts WHERE identity_key=? AND request_id IS NULL',[$key])===$uid,'activation moves the identity before request cleanup');
    SocialLogin::forget($uid);
    check(!value('SELECT 1 FROM social_accounts WHERE identity_key=?',[$key]),'erasure detaches provider access');
}

// Use the original single query as a reference for the per-board MySQL plan.
function sqlTestLatestActivity(): void {
    global $boards,$scope;
    require_once __DIR__.'/Pages.php';
    require_once __DIR__.'/NotificationMail.php';
    $prior=[$boards??[],$scope??'0'];
    try {
        atomic(static function() {
            global $boards,$scope;
            $a=add('boards',['name'=>'First board','access'=>'public']);
            $b=add('boards',['name'=>'Second board','access'=>'public']);
            $category=add('boards',['name'=>'Restricted','access'=>'members','kind'=>'category']);
            $private=add('boards',['name'=>'Private child','access'=>'public','parent'=>$category]);
            $boards=array_intersect_key(accessible(null),array_flip([$a,$b,$category,$private]));
            check(count($boards)===2 && isset($boards[$a],$boards[$b]),'activity scope excludes private ancestors');
            $scope=implode(',',array_keys($boards));
            $topic=static function(int $board,int $stamp,array $posts=[0],int $hidden=0): int {
                $id=add('topics',['board'=>$board,'title'=>'Discussion '.$stamp,'created'=>1,'updated'=>$stamp,'hidden'=>$hidden]);
                foreach ($posts as $state) add('posts',['topic'=>$id,'body'=>'Example','created'=>1,'hidden'=>$state]);
                return $id;
            };
            $compare=static function(array $expected) use ($scope): void {
                $reference=rows("SELECT t.id,t.title,t.updated,t.board FROM topics t
                    WHERE t.board IN ($scope) AND t.hidden=0
                    AND EXISTS(SELECT 1 FROM posts WHERE topic=t.id AND hidden=0)
                    ORDER BY t.updated DESC,t.id DESC LIMIT 5");
                check(array_column($reference,'id')===$expected,'latest activity fixture order');
                check(latestActivityRows()===$reference,'per-board and single-query activity agree');
            };
            $topic($private,500);
            $topic($b,400,[0],1);
            // Concealed rows must not consume the board's five candidate slots.
            for ($i=0;$i<6;$i++) $topic($a,300+$i,[1,2]);
            $compare([]);
            check(!latestBoardPosts([$a,$b]),'empty and hidden boards have no latest post');
            $ties=[];
            for ($i=0;$i<7;$i++) $ties[]=$topic($a,100);
            $compare(array_slice(array_reverse($ties),0,5));
            $other=$topic($b,100,[1,0]);
            $latest=$topic($a,101,[0,0,1]);
            $compare([$latest,$other,$ties[6],$ties[5],$ties[4]]);
            $perBoard=latestBoardPosts([$a,$b]);
            check(count($perBoard)===2 && $perBoard[$a]['id']==(int)value('SELECT MAX(id) FROM posts WHERE topic=? AND hidden=0',[$latest])
                && $perBoard[$b]['id']==(int)value('SELECT MAX(id) FROM posts WHERE topic=? AND hidden=0',[$other])
                && $perBoard[$a]===latestBoardPosts([$a])[$a],
                'board activity respects visibility and breaks post timestamp ties by ID');

            // Exercise nullable author comparisons on every SQL backend. A
            // guest reply is eligible for a digest, a member's own reply is not.
            $reader=add('users',['name'=>'Digest reader','joined'=>1]);
            $reply=$perBoard[$a]['id'];
            add('follows',['topic'=>$latest,'user'=>$reader]);
            add('alerts',['post'=>$reply,'user'=>$reader]);
            $r=['id'=>$reader,'user'=>$reader,'role'=>'member','topics'=>1,'boards'=>0,'post_cursor'=>$reply-1];
            check(notificationForumActivity($r,$reply),'guest reply on a followed topic');
            query('UPDATE posts SET author=? WHERE id=?',[$reader,$reply]);
            check(!notificationForumActivity($r,$reply),'skip own reply in digest');
        },true);
    } finally {
        [$boards,$scope]=$prior;
    }
}

function sqlTestRun(bool $sqlite): void {
    global $db,$checks;
    umask(0077);
    foreach (getenv() as $key=>$v) {
        if (str_starts_with($key,'CX_') && !str_starts_with($key,'CX_DB_') && $key!=='CX_DATA') putenv($key);
    }
    if ($sqlite || !getenv('CX_DB_DRIVER')) putenv('CX_DB_DRIVER=sqlite');
    $driver=getenv('CX_DB_DRIVER');
    if ($driver!=='sqlite') {
        ensure(in_array($driver,['mysql','mariadb','pgsql'],true),'Choose mysql, mariadb or pgsql.');
        ensure(in_array(getenv('CX_DB_HOST'),['localhost','127.0.0.1','::1'],true),'Set CX_DB_HOST to a loopback test server.');
        ensure(preg_match('/^cx_[a-zA-Z0-9_]{1,52}$/D',(string)getenv('CX_DB_NAME')),'Use an empty test database named cx_ followed by a suffix.');
    }
    $temp=realpath(sys_get_temp_dir());
    $dir=getenv('CX_DATA')?:$temp.DIRECTORY_SEPARATOR.'cx-sql-'.bin2hex(random_bytes(12));
    ensure($temp && realpath(dirname($dir))===$temp && !file_exists($dir) && !is_link($dir) && mkdir($dir,0700),
        'Unset CX_DATA or choose a new directory directly inside the system temporary directory.');
    try {
        putenv('CX_DATA='.$dir);
        putenv('CX_CAPTCHA_MODE=off');
        $password=bin2hex(random_bytes(18));
        putenv('CX_PASSWORD='.$password);
        child(['install','owner@example.test','Admin','Server test']);
        putenv('CX_PASSWORD');
        $db=connect();
        $pdoDriver=$db->getAttribute(PDO::ATTR_DRIVER_NAME);
        check($pdoDriver===($driver==='mariadb'?'mysql':$driver) && DatabaseConfig::driver()===$driver,'requested backend is active');
        check(password_verify($password,value("SELECT password FROM users WHERE role='admin'")),'CLI administrator password');
        child(['check']);
        sqlTestImport($dir);
        sqlTestTopicExpiry($password);
        if ($pdoDriver==='mysql') {
            sqlTestReceiptRetry($password);
            require_once __DIR__.'/MysqlWritesTests.php';
            mysqlWritesTests();
        } elseif ($pdoDriver==='pgsql') {
            require_once __DIR__.'/PgWritesTests.php';
            pgWritesTests();
        }
        sqlTestPasswordBridge();
        sqlTestActivation($dir);
        withServer($dir,static fn(string $base)=>sqlTestForum($base,$password));
        sqlTestLatestActivity();
        verifyDatabase();
        child(['check']);
        echo "PASS $driver, $checks checks for installation, import, permissions, HTTP and manual orders.\n";
    } finally {
        $db=null;
        clearTestDir($dir);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    try {
        sqlTestRun(($argv[1]??'')==='--sqlite');
    } catch (Throwable $e) {
        $message=$e instanceof Problem || get_class($e)===RuntimeException::class?$e->getMessage():'Check the test database and PHP configuration.';
        fwrite(STDERR,'FAIL '.basename($e->getFile()).':'.$e->getLine().' '.$message."\n");
        exit(1);
    }
}
