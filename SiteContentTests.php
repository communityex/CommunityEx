<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }

function contentNav(TestClient $visitor): string {
    $html=$visitor->request();
    check((bool)preg_match('~<nav\b[^>]*aria-label="Main navigation"[^>]*>(.*?)</nav>~s',$html,$match),'main navigation rendered');
    return $match[1];
}

function contentPages(TestClient $admin,TestClient $team,TestClient $moderator,TestClient $guest): void {
    foreach ([$team,$moderator,$guest] as $actor) {
        $actor->request('?p=page-editor',null,403);
        $actor->request('?p=menus',null,403);
    }
    foreach ([$team,$moderator] as $actor) {
        $actor->action('save-page',['title'=>'Denied'],403);
        $actor->action('save-menu',['mode'=>'custom'],403);
    }
    check(value('SELECT count(*) FROM site_pages')===0 && setting('navigation')==='','editing requires administrator access');
    $create=$admin->request('?p=page-editor');
    check(str_contains($create,'name="state"') && str_contains($create,'value="draft" selected'),'new pages start as drafts');
    $admin->request('?p=page-editor&id=30',null,404);
    $admin->request('?p=menus&id=30',null,404);
    $guest->request('?p=page&slug=missing',null,404);

    $draft=['title'=>'Welcome & FAQ','state'=>'draft','access'=>'public','body'=>'Unpublished instructions'];
    $admin->action('save-page',$draft);
    check($admin->location==='?p=page-editor&id=1' && value('SELECT slug FROM site_pages')==='welcome-faq','title becomes a stable page address');
    $page='?p=page&slug=welcome-faq';
    check(str_contains($admin->request($page),'Unpublished instructions'),'owner can preview draft');
    foreach ([$guest,$moderator,$team] as $actor) {
        $actor->request($page,null,404);
        check(!str_contains($actor->request('?p=pages'),'Welcome &amp; FAQ'),'draft excluded from directory');
        check(!str_contains(contentNav($actor),'?p=pages'),'empty page directory excluded from standard navigation');
    }
    $admin->action('save-page',['slug'=>'WELCOME --- FAQ']+$draft,422);
    $admin->action('save-page',['slug'=>'###']+$draft,422);
    $admin->action('save-page',['id'=>1,'revision'=>1,'state'=>'published','body'=>'']+$draft,422);
    $admin->action('save-page',['id'=>1,'revision'=>1,'access'=>'groups','team'=>42]+$draft,422);
    check(value('SELECT count(*) FROM page_versions')===1,'invalid submissions do not create revisions');

    $fence=str_repeat(chr(96),3);
    $body="# Guide & <notes>\n**Start here**\n## Details\n$fence\n# Literal\n$fence\n### More";
    $published=['id'=>1,'revision'=>1,'state'=>'published','body'=>$body]+$draft;
    $admin->action('save-page',$published);
    $rendered=$guest->request($page);
    check(str_contains($rendered,'<h2>Guide &amp; &lt;notes&gt;</h2>') && str_contains($rendered,'<strong>Start here</strong>'),'safe page heading and emphasis');
    check(str_contains($rendered,'<h3>Details</h3>') && str_contains($rendered,'<h4>More</h4>') && !str_contains($rendered,'<h2>Literal</h2>'),'headings stop inside code blocks');
    check(str_contains($guest->request('?p=pages'),'Welcome &amp; FAQ') && str_contains(contentNav($guest),'?p=pages'),'published page discoverable');
    $admin->action('save-page',['body'=>'Conflict']+$published,409);
    check(value('SELECT body FROM site_pages WHERE id=1')===$body && value('SELECT count(*) FROM page_versions')===2,'stale save preserves current content');
    check(value('SELECT author FROM page_versions WHERE revision=2')===1,'page history tracks the editor');
    $old=$admin->request('?p=page-editor&id=1&rev=1');
    check(str_contains($old,'Unpublished instructions') && str_contains($old,'name="revision" value="2"'),'copying an old page uses its latest revision number');
    $team->request('?p=page-editor&id=1&rev=1',null,403);
    $admin->request('?p=page-editor&id=1&rev=99',null,404);

    foreach (['members'=>'Member guide','groups'=>'Group guide','admin'=>'Owner guide'] as $access=>$title) {
        $admin->action('save-page',['title'=>$title,'body'=>'Instructions for '.$title,'state'=>'published','access'=>$access,'team'=>1]);
    }
    $admin->action('save-page',['title'=>'Archive guide','state'=>'archived']+$draft);
    foreach ([$guest,$moderator,$team,$admin] as $actor) {
        $index=$actor->request('?p=pages');
        $rules=['Member'=>$actor!==$guest,'Group'=>$actor===$team || $actor===$admin,'Owner'=>$actor===$admin,'Archive'=>$actor===$admin];
        foreach ($rules as $label=>$allowed) {
            check(str_contains($index,$label.' guide')===$allowed,'directory audience for '.$label);
            $actor->request('?p=page&slug='.strtolower($label).'-guide',null,$allowed?200:404);
        }
    }
}

