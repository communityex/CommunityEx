<?php
declare(strict_types=1);

// Menu destinations are typed. A saved URL can never act as an arbitrary local route.
const MENU_KINDS=[
    'dropdown'=>'Dropdown', 'page'=>'Page', 'external'=>'External website (HTTPS)',
    'homepage'=>'Site homepage','forums'=>'Forum directory', 'board'=>'Forum', 'topic'=>'Topic', 'pages'=>'All pages',
    'store'=>'Store','donate'=>'Donate','subscriptions'=>'Subscriptions','leaderboard'=>'Leaderboard',
    'chat'=>'Chat','clubs'=>'Clubs','blogs'=>'Blogs','courses'=>'Courses',
    'calendar'=>'Events', 'gallery'=>'Gallery', 'downloads'=>'Downloads', 'category'=>'Download category', 'download'=>'Download listing',
    'activity'=>'Activity', 'members'=>'Members', 'online'=>'Online members', 'staff'=>'Staff',
    'search'=>'Search forums', 'unread'=>'Unread activity', 'mine'=>'My topics',
    'following'=>'Following', 'saved'=>'Saved topics', 'inbox'=>'Inbox', 'profile'=>'My profile',
    'settings'=>'Account settings', 'new'=>'Start topic', 'alerts'=>'Notifications', 'reports'=>'Reports',
    'admin'=>'Administration','register'=>'Register','login'=>'Sign in'
];
const AUDIENCES=['admin'=>'Administrators','members'=>'Signed-in members','groups'=>'Selected group','public'=>'Everyone'];

function siteAccess(array $r): bool {
    global $admin,$me;
    if ($admin) return true;
    return match ($r['access']) {
        'public'=>true,'members'=>(bool)$me,
        'groups'=>$me && $r['team'] && value('SELECT 1 FROM membership WHERE user=? AND team=?',[$me['id'],$r['team']]),
        default=>false
    };
}
function audienceControls(array $r): string {
    $groups=array_column(rows('SELECT id,name FROM teams ORDER BY name'),'name','id');
    return '<label>Audience<select name="access">'.options(AUDIENCES,$r['access']??'admin').'</select></label>'
        .'<label>Group<select name="team">'.options([0=>'No group']+$groups,$r['team']??0).'</select></label>';
}
function readAudience(): array {
    $access=field('access');
    ensure(isset(AUDIENCES[$access]),'Choose an audience.');
    $group=$access==='groups'?(int)field('team',16):null;
    if ($access==='groups') ensure(value('SELECT 1 FROM teams WHERE id=?',[$group]),'Select an existing group.');
    return [$access,$group];
}
function siteSlug(string $slug): string {
    return trim(preg_replace('/[^a-z0-9]+/','-',strtolower(trim($slug))),'-');
}

// The site root has the same public audience for every visitor, including
// administrators. Never apply staff preview privileges to this selection.
function publicHomepage(bool $content=false): ?array {
    $fields=$content?'id,title,slug,state,body':'id,slug';
    return one("SELECT $fields FROM site_pages WHERE id=(SELECT value FROM settings WHERE name='homepage_page')
        AND id>0 AND state='published' AND access='public' AND length(trim(body))>0");
}

function saveHomepage(): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $choice=field('homepage_page',19);
    ensure($choice==='0' || (ctype_digit($choice) && (string)(int)$choice===$choice &&
        value("SELECT 1 FROM site_pages WHERE id=? AND state='published' AND access='public' AND length(trim(body))>0",[$choice])),
        'Select the forum directory or a published public page.');
    if ($choice!==setting('homepage_page','0')) {
        configure('homepage_page',$choice);
        audit(member(),$choice==='0'?'Restored the forum directory as homepage':"Set page #$choice as homepage");
    }
    $_SESSION['notice']='Homepage saved.';
    return '?p=pages';
}

