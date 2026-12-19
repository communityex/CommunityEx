<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function blogImportFixture(string $site,string $version): int {
    $prefix=$version==='4'?'demo_':'';
    $sql=<<<SQL
        INSERT INTO {$prefix}core_applications (app_directory,app_version) VALUES ('blog','$version.1');
        INSERT INTO {$prefix}blog_comments (comment_id,entry_id,comment_author_id,comment_date,comment_approved,comment_text,ip_address)
            VALUES (4,5,90,200,1,'First imported response','discard this field'),(5,5,90,201,0,'Unapproved comment',''),
                (6,73,0,202,1,'Orphan test',''),(7,5,1,203,1,'Unmapped response','');
        INSERT INTO {$prefix}blog_entries (entry_id,blog_id,entry_name,entry,entry_date,entry_status,entry_author_id,entry_is_anon)
            VALUES (5,10,'An imported journal','<p>Archive text</p><script>discard script</script>',100,'published',90,0),
                (6,10,'Draft heading','Draft source',150,'draft',90,0),
                (7,10,'Anonymous journal','Anonymous text',170,'published',90,1),
                (8,11,'Hidden parent','Restricted text',170,'published',90,0),
                (9,10,'From the future','Future text',4102444800,'published',90,0);
        INSERT INTO {$prefix}blog_blogs (blog_id,blog_name,blog_description,blog_disabled)
            VALUES (10,'Imported category','Old journal',0),(11,'Disabled collection','Hidden',1);
        SQL;
    $dump=$site.'/blogs'.$version.($prefix?'.sql.gz':'.sql');
    file_put_contents($dump,$prefix?gzencode($sql):$sql);
    add('legacy',['kind'=>'members','source_id'=>'90','local_id'=>2,'original'=>'{}']);
    $args=[$version,$dump,$prefix];
    $preview=blogImportCommand($args);
    check($preview['entries']===2 && $preview['comments']===2 && $preview['categories']===1 && $preview['unmappedAuthors']===2,
        'approved entries, restricted parents and anonymous accounts projected correctly');
    check(!value('SELECT count(*) FROM blog_entries') && !setting('blog_import_digest') && value('SELECT count(*) FROM blog_categories')===1,
        'preview does not commit the staging categories or import marker');
    rejects(fn()=>blogImportCommand([$version==='4'?'5':'4',$dump,$prefix]),'version mismatch');
    rejects(fn()=>blogImportCommand([$version,$dump,'wrong_']),'No eligible');
    rejects(fn()=>blogImportCommand([$version,$dump,'#']),'prefix');
    $bad=$site.'/truncated.sql.gz';
    file_put_contents($bad,substr(gzencode($sql),0,-4));
    rejects(fn()=>blogImportCommand([$version,$bad,$prefix,'--apply']),'Incomplete gzip');
    $bad=$site.'/duplicate.sql';
    file_put_contents($bad,$sql.$sql);
    rejects(fn()=>blogImportCommand([$version,$bad,$prefix,'--apply']),'Duplicate blog');
    check(!value('SELECT count(*) FROM blog_entries'),'invalid apply leaves no records');
    $report=blogImportCommand([...$args,'--apply']);
    check($report['entries']===2 && $report['status']==='imported privately','private apply');
    rejects(fn()=>blogImportCommand([...$args,'--apply']),'already imported');
    $row=one('SELECT e.*,c.access,c.locked FROM blog_entries e JOIN blog_categories c ON c.id=e.category WHERE e.source_id=5');
    check($row['body']==='Archive text' && $row['access']==='admin' && $row['locked']===1 && $row['author']===2
        && $row['state']==='staged' && !$row['comments_open'],'private category, cleaned text and mapped member');
    check(!value('SELECT author FROM blog_entries WHERE source_id=7') && !value('SELECT author FROM blog_comments WHERE source_id=7'),
        'anonymous entries and unmapped source numbers never take local identities');
    check(!value("SELECT count(*) FROM blog_comments WHERE state<>'staged'") &&
        !str_contains(json_encode(rows('SELECT * FROM blog_comments')),'discard this field'),'only selected fields enter private staging');
    return $row['id'];
}