function contentMenus(TestClient $admin,TestClient $team,TestClient $moderator,TestClient $guest): void {
    // Check links in the header only. Account controls have their own links to some routes.
    $save=static function(string $label,string $kind,array $fields=[]) use($admin): int {
        $admin->action('save-menu',$fields+['label'=>$label,'kind'=>$kind,'enabled'=>'on','access'=>'public']);
        check($admin->location==='?p=menus','menu save redirect');
        return value('SELECT id FROM menu_items WHERE label=?',[$label]);
    };
    $admin->action('save-menu',['mode'=>'unknown'],422);
    $admin->action('save-menu',['mode'=>'custom']);
    $empty=$save('Spare links','dropdown');
    $private=$save('Group resources','dropdown',['access'=>'groups','team'=>1]);
    $save('Private directory','pages',['parent'=>$private]);
    $save('Owners','admin');
    $save('Team manual','page',['target_page'=>3]);
    $save('Archive manual','page',['target_page'=>5]);
    $guestNav=contentNav($guest);
    check(str_contains($guestNav,'?p=home') && !str_contains($guestNav,'Spare links'),'all-private or empty custom menus fall back to standard links');
    check(!str_contains($guestNav,'Private directory') && !str_contains($guestNav,'Team manual'),'group boundaries apply to dropdown and target');
    $teamNav=contentNav($team);
    check(str_contains($teamNav,'Group resources') && str_contains($teamNav,'Private directory') && str_contains($teamNav,'Team manual'),'team can see dropdown, child and restricted page');
    check(!str_contains($teamNav,'Owners') && !str_contains($teamNav,'?p=home'),'custom only when visitor has usable destinations');
    check(!str_contains(contentNav($admin),'Archive manual'),'archived pages stay out of custom navigation');

    $resources=$save('Guides & docs','dropdown',['position'=>20]);
    $pageLink=$save('Help page','page',['parent'=>$resources,'target_page'=>1,'position'=>20]);
    $save('External docs','external',['parent'=>$resources,'target'=>'https://example.test/docs?a=1&b=2','separate'=>'on','position'=>5]);
    $save('Return home','forums',['position'=>10]);
    $save('Sign-in link','login');
    $save('Join link','register');
    $save('Private inbox','inbox');
    $save('Moderation queue','reports');
    $nav=contentNav($guest);
    check(str_contains($nav,'<details') && str_contains($nav,'Guides &amp; docs'),'dropdown and escaped menu label');
    check(strpos($nav,'Return home')<strpos($nav,'Guides &amp; docs') && strpos($nav,'External docs')<strpos($nav,'Help page'),'top-level and child ordering');
    check(str_contains($nav,'href="https://example.test/docs?a=1&amp;b=2"') && str_contains($nav,'target="_blank" rel="noopener noreferrer"'),'external link attributes');
    check(str_contains($nav,'Sign-in link') && !str_contains($nav,'Join link') && !str_contains($nav,'Private inbox'),'guest routes respect closed registration');
    configure('registration','open');
    check(str_contains(contentNav($guest),'Join link'),'opening registration reveals register link');
    $mod=contentNav($moderator);
    check(str_contains($mod,'Private inbox') && str_contains($mod,'Moderation queue') && !str_contains($mod,'Sign-in link') && !str_contains($mod,'Join link'),'staff routes follow viewer status');
    check(!str_contains($mod,'Group resources') && !str_contains(contentNav($team),'Moderation queue'),'staff role and member group are separate');
    $edit=$admin->request('?p=menus&id='.$pageLink);
    check(str_contains($edit,'name="revision" value="1"') && str_contains($edit,'value="1" selected>Welcome &amp; FAQ'),'editing a link preserves target and revision');
    $shortcut=$admin->request('?p=menus&pageid=1');
    check(str_contains($shortcut,'value="page" selected') && str_contains($shortcut,'value="Welcome &amp; FAQ"'),'add-to-menu shortcut preselects page');

    $before=value('SELECT count(*) FROM menu_items');
    foreach ([
        ['kind'=>'external','target'=>'http://example.test/'],
        ['kind'=>'external','target'=>'https://author@example.test/'],
        ['kind'=>'page','target_page'=>99],['kind'=>'board','target_board'=>99],
        ['kind'=>'dropdown','parent'=>$resources],['kind'=>'activity','parent'=>$pageLink],
        ['kind'=>'dropdown','id'=>$empty,'parent'=>$empty,'revision'=>1],
        ['kind'=>'forums','id'=>$resources,'revision'=>1],['kind'=>'unsupported']
    ] as $invalid) $admin->action('save-menu',$invalid+['label'=>'Not saved','access'=>'public'],422);
    check(value('SELECT count(*) FROM menu_items')===$before && value("SELECT count(*) FROM menu_items WHERE label='Not saved'")===0,'invalid links and reparenting rejected atomically');

    $update=['id'=>$resources,'revision'=>1,'label'=>'Help resources','kind'=>'dropdown','access'=>'public'];
    $admin->action('save-menu',$update);
    check(!str_contains(contentNav($guest),'Help page'),'disabled dropdown hides all children');
    $admin->action('save-menu',['enabled'=>'on']+$update,409);
    $admin->action('save-menu',['revision'=>2,'enabled'=>'on']+$update);
    $admin->action('save-page',['id'=>1,'revision'=>2,'slug'=>'help','title'=>'New title','body'=>'Updated','state'=>'published','access'=>'public']);
    check(str_contains(contentNav($guest),'href="?p=page&amp;slug=help"'),'page links follow changes of address by ID');
    $guest->request('?p=page&slug=welcome-faq',null,404);
    $guest->request('?p=page&slug=help');
    $admin->action('save-page',['id'=>1,'revision'=>3,'slug'=>'help','title'=>'New title','body'=>'Updated','state'=>'draft','access'=>'public']);
    check(!str_contains(contentNav($guest),'Help page'),'unpublishing removes an existing link');
    query('DELETE FROM membership WHERE user=2 AND team=1');
    $team->request('?p=page&slug=group-guide',null,404);
    $nav=contentNav($team);
    check(!str_contains($nav,'Group resources') && !str_contains($nav,'Team manual'),'membership revocation applies to existing session');
    $admin->action('save-menu',['mode'=>'standard']);
    check(!str_contains(contentNav($guest),'Return home'),'standard mode suppresses custom items');
    $admin->action('save-menu',['mode'=>'append']);
    $nav=contentNav($guest);
    check(str_contains($nav,'Return home') && str_contains($nav,'?p=activity'),'append mode retains standard items');
    contentDestinations($save,$admin,$team,$moderator,$guest);
}