function homepageControls(?array $homepage): void {
    $choices=[0=>cxText('Forum directory')];
    foreach (query("SELECT id,title,slug FROM site_pages WHERE state='published' AND access='public'
        AND length(trim(body))>0 ORDER BY title COLLATE NOCASE,id") as $page)
        $choices[$page['id']]=$page['title'].' · '.$page['slug'];
    echo '<section class="card pad stack"><h2>'.cxHtml('Homepage').'</h2>'.form('save-homepage').
        '<label>'.cxHtml('Show at the site root').'<select name="homepage_page" required>'.
        options($choices,$homepage['id']??0).'</select></label>'.
        '<small>'.cxHtml('Only published pages visible to everyone are available. If the page becomes private or unpublished, the forum directory returns.').'</small>'.
        '<div class="tools"><button class="primary">'.cxHtml('Save homepage').'</button>'.
        '<a class="btn soft" href="./">'.cxHtml('View homepage').'</a>'.
        '<a class="btn soft" href="?p=home">'.cxHtml('Forums').'</a></div></form></section>';
}

function savePage(int $id): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $title=field('title',180);
    $slug=siteSlug(field('slug',120,false)?:$title);
    ensure($slug!=='' && strlen($slug)<=120,'Use a short page address with letters or numbers.');
    ensure(!value('SELECT id FROM site_pages WHERE slug=? AND id<>?',[$slug,$id]),'This page address is already in use.');
    $body=field('body',250000,false);
    $state=field('state');
    ensure(in_array($state,['draft','published','archived'],true),'Choose a page status.');
    ensure($state!=='published' || $body!=='','Add content before publishing.');
    [$access,$team]=readAudience();
    $now=time();
    if ($id) {
        $revision=(int)field('revision',16);
        ensure(query('UPDATE site_pages SET title=?,slug=?,body=?,state=?,access=?,team=?,updated=?,revision=revision+1 WHERE id=? AND revision=?',
            [$title,$slug,$body,$state,$access,$team,$now,$id,$revision])->rowCount(),'The page changed while you were editing. Reload to compare versions.',409);
        $revision++;
    } else {
        $revision=1;
        $id=add('site_pages',['title'=>$title,'slug'=>$slug,'body'=>$body,'updated'=>$now,'state'=>$state,'access'=>$access,'team'=>$team]);
    }
    add('page_versions',['page'=>$id,'revision'=>$revision,'title'=>$title,'slug'=>$slug,'body'=>$body,'author'=>member(),'updated'=>$now]);
    audit(member(),"Saved page #$id ($state, $access)");
    $_SESSION['notice']='Page saved.';
    if (($state!=='published' || $access!=='public') && setting('homepage_page')===(string)$id) {
        configure('homepage_page','0');
        audit(member(),"Restored the forum directory as homepage after changing page #$id");
        $_SESSION['notice']='Page saved. The forum directory is now the homepage.';
    }
    return '?p=page-editor&id='.$id;
}
function pageRecord(string $slug): array {
    global $admin;
    $row=one('SELECT * FROM site_pages WHERE slug=?',[$slug]);
    ensure($row && ($admin || ($row['state']==='published' && siteAccess($row))),'Page not found.',404);
    return $row;
}
function pageText(string $body): string {
    // Use the same escaped text format as discussions, plus section headings.
    $lines=explode("\n",str_replace("\r",'',$body));
    $result=[];$block=[];$inCode=false;
    foreach ($lines as $line) {
        if (trim($line)===str_repeat(chr(96),3) || trim($line)==='‵‵‵') $inCode=!$inCode;
        if (!$inCode && preg_match('/^(#{1,3})\s+(.+)$/u',$line,$match)) {
            if ($block) $result[]=bodyHtml(implode("\n",$block));
            $block=[];$level=1+strlen($match[1]);
            $result[]='<h'.$level.'>'.esc($match[2]).'</h'.$level.'>';
        } else $block[]=$line;
    }
    if ($block) $result[]=bodyHtml(implode("\n",$block));
    return implode("\n",$result);
}
function renderSitePage(array $row): void {
    global $admin;
    echo '<article class="card pad narrow editorial">';
    titleBar($row['title'],$admin?'<a class="btn soft" href="?p=page-editor&amp;id='.$row['id'].'">'.cxHtml('Page settings').'</a>':'');
    if ($row['state']!=='published') echo '<p class="notice">Administrator preview · '.esc(ucfirst($row['state'])).'</p>';
    echo '<div class="body">'.pageText($row['body']).'</div></article>';
}
function pagesDirectory(?array $homepage=null): void {
    global $admin;
    titleBar('Pages',$admin?'<a class="btn soft" href="?p=layouts">Page layouts</a><a class="btn soft" href="?p=menus">Menus</a><a class="btn primary" href="?p=page-editor">Create page</a>':'');
    if ($admin) homepageControls($homepage);
    echo '<section class="card list">';
    $shown=0;
    foreach (rows('SELECT id,title,slug,state,access,team,updated FROM site_pages ORDER BY title COLLATE NOCASE') as $row) {
        if (!$admin && ($row['state']!=='published' || !siteAccess($row))) continue;
        $shown++;
        $front=$row['id']===($homepage['id']??0);
        $url=$front?'./':'?p=page&amp;slug='.rawurlencode($row['slug']);
        echo '<div class="line row"><div class="grow"><a class="subject" href="'.$url.'">'.esc($row['title']).'</a>';
        if ($front) echo ' <span class="badge">'.cxHtml('Homepage').'</span>';
        if ($admin) echo '<div class="muted">'.esc(ucfirst($row['state'])).' · '.esc(AUDIENCES[$row['access']]).' · '.esc($row['slug']).'</div>';
        echo '</div>'.ago($row['updated']);
        if ($admin) echo '<a class="btn soft" href="?p=layouts&amp;type=page-'.$row['id'].'">'.cxHtml('Layout').'</a>'.
            '<a class="btn soft" href="?p=page-editor&amp;id='.$row['id'].'">'.cxHtml('Edit').'</a>';
        echo '</div>';
    }
    if (!$shown) echo '<p class="empty">No pages available.</p>';
    echo '</section>';
}
function pageEditor(int $id): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $row=$id?one('SELECT * FROM site_pages WHERE id=?',[$id]):[];
    ensure(!$id || $row,'Page not found.',404);
    $rev=(int)param('rev');
    if ($id && $rev) {
        $past=one('SELECT title,body,slug FROM page_versions WHERE page=? AND revision=?',[$id,$rev]);
        ensure($past,'Version not found.',404);
        $row=$past+$row;
        echo '<p class="notice">Editing a copy of version '.$rev.'. Saving creates a new version with the current audience.</p>';
    }
    titleBar($id?'Edit page':'Create page','<a class="btn soft" href="?p=pages">'.cxHtml('All pages').'</a>'.
        ($id?'<a class="btn soft" href="?p=page&amp;slug='.rawurlencode(value('SELECT slug FROM site_pages WHERE id=?',[$id])).'">'.cxHtml('View saved page').'</a>':''));
    echo form('save-page',$id).'<div class="columns admin"><section class="card pad stack">';
    echo '<input type="hidden" name="revision" value="'.($row['revision']??0).'">'.input('title','Page title',$row['title']??'').input('slug','Page address',$row['slug']??'','text',120,false);
    echo '<small>'.cxHtml('Leave blank to use the title. Example address').' <code>?p=page&amp;slug=community-guidelines</code></small>';
    pageComposer($row['body']??'');
    echo '<small>Start a heading with #, use **bold** for emphasis and paste full HTTPS links. Scripts and HTML do not run.</small></section>';
    echo '<aside class="stack"><section class="card pad stack"><h2>'.cxHtml('Publishing').'</h2><label>Status<select name="state">'.options(['draft'=>'Draft','published'=>'Published','archived'=>'Archived'],$row['state']??'draft').'</select></label>';
    echo audienceControls($row).'<button type="submit" class="primary">'.cxHtml('Save page').'</button></section>';
    if ($id) {
        echo '<section class="card pad"><h2>'.cxHtml('Version history').'</h2>';
        foreach (rows('SELECT revision,updated FROM page_versions WHERE page=? ORDER BY revision DESC LIMIT 30',[$id]) as $r)
            echo '<p><a href="?p=page-editor&amp;id='.$id.'&amp;rev='.$r['revision'].'">Version '.$r['revision'].' · '.ago($r['updated']).'</a></p>';
        echo '<a class="more" href="?p=menus&amp;pageid='.$id.'">Add to a menu →</a></section>';
    }
    echo '</aside></div></form>';
}
function validSiteLink(string $url): bool {
    return str_starts_with($url,'https://') && filter_var($url,FILTER_VALIDATE_URL)
        && !str_contains($url,'\\') && parse_url($url,PHP_URL_USER)===null && parse_url($url,PHP_URL_PASS)===null;
}
function menuUrl(array $r,int $homepage=0,?array &$visibleCollections=null): ?string {
    global $admin,$me,$staff,$boards;
    $kind=$r['kind'];
    $target=$r['target'];
    $id=(int)$target;
    if (!siteAccess($r)) return null;
    if ($kind==='homepage') return './';
    if ($kind==='external') return validSiteLink($target)?$target:null;
    if ($kind==='page') {
        if ($homepage && $id===$homepage) return './';
        $page=one('SELECT slug,state,access,team FROM site_pages WHERE id=?',[$id]);
        return $page && $page['state']==='published' && siteAccess($page)?'?p=page&slug='.rawurlencode($page['slug']):null;
    }
    if ($kind==='board') return isset($boards[$id])?'?p=board&id='.$id:null;
    if ($kind==='topic') {
        $t=one('SELECT board,hidden FROM topics WHERE id=?',[$id]);
        return $t && isset($boards[$t['board']]) && (!$t['hidden'] || $staff)?'?p=topic&id='.$id:null;
    }
    if (in_array($kind,['category','download','downloads'],true)) {
        $list=$visibleCollections??=collectionsFor($me);
        if ($kind==='downloads') return $list?'?p=downloads':null;
        if ($kind==='category') return isset($list[$id])?'?p=downloads&category='.$id:null;
        $d=one('SELECT collection,hidden,paid FROM downloads WHERE id=?',[$id]);
        return $d && $d['hidden']!==4 && isset($list[$d['collection']]) && ($admin || (!$d['paid'] && !$d['hidden']))?'?p=downloads&id='.$id:null;
    }
    return match($kind) {
        'donate'=>(donationVisible() || (empty($r['parent']) && importedDonationInfo()!==null))?'?p=donate':null,
        'store'=>commerceDirectoryVisible()?'?p=shop':null,
        'subscriptions'=>$me && (commerceDirectoryVisible() || value('SELECT 1 FROM billing_customers WHERE member=?',[$me['id']]))?'?p=subscriptions':null,
        'leaderboard'=>achievementDirectoryVisible()?'?p=leaderboard':null,
        'clubs'=>clubDirectoryVisible()?'?p=clubs':null,
        'courses'=>courseDirectoryVisible()?'?p=courses':null,
        'chat'=>$me && chatEnabled()?'?p=chat':null,
        'blogs'=>blogDirectoryVisible()?'?p=blogs':null,
        'calendar'=>'?p=events','forums'=>'?p=home','pages','activity','members','gallery'=>'?p='.$kind,
        'online'=>onlinePolicy()!=='off'?'?p=members&filter=online':null,'staff'=>'?p=members&filter=staff',
        'search'=>'#forum-search',
        'mine','unread'=>$me?'?p=activity&filter='.$kind:null,
        'saved','following','inbox','settings','alerts','new'=>$me?'?p='.$kind:null,
        'profile'=>$me?'?p=member&id='.$me['id']:null,
        'admin'=>$admin?'?p=admin':null,'reports'=>$staff?'?p=reports':null,
        'register'=>!$me && setting('registration')==='open'?'?p=register':null,
        'login'=>!$me?'?p=login':null,
        default=>null
    };
}
function siteNavigation(string $route,?array $homepage=null): void {
    global $me;
    // Evaluate the current viewer's collection tree once per menu render.
    $visibleCollections=null;
    $links=[];$children=[];$forumLinks=[];$moreSlot=null;
    $mode=setting('navigation','append');
    if ($mode!=='standard') {
        $items=rows('SELECT * FROM menu_items WHERE enabled=1 ORDER BY position,id');
        foreach ($items as $r) {
            if ($r['kind']==='dropdown') continue;
            $url=menuUrl($r,$homepage['id']??0,$visibleCollections);
            if (!$url) continue;
            if ($r['kind']==='forums') $forumLinks[(int)$r['parent']]=true;
            $attr=$r['separate']?' target="_blank" rel="noopener noreferrer"':'';
            $html='<a href="'.esc($url).'"'.$attr.'>'.esc($r['label']).'</a>';
            if ($r['parent']) $children[$r['parent']][]=$html;
            else $links[$r['id']]=$html;
        }
        $ordered=[];
        foreach ($items as $r) {
            if ($r['parent']) continue;
            if ($r['kind']==='dropdown') {
                if (!isset($children[$r['id']]) || !siteAccess($r)) continue;
                if (isset($forumLinks[$r['id']])) $forumLinks[0]=true;
                // Extend an existing visible More dropdown in place. Never
                // reintroduce menu entries that failed their access checks.
                if (in_array($r['label'],['More',cxText('More')],true)) $moreSlot=count($ordered);
                $ordered[]='<details class="drop" name="site-nav"><summary>'.esc($r['label']).icon('down',14).'</summary><div class="card">'.implode('',$children[$r['id']]).'</div></details>';
            } elseif (isset($links[$r['id']])) $ordered[]=$links[$r['id']];
        }
        $links=$ordered;
    }
    // Keep a leading imported Donate entry first even when stock links are appended.
    $leading='';
    if ($links && $mode==='append' && setting('imported_navigation')==='1'
        && str_starts_with($links[0],'<a href="?p=donate"')) {
        $leading=array_shift($links);
        if ($moreSlot!==null) --$moreSlot;
    }
    echo '<nav class="row tabs" aria-label="'.cxHtml('Main navigation').'">';
    echo $leading;
    // An empty or entirely private custom menu must never strand visitors.
    if ($mode==='custom' && $links) {
        if ($homepage && !isset($forumLinks[0]))
            echo '<a href="?p=home"'.($route==='home'?' aria-current="page"':'').'>'.icon('chat',17).cxHtml('Forums').'</a>';
    } else {
        $nav=['home'=>['Forums','chat'],'activity'=>['Activity','activity'],'members'=>['Members','members']];
        if ($homepage) $nav=['homepage'=>['Home','layers']]+$nav;
        if ($visibleCollections??collectionsFor($me)) $nav['downloads']=['Downloads','layers'];
        $nav['events']=['Events','calendar'];
        if (value('SELECT 1 FROM gallery_albums a WHERE '.galleryAlbumScope().' LIMIT 1')) $nav['gallery']=['Gallery','layers'];
        if (value("SELECT 1 FROM site_pages WHERE state='published' LIMIT 1")) {
            foreach (rows("SELECT access,team FROM site_pages WHERE state='published'") as $page)
                if (siteAccess($page)) {$nav['pages']=['Pages','book'];break;}
        }
        // Preserve standard destinations missing from the imported menus.
        // Never suppress one based on a link hidden from this visitor.
        $imported=$links && setting('imported_navigation')==='1'?implode('',$links):'';
        foreach ($nav as $path=>[$label,$glyph]) {
            $active=$route===$path || ($path==='home' && in_array($route,['board','topic','new'],true));
            $href=$path==='homepage'?'./':'?p='.$path;
            if ($imported && str_contains($imported,'href="'.$href.'"')) continue;
            echo '<a href="'.$href.'"'.($active?' aria-current="page"':'').'>'.icon($glyph,17).cxHtml($label).'</a>';
        }
    }
    $custom=$mode==='custom' && (bool)$links;
    if (!$custom || setting('custom_more','0')==='1') {
        $extras=[];
        if (clubDirectoryVisible()) $extras[]='<a href="?p=clubs">'.cxHtml('Clubs').'</a>';
        if (courseDirectoryVisible()) $extras[]='<a href="?p=courses">'.cxHtml('Courses').'</a>';
        if (blogDirectoryVisible()) $extras[]='<a href="?p=blogs">'.cxHtml('Blogs').'</a>';
        if (statusDirectoryVisible()) $extras[]='<a href="?p=statuses">'.cxHtml('Status updates').'</a>';
        if (achievementDirectoryVisible()) $extras[]='<a href="?p=leaderboard">'.cxHtml('Leaderboard').'</a>';
        if (commerceDirectoryVisible()) $extras[]='<a href="?p=shop">'.cxHtml('Store').'</a>';
        if ($me && function_exists('chatEnabled') && chatEnabled()) $extras[]='<a href="?p=chat">'.cxHtml('Chat').'</a>';
        if (function_exists('addonNavigation')) foreach (addonNavigation() as $slug=>$label)
            $extras[]='<a href="?p=addon&amp;slug='.rawurlencode($slug).'">'.esc($label).'</a>';
        // Only consider destinations actually rendered for this visitor.
        // A private menu containing Blogs must not suppress a public directory.
        if ($links && $extras) {
            preg_match_all('~<a href="[^"]+"~',implode('',$links),$visible);
            $extras=array_filter($extras,static fn($a)=>!in_array(strtok($a,'>'),$visible[0],true));
        }
        if ($extras && $moreSlot!==null) {
            $closing='</div></details>';
            $links[$moreSlot]=substr($links[$moreSlot],0,-strlen($closing)).implode('',$extras).$closing;
            $extras=[];
        }
        if ($extras) $more='<details class="drop" name="site-nav"><summary>'.cxHtml('More').icon('down',14).'</summary><div class="card">'.implode('',$extras).'</div></details>';
        if (isset($more)) {
            if ($custom) $links[]=$more;
            else array_unshift($links,$more);
        }
    }
    echo implode('',$links).'</nav>';
}