function blogTests(string $dir): void {
    global $db;
    require_once __DIR__.'/BlogImport.php';
    $previous=$db??null;
    $site=$dir.'/blog-qa';
    $old=[];
    foreach (['CX_DATA','CX_HTTPS','CX_LOCAL_ONLY','CX_CAPTCHA_MODE','CX_CHALLENGE_LOGIN'] as $key) {
        $old[$key]=getenv($key);
        putenv($key);
    }
    try {
        ensure(mkdir($site.'/private',0700,true),'Cannot create blog fixtures.');
        putenv('CX_DATA='.$site.'/private');
        putenv('CX_LOCAL_ONLY=1');
        putenv('CX_CAPTCHA_MODE=off');
        $password=bin2hex(random_bytes(20));
        $hash=passwordFor($password);
        foreach (['4','5'] as $version) {
            $db=connect(true,$version==='4'?$site.'/v4.sqlite':null);
            foreach (['Owner'=>'admin','Writer'=>'member','Reader'=>'member','Editor'=>'moderator'] as $name=>$role)
                add('users',['name'=>$name,'role'=>$role,'joined'=>time(),'email'=>strtolower($name).'@example.test','password'=>$hash]);
            $imported=blogImportFixture($site,$version);
            verifyDatabase();
        }
        withServer($site,static function(string $base) use ($password,$imported) {
            $login=static function(string $name) use ($base,$password): TestClient {
                $user=new TestClient($base);
                $user->request('?p=login');
                $user->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $user->request('?p=settings');
                return $user;
            };
            $admin=$login('owner');
            $writer=$login('writer');
            $member=$login('reader');
            $mod=$login('editor');
            $guest=new TestClient($base);
            $guest->request('?p=login');
            $settings=['access'=>'public','writers'=>'members','review'=>'on','comments'=>'review'];
            $entry=['title'=>'First <entry>','body'=>'**A journal** and <em>text</em>','category'=>1,'intent'=>'submit','comments_open'=>'on'];
            $review=static function(TestClient $user,int $id,string $kind,string $state,int $revision=1,int $status=303): void {
                $user->action('blog-moderate',compact('id','kind','state','revision'),$status);
            };
            $member->request('?p=blogs',null,404);
            $guest->request('?p=blogs',null,404);
            check(str_contains($admin->request('?p=blogs'),'Blogs are disabled'),'administrator can preview disabled blogs');
            $writer->action('blog-save',$entry,404);
            $mod->action('blog-settings',$settings,403);
            $admin->request('',['action'=>'blog-settings','csrf'=>$writer->csrf]+$settings,403);
            $admin->action('blog-settings',['writers'=>'guests']+$settings,422);
            $admin->action('blog-settings',$settings);
            check(str_contains($admin->request('?p=blog-settings'),'Imported category'),'administrator can configure imported category');
            $member->request('?p=blog-settings',null,403);
            $member->request('?p=blog-review',null,403);
            $mod->request('?p=blog-review&filter=staged',null,404);
            $reader='?p=blog&id='.$imported;
            foreach ([$guest,$member,$writer,$mod] as $user) {
                $user->request($reader,null,404);
                check(!str_contains($user->request('?p=blogs&q=journal'),'An imported journal'),'private imports excluded from search');
            }
            $category=['id'=>2,'name'=>'Archived notes','access'=>'public','revision'=>1,'locked'=>'on'];
            $admin->action('blog-category',$category,422);
            $admin->action('blog-category',['reviewed'=>'on']+$category);
            $writer->request($reader,null,404);
            check(!str_contains($writer->request('?p=blogs&filter=mine'),'An imported journal'),'mapped author cannot see staged import');
            check(str_contains($admin->request('?p=blog-review&filter=staged'),'An imported journal'),'staged queue');
            $review($admin,1,'comment','published',1,422);
            $review($admin,$imported,'entry','published');
            check(!str_contains($guest->request($reader),'First imported response'),'imported responses require separate approval');
            $review($admin,1,'comment','published');
            check(str_contains($guest->request($reader),'First imported response'),'approved imported comment visible');
            $writer->action('blog-comment',['id'=>$imported,'body'=>'Closed'],403);
            $writer->action('blog-save',['category'=>2]+$entry,403);
            $admin->action('blog-category',['name'=>'Team journal','access'=>'staff']);
            $writer->action('blog-save',['category'=>3]+$entry,422);
            $guest->request('?p=blogs&category=3',null,404);
            $mod->action('blog-save',['category'=>3,'title'=>'Team-only report']+$entry);
            $team=(int)value('SELECT max(id) FROM blog_entries');
            $mod->action('blog-introduction',['id'=>$team,'revision'=>1,'previous'=>0]);
            $guest->request('?p=blogs&id=4',null,404);
            $guest->request('?p=blogs&id=3',null,404);
            check(!str_contains($guest->request('?p=blogs&filter=writers'),'Team-only report')
                && str_contains($mod->request('?p=blogs&filter=writers'),'Team-only report'),'writers index follows category visibility');
            $writer->request('?p=blog&id='.$team,null,404);
            check(!str_contains($guest->request('?p=blogs'),'Team-only report'),'staff category hidden');
            check(str_contains($writer->request('?p=blog-editor'),'data-tool="bold"'),'rich entry editor');
            configure('blocked_links','ignored.example.test');
            $writer->action('blog-save',['body'=>'https://ignored.example.test/note']+$entry,422);
            $writer->action('blog-save',['intent'=>'draft']+$entry);
            $id=(int)value('SELECT max(id) FROM blog_entries');
            $page='?p=blog&id='.$id;
            $edit='?p=blog-editor&id='.$id;
            $writer->request($edit);
            $writer->action('blog-introduction',['id'=>$id,'revision'=>1,'previous'=>0],403);
            $writer->action('blog-introduction',['id'=>$imported,'revision'=>2,'previous'=>0],403);
            check(str_contains($writer->request('?p=blogs&filter=mine'),'First &lt;entry&gt;'),'author has private draft');
            foreach ([$guest,$member,$mod,$admin] as $user) $user->request($page,null,404);
            $writer->action('blog-save',['id'=>$id,'revision'=>1]+$entry);
            $writer->action('blog-save',['id'=>$id,'revision'=>1]+$entry,409);
            $writer->action('blog-save',$entry,422);
            $member->request($page,null,404);
            $review($writer,$id,'entry','published',2,403);
            $writer->action('blog-introduction',['id'=>$id,'revision'=>2,'previous'=>0],403);
            check(str_contains($mod->request('?p=blog-review'),'First &lt;entry&gt;'),'moderator can see pending entry');
            $review($mod,$id,'entry','published',2);
            $member->request($edit,null,403);
            $member->action('blog-save',['id'=>$id,'revision'=>3]+$entry,403);
            $html=$guest->request($page);
            check(str_contains($html,'<strong>A journal</strong>') && str_contains($html,'&lt;em&gt;text&lt;/em&gt;'),'entry uses safe rich formatting');
            $authorBlog='?p=blogs&id=2';
            $directory='?p=blogs&filter=writers';
            $pin=['id'=>$id,'revision'=>3,'previous'=>0];
            check(str_contains($html,'Blog by Writer') && !str_contains($html,'Use as my blog introduction')
                && str_contains($writer->request($page),'Use as my blog introduction'),'only authors receive the introduction control');
            $guest->action('blog-introduction',$pin,403);
            $member->action('blog-introduction',$pin,403);
            $admin->action('blog-introduction',$pin,403);
            $writer->action('blog-introduction',['revision'=>2]+$pin,409);
            $writer->request('',['action'=>'blog-introduction','csrf'=>$member->csrf]+$pin,403);
            $writer->action('blog-introduction',$pin);
            check($writer->location===$authorBlog && str_contains($writer->request($page),'Remove introduction')
                && str_contains($writer->request('?p=blogs&filter=mine'),'View my blog'),'introduction controls and author shortcuts');
            $writer->action('blog-introduction',$pin,409);
            $intro=$guest->request($authorBlog);
            check(str_contains($intro,'<h1>First &lt;entry&gt;</h1>') && str_contains($intro,'A journal and &lt;em&gt;text&lt;/em&gt;')
                && str_contains($intro,'Read introduction') && substr_count($intro,'First &lt;entry&gt;')===1
                && !str_contains($intro,'Team-only report'),'reader gets a safe, unduplicated introduction');
            $writers=$guest->request($directory.'&q=writer');
            check(str_contains($writers,'First &lt;entry&gt;') && str_contains($writers,'2 entries')
                && !str_contains($guest->request($directory.'&q=reader'),'First &lt;entry&gt;'),'directory searches writers and counts readable entries');
            check(str_contains($guest->request($authorBlog.'&q=First'),'Read entry')
                && str_contains($guest->request($authorBlog.'&category=1'),'href="?p=blogs&amp;id=2">Clear'),'filtered results include a matching introduction and retain author');
            query('UPDATE users SET listed=0 WHERE id=2');
            $guest->request($authorBlog,null,404);
            $member->request($authorBlog,null,404);
            check(!str_contains($guest->request($directory),'First &lt;entry&gt;')
                && !str_contains($guest->request($page),'Blog by Writer'),'unlisted accounts stay out of discovery');
            query('UPDATE users SET listed=1 WHERE id=2');
            $writer->action('blog-introduction',['previous'=>$id]+$pin);
            check(!setting('blog_intro_2') && str_contains($guest->request($authorBlog),'<h1>Blog by Writer</h1>')
                && str_contains($guest->request($page),'A journal'),'removing the introduction keeps the underlying entry');
            $writer->action('blog-introduction',$pin);
            check(str_contains($guest->request('?p=blogs&q=Writer&category=1'),'First &lt;entry&gt;'),'author and category search');
            $guest->action('blog-comment',['id'=>$id,'body'=>'Guest'],403);
            $member->action('blog-comment',['id'=>$id,'body'=>'https://ignored.example.test/message'],422);
            for ($i=0;$i<PAGE;$i++) add('blog_comments',['entry'=>$id,'author'=>2,'body'=>'Test '.$i,'state'=>'published','created'=>1,'updated'=>1]);
            $body='My review comment';
            $member->action('blog-comment',compact('id','body'));
            $comment=(int)value('SELECT max(id) FROM blog_comments');
            check($member->location===$page.'&page=2#comment-'.$comment && str_contains($member->request($page.'&page=2'),$body),
                'comment goes to its own last visible page');
            check(!str_contains($guest->request($page),'rel="next"') && !str_contains($writer->request($page.'&page=2'),$body),
                'pending comments excluded from guest pagination and entry author');
            $member->request('?p=blog-editor&from=comment&id='.$comment);
            $member->action('blog-edit-comment',['id'=>$comment,'body'=>'Revised comment','revision'=>1]);
            $review($mod,$comment,'comment','published',1,409);
            $review($mod,$comment,'comment','published',2);
            check(str_contains($guest->request($page.'&page=2'),'Revised comment'),'approved comment visible');
            $review($mod,$comment,'comment','hidden',3);
            $member->action('blog-edit-comment',['id'=>$comment,'revision'=>4,'body'=>'Bypass'],403);
            $review($mod,$id,'entry','hidden',3);
            check(!str_contains($guest->request($authorBlog),'First &lt;entry&gt;')
                && !str_contains($guest->request($directory),'A journal'),'hiding an entry also removes its introduction');
            $guest->request($page,null,404);
            $writer->request($edit,null,403);
            $review($mod,$id,'entry','published',4);
            $admin->action('blog-settings',['access'=>'members','writers'=>'staff','comments'=>'off']);
            $guest->request($directory,null,404);
            $guest->request($authorBlog,null,404);
            $writer->action('blog-introduction',['id'=>$id,'revision'=>5,'previous'=>$id],403);
            $guest->request($page,null,404);
            $writer->action('blog-save',$entry,403);
            $member->action('blog-comment',compact('id','body'),403);
            for ($i=0;$i<=PAGE;$i++) add('blog_entries',['category'=>1,'author'=>2,'title'=>'Update '.$i,'body'=>'Daily progress',
                'state'=>'published','created'=>$i,'updated'=>$i,'published'=>$i]);
            check(str_contains($member->request('?p=blogs&q=Update&category=1'),'rel="next"')
                && str_contains($member->request('?p=blogs&q=Update&category=1&page=2'),'Update 0'),'numbered directory paging');
            for ($i=0;$i<=PAGE;$i++) {
                $author=add('users',['name'=>'Blogger '.$i,'joined'=>1]);
                add('blog_entries',['category'=>1,'author'=>$author,'title'=>'Record '.$i,'body'=>'Test blog',
                    'state'=>'published','created'=>$i+1,'updated'=>$i+1,'published'=>$i+1]);
            }
            check(str_contains($member->request($directory.'&q=Blogger'),'rel="next"')
                && str_contains($member->request($directory.'&q=Blogger&page=2'),'Blogger 0'),'writer search pages by most recent publication');
            $admin->action('blog-settings',$settings);
            $key=hash('sha256','publish:2');
            query('INSERT OR REPLACE INTO limits(bucket,hits,expires) VALUES(?,15,?)',[$key,time()+60]);
            $writer->action('blog-save',['body'=>'A fresh entry blocked by the publishing rate']+$entry,429);
            check(!value("SELECT 1 FROM blog_entries WHERE body LIKE 'A fresh entry%'"),'rate-limited submission leaves no record');
        });
        verifyDatabase();
        echo "Blog authors, introductions, privacy, publication, comments, moderation, paging and offline import checks passed.\n";
    } finally {
        $db=$previous;
        foreach ($old as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-blog-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create isolated test folder.');
    try {
        blogTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
