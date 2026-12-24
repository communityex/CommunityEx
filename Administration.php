<?php
declare(strict_types=1);

require_once __DIR__.'/AdminMembers.php';
require_once __DIR__.'/AdminNotices.php';
require_once __DIR__.'/ApprovalPolicy.php';
require_once __DIR__.'/AdminDownloads.php';

const ADMIN_NAV=[
    'Community'=>['admin'=>'Overview','chat-admin'=>'Chat','admin-members'=>'Members','group-access'=>'Group access','group-limits'=>'Group limits','permission-analyzer'=>'Permission analyzer','promotions'=>'Group promotions','admin-forums'=>'Forums','admin-downloads'=>'Downloads',
        'gallery-review'=>'Gallery review','post-images'=>'Post images','reports'=>'Reports'],
    'Publishing'=>['appearance'=>'Themes','blocks'=>'Blocks','layouts'=>'Page layouts','pages'=>'Pages','menus'=>'Menus','events'=>'Events','gallery'=>'Albums',
        'clubs'=>'Clubs','blog-settings'=>'Blogs','blog-review'=>'Review entries','courses'=>'Courses'],
    'Moderation'=>['approvals'=>'Publishing approvals','moderation'=>'Case history','polls'=>'Polls','status-review'=>'Member updates','feedback-review'=>'Comments & ratings','achievement-admin'=>'Achievements'],
    'Commerce'=>['commerce-admin'=>'Store settings','commerce-products'=>'Products','commerce-orders'=>'Orders','commerce-plans'=>'Manage plans','commerce-subscriptions'=>'Subscriptions','commerce-history'=>'Imported history','commerce-donations'=>'Donate'],
    'Configuration'=>['setup-guides'=>'Setup guides','tasks'=>'Scheduled tasks','general'=>'General settings','addons'=>'Add-ons','languages'=>'Languages','security-review'=>'Security review','privacy-admin'=>'Privacy & requests','guard'=>'Registration & spam','email'=>'Email settings',
        'posting-controls'=>'Search & flood control','site-cache'=>'Caching','crawlers'=>'AI crawler preferences','updates'=>'Software updates',
        'site-controls'=>'IP blocks & embeds','storage'=>'File storage','imports'=>'Import forums','rss-import'=>'Import RSS','migration'=>'Migration review','admin-audit'=>'Activity log']
];

function adminSection(string $route): bool {
    if (in_array($route,['page-editor','event-edit','club-edit','club-members','course-admin','blog-editor'],true)) return true;
    if ($route==='gallery') return param('filter')==='albums';
    foreach (ADMIN_NAV as $items) if (isset($items[$route])) return true;
    return false;
}

function adminNav(string $route): void {
    require_once __DIR__.'/AdminSearch.php';
    $current=['event-edit'=>'events','page-editor'=>'pages','club-edit'=>'clubs','club-members'=>'clubs','course-admin'=>'courses','blog-editor'=>'blog-settings'][$route]??$route;
    echo '<div class="admin-shell"><aside class="card admin-rail"><a class="admin-head" href="?p=admin">'.icon('tool').' '.cxHtml('Administration').'</a>';
    // A compact native disclosure keeps the mobile controls keyboard accessible.
    echo '<details><summary>'.cxHtml('Manage community').'</summary></details><nav aria-label="'.cxHtml('Administration').'">';
    foreach (ADMIN_NAV as $label=>$items) {
        $symbol=match($label){'Community'=>'members','Publishing'=>'book','Moderation'=>'lock','Commerce'=>'layers',default=>'tool'};
        echo '<div><h2>'.icon($symbol,15).cxHtml($label).'</h2>';
        foreach ($items as $key=>$name) {
            $attr=$key===$current?' aria-current="page"':'';
            echo '<a href="'.esc(AdminSearch::menuLink($key)).'"'.$attr.'>'.cxHtml($name).'</a>';
        }
        echo '</div>';
    }
    echo '</nav></aside><div class="admin-main">';
    AdminSearch::toolbar($route);
}

function adminPage(int $id): void {
    global $admin,$boards;
    ensure($admin,'Administrator access required.',403);
    if ($id) {adminForums($id);return;}
    titleBar(cxText('Administration'),'<a class="btn soft" href="?p=setup-guides">'.icon('book',16).cxHtml('Setup guides').'</a>'.
        '<a class="btn soft" href="?p=appearance">'.cxHtml('Customize theme').'</a><a class="btn primary" href="?p=admin-forums&amp;edit=add">'.cxHtml('Add forum').'</a>');
    UpgradeAdmin::notice();
    echo addonRender('admin.dashboard');
    echo '<div class="admin-counts">';
    foreach ([
        'admin-members'=>['Members','members',value('SELECT count(*) FROM users')],
        'admin-forums'=>['Forums','chat',count($boards)],
        'admin-downloads'=>['Downloads','file',value('SELECT count(*) FROM downloads WHERE hidden<>4')],
        'gallery'=>['Albums','layers',value('SELECT count(*) FROM gallery_albums')]
    ] as $route=>[$label,$symbol,$count]) {
        echo '<a class="card" href="'.esc(AdminSearch::menuLink($route)).'">'.icon($symbol,20).'<strong>'.number_format($count).'</strong><span>'.cxHtml($label).' <span aria-hidden="true">↗</span></span></a>';
    }
    echo '</div><div class="admin-dash"><div class="stack">';
    adminNoticePanel();
    PhpSafety::panel();
    echo '<section class="card pad" id="community-settings"><h2>'.cxHtml('Community settings').'</h2>'.form('settings').
        input('title','Site name',setting('title'),'text',60).input('intro','Welcome text',setting('intro'),'text',200,false).
        box('open','Allow new accounts',setting('registration')==='open').
        '<a href="?p=guard">'.cxHtml('Registration, spam filters & account approvals').'</a><button class="primary">'.cxHtml('Save settings').'</button></form></section></div>';
    echo '<div class="stack"><section class="card pad"><h2>'.cxHtml('Site status').'</h2><p>CommunityEx '.VERSION.' · '.cxHtml(maintenanceActive()?'Maintenance mode':'Online').'</p>';
    echo '<p>'.cxHtml('{count} topics',['count'=>number_format(value('SELECT count(*) FROM topics WHERE hidden<>4'))]).' · '.cxHtml('{count} posts',['count'=>number_format(value('SELECT count(*) FROM posts WHERE topic NOT IN (SELECT id FROM topics WHERE hidden=4)'))]).'</p>';
    echo '<p>'.cxHtml('{visible} of {total} forums and categories visible to guests.',['visible'=>count(accessible(null)),'total'=>count($boards)]).'</p>';
    echo '<a class="more" href="?p=general">'.cxHtml('General settings').'</a></section><section class="card pad"><h2>'.cxHtml('Recent changes').'</h2>';
    adminHistory(5,0);
    echo '<a class="more" href="?p=admin-audit">'.cxHtml('Full activity log').' →</a></section></div></div>';
}