function changeNavigation(int $id): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    if (isset($_POST['mode'])) {
        $mode=field('mode');
        ensure(in_array($mode,['standard','append','custom'],true),'Unknown navigation mode.');
        configure('navigation',$mode);
        configure('custom_more',isset($_POST['custom_more'])?'1':'0');
        audit(member(),'Navigation mode changed to '.$mode);
        $_SESSION['notice']='Navigation updated.';
        return '?p=menus';
    }
    $label=field('label',70);
    $kind=field('kind',30);
    ensure(isset(MENU_KINDS[$kind]),'Choose a menu destination.');
    $parent=(int)field('parent',16,false)?:null;
    if ($parent) {
        ensure($parent!==$id && $kind!=='dropdown' && value("SELECT 1 FROM menu_items WHERE id=? AND parent IS NULL AND kind='dropdown'",[$parent]),'Choose a top-level dropdown.');
    }
    if ($id && $kind!=='dropdown') ensure(!value('SELECT 1 FROM menu_items WHERE parent=?',[$id]),'Move the child links before changing this dropdown.');
    $target=match($kind) {
        'external','topic','download'=>field('target',2048),
        'page','board','category'=>field('target_'.$kind,16),
        default=>''
    };
    if ($kind==='external') ensure(validSiteLink($target),'Use a complete HTTPS address without credentials.');
    $tables=['page'=>'site_pages','board'=>'boards','topic'=>'topics','download'=>'downloads','category'=>'collections'];
    if (isset($tables[$kind])) {
        ensure(ctype_digit($target) && value('SELECT 1 FROM '.$tables[$kind].' WHERE id=?',[$target]),'Select an existing destination.');
    }
    [$access,$team]=readAudience();
    $enabled=(int)isset($_POST['enabled']);
    $separate=(int)isset($_POST['separate']);
    $position=(int)field('position',8,false);
    if ($id) {
        ensure(query('UPDATE menu_items SET label=?,kind=?,target=?,parent=?,position=?,access=?,team=?,enabled=?,separate=?,revision=revision+1 WHERE id=? AND revision=?',
            [$label,$kind,$target,$parent,$position,$access,$team,$enabled,$separate,$id,(int)field('revision',16)])->rowCount(),'The menu changed. Reload before saving.',409);
    } else $id=add('menu_items',compact('label','kind','target','parent','position','access','team','enabled','separate'));
    audit(member(),"Updated navigation item #$id ($access)");
    $_SESSION['notice']='Menu item saved.';
    return '?p=menus';
}
function menuOrderRevision(array $items): string {
    $state=[];
    foreach ($items as $row)
        $state[]=[(int)$row['id'],(int)$row['parent'],(int)$row['position'],(int)$row['revision']];
    return hash('sha256',json_encode($state,JSON_THROW_ON_ERROR));
}