function contentDestinations(Closure $save,TestClient $admin,TestClient $member,TestClient $moderator,TestClient $guest): void {
    $category=add('boards',['name'=>'Project','kind'=>'category','access'=>'admin']);
    $board=add('boards',['name'=>'Issues','parent'=>$category,'access'=>'public']);
    $topic=add('topics',['board'=>$board,'title'=>'Pinned discussion','created'=>1,'updated'=>1]);
    add('posts',['topic'=>$topic,'body'=>'Read this first','created'=>1]);
    $parent=add('collections',['name'=>'Library','access'=>'admin']);
    $collection=add('collections',['name'=>'Releases','access'=>'public','parent'=>$parent]);
    $download=add('downloads',['title'=>'Latest version','description'=>'Changelog','collection'=>$collection,'created'=>1,'updated'=>1]);

    $dropdown=$save('Resources menu','dropdown');
    $save('Issues link','board',['parent'=>$dropdown,'target_board'=>$board]);
    $save('Pinned link','topic',['parent'=>$dropdown,'target'=>$topic]);
    $save('Releases link','category',['parent'=>$dropdown,'target_category'=>$collection]);
    $save('Current link','download',['parent'=>$dropdown,'target'=>$download]);
    foreach ([$guest,$member,$moderator] as $actor) {
        check(!str_contains(contentNav($actor),'Resources menu'),'all children inherit private ancestor restrictions');
    }
    check(str_contains(contentNav($admin),'Resources menu'),'administrator can reach restricted destinations');
    query("UPDATE boards SET access='public' WHERE id=?",[$category]);
    query("UPDATE collections SET access='public' WHERE id=?",[$parent]);
    $nav=contentNav($guest);
    foreach (["board&id=$board","topic&id=$topic","downloads&category=$collection","downloads&id=$download"] as $destination) {
        check(str_contains($nav,'href="?p='.htmlspecialchars($destination).'"'),'typed menu destination '.$destination);
        $guest->request('?p='.$destination);
    }
    query('UPDATE topics SET hidden=1 WHERE id=?',[$topic]);
    query('UPDATE downloads SET paid=1 WHERE id=?',[$download]);
    $nav=contentNav($member);
    check(!str_contains($nav,'Pinned link') && !str_contains($nav,'Current link'),'hidden topic and paid download withheld from members');
    $nav=contentNav($moderator);
    check(str_contains($nav,'Pinned link') && !str_contains($nav,'Current link'),'moderators can access hidden discussions but not paid listings');
    check(str_contains(contentNav($admin),'Current link'),'administrator can inspect paid listings');
    query('UPDATE downloads SET paid=0,hidden=1 WHERE id=?',[$download]);
    check(!str_contains(contentNav($guest),'Current link'),'hidden listings unavailable to guests');

    $save('People here','online');
    $save('Staff directory','staff');
    $save('Quick search','search');
    $nav=contentNav($guest);
    check(str_contains($nav,'href="?p=members&amp;filter=online"') && str_contains($nav,'href="?p=members&amp;filter=staff"'),'directory menu filters');
    check(str_contains($nav,'href="#forum-search"') && str_contains($guest->request(),'id="forum-search"'),'search menu points to the input');
    query('UPDATE users SET seen=1 WHERE id=3');
    $online=$guest->request('?p=members&filter=online');
    $staff=$guest->request('?p=members&filter=staff');
    check(str_contains($online,'?p=member&amp;id=2"') && !str_contains($online,'?p=member&amp;id=3"'),'online filter excludes older sessions');
    check(!str_contains($staff,'?p=member&amp;id=2"') && str_contains($staff,'?p=member&amp;id=3"'),'staff directory excludes ordinary members');
}