function adminHistory(int $count,int $start): void {
    $events=rows("SELECT a.event,a.created,u.id,u.name FROM audit a LEFT JOIN users u ON u.id=a.actor ORDER BY a.id DESC LIMIT $count OFFSET $start");
    if (!$events) echo '<p class="muted">'.cxHtml('No changes recorded.').'</p>';
    foreach ($events as $a) echo '<div class="admin-event">'.esc($a['event']).'<br><small>'.profileName((int)$a['id'],$a['name']??cxText('System')).' · '.
        esc(siteDate('j M Y, H:i',$a['created'])).'</small></div>';
}

function adminLog(): void {
    global $admin,$offset;
    ensure($admin,'Administrator access required.',403);
    titleBar(cxText('Activity log'));
    echo '<section class="card pad">';
    adminHistory(PAGE,$offset);
    echo '</section>';
    pagination((int)ceil(value('SELECT count(*) FROM audit')/PAGE));
}

function adminForums(int $id): void {
    global $admin,$boards;
    ensure($admin,'Administrator access required.',403);
    if ($id && param('edit')==='permissions') {
        require_once __DIR__.'/ForumPermissions.php';
        ForumPermissions::page($id);
        return;
    }
    if ($id || param('edit')==='add') {
        titleBar(cxText($id?'Forum settings':'New forum'),'<a class="btn soft" href="?p=admin-forums">'.cxHtml('All forums').'</a>');
        boardEditor($id);
        return;
    }
    titleBar(cxText('Forums'),'<a class="btn primary" href="?p=admin-forums&amp;edit=add">'.icon('plus',16).cxHtml('Add forum').'</a>');
    $q=param('q');
    $access=param('filter');
    $visible=accessible(null);
    $counts=array_column(rows('SELECT board,count(*) AS n FROM topics GROUP BY board'),'n','board');
    echo '<section class="card pad"><form method="get" class="row"><input type="hidden" name="p" value="admin-forums">'.
        '<input class="grow" aria-label="'.cxHtml('Find forum').'" name="q" value="'.esc($q).'" placeholder="'.cxHtml('Find forum').'" maxlength="120">'.
        '<select name="filter" aria-label="'.cxHtml('Guest access').'">'.options(array_map('cxText',[''=>'All forums','public'=>'Guest visible','restricted'=>'Restricted']),$access).
        '</select><button class="soft">'.cxHtml('Filter').'</button></form><p class="muted">'.cxHtml('Guest access includes restrictions inherited from parent forums.').'</p>';
    // Iterative traversal also handles deeply nested migrations without recursive queries.
    $children=[];
    foreach ($boards as $board) $children[$board['parent']??0][]=$board['id'];
    $stack=array_reverse($children[0]??[]);
    $found=0;
    while ($stack) {
        $key=array_pop($stack);
        $board=$boards[$key];
        foreach (array_reverse($children[$key]??[]) as $child) $stack[]=$child;
        $guest=isset($visible[$key]);
        if (($access==='public' && !$guest) || ($access==='restricted' && $guest) || ($q!=='' && mb_stripos($board['name'],$q)===false)) continue;
        $found++;
        $parent=$board['parent']?esc($boards[$board['parent']]['name']).' / ':'';
        $read=$board['readonly']?' · '.cxHtml('Staff posting'):'';
        $label=match($board['access']){'public'=>$guest?'Public':'Restricted by parent','groups'=>'Selected groups','members'=>'Members',default=>'Admin only'};
        $meta=in_array($board['kind'],['category','redirect'],true)?cxHtml(ucfirst($board['kind'])):cxHtml('{count} topics',['count'=>number_format($counts[$key]??0)]);
        echo '<div class="row admin-forum">'.icon($board['icon']).'<div class="grow"><small>'.$parent.'</small><b>'.esc($board['name']).
            '</b><br><small>'.$meta.$read.' · '.cxHtml('Position {number}',['number'=>(int)$board['position']]).'</small></div><span class="badge">'.cxHtml($label).'</span>'.
            '<a class="btn soft" href="?p=admin-forums&amp;id='.$key.'&amp;edit=permissions">'.cxHtml('Permissions').'</a>'.
            '<a class="btn soft" aria-label="'.cxHtml('Edit {name}',['name'=>$board['name']]).'" href="?p=admin-forums&amp;id='.$key.'">'.cxHtml('Edit').'</a></div>';
    }
    if (!$found) echo '<p>'.cxHtml('No matching forums.').'</p>';
    echo '</section>';
}