// A dropdown's audience can be narrower than its links. Moving a link out
// must not silently publish a label that was hidden by its old parent.
function menuMoveAllowed(array $item,?array $old,?array $new): bool {
    if (!$old || !$item['enabled'] || ($new && !$new['enabled'])) return true;
    if (!$old['enabled']) return false;
    foreach ([$item,$new] as $gate) {
        if (!$gate) continue;
        if ($gate['access']==='admin' || $old['access']==='public' ||
            ($old['access']==='members' && $gate['access']!=='public') ||
            ($old['access']==='groups' && $gate['access']==='groups' && $gate['team']===$old['team'])) return true;
    }
    return false;
}

function menuOrderAction(int $edit): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $items=array_column(rows('SELECT * FROM menu_items ORDER BY position,id'),null,'id');
    $conflict='The menu changed. Reload before saving.';
    ensure(field('revision',64)===menuOrderRevision($items),$conflict,409);
    ensure(!$edit || isset($items[$edit]),'Menu item not found.',404);
    $order=json_decode(field('order',65536),true,4);
    $slots=['main'=>null];$groups=[];
    foreach ($items as $id=>$row) {
        if ($row['kind']==='dropdown') $slots['menu-'.$id]=$id;
        $groups[(int)$row['parent']][]=$id;
    }
    $invalid='Use each menu item once. Dropdowns belong at the top level.';
    ensure($items && is_array($order) && count($order)===count($slots),$invalid);
    $moves=[];$seen=[];
    foreach ($slots as $name=>$parent) {
        $keys=$order[$name]??null;
        ensure(is_array($keys) && array_is_list($keys),$invalid);
        $changed=$keys!==($groups[(int)$parent]??[]);
        foreach ($keys as $index=>$id) {
            ensure(is_int($id) && isset($items[$id]) && !isset($seen[$id]),$invalid);
            $item=$items[$id];
            ensure(!$parent || $item['kind']!=='dropdown',$invalid);
            $seen[$id]=true;
            if (!$changed) continue;
            $position=($index+1)*10;
            if ((int)$item['parent']!==(int)$parent)
                ensure(menuMoveAllowed($item,$items[(int)$item['parent']]??null,$items[(int)$parent]??null),
                    'This move could show a hidden link. Use Edit to review its audience before changing its parent.');
            elseif ((int)$item['position']===$position) continue;
            $moves[]=[$parent,$position,$id,$item['revision']];
        }
    }
    ensure(count($items)===count($seen),$invalid);
    foreach ($moves as $move)
        ensure(query('UPDATE menu_items SET parent=?,position=?,revision=revision+1 WHERE id=? AND revision=?',$move)->rowCount(),$conflict,409);
    audit(member(),'Reordered navigation menu, '.count($moves).' items updated');
    $_SESSION['notice']='Menu order saved.';
    return '?p=menus'.($edit?'&id='.$edit:'');
}