function siteContentTests(string $dir): void {
    global $db;
    $original=$db??null;
    $site=$dir.'/content';
    ensure(mkdir($site.'/private',0700,true),'Cannot initialize page fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_HTTPS'=>null,'CX_LOCAL_ONLY'=>'1','CX_UPLOADS'=>null,'CX_DOWNLOADS'=>null,'CX_SCREENSHOTS'=>null] as $key=>$path) {
        $restore[$key]=getenv($key);
        putenv($path===null?$key:$key.'='.$path);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        configure('title','Page and navigation tests');
        configure('registration','closed');
        $password=bin2hex(random_bytes(16));
        foreach (['admin','member','moderator'] as $role) {
            add('users',['name'=>$role,'email'=>$role.'@example.test','password'=>passwordFor($password),'role'=>$role,'joined'=>1]);
        }
        add('teams',['name'=>'Editorial group']);
        add('membership',['user'=>2,'team'=>1]);
        withServer($site,function(string $origin) use($password) {
            $actors=[];
            foreach (['admin','member','moderator'] as $role) {
                $actor=new TestClient($origin);
                $actor->request('?p=login');
                $actor->action('login',['email'=>$role.'@example.test','password'=>$password]);
                $actor->request('?p=settings');
                $actors[]=$actor;
            }
            $actors[]=new TestClient($origin);
            contentPages(...$actors);
            contentMenus(...$actors);
        });
        verifyDatabase();
        echo "Site pages and navigation checks passed.\n";
    } finally {
        $db=$original;
        foreach ($restore as $key=>$path) putenv($path===false?$key:$key.'='.$path);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-pages-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create isolated test directory.');
    try {
        siteContentTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {
        clearTestDir($dir);
    }
}
