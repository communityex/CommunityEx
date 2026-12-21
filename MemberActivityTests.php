<?php
declare(strict_types=1);
// Independent CLI entry point. Exercise the renderers without starting a server.
if (PHP_SAPI!=='cli' || realpath($_SERVER['SCRIPT_FILENAME'])!==__FILE__) exit;
require __DIR__.'/tests.php';
foreach (['AdminSession','Actions','Views','Appearance','Themes','Content','Events','Gallery','Editor',
    'Accounts','Blogs','Feedback','Achievements','Privacy','Statuses','Moderation','SiteControls',
    'DownloadFollows','Addons','FriendlyUrls','GroupLimits','Commerce'] as $unit) require_once __DIR__.'/'.$unit.'.php';

function param(string $key,string $fallback=''): string {return $_GET[$key]??$fallback;}
function member(): int {global $me;ensure($me,'Login required',403);return $me['id'];}
function capturedPage(callable $render): string {
    $level=ob_get_level();
    ob_start();
    try {$render();return ob_get_contents();}
    finally {while (ob_get_level()>$level) ob_end_clean();}
}
function asVisitor(int $viewer=0,bool $unlock=false): string {
    global $me,$admin,$staff,$scope,$boards,$page,$offset,$route;
    $_SESSION['admin_grant']=null;
    $me=$viewer?one('SELECT * FROM users WHERE id=?',[$viewer]):null;
    if ($unlock) $_SESSION['admin_grant']=['id'=>$viewer,'version'=>$me['version'],'at'=>time()];
    $admin=AdminSession::resolve($me);
    $staff=$admin || ($me['role']??'')==='moderator';
    $boards=accessible($me);
    $scope=implode(',',array_keys($boards))?:'0';
    $page=1;$offset=0;$route='member';
    $_GET=['p'=>'member','id'=>'2'];
    return capturedPage(fn()=>peoplePage('member',2));
}
$dir=sys_get_temp_dir().'/cx-activity-'.bin2hex(random_bytes(10));
ensure(mkdir($dir,0700),'Unable to create scratch directory.');
putenv('CX_DATA='.$dir);
putenv('CX_DB_DRIVER=sqlite');
putenv('CX_LOCAL_ONLY=1');
set_error_handler(static function(int $n,string $message,string $file,int $line):bool {
    if (error_reporting() & $n) throw new ErrorException($message,0,$n,$file,$line);
    return false;
});
try {
    session_save_path($dir);
    session_start();
    $_SESSION['csrf']=bin2hex(random_bytes(32));
    $_SERVER['REQUEST_METHOD']='GET';
    $db=connect(true,$dir.'/activity.sqlite');
    $date=1693311135;$login=$date+733;
    foreach (['admin','member','moderator','member'] as $k=>$role) {
        add('users',['name'=>'Tester '.($k+1),'email'=>'member'.$k.'@example.test','joined'=>1515200000,
            'role'=>$role,'listed'=>1,'public_stats'=>1,'last_login'=>$login,'bio'=>'Example <bio>']);
    }
    $open=add('boards',['name'=>'Public','access'=>'public']);
    $secret=add('boards',['name'=>'Staff','access'=>'admin']);
    $stamp=['created'=>$date,'updated'=>$date];
    foreach (['Public item','Concealed','Archived','Restricted'] as $index=>$title) {
        $topic=add('topics',$stamp+['title'=>$title,'board'=>$index===3?$secret:$open,'hidden'=>(int)($index===1),'archived'=>(int)($index===2)]);
        add('posts',['topic'=>$topic,'author'=>2,'body'=>$title.' text','created'=>$date]);
    }
    add('posts',['topic'=>1,'author'=>2,'body'=>'Exact reply','created'=>$date+2]);
    add('posts',['topic'=>1,'author'=>2,'body'=>'Suppressed reply','created'=>$date+4,'hidden'=>1]);
    $collection=add('collections',['name'=>'Catalog','access'=>'public']);
    foreach ([0,1] as $hidden) add('downloads',$stamp+['collection'=>$collection,'author'=>2,'description'=>'A package',
        'title'=>$hidden?'Concealed file':'Visible file','hits'=>12,'views'=>54,'hidden'=>$hidden]);
    configure('blogs_access','public');
    $cat=add('blog_categories',['name'=>'News','access'=>'public']);
    foreach (['draft','published'] as $state) add('blog_entries',$stamp+['category'=>$cat,'author'=>2,
        'title'=>'A '.$state.' entry','body'=>'Story','state'=>$state]);
    $guest=asVisitor();
    $boards[1]['parent']=19;
    $boards[19]=['name'=>'Parent & board','parent'=>null];
    $trail=sectionTrail('board',1,'Public');
    check(str_contains($trail,'href="?p=home"') && str_contains($trail,'id=19">Parent &amp; board</a>')
        && str_contains($trail,'aria-current="page">Public</span>'),'Board ancestors and current section');
    $boards=accessible(null);
    foreach (['Example &lt;bio&gt;',gmdate('Y-m-d',$date),'Exact reply','Public item','Visible file','A published entry','?p=jump&amp;id=5'] as $part)
        check(str_contains($guest,$part),'Visible profile '.$part);
    foreach (['@example.test',gmdate('H:i:s',$login),'Suppressed reply','Concealed','Archived','Restricted','A draft entry','<bio>'] as $part)
        check(!str_contains($guest,$part),'Profile excludes '.$part);
    check(memberTimeline(2)['totals']===['all'=>4,'topics'=>1,'replies'=>1,'other'=>2],'Reader scoped counts');
    foreach (['replies'=>1,'topics'=>1,'other'=>2] as $filter=>$expected) {
        $_GET['filter']=$filter;
        check(count(memberTimeline(2)['cards'])===$expected,'Filtered activity '.$filter);
    }
    foreach ([1,2,3,4] as $uid) {
        $html=asVisitor($uid);
        check(str_contains($html,'member1@example.test')===($uid===1),'Email visible only to the administrator '.$uid);
        if ($uid===1) check(!$admin && !isset($_SESSION['admin_grant']) && !str_contains($html,'Manage account')
            && !str_contains($html,'Restricted'),'Email does not grant administrative access');
        check(str_contains($html,gmdate('H:i:s',$login))===in_array($uid,[1,2],true),'Sign-in precision for viewer '.$uid);
    }
    $adminPage=asVisitor(1,true);
    check(str_contains($adminPage,'member1@example.test') && str_contains($adminPage,gmdate('H:i:s',$login)),'Unlocked administrator');
    query('UPDATE users SET public_stats=0 WHERE id=2');
    $limited=asVisitor();
    check(!str_contains($limited,'Last login') && !str_contains($limited,'Exact reply'),'Hidden stats');
    query('UPDATE users SET public_stats=1,listed=0 WHERE id=2');
    rejects(fn()=>asVisitor(),'Profile unavailable');
    check(str_contains(asVisitor(2),'Edit profile'),'Unlisted owner can edit');
    query('UPDATE users SET listed=1 WHERE id=2');
    asVisitor();
    $_GET=['p'=>'downloads','id'=>'1'];
    $route='downloads';
    $html=capturedPage(fn()=>catalogPage(1));
    check(str_contains($html,'<dt>Views</dt><dd>55</dd>') && str_contains($html,'<dt>Downloads</dt><dd>12</dd>'),'Distinct totals');
    $link='href="?p=member&amp;id=2"';
    check(str_contains($html,$link) && !str_contains($html,'file-readers'),'Guest gets file byline only');
    $listing=capturedPage(fn()=>catalogPage(0));
    check(str_contains($listing,$link) && str_contains($listing,'class="file-title" href="?p=downloads&amp;id=1"')
        && !str_contains($listing,'Catalog · ') && !preg_match('~<a [^>]+>(?:(?!</a>).)*<a ~s',$listing),'Separate file and author links, no category in list');
    check(str_contains(downloadTrail(1),'href="?p=downloads"') && str_contains(downloadTrail(1),'category=1">Catalog</a>')
        && str_contains(downloadTrail(1),'Visible file'),'Download trail');
    check(!str_contains(downloadTrail(2),'Concealed'),'No hidden download title in trail');
    $parent=add('collections',['name'=>'Parent & folder','access'=>'public']);
    query('UPDATE collections SET parent=? WHERE id=1',[$parent]);
    check(strpos(downloadTrail(1),'Parent &amp; folder')<strpos(downloadTrail(1),'Catalog'),'Parent before category');
    query("UPDATE collections SET access='admin' WHERE id=?",[$parent]);
    check(!str_contains(downloadTrail(1),'Catalog'),'Restricted ancestor suppresses file trail');
    query("UPDATE collections SET access='public' WHERE id=?",[$parent]);
    check(personLink(['guest'=>'Tester 2'])==='Tester 2' && !str_contains(personLink(['author'=>2,'guest'=>'Tester 2']),'<a'),'No guessed account links');
    check(str_contains(profileName(2,'A <B>'),'A &lt;B&gt;</a>'),'Escape link text');
    query('UPDATE users SET listed=0 WHERE id=2');
    check(profileName(2,'Tester 2')==='Tester 2' && !str_contains(downloadBylines([['id'=>1]])[1],$link),'Unlisted byline stays private');
    query('UPDATE users SET listed=1,blocked=1 WHERE id=2');
    check(!str_contains(profileName(2,'Tester 2'),'<a'),'Blocked author');
    query('UPDATE users SET blocked=0 WHERE id=2');
    recordMemberTransfer(1);
    check(!value('SELECT count(*) FROM download_receipts'),'No guest history');
    asVisitor(4);
    recordMemberTransfer(1);
    recordMemberTransfer(1,true);
    query('INSERT INTO download_receipts(listing,reader_id,recorded,handoff) VALUES(1,2,1,0)');
    rejects(fn()=>fileReaders(1),'Administrator access');
    $ownerGroup=add('teams',['name'=>'Owner']);
    foreach ([1,4] as $id) add('membership',['team'=>$ownerGroup,'user'=>$id,'main'=>1]);
    foreach ([0,3,4] as $viewer) {
        asVisitor($viewer);
        rejects(fn()=>fileReaders(1),'Administrator access');
        check(!str_contains(capturedPage(fn()=>fileSummary(one('SELECT * FROM downloads WHERE id=1'))),'file-readers'),
            'Guests, moderators and members in the Owner group do not see downloader identities');
    }
    asVisitor(1);
    $_GET['readers']='1';
    $summary=capturedPage(fn()=>catalogPage(1));
    check(str_contains($summary,'file-readers') && str_contains($summary,'Tester 4') && !str_contains($summary,'Unlock download history')
        && !str_contains($summary,'member3@example.test'),'Owner with administrator role sees receipts with the forum sign-in alone');
    check(!$admin && $me['role']==='member' && empty($_SESSION['admin_grant']),'Reading receipts leaves administration locked');
    rejects(fn()=>fileReaders(2),'Download not found');
    query("UPDATE collections SET access='admin' WHERE id=?",[$parent]);
    rejects(fn()=>fileReaders(1),'Download not found');
    query("UPDATE collections SET access='public' WHERE id=?",[$parent]);
    query("UPDATE users SET role='member' WHERE id=1");
    asVisitor(1);
    rejects(fn()=>fileReaders(1),'Administrator access');
    query("UPDATE users SET role='admin' WHERE id=1");
    asVisitor(1,true);
    $readers=capturedPage(fn()=>fileReaders(1));
    check(str_contains($readers,'Tester 4') && str_contains($readers,'1 download · 1 external')
        && !str_contains($readers,'Tester 2') && !str_contains($readers,'@'),'Recent member receipts only');
    check(pruneMemberTransfers()===1 && value('SELECT count(*) FROM download_receipts')===2,'Thirty day cleanup');
    asVisitor(4);
    require_once __DIR__.'/ChatViews.php';
    $people=capturedPage(fn()=>chatPeople(['people'=>[['name'=>'A & B','id'=>2,'typing'=>true]]]));
    check(substr_count($people,$link)===2 && !str_contains($people,'A & B'),'Chat roster and typing names');
    $message=capturedPage(fn()=>chatMessage(['room'=>['kind'=>'members','id'=>1],'canSend'=>false],
        ['id'=>20,'author'=>2,'username'=>'Author','created'=>$date,'edited'=>0,'reply'=>0,
        'body'=>'Chat body','reactions'=>[],'canEdit'=>false,'canMute'=>false,'canDelete'=>false]));
    check(str_contains($message,$link.'>Author</a>'),'Chat author links to member');
    asVisitor();
    $_GET=['p'=>'downloads','id'=>'1'];
    $route='downloads';
    $_SERVER['REQUEST_METHOD']='HEAD';
    capturedPage(fn()=>catalogPage(1));
    $_SERVER['REQUEST_METHOD']='GET';
    $_GET['filter']='reviews';
    capturedPage(fn()=>catalogPage(1));
    rejects(fn()=>catalogPage(2),'Download not found');
    check(array_column(rows('SELECT views FROM downloads ORDER BY id'),'views')===[55,54],'No secondary, HEAD or hidden views');
    for ($i=0;$i<PAGE;$i++) add('posts',['topic'=>1,'body'=>'Later '.$i,'author'=>2,'created'=>$date+10+$i]);
    asVisitor();
    $page=2;
    $next=memberTimeline(2);
    check($next['pages']===2 && count($next['cards'])===4,'Stable activity pagination');
    $album=add('gallery_albums',$stamp+['title'=>'Member photos','access'=>'members']);
    foreach (['published','pending'] as $state) {
        query("INSERT INTO gallery_images(album,author,caption,state,created,updated,width,height,mime,bytes,photo,thumb)
            VALUES(?,2,?,?,1,1,1,1,'image/png',1,X'01',X'02')",[$album,'Example '.$state.' photo',$state]);
        add('status_updates',$stamp+['profile'=>2,'author'=>2,'body'=>'Example '.$state.' update','state'=>$state]);
    }
    $guest=asVisitor();
    check(!str_contains($guest,'Member photos') && !str_contains($guest,'Example published update'),'Member-only activity hidden from guests');
    asVisitor(4);
    $_GET['filter']='other';
    $items=memberTimeline(2);
    $snippets=implode(' ',array_column($items['cards'],'sample_text'));
    check(str_contains($snippets,'Example published photo') && str_contains($snippets,'Example published update')
        && !str_contains($snippets,'pending'),'Gallery and member updates honor publication state');
    configure('status_enabled','0');
    query('UPDATE gallery_albums SET archived=1');
    check(memberTimeline(2)['totals']['other']===2,'Disabled updates and archived photos disappear from totals');
    // Equal timestamps are common after imports. Preserve the opener's ID order
    // even when it belongs to another member or is later hidden by staff.
    $thread=add('topics',$stamp+['title'=>'Shared timestamp','board'=>$open]);
    $first=add('posts',['topic'=>$thread,'author'=>3,'created'=>$date,'body'=>'Original opener']);
    $reply=add('posts',['topic'=>$thread,'author'=>4,'created'=>$date,'body'=>'A reply']);
    add('posts',['topic'=>$thread,'author'=>4,'created'=>$date,'body'=>'Second reply']);
    asVisitor();
    check(memberTimeline(3,true)['totals']===['all'=>1,'topics'=>1,'replies'=>0] &&
        memberTimeline(4,true)['totals']===['all'=>2,'topics'=>0,'replies'=>2],'First post wins a timestamp tie');
    query('UPDATE posts SET hidden=1 WHERE id=?',[$first]);
    check(memberTimeline(3,true)['totals']['all']===0 && memberTimeline(4,true)['totals']['replies']===2,
        'Hiding the opener leaves replies classified correctly');
    query('UPDATE posts SET created=? WHERE id=?',[$date-1,$reply]);
    check(memberTimeline(4,true)['totals']===['all'=>2,'topics'=>1,'replies'=>1],'Time takes precedence over post ID');
    $restricted=add('collections',['name'=>'Private','access'=>'admin']);
    foreach ([$collection,$restricted] as $category) {
        add('downloads',$stamp+['collection'=>$category,'title'=>'Item 0 from '.$category,'description'=>'Example']);
    }
    $route='downloads';
    $_GET=['p'=>'downloads','category'=>(string)$collection,'q'=>'0'];
    $results=capturedPage(fn()=>catalogPage(0));
    check(str_contains($results,'Item 0 from '.$collection) && !str_contains($results,'Visible file')
        && !str_contains($results,'Item 0 from '.$restricted),'Literal zero narrows a selected download category');
    $_GET['q']='';
    $results=capturedPage(fn()=>catalogPage(0));
    check(str_contains($results,'Visible file') && !str_contains($results,'Concealed file')
        && !str_contains($results,'Item 0 from '.$restricted),'Blank filter retains the listing audience');
    $_GET['category']=(string)$restricted;
    rejects(fn()=>catalogPage(0),'Category unavailable');
    $account=one('SELECT * FROM users WHERE id=2');
    sessionFor($account);
    check(value('SELECT last_login FROM users WHERE id=2')===$login,'Session refresh preserves time');
    sessionFor($account,true);
    check(value('SELECT last_login FROM users WHERE id=2')>=time()-2,'Successful sign-in updates time');
    echo "$checks profile and download checks passed.\n";
} finally {
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    $db=null;
    restore_error_handler();
    clearTestDir($dir);
}