function menuTreeRow(array $link,array $groups): void {
    $id=(int)$link['id'];
    $folder=$link['kind']==='dropdown';
    $edit='?p=menus&amp;id='.$id.'#edit-menu';
    echo '<li data-layout-item="'.$id.'"'.($folder?' data-layout-folder':'').'><div class="line row menu-link">'.
        blockDragHandle($link['label']).'<div class="grow"><a class="subject" href="'.$edit.'">'.esc($link['label']).'</a>'.
        '<div class="muted">'.$link['position'].' &middot; '.esc(MENU_KINDS[$link['kind']]??'Needs a destination').
        ' &middot; '.esc(AUDIENCES[$link['access']]).($link['enabled']?'':' &middot; Disabled').'</div></div>';
    if ($folder) echo '<a class="btn soft" href="?p=menus&amp;parent='.$id.'#edit-menu">Add link</a>';
    echo '<a class="more" href="'.$edit.'">'.cxHtml('Edit').'</a></div>';
    if ($folder) {
        echo '<ol class="menu-children" data-layout-slot="menu-'.$id.'" aria-label="'.esc($link['label']).'" data-empty="Drop links here">';
        foreach ($groups[$id]??[] as $child) if ($child['kind']!=='dropdown') menuTreeRow($child,[]);
        echo '</ol>';
    }
    echo '</li>';
}

function menuEditor(int $id): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $all=array_column(rows('SELECT * FROM menu_items ORDER BY position,id'),null,'id');
    ensure(!$id || isset($all[$id]),'Menu item not found.',404);
    $page=(int)param('pageid');
    $r=$all[$id]??['kind'=>$page?'page':'dropdown','target'=>$page?(string)$page:'','parent'=>(int)param('parent'),
        'label'=>$page?(string)value('SELECT title FROM site_pages WHERE id=?',[$page]):'','position'=>10,'access'=>'admin','enabled'=>1];
    titleBar('Navigation menus','<a class="btn soft" href="?p=pages">'.cxHtml('Pages').'</a><a class="btn primary" href="?p=menus#edit-menu">Add item</a>');
    echo '<div class="columns admin"><div class="stack"><section class="card pad">'.form('save-menu');
    echo '<label>Header navigation<select name="mode">'.options(['standard'=>'Standard links','append'=>'Standard and custom links','custom'=>'Custom links only'],setting('navigation','append')).'</select></label>';
    echo box('custom_more','Include the More menu with custom navigation',setting('custom_more','0')==='1');
    echo '<small>Links to drafts and inaccessible destinations are hidden. Empty dropdowns disappear automatically.</small><button class="soft">Apply navigation</button></form></section>';
    echo '<section class="card list menu-structure" data-layout-sort data-menu-sort><div class="line"><h2>Menu structure</h2>'.
        '<p class="muted">Drag links between dropdowns or into the top level. Move a dropdown with all its links. Use Edit for display order and audience.</p></div>';
    $groups=[];$dropdowns=[0=>'Top level'];
    foreach ($all as $item) {
        $groups[(int)$item['parent']][]=$item;
        if ($item['id']!==$id && $item['kind']==='dropdown' && !$item['parent']) $dropdowns[$item['id']]=$item['label'];
    }
    if (!$all) echo '<p class="empty">Add a dropdown, then add links beneath it.</p>';
    else {
        echo form('menu-order',$id,'layout-order-form').'<input type="hidden" name="order" value="">'.
            '<input type="hidden" name="revision" value="'.menuOrderRevision($all).'"></form>'.
            '<p role="status" aria-live="polite" data-layout-status data-empty="Drag a handle to move a link or dropdown."></p><ol class="menu-tree" data-layout-slot="main" aria-label="Top level">';
        foreach ($groups[0]??[] as $item) menuTreeRow($item,$groups);
        echo '</ol>';
    }
    echo '</section></div><section class="card pad" id="edit-menu"><h2>'.($id?'Edit item':'Add item').'</h2>'.form('save-menu',$id);
    echo '<input type="hidden" name="revision" value="'.($r['revision']??0).'">'.input('label','Menu label',$r['label'],'text',70);
    echo '<label>Place under<select name="parent">'.options($dropdowns,$r['parent']??0).'</select></label>';
    $kinds=MENU_KINDS;
    if ($r['parent']) unset($kinds['dropdown']);
    if (!isset($kinds[$r['kind']])) $kinds=[''=>'Choose a destination']+$kinds;
    echo '<label>'.cxHtml('Destination').'<select name="kind" data-destination>'.options($kinds,$r['kind']).'</select></label>';
    foreach (['page'=>['Page','site_pages','title'],'board'=>['Forum','boards','name'],'category'=>['Download category','collections','name']] as $key=>[$label,$table,$name]) {
        $items=array_column(rows("SELECT id,$name FROM $table ORDER BY $name"),$name,'id');
        echo '<label data-for="'.$key.'">'.$label.'<select name="target_'.$key.'">'.options([0=>'Select…']+$items,$key===$r['kind']?$r['target']:0).'</select></label>';
    }
    echo '<div data-for="external topic download">'.input('target','HTTPS address or numeric listing / topic ID',in_array($r['kind'],['external','topic','download'])?$r['target']:'','text',2048,false).'</div>';
    echo input('position','Display order',(string)$r['position'],'number',8).audienceControls($r);
    echo box('enabled','Enabled',(bool)$r['enabled']).box('separate','Open in a new tab',!empty($r['separate']));
    echo '<button class="primary">Save item</button></form></section></div>';
}

// The migration creates drafts and disabled links. Never grant publication
// rights based on the old site's menu labels or group identifiers.
function stagePage(array $row): int {
    $slug=siteSlug((string)($row['slug']??''))?:'page-'.(int)$row['id'];
    while (value('SELECT id FROM site_pages WHERE slug=?',[$slug])) $slug.='-'.(int)$row['id'];
    $copy=['title'=>(string)$row['title'],'slug'=>$slug,'body'=>(string)$row['body'],'updated'=>time()];
    $page=add('site_pages',$copy);
    add('page_versions',$copy+['page'=>$page,'revision'=>1]);
    return $page;
}
function stageMenuItem(array $row): int {
    $kind=$row['kind']??'unmapped';
    $target=(string)($row['target']??'');
    $map=['page'=>'sitePages','category'=>'collections','topic'=>'topics','download'=>'downloads','board'=>'forums'];
    if (isset($map[$kind])) {
        $target=(string)value('SELECT local_id FROM legacy WHERE kind=? AND source_id=?',[$map[$kind],$target]);
        if (!$target) $kind='unmapped';
    } elseif ($kind==='external' && !validSiteLink($target)) $kind='unmapped';
    elseif ($kind!=='external') $target='';
    return add('menu_items',['label'=>(string)$row['label'],'kind'=>isset(MENU_KINDS[$kind])?$kind:'unmapped',
        'target'=>$kind==='unmapped'?'':$target,'position'=>(int)$row['position'],'separate'=>(int)!empty($row['newTab'])]);
}
function linkMenuParents(): int {
    $unresolved=0;
    foreach (rows("SELECT local_id,original FROM legacy WHERE kind='menuItems'") as $link) {
        $row=json_decode($link['original'],true,32,JSON_THROW_ON_ERROR);
        if (empty($row['parent'])) continue;
        $parent=value("SELECT m.id FROM legacy l JOIN menu_items m ON m.id=l.local_id
            WHERE l.kind='menuItems' AND l.source_id=? AND m.kind='dropdown' AND m.parent IS NULL",[(string)$row['parent']]);
        if (!$parent || $row['kind']==='dropdown') {$unresolved++;continue;}
        query('UPDATE menu_items SET parent=? WHERE id=?',[$parent,$link['local_id']]);
    }
    return $unresolved;
}

// Called after original IDs have been mapped. The menu grants no access to
// its destinations. menuUrl checks them again for the current visitor.
function restoreImportedNavigation(bool $packages=false): array {
    global $db;
    ensure($db->inTransaction(),'Navigation must be restored in an import transaction.',500);
    $groups=[];$guest=false;
    foreach (rows("SELECT source_id,local_id,original FROM legacy WHERE kind='groups'") as $g) {
        $raw=json_decode($g['original'],true,32)['original']??[];
        if (($raw['g_view_board']??null)!=='1') continue;
        if ((string)$g['source_id']==='2') $guest=true;
        else $groups[$g['source_id']]=(int)$g['local_id'];
    }
    $resolve=static function($acl) use($groups): array {
        if ($acl==='*') return $groups;
        if (!is_string($acl) || !preg_match('/^,?[1-9]\d*(?:,[1-9]\d*)*,?$/D',$acl)) return [];
        return array_intersect_key($groups,array_flip(explode(',',trim($acl,','))));
    };
    $rules=[];$categories=0;$pages=0;$links=0;
    foreach (query("SELECT metadata FROM history WHERE dataset='core_permission_index'") as $r) {
        $p=json_decode($r['metadata'],true,16);
        $type=match(($p['app']??'').'/'.($p['perm_type']??'')) {
            'downloads/category'=>'collections','cms/pages'=>'sitePages',default=>''
        };
        $id=$p['perm_type_id']??'';
        if (!$type || !ctype_digit((string)$id)) continue;
        $key=$type.':'.$id;
        // Duplicate, owner-only and individual-user rules require review.
        $rules[$key]=!isset($rules[$key]) && ($p['owner_only']??null)==='0'
            && ($p['friend_only']??null)==='0' && ($p['authorized_users']??null)==='0'?$p:[];
    }
    foreach (rows("SELECT kind,source_id,local_id,original FROM legacy WHERE kind IN ('collections','sitePages')") as $r) {
        $p=$rules[$r['kind'].':'.$r['source_id']]??[];
        if (!$p) continue;
        $o=json_decode($r['original'],true,32);
        $id=(int)$r['local_id'];
        $view=$p['perm_view']??null;
        if ($r['kind']==='sitePages') {
            if ($guest && $view==='*' && ($o['rootPage']??false)===true)
                $pages+=query("UPDATE site_pages SET state='published',access='public'
                    WHERE id=? AND state='draft' AND access='admin' AND revision=1 AND length(trim(body))>0",[$id])->rowCount();
            continue;
        }
        if (($o['openCategory']??false)!==true) continue;
        $read=$p['perm_2']??null;
        $everyone=$guest && $view==='*' && $read==='*';
        $teams=array_intersect_key($resolve($view),$resolve($read));
        if (!$everyone && !$teams) continue;
        if (!query("UPDATE collections SET access=? WHERE id=? AND access='admin'",[$everyone?'public':'members',$id])->rowCount()) continue;
        if (!$everyone) foreach ($teams as $team) add('collection_groups',['collection'=>$id,'team'=>$team]);
        configure('imported_catalog_'.$id,'listings');
        // For signed-in transfers intersect every applicable action grant.
        // A missing or ambiguous permission leaves the category listing-only.
        if ($packages) {
            $transfer=$teams;
            foreach (['perm_3','perm_4','perm_5','perm_6','perm_7'] as $key) {
                if ($key==='perm_7' && ($p[$key]??null)===null) continue;
                $transfer=array_intersect_key($transfer,$resolve($p[$key]??null));
            }
            if ($transfer) configure('source_packages_'.$id,json_encode(array_values($transfer),JSON_THROW_ON_ERROR));
        }
        $categories++;
    }
    $items=rows("SELECT l.source_id,l.original,m.id,m.parent,m.kind FROM legacy l JOIN menu_items m ON m.id=l.local_id
        WHERE l.kind='menuItems' AND m.enabled=0 AND m.access='admin' AND m.revision=1");
    $parents=[];
    foreach ([false,true] as $child) foreach ($items as $item) {
        $o=json_decode($item['original'],true,32);
        $parent=(int)($o['parent']??0);
        if ($child!==($parent>0)) continue;
        if ($parent && (!isset($parents[$parent]) || $parents[$parent]!==$item['parent'])) continue;
        if (!$parent && $item['parent']) continue;
        $kind=$item['kind'];
        if (!isset(MENU_KINDS[$kind]) || in_array($kind,['admin','reports'],true)) continue;
        $acl=$o['audience']??null;
        if (!$parent && $kind==='dropdown' && $acl===null && ($o['container']??false)===true) $acl='*';
        $team=null;
        if ($guest && $acl==='*') $access='public';
        else {
            $allowed=$resolve($acl);
            // The editor has a single-group audience. Never expand a list
            // of groups into an all-members grant.
            if (count($allowed)!==1) continue;
            $access='groups';$team=reset($allowed);
        }
        query('UPDATE menu_items SET enabled=1,access=?,team=?,revision=revision+1 WHERE id=?',[$access,$team,$item['id']]);
        if ($kind==='dropdown') $parents[$item['source_id']]=$item['id'];
        $links++;
    }
    if ($links) configure('imported_navigation','1');
    return compact('links','categories','pages');
}
